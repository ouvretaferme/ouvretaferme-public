<?php
namespace proof;

class FileLib extends FileCrud {

	/**
	 * Marques de la boîte `ftyp` qui désignent une image HEIF, dont le HEIC des photos d'iPhone. Une
	 * vidéo porte la même boîte avec d'autres marques, et ne passe donc pas.
	 */
	const HEIF_BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'mif1', 'msf1'];

	/** Le code d'Imagick pour une image qu'il refuse sans la dire abîmée (`ImageError`, `magick/exception.h`). */
	const IMAGE_REFUSED = 465;

	/** Les types de couleur d'un PNG, au 26e octet, dont les pixels portent leurs couleurs, sans et avec transparence. */
	const PNG_COLORS = [2, 6];

	public static function getByProofs(array $proofIds): \Collection {

		return File::model()
			->select(File::getSelection())
			->whereProof('IN', $proofIds)
			->sort(['position' => SORT_ASC])
			->getCollection(index: ['proof', 'id']);

	}

	public static function getByProof(Proof $eProof): \Collection {

		return File::model()
			->select(File::getSelection())
			->whereProof($eProof)
			->sort(['position' => SORT_ASC])
			->getCollection(index: 'id');

	}

	public static function getByContent(string $content): File {

		$selection = File::getSelection();
		$selection['proof'] = [...Proof::getNameSelection(), 'files', 'status', 'createdAt', 'folder', 'customFolder' => ['name']];

		return File::model()
			->select($selection)
			->whereSha256(hash('sha256', $content))
			->where(new ProofModel()->whereId(new \Sql('m1.proof'))->whereStatus('!=', Proof::DELETED)->existsSql())
			->sort([
				'erased' => new \Sql('m1.hash IS NULL ASC'),
				'id' => SORT_ASC
			])
			->get();

	}

	public static function prepare(File $e): void {

		$e->expects(['content']);

		$e['type'] = self::detectType($e['content']);
		$e['size'] = strlen($e['content']);
		$e['sha256'] = hash('sha256', $e['content']);
		$e['hash'] = NULL;

	}

	public static function createFirst(File $e): void {

		$e->expects(['proof', 'type', 'size', 'sha256', 'content']);

		$e['position'] = 1;

		self::send($e);
		parent::create($e);

	}

	/**
	 * Une page ajoutée par la zone de dépôt accepte les CGU que la zone annonce quand elle renvoie le
	 * justificatif à la lecture (`create()`) : pas d'acceptation pour un envoi qui ne part pas à l'IA.
	 */
	public static function acceptTosByPage(Proof $eProof): void {

		if(
			$eProof->acceptReadAfterPage() and
			\structure\Structure::getConnected()->acceptFeature(\structure\Structure::FEATURE_PROOF_READ)
		) {
			\user\TosLib::acceptOnFeature(\user\ConnectionLib::getOnline(), \user\Tos::PROOF);
		}

	}

	/** `$deposit` relit l'état du dépôt sous le verrou (`getDepositSelection()`). */
	public static function create(File $e, bool $deposit = FALSE): void {

		$e->expects(['proof']);

		self::prepare($e);

		File::model()->beginTransaction();

		try {

			// La borne de `acceptCreate()` a été lue hors transaction : deux ajouts simultanés sur la
			// quatorzième page passeraient tous deux sans ce verrou.
			$eProof = Proof::model()
				->select(array_merge(['id', 'files', 'reading', 'folder'], self::getDepositSelection($deposit)))
				->whereId($e['proof'])
				->getForUpdate();

			if($eProof->empty()) {
				throw new \FailAction('proof\File::proof.deleted');
			}

			if($eProof['files'] >= ProofSetting::MAX_FILES) {
				throw new \FailAction('proof\File::proof.full');
			}

			if(
				$deposit and
				$eProof->acceptDeposit() === FALSE
			) {
				throw new \FailAction('proof\File::proof.deposit');
			}

			$e['position'] = $eProof['files'] + 1;

			self::send($e);
			parent::create($e);

			Proof::model()->update($eProof, [
				'files' => new \Sql('files + 1'),
				'size' => new \Sql('size + '.(int)$e['size']),
			]);

			if($eProof->acceptReadAfterPage()) {
				ReadLib::push($eProof, ProofSetting::READ_DELAY);
			}

			File::model()->commit();

		} catch(\Throwable $exception) {

			File::model()->rollBack();
			self::deleteUnsaved($e);

			throw $exception;

		}

	}

	/**
	 * Le fichier part sur le disque avant la ligne, qui n'en porte que le hash. La ligne `media` est
	 * écrite sur le même serveur que la base de la structure, donc dans la même transaction, mais le
	 * disque n'en fait pas partie : un rollback retire les deux lignes et laisse le fichier, que rien ne
	 * cite plus et que `CleanLib` ne retirera pas.
	 */
	private static function send(File $e): void {

		$hash = NULL;

		new \media\ProofFileLib()->send(new File(), $hash, $e['content'], self::getMediaType($e['type']));

		$e['hash'] = $hash;

	}

	public static function deleteUnsaved(File $e): void {

		if($e['hash'] !== NULL) {
			new \media\ProofFileLib()->deleteUnsaved($e['hash']);
		}

	}

	public static function getMediaType(string $type): int|string {

		return match($type) {
			File::JPEG => IMAGETYPE_JPEG,
			File::PNG => IMAGETYPE_PNG,
			File::PDF => 'pdf',
		};

	}

	/**
	 * La dernière page emporte le justificatif, sous les règles de `ProofLib::delete()`, à qui passent
	 * `$cancel` et `$deposit`. `$deposit` relit aussi l'état du dépôt sous le verrou, quelle que soit la
	 * page (`getDepositSelection()`).
	 *
	 * La route a lu la page et son justificatif avant la transaction : un autre retrait, une suppression ou un
	 * effacement validés entre-temps ne s'y voient pas. Les deux se relisent sous le verrou du justificatif, que
	 * chacun de ces gestes prend aussi.
	 */
	public static function delete(File $e, bool $cancel = FALSE, bool $deposit = FALSE): void {

		$e->expects(['id', 'proof' => ['fileName'], 'position', 'size', 'hash']);

		$positionRead = $e['position'];

		File::model()->beginTransaction();

			$eProof = Proof::model()
				->select(array_merge([
					'id', 'status', 'erasedAt', 'files', 'number', 'date', 'fileName', 'reading', 'folder',
					'attached' => ProofLib::getAttachedSql(),
					'declared' => ProofLib::getDeclaredSql(),
				], self::getDepositSelection($deposit)))
				->whereId($e['proof'])
				->getForUpdate();

			if(
				$eProof->empty() or
				$eProof['status'] === Proof::DELETED
			) {

				File::model()->rollBack();

				throw new \FailAction('proof\File::proof.deleted');

			}

			if(File::model()->reloadForUpdate($e, ['position', 'size', 'hash']) === FALSE) {

				File::model()->rollBack();

				throw new \FailAction('proof\File::page.removed');

			}

			if(
				$deposit and
				$eProof->acceptDeposit() === FALSE
			) {

				File::model()->rollBack();

				throw new \FailAction('proof\File::proof.deposit');

			}

			if($eProof->isErased()) {

				File::model()->rollBack();

				throw new \FailAction('proof\File::proof.erased');

			}

			// La route y lit ensuite si la page retirée était la dernière
			$e['proof']['files'] = $eProof['files'];

			if($eProof['files'] === 1) {

				ProofLib::fillDocumented(new \Collection([$eProof]));

				if($eProof['documented']) {

					File::model()->rollBack();

					throw new \FailAction('proof\File::proof.documented');

				}

				if($eProof['attached']) {

					File::model()->rollBack();

					throw new \FailAction('proof\File::proof.attached');

				}

				if($eProof['declared']) {

					File::model()->rollBack();

					throw new \FailAction('proof\File::proof.declared');

				}

				ProofLib::delete($e['proof'], $cancel, $deposit);

				File::model()->commit();

				\media\ProofFileLib::deleteFiles();

				return;

			}

			parent::delete($e);

			if($e['hash'] !== NULL) {
				new \media\ProofFileLib()->deleteByHash($e['hash']);
			}

			$cFile = self::getByProof($e['proof']);

			// Une à une et dans l'ordre : l'unicité de `(proof, position)` refuserait un décalage d'ensemble.
			foreach($cFile as $eFile) {

				if($eFile['position'] > $e['position']) {

					$eFile['position']--;

					File::model()
						->select(['position'])
						->update($eFile);

				}

			}

			Proof::model()->update($eProof, [
				'files' => new \Sql('files - 1'),
				'size' => new \Sql('size - '.(int)$e['size']),
				'type' => $cFile->first()['type'],
			]);

			// Le nom suit la nouvelle page 1, comme le type : la route de la comptabilité le construit
			// pendant le dépôt, et le laisse tel quel ailleurs. Le déposant ne renomme rien (DM-4) : seule
			// l'extension suit le type, et rien de ce qu'il poste n'y entre.
			if($e['position'] === 1) {

				$e['proof']['type'] = $cFile->first()['type'];

				if($deposit) {
					$e['proof']['fileName'] = $eProof->getBaseName().'.'.$cFile->first()->getExtension();
				} else if($positionRead !== 1) {
					// Devenue page 1 par un autre retrait : la route n'a construit aucun nom
					$e['proof']['fileName'] = $eProof['fileName'];
				}

				ProofLib::update($e['proof'], ['fileName']);

			}

			if($eProof->acceptReadAfterPage()) {
				ReadLib::push($eProof, ProofSetting::READ_DELAY);
			}

		File::model()->commit();

		\media\ProofFileLib::deleteFiles();

	}

	/**
	 * Une page déjà partie quand son retrait arrive, avec le justificatif `$proofId` où l'écran la montrait : la ligne
	 * supprimée ne dit plus à qui elle était. Rendue seulement si ce justificatif est à la personne, `$can` en jugeant,
	 * ou si elle l'a supprimé elle-même : il a alors l'état `DELETED`. Vide sinon, et la page reste introuvable, comme
	 * celle d'une autre structure.
	 */
	public static function getRemoved(?int $id, ?int $proofId, \Closure $can): File {

		if($id === NULL or $proofId === NULL) {
			return new File();
		}

		$eProof = ProofLib::getById($proofId, ['id', 'status', 'createdBy']);

		if($eProof->empty()) {

			$eProof = new Proof(['id' => $proofId, 'status' => Proof::DELETED]);

			$isOwn = \securing\LogLib::existsByProof($eProof, \securing\LogSetting::EVENT_PROOF_DELETE, \user\ConnectionLib::getOnline());

		} else {
			$isOwn = $can($eProof);
		}

		if($isOwn === FALSE) {
			return new File();
		}

		// Sa place n'est plus connue : à partir de la première, toutes les pages qui restent se redessinent
		return new File(['id' => $id, 'proof' => $eProof, 'position' => 1]);

	}

	/**
	 * Le déposant ajoute ou retire une page sous la règle de `Proof::acceptDeposit()` (DM-4), que la route
	 * a lue avant la transaction : un rapprochement, une immobilisation ou un rangement validés
	 * entre-temps ne s'y voient pas. Cette sélection la relit sous le verrou.
	 */
	private static function getDepositSelection(bool $deposit): array {

		if($deposit === FALSE) {
			return [];
		}

		return [
			'status', 'customFolder',
			'isAttached' => ProofLib::getAttachedOrAssetSql(),
		];

	}

	public static function giveBack(File $e, File $eFileNew): void {

		$e->expects(['id', 'proof']);

		File::model()->beginTransaction();

		try {

			$eProof = Proof::model()
				->select(['id', 'status', 'erasedAt', 'retentionDate'])
				->whereId($e['proof'])
				->getForUpdate();

			if($eProof->empty()) {
				throw new \FailAction('proof\File::proof.deleted');
			}

			self::send($eFileNew);

			$e['hash'] = $eFileNew['hash'];

			File::model()
				->select(['hash'])
				->update($e);

			$eProof['retentionDate'] = \Clock::date();
			$eProof['expiresAt'] = ProofLib::getExpiresAt(\structure\Structure::getConnected(), $eProof['retentionDate']);

			$missing = File::model()
				->whereProof($eProof)
				->whereHash(NULL)
				->count();

			if($missing === 0) {
				$eProof['status'] = Proof::ACTIVE;
				$eProof['erasedAt'] = NULL;
			}

			Proof::model()
				->select(['status', 'erasedAt', 'retentionDate', 'expiresAt'])
				->update($eProof);

			File::model()->commit();

		} catch(\Throwable $exception) {

			File::model()->rollBack();
			self::deleteUnsaved($eFileNew);

			throw $exception;

		}

	}

	public static function eraseByProof(Proof $eProof): void {

		$cFile = self::getByProof($eProof)->find(fn($eFile) => $eFile['hash'] !== NULL);

		foreach($cFile as $eFile) {
			new \media\ProofFileLib()->deleteByHash($eFile['hash']);
		}

		// Un tableau et non un élément : `update()` bornerait l'écriture à l'identifiant de l'élément.
		File::model()
			->whereProof($eProof)
			->update(['hash' => NULL]);

	}

	public static function removeByProof(Proof $eProof): void {

		foreach(self::getByProof($eProof) as $eFile) {

			parent::delete($eFile);

			if($eFile['hash'] !== NULL) {
				new \media\ProofFileLib()->deleteByHash($eFile['hash']);
			}

		}

	}

	/**
	 * Le type se lit sur les premiers octets du fichier, jamais sur son extension ni sur ce que
	 * déclare le navigateur. Seuls les types stockés sont reconnus : un HEIF est converti avant
	 * (`isHeif()`).
	 */
	public static function detectType(?string $content): ?string {

		if($content === NULL) {
			return NULL;
		}

		if(str_starts_with($content, '%PDF-')) {
			return Proof::PDF;
		}

		if(str_starts_with($content, "\xFF\xD8\xFF")) {
			return Proof::JPEG;
		}

		if(str_starts_with($content, "\x89PNG\r\n\x1A\n")) {
			return Proof::PNG;
		}

		return NULL;

	}

	/**
	 * Vrai pour un HEIF, HEIC compris, que ni `media\UtilLib::detectFileType()` ni les navigateurs ne
	 * savent lire (R-04c).
	 */
	public static function isHeif(?string $content): bool {

		return (
			$content !== NULL and
			substr($content, 4, 4) === 'ftyp' and
			in_array(substr($content, 8, 4), self::HEIF_BRANDS, TRUE)
		);

	}

	/**
	 * Recompresse un PNG sans perte (R-04, décidé le 2026-10-03) : mêmes pixels, mêmes métadonnées sauf
	 * les dates (`readImage()`), seul le niveau de compression change. Le fichier d'origine est gardé s'il était déjà
	 * plus petit, ou si Imagick ne sait pas le lire. Un PNG coupé est gardé tel quel : Imagick en réécrirait un
	 * fichier complet avec ce qu'il a pu lire, et `isTruncated()` ne verrait plus la coupure. Un PNG qu'Imagick a déjà
	 * écrit avec ses dates l'est aussi : il rétrécirait en les perdant et, retéléchargé puis redéposé, ne serait plus
	 * vu en doublon.
	 *
	 * Imagick rouvre l'image pour écrire un PNG dont les pixels tiennent en gris ou en palette, ce que rien ne dit
	 * avant de l'avoir lue : la place des deux est comptée dans tous les cas.
	 */
	public static function optimizePng(string $content): string {

		if(
			self::isTruncated($content) or
			str_contains($content, "tEXtdate:create\0")
		) {
			return $content;
		}

		try {

			$image = self::readImage($content, isReopened: TRUE);
			$image->setOption('png:compression-level', '9');

			$optimized = $image->getImageBlob();

			$image->clear();

		} catch(\ImagickException) {
			return $content;
		}

		return (strlen($optimized) < strlen($content)) ? $optimized : $content;

	}

	/**
	 * Compresse un PDF (R-04d, décidé le 2026-10-06), à une résolution où une facture et un scan restent
	 * lisibles. Ne sont jamais touchés : un PDF coupé, que Ghostscript réparerait sous les yeux de
	 * `isTruncated()` ; un PDF chiffré, qu'il déverrouillerait avant `isLocked()` ; un PDF signé, dont
	 * la signature ne tiendrait plus ; un PDF à fichier joint (Factur-X), que pdfwrite perd ; un PDF
	 * déjà sorti de Ghostscript, qu'une seconde passe rétrécirait encore et qui, retéléchargé puis
	 * redéposé, ne serait plus vu en doublon.
	 */
	public static function compressPdf(string $content): string {

		if(
			self::detectType($content) !== Proof::PDF or
			self::isTruncated($content) or
			str_contains($content, '/Encrypt') or
			str_contains($content, '/ByteRange') or
			str_contains($content, '/EmbeddedFile') or
			preg_match('/\/Producer\s*\(GPL Ghostscript/', $content) === 1
		) {
			return $content;
		}

		$input = tempnam(sys_get_temp_dir(), 'proof');

		if($input === FALSE) {
			return $content;
		}

		$output = tempnam(sys_get_temp_dir(), 'proof');

		if($output === FALSE) {
			unlink($input);
			return $content;
		}

		file_put_contents($input, $content);

		// Ghostscript écrit la date et le nom du fichier de sortie dans `/ID` : la date fixée et une
		// sortie sur `-` rendent les mêmes octets pour le même fichier, sans quoi le doublon ne se
		// verrait plus. Ses messages vont aussi sur stdout, mêlés au PDF, d'où `-sstdout=%stderr`, et un
		// flux d'objets cacherait `/Producer`, que la garde ci-dessus doit lire en clair. Il rend 0 sur
		// un fichier qu'il n'a pas su lire, et en tire un PDF vide : seuls ses `****` le disent.
		$result = \media\GhostscriptLib::run(
			[
				'-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sstdout=%stderr', '-sDEVICE=pdfwrite',
				'-dWriteObjStms=false', '-dWriteXRefStm=false', '-dPDFSETTINGS=/printer', '-dDetectDuplicateImages=true',
				'-dColorImageResolution=200', '-dGrayImageResolution=200', '-dMonoImageResolution=400',
				'-dColorImageDownsampleThreshold=1.0', '-dGrayImageDownsampleThreshold=1.0', '-dMonoImageDownsampleThreshold=1.0',
				'-sOutputFile=-', $input,
			],
			ProofSetting::PDF_COMPRESS_TIMEOUT,
			ProofSetting::PDF_MESSAGES_LENGTH,
			stdoutFile: $output,
			withStderr: TRUE,
			environment: ['SOURCE_DATE_EPOCH' => '0']
		);

		$compressed = file_get_contents($output);

		unlink($input);
		unlink($output);

		// Des messages coupés ont pu perdre les `****` : le fichier est gardé tel quel, comme quand gs n'a
		// pas démarré, a échoué ou a été arrêté par une borne.
		if(
			$result === NULL or
			$result['code'] !== 0 or
			$result['cut'] or
			str_contains($result['output'], '****') or
			$compressed === FALSE or
			self::detectType($compressed) !== Proof::PDF or
			self::isTruncated($compressed) or
			strlen($compressed) >= strlen($content)
		) {
			return $content;
		}

		return $compressed;

	}

	/**
	 * Réduit sur le serveur une photo que le navigateur n'a pas réduite, celle reçue par e-mail (E-3),
	 * comme `MainDrop.reduce()` le fait au dépôt (R-04b) : ramenée à sa taille de lecture
	 * (`getPhotoRatio()`), un PNG plus lourd que la borne passé en JPEG sur fond blanc, qu'il le soit avant ou
	 * après réduction : une trame de deux couleurs pèse plus une fois réduite, ses points mêlés. Une photo qui n'a
	 * rien à gagner ressort octet pour octet, ce qui laisse intacte celle que le navigateur a déjà réduite,
	 * et un doublon reste un doublon. Un PNG coupé est gardé tel quel, pour la même raison que dans
	 * `optimizePng()`.
	 *
	 * Une image allongée garde un grand côté au-delà de `PHOTO_SIZE`, et son JPEG peut encore dépasser la
	 * borne : `getPhotoJpeg()` le réduit jusqu'à y tenir.
	 */
	public static function reducePhoto(string $content): string {

		$type = self::detectType($content);

		if(
			in_array($type, [Proof::JPEG, Proof::PNG], TRUE) === FALSE or
			self::isTruncated($content)
		) {
			return $content;
		}

		try {

			$image = self::readImage($content);

			$heavy = (
				strlen($content) > ProofSetting::MAX_SIZE and
				($type === Proof::PNG or self::isLong($image))
			);

			if(self::getPhotoRatio($image->getImageWidth(), $image->getImageHeight()) === 1.0 and $heavy === FALSE) {
				$image->clear();
				return $content;
			}

			$image->autoOrient();

			self::resizePhoto($image);

			if($type === Proof::PNG and $heavy === FALSE) {

				$reduced = $image->getImageBlob();

				if(strlen($reduced) <= ProofSetting::MAX_SIZE) {
					$image->clear();
					return $reduced;
				}

			}

			// Un JPEG n'a pas de transparence : sans fond posé, elle sortirait en noir
			$image->setImageBackgroundColor('white');
			$image = $image->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);

			$reduced = self::getPhotoJpeg($image);

			$image->clear();

		} catch(\ImagickException) {
			return $content;
		}

		return $reduced;

	}

	/**
	 * Convertit un HEIF ou un HEIC en JPEG (R-04c, décidé le 2026-10-03) : ni Chrome ni Firefox ne savent l'afficher
	 * ni le réduire, donc le serveur le fait, à la taille de lecture des autres photos. L'orientation de
	 * la prise de vue est appliquée aux pixels, le JPEG n'ayant pas à la relire. Le fichier est rendu tel
	 * quel si Imagick ne sait pas le lire, et `build()` le refuse alors.
	 */
	public static function convertHeif(string $content): string {

		try {

			$image = self::readImage($content);
			$image->setIteratorIndex(0);
			$image->autoOrient();

			self::resizePhoto($image);

			$converted = self::getPhotoJpeg($image);

			$image->clear();

		} catch(\ImagickException) {
			return $content;
		}

		return $converted;

	}

	/**
	 * Ce qu'il reste d'un côté de la photo à sa taille de lecture, 1 quand elle n'est pas réduite, la même
	 * règle que `MainDrop.getRatio()` : le grand côté est ramené à `PHOTO_SIZE`, sauf si le petit tombe avant
	 * à `PHOTO_SIDE`. Une longue capture ou un ticket déroulé serait sinon réduit à une bande illisible.
	 */
	private static function getPhotoRatio(int $width, int $height): float {

		return min(1.0, max(
			ProofSetting::PHOTO_SIZE / max($width, $height),
			ProofSetting::PHOTO_SIDE / min($width, $height)
		));

	}

	private static function isLong(\Imagick $image): bool {
		return (max($image->getImageWidth(), $image->getImageHeight()) > ProofSetting::PHOTO_SIZE);
	}

	private static function resizePhoto(\Imagick $image): void {

		$ratio = self::getPhotoRatio($image->getImageWidth(), $image->getImageHeight());

		if($ratio < 1.0) {
			self::resizeImage($image, $ratio);
		}

	}

	/**
	 * `thumbnailImage()` retire aussi les métadonnées de la prise de vue. Sous un dixième de la surface, elle passe
	 * par une image de cinq fois la taille voulue, que la machine refuse pour une photo de 48 mégapixels :
	 * `scaleImage()` l'amène d'abord au double. Il lit ligne à ligne, là où `resizeImage()` met près de deux
	 * minutes sur une image de 127 mégapixels, qu'Imagick tient sur le disque.
	 */
	private static function resizeImage(\Imagick $image, float $ratio): void {

		$width = max(1, (int)round($image->getImageWidth() * $ratio));
		$height = max(1, (int)round($image->getImageHeight() * $ratio));

		if(10 * $width * $height <= $image->getImageWidth() * $image->getImageHeight()) {
			$image->scaleImage(2 * $width, 2 * $height);
		}

		$image->thumbnailImage($width, $height);

	}

	/**
	 * Le JPEG d'une photo à sa taille de lecture. Celui d'une image allongée peut dépasser le poids que le
	 * serveur stocke : elle est réduite encore jusqu'à y tenir, sans descendre sous `PHOTO_SIZE` de grand côté.
	 */
	private static function getPhotoJpeg(\Imagick $image): string {

		$image->setImageFormat('jpeg');
		$image->setImageCompressionQuality(ProofSetting::PHOTO_QUALITY);

		$jpeg = $image->getImageBlob();

		while(strlen($jpeg) > ProofSetting::MAX_SIZE and self::isLong($image)) {

			self::resizeImage($image, max(
				ProofSetting::PHOTO_SIZE / max($image->getImageWidth(), $image->getImageHeight()),
				0.95 * sqrt(ProofSetting::MAX_SIZE / strlen($jpeg))
			));

			$jpeg = $image->getImageBlob();

		}

		return $jpeg;

	}

	/**
	 * Lit une image en entier, ou lève comme Imagick quand il n'a pas la place de la lire.
	 *
	 * Imagick ouvre une image une seconde fois, à côté de la première, quand elle change de forme : à la lecture
	 * ou à l'assemblage d'une image en gris, à l'écriture d'un PNG qui tient en gris ou en palette
	 * (`$isReopened`). Si la place manque à ce moment, il garde la première jusqu'à la fin du processus, et les
	 * images suivantes n'ont plus la leur. La place des deux est donc comptée avant de lire.
	 */
	private static function readImage(string $content, bool $isReopened = FALSE): \Imagick {

		$image = new \Imagick();
		$image->pingImageBlob($content);

		if(
			($isReopened or $image->getImageColorspace() === \Imagick::COLORSPACE_GRAY) and
			self::hasRoom(2 * $image->getImageWidth() * $image->getImageHeight()) === FALSE
		) {
			$image->clear();
			throw new \ImagickException('No room to open the image twice');
		}

		$image->clear();
		$image->readImageBlob($content);

		// Imagick écrit l'heure du moment dans un PNG : le même fichier déposé deux fois aurait deux empreintes
		$image->setOption('png:exclude-chunks', 'date,time');

		return $image;

	}

	/**
	 * Vrai quand il reste à Imagick, en mémoire ou sur le disque, la place de ces pixels : cinq valeurs chacun au
	 * plus, les trois couleurs, la transparence et le rang dans la palette.
	 */
	private static function hasRoom(int $pixels): bool {

		$size = $pixels * 5 * \Imagick::getQuantumDepth()['quantumDepthLong'] / 8;

		return array_any(
			[\Imagick::RESOURCETYPE_MEMORY, \Imagick::RESOURCETYPE_DISK],
			fn(int $type) => ($size <= \Imagick::getResourceLimit($type) - \Imagick::getResource($type))
		);

	}

	/**
	 * Vrai pour un PDF ou un PNG coupé avant sa fin (CL-34) : un envoi interrompu, une copie partielle.
	 * Un PDF se termine par `%%EOF`, suivi au plus de quelques octets que certains logiciels ajoutent ;
	 * un PNG par son bloc `IEND`. La fin d'un JPEG ne se contrôle pas : il porte souvent des données après
	 * son marqueur de fin (aperçus, métadonnées de fabricant). Il est refusé quand rien ne l'ouvre
	 * (`readJpeg()`) ; coupé plus loin, il s'ouvre encore, sur le haut de la photo. Celui que la machine
	 * refuse pour ses dimensions n'est pas coupé (`getTooLargeSize()`).
	 */
	public static function isTruncated(?string $content): bool {

		return match(self::detectType($content)) {
			Proof::PDF => (str_contains(substr($content, -1024), '%%EOF') === FALSE),
			Proof::PNG => (str_ends_with($content, "IEND\xAE\x42\x60\x82") === FALSE),
			Proof::JPEG => (self::readJpeg($content) === NULL and self::getTooLargeSize($content) === NULL),
			NULL => FALSE,
		};

	}

	/**
	 * Les dimensions d'une photo plus large ou plus haute que ce que la machine permet à Imagick (`policy.xml`),
	 * NULL pour tout autre fichier. Imagick la refuse alors à chaque lecture, celle de l'assemblage comprise.
	 *
	 * Un JPEG est recopié dans le PDF sans être décodé, et Imagick n'en lit que l'en-tête : il n'est trop grand que
	 * s'il refuse déjà celui-ci, comme il le fait pour une image en gris. Un JPEG abîmé peut annoncer n'importe
	 * quelles dimensions, et c'est le code du refus qui l'écarte.
	 *
	 * Les autres limites ne sont pas jugées : au-delà de l'aire permise, l'image passe par le disque, et la place
	 * qui lui reste en mémoire ou sur le disque dépend de ce que le processus a lu avant elle.
	 */
	public static function getTooLargeSize(?string $content): ?array {

		$type = self::detectType($content);

		if(
			in_array($type, [Proof::JPEG, Proof::PNG], TRUE) === FALSE or
			($type === Proof::JPEG and self::isImageRefused($content) === FALSE)
		) {
			return NULL;
		}

		$size = getimagesizefromstring($content);

		if($size === FALSE) {
			return NULL;
		}

		[$width, $height] = $size;

		if(
			$width <= \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH) and
			$height <= \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_HEIGHT)
		) {
			return NULL;
		}

		return ['width' => $width, 'height' => $height];

	}

	private static function isImageRefused(string $content): bool {

		try {

			$image = new \Imagick();
			$image->pingImageBlob($content);
			$image->clear();

			return FALSE;

		} catch(\ImagickException $exception) {
			return ($exception->getCode() === self::IMAGE_REFUSED);
		}

	}

	/**
	 * Vrai pour une page stockée qui ne s'ouvre pas, ou pas en entier. Les blocs d'un PNG sont relus un à
	 * un : `isTruncated()` n'en regarde que la fin.
	 */
	private static function isDamaged(string $content): bool {

		if(self::detectType($content) === Proof::PNG) {
			return (self::isPngIntact($content) === FALSE);
		}

		return self::isTruncated($content);

	}

	/**
	 * Les dimensions et l'espace de couleur d'un JPEG, NULL quand rien ne l'ouvre : `detectType()` le
	 * reconnaît à ses trois premiers octets, qu'une photo abîmée peut garder. Imagick refuse alors le
	 * fichier, ou rend une image sans dimensions. `getimagesizefromstring()` ne trancherait pas : il lit
	 * des dimensions dans des octets quelconques.
	 */
	private static function readJpeg(string $content): ?array {

		try {

			$image = new \Imagick();
			$image->pingImageBlob($content);

			$jpeg = [
				'width' => $image->getImageWidth(),
				'height' => $image->getImageHeight(),
				'colorspace' => $image->getImageColorspace(),
			];

			$image->clear();

		} catch(\ImagickException) {
			return NULL;
		}

		return ($jpeg['width'] === 0 or $jpeg['height'] === 0) ? NULL : $jpeg;

	}

	/**
	 * Vrai pour un PDF qui ne s'ouvre qu'avec un mot de passe (CL-34). `/Encrypt` ne suffit pas : un PDF
	 * protégé seulement contre l'impression ou la copie le porte aussi, et se lit sans rien demander.
	 * Ghostscript tranche, et seulement par ce qu'il écrit : il rend 0 même quand il refuse le fichier.
	 * Un Ghostscript absent ou défaillant laisse passer le fichier plutôt que de refuser un justificatif
	 * lisible.
	 */
	public static function isLocked(?string $content): bool {

		if(
			self::detectType($content) !== Proof::PDF or
			str_contains($content, '/Encrypt') === FALSE
		) {
			return FALSE;
		}

		$file = tempnam(sys_get_temp_dir(), 'proof');

		if($file === FALSE) {
			return FALSE;
		}

		file_put_contents($file, $content);

		// `-dSAFER` explicite bien qu'il soit le défaut depuis la version 9.50 : le fichier vient de
		// l'extérieur, et rien ne garantit la version installée sur le serveur.
		// Un fichier fabriqué pour occuper Ghostscript est arrêté à sa borne : la requête rend alors la
		// main, et le fichier passe, comme avec un Ghostscript défaillant, sauf si le refus du mot de
		// passe, qu'il écrit à l'ouverture, était déjà lu.
		$result = \media\GhostscriptLib::run(
			['-q', '-dNODISPLAY', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-dLastPage=1', $file],
			ProofSetting::PDF_LOCKED_TIMEOUT,
			ProofSetting::PDF_MESSAGES_LENGTH,
			withStderr: TRUE
		);

		unlink($file);

		return (
			$result !== NULL and
			str_contains($result['output'], 'requires a password')
		);

	}

	/**
	 * Le fichier envoyé sous `$name`, ou NULL quand rien n'est arrivé entier : `build()` refuse alors
	 * la page par son étape `received`. `is_uploaded_file()` garantit que le chemin vient bien
	 * de l'envoi, et non d'une valeur postée.
	 */
	public static function getUploaded(string $name): ?string {

		$file = $_FILES[$name] ?? NULL;

		if(
			is_array($file) === FALSE or
			$file['error'] !== UPLOAD_ERR_OK or
			is_uploaded_file($file['tmp_name']) === FALSE
		) {
			return NULL;
		}

		$content = file_get_contents($file['tmp_name']);

		return ($content === FALSE or $content === '') ? NULL : $content;

	}

	/**
	 * Le nom du fichier envoyé sous `$name`, NULL quand aucun fichier n'a été choisi. Un fichier choisi
	 * qui n'est pas arrivé entier garde son nom : c'est `getUploaded()` qui rend NULL, et `build()` qui
	 * le refuse. Le nom vient du navigateur, `basename()` en retire tout chemin.
	 */
	public static function getUploadedName(string $name): ?string {

		$file = $_FILES[$name] ?? NULL;

		// Un champ posté sous `proofFile[]` donne des tableaux, que la page ne lit pas
		if(
			is_array($file) === FALSE or
			is_string($file['name']) === FALSE or
			$file['error'] === UPLOAD_ERR_NO_FILE or
			$file['name'] === ''
		) {
			return NULL;
		}

		return basename($file['name']);

	}

	/**
	 * Le fichier d'une page, lu sur le disque sous le type de média `proof-file`. L'application ne le
	 * montre que d'ici, depuis une route qui contrôle le droit de voir le justificatif (R-30) ; l'adresse
	 * publique du stockage le sert à qui connaît son hash, que rien ne publie. Rend NULL pour une page
	 * effacée (D2), dont le justificatif reste sans fichier à montrer, et pour un fichier que le
	 * stockage aurait perdu.
	 */
	public static function getContent(File $eFile): ?string {

		$eFile->expects(['hash']);

		if($eFile['hash'] === NULL) {
			return NULL;
		}

		$path = \storage\DriverLib::directory().'/'.new \media\ProofFileUi()->getBasenameByHash($eFile['hash']);

		if(is_file($path) === FALSE) {
			return NULL;
		}

		$content = file_get_contents($path);

		return ($content === FALSE) ? NULL : $content;

	}

	/**
	 * Écrit dans `$file` le justificatif tel qu'il se télécharge : une page seule telle qu'elle a été
	 * déposée, plusieurs assemblées en un PDF. Rend FALSE quand ses fichiers sont effacés, ou quand aucune
	 * des pages à assembler ne se lit.
	 *
	 * `$cFileUnread` reçoit les pages que l'assemblage n'a pas lues (`writePdf()`), et la page seule qui est
	 * abîmée ou que le stockage a perdue.
	 */
	public static function write(Proof $eProof, string $file, ?\Collection $cFileUnread = NULL): bool {

		$eProof->expects(['files', 'cFile']);

		$cFile = $eProof['cFile']->find(fn($eFile) => $eFile['hash'] !== NULL);

		if($cFile->empty()) {
			return FALSE;
		}

		if($eProof['files'] > 1) {
			return self::writePdf($cFile, $file, $cFileUnread);
		}

		$content = self::getContent($cFile->first());

		if(
			$cFileUnread !== NULL and
			($content === NULL or self::isDamaged($content))
		) {
			$cFileUnread[] = $cFile->first();
		}

		if($content === NULL) {
			return FALSE;
		}

		file_put_contents($file, $content);

		return TRUE;

	}

	/**
	 * La politique d'ImageMagick des serveurs interdit d'écrire un PDF, d'où l'écriture à la main. Elle
	 * se fait page après page dans un fichier, les décalages comptés au fil : quinze pages PNG en RGB
	 * dépassent ensemble la mémoire que cette même politique accorde.
	 *
	 * Une page abîmée, ou que le stockage a perdue, est sautée, et les autres restent. Rend FALSE quand il
	 * n'en reste aucune, le fichier écrit n'ayant alors pas de page.
	 *
	 * `$cFileUnread` reçoit les pages sautées, à charge pour l'appelant de les signaler. Sans elle, un PNG
	 * qu'Imagick refuse alors que tous ses blocs sont justes n'est pas sauté : l'exception remonte. Il dépasse
	 * le plus souvent une limite d'Imagick et s'ouvre ailleurs, et le PDF le perdrait sans que personne le sache.
	 */
	public static function writePdf(\Collection $cFile, string $file, ?\Collection $cFileUnread = NULL): bool {

		$handle = fopen($file, 'wb');

		$offsets = [];
		$position = 0;

		$write = function(string $data) use($handle, &$position): void {
			fwrite($handle, $data);
			$position += strlen($data);
		};

		$write("%PDF-1.4\n%\xE2\xE3\xCF\xD3\n");

		$pages = [];
		$object = 3;

		foreach($cFile as $eFile) {

			$content = self::getContent($eFile);

			try {

				$image = ($content === NULL) ? NULL : match($eFile['type']) {
					File::JPEG => self::getPdfJpeg($content),
					File::PNG => self::getPdfPng($content),
				};

			} catch(\ImagickException $exception) {

				if($cFileUnread === NULL) {
					throw $exception;
				}

				$image = NULL;

			}

			unset($content);

			if($image === NULL) {

				if($cFileUnread !== NULL) {
					$cFileUnread[] = $eFile;
				}

				continue;

			}

			// Le grand côté d'une page A4, 842 points. Une image allongée garde la densité d'une photo à sa taille de
			// lecture, sur une page plus longue : tenue dans une page A4, elle n'y serait qu'une bande illisible.
			$scale = max(
				842 / max($image['width'], $image['height']),
				self::getPhotoRatio($image['width'], $image['height']) * 842 / ProofSetting::PHOTO_SIZE
			);
			$width = round($image['width'] * $scale, 2);
			$height = round($image['height'] * $scale, 2);

			$stream = 'q '.$width.' 0 0 '.$height.' 0 0 cm /Im0 Do Q';

			$offsets[$object] = $position;
			$write($object." 0 obj\n<< /Type /XObject /Subtype /Image /Width ".$image['width'].' /Height '.$image['height'].' '.$image['dictionary'].' /Length '.strlen($image['data'])." >>\nstream\n");
			$write($image['data']);
			$write("\nendstream\nendobj\n");

			unset($image['data']);

			$offsets[$object + 1] = $position;
			$write(($object + 1)." 0 obj\n<< /Length ".strlen($stream)." >>\nstream\n".$stream."\nendstream\nendobj\n");

			$offsets[$object + 2] = $position;
			$write(($object + 2)." 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ".$width.' '.$height.'] /Rotate '.$image['rotate'].' /Resources << /XObject << /Im0 '.$object.' 0 R >> >> /Contents '.($object + 1)." 0 R >>\nendobj\n");

			$pages[] = ($object + 2).' 0 R';
			$object += 3;

		}

		$offsets[1] = $position;
		$write("1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n");

		$offsets[2] = $position;
		$write("2 0 obj\n<< /Type /Pages /Kids [".implode(' ', $pages).'] /Count '.count($pages)." >>\nendobj\n");

		ksort($offsets);

		$xref = $position;
		$write("xref\n0 ".$object."\n0000000000 65535 f \n");

		foreach($offsets as $offset) {
			$write(sprintf("%010d 00000 n \n", $offset));
		}

		$write("trailer\n<< /Size ".$object." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n");

		fclose($handle);

		return ($pages !== []);

	}

	private static function getPdfJpeg(string $content): ?array {

		$jpeg = self::readJpeg($content);

		if($jpeg === NULL) {
			return NULL;
		}

		$colorSpace = match($jpeg['colorspace']) {
			\Imagick::COLORSPACE_GRAY => '/ColorSpace /DeviceGray',
			// Un JPEG CMYK d'Adobe, la quasi-totalité, stocke ses composantes inversées.
			\Imagick::COLORSPACE_CMYK => '/ColorSpace /DeviceCMYK /Decode [1 0 1 0 1 0 1 0]',
			default => '/ColorSpace /DeviceRGB',
		};

		$exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode(substr($content, 0, 65536)));

		$rotate = match($exif['Orientation'] ?? 1) {
			3, 4 => 180,
			5, 6 => 90,
			7, 8 => 270,
			default => 0,
		};

		return [
			'width' => $jpeg['width'],
			'height' => $jpeg['height'],
			'dictionary' => $colorSpace.' /BitsPerComponent 8 /Filter /DCTDecode',
			'rotate' => $rotate,
			'data' => $content,
		];

	}

	private static function getPdfPng(string $content): ?array {

		try {
			// Un PNG en gris ou en palette est assemblé en couleurs, ce qui le rouvre
			$image = self::readImage($content, isReopened: in_array(ord(substr($content, 25, 1)), self::PNG_COLORS, TRUE) === FALSE);
		} catch(\ImagickException $exception) {

			if(self::isPngIntact($content)) {
				throw $exception;
			}

			return NULL;

		}

		$image->setImageBackgroundColor('white');
		$image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
		$image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
		$image->setImageFormat('png');
		$image->setOption('png:color-type', '2');
		$image->setOption('png:bit-depth', '8');
		$image->setInterlaceScheme(\Imagick::INTERLACE_NO);

		$png = $image->getImageBlob();

		$image->clear();

		$width = unpack('N', substr($png, 16, 4))[1];
		$height = unpack('N', substr($png, 20, 4))[1];

		$data = '';
		$offset = 8;

		while($offset < strlen($png)) {

			$length = unpack('N', substr($png, $offset, 4))[1];
			$type = substr($png, $offset + 4, 4);

			if($type === 'IDAT') {
				$data .= substr($png, $offset + 8, $length);
			}

			$offset += 12 + $length;

		}

		return [
			'width' => $width,
			'height' => $height,
			'dictionary' => '/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 3 /BitsPerComponent 8 /Columns '.$width.' >>',
			'rotate' => 0,
			'data' => $data,
		];

	}

	/**
	 * Imagick refuse avec le même code un PNG abîmé et un PNG qui dépasse ses limites. Le fichier les
	 * distingue : chacun de ses blocs se termine par la somme de contrôle de son contenu.
	 */
	private static function isPngIntact(string $content): bool {

		$size = strlen($content);
		$offset = 8;

		while($offset + 12 <= $size) {

			$length = unpack('N', substr($content, $offset, 4))[1];

			if($offset + 12 + $length > $size) {
				return FALSE;
			}

			$chunk = substr($content, $offset + 4, 4 + $length);

			if(crc32($chunk) !== unpack('N', substr($content, $offset + 8 + $length, 4))[1]) {
				return FALSE;
			}

			if(str_starts_with($chunk, 'IEND')) {
				return TRUE;
			}

			$offset += 12 + $length;

		}

		return FALSE;

	}

}
?>

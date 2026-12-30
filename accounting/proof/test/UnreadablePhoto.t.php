<?php
namespace proof;

/**
 * Une photo abîmée, qui garde les premiers octets d'un JPEG et que rien n'ouvre :
 * - au dépôt, elle est refusée comme un fichier incomplet, seule ou en page de plus, et rien n'est
 *   écrit ; un JPEG valable passe, quels que soient ses couleurs, son encodage et ce que le téléphone y ajoute ;
 * - déjà stockée, elle est sautée à l'assemblage, qui garde les autres pages ; un justificatif dont
 *   aucune page ne s'ouvre n'a rien à télécharger ;
 * - l'archive des justificatifs aboutit, porte à côté du PDF chaque page qui n'y est pas, et son tableau ne
 *   nomme que des fichiers présents, avec le rang des pages à vérifier.
 *
 * Un PNG ou un JPEG en gris plus large ou plus haut que ce que la machine permet à Imagick :
 * - au dépôt, il est refusé avec ses dimensions, seul ou en page de plus ;
 * - déjà stocké, un PNG n'est jamais sauté en silence : l'erreur remonte, sauf à l'archive, qui le porte à côté.
 * Dans ces bornes, un PNG que le serveur n'arrive pas à réduire est gardé tel quel, et une image allongée garde
 * assez de largeur pour être lue, au stockage comme sur la page de son PDF.
 *
 * L'e-mail et l'API passent par la même chaîne : leurs refus sont dans `EmailRefusal.t.php` et
 * `ProofApi.t.php`.
 *
 * Les images sont fabriquées ici. Une page abîmée se stocke en réécrivant, sur le disque, le fichier
 * qu'un dépôt valable vient d'y poser : le dépôt la refuse désormais.
 *
 * Lancement : dev/test package=proof file=UnreadablePhoto
 */
class UnreadablePhotoTest extends ProofFixtureTest {

	/** Un segment EXIF qui ne porte que l'orientation 6, celle d'une photo prise téléphone tourné. */
	const EXIF_ROTATED = "Exif\x00\x00"."MM\x00\x2A\x00\x00\x00\x08"."\x00\x01"."\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00"."\x00\x00\x00\x00";

	/** Ce qu'une photo abîmée peut être, tant que ses trois premiers octets restent ceux d'un JPEG. */
	private static function getDamaged(): array {

		$jpeg = self::getImage('jpeg');
		$frame = strpos($jpeg, "\xFF\xC0");

		return [
			'des octets quelconques' => "\xFF\xD8\xFF".str_repeat('x', 100),
			'un JPEG coupé avant ses dimensions' => substr($jpeg, 0, $frame),
			'un JPEG coupé juste après ses dimensions' => substr($jpeg, 0, $frame + 19),
			'des dimensions nulles' => substr($jpeg, 0, $frame + 5)."\x00\x00\x00\x00".substr($jpeg, $frame + 9),
			'trente-six composantes' => substr($jpeg, 0, $frame + 9)."\x24".substr($jpeg, $frame + 10),
			// Imagick lève pour celui-ci comme pour une photo trop grande, sous un autre code
			'un en-tête aux dimensions démesurées, puis plus rien' => "\xFF\xD8\xFF\xC0\x00\x0B\x08\xFF\xFF\xFF\xFF\x01\x01\x11\x00",
			'des dimensions démesurées et trente-six composantes' => substr($jpeg, 0, $frame + 5)."\xFF\xFF\xFF\xFF\x24".substr($jpeg, $frame + 10),
		];

	}

	/** Les JPEG qui s'ouvrent, avec l'espace de couleur que leur page porte dans le PDF. */
	private static function getValid(): array {

		$jpeg = self::getImage('jpeg');

		return [
			'une photo en RGB' => [$jpeg, '/DeviceRGB'],
			'une photo en niveaux de gris' => [self::getJpeg(fn(\Imagick $image) => $image->transformImageColorspace(\Imagick::COLORSPACE_GRAY)), '/DeviceGray'],
			'une photo CMJN' => [self::getJpeg(fn(\Imagick $image) => $image->transformImageColorspace(\Imagick::COLORSPACE_CMYK)), '/DeviceCMYK /Decode [1 0 1 0 1 0 1 0]'],
			'une photo progressive' => [self::getJpeg(fn(\Imagick $image) => $image->setInterlaceScheme(\Imagick::INTERLACE_JPEG)), '/DeviceRGB'],
			'une photo de téléphone tourné' => ["\xFF\xD8\xFF\xE1".pack('n', strlen(self::EXIF_ROTATED) + 2).self::EXIF_ROTATED.substr($jpeg, 2), '/DeviceRGB'],
			'une photo suivie des données du fabricant' => [self::getImage('jpeg').'données du fabricant', '/DeviceRGB'],
			'une photo aux octets de trop entre deux segments' => [substr($jpeg, 0, 20).'abcdef'.substr($jpeg, 20), '/DeviceRGB'],
		];

	}

	private static function getJpeg(\Closure $change): string {

		$image = new \Imagick();
		$image->newPseudoImage(120, 80, 'gradient:#4a7c2f-#f2e8cf');
		$image->setImageFormat('jpeg');
		$image->setImageProperty('comment', bin2hex(random_bytes(8)));
		$change($image);

		$content = $image->getImageBlob();
		$image->clear();

		return $content;

	}

	private function addPage(Proof $eProof, string $content): \FailWatch {

		$eFile = new File([
			'proof' => ProofLib::getById($eProof['id'], Proof::getSelection()),
		]);

		$fw = new \FailWatch();

		$eFile->build(['content'], ['content' => $content], new \PropertyList('create', 'page'));

		if($fw->ok()) {
			FileLib::create($eFile);
		}

		return $fw;

	}

	/**
	 * Un justificatif stocké dont chaque page abîmée l'est sur le disque. Une page NULL est une photo lisible,
	 * une page FALSE un fichier que le stockage a perdu.
	 */
	private function store(array $pages, string $name = 'ticket.jpg'): Proof {

		$eProof = $this->depositOk(self::getImage('jpeg'), $name);

		for($page = 2; $page <= count($pages); $page++) {
			$this->assertTrue($this->addPage($eProof, self::getImage('jpeg'))->ok(), 'décor : la page '.$page.' s\'ajoute');
		}

		$eProof = $this->reload($eProof);
		$eProof['cFile'] = FileLib::getByProof($eProof);

		$this->assertEquals(count($pages), $eProof['files'], 'décor : le justificatif a ses '.count($pages).' pages');

		foreach($eProof['cFile'] as $eFile) {

			$content = $pages[$eFile['position'] - 1];

			if($content === NULL) {
				continue;
			}

			$path = \storage\DriverLib::directory().'/'.new \media\ProofFileUi()->getBasenameByHash($eFile['hash']);

			if($content === FALSE) {
				unlink($path);
				continue;
			}

			file_put_contents($path, $content);

			// Hors build() : le décor pose le type d'une page dont il a remplacé le fichier
			if(FileLib::detectType($content) === Proof::PNG) {
				File::model()->update($eFile, ['type' => File::PNG]);
				$eFile['type'] = File::PNG;
			}

		}

		return $eProof;

	}

	/** Ce que `FileLib::write()` rend, puis le fichier écrit et son nombre de pages lu par Ghostscript. */
	private function write(Proof $eProof): array {

		$file = tempnam(sys_get_temp_dir(), 'proof-test');

		try {
			$written = FileLib::write($eProof, $file);
			return [$written, file_get_contents($file), $written ? \bank\ImportLib::countPages($file) : NULL];
		} finally {
			unlink($file);
		}

	}

	public function testDamagedPhotoIsRefused(): void {

		$proofs = Proof::model()->count();
		$files = File::model()->count();

		foreach(self::getDamaged() as $what => $content) {

			$this->assertEquals(Proof::JPEG, FileLib::detectType($content), $what.' : reconnu comme un JPEG');

			[, $fw] = $this->deposit($content, 'ticket.jpg');

			$this->assertEquals(['File::content.truncated'], array_column($fw->get(), 1), $what.' : refusé comme un fichier incomplet');

		}

		$this->assertEquals([$proofs, $files], [Proof::model()->count(), File::model()->count()], 'aucun refus n\'écrit');

	}

	public function testDamagedPageIsRefused(): void {

		$eProof = $this->depositOk(self::getImage('jpeg'), 'ticket.jpg');

		foreach(self::getDamaged() as $what => $content) {
			$this->assertEquals(['File::content.truncated'], array_column($this->addPage($eProof, $content)->get(), 1), $what.' : refusé en page de plus');
		}

		$this->assertEquals(1, $this->reload($eProof)['files'], 'le justificatif garde sa seule page');
		$this->assertTrue($this->addPage($eProof, self::getImage('jpeg'))->ok(), 'et prend ensuite une page lisible');

	}

	public function testTooLargePngIsRefused(): void {

		$proofs = Proof::model()->count();

		foreach([[1200, self::IMAGE_SIDE + 1], [self::IMAGE_SIDE + 1, 1200]] as [$width, $height]) {

			$what = 'un PNG de '.$width.' x '.$height;

			[, $fw] = self::playWithImageLimits(fn() => $this->deposit(self::getPlainPng($width, $height), 'capture.png'));

			$fails = $fw->get();

			$this->assertEquals([['File::content.dimensions', ['width' => $width, 'height' => $height]]], array_map(fn(array $fail) => array_slice($fail, 1, 2), $fails), $what.' : refusé avec ses dimensions');

		}

		$this->assertEquals($proofs, Proof::model()->count(), 'aucun refus n\'écrit');

		$message = AlertUi::getError('File::content.dimensions')(width: 1200, height: 5001);

		$this->assertTrue(str_contains($message, \util\TextUi::number(1200)) and str_contains($message, \util\TextUi::number(5001)), 'le message dit les dimensions, lu : '.$message);

		$eProof = $this->depositOk(self::getImage('jpeg'), 'ticket.jpg');
		$fw = self::playWithImageLimits(fn() => $this->addPage($eProof, self::getPlainPng(1200, self::IMAGE_SIDE + 1)));

		$this->assertEquals(['File::content.dimensions'], array_column($fw->get(), 1), 'refusé aussi en page de plus');
		$this->assertEquals(1, $this->reload($eProof)['files'], 'le justificatif garde sa seule page');

	}

	public function testTooLargeJpegIsRefusedWithItsDimensions(): void {

		$proofs = Proof::model()->count();

		foreach([[1200, self::IMAGE_SIDE + 1], [self::IMAGE_SIDE + 1, 1200]] as [$width, $height]) {

			$what = 'un JPEG en gris de '.$width.' x '.$height;
			$jpeg = self::getPlainJpeg($width, $height, isGray: TRUE);

			[, $fw] = self::playWithImageLimits(fn() => $this->deposit($jpeg, 'photo.jpg'));

			$fails = $fw->get();

			$this->assertEquals(['File::content.dimensions'], array_column($fails, 1), $what.' : refusé, mais pas comme un fichier incomplet');
			$this->assertEquals([$width, $height], [$fails[0][2]['width'] ?? NULL, $fails[0][2]['height'] ?? NULL], $what.' : avec ses dimensions');

		}

		$this->assertEquals($proofs, Proof::model()->count(), 'aucun refus n\'écrit');

		[, $fw] = self::playWithImageLimits(fn() => $this->deposit(self::getPlainJpeg(1200, self::IMAGE_SIDE, isGray: TRUE), 'photo.jpg'));

		$this->assertEquals([], $fw->get(), 'au côté permis, il est accepté');

	}

	/** Le PDF recopie un JPEG sans le décoder : en couleurs, Imagick en lit l'en-tête à toute taille. */
	public function testTooLargeColorJpegIsKeptAndAssembled(): void {

		$jpeg = self::getPlainJpeg(1200, self::IMAGE_SIDE + 1);

		[$eProof, $pdf, $pages] = self::playWithImageLimits(function() use($jpeg): array {

			$eProof = $this->addFiles($this->depositOk($jpeg, 'photo.jpg'));
			[, $pdf, $pages] = $this->write($eProof);

			return [$eProof, $pdf, $pages];

		});

		$this->assertTrue(FileLib::getContent($eProof['cFile']->first()) === $jpeg, 'gardé tel quel');
		$this->assertEquals(2, $pages, 'le PDF a ses deux pages');
		$this->assertTrue(str_contains($pdf, $jpeg), 'dont la sienne, recopiée');

	}

	private static function getPlainJpeg(int $width, int $height, bool $isGray = FALSE): string {

		return self::getJpeg(function(\Imagick $image) use($width, $height, $isGray): void {

			$image->scaleImage($width, $height);

			if($isGray) {
				$image->transformImageColorspace(\Imagick::COLORSPACE_GRAY);
			}

		});

	}

	public function testPngTheServerCannotReduceIsKept(): void {

		// Une capture de téléphone, une photo, puis l'image la plus grande permise, quand Imagick n'a plus de quoi lire
		foreach([[1290, 2796], [3000, 4000], [self::IMAGE_SIDE, self::IMAGE_SIDE]] as [$width, $height]) {

			$what = 'un PNG de '.$width.' x '.$height;
			$png = self::getPlainPng($width, $height);

			[$reduced, [$eProof, $fw]] = self::playWithImageLimits(fn() => [FileLib::reducePhoto($png), $this->deposit($png, 'capture.png')], isExhausted: TRUE);

			$this->assertTrue($reduced === $png, $what.' : décor, la réduction échoue');
			$this->assertEquals([], $fw->get(), $what.' : accepté');
			$this->assertTrue($fw->ok() and $this->getContent($eProof) === $png, $what.' : gardé tel quel');

		}

		$eProof = $this->depositOk(self::getImage('jpeg'), 'ticket.jpg');
		$fw = self::playWithImageLimits(fn() => $this->addPage($eProof, self::getPlainPng(1290, 2797)), isExhausted: TRUE);

		$this->assertEquals([], $fw->get(), 'accepté aussi en page de plus');

		$eProof = $this->reload($eProof);
		$eProof['cFile'] = FileLib::getByProof($eProof);

		[, $pdf, $pages] = $this->write($eProof);

		$this->assertEquals(2, $pages, 'et le PDF a ses deux pages');
		$this->assertTrue(str_contains($pdf, '/Width 1290 /Height 2797'), 'dont le PNG, à sa taille');

	}

	public function testTheLimitIsReadOnTheMachine(): void {

		$png = self::getPlainPng(1200, 5001);

		foreach([5000 => ['File::content.dimensions'], 5001 => []] as $side => $fails) {

			[, $fw] = self::playWithImageLimits(fn() => $this->deposit($png, 'capture.png'), $side, isExhausted: TRUE);

			$this->assertEquals($fails, array_column($fw->get(), 1), 'un PNG de 1200 x 5001, là où le plus grand côté est de '.$side);

		}

	}

	/** Largeur et hauteur déposées, puis stockées, et la page du PDF en points : une page A4 en fait 842 de haut. */
	public function testLargePngIsStoredAndAssembledLegibly(): void {

		foreach([
			// La plus haute capture qu'Imagick ouvre, puis un ticket déroulé, plus large
			[[1200, self::IMAGE_SIDE], [1200, self::IMAGE_SIDE], '404.16 1684'],
			[[2000, self::IMAGE_SIDE], [1400, 3500], '471.52 1178.8'],
			// Une photo ordinaire, puis une petite image allongée, qui tiennent dans une page A4
			[[3000, 4000], [1875, 2500], '631.5 842'],
			[[800, 100], [800, 100], '842 105.25'],
		] as [[$width, $height], $expected, $page]) {

			$what = 'un PNG de '.$width.' x '.$height;

			$eProof = self::playWithImageLimits(fn() => $this->depositOk(self::getPlainPng($width, $height), 'capture.png'));

			$this->assertEquals($expected, array_values(unpack('N2', substr($this->getContent($eProof), 16, 8))), $what.' : sa taille une fois stocké');

			[, $pdf] = $this->write($this->addFiles($eProof));

			$this->assertTrue(str_contains($pdf, '/MediaBox [0 0 '.$page.']'), $what.' : sa page, lue : '.(preg_match('/MediaBox \[[^\]]*\]/', $pdf, $match) === 1 ? $match[0] : 'aucune'));

		}

	}

	/** Un justificatif d'un seul PNG se télécharge tel quel : une photo de plus le fait assembler. */
	private function addFiles(Proof $eProof): Proof {

		$this->assertTrue($this->addPage($eProof, self::getImage('jpeg'))->ok(), 'décor : une page de plus');

		$eProof = $this->reload($eProof);
		$eProof['cFile'] = FileLib::getByProof($eProof);

		return $eProof;

	}

	/** Imagick a 100 Mio : il ouvre une fois ce PNG en gris ou en palette, et l'assemblage en couleurs le rouvre. */
	public function testAPageTooLargeToAssembleRetainsNothing(): void {

		foreach([0 => 'en gris', 3 => 'en palette'] as $color => $what) {

			$eProof = $this->store([NULL, self::getPlainPng(2700, 2700, $color)]);

			[$isRefused, $retained] = self::playWithImageLimits(function() use($eProof): array {

				$before = \Imagick::getResource(\Imagick::RESOURCETYPE_DISK);

				try {
					$this->write($eProof);
					$isRefused = FALSE;
				} catch(\ImagickException) {
					$isRefused = TRUE;
				}

				return [$isRefused, \Imagick::getResource(\Imagick::RESOURCETYPE_DISK) - $before];

			}, disk: 100 * 1024 * 1024);

			$this->assertTrue($isRefused, 'un PNG '.$what.' : décor, il ne tient pas deux fois');
			$this->assertEquals(0, $retained, 'un PNG '.$what.' : rien ne reste retenu');

		}

	}

	public function testValidPhotosAreKeptAndAssembled(): void {

		$valid = self::getValid();

		$eProof = $this->depositOk(self::getImage('jpeg'), 'ticket.jpg');

		foreach($valid as $what => [$content]) {
			$fw = $this->addPage($eProof, $content);
			$this->assertTrue($fw->ok(), $what.' : acceptée : '.json_encode($fw->get()));
		}

		$eProof = $this->reload($eProof);
		$eProof['cFile'] = FileLib::getByProof($eProof);

		[$written, $pdf, $pages] = $this->write($eProof);

		$this->assertTrue($written, 'le justificatif s\'écrit');
		$this->assertEquals(count($valid) + 1, $pages, 'avec toutes ses pages');

		foreach($valid as $what => [$content, $colorSpace]) {

			$position = strpos($pdf, $content);

			$this->assertTrue($position !== FALSE, $what.' : recopiée telle quelle');

			$dictionary = substr($pdf, 0, (int)$position);
			$dictionary = substr($dictionary, (int)strrpos($dictionary, ' 0 obj'));

			$this->assertTrue(str_contains($dictionary, '/Width 120 /Height 80 /ColorSpace '.$colorSpace.' /BitsPerComponent'), $what.' : ses dimensions et ses couleurs : '.substr($dictionary, 0, 200));

		}

	}

	public function testDamagedPageIsSkipped(): void {

		$png = self::getImage('png');
		$middle = intdiv(strlen($png), 2);

		$damaged = self::getDamaged() + [
			'un PNG coupé dans son en-tête' => substr($png, 0, 40),
			'un PNG coupé à la moitié' => substr($png, 0, $middle),
			'un PNG abîmé au milieu, sa fin intacte' => substr($png, 0, $middle)."\x00\x00\x00\x00\x00\x00\x00\x00".substr($png, $middle + 8),
		];

		foreach($damaged as $what => $content) {

			$eProof = $this->store([NULL, $content, NULL]);

			$contents = $eProof['cFile']->makeArray(fn(File $eFile) => FileLib::getContent($eFile));

			$this->assertEquals($content, $contents[1], $what.' : décor, la page 2 est abîmée sur le disque');

			[$written, $pdf, $pages] = $this->write($eProof);

			$this->assertTrue($written, $what.' : le justificatif s\'écrit');
			$this->assertEquals(2, $pages, $what.' : sans la page abîmée');
			$this->assertTrue(str_contains($pdf, $contents[0]) and str_contains($pdf, $contents[2]), $what.' : avec les deux autres');

		}

	}

	public function testIntactPageIsNeverSkipped(): void {

		$png = self::getPlainPng(1200, self::IMAGE_SIDE + 1);

		$eProof = $this->store([NULL, $png]);

		$this->assertEquals([File::JPEG, File::PNG], array_values($eProof['cFile']->getColumn('type')), 'décor : une photo puis le PNG');
		$this->assertTrue(FileLib::getContent($eProof['cFile']->last()) === $png, 'décor : le PNG est stocké tel quel');

		try {
			[, , $pages] = self::playWithImageLimits(fn() => $this->write($eProof));
			$this->assertTrue(FALSE, 'l\'assemblage lève une erreur, lu : '.json_encode($pages).' page');
		} catch(\ImagickException) {
			$this->assertTrue(TRUE, 'l\'assemblage lève une erreur');
		}

	}

	public function testNoReadablePageHasNothingToDownload(): void {

		$this->connectAuthor();

		$damaged = array_values(self::getDamaged());

		$eProof = $this->store([$damaged[0], $damaged[2]]);

		// Un justificatif qui s'écrirait serait envoyé par la route dans la sortie du test, qu'il rendrait illisible
		if($this->assertFalse($this->write($eProof)[0], 'aucune page à écrire') === FALSE) {
			return;
		}

		$action = $this->runPage('download', 'GET', ['id' => $eProof['id']], 'proof/proof');

		$this->assertTrue($action instanceof \NotExistsAction, 'le téléchargement répond comme pour un fichier effacé, lu : '.$action::class);

	}

	public function testExportKeepsTheOtherProofs(): void {

		$eFinancialYear = $this->getFinancialYear();

		if($this->assertDecorPresent($eFinancialYear->notEmpty(), 'la structure du décor porte un exercice ouvert qui contient le jour du test') === FALSE) {
			return;
		}

		$damaged = array_values(self::getDamaged());
		$large = self::getPlainPng(1200, self::IMAGE_SIDE + 1);

		$png = self::getImage('png');
		$pngDamaged = substr($png, 0, 60)."\x00\x00\x00\x00\x00\x00\x00\x00".substr($png, 68);

		$this->assertFalse(FileLib::isTruncated($pngDamaged), 'décor : le PNG abîmé au milieu garde sa fin');

		$eProofPdf = $this->depositOk(NULL, 'facture.pdf');
		$eProofPartial = $this->store([NULL, $damaged[4]], 'partiel.jpg');
		$eProofNamesake = $this->depositOk(self::getImage('jpeg'), 'partiel page 2.jpg');
		$eProofNone = $this->store([$damaged[0], $damaged[2]], 'illisible.jpg');
		$eProofLarge = $this->store([NULL, $large, NULL], 'longue.jpg');
		$eProofLost = $this->store([NULL, FALSE], 'perdue.jpg');
		$eProofSingle = $this->store([$damaged[0]], 'seule.jpg');
		$eProofSinglePng = $this->store([$pngDamaged], 'capture.jpg');
		$eProofSingleLost = $this->store([FALSE], 'disparue.jpg');
		$eProofPhoto = $this->depositOk(self::getImage('jpeg'), 'photo.jpg');

		$day = \Clock::date();
		$prefix = substr($day, 0, 7).'/'.$day.' ';

		// Pour chaque justificatif, ses fichiers dans l'archive et ses pages à vérifier
		$expected = [
			$eProofPdf['id'] => [['facture.pdf'], ''],
			$eProofPartial['id'] => [['partiel.pdf', 'partiel page 2 (2).jpg'], '2'],
			$eProofNamesake['id'] => [['partiel page 2.jpg'], ''],
			$eProofNone['id'] => [['illisible page 1.jpg', 'illisible page 2.jpg'], '1, 2'],
			$eProofLarge['id'] => [['longue.pdf', 'longue page 2.png'], '2'],
			$eProofLost['id'] => [['perdue.pdf'], '2'],
			$eProofSingle['id'] => [['seule.jpg'], '1'],
			$eProofSinglePng['id'] => [['capture.jpg'], '1'],
			$eProofSingleLost['id'] => [[], '1'],
			$eProofPhoto['id'] => [['photo.jpg'], ''],
		];

		$cProof = ExportLib::getByFinancialYear($eFinancialYear, ProofUi::p('folder')->values)
			->find(fn(Proof $eProof) => isset($expected[$eProof['id']]));

		$this->assertEquals(array_keys($expected), $cProof->getIds(), 'décor : l\'export prend les dix justificatifs');

		$lines = [];

		$getCsv = function(\Collection $cProof) use(&$lines): string {

			$lines = new ProofUi()->getCsv($cProof);

			return \util\CsvLib::toCsv($lines);

		};

		$file = self::playWithImageLimits(fn() => ExportLib::build($cProof, $getCsv));

		try {

			$archive = new \PharData($file);
			$root = 'phar://'.$file.'/';

			$contents = [];

			foreach(new \RecursiveIteratorIterator($archive) as $entry) {
				$contents[substr($entry->getPathname(), strlen($root))] = file_get_contents($entry->getPathname());
			}

			unset($archive);

		} finally {
			unlink($file);
		}

		$this->assertEquals(\util\CsvLib::toCsv($lines), $contents[ExportLib::CSV] ?? NULL, 'le tableau est celui de l\'archive');
		$this->assertEquals(['Fichier', 'Pages à vérifier', 'Nom d\'origine'], array_slice($lines[0], 0, 3), 'il a la colonne des pages à vérifier, à côté du fichier');
		$this->assertEquals(count($expected) + 1, count($lines), 'une ligne par justificatif');

		$named = [];

		foreach(array_values($expected) as $position => [$files, $pages]) {

			$paths = array_map(fn(string $path) => $prefix.$path, $files);
			array_push($named, ...$paths);

			$this->assertEquals([implode(' | ', $paths), $pages], array_slice($lines[$position + 1], 0, 2), 'ses fichiers et ses pages à vérifier, lu : '.json_encode($lines[$position + 1]));
			$this->assertEquals([], array_values(array_diff($paths, array_keys($contents))), 'chaque fichier nommé est dans l\'archive');

		}

		$this->assertEquals([], array_values(array_diff(array_keys($contents), $named, [ExportLib::CSV])), 'et l\'archive n\'a aucun fichier que le tableau ne nomme pas');

		$this->assertEquals($this->getContent($eProofPdf), $contents[$prefix.'facture.pdf'] ?? NULL, 'le PDF déposé avant y est entier');
		$this->assertEquals($this->getContent($eProofPhoto), $contents[$prefix.'photo.jpg'] ?? NULL, 'la photo déposée après aussi');
		$this->assertEquals($this->getContent($eProofNamesake), $contents[$prefix.'partiel page 2.jpg'] ?? NULL, 'la page à part n\'écrase pas le fichier qui a déjà son nom');

		$partial = $contents[$prefix.'partiel.pdf'] ?? '';

		$this->assertTrue(str_contains($partial, FileLib::getContent($eProofPartial['cFile']->first())), 'le PDF garde la page lisible');
		$this->assertEquals(1, substr_count($partial, '/Type /Page '), 'et elle seule');
		$this->assertEquals(2, substr_count($contents[$prefix.'longue.pdf'] ?? '', '/Type /Page '), 'comme les deux pages autour du PNG trop grand');

		foreach([
			'partiel page 2 (2).jpg' => $damaged[4],
			'illisible page 1.jpg' => $damaged[0],
			'illisible page 2.jpg' => $damaged[2],
			'longue page 2.png' => $large,
			'seule.jpg' => $damaged[0],
			'capture.jpg' => $pngDamaged,
		] as $path => $content) {
			$this->assertTrue(($contents[$prefix.$path] ?? NULL) === $content, $path.' : la page telle qu\'elle est stockée');
		}

	}

}
?>

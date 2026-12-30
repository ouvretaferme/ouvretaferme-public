<?php
namespace proof;

/**
 * L'export des justificatifs d'un exercice en un ZIP (R-29), sur la page Justificatifs, offre perdue
 * comprise (CL-44).
 *
 * Le ZIP d'un exercice suit ce que le justificatif justifie (G2-5), et non sa date de conservation :
 * un ticket de septembre déposé en octobre part avec l'exercice clos en septembre. L'effacement garde
 * sa propre règle (`ProofLib::applyStored()`), comptée depuis le dépôt : l'archive ne change rien à ce
 * qui s'efface. Les fichiers sont rangés par mois de la date du justificatif, ou de son dépôt quand
 * aucune date n'est lue ni saisie (G3-10), ceux d'un dossier dans un répertoire au nom du dossier
 * (DO-9), et nommés par cette date et leur nom d'origine. Un tableau
 * `justificatifs.csv` porte ce que le justificatif dit de lui-même et relie chaque fichier à ses
 * rattachements.
 *
 * Un justificatif de plusieurs pages part en un PDF. Une page que l'assemblage ne lit pas part à côté, telle
 * qu'elle est stockée : elle s'ouvre parfois ailleurs, et l'archive ne perd rien de ce qui est gardé. Le
 * tableau nomme les fichiers réellement écrits, et le rang de chaque page à vérifier.
 *
 * Une structure sans aucun exercice, qui tient ses justificatifs sans tenir sa comptabilité ou avant son premier
 * exercice, télécharge les siens par année civile de leur date, ou de leur dépôt sans date : rien d'autre ne
 * découpe ses justificatifs, et ses rattachements ne nomment aucun exercice. Le contenu et les chemins restent
 * ceux de l'archive d'un exercice.
 *
 * L'archive s'écrit sur le disque, un fichier à la fois : un exercice peut porter des centaines de
 * fichiers de plusieurs mégaoctets, qui ne tiennent pas ensemble en mémoire.
 */
class ExportLib {

	const CSV = 'justificatifs.csv';

	/**
	 * Les justificatifs de l'exercice avec leurs rattachements, leur chemin dans l'archive
	 * (`exportPath`) et le total de leur TVA (`vat`, NULL sans ventilation), dans l'ordre de leur
	 * date (`Proof::getDate()`). `$folders` nomme le répertoire de chaque dossier.
	 */
	public static function getByFinancialYear(\financialYear\FinancialYear $eFinancialYear, array $folders): \Collection {

		return self::getByModel(self::applyFinancialYear(new ProofModel(), $eFinancialYear, $eFinancialYear['id'] === \financialYear\FinancialYearLib::getAll()->first()['id']), $folders);

	}

	/**
	 * Les justificatifs d'une année civile, pour une structure sans exercice (`getYears()`), comme ceux d'un
	 * exercice dans `getByFinancialYear()`.
	 */
	public static function getByYear(int $year, array $folders): \Collection {

		return self::getByModel(self::applyYear(new ProofModel(), $year), $folders);

	}

	private static function getByModel(ProofModel $mProof, array $folders): \Collection {

		$cProof = $mProof
			->select(['id', 'name', 'fileName', 'type', 'files', 'status', 'nature', 'date', 'number', 'amount', 'vatByRate', 'thirdPartyName', 'thirdParty' => ['name'], 'folder', 'customFolder' => ['name'], 'createdAt'])
			->sort(new \Sql('COALESCE(m1.date, DATE(m1.createdAt)), m1.id'))
			->getCollection(index: 'id');

		ProofLib::fillLinks($cProof);

		$ccFile = FileLib::getByProofs($cProof->getIds());

		foreach($cProof as $eProof) {
			$eProof['cFile'] = $ccFile->offsetExists($eProof['id']) ? $ccFile[$eProof['id']] : new \Collection();
		}

		$paths = [];

		foreach($cProof as $eProof) {
			$eProof['exportPath'] = self::getPath($eProof, $folders, $paths);
			$eProof['vat'] = ($eProof['vatByRate'] === NULL) ? NULL : round(array_sum(array_column($eProof['vatByRate'], 'amount')), 2);
		}

		return $cProof;

	}

	/**
	 * Les exercices dont le ZIP n'est pas vide, le dernier clos en tête : c'est celui qu'on vient
	 * chercher après une clôture.
	 */
	public static function getFinancialYears(): \Collection {

		$cFinancialYearAll = \financialYear\FinancialYearLib::getAll();
		$eFinancialYearLast = $cFinancialYearAll->first();

		$cFinancialYear = $cFinancialYearAll->find(fn($eFinancialYear) => self::applyFinancialYear(new ProofModel(), $eFinancialYear, $eFinancialYear['id'] === $eFinancialYearLast['id'])->exists());
		$eFinancialYearClosed = $cFinancialYear->find(fn($eFinancialYear) => $eFinancialYear->isClosed(), limit: 1, default: new \financialYear\FinancialYear());

		if($eFinancialYearClosed->empty()) {
			return $cFinancialYear;
		}

		return new \Collection([$eFinancialYearClosed['id'] => $eFinancialYearClosed])->appendCollection($cFinancialYear);

	}

	/**
	 * Les années civiles que porte la date d'un justificatif à archiver, la plus récente en tête, pour une
	 * structure qui n'a aucun exercice. Une année où seul court un contrat d'emprunt ou de location n'en fait
	 * pas partie : aucun exercice ne la borne, et la liste irait sinon jusqu'à une année arbitraire. Aucune
	 * année pour une structure qui a un exercice : son archive se découpe par exercice.
	 */
	public static function getYears(): array {

		if(\financialYear\FinancialYearLib::getAll()->notEmpty()) {
			return [];
		}

		return self::applyArchivable(new ProofModel())
			->select([
				'year' => new \Sql('YEAR(COALESCE(m1.date, DATE(m1.createdAt)))', 'int')
			])
			->group(new \Sql('YEAR(COALESCE(m1.date, DATE(m1.createdAt)))'))
			->sort(['year' => SORT_DESC])
			->getCollection()
			->getColumn('year');

	}

	/**
	 * Un justificatif part avec l'année de sa date, ou à défaut de son dépôt. Un contrat d'emprunt ou de location
	 * vaut en plus pour chaque année qui suit, où il court (DO-9), comme pour chaque exercice qui suit.
	 */
	public static function applyYear(ProofModel $mProof, int $year): ProofModel {

		$date = 'YEAR(COALESCE(m1.date, DATE(m1.createdAt)))';

		$cited = [
			$date.' = '.$year,
			'(m1.folder IN ('.$mProof->format(Proof::LOAN).', '.$mProof->format(Proof::LEASE).') AND '.$date.' <= '.$year.')',
		];

		return self::applyArchivable($mProof->where(new \Sql('('.implode(' OR ', $cited).')', 'bool')));

	}

	/** Sans la corbeille, et seulement si le fichier est encore là. */
	private static function applyArchivable(ProofModel $mProof): ProofModel {

		return $mProof
			->where(new FileModel()->whereProof(new \Sql('m1.id'))->whereHash('!=', NULL)->existsSql())
			->whereStatus('!=', Proof::DELETED);

	}

	/**
	 * Un justificatif part avec l'exercice de ce qu'il justifie : l'exercice de l'écriture, la date de
	 * l'opération bancaire ou de la ligne de caisse. Celui qui ne justifie rien part avec l'exercice
	 * de sa date, ou à défaut de son dépôt, comme celui qui est rangé dans un dossier, fixe ou libre
	 * (DL-7). Un contrat
	 * d'emprunt ou de location vaut en plus pour chaque exercice qui suit sa date, où il court
	 * (DO-9). Le dernier exercice (`$isLast`) prend aussi les dates
	 * postérieures à sa fin, qu'aucun exercice ne porte encore. Sans la corbeille, et seulement si le
	 * fichier est encore là (`applyArchivable()`).
	 */
	public static function applyFinancialYear(ProofModel $mProof, \financialYear\FinancialYear $eFinancialYear, bool $isLast): ProofModel {

		$eFinancialYear->expects(['id', 'startDate', 'endDate']);

		$endDate = $isLast ? NULL : $eFinancialYear['endDate'];

		$date = 'COALESCE(m1.date, DATE(m1.createdAt))';
		$dateIn = $date.' >= '.$mProof->format($eFinancialYear['startDate']).(($endDate === NULL) ? '' : ' AND '.$date.' <= '.$mProof->format($endDate));

		$cited = [
			new OperationModel()
				->where('s1.proof', new \Sql('m1.id'))
				->join(new \journal\OperationModel(), 's1.hash = s2.hash')
				->where('s2.financialYear', $eFinancialYear['id'])
				->existsSql(),
			new CashflowModel()
				->where('s1.proof', new \Sql('m1.id'))
				->join(new \bank\CashflowModel(), 's1.cashflow = s2.id')
				->where('s2.date', '>=', $eFinancialYear['startDate'])
				->where('s2.date', '<=', $endDate, if: $endDate !== NULL)
				->existsSql(),
			new CashModel()
				->where('s1.proof', new \Sql('m1.id'))
				->join(new \cash\CashModel(), 's1.cash = s2.id')
				->where('s2.date', '>=', $eFinancialYear['startDate'])
				->where('s2.date', '<=', $endDate, if: $endDate !== NULL)
				->existsSql(),
			'((NOT '.ProofLib::getAttachedSql().' OR m1.folder IS NOT NULL OR m1.customFolder IS NOT NULL) AND '.$dateIn.')',
			'(m1.folder IN ('.$mProof->format(Proof::LOAN).', '.$mProof->format(Proof::LEASE).')'.(($endDate === NULL) ? '' : ' AND '.$date.' <= '.$mProof->format($endDate)).')',
		];

		return self::applyArchivable($mProof->where(new \Sql('('.implode(' OR ', $cited).')', 'bool')));

	}

	/**
	 * Un chemin libre de l'archive : `AAAA-MM/AAAA-MM-JJ nom.ext`, ou `<dossier>/AAAA-MM-JJ nom.ext` pour
	 * un justificatif rangé, qu'aucun mois ne découpe (DO-7), au nom que la structure a donné à un dossier
	 * libre (DL-7), suivi de « (2) », « (3) »… quand deux
	 * justificatifs du même jour portent le même nom. `$paths` garde les chemins déjà pris. Un
	 * justificatif de plusieurs pages y est un PDF (R-03b).
	 */
	public static function getPath(Proof $eProof, array $folders, array &$paths): string {

		$eProof->expects(['name', 'fileName', 'files', 'folder', 'customFolder']);

		// Un nom donné par la structure, de fichier ou de dossier, ne porte rien qu'un système de fichiers refuse
		$clean = fn(string $value): string => preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '-', $value);

		// Le nom donné par la structure l'emporte dans l'archive comme à l'écran (R-40), l'extension
		// restant celle du fichier, sans la doubler quand le nom donné la porte déjà
		$downloadName = $eProof->getDownloadName();
		$downloadExtension = pathinfo($downloadName, PATHINFO_EXTENSION);

		if($eProof['name'] === NULL) {
			$name = $downloadName;
		} else if(mb_strtolower(pathinfo($eProof['name'], PATHINFO_EXTENSION)) === mb_strtolower($downloadExtension)) {
			$name = $eProof['name'];
		} else {
			$name = $eProof['name'].'.'.$downloadExtension;
		}
		[$base, $suffix] = self::splitExtension($clean($name));

		$date = $eProof->getDate();

		if($eProof['folder'] !== NULL) {
			$directory = $folders[$eProof['folder']];
		} else if($eProof['customFolder']->notEmpty()) {
			// Un nom qui commence par un point ferait d'un dossier « .. » une sortie de l'archive à la décompression
			$directory = preg_replace('/^\.+/u', '-', $clean($eProof['customFolder']['name']));
		} else {
			$directory = substr($date, 0, 7);
		}

		return self::getFreePath($directory.'/'.$date.' '.$base, $suffix, $paths);

	}

	/** Le nom d'un fichier et son extension, point compris. */
	private static function splitExtension(string $name): array {

		$extension = pathinfo($name, PATHINFO_EXTENSION);

		return ($extension === '') ? [$name, ''] : [mb_substr($name, 0, -mb_strlen($extension) - 1), '.'.$extension];

	}

	private static function getFreePath(string $prefix, string $suffix, array &$paths): string {

		$path = $prefix.$suffix;
		$position = 2;

		while(isset($paths[$path])) {
			$path = $prefix.' ('.$position++.')'.$suffix;
		}

		$paths[$path] = TRUE;

		return $path;

	}

	/**
	 * Écrit l'archive dans un fichier temporaire et rend son chemin, à retirer par l'appelant après
	 * l'envoi. Chaque contenu passe par un fichier temporaire, retiré aussitôt ajouté. `$getCsv` rend le
	 * tableau, et n'est appelé qu'une fois les fichiers écrits : `addProof()` dit alors lesquels y sont.
	 */
	public static function build(\Collection $cProof, \Closure $getCsv): string {

		// tempnam() crée le fichier qu'il nomme, et PharData n'écrit qu'un nom en .zip : l'archive prend
		// un nom voisin, et le fichier créé par tempnam() est retiré. L'extension zip n'est pas installée
		// partout, Phar l'est avec PHP (précédent : help/lib/Run.l.php).
		$base = tempnam(sys_get_temp_dir(), 'proof');
		unlink($base);

		$file = $base.'.zip';

		$archive = new \PharData($file);

		// Sans tampon, chaque ajout réécrit l'archive entière : 400 fichiers prennent 30,8 s au lieu de
		// 8,0 s (mesuré par l'architecte, passe 10).
		$archive->startBuffering();

		$paths = array_fill_keys($cProof->getColumn('exportPath'), TRUE);

		foreach($cProof as $eProof) {
			self::addProof($archive, $eProof, $paths);
		}

		$archive->addFromString(self::CSV, $getCsv($cProof));

		$archive->stopBuffering();

		unset($archive);

		return $file;

	}

	/**
	 * Pose sur le justificatif les chemins de ses fichiers dans l'archive (`exportFiles`) et le rang de ses
	 * pages à vérifier (`exportUnread`). La passe de nuit peut effacer un fichier entre la lecture de la liste
	 * et l'envoi : il n'a alors que son rang.
	 */
	private static function addProof(\PharData $archive, Proof $eProof, array &$paths): void {

		$files = [];
		$pages = [];

		$cFileUnread = new \Collection();
		$temporary = tempnam(sys_get_temp_dir(), 'proof');

		try {

			if(FileLib::write($eProof, $temporary, $cFileUnread)) {
				$archive->addFile($temporary, $eProof['exportPath']);
				$files[] = $eProof['exportPath'];
			}

		} finally {
			unlink($temporary);
		}

		foreach($cFileUnread as $eFile) {

			$pages[] = $eFile['position'];

			$content = FileLib::getContent($eFile);

			// Une page seule est déjà partie telle qu'elle est stockée
			if(
				$eProof['files'] === 1 or
				$content === NULL
			) {
				continue;
			}

			$path = self::getFreePath(self::splitExtension($eProof['exportPath'])[0].' page '.$eFile['position'], '.'.$eFile->getExtension(), $paths);

			$archive->addFromString($path, $content);
			$files[] = $path;

		}

		$eProof['exportFiles'] = $files;
		$eProof['exportUnread'] = $pages;

	}

}
?>

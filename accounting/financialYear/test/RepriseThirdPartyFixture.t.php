<?php
namespace financialYear;

/**
 * Le décor des tests de `importFec step=tiers` (`RepriseThirdParty.t.php`, `RepriseThirdPartyRollBack.t.php`) : un
 * import terminé qui conserve son FEC et les écritures que treatImport() en a tirées, sans tiers. Les exercices
 * sont posés en 2096 et 2097, des années que le décor F1 ne porte pas, et la transaction les retire. Abstraite,
 * l'exécuteur la saute.
 */
abstract class RepriseThirdPartyFixtureTest extends \account\AccountingTest {

	const HEADER = "JournalCode\tJournalLib\tEcritureNum\tEcritureDate\tCompteNum\tCompteLib\tCompAuxNum\tCompAuxLib\tPieceRef\tPieceDate\tEcritureLib\tDebit\tCredit\tEcritureLet\tDateLet\tValidDate\tMontantdevise\tIdevise";

	const LABEL_CUSTOMER = '41100000';
	const LABEL_SUPPLIER = '40100000';
	const LABEL_BANK = '51200000';
	const LABEL_PRODUCT = '70100000';
	const LABEL_CHARGE = '60100000';

	const NAME_COOPERATIVE = 'ZQXV ALPHA';
	const NAME_GARAGE = 'ZQXV BRAVO';
	const NAME_CUSTOMER = 'ZQXV CHARLIE';
	const NAME_CUSTOMER_OTHER = 'ZQXV DELTA';
	const NAME_EXCLUDED = 'A NOUVEAU';

	/**
	 * Les lignes du FEC de 2096 : écriture, date, date de pièce, compte, CompAuxLib, pièce, libellé, débit,
	 * crédit, date de lettrage.
	 *
	 * Les écritures 1 et 3 portent sur le 401 deux lignes que rien ne distingue hors leur tiers : celle
	 * de l'écriture 1 est lettrée avec son règlement et ne se reporte pas, celle de l'écriture 3 est
	 * ouverte. L'à-nouveau doit recevoir le tiers de la seconde.
	 *
	 * Les écritures 6 et 7 portent sur le 411 deux lignes ouvertes que seule leur date de pièce
	 * distingue, les écritures 8 et 9 sur le 401 deux lignes ouvertes que seule leur pièce distingue,
	 * les écritures 10 et 11 sur le 411 deux lignes ouvertes que seul leur libellé distingue. Dans les
	 * trois couples la plus récente est écrite la première : l'ouverture les reporte dans l'ordre des
	 * dates, à l'inverse du fichier.
	 *
	 * L'écriture 12 porte sur le 411 une ligne ouverte dont la structure a saisi la jumelle, avec son
	 * tiers, à une date antérieure (stage()) : l'ouverture reporte la saisie la première.
	 */
	const LINES = [
		['1', '20961110', '20961110', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 60.0, 0.0, NULL],
		['1', '20961110', '20961110', self::LABEL_SUPPLIER, self::NAME_COOPERATIVE, 'A-1', 'Achat A-1', 0.0, 60.0, '2096-11-20'],
		['2', '20961120', '20961120', self::LABEL_SUPPLIER, self::NAME_COOPERATIVE, 'A-1', 'Règlement A-1', 60.0, 0.0, '2096-11-20'],
		['2', '20961120', '20961120', self::LABEL_BANK, '', 'A-1', 'Règlement A-1', 0.0, 60.0, NULL],
		['3', '20961110', '20961110', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 60.0, 0.0, NULL],
		['3', '20961110', '20961110', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'A-1', 'Achat A-1', 0.0, 60.0, NULL],
		['4', '20961205', '20961205', self::LABEL_CUSTOMER, self::NAME_CUSTOMER, 'F-1', 'Vente F-1', 120.0, 0.0, NULL],
		['4', '20961205', '20961205', self::LABEL_PRODUCT, '', 'F-1', 'Vente F-1', 0.0, 120.0, NULL],
		['5', '20961231', '20961231', self::LABEL_CHARGE, '', 'A-9', 'Solde repris', 30.0, 0.0, NULL],
		['5', '20961231', '20961231', self::LABEL_SUPPLIER, self::NAME_EXCLUDED, 'A-9', 'Solde repris', 0.0, 30.0, NULL],
		['6', '20961220', '20961220', self::LABEL_CUSTOMER, self::NAME_CUSTOMER, 'F-2', 'Vente F-2', 80.0, 0.0, NULL],
		['6', '20961220', '20961220', self::LABEL_PRODUCT, '', 'F-2', 'Vente F-2', 0.0, 80.0, NULL],
		['7', '20961210', '20961210', self::LABEL_CUSTOMER, self::NAME_CUSTOMER_OTHER, 'F-2', 'Vente F-2', 80.0, 0.0, NULL],
		['7', '20961210', '20961210', self::LABEL_PRODUCT, '', 'F-2', 'Vente F-2', 0.0, 80.0, NULL],
		['8', '20961218', '20961215', self::LABEL_CHARGE, '', 'A-5', 'Achat groupé', 25.0, 0.0, NULL],
		['8', '20961218', '20961215', self::LABEL_SUPPLIER, self::NAME_COOPERATIVE, 'A-5', 'Achat groupé', 0.0, 25.0, NULL],
		['9', '20961216', '20961215', self::LABEL_CHARGE, '', 'A-6', 'Achat groupé', 25.0, 0.0, NULL],
		['9', '20961216', '20961215', self::LABEL_SUPPLIER, self::NAME_GARAGE, 'A-6', 'Achat groupé', 0.0, 25.0, NULL],
		['10', '20961224', '20961222', self::LABEL_CUSTOMER, self::NAME_CUSTOMER, 'F-3', 'Vente F-3 lot 1', 40.0, 0.0, NULL],
		['10', '20961224', '20961222', self::LABEL_PRODUCT, '', 'F-3', 'Vente F-3 lot 1', 0.0, 40.0, NULL],
		['11', '20961223', '20961222', self::LABEL_CUSTOMER, self::NAME_CUSTOMER_OTHER, 'F-3', 'Vente F-3 lot 2', 40.0, 0.0, NULL],
		['11', '20961223', '20961222', self::LABEL_PRODUCT, '', 'F-3', 'Vente F-3 lot 2', 0.0, 40.0, NULL],
		['12', '20961228', '20961226', self::LABEL_CUSTOMER, self::NAME_CUSTOMER_OTHER, 'F-4', 'Vente F-4', 70.0, 0.0, NULL],
		['12', '20961228', '20961226', self::LABEL_PRODUCT, '', 'F-4', 'Vente F-4', 0.0, 70.0, NULL],
	];

	/** Le FEC de 2097 : l'à-nouveau par lequel le cabinet reporte lui-même la vente F-1, tiers nommé. */
	const LINES_NEXT = [
		['1', '20970101', '20961205', self::LABEL_CUSTOMER, self::NAME_CUSTOMER, 'F-1', 'Vente F-1', 120.0, 0.0, NULL],
		['1', '20970101', '20961205', self::LABEL_BANK, '', 'F-1', 'Vente F-1', 0.0, 120.0, NULL],
	];

	protected \user\User $eUser;
	protected \thirdParty\ThirdParty $eThirdPartyTyped;
	protected string $path;

	public function setUp(): void {

		parent::setUp();

		// createdBy vaut l'utilisateur connecté, que la ligne de commande n'a pas.
		$this->eUser = \user\User::model()
			->select(['id'])
			->whereId(\structure\Member::model()->select('user')->whereStructure($this->eStructure)->getValue('user'))
			->get();

		\user\ConnectionLib::setOnline($this->eUser);

		$this->eThirdPartyTyped = new \thirdParty\ThirdParty(['name' => 'TEST saisie']);
		\thirdParty\ThirdPartyLib::create($this->eThirdPartyTyped);

		$this->path = tempnam(sys_get_temp_dir(), 'reprise-tiers-');

		file_put_contents($this->path, json_encode([
			'exclure' => [self::NAME_EXCLUDED],
			'alias' => [],
			'tiers' => [self::NAME_COOPERATIVE, self::NAME_GARAGE, self::NAME_CUSTOMER, self::NAME_CUSTOMER_OTHER],
		]));

	}

	public function tearDown(): void {

		unlink($this->path);

		parent::tearDown();

	}

	/** @param array<int, string> $types La tenue de chaque exercice, par année */
	protected function stageFinancialYears(array $types): \Collection {

		$cFinancialYear = new \Collection();

		foreach($types as $year => $type) {

			$cFinancialYear[$year] = FinancialYearLib::initializeFirst($this->eStructure, [
				'startDate' => $year.'-01-01',
				'endDate' => $year.'-12-31',
				'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE,
				'accountingMode' => FinancialYear::ACCOUNTING,
				'accountingType' => $type,
				'plan' => FinancialYear::AGRICULTURAL,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_GAEC,
			], origin: 'onboarding');

		}

		return $cFinancialYear;

	}

	/**
	 * Les deux exercices, l'import terminé de 2096 et ses écritures, et une vente saisie par la
	 * structure avec son tiers. Le test ouvre ensuite 2097, par le produit ou par un second FEC.
	 */
	protected function stage(string $accountingType): array {

		$cFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::ACCRUAL, 2097 => $accountingType]);

		$eFinancialYearPrevious = $cFinancialYear[2096];

		$this->import($eFinancialYearPrevious, self::LINES, isOpening: FALSE);

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);

		$this->line($eFinancialYearPrevious, $hash, self::LABEL_CUSTOMER, '2096-12-10', '2096-12-10', 'F-7', 'Vente F-7', \journal\Operation::DEBIT, 50.0, $this->eThirdPartyTyped, NULL, FALSE);
		$this->line($eFinancialYearPrevious, $hash, self::LABEL_PRODUCT, '2096-12-10', '2096-12-10', 'F-7', 'Vente F-7', \journal\Operation::CREDIT, 50.0, new \thirdParty\ThirdParty(), NULL, FALSE);

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);

		$this->line($eFinancialYearPrevious, $hash, self::LABEL_CUSTOMER, '2096-12-27', '2096-12-26', 'F-4', 'Vente F-4', \journal\Operation::DEBIT, 70.0, $this->eThirdPartyTyped, NULL, FALSE);
		$this->line($eFinancialYearPrevious, $hash, self::LABEL_PRODUCT, '2096-12-27', '2096-12-26', 'F-4', 'Vente F-4', \journal\Operation::CREDIT, 70.0, new \thirdParty\ThirdParty(), NULL, FALSE);

		return [$eFinancialYearPrevious, $cFinancialYear[2097]];

	}

	/**
	 * Un import terminé qui conserve son FEC, et les écritures que treatImport() en a tirées : sans
	 * tiers, sous un hash d'import FEC par écriture, avec les lettres que le fichier porte.
	 *
	 * Import et écritures par le modèle et non par les Lib : c'est cet état laissé par l'import qu'on pose
	 * ici, et build() n'aurait vérifié que des valeurs que le décor fixe lui-même.
	 *
	 * @param array<string, string> $accountNames Le libellé d'un compte, « Compte » par défaut
	 * @param ?string $status L'état dans lequel l'import a laissé l'exercice, NULL pour un import antérieur à cette colonne
	 * @param array<string, string> $auxiliaryNumbers Le CompAuxNum d'un CompAuxLib, vide par défaut
	 */
	protected function import(FinancialYear $eFinancialYear, array $rows, bool $isOpening, array $accountNames = [], ?string $status = Import::CLOSED, array $auxiliaryNumbers = []): Import {

		$money = fn(float $value) => number_format($value, 2, ',', '');
		$toDate = fn(string $date) => substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2);

		$lines = [self::HEADER];
		$hashes = [];

		foreach($rows as [$number, $date, $documentDate, $accountLabel, $auxiliaryLabel, $document, $description, $debit, $credit, $letteredAt]) {

			$lines[] = implode("\t", ['AC', 'Achats', $number, $date, $accountLabel, $accountNames[$accountLabel] ?? 'Compte', $auxiliaryNumbers[$auxiliaryLabel] ?? '', $auxiliaryLabel, $document, $documentDate, $description, $money($debit), $money($credit), $letteredAt === NULL ? '' : 'AA', $letteredAt === NULL ? '' : str_replace('-', '', $letteredAt), '', '', '']);

			$hashes[$number] ??= \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT);

			$this->line($eFinancialYear, $hashes[$number], $accountLabel, $toDate($date), $toDate($documentDate), $document, $description, $debit > 0 ? \journal\Operation::DEBIT : \journal\Operation::CREDIT, max($debit, $credit), new \thirdParty\ThirdParty(), $letteredAt, $isOpening);

		}

		$eImport = new Import([
			'financialYear' => $eFinancialYear,
			'financialYearStatus' => $status,
			'filename' => '123456789FEC'.substr($eFinancialYear['endDate'], 0, 4).'1231.txt',
			'status' => Import::DONE,
			'content' => implode("\r\n", $lines)."\r\n",
			'rules' => [],
			'createdBy' => $this->eUser,
		]);

		Import::model()->insert($eImport);

		return $eImport;

	}

	protected function line(FinancialYear $eFinancialYear, string $hash, string $accountLabel, string $date, string $documentDate, string $document, string $description, string $type, float $amount, \thirdParty\ThirdParty $eThirdParty, ?string $letteredAt, bool $isOpening): void {

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
			'accountNumber' => substr($accountLabel, 0, 3),
			'accountLabel' => $accountLabel,
			'thirdParty' => $eThirdParty,
			'date' => $date,
			'description' => $description,
			'document' => $document,
			'documentDate' => $documentDate,
			'amount' => $amount,
			'type' => $type,
			'number' => 4242,
			'lettering' => $letteredAt === NULL ? NULL : 'AA',
			'letteredAt' => $letteredAt,
			'isOpening' => $isOpening,
			'hash' => $hash,
			'createdBy' => $this->eUser,
		]);

		$eOperation['occurredAt'] ??= $eOperation['date'];
		\journal\Operation::model()->insert($eOperation);

	}

	/**
	 * Deux exercices en trésorerie, et en 2096 une facture d'AMAP sous un nom, ses deux règlements sous deux
	 * autres, et une facture fournisseur ouverte.
	 */
	protected function stageGroupedCustomer(): array {

		$cFinancialYear = $this->stageFinancialYears([2096 => FinancialYear::CASH, 2097 => FinancialYear::CASH]);

		$this->import($cFinancialYear[2096], [
			['1', '20960301', '20960301', self::LABEL_CUSTOMER, self::NAME_CUSTOMER, 'F-A', 'Facture AMAP', 100.0, 0.0, NULL],
			['1', '20960301', '20960301', self::LABEL_PRODUCT, '', 'F-A', 'Facture AMAP', 0.0, 100.0, NULL],
			['2', '20960310', '20960310', self::LABEL_CUSTOMER, self::NAME_COOPERATIVE, 'R-1', 'Règlement R-1', 0.0, 60.0, NULL],
			['2', '20960310', '20960310', self::LABEL_BANK, '', 'R-1', 'Règlement R-1', 60.0, 0.0, NULL],
			['3', '20960320', '20960320', self::LABEL_CUSTOMER, self::NAME_GARAGE, 'R-2', 'Règlement R-2', 0.0, 40.0, NULL],
			['3', '20960320', '20960320', self::LABEL_BANK, '', 'R-2', 'Règlement R-2', 40.0, 0.0, NULL],
			['4', '20961215', '20961215', self::LABEL_CHARGE, '', 'A-1', 'Achat A-1', 30.0, 0.0, NULL],
			['4', '20961215', '20961215', self::LABEL_SUPPLIER, self::NAME_CUSTOMER_OTHER, 'A-1', 'Achat A-1', 0.0, 30.0, NULL],
		], isOpening: FALSE);

		return [$cFinancialYear[2096], $cFinancialYear[2097]];

	}

	/**
	 * Le compte rendu de l'étape, ou le message du refus en dernière ligne. $rules complète le classement de setUp().
	 * $onLine est appelée à chaque ligne du compte rendu, pour changer la base pendant l'étape.
	 */
	protected function tiers(bool $write, array $rules = [], array $arguments = [], ?\Closure $onLine = NULL): array {

		file_put_contents($this->path, json_encode($rules + json_decode(file_get_contents($this->path), TRUE)));

		$lines = [];
		$out = function(string $line) use(&$lines, $onLine) {

			$lines[] = $line;

			if($onLine !== NULL) {
				$onLine($line);
			}

		};

		try {
			RepriseLib::tiers($this->eStructure, ['tiers' => $this->path] + $arguments, $write, $out);
		} catch(\Exception $e) {
			$lines[] = 'REFUS '.$e->getMessage();
		}

		return $lines;

	}

	/** L'exercice se ferme comme une clôture le laisse : FinancialYearLib::close() écrirait aussi ses écritures, que le cas ne porte pas. */
	protected function setClosed(FinancialYear $eFinancialYear): void {

		FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::CLOSE]);

	}

	/** L'écriture perd son numéro, ou en reçoit un : l'état que l'import ou la validation de la structure laisse. */
	protected function setNumber(FinancialYear $eFinancialYear, string $document, ?int $number): void {

		$affected = \journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereDocument($document)
			->update(['number' => $number]);

		$this->assertTrue($affected > 0, 'le décor porte la pièce '.$document);

	}

	/** Les ids des lignes de tiers de l'exercice qui portent ce libellé, dans l'ordre. */
	protected function getOperationIds(FinancialYear $eFinancialYear, string $accountLabel, string $description): array {

		$ids = \journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel($accountLabel)
			->whereDescription($description)
			->sort(['id' => SORT_ASC])
			->getColumn('id');

		$this->assertTrue($ids !== [], 'le décor porte « '.$description.' » en '.$accountLabel);

		return $ids;

	}

	protected function assertContainsLine(string $expected, array $lines): void {

		$this->assertEquals(1, count(array_keys($lines, $expected, TRUE)), 'le compte rendu porte « '.$expected.' » : '.implode(' / ', $lines));

	}

	/**
	 * Le compte rendu nomme exactement les écritures que l'exercice garde sans tiers, et aucune si les listes sont vides :
	 * $frozen celles qui ne peuvent pas changer, $held celles dont une figée du même tiers retient le nom.
	 */
	protected function assertUnnamed(FinancialYear $eFinancialYear, array $frozen, array $held, array $lines): void {

		$prefix = 'Exercice '.$eFinancialYear->getLabel().' : ';

		foreach([
			' écriture(s) figée(s), laissée(s) sans tiers : ' => $frozen,
			' écriture(s) laissée(s) sans tiers, une écriture du même tiers étant figée sur leur compte : ' => $held,
		] as $label => $ids) {

			$found = array_values(array_filter($lines, fn(string $line) => str_starts_with($line, $prefix) and str_contains($line, $label)));

			$this->assertEquals($ids === [] ? 0 : 1, count($found), 'une ligne pour l\'exercice s\'il a de telles écritures ('.$label.') : '.implode(' / ', $lines));

			preg_match_all('/#(\d+)/', $found[0] ?? '', $matches);

			$named = array_map(intval(...), $matches[1]);
			sort($named);
			sort($ids);

			$this->assertEquals($ids, $named, 'le compte rendu nomme ces écritures : '.($found[0] ?? ''));

			if($found !== []) {
				$this->assertTrue(str_starts_with($found[0], $prefix.count($ids).$label), 'il en donne le nombre : '.$found[0]);
			}

		}

	}

	/**
	 * Le compte rendu nomme les deux règlements de stageGroupedCustomer(), laissés sans tiers, et les sort des écritures
	 * rattachées. Le bilan ne change pas : aucune ligne n'en dit un avant et un après.
	 */
	protected function assertSettlementsLeft(FinancialYear $eFinancialYear, array $lines): void {

		$ids = [
			...$this->getOperationIds($eFinancialYear, self::LABEL_CUSTOMER, 'Règlement R-1'),
			...$this->getOperationIds($eFinancialYear, self::LABEL_CUSTOMER, 'Règlement R-2'),
		];

		$this->assertEquals(1, count(array_keys($lines, 'Règlement(s) sans facture à leur nom, laissé(s) sans tiers : 2 écriture(s) : #'.implode(', #', $ids), TRUE)), 'le compte rendu nomme les deux règlements : '.implode(' / ', $lines));
		$this->assertEquals(1, count(array_filter($lines, fn(string $line) => preg_match('/^Tiers : .* : 2 · déjà rattachées, laissées : 0$/u', $line) === 1)), 'il ne compte que la facture et l\'achat comme rattachés : '.implode(' / ', $lines));
		$this->assertEquals([], array_values(array_filter($lines, fn(string $line) => str_contains($line, 'à l\'actif et au passif du bilan, '))), 'aucun bilan ne change');
		$this->assertContainsLine('  '.self::NAME_COOPERATIVE.', compte '.self::LABEL_CUSTOMER.', -60,00 sur ces écritures de l\'exercice '.$eFinancialYear->getLabel(), $lines);
		$this->assertContainsLine('  '.self::NAME_GARAGE.', compte '.self::LABEL_CUSTOMER.', -40,00 sur ces écritures de l\'exercice '.$eFinancialYear->getLabel(), $lines);

	}

	/**
	 * [écriture => [id du tiers, nom du tiers, libellé du fichier, ce libellé est-il le nom]] du journal des événements
	 * pour l'exercice : les noms posés sur une écriture validée ou dans un exercice clos.
	 */
	protected function getRestoredTraces(FinancialYear $eFinancialYear): array {

		$cLog = \securing\Log::model()
			->select(['id', 'data'])
			->whereEvent(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_THIRD_PARTY_RESTORE)
			->where('JSON_EXTRACT(data, "$.financialYear.id") = '.(int)$eFinancialYear['id'])
			->sort(['id' => SORT_ASC])
			->getCollection();

		$origins = $cLog->makeArray(fn($eLog) => $eLog['data']['isVerbatim']);

		$this->assertEquals(count($origins), count(array_unique($origins)), 'une étape laisse au plus une trace par exercice et par origine du nom');

		$traces = [];

		foreach($cLog as $eLog) {

			foreach($eLog['data']['names'] as ['label' => $label, 'thirdParty' => $thirdParty, 'operations' => $operations]) {

				foreach($operations as $operationId) {
					$this->assertFalse(isset($traces[$operationId]), 'une écriture n\'est tracée qu\'une fois (#'.$operationId.')');
					$traces[$operationId] = [$thirdParty['id'], $thirdParty['label'], $label, $eLog['data']['isVerbatim']];
				}

			}

		}

		ksort($traces);

		return $traces;

	}

	/** Les mêmes traces, sans le libellé ni son origine : [écriture => [id, nom] du tiers]. */
	protected function getTracedNames(FinancialYear $eFinancialYear): array {
		return array_map(fn(array $trace) => array_slice($trace, 0, 2), $this->getRestoredTraces($eFinancialYear));
	}

	/** [écriture => [id, nom] du tiers] des lignes de l'import qui portent un tiers, les validées seulement par défaut. */
	protected function getImportedNames(FinancialYear $eFinancialYear, bool $onlyValidated = TRUE): array {

		return \journal\Operation::model()
			->select(['id', 'thirdParty' => ['name']])
			->whereFinancialYear($eFinancialYear)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
			->whereNumber('!=', NULL, if: $onlyValidated)
			->whereThirdParty('!=', NULL)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id')
			->makeArray(fn($eOperation) => [$eOperation['thirdParty']['id'], $eOperation['thirdParty']['name']], preserveKeys: TRUE);

	}

	/**
	 * Le nom du tiers de chaque ligne ouverte de 401, de 404 et de 411 de l'exercice, par pièce, date de pièce
	 * et libellé, NULL sans tiers. Des lignes jumelles rendent la liste triée de leurs noms.
	 */
	protected function getThirdPartyNames(FinancialYear $eFinancialYear, bool $isOpening): array {

		$cOperation = \journal\Operation::model()
			->select(['id', 'document', 'documentDate', 'description', 'thirdParty' => ['name']])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening($isOpening)
			->whereLetteredAt(NULL)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES))
			->sort(['document' => SORT_ASC, 'documentDate' => SORT_ASC, 'description' => SORT_ASC])
			->getCollection();

		$names = [];

		foreach($cOperation as $eOperation) {
			$names[$eOperation['document'].' du '.$eOperation['documentDate'].' '.$eOperation['description']][] = $eOperation['thirdParty']->empty() ? NULL : $eOperation['thirdParty']['name'];
		}

		foreach($names as $line => $list) {
			sort($list);
			$names[$line] = count($list) === 1 ? $list[0] : $list;
		}

		return $names;

	}

}

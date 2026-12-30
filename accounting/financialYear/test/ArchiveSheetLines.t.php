<?php
namespace financialYear;

/**
 * Les lignes du compte de résultat et du bilan de l'archive. Le sous-total exceptionnel du compte de résultat portait
 * les titres du sous-total financier. L'en-tête du compte de résultat annonçait les charges au-dessus des produits, et
 * les produits au-dessus des charges. Au plan des associations, dont le bilan n'a pas de modèle, une ligne du passif
 * portait le numéro du compte à deux chiffres qui la nomme, et un libellé à apostrophe gardait ses entités HTML dans le CSV.
 *
 * Sur F1, l'exercice 2026 passé au plan des associations dans l'élément seul. Le décor ne pose aucune archive, les
 * documents sont produits par `ArchiveDocumentLib::generate()`, qui n'écrit rien.
 *
 * Lancement : dev/test package=financialYear file=ArchiveSheetLines
 */
class ArchiveSheetLinesTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	/** Les colonnes d'un côté du bilan sans modèle : cinq à l'actif, puis les cinq mêmes au passif. */
	private const WIDTH = 5;

	public function testIncomeStatementSubtotals(): void {

		$cells = array_merge(...$this->generate($this->financialYearByYear('2026'), ArchiveSetting::INCOME_STATEMENT));

		foreach(['Total produits financiers', 'Total charges financières', 'Total produits exceptionnels', 'Total charges exceptionnelles'] as $title) {
			$this->assertEquals(1, count(array_keys($cells, $title, TRUE)), '« '.$title.' » une fois');
		}

	}

	/**
	 * Chaque montant se lit sous le titre de son côté, lu dans l'en-tête du fichier : un compte 7 sous « Produits », un
	 * compte 6 sous « Charges », ligne par ligne et au total. Sur un exercice créé pour le cas, sans autre écriture.
	 */
	public function testIncomeStatementColumns(): void {

		$eFinancialYear = $this->createFinancialYear(1933);

		$totals = fn(string $operatingIncomes, string $operatingExpenses, string $exceptionalIncomes, string $exceptionalExpenses) => [
			'Produits' => [
				'Total produits d\'exploitation' => $operatingIncomes,
				'Total produits financiers' => '0',
				'Total produits exceptionnels' => $exceptionalIncomes,
			],
			'Charges' => [
				'Total charges d\'exploitation' => $operatingExpenses,
				'Total charges financières' => '0',
				'Total charges exceptionnelles' => $exceptionalExpenses,
			],
		];

		['accounts' => $accounts, 'totals' => $read] = $this->readIncomeStatement($eFinancialYear);

		$this->assertEquals(['Produits' => [], 'Charges' => []], $accounts, 'un exercice sans écriture n\'a aucune ligne de compte');
		$this->assertEquals($totals('0', '0', '0', '0'), $read, 'sans écriture, chaque total sous son titre');

		// Deux charges pour un produit : une ligne du document n'a que son côté des charges
		$this->createEntry($eFinancialYear, '60600000', '51200000', 120.0);
		$this->createEntry($eFinancialYear, '61300000', '51200000', 45.0);
		$this->createEntry($eFinancialYear, '51200000', '70600000', 500.0);

		['accounts' => $accounts, 'totals' => $read] = $this->readIncomeStatement($eFinancialYear);

		$this->assertEquals(['Produits' => ['706' => '500'], 'Charges' => ['606' => '120', '613' => '45']], $accounts, 'sans exceptionnel, les lignes');
		$this->assertEquals($totals('500', '165', '0', '0'), $read, 'sans exceptionnel, les totaux');

		$this->createEntry($eFinancialYear, '67100000', '51200000', 30.0);
		$this->createEntry($eFinancialYear, '51200000', '77100000', 80.0);

		['accounts' => $accounts, 'totals' => $read] = $this->readIncomeStatement($eFinancialYear);

		$this->assertEquals(['Produits' => ['706' => '500', '771' => '80'], 'Charges' => ['606' => '120', '613' => '45', '671' => '30']], $accounts, 'avec exceptionnel, les lignes');
		$this->assertEquals($totals('500', '165', '80', '30'), $read, 'avec exceptionnel, les totaux');

	}

	public function testBalanceSheetWithoutModel(): void {

		$eFinancialYear = clone $this->financialYearByYear('2026');
		$eFinancialYear['plan'] = FinancialYear::ASSOCIATION;

		$this->assertEquals(NULL, \overview\BalanceSheetModelLib::getModel($eFinancialYear), 'le plan des associations n\'a pas de modèle de bilan');

		$this->rename($eFinancialYear, '215', 'Matériel d\'atelier & outils');
		$this->rename($eFinancialYear, '164', '=SOMME(A1:A9)');

		foreach([['21540000', '16410000', 900.0], ['51200000', '40100000', 40.0]] as [$debit, $credit, $amount]) {
			$this->createEntry($eFinancialYear, $debit, $credit, $amount);
		}

		$lines = $this->generate($eFinancialYear, ArchiveSetting::BALANCE_SHEET);
		$names = [];

		foreach($lines as $line) {
			foreach([array_slice($line, 0, self::WIDTH), array_slice($line, self::WIDTH, self::WIDTH)] as $side) {
				if(($side[0] ?? '') !== '') {
					$names[rtrim($side[0], '0')] = $side[1];
				}
			}
		}

		ksort($names, SORT_STRING);

		$this->assertEquals('Matériel d\'atelier & outils', $names['215'] ?? NULL, 'le libellé du plan, sans entité HTML, lu : '.json_encode($names, JSON_UNESCAPED_UNICODE));
		$this->assertEquals('\'=somme(a1:a9)', $names['164'] ?? NULL, 'le CSV garde sa protection contre une formule');

	}

	/**
	 * Les lignes elles-mêmes, sans base, l'archive ne demandant aucun compte détaillé : un compte détaillé que le plan porte, un compte que seul son détail nomme, une
	 * classe absente du plan, et une ligne au passif sans actif en face. Aucune ne prend rien de sa voisine.
	 */
	public function testLinesKeepTheirOwnAccount(): void {

		// Indexé par identifiant, comme AccountLib::getAll() : l'identifiant 512 n'est pas le compte 512
		$cAccount = new \Collection([
			512 => new \account\Account(['id' => 512, 'class' => '706', 'description' => 'PRESTATIONS']),
			10 => new \account\Account(['id' => 10, 'class' => '512', 'description' => 'Banques']),
			11 => new \account\Account(['id' => 11, 'class' => '40', 'description' => 'Fournisseurs']),
			12 => new \account\Account(['id' => 12, 'class' => '4551', 'description' => 'Compte courant']),
		]);

		$line = fn(string $class, ?string $description, float $amount) => ['class' => $class, 'description' => $description, 'currentBrut' => $amount, 'currentDepreciation' => 0.0, 'currentNet' => $amount];

		$document = [];

		// Le document se passe par référence, invoke() ne le garderait pas
		new \ReflectionMethod(ArchiveDocumentLib::class, 'getBalanceSheetSubLines')->invokeArgs(NULL, [
			&$document,
			[$line('51200000', 'Banque du bourg', 100.0), $line('51210000', 'Livret de l\'association', 50.0)],
			[$line('401', NULL, 60.0), $line('45510000', 'Compte de détail', 70.0), $line('99', NULL, 5.0)],
			$cAccount,
		]);

		$this->assertEquals([
			['51200000', 'Banques', '401', 'Fournisseurs'],
			['51210000', 'Livret de l\'association', '45510000', 'Compte courant'],
			['', '', '99', ''],
		], array_map(fn(array $cells) => [$cells[0], $cells[1], $cells[self::WIDTH], $cells[self::WIDTH + 1]], $document), 'chaque côté porte son numéro et son libellé');

	}

	private function createFinancialYear(int $year): FinancialYear {

		return FinancialYearLib::initializeFirst($this->eStructure, [
			'startDate' => $year.'-01-01',
			'endDate' => $year.'-12-31',
			'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE,
			'accountingMode' => FinancialYear::ACCOUNTING,
			'accountingType' => FinancialYear::ACCRUAL,
			'plan' => FinancialYear::AGRICULTURAL,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_GAEC,
		], origin: 'onboarding');

	}

	/**
	 * Le compte de résultat lu par ses titres de colonne : sous chacun, le montant de chaque compte et de chaque total.
	 * Un côté tient trois colonnes, le numéro, le titre qui porte le libellé, puis le montant.
	 *
	 * @return array{accounts: array<string, array<string, string>>, totals: array<string, array<string, string>>}
	 */
	private function readIncomeStatement(FinancialYear $eFinancialYear): array {

		$lines = $this->generate($eFinancialYear, ArchiveSetting::INCOME_STATEMENT, withHeader: TRUE);
		$header = array_shift($lines);

		$read = ['accounts' => [], 'totals' => []];

		foreach(['Produits', 'Charges'] as $title) {

			$rank = array_search($title, $header, TRUE);
			$this->assertTrue($rank !== FALSE, 'l\'en-tête porte « '.$title.' »');

			$read['accounts'][$title] = [];
			$read['totals'][$title] = [];

			foreach($lines as $line) {
				if($line[$rank - 1] !== '') {
					$read['accounts'][$title][$line[$rank - 1]] = $line[$rank + 1];
				} else if($line[$rank] !== '') {
					$read['totals'][$title][$line[$rank]] = $line[$rank + 1];
				}
			}

		}

		return $read;

	}

	private function rename(FinancialYear $eFinancialYear, string $class, string $description): void {

		// Sans build() : la saisie d'un compte du plan général n'accepte pas de le renommer
		$updated = \account\Account::model()
			->whereFinancialYear($eFinancialYear)
			->whereClass($class)
			->update(['description' => $description]);

		$this->assertEquals(1, $updated, 'le plan de 2026 porte le '.$class);

		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);

	}

	private function createEntry(FinancialYear $eFinancialYear, string $debit, string $credit, float $amount): void {

		$date = $eFinancialYear['startDate'];
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([[$debit, \journal\Operation::DEBIT], [$credit, \journal\Operation::CREDIT]] as [$accountLabel, $type]) {

			// Sans build() : le décor pose l'écriture sans passer par la saisie, qui demanderait un tiers et une pièce
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'date' => $date,
				'occurredAt' => $date,
				'accountNumber' => substr($accountLabel, 0, 3),
				'accountLabel' => $accountLabel,
				'journalCode' => \journal\JournalCodeLib::askByCode('OD'),
				'hash' => $hash,
				'documentDate' => $date,
				'description' => 'Écriture de ArchiveSheetLines',
				'type' => $type,
				'amount' => $amount,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

	private function generate(FinancialYear $eFinancialYear, string $type, bool $withHeader = FALSE): array {

		$eArchiveDocument = new ArchiveDocument([
			'type' => $type,
			'archive' => new Archive([
				'reason' => Archive::CLOSING,
				'financialYear' => $eFinancialYear,
				'from' => $eFinancialYear['startDate'],
				'to' => $eFinancialYear['endDate'],
			]),
		]);

		$lines = array_map(fn(string $line) => str_getcsv($line, ';', '"', ''), explode("\n", ArchiveDocumentLib::generate($eArchiveDocument)));

		if($withHeader === FALSE) {
			array_shift($lines);
		}

		return $lines;

	}

}
?>

<?php
namespace overview;

/**
 * La dotation aux amortissements de l'année ne s'écrit au journal qu'à la clôture. Sur un exercice ouvert, le
 * bilan la retire quand même de l'actif, et le résultat la compte en charge
 * (`\asset\AssetLib::getUnbookedAmortization()`) : sans elle, l'actif et le passif s'écartent de son montant. Une
 * fois écrite, elle ne se compte pas une seconde fois, et un exercice clos s'en tient à son journal.
 *
 * Sur F5, exercice 2026 ouvert sur l'à-nouveau de 2025 : immobilisation nette de 10 000 €, banque de 16 000 €,
 * aucune charge ni aucun produit. Les premiers cas y ajoutent un matériel de 1 200 € payé par la banque et amorti en
 * linéaire sur cinq ans depuis le 1er janvier, soit 240 € de dotation dans l'année. Les suivants y écrivent un
 * amortissement ou une dépréciation sur une racine sans valeur brute, comme un FEC peut en porter.
 *
 * Le résultat avant et après la clôture se joue en trésorerie et à l'engagement. L'assujettissement à la TVA n'est pas
 * parcouru : ni le bilan ni le résultat ne le lisent, et un livre des recettes n'a pas de bilan.
 *
 * Lancement : dev/test package=overview file=OpenExerciseBalance
 */
class OpenExerciseBalanceTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const YEAR = '2026';

	public function testAnOpenExerciseChargesTheAmortizationToCome(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->assertEquals([
			'unbooked' => 0.0,
			'result' => 0.0,
			'amortizationCharge' => 0.0,
			'fixedAssets' => 10000.0,
			'assets' => 26000.0,
			'liabilities' => 26000.0,
		], $this->getFigures($eFinancialYear), 'l\'exercice du décor avant l\'achat, sans dotation à venir');

		$this->createAsset($eFinancialYear);

		$this->assertEquals([
			'unbooked' => 240.0,
			'result' => -240.0,
			'amortizationCharge' => 240.0,
			'fixedAssets' => 10960.0,
			'assets' => 25760.0,
			'liabilities' => 25760.0,
		], $this->getFigures($eFinancialYear), 'la dotation à venir pèse sur le résultat, le compte de résultat et l\'actif, et le bilan s\'équilibre');

	}

	public function testABookedAmortizationIsChargedOnce(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->createAsset($eFinancialYear);

		\asset\AssetLib::amortizeAll($eFinancialYear);

		$expected = [
			'unbooked' => 0.0,
			'result' => -240.0,
			'amortizationCharge' => 240.0,
			'fixedAssets' => 10960.0,
			'assets' => 25760.0,
			'liabilities' => 25760.0,
		];

		$this->assertEquals($expected, $this->getFigures($eFinancialYear), 'la dotation écrite, l\'exercice encore ouvert');
		$this->assertEquals($expected, $this->getFigures($this->close($eFinancialYear)), 'puis l\'exercice clos');

	}

	/** Une comptabilité importée peut être close sans la dotation d'une fiche : son bilan reste celui du journal. */
	public function testAClosedExerciseChargesOnlyItsJournal(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->createAsset($eFinancialYear);

		$this->assertEquals([
			'unbooked' => 0.0,
			'result' => 0.0,
			'amortizationCharge' => 0.0,
			'fixedAssets' => 11200.0,
			'assets' => 26000.0,
			'liabilities' => 26000.0,
		], $this->getFigures($this->close($eFinancialYear)), 'aucune dotation ne s\'ajoute à un exercice clos');

	}

	/**
	 * Un FEC amortit parfois un bien sur la racine voisine de son brut, l'irrigation au 2812 et son matériel au 215.
	 * La dotation est écrite : elle pèse sur l'actif et sur le résultat du même montant, exercice ouvert ou clos.
	 */
	public function testAnAmortizationWithoutGrossValueStaysOnTheBalanceSheet(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->assertFalse(isset($this->getFixedAssets($eFinancialYear)['212']), 'le décor n\'a rien au 212');

		$this->createOrphanAmortization($eFinancialYear);

		$line = ['brut' => 0.0, 'depreciation' => 300.0, 'net' => -300.0];

		$expected = [
			'unbooked' => 0.0,
			'result' => -300.0,
			'amortizationCharge' => 300.0,
			'fixedAssets' => 9700.0,
			'assets' => 25700.0,
			'liabilities' => 25700.0,
		];

		$this->assertEquals($expected, $this->getFigures($eFinancialYear), 'exercice ouvert');
		$this->assertEquals($line, $this->getFixedAssets($eFinancialYear)['212'] ?? NULL, 'l\'amortissement a sa ligne, sans brut');

		$eFinancialYear = $this->close($eFinancialYear);

		$this->assertEquals($expected, $this->getFigures($eFinancialYear), 'puis l\'exercice clos');
		$this->assertEquals($line, $this->getFixedAssets($eFinancialYear)['212'] ?? NULL, 'et la même ligne');

	}

	/** La colonne de l'exercice comparé suit la même règle. */
	public function testAnAmortizationWithoutGrossValueStaysInTheComparedColumn(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->createOrphanAmortization($eFinancialYear);

		$eFinancialYearCurrent = $this->financialYearByYear('2025');
		$fixedAssets = \asset\AssetLib::getDataForBalanceSheet($eFinancialYearCurrent, $eFinancialYear, isOpening: FALSE);

		$this->assertEquals(
			['currentNet' => 0.0, 'comparisonBrut' => 0.0, 'comparisonDepreciation' => 300.0, 'comparisonNet' => -300.0],
			array_intersect_key($fixedAssets['212'] ?? [], array_flip(['currentNet', 'comparisonBrut', 'comparisonDepreciation', 'comparisonNet'])),
			'l\'amortissement de l\'exercice comparé garde sa ligne'
		);

	}

	/**
	 * Une fiche au 212 que le journal ne porte pas ne pèse pas sur le bilan, même quand un amortissement y a ouvert une
	 * ligne : sans cumul repris, rien ne dit que cet amortissement est le sien.
	 */
	public function testACardMissingFromTheJournalStaysOutOfTheOrphanLine(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->createOrphanAmortization($eFinancialYear);
		$eAsset = \asset\AssetFixtureTest::asset($eFinancialYear, ['accountNumber' => '2121', 'accountLabel' => '21210000']);

		$this->assertEquals('212', mb_substr($eAsset['accountLabel'], 0, 3), 'la fiche est bien au 212');
		$this->assertEquals(0.0, $this->getFigures($eFinancialYear)['unbooked'], 'aucune dotation à venir ne s\'ajoute');
		$this->assertEquals(300.0, $this->getFixedAssets($eFinancialYear)['212']['depreciation'], 'l\'amortissement écrit, et lui seul');

	}

	/**
	 * Une fiche reprise dont le FEC a mis le brut au 215 et l'amortissement au 2812 : la dotation à venir se compte
	 * avant la clôture comme la clôture l'écrira, et le résultat affiché ne change pas le jour où l'exercice est clos.
	 */
	public function testAResumedCardIsChargedAsTheClosingWillWriteIt(): void {
		$this->checkResumedCardThroughTheClosing(\financialYear\FinancialYear::CASH);
	}

	public function testAResumedCardIsChargedAsTheClosingWillWriteItInAccrual(): void {
		$this->checkResumedCardThroughTheClosing(\financialYear\FinancialYear::ACCRUAL);
	}

	private function checkResumedCardThroughTheClosing(string $accountingType): void {

		// Le formulaire refuse de changer la tenue d'un exercice qui a des écritures : le décor la pose en base
		$eFinancialYear = $this->financialYearByYear(self::YEAR);
		$eFinancialYear['accountingType'] = $accountingType;
		\financialYear\FinancialYear::model()
			->select('accountingType')
			->update($eFinancialYear);

		$this->assertEquals(
			$accountingType,
			\financialYear\FinancialYear::model()->whereId($eFinancialYear['id'])->getValue('accountingType'),
			'la tenue du cas'
		);

		$this->createOrphanAmortization($eFinancialYear);

		$eAsset = $this->createResumedAsset($eFinancialYear);

		$this->assertEquals(240.0, (float)$eAsset['economicAmortization'], 'la fiche porte son cumul repris');

		$before = $this->getFigures($eFinancialYear);

		$this->assertEquals([240.0, -540.0, 25460.0, 25460.0], [$before['unbooked'], $before['result'], $before['assets'], $before['liabilities']], 'la dotation de l\'année est à venir');

		$expected = ['unbooked' => 0.0] + $before;

		\asset\AssetLib::amortizeAll($eFinancialYear);
		$this->assertEquals($expected, $this->getFigures($eFinancialYear), 'la dotation écrite donne les mêmes totaux');

		\asset\AssetLib::amortizeAll($eFinancialYear);
		$this->assertEquals($expected, $this->getFigures($eFinancialYear), 'un second passage n\'en écrit pas d\'autre');

		$this->assertEquals($expected, $this->getFigures($this->close($eFinancialYear)), 'puis l\'exercice clos');

	}

	/** L'amortissement du journal ne couvre pas les deux cumuls : rien ne dit quelle fiche il porte, aucune ne compte. */
	public function testResumedCardsBeyondTheJournalStayOut(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->createOrphanAmortization($eFinancialYear);
		$this->createResumedAsset($eFinancialYear);

		$this->assertEquals(240.0, $this->getFigures($eFinancialYear)['unbooked'], 'une fiche, son cumul est couvert');

		$this->createResumedAsset($eFinancialYear);

		$this->assertEquals(0.0, $this->getFigures($eFinancialYear)['unbooked'], 'deux fiches, 480 € de cumul pour 300 € au journal');

	}

	/** La sortie d'une fiche solde son amortissement : son cumul ne compte pas parmi ceux que le journal doit couvrir. */
	public function testAResumedCardDisposedInTheYearDoesNotHideTheOther(): void {

		$this->assertKeptCardIsCharged(self::YEAR.'-06-30');

	}

	/** Le dernier jour de l'exercice est encore dans l'exercice. */
	public function testAResumedCardDisposedOnTheLastDayDoesNotHideTheOther(): void {

		$this->assertKeptCardIsCharged(self::YEAR.'-12-31');

	}

	/** Deux fiches reprises sur une racine dont la mise au rebut de l'une solde le brut : l'autre reste à doter. */
	private function assertKeptCardIsCharged(string $endedDate): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->createOrphanAmortization($eFinancialYear);
		$this->createOrphanAmortization($eFinancialYear);
		$this->createEntry($eFinancialYear, 1200.0, ['2121', '21210000'], ['512', '51200000']);

		$this->createResumedAsset($eFinancialYear);
		$eAssetDisposed = $this->createResumedAsset($eFinancialYear);

		$eUserInitial = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail('decor.f5.admin@example.org')->get());

		try {

			\asset\AssetLib::dispose($eAssetDisposed, [
				'disposalReason' => \asset\Asset::SCRAPPING,
				'endedDate' => $endedDate,
			], simulate: FALSE);

		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		$this->assertEquals(0.0, $this->getFixedAssets($eFinancialYear)['212']['brut'] ?? NULL, 'la sortie a soldé le brut de la racine');

		$before = $this->getFigures($eFinancialYear);

		$this->assertEquals(240.0, $before['unbooked'], 'la fiche gardée, et elle seule');

		\asset\AssetLib::amortizeAll($eFinancialYear);

		$this->assertEquals(['unbooked' => 0.0] + $before, $this->getFigures($eFinancialYear), 'la clôture dote la même');

	}

	/** Le brut de l'exercice affiché ne fait pas entrer une fiche dans l'exercice comparé, qui ne le porte pas. */
	public function testTheGrossValueOfTheDisplayedYearDoesNotServeTheComparedOne(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);
		$eFinancialYearDisplayed = $this->financialYearByYear('2025');

		$this->createOrphanAmortization($eFinancialYear);
		\asset\AssetFixtureTest::asset($eFinancialYear, ['accountNumber' => '2121', 'accountLabel' => '21210000']);
		\asset\AssetFixtureTest::beforeClosing($eFinancialYearDisplayed, fn() => $this->createEntry(
			$this->financialYearByYear('2025'), 1000.0, ['2121', '21210000'], ['512', '51200000']
		));

		$line = \asset\AssetLib::getDataForBalanceSheet($eFinancialYearDisplayed, $eFinancialYear, isOpening: FALSE)['212'];

		$this->assertEquals(1000.0, $line['currentBrut'], 'l\'exercice affiché a un brut au 212');
		$this->assertEquals([0.0, 300.0], [$line['comparisonBrut'], $line['comparisonDepreciation']], 'l\'exercice comparé garde son seul amortissement écrit');

	}

	/** Un brut soldé par une sortie, dont l'amortissement est resté au journal, est dans le même cas. */
	public function testAnAmortizationLeftAfterADisposalStaysOnTheBalanceSheet(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->createOrphanAmortization($eFinancialYear);
		$this->createEntry($eFinancialYear, 1000.0, ['2121', '21210000'], ['512', '51200000']);
		$this->createEntry($eFinancialYear, 1000.0, ['512', '51200000'], ['2121', '21210000']);

		$figures = $this->getFigures($eFinancialYear);

		$this->assertEquals([-300.0, 25700.0, 25700.0], [$figures['result'], $figures['assets'], $figures['liabilities']], 'l\'écriture pèse sur le résultat et sur l\'actif');
		$this->assertEquals(['brut' => 0.0, 'depreciation' => 300.0, 'net' => -300.0], $this->getFixedAssets($eFinancialYear)['212'] ?? NULL, 'l\'amortissement garde sa ligne');

	}

	/** Une dépréciation (29x) sans brut suit la même règle. */
	public function testADepreciationWithoutGrossValueStaysOnTheBalanceSheet(): void {

		$eFinancialYear = $this->financialYearByYear(self::YEAR);

		$this->createEntry($eFinancialYear, 300.0, ['6816', '68160000'], ['291', '29120000']);

		$figures = $this->getFigures($eFinancialYear);

		$this->assertEquals([-300.0, 25700.0, 25700.0], [$figures['result'], $figures['assets'], $figures['liabilities']], 'l\'écriture pèse sur le résultat et sur l\'actif');
		$this->assertEquals(['brut' => 0.0, 'depreciation' => 300.0, 'net' => -300.0], $this->getFixedAssets($eFinancialYear)['212'] ?? NULL, 'la dépréciation a sa ligne');

	}

	/** Un bien de 1 200 € au 212, en service un an avant l'exercice, repris avec 240 € d'amortissement. */
	private function createResumedAsset(\financialYear\FinancialYear $eFinancialYear): \asset\Asset {

		return \asset\AssetFixtureTest::asset($eFinancialYear, [
			'accountNumber' => '2121',
			'accountLabel' => '21210000',
			'acquisitionDate' => '2025-01-01',
			'startDate' => '2025-01-01',
			'resumeDate' => $eFinancialYear['startDate'],
			'economicAmortization' => 240.0,
		]);

	}

	/** Une dotation de 300 € au 2812, racine où l'exercice n'a aucun brut. */
	private function createOrphanAmortization(\financialYear\FinancialYear $eFinancialYear): void {

		$this->createEntry($eFinancialYear, 300.0, ['68112', '68112000'], ['2812', '28120000']);

	}

	/**
	 * Une écriture au premier jour de l'exercice.
	 *
	 * @param string[] $debit Le compte du plan, puis celui de l'écriture
	 * @param string[] $credit
	 */
	private function createEntry(\financialYear\FinancialYear $eFinancialYear, float $amount, array $debit, array $credit): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD);

		foreach([
			[$debit, \journal\Operation::DEBIT],
			[$credit, \journal\Operation::CREDIT],
		] as [[$accountNumber, $accountLabel], $type]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $eFinancialYear['id'],
				'date' => $eFinancialYear['startDate'],
				'accountNumber' => $accountNumber,
				'accountLabel' => $accountLabel,
				'journalCode' => $eJournalCode['id'],
				'hash' => $hash,
				'description' => 'Écriture du cas',
				'type' => $type,
				'amount' => $amount,
				'vatRate' => 0,
			]);

		}

	}

	/** @return array<string, array<string, float>> Les immobilisations du bilan, par racine à trois chiffres */
	private function getFixedAssets(\financialYear\FinancialYear $eFinancialYear): array {

		[$data] = BalanceSheetLib::getData($eFinancialYear, new \financialYear\FinancialYear(), isDetailed: FALSE);

		return array_map(fn($line) => [
			'brut' => $line['currentBrut'],
			'depreciation' => $line['currentDepreciation'],
			'net' => $line['currentNet'],
		], $data['fixedAssets']);

	}

	/**
	 * Ce que l'exercice affiche : la dotation qui reste à écrire, le résultat du bilan, la charge de dotation du
	 * compte de résultat, les immobilisations nettes et les deux totaux du bilan.
	 *
	 * @return array<string, float>
	 */
	private function getFigures(\financialYear\FinancialYear $eFinancialYear): array {

		$eFinancialYearComparison = new \financialYear\FinancialYear();

		[, $totals] = BalanceSheetLib::getData($eFinancialYear, $eFinancialYearComparison, isDetailed: FALSE);
		$statement = IncomeStatementLib::getResultOperationsByFinancialYear($eFinancialYear, isDetailed: FALSE, eFinancialYearComparison: $eFinancialYearComparison);

		// Sans charge ni produit, le compte de résultat est un tableau vide
		$charges = ($statement === []) ? [] : array_column($statement['expenses']['operating'], 'current', 'class');

		return [
			'unbooked' => \asset\AssetLib::getUnbookedAmortization($eFinancialYear),
			'result' => IncomeStatementLib::computeResult($eFinancialYear),
			'amortizationCharge' => round($charges[\account\AccountSetting::CHARGE_AMORTIZATION_OPERATING_ACCOUNT_CLASS] ?? 0.0, 2),
			'fixedAssets' => round($totals['fixedAssets']['currentNet'], 2),
			'assets' => round($totals['fixedAssets']['currentNet'] + $totals['currentAssets']['currentNet'], 2),
			'liabilities' => round($totals['equity']['currentNet'] + $totals['provisions']['currentNet'] + $totals['debts']['currentNet'], 2),
		];

	}

	/** La fiche, et l'achat au journal : le bilan lit le brut des immobilisations dans les écritures. */
	private function createAsset(\financialYear\FinancialYear $eFinancialYear): void {

		$eAsset = \asset\AssetFixtureTest::asset($eFinancialYear);

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD);

		foreach([
			['2154', $eAsset['accountLabel'], \journal\Operation::DEBIT],
			['512', \account\AccountLabelLib::pad('512'), \journal\Operation::CREDIT],
		] as [$accountNumber, $accountLabel, $type]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $eFinancialYear['id'],
				'date' => $eAsset['acquisitionDate'],
				'accountNumber' => $accountNumber,
				'accountLabel' => $accountLabel,
				'journalCode' => $eJournalCode['id'],
				'hash' => $hash,
				'description' => 'Achat du matériel du décor',
				'type' => $type,
				'amount' => $eAsset['value'],
			]);

		}

	}

	private function close(\financialYear\FinancialYear $eFinancialYear): \financialYear\FinancialYear {

		// Sans build() : la clôture passe par son écran, qui contrôle l'exercice et écrit ses à-nouveaux. Le cas ne veut
		// que l'état clos.
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-01-15']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		return $this->financialYearByYear(self::YEAR);

	}

}
?>

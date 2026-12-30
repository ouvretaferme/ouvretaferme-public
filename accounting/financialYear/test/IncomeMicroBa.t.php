<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Au micro-BA sans activité annexe, la carte du seuil ouvre la saisie d'une année absente, recettes agricoles
 * seules (décidé le 2026-11-09) : `Income::acceptWrite()` s'ouvre par `IncomeLib::isAgriculturalWritable()`, et
 * `IncomeLib::getCategories()` reste la seule borne qui écarte une catégorie annexe postée à la main, la route
 * ne parcourant que les catégories qu'elle propose.
 *
 * La page est exécutée pour de vrai (\Page::execute), comme `ReopenRoute.t.php`, sur le décor F1 : tous ses
 * exercices passent au micro-BA dans la transaction, pour qu'aucun autre seuil n'ouvre la saisie à sa place,
 * et sa case « activité annexe » est retirée en mémoire par `setUp()` et rendue par `tearDown()`.
 *
 * Lancement : dev/test package=financialYear file=IncomeMicroBa
 */
class IncomeMicroBaTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	private const YEAR = 2023;

	private bool $hasAncillaryActivitySaved;

	public function setUp(): void {

		parent::setUp();

		$eConfiguration = \structure\Structure::getConnected()->conf(\account\Configuration::class);

		$this->hasAncillaryActivitySaved = $eConfiguration['hasAncillaryActivity'];
		$eConfiguration['hasAncillaryActivity'] = FALSE;

		foreach(FinancialYearLib::getAll() as $eFinancialYear) {
			// Sans build() : le régime d'un exercice qui porte des écritures ne se change pas par le formulaire, et le
			// test ne veut que l'état « tout au micro-BA »
			FinancialYear::model()->update($eFinancialYear, ['taxSystem' => FinancialYear::MICRO_BA]);
		}

		FinancialYearLib::deleteCache($this->eStructure);

	}

	public function tearDown(): void {

		\structure\Structure::getConnected()->conf(\account\Configuration::class)['hasAncillaryActivity'] = $this->hasAncillaryActivitySaved;
		FinancialYearLib::deleteCache($this->eStructure);

		parent::tearDown();

	}

	public function testTheFixtureIsMicroBaWithoutAncillary(): void {

		$this->assertFalse(\account\Account::isAncillaryWritable(), 'la porte de l\'activité annexe est fermée');
		$this->assertEquals([FinancialYear::MICRO_BA], array_values(array_unique(FinancialYearLib::getAll()->getColumn('taxSystem'))), 'tous les exercices sont au micro-BA');
		$this->assertTrue(IncomeLib::isAgriculturalWritable(), 'le micro-BA ouvre la saisie agricole');
		$this->assertEquals([Income::AGRICULTURAL], IncomeLib::getCategories(new \Collection()), 'la seule catégorie proposée est agricole');

	}

	public function testAnAncillaryCategoryPostedWritesNothing(): void {

		$action = $this->runUpdate([
			'amountExcludingVat' => [Income::AGRICULTURAL => '40000', Income::COMMERCIAL_SALES => '9000'],
			'amountIncludingVat' => [Income::AGRICULTURAL => '42000', Income::COMMERCIAL_SALES => '10800'],
			'amountSubsidy' => [Income::AGRICULTURAL => ''],
			'amountTaxableIncludingVat' => [Income::COMMERCIAL_SALES => '10800'],
		]);

		$this->assertTrue($action instanceof \ReloadAction, 'la saisie s\'enregistre');

		$cIncome = IncomeLib::getByYear(self::YEAR);

		$this->assertEquals([Income::AGRICULTURAL], $cIncome->getKeys(), 'seule la ligne agricole est écrite');
		$this->assertEquals(40000.0, $cIncome[Income::AGRICULTURAL]['amountExcludingVat'], 'au montant posté');

	}

	public function testAnAncillaryCategoryAloneWritesNothing(): void {

		$action = $this->runUpdate([
			'amountExcludingVat' => [Income::COMMERCIAL_SALES => '9000'],
			'amountIncludingVat' => [Income::COMMERCIAL_SALES => '10800'],
			'amountTaxableIncludingVat' => [Income::COMMERCIAL_SALES => '10800'],
		]);

		$this->assertTrue($action instanceof \ReloadAction, 'la route ne lit pas la catégorie annexe et n\'a rien à refuser');
		$this->assertTrue(IncomeLib::getByYear(self::YEAR)->empty(), 'aucune ligne écrite');

	}

	/** Ouverte depuis la création d'un exercice, la saisie s'enregistre sans recharger la page, qui perdrait la création. */
	public function testTheCreationStaysOpen(): void {

		$post = ['amountExcludingVat' => [Income::AGRICULTURAL => '40000'], 'amountIncludingVat' => [Income::AGRICULTURAL => '42000']];

		foreach([[[], \ReloadAction::class], [['from' => 'creation'], \ViewAction::class]] as [$from, $class]) {

			$this->assertEquals($class, $this->runUpdate($from + $post)::class, json_encode($from));
			$this->assertEquals(40000.0, IncomeLib::getByYear(self::YEAR)[Income::AGRICULTURAL]['amountExcludingVat'], 'la saisie s\'enregistre');

			$panel = new IncomeUi()->update($this->eStructure, self::YEAR, [Income::AGRICULTURAL], new \Collection(), FALSE, NULL, $from !== []);

			$this->assertEquals($from !== [], str_contains($panel->body, 'name="from"'), 'le formulaire renvoie d\'où il s\'ouvre');

		}

	}

	/**
	 * Le régime que le panneau suit pour dire de saisir ce qui est payé : F1 a ses exercices de 2024 à 2027, et le premier
	 * lit de 2021 à 2023.
	 */
	public function testTheTaxSystemOfEachYearEntered(): void {

		$getYears = fn(string $taxSystem) => array_values(array_filter(range(2019, 2029), fn(int $year) => IncomeLib::getTaxSystemCollected($year) === $taxSystem));

		$this->assertEquals(range(2021, 2027), $getYears(FinancialYear::MICRO_BA), 'trois années avant le premier exercice, jusqu\'à la clôture du dernier');

		$this->setTaxSystem(FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::CASH, 2025);

		$this->assertEquals([range(2021, 2024), range(2025, 2027)], [$getYears(FinancialYear::MICRO_BA), $getYears(FinancialYear::BA_REEL_SIMPLIFIE)], 'le micro-BA l\'emporte sur les années qu\'il lit');

		foreach([
			[FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::CASH, range(2021, 2027)],
			[FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::ACCRUAL, []],
			[FinancialYear::BA_REEL_NORMAL, FinancialYear::CASH, []],
		] as [$taxSystem, $accountingType, $years]) {

			$this->setTaxSystem($taxSystem, $accountingType, 2024);

			$this->assertEquals([[], $years], [$getYears(FinancialYear::MICRO_BA), $getYears(FinancialYear::BA_REEL_SIMPLIFIE)], $taxSystem.', '.$accountingType);

		}

		$this->setTaxSystem(FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::CASH, 2024);
		$this->setTaxSystem(FinancialYear::BA_REEL_NORMAL, FinancialYear::CASH, 2027);

		$this->assertEquals([2021, 2022, 2023], $getYears(FinancialYear::BA_REEL_SIMPLIFIE), 'une année que lit un exercice au réel normal n\'a pas de consigne');

	}

	/** La carte agricole seule dit de saisir ce qui est payé, en nommant la limite au réel, et jamais en chiffre d'affaires. */
	public function testThePanelTellsToEnterWhatIsPaid(): void {

		foreach([
			[FinancialYear::MICRO_BA, FALSE, [1, 0, 0, 1, 0]],
			[FinancialYear::BA_REEL_SIMPLIFIE, FALSE, [1, 1, 0, 1, 0]],
			[NULL, FALSE, [0, 0, 0, 0, 0]],
			[FinancialYear::MICRO_BA, TRUE, [0, 0, 0, 0, 0]],
		] as [$taxSystem, $isTurnover, $expected]) {

			$panel = new IncomeUi()->update($this->eStructure, self::YEAR, [Income::AGRICULTURAL, Income::COMMERCIAL_SALES], new \Collection(), $isTurnover, $taxSystem);

			[$agricultural, $ancillary] = explode('amountExcludingVat['.Income::COMMERCIAL_SALES.']', $panel->body, 2);

			$this->assertEquals($expected, [
				substr_count($agricultural, 'même si elles ont été facturées une autre année'),
				substr_count($agricultural, 'Pour la limite du micro-BA, saisissez'),
				substr_count($ancillary, 'même si elles ont été facturées une autre année'),
				substr_count($agricultural, 'Ne comptez ni les produits achetés puis revendus tels quels, ni les locations, ni les travaux agricoles faits chez d\'autres. Ne comptez pas non plus les aides à l\'investissement, les emprunts, les apports et les ventes de matériel.'),
				substr_count($ancillary, 'Ne comptez'),
			], json_encode([$taxSystem, $isTurnover]).' : la carte agricole, la limite nommée, l\'activité annexe, puis ce qui ne compte pas dans l\'une et l\'autre');

		}

	}

	/** Le panneau reçoit de sa page le régime de l'année. */
	public function testThePageGivesTheTaxSystem(): void {

		foreach([FinancialYear::MICRO_BA, FinancialYear::BA_REEL_SIMPLIFIE] as $taxSystem) {

			$this->setTaxSystem($taxSystem, FinancialYear::CASH, 2024);

			$data = new \stdClass();
			$thrown = $this->replayPage('financialYear/income', 'index', 'GET', \user\User::model()
				->select(\user\User::getSelection())
				->whereEmail(\structure\FixtureLib::AUTHOR)
				->get(), ['year' => (string)self::YEAR, 'structure' => (string)static::STRUCTURE], data: $data, rethrow: TRUE);

			$this->assertEquals([\ViewAction::class, $taxSystem], [$thrown::class, $data->taxSystemCollected ?? 'absent'], $taxSystem.' : le panneau s\'ouvre');

		}

	}

	/** Les exercices à partir d'une année. Sans build(), comme `setUp()`. */
	private function setTaxSystem(string $taxSystem, string $accountingType, int $yearFirst): void {

		foreach(FinancialYearLib::getAll() as $eFinancialYear) {
			if((int)substr($eFinancialYear['startDate'], 0, 4) >= $yearFirst) {
				FinancialYear::model()->update($eFinancialYear, ['taxSystem' => $taxSystem, 'accountingType' => $accountingType]);
			}
		}

		FinancialYearLib::deleteCache($this->eStructure);

	}

	/** La route `financialYear/income:doUpdate` sous l'administrateur de F1, sur l'année du test. */
	private function runUpdate(array $post): \Action {

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get());

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'POST');

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		[$postBefore, $requestBefore] = [$_POST, $_REQUEST];
		$_POST = $post + ['year' => (string)self::YEAR];
		$_REQUEST = $_POST + ['structure' => (string)static::STRUCTURE];

		try {
			\Page::execute([['financialYear/income', 'doUpdate', [], NULL]], new \stdClass());
		} catch(\Action $action) {
			return $action;
		} finally {
			[$_POST, $_REQUEST] = [$postBefore, $requestBefore];
			$method->setValue(NULL, $methodBefore);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		throw new \Exception('financialYear/income:doUpdate n\'a levé aucune action');

	}

}
?>

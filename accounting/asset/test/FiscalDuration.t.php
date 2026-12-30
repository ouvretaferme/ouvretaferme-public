<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Un changement de durée d'amortissement ne change la durée fiscale que si le bien n'avait qu'une durée.
 *
 * Structure F7 du décor, 2026 et 2027 ouverts. Le bien vaut 24 000,00 depuis le 01/01/2026 : 3 000,00 par an sur 96 mois,
 * 4 800,00 sur 60 mois. Le changement prend effet au 01/01/2027, où 21 000,00 restent à amortir en comptabilité.
 *
 * Lancement : dev/test package=asset file=FiscalDuration
 */
class FiscalDurationTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F7;

	/** Le plan fiscal linéaire sur 60 mois. */
	const FISCAL_60 = ['2026' => 4800.0, '2027' => 4800.0, '2028' => 4800.0, '2029' => 4800.0, '2030' => 4800.0];

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-11-15 12:00:00');

		\user\ConnectionLib::setOnline(AssetFixtureTest::getUserByStructure($this->eStructure));

		$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, TRUE);

	}

	private function setTenue(string $accountingMode, bool $hasVat): void {

		$this->setRegime($accountingMode, $hasVat);

		foreach(['2026', '2027'] as $year) {

			$eFinancialYear = $this->findFinancialYearByYear($year);
			$this->assertDecorPresent($eFinancialYear->notEmpty(), $year.' de F7');

			\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

	}

	/** L'exercice 2028, sur les réglages de 2027. Sans build(), qui demanderait la suite des exercices : le cas ne veut qu'un exercice ouvert de plus. */
	private function createFinancialYear2028(): void {

		if($this->findFinancialYearByYear('2028')->notEmpty()) {
			return;
		}

		$eFinancialYear = new \financialYear\FinancialYear(
			['startDate' => '2028-01-01', 'endDate' => '2028-12-31']
			+ $this->findFinancialYearByYear('2027')->extracts(['status', 'accountingType', 'accountingMode', 'taxSystem', 'plan', 'legalCategory'])
			+ ['createdBy' => AssetFixtureTest::getUserByStructure($this->eStructure)]
		);

		\financialYear\FinancialYear::model()->insert($eFinancialYear);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function createAsset(int $economicDuration, ?int $fiscalDuration, array $values = []): Asset {

		return AssetFixtureTest::asset($this->findFinancialYearByYear('2026'), $values + [
			'accountNumber' => '2182', 'accountLabel' => '21820000', 'acquisitionVat' => TRUE,
			'value' => 24000.0, 'description' => 'Camion frigorifique',
			'economicDuration' => $economicDuration, 'fiscalDuration' => $fiscalDuration,
		]);

	}

	private function replayRevision(string $name, string $method, Asset $eAsset, array $input = [], string $year = '2027'): \Throwable {

		return $this->replayPage(
			'asset/revision', $name, $method, AssetFixtureTest::getUserByStructure($this->eStructure),
			$input + ['structure' => $this->eStructure['id'], 'asset' => $eAsset['id']],
			address: ['financialYear' => $this->findFinancialYearByYear($year)['id']]
		);

	}

	/** Le changement saisi au panneau, et la fiche relue. */
	private function revise(Asset $eAsset, int $duration, string $label = '', string $year = '2027'): Asset {

		$thrown = $this->replayRevision('doCreate', 'POST', $eAsset, ['durationNew' => (string)$duration, 'reason' => ''], $year);

		$this->assertTrue($thrown instanceof \ReloadAction, $label.$duration.' mois : '.$this->describeThrown($thrown));

		return AssetLib::getById($eAsset['id']);

	}

	/** Les durées de la fiche, puis celles que garde chacune de ses révisions. */
	private function getDurations(Asset $eAsset): array {

		return [
			$eAsset['economicDuration'],
			$eAsset['fiscalDuration'],
			array_values($eAsset['cRevision']->makeArray(fn($e) => [$e['durationOld'], $e['durationNew'], $e['fiscalDurationOld']])),
		];

	}

	/** Une colonne du plan, par exercice, arrondie au centime. */
	private function getColumn(Asset $eAsset, string $key): array {

		$values = [];

		foreach(AmortizationLib::computeTable($eAsset) as $period) {
			$values[mb_substr($period['financialYear']['startDate'], 0, 4)] = round((float)($period[$key] ?? 0.0), 2);
		}

		return array_filter($values, fn(float $value) => $value !== 0.0);

	}

	private function getPanel(Asset $eAsset, string $year = '2027'): string {

		$thrown = $this->replayRevision('create', 'GET', $eAsset, year: $year);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le panneau s\'ouvre : '.$this->describeThrown($thrown)) === FALSE) {
			return '';
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$panel = new RevisionUi()->create($data->eStructure, $data->eAsset, $data->eRevision);

		return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $panel->body)), ENT_QUOTES));

	}

	/** Deux durées, 96 et 60 : la durée comptable passe à 120 puis revient, le plan fiscal ne bouge pas. */
	public function testTwoDurationsKeepTheFiscalOne(): void {

		$eAsset = $this->createAsset(96, 60);
		$before = [$this->getColumn($eAsset, 'amortizationValue'), $this->getColumn($eAsset, 'fiscalAmortizationValue'), $this->getColumn($eAsset, 'excessDotation')];

		$this->assertEquals(self::FISCAL_60, $before[1], 'le plan fiscal d\'avant');

		$eAsset = $this->revise($eAsset, 120);

		$this->assertEquals([120, 60, [[96, 120, 60]]], $this->getDurations($eAsset), 'la durée fiscale reste, et la révision la garde');
		$this->assertEquals(self::FISCAL_60, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'le plan fiscal reste sur 60 mois');

		// 21 000,00 sur les 108 mois restants
		$economic = $this->getColumn($eAsset, 'amortizationValue');
		$this->assertEquals([3000.0, 2333.33, 2333.33], [$economic['2026'], $economic['2027'], $economic['2028']], 'le plan comptable suit 120 mois');

		$excess = $this->getColumn($eAsset, 'excessDotation');
		$this->assertEquals([1800.0, 2466.67], [$excess['2026'], $excess['2027']], 'la dotation dérogatoire est l\'écart avec 60 mois');

		$eAsset = $this->revise($eAsset, 96);

		$this->assertEquals([96, 60, []], $this->getDurations($eAsset), 'revenir à 96 mois efface la révision sans toucher la durée fiscale');
		$this->assertEquals($before, [$this->getColumn($eAsset, 'amortizationValue'), $this->getColumn($eAsset, 'fiscalAmortizationValue'), $this->getColumn($eAsset, 'excessDotation')], 'le plan revient à l\'identique');

	}

	/** Un plan fiscal dégressif sur 60 mois, 35 % puis le linéaire des deux dernières années, garde taux et bascule. */
	public function testADegressiveFiscalPlanKeepsItsRate(): void {

		$expected = ['2026' => 8400.0, '2027' => 5460.0, '2028' => 3549.0, '2029' => 3295.5, '2030' => 3295.5];

		$eAsset = $this->createAsset(96, 60, ['fiscalMode' => Asset::DEGRESSIVE]);
		$this->assertEquals($expected, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'avant');

		$eAsset = $this->revise($eAsset, 120);
		$this->assertEquals([120, 60, [[96, 120, 60]]], $this->getDurations($eAsset));
		$this->assertEquals($expected, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'après');

	}

	/** Une durée comptable ramenée à 48 passe devant le fiscal : 7 000,00 par an, le dérogatoire repris puis l'excédent réintégré. */
	public function testAShorterEconomicDurationReintegrates(): void {

		$eAsset = $this->revise($this->createAsset(96, 60), 48);

		$this->assertEquals([48, 60, [[96, 48, 60]]], $this->getDurations($eAsset));
		$this->assertEquals(['2026' => 3000.0, '2027' => 7000.0, '2028' => 7000.0, '2029' => 7000.0], $this->getColumn($eAsset, 'amortizationValue'), 'le plan comptable');
		$this->assertEquals(self::FISCAL_60, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'le plan fiscal');

		// 2027 : 2 200,00 d'écart, dont 1 800,00 repris au 145
		$this->assertEquals(['2027' => 1800.0], $this->getColumn($eAsset, 'excessRecovery'), 'le dérogatoire de 2026 est repris');
		$this->assertEquals(['2027' => 400.0, '2028' => 2200.0, '2029' => 2200.0], $this->getColumn($eAsset, 'reintegrated'), 'le reste est réintégré');
		$this->assertEquals(['2030' => 4800.0], $this->getColumn($eAsset, 'reintegratedDeducted'), 'et déduit la dernière année fiscale');

	}

	/** La sortie au 01/07/2027, après six mois, solde 4 166,67 au compte 28 et 3 033,33 au 145 : 7 200,00, l'amortissement fiscal sur 60 mois. */
	public function testASaleFollowsTheFiscalPlan(): void {

		$eAsset = $this->revise($this->createAsset(96, 60), 120);

		$cOperation = AssetLib::dispose($eAsset, ['endedDate' => '2027-07-01', 'disposalReason' => Asset::SCRAPPING, 'amountSold' => ''], simulate: TRUE);

		$sum = fn(string $class, string $type): float => round($cOperation->find(fn($e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], $class) and $e['type'] === $type)->sum('amount'), 2);

		$this->assertEquals(4166.67, $sum('28', \journal\Operation::DEBIT), 'le cumul comptable, 3 000,00 et 1 166,67');
		$this->assertEquals(3033.33, $sum('145', \journal\Operation::DEBIT), 'le dérogatoire repris, 1 800,00 et 1 233,33');

	}

	/** Une seule durée : les deux changent, et reviennent ensemble. */
	public function testASingleDurationChangesBoth(): void {

		$eAsset = $this->createAsset(96, 96);
		$before = $this->getColumn($eAsset, 'amortizationValue');

		$eAsset = $this->revise($eAsset, 120);
		$this->assertEquals([120, 120, [[96, 120, 96]]], $this->getDurations($eAsset), 'les deux durées suivent');
		$this->assertFalse($eAsset['isExcess'], 'sans écart entre les deux plans');

		$eAsset = $this->revise($eAsset, 144);
		$this->assertEquals([144, 144, [[96, 144, 96]]], $this->getDurations($eAsset), 'une seconde saisie garde la trace des deux durées d\'origine');

		$eAsset = $this->revise($eAsset, 96);
		$this->assertEquals([96, 96, []], $this->getDurations($eAsset), 'le retour rend les deux');
		$this->assertEquals($before, $this->getColumn($eAsset, 'amortizationValue'), 'et le plan');

	}

	/** Une seule durée et un fiscal dégressif : la durée fiscale change, donc son taux, de 28,13 à 22,50 %. */
	public function testASingleDurationChangesTheDegressiveRate(): void {

		$eAsset = $this->createAsset(96, 96, ['fiscalMode' => Asset::DEGRESSIVE]);
		$fiscal = $this->getColumn($eAsset, 'fiscalAmortizationValue');
		$this->assertEquals([6751.2, 4852.09], [$fiscal['2026'], $fiscal['2027']], 'avant');

		$eAsset = $this->revise($eAsset, 120);
		$fiscal = $this->getColumn($eAsset, 'fiscalAmortizationValue');

		$this->assertEquals([120, 120, [[96, 120, 96]]], $this->getDurations($eAsset));
		$this->assertEquals([6751.2, 3880.98], [$fiscal['2026'], $fiscal['2027']], '2026 garde son taux, 2027 prend le nouveau');

	}

	/** Une durée comptable ramenée à la durée fiscale : les deux plans diffèrent encore, 5 250,00 contre 4 800,00 par an. */
	public function testAnEconomicDurationBroughtToTheFiscalOne(): void {

		$eAsset = $this->revise($this->createAsset(96, 60), 60);

		$this->assertEquals([60, 60, [[96, 60, 60]]], $this->getDurations($eAsset));
		$this->assertTrue($eAsset['isExcess'], 'la fiche garde son volet fiscal');
		$this->assertEquals(self::FISCAL_60, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'le plan fiscal');
		$this->assertEquals(['2027' => 450.0, '2028' => 450.0, '2029' => 450.0, '2030' => 450.0], $this->getColumn($eAsset, 'excessRecovery'), 'les 1 800,00 de 2026 sont repris');

		// Une seconde saisie du même exercice se juge sur les deux durées d'origine, pas sur la fiche à 60 et 60
		$eAsset = $this->revise($eAsset, 120);
		$this->assertEquals([120, 60, [[96, 120, 60]]], $this->getDurations($eAsset), 'la durée fiscale reste');

	}

	/** 120 et 60 mois, ramenés à 60 puis corrigés à 80 dans le même exercice : la fiche à 60 et 60 ne fait pas une seule durée. */
	public function testASecondEntryInTheSameYearKeepsTheFiscalDuration(): void {

		$eAsset = $this->revise($this->createAsset(120, 60), 60);
		$this->assertEquals([60, 60, [[120, 60, 60]]], $this->getDurations($eAsset), 'première saisie');

		$eAsset = $this->revise($eAsset, 80);
		$this->assertEquals([80, 60, [[120, 80, 60]]], $this->getDurations($eAsset), 'seconde saisie');
		$this->assertEquals(self::FISCAL_60, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'le plan fiscal');

	}

	/** 120 et 120 mois, révisés à 60 puis ramenés à 120 : la révision est effacée et la durée fiscale revient aussi. */
	public function testReturningToTheOriginalDurationGivesBackBoth(): void {

		$eAsset = $this->revise($this->createAsset(120, 120), 60);
		$this->assertEquals([60, 60, [[120, 60, 120]]], $this->getDurations($eAsset), 'révisé');

		$this->assertEquals([120, 120, []], $this->getDurations($this->revise($eAsset, 120)), 'revenu');

	}

	/**
	 * Ramené à 60 mois en 2027, puis porté à 84 en 2028 : les deux durées de la fiche étaient égales, pas les deux plans. La
	 * durée fiscale ne change toujours pas, et le panneau le dit.
	 */
	public function testARevisionAfterTheDurationsMet(): void {

		$eAsset = $this->revise($this->createAsset(96, 60), 60);

		$this->createFinancialYear2028();

		$panel = $this->getPanel($eAsset, '2028');
		$this->assertTrue(str_contains($panel, 'Durée économique actuelle 60 mois Cette durée est celle de la comptabilité. Durée fiscale 60 mois Cette durée ne sera pas modifiée.'), 'le panneau : '.$panel);

		$eAsset = $this->revise($eAsset, 84, year: '2028');

		$this->assertEquals([84, 60, [[96, 60, 60], [60, 84, 60]]], $this->getDurations($eAsset), 'la durée fiscale reste');
		$this->assertEquals(self::FISCAL_60, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'le plan fiscal aussi');

		// 15 750,00 sur les 60 mois restants
		$this->assertEquals(['2026' => 3000.0, '2027' => 5250.0, '2028' => 3150.0, '2029' => 3150.0, '2030' => 3150.0, '2031' => 3150.0, '2032' => 3150.0], $this->getColumn($eAsset, 'amortizationValue'), 'le plan comptable');
		$this->assertEquals(['2026' => 1800.0, '2028' => 1650.0, '2029' => 1650.0, '2030' => 1650.0], $this->getColumn($eAsset, 'excessDotation'), 'le dérogatoire doté');
		$this->assertEquals(['2027' => 450.0, '2031' => 3150.0, '2032' => 3150.0], $this->getColumn($eAsset, 'excessRecovery'), 'le dérogatoire repris');

		// Une seconde saisie en 2028 se juge de même, puis le retour à 60 mois
		$this->assertEquals([72, 60, [[96, 60, 60], [60, 72, 60]]], $this->getDurations($this->revise($eAsset, 72, year: '2028')), 'corrigée à 72');
		$this->assertEquals([60, 60, [[96, 60, 60]]], $this->getDurations($this->revise($eAsset, 60, year: '2028')), 'rendue à 60');

	}

	/**
	 * Une révision d'avant `fiscalDurationOld` garde son effet sur les deux plans : 3 000,00 puis 2 333,33 au fiscal. Quand
	 * la structure corrige ensuite la durée fiscale sur la fiche, le plan fiscal la suit. La valeur résiduelle ouvre le
	 * volet fiscal d'une fiche à 120 et 120 mois.
	 */
	public function testARevisionWithoutTheFiscalDurationKeepsItsEffect(): void {

		$eAsset = $this->revise($this->createAsset(96, 96, ['residualValue' => 4000.0]), 120);

		Revision::model()->whereAsset($eAsset)->update(['fiscalDurationOld' => NULL]);

		$eAsset = AssetLib::getById($eAsset['id']);
		$fiscal = $this->getColumn($eAsset, 'fiscalAmortizationValue');

		$this->assertEquals([120, 120, [[96, 120, NULL]]], $this->getDurations($eAsset));
		$this->assertEquals([3000.0, 2333.33, 2333.33], [$fiscal['2026'], $fiscal['2027'], $fiscal['2028']], 'le plan fiscal suit la révision');

		$eAssetRevised = $this->revise($eAsset, 144);
		$this->assertEquals([144, 144, [[96, 144, NULL]]], $this->getDurations($eAssetRevised), 'une seconde saisie change les deux, sans inventer la durée perdue');

		AssetLib::update($eAssetRevised->merge(['fiscalDuration' => 60]), ['fiscalDuration']);

		$eAssetCorrected = AssetLib::getById($eAsset['id']);
		$this->assertEquals(self::FISCAL_60, $this->getColumn($eAssetCorrected, 'fiscalAmortizationValue'), 'la durée fiscale corrigée vaut depuis l\'origine');

		$this->assertEquals([120, 60, [[96, 120, 60]]], $this->getDurations($this->revise($eAssetCorrected, 120)), 'et une nouvelle saisie ne la remplace plus');

	}

	/** Sans amortissement fiscal, la durée fiscale est vide et le reste. */
	public function testAnAssetWithoutFiscalPlanHasNoFiscalDuration(): void {

		$eAsset = $this->createAsset(96, NULL, ['fiscalMode' => Asset::WITHOUT]);
		$this->assertEquals([96, NULL, []], $this->getDurations($eAsset), 'décor : pas de durée fiscale');

		$this->assertFalse(str_contains($this->getPanel($eAsset), 'fiscale'), 'le panneau n\'en parle pas');

		$eAsset = $this->revise($eAsset, 120);
		$this->assertEquals([120, NULL, [[96, 120, NULL]]], $this->getDurations($eAsset));

		$this->assertEquals([96, NULL, []], $this->getDurations($this->revise($eAsset, 96)));

	}

	/** La moitié vendue après une révision qui a rendu les durées égales : la part gardée continue le plan fiscal du bien. */
	public function testTheKeptPartKeepsTheFiscalPlan(): void {

		$eAsset = $this->revise($this->createAsset(96, 60), 60);

		AssetLib::disposePartially($eAsset, 12000.0, ['disposalReason' => Asset::SCRAPPING, 'endedDate' => '2027-07-01'], simulate: FALSE);

		$eAssetKept = AssetLib::getById(AssetLib::getById($eAsset['id'])['eAssetKept']['id']);

		// Moitié de 1 800,00 dotés en 2026 moins 225,00 repris au premier semestre 2027
		$this->assertEquals([60, 60, 787.5], [$eAssetKept['economicDuration'], $eAssetKept['fiscalDuration'], (float)$eAssetKept['excessAmortization']]);
		$this->assertTrue($eAssetKept['isExcess'], 'la part gardée a un volet fiscal');
		$this->assertEquals(['2027' => 1200.0, '2028' => 2400.0, '2029' => 2400.0, '2030' => 2400.0], $this->getColumn($eAssetKept, 'fiscalAmortizationValue'), 'son plan fiscal');

		// Révisée à son tour, sans révision à elle avant : les deux plans sont séparés depuis le bien d'origine
		$this->createFinancialYear2028();

		$eAssetKept = $this->revise($eAssetKept, 84, year: '2028');
		$this->assertEquals([84, 60, [[60, 84, 60]]], $this->getDurations($eAssetKept), 'la durée fiscale de la part gardée reste');
		$this->assertEquals(['2027' => 1200.0, '2028' => 2400.0, '2029' => 2400.0, '2030' => 2400.0], $this->getColumn($eAssetKept, 'fiscalAmortizationValue'), 'son plan fiscal aussi');

	}

	/**
	 * Un bien de 2024 repris au 01/01/2026 avec 6 000,00 d'amortissement comptable et 3 600,00 de dérogatoire, soit 9 600,00
	 * déduits : le plan fiscal part de ce cumul, avant comme après le changement de durée.
	 */
	public function testAResumedAssetStartsFromItsFiscalAmount(): void {

		$resumed = ['acquisitionDate' => '2024-01-01', 'startDate' => '2024-01-01', 'resumeDate' => '2026-01-01', 'economicAmortization' => 6000.0];
		$expected = ['2026' => 4800.0, '2027' => 4800.0, '2028' => 4800.0];

		$eAsset = $this->createAsset(96, 60, $resumed);

		// Sans build() : le solde du 145 se déclare à la modification de la fiche, que ce cas n'éprouve pas
		Asset::model()->whereId($eAsset['id'])->update(['excessAmortization' => 3600.0, 'excessRecovery' => 0.0]);

		$eAsset = AssetLib::getById($eAsset['id']);
		$this->assertEquals($expected, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'avant');

		$eAsset = $this->revise($eAsset, 120);

		$this->assertEquals([120, 60, [[96, 120, 60]]], $this->getDurations($eAsset));
		$this->assertEquals($expected, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'après');

		// 15 000,00 sur les 84 mois restants
		$economic = $this->getColumn($eAsset, 'amortizationValue');
		$this->assertEquals([3000.0, 2142.86], [$economic['2026'], $economic['2027']], 'le plan comptable');

	}

	private function correctFiscalDuration(Asset $eAsset, int $duration): \Throwable {

		return $this->replayPage('asset/index', 'doUpdate', 'POST', AssetFixtureTest::getUserByStructure($this->eStructure), [
			'structure' => $this->eStructure['id'], 'id' => $eAsset['id'], 'fiscalDuration' => $duration,
			'economicDurationScale' => 'month', 'fiscalDurationScale' => 'month',
		] + $eAsset->extracts(AssetLib::getPropertiesUpdate('api')), address: ['financialYear' => $this->findFinancialYearByYear('2027')['id']]);

	}

	/**
	 * La durée fiscale d'une fiche à 120 et 120 mois se corrige à 60 tant que 2026 n'a rien doté : 4 800,00 par an depuis
	 * l'origine. 2026 clos la refuse, et 2026 rouvert aussi, tant que sa dotation est là.
	 */
	public function testAClosedYearRefusesTheFiscalCorrection(): void {

		$eAsset = $this->createAsset(120, 120);
		$eFinancialYear = $this->findFinancialYearByYear('2026');

		AssetLib::amortizeAll($eFinancialYear);
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-03-01']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$read = fn(): array => $this->getDurations(AssetLib::getById($eAsset['id']));

		$thrown = $this->correctFiscalDuration(AssetLib::getById($eAsset['id']), 60);
		$this->assertFalse($thrown instanceof \ReloadAction, '2026 clos : '.$this->describeThrown($thrown));
		$this->assertEquals([120, 120, []], $read(), '2026 clos, rien ne change');

		\financialYear\FinancialYearLib::reopen($this->findFinancialYearByYear('2026'));

		$thrown = $this->correctFiscalDuration(AssetLib::getById($eAsset['id']), 60);
		$this->assertFalse($thrown instanceof \ReloadAction, '2026 rouvert, dotation gardée : '.$this->describeThrown($thrown));
		$this->assertEquals([120, 120, []], $read(), '2026 rouvert, rien ne change');

		// Le produit n'offre pas encore ce geste (chantier engagement, lot dotation-annulee-exercice-rouvert) : la dotation s'efface ici en
		// base, et la suite ne prouve que le calcul
		Amortization::model()->whereAsset($eAsset)->delete();

		$thrown = $this->correctFiscalDuration(AssetLib::getById($eAsset['id']), 60);
		$this->assertTrue($thrown instanceof \ReloadAction, 'dotation retirée : '.$this->describeThrown($thrown));
		$this->assertEquals([120, 60, []], $read(), 'la durée fiscale est corrigée');
		$this->assertEquals(self::FISCAL_60, $this->getColumn(AssetLib::getById($eAsset['id']), 'fiscalAmortizationValue'), 'le plan repart de l\'origine');

	}

	/** 2027 au micro-BA : le dérogatoire doté au réel en 2026 est repris, rien ne se dote. */
	public function testMicroRecoversWithoutAllocating(): void {

		$eAssetShorter = $this->createAsset(96, 60);
		$eAssetLonger = $this->createAsset(96, 60);
		$eAssetUnder = $this->createAsset(96, 60);
		$eAssetResidual = $this->createAsset(96, 60, ['residualValue' => 100.0]);
		$eAssetSlower = $this->createAsset(48, 60);

		// Sans build() : l'écran refuse de changer le régime d'un exercice qui a des écritures
		\financialYear\FinancialYear::model()->update($this->findFinancialYearByYear('2027'), ['taxSystem' => \financialYear\FinancialYear::MICRO_BA, 'incomeTax' => NULL]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eAsset = $this->revise($eAssetShorter, 60);
		$this->assertEquals([60, 60, [[96, 60, 60]]], $this->getDurations($eAsset));
		$this->assertEquals(450.0, $this->getColumn($eAsset, 'excessRecovery')['2027'] ?? 0.0, 'ramené à 60, 2027 reprend');
		$this->assertEquals(0.0, $this->getColumn($eAsset, 'excessDotation')['2027'] ?? 0.0, 'ramené à 60, 2027 ne dote pas');

		$eAsset = $this->revise($eAssetLonger, 120);
		$this->assertEquals([120, 60, [[96, 120, 60]]], $this->getDurations($eAsset));
		$this->assertEquals(0.0, $this->getColumn($eAsset, 'excessDotation')['2027'] ?? 0.0, 'porté à 120, 2027 ne dote pas');

		// 7 000,00 en comptabilité contre 4 800,00 au fiscal, dans la limite des 1 800,00 de 2026. La durée fiscale est passée au-dessus
		$eAsset = $this->revise($eAssetUnder, 48);
		$this->assertEquals([48, 60, [[96, 48, 60]]], $this->getDurations($eAsset));
		$this->assertEquals(['2027' => 1800.0], $this->getColumn($eAsset, 'excessRecovery'), 'ramené à 48, 2027 reprend tout le dérogatoire');
		$this->assertEquals([], $this->getColumn($eAsset, 'reintegrated'), 'et ne réintègre rien');

		// 20 912,50 sur 48 mois, 5 228,13 en 2027. Il ne reste que la résiduelle entre deux durées égales
		$eAsset = $this->revise($eAssetResidual, 60);
		$this->assertEquals([60, 60, [[96, 60, 60]]], $this->getDurations($eAsset));
		$recovery = $this->getColumn($eAsset, 'excessRecovery');
		$this->assertEquals(428.13, $recovery['2027'] ?? 0.0, 'avec une valeur résiduelle, 2027 reprend');

		// 5 228,125 par an, à un centime d'arrondi près selon l'année
		foreach(['2028', '2029', '2030'] as $year) {
			$this->assertTrue(abs(($recovery[$year] ?? 0.0) - 428.125) < 0.02, 'avec une valeur résiduelle, '.$year.' reprend '.($recovery[$year] ?? 0.0));
		}

		// 4 800,00 au fiscal contre 2 987,50 en 2026. Les 100,00 de la résiduelle restent au 145 jusqu'à la sortie
		$this->assertEquals(['2026' => 1812.5], $this->getColumn($eAsset, 'excessDotation'), 'avec une valeur résiduelle, seul 2026 dote');
		$this->assertEquals(['2027', '2028', '2029', '2030'], array_map(strval(...), array_keys($recovery)), 'aucune reprise après 2030');
		$this->assertEquals(1712.5, round(array_sum($recovery), 2), 'il reste 100,00 au dérogatoire fin 2030');

		// Un bien dont la durée fiscale a toujours été la plus longue : la révision ne lui ouvre aucune reprise
		$eAsset = $this->revise($eAssetSlower, 36);
		$this->assertEquals([36, 60, [[48, 36, 60]]], $this->getDurations($eAsset));
		$this->assertEquals([], $this->getColumn($eAsset, 'excessRecovery'), 'durée fiscale plus longue dès l\'origine, rien à reprendre');

	}

	/** Les textes du panneau, mot pour mot : un bien à deux durées, puis un bien à une seule. */
	public function testThePanelTellsWhatHappensToTheFiscalDuration(): void {

		$panel = $this->getPanel($this->createAsset(96, 60));

		foreach([
			'Durée économique actuelle 96 mois Cette durée est celle de la comptabilité.',
			'Durée fiscale 60 mois Cette durée ne sera pas modifiée.',
			'Nouvelle durée économique totale',
			'Comptée depuis la mise en service, le 01/01/2026.',
		] as $text) {
			$this->assertTrue(str_contains($panel, $text), 'deux durées : '.$text.' dans '.$panel);
		}

		$panel = $this->getPanel($this->createAsset(96, 96));

		foreach([
			'Durée actuelle 96 mois La nouvelle durée remplacera aussi la durée fiscale, actuellement de 96 mois.',
			'Nouvelle durée totale',
		] as $text) {
			$this->assertTrue(str_contains($panel, $text), 'une durée : '.$text.' dans '.$panel);
		}

		$this->assertFalse(str_contains($panel, 'ne sera pas modifiée'), 'une seule durée change des deux côtés');

		// Les mêmes biens, déjà passés à 120 mois sur cet exercice
		$panel = $this->getPanel($this->revise($this->createAsset(96, 60), 120));
		$this->assertTrue(str_contains($panel, 'La durée économique a déjà été modifiée pour cet exercice, de 96 à 120 mois. La durée que vous allez indiquer remplacera celle de 120 mois. Pour revenir à la durée précédente, indiquez 96 mois. Durée économique actuelle 120 mois Cette durée est celle de la comptabilité. Durée fiscale 60 mois Cette durée ne sera pas modifiée.'), 'deux durées, déjà modifié : '.$panel);

		$panel = $this->getPanel($this->revise($this->createAsset(96, 96), 120));
		$this->assertTrue(str_contains($panel, 'La durée a déjà été modifiée pour cet exercice, de 96 à 120 mois. La durée que vous allez indiquer remplacera celle de 120 mois. Pour revenir à la durée précédente, indiquez 96 mois. Durée actuelle 120 mois La nouvelle durée remplacera aussi la durée fiscale, actuellement de 120 mois.'), 'une durée, déjà modifié : '.$panel);

	}

	/** Le message dit ce qui s'est passé : une durée enregistrée sans changement n'en rétablit aucune. */
	public function testTheMessageTellsWhatHappened(): void {

		$eAsset = $this->createAsset(96, 60);

		foreach([
			[96, '', 'Revision::unchanged'],
			[120, '', 'Revision::created'],
			[120, 'Usage revu', 'Revision::reason.updated'],
			[120, 'Usage revu', 'Revision::unchanged'],
			[132, 'Usage revu', 'Revision::created'],
			[96, '', 'Revision::deleted'],
			[96, '', 'Revision::unchanged'],
		] as [$duration, $reason, $fqn]) {

			$thrown = $this->replayRevision('doCreate', 'POST', $eAsset, ['durationNew' => (string)$duration, 'reason' => $reason]);

			if($this->assertTrue($thrown instanceof \ReloadAction, $duration.' mois : '.$this->describeThrown($thrown))) {
				$this->assertEquals($fqn, new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown), $duration.' mois');
				$this->assertTrue(AlertUi::getSuccess($fqn) !== NULL, $fqn.' a son texte');
			}

		}

		// La durée corrigée sur la fiche après la révision : le message suit ce que l'envoi change, sur la fiche ou au plan
		foreach([[144, 120, 'Revision::created', [120, 60, [[96, 120, 60]]]], [96, 96, 'Revision::deleted', [96, 60, []]], [144, 144, 'Revision::created', [144, 60, [[96, 144, 60]]]]] as [$durationAsset, $duration, $fqn, $durations]) {

			$label = 'fiche à '.$durationAsset.', envoi de '.$duration;

			$this->revise($eAsset, 120);
			Asset::model()->update($eAsset, ['economicDuration' => $durationAsset]);

			$thrown = $this->replayRevision('doCreate', 'POST', $eAsset, ['durationNew' => (string)$duration, 'reason' => '']);

			if($this->assertTrue($thrown instanceof \ReloadAction, $label.' : '.$this->describeThrown($thrown))) {
				$this->assertEquals($fqn, new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown), $label);
				$this->assertEquals($durations, $this->getDurations(AssetLib::getById($eAsset['id'])), $label);
			}

		}

	}

	/** La fiche créée en comptabilité, puis révisée sous chaque régime : la durée fiscale est gardée partout, elle peut resservir au réel. */
	public function testEveryRegimeKeepsTheFiscalDuration(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setTenue(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$eAssetTwo = $this->createAsset(96, 60, ['acquisitionVat' => $hasVat]);
			$eAssetOne = $this->createAsset(96, 96, ['acquisitionVat' => $hasVat]);

			foreach(['2026', '2027'] as $year) {
				$this->applyRegime($this->findFinancialYearByYear($year), $accountingMode, $hasVat);
			}

			\structure\StructureLib::loadAccountingApi(\structure\Structure::getConnected());

			$label = self::getRegimeLabel($accountingMode, $hasVat);

			$this->assertEquals([120, 60, [[96, 120, 60]]], $this->getDurations($this->revise($eAssetTwo, 120, $label)), $label.'deux durées');
			$this->assertEquals([120, 120, [[96, 120, 96]]], $this->getDurations($this->revise($eAssetOne, 120, $label)), $label.'une seule');

		});

	}

	/** La durée fiscale corrigée sur la fiche après une révision qui les avait changées toutes les deux : une nouvelle saisie du même exercice la garde. */
	public function testAFiscalDurationCorrectedOnTheAssetIsKept(): void {

		$eAsset = $this->revise($this->createAsset(96, 96), 120);
		$this->assertEquals([120, 120, [[96, 120, 96]]], $this->getDurations($eAsset));

		$thrown = $this->correctFiscalDuration($eAsset, 96);
		$this->assertTrue($thrown instanceof \ReloadAction, 'la fiche se corrige : '.$this->describeThrown($thrown));

		$panel = $this->getPanel(AssetLib::getById($eAsset['id']));
		$this->assertTrue(str_contains($panel, 'Durée fiscale 96 mois Cette durée ne sera pas modifiée.'), 'le panneau : '.$panel);

		$eAsset = $this->revise(AssetLib::getById($eAsset['id']), 144);
		$this->assertEquals([144, 96, [[96, 144, 96]]], $this->getDurations($eAsset), 'la durée fiscale corrigée reste');
		$this->assertEquals(array_fill_keys(['2026', '2027', '2028', '2029', '2030', '2031', '2032', '2033'], 3000.0), $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'le plan fiscal, 24 000,00 sur 96 mois');

		$eAsset = $this->revise($eAsset, 96);
		$this->assertEquals([96, 96, []], $this->getDurations($eAsset), 'le retour à la durée d\'origine');

	}

	/** Une part gardée elle-même vendue pour moitié : la révision du premier bien, deux rangs plus haut, garde encore la durée fiscale. */
	public function testAPartOfAKeptPartKeepsTheFiscalDuration(): void {

		$eAsset = $this->revise($this->createAsset(96, 60), 60);

		foreach([[12000.0, '2027-07-01'], [6000.0, '2027-10-01']] as [$disposed, $endedDate]) {
			AssetLib::disposePartially($eAsset, $disposed, ['disposalReason' => Asset::SCRAPPING, 'endedDate' => $endedDate], simulate: FALSE);
			$eAsset = AssetLib::getById(AssetLib::getById($eAsset['id'])['eAssetKept']['id']);
		}

		$this->assertEquals([6000.0, TRUE], [(float)$eAsset['value'], $eAsset['isExcess']], 'le quart gardé a un volet fiscal');

		$this->createFinancialYear2028();

		$eAsset = $this->revise($eAsset, 84, year: '2028');
		$this->assertEquals([84, 60, [[60, 84, 60]]], $this->getDurations($eAsset));

	}

	/** La révision de 2027, seule à dire que les plans sont séparés, est retirée après celle de 2028 : la durée fiscale reste. */
	public function testTheFiscalDurationOutlivesAWithdrawnRevision(): void {

		$eAsset = $this->revise($this->createAsset(96, 60), 60);

		$this->createFinancialYear2028();

		$eAsset = $this->revise($eAsset, 84, year: '2028');
		$eAsset = $this->revise($eAsset, 96);
		$eAsset = $this->revise($eAsset, 72, year: '2028');

		$this->assertEquals([72, 60], [$eAsset['economicDuration'], $eAsset['fiscalDuration']]);
		$this->assertEquals(self::FISCAL_60, $this->getColumn($eAsset, 'fiscalAmortizationValue'), 'le plan fiscal');

	}

	/** La fiche est passée de 96 à 120 des deux côtés entre l'ouverture du panneau et l'envoi : les durées d'avant se relisent sous le verrou. */
	public function testTheOldDurationsAreReadUnderLock(): void {

		$eFinancialYear = $this->findFinancialYearByYear('2027');
		$eAssetRead = $this->createAsset(96, 96);

		Asset::model()->whereId($eAssetRead['id'])->update(['economicDuration' => 120, 'fiscalDuration' => 120]);

		RevisionLib::create(new Revision([
			'asset' => $eAssetRead,
			'type' => Revision::DURATION,
			'date' => $eFinancialYear['startDate'],
			'financialYear' => $eFinancialYear,
			'amortizableBase' => 21600.0,
			'durationOld' => 96,
			'durationNew' => 144,
		]));

		$this->assertEquals([144, 144, [[120, 144, 120]]], $this->getDurations(AssetLib::getById($eAssetRead['id'])));

	}

	/** Le champ vidé ou absent de l'envoi est refusé : la fiche garde ses deux durées. */
	public function testAnEmptyDurationIsRefused(): void {

		$eAsset = $this->createAsset(96, 60);

		foreach([['durationNew' => '', 'reason' => ''], ['reason' => '']] as $input) {

			$thrown = $this->replayRevision('doCreate', 'POST', $eAsset, $input);

			$this->assertFalse($thrown instanceof \ReloadAction, json_encode($input).' : '.$this->describeThrown($thrown));
			$this->assertEquals([96, 60, []], $this->getDurations(AssetLib::getById($eAsset['id'])), json_encode($input));

		}

	}

}
?>

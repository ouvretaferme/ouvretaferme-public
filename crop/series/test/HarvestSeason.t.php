<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Une récolte prévue tombe l'année de la saison de sa série, la précédente ou la suivante, comme une intervention
 * (décidé le 2026-12-25). Une série de 2026 acceptait une récolte prévue en 2030, que ni la frise ni les récoltes de
 * la semaine ne montrent, et l'API répondait par une erreur interne dès 2354.
 *
 * La règle est jouée à chaque geste qui pose une récolte : l'API, le formulaire d'une série, l'import, le glissé sur la
 * frise, et le changement de saison, qui laisse la récolte à ses dates.
 *
 * Des cultures déjà enregistrées en sortent : elles se renvoient, se renomment, changent de saison, se décalent, se
 * continuent et se dupliquent comme avant, et la règle les attend au jour où leur récolte change. La copie d'un plan de
 * culture garde aussi l'écart de ses récoltes à la saison.
 *
 * Lancement : dev/test package=series file=HarvestSeason
 */
class HarvestSeasonTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const HARVEST = ['harvestPeriodExpected', 'harvestMonthsExpected', 'harvestWeeksExpected'];

	/** L'année qui suit celle d'aujourd'hui : la règle part de la saison de la série, et non du jour où l'on saisit. */
	protected function getSeason(): int {
		return (int)date('Y') + 1;
	}

	/** Une série change ici de saison d'un an, dans les deux sens : la structure ouvre ces trois saisons, dans sa configuration mémoïsée. */
	public function setUp(): void {

		parent::setUp();

		$eConfiguration = $this->eStructure->conf(\map\Configuration::class);

		$eConfiguration['seasonFirst'] = min($eConfiguration['seasonFirst'], $this->getSeason() - 1);
		$eConfiguration['seasonLast'] = max($eConfiguration['seasonLast'], $this->getSeason() + 1);

	}

	public function tearDown(): void {

		parent::tearDown();

		\map\ConfigurationLib::forget($this->eStructure);

	}

	/** Une semaine ou un mois comptés depuis la saison : `-1-W10` est la semaine 10 de l'année d'avant. */
	private function at(int $year, string $period): string {
		return ($this->getSeason() + $year).'-'.$period;
	}

	/**
	 * Par période, la liste qui porte la récolte, une récolte que la règle admet, puis celles qu'elle refuse. Chacune dure
	 * moins de deux ans, que CultivationLib::acceptHarvestSpan() refuserait. La dernière n'en sort que par son dernier mois.
	 */
	private function getHarvests(): array {

		return [
			Cultivation::MONTH => [
				'harvestMonthsExpected',
				[[$this->at(-1, '01'), $this->at(-1, '02')], [$this->at(1, '11'), $this->at(1, '12')]],
				[[$this->at(-2, '12')], [$this->at(2, '01')], ['2354-06'], ['9999-12'], [$this->at(1, '06'), $this->at(2, '01')]]
			],
			Cultivation::WEEK => [
				'harvestWeeksExpected',
				[[$this->at(-1, 'W01'), $this->at(-1, 'W02')], [$this->at(1, 'W51'), $this->at(1, 'W52')]],
				[[$this->at(-2, 'W52')], [$this->at(2, 'W01')], ['2354-W23'], ['9999-W10'], [$this->at(1, 'W23'), $this->at(2, 'W01')]]
			],
		];

	}

	/** Une récolte donnée par une seule des deux listes, l'autre laissée au calcul. */
	private function getHarvest(string $period, array $periods): array {

		return [
			'harvestPeriodExpected' => $period,
			'harvestMonthsExpected' => ($period === Cultivation::MONTH) ? $periods : NULL,
			'harvestWeeksExpected' => ($period === Cultivation::WEEK) ? $periods : NULL
		];

	}

	private function getCultivationBody(array $harvest): array {

		return $harvest + [
			'plant' => $this->createPlant()['id'],
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => NULL,
			'varieties' => [],
			'distance' => Cultivation::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => 30,
			'rowSpacing' => 40,
			'seedling' => Cultivation::YOUNG_PLANT,
			'seedlingSeeds' => 2,
			'mainUnit' => Cultivation::KG,
			'yieldExpected' => NULL
		];

	}

	private function put(int $id, array $harvest): array {
		return $this->callApi('PUT', 'seriesCultivation/{id}', body: ['properties' => self::HARVEST] + $harvest, get: ['id' => $id]);
	}

	/**
	 * Une culture dont la récolte est en base telle quelle, hors build(), qui refuserait celle qui sort de la règle. Par
	 * mois, elle porte toutes les semaines des mois de `$weeks`, comme le produit les écrit.
	 */
	private function createRecorded(array $weeks, string $period = Cultivation::WEEK, Series $eSeries = new Series()): Cultivation {

		$eCultivation = $this->createCultivation($eSeries->empty() ? $this->createSeries() : $eSeries, $this->createPlant());
		$months = \util\DateLib::convertWeeksToMonths($weeks);

		if($period === Cultivation::MONTH) {
			$weeks = \util\DateLib::convertMonthsToWeeks($months);
		}

		Cultivation::model()->update($eCultivation, [
			'harvestPeriodExpected' => $period,
			'harvestMonthsExpected' => $months,
			'harvestWeeksExpected' => $weeks,
		]);

		$this->assertEquals($weeks, $this->getWeeks($eCultivation), 'le décor porte sa récolte');

		return $eCultivation;

	}

	private function getRecorded(Cultivation $eCultivation): array {

		return Cultivation::model()
			->select(['season', ...self::HARVEST])
			->whereId($eCultivation['id'])
			->get()
			->extracts(['season', ...self::HARVEST]);

	}

	private function getWeeks(Cultivation $eCultivation): ?array {
		return $this->getRecorded($eCultivation)['harvestWeeksExpected'];
	}

	private function countSeries(): int {
		return Series::model()->whereStructure($this->eStructure)->count();
	}

	private function countCultivations(): int {
		return Cultivation::model()->whereStructure($this->eStructure)->count();
	}

	/** Un envoi de l'administrateur connecté : un appel de l'API laisse le compte ouvert sous sa clé, ce qu'une page n'est jamais. */
	private function post(string $path, array $input): \Throwable {

		\user\ConnectionLib::setOnline($this->getAdmin());

		return $this->replayPost($path, $input + ['structure' => (string)$this->eStructure['id']]);

	}

	/** Le refus d'une page, chaque code avec le champ qui le porte, et la phrase que l'écran en montre. */
	private function assertRefused(array $expected, \Throwable $thrown, string $label): void {

		$fails = ($thrown instanceof \FailAction) ? array_map(fn(array $fail) => [$fail[1], $fail[3]], $thrown->getFailWatch()->get()) : [];

		$this->assertEquals($expected, $fails, $label.' : '.$this->describeThrown($thrown));

		foreach($expected as [$code]) {
			$this->assertTrue(AlertUi::getError($code) !== NULL, $code.' a sa phrase');
		}

	}

	private function assertAccepted(\Throwable $thrown, string $label): void {
		$this->assertFalse($thrown instanceof \FailAction or $thrown instanceof \NotAction or ($thrown instanceof \Action) === FALSE, $label.' : '.$this->describeThrown($thrown));
	}

	/** Le refus de l'API, avec sa phrase. */
	private function assertApiRefused(string $code, array $response, string $label): void {

		$message = AlertUi::getError($code);

		$this->assertTrue($message !== NULL, $code.' a sa phrase');
		$this->assertEquals([400, [$code], [$message]], [$response['status'], array_column((array)$response['body'], 'code'), array_column((array)$response['body'], 'message')], $label.' : '.json_encode($response['body']));

	}

	/** Une production comme la frise la poste, plantée en semaine 15 de la saison. */
	private function getProduction(\plant\Plant $ePlant, array $weeks, array $fields = []): array {

		return $fields + [
			'plant' => (string)$ePlant['id'],
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => '',
			'varieties' => ['variety' => [''], 'varietyCreate' => [''], 'varietyPartPercent' => ['100']],
			'distance' => Cultivation::SPACING,
			'density' => '',
			'rows' => '',
			'plantSpacing' => '',
			'rowSpacing' => '',
			'seedling' => Cultivation::YOUNG_PLANT_BOUGHT,
			'seedlingSeeds' => '',
			'yieldExpected' => '',
			'mainUnit' => Cultivation::KG,
			'actions' => [ACTION_PLANTATION => $this->at(0, 'W15')],
			'actionsTools' => [],
			'harvestWeeksExpected' => $weeks,
		];

	}

	private function getInput(string $name, array $productions, array $fields = []): array {

		$input = $fields + [
			'season' => (string)$this->getSeason(),
			'name' => $name,
			'cycle' => Series::ANNUAL,
			'mode' => Series::OPEN_FIELD,
			'use' => Series::BLOCK,
			'sequence' => '',
			'areaTarget' => '100',
			'lengthTarget' => '',
			'bedWidth' => '',
			'alleyWidth' => '',
		];

		foreach($productions as $index => $production) {
			foreach($production as $property => $value) {
				$input[$property][$index] = $value;
			}
		}

		return $input;

	}

	/** Le formulaire d'une série déjà enregistrée, avec la récolte que sa frise montre ou celle qu'on y pose. */
	private function update(Cultivation $eCultivation, string $name, array $weeks, array $productions = [], array $fields = []): \Throwable {

		$production = $this->getProduction($eCultivation['plant'], $weeks, ['seedling' => '', 'actions' => []]);

		return $this->post('series/series:doUpdate', [
			'id' => (string)$eCultivation['series']['id'],
			'cultivation' => [(string)$eCultivation['id']],
		] + $this->getInput($name, [$production, ...$productions], $fields));

	}

	private function getName(Cultivation $eCultivation): string {
		return Series::model()->select('name')->whereId($eCultivation['series']['id'])->get()['name'];
	}

	/** Une culture créée par l'API, la seule voie qui donne à la série une récolte par mois aussi bien que par semaine. */
	public function testApiCultivationCreate(): void {

		foreach($this->getHarvests() as $period => [$property, $accepted, $refused]) {

			$eSeries = $this->createSeries();
			$post = fn(array $periods): array => $this->callApi('POST', 'seriesCultivation', body: ['series' => $eSeries['id']] + $this->getCultivationBody($this->getHarvest($period, $periods)));

			$count = $this->countCultivations();

			foreach($refused as $periods) {
				$this->assertApiRefused('Cultivation::'.$property.'.season', $post($periods), implode(' et ', $periods));
			}

			$this->assertEquals($count, $this->countCultivations(), 'aucune culture ne s\'est créée');

			foreach($accepted as $periods) {

				$response = $post($periods);
				$this->assertEquals([201, $periods], [$response['status'], $response['body'][$property] ?? NULL], implode(' et ', $periods).' : '.json_encode($response['body']));

			}

		}

	}

	/** Une série arrive avec ses cultures : une seule récolte trop loin la refuse, quel que soit son rang. */
	public function testApiSeriesCreate(): void {

		$post = fn(array $cultivations): array => $this->callApi('POST', 'series', body: [
			'sequence' => NULL,
			'name' => 'Série du décor',
			'cycle' => Series::ANNUAL,
			'use' => Series::BLOCK,
			'mode' => Series::OPEN_FIELD,
			'season' => $this->getSeason(),
			'areaTarget' => 100,
			'lengthTarget' => NULL,
			'bedWidth' => NULL,
			'alleyWidth' => NULL,
			'cultivations' => $cultivations
		]);

		foreach($this->getHarvests() as $period => [$property, $accepted, $refused]) {

			$count = $this->countSeries();
			$cultivations = array_map(fn(array $periods) => $this->getCultivationBody($this->getHarvest($period, $periods)), $accepted);

			foreach($refused as $periods) {

				$cultivationBeyond = $this->getCultivationBody($this->getHarvest($period, $periods));

				$this->assertApiRefused('Cultivation::'.$property.'.season', $post([$cultivations[0], $cultivationBeyond]), implode(' et ', $periods).', la seconde');
				$this->assertApiRefused('Cultivation::'.$property.'.season', $post([$cultivationBeyond, $cultivations[0]]), implode(' et ', $periods).', la première');

			}

			$this->assertEquals($count, $this->countSeries(), 'aucune série ne s\'est créée');

			$response = $post($cultivations);

			if($this->assertEquals(201, $response['status'], json_encode($response['body']))) {
				$this->assertEquals($accepted, Cultivation::model()->select($property)->whereSeries($response['body']['id'])->sort('id')->getCollection()->getColumn($property), 'les deux récoltes sont en base');
			}

		}

	}

	public function testApiUpdate(): void {

		foreach($this->getHarvests() as $period => [$property, $accepted, $refused]) {

			$eCultivation = $this->createRecorded([$this->at(0, 'W23')]);
			$recorded = $this->getRecorded($eCultivation);

			foreach($refused as $periods) {
				$this->assertApiRefused('Cultivation::'.$property.'.season', $this->put($eCultivation['id'], $this->getHarvest($period, $periods)), implode(' et ', $periods));
			}

			$this->assertEquals($recorded, $this->getRecorded($eCultivation), 'la récolte reste');

			foreach($accepted as $periods) {

				$response = $this->put($eCultivation['id'], $this->getHarvest($period, $periods));
				$this->assertEquals([200, $periods], [$response['status'], $this->getRecorded($eCultivation)[$property]], implode(' et ', $periods).' : '.json_encode($response['body']));

			}

		}

	}

	/** Un client qui change autre chose renvoie la récolte qu'il a lue : elle passe, même hors de la règle. */
	public function testApiKeepsTheRecordedHarvest(): void {

		$harvests = [
			Cultivation::MONTH => ['harvestMonthsExpected', [$this->at(3, '06')], [[$this->at(3, '07')], [$this->at(2, '06')]], [$this->at(1, '06')]],
			Cultivation::WEEK => ['harvestWeeksExpected', [$this->at(3, 'W23'), $this->at(3, 'W24')], [[$this->at(3, 'W23')], [$this->at(2, 'W23'), $this->at(2, 'W24')]], [$this->at(1, 'W23')]],
		];

		foreach($harvests as $period => [$property, $periods, $refused, $accepted]) {

			$eCultivation = $this->createRecorded([$this->at(3, 'W23'), $this->at(3, 'W24')], $period);
			$recorded = $this->getRecorded($eCultivation);

			$this->assertEquals($periods, $recorded[$property], 'le décor porte sa récolte par '.$period);

			$read = $this->callApi('GET', 'seriesCultivation/{id}', get: ['id' => $eCultivation['id']])['body'];
			$body = array_intersect_key($read, array_flip(CultivationLib::getPropertiesUpdate('api')));

			$response = $this->callApi('PUT', 'seriesCultivation/{id}', body: ['yieldExpected' => 12.5] + $body, get: ['id' => $eCultivation['id']]);
			$this->assertEquals([200, 12.5], [$response['status'], $response['body']['yieldExpected'] ?? NULL], $period.', tout le corps : '.json_encode($response['body']));

			$response = $this->callApi('PUT', 'seriesCultivation/{id}', body: ['properties' => ['yieldExpected'], 'yieldExpected' => 14.5], get: ['id' => $eCultivation['id']]);
			$this->assertEquals([200, 14.5], [$response['status'], $response['body']['yieldExpected'] ?? NULL], $period.', le rendement seul : '.json_encode($response['body']));

			$this->assertEquals($recorded, $this->getRecorded($eCultivation), $period.', la récolte reste');

			foreach($refused as $periodsNew) {
				$this->assertApiRefused('Cultivation::'.$property.'.season', $this->put($eCultivation['id'], $this->getHarvest($period, $periodsNew)), $period.', '.implode(' et ', $periodsNew));
			}

			$this->assertEquals($recorded, $this->getRecorded($eCultivation), $period.', un refus n\'écrit rien');

			$response = $this->put($eCultivation['id'], $this->getHarvest($period, $accepted));
			$this->assertEquals([200, $accepted], [$response['status'], $this->getRecorded($eCultivation)[$property]], $period.', ramenée dans la règle : '.json_encode($response['body']));

		}

	}

	/** Compter la récolte par mois ou par semaine n'en change pas les dates, et ne la juge pas. */
	public function testApiPeriodChangeKeepsTheDates(): void {

		foreach([
			[Cultivation::WEEK, Cultivation::MONTH, 'harvestMonthsExpected'],
			[Cultivation::MONTH, Cultivation::WEEK, 'harvestWeeksExpected'],
		] as [$period, $periodNew, $property]) {

			$eCultivation = $this->createRecorded([$this->at(3, 'W23'), $this->at(3, 'W24')], $period);
			$periods = $this->getRecorded($eCultivation)[$property];

			$response = $this->put($eCultivation['id'], $this->getHarvest($periodNew, $periods));
			$recorded = $this->getRecorded($eCultivation);

			$this->assertEquals([200, $periodNew, $periods], [$response['status'], $recorded['harvestPeriodExpected'], $recorded[$property]], 'de '.$period.' à '.$periodNew.' : '.json_encode($response['body']));

			$this->assertApiRefused('Cultivation::'.$property.'.season', $this->put($eCultivation['id'], $this->getHarvest($periodNew, [$this->at(2, ($periodNew === Cultivation::MONTH) ? '06' : 'W23')])), 'de '.$period.' à '.$periodNew.', puis une autre date');

		}

	}

	/** L'année se juge avant la durée : une récolte trop loin et trop longue n'a qu'un refus, celui qui dit où la poser. */
	public function testApiYearComesBeforeLength(): void {

		$eCultivation = $this->createRecorded([$this->at(0, 'W23')]);

		foreach([
			'Cultivation::harvestWeeksExpected.season' => $this->getHarvest(Cultivation::WEEK, [$this->at(0, 'W23'), $this->at(3, 'W23')]),
			'Cultivation::harvestMonthsExpected.season' => $this->getHarvest(Cultivation::MONTH, [$this->at(0, '06'), $this->at(3, '06')]),
			'Cultivation::harvestWeeksExpected.span' => $this->getHarvest(Cultivation::WEEK, [$this->at(-1, 'W10'), $this->at(1, 'W20')]),
			'Cultivation::harvestMonthsExpected.span' => $this->getHarvest(Cultivation::MONTH, [$this->at(-1, '01'), $this->at(1, '06')]),
		] as $code => $harvest) {
			$this->assertApiRefused($code, $this->put($eCultivation['id'], $harvest), $code);
		}

	}

	/** Un mois ou une semaine qui n'existe pas répondait par un code sans phrase. */
	public function testApiUnknownPeriodsAreNamed(): void {

		$eCultivation = $this->createRecorded([$this->at(0, 'W23')]);

		$this->assertApiRefused('Cultivation::harvestMonthsExpected.months', $this->put($eCultivation['id'], $this->getHarvest(Cultivation::MONTH, [$this->at(0, '13')])), 'le mois 13');
		$this->assertApiRefused('Cultivation::harvestWeeksExpected.weeks', $this->put($eCultivation['id'], $this->getHarvest(Cultivation::WEEK, [$this->at(0, 'W60')])), 'la semaine 60');

		$this->assertEquals([$this->at(0, 'W23')], $this->getWeeks($eCultivation), 'la récolte reste');

	}

	public function testFormCreate(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$create = fn(array $weeks): \Throwable => $this->post('series/series:doCreate', $this->getInput('Série du formulaire', [
			$this->getProduction($this->createPlant(), [$this->at(0, 'W30')]),
			$this->getProduction($this->createPlant(), $weeks),
		]));

		$count = $this->countSeries();

		foreach([
			[[$this->at(-2, 'W52')], 'season'],
			[[$this->at(2, 'W01')], 'season'],
			[['9999-W10'], 'season'],
			[[$this->at(1, 'W23'), $this->at(2, 'W01')], 'season'],
			[[$this->at(0, 'W23'), $this->at(3, 'W23')], 'season'],
			[[$this->at(-1, 'W10'), $this->at(1, 'W20')], 'span'],
		] as [$weeks, $step]) {
			$this->assertRefused([['Cultivation::harvestWeeksExpected.'.$step, 'harvestWeeksExpected[1]']], $create($weeks), implode(' et ', $weeks));
		}

		$this->assertEquals($count, $this->countSeries(), 'aucune série ne s\'est créée');

		foreach([[$this->at(-1, 'W01'), $this->at(-1, 'W02')], [$this->at(1, 'W51'), $this->at(1, 'W52')]] as $weeks) {

			$this->assertAccepted($create($weeks), implode(' et ', $weeks));

			$eCultivation = Cultivation::model()
				->select('harvestWeeksExpected')
				->whereStructure($this->eStructure)
				->sort(['id' => SORT_DESC])
				->get();

			$this->assertEquals($weeks, $eCultivation['harvestWeeksExpected'], 'la récolte est en base');

		}

		$this->assertEquals($count + 2, $this->countSeries(), 'les deux séries sont créées');

	}

	public function testFormUpdate(): void {

		$weeks = [$this->at(0, 'W23')];
		$eCultivation = $this->createRecorded($weeks);

		foreach([[$this->at(-2, 'W52')], [$this->at(2, 'W01')]] as $weeksBeyond) {
			$this->assertRefused([['Cultivation::harvestWeeksExpected.season', 'harvestWeeksExpected[0]']], $this->update($eCultivation, 'Série refusée', $weeksBeyond), implode(' et ', $weeksBeyond));
		}

		$this->assertRefused([['Cultivation::harvestWeeksExpected.span', 'harvestWeeksExpected[0]']], $this->update($eCultivation, 'Série refusée', [$this->at(-1, 'W10'), $this->at(1, 'W20')]), 'plus de deux ans');

		// Une production ajoutée se juge comme à la création
		$production = $this->getProduction($this->createPlant(), [$this->at(2, 'W01')]);

		$this->assertRefused([['Cultivation::harvestWeeksExpected.season', 'harvestWeeksExpected[1]']], $this->update($eCultivation, 'Série refusée', $weeks, [$production]), 'une production ajoutée');

		$this->assertEquals([$weeks, 'Série du décor'], [$this->getWeeks($eCultivation), $this->getName($eCultivation)], 'un refus n\'écrit rien');

		foreach([[$this->at(-1, 'W01')], [$this->at(1, 'W52')]] as $weeksNew) {

			$this->assertAccepted($this->update($eCultivation, 'Série modifiée', $weeksNew), implode(' et ', $weeksNew));
			$this->assertEquals([$weeksNew, 'Série modifiée'], [$this->getWeeks($eCultivation), $this->getName($eCultivation)], 'la récolte est en base');

		}

	}

	/** Renommer une série dont la récolte sort de la règle ne demande pas de la changer. */
	public function testFormKeepsTheRecordedHarvest(): void {

		foreach([Cultivation::WEEK, Cultivation::MONTH] as $period) {

			$eCultivation = $this->createRecorded([$this->at(3, 'W23'), $this->at(3, 'W24')], $period);
			$recorded = $this->getRecorded($eCultivation);
			$weeksShown = Cultivation::model()->select(['harvestWeeksExpected', 'harvestMonthsExpected'])->whereId($eCultivation['id'])->get()->getHarvestWeeksShown();

			$this->assertAccepted($this->update($eCultivation, 'Série renommée', array_reverse($weeksShown)), $period.', la récolte montrée');
			$this->assertEquals([$recorded, 'Série renommée'], [$this->getRecorded($eCultivation), $this->getName($eCultivation)], $period.', le nom change et la récolte reste');

			$this->assertRefused([['Cultivation::harvestWeeksExpected.season', 'harvestWeeksExpected[0]']], $this->update($eCultivation, 'Série refusée', [$this->at(3, 'W23')]), $period.', une récolte changée');

			// La récolte restée en base ne se juge pas à la place de la semaine refusée
			$this->assertRefused([['Cultivation::harvestWeeksExpected.weeks', 'harvestWeeksExpected[0]']], $this->update($eCultivation, 'Série refusée', [$this->at(0, 'W60')]), $period.', une semaine inconnue');

			$this->assertEquals([$recorded, 'Série renommée'], [$this->getRecorded($eCultivation), $this->getName($eCultivation)], $period.', un refus n\'écrit rien');

			$this->assertAccepted($this->update($eCultivation, 'Série vidée', []), $period.', la récolte vidée');
			$this->assertEquals(NULL, $this->getWeeks($eCultivation), $period.', la récolte est vidée');

		}

	}

	/**
	 * La récolte postée avec une nouvelle saison se juge sur elle. Quand cette saison est refusée, l'année de la récolte ne se
	 * juge pas sur l'ancienne : l'écran montre la nouvelle, et ce second refus la contredirait.
	 */
	public function testFormChangesSeasonAndHarvest(): void {

		$season = $this->getSeason() + 1;
		$change = fn(Cultivation $eCultivation, array $weeks, array $productions = []): \Throwable => $this->update($eCultivation, 'Série modifiée', $weeks, $productions, ['season' => (string)$season]);

		foreach([$this->at(0, 'W23'), $this->at(3, 'W23')] as $week) {

			$eCultivation = $this->createRecorded([$week]);

			$this->assertRefused([['Cultivation::harvestWeeksExpected.season', 'harvestWeeksExpected[0]']], $change($eCultivation, [$this->at(-1, 'W23')]), 'une récolte de la seule saison d\'avant');
			$this->assertAccepted($change($eCultivation, [$this->at(2, 'W23')]), 'une récolte de la seule saison d\'après');
			$this->assertEquals([$season, [$this->at(2, 'W23')]], [$this->getRecorded($eCultivation)['season'], $this->getWeeks($eCultivation)], 'les deux sont en base');

		}

		$eCultivation = $this->createRecorded([$this->at(-1, 'W23')]);
		$recorded = $this->getRecorded($eCultivation);

		$production = $this->getProduction($this->createPlant(), [$this->at(2, 'W23')]);

		$this->assertRefused([['Series::season.harvest', 'season']], $change($eCultivation, [$this->at(2, 'W23')], [$production]), 'la saison refusée');
		$this->assertRefused([['Series::season.harvest', 'season'], ['Cultivation::harvestWeeksExpected.span', 'harvestWeeksExpected[0]']], $change($eCultivation, [$this->at(-1, 'W10'), $this->at(1, 'W20')]), 'la saison refusée et plus de deux ans de récolte');

		$this->assertEquals([$recorded, 'Série du décor'], [$this->getRecorded($eCultivation), $this->getName($eCultivation)], 'un refus n\'écrit rien');

	}

	/** Changer d'espèce dans le formulaire n'envoie pas la saison qu'il montre : l'année de la récolte attend l'enregistrement. */
	public function testChangePlantIsNotJudged(): void {

		$eCultivation = $this->createRecorded([$this->at(0, 'W23')]);

		$eSeries = Series::model()->select(Series::getSelection())->whereId($eCultivation['series']['id'])->get();
		$input = $this->getInput('Série du décor', [$this->getProduction($eCultivation['plant'], [$this->at(2, 'W23')], ['seedling' => '', 'actions' => []])]);

		$eCultivationChanged = CultivationLib::getById($eCultivation['id']);
		$fw = new \FailWatch();

		SeriesLib::fillChangePlant($eSeries, $eCultivationChanged, $this->createPlant(), $input, 0, harvestFromForm: TRUE);

		$this->assertEquals([[], [$this->at(2, 'W23')]], [array_column($fw->get(), 1), $eCultivationChanged['harvestWeeksExpected']], 'la récolte saisie reste, sans refus');

	}

	/** La récolte glissée sur sa frise, postée par les secondes de son premier et de son dernier lundi. */
	private function drag(Cultivation $eCultivation, int $firstTs, int $lastTs): \Throwable {
		return $this->post('series/cultivation:doUpdateHarvestPeriod', ['id' => (string)$eCultivation['id'], 'first' => (string)$firstTs, 'last' => (string)$lastTs]);
	}

	private function dragWeeks(Cultivation $eCultivation, string $first, string $last, int $hours = 0): \Throwable {
		return $this->drag($eCultivation, strtotime(week_date_starts($first)) + $hours * 3600, strtotime(week_date_starts($last)) + $hours * 3600);
	}

	public function testDrag(): void {

		$weeks = [$this->at(0, 'W23')];
		$eCultivation = $this->createRecorded($weeks);

		foreach([
			[$this->at(-2, 'W52'), $this->at(-1, 'W02'), 'season'],
			[$this->at(1, 'W51'), $this->at(2, 'W01'), 'season'],
			[$this->at(0, 'W23'), $this->at(3, 'W23'), 'season'],
			[$this->at(-1, 'W10'), $this->at(1, 'W20'), 'check'],
		] as [$first, $last, $step]) {
			$this->assertRefused([['Cultivation::harvestPeriod.'.$step, 'harvestPeriod']], $this->dragWeeks($eCultivation, $first, $last), $first.' à '.$last);
		}

		// Des secondes qu'aucune frise n'envoie, dont une année à cinq chiffres qui commence comme la saison
		$farTs = mktime(0, 0, 0, 6, 1, $this->getSeason() * 10);

		foreach([[0, 0], [$farTs, $farTs], [strtotime(week_date_starts($this->at(0, 'W23'))), PHP_INT_MAX], [PHP_INT_MAX, PHP_INT_MAX], [PHP_INT_MIN, 0]] as [$firstTs, $lastTs]) {
			$this->assertRefused([['Cultivation::harvestPeriod.season', 'harvestPeriod']], $this->drag($eCultivation, $firstTs, $lastTs), $firstTs.' à '.$lastTs);
		}

		$this->assertEquals($weeks, $this->getWeeks($eCultivation), 'un refus n\'écrit rien');

		// Un glissé compté en secondes tombe une heure avant le lundi quand il passe un changement d'heure
		foreach([0, -1, 1] as $hours) {

			$this->assertAccepted($this->dragWeeks($eCultivation, $this->at(-1, 'W01'), $this->at(-1, 'W02'), $hours), 'les premières semaines, à '.$hours.' h');
			$this->assertEquals([$this->at(-1, 'W01'), $this->at(-1, 'W02')], $this->getWeeks($eCultivation), 'les premières semaines, à '.$hours.' h');

			$this->assertAccepted($this->dragWeeks($eCultivation, $this->at(1, 'W51'), $this->at(1, 'W52'), $hours), 'les dernières semaines, à '.$hours.' h');
			$this->assertEquals([$this->at(1, 'W51'), $this->at(1, 'W52')], $this->getWeeks($eCultivation), 'les dernières semaines, à '.$hours.' h');

		}

	}

	/** L'analyse d'un fichier au format de l'export, qui porte une seule série. */
	private function analyze(string $first, string $last, ?int $season = NULL, bool $fromStructure = FALSE): array {

		$line = [
			'season' => (string)($season ?? $this->getSeason()),
			'series_name' => 'Série du fichier',
			'mode' => Series::OPEN_FIELD,
			'use' => Series::BLOCK,
			'species' => $this->getPlant()['name'],
			'planting_type' => Cultivation::SOWING,
			'harvest_unit' => Cultivation::KG,
			'block_area' => '20',
			'first_harvest_date' => $first,
			'last_harvest_date' => $last
		];

		return CsvLib::getCultivationsFromImport($this->eStructure, CsvLib::convertFromOtf([array_keys($line), array_values($line)]), $fromStructure);

	}

	/** Les erreurs que l'écran montre sous la culture, et leur nombre, qui ferme l'import. */
	private function getErrors(array $analysis): array {
		return [array_values(array_filter($analysis['import'][0]['cultivations'][0]['errors'])), $analysis['errorsCount']];
	}

	public function testImport(): void {

		foreach([
			[$this->at(-1, '01-10'), $this->at(-1, '02-10'), NULL],
			[$this->at(1, '11-10'), $this->at(1, '12-20'), NULL],
			[$this->at(-2, '12-10'), $this->at(-1, '02-10'), 'harvestDateSeason'],
			[$this->at(1, '11-10'), $this->at(2, '01-20'), 'harvestDateSeason'],
			[$this->at(0, '06-10'), $this->at(3, '07-10'), 'harvestDateSeason'],
			[$this->at(0, '06-10'), '9999-12-20', 'harvestDateSeason'],
			[$this->at(-1, '01-10'), $this->at(1, '06-10'), 'harvestDateSpan'],
		] as [$first, $last, $error]) {
			$this->assertEquals(($error === NULL) ? [[], 0] : [[$error], 1], $this->getErrors($this->analyze($first, $last)), 'une récolte du '.$first.' au '.$last);
		}

		// L'année est celle de la semaine : le 31 décembre 2029, en semaine 1 de 2030, est refusé dans la saison 2028. Un de ces
		// quatre bords au moins ne suit pas l'année du calendrier, quelle que soit la saison
		foreach([$this->getSeason(), $this->getSeason() + 1] as $season) {

			$first = week_date_starts(($season - 1).'-W01');
			$end = week_date_starts(($season + 2).'-W01');

			$before = toDate($first.' - 1 day');
			$last = toDate($end.' - 1 day');

			foreach([[$before, 'harvestDateSeason'], [$first, NULL], [$last, NULL], [$end, 'harvestDateSeason']] as [$date, $error]) {
				$this->assertEquals(($error === NULL) ? [[], 0] : [[$error], 1], $this->getErrors($this->analyze($date, $date, $season)), 'une récolte du '.$date.', saison '.$season);
			}

		}

		// L'écran lit la phrase d'une erreur dans une liste, où une phrase absente lève un avertissement
		$warnings = \dev\ErrorPhpLib::countErrors();

		new CsvUi()->getImportFile($this->eStructure, $this->analyze($this->at(1, '11-10'), $this->at(2, '01-20')), \work\ActionLib::getByStructure($this->eStructure, fqn: [ACTION_SEMIS_DIRECT, ACTION_SEMIS_PEPINIERE, ACTION_PLANTATION, ACTION_RECOLTE], index: 'fqn'));

		$this->assertEquals(0, \dev\ErrorPhpLib::countErrors() - $warnings, 'l\'écran a la phrase du refus');

	}

	/** La copie d'un plan garde l'écart de ses récoltes à la saison : le juger écarterait ses cultures, sans moyen de les corriger. */
	public function testPlanCopyIsNotJudged(): void {

		$dates = [$this->at(-2, '06-10'), $this->at(-2, '07-10')];

		$this->assertEquals([['harvestDateSeason'], 1], $this->getErrors($this->analyze(...$dates)), 'le même fichier importé');
		$this->assertEquals([[], 0], $this->getErrors($this->analyze(...$dates, fromStructure: TRUE)), 'le même plan copié');

	}

	/** Un panneau change la saison d'une ou de plusieurs séries, le formulaire et l'API celle d'une seule. */
	public function testSeasonChange(): void {

		$season = $this->getSeason();

		$gestures = [
			'panneau' => function(Cultivation $eCultivation, int $season): array {

				$thrown = $this->post('series/series:doUpdateSeasonCollection', ['ids' => [(string)$eCultivation['series']['id']], 'season' => (string)$season]);

				return [($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [], $this->describeThrown($thrown)];

			},
			'formulaire' => function(Cultivation $eCultivation, int $season): array {

				$thrown = $this->update($eCultivation, 'Série du décor', $this->getWeeks($eCultivation), fields: ['season' => (string)$season]);

				return [($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [], $this->describeThrown($thrown)];

			},
			'API' => function(Cultivation $eCultivation, int $season): array {

				$response = $this->callApi('PUT', 'series/{id}', body: ['properties' => ['season'], 'season' => $season], get: ['id' => $eCultivation['series']['id']]);

				return [($response['status'] === 200) ? [] : array_column((array)$response['body'], 'code'), $response['status'].' '.json_encode($response['body'])];

			},
		];

		foreach($gestures as $gesture => $change) {

			foreach([
				// L'année suivante reste à un an de la nouvelle saison, l'année d'avant s'en éloigne de deux
				[$this->at(0, 'W23'), $season + 1, TRUE],
				[$this->at(-1, 'W23'), $season + 1, FALSE],
				[$this->at(1, 'W23'), $season - 1, FALSE],
				// Une récolte déjà hors de la règle ne retient pas la série, qu'elle y rentre, s'en rapproche ou s'en éloigne
				[$this->at(2, 'W23'), $season + 1, TRUE],
				[$this->at(3, 'W23'), $season + 1, TRUE],
				[$this->at(3, 'W23'), $season - 1, TRUE],
				[$this->at(3, 'W23'), $season, TRUE],
			] as [$week, $seasonNew, $accepted]) {

				$eCultivation = $this->createRecorded([$week]);
				$label = $gesture.', récolte en '.$week.', saison '.$seasonNew;

				[$fails, $description] = $change($eCultivation, $seasonNew);

				$this->assertEquals($accepted ? [] : ['Series::season.harvest'], $fails, $label.' : '.$description);

				$seasonExpected = $accepted ? $seasonNew : $season;

				$this->assertEquals($seasonExpected, Series::model()->select('season')->whereId($eCultivation['series']['id'])->get()['season'], $label.', la saison de la série');
				$this->assertEquals([$seasonExpected, [$week]], [$this->getRecorded($eCultivation)['season'], $this->getWeeks($eCultivation)], $label.', la culture et sa récolte');

			}

		}

	}

	/** Une seule culture qui sortirait de la règle retient la série, entre une qui y reste, une sans récolte et une déjà dehors. */
	public function testSeasonChangeReadsEveryCultivation(): void {

		$eSeries = $this->createSeries();

		$this->createRecorded([$this->at(0, 'W23')], eSeries: $eSeries);
		$this->createCultivation($eSeries, $this->createPlant());
		$this->createRecorded([$this->at(3, 'W23')], eSeries: $eSeries);
		$eCultivation = $this->createRecorded([$this->at(-1, 'W23'), $this->at(0, 'W02')], eSeries: $eSeries);

		$input = ['ids' => [(string)$eSeries['id']], 'season' => (string)($this->getSeason() + 1)];

		$this->assertRefused([['Series::season.harvest', 'season']], $this->post('series/series:doUpdateSeasonCollection', $input), 'une récolte à deux ans');

		// La cause retirée, le même envoi passe. Hors build() : le cas veut exactement cette semaine
		Cultivation::model()->update($eCultivation, ['harvestWeeksExpected' => [$this->at(0, 'W02')]]);

		$this->assertAccepted($this->post('series/series:doUpdateSeasonCollection', $input), 'plus aucune récolte n\'en sort');
		$this->assertEquals($this->getSeason() + 1, $this->getRecorded($eCultivation)['season'], 'la culture suit la série');

	}

	/** Le geste ne juge pas l'année : ses interventions, écrites avant la récolte, ne le sont pas non plus. */
	public function testShiftIsNotJudged(): void {

		foreach([[$this->at(1, 'W50'), $this->at(2, 'W02')], [$this->at(3, 'W10'), $this->at(3, 'W14')]] as [$week, $weekShifted]) {

			$eCultivation = $this->createRecorded([$week]);

			$this->assertAccepted($this->post('series/series:doIncrementPlannedCollection', ['ids' => [(string)$eCultivation['series']['id']], 'increment' => '4']), 'quatre semaines après '.$week);
			$this->assertEquals([$weekShifted], $this->getWeeks($eCultivation), 'quatre semaines après '.$week);

		}

	}

	/** « Associer » étend la récolte prévue jusqu'à la semaine récoltée, même quand elle sortait déjà de la règle. */
	public function testAssociateIsNotJudged(): void {

		$week = $this->at(2, 'W01');
		$weekAssociated = toWeek(week_date_starts($week).' - 1 day');

		$eCultivation = $this->createRecorded([$week]);

		$fw = new \FailWatch();

		CultivationLib::addHarvestWeekExpected(CultivationLib::getById($eCultivation['id']), $weekAssociated);

		$this->assertEquals([[], [$weekAssociated, $week]], [array_column($fw->get(), 1), $this->getWeeks($eCultivation)], 'la semaine récoltée entre dans la récolte prévue');

	}

	/** Une série continuée ou dupliquée garde l'écart de sa récolte à la saison, même hors de la règle, sans erreur. */
	public function testContinueAndDuplicateKeepTheGap(): void {

		$season = $this->getSeason();
		$weeks = [$this->at(3, 'W23'), $this->at(3, 'W24')];
		$weeksNext = [$this->at(4, 'W23'), $this->at(4, 'W24')];

		$readCultivation = fn(Series $eSeries): array => $this->getRecorded(Cultivation::model()->select('id')->whereSeries($eSeries)->get());

		$eSeries = $this->createSeriesPerennial();
		$this->createRecorded($weeks, eSeries: $eSeries);

		$this->assertAccepted($this->post('series/series:perennialContinued', ['id' => (string)$eSeries['id']]), 'une pérenne continuée');

		$eSeriesNext = Series::model()
			->select('id')
			->wherePerennialFirst($eSeries)
			->whereSeason($season + 1)
			->get();

		if($this->assertTrue($eSeriesNext->notEmpty(), 'la saison suivante est créée')) {
			$harvest = $readCultivation($eSeriesNext);
			$this->assertEquals([$season + 1, $weeksNext], [$harvest['season'], $harvest['harvestWeeksExpected']], 'la récolte avance d\'un an avec elle');
		}

		$eCultivation = $this->createRecorded($weeks);

		foreach([$season => $weeks, $season + 1 => $weeksNext] as $seasonNew => $weeksNew) {

			$fw = new \FailWatch();

			$cSeriesNew = SeriesLib::duplicateCollection(
				Series::model()->select(Series::getSelection())->whereId($eCultivation['series']['id'])->getCollection(),
				$seasonNew,
				new \Collection(),
				1,
				['name' => [$eCultivation['series']['id'] => ['Copie']], 'taskInterval' => [$eCultivation['series']['id'] => [0]]],
				FALSE
			);

			$this->assertEquals([[], 1], [array_column($fw->get(), 1), $cSeriesNew->count()], 'dupliquée sur '.$seasonNew);

			if($cSeriesNew->notEmpty()) {
				$harvest = $readCultivation($cSeriesNew->first());
				$this->assertEquals([$seasonNew, $weeksNew], [$harvest['season'], $harvest['harvestWeeksExpected']], 'la récolte de la copie sur '.$seasonNew);
			}

		}

	}

}
?>

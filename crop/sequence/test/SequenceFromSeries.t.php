<?php
namespace sequence;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Créer un itinéraire technique depuis une série.
 *
 * Un itinéraire annuel couvre l'année d'avant, la saison et l'année d'après (`yearOnly`,
 * int8(-1, 1)). La création recopie la semaine des interventions de la série sans passer par
 * build(), et une série peut porter une intervention bien plus loin de sa saison : 379 séries
 * annuelles de 56 structures sur la copie de dev du 28/10/2026. L'année hors plage partait en
 * base, et l'écran de l'itinéraire levait « Undefined array key 2 » à chaque affichage
 * (`FlowUi::getTimeline()`, production du 02/11/2026, itinéraire 13466175).
 *
 * Lancement : dev/test package=sequence file=SequenceFromSeries
 */
class SequenceFromSeriesTest extends \series\SeriesFixtureTest {

	use \structure\PageReplayFixture;

	private const SEASON = 2025;

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	private function createFromSeries(\series\Series $eSeries, \Collection $cAction = new \Collection()): array {

		$eSequence = new Sequence(['name' => 'Itinéraire du décor']);

		$fw = new \FailWatch();

		SequenceLib::createFromSeries($eSequence, $eSeries, $cAction);

		return [$eSequence, $fw];

	}

	public function testTaskTooFarIsRefused(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$eCultivation = $this->createCultivation($eSeries);
		$this->createTask($eCultivation, week: (self::SEASON + 2).'-W03');

		[$eSequence, $fw] = $this->createFromSeries($eSeries);

		$this->assertTrue($fw->has('Sequence::seriesYear'), 'une intervention à deux ans de la saison ne tient pas dans un itinéraire');
		$this->assertFalse($eSequence->offsetExists('id'), 'aucun itinéraire ne se crée');
		$this->assertEquals(0, Flow::model()->whereStructure($this->eStructure)->whereYearOnly(2)->count());

		$this->assertTrue(\series\Series::model()->select(['sequence'])->whereId($eSeries['id'])->get()['sequence']->empty(), 'la série reste sans itinéraire');

	}

	public function testTaskTooEarlyIsRefused(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$eCultivation = $this->createCultivation($eSeries);
		$this->createTask($eCultivation, week: (self::SEASON - 2).'-W50');

		[, $fw] = $this->createFromSeries($eSeries);

		$this->assertTrue($fw->has('Sequence::seriesYear'));

	}

	public function testHarvestTooFarIsRefused(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$eCultivation = $this->createCultivation($eSeries);

		// build() ne connait pas cette colonne, calculée d'après les récoltes : le décor pose directement ce que le calcul rendrait.
		\series\Cultivation::model()->update($eCultivation, [
			'harvestWeeks' => [(self::SEASON + 1).'-W30', (self::SEASON + 2).'-W02']
		]);

		[, $fw] = $this->createFromSeries($eSeries);

		$this->assertTrue($fw->has('Sequence::seriesYear'), 'une récolte compte comme une intervention');

	}

	public function testBoundsAreAccepted(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$eCultivation = $this->createCultivation($eSeries);
		$this->createTask($eCultivation, week: (self::SEASON - 1).'-W40');
		$this->createTask($eCultivation, week: (self::SEASON + 1).'-W20');

		[$eSequence, $fw] = $this->createFromSeries($eSeries);

		$this->assertTrue($fw->ok(), 'l\'année d\'avant et l\'année d\'après tiennent dans un itinéraire');

		$years = Flow::model()->select(['yearOnly'])->whereSequence($eSequence)->getCollection()->getColumn('yearOnly');
		sort($years);

		$this->assertEquals([-1, 1], $years);

	}

	/**
	 * 2026 a une semaine 53, et un itinéraire s'arrête à la 52 (Flow::fromSeasonWeek()).
	 */
	public function testWeek53BecomesTheLastWeek(): void {

		$eSeries = $this->createSeries(season: 2026);
		$eCultivation = $this->createCultivation($eSeries);
		$this->createTask($eCultivation, week: '2026-W51');
		$this->createTask($eCultivation, week: '2026-W53');
		\series\Cultivation::model()->update($eCultivation, ['harvestWeeks' => ['2026-W50', '2026-W53', '2027-W02']]);

		$this->assertEquals([
			['weekOnly' => NULL, 'yearOnly' => NULL, 'weekStart' => 50, 'yearStart' => 0, 'weekStop' => 2, 'yearStop' => 1],
			['weekOnly' => 51, 'yearOnly' => 0, 'weekStart' => NULL, 'yearStart' => NULL, 'weekStop' => NULL, 'yearStop' => NULL],
			['weekOnly' => 52, 'yearOnly' => 0, 'weekStart' => NULL, 'yearStart' => NULL, 'weekStop' => NULL, 'yearStop' => NULL],
		], $this->createFlowWeeks($eSeries));

	}

	public function testWeek53OfTheYearBefore(): void {

		$eSeries = $this->createSeries(season: 2027);
		$eCultivation = $this->createCultivation($eSeries);
		$this->createTask($eCultivation, week: '2026-W53');

		$this->assertEquals([
			['weekOnly' => 52, 'yearOnly' => -1, 'weekStart' => NULL, 'yearStart' => NULL, 'weekStop' => NULL, 'yearStop' => NULL],
		], $this->createFlowWeeks($eSeries));

	}

	public function testHarvestUntilWeek53(): void {

		$harvest = function(array $weeks): array {

			$eSeries = $this->createSeries(season: 2026);
			$eCultivation = $this->createCultivation($eSeries);
			\series\Cultivation::model()->update($eCultivation, ['harvestWeeks' => $weeks]);

			return $this->createFlowWeeks($eSeries);

		};

		$only = ['weekOnly' => 52, 'yearOnly' => 0, 'weekStart' => NULL, 'yearStart' => NULL, 'weekStop' => NULL, 'yearStop' => NULL];

		$this->assertEquals([
			['weekOnly' => NULL, 'yearOnly' => NULL, 'weekStart' => 48, 'yearStart' => 0, 'weekStop' => 52, 'yearStop' => 0],
		], $harvest(['2026-W48', '2026-W53']), 'la récolte s\'arrête à la dernière semaine de l\'itinéraire');

		$this->assertEquals([$only], $harvest(['2026-W53']));
		$this->assertEquals([$only], $harvest(['2026-W52', '2026-W53']), 'deux semaines qui n\'en font qu\'une ne sont pas une période');

	}

	private function createFlowWeeks(\series\Series $eSeries): array {

		[$eSequence, $fw] = $this->createFromSeries($eSeries);

		$this->assertTrue($fw->ok(), 'l\'itinéraire se crée');

		$properties = ['weekOnly', 'yearOnly', 'weekStart', 'yearStart', 'weekStop', 'yearStop'];

		return Flow::model()
			->select($properties)
			->whereSequence($eSequence)
			->sort(['weekOnly' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Flow $eFlow) => $eFlow->extracts($properties));

	}

	/**
	 * Chaque espèce a son propre total : trois parts égales font 100 % dans les quatre unités qui se convertissent, et la
	 * variété unique d'une autre espèce reste à 100 %.
	 */
	public function testPartsAddUpInEachSpecies(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$expected = [];

		foreach([
			[\series\Cultivation::TRAY, [7, 7, 7], [34.0, 33.0, 33.0]],
			[\series\Cultivation::PLANT, [70, 70, 70], [34.0, 33.0, 33.0]],
			[\series\Cultivation::LENGTH, [10, 10, 10], [34.0, 33.0, 33.0]],
			[\series\Cultivation::AREA, [50, 50, 50], [34.0, 33.0, 33.0]],
			[\series\Cultivation::TRAY, [4], [100.0]],
		] as [$unit, $values, $percents]) {

			$ePlant = $this->createPlant();
			$this->createParts($eSeries, $ePlant, $unit, $values);

			$expected[$ePlant['id']] = $percents;

		}

		$parts = $this->createSequenceParts($eSeries);
		ksort($parts);

		$this->assertEquals($expected, $parts);

	}

	/** 29 / 100 * 100 vaut 28,999... en machine : une surface de 71 et 29 donnait 72 et 28 %. */
	public function testExactPartsKeepTheirPercent(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$ePlant = $this->createPlant();

		$this->createParts($eSeries, $ePlant, \series\Cultivation::AREA, [71, 29]);

		$this->assertEquals([71.0, 29.0], $this->createSequenceParts($eSeries)[$ePlant['id']]);

	}

	public function testDecimalPercentIsCopied(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$ePlant = $this->createPlant();

		$this->createParts($eSeries, $ePlant, \series\Cultivation::PERCENT, [37.5, 33.5, 29]);

		$this->assertEquals([37.5, 33.5, 29.0], $this->createSequenceParts($eSeries)[$ePlant['id']]);

	}

	/** La saisie d'une série n'oblige pas ses pourcentages à faire 100. */
	public function testPercentIsNotBroughtBackTo100(): void {

		foreach([[60, 50], [40, 30]] as $values) {

			$eSeries = $this->createSeries(season: self::SEASON);
			$ePlant = $this->createPlant();

			$this->createParts($eSeries, $ePlant, \series\Cultivation::PERCENT, $values);

			$this->assertEquals(array_map(floatval(...), $values), $this->createSequenceParts($eSeries)[$ePlant['id']], implode(' et ', $values));

		}

	}

	/**
	 * L'écran n'écrit le rythme d'une récolte étalée que si elle porte sa fréquence.
	 */
	public function testHarvestPeriodIsWeekly(): void {

		foreach([
			'une période' => [['2026-W30', '2026-W34'], Flow::W1],
			'une semaine' => [['2026-W30'], NULL],
			'les semaines 52 et 53' => [['2026-W52', '2026-W53'], NULL],
		] as $label => [$weeks, $frequency]) {

			$eSeries = $this->createSeries(season: 2026);
			$eCultivation = $this->createCultivation($eSeries);
			\series\Cultivation::model()->update($eCultivation, ['harvestWeeks' => $weeks]);

			[$eSequence] = $this->createFromSeries($eSeries);

			$this->assertEquals([['frequency' => $frequency]], Flow::model()
				->select('frequency')
				->whereSequence($eSequence)
				->getCollection()
				->makeArray(fn(Flow $eFlow) => $eFlow->extracts(['frequency'])), $label);

		}

	}

	/**
	 * L'itinéraire que le formulaire de la série enregistre se relit par l'API avec les parts et la récolte de la série.
	 */
	public function testTheFormGivesWhatTheApiReads(): void {

		$eSeries = $this->createSeries(season: 2026);
		$ePlantFirst = $this->createPlant();
		$ePlantSecond = $this->createPlant();

		$eCultivation = $this->createParts($eSeries, $ePlantFirst, \series\Cultivation::TRAY, [7, 7, 7]);
		$this->createParts($eSeries, $ePlantSecond, \series\Cultivation::PERCENT, [60, 50]);
		\series\Cultivation::model()->update($eCultivation, ['harvestWeeks' => ['2026-W30', '2026-W34']]);

		$thrown = $this->replayPage('series/series', 'doCreateSequence', 'POST', $this->getMember(), [
			'structure' => $this->eStructure['id'],
			'id' => $eSeries['id'],
			'name' => 'Itinéraire du formulaire'
		]);

		$this->assertTrue($thrown instanceof \RedirectAction, 'le formulaire s\'enregistre : '.get_class($thrown).' '.$thrown->getMessage());

		$eSequence = \series\Series::model()->select(['sequence'])->whereId($eSeries['id'])->get()['sequence'];

		$crops = $this->callApi('GET', 'sequence/{id}/cropsList', get: ['id' => $eSequence['id']])['body']['list'];

		// L'API range les variétés à sa façon : les parts se comparent dans l'ordre où la série les a reçues
		$parts = array_map(function(array $varieties): array {

			$percents = array_column($varieties, 'partPercent', 'variety');
			ksort($percents);

			return array_values($percents);

		}, array_column($crops, 'varieties', 'plant'));

		$this->assertEquals([34.0, 33.0, 33.0], $parts[$ePlantFirst['id']]);
		$this->assertEquals([60.0, 50.0], $parts[$ePlantSecond['id']]);

		$flows = $this->callApi('GET', 'sequence/{id}/flowsList', get: ['id' => $eSequence['id']])['body']['list'];

		$this->assertEquals([[30, 34, Flow::W1]], array_map(fn(array $flow) => [$flow['weekStart'], $flow['weekStop'], $flow['frequency']], $flows));

	}

	/** Une production de la série, une variété par valeur, dans l'unité donnée. */
	private function createParts(\series\Series $eSeries, \plant\Plant $ePlant, string $unit, array $values): \series\Cultivation {

		$eCultivation = $this->createCultivation($eSeries, $ePlant);

		\series\Cultivation::model()->update($eCultivation, ['varietiesUnit' => $unit]);

		foreach($values as $value) {

			\series\SliceLib::create(new \series\Slice([
				'cultivation' => $eCultivation,
				'variety' => $this->createVariety($ePlant),
				'part'.ucfirst($unit) => $value,
			]));

		}

		return $eCultivation;

	}

	/** Les pourcentages de l'itinéraire créé depuis la série, par espèce, dans l'ordre de ses variétés. */
	private function createSequenceParts(\series\Series $eSeries): array {

		[$eSequence, $fw] = $this->createFromSeries($eSeries);

		$this->assertTrue($fw->ok(), 'l\'itinéraire se crée');

		$parts = [];

		$cSlice = Slice::model()
			->select('plant', 'partPercent')
			->whereSequence($eSequence)
			->sort(['variety' => SORT_ASC])
			->getCollection();

		foreach($cSlice as $eSlice) {
			$parts[$eSlice['plant']['id']][] = $eSlice['partPercent'];
		}

		return $parts;

	}

	/**
	 * Le formulaire ne propose que certaines interventions à recopier : celle qu'on laisse de côté
	 * n'a pas à empêcher la création.
	 */
	public function testUnselectedTaskDoesNotCount(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$eCultivation = $this->createCultivation($eSeries);

		$eTask = $this->createTask($eCultivation, week: (self::SEASON + 2).'-W03');

		\series\Task::model()->update($eTask, [
			'action' => \work\Action::model()
				->select(['id'])
				->whereStructure($this->eStructure)
				->whereFqn(NULL)
				->get()
		]);

		[$eSequence, $fw] = $this->createFromSeries($eSeries);

		$this->assertTrue($fw->ok());
		$this->assertEquals(0, Flow::model()->whereSequence($eSequence)->count());

	}

	/**
	 * 2026 a 53 semaines. La marge de la frise pour glisser une intervention rangeait l'indice 105,
	 * c'est-à-dire la semaine 53 de l'année d'après, en semaine 1 d'une année 2 que l'itinéraire n'a pas.
	 */
	public function testWeek53OfTheNextYearRenders(): void {

		$eSeries = $this->createSeries(season: self::SEASON);
		$eCultivation = $this->createCultivation($eSeries);
		$this->createTask($eCultivation, week: '2026-W53');

		[$eSequence, $fw] = $this->createFromSeries($eSeries);

		$this->assertTrue($fw->ok());

		$eSequence = Sequence::model()
			->select(Sequence::getSelection())
			->whereId($eSequence['id'])
			->get();
		$eSequence['cCrop'] = Crop::model()
			->select(Crop::getSelection())
			->whereSequence($eSequence)
			->getCollection(NULL, NULL, 'id');

		$events = FlowLib::reorder($eSequence, FlowLib::getBySequence($eSequence));

		$warnings = [];

		set_error_handler(function(int $code, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			new FlowUi()->getTimeline($eSequence, $events, TRUE);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings);

	}

}
?>

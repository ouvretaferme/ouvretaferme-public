<?php
namespace sequence;

/**
 * Deux enregistrements simultanés de Modifier l'itinéraire (SequenceLib::updateWithCrops()) : l'intervention que la
 * frise ajoute ne se crée qu'une fois.
 *
 * Lancement : dev/test package=sequence file=SequenceUpdateTwice
 */
class SequenceUpdateTwiceTest extends \series\SeriesFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	private function createItinerary(): Sequence {

		$eSequence = new Sequence([
			'structure' => $this->eStructure,
			'name' => 'Itinéraire du décor',
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'mode' => Sequence::OPEN_FIELD,
			'use' => Sequence::BED,
			'bedWidth' => 70,
			'alleyWidth' => 50,
			'cPlant' => new \Collection([$this->createPlant()]),
		]);

		SequenceLib::create($eSequence);

		return $this->read($eSequence);

	}

	private function read(Sequence $eSequence): Sequence {

		$eSequence = SequenceLib::getById($eSequence['id']);
		$eSequence['structure'] = $this->eStructure;

		return $eSequence;

	}

	/**
	 * Le formulaire de la seule production de l'itinéraire, avec un semis direct posé sur la frise en semaine 20, ou les
	 * étapes de `$weeks` pour un plant autoproduit, NULL pour une étape vidée. `$harvest` porte ses semaines de récolte.
	 */
	private function prepare(Sequence $eSequence, ?array $weeks = NULL, array $harvest = []): array {

		$eCrop = $eSequence['cCrop']->first();
		$season = Flow::getReferenceSeason();

		$fw = new \FailWatch();

		$prepare = SequenceLib::prepareUpdate($eSequence, [
			'name' => $eSequence['name'],
			'description' => '',
			'use' => $eSequence['use'],
			'bedWidth' => (string)$eSequence['bedWidth'],
			'alleyWidth' => (string)$eSequence['alleyWidth'],
			'perennialLifetime' => '',
			'mode' => $eSequence['mode'],
			'season' => (string)$season,
			'plant' => [(string)$eCrop['plant']['id']],
			'crop' => [(string)$eCrop['id']],
			'varieties' => [['variety' => [''], 'varietyCreate' => [''], 'varietyPartPercent' => ['100']]],
			'seedling' => [($weeks === NULL) ? Crop::SOWING : Crop::YOUNG_PLANT],
			'seedlingSeeds' => ['1'],
			'distance' => [Crop::SPACING],
			'density' => [''],
			'rows' => ['2'],
			'plantSpacing' => ['50'],
			'rowSpacing' => [''],
			'mainUnit' => [$eCrop['mainUnit']],
			'yieldExpected' => [''],
			'actions' => [array_map(fn(?int $week): string => ($week === NULL) ? '' : Flow::toSeasonWeek($season, $week, 0), $weeks ?? [ACTION_SEMIS_DIRECT => 20])],
			'harvestWeeksExpected' => [array_map(fn(int $week): string => Flow::toSeasonWeek($season, $week, 0), $harvest)],
		]);

		$this->assertTrue($fw->ok(), 'le formulaire de l\'itinéraire passe');

		return $prepare;

	}

	// Une intervention sans semaine compte aussi : getColumn() l'écarterait
	private function getWeeks(Sequence $eSequence): array {

		return Flow::model()
			->select('weekOnly')
			->whereSequence($eSequence)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Flow $eFlow) => $eFlow['weekOnly']);

	}

	/**
	 * Le second enregistrement attend le verrou du premier, puis lit l'intervention que celui-ci vient de créer.
	 */
	public function testFlowsAreReadUnderLock(): void {

		$eSequence = $this->createItinerary();
		$prepare = $this->prepare($eSequence);

		$queries = \Database::capture(fn() => SequenceLib::updateWithCrops($eSequence, ...$prepare));

		$lock = $this->findLock($queries, $eSequence);
		$read = $this->findQuery($queries, fn(string $query) => str_starts_with($query, 'SELECT') and str_contains($query, '`sequenceFlow`'));

		$this->assertTrue($read !== NULL, 'témoin : les interventions de l\'itinéraire se lisent');
		$this->assertTrue($lock !== NULL and $lock < $read, 'l\'itinéraire se verrouille avant la lecture de ses interventions');

	}

	/**
	 * Deux enregistrements lus avant toute écriture, joués l'un après l'autre.
	 */
	public function testSameFormTwiceCreatesOneFlow(): void {

		$eSequence = $this->createItinerary();
		$eSequenceTwice = $this->read($eSequence);

		$prepare = $this->prepare($eSequence);
		$prepareTwice = $this->prepare($eSequenceTwice);

		$this->assertEquals([], $this->getWeeks($eSequence), 'témoin : l\'itinéraire n\'a aucune intervention');

		SequenceLib::updateWithCrops($eSequence, ...$prepare);
		$this->assertEquals([20], $this->getWeeks($eSequence), 'le semis posé sur la frise se crée');

		SequenceLib::updateWithCrops($eSequenceTwice, ...$prepareTwice);
		$this->assertEquals([20], $this->getWeeks($eSequence), 'le même formulaire envoyé deux fois ne le crée pas deux fois');

	}

	/**
	 * La frise déplace la plantation, et la fertilisation la suit sans la pépinière. Une pépinière vidée perd son
	 * intervention, les autres restent. L'API écrit ses étapes par le même code (CropLib::writeActions()).
	 */
	public function testFormMovesThenErasesAStep(): void {

		$eSequence = $this->createItinerary();
		$this->createFlow($eSequence, $eSequence['cCrop']->first(), ACTION_FERTILISATION, 18);

		foreach([
			'la frise pose la pépinière et la plantation' => [[ACTION_SEMIS_PEPINIERE => 14, ACTION_PLANTATION => 20], [18, 14, 20]],
			'la plantation deux semaines plus tard' => [[ACTION_SEMIS_PEPINIERE => 14, ACTION_PLANTATION => 22], [20, 14, 22]],
			'la pépinière vidée' => [[ACTION_SEMIS_PEPINIERE => NULL, ACTION_PLANTATION => 22], [20, 22]],
		] as $label => [$weeks, $expected]) {

			$eSequenceRead = $this->read($eSequence);
			SequenceLib::updateWithCrops($eSequenceRead, ...$this->prepare($eSequenceRead, $weeks));

			$this->assertEquals($expected, $this->getWeeks($eSequence), $label);

		}

	}

	/**
	 * Une récolte posée sur une période se répète chaque semaine, et la perd quand la frise la ramène à une semaine.
	 */
	public function testHarvestPeriodHasAFrequency(): void {

		$eSequence = $this->createItinerary();

		foreach([
			'une période neuve' => [[30, 34], [NULL, 30, 34, Flow::W1]],
			'une seule semaine' => [[31], [31, NULL, NULL, NULL]],
			'de nouveau une période' => [[31, 33], [NULL, 31, 33, Flow::W1]],
		] as $label => [$harvest, $expected]) {

			$eSequenceRead = $this->read($eSequence);
			SequenceLib::updateWithCrops($eSequenceRead, ...$this->prepare($eSequenceRead, harvest: $harvest));

			$cFlow = Flow::model()
				->select('weekOnly', 'weekStart', 'weekStop', 'frequency')
				->whereSequence($eSequence)
				->whereAction($this->getAction(ACTION_RECOLTE))
				->getCollection();

			$this->assertEquals([$expected], $cFlow->makeArray(fn(Flow $eFlow) => array_values($eFlow->extracts(['weekOnly', 'weekStart', 'weekStop', 'frequency']))), $label);

		}

	}

	/**
	 * L'itinéraire supprimé entre l'affichage du formulaire et son envoi : rien ne s'écrit pour lui.
	 */
	public function testDeletedSequenceWritesNothing(): void {

		$eSequence = $this->createItinerary();
		$prepare = $this->prepare($eSequence);

		SequenceLib::delete($this->read($eSequence));

		$this->assertFalse(Sequence::model()->whereId($eSequence)->exists(), 'témoin : l\'itinéraire est supprimé');

		SequenceLib::updateWithCrops($eSequence, ...$prepare);

		$this->assertEquals([], $this->getWeeks($eSequence), 'aucune intervention ne naît sur un itinéraire supprimé');

	}

}

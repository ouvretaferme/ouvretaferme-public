<?php
namespace series;

/**
 * La récolte prévue d'une pérenne continuée à la saison suivante (`SeriesLib::updatePerennialContinued()`).
 *
 * Sans itinéraire, elle avance d'une saison avec la culture, par la même règle que Dupliquer : une récolte prévue en mai
 * 2027 l'est en mai 2028 dans la saison suivante. Elle gardait sinon l'année d'avant, et la culture manquait aux
 * récoltes à faire. Avec un itinéraire, elle vient des récoltes de l'itinéraire, et reste vide quand il n'en a pas.
 *
 * Lancement : dev/test package=series file=PerennialContinuedHarvest
 */
class PerennialContinuedHarvestTest extends \planning\HarvestFixtureTest {

	// Une saison fixe : les semaines attendues s'écrivent à la main, sans refaire le calcul du produit
	protected function getSeason(): int {
		return 2027;
	}

	private function createCultivationWithHarvest(string $period, ?array $months, ?array $weeks): Cultivation {

		$eCultivation = $this->createCultivation($this->createSeriesPerennial(), $this->createPlant());

		$eCultivation['harvestPeriodExpected'] = $period;
		$eCultivation['harvestMonthsExpected'] = $months;
		$eCultivation['harvestWeeksExpected'] = $weeks;

		// Sans build() : il déduirait les mois des semaines, que le cas pose lui-même
		CultivationLib::update($eCultivation, ['harvestPeriodExpected', 'harvestMonthsExpected', 'harvestWeeksExpected']);

		return $eCultivation;

	}

	private function continueSeries(Series $eSeries): Series {
		return SeriesLib::updatePerennialContinued(SeriesLib::getById($eSeries['id']));
	}

	private function readHarvest(Series $eSeries): array {

		$cCultivation = Cultivation::model()
			->select(['season', 'harvestPeriodExpected', 'harvestMonthsExpected', 'harvestWeeksExpected'])
			->whereSeries($eSeries)
			->getCollection();

		$this->assertEquals(1, $cCultivation->count(), 'la série a une culture');

		return $cCultivation->first()->extracts(['season', 'harvestPeriodExpected', 'harvestMonthsExpected', 'harvestWeeksExpected']);

	}

	public function testWeeksMoveToTheNextSeason(): void {

		$eCultivation = $this->createCultivationWithHarvest(Cultivation::WEEK, ['2027-05'], ['2027-W20', '2027-W21']);

		$eSeriesSecond = $this->continueSeries($eCultivation['series']);

		$this->assertEquals([
			'season' => 2028,
			'harvestPeriodExpected' => Cultivation::WEEK,
			'harvestMonthsExpected' => ['2028-05'],
			'harvestWeeksExpected' => ['2028-W20', '2028-W21'],
		], $this->readHarvest($eSeriesSecond), 'la deuxième année se récolte en mai 2028');

		$eSeriesThird = $this->continueSeries($eSeriesSecond);

		$this->assertEquals(['2029-W20', '2029-W21'], $this->readHarvest($eSeriesThird)['harvestWeeksExpected'], 'la troisième année se récolte en mai 2029');

		$this->assertEquals([
			'season' => 2027,
			'harvestPeriodExpected' => Cultivation::WEEK,
			'harvestMonthsExpected' => ['2027-05'],
			'harvestWeeksExpected' => ['2027-W20', '2027-W21'],
		], $this->readHarvest($eCultivation['series']), 'la première année garde sa récolte');

	}

	public function testWinterHarvestKeepsItsTwoYears(): void {

		$eCultivation = $this->createCultivationWithHarvest(Cultivation::WEEK, ['2027-12', '2028-01'], ['2027-W50', '2028-W03']);

		$this->assertEquals([
			'season' => 2028,
			'harvestPeriodExpected' => Cultivation::WEEK,
			'harvestMonthsExpected' => ['2028-12', '2029-01'],
			'harvestWeeksExpected' => ['2028-W50', '2029-W03'],
		], $this->readHarvest($this->continueSeries($eCultivation['series'])), 'une récolte de décembre à janvier passe aussi l\'hiver suivant');

	}

	public function testMonthsMoveToTheNextSeason(): void {

		$eCultivation = $this->createCultivationWithHarvest(Cultivation::MONTH, ['2027-06'], \util\DateLib::convertMonthsToWeeks(['2027-06']));

		$harvest = $this->readHarvest($this->continueSeries($eCultivation['series']));

		$this->assertEquals([Cultivation::MONTH, ['2028-06']], [$harvest['harvestPeriodExpected'], $harvest['harvestMonthsExpected']], 'une récolte saisie au mois reste au mois, un an plus tard');
		$this->assertTrue(in_array('2028-W24', $harvest['harvestWeeksExpected']), 'la mi-juin 2028 est dans ses semaines');
		$this->assertEquals([], array_filter($harvest['harvestWeeksExpected'], fn(string $week) => str_starts_with($week, '2028-') === FALSE), 'aucune semaine ne reste en 2027');

	}

	public function testNoHarvestStaysEmpty(): void {

		$eCultivation = $this->createCultivationWithHarvest(Cultivation::MONTH, NULL, NULL);

		$this->assertEquals([
			'season' => 2028,
			'harvestPeriodExpected' => Cultivation::MONTH,
			'harvestMonthsExpected' => NULL,
			'harvestWeeksExpected' => NULL,
		], $this->readHarvest($this->continueSeries($eCultivation['series'])), 'une culture sans récolte prévue n\'en reçoit pas');

	}

	public function testSequenceWithoutHarvestLeavesNone(): void {

		if($this->assertDecorPresent($this->requireAction(ACTION_PLANTATION), 'l\'action plantation de la structure du décor') === FALSE) {
			return;
		}

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();
		$this->createFlow($eSequence, $eCrop, ACTION_PLANTATION, 12);

		$eCultivation = $this->createCultivationWithHarvest(Cultivation::WEEK, ['2027-05'], ['2027-W20']);

		// Sans build() : le décor rattache la série et sa culture à l'itinéraire comme la création depuis un itinéraire
		Series::model()->update($eCultivation['series'], ['sequence' => $eSequence]);
		Cultivation::model()->update($eCultivation, ['sequence' => $eSequence, 'crop' => $eCrop]);

		$harvest = $this->readHarvest($this->continueSeries($eCultivation['series']));

		$this->assertEquals([NULL, NULL], [$harvest['harvestMonthsExpected'], $harvest['harvestWeeksExpected']], 'l\'itinéraire décide de la récolte, et il n\'en a pas');

	}

}

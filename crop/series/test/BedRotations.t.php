<?php
namespace series;

/**
 * Les familles déjà passées sur une planche, que montre son panneau dans l'assolement
 * (`PlaceLib::getRotationsByBed()`) : elles se comptent comme dans l'onglet Rotations, par année d'implantation et sans
 * les espèces exclues du suivi.
 *
 * Lancement : dev/test package=series file=BedRotations
 */
class BedRotationsTest extends SeriesFixtureTest {

	private \map\Bed $eBed;
	private \plant\Plant $ePlant;

	public function setUp(): void {

		parent::setUp();

		$this->eBed = $this->createBed($this->createPlot($this->createZone()), 10, 80);
		$this->eBed['structure'] = $this->eStructure;

		$this->ePlant = new \plant\Plant([
			'name' => 'Espèce de famille du décor '.uniqid(),
			'structure' => $this->eStructure,
			'cycle' => \plant\Plant::ANNUAL,
			'family' => \reference\PlantFamily::model()->select('id', 'name')->get(),
		]);

		\plant\PlantLib::create($this->ePlant);

	}

	/** Une série d'une seule espèce posée sur la planche, implantée en `$startWeek` (semaine + (année - saison) * 100). */
	private function placeSeries(int $season, ?int $startWeek, string $cycle = Series::ANNUAL): void {

		$eSeries = $this->createSeries();
		$this->createCultivation($eSeries, $this->ePlant);
		$this->createPlace($eSeries, $this->eBed, 10);

		Series::model()->update($eSeries, ['season' => $season, 'cycle' => $cycle]);
		Place::model()->whereSeries($eSeries)->update(['season' => $season]);
		Cultivation::model()->whereSeries($eSeries)->update(['season' => $season, 'startWeek' => $startWeek]);

	}

	private function getYears(): array {

		$season = $this->getSeason();
		$years = [];

		foreach(PlaceLib::getRotationsByBed($this->eBed, $season) as $year => $families) {
			if(array_key_exists($this->ePlant['family']['id'], $families)) {
				$years[] = $year - $season;
			}
		}

		return $years;

	}

	public function testSpringCultureCountsInItsSeason(): void {

		$this->placeSeries($this->getSeason() - 1, 12);

		$this->assertEquals([-1], $this->getYears());

	}

	public function testAutumnCultureCountsInTheYearItWasPlanted(): void {

		$this->placeSeries($this->getSeason() - 1, -60);

		$this->assertEquals([-2], $this->getYears(), 'plantée à l\'automne, elle compte l\'année de sa plantation');

	}

	public function testCultureOfTheSeasonPlantedLastAutumnIsAlreadyThere(): void {

		$this->placeSeries($this->getSeason(), -60);

		$this->assertEquals([-1], $this->getYears(), 'une culture de la saison plantée l\'automne d\'avant est passée l\'an dernier');

	}

	public function testCultureOfTheSeasonIsNotPast(): void {

		$this->placeSeries($this->getSeason() - 1, 12);
		$this->placeSeries($this->getSeason(), 12);

		$this->assertEquals([-1], $this->getYears(), 'seule celle de l\'an dernier est passée');

	}

	public function testPerennialStaysInItsSeason(): void {

		$this->placeSeries($this->getSeason() - 1, -60, Series::PERENNIAL);

		$this->assertEquals([-1], $this->getYears());

	}

	public function testExcludedPlantIsNotListed(): void {

		$this->placeSeries($this->getSeason() - 1, 12);

		$eConfiguration = $this->eStructure->conf(\map\Configuration::class);
		$saved = $eConfiguration['rotationExclude'];

		try {

			$this->assertEquals([-1], $this->getYears(), 'témoin : suivie, elle est listée');

			$eConfiguration['rotationExclude'] = [$this->ePlant['id']];

			$this->assertEquals([], $this->getYears(), 'exclue du suivi, elle ne l\'est plus');

		} finally {
			$eConfiguration['rotationExclude'] = $saved;
		}

	}

}
?>

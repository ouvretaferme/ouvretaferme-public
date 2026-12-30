<?php
namespace work;

/**
 * Ce qu'une intervention avance en une heure (`Action::getPaces()`), que lisent la fiche d'une série et les deux affichages
 * de la productivité : des m², des plants, ou une valeur par unité récoltée sur le temps saisi pour elle.
 *
 * Rien n'est lu ni écrit en base.
 *
 * Lancement : dev/test package=work file=ActionPaces
 */
class ActionPacesTest extends \Test {

	private function getPaces(string $pace, ?int $area = 480, ?float $plants = 900.0, float $time = 6.0, array $harvested = []): array {

		$cTaskHarvested = new \Collection();

		foreach($harvested as $unit => [$totalHarvested, $totalTime]) {
			$cTaskHarvested[$unit] = new \series\Task(['harvestUnit' => $unit, 'totalHarvested' => $totalHarvested, 'totalTime' => $totalTime]);
		}

		return new Action(['pace' => $pace])->getPaces($area, $plants, $time, $cTaskHarvested);

	}

	public function testAreaAndPlants(): void {

		$this->assertEquals(['' => 80.0], $this->getPaces(Action::BY_AREA), '480 m² en 6 h');
		$this->assertEquals(['' => 150.0], $this->getPaces(Action::BY_PLANT), '900 plants en 6 h');

	}

	/** Deux unités récoltées ont chacune leur temps : ni le temps de l'intervention, ni celui de l'autre unité. */
	public function testEachHarvestedUnitHasItsOwnPace(): void {

		$this->assertEquals(
			['kg' => 20.0, 'unit' => 9.5],
			$this->getPaces(Action::BY_HARVEST, harvested: ['kg' => [100.0, 5.0], 'unit' => [38.0, 4.0]]),
			'100 kg en 5 h et 38 pièces en 4 h'
		);

	}

	public function testAUnitWithoutTimeOrHarvestHasNone(): void {

		$this->assertEquals(
			['kg' => 20.0],
			$this->getPaces(Action::BY_HARVEST, harvested: ['kg' => [100.0, 5.0], 'unit' => [38.0, 0.0], 'bunch' => [0.0, 2.0]]),
			'une récolte sans temps et un temps sans récolte ne rendent rien'
		);

	}

	public function testASeriesWithoutAreaHasNone(): void {

		foreach([Action::BY_AREA, Action::BY_PLANT, Action::BY_HARVEST] as $pace) {
			$this->assertEquals([], $this->getPaces($pace, area: NULL, harvested: ['kg' => [100.0, 5.0]]), $pace);
		}

	}

}
?>

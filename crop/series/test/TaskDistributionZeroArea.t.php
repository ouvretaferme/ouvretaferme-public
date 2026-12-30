<?php
namespace series;

/**
 * Une répartition à la surface ou aux plants entre des interventions qui n'ont aucune surface se refuse par un message,
 * et une répartition aux plants entre des cultures dont la densité est à zéro aussi.
 *
 * La surface d'une intervention vaut zéro quand sa variété a quitté la série, ou que sa part y est à zéro
 * (`TaskLib::fillDistribution()`). Répartir un temps ou une récolte entre plusieurs telles interventions divisait par
 * leur somme et levait `DivisionByZeroError`, sur l'écran comme par l'API. La saisie refuse une densité sous 0,01, mais
 * d'anciennes cultures la portent à zéro : la répartition aux plants divisait alors par un total nul.
 *
 * Les interventions sont posées en mémoire, telles que `fillDistribution()` les laisse : rien n'est écrit.
 *
 * Lancement : dev/test package=series file=TaskDistributionZeroArea
 */
class TaskDistributionZeroAreaTest extends \Test {

	public function testZeroAreaIsRefused(): void {

		foreach(['area', 'plant'] as $distribution) {

			$cTask = $this->getTasks(0.0, 0.0);

			$fw = new \FailWatch();

			$checked = TaskLib::checkDistribution($cTask, $distribution);

			$this->assertFalse($checked, $distribution.' : la répartition se refuse');
			$this->assertTrue($fw->has('Task::distribution.areaZero'), $distribution.' : le refus dit pourquoi');

		}

	}

	public function testZeroDensityIsRefusedForPlants(): void {

		$cTask = $this->getTasks(30.0, 20.0, density: 0.0);

		$fw = new \FailWatch();

		$this->assertFalse(TaskLib::checkDistribution($cTask, 'plant'), 'la répartition aux plants se refuse');
		$this->assertTrue($fw->has('Task::distribution.plantZero'), 'le refus dit pourquoi');

		$fw = new \FailWatch();

		$this->assertTrue(TaskLib::checkDistribution($cTask, 'area'), 'la répartition à la surface reste ouverte');
		$this->assertTrue($fw->ok(), 'sans refus');

	}

	public function testPlantsAreDistributed(): void {

		$cTask = $this->getTasks(30.0, 10.0);

		$fw = new \FailWatch();

		$this->assertTrue(TaskLib::checkDistribution($cTask, 'plant'), 'des cultures qui ont une densité portent la répartition');

		$distributed = [];

		TaskLib::distribute($cTask, 'plant', 4.0, 2, function(Task $eTask) use (&$distributed) {
			$distributed[] = $eTask['distributed'];
		});

		$this->assertEquals([3.0, 1.0], $distributed, 'les plants se répartissent au prorata de la surface');

	}

	public function testSurfaceIsDistributed(): void {

		$cTask = $this->getTasks(0.0, 30.0);

		$fw = new \FailWatch();

		$this->assertTrue(TaskLib::checkDistribution($cTask, 'area'), 'une intervention qui a une surface porte la répartition');

		$distributed = [];

		TaskLib::distribute($cTask, 'area', 2.0, 2, function(Task $eTask) use (&$distributed) {
			$distributed[] = $eTask['distributed'];
		});

		$this->assertEquals([0.0, 2.0], $distributed, 'tout va à l\'intervention qui a une surface');

	}

	private function getTasks(float $area1, float $area2, float $density = 10.0): \Collection {

		$cTask = new \Collection();

		foreach([$area1, $area2] as $key => $area) {

			$cTask[$key + 1] = new Task([
				'id' => $key + 1,
				'series' => new Series(['id' => 1, 'area' => 100]),
				'cultivation' => new Cultivation(['id' => 1, 'density' => $density]),
				'distributionArea' => $area,
			]);

		}

		return $cTask;

	}

}
?>

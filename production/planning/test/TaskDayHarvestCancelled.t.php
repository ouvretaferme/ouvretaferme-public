<?php
namespace planning;

/**
 * Une récolte saisie puis retirée dans la journée : 2,3 kg, 2,4 kg, puis -4,7 kg. La quantité est un float32, et la
 * somme de MySQL laisse un reste de l'ordre de 1e-7. La semaine ne date plus cette récolte
 * (`TaskLib::fillHarvestDates()`, au centième) ; le Jour la datait encore, et posait une carte à « 0 ».
 *
 * Décor : `HarvestFixtureTest`, dans la transaction de la méthode.
 *
 * Lancement : dev/test package=planning file=TaskDayHarvestCancelled
 */
class TaskDayHarvestCancelledTest extends HarvestFixtureTest {

	public function testCancelledHarvestHasNoDay(): void {

		$week = \Clock::week();
		$tuesday = week_date_day($week, 2);

		$eTask = $this->createTask($this->getCultivation(), ACTION_RECOLTE, \series\Task::TODO, $week);

		foreach([2.3, 2.4, -4.7] as $quantity) {

			$eHarvest = new \series\Harvest([
				'structure' => $this->eStructure,
				'series' => $eTask['series'],
				'cultivation' => $eTask['cultivation'],
				'task' => $eTask,
				'quantity' => $quantity,
				'unit' => \series\Task::KG,
				'date' => $tuesday,
				'week' => $week,
				'createdBy' => $this->getMember(),
			]);

			// Sans `build()` : le reste du float32 est ce que le test éprouve, et le geste de saisie ne pose pas de ligne négative seule
			\series\Harvest::model()->insert($eHarvest);

		}

		$dates = TaskDayLib::getDates($this->eStructure, $week);

		$this->assertFalse(isset($dates['harvests'][$eTask['id']][$tuesday]), 'la récolte annulée n\'est plus datée au Jour');
		$this->assertEquals([TaskDayLib::NONE], TaskDayLib::getKeysForTask($this->eStructure, $week, \series\TaskLib::getById($eTask['id'])), 'l\'intervention reste dans « Sans jour »');

	}

}
?>

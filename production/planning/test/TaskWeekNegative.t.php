<?php
namespace planning;

/**
 * Le refus de la bulle quand une baisse rendrait le jour négatif (écart g de L5a,
 * tranché). Il ne se produit qu'avec deux lignes le même jour, que laissent deux premiers envois
 * simultanés ou une ligne créée par l'API (`series/api/Timesheet_0_1beta.a.php`), l'index
 * `(user, date, task)` n'étant pas unique : `writeByTasks()` retire l'écart d'une seule, qui passerait
 * sous zéro.
 *
 * Le cas vérifie le code du refus, que plus aucune transaction n'est ouverte, ce qui n'arrive que par le
 * `rollBack()` de `TimesheetLib::writeByTasks()`, et que les deux lignes gardent leur temps : le refus tombe avant d'y
 * écrire, et elles survivent à ce `rollBack()` (`openTestTransaction()`, `framework/core/Module.php`).
 *
 * Lancement : dev/test package=planning file=TaskWeekNegative
 */
class TaskWeekNegativeTest extends HarvestFixtureTest {

	public function testTimeNegativeRefused(): void {

		if($this->assertTrue($this->eStructure->hasTime(), 'la structure '.static::STRUCTURE.' suit le temps de travail, pour la bulle') === FALSE) {
			return;
		}

		$eTask = $this->createTask($this->getCultivation(), ACTION_PLANTATION, \series\Task::TODO, \Clock::week());

		$this->callTask('doDone', $eTask);

		$this->createTimesheet($eTask, 1.0, \Clock::date());
		$this->createTimesheet($eTask, 1.0, \Clock::date());

		$readTimes = fn() => \series\Timesheet::model()
			->whereTask($eTask)
			->sort(['id' => SORT_ASC])
			->getColumn('time');

		$before = $readTimes();

		[, , $action] = $this->callTask('doTime', $eTask, ['time' => $this->getTimeInput('0.25')]);

		$this->assertTrue(in_array('Timesheet::time.negative', $this->getFails($action), TRUE), 'la baisse qui rend une ligne négative n\'est pas refusée par son code : '.implode(', ', $this->getFails($action)));
		$this->assertFalse(\series\Timesheet::model()->inTransaction(), 'le refus n\'a pas annulé sa transaction');
		$this->assertEquals([2, $before], [count($before), $readTimes()], 'les deux lignes ne gardent pas leur temps');

	}

}
?>

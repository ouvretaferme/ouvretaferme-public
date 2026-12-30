<?php
namespace planning;

/**
 * Un temps refusé parce qu'il passerait une ligne sous zéro lève, au lieu de rendre la main : le `rollBack()` du
 * refus vide toute la pile de transactions (`framework/core/Module.php`), et la saisie des Récoltes, qui
 * poursuivait après lui, passait l'intervention faite et écrivait le stock et le poids des caisses en autocommit.
 * Le refus ne se produit qu'avec deux lignes le même jour pour la même personne et la même intervention, que
 * l'index `(user, date, task)`, non unique, laisse exister.
 *
 * Le cas vérifie que le refus lève, ce qui interdit toute écriture derrière lui, et que les deux lignes gardent leur
 * temps : le refus tombe avant d'y écrire, et elles survivent à son `rollBack()` (`openTestTransaction()`,
 * `framework/core/Module.php`).
 *
 * Lancement : dev/test package=planning file=HarvestTimeRefused
 */
class HarvestTimeRefusedTest extends HarvestFixtureTest {

	public function testRefusedTimeRaises(): void {

		$eTask = $this->createTaskHarvest($this->getCultivation(), \Clock::week(), \Clock::date());

		$this->createTimesheet($eTask, 1.0, \Clock::date());
		$this->createTimesheet($eTask, 1.0, \Clock::date());

		$eTimesheet = new \series\Timesheet([
			'structure' => $this->eStructure,
			'user' => $this->getMember(),
			'date' => \Clock::date(),
			'time' => 0.25,
		]);

		$fw = new \FailWatch();

		try {
			\series\TimesheetLib::writeTimeForDay($eTask, $eTimesheet);
			$raised = FALSE;
		} catch(\FailAction) {
			$raised = TRUE;
		}

		$this->assertTrue($fw->has('Timesheet::time.negative'), 'la baisse qui passerait une ligne sous zéro n\'est pas refusée : '.json_encode($fw->get()));
		$this->assertTrue($raised, 'le refus rend la main à l\'appelant, qui écrit ensuite hors de toute transaction');
		$this->assertFalse(\series\Timesheet::model()->inTransaction(), 'le refus n\'a pas annulé sa transaction');
		$this->assertEquals([1.0, 1.0], \series\Timesheet::model()->whereTask($eTask)->sort(['id' => SORT_ASC])->getColumn('time'), 'les deux lignes ne gardent pas leur temps');

	}

}
?>

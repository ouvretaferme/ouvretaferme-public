<?php
namespace series;

/**
 * Le refus `time.negative` de `TimesheetLib::writeByTasks()` emporte les lignes d'historique que la même
 * écriture a posées avant lui (lot L5f).
 *
 * Deux interventions reçoivent une baisse répartie à parts égales : la première a du temps et l'accepte,
 * elle écrit sa ligne de temps et sa ligne d'historique ; la seconde n'en a pas, et le refus tombe sur elle.
 *
 * Le refus défait le geste et garde le décor, qui a déjà posé une ligne d'historique : le compte d'avant le geste
 * se retrouve après lui. Une ligne de plus dirait que l'historique s'écrit hors de la transaction du geste.
 *
 * Lancement : dev/test package=series file=HistoryNegative
 */
class HistoryNegativeTest extends SeriesFixtureTest {

	public function testRefusalTakesHistoryAway(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		$eTaskWithTime = $this->createTask();
		$this->createTimesheet($eTaskWithTime, 1.0, '2024-03-04');

		$eTaskWithout = $this->createTask();

		$cTask = Task::model()
			->select(Task::getSelection())
			->whereId('IN', [$eTaskWithTime['id'], $eTaskWithout['id']])
			->sort(['id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

		$history = History::model()->whereTask($eTaskWithTime)->count();

		$fw = new \FailWatch();

		try {
			TimesheetLib::writeByTasks($cTask, new Timesheet([
				'structure' => $this->eStructure,
				'user' => $this->getMember(),
				'date' => '2024-03-04'
			]), -0.5, 'fair');
			$raised = FALSE;
		} catch(\FailAction) {
			$raised = TRUE;
		}

		$this->assertTrue($raised, 'le refus rend la main à l\'appelant, qui écrit ensuite hors de toute transaction');
		$this->assertTrue($fw->has('Timesheet::time.negative'), 'la baisse sur une intervention sans temps n\'est pas refusée par time.negative');
		$this->assertFalse(Timesheet::model()->inTransaction(), 'le refus n\'a pas défait l\'écriture');
		$this->assertEquals($history, History::model()->whereTask($eTaskWithTime)->count(), 'une ligne d\'historique survit au refus de l\'écriture qui l\'a posée');

	}

}
?>

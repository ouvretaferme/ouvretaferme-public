<?php
namespace series;

/**
 * Deux remplacements de récolte du même jour construits sur la même lecture (audit de sécurité du 18/12, famille
 * « garde d'état lue hors verrou », décidé le 2026-12-18) : le second se refuse par `Task::harvestDay.concurrent`.
 *
 * Le refus tombe avant toute écriture, puis passe par `rollBack()`, auquel le premier remplacement survit
 * (`openTestTransaction()`, `framework/core/Module.php`) : chaque cas relit la récolte qu'il a laissée.
 *
 * Lancement : dev/test package=series file=ConcurrentHarvestRefusal
 */
class ConcurrentHarvestRefusalTest extends SeriesFixtureTest {

	private function read(Task $eTask): Task {

		return Task::model()
			->select(Task::getSelection())
			->whereId($eTask['id'])
			->get();

	}

	private function readHarvests(array $tasks): array {

		return Task::model()
			->whereId('IN', new \Collection($tasks))
			->sort(['id' => SORT_ASC])
			->getColumn('harvest');

	}

	/**
	 * Point 2 : deux remplacements du jour préparés sur la même lecture, le second se refuse au lieu de poser une
	 * seconde fois l'écart.
	 */
	public function testHarvestReplaceTwice(): void {

		if($this->requireAction(ACTION_RECOLTE) === FALSE) {
			return;
		}

		$eTask = $this->createTaskHarvest();
		$this->createHarvest($eTask, 5.0);

		$harvests = [];

		foreach([1, 2] as $call) {

			$eTaskRead = $this->read($eTask);
			$eTaskRead['harvestDay'] = 8.0;

			$harvests[] = TaskLib::prepareHarvestForWeek($eTaskRead, new \Collection(), \Clock::date(), 'replace');

		}

		TaskLib::writePreparedHarvestForWeek($harvests[0]);

		$this->assertEquals(8.0, Task::model()->whereId($eTask['id'])->getValue('harvest'), 'le premier remplacement porte le jour à 8');

		$fw = new \FailWatch();

		try {
			TaskLib::writePreparedHarvestForWeek($harvests[1]);
		} catch(\FailAction) {
		}

		$this->assertTrue($fw->has('Task::harvestDay.concurrent'), 'le second remplacement se refuse');
		$this->assertFalse(Task::model()->inTransaction(), 'le refus rend la transaction du geste');
		$this->assertEquals([8.0], $this->readHarvests([$eTask]), 'le jour reste à 8');

	}

	/**
	 * Point 2, remplacement du jour par la fiche d'intervention : le second, construit sur la même lecture, se refuse.
	 */
	public function testHarvestDetailReplaceTwice(): void {

		if($this->requireAction(ACTION_RECOLTE) === FALSE) {
			return;
		}

		$eTask = $this->createTaskHarvest();
		$this->createHarvest($eTask, 5.0);

		$cTaskRead = [];

		foreach([1, 2] as $call) {

			$eTaskRead = $this->read($eTask);
			$cTask = new \Collection([$eTaskRead]);

			TaskLib::fillHarvestDates($cTask);
			TaskLib::fillDistribution($cTask);

			$harvestRead = $eTaskRead['harvest'];

			TaskLib::buildHarvests($cTask, 3.0, \Clock::date(), $eTaskRead['harvestUnit'], 'fair');

			$cTaskRead[] = [$eTaskRead, $harvestRead];

		}

		TaskLib::updateHarvest($cTaskRead[0][0], $cTaskRead[0][1], replace: TRUE);

		$before = $this->readHarvests([$eTask]);

		$fw = new \FailWatch();

		try {
			TaskLib::updateHarvest($cTaskRead[1][0], $cTaskRead[1][1], replace: TRUE);
		} catch(\FailAction) {
		}

		$this->assertTrue($fw->has('Task::harvestDay.concurrent'), 'le second remplacement se refuse');
		$this->assertFalse(Task::model()->inTransaction(), 'le refus rend la transaction du geste');
		$this->assertEquals($before, $this->readHarvests([$eTask]), 'la récolte reste celle du premier remplacement');

	}

	/**
	 * Deux remplacements du jour sur deux interventions de la même culture, préparés sur la même lecture : le verrou
	 * de chaque intervention ne voit pas l'autre, et le second se refuse sur le récolté du jour relu sous verrou au
	 * lieu de poser une seconde fois l'écart (décidé le 2026-12-18).
	 */
	public function testHarvestReplaceTwoTasks(): void {

		if($this->requireAction(ACTION_RECOLTE) === FALSE) {
			return;
		}

		$eTaskFirst = $this->createTaskHarvest();
		$this->createHarvest($eTaskFirst, 5.0);

		$eTaskSecond = $this->createTaskHarvest();

		$harvests = [];

		foreach([$eTaskFirst, $eTaskSecond] as $eTask) {

			$eTaskRead = $this->read($eTask);
			$eTaskRead['harvestDay'] = 8.0;

			$harvests[] = TaskLib::prepareHarvestForWeek($eTaskRead, new \Collection(), \Clock::date(), 'replace');

		}

		TaskLib::writePreparedHarvestForWeek($harvests[0]);

		$before = $this->readHarvests([$eTaskFirst, $eTaskSecond]);

		$fw = new \FailWatch();

		try {
			TaskLib::writePreparedHarvestForWeek($harvests[1]);
		} catch(\FailAction) {
		}

		$this->assertTrue($fw->has('Task::harvestDay.concurrent'), 'le second remplacement se refuse');
		$this->assertFalse(Task::model()->inTransaction(), 'le refus rend la transaction du geste');
		$this->assertEquals($before, $this->readHarvests([$eTaskFirst, $eTaskSecond]), 'les deux récoltes restent celles du premier remplacement');

	}

}
?>

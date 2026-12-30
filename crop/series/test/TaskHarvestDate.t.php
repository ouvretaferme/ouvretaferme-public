<?php
namespace series;

/**
 * Changer la date d'une récolte faite change les semaines récoltées de sa culture.
 *
 * Le plan de culture dessine la récolte d'une culture d'après `harvestWeeks` et `harvestMonths`, que
 * `TaskLib::recalculateHarvest()` tire de ses interventions. Une récolte ramenée à une autre semaine laissait la barre
 * à l'ancienne, et la série tenait sa planche jusque-là.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=series file=TaskHarvestDate
 */
class TaskHarvestDateTest extends \planning\HarvestFixtureTest {

	/** La dernière récolte avance de six semaines : la culture et la série finissent plus tôt. */
	public function testTheHarvestedWeeksFollowTheDate(): void {

		if($this->assertDecorPresent($this->requireAction(ACTION_RECOLTE), 'l\'action de récolte') === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();

		$eCultivation = $this->createCultivation($this->createSeries('Série récoltée'), $ePlant);
		$eCultivationNeighbour = $this->createCultivation($this->createSeries('Série voisine'), $ePlant);

		$this->createTaskHarvest($eCultivation, $this->getWeek(24));
		$eTask = $this->createTaskHarvest($eCultivation, $this->getWeek(36));
		$this->createTaskHarvest($eCultivationNeighbour, $this->getWeek(36));

		$this->assertEquals([[24, 36], 36], $this->getHarvested($eCultivation), 'la culture est récoltée en semaines 24 et 36 avant le changement');

		$this->updateDone($eTask, $this->getWeek(30));

		$this->assertEquals([[24, 30], 30], $this->getHarvested($eCultivation), 'la culture est récoltée en semaines 24 et 30, et la série finit en semaine 30');
		$this->assertEquals([[36], 36], $this->getHarvested($eCultivationNeighbour), 'la série voisine garde sa récolte');

	}

	/** Le mois suit aussi, et la quantité récoltée reste la même. */
	public function testTheMonthFollowsAndTheQuantityStays(): void {

		if($this->assertDecorPresent($this->requireAction(ACTION_RECOLTE), 'l\'action de récolte') === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries('Série récoltée'), $this->getPlant());

		$eTask = $this->createTaskHarvest($eCultivation, $this->getWeek(36));
		$this->createHarvest($eTask, 12.0, $this->getSeason().'-09-03');

		$this->updateDone($eTask, $this->getWeek(24));

		$e = Cultivation::model()
			->select('harvestMonths', 'harvestedByUnit')
			->whereId($eCultivation['id'])
			->get();

		$this->assertEquals([$this->getSeason().'-06'], $e['harvestMonths'], 'la récolte est en juin');
		$this->assertEquals([12.0], array_values(array_map(fn($value) => (float)$value, $e['harvestedByUnit'])), 'les 12 récoltés restent sur la culture');

	}

	private function getWeek(int $number): string {
		return $this->getSeason().'-W'.$number;
	}

	/** La date faite changée depuis l'écran de l'intervention. */
	private function updateDone(Task $eTask, string $week): void {

		$fw = new \FailWatch();

		$action = $this->executePage('@module/series/Task/doQuick', [
			'structure' => $this->eStructure['id'],
			'id' => $eTask['id'],
			'property' => 'doneDate',
			'done' => ['week' => $week],
		], 'POST');

		$this->assertTrue($fw->ok(), 'la semaine est acceptée : '.$fw);

		$this->assertEquals($week, Task::model()->select('doneWeek')->whereId($eTask['id'])->get()['doneWeek'], 'la récolte est notée à sa nouvelle semaine, '.($action === NULL ? 'sans action' : get_class($action)));

	}

	/** Les semaines récoltées de la culture, en numéros, et la fin de sa série en planche. */
	private function getHarvested(Cultivation $eCultivation): array {

		$e = Cultivation::model()
			->select(['harvestWeeks', 'series' => ['bedStopCalculated']])
			->whereId($eCultivation['id'])
			->get();

		return [array_map(fn(string $week) => week_number($week), $e['harvestWeeks'] ?? []), $e['series']['bedStopCalculated']];

	}

}

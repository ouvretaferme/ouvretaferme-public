<?php
namespace series;

/**
 * Le récolté d'une culture suit ses calibres, inclus ou exclus du calcul du rendement (`\plant\Size`, propriété `yield`).
 *
 * `TaskLib::recalculateHarvest()` écarte de la quantité et des semaines d'une culture les récoltes d'un calibre exclu.
 * Exclure un calibre après coup, ou changer celui d'une récolte, laissait l'ancienne quantité sur la culture.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=series file=HarvestSizeYield
 */
class HarvestSizeYieldTest extends \planning\HarvestFixtureTest {

	/** Le réglage se change depuis la page du calibre, dans un sens puis dans l'autre. */
	public function testTheHarvestFollowsTheYieldOfTheSize(): void {

		if($this->assertDecorPresent($this->requireAction(ACTION_RECOLTE), 'l\'action de récolte') === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();
		$eSize = $this->createSize($ePlant);
		$eSizeOther = $this->createSize($ePlant);

		$eCultivation = $this->createCultivation($this->createSeries('Série calibrée'), $ePlant);
		$this->createHarvestSized($eCultivation, 24, 10.0);
		$this->createHarvestSized($eCultivation, 30, 5.0, $eSizeOther);
		$this->createHarvestSized($eCultivation, 36, 7.0, $eSize);

		$eCultivationNeighbour = $this->createCultivation($this->createSeries('Autre série calibrée'), $ePlant);
		$this->createHarvestSized($eCultivationNeighbour, 36, 4.0, $eSize);

		$this->assertEquals([22.0, [24, 30, 36], 36], $this->getHarvested($eCultivation), 'les trois récoltes comptent');
		$this->assertEquals([4.0, [36], 36], $this->getHarvested($eCultivationNeighbour), 'celle de l\'autre série aussi');

		$this->updateYield($eSize, FALSE);

		$this->assertEquals([15.0, [24, 30], 30], $this->getHarvested($eCultivation), 'le calibre exclu sort de la quantité et des semaines, l\'autre calibre reste');
		$this->assertEquals(NULL, $this->getHarvested($eCultivationNeighbour)[0], 'une culture sans autre récolte n\'a plus de quantité');

		$this->updateYield($eSize, TRUE);

		$this->assertEquals([22.0, [24, 30, 36], 36], $this->getHarvested($eCultivation), 'le calibre inclus de nouveau revient');
		$this->assertEquals([4.0, [36], 36], $this->getHarvested($eCultivationNeighbour), 'dans les deux séries');

	}

	/** Le calibre d'une récolte faite se change seul, comme par l'API. */
	public function testTheHarvestFollowsTheSizeOfTheTask(): void {

		if($this->assertDecorPresent($this->requireAction(ACTION_RECOLTE), 'l\'action de récolte') === FALSE) {
			return;
		}

		$ePlant = $this->getPlant();
		$eSizeOut = $this->createSize($ePlant);
		$this->updateYield($eSizeOut, FALSE);

		$eCultivation = $this->createCultivation($this->createSeries('Série calibrée'), $ePlant);
		$this->createHarvestSized($eCultivation, 24, 10.0);
		$eTask = $this->createHarvestSized($eCultivation, 36, 7.0);

		$this->assertEquals([17.0, [24, 36], 36], $this->getHarvested($eCultivation), 'les deux récoltes comptent');

		$this->ventilate($eTask, ['harvestSize' => $eSizeOut]);

		$this->assertEquals([10.0, [24], 24], $this->getHarvested($eCultivation), 'la récolte passée au calibre exclu ne compte plus');

		$this->ventilate($eTask, ['harvestSize' => new \plant\Size()]);

		$this->assertEquals([17.0, [24, 36], 36], $this->getHarvested($eCultivation), 'sans calibre, elle compte de nouveau');

	}

	private function createHarvestSized(Cultivation $eCultivation, int $week, float $quantity, \plant\Size $eSize = new \plant\Size()): Task {

		$eTask = $this->createTaskHarvest($eCultivation, $this->getSeason().'-W'.$week);

		if($eSize->notEmpty()) {
			$this->ventilate($eTask, ['harvestSize' => $eSize]);
		}

		$this->createHarvest($eTask, $quantity, date('Y-m-d', strtotime($this->getSeason().'-W'.$week)));

		return Task::model()
			->select(Task::getSelection())
			->whereId($eTask)
			->get();

	}

	private function updateYield(\plant\Size $eSize, bool $yield): void {

		$fw = new \FailWatch();

		$this->executePage('plant/size:doUpdate', [
			'structure' => $this->eStructure['id'],
			'id' => $eSize['id'],
			'name' => $eSize['name'],
			'yield' => $yield ? '1' : '0',
			'comment' => '',
		], 'POST');

		$this->assertTrue($fw->ok(), 'le calibre s\'enregistre : '.$fw);

		$this->assertEquals($yield, \plant\Size::model()->select('yield')->whereId($eSize)->get()['yield'], 'avec son réglage');

	}

	/** La quantité récoltée, les semaines en numéros, et la fin de la série en planche. */
	private function getHarvested(Cultivation $eCultivation): array {

		$e = Cultivation::model()
			->select(['harvested', 'harvestWeeks', 'series' => ['bedStopCalculated']])
			->whereId($eCultivation)
			->get();

		return [
			($e['harvested'] === NULL) ? NULL : (float)$e['harvested'],
			array_map(fn(string $week) => week_number($week), $e['harvestWeeks'] ?? []),
			$e['series']['bedStopCalculated']
		];

	}

}

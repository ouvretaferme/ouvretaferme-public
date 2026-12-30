<?php
namespace planning;

/**
 * « Récolter » sur un lot de la Semaine (`planning/taskWeek:doBatchHarvest`) garde les centièmes (décidé le 2026-12-27) :
 * l'intervention, son journal et le stock reçoivent la même quantité, et une saisie que l'arrondi annule se refuse. Un
 * temps ou un stock que la journée ou la colonne ne peuvent plus porter au moment d'écrire, parce qu'une autre saisie
 * est passée entre-temps, refuse tout le geste avec son message. Une quantité que le stock ne peut pas porter se
 * refuse avant toute écriture. Puis les voies d'à côté : la récolte se corrige et se supprime au pavé des Récoltes et
 * sur la fiche sans laisser de reste ni à l'intervention ni au stock, un kilo ajouté laisse les centièmes, et un
 * mouvement de stock à plus de quatre décimales passe.
 *
 * Lancement : php framework/lime.php -e dev dev/test package=planning file=TaskBatchHarvestPrecision
 */
class TaskBatchHarvestPrecisionTest extends HarvestFixtureTest {

	private bool $timeBefore;

	public function setUp(): void {

		parent::setUp();

		$this->timeBefore = $this->getConfiguration()['time'];
		$this->getConfiguration()['time'] = TRUE;

	}

	public function tearDown(): void {

		$this->getConfiguration()['time'] = $this->timeBefore;

		parent::tearDown();

	}

	/** 1,25 kg sur une intervention : 1,25 kg sur l'intervention, à son journal et au stock. */
	public function testHundredthsKept(): void {

		[$eTask] = $tasks = $this->createHarvests(1);
		$eProduct = $this->createStock($eTask['plant'], 10.0);

		$this->assertAccepted($this->harvest($tasks, '1,25', ['stock' => $eProduct['id']]));

		$this->assertEquals(1.25, $this->readTask($eTask)['harvest'], 'l\'intervention ne garde pas les 1,25 kg récoltés');
		$this->assertEquals([\Clock::date() => 1.25], $this->getHarvested($eTask), 'le journal ne porte pas les 1,25 kg');
		$this->assertEquals(11.25, $this->getStock($eProduct), 'le stock ne reçoit pas les 1,25 kg');

	}

	/** 40 grammes : écrits sur l'intervention, pas seulement au stock. */
	public function testSmallQuantity(): void {

		[$eTask] = $tasks = $this->createHarvests(1);
		$eProduct = $this->createStock($eTask['plant'], 10.0);

		$this->assertAccepted($this->harvest($tasks, '0,04', ['stock' => $eProduct['id']]));

		$this->assertEquals(0.04, $this->readTask($eTask)['harvest'], 'l\'intervention ne garde pas les 40 grammes');
		$this->assertEquals([\Clock::date() => 0.04], $this->getHarvested($eTask), 'le journal ne porte pas les 40 grammes');
		$this->assertEquals(10.04, $this->getStock($eProduct), 'le stock ne reçoit pas les 40 grammes');

	}

	/** 0,07 kg à parts égales sur deux interventions : 0,04 et 0,03, pas deux fois 0,04 (0,07 vaut 7.000000000000001 centièmes en flottant), et le stock reçoit 0,07. */
	public function testHundredthsShared(): void {

		$tasks = $this->createHarvests(2);
		$eProduct = $this->createStock($tasks[0]['plant'], 10.0);

		$this->assertAccepted($this->harvest($tasks, '0,07', ['distribution' => 'fair', 'stock' => $eProduct['id']]));

		$harvests = array_map(fn($eTask) => $this->readTask($eTask)['harvest'], $tasks);
		rsort($harvests);

		$this->assertEquals([0.04, 0.03], $harvests, '0,07 kg ne se partagent pas en 0,04 et 0,03');
		$this->assertEquals(10.07, $this->getStock($eProduct), 'le stock ne reçoit pas les 0,07 kg partagés');

	}

	/** 4 grammes, que le centième ramène à zéro : refusé, rien ne s'écrit, puis 0,01 kg accepté. */
	public function testQuantityBelowHundredth(): void {

		[$eTask] = $tasks = $this->createHarvests(1);
		$eProduct = $this->createStock($eTask['plant'], 10.0);

		$this->assertEquals(['Task::harvestMore.min'], $this->getFails($this->harvest($tasks, '0,004', ['stock' => $eProduct['id'], 'time' => '30'])), '4 grammes ne sont pas refusés');
		$this->assertUntouched($tasks, $eProduct, 10.0);

		$this->assertAccepted($this->harvest($tasks, '0,01', ['stock' => $eProduct['id']]));
		$this->assertEquals(10.01, $this->getStock($eProduct), 'la quantité corrigée ne va pas au stock');

	}

	/** Le stock juste sous 1 000 000 accepte, 1 000 000 se refuse avant toute écriture, et 12 000 000 aussi. */
	public function testStockLimit(): void {

		[$eTask] = $tasks = $this->createHarvests(1);
		$eProduct = $this->createStock($eTask['plant'], 999990.0);

		foreach([
			'qui porte le stock à 1 000 000' => '10',
			'de 12 000 000' => '12000000',
		] as $case => $quantity) {
			$this->assertEquals(['Stock::balance.max'], $this->getFails($this->harvest($tasks, $quantity, ['stock' => $eProduct['id'], 'time' => '30'])), 'une récolte '.$case.' n\'est pas refusée sur le stock');
		}

		$this->assertUntouched($tasks, $eProduct, 999990.0);

		$this->assertAccepted($this->harvest($tasks, '9,99', ['stock' => $eProduct['id']]));
		$this->assertEquals(999999.99, $this->getStock($eProduct), 'le stock juste sous 1 000 000 ne reçoit pas la récolte');

	}

	/**
	 * Une autre saisie remplit la journée entre la vérification et l'écriture : le geste se refuse sur le temps, et
	 * ni la récolte des deux interventions, ni leur temps, ni le stock ne s'écrivent.
	 */
	public function testTimeFilledMeanwhile(): void {

		$tasks = $this->createHarvests(2);
		$eProduct = $this->createStock($tasks[0]['plant'], 10.0);

		$harvest = $this->prepare($tasks, ['distribution' => 'fair', 'stock' => (string)$eProduct['id'], 'time' => $this->getTimeInput('5')]);

		$this->createTimesheet($this->createTask($this->createCultivation(ePlant: $this->createPlant())), 20.0);

		$this->assertEquals(['Timesheet::time.tooLong'], $this->writeRefused($harvest), 'une journée remplie entre-temps ne refuse pas la récolte sur son temps');
		$this->assertUntouched($tasks, $eProduct, 10.0);

	}

	/**
	 * 0,01 kg écrit par ailleurs entre la lecture et l'écriture d'une récolte de 12 345,67 kg, que six chiffres rendent
	 * 12 345,7 avant comme après : un ajout se pose dessus, au pavé comme à la fiche.
	 */
	public function testAddedOnSmallHarvest(): void {

		$eTask = $this->createLarge();
		$harvest = $this->prepareWeek($eTask, 1.0);

		$this->assertAccepted($this->harvest([$eTask], '0,01'));

		$this->assertEquals([], $this->getWriteFails(fn() => \series\TaskLib::writePreparedHarvestForWeek($harvest)), 'un ajout au pavé est refusé');
		$this->assertLarge($eTask, 12346.68, 'pavé');

		$eTask = $this->createLarge();
		[$eTaskBuilt, $harvestRead] = $this->buildDetail($eTask, 1.0);

		$this->assertAccepted($this->harvest([$eTask], '0,01'));

		$this->assertEquals([], $this->getWriteFails(fn() => \series\TaskLib::updateHarvest($eTaskBuilt, $harvestRead)), 'un ajout à la fiche est refusé');
		$this->assertLarge($eTask, 12346.68, 'fiche');

	}

	/**
	 * Un retrait au pavé se refuse après elle : sa borne s'est jugée sur la récolte d'avant. Elle est de la veille, un
	 * jour que la relecture du récolté du jour ne voit pas.
	 */
	public function testRemovedAfterSmallHarvest(): void {

		// Un mercredi : la veille est dans la semaine de l'intervention, quel que soit le jour où le test tourne.
		$this->setClock(week_date_day(\Clock::week(), 3).' 10:00:00');

		$eTask = $this->createLarge();
		$harvest = $this->prepareWeek($eTask, -1.0);

		$this->assertAccepted($this->harvest([$eTask], '0,01', ['date' => date('Y-m-d', \Clock::shift('-1 day'))]));

		$this->assertEquals(['Task::harvestDay.concurrent'], $this->getWriteFails(fn() => \series\TaskLib::writePreparedHarvestForWeek($harvest)), 'un retrait écrase une petite saisie');
		$this->assertLarge($eTask, 12345.68, 'pavé');

	}

	/** Un remplacement à la fiche aussi, même quand il augmente la récolte. */
	public function testReplacedAfterSmallHarvest(): void {

		$eTask = $this->createLarge();
		[$eTaskBuilt, $harvestRead] = $this->buildDetail($eTask, 1.0);

		$this->assertAccepted($this->harvest([$eTask], '0,01'));

		$this->assertEquals(['Task::harvestDay.concurrent'], $this->getWriteFails(fn() => \series\TaskLib::updateHarvest($eTaskBuilt, $harvestRead, replace: TRUE)), 'un remplacement écrase une petite saisie');
		$this->assertLarge($eTask, 12345.68, 'fiche');

	}

	/** Une récolte de 12 345,67 kg, que six chiffres rendent 12 345,7. */
	private function createLarge(): \series\Task {

		[$eTask] = $this->createHarvests(1);

		$this->assertAccepted($this->harvest([$eTask], '12345,67'));

		return $eTask;

	}

	private function prepareWeek(\series\Task $eTask, float $quantity): array {

		$eTaskRead = \series\TaskLib::getById($eTask['id']);
		$eTaskRead['harvestMore'] = $quantity;

		return \series\TaskLib::prepareHarvestForWeek($eTaskRead, new \Collection(), \Clock::date(), 'add');

	}

	/** L'intervention construite comme la fiche la construit, et la récolte lue avant. */
	private function buildDetail(\series\Task $eTask, float $quantity): array {

		$eTaskRead = \series\TaskLib::getById($eTask['id']);
		$harvestRead = $eTaskRead['harvest'];

		$cTask = new \Collection([$eTaskRead]);
		\series\TaskLib::fillHarvestDates($cTask);
		\series\TaskLib::buildHarvests($cTask, $quantity, \Clock::date(), \series\Task::KG, 'fair');

		return [$eTaskRead, $harvestRead];

	}

	/** L'intervention et son journal disent la même quantité. */
	private function assertLarge(\series\Task $eTask, float $expected, string $case): void {

		$this->assertEquals($expected, $this->readTask($eTask)['harvest'], $case.' : l\'intervention');
		$this->assertEquals($expected, round((float)array_sum($this->getHarvested($eTask)), 2), $case.' : le journal');

	}

	/** Un autre mouvement remplit le stock entre la vérification et l'écriture : tout se refuse sur le stock. */
	public function testStockFilledMeanwhile(): void {

		$tasks = $this->createHarvests(1);
		$eProduct = $this->createStock($tasks[0]['plant'], 10.0);

		$harvest = $this->prepare($tasks, ['stock' => (string)$eProduct['id'], 'time' => $this->getTimeInput('1')]);

		\product\StockLib::increment($eProduct, 999985.0);

		$this->assertEquals(['Stock::balance.max'], $this->writeRefused($harvest), 'un stock rempli entre-temps ne refuse pas la récolte');
		$this->assertUntouched($tasks, $eProduct, 999995.0);

	}

	/** Un mouvement à plus de quatre décimales, un nombre vendu multiplié par son colisage, s'arrondit et passe toujours. */
	public function testMovementBeyondFourDecimals(): void {

		$eProduct = $this->createStock($this->createPlant(), 10.0);

		\product\StockLib::decrement($eProduct, 0.12346);

		$this->assertEquals(9.8765, $this->getStock($eProduct), 'un mouvement à cinq décimales n\'est pas écrit');

	}

	/** La grille des Récoltes ajoute 1 kg à une récolte de 1,25 kg : 2,25 kg, le journal dit la même chose. */
	public function testAddedKeepsHundredths(): void {

		[$eTask] = $tasks = $this->createHarvests(1);

		$this->assertAccepted($this->harvest($tasks, '1,25'));

		$this->assertAccepted($this->week('doHarvest', $eTask, ['mode' => 'add', 'harvestMore' => '1']));

		$this->assertEquals(2.25, $this->readTask($eTask)['harvest'], 'un kilo ajouté par la grille arrondit la récolte au dixième');
		$this->assertEquals([\Clock::date() => 2.25], $this->getHarvested($eTask), 'le journal ne porte pas les 2,25 kg');

	}

	/** Une récolte au centième se remplace et se supprime au pavé des Récoltes : ni reste, ni refus, et le stock suit. */
	public function testCorrectedInWeek(): void {

		foreach([
			'1,25 supprimé' => ['1,25', 'doHarvestDelete', [], NULL],
			'1,24 supprimé' => ['1,24', 'doHarvestDelete', [], NULL],
			'0,04 supprimé' => ['0,04', 'doHarvestDelete', [], NULL],
			'1,25 remplacé par 1' => ['1,25', 'doHarvest', ['mode' => 'replace', 'harvestDay' => '1'], 1.0],
			'12 345,67 supprimé' => ['12345,67', 'doHarvestDelete', [], NULL],
			'10 000,25 remplacé par 1' => ['10000,25', 'doHarvest', ['mode' => 'replace', 'harvestDay' => '1'], 1.0],
			'12 345,67 plus 1' => ['12345,67', 'doHarvest', ['mode' => 'add', 'harvestMore' => '1'], 12346.67],
			'1,25 plus 0,006' => ['1,25', 'doHarvest', ['mode' => 'add', 'harvestMore' => '0,006'], 1.26],
			'1,25 moins 0,03' => ['1,25', 'doHarvest', ['mode' => 'add', 'harvestMore' => '-0,03'], 1.22],
		] as $case => [$quantity, $page, $input, $expected]) {

			[$eTask] = $tasks = $this->createHarvests(1);
			$eProduct = $this->createStock($eTask['plant'], 10.0);

			$this->assertAccepted($this->harvest($tasks, $quantity, ['stock' => $eProduct['id'], 'stockRemember' => '1']));
			$this->assertAccepted($this->week($page, $eTask, $input + ['stock' => $eProduct['id'], 'stockRemember' => '1']));

			$this->assertHarvest($eTask, $eProduct, $expected, $case);

		}

	}

	/** La fiche montre la quantité exacte, et la remplace ou la supprime sans reste. */
	public function testCorrectedInDetail(): void {

		foreach([
			'1,25 supprimé' => ['1,25', ['mode' => 'replace', 'harvestDay' => '0'], NULL],
			'0,04 supprimé' => ['0,04', ['mode' => 'replace', 'harvestDay' => '0'], NULL],
			'12 345,67 supprimé' => ['12345,67', ['mode' => 'replace', 'harvestDay' => '0'], NULL],
			'1,25 remplacé par 1,3' => ['1,25', ['mode' => 'replace', 'harvestDay' => '1.3'], 1.3],
			'1,25 laissé tel quel' => ['1,25', ['mode' => 'replace', 'harvestDay' => '1.25'], 1.25],
			'1,25 plus 0,006' => ['1,25', ['harvestMore' => '0.006'], 1.26],
			'10 000,25 moins tout' => ['10000,25', ['harvestMore' => '-10000.25'], NULL],
		] as $case => [$quantity, $input, $expected]) {

			[$eTask] = $tasks = $this->createHarvests(1);
			$eProduct = $this->createStock($eTask['plant'], 10.0);

			$this->assertAccepted($this->harvest($tasks, $quantity, ['stock' => $eProduct['id']]));

			$cTask = new \Collection([\series\TaskLib::getById($eTask['id'])]);
			\series\TaskLib::fillHarvestDates($cTask);
			$this->assertEquals([\Clock::date() => (float)strtr($quantity, ',', '.')], $cTask->first()['harvestDates'], $case.' : la fiche ne montre pas la quantité écrite');

			$this->assertAccepted($this->executePage('planning/taskDetail:doHarvest', $input + [
				'id' => (string)$this->eStructure['id'],
				'task' => (string)$eTask['id'],
				'week' => \Clock::week(),
				'harvestDate' => \Clock::date(),
				'stock' => $eProduct['id'],
			], 'POST'));

			$this->assertHarvest($eTask, $eProduct, $expected, $case);

		}

	}

	/** 10 kg à parts égales sur trois interventions, 3,34, 3,33 et 3,33 : chacune se supprime en entier. */
	public function testSharedThenDeleted(): void {

		$tasks = $this->createHarvests(3);
		$eProduct = $this->createStock($tasks[0]['plant'], 10.0);

		$this->assertAccepted($this->harvest($tasks, '10', ['distribution' => 'fair', 'stock' => $eProduct['id'], 'stockRemember' => '1']));

		$harvests = array_map(fn($eTask) => $this->readTask($eTask)['harvest'], $tasks);
		rsort($harvests);
		$this->assertEquals([3.34, 3.33, 3.33], $harvests, '10 kg ne se partagent pas au centième');

		foreach($tasks as $eTask) {
			$this->assertAccepted($this->week('doHarvestDelete', $eTask, ['stock' => $eProduct['id'], 'stockRemember' => '1']));
			$this->assertEquals([], array_filter($this->getHarvested($eTask)), 'la part supprimée laisse un reste');
			$this->assertEquals(0.0, $this->readTask($eTask)['harvest'] ?? 0.0, 'la part supprimée laisse un reste sur l\'intervention');
		}

		$this->assertEquals(10.0, $this->getStock($eProduct), 'les trois parts supprimées ne rendent pas le stock de départ');

	}

	/** Le jour d'une culture porté par deux interventions, 1,25 et 1,24, remplacé par 1,26 : elles et le stock le suivent au centième. */
	public function testSpreadReplaced(): void {

		[$eTask] = $this->createHarvests(1);
		$eTaskOther = $this->createTaskHarvest($eTask['cultivation'], \Clock::week(), \Clock::date());
		$eProduct = $this->createStock($eTask['plant'], 10.0);

		$this->assertAccepted($this->harvest([$eTask], '1,25', ['stock' => $eProduct['id']]));
		$this->assertAccepted($this->harvest([$eTaskOther], '1,24', ['stock' => $eProduct['id']]));

		$this->assertAccepted($this->week('doHarvest', $eTask, ['mode' => 'replace', 'harvestDay' => '1,26', 'stock' => $eProduct['id']]));

		$harvests = array_map(fn($eTaskRead) => $this->readTask($eTaskRead)['harvest'] ?? 0.0, [$eTask, $eTaskOther]);
		$this->assertEquals(1.26, round(array_sum($harvests), 4), 'les deux interventions ne font pas 1,26 kg : '.implode(' et ', $harvests));
		$this->assertEquals(1.26, round(array_sum($this->getHarvested($eTask)) + array_sum($this->getHarvested($eTaskOther)), 4), 'le journal ne fait pas 1,26 kg');
		$this->assertEquals(11.26, $this->getStock($eProduct), 'le stock ne suit pas le remplacement');

	}

	/** Des récoltes du jour en kilos, de la même espèce, une série chacune. */
	private function createHarvests(int $number): array {

		$ePlant = $this->createPlant();
		$tasks = [];

		for($position = 0; $position < $number; $position++) {
			$tasks[] = $this->createTaskHarvest($this->createCultivation($this->createSeries('Série '.$position), $ePlant), \Clock::week(), \Clock::date());
		}

		return $tasks;

	}

	private function createStock(\plant\Plant $ePlant, float $stock): \product\Product {

		return $this->createProduct('Stock', $this->getUnit(\series\Task::KG), $stock, ePlant: $ePlant);

	}

	/** L'envoi du pavé de « Récolter » de la Semaine, aujourd'hui. */
	private function harvest(array $tasks, string $quantity, array $input = []): ?\Action {

		return $this->executePage('planning/taskWeek:doBatchHarvest', $input + [
			'id' => $this->eStructure['id'],
			'week' => \Clock::week(),
			'ids' => array_map(fn($eTask) => (string)$eTask['id'], $tasks),
			'date' => \Clock::date(),
			'harvestMore' => $quantity,
		], 'POST');

	}

	/** Un geste de l'écran des Récoltes sur le jour de la culture. */
	private function week(string $page, \series\Task $eTask, array $input): ?\Action {

		return $this->executePage('planning/harvestWeek:'.$page, $input + [
			'id' => $this->eStructure['id'],
			'week' => \Clock::week(),
			'cultivation' => $eTask['cultivation']['id'],
			'date' => \Clock::date(),
		], 'POST');

	}

	/** L'intervention, son journal et le stock, parti de 10, disent la même quantité, aucune quand `$expected` est nul. */
	private function assertHarvest(\series\Task $eTask, \product\Product $eProduct, ?float $expected, string $case): void {

		$this->assertEquals($expected ?? 0.0, $this->readTask($eTask)['harvest'] ?? 0.0, $case.' : l\'intervention');
		$this->assertEquals($expected ?? 0.0, (float)array_sum($this->getHarvested($eTask)), $case.' : le journal');
		$this->assertEquals(round(10.0 + ($expected ?? 0.0), 2), $this->getStock($eProduct), $case.' : le stock');

	}

	/** Ce que la route vérifie avant d'écrire, 6 kg aujourd'hui, pour une écriture jouée après une autre saisie. */
	private function prepare(array $tasks, array $input): array {

		$cTask = TaskBatchLib::getByIds($this->eStructure, array_map(fn($eTask) => $eTask['id'], $tasks));
		TaskBatchLib::fillTimes($cTask, \Clock::week());

		$fw = new \FailWatch();

		$harvest = TaskBatchLib::prepareHarvests(\structure\StructureLib::getById($this->eStructure['id']), $cTask, \Clock::week(), $input + [
			'date' => \Clock::date(),
			'harvestMore' => '6',
		]);

		$this->assertTrue($fw->ok(), 'la saisie est refusée avant l\'autre : '.json_encode($fw->get()));

		return $harvest;

	}

	/** Les refus de l'écriture, vides quand elle passe. */
	private function writeRefused(array $harvest): array {

		return $this->getWriteFails(fn() => TaskBatchLib::writeHarvests($harvest));

	}

	private function getWriteFails(\Closure $write): array {

		try {
			$write();
		} catch(\FailAction $e) {
			return $this->getFails($e);
		}

		return [];

	}

	private function assertAccepted(?\Action $action): void {

		$this->assertTrue($action instanceof \ViewAction, 'la récolte est refusée : '.get_debug_type($action).' '.implode(', ', $this->getFails($action)));

	}

	/** Aucune récolte ni aucun temps sur les interventions, et le stock à sa valeur. */
	private function assertUntouched(array $tasks, \product\Product $eProduct, float $stock): void {

		foreach($tasks as $eTask) {
			$this->assertEquals(NULL, $this->readTask($eTask)['harvest'], 'une saisie refusée écrit une récolte');
			$this->assertEquals([], $this->getHarvested($eTask), 'une saisie refusée écrit au journal des récoltes');
			$this->assertEquals(0, \series\Timesheet::model()->whereTask($eTask)->count(), 'une saisie refusée écrit un temps');
		}

		$this->assertEquals($stock, $this->getStock($eProduct), 'une saisie refusée bouge le stock');

	}

	/** La récolte de l'intervention à pleine précision : MySQL rend un `float32` à six chiffres, et 12 345,67 se lirait 12 345,7. */
	private function readTask(\series\Task $eTask): \series\Task {

		return new \series\Task(['harvest' => \series\Task::model()
			->select(['total' => new \Sql('ROUND(harvest, 2)', 'float')])
			->whereId($eTask['id'])
			->get()['total'] ?? NULL]);

	}

	/** Le récolté du journal par jour. */
	private function getHarvested(\series\Task $eTask): array {

		$harvested = [];

		foreach(\series\Harvest::model()
			->select(['date', 'quantity' => new \Sql('ROUND(quantity, 2)', 'float')])
			->whereTask($eTask)
			->sort('date')
			->getCollection() as $eHarvest) {
			$harvested[$eHarvest['date']] = round(($harvested[$eHarvest['date']] ?? 0.0) + $eHarvest['quantity'], 4);
		}

		return $harvested;

	}

	private function getStock(\product\Product $eProduct): ?float {

		return \product\Product::model()
			->whereId($eProduct['id'])
			->getValue('stock');

	}

	/** Les fonctionnalités que lit `Structure::hasTime()`, mémorisées par structure : `tearDown()` remet le réglage. */
	private function getConfiguration(): \structure\Feature {

		return \structure\StructureLib::getById($this->eStructure['id'])->conf(\structure\Feature::class);

	}

}
?>

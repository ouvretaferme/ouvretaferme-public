<?php
namespace planning;

/**
 * La saisie du pavé d'une espèce juge le temps avant d'écrire (`HarvestPlantLib::checkTime()`), puis écrit les
 * récoltes et le temps (`HarvestPlantLib::writeSpecies()`). Une quantité hors série que l'arrondi annule, 4 grammes, passait
 * avec un temps un premier contrôle plus fin que l'écriture, créait l'intervention du jour et s'y lisait 0 :
 * le temps se refusait alors (`Timesheet::time.harvestless`) et l'intervention restait au planning, vide.
 *
 * Une journée remplie par une autre saisie entre ce contrôle et l'écriture refuse le temps : les récoltes et leur stock
 * partent avec lui. La journée se remplit à l'ouverture de la première transaction d'intervention qui suit le contrôle.
 *
 * Lancement : dev/test package=planning file=HarvestTimeTenth
 */
class HarvestTimeTenthTest extends HarvestFixtureTest {

	public function tearDown(): void {

		$this->setTaskModel(NULL);

		parent::tearDown();

	}

	public function testDayFilledRefusesSpeciesHarvest(): void {

		$eCultivation = $this->createCultivationInWeek();

		$this->assertHarvestLeftWithTime('doHarvestSpecies', $eCultivation['plant'], []);

	}

	public function testDayFilledRefusesOutsideHarvest(): void {
		$this->assertHarvestLeftWithTime('doHarvestSpecies', $this->createPlant(), []);
	}

	public function testDayFilledRefusesSeriesHarvest(): void {

		$eCultivation = $this->createCultivationInWeek();

		$this->assertHarvestLeftWithTime('doHarvestSeries', $eCultivation['plant'], ['cultivation' => $eCultivation['id']]);

	}

	private function createCultivationInWeek(): \series\Cultivation {

		$eCultivation = $this->createCultivation($this->createSeries('Série récoltée '.uniqid()), $this->createPlant());
		$eCultivation['harvestWeeksExpected'] = NULL;

		\series\CultivationLib::addHarvestWeekExpected($eCultivation, \Clock::week());

		return $eCultivation;

	}

	/**
	 * La même saisie passe d'abord sans temps, témoin de ce que la seconde ne doit pas ajouter.
	 */
	private function assertHarvestLeftWithTime(string $route, \plant\Plant $ePlant, array $input): void {

		$eProduct = $this->createProduct('Produit récolté', $this->getUnit('kg'), 10.0, ePlant: $ePlant);
		$eTaskOther = $this->createTask($this->getCultivation(), ACTION_PLANTATION, \series\Task::DONE, \Clock::week());

		$post = fn(array $more) => $this->executePage('planning/harvestWeek:'.$route, $input + $more + [
			'id' => $this->eStructure['id'],
			'week' => \Clock::week(),
			'date' => \Clock::date(),
			'open' => \Clock::date(),
			'plant' => $ePlant['id'],
			'harvestUnit' => \series\Task::KG,
			'stock' => $eProduct['id'],
		], 'POST');

		$read = fn() => [
			'harvest' => round(array_sum(\series\Harvest::model()
				->whereStructure($this->eStructure)
				->whereTask('IN', \series\Task::model()->wherePlant($ePlant)->getColumn('id'))
				->getColumn('quantity')), 2),
			'stock' => (float)\product\Product::model()->whereId($eProduct['id'])->getValue('stock'),
		];

		$action = $post(['harvestMore' => '1']);
		$this->assertTrue($action instanceof \ViewAction, 'la saisie sans temps est refusée : '.implode(', ', $this->getFails($action)));
		$this->assertEquals(['harvest' => 1.0, 'stock' => 11.0], $read(), 'la saisie témoin n\'écrit pas la récolte et son stock');

		$mTask = new class extends \series\TaskModel {

			public ?\Closure $beforeTransaction = NULL;

			#[\Override]
			public function beginTransaction(): bool {

				$before = $this->beforeTransaction;
				$this->beforeTransaction = NULL;

				if($before !== NULL) {
					$before();
				}

				return parent::beginTransaction();

			}

		};

		$mTask->beforeTransaction = fn() => $this->createTimesheet($eTaskOther, 23.5);

		$this->setTaskModel($mTask);

		$action = $post(['harvestMore' => '2', 'time' => '60']);

		$this->setTaskModel(NULL);

		$this->assertEquals(NULL, $mTask->beforeTransaction, 'la journée n\'a pas été remplie pendant la saisie');
		$this->assertEquals(['Timesheet::time.tooLong'], $this->getFails($action), 'la journée remplie ne refuse pas le temps');
		$this->assertEquals(['harvest' => 1.0, 'stock' => 11.0], $read(), 'la récolte ou son stock reste sans son temps');

	}

	/** Le modèle par lequel les interventions ouvrent leur transaction, NULL pour celui du produit. */
	private function setTaskModel(?\series\TaskModel $mTask): void {
		new \ReflectionProperty(\series\TaskElement::class, 'model')->setValue(NULL, $mTask);
	}

	public function testRefusedTimeLeavesNoTask(): void {

		$eCultivation = $this->createCultivation($this->createSeries('Série reprise '.uniqid()));

		// Les interventions hors série de l'espèce, dont le décor commun peut déjà porter : le refus doit les laisser au même compte.
		$countTasks = fn() => \series\Task::model()
			->whereStructure($this->eStructure)
			->wherePlant($eCultivation['plant'])
			->whereSeries(NULL)
			->count();

		$tasksBefore = $countTasks();

		$action = $this->executePage('planning/taskWeek:doHarvestCreate', [
			'id' => $this->eStructure['id'],
			'week' => \Clock::week(),
			'when' => \Clock::week(),
			'date' => \Clock::date(),
			'cultivation' => '',
			'plant' => $eCultivation['plant']['id'],
			'harvestUnit' => \series\Task::KG,
			'harvestMore' => '0.004',
			'time' => [$this->getMember()['id'] => '1'],
			'keypad' => '1',
		], 'POST');

		$fails = $this->getFails($action);

		$this->assertEquals(['Timesheet::time.harvestless'], $fails, 'le temps posé sur 0,004 kg n\'est pas refusé');
		$this->assertEquals($tasksBefore, $countTasks(), 'l\'intervention hors série créée par la saisie refusée reste au planning');

	}

}
?>

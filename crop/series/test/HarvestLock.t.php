<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Chaque écriture de récolte prend la file de sa structure (`TaskLib::lockHarvests()`) avant toute autre lecture de sa
 * transaction. Deux saisies sans elle verrouillent le jour, la culture et l'intervention dans des ordres inverses et
 * s'interbloquent. Une lecture passée avant elle fige l'instantané, et ce qui s'écrit pendant l'attente n'est plus vu.
 *
 * Le test tient la file, et un second processus joue chaque entrée comme une page la joue. La requête qui l'attend porte
 * sur l'action Récolte, et la précédente est l'ouverture de sa transaction : la seconde condition tient aussi pour une
 * entrée qui en appelle une autre, où l'appel retiré laisserait la même requête en attente.
 *
 * Le second processus ne voit que des lignes validées, et il est arrêté pendant qu'il attend : il ne valide rien. Seuls
 * la structure, ses membres, son action Récolte et sa catégorie de culture se lisent en base. La série, la culture, les
 * interventions et les récoltes qu'il désigne n'existent pas, sauf pour la saisie par espèce, qui lit sa série et sa
 * culture avant la file : le test les écrit le temps du cas, et les retire.
 *
 * Lancement : dev/test package=series file=HarvestLock
 */
class HarvestLockTest extends \Test {

	use \structure\StructureConnectionFixture;

	/** Un identifiant qu'aucune ligne ne porte. */
	const ABSENT = 2147483000;

	private \structure\Structure $eStructure;

	/** La série et la culture que le second processus lit, écrites hors transaction. */
	private Cultivation $eCultivation;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

	}

	public function setUp(): void {

		$this->openStructure($this->eStructure);
		$this->eCultivation = new Cultivation();

	}

	public function tearDown(): void {

		if($this->eCultivation->notEmpty()) {

			Cultivation::model()->delete($this->eCultivation);
			Series::model()->delete($this->eCultivation['series']);

		}

	}

	public function testPreparedHarvest(): void {
		$this->assertWaitsFirst('prepared');
	}

	public function testUpdateHarvest(): void {
		$this->assertWaitsFirst('update');
	}

	public function testDeleteHarvest(): void {
		$this->assertWaitsFirst('delete');
	}

	public function testSpeciesEntries(): void {

		$this->createCultivation();

		$this->assertWaitsFirst('entries');
	}

	public function testHarvestsWithTime(): void {
		$this->assertWaitsFirst('time');
	}

	public function testBatchHarvests(): void {
		$this->assertWaitsFirst('batch');
	}

	public function testEntryWrite(): void {
		$this->assertWaitsFirst('write');
	}

	public function testEntryCancel(): void {
		$this->assertWaitsFirst('cancel');
	}

	private function assertWaitsFirst(string $point): void {

		$program = NULL;

		try {

			Task::model()->beginTransaction();

			TaskLib::lockHarvests($this->eStructure);

			$program = $this->startLime('require_once '.var_export(__FILE__, TRUE).'; \series\HarvestLockTest::playElsewhere('.var_export($point, TRUE).');');
			$connection = (int)$program->readLine();

			$query = ($connection > 0) ?
				$this->waitBlockedQuery(Task::model(), $connection, isExpected: fn(string $query) => str_contains($query, '`workAction`')) :
				NULL;

			if($query === NULL) {
				$result = $program->finish();
				$this->assertEquals(NULL, $result['output'].$result['errors'], $point.' : l\'écriture n\'attend pas la file des récoltes');
				return;
			}

			$this->assertTrue(str_contains($query, '`workAction`'), $point.' : la requête qui attend n\'est pas celle de la file : '.$query);

			$previous = (string)Task::model()->pdo()->query('
				SELECT SQL_TEXT
				FROM performance_schema.events_statements_history
				JOIN performance_schema.threads USING (THREAD_ID)
				WHERE PROCESSLIST_ID = '.$connection.' AND SQL_TEXT IS NOT NULL AND SQL_TEXT NOT LIKE "SAVEPOINT%"
				ORDER BY EVENT_ID DESC
				LIMIT 1
			')->fetchColumn();

			$this->assertTrue(preg_match('/^(START TRANSACTION|BEGIN|SET AUTOCOMMIT\s*=\s*0)/i', $previous) === 1, $point.' : la file est la première lecture de la transaction, précédée par « '.$previous.' »');

		} finally {

			// Arrêté avant que la file soit rendue : il la prendrait et écrirait
			$program?->stop();

			Task::model()->rollBack();

		}

	}

	private function createCultivation(): void {

		$ePlant = new \plant\Plant(['id' => self::ABSENT, 'structure' => $this->eStructure]);

		$eSeries = new Series([
			'structure' => $this->eStructure,
			'sequence' => new \sequence\Sequence(),
			'name' => 'Série de la file des récoltes',
			'cycle' => Series::ANNUAL,
			'use' => Series::BLOCK,
			'mode' => Series::OPEN_FIELD,
			'season' => (int)date('Y'),
			'plants' => 1,
			'areaTarget' => 100,
			'perennialFirst' => new Series(),
			'duplicateOf' => new Series(),
			'createdBy' => \structure\MemberLib::getUsersByStructure($this->eStructure)->first(),
		]);

		Series::model()->insert($eSeries);

		$this->eCultivation = new Cultivation([
			'structure' => $this->eStructure,
			'season' => $eSeries['season'],
			'series' => $eSeries,
			'sequence' => new \sequence\Sequence(),
			'crop' => new \sequence\Crop(),
			'plant' => $ePlant,
			'distance' => Cultivation::SPACING,
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => new \work\Tool(),
			'mainUnit' => Cultivation::KG,
			'harvestPeriodExpected' => Cultivation::MONTH,
			'createdBy' => $eSeries['createdBy'],
		]);

		Cultivation::model()->insert($this->eCultivation);

	}

	/**
	 * Dans le second processus : ce que la page lit avant d'écrire, puis l'entrée, sur une intervention et une récolte
	 * absentes pour celles qui en désignent une.
	 */
	public static function playElsewhere(string $point): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);
		\structure\Structure::setConnected($eStructure);
		\user\ConnectionLib::setOnline(\structure\MemberLib::getUsersByStructure($eStructure)->first());

		$eAction = \work\ActionLib::getByStructure($eStructure, fqn: ACTION_RECOLTE);
		$date = \Clock::date();
		$unit = Task::KG;

		$ePlant = new \plant\Plant(['id' => self::ABSENT, 'structure' => $eStructure]);

		$eSeries = new Series([
			'id' => self::ABSENT,
			'structure' => $eStructure,
			'season' => (int)date('Y'),
			'status' => Series::OPEN,
			'area' => NULL,
		]);

		$eCultivation = ($point === 'entries') ? Cultivation::model()
			->select(Cultivation::getSelection())
			->whereStructure($eStructure)
			->wherePlant($ePlant)
			->get() : new Cultivation([
			'id' => self::ABSENT,
			'structure' => $eStructure,
			'series' => $eSeries,
			'plant' => $ePlant,
			'mainUnit' => $unit,
		]);

		// Lu avant que l'entrée ouvre sa transaction
		$eCategory = \work\CategoryLib::getByStructure($eStructure, fqn: CATEGORIE_CULTURE);

		$getTask = fn() => new Task([
			'structure' => $eStructure,
			'series' => $eSeries,
			'season' => $eSeries['season'],
			'cultivation' => $eCultivation,
			'plant' => $ePlant,
			'variety' => new \plant\Variety(),
			'harvestSize' => new \plant\Size(),
			'action' => $eAction,
			'category' => $eCategory,
			'status' => Task::TODO,
			'plannedWeek' => toWeek($date),
			'plannedDate' => NULL,
			'doneWeek' => NULL,
			'doneDate' => NULL,
			'harvest' => NULL,
			'harvestUnit' => $unit,
			'repeatMaster' => new Repeat(),
		]);

		$getHarvest = function() use($getTask, $date, $unit): array {

			$eTask = $getTask();
			$eTask['harvestMore'] = 2.0;

			return TaskLib::prepareHarvestForWeek($eTask, new \Collection(), $date, 'add', harvestUnit: $unit);

		};

		$getTaskAbsent = fn() => $getTask()->merge([
			'id' => self::ABSENT,
			'harvestExact' => 0.0,
		]);

		$getHarvestAbsent = function() use($getHarvest): array {

			$harvest = $getHarvest();
			$harvest['eTaskWritten']['id'] = self::ABSENT;

			return $harvest;

		};

		$eHarvestAbsent = new Harvest([
			'id' => self::ABSENT,
			'structure' => $eStructure,
			'task' => $getTaskAbsent(),
			'quantity' => 1.0,
			'unit' => $unit,
			'date' => $date,
		]);

		$write = match($point) {

			'prepared' => (function() use($getHarvestAbsent) {
				$harvest = $getHarvestAbsent();
				return fn() => TaskLib::writePreparedHarvestForWeek($harvest);
			})(),

			'update' => (function() use($getTaskAbsent, $eHarvestAbsent) {
				$eTask = $getTaskAbsent()->merge(['eHarvest' => $eHarvestAbsent]);
				return fn() => TaskLib::updateHarvest($eTask, NULL);
			})(),

			'delete' => (function() use($getTaskAbsent, $eHarvestAbsent) {
				$eTask = $getTaskAbsent();
				return fn() => TaskLib::deleteHarvest($eTask, $eHarvestAbsent);
			})(),

			'entries' => (function() use($eStructure, $ePlant, $eCultivation, $unit, $date) {
				$days = \planning\HarvestWeekLib::getDays(toWeek($date));
				return fn() => \planning\HarvestWeekLib::writeEntries($eStructure, $ePlant, $unit, $days, $date, new \Collection([$eCultivation['id'] => $eCultivation]), [$eCultivation['id'] => 1.0], 0.0);
			})(),

			// Sans récolte à écrire : la file se prend aussi pour le seul temps
			'time' => fn() => \planning\HarvestPlantLib::writeWithTime($eStructure, $ePlant, $unit, $date, [$eCultivation], new \Collection(), [], fn() => NULL),

			'batch' => (function() use($getTaskAbsent, $date, $unit) {

				$harvest = [
					// Désignée, elle se relit avant de s'écrire : la file prise par la seule écriture viendrait après cette lecture
					'cTask' => new \Collection([$getTaskAbsent()->merge(['harvestMore' => 1.0, 'cTimesheet' => new \Collection()])]),
					'date' => $date,
					'unit' => $unit,
					'quantity' => 1.0,
					'crates' => 0.0,
					'ePlantCrate' => new \plant\Plant(),
					'eTaskStock' => new Task(),
					'eProductStock' => new \product\Product(),
					'stockRemember' => FALSE,
				];

				return fn() => \planning\TaskBatchLib::writeHarvests($harvest);

			})(),

			'write' => (function() use($eStructure, $getTaskAbsent, $getHarvestAbsent) {

				$reading = [
					'harvest' => $getHarvestAbsent(),
					'confirmation' => ['eTask' => $getTaskAbsent(), 'quantity' => 2.0, 'crates' => NULL, 'ePlantCrate' => new \plant\Plant(), 'eProduct' => new \product\Product()],
				];

				return function() use($eStructure, &$reading) {
					Task::model()->beginTransaction();
					\entry\HarvestIntentionLib::write($eStructure, $reading);
				};

			})(),

			'cancel' => (function() use($eStructure, $getTaskAbsent, $eHarvestAbsent, $date) {

				$cancellation = [
					'eTask' => $getTaskAbsent(),
					'eUser' => \user\ConnectionLib::getOnline(),
					'created' => TRUE,
					'date' => $date,
					'time' => 0.0,
					'taskTouched' => \Clock::datetime(),
					'taskBefore' => NULL,
					'eHarvest' => $eHarvestAbsent,
				];

				return fn() => \entry\EntryLib::cancel($eStructure, 'harvest', $cancellation);

			})(),

		};

		fwrite(STDOUT, Task::model()->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn()."\n");

		$write();

	}

}
?>

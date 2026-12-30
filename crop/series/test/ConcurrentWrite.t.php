<?php
namespace series;

/**
 * Deux saisies du même geste sur un état lu avant elles (audit de sécurité du 18/12, famille « garde d'état lue hors
 * verrou », décidé le 2026-12-18) : deux onglets, deux membres, ou un double clic après le délai d'Ajax.Query. Chaque
 * cas lit l'élément une fois, comme la page le lit avant le geste, puis appelle deux fois la Lib avec cette même
 * lecture : la seconde ne doit écrire que ce que la base tient au moment où elle écrit, relu sous verrou.
 *
 * Le temps de travail et la dernière culture d'une série se jugent sur une lecture faite dans l'appel même : leur
 * course demande deux connexions, et leurs cas ne gardent que le résultat de deux appels successifs. La récolte prévue
 * se lit aussi dans l'appel : son cas ajoute le verrou, pris sur la culture avant qu'elle ne s'écrive.
 *
 * Isolation : la transaction de `SeriesFixtureTest`, annulée en tearDown(). Les remplacements refusés sont
 * dans `ConcurrentHarvestRefusal.t.php`.
 *
 * Lancement : dev/test package=series file=ConcurrentWrite
 */
class ConcurrentWriteTest extends SeriesFixtureTest {

	private function read(Task $eTask): Task {

		return Task::model()
			->select(Task::getSelection())
			->whereId($eTask['id'])
			->get();

	}

	/**
	 * Point 1 : la coche rejouée n'écrit ni un second historique ni une seconde annonce, et se rend vide.
	 */
	public function testDoneTwice(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eTaskRead = $this->read($this->createTask(week: \Clock::week()));

		$cTaskDoneFirst = TaskLib::updateDoneCollection(new \Collection([clone $eTaskRead]), \Clock::week());
		$cTaskDoneSecond = TaskLib::updateDoneCollection(new \Collection([clone $eTaskRead]), \Clock::week());

		$this->assertEquals([1, 0], [$cTaskDoneFirst->count(), $cTaskDoneSecond->count()], 'la seconde coche ne fait rien');

		$this->assertEquals(1, History::model()->whereTask($eTaskRead)->whereEvent(History::DONE)->count(), 'un seul historique « fait »');

	}

	/**
	 * La coche rejouée d'un geste qui doit dire pourquoi il n'a rien fait (`$refuse`, la route task/{id}/done par HTTP
	 * comme par le connecteur) : le Lib la refuse sous son verrou par `Task::status.done`, sans rien écrire.
	 */
	public function testDoneTwiceRefused(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eTaskRead = $this->read($this->createTask(week: \Clock::week()));

		$fw = new \FailWatch();

		TaskLib::updateDoneCollection(new \Collection([clone $eTaskRead]), \Clock::week(), refuse: TRUE);

		$this->assertTrue($fw->ok(), 'la première coche passe');

		$cTaskDoneSecond = TaskLib::updateDoneCollection(new \Collection([clone $eTaskRead]), \Clock::week(), refuse: TRUE);

		$this->assertTrue($cTaskDoneSecond->empty(), 'la seconde coche ne fait rien');
		$this->assertTrue($fw->has('Task::status.done'), 'et le dit');
		$this->assertEquals(1, History::model()->whereTask($eTaskRead)->whereEvent(History::DONE)->count(), 'un seul historique « fait »');

	}

	/**
	 * La remise à faire rejouée n'écrit pas un second historique ; avec `$refuse`, elle le dit par `Task::status.todo`.
	 */
	public function testTodoTwice(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $refuse) {

			$eTask = $this->createTask(week: \Clock::week());

			TaskLib::updateDoneCollection(new \Collection([$this->read($eTask)]), \Clock::week());

			$eTaskRead = $this->read($eTask);

			$fw = new \FailWatch();

			TaskLib::updateTodoCollection(new \Collection([clone $eTaskRead]), $refuse);
			TaskLib::updateTodoCollection(new \Collection([clone $eTaskRead]), $refuse);

			$this->assertEquals(1, History::model()->whereTask($eTaskRead)->whereEvent(History::TODO)->count(), 'un seul historique « à faire »');
			$this->assertEquals($refuse, $fw->has('Task::status.todo'), $refuse ? 'la seconde le dit' : 'la seconde se tait, comme les autres gestes de l\'écran');

		}

	}

	/**
	 * Point 1, avec le temps prévu : la seconde coche ne pose pas de temps.
	 */
	public function testDoneWithTimeTwice(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE or $this->requireMember() === FALSE) {
			return;
		}

		$eTask = $this->createTask(week: \Clock::week());

		Task::model()->update($eTask, ['timeExpected' => 2.0]);

		$eTaskRead = $this->read($eTask);

		foreach([1, 2] as $call) {

			$eTimesheet = new Timesheet([
				'structure' => $this->eStructure,
				'user' => $this->getMember(),
			]);

			TaskLib::updateDoneWithTime(clone $eTaskRead, $eTimesheet, \Clock::week());

		}

		$this->assertEquals(1, History::model()->whereTask($eTaskRead)->whereEvent(History::DONE)->count(), 'un seul historique « fait »');
		$this->assertEquals(2.0, TimesheetLib::getTimeByDate($eTaskRead, $this->getMember(), \Clock::date()), 'le temps prévu une seule fois');

	}

	/**
	 * Point 2 : deux ajouts préparés sur la même lecture comptent tous les deux, sur l'intervention comme au journal.
	 */
	public function testHarvestAddTwice(): void {

		if($this->requireAction(ACTION_RECOLTE) === FALSE) {
			return;
		}

		$eTask = $this->createTaskHarvest();
		$this->createHarvest($eTask, 5.0);

		$harvests = [];

		foreach([3.0, 4.0] as $quantity) {

			$eTaskRead = $this->read($eTask);
			$eTaskRead['harvestMore'] = $quantity;

			$harvests[] = TaskLib::prepareHarvestForWeek($eTaskRead, new \Collection(), \Clock::date(), 'add');

		}

		foreach($harvests as $harvest) {
			TaskLib::writePreparedHarvestForWeek($harvest);
		}

		$this->assertEquals(
			[12.0, 12.0],
			[
				Task::model()->whereId($eTask['id'])->getValue('harvest'),
				Harvest::model()->whereTask($eTask)->getValue(new \Sql('SUM(quantity)', 'float'))
			],
			'l\'intervention et son journal comptent les deux ajouts'
		);

	}

	/**
	 * Point 2, voies de l'API, du formulaire de récolte et de la fiche d'intervention : deux ajouts construits par
	 * `buildHarvests()` sur la même lecture s'écrivent l'un sur l'autre par `updateHarvest()`.
	 */
	public function testHarvestMoreTwice(): void {

		if($this->requireAction(ACTION_RECOLTE) === FALSE) {
			return;
		}

		$eTask = $this->createTaskHarvest();
		$this->createHarvest($eTask, 5.0);

		$cTaskRead = [];

		foreach([3.0, 4.0] as $quantity) {

			$eTaskRead = $this->read($eTask);
			$cTask = new \Collection([$eTaskRead]);

			TaskLib::fillHarvestDates($cTask);
			TaskLib::fillDistribution($cTask);

			$harvestRead = $eTaskRead['harvest'];

			TaskLib::buildHarvests($cTask, $quantity, \Clock::date(), $eTaskRead['harvestUnit'], 'fair');

			$cTaskRead[] = [$eTaskRead, $harvestRead];

		}

		foreach($cTaskRead as [$eTaskRead, $harvestRead]) {
			TaskLib::updateHarvest($eTaskRead, $harvestRead);
		}

		$this->assertEquals(
			[12.0, 12.0],
			[
				Task::model()->whereId($eTask['id'])->getValue('harvest'),
				Harvest::model()->whereTask($eTask)->getValue(new \Sql('SUM(quantity)', 'float'))
			],
			'l\'intervention et son journal comptent les deux ajouts'
		);

	}

	/**
	 * Point 3 : remplacer deux fois le temps du jour par la même durée la laisse à cette durée, et un ajout s'ajoute
	 * à la ligne existante.
	 */
	public function testTimeForDayTwice(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE or $this->requireMember() === FALSE) {
			return;
		}

		$eTask = $this->read($this->createTask(week: \Clock::week()));

		$this->createTimesheet($eTask, 1.0);

		foreach([1, 2] as $call) {

			TimesheetLib::writeTimeForDay($eTask, new Timesheet([
				'structure' => $this->eStructure,
				'user' => $this->getMember(),
				'date' => \Clock::date(),
				'time' => 3.0,
			]));

		}

		$this->assertEquals(3.0, TimesheetLib::getTimeByDate($eTask, $this->getMember(), \Clock::date()), 'le temps du jour remplacé deux fois par 3 h');

		TimesheetLib::writeByTasks(new \Collection([$eTask]), new Timesheet([
			'structure' => $this->eStructure,
			'user' => $this->getMember(),
			'date' => \Clock::date(),
		]), 0.5, 'fair');

		$this->assertEquals(
			[3.5, 1],
			[
				TimesheetLib::getTimeByDate($eTask, $this->getMember(), \Clock::date()),
				Timesheet::model()->whereTask($eTask)->whereUser($this->getMember())->whereDate(\Clock::date())->count()
			],
			'l\'ajout s\'écrit sur la même ligne'
		);

	}

	/**
	 * Point 4 : une répétition lue avant deux ouvertures de la même semaine n'y pose qu'une intervention.
	 */
	public function testRepeatTwice(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eTask = new Task([
			'structure' => $this->eStructure,
			'series' => new Series(),
			'cultivation' => new Cultivation(),
			'plant' => $this->getPlant(),
			'action' => $this->getAction(ACTION_PLANTATION),
			'methods' => [],
			'category' => $this->getCategoryCulture(),
			'status' => Task::TODO,
			'plannedWeek' => \Clock::week(),
			'plannedDate' => NULL,
			'repeatMaster' => new Repeat([
				'frequency' => Repeat::W1,
				'stop' => NULL
			]),
		]);

		TaskLib::create($eTask);

		$eRepeatRead = Repeat::model()
			->select(Repeat::getSelection() + ['action' => ['fqn']])
			->whereId($eTask['repeat'])
			->get();

		$week = toWeek(\Clock::shift('+ 1 WEEK'));

		RepeatLib::createForElement(clone $eRepeatRead, $week, TRUE);
		RepeatLib::createForElement(clone $eRepeatRead, $week, TRUE);

		$this->assertEquals(1, Task::model()->whereRepeat($eTask['repeat'])->wherePlannedWeek($week)->count(), 'une seule intervention dans la semaine');

	}

	/**
	 * Point 5 : la dernière culture d'une série ne se retire pas.
	 */
	public function testLastCultivation(): void {

		$eSeries = $this->createSeries();

		$eCultivationFirst = $this->createCultivation($eSeries, $this->createPlant());
		$eCultivationSecond = $this->createCultivation($eSeries, $this->createPlant());

		CultivationLib::delete($eCultivationFirst);

		$fw = new \FailWatch();

		CultivationLib::delete($eCultivationSecond);

		$this->assertTrue($fw->has('Cultivation::canNotDelete'), 'la seconde se refuse');
		$this->assertEquals(1, Cultivation::model()->whereSeries($eSeries)->count(), 'la série garde une culture');

	}

	/**
	 * Point 6 : deux reports à la même semaine sur la même lecture laissent la semaine et le jour d'accord.
	 */
	public function testPostponeTwice(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$date = week_date_day(\Clock::week(), 2);
		$weekTarget = toWeek(\Clock::shift('+ 2 WEEK'));

		$eTaskRead = $this->read($this->createTask(week: \Clock::week(), date: $date));

		TaskLib::postponePlannedCollection(new \Collection([clone $eTaskRead]), $weekTarget);
		TaskLib::postponePlannedCollection(new \Collection([clone $eTaskRead]), $weekTarget);

		$eTask = $this->read($eTaskRead);

		$this->assertEquals([$weekTarget, week_date_day($weekTarget, 2)], [$eTask['plannedWeek'], $eTask['plannedDate']], 'reportée une fois, jour compris');

	}

	/**
	 * Point 6 : deux décalages d'une semaine sur la même lecture décalent de deux semaines, jour compris.
	 */
	public function testIncrementTwice(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$date = week_date_day(\Clock::week(), 2);

		$eTaskRead = $this->read($this->createTask(week: \Clock::week(), date: $date));

		TaskLib::incrementPlannedCollection(new \Collection([clone $eTaskRead]), 1);
		TaskLib::incrementPlannedCollection(new \Collection([clone $eTaskRead]), 1);

		$weekTarget = toWeek(\Clock::shift('+ 2 WEEK'));

		$eTask = $this->read($eTaskRead);

		$this->assertEquals([$weekTarget, week_date_day($weekTarget, 2)], [$eTask['plannedWeek'], $eTask['plannedDate']], 'décalée de deux semaines, jour compris');

	}

	/**
	 * La récolte prévue d'une série se décale comme ses interventions : deux décalages d'une semaine font deux semaines,
	 * et chacun relit la culture sous verrou avant de l'écrire.
	 */
	public function testIncrementHarvestExpectedTwice(): void {

		$eCultivation = $this->createCultivation();
		$cSeries = new \Collection([$eCultivation['series']]);

		CultivationLib::addHarvestWeekExpected($eCultivation, \Clock::week());

		$queries = \Database::capture(fn() => CultivationLib::incrementHarvestPeriodExpectedBySeriesCollection($cSeries, 1));

		$lock = $this->findLock($queries, $eCultivation);
		$write = $this->findQuery($queries, fn(string $query) => str_starts_with($query, 'UPDATE') and str_contains($query, 'harvestWeeksExpected'));

		$this->assertTrue($write !== NULL, 'témoin : la récolte prévue s\'écrit');
		$this->assertTrue($lock !== NULL and $lock < $write, 'la culture se relit sous verrou avant de s\'écrire');

		CultivationLib::incrementHarvestPeriodExpectedBySeriesCollection($cSeries, 1);

		$weeksExpected = Cultivation::model()
			->whereId($eCultivation)
			->getValue('harvestWeeksExpected');

		$this->assertEquals([toWeek(\Clock::shift('+ 2 WEEK'))], $weeksExpected, 'deux décalages font deux semaines');

	}

	/**
	 * Deux affectations de deux personnes sur la même lecture : les deux restent, la seconde part de la liste tenue
	 * sous verrou et non de la lecture (décidé le 2026-12-18). La Lib ne lit que l'identifiant de la personne.
	 */
	public function testUserTwice(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eTaskRead = $this->read($this->createTask(week: \Clock::week()));

		TaskLib::updateUser(new \Collection([clone $eTaskRead]), new \user\User(['id' => 999999991]), 'add');
		TaskLib::updateUser(new \Collection([clone $eTaskRead]), new \user\User(['id' => 999999992]), 'add');

		$this->assertEquals([999999991, 999999992], $this->read($eTaskRead)['plannedUsers'], 'les deux personnes affectées');

	}

	/**
	 * Faite entre la lecture et le geste : ni l'affectation, ni le décalage, ni la replanification ne la touchent, comme la page qui les
	 * refuse sur une intervention faite (décidé le 2026-12-18).
	 */
	public function testDoneBetween(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eTaskRead = $this->read($this->createTask(week: \Clock::week()));

		TaskLib::updateDoneCollection(new \Collection([clone $eTaskRead]), \Clock::week());

		TaskLib::updateUser(new \Collection([clone $eTaskRead]), new \user\User(['id' => 999999991]), 'add');
		$this->assertEquals([], TaskLib::incrementPlannedCollection(new \Collection([clone $eTaskRead]), 1), 'le décalage ne la rend pas comme déplacée');

		$eTask = $this->read($eTaskRead);

		$this->assertEquals([[], \Clock::week()], [$eTask['plannedUsers'], $eTask['plannedWeek']], 'la faite reste telle quelle');

		TaskLib::updatePlannedCollection(new \Collection([clone $eTaskRead]), toWeek(\Clock::shift('+ 1 WEEK')));
		$this->assertEquals(\Clock::week(), $this->read($eTaskRead)['plannedWeek'], 'replanifiée à une autre semaine, la faite garde la sienne');

		TaskLib::updatePlannedDateCollection(new \Collection([clone $eTaskRead]), \Clock::shift('+ 1 WEEK'));
		$this->assertEquals(\Clock::week(), $this->read($eTaskRead)['plannedWeek'], 'replanifiée à un autre jour, la faite garde sa semaine');

	}

}
?>

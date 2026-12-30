<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Une intervention faite d'une série clôturée ne se remet pas à faire (`Task::acceptTodo()`, décidé le 2026-12-27) :
 * à faire, elle sortait du planning sans message, son jour effacé.
 *
 * Chaque route est rejouée, seule et en sélection. Le refus n'écrit rien, et le même envoi passe une fois la série
 * rouverte. L'API est dans `TaskApi`.
 *
 * Lancement : dev/test package=series file=ClosedSeriesTodo
 */
class ClosedSeriesTodoTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	private const string REFUSED = 'La série de cette intervention est clôturée. Rouvrez-la pour remettre l\'intervention à faire.';
	private const string REFUSED_PLANNING = 'Vous ne pouvez pas remettre cette intervention à faire tant que sa série est clôturée.';
	private const string SELECTION = 'Retirez de la sélection les interventions d\'une série clôturée, ou rouvrez d\'abord leur série.';
	private const string SELECTION_PLANNING = 'Retirez de la sélection les interventions d\'une série clôturée.';

	private const array SELECTIONS = ['series/task:doUpdateTodoCollection', 'planning/taskWeek:doBatchTodo', 'planning/taskDay:doBatchTodo'];

	public function setUp(): void {

		parent::setUp();

		// Loin du nouvel an, où l'année des semaines n'est pas celle du calendrier
		$this->setClock(date('Y').'-06-17 10:00:00');

	}

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION));
	}

	private function createTaskDone(Cultivation $eCultivation): Task {
		return $this->createTask($eCultivation, ACTION_PLANTATION, Task::DONE, \Clock::week(), \Clock::date());
	}

	/** L'état, la semaine et le jour faits, et le nombre de remises à faire à l'historique. */
	private function read(Task $eTask): array {

		$eTaskRead = Task::model()
			->select(['status', 'doneWeek', 'doneDate'])
			->whereId($eTask)
			->get();

		return [$eTaskRead['status'], $eTaskRead['doneWeek'], $eTaskRead['doneDate'], History::model()->whereTask($eTask)->whereEvent(History::TODO)->count()];

	}

	private function getDone(): array {
		return [Task::DONE, \Clock::week(), \Clock::date(), 0];
	}

	private function getTodo(): array {
		return [Task::TODO, NULL, NULL, 1];
	}

	private function reopen(Series $eSeries): void {

		$eSeries['status'] = Series::OPEN;
		$eSeries['outcome'] = NULL;

		SeriesLib::update($eSeries, ['status', 'outcome']);

	}

	private function postTodo(string $path, Task $eTask, array $input = [], \stdClass $data = new \stdClass()): \Throwable {

		return $this->replayPage($path, NULL, 'POST', \user\ConnectionLib::getOnline(), [
			'id' => (string)$this->eStructure['id'],
			'week' => \Clock::week(),
			'task' => (string)$eTask['id']
		] + $input, data: $data);

	}

	private function postSelection(string $path, array $input, Task ...$tasks): \Throwable {

		$structure = str_starts_with($path, 'series/') ?
			['structure' => (string)$this->eStructure['id']] :
			['id' => (string)$this->eStructure['id'], 'week' => \Clock::week()];

		return $this->replayPost($path, $structure + [
			'ids' => array_map(fn(Task $eTask) => (string)$eTask['id'], $tasks)
		] + $input);

	}

	private function assertRefused(string $code, string $message, \Throwable $thrown, string $label): void {
		$this->assertFails($code, $message, ($thrown instanceof \FailAction) ? $thrown->getFailWatch() : NULL, $label.' : '.$this->describeThrown($thrown));
	}

	private function assertFails(string $code, string $message, ?\FailWatch $fw, string $label): void {

		$fails = ($fw === NULL) ? [] : $fw->format();

		$this->assertEquals([[$code, $message]], array_map(fn(array $fail) => [$fail[0], $fail[1]], $fails), $label);

	}

	/** Le rond d'une carte ou d'une ligne, sur chaque écran qui en porte un : refusé, puis accepté une fois la série rouverte. */
	public function testMark(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$cases = [
			'la carte de la Semaine' => ['planning/taskWeek:doTodo', ['view' => \structure\Member::COLUMNS]],
			'la carte du Jour' => ['planning/taskDay:doTodo', []],
			'la ligne de l\'Année' => ['planning/taskYear:doTodo', ['current' => \Clock::week()]],
			'la ligne du Temps de travail' => ['planning/timeDay:doTodo', []],
			'la ligne de l\'accueil' => ['series/dashboard:doTodo', []],
		];

		foreach($cases as $case => [$path, $input]) {

			$eCultivation = $this->createCultivation($this->createSeries());
			$eTask = $this->createTaskDone($eCultivation);
			$this->closeSeries($eCultivation['series'], Series::SUCCESS);

			$this->assertRefused('Task::todo.closed', self::REFUSED, $this->postTodo($path, $eTask, $input), $case);
			$this->assertEquals($this->getDone(), $this->read($eTask), $case.' laisse l\'intervention faite');

			$this->reopen($eCultivation['series']);

			$thrown = $this->postTodo($path, $eTask, $input);
			$this->assertEquals($this->getTodo(), $this->read($eTask), $case.', la série rouverte : '.$this->describeThrown($thrown));

		}

	}

	/** La case de la grille reçoit le refus dans sa réponse, qui la rend cochée. */
	public function testGrid(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries());
		$eTask = $this->createTaskDone($eCultivation);
		$this->closeSeries($eCultivation['series']);

		$data = new \stdClass();
		$thrown = $this->postTodo('planning/taskWeek:doTodo', $eTask, ['view' => \structure\Member::GRID], $data);

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));
		$this->assertFails('Task::todo.closed', self::REFUSED, $data->fw ?? NULL, 'la réponse porte le refus');
		$this->assertTrue(($data->eTask ?? new Task())->notEmpty() and $data->eTask->isDone(), 'la case se rend cochée');
		$this->assertEquals($this->getDone(), $this->read($eTask), 'l\'intervention reste faite');

	}

	/** Une seule intervention d'une série clôturée, et la sélection entière reste faite. Une intervention hors série n'est pas concernée. */
	public function testSelection(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(self::SELECTIONS as $path) {

			$eTaskOpen = $this->createTaskDone($this->createCultivation($this->createSeries()));

			$eCultivationClosed = $this->createCultivation($this->createSeries());
			$eTaskClosed = $this->createTaskDone($eCultivationClosed);
			$this->closeSeries($eCultivationClosed['series'], Series::CANCELED);

			$eTaskOut = $this->createTaskOutOfSeries();
			// Sans le Lib : le témoin hors série est posé fait tel quel, la coche n'étant pas ce que le cas éprouve.
			Task::model()->update($eTaskOut, ['status' => Task::DONE, 'doneWeek' => \Clock::week(), 'doneDate' => \Clock::date()]);

			$this->assertRefused('Task::todo.closedSelection', self::SELECTION, $this->postSelection($path, [], $eTaskOpen, $eTaskOut, $eTaskClosed), $path);
			$this->assertEquals([$this->getDone(), $this->getDone(), $this->getDone()], array_map($this->read(...), [$eTaskOpen, $eTaskOut, $eTaskClosed]), $path.' ne remet rien à faire');

			$this->assertRefused('Task::todo.closed', self::REFUSED, $this->postSelection($path, [], $eTaskClosed), $path.', une intervention seule');

			$thrown = $this->postSelection($path, [], $eTaskOpen, $eTaskOut);
			$this->assertEquals([$this->getTodo(), $this->getTodo(), $this->getDone()], array_map($this->read(...), [$eTaskOpen, $eTaskOut, $eTaskClosed]), $path.', sans l\'intervention refusée : '.$this->describeThrown($thrown));

		}

	}

	/** La barre de la page d'une série, d'où part aussi le geste. */
	public function testSeriesPage(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries());
		$eTask = $this->createTaskDone($eCultivation);
		$this->closeSeries($eCultivation['series']);

		$input = ['origin' => 'serie', 'series' => (string)$eCultivation['series']['id']];

		$this->assertRefused('Task::todo.closed', self::REFUSED, $this->postSelection('series/task:doUpdateTodoCollection', $input, $eTask), 'la page de la série');
		$this->assertEquals($this->getDone(), $this->read($eTask), 'l\'intervention reste faite');

	}

	/** Planifier ne donne pas le droit de rouvrir une série : le refus est le même, sans le proposer. */
	public function testPlanningWithoutManaging(): void {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.planning@example.org')
			->get();

		$eRole = \structure\Role::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereAdmin(FALSE)
			->wherePlanning(\structure\Role::FULL)
			->whereFqn(NULL)
			->get();

		if($this->requireDecor() === FALSE or $this->assertDecorPresent($eUser->notEmpty() and $eRole->notEmpty(), 'Bruno et un rôle qui planifie sans gérer') === FALSE) {
			return;
		}

		$tasks = [];

		foreach([1, 2] as $position) {

			$eCultivation = $this->createCultivation($this->createSeries());
			$tasks[] = $this->createTaskDone($eCultivation);
			$this->closeSeries($eCultivation['series']);

		}

		// Sans build() : le cas ne veut que le rôle, que la transaction du cas rend.
		\structure\Member::model()
			->whereStructure($this->eStructure)
			->whereUser($eUser)
			->update(['role' => $eRole]);

		$eUserBefore = \user\ConnectionLib::getOnline();
		$this->connect($eUser);

		try {

			$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

			$this->assertEquals([TRUE, FALSE], [$eStructure->canPlanning(), $eStructure->canManage()], 'prémisse : la personne planifie sans gérer');

			$this->assertRefused('Task::todo.closed', self::REFUSED_PLANNING, $this->postSelection(self::SELECTIONS[0], [], $tasks[0]), 'une intervention');
			$this->assertRefused('Task::todo.closedSelection', self::SELECTION_PLANNING, $this->postSelection(self::SELECTIONS[0], [], ...$tasks), 'une sélection');

		} finally {
			$this->connect($eUserBefore);
		}

		$this->assertEquals([$this->getDone(), $this->getDone()], array_map($this->read(...), $tasks), 'rien n\'est remis à faire');

	}

	/** La série clôturée après la lecture de la page : le Lib juge l'état de la base, pas celui qu'on lui passe. */
	public function testClosedSinceRead(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries());
		$eTask = $this->createTaskDone($eCultivation);
		$eTaskRead = TaskLib::getById($eTask['id']);

		$this->closeSeries($eCultivation['series']);

		$this->assertTrue($eTaskRead->acceptTodo(), 'prémisse : la page a lu la série ouverte');

		$thrown = NULL;

		try {
			TaskLib::updateTodoCollection(new \Collection([$eTaskRead]));
		} catch(\FailAction $e) {
			$thrown = $e;
		}

		$this->assertFails('Task::todo.closed', self::REFUSED, $thrown?->getFailWatch(), 'le Lib refuse');
		$this->assertEquals($this->getDone(), $this->read($eTask), 'l\'intervention reste faite');

	}

	/** La personne en ligne, comme la pose une connexion : le membre en cache est celui de la précédente. */
	private function connect(\user\User $eUser): void {

		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();

	}

}
?>

<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Fait », « Planifier » et « Décaler » suivent la règle du formulaire (`Task::acceptSeason()`, décidé le 2026-12-25) :
 * une série n'admet que des interventions de l'année de sa saison, de la précédente ou de la suivante. Une série de
 * carottes de 2024 recevait par ces gestes un binage en décembre 2026.
 *
 * Chaque route est rejouée. Un refus nomme la série, et une seule intervention refusée laisse toute la sélection comme
 * elle est. Une intervention déjà hors règle se décale vers sa saison, en plusieurs fois au besoin. Une série entière
 * glissée au plan de culture suit la même règle (décidé le 2026-12-26).
 *
 * La saison du décor est celle d'il y a deux ans : l'année en cours n'y est plus admise, et l'est dans une série de l'an
 * dernier. « Décaler » par l'API est dans `TaskBatchApi`.
 *
 * Lancement : dev/test package=series file=SelectionSeason
 */
class SelectionSeasonTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	private const array DONE_SELECTION = ['series/task:doUpdateDoneCollection', 'planning/taskWeek:doBatchDone', 'planning/taskDay:doBatchDone'];

	private const array INCREMENT_SELECTION = ['series/task:doIncrementPlannedCollection', 'planning/taskWeek:doBatchIncrement', 'planning/taskDay:doBatchIncrement'];

	private const array PLANNED_SELECTION = [
		['series/task:doUpdatePlannedCollection', 'plannedWeek'],
		['planning/taskWeek:doBatchPlannedWeek', 'plannedWeek'],
		['planning/taskWeek:doBatchPlannedDate', 'plannedDate'],
		['planning/taskDay:doBatchPlannedWeek', 'plannedWeek'],
		['planning/taskDay:doBatchPlannedDate', 'plannedDate'],
	];

	private const string ADVICE = ' Cochez-les une par une dans la page de leur série, elles seront faites à leur semaine prévue.';

	private int $season;

	public function setUp(): void {

		$this->season = (int)date('Y') - 2;

		parent::setUp();

		// Loin du nouvel an, où l'année des semaines n'est pas celle du calendrier
		$this->setClock(($this->season + 2).'-06-17 10:00:00');

	}

	protected function getSeason(): int {
		return $this->season;
	}

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION));
	}

	/** Une semaine d'une année comptée depuis la saison. */
	private function week(int $year, int $week): string {
		return ($this->season + $year).'-W'.sprintf('%02d', $week);
	}

	private function lastWeek(int $year): string {
		return toWeek($this->week($year + 1, 1).' -1 WEEK');
	}

	/** Une intervention à faire en semaine `$week`, seule dans une série dont la saison suit de `$later` ans celle du décor. */
	private function createTaskPlanned(?string $week, string $name = 'Carottes', int $later = 0, string $actionFqn = ACTION_PLANTATION): Task {

		$this->season += $later;

		$eTask = $this->createTask($this->createCultivation($this->createSeries($name)), $actionFqn, week: $week);

		$this->season -= $later;

		return $eTask;

	}

	/** L'état et la semaine de chaque intervention, prévue ou faite. */
	private function read(Task ...$tasks): array {

		return array_map(function(Task $eTask): array {

			$eTaskRead = Task::model()
				->select(['status', 'plannedWeek', 'doneWeek'])
				->whereId($eTask)
				->get();

			return [$eTaskRead['status'], ($eTaskRead['status'] === Task::DONE) ? $eTaskRead['doneWeek'] : $eTaskRead['plannedWeek']];

		}, $tasks);

	}

	private function postSelection(string $path, array $input, Task ...$tasks): \Throwable {

		$structure = str_starts_with($path, 'series/') ?
			['structure' => (string)$this->eStructure['id']] :
			['id' => (string)$this->eStructure['id'], 'week' => \Clock::week()];

		return $this->replayPost($path, $structure + [
			'ids' => array_map(fn(Task $eTask) => (string)$eTask['id'], $tasks)
		] + $input);

	}

	/** La coche d'une carte, d'une ligne ou d'une case, dans la semaine en cours. */
	private function postDone(string $path, Task $eTask, array $input = [], \stdClass $data = new \stdClass()): \Throwable {

		return $this->replayPage($path, NULL, 'POST', \user\ConnectionLib::getOnline(), [
			'id' => (string)$this->eStructure['id'],
			'week' => \Clock::week(),
			'task' => (string)$eTask['id']
		] + $input, data: $data);

	}

	private function postIncrement(Task $eTask, int $increment, string $mode = 'only'): \Throwable {

		return $this->replayPost('series/task:doIncrementPlanned', [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eTask['id'],
			'increment' => (string)$increment,
			'mode' => $mode
		]);

	}

	private function getMessage(string $name = 'Carottes', int $later = 0): string {

		$season = $this->season + $later;

		return 'Les interventions de la série « '.$name.' » doivent avoir lieu en '.($season - 1).', '.$season.' ou '.($season + 1).'.';

	}

	private function getMessageSelection(string $name = 'Carottes'): string {
		return $this->getMessage($name).' Aucune intervention n\'a changé.';
	}

	private function assertRefused(string $code, string $message, \Throwable $thrown, string $label): void {
		$this->assertFails($code, $message, ($thrown instanceof \FailAction) ? $thrown->getFailWatch() : NULL, $label.' : '.$this->describeThrown($thrown));
	}

	private function assertFails(string $code, string $message, ?\FailWatch $fw, string $label): void {

		$fails = ($fw === NULL) ? [] : $fw->format();

		$this->assertEquals([[$code, $message]], array_map(fn(array $fail) => [$fail[0], $fail[1]], $fails), $label);

	}

	private function assertAccepted(\Throwable $thrown, string $label): void {
		$this->assertFalse($thrown instanceof \FailAction or $thrown instanceof \NotAction or ($thrown instanceof \Action) === FALSE, $label.' : '.$this->describeThrown($thrown));
	}

	/** Cochée cette semaine, une intervention est refusée dans la série d'il y a deux ans et passe dans celle de l'an dernier. */
	public function testDone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$cases = [
			'la carte de la Semaine' => ['planning/taskWeek:doDone', []],
			'la feuille de la Pépinière' => ['planning/taskWeek:doDone', ['origin' => 'nursery']],
			'la carte du Jour' => ['planning/taskDay:doDone', []],
			'la ligne de l\'Année' => ['planning/taskYear:doDone', ['current' => \Clock::week()]],
			'la ligne du Temps de travail' => ['planning/timeDay:doDone', []],
			'la ligne de l\'accueil' => ['series/dashboard:doDone', []],
		];

		foreach($cases as $case => [$path, $input]) {

			$eTaskRefused = $this->createTaskPlanned($this->week(1, 30));
			$eTaskAccepted = $this->createTaskPlanned($this->week(1, 30), later: 1);

			$this->assertRefused('Task::done.season', $this->getMessage().self::ADVICE, $this->postDone($path, $eTaskRefused, $input), $case);
			$this->assertEquals([[Task::TODO, $this->week(1, 30)]], $this->read($eTaskRefused), $case.' laisse l\'intervention à faire');

			$this->assertAccepted($this->postDone($path, $eTaskAccepted, $input), $case.', une série de l\'an dernier');
			$this->assertEquals([[Task::DONE, \Clock::week()]], $this->read($eTaskAccepted), $case.' coche la série de l\'an dernier');

		}

	}

	/** La case de la grille reçoit le refus dans sa réponse. */
	public function testDoneGrid(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskPlanned($this->week(1, 30));
		$data = new \stdClass();

		$thrown = $this->postDone('planning/taskWeek:doDone', $eTask, ['view' => \structure\Member::GRID], $data);

		$this->assertTrue($thrown instanceof \ViewAction, $this->describeThrown($thrown));
		$this->assertFails('Task::done.season', $this->getMessage().self::ADVICE, $data->fw ?? NULL, 'la réponse porte le refus');
		$this->assertEquals([[Task::TODO, $this->week(1, 30)]], $this->read($eTask), 'l\'intervention reste à faire');

	}

	/** Une seule intervention refusée, et la sélection entière reste à faire. */
	public function testDoneSelection(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		// La page d'une série poste une semaine vide pour la semaine en cours
		$input = ['doneWeek' => ''];

		foreach(self::DONE_SELECTION as $path) {

			$eTaskRefused = $this->createTaskPlanned($this->week(1, 30));
			$eTaskAccepted = $this->createTaskPlanned($this->week(1, 30), 'Navets', later: 1);

			$this->assertRefused('Task::done.season', $this->getMessageSelection().self::ADVICE, $this->postSelection($path, $input, $eTaskAccepted, $eTaskRefused), $path);
			$this->assertEquals([[Task::TODO, $this->week(1, 30)], [Task::TODO, $this->week(1, 30)]], $this->read($eTaskAccepted, $eTaskRefused), $path.' ne coche rien');

			$this->assertRefused('Task::done.season', $this->getMessage().self::ADVICE, $this->postSelection($path, $input, $eTaskRefused), $path.', une intervention seule');

			$this->assertAccepted($this->postSelection($path, $input, $eTaskAccepted), $path.', sans l\'intervention refusée');
			$this->assertEquals([[Task::DONE, \Clock::week()], [Task::TODO, $this->week(1, 30)]], $this->read($eTaskAccepted, $eTaskRefused), $path.' coche l\'autre série');

		}

	}

	/** Une coche se date du plus tard de la semaine choisie, de la semaine prévue et du temps passé, et se juge à cette date. */
	public function testDoneWeekDeduced(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$done = ['doneWeek' => $this->week(1, 30)];

		$eTaskTime = $this->createTaskPlanned($this->week(1, 20));
		$this->createTimesheet($eTaskTime, 1.0);

		$this->assertRefused('Task::done.season', $this->getMessage(), $this->postSelection('series/task:doUpdateDoneCollection', $done, $eTaskTime), 'du temps passé cette semaine');

		$eTaskLate = $this->createTaskPlanned($this->week(2, 10));

		$this->assertRefused('Task::done.season', $this->getMessage(), $this->postSelection('series/task:doUpdateDoneCollection', $done, $eTaskLate), 'prévue cette année');
		$this->assertEquals([[Task::TODO, $this->week(1, 20)], [Task::TODO, $this->week(2, 10)]], $this->read($eTaskTime, $eTaskLate), 'rien n\'est coché');

		// Le jour choisi l'emporte sur la semaine prévue
		$this->assertAccepted($this->postSelection('series/task:doUpdateDoneCollection', $done + ['doneDate' => week_date_starts($this->week(1, 30))], $eTaskLate), 'un jour choisi');
		$this->assertEquals([[Task::DONE, $this->week(1, 30)]], $this->read($eTaskLate), 'faite au jour choisi');

		$eTask = $this->createTaskPlanned($this->week(1, 20));

		$this->assertAccepted($this->postSelection('series/task:doUpdateDoneCollection', $done, $eTask), 'une semaine admise');
		$this->assertEquals([[Task::DONE, $this->week(1, 30)]], $this->read($eTask), 'faite à la semaine choisie');

	}

	/**
	 * Le refus de « Fait » renvoie à la page de la série, dont la coche fait l'intervention à sa semaine prévue. Il n'y renvoie
	 * pas quand cette coche ne ferait pas chaque intervention refusée à la sienne.
	 */
	public function testDoneAsPlanned(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$path = 'planning/taskWeek:doBatchDone';

		$cases = [
			'sans semaine prévue' => [NULL, 0],
			'prévue trop tard' => [$this->week(2, 10), 0],
			'prévue trop tôt' => [$this->week(-2, 10), 0],
			'prévue à une semaine à venir de sa saison' => [$this->week(3, 10), 4],
		];

		foreach($cases as $case => [$week, $later]) {
			$this->assertRefused('Task::done.season', $this->getMessage(later: $later), $this->postSelection($path, [], $this->createTaskPlanned($week, later: $later)), $case);
		}

		$eTask = $this->createTaskPlanned($this->week(1, 30));
		$eTaskLate = $this->createTask($eTask['cultivation'], week: $this->week(2, 10));

		$this->assertRefused('Task::done.season', $this->getMessageSelection(), $this->postSelection($path, [], $eTask, $eTaskLate), 'avec une intervention prévue trop tard');
		$this->assertRefused('Task::done.season', $this->getMessage().self::ADVICE, $this->postSelection($path, [], $eTask), 'prévue l\'année après la saison');

		$this->assertAccepted($this->postSelection('series/task:doUpdateDoneCollection', ['doneWeek' => $this->week(1, 30)], $eTask), 'la coche de la page de la série');
		$this->assertEquals([[Task::DONE, $this->week(1, 30)]], $this->read($eTask), 'faite à sa semaine prévue');

	}

	/** L'API juge aussi la semaine qu'elle écrit, plus tardive que celle du corps quand l'intervention est prévue après. */
	public function testDoneApi(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$send = fn(Task $eTask) => $this->callApi('PATCH', 'task/{id}/done', body: ['done' => ['week' => $this->week(1, 20)]], get: ['id' => $eTask['id']]);

		$eTaskRefused = $this->createTaskPlanned($this->week(2, 10));
		$eTaskAccepted = $this->createTaskPlanned($this->week(1, 30));

		$response = $send($eTaskRefused);

		$this->assertEquals(400, $response['status'], json_encode($response['body']));
		$this->assertEquals([['Task::done.season', 'L\'intervention '.$eTaskRefused['id'].' doit avoir lieu en '.($this->season - 1).', '.$this->season.' ou '.($this->season + 1).'.']], array_map(fn(array $error) => [$error['code'] ?? NULL, $error['message'] ?? NULL], (array)$response['body']), 'prévue cette année');
		$this->assertEquals([[Task::TODO, $this->week(2, 10)]], $this->read($eTaskRefused), 'elle reste à faire');

		$response = $send($eTaskAccepted);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([[Task::DONE, $this->week(1, 30)]], $this->read($eTaskAccepted), 'faite à sa semaine prévue');

	}

	/** Un traitement hors saison se refuse sans demander son produit, sa dose ni sa surface. */
	public function testDoneTreatment(): void {

		if($this->requireDecor() === FALSE or $this->requireAction(ACTION_TRAITEMENT) === FALSE) {
			return;
		}

		$eTaskRefused = $this->createTaskPlanned($this->week(1, 30), actionFqn: ACTION_TRAITEMENT);
		$eTaskIncomplete = $this->createTaskPlanned($this->week(1, 30), later: 1, actionFqn: ACTION_TRAITEMENT);

		$posts = [
			'la page d\'une série' => fn(Task $eTask) => $this->postSelection('series/task:doUpdateDoneCollection', ['doneWeek' => \Clock::week()], $eTask),
			'la Semaine' => fn(Task $eTask) => $this->postDone('planning/taskWeek:doDone', $eTask),
			'le Jour' => fn(Task $eTask) => $this->postDone('planning/taskDay:doDone', $eTask),
		];

		foreach($posts as $case => $post) {

			$this->assertRefused('Task::done.season', $this->getMessage().self::ADVICE, $post($eTaskRefused), $case);

			$thrown = $post($eTaskIncomplete);

			$this->assertTrue($thrown instanceof \ViewAction, $case.', le panneau du traitement s\'ouvre dans une série de l\'an dernier : '.$this->describeThrown($thrown));

		}

		$this->assertEquals([[Task::TODO, $this->week(1, 30)], [Task::TODO, $this->week(1, 30)]], $this->read($eTaskRefused, $eTaskIncomplete), 'rien n\'est coché');

	}

	/** « Planifier » va du premier jour de l'année d'avant la saison au dernier de l'année d'après. */
	public function testPlanned(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(self::PLANNED_SELECTION as [$path, $property]) {

			$case = $path.' '.$property;
			$post = fn(string $week, bool $end, Task ...$tasks) => $this->postSelection($path, [
				$property => match($property) {
					'plannedWeek' => $week,
					'plannedDate' => $end ? week_date_ends($week) : week_date_starts($week)
				}
			], ...$tasks);

			$eTask = $this->createTaskPlanned($this->week(0, 30));

			$this->assertRefused('Task::planned.season', $this->getMessage(), $post($this->lastWeek(-2), TRUE, $eTask), $case.', la veille');
			$this->assertRefused('Task::planned.season', $this->getMessage(), $post($this->week(2, 1), FALSE, $eTask), $case.', le lendemain');
			$this->assertEquals([[Task::TODO, $this->week(0, 30)]], $this->read($eTask), $case.' ne bouge rien');

			$this->assertAccepted($post($this->week(-1, 1), FALSE, $eTask), $case.', le premier jour');
			$this->assertEquals([[Task::TODO, $this->week(-1, 1)]], $this->read($eTask), $case.', le premier jour');
			$this->assertAccepted($post($this->lastWeek(1), TRUE, $eTask), $case.', le dernier jour');
			$this->assertEquals([[Task::TODO, $this->lastWeek(1)]], $this->read($eTask), $case.', le dernier jour');

			$eTaskAccepted = $this->createTaskPlanned($this->week(0, 30), 'Navets', later: 1);

			$this->assertRefused('Task::planned.season', $this->getMessageSelection(), $post($this->week(2, 10), FALSE, $eTaskAccepted, $eTask), $case.', une sélection');
			$this->assertEquals([[Task::TODO, $this->week(0, 30)], [Task::TODO, $this->lastWeek(1)]], $this->read($eTaskAccepted, $eTask), $case.' ne bouge rien de la sélection');

		}

	}

	/** Une intervention déjà hors règle perd sa semaine, ou en reçoit une que sa série admet, d'un seul geste. */
	public function testPlannedOutOfSeason(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskPlanned($this->week(-3, 10));

		$this->assertRefused('Task::planned.season', $this->getMessage(), $this->postSelection('series/task:doUpdatePlannedCollection', ['plannedWeek' => $this->week(-2, 40)], $eTask), 'plus près, mais hors règle');

		$this->assertAccepted($this->postSelection('series/task:doUpdatePlannedCollection', ['plannedWeek' => $this->week(0, 20)], $eTask), 'une semaine de la saison');
		$this->assertEquals([[Task::TODO, $this->week(0, 20)]], $this->read($eTask), 'une semaine de la saison');

		$eTaskWithout = $this->createTaskPlanned($this->week(3, 10));

		$this->assertAccepted($this->postSelection('planning/taskWeek:doBatchPlannedWeek', ['plannedWeek' => ''], $eTaskWithout), 'sans semaine');
		$this->assertEquals([[Task::TODO, NULL]], $this->read($eTaskWithout), 'sans semaine');

	}

	public function testIncrement(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([...self::INCREMENT_SELECTION, 'series/task:doIncrementPlanned'] as $path) {

			$post = fn(int $increment, Task $eTask) => ($path === 'series/task:doIncrementPlanned') ?
				$this->postIncrement($eTask, $increment) :
				$this->postSelection($path, ['increment' => (string)$increment], $eTask);

			$eTaskLast = $this->createTaskPlanned($this->lastWeek(1));
			$eTaskFirst = $this->createTaskPlanned($this->week(-1, 1));

			$this->assertRefused('Task::planned.season', $this->getMessage(), $post(1, $eTaskLast), $path.', plus tard');
			$this->assertRefused('Task::planned.season', $this->getMessage(), $post(-1, $eTaskFirst), $path.', plus tôt');
			$this->assertEquals([[Task::TODO, $this->lastWeek(1)], [Task::TODO, $this->week(-1, 1)]], $this->read($eTaskLast, $eTaskFirst), $path.' ne bouge rien');

			$this->assertAccepted($post(-1, $eTaskLast), $path.', vers la saison');
			$this->assertAccepted($post(1, $eTaskLast), $path.', la dernière semaine');
			$this->assertAccepted($post(1, $eTaskFirst), $path.', vers la saison');
			$this->assertEquals([[Task::TODO, $this->lastWeek(1)], [Task::TODO, $this->week(-1, 2)]], $this->read($eTaskLast, $eTaskFirst), $path.' décale');

		}

	}

	public function testIncrementSelection(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(self::INCREMENT_SELECTION as $path) {

			$eTaskRefused = $this->createTaskPlanned($this->lastWeek(1));
			$eTaskAccepted = $this->createTaskPlanned($this->lastWeek(1), 'Navets', later: 1);

			$this->assertRefused('Task::planned.season', $this->getMessageSelection(), $this->postSelection($path, ['increment' => '1'], $eTaskAccepted, $eTaskRefused), $path);
			$this->assertEquals([[Task::TODO, $this->lastWeek(1)], [Task::TODO, $this->lastWeek(1)]], $this->read($eTaskAccepted, $eTaskRefused), $path.' ne bouge rien');

			$this->assertAccepted($this->postSelection($path, ['increment' => '1'], $eTaskAccepted), $path.', sans l\'intervention refusée');
			$this->assertEquals([[Task::TODO, $this->week(2, 1)], [Task::TODO, $this->lastWeek(1)]], $this->read($eTaskAccepted, $eTaskRefused), $path.' décale l\'autre série');

		}

	}

	/** Une intervention prévue des années trop tôt ou trop tard revient par « Décaler », qui refuse de l'éloigner encore. */
	public function testIncrementComesBack(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$cases = [
			'trop tôt' => [$this->week(-4, 10), 26],
			'trop tard' => [$this->week(4, 10), -26],
		];

		foreach($cases as $case => [$week, $increment]) {

			$eTask = $this->createTaskPlanned($week);

			$this->assertRefused('Task::planned.season', $this->getMessage(), $this->postSelection('planning/taskWeek:doBatchIncrement', ['increment' => ($increment > 0) ? '-1' : '1'], $eTask), $case.', plus loin encore');
			$this->assertEquals([[Task::TODO, $week]], $this->read($eTask), $case.', plus loin encore');

			$gestures = 0;

			while($gestures < 10 and abs(week_year($week) - $this->season) > 1) {

				$gestures++;
				$week = toWeek($week.' '.sprintf('%+d', $increment).' WEEK');

				$this->assertAccepted($this->postSelection('planning/taskWeek:doBatchIncrement', ['increment' => (string)$increment], $eTask), $case.', décalage '.$gestures);
				$this->assertEquals([[Task::TODO, $week]], $this->read($eTask), $case.', décalage '.$gestures);

			}

			$this->assertTrue($gestures > 1 and $gestures < 10, $case.' : revenue en '.$gestures.' décalages');

		}

	}

	/** Les interventions suivantes et la récolte prévue ne bougent pas quand une seule des suivantes sortirait de la saison. */
	public function testIncrementFollowing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries('Carottes'));
		$eTask = $this->createTask($eCultivation, week: $this->week(1, 40));
		$eTaskFollowing = $this->createTask($eCultivation, week: $this->lastWeek(1));

		$harvest = strtotime(week_date_starts($this->week(1, 45)));
		CultivationLib::updateHarvestPeriodExpected($eCultivation, $harvest, $harvest);

		$getHarvest = fn() => Cultivation::model()->select('harvestWeeksExpected')->whereId($eCultivation)->get()['harvestWeeksExpected'];

		$this->assertEquals([$this->week(1, 45)], $getHarvest(), 'le décor porte sa récolte prévue');

		$this->assertRefused('Task::planned.season', $this->getMessageSelection(), $this->postIncrement($eTask, 1, 'following'), 'la suivante sortirait de la saison');
		$this->assertEquals([[Task::TODO, $this->week(1, 40)], [Task::TODO, $this->lastWeek(1)]], $this->read($eTask, $eTaskFollowing), 'aucune ne bouge');
		$this->assertEquals([$this->week(1, 45)], $getHarvest(), 'la récolte prévue ne bouge pas');

		$this->assertAccepted($this->postIncrement($eTask, -1, 'following'), 'vers la saison');
		$this->assertEquals([[Task::TODO, $this->week(1, 39)], [Task::TODO, toWeek($this->lastWeek(1).' -1 WEEK')]], $this->read($eTask, $eTaskFollowing), 'les deux bougent');
		$this->assertEquals([$this->week(1, 44)], $getHarvest(), 'la récolte prévue suit');

	}

	/** Des séries entières glissées au plan de culture. */
	private function postSeries(int $increment, Series ...$series): \Throwable {

		return $this->replayPost('series/series:doIncrementPlannedCollection', [
			'structure' => (string)$this->eStructure['id'],
			'ids' => array_map(fn(Series $eSeries) => (string)$eSeries['id'], $series),
			'increment' => (string)$increment
		]);

	}

	/** Une série dont une intervention à faire sortirait de la saison garde toutes ses semaines, récolte prévue comprise. */
	public function testIncrementSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation($this->createSeries('Carottes'));
		$eTask = $this->createTask($eCultivation, week: $this->week(1, 20));
		$eTaskLate = $this->createTask($eCultivation, week: $this->lastWeek(1));

		$harvest = strtotime(week_date_starts($this->week(1, 45)));
		CultivationLib::updateHarvestPeriodExpected($eCultivation, $harvest, $harvest);

		$getHarvest = fn() => Cultivation::model()->select('harvestWeeksExpected')->whereId($eCultivation)->get()['harvestWeeksExpected'];

		$eTaskOther = $this->createTaskPlanned($this->week(1, 20), 'Navets');

		$weeks = [[Task::TODO, $this->week(1, 20)], [Task::TODO, $this->lastWeek(1)], [Task::TODO, $this->week(1, 20)]];

		$this->assertEquals([$this->week(1, 45)], $getHarvest(), 'le décor porte sa récolte prévue');

		$this->assertRefused('Task::planned.season', $this->getMessageSelection(), $this->postSeries(1, $eCultivation['series']), 'une série');
		$this->assertRefused('Task::planned.season', $this->getMessageSelection(), $this->postSeries(1, $eTaskOther['series'], $eCultivation['series']), 'une sélection de séries');
		$this->assertEquals($weeks, $this->read($eTask, $eTaskLate, $eTaskOther), 'aucune intervention ne bouge');
		$this->assertEquals([$this->week(1, 45)], $getHarvest(), 'la récolte prévue ne bouge pas');

		$this->assertAccepted($this->postSeries(1, $eTaskOther['series']), 'la série qui reste dans sa saison');
		$this->assertAccepted($this->postSeries(-1, $eCultivation['series']), 'moins loin');
		$this->assertEquals([
			[Task::TODO, $this->week(1, 19)],
			[Task::TODO, toWeek($this->lastWeek(1).' -1 WEEK')],
			[Task::TODO, $this->week(1, 21)]
		], $this->read($eTask, $eTaskLate, $eTaskOther), 'les interventions bougent');
		$this->assertEquals([$this->week(1, 44)], $getHarvest(), 'la récolte prévue suit');

	}

	/** Une série déjà hors de sa saison y revient en plusieurs glissés, dans les deux sens, et ne s'en éloigne pas. */
	public function testIncrementSeriesTowardsSeason(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		// Le second glissé la fait entrer dans l'année qui suit la saison, ou dans celle qui la précède
		$cases = [];

		foreach([[$this->week(2, 15), 1], [$this->week(-2, 40), -1]] as [$week, $away]) {

			$eCultivation = $this->createCultivation($this->createSeries('Carottes'));

			// Une intervention faite ne suit pas la série : sa semaine ne se juge pas
			$cases[] = [$week, $away, $eCultivation, $this->createTask($eCultivation, week: $week), $this->createTask($eCultivation, status: Task::DONE, week: $week)];

		}

		// Un décalage refusé annule sa transaction, après quoi le décor ne se pose plus : les deux séries y sont déjà
		foreach($cases as [$week, $away, $eCultivation, $eTask, $eTaskDone]) {

			$this->assertRefused('Task::planned.season', $this->getMessage(), $this->postSeries($away, $eCultivation['series']), $week.', plus loin de la saison');

			foreach([1, 2] as $gesture) {

				$weekNew = toWeek($week.' '.sprintf('%+d', -$away * 10 * $gesture).' WEEK');

				$this->assertAccepted($this->postSeries(-$away * 10, $eCultivation['series']), $week.', glissé '.$gesture);
				$this->assertEquals([[Task::TODO, $weekNew], [Task::DONE, $week]], $this->read($eTask, $eTaskDone), $week.', glissé '.$gesture);

			}

		}

	}

	/** Une carte glissée à droite va à la semaine prochaine, ou reste à sa semaine quand elle est plus tardive. */
	public function testPostpone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$weekNext = toWeek(\Clock::week().' +1 WEEK');
		$post = fn(Task ...$tasks) => $this->postSelection('planning/taskWeek:doBatchPostpone', [], ...$tasks);

		$eTaskRefused = $this->createTaskPlanned($this->week(1, 30));
		$eTaskEarly = $this->createTaskPlanned($this->week(-3, 30));
		$eTaskAccepted = $this->createTaskPlanned($this->week(1, 30), 'Navets', later: 1);
		$eTaskLater = $this->createTaskPlanned($this->week(2, 40));

		$this->assertRefused('Task::planned.season', $this->getMessage(), $post($eTaskRefused), 'une série d\'il y a deux ans');
		$this->assertRefused('Task::planned.season', $this->getMessage(), $post($eTaskEarly), 'prévue trop tôt, elle dépasserait la saison');
		$this->assertRefused('Task::planned.season', $this->getMessageSelection(), $post($eTaskAccepted, $eTaskRefused), 'une sélection');
		$this->assertEquals([[Task::TODO, $this->week(1, 30)], [Task::TODO, $this->week(-3, 30)], [Task::TODO, $this->week(1, 30)]], $this->read($eTaskRefused, $eTaskEarly, $eTaskAccepted), 'rien ne bouge');

		$this->assertAccepted($post($eTaskAccepted, $eTaskLater), 'ce qui reste à sa semaine n\'est pas jugé');
		$this->assertEquals([[Task::TODO, $weekNext], [Task::TODO, $this->week(2, 40)]], $this->read($eTaskAccepted, $eTaskLater), 'à la semaine prochaine');

	}

	/** Une intervention sans série n'a pas de saison à suivre, même à côté d'une intervention de série. */
	public function testOutOfSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskOutOfSeries();
		$eTaskSeries = $this->createTaskPlanned($this->week(0, 30));

		$this->assertAccepted($this->postSelection('series/task:doUpdatePlannedCollection', ['plannedWeek' => $this->week(1, 30)], $eTask, $eTaskSeries), 'planifiées ensemble');
		$this->assertAccepted($this->postSelection('series/task:doIncrementPlannedCollection', ['increment' => '20'], $eTask, $eTaskSeries), 'décalées ensemble');
		$this->assertEquals([[Task::TODO, $this->week(1, 50)], [Task::TODO, $this->week(1, 50)]], $this->read($eTask, $eTaskSeries), 'les deux sont décalées');

		$this->assertAccepted($this->postSelection('series/task:doIncrementPlannedCollection', ['increment' => '20'], $eTask), 'décalée seule');
		$this->assertAccepted($this->postDone('planning/taskWeek:doDone', $eTask), 'cochée');
		$this->assertEquals([[Task::DONE, \Clock::week()]], $this->read($eTask), 'faite cette semaine');

	}

	/** Le refus d'une sélection nomme trois séries au plus, chacune une fois, et compte les autres. */
	public function testMessages(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tasks = array_map(fn(string $name) => $this->createTaskPlanned($this->week(1, 30), $name), ['Carottes', '<b>Ail</b>', 'Navets', 'Radis', 'Fèves']);

		$eTaskSecond = $this->createTask($tasks[0]['cultivation'], week: $this->week(1, 31));

		$end = ' doivent avoir lieu pendant l\'année de la saison de leur série, l\'année précédente ou l\'année suivante. Aucune intervention n\'a changé.';

		$cases = [
			'deux interventions d\'une série' => [[$tasks[0], $eTaskSecond], $this->getMessageSelection()],
			'un nom qui porte du HTML' => [[$tasks[1]], $this->getMessage('&lt;b&gt;Ail&lt;/b&gt;')],
			'deux séries' => [[$tasks[0], $tasks[1], $eTaskSecond], 'Les interventions des séries « Carottes » et « &lt;b&gt;Ail&lt;/b&gt; »'.$end],
			'trois séries' => [array_slice($tasks, 0, 3), 'Les interventions des séries « Carottes », « &lt;b&gt;Ail&lt;/b&gt; » et « Navets »'.$end],
			'quatre séries' => [array_slice($tasks, 0, 4), 'Les interventions des séries « Carottes », « &lt;b&gt;Ail&lt;/b&gt; », « Navets » et 1 autre'.$end],
			'cinq séries' => [$tasks, 'Les interventions des séries « Carottes », « &lt;b&gt;Ail&lt;/b&gt; », « Navets » et 2 autres'.$end],
		];

		foreach($cases as $case => [$tasksSelected, $message]) {
			$this->assertRefused('Task::done.season', $message.self::ADVICE, $this->postSelection('planning/taskWeek:doBatchDone', [], ...$tasksSelected), $case);
		}

	}

}
?>

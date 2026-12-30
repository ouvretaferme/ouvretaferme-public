<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Une quantité récoltée tombe un jour où son intervention pourrait être faite : l'année de la saison de sa série, la
 * précédente ou la suivante, ou hors série à moins de cinq ans d'aujourd'hui (décidé le 2026-12-25). L'API acceptait une
 * récolte du 1er juin de l'an 1.
 *
 * La règle est jouée aux gestes qui datent une récolte : l'API, par laquelle passe l'assistant, « Récolter » sur une
 * sélection, la fiche d'une intervention, et la carte de la semaine, dont l'écriture sert aussi l'écran des récoltes. Un
 * retrait reste permis sur tous les jours, pour corriger une récolte déjà saisie. Il se partage comme l'ajout : la même
 * quantité retirée d'une sélection rend à chaque intervention la part qu'elle avait reçue.
 *
 * Un jour ou une unité qui n'est pas un texte se refuse par l'API comme une valeur illisible, sans avertissement PHP.
 *
 * Lancement : dev/test package=series file=HarvestDaySeason
 */
class HarvestDaySeasonTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	/** De combien d'années la saison du décor précède celle d'aujourd'hui. */
	private int $yearsAgo;

	/** Trois ans avant aujourd'hui, les quatre bords de la règle sont passés : aucun n'est refusé comme un jour à venir. */
	public function setUp(): void {

		$this->yearsAgo = 3;

		parent::setUp();

	}

	protected function getSeason(): int {
		return (int)date('Y') - $this->yearsAgo;
	}

	/** Le premier jour d'une année de semaines, comptée depuis la saison. */
	private function getFirstDay(int $year): string {
		return week_date_starts(($this->getSeason() + $year).'-W01');
	}

	/** La veille du premier jour d'une année de semaines, comptée depuis la saison. */
	private function getDayBefore(int $year): string {
		return toDate($this->getFirstDay($year).' - 1 day');
	}

	/** Un jour d'été de la saison, que la règle admet. */
	private function getDay(): string {
		return $this->getSeason().'-07-01';
	}

	/** Une récolte faite l'été de la saison, sans quantité encore. */
	private function createTaskOfSeason(): Task {
		return $this->createTaskHarvest($this->createCultivation($this->createSeries()), toWeek($this->getDay()));
	}

	/** Une quantité déjà au journal d'une intervention de la saison, un jour que la règle refuse. */
	private function createRecorded(string $date, float $quantity): Task {

		$eTask = $this->createTaskOfSeason();

		$this->createHarvestRecorded($eTask, $quantity, $date);

		$this->assertEquals([$date => $quantity], $this->getHarvested($eTask), 'le décor porte sa récolte');

		return $eTask;

	}

	/** Ce que l'intervention a récolté, jour par jour. */
	private function getHarvested(Task $eTask): array {

		$eTaskRead = new Task(['id' => $eTask['id']]);

		TaskLib::fillHarvestDates($eTaskRead);
		ksort($eTaskRead['harvestDates']);

		return $eTaskRead['harvestDates'];

	}

	private function patch(Task $eTask, array $body): array {
		return $this->callApi('PATCH', 'task/{id}/harvest', body: $body, get: ['id' => $eTask['id']]);
	}

	/** Un envoi de l'administrateur connecté : un appel de l'API laisse le compte ouvert sous sa clé, ce qu'une page n'est jamais. */
	private function post(string $path, array $input): \Throwable {

		\user\ConnectionLib::setOnline($this->getAdmin());

		return $this->replayPost($path, $input);

	}

	/** Le refus de l'API, seul, avec sa phrase, que le cas écrit en clair quand elle dépend de la série. */
	private function assertApiRefused(string $code, array $response, string $label, ?string $message = NULL): void {

		$message ??= AlertUi::getError($code);

		$this->assertTrue($message !== NULL, $code.' a sa phrase');
		// L'API rend une espace insécable en espace simple
		$this->assertEquals([400, [$code], [str_replace("\u{a0}", ' ', (string)$message)]], [$response['status'], array_column((array)$response['body'], 'code'), array_column((array)$response['body'], 'message')], $label.' : '.json_encode($response['body']));

	}

	private function assertRefused(string $code, \Throwable $thrown, string $label, ?string $message = NULL): void {

		$fails = ($thrown instanceof \FailAction) ? $thrown->getFailWatch()->format() : [];

		$this->assertEquals([$code], array_column($fails, 0), $label.' : '.$this->describeThrown($thrown));

		if($message !== NULL) {
			$this->assertEquals([$message], array_column($fails, 1), $label);
		}

	}

	private function assertAccepted(\Throwable $thrown, string $label): void {
		$this->assertFalse($thrown instanceof \FailAction or $thrown instanceof \NotAction or ($thrown instanceof \Action) === FALSE, $label.' : '.$this->describeThrown($thrown));
	}

	/** « Récolter » sur une sélection, à parts égales. */
	private function postSelection(string $quantity, string $date, Task ...$tasks): \Throwable {

		return $this->post('series/task:doUpdateHarvestCollection', [
			'structure' => (string)$this->eStructure['id'],
			'ids' => array_map(fn(Task $eTask) => (string)$eTask['id'], $tasks),
			'harvestDate' => $date,
			'harvestMore' => $quantity,
			'harvestUnit' => Task::KG,
			'distribution' => 'fair',
		]);

	}

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_RECOLTE));
	}

	/** Les bords de la règle dans une série, au jour près, puis l'an 1 et une année tapée sur deux chiffres. */
	public function testDayFollowsTheSeason(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskOfSeason();

		foreach([$this->getDayBefore(-1), $this->getFirstDay(2), \Clock::date(), '0001-06-01', '0026-06-01'] as $date) {
			$this->assertApiRefused('Task::harvestDates.season', $this->patch($eTask, ['quantity' => 2.0, 'date' => $date]), 'le '.$date);
		}

		$this->assertApiRefused('Task::harvestDates.season', $this->patch($eTask, ['quantity' => 2.0, 'date' => $this->getFirstDay(2), 'unit' => 'x']), 'un jour et une unité refusés, le jour d\'abord');

		$this->assertEquals([], $this->getHarvested($eTask), 'aucun refus n\'a écrit');

		$accepted = [$this->getFirstDay(-1), $this->getDay(), $this->getDayBefore(2)];

		foreach($accepted as $date) {
			$response = $this->patch($eTask, ['quantity' => 2.0, 'date' => $date]);
			$this->assertEquals(200, $response['status'], 'le '.$date.' : '.json_encode($response['body']));
		}

		$this->assertEquals(array_fill_keys($accepted, 2.0), $this->getHarvested($eTask), 'chaque jour admis porte sa quantité');

		// La règle hors série ne s'ajoute pas à celle de la saison
		$this->yearsAgo = 7;
		$eTaskOlder = $this->createTaskOfSeason();

		$response = $this->patch($eTaskOlder, ['quantity' => 2.0, 'date' => $this->getDay()]);
		$this->assertEquals([200, [$this->getDay() => 2.0]], [$response['status'], $this->getHarvested($eTaskOlder)], 'une série d\'il y a sept ans : '.json_encode($response['body']));

	}

	/** Hors série, l'année que la règle des cinq ans laisse encore entrer, et celle d'avant. */
	public function testDayOutOfSeries(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskOutOfSeries(ACTION_RECOLTE);

		$first = week_date_starts($this->getYearBack().'-W01');

		foreach([toDate($first.' - 1 day'), '0001-06-01'] as $date) {
			$this->assertApiRefused('Task::harvestDates.interval', $this->patch($eTask, ['quantity' => 2.0, 'date' => $date, 'unit' => Task::KG]), 'le '.$date);
		}

		$this->assertApiRefused('Task::harvestDates.interval', $this->patch($eTask, ['quantity' => 2.0, 'date' => '0001-06-01', 'unit' => 'x']), 'un jour et une unité refusés, le jour d\'abord');

		$this->assertEquals([], $this->getHarvested($eTask), 'aucun refus n\'a écrit');

		foreach([$first, \Clock::date()] as $date) {
			$response = $this->patch($eTask, ['quantity' => 2.0, 'date' => $date, 'unit' => Task::KG]);
			$this->assertEquals(200, $response['status'], 'le '.$date.' : '.json_encode($response['body']));
		}

		$this->assertEquals([$first => 2.0, \Clock::date() => 2.0], $this->getHarvested($eTask), 'chaque jour admis porte sa quantité');

	}

	/** Une récolte faite d'une pérenne, dans l'état donné, la saison du décor. */
	private function createTaskPerennial(string $status): Task {

		$eSeries = $this->createSeriesPerennial();

		Series::model()->update($eSeries, ['perennialStatus' => $status]);

		return $this->createTaskHarvest($this->createCultivation($eSeries), toWeek($this->getDay()));

	}

	/** Une récolte faite d'une série de l'année, où une quantité s'ajoute aujourd'hui. */
	private function createTaskAdmitted(): Task {

		$yearsAgo = $this->yearsAgo;

		$this->yearsAgo = 0;
		$eTask = $this->createTaskHarvest($this->createCultivation($this->createSeries()));
		$this->yearsAgo = $yearsAgo;

		return $eTask;

	}

	/** Les refus d'une pérenne récoltée trop tard, en clair : la saison de la série, et celle du plan où la continuer. */
	private function getPerennialMessage(string $step, int $season): ?string {

		return match($step) {
			'perennial' => 'Cette série de '.$season.' est trop ancienne pour cette récolte. Elle n\'a pas encore été continuée dans le plan de culture de '.($season + 1).'.',
			'continued' => 'Cette série de '.$season.' est trop ancienne pour cette récolte. Saisissez la récolte dans une saison plus récente.',
			'season' => NULL
		};

	}

	/**
	 * Une pérenne récoltée trop tard se continue d'abord, ou reçoit la récolte dans une saison plus récente quand elle l'est
	 * déjà. Arrêtée, elle n'aura pas d'autre saison, et un jour trop ancien n'y serait pas admis non plus.
	 */
	public function testPerennialTooLate(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$season = $this->getSeason();
		$tooLate = $this->getFirstDay(2);
		$tooEarly = $this->getDayBefore(-1);

		// L'ordre d'une sélection est celui des numéros : ce qui accompagne une pérenne se crée avant elle, et après
		$eTaskAdmittedBefore = $this->createTaskAdmitted();
		$eTaskBefore = $this->createTaskOfSeason();
		$tasks = [];

		foreach([Series::GROWING => 'perennial', Series::CONTINUED => 'continued', Series::FINISHED => 'season'] as $status => $late) {

			$tasks[$status] = $this->createTaskPerennial($status);

			foreach([$tooLate => $late, \Clock::date() => $late, $tooEarly => 'season'] as $date => $step) {

				$response = $this->patch($tasks[$status], ['quantity' => 2.0, 'date' => $date, 'unit' => Task::KG]);

				$this->assertApiRefused('Task::harvestDates.'.$step, $response, $status.', le '.$date, $this->getPerennialMessage($step, $season));

			}

			$this->assertEquals([], $this->getHarvested($tasks[$status]), $status.' : aucun refus n\'a écrit');

			$response = $this->patch($tasks[$status], ['quantity' => 2.0, 'date' => $this->getDayBefore(2), 'unit' => Task::KG]);
			$this->assertEquals(200, $response['status'], $status.', le dernier jour admis : '.json_encode($response['body']));

		}

		// Une sélection ne reçoit un refus de pérenne que si toutes ses séries refusées en sont, et il dit la saison de la première
		$eTaskAfter = $this->createTaskOfSeason();

		$this->yearsAgo++;
		$eTaskOlder = $this->createTaskPerennial(Series::GROWING);

		$eTaskAdmittedAfter = $this->createTaskAdmitted();

		foreach([
			['perennial', $tasks[Series::GROWING], $tasks[Series::CONTINUED]],
			['continued', $tasks[Series::CONTINUED], $eTaskOlder],
			['perennial', $eTaskOlder, $tasks[Series::GROWING]],
			['perennial', $eTaskAdmittedBefore, $tasks[Series::GROWING]],
			['perennial', $tasks[Series::GROWING], $eTaskAdmittedAfter],
			['season', $eTaskBefore, $tasks[Series::GROWING]],
			['season', $tasks[Series::GROWING], $eTaskAfter],
		] as $position => [$step, $eTask, $eTaskOther]) {
			$this->assertRefused('Task::harvestDates.'.$step, $this->postSelection('4', \Clock::date(), $eTask, $eTaskOther), 'sélection '.$position, $this->getPerennialMessage($step, $season));
		}

	}

	/** Une pérenne en retard de deux saisons, continuée de l'une à l'autre : la première que la règle admet reçoit la récolte. */
	public function testPerennialContinued(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		// Les saisons ouvertes du décor commencent plus tard que celle de la série
		\map\ConfigurationLib::updateProperties($this->eStructure, ['seasonFirst' => $this->getSeason()]);
		$this->openSeason((int)date('Y'));

		$eTask = $this->createTaskPerennial(Series::GROWING);
		$eSeriesFirst = $eTask['series'];
		$tasksRefused = [];

		foreach([3, 2] as $yearsAgo) {

			$this->yearsAgo = $yearsAgo;
			$season = $this->getSeason();

			$this->assertRefused('Task::harvestDates.perennial', $this->postSelection('4', \Clock::date(), $eTask), 'la série de '.$season, $this->getPerennialMessage('perennial', $season));

			$this->assertAccepted($this->post('series/series:perennialContinued', ['structure' => (string)$this->eStructure['id'], 'id' => (string)$eTask['series']['id']]), 'la série de '.$season.' continuée');
			$this->assertRefused('Task::harvestDates.continued', $this->postSelection('4', \Clock::date(), $eTask), 'la série de '.$season.', une fois continuée', $this->getPerennialMessage('continued', $season));

			$tasksRefused[] = $eTask;

			$eCultivation = Cultivation::model()
				->select(Cultivation::getSelection())
				->whereSeries('IN', Series::model()->select('id')->wherePerennialFirst($eSeriesFirst)->whereSeason($season + 1)->getCollection())
				->get();

			$eTask = $this->createTaskHarvest($eCultivation, toWeek(($season + 1).'-07-01'));

		}

		$this->assertAccepted($this->postSelection('4', \Clock::date(), $eTask), 'la saison d\'avant aujourd\'hui');
		$this->assertEquals([\Clock::date() => 4.0], $this->getHarvested($eTask), 'elle reçoit la récolte');

		foreach($tasksRefused as $eTaskRefused) {
			$this->assertEquals([], $this->getHarvested($eTaskRefused), 'aucun refus n\'a écrit');
		}

	}

	/** L'année d'il y a cinq ans, dont toutes les semaines sont admises hors série. */
	private function getYearBack(): int {
		return (int)toDate(\Clock::timestamp() - 5 * 365 * 86400);
	}

	/** Une récolte déjà saisie hors de la règle se retire en une ou plusieurs fois, et n'y grossit plus. */
	public function testRemovalIsAllowedOnEveryDay(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$date = $this->getFirstDay(2);
		$eTask = $this->createRecorded($date, 5.0);

		foreach([1.0, 0.0] as $quantity) {
			$this->assertApiRefused('Task::harvestDates.season', $this->patch($eTask, ['quantity' => $quantity, 'date' => $date]), $quantity.' kg de plus');
		}

		$this->assertEquals([$date => 5.0], $this->getHarvested($eTask), 'le refus laisse la récolte telle quelle');

		$response = $this->patch($eTask, ['quantity' => -2.0, 'date' => $date]);
		$this->assertEquals([200, 3.0], [$response['status'], (float)($response['body']['harvest'] ?? NULL)], 'un premier retrait : '.json_encode($response['body']));

		$response = $this->patch($eTask, ['quantity' => -3.0, 'date' => $date]);
		$this->assertEquals([200, 0.0], [$response['status'], (float)($response['body']['harvest'] ?? NULL)], 'le reste : '.json_encode($response['body']));

		$this->assertEquals([], $this->getHarvested($eTask), 'le jour ne porte plus rien');

	}

	/** Un jour qui n'est pas un texte, ou pas une date, reçoit le refus d'une date illisible. */
	public function testDayIsAText(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTask = $this->createTaskOfSeason();

		foreach([['x'], [$this->getDay()], ['date' => $this->getDay()], [], 12, 2.5, TRUE, FALSE, NULL, '', 'x', $this->getSeason().'-02-30'] as $date) {

			$label = 'le jour '.json_encode($date);
			$warnings = \dev\ErrorPhpLib::countErrors();

			$this->assertApiRefused('Task::harvestDates.check', $this->patch($eTask, ['quantity' => 2.0, 'date' => $date]), $label);
			$this->assertEquals($warnings, \dev\ErrorPhpLib::countErrors(), $label.', sans avertissement');

		}

		$this->assertEquals([], $this->getHarvested($eTask), 'aucun refus n\'a écrit');

	}

	/**
	 * Une unité qui n'est pas un texte se refuse comme une unité inconnue, et, une fois celle de l'intervention posée, comme
	 * une autre unité : elle n'est jamais lue comme une unité absente, qui reprendrait celle de l'intervention.
	 */
	public function testUnitIsAText(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTaskWithout = $this->createTaskOfSeason();

		// Hors build() : une récolte sans unité est l'état d'une intervention créée sans culture
		Task::model()->update($eTaskWithout, ['harvestUnit' => NULL]);

		$eTaskWith = $this->createTaskOfSeason();

		foreach([['x'], [Task::KG], [], 12, TRUE, FALSE, 'x'] as $unit) {

			$label = 'l\'unité '.json_encode($unit);
			$warnings = \dev\ErrorPhpLib::countErrors();

			$this->assertApiRefused('Task::harvestUnit.check', $this->patch($eTaskWithout, ['quantity' => 2.0, 'date' => $this->getDay(), 'unit' => $unit]), $label.' sans unité posée');
			$this->assertApiRefused('Task::harvestUnit.locked', $this->patch($eTaskWith, ['quantity' => 2.0, 'date' => $this->getDay(), 'unit' => $unit]), $label.' sur des kilos');
			$this->assertEquals($warnings, \dev\ErrorPhpLib::countErrors(), $label.', sans avertissement');

		}

		$this->assertEquals([[], []], [$this->getHarvested($eTaskWithout), $this->getHarvested($eTaskWith)], 'aucun refus n\'a écrit');

		foreach([$eTaskWithout, $eTaskWith] as $eTask) {
			$response = $this->patch($eTask, ['quantity' => 2.0, 'date' => $this->getDay(), 'unit' => Task::KG]);
			$this->assertEquals([200, Task::KG], [$response['status'], $response['body']['harvestUnit'] ?? NULL], json_encode($response['body']));
		}

	}

	/** « Récolter » sur deux séries : une seule hors de la règle refuse la sélection entière, qu'elle y soit la première ou la dernière. */
	public function testSelectionIsRefusedAsAWhole(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTaskFirst = $this->createTaskOfSeason();

		$this->yearsAgo = 0;
		$eTaskNow = $this->createTaskHarvest($this->createCultivation($this->createSeries()));

		$this->yearsAgo = 3;
		$eTaskLast = $this->createTaskOfSeason();

		foreach([[$eTaskFirst, $eTaskNow], [$eTaskNow, $eTaskLast]] as $tasks) {
			$this->assertRefused('Task::harvestDates.season', $this->postSelection('4', \Clock::date(), ...$tasks), 'la sélection');
		}

		$this->assertEquals([[], [], []], [$this->getHarvested($eTaskFirst), $this->getHarvested($eTaskNow), $this->getHarvested($eTaskLast)], 'aucune n\'a reçu sa part');

		$this->assertAccepted($this->postSelection('4', \Clock::date(), $eTaskNow), 'la série de l\'année seule');
		$this->assertEquals([\Clock::date() => 4.0], $this->getHarvested($eTaskNow), 'elle reçoit la quantité');

	}

	/** Une série d'il y a sept ans et une récolte hors série, le même jour : la série l'admet, l'autre le refuse pour la sélection entière. */
	public function testSelectionJudgesEachRule(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->yearsAgo = 7;

		$tasks = [$this->createTaskOutOfSeries(ACTION_RECOLTE), $this->createTaskOfSeason(), $this->createTaskOutOfSeries(ACTION_RECOLTE)];

		// Une sélection se récolte dans une seule unité, qu'une intervention hors série n'a pas encore
		foreach([$tasks[0], $tasks[2]] as $eTask) {
			Task::model()->update($eTask, ['harvestUnit' => Task::KG]);
		}

		foreach([[$tasks[0], $tasks[1]], [$tasks[1], $tasks[2]]] as $selection) {
			$this->assertRefused('Task::harvestDates.interval', $this->postSelection('4', $this->getDay(), ...$selection), 'la sélection');
		}

		$this->assertEquals([[], [], []], array_map($this->getHarvested(...), $tasks), 'aucune n\'a reçu sa part');

		$this->assertAccepted($this->postSelection('4', $this->getDay(), $tasks[1]), 'la série seule');
		$this->assertEquals([$this->getDay() => 4.0], $this->getHarvested($tasks[1]), 'elle reçoit la quantité');

	}

	/** Un retrait se partage sur une sélection dont les récoltes sont déjà hors de la règle. */
	public function testSelectionRemovesOnEveryDay(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$date = $this->getFirstDay(2);
		$tasks = [$this->createRecorded($date, 5.0), $this->createRecorded($date, 5.0)];

		$this->assertAccepted($this->postSelection('-2', $date, ...$tasks), 'un retrait de 2 kg');
		$this->assertEquals([[$date => 4.0], [$date => 4.0]], array_map($this->getHarvested(...), $tasks), 'chacune en rend la moitié');

	}

	/** Une quantité qui ne se partage pas également, ajoutée à une sélection puis retirée : chacune revient à zéro. */
	public function testRemovalTakesBackWhatWasAdded(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$today = \Clock::date();

		foreach(['0.07' => [0.04, 0.03], '10' => [3.34, 3.33, 3.33]] as $quantity => $parts) {

			$tasks = array_map(fn() => $this->createTaskAdmitted(), $parts);

			$this->assertAccepted($this->postSelection((string)$quantity, $today, ...$tasks), $quantity.' kg de plus');
			$this->assertEquals(array_map(fn(float $part) => [$today => $part], $parts), array_map($this->getHarvested(...), $tasks), 'les parts de '.$quantity.' kg');

			$this->assertAccepted($this->postSelection('-'.$quantity, $today, ...$tasks), $quantity.' kg retirés');
			$this->assertEquals(array_fill(0, count($parts), []), array_map($this->getHarvested(...), $tasks), $quantity.' kg retirés rendent chaque part');

		}

	}

	/** Quelle que soit la clé, un retrait se partage en les parts d'un ajout, au signe près, et leur somme le fait. */
	public function testNegativeDistribution(): void {

		foreach([
			'fair' => [-0.07, [-0.03, -0.02, -0.02]],
			'harvest' => [-10.0, [-1.67, -3.33, -5.0]],
			'area' => [-10.0, [-1.67, -3.33, -5.0]],
			'plant' => [-10.0, [-1.67, -3.33, -5.0]]
		] as $distribution => [$value, $parts]) {

			$cTask = new \Collection(array_map(fn(int $weight) => new Task([
				'harvestByDate' => (float)$weight,
				'distributionArea' => $weight * 10.0,
				'cultivation' => new Cultivation(['id' => $weight, 'density' => 1.0]),
			]), [1, 2, 3]));

			$distributed = [];

			$this->assertTrue(TaskLib::distribute($cTask, $distribution, $value, 2, function(Task $eTask) use(&$distributed) {
				$distributed[] = $eTask['distributed'];
			}), $distribution.' : le retrait se partage');

			$this->assertEquals($parts, array_map(fn(float $part) => round($part, 2), $distributed), $distribution.' : les parts');
			$this->assertEquals($value, round(array_sum($distributed), 2), $distribution.' : la somme');

		}

		// Une part nulle d'un retrait ne s'écrit pas -0
		$distributed = [];

		TaskLib::distribute(new \Collection([new Task(), new Task()]), 'fair', -0.01, 2, function(Task $eTask) use(&$distributed) {
			$distributed[] = (string)$eTask['distributed'];
		});

		$this->assertEquals(['-0.01', '0'], $distributed, 'une part nulle');

	}

	/**
	 * Une récolte s'écrit au centième : un retrait plus petit ne retire rien, et ne laisse pas au journal une ligne à zéro,
	 * à une date que la règle refuserait.
	 */
	public function testRemovalSmallerThanAHundredth(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$date = $this->getFirstDay(2);
		$eTask = $this->createRecorded($date, 5.0);

		foreach([$date, $this->getDay(), '9999-06-01'] as $day) {
			$this->assertApiRefused('Task::harvestMore.missing', $this->patch($eTask, ['quantity' => -0.004, 'date' => $day]), 'par l\'API, le '.$day);
		}

		$this->assertRefused('Task::harvestDates.season', $this->postSelection('-0.004', $date, $eTask), 'sur une sélection');
		$this->assertRefused('Task::harvestDates.future', $this->postSelection('-0.004', '9999-06-01', $eTask), 'sur une sélection, un jour à venir');

		$this->assertEquals(1, Harvest::model()->whereTask($eTask)->count(), 'le journal ne porte que la récolte du décor');

		$response = $this->patch($eTask, ['quantity' => -0.006, 'date' => $date]);
		$this->assertEquals([200, [$date => 4.99]], [$response['status'], $this->getHarvested($eTask)], 'un retrait arrondi au centième : '.json_encode($response['body']));

	}

	/** Un jour récolté en kilos et en pièces, remplacé d'un seul envoi : le refus des pièces se lit sous leur rangée. */
	public function testOtherUnitOfTheDay(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(['season' => $this->createSeries(), 'perennial' => $this->createSeriesPerennial()] as $step => $eSeries) {

			$eCultivation = $this->createCultivation($eSeries);

			$eTaskKg = $this->createTaskHarvest($eCultivation);
			$eTaskUnit = $this->createTaskHarvest($eCultivation);
			Task::model()->update($eTaskUnit, ['harvestUnit' => Task::UNIT]);

			foreach([$eTaskKg, $eTaskUnit] as $eTask) {
				$this->createHarvestRecorded($eTask, 5.0, \Clock::date());
			}

			$post = fn(string $quantity) => $this->post('planning/harvestWeek:doHarvest', [
				'id' => (string)$this->eStructure['id'],
				'week' => \Clock::week(),
				'cultivation' => (string)$eCultivation['id'],
				'date' => \Clock::date(),
				'mode' => 'replace',
				'harvestDay' => '3',
				'harvestOther' => [Task::UNIT => $quantity],
			]);

			$thrown = $post('6');

			$this->assertRefused('Task::harvestDates.'.$step, $thrown, $step.' : des pièces en plus');
			$this->assertEquals(['harvestDay['.Task::UNIT.']'], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 3) : [], $step.' : le champ du refus');
			$this->assertEquals([[\Clock::date() => 5.0], [\Clock::date() => 5.0]], [$this->getHarvested($eTaskKg), $this->getHarvested($eTaskUnit)], $step.' : le refus n\'a rien écrit');

			$this->assertAccepted($post('4'), $step.' : des pièces en moins');
			$this->assertEquals([[\Clock::date() => 3.0], [\Clock::date() => 4.0]], [$this->getHarvested($eTaskKg), $this->getHarvested($eTaskUnit)], $step.' : chaque unité est remplacée');

		}

	}

	/** La fiche d'une intervention : une quantité ajoutée, puis un jour déjà récolté hors de la règle, remplacé par plus ou par moins. */
	public function testTaskPanel(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$date = $this->getFirstDay(2);
		$eTask = $this->createRecorded($date, 5.0);

		$post = fn(array $input) => $this->post('planning/taskDetail:doHarvest', $input + [
			'id' => (string)$this->eStructure['id'],
			'task' => (string)$eTask['id'],
			'week' => \Clock::week(),
		]);

		$this->assertRefused('Task::harvestDates.season', $post(['harvestMore' => '2', 'harvestDate' => \Clock::date()]), 'une quantité aujourd\'hui');
		$this->assertRefused('Task::harvestDates.season', $post(['mode' => 'replace', 'harvestDay' => '6', 'harvestDate' => $date]), 'un jour qui augmente');
		$this->assertAccepted($post(['mode' => 'replace', 'harvestDay' => '4.996', 'harvestDate' => $date]), 'un jour qui baisse de moins d\'un centième ne change pas');
		$this->assertEquals([$date => 5.0], $this->getHarvested($eTask), 'aucun de ces gestes n\'a écrit');

		$this->assertAccepted($post(['mode' => 'replace', 'harvestDay' => '3', 'harvestDate' => $date]), 'un jour qui baisse');
		$this->assertAccepted($post(['harvestMore' => '2', 'harvestDate' => $this->getDay()]), 'une quantité l\'été de la saison');
		$this->assertEquals([$this->getDay() => 2.0, $date => 3.0], $this->getHarvested($eTask), 'les deux gestes sont écrits');

	}

	/**
	 * « Récolter » sur la carte d'une récolte. Une récolte de la semaine reçoit la quantité, sous la règle du jour récolté.
	 * Depuis une carte en retard, la quantité va à une intervention neuve de la semaine, que sa semaine prévue refuse déjà.
	 */
	public function testWeekCard(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$post = fn(Task $eTask) => $this->post('planning/taskWeek:doHarvest', [
			'id' => (string)$this->eStructure['id'],
			'week' => \Clock::week(),
			'cultivation' => (string)$eTask['cultivation']['id'],
			'task' => (string)$eTask['id'],
			'date' => \Clock::date(),
			'mode' => 'add',
			'harvestMore' => '2',
		]);

		$eTaskLate = $this->createTask($this->createCultivation($this->createSeries()), ACTION_RECOLTE, week: toWeek($this->getDay()));
		$eTaskOld = $this->createTask($this->createCultivation($this->createSeries()), ACTION_RECOLTE, week: \Clock::week());

		$count = Task::model()->whereStructure($this->eStructure)->count();

		$this->assertRefused('Task::planned.season', $post($eTaskLate), 'une carte en retard d\'une série d\'il y a trois ans');
		$this->assertRefused('Task::harvestDates.season', $post($eTaskOld), 'une carte de la semaine de la même saison');

		$this->assertEquals([[], []], [$this->getHarvested($eTaskLate), $this->getHarvested($eTaskOld)], 'aucun refus n\'a écrit');
		$this->assertEquals([$count, Task::TODO], [Task::model()->whereStructure($this->eStructure)->count(), Task::model()->whereId($eTaskOld)->getValue('status')], 'aucune intervention neuve, et la récolte reste à faire');

		$this->yearsAgo = 1;
		$eTaskNear = $this->createTask($this->createCultivation($this->createSeries()), ACTION_RECOLTE, week: \Clock::week());

		$this->assertAccepted($post($eTaskNear), 'une série de l\'année d\'avant');
		$this->assertEquals([\Clock::date() => 2.0], $this->getHarvested($eTaskNear), 'elle reçoit la quantité');

	}

	/** Une intervention prévue ou faite suit la même règle que la récolte, à la semaine près, dans une série et hors série. */
	public function testPlannedAndDoneShareTheRule(): void {

		$season = $this->getSeason();
		$back = $this->getYearBack();
		$forward = (int)toDate(\Clock::timestamp() + 5 * 365 * 86400);

		$getLastWeek = fn(int $year): string => toWeek(week_date_starts(($year + 1).'-W01').' - 1 day');

		foreach([Task::TODO => 'planned', Task::DONE => 'done'] as $status => $property) {

			$getFails = function(?int $seasonTask, ?string $week) use($status, $property): array {

				$fw = new \FailWatch();

				new Task([
					'season' => $seasonTask,
					'status' => $status,
					'action' => new \work\Action(['fqn' => ACTION_RECOLTE]),
				])->build([$property], [$property => ['week' => $week]], new \PropertyList('update'));

				return array_column($fw->get(), 1);

			};

			foreach([
				[$season, $getLastWeek($season - 2), ['Task::'.$property.'.season']],
				[$season, ($season - 1).'-W01', []],
				[$season, $getLastWeek($season + 1), []],
				[$season, ($season + 2).'-W01', ['Task::'.$property.'.season']],
				[NULL, $getLastWeek($back - 1), ['Task::'.$property.'.interval']],
				[NULL, $back.'-W01', []],
				[NULL, $getLastWeek($forward - 1), []],
				[NULL, $forward.'-W01', ['Task::'.$property.'.interval']],
			] as [$seasonTask, $week, $fails]) {
				$this->assertEquals($fails, $getFails($seasonTask, $week), $property.' en '.$week.', saison '.json_encode($seasonTask));
			}

		}

		foreach([$season, NULL] as $seasonTask) {

			$fw = new \FailWatch();

			new Task(['season' => $seasonTask, 'status' => Task::TODO])->build(['planned'], ['planned' => NULL], new \PropertyList('update'));

			$this->assertEquals([], array_column($fw->get(), 1), 'sans semaine prévue, saison '.json_encode($seasonTask));

		}

	}

}
?>

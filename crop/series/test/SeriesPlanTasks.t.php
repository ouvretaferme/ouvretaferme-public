<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Les autres interventions, en petits points sur la frise de Séries (`CultivationLib::fillOtherTasks()`,
 * `CultivationLib::getOtherTasksWeeks()`), et la liste de leurs actions, que l'adhésion garde (`Member::viewSeriesActions`).
 * La liste part vide ; elle ne prend que les actions de la structure hors semis, plantation et récolte, que la frise
 * dessine déjà, chacune une fois, `Member::SERIES_ACTIONS_MAX` au plus. Une liste plus longue, enregistrée avant la limite,
 * se lit sur ses premières actions.
 *
 * Un point à faire se tire comme une étape, avec toutes les interventions à faire qu'il montre (`Series.startTaskShift()`).
 * La taille de sa prise et le dessin du geste se jugent dans Chrome.
 *
 * Décor : la série et la mise en culture de `SeriesFixtureTest`, des interventions de fertilisation et de traitement,
 * dans la transaction du cas.
 *
 * Lancement : dev/test package=series file=SeriesPlanTasks
 */
class SeriesPlanTasksTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;
	use \util\ScreenNodeFixture;

	/** Ce que l'adhésion portait avant que le cas y touche : elle reste en mémoire d'un cas à l'autre. */
	private array $memberInitial = [];

	public function tearDown(): void {

		foreach($this->memberInitial as $property => $value) {
			$this->eStructure->getMember()[$property] = $value;
		}

		$this->memberInitial = [];

		parent::tearDown();

	}

	private function setMember(string $property, mixed $value): void {

		$eMember = $this->eStructure->getMember();

		$this->memberInitial += [$property => $eMember[$property]];
		$eMember[$property] = $value;

	}

	public function testFill(): void {

		if(
			$this->requireAction(ACTION_FERTILISATION) === FALSE or
			$this->requireAction(ACTION_TRAITEMENT) === FALSE or
			$this->requireAction(ACTION_PLANTATION) === FALSE
		) {
			return;
		}

		$eCultivation = $this->getCultivation();
		$season = $eCultivation['season'];

		$this->createTask($eCultivation, ACTION_FERTILISATION, Task::DONE, $season.'-W20');
		$this->createTask($eCultivation, ACTION_FERTILISATION, Task::TODO, $season.'-W21');
		$this->createTask($eCultivation, ACTION_TRAITEMENT, Task::TODO, $season.'-W21');
		$this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $season.'-W18');

		$eActionFertilisation = $this->getAction(ACTION_FERTILISATION);
		$eActionTraitement = $this->getAction(ACTION_TRAITEMENT);

		$cActionOther = CultivationLib::getOtherActions($this->eStructure);

		$this->assertTrue($cActionOther->offsetExists($eActionFertilisation['id']), 'la fertilisation est proposée');
		$this->assertFalse($cActionOther->offsetExists($this->getAction(ACTION_PLANTATION)['id']), 'la plantation reste sur la frise');

		// Sans liste : rien sur la frise
		$cActionShown = CultivationLib::fillOtherTasks(new \Collection([$eCultivation['id'] => $eCultivation]), $cActionOther, NULL);

		$this->assertEquals(0, $cActionShown->count(), 'la liste part vide');
		$this->assertEquals([], $eCultivation['otherTasks'], 'aucun point');

		// Avec les deux actions
		$cActionShown = CultivationLib::fillOtherTasks(new \Collection([$eCultivation['id'] => $eCultivation]), $cActionOther, [$eActionFertilisation['id'], $eActionTraitement['id']]);

		$this->assertEquals(2, $cActionShown->count(), 'les deux actions de la liste');
		$this->assertEquals(3, $this->getTasks($eCultivation)->count(), 'trois interventions, la plantation à part');
		$this->assertEquals([1, 2], array_map(count(...), array_values($eCultivation['otherTasks'])), 'un point en semaine 20, deux en semaine 21');

		// Avec une liste : la seule fertilisation
		$cActionShown = CultivationLib::fillOtherTasks(new \Collection([$eCultivation['id'] => $eCultivation]), $cActionOther, [$eActionFertilisation['id']]);

		$this->assertEquals([$eActionFertilisation['id']], $cActionShown->getIds(), 'la liste enregistrée');
		$this->assertEquals(2, $this->getTasks($eCultivation)->count(), 'les deux fertilisations');

		// Une liste de plus de trois actions, enregistrée avant la limite : ses trois premières
		$others = $cActionOther->find(fn($eAction) => $eAction->is($eActionTraitement) === FALSE)->getIds();
		$cActionShown = CultivationLib::fillOtherTasks(new \Collection([$eCultivation['id'] => $eCultivation]), $cActionOther, [...array_slice($others, 0, \structure\Member::SERIES_ACTIONS_MAX), $eActionTraitement['id']]);

		$this->assertEquals(\structure\Member::SERIES_ACTIONS_MAX, $cActionShown->count(), 'trois actions au plus');
		$this->assertFalse($cActionShown->offsetExists($eActionTraitement['id']), 'la quatrième tombe');

	}

	/**
	 * Les points d'une culture, semaine par semaine (`CultivationLib::getOtherTasksWeeks()`) : une intervention sur trois
	 * semaines fait un point par semaine, une semaine qui en porte deux a deux points, dans l'ordre de leur nom, et deux
	 * fois la même action au même état ne font qu'un point.
	 */
	public function testWeeks(): void {

		if($this->requireAction(ACTION_FERTILISATION) === FALSE or $this->requireAction(ACTION_TRAITEMENT) === FALSE) {
			return;
		}

		$eCultivation = $this->getCultivation();
		$season = $eCultivation['season'];

		$tasks = [];

		foreach([
			[ACTION_TRAITEMENT, Task::TODO, 11],
			[ACTION_FERTILISATION, Task::TODO, 10],
			[ACTION_FERTILISATION, Task::TODO, 11],
			[ACTION_FERTILISATION, Task::TODO, 12],
			[ACTION_FERTILISATION, Task::TODO, 12],
			[ACTION_TRAITEMENT, Task::DONE, 30],
			[ACTION_TRAITEMENT, Task::TODO, 30],
		] as [$action, $status, $week]) {
			$tasks[] = $this->createTask($eCultivation, $action, $status, $season.'-W'.$week)['id'];
		}

		CultivationLib::fillOtherTasks(new \Collection([$eCultivation['id'] => $eCultivation]), CultivationLib::getOtherActions($this->eStructure), [$this->getAction(ACTION_FERTILISATION)['id'], $this->getAction(ACTION_TRAITEMENT)['id']]);

		$weeks = $eCultivation['otherTasks'];
		$week = fn(int $week) => strtotime($season.'-W'.sprintf('%02d', $week));

		$this->assertEquals([$week(10), $week(11), $week(12), $week(30)], array_keys($weeks), 'un point par semaine de la fertilisation, puis en semaine 30');
		$this->assertEquals([1, 2, 1, 2], array_map(count(...), array_values($weeks)), 'deux points en semaine 11 et en semaine 30, un seul pour la fertilisation saisie deux fois en semaine 12');
		$this->assertEquals([TRUE, TRUE], [strcmp($weeks[$week(11)][0]['action']['name'], $weeks[$week(11)][1]['action']['name']) < 0, $weeks[$week(30)][0]['status'] === Task::DONE], 'dans l\'ordre du nom, puis faite avant à faire');
		$this->assertEquals([[$tasks[3], $tasks[4]], [$tasks[5]], [$tasks[6]]], array_map(fn(array $item) => $item['cTask']->getIds(), [$weeks[$week(12)][0], ...$weeks[$week(30)]]), 'la fertilisation saisie deux fois garde ses deux interventions, le traitement fait et celui à faire chacun la sienne');

	}

	public function testBuild(): void {

		if($this->requireAction(ACTION_FERTILISATION) === FALSE) {
			return;
		}

		$eActionFertilisation = $this->getAction(ACTION_FERTILISATION);
		$cActionOther = CultivationLib::getOtherActions($this->eStructure);

		foreach([
			'une action de la structure' => [[$eActionFertilisation['id']], TRUE],
			'une liste vide' => [[], TRUE],
			'une action inconnue' => [[0], FALSE],
			'la plantation, dessinée par la frise' => [[$this->getAction(ACTION_PLANTATION)['id']], FALSE],
			'deux fois la même' => [[$eActionFertilisation['id'], $eActionFertilisation['id']], FALSE],
			'un texte' => [['fertilisation'], FALSE],
			'trois actions' => [array_slice($cActionOther->getIds(), 0, \structure\Member::SERIES_ACTIONS_MAX), TRUE],
			'quatre actions' => [array_slice($cActionOther->getIds(), 0, \structure\Member::SERIES_ACTIONS_MAX + 1), FALSE],
		] as $case => [$actions, $expected]) {

			$eMember = new \structure\Member([
				'cAction' => $cActionOther
			]);

			$fw = new \FailWatch();
			$eMember->build(['viewSeriesActions'], ['viewSeriesActions' => $actions]);

			$this->assertEquals($expected, $fw->ok(), $case);

		}

	}

	/**
	 * Le plan de culture d'une série de deux cultures et ses interventions, nommées : une fertilisation saisie deux fois avec
	 * un traitement en semaine 12, une fertilisation sans culture en semaine 16, un traitement fait à côté d'une
	 * fertilisation à faire en semaine 18, et un traitement en semaine 6, avant le semis fait de la semaine 8.
	 *
	 * @return array{0: Series, 1: array<string, int>}
	 */
	private function createPlan(): array {

		$this->setClock($this->getSeason().'-05-14 10:00:00');
		$this->setMember('viewSeriesColumns', [\structure\Member::NO_NAME, \structure\Member::OTHER_TASKS]);

		$eSeries = $this->createSeries('Série à points '.uniqid());
		$eCultivation = $this->createCultivation($eSeries, $this->createPlant());
		$eCultivationOther = $this->createCultivation($eSeries, $this->createPlant());

		$tasks = [];

		foreach([
			'traitement' => [ACTION_TRAITEMENT, Task::TODO, 6],
			'semis' => [ACTION_SEMIS_PEPINIERE, Task::DONE, 8],
			'fertilisation' => [ACTION_FERTILISATION, Task::TODO, 12],
			'fertilisationTwice' => [ACTION_FERTILISATION, Task::TODO, 12],
			'traitementShared' => [ACTION_TRAITEMENT, Task::TODO, 12],
			'plantation' => [ACTION_PLANTATION, Task::TODO, 14],
			'fertilisationSeries' => [ACTION_FERTILISATION, Task::TODO, 16],
			'traitementDone' => [ACTION_TRAITEMENT, Task::DONE, 18],
			'fertilisationLast' => [ACTION_FERTILISATION, Task::TODO, 18]
		] as $name => [$actionFqn, $status, $week]) {
			$tasks[$name] = $this->createTask($eCultivation, $actionFqn, $status, $this->week($week))['id'];
		}

		// Le formulaire d'une intervention laisse choisir la série entière, là où le décor pose toujours une culture
		Task::model()->update(new Task(['id' => $tasks['fertilisationSeries']]), ['cultivation' => new Cultivation(), 'plant' => new \plant\Plant()]);

		CultivationLib::updateHarvestPeriodExpected($eCultivation, strtotime(week_date_starts($this->week(22))), strtotime(week_date_starts($this->week(24))));

		return [$eSeries, [...$tasks, 'récolte' => $eCultivation['id']]];

	}

	private function requirePlan(): bool {

		return (
			$this->requireMember() and
			$this->requireAction(ACTION_SEMIS_PEPINIERE) and
			$this->requireAction(ACTION_PLANTATION) and
			$this->requireAction(ACTION_FERTILISATION) and
			$this->requireAction(ACTION_TRAITEMENT) and
			$this->assertDecorPresent(strcmp($this->getAction(ACTION_FERTILISATION)['name'], $this->getAction(ACTION_TRAITEMENT)['name']) < 0, 'la fertilisation se range avant le traitement')
		);

	}

	private function week(int $week): string {
		return $this->getSeason().'-W'.sprintf('%02d', $week);
	}

	/** Le plan de la série, ses points posés comme la page les pose, ou sa ligne de saison voisine sur le plan de la suivante. */
	private function getPlan(Series $eSeries, bool $other = FALSE): \Dom\HTMLDocument {

		\work\ActionLib::getMainByStructure($this->eStructure);

		$season = $this->getSeason();
		$ccCultivation = CultivationLib::getForArea($this->eStructure, $season, \structure\Member::PLANT, [$eSeries['id']]);
		$cCultivation = $ccCultivation->linearize();

		$cActionOther = CultivationLib::getOtherActions($this->eStructure);
		$cActionShown = CultivationLib::fillOtherTasks($cCultivation, $cActionOther, [$this->getAction(ACTION_FERTILISATION)['id'], $this->getAction(ACTION_TRAITEMENT)['id']]);

		if($other) {
			PlaceUi::setContinuous(TRUE);
			$h = new CultivationUi()->getOthers($this->eStructure, $season + 1, $cCultivation);
		} else {
			CultivationLib::fillHarvestedByWeek($this->eStructure, $season, $ccCultivation);
			$h = new CultivationUi()->displayByArea($season, $this->eStructure, $ccCultivation, cActionOther: $cActionOther, cActionShown: $cActionShown);
		}

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$h.'</body>', LIBXML_NOERROR);

	}

	/**
	 * Ce que chaque point emmène, semaine par semaine et ligne par ligne : sa semaine et ses interventions, ou rien quand il
	 * ne se tire pas.
	 */
	private function getHolds(\Dom\HTMLDocument $plan): array {

		$holds = [];

		foreach($plan->querySelectorAll('.series-plan-dots') as $week) {

			$hold = [];

			foreach($week->querySelectorAll('.series-plan-dot') as $dot) {
				$hold[] = $dot->classList->contains('series-item-timeline-event-movable') ? $dot->getAttribute('data-week').' '.$dot->getAttribute('data-task') : $dot->getAttribute('data-task');
			}

			$holds[] = $hold;

		}

		return $holds;

	}

	/**
	 * Un point à faire se tire avec toutes les interventions à faire qu'il montre, celui d'une semaine partagée avec celles
	 * de ses voisins, et une intervention sans culture a le sien sur chaque culture. Un point fait ne se tire pas.
	 */
	public function testWhatADotTakes(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		[$eSeries, $tasks] = $this->createPlan();

		$twice = $tasks['fertilisation'].' '.$tasks['fertilisationTwice'];
		$series = [$this->week(16).' '.$tasks['fertilisationSeries']];

		$expected = [
			[$this->week(6).' '.$tasks['traitement']],
			[$this->week(12).' '.$twice, $this->week(12).' '.$tasks['traitementShared'], $this->week(12).' '.$twice.' '.$tasks['traitementShared']],
			$series,
			[$this->week(18).' '.$tasks['fertilisationLast'], NULL, $this->week(18).' '.$tasks['fertilisationLast']],
			$series
		];

		$holds = $this->getHolds($this->getPlan($eSeries));

		// L'ordre des deux cultures est celui de leur espèce, que le décor tire au sort
		if($holds[0] === $series) {
			$holds = [...array_slice($holds, 1), $holds[0]];
		}

		$this->assertEquals($expected, $holds, 'ce que chaque point emmène');

	}

	/**
	 * Les côtés où la prise d'un point rencontre une marque de la semaine voisine : un autre point, une étape ou un bout de
	 * récolte. Un point posé sous une étape n'y compte que les points, posés comme lui.
	 */
	public function testNearWeeks(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		$this->setClock($this->getSeason().'-05-14 10:00:00');
		$this->setMember('viewSeriesColumns', [\structure\Member::OTHER_TASKS]);

		$eCultivation = $this->createCultivation($this->createSeries('Série à voisins '.uniqid()), $this->createPlant());

		foreach([
			ACTION_PLANTATION => [12, 13, 16],
			ACTION_FERTILISATION => [8, 10, 11, 12, 15, 17, 20]
		] as $actionFqn => $weeks) {
			foreach($weeks as $week) {
				$this->createTask($eCultivation, $actionFqn, Task::TODO, $this->week($week));
			}
		}

		CultivationLib::updateHarvestPeriodExpected($eCultivation, strtotime(week_date_starts($this->week(22))), strtotime(week_date_starts($this->week(24))));

		$near = [];

		foreach($this->getPlan($eCultivation['series'])->querySelectorAll('.series-plan-dots') as $dots) {
			$near[$dots->querySelector('.series-plan-dot')->getAttribute('data-week')] = $dots->getAttribute('data-series-plan-dots-near');
		}

		$this->assertEquals([
			$this->week(8) => '',
			$this->week(10) => 'end',
			$this->week(11) => 'start end',
			// Sous la plantation de sa semaine, il passe aussi sous celle de la suivante
			$this->week(12) => 'start',
			$this->week(15) => 'end',
			$this->week(17) => 'start',
			// La poignée d'une récolte déborde sur la semaine d'avant
			$this->week(20) => 'end'
		], $near, 'les côtés que la prise partage');

	}

	/** Là où une étape ne se tire pas, un point non plus, et il reste à l'écran. */
	public function testWhereADotIsHeld(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		[$eSeries] = $this->createPlan();

		$count = fn(\Dom\HTMLDocument $plan): array => [
			$plan->querySelectorAll('.series-plan-dot')->length,
			$plan->querySelectorAll('.series-plan-dot:is([data-task], .series-item-timeline-event-movable)')->length,
			$plan->querySelectorAll('.series-plan-step:is([data-task], .series-item-timeline-event-movable)')->length
		];

		$this->assertEquals([9, 8, 1], $count($this->getPlan($eSeries)), 'témoin, une série ouverte : neuf points, tous se tirent sauf le traitement fait, et la plantation');
		$this->assertEquals([9, 0, 0], $count($this->getPlan($eSeries, other: TRUE)), 'sur la ligne d\'une saison voisine');

		$eRole = clone $this->eStructure->getMember()['role'];
		$eRole['admin'] = FALSE;
		$this->setMember('role', $eRole);

		$this->assertEquals([9, 0, 0], $count($this->getPlan($eSeries)), 'pour qui n\'administre pas la structure');

		$this->setMember('role', $this->memberInitial['role']);
		$this->closeSeries(SeriesLib::getById($eSeries['id']));

		$this->assertEquals([9, 0, 0], $count($this->getPlan($eSeries)), 'sur une série clôturée');

	}

	/**
	 * Le point neutre d'une semaine partagée est cerclé tant qu'une de ses interventions reste à faire, plein quand toutes
	 * sont faites. Il le reste là où il ne se tire pas.
	 */
	public function testTheSharedDotIsCircled(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		$this->setClock($this->getSeason().'-05-14 10:00:00');
		$this->setMember('viewSeriesColumns', [\structure\Member::OTHER_TASKS]);

		$eSeries = $this->createSeries('Série à points neutres '.uniqid());
		$eCultivation = $this->createCultivation($eSeries, $this->createPlant());

		foreach([
			10 => [Task::TODO, Task::TODO],
			12 => [Task::DONE, Task::TODO],
			14 => [Task::TODO, Task::DONE],
			16 => [Task::DONE, Task::DONE]
		] as $week => [$statusFertilisation, $statusTraitement]) {
			$this->createTask($eCultivation, ACTION_FERTILISATION, $statusFertilisation, $this->week($week));
			$this->createTask($eCultivation, ACTION_TRAITEMENT, $statusTraitement, $this->week($week));
		}

		$getDots = fn(\Dom\HTMLDocument $plan, string $class): array => array_map(
			fn(\Dom\Element $dot) => $dot->classList->contains($class),
			iterator_to_array($plan->querySelectorAll('.series-plan-dot-many'))
		);

		$circled = [TRUE, TRUE, TRUE, FALSE];

		$plan = $this->getPlan($eSeries);

		$this->assertEquals($circled, $getDots($plan, 'series-plan-todo'), 'tout à faire, la seconde à faire, la première à faire, tout fait');
		$this->assertEquals($circled, $getDots($plan, 'series-item-timeline-event-movable'), 'témoin, une série ouverte : un point cerclé se tire');

		$this->closeSeries(SeriesLib::getById($eSeries['id']));

		$plan = $this->getPlan($eSeries);

		$this->assertEquals($circled, $getDots($plan, 'series-plan-todo'), 'sur une série clôturée, les mêmes');
		$this->assertEquals([FALSE, FALSE, FALSE, FALSE], $getDots($plan, 'series-item-timeline-event-movable'), 'sur une série clôturée, aucun ne se tire');

	}

	/**
	 * Le geste d'un point, sur les deux cibles : la requête, les marques qui partent avec lui et les fantômes de ce qui suit.
	 * Une semaine de plus que `$weeks` se lirait dans les deux premiers.
	 */
	public function testADotIsShifted(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		[$eSeries, $tasks] = $this->createPlan();

		$twice = $tasks['fertilisation'].' '.$tasks['fertilisationTwice'];
		$shared = $twice.' '.$tasks['traitementShared'];
		$series = (string)$tasks['fertilisationSeries'];
		$last = (string)$tasks['fertilisationLast'];

		$one = '/series/task:doIncrementPlanned';
		$several = '/series/task:doIncrementPlannedCollection';
		$getOne = fn(string $name, string $mode, int $increment): array => [$one, ['increment' => [(string)$increment], 'id' => [(string)$tasks[$name]], 'mode' => [$mode]]];

		foreach([
			'un point seul' => [
				(string)$tasks['traitementShared'], 'only', 1,
				$getOne('traitementShared', 'only', 1),
				[$tasks['traitementShared']],
				[]
			],
			'une fertilisation saisie deux fois' => [
				$twice, 'only', -1,
				[$several, ['increment' => ['-1'], 'ids[]' => [(string)$tasks['fertilisation'], (string)$tasks['fertilisationTwice']]]],
				[$twice],
				[]
			],
			'le point commun d\'une semaine' => [
				$shared, 'only', 2,
				[$several, ['increment' => ['2'], 'ids[]' => [(string)$tasks['fertilisation'], (string)$tasks['fertilisationTwice'], (string)$tasks['traitementShared']]]],
				[$twice, $tasks['traitementShared'], $shared],
				[]
			],
			'une intervention sans culture, sur les deux lignes' => [
				$series, 'only', 3,
				$getOne('fertilisationSeries', 'only', 3),
				[$series, $series],
				[]
			],
			'le point commun et la suite' => [
				$shared, 'following', 2,
				$getOne('fertilisation', 'following', 2),
				[$twice, $tasks['traitementShared'], $shared],
				[$tasks['plantation'], $series, $series, $last, $last, 'récolte '.$tasks['récolte']]
			],
			// Le point commun de la semaine emmène aussi la fertilisation, qui part elle aussi
			'un point d\'une semaine partagée et la suite' => [
				(string)$tasks['traitementShared'], 'following', 2,
				$getOne('traitementShared', 'following', 2),
				[$tasks['traitementShared']],
				[$twice, $shared, $tasks['plantation'], $series, $series, $last, $last, 'récolte '.$tasks['récolte']]
			],
			'une étape et la suite, petits points compris' => [
				(string)$tasks['plantation'], 'following', -4,
				$getOne('plantation', 'following', -4),
				[$tasks['plantation']],
				[$series, $series, $last, $last, 'récolte '.$tasks['récolte']]
			]
		] as $case => [$held, $mode, $weeks, $request, $moved, $ghosts]) {

			$result = $this->playGesture($eSeries, '[data-task="'.$held.'"]', $weeks, $mode, (int)$held);

			$this->assertTrue(str_ends_with($result['asked'], '&id='.(int)$held), $case.', la suite demandée est celle de sa première intervention : '.$result['asked']);
			$this->assertEquals($request, $result['request'], $case.', la requête');
			$this->assertSameList(array_map(fn(int|string $task) => $task.' à '.($weeks * 14).'px', $moved), $result['held']['moved'], $case.', les marques qui suivent la main');
			$this->assertSameList($ghosts, $result['held']['ghosts'], $case.', les fantômes');
			$this->assertEquals([[], [], 0], [$result['refused']['moved'], $result['refused']['ghosts'], $result['refused']['pending']], $case.', tout revient sur un refus');

		}

	}

	/**
	 * Les repères de la ligne pendant qu'un point se tire : la semaine où il va s'y ajoute, et celle du point voisin, qu'on ne
	 * tient pas, n'y entre pas.
	 */
	public function testTheHeldWeekIsRead(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		[$eSeries, $tasks] = $this->createPlan();

		$result = $this->playGesture($eSeries, '[data-task="'.$tasks['traitementShared'].'"]', 1, 'only', $tasks['traitementShared']);

		$this->assertSameList(['s08', 's13 tenu', 's14', 's22', 's24'], $result['held']['marks'], 'la semaine 12 et une semaine de plus');
		$this->assertSameList(['s08', 's14', 's22', 's24'], $result['refused']['marks'], 'le point lâché n\'a plus de repère');

	}

	/**
	 * Deux repères à moins de 26 px, soit deux semaines de 14 px, ne gardent qu'un numéro : le premier, ou celui du repère
	 * tenu. Une récolte de la semaine 22 à la semaine 24 a ses bornes aux semaines 22 et 25, en heure de Paris, deux heures
	 * avant le lundi universel d'une étape.
	 */
	public function testTheHeldWeekKeepsItsNumber(): void {

		foreach([
			'rien n\'est tenu' => [[12, 13], FALSE, NULL, ['s12']],
			'tenu après une étape' => [[12, 13], FALSE, 13, ['s13']],
			'tenu avant une étape' => [[13, 14], FALSE, 13, ['s13']],
			'tenu sur la semaine d\'une étape, entre deux autres' => [[13, 14, 15], FALSE, 14, ['s14']],
			'tenu loin des étapes' => [[10, 14, 16], FALSE, 14, ['s10', 's14', 's16']],
			'rien n\'est tenu, une récolte' => [[14], TRUE, NULL, ['s14', 's22', 's24']],
			'tenu sur la première semaine d\'une récolte' => [[14], TRUE, 22, ['s14', 's22 tenu', 's24']],
			'tenu sur la semaine qui suit une récolte' => [[14], TRUE, 25, ['s14', 's22', 's25 tenu']]
		] as $case => [$weeks, $harvest, $held, $expected]) {

			$points = array_map(fn(int $week) => ['ts' => $week * 604800, 'x' => $week * 14, 'label' => 's'.$week, 'held' => FALSE], $weeks);

			if($harvest) {
				$points[] = ['ts' => 22 * 604800 - 7200, 'x' => 22 * 14, 'label' => 's22', 'held' => FALSE];
				$points[] = ['ts' => 25 * 604800 - 7200, 'x' => 25 * 14, 'label' => 's24', 'held' => FALSE];
			}

			if($held !== NULL) {
				$points[] = ['ts' => $held * 604800, 'x' => $held * 14, 'label' => 's'.$held.($harvest ? ' tenu' : ''), 'held' => TRUE];
			}

			$labels = $this->playScreen(['crop/series/static/js/seriesMarks.js'], [], [], '
				context.layer = {};
				run(document.body, `SeriesMarks.render(layer, 728, '.json_encode($points).', weeks => weeks)`);
				return [...context.layer.innerHTML.matchAll(/-mark"[^>]*>([^<]*)</g)].map(match => match[1]);
			');

			$this->assertEquals($expected, $labels, $case);

		}

	}

	/** Toute la série se tire avec ses petits points à faire, sans que son ruban aille jusqu'à celui de la semaine 6. */
	public function testTheSeriesTakesItsDots(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		[$eSeries, $tasks] = $this->createPlan();

		$twice = $tasks['fertilisation'].' '.$tasks['fertilisationTwice'];
		$last = (string)$tasks['fertilisationLast'];

		$result = $this->playGesture($eSeries, '.series-item-timeline-event-shiftable', 1, NULL, NULL);

		$this->assertEquals(['/series/series:doIncrementPlannedCollection', ['ids[]' => [(string)$eSeries['id']], 'increment' => ['1']]], $result['request'], 'la requête de la série');
		$this->assertSameList([$tasks['traitement'], $twice, $tasks['traitementShared'], $twice.' '.$tasks['traitementShared'], (string)$tasks['fertilisationSeries'], $last, $last], $result['held']['dots'], 'les points à faire de la ligne, et eux seuls');

		// Le semis fait tient le bord gauche en semaine 8, la récolte pousse le bord droit
		$this->assertEquals(['0px', '14px'], $result['held']['bar'], 'les bords du ruban');
		$this->assertEquals([], $result['refused']['dots'], 'tout revient sur un refus');

	}

	/**
	 * Les interventions d'un point commun se décalent ensemble, sans la suite, et le lot se refuse entier dès que l'une
	 * d'elles ne se décale plus.
	 */
	public function testTheTasksOfADotAreShiftedTogether(): void {

		if($this->requirePlan() === FALSE) {
			return;
		}

		[$eSeries, $tasks] = $this->createPlan();

		$shared = [$tasks['fertilisation'], $tasks['fertilisationTwice'], $tasks['traitementShared']];

		$shift = fn(array $ids): \Throwable => $this->replayPage('series/task', 'doIncrementPlannedCollection', 'POST', $this->getMember(), [
			'structure' => $this->eStructure['id'],
			'ids' => $ids,
			'increment' => 2,
		]);

		$getWeeks = fn(): array => Task::model()
			->select(['id', 'plannedWeek'])
			->whereSeries($eSeries)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Task $eTask) => (int)substr($eTask['plannedWeek'], -2));

		$thrown = $shift($shared);
		$shifted = [6, 8, 14, 14, 14, 14, 16, 18, 18];

		$this->assertTrue($thrown instanceof \ReloadAction, 'le décalage est refusé : '.$this->describeThrown($thrown));
		$this->assertEquals($shifted, $getWeeks(), 'les trois interventions de la semaine 12, et elles seules');

		$this->assertFalse($shift([...$shared, $tasks['traitementDone']]) instanceof \ReloadAction, 'un lot dont une intervention est faite');
		$this->assertEquals($shifted, $getWeeks(), 'rien ne bouge quand l\'une est faite');

		$this->closeSeries(SeriesLib::getById($eSeries['id']));

		$this->assertFalse($shift($shared) instanceof \ReloadAction, 'une série clôturée');
		$this->assertEquals($shifted, $getWeeks(), 'rien ne bouge sur une série clôturée');

	}

	private function assertSameList(array $expected, array $actual, string $message): void {

		$expected = array_map(strval(...), $expected);

		sort($expected, SORT_STRING);
		sort($actual, SORT_STRING);

		$this->assertEquals($expected, $actual, $message);

	}

	/**
	 * Tire la marque `$held` de `$weeks` semaines après l'appui long, sur la cible `$mode`, puis fait refuser la requête : ce
	 * que l'écran montre la marque en main, la requête, et l'écran d'après le refus. `$task` est l'intervention dont le
	 * serveur rend la suite, à l'appui long.
	 */
	private function playGesture(Series $eSeries, string $held, int $weeks, ?string $mode, ?int $task): array {

		$plan = $this->getPlan($eSeries);

		// Les scripts que l'écran lance à son rendu calent la fenêtre des années, qui demande une mise en page
		foreach($plan->querySelectorAll('[onrender]') as $node) {
			$node->removeAttribute('onrender');
		}

		$answers = ['refused' => $this->getAnswer(fn(\AjaxTemplate $t) => NULL)];

		if($task !== NULL) {

			$eTask = TaskLib::getById($task);

			$answers['following'] = $this->getScreenAnswer('series/task', 'following', [
				'e' => $eTask,
				'cTaskFollowing' => TaskLib::getFollowing($eTask),
				'cCultivationFollowing' => CultivationLib::getFollowingHarvest(new \Collection([$eTask['series']]), $eTask['plannedWeek'])
			]);

		}

		return $this->playScreen(['crop/series/static/js/seriesMarks.js', 'crop/series/static/js/series.js'], ['plan' => $plan->saveHtml($plan->querySelector('#series-wrapper'))], $answers, '

			open(screens.plan);

			// Une semaine fait 14 px, la seule mesure dont le geste a besoin
			const width = get("#series-wrapper").dataset.duration / 604800 * 14;

			Object.defineProperties(Element.prototype, {
				offsetLeft: {value: 0},
				offsetWidth: {value: 0},
				nextSibling: {get() { return this.getSiblings(1)[0]; }}
			});
			Element.prototype.getBoundingClientRect = () => ({left: 0, right: width, top: 0, bottom: 0, width: width, height: 0});
			Element.prototype.insertBefore = function(node, next) { this.insert([node], (next === undefined) ? [] : [next]); };
			context.getComputedStyle = () => ({});

			// Les deux cibles et les repères s\'écrivent en HTML : leur dessin se juge dans Chrome
			context.marks = [];
			run(document.body, `
				Series.labels = {week: "s"};
				Series.openShiftTargets = (pill, track) => {
					const targets = document.createElement("div");
					track.append(targets);
					return targets;
				};
				SeriesMarks.render = (layer, width, points) => marks = points.map(point => point.label + (point.held ? " tenu" : ""));
			`);

			const send = (node, type, x, y) => node.dispatchEvent(new CustomEvent(type, {bubbles: true, pointerType: "mouse", clientX: x, clientY: y, preventDefault: () => {}, stopImmediatePropagation: () => {}}));

			const see = () => ({
				marks: [...context.marks],
				moved: [...document.querySelectorAll("[data-task]")].filter(node => node.dataset.shift !== undefined || (node.style.translate ?? "") !== "").map(node => node.dataset.task +" à "+ node.style.translate),
				// Un fantôme se pose juste après la marque qu\'il double
				ghosts: [...document.querySelectorAll(".series-item-timeline-follower")].map(ghost => {
					const {task, cultivation} = ghost.getSiblings(-1)[0].dataset;
					return task ?? "récolte "+ cultivation;
				}),
				dots: [...document.querySelectorAll(".series-plan-dot")].filter(dot => (dot.style.translate ?? "") !== "").map(dot => dot.dataset.task ?? "fait"),
				bar: [get(".series-item-timeline-event-shiftable:not(.series-item-timeline-ghost)")].flatMap(({style}) => [style.left, style.width]),
				pending: document.querySelectorAll(".series-item-timeline-pending").length
			});

			const mode = '.json_encode($mode).';

			send(get(`'.$held.'`), "pointerdown", 0, 0);
			await wait(400);

			if(mode !== null) {
				await answer(0, answers.following);
			}

			send(document, "pointermove", '.($weeks * 14).', (mode === "following") ? -20 : 0);

			const held = see();

			send(document, "pointerup", '.($weeks * 14).', 0);
			await wait(0);

			const {url, body} = requests.at(-1);
			const request = [url, {}];

			for(const [name, value] of body) {
				if(name !== "structure") {
					(request[1][name] ??= []).push(value);
				}
			}

			await answer(requests.length - 1, answers.refused);
			await wait(1000);

			return {held: held, asked: requests[0].url, request: request, refused: see()};

		');

	}

	private function getTasks(Cultivation $eCultivation): \Collection {
		return $eCultivation['cTaskOther'];
	}

}
?>

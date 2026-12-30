<?php
namespace planning;

/**
 * Les plantations et les semis directs d'une série, d'où « Par rapport à… » compte la semaine d'une intervention
 * (`\series\TaskLib::getImplantations()`), là où l'écran les demande : la route qui redessine « Quand »
 * (`planning/taskDay:getWhen`), « Nouvelle intervention » et « Modifier une intervention ».
 *
 * Ce que l'écran en fait est éprouvé par `WhenRelative`.
 *
 * Lancement : dev/test package=planning file=WhenImplantations
 */
class WhenImplantationsTest extends HarvestFixtureTest {

	private function week(int $offset): string {
		return toWeek(strtotime(\Clock::date().' '.$offset.' WEEKS'));
	}

	/** Une série de deux productions, plantée puis semée, avec tout ce dont on ne compte rien. */
	private function createImplanted(): array {

		$eSeries = $this->createSeries('Série implantée '.uniqid());
		$eCultivation = $this->createCultivation($eSeries, $this->createPlant());
		$eCultivationOther = $this->createCultivation($eSeries, $this->createPlant());

		$tasks = [
			'semis direct' => $this->createTask($eCultivationOther, ACTION_SEMIS_DIRECT, \series\Task::TODO, $this->week(3)),
			'plantation' => $this->createTask($eCultivation, ACTION_PLANTATION, \series\Task::TODO, $this->week(1)),
			'plantation faite' => $this->createTask($eCultivation, ACTION_PLANTATION, \series\Task::DONE, $this->week(-1)),
			'plantation sans semaine' => $this->createTask($eCultivation, ACTION_PLANTATION),
			'semis en pépinière' => $this->createTask($eCultivation, ACTION_SEMIS_PEPINIERE, \series\Task::TODO, $this->week(-4)),
		];

		// Prévue plus tard qu'elle n'a été faite : c'est la semaine où elle a eu lieu qui compte
		\series\Task::model()->update($tasks['plantation faite'], ['plannedWeek' => $this->week(5)]);

		$this->createTask($this->createCultivation($this->createSeries('Autre série '.uniqid()), $this->createPlant()), ACTION_PLANTATION, \series\Task::TODO, $this->week(2));

		return [$eSeries, $tasks];

	}

	private function requireImplantations(): bool {
		return ($this->requireAction(ACTION_SEMIS_DIRECT) and $this->requireAction(ACTION_SEMIS_PEPINIERE) and $this->requireStructureForeign());
	}

	/** Les semaines d'où l'on compte, dans leur ordre : chacune ne désigne qu'une intervention du décor. */
	private function getWeeks(\Collection $cTaskImplantation): array {
		return array_values($cTaskImplantation->getColumn('week'));
	}

	private function callWhen(array $input): array {
		return $this->callDay('getWhen', $input + ['week' => $this->week(1), 'status' => \series\Task::TODO]);
	}

	public function testTheRouteGivesTheImplantations(): void {

		if($this->requireImplantations() === FALSE) {
			return;
		}

		[$eSeries, $tasks] = $this->createImplanted();

		$all = [$this->week(-1), $this->week(1), $this->week(3)];

		$cases = [
			'une intervention créée dans la série' => [['series' => $eSeries['id']], $all],
			'une intervention modifiée' => [['task' => $tasks['semis en pépinière']['id']], $all],
			'une plantation modifiée, qui ne se compte pas depuis elle-même' => [['task' => $tasks['plantation']['id']], [$this->week(-1), $this->week(3)]],
			'une intervention hors série' => [[], []],
			'une intervention faite' => [['series' => $eSeries['id'], 'status' => \series\Task::DONE], []],
		];

		foreach($cases as $case => [$input, $expected]) {

			[$data, , $action] = $this->callWhen($input);

			if($this->assertTrue($action instanceof \ViewAction, $case.' : la route refuse, '.implode(', ', $this->getFails($action)))) {
				$this->assertEquals($expected, $this->getWeeks($data->cTaskImplantation), $case);
			}

		}

		// « Quand » sert aussi aux interventions d'une série clôturée, dont la semaine se choisit encore
		$this->closeSeries(\series\SeriesLib::getById($eSeries['id']));

		foreach([['series' => $eSeries['id']], ['task' => $tasks['semis en pépinière']['id']]] as $input) {

			$case = 'une série clôturée, par '.key($input);

			[$data, , $action] = $this->callWhen($input);

			if($this->assertTrue($action instanceof \ViewAction, $case.' : la route refuse, '.implode(', ', $this->getFails($action)))) {
				$this->assertEquals($all, $this->getWeeks($data->cTaskImplantation), $case);
			}

		}

	}

	/** Un nom saisi arrive dans la liste des implantations comme un texte. */
	public function testNamesAreEscaped(): void {

		if($this->requireImplantations() === FALSE) {
			return;
		}

		[$eSeries, $tasks] = $this->createImplanted();

		\plant\Plant::model()->update($tasks['semis direct']['plant'], ['name' => '<b>Radis</b>']);
		\series\Task::model()->update($tasks['plantation'], ['description' => '<i>Rang nord</i>']);

		[, , $action] = $this->callWhen(['series' => $eSeries['id']]);

		if($this->assertTrue($action instanceof \ViewAction, 'la route refuse : '.implode(', ', $this->getFails($action))) === FALSE) {
			return;
		}

		[, $template] = $this->runView('getWhen', $action, 'taskDay');

		$document = $this->parse($template->pushInstructions()->getOutput()['when']);
		$names = $document->querySelector('[data-sequence-relative-from]')?->textContent ?? '';

		$this->assertTrue(str_contains($names, '<b>Radis</b>'), 'le nom de l\'espèce tel qu\'il est saisi : '.$names);
		$this->assertTrue(str_contains($names, '<i>Rang nord</i>'), 'la description telle qu\'elle est saisie : '.$names);
		$this->assertEquals(0, $document->querySelectorAll('[data-sequence-relative] b:not(.field-week-line-title), [data-sequence-relative] i')->length, 'une balise saisie devient un élément de la page');

	}

	/** Les deux refus répondent 404. */
	public function testAnotherStructureIsRefused(): void {

		if($this->requireImplantations() === FALSE) {
			return;
		}

		$eTaskForeign = $this->createTaskForeign();
		$eSeriesForeign = $this->createSeries('Série étrangère '.uniqid());
		\series\Series::model()->update($eSeriesForeign, ['structure' => $this->getStructureForeign()]);

		foreach([
			'une série d\'une autre structure' => [['series' => $eSeriesForeign['id']], \NotExpectedAction::class],
			'une série inconnue' => [['series' => 999999999], \NotExistsAction::class],
			'une intervention d\'une autre structure' => [['task' => $eTaskForeign['id']], \NotExpectedAction::class],
			'une intervention inconnue' => [['task' => 999999999], \NotExistsAction::class],
		] as $case => [$input, $class]) {

			[, , $action] = $this->callWhen($input);
			$this->assertEquals($class, ($action === NULL) ? NULL : get_class($action), $case);

		}

	}

	/** Le planning limité ne crée ni ne modifie d'intervention : une série de sa structure ne lui ouvre pas « Quand ». */
	public function testLimitedPlanningIsRefused(): void {

		$eSeries = $this->createSeries('Série du planning limité '.uniqid());

		\user\ConnectionLib::setOnline($this->getMemberPlanning());
		\structure\MemberLib::clearCache();

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

		if($this->assertDecorPresent($eStructure->canPlanningLimited() and $eStructure->canPlanning() === FALSE, 'un compte au planning limité sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		[, , $action] = $this->callWhen(['series' => $eSeries['id']]);
		$this->assertTrue($action instanceof \NotAllowedAction, $action === NULL ? 'rien' : get_class($action));

	}

	/** « Nouvelle intervention » d'une série : à faire, le tiroir y est dès l'ouverture ; faite ou hors série, non. */
	public function testThePanelOfANewTask(): void {

		if($this->requireImplantations() === FALSE) {
			return;
		}

		[$eSeries] = $this->createImplanted();

		foreach([
			'à faire dans la série' => [['origin' => 'serie', 'series' => $eSeries['id'], 'status' => \series\Task::TODO], 3],
			'faite dans la série' => [['origin' => 'serie', 'series' => $eSeries['id'], 'status' => \series\Task::DONE], 0],
			'à faire hors série' => [['status' => \series\Task::TODO], 0],
		] as $case => [$input, $expected]) {

			$action = $this->executePage('planning/taskWeek:create', $input + ['id' => $this->eStructure['id'], 'week' => \Clock::week()], 'GET');

			if($this->assertTrue($action instanceof \ViewAction, $case.' : le panneau est refusé, '.implode(', ', $this->getFails($action)))) {
				$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
				$this->assertEquals($expected, $data->eTask['cTaskImplantation']->count(), $case);
			}

		}

	}

	/** « Modifier une intervention » : à faire dans une série, le tiroir y est, sans l'intervention elle-même. */
	public function testThePanelOfAnUpdatedTask(): void {

		if($this->requireImplantations() === FALSE) {
			return;
		}

		[, $tasks] = $this->createImplanted();

		$eTaskOut = new \series\Task([
			'structure' => $this->eStructure,
			'series' => new \series\Series(),
			'cultivation' => new \series\Cultivation(),
			'plant' => new \plant\Plant(),
			'action' => $this->getAction(ACTION_PLANTATION),
			'category' => $this->getCategoryCulture(),
			'status' => \series\Task::TODO,
			'plannedWeek' => $this->week(1),
			'repeatMaster' => new \series\Repeat(),
		]);

		\series\TaskLib::create($eTaskOut);

		foreach([
			'à faire' => [$tasks['semis en pépinière'], [$this->week(-1), $this->week(1), $this->week(3)]],
			'une plantation' => [$tasks['plantation'], [$this->week(-1), $this->week(3)]],
			'faite' => [$tasks['plantation faite'], []],
			'hors série' => [$eTaskOut, []],
		] as $case => [$eTask, $expected]) {

			$action = $this->executePage('series/task:update', ['structure' => $this->eStructure['id'], 'id' => $eTask['id']], 'GET');

			if($this->assertTrue($action instanceof \ViewAction, $case.' : le panneau est refusé, '.implode(', ', $this->getFails($action)))) {
				$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
				$this->assertEquals($expected, $this->getWeeks($data->cTaskImplantation), $case);
			}

		}

	}

	private function parse(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);
	}

}
?>

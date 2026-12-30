<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Matériel à retirer » des formulaires d'une intervention, tel que `series/task:getFields` le rend quand l'action, la
 * semaine ou les cultures changent : ce qui est en place dans la série à la semaine choisie, et ce que l'intervention
 * retire déjà. Puis ce que « Nouvelle intervention » enregistre sur deux cultures d'une même série.
 *
 * Ce que ces champs postent est dans TaskTools, leur jeu dans le navigateur dans `work\ToolRemovalForm`, et la même
 * route pour un itinéraire dans `sequence\FlowTools`.
 *
 * Lancement : dev/test package=series file=TaskToolsRemovable
 */
class TaskToolsRemovableTest extends TaskToolsFixtureTest {

	use \structure\PageReplayFixture;

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_FERTILISATION));
	}

	private function getWeek(int $week): string {
		return $this->getSeason().'-W'.$week;
	}

	private function replayFields(array $input, \stdClass $data, \user\User $eUser = new \user\User()): \Throwable {

		$this->forgetTools();

		return $this->replayPage('series/task:getFields', NULL, 'POST', $eUser->empty() ? \user\ConnectionLib::getOnline() : $eUser, $input + [
			'structure' => (string)$this->eStructure['id'],
			'action' => (string)$this->getAction(ACTION_PLANTATION)['id'],
			'week' => $this->getWeek(18),
		], data: $data);

	}

	/**
	 * Le matériel proposé, dans l'ordre de l'écran, `[matériel => [coché, nombre enregistré, nombre en place, semaine où il
	 * part ensuite]]`.
	 */
	private function getRemovable(array $input): ?array {

		$data = new \stdClass();
		$thrown = $this->replayFields($input, $data);

		if($this->assertTrue($thrown instanceof \ViewAction, 'les champs se rendent : '.$this->describeThrown($thrown)) === FALSE) {
			return NULL;
		}

		$tools = [];

		foreach($data->eTask['cToolRemovable'] as $eTool) {
			$tools[$eTool['id']] = [$eTool['removed'], $eTool['quantity'], $eTool['inPlace'], $eTool['departure']['week'] ?? NULL];
		}

		return $tools;

	}

	/** L'intervention `$eTask` telle que son formulaire la poste. */
	private function getInput(Task $eTask, array $input = []): array {
		return $input + ['id' => (string)$eTask['id']];
	}

	/**
	 * Semaine 14, 40 arceaux et un filet ; semaine 16, une bâche ; semaine 18, l'intervention du cas, qui retire 25 arceaux,
	 * puis un voile posé après elle ; semaine 20, 10 arceaux de plus et le filet retiré. Une autre série a son matériel.
	 *
	 * @return array{0: Task, 1: array} L'intervention et le matériel, `[nom => id]`
	 */
	private function createCalendar(): array {

		$eToolNet = $this->createTool();

		// Sans build() : le cas demande un matériel de l'action de l'intervention, que le décor ne lui donne pas
		\work\Tool::model()->update($eToolNet, ['action' => $this->getAction(ACTION_PLANTATION)]);

		$tools = [
			'arceau' => $this->createTool()['id'],
			'bâche' => $this->createTool()['id'],
			'filet' => $eToolNet['id'],
			'voile' => $this->createTool()['id'],
			'ailleurs' => $this->createTool()['id'],
		];

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tools['arceau'] => 40, $tools['filet'] => 2]);
		$this->setUses($this->createTask(actionFqn: ACTION_FERTILISATION, week: $this->getWeek(16)), [$tools['bâche'] => NULL]);

		$eTask = $this->createTask(week: $this->getWeek(18));
		$this->setUses($eTask, [], [$tools['arceau'] => 25]);

		$this->setUses($this->createTask(week: $this->getWeek(18)), [$tools['voile'] => 3]);
		$this->setUses($this->createTask(week: $this->getWeek(20)), [$tools['arceau'] => 10], [$tools['filet'] => NULL]);

		$this->setUses($this->createTask($this->createCultivation($this->createSeries('Autre série')), week: $this->getWeek(14)), [$tools['ailleurs'] => 5]);

		return [$eTask, $tools];

	}

	/** Ce qui est en place avant l'intervention, le matériel de son action d'abord puis le dernier posé. */
	public function testInPlaceBeforeTheTask(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eTask, $tools] = $this->createCalendar();

		$this->assertEquals([
			$tools['filet'] => [FALSE, NULL, 2, 20],
			$tools['bâche'] => [FALSE, NULL, NULL, NULL],
			$tools['arceau'] => [TRUE, 25, 40, NULL],
		], $this->getRemovable($this->getInput($eTask)), 'à sa place, avant ce que sa semaine pose après elle');

		$this->assertEquals([
			$tools['filet'] => [FALSE, NULL, 2, 20],
			$tools['voile'] => [FALSE, NULL, 3, NULL],
			$tools['bâche'] => [FALSE, NULL, NULL, NULL],
			$tools['arceau'] => [TRUE, 25, 40, NULL],
		], $this->getRemovable($this->getInput($eTask, ['week' => $this->getWeek(19)])), 'une semaine plus tard, après ce que la semaine 18 pose');

		$this->assertEquals([
			$tools['arceau'] => [TRUE, 25, 50, NULL],
			$tools['voile'] => [FALSE, NULL, 3, NULL],
			$tools['bâche'] => [FALSE, NULL, NULL, NULL],
		], $this->getRemovable($this->getInput($eTask, ['week' => $this->getWeek(20)])), 'la semaine 20 finie, le filet est parti et 10 arceaux de plus sont en place');

		$this->assertEquals([
			$tools['arceau'] => [TRUE, 25, NULL, NULL],
		], $this->getRemovable($this->getInput($eTask, ['week' => $this->getWeek(12)])), 'avant les poses, ce qu\'elle retire déjà reste coché');

	}

	/**
	 * Une répétition dit à chaque occurrence les 25 arceaux qu'elle retire en tout : la seconde les propose encore sur les 40
	 * posés, et aucune n'annonce l'autre comme un retrait à venir.
	 */
	public function testRepeatedRemoval(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tool => 40]);

		[$eTask, $eTaskNext] = array_map(fn(int $week) => $this->createTask(week: $this->getWeek($week)), [17, 18]);
		$this->setUses($this->createTask(week: $this->getWeek(20)), [], [$tool => NULL]);

		$this->setUses($eTask, [], [$tool => 25]);
		$this->setUses($eTaskNext, [], [$tool => 25]);

		$this->assertEquals([$tool => [TRUE, 25, 15, 20]], $this->getRemovable($this->getInput($eTaskNext, ['week' => $this->getWeek(18)])), 'le témoin, deux interventions sans répétition : la première a déjà retiré ses 25');

		$this->setRepeat($eTask, $eTaskNext);

		$this->assertEquals([$tool => [TRUE, 25, 40, 20]], $this->getRemovable($this->getInput($eTask, ['week' => $this->getWeek(17)])), 'la première occurrence');
		$this->assertEquals([$tool => [TRUE, 25, 40, 20]], $this->getRemovable($this->getInput($eTaskNext, ['week' => $this->getWeek(18)])), 'la seconde');
		$this->assertEquals([$tool => [TRUE, 25, 40, 20]], $this->getRemovable($this->getInput($eTaskNext, ['week' => $this->getWeek(19)])), 'la seconde, une semaine plus tard');

		$this->setUses($eTask, [], [$tool => NULL]);
		$this->setUses($eTaskNext, [], [$tool => NULL]);

		$this->assertEquals([$tool => [TRUE, NULL, 40, 20]], $this->getRemovable($this->getInput($eTask, ['week' => $this->getWeek(17)])), 'la première, qui retire tout');
		$this->assertEquals([$tool => [TRUE, NULL, NULL, 20]], $this->getRemovable($this->getInput($eTaskNext, ['week' => $this->getWeek(18)])), 'la seconde ne trouve plus rien en place');

	}

	/** Le retrait enregistré ne dépend ni de l'action choisie, ni d'une semaine : le formulaire le renvoie toujours. */
	public function testSavedRemovalStays(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eTask, $tools] = $this->createCalendar();

		$fertilisation = (string)$this->getAction(ACTION_FERTILISATION)['id'];

		$this->assertEquals([
			$tools['bâche'] => [FALSE, NULL, NULL, NULL],
			$tools['filet'] => [FALSE, NULL, 2, 20],
			$tools['arceau'] => [TRUE, 25, 40, NULL],
		], $this->getRemovable($this->getInput($eTask, ['action' => $fertilisation])), 'une autre action');

		foreach(['' => 'Non planifié', 'abc' => 'une semaine qui n\'en est pas une'] as $week => $label) {
			$this->assertEquals([
				$tools['arceau'] => [TRUE, 25, NULL, NULL],
			], $this->getRemovable($this->getInput($eTask, ['week' => (string)$week])), $label);
		}

		$this->assertEquals([
			$tools['filet'] => [FALSE, NULL, 2, 20],
			$tools['bâche'] => [FALSE, NULL, NULL, NULL],
			$tools['arceau'] => [TRUE, 25, 40, NULL],
		], $this->getRemovable($this->getInput($eTask, ['action' => ''])), 'une récolte, dont le formulaire ne poste pas l\'action');

	}

	/** Une création propose le matériel de la série de ses cultures, une seule. */
	public function testCreate(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[, $tools] = $this->createCalendar();

		$eCultivation = $this->getCultivation();
		$eCultivationSame = $this->createCultivation($eCultivation['series'], $this->createPlant());
		$eCultivationOther = $this->createCultivation($this->createSeries('Troisième série'));

		$expected = [
			$tools['filet'] => [FALSE, NULL, 2, 20],
			$tools['voile'] => [FALSE, NULL, 3, NULL],
			$tools['bâche'] => [FALSE, NULL, NULL, NULL],
			$tools['arceau'] => [FALSE, NULL, 15, NULL],
		];

		$getRemovable = fn(array $choices): ?array => $this->getRemovable(['status' => Task::TODO, 'cultivation' => array_map(strval(...), $choices)]);

		$this->assertEquals($expected, $getRemovable([$eCultivation['id']]), 'une culture, après le retrait de 25 arceaux de la même semaine');
		$this->assertEquals($expected, $getRemovable([$eCultivation['id'], $eCultivationSame['id']]), 'deux cultures de la même série');
		$this->assertEquals([], $getRemovable([$eCultivation['id'], $eCultivationOther['id']]), 'deux séries');
		$this->assertEquals([], $getRemovable([$eCultivation['id'], 'plant:'.$eCultivation['plant']['id']]), 'une espèce hors série avec la culture');
		$this->assertEquals([], $getRemovable([]), 'aucune culture');

	}

	/** Le matériel d'une série ne se lit que dans sa structure, par qui peut y planifier. */
	public function testNothingFromElsewhere(): void {

		if($this->requireDecor() === FALSE or $this->requireStructureForeign() === FALSE) {
			return;
		}

		[$eTask, $tools] = $this->createCalendar();

		$eCultivation = $this->getCultivation();

		$eCultivationForeign = $this->createCultivation($this->createSeries('Série d\'une autre structure'));
		$this->setUses($this->createTask($eCultivationForeign, week: $this->getWeek(14)), [$tools['ailleurs'] => 5]);

		// Sans build() ni CultivationLib : une ligne d'une autre structure, qu'aucun des deux ne laisserait poser
		Cultivation::model()->update($eCultivationForeign, ['structure' => $this->getStructureForeign()]);

		$inputs = [
			'une culture d\'une autre structure' => ['cultivation' => [(string)$eCultivationForeign['id']]],
			'cette culture après celle de la structure' => ['cultivation' => [(string)$eCultivation['id'], (string)$eCultivationForeign['id']]],
			'une intervention d\'une autre structure' => ['id' => (string)$this->createTaskForeign()['id']],
		];

		foreach($inputs as $label => $input) {

			$this->assertEquals(\NotAllowedAction::class, get_class($this->replayFields($input, new \stdClass())), $label);
			$this->assertEquals(\NotExpectedAction::class, get_class($this->replayFields($input, new \stdClass(), $this->createPlanner($this->getStructureForeign()))), $label.', pour un membre des deux');

		}

		// Les cultures d'une intervention enregistrée ne se choisissent pas : son matériel reste celui de sa série
		$this->assertEquals(
			[$tools['filet'], $tools['bâche'], $tools['arceau']],
			array_keys($this->getRemovable($this->getInput($eTask, ['cultivation' => [(string)$eCultivationForeign['id']]])) ?? []),
			'une culture postée avec une intervention enregistrée'
		);

		$users = [
			'un membre qui planifie' => [\ViewAction::class, $this->createPlanner()],
			'un membre au planning limité' => [\NotAllowedAction::class, $this->getUserByEmail('decor.f1.planning@example.org')],
			'un comptable' => [\NotAllowedAction::class, $this->getUserByEmail('decor.f1.comptable@example.org')],
			'un observateur' => [\NotAllowedAction::class, $this->getUserByEmail('decor.f1.observateur@example.org')],
		];

		foreach($users as $user => [$expected, $eUser]) {

			if($this->assertDecorPresent($eUser->notEmpty(), $user) === FALSE) {
				return;
			}

			foreach(['une création' => ['cultivation' => [(string)$eCultivation['id']]], 'une modification' => $this->getInput($eTask)] as $label => $input) {
				$this->assertEquals($expected, get_class($this->replayFields($input, new \stdClass(), $eUser)), $user.', '.$label);
			}

		}

		\structure\MemberLib::clearCache();

	}

	private function getUserByEmail(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	/**
	 * Un membre qui planifie sans être administrateur, dans la structure du décor et dans `$eStructureOther`, posé dans la
	 * mémoire de `MemberLib` : ses droits se lisent par la chaine du produit, sans adhésion écrite.
	 */
	private function createPlanner(\structure\Structure $eStructureOther = new \structure\Structure()): \user\User {

		$eUser = new \user\User(['id' => 910700 + ($eStructureOther['id'] ?? 0)]);
		$cMember = new \Collection();

		foreach([$this->eStructure, $eStructureOther] as $eStructure) {

			if($eStructure->notEmpty()) {

				$cMember[$eStructure['id']] = new \structure\Member([
					'structure' => $eStructure['id'],
					'visitedAt' => \Clock::datetime(),
					'role' => new \structure\Role([
						'admin' => FALSE,
						'accounting' => \structure\Role::DENIED,
						'accountingAnalyze' => FALSE,
						'selling' => FALSE,
						'planning' => \structure\Role::FULL,
						'productionAnalyze' => FALSE,
						'productionObserve' => FALSE,
						'commercialisationAnalyze' => FALSE,
					]),
				]);

			}

		}

		$property = new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
		$property->setValue(NULL, [$eUser['id'] => $cMember] + $property->getValue());

		return $eUser;

	}

	/**
	 * Deux cultures d'une même série sans « Partagé » font deux interventions, qui portent chacune ce qui a été saisi, le
	 * retrait comme la pose (décidé le 2026-12-26) : 15 arceaux retirés sur chacune en retirent 30.
	 */
	public function testTwoCultivationsRemoveTwice(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$eCultivation = $this->getCultivation();
		$eCultivationSame = $this->createCultivation($eCultivation['series'], $this->createPlant());

		$eTaskLaid = $this->createTask(week: $this->getWeek(14));
		$this->setUses($eTaskLaid, [$tool => 40]);

		$thrown = $this->replayPost('planning/taskWeek:doCreate', [
			'id' => (string)$this->eStructure['id'],
			'week' => $this->getWeek(18),
			'when' => $this->getWeek(18),
			'day' => '',
			'status' => Task::TODO,
			'category' => (string)$this->getCategoryCulture()['id'],
			'action' => (string)$this->getAction(ACTION_PLANTATION)['id'],
			'cultivation' => [(string)$eCultivation['id'], (string)$eCultivationSame['id']],
			'toolsRemoved' => [(string)$tool],
			'toolsQuantity' => [$tool => '15'],
			'description' => '',
		]);

		$this->assertTrue($thrown instanceof \ViewAction, 'les interventions sont créées : '.$this->describeThrown($thrown));

		$cTask = TaskLib::getBySeries($eCultivation['series']);

		$tasks = array_values($cTask->makeArray(fn(Task $eTask) => $eTask));

		if($this->assertEquals(3, count($tasks), 'une pose et deux retraits') === FALSE) {
			return;
		}

		foreach([1, 2] as $position) {
			$this->assertEquals([[$tool], [$tool => 15], [$tool]], $this->readUses($tasks[$position]));
		}

		$this->forgetTools();

		$this->assertEquals(
			[[$tool => 40], [$tool => 25], [$tool => 10]],
			array_values(\work\ToolLib::getInPlace($this->eStructure, $cTask)),
			'30 arceaux sont retirés'
		);

	}

}
?>

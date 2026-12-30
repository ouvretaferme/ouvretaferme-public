<?php
namespace work;

require_once __DIR__.'/../../../crop/sequence/test/RelativeScreenFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../planning/test/TaskFormFixture.php';

/**
 * « Matériel à retirer » joué dans son formulaire, celui d'une intervention et celui d'une étape d'itinéraire : ce que la
 * page rend, ce que les scripts livrés en font quand on coche, saisit ou change la semaine (`ScreenNodeFixture`), et ce
 * que la base garde de ce que le formulaire enverrait alors.
 *
 * Ce que la route propose est dans `series\TaskToolsRemovable`. L'aspect du bloc se juge dans Chrome.
 *
 * Lancement : dev/test package=work file=ToolRemovalForm
 */
class ToolRemovalFormTest extends \series\TaskToolsFixtureTest {

	use \structure\PageReplayFixture;
	use \planning\TaskFormFixture;
	use \sequence\RelativeScreenFixture;

	/** Ce que les scénarios lisent du bloc, après qu'il s'est affiché. */
	private const string BLOCK = <<<'JS'

		const form = get("form");
		const start = () => form.querySelectorAll("[data-work-tool-removal]").forEach(node => run(node, "WorkToolRemoval.start(this)"));

		const getRow = tool => get(`[data-work-tool-removable="${tool}"]`);
		const getBox = tool => getRow(tool).querySelector("input[type=checkbox]");
		const getNumber = tool => getRow(tool).querySelector("input[type=number]");

		// Le nombre affiché quand la case est cochée, null sinon, et ce que l'écran dit rester
		const read = tool => [
			getBox(tool).checked && getNumber(tool).disabled === false ? getNumber(tool).value : null,
			(left => (left === null || left.classList.contains("hide")) ? null : left.textContent)(getRow(tool).querySelector("[data-work-tool-left]"))
		];

		const isOpen = () => {

			const opened = get('[data-wrapper="toolsRemoved"]').classList.contains("hide") === false;

			if(opened !== get("[data-work-tool-removal-link]").classList.contains("hide")) {
				throw new Error("Le bloc et son lien se montrent ensemble, ou ni l'un ni l'autre");
			}

			return opened;

		};

		const getPosted = () => run(form, "return new URLSearchParams(new FormData(this)).toString();");
		const getBodies = () => requests.map(({url, body}) => [url, ...["id", "action", "week"].map(name => body.get(name)), body.getAll("cultivation[]")]);

		start();

		JS;

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_FERTILISATION));
	}

	private function getWeek(int $week): string {
		return $this->getSeason().'-W'.$week;
	}

	private function replay(string $request, string $method, array $input): \stdClass {

		$this->forgetTools();

		$data = new \stdClass();
		$thrown = $this->replayPage($request, NULL, $method, \user\ConnectionLib::getOnline(), $input + [
			'structure' => (string)$this->eStructure['id'],
		], data: $data, rethrow: TRUE);

		$this->assertTrue($thrown instanceof \ViewAction, $request.' se rend : '.$this->describeThrown($thrown));

		return $data;

	}

	/** Le formulaire de modification, d'une intervention ou d'une étape. */
	private function renderUpdate(\series\Task|\sequence\Flow $e): string {

		$input = ['id' => (string)$e['id']];

		if($e instanceof \series\Task) {

			$data = $this->replay('series/task:update', 'GET', $input);
			$panel = new \series\TaskUi()->update($data->e, $data->cActionShortcut, $data->weeks, $data->when, $data->days, $data->date, $data->unplanned, $data->cTaskImplantation);

		} else {

			$data = $this->replay('sequence/flow:update', 'GET', $input);
			$panel = new \sequence\FlowUi()->update($data->eSequence, $data->e, $data->cAction, $data->cFlowImplantation);

		}

		return '<div id="'.$panel->id.'">'.$panel->dialogOpen.$panel->body.$panel->dialogClose.'</div>';

	}

	/** La réponse de `getFields` à une autre semaine ou une autre action, « Plantation » sinon. */
	private function getFieldsAnswer(\series\Task|\sequence\Flow $e, array $input): array {

		$file = ($e instanceof \series\Task) ? 'series/task' : 'sequence/flow';

		return $this->getScreenAnswer($file, 'getFields', (array)$this->replay($file.':getFields', 'POST', $input + [
			'id' => (string)$e['id'],
			'action' => (string)$this->getAction(ACTION_PLANTATION)['id']
		]));

	}

	private function playUpdate(\series\Task|\sequence\Flow $e, array $answers, string $scenario): array {

		$form = $this->renderUpdate($e);

		if($e instanceof \series\Task) {
			return $this->playTaskForm($form, $answers, self::BLOCK.$scenario) ?? [];
		}

		return $this->playScreen(
			['framework/util/static/js/form.js', 'crop/sequence/static/js/relative.js', 'production/work/static/js/tool.js', 'crop/sequence/static/js/flow.js'],
			['form' => $form],
			$answers,
			'document.body.innerHTML = screens.form;'.self::BLOCK.$scenario
		) ?? [];

	}

	/** Envoie ce que le formulaire posterait, `$posted`, et rend ce que la base porte alors. */
	private function send(\series\Task|\sequence\Flow $e, string $posted): array {

		parse_str($posted, $input);

		$this->forgetTools();

		[$path, $action] = ($e instanceof \series\Task) ? ['series/task:doUpdate', \BackAction::class] : ['sequence/flow:doUpdate', \ViewAction::class];

		$thrown = $this->replayPost($path, $input);

		$this->assertTrue($thrown instanceof $action, 'le formulaire s\'enregistre : '.$this->describeThrown($thrown));

		return $this->readUses($e);

	}

	/**
	 * Cinq matériels d'une même intervention, `[id]` : 25 retirés sur 40, tout, 40 quand 25 seulement sont en place, 5 quand
	 * plus rien ne l'est, et le dernier qu'elle pose.
	 */
	private function createUses(\series\Task|\sequence\Flow $eElementBefore, \series\Task|\sequence\Flow $e): array {

		$tools = array_map(fn() => $this->createTool()['id'], range(1, 5));

		$this->setUses($eElementBefore, [$tools[0] => 40, $tools[1] => 3, $tools[2] => 25]);
		$this->setUses($e, [$tools[4] => 7], [$tools[0] => 25, $tools[1] => NULL, $tools[2] => 40, $tools[3] => 5]);

		return $tools;

	}

	/** Un formulaire renvoyé sans qu'on touche au retrait le garde, même après une autre semaine ou une autre action. */
	public function testSentBack(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eSequence = $this->getSequence();
		$eCrop = $this->getCrops($eSequence)->first();

		$elements = [
			'une intervention' => [$this->createTask(week: $this->getWeek(14)), $this->createTask(week: $this->getWeek(18)), $this->getWeek(20)],
			'une étape d\'itinéraire' => [$this->createFlow($eSequence, $eCrop, weekOnly: 14), $this->createFlow($eSequence, $eCrop, weekOnly: 18), '20']
		];

		$fertilisation = (string)$this->getAction(ACTION_FERTILISATION)['id'];

		foreach($elements as $label => [$eElementBefore, $e, $week]) {

			$tools = $this->createUses($eElementBefore, $e);
			$saved = $this->readUses($e);

			$answers = [
				'moved' => $this->getFieldsAnswer($e, ['week' => $week]),
				'other' => $this->getFieldsAnswer($e, ['week' => $week, 'action' => $fertilisation]),
				'back' => $this->getFieldsAnswer($e, ['week' => $week])
			];

			$removal = [['25', '15 sur 40 restent en place'], ['3', NULL], ['25', NULL], ['5', NULL]];

			$result = $this->playUpdate($e, $answers, '

				const tools = '.json_encode(array_slice($tools, 0, 4)).';
				const seen = [[tools.map(read), getPosted()]];

				for(const html of [answers.moved.toolsRemoved, answers.other.toolsRemoved, answers.back.toolsRemoved]) {
					get("[data-ref=toolsRemoved]").innerHTML = html;
					start();
					seen.push([tools.map(read), getPosted()]);
				}

				return seen;

			');

			foreach(['à l\'ouverture', 'une autre semaine', 'une autre action', 'retour à la sienne'] as $position => $step) {
				$this->assertEquals($removal, $result[$position][0] ?? NULL, $label.', '.$step.', ce que l\'écran montre');
				$this->assertEquals($saved, $this->send($e, $result[$position][1] ?? ''), $label.', '.$step.', ce que la base garde');
			}

		}

	}

	/**
	 * Une case cochée retire tout ce qui est en place, sans dire de nombre. Un nombre plus petit ne retire que lui, et
	 * l'écran dit ce qui reste. Une case décochée ne retire plus rien.
	 */
	public function testChecked(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$tool, $toolNone, $toolKept] = array_map(fn() => $this->createTool()['id'], range(1, 3));

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tool => 40, $toolNone => NULL, $toolKept => 2]);

		$eTask = $this->createTask(week: $this->getWeek(18));

		$gestures = [
			'cocher retire tout' => ['click(getBox(tool)); click(getBox(toolNone));', [['40', NULL], ['', NULL]], [[$tool, $toolNone], NULL, [$tool, $toolNone]]],
			'39 en laisse un' => ['click(getBox(tool)); type(getNumber(tool), "39");', [['39', '1 sur 40 reste en place'], [NULL, NULL]], [[$tool], [$tool => 39], [$tool]]],
			'15 en laisse 25' => ['click(getBox(tool)); type(getNumber(tool), "15");', [['15', '25 sur 40 restent en place'], [NULL, NULL]], [[$tool], [$tool => 15], [$tool]]],
			'40 retire tout' => ['click(getBox(tool)); type(getNumber(tool), "15"); type(getNumber(tool), "40");', [['40', NULL], [NULL, NULL]], [[$tool], NULL, [$tool]]],
			'un nombre d\'un matériel jamais compté' => ['click(getBox(toolNone)); type(getNumber(toolNone), "6");', [[NULL, NULL], ['6', NULL]], [[$toolNone], [$toolNone => 6], [$toolNone]]],
			'décocher ne retire plus rien' => ['click(getBox(tool)); type(getNumber(tool), "15"); click(getBox(tool));', [[NULL, NULL], [NULL, NULL]], [[], NULL, NULL]],
		];

		foreach($gestures as $label => [$gesture, $shown, $saved]) {

			$this->setUses($eTask, []);

			[$shownPlayed, $posted] = $this->playUpdate($eTask, [], '
				const [tool, toolNone] = '.json_encode([$tool, $toolNone]).';
				'.$gesture.'
				return [[tool, toolNone].map(read), getPosted()];
			') + [NULL, ''];

			$this->assertEquals($shown, $shownPlayed, $label.', à l\'écran');
			$this->assertEquals($saved, $this->send($eTask, $posted), $label.', en base');

		}

		$this->setUses($eTask, [], [$tool => 15, $toolKept => 1]);

		[$posted] = $this->playUpdate($eTask, [], 'click(getBox('.$tool.')); return [getPosted()];') + [''];

		$this->assertEquals([[$toolKept], [$toolKept => 1], [$toolKept]], $this->send($eTask, $posted), 'décocher un retrait enregistré ne touche pas l\'autre');

	}

	/**
	 * La seconde occurrence d'une répétition qui retire 25 arceaux sur 40 : renvoyée telle quelle elle garde ses 25, et le
	 * reste annoncé tient compte de ce que la première a déjà retiré.
	 */
	public function testRepeated(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tool => 40]);

		[$eTask, $eTaskNext] = array_map(fn(int $week) => $this->createTask(week: $this->getWeek($week)), [17, 18]);
		$this->setUses($eTask, [], [$tool => 25]);
		$this->setRepeat($eTask, $eTaskNext);

		$gestures = [
			'à l\'ouverture' => ['', ['25', '15 sur 40 restent en place'], [$tool => 25]],
			'25 saisi de nouveau' => ['type(getNumber(tool), "25");', ['25', '15 sur 40 restent en place'], [$tool => 25]],
			'30' => ['type(getNumber(tool), "30");', ['30', '10 sur 40 restent en place'], [$tool => 30]],
			'moins que la première' => ['type(getNumber(tool), "10");', ['10', '15 sur 40 restent en place'], [$tool => 10]],
			'40' => ['type(getNumber(tool), "40");', ['40', NULL], NULL],
		];

		foreach($gestures as $label => [$gesture, $shown, $quantities]) {

			$this->setUses($eTaskNext, [], [$tool => 25]);

			[$shownPlayed, $posted] = $this->playUpdate($eTaskNext, [], '
				const tool = '.$tool.';
				'.$gesture.'
				return [read(tool), getPosted()];
			') + [NULL, ''];

			$this->assertEquals($shown, $shownPlayed, $label.', à l\'écran');
			$this->assertEquals([[$tool], $quantities, [$tool]], $this->send($eTaskNext, $posted), $label.', en base');

		}

	}

	/** Sous chaque matériel en place, l'intervention qui le retire plus tard : faite ou prévue, et son année si elle change. */
	public function testRemovedLater(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$toolDone, $toolNext, $toolNone] = array_map(fn() => $this->createTool()['id'], range(1, 3));

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$toolDone => 40, $toolNext => 3, $toolNone => 2]);

		$eTask = $this->createTask(week: $this->getWeek(18));
		$eTaskDone = $this->createTask(week: $this->getWeek(21));

		$this->setUses($eTaskDone, [], [$toolDone => NULL]);
		$this->setUses($this->createTask(week: ($this->getSeason() + 1).'-W02'), [], [$toolNext => NULL]);

		// En direct : seule la semaine où ce retrait est fait compte ici
		\series\Task::model()->update($eTaskDone, ['status' => \series\Task::DONE, 'doneWeek' => $this->getWeek(20)]);

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$this->renderUpdate($eTask).'</body></html>', LIBXML_NOERROR);

		$getNote = fn(int $tool): ?string => (($node = $document->querySelector('[data-work-tool-removable="'.$tool.'"] .util-annotation:not([data-work-tool-left])')) === NULL) ?
			NULL :
			str_replace("\u{A0}", ' ', $node->textContent);

		$this->assertEquals(['retiré en s20', 'retrait prévu en s2, '.($this->getSeason() + 1), NULL], array_map($getNote, [$toolDone, $toolNext, $toolNone]));

	}

	/**
	 * Une demande en panne laisse le bloc de l'ancienne semaine, et choisir de nouveau la même le redemande, que ce soit la
	 * semaine ou l'action qui l'ait demandé. La panne d'une demande dépassée ne fait pas ignorer la réponse de la dernière,
	 * même quand les deux demandent la même chose.
	 */
	public function testNetworkCut(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$tool, $toolLate] = [$this->createTool()['id'], $this->createTool()['id']];

		$eSequence = $this->getSequence();
		$eCrop = $this->getCrops($eSequence)->first();
		$plantation = $this->getAction(ACTION_PLANTATION)['id'];

		$elements = [
			'une intervention' => [
				fn(int $week) => $this->createTask(week: $this->getWeek($week)),
				[$this->getWeek(20), $this->getWeek(25)],
				'planned[week]',
				'run(form, "PlanningTaskAction.loadRemovable(this)")',
				'run(form, "PlanningTaskAction.fields(this, {value: '.$plantation.'})")'
			],
			'une étape d\'itinéraire' => [
				fn(int $week) => $this->createFlow($eSequence, $eCrop, weekOnly: $week),
				['20', '25'],
				'weekOnlyWeek',
				'run(form, "Flow.loadRemovable(this)")',
				'click(get(`input[data-action="flow-write-action-change"][value="'.$plantation.'"]`))'
			],
		];

		foreach($elements as $label => [$create, [$week, $weekOther], $field, $chooseWeek, $chooseAction]) {

			$this->setUses($create(14), [$tool => 40]);
			$this->setUses($create(19), [$toolLate => 5]);

			$e = $create(18);

			$answers = ['fields' => $this->getFieldsAnswer($e, ['week' => $week])];
			$getTools = 'const getTools = () => [...form.querySelectorAll("[data-work-tool-removable]")].map(row => Number(row.dataset.workToolRemovable)).sort((a, b) => a - b);';

			$result = $this->playUpdate($e, $answers, $getTools.'

				get(`[name="'.$field.'"]`).value = "'.$week.'";

				'.$chooseWeek.';
				await cut(0);

				'.$chooseWeek.';
				await cut(1);

				'.$chooseAction.';
				await cut(2);

				const seen = [getTools()];

				'.$chooseWeek.';
				await answer(3, answers.fields);

				return [...seen, getTools(), requests.length];

			');

			$this->assertEquals([[$tool], [$tool, $toolLate], 4], $result, $label);

			$result = $this->playUpdate($e, $answers, $getTools.'

				const week = get(`[name="'.$field.'"]`);

				week.value = "'.$week.'";
				'.$chooseAction.';

				week.value = "'.$weekOther.'";
				'.$chooseWeek.';

				week.value = "'.$week.'";
				'.$chooseWeek.';

				await cut(0);
				await answer(2, answers.fields);

				return [getTools(), requests.length];

			');

			$this->assertEquals([[$tool, $toolLate], 3], $result, $label.', la panne d\'une demande dépassée');

		}

	}

	/** Le bloc se montre seul quand l'intervention est sans doute là pour retirer, et derrière un lien sinon. */
	public function testOpened(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTool = $this->createTool();
		$eToolOwn = $this->createTool();

		// Sans build() : le cas demande un matériel de l'action de l'intervention, que le décor ne lui donne pas
		Tool::model()->update($eToolOwn, ['action' => $this->getAction(ACTION_PLANTATION)]);

		[$tool, $toolOwn] = [$eTool['id'], $eToolOwn['id']];

		$eTaskLaid = $this->createTask(week: $this->getWeek(14));
		$eTask = $this->createTask(week: $this->getWeek(18));

		$play = fn(string $scenario): array => $this->playUpdate($eTask, [], $scenario);

		$this->assertEquals(0, $play('return [document.querySelectorAll("[data-work-tool-removal]").length];')[0] ?? NULL, 'rien en place, ni bloc ni lien');

		$this->setUses($eTaskLaid, [$tool => 40]);
		$this->assertEquals([FALSE, TRUE], $play('const seen = [isOpen()]; click(get("[data-work-tool-removal-open]")); return [...seen, isOpen()];'), 'du matériel d\'une autre action : le lien, puis le bloc');

		$this->setUses($eTask, [], [$tool => 15]);
		$this->assertEquals([TRUE], $play('return [isOpen()];'), 'un retrait enregistré');

		$this->setUses($eTask, []);
		$this->setUses($eTaskLaid, [$toolOwn => 40]);
		$this->assertEquals([TRUE], $play('return [isOpen()];'), 'du matériel de l\'action en place');

		$this->setUses($eTask, [$tool => 3]);
		$this->assertEquals([FALSE], $play('return [isOpen()];'), 'du matériel de l\'action en place, quand l\'intervention en pose');

	}

	/** Une autre semaine redemande le seul bloc, et ce qui était coché ou saisi y reste. */
	public function testAnotherWeek(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$tool, $toolLate, $toolGone] = array_map(fn() => $this->createTool()['id'], range(1, 3));

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tool => 40, $toolGone => 2]);
		$this->setUses($this->createTask(week: $this->getWeek(19)), [$toolLate => 5], [$toolGone => NULL]);

		$eTask = $this->createTask(week: $this->getWeek(18));

		$getWhen = fn(int $week) => $this->getScreenAnswer('planning/taskDay', 'getWhen', (array)$this->replay('planning/taskDay:getWhen', 'POST', [
			'id' => (string)$this->eStructure['id'],
			'week' => $this->getWeek($week),
			'status' => \series\Task::TODO,
			'property' => 'planned',
			'task' => (string)$eTask['id'],
		]));

		$answers = [
			'when' => $getWhen(20),
			'fields' => $this->getFieldsAnswer($eTask, ['week' => $this->getWeek(20)]),
			'unplanned' => $this->getFieldsAnswer($eTask, ['week' => '']),
		];

		$plantation = (string)$this->getAction(ACTION_PLANTATION)['id'];
		$getRequest = fn(string $week) => ['/series/task:getFields', (string)$eTask['id'], $plantation, $week, []];

		$result = $this->playUpdate($eTask, $answers, '

			const [tool, toolLate, toolGone] = '.json_encode([$tool, $toolLate, $toolGone]).';
			const getTools = () => [...form.querySelectorAll("[data-work-tool-removable]")].map(row => Number(row.dataset.workToolRemovable));

			click(getBox(tool));
			type(getNumber(tool), "15");
			click(getBox(toolGone));

			run(document.body, "PlanningTaskCreateWhen.select(\"'.$this->getWeek(20).'\")");
			await answer(0, answers.when);

			const moved = getBodies().slice(1);
			await answer(1, answers.fields);

			const seen = [moved, getTools(), read(tool)];

			click(get("[data-planning-task-create-unplanned]"));
			await answer(2, answers.unplanned);

			return [...seen, getBodies().slice(2), form.querySelectorAll("[data-work-tool-removable]").length];

		');

		$this->assertEquals([$getRequest($this->getWeek(20))], $result[0] ?? NULL, 'la semaine choisie redemande le bloc, une fois');
		$this->assertEquals([$toolLate, $tool], $result[1] ?? NULL, 'ce qui est en place la semaine 20');
		$this->assertEquals(['15', '25 sur 40 restent en place'], $result[2] ?? NULL, 'la case et le nombre restent');
		$this->assertEquals([$getRequest('')], $result[3] ?? NULL, '« Non planifié » demande le bloc sans semaine');
		$this->assertEquals(0, $result[4] ?? NULL, 'sans semaine, rien n\'est en place');

	}

	/** « Par rapport à… » écrit la semaine sans passer par le calendrier : le bloc suit l'écart saisi. */
	public function testRelativeWeek(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$tool, $toolLate] = [$this->createTool()['id'], $this->createTool()['id']];

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tool => 40]);
		$this->setUses($this->createTask(actionFqn: ACTION_FERTILISATION, week: $this->getWeek(19)), [$toolLate => 5]);

		$eTask = $this->createTask(actionFqn: ACTION_FERTILISATION, week: $this->getWeek(18));
		$fertilisation = (string)$this->getAction(ACTION_FERTILISATION)['id'];

		$result = $this->playRelative(
			['production/work/static/js/tool.js', 'production/planning/static/js/planning.js'],
			// Sans la couleur de l'action, que le champ pose au rendu : le banc n'a pas de style
			str_replace('PlanningTaskAction.start(this);', '', $this->renderUpdate($eTask)),
			['fields' => $this->getFieldsAnswer($eTask, ['week' => $this->getWeek(20), 'action' => $fertilisation])],
			self::BLOCK.'

				openRelative();
				setGap("6", "after");
				await answer(requests.length - 1, answers.fields);

				return [getBodies(), [...form.querySelectorAll("[data-work-tool-removable]")].map(row => Number(row.dataset.workToolRemovable))];

			'
		);

		$this->assertEquals([
			array_map(fn(int $week) => ['/series/task:getFields', (string)$eTask['id'], $fertilisation, $this->getWeek($week), []], [18, 20]),
			[$toolLate, $tool]
		], $result, 'à l\'ouverture du tiroir, puis six semaines après la plantation de la semaine 14');

	}

	/** À la création, le bloc suit les cultures choisies, et rien ne se demande sans elles. */
	public function testCultivationsChosen(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tool => 40]);

		$eCultivation = $this->getCultivation();
		$plantation = (string)$this->getAction(ACTION_PLANTATION)['id'];

		$data = $this->replay('planning/taskWeek:create', 'GET', [
			'id' => (string)$this->eStructure['id'],
			'week' => $this->getWeek(18),
			'status' => \series\Task::TODO,
			'action' => $plantation,
			'origin' => 'serie',
			'series' => (string)$eCultivation['series']['id'],
		]);

		$panel = new \planning\TaskCreateUi()->create($data->eStructure, $data->page, $data->week, $data->when, $data->weeks, $data->eTask, $data->eCategoryAction, $data->cActionShortcut, $data->date, $data->status, $data->days, $data->cUserTime, post: $data->post);

		$answers = [
			'fields' => $this->getScreenAnswer('series/task', 'getFields', (array)$this->replay('series/task:getFields', 'POST', [
				'action' => $plantation,
				'week' => $this->getWeek(18),
				'cultivation' => [(string)$eCultivation['id']],
			])),
		];

		$result = $this->playTaskForm($panel->dialogOpen.$panel->body.$panel->dialogClose, $answers, '

			const form = get("form");
			const choice = get("[data-planning-task-choice]");
			const update = () => run(choice, "PlanningTaskChoice.update(this)");
			const getAsked = () => requests.filter(({url}) => url === "/series/task:getFields").map(({body}) => [body.get("week"), body.getAll("cultivation[]")]);
			const count = () => form.querySelectorAll("[data-work-tool-removable]").length;

			update();
			const asked = getAsked();
			await answer(requests.findIndex(({url}) => url === "/series/task:getFields"), answers.fields);
			const chosen = count();

			form.querySelectorAll("input[name=\"cultivation[]\"]").forEach(input => { input.value = ""; });
			update();

			return [asked, chosen, getAsked().length, count()];

		');

		$this->assertEquals([[[$this->getWeek(18), [(string)$eCultivation['id']]]], 1, 1, 0], $result, 'le matériel en place dans la série, puis plus rien sans culture');

	}

	/**
	 * Deux cultures d'une série font deux interventions, qui retirent chacune le nombre saisi : le reste annoncé les compte
	 * toutes les deux. « Partagé » n'en fait qu'une, comme une culture seule (`TaskCreateLib::createCollection()`).
	 */
	public function testCultivationsCounted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tool = $this->createTool()['id'];

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tool => 40]);

		$eCultivation = $this->getCultivation();
		$cultivations = [(string)$eCultivation['id'], (string)$this->createCultivation($eCultivation['series'], $this->createPlant())['id']];

		$plantation = (string)$this->getAction(ACTION_PLANTATION)['id'];

		$data = $this->replay('planning/taskWeek:create', 'GET', [
			'id' => (string)$this->eStructure['id'],
			'week' => $this->getWeek(18),
			'status' => \series\Task::TODO,
			'action' => $plantation,
			'origin' => 'serie',
			'series' => (string)$eCultivation['series']['id'],
		]);

		$panel = new \planning\TaskCreateUi()->create($data->eStructure, $data->page, $data->week, $data->when, $data->weeks, $data->eTask, $data->eCategoryAction, $data->cActionShortcut, $data->date, $data->status, $data->days, $data->cUserTime, post: $data->post);

		$answers = [];

		foreach(['two' => $cultivations, 'one' => [$cultivations[0]]] as $name => $chosen) {

			$answers[$name] = [
				'/series/task:getFields' => $this->getScreenAnswer('series/task', 'getFields', (array)$this->replay('series/task:getFields', 'POST', [
					'action' => $plantation,
					'week' => $this->getWeek(18),
					'cultivation' => $chosen,
				])),
				'/planning/taskDay:getCultivationFields' => $this->getScreenAnswer('planning/taskDay', 'getCultivationFields', (array)$this->replay('planning/taskDay:getCultivationFields', 'POST', [
					'id' => (string)$this->eStructure['id'],
					'week' => $this->getWeek(18),
					'action' => $plantation,
					'category' => (string)$this->getCategoryCulture()['id'],
					'cultivation' => $chosen,
				])),
			];

		}

		$result = $this->playTaskForm($panel->dialogOpen.$panel->body.$panel->dialogClose, $answers, self::BLOCK.'

			const tool = '.$tool.';
			const update = () => run(get("[data-planning-task-choice]"), "PlanningTaskChoice.update(this)");

			// Répond à toutes les demandes parties depuis la dernière fois
			let answered = 0;
			const receive = async name => {
				for(; answered < requests.length; answered++) {
					await answer(answered, answers[name][requests[answered].url]);
				}
				start();
			};

			const share = (cultivation, value) => click(get(`input[name="shared[${cultivation}]"][value="${value}"]`));

			const [first, second] = '.json_encode($cultivations).';
			const seen = {};

			update();
			await receive("two");

			click(getBox(tool));
			seen["tout"] = read(tool);

			type(getNumber(tool), "15");
			seen["15 pour deux"] = read(tool);

			type(getNumber(tool), "25");
			seen["25 pour deux"] = read(tool);

			type(getNumber(tool), "15");
			share(first, 1);
			seen["une seule partagée"] = read(tool);

			share(second, 1);
			seen["partagé"] = read(tool);

			await receive("two");
			seen["partagé, la réponse reçue"] = read(tool);

			share(first, 0);
			share(second, 0);
			await receive("two");
			seen["plus partagé"] = read(tool);

			const removed = Array.from(document.querySelectorAll("input[name=\"cultivation[]\"]")).find(input => input.value === second);
			removed.value = "";
			update();
			seen["une culture, avant la réponse"] = read(tool);

			await receive("one");
			seen["une culture"] = read(tool);

			removed.value = second;
			update();
			await receive("two");
			seen["deux de nouveau"] = read(tool);

			return seen;

		');

		$this->assertEquals([
			'tout' => ['40', NULL],
			'15 pour deux' => ['15', '10 sur 40 restent en place'],
			'25 pour deux' => ['25', NULL],
			'une seule partagée' => ['15', '10 sur 40 restent en place'],
			'partagé' => ['15', '25 sur 40 restent en place'],
			'partagé, la réponse reçue' => ['15', '25 sur 40 restent en place'],
			'plus partagé' => ['15', '10 sur 40 restent en place'],
			'une culture, avant la réponse' => ['15', '25 sur 40 restent en place'],
			'une culture' => ['15', '25 sur 40 restent en place'],
			'deux de nouveau' => ['15', '10 sur 40 restent en place'],
		], $result);

	}

	/** La dernière demande l'emporte, dans quelque ordre que les réponses arrivent, et rien ne se redemande pour rien. */
	public function testLatest(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$tool, $toolLate] = [$this->createTool()['id'], $this->createTool()['id']];

		$this->setUses($this->createTask(week: $this->getWeek(14)), [$tool => 40]);
		$this->setUses($this->createTask(week: $this->getWeek(19)), [$toolLate => 5]);

		$eTask = $this->createTask(week: $this->getWeek(18));

		$fertilisation = (string)$this->getAction(ACTION_FERTILISATION)['id'];

		$answers = [
			'late' => $this->getFieldsAnswer($eTask, ['week' => $this->getWeek(20)]),
			'action' => $this->getFieldsAnswer($eTask, ['week' => $this->getWeek(18), 'action' => $fertilisation]),
		];

		$result = $this->playUpdate($eTask, $answers, '

			const getTools = () => [...form.querySelectorAll("[data-work-tool-removable]")].map(row => Number(row.dataset.workToolRemovable));
			const load = week => {
				get("input[name=\"planned[week]\"]").value = week;
				run(form, "PlanningTaskAction.loadRemovable(this)");
			};

			load("'.$this->getWeek(20).'");
			load("'.$this->getWeek(20).'");
			const once = requests.length;

			load("'.$this->getWeek(18).'");
			run(form, "PlanningTaskAction.fields(this, {value: '.$fertilisation.'})");

			await answer(2, answers.action);
			const last = getTools();
			await answer(0, answers.late);
			const late = getTools();

			// Une autre action, puis une autre semaine avant que ses champs arrivent
			load("'.$this->getWeek(20).'");
			await answer(3, answers.late);

			get("input[name=\"planned[week]\"]").value = "'.$this->getWeek(18).'";
			run(form, "PlanningTaskAction.fields(this, {value: '.$fertilisation.'})");
			load("'.$this->getWeek(20).'");
			await answer(4, answers.action);

			return [once, last, late, getTools()];

		');

		$this->assertEquals([1, [$tool], [$tool], [$toolLate, $tool]], $result, 'une demande pour la même semaine, puis la dernière réponse seule');

	}

}
?>

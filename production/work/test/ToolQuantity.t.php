<?php
namespace work;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../planning/test/TaskFormFixture.php';

/**
 * Le nombre de chaque matériel d'une intervention sur les écrans : le champ qui précède chaque matériel choisi, dans
 * l'intervention d'une série comme dans celle d'un itinéraire, et « 40 × Arceau » dans la série, l'itinéraire, la fiche,
 * la Semaine et son PDF.
 *
 * Ce que ces formulaires postent et ce que la base en garde est dans `series\TaskTools` et `sequence\FlowTools`.
 *
 * Lancement : dev/test package=work file=ToolQuantity
 */
class ToolQuantityTest extends \series\TaskToolsFixtureTest {

	use \structure\PageReplayFixture;
	use \planning\TaskFormFixture;

	// Ce qu'une copie de structure importée pourrait avoir à la place d'un nombre
	const string MARKUP = '<b>1</b>';

	private function requireDecor(): bool {
		return ($this->requireMember() and $this->requireAction(ACTION_PLANTATION) and $this->requireAction(ACTION_FERTILISATION));
	}

	/**
	 * Une page telle que la route la prépare et que sa vue la rend, sans le gabarit du site. `$name` est le nom de la
	 * vue, et `$request` l'adresse de la page.
	 */
	private function getScreen(string $request, string $file, string $name, string $method, array $input): \Dom\HTMLDocument {
		return $this->parse($this->renderScreen($request, $file, $name, $method, $input));
	}

	private function renderScreen(string $request, string $file, string $name, string $method, array $input): string {

		$this->forgetTools();

		$data = new \stdClass();
		$thrown = $this->replayPage($request, NULL, $method, \user\ConnectionLib::getOnline(), $input, data: $data, rethrow: TRUE);

		if($this->assertTrue($thrown instanceof \ViewAction, $request.' se rend : '.$this->describeThrown($thrown)) === FALSE) {
			return '';
		}

		$view = $this->getView($file, $name);

		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		$level = ob_get_level();
		ob_start();

		try {

			$output = new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
			$h = ob_get_contents();

		} finally {
			while(ob_get_level() > $level) {
				ob_end_clean();
			}
		}

		if($output instanceof \Panel) {
			$h .= $output->dialogOpen.$output->body.$output->dialogClose;
		}

		if($template instanceof \AjaxTemplate) {
			foreach(new \ReflectionProperty(\AjaxTemplate::class, 'jsonOutput')->getValue($template) as $value) {
				$h .= is_string($value) ? $value : '';
			}
		}

		return $h;

	}

	private function parse(string $h): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$h.'</body></html>', LIBXML_NOERROR);
	}

	/**
	 * Le nombre écrit dans le champ de chaque matériel choisi, par identifiant ; NULL pour un matériel sans champ.
	 */
	private function getFields(\Dom\HTMLDocument $document): array {

		$fields = [];

		foreach($document->querySelectorAll('[data-wrapper~="tools"] .autocomplete-item') as $item) {

			$tool = (int)$item->getAttribute('data-value');
			$input = $item->querySelector('input[name="toolsQuantity['.$tool.']"]');

			$this->assertTrue($input === NULL or $input->hasAttribute('disabled') === FALSE, 'le champ d\'un matériel choisi se poste');

			$fields[$tool] = $input?->getAttribute('value') ?? ($input === NULL ? NULL : '');

		}

		ksort($fields);

		return $fields;

	}

	/** Le texte de chaque matériel qu'un écran affiche, dans l'ordre alphabétique, avec des espaces simples. */
	private function getNames(\Dom\HTMLDocument $document, string $selector): array {

		$names = [];

		foreach($document->querySelectorAll($selector) as $node) {
			$names[] = $this->getText($node);
		}

		sort($names);

		return $names;

	}

	private function getText(\Dom\Element $element): string {
		return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $element->textContent));
	}

	/**
	 * Quatre matériels qu'une intervention pose : 40 du premier, 0 du deuxième, un troisième sans nombre et un plateau.
	 *
	 * @return array{0: Tool, 1: Tool, 2: Tool, 3: Tool}
	 */
	private function createTools(): array {
		return [$this->createTool(), $this->createTool(), $this->createTool(), $this->createTool('tray')];
	}

	private function setQuantities(\series\Task|\sequence\Flow $e, array $tools): void {

		[$eTool, $eToolZero, $eToolNone, $eToolTray] = $tools;

		$this->setUses($e, [$eTool['id'] => 40, $eToolZero['id'] => 0, $eToolNone['id'] => NULL, $eToolTray['id'] => NULL]);

	}

	private function getFieldsExpected(array $tools): array {

		[$eTool, $eToolZero, $eToolNone, $eToolTray] = $tools;

		return [$eTool['id'] => '40', $eToolZero['id'] => '0', $eToolNone['id'] => '', $eToolTray['id'] => NULL];

	}

	private function getNamesExpected(array $tools): array {

		[$eTool, $eToolZero, $eToolNone, $eToolTray] = $tools;

		$names = ['40 × '.$eTool['name'], '0 × '.$eToolZero['name'], $eToolNone['name'], $eToolTray['name']];
		sort($names);

		return $names;

	}

	/** « Modifier l'intervention » d'une série rend chaque nombre là où il se corrige, et sous lui le refus d'un nombre. */
	public function testTaskFields(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tools = $this->createTools();

		$eTask = $this->createTask(week: $this->getSeason().'-W20');
		$this->setQuantities($eTask, $tools);

		$document = $this->getScreen('series/task:update', 'series/task', 'update', 'GET', ['structure' => (string)$this->eStructure['id'], 'id' => (string)$eTask['id']]);

		$this->assertEquals($this->getFieldsExpected($tools), $this->getFields($document));

		$this->assertTrue(
			$document->querySelector('[data-wrapper~="toolsQuantity"] input[name="toolsQuantity['.$tools[0]['id'].']"]') !== NULL,
			'le refus d\'un nombre (Task::toolsQuantity) se dit sous le matériel'
		);

		$this->assertEquals([FALSE], array_unique($this->askTools($tools)->makeArray(fn(Tool $eTool) => $eTool->offsetExists('quantity'))), 'le matériel partagé par les écrans de la structure ne garde pas le nombre d\'une intervention');

	}

	public function testFlowFields(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tools = $this->createTools();

		$eSequence = $this->getSequence();
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first());
		$this->setQuantities($eFlow, $tools);

		$document = $this->getScreen('sequence/flow:update', 'sequence/flow', 'update', 'GET', ['structure' => (string)$this->eStructure['id'], 'id' => (string)$eFlow['id']]);

		$this->assertEquals($this->getFieldsExpected($tools), $this->getFields($document));

		$this->assertTrue(
			$document->querySelector('[data-wrapper~="toolsQuantity"] input[name="toolsQuantity['.$tools[0]['id'].']"]') !== NULL,
			'le refus d\'un nombre (Flow::toolsQuantity) se dit sous le matériel'
		);

	}

	/**
	 * Un formulaire de création s'ouvre sans matériel, et celui que le « + » ouvre avec le matériel de la phrase, qui ne dit
	 * pas de nombre : le champ est là, vide.
	 */
	public function testCreateFields(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTool = $this->createTool();
		$structure = (string)$this->eStructure['id'];
		$action = (string)$this->getAction(ACTION_PLANTATION)['id'];

		$this->assertEquals([], $this->getFields($this->getScreen('sequence/flow:create', 'sequence/flow', 'create', 'GET', [
			'structure' => $structure,
			'sequence' => (string)$this->getSequence()['id'],
		])), 'une intervention d\'itinéraire');

		$getFields = fn(array $input) => $this->getFields($this->getScreen('planning/taskWeek:create', 'planning/taskDay', 'create', 'GET', $input + [
			'id' => $structure,
			'week' => $this->getSeason().'-W20',
			'action' => $action,
		]));

		$this->assertEquals([], $getFields([]), 'une intervention de la Semaine');
		$this->assertEquals([$eTool['id'] => ''], $getFields(['origin' => 'saisie', 'tools' => [(string)$eTool['id']]]), 'une intervention du « + »');

		$eTask = \planning\TaskCreateLib::getNew($this->eStructure, $this->getSeason().'-W20', $this->getAction(ACTION_PLANTATION), $this->getCategoryCulture());
		\planning\TaskCreateLib::buildFromEntry($this->eStructure, $eTask, $this->getSeason().'-W20', \series\Task::TODO, NULL, NULL, ['tools' => [(string)$eTool['id']]]);

		$this->assertEquals([$eTool['id'] => ['quantity' => NULL, 'removed' => FALSE]], $eTask['toolsUses'], 'le matériel de la phrase est sans nombre');

	}

	/** Changer d'action puis revenir redessine les champs : les nombres enregistrés y sont encore, une autre action part vide. */
	public function testFieldsRedrawn(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tools = $this->createTools();

		$eTask = $this->createTask(week: $this->getSeason().'-W20');
		$this->setQuantities($eTask, $tools);

		$eSequence = $this->getSequence();
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first());
		$this->setQuantities($eFlow, $tools);

		$form = $this->renderScreen('series/task:update', 'series/task', 'update', 'GET', ['structure' => (string)$this->eStructure['id'], 'id' => (string)$eTask['id']]);

		$getBodies = [
			'series/task' => fn(Action $eAction) => $this->getFieldsBody($form, $eAction),
			'sequence/flow' => fn(Action $eAction) => [
				'structure' => (string)$this->eStructure['id'],
				'id' => (string)$eFlow['id'],
				'action' => (string)$eAction['id'],
			]
		];

		foreach($getBodies as $page => $getBody) {

			$getFields = fn(string $actionFqn) => $this->getFields($this->getScreen($page.':getFields', $page, 'getFields', 'POST', $getBody($this->getAction($actionFqn))));

			$this->assertEquals($this->getFieldsExpected($tools), $getFields(ACTION_PLANTATION), $page.', retour à l\'action enregistrée');
			$this->assertEquals([], $getFields(ACTION_FERTILISATION), $page.', une autre action');

		}

	}

	/**
	 * Une recherche rend le champ désactivé, que le choix active (`tool.js`) : proposé et non choisi, un matériel ne poste
	 * rien. Le matériel d'une étape de la frise, qui n'a pas de nombre, n'a pas de champ.
	 */
	public function testProposed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTool = $this->createTool();
		$eToolTray = $this->createTool('tray');

		$getInput = function(Tool $eToolSearched, array $input): ?\Dom\Element {

			$this->forgetTools();

			$data = new \stdClass();
			$thrown = $this->replayPage('work/tool:query', NULL, 'POST', \user\ConnectionLib::getOnline(), $input + [
				'structure' => (string)$this->eStructure['id'],
				'action' => (string)$this->getAction(ACTION_PLANTATION)['id'],
				'query' => $eToolSearched['name'],
			], data: $data, rethrow: TRUE);

			$this->assertTrue($thrown instanceof \ViewAction, 'la recherche répond : '.$this->describeThrown($thrown));

			$template = new \AjaxTemplate();
			new \ReflectionProperty(\View::class, 'callback')->getValue($this->getView('work/tool', 'query'))->call($this->getView('work/tool', 'query'), $data, $template);

			$results = new \ReflectionProperty(\AjaxTemplate::class, 'jsonOutput')->getValue($template)['results'];

			if($this->assertEquals([$eToolSearched['id']], array_column($results, 'value'), 'le matériel cherché est proposé') === FALSE) {
				return NULL;
			}

			$this->assertTrue(str_contains($results[0]['itemHtml'], encode($eToolSearched['name'])), 'la proposition porte le nom du matériel');

			return $this->parse($results[0]['itemHtml'])->querySelector('input');

		};

		$input = $getInput($eTool, ['uses' => '1']);

		$this->assertEquals(['toolsQuantity['.$eTool['id'].']', TRUE], [$input?->getAttribute('name'), $input?->hasAttribute('disabled')]);
		$this->assertTrue($getInput($eToolTray, ['uses' => '1']) === NULL, 'un plateau, que la pépinière compte, a un champ');
		$this->assertTrue($getInput($eTool, []) === NULL, 'une étape de la frise propose un nombre');

	}

	/** La série, son itinéraire, la fiche d'une intervention et la Semaine dans ses trois affichages. */
	public function testDisplayed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$tools = $this->createTools();
		$week = $this->getSeason().'-W20';

		$eTask = $this->createTask(week: $week);
		$this->setQuantities($eTask, $tools);

		$eSequence = $this->getSequence();
		$this->setQuantities($this->createFlow($eSequence, $this->getCrops($eSequence)->first()), $tools);

		$structure = '/ferme/'.$this->eStructure['id'];
		$expected = $this->getNamesExpected($tools);

		$this->assertEquals($expected, $this->getNames(
			$this->getScreen($structure.'/serie/'.$eTask['series']['id'], 'series/series', '/ferme/{structure}/serie/{id@int}', 'GET', []),
			'.flow-timeline-tools a'
		), 'la page de la série');

		$this->assertEquals($expected, $this->getNames(
			$this->getScreen($structure.'/itineraire/'.$eSequence['id'], 'sequence/sequence', 'display', 'GET', []),
			'.flow-timeline-tools a'
		), 'la page de l\'itinéraire');

		$this->assertEquals($expected, $this->getNames(
			$this->getDetail($eTask),
			'.tool-list a'
		), 'la fiche de l\'intervention');

		foreach([\structure\Member::CARDS, \structure\Member::GRID, \structure\Member::COLUMNS] as $view) {

			$document = $this->getScreen($structure.'/planning/semaine/'.$week, 'planning/taskWeek', 'taskWeek', 'GET', ['view' => $view]);

			$this->assertEquals($expected, array_values(array_intersect($this->getNames($document, '.flow-tool-name'), $expected)), 'la Semaine, '.$view);

		}

		$this->assertEquals($expected, array_values(array_intersect($this->getNames($this->getPdf($week), '.flow-tool-name'), $expected)), 'le PDF de la semaine');

	}

	/**
	 * Ce que chaque écran affiche d'un retrait : 25 arceaux sur 40 et tout le voile, posés deux semaines plus tôt. L'intervention
	 * qui pose dit quand ils partent, dans la série et l'itinéraire, et sa fiche y mène.
	 */
	public function testRemovalDisplayed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		// Une astuce de la page de l'itinéraire lit l'ancienneté du compte, que le membre du décor n'a pas
		\user\ConnectionLib::getOnline()['seniority'] = 1;

		$eToolPart = $this->createTool();
		$eToolWhole = $this->createTool();

		[$weekLaid, $weekRemoved] = [$this->getSeason().'-W18', $this->getSeason().'-W20'];

		$eTaskLaid = $this->createTask(week: $weekLaid);
		$eTaskRemoved = $this->createTask($eTaskLaid['cultivation'], week: $weekRemoved);

		$eSequence = $this->getSequence();
		$eCrop = $this->getCrops($eSequence)->first();
		$eFlowLaid = $this->createFlow($eSequence, $eCrop, weekOnly: 18);
		$eFlowRemoved = $this->createFlow($eSequence, $eCrop, weekOnly: 20);

		foreach([[$eTaskLaid, $eTaskRemoved], [$eFlowLaid, $eFlowRemoved]] as [$eElementLaid, $eElementRemoved]) {
			$this->setUses($eElementLaid, [$eToolPart['id'] => 40, $eToolWhole['id'] => 2]);
			$this->setUses($eElementRemoved, [], [$eToolPart['id'] => 25, $eToolWhole['id'] => NULL]);
		}

		$sort = function(string ...$names): array {
			sort($names);
			return $names;
		};

		$laid = $sort('40 × '.$eToolPart['name'], '2 × '.$eToolWhole['name']);
		$removed = $sort('25 × '.$eToolPart['name'].' 15 restent', '2 × '.$eToolWhole['name']);
		$departures = $sort('40 × '.$eToolPart['name'].' retrait de 25 en s20', '2 × '.$eToolWhole['name'].' retrait en s20');

		$structure = '/ferme/'.$this->eStructure['id'];

		foreach([
			'la page de la série' => [$structure.'/serie/'.$eTaskLaid['series']['id'], 'series/series', '/ferme/{structure}/serie/{id@int}'],
			'la page de l\'itinéraire' => [$structure.'/itineraire/'.$eSequence['id'], 'sequence/sequence', 'display'],
		] as $screen => [$request, $file, $name]) {

			$document = $this->getScreen($request, $file, $name, 'GET', []);

			$this->assertEquals($departures, $this->getNames($document, '.flow-timeline-tools .tool-list:not(.tool-list-taken) a'), $screen.', ce qui est posé');
			$this->assertEquals($removed, $this->getNames($document, '.tool-list-taken a'), $screen.', ce qui est retiré');
			$this->assertEquals(['À retirer'], $this->getNames($document, '.tool-list-taken .tool-list-title'), $screen.' dit que c\'est un retrait');

		}

		$document = $this->getDetail($eTaskLaid);

		$this->assertEquals($laid, $this->getNames($document, '.tool-list a'), 'la fiche de la pose');
		$this->assertTrue(
			$document->querySelector('a[href$="/planning/intervention/'.$eTaskRemoved['id'].'"]') !== NULL,
			'la fiche de la pose mène à l\'intervention qui retire'
		);

		$this->assertEquals($removed, $this->getNames($this->getDetail($eTaskRemoved), '.tool-list-taken a'), 'la fiche du retrait');

		foreach([[$weekLaid, $laid, []], [$weekRemoved, $removed, ['À retirer']]] as [$week, $expected, $title]) {

			$names = $sort(...$expected, ...$title);
			$filter = fn(\Dom\HTMLDocument $document) => array_values(array_intersect($this->getNames($document, '.flow-tool-name'), $sort(...$laid, ...$removed, ...['À retirer'])));

			foreach([\structure\Member::CARDS, \structure\Member::GRID, \structure\Member::COLUMNS] as $view) {
				$this->assertEquals($names, $filter($this->getScreen($structure.'/planning/semaine/'.$week, 'planning/taskWeek', 'taskWeek', 'GET', ['view' => $view])), 'la Semaine '.$week.', '.$view);
			}

			$this->assertEquals($names, $filter($this->getPdf($week)), 'le PDF de la semaine '.$week);

		}

	}

	/**
	 * Un retrait fait se dit au passé, sur l'intervention qui retire comme sur celle qui pose. Celle-ci a une rangée par
	 * retrait, dans l'ordre des semaines : « Retrait » pour celui qui est fait, « Retrait prévu » pour l'autre, avec l'année
	 * quand c'est la suivante. Elle ne dit pas le nombre d'un retrait qu'une autre pose partage, « en partie » tant qu'il en
	 * reste.
	 */
	public function testRemovalDone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$eTool, $eToolShared, $eToolAlone] = [$this->createTool(), $this->createTool(), $this->createTool()];

		$weekNext = ($this->getSeason() + 1).'-W02';

		$eTaskLaid = $this->createTask(week: $this->getSeason().'-W14');
		$eTaskOther = $this->createTask($eTaskLaid['cultivation'], week: $this->getSeason().'-W16');
		$eTaskRemoved = $this->createTask($eTaskLaid['cultivation'], week: $this->getSeason().'-W20');
		$eTaskNext = $this->createTask($eTaskLaid['cultivation'], week: $weekNext);
		$eTaskAlone = $this->createTask($eTaskLaid['cultivation'], week: $this->getSeason().'-W15');

		$this->setUses($eTaskLaid, [$eTool['id'] => 40, $eToolShared['id'] => 3]);
		$this->setUses($eTaskOther, [$eToolShared['id'] => 6]);
		$this->setUses($eTaskAlone, [$eToolAlone['id'] => 2]);
		$this->setUses($eTaskRemoved, [], [$eTool['id'] => 25, $eToolShared['id'] => 4, $eToolAlone['id'] => 2]);
		$this->setUses($eTaskNext, [], [$eTool['id'] => NULL, $eToolShared['id'] => NULL]);

		$getExpected = fn(string $label): array => [
			[$label, $eTaskRemoved['id'], 'Semaine 20 25 × '.$eTool['name'].', '.$eToolShared['name'].' en partie'],
			['Retrait prévu', $eTaskNext['id'], 'Semaine 2, '.($this->getSeason() + 1).' 15 × '.$eTool['name'].', '.$eToolShared['name']],
		];
		$getExpectedAlone = fn(string $label): array => [[$label, $eTaskRemoved['id'], 'Semaine 20'.\util\DateUi::weekToDays($this->getSeason().'-W20')]];

		$this->assertEquals($getExpected('Retrait prévu'), $this->getDepartures($eTaskLaid), 'rien n\'est fait');
		$this->assertEquals($getExpectedAlone('Retrait prévu'), $this->getDepartures($eTaskAlone), 'un seul retrait, qui emporte tout');
		$this->assertEquals(['Matériel à retirer'], $this->getTakenLabels($eTaskRemoved), 'la fiche du retrait à faire');

		// En direct : seule la semaine où le retrait est fait compte ici
		\series\Task::model()->update($eTaskRemoved, ['status' => \series\Task::DONE, 'plannedWeek' => $this->getSeason().'-W19', 'doneWeek' => $this->getSeason().'-W20']);

		$this->assertEquals($getExpected('Retrait'), $this->getDepartures($eTaskLaid), 'le premier retrait est fait, le second reste prévu');
		$this->assertEquals($getExpectedAlone('Retrait'), $this->getDepartures($eTaskAlone), 'le seul retrait est fait');
		$this->assertEquals(['Matériel retiré'], $this->getTakenLabels($eTaskRemoved), 'la fiche du retrait fait');
		$this->assertEquals(['Matériel à retirer'], $this->getTakenLabels($eTaskNext), 'la fiche de celui qui reste');

		$document = $this->getScreen('/ferme/'.$this->eStructure['id'].'/serie/'.$eTaskLaid['series']['id'], 'series/series', '/ferme/{structure}/serie/{id@int}', 'GET', []);

		$this->assertEquals(['Retiré', 'À retirer'], $this->getNames($document, '.tool-list-taken .tool-list-title'), 'la page de la série');

	}

	/** Les retraits que dit la fiche d'une pose, dans l'ordre de l'écran : le libellé, l'intervention que le lien ouvre, le texte. */
	private function getDepartures(\series\Task $eTask): array {

		$departures = [];

		foreach($this->getDetail($eTask)->querySelectorAll('.util-record-item:has(> .util-record-value a[href*="/planning/intervention/"])') as $node) {

			$departures[] = [
				$this->getText($node->querySelector('.util-record-label')),
				(int)basename($node->querySelector('a[href*="/planning/intervention/"]')->getAttribute('href')),
				$this->getText($node->querySelector('.util-record-value')),
			];

		}

		return $departures;

	}

	private function getTakenLabels(\series\Task $eTask): array {
		return $this->getNames($this->getDetail($eTask), '.util-record-item:has(.tool-list-taken) .util-record-label');
	}

	private function getDetail(\series\Task $eTask): \Dom\HTMLDocument {
		return $this->getScreen('/ferme/'.$this->eStructure['id'].'/planning/intervention/'.$eTask['id'], 'planning/taskDetail', 'taskDetail', 'GET', []);
	}

	private function getPdf(string $week): \Dom\HTMLDocument {

		try {
			return $this->parse(new \planning\TaskWeekPdfUi()->getWeek($this->eStructure, $week, \series\TaskLib::getForExport($this->eStructure, $week, ActionLib::getByStructure($this->eStructure, index: 'id'))));
		} finally {
			// `TaskWeekPdfUi` la pose pour tout le processus, et les tests suivants écriraient l'espèce dans chaque titre
			\series\TaskUi::setExport(FALSE);
		}

	}

	private function askTools(array $tools): \Collection {
		return ToolLib::askCollection(array_map(fn(Tool $eTool) => $eTool['id'], $tools), $this->eStructure);
	}

	/** Deux interventions de la même semaine s'annoncent ensemble, la même semaine d'une autre année non. */
	public function testDeparturesOfOneWeek(): void {

		$get = fn(array ...$departures): string => str_replace("\u{A0}", ' ', $this->parse(ToolUi::getDepartures(array_map(fn(array $departure) => [
			'e' => new \series\Task(),
			'week' => 19,
			'year' => ($departure[0] === '2026-W19') ? NULL : 2027,
			'season' => NULL,
			'rank' => $departure[0],
			'quantity' => $departure[1],
			'left' => $departure[2],
			'shared' => $departure[3] ?? FALSE
		], $departures)))->body->textContent);

		$this->assertEquals([
			'retrait de 30 en s19',
			'retrait en s19',
			'retrait en s19',
			'retrait partiel en s19',
			'retrait de 15 en s19, de 25 en s19, 2027',
		], [
			$get(['2026-W19', 15, 25], ['2026-W19', 15, 10]),
			$get(['2026-W19', 15, 25], ['2026-W19', 25, 0]),
			$get(['2026-W19', 5, NULL], ['2026-W19', NULL, 0]),
			$get(['2026-W19', 15, 25], ['2026-W19', 15, 20, TRUE]),
			$get(['2026-W19', 15, 25], ['2027-W19', 25, 0]),
		]);

	}


	/** Ni le nombre ni le nom ne font entrer une balise dans la page, à l'écran comme dans le champ. */
	public function testMarkup(): void {

		$eTool = new Tool(['id' => 7, 'name' => 'Arceau <i>4 m</i>', 'vignette' => NULL, 'routineName' => NULL, 'action' => new Action()]);
		$uses = [7 => ['quantity' => self::MARKUP, 'removed' => FALSE]];

		$eTask = new \series\Task([
			'treatment' => NULL,
			'toolsUses' => $uses,
			'toolsTaken' => [],
			'toolsDepartures' => [],
			'cProduct?' => fn() => new \Collection(),
			'cTool?' => fn() => new \Collection([$eTool]),
		]);

		$eToolRemovable = new Tool(['quantity' => self::MARKUP, 'inPlace' => NULL, 'removed' => TRUE, 'repeated' => self::MARKUP, 'departure' => []] + $eTool->getArrayCopy());

		$eTaskRemoved = new \series\Task([
			'status' => \series\Task::TODO,
			'action' => new Action(),
			'toolsTaken' => [7 => ['quantity' => self::MARKUP, 'left' => NULL]],
			'cToolRemovable' => new \Collection([$eToolRemovable]),
		] + $eTask->getArrayCopy());

		$departures = [7 => [['quantity' => self::MARKUP, 'left' => 15, 'shared' => FALSE, 'e' => $eTask, 'week' => 19, 'year' => NULL, 'season' => NULL, 'rank' => '2026-W19']]];

		$screens = [
			'le nom' => ToolUi::getQuantityName($eTool, self::MARKUP),
			'une liste' => new ToolUi()->getList(new \Collection([$eTool]), $uses),
			'le planning' => new \series\TaskUi()->getTaskTools($eTask),
			'une série ou un itinéraire' => new \sequence\FlowUi()->getTools($eTask),
			'le champ' => ToolUi::getUseAutocomplete($eTool, self::MARKUP)['itemHtml'],
			'le planning, un retrait' => new \series\TaskUi()->getTaskTools($eTaskRemoved),
			'une série ou un itinéraire, un retrait' => new \sequence\FlowUi()->getTools($eTaskRemoved),
			'la semaine du retrait' => new ToolUi()->getList(new \Collection([$eTool]), $uses, $departures),
			'le champ du retrait' => ToolUi::getRemovableField(new \util\FormUi(), $eTaskRemoved),
		];

		foreach($screens as $screen => $h) {

			$document = $this->parse($h);

			$this->assertTrue(str_contains($h, self::MARKUP) === FALSE and str_contains($h, encode(self::MARKUP)) === FALSE, $screen.' écrit le nombre sans le convertir');
			$this->assertTrue($document->querySelector('i') === NULL, $screen.' n\'encode pas le nom');
			$this->assertTrue(str_contains($document->body->textContent, 'Arceau <i>4 m</i>'), $screen.' perd le nom');

		}

		$this->assertEquals(['0', '65 535', NULL], [
			$this->parse(ToolUi::getQuantityName($eTool, 0))->querySelector('b')->textContent,
			preg_replace('/\s/u', ' ', $this->parse(ToolUi::getQuantityName($eTool, 65535))->querySelector('b')->textContent),
			$this->parse(ToolUi::getQuantityName($eTool, NULL))->querySelector('b')?->textContent,
		], 'zéro s\'écrit, un nombre non saisi non');

	}

}
?>

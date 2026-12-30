<?php
namespace series;

/**
 * Une valeur que l'action d'une intervention n'emploie pas était écartée derrière un 200 ou un 201 : des apports hors
 * d'une fertilisation, une dose hors d'un traitement, une part hors d'une série, un matériel d'une autre action. Elle est
 * maintenant refusée sous le nom de son champ, et l'écran enregistre toujours ce qu'il enregistrait.
 *
 * La route complète elle-même le corps d'un traitement qui change de produit ou d'action : ce qu'elle ajoute ne se
 * refuse pas à un client qui ne l'a pas envoyé.
 *
 * Lancement : dev/test package=series file=TaskReplacedApi
 */
class TaskReplacedApiTest extends SeriesFixtureTest {

	const REGISTER = ['treatmentStart' => '08:30', 'treatmentStop' => '09:15', 'treatmentReentry' => 6, 'treatmentBbch' => 61];
	const DOSE = ['dose' => 2.0, 'unit' => 'kg/ha', 'water' => 300];

	private function requireDecor(): bool {

		return (
			$this->requireMember() and
			$this->requireAction(ACTION_PLANTATION) and
			$this->requireAction(ACTION_RECOLTE) and
			$this->requireAction(ACTION_FERTILISATION) and
			$this->requireAction(ACTION_TRAITEMENT)
		);

	}

	/** Une plantation à faire dans une série : l'action qui n'a ni calibre, ni apports, ni traitement, ni produit. */
	private function getBody(array $more = [], string $actionFqn = ACTION_PLANTATION): array {

		$eCultivation = $this->getCultivation();

		return $more + [
			'status' => Task::TODO,
			'category' => $this->getCategoryCulture()['id'],
			'series' => $eCultivation['series']['id'],
			'cultivation' => $eCultivation['id'],
			'action' => $this->getAction($actionFqn)['id'],
			'methods' => [],
			'tools' => [],
			'products' => [],
			'description' => NULL,
			'harvestSize' => NULL,
			'harvestUnit' => NULL,
			'fertilizer' => NULL,
			'treatment' => NULL,
			'variety' => NULL,
			'planned' => ['week' => $this->getSeason().'-W20'],
			'timeExpected' => NULL
		];

	}

	/** La même intervention sur une espèce seule, sans série. */
	private function getBodyOutOfSeries(array $more = [], string $actionFqn = ACTION_PLANTATION): array {
		return $more + ['series' => NULL, 'cultivation' => NULL, 'plant' => $this->getPlant()['id']] + $this->getBody(actionFqn: $actionFqn);
	}

	private function createByApi(array $body): array {

		$response = $this->callApi('POST', 'task', body: $body);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	private function put(array $task, array $body): array {
		return $this->callApi('PUT', 'task/{id}', body: $body, get: ['id' => $task['id']]);
	}

	private function putOnly(array $task, array $values): array {
		return $this->put($task, ['properties' => array_keys($values)] + $values);
	}

	/** Le corps entier d'une intervention relue : sa semaine se lit dans `plannedWeek` et s'écrit dans `planned`. */
	private function putRead(array $task, array $more = []): array {

		$read = $this->read($task);

		return $this->put($task, $more + ['planned' => ['week' => $read['plannedWeek']]] + $read);

	}

	private function read(array $task): array {
		return array_diff_key($this->callApi('GET', 'task/{id}', get: ['id' => $task['id']])['body'], ['updatedAt' => TRUE]);
	}

	private function countTasks(): int {
		return Task::model()->whereStructure($this->eStructure)->count();
	}

	private function assertRefused(string $property, array $response, string $label = ''): void {

		$this->assertEquals([400, ['Task::'.$property.'.unavailable']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => $property]), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

	}

	private function createMethod(\work\Action $eAction): \work\Method {

		$eMethod = new \work\Method(['structure' => $this->eStructure, 'name' => 'Méthode du décor '.uniqid(), 'action' => $eAction]);

		\work\MethodLib::create($eMethod);

		return $eMethod;

	}

	private function createTool(\work\Action $eAction = new \work\Action()): \work\Tool {

		$eTool = new \work\Tool([
			'name' => 'Matériel du décor '.uniqid(),
			'structure' => $this->eStructure,
			'action' => $eAction,
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL,
		]);

		\work\ToolLib::create($eTool);

		return $eTool;

	}

	private function createProduct(string $routineName): \work\Tool {

		// Sans build(), qui lirait le catalogue pour un produit phytosanitaire : le décor pose une préparation sans AMM
		$eTool = \work\ToolLib::getNewTool($this->eStructure, $routineName);
		$eTool->merge([
			'name' => 'Produit du décor '.uniqid(),
			'routineValue' => match($routineName) {
				'fertilizer' => ['n' => 5.0, 'p' => NULL, 'k' => NULL, 'mgo' => NULL],
				'phyto' => ['amm' => NULL, 'dose' => 1.0, 'unit' => 'kg/ha', 'water' => NULL, 'functions' => NULL, 'formulation' => NULL, 'organic' => FALSE, 'readyToUse' => FALSE]
			}
		]);

		\work\ToolLib::create($eTool);

		return $eTool;

	}

	private function getToolForeign(\work\Tool $eTool): \work\Tool {

		// Un témoin que build() refuserait à cette structure : il n'existe que pour porter une autre structure
		$eToolForeign = new \work\Tool($eTool->extracts(['action', 'routineName', 'routineValue']) + [
			'structure' => $this->getStructureForeign(),
			'name' => 'Matériel témoin '.uniqid(),
			'status' => \work\Tool::ACTIVE,
		]);

		\work\Tool::model()->insert($eToolForeign);

		return $eToolForeign;

	}

	/** Une AMM du catalogue qu'aucun produit de la structure ne porte. */
	private function getAmmFree(): ?string {

		$amms = \work\Tool::model()
			->select('routineValue')
			->whereStructure($this->eStructure)
			->whereRoutineName('phyto')
			->getCollection()
			->makeArray(fn($eTool) => $eTool['routineValue']['amm'] ?? NULL);

		return \reference\Phyto::model()
			->whereAmm('NOT IN', $amms, if: $amms !== [])
			->sort(['amm' => SORT_ASC])
			->getValue('amm');

	}

	/** Chaque valeur que l'intervention ne garde pas : son champ, l'action, ce que le corps porte, et son absence de série. */
	private function getCasesUnused(): array {

		return [
			['harvestSize', ACTION_PLANTATION, ['harvestSize' => $this->createSize($this->getCultivation()['plant'])['id']], TRUE],
			['treatmentStart', ACTION_PLANTATION, ['treatmentStart' => '08:30'], TRUE],
			['treatmentStop', ACTION_PLANTATION, ['treatmentStop' => '09:15'], TRUE],
			['treatmentReentry', ACTION_FERTILISATION, ['treatmentReentry' => 6], TRUE],
			['treatmentBbch', ACTION_PLANTATION, ['treatmentBbch' => 0], TRUE],
			['treatment', ACTION_PLANTATION, ['treatment' => self::DOSE], TRUE],
			['treatment', ACTION_FERTILISATION, ['treatment' => ['water' => 300]], TRUE],
			['treatment', ACTION_TRAITEMENT, ['treatment' => ['area' => 50] + self::DOSE], TRUE],
			['treatment', ACTION_TRAITEMENT, ['treatment' => ['part' => 50] + self::DOSE], FALSE],
			['treatment', ACTION_TRAITEMENT, ['treatment' => ['doses' => 3] + self::DOSE], TRUE],
			['treatment', ACTION_TRAITEMENT, ['treatment' => ['doses' => 0] + self::DOSE], FALSE],
			['fertilizer', ACTION_PLANTATION, ['fertilizer' => ['n' => 10]], TRUE],
			['fertilizer', ACTION_PLANTATION, ['fertilizer' => ['n' => 0]], TRUE],
			['fertilizer', ACTION_FERTILISATION, ['fertilizer' => ['n' => '1,5', 'p' => 5]], TRUE],
			['fertilizer', ACTION_FERTILISATION, ['fertilizer' => ['n' => '0,05', 'p' => 5]], TRUE],
			['fertilizer', ACTION_FERTILISATION, ['fertilizer' => ['n' => -3]], TRUE],
			['fertilizer', ACTION_FERTILISATION, ['fertilizer' => ['n' => 10, 's' => 20]], TRUE],
			['fertilizer', ACTION_FERTILISATION, ['fertilizer' => ['n' => 10, 's' => 0]], TRUE],
		];

	}

	public function testCreateRefusesUnusedValue(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach($this->getCasesUnused() as [$property, $actionFqn, $more, $withSeries]) {

			$body = $withSeries ? $this->getBody($more, $actionFqn) : $this->getBodyOutOfSeries($more, $actionFqn);
			$before = $this->countTasks();

			$this->assertRefused($property, $this->callApi('POST', 'task', body: $body), $actionFqn.' '.json_encode($more));
			$this->assertEquals($before, $this->countTasks(), 'aucune intervention ne se crée');

			// La phrase demande null : la même intervention se crée alors
			$response = $this->callApi('POST', 'task', body: [$property => NULL] + $body);
			$this->assertEquals(201, $response['status'], $actionFqn.' '.$property.' : '.json_encode($response['body']));

		}

	}

	public function testUpdateRefusesUnusedValue(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach($this->getCasesUnused() as [$property, $actionFqn, $more, $withSeries]) {

			$values = match($actionFqn) {
				ACTION_PLANTATION => [],
				ACTION_FERTILISATION => ['fertilizer' => ['n' => 10]],
				ACTION_TRAITEMENT => ['treatment' => self::DOSE],
			};

			$task = $this->createByApi($withSeries ? $this->getBody($values, $actionFqn) : $this->getBodyOutOfSeries($values, $actionFqn));
			$before = $this->read($task);

			$this->assertRefused($property, $this->putOnly($task, $more), $actionFqn.' '.json_encode($more));
			$this->assertRefused($property, $this->putRead($task, $more), $actionFqn.' '.json_encode($more).', corps complet');
			$this->assertEquals($before, $this->read($task), 'rien ne s\'écrit');

		}

	}

	/** Une référence écartée refuse la liste, à la création comme en modification, et ne vide pas celle qui est enregistrée. */
	public function testReferencesRefused(): void {

		if($this->requireDecor() === FALSE or $this->requireStructureForeign() === FALSE) {
			return;
		}

		$eActionPlantation = $this->getAction(ACTION_PLANTATION);

		$eMethod = $this->createMethod($eActionPlantation);
		$eTool = $this->createTool($eActionPlantation);
		$eToolFertilizer = $this->createProduct('fertilizer');
		$eToolPhyto = $this->createProduct('phyto');
		$eToolPhytoOther = $this->createProduct('phyto');

		$cases = [
			['methods', ACTION_PLANTATION, [$eMethod['id']], [
				[$eMethod['id'], $this->createMethod($this->getAction(ACTION_RECOLTE))['id']],
				[PHP_INT_MAX],
			]],
			['tools', ACTION_PLANTATION, [$eTool['id']], [
				[$eTool['id'], $this->createTool($this->getAction(ACTION_RECOLTE))['id']],
				[$this->getToolForeign($eTool)['id'], $eTool['id']],
				[$eTool['id'], PHP_INT_MAX],
				[$eToolFertilizer['id']],
			]],
			['products', ACTION_PLANTATION, [], [
				[$eToolFertilizer['id']],
				['new'],
				['amm-2190018'],
			]],
			['products', ACTION_FERTILISATION, [$eToolFertilizer['id']], [
				[$eToolFertilizer['id'], $eToolPhyto['id']],
				[$this->getToolForeign($eToolFertilizer)['id']],
				[$eTool['id']],
				['amm-2190018'],
			]],
			['products', ACTION_TRAITEMENT, [$eToolPhyto['id']], [
				[$eToolPhyto['id'], $eToolPhytoOther['id']],
				[$eToolPhyto['id'], 'amm-2190018'],
				[$eToolFertilizer['id']],
				[PHP_INT_MAX],
			]],
		];

		foreach($cases as [$property, $actionFqn, $kept, $lists]) {

			$task = $this->createByApi($this->getBody([$property => $kept], $actionFqn));
			$before = $this->read($task);

			$this->assertEquals($kept, $before[$property]);

			foreach($lists as $list) {

				$label = $actionFqn.' '.$property.' '.json_encode($list);
				$count = $this->countTasks();

				$this->assertRefused($property, $this->callApi('POST', 'task', body: $this->getBody([$property => $list], $actionFqn)), $label);
				$this->assertEquals($count, $this->countTasks(), 'aucune intervention ne se crée');

				$this->assertRefused($property, $this->putOnly($task, [$property => $list]), $label.', en modification');
				$this->assertEquals($before, $this->read($task), 'rien ne s\'écrit');

			}

		}

	}

	/** L'ordre, un doublon, une ligne vide et un nombre écrit en texte ne perdent rien : la liste passe. */
	public function testReferencesWrittenOtherwise(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eToolA = $this->createTool();
		$eToolB = $this->createTool($this->getAction(ACTION_PLANTATION));
		$eToolC = $this->createProduct('fertilizer');
		$eToolD = $this->createProduct('fertilizer');

		foreach([
			['tools', ACTION_PLANTATION, $eToolA['id'], $eToolB['id']],
			['products', ACTION_FERTILISATION, $eToolC['id'], $eToolD['id']]
		] as [$property, $actionFqn, $a, $b]) {

			foreach([
				[[$b, $a], [$a, $b]],
				[['', $a], [$a]],
				[[NULL, $a, NULL], [$a]],
				[[$a, $a], [$a]],
				[[(string)$b, (string)$a], [$a, $b]],
				[[''], []],
			] as [$list, $expected]) {

				$task = $this->createByApi($this->getBody([$property => $list], $actionFqn));
				$this->assertEquals($expected, $task[$property], $property.' '.json_encode($list));

			}

		}

	}

	/** Un produit du catalogue, ou un produit à créer, se désigne sans identifiant : il ne revient pas dans la liste sous la forme envoyée. */
	public function testProductWithoutReference(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$amm = $this->getAmmFree();

		if($this->assertDecorPresent($amm !== NULL, 'le catalogue porte un produit que la structure n\'a pas') === FALSE) {
			return;
		}

		foreach([
			'créé' => ['amm-'.$amm],
			'connu' => ['', 'amm-'.$amm],
			'répété' => ['amm-'.$amm, 'amm-'.$amm],
			'texte seul' => 'amm-'.$amm
		] as $label => $products) {

			$task = $this->createByApi($this->getBody(['products' => $products, 'treatment' => self::DOSE], ACTION_TRAITEMENT));
			$this->assertEquals([\work\ToolLib::getPhytoByAmm($this->eStructure, $amm)['id']], $task['products'], 'un produit du catalogue, '.$label);

		}

		$body = $this->getBody(['treatment' => self::DOSE], ACTION_TRAITEMENT);

		$this->assertRefused('products', $this->callApi('POST', 'task', body: ['products' => ['amm-'.$amm, $this->createProduct('phyto')['id']]] + $body), 'un second produit derrière celui du catalogue');

		// Le produit à créer porte son nom sous une autre clé du corps, que la route ne prend pas : seul le nom manque
		$response = $this->callApi('POST', 'task', body: ['products' => ['new']] + $body);
		$this->assertEquals(400, $response['status']);
		$this->assertEquals([], array_filter(array_column($response['body'], 'code'), fn(string $code) => str_ends_with($code, '.unavailable')), json_encode($response['body']));

	}

	/** Une AMM accentuée ou trop longue reçoit le refus d'une AMM inconnue, sans erreur de la base. */
	public function testAmmOutOfCatalog(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$task = $this->createByApi($this->getBody(['products' => [$this->createProduct('phyto')['id']], 'treatment' => self::DOSE], ACTION_TRAITEMENT));
		$before = $this->read($task);
		$count = $this->countTasks();

		foreach(['0', 'é', '2190018é', str_repeat('1', 51), ''] as $amm) {

			$products = ['amm-'.$amm];

			foreach([
				'création' => $this->callApi('POST', 'task', body: $this->getBody(['products' => $products, 'treatment' => self::DOSE], ACTION_TRAITEMENT)),
				'produit seul' => $this->putOnly($task, ['products' => $products]),
				'corps complet' => $this->putRead($task, ['products' => $products]),
			] as $label => $response) {
				$this->assertEquals([400, ['Task::products.action']], [$response['status'], array_column($response['body'], 'code')], $label.' '.json_encode([$products, $response['body']], JSON_UNESCAPED_UNICODE));
			}

			$this->assertEquals([$count, $before], [$this->countTasks(), $this->read($task)], json_encode($products).' : rien ne s\'écrit');

		}

	}

	/** Une intervention relue se renvoie entière, et se recrée, quelle que soit son action. */
	public function testReadTaskIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'plantation' => $this->getBody(['tools' => [$this->createTool()['id']], 'methods' => [$this->createMethod($this->getAction(ACTION_PLANTATION))['id']]]),
			'fertilisation' => $this->getBody(['fertilizer' => ['n' => 10, 'p' => 0.5], 'products' => [$this->createProduct('fertilizer')['id']]], ACTION_FERTILISATION),
			'traitement en série' => $this->getBody(['treatment' => ['part' => 30] + self::DOSE, 'products' => [$this->createProduct('phyto')['id']]] + self::REGISTER, ACTION_TRAITEMENT),
			'traitement de toute la série' => $this->getBody(['treatment' => ['part' => 100] + self::DOSE], ACTION_TRAITEMENT),
			'traitement hors série' => $this->getBodyOutOfSeries(['treatment' => ['area' => 50] + self::DOSE], ACTION_TRAITEMENT),
			'récolte' => $this->getBody(['harvestSize' => $this->createSize($this->getCultivation()['plant'])['id']], ACTION_RECOLTE),
		] as $label => $body) {

			$task = $this->createByApi($body);
			$read = $this->read($task);

			$response = $this->putRead($task);

			$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
			$this->assertEquals($read, $this->read($task), $label.' : l\'intervention relue se renvoie telle quelle');

			$again = $this->read($this->createByApi(array_intersect_key($read, $body + self::REGISTER) + $body));

			$this->assertEquals(array_diff_key($read, ['id' => TRUE, 'createdAt' => TRUE]), array_diff_key($again, ['id' => TRUE, 'createdAt' => TRUE]), $label.' : l\'intervention relue se recrée telle quelle');

		}

	}

	/** Sous une action refusée, rien ne dit au client de retirer un champ : ce qui dépend d'elle n'est pas jugé. */
	public function testInvalidActionStaysAlone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$body = $this->getBody([
			'action' => PHP_INT_MAX,
			'methods' => [$this->createMethod($this->getAction(ACTION_TRAITEMENT))['id']],
			'products' => [$this->createProduct('phyto')['id']],
			'fertilizer' => ['n' => 10],
			'treatment' => self::DOSE
		] + self::REGISTER);

		$response = $this->callApi('POST', 'task', body: $body);

		$codes = array_column($response['body'], 'code');

		$this->assertEquals([400, 'Task::action.check'], [$response['status'], $codes[0] ?? NULL]);
		$this->assertEquals([], array_filter($codes, fn(string $code) => str_ends_with($code, '.unavailable')), json_encode($response['body']));

	}

	/** Un matériel rangé sous une autre action après avoir servi reste sur l'intervention, qui se renvoie telle quelle. */
	public function testReadToolMovedIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTool = $this->createTool($this->getAction(ACTION_PLANTATION));
		$eToolMoved = $this->createTool($this->getAction(ACTION_PLANTATION));

		$task = $this->createByApi($this->getBody(['tools' => [$eTool['id'], $eToolMoved['id']]]));

		// Sans build(), qui garderait l'action d'un matériel déjà employé : une fusion de deux matériels la change en base
		\work\Tool::model()->whereId($eToolMoved)->update(['action' => $this->getAction(ACTION_RECOLTE)]);

		$read = $this->read($task);
		$this->assertEquals([$eTool['id'], $eToolMoved['id']], $read['tools']);

		$response = $this->putRead($task, ['description' => 'Rang du nord']);
		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([$read['tools'], 'Rang du nord'], [$response['body']['tools'], $response['body']['description']]);

		$response = $this->putOnly($task, ['tools' => $read['tools']]);
		$this->assertEquals([200, $read['tools']], [$response['status'], $response['body']['tools'] ?? NULL], json_encode($response['body']));

	}

	/** L'action modifiée seule emporte ce qui ne décrivait que l'ancienne : la route le renvoie, le client ne l'a pas envoyé. */
	public function testActionAloneChanged(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$action = $this->getAction(ACTION_PLANTATION)['id'];

		foreach([
			$this->getBody(['fertilizer' => ['n' => 10], 'products' => [$this->createProduct('fertilizer')['id']], 'methods' => [$this->createMethod($this->getAction(ACTION_FERTILISATION))['id']]], ACTION_FERTILISATION),
			$this->getBody(['treatment' => ['part' => 30] + self::DOSE, 'products' => [$this->createProduct('phyto')['id']]] + self::REGISTER, ACTION_TRAITEMENT),
			$this->getBody(['treatment' => ['dose' => NULL, 'water' => 300]], ACTION_TRAITEMENT),
			$this->getBodyOutOfSeries(['treatment' => ['area' => 50] + self::DOSE], ACTION_TRAITEMENT),
		] as $body) {

			$task = $this->createByApi($body);

			$response = $this->putOnly($task, ['action' => $action]);
			$this->assertEquals(200, $response['status'], json_encode($body).' : '.json_encode($response['body']));

			$read = $this->read($task);
			$this->assertEquals([$action, [], [], NULL, NULL, NULL], [$read['action'], $read['methods'], $read['products'], $read['fertilizer'], $read['treatment'], $read['treatmentStart']]);

		}

	}

	/** Quitter un traitement en retirant son produit : la route vide la dose, et ce vide ne se refuse pas au client. */
	public function testActionAndProductsChanged(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eToolFertilizer = $this->createProduct('fertilizer');

		foreach([self::DOSE, ['dose' => NULL, 'water' => 300]] as $treatment) {
			foreach([
				['action' => $this->getAction(ACTION_PLANTATION)['id'], 'products' => []],
				['action' => $this->getAction(ACTION_FERTILISATION)['id'], 'products' => [$eToolFertilizer['id']]],
			] as $values) {

				$task = $this->createByApi($this->getBody(['treatment' => $treatment, 'products' => [$this->createProduct('phyto')['id']]], ACTION_TRAITEMENT));
				$read = $this->read($task);

				$response = $this->putOnly($task, $values);
				$this->assertEquals([200, $values['products'], NULL], [$response['status'], $response['body']['products'] ?? NULL, $response['body']['treatment'] ?? NULL], json_encode($response['body']));

				// Le corps entier relu, dont le traitement que la route a complété
				$task = $this->createByApi($this->getBody(['treatment' => $treatment, 'products' => $read['products']], ACTION_TRAITEMENT));

				$response = $this->putRead($task, $values);
				$this->assertEquals([200, NULL], [$response['status'], $response['body']['treatment'] ?? NULL], json_encode($response['body']));

			}
		}

		// Une autre dose que celle relue est une valeur envoyée, et l'action choisie ne la garde pas
		$task = $this->createByApi($this->getBody(['treatment' => self::DOSE], ACTION_TRAITEMENT));

		$this->assertRefused('treatment', $this->putOnly($task, ['action' => $this->getAction(ACTION_PLANTATION)['id'], 'treatment' => ['dose' => 5, 'unit' => 'kg/ha', 'water' => 300]]));

	}

	/** Un objet vide ou dont chaque clé est nulle ne porte aucune valeur : rien n'est perdu hors de l'action qui l'emploie. */
	public function testEmptyObjectIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([[], ['n' => NULL, 'p' => NULL, 'k' => '']] as $fertilizer) {
			$this->assertEquals(NULL, $this->createByApi($this->getBody(['fertilizer' => $fertilizer]))['fertilizer'], json_encode($fertilizer));
		}

		foreach([[], ['dose' => NULL, 'water' => NULL], ['dose' => '', 'unit' => '', 'water' => '', 'part' => NULL, 'area' => '']] as $treatment) {
			$this->assertEquals(NULL, $this->createByApi($this->getBody(['treatment' => $treatment]))['treatment'], json_encode($treatment));
		}

		$this->createByApi($this->getBody(['treatment' => ['area' => NULL] + self::DOSE], ACTION_TRAITEMENT));
		$this->createByApi($this->getBodyOutOfSeries(['treatment' => ['part' => NULL] + self::DOSE], ACTION_TRAITEMENT));

	}

	/** Une clé inconnue de `treatment` à null ou vide ne porte aucune valeur : seule une valeur perdue refuse le traitement. */
	public function testTreatmentUnknownKeyWithoutValueIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$treatment = ['doses' => NULL, 'volume' => ''] + self::DOSE;

		$task = $this->createByApi($this->getBody(['treatment' => $treatment], ACTION_TRAITEMENT));
		$this->assertEquals([], array_diff(array_keys($task['treatment']), ['dose', 'unit', 'water', 'part', 'area']), 'aucune autre clé ne revient en lecture');

		$response = $this->putOnly($task, ['treatment' => ['water' => 250] + $treatment]);
		$this->assertEquals([200, 250, $task['treatment']['dose']], [$response['status'], $response['body']['treatment']['water'] ?? NULL, $response['body']['treatment']['dose'] ?? NULL], json_encode($response['body']));

	}

	/** Un apport nul, ou trop faible pour s'enregistrer, ne se refuse pas sous une fertilisation : une analyse d'engrais porte souvent un zéro. */
	public function testFertilizerZeroIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([0, 0.0, 0.05, '0', NULL, ''] as $value) {

			$task = $this->createByApi($this->getBody(['fertilizer' => ['n' => 10, 'k' => $value]], ACTION_FERTILISATION));
			$this->assertEquals([10.0, NULL], [$task['fertilizer']['n'], $task['fertilizer']['k'] ?? NULL], json_encode($value));

		}

	}

	/** L'écran poste ses champs cachés avec ceux de l'action : ce que l'intervention ne garde pas s'écarte sans erreur, comme avant. */
	public function testScreenKeepsFiltering(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTool = $this->createTool($this->getAction(ACTION_PLANTATION));

		$eTask = new Task([
			'structure' => $this->eStructure,
			'series' => $this->getCultivation()['series'],
			'cultivation' => $this->getCultivation(),
			'plant' => $this->getCultivation()['plant'],
			'category' => $this->getCategoryCulture(),
			'status' => Task::TODO,
			'season' => $this->getSeason(),
		]);

		$fw = new \FailWatch();

		$eTask->build(['action', 'methods', 'harvestSize', 'fertilizer', 'products', 'treatment', 'treatmentStart', 'treatmentStop', 'treatmentReentry', 'treatmentBbch', 'tools'], [
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
			'harvestSize' => $this->createSize($this->getCultivation()['plant'])['id'],
			'fertilizer' => ['n' => '10'],
			'treatment' => ['dose' => '2', 'unit' => 'kg/ha', 'water' => '300', 'area' => '50'],
			'methods' => [$this->createMethod($this->getAction(ACTION_RECOLTE))['id']],
			'tools' => [$eTool['id'], $this->createTool($this->getAction(ACTION_RECOLTE))['id']],
			'products' => [$this->createProduct('fertilizer')['id']]
		] + self::REGISTER, new \PropertyList('create'));

		$this->assertEquals(NULL, $fw->getLast());
		$this->assertTrue($eTask['harvestSize']->empty());
		$this->assertEquals([NULL, NULL, NULL, NULL], [$eTask['fertilizer'], $eTask['treatment'], $eTask['treatmentStart'], $eTask['treatmentBbch']]);
		$this->assertEquals([[], [$eTool['id']], []], [$eTask['methods'], $eTask['tools'], $eTask['products']]);

	}

}
?>

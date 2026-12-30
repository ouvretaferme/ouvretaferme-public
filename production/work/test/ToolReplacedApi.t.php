<?php
namespace work;

/**
 * Le réglage d'un matériel (`routineValue`) envoyé par l'API : ce que la routine ne garde pas est refusé, avec un message
 * qui dit quoi envoyer, et un matériel relu se renvoie et se recrée tel quel.
 *
 * Lancement : dev/test package=work file=ToolReplacedApi
 */
class ToolReplacedApiTest extends \dev\ApiTest {

	const UNAVAILABLE = 'Tool::routineValue.unavailable';

	/** L'action de chaque routine et un réglage qui s'écrit tel quel, celui d'un produit de traitement sans numéro d'AMM. */
	const ROUTINES = [
		'fertilizer' => [ACTION_FERTILISATION, ['n' => 3.5, 'p' => NULL, 'k' => 2.5, 'mgo' => NULL]],
		'tray' => [ACTION_SEMIS_PEPINIERE, ['value' => 77, 'length' => 53, 'width' => 31]],
		'phyto' => [ACTION_TRAITEMENT, ['amm' => NULL, 'dose' => 1.5, 'unit' => 'L/ha', 'water' => 200, 'functions' => NULL, 'formulation' => NULL, 'organic' => FALSE, 'readyToUse' => FALSE]],
		'sprayer' => [ACTION_TRAITEMENT, ['capacity' => 15.5]],
	];

	private array $actions;

	protected function getTransactionModel(): \ModuleModel {
		return new ToolModel();
	}

	private function requireDecor(): bool {

		$this->actions = [];

		foreach([ACTION_FERTILISATION, ACTION_SEMIS_PEPINIERE, ACTION_TRAITEMENT] as $fqn) {

			$eAction = ActionLib::getByStructure($this->eStructure, fqn: $fqn);

			if($this->assertDecorPresent($eAction->notEmpty(), 'l\'action '.$fqn.' sur F1') === FALSE) {
				return FALSE;
			}

			$this->actions[$fqn] = $eAction['id'];

		}

		return TRUE;

	}

	/** Un numéro d'AMM du catalogue qu'aucun produit de F1 ne porte, à diluer ou prêt à l'emploi. */
	private function getAmm(bool $readyToUse): ?string {

		$amms = array_keys(ToolLib::getPhytoIdsByAmm($this->eStructure));

		return \reference\Phyto::model()
			->whereAmm('NOT IN', $amms, if: $amms !== [])
			->where('functions IS NOT NULL')
			->whereFormulation($readyToUse ? 'IN' : 'NOT IN', \reference\Phyto::READY_TO_USE)
			->whereFormulation('NOT LIKE', '%prêt à l\'emploi%', if: $readyToUse === FALSE)
			->sort(['amm' => SORT_ASC])
			->getValue('amm');

	}

	private function getBody(?string $routineName, mixed $routineValue): array {

		return [
			'name' => 'Matériel du décor '.uniqid(),
			'action' => ($routineName === NULL) ? NULL : $this->actions[self::ROUTINES[$routineName][0]],
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => $routineName,
			'routineValue' => $routineValue
		];

	}

	private function post(array $body): array {
		return $this->callApi('POST', 'tool', body: $body);
	}

	private function put(int $id, array $body): array {
		return $this->callApi('PUT', 'tool/{id}', body: $body, get: ['id' => $id]);
	}

	private function read(int $id): array {
		return $this->callApi('GET', 'tool/{id}', get: ['id' => $id])['body'];
	}

	private function createTool(?string $routineName, ?array $routineValue): int {

		$response = $this->post($this->getBody($routineName, $routineValue));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		return $response['body']['id'];

	}

	private function countTools(): int {

		return Tool::model()
			->whereStructure($this->eStructure)
			->count();

	}

	/** Un seul refus, sous le nom attendu et, quand il est donné, avec sa phrase. */
	private function assertRefused(string $code, array $response, string $label, ?string $message = NULL): void {

		$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], $label.' '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		if($message !== NULL) {
			$this->assertEquals($message, $response['body'][0]['message'] ?? NULL, $label);
		}

	}

	public function testLostKeysAreRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$ammReady = $this->getAmm(readyToUse: TRUE);

		if($this->assertDecorPresent($ammReady !== NULL, 'un produit prêt à l\'emploi au catalogue') === FALSE) {
			return;
		}

		$messages = [
			'' => s("Avec routineName à null, envoyez null."),
			'fertilizer' => s("Envoyez les seules clés n, p, k et mgo, en nombres positifs."),
			'tray' => s("Envoyez les seules clés value, length et width."),
			'phyto' => s("Envoyez les seules clés amm, dose, unit et water, et water à null avec un produit prêt à l'emploi."),
			'sprayer' => s("Envoyez la seule clé capacity."),
		];

		$cases = [
			[NULL, ['n' => 5]],
			[NULL, 'x'],
			['fertilizer', ['n' => -1]],
			['fertilizer', ['s' => 4] + self::ROUTINES['fertilizer'][1]],
			['tray', ['organic' => TRUE] + self::ROUTINES['tray'][1]],
			['phyto', ['amm' => $ammReady] + self::ROUTINES['phyto'][1]],
			['sprayer', ['value' => 77] + self::ROUTINES['sprayer'][1]],
		];

		// Chaque type de matériel a sa phrase, qu'un type neuf doit recevoir aussi
		$routineNames = array_keys(RoutineLib::list());

		$this->assertEquals(array_keys(self::ROUTINES), $routineNames, 'les types que ce test sait poster');

		foreach($routineNames as $routineName) {
			$cases[] = [$routineName, ['color' => 'bleu'] + self::ROUTINES[$routineName][1]];
		}

		foreach($cases as [$routineName, $routineValue]) {

			$label = json_encode([$routineName, $routineValue]);
			$id = $this->createTool($routineName, self::ROUTINES[$routineName ?? ''][1] ?? NULL);
			$before = $this->read($id);
			$count = $this->countTools();

			$this->assertRefused(self::UNAVAILABLE, $this->post($this->getBody($routineName, $routineValue)), 'POST '.$label, $messages[$routineName ?? '']);
			$this->assertRefused(self::UNAVAILABLE, $this->put($id, ['routineValue' => $routineValue] + $before), 'PUT '.$label, $messages[$routineName ?? '']);
			$this->assertRefused(self::UNAVAILABLE, $this->put($id, ['properties' => ['routineName', 'routineValue'], 'routineName' => $routineName, 'routineValue' => $routineValue]), 'PUT partiel '.$label);

			$this->assertEquals([$count, $before], [$this->countTools(), $this->read($id)], $label.' : rien ne s\'écrit');

		}

	}

	public function testReadToolIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$amm = $this->getAmm(readyToUse: FALSE);
		$ammReady = $this->getAmm(readyToUse: TRUE);

		if($this->assertDecorPresent($amm !== NULL and $ammReady !== NULL, 'un produit à diluer et un produit prêt à l\'emploi au catalogue') === FALSE) {
			return;
		}

		foreach([
			[NULL, NULL],
			['fertilizer', self::ROUTINES['fertilizer'][1]],
			['tray', self::ROUTINES['tray'][1]],
			['phyto', self::ROUTINES['phyto'][1]],
			['phyto', ['amm' => $amm, 'dose' => 1.5, 'unit' => 'L/ha', 'water' => 200]],
			['phyto', ['amm' => $ammReady, 'dose' => 1.5, 'unit' => 'kg/ha', 'water' => NULL]],
			['sprayer', self::ROUTINES['sprayer'][1]],
		] as [$routineName, $routineValue]) {

			$id = $this->createTool($routineName, $routineValue);
			$read = $this->read($id);

			foreach((array)$routineValue as $key => $value) {
				$this->assertEquals($value, $read['routineValue'][$key], $routineName.'.'.$key);
			}

			$response = $this->put($id, $read);
			$this->assertEquals([200, $read], [$response['status'], $this->read($id)], json_encode($response['body']));

			$response = $this->put($id, ['properties' => ['routineName', 'routineValue'], 'routineName' => $read['routineName'], 'routineValue' => $read['routineValue']]);
			$this->assertEquals([200, $read], [$response['status'], $this->read($id)], json_encode($response['body']));

			$response = $this->post(['name' => 'Matériel recréé '.uniqid()] + array_diff_key($read, array_flip(['id', 'vignette', 'status'])));
			$this->assertEquals([201, $read['routineName'], $read['routineValue']], [$response['status'], $response['body']['routineName'] ?? NULL, $response['body']['routineValue'] ?? NULL], json_encode($response['body']));

		}

	}

	/** Un numéro d'AMM envoyé en nombre, ou entouré d'espaces, est celui du catalogue. */
	public function testAmmIsRead(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$amm = $this->getAmm(readyToUse: FALSE);

		if($this->assertDecorPresent($amm !== NULL, 'un produit à diluer au catalogue') === FALSE) {
			return;
		}

		foreach([(int)$amm, ' '.$amm.' '] as $value) {
			$id = $this->createTool('phyto', ['amm' => $value, 'dose' => 1.5, 'unit' => 'L/ha']);
			$this->assertEquals($amm, $this->read($id)['routineValue']['amm']);
		}

	}

	/** Une remise à jour du catalogue change ce que le matériel relu dit du produit : il se renvoie quand même. */
	public function testCatalogChangedIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$amm = $this->getAmm(readyToUse: FALSE);
		$ammReady = $this->getAmm(readyToUse: TRUE);

		if($this->assertDecorPresent($amm !== NULL and $ammReady !== NULL, 'un produit à diluer et un produit prêt à l\'emploi au catalogue') === FALSE) {
			return;
		}

		$id = $this->createTool('phyto', ['amm' => $amm, 'dose' => 1.5, 'unit' => 'L/ha', 'water' => 200]);
		$catalog = $this->read($id)['routineValue'];

		$stored = ['functions' => 'Fonction d\'avant', 'formulation' => NULL, 'organic' => $catalog['organic'] === FALSE] + $catalog;

		Tool::model()
			->whereId($id)
			->update(['routineValue' => $stored]);

		$read = $this->read($id);
		$this->assertEquals('Fonction d\'avant', $read['routineValue']['functions']);

		// Le réglage renvoyé tel quel, puis avec une autre dose, qui ne laisse pas passer la valeur enregistrée
		foreach([1.5, 2.5] as $dose) {

			$response = $this->put($id, ['routineValue' => ['dose' => $dose] + $read['routineValue']] + $read);
			$this->assertEquals([200, ['dose' => $dose] + $catalog], [$response['status'], ['dose' => $this->read($id)['routineValue']['dose']] + $this->read($id)['routineValue']], json_encode($response['body']));

		}

		$response = $this->post(['routineValue' => ['readyToUse' => TRUE] + $stored] + $this->getBody('phyto', NULL));
		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		// Une fonction et une formulation que le catalogue ne donne pas, ici pour un produit qu'il n'a pas
		$response = $this->post($this->getBody('phyto', ['functions' => 'Herbicide', 'formulation' => 'Granulé'] + self::ROUTINES['phyto'][1]));
		$this->assertEquals([201, NULL, NULL], [$response['status'], $response['body']['routineValue']['functions'] ?? NULL, $response['body']['routineValue']['formulation'] ?? NULL], json_encode($response['body']));

		// Un produit enregistré avec sa bouillie, que le catalogue dit depuis prêt à l'emploi
		$id = $this->createTool('phyto', ['amm' => $ammReady, 'dose' => 1.5, 'unit' => 'L/ha']);
		$catalog = $this->read($id)['routineValue'];

		Tool::model()
			->whereId($id)
			->update(['routineValue' => ['water' => 200, 'readyToUse' => FALSE] + $catalog]);

		$read = $this->read($id);
		$this->assertEquals(200, $read['routineValue']['water']);

		$response = $this->put($id, $read);
		$this->assertEquals([200, $catalog], [$response['status'], $this->read($id)['routineValue']], json_encode($response['body']));

	}

	/** Ce que les messages conseillent, et les clés qu'un client remplit pour dire « aucun ». */
	public function testEmptyValuesAreAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$fertilizer = ['n' => NULL, 'p' => NULL, 'k' => NULL, 'mgo' => NULL];
		$tray = ['value' => 77, 'length' => Tool::TRAY_LENGTH_DEFAULT, 'width' => Tool::TRAY_WIDTH_DEFAULT];
		$phyto = self::ROUTINES['phyto'][1];

		foreach([
			[NULL, NULL, NULL],
			[NULL, [], NULL],
			[NULL, '', NULL],
			[NULL, ['n' => NULL, 'value' => NULL], NULL],
			['fertilizer', [], $fertilizer],
			['fertilizer', ['n' => 0, 'p' => '', 'k' => 0.05], $fertilizer],
			['fertilizer', ['n' => '3.5'], ['n' => 3.5] + $fertilizer],
			['tray', ['value' => 77], $tray],
			['tray', ['value' => '77', 'length' => '', 'width' => NULL], $tray],
			['phyto', ['dose' => 1.5, 'unit' => 'L/ha'], ['water' => NULL] + $phyto],
			['phyto', ['amm' => '', 'dose' => '1.5', 'unit' => 'L/ha', 'water' => ''], ['water' => NULL] + $phyto],
			['sprayer', ['capacity' => '15.5'], self::ROUTINES['sprayer'][1]],
		] as [$routineName, $routineValue, $expected]) {

			$response = $this->post($this->getBody($routineName, $routineValue));
			$label = json_encode([$routineName, $routineValue, $response['body']]);

			$this->assertEquals(201, $response['status'], $label);

			$stored = Tool::model()->whereId($response['body']['id'] ?? NULL)->getValue('routineValue');

			$this->assertEquals($expected === NULL, $stored === NULL, $label);

			foreach((array)$expected as $key => $value) {
				$this->assertEquals($value, $stored[$key], $label.' '.$key);
			}

		}

	}

	/** Le geste d'une synchronisation de stock, sur un matériel sans routine créé depuis l'écran, dont le réglage est un tableau vide. */
	public function testStockSynchronizationIsAccepted(): void {

		$id = $this->createTool(NULL, NULL);

		Tool::model()
			->whereId($id)
			->update(['routineValue' => []]);

		$response = $this->put($id, ['properties' => ['stock'], 'stock' => 12]);
		$this->assertEquals([200, 12], [$response['status'], $response['body']['stock'] ?? NULL], json_encode($response['body']));

		$response = $this->put($id, ['stock' => 13] + $this->read($id));
		$this->assertEquals([200, 13], [$response['status'], $response['body']['stock'] ?? NULL], json_encode($response['body']));

	}

	/** Un type de matériel refusé porte seul l'erreur : le réglage, qui en dépend, ne se juge pas. */
	public function testInvalidRoutineStaysAlone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		[$fqn, $routineValue] = self::ROUTINES['tray'];
		$id = $this->createTool('tray', $routineValue);
		$before = $this->read($id);

		foreach([
			'une autre action' => ['action' => $this->actions[ACTION_FERTILISATION]],
			'une routine inconnue' => ['routineName' => 'tracteur'],
			'aucune action' => ['action' => NULL],
		] as $label => $change) {

			$this->assertRefused('Tool::routineName.routine', $this->post($change + $this->getBody('tray', $routineValue)), 'POST '.$label, s("Choisissez un type de matériel et une action qui vont ensemble."));
			$this->assertRefused('Tool::routineName.routine', $this->put($id, $change + $before), 'PUT '.$label);

		}

		$this->assertRefused('Tool::routineName.routine', $this->put($id, ['properties' => ['routineName', 'routineValue'], 'routineName' => 'sprayer', 'routineValue' => ['capacity' => 15.5]]), 'PUT partiel');

		$this->assertEquals($before, $this->read($id), 'rien ne s\'écrit');

	}

	/** Une action refusée porte seule l'erreur : ni le type de matériel ni son réglage ne se jugent sans elle. */
	public function testInvalidActionStaysAlone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$id = $this->createTool('tray', self::ROUTINES['tray'][1]);
		$before = $this->read($id);

		foreach([999999999, 'x', ['x']] as $action) {

			foreach(['tray', 'sprayer'] as $routineName) {

				$change = ['action' => $action, 'routineName' => $routineName, 'routineValue' => self::ROUTINES[$routineName][1]];
				$label = json_encode([$action, $routineName]);

				$this->assertRefused('Tool::action.check', $this->post($change + $this->getBody('tray', NULL)), 'POST '.$label);
				$this->assertRefused('Tool::action.check', $this->put($id, $change + $before), 'PUT '.$label);

			}

		}

		$this->assertEquals($before, $this->read($id), 'rien ne s\'écrit');

	}

	/** Un matériel relu qui change de type garde le réglage de l'ancien : il se juge comme un réglage neuf. */
	public function testReadValueIsJudgedWithAnotherRoutine(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(['tray', 'sprayer'] as $routineName) {

			$id = $this->createTool($routineName, self::ROUTINES[$routineName][1]);
			$before = $this->read($id);

			$this->assertRefused(self::UNAVAILABLE, $this->put($id, ['routineName' => NULL] + $before), $routineName.' vers null, corps complet', s("Avec routineName à null, envoyez null."));
			$this->assertRefused(self::UNAVAILABLE, $this->put($id, ['properties' => ['routineName', 'routineValue'], 'routineName' => NULL, 'routineValue' => $before['routineValue']]), $routineName.' vers null, partiel');
			$this->assertRefused(self::UNAVAILABLE, $this->put($id, ['routineName' => 'fertilizer', 'action' => $this->actions[ACTION_FERTILISATION]] + $before), $routineName.' vers fertilizer', s("Envoyez les seules clés n, p, k et mgo, en nombres positifs."));

			$this->assertEquals($before, $this->read($id), 'rien ne s\'écrit');

			$response = $this->put($id, ['routineName' => 'fertilizer', 'action' => $this->actions[ACTION_FERTILISATION], 'routineValue' => ['n' => 3.5, 'p' => NULL]] + $before);
			$this->assertEquals([200, 3.5], [$response['status'], $this->read($id)['routineValue']['n'] ?? NULL], json_encode($response['body']));

		}

		$id = $this->createTool('tray', self::ROUTINES['tray'][1]);

		$response = $this->put($id, ['properties' => ['routineName', 'routineValue'], 'routineName' => NULL, 'routineValue' => NULL]);
		$this->assertEquals([200, NULL, NULL], [$response['status'], $this->read($id)['routineName'], $this->read($id)['routineValue']], json_encode($response['body']));

	}

	/** Un type faux est refusé sous le nom du réglage, sans erreur du serveur ni valeur perdue. */
	public function testWrongTypeIsRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$types = ['faux' => FALSE, 'vrai' => TRUE, 'texte' => 'x', 'liste' => ['x'], 'objet' => ['x' => 1]];

		$cases = [
			['fertilizer', 'n', self::UNAVAILABLE, $types],
			['fertilizer', 'mgo', self::UNAVAILABLE, $types],
			['tray', 'value', 'Tool::routineValue.tray', $types + ['zéro' => 0, 'vide' => '', 'décimal' => 1.5]],
			['tray', 'length', 'Tool::routineValue.traySize', $types + ['zéro' => 0, 'vide' => '', 'décimal' => 1.5]],
			['phyto', 'amm', 'Tool::routineValue.phytoAmm', $types + ['zéro' => 0, 'accent' => 'é']],
			['phyto', 'dose', 'Tool::routineValue.phytoDose', $types + ['zéro' => 0, 'vide' => '']],
			['phyto', 'unit', 'Tool::routineValue.phytoDose', $types + ['zéro' => 0, 'vide' => '']],
			['phyto', 'water', 'Tool::routineValue.phytoWater', $types + ['zéro' => 0]],
			['sprayer', 'capacity', 'Tool::routineValue.sprayer', $types + ['zéro' => 0, 'vide' => '']],
		];

		foreach($cases as [$routineName, $key, $code, $values]) {
			foreach($values as $label => $value) {

				$response = $this->post($this->getBody($routineName, [$key => $value] + self::ROUTINES[$routineName][1]));

				// Le contrôle de la routine nomme son refus, que l'étape `routine` double d'un second sans détail
				$this->assertEquals(
					[400, $code, []],
					[$response['status'], $response['body'][0]['code'] ?? NULL, array_diff(array_column($response['body'], 'code'), [$code, 'Tool::routineValue.routine'])],
					$routineName.'.'.$key.' '.$label.' '.json_encode($response['body'], JSON_UNESCAPED_UNICODE)
				);

			}
		}

		// Le réglage entier d'un autre type, et le type de matériel lui-même
		foreach([5, TRUE, 'x', ['x']] as $value) {
			$this->assertRefused(self::UNAVAILABLE, $this->post($this->getBody('fertilizer', $value)), 'routineValue '.json_encode($value));
		}

		foreach([0, 5, TRUE, ['x']] as $value) {

			$response = $this->post(['routineName' => $value] + $this->getBody('tray', self::ROUTINES['tray'][1]));

			$this->assertEquals(400, $response['status'], json_encode([$value, $response['body']]));
			$this->assertEquals(1, count($response['body']), json_encode([$value, $response['body']]));
			$this->assertTrue(str_starts_with($response['body'][0]['code'] ?? '', 'Tool::routineName.'), json_encode([$value, $response['body']]));

		}

	}

	/** Les exemples de la référence, un par champ, composent un matériel qui se crée puis se modifie. */
	public function testDocumentedExampleIsAccepted(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		// Toute la référence : un module seul n'y prend pas le nom qui le distingue de ses homonymes
		$schemas = \dev\ApiDocLib::buildOpenApiSpec(\dev\ApiDocLib::getDocumentedModules(), $libModule)['components']['schemas'];

		// L'action de l'exemple n'existe pas dans la structure, les autres valeurs sont les siennes
		$example = ['action' => NULL] + array_map(fn(array $property) => $property['example'] ?? NULL, $schemas['ToolWrite']['properties']);

		$create = $this->post($example);
		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$response = $this->put($create['body']['id'], $example);
		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		// Chaque clé qu'une routine enregistre est décrite, et aucune autre
		$keys = array_merge(...array_values(array_map(fn(array $routine) => array_keys($routine[1]), self::ROUTINES)));
		$documented = array_keys($schemas['ToolWrite']['properties']['routineValue']['properties']);

		sort($keys);
		sort($documented);

		$this->assertEquals($keys, $documented);
		$this->assertEquals(array_keys(RoutineLib::list()), $schemas['ToolWrite']['properties']['routineName']['enum']);

	}

	/** Un produit pris au catalogue par une intervention se construit sans son type, qu'il porte déjà (`ToolLib::createPhytoFromCatalog()`). */
	public function testValueAloneIsBuilt(): void {

		$eTool = ToolLib::getNewTool($this->eStructure, 'phyto');

		$fw = new \FailWatch();

		$eTool->build(['routineValue'], [
			'routineValue' => ['amm' => NULL, 'dose' => 1.5, 'unit' => 'L/ha', 'water' => NULL]
		]);

		$this->assertTrue($fw->ok(), json_encode($fw->format()));
		$this->assertEquals(1.5, $eTool['routineValue']['dose'] ?? NULL);

	}

	/** Le formulaire du matériel poste des champs que la routine n'a pas : ils s'effacent sans erreur, comme avant. */
	public function testScreenIsNotJudged(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			['', ['value' => '77', 'length' => '', 'width' => ''], NULL],
			['tray', ['value' => '77', 'length' => '', 'width' => '', 'color' => 'bleu'], ['value' => 77, 'length' => Tool::TRAY_LENGTH_DEFAULT, 'width' => Tool::TRAY_WIDTH_DEFAULT]],
		] as [$routineName, $routineValue, $expected]) {

			$eTool = ToolLib::getById($this->createTool('tray', self::ROUTINES['tray'][1]), Tool::getSelection());

			$fw = new \FailWatch();

			$eTool->build(['routineName', 'routineValue'], [
				'routineName' => $routineName,
				'routineValue' => $routineValue
			], new \PropertyList('update'));

			$this->assertTrue($fw->ok(), json_encode($fw->format()));
			$this->assertEquals($expected, $eTool['routineValue']);

		}

	}

}
?>

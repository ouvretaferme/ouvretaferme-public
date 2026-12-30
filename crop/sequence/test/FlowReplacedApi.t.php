<?php
namespace sequence;

/**
 * Une valeur qu'une intervention d'itinéraire ne garde pas était écartée derrière un 200 ou un 201 : une période à côté
 * d'une semaine unique, une année ou une saison que le cycle de l'itinéraire n'emploie pas, des apports hors d'une
 * fertilisation, un matériel d'une autre action. Elle est maintenant refusée sous le nom de son champ, et l'écran
 * enregistre toujours ce qu'il enregistrait.
 *
 * Lancement : dev/test package=sequence file=FlowReplacedApi
 */
class FlowReplacedApiTest extends \series\SeriesFixtureTest {

	const PERIOD = ['weekOnly', 'yearOnly', 'weekStart', 'yearStart', 'weekStop', 'yearStop', 'frequency'];
	const SEASON = ['seasonOnly', 'seasonStart', 'seasonStop'];
	const ACTION = ['action', 'methods', 'tools', 'products', 'fertilizer'];

	const WEEK = ['weekOnly' => 8, 'yearOnly' => 0];
	const INTERVAL = ['weekStart' => 10, 'yearStart' => 0, 'weekStop' => 32, 'yearStop' => 0, 'frequency' => Flow::W2];

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	private function requireDecor(): bool {

		return (
			$this->requireAction(ACTION_PLANTATION) and
			$this->requireAction(ACTION_RECOLTE) and
			$this->requireAction(ACTION_FERTILISATION) and
			$this->requireAction(ACTION_TRAITEMENT)
		);

	}

	private function getSequencePerennial(): Sequence {

		return $this->once('sequencePerennial', function() {

			$response = $this->callApi('POST', 'sequence', body: [
				'name' => 'Itinéraire pérenne du décor '.uniqid(),
				'cycle' => Sequence::PERENNIAL,
				'perennialLifetime' => 4,
				'description' => NULL,
				'use' => Sequence::BED,
				'bedWidth' => 80,
				'alleyWidth' => 40,
				'plantsList' => [$this->createPlant()['id']]
			]);

			$this->assertEquals(201, $response['status'], json_encode($response['body']));

			return SequenceLib::getById($response['body']['id']);

		});

	}

	/** Une plantation, l'action qui n'a ni apports ni produit, sans semaine ni saison : chaque cas pose les siennes. */
	private function getBody(array $more = [], Sequence $eSequence = new Sequence()): array {

		if($eSequence->empty()) {
			$eSequence = $this->getSequence();
		}

		return $more + [
			'sequence' => $eSequence['id'],
			'crop' => $this->getCrops($eSequence)->first()['id'],
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
			'methods' => [],
			'tools' => [],
			'products' => [],
			'description' => NULL,
			'fertilizer' => NULL
		] + array_fill_keys([...self::PERIOD, ...self::SEASON], NULL);

	}

	private function createByApi(array $body): array {

		$response = $this->callApi('POST', 'sequenceFlow', body: $body);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	/** Les champs d'une même liste se modifient ensemble : ceux que le cas ne nomme pas partent tels que relus. */
	private function put(array $flow, array $properties, array $more): array {

		return $this->callApi('PUT', 'sequenceFlow/{id}',
			body: ['properties' => $properties] + $more + array_intersect_key($this->read($flow), array_flip($properties)),
			get: ['id' => $flow['id']]
		);

	}

	private function read(array $flow): array {
		return $this->callApi('GET', 'sequenceFlow/{id}', get: ['id' => $flow['id']])['body'];
	}

	private function countFlows(): int {
		return Flow::model()->whereStructure($this->eStructure)->count();
	}

	private function assertRefused(array $properties, array $response, string $label = ''): void {

		$this->assertEquals(
			[400, array_map(fn(string $property) => 'Flow::'.$property.'.unavailable', $properties)],
			[$response['status'], array_column($response['body'], 'code')],
			$label.' : '.json_encode($response['body'])
		);

		foreach($properties as $key => $property) {
			$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => $property]), $response['body'][$key]['message'] ?? NULL, 'la phrase est celle du champ '.$property);
		}

	}

	private function createTool(string $actionFqn, ?string $routineName = NULL): \work\Tool {

		$eTool = new \work\Tool([
			'name' => 'Matériel du décor '.uniqid(),
			'structure' => $this->eStructure,
			'action' => $this->getAction($actionFqn),
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => $routineName,
			'routineValue' => match($routineName) {
				NULL => NULL,
				'fertilizer' => ['n' => 5.0, 'p' => NULL, 'k' => NULL, 'mgo' => NULL],
				'phyto' => ['amm' => NULL, 'dose' => 1.0, 'unit' => 'kg/ha', 'water' => NULL, 'functions' => NULL, 'formulation' => NULL, 'organic' => FALSE, 'readyToUse' => FALSE]
			},
		]);

		\work\ToolLib::create($eTool);

		return $eTool;

	}

	private function createMethod(string $actionFqn): \work\Method {

		$eMethod = new \work\Method(['structure' => $this->eStructure, 'name' => 'Méthode du décor '.uniqid(), 'action' => $this->getAction($actionFqn)]);

		\work\MethodLib::create($eMethod);

		return $eMethod;

	}

	/** Chaque champ écarté, à la création : le client relisait un null à la place de ce qu'il venait d'envoyer. */
	public function testCreateRefusesUnusedValue(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eSequence = $this->getSequence();
		$eSequencePerennial = $this->getSequencePerennial();

		foreach([
			[$eSequence, 'weekStart', self::WEEK, ['weekStart' => 10]],
			[$eSequence, 'weekStop', self::WEEK, ['weekStop' => 32]],
			[$eSequence, 'yearStart', self::WEEK, ['yearStart' => 0]],
			[$eSequence, 'yearStop', self::WEEK, ['yearStop' => 1]],
			[$eSequence, 'frequency', self::WEEK, ['frequency' => Flow::W2]],
			[$eSequence, 'yearOnly', self::INTERVAL, ['yearOnly' => 0]],
			[$eSequence, 'yearStart', self::INTERVAL, ['yearStart' => 2]],
			[$eSequence, 'yearStop', self::INTERVAL, ['yearStop' => 2]],
			[$eSequence, 'yearOnly', self::WEEK, ['yearOnly' => 2]],
			[$eSequence, 'yearOnly', self::WEEK, ['yearOnly' => -2]],
			[$eSequence, 'seasonOnly', self::WEEK, ['seasonOnly' => 1]],
			[$eSequence, 'seasonStart', self::WEEK, ['seasonStart' => 1]],
			[$eSequence, 'seasonStop', self::WEEK, ['seasonStop' => 2]],
			[$eSequencePerennial, 'yearOnly', ['weekOnly' => 8, 'seasonOnly' => 1], ['yearOnly' => 0]],
			[$eSequencePerennial, 'yearStart', ['yearStart' => NULL, 'yearStop' => NULL, 'seasonOnly' => 1] + self::INTERVAL, ['yearStart' => 0]],
			[$eSequencePerennial, 'seasonStart', ['weekOnly' => 8, 'seasonOnly' => 1], ['seasonStart' => 2]],
			[$eSequencePerennial, 'seasonStop', ['weekOnly' => 8, 'seasonOnly' => 1], ['seasonStop' => 3]],
			[$eSequence, 'fertilizer', self::WEEK, ['fertilizer' => ['n' => 10]]],
			[$eSequence, 'fertilizer', ['action' => $this->getAction(ACTION_FERTILISATION)['id']] + self::WEEK, ['fertilizer' => ['n' => '1,5', 'p' => 5]]],
			[$eSequence, 'fertilizer', ['action' => $this->getAction(ACTION_FERTILISATION)['id']] + self::WEEK, ['fertilizer' => ['n' => 10, 's' => 20]]],
		] as [$eSequenceCase, $property, $kept, $more]) {

			$label = $eSequenceCase['cycle'].' '.json_encode($more + $kept);
			$count = $this->countFlows();

			$this->assertRefused([$property], $this->callApi('POST', 'sequenceFlow', body: $this->getBody($more + $kept, $eSequenceCase)), $label);
			$this->assertEquals($count, $this->countFlows(), 'aucune intervention ne se crée');

		}

		// La phrase demande null pour le champ de trop : les mêmes corps sans lui se créent
		$this->createByApi($this->getBody(self::WEEK));
		$this->createByApi($this->getBody(self::INTERVAL));
		$this->createByApi($this->getBody(['weekOnly' => 8, 'seasonOnly' => 1], $eSequencePerennial));
		$this->createByApi($this->getBody(['yearStart' => NULL, 'yearStop' => NULL, 'seasonStart' => 1, 'seasonStop' => 3] + self::INTERVAL, $eSequencePerennial));

	}

	public function testUpdateRefusesUnusedValue(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$week = $this->createByApi($this->getBody(self::WEEK));
		$interval = $this->createByApi($this->getBody(self::INTERVAL));
		$perennial = $this->createByApi($this->getBody(['weekOnly' => 8, 'seasonOnly' => 1], $this->getSequencePerennial()));

		foreach([
			[$week, self::PERIOD, ['weekStart', 'yearStart', 'weekStop', 'yearStop', 'frequency'], self::INTERVAL],
			[$week, self::PERIOD, ['frequency'], ['frequency' => Flow::W1]],
			[$interval, self::PERIOD, ['yearOnly'], ['yearOnly' => 0]],
			[$interval, self::PERIOD, ['weekStop'], ['weekOnly' => 9, 'yearOnly' => 0, 'weekStop' => 33]],
			[$week, self::SEASON, ['seasonOnly'], ['seasonOnly' => 1]],
			[$perennial, self::SEASON, ['seasonStart', 'seasonStop'], ['seasonStart' => 1, 'seasonStop' => 2]],
			[$perennial, self::PERIOD, ['yearOnly'], ['yearOnly' => 0]],
			[$week, self::ACTION, ['fertilizer'], ['fertilizer' => ['n' => 10]]],
		] as [$flow, $list, $properties, $more]) {

			$before = $this->read($flow);

			$this->assertRefused($properties, $this->put($flow, $list, $more), json_encode($more));
			$this->assertEquals($before, $this->read($flow), 'rien ne s\'écrit');

		}

	}

	/** Sous une action refusée, rien ne dit au client de retirer un champ : ce qui dépend d'elle n'est pas jugé. */
	public function testInvalidActionStaysAlone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$response = $this->callApi('POST', 'sequenceFlow', body: $this->getBody([
			'action' => PHP_INT_MAX,
			'methods' => [$this->createMethod(ACTION_FERTILISATION)['id']],
			'products' => [$this->createTool(ACTION_FERTILISATION, 'fertilizer')['id']],
			'fertilizer' => ['n' => 10]
		] + self::WEEK));

		$codes = array_column($response['body'], 'code');

		$this->assertEquals([400, 'Flow::action.check'], [$response['status'], $codes[0] ?? NULL]);
		$this->assertEquals([], array_filter($codes, fn(string $code) => str_ends_with($code, '.unavailable')), json_encode($response['body']));

	}

	/** Sans semaine ni début de période, il manque une semaine : l'année ou la fin envoyée n'est pas de trop. */
	public function testMissingWeekStaysNamed(): void {

		foreach([[], ['yearOnly' => 0], ['weekStop' => 32, 'yearStop' => 0, 'frequency' => Flow::W2]] as $more) {

			$response = $this->callApi('POST', 'sequenceFlow', body: $this->getBody($more));
			$this->assertEquals([400, ['Flow::weekOnly.empty']], [$response['status'], array_column($response['body'], 'code')], json_encode($more));

		}

		$response = $this->callApi('POST', 'sequenceFlow', body: $this->getBody(['weekOnly' => 8, 'seasonStop' => 2], $this->getSequencePerennial()));
		$this->assertEquals([400, ['Flow::seasonOnly.empty']], [$response['status'], array_column($response['body'], 'code')], 'une saison de fin seule');

	}

	/** La forme de la fenêtre se change dans les deux sens, la fenêtre relue renvoyée à côté de la nouvelle comprise. */
	public function testPeriodChanged(): void {

		$flow = $this->createByApi($this->getBody(self::INTERVAL));

		$response = $this->put($flow, self::PERIOD, ['weekOnly' => 9, 'yearOnly' => 0]);
		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([9, 0, NULL, NULL, NULL, NULL, NULL], array_map(fn(string $property) => $response['body'][$property], self::PERIOD));

		$response = $this->put($flow, self::PERIOD, ['weekOnly' => NULL, 'yearOnly' => NULL] + self::INTERVAL);
		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([NULL, NULL, 10, 32, Flow::W2], [$response['body']['weekOnly'], $response['body']['yearOnly'], $response['body']['weekStart'], $response['body']['weekStop'], $response['body']['frequency']]);

		$flow = $this->createByApi($this->getBody(['weekOnly' => 8, 'seasonStart' => 1, 'seasonStop' => 3], $this->getSequencePerennial()));

		$response = $this->put($flow, self::SEASON, ['seasonOnly' => 2]);
		$this->assertEquals([200, 2, NULL, NULL], [$response['status'], $response['body']['seasonOnly'] ?? NULL, $response['body']['seasonStart'] ?? NULL, $response['body']['seasonStop'] ?? NULL], json_encode($response['body']));

	}

	/** Une référence écartée refuse la liste, à la création comme en modification, et ne vide pas celle qui est enregistrée. */
	public function testReferencesRefused(): void {

		if($this->requireDecor() === FALSE or $this->requireStructureForeign() === FALSE) {
			return;
		}

		$eMethod = $this->createMethod(ACTION_PLANTATION);
		$eTool = $this->createTool(ACTION_PLANTATION);
		$eToolFertilizer = $this->createTool(ACTION_FERTILISATION, 'fertilizer');
		$eToolPhyto = $this->createTool(ACTION_TRAITEMENT, 'phyto');

		// Un témoin que build() refuserait à cette structure : il n'existe que pour porter une autre structure
		$eToolForeign = new \work\Tool($eTool->extracts(['action', 'routineName', 'routineValue']) + [
			'structure' => $this->getStructureForeign(),
			'name' => 'Matériel témoin '.uniqid(),
			'status' => \work\Tool::ACTIVE,
		]);
		\work\Tool::model()->insert($eToolForeign);

		foreach([
			['methods', ACTION_PLANTATION, [$eMethod['id']], [[$eMethod['id'], $this->createMethod(ACTION_RECOLTE)['id']], [PHP_INT_MAX]]],
			['tools', ACTION_PLANTATION, [$eTool['id']], [[$eTool['id'], $this->createTool(ACTION_RECOLTE)['id']], [$eToolForeign['id']], [$eTool['id'], PHP_INT_MAX]]],
			['products', ACTION_PLANTATION, [], [[$eToolFertilizer['id']]]],
			['products', ACTION_FERTILISATION, [$eToolFertilizer['id']], [[$eToolFertilizer['id'], $eToolPhyto['id']], ['amm-2190018']]],
			['products', ACTION_TRAITEMENT, [$eToolPhyto['id']], [[$eToolPhyto['id'], $this->createTool(ACTION_TRAITEMENT, 'phyto')['id']], ['amm-2190018'], [$eToolFertilizer['id']]]],
		] as [$property, $actionFqn, $kept, $lists]) {

			$body = ['action' => $this->getAction($actionFqn)['id'], $property => $kept] + self::WEEK;
			$flow = $this->createByApi($this->getBody($body));
			$before = $this->read($flow);

			$this->assertEquals($kept, $before[$property]);

			foreach($lists as $list) {

				$label = $actionFqn.' '.$property.' '.json_encode($list);
				$count = $this->countFlows();

				$this->assertRefused([$property], $this->callApi('POST', 'sequenceFlow', body: $this->getBody([$property => $list] + $body)), $label);
				$this->assertEquals($count, $this->countFlows(), 'aucune intervention ne se crée');

				$this->assertRefused([$property], $this->put($flow, self::ACTION, [$property => $list]), $label.', en modification');
				$this->assertEquals($before, $this->read($flow), 'rien ne s\'écrit');

			}

		}

	}

	/** L'ordre, un doublon, une ligne vide et un nombre écrit en texte ne perdent rien : la liste passe. */
	public function testReferencesWrittenOtherwise(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			['tools', ACTION_PLANTATION, $this->createTool(ACTION_PLANTATION)['id'], $this->createTool(ACTION_PLANTATION)['id']],
			['products', ACTION_FERTILISATION, $this->createTool(ACTION_FERTILISATION, 'fertilizer')['id'], $this->createTool(ACTION_FERTILISATION, 'fertilizer')['id']]
		] as [$property, $actionFqn, $a, $b]) {

			foreach([
				[[$b, $a], [$a, $b]],
				[['', $a], [$a]],
				[[$a, $a], [$a]],
				[[(string)$b, (string)$a], [$a, $b]],
				[[''], []],
			] as [$list, $expected]) {

				$flow = $this->createByApi($this->getBody(['action' => $this->getAction($actionFqn)['id'], $property => $list] + self::WEEK));
				$this->assertEquals($expected, $flow[$property], $property.' '.json_encode($list));

			}

		}

	}

	/** Une intervention relue se renvoie entière et se recrée, et un matériel rangé ailleurs depuis se renvoie avec elle. */
	public function testReadFlowIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTool = $this->createTool(ACTION_PLANTATION);
		$eSequencePerennial = $this->getSequencePerennial();

		foreach([
			'semaine' => $this->getBody(['tools' => [$eTool['id']], 'methods' => [$this->createMethod(ACTION_PLANTATION)['id']]] + self::WEEK),
			'période' => $this->getBody(['action' => $this->getAction(ACTION_FERTILISATION)['id'], 'fertilizer' => ['n' => 10, 'k' => 0], 'products' => [$this->createTool(ACTION_FERTILISATION, 'fertilizer')['id']]] + self::INTERVAL),
			'pérenne, semaine et saison' => $this->getBody(['weekOnly' => 8, 'seasonOnly' => 1], $eSequencePerennial),
			'pérenne, période et saisons' => $this->getBody(['yearStart' => NULL, 'yearStop' => NULL, 'seasonStart' => 1, 'seasonStop' => 3] + self::INTERVAL, $eSequencePerennial),
		] as $label => $body) {

			$flow = $this->createByApi($body);
			$read = $this->read($flow);

			$response = $this->callApi('PUT', 'sequenceFlow/{id}', body: array_diff_key($read, ['id' => TRUE]), get: ['id' => $flow['id']]);
			$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));
			$this->assertEquals($read, $this->read($flow), $label.' : l\'intervention relue se renvoie telle quelle');

			$again = $this->read($this->createByApi(array_intersect_key($read, $body)));
			$this->assertEquals(array_diff_key($read, ['id' => TRUE]), array_diff_key($again, ['id' => TRUE]), $label.' : l\'intervention relue se recrée telle quelle');

		}

		$flow = $this->createByApi($this->getBody(['tools' => [$eTool['id']]] + self::WEEK));

		// Sans build(), qui garderait l'action d'un matériel déjà employé : une fusion de deux matériels la change en base
		\work\Tool::model()->whereId($eTool)->update(['action' => $this->getAction(ACTION_RECOLTE)]);

		$response = $this->put($flow, self::ACTION, []);
		$this->assertEquals([200, [$eTool['id']]], [$response['status'], $response['body']['tools'] ?? NULL], json_encode($response['body']));

	}

	/** Un apport nul ne se refuse pas sous une fertilisation, et un objet sans valeur ne se refuse nulle part. */
	public function testFertilizerWithoutValueIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$action = $this->getAction(ACTION_FERTILISATION)['id'];

		foreach([0, 0.05, NULL, ''] as $value) {

			$flow = $this->createByApi($this->getBody(['action' => $action, 'fertilizer' => ['n' => 10, 'k' => $value]] + self::WEEK));
			$this->assertEquals([10.0, NULL], [$flow['fertilizer']['n'], $flow['fertilizer']['k'] ?? NULL], json_encode($value));

		}

		foreach([[], ['n' => NULL, 'k' => '']] as $fertilizer) {
			$this->assertEquals(NULL, $this->createByApi($this->getBody(['fertilizer' => $fertilizer] + self::WEEK))['fertilizer'], json_encode($fertilizer));
		}

	}

	/** Le formulaire poste les deux fenêtres et les champs de toutes les actions : ce qui ne sert pas s'écarte sans erreur, comme avant. */
	public function testScreenKeepsFiltering(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eTool = $this->createTool(ACTION_PLANTATION);
		$eSequence = SequenceLib::getById($this->getSequence()['id']);
		$eSequence['cCrop'] = $this->getCrops($eSequence);

		$eFlow = new Flow(['structure' => $this->eStructure, 'sequence' => $eSequence]);

		$fw = new \FailWatch();

		$eFlow->build([...self::ACTION, ...self::PERIOD, ...self::SEASON], [
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
			'methods' => [$this->createMethod(ACTION_RECOLTE)['id']],
			'tools' => [$eTool['id'], $this->createTool(ACTION_RECOLTE)['id']],
			'products' => [$this->createTool(ACTION_FERTILISATION, 'fertilizer')['id']],
			'fertilizer' => ['n' => '10'],
			'period' => 'only',
			'weekOnlyWeek' => '8',
			'yearOnly' => '0',
			'weekStartWeek' => '10',
			'yearStart' => '0',
			'weekStopWeek' => '32',
			'yearStop' => '0',
			'frequency' => Flow::W2,
			'season' => 'only',
			'seasonOnly' => '1',
			'seasonStart' => '1',
			'seasonStop' => '2'
		], new \PropertyList('create'));

		$this->assertEquals(NULL, $fw->getLast());
		$this->assertEquals([[], [$eTool['id']], [], NULL], [$eFlow['methods'], $eFlow['tools'], $eFlow['products'], $eFlow['fertilizer']]);
		$this->assertEquals([8, 0, NULL, NULL, NULL], [$eFlow['weekOnly'], $eFlow['yearOnly'], $eFlow['weekStart'], $eFlow['weekStop'], $eFlow['frequency']]);
		$this->assertEquals([NULL, NULL, NULL], [$eFlow['seasonOnly'], $eFlow['seasonStart'], $eFlow['seasonStop']]);

	}

}
?>

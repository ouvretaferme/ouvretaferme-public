<?php
namespace dev;

/**
 * Une modification sans `properties` renvoie l'élément tel que la lecture l'a rendu. Une clé que la référence déclare
 * `writeOnly` n'y est donc pas : elle n'est ni exigée ni écrite (`ModuleApi::getPropertiesUnread()`). La création l'exige
 * encore, et une clé que la lecture rend reste exigée à la modification.
 *
 * Trois ressources du produit, une par façon de dépendre d'un autre champ : `planned` d'une intervention, `actions` d'une
 * espèce d'itinéraire et `unit` d'une variété. Une sonde sur les variétés règle ses groupes par cas. Les listes d'une trame
 * sont éprouvées par `journal:PatternApi`. `done`, l'autre clé d'une intervention, ne l'est pas ici : il se juge avec le
 * produit et la dose d'un traitement, et son cas vit avec cette règle, dans `series`.
 *
 * Lancement : dev/test package=dev file=ApiWriteOnly
 */
class ApiWriteOnlyTest extends \series\SeriesFixtureTest {

	const PROBE = 'apiWriteOnlyProbeAi/{id}';

	public function setUp(): void {

		parent::setUp();

		ApiWriteOnlyProbeApi::reset();

		// La sonde pose sa route à sa construction, comme une ressource du produit
		new ApiWriteOnlyProbeApi();

	}

	public function tearDown(): void {

		$property = new \ReflectionProperty(\Api::class, 'routes');

		$routes = $property->getValue();
		unset($routes['PUT'][self::PROBE]);

		$property->setValue(NULL, $routes);

		parent::tearDown();

	}

	private function read(string $route, int $id): array {

		$response = $this->callApi('GET', $route, get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'GET '.$route.' : '.json_encode($response['body']));

		return $response['body'];

	}

	/** Le corps lu, renvoyé avec `$changes`, et la réponse acceptée. */
	private function putRead(string $route, int $id, array $changes, string $label): array {

		$response = $this->callApi('PUT', $route, $changes + $this->read($route, $id), ['id' => $id]);

		$this->assertEquals(200, $response['status'], $label.' : '.json_encode($response['body']));

		return is_array($response['body']) ? $response['body'] : [];

	}

	private function assertRefused(array $codes, array $response, string $label): void {
		$this->assertEquals([400, $codes], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
	}

	private function getPlannedTask(): \series\Task {
		return $this->once('plannedTask', fn() => $this->createTask(week: $this->getSeason().'-W20'));
	}

	private function getPlannedWeek(\series\Task $eTask): ?string {
		return \series\Task::model()->whereId($eTask)->getValue('plannedWeek');
	}

	private function getVarietyStocked(): \plant\Variety {

		return $this->once('varietyStocked', function() {

			$eVariety = $this->createVariety();
			$response = $this->callApi('PUT', 'plantVariety/{id}', ['properties' => ['weightSeed1000', 'stock'], 'weightSeed1000' => 3.5, 'stock' => 1000], ['id' => $eVariety['id']]);

			$this->assertEquals([200, 1000], [$response['status'], $this->getStock($eVariety)], 'le stock du décor : '.json_encode($response['body']));

			return $eVariety;

		});

	}

	private function getStock(\plant\Variety $eVariety): ?int {
		return \plant\Variety::model()->whereId($eVariety)->getValue('stock');
	}

	private function getCropBody(): array {

		return [
			'sequence' => $this->createSequence(1)['id'],
			'plant' => $this->createPlant()['id'],
			'distance' => \sequence\Crop::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => NULL,
			'rowSpacing' => NULL,
			'seedling' => \sequence\Crop::SOWING,
			'seedlingSeeds' => 1,
			'yieldExpected' => NULL,
			'mainUnit' => \sequence\Crop::KG,
			'varieties' => [],
			'actions' => [ACTION_SEMIS_DIRECT => ['week' => '2026-W12', 'year' => 0]],
		];

	}

	/** Une espèce semée en place en semaine 12. */
	private function getCropSown(): \sequence\Crop {

		return $this->once('cropSown', function() {

			$response = $this->callApi('POST', 'sequenceCrop', $this->getCropBody());

			$this->assertEquals(201, $response['status'], 'l\'espèce du décor : '.json_encode($response['body']));

			return new \sequence\Crop(['id' => $response['body']['id']]);

		});

	}

	/** Les interventions de l'espèce, leur semaine sous leur action. */
	private function getFlows(\sequence\Crop $eCrop): array {

		$weeks = [];

		foreach(\sequence\Flow::model()->select(['weekOnly', 'action' => ['fqn']])->whereCrop($eCrop)->sort(['id' => SORT_ASC])->getCollection() as $eFlow) {
			$weeks[$eFlow['action']['fqn']] = $eFlow['weekOnly'];
		}

		return $weeks;

	}

	/** Une description corrigée ne demande plus la semaine prévue, et ne l'efface pas. */
	public function testTheReadTaskKeepsItsPlannedWeek(): void {

		$eTask = $this->getPlannedTask();
		$week = $this->getSeason().'-W20';

		$this->assertEquals($week, $this->getPlannedWeek($eTask), 'l\'intervention du décor est prévue');
		$this->assertFalse(array_key_exists('planned', $this->read('task/{id}', $eTask['id'])), 'la lecture ne rend pas planned');

		$this->putRead('task/{id}', $eTask['id'], [], 'relue sans changement');
		$this->assertEquals($week, $this->getPlannedWeek($eTask), 'relue sans changement, en base');

		$body = $this->putRead('task/{id}', $eTask['id'], ['description' => 'Corrigée'], 'description changée');
		$this->assertEquals(['Corrigée', $week], [$body['description'] ?? NULL, $this->getPlannedWeek($eTask)], 'description changée, en base');

		$action = $this->getAction(ACTION_SEMIS_PEPINIERE)['id'];
		$body = $this->putRead('task/{id}', $eTask['id'], ['action' => $action], 'action changée');
		$this->assertEquals([$action, $week], [$body['action'] ?? NULL, $this->getPlannedWeek($eTask)], 'action changée, en base');

		// L'état décide de la date attendue, et une modification ne le change jamais
		$response = $this->callApi('PUT', 'task/{id}', ['status' => \series\Task::DONE] + $this->read('task/{id}', $eTask['id']), ['id' => $eTask['id']]);
		$this->assertRefused(['property_not_written'], $response, 'état changé');
		$this->assertEquals([\series\Task::TODO, $week], [\series\Task::model()->whereId($eTask)->getValue('status'), $this->getPlannedWeek($eTask)], 'état changé, rien n\'est écrit');

	}

	/** Une implantation changée sans ses étapes laisse les interventions de l'ancienne, ce que dit la référence. */
	public function testTheReadCropKeepsItsActions(): void {

		$eCrop = $this->getCropSown();

		$this->assertEquals([ACTION_SEMIS_DIRECT => 12], $this->getFlows($eCrop), 'l\'espèce du décor est semée');

		$body = $this->putRead('sequenceCrop/{id}', $eCrop['id'], ['yieldExpected' => 3], 'rendement changé');
		$this->assertEquals([3.0, [ACTION_SEMIS_DIRECT => 12]], [(float)($body['yieldExpected'] ?? 0), $this->getFlows($eCrop)], 'rendement changé, en base');

		$body = $this->putRead('sequenceCrop/{id}', $eCrop['id'], ['seedling' => \sequence\Crop::YOUNG_PLANT_BOUGHT, 'seedlingSeeds' => NULL], 'implantation changée');
		$this->assertEquals([\sequence\Crop::YOUNG_PLANT_BOUGHT, [ACTION_SEMIS_DIRECT => 12]], [$body['seedling'] ?? NULL, $this->getFlows($eCrop)], 'implantation changée, en base');

	}

	/** Sans unité, le stock est en graines : relu il ne bouge pas, changé il s'écrit tel quel. */
	public function testTheReadVarietyKeepsItsStock(): void {

		$eVariety = $this->getVarietyStocked();

		foreach([
			'nom changé' => [['name' => 'Variété renommée '.uniqid()], 1000],
			'poids de mille graines changé' => [['weightSeed1000' => 7.0], 1000],
			'stock changé' => [['stock' => 8], 8],
		] as $label => [$changes, $stock]) {

			$body = $this->putRead('plantVariety/{id}', $eVariety['id'], $changes, $label);

			$this->assertEquals($changes, array_intersect_key($body, $changes), $label.', relu');
			$this->assertEquals($stock, $this->getStock($eVariety), $label.', le stock en base');

		}

	}

	/** Envoyée avec le corps lu, la clé s'écrit comme avant. */
	public function testTheKeySentIsWritten(): void {

		$eTask = $this->getPlannedTask();
		$this->putRead('task/{id}', $eTask['id'], ['planned' => ['week' => $this->getSeason().'-W21']], 'planned');
		$this->assertEquals($this->getSeason().'-W21', $this->getPlannedWeek($eTask), 'planned, en base');

		$this->putRead('task/{id}', $eTask['id'], ['planned' => NULL], 'planned à null');
		$this->assertEquals(NULL, $this->getPlannedWeek($eTask), 'planned à null, en base');

		$eCrop = $this->getCropSown();
		$this->putRead('sequenceCrop/{id}', $eCrop['id'], ['actions' => [ACTION_SEMIS_DIRECT => ['week' => '2026-W14', 'year' => 0]]], 'actions');
		$this->assertEquals([ACTION_SEMIS_DIRECT => 14], $this->getFlows($eCrop), 'actions, en base');

		$eVariety = $this->getVarietyStocked();
		$this->putRead('plantVariety/{id}', $eVariety['id'], ['unit' => \plant\Variety::UNIT_GRAM, 'stock' => 42], 'unit');
		$this->assertEquals(12000, $this->getStock($eVariety), 'unit, 42 g à 3,5 g les mille graines');

	}

	/** Une clé que la lecture rend manque : elle seule est nommée, et rien n'est écrit. */
	public function testAReadKeyStaysRequired(): void {

		foreach([
			['task/{id}', $this->getPlannedTask()['id'], 'Task', ['description', 'action', 'tools', 'timeExpected'], []],
			['sequenceCrop/{id}', $this->getCropSown()['id'], 'Crop', ['seedling', 'yieldExpected', 'distance', 'varieties'], ['mainUnit' => \sequence\Crop::BUNCH]],
			['plantVariety/{id}', $this->getVarietyStocked()['id'], 'Variety', ['name', 'weightSeed1000', 'numberPlantKilogram', 'stock'], ['supplierSeed' => NULL]],
		] as [$route, $id, $module, $properties, $changes]) {

			$read = $this->read($route, $id);

			foreach($properties as $property) {

				$this->assertTrue(array_key_exists($property, $read), $route.' rend '.$property);

				$response = $this->callApi('PUT', $route, array_diff_key($changes + $read, [$property => TRUE]), ['id' => $id]);

				$this->assertRefused([$module.'::'.$property.'.missing'], $response, $route.' sans '.$property);

			}

			$this->assertEquals($read, $this->read($route, $id), $route.', aucun refus n\'a rien écrit');

		}

	}

	/** À la création, aucune valeur enregistrée ne peut rester : la clé y est exigée comme avant. */
	public function testTheCreationStillRequiresTheKey(): void {

		$body = $this->getCropBody();
		$count = \sequence\Crop::model()->count();

		$this->assertRefused(['Crop::actions.missing'], $this->callApi('POST', 'sequenceCrop', array_diff_key($body, ['actions' => TRUE])), 'POST sequenceCrop sans actions');
		$this->assertEquals($count, \sequence\Crop::model()->count(), 'aucune espèce n\'est ajoutée');
		$this->assertEquals(201, $this->callApi('POST', 'sequenceCrop', $body)['status'], 'le même corps avec actions');

		$eCultivation = $this->getCultivation();

		$body = [
			'status' => \series\Task::TODO,
			'category' => $this->getCategoryCulture()['id'],
			'series' => $eCultivation['series']['id'],
			'cultivation' => $eCultivation['id'],
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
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
			'timeExpected' => NULL,
		];

		$this->assertRefused(['Task::planned.missing'], $this->callApi('POST', 'task', array_diff_key($body, ['planned' => TRUE])), 'POST task sans planned');
		$this->assertEquals(201, $this->callApi('POST', 'task', $body)['status'], 'le même corps avec planned');

		// La création d'une variété n'écrit ni stock ni unité : déclarer `unit` pour la modification ne l'y ouvre pas
		$body = ['plant' => $this->getPlant()['id'], 'name' => 'Variété neuve '.uniqid(), 'supplierSeed' => NULL, 'supplierPlant' => NULL, 'weightSeed1000' => 3.5, 'numberPlantKilogram' => NULL];

		$this->assertRefused(['property_not_written'], $this->callApi('POST', 'plantVariety', $body + ['unit' => \plant\Variety::UNIT_GRAM]), 'POST plantVariety avec unit');
		$this->assertEquals(201, $this->callApi('POST', 'plantVariety', $body)['status'], 'le même corps sans unit');

	}

	/** Une clé d'un groupe se juge avec ses voisines : la taire les laisserait passer sans elle. */
	public function testAKeyOfAGroupStaysRequired(): void {

		$eVariety = $this->getVarietyStocked();
		$body = ['stock' => 8] + $this->read('plantVariety/{id}', $eVariety['id']);

		ApiWriteOnlyProbeApi::$groups = [['unit', 'stock']];

		$this->assertRefused(['Variety::unit.missing'], $this->callApi('PUT', self::PROBE, $body, ['id' => $eVariety['id']]), 'dans un groupe');
		$this->assertEquals(1000, $this->getStock($eVariety), 'rien n\'est écrit');

		ApiWriteOnlyProbeApi::$groups = [['weightSeed1000', 'numberPlantKilogram']];

		$this->assertEquals(200, $this->callApi('PUT', self::PROBE, $body, ['id' => $eVariety['id']])['status'], 'hors du groupe, le même corps passe');
		$this->assertEquals(8, $this->getStock($eVariety), 'et s\'écrit');

	}

	/** Ce qu'une modification partielle construit en plus se construit aussi quand une clé manque, et pas sur un corps entier. */
	public function testAMissingKeyBuildsWhatAPartialWriteBuilds(): void {

		$eVariety = $this->getVarietyStocked();
		$body = $this->read('plantVariety/{id}', $eVariety['id']);
		$properties = ['name', 'supplierSeed', 'supplierPlant', 'weightSeed1000', 'numberPlantKilogram', 'stock'];

		$this->assertEquals(200, $this->callApi('PUT', self::PROBE, $body, ['id' => $eVariety['id']])['status']);
		$this->assertEquals([$properties], ApiWriteOnlyProbeApi::$built, 'sans unit');

		ApiWriteOnlyProbeApi::reset();

		$this->assertEquals(200, $this->callApi('PUT', self::PROBE, $body + ['unit' => NULL], ['id' => $eVariety['id']])['status']);
		$this->assertEquals([], ApiWriteOnlyProbeApi::$built, 'avec unit, le corps est entier');

	}

	/** Un corps qui tait tout ce que la route écrit ne modifie rien : il est refusé, et non accepté derrière un 200. */
	public function testABodyWithNothingToWriteIsRefused(): void {

		$eVariety = $this->getVarietyStocked();

		ApiWriteOnlyProbeApi::$properties = ['unit'];

		$this->assertRefused(['properties_empty'], $this->callApi('PUT', self::PROBE, $this->read('plantVariety/{id}', $eVariety['id']), ['id' => $eVariety['id']]), 'seul unit se modifie, et il manque');

	}

}

/** La modification d'une variété, dont le cas règle les groupes et la liste. */
class ApiWriteOnlyProbeApi extends \plant\Variety_0_1betaApi {

	public static array $groups = [];

	/** La liste de modification, celle du Lib à NULL */
	public static ?array $properties = NULL;

	/** Les propriétés reçues par chaque appel d'`addBuildOnly` */
	public static array $built = [];

	public function __construct() {
		$this->update(ApiWriteOnlyTest::PROBE);
	}

	public static function reset(): void {

		self::$groups = [];
		self::$properties = NULL;
		self::$built = [];

	}

	public function getPropertiesUpdate(\ApiData $data): array|\Closure {
		return self::$properties ?? parent::getPropertiesUpdate($data);
	}

	public function getStandalonePropertiesUpdate(\ApiData $data): array {

		return [
			'exclude' => [],
			'group' => self::$groups,
			'addBuildOnly' => function(array &$properties): void {
				self::$built[] = array_values($properties);
			}
		];

	}

}
?>

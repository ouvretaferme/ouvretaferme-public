<?php
namespace structure;

/**
 * La surface d'un atelier dont le type n'en a pas était effacée derrière un succès. Elle est maintenant refusée sous le nom
 * de son champ, à la création comme en modification.
 *
 * Le type d'un atelier ne se modifie pas (`ProductionLib::getPropertiesUpdate()`) : une surface enregistrée ne peut donc
 * pas cesser de valoir par un `PUT`.
 *
 * Lancement : dev/test package=structure file=ProductionReplacedApi
 */
class ProductionReplacedApiTest extends \dev\ApiTest {

	/** Chaque type, et ceux des deux champs qu'il emploie : avec les deux surfaces, le plein champ seul, et sans surface. */
	const FQNS = [
		'maraichage' => ['area', 'areaGreenhouse'],
		'arboriculture' => ['area'],
		'apiculture' => [],
	];

	const AREAS = ['area' => 1.5, 'areaGreenhouse' => 200];

	protected function getTransactionModel(): \ModuleModel {
		return new ProductionModel();
	}

	/** La clé (structure, fqn) est unique : le décor laisse ces types à la structure du test. */
	public function setUp(): void {

		parent::setUp();

		Production::model()
			->whereStructure($this->eStructure)
			->delete();

	}

	/** Le cache de ProductionLib vit dans redis, hors de la transaction (`ProductionApiTest::tearDown()`). */
	public function tearDown(): void {

		parent::tearDown();

		ProductionLib::deleteCache($this->eStructure);

	}

	private function getBody(string $fqn, array $more = []): array {

		return $more + [
			'fqn' => $fqn,
			'area' => NULL,
			'areaGreenhouse' => NULL,
			'mechanisation' => NULL,
			'organic' => Production::NO,
			'startedAt' => NULL,
			'description' => NULL
		];

	}

	private function create(string $fqn, array $more = []): array {

		$response = $this->callApi('POST', 'production', body: $this->getBody($fqn, $more));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	private function put(array $production, array $body): array {
		return $this->callApi('PUT', 'production/{id}', body: $body, get: ['id' => $production['id']]);
	}

	private function read(array $production): array {
		return $this->callApi('GET', 'production/{id}', get: ['id' => $production['id']])['body'];
	}

	/** Les champs refusés, chacun sous son nom et avec sa phrase. */
	private function assertRefused(array $properties, array $response, string $label): void {

		$this->assertEquals([400, array_map(fn(string $property) => 'Production::'.$property.'.unavailable', $properties)], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));

		foreach($properties as $position => $property) {
			$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => $property]), $response['body'][$position]['message'] ?? NULL, 'la phrase est celle du champ');
		}

	}

	public function testCreateRefusesUnusedArea(): void {

		foreach(self::FQNS as $fqn => $used) {

			$unused = array_values(array_diff(array_keys(self::AREAS), $used));

			if($unused === []) {
				continue;
			}

			$this->assertRefused($unused, $this->callApi('POST', 'production', body: $this->getBody($fqn, self::AREAS)), $fqn);
			$this->assertEquals(0, Production::model()->whereStructure($this->eStructure)->whereFqn($fqn)->count(), $fqn.' : aucun atelier ne se crée');

			// La phrase demande null : le même atelier se crée alors, ses autres surfaces gardées
			$areas = array_replace(self::AREAS, array_fill_keys($unused, NULL));
			$production = $this->create($fqn, $areas);
			$this->assertEquals($areas, array_intersect_key($production, $areas), $fqn);

		}

	}

	public function testUpdateRefusesUnusedArea(): void {

		foreach(self::FQNS as $fqn => $used) {

			$production = $this->create($fqn);

			foreach(self::AREAS as $property => $value) {

				$response = $this->put($production, ['properties' => [$property], $property => $value]);

				if(in_array($property, $used)) {
					$this->assertEquals([200, $value], [$response['status'], $response['body'][$property] ?? NULL], $fqn.' '.$property.' : '.json_encode($response['body']));
				} else {
					$this->assertRefused([$property], $response, $fqn);
					$this->assertRefused([$property], $this->put($production, [$property => $value] + $this->read($production)), $fqn.', corps complet');
				}

			}

			$this->assertEquals(array_replace($production, array_intersect_key(self::AREAS, array_flip($used))), $this->read($production), $fqn.' : rien d\'autre ne s\'écrit');

		}

	}

	/** Zéro est une surface envoyée, un texte vide n'en est pas une. */
	public function testZeroAndEmpty(): void {

		$production = $this->create('apiculture');

		foreach([0, '0', '1,5', '2'] as $value) {
			$this->assertRefused(['area'], $this->put($production, ['properties' => ['area'], 'area' => $value]), json_encode($value));
		}

		foreach([0, '0', '200'] as $value) {
			$this->assertRefused(['areaGreenhouse'], $this->put($production, ['properties' => ['areaGreenhouse'], 'areaGreenhouse' => $value]), json_encode($value));
		}

		foreach([NULL, ''] as $value) {

			$response = $this->put($production, ['properties' => ['area', 'areaGreenhouse'], 'area' => $value, 'areaGreenhouse' => $value]);
			$this->assertEquals([200, NULL, NULL], [$response['status'], $response['body']['area'] ?? NULL, $response['body']['areaGreenhouse'] ?? NULL], json_encode($value));

		}

	}

	public function testWrongTypeIsRefused(): void {

		foreach(['maraichage', 'apiculture'] as $fqn) {

			$production = $this->create($fqn);

			foreach(array_keys(self::AREAS) as $property) {
				foreach([FALSE, TRUE, 'x', ['x']] as $value) {

					$response = $this->put($production, ['properties' => [$property], $property => $value]);
					$this->assertEquals([400, ['Production::'.$property.'.check']], [$response['status'], array_column($response['body'], 'code')], $fqn.' '.json_encode($value));

				}
			}

		}

	}

	/** Un type refusé porte l'erreur : rien ne dit alors si ses surfaces valent. */
	public function testInvalidFqnStaysAlone(): void {

		$response = $this->callApi('POST', 'production', body: $this->getBody('inconnu', self::AREAS));

		$this->assertEquals([400, ['Production::fqn.check']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

	}

	/** Un atelier lu se renvoie et se recrée tel quel, quel que soit son type. */
	public function testReadProductionIsAccepted(): void {

		foreach(self::FQNS as $fqn => $used) {

			$production = $this->create($fqn, array_intersect_key(self::AREAS, array_flip($used)) + ['startedAt' => 2020, 'description' => 'Atelier relu']);
			$read = $this->read($production);

			$response = $this->put($production, $read);
			$this->assertEquals([200, $read], [$response['status'], $this->read($production)], $fqn.' : '.json_encode($response['body']));

			$this->assertEquals(200, $this->callApi('DELETE', 'production/{id}', get: ['id' => $read['id']])['status']);

			$again = $this->create($fqn, array_intersect_key($read, $this->getBody($fqn)));
			$this->assertEquals(array_diff_key($read, ['id' => TRUE]), array_diff_key($this->read($again), ['id' => TRUE]), $fqn);

		}

	}

	/** Les exemples de la référence, un par champ, composent un atelier qui se crée puis se modifie. */
	public function testDocumentedExampleIsAccepted(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		$schemas = \dev\ApiDocLib::buildOpenApiSpec([Production::class], $libModule)['components']['schemas'];
		$getExample = fn(string $schema): array => array_map(fn(array $property) => $property['example'], $schemas[$schema]['properties']);

		$create = $this->callApi('POST', 'production', body: $getExample('ProductionWrite'));
		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$response = $this->put($create['body'], $getExample('ProductionUpdate'));
		$this->assertEquals(200, $response['status'], json_encode($response['body']));

	}

	/** Le formulaire des ateliers poste les deux surfaces de chaque type : celles qui n'y valent pas s'effacent sans erreur. */
	public function testScreenIsNotJudged(): void {

		$fw = new \FailWatch();

		$cProduction = ProductionLib::buildFromInput($this->eStructure, [
			'fqn' => ['apiculture', 'arboriculture'],
			'area' => ['1.5', '2'],
			'areaGreenhouse' => ['200', '300'],
			'mechanisation' => ['', ''],
			'organic' => [Production::NO, Production::NO],
			'startedAt' => ['', ''],
			'description' => ['', '']
		], errorIfEmpty: TRUE);

		$this->assertTrue($fw->ok(), json_encode($fw->format()));
		$this->assertEquals([[NULL, NULL], [2.0, NULL]], $cProduction->makeArray(fn(Production $eProduction) => [$eProduction['area'], $eProduction['areaGreenhouse']]));

		$eProduction = new Production(['structure' => $this->eStructure, 'fqn' => 'apiculture', 'area' => NULL, 'areaGreenhouse' => NULL, 'id' => 1]);
		$eProduction->build(['area', 'areaGreenhouse'], ['area' => '1.5', 'areaGreenhouse' => '200'], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), json_encode($fw->format()));
		$this->assertEquals([NULL, NULL], [$eProduction['area'], $eProduction['areaGreenhouse']]);

	}

}
?>

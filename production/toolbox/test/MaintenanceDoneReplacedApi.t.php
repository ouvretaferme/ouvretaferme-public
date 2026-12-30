<?php
namespace toolbox;

/**
 * Le libellé d'un entretien planifié est celui de l'entretien : un autre était oublié derrière un succès. Il est maintenant
 * refusé sous le nom de son champ. Sans entretien, la ligne porte le sien, comme avant.
 *
 * L'entretien d'une ligne ne se modifie pas (`MaintenanceDoneLib::getPropertiesUpdate()`) : un libellé enregistré ne peut
 * donc pas cesser de valoir par un `PUT`.
 *
 * Lancement : dev/test package=toolbox file=MaintenanceDoneReplacedApi
 */
class MaintenanceDoneReplacedApiTest extends \dev\ApiTest {

	const CLOCK = '2026-06-15 10:00:00';

	private int $equipment;

	protected function getTransactionModel(): \ModuleModel {
		return new MaintenanceDoneModel();
	}

	/** Un matériel créé et suivi par l'API, dont l'historique part de rien. */
	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::CLOCK);

		$tool = $this->callApi('POST', 'tool', body: [
			'name' => 'Matériel du décor '.uniqid(),
			'action' => NULL,
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => NULL,
			'routineValue' => NULL
		])['body'];

		$this->equipment = $this->callApi('POST', 'equipment', body: ['tool' => $tool['id'], 'meter' => Equipment::HOURS, 'registration' => NULL])['body']['id'];

	}

	/** Un entretien tous les six mois, à faire le 1er juillet. */
	private function plan(): int {

		return $this->callApi('POST', 'maintenance', body: [
			'equipment' => $this->equipment,
			'name' => 'Vidange',
			'everyValue' => NULL,
			'everyMonths' => 6,
			'plannedValue' => NULL,
			'plannedDate' => '2026-07-01'
		])['body']['id'];

	}

	private function getBody(?int $maintenance, mixed $name, array $more = []): array {

		return $more + [
			'equipment' => $this->equipment,
			'maintenance' => $maintenance,
			'name' => $name,
			'date' => '2026-06-10',
			'value' => NULL,
			'cost' => NULL,
			'comment' => NULL
		];

	}

	private function post(array $body): array {
		return $this->callApi('POST', 'maintenanceDone', body: $body);
	}

	private function put(int $id, array $body): array {
		return $this->callApi('PUT', 'maintenanceDone/{id}', body: $body, get: ['id' => $id]);
	}

	private function read(int $id): array {
		return $this->callApi('GET', 'maintenanceDone/{id}', get: ['id' => $id])['body'];
	}

	private function count(): int {
		return MaintenanceDone::model()->whereEquipment($this->equipment)->count();
	}

	private function assertRefused(string $code, array $response, mixed $label): void {

		$this->assertEquals([400, ['MaintenanceDone::'.$code]], [$response['status'], array_column($response['body'], 'code')], json_encode([$label, $response['body']]));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'name']), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

	}

	/** Un libellé, celui de l'entretien lui-même, un libellé trop long et un nombre. */
	public function testNameOfPlannedMaintenanceIsRefused(): void {

		$maintenance = $this->plan();
		$names = ['Autre chose', 'Vidange', str_repeat('a', 61), 0, 12];

		foreach($names as $name) {
			$this->assertRefused('name.unavailable', $this->post($this->getBody($maintenance, $name)), $name);
		}

		$this->assertEquals(0, $this->count(), 'aucune ligne ne se crée');
		$this->assertEquals('2026-07-01', $this->callApi('GET', 'maintenance/{id}', get: ['id' => $maintenance])['body']['plannedDate'], 'l\'échéance ne repart pas');

		$id = $this->post($this->getBody($maintenance, NULL))['body']['id'];
		$before = $this->read($id);

		foreach($names as $name) {
			$this->assertRefused('name.unavailable', $this->put($id, ['properties' => ['name'], 'name' => $name]), $name);
			$this->assertRefused('name.unavailable', $this->put($id, ['name' => $name, 'cost' => 10] + $before), $name);
		}

		$this->assertEquals($before, $this->read($id), 'rien ne s\'écrit');

	}

	public function testEmptyNameOfPlannedMaintenanceIsAccepted(): void {

		foreach([NULL, '', '  '] as $name) {

			$response = $this->post($this->getBody($this->plan(), $name));
			$this->assertEquals([201, NULL], [$response['status'], $response['body']['name'] ?? NULL], json_encode([$name, $response['body']]));

			$response = $this->put($response['body']['id'], ['properties' => ['name', 'cost'], 'name' => $name, 'cost' => 12.5]);
			$this->assertEquals([200, NULL, 12.5], [$response['status'], $response['body']['name'] ?? NULL, $response['body']['cost'] ?? NULL], json_encode([$name, $response['body']]));

		}

	}

	public function testNameWithoutMaintenanceIsKept(): void {

		foreach(['Courroie', '0', str_repeat('é', 60)] as $name) {

			$response = $this->post($this->getBody(NULL, $name));
			$this->assertEquals([201, $name], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

			$response = $this->put($response['body']['id'], ['properties' => ['name'], 'name' => 'Pneu']);
			$this->assertEquals([200, 'Pneu'], [$response['status'], $response['body']['name'] ?? NULL], json_encode($response['body']));

		}

		foreach([NULL, ''] as $name) {
			$this->assertRefused('name.required', $this->post($this->getBody(NULL, $name)), $name);
		}

		$this->assertRefused('name.check', $this->post($this->getBody(NULL, str_repeat('a', 61))), 'trop long');

	}

	/** Un booléen ou un tableau n'est pas un texte : refusé sous le nom du champ, il ne se perd pas derrière un succès. */
	public function testWrongTypeIsRefused(): void {

		$maintenance = $this->plan();
		$id = $this->post($this->getBody($maintenance, NULL))['body']['id'];
		$count = $this->count();

		foreach([FALSE, TRUE, ['x']] as $name) {
			foreach([
				$this->post($this->getBody($maintenance, $name)),
				$this->put($id, ['properties' => ['name'], 'name' => $name])
			] as $response) {

				$codes = array_column($response['body'], 'code');
				$this->assertEquals([400, 1, 'MaintenanceDone::name'], [$response['status'], count($codes), explode('.', $codes[0] ?? '')[0]], json_encode([$name, $response['body']]));

			}
		}

		$this->assertRefused('name.check', $this->post($this->getBody(NULL, ['x'])), ['x']);
		$this->assertEquals([$count, NULL], [$this->count(), $this->read($id)['name']], 'rien ne s\'écrit');

	}

	/** Un entretien refusé porte l'erreur, et ne dit pas si un libellé est attendu. */
	public function testInvalidMaintenanceStaysAlone(): void {

		$this->assertRefused('maintenance.owned', $this->post($this->getBody(999999999, 'Autre chose')), 'entretien inconnu');
		$this->assertRefused('maintenance.owned', $this->post($this->getBody(999999999, NULL)), 'entretien inconnu, sans libellé');

	}

	/** Une ligne lue se renvoie et se recrée telle quelle, avec ou sans entretien. */
	public function testReadLineIsAccepted(): void {

		foreach([[$this->plan(), NULL], [NULL, 'Courroie']] as [$maintenance, $name]) {

			$read = $this->read($this->post($this->getBody($maintenance, $name, ['cost' => 42.5, 'comment' => 'Garage du bourg']))['body']['id']);

			$response = $this->put($read['id'], $read);
			$this->assertEquals([200, $read], [$response['status'], $this->read($read['id'])], json_encode($response['body']));

			$again = $this->post(array_intersect_key($read, $this->getBody(NULL, NULL)));
			$this->assertEquals(201, $again['status'], json_encode($again['body']));
			$this->assertEquals(array_diff_key($read, ['id' => TRUE]), array_diff_key($again['body'], ['id' => TRUE]));

		}

	}

	/** Les exemples de la référence, un par champ, composent une ligne qui se crée puis se modifie. */
	public function testDocumentedExampleIsAccepted(): void {

		$libModule = new \dev\ModuleLib();
		$libModule->load();

		$schemas = \dev\ApiDocLib::buildOpenApiSpec([MaintenanceDone::class], $libModule)['components']['schemas'];
		$getExample = fn(string $schema): array => array_map(fn(array $property) => $property['example'], $schemas[$schema]['properties']);

		// Le matériel vient de la structure, les autres valeurs sont celles de l'exemple
		$create = $this->post(['equipment' => $this->equipment] + $getExample('MaintenanceDoneWrite'));
		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$response = $this->put($create['body']['id'], $getExample('MaintenanceDoneUpdate'));
		$this->assertEquals(200, $response['status'], json_encode($response['body']));

	}

	/**
	 * Le panneau ne montre pas le libellé d'un entretien planifié et ne le poste pas. Posté quand même, il s'efface sans erreur,
	 * trop long compris.
	 */
	public function testScreenIsNotJudged(): void {

		$eMaintenance = MaintenanceLib::getById($this->plan(), Maintenance::getSelection());

		foreach(['create', 'update'] as $for) {
			foreach([[], ['name' => ''], ['name' => 'Autre chose'], ['name' => str_repeat('a', 61)]] as $input) {

				$eMaintenanceDone = new MaintenanceDone(['structure' => $this->eStructure, 'maintenance' => $eMaintenance, 'name' => NULL]);

				$fw = new \FailWatch();
				$eMaintenanceDone->build(['name'], $input, new \PropertyList($for));

				$this->assertTrue($fw->ok(), json_encode([$input, $fw->format()]));
				$this->assertEquals(NULL, $eMaintenanceDone['name']);

			}
		}

		// Un entretien non planifié garde son libellé et l'exige
		foreach([['Courroie', 'Courroie', TRUE], ['', NULL, FALSE]] as [$name, $expected, $ok]) {

			$eMaintenanceDone = new MaintenanceDone(['structure' => $this->eStructure, 'maintenance' => new Maintenance(), 'name' => NULL]);

			$fw = new \FailWatch();
			$eMaintenanceDone->build(['name'], ['name' => $name], new \PropertyList('create'));

			$this->assertEquals([$ok, $expected], [$fw->ok(), $eMaintenanceDone['name']], $name);

		}

	}

}
?>

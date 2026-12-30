<?php
namespace selling;

/**
 * Test bout-en-bout de l'API publique selling\CustomerGroup (commercialisation/selling/api/CustomerGroup_0_1beta.a.php),
 * via \ApiRoute::run() (cf \dev\ApiTest pour le principe : bypass OAuth + mock php://input).
 *
 * Le droit de chaque rôle sur ces routes n'est pas joué ici : `MarketMobileRouteApi` le joue pour toutes les routes de la
 * caisse, celles des groupes comprises.
 *
 * Lancement : dev/test package=selling file=CustomerGroupApi
 */
class CustomerGroupApiTest extends \dev\ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerGroupModel();
	}

	/** Un groupe posé par l'API, le geste réel. */
	private function createGroup(string $name, string $type = CustomerGroup::PRIVATE): int {

		$create = $this->callApi('POST', 'customerGroup', body: [
			'name' => $name,
			'type' => $type,
			'color' => '#FF0000'
		]);

		$this->assertEquals(201, $create['status'], 'le groupe du décor est créé');

		return $create['body']['id'];

	}

	/** Un groupe de la seconde structure du décor, que le jeton de la première ne doit pas atteindre. */
	private function createGroupForeign(): CustomerGroup {

		$eCustomerGroup = new CustomerGroup([
			'structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2]),
			'name' => 'Groupe voisin '.uniqid(),
			'type' => CustomerGroup::PRIVATE,
			'color' => '#0000FF'
		]);

		// Sans build() : il jugerait le nom et la couleur que saisit le gérant, que le décor fixe à des valeurs valides
		CustomerGroupLib::create($eCustomerGroup);

		return $eCustomerGroup;

	}

	/** Le groupe tel que la base le porte, `[]` s'il n'y est plus. */
	private function readGroup(int $id): array {

		$eCustomerGroup = CustomerGroup::model()
			->select(['name', 'type', 'color'])
			->whereId($id)
			->get();

		return $eCustomerGroup->empty() ? [] : $eCustomerGroup->extracts(['name', 'type', 'color']);

	}

	public function testList(): void {

		$privateId = $this->createGroup('Test API Group Particuliers');
		$proId = $this->createGroup('Test API Group Professionnels', CustomerGroup::PRO);
		$foreignId = $this->createGroupForeign()['id'];

		$response = $this->callApi('GET', 'customerGroupList', get: ['start' => 1, 'limit' => 20, 'ids' => [$privateId, $proId, $foreignId]]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals(2, $response['body']['count'], 'les deux groupes de la structure se comptent, celui de l\'autre structure non');
		$this->assertEquals([
			['id' => $privateId, 'name' => 'Test API Group Particuliers', 'type' => 'private', 'color' => '#FF0000'],
			['id' => $proId, 'name' => 'Test API Group Professionnels', 'type' => 'pro', 'color' => '#FF0000'],
		], $response['body']['list'], 'les deux groupes sont rendus, chacun avec ses champs');

		$response = $this->callApi('GET', 'customerGroupList', get: ['type' => CustomerGroup::PRO, 'ids' => [$privateId, $proId]]);

		$this->assertEquals([1, [$proId]], [$response['body']['count'], array_column($response['body']['list'], 'id')], 'le filtre `type` ne garde que le groupe des professionnels');

	}

	public function testCreateReadUpdateDelete(): void {

		$create = $this->callApi('POST', 'customerGroup', body: [
			'name' => 'Test API Group',
			'type' => 'private',
			'color' => '#FF0000'
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertTrue(($create['body']['id'] ?? NULL) > 0);

		$id = $create['body']['id'];

		$this->assertEquals(['id' => $id, 'name' => 'Test API Group', 'type' => 'private', 'color' => '#FF0000'], $create['body'], 'la création rend le groupe envoyé');
		$this->assertEquals(['name' => 'Test API Group', 'type' => CustomerGroup::PRIVATE, 'color' => '#FF0000'], $this->readGroup($id), 'le groupe envoyé est écrit');

		$read = $this->callApi('GET', 'customerGroup/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals($create['body'], $read['body'], 'la lecture rend le groupe créé');

		$neighbourId = $this->createGroup('Test API Group Voisin');

		$update = $this->callApi('PUT', 'customerGroup/{id}', body: [
			'name' => 'Test API Group 2',
			'color' => '#00FF00'
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals(['id' => $id, 'name' => 'Test API Group 2', 'type' => 'private', 'color' => '#00FF00'], $update['body'], 'la modification rend le groupe modifié');
		$this->assertEquals(['name' => 'Test API Group 2', 'type' => CustomerGroup::PRIVATE, 'color' => '#00FF00'], $this->readGroup($id), 'le nom et la couleur sont écrits');

		$delete = $this->callApi('DELETE', 'customerGroup/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);
		$this->assertEquals([], $this->readGroup($id), 'le groupe n\'est plus en base');
		$this->assertEquals(['name' => 'Test API Group Voisin', 'type' => CustomerGroup::PRIVATE, 'color' => '#FF0000'], $this->readGroup($neighbourId), 'le groupe voisin n\'a pas bougé');

		$readAfterDelete = $this->callApi('GET', 'customerGroup/{id}', get: ['id' => $id]);

		$this->assertEquals(404, $readAfterDelete['status']);
		$this->assertEquals('not_found', $readAfterDelete['body'][0]['code'] ?? NULL);

	}

	/** Le type d'un groupe se choisit à sa création : ses clients et ses prix en dépendent. */
	public function testTypeIsNotUpdatable(): void {

		$id = $this->createGroup('Test API Group Type');

		$response = $this->callApi('PUT', 'customerGroup/{id}', body: [
			'name' => 'Test API Group Type',
			'color' => '#00FF00',
			'type' => 'pro'
		], get: ['id' => $id]);

		$this->assertEquals([400, 'property_not_written'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'le type envoyé est refusé par son nom');
		$this->assertEquals(['name' => 'Test API Group Type', 'type' => CustomerGroup::PRIVATE, 'color' => '#FF0000'], $this->readGroup($id), 'ni le type ni la couleur ne bougent');

	}

	/** Le groupe d'une autre structure n'existe pas pour le jeton : ni lu, ni modifié, ni supprimé. */
	public function testForeignGroupIsNotFound(): void {

		$eCustomerGroup = $this->createGroupForeign();
		$before = $this->readGroup($eCustomerGroup['id']);

		$this->assertEquals($eCustomerGroup['name'], $before['name'] ?? NULL, 'témoin : le groupe de l\'autre structure est en base');

		foreach([
			'GET' => [],
			'PUT' => ['name' => 'Test API Group Pris', 'color' => '#00FF00'],
			'DELETE' => []
		] as $method => $body) {

			$response = $this->callApi($method, 'customerGroup/{id}', body: $body, get: ['id' => $eCustomerGroup['id']]);

			$this->assertEquals([404, 'not_found'], [$response['status'], $response['body'][0]['code'] ?? NULL], $method.' ne trouve pas le groupe d\'une autre structure');

		}

		$this->assertEquals($before, $this->readGroup($eCustomerGroup['id']), 'le groupe de l\'autre structure n\'a pas bougé');

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'customerGroup/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('api_error', $response['body'][0]['type'] ?? NULL);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

	public function testValidationError(): void {

		$count = CustomerGroup::model()->whereStructure($this->eStructure)->count();

		foreach(['' => 'CustomerGroup::name.check', 'Test API, Group' => 'CustomerGroup::name.comma'] as $name => $code) {

			$response = $this->callApi('POST', 'customerGroup', body: [
				'name' => $name,
				'type' => 'private',
				'color' => '#FF0000'
			]);

			$this->assertEquals([400, 'resource_error', [$code]], [$response['status'], $response['body'][0]['type'] ?? NULL, array_column($response['body'], 'code')], 'le nom « '.$name.' » est refusé');

		}

		$this->assertEquals($count, CustomerGroup::model()->whereStructure($this->eStructure)->count(), 'aucun groupe n\'est écrit');

	}

	/** Un nom ne sert qu'à un groupe de la structure, à la création comme à la modification ; l'autre structure a les siens. */
	public function testDuplicateName(): void {

		$id = $this->createGroup('Test API Group Duplicate');

		$duplicate = $this->callApi('POST', 'customerGroup', body: [
			'name' => 'Test API Group Duplicate',
			'type' => 'pro',
			'color' => '#0000FF'
		]);

		$this->assertEquals([400, ['CustomerGroup::name.duplicate']], [$duplicate['status'], array_column($duplicate['body'], 'code')], 'le nom déjà pris est refusé à la création');
		$this->assertEquals([$id], CustomerGroup::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereName('Test API Group Duplicate')
			->getColumn('id'), 'le nom reste au premier groupe');

		$otherId = $this->createGroup('Test API Group Autre');

		$duplicate = $this->callApi('PUT', 'customerGroup/{id}', body: [
			'name' => 'Test API Group Duplicate',
			'color' => '#0000FF'
		], get: ['id' => $otherId]);

		$this->assertEquals([400, ['CustomerGroup::name.duplicate']], [$duplicate['status'], array_column($duplicate['body'], 'code')], 'le nom déjà pris est refusé à la modification');
		$this->assertEquals('Test API Group Autre', $this->readGroup($otherId)['name'] ?? NULL, 'le second groupe garde son nom');

		$eCustomerGroupForeign = $this->createGroupForeign();

		$this->assertEquals($eCustomerGroupForeign['name'], $this->readGroup($this->createGroup($eCustomerGroupForeign['name']))['name'] ?? NULL, 'le nom d\'un groupe d\'une autre structure reste libre');

	}

}
?>

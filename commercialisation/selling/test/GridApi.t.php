<?php
namespace selling;

/**
 * Test bout-en-bout de l'API publique selling\Grid (commercialisation/selling/api/Grid_0_1beta.a.php).
 *
 * Les clients, les produits et les prix personnalisés qu'il lit sont posés sur le décor du catalogue
 * (`\catalog\CatalogFixtureTest`), dans la transaction de la méthode. Ceux d'une autre structure, que le jeton ne doit
 * pas atteindre, le sont chez la seconde structure du décor.
 *
 * Lancement : dev/test package=selling file=GridApi
 */
class GridApiTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new GridModel();
	}

	/** Un prix personnalisé posé par l'API, le geste réel. */
	private function createGrid(Customer $eCustomer, \product\Product $eProduct): int {

		$create = $this->callApi('POST', 'customerPrice', body: [
			'customer' => $eCustomer['id'],
			'group' => NULL,
			'product' => $eProduct['id'],
			'price' => 4.0,
			'priceInitial' => NULL
		]);

		$this->assertEquals(201, $create['status'], 'le prix personnalisé du décor est créé');

		return $create['body']['id'];

	}

	/** Le produit, le client, le groupe et le prix de la seconde structure du décor. */
	private function createGridForeign(): Grid {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		$eProduct = $this->createProduct('Courgette voisine', ['structure' => $eStructure]);

		return $this->inStructure($eStructure, function() use($eStructure, $eProduct) {

			$eCustomerGroup = new CustomerGroup([
				'structure' => $eStructure,
				'name' => 'Groupe voisin '.uniqid(),
				'type' => CustomerGroup::PRIVATE,
			]);

			$eCustomer = new Customer([
				'structure' => $eStructure,
				'type' => Customer::PRIVATE,
				'destination' => Customer::COLLECTIVE,
				'name' => 'Client voisin '.uniqid(),
				'invoiceCountry' => \user\CountryLib::getByCode('FR'),
				'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			]);

			// Sans build() pour les trois : il jugerait les noms et le prix que saisit le gérant ; le décor les fixe à des
			// valeurs valides, et n'éprouve que l'appartenance à une autre structure
			CustomerGroupLib::create($eCustomerGroup);
			CustomerLib::create($eCustomer);

			$eGrid = new Grid([
				'structure' => $eStructure,
				'customer' => $eCustomer,
				'group' => new CustomerGroup(),
				'product' => $eProduct,
				'price' => 1.5,
				'priceInitial' => NULL,
			]);

			GridLib::create($eGrid);

			// Le groupe ne porte aucun prix : il sert au cas qui en pose un sur le groupe d'une autre structure
			$eGrid['eCustomerGroup'] = $eCustomerGroup;

			return $eGrid;

		});

	}

	/** Le prix tel que la base le porte, `[]` s'il n'y est plus. */
	private function readGrid(int $id): array {

		$eGrid = Grid::model()
			->select(['price', 'priceInitial'])
			->whereId($id)
			->get();

		return $eGrid->empty() ? [] : $eGrid->extracts(['price', 'priceInitial']);

	}

	/** Un prix de groupe posé par l'API. */
	private function createGridGroup(CustomerGroup $eCustomerGroup, \product\Product $eProduct): int {

		$create = $this->callApi('POST', 'customerPrice', body: [
			'customer' => NULL,
			'group' => $eCustomerGroup['id'],
			'product' => $eProduct['id'],
			'price' => 3.5,
			'priceInitial' => NULL
		]);

		$this->assertEquals(201, $create['status'], 'le prix de groupe du décor est créé');

		return $create['body']['id'];

	}

	public function testList(): void {

		$id = $this->createGrid($this->getCustomer(), $this->getProduct());

		$response = $this->callApi('GET', 'customerPriceList', get: ['start' => 1, 'limit' => 20, 'ids' => [$id]]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals(1, $response['body']['count']);
		$this->assertEquals([[
			'id' => $id,
			'customer' => $this->getCustomer()['id'],
			'group' => NULL,
			'product' => $this->getProduct()['id'],
			'price' => 4.0,
			'priceInitial' => NULL
		]], $response['body']['list'], 'le prix posé est rendu avec ses champs');

	}

	public function testListOnlyReturnsStructureGrids(): void {

		$ids = [
			$this->createGrid($this->getCustomer(), $this->getProduct()),
			$this->createGrid($this->getCustomerOther(), $this->getProductOther())
		];

		$eGridForeign = $this->createGridForeign();

		$this->assertEquals(1.5, $this->readGrid($eGridForeign['id'])['price'] ?? NULL, 'témoin : le prix de l\'autre structure est en base');

		$response = $this->callApi('GET', 'customerPriceList', get: ['ids' => [...$ids, $eGridForeign['id']]]);

		$this->assertEquals([2, $ids], [$response['body']['count'], array_column($response['body']['list'], 'id')], 'les deux prix de la structure sont rendus, celui de l\'autre non');

		$response = $this->callApi('GET', 'customerPriceList', get: ['limit' => 500]);

		$this->assertEquals(Grid::model()->whereStructure($this->eStructure)->count(), $response['body']['count'], 'sans filtre, le total est celui de la structure');

	}

	/** Chaque filtre ne garde que les prix de ce qu'il nomme. */
	public function testListFilters(): void {

		$customerId = $this->createGrid($this->getCustomer(), $this->getProduct());
		$otherId = $this->createGrid($this->getCustomerOther(), $this->getProductOther());
		$groupId = $this->createGridGroup($this->getCustomerGroup(), $this->getProductOther());

		foreach([
			'customer' => [$this->getCustomer(), [$customerId]],
			'group' => [$this->getCustomerGroup(), [$groupId]],
			'product' => [$this->getProductOther(), [$otherId, $groupId]],
		] as $filter => [$e, $ids]) {

			$response = $this->callApi('GET', 'customerPriceList', get: [$filter => $e['id']]);

			$this->assertEquals([count($ids), $ids], [$response['body']['count'], array_column($response['body']['list'], 'id')], 'le filtre `'.$filter.'`');

		}

	}

	/** Le prix d'une autre structure n'existe pas pour le jeton : ni lu, ni modifié, ni supprimé. */
	public function testForeignGridIsNotFound(): void {

		$eGridForeign = $this->createGridForeign();

		foreach([
			'GET' => [],
			'PUT' => ['price' => 9.0, 'priceInitial' => NULL],
			'DELETE' => []
		] as $method => $body) {

			$response = $this->callApi($method, 'customerPrice/{id}', body: $body, get: ['id' => $eGridForeign['id']]);

			$this->assertEquals([404, 'not_found'], [$response['status'], $response['body'][0]['code'] ?? NULL], $method.' ne trouve pas le prix d\'une autre structure');

		}

		$this->assertEquals(['price' => 1.5, 'priceInitial' => NULL], $this->readGrid($eGridForeign['id']), 'le prix de l\'autre structure n\'a pas bougé');

	}

	/** Un prix ne se pose ni sur le client, ni sur le groupe, ni sur le produit d'une autre structure. */
	public function testCreateRejectsForeignElements(): void {

		$eGridForeign = $this->createGridForeign();

		$count = Grid::model()->whereStructure($this->eStructure)->count();

		foreach([
			[400, 'Grid::customer.check', ['customer' => $eGridForeign['customer']['id'], 'group' => NULL, 'product' => $this->getProduct()['id']]],
			[400, 'Grid::group.check', ['customer' => NULL, 'group' => $eGridForeign['eCustomerGroup']['id'], 'product' => $this->getProduct()['id']]],
			// Le produit d'une autre structure se refuse avant tout contrôle du champ, comme une donnée que l'écran n'envoie pas
			[404, 'unexpected_data', ['customer' => $this->getCustomer()['id'], 'group' => NULL, 'product' => $eGridForeign['product']['id']]],
		] as [$status, $code, $body]) {

			$response = $this->callApi('POST', 'customerPrice', body: $body + ['price' => 4.0, 'priceInitial' => NULL]);

			$this->assertEquals([$status, [$code]], [$response['status'], array_column($response['body'], 'code')], 'le refus '.$code);

		}

		$this->assertEquals($count, Grid::model()->whereStructure($this->eStructure)->count(), 'aucun prix n\'est écrit');

	}

	public function testCreateReadUpdateDelete(): void {

		$eCustomer = $this->getCustomer();
		$eProduct = $this->getProduct();

		$create = $this->callApi('POST', 'customerPrice', body: [
			'customer' => $eCustomer['id'],
			'group' => NULL,
			'product' => $eProduct['id'],
			'price' => 4.0,
			'priceInitial' => NULL
		]);

		$this->assertEquals(201, $create['status']);
		$this->assertEquals(4.0, $create['body']['price'] ?? NULL);
		$this->assertEquals(NULL, $create['body']['priceInitial']);
		$this->assertEquals($eCustomer['id'], $create['body']['customer'] ?? NULL);
		$this->assertEquals(NULL, $create['body']['group']);
		$this->assertFalse(array_key_exists('createdAt', $create['body']));

		$id = $create['body']['id'];

		$read = $this->callApi('GET', 'customerPrice/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $read['status']);
		$this->assertEquals(4.0, $read['body']['price'] ?? NULL);

		$otherId = $this->createGrid($this->getCustomerOther(), $eProduct);

		$update = $this->callApi('PUT', 'customerPrice/{id}', body: [
			'price' => 3.0,
			'priceInitial' => 5.0
		], get: ['id' => $id]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals(3.0, $update['body']['price'] ?? NULL);
		$this->assertEquals(5.0, $update['body']['priceInitial'] ?? NULL);
		$this->assertEquals(['price' => 3.0, 'priceInitial' => 5.0], $this->readGrid($id), 'le prix et le prix barré sont écrits');

		$delete = $this->callApi('DELETE', 'customerPrice/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);
		$this->assertEquals([], $this->readGrid($id), 'le prix n\'est plus en base');
		$this->assertEquals(['price' => 4.0, 'priceInitial' => NULL], $this->readGrid($otherId), 'le prix de l\'autre client n\'a pas bougé');
		$this->assertEquals(404, $this->callApi('GET', 'customerPrice/{id}', get: ['id' => $id])['status']);

	}

	/** Un prix nul se refuse : il s'enregistrait à 0 €, et le client achetait ensuite à ce prix. */
	public function testNullPriceIsRefused(): void {

		$eCustomer = $this->getCustomer();
		$eProduct = $this->getProduct();

		$id = $this->createGrid($eCustomer, $eProduct);

		foreach([['properties' => ['price'], 'price' => NULL], ['price' => NULL, 'priceInitial' => NULL]] as $body) {

			$update = $this->callApi('PUT', 'customerPrice/{id}', body: $body, get: ['id' => $id]);

			$this->assertEquals([400, ['Grid::price.null']], [$update['status'], array_column($update['body'], 'code')]);

		}

		$this->assertEquals(4.0, GridLib::calculateByCustomer($eCustomer, $eProduct)['price'], 'le prix du client ne change pas');

		$create = $this->callApi('POST', 'customerPrice', body: [
			'customer' => $this->getCustomerOther()['id'],
			'group' => NULL,
			'product' => $eProduct['id'],
			'price' => NULL,
			'priceInitial' => NULL
		]);

		$this->assertEquals([400, ['Grid::price.null']], [$create['status'], array_column($create['body'], 'code')], 'la création le refuse aussi');

		$free = $this->callApi('PUT', 'customerPrice/{id}', body: ['properties' => ['price'], 'price' => 0], get: ['id' => $id]);

		$this->assertEquals([200, 0.0], [$free['status'], $free['body']['price'] ?? NULL], 'un prix de 0 reste un choix');

	}

	/**
	 * priceInitial n'est qu'un prix barré : il n'a de sens qu'au-dessus du prix appliqué. Le web pose
	 * la même garantie sur son champ priceDiscount (Grid::build(), 'priceDiscount.value').
	 */
	public function testCreateRejectsInitialPriceBelowPrice(): void {

		$eCustomer = $this->getCustomer();
		$eProduct = $this->getProduct();

		$response = $this->callApi('POST', 'customerPrice', body: [
			'customer' => $eCustomer['id'],
			'group' => NULL,
			'product' => $eProduct['id'],
			'price' => 8.0,
			'priceInitial' => 6.0
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Grid::priceInitial.value', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(0, Grid::model()->whereProduct($eProduct)->count(), 'aucun prix n\'est écrit');

	}

	/** Un prix personnalisé vise un client ou un groupe, jamais aucun des deux. */
	public function testCreateRejectsWithoutCustomerAndGroup(): void {

		$eProduct = $this->getProduct();

		$response = $this->callApi('POST', 'customerPrice', body: [
			'customer' => NULL,
			'group' => NULL,
			'product' => $eProduct['id'],
			'price' => 4.0,
			'priceInitial' => NULL
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Grid::group.orCustomer', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(0, Grid::model()->whereProduct($eProduct)->count(), 'aucun prix n\'est écrit');

	}

	/** Un même produit ne porte qu'un prix par client. */
	public function testCreateRejectsDuplicate(): void {

		$eCustomer = $this->getCustomer();
		$eProduct = $this->getProduct();

		$id = $this->createGrid($eCustomer, $eProduct);

		$response = $this->callApi('POST', 'customerPrice', body: [
			'customer' => $eCustomer['id'],
			'group' => NULL,
			'product' => $eProduct['id'],
			'price' => 6.0,
			'priceInitial' => NULL
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('Grid::customer.duplicate', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(['price' => 4.0, 'priceInitial' => NULL], $this->readGrid($id), 'le premier prix reste');

	}

	public function testNotFound(): void {

		$response = $this->callApi('GET', 'customerPrice/{id}', get: ['id' => 999999999]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('not_found', $response['body'][0]['code'] ?? NULL);

	}

}
?>

<?php
namespace selling;

/**
 * Le code de TVA d'une ligne envoyé à l'API. Dans une vente sans TVA, le régime de la vente et la nature de la ligne le
 * décident : l'API répondait 200 à un autre code, sans l'écrire, et remettait à « exempté » celui d'une vente à un autre
 * pays, même renvoyé tel que lu (relevé le 2026-12-22). Un autre code est refusé, null et la valeur lue passent.
 *
 * Le même code par l'écran, et ce que la facture en tire, voir `ItemVatCode`.
 *
 * Lancement : dev/test package=selling file=ItemVatCodeApi
 */
class ItemVatCodeApiTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/** Un logiciel lit la ligne d'une vente à l'exportation, change la quantité et renvoie tout le reste. */
	public function testReadCodeIsKeptInASaleAbroad(): void {

		$id = $this->createItemAbroad();
		$body = $this->readBody($id);

		$this->assertEquals(Item::G, $body['vatCode'], 'témoin : la ligne lue');

		$update = $this->callApi('PUT', 'saleItem/{id}', body: ['number' => 3] + $body, get: ['id' => $id]);

		$this->assertEquals([200, 3.0, Item::G], [$update['status'], $update['body']['number'] ?? NULL, $update['body']['vatCode'] ?? NULL], json_encode($update['body']));
		$this->assertEquals(['number' => 3.0, 'vatCode' => Item::G], $this->readItem($id), 'la ligne en base');

	}

	/** Un logiciel qui ne connait pas le code envoie null : la ligne garde le sien. */
	public function testNullKeepsTheCodeOfASaleAbroad(): void {

		$id = $this->createItemAbroad();

		$update = $this->callApi('PUT', 'saleItem/{id}', body: ['number' => 3, 'vatCode' => NULL] + $this->readBody($id), get: ['id' => $id]);

		$this->assertEquals([200, Item::G], [$update['status'], $update['body']['vatCode'] ?? NULL], json_encode($update['body']));
		$this->assertEquals(['number' => 3.0, 'vatCode' => Item::G], $this->readItem($id), 'la ligne en base');

	}

	/** Le code que la ligne ne prendra pas est refusé sous son nom, envoyé seul ou avec les autres champs, et rien ne s'écrit. */
	public function testAnotherCodeIsRefusedInASaleAbroad(): void {

		$id = $this->createItemAbroad();

		foreach([
			'avec les autres champs' => ['number' => 3, 'vatCode' => Item::E] + $this->readBody($id),
			'seul' => ['properties' => ['vatCode'], 'vatCode' => Item::E],
		] as $case => $body) {

			$this->assertUnavailable($this->callApi('PUT', 'saleItem/{id}', body: $body, get: ['id' => $id]), $case);
			$this->assertEquals(['number' => 1.0, 'vatCode' => Item::G], $this->readItem($id), $case.' : la ligne n\'a pas bougé');

		}

	}

	/**
	 * Une structure sans TVA : le code « standard » est refusé. Une ligne qui le porte encore d'une autre époque se renvoie
	 * telle que lue, et devient « exempté ».
	 */
	public function testStandardCodeInAStructureWithoutVat(): void {

		$id = $this->createItemWithoutVat();

		$this->assertEquals(Item::E, $this->readBody($id)['vatCode'], 'témoin : la ligne lue');

		$this->assertUnavailable($this->callApi('PUT', 'saleItem/{id}', body: ['number' => 3, 'vatCode' => Item::S] + $this->readBody($id), get: ['id' => $id]), 'code standard');
		$this->assertEquals(['number' => 1.0, 'vatCode' => Item::E], $this->readItem($id), 'la ligne n\'a pas bougé');

		// Sans build(), qui refuserait ce code : l'état voulu est celui d'une ligne écrite avant que la création ne le pose
		$eItem = ItemLib::getById($id);
		$eItem['vatCode'] = Item::S;
		ItemLib::update($eItem, ['vatCode']);

		$body = $this->readBody($id);

		$this->assertEquals(Item::S, $body['vatCode'], 'témoin : la ligne ancienne');

		$update = $this->callApi('PUT', 'saleItem/{id}', body: ['number' => 3] + $body, get: ['id' => $id]);

		$this->assertEquals([200, Item::E], [$update['status'], $update['body']['vatCode'] ?? NULL], json_encode($update['body']));
		$this->assertEquals(['number' => 3.0, 'vatCode' => Item::E], $this->readItem($id), 'la ligne en base');

	}

	/** L'article d'un panier suit la même règle sur sa propre route : la valeur lue passe, le code « standard » est refusé. */
	public function testStandardCodeOfABasketItemInAStructureWithoutVat(): void {

		$id = $this->createBasketItemWithoutVat();
		$body = $this->readBody($id, 'compositionItem/{id}');

		$this->assertEquals(Item::E, $body['vatCode'], 'témoin : la ligne lue');

		$this->assertUnavailable($this->callApi('PUT', 'compositionItem/{id}', body: ['number' => 3, 'vatCode' => Item::S] + $body, get: ['id' => $id]), 'code standard');
		$this->assertEquals(['number' => 1.0, 'vatCode' => Item::E], $this->readItem($id), 'la ligne n\'a pas bougé');

		$update = $this->callApi('PUT', 'compositionItem/{id}', body: ['number' => 3] + $body, get: ['id' => $id]);

		$this->assertEquals([200, 3.0, Item::E], [$update['status'], $update['body']['number'] ?? NULL, $update['body']['vatCode'] ?? NULL], json_encode($update['body']));
		$this->assertEquals(['number' => 3.0, 'vatCode' => Item::E], $this->readItem($id), 'la ligne en base');

	}

	/** Témoin : avec TVA, le code envoyé reste jugé sur le taux, et non remplacé. */
	public function testCodeFollowsTheRateWithVat(): void {

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
		$id = $this->createItem($eSale, $this->getProduct())->first()['id'];

		$exempt = $this->callApi('PUT', 'saleItem/{id}', body: ['number' => 3, 'vatCode' => Item::E] + $this->readBody($id), get: ['id' => $id]);

		$this->assertEquals([400, 'Item::vatCode.notZero'], [$exempt['status'], $exempt['body'][0]['code'] ?? NULL], json_encode($exempt['body']));

		$standard = $this->callApi('PUT', 'saleItem/{id}', body: ['number' => 3] + $this->readBody($id), get: ['id' => $id]);

		$this->assertEquals([200, Item::S], [$standard['status'], $standard['body']['vatCode'] ?? NULL], json_encode($standard['body']));

		$zero = $this->callApi('PUT', 'saleItem/{id}', body: ['vatRate' => 0, 'vatCode' => Item::E] + $this->readBody($id), get: ['id' => $id]);

		$this->assertEquals([200, 0.0, Item::E], [$zero['status'], $zero['body']['vatRate'] ?? NULL, $zero['body']['vatCode'] ?? NULL], json_encode($zero['body']));

	}

	/** Une ligne vendue à un professionnel hors de l'Union européenne, donc sans TVA. */
	private function createItemAbroad(): int {

		$eCountry = \user\CountryLib::getByCode('CH');

		// Sans build(), qui demanderait l'adresse du client : seul son régime de TVA compte ici
		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => Customer::COLLECTIVE,
			'name' => 'Client étranger du décor '.uniqid(),
			'email' => 'item-vat-code-'.uniqid().'@example.org',
			'invoiceCountry' => $eCountry,
			'deliveryCountry' => $eCountry,
			'vatApplication' => Customer::EXTRACOM,
		]);

		CustomerLib::create($eCustomer);

		$eSale = $this->createSale(CustomerLib::getById($eCustomer['id']), ['taxes' => Sale::EXCLUDING, 'preparationStatus' => Sale::CONFIRMED]);

		$this->assertEquals([FALSE, Sale::EXTRACOM], [$eSale['hasVat'], $eSale['vatApplication']], 'prémisse : la vente est sans TVA, à l\'exportation');

		return $this->createItem($eSale, $this->getProduct(), unitPrice: 10.0)->first()['id'];

	}

	/** Une ligne d'une structure qui n'est pas assujettie à la TVA. */
	private function createItemWithoutVat(): int {

		$hasVat = $this->eStructure->conf()['hasVat'];

		$this->eStructure->conf()['hasVat'] = FALSE;

		try {
			$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
		} finally {
			$this->eStructure->conf()['hasVat'] = $hasVat;
		}

		$this->assertEquals([FALSE, Sale::NORMAL], [$eSale['hasVat'], $eSale['vatApplication']], 'prémisse : la vente est sans TVA');

		return $this->createItem($eSale, $this->getProduct(), unitPrice: 10.0)->first()['id'];

	}

	/** L'article d'un panier dont la composition est créée par une structure qui n'est pas assujettie à la TVA. */
	private function createBasketItemWithoutVat(): int {

		$eProductBasket = $this->createProduct('Panier du décor', [
			'profile' => \product\Product::COMPOSITION,
			'plant' => NULL,
			'unit' => NULL,
			'pro' => FALSE,
			'proPrice' => NULL,
		]);

		$hasVat = $this->eStructure->conf()['hasVat'];

		$this->eStructure->conf()['hasVat'] = FALSE;

		try {
			$composition = $this->callApi('POST', 'composition', body: [
				'product' => $eProductBasket['id'],
				'deliveredAt' => \Clock::date(),
				'productsList' => [[
					'product' => $this->getProduct()['id'],
					'nature' => Item::GOOD,
					'organic' => Item::NO,
					'qualities' => [],
					'name' => NULL,
					'packaging' => NULL,
					'locked' => Item::PRICE,
					'unit' => NULL,
					'unitPrice' => 10.0,
					'unitPriceInitial' => NULL,
					'number' => 1.0,
					'price' => NULL,
					'vatRate' => 5.5,
				]],
			]);
		} finally {
			$this->eStructure->conf()['hasVat'] = $hasVat;
		}

		$this->assertEquals(201, $composition['status'], json_encode($composition['body']));

		$eSale = SaleLib::getById($composition['body']['id']);

		$this->assertEquals([FALSE, Sale::NORMAL], [$eSale['hasVat'], $eSale['vatApplication']], 'prémisse : le panier est sans TVA');

		return Item::model()
			->select('id')
			->whereSale($eSale)
			->get()['id'];

	}

	/** La ligne que l'API rend, à renvoyer avec `locked`, qu'elle demande sans le rendre. Le montant part à null : la quantité changée le recalcule. */
	private function readBody(int $id, string $route = 'saleItem/{id}'): array {

		$read = $this->callApi('GET', $route, get: ['id' => $id]);

		$this->assertEquals(200, $read['status'], json_encode($read['body']));

		return ['locked' => Item::PRICE, 'price' => NULL] + $read['body'];

	}

	private function readItem(int $id): array {
		return ItemLib::getById($id)->extracts(['number', 'vatCode']);
	}

	/** Le refus nomme le champ, avec sa phrase et non celle de toutes les propriétés. */
	private function assertUnavailable(array $response, string $context): void {

		$this->assertEquals([400, 'Item::vatCode.unavailable'], [$response['status'], $response['body'][0]['code'] ?? NULL], $context.' : '.json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => 'vatCode']), $response['body'][0]['message'] ?? NULL, $context.' : la phrase est celle du champ');

	}

}
?>

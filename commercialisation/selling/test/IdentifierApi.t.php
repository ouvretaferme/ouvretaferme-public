<?php
namespace selling;

require_once __DIR__.'/../../../framework/dev/test/BooleanIdentifierFixture.php';

/**
 * Un booléen envoyé à la place d'un identifiant est refusé par chaque route de la vente qui lit l'identifiant dans le
 * corps avant toute construction : la composition d'un panier, le client ou le règlement d'une facture, la vente d'une
 * ligne, la vente et l'article d'une ligne de caisse, le marché d'une vente, d'un poste ou d'une vente déclarée. Ces trois
 * dernières refusent déjà le booléen avant de lire le marché, par `check()`.
 *
 * La vente, le client et le produit du décor prennent le numéro 0, que désigne `false` : le numéro 1 est celui d'une
 * autre structure de la base commune.
 *
 * Lancement : dev/test package=selling file=IdentifierApi
 */
class IdentifierApiTest extends MarketDeviceFixtureTest {

	use \dev\BooleanIdentifierFixture;

	const KEY = '5e0b7c34-91d2-4a6f-8b13-c7f2a9d6e405';

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// La configuration lue par la création d'une facture reste dans la mémoire du processus, que la transaction n'annule pas
		ConfigurationLib::forgetAll();

	}

	/** Un panier du décor, sans composition. */
	private function getProductComposition(): \product\Product {

		return $this->once('productComposition', fn() => $this->createProduct('Panier du décor', [
			'profile' => \product\Product::COMPOSITION,
			'plant' => NULL,
			'unit' => NULL,
			'pro' => FALSE,
			'proPrice' => NULL,
		]));

	}

	private function getCompositionBody(): array {

		return [
			'product' => $this->getProductComposition()['id'],
			'deliveredAt' => date('Y-m-d', strtotime(\Clock::date().' + 7 days')),
			'productsList' => []
		];

	}

	private function getItemBody(): array {

		return [
			'product' => $this->getProduct()['id'],
			'nature' => Item::GOOD,
			'organic' => Item::NO,
			'qualities' => [],
			'name' => NULL,
			'packaging' => NULL,
			'locked' => Item::PRICE,
			'unit' => NULL,
			'unitPrice' => 2.0,
			'unitPriceInitial' => NULL,
			'number' => 3,
			'price' => NULL,
			'vatRate' => 5.5
		];

	}

	private function getItems(): \Closure {
		return fn() => new ItemModel()->whereStructure($this->eStructure);
	}

	public function testCompositionItemComposition(): void {

		$response = $this->callApi('POST', 'composition', body: $this->getCompositionBody());

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$this->renumber(new SaleModel(), SaleLib::getById($response['body']['id']), id: 0);

		$this->assertBooleanRefused('compositionItem', $this->getItemBody(), 'composition', 'unknown_composition', $this->getItems(), id: 0);

	}

	public function testCompositionProduct(): void {

		$body = $this->getCompositionBody();

		$this->renumber(new \product\ProductModel(), $this->getProductComposition(), id: 0);

		$this->assertBooleanRefused('composition', $body, 'product', 'unknown_product', fn() => new SaleModel()->whereStructure($this->eStructure), id: 0);

	}

	/** Une vente du décor à facturer, avec son article. */
	private function createSaleToInvoice(array $properties = []): Sale {

		$eSale = $this->createSale($this->getCustomer(), $properties);
		$this->createItem($eSale);

		return $eSale;

	}

	public function testInvoiceCustomer(): void {

		$eSale = $this->createSaleToInvoice();

		$this->renumber(new CustomerModel(), $this->getCustomer(), [[new SaleModel(), 'customer'], [new ItemModel(), 'customer']], id: 0);

		$this->assertBooleanRefused('invoice', [
			'sales' => [$eSale['id']],
			'date' => \Clock::date(),
			'dueDate' => date('Y-m-d', strtotime(\Clock::date().' + 30 days')),
			'paymentCondition' => NULL,
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		], 'customer', 'unknown_customer', fn() => new InvoiceModel()->whereStructure($this->eStructure), id: 0);

	}

	public function testInvoiceDepositPayment(): void {

		$eSale = $this->createSaleToInvoice(['preparationStatus' => Sale::CONFIRMED]);

		$response = $this->callApi('PATCH', 'sale/{id}/payments', body: [
			'payments' => [
				[
					'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
					'amountIncludingVat' => 1.0,
					'status' => \payment\Payment::PAID,
					'paidAt' => \Clock::date(),
				]
			]
		], get: ['id' => $eSale['id']]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		$this->renumber(new \payment\PaymentModel(), new \payment\Payment(['id' => $response['body']['payments'][0]['id']]));

		$this->assertBooleanRefused('invoice/deposit', [
			'date' => \Clock::date(),
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		], 'payment', 'unknown_payment', fn() => new InvoiceModel()->whereStructure($this->eStructure));

	}

	public function testSaleItemSale(): void {

		$this->renumber(new SaleModel(), $this->createSale($this->getCustomer(), ['preparationStatus' => Sale::DRAFT]), id: 0);

		$this->assertBooleanRefused('saleItem', $this->getItemBody(), 'sale', 'unknown_sale', $this->getItems(), id: 0);

	}

	/**
	 * La vente en ligne d'un marché ouvert, et l'article que ce marché propose.
	 *
	 * @return array{Sale, Item}
	 */
	private function createSaleMarket(): array {

		$eSaleMarket = $this->createMarketOnline();

		return [
			SaleLib::getById(new SaleModel()->whereMarketParent($eSaleMarket)->getValue('id')),
			$this->getItemParent($eSaleMarket['id'])
		];

	}

	private function getMarketSaleItemBody(): array {

		return [
			'locked' => Item::PRICE,
			'number' => 1,
			'unitPrice' => 3.0,
			'unitPriceInitial' => NULL,
			'price' => NULL,
			'packaging' => NULL
		];

	}

	public function testMarketSaleItemSale(): void {

		[$eSale, $eItemParent] = $this->createSaleMarket();

		$this->renumber(new SaleModel(), $eSale, id: 0);

		$this->assertBooleanRefused('marketSaleItem', ['parent' => $eItemParent['id']] + $this->getMarketSaleItemBody(), 'sale', 'unknown_sale', $this->getItems(), id: 0);

	}

	public function testMarketSaleItemParent(): void {

		[$eSale, $eItemParent] = $this->createSaleMarket();

		$this->renumber(new ItemModel(), $eItemParent);

		$this->assertBooleanRefused('marketSaleItem', ['sale' => $eSale['id']] + $this->getMarketSaleItemBody(), 'parent', 'unknown_parent', $this->getItems());

	}

	/** Un marché ouvert, sous le numéro 0. */
	private function createMarketFirst(): Sale {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);

		$this->renumber(new SaleModel(), $eSaleMarket, [[new ItemModel(), 'sale']], id: 0);

		return $eSaleMarket;

	}

	public function testMarketSaleMarket(): void {

		$this->createMarketFirst();

		$this->assertBooleanRefused('marketSale', [], 'market', 'unknown_market', fn() => new SaleModel()->whereStructure($this->eStructure), id: 0);

	}

	public function testMarketDeviceMarket(): void {

		$this->createMarketFirst();

		$this->assertBooleanRefused('marketDevice', [
			'key' => self::KEY,
			'secret' => $this->getSecret(self::KEY)
		], 'market', 'unknown_market', fn() => new MarketDeviceModel()->whereStructure($this->eStructure), id: 0);

	}

	public function testMarketSaleUnsealedMarket(): void {

		$eSaleMarket = $this->createMarketFirst();

		$this->assertBooleanRefused('marketSaleUnsealed', [
			'key' => bin2hex(random_bytes(16)),
			'reason' => MarketDeviceSetAside::SERVICE_UNANSWERED,
			'soldAt' => \Clock::date().' 10:00:00',
			'discountPercent' => 0,
			'discountValue' => 0,
			'round' => FALSE,
			'items' => [[
				'parent' => $this->getItemParent($eSaleMarket['id'])['id'],
				'locked' => Item::PRICE,
				'number' => 10000,
				'unitPrice' => 30000,
				'unitPriceInitial' => NULL,
				'price' => 300,
				'packaging' => NULL
			]],
			'payments' => [[
				'method' => \payment\MethodLib::getForMarketDevice($this->eStructure)->first()['id'],
				'amount' => 300
			]],
			'total' => 300
		], 'market', 'unknown_market', fn() => new MarketDeviceSetAsideModel()->whereStructure($this->eStructure), id: 0);

	}

}
?>

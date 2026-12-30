<?php
namespace selling;

/**
 * Une ligne reprise d'un article garde ce que l'article disait de lui quand la fiche du produit a changé depuis : son
 * nom, son unité, son origine, ses signes de qualité. Le prix de l'article est repris avec elle, et ne vaut que pour
 * son unité. Joué par les trois entrées d'une vente au marché (le pavé, l'API, une vente envoyée par un poste de
 * caisse), puis par le pavé d'une vente ordinaire, qui efface la ligne corrigée et la recrée.
 *
 * Lancement : dev/test package=selling file=ItemDescriptionKept
 */
class ItemDescriptionKeptTest extends MarketDeviceFixtureTest {

	private const array PROPERTIES = ['name', 'unit', 'origin', 'additional', 'organic', 'qualities'];

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function setUp(): void {

		parent::setUp();

		// Un appel de l'API laisse en ligne le compte du jeton, que le cas suivant garderait
		$this->setAdminOnline();

	}

	public function testMarketKeypad(): void {

		$eSaleMarket = $this->createMarketOnline();
		$eSale = $this->getSaleOnline($eSaleMarket);
		$description = $this->changeProduct($eSaleMarket);

		$eItem = $this->writeByKeypad($eSale, $this->getItemParent($eSaleMarket['id']), 'parent', '1.5');

		$this->assertEquals($description, $this->getDescription($eItem), 'la ligne vendue porte la description de l\'article du marché');
		$this->assertEquals(4.5, (float)$eItem['price'], 'le montant suit le prix de l\'article');

		$eItem = $this->writeByKeypad($eSale, $eItem, 'standalone', '2.5');

		$this->assertEquals($description, $this->getDescription($eItem), 'une quantité corrigée ne change pas la description de la ligne');

	}

	public function testMarketApi(): void {

		$eSaleMarket = $this->createMarketOnline();
		$eSale = $this->getSaleOnline($eSaleMarket);
		$description = $this->changeProduct($eSaleMarket);

		$create = $this->callApi('POST', 'marketSaleItem', body: [
			'sale' => $eSale['id'],
			'parent' => $this->getItemParent($eSaleMarket['id'])['id'],
			'locked' => Item::PRICE,
			'number' => 1.5,
			'unitPrice' => 3.0,
			'unitPriceInitial' => NULL,
			'price' => NULL,
			'packaging' => NULL,
		]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals($description['unit'], $create['body']['unit'] ?? NULL, 'l\'API rend l\'unité de l\'article du marché');
		$this->assertEquals($description, $this->getDescription($this->readItem($eSale)), 'la ligne écrite par l\'API porte la description de l\'article du marché');

	}

	public function testMarketDevice(): void {

		$key = 'd2b7c4e9-1f3a-4c58-8b06-5e9a7d1c3f42';

		// Le poste du décor vend à 9 h 30, et une vente ne s'envoie pas avant son heure
		$this->setClock(\Clock::date().' 12:00:00');

		$eSaleMarket = $this->createMarketWithDevice($key);
		$description = $this->changeProduct($eSaleMarket);

		$eSale = $this->createSaleFromDevice($eSaleMarket, $key);

		$this->assertEquals($description, $this->getDescription($this->readItem($eSale)), 'la ligne envoyée par un poste porte la description de l\'article du marché');

	}

	/** Un article mis au marché sans unité ne contredit pas celle que sa fiche a reçue depuis : la ligne la prend. */
	public function testMarketArticleWithoutUnit(): void {

		\product\Product::model()->update($this->getProduct(), ['unit' => new \product\Unit()]);

		$eSaleMarket = $this->createMarketOnline();
		$eSale = $this->getSaleOnline($eSaleMarket);
		$description = $this->changeProduct($eSaleMarket);

		$this->assertEquals(NULL, $description['unit'], 'témoin : l\'article du marché n\'a pas d\'unité');

		$eItem = $this->writeByKeypad($eSale, $this->getItemParent($eSaleMarket['id']), 'parent', '2');

		$this->assertEquals(array_replace($description, ['unit' => $this->getUnitGram500()['id']]), $this->getDescription($eItem), 'seule l\'unité absente vient de la fiche');

	}

	/** Une ligne renommée dans sa vente le reste quand sa quantité se corrige au pavé. */
	public function testSaleKeypad(): void {

		$eItem = $this->createItem($this->createSale($this->getCustomerOther(), ['preparationStatus' => Sale::DRAFT]), $this->getProduct(), number: 2.0, unitPrice: 3.0)->first();
		$eSale = SaleLib::getById($eItem['sale']['id']);

		$eItem = ItemLib::getById($eItem['id']);

		$fw = new \FailWatch();
		$eItem->build(['name', 'additional'], ['name' => 'Courgette choisie', 'additional' => 'Petit calibre'], new \PropertyList('update'));
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		ItemLib::update($eItem, ['name', 'additional']);

		$description = $this->getDescription($this->readItem($eSale));
		$this->assertEquals('Courgette choisie', $description['name'], 'témoin : la ligne est renommée');

		$this->renewProduct();

		$eItem = $this->writeByKeypad($eSale, $eItem, 'standalone', '5');

		$this->assertEquals($description, $this->getDescription($eItem), 'la ligne corrigée garde sa description');
		$this->assertEquals(15.0, (float)$eItem['price'], 'son montant suit sa nouvelle quantité');

	}

	/**
	 * Le réglage de remise de la fiche vaut au moment où la ligne se vend : une ligne tirée d'un article du marché le suit,
	 * une ligne déjà vendue garde le sien quand sa quantité se corrige.
	 */
	public function testDiscountIsKept(): void {

		$eSaleMarket = $this->createMarketOnline();
		$eSale = $this->getSaleOnline($eSaleMarket);

		foreach([FALSE, TRUE] as $discountable) {

			\product\Product::model()->update($this->getProduct(), ['discountable' => $discountable]);

			$eItem = $this->writeByKeypad($eSale, $this->getItemParent($eSaleMarket['id']), 'parent', '2');
			$this->assertEquals($discountable, $eItem['discountable'], 'la ligne vendue suit la fiche');

			\product\Product::model()->update($this->getProduct(), ['discountable' => ($discountable === FALSE)]);

			$eItem = $this->writeByKeypad($eSale, $eItem, 'standalone', '3');
			$this->assertEquals($discountable, $eItem['discountable'], 'la ligne corrigée garde sa remise');

		}

	}

	/** La vente en cours du marché en ligne. */
	private function getSaleOnline(Sale $eSaleMarket): Sale {
		return SaleLib::getById(new SaleModel()->whereMarketParent($eSaleMarket)->getValue('id'));
	}

	/** Change la fiche du produit après l'ouverture du marché, et rend ce que l'article du marché dit de lui. */
	private function changeProduct(Sale $eSaleMarket): array {

		$this->renewProduct();

		$description = $this->getDescription($this->readItem($eSaleMarket));

		$eProduct = \product\ProductLib::getById($this->getProduct()['id']);

		foreach(['name', 'origin', 'additional', 'organic'] as $property) {
			$this->assertDiffer($description[$property], $eProduct[$property], 'témoin : la fiche et l\'article diffèrent par '.$property);
		}

		$this->assertDiffer($description['unit'], $eProduct['unit']['id'], 'témoin : la fiche et l\'article diffèrent par l\'unité');

		return $description;

	}

	/** Enregistre la fiche du produit comme son formulaire. */
	private function renewProduct(): void {

		$properties = ['name', 'unit', 'origin', 'additional', 'organic', 'qualities'];

		$eProduct = \product\ProductLib::getById($this->getProduct()['id']);

		$fw = new \FailWatch();

		$eProduct->build($properties, [
			'name' => 'Courgette ronde du décor',
			'unit' => $this->getUnitGram500()['id'],
			'origin' => 'Un voisin',
			'additional' => 'Nouveau calibre',
			'organic' => \product\Product::YES,
			'qualities' => [\product\Product::DEMETER],
		], new \PropertyList('update'));

		$this->assertTrue($fw->ok(), 'fiche du produit refusée : '.json_encode($fw->get()));

		\product\ProductLib::update($eProduct, $properties);

	}

	/** La quantité d'un article saisie au pavé, comme `selling/item:doUpdateMerchant` la reçoit. */
	private function writeByKeypad(Sale $eSale, Item $eItem, string $type, string $number): Item {

		$id = $eItem['id'];

		$fw = new \FailWatch();

		$cItem = ItemLib::checkNewItems($eSale, [
			'type' => [$id => $type],
			'locked' => [$id => Item::PRICE],
			'number' => [$id => $number],
			'unitPrice' => [$id => '3'],
			'unitPriceDiscount' => [$id => ''],
			'price' => [$id => ''],
		])->validate('assertWrite');

		$this->assertEquals([], $fw->get(), 'témoin : la saisie est acceptée');

		ItemLib::updateSaleCollection($eSale, $cItem);

		$eItemSaved = $this->readItem($eSale);

		$this->assertEquals((float)$number, (float)$eItemSaved['number'], 'témoin : la quantité est écrite');

		return $eItemSaved;

	}

	/** La seule ligne d'une vente, relue en base. */
	private function readItem(Sale $eSale): Item {

		$cItem = Item::model()
			->select(Item::getSelection())
			->whereSale($eSale)
			->getCollection();

		$this->assertEquals(1, $cItem->count(), 'témoin : la vente a une ligne');

		return $cItem->first();

	}

	private function getDescription(Item $eItem): array {

		$description = [];

		foreach(self::PROPERTIES as $property) {
			$description[$property] = match($property) {
				'unit' => $eItem['unit']->empty() ? NULL : $eItem['unit']['id'],
				'qualities' => $eItem['qualities']->get(),
				default => $eItem[$property]
			};
		}

		return $description;

	}

}
?>

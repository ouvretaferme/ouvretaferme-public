<?php
namespace selling;

/**
 * Une ligne de caisse désigne l'article du marché (`parent`), et sa création n'écrit ni le produit, ni l'unité, ni les
 * signes de qualité qu'on lui envoie. Tels que l'API rend cet article, ces champs passent ; avec une autre valeur, ils
 * sont refusés (`\ModuleApi::getPropertiesIgnored()`).
 *
 * L'article et son produit portent ici les mêmes valeurs. Un produit modifié depuis l'ouverture du marché est éprouvé
 * par `ItemDescriptionKept`.
 *
 * Lancement : dev/test package=selling file=MarketSaleItemSameApi
 */
class MarketSaleItemSameApiTest extends MarketDeviceFixtureTest {

	private Sale $eSale;
	private Sale $eSaleMarket;

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function setUp(): void {

		parent::setUp();

		// Hors du Lib : le produit du décor n'a aucun signe, et seule leur reprise par la ligne s'éprouve
		\product\Product::model()->update($this->getProduct(), ['qualities' => new \Set([\product\Product::DEMETER, \product\Product::IGP])]);

		$this->eSaleMarket = $this->createMarketOnline();
		$this->eSale = SaleLib::getById(new SaleModel()->whereMarketParent($this->eSaleMarket)->getValue('id'));

	}

	private function create(array $body): array {

		return $this->callApi('POST', 'marketSaleItem', body: $body + [
			'sale' => $this->eSale['id'],
			'parent' => $this->getItemParent($this->eSaleMarket['id'])['id'],
			'locked' => Item::PRICE,
			'number' => 1,
			'unitPrice' => 3.0,
			'unitPriceInitial' => NULL,
			'price' => NULL,
			'packaging' => NULL
		]);

	}

	/** L'article du marché tel que l'API le rend, réduit aux champs que la ligne tient de lui. */
	private function readParent(): array {

		$read = $this->callApi('GET', 'market/{id}', get: ['id' => $this->eSaleMarket['id']]);

		$this->assertEquals(200, $read['status'], json_encode($read['body']));

		return array_intersect_key($read['body']['items'][0] ?? [], array_flip(['product', 'unit', 'qualities']));

	}

	private function countItems(): int {
		return Item::model()->whereSale($this->eSale)->count();
	}

	public function testTheFieldsReadFromTheParentAreAccepted(): void {

		$parent = $this->readParent();

		$this->assertTrue(is_int($parent['product'] ?? NULL), 'témoin : l\'article du marché a un produit');
		$this->assertTrue(is_int($parent['unit'] ?? NULL), 'témoin : l\'article du marché a une unité');
		$this->assertEquals([Item::DEMETER, Item::IGP], $parent['qualities'] ?? NULL, 'témoin : l\'article du marché a deux signes');

		$items = $this->countItems();
		$create = $this->create($parent);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertEquals($items + 1, $this->countItems(), 'une ligne est écrite');
		$this->assertEquals($parent, array_intersect_key($create['body'], $parent), 'la ligne porte les valeurs envoyées');

	}

	public function testAnotherValueIsRefused(): void {

		$parent = $this->readParent();
		$items = $this->countItems();

		foreach([
			['product', $parent['product'] + 1],
			['unit', $parent['unit'] + 1],
			// Le JSON d'un Set est `{}` : une liste vide s'y confondait avec deux signes
			['qualities', []],
			['qualities', [Item::DEMETER]],
		] as [$property, $value]) {

			$response = $this->create([$property => $value]);

			$this->assertEquals(
				[400, ['property_not_written']],
				[$response['status'], array_column($response['body'], 'code')],
				$property.' à '.json_encode($value).' : '.json_encode($response['body'])
			);

		}

		$this->assertEquals($items, $this->countItems(), 'aucun refus n\'écrit de ligne');

	}

}
?>

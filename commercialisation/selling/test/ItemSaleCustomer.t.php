<?php
namespace selling;

/**
 * Une ligne prend à sa création le client de sa vente, que l'appelant l'ait posé ou non.
 *
 * Relevé par l'audit des données le 2026-12-21 : les ventes de cotisation, de don, d'abonnement et de formation
 * construisent leur ligne sans client, et les chiffres par client (`AnalyzeLib::getCustomerMonths()`, qui
 * filtre les lignes sur leur client) laissaient ces ventes dehors. La cotisation est jouée par sa page dans
 * `amap/test/Membership.t.php`.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=ItemSaleCustomer
 */
class ItemSaleCustomerTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/** La ligne telle que les ventes construites par le produit la posent, sans client. */
	private function buildItem(Sale $eSale): Item {

		$eProduct = $this->getProduct();

		return new Item([
			'sale' => $eSale,
			'structure' => $eSale['structure'],
			'name' => $eProduct['name'],
			'product' => $eProduct,
			'unitPrice' => 12.0,
			'unitPriceInitial' => NULL,
			'number' => 2,
			'vatRate' => 5.5,
			'organic' => Item::NO,
			'qualities' => new \Set(),
			'locked' => Item::PRICE,
			'packaging' => NULL,
		]);

	}

	private function getItem(Sale $eSale): Item {

		$cItem = Item::model()
			->select(['customer', 'unitPrice'])
			->whereSale($eSale)
			->getCollection();

		$this->assertEquals(1, $cItem->count(), 'la vente porte une seule ligne');
		$this->assertEquals(12.0, $cItem->first()['unitPrice'], 'la ligne est celle du test');

		return $cItem->first();

	}

	public function testItemWithoutCustomerTakesTheSaleCustomer(): void {

		$eSale = $this->createSale();

		ItemLib::createCollection($eSale, new \Collection([$this->buildItem($eSale)]));

		$this->assertTrue($this->getItem($eSale)['customer']->is($this->getCustomer()), 'la ligne porte le client de la vente');

	}

	public function testItemWithoutCustomerCountsInTheCustomerMonths(): void {

		$eSale = $this->createSale();

		ItemLib::createCollection($eSale, new \Collection([$this->buildItem($eSale)]));

		$turnover = AnalyzeLib::getCustomerMonths($this->getCustomer(), (int)substr($eSale['deliveredAt'], 0, 4))->sum('turnover');

		$this->assertTrue($turnover > 0.0, 'la vente entre dans les chiffres de son client : '.var_export($turnover, TRUE));

	}

	public function testItemOfASaleWithoutCustomerHasNone(): void {

		// Le marché du décor est créé sans client
		$eSale = $this->createMarket();

		ItemLib::createCollection($eSale, new \Collection([$this->buildItem($eSale)]));

		$this->assertTrue($this->getItem($eSale)['customer']->empty(), 'la vente n\'a pas de client, sa ligne non plus');

	}

}

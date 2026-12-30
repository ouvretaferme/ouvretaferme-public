<?php
namespace shop;

/**
 * Une vente d'une livraison porte un article saisi à la main, sans produit, et la livraison ne propose aucun produit.
 *
 * La page de la boutique ajoute aux offres les produits vendus sans offre (`OfferLib::aggregateBySales()`). L'article
 * sans produit y entrait comme une offre au produit vide dès que la livraison n'avait aucune offre à elle, et le
 * classement par catégorie (`OfferLib::applyIndexing()`) levait « Invalid property ».
 *
 * Ce qui s'y prouve, par la route de la page :
 * - la page s'ouvre et n'annonce aucun produit, que la boutique classe ses produits par catégorie ou non ;
 * - le produit vendu sans offre reste sur la liste, avec sa quantité, à côté d'un article sans produit.
 *
 * Le décor est celui de `ShopPageFixture`, monté dans la transaction de chaque méthode.
 *
 * Lancement : dev/test package=shop file=DateItemWithoutProduct
 */
class DateItemWithoutProductTest extends ShopPageFixtureTest {

	public function testDateWithoutOfferOpens(): void {

		foreach([TRUE, FALSE] as $preserveCategory) {

			[$eShop, $eDate, $eSale] = $this->getScene($preserveCategory);

			$this->createItem($eSale);

			$eDateUnfolded = $this->runShopPage($eShop, ['date' => $eDate['id']])['eDateUnfolded'];

			$case = $preserveCategory ? 'classée par catégorie' : 'non classée';

			$this->assertEquals($eDate['id'], $eDateUnfolded['id'], 'boutique '.$case.' : la livraison dépliée');
			$this->assertEquals(1, count($eDateUnfolded['cxSale']), 'boutique '.$case.' : la vente de la livraison');
			$this->assertEquals(0, $eDateUnfolded['nProduct'], 'boutique '.$case.' : un article sans produit compte comme un produit de la livraison');
			$this->assertTrue($eDateUnfolded['productsEmpty'], 'boutique '.$case.' : un article sans produit entre dans la liste des produits');

		}

	}

	public function testSoldProductStaysListed(): void {

		[$eShop, $eDate, $eSale] = $this->getScene(TRUE);

		$eProduct = $this->createProduct();

		$this->createItem($eSale);
		$this->createItem($eSale, $eProduct);

		$eDateUnfolded = $this->runShopPage($eShop, ['date' => $eDate['id']])['eDateUnfolded'];

		$offers = [];

		foreach($eDateUnfolded['ccOffer'] as $cOffer) {
			foreach($cOffer as $eOffer) {
				$offers[] = [$eOffer['product']['id'], $eOffer['sold']];
			}
		}

		$this->assertEquals([[$eProduct['id'], 3.0]], $offers, 'la liste porte le seul produit vendu, avec sa quantité');

	}

	/** Une boutique, une livraison à venir sans offre et une vente confirmée. */
	private function getScene(bool $preserveCategory): array {

		$eShop = $this->createShop();

		// Sans build() : le classement par catégorie est une case de la configuration de la boutique
		Shop::model()->update($eShop, ['preserveCategory' => $preserveCategory]);

		$eDate = $this->createDate($eShop, 5);

		return [$eShop, $eDate, $this->createSale($eShop, $eDate)];

	}

	/** Trois unités à 4 € sur la vente, construites comme le formulaire les poste (`ItemLib::buildFromInput()`), sans produit si `$eProduct` est vide. */
	private function createItem(\selling\Sale $eSale, \product\Product $eProduct = new \product\Product()): void {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$properties = [
			'product' => $eProduct->empty() ? '' : $eProduct['id'],
			'nature' => \selling\Item::GOOD,
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => 'Article du décor',
			'packaging' => '',
			'locked' => \selling\Item::PRICE,
			'unit' => '',
			'unitPrice' => 4.0,
			'unitPriceDiscount' => '',
			'number' => 3.0,
			'price' => '',
			'vatRate' => 5.5,
		];

		$fw = new \FailWatch();

		$cItem = \selling\ItemLib::buildFromInput($eSale, array_map(fn($value) => [0 => $value], $properties), TRUE);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Article du décor refusé : '.json_encode($fw->get())));

		\selling\ItemLib::createCollection($eSale, $cItem);

	}

}
?>

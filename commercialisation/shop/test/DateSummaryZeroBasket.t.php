<?php
namespace shop;

/**
 * Le résumé d'une livraison compare son panier moyen à celui de la livraison précédente. Une livraison précédente dont
 * les ventes valides font toutes 0 € (produits offerts, grille à 0 €) a des ventes et un panier moyen nul : la
 * variation se taisait sur le nombre de ventes et divisait par ce panier, et la page de la boutique tombait en
 * DivisionByZeroError dès l'ouverture du résumé. La variation du panier se tait désormais comme celle du chiffre
 * d'affaires.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=shop file=DateSummaryZeroBasket
 */
class DateSummaryZeroBasketTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new \selling\SaleModel();
	}

	public function testPreviousZeroBasketHasNoVariation(): void {

		$eShop = $this->createShop('Boutique du panier nul');

		$eDatePrevious = $this->createDateWithSale($eShop, '+3 day', 0.0);
		$eDate = $this->createDateWithSale($eShop, '+10 day', 10.0);

		DateLib::applySales($eDatePrevious);
		$this->assertEquals(1, $eDatePrevious['sales']['countValid'], 'contrôle : la livraison précédente a une vente valide');
		$this->assertEquals(0.0, $eDatePrevious->getAmountValid(FALSE), 'contrôle : à 0 €');

		DateLib::applySales($eDate);
		DateLib::applySummary($eDate, $this->eStructure, FALSE);

		$this->assertTrue($eDate['eDatePrevious']->is($eDatePrevious), 'contrôle : le résumé compare à la livraison précédente');
		$this->assertEquals(NULL, $eDate['variations']['basket'], 'pas de variation du panier moyen depuis un panier nul');
		$this->assertEquals(NULL, $eDate['variations']['amount'], 'comme pour le chiffre d\'affaires');

	}

	/** Une livraison de la boutique, portant une vente confirmée d'un article au prix donné. */
	private function createDateWithSale(Shop $eShop, string $delay, float $unitPrice): Date {

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => date('Y-m-d H:i:s', strtotime('-1 hour')),
			'orderEndAt' => date('Y-m-d H:i:s', strtotime('+2 day')),
			'deliveryDate' => date('Y-m-d', strtotime($delay)),
			'points' => [],
			'catalogs' => [],
			'source' => 'date-free'
		]);

		DateLib::create($eDate);

		$eSale = $this->createSale(properties: [
			'shop' => $eShop,
			'shopDate' => $eDate,
			'preparationStatus' => \selling\Sale::CONFIRMED,
			'deliveredAt' => $eDate['deliveryDate'],
		]);

		$this->createItem($eSale, $this->getProduct(), 1.0, $unitPrice);

		return DateLib::getById($eDate['id']);

	}

}
?>

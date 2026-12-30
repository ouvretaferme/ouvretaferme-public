<?php
namespace shop;

/**
 * Le client change le moyen de paiement d'une commande confirmée : elle revient au panier, sauf quand elle a changé
 * depuis que la page l'a lue. L'état lu par la page reste celui du décor, et la base porte celui que la structure ou un
 * avis de paiement vient d'écrire.
 *
 * Lancement : dev/test package=shop file=ChangePayment
 */
class ChangePaymentTest extends ShopPageFixtureTest {

	public function testAConfirmedSaleGoesBackToTheBasket(): void {

		$eSale = $this->createConfirmed();

		$this->assertTrue(SaleLib::changePaymentByCustomer($eSale), 'la commande accepte un autre moyen');
		$this->assertEquals(\selling\Sale::BASKET, $this->read($eSale)['preparationStatus'], 'elle revient au panier');

	}

	public function testAPreparedSaleStays(): void {

		foreach([\selling\Sale::PREPARED, \selling\Sale::CANCELED] as $status) {

			$eSale = $this->createConfirmed();
			\selling\Sale::model()->update(new \selling\Sale(['id' => $eSale['id']]), ['preparationStatus' => $status]);

			$this->assertFalse(SaleLib::changePaymentByCustomer($eSale), $status.' : le changement est refusé');
			$this->assertEquals($status, $this->read($eSale)['preparationStatus'], $status.' : la commande garde son état');

		}

	}

	public function testAPaidSaleStays(): void {

		$eSale = $this->createConfirmed();
		\selling\Sale::model()->update(new \selling\Sale(['id' => $eSale['id']]), ['paymentStatus' => \selling\Sale::PAID]);

		$this->assertFalse(SaleLib::changePaymentByCustomer($eSale), 'le changement est refusé');
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->read($eSale)['preparationStatus'], 'la commande payée reste confirmée');

	}

	/** Une commande confirmée, telle que la page publique la lit, que son client peut encore régler autrement. */
	private function createConfirmed(): \selling\Sale {

		$eShop = $this->createShop();
		Shop::model()->update($eShop, ['hasPayment' => TRUE]);

		$eDate = $this->createDate($eShop, 3);
		$eSale = $this->createSale($eShop, $eDate);

		$eSaleRead = \selling\SaleLib::getById($eSale['id']);
		$eSaleRead['shop'] = ShopLib::getById($eShop['id']);
		$eSaleRead['shopDate'] = DateLib::getById($eDate['id']);
		$eSaleRead['customer']['user'] = \user\ConnectionLib::getOnline();

		$this->assertTrue($eSaleRead->acceptUpdatePaymentByCustomer(), 'le décor : la page propose un autre moyen');

		return $eSaleRead;

	}

	private function read(\selling\Sale $eSale): \selling\Sale {
		return \selling\SaleLib::getById($eSale['id']);
	}

}
?>

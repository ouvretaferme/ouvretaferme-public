<?php
namespace pass;

/**
 * L'abonnement des ventes de la liste des ventes (`PassLib::fillBySales()`), sous `ePassSource` : celui qu'une
 * livraison livre et celui qu'une souscription souscrit, avec son offre et ce que la souscription a réglé
 * (`PaymentLib::fillSettledByPasses()`). Les abonnements livrés et souscrits se lisent en une fois, et ce qui ferme chaque
 * souscription à la facture en une autre : le nombre de requêtes ne grandit ni avec les livraisons de la liste, ni avec ses
 * souscriptions, ni avec leurs avoirs. Le solde de la cagnotte ne se lit que pour un abonnement qu'elle règle.
 *
 * L'abonnement d'un avoir est à part, sous `ePassCredited` : l'avoir a son propre règlement, que celui de l'abonnement ne
 * remplace pas.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=pass file=SaleListSource
 */
class SaleListSourceTest extends PassFixtureTest {

	public function testSourceOfDeliveriesAndSubscription(): void {

		[$ePass, $sales] = $this->createDeliverySales();

		$cSale = $this->getSales([$ePass['sale']['id'], ...$sales]);

		PassLib::fillBySales($cSale);

		// La référence : l'abonnement relu seul, réglé seul
		$ePassExpected = PassLib::getById($ePass['id']);
		PaymentLib::fillSettledByPasses(new \Collection([$ePassExpected['id'] => $ePassExpected]));

		foreach($cSale as $eSale) {

			$ePassSource = $eSale['ePassSource'];
			$label = $eSale->isPassSubscription() ? 'la souscription' : 'la livraison #'.$eSale['id'];

			$this->assertTrue($ePassSource->is($ePass), $label.' porte son abonnement');
			$this->assertEquals('Panier du décor', $ePassSource['offer']['name'], $label.' nomme son offre');
			$this->assertEquals(Offer::SUBSCRIPTION, $ePassSource['offer']['paymentMode'], $label.' lit le mode de règlement');
			$this->assertEquals($ePassExpected['paid'], $ePassSource['paid'], $label.' : réglé');
			$this->assertEquals($ePassExpected['due'], $ePassSource['due'], $label.' : dû');
			$this->assertEquals($ePassExpected['overpaid'], $ePassSource['overpaid'], $label.' : trop-perçu');
			$this->assertTrue($eSale['ePassCredited']->empty(), $label.' n\'est pas un avoir');

		}

		$eSaleSubscription = $cSale[$ePass['sale']['id']];
		$this->assertEquals(Offer::SUBSCRIPTION, $eSaleSubscription['pass']['offer']['paymentMode'], 'la souscription porte le mode de règlement de son offre');

	}

	/**
	 * L'avoir de la dernière livraison annulée : il nomme son abonnement et son offre, sans se lire comme une livraison ni
	 * comme la souscription, et la liste n'en lit pas une requête de plus.
	 */
	public function testSourceOfCreditNote(): void {

		[$ePass] = $this->createDeliverySales();

		$this->assertTrue(DeliveryLib::cancel($this->getDeliveries($ePass)->last()), 'décor : la dernière livraison annulée');

		$eSaleCredit = PaymentLib::getCreditNotes(\selling\SaleLib::getById($ePass['sale']['id']))->first();

		$cSale = $this->getSales([$eSaleCredit['id']]);
		$eSale = $cSale->first();

		$this->assertTrue($eSale->isPassCreditNote(), 'témoin : un avoir de l\'abonnement');

		PassLib::fillBySales($cSale);

		$this->assertTrue($eSale['ePassCredited']->is($ePass), 'l\'avoir porte son abonnement');
		$this->assertEquals(['Panier du décor', $ePass['sale']['document']], [$eSale['ePassCredited']['offer']['name'], $eSale['ePassCredited']['sale']['document']], 'avec le nom de son offre et le numéro de sa souscription');
		$this->assertTrue($eSale['ePassSource']->empty(), 'sans être lu comme une livraison ni une souscription');

		$cSaleSubscription = $this->getSales([$ePass['sale']['id']]);
		$cSaleBoth = $this->getSales([$ePass['sale']['id'], $eSaleCredit['id']]);

		$this->assertEquals(
			$this->countQueries(fn() => PassLib::fillBySales($cSaleSubscription)),
			$this->countQueries(fn() => PassLib::fillBySales($cSaleBoth)),
			'la souscription et son avoir lisent autant que la souscription seule'
		);

	}

	public function testQueriesDoNotGrowWithTheList(): void {

		[$ePass, $sales] = $this->createDeliverySales();

		$subscriptions = [$ePass['sale']['id']];

		foreach(['Panier de saison', 'Panier de fruits'] as $name) {
			$subscriptions[] = $this->subscribe($this->createOffer(['name' => $name]))['sale']['id'];
		}

		$cSaleDelivery = $this->getSales([$sales[0]]);
		$cSaleDeliveries = $this->getSales($sales);
		$cSaleOne = $this->getSales([$subscriptions[0], $sales[0]]);
		$cSaleAll = $this->getSales([...$subscriptions, ...$sales]);
		$cSaleOrdinary = $this->getSales([$this->createSale()['id']]);

		$this->assertEquals(
			$this->countQueries(fn() => PassLib::fillBySales($cSaleDelivery)),
			$this->countQueries(fn() => PassLib::fillBySales($cSaleDeliveries)),
			'deux livraisons lisent autant qu\'une seule'
		);

		$one = $this->countQueries(fn() => PassLib::fillBySales($cSaleOne));
		$all = $this->countQueries(fn() => PassLib::fillBySales($cSaleAll));

		$this->assertEquals($one, $all, 'trois souscriptions et deux livraisons lisent autant qu\'une de chaque');

		$none = $this->countQueries(fn() => PassLib::fillBySales($cSaleOrdinary));

		$this->assertEquals(0, $none, 'aucune requête sans vente d\'abonnement');

	}

	public function testWalletReadOnlyWhenItPays(): void {

		[, $sales] = $this->createDeliverySales();

		$ePassWallet = $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'paymentMode' => Offer::WALLET]), ['startAt' => NULL]));

		$cSale = $this->getSales([$sales[0], $ePassWallet['sale']['id']]);
		PassLib::fillBySales($cSale);

		$hasWallet = fn(int $id) => $cSale[$id]['ePassSource']['customer']->offsetExists('wallet');

		$this->assertTrue($hasWallet($ePassWallet['sale']['id']), 'témoin : le solde du client réglé par la cagnotte est lu');
		$this->assertFalse($hasWallet($sales[0]), 'celui du client réglé à la souscription ne l\'est pas');

	}

	// Une souscription et ses ventes des deux premières livraisons
	private function createDeliverySales(): array {

		$ePass = $this->subscribe($this->createOffer());

		$dates = [];

		foreach($this->getDeliveries($ePass) as $eDelivery) {
			$dates[] = $eDelivery['date'];
		}

		DeliveryLib::createSales($this->eStructure, $dates[0]);
		DeliveryLib::createSales($this->eStructure, $dates[1]);

		$sales = [];

		foreach($this->getDeliveries($ePass) as $eDelivery) {
			if($eDelivery['sale']->notEmpty()) {
				$sales[] = $eDelivery['sale']['id'];
			}
		}

		if($this->assertDecorPresent(count($sales) === 2, 'deux livraisons avec leur vente') === FALSE) {
			return [$ePass, []];
		}

		return [$ePass, $sales];

	}

	// Les ventes comme la liste les lit
	private function getSales(array $ids): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId('IN', $ids)
			->getCollection(index: 'id');

	}

}
?>

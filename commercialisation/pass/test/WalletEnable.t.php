<?php
namespace pass;

/**
 * La cagnotte d'un client abonné à une offre réglée par la cagnotte : la souscription l'active à zéro quand il n'en a
 * pas, pour que « Créditer » s'ouvre sur sa fiche, et laisse telle quelle celle qu'il a déjà.
 *
 * Lancement : dev/test package=pass file=WalletEnable
 */
class WalletEnableTest extends WalletFixtureTest {

	public function testSubscribeEnablesWallet(): void {

		$this->setClock(self::TODAY);

		$eCustomer = $this->getCustomer();

		$this->assertFalse($this->getWalletCustomer($eCustomer)->acceptWallet(), 'témoin : le client du décor n\'a pas de cagnotte');

		$this->subscribeWallet($this->createWalletOffer());

		$this->assertTrue($this->getWalletCustomer($eCustomer)->acceptWallet(), 'la souscription active la cagnotte');
		$this->assertEquals(0.0, $this->balance(), 'à zéro');
		$this->assertEquals([\payment\Wallet::INITIAL], $this->getWalletSources($eCustomer), 'une ligne d\'ouverture');

		// Le disque « Créditer la cagnotte » de la fiche (`PassUi::getActionsPayment()`)
		$action = $this->runPage('payment/wallet', 'create', 'GET', ['customer' => $eCustomer['id'], 'source' => \payment\Wallet::IN_PAYMENT]);
		$this->assertTrue($action instanceof \ViewAction, 'le panneau de crédit s\'ouvre');

	}

	public function testWalletAlreadyEnabledUntouched(): void {

		$this->setClock(self::TODAY);

		$eCustomer = $this->getCustomer();
		$this->credit(12.0);

		$sources = $this->getWalletSources($eCustomer);

		$this->subscribeWallet($this->createWalletOffer());

		$this->assertEquals(12.0, $this->balance(), 'le solde ne change pas');
		$this->assertEquals($sources, $this->getWalletSources($eCustomer), 'aucune ligne de plus');

	}

	public function testSubscriptionOfferLeavesNoWallet(): void {

		$this->setClock(self::TODAY);

		$this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL]));

		$this->assertFalse($this->getWalletCustomer($this->getCustomer())->acceptWallet(), 'une offre réglée à la souscription n\'active rien');

	}

	// Un point de vente ne s'abonne pas (`Pass::acceptCustomer()`), et n'a pas de cagnotte
	// (`\selling\Customer::acceptHasWallet()`)
	public function testPointOfSaleRefused(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();
		$this->setAdminOnline();

		$eCustomer = $this->getCustomerCollective();

		foreach([
			'réglée par la cagnotte' => $this->createWalletOffer(),
			'réglée à la souscription' => $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]),
		] as $case => $eOffer) {

			$add = fn(\selling\Customer $eCustomerAdded) => $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreate', 'POST', [
				'offer' => (string)$eOffer['id'],
				'customer' => (string)$eCustomerAdded['id'],
				'price' => (string)$eOffer['price'],
				'payments' => '1',
			]));

			$this->assertEquals([\FailAction::class, ['Pass::customer.private']], $this->describeAction($add($eCustomer)), 'une offre '.$case.' refuse un point de vente');
			$this->assertEquals(0, Pass::model()->whereOffer($eOffer)->count(), 'aucun abonnement écrit, offre '.$case);

			$action = $add($this->getCustomer());
			$this->assertEquals(1, Pass::model()->whereOffer($eOffer)->whereCustomer($this->getCustomer())->count(), 'témoin : le même envoi abonne un client particulier, offre '.$case.' : '.json_encode($this->describeAction($action)));

		}

		$this->assertFalse($this->getWalletCustomer($eCustomer)->acceptWallet(), 'aucune cagnotte');

	}

	// La recherche des clients du panneau d'ajout écarte les points de vente, quel que soit le règlement de l'offre
	public function testCustomerQueryKeepsIndividuals(): void {

		$this->setClock(self::TODAY);

		$query = fn(Offer $eOffer) => \selling\CustomerLib::getFromQuery('', $this->eStructure, \selling\Customer::PRIVATE, PassUi::getCustomerQuery(new Pass(['structure' => $this->eStructure, 'offer' => $eOffer]))['destination'] ?? NULL)->getIds();

		$eCustomer = $this->getCustomer();
		$eCustomerCollective = $this->getCustomerCollective();

		$this->assertTrue(in_array($eCustomerCollective['id'], \selling\CustomerLib::getFromQuery('', $this->eStructure, \selling\Customer::PRIVATE)->getIds()), 'témoin : sans ce filtre, la recherche le propose');

		foreach([
			'réglée par la cagnotte' => $this->createWalletOffer(),
			'réglée à la souscription' => $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]),
		] as $case => $eOffer) {

			$customers = $query($eOffer);

			$this->assertTrue(in_array($eCustomer['id'], $customers), 'un particulier se propose, offre '.$case);
			$this->assertFalse(in_array($eCustomerCollective['id'], $customers), 'un point de vente ne se propose pas, offre '.$case);

		}

	}

	private function getWalletCustomer(\selling\Customer $eCustomer): \selling\Customer {
		return \selling\CustomerLib::getById($eCustomer['id'], ['id', 'wallet']);
	}

	private function getWalletSources(\selling\Customer $eCustomer): array {

		return \payment\Wallet::model()
			->select('source')
			->whereCustomer($eCustomer)
			->sort('id')
			->getColumn('source');

	}

}
?>

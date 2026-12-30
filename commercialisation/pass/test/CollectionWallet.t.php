<?php
namespace pass;

/**
 * « Ajouter les clients d'un groupe » : un point de vente du groupe ne s'abonne pas (`Pass::customer.private`), il n'est
 * pas présélectionné et le panneau le nomme à part. À l'envoi, un client refusé se nomme dans le refus, le panneau n'ayant
 * pas de champ par client.
 *
 * Lancement : dev/test package=pass file=CollectionWallet
 */
class CollectionWalletTest extends PassFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->setContracts();
		$this->setAdminOnline();

	}

	// Un particulier et un point de vente dans le même groupe
	public function testMixedGroup(): void {

		$eCustomer = $this->getCustomer();
		$eCustomerCollective = $this->getCustomerCollective();

		$this->addToGroup($eCustomer);
		$this->addToGroup($eCustomerCollective);

		foreach(['réglée par la cagnotte' => $this->createWalletOffer(), 'réglée à la souscription' => $this->createOffer()] as $case => $eOffer) {

			$data = $this->getPanelData($eOffer);

			$this->assertEquals([$eCustomer['id']], $data->cCustomer->getIds(), 'le particulier est présélectionné, offre '.$case);
			$this->assertEquals([$eCustomerCollective['id']], $data->cCustomerCollective->getIds(), 'le point de vente est nommé à part, offre '.$case);

		}

	}

	// Un groupe de points de vente seuls : personne n'est présélectionné
	public function testCollectiveOnlyGroup(): void {

		$eCustomerCollective = $this->getCustomerCollective();
		$this->addToGroup($eCustomerCollective);

		$data = $this->getPanelData($this->createWalletOffer());

		$this->assertEquals([], $data->cCustomer->getIds(), 'aucun client présélectionné');
		$this->assertEquals([$eCustomerCollective['id']], $data->cCustomerCollective->getIds(), 'le point de vente est nommé');

	}

	// L'envoi qui porte un point de vente le refuse et le nomme, sans nommer le particulier accepté avant lui
	public function testRefusedCustomerNamed(): void {

		$eOffer = $this->createOffer(['type' => Offer::COUNT]);
		$eCustomerCollective = $this->getCustomerCollective();

		$action = $this->postCollection($eOffer, [$this->getCustomer()['id'], $eCustomerCollective['id']]);

		$this->assertTrue($action instanceof \FailAction, get_class($action));
		$this->assertEquals(['Pass::customer.private', 'Pass::customersCollection'], array_column($action->getFailWatch()->get(), 1), 'la raison, puis le client');
		$this->assertTrue($this->getNamed($action)->is($eCustomerCollective), 'le refus nomme le point de vente');

		$this->assertEquals(0, Pass::model()->whereOffer($eOffer)->count(), 'aucun abonnement écrit');

	}

	// Un client d'une autre structure se refuse sans être nommé
	public function testForeignCustomerNotNamed(): void {

		$eCustomerForeign = new \selling\Customer([
			'structure' => \structure\StructureLib::getById(\structure\FixtureLib::F2),
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Lina',
			'lastName' => 'Roche',
			'email' => 'pass-collection-wallet-ai-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomerForeign);

		$action = $this->postCollection($this->createWalletOffer(), [$eCustomerForeign['id']]);

		$this->assertTrue($action instanceof \FailAction, get_class($action));
		$this->assertTrue($action->getFailWatch()->has('Pass::customer.owned'), json_encode($action->getFailWatch()->get()));
		$this->assertFalse($action->getFailWatch()->has('Pass::customersCollection'), 'le nom d\'un client d\'une autre structure ne sort pas');

	}

	private function createWalletOffer(): Offer {
		return $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6, 'paymentMode' => Offer::WALLET]);
	}

	private function addToGroup(\selling\Customer $eCustomer): void {

		$eCustomer['groups'] = [$this->getCustomerGroup()['id']];
		\selling\CustomerLib::update($eCustomer, ['groups']);

	}

	private function getPanelData(Offer $eOffer): \stdClass {

		return $this->getViewData($this->runPageAs('ajax', 'pass/pass', 'createCollection', 'GET', [
			'offer' => (string)$eOffer['id'],
			'group' => (string)$this->getCustomerGroup()['id'],
		]));

	}

	private function postCollection(Offer $eOffer, array $customers): \Action {

		return $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreateCollection', 'POST', [
			'offer' => (string)$eOffer['id'],
			'customers' => array_map(strval(...), $customers),
			'price' => (string)$eOffer['price'],
		]));

	}

	// Le client que nomme `Pass::customersCollection`
	private function getNamed(\FailAction $action): \selling\Customer {

		foreach($action->getFailWatch()->get() as [, $failName, $arguments]) {
			if($failName === 'Pass::customersCollection') {
				return $arguments['eCustomer'];
			}
		}

		return new \selling\Customer();

	}

}
?>

<?php
namespace pass;

/**
 * L'avoir des livraisons d'un client désactivé après sa souscription, par les deux gestes qui l'écrivent : « Annuler une
 * livraison » et « Résilier ». L'abonnement a quatre livraisons à 7,50 €, 30 € en tout.
 *
 *   php framework/lime.php -e dev dev/test package=pass file=CreditNoteInactiveCustomer
 */
class CreditNoteInactiveCustomerTest extends PassFixtureTest {

	public function testCancelDelivery(): void {

		$ePass = $this->subscribeInactive();
		$eDelivery = $this->getDeliveries($ePass)->first();

		$this->assertCanceled('pass/delivery', ['id' => (string)$eDelivery['id']], 'Delivery::canceled');

		$this->assertCreditNotes($ePass, [[-7.5, NULL]]);
		$this->assertEquals([Delivery::CANCELED => 1, Delivery::PLANNED => 3], $this->countDeliveries($ePass), 'elle seule est annulée');
		$this->assertTrue($this->getDeliveries($ePass)->first()['creditNote']->is($this->getCreditNotes($ePass)->first()), 'la livraison cite son avoir');

	}

	public function testCancelDeliveryInvoiced(): void {

		$ePass = $this->subscribeInactive($this->getPaid(\Clock::date()));

		$this->assertCanceled('pass/delivery', ['id' => (string)$this->getDeliveries($ePass)->first()['id']], 'Delivery::canceled');

		$this->assertCreditNotes($ePass, [[-7.5, -7.5]]);
		$this->assertEquals([Delivery::CANCELED => 1, Delivery::PLANNED => 3], $this->countDeliveries($ePass), 'elle seule est annulée');

	}

	public function testTerminateAfterTaken(): void {

		$ePass = $this->subscribeInactive();

		$this->assertCanceled('pass/pass', $this->getTermination($ePass, taken: 1), 'Pass::canceled');

		$this->assertCreditNotes($ePass, [[-22.5, NULL]]);
		$this->assertTerminated($ePass, Pass::ACTIVE, [Delivery::PLANNED => 1, Delivery::CANCELED => 3]);

	}

	public function testTerminateAfterTakenInvoiced(): void {

		$ePass = $this->subscribeInactive($this->getPaid(\Clock::date()));

		$this->assertCanceled('pass/pass', $this->getTermination($ePass, taken: 1), 'Pass::canceled');

		$this->assertCreditNotes($ePass, [[-22.5, -22.5]]);
		$this->assertTerminated($ePass, Pass::ACTIVE, [Delivery::PLANNED => 1, Delivery::CANCELED => 3]);

	}

	public function testTerminateNothingTakenInvoiced(): void {

		$ePass = $this->subscribeInactive($this->getPaid(\Clock::date()));

		$this->assertCanceled('pass/pass', $this->getTermination($ePass), 'Pass::canceled');

		$this->assertCreditNotes($ePass, [[-30.0, -30.0]]);
		$this->assertTerminated($ePass, Pass::CANCELED, [Delivery::CANCELED => 4]);

	}

	// Rien de pris, de réglé ni de facturé : la vente s'annule sans avoir
	public function testTerminateNothingTaken(): void {

		$ePass = $this->subscribeInactive();

		$this->assertCanceled('pass/pass', $this->getTermination($ePass), 'Pass::canceled');

		$this->assertCreditNotes($ePass, []);
		$this->assertEquals(\selling\Sale::CANCELED, $this->getSale($ePass)['preparationStatus'], 'la vente est annulée');
		$this->assertTerminated($ePass, Pass::CANCELED, [Delivery::CANCELED => 4]);

	}

	// Un acompte facturé sans la finale : la résiliation émet la finale, puis l'avoir des livraisons annulées
	public function testTerminateDepositAfterTaken(): void {

		$ePass = $this->subscribeDeposit();

		$this->assertCanceled('pass/pass', $this->getTermination($ePass, taken: 1), 'Pass::canceled');

		$eInvoice = $this->getSale($ePass)['invoice'];

		if($this->assertTrue($eInvoice->notEmpty(), 'la finale est émise') === FALSE) {
			return;
		}

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals([30.0, $ePass['customer']['id']], [$eInvoice['priceIncludingVat'], $eInvoice['customer']['id']], 'au prix de l\'abonnement, à son client');
		$this->assertCreditNotes($ePass, [[-22.5, -22.5]]);
		$this->assertTerminated($ePass, Pass::ACTIVE, [Delivery::PLANNED => 1, Delivery::CANCELED => 3]);

	}

	// Un acompte facturé et rien de pris : l'avoir de l'acompte, puis celui de l'abonnement, et l'acompte rendu
	public function testTerminateDepositNothingTaken(): void {

		$ePass = $this->subscribeDeposit();

		$this->assertCanceled('pass/pass', $this->getTermination($ePass) + $this->getRefundPosted(10.0), 'Pass::canceled');

		$this->assertEquals([10.0, -10.0], $this->getDeposits($ePass), 'l\'acompte et son avoir');
		$this->assertCreditNotes($ePass, [[-30.0, NULL]]);
		$this->assertEquals(0.0, PaymentLib::getPaid($this->getSale($ePass)), 'l\'acompte est rendu');
		$this->assertTerminated($ePass, Pass::CANCELED, [Delivery::CANCELED => 4]);

	}

	// Témoin : la cagnotte n'écrit aucun avoir
	public function testWallet(): void {

		$ePass = $this->subscribeInactive(offer: ['paymentMode' => Offer::WALLET]);

		$this->assertCanceled('pass/delivery', ['id' => (string)$this->getDeliveries($ePass)->first()['id']], 'Delivery::canceledWallet');
		$this->assertEquals([Delivery::CANCELED => 1, Delivery::PLANNED => 3], $this->countDeliveries($ePass), 'la livraison est annulée');

		$this->assertCanceled('pass/pass', $this->getTermination($ePass), 'Pass::canceled');
		$this->assertTerminated($ePass, Pass::CANCELED, [Delivery::CANCELED => 4]);
		$this->assertCreditNotes($ePass, []);

	}

	// Une vente neuve refuse toujours ce client, et l'accepte réactivé
	public function testNewSaleRefused(): void {

		$eCustomer = $this->getCustomer();

		$post = fn(): \Action => $this->runPage('selling/sale', 'doCreate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'customer' => (string)$eCustomer['id'],
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => \selling\Sale::CONFIRMED,
		]);

		$count = fn(): int => \selling\Sale::model()->whereCustomer($eCustomer)->count();
		$before = $count();

		$this->updateStatus($eCustomer, \selling\Customer::INACTIVE);

		$this->assertEquals([\FailAction::class, ['Sale::customer.required']], $this->describeAction($post()), 'désactivé, refusé');
		$this->assertEquals($before, $count(), 'aucune vente');

		$this->updateStatus($eCustomer, \selling\Customer::ACTIVE);

		$action = $post();
		$this->assertEquals($before + 1, $count(), 'réactivé, la vente est créée : '.json_encode($this->describeAction($action)));

	}

	/**
	 * L'abonnement n'a pour client que celui de sa structure : la souscription refuse celui d'une autre. Si la donnée était fausse,
	 * l'avoir ne partirait pas à son nom et rien ne s'écrirait.
	 */
	public function testForeignCustomer(): void {

		$this->setContracts();

		$eCustomerForeign = $this->createCustomerForeign();
		$eOffer = $this->createOffer();

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreate', 'POST', [
			'offer' => (string)$eOffer['id'],
			'customer' => (string)$eCustomerForeign['id'],
			'startAt' => OfferLib::getStarts($eOffer)[0],
			'price' => '30',
			'payments' => '1',
		]));

		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Pass::customer.owned'), 'souscription refusée : '.json_encode($this->describeAction($action)));

		$ePass = $this->subscribe($this->createOffer(['name' => 'Panier faussé', 'type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL]);
		$eDelivery = $this->getDeliveries($ePass)->first();

		// Écrit en direct : aucun geste du produit ne donne à un abonnement le client d'une autre structure
		Pass::model()->update($ePass, ['customer' => $eCustomerForeign]);

		$message = NULL;

		try {
			$this->runOpen(fn() => $this->runPage('pass/delivery', 'doCancel', 'POST', ['id' => (string)$eDelivery['id']]));
		} catch(\Exception $exception) {
			$message = $exception->getMessage();
		}

		$this->assertEquals('Customer of pass #'.$ePass['id'].' not found in its structure', $message, 'l\'avoir est refusé');
		$this->assertEquals(0, \selling\Sale::model()->whereCustomer($eCustomerForeign)->count(), 'aucune vente au nom de l\'autre client');
		$this->assertCreditNotes($ePass, []);
		$this->assertEquals([Delivery::PLANNED => 4], $this->countDeliveries($ePass), 'aucune livraison annulée');

	}

	/** Un abonnement dont le client est désactivé ensuite, par l'interrupteur de sa fiche. Réglé, il a sa facture. */
	private function subscribeInactive(array $input = [], array $offer = []): Pass {

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer($offer + ['type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL] + $input));

		$this->updateStatus($ePass['customer'], \selling\Customer::INACTIVE);

		return $ePass;

	}

	// 10 € réglés sur 30, facturés en acompte
	private function subscribeDeposit(): Pass {

		$ePass = $this->subscribeInactive(['payments' => 3] + $this->getPaid(\Clock::date()));

		$this->assertDecorPresent($this->getDeposits($ePass) === [10.0] and $this->getSale($ePass)['invoice']->empty(), 'un acompte de 10 €, sans la finale');

		return $ePass;

	}

	private function updateStatus(\selling\Customer $eCustomer, string $status): void {

		$this->runPage('selling/customer', 'doUpdateStatus', 'POST', ['id' => (string)$eCustomer['id'], 'status' => $status]);

		$this->assertDecorPresent(\selling\CustomerLib::getById($eCustomer['id'])['status'] === $status, 'le client est '.$status);

	}

	// « Résilier » après la livraison du rang `$taken`, à livrer, ou sans livraison prise
	private function getTermination(Pass $ePass, ?int $taken = NULL): array {

		return [
			'id' => (string)$ePass['id'],
			'end' => ($taken === NULL) ? '0' : (string)$this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $taken)->first()['id'],
			'canceledReason' => '',
		];

	}

	private function assertCanceled(string $page, array $input, string $success): void {

		$action = $this->runOpen(fn() => $this->runPage($page, 'doCancel', 'POST', $input));

		$this->assertEquals([\ReloadAction::class, $success], $this->describeAction($action), 'le geste passe');

	}

	/** @param list<array{0: float, 1: ?float}> $expected Le montant de chaque avoir et celui de sa facture, tous au client de l'abonnement */
	private function assertCreditNotes(Pass $ePass, array $expected): void {

		$rows = [];

		foreach($this->getCreditNotes($ePass) as $eSaleCredit) {

			$eInvoice = $eSaleCredit['invoice']->empty() ? new \selling\Invoice() : \selling\InvoiceLib::getById($eSaleCredit['invoice']['id']);

			$rows[] = [$eSaleCredit['priceIncludingVat'], $eInvoice->empty() ? NULL : $eInvoice['priceIncludingVat']];

			$this->assertTrue($eSaleCredit['customer']->is($ePass['customer']), 'l\'avoir est à son client');
			$this->assertTrue($eInvoice->empty() or $eInvoice['customer']->is($ePass['customer']), 'sa facture aussi');

		}

		$this->assertEquals($expected, $rows, 'les avoirs et leurs factures');

	}

	private function assertTerminated(Pass $ePass, string $status, array $deliveries): void {

		$ePassRead = PassLib::getById($ePass['id']);

		$this->assertEquals([$status, TRUE], [$ePassRead['status'], $ePassRead['canceledAt'] !== NULL], 'l\'abonnement est résilié');
		$this->assertEquals($deliveries, $this->countDeliveries($ePass), 'ses livraisons');

	}

	private function getCreditNotes(Pass $ePass): \Collection {

		return \selling\Sale::model()
			->select(['id', 'customer', 'priceIncludingVat', 'invoice'])
			->whereDuplicateOf($ePass['sale'])
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	// Les montants des factures d'acompte et de leurs avoirs
	private function getDeposits(Pass $ePass): array {

		return array_values(\selling\Invoice::model()
			->select(['id', 'priceIncludingVat'])
			->whereDepositSale($ePass['sale'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('priceIncludingVat'));

	}

	private function getSale(Pass $ePass): \selling\Sale {
		return \selling\SaleLib::getById($ePass['sale']['id']);
	}

	/** @return array<string, int> Le nombre de livraisons par état, dans l'ordre des livraisons */
	private function countDeliveries(Pass $ePass): array {
		return array_count_values($this->getDeliveries($ePass)->makeArray(fn(Delivery $e) => $e['status']));
	}

	private function createCustomerForeign(): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => \structure\StructureLib::getById(\structure\FixtureLib::F2),
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Lina',
			'lastName' => 'Roche',
			'email' => 'pass-credit-note-inactive-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return $eCustomer;

	}

}
?>

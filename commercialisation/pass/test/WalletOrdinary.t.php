<?php
namespace pass;

/**
 * La cagnotte ne règle pas un abonnement que son offre ne fait pas régler par elle (`PaymentLib::acceptWallet()`) : le
 * panneau des règlements de sa vente ne la propose pas, et l'étape `passOrdinary` de `\payment\Payment` refuse le
 * règlement qu'une requête forgée poserait, sur la vente, sa facture ou sa facture électronique, et celui qu'une ligne en
 * attente porterait déjà.
 *
 * Lancement : dev/test package=pass file=WalletOrdinary
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 */
class WalletOrdinaryTest extends WalletFixtureTest {

	public function testPanelHidesWallet(): void {

		$this->setClock(self::TODAY);

		$this->credit(25.0);

		$eMethodWallet = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::WALLET);
		$this->assertTrue(\payment\MethodLib::getForManualPayment($this->eStructure, $this->getCustomerWithWallet())->offsetExists($eMethodWallet['id']), 'témoin : la cagnotte du client est un moyen de la structure');

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL]));

		$cMethod = $this->getPanelMethods($ePass);

		$this->assertFalse($cMethod->offsetExists($eMethodWallet['id']), 'le panneau de la souscription ne propose pas la cagnotte');
		$this->assertTrue($cMethod->find(fn(\payment\Method $e) => $e['fqn'] === \payment\MethodLib::CASH)->notEmpty(), 'témoin : il propose les espèces');

		$this->assertFalse(PaymentLib::acceptWallet(\payment\PaymentTransactionLib::getPassSale($this->getSale($ePass))), 'offre réglée à la souscription : la cagnotte ne la règle pas');
		$this->assertTrue(PaymentLib::acceptWallet(\payment\PaymentTransactionLib::getPassSale($this->getSale($this->subscribeWallet($this->createWalletOffer())))), 'offre réglée par la cagnotte : elle la règle');
		$this->assertTrue(PaymentLib::acceptWallet(new \selling\Sale()), 'sans vente, la cagnotte n\'est pas concernée');
		$this->assertTrue(PaymentLib::acceptWallet(\selling\SaleLib::getById($this->createSale()['id'])), 'une vente sans abonnement n\'est pas concernée');

	}

	public function testForgedWalletPaymentRefused(): void {

		$this->setClock(self::TODAY);

		$this->credit(25.0);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL]));

		$this->assertTrue($this->post($this->getSale($ePass), \payment\MethodLib::WALLET)->has('Payment::method.passOrdinary'), 'un règlement par la cagnotte est refusé');
		$this->assertFalse($this->post($this->getSale($ePass), \payment\MethodLib::CASH)->has('Payment::method.passOrdinary'), 'témoin : un règlement en espèces passe l\'étape');

		$ePassWallet = $this->subscribeWallet($this->createWalletOffer());

		$this->assertFalse($this->post($this->getSale($ePassWallet), \payment\MethodLib::WALLET)->has('Payment::method.passOrdinary'), 'offre réglée par la cagnotte : l\'étape la laisse passer');

	}

	// La requête forgée sur le panneau de la facture de la souscription, puis sur sa facture électronique
	public function testForgedWalletPaymentOnInvoiceRefused(): void {

		$this->setClock(self::TODAY);

		$this->credit(25.0);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(self::TODAY)));

		$eInvoice = \selling\InvoiceLib::getById($this->getSale($ePass)['invoice']['id']);

		$this->assertTrue($eInvoice->notEmpty(), 'décor : la souscription réglée a sa facture');

		$this->assertTrue($this->post($eInvoice, \payment\MethodLib::WALLET)->has('Payment::method.passOrdinary'), 'facture : un règlement par la cagnotte est refusé');
		$this->assertFalse($this->post($eInvoice, \payment\MethodLib::CASH)->has('Payment::method.passOrdinary'), 'facture, témoin : un règlement en espèces passe l\'étape');

		$eInvoicing = $this->runOpen(fn() => $this->createInvoicing($eInvoice));

		$this->assertTrue($this->post($eInvoicing, \payment\MethodLib::WALLET)->has('Payment::method.passOrdinary'), 'facture électronique : un règlement par la cagnotte est refusé');
		$this->assertFalse($this->post($eInvoicing, \payment\MethodLib::CASH)->has('Payment::method.passOrdinary'), 'facture électronique, témoin : un règlement en espèces passe l\'étape');

	}

	// Une ligne en attente ne devient pas un règlement par la cagnotte, même quand elle la portait déjà
	public function testAwaitedPayment(): void {

		$this->setClock(self::TODAY);

		$this->credit(25.0);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL]));
		$eSale = $this->getSale($ePass);

		$ePaymentWallet = $this->createNotPaid($eSale, \payment\MethodLib::WALLET);
		$this->assertTrue($this->post($eSale, \payment\MethodLib::WALLET, $ePaymentWallet)->has('Payment::method.passOrdinary'), 'une ligne en attente par la cagnotte est refusée');
		$this->assertFalse($this->post($eSale, \payment\MethodLib::CASH, $ePaymentWallet)->has('Payment::method.passOrdinary'), 'témoin : la même, payée en espèces, passe l\'étape');

		$ePaymentCash = $this->createNotPaid($eSale, \payment\MethodLib::CASH);
		$this->assertTrue($this->post($eSale, \payment\MethodLib::WALLET, $ePaymentCash)->has('Payment::method.passOrdinary'), 'une ligne en attente en espèces ne passe pas à la cagnotte');

	}

	// Le client du décor, relu avec sa cagnotte ouverte par le crédit
	private function getCustomerWithWallet(): \selling\Customer {
		return \selling\CustomerLib::getById($this->getCustomer()['id']);
	}

	// Les moyens du panneau des règlements de la souscription, tel que la page le prépare
	private function getPanelMethods(Pass $ePass): \Collection {

		$data = new \stdClass();
		$data->e = \selling\SaleLib::getById($ePass['sale']['id'], \selling\Sale::getSelection() + [
			'cPayment' => \payment\PaymentTransactionLib::delegateBySale(),
		]);

		// La page lie l'action à sa propre classe, où `self` ne désigne plus PaymentPageLib
		$this->runOpen(function() use($data) {
			try {
				\payment\PaymentPageLib::updatePayment()->call(new class {}, $data);
			} catch(\ViewAction) {
			}
		});

		return $data->e['cPaymentMethod'];

	}

	// Une ligne en attente de la vente, par le moyen voulu
	private function createNotPaid(\selling\Sale $eSale, string $fqn): \payment\Payment {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, $fqn);

		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::SALE,
			'sale' => $eSale,
			'customer' => $eSale['customer'],
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'status' => \payment\Payment::NOT_PAID,
			'amountIncludingVat' => 5.0,
		]);

		// Sans `build()` : l'étape `passOrdinary`, que le cas éprouve, refuserait la cagnotte
		\payment\Payment::model()->insert($ePayment);

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	/**
	 * La facture électronique de la facture, comme la plateforme l'écrit à son premier envoi (`RefundCashedFixtureTest::send()`).
	 */
	private function createInvoicing(\selling\Invoice $eInvoice): \invoicing\Invoicing {

		$partnerId = 990000000 + mt_rand(1000, 9999999);

		// Sans build() : la facture électronique naît de la réponse de la plateforme, qu'aucun formulaire ne poste
		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => $partnerId,
			'partner' => 1,
			'direction' => \invoicing\Invoicing::OUT,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => $eInvoice['number'],
			'type' => 380,
			'date' => $eInvoice['date'],
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'seller' => new \thirdParty\ThirdParty(),
			'buyer' => new \thirdParty\ThirdParty(),
			'invoice' => $eInvoice,
			'priceExcludingVat' => $eInvoice['priceExcludingVat'],
			'priceIncludingVat' => $eInvoice['priceIncludingVat'],
			'netPriceIncludingVat' => $eInvoice['priceIncludingVat'],
			'hasVat' => $eInvoice['hasVat'],
			'vat' => $eInvoice['vat'],
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_RECEIVED,
			'createdAt' => \Clock::datetime(),
		]);

		\invoicing\InvoicingLib::create($eInvoicing);

		$eInvoicing['invoice'] = $eInvoice;

		return $eInvoicing;

	}

	// Le formulaire des règlements d'un élément de la souscription, posté avec un moyen choisi, sur une ligne neuve ou sur
	// un règlement déjà enregistré
	private function post(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, string $fqn, \payment\Payment $ePayment = new \payment\Payment()): \FailWatch {

		$e['cPayment'] = new \Collection();

		$fw = new \FailWatch();

		try {
			$this->runOpen(fn() => \payment\PaymentTransactionLib::prepare($e, [
				'id' => $e['id'],
				'payment' => [$ePayment->empty() ? '' : $ePayment['id'], ''],
				'method' => [\payment\MethodLib::getByFqn($this->eStructure, $fqn)['id']],
				'status' => [\payment\Payment::PAID],
				'amountIncludingVat' => [5.0],
				'paidAt' => [self::TODAY],
			]));
		} catch(\FailAction) {
		}

		return $fw;

	}

}
?>

<?php
namespace pass;

require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * L'avoir des livraisons annulées réduit ce que doit la finale : un lien créé avant lui, qui vit des jours dans une boite
 * e-mail, ferait payer ce que les avoirs couvrent. « Annuler la livraison » (`DeliveryLib::cancel()`) et « Résilier »
 * (`PassLib::cancel()`) retirent donc le lien de la finale qui demande plus que ce qui reste dû, comme un règlement noté
 * ensuite (`\payment\LinkLib::deleteOverpaidByElement()`), et laissent celui qui demande ce reste ou moins : le client a
 * encore à payer l'échéance qu'il règle. Sans finale, la vente se règle encore, et son lien suit la même règle ; facturée ou
 * annulée, « Résilier » le retire toujours. Un reste dû qui ne se lit pas laisse le lien, sans faire lever le geste déjà
 * validé.
 *
 * L'offre des cas : 30 € pour six livraisons à la demande, 5 € par livraison, en trois échéances de 10 €. Les 30 €
 * réglés d'un coup émettent la finale, puis une part en est reprise au client, ce qui laisse des échéances à régler.
 *
 * Le prestataire des liens est celui des tests (`payment\PartnerProviderFixture`), posé sous la valeur Stripe : il
 * retire un lien sans parler à personne, et la copie publique, qui ne déclare aucun prestataire, s'éprouve comme la
 * dev. Les requêtes HTTP restent verrouillées pendant les gestes qui annulent.
 *
 * Lancement : dev/test package=pass file=CancelFinalLink
 */
class CancelFinalLinkTest extends PassFixtureTest {

	public function setUp(): void {

		parent::setUp();

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();

		parent::tearDown();

	}

	// Le lien actif de la vente de la souscription, ou de sa finale quand `$eInvoice` est posée
	private function createLink(\selling\Sale $eSale, \selling\Invoice $eInvoice, float $amount): \payment\Link {

		$eLink = new \payment\Link([
			'source' => $eInvoice->empty() ? \payment\Link::SALE : \payment\Link::INVOICE,
			'invoice' => $eInvoice,
			'sale' => $eInvoice->empty() ? $eSale : new \selling\Sale(),
			'partner' => \payment\Link::STRIPE,
			'customer' => $eSale['customer'],
			'structure' => $eSale['structure'],
			'amountIncludingVat' => $amount,
			'paymentLinkId' => 'plink_zzCancelFinalLink_'.($eInvoice->empty() ? 'sale_'.$eSale['id'] : 'invoice_'.$eInvoice['id']),
			'validUntil' => date('Y-m-d', \Clock::shift('+ 5 days')),
			'status' => \payment\Link::ACTIVE,
		]);

		// Posé par le modèle : LinkLib::create() crée le lien chez Stripe, et refuse une finale déjà réglée, alors que
		// seul compte ici qu'un lien actif porte la finale au moment du geste
		\payment\Link::model()->insert($eLink);

		return $eLink;

	}

	private function getStatus(\payment\Link $eLink): string {

		return \payment\Link::model()
			->select('status')
			->whereId($eLink)
			->getValue('status');

	}

	// Le lien actif de la finale de l'abonnement
	private function createFinalLink(Pass $ePass, float $amount): \payment\Link {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		return $this->createLink($eSale, \selling\InvoiceLib::getById($eSale['invoice']['id']), $amount);

	}

	// En trois échéances, ses 30 € réglés d'un coup, ce qui émet la finale, puis `$withdrawn` repris au client
	private function subscribeFinal(float $withdrawn, \selling\Customer $eCustomer = new \selling\Customer()): Pass {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3], $eCustomer);

		$this->payByHand($ePass, 30.0);
		$this->assertDecorPresent(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->notEmpty(), 'la facture finale');

		$this->payByHand($ePass, -$withdrawn);

		return $ePass;

	}

	// Comme `CardDebitTest::payByHand()` : un règlement de plus sur la vente, ou sur sa finale une fois émise, ceux d'avant
	// gardés, sans passer par un écran, qui retirerait les liens
	private function payByHand(Pass $ePass, float $amount): void {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$eElement = $eSale['invoice']->empty() ? $eSale : \selling\InvoiceLib::getById($eSale['invoice']['id']);

		$ePayment = new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection($eElement, new \Collection([$ePayment])));

	}

	/**
	 * Un règlement de plus noté au panneau de la finale. Le panneau renvoie avec lui les règlements qu'il laisse modifier :
	 * une ligne absente serait supprimée.
	 */
	private function noteFinal(Pass $ePass, float $amount): void {

		$eInvoice = \selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id']);

		$input = ['id' => (string)$eInvoice['id'], 'payment' => [], 'method' => [], 'status' => [], 'amountIncludingVat' => [], 'paidAt' => []];

		foreach(\payment\PaymentTransactionLib::getAll($eInvoice)->find(fn(\payment\Payment $ePayment) => $ePayment->acceptUpdate()) as $ePayment) {
			$input['payment'][] = (string)$ePayment['id'];
			$input['method'][] = (string)$ePayment['method']['id'];
			$input['status'][] = $ePayment['status'];
			$input['amountIncludingVat'][] = (string)$ePayment['amountIncludingVat'];
			$input['paidAt'][] = $ePayment['paidAt'];
		}

		$input['payment'][] = '';
		$input['method'][] = (string)$this->getPaid(\Clock::date())['method'];
		$input['status'][] = \payment\Payment::PAID;
		$input['amountIncludingVat'][] = (string)$amount;
		$input['paidAt'][] = \Clock::date();

		// La ligne vide qui sert de gabarit au navigateur
		$input['payment'][] = '';

		$action = self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => $this->runPage('selling/invoice', 'doUpdatePaymentCollection', 'POST', $input)));

		$this->assertTrue($action instanceof \ReloadAction, 'le règlement se note sur la finale : '.json_encode($this->describeAction($action)));

	}

	private function getDelivery(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	// « Annuler la livraison », sans requête HTTP
	private function cancelDelivery(Pass $ePass, int $position): bool {

		$eDelivery = $this->getDelivery($ePass, $position);

		\util\CurlLib::setLocked(TRUE);

		try {
			return $this->runOpen(fn() => DeliveryLib::cancel($eDelivery));
		} finally {
			\util\CurlLib::setLocked(FALSE);
		}

	}

	// « Résilier » après la livraison `$position`, 0 sans livraison prise, sans requête HTTP
	private function cancelAfter(Pass $ePass, int $position): bool {

		$ePassCancel = new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => ($position > 0) ? $this->getDelivery($ePass, $position)['id'] : 0
		]);

		\util\CurlLib::setLocked(TRUE);

		try {
			return PassLib::cancel($ePassCancel);
		} finally {
			\util\CurlLib::setLocked(FALSE);
		}

	}

	/**
	 * Le geste `$cancel` annule une livraison et son avoir baisse la finale de 30 € à 25 €. Un lien de 10 €, une échéance
	 * entière, part quand il ne reste que 5 € à régler, et reste actif quand il en reste 15. Celui de la finale d'un autre
	 * abonné, plus cher que ce qu'elle doit, n'est pas touché.
	 */
	private function checkFinalLinks(\Closure $cancel): void {

		$eLinkOther = $this->createFinalLink($this->subscribeFinal(10.0, $this->getCustomerOther()), 30.0);

		foreach([
			[10.0, [[10.0, TRUE], [10.0, TRUE], [5.0, FALSE]], \payment\Link::INACTIVE],
			[20.0, [[10.0, TRUE], [10.0, FALSE], [5.0, FALSE]], \payment\Link::ACTIVE],
		] as [$withdrawn, $payments, $status]) {

			$ePass = $this->subscribeFinal($withdrawn);
			$eLink = $this->createFinalLink($ePass, 10.0);

			$this->assertTrue($cancel($ePass), 'témoin : le geste passe');
			$this->assertEquals($payments, $this->readPayments($ePass), 'témoin : les échéances ramenées à 25 €');

			$this->assertEquals(
				['finale' => $status, 'autre abonné' => \payment\Link::ACTIVE],
				['finale' => $this->getStatus($eLink), 'autre abonné' => $this->getStatus($eLinkOther)],
				$withdrawn.' € repris au client'
			);

		}

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused(), 'le geste ne demande au prestataire que le retrait du lien');

	}

	// Une livraison annulée retire le lien qui ferait payer sa part, et laisse celui d'une échéance encore due
	public function testDeliveryCanceled(): void {
		$this->checkFinalLinks(fn(Pass $ePass) => $this->cancelDelivery($ePass, 6));
	}

	// Une résiliation après la cinquième livraison, comme l'annulation de la sixième
	public function testCanceledAfterDelivery(): void {
		$this->checkFinalLinks(fn(Pass $ePass) => $this->cancelAfter($ePass, 5));
	}

	/**
	 * Le lien de la vente part à la résiliation même quand il demande moins que les 15 € qui restent dus : la vente facturée,
	 * l'échéance se règle sur la finale, dont le lien reste. La facturation retire déjà les liens de la vente
	 * (`\selling\InvoiceLib::fillFinalForCreate()`) : celui-ci est un lien créé pendant qu'elle s'écrivait.
	 */
	public function testCanceledRemovesSaleLink(): void {

		$ePass = $this->subscribeFinal(20.0);

		$eLinkSale = $this->createLink(\selling\SaleLib::getById($ePass['sale']['id']), new \selling\Invoice(), 10.0);
		$eLinkFinal = $this->createFinalLink($ePass, 10.0);

		$this->assertTrue($this->cancelAfter($ePass, 5), 'témoin : l\'abonnement est résilié après la livraison 5');

		$this->assertEquals(
			['finale' => \payment\Link::ACTIVE, 'vente' => \payment\Link::INACTIVE],
			['finale' => $this->getStatus($eLinkFinal), 'vente' => $this->getStatus($eLinkSale)],
			'le lien de la vente seul'
		);

	}

	/**
	 * Sans facture, rien de réglé, le client doit 25 € une fois la sixième livraison annulée : le lien de 30 € de la vente
	 * part, celui de l'échéance de 10 € reste. Résilié sans livraison prise, il ne doit plus rien, la vente est annulée et
	 * le lien part.
	 */
	public function testSaleLinkWithoutFinal(): void {

		foreach([
			'livraison annulée, un lien de 30 €' => [fn(Pass $ePass) => $this->cancelDelivery($ePass, 6), 30.0, \payment\Link::INACTIVE],
			'livraison annulée, un lien de 10 €' => [fn(Pass $ePass) => $this->cancelDelivery($ePass, 6), 10.0, \payment\Link::ACTIVE],
			'résilié après la cinquième, un lien de 30 €' => [fn(Pass $ePass) => $this->cancelAfter($ePass, 5), 30.0, \payment\Link::INACTIVE],
			'résilié après la cinquième, un lien de 10 €' => [fn(Pass $ePass) => $this->cancelAfter($ePass, 5), 10.0, \payment\Link::ACTIVE],
			'résilié sans livraison prise, un lien de 10 €' => [fn(Pass $ePass) => $this->cancelAfter($ePass, 0), 10.0, \payment\Link::INACTIVE],
		] as $case => [$cancel, $amount, $status]) {

			$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3]);
			$eLink = $this->createLink(\selling\SaleLib::getById($ePass['sale']['id']), new \selling\Invoice(), $amount);

			$this->assertTrue($cancel($ePass), 'témoin : le geste passe');
			$this->assertTrue(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->empty(), 'témoin : aucune facture');
			$this->assertEquals($status, $this->getStatus($eLink), $case);

		}

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused(), 'le geste ne demande au prestataire que le retrait du lien');

	}

	/**
	 * La dernière livraison annulée résilie l'abonnement, qui ne doit plus rien : le lien des 15 € qu'il devait encore part
	 * avec elle.
	 */
	public function testLastDeliveryCanceled(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 2]), ['startAt' => NULL, 'payments' => 2]);

		$this->payByHand($ePass, 30.0);
		$this->payByHand($ePass, -30.0);

		$this->assertTrue($this->cancelDelivery($ePass, 2), 'décor : la seconde livraison annulée');

		$eLink = $this->createFinalLink($ePass, 15.0);

		$this->assertEquals([[15.0, FALSE]], $this->readPayments($ePass), 'témoin : 15 € à régler');

		$this->assertTrue($this->cancelDelivery($ePass, 1), 'témoin : la première s\'annule');
		$this->assertEquals(Pass::CANCELED, PassLib::getById($ePass['id'])['status'], 'témoin : l\'abonnement est résilié');

		$this->assertEquals(\payment\Link::INACTIVE, $this->getStatus($eLink), 'plus rien n\'est dû, le lien est retiré');

	}

	/**
	 * Une livraison faite ne s'annule pas, et le refus ne touche à aucun lien, même à celui de 20 € qui demande plus que les
	 * 10 € qui restent dus. La livraison suivante, qui s'annule, le retire.
	 */
	public function testRefusedKeepsLink(): void {

		$ePass = $this->subscribeFinal(10.0);
		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePass, 1)), 'décor : livraison faite');

		$eLink = $this->createFinalLink($ePass, 20.0);

		$this->assertFalse($this->cancelDelivery($ePass, 1), 'une livraison faite ne s\'annule pas');
		$this->assertEquals(\payment\Link::ACTIVE, $this->getStatus($eLink), 'le refus laisse le lien');

		$this->assertTrue($this->cancelDelivery($ePass, 2), 'témoin : une livraison à faire s\'annule');
		$this->assertEquals(\payment\Link::INACTIVE, $this->getStatus($eLink), 'témoin : son annulation retire le lien');

	}

	/**
	 * Le retrait se juge après le commit du geste. Une lecture qui échoue alors ne fait pas lever ce geste, déjà validé :
	 * le lien reste, et le journal des erreurs nomme la facture. L'abonnement effacé, le reste dû ne se lit plus.
	 */
	public function testUnreadKeepsLink(): void {

		$ePass = $this->subscribeFinal(20.0);
		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];
		$eLink = $this->createFinalLink($ePass, 30.0);

		// Écrit sans Lib : seul compte que la lecture lève
		Pass::model()->delete($ePass);

		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings): bool {

			if($level === E_USER_WARNING) {
				$warnings[] = $message;
			}

			return TRUE;

		});

		try {

			\payment\LinkLib::deleteOverpaidByElement($eInvoice);

		} finally {
			restore_error_handler();
		}

		$this->assertEquals([1, TRUE], [count($warnings), str_starts_with($warnings[0] ?? '', 'Payment links of invoice #'.$eInvoice['id'].' ')], 'une erreur au journal, qui nomme la facture : '.implode(' · ', $warnings));
		$this->assertEquals(\payment\Link::ACTIVE, $this->getStatus($eLink), 'le lien reste actif');

	}

	/**
	 * Un règlement noté au panneau de la finale compare le lien de 5 € au reste de la fiche, 25 € après l'avoir d'une
	 * livraison, et non au prix de 30 € que porte la facture : réglé, l'abonnement n'a plus de lien. Celui qui doit encore
	 * 5 € garde le sien.
	 */
	public function testPaidAfterCredit(): void {

		foreach([
			'soldé' => [10.0, 5.0, [[10.0, TRUE], [10.0, TRUE], [5.0, TRUE]], \payment\Link::INACTIVE],
			'5 € encore dus' => [20.0, 10.0, [[10.0, TRUE], [10.0, TRUE], [5.0, FALSE]], \payment\Link::ACTIVE],
		] as $case => [$withdrawn, $amount, $payments, $status]) {

			$ePass = $this->subscribeFinal($withdrawn);
			$this->assertTrue($this->cancelDelivery($ePass, 6), $case.' : décor, la livraison annulée');

			// Le panneau attend la finale générée, que la passe des factures n'a pas prise ici
			self::setGenerated(\selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id'], \selling\Invoice::getSelection()));

			$eLink = $this->createFinalLink($ePass, 5.0);

			$this->noteFinal($ePass, $amount);

			$this->assertEquals($payments, $this->readPayments($ePass), $case.' : témoin, les échéances');
			$this->assertEquals($status, $this->getStatus($eLink), $case);

		}

	}

	/**
	 * Réglé en une fois, la finale émise au règlement, deux livraisons faites. Résilié après la deuxième ou la cinquième,
	 * l'abonnement fait l'avoir des suivantes et ne doit plus rien : la résiliation retire le lien de la finale, comme celui
	 * de la vente.
	 */
	public function testCancelRemovesFinalLinks(): void {

		foreach([2, 5] as $end) {

			$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

			foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= 2) as $eDelivery) {
				$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
			}

			$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

			if($this->assertDecorPresent($eSale['invoice']->notEmpty(), 'la finale émise au règlement') === FALSE) {
				return;
			}

			$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

			$eLinkInvoice = $this->createLink($eSale, $eInvoice, 30.0);
			$eLinkSale = $this->createLink($eSale, new \selling\Invoice(), 30.0);

			\util\CurlLib::setLocked(TRUE);

			try {

				$canceled = PassLib::cancel(new Pass([
					'id' => $ePass['id'],
					'canceledReason' => 'Déménagement',
					'cancelEnd' => DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['position'] === $end)->first()['id']
				]));

			} finally {
				\util\CurlLib::setLocked(FALSE);
			}

			$this->assertTrue($canceled, 'témoin : l\'abonnement est résilié après la livraison '.$end);

			$this->assertEquals(
				['finale' => \payment\Link::INACTIVE, 'vente' => \payment\Link::INACTIVE],
				['finale' => $this->getStatus($eLinkInvoice), 'vente' => $this->getStatus($eLinkSale)],
				'résilié après la livraison '.$end
			);

		}

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused(), 'la résiliation ne demande au prestataire que le retrait des liens');

	}

}
?>

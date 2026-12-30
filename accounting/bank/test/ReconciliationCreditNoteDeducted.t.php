<?php
namespace bank;

/**
 * L'avoir des livraisons annulées d'un abonnement, déduit de ce que doit la souscription
 * (`\pass\PaymentLib::getCreditNotesDeducted()`), ne rend pas d'argent au client : la banque ne le propose pour aucune
 * opération (`\payment\OnlineRefundLib::excludeDeducted()`), ni par montant, ni par client, ni en déduction d'un virement
 * reçu, ni en suggestion, ni depuis sa facture électronique, et l'enregistrement d'une page ouverte avant la déduction est
 * refusé. L'avoir que le trop-perçu rembourse, témoin de chaque cas, reste proposé et se rapproche.
 *
 * Une structure qui a quand même rendu l'argent saisit le remboursement sur l'avoir : le virement se rapproche alors de ce
 * règlement, chemin que le retrait ne ferme pas.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison ; deux faites, l'avoir des quatre autres est de 20 €.
 *
 * Lancement : dev/test package=bank file=ReconciliationCreditNoteDeducted
 */
class ReconciliationCreditNoteDeductedTest extends \pass\PassFixtureTest {

	const CREDIT = 20.0;

	/** Un virement sortant du montant de l'avoir. */
	public function testByAmount(): void {

		$eInvoiceDeducted = $this->createCreditNote(deducted: TRUE);
		$eInvoiceRefund = $this->createCreditNote(deducted: FALSE);

		$cElement = ReconciliationLib::getElementsByAmount($this->build(Cashflow::DEBIT, self::CREDIT), 0.0);

		$this->assertTrue($this->has($cElement, $eInvoiceRefund), 'témoin : l\'avoir que le trop-perçu rembourse est proposé');
		$this->assertFalse($this->has($cElement, $eInvoiceDeducted), 'l\'avoir déduit n\'est pas proposé');

	}

	/** Le client de l'avoir choisi dans le panneau, pour un virement sortant puis pour un virement reçu. */
	public function testByCustomer(): void {

		foreach([TRUE, FALSE] as $deducted) {

			$eInvoice = $this->createCreditNote($deducted);

			$this->assertEquals($deducted === FALSE, $this->has($this->getByCustomer($eInvoice), $eInvoice), 'virement sortant, '.$this->getLabel($deducted));
			$this->assertEquals($deducted === FALSE, $this->has($this->getCompensation($eInvoice), $eInvoice), 'déduction d\'un virement reçu, '.$this->getLabel($deducted));

		}

	}

	/** De même par leur facture électronique, qui est proposée à la place de leur facture. */
	public function testInvoicing(): void {

		$cElement = new \Collection();

		foreach([TRUE, FALSE] as $deducted) {

			$eInvoice = $this->createCreditNote($deducted);
			$eInvoicing = $this->createInvoicing($eInvoice);

			$cElement[] = $eInvoicing;

			$this->assertEquals($deducted === FALSE, $this->has($this->getByCustomer($eInvoice), $eInvoicing), 'virement sortant, '.$this->getLabel($deducted));
			$this->assertEquals($deducted === FALSE, $this->has($this->getCompensation($eInvoice), $eInvoicing), 'déduction d\'un virement reçu, '.$this->getLabel($deducted));

		}

		$cElementByAmount = ReconciliationLib::getElementsByAmount($this->build(Cashflow::DEBIT, self::CREDIT), 0.0);

		$this->assertEquals([FALSE, TRUE], [$this->has($cElementByAmount, $cElement[0]), $this->has($cElementByAmount, $cElement[1])], 'par montant, seule celle de l\'avoir à rembourser est proposée');

	}

	/** La fiche de la facture électronique liste les opérations qui peuvent la régler. */
	public function testCashflowsOfInvoicing(): void {

		foreach([TRUE, FALSE] as $deducted) {

			$eInvoicing = $this->createInvoicing($this->createCreditNote($deducted));
			$eCashflow = $this->createDebit($eInvoicing['number']);

			$cCashflow = ReconciliationLib::getCashflowsForInvoicing($eInvoicing, \proof\ProofLib::getSearch($eInvoicing['number']), 0.0);

			$this->assertEquals($deducted === FALSE, $this->has($cCashflow, $eCashflow), $this->getLabel($deducted));

		}

		// Remboursé en partie quand même : l'opération de ce règlement est proposée, le reste de l'avoir étant encore déduit
		$eInvoicing = $this->createInvoicing($this->createCreditNote(deducted: TRUE));

		$this->refund($eInvoicing, self::CREDIT / 2);

		$eInvoicing = \invoicing\InvoicingLib::getById($eInvoicing['id']);
		$eCashflow = $this->createDebit($eInvoicing['number'], self::CREDIT / 2);

		$this->assertTrue(\payment\OnlineRefundLib::excludeDeducted(new \Collection([$eInvoicing]))->empty(), 'décor : avoir encore déduit');
		$this->assertTrue($this->has(ReconciliationLib::getCashflowsForInvoicing($eInvoicing, \proof\ProofLib::getSearch($eInvoicing['number']), 0.0), $eCashflow), 'remboursé en partie');

	}

	/** Un avoir livré sans facture se rapproche par sa vente. */
	public function testSale(): void {

		foreach([TRUE, FALSE] as $deducted) {

			$eSale = $this->removeInvoice($this->createCreditNote($deducted));

			$this->assertEquals($deducted === FALSE, $this->has(ReconciliationLib::getElementsByAmount($this->build(Cashflow::DEBIT, self::CREDIT), 0.0), $eSale), 'par montant, '.$this->getLabel($deducted));
			$this->assertEquals($deducted === FALSE, $this->has($this->getByCustomer($eSale), $eSale), 'par client, '.$this->getLabel($deducted));
			$this->assertEquals($deducted, $this->isRefused($this->createDebit(), Reconciliation::SALE, $eSale), 'enregistrement, '.$this->getLabel($deducted));

		}

	}

	/** Les suggestions calculées depuis l'opération importée, puis depuis la pièce. */
	public function testSuggestions(): void {

		foreach([TRUE, FALSE] as $deducted) {

			$eInvoice = $this->createCreditNote($deducted);
			$eCashflow = $this->createDebit($eInvoice['number']);

			\preaccounting\SuggestionLib::calculateForCashflow($this->eStructure, $eCashflow, force: TRUE);
			$this->assertEquals($deducted === FALSE, $this->hasSuggestion($eCashflow, $eInvoice), 'facture, depuis l\'opération, '.$this->getLabel($deducted));

			\preaccounting\SuggestionLib::deleteBy(new Cashflow(), $eInvoice);

			\preaccounting\SuggestionLib::calculateForElement($this->eStructure, \selling\InvoiceLib::getById($eInvoice['id']));
			$this->assertEquals($deducted === FALSE, $this->hasSuggestion($eCashflow, $eInvoice), 'facture, depuis la pièce, '.$this->getLabel($deducted));

			\preaccounting\SuggestionLib::deleteBy(new Cashflow(), $eInvoice);

			$eInvoicing = $this->createInvoicing($eInvoice);

			\preaccounting\SuggestionLib::calculateForCashflow($this->eStructure, $eCashflow, force: TRUE);
			$this->assertEquals($deducted === FALSE, $this->hasSuggestion($eCashflow, $eInvoicing), 'facture électronique, depuis l\'opération, '.$this->getLabel($deducted));

			\preaccounting\SuggestionLib::deleteBy(new Cashflow(), $eInvoicing);

			\preaccounting\SuggestionLib::calculateForElement($this->eStructure, $eInvoicing);
			$this->assertEquals($deducted === FALSE, $this->hasSuggestion($eCashflow, $eInvoicing), 'facture électronique, depuis la pièce, '.$this->getLabel($deducted));

		}

	}

	/** Une suggestion née avant la déduction, acceptée depuis la page restée ouverte. */
	public function testSuggestionAccepted(): void {

		foreach([TRUE, FALSE] as $deducted) {

			$eInvoice = $this->createCreditNote($deducted);

			$eSuggestion = new \preaccounting\Suggestion([
				'invoice' => $eInvoice,
				'invoicing' => new \invoicing\Invoicing(),
				'cashflow' => $this->createDebit($eInvoice['number']),
				'reason' => new \Set(\preaccounting\Suggestion::REFERENCE),
				'weight' => 200,
				'paymentMethod' => BankFixtureTest::createTransferMethod($this->eStructure),
				'payment' => new \payment\Payment(),
				'confidence' => 3,
				'source' => \preaccounting\Suggestion::INVOICE,
			]);

			$eReconciliation = ReconciliationLib::createForSuggestion($eSuggestion);

			$this->assertEquals($deducted === FALSE, $eReconciliation->notEmpty(), $this->getLabel($deducted));
			$this->assertEquals($deducted ? 0 : 1, $this->countPaid($eInvoice), 'règlements, '.$this->getLabel($deducted));

		}

	}

	/** L'enregistrement d'une page ouverte avant la déduction : rien ne s'écrit, l'opération reste à rapprocher. */
	public function testCreate(): void {

		foreach([TRUE, FALSE] as $deducted) {

			$eInvoice = $this->createCreditNote($deducted);
			$eCashflow = $this->createDebit();

			$this->assertEquals($deducted, $this->isRefused($eCashflow, Reconciliation::INVOICE, $eInvoice), 'facture, '.$this->getLabel($deducted));
			$this->assertEquals($deducted ? 0 : 1, $this->countPaid($eInvoice), 'règlements, '.$this->getLabel($deducted));
			$this->assertEquals($deducted, CashflowLib::getById($eCashflow['id'])->acceptReconciliate(), 'opération à rapprocher, '.$this->getLabel($deducted));

			$eInvoicing = $this->createInvoicing($this->createCreditNote($deducted));

			$this->assertEquals($deducted, $this->isRefused($this->createDebit(), Reconciliation::INVOICING, $eInvoicing), 'facture électronique, '.$this->getLabel($deducted));

		}

	}

	/**
	 * L'argent rendu quand même, en entier ou en partie : saisi sur l'avoir déduit, le remboursement est proposé comme
	 * règlement et se rapproche. En partie, le reste de l'avoir est encore déduit de ce que doit l'abonnement.
	 */
	public function testRealRefundIsReconciledByItsPayment(): void {

		foreach(['en entier' => self::CREDIT, 'en partie' => self::CREDIT / 2] as $label => $amount) {

			$eInvoice = $this->createCreditNote(deducted: TRUE);

			$this->refund($eInvoice, $amount);

			$eCashflow = $this->createDebit($eInvoice['number'], $amount);
			$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

			$this->assertEquals($amount < self::CREDIT, \payment\OnlineRefundLib::excludeDeducted(new \Collection([$eInvoice]))->empty(), 'décor : avoir encore déduit, remboursé '.$label);

			$isPaymentOfInvoice = fn(\Element $eElement) => ($eElement instanceof \payment\Payment and $eElement['invoice']->is($eInvoice));

			$this->assertEquals(1, ReconciliationLib::getElementsByAmount($this->build(Cashflow::DEBIT, $amount), 0.0)->find($isPaymentOfInvoice)->count(), 'proposé par montant, '.$label);
			$this->assertEquals(1, $this->getByCustomer($eInvoice, $amount)->find($isPaymentOfInvoice)->count(), 'proposé par client, '.$label);

			\preaccounting\SuggestionLib::deleteBy(new Cashflow(), $eInvoice);
			\preaccounting\SuggestionLib::calculateForElement($this->eStructure, $eInvoice);
			$this->assertTrue($this->hasSuggestion($eCashflow, $eInvoice), 'suggéré, '.$label);

			$this->assertFalse($this->isRefused($eCashflow, Reconciliation::INVOICE, \selling\InvoiceLib::getById($eInvoice['id']), $amount), 'rapproché, '.$label);
			$this->assertEquals(1, $this->countPaid($eInvoice), 'le remboursement n\'est compté qu\'une fois, '.$label);

		}

	}

	/**
	 * La facture de l'avoir de quatre livraisons. Déduit : la première de trois échéances réglée, le dû revient aux 10 €
	 * réglés. À rembourser : l'abonnement réglé en une fois, 20 € reviennent au client.
	 */
	private function createCreditNote(bool $deducted): \selling\Invoice {

		$ePass = $this->subscribe(
			$this->createOffer(['type' => \pass\Offer::COUNT, 'deliveries' => 6]),
			['startAt' => NULL] + ($deducted ? ['payments' => 3] : []) + $this->getPaid(\Clock::date())
		);

		foreach($this->getDeliveries($ePass)->find(fn(\pass\Delivery $e) => $e['position'] <= 2) as $eDelivery) {
			$this->assertTrue(\pass\DeliveryLib::done($eDelivery), 'décor : livraison faite');
		}

		$cDeliveryDone = \pass\DeliveryLib::getByPass($ePass)->find(fn(\pass\Delivery $e) => $e['status'] === \pass\Delivery::DONE);

		$this->assertTrue(\pass\PassLib::cancel(new \pass\Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $cDeliveryDone->last()['id'],
		])), 'décor : abonnement résilié');

		$eSaleCredit = \selling\Sale::model()
			->select(['id', 'duplicateOf', 'pass', 'invoice'])
			->whereDuplicateOf($ePass['sale'])
			->get();

		$this->assertEquals($deducted, \pass\PaymentLib::getCreditNotesDeducted(new \Collection([$eSaleCredit]))->offsetExists($eSaleCredit['id']), 'décor : l\'avoir est '.($deducted ? 'déduit' : 'à rembourser'));

		$eInvoice = \selling\InvoiceLib::getById($eSaleCredit['invoice']['id']);

		// Le rapprochement ne propose qu'une facture générée, ce que fait la passe des factures sans que le PDF compte ici
		if($eInvoice['status'] !== \selling\Invoice::GENERATED) {
			self::setGenerated($eInvoice);
		}

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals(-1 * self::CREDIT, $eInvoice['netPriceIncludingVat'], 'décor : l\'avoir est de 20 €');

		return $eInvoice;

	}

	/** Le remboursement que la structure saisit sur l'avoir, porté par la facture électronique une fois qu'il est transmis. */
	private function refund(\selling\Invoice|\invoicing\Invoicing $eElement, float $amount): void {

		\payment\PaymentTransactionLib::addCollection($eElement, new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => BankFixtureTest::createTransferMethod($this->eStructure),
			'amountIncludingVat' => -1 * $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		])]));

	}

	private function createInvoicing(\selling\Invoice $eInvoice): \invoicing\Invoicing {

		// Sans build() : la facture électronique naît de la réponse de la plateforme, que le décor remplace ici
		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => 990000000 + mt_rand(1000, 9999999),
			'partner' => 1,
			'direction' => \invoicing\Invoicing::OUT,
			'processingRule' => \invoicing\InvoicingSetting::PROCESSING_RULE_B2B,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => $eInvoice['number'],
			'type' => 381,
			'date' => $eInvoice['date'],
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'visible' => TRUE,
			'seller' => new \thirdParty\ThirdParty(),
			'buyer' => new \thirdParty\ThirdParty(),
			'invoice' => $eInvoice,
			'priceExcludingVat' => $eInvoice['priceExcludingVat'],
			'priceIncludingVat' => $eInvoice['priceIncludingVat'],
			'netPriceIncludingVat' => $eInvoice['priceIncludingVat'],
			'amountDueForPayment' => $eInvoice['priceIncludingVat'],
			'hasVat' => $eInvoice['hasVat'],
			'vat' => $eInvoice['vat'],
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_RECEIVED,
			'createdAt' => \Clock::datetime(),
		]);

		\invoicing\InvoicingLib::create($eInvoicing);

		// Sans build() : la plateforme pose le lien à l'envoi, aucun formulaire
		\selling\Invoice::model()->update($eInvoice, ['invoicing' => $eInvoicing]);

		return \invoicing\InvoicingLib::getById($eInvoicing['id']);

	}

	/** Sans build() : l'avoir d'un abonnement naît avec sa facture, que le décor retire pour ne garder que la vente. */
	private function removeInvoice(\selling\Invoice $eInvoice): \selling\Sale {

		$eSale = \selling\Sale::model()
			->select('id')
			->whereInvoice($eInvoice)
			->get();

		\selling\Sale::model()->update($eSale, ['invoice' => NULL]);

		return \selling\SaleLib::getById($eSale['id']);

	}

	private function getLabel(bool $deducted): string {
		return $deducted ? 'avoir déduit' : 'témoin, avoir à rembourser';
	}

	private function createDebit(string $memo = '', float $amount = self::CREDIT): Cashflow {

		$eCashflow = CashflowLib::getById(\cash\RegisterFixtureTest::createCashflow(Cashflow::DEBIT, -1 * $amount, 'VIREMENT '.$memo)['id']);

		\proof\CashflowLib::fillCommission(new \Collection([$eCashflow]));

		return $eCashflow;

	}

	/** Le rapprochement que le panneau prépare sur une opération que rien n'a encore rapprochée. */
	private function build(string $type, float $amount): Reconciliation {

		return new Reconciliation([
			'cashflow' => new Cashflow([
				'type' => $type,
				'date' => \Clock::date(),
				'amount' => ($type === Cashflow::DEBIT) ? -1 * $amount : $amount,
				'cReconciliation' => new \Collection(),
				'cOperationCashflow' => new \Collection(),
				'eProofCommission' => new \proof\Proof(),
			]),
			'amount' => $amount,
		]);

	}

	private function getByCustomer(\selling\Sale|\selling\Invoice $eElement, float $amount = self::CREDIT): \Collection {
		return ReconciliationLib::getElementsForReconciliation(\selling\CustomerLib::getById($eElement['customer']['id']), new \thirdParty\ThirdParty(), $this->build(Cashflow::DEBIT, $amount));
	}

	private function getCompensation(\selling\Sale|\selling\Invoice $eElement): \Collection {
		return ReconciliationLib::getCreditNoteCollectionForReconciliation(\selling\CustomerLib::getById($eElement['customer']['id']), new \thirdParty\ThirdParty(), $this->build(Cashflow::CREDIT, 50.0));
	}

	private function has(\Collection $cElement, \Element $eElement): bool {
		return $cElement->contains(fn(\Element $eElementListed) => ($eElementListed::class === $eElement::class and $eElementListed->is($eElement)));
	}

	private function hasSuggestion(Cashflow $eCashflow, \selling\Invoice|\invoicing\Invoicing $eElement): bool {

		return \preaccounting\Suggestion::model()
			->whereCashflow($eCashflow)
			->whereInvoice($eElement, if: $eElement instanceof \selling\Invoice)
			->whereInvoicing($eElement, if: $eElement instanceof \invoicing\Invoicing)
			->whereStatus(\preaccounting\Suggestion::WAITING)
			->exists();

	}

	private function isRefused(Cashflow $eCashflow, string $source, \selling\Sale|\selling\Invoice|\invoicing\Invoicing $eElement, float $amount = self::CREDIT): bool {

		try {

			ReconciliationLib::create(new Reconciliation([
				'cashflow' => $eCashflow,
				'source' => $source,
				$source => $eElement,
				'paymentMethod' => BankFixtureTest::createTransferMethod($this->eStructure),
				'amount' => -1 * $amount,
			]));

		} catch(\NotExpectedAction) {
			return TRUE;
		}

		return FALSE;

	}

	private function countPaid(\selling\Invoice $eInvoice): int {

		return \payment\Payment::model()
			->whereStructure($this->eStructure)
			->whereInvoice($eInvoice)
			->whereStatus(\payment\Payment::PAID)
			->count();

	}

}
?>

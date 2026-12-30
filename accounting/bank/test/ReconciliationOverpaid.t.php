<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le trop-perçu au rapprochement bancaire (chantier stripe, lot trop-percu-rapprochement, arbitré le 11/12/2026).
 *
 * Un virement qui dépasse le reste d'une vente ou d'une facture de moins que le seuil d'écart de la structure la règle
 * en entier : le règlement prend le montant du virement, la pièce passe en trop-perçu et sa fiche propose d'en choisir
 * l'issue (`ReconciliationLib::acceptOverpaid()`). Au-delà du seuil, avec une commission, sur une opération déjà
 * entamée ou une pièce déjà réglée, le règlement s'arrête au reste comme avant.
 *
 * Un virement sortant rend le trop-perçu d'une pièce dont la structure a choisi « Rembourser le client » : la pièce est
 * proposée au débit, le rapprochement crée le règlement négatif, jamais au-delà de ce qui reste à rendre, et un
 * encaissement ne la reçoit jamais.
 *
 * Le remboursement que la structure a déjà noté sur la fiche, issue choisie ou non, se rapproche du virement sortant
 * sans en créer un second : le règlement d'une vente ou d'une facture dit seul le sens de l'argent.
 *
 * Lancement : dev/test package=bank file=ReconciliationOverpaid
 */
class ReconciliationOverpaidTest extends ReconciliationFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	const GAP_MAX = 3.0;

	/** Le reste de la vente, et le virement qui le dépasse de 2,50 €, les montants de la planche. */
	const LEFT = 28.20;
	const TRANSFER = 30.70;
	const OVERPAID = 2.50;

	/** La vente rendue en partie : 30,00 réglée 32,70, la structure ayant choisi de rendre les 2,70. */
	const REFUND_PRICE = 30.00;
	const REFUND_PAID = 32.70;
	const REFUND = 2.70;

	public function setUp(): void {

		parent::setUp();

		$this->setReconciliationGapMax(self::GAP_MAX);

	}

	/** Le panneau ouvert sur l'opération, comme la page : la commission lue, ce qui manque à l'opération. */
	private function buildPanel(Cashflow $eCashflow): Reconciliation {

		\proof\CashflowLib::fillCommission(new \Collection([$eCashflow]));

		return new Reconciliation([
			'cashflow' => $eCashflow,
			'amount' => abs($eCashflow->getReconciliationMissing()),
			'source' => Reconciliation::SALE,
		]);

	}

	/** La ligne de la pièce dans le panneau par montant, avec ce que la page y pose, vide si elle n'y est pas. */
	private function findByAmount(Cashflow $eCashflow, \selling\Sale|\selling\Invoice $eDocument): \Element {

		$eReconciliation = $this->buildPanel($eCashflow);

		$cElement = ReconciliationLib::getElementsByAmount($eReconciliation, self::GAP_MAX);
		ReconciliationLib::fillGap($cElement, $eReconciliation, self::GAP_MAX);
		ReconciliationLib::fillOverpaid($cElement, $eReconciliation['cashflow']);

		return $cElement->find(fn($eElement) => ($eElement::class === $eDocument::class and $eElement->is($eDocument)), limit: 1, default: new \selling\Sale());

	}

	/** La ligne de la pièce dans le panneau du client, avec ce que la page y pose, vide si elle n'y est pas. */
	private function findByCustomer(Cashflow $eCashflow, \selling\Sale|\selling\Invoice $eDocument): \Element {

		$eReconciliation = $this->buildPanel($eCashflow);

		$cElement = ReconciliationLib::getCollectionForReconciliation(\selling\CustomerLib::getById($eDocument['customer']['id']), new \thirdParty\ThirdParty(), $eReconciliation);
		ReconciliationLib::fillOverpaid($cElement, $eReconciliation['cashflow']);

		return $cElement->find(fn($eElement) => ($eElement::class === $eDocument::class and $eElement->is($eDocument)), limit: 1, default: new \selling\Sale());

	}

	/**
	 * Le rapprochement tel que le panneau le poste sur une pièce sans règlement, rendu par son `FailWatch`, et écrit
	 * quand il passe.
	 */
	private function reconcile(Cashflow $eCashflow, \selling\Sale|\selling\Invoice|\invoicing\Invoicing $eDocument, float $amount, array $others = []): \FailWatch {

		$fw = new \FailWatch();

		$source = match($eDocument::class) {
			\selling\Sale::class => Reconciliation::SALE,
			\selling\Invoice::class => Reconciliation::INVOICE,
			\invoicing\Invoicing::class => Reconciliation::INVOICING,
		};

		$eReconciliation = new Reconciliation(['source' => $source]);

		$eReconciliation->build(ReconciliationLib::getPropertiesCreate(), [
			'source' => $source,
			'cashflow' => $eCashflow['id'],
			$source => $eDocument['id'],
			'paymentMethod' => $this->getMethod()['id'],
			'amount' => $amount,
			'others' => $others,
		]);

		if($fw->ok()) {
			ReconciliationLib::create($eReconciliation);
		}

		return $fw;

	}

	/** Le rapprochement d'un règlement déjà noté, tel que le panneau le poste, rendu par son `FailWatch`, et écrit quand il passe. */
	private function reconcilePayment(Cashflow $eCashflow, \payment\Payment $ePayment, array $others = [], ?float $amount = NULL): \FailWatch {

		$fw = new \FailWatch();

		$eReconciliation = new Reconciliation(['source' => $ePayment['source'], 'payment' => new \payment\Payment()]);

		$eReconciliation->build(ReconciliationLib::getPropertiesCreate(), [
			'source' => $ePayment['source'],
			'cashflow' => $eCashflow['id'],
			'payment' => $ePayment['id'],
			'paymentMethod' => $ePayment['method']['id'],
			'amount' => $amount ?? abs($ePayment['amountIncludingVat']),
			'others' => $others,
		]);

		if($fw->ok()) {
			ReconciliationLib::create($eReconciliation);
		}

		return $fw;

	}

	/** Le règlement que la structure note sur la fiche, par virement, sans opération bancaire. */
	private function note(\Element $eDocument, float $amount): \payment\Payment {

		\payment\PaymentTransactionLib::createForTransaction($eDocument, new \payment\Payment([
			'method' => $this->getMethod(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]));

		return \payment\PaymentTransactionLib::getAll($eDocument)->find(fn($ePayment) => ($ePayment['amountIncludingVat'] === $amount and $ePayment['cashflow']->empty()), limit: 1, default: new \payment\Payment());

	}

	/** Les règlements que le panneau par montant propose face à l'opération. */
	private function getPaymentsByAmount(Cashflow $eCashflow): array {
		return ReconciliationLib::getElementsByAmount($this->buildPanel($eCashflow), self::GAP_MAX)
			->find(fn($eElement) => $eElement instanceof \payment\Payment)
			->getIds();
	}

	/**
	 * La proposition que le produit calcule pour l'opération face à la facture, acceptée comme depuis la page, et ce qu'il en
	 * rend.
	 *
	 * @param $meanwhile Ce qu'une autre personne fait entre l'affichage de la proposition et son acceptation
	 */
	private function acceptSuggestion(Cashflow $eCashflow, \selling\Invoice $eInvoice, ?\Closure $meanwhile = NULL): bool {

		\preaccounting\SuggestionLib::calculateForCashflow($this->eStructure, $eCashflow, force: TRUE);

		$eSuggestion = \preaccounting\Suggestion::model()
			->select(\preaccounting\Suggestion::getSelection())
			->whereCashflow($eCashflow)
			->whereInvoice($eInvoice)
			->get();

		if($this->assertDecorPresent($eSuggestion->notEmpty(), 'la facture est proposée face à l\'opération') === FALSE) {
			return FALSE;
		}

		if($meanwhile !== NULL) {
			$meanwhile();
		}

		return \preaccounting\SuggestionLib::reconciliate($eSuggestion);

	}

	/** Une facture générée de ce montant, réglée `$paid` par virement rapproché. */
	private function createPaidInvoice(float $amount, float $paid): \selling\Invoice {

		$eInvoice = $this->createSellingInvoice($amount);

		\selling\Invoice::model()
			->whereId($eInvoice['id'])
			->update(['status' => \selling\Invoice::GENERATED]);

		$ePayment = $this->note(\selling\InvoiceLib::getById($eInvoice['id']), $paid);

		$this->assertDecorPresent($this->reconcilePayment($this->createBankCashflow(Cashflow::CREDIT, $paid, 'Virement de la facture'), $ePayment)->ok(), 'la facture est réglée par virement');

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	private function getSale(\selling\Sale $eSale): \selling\Sale {
		return \selling\SaleLib::getById($eSale['id']);
	}

	/** Une vente de 30,00 réglée 32,70 par virement rapproché, dont la structure a choisi de rendre les 2,70. */
	private function createRefundSale(): \selling\Sale {

		$eSale = $this->createSaleForExport(self::REFUND_PRICE, \Clock::date());
		$ePayment = $this->getPaymentForReconciliation($eSale);

		ReconciliationLib::create(new Reconciliation([
			'cashflow' => $this->createBankCashflow(Cashflow::CREDIT, self::REFUND_PAID, 'Virement trop payé'),
			'source' => Reconciliation::SALE,
			'payment' => $ePayment,
			'sale' => $eSale,
			'amount' => self::REFUND_PAID,
		]));

		// Le règlement naît au prix et n'est porté au trop-perçu qu'une fois rapproché, comme au décor de OverpaidChoice
		$ePayment = $this->getPaymentForReconciliation($eSale);
		$ePayment['amountIncludingVat'] = self::REFUND_PAID;

		\payment\PaymentLib::update($ePayment, ['amountIncludingVat']);

		$eSale = $this->getSale($eSale);

		\payment\OverpaidLib::update($eSale, \selling\Sale::REFUND);

		return $this->getSale($eSale);

	}

	/** Le cas de la planche : le virement de 30,70 règle en entier la vente dont il reste 28,20. */
	public function testTransferSettlesTheSaleInFull(): void {

		$eSale = $this->createSaleForExport(self::LEFT, \Clock::date(), withPayment: FALSE);
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::TRANSFER, 'Virement de la planche');

		$eLine = $this->findByAmount($eCashflow, $eSale);

		if($this->assertDecorPresent($eLine->notEmpty(), 'la vente de 28,20 est proposée face au virement de 30,70') === FALSE) {
			return;
		}

		$this->assertTrue($eLine['reconciliationOverpaid'], 'la ligne dit que le virement la règle en entier');
		$this->assertEquals(self::OVERPAID, $eLine['gap'], 'l\'annotation lit les 2,50 de trop');
		$this->assertTrue($this->findByCustomer($eCashflow, $eSale)['reconciliationOverpaid'] ?? FALSE, 'comme dans le panneau du client');

		$fw = $this->reconcile($eCashflow, $eSale, self::TRANSFER);

		$this->assertTrue($fw->ok(), 'le rapprochement de tout le virement est accepté : '.json_encode($fw->get()));
		$this->assertEquals([self::TRANSFER], $this->getPaymentAmounts($eCashflow), 'le règlement prend le montant du virement');
		$this->assertEquals(0.0, $this->getMissing($eCashflow), 'l\'opération est soldée');

		$eSale = $this->getSale($eSale);

		$this->assertEquals(\selling\Sale::OVERPAID, $eSale['paymentStatus'], 'la vente passe en trop-perçu');
		$this->assertEquals(self::OVERPAID, $eSale->getOverpaid(), 'de 2,50');
		$this->assertTrue($eSale->acceptOverpaid(), 'sa fiche propose de traiter les 2,50');

		\payment\OverpaidLib::update($eSale, \selling\Sale::TIP);

		// Ce que la comptabilité en écrit, avec et sans choix, est éprouvé par payment OverpaidChoice
		$this->assertEquals(\selling\Sale::TIP, $this->getSale($eSale)['overpaidAllocation'], 'le choix s\'écrit sur la vente rapprochée');

	}

	/** Une facture se règle en entier de la même façon. */
	public function testTransferSettlesTheInvoiceInFull(): void {

		$eInvoice = $this->createSellingInvoice(self::LEFT);

		\selling\Invoice::model()
			->whereId($eInvoice['id'])
			->update(['status' => \selling\Invoice::GENERATED]);

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::TRANSFER, 'Virement de la facture');

		$this->assertTrue($this->findByAmount($eCashflow, $eInvoice)['reconciliationOverpaid'] ?? FALSE, 'la facture est proposée, réglée en entier');

		$fw = $this->reconcile($eCashflow, $eInvoice, self::TRANSFER);

		$this->assertTrue($fw->ok(), 'le rapprochement est accepté : '.json_encode($fw->get()));

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals(\selling\Invoice::OVERPAID, $eInvoice['paymentStatus'], 'la facture passe en trop-perçu');
		$this->assertTrue($eInvoice->acceptOverpaid(), 'sa fiche propose de traiter les 2,50');

	}

	/** Entre le reste et le virement, le montant ne solde ni la pièce ni l'opération : refusé. Le reste seul passe, comme avant. */
	public function testAmountBetweenLeftAndTransferIsRefused(): void {

		$eSale = $this->createSaleForExport(self::LEFT, \Clock::date(), withPayment: FALSE);
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::TRANSFER, 'Virement entre deux');

		$fw = $this->reconcile($eCashflow, $eSale, 29.00);

		$this->assertTrue($fw->has('Reconciliation::amount.overpaid'), 'un montant entre le reste et le virement est refusé, par son propre message');

		$fw = $this->reconcile($eCashflow, $eSale, self::LEFT);

		$this->assertTrue($fw->ok(), 'le reste seul se rapproche');
		$this->assertEquals(round(self::TRANSFER - self::LEFT, 2), $this->getMissing($eCashflow), 'et laisse l\'écart sur l\'opération');
		$this->assertEquals(\selling\Sale::PAID, $this->getSale($eSale)['paymentStatus'], 'la vente est payée, sans trop-perçu');

	}

	/** Au-delà du seuil, la vente ne se règle pas au-delà de son reste. */
	public function testBeyondTheGapIsBoundedToTheLeft(): void {

		$eSale = $this->createSaleForExport(20.00, \Clock::date(), withPayment: FALSE);
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::TRANSFER, 'Virement trop gros');

		$this->assertFalse(ReconciliationLib::acceptOverpaid($this->buildPanel($eCashflow)['cashflow'], $eSale), '10,70 de trop dépassent le seuil de 3,00');
		$this->assertFalse($this->findByCustomer($eCashflow, $eSale)['reconciliationOverpaid'] ?? TRUE, 'la ligne du client ne le propose pas');

		$this->assertTrue($this->reconcile($eCashflow, $eSale, self::TRANSFER)->has('Reconciliation::amount.tooHigh'), 'le rapprochement de tout le virement est refusé');

	}

	/** Une commission, une opération déjà entamée ou une vente déjà réglée gardent l'écart sur l'opération. */
	public function testOtherCasesKeepTheGap(): void {

		$eSale = $this->createSaleForExport(self::LEFT, \Clock::date(), withPayment: FALSE);

		$eCashflowCommission = $this->buildCashflow(Cashflow::CREDIT, self::TRANSFER);
		$eCashflowCommission['eProofCommission'] = new \proof\Proof(['amount' => 1.00]);

		$this->assertFalse(ReconciliationLib::acceptOverpaid($eCashflowCommission, $eSale), 'pas avec une commission retenue sur le virement');

		// Une opération de 60,70 dont un premier rapprochement a pris 30,00 : il lui reste 30,70
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 60.70, 'Virement de deux ventes');

		$this->assertTrue($this->reconcile($eCashflow, $this->createSaleForExport(30.00, \Clock::date(), withPayment: FALSE), 30.00)->ok(), 'la première vente se rapproche');

		$eCashflow = CashflowLib::getById($eCashflow['id']);

		$this->assertEquals(self::TRANSFER, round(abs($eCashflow->getReconciliationMissing()), 2), 'il reste 30,70 à l\'opération');
		$this->assertFalse(ReconciliationLib::acceptOverpaid($this->buildPanel($eCashflow)['cashflow'], $eSale), 'pas sur une opération déjà entamée');

		$eSalePaid = $this->createSaleForExport(self::LEFT, \Clock::date());

		$this->assertFalse($eSalePaid->acceptReconciliateOverpaid(), 'pas sur une vente qui porte déjà un règlement payé');

		$eCashflowAlone = $this->buildCashflow(Cashflow::CREDIT, self::TRANSFER);

		$this->assertTrue(ReconciliationLib::acceptOverpaid($eCashflowAlone, $eSale), 'témoin : la même vente sur un virement seul');

	}

	/** Le virement sortant qui rend la somme choisie : proposé par montant et par client, et il crée le règlement négatif. */
	public function testRefundSaleIsReconciledOnTheDebit(): void {

		$eSale = $this->createRefundSale();

		if($this->assertDecorPresent($eSale['overpaidAllocation'] === \selling\Sale::REFUND, 'la vente porte le choix « Rembourser le client »') === FALSE) {
			return;
		}

		$this->assertEquals(self::REFUND, \payment\OverpaidLib::getRefundLeft($eSale), 'il reste 2,70 à rendre');
		$this->assertFalse($eSale->acceptReconciliate(), 'la vente trop payée reste refusée à tout encaissement');

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::REFUND, 'Remboursement du client');

		$eLine = $this->findByAmount($eCashflow, $eSale);

		$this->assertTrue($eLine->notEmpty(), 'la vente est proposée face au débit de 2,70');
		$this->assertEquals(self::REFUND, $eLine['reconciliationRefundLeft'] ?? 0.0, 'la ligne lit le reste à rendre');
		$this->assertEquals(self::REFUND, Reconciliation::getDocumentAmountLeft($eSale), 'ce qui reste à rapprocher est le reste à rendre');
		$this->assertTrue($this->findByCustomer($eCashflow, $eSale)->notEmpty(), 'et dans le panneau du client, son règlement déjà rapproché');

		$this->assertTrue($this->findByAmount($this->createBankCashflow(Cashflow::DEBIT, -2.00, 'Remboursement partiel'), $eSale)->notEmpty(), 'un débit de 2,00 la propose, il en restera 0,70 à rendre');
		$this->assertTrue($this->findByAmount($this->createBankCashflow(Cashflow::DEBIT, -3.00, 'Remboursement trop gros'), $eSale)->empty(), 'un débit plus gros que le reste à rendre ne la propose pas');

		$fw = $this->reconcile($eCashflow, $eSale, self::REFUND);

		$this->assertTrue($fw->ok(), 'le rapprochement du débit est accepté : '.json_encode($fw->get()));
		$this->assertEquals([-self::REFUND], $this->getPaymentAmounts($eCashflow), 'il crée le règlement négatif de 2,70');
		$this->assertEquals(0.0, $this->getMissing($eCashflow), 'l\'opération est soldée');

		$eSale = $this->getSale($eSale);

		$this->assertEquals(0.0, \payment\OverpaidLib::getRefundLeft($eSale), 'plus rien à rendre');
		$this->assertEquals(self::REFUND, \payment\OverpaidLib::getRefundedFromAllocation($eSale), 'le récapitulatif lit les 2,70 rendus, « Rendu au client »');
		$this->assertFalse(\payment\OverpaidLib::isUndone($eSale), 'le choix tient');
		$this->assertFalse($eSale->acceptReconciliateRefund(), 'la vente n\'est plus proposée au débit');

	}

	/**
	 * Un encaissement ne reçoit jamais une vente qui attend un remboursement : le virement n'est pas un remboursement,
	 * et l'écriture valide `acceptReconciliate()`, qui refuse une vente trop payée (`ReconciliationLib::create()`).
	 */
	public function testCreditRefusesTheRefundSale(): void {

		$eSale = $this->createRefundSale();

		$eReconciliation = $this->buildPanel($this->createBankCashflow(Cashflow::CREDIT, self::REFUND, 'Virement reçu du même montant'));

		$this->assertFalse($eReconciliation->isRefund($eSale), 'un encaissement ne rend rien au client');
		$this->assertFalse($eSale->acceptReconciliate(), 'et l\'écriture refuse la vente trop payée');
		$this->assertEquals(0.0, $this->findByCustomer($eReconciliation['cashflow'], $eSale)['reconciliationRefundLeft'] ?? 0.0, 'la ligne du client ne dit rien à rembourser');

	}

	/** Le débit ne rend pas plus que le reste à rendre, à l'enregistrement comme à l'écriture. */
	public function testRefundBeyondTheLeftIsRefused(): void {

		$eSale = $this->createRefundSale();

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -5.00, 'Remboursement de 5,00');

		$this->assertTrue($this->reconcile($eCashflow, $eSale, 5.00)->has('Reconciliation::amount.refund'), 'l\'enregistrement refuse plus que les 2,70 à rendre');

		$isRefused = FALSE;

		try {
			ReconciliationLib::create(new Reconciliation([
				'cashflow' => $eCashflow,
				'source' => Reconciliation::SALE,
				'sale' => $eSale,
				'paymentMethod' => $this->getMethod(),
				'amount' => -3.00,
			]));
		} catch(\NotExpectedAction $e) {
			// L'action ne garde pas son texte dans `getMessage()` : la garde se reconnaît à la méthode qui l'a levée
			$isRefused = ($e->getTrace()[0]['function'] === 'lockRefund');
		}

		$this->assertTrue($isRefused, 'l\'écriture relit le reste à rendre et refuse 3,00 (`lockRefund()`)');
		$this->assertEquals([], $this->getPaymentAmounts($eCashflow), 'rien n\'est écrit');

	}

	/**
	 * Le règlement positif d'origine, encore en attente de son mouvement, n'est jamais repris par le débit, même du
	 * montant exact.
	 */
	public function testPendingPositivePaymentIsNotTaken(): void {

		$eSale = $this->createSaleForExport(self::REFUND_PRICE, \Clock::date());

		\payment\PaymentTransactionLib::createForTransaction($this->getSale($eSale), new \payment\Payment([
			'method' => $this->getMethod(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => self::REFUND,
			'paidAt' => \Clock::date(),
		]));

		$eSale = $this->getSale($eSale);

		if($this->assertDecorPresent($eSale['paymentStatus'] === \selling\Sale::OVERPAID, 'la vente est réglée 32,70 en deux règlements en attente') === FALSE) {
			return;
		}

		\payment\OverpaidLib::update($eSale, \selling\Sale::REFUND);

		$eSale = $this->getSale($eSale);
		$ePaymentPending = \payment\PaymentTransactionLib::getAll($eSale)->find(fn($ePayment) => $ePayment['amountIncludingVat'] === self::REFUND, limit: 1);

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::REFUND, 'Remboursement du même montant');

		$this->assertTrue($this->reconcile($eCashflow, $eSale, self::REFUND)->ok(), 'le débit se rapproche');
		$this->assertEquals([-self::REFUND], $this->getPaymentAmounts($eCashflow), 'il crée son règlement négatif');
		$this->assertTrue(\payment\PaymentLib::getById($ePaymentPending['id'])['cashflow']->empty(), 'le règlement positif reste en attente de son mouvement');

	}

	/**
	 * La fiche laisse noter le remboursement avant de le retrouver en banque : le virement sortant se rapproche alors du
	 * règlement noté, que le panneau propose, et n'en crée pas un second.
	 */
	public function testNotedRefundIsReconciledOnTheDebit(): void {

		$eSale = $this->createRefundSale();
		$ePayment = $this->note($eSale, -self::REFUND);

		if($this->assertDecorPresent($ePayment->notEmpty(), 'le remboursement de 2,70 est noté sur la vente') === FALSE) {
			return;
		}

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::REFUND, 'Remboursement noté avant la banque');

		$this->assertTrue(in_array($ePayment['id'], $this->getPaymentsByAmount($eCashflow), TRUE), 'le panneau propose le règlement noté');

		$fw = $this->reconcilePayment($eCashflow, $ePayment);

		$this->assertTrue($fw->ok(), 'et l\'enregistrement l\'accepte : '.json_encode($fw->get()));
		$this->assertEquals([-self::REFUND], $this->getPaymentAmounts($eCashflow), 'l\'opération porte le règlement de -2,70');
		$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->is($eCashflow), 'c\'est celui qui était noté');
		$this->assertEquals(2, \payment\PaymentTransactionLib::getAll($eSale)->count(), 'aucun autre règlement n\'est créé');
		$this->assertEquals(0.0, $this->getMissing($eCashflow), 'l\'opération est soldée');

		$eSale = $this->getSale($eSale);

		$this->assertEquals(self::REFUND_PRICE, $eSale['paymentAmount'], 'la vente a reçu son prix');
		$this->assertEquals(self::REFUND, \payment\OverpaidLib::getRefundedFromAllocation($eSale), 'le récapitulatif lit les 2,70 rendus une seule fois');
		$this->assertFalse(\payment\OverpaidLib::isUndone($eSale), 'le choix tient');

	}

	/** Le même règlement noté sans rien choisir sur la fiche se rapproche aussi, comme celui d'une facture. */
	public function testNotedRefundIsReconciledWithoutAChoice(): void {

		$eSale = $this->createSaleForExport(self::REFUND_PAID, \Clock::date());
		$ePayment = $this->note($this->getSale($eSale), -self::REFUND);

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::REFUND, 'Remboursement sans choix');

		$fw = $this->reconcilePayment($eCashflow, $ePayment);

		$this->assertTrue($fw->ok(), 'le remboursement d\'une vente se rapproche : '.json_encode($fw->get()));
		$this->assertEquals([-self::REFUND], $this->getPaymentAmounts($eCashflow), 'avec le règlement noté');

		$eInvoice = $this->createSellingInvoice(self::REFUND_PAID);
		$ePayment = $this->note($eInvoice, self::REFUND_PAID);
		$ePayment = $this->note(\selling\InvoiceLib::getById($eInvoice['id']), -self::REFUND);

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::REFUND, 'Remboursement d\'une facture');

		$fw = $this->reconcilePayment($eCashflow, $ePayment);

		$this->assertTrue($fw->ok(), 'celui d\'une facture aussi : '.json_encode($fw->get()));
		$this->assertEquals([-self::REFUND], $this->getPaymentAmounts($eCashflow), 'avec le règlement noté sur la facture');

	}

	/** Le sens reste gardé : un remboursement noté ne prend pas un encaissement, un encaissement noté ne prend pas un débit. */
	public function testNotedPaymentKeepsItsDirection(): void {

		$eSale = $this->createSaleForExport(self::REFUND_PAID, \Clock::date());
		$ePaymentIn = $this->getPaymentForReconciliation($eSale);
		$ePaymentOut = $this->note($this->getSale($eSale), -self::REFUND);

		$eCashflowIn = $this->createBankCashflow(Cashflow::CREDIT, self::REFUND, 'Virement reçu de 2,70');
		$eCashflowOut = $this->createBankCashflow(Cashflow::DEBIT, -self::REFUND_PAID, 'Virement émis de 32,70');

		$this->assertTrue($this->reconcilePayment($eCashflowIn, $ePaymentOut)->has('Reconciliation::payment.reconcilable'), 'le remboursement noté est refusé sur un encaissement');
		$this->assertTrue($this->reconcilePayment($eCashflowOut, $ePaymentIn)->has('Reconciliation::payment.reconcilable'), 'l\'encaissement noté est refusé sur un débit');
		$this->assertEquals([[], []], [$this->getPaymentAmounts($eCashflowIn), $this->getPaymentAmounts($eCashflowOut)], 'rien n\'est écrit');

		$this->assertTrue($this->reconcilePayment($this->createBankCashflow(Cashflow::CREDIT, self::REFUND_PAID, 'Virement reçu de 32,70'), $ePaymentIn)->ok(), 'témoin : l\'encaissement noté se rapproche de son virement');

	}

	/**
	 * Le client repaie ce qui lui a été rendu : le virement reçu, du montant exact du remboursement noté, crée son
	 * règlement et ne prend pas le remboursement, que la pièce soit choisie au panneau ou proposée d'avance.
	 */
	public function testIncomingTransferDoesNotTakeTheNotedRefund(): void {

		$eSale = $this->createSaleForExport(40.00, \Clock::date());

		$this->assertDecorPresent($this->reconcilePayment($this->createBankCashflow(Cashflow::CREDIT, 40.00, 'Virement de la vente'), $this->getPaymentForReconciliation($eSale))->ok(), 'la vente est réglée par virement');

		$ePayment = $this->note($this->getSale($eSale), -15.00);
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 15.00, 'La vente est repayée');

		$this->assertTrue($this->reconcile($eCashflow, $this->getSale($eSale), 15.00)->ok(), 'le virement reçu se rapproche de la vente');
		$this->assertEquals([15.00], $this->getPaymentAmounts($eCashflow), 'avec un règlement reçu');
		$this->assertEquals(40.00, $this->getSale($eSale)['paymentAmount'], 'la vente est de nouveau payée');
		$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->empty(), 'le remboursement attend son virement');

		foreach(['panneau', 'proposition'] as $way) {

			$eInvoice = $this->createPaidInvoice(40.00, 40.00);
			$ePayment = $this->note($eInvoice, -15.00);
			$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);
			$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 15.00, 'VIR '.$eInvoice['number']);

			$isReconciliated = match($way) {
				'panneau' => $this->reconcile($eCashflow, $eInvoice, 15.00)->ok(),
				'proposition' => $this->acceptSuggestion($eCashflow, $eInvoice),
			};

			$this->assertTrue($isReconciliated, $way.' : le virement reçu se rapproche de la facture');
			$this->assertEquals([15.00], $this->getPaymentAmounts($eCashflow), $way.' : avec un règlement reçu');
			$this->assertEquals(40.00, \selling\InvoiceLib::getById($eInvoice['id'])['paymentAmount'], $way.' : la facture est de nouveau payée');
			$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->empty(), $way.' : le remboursement attend son virement');

		}

	}

	/** Un encaissement et un remboursement notés, encore libres tous les deux : le virement reçu ne règle pas la vente au-delà de son prix. */
	public function testFreeRefundDoesNotAddToAFreePayment(): void {

		$eSale = $this->createSaleForExport(40.00, \Clock::date());

		$this->note($this->getSale($eSale), -15.00);

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 55.00, 'Virement de 55,00');

		$this->assertTrue($this->reconcile($eCashflow, $this->getSale($eSale), 55.00)->has('Reconciliation::amount.tooHigh'), '55,00 dépassent la vente de 40,00');
		$this->assertEquals([], $this->getPaymentAmounts($eCashflow), 'rien n\'est écrit');

		$this->assertTrue($this->reconcile($eCashflow, $this->getSale($eSale), 40.00)->ok(), 'témoin : le même virement règle les 40,00');

	}

	/** Une pièce qui a déjà reçu ce qu'elle doit ne prend pas un virement de plus, qu'un remboursement y soit noté ou non. */
	public function testSettledDocumentTakesNoMoreMoney(): void {

		$isRefused = function(\selling\Sale|\selling\Invoice $eDocument, float $amount): bool {

			$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, $amount, 'Virement de plus');

			return (
				$this->reconcile($eCashflow, $eDocument, $amount)->has('Reconciliation::amount.tooHigh') and
				$this->getPaymentAmounts($eCashflow) === []
			);

		};

		// Réglée 50,00 pour 40,00, dont 10,00 rendus
		$eInvoice = $this->createPaidInvoice(40.00, 50.00);
		$this->note($eInvoice, -10.00);

		$this->assertTrue($isRefused(\selling\InvoiceLib::getById($eInvoice['id']), 10.00), 'les 10,00 rendus ne se redemandent pas');

		// Une facture payée dont le montant reçu n'a jamais été calculé, comme il en reste en production. Écrit par le modèle :
		// aucun geste du produit ne vide cette colonne sur une pièce payée
		$eInvoice = $this->createPaidInvoice(40.00, 40.00);
		\selling\Invoice::model()->whereId($eInvoice['id'])->update(['paymentAmount' => NULL]);

		$this->assertTrue($isRefused(\selling\InvoiceLib::getById($eInvoice['id']), 40.00), 'les 40,00 déjà reçus comptent sans ce montant');

		// Rendue en entier : elle attend de nouveau son prix, et pas plus
		$eInvoice = $this->createPaidInvoice(40.00, 40.00);
		$this->note($eInvoice, -40.00);
		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$this->assertTrue($isRefused($eInvoice, 44.00), '44,00 dépassent les 40,00 attendus');

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 40.00, 'Repayée');

		$this->assertTrue($this->reconcile($eCashflow, $eInvoice, 40.00)->ok(), 'les 40,00 se rapprochent');
		$this->assertEquals([40.00], $this->getPaymentAmounts($eCashflow), 'avec un règlement reçu');

	}

	/** Au panneau, un remboursement noté sur une facture électronique réglée ne la rouvre pas à un virement de son sens. */
	public function testNotedRefundDoesNotReopenAnInvoicing(): void {

		foreach([\invoicing\Invoicing::OUT => Cashflow::CREDIT, \invoicing\Invoicing::IN => Cashflow::DEBIT] as $direction => $type) {

			$sign = ($type === Cashflow::CREDIT) ? 1 : -1;
			$eInvoicing = $this->createInvoicing($direction, 380, 40.00);

			$this->assertDecorPresent($this->reconcilePayment($this->createBankCashflow($type, $sign * 40.00, 'Règlement de la facture'), $this->note($eInvoicing, 40.00))->ok(), $direction.' : la facture est réglée');

			$this->note(\invoicing\InvoicingLib::getById($eInvoicing['id']), -15.00);
			$eCashflow = $this->createBankCashflow($type, $sign * 15.00, 'Virement du sens de la facture');

			$fw = $this->reconcile($eCashflow, $eInvoicing, 15.00);

			$this->assertTrue($fw->has('Reconciliation::amount.tooHigh'), $direction.' : les 15,00 sont refusés, '.json_encode($fw->get()));

		}

	}

	/**
	 * Le règlement déjà noté sur une facture électronique est repris par le virement de son sens, qui sort de la banque pour
	 * un achat alors que le règlement est positif.
	 */
	public function testNotedPaymentOfAnInvoicingIsTaken(): void {

		foreach([\invoicing\Invoicing::OUT => Cashflow::CREDIT, \invoicing\Invoicing::IN => Cashflow::DEBIT] as $direction => $type) {

			$eInvoicing = $this->createInvoicing($direction, 380, 40.00);
			$ePayment = $this->note($eInvoicing, 40.00);
			$eCashflow = $this->createBankCashflow($type, (($type === Cashflow::CREDIT) ? 1 : -1) * 40.00, 'Règlement de la facture');

			$fw = $this->reconcile($eCashflow, \invoicing\InvoicingLib::getById($eInvoicing['id']), 40.00);

			$this->assertTrue($fw->ok(), $direction.' : le virement se rapproche de la facture, '.json_encode($fw->get()));
			$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->is($eCashflow), $direction.' : avec le règlement noté');
			$this->assertEquals([40.00], $this->getPaymentAmounts($eCashflow), $direction.' : sans second règlement');

		}

	}

	/** Une facture rendue en deux fois : la proposition de la première part s'accepte alors que la facture reste trop payée. */
	public function testNotedPartOfAnInvoiceIsReconciledFromItsSuggestion(): void {

		// Avec le choix de rendre le trop-perçu, puis sans aucun choix
		foreach([\selling\Sale::REFUND, NULL] as $allocation) {

			$label = $allocation ?? 'aucun choix';
			$eInvoice = $this->createPaidInvoice(self::REFUND_PRICE, 50.00);

			if($allocation !== NULL) {
				\payment\OverpaidLib::update($eInvoice, $allocation);
			}

			$ePayment = $this->note(\selling\InvoiceLib::getById($eInvoice['id']), -12.00);
			$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

			if($this->assertDecorPresent($eInvoice['paymentStatus'] === \selling\Invoice::OVERPAID, $label.' : la facture reste trop payée de 8,00') === FALSE) {
				return;
			}

			$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -12.00, 'VIR '.$eInvoice['number']);

			$this->assertTrue($this->acceptSuggestion($eCashflow, $eInvoice), $label.' : la proposition est acceptée');
			$this->assertEquals([-12.00], $this->getPaymentAmounts($eCashflow), $label.' : pour les 12,00 notés');
			$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->is($eCashflow), $label.' : avec le règlement noté');
			$this->assertEquals(8.00, \selling\InvoiceLib::getById($eInvoice['id'])->getOverpaid(), $label.' : il reste 8,00 de trop');

		}

		// Annulée, ou remplacée par une facture électronique, après l'affichage de sa proposition : elle n'en rapproche plus aucun
		// règlement. Par le modèle, parce que les gestes du produit retirent aussi la proposition et le cas ne jugerait plus la facture
		$eInvoicing = $this->createInvoicing(\invoicing\Invoicing::OUT, 380, self::REFUND_PRICE);

		foreach([
			'annulée' => ['status' => \selling\Invoice::CANCELED],
			'devenue électronique' => ['invoicing' => $eInvoicing],
		] as $label => $values) {

			$eInvoice = $this->createPaidInvoice(self::REFUND_PRICE, 50.00);
			$ePayment = $this->note($eInvoice, -12.00);
			$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);
			$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -12.00, 'VIR '.$eInvoice['number']);

			$this->assertFalse($this->acceptSuggestion($eCashflow, $eInvoice, fn() => \selling\Invoice::model()->whereId($eInvoice['id'])->update($values)), 'la facture '.$label.' est refusée');
			$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->empty(), $label.' : son règlement noté reste libre');

		}

	}

	/**
	 * Rendu en deux fois, dont la première notée : le reste à rendre ne compte plus le règlement noté, qui ne doit donc pas
	 * se mesurer à lui.
	 */
	public function testNotedPartOfTheRefundIsReconciled(): void {

		$eSale = $this->createRefundSale();
		$ePayment = $this->note($eSale, -2.00);

		$eSale = $this->getSale($eSale);

		if($this->assertDecorPresent(\payment\OverpaidLib::getRefundLeft($eSale) === 0.7, 'il reste 0,70 à rendre après les 2,00 notés') === FALSE) {
			return;
		}

		$eCashflowOver = $this->createBankCashflow(Cashflow::DEBIT, -2.50, 'Virement plus gros que la part notée');

		$this->assertTrue($this->reconcilePayment($eCashflowOver, $ePayment, amount: 2.50)->has('Reconciliation::amount.tooHigh'), 'la part notée ne rend pas plus que ses 2,00');

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -2.00, 'Première part rendue');
		$fw = $this->reconcilePayment($eCashflow, $ePayment);

		$this->assertTrue($fw->ok(), 'la part notée se rapproche : '.json_encode($fw->get()));
		$this->assertEquals([-2.00], $this->getPaymentAmounts($eCashflow), 'pour ses 2,00');

		$eCashflowLeft = $this->createBankCashflow(Cashflow::DEBIT, -0.70, 'Seconde part rendue');

		$this->assertTrue($this->reconcile($eCashflowLeft, $this->getSale($eSale), 0.70)->ok(), 'le reste se rapproche de la vente');
		$this->assertEquals([-0.70], $this->getPaymentAmounts($eCashflowLeft), 'et crée son règlement');
		$this->assertEquals(0.0, \payment\OverpaidLib::getRefundLeft($this->getSale($eSale)), 'tout est rendu');

	}

	/** Les deux virements arrivent dans l'autre ordre : celui du reste ne prend pas le règlement noté, qui a un autre montant. */
	public function testTheLeftRefundDoesNotTakeTheNotedOne(): void {

		$eSale = $this->createRefundSale();
		$ePayment = $this->note($eSale, -2.00);

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -0.70, 'Reste rendu en premier');

		$this->assertTrue($this->findByAmount($eCashflow, $eSale)->notEmpty(), 'le panneau propose la vente, dont 0,70 restent à rendre');

		$cElement = ReconciliationLib::getElementsByAmount($this->buildPanel($eCashflow), self::GAP_MAX);
		$this->assertTrue(ReconciliationLib::getElementChecked($cElement, new \payment\Payment(), FALSE)->empty(), 'et ne coche pas d\'office le règlement de 2,00');

		$fw = $this->reconcile($eCashflow, $this->getSale($eSale), 0.70);

		$this->assertTrue($fw->ok(), 'le reste se rapproche de la vente : '.json_encode($fw->get()));
		$this->assertEquals([-0.70], $this->getPaymentAmounts($eCashflow), 'avec son propre règlement');
		$this->assertEquals(0.0, $this->getMissing($eCashflow), 'l\'opération est soldée');
		$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->empty(), 'les 2,00 notés attendent leur virement');

		$eCashflowNoted = $this->createBankCashflow(Cashflow::DEBIT, -2.00, 'Part notée rendue ensuite');

		$this->assertTrue($this->findByAmount($eCashflowNoted, $eSale)->empty(), 'le règlement du montant exact remplace la vente');
		$this->assertTrue($this->reconcilePayment($eCashflowNoted, $ePayment)->ok(), 'et s\'y rapprochent');
		$this->assertEquals(0.0, \payment\OverpaidLib::getRefundLeft($this->getSale($eSale)), 'tout est rendu');

	}

	/** L'annulation rend l'opération à la banque et laisse sur la vente le remboursement que la structure a noté. */
	public function testCancelKeepsTheNotedRefund(): void {

		$eSale = $this->createRefundSale();
		$ePayment = $this->note($eSale, -self::REFUND);

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::REFUND, 'Rapprochement annulé');

		if($this->assertDecorPresent($this->reconcilePayment($eCashflow, $ePayment)->ok(), 'le remboursement noté est rapproché') === FALSE) {
			return;
		}

		ReconciliationLib::deleteByCashflow(new \Collection([$eCashflow]));

		$ePayment = \payment\PaymentLib::getById($ePayment['id']);

		$this->assertEquals(-self::REFUND, $ePayment['amountIncludingVat'] ?? NULL, 'le règlement noté reste');
		$this->assertTrue($ePayment['cashflow']->empty(), 'sans opération bancaire');
		$this->assertEquals(-self::REFUND, $this->getMissing($eCashflow), 'l\'opération est de nouveau à rapprocher');
		$this->assertEquals(self::REFUND_PRICE, $this->getSale($eSale)['paymentAmount'], 'la vente garde son compte');

	}

	/** Un seul virement qui rend deux ventes, leurs remboursements notés, dont une à qui il reste 0,70 à rendre. */
	public function testNotedRefundsShareOneDebit(): void {

		$ePayment1 = $this->note($this->createRefundSale(), -2.00);
		$ePayment2 = $this->note($this->createRefundSale(), -self::REFUND);

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -4.70, 'Deux remboursements en un virement');

		$fw = $this->reconcilePayment($eCashflow, $ePayment1, ['payment-'.$ePayment2['id']]);

		$this->assertTrue($fw->ok(), 'les deux règlements notés se rapprochent ensemble : '.json_encode($fw->get()));
		$this->assertEquals([-2.00, -self::REFUND], $this->getPaymentAmounts($eCashflow), 'chacun pour son montant');
		$this->assertEquals(0.0, $this->getMissing($eCashflow), 'l\'opération est soldée');

	}

	/** Une vente facturée rend son trop-perçu par sa facture : la vente n'est ni proposée ni acceptée au débit. */
	public function testInvoicedRefundSaleIsRefused(): void {

		$eSale = $this->createRefundSale();

		// Le décor rattache la vente à une facture sans passer par la facturation, qui exige des articles et un client
		// facturable : seul le rattachement compte pour la garde éprouvée
		$eInvoice = $this->createSellingInvoice(self::REFUND_PRICE);

		\selling\Sale::model()
			->whereId($eSale['id'])
			->update(['invoice' => $eInvoice['id']]);

		$eSale = $this->getSale($eSale);

		$this->assertEquals(\selling\Sale::REFUND, $eSale['overpaidAllocation'], 'la vente garde le choix « Rembourser le client »');
		$this->assertFalse($eSale->acceptReconciliateRefund(), 'la vente facturée n\'est pas un remboursement');

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::REFUND, 'Remboursement d\'une vente facturée');

		$this->assertTrue($this->findByAmount($eCashflow, $eSale)->empty(), 'elle n\'est pas proposée au débit');
		$this->assertTrue($this->reconcile($eCashflow, $eSale, self::REFUND)->has('Reconciliation::sale.direction'), 'et le débit la refuse');
		$this->assertEquals([], $this->getPaymentAmounts($eCashflow), 'rien n\'est écrit');

	}

	/** Le remboursement se rapproche avec sa vente seule. */
	public function testRefundWithOtherLinesIsRefused(): void {

		$eSale = $this->createRefundSale();
		$eSaleCreditNote = $this->createSaleForExport(-2.00, \Clock::date(), withPayment: FALSE);

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -4.70, 'Remboursement et avoir');

		$fw = $this->reconcile($eCashflow, $eSale, self::REFUND, [Reconciliation::SALE.'-'.$eSaleCreditNote['id']]);

		$this->assertTrue($fw->has('Reconciliation::others.refund'), 'refusé avec une autre ligne : '.json_encode($fw->get()));

	}

	/**
	 * Le panneau tel que la page le prépare, ouvert sur le règlement que désigne la précomptabilité ou la fiche
	 * (`payment=`), NULL quand il ne s'ouvre pas.
	 */
	private function openPanelOnPayment(Cashflow $eCashflow, \payment\Payment $ePayment): ?\stdClass {

		$thrown = $this->replayPage('bank/reconciliation', 'create', 'GET', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
			'structure' => (string)$this->eStructure['id'],
			'cashflow' => (string)$eCashflow['id'],
			'payment' => (string)$ePayment['id'],
		]);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le panneau ne s\'ouvre pas : '.$this->describeThrown($thrown)) === FALSE) {
			return NULL;
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	/**
	 * Le règlement désigné arrive coché sans être une des lignes du panneau : c'est sur lui que se calcule le
	 * montant proposé. Prévu sur une vente et pas encore payé, il fait cocher la vente, et le
	 * virement qui la règle en entier est proposé en entier.
	 */
	public function testPanelOpenedOnTheSalePayment(): void {

		$eSale = $this->createSaleForExport(self::LEFT, \Clock::date(), withPayment: FALSE);

		// Le règlement prévu au moyen choisi sur la vente, que le virement viendra payer
		\payment\PaymentTransactionLib::createForTransaction($eSale, new \payment\Payment([
			'method' => $this->getMethod(),
			'status' => \payment\Payment::NOT_PAID,
			'amountIncludingVat' => self::LEFT,
		]));

		$ePayment = $this->getPaymentForReconciliation($this->getSale($eSale));
		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::TRANSFER, 'Virement du règlement désigné');

		$data = $this->openPanelOnPayment($eCashflow, $ePayment);

		if($data === NULL) {
			return;
		}

		$this->assertTrue($data->eElementChecked instanceof \selling\Sale and $data->eElementChecked->is($eSale), 'la vente du règlement arrive cochée');
		$this->assertTrue($data->eElementChecked['reconciliationOverpaid'], 'le virement la règle en entier');
		$this->assertEquals(self::TRANSFER, round((float)$data->e['amount'], 2), 'le panneau propose tout le virement');

		// Le pied cite le compte de l'écart automatique, sous le seuil jamais le compte d'attente
		$this->assertEquals([
			'left' => (string)\account\AccountSetting::PRODUCT_OTHER_CLASS,
			'over' => (string)\account\AccountSetting::CHARGES_OTHER_CLASS,
		], $data->eCashflow['gapAccounts'], 'un virement reçu garde son reste en produit, son manque en charge');

	}

	/**
	 * Un règlement déjà payé d'une facture électronique arrive coché lui-même, et n'est jamais en trop-perçu : le
	 * panneau propose ce qui lui reste.
	 */
	public function testPanelOpenedOnTheInvoicingPayment(): void {

		if($this->requirePartner() === FALSE) {
			return;
		}

		$eInvoicing = $this->createInvoicing(\invoicing\Invoicing::IN, 380, self::AMOUNT);
		$ePayment = $this->createPayment($eInvoicing);
		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, self::AMOUNT, 'Prélèvement du règlement désigné');

		$data = $this->openPanelOnPayment($eCashflow, $ePayment);

		if($data === NULL) {
			return;
		}

		$this->assertTrue($data->eElementChecked instanceof \payment\Payment and $data->eElementChecked->is($ePayment), 'le règlement arrive coché');
		$this->assertFalse($data->eElementChecked['reconciliationOverpaid'], 'un règlement n\'est jamais en trop-perçu');
		$this->assertEquals(self::AMOUNT, round((float)$data->e['amount'], 2), 'le panneau propose le montant du règlement');
		$this->assertEquals([
			'left' => (string)\account\AccountSetting::CHARGES_OTHER_CLASS,
			'over' => (string)\account\AccountSetting::PRODUCT_OTHER_CLASS,
		], $data->eCashflow['gapAccounts'], 'un prélèvement garde son reste en charge, son manque en produit');

	}

}
?>

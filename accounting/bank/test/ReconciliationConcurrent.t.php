<?php
namespace bank;

/**
 * Deux gestes sur la même opération bancaire, chacun d'après ce qu'il en a lu avant d'écrire.
 *
 * Le rapprochement jugeait l'opération avant sa transaction (`Cashflow::acceptReconciliate()`) : deux rapprochements
 * postés ensemble la trouvaient tous deux à rapprocher, et leur somme dépassait son montant. `ReconciliationLib::create()`
 * la verrouille désormais et relit ses rapprochements sous ce verrou, et refuse quand ils ont changé depuis la lecture.
 *
 * La pièce a la même garde : deux opérations rapprochées ensemble de la même vente, facture ou facture électronique la
 * trouvaient toutes deux à payer. Les cas jouent les deux requêtes sur une seule connexion, chacune avec sa lecture, et
 * le verrou qui ferait attendre la seconde se lit dans les requêtes de la première.
 *
 * Lancement : dev/test package=bank file=ReconciliationConcurrent
 */
class ReconciliationConcurrentTest extends ReconciliationFixtureTest {

	private function buildSaleReconciliation(Cashflow $eCashflow, \selling\Sale $eSale): Reconciliation {

		return new Reconciliation([
			'cashflow' => $eCashflow,
			'source' => Reconciliation::SALE,
			'payment' => new \payment\Payment(),
			'paymentMethod' => $this->getMethod(),
			'sale' => $eSale,
			'amount' => self::AMOUNT,
		]);

	}

	private function countReconciliations(Cashflow $eCashflow): int {

		return Reconciliation::model()
			->whereCashflow($eCashflow)
			->count();

	}

	public function testASecondReconciliationReadBeforeTheFirstIsRefused(): void {

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor', \Clock::date());

		// Les deux requêtes lisent l'opération avant qu'aucune n'écrive
		$eCashflowFirst = CashflowLib::getById($eCashflow['id']);
		$eCashflowSecond = CashflowLib::getById($eCashflow['id']);

		$eSaleFirst = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);
		$eSaleSecond = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);

		ReconciliationLib::create($this->buildSaleReconciliation($eCashflowFirst, $eSaleFirst));

		$this->assertEquals(1, $this->countReconciliations($eCashflow), 'contrôle du contrôle : la première requête rapproche l\'opération');

		$refused = FALSE;

		try {
			ReconciliationLib::create($this->buildSaleReconciliation($eCashflowSecond, $eSaleSecond));
		} catch(\FailAction) {
			$refused = TRUE;
		}

		$this->assertTrue($refused, 'la seconde requête, qui a lu l\'opération avant le premier rapprochement, est refusée');
		$this->assertEquals(1, $this->countReconciliations($eCashflow), 'l\'opération ne porte que le premier rapprochement');
		$this->assertFalse(\payment\Payment::model()->whereSale($eSaleSecond)->exists(), 'la seconde vente n\'a reçu aucun règlement');

	}

	public function testAReconciliationReadAfterTheFirstIsJudgedAsUsual(): void {

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 2 * self::AMOUNT, 'Virement du décor', \Clock::date());

		$eSaleFirst = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);
		$eSaleSecond = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);

		ReconciliationLib::create($this->buildSaleReconciliation(CashflowLib::getById($eCashflow['id']), $eSaleFirst));
		ReconciliationLib::create($this->buildSaleReconciliation(CashflowLib::getById($eCashflow['id']), $eSaleSecond));

		$this->assertEquals(2, $this->countReconciliations($eCashflow), 'relue après le premier rapprochement, l\'opération reçoit le second');

	}

	public function testAPaymentReconciledElsewhereMeanwhileIsRefused(): void {

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: TRUE);

		// Les deux requêtes lisent le règlement avant qu'aucune n'écrive
		$ePayment = $this->getPaymentForReconciliation($eSale);

		$this->assertTrue($ePayment->notEmpty(), 'contrôle du contrôle : la vente porte un règlement');

		$eCashflowFirst = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Premier virement du décor', \Clock::date());
		$eCashflowSecond = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Second virement du décor', \Clock::date());

		$eReconciliationFirst = $this->buildSaleReconciliation($eCashflowFirst, $eSale);
		$eReconciliationFirst['payment'] = clone $ePayment;

		ReconciliationLib::create($eReconciliationFirst);

		$eReconciliationSecond = $this->buildSaleReconciliation($eCashflowSecond, $eSale);
		$eReconciliationSecond['payment'] = clone $ePayment;

		$refused = FALSE;

		try {
			ReconciliationLib::create($eReconciliationSecond);
		} catch(\FailAction) {
			$refused = TRUE;
		}

		$this->assertTrue($refused, 'le règlement rapproché entre-temps d\'une autre opération est refusé');
		$this->assertEquals(0, $this->countReconciliations($eCashflowSecond), 'la seconde opération ne porte aucun rapprochement');
		$this->assertEquals($eCashflowFirst['id'], \payment\Payment::model()->select('cashflow')->whereId($ePayment['id'])->get()['cashflow']['id'], 'le règlement porte toujours la première opération');

	}

	/**
	 * Deux opérations du montant de la pièce, rapprochées chacune d'après la même lecture de celle-ci. `$read` relit la
	 * pièce, comme chaque requête le fait avant d'écrire.
	 */
	private function assertDocumentIsPaidOnce(string $source, \Closure $read, string $label): void {

		$eElementFirst = $read();
		$eElementSecond = $read();

		$reconciliations = [];

		foreach([$eElementFirst, $eElementSecond] as $position => $eElement) {

			$type = ($source === Reconciliation::INVOICING) ? Cashflow::DEBIT : Cashflow::CREDIT;
			$amount = ($type === Cashflow::DEBIT) ? -1 * self::AMOUNT : self::AMOUNT;

			$reconciliations[] = new Reconciliation([
				'cashflow' => CashflowLib::getById($this->createBankCashflow($type, $amount, 'Opération du décor '.$position, \Clock::date())['id']),
				'source' => $source,
				'payment' => new \payment\Payment(),
				'paymentMethod' => $this->getMethod(),
				$source => $eElement,
				'amount' => $amount,
			]);

		}

		[$eReconciliationFirst, $eReconciliationSecond] = $reconciliations;

		$queries = \Database::capture(fn() => ReconciliationLib::create($eReconciliationFirst));

		// L'écriture du règlement verrouille aussi la pièce, sans relire ce qu'elle a reçu : la garde est la lecture de `paymentAmount`
		$queriesPaymentAmount = array_filter($queries, fn(string $query) => str_contains($query, 'paymentAmount'));
		$lock = $this->findLock($queriesPaymentAmount, $eElementFirst);
		$insert = $this->findQuery($queries, fn(string $query) => str_starts_with($query, 'INSERT') and str_contains($query, '`'.\payment\Payment::model()->getTable().'`'));

		$this->assertTrue($insert !== NULL, 'contrôle du contrôle : le rapprochement crée un règlement');
		$this->assertTrue($lock !== NULL and $lock < $insert, 'ce que '.$label.' a reçu se relit sous verrou avant le règlement');

		$this->assertEquals(self::AMOUNT, abs($read()['paymentAmount']), 'contrôle du contrôle : la première opération règle '.$label);

		$isRefused = FALSE;

		try {
			ReconciliationLib::create($eReconciliationSecond);
		} catch(\FailAction $action) {
			$isRefused = $action->getFailWatch()->has('Reconciliation::concurrent');
		}

		$this->assertTrue($isRefused, 'la seconde opération, jugée sur '.$label.' d\'avant ce règlement, est refusée');
		$this->assertEquals(self::AMOUNT, abs($read()['paymentAmount']), $label.' n\'est réglée qu\'une fois');
		$this->assertEquals(0, $this->countReconciliations($eReconciliationSecond['cashflow']), 'la seconde opération ne porte aucun rapprochement');

	}

	public function testASaleReconciledFromTwoCashflowsIsPaidOnce(): void {

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);

		$this->assertDocumentIsPaidOnce(Reconciliation::SALE, fn() => \selling\SaleLib::getById($eSale['id']), 'la vente');

	}

	public function testAnInvoiceReconciledFromTwoCashflowsIsPaidOnce(): void {

		$eInvoice = $this->createSellingInvoice(self::AMOUNT);

		$this->assertDocumentIsPaidOnce(Reconciliation::INVOICE, fn() => \selling\InvoiceLib::getById($eInvoice['id']), 'la facture');

	}

	public function testAnInvoicingReconciledFromTwoCashflowsIsPaidOnce(): void {

		$eInvoicing = $this->createInvoicing(\invoicing\Invoicing::IN, 380, self::AMOUNT);

		$this->assertDocumentIsPaidOnce(Reconciliation::INVOICING, fn() => \invoicing\InvoicingLib::getById($eInvoicing['id']), 'la facture électronique');

	}

	/** Relue après le premier règlement, la pièce reçoit le second : la garde refuse la lecture périmée, pas le paiement en deux fois. */
	public function testADocumentPaidInTwoCashflowsReadOneAfterTheOtherIsAccepted(): void {

		$eInvoicing = $this->createInvoicing(\invoicing\Invoicing::IN, 380, 2 * self::AMOUNT);

		foreach([1, 2] as $position) {

			$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::AMOUNT, 'Opération du décor '.$position, \Clock::date());

			ReconciliationLib::create(new Reconciliation([
				'cashflow' => CashflowLib::getById($eCashflow['id']),
				'source' => Reconciliation::INVOICING,
				'payment' => new \payment\Payment(),
				'paymentMethod' => $this->getMethod(),
				'invoicing' => \invoicing\InvoicingLib::getById($eInvoicing['id']),
				'amount' => -1 * self::AMOUNT,
			]));

		}

		$this->assertEquals(2 * self::AMOUNT, \invoicing\InvoicingLib::getById($eInvoicing['id'])['paymentAmount'], 'la facture électronique porte les deux règlements');

	}

}
?>

<?php
namespace bank;

/**
 * Un règlement découpé sur des opérations qu'un autre rapprochement a prises depuis leur lecture.
 *
 * `ReconciliationLib::createForPayment()` répartit le règlement sur les opérations lues avant sa transaction. Seul le
 * règlement s'y relisait sous verrou : un rapprochement validé entre la lecture des opérations et la découpe laissait
 * la découpe sur des montants périmés. Les opérations se verrouillent désormais après le règlement, et la répartition
 * se refait sur leur état relu ; une répartition qui a changé refuse le geste par l'échec `concurrent`.
 *
 * Les opérations sont lues comme la page les lit, puis l'une d'elles reçoit un rapprochement : c'est l'état que la
 * seconde requête a validé quand la découpe arrive.
 *
 * Lancement : dev/test package=bank file=ReconciliationPaymentSplitConcurrent
 */
class ReconciliationPaymentSplitConcurrentTest extends ReconciliationFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const GAP = 3.0;

	/** Des opérations créditrices du compte du décor, une par montant, relues avec leur commission comme la page les lit. */
	private function createCashflows(array $amounts): \Collection {

		$cCashflow = new \Collection();

		foreach($amounts as $position => $amount) {
			$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, $amount, 'Virement du décor '.$position, \Clock::date());
			$cCashflow[$eCashflow['id']] = $eCashflow;
		}

		\proof\CashflowLib::fillCommission($cCashflow);

		return $cCashflow;

	}

	private function countPayments(\payment\Payment $ePayment): int {

		return \payment\Payment::model()
			->whereSale($ePayment['sale'])
			->count();

	}

	public function testASplitReadBeforeAReconciliationIsRefused(): void {

		$this->setReconciliationGapMax(self::GAP);

		$eSale = $this->createSaleForExport(40.0, \Clock::date());
		$ePayment = $this->getPaymentForReconciliation($eSale);

		$this->assertTrue($ePayment->acceptReconciliateSplit(), 'contrôle du contrôle : le règlement de la vente se découpe');

		// La page lit les opérations avant qu'aucune requête n'écrive
		$cCashflow = $this->createCashflows([20.0, 20.0]);
		$eCashflowSecond = $cCashflow->last();

		$eSaleOther = $this->createSaleForExport(15.0, \Clock::date(), withPayment: FALSE);

		ReconciliationLib::create(new Reconciliation([
			'cashflow' => CashflowLib::getById($eCashflowSecond['id']),
			'source' => Reconciliation::SALE,
			'payment' => new \payment\Payment(),
			'paymentMethod' => $this->getMethod(),
			'sale' => $eSaleOther,
			'amount' => 15.0,
		]));

		$this->assertEquals(1, Reconciliation::model()->whereCashflow($eCashflowSecond)->count(), 'contrôle du contrôle : la seconde opération a reçu un rapprochement');

		$fw = new \FailWatch();

		$cReconciliation = ReconciliationLib::createForPayment($ePayment, $cCashflow);

		$this->assertTrue($cReconciliation->empty(), 'la découpe jugée sur les opérations d\'avant le rapprochement n\'écrit rien');
		$this->assertTrue($fw->has('Reconciliation::concurrent'), 'et se refuse par l\'échec concurrent, refus '.json_encode($fw->get()));
		$this->assertEquals(1, Reconciliation::model()->whereCashflow($eCashflowSecond)->count(), 'la seconde opération ne porte que le premier rapprochement');
		$this->assertEquals(0, Reconciliation::model()->whereCashflow($cCashflow->first())->count(), 'la première n\'en porte aucun');
		$this->assertEquals(1, $this->countPayments($ePayment), 'le règlement n\'est pas découpé');

	}

	public function testASplitReadAfterTheReconciliationIsJudgedAsUsual(): void {

		$this->setReconciliationGapMax(self::GAP);

		$eSale = $this->createSaleForExport(40.0, \Clock::date());
		$ePayment = $this->getPaymentForReconciliation($eSale);

		$cCashflow = $this->createCashflows([20.0, 20.0]);

		$fw = new \FailWatch();

		$cReconciliation = ReconciliationLib::createForPayment($ePayment, $cCashflow);

		$this->assertTrue($fw->ok(), 'relue sans rapprochement concurrent, la découpe passe, refus '.json_encode($fw->get()));
		$this->assertEquals(2, $cReconciliation->count(), 'un rapprochement par opération');

	}

}
?>

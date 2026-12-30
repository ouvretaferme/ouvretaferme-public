<?php
namespace preaccounting;

/**
 * Les règlements que la synthèse de l'import retire parce que leur mouvement bancaire attend dans un exercice clos
 * (ResumeLib::getClosedCashflowIds()). L'exercice 2026 est clos, seul ou avec 2027 : un mouvement est retiré du premier
 * au dernier jour d'un exercice clos, ces deux jours compris. Dans un exercice ouvert, le virement est compté au mois du
 * mouvement, pas à celui où il est noté : la somme est encaissée le jour où elle est inscrite au compte
 * (BOI-TVA-BASE-20-20, § 50 ; FecPaymentLib::getEntryDate()). Hors de tout exercice, il reste au mois où il est noté.
 *
 * Le même règlement est relu dans le même processus après chaque changement de son mouvement et de l'exercice : la
 * synthèse doit rendre l'état du moment, jamais celui de la lecture précédente.
 *
 * Lancement : dev/test package=preaccounting file=ClosedCashflow
 */
class ClosedCashflowTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const ACCOUNTING_TYPE = \financialYear\FinancialYear::CASH;

	private const DATE_PAYMENT = '2026-12-15';

	/** Les deux bornes de l'exercice clos, et le jour qui les précède ou les suit. */
	public function testBounds(): void {

		$eCashflow = $this->createPaymentReconciled();

		if($eCashflow->empty()) {
			return;
		}

		$this->setStatus(\financialYear\FinancialYear::CLOSE);

		foreach([
			'2025-12-31' => [0, 1],
			'2026-01-01' => [0, 0],
			'2026-06-30' => [0, 0],
			'2026-12-31' => [0, 0],
			'2027-01-01' => [0, 1],
		] as $date => $expected) {

			\bank\Cashflow::model()->update($eCashflow, ['date' => $date]);

			$this->assertEquals($expected, [$this->countPayments(), $this->countPayments(substr($date, 0, 7))], 'mouvement du '.$date.', exercice 2026 clos : en décembre 2026, puis au mois du mouvement');

		}

	}

	/** Deux exercices clos : un mouvement est retiré dans l'un comme dans l'autre, et compté avant et après. */
	public function testTwoClosedYears(): void {

		$eCashflow = $this->createPaymentReconciled();

		if($eCashflow->empty()) {
			return;
		}

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();

		if($this->assertDecorPresent($cFinancialYear->find(fn(\financialYear\FinancialYear $eFinancialYear) => $eFinancialYear['startDate'] === '2027-01-01' and $eFinancialYear['endDate'] === '2027-12-31')->count() === 1, 'l\'exercice 2027 de la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$this->setStatus(\financialYear\FinancialYear::CLOSE, ['2026-01-01', '2027-01-01']);

		foreach([
			'2025-12-31' => [0, 1],
			'2026-01-01' => [0, 0],
			'2026-12-31' => [0, 0],
			'2027-01-01' => [0, 0],
			'2027-12-31' => [0, 0],
			'2028-01-01' => [1, 0],
		] as $date => $expected) {

			\bank\Cashflow::model()->update($eCashflow, ['date' => $date]);

			$this->assertEquals($expected, [$this->countPayments(), $this->countPayments(substr($date, 0, 7))], 'mouvement du '.$date.', exercices 2026 et 2027 clos : en décembre 2026, puis au mois du mouvement');

		}

	}

	/** Le mouvement affecté puis remis en attente, l'exercice clos puis rouvert, entre deux lectures du même processus. */
	public function testReadsCurrentState(): void {

		$eCashflow = $this->createPaymentReconciled();

		if($eCashflow->empty()) {
			return;
		}

		$this->assertEquals(1, $this->countPayments(), 'exercice ouvert');

		$this->setStatus(\financialYear\FinancialYear::CLOSE);
		$this->assertEquals(0, $this->countPayments(), 'exercice clos, mouvement en attente');

		\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::ALLOCATED]);
		$this->assertEquals(1, $this->countPayments(), 'exercice clos, mouvement affecté entre-temps');

		\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::WAITING]);
		$this->assertEquals(0, $this->countPayments(), 'exercice clos, mouvement remis en attente');

		$this->setStatus(\financialYear\FinancialYear::OPEN);
		$this->assertEquals(1, $this->countPayments(), 'exercice rouvert');

	}

	/** Une facture de 120,00 € réglée le 15/12/2026 par un virement rapproché, et le mouvement de ce virement. */
	private function createPaymentReconciled(): \bank\Cashflow {

		$this->setClock(self::DATE_PAYMENT.' 12:00:00');

		if(
			$this->requireFinancialYear() === FALSE or
			$this->assertDecorPresent([$this->getFinancialYear()['startDate'], $this->getFinancialYear()['endDate']] === ['2026-01-01', '2026-12-31'], 'l\'exercice 2026 de la structure '.static::STRUCTURE) === FALSE
		) {
			return new \bank\Cashflow();
		}

		// Sans build() : le décor rouvre des exercices que le formulaire ne rouvre pas
		\financialYear\FinancialYear::model()->all()->update(['status' => \financialYear\FinancialYear::OPEN]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setAdminOnline();

		$eInvoice = $this->createInvoice($this->createSaleWithItems([[120.00, 20.0]], ['deliveredAt' => self::DATE_PAYMENT], withPayment: FALSE));
		$ePayment = $this->createPayment($eInvoice, 120.00, $this->getMethodTransfer());
		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => 120.00,
		]));

		return $eCashflow;

	}

	private function setStatus(string $status, array $startDates = ['2026-01-01']): void {

		// Sans build() ni la clôture entière : la scène ne regarde que la lecture de l'exercice par la synthèse
		\financialYear\FinancialYear::model()->whereStartDate('IN', $startDates)->update(['status' => $status]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Les règlements de factures du mois que la synthèse compte à importer, aucun hors de tout exercice. */
	private function countPayments(string $month = '2026-12'): int {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($month.'-15', \financialYear\FinancialYearLib::getAll());

		if($eFinancialYear->empty()) {
			return 0;
		}

		$cPayment = ResumeLib::countNotImportedPayments($this->getStructureAccounting(), [$month], 'invoice', \invoicing\Invoicing::OUT);

		$count = $cPayment->offsetExists($month) ? $cPayment[$month]['count'] : 0;

		// La synthèse de l'exercice lit les mouvements une fois pour toutes ses sources : elle compte comme le mois seul
		$sources = ResumeLib::getImportSummary($this->getStructureAccounting(), $eFinancialYear)['months'][$month]['sources'];
		$this->assertEquals($count, array_find($sources, fn(array $source) => $source['type'] === 'invoice')['todo'], 'la synthèse compte les mêmes règlements');

		return $count;

	}

}
?>

<?php
namespace bank;

/**
 * Une opération rapprochée ne se supprime plus. La page jugeait le droit et non `Cashflow::acceptDelete()`, qui exige un
 * rapprochement vide, et `CashflowLib::deleteCasfhlow()` ne regardait que le statut : le règlement restait payé par une
 * opération disparue, hors du contrôle de clôture.
 *
 * Lancement : dev/test package=bank file=CashflowDeleteReconciled
 */
class CashflowDeleteReconciledTest extends ReconciliationFixtureTest {

	private function reconcileSale(Cashflow $eCashflow): void {

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);

		ReconciliationLib::create(new Reconciliation([
			'cashflow' => CashflowLib::getById($eCashflow['id']),
			'source' => Reconciliation::SALE,
			'payment' => new \payment\Payment(),
			'paymentMethod' => $this->getMethod(),
			'sale' => $eSale,
			'amount' => self::AMOUNT,
		]));

	}

	public function testAReconciledCashflowIsNotDeleted(): void {

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor', \Clock::date());
		$eCashflowRead = CashflowLib::getById($eCashflow['id']);

		$this->reconcileSale($eCashflow);

		$this->assertFalse(CashflowLib::getById($eCashflow['id'])->acceptDelete(), 'la page refuse la suppression d\'une opération rapprochée');

		// La page a lu l'opération avant le rapprochement : la suppression se juge encore en base
		CashflowLib::deleteCasfhlow($eCashflowRead);

		$this->assertEquals(Cashflow::WAITING, CashflowLib::getById($eCashflow['id'])['status'], 'l\'opération rapprochée reste en place');

	}

	public function testACashflowWithoutReconciliationIsDeleted(): void {

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor', \Clock::date());

		$this->assertTrue($eCashflow->acceptDelete(), 'contrôle du contrôle : la page accepte la suppression');

		CashflowLib::deleteCasfhlow($eCashflow);

		$this->assertEquals(Cashflow::DELETED, CashflowLib::getById($eCashflow['id'])['status'], 'l\'opération sans rapprochement est supprimée');

	}

}
?>

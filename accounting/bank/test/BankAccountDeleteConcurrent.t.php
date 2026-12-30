<?php
namespace bank;

/**
 * Un compte bancaire dont une opération est rapprochée entre la garde de la page et la suppression ne se supprime pas.
 *
 * La page juge `BankAccount::acceptDelete()` sur `hasCashflowLinked`, calculé avant la transaction : une requête qui
 * rapproche une opération du compte pendant ce temps passait sous la garde, et la suppression emportait l'opération sous
 * ses écritures. `BankAccountLib::delete()` verrouille le compte et ses opérations, puis rejoue la garde.
 *
 * Le compte est lu comme la page le lit, puis une opération se rapproche : c'est l'état que la seconde requête a validé
 * quand la suppression arrive.
 *
 * Lancement : dev/test package=bank file=BankAccountDeleteConcurrent
 */
class BankAccountDeleteConcurrentTest extends ReconciliationFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Le compte du décor tel que la page de suppression le lit, garde comprise. */
	private function readAsPage(): BankAccount {

		$eBankAccount = BankAccountLib::getById($this->getBankAccount()['id']);
		$eBankAccount['hasCashflowLinked'] = BankAccountLib::hasCashflowLinked($eBankAccount);

		return $eBankAccount;

	}

	public function testAReconciliationAfterTheGuardRefusesTheDelete(): void {

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor', \Clock::date());

		$eBankAccount = $this->readAsPage();

		$this->assertTrue($eBankAccount->acceptDelete(), 'contrôle du contrôle : lu par la page, le compte se supprime');

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);

		ReconciliationLib::create(new Reconciliation([
			'cashflow' => CashflowLib::getById($eCashflow['id']),
			'source' => Reconciliation::SALE,
			'payment' => new \payment\Payment(),
			'paymentMethod' => $this->getMethod(),
			'sale' => $eSale,
			'amount' => self::AMOUNT,
		]));

		$this->assertTrue(Reconciliation::model()->whereCashflow($eCashflow)->exists(), 'contrôle du contrôle : l\'opération est rapprochée');

		$refused = FALSE;

		try {
			BankAccountLib::delete($eBankAccount);
		} catch(\NotExpectedAction) {
			$refused = TRUE;
		}

		$this->assertTrue($refused, 'la suppression jugée sur la garde d\'avant le rapprochement est refusée');
		$this->assertTrue(BankAccountLib::getById($eBankAccount['id'])->notEmpty(), 'le compte est toujours là');
		$this->assertTrue(Cashflow::model()->whereId($eCashflow)->exists(), 'son opération aussi');
		$this->assertTrue(Reconciliation::model()->whereCashflow($eCashflow)->exists(), 'et son rapprochement');

	}

	public function testAnAccountWithoutLinkIsDeleted(): void {

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor', \Clock::date());

		$eBankAccount = $this->readAsPage();

		BankAccountLib::delete($eBankAccount);

		$this->assertTrue(BankAccountLib::getById($eBankAccount['id'])->empty(), 'sans rapprochement, le compte se supprime');
		$this->assertFalse(Cashflow::model()->whereId($eCashflow)->exists(), 'avec son opération');

	}

}
?>

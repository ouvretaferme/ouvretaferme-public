<?php
namespace preaccounting;

/**
 * L'export et l'import d'une ligne de caisse validée dont l'opération bancaire n'existe plus, avant et après sa reprise par
 * `CashLib::detachCashflowManual()`, dans les quatre régimes. Au livre des recettes, l'export ne lit pas l'opération.
 *
 * Lancement : dev/test package=preaccounting file=FecCashMissing
 */
class FecCashMissingTest extends FecFixtureTest {

	const ACCOUNTING_TYPE = \financialYear\FinancialYear::CASH;

	public function testDetachedLineReceivesItsAccountAndIsImported(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$isCashReceipts = $this->getFinancialYear()->isCashReceipts();

			$eCash = $this->createMissing(110.00);

			$this->assertEquals($isCashReceipts ? 0 : 2, count($this->getWarnings($eCash)), $accountingMode.', avant la reprise, l\'export avertit s\'il lit l\'opération');

			$this->detach($eCash);

			$this->assertEquals([], $this->getWarnings($eCash), $accountingMode.', après la reprise, il n\'avertit plus');

			$eCash = \cash\CashLib::getById($eCash['id']);
			$eCash['accountNumber'] = $this->getRegister()['bankAccountNumber'];
			\cash\CashLib::update($eCash, ['accountNumber']);

			$this->importCash();

			$eCash = $this->getCashForFec($eCash['id']);

			$this->assertTrue($eCash['accountingHash'] !== NULL, $accountingMode.', la ligne complétée entre en comptabilité');

			$fec = $this->generateCash($eCash);

			$this->assertTrue(count($fec) > 0);
			$this->assertMatchesJournal($eCash, $fec);

			if($isCashReceipts === FALSE) {
				$this->assertEquals(['debit' => 110.00, 'credit' => 110.00], array_map(fn($total) => round($total, 2), $this->totals($fec)), $accountingMode);
				$this->assertEquals(110.0, abs($this->sumFromClass($this->aggregateFec($fec), '512')), $accountingMode.', la banque reçoit le versement');
			}

		});

	}

	/** Un versement qui n'a pas eu lieu : validé, il s'annule par un retrait du même montant, et le solde remonte. */
	public function testDetachedLineIsCancelledByItsOpposite(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$account = ['accountNumber' => $this->getRegister()['bankAccountNumber']];
			$balance = $this->getBalance();

			$eCash = $this->createMissing(110.00);

			$this->assertEquals($balance - 110.0, $this->getBalance(), $accountingMode.', le versement a quitté le cahier');

			$this->detach($eCash);

			$eCashUpdate = \cash\CashLib::getById($eCash['id']);
			$eCashUpdate['accountNumber'] = $account['accountNumber'];
			\cash\CashLib::update($eCashUpdate, ['accountNumber']);

			$eCashOpposite = $this->createCash(\cash\Cash::BANK_MANUAL, \cash\Cash::CREDIT, 110.00, $account);

			$this->assertEquals($balance, $this->getBalance(), $accountingMode.', le solde remonte du même montant');

			$this->importCash();

			$total = [];

			foreach([$eCash, $eCashOpposite] as $eCashImported) {
				foreach($this->aggregateFec($this->generateCash($this->getCashForFec($eCashImported['id']))) as $key => $amount) {
					$total[$key] = round(($total[$key] ?? 0.0) + $amount, 2);
				}
			}

			$this->assertTrue($total !== [], $accountingMode.', les deux lignes s\'écrivent');
			$this->assertEquals([], array_filter($total, fn($amount) => $amount !== 0.0), $accountingMode.', et leur paire ne laisse rien sur aucun compte');

		});

	}

	/** Une ligne validée, dont l'opération bancaire est ensuite supprimée. */
	private function createMissing(float $amount): \cash\Cash {

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Versement du décor FEC');
		$eCash = $this->createCash(\cash\Cash::BANK_CASHFLOW, \cash\Cash::DEBIT, $amount, ['cashflow' => $eCashflow]);

		\bank\Cashflow::model()->whereId($eCashflow['id'])->delete();

		return $eCash;

	}

	private function detach(\cash\Cash $eCash): void {

		$cCash = \cash\CashLib::getCashflowMissing(\cash\Cash::VALID);

		$this->assertEquals([$eCash['id']], $cCash->getIds(), 'la ligne est relevée');

		\cash\CashLib::detachCashflowManual($cCash->first());

	}

	private function getBalance(): float {
		return \cash\RegisterLib::getById($this->getRegister()['id'])['balance'];
	}

	/** Les avertissements PHP que lève l'export de la ligne. */
	private function getWarnings(\cash\Cash $eCash): array {

		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$this->generateCash($this->getCashForFec($eCash['id']));
		} finally {
			restore_error_handler();
		}

		return $warnings;

	}

}
?>

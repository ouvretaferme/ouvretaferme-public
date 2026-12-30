<?php
namespace journal;

/**
 * La baguette d'une écriture, qui lui donne ce qui manque aux autres : offerte à la banque et au journal dès que l'écriture
 * porte une TVA, jamais dans une saisie du livre des recettes, qui ne s'équilibre pas.
 *
 * Le montant qu'elle pose est dans `WithoutProofGrid`.
 *
 * Lancement : dev/test package=journal file=AmountWand
 */
class AmountWandTest extends \account\AccountingTest {

	public function testWandIsOfferedWhereTheGridBalances(): void {

		$cases = 0;

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use (&$cases): void {

			$eFinancialYear = $this->financialYearByYear('2026');
			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

			foreach([TRUE, FALSE] as $isFromCashflow) {

				$eOperation = new Operation([
					'account' => new \account\Account(), 'accountNumber' => NULL, 'accountLabel' => NULL,
					'thirdParty' => new \thirdParty\ThirdParty(), 'cJournalCode' => new \Collection(), 'cExpense' => new \Collection(),
					'amount' => 120.0, 'amountIncludingVAT' => 120.0, 'vatRate' => 0.0, 'vatRule' => NULL, 'type' => Operation::DEBIT,
					'description' => 'Achat', 'document' => NULL, 'date' => '2026-03-02',
				]);
				$eCashflow = $isFromCashflow ? new \bank\Cashflow([
					'id' => PHP_INT_MAX, 'type' => \bank\Cashflow::DEBIT, 'amount' => -120.0, 'date' => '2026-03-02', 'memo' => 'Achat', 'name' => 'Achat',
					'account' => new \bank\BankAccount(['id' => PHP_INT_MAX, 'accountNumber' => '51200000']),
				]) : new \bank\Cashflow();

				$h = OperationWriteUi::getFieldsCreateGrid(new \util\FormUi(), $eOperation, $eCashflow, $eFinancialYear, '[0]', $eOperation->getArrayCopy(), [], new \Collection(), $hasVat);

				$label = $accountingMode.', '.($hasVat ? 'avec' : 'sans').' TVA, '.($isFromCashflow ? 'banque' : 'journal');
				$this->assertTrue(str_contains($h, 'name="amount[0]"'), $label.' : la ligne a son montant');

				if($hasVat === FALSE) {
					$expected = NULL;
				} else if($isFromCashflow) {
					$expected = 'Cashflow.recalculate(0)';
				} else if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
					$expected = 'OperationAmount.recalculate(0)';
				} else {
					$expected = NULL;
				}

				preg_match('/data-magic onclick="([^"]+)"/', $h, $found);
				$this->assertEquals($expected, $found[1] ?? NULL, $label);

				$cases++;

			}

		});

		$this->assertEquals(8, $cases, 'les quatre régimes, à la banque et au journal');

	}

}

<?php
namespace bank;

/**
 * Une opération bancaire du décor porte le signe de son type, comme celle qu'un import écrit : c'est ce que
 * `\cash\RegisterFixtureTest::createCashflow()` garantit aux tests qui en créent, directement ou par
 * `createBankCashflow()` et `\preaccounting\FecFixtureTest::createCashflowOnBankAccount()`. `buildCashflow()`, qui
 * n'écrit rien en base, suit la même règle.
 *
 * Décor : F1. Le montant d'une opération écrite est relu en base.
 *
 * Lancement : dev/test package=bank file=CashflowSign
 */
class CashflowSignTest extends BankFixtureTest {

	const AMOUNT = 30.12;

	public function testADebitIsWrittenNegative(): void {

		foreach([self::AMOUNT, -1 * self::AMOUNT] as $amount) {
			$this->assertEquals([Cashflow::DEBIT, -1 * self::AMOUNT], $this->write(Cashflow::DEBIT, $amount), 'un débit passé à '.$amount);
		}

	}

	public function testACreditIsWrittenAsGiven(): void {
		$this->assertEquals([Cashflow::CREDIT, self::AMOUNT], $this->write(Cashflow::CREDIT, self::AMOUNT));
	}

	public function testZeroIsWrittenOnBothSides(): void {

		foreach([Cashflow::DEBIT, Cashflow::CREDIT] as $type) {
			$this->assertEquals([$type, 0.0], $this->write($type, 0.0), $type.' à zéro');
		}

	}

	/** Le message dit quoi écrire à la place, et le refus vient avant toute écriture. */
	public function testANegativeCreditIsRefused(): void {

		$this->getBankAccount();

		$before = $this->countWritten();
		$message = NULL;

		try {
			$this->createBankCashflow(Cashflow::CREDIT, -1 * self::AMOUNT, 'Crédit négatif du décor');
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertTrue(str_contains($message ?? '', 'écrire \bank\Cashflow::DEBIT pour une somme sortie'), 'un crédit négatif lève et dit quoi écrire : '.($message ?? 'aucun refus'));
		$this->assertTrue(str_contains($message ?? '', 'Crédit négatif du décor'), 'le message nomme l\'opération');
		$this->assertEquals($before, $this->countWritten(), 'ni opération ni import ne s\'écrit');

		$this->write(Cashflow::CREDIT, self::AMOUNT);

		$this->assertEquals(array_map(fn(int $count) => $count + 1, $before), $this->countWritten(), 'le même crédit au montant positif s\'écrit avec son import');

	}

	public function testACashflowThatIsNotWrittenFollowsTheSameRule(): void {

		foreach([self::AMOUNT, -1 * self::AMOUNT] as $amount) {
			$this->assertEquals(-1 * self::AMOUNT, $this->buildCashflow(Cashflow::DEBIT, $amount)['amount'], 'un débit passé à '.$amount);
		}

		$this->assertEquals(self::AMOUNT, $this->buildCashflow(Cashflow::CREDIT, self::AMOUNT)['amount'], 'un crédit garde son montant');

		$message = NULL;

		try {
			$this->buildCashflow(Cashflow::CREDIT, -1 * self::AMOUNT);
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertTrue(str_contains($message ?? '', 'écrire \bank\Cashflow::DEBIT pour une somme sortie'), 'un crédit négatif lève et dit quoi écrire : '.($message ?? 'aucun refus'));

	}

	/** @return array{0: string, 1: float} Le type et le montant relus en base */
	private function write(string $type, float $amount): array {

		$eCashflow = $this->createBankCashflow($type, $amount, 'Signe du décor bancaire');

		$eCashflowStored = Cashflow::model()
			->select('type', 'amount')
			->whereId($eCashflow['id'])
			->get();

		return [$eCashflowStored['type'], $eCashflowStored['amount']];

	}

	/** @return array{cashflow: int, import: int} */
	private function countWritten(): array {

		return [
			'cashflow' => Cashflow::model()->count(),
			'import' => Import::model()->count(),
		];

	}

}
?>

<?php
namespace financialYear;

/**
 * Une extourne déséquilibrée est refusée avant la première écriture, dans la transaction de
 * `FinancialYearLib::openFinancialYear()`, que son `rollBack()` défait.
 *
 * Lancement : dev/test package=financialYear file=OpeningReversalRollBack
 */
class OpeningReversalRollBackTest extends OpeningReversalFixtureTest {

	/** La vente est au journal extournable sans sa ligne de client : les à-nouveaux sont équilibrés, son extourne non. */
	public function testUnbalancedReversalIsRefused(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		$fail = NULL;

		try {

			$this->reverse(
				fn() => $this->writeSale(self::DECEMBER, 100.0),
				fn(string $hash) => \journal\Operation::model()->whereHash($hash)->whereAccountLabel('41100000')->update(['journalCode' => NULL])
			);

		} catch(\FailAction $e) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e);
		}

		$this->assertEquals('FinancialYear::opening.check', $fail, 'l\'ouverture est refusée');
		$this->assertFalse(FinancialYear::model()->inTransaction(), 'plus aucune transaction ouverte');
		$this->assertEquals(3, \journal\Operation::model()->whereDate(self::DECEMBER)->count(), 'la vente du décor est restée');
		$this->assertEquals(0, \journal\Operation::model()->whereDate('>=', self::OPENING)->count(), 'aucune écriture du nouvel exercice');
		$this->assertEquals(NULL, FinancialYear::model()->whereStartDate(self::OPENING)->getValue('openDate'), 'l\'exercice attend toujours son ouverture');

	}

}

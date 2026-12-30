<?php
namespace overview;

/**
 * À égalité, l'ordre des lignes est celui des numéros de compte : la répartition des analyses à montant égal, et les
 * capitaux propres du bilan quand le résultat de l'exercice vient s'y insérer.
 *
 * Sur F5, exercice 2026. Les écritures se posent dans l'ordre inverse des comptes, pour que l'ordre attendu ne soit pas
 * celui de la saisie.
 *
 * Lancement : dev/test package=overview file=TieOrder
 */
class TieOrderTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testBreakdownOrdersEqualAmountsByAccount(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		$this->write($eFinancialYear, [
			['65800000', \journal\Operation::DEBIT, 700000.00],
			['63500000', \journal\Operation::DEBIT, 900000.00],
			['62600000', \journal\Operation::DEBIT, 700000.00],
			['61300000', \journal\Operation::DEBIT, 700000.00],
			['51200000', \journal\Operation::CREDIT, 3000000.00],
		]);

		$breakdown = array_filter(AnalysisLib::getAccountBreakdown($eFinancialYear, '6'), fn(float $amount) => $amount >= 700000.00);

		$this->assertEquals([63, 61, 62, 65], array_keys($breakdown), 'le plus gros d\'abord, puis les postes égaux par numéro');

	}

	public function testEquityOrdersAccountsOfTheSameClassByNumber(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		$this->write($eFinancialYear, [
			['10680000', \journal\Operation::CREDIT, 300.00],
			['10630000', \journal\Operation::CREDIT, 200.00],
			['10610000', \journal\Operation::CREDIT, 100.00],
			['60110000', \journal\Operation::DEBIT, 600.00],
		]);

		[$balanceSheetData, , $results] = BalanceSheetLib::getData($eFinancialYear, new \financialYear\FinancialYear(), isDetailed: TRUE);

		$classes = array_map(fn(array $line) => (string)$line['class'], array_values($balanceSheetData['equity']));

		$this->assertTrue($results['current'] < 0.0, 'précondition : une perte, que rien au bilan ne porte avant son insertion');
		$this->assertTrue(in_array(\account\AccountSetting::LOSS_RESULT_CLASS, $classes, TRUE), 'le résultat est inséré');

		$classesReserves = array_values(array_filter($classes, fn(string $class) => str_starts_with($class, '106') and mb_strlen($class) > 3));
		$this->assertEquals(['10610000', '10630000', '10680000'], $classesReserves, 'les réserves par numéro');

		$prefixes = array_map(fn(string $class) => mb_substr($class, 0, 3), $classes);
		$prefixesSorted = $prefixes;
		sort($prefixesSorted);
		$this->assertEquals($prefixesSorted, $prefixes, 'le résultat est à sa place parmi les comptes à trois chiffres');

	}

	/**
	 * Sans build() ni OperationLib : seuls les comptes, les sens et les montants comptent, et la saisie demanderait un tiers
	 * et des comptes au plan que le cas n'éprouve pas. Annulé avec la transaction.
	 */
	private function write(\financialYear\FinancialYear $eFinancialYear, array $lines): void {

		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD);
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach($lines as [$accountLabel, $type, $amount]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'journalCode' => $eJournalCode,
				'accountNumber' => $accountLabel,
				'accountLabel' => $accountLabel,
				'date' => '2026-06-30',
				'occurredAt' => '2026-06-30',
				'description' => 'Décor des lignes à égalité',
				'document' => 'EGALITE',
				'documentDate' => '2026-06-30',
				'amount' => $amount,
				'type' => $type,
				'hash' => $hash,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

}
?>

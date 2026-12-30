<?php
namespace overview;

/**
 * Le bilan d'un exercice clos porte-t-il son résultat quand un compte 12 garde un reliquat ?
 *
 * Aucune écriture ne porte le résultat d'un exercice dans cet exercice : l'ouverture le reporte au
 * suivant (`OpeningLib`) et l'affectation l'y solde (`ResultAllocationLib`). Un 120 ou un 129 non
 * soldé dans un exercice est donc le résultat de l'exercice précédent resté sans affectation, parfois
 * un reliquat de quelques centimes. Le bilan le prenait pour le résultat de l'année, n'ajoutait plus
 * celui-ci, et sortait déséquilibré du montant exact du résultat.
 *
 * Lancement : dev/test package=overview file=BalanceSheetClosedResult
 */
class BalanceSheetClosedResultTest extends \account\AccountingTest {

	const YEAR = '2025';

	/** Un reliquat de 13 centimes sur le 129, comme celui d'un à-nouveau jamais affecté. */
	const REMAINDER = 0.13;

	/**
	 * Une écriture équilibrée de deux lignes, insérée sans le Lib : c'est un décor, et build() y
	 * refuserait l'à-nouveau d'un 129 que seul le produit pose à l'ouverture.
	 */
	private function insert(\financialYear\FinancialYear $eFinancialYear, string $debit, string $credit, float $amount, bool $isOpening): void {

		$hash = \journal\OperationLib::generateHash($isOpening ? \journal\JournalSetting::HASH_LETTER_RETAINED : \journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([$debit => \journal\Operation::DEBIT, $credit => \journal\Operation::CREDIT] as $class => $type) {

			$eAccount = \account\AccountLib::askByClass((string)$class);

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'journalCode' => \journal\JournalCodeLib::askByCode($isOpening ? \journal\JournalSetting::JOURNAL_CODE_OD_BILAN : \journal\JournalSetting::JOURNAL_CODE_OD),
				'account' => $eAccount,
				'accountNumber' => $eAccount['class'],
				'accountLabel' => \account\AccountLabelLib::pad((string)$class),
				'date' => $eFinancialYear['startDate'],
				'documentDate' => $eFinancialYear['startDate'],
				'paymentDate' => NULL,
				'description' => 'Décor résultat clos',
				'document' => 'Décor résultat clos',
				'amount' => $amount,
				'type' => $type,
				'hash' => $hash,
				'isOpening' => $isOpening,
			]);

			$eOperation['occurredAt'] ??= $eOperation['date'];
			\journal\Operation::model()->insert($eOperation);

		}

	}

	/**
	 * L'exercice tel que la clôture le laisse. Le statut est posé sur l'élément seul : le bilan ne lit
	 * l'état de l'exercice que par lui (acceptResultUpdate()), et clore l'exercice de référence en base
	 * changerait ce que les autres suites lisent.
	 */
	private function closed(): \financialYear\FinancialYear {

		$eFinancialYear = clone $this->financialYearByYear(self::YEAR);
		$eFinancialYear['status'] = \financialYear\FinancialYear::CLOSE;
		$eFinancialYear['closeDate'] = $eFinancialYear['endDate'];

		return $eFinancialYear;

	}

	public function testResultAddedDespiteRemainder(): void {

		$eFinancialYear = $this->closed();

		$this->insert($eFinancialYear, '129', '512', self::REMAINDER, isOpening: TRUE);
		$this->insert($eFinancialYear, '512', '706', 500.0, isOpening: FALSE);

		$result = IncomeStatementLib::computeResult($eFinancialYear);
		$this->assertDiffer(0.0, $result, 'le décor porte un résultat');

		[, , $results] = BalanceSheetLib::getData($eFinancialYear, new \financialYear\FinancialYear(), isDetailed: FALSE, type: \financialYear\DocumentLib::CLOSING);

		$this->assertEquals($result, $results['current'], 'le résultat de l\'exercice clos entre au bilan malgré le reliquat du 129');

	}

	/** La même règle pour l'exercice présenté en comparaison. */
	public function testComparisonResultAddedDespiteRemainder(): void {

		$eFinancialYearComparison = $this->closed();

		$this->insert($eFinancialYearComparison, '129', '512', self::REMAINDER, isOpening: TRUE);
		$this->insert($eFinancialYearComparison, '512', '706', 500.0, isOpening: FALSE);

		$eFinancialYear = $this->financialYearByYear((string)((int)self::YEAR + 1));

		[, , $results] = BalanceSheetLib::getData($eFinancialYear, $eFinancialYearComparison, isDetailed: FALSE, type: \financialYear\DocumentLib::CLOSING);

		$this->assertEquals(IncomeStatementLib::computeResult($eFinancialYearComparison), $results['comparison'], 'le résultat de l\'exercice clos présenté en comparaison entre au bilan malgré le reliquat du 129');

	}

}
?>

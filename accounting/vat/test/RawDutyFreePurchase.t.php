<?php
namespace vat;

/**
 * Case 0037, « Achats en franchise » (F6 sur la CA3, ligne 01 sur le 3517-S, ligne 00 sur le
 * 3517-AGR).
 *
 * La case ramène les achats de classe 60 en règle VAT_0 (`RawLib::dutyFreePurchase()`). Une dépense
 * passée sans justificatif n'est pas un achat en franchise : le geste « Sans justificatif » la pose à
 * 0 % sous la règle de son compte, que la case ne lit pas. Ce test prend la règle dans le geste
 * lui-même, pour qu'un passage à VAT_0 s'y voie.
 *
 * On mesure un écart plutôt qu'un total : l'exercice de la structure porte déjà ses propres
 * écritures, et c'est la contribution des nôtres qui nous intéresse.
 *
 * Test auto-contenu : insère ses propres écritures sur une date isolée (le décor ne pose aucune
 * écriture sur F1, `FixtureLib`), dans la transaction d'`AccountingTest`.
 *
 * Lancement : dev/test package=vat file=RawDutyFreePurchase
 */
class RawDutyFreePurchaseTest extends \account\AccountingTest {

	const DATE = '2026-08-19'; // fenêtre isolée : aucune autre écriture ce jour-là

	private function search(): \Search {
		return new \Search([
			'minDate' => self::DATE,
			'maxDate' => self::DATE,
			'financialYear' => new \financialYear\FinancialYear(),
		]);
	}

	/**
	 * Ce qu'un achat de classe 60 ajoute à la case, ou n'y ajoute pas.
	 */
	private function contribution(float $amount, string $vatRule): float {

		$class = \account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS.'1';

		$before = RawLib::dutyFreePurchase($this->search(), 2);

		$eOperation = new \journal\Operation([
			'financialYear' => $this->financialYearByYear('2026'),
			'accountNumber' => $class,
			'accountLabel' => \account\AccountLabelLib::pad($class),
			'date' => self::DATE,
			'description' => 'Case 0037',
			'amount' => $amount,
			'type' => \journal\Operation::DEBIT,
			'vatRate' => 0.00,
			'vatRule' => $vatRule,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
		]);

		// Hors build() : seule la saisie (`OperationLib::prepareOperations()`, formulaire indexé et structure connectée) construit `vatRule`,
		// que `createFromValues()` ne construit pas, quand le cas pose la règle qu'il mesure. La transaction du test emporte la ligne.
		$eOperation['occurredAt'] ??= $eOperation['date'];
		\journal\Operation::model()->insert($eOperation);

		return round(RawLib::dutyFreePurchase($this->search(), 2) - $before, 2);

	}

	/**
	 * Ce que la case recense : un achat de classe 60 exonéré.
	 */
	public function testExemptPurchaseEnters(): void {

		$this->assertEquals(100.0, $this->contribution(100.00, \journal\Operation::VAT_0), 'achat de classe 60 en règle VAT_0');

	}

	/**
	 * La dépense passée sans justificatif, proposée à 0 %, n'entre pas dans la case.
	 */
	public function testPurchaseWithoutProofStaysOut(): void {

		$eOperation = \proof\WithoutProofLib::getOperation(\proof\WithoutProofLib::CHARGE, '', '60710000', \journal\Operation::DEBIT, 100.00, 'Case 0037', self::DATE, $this->financialYearByYear('2026'));

		$this->assertEquals([\journal\Operation::VAT_STD_DEDUCTIBLE, 0.0], [$eOperation['vatRule'], $eOperation['vatRate']], 'le geste « Sans justificatif » pose la règle du compte, à 0 %');
		$this->assertEquals(0.0, $this->contribution(100.00, $eOperation['vatRule']), 'achat de classe 60 passé sans justificatif');

	}

}
?>

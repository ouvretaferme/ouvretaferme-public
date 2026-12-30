<?php
namespace journal;

require_once __DIR__.'/JournalListFixture.php';

/**
 * Les pièces dont le journal de TVA lit les lignes, sur l'exercice que JournalListFixture a vidé de ses écritures.
 *
 * Un trait hors d'un `.t.php`, que le lanceur instancierait : la classe qui en fait `use` déclare `STRUCTURE`.
 */
trait VatJournalFixture {

	use JournalListFixture;

	protected function pose(string $accountingMode, bool $hasVat): string {

		$this->tearDown();
		$this->setUp();

		$this->applyRegime($this->eFinancialYear, $accountingMode, $hasVat);

		return $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

	}

	/** Une pièce, une ligne par `[compte, montant, taux, rang de l'écriture taxée, règle]`, le débit positif et le crédit négatif. */
	protected function createPiece(?string $document, array $lines, string $date = self::DATE, string $description = 'Ligne posée par le test', \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): void {

		$hash = OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE);
		$eJournalCode = JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD);

		$operations = [];

		foreach($lines as $line) {

			[$class, $amount] = $line;
			$base = $line[3] ?? NULL;

			$eOperation = OperationLib::createFromValues([
				'financialYear' => $this->eFinancialYear['id'],
				'journalCode' => $eJournalCode['id'],
				'hash' => $hash,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'description' => $description,
				'document' => $document,
				'thirdParty' => $eThirdParty['id'] ?? NULL,
				'type' => ($amount > 0) ? Operation::DEBIT : Operation::CREDIT,
				'amount' => abs($amount),
				'vatRate' => $line[2] ?? 0,
				'operation' => ($base === NULL) ? NULL : $operations[$base]['id'],
			]);

			// Sans build() : la règle est posée telle qu'une saisie ou un import l'a écrite, absente comprise, que build() déduirait
			// du compte
			Operation::model()->update($eOperation, ['vatRule' => $line[4] ?? NULL]);

			$operations[] = $eOperation;

		}

	}

}
?>

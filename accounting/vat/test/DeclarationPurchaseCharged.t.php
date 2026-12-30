<?php
namespace vat;

/**
 * Signal « TVA restée en charge » de l'onglet Factures d'achat (DeclarationPurchaseLib::getCharged()) : un débit du 44585
 * du même montant, à la date du règlement ou après, hors de l'écriture du règlement, éteint un signal et un seul
 * (DeclarationPurchaseLib::removePassedCharged()).
 *
 * Sur F1, dont l'exercice 2026 est ouvert, dans la transaction d'AccountingTest.
 *
 * Lancement : dev/test package=vat file=DeclarationPurchaseCharged
 */
class DeclarationPurchaseChargedTest extends \account\AccountingTest {

	const AMOUNT = 20.0;

	/** La correction proposée par le signal : D 44585, du montant du signal. */
	private function insertCorrection(string $date, string $hash): void {

		$eOperation = new \journal\Operation([
			'financialYear' => $this->financialYearByYear('2026'),
			'accountNumber' => \account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS,
			'accountLabel' => \account\AccountLabelLib::pad(\account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS),
			'date' => $date,
			'occurredAt' => $date,
			'description' => 'TVA retirée de la charge',
			'amount' => self::AMOUNT,
			'type' => \journal\Operation::DEBIT,
			'vatRate' => 0.00,
			'hash' => $hash,
		]);

		// Hors build() : le cas ne regarde que les débits du 44585 que lit le signal, et la transaction de la méthode emporte la ligne
		\journal\Operation::model()->insert($eOperation);

	}

	private function signal(string $paymentDate, string $hash): array {
		return ['hash' => $hash, 'paymentDate' => $paymentDate, 'amount' => self::AMOUNT];
	}

	/** @return list<string> les règlements dont le signal reste */
	private function remaining(array $charged): array {

		// La méthode est privée : le cas la joue seule, sans le reste de getCharged() qui demande un règlement réel
		$remaining = new \ReflectionMethod(DeclarationPurchaseLib::class, 'removePassedCharged')->invoke(NULL, $charged);

		return array_column($remaining, 'hash');

	}

	public function testOneCorrectionClearsOneSignal(): void {

		$charged = [
			$this->signal('2026-08-03', 'reglement-a'),
			$this->signal('2026-08-05', 'reglement-b'),
		];

		$this->assertEquals(['reglement-a', 'reglement-b'], $this->remaining($charged), 'aucune correction, deux signaux');

		$this->insertCorrection('2026-08-10', \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE));

		$this->assertEquals(1, count($this->remaining($charged)), 'une correction de 20 € n\'éteint qu\'un des deux règlements de 20 €');

		$this->insertCorrection('2026-08-11', \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE));

		$this->assertEquals([], $this->remaining($charged), 'deux corrections, plus de signal');

	}

	public function testCorrectionBeforeThePaymentDoesNotCount(): void {

		$this->insertCorrection('2026-08-04', \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE));

		$charged = [
			$this->signal('2026-08-03', 'reglement-a'),
			$this->signal('2026-08-05', 'reglement-b'),
		];

		$this->assertEquals(['reglement-b'], $this->remaining($charged), 'le débit du 04/08 ne corrige que le règlement du 03/08');

	}

	public function testDebitOfThePaymentItselfDoesNotCount(): void {

		$this->insertCorrection('2026-08-03', 'reglement-a');

		$this->assertEquals(['reglement-a'], $this->remaining([$this->signal('2026-08-03', 'reglement-a')]), 'le 44585 de l\'écriture du règlement ne corrige pas son propre signal');

	}

}

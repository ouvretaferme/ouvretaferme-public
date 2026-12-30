<?php
namespace proof;

/**
 * Les refus de la facture qui attend son règlement, joués par la page à l'engagement (`\bank\WritingAlertLib::check()`) :
 * - le panneau ouvert, la facture saisie entre-temps, la grille postée : le doute revient avec sa case ;
 * - une trame à 20 % : le doute aussi, la charge et la TVA déductible ne s'écrivent pas une seconde fois ;
 * - la facture du justificatif rattaché, écrite depuis sa fiche : le refus, qui vide la zone des doutes ;
 * - une saisie groupée qui règle la facture au total : le doute ;
 * - la facture rattachée sans écriture, du même exercice, d'un exercice clos, d'avant le premier exercice ou de
 *   l'exercice suivant : le doute ; d'un exercice précédent ouvert : le refus ;
 * - l'avance au 4091 et le remboursement au 401, que la pièce de l'exercice suivant solde : aucun refus.
 * Un refus annule ce que la page a écrit, et l'opération bancaire du décor lui survit (`openTestTransaction()`,
 * `framework/core/Module.php`) : chaque cas y relit qu'elle attend encore son écriture.
 *
 * Lancement : dev/test package=proof file=WritingOpenInvoiceRefused
 */
class WritingOpenInvoiceRefusedTest extends WritingOpenInvoiceFixtureTest {

	public function testOpenedBeforeInvoiceShowsDoubt(): void {

		if($this->prepare(FALSE) === FALSE) {
			return;
		}

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();

		$cOperation = $this->choose($eCashflow);
		$this->assertTrue($cOperation->notEmpty(), 'la similaire remplit la grille');

		$hash = $this->createInvoice($eThirdParty, $amount, document: 'FA-'.uniqid());
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($hash));

		$this->assertDoubt($this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $cOperation), 'bank/cashflow'), [$key], 'la facture saisie après l\'ouverture du panneau');
		$this->assertNothingWritten($eCashflow);

	}

	public function testTrameShowsDoubt(): void {

		if($this->prepare(TRUE) === FALSE) {
			return;
		}

		[$eCashflow, $eThirdParty, $amount] = $this->createWaiting();
		$hash = $this->createInvoice($eThirdParty, $amount, document: 'FA-'.uniqid());
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($hash));

		$cOperation = $this->chooseTrame($eCashflow);
		$this->assertTrue($cOperation->notEmpty() and $cOperation->first()['vatAmount'] > 0, 'la trame pose la TVA déductible sur sa ligne');

		$this->assertDoubt($this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $cOperation), 'bank/cashflow'), [$key], 'la trame à 20 %');
		$this->assertNothingWritten($eCashflow);

	}

	public function testProofWrittenIsRefused(): void {

		if($this->prepare(FALSE) === FALSE) {
			return;
		}

		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(FALSE);

		$cOperation = $this->choose($eCashflow);
		$this->assertEquals([], $this->createJournal($eProof, $eThirdParty), 'contrôle du décor : la facture s\'écrit depuis sa fiche');

		$action = $this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $cOperation), 'bank/cashflow');

		$this->assertAlert($action, [], ['Cashflow::writingAlert.openInvoiceDocument'], 'la pièce du justificatif, déjà au compte du fournisseur, se refuse et vide la zone des doutes');
		$this->assertNothingWritten($eCashflow);

	}

	public function testProofSameYearShowsDoubt(): void {

		if($this->prepare(FALSE) === FALSE) {
			return;
		}

		[$eProof, $eCashflow] = $this->createAttached(FALSE);

		$this->assertDoubt($this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $this->choose($eCashflow)), 'bank/cashflow'), [\bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE, $eProof)], 'la facture rattachée du même exercice, sans écriture');
		$this->assertNothingWritten($eCashflow);

	}

	/** Deux doutes, une seule case cochée : la réponse montre les deux, la première encore cochée. */
	public function testTwoDoubtsKeepTheChosenOne(): void {

		if($this->prepare(FALSE) === FALSE) {
			return;
		}

		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(FALSE);
		$cOperation = $this->choose($eCashflow);
		$keyProof = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE, $eProof);
		$keyOpen = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($this->createInvoice($eThirdParty, abs($eCashflow['amount']))));

		$action = $this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $cOperation, [$keyProof]), 'bank/cashflow');

		$this->assertDoubt($action, [$keyProof, $keyOpen], 'le justificatif et la facture ouverte');

		if($action instanceof \ViewAction) {
			$h = new \bank\CashflowUi()->getAllocateAlert(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->writingAlerts);
			$this->assertEquals([1, 2], [substr_count($h, 'checked="checked"'), substr_count($h, 'type="checkbox"')], 'une case cochée sur deux');
		}

		$this->assertNothingWritten($eCashflow);

	}

	public function testProofOtherYearIsRefused(): void {

		if($this->prepare(FALSE) === FALSE) {
			return;
		}

		$eFinancialYearPrevious = $this->openPrevious();

		[$eProof, $eCashflow] = $this->createAttached(FALSE);
		$cOperation = $this->choose($eCashflow);

		// Sans build() : la date que la lecture aurait posée
		ProofLib::update(new Proof(['id' => $eProof['id'], 'date' => date('Y-m-d', strtotime($eFinancialYearPrevious['endDate'].' - 10 days'))]), ['date']);

		$action = $this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $cOperation, [\bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE, $eProof)]), 'bank/cashflow');

		$this->assertAlert($action, [], ['Cashflow::writingAlert.proofInvoiceYear'], 'la facture rattachée d\'un exercice précédent ouvert, case cochée ou non');
		$this->assertNothingWritten($eCashflow);

	}

	public function testProofClosedShowsDoubt(): void {

		if($this->prepare(TRUE) === FALSE) {
			return;
		}

		$eFinancialYearPrevious = $this->openPrevious();

		// Sans FinancialYearLib : la clôture écrirait ses écritures, seul compte ici l'état de l'exercice
		\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		[$eProof, $eCashflow] = $this->createAttached(TRUE, date('Y-m-d', strtotime($eFinancialYearPrevious['endDate'].' - 10 days')));

		$this->assertDoubt($this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $this->choose($eCashflow)), 'bank/cashflow'), [\bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE_CLOSED, $eProof)], 'la facture rattachée d\'un exercice clos');
		$this->assertNothingWritten($eCashflow);

	}

	public function testProofNextShowsDoubt(): void {

		if($this->prepare(TRUE) === FALSE) {
			return;
		}

		[$eProof, $eCashflow] = $this->createAttached(TRUE, date('Y-m-d', strtotime($this->getFinancialYear()['endDate'].' + 10 days')));

		$this->assertDoubt($this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $this->choose($eCashflow)), 'bank/cashflow'), [\bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE_NEXT, $eProof)], 'la facture rattachée de l\'exercice suivant');
		$this->assertNothingWritten($eCashflow);

	}

	/** L'avance au 4091, sans TVA, que la facture de l'exercice suivant solde : une charge, aucune dette. */
	public function testProofNextDepositIsSettled(): void {

		if(
			$this->prepare(TRUE) === FALSE or
			$this->requireAccount(self::SUPPLIER_DEPOSIT) === FALSE
		) {
			return;
		}

		$eFinancialYearNext = $this->openNext();
		$date = date('Y-m-d', strtotime($eFinancialYearNext['startDate'].' + 10 days'));
		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, $date);
		$amount = abs($eCashflow['amount']);

		$this->assertTrue(WritingLib::isWritable($this->eStructure, WritingLib::getProof($eProof['id']), $eFinancialYearNext), 'contrôle du décor : la fiche enregistre la facture avant l\'avance');

		$this->assertEquals([], $this->post($eCashflow, $this->getLine(self::SUPPLIER_DEPOSIT, \journal\Operation::DEBIT, $amount, $eThirdParty)), 'l\'avance au 4091 passe sans case');
		$this->assertEquals([0.0, $amount], [$this->getDebit($eCashflow), $this->getDeposit($eThirdParty)], 'ni charge ni TVA au paiement, l\'avance au 4091');
		$this->assertFalse(WritingLib::isWritable($this->eStructure, WritingLib::getProof($eProof['id']), $eFinancialYearNext), 'la fiche n\'enregistre plus la facture : le geste se fait au journal');

		$amountExcludingVat = round($amount / 1.2, 2);
		$fails = $this->createEntry($eFinancialYearNext, $date, $eProof['number'], $eThirdParty, [
			[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT, $amountExcludingVat, round($amount - $amountExcludingVat, 2)],
			[$eThirdParty->getSupplierAccountLabel(), \journal\Operation::CREDIT, $amount, 0.0],
			[$eThirdParty->getSupplierAccountLabel(), \journal\Operation::DEBIT, $amount, 0.0],
			[self::SUPPLIER_DEPOSIT, \journal\Operation::CREDIT, $amount, 0.0],
		]);

		$this->assertEquals([], $fails, 'la facture s\'enregistre au journal de l\'exercice suivant et solde l\'avance');
		$this->assertEquals([0.0, 0.0], [$this->getDeposit($eThirdParty), $this->getDebt($eThirdParty)], 'le 4091 et le 401 du fournisseur sont soldés');
		$this->assertEquals([[$date, \journal\Operation::DEBIT, $amountExcludingVat]], $this->getCharges($eThirdParty), 'une seule charge, hors taxe, dans l\'exercice de la facture');

	}

	public function testProofBeforeFirstShowsDoubt(): void {

		if($this->prepare(TRUE) === FALSE) {
			return;
		}

		[$eProof, $eCashflow] = $this->createAttached(TRUE, $this->getDateBeforeFirst());

		$this->assertDoubt($this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $this->choose($eCashflow)), 'bank/cashflow'), [\bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_INVOICE_BEFORE, $eProof)], 'la facture rattachée d\'avant le premier exercice');
		$this->assertNothingWritten($eCashflow);

	}

	public function testCreditNoteNextShowsDoubt(): void {

		if($this->prepare(TRUE) === FALSE) {
			return;
		}

		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, date('Y-m-d', strtotime($this->getFinancialYear()['endDate'].' + 10 days')), Proof::CREDIT_NOTE);
		$cOperation = $this->getLine(self::ACCOUNT_PURCHASE, \journal\Operation::CREDIT, abs($eCashflow['amount']), $eThirdParty);

		$this->assertDoubt($this->runPageRolledBack('doAllocate', 'POST', $this->getInput($eCashflow, $cOperation), 'bank/cashflow'), [\bank\WritingAlertLib::getKey(\bank\WritingAlertLib::PROOF_CREDIT_NOTE_NEXT, $eProof)], 'l\'avoir rattaché de l\'exercice suivant');
		$this->assertNothingWritten($eCashflow);

	}

	/** Le remboursement au 401, que l'avoir de l'exercice suivant solde : aucune charge diminuée avant lui. */
	public function testCreditNoteNextIsSettled(): void {

		if($this->prepare(TRUE) === FALSE) {
			return;
		}

		$eFinancialYearNext = $this->openNext();
		$date = date('Y-m-d', strtotime($eFinancialYearNext['startDate'].' + 10 days'));
		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, $date, Proof::CREDIT_NOTE);
		$amount = abs($eCashflow['amount']);

		$this->assertTrue(WritingLib::isWritable($this->eStructure, WritingLib::getProof($eProof['id']), $eFinancialYearNext), 'contrôle du décor : la fiche enregistre l\'avoir avant son remboursement');

		$this->assertEquals([], $this->post($eCashflow, $this->getLine($eThirdParty->getSupplierAccountLabel(), \journal\Operation::CREDIT, $amount, $eThirdParty)), 'le remboursement au compte du fournisseur passe sans case');
		$this->assertEquals([], $this->getCharges($eThirdParty), 'aucune charge ne diminue au remboursement');
		$this->assertFalse(WritingLib::isWritable($this->eStructure, WritingLib::getProof($eProof['id']), $eFinancialYearNext), 'la fiche n\'enregistre plus l\'avoir : le geste se fait au journal');

		$amountExcludingVat = round($amount / 1.2, 2);
		$fails = $this->createEntry($eFinancialYearNext, $date, $eProof['number'], $eThirdParty, [
			[$eThirdParty->getSupplierAccountLabel(), \journal\Operation::DEBIT, $amount, 0.0],
			[self::ACCOUNT_PURCHASE, \journal\Operation::CREDIT, $amountExcludingVat, round($amount - $amountExcludingVat, 2)],
		]);

		$this->assertEquals([], $fails, 'l\'avoir s\'enregistre au journal de l\'exercice suivant');
		$this->assertEquals(0.0, $this->getDebt($eThirdParty), 'le 401 du fournisseur est soldé');
		$this->assertEquals([[$date, \journal\Operation::CREDIT, $amountExcludingVat]], $this->getCharges($eThirdParty), 'la charge diminue une fois, hors taxe, dans l\'exercice de l\'avoir');

	}

	public function testGroupShowsDoubt(): void {

		if($this->prepare(FALSE) === FALSE) {
			return;
		}

		$amount = round(1000 + mt_rand(1, 99999) / 100, 2);
		$amountFirst = round($amount / 3, 2);
		$eThirdParty = $this->createThirdPartyByName('Fournisseur groupé '.uniqid());

		$eCashflowFirst = $this->createSuggested(\bank\Cashflow::DEBIT, $amountFirst, $eThirdParty);
		$eCashflowSecond = $this->createSuggested(\bank\Cashflow::DEBIT, round($amount - $amountFirst, 2), $eThirdParty);

		$hash = $this->createInvoice($eThirdParty, $amount);
		$key = \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::OPEN_INVOICE, $this->getSupplierLine($hash));

		$action = $this->runPageRolledBack('doAllocateGroup', 'POST', [
			'id' => (string)$eCashflowFirst['id'],
			'group' => [(string)$eCashflowFirst['id'], (string)$eCashflowSecond['id']],
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'date' => [$eCashflowFirst['date']],
			'accountNumber' => [self::ACCOUNT_PURCHASE],
			'accountLabel' => [\account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE)],
			'thirdParty' => [(string)$eThirdParty['id']],
			'description' => ['Achat groupé'],
			'document' => [''],
			'type' => [\journal\Operation::DEBIT],
			'amount' => [(string)$amount],
			'vatRate' => ['0'],
			'vatValue' => ['0'],
		], 'bank/cashflow');

		$this->assertDoubt($action, [$key], 'la saisie groupée');
		$this->assertNothingWritten($eCashflowFirst);

	}

	/** L'exercice du décor à l'engagement, pour la durée de la méthode. */
	private function prepare(bool $hasVat): bool {

		if($this->requireDecor() === FALSE) {
			return FALSE;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, $hasVat);

		return TRUE;

	}

	/** La réponse du doute : la case de la facture vue, et le refus rattaché à sa zone. */
	private function assertDoubt(\Action $action, array $keys, string $label): void {
		$this->assertAlert($action, $keys, ['Cashflow::writingAlert.check'], $label);
	}

	/** La réponse qui reprend la zone des doutes : les cases qu'elle pose, et les refus qu'elle porte. */
	private function assertAlert(\Action $action, array $keys, array $fails, string $label): void {

		if($this->assertTrue($action instanceof \ViewAction, $label.' : la page répond par la case du doute, '.get_class($action).' '.json_encode($this->getFails($action))) === FALSE) {
			return;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$this->assertEquals(':doAllocateAlert', new \ReflectionProperty(\ViewAction::class, 'path')->getValue($action), $label.' : la vue des doutes');
		$this->assertEquals($keys, array_column($data->writingAlerts, 'key'), $label.' : la case nomme la facture ouverte');
		$this->assertEquals($fails, $this->getFailNames($data->fw), $label.' : les refus de la réponse');

	}

	/** Après l'annulation, aucune écriture de l'opération n'a survécu, et elle garde son statut d'avant l'envoi. */
	private function assertNothingWritten(\bank\Cashflow $eCashflow): void {

		$this->assertEquals(0, \journal\OperationCashflow::model()->whereCashflow($eCashflow)->count(), 'aucune écriture rattachée à l\'opération ne survit au refus');
		$this->assertEquals($eCashflow['status'], \bank\Cashflow::model()->whereId($eCashflow['id'])->getValue('status'), 'l\'opération garde son statut');

	}

}
?>

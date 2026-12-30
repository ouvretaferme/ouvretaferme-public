<?php
namespace cash;

/**
 * Un brouillon dont l'opération bancaire n'existe plus s'en détache et redevient un versement saisi à la main
 * (`CashLib::detachCashflowMissing()`) : ni la date, ni le montant, ni le solde du cahier ne changent. Une ligne validée
 * se compte et reste telle quelle.
 *
 * Aucun cas ne parcourt les quatre régimes : la reprise ne lit que le statut de la ligne et son lien à l'opération, et ce
 * que devient à l'import un versement saisi à la main s'éprouve dans `preaccounting/test/FecCash.t.php`.
 *
 * Lancement : dev/test package=cash file=CashflowMissing
 */
class CashflowMissingTest extends RegisterFixtureTest {

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => $this->createMethod());
	}

	/** Une ligne reliée à une opération, que la suppression du compte bancaire emporte quand `$isDeleted` est vrai. */
	private function createLinked(Register $eRegister, float $amount, bool $isDeleted): Cash {

		$eCash = new Cash([
			'register' => $eRegister,
			'date' => CashUi::getFirstDate(),
			'type' => Cash::DEBIT,
			'source' => Cash::BANK_MANUAL,
			'description' => 'Versement en banque',
			'amountIncludingVat' => $amount,
			'amountExcludingVat' => NULL,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
			'accountNumber' => NULL,
		]);

		CashLib::create($eCash);

		$eCashflow = $this->createCashflow(\bank\Cashflow::CREDIT, $amount, 'Versement d\'espèces');

		CashLib::reconcile(CashLib::getById($eCash['id']), $eCashflow);

		if($isDeleted) {
			\bank\Cashflow::model()->whereId($eCashflow['id'])->delete();
		}

		return $eCash;

	}

	private function getLine(Cash $eCash): array {

		$eCashStored = Cash::model()
			->select(['cashflow', 'source', 'status', 'date', 'type', 'amountIncludingVat', 'position'])
			->whereId($eCash['id'])
			->get();

		return [
			'cashflow' => $eCashStored['cashflow']->empty() ? NULL : $eCashStored['cashflow']['id'],
		] + $eCashStored->extracts(['source', 'status', 'date', 'type', 'amountIncludingVat', 'position']);

	}

	private function countSignatures(Cash $eCash): int {

		return \securing\Signature::model()
			->whereSource(\securing\Signature::CASH)
			->whereReference($eCash['id'])
			->count();

	}

	public function testOnlyTheMissingCashflowIsDetached(): void {

		$eRegister = $this->createRegisterOpen(100.0);

		$eCashMissing = $this->createLinked($eRegister, 30.0, isDeleted: TRUE);
		$eCashKept = $this->createLinked($eRegister, 20.0, isDeleted: FALSE);

		$missing = $this->getLine($eCashMissing);
		$kept = $this->getLine($eCashKept);
		$balance = $this->getBalance($eRegister);
		$nSignature = $this->countSignatures($eCashMissing);

		$this->assertTrue($missing['cashflow'] !== NULL, 'le brouillon cite encore l\'opération supprimée');
		$this->assertTrue($kept['cashflow'] !== NULL, 'le voisin cite une opération qui existe');
		$this->assertEquals(Cash::BANK_CASHFLOW, $missing['source']);

		$this->assertEquals(0, CashLib::detachCashflowMissing(), 'aucune ligne validée n\'est dans ce cas');

		$this->assertEquals(['cashflow' => NULL, 'source' => Cash::BANK_MANUAL] + $missing, $this->getLine($eCashMissing), 'seuls le lien et la source du brouillon changent');
		$this->assertEquals($kept, $this->getLine($eCashKept), 'une ligne dont l\'opération existe ne change pas');
		$this->assertEquals($balance, $this->getBalance($eRegister), 'le solde du cahier non plus');

		$this->assertEquals($nSignature + 1, $this->countSignatures($eCashMissing), 'le brouillon est signé de nouveau, ses signatures d\'avant restent');
		$this->assertLastSignatureMatches($eCashMissing);

		CashLib::detachCashflowMissing();

		$this->assertEquals($nSignature + 1, $this->countSignatures($eCashMissing), 'un second passage n\'écrit rien');

	}

	/** Le cahier levait un avertissement par ligne à chaque affichage (`\proof\CashLib::fillCashes()`). */
	public function testTheRegisterIsDisplayedAgain(): void {

		$eCash = $this->createLinked($this->createRegisterOpen(100.0), 30.0, isDeleted: TRUE);

		$this->assertEquals(1, count($this->getDisplayWarnings($eCash)), 'avant la reprise, l\'affichage de la ligne avertit');

		CashLib::detachCashflowMissing();

		$this->assertEquals([], $this->getDisplayWarnings($eCash), 'après la reprise, il n\'avertit plus');

	}

	/** Ce que la structure peut faire du brouillon détaché : le modifier, le rapprocher de l'opération revenue, le supprimer. */
	public function testADetachedDraftIsOpenAgain(): void {

		$eRegister = $this->createRegisterOpen(100.0);
		$eCash = $this->createLinked($eRegister, 30.0, isDeleted: TRUE);
		$eCashDeleted = $this->createLinked($eRegister, 20.0, isDeleted: TRUE);

		CashLib::detachCashflowMissing();

		$this->assertTrue(CashLib::getById($eCash['id'])->acceptUpdate(), 'il se modifie');

		$eCashflow = $this->createCashflow(\bank\Cashflow::CREDIT, 30.0, 'Versement d\'espèces');
		CashLib::reconcile(CashLib::getById($eCash['id']), $eCashflow);

		$this->assertEquals($eCashflow['id'], $this->getLine($eCash)['cashflow'], 'il se rapproche de l\'opération revenue');

		$eCashDeleted = CashLib::getById($eCashDeleted['id']);

		$this->assertTrue($eCashDeleted->acceptDelete(), 'il se supprime');

		CashLib::delete($eCashDeleted);

		$this->assertEquals(Cash::DELETED, $this->getLine($eCashDeleted)['status']);

	}

	/** Validée sans compte, l'import en comptabilité la retiendrait : elle peut recevoir ce compte. */
	public function testADetachedDraftValidatedReceivesItsAccount(): void {

		$eCash = $this->createLinked($this->createRegisterOpen(100.0, hasAccounts: TRUE), 30.0, isDeleted: TRUE);

		CashLib::detachCashflowMissing();
		CashLib::validateUntilDate($eCash['register'], $eCash['date']);

		$eCash = CashLib::getById($eCash['id']);

		$this->assertEquals(Cash::VALID, $eCash['status']);
		$this->assertTrue($eCash->acceptAccountCompletion(), 'la ligne validée sans compte se complète');

	}

	public function testAValidatedLineIsCountedAndKept(): void {

		$eCash = $this->createLinked($this->createRegisterOpen(100.0), 30.0, isDeleted: TRUE);

		CashLib::validateUntilDate($eCash['register'], $eCash['date']);

		$line = $this->getLine($eCash);
		$nSignature = $this->countSignatures($eCash);

		$this->assertEquals(Cash::VALID, $line['status']);
		$this->assertEquals(1, CashLib::detachCashflowMissing(), 'la ligne validée est comptée');
		$this->assertEquals($line, $this->getLine($eCash), 'et ne change pas');
		$this->assertEquals($nSignature, $this->countSignatures($eCash), 'ni ne se signe de nouveau');

	}

	/**
	 * La reprise d'une ligne validée par `detachCashflowManual()` : seuls le lien et la source changent, la ligne est signée de
	 * nouveau, et ce qu'elle citait entre au journal.
	 */
	public function testAValidatedLineIsDetachedWithItsTrace(): void {

		$eRegister = $this->createRegisterOpen(100.0, hasAccounts: TRUE);
		$eCash = $this->createLinked($eRegister, 30.0, isDeleted: TRUE);
		$eCashKept = $this->createLinked($eRegister, 20.0, isDeleted: FALSE);

		CashLib::validateUntilDate($eRegister, $eCash['date']);

		$line = $this->getLine($eCash);
		$kept = $this->getLine($eCashKept);
		$balance = $this->getBalance($eRegister);
		$nSignature = $this->countSignatures($eCash);

		$cCash = CashLib::getCashflowMissing(Cash::VALID, lock: TRUE);

		$this->assertEquals([$eCash['id']], $cCash->getIds(), 'seule la ligne sans son opération est relevée');

		CashLib::detachCashflowManual($cCash->first());

		$this->assertEquals(['cashflow' => NULL, 'source' => Cash::BANK_MANUAL] + $line, $this->getLine($eCash));
		$this->assertEquals($kept, $this->getLine($eCashKept), 'la voisine ne change pas');
		$this->assertEquals($balance, $this->getBalance($eRegister), 'le solde du cahier non plus');
		$this->assertEquals($nSignature + 1, $this->countSignatures($eCash), 'la signature d\'avant reste, une nouvelle s\'y ajoute');
		$this->assertLastSignatureMatches($eCash);

		$eLog = \securing\Log::model()
			->select(['data'])
			->whereEvent(\securing\LogSetting::EVENT_CASH_CASHFLOW)
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertEquals($eCash['id'], $eLog['data']['cash']['id']);
		$this->assertEquals($line['cashflow'], $eLog['data']['before']['id'], 'le journal garde l\'opération d\'avant');
		$this->assertEquals([Cash::BANK_CASHFLOW, Cash::BANK_MANUAL], [$eLog['data']['sourceBefore'], $eLog['data']['sourceAfter']], 'et la source d\'avant');

		$this->assertTrue(CashLib::getCashflowMissing(Cash::VALID)->empty(), 'rejouée, la reprise ne trouve plus rien');

	}

	/** Une fois détachée, la ligne validée se complète d'un compte ou se rapproche de l'opération revenue. */
	public function testAValidatedLineDetachedIsReconciledAgain(): void {

		$eCash = $this->createLinked($this->createRegisterOpen(100.0, hasAccounts: TRUE), 30.0, isDeleted: TRUE);

		CashLib::validateUntilDate($eCash['register'], $eCash['date']);

		$this->assertFalse(CashLib::getById($eCash['id'])->acceptAccountCompletion(), 'avant la reprise, elle ne reçoit pas de compte');
		$this->assertFalse(CashLib::getById($eCash['id'])->acceptReconcile(), 'ni ne se rapproche');

		CashLib::detachCashflowManual(CashLib::getById($eCash['id']));

		$this->assertTrue(CashLib::getById($eCash['id'])->acceptAccountCompletion());

		$eCashflow = $this->createCashflow(\bank\Cashflow::CREDIT, 30.0, 'Versement d\'espèces');
		CashLib::reconcile(CashLib::getById($eCash['id']), $eCashflow);

		$this->assertEquals($eCashflow['id'], $this->getLine($eCash)['cashflow']);
		$this->assertEquals(Cash::VALID, $this->getLine($eCash)['status']);
		$this->assertLastSignatureMatches($eCash);

	}

	public function testADeletedLineIsLeftAlone(): void {

		$eCash = $this->createLinked($this->createRegisterOpen(100.0), 30.0, isDeleted: TRUE);

		CashLib::delete(CashLib::getById($eCash['id']));

		$line = $this->getLine($eCash);
		$nSignature = $this->countSignatures($eCash);

		$this->assertEquals(0, CashLib::detachCashflowMissing(), 'une ligne supprimée ne se compte pas');
		$this->assertEquals($line, $this->getLine($eCash), 'et ne change pas');
		$this->assertEquals($nSignature, $this->countSignatures($eCash));

	}

	private function getBalance(Register $eRegister): float {

		return Register::model()
			->whereId($eRegister['id'])
			->getValue('balance');

	}

	/** Les avertissements PHP que lève l'affichage de la ligne. */
	private function getDisplayWarnings(Cash $eCash): array {

		$eCash = CashLib::getById($eCash['id']);
		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			\proof\CashLib::fillCashes(new \Collection([$eCash['id'] => $eCash]));
		} finally {
			restore_error_handler();
		}

		return $warnings;

	}

}
?>

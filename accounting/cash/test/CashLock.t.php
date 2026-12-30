<?php
namespace cash;

/**
 * Les gardes que la saisie, le rapprochement d'une transaction et la correction d'un écart de caisse relisent sous
 * verrou dans la transaction qui écrit. Chaque cas passe au Lib un élément jugé avant qu'une autre écriture validée
 * ne le rende faux : c'est l'état où une seconde requête simultanée laisse la première, une fois le verrou obtenu.
 *
 * Les cahiers et la vente sont ceux du décor de caisse (`RegisterFixtureTest`), sur F5, montés dans la transaction de
 * la méthode. Une transaction que « l'autre requête » a rapprochée l'est par le modèle : seul compte ici son statut,
 * que le rapprochement aurait écrit avec le reste.
 *
 * Lancement : dev/test package=cash file=CashLock
 */
class CashLockTest extends RegisterFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;
	const AMOUNT = 38.60;
	const INITIAL_BALANCE = 1000.00;

	protected function getMethod(): \payment\Method {

		return $this->once('method', fn() => $this->createMethod());

	}

	/** Le cahier qui reçoit les transactions, monté au premier appel : les cas qui le lisent plusieurs fois parlent du même. */
	private function getRegisterTransaction(): Register {

		return $this->once('registerTransaction', fn() => $this->createRegisterOpen(self::INITIAL_BALANCE, $this->getMethod(), TRUE));

	}

	private function getRegisterManual(): Register {

		return $this->once('registerManual', fn() => $this->createRegisterOpen(self::INITIAL_BALANCE, $this->createMethod(), TRUE));

	}

	/**
	 * Une transaction en attente, datée du jour. Son import doit exister, la propriété n'étant pas nullable ; il reste
	 * en cours, comme pendant une synchronisation.
	 */
	private function createTransaction(Register $eRegister, string $type, float $amount): Transaction {

		$eImport = new Import([
			'register' => $eRegister,
			'partner' => Import::STRIPE,
			'startDate' => \Clock::datetime(),
			'endDate' => \Clock::datetime(),
			'result' => [],
			'status' => Import::PROCESSING,
		]);

		ImportLib::create($eImport);

		$eTransaction = new Transaction([
			'register' => $eRegister,
			'partner' => Transaction::STRIPE,
			'import' => $eImport,
			'externalId' => 'cash_lock_'.uniqid(),
			'date' => \Clock::datetime(),
			'amount' => $amount,
			'fee' => NULL,
			'type' => $type,
			'status' => Transaction::WAITING,
		]);

		TransactionLib::create($eTransaction);

		return $eTransaction;

	}

	/** Une transaction lue en attente, puis rapprochée par une autre requête avant que le geste ne l'écrive. */
	private function createTransactionReconciledSinceRead(): Transaction {

		$eTransaction = $this->createTransaction($this->getRegisterTransaction(), Transaction::CREDIT, self::AMOUNT);
		$eTransactionRead = TransactionLib::getById($eTransaction['id']);

		$this->assertEquals(Transaction::WAITING, $eTransactionRead['status'], 'contrôle du décor : la transaction est lue en attente');

		// Sans le Lib : seul le statut que le rapprochement concurrent écrit compte ici
		Transaction::model()->update($eTransaction, ['status' => Transaction::RECONCILED]);

		return $eTransactionRead;

	}

	private function getPayment(\selling\Sale $eSale): \payment\Payment {

		return \payment\Payment::model()
			->select(['sale' => \selling\Sale::getSelection()] + \payment\Payment::getSelection())
			->whereSale($eSale)
			->get();

	}

	private function countCashByTransaction(Transaction $eTransaction): int {

		return Cash::model()
			->whereTransaction($eTransaction)
			->whereStatus('!=', Cash::DELETED)
			->count();

	}

	private function buildSettlement(Transaction $eTransaction): Cash {

		return new Cash([
			'register' => $this->getRegisterTransaction(),
			'transaction' => $eTransaction,
			'source' => Cash::BANK_MANUAL,
			'type' => $eTransaction->getCashType(),
			'date' => substr($eTransaction['date'], 0, 10),
			'amountIncludingVat' => $eTransaction['amount'],
			'settlesTransaction' => TRUE,
		]);

	}

	public function testAReconciliationOfATransactionReconciledSinceReadIsRefused(): void {

		$ePayment = $this->getPayment($this->createSale(self::AMOUNT, \Clock::date()));
		$this->assertTrue($ePayment->notEmpty(), 'contrôle du décor : la vente porte un règlement');

		$eTransactionRead = $this->createTransactionReconciledSinceRead();

		$refused = FALSE;

		try {
			TransactionLib::reconciliate($eTransactionRead, $ePayment);
		} catch(\NotExpectedAction) {
			$refused = TRUE;
		}

		$this->assertTrue($refused, 'la transaction rapprochée depuis la lecture refuse un second règlement');
		$this->assertTrue(TransactionLib::getById($eTransactionRead['id'])['payment']->empty(), 'et ne porte pas celui-ci');

	}

	public function testAReconciliationWithADocumentOfATransactionReconciledSinceReadCreatesNoPayment(): void {

		$eSale = $this->createSale(self::AMOUNT, \Clock::date(), withPayment: FALSE);
		$eTransactionRead = $this->createTransactionReconciledSinceRead();

		$refused = FALSE;

		try {
			TransactionLib::reconciliateWithElement($eTransactionRead, Cash::SELL_SALE, \selling\SaleLib::getById($eSale['id']));
		} catch(\NotExpectedAction) {
			$refused = TRUE;
		}

		$this->assertTrue($refused, 'la transaction rapprochée depuis la lecture refuse le document');
		$this->assertTrue($this->getPayment($eSale)->empty(), 'et aucun règlement n\'est créé sur la vente');

	}

	public function testASettlementIsWrittenOnceForATransaction(): void {

		$eTransaction = $this->createTransaction($this->getRegisterTransaction(), Transaction::CREDIT, self::AMOUNT);

		CashLib::create($this->buildSettlement(TransactionLib::getById($eTransaction['id'])));

		$this->assertEquals(1, $this->countCashByTransaction($eTransaction), 'contrôle du décor : la saisie en attente écrit sa ligne');
		$this->assertEquals(Transaction::RECONCILED, TransactionLib::getById($eTransaction['id'])['status'], 'contrôle du décor : et solde la transaction');

		$eTransactionRead = $this->createTransactionReconciledSinceRead();

		$refused = FALSE;

		try {
			CashLib::create($this->buildSettlement($eTransactionRead));
		} catch(\FailAction $e) {
			$refused = $e->getFailWatch()->has('Cash::transactionStale');
		}

		$this->assertTrue($refused, 'une saisie sur une transaction soldée depuis la lecture de la page est refusée par un message');
		$this->assertEquals(0, $this->countCashByTransaction($eTransactionRead), 'et n\'écrit aucune ligne');

	}

	public function testALineBeforeTheValidatedPeriodIsStillRefused(): void {

		$eRegister = $this->getRegisterManual();

		CashLib::create(new Cash([
			'register' => $eRegister,
			'source' => Cash::BANK_MANUAL,
			'type' => Cash::DEBIT,
			'date' => \Clock::date(),
			'amountIncludingVat' => 5.0,
		]));

		// Le cahier lu par la page avant la validation, que la saisie envoie ensuite
		$eRegisterRead = RegisterLib::getById($eRegister['id']);

		$this->assertEquals(1, RegisterLib::close($eRegister, \Clock::date()), 'contrôle du décor : la validation du jour passe la ligne');

		$refused = FALSE;

		try {
			CashLib::create(new Cash([
				'register' => $eRegisterRead,
				'source' => Cash::BANK_MANUAL,
				'type' => Cash::DEBIT,
				'date' => \Clock::date(),
				'amountIncludingVat' => 5.0,
			]));
		} catch(\FailAction $e) {
			$refused = $e->getFailWatch()->has('Cash::date.past');
		}

		$this->assertTrue($refused, 'une ligne datée dans la période validée depuis la lecture de la page reste refusée, jugée sous le verrou du cahier, par le message de la date validée');

	}

	public function testACountedGapIsWrittenOnce(): void {

		$eRegister = $this->getRegisterManual();

		$build = fn() => new Cash([
			'register' => RegisterLib::getById($eRegister['id']),
			'date' => \Clock::date(),
			'description' => 'Comptage',
		]);

		$expected = self::INITIAL_BALANCE - 12.40;

		$this->assertTrue(CashLib::correctBalance($build(), $expected), 'le premier envoi écrit l\'écart');
		$this->assertFalse(CashLib::correctBalance($build(), $expected), 'le second, qui suit le premier, ne trouve plus d\'écart');

		$cCash = Cash::model()
			->select(['type', 'amountIncludingVat'])
			->whereRegister($eRegister)
			->whereSource(Cash::BALANCE)
			->getCollection();

		$this->assertEquals(1, $cCash->count(), 'une seule ligne d\'écart');
		$this->assertEquals([Cash::DEBIT, 12.40], [$cCash->first()['type'], $cCash->first()['amountIncludingVat']], 'au sens et au montant du comptage');

	}

	/**
	 * Le comptage est ce qui fait foi : l'écart se mesure contre le solde du cahier au moment où il s'écrit. La page
	 * affiche 1 000,00 €, la caisse compte 1 005,00 €, et la page voit donc un excédent de 5,00 €. Une ligne de 10,00 €
	 * validée par une autre requête entre l'affichage et l'envoi porte le solde du cahier à 1 010,00 € : il manque
	 * alors 5,00 € dans la caisse, 1 005,00 - 1 010,00 = -5,00, un débit. Le crédit de la page aurait mené le cahier à
	 * 1 015,00 €, 10,00 € au-dessus de ce que contient la caisse.
	 */
	public function testACountedGapFollowsABalanceChangedSinceDisplay(): void {

		$eRegister = $this->getRegisterManual();
		$eRegisterRead = RegisterLib::getById($eRegister['id']);

		$this->assertEquals(self::INITIAL_BALANCE, $eRegisterRead['balance'], 'contrôle du décor : la page affiche le solde initial');

		// Sans le Lib : seul compte ici le solde que la validation concurrente aurait écrit avec sa ligne
		Register::model()->update($eRegister, ['balance' => new \Sql('balance + 10')]);

		$counted = self::INITIAL_BALANCE + 5.00;

		$this->assertTrue(CashLib::correctBalance(new Cash([
			'register' => $eRegisterRead,
			'date' => \Clock::date(),
			'description' => 'Comptage',
		]), $counted), 'l\'écart s\'écrit');

		$eCash = Cash::model()
			->select(['type', 'amountIncludingVat'])
			->whereRegister($eRegister)
			->whereSource(Cash::BALANCE)
			->get();

		$this->assertEquals([Cash::DEBIT, 5.00], [$eCash['type'], $eCash['amountIncludingVat']], 'l\'écart est un débit de 5,00 €, mesuré contre le solde relu sous verrou');
		$this->assertEquals(self::INITIAL_BALANCE + 10.00, RegisterLib::getById($eRegister['id'])['balance'], 'contrôle du décor : le solde validé porte la ligne concurrente, et ce solde moins le débit rend le comptage');

	}

}
?>

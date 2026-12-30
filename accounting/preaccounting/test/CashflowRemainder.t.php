<?php
namespace preaccounting;

/**
 * La pièce liée à une opération bancaire que d'autres écritures ou un règlement rapproché enregistrent en partie, modifiée au
 * livre-journal. Le total saisi vaut celui de la pièce, dont la ligne de banque reste telle quelle, ou exactement ce que les
 * autres laissent de l'opération, et la ligne de banque prend ce reste (`OperationLib::prepareOperations()`). Elle
 * ne peut qu'y être ramenée : une écriture n'est jamais augmentée, l'opération se saisit de nouveau en entier.
 *
 * Aucune saisie n'écrit une pièce au compte d'une autre banque que celle de l'opération : seul un FEC le fait, et le décor
 * l'écrit donc par `OperationLib::createFromValues()`, comme son import. La modification passe par sa page.
 *
 * Lancement : dev/test package=preaccounting file=CashflowRemainder
 */
class CashflowRemainderTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const AUTHOR = 'decor.f5.admin@example.org';

	private const TENUES = [
		'à l\'engagement' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL],
		'en trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH],
		'au livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH],
	];

	private const BANK_OTHER = '5129';

	/**
	 * Une pièce de 200,00 dont les autres ne laissent que 80,00, au compte d'une autre banque ou dans un virement interne, dont
	 * elle a les deux lignes. Ramenée à ce reste, elle le prend et garde le compte et le sens de sa ligne de banque. Corrigée
	 * sans changer de total, elle garde son montant, qu'il dépasse le reste ou l'égale déjà. Un autre total est refusé.
	 *
	 * Le livre des recettes n'a qu'un compte de banque : la pièce y est écrite, et la modification d'un virement interne refusée.
	 */
	public function testPieceOfAnotherBankTakesTheRemainder(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$labelBank = \account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS);

		foreach(self::TENUES as $tenue => [$accountingMode, $accountingType]) {

			$this->setTenue($accountingMode, $accountingType);

			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);
			$labelOther = $isCashReceipts ? $labelBank : \account\AccountLabelLib::pad(self::BANK_OTHER);
			$labelCounterpart = $this->getCounterpart($accountingType);

			foreach([
				'une autre banque, un règlement rapproché' => [200.00, 200.00, TRUE, FALSE],
				'une autre banque, une seconde pièce' => [200.00, 200.00, FALSE, FALSE],
				'une autre banque, un paiement' => [-200.00, 200.00, FALSE, FALSE],
				'un virement interne' => [200.00, 200.00, FALSE, TRUE],
				'un virement interne, un paiement' => [-200.00, 200.00, FALSE, TRUE],
				'une autre banque, déjà au reste' => [200.00, 80.00, FALSE, FALSE],
				'un virement interne, déjà au reste' => [200.00, 80.00, FALSE, TRUE],
			] as $case => [$amountCashflow, $amountPiece, $isReconciled, $isTransfer]) {

				$label = $tenue.', '.$case.' : ';
				$typeBank = ($amountCashflow > 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT;
				$type = ($amountCashflow > 0.0) ? \journal\Operation::CREDIT : \journal\Operation::DEBIT;

				$eCashflow = $this->createCashflowOnBankAccount(($amountCashflow > 0.0) ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amountCashflow, 'Virement du décor FEC');

				if($isReconciled) {
					$this->reconcile($eCashflow, 120.00);
				} else {
					$this->createPiece($eCashflow, [[$typeBank, $labelBank, 120.00], [$type, $labelCounterpart, 120.00]]);
				}

				$labelEntered = $isTransfer ? $labelOther : $labelCounterpart;

				$hash = $this->createPiece($eCashflow, [
					[$typeBank, $isTransfer ? $labelBank : $labelOther, $amountPiece],
					[$type, $labelEntered, $amountPiece],
				]);

				$update = fn(float $amount, string $description): string => $this->update($eCashflow, $hash, [[$type, $labelEntered, $amount]], $description);

				$getExpected = fn(float $amount): array => $isTransfer ?
					[[$labelBank, $typeBank, $amount], [$labelOther, $type, $amount]] :
					[[$labelOther, $typeBank, $amount]];

				$before = $this->readLines($hash);

				if($isTransfer and $isCashReceipts) {

					$this->assertTrue(str_contains($update(80.00, 'Le reste'), 'Operation::attach.bankAccount'), $label.'la modification est refusée');
					$this->assertEquals($before, $this->readLines($hash), $label.'la pièce refusée ne change pas');

					continue;

				}

				$this->assertEquals(\ViewAction::class, $update($amountPiece, 'Libellé corrigé'), $label.'le libellé se corrige');
				$this->assertEquals($getExpected($amountPiece), $this->readBankLines($hash), $label.'les lignes de banque gardent leur montant');

				$before = $this->readLines($hash);
				$this->assertTrue(in_array('Libellé corrigé', array_column($before, 3), TRUE), $label.'le libellé est enregistré');

				$this->assertTrue(str_contains($update(150.00, 'Autre total'), 'Operation::cashflow.unbalanced'), $label.'un autre total est refusé');
				$this->assertEquals($before, $this->readLines($hash), $label.'la pièce refusée ne change pas');

				$this->assertEquals(\ViewAction::class, $update(80.00, 'Le reste'), $label.'la pièce est enregistrée au reste');
				$this->assertEquals($getExpected(80.00), $this->readBankLines($hash), $label.'les lignes de banque sont au reste, aux mêmes comptes et dans le même sens');

			}

		}

	}

	/** Un règlement rapproché de toute l'opération ne laisse rien : deux lignes qui s'annulent n'écrivent pas une banque à 0,00 €. */
	public function testNothingRemains(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach(self::TENUES as $tenue => [$accountingMode, $accountingType]) {

			$this->setTenue($accountingMode, $accountingType);

			$labelCounterpart = $this->getCounterpart($accountingType);

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Virement du décor FEC');
			$this->reconcile($eCashflow, 120.00);

			$hash = $this->createPiece($eCashflow, [
				[\journal\Operation::DEBIT, \account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS), 120.00],
				[\journal\Operation::CREDIT, $labelCounterpart, 120.00],
			]);

			$before = $this->readLines($hash);

			$action = $this->update($eCashflow, $hash, [
				[\journal\Operation::CREDIT, $labelCounterpart, 50.00],
				[\journal\Operation::DEBIT, $labelCounterpart, 50.00],
			], 'Sans banque');

			$this->assertTrue(str_contains($action, 'Operation::cashflow.unbalanced'), $tenue.' : deux lignes qui s\'annulent sont refusées');
			$this->assertEquals($before, $this->readLines($hash), $tenue.' : la pièce garde sa ligne de banque');

		}

	}

	/**
	 * L'écriture importée d'un règlement de 120,00 sur 200,00 reçus garde ses 120,00, même quand un second règlement de 80,00, à
	 * importer, n'a plus de rapprochement. Portée à 200,00, elle aurait l'argent des deux, et l'import du second le compterait
	 * encore : 280,00 en banque.
	 */
	public function testEntryOfAPaymentDoesNotTakeAnotherOne(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$labelBank = \account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS);

		$this->setTenue(...self::TENUES['à l\'engagement']);

		foreach(['seul' => FALSE, 'avec un second règlement' => TRUE] as $case => $hasOther) {

			$label = $case.' : ';

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 200.00, 'Virement du décor FEC');
			$ePayment = $this->reconcile($eCashflow, 120.00);

			if($hasOther) {
				$ePaymentOther = $this->reconcile($eCashflow, 80.00);
				$this->cancelInvoicing($ePaymentOther);
			}

			$this->importInvoices($ePayment);

			$hash = (string)$this->getHash($ePayment);
			$labelThird = $this->getCounterpart(\financialYear\FinancialYear::ACCRUAL);
			$update = fn(float $amount, string $description): string => $this->update($eCashflow, $hash, [[\journal\Operation::CREDIT, $labelThird, $amount]], $description);

			$this->assertEquals(\ViewAction::class, $update(120.00, 'Libellé corrigé'), $label.'le libellé se corrige');

			$before = $this->readLines($hash);

			$this->assertEquals([
				[$labelThird, \journal\Operation::CREDIT, 120.00, 'Libellé corrigé'],
				[$labelBank, \journal\Operation::DEBIT, 120.00, 'Virement du décor FEC'],
			], $before, $label.'l\'écriture garde le montant du règlement');

			$this->assertTrue(str_contains($update(200.00, 'Opération entière'), 'Operation::cashflow.unbalanced'), $label.'portée au-dessus du règlement, elle est refusée');
			$this->assertEquals($before, $this->readLines($hash), $label.'l\'écriture refusée ne change pas');

			if($hasOther) {

				$this->invoiceAgain($ePaymentOther);
				$this->importInvoices($ePaymentOther);

				$this->assertTrue($this->getHash($ePaymentOther) !== NULL, $label.'le second règlement est importé');
				$this->assertEquals(200.00, $this->getBankAmount($eCashflow), $label.'la banque a l\'argent reçu, une fois');

			}

		}

	}

	/**
	 * 300,00 reçus, une pièce de 200,00, et des règlements de 100,00 sans rapprochement. La pièce ne se complète pas à 300,00 : au
	 * livre des recettes, l'écriture d'un règlement déjà importé n'a pas de ligne de banque, le reste ne la voit pas, et les
	 * recettes seraient de 400,00.
	 */
	public function testPieceIsNeverIncreased(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$labelBank = \account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS);

		foreach(self::TENUES as $tenue => [$accountingMode, $accountingType]) {

			$this->setTenue($accountingMode, $accountingType);

			$labelCounterpart = $this->getCounterpart($accountingType);

			foreach([
				'règlement à importer' => [FALSE, FALSE],
				'règlement importé' => [TRUE, FALSE],
				'un règlement importé, l\'autre à importer' => [TRUE, TRUE],
			] as $case => [$isImported, $hasOther]) {

				$label = $tenue.', '.$case.' : ';

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
				$ePayment = $this->reconcile($eCashflow, 100.00);

				if($hasOther) {
					$ePaymentOther = $this->reconcile($eCashflow, 100.00);
					$this->cancelInvoicing($ePaymentOther);
				}

				$hash = $this->createPiece($eCashflow, [
					[\journal\Operation::DEBIT, $labelBank, 200.00],
					[\journal\Operation::CREDIT, $labelCounterpart, 200.00],
				]);

				if($isImported) {
					$this->importInvoices($ePayment);
				}

				\bank\ReconciliationLib::deleteByPayment($ePayment);

				$this->assertDecorPresent(
					($this->getHash($ePayment) !== NULL) === $isImported and
					\bank\Reconciliation::model()->whereCashflow($eCashflow)->exists() === FALSE,
					$label.'aucun règlement n\'est rapproché'
				);

				$before = $this->readLines($hash);

				$this->assertTrue(str_contains($this->update($eCashflow, $hash, [[\journal\Operation::CREDIT, $labelCounterpart, 300.00]], 'Opération entière'), 'Operation::cashflow.unbalanced'), $label.'la pièce est refusée');
				$this->assertEquals($before, $this->readLines($hash), $label.'la pièce refusée ne change pas');

				if($hasOther) {

					$this->invoiceAgain($ePaymentOther);
					$this->importInvoices($ePaymentOther);

					$this->assertEquals(NULL, $this->getHash($ePaymentOther), $label.'l\'autre règlement est écarté de l\'import');

					if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
						$this->assertEquals(300.00, $this->getReceipts($eCashflow), $label.'les recettes sont l\'argent reçu, une fois');
					} else {
						$this->assertEquals(300.00, $this->getBankAmount($eCashflow), $label.'la banque a l\'argent reçu, une fois');
					}

				}

			}

		}

	}

	/**
	 * 300,00 reçus, dont 200,00 saisis et un règlement de 100,00 qui perd son rapprochement. L'opération est affectée : la banque
	 * n'y ajoute rien. L'écriture supprimée, l'opération se saisit en entier, et l'import n'ajoute rien.
	 */
	public function testCashflowIsEnteredAgainInFull(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach(self::TENUES as $tenue => [$accountingMode, $accountingType]) {

			$this->setTenue($accountingMode, $accountingType);

			$account = ($accountingType === \financialYear\FinancialYear::ACCRUAL) ? '411' : self::ACCOUNT_SALE;
			$label = $tenue.' : ';

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 300.00, 'Virement du décor FEC');
			$ePayment = $this->reconcile($eCashflow, 100.00);

			$this->assertEquals(\ReloadAction::class, $this->allocate($eCashflow, $account, 200.00), $label.'le reste est saisi');

			\bank\ReconciliationLib::deleteByPayment($ePayment);

			$this->assertEquals(\FailAction::class.' bank\\Cashflow::allocate.allocated', $this->allocate($eCashflow, $account, 100.00), $label.'l\'opération affectée n\'accepte pas de seconde saisie');

			$eOperation = \journal\OperationCashflow::model()
				->select(['operation' => ['id']])
				->whereCashflow($eCashflow)
				->getCollection()
				->first()['operation'];

			$this->assertEquals(\ReloadAction::class, $this->executePageAction('journal/operation:doDelete', ['id' => $eOperation['id']]), $label.'l\'écriture se supprime');
			$this->assertEquals(\ReloadAction::class, $this->allocate($eCashflow, $account, 300.00), $label.'l\'opération est saisie en entier');

			$this->importInvoices($ePayment);

			$this->assertEquals(300.00, $this->getBankAmount($eCashflow), $label.'la banque a l\'argent reçu, une fois');

		}

	}

	/**
	 * 200,00 reçus, dont 120,00 rapprochés et 150,00 écrits : rien ne reste à prendre, et une écriture rattachée ajouterait 70,00
	 * à la banque. Avec 50,00 écrits, elle prend les 30,00 qui restent.
	 */
	public function testNothingIsAttachedBeyondTheCashflow(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$labelBank = \account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS);

		foreach(['en trésorerie', 'au livre des recettes'] as $tenue) {

			[$accountingMode, $accountingType] = self::TENUES[$tenue];

			$this->setTenue($accountingMode, $accountingType);

			$labelCounterpart = $this->getCounterpart($accountingType);

			foreach([
				'dépassée' => [150.00, 70.00, FALSE],
				'enregistrée en partie' => [50.00, 30.00, TRUE],
			] as $case => [$amountPiece, $amountAttached, $isAccepted]) {

				$label = $tenue.', opération '.$case.' : ';

				$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 200.00, 'Virement du décor FEC');
				$this->reconcile($eCashflow, 120.00);

				$this->createPiece($eCashflow, [
					[\journal\Operation::DEBIT, $labelBank, $amountPiece],
					[\journal\Operation::CREDIT, $labelCounterpart, $amountPiece],
				]);

				$hash = $this->createLines(\journal\JournalSetting::HASH_LETTER_WRITE, [[\journal\Operation::CREDIT, \account\AccountLabelLib::pad(self::ACCOUNT_SALE), $amountAttached]]);
				$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Tiers du décor '.uniqid()]);
				\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : il ne vérifierait que le nom, que uniqid() rend unique

				$this->assertEquals($isAccepted ? [$eCashflow['id']] : [], \bank\CashflowLib::getForAttachQuery('', $this->getFinancialYear(), [$eCashflow['id']])->getIds(), $label.'proposée au rattachement ou non');

				$input = [
					'id' => $eCashflow['id'],
					'thirdParty' => $eThirdParty['id'],
					'operations' => \journal\OperationLib::getByHash($hash)->getIds(),
				];

				$this->assertEquals($isAccepted, \bank\CashflowLib::getById($eCashflow['id'], \bank\Cashflow::getSelection())->acceptAttach(), $label.'le menu la propose ou non');

				$action = $this->executePageAction('bank/cashflow:doAttach', $input);

				if($isAccepted) {
					$this->assertEquals(\ReloadAction::class, $action, $label.'l\'écriture est rattachée');
					$this->assertEquals(80.00, $this->getBankAmount($eCashflow), $label.'la banque a ce que le règlement laisse');
				} else {
					$this->assertTrue(str_contains($action, 'Cashflow::allocate.reconciliated'), $label.'l\'écriture est refusée, '.$action);
					$this->assertEquals(150.00, $this->getBankAmount($eCashflow), $label.'la banque ne change pas');
				}

			}

		}

	}

	private function setTenue(string $accountingMode, string $accountingType): void {

		$this->setAccountingMode($accountingMode);
		$this->setAccountingType($accountingType);

		// Sans build() : le cas pose l'assujettissement, que le formulaire de la configuration n'a pas à valider ici
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => FALSE]);

		\structure\Structure::getConnected()->conf()['hasVat'] = FALSE;

	}

	/** La facture de ce règlement est annulée : il perd son rapprochement, et n'est plus à importer. */
	private function cancelInvoicing(\payment\Payment $ePayment): void {
		\bank\ReconciliationLib::deleteByPayment($ePayment);
		\payment\Payment::model()->update($ePayment, ['status' => \payment\Payment::NOT_PAID]);
	}

	/** La vente de ce règlement est de nouveau facturée : il est à importer. */
	private function invoiceAgain(\payment\Payment $ePayment): void {
		\payment\Payment::model()->update($ePayment, ['status' => \payment\Payment::PAID]);
	}

	/** L'import des factures du mois de ce règlement, par la page. */
	private function importInvoices(\payment\Payment $ePayment): void {
		$this->executePageAction('preaccounting/sale:doImport', ['type' => 'invoice', 'from' => substr($ePayment['paidAt'], 0, 7).'-01']);
	}

	/** La saisie d'une écriture depuis l'opération bancaire, telle que son panneau la poste. */
	private function allocate(\bank\Cashflow $eCashflow, string $account, float $amount): string {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Tiers du décor '.uniqid()]);
		\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : il ne vérifierait que le nom, que uniqid() rend unique

		return $this->executePageAction('bank/cashflow:doAllocate', [
			'id' => $eCashflow['id'],
			'financialYear' => $this->getFinancialYear()['id'],
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_SELL)['id'] ?? NULL,
			'paymentMethod' => $this->getMethodTransfer()['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [$eCashflow['date']],
			'accountNumber' => [$account],
			'accountLabel' => [\account\AccountLabelLib::pad($account)],
			'description' => ['Vente du décor'],
			'document' => [''],
			'thirdParty' => [$eThirdParty['id']],
			'type' => [\journal\Operation::CREDIT],
			'amount' => [$amount],
			'vatRate' => ['0'],
			'vatValue' => ['0'],
		]);

	}

	private function getHash(\payment\Payment $ePayment): ?string {
		return \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];
	}

	/** Ce que les écritures de l'opération enregistrent en banque. */
	private function getBankAmount(\bank\Cashflow $eCashflow): float {
		return \bank\CashflowLib::getById($eCashflow['id'], \bank\Cashflow::getSelection())->getRecordedAmount();
	}

	/** Les recettes des écritures de l'opération, avec ou sans ligne de banque. */
	private function getReceipts(\bank\Cashflow $eCashflow): float {

		return round(\journal\OperationCashflow::model()
			->select(['operation' => ['accountLabel', 'type', 'amount']])
			->whereCashflow($eCashflow)
			->getCollection()
			->getColumnCollection('operation')
			->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], self::ACCOUNT_SALE[0]))
			->sum(fn(\journal\Operation $eOperation) => ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount']), 2);

	}

	private function getCounterpart(string $accountingType): string {
		return \account\AccountLabelLib::pad(($accountingType === \financialYear\FinancialYear::ACCRUAL) ? '411' : self::ACCOUNT_SALE);
	}

	/** Une facture de ce montant, réglée par une part de l'opération bancaire. */
	private function reconcile(\bank\Cashflow $eCashflow, float $amount): \payment\Payment {

		$this->setAdminOnline();

		$eInvoice = $this->createInvoice($this->createSaleWithItems([[$amount, 20.0]], withPayment: FALSE));
		$ePayment = $this->createPayment($eInvoice, $amount, $this->getMethodTransfer());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => \bank\CashflowLib::getById($eCashflow['id']),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->first(),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	/**
	 * Une pièce du jour reprise d'un FEC et liée à l'opération bancaire.
	 *
	 * @param list<array{0: string, 1: string, 2: float}> $lines Le sens, le compte et le montant de chaque ligne
	 */
	private function createPiece(\bank\Cashflow $eCashflow, array $lines): string {

		$hash = $this->createLines(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, $lines);

		foreach(\journal\OperationLib::getByHash($hash) as $eOperation) {

			$eOperationCashflow = new \journal\OperationCashflow([
				'operation' => $eOperation,
				'cashflow' => $eCashflow,
				'hash' => $hash,
			]);

			\journal\OperationCashflow::model()->insert($eOperationCashflow);

		}

		return $hash;

	}

	/** Une écriture du jour, une ligne par compte, sous une même empreinte. */
	private function createLines(string $hashLetter, array $lines): string {

		$hash = \journal\OperationLib::generateHash($hashLetter);
		$document = 'FEC-'.uniqid();

		foreach($lines as [$type, $accountLabel, $amount]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $this->getFinancialYear()['id'],
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BANK)['id'] ?? NULL,
				'hash' => $hash,
				'accountNumber' => $this->getAccountNumber($accountLabel),
				'accountLabel' => $accountLabel,
				'thirdParty' => NULL,
				'date' => \Clock::date(),
				'paymentDate' => NULL,
				'description' => 'Pièce du décor',
				'document' => $document,
				'documentDate' => \Clock::date(),
				'amount' => $amount,
				'type' => $type,
				'vatRate' => 0,
			]);

		}

		return $hash;

	}

	private function getAccountNumber(string $accountLabel): string {
		return \account\AccountLabelLib::isFromClass($accountLabel, \account\AccountSetting::BANK_ACCOUNT_CLASS) ? \account\AccountSetting::BANK_ACCOUNT_CLASS : rtrim($accountLabel, '0');
	}

	/**
	 * La modification de la pièce telle que son panneau la poste, sans la ligne de banque de l'opération. Une ligne de plus que
	 * celles de la pièce est ajoutée.
	 *
	 * @param list<array{0: string, 1: string, 2: float}> $lines Le sens, le compte et le montant de chaque ligne
	 */
	private function update(\bank\Cashflow $eCashflow, string $hash, array $lines, string $description): string {

		$cOperation = \journal\OperationLib::getByHash($hash)->find(fn(\journal\Operation $eOperation) => [$eOperation['type'], $eOperation['accountLabel']] === array_slice($lines[0], 0, 2));

		$input = [
			'hash' => $hash,
			'financialYear' => $this->getFinancialYear()['id'],
			'cashflow' => $eCashflow['id'],
			'journalCode' => $cOperation->first()['journalCode']['id'] ?? '',
			'paymentMethod' => $this->getMethodTransfer()['id'],
			'paymentDate' => \Clock::date(),
			'id' => array_values($cOperation->getIds()),
		];

		foreach($lines as $index => [$type, $accountLabel, $amount]) {

			foreach([
				'type' => $type,
				'accountNumber' => $this->getAccountNumber($accountLabel),
				'accountLabel' => $accountLabel,
				'amount' => $amount,
				'date' => \Clock::date(),
				'description' => $description,
				'document' => $cOperation->first()['document'],
				'thirdParty' => '',
				'vatRate' => '0',
				'vatRule' => '',
				'vatValue' => '0',
			] as $property => $value) {
				$input[$property][$index] = $value;
			}

		}

		return $this->executePageAction('journal/operation:doUpdate', $input);

	}

	/** @return list<array{0: string, 1: string, 2: float, 3: string}> Le compte, le sens, le montant et le libellé de chaque ligne, triés */
	private function readLines(string $hash): array {

		$lines = array_values(\journal\Operation::model()
			->select(['id', 'accountLabel', 'type', 'amount', 'description'])
			->whereHash($hash)
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['accountLabel'], $eOperation['type'], (float)$eOperation['amount'], $eOperation['description']]));

		sort($lines);

		return $lines;

	}

	/** @return list<array{0: string, 1: string, 2: float}> */
	private function readBankLines(string $hash): array {

		$lines = array_filter($this->readLines($hash), fn(array $line) => \account\AccountLabelLib::isFromClass($line[0], \account\AccountSetting::BANK_ACCOUNT_CLASS));

		return array_values(array_map(fn(array $line) => array_slice($line, 0, 3), $lines));

	}

}

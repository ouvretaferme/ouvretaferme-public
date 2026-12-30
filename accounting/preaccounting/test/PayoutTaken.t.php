<?php
namespace preaccounting;

/**
 * Un versement en attente au cahier dont l'opération bancaire est déjà traitée en banque (lot versement-saisi-deja-attribue,
 * signalé le 2026-12-24). L'écran la disait absente et poussait à saisir le versement à la main : le même argent entrait
 * deux fois en comptabilité, sans alerte.
 *
 * Ce que le test prouve, l'attribution passée par la page de la banque, en trésorerie, à l'engagement et au livre des recettes :
 * 1. la file « À traiter » et sa fenêtre disent l'opération, la fenêtre son compte et le geste qui la libère, et la saisie à
 *    la main n'y est plus le geste principal ; le formulaire de saisie ne nomme que le virement interne qu'il solde,
 *    et propose son compte ;
 * 2. le rapprochement automatique ne la prend jamais ;
 * 3. ses écritures supprimées par la page de la banque, elle se rapproche seule et le compte de banque ne la compte qu'une fois ;
 * 4. le geste conseillé suit l'attribution : un rapprochement s'annule, après ses écritures s'il en a, plusieurs se défont
 *    depuis l'opération bancaire, qui les porte tous, la ligne d'un autre cahier se supprime, un virement interne (58) se
 *    solde par la saisie sauf au livre des recettes, une écriture validée ne se supprime plus, ni le rapprochement d'une
 *    cagnotte ou d'une facture électronique vivante ;
 * 5. une opération supprimée, d'un autre montant, d'un autre sens ou hors du délai n'est pas dite ;
 * 6. la file lit la banque une fois, quel que soit le nombre de versements, et chacun garde son propre délai.
 *
 * Le double compte lui-même, versement saisi puis importé, a été joué hors du dépôt le 2026-12-24.
 *
 * Lancement : dev/test package=preaccounting file=PayoutTaken
 */
class PayoutTakenTest extends FecFixtureTest {

	const AMOUNT = 4103.75;
	const DATE = '2026-11-06';

	private const array TENUES = [
		'trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH],
		'engagement' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL],
		'livre' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH],
	];

	private int $operationLast = 0;

	private function start(string $tenue = 'trésorerie'): \cash\Register {

		[$mode, $type] = self::TENUES[$tenue];

		$this->setClock('2026-10-01 10:00:00');

		// Sans build() : le formulaire fige la tenue d'un exercice dès sa première écriture
		\financialYear\FinancialYear::model()
			->whereStartDate('2026-01-01')
			->update(['accountingMode' => $mode, 'accountingType' => $type, 'status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		$this->setAdminOnline();

		foreach([self::ACCOUNT_REGISTER, self::ACCOUNT_REGISTER_BANK, '511', '58'] as $class) {
			$this->openAccount($class, 'Compte du décor');
		}

		$eRegister = $this->createRegister('2026-10-01', 0.0, $this->getMethod(), TRUE);

		$this->operationLast = (int)(\journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] ?? 0);
		$this->setClock('2026-11-08 09:00:00');

		return $eRegister;

	}

	/** Un versement en attente, tel que l'import du cahier l'écrit quand la banque ne lui répond pas. */
	private function createPayout(\cash\Register $eRegister, string $date = self::DATE, float $amount = self::AMOUNT, string $type = \cash\Transaction::DEBIT): \cash\Transaction {

		$eImport = new \cash\Import([
			'register' => $eRegister, 'partner' => \cash\Import::STRIPE,
			'startDate' => '2026-10-01 00:00:00', 'endDate' => '2026-11-08 07:00:00',
			'result' => [], 'status' => \cash\Import::FULL, 'automatic' => TRUE
		]);

		\cash\ImportLib::create($eImport);

		$eTransaction = new \cash\Transaction([
			'register' => $eRegister, 'partner' => \cash\Transaction::STRIPE, 'import' => $eImport,
			'externalId' => 'po_deja_'.uniqid(), 'date' => $date.' 08:00:00', 'amount' => $amount, 'fee' => NULL,
			'type' => $type, 'source' => \cash\Transaction::BANK_CASHFLOW, 'status' => \cash\Transaction::WAITING,
		]);

		\cash\TransactionLib::create($eTransaction);

		return \cash\TransactionLib::getById($eTransaction['id']);

	}

	private function receive(string $date = self::DATE, float $amount = self::AMOUNT, string $type = \bank\Cashflow::CREDIT): \bank\Cashflow {

		$this->setClock($date.' 09:00:00');
		$eCashflow = $this->createCashflowOnBankAccount($type, ($type === \bank\Cashflow::CREDIT ? 1 : -1) * $amount, 'VIREMENT STRIPE PAYOUTS');
		$this->setClock('2026-11-08 09:00:00');

		return \bank\CashflowLib::getById($eCashflow['id']);

	}

	private function getYearPlayed(): \financialYear\FinancialYear {
		return \financialYear\FinancialYearLib::getAll()->find(fn($eFinancialYear) => $eFinancialYear['startDate'] === '2026-01-01', limit: 1);
	}

	/** L'attribution à la main, par la page de la banque. */
	private function allocate(\bank\Cashflow $eCashflow, string $account): void {

		$action = $this->executePageAction('bank/cashflow:doAllocate', [
			'id' => $eCashflow['id'], 'cashflow' => $eCashflow['id'], 'financialYear' => $this->getYearPlayed()['id'],
			'paymentMethod' => $this->getMethodTransfer()['id'], 'paymentDate' => self::DATE,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BANK)['id'] ?? '',
			'date' => [self::DATE], 'accountNumber' => [$account], 'accountLabel' => [\account\AccountLabelLib::pad($account)],
			'description' => ['Versement Stripe'], 'document' => [''], 'thirdParty' => [$this->getThirdParty()['id']],
			'type' => ['credit'], 'amount' => [self::AMOUNT], 'vatRate' => [0], 'vatValue' => [0],
			// Une vente sans taux se saisit avec une règle sans TVA : « Avec TVA » est refusé (`Operation::vatRate.missing`)
			'vatRule' => [\account\AccountLabelLib::isFromClass($account, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS) ? \journal\Operation::VAT_0 : ''],
		]);

		$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], 'décor : la page attribue l\'opération au '.$account.' ('.$action.')');

	}

	/** @return array{accountLabels: list<string>, eRegister: \cash\Register, isCashReceipts: bool, isAccounted: bool, gesture: string}|null ce que l'écran dit de cette opération pour ce versement */
	private function getTaken(\cash\Transaction $eTransaction, \bank\Cashflow $eCashflow): ?array {

		$cCashflow = \cash\TransactionLib::getCashflowsTaken(\cash\TransactionLib::getById($eTransaction['id']))
			->find(fn($eCashflowTaken) => $eCashflowTaken->is($eCashflow));

		return $cCashflow->empty() ? NULL : $cCashflow->first()['taken'];

	}

	private function getPanel(\cash\Transaction $eTransaction): string {

		$eTransaction = \cash\TransactionLib::getById($eTransaction['id']);

		$data = new \stdClass();
		$action = $this->executePageAction('cash/transaction:reconciliateCashflow', ['id' => $eTransaction['id']], 'GET', $data);

		if($this->assertTrue(isset($data->cCashflowTaken), 'la page prépare la fenêtre ('.$action.')') === FALSE) {
			return '';
		}

		return new \cash\TransactionUi()->reconciliateCashflow($data->e, $data->cCashflow, $data->cCashflowTaken)->body;

	}

	/** La couleur du bouton qui mène à la saisie du versement, `btn-primary` quand elle est le geste principal, NULL sans ce bouton. */
	private function getCreateClass(\cash\Transaction $eTransaction): ?string {

		$isCreate = preg_match('/<a href="[^"]*\/cash\/cash:create[^"]*transaction='.$eTransaction['id'].'" class="btn btn-wrap (btn-[a-z-]+)"/', $this->getPanel($eTransaction), $matches);

		return ($isCreate === 1) ? $matches[1] : NULL;

	}

	private function getBank(): float {

		$balance = 0.0;

		foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount'])->whereId('>', $this->operationLast)->getCollection() as $eOperation) {
			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS)) {
				$balance += ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * (float)$eOperation['amount'];
			}
		}

		return round($balance, 2);

	}

	private function playAllocated(string $tenue): void {

		$eRegister = $this->start($tenue);
		$account = ($tenue === 'engagement') ? '411' : '707';

		$eTransaction = $this->createPayout($eRegister);
		$eCashflow = $this->receive();

		$this->assertTrue($this->getTaken($eTransaction, $eCashflow) === NULL, $tenue.' : témoin, libre, l\'opération se rattache');
		$this->assertTrue(str_contains($this->getPanel($eTransaction), 'doReconciliateCashflow'), $tenue.' : et le panneau la propose');

		$this->allocate($eCashflow, $account);

		$taken = $this->getTaken($eTransaction, $eCashflow);
		$this->assertEquals([[\account\AccountLabelLib::pad($account)], \cash\TransactionLib::TAKEN_ALLOCATION], [$taken['accountLabels'] ?? NULL, $taken['gesture'] ?? NULL], $tenue.' : attribuée, elle est dite avec son compte');

		$link = 'href="'.\bank\CashflowUi::url($eCashflow).'"';
		$panel = $this->getPanel($eTransaction);
		$this->assertTrue(str_contains($panel, 'VIREMENT STRIPE PAYOUTS'), $tenue.' : le panneau nomme l\'opération par son libellé');
		$this->assertTrue(str_contains($panel, $link), $tenue.' : le panneau mène à l\'opération');
		$this->assertEquals($tenue !== 'livre', str_contains($panel, '<td>'.$account), $tenue.' : il nomme son compte, sauf au livre des recettes');
		$this->assertTrue(str_contains($panel, '/bank/cashflow:doDeallocate') and str_contains($panel, 'post-id="'.$eCashflow['id'].'"'), $tenue.' : il offre de supprimer ses écritures');
		$this->assertEquals('btn-outline-primary', $this->getCreateClass($eTransaction), $tenue.' : la saisie à la main reste offerte, sans être le geste principal');

		\cash\TransactionLib::reconciliateWaitingPayouts(\cash\RegisterLib::getById($eRegister['id']));
		$this->assertEquals(\cash\Transaction::WAITING, \cash\TransactionLib::getById($eTransaction['id'])['status'], $tenue.' : le rapprochement automatique ne la prend pas');

		$action = $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflow['id'], 'action' => 'delete', 'origin' => 'panel', 'register' => $eRegister['id']]);
		$this->assertEquals([\bank\Cashflow::WAITING, 0.0], [\bank\CashflowLib::getById($eCashflow['id'])['status'], $this->getBank()], $tenue.' : ses écritures supprimées, elle est libre ('.$action.')');
		$this->assertTrue(str_contains($this->urlRedirected ?? '', \structure\StructureUi::urlCash($eRegister).'&panel=todo'), $tenue.' : et la file se rouvre, lu : '.$this->urlRedirected);
		$this->assertTrue($this->getTaken($eTransaction, $eCashflow) === NULL, $tenue.' : l\'écran ne la dit plus');

		\cash\TransactionLib::reconciliateWaitingPayouts(\cash\RegisterLib::getById($eRegister['id']));
		$eTransaction = \cash\TransactionLib::getById($eTransaction['id']);
		$this->assertTrue($eTransaction['status'] === \cash\Transaction::RECONCILED and $eTransaction['cashflow']->is($eCashflow), $tenue.' : et le versement la prend seul');

	}

	public function testAllocatedInCash(): void {
		$this->playAllocated('trésorerie');
	}

	public function testAllocatedInAccrual(): void {
		$this->playAllocated('engagement');
	}

	public function testAllocatedInCashReceipts(): void {
		$this->playAllocated('livre');
	}

	public function testGestureFollowsTheAllocation(): void {

		$eRegister = $this->start();
		$eTransaction = $this->createPayout($eRegister);

		$eCashflowTransfer = $this->receive();
		$this->allocate($eCashflowTransfer, '58');
		$this->assertEquals(\cash\TransactionLib::TAKEN_TRANSFER, $this->getTaken($eTransaction, $eCashflowTransfer)['gesture'] ?? NULL, 'aux virements internes, la saisie le solde');
		$this->assertEquals('btn-primary', $this->getCreateClass($eTransaction), 'et elle reste le geste principal');

		$eCashflowWaiting = $this->receive();
		$this->allocate($eCashflowWaiting, '511');
		$this->assertEquals(\cash\TransactionLib::TAKEN_ALLOCATION, $this->getTaken($eTransaction, $eCashflowWaiting)['gesture'] ?? NULL, 'un compte d\'attente se libère comme un produit');
		$this->assertEquals('btn-outline-primary', $this->getCreateClass($eTransaction), 'à côté d\'elle, la saisie ne l\'est plus');

		$eCashflowProduct = $this->receive();
		$this->allocate($eCashflowProduct, '707');

		$panel = $this->getPanel($eTransaction);
		$this->assertTrue(
			str_contains($panel, 'href="'.\bank\CashflowUi::url($eCashflowWaiting).'"') and str_contains($panel, 'href="'.\bank\CashflowUi::url($eCashflowProduct).'"'),
			'deux opérations du même montant à libérer sont dites toutes les deux'
		);
		$this->assertFalse(str_contains($panel, 'href="'.\bank\CashflowUi::url($eCashflowTransfer).'"'), 'le virement interne, que la saisie solde, est dit par le formulaire de saisie');

		// Sans Lib : la validation de l'exercice n'est pas l'objet du test, seul compte le numéro qu'elle pose
		\journal\Operation::model()
			->whereHash('IN', \journal\OperationLib::getOperationsForUnlink(\bank\CashflowLib::getById($eCashflowWaiting['id']))->getColumn('hash'))
			->update(['number' => 990001]);

		$this->assertEquals(\cash\TransactionLib::TAKEN_LOCKED, $this->getTaken($eTransaction, $eCashflowWaiting)['gesture'] ?? NULL, 'une écriture validée ne se supprime plus');

	}

	public function testReconciledIsTaken(): void {

		$eRegister = $this->start();
		$eTransaction = $this->createPayout($eRegister);

		$eSale = $this->createSaleWithItems([[self::AMOUNT, 5.5]], ['deliveredAt' => self::DATE], withPayment: FALSE);
		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), self::AMOUNT, $this->getMethodTransfer());
		$eCashflow = $this->receive();

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::SALE,
			'payment' => \payment\Payment::model()->select(\payment\Payment::getSelection() + ['sale' => \selling\Sale::getSelection()])->whereId($ePayment['id'])->get(),
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'amount' => self::AMOUNT,
		]));

		$taken = $this->getTaken($eTransaction, $eCashflow);
		$this->assertEquals([[], \cash\TransactionLib::TAKEN_RECONCILIATION], [$taken['accountLabels'] ?? NULL, $taken['gesture'] ?? NULL], 'rapprochée d\'une vente, son rapprochement est à annuler');

		$this->setAdminOnline();
		ImportLib::doMonth($this->getStructureAccounting(), ResumeLib::getImportSummary($this->getStructureAccounting(), $this->getYearPlayed())['months'][substr(self::DATE, 0, 7)]);

		$taken = $this->getTaken($eTransaction, $eCashflow);
		$this->assertTrue(($taken['accountLabels'] ?? []) !== [], 'décor : l\'import de la vente donne des écritures à l\'opération');
		$this->assertEquals(\cash\TransactionLib::TAKEN_ALLOCATION_RECONCILIATION, $taken['gesture'] ?? NULL, 'importée, ses écritures puis son rapprochement sont à défaire');

		$action = $this->executePageAction('journal/operation:doDelete', ['id' => \bank\CashflowLib::getById($eCashflow['id'])['cOperationCashflow']->first()['operation']['id']]);
		$this->assertEquals(\cash\TransactionLib::TAKEN_RECONCILIATION, $this->getTaken($eTransaction, $eCashflow)['gesture'] ?? NULL, 'ses écritures supprimées, le rapprochement reste ('.$action.')');

		$action = $this->executePageAction('bank/reconciliation:doDelete', ['id' => \bank\ReconciliationLib::getByCashflow($eCashflow)->first()['id'], 'origin' => 'panel', 'register' => $eRegister['id']]);
		$this->assertTrue($this->getTaken($eTransaction, $eCashflow) === NULL, 'son rapprochement annulé, elle est libre ('.$action.')');
		$this->assertTrue(str_contains($this->urlRedirected ?? '', \structure\StructureUi::urlCash($eRegister).'&panel=todo'), 'et la file se rouvre, lu : '.$this->urlRedirected);

	}

	/** Une vente du montant demandé, réglée par le rapprochement qui la prend. */
	private function reconciliateSale(\bank\Cashflow $eCashflow, float $amount): void {

		$eSale = $this->createSaleWithItems([[$amount, 5.5]], ['deliveredAt' => self::DATE], withPayment: FALSE);

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => \bank\CashflowLib::getById($eCashflow['id']),
			'source' => \bank\Reconciliation::SALE,
			'payment' => new \payment\Payment(),
			'paymentMethod' => $this->getMethodTransfer(),
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'amount' => $amount,
		]));

	}

	/**
	 * Un virement que deux ventes se partagent ne se libère pas en annulant l'un de ses rapprochements : la fenêtre mène à
	 * l'opération bancaire, qui les porte tous. Le dernier s'annule sur place, et la fenêtre dit que le règlement qu'il a
	 * créé part avec lui.
	 */
	public function testTwoReconciliationsAreCancelledFromTheMovement(): void {

		$eRegister = $this->start();
		$eTransaction = $this->createPayout($eRegister);
		$eCashflow = $this->receive();

		$this->reconciliateSale($eCashflow, 300.0);
		$this->reconciliateSale($eCashflow, round(self::AMOUNT - 300.0, 2));

		$cReconciliation = \bank\ReconciliationLib::getByCashflow($eCashflow);

		if($this->assertEquals(2, $cReconciliation->count(), 'décor : deux ventes se partagent le virement') === FALSE) {
			return;
		}

		$taken = $this->getTaken($eTransaction, $eCashflow);
		$this->assertEquals([\cash\TransactionLib::TAKEN_RECONCILIATIONS, 2], [$taken['gesture'] ?? NULL, $taken['reconciliations'] ?? NULL], 'les deux rapprochements le retiennent');

		$panel = $this->getPanel($eTransaction);
		$this->assertFalse(str_contains($panel, '/bank/reconciliation:doDelete'), 'en annuler un seul n\'est pas offert, il ne suffirait pas');
		$this->assertTrue(str_contains($panel, 'href="'.\bank\CashflowUi::url($eCashflow).'"'), 'la fenêtre mène à l\'opération bancaire');

		$this->setAdminOnline();
		$action = $this->executePageAction('bank/reconciliation:doDelete', ['id' => $cReconciliation->first()['id']]);

		$this->assertEquals(\cash\TransactionLib::TAKEN_RECONCILIATION, $this->getTaken($eTransaction, $eCashflow)['gesture'] ?? NULL, 'le premier annulé, il reste l\'autre ('.$action.')');

		$panel = $this->getPanel($eTransaction);
		$this->assertTrue(str_contains($panel, '/bank/reconciliation:doDelete'), 'qui s\'annule sur place');
		$this->assertTrue(str_contains($panel, 'ainsi que son règlement'), 'avec le règlement qu\'il a créé');

		$action = $this->executePageAction('bank/reconciliation:doDelete', ['id' => \bank\ReconciliationLib::getByCashflow($eCashflow)->first()['id']]);
		$this->assertTrue($this->getTaken($eTransaction, $eCashflow) === NULL, 'et le virement est libre ('.$action.')');

	}

	/** Parti de la file sans nommer son cahier, le geste s'écrit et sa page se recharge : aucune file n'est à rouvrir. */
	public function testAGestureWithoutItsRegisterReloadsItsPage(): void {

		$eTransaction = $this->createPayout($this->start());
		$eCashflow = $this->receive();

		$this->allocate($eCashflow, '707');

		$action = $this->executePageAction('bank/cashflow:doDeallocate', ['id' => $eCashflow['id'], 'action' => 'delete', 'origin' => 'panel']);
		$this->assertEquals([\ReloadAction::class, NULL, NULL], [$action, $this->urlRedirected, $this->getTaken($eTransaction, $eCashflow)], 'les écritures sont supprimées, sans file à rouvrir');

		$eSale = $this->createSaleWithItems([[self::AMOUNT, 5.5]], ['deliveredAt' => self::DATE], withPayment: FALSE);
		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), self::AMOUNT, $this->getMethodTransfer());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::SALE,
			'payment' => \payment\Payment::model()->select(\payment\Payment::getSelection() + ['sale' => \selling\Sale::getSelection()])->whereId($ePayment['id'])->get(),
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'amount' => self::AMOUNT,
		]));

		$this->assertTrue($this->getTaken($eTransaction, $eCashflow) !== NULL, 'décor : une vente a pris l\'opération');

		$action = $this->executePageAction('bank/reconciliation:doDelete', ['id' => \bank\ReconciliationLib::getByCashflow($eCashflow)->first()['id'], 'origin' => 'panel', 'register' => 0]);
		$this->assertEquals([\ReloadAction::class, NULL, NULL], [$action, $this->urlRedirected, $this->getTaken($eTransaction, $eCashflow)], 'le rapprochement est annulé, sans file à rouvrir');

	}

	public function testWalletIsLocked(): void {

		$eTransaction = $this->createPayout($this->start());
		$eCashflow = $this->receive();

		$eSale = $this->createSaleWithItems([[10.0, 5.5]], ['deliveredAt' => self::DATE], withPayment: FALSE);
		$eCustomer = \selling\CustomerLib::getById($eSale['customer']['id']);

		if($eCustomer['wallet'] === NULL) {
			\payment\WalletLib::enable($eCustomer, 0.0);
		}

		$eWallet = new \payment\Wallet([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'source' => \payment\Wallet::IN_MANUAL,
			'amount' => self::AMOUNT,
		]);

		\payment\WalletLib::create($eWallet);

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::WALLET,
			'wallet' => $eWallet,
			'paymentMethod' => $this->getMethodTransfer(),
			'amount' => self::AMOUNT,
		]));

		$this->checkReconciliationLocked($eTransaction, $eCashflow, 'cagnotte');

	}

	public function testInvoicingAliveIsLocked(): void {

		$eTransaction = $this->createPayout($this->start());
		$eCashflow = $this->receive();

		$eSale = $this->createSaleWithItems([[self::AMOUNT, 5.5]], ['deliveredAt' => self::DATE], withPayment: FALSE);
		$eInvoicing = $this->createInvoicing($this->createInvoice(\selling\SaleLib::getById($eSale['id'])));

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => \bank\Reconciliation::INVOICING,
			'payment' => $this->createPaymentOnInvoicing($eInvoicing, self::AMOUNT, new \bank\Cashflow()),
			'invoicing' => \invoicing\InvoicingLib::getById($eInvoicing['id']),
			'amount' => self::AMOUNT,
		]));

		$this->checkReconciliationLocked($eTransaction, $eCashflow, 'facture électronique');

	}

	/** Un rapprochement que la page de la banque refuse d'annuler : l'écran n'envoie pas y faire un geste impossible. */
	private function checkReconciliationLocked(\cash\Transaction $eTransaction, \bank\Cashflow $eCashflow, string $label): void {

		$taken = $this->getTaken($eTransaction, $eCashflow);
		$this->assertEquals([[], \cash\TransactionLib::TAKEN_LOCKED], [$taken['accountLabels'] ?? NULL, $taken['gesture'] ?? NULL], $label.' : le rapprochement ne se défait pas');
		$this->assertEquals('btn-outline-primary', $this->getCreateClass($eTransaction), $label.' : la saisie n\'est pas le geste principal');

		$eReconciliation = \bank\ReconciliationLib::getByCashflow($eCashflow)->first();
		$action = $this->executePageAction('bank/reconciliation:doDelete', ['id' => $eReconciliation['id']]);
		$this->assertTrue(\bank\ReconciliationLib::getById($eReconciliation['id'])->notEmpty(), $label.' : la page de la banque refuse aussi de l\'annuler ('.$action.')');

	}

	public function testRegisterLineIsTaken(): void {

		$eRegister = $this->start();
		$eTransaction = $this->createPayout($eRegister);
		$eCashflow = $this->receive();

		$eRegisterOther = $this->createRegister('2026-10-01', 0.0, $this->getMethodTransfer());
		$eCash = \cash\SuggestionLib::import(\cash\RegisterLib::getById($eRegisterOther['id']), \cash\Cash::BANK_CASHFLOW, $eCashflow['id']);
		$this->assertTrue($eCash->notEmpty(), 'décor : un autre cahier importe l\'opération');

		$taken = $this->getTaken($eTransaction, $eCashflow);
		$this->assertEquals([\cash\TransactionLib::TAKEN_REGISTER, $eRegisterOther['id']], [$taken['gesture'] ?? NULL, $taken['eRegister']['id'] ?? NULL], 'la ligne de l\'autre cahier est à supprimer');
		$this->assertEquals('btn-outline-primary', $this->getCreateClass($eTransaction), 'la saisie n\'est pas le geste principal');

		$this->assertTrue(str_contains($this->getPanel($eTransaction), '/cash/cash:doDelete'), 'que la fenêtre offre de supprimer');

		$action = $this->executePageAction('cash/cash:doDelete', ['id' => $eCash['id'], 'origin' => 'panel', 'register' => $eRegister['id']]);
		$this->assertTrue($this->getTaken($eTransaction, $eCashflow) === NULL, 'la ligne supprimée, l\'opération est libre ('.$action.')');
		$this->assertTrue(str_contains($this->urlRedirected ?? '', \structure\StructureUi::urlCash($eRegister).'&panel=todo'), 'et la file du premier cahier se rouvre, lu : '.$this->urlRedirected);

	}

	/** Au livre des recettes, une ligne saisie s'importe toujours au compte de banque : la saisir doublerait l'argent. */
	public function testTransferInCashReceiptsIsNotEntered(): void {
		$this->playTransferNotEntered($this->start('livre'));
	}

	/** Un cahier tenu sans compte n'offre pas de choisir le 58 à la saisie, et sa ligne ne le solderait pas. */
	public function testTransferWithoutAccountsIsNotEntered(): void {

		$eRegister = $this->start();
		// Sans Lib : le réglage du cahier n'est pas l'objet du test, seule compte l'absence de comptes
		\cash\Register::model()->update($eRegister, ['hasAccounts' => FALSE, 'accountNumber' => NULL, 'bankAccountNumber' => NULL]);

		$this->playTransferNotEntered($eRegister);

	}

	private function playTransferNotEntered(\cash\Register $eRegister): void {

		$eTransaction = $this->createPayout($eRegister);
		$eCashflow = $this->receive();
		$this->allocate($eCashflow, '58');

		$this->assertEquals(\cash\TransactionLib::TAKEN_ALLOCATION, $this->getTaken($eTransaction, $eCashflow)['gesture'] ?? NULL, 'ses écritures sont à supprimer');
		$this->assertEquals('btn-outline-primary', $this->getCreateClass($eTransaction), 'la saisie n\'est pas le geste principal');

	}

	public function testOthersAreNotTaken(): void {

		$eRegister = $this->start();
		$eTransaction = $this->createPayout($eRegister);

		$taken = ['status' => \bank\Cashflow::ALLOCATED];

		foreach([
			'supprimée' => [$this->receive(), ['status' => \bank\Cashflow::DELETED]],
			'd\'un autre montant' => [$this->receive(amount: self::AMOUNT + 0.01), $taken],
			'd\'un autre sens' => [$this->receive(type: \bank\Cashflow::DEBIT), $taken],
			'arrivée après le délai' => [$this->receive(date('Y-m-d', strtotime(self::DATE.' +'.(\cash\CashSetting::PAYOUT_BANK_DAYS + 1).' days'))), $taken],
			'arrivée avant le délai' => [$this->receive(date('Y-m-d', strtotime(self::DATE.' -'.(\cash\CashSetting::PAYOUT_BANK_DAYS + 1).' days'))), $taken],
		] as $case => [$eCashflow, $values]) {
			// Sans Lib : seul l'état de l'opération compte ici
			\bank\Cashflow::model()->update($eCashflow, $values);
			$this->assertTrue($this->getTaken($eTransaction, $eCashflow) === NULL, 'une opération '.$case.' n\'est pas dite');
		}

		$eCashflowLast = $this->receive(date('Y-m-d', strtotime(self::DATE.' +'.\cash\CashSetting::PAYOUT_BANK_DAYS.' days')));
		\bank\Cashflow::model()->update($eCashflowLast, $taken);
		$this->assertTrue($this->getTaken($eTransaction, $eCashflowLast) !== NULL, 'témoin, le dernier jour du délai');

		// Un remboursement que la banque avance au compte du prestataire : l'argent va dans l'autre sens
		$eTransactionCredit = $this->createPayout($eRegister, amount: self::AMOUNT + 50, type: \cash\Transaction::CREDIT);
		$eCashflowDebit = $this->receive(amount: self::AMOUNT + 50, type: \bank\Cashflow::DEBIT);
		\bank\Cashflow::model()->update($eCashflowDebit, $taken);
		$this->assertTrue($this->getTaken($eTransactionCredit, $eCashflowDebit) !== NULL, 'un mouvement au débit de la banque est dit de même');

	}

	/** Deux virements du même montant qui attendent à deux comptes : aucun n'est proposé à la place de la personne. */
	public function testTransfersOnTwoAccountsAreNotChosen(): void {

		$this->start();

		$getTransfer = fn(string $class): \bank\Cashflow => new \bank\Cashflow([
			'taken' => ['cOperationAccount' => new \Collection([new \journal\Operation(['accountNumber' => $class])])],
		]);

		$getAccounts = function(\Collection $cCashflow): array {
			$eCash = new \cash\Cash(['accountNumber' => self::ACCOUNT_REGISTER_BANK, 'eAccount' => \account\AccountLib::askByClass(self::ACCOUNT_REGISTER_BANK)]);
			\cash\TransactionLib::fillAccountTransfer($eCash, $cCashflow);
			return [$eCash['accountNumber'], $eCash['eAccount']->empty() ? NULL : $eCash['eAccount']['class']];
		};

		$this->assertEquals(['58', '58'], $getAccounts(new \Collection([$getTransfer('58'), $getTransfer('58')])), 'deux virements au même compte le proposent');
		$this->assertEquals([NULL, NULL], $getAccounts(new \Collection([$getTransfer('58'), $getTransfer('511')])), 'à deux comptes, le champ reste à remplir');

	}

	/** La lecture commune à toute la file rend les mouvements de chaque versement : le délai de l'un ne vaut pas pour l'autre. */
	public function testEachPayoutKeepsItsOwnDelay(): void {

		$eRegister = $this->start();
		$this->setClock('2026-11-22 09:00:00');

		$eTransactionFirst = $this->createPayout($eRegister);
		$eTransactionLast = $this->createPayout($eRegister, '2026-11-20');

		// Sans build() : seul l'état du mouvement compte ici, l'attribution par la page est jouée par les autres cas
		$eCashflow = $this->receive('2026-11-20');
		\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::ALLOCATED]);

		$cashflows = \cash\TransactionLib::getCashflowsByPayouts(new \Collection([
			\cash\TransactionLib::getById($eTransactionFirst['id']),
			\cash\TransactionLib::getById($eTransactionLast['id']),
		]));

		$this->assertEquals([$eCashflow['id']], $cashflows[$eTransactionLast['id']]['taken']->getIds(), 'dite du versement du même jour');
		$this->assertEquals([], $cashflows[$eTransactionFirst['id']]['taken']->getIds(), 'pas de celui de quatorze jours plus tôt');

	}

	public function testFormAndFile(): void {

		$eRegister = $this->start();
		$eTransaction = $this->createPayout($eRegister);

		// Les virements que la page de saisie donne à son formulaire, et le compte qu'elle y propose
		$account = NULL;
		$getTransfers = function() use($eRegister, $eTransaction, &$account): ?array {
			$data = new \stdClass();
			$action = $this->executePageAction('cash/cash:create', ['register' => $eRegister['id'], 'transaction' => $eTransaction['id']], 'GET', $data);
			$this->assertTrue(isset($data->cCashflowTransfer), 'la page de saisie prépare son formulaire ('.$action.')');
			$account = isset($data->e) ? $data->e['eAccount']['class'] : NULL;
			return isset($data->cCashflowTransfer) ? $data->cCashflowTransfer->getIds() : NULL;
		};

		$file = fn(\Collection $cCashflow = new \Collection()): array => \cash\TodoLib::getByRegister(\cash\RegisterLib::getById($eRegister['id']), new \Collection(), $cCashflow);
		$getGroups = fn(array $file): array => array_map(fn($group) => $group['count'], $file[0]);

		$this->assertEquals([[], self::ACCOUNT_REGISTER_BANK], [$getTransfers(), $account], 'sans virement en banque, le compte de la banque est proposé');

		$eCashflowTransfer = $this->receive();
		$this->allocate($eCashflowTransfer, '58');

		$this->assertEquals([$eCashflowTransfer['id']], $getTransfers(), 'le formulaire nomme le virement interne que la saisie solde');
		$this->assertEquals('58', $account, 'et propose son compte : à celui de la banque, le même argent entrerait deux fois');
		$this->assertEquals([\cash\TodoLib::GROUP_ENTER => 1], $getGroups($file()), 'et la file offre de saisir le versement');

		$eRegisterForm = \cash\RegisterLib::getById($eRegister['id']);
		$eRegisterForm['isCashReceipts'] = FALSE;
		$eRegisterForm['stripeRegularization'] = NULL;

		$form = new \cash\CashUi()->create(new \cash\Cash([
			'register' => $eRegisterForm, 'transaction' => \cash\TransactionLib::getById($eTransaction['id']), 'source' => \cash\Cash::BANK_MANUAL, 'type' => \cash\Cash::DEBIT,
			'date' => NULL, 'amountIncludingVat' => self::AMOUNT, 'description' => NULL,
		]), \cash\TransactionLib::getCashflowsTaken(\cash\TransactionLib::getById($eTransaction['id'])))->body;

		$this->assertTrue(str_contains($form, 'au compte 58'), 'le formulaire dit à quel compte saisir le versement');

		$eCashflow = $this->receive();
		$this->allocate($eCashflow, '707');

		$this->assertEquals([$eCashflowTransfer['id']], $getTransfers(), 'il ne nomme pas le virement enregistré aux ventes, que la saisie compterait deux fois');
		$this->assertEquals([\cash\TodoLib::GROUP_TAKEN => 1], $getGroups($file()), 'la file dit alors que le virement est déjà enregistré ailleurs, au lieu de le donner pour attendu en banque');
		$this->assertEquals([\cash\TodoLib::GROUP_TAKEN => 1], $getGroups($file(new \Collection([\bank\CashflowLib::getById($eCashflow['id'])]))), 'et ce virement n\'a pas de ligne à lui, qui dirait qu\'il n\'a aucun versement');

		$count = fn() => count(array_filter(array_map(strval(...), \Database::capture($file)), fn($sql) => str_contains($sql, 'bankCashflow') and str_contains($sql, 'cashTransaction')));
		$one = $count();
		$this->createPayout($eRegister, amount: self::AMOUNT + 100);
		$this->createPayout($eRegister, amount: self::AMOUNT + 200);

		$this->assertEquals([1, 1], [$one, $count()], 'trois versements coûtent la même lecture de la banque qu\'un seul');

	}

}

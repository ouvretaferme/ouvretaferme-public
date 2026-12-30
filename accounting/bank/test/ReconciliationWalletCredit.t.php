<?php
namespace bank;

/**
 * Un crédit ou un débit de cagnotte saisi depuis la fiche du client, par un règlement, se rattache ensuite à l'opération
 * bancaire correspondante, comme le règlement d'une vente, seul ou avec une vente.
 *
 * Jusqu'au 2026-12-06, seul un crédit né de l'opération bancaire (« Créditer la cagnotte d'un client ») se rapprochait :
 * une structure qui avait d'abord crédité la cagnotte à la main gardait l'opération sans rapprochement, et la créditer
 * de nouveau depuis la banque doublait la cagnotte.
 *
 * Lancement : dev/test package=bank file=ReconciliationWalletCredit
 */
class ReconciliationWalletCreditTest extends BankFixtureTest {

	const AMOUNT = 33.0;
	const DEBIT = 20.44;
	const SALE = 20.0;

	public function init(): void {

		parent::init();

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

		\structure\Structure::setConnected($this->eStructure);

	}

	private function getWalletCustomer(): \selling\Customer {

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);
		$eCustomer = \selling\CustomerLib::getById($eSale['customer']['id']);

		if($eCustomer['wallet'] === NULL) {
			\payment\WalletLib::enable($eCustomer, 0.0);
		}

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	/** Le crédit tel que la fiche du client le saisit : un règlement par virement, sans opération bancaire. */
	private function creditByTransfer(\selling\Customer $eCustomer, float $amount): \payment\Wallet {

		$eWallet = new \payment\Wallet([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'source' => \payment\Wallet::IN_PAYMENT,
			'amount' => $amount,
			'payment' => new \payment\Payment([
				'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER),
				'paidAt' => \Clock::date(),
			]),
		]);

		\payment\WalletLib::create($eWallet);

		return $eWallet;

	}

	/** Un débit saisi de la même façon, sur une cagnotte qui a de quoi le payer. */
	private function debitByTransfer(\selling\Customer $eCustomer): \payment\Wallet {

		$this->creditByTransfer($eCustomer, self::AMOUNT);

		$eWallet = new \payment\Wallet([
			'structure' => $this->eStructure,
			'customer' => \selling\CustomerLib::getById($eCustomer['id']),
			'source' => \payment\Wallet::OUT_PAYMENT,
			'amount' => self::DEBIT,
			'payment' => new \payment\Payment([
				'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER),
				'paidAt' => \Clock::date(),
			]),
		]);

		\payment\WalletLib::create($eWallet);

		return $eWallet;

	}

	private function getProposedIds(\selling\Customer $eCustomer, string $type): array {

		return ReconciliationLib::getPaymentCollectionForReconciliation(
			$eCustomer,
			new \thirdParty\ThirdParty(),
			new Reconciliation([
				'cashflow' => $this->buildCashflow($type, self::AMOUNT),
				'amount' => self::AMOUNT,
				'source' => Reconciliation::SALE,
			]),
		)->getIds();

	}

	public function testPanelOffersTheManualCredit(): void {

		$eCustomer = $this->getWalletCustomer();
		$eWallet = $this->creditByTransfer($eCustomer, self::AMOUNT);

		$this->assertTrue(in_array($eWallet['payment']['id'], $this->getProposedIds($eCustomer, Cashflow::CREDIT)), 'une entrée propose le crédit saisi à la main');
		$this->assertFalse(in_array($eWallet['payment']['id'], $this->getProposedIds($eCustomer, Cashflow::DEBIT)), 'une sortie ne le propose pas');

	}

	public function testReconciliationAttachesTheCredit(): void {

		$eCustomer = $this->getWalletCustomer();
		$eWallet = $this->creditByTransfer($eCustomer, self::AMOUNT);
		$balance = \selling\CustomerLib::getById($eCustomer['id'])['wallet'];

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor', \Clock::date());

		$fw = new \FailWatch();

		$eReconciliation = new Reconciliation(['source' => Reconciliation::WALLET]);
		$eReconciliation->build(['cashflow', 'payment', 'paymentMethod'], [
			'cashflow' => $eCashflow['id'],
			'payment' => $eWallet['payment']['id'],
			'paymentMethod' => $eWallet['payment']['method']['id'],
		]);

		$this->assertTrue($fw->ok(), 'le rapprochement se construit sur le crédit');

		$eReconciliation['amount'] = self::AMOUNT;

		ReconciliationLib::create($eReconciliation);

		$eWalletRead = \payment\Wallet::model()
			->select(['cashflow', 'payment' => ['cashflow']])
			->whereId($eWallet['id'])
			->get();

		$this->assertTrue($eWalletRead['cashflow']->is($eCashflow), 'le crédit porte l\'opération');
		$this->assertTrue($eWalletRead['payment']['cashflow']->is($eCashflow), 'son règlement aussi, comme un crédit né de l\'opération');
		$this->assertTrue(Reconciliation::model()->whereCashflow($eCashflow)->whereWallet($eWallet)->whereSource(Reconciliation::WALLET)->exists(), 'le rapprochement désigne le crédit');
		$this->assertEquals(Cashflow::TOTAL, CashflowLib::getById($eCashflow['id'])['reconciliationStatus'], 'l\'opération est rapprochée en entier');
		$this->assertEquals($balance, \selling\CustomerLib::getById($eCustomer['id'])['wallet'], 'la cagnotte n\'est pas créditée une seconde fois');

		$this->assertFalse(in_array($eWallet['payment']['id'], $this->getProposedIds($eCustomer, Cashflow::CREDIT)), 'le crédit rattaché ne se propose plus');

	}

	/** Un virement qui crédite la cagnotte et règle une vente à la fois, cochés ensemble dans le panneau, dans les deux ordres. */
	public function testCreditAndSaleShareTheTransfer(): void {

		foreach(['cagnotte d\'abord' => TRUE, 'vente d\'abord' => FALSE] as $label => $isWalletFirst) {

			$eCustomer = $this->getWalletCustomer();
			$eWallet = $this->creditByTransfer($eCustomer, self::AMOUNT);
			$eSale = $this->createSaleForExport(self::SALE, \Clock::date(), withPayment: FALSE);
			$balance = \selling\CustomerLib::getById($eCustomer['id'])['wallet'];

			$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 53.0, 'Virement du décor', \Clock::date());

			$input = $isWalletFirst ?
				['source' => Reconciliation::WALLET, 'payment' => $eWallet['payment']['id'], 'amount' => (string)self::AMOUNT, 'others' => [Reconciliation::SALE.'-'.$eSale['id']]] :
				['source' => Reconciliation::SALE, 'sale' => $eSale['id'], 'amount' => (string)self::SALE, 'others' => ['payment-'.$eWallet['payment']['id']]];

			$fw = new \FailWatch();

			$eReconciliation = new Reconciliation(['source' => $input['source'], 'payment' => new \payment\Payment()]);
			$eReconciliation->build(ReconciliationLib::getPropertiesCreate(), $input + [
				'cashflow' => $eCashflow['id'],
				'paymentMethod' => $eWallet['payment']['method']['id'],
			]);

			if($this->assertTrue($fw->ok(), $label.' : la cagnotte et la vente se construisent ensemble, '.$fw->getLast()) === FALSE) {
				continue;
			}

			ReconciliationLib::create($eReconciliation);

			$cReconciliation = Reconciliation::model()
				->select(['source', 'amount'])
				->whereCashflow($eCashflow)
				->getCollection();

			$amounts = array_combine($cReconciliation->getColumn('source'), $cReconciliation->getColumn('amount'));
			ksort($amounts);

			$this->assertEquals([Reconciliation::SALE => 20.0, Reconciliation::WALLET => 33.0], $amounts, $label.' : un rapprochement pour chacune');
			$this->assertEquals(Cashflow::TOTAL, CashflowLib::getById($eCashflow['id'])['reconciliationStatus'], $label.' : le virement est rapproché en entier');
			$this->assertEquals($balance, \selling\CustomerLib::getById($eCustomer['id'])['wallet'], $label.' : la cagnotte n\'est pas créditée une seconde fois');

		}

	}

	/** Une cagnotte ne fait passer ni un avoir ni une vente dans le mauvais sens : la ligne cochée avec elle reste contrôlée. */
	public function testTheOtherLineIsStillChecked(): void {

		$eCustomer = $this->getWalletCustomer();
		$eWalletCredit = $this->creditByTransfer($eCustomer, self::AMOUNT);
		$eWalletDebit = $this->debitByTransfer($eCustomer);
		$eSaleNegative = $this->createSaleForExport(-1 * self::SALE, \Clock::date(), withPayment: FALSE);
		$eSale = $this->createSaleForExport(self::SALE, \Clock::date(), withPayment: FALSE);

		$credit = ['source' => Reconciliation::WALLET, 'payment' => $eWalletCredit['payment']['id'], 'amount' => (string)self::AMOUNT];
		$debit = ['source' => Reconciliation::WALLET, 'payment' => $eWalletDebit['payment']['id'], 'amount' => (string)self::DEBIT];

		foreach([
			'avoir après la cagnotte' => [Cashflow::CREDIT, 53.0, $credit + ['others' => [Reconciliation::SALE.'-'.$eSaleNegative['id']]], 'Reconciliation::others.compensation'],
			'avoir avant la cagnotte' => [Cashflow::CREDIT, 53.0, ['source' => Reconciliation::SALE, 'sale' => $eSaleNegative['id'], 'amount' => (string)self::SALE, 'others' => ['payment-'.$eWalletCredit['payment']['id']]], 'Reconciliation::others.compensation'],
			'vente sur une sortie' => [Cashflow::DEBIT, -53.0, $debit + ['others' => [Reconciliation::SALE.'-'.$eSale['id']]], 'Reconciliation::others.check'],
		] as $label => [$type, $amount, $input, $fail]) {

			$fw = new \FailWatch();

			$eReconciliation = new Reconciliation(['source' => $input['source'], 'payment' => new \payment\Payment()]);
			$eReconciliation->build(ReconciliationLib::getPropertiesCreate(), $input + [
				'cashflow' => $this->createBankCashflow($type, $amount, 'Virement du décor', \Clock::date())['id'],
				'paymentMethod' => $eWalletCredit['payment']['method']['id'],
			]);

			$this->assertTrue($fw->has($fail), $label.' : refusé par '.$fail.', '.$fw->getLast());

		}

	}

	/** Une sortie rapprochée d'un débit saisi sur la fiche du client : l'écran envoie son montant sans signe. */
	public function testReconciliationAttachesTheDebit(): void {

		$eCustomer = $this->getWalletCustomer();
		$eWallet = $this->debitByTransfer($eCustomer);

		$balance = \selling\CustomerLib::getById($eCustomer['id'])['wallet'];
		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -self::DEBIT, 'Virement du décor', \Clock::date());

		$fw = new \FailWatch();

		$eReconciliation = new Reconciliation(['source' => Reconciliation::WALLET]);
		$eReconciliation->build(['cashflow', 'payment', 'paymentMethod', 'amount'], [
			'cashflow' => $eCashflow['id'],
			'payment' => $eWallet['payment']['id'],
			'paymentMethod' => $eWallet['payment']['method']['id'],
			'amount' => (string)self::DEBIT,
		]);

		$this->assertTrue($fw->ok(), 'le rapprochement se construit sur le débit');

		ReconciliationLib::create($eReconciliation);

		$eReconciliationRead = Reconciliation::model()
			->select(['amount'])
			->whereCashflow($eCashflow)
			->whereWallet($eWallet)
			->get();

		$this->assertEquals(-20.44, $eReconciliationRead['amount'], 'le rapprochement a le signe de la sortie');
		$this->assertEquals(Cashflow::TOTAL, CashflowLib::getById($eCashflow['id'])['reconciliationStatus'], 'la sortie est rapprochée en entier');
		$this->assertEquals($balance, \selling\CustomerLib::getById($eCustomer['id'])['wallet'], 'la cagnotte n\'est pas débitée une seconde fois');

	}

	public function testCreditFromTheBankIsNotOffered(): void {

		$eCustomer = $this->getWalletCustomer();
		$eWallet = $this->creditByTransfer($eCustomer, self::AMOUNT);

		$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement du décor', \Clock::date());

		// Un crédit né de l'opération porte déjà son opération sur son règlement
		\payment\Payment::model()
			->whereId($eWallet['payment']['id'])
			->update(['cashflow' => $eCashflow]);

		$this->assertFalse(in_array($eWallet['payment']['id'], $this->getProposedIds($eCustomer, Cashflow::CREDIT)), 'un crédit qui porte une opération ne se propose pas');

	}

}
?>

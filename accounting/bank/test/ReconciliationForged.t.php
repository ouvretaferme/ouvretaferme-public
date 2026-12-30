<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un envoi du panneau « Rapprocher » écrit à la main, que l'écran ne compose jamais : une source qui n'est pas celle du
 * règlement, une source sans pièce, ou la pièce d'une autre source ajoutée à la bonne.
 *
 * Chaque envoi refusé est rejoué sous sa vraie source, et accepté : le refus vient bien de ce qui y était faux.
 *
 * Lancement : dev/test package=bank file=ReconciliationForged
 */
class ReconciliationForgedTest extends ReconciliationFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	private function hasDecor(): bool {

		return (
			$this->requirePartner() and
			$this->assertDecorPresent(\user\UserLib::getByEmail(self::EMAIL_ADMIN)->notEmpty(), 'le compte administrateur du décor')
		);

	}

	/** L'envoi tel que la page le reçoit, sans la liste des pièces cochées (`documents`), d'où elle déduirait la source. */
	private function send(Cashflow $eCashflow, array $input): \Throwable {

		$property = new \ReflectionProperty(\Route::class, 'requestedWith');
		$requestedWithInitial = $property->getValue();

		// Hors ligne de commande, `\main\PageLib::common()` relit dans la session ce que la connexion y pose
		\session\SessionLib::set('userDeletedAt', NULL);
		$property->setValue(NULL, 'ajax');

		try {
			return $this->replayPage('bank/reconciliation', 'doCreate', 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
				'structure' => (string)$this->eStructure['id'],
				'cashflow' => (string)$eCashflow['id'],
				'paymentMethod' => (string)$this->getMethod()['id'],
				'amount' => (string)self::AMOUNT,
			] + $input);
		} finally {
			$property->setValue(NULL, $requestedWithInitial);
		}

	}

	private function createReceived(): Cashflow {
		return $this->createBankCashflow(Cashflow::CREDIT, self::AMOUNT, 'Virement reçu', \Clock::date());
	}

	/** Ce que l'opération porte : la source et les pièces de chaque rapprochement. */
	private function read(Cashflow $eCashflow): array {

		$rows = [];

		foreach(Reconciliation::model()
			->select(['source', 'sale', 'invoice', 'invoicing', 'amount'])
			->whereCashflow($eCashflow)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eReconciliation) {

			$rows[] = [
				$eReconciliation['source'],
				$eReconciliation['sale']['id'] ?? NULL,
				$eReconciliation['invoice']['id'] ?? NULL,
				$eReconciliation['invoicing']['id'] ?? NULL,
				round((float)$eReconciliation['amount'], 2),
			];

		}

		return $rows;

	}

	private function assertRefused(\Throwable $thrown, Cashflow $eCashflow, string $label, string $fail = 'Reconciliation::source.allowed'): void {

		if($this->assertTrue($thrown instanceof \FailAction, $label.' : refusé avec un message, '.$this->describeThrown($thrown))) {
			$this->assertTrue($thrown->getFailWatch()->has($fail), $label.' : refusé par '.$fail.', '.$this->describeThrown($thrown));
		}

		$this->assertTrue(is_string(AlertUi::getError($fail)), $label.' : le refus a son message');
		$this->assertEquals([], $this->read($eCashflow), $label.' : aucun rapprochement écrit');

	}

	private function assertAccepted(\Throwable $thrown, array $expected, Cashflow $eCashflow, string $label): void {

		$this->assertFalse($thrown instanceof \FailAction, $label.' : accepté, '.$this->describeThrown($thrown));
		$this->assertEquals([$expected], $this->read($eCashflow), $label.' : le rapprochement écrit');

	}

	/** Une source sans pièce ne borne pas le montant, et laisserait le règlement libre pour un second rapprochement. */
	public function testAPaymentIsNotSentUnderAnotherSource(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		foreach([Reconciliation::CASH, Reconciliation::WALLET, Reconciliation::INVOICE, Reconciliation::INVOICING] as $source) {

			$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date());
			$ePayment = $this->getPaymentForReconciliation($eSale);
			$eCashflow = $this->createReceived();

			$label = 'règlement d\'une vente, source '.$source;

			$this->assertRefused($this->send($eCashflow, ['source' => $source, 'payment' => (string)$ePayment['id']]), $eCashflow, $label);
			$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->empty(), $label.' : le règlement reste sans opération');

			$thrown = $this->send($eCashflow, ['source' => Reconciliation::SALE, 'payment' => (string)$ePayment['id']]);

			$this->assertAccepted($thrown, [Reconciliation::SALE, $eSale['id'], NULL, NULL, self::AMOUNT], $eCashflow, $label.', puis la sienne');
			$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['cashflow']->is($eCashflow), $label.', puis la sienne : le règlement porte l\'opération');

		}

	}

	/** Le règlement d'une facture électronique porte aussi la facture de vente dont elle vient. */
	public function testAnElectronicInvoicePaymentIsNotSentAsAnInvoice(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eInvoice = $this->createSellingInvoice(self::AMOUNT);
		$eInvoicing = $this->createInvoicing(\invoicing\Invoicing::OUT, 380, self::AMOUNT);

		\invoicing\Invoicing::model()->update($eInvoicing, ['invoice' => $eInvoice]);

		$ePayment = $this->createPayment($eInvoicing);

		// Pas de build() : la plateforme pose elle-même la facture sur le règlement, à la réception
		\payment\Payment::model()->update($ePayment, ['invoice' => $eInvoice]);

		$eCashflow = $this->createReceived();

		$this->assertRefused($this->send($eCashflow, ['source' => Reconciliation::INVOICE, 'payment' => (string)$ePayment['id']]), $eCashflow, 'règlement d\'une facture électronique, source facture');

		$this->assertAccepted(
			$this->send($eCashflow, ['source' => Reconciliation::INVOICING, 'payment' => (string)$ePayment['id']]),
			[Reconciliation::INVOICING, NULL, NULL, $eInvoicing['id'], self::AMOUNT], $eCashflow, 'le même, sous sa source'
		);

	}

	/** Sans règlement, seule une pièce se rapproche : une caisse et une cagnotte ont leurs propres écrans. */
	public function testASourceWithoutDocumentIsRefused(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		foreach([Reconciliation::CASH, Reconciliation::WALLET] as $source) {

			$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);
			$eCashflow = $this->createReceived();

			$this->assertRefused($this->send($eCashflow, ['source' => $source, 'sale' => (string)$eSale['id']]), $eCashflow, 'vente, source '.$source);

			$this->assertAccepted(
				$this->send($eCashflow, ['source' => Reconciliation::SALE, 'sale' => (string)$eSale['id']]),
				[Reconciliation::SALE, $eSale['id'], NULL, NULL, self::AMOUNT], $eCashflow, 'vente, source '.$source.', puis la sienne'
			);

		}

	}

	/**
	 * La facture d'une autre structure, ajoutée à une pièce ou à un règlement de la structure, n'est ni rattachée ni inscrite à
	 * son historique.
	 */
	public function testTheDocumentOfAnotherSourceIsLeftOut(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eInvoiceForeign = $this->createSellingInvoice(self::AMOUNT);

		// Aucun Lib n'accepte de poser une structure qui n'est pas la sienne (`ReconciliationCrossTenantTest`)
		\selling\Invoice::model()->update($eInvoiceForeign, ['structure' => new \structure\Structure(['id' => \structure\FixtureLib::G3])]);

		$count = fn() => \selling\History::model()->whereInvoice($eInvoiceForeign)->count();
		$historyBefore = $count();

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);
		$eSalePaid = $this->createSaleForExport(self::AMOUNT, \Clock::date());
		$eInvoicing = $this->createInvoicing(\invoicing\Invoicing::OUT, 380, self::AMOUNT);

		$cases = [
			'une vente' => [
				['source' => Reconciliation::SALE, 'sale' => (string)$eSale['id']],
				[Reconciliation::SALE, $eSale['id'], NULL, NULL, self::AMOUNT],
			],
			'un règlement' => [
				['source' => Reconciliation::SALE, 'payment' => (string)$this->getPaymentForReconciliation($eSalePaid)['id']],
				[Reconciliation::SALE, $eSalePaid['id'], NULL, NULL, self::AMOUNT],
			],
			'une facture électronique' => [
				['source' => Reconciliation::INVOICING, 'invoicing' => (string)$eInvoicing['id']],
				[Reconciliation::INVOICING, NULL, NULL, $eInvoicing['id'], self::AMOUNT],
			],
		];

		foreach($cases as $label => [$input, $expected]) {

			$eCashflow = $this->createReceived();

			$thrown = $this->send($eCashflow, $input + ['invoice' => (string)$eInvoiceForeign['id']]);

			$this->assertAccepted($thrown, $expected, $eCashflow, $label.' avec la facture d\'une autre structure');
			$this->assertEquals($historyBefore, $count(), $label.' : aucune ligne à l\'historique de la facture de l\'autre structure');

		}

	}

	/** Une première ligne refusée l'est avec son message, quelle que soit la ligne cochée avec elle. */
	public function testARefusedLineIsNotReadByTheOthers(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$others = [
			'une cagnotte' => 'payment-'.$this->createWalletCredit()['payment']['id'],
			'une vente' => Reconciliation::SALE.'-'.$this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE)['id'],
		];

		foreach($others as $label => $other) {

			$eCashflow = $this->createBankCashflow(Cashflow::CREDIT, 2 * self::AMOUNT, 'Virement reçu', \Clock::date());

			$this->assertRefused($this->send($eCashflow, ['source' => Reconciliation::SALE, 'sale' => '999999999', 'others' => [$other]]), $eCashflow, 'vente introuvable et '.$label, 'Reconciliation::sale.source');
			$this->assertRefused($this->send($eCashflow, ['source' => Reconciliation::WALLET, 'others' => [$other]]), $eCashflow, 'cagnotte sans règlement et '.$label);

		}

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -2 * self::AMOUNT, 'Virement envoyé', \Clock::date());

		$this->assertRefused($this->send($eCashflow, [
			'source' => Reconciliation::WALLET,
			'payment' => (string)$this->createWalletCredit()['payment']['id'],
			'others' => [Reconciliation::SALE.'-'.$this->createSaleForExport(-1 * self::AMOUNT, \Clock::date(), withPayment: FALSE)['id']],
		]), $eCashflow, 'crédit de cagnotte sur une sortie et un avoir', 'Reconciliation::payment.reconcilable');

	}

	/** Un crédit de cagnotte saisi sur la fiche du client, par un règlement sans opération bancaire. */
	private function createWalletCredit(): \payment\Wallet {

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);
		$eCustomer = \selling\CustomerLib::getById($eSale['customer']['id']);

		if($eCustomer['wallet'] === NULL) {
			\payment\WalletLib::enable($eCustomer, 0.0);
		}

		$eWallet = new \payment\Wallet([
			'structure' => $this->eStructure,
			'customer' => \selling\CustomerLib::getById($eCustomer['id']),
			'source' => \payment\Wallet::IN_PAYMENT,
			'amount' => self::AMOUNT,
			'payment' => new \payment\Payment([
				'method' => $this->getMethod(),
				'paidAt' => \Clock::date(),
			]),
		]);

		\payment\WalletLib::create($eWallet);

		return $eWallet;

	}

	/** Le crédit saisi sur la fiche du client arrive par son règlement, sous la source « cagnotte » que l'écran lui donne. */
	public function testAWalletCreditIsReconciledUnderItsSource(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eWallet = $this->createWalletCredit();
		$eCashflow = $this->createReceived();
		$input = ['payment' => (string)$eWallet['payment']['id']];

		$this->assertRefused($this->send($eCashflow, ['source' => Reconciliation::SALE] + $input), $eCashflow, 'crédit de cagnotte, source vente', 'Reconciliation::payment.reconcilable');

		$this->assertAccepted(
			$this->send($eCashflow, ['source' => Reconciliation::WALLET] + $input),
			[Reconciliation::WALLET, NULL, NULL, NULL, self::AMOUNT], $eCashflow, 'crédit de cagnotte, sous sa source'
		);

		$this->assertTrue(Reconciliation::model()->whereCashflow($eCashflow)->whereWallet($eWallet)->exists(), 'le rapprochement désigne le crédit');
		$this->assertTrue(\payment\PaymentLib::getById($eWallet['payment']['id'])['cashflow']->is($eCashflow), 'son règlement porte l\'opération');

	}

	/** Une facture électronique jointe à une vente, et une vente jointe à une facture, ne sont pas gardées sur le rapprochement. */
	public function testEachOtherDocumentIsLeftOut(): void {

		if($this->hasDecor() === FALSE) {
			return;
		}

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);
		$eInvoicingOther = $this->createInvoicing(\invoicing\Invoicing::OUT, 380, self::AMOUNT);
		$eCashflow = $this->createReceived();

		$thrown = $this->send($eCashflow, ['source' => Reconciliation::SALE, 'sale' => (string)$eSale['id'], 'invoicing' => (string)$eInvoicingOther['id']]);

		$this->assertAccepted($thrown, [Reconciliation::SALE, $eSale['id'], NULL, NULL, self::AMOUNT], $eCashflow, 'vente avec une facture électronique');

		$eInvoice = $this->createSellingInvoice(self::AMOUNT);
		$eSaleOther = $this->createSaleForExport(self::AMOUNT, \Clock::date(), withPayment: FALSE);
		$eCashflow = $this->createReceived();

		$thrown = $this->send($eCashflow, ['source' => Reconciliation::INVOICE, 'invoice' => (string)$eInvoice['id'], 'sale' => (string)$eSaleOther['id']]);

		$this->assertAccepted($thrown, [Reconciliation::INVOICE, NULL, $eInvoice['id'], NULL, self::AMOUNT], $eCashflow, 'facture avec une autre vente');

	}

}

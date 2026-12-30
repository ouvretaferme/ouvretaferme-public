<?php
namespace preaccounting;

/**
 * Le décor d'une vente dont chaque facture d'acompte est restée papier ou passée par la plateforme agréée : la vente de
 * 49,56 TTC à deux taux, ses acomptes, et ce que l'import doit laisser sous chaque compte. Les factures, leur passage par la
 * plateforme et la finale électronique sont ceux de `DepositInvoicingFixtureTest`.
 */
abstract class PaperDepositFixtureTest extends DepositInvoicingFixtureTest {

	/** Les comptes que lit getBalances(), dans l'ordre de balances(). */
	protected const CLASSES = [
		'advance' => \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS,
		'vatAdvance' => \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS,
		'vat' => \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT,
		'vatPending' => \account\AccountSetting::VAT_SELL_PENDING_CLASS,
		'sold' => \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS,
	];

	/** La vente de 49,56 TTC, 35,58 à 5,5 % et 13,98 à 20 %, ou sans taxe. */
	protected function createDepositSale(bool $hasVat): \selling\Sale {
		return $this->createSaleWithItems([[35.58, $hasVat ? 5.5 : 0.0], [13.98, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat], withPayment: FALSE);
	}

	/** Un acompte réglé par virement rapproché et facturé, passé par la plateforme s'il est électronique. */
	protected function createDeposit(\selling\Sale $eSale, float $amount, bool $isElectronic): \selling\Invoice {

		$eInvoice = $this->createDepositPaid($eSale, $amount);

		if($isElectronic) {
			$this->transmit($eInvoice);
		}

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** Un acompte réglé en espèces, mis au cahier sur la vente et validé, facturé ensuite. */
	protected function createDepositPaidInRegister(\selling\Sale $eSale, float $amount): \selling\Invoice {

		$this->getRegister();

		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount, $this->getMethod());
		$this->register(\cash\Cash::SELL_SALE, $ePayment);

		return $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));

	}

	/** Un acompte facturé, dont le règlement est revenu impayé. */
	protected function createDepositReturnedUnpaid(\selling\Sale $eSale, float $amount): \selling\Invoice {

		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount, $this->getMethodTransfer());
		$eInvoice = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));

		\payment\PaymentLib::unpay(\payment\PaymentLib::getById($ePayment['id']));
		\payment\PaymentTransactionLib::recalculate($eInvoice);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/**
	 * Une finale électronique dont l'acompte de 30,00, impayé, est rejeté en mai.
	 *
	 * @return \invoicing\Invoicing[] L'acompte, puis la finale de juin
	 */
	protected function createFinalOfRejectedDeposit(bool $hasVat): array {

		$eSale = $this->createDepositSale($hasVat);
		$eInvoicingDeposit = $this->send($this->createDepositReturnedUnpaid($eSale, 30.00));
		$this->rejectDeposit($eInvoicingDeposit);

		$this->setClock('2026-06-10 12:00:00');

		return [$eInvoicingDeposit, $this->createElectronicFinal($eSale)];

	}

	/** L'avoir d'un acompte, ou d'une part, remboursé par un chèque rapproché. */
	protected function createCreditNote(\selling\Invoice $eInvoiceDeposit, ?float $amount = NULL): \selling\Invoice {

		$amount ??= $eInvoiceDeposit['priceIncludingVat'];

		$eInvoiceCredit = \selling\InvoiceLib::createDepositCreditNote($eInvoiceDeposit, new \payment\Payment([
			'method' => $this->getMethodCheck(),
			'paidAt' => \Clock::date(),
		]), \Clock::date(), amount: $amount);

		$eInvoiceCredit = \selling\InvoiceLib::getById($eInvoiceCredit['id']);

		// Le numéro que `createInvoiceDeposit()` pose aussi
		\selling\InvoiceLib::associateDocument($eInvoiceCredit);
		$eInvoiceCredit = $this->setInvoiceGenerated(\selling\InvoiceLib::getById($eInvoiceCredit['id']));

		$this->reconcilePayment($eInvoiceCredit, $eInvoiceCredit['depositPayment'], -$amount);

		return \selling\InvoiceLib::getById($eInvoiceCredit['id']);

	}

	/** Une clé absente se lit nulle : le résultat reste juste, et seul l'avertissement dit la lecture en trop. */
	protected function assertNoWarning(\Closure $callback, string $label): void {

		$warnings = [];

		set_error_handler(function(int $code, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$callback();
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, $label.' : aucun avertissement');

	}

	protected function countOperations(): int {
		return \journal\Operation::model()->whereId('>', $this->operationLast)->count();
	}

	protected static function balances(float $advance = 0.0, float $vatAdvance = 0.0, float $vat = 0.0, float $sold = 0.0): array {
		return ['advance' => $advance, 'vatAdvance' => $vatAdvance, 'vat' => $vat, 'vatPending' => 0.0, 'sold' => $sold];
	}

	/** La vente entière en produit, rien en avance. */
	protected function getWhole(bool $hasVat): array {
		return $hasVat ? self::balances(vat: 4.18, sold: 45.38) : self::balances(sold: 49.56);
	}

	/** L'acompte de 30,00 importé, avant sa finale. */
	protected function getAdvance(bool $hasVat): array {
		return $hasVat ? self::balances(advance: 30.00, vatAdvance: -2.53, vat: 2.53) : self::balances(advance: 30.00);
	}

}
?>

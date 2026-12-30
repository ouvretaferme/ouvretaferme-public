<?php
namespace preaccounting;

/**
 * L'import des factures électroniques approuvées en partie : un achat n'entre ni par sa pièce ni par son règlement, même une
 * fois payé, une vente entre pour son montant (`\invoicing\InvoicingLib::whereNotApprovedPartially()`). Joué par
 * `ImportLib::do()`, et jugé sur les écritures du journal.
 *
 * Lancement : dev/test package=preaccounting file=ApprovedPartiallyImport
 */
class ApprovedPartiallyImportTest extends \invoicing\ApprovedPartiallyFixtureTest {

	const FROM = '2026-12-01';
	const DATE = '2026-12-05';

	/** Les tenues d'un régime : la comptabilité complète s'éprouve à l'engagement et en trésorerie. */
	private function getAccountingTypes(string $accountingMode): array {

		return match($accountingMode) {
			\financialYear\FinancialYear::ACCOUNTING => [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH],
			\financialYear\FinancialYear::CASH_RECEIPTS => [\financialYear\FinancialYear::CASH],
		};

	}

	private function import(string $type, string $direction): void {

		$this->setAdminOnline();

		ImportLib::do($this->getStructureAccounting(), $type, self::FROM, $this->getRegister(), $direction);

	}

	private function createPurchase(array $properties = []): \invoicing\Invoicing {
		return $this->createInvoicingIn(120.00, 20.0, $properties + ['date' => self::DATE, 'paymentAmount' => 0.0]);
	}

	private function pay(\invoicing\Invoicing $eInvoicing, float $amount = 120.00): \payment\Payment {
		return $this->createPaymentOnInvoicing($eInvoicing, $amount, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, $amount, 'Virement fournisseur du décor', self::DATE), ['paidAt' => self::DATE]);
	}

	private function getInvoicingHash(\invoicing\Invoicing $eInvoicing): ?string {
		return \invoicing\Invoicing::model()->whereId($eInvoicing['id'])->getValue('accountingHash');
	}

	private function getPaymentHash(\payment\Payment $ePayment): ?string {
		return \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];
	}

	/** Chaque suite de statuts sur un achat réglé, dans chaque tenue : la charge entre une fois, ou pas du tout. */
	public function testPurchasesAcrossRegimes(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$charge = $hasVat ? 100.00 : 120.00;

			foreach($this->getAccountingTypes($accountingMode) as $accountingType) {

				$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, $accountingType);

				$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);
				$label = $accountingMode.' / '.$accountingType.' / '.($hasVat ? 'TVA' : 'sans TVA').' : ';
				$imported = [];

				foreach([[self::INCLUDED + self::getDeadCases(), TRUE], [self::EXCLUDED, FALSE]] as [$cases, $isImported]) {

					foreach($cases as $case => $statusCodes) {
						$eInvoicing = $this->createPurchase();
						$ePayment = $this->pay($eInvoicing);
						$this->addEvents($eInvoicing, $statusCodes);
						$imported[] = [$case, $isImported, $eInvoicing, $ePayment];
					}

				}

				// Morte sans règlement rapproché, rien ne la fait entrer
				$cInvoicingUnpaid = [];

				foreach(self::getDeadCases() as $case => $statusCodes) {
					$cInvoicingUnpaid[$case] = $this->addEvents($this->createPurchase(), $statusCodes);
				}

				foreach(self::REFUSALS as $case => $status) {

					$cInvoicingUnpaid[$case] = $this->addRefusal($this->createPurchase(), $status);

					$eInvoicing = $this->createPurchase();
					$ePayment = $this->pay($eInvoicing);
					$this->addRefusal($eInvoicing, $status);
					$imported[] = [$case, $status === \invoicing\OutgoingEvent::SENT, $eInvoicing, $ePayment];

				}

				$this->import('invoicing', \invoicing\Invoicing::IN);

				foreach($cInvoicingUnpaid as $case => $eInvoicing) {
					$this->assertEquals(NULL, $this->getInvoicingHash($eInvoicing), $label.$case.', sans règlement, elle n\'entre pas');
				}

				foreach($imported as [$case, $isImported, $eInvoicing, $ePayment]) {

					$invoicingHash = $this->getInvoicingHash($eInvoicing);
					$paymentHash = $this->getPaymentHash($ePayment);

					if($isImported === FALSE) {
						$this->assertEquals([NULL, NULL], [$invoicingHash, $paymentHash], $label.$case.', ni la facture ni son règlement n\'entrent');
						continue;
					}

					$this->assertEquals([$isAccrual, TRUE], [$invoicingHash !== NULL, $paymentHash !== NULL], $label.$case.', la pièce à l\'engagement seulement, le règlement partout');

					$aggregate = $this->aggregateOperations((string)($isAccrual ? $invoicingHash : $paymentHash));
					$this->assertEquals($charge, $this->sumFromClass($aggregate, \account\AccountSetting::CHARGE_ACCOUNT_CLASS), $label.$case.', la charge pour son montant');

				}

			}

		});

	}

	/** Ni les ventes ni les factures importées ne font chercher les approbations partielles : la synthèse les lit mois par mois. */
	public function testReadOnlyForPurchasesToImport(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, TRUE);

		$count = function(string $direction, bool $imported): int {

			$queries = \Database::capture(fn() => InvoicingLib::countForAccrualImport($this->getStructureAccounting(), ['2026-12'], $direction, imported: $imported));

			return count(array_filter($queries, fn($query) => str_contains(json_encode($query, JSON_INVALID_UTF8_SUBSTITUTE), \invoicing\OutgoingEvent::model()->getTable())));

		};

		$this->assertEquals(1, $count(\invoicing\Invoicing::IN, FALSE), 'achats à importer');
		$this->assertEquals(0, $count(\invoicing\Invoicing::IN, TRUE), 'achats importés');
		$this->assertEquals(0, $count(\invoicing\Invoicing::OUT, FALSE), 'ventes à importer');
		$this->assertEquals(0, $count(\invoicing\Invoicing::OUT, TRUE), 'ventes importées');

	}

	/** Importée entière avant d'être approuvée en partie, la facture a sa dette au 401 : son règlement la solde. */
	public function testImportedThenApprovedPartially(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$label = $hasVat ? 'TVA : ' : 'sans TVA : ';

			$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$count = fn() => InvoicingLib::countForAccrualImport($this->getStructureAccounting(), ['2026-12'], \invoicing\Invoicing::IN, imported: TRUE)['2026-12'];

			$before = $count();

			$eInvoicing = $this->createPurchase();
			$this->import('invoicing', \invoicing\Invoicing::IN);

			$hash = $this->getInvoicingHash($eInvoicing);

			if($this->assertDecorPresent($hash !== NULL, $label.'la facture est importée entière') === FALSE) {
				return;
			}

			$this->addEvents($eInvoicing, self::EXCLUDED['approuvée en partie']);

			$this->assertEquals($before + 1, $count(), $label.'elle reste parmi les factures importées');

			$ePayment = $this->pay($eInvoicing);
			$this->import('invoicing', \invoicing\Invoicing::IN);

			$aggregate = $this->aggregateOperations((string)$this->getPaymentHash($ePayment));

			$this->assertEquals(120.00, $this->sumFromClass($aggregate, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS), $label.'son règlement solde le 401');
			$this->assertEquals($hash, $this->getInvoicingHash($eInvoicing), $label.'sa pièce n\'est pas écrite une seconde fois');

		}

	}

	/**
	 * Un achat de 120,00 € approuvé à hauteur de 80,00 € après l'import d'un premier règlement de 60,00 €. La dépense est la
	 * somme payée : les règlements suivants entrent, et la structure n'a rien à saisir. L'écriture du premier supprimée,
	 * plus rien n'est au journal et l'achat est de nouveau retenu. À l'engagement, la pièce entre avant ses règlements
	 * (`testImportedThenApprovedPartially()`).
	 */
	public function testApprovedPartiallyAfterAPaymentImported(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, \financialYear\FinancialYear::CASH);

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA').', ';

			foreach([
				'60 puis 20' => [20.00, $hasVat ? [66.67, 13.33] : [80.00, 0.0]],
				'60 puis 60' => [60.00, $hasVat ? [100.00, 20.00] : [120.00, 0.0]],
			] as $case => [$amount, $expected]) {

				[$eInvoicing, $ePaymentFirst] = $this->createPaidThenApprovedPartially();
				$this->assertApprovedPartially(FALSE, $eInvoicing, $label.$case.', un règlement importé');

				$ePaymentSecond = $this->pay($eInvoicing, $amount);
				$this->import('invoicing', \invoicing\Invoicing::IN);

				$this->assertEquals($expected, $this->getChargeAndVat([$ePaymentFirst, $ePaymentSecond]), $label.$case.', la charge et la taxe des sommes payées');

			}

			[$eInvoicing, $ePaymentFirst] = $this->createPaidThenApprovedPartially();

			\journal\OperationLib::deleteByHash((string)$this->getPaymentHash($ePaymentFirst));

			$this->assertEquals(NULL, $this->getPaymentHash($ePaymentFirst), $label.'le premier règlement n\'est plus importé');
			$this->assertApprovedPartially(TRUE, $eInvoicing, $label.'l\'écriture du premier règlement supprimée');

			$ePaymentSecond = $this->pay($eInvoicing, 20.00);
			$this->import('invoicing', \invoicing\Invoicing::IN);

			$this->assertEquals([NULL, NULL], [$this->getPaymentHash($ePaymentFirst), $this->getPaymentHash($ePaymentSecond)], $label.'l\'écriture supprimée, aucun règlement n\'entre');

		});

	}

	/** @return array{0: \invoicing\Invoicing, 1: \payment\Payment} */
	private function createPaidThenApprovedPartially(): array {

		$eInvoicing = $this->createPurchase();
		$ePayment = $this->pay($eInvoicing, 60.00);

		$this->import('invoicing', \invoicing\Invoicing::IN);
		$this->assertDecorPresent($this->getPaymentHash($ePayment) !== NULL, 'le premier règlement importé');

		$this->addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_APPROVED_PARTIALLY, ['details' => ['reported_data' => [
			['currency_code' => 'EUR', 'amount' => 80.00, 'type_code' => \invoicing\InvoicingSetting::AMOUNT_APPROVED_INCLUDING_VAT, 'value_percent' => 20.0],
			['currency_code' => 'EUR', 'amount' => 40.00, 'type_code' => \invoicing\InvoicingSetting::AMOUNT_NOT_APPROVED_INCLUDING_VAT, 'value_percent' => 20.0],
		]]]);

		return [$eInvoicing, $ePayment];

	}

	private function getChargeAndVat(array $payments): array {

		$amounts = [0.0, 0.0];

		foreach($payments as $ePayment) {
			$aggregate = $this->aggregateOperations((string)$this->getPaymentHash($ePayment));
			$amounts[0] += $this->sumFromClass($aggregate, \account\AccountSetting::CHARGE_ACCOUNT_CLASS);
			$amounts[1] += $this->sumFromClass($aggregate, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT);
		}

		return array_map(fn(float $amount) => round($amount, 2), $amounts);

	}

	/** Un client qui approuve en partie ne réduit pas la vente : elle entre comme une autre, pièce ou règlement. */
	public function testSalesAcrossRegimes(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$product = $hasVat ? -100.00 : -120.00;

			foreach($this->getAccountingTypes($accountingMode) as $accountingType) {

				$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, $accountingType);

				$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);

				foreach(['sans décision' => []] + self::EXCLUDED as $case => $statusCodes) {

					$label = $accountingMode.' / '.$accountingType.' / '.($hasVat ? 'TVA' : 'sans TVA').', vente '.$case.' : ';

					$eInvoice = $this->createInvoice($this->createSaleWithItems([[120.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat]));
					$ePayment = $this->reconcileInvoicePayment($eInvoice, 120.00)['payment'];
					$eInvoicing = $this->createInvoicingSale(\selling\InvoiceLib::getById($eInvoice['id']));
					$this->addEvents($eInvoicing, $statusCodes);

					$this->import('invoice', \invoicing\Invoicing::OUT);

					$hash = $isAccrual ? $this->getInvoicingHash($eInvoicing) : $this->getPaymentHash($ePayment);

					$this->assertDiffer(NULL, $hash, $label.'elle entre');
					$aggregate = $this->aggregateOperations((string)$hash);
					$this->assertEquals($product, $this->sumFromClass($aggregate, \account\AccountSetting::PRODUCT_ACCOUNT_CLASS), $label.'le produit pour son montant');
					$this->assertEquals($isAccrual ? 120.00 : 0.0, $this->sumFromClass($aggregate, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), $label.'la créance pour son total, à l\'engagement');
					// Collectée, ou en attente d'encaissement à l'engagement : une taxe déductible ne la vaut pas
					$vat = $this->sumFromClass($aggregate, \account\AccountSetting::VAT_SELL_CLASS_PREFIX) + $this->sumFromClass($aggregate, \account\AccountSetting::VAT_SELL_PENDING_CLASS);
					$this->assertEquals($hasVat ? -20.00 : 0.0, round($vat, 2), $label.'sa taxe collectée');

				}

			}

		});

	}

}
?>

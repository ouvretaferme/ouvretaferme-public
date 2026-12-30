<?php
namespace preaccounting;

/**
 * L'écart de règlement selon la tenue (D9, bout 14 de l'étude), sur la structure du décor, dont
 * le seuil `reconciliationDifferenceAmountMax` est lu, jamais posé.
 *
 * Sous le seuil, l'écart se solde en charge ou en produit dans toutes les tenues, et à l'engagement le
 * client est crédité du dû entier puis lettré. Au-delà, la comptabilité de trésorerie l'envoie en compte
 * d'attente, le livre des recettes en charge ou en produit, faute de compte d'attente à solder à la clôture
 * (`AccountLib::getGapAccountNumber()`), quand l'engagement ne solde rien : le client porte la différence,
 * reste ouvert et n'est pas lettré,
 * et les écrans, qui lisent le même `Payment::getAccountingGap()`, annoncent zéro. Plusieurs règlements
 * sur un document n'ont pas d'écart avec ce qu'il a reçu, et chaque pièce reste équilibrée : à l'engagement
 * chaque règlement solde ce qu'il paie, en trésorerie la part de trop-perçu de chaque règlement est
 * logée sur le compte que le trop-perçu entier appelle. L'écart d'un règlement avec son propre virement
 * s'écrit quel que soit leur nombre. L'export écrit la même pièce que l'import.
 *
 * Le document est daté du premier jour de l'exercice et le mouvement du jour, comme ImportAccrual.
 *
 * Lancement : dev/test package=preaccounting file=AccountingGapAccrual
 */
class AccountingGapAccrualTest extends FecFixtureTest {

	private const ITEMS_VAT = [[120.00, 20.0]];
	private const ITEMS_NO_VAT = [[120.00, 0.0]];

	/**
	 * Un règlement seul : sous le seuil l'écart est soldé. Au-delà, un règlement inférieur au dû est un
	 * règlement partiel dans les deux tenues, qui n'écrit que sa part, et seul le trop-perçu de la
	 * trésorerie va en attente quand l'engagement laisse le client ouvert.
	 */
	public function testSinglePaymentAcrossTenues(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		// [réglé, écart annoncé en trésorerie, écart annoncé à l'engagement, compte de l'écart]
		$cases = [
			'client qui paie un peu moins' => [118.00, 2.00, 2.00, \account\AccountSetting::CHARGES_OTHER_CLASS],
			'client qui paie un peu plus' => [122.00, -2.00, -2.00, \account\AccountSetting::PRODUCT_OTHER_CLASS],
			'client qui paie la moitié' => [60.00, 0.00, 0.00, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS],
			'client qui paie bien plus' => [130.00, -10.00, 0.00, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS],
		];

		foreach($cases as $case => [$paid, $gap, $gapAccrual, $account]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($case, $paid, $gap, $gapAccrual, $account) {

				$label = $case.' ('.$tenue.')';
				$isSettled = ($gapAccrual !== 0.0);

				[, $ePayment] = $this->createInvoiceReconciled($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, $paid);

				$ePayment = $this->getExportedPayment($ePayment['id'], $label);

				if($ePayment->empty()) {
					return;
				}

				$aggregated = $this->aggregateFec($ePayment['operations']);

				if($isAccrual) {

					$this->assertEquals($gapAccrual, $ePayment['accountingGap'], $label.' : écart annoncé');
					$this->assertEquals($gapAccrual, $this->sumFromClass($aggregated, $account), $label.' : ligne d\'écart en '.$account);
					$this->assertEquals(0.0, $this->sumFromClass($aggregated, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS), $label.' : jamais de compte d\'attente à l\'engagement');
					$this->assertEquals($isSettled ? -120.00 : -$paid, $this->sumFromClass($aggregated, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), $label.' : le client crédité du dû si l\'écart est soldé, du réglé sinon');

				} else {

					// Le livre des recettes n'a pas de compte d'attente : le trop-perçu y est un produit
					$accountGap = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS and $gap < 0) ? \account\AccountSetting::PRODUCT_OTHER_CLASS : $account;

					$this->assertEquals($gap, $ePayment['accountingGap'], $label.' : écart annoncé');
					$this->assertEquals($gap, $this->sumFromClass($aggregated, $accountGap), $label.' : ligne d\'écart en '.$accountGap);

					if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
						$this->assertEquals(0.0, $this->sumFromClass($aggregated, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS), $label.' : jamais de compte d\'attente au livre des recettes');
					}
					$this->assertEquals(0.0, $this->sumFromClass($aggregated, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), $label.' : pas de client en trésorerie');

				}

				if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
					$this->assertEquals($paid, $this->sumFromClass($aggregated, \account\AccountSetting::BANK_ACCOUNT_CLASS), $label.' : la banque au débit du réglé');
				}

				$this->assertBalanced($ePayment['operations'], $accountingMode, $paid, $label);

			});

		}

	}

	/** L'import réel : sous le seuil le client est lettré, au-delà il reste ouvert sous une lettre partielle. */
	public function testImportLettersOnlyWhatIsSettled(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		[$eInvoiceSettled, $ePaymentSettled] = $this->createInvoiceReconciled(self::ITEMS_VAT, 118.00);
		[$eInvoiceOpen, $ePaymentOpen] = $this->createInvoiceReconciled(self::ITEMS_VAT, 60.00);

		$this->import($this->getDocumentMonth());
		$this->import($this->getPaymentMonth());

		$settledInvoiceHash = \selling\InvoiceLib::getById($eInvoiceSettled['id'])['accountingHash'];
		$settledPaymentHash = \payment\PaymentLib::getById($ePaymentSettled['id'])['accountingHash'];
		$openInvoiceHash = \selling\InvoiceLib::getById($eInvoiceOpen['id'])['accountingHash'];
		$openPaymentHash = \payment\PaymentLib::getById($ePaymentOpen['id'])['accountingHash'];

		$this->assertDiffer(NULL, $settledPaymentHash, 'sous le seuil : le règlement est importé');
		$this->assertDiffer(NULL, $openPaymentHash, 'au-delà du seuil : le règlement est importé');

		$settled = $this->aggregateOperations($settledPaymentHash);
		$this->assertEquals(2.00, $this->sumFromClass($settled, \account\AccountSetting::CHARGES_OTHER_CLASS), 'sous le seuil : l\'écart en charge');
		$this->assertEquals(-120.00, $this->sumFromClass($settled, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), 'sous le seuil : le client crédité du dû');
		$this->assertEquals(0.0, $this->sumFromClass($settled, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS) + $this->sumFromClass($this->aggregateOperations($settledInvoiceHash), \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), 'sous le seuil : le client est soldé');
		$this->assertLettered([$settledInvoiceHash, $settledPaymentHash], 'sous le seuil');

		$open = $this->aggregateOperations($openPaymentHash);
		$this->assertEquals(0.0, $this->sumFromClass($open, \account\AccountSetting::CHARGES_OTHER_CLASS) + $this->sumFromClass($open, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS), 'au-delà du seuil : aucune ligne d\'écart');
		$this->assertEquals(-60.00, $this->sumFromClass($open, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), 'au-delà du seuil : le client crédité du réglé');
		$this->assertEquals(60.00, $this->sumFromClass($open, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS) + $this->sumFromClass($this->aggregateOperations($openInvoiceHash), \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), 'au-delà du seuil : le client doit encore 60');
		$letterings = $this->getLetterings([$openInvoiceHash, $openPaymentHash]);
		$this->assertTrue(count($letterings) === 2 and count(array_unique($letterings)) === 1 and preg_match('/^[a-z]+@$/', first($letterings)) === 1, 'au-delà du seuil : la facture et le règlement forment un groupe partiel, en minuscules et sans date : '.implode(', ', $letterings));

	}

	/** L'écran de la banque lit la même règle : un trop-perçu au-delà du seuil ne s'annonce qu'en trésorerie, où il va en attente. */
	public function testBankScreenFollowsTheTenue(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		foreach([
			'engagement' => [\financialYear\FinancialYear::ACCRUAL, 0.0],
			'trésorerie' => [\financialYear\FinancialYear::CASH, -10.00],
		] as $tenue => [$accountingType, $gap]) {

			$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
			$this->setAccountingType($accountingType);

			[, $ePayment] = $this->createInvoiceReconciled(self::ITEMS_VAT, 130.00);

			$eCashflow = \bank\Cashflow::model()
				->select(\bank\Cashflow::getSelection())
				->whereId($ePayment['cashflow']['id'])
				->get();

			\bank\CashflowLib::attachAccountingGap(new \Collection([$eCashflow]));

			$this->assertEquals($gap, $eCashflow['accountingGap'], $tenue.' : l\'écart que la banque annonce sur le mouvement');

		}

	}

	/**
	 * Plusieurs règlements, chacun du montant de son virement : aucun écart, chaque pièce reste équilibrée, et le client
	 * porte à l'engagement ce qui n'est pas réglé ou trop réglé.
	 */
	public function testSeveralPaymentsStayBalanced(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		// [premier règlement, second règlement, parts de trop-perçu en trésorerie]
		$cases = [
			'deux règlements qui dépassent' => [50.00, 80.00, [3.85, 6.15]],
			'deux règlements qui n\'atteignent pas' => [50.00, 40.00, [0.0, 0.0]],
		];

		foreach($cases as $case => [$first, $second, $shares]) {

			foreach([TRUE, FALSE] as $isAccrual) {

				$label = $case.' ('.($isAccrual ? 'engagement' : 'trésorerie').')';

				$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
				$this->setAccountingType($isAccrual ? \financialYear\FinancialYear::ACCRUAL : \financialYear\FinancialYear::CASH);

				[$eInvoice, $ePaymentFirst] = $this->createInvoiceReconciled(self::ITEMS_VAT, $first);
				$ePaymentSecond = $this->addPaymentReconciled($eInvoice, $second);

				$third = 0.0;

				foreach([[$ePaymentFirst, $first, $shares[0]], [$ePaymentSecond, $second, $shares[1]]] as [$ePayment, $paid, $share]) {

					$ePayment = $this->getExportedPayment($ePayment['id'], $label);

					if($ePayment->empty()) {
						continue;
					}

					$aggregated = $this->aggregateFec($ePayment['operations']);

					$this->assertEquals(0.0, $ePayment['accountingGap'], $label.' : aucun écart annoncé sur le règlement de '.$paid);
					$this->assertEquals($paid, $this->sumFromClass($aggregated, \account\AccountSetting::BANK_ACCOUNT_CLASS), $label.' : la banque au débit de '.$paid);
					$this->assertBalanced($ePayment['operations'], \financialYear\FinancialYear::ACCOUNTING, $paid, $label.', règlement de '.$paid);

					if($isAccrual) {
						$this->assertEquals(-$paid, $this->sumFromClass($aggregated, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), $label.' : le client crédité de '.$paid);
					} else {
						$this->assertEquals(-$share, $this->sumFromClass($aggregated, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS), $label.' : la part de trop-perçu du règlement de '.$paid.' en attente');
					}

					$third += $this->sumFromClass($aggregated, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS);

				}

				if($isAccrual) {
					$this->assertEquals(round(120.00 - $first - $second, 2), round(120.00 + $third, 2), $label.' : le client porte la différence, non lettrée');
				}

			}

		}

	}

	/**
	 * Une pièce réglée en deux fois, dont le second virement n'a pas le montant du règlement noté : la banque s'écrit au
	 * montant reçu et l'écart va au compte d'un règlement unique. Le premier règlement, du montant de son virement, ne bouge
	 * pas. Au-delà du seuil, seule la trésorerie écrit l'écart, en attente.
	 */
	public function testSeveralPaymentsWriteTheBankAsReceived(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		// [reçu en banque pour un règlement noté 20,00, écart, compte de l'écart, l'écart dépasse le seuil]
		$cases = [
			'virement plus petit' => [19.80, 0.20, \account\AccountSetting::CHARGES_OTHER_CLASS, FALSE],
			'virement plus gros' => [20.20, -0.20, \account\AccountSetting::PRODUCT_OTHER_CLASS, FALSE],
			'écart au seuil' => [17.00, 3.00, \account\AccountSetting::CHARGES_OTHER_CLASS, FALSE],
			'écart un centime au-delà du seuil' => [16.99, 3.01, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS, TRUE],
			'virement bien plus gros' => [95.58, -75.58, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS, TRUE],
		];

		foreach($cases as $case => [$received, $gap, $account, $isOverThreshold]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($case, $received, $gap, $account, $isOverThreshold) {

				$label = $case.' ('.$tenue.')';
				$isAccounting = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);
				$isWritten = ($isOverThreshold === FALSE or ($isAccounting and $isAccrual === FALSE));

				[$eInvoice, $ePaymentFirst] = $this->createInvoiceReconciled($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, 100.00);
				$ePaymentSecond = $this->addPaymentReceived($eInvoice, 20.00, $received);

				$ePaymentFirst = $this->getExportedPayment($ePaymentFirst['id'], $label);
				$ePaymentSecond = $this->getExportedPayment($ePaymentSecond['id'], $label);

				if($ePaymentFirst->empty() or $ePaymentSecond->empty()) {
					return;
				}

				$this->assertEquals(0.0, $ePaymentFirst['accountingGap'], $label.' : aucun écart sur le premier règlement');
				$this->assertBalanced($ePaymentFirst['operations'], $accountingMode, 100.00, $label.', premier règlement');

				$aggregated = $this->aggregateFec($ePaymentSecond['operations']);

				$this->assertEquals($isWritten ? $gap : 0.0, $ePaymentSecond['accountingGap'], $label.' : écart annoncé');
				$this->assertEquals($isWritten ? $gap : 0.0, $this->sumFromClass($aggregated, $account), $label.' : ligne d\'écart en '.$account);
				$this->assertBalanced($ePaymentSecond['operations'], $accountingMode, $isWritten ? $received : 20.00, $label.', second règlement');

				if($isAccounting) {
					$this->assertEquals($isWritten ? $received : 20.00, $this->sumFromClass($aggregated, \account\AccountSetting::BANK_ACCOUNT_CLASS), $label.' : la banque au montant reçu');
				}

				if($isAccrual) {
					$this->assertEquals(-20.00, $this->sumFromClass($aggregated, \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS), $label.' : le client crédité du montant noté');
				}

				if($isAccrual === FALSE and $hasVat) {
					$this->assertEquals(-3.33, $this->sumFromClass($aggregated, '44571'), $label.' : la TVA reste celle du montant noté');
				}

				$this->assertImportedAsExported($ePaymentSecond, $label);

			});

		}

	}

	/** La même règle pour une vente sans facture, le cas le plus courant d'un paiement en plusieurs fois. */
	public function testSeveralPaymentsOfASaleWriteTheBankAsReceived(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$cases = [
			'virement plus petit' => [19.80, 0.20, \account\AccountSetting::CHARGES_OTHER_CLASS],
			'virement plus gros' => [20.20, -0.20, \account\AccountSetting::PRODUCT_OTHER_CLASS],
		];

		foreach($cases as $case => [$received, $gap, $account]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($case, $received, $gap, $account) {

				$label = $case.' ('.$tenue.')';

				// Livrée dans un mois échu : à l'engagement, l'import écrit la vente avant son règlement
				$eSale = $this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, ['deliveredAt' => $this->getFinancialYear()['startDate']], withPayment: FALSE);

				$ePaymentFirst = $this->getExportedPayment($this->addPaymentReceived($eSale, 100.00, 100.00)['id'], $label, 'sale');
				$ePaymentSecond = $this->getExportedPayment($this->addPaymentReceived($eSale, 20.00, $received)['id'], $label, 'sale');

				if($ePaymentFirst->empty() or $ePaymentSecond->empty()) {
					return;
				}

				$aggregated = $this->aggregateFec($ePaymentSecond['operations']);

				$this->assertEquals(0.0, $ePaymentFirst['accountingGap'], $label.' : aucun écart sur le premier règlement');
				$this->assertEquals($gap, $ePaymentSecond['accountingGap'], $label.' : écart annoncé');
				$this->assertEquals($gap, $this->sumFromClass($aggregated, $account), $label.' : ligne d\'écart en '.$account);
				$this->assertBalanced($ePaymentSecond['operations'], $accountingMode, $received, $label);

				if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
					$this->assertEquals($received, $this->sumFromClass($aggregated, \account\AccountSetting::BANK_ACCOUNT_CLASS), $label.' : la banque au montant reçu');
				}

				$this->assertImportedAsExported($ePaymentSecond, $label, 'sale');

			});

		}

	}

	/** Un achat réglé en deux fois : payer moins que noté est un produit, payer plus une charge. */
	public function testSeveralPaymentsOfAPurchaseWriteTheBankAsPaid(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		// [sorti de la banque pour un règlement noté 20,00, écart, compte de l'écart, l'écart dépasse le seuil]
		$cases = [
			'prélèvement plus petit' => [19.80, -0.20, \account\AccountSetting::PRODUCT_OTHER_CLASS, FALSE],
			'prélèvement plus gros' => [20.20, 0.20, \account\AccountSetting::CHARGES_OTHER_CLASS, FALSE],
			'prélèvement plus petit, au-delà du seuil' => [16.99, -3.01, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS, TRUE],
		];

		foreach($cases as $case => [$paid, $gap, $account, $isOverThreshold]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($case, $paid, $gap, $account, $isOverThreshold) {

				$label = $case.' ('.$tenue.')';
				$isAccounting = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);
				$isWritten = ($isOverThreshold === FALSE or ($isAccounting and $isAccrual === FALSE));

				$eInvoicing = $this->createInvoicingIn(120.00, $hasVat ? 20.0 : 0.0, ['date' => $this->getFinancialYear()['startDate']]);

				$ePaymentFirst = $this->createPaymentOnInvoicing($eInvoicing, 100.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 100.00, 'Prélèvement du décor FEC'));
				$ePaymentSecond = $this->createPaymentOnInvoicing($eInvoicing, 20.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, $paid, 'Prélèvement du décor FEC'));

				$ePaymentFirst = $this->getExportedPayment($ePaymentFirst['id'], $label, 'invoicing', \invoicing\Invoicing::IN);
				$ePaymentSecond = $this->getExportedPayment($ePaymentSecond['id'], $label, 'invoicing', \invoicing\Invoicing::IN);

				if($ePaymentFirst->empty() or $ePaymentSecond->empty()) {
					return;
				}

				$this->assertEquals(0.0, $ePaymentFirst['accountingGap'], $label.' : aucun écart sur le premier règlement');

				$aggregated = $this->aggregateFec($ePaymentSecond['operations']);

				$this->assertEquals($isWritten ? $gap : 0.0, $ePaymentSecond['accountingGap'], $label.' : écart annoncé');
				$this->assertEquals($isWritten ? $gap : 0.0, $this->sumFromClass($aggregated, $account), $label.' : ligne d\'écart en '.$account);
				$this->assertBalanced($ePaymentSecond['operations'], $accountingMode, $isWritten ? -$paid : -20.00, $label);

				if($isAccounting) {
					$this->assertEquals($isWritten ? -$paid : -20.00, $this->sumFromClass($aggregated, \account\AccountSetting::BANK_ACCOUNT_CLASS), $label.' : la banque au montant sorti');
				}

				if($isAccrual) {
					$this->assertEquals(20.00, $this->sumFromClass($aggregated, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS), $label.' : le fournisseur débité du montant noté');
				}

				if($isAccrual === FALSE and $hasVat) {
					$this->assertEquals(3.33, $this->sumFromClass($aggregated, '44566'), $label.' : la TVA reste celle du montant noté');
				}

				$this->assertImportedAsExported($ePaymentSecond, $label, 'invoicing', \invoicing\Invoicing::IN);

			});

		}

	}

	/**
	 * Un remboursement d'un autre montant que celui noté : rendre moins est un produit, rendre plus une charge. Le trop-perçu
	 * d'une facture est rendu par un second règlement, un avoir par le seul qu'il a.
	 */
	public function testRefundWritesTheBankAsPaid(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		// [sorti de la banque pour un remboursement noté 20,00, écart, compte de l'écart]
		$cases = [
			'rendu moins que noté' => [19.80, -0.20, \account\AccountSetting::PRODUCT_OTHER_CLASS],
			'rendu plus que noté' => [20.20, 0.20, \account\AccountSetting::CHARGES_OTHER_CLASS],
		];

		foreach($cases as $case => [$paid, $gap, $account]) {

			foreach(['trop-perçu', 'avoir'] as $document) {

				$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($case, $document, $paid, $gap, $account) {

					$label = $document.' '.$case.' ('.$tenue.')';
					$vatRate = $hasVat ? 20.0 : 0.0;

					$eInvoice = match($document) {
						'trop-perçu' => $this->createInvoiceReconciled([[120.00, $vatRate]], 140.00)[0],
						'avoir' => $this->createInvoiceUnpaid([[-20.00, $vatRate]]),
					};

					$ePayment = $this->getExportedPayment($this->addPaymentReceived($eInvoice, -20.00, -$paid)['id'], $label);

					if($ePayment->empty()) {
						return;
					}

					$aggregated = $this->aggregateFec($ePayment['operations']);

					$this->assertEquals($gap, $ePayment['accountingGap'], $label.' : écart annoncé');
					$this->assertEquals($gap, $this->sumFromClass($aggregated, $account), $label.' : ligne d\'écart en '.$account);
					$this->assertBalanced($ePayment['operations'], $accountingMode, -$paid, $label);

					if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
						$this->assertEquals(-$paid, $this->sumFromClass($aggregated, \account\AccountSetting::BANK_ACCOUNT_CLASS), $label.' : la banque au montant rendu');
					}

					$this->assertImportedAsExported($ePayment, $label);

				});

			}

		}

	}

	/** Un achat trop payé que le fournisseur rend, d'un autre montant que celui noté. */
	public function testSupplierRefundWritesTheBankAsReceived(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		foreach([
			'reçu moins que noté' => [19.80, 0.20, \account\AccountSetting::CHARGES_OTHER_CLASS],
			'reçu plus que noté' => [20.20, -0.20, \account\AccountSetting::PRODUCT_OTHER_CLASS],
		] as $case => [$received, $gap, $account]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($case, $received, $gap, $account) {

				$label = $case.' ('.$tenue.')';

				$eInvoicing = $this->createInvoicingIn(120.00, $hasVat ? 20.0 : 0.0, ['date' => $this->getFinancialYear()['startDate']]);

				$this->createPaymentOnInvoicing($eInvoicing, 140.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 140.00, 'Prélèvement du décor FEC'));
				$ePayment = $this->createPaymentOnInvoicing($eInvoicing, -20.00, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $received, 'Remboursement du décor FEC'));
				$ePayment = $this->getExportedPayment($ePayment['id'], $label, 'invoicing', \invoicing\Invoicing::IN);

				if($ePayment->empty()) {
					return;
				}

				$this->assertEquals($gap, $ePayment['accountingGap'], $label.' : écart annoncé');
				$this->assertEquals($gap, $this->sumFromClass($this->aggregateFec($ePayment['operations']), $account), $label.' : ligne d\'écart en '.$account);
				$this->assertBalanced($ePayment['operations'], $accountingMode, $received, $label);
				$this->assertImportedAsExported($ePayment, $label, 'invoicing', \invoicing\Invoicing::IN);

			});

		}

	}

	/**
	 * Le reste d'une opération plus grosse que son règlement, déjà affecté à la main : l'affectation en a écrit la banque
	 * (`\bank\CashflowLib::allocate()`), et l'import n'écrit aucun écart, sans quoi elle le compterait deux fois.
	 */
	public function testRemainderAllocatedByHandIsNotWrittenAgain(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		// Ce que la facture de 120,00 a déjà reçu avant le règlement de 20,00
		$documents = ['facture soldée' => 100.00, 'facture encore due' => 50.00, 'règlement unique' => NULL];

		foreach($documents as $document => $first) {

			foreach(['reste sous le seuil' => 20.20, 'reste au-delà du seuil' => 95.58] as $case => $received) {

				$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($document, $first, $case, $received) {

					$label = $document.', '.$case.' ('.$tenue.')';
					$items = $hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT;

					$eInvoice = ($first === NULL) ? $this->createInvoiceUnpaid($items) : $this->createInvoiceReconciled($items, $first)[0];
					$ePayment = $this->addPaymentReceived($eInvoice, 20.00, $received);

					$this->allocateByHand($ePayment['cashflow'], round($received - 20.00, 2));

					$ePaymentExported = $this->getExportedPayment($ePayment['id'], $label);

					if($ePaymentExported->empty()) {
						return;
					}

					$this->assertEquals(0.0, $ePaymentExported['accountingGap'], $label.' : aucun écart annoncé');
					$this->assertEquals(0.0, $this->getGapOnBankScreen($ePayment), $label.' : aucun écart annoncé par la banque');
					$this->assertBalanced($ePaymentExported['operations'], $accountingMode, 20.00, $label);
					$this->assertImportedAsExported($ePaymentExported, $label);

					$this->assertEquals(0.0, $this->getGapOnBankScreen($ePayment), $label.' : une fois importé, aucun écart annoncé par la banque');

					if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
						$this->assertEquals($received, \bank\CashflowLib::getById($ePayment['cashflow']['id'])->getRecordedAmount(), $label.' : la banque compte l\'opération une fois');
					}

				});

			}

		}

	}

	/**
	 * Une affectation à la main a déjà pris 75,58 sur un virement de 95,58. Un règlement rapproché des 20,00 qui restent et
	 * noté d'un autre montant garde son écart.
	 */
	public function testPaymentOfTheRemainderKeepsItsGap(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		foreach(['règlement unique' => NULL, 'second règlement' => 50.00] as $document => $first) {

			foreach([[22.00, 2.00], [18.50, -1.50]] as [$noted, $gap]) {

				$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($document, $first, $noted, $gap) {

					$label = $document.', noté '.$noted.' ('.$tenue.')';

					$eCashflow = $this->createCashflowAllocatedInPart($hasVat);

					$this->assertEquals(20.00, $eCashflow->getReconciliationMissing(), $label.' : il reste 20,00 à rapprocher');

					$eInvoice = ($first === NULL) ?
						$this->createInvoiceUnpaid([[$noted, $hasVat ? 20.0 : 0.0]]) :
						$this->createInvoiceReconciled($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, $first)[0];

					$ePayment = $this->addPaymentReceived($eInvoice, $noted, 20.00, $eCashflow);
					$ePaymentExported = $this->getExportedPayment($ePayment['id'], $label);

					if($ePaymentExported->empty()) {
						return;
					}

					$this->assertEquals($gap, $ePaymentExported['accountingGap'], $label.' : écart annoncé');
					$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : écart annoncé par la banque');
					$this->assertBalanced($ePaymentExported['operations'], $accountingMode, 20.00, $label);
					$this->assertImportedAsExported($ePaymentExported, $label);
					$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : une fois importé, il reste annoncé');

					if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
						$this->assertEquals(95.58, \bank\CashflowLib::getById($eCashflow['id'])->getRecordedAmount(), $label.' : la banque compte l\'opération une fois');
					}

				});

			}

		}

	}

	/**
	 * Un achat noté 20,00 sur un prélèvement plus gros, dont le reste est déjà affecté à la main : comme pour une vente,
	 * ce reste n'est pas un écart.
	 */
	public function testRemainderOfAPurchaseAllocatedByHandIsNotWrittenAgain(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		foreach(['reste sous le seuil' => 20.20, 'reste au-delà du seuil' => 60.00] as $case => $paid) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($case, $paid) {

				$label = $case.' ('.$tenue.')';

				$ePayment = $this->addPaymentMade($this->createInvoicingDue($hasVat), 20.00, $paid);

				$this->allocateByHand($ePayment['cashflow'], round($paid - 20.00, 2));

				$ePaymentExported = $this->getExportedPayment($ePayment['id'], $label, 'invoicing', \invoicing\Invoicing::IN);

				if($ePaymentExported->empty()) {
					return;
				}

				$this->assertEquals(0.0, $ePaymentExported['accountingGap'], $label.' : aucun écart annoncé');
				$this->assertEquals(0.0, $this->getGapOnBankScreen($ePayment), $label.' : aucun écart annoncé par la banque');
				$this->assertBalanced($ePaymentExported['operations'], $accountingMode, -20.00, $label);
				$this->assertImportedAsExported($ePaymentExported, $label, 'invoicing', \invoicing\Invoicing::IN);

			});

		}

	}

	/**
	 * Une pièce liée enregistre déjà le virement, en entier ou en partie (reprise d'un FEC, lien fait à la main) : le
	 * règlement ne s'importe plus à côté d'elle, et la banque garde le montant de la pièce. Ce qu'elle prend sur le règlement
	 * n'est pas un écart : seul l'est ce que le règlement a de plus que le virement.
	 */
	public function testLinkedEntryIsNotAGap(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$transfers = [
			'règlement sous le seuil' => [2.00, 2.00, 2.00, 0.00, 2.00, FALSE],
			'règlement au-delà du seuil' => [20.00, 20.00, 20.00, 0.00, 20.00, FALSE],
			'virement plus gros que le règlement' => [20.00, 25.00, 25.00, 0.00, 25.00, FALSE],
			// La vente et sa TVA manqueraient en silence : à vérifier dans toutes les tenues
			'virement en partie enregistré' => [20.00, 25.00, 10.00, 0.00, 10.00, TRUE],
			'règlement plus gros que le virement' => [20.00, 19.50, 19.50, 0.50, 19.50, FALSE],
		];

		foreach(['règlement unique' => NULL, 'second règlement' => 50.00] as $document => $first) {

			foreach($transfers as $transfer => [$noted, $received, $linked, $gap, $bank, $isToCheck]) {

				$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($document, $first, $transfer, $noted, $received, $linked, $gap, $bank, $isToCheck) {

					$label = $document.', '.$transfer.' ('.$tenue.')';
					$items = $hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT;

					$eInvoice = ($first === NULL) ? $this->createInvoiceUnpaid($items) : $this->createInvoiceReconciled($items, $first)[0];
					$ePayment = $this->addPaymentReceived($eInvoice, $noted, $received);

					$this->linkEntry($ePayment['cashflow'], $linked);

					$this->assertEquals($linked, \bank\CashflowLib::getById($ePayment['cashflow']['id'])->getRecordedAmount(), $label.' : ce que la pièce liée enregistre du virement');

					$this->assertEnteredByLinkedEntry($ePayment, $gap, $bank, $isAccrual or $isToCheck, $label);

				});

			}

		}

	}

	/**
	 * Un achat dont une pièce liée enregistre déjà le prélèvement : comme pour une vente, il ne s'importe plus, et ce
	 * qu'elle prend n'est pas un écart.
	 */
	public function testLinkedEntryOfAPurchaseIsNotAGap(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$transfers = [
			'prélèvement égal au règlement' => [20.00, 0.00, -20.00],
			'prélèvement plus gros que le règlement' => [25.00, 0.00, -25.00],
			'prélèvement plus petit que le règlement' => [19.50, -0.50, -19.50],
		];

		foreach($transfers as $transfer => [$paid, $gap, $bank]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($transfer, $paid, $gap, $bank) {

				$label = $transfer.' ('.$tenue.')';

				$ePayment = $this->addPaymentMade($this->createInvoicingDue($hasVat), 20.00, $paid);

				$this->linkEntry($ePayment['cashflow'], $paid);

				$this->assertEquals($bank, \bank\CashflowLib::getById($ePayment['cashflow']['id'])->getRecordedAmount(), $label.' : la pièce liée enregistre tout le prélèvement');

				$this->assertEnteredByLinkedEntry($ePayment, $gap, $bank, $isAccrual, $label, 'invoicing', \invoicing\Invoicing::IN);

			});

		}

	}

	/** Un ancien rapprochement peut porter un montant plus gros que son virement : l'écart se compte sur ce que la banque a reçu. */
	public function testReconciliationAboveTheTransferKeepsTheGap(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) {

			$ePayment = $this->addPaymentReceived($this->createInvoiceUnpaid([[29.37, $hasVat ? 20.0 : 0.0]]), 29.37, 29.30);

			// Pas de build() : le panneau refuse aujourd'hui un montant rapproché plus gros que l'opération
			\bank\Reconciliation::model()
				->whereCashflow($ePayment['cashflow'])
				->update(['amount' => 29.37]);

			$ePaymentExported = $this->getExportedPayment($ePayment['id'], $tenue);

			if($ePaymentExported->empty()) {
				return;
			}

			$this->assertEquals(0.07, $ePaymentExported['accountingGap'], $tenue.' : écart annoncé');
			$this->assertEquals(0.07, $this->getGapOnBankScreen($ePayment), $tenue.' : écart annoncé par la banque');
			$this->assertBalanced($ePaymentExported['operations'], $accountingMode, 29.30, $tenue);
			$this->assertImportedAsExported($ePaymentExported, $tenue);

		});

	}

	/**
	 * Le trop-perçu dont l'issue est choisie s'écrit avec les produits de la pièce, et le virement arrivé avec 0,20 de
	 * moins ou de plus que le règlement noté garde son propre écart.
	 */
	public function testChosenOverpaymentKeepsTheBankGap(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$gaps = [
			[121.80, 0.20, \account\AccountSetting::CHARGES_OTHER_CLASS],
			[122.20, -0.20, \account\AccountSetting::PRODUCT_OTHER_CLASS],
		];

		foreach($gaps as [$received, $gap, $class]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($received, $gap, $class) {

				$label = 'reçu '.$received.' ('.$tenue.')';

				$eInvoice = $this->createInvoiceUnpaid($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT);
				$ePayment = $this->addPaymentReceived($eInvoice, 122.00, $received);

				// Pas de build() : la facture générée est l'état où l'issue se choisit, et `InvoiceLib` produirait son PDF
				\selling\Invoice::model()->update($eInvoice, ['status' => \selling\Invoice::GENERATED]);

				\payment\OverpaidLib::update(\selling\InvoiceLib::getById($eInvoice['id']), \selling\Sale::TIP);

				$this->assertEquals(\selling\Sale::TIP, \selling\InvoiceLib::getById($eInvoice['id'])['overpaidAllocation'], $label.' : le pourboire est choisi');

				$ePaymentExported = $this->getExportedPayment($ePayment['id'], $label);

				if($ePaymentExported->empty()) {
					return;
				}

				$this->assertEquals($gap, $ePaymentExported['accountingGap'], $label.' : l\'écart du virement est annoncé');
				$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : l\'écart du virement est annoncé par la banque');
				$this->assertEquals($gap, $this->sumFromClass($this->aggregateFec($ePaymentExported['operations']), $class), $label.' : l\'écart du virement est écrit');
				$this->assertBalanced($ePaymentExported['operations'], $accountingMode, $received, $label);
				$this->assertImportedAsExported($ePaymentExported, $label);

			});

		}

	}

	/**
	 * À l'engagement, l'écart d'un règlement avec son virement ne solde rien de la facture : l'écran dit encore ce qui reste
	 * dû. L'écart d'un règlement unique avec sa facture la solde, et rien n'est plus dû.
	 */
	public function testRemainingStaysDueBesideTheBankGap(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::ACCRUAL);

		$eInvoiceDue = $this->createInvoiceReconciled(self::ITEMS_VAT, 50.00)[0];

		foreach([
			'second règlement, facture encore due' => [$this->addPaymentReceived($eInvoiceDue, 20.00, 19.80), 0.20, 50.00],
			'règlement unique, facture encore due' => [$this->addPaymentReceived($this->createInvoiceUnpaid(self::ITEMS_VAT), 20.00, 19.80), 0.20, 100.00],
			'règlement unique, facture soldée par l\'écart' => [$this->createInvoiceReconciled(self::ITEMS_VAT, 118.00)[1], 2.00, 0.00],
		] as $label => [$ePayment, $gap, $remaining]) {

			$ePayment = $this->getExportedPayment($ePayment['id'], $label);

			if($ePayment->empty()) {
				continue;
			}

			$this->assertEquals($gap, $ePayment['accountingGap'], $label.' : écart annoncé');
			$this->assertEquals($remaining, $ePayment['remaining'], $label.' : reste dû');

		}

	}

	/**
	 * Le livre des recettes se reconnait à l'exercice de l'écriture, celui de la banque pour un virement : noté cette année au
	 * livre et reçu l'année suivante en trésorerie, il s'écrit en trésorerie, avec l'écart en attente. Dans l'autre sens il
	 * s'écrit au livre, sans l'écart au-delà du seuil. La somme d'un virement est encaissée le jour où elle est inscrite au
	 * compte (BOI-TVA-BASE-20-20, § 50), pas le jour où elle est notée.
	 */
	public function testThresholdFollowsTheYearOfTheEntry(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$dateNext = date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 5 days'));

		$this->applyRegime($eFinancialYear, \financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::CASH);

		$eFinancialYear = \financialYear\FinancialYearLib::getById($eFinancialYear['id']);
		$eFinancialYearNext = \financialYear\FinancialYearLib::getFinancialYearForDate($dateNext, new \Collection());

		if($eFinancialYearNext->empty()) {

			$this->setAdminOnline();

			$eFinancialYearNext = new \financialYear\FinancialYear([
				'startDate' => date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 day')),
				'endDate' => date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 year')),
				'status' => \financialYear\FinancialYear::OPEN,
				'createdBy' => \user\ConnectionLib::getOnline(),
			] + $eFinancialYear->extracts(['taxSystem', 'plan', 'legalCategory']));

			// Pas de build() : il contrôlerait la suite des exercices et les réglages repris du précédent, que le décor recopie
			\financialYear\FinancialYear::model()->insert($eFinancialYearNext);

		}

		foreach([
			'noté au livre des recettes, reçu en trésorerie' => [\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::ACCOUNTING, -75.58],
			'noté en trésorerie, reçu au livre des recettes' => [\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS, 0.00],
		] as $label => [$accountingMode, $accountingModeNext, $gap]) {

			foreach([[$eFinancialYear, $accountingMode], [$eFinancialYearNext, $accountingModeNext]] as [$eFinancialYearTenue, $mode]) {
				// Pas de build() : la tenue d'un exercice en cours ne se change pas par le produit
				\financialYear\FinancialYear::model()
					->whereId($eFinancialYearTenue['id'])
					->update(['accountingMode' => $mode, 'accountingType' => \financialYear\FinancialYear::CASH]);
			}

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$eInvoice = $this->createInvoiceReconciled(self::ITEMS_VAT, 100.00)[0];
			$ePayment = $this->addPaymentReceived($eInvoice, 20.00, 95.58);

			// Pas de build() : la date d'une opération vient du relevé, aucun formulaire ne la change
			\bank\Cashflow::model()
				->whereId($ePayment['cashflow']['id'])
				->update(['date' => $dateNext]);

			$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : écart annoncé');

		}

	}

	/**
	 * L'écran de la banque annonce l'écart d'un règlement à importer, et le même une fois importé. Une écriture passée sans la
	 * ligne d'écart n'en montre aucun.
	 */
	public function testBankScreenReadsTheImportedEntry(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		foreach(['facture soldée' => 100.00, 'facture encore due' => 50.00, 'règlement unique' => NULL] as $document => $first) {

			foreach([[19.80, 0.20], [20.20, -0.20]] as [$received, $gap]) {

				$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($document, $first, $received, $gap) {

					$label = $document.', reçu '.$received.' ('.$tenue.')';
					$items = $hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT;

					$eInvoice = ($first === NULL) ? $this->createInvoiceUnpaid([[20.00, $hasVat ? 20.0 : 0.0]]) : $this->createInvoiceReconciled($items, $first)[0];
					$ePayment = $this->addPaymentReceived($eInvoice, 20.00, $received);

					$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : avant l\'import, l\'écart que l\'import écrira');

					$this->importMonths();

					$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

					$this->assertDiffer(NULL, $hash, $label.' : le règlement est importé');

					if($hash === NULL) {
						return;
					}

					$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : importé avec son écart, il reste annoncé');

					$this->removeGapFromEntry($hash, $gap);

					$this->assertEquals(0.0, $this->getGapOnBankScreen($ePayment), $label.' : importé sans son écart, rien n\'est annoncé');

				});

			}

		}

	}

	/** L'écran lit de la même façon l'écriture d'un achat, dont la banque est au crédit. */
	public function testBankScreenReadsTheImportedPurchase(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		foreach([[19.80, -0.20], [20.20, 0.20]] as [$paid, $gap]) {

			$this->eachTenue(function(bool $isAccrual, string $accountingMode, bool $hasVat, string $tenue) use($paid, $gap) {

				$label = 'sorti '.$paid.' ('.$tenue.')';

				$ePayment = $this->addPaymentMade($this->createInvoicingDue($hasVat), 20.00, $paid);

				$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : avant l\'import, l\'écart que l\'import écrira');

				$this->importMonths('invoicing', \invoicing\Invoicing::IN);

				$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

				$this->assertDiffer(NULL, $hash, $label.' : le règlement est importé');

				if($hash === NULL) {
					return;
				}

				$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : importé avec son écart, il reste annoncé');

				$this->removeGapFromEntry($hash, $gap);

				$this->assertEquals(0.0, $this->getGapOnBankScreen($ePayment), $label.' : importé sans son écart, rien n\'est annoncé');

			});

		}

	}

	/** L'écart au-delà du seuil, que la trésorerie met en attente, reste annoncé une fois importé. */
	public function testBankScreenReadsTheGapInWaitingAccount(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::CASH);

		$cases = [
			'facture soldée' => [fn() => $this->addPaymentReceived($this->createInvoiceReconciled(self::ITEMS_VAT, 100.00)[0], 20.00, 95.58), -75.58, 'invoice', \invoicing\Invoicing::OUT],
			'facture encore due' => [fn() => $this->addPaymentReceived($this->createInvoiceReconciled(self::ITEMS_VAT, 50.00)[0], 20.00, 95.58), -75.58, 'invoice', \invoicing\Invoicing::OUT],
			'achat encore dû' => [fn() => $this->addPaymentMade($this->createInvoicingDue(TRUE), 20.00, 95.58), 75.58, 'invoicing', \invoicing\Invoicing::IN],
		];

		foreach($cases as $case => [$getPayment, $gap, $type, $direction]) {

			$ePayment = $getPayment();

			$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $case.' : avant l\'import');

			$this->importMonths($type, $direction);

			$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

			$this->assertDiffer(NULL, $hash, $case.' : le règlement est importé');

			if($hash !== NULL) {
				$this->assertEquals($gap, $this->sumFromClass($this->aggregateOperations($hash), (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS), $case.' : l\'écart est au 471');
				$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $case.' : une fois importé');
			}

		}

	}

	/** Le trop-perçu d'une facture déjà en attente au 471 n'est pas l'écart du règlement avec son virement. */
	public function testOverpaymentInEntryIsNotTheBankGap(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::CASH);

		$eInvoice = $this->createInvoiceReconciled(self::ITEMS_VAT, 100.00)[0];
		$ePayment = $this->addPaymentReceived($eInvoice, 25.00, 24.80);

		$this->importMonths();

		$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

		$this->assertDiffer(NULL, $hash, 'le règlement est importé');

		if($hash === NULL) {
			return;
		}

		$this->assertTrue($this->sumFromClass($this->aggregateOperations($hash), (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS) < 0.0, 'l\'écriture porte une part du trop-perçu au 471');
		$this->assertEquals(0.20, $this->getGapOnBankScreen($ePayment), 'l\'écart avec le virement est annoncé');

		$this->removeGapFromEntry($hash, 0.20);

		$this->assertEquals(0.0, $this->getGapOnBankScreen($ePayment), 'sans la ligne d\'écart, le trop-perçu au 471 n\'est pas annoncé comme un écart');

	}

	/** Au livre des recettes, le trop-perçu écrit en produit n'est pas non plus l'écart du règlement avec son virement. */
	public function testOverpaymentInCashReceiptsIsNotTheBankGap(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::CASH_RECEIPTS, FALSE);

		$ePayment = $this->addPaymentReceived($this->createInvoiceUnpaid(self::ITEMS_NO_VAT), 122.00, 122.20);

		$this->importMonths();

		$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

		$this->assertDiffer(NULL, $hash, 'le règlement est importé');

		if($hash === NULL) {
			return;
		}

		$this->removeGapFromEntry($hash, -0.20);

		$this->assertEquals(-2.00, $this->sumFromClass($this->aggregateOperations($hash), \account\AccountSetting::PRODUCT_OTHER_CLASS), 'le trop-perçu reste seul au 758');
		$this->assertEquals(0.0, $this->getGapOnBankScreen($ePayment), 'le trop-perçu au 758 n\'est pas annoncé comme un écart');

	}

	/**
	 * L'écriture que l'import passait avant d'écrire l'écart d'un règlement avec son virement : ni ligne d'écart, ni
	 * redressement de la banque. Plus aucun geste du produit ne la passe, elle se pose donc en base.
	 */
	private function removeGapFromEntry(string $hash, float $gap): void {

		$cOperationGap = \journal\Operation::model()
			->select(['id', 'amount'])
			->whereHash($hash)
			->whereAccountLabel('LIKE', (($gap > 0.0) ? \account\AccountSetting::CHARGES_OTHER_CLASS : \account\AccountSetting::PRODUCT_OTHER_CLASS).'%')
			->getCollection();

		$this->assertEquals(1, $cOperationGap->count(), 'une seule ligne d\'écart à retirer');

		// Le livre des recettes écrit un trop-perçu et un écart de même sens sur une seule ligne, qui garde le trop-perçu
		$overpaid = round($cOperationGap->sum('amount') - abs($gap), 2);

		if($overpaid !== 0.0) {

			\journal\Operation::model()
				->whereId('IN', $cOperationGap->getIds())
				->update(['amount' => $overpaid]);

			$cOperationGap = new \Collection();

		}

		$cOperationBank = \journal\Operation::model()
			->select(['id', 'amount', 'type'])
			->whereHash($hash)
			->whereAccountLabel('LIKE', \account\AccountSetting::BANK_ACCOUNT_CLASS.'%')
			->getCollection();

		foreach($cOperationBank as $eOperationBank) {

			$amount = round((($eOperationBank['type'] === \journal\Operation::DEBIT) ? 1 : -1) * $eOperationBank['amount'] + $gap, 2);

			// Au livre des recettes, la seule ligne de banque est le redressement
			if($amount === 0.0) {
				$cOperationGap[] = $eOperationBank;
			} else {
				\journal\Operation::model()
					->whereId($eOperationBank['id'])
					->update(['amount' => abs($amount)]);
			}

		}

		\journal\OperationCashflow::model()
			->whereOperation('IN', $cOperationGap)
			->delete();

		\journal\Operation::model()
			->whereId('IN', $cOperationGap->getIds())
			->delete();

	}

	/** Une facture datée du premier jour de l'exercice, sans règlement. */
	private function createInvoiceUnpaid(array $items): \selling\Invoice {

		$eInvoice = $this->createInvoice($this->createSaleWithItems($items, withPayment: FALSE));

		// Pas de build() : une facture générée ne change plus de date par le produit
		\selling\Invoice::model()->update($eInvoice, ['date' => $this->getFinancialYear()['startDate']]);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** Le reste de l'opération bancaire affecté à la main au compte de vente, comme le panneau l'enregistre. */
	private function allocateByHand(\bank\Cashflow $eCashflow, float $amount): void {

		$this->setAdminOnline();

		$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);
		$isIn = ($eCashflow['amount'] > 0.0);
		$accountNumber = $isIn ? self::ACCOUNT_SALE : self::ACCOUNT_PURCHASE;
		$input = [
			'financialYear' => $this->getFinancialYear()['id'],
			'cashflow' => $eCashflow['id'],
			'paymentMethod' => $this->getMethodTransfer()['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [$eCashflow['date']],
			'accountNumber' => [$accountNumber],
			'accountLabel' => [\account\AccountLabelLib::pad($accountNumber)],
			'description' => ['Reste affecté à la main'],
			'document' => ['RESTE-'.uniqid()],
			'thirdParty' => [''],
			'type' => [$isIn ? \journal\Operation::CREDIT : \journal\Operation::DEBIT],
			'amount' => [$amount],
			'vatRate' => ['0'],
			'vatValue' => ['0'],
			// Une vente sans taux se saisit avec une règle sans TVA : « Avec TVA » est refusé (`Operation::vatRate.missing`)
			'vatRule' => [$isIn ? \journal\Operation::VAT_0 : \journal\Operation::VAT_STD_DEDUCTIBLE],
		];

		\bank\CashflowLib::allocate(\structure\Structure::getConnected(), $eCashflow, \financialYear\FinancialYearLib::getById($this->getFinancialYear()['id']), $input, FALSE, $input);

	}

	/**
	 * Un règlement noté d'un montant, rapproché d'un virement du jour d'un autre montant, comme le panneau l'enregistre.
	 * Un remboursement se donne en négatif, noté comme rendu. Une opération passée est prise à la place du virement du jour,
	 * et le montant reçu est alors ce qui y reste.
	 */
	private function addPaymentReceived(\selling\Sale|\selling\Invoice $eDocument, float $noted, float $received, \bank\Cashflow $eCashflow = new \bank\Cashflow()): \payment\Payment {

		$isSale = ($eDocument instanceof \selling\Sale);
		$getDocument = fn() => $isSale ? \selling\SaleLib::getById($eDocument['id']) : \selling\InvoiceLib::getById($eDocument['id']);

		$ePayment = $this->createPayment($getDocument(), $noted, $this->getMethodTransfer());

		// Le document entier : `ReconciliationLib::create()` le fait recalculer (`FecFixtureTest::reconcileInvoicePayment()`)
		$selection = \payment\Payment::getSelection() + ($isSale ? ['sale' => \selling\Sale::getSelection()] : ['invoice' => \selling\Invoice::getSelection()]);

		if($eCashflow->empty()) {
			$eCashflow = $this->createCashflowOnBankAccount(($received < 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $received, 'Virement du décor FEC');
		}

		$eReconciliation = new \bank\Reconciliation([
			'cashflow' => $eCashflow,
			'source' => $isSale ? \bank\Reconciliation::SALE : \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($getDocument(), $selection)->find(fn($e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			($isSale ? 'sale' : 'invoice') => $getDocument(),
			'amount' => ($noted < 0.0) ? max($noted, $received) : min($noted, $received),
		]);

		\bank\ReconciliationLib::create($eReconciliation);

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	private function createInvoicingDue(bool $hasVat): \invoicing\Invoicing {
		return $this->createInvoicingIn(120.00, $hasVat ? 20.0 : 0.0, ['date' => $this->getFinancialYear()['startDate']]);
	}

	private function addPaymentMade(\invoicing\Invoicing $eInvoicing, float $noted, float $paid): \payment\Payment {

		$ePayment = $this->createPaymentOnInvoicing($eInvoicing, $noted, new \bank\Cashflow());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, $paid, 'Prélèvement du décor FEC'),
			'source' => \bank\Reconciliation::INVOICING,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoicing, \payment\Payment::getSelection() + ['invoicing' => \invoicing\Invoicing::getSelection()])->find(fn($e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoicing' => \invoicing\InvoicingLib::getById($eInvoicing['id']),
			'amount' => -min($noted, $paid),
		]));

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	/**
	 * Un virement de 95,58 dont 75,58 sont affectés à la main et 20,00 à rapprocher. L'affectation à la main prend tout le
	 * reste d'une opération : cet état vient d'un règlement de 20,00 dont l'écriture puis le rapprochement sont retirés.
	 */
	private function createCashflowAllocatedInPart(bool $hasVat): \bank\Cashflow {

		$eInvoice = $this->createInvoiceReconciled($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, 100.00)[0];
		$ePayment = $this->addPaymentReceived($eInvoice, 20.00, 95.58);

		$this->allocateByHand($ePayment['cashflow'], 75.58);
		$this->importMonths();

		\journal\OperationLib::deleteByHash(\payment\PaymentLib::getById($ePayment['id'])['accountingHash']);

		\bank\ReconciliationLib::delete(\bank\CashflowLib::getById($ePayment['cashflow']['id'])['cReconciliation']->first());

		return \bank\CashflowLib::getById($ePayment['cashflow']['id']);

	}

	/** Comme `\bank\FecAttachLib` : la pièce porte déjà sa ligne de banque, le lien n'en écrit aucune. */
	private function linkEntry(\bank\Cashflow $eCashflow, float $amount): void {

		$this->setAdminOnline();

		$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT);

		[$debit, $credit] = ($eCashflow['amount'] > 0.0) ?
			[\account\AccountSetting::BANK_ACCOUNT_CLASS, self::ACCOUNT_SALE] :
			[self::ACCOUNT_PURCHASE, \account\AccountSetting::BANK_ACCOUNT_CLASS];

		foreach([[$debit, \journal\Operation::DEBIT], [$credit, \journal\Operation::CREDIT]] as [$class, $type]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $this->getFinancialYear()['id'],
				'date' => $eCashflow['date'],
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'hash' => $hash,
				'description' => 'Pièce reprise du cabinet',
				'type' => $type,
				'amount' => $amount,
			]);

		}

		\bank\CashflowLib::attach($eCashflow, \journal\OperationLib::getByHash($hash), new \thirdParty\ThirdParty(), createBankOperation: FALSE);

	}

	/**
	 * Une pièce liée tient lieu de l'écriture du règlement : rien ne s'importe, la banque reste au montant `$bank`, et le
	 * règlement garde son écart. Il est à vérifier, ou sorti de l'écran d'import.
	 */
	private function assertEnteredByLinkedEntry(\payment\Payment $ePayment, float $gap, float $bank, bool $isToCheck, string $label, string $type = 'invoice', string $direction = \invoicing\Invoicing::OUT): void {

		$this->assertEquals($gap, $this->getGapOfPayment($ePayment), $label.' : écart du règlement');
		$this->assertEquals($gap, $this->getGapOnBankScreen($ePayment), $label.' : écart annoncé par la banque');

		$ePaymentShown = ResumeLib::getPayments($this->getStructureAccounting(), $type, \Clock::date(), \Clock::date(), $direction)
			->find(fn($e) => $e->is($ePayment), limit: 1, default: new \payment\Payment());

		$this->assertEquals($isToCheck, $ePaymentShown->notEmpty() and $ePaymentShown['entryCheck'] !== NULL, $label.' : le règlement est à vérifier');
		$this->assertEquals($isToCheck, $ePaymentShown->notEmpty(), $label.' : le règlement est à l\'écran d\'import');

		$this->importMonths($type, $direction);

		$this->assertEquals(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], $label.' : le règlement n\'est pas importé');
		$this->assertEquals($bank, \bank\CashflowLib::getById($ePayment['cashflow']['id'])->getRecordedAmount(), $label.' : la banque compte l\'opération une fois');

	}

	/** L'écart lu sur le règlement lui-même, que l'écran d'import le montre ou non. */
	private function getGapOfPayment(\payment\Payment $ePayment): float {

		$cPayment = \payment\Payment::model()
			->select(ResumeLib::getPaymentSelection())
			->whereId($ePayment)
			->getCollection();

		\proof\CashflowLib::fillCommission($cPayment->getColumnCollection('cashflow'));
		FecPaymentLib::fillEntryDate($cPayment, \financialYear\FinancialYearLib::getAll());

		$ePayment = $cPayment->first();
		$eElement = $ePayment->getElement();
		$eElement['cPayment'] = \payment\PaymentTransactionLib::getAll($eElement);

		return $ePayment->getAccountingGap();

	}

	private function getGapOnBankScreen(\payment\Payment $ePayment): float {

		$eCashflow = \bank\Cashflow::model()
			->select(\bank\Cashflow::getSelection())
			->whereId(\payment\PaymentLib::getById($ePayment['id'])['cashflow']['id'])
			->get();

		\bank\CashflowLib::attachAccountingGap(new \Collection([$eCashflow]));

		return $eCashflow['accountingGap'];

	}

	/** L'import réel d'un règlement, comparé à ce que l'export en montrait : mêmes comptes, mêmes montants. */
	private function assertImportedAsExported(\payment\Payment $ePayment, string $label, string $type = 'invoice', string $direction = \invoicing\Invoicing::OUT): void {

		$exported = $this->aggregateFec($ePayment['operations']);
		ksort($exported, SORT_STRING);

		$this->importMonths($type, $direction);

		$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

		$this->assertDiffer(NULL, $hash, $label.' : le règlement est importé');

		if($hash !== NULL) {
			$this->assertEquals($exported, $this->aggregateOperations($hash), $label.' : l\'import écrit les comptes et les montants de l\'export');
		}

	}

	/** L'export écrit ce que l'import écrit : le trop-perçu logé en trésorerie, la même pièce à l'engagement. */
	public function testExportWritesTheSamePiece(): void {

		if($this->requireFinancialYear() === FALSE or $this->requireThreshold(3.00) === FALSE) {
			return;
		}

		$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		foreach([
			'trop-perçu sous le seuil' => [122.00, -2.00, \account\AccountSetting::PRODUCT_OTHER_CLASS],
			'trop-perçu au-delà du seuil' => [130.00, -10.00, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS],
		] as $case => [$paid, $gap, $account]) {

			[$eInvoice, ] = $this->createInvoiceReconciled(self::ITEMS_VAT, $paid);

			$fec = $this->generateInvoice($eInvoice, settleOverpayment: TRUE);
			$aggregated = $this->aggregateFec($fec);

			$this->assertEquals($gap, $this->sumFromClass($aggregated, $account), $case.' : l\'export loge le trop-perçu en '.$account);
			$this->assertEquals($paid, $this->sumFromClass($aggregated, \account\AccountSetting::BANK_ACCOUNT_CLASS), $case.' : la banque au débit du réglé');
			$this->assertBalanced($fec, \financialYear\FinancialYear::ACCOUNTING, $paid, $case.' : export');

			$totals = $this->totals($this->generateInvoice($eInvoice));
			$this->assertEquals(-$gap, round($totals['debit'] - $totals['credit'], 2), $case.' : sans la ligne, la pièce serait déséquilibrée du trop-perçu');

		}

		$this->setAccountingType(\financialYear\FinancialYear::ACCRUAL);

		foreach([118.00, 122.00, 60.00, 130.00] as $paid) {

			$label = 'engagement, réglé '.$paid;

			[$eInvoice, $ePayment] = $this->createInvoiceReconciled(self::ITEMS_VAT, $paid);

			$exported = array_values(array_filter($this->generateInvoice($eInvoice), fn($line) => $line[FecLib::EXTRA_FEC_COLUMN_ELEMENT_ID] === $ePayment['id']));
			$ePaymentImported = $this->getExportedPayment($ePayment['id'], $label);

			if($ePaymentImported->empty()) {
				continue;
			}

			$this->assertTrue(count($exported) > 0, $label.' : l\'export écrit la pièce du règlement');
			$this->assertEquals($this->summarize($ePaymentImported['operations']), $this->summarize($exported), $label.' : l\'export et l\'import écrivent la même pièce');

		}

	}

	/**
	 * Les tenues qu'un règlement peut rencontrer : les quatre régimes, où la comptabilité complète est
	 * à l'engagement, puis la comptabilité complète en trésorerie, seule à écrire un compte d'attente.
	 */
	private function eachTenue(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario) {

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$isAccrual = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);
			$scenario($isAccrual, $accountingMode, $hasVat, ($isAccrual ? 'engagement' : 'livre des recettes').', '.($hasVat ? 'TVA' : 'sans TVA'));

		});

		$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::CASH);

		$scenario(FALSE, \financialYear\FinancialYear::ACCOUNTING, TRUE, 'comptabilité complète en trésorerie');

	}

	private function getThreshold(): float {

		return (float)\structure\Structure::getConnected()->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'];

	}

	/** Les montants du test sont posés autour du seuil de la structure hôte : un autre seuil les rendrait muets. */
	private function requireThreshold(float $threshold): bool {

		return $this->assertEquals($threshold, $this->getThreshold(), 'la structure '.static::STRUCTURE.' solde automatiquement les écarts jusqu\'à '.$threshold.' €');

	}

	/** Le règlement tel que l'import du jour le relit, parmi les règlements non importés, avec ses lignes. */
	private function getExportedPayment(int $paymentId, string $label, string $type = 'invoice', string $direction = \invoicing\Invoicing::OUT): \payment\Payment {

		$ePayment = ResumeLib::getPayments($this->getStructureAccounting(), $type, \Clock::date(), \Clock::date(), $direction)
			->find(fn($e) => $e['id'] === $paymentId, limit: 1, default: new \payment\Payment());

		if($ePayment->empty()) {
			$this->assertFail($label.' : règlement #'.$paymentId.' introuvable parmi les règlements non importés');
		}

		return $ePayment;

	}

	/**
	 * Une pièce équilibrée, sauf au livre des recettes qui n'écrit pas la contrepartie bancaire : son net
	 * vaut alors le mouvement (même lecture que bank\AccountingGapTest).
	 */
	private function assertBalanced(array $fec, string $accountingMode, float $paid, string $label): void {

		$totals = $this->totals($fec);

		if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
			$this->assertEquals($totals['debit'], $totals['credit'], $label.' : pièce équilibrée');
			return;
		}

		$outsideBank = 0.0;

		foreach($fec as $line) {
			if(\account\AccountLabelLib::isFromClass((string)$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL], \account\AccountSetting::BANK_ACCOUNT_CLASS) === FALSE) {
				$outsideBank += $line[FecLib::FEC_COLUMN_CREDIT] - $line[FecLib::FEC_COLUMN_DEBIT];
			}
		}

		$this->assertEquals($paid, round($outsideBank, 2), $label.' : le net de la pièce vaut le mouvement bancaire');

	}

	/**
	 * La pièce réduite à ce que les deux chemins doivent partager : le solde par classe de compte, l'export
	 * suffixant le tiers du numéro d'auxiliaire et numérotant ses lignes autrement.
	 */
	private function summarize(array $fec): array {

		$summary = [];

		foreach($this->aggregateFec($fec) as $accountLabel => $amount) {
			$class = substr((string)$accountLabel, 0, 3);
			$summary[$class] = round(($summary[$class] ?? 0) + $amount, 2);
		}

		ksort($summary);

		return $summary;

	}

	/** Le mois du document : le premier de l'exercice, échu par construction. */
	private function getDocumentMonth(): string {

		return substr($this->getFinancialYear()['startDate'], 0, 7).'-01';

	}

	/** Le mois du mouvement bancaire : celui du jour. */
	private function getPaymentMonth(): string {

		return substr(\Clock::date(), 0, 7).'-01';

	}

	private function import(string $from, string $type = 'invoice', string $direction = \invoicing\Invoicing::OUT): bool {

		$this->setAdminOnline();

		return ImportLib::do($this->getStructureAccounting(), $type, $from, $this->getRegister(), $direction);

	}

	/** L'import du mois du document, puis de celui du mouvement bancaire. */
	private function importMonths(string $type = 'invoice', string $direction = \invoicing\Invoicing::OUT): void {

		foreach(array_unique([$this->getDocumentMonth(), $this->getPaymentMonth()]) as $from) {
			$this->import($from, $type, $direction);
		}

	}

	private function getLetterings(array $hashes): array {

		$cOperation = \journal\Operation::model()
			->select(['id', 'lettering', 'letteredAt'])
			->whereHash('IN', $hashes)
			->whereLettering('!=', NULL)
			->getCollection();

		$letterings = [];

		foreach($cOperation as $eOperation) {
			$letterings[] = $eOperation['lettering'].'@'.$eOperation['letteredAt'];
		}

		return $letterings;

	}

	/** Les lignes de tiers de ces groupes partagent une lettre, datée du jour du mouvement qui a soldé. */
	private function assertLettered(array $hashes, string $label): void {

		$letterings = array_values($this->getLetterings($hashes));

		$this->assertEquals(2, count($letterings), $label.' : 2 lignes lettrées');
		$this->assertEquals(1, count(array_unique($letterings)), $label.' : une seule lettre : '.implode(', ', $letterings));
		$this->assertTrue(str_ends_with((string)first($letterings), '@'.\Clock::date()), $label.' : lettrées au jour du mouvement');

	}

}
?>

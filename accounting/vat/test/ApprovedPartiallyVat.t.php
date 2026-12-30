<?php
namespace vat;

/**
 * La taxe d'une facture reçue approuvée en partie n'est pas déduite avant son règlement, même une fois le paiement transmis,
 * l'encaissement déclaré ou un règlement importé (`\invoicing\InvoicingLib::getLastApprovalPartialIds()`). Celle qu'une
 * déclaration a déduite avant l'approbation reste déduite.
 *
 * Seule la trésorerie assujettie déduit avant le règlement (`DeclarationPurchaseLib::isConcerned()`).
 *
 * Lancement : dev/test package=vat file=ApprovedPartiallyVat
 */
class ApprovedPartiallyVatTest extends \invoicing\ApprovedPartiallyFixtureTest {

	/** Les lignes de l'onglet Contrôle des factures du cas, par suite de statuts : ce que la période déduit, ou laisse au règlement. */
	private function getVatByCase(array $properties): array {

		$cInvoicing = [];

		foreach(self::INCLUDED + self::EXCLUDED + self::getDeadCases() as $case => $statusCodes) {
			$cInvoicing[$case] = $this->addEvents($this->createInvoicingIn(120.00, 20.0, $properties + ['vatDueDate' => \Clock::date(), 'paymentAmount' => 0.0]), $statusCodes);
		}

		foreach(self::REFUSALS as $case => $status) {
			$cInvoicing[$case] = $this->addRefusal($this->createInvoicingIn(120.00, 20.0, $properties + ['vatDueDate' => \Clock::date(), 'paymentAmount' => 0.0]), $status);
		}

		$rows = DeclarationPurchaseLib::getForCheck($this->eStructure, $this->getFinancialYear(), new Declaration(), '2026-12-01', '2026-12-31')['rows'];

		return array_map(fn(\invoicing\Invoicing $eInvoicing) => array_values(array_map(
			fn(array $row) => (float)$row['vat'],
			array_filter($rows, fn(array $row) => $row['eInvoicing']->is($eInvoicing))
		)), $cInvoicing);

	}

	/** La taxe des lignes de la facture dans l'onglet Factures d'achat de décembre, ou de la déclaration donnée. */
	private function getVat(\invoicing\Invoicing $eInvoicing, Declaration $eDeclaration = new Declaration(), string $from = '2026-12-01', string $to = '2026-12-31'): array {

		$rows = DeclarationPurchaseLib::getForCheck($this->eStructure, $this->getFinancialYear(), $eDeclaration, $from, $to)['rows'];

		return array_values(array_map(fn(array $row) => (float)$row['vat'], array_filter($rows, fn(array $row) => $row['eInvoicing']->is($eInvoicing))));

	}

	/** La case 0702 de décembre, lue comme la déclaration ouverte la lit. */
	private function readDecember(): float {

		$context = VatLib::getContext($this->getStructureAccounting(), $this->getFinancialYear(), VatLib::getSearchForPeriod('2026-12-01', '2026-12-31'), 2);

		return (float)(Ca3_2026Lib::getCollected($context, 2)['0702'] ?? 0.0);

	}

	/** Le règlement du 05/12, rapproché d'un virement du même jour, puis le geste d'import du mois : son empreinte, ou NULL. */
	private function payAndImport(\invoicing\Invoicing $eInvoicing, float $amount): ?string {

		$this->setAdminOnline();

		$ePayment = $this->createPaymentOnInvoicing($eInvoicing, $amount, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, $amount, 'Virement fournisseur du décor', '2026-12-05'), ['paidAt' => '2026-12-05']);

		\preaccounting\ImportLib::do($this->getStructureAccounting(), 'invoicing', '2026-12-01', $this->getRegister(), \invoicing\Invoicing::IN);

		return \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

	}

	/** Un achat de 120,00 € dont 20,00 € de taxe, livré en novembre, et le brouillon de novembre qui le compte. */
	private function createDraftedPurchase(): array {

		$this->setAdminOnline();

		$eInvoicing = $this->createInvoicingIn(120.00, 20.0, ['date' => '2026-11-15', 'vatDueDate' => '2026-11-15', 'paymentAmount' => 0.0]);

		foreach(Declaration::model()->select('id')->whereFrom('2026-11-01')->whereTo('2026-11-30')->getCollection() as $eDeclarationExisting) {
			DeclarationLib::delete($eDeclarationExisting);
		}

		// Posée sans build(), comme DeclarationPurchaseEntry : la photo ne porte que la liste des factures que le dépôt trace
		$eDeclaration = new Declaration([
			'from' => '2026-11-01',
			'to' => '2026-11-30',
			'limit' => '2026-12-19',
			'status' => Declaration::DRAFT,
			'cerfa' => Declaration::CA3,
			'cerfaYear' => 2026,
			'financialYear' => $this->getFinancialYear(),
			'data' => [],
			'collectedData' => DeclarationPurchaseLib::getCollectedTaken($this->eStructure, $this->getFinancialYear(), VatLib::getSearchForPeriod('2026-11-01', '2026-11-30')),
		]);

		DeclarationLib::create($eDeclaration);

		return [$eInvoicing, $eDeclaration];

	}

	/** Le même achat, dont la déclaration de novembre, déposée, a déduit la taxe avant le règlement. */
	private function createDeclaredPurchase(): array {

		[$eInvoicing, $eDeclaration] = $this->createDraftedPurchase();

		DeclarationLib::declare($eDeclaration);

		$this->assertDecorPresent($this->getTracedVat($eInvoicing) === 20.0, 'novembre déduit les 20,00 € avant le règlement');

		return [$eInvoicing, DeclarationLib::getById($eDeclaration['id'])];

	}

	private function getTracedVat(\invoicing\Invoicing $eInvoicing): float {

		return (float)DeclarationPurchase::model()
			->whereInvoicing($eInvoicing)
			->getValue(new \Sql('SUM(vat)', 'float'));

	}

	/** Les deux tenues de la trésorerie assujettie, les seules à déduire avant le règlement. */
	private function eachCashWithVat(\Closure $callback): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {
			$this->applyRegime($this->getFinancialYear(), $accountingMode, TRUE, \financialYear\FinancialYear::CASH);
			$callback($accountingMode.' : ', $accountingMode === \financialYear\FinancialYear::ACCOUNTING);
		}

	}

	/**
	 * Un règlement de 60,00 € importé avant l'approbation partielle : l'achat n'est plus déduit avant son paiement, chaque
	 * règlement déduit sa taxe, et une approbation entière ramène la taxe du reste dû.
	 */
	public function testAfterAPaymentImported(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachCashWithVat(function(string $label): void {

			foreach([NULL, \invoicing\Invoicing::PAYMENT] as $choice) {

				$labelChoice = $label.($choice ?? 'sans choix').', ';

				foreach(self::EXCLUDED as $case => $statusCodes) {

					$eInvoicing = $this->createInvoicingIn(120.00, 20.0, ['date' => '2026-12-05', 'vatDueDate' => '2026-12-05', 'paymentAmount' => 0.0, 'vatDeductionChoice' => $choice]);

					$this->assertDecorPresent($this->payAndImport($eInvoicing, 60.00) !== NULL, 'le premier règlement importé');
					$this->assertEquals([10.0], $this->getVat($eInvoicing), $labelChoice.'sans décision, la taxe du reste dû');

					$this->addEvents($eInvoicing, $statusCodes);
					$this->assertEquals([], $this->getVat($eInvoicing), $labelChoice.$case.', rien avant le paiement');

					$before = $this->readDecember();
					$this->assertDiffer(NULL, $this->payAndImport($eInvoicing, 20.00), $labelChoice.$case.', le règlement suivant entre');
					$this->assertEquals(3.33, round($this->readDecember() - $before, 2), $labelChoice.$case.', il déduit sa taxe');
					$this->assertEquals([], $this->getVat($eInvoicing), $labelChoice.$case.', toujours rien avant le paiement');

					$this->addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_APPROVED);
					$this->assertEquals([6.67], $this->getVat($eInvoicing), $labelChoice.$case.' puis en entier, la taxe des 40,00 € encore dus');

				}

			}

		});

	}

	/**
	 * La taxe déduite par une déclaration déposée avant l'approbation partielle reste déduite, et aucun règlement ne la
	 * déduit une seconde fois, avant comme après une approbation entière.
	 */
	public function testDeclaredBeforeTheApproval(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachCashWithVat(function(string $label): void {

			foreach([TRUE, FALSE] as $isPaidBefore) {

				$labelCase = $label.($isPaidBefore ? '60 importés avant l\'approbation, ' : 'rien d\'importé avant l\'approbation, ');

				[$eInvoicing, $eDeclaration] = $this->createDeclaredPurchase();

				$before = $this->readDecember();

				if($isPaidBefore) {
					$this->assertDecorPresent($this->payAndImport($eInvoicing, 60.00) !== NULL, 'le premier règlement importé');
				}

				$this->addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_APPROVED_PARTIALLY);

				$this->assertDiffer(NULL, $this->payAndImport($eInvoicing, 20.00), $labelCase.'les 20,00 € entrent');
				$this->assertEquals(0.0, round($this->readDecember() - $before, 2), $labelCase.'aucune taxe de plus en décembre');
				$this->assertEquals([], $this->getVat($eInvoicing), $labelCase.'rien avant le paiement en décembre');
				$this->assertEquals([20.0], $this->getVat($eInvoicing, $eDeclaration, '2026-11-01', '2026-11-30'), $labelCase.'novembre garde sa taxe');

				$this->addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_APPROVED);

				$this->assertDiffer(NULL, $this->payAndImport($eInvoicing, 40.00), $labelCase.'approuvée en entier, le règlement suivant entre');
				$this->assertEquals(0.0, round($this->readDecember() - $before, 2), $labelCase.'approuvée en entier, aucune taxe de plus en décembre');
				$this->assertEquals(20.0, $this->getTracedVat($eInvoicing), $labelCase.'la taxe déduite est celle de novembre');

			}

		});

	}

	/** Les 80,00 € approuvés, payés après la déclaration : le règlement solde la taxe déclarée au 44585, sans 44585 au livre des recettes. */
	public function testPaymentSettlesTheDeclaredVat(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachCashWithVat(function(string $label, bool $isAccounting): void {

			[$eInvoicing] = $this->createDeclaredPurchase();
			$this->addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_APPROVED_PARTIALLY);

			$before = $this->readDecember();
			$hash = $this->payAndImport($eInvoicing, 80.00);

			if($this->assertDiffer(NULL, $hash, $label.'le règlement entre') === FALSE) {
				return;
			}

			$this->assertEquals(0.0, round($this->readDecember() - $before, 2), $label.'aucune taxe de plus en décembre');

			$aggregate = $this->aggregateOperations($hash);
			$this->assertEquals(66.67, $this->sumFromClass($aggregate, \account\AccountSetting::CHARGE_ACCOUNT_CLASS), $label.'la charge');

			if($isAccounting === FALSE) {
				$this->assertEquals(0.0, $this->sumFromClass($aggregate, \account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS), $label.'pas de 44585');
				return;
			}

			$this->assertEquals(13.33, $this->sumFromClass($aggregate, \account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS), $label.'44585 au débit');
			$this->assertEquals(0.0, $this->sumFromClass($aggregate, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $label.'rien au 44566');
			$this->assertEquals(-80.00, $this->sumFromClass($aggregate, \account\AccountSetting::BANK_ACCOUNT_CLASS), $label.'la banque');

			$finding = $this->aggregateOperations((string)DeclarationPurchase::model()->whereInvoicing($eInvoicing)->getValue('hash'));
			$this->assertEquals(-6.67, round($this->sumFromClass($finding, \account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS) + $this->sumFromClass($aggregate, \account\AccountSetting::VAT_BUY_UNPAID_DEDUCTED_CLASS), 2), $label.'6,67 restent au crédit du 44585');

		});

	}

	/** L'achat est retenu tant qu'aucune déclaration déposée n'a déduit sa taxe, et de nouveau quand elle est supprimée. */
	public function testOnlyADepositedDeclarationFrees(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachCashWithVat(function(string $label, bool $isAccounting): void {

			[$eInvoicing, $eDeclaration] = $this->createDraftedPurchase();
			$this->addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_APPROVED_PARTIALLY);

			$this->assertApprovedPartially(TRUE, $eInvoicing, $label.'comptée par un brouillon');

			// L'envoi trace les factures avant la réponse de l'administration
			DeclarationPurchaseLib::attachDeclaration($eDeclaration);
			$this->assertDecorPresent($this->getTracedVat($eInvoicing) === 20.0, 'la taxe tracée par l\'envoi');
			$this->assertApprovedPartially(TRUE, $eInvoicing, $label.'tracée, pas encore déposée');

			DeclarationLib::declare($eDeclaration);
			$this->assertApprovedPartially(FALSE, $eInvoicing, $label.'déclaration déposée');

			// Seul le livre des recettes rouvre une déclaration déposée
			if($isAccounting === FALSE) {
				DeclarationLib::reopen($eDeclaration);
				$this->assertDecorPresent(DeclarationLib::getById($eDeclaration['id'])['declaredAt'] === NULL, 'la déclaration rouverte');
				$this->assertApprovedPartially(FALSE, $eInvoicing, $label.'déposée puis rouverte');
			}

			DeclarationLib::delete($eDeclaration);
			$this->assertApprovedPartially(TRUE, $eInvoicing, $label.'déclaration supprimée');

		});

	}

	/**
	 * L'avoir de la part contestée réduit la taxe déjà déclarée : l'achat approuvé en partie n'est plus pris, mais l'avoir
	 * qui le cite le retrouve par sa trace.
	 */
	public function testCreditNoteOnADeclaredPurchase(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachCashWithVat(function(string $label): void {

			[$eInvoicing] = $this->createDeclaredPurchase();
			$this->addEvent($eInvoicing, \invoicing\InvoicingSetting::STATUS_APPROVED_PARTIALLY);

			$eInvoicingCreditNote = $this->createInvoicingIn(36.00, 20.0, [
				'type' => 381,
				'date' => '2026-12-05',
				'vatDueDate' => '2026-12-05',
				'paymentAmount' => 0.0,
				'raw' => ['preceding_invoice_references' => [['reference' => $eInvoicing['number']]]],
			]);

			$this->assertEquals([-6.0], $this->getVat($eInvoicingCreditNote), $label.'l\'avoir retire sa taxe en décembre');

		});

	}

	private function getExpected(bool $isConcerned): array {

		return array_fill_keys(array_keys(self::INCLUDED), $isConcerned ? [20.0] : []) + array_fill_keys(array_keys(self::EXCLUDED + self::getDeadCases() + self::REFUSALS), []);

	}

	public function testAcrossRegimes(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$accountingTypes = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => [\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL],
				\financialYear\FinancialYear::CASH_RECEIPTS => [\financialYear\FinancialYear::CASH],
			};

			foreach($accountingTypes as $accountingType) {

				$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, $accountingType);

				$label = $accountingMode.' / '.$accountingType.' / '.($hasVat ? 'TVA' : 'sans TVA').' : ';
				$expected = $this->getExpected($hasVat and $accountingType === \financialYear\FinancialYear::CASH);

				$this->assertEquals($expected, $this->getVatByCase([]), $label.'la taxe déduite sur la période');
				$this->assertEquals($expected, $this->getVatByCase(['vatDeductionChoice' => \invoicing\Invoicing::PAYMENT]), $label.'la taxe laissée au règlement');

			}

		});

	}

}
?>

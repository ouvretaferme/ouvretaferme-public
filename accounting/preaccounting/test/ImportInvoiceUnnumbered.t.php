<?php
namespace preaccounting;

/**
 * Une facture confirmée n'a ni numéro ni document tant que la passe de génération ne l'a pas prise
 * (`selling\InvoiceLib::associateDocument()`, seul endroit qui les pose). Un avoir d'abonnement y reste
 * plus longtemps, le temps que la facture qu'il corrige soit numérotée (`selling\InvoiceLib::isWaitingCorrected()`).
 *
 * L'import la laisse de côté avec sa raison, et ses règlements avec elle, dans les quatre régimes, au lieu
 * d'écrire une pièce sans numéro ou de faire tomber le mois entier sur le libellé vide qu'elle donnerait.
 * Une fois numérotée, elle entre avec ses règlements au prochain import.
 *
 * Lancement : dev/test package=preaccounting file=ImportInvoiceUnnumbered
 */
class ImportInvoiceUnnumberedTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private const ITEMS_VAT = [[120.00, 20.0]];
	private const ITEMS_NO_VAT = [[120.00, 0.0]];

	public function testUnnumberedInvoiceWaitsForItsNumber(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');
			$isAccrual = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			$eSale = $this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, withPayment: FALSE);
			$eInvoice = $this->createInvoiceUnnumbered($eSale);

			\selling\Invoice::model()->update($eInvoice, ['date' => $this->getFinancialYear()['startDate']]);

			$ePayment = $this->addPaymentReconciled($eInvoice, 120.00);

			// Une facture numérotée du même mois, que l'attente de l'autre ne retient pas
			$eInvoiceOther = $this->createInvoice($this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, withPayment: FALSE));
			\selling\Invoice::model()->update($eInvoiceOther, ['date' => $this->getFinancialYear()['startDate']]);
			$ePaymentOther = $this->addPaymentReconciled($eInvoiceOther, 120.00);

			$this->assertEquals(NULL, \selling\InvoiceLib::getById($eInvoice['id'])['number'], $label.' : la facture attend son numéro');

			$ignoredDocument = $this->import($this->getDocumentMonth());
			$ignoredPayment = $this->import($this->getPaymentMonth());

			$this->assertEquals(NULL, \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'], $label.' : la facture n\'est pas importée');
			$this->assertEquals(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], $label.' : son règlement non plus');
			$this->assertTrue($ignoredPayment, $label.' : l\'import du mois du règlement signale ce qu\'il a laissé');
			$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePaymentOther['id'])['accountingHash'], $label.' : le reste du mois s\'importe, le règlement de l\'autre facture entre');

			if($isAccrual) {
				$this->assertDiffer(NULL, \selling\InvoiceLib::getById($eInvoiceOther['id'])['accountingHash'], $label.' : le reste du mois s\'importe, l\'autre facture entre');
			}

			if($isAccrual) {

				$this->assertTrue($ignoredDocument, $label.' : l\'import du mois de la facture signale ce qu\'il a laissé');

				$eInvoiceScreen = ResumeLib::getDocuments($this->getStructureAccounting(), 'invoice', $this->getDocumentMonth(), $this->getMonthEnd($this->getDocumentMonth()), \invoicing\Invoicing::OUT)
					->find(fn($e) => $e instanceof \selling\Invoice and $e->is($eInvoice))
					->first();

				$this->assertTrue($eInvoiceScreen !== NULL, $label.' : la facture figure à l\'écran du mois');
				$this->assertEquals(ImportLib::IGNORED_INVOICE_UNNUMBERED, ImportLib::getIgnoredReason($eInvoiceScreen), $label.' : l\'écran dit pourquoi la facture attend');

				$text = new SaleUi()->getIgnoredReasonText(ImportLib::IGNORED_INVOICE_UNNUMBERED, $eInvoiceScreen, $this->getStructureAccounting());
				$this->assertEquals('Facture en cours de création, <a href="/facture/'.$eInvoice['id'].'">voir la facture</a>', $text, $label.' : le texte de la ligne mène à la facture');
				$this->assertEquals('', new SaleUi()->computeReferenceAmountDateCustomer($eInvoiceScreen, 1.0, FALSE, FALSE)[0], $label.' : sans numéro, aucun bouton vide');

			}

			$ePaymentScreen = ResumeLib::getPayments($this->getStructureAccounting(), 'invoice', $this->getPaymentMonth(), \Clock::date(), \invoicing\Invoicing::OUT)
				->find(fn($e) => $e->is($ePayment))
				->first();

			$this->assertTrue($ePaymentScreen !== NULL, $label.' : le règlement figure à l\'écran du mois');
			$this->assertEquals('Facture en cours de création, <a href="/facture/'.$eInvoice['id'].'">voir la facture</a>', new SaleUi()->getIgnoredReasonText(ImportLib::IGNORED_INVOICE_UNNUMBERED, $ePaymentScreen, $this->getStructureAccounting()), $label.' : le texte du règlement mène à la facture');
			$this->assertEquals(ImportLib::IGNORED_INVOICE_UNNUMBERED, ImportLib::getIgnoredReason($ePaymentScreen), $label.' : l\'écran dit pourquoi le règlement attend');
			$this->assertEquals('', new SaleUi()->computeReferenceAmountDateCustomer($ePaymentScreen, 1.0, FALSE, FALSE)[0], $label.' : sans numéro, aucun bouton vide');

			// La passe de génération numérote la facture : elle entre avec son règlement
			\selling\InvoiceLib::associateDocument($eInvoice);
			$number = \selling\InvoiceLib::getById($eInvoice['id'])['number'];

			$this->import($this->getDocumentMonth());
			$this->import($this->getPaymentMonth());

			$invoiceHash = \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'];
			$paymentHash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

			$this->assertDiffer(NULL, $paymentHash, $label.' : numérotée, la facture laisse entrer son règlement');

			if($isAccrual) {
				$this->assertDiffer(NULL, $invoiceHash, $label.' : numérotée, la facture entre');
				$this->assertEquals([$number], $this->getDocuments($invoiceHash), $label.' : la pièce de la facture porte son numéro');
			}

			$this->assertEquals([$number], $this->getDocuments($paymentHash), $label.' : la pièce du règlement porte le numéro de la facture');

		});

	}

	/** Une ligne du cahier qui règle la facture attend son numéro comme le règlement, et entre une fois la facture numérotée. */
	public function testCashLineWaitsForTheInvoiceNumber(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$label = 'caisse, '.$accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			$eSale = $this->createSaleWithItems($hasVat ? self::ITEMS_VAT : self::ITEMS_NO_VAT, withPayment: FALSE);
			$eInvoice = $this->createInvoiceUnnumbered($eSale);

			$eCash = $this->createCashSelling($eInvoice, $this->createPayment($eInvoice, 120.00), 120.00, $hasVat ? 20.0 : 0.0);

			$cCash = ResumeLib::getCash($this->getStructureAccounting(), $this->getRegister(), $this->getPaymentMonth(), TRUE);

			$this->assertTrue($cCash->offsetExists($eCash['id']), $label.' : la ligne figure à l\'écran du cahier');
			$this->assertEquals(ImportLib::IGNORED_INVOICE_UNNUMBERED, ImportLib::getIgnoredReason($cCash[$eCash['id']]), $label.' : la ligne attend le numéro de la facture');

			\selling\InvoiceLib::associateDocument($eInvoice);

			$cCash = ResumeLib::getCash($this->getStructureAccounting(), $this->getRegister(), $this->getPaymentMonth(), TRUE);

			$this->assertDiffer(ImportLib::IGNORED_INVOICE_UNNUMBERED, ImportLib::getIgnoredReason($cCash[$eCash['id']]), $label.' : numérotée, la facture ne retient plus la ligne');

		});

	}

	/** L'assujettissement de la structure, écrit en base et relu par la structure connectée, qui le mémoïse. */
	private function setHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

	/** Les numéros de pièce distincts des écritures d'une empreinte. */
	private function getDocuments(string $hash): array {

		return array_values(array_unique(\journal\Operation::model()
			->select('document')
			->whereHash($hash)
			->getColumn('document')));

	}

	private function getDocumentMonth(): string {

		return substr($this->getFinancialYear()['startDate'], 0, 7).'-01';

	}

	private function getPaymentMonth(): string {

		return substr(\Clock::date(), 0, 7).'-01';

	}

	private function getMonthEnd(string $from): string {

		return date('Y-m-t', strtotime($from));

	}

	private function import(string $from): bool {

		$this->setAdminOnline();

		return ImportLib::do($this->getStructureAccounting(), 'invoice', $from, $this->getRegister(), \invoicing\Invoicing::OUT);

	}

}
?>

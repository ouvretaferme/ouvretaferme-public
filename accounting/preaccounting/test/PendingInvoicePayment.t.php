<?php
namespace preaccounting;

/**
 * « Règlements à traiter » liste une facture payée sans opération bancaire, qu'elle facture une vente ou plusieurs.
 *
 * Le règlement d'une facture d'une seule vente porte aussi cette vente. La liste le prenait pour celui d'une vente déjà
 * facturée, et la structure n'apprenait jamais que sa recette manquait à la comptabilité.
 *
 * Lancement : dev/test package=preaccounting file=PendingInvoicePayment
 */
class PendingInvoicePaymentTest extends \bank\BankFixtureTest {

	const AMOUNT = 137.90;

	public function init(): void {

		parent::init();

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

		\structure\Structure::setConnected($this->eStructure);

	}

	private function createInvoice(array $amounts): \selling\Invoice {

		$sales = array_map(fn(float $amount) => (string)$this->createSaleForExport($amount, \Clock::date(), withPayment: FALSE)['id'], $amounts);

		$eInvoiceBase = \selling\InvoiceLib::getNew($this->getStructureFull(), \selling\Invoice::FINAL);
		$eInvoiceBase['status'] = \selling\Invoice::CONFIRMED;

		$cInvoice = \selling\InvoiceLib::buildCollectionForInvoice($this->getStructureFull(), $eInvoiceBase, [implode(',', $sales)]);
		\selling\InvoiceLib::createCollection($cInvoice);

		return \selling\InvoiceLib::getById($cInvoice->first()['id']);

	}

	private function pay(\selling\Invoice $eInvoice): \payment\Payment {

		\payment\PaymentTransactionLib::createForTransaction($eInvoice, new \payment\Payment([
			'method' => $this->getMethod(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $eInvoice['priceIncludingVat'],
			'paidAt' => \Clock::date(),
		]));

		return $this->getPaymentForReconciliation(\selling\InvoiceLib::getById($eInvoice['id']));

	}

	private function isListed(\payment\Payment $ePayment): bool {
		return ResumeLib::getPendingPayments($this->eStructure, \Clock::date(), \Clock::date())->contains(fn(\payment\Payment $e) => $e->is($ePayment));
	}

	private function count(): int {

		$month = substr(\Clock::date(), 0, 7);
		$cPayment = ResumeLib::countPendingPayments($this->eStructure, [$month]);

		return $cPayment->offsetExists($month) ? $cPayment[$month]['count'] : 0;

	}

	public function testAPaidInvoiceIsListedWhateverItsSales(): void {

		$count = $this->count();

		$ePaymentOne = $this->pay($this->createInvoice([self::AMOUNT]));
		$ePaymentSeveral = $this->pay($this->createInvoice([self::AMOUNT, 20.00]));

		$this->assertTrue($ePaymentOne['sale']->notEmpty(), 'le règlement d\'une facture d\'une seule vente porte cette vente');
		$this->assertTrue($ePaymentSeveral['sale']->empty(), 'celui d\'une facture de deux ventes n\'en porte aucune');

		$this->assertTrue($this->isListed($ePaymentSeveral), 'la facture de deux ventes est listée');
		$this->assertTrue($this->isListed($ePaymentOne), 'la facture d\'une seule vente aussi');
		$this->assertEquals($count + 2, $this->count(), 'le compteur du mois compte ce que la liste montre');

	}

	public function testATreatedPaymentLeavesTheList(): void {

		$ePayment = $this->pay($this->createInvoice([self::AMOUNT]));
		$this->assertTrue($this->isListed($ePayment), 'témoin, le règlement est listé');

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::CREDIT, self::AMOUNT, 'Virement de la facture');
		\payment\Payment::model()->update($ePayment, ['cashflow' => $eCashflow]);
		$this->assertFalse($this->isListed($ePayment), 'rapproché, il n\'est plus à traiter');

		\payment\Payment::model()->update($ePayment, ['cashflow' => new \bank\Cashflow(), 'accountingIgnoredAt' => \Clock::date()]);
		$this->assertFalse($this->isListed($ePayment), 'ignoré non plus');

	}

	/** Presque toutes les factures payées ont leur document généré ; un brouillon n'est pas encore une facture. */
	public function testTheInvoiceIsConfirmedOrGenerated(): void {

		$eInvoice = $this->createInvoice([self::AMOUNT]);
		$ePayment = $this->pay($eInvoice);

		foreach([
			\selling\Invoice::CONFIRMED => TRUE,
			\selling\Invoice::GENERATED => TRUE,
			\selling\Invoice::DRAFT => FALSE,
		] as $status => $expected) {
			\selling\Invoice::model()->whereId($eInvoice['id'])->update(['status' => $status]);
			$this->assertEquals($expected, $this->isListed($ePayment), 'facture en statut '.$status);
		}

	}

	/** Annulée par l'écran, la facture rend son règlement à la vente : l'argent reçu reste à traiter, une seule fois. */
	public function testACanceledInvoiceGivesItsPaymentBackToTheSale(): void {

		$count = $this->count();

		$eInvoice = $this->createInvoice([self::AMOUNT]);
		$ePayment = $this->pay($eInvoice);
		$this->assertTrue($this->isListed($ePayment), 'témoin, la facture est listée');

		\selling\InvoiceLib::updateStatusCollection(new \Collection([\selling\InvoiceLib::getById($eInvoice['id'])]), \selling\Invoice::CANCELED);

		$this->assertEquals(\selling\Invoice::CANCELED, \selling\InvoiceLib::getById($eInvoice['id'])['status'], 'la facture est annulée');
		$this->assertEquals($count + 1, $this->count(), 'un seul règlement reste à traiter');

		$cPayment = ResumeLib::getPendingPayments($this->eStructure, \Clock::date(), \Clock::date())->find(fn(\payment\Payment $e) => $e['sale']->notEmpty() and $e['sale']['id'] === first($eInvoice['sales']));
		$this->assertEquals([\payment\Payment::SALE], array_values($cPayment->getColumn('source')), 'celui de la vente');

	}

	/** Le règlement d'une vente facturée ensuite est celui que la facture porte désormais. */
	public function testAPaymentOfAnInvoicedSaleStaysOut(): void {

		$eSale = $this->createSaleForExport(self::AMOUNT, \Clock::date());
		$ePayment = $this->getPaymentForReconciliation($eSale);
		$this->assertTrue($this->isListed($ePayment), 'témoin, le règlement de la vente est listé');

		$eInvoice = $this->createInvoice([20.00]);
		\selling\Sale::model()->whereId($eSale['id'])->update(['invoice' => $eInvoice]);
		$this->assertFalse($this->isListed($ePayment), 'la vente facturée, son règlement n\'est plus listé');

	}

}
?>

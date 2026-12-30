<?php
namespace bank;

/**
 * Les ventes repliées du panneau « Rapprocher », quand le client est reconnu par le libellé du virement.
 *
 * Sorti de ReconciliationSalesFolded parce que la recherche passe par l'index plein texte, que MySQL ne remplit qu'au
 * commit : il lui faut un client déjà en base, qu'une base sans donnée de production n'a pas.
 *
 * Lancement : dev/test package=bank file=ReconciliationSalesFoldedDetected
 */
class ReconciliationSalesFoldedDetectedTest extends ReconciliationFixtureTest {

	const TRANSFER = 500.00;
	const SALE = 76.28;
	const INVOICE = 137.90;

	/** Le panneau ne propose que les factures dont le document est fait. */
	private function createInvoiceToSettle(float $amount): \selling\Invoice {

		$eInvoice = $this->createSellingInvoice($amount);

		\selling\Invoice::model()
			->whereId($eInvoice['id'])
			->update(['status' => \selling\Invoice::GENERATED]);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** Un client reconnu par le libellé du virement ouvre le panneau comme un client choisi. L'index de texte ne lit que des clients déjà en base. */
	public function testADetectedCustomerIsJudgedToo(): void {

		$cCustomer = \selling\Customer::model()
			->select('id', 'name')
			->whereStructure($this->eStructure)
			->where('CHAR_LENGTH(name) > 10')
			->sort(['id' => SORT_ASC])
			->getCollection(0, 50);

		foreach($cCustomer as $eCustomer) {

			$memo = 'VIR '.$eCustomer['name'];
			$eCustomerFound = ReconciliationLib::findProbableCustomerByMemo($this->eStructure, $memo, NULL);

			if($eCustomerFound->notEmpty()) {
				break;
			}

		}

		if($this->assertDecorPresent(($eCustomerFound ?? new \selling\Customer())->notEmpty(), 'un client reconnu par son nom') === FALSE) {
			return;
		}

		\selling\Customer::model()->update($eCustomerFound, ['type' => \selling\Customer::PRO]);

		$eCustomerFound = ReconciliationLib::findProbableCustomerByMemo($this->eStructure, $memo, NULL);
		$cElement = new \Collection([$this->createSaleForExport(self::SALE, \Clock::date(), withPayment: FALSE), $this->createInvoiceToSettle(self::INVOICE)]);

		$this->assertEquals(1, ReconciliationLib::getSalesToFold($cElement, $eCustomerFound, $this->buildCashflow(Cashflow::CREDIT, self::TRANSFER))->count(), 'ses ventes sont repliées sous ses factures');

	}

}
?>

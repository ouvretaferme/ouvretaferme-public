<?php
namespace cash;

/**
 * La fusion de deux clients reporte toutes les opérations de caisse de la fiche absorbée : celles d'une vente par la
 * vente, les autres par l'événement `customerMerged`, qu'elles viennent d'une facture ou ne portent ni vente ni
 * facture, comme un litige Stripe. Une opération validée garde sa signature, où le client n'entre pas.
 *
 * Lancement : dev/test package=cash file=CashCustomerMerge
 */
class CashCustomerMergeTest extends RegisterFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => $this->createMethod());
	}

	public function testMergeMovesEveryOperation(): void {

		// Le compte du cahier se crée au plan au nom de qui crée le cahier
		$this->setAdminOnline();

		$date = CashUi::getFirstDate();
		$eRegister = $this->createRegisterOpen(100.0);

		$eCustomerMerged = $this->getCustomer();
		$eCustomerKept = $this->createCustomer('Conservé');
		$eCustomerOther = $this->createCustomer('Étranger');

		$eInvoice = $this->createInvoice($eCustomerMerged);

		$cCashValid = new \Collection([
			$this->createCash($eRegister, $date, ['source' => Cash::SELL_INVOICE, 'invoice' => $eInvoice, 'customer' => $eCustomerMerged]),
			$this->createCash($eRegister, $date, ['source' => Cash::OTHER, 'customer' => $eCustomerMerged]),
		]);

		$eCashOther = $this->createCash($eRegister, $date, ['source' => Cash::OTHER, 'customer' => $eCustomerOther]);

		CashLib::validateUntilDate($eRegister, $date);

		$eCashDraft = $this->createCash($eRegister, date('Y-m-d', strtotime($date.' + 1 day')), ['source' => Cash::OTHER, 'customer' => $eCustomerMerged]);

		$before = [];

		foreach($cCashValid as $eCash) {

			$eCashStored = CashLib::getById($eCash['id']);

			$this->assertEquals(Cash::VALID, $eCashStored['status'], 'l\'opération '.$eCashStored['source'].' est validée avant la fusion');
			$this->assertTrue($eCashStored['customer']->is($eCustomerMerged), 'et porte la fiche absorbée');
			$this->assertLastSignatureMatches($eCash);

			$before[$eCash['id']] = [CashLib::getSignatureData($eCashStored), $this->getSignatures($eCash)];

		}

		$this->merge($eCustomerKept, $eCustomerMerged);

		foreach($cCashValid as $eCash) {

			$eCashStored = CashLib::getById($eCash['id']);

			$this->assertTrue($eCashStored['customer']->is($eCustomerKept), 'l\'opération validée '.$eCashStored['source'].' passe à la fiche conservée');
			$this->assertEquals($before[$eCash['id']], [CashLib::getSignatureData($eCashStored), $this->getSignatures($eCash)], 'ses données signées et sa chaîne de signatures ne changent pas');
			$this->assertLastSignatureMatches($eCash);

		}

		$this->assertTrue(CashLib::getById($eCashDraft['id'])['customer']->is($eCustomerKept), 'l\'opération du brouillard passe à la fiche conservée');
		$this->assertTrue(CashLib::getById($eCashOther['id'])['customer']->is($eCustomerOther), 'l\'opération d\'un autre client ne bouge pas');
		$this->assertEquals(0, Cash::model()->whereCustomer($eCustomerMerged)->count(), 'plus aucune opération ne porte la fiche absorbée');

	}

	/** L'export du cahier nomme la fiche conservée, mois validés compris, comme il le fait pour une vente. */
	public function testExportNamesKeptCustomer(): void {

		// Le compte du cahier se crée au plan au nom de qui crée le cahier
		$this->setAdminOnline();

		$date = CashUi::getFirstDate();
		$eRegister = $this->createRegisterOpen(100.0);

		$eCustomerMerged = $this->getCustomer();
		$eCustomerKept = $this->createCustomer('Conservé');

		$this->createCash($eRegister, $date, ['source' => Cash::OTHER, 'customer' => $eCustomerMerged]);

		CashLib::validateUntilDate($eRegister, $date);

		$this->merge($eCustomerKept, $eCustomerMerged);

		$export = CsvLib::getExport($date, $date, FALSE);
		$header = array_shift($export);

		$numbers = array_column($export, array_search(s("Numéro de client"), $header));

		$this->assertTrue(in_array($eCustomerKept['number'], $numbers), 'l\'export porte le numéro de la fiche conservée');
		$this->assertFalse(in_array($eCustomerMerged['number'], $numbers), 'et plus celui de la fiche absorbée');

	}

	private function merge(\selling\Customer $eCustomerKept, \selling\Customer $eCustomerMerged): void {

		$fw = new \FailWatch();

		\selling\CustomerMergeLib::merge($this->getMergeable($eCustomerKept), $this->getMergeable($eCustomerMerged));

		$this->assertTrue($fw->ok(), 'la fusion est acceptée : '.json_encode($fw->get()));

	}

	private function getMergeable(\selling\Customer $e): \selling\Customer {
		return \selling\CustomerLib::getById($e['id'], \selling\CustomerMergeLib::getSelection());
	}

	private function createCustomer(string $name): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->getStructureFull(),
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => $name,
			'lastName' => 'Caisse '.uniqid(),
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			'user' => new \user\User(),
		]);

		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	private function createCash(Register $eRegister, string $date, array $properties): Cash {

		$eCash = new Cash($properties + [
			'register' => $eRegister,
			'date' => $date,
			'type' => Cash::CREDIT,
			'amountIncludingVat' => 10.0,
			'amountExcludingVat' => 10.0,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
		]);

		CashLib::create($eCash);

		return $eCash;

	}

	private function createInvoice(\selling\Customer $eCustomer): \selling\Invoice {

		$eSale = $this->createSale(10.0, \Clock::date(), withPayment: FALSE);

		$eInvoice = \selling\InvoiceLib::getNew($this->getStructureFull(), \selling\Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eCustomer,
			'status' => \selling\Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
		]);

		// Sans build() : il jugerait la saisie du formulaire de facture, que le décor pose déjà complète
		\selling\InvoiceLib::create($eInvoice);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	private function getSignatures(Cash $eCash): array {

		return \securing\Signature::model()
			->select(['id', 'hmac'])
			->whereSource(\securing\Signature::CASH)
			->whereReference($eCash['id'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn($eSignature) => [$eSignature['id'], $eSignature['hmac']]);

	}

}
?>

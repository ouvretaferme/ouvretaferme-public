<?php
namespace selling;

/**
 * La fusion de deux clients reporte les règlements des factures de la fiche absorbée, comme elle le fait pour ceux de
 * ses ventes. Un règlement resté sur elle garderait un client que plus personne ne consulte, et l'opération de caisse
 * d'un litige en naîtrait au nom de la fiche absorbée (`\cash\TransactionLib::importDisputeInCash()`).
 *
 * Lancement : dev/test package=selling file=CustomerMergeInvoice
 */
class CustomerMergeInvoiceTest extends \dev\TransactionTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	private \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		if($this->eStructure->empty()) {
			throw new \Exception('Structure du décor #'.self::STRUCTURE.' introuvable : jouer structure/configure/fixtureAi');
		}

		// Avant la transaction : l'ouverture migre la base, et un DDL validerait la transaction du test
		\structure\StructureLib::connectDatabase($this->eStructure);

	}

	protected function getTransactionModel(): \ModuleModel {
		return Customer::model();
	}

	public function setUp(): void {

		parent::setUp();

		\structure\Structure::setConnected($this->eStructure);

	}

	public function testMergeMovesInvoicePayments(): void {

		$eCustomerKept = $this->createCustomer();
		$eCustomerMerged = $this->createCustomer();
		$eCustomerOther = $this->createCustomer();

		$ePaymentFirst = $this->createInvoicePaid($eCustomerMerged);
		$ePaymentSecond = $this->createInvoicePaid($eCustomerMerged);
		$ePaymentOther = $this->createInvoicePaid($eCustomerOther);

		$fw = new \FailWatch();

		CustomerMergeLib::merge($eCustomerKept, $eCustomerMerged);

		$this->assertTrue($fw->ok(), 'la fusion est acceptée : '.json_encode($fw->get()));

		foreach([$ePaymentFirst, $ePaymentSecond] as $ePayment) {

			$ePaymentStored = \payment\PaymentLib::getById($ePayment['id']);

			$this->assertTrue(InvoiceLib::getById($ePaymentStored['invoice']['id'])['customer']->is($eCustomerKept), 'la facture passe à la fiche conservée');
			$this->assertTrue($ePaymentStored['customer']->is($eCustomerKept), 'et son règlement avec elle');

		}

		$this->assertTrue(\payment\PaymentLib::getById($ePaymentOther['id'])['customer']->is($eCustomerOther), 'le règlement d\'un autre client ne bouge pas');

	}

	private function createInvoicePaid(Customer $eCustomer): \payment\Payment {

		$eInvoice = new Invoice([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'number' => 'AI-'.uniqid(),
			'profile' => Invoice::FINAL,
			'sales' => [],
			'taxes' => Invoice::INCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 10.0,
			'priceIncludingVat' => 10.0,
			'netPriceIncludingVat' => 10.0,
			'status' => Invoice::GENERATED,
			'date' => \Clock::date(),
		]);

		// Sans le Lib : une facture générée écrirait son PDF, dont la fusion ne dépend pas
		Invoice::model()->insert($eInvoice);

		\payment\PaymentTransactionLib::createForTransaction(InvoiceLib::getById($eInvoice['id']), new \payment\Payment([
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => 10.0,
			'paidAt' => \Clock::date(),
		]));

		$ePayment = \payment\Payment::model()
			->select(\payment\Payment::getSelection())
			->whereInvoice($eInvoice)
			->get();

		$this->assertTrue($ePayment->notEmpty() and $ePayment['customer']->is($eCustomer), 'le règlement de la facture porte son client');

		return $ePayment;

	}

	private function createCustomer(): Customer {

		$e = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'firstName' => 'Fusion',
			'lastName' => 'Facture'.uniqid(),
			'invoiceCountry' => $this->eStructure['legalCountry'],
			'deliveryCountry' => $this->eStructure['legalCountry'],
			'user' => new \user\User(),
		]);

		CustomerLib::create($e);

		return CustomerLib::getById($e['id'], CustomerMergeLib::getSelection());

	}

}
?>

<?php
namespace payment;

/**
 * Une cagnotte entrée en comptabilité écrit une ligne à l'historique de chaque facture qu'elle a payée, et d'aucune autre
 * (`PaymentAccountingLib::setImportedByWallet()`). La lecture des règlements se borne à la structure de la cagnotte :
 * `methodWallet` n'a pas d'index, et la table porte les règlements de toutes les structures.
 *
 * Décor : un client de F1, deux cagnottes et une facture payée par chacune, créés dans la transaction du cas.
 *
 * Lancement : dev/test package=payment file=WalletAccounted
 */
class WalletAccountedTest extends \dev\TransactionTest {

	private const DATE = '2026-10-20';

	private \selling\Customer $eCustomer;

	protected function getTransactionModel(): \ModuleModel {
		return Payment::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::DATE.' 10:00:00');

		$this->eCustomer = $this->createCustomer();

	}

	public function testOnlyTheInvoicesPaidByTheWalletAreToldAccounted(): void {

		$eWallet = $this->createWallet();
		$eInvoice = $this->createInvoicePaidBy($eWallet);
		$eInvoiceOther = $this->createInvoicePaidBy($this->createWallet());

		$this->assertEquals([0, 0], [$this->countAccounted($eInvoice), $this->countAccounted($eInvoiceOther)], 'témoin : aucune ligne avant l\'import');

		$queries = \Database::capture(fn() => PaymentAccountingLib::setImportedByWallet($eWallet, 'zztestcagnotte000000'));

		$this->assertEquals(1, $this->countAccounted($eInvoice), 'la facture payée par la cagnotte a sa ligne');
		$this->assertEquals(0, $this->countAccounted($eInvoiceOther), 'celle que paie l\'autre cagnotte n\'en a pas');

		$reads = array_values(array_filter($queries, fn(string $query) => str_contains($query, 'methodWallet')));

		$this->assertEquals(1, count($reads), 'une seule lecture des règlements de la cagnotte : '.json_encode($queries));
		$this->assertTrue(preg_match('/`structure`\)? IN/', $reads[0] ?? '') === 1, 'bornée à sa structure : '.($reads[0] ?? ''));

	}

	private function countAccounted(\selling\Invoice $eInvoice): int {

		return \selling\History::model()
			->join(\selling\Event::model(), 'm1.event = m2.id')
			->where('m1.invoice', $eInvoice)
			->where('m2.fqn', 'invoice-payment-accounted')
			->count();

	}

	private function createCustomer(): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->getStructure(),
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'name' => 'Client de la cagnotte '.uniqid(),
			'firstName' => 'Décor',
			'lastName' => 'Cagnotte',
			'email' => '',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build() : le décor veut un client tel quel, sans formulaire à valider
		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	private function createWallet(): Wallet {

		$eWallet = new Wallet([
			'structure' => $this->getStructure(),
			'customer' => $this->eCustomer,
			'source' => Wallet::IN_MANUAL,
			'amount' => 20.0,
			'balance' => 20.0,
		]);

		// Par le modèle : le solde du client, que tient `WalletLib::create()`, n'a rien à voir ici
		Wallet::model()->insert($eWallet);

		return $eWallet;

	}

	private function createInvoicePaidBy(Wallet $eWallet): \selling\Invoice {

		$eInvoice = new \selling\Invoice([
			'structure' => $this->getStructure(),
			'customer' => $this->eCustomer,
			'number' => 'DECOR-'.uniqid(),
			'profile' => \selling\Invoice::FINAL,
			'sales' => [],
			'taxes' => \selling\Invoice::INCLUDING,
			'hasVat' => TRUE,
			'vatByRate' => [['vatRate' => 5.5, 'amount' => 10.55, 'vat' => 0.55]],
			'vat' => 0.55,
			'priceExcludingVat' => 10.0,
			'priceIncludingVat' => 10.55,
			'netPriceIncludingVat' => 10.55,
			'status' => \selling\Invoice::GENERATED,
			'date' => self::DATE,
		]);

		// Par le modèle : `InvoiceLib::createFinal()` fabriquerait aussi le PDF et le numéro, qui n'ont rien à voir ici
		\selling\Invoice::model()->insert($eInvoice);

		$eMethod = MethodLib::getByFqn($this->getStructure(), MethodLib::WALLET);

		$ePayment = new Payment([
			'structure' => $this->getStructure(),
			'source' => Payment::INVOICE,
			'customer' => $this->eCustomer,
			'invoice' => $eInvoice,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'methodWallet' => $eWallet,
			'status' => Payment::PAID,
			'amountIncludingVat' => 10.55,
			'paidAt' => self::DATE,
		]);

		// Par le modèle : payer par la cagnotte passe par le débit du client, que les tests de la cagnotte éprouvent
		Payment::model()->insert($ePayment);

		return $eInvoice;

	}

	private function getStructure(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::F1);
	}

}
?>

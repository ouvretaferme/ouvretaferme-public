<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Une vente réglée puis facturée, dont la facture est annulée ou supprimée : ses règlements lui reviennent, et son
 * état de paiement se refait sur eux. Jusqu'au 20/12/2026, la vente gardait l'état d'avant, vide sur une vente réglée
 * avant sa facture.
 *
 * Décor : F2, un client et sa vente créés le temps d'une méthode.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=InvoiceDissociatePaymentStatus
 */
class InvoiceDissociatePaymentStatusTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;

	private \structure\Structure $eStructure;
	private Customer $eCustomer;

	protected function getTransactionModel(): \ModuleModel {
		return Invoice::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure F2 du décor') === FALSE) {
			return;
		}

		$this->openStructure($this->eStructure);

		$this->eCustomer = $this->createCustomer();

	}

	public function testCanceledInvoiceGivesBackThePaymentStatus(): void {

		$eInvoice = $this->createPaidInvoice();

		InvoiceLib::updateStatus($eInvoice, Invoice::CANCELED);

		$this->assertSaleIsPaid($eInvoice, 'la facture annulée');

	}

	public function testDeletedInvoiceGivesBackThePaymentStatus(): void {

		$eInvoice = $this->createPaidInvoice(Invoice::DRAFT);

		$fw = new \FailWatch();
		InvoiceLib::delete(InvoiceLib::getById($eInvoice['id']));
		$this->assertTrue($fw->ok(), 'contrôle : la facture se supprime, '.$fw);

		$this->assertSaleIsPaid($eInvoice, 'la facture supprimée');

	}

	/** Le règlement saisi sur la facture : la vente ne l'a jamais compté, et le retrouve à l'annulation. */
	public function testPaymentOnTheInvoiceGoesBackToTheSale(): void {

		$eSale = $this->createSale(Sale::DELIVERED);
		$eInvoice = $this->buildFinal($eSale);

		$fw = new \FailWatch();
		InvoiceLib::create($eInvoice);
		$this->assertTrue($fw->ok(), 'contrôle : la vente se facture, '.$fw);

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		$ePayment = new \payment\Payment([
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => 20.0,
			'paidAt' => \Clock::date(),
		]);

		\payment\PaymentTransactionLib::createForTransaction($eInvoice, $ePayment);

		$this->assertEquals(NULL, SaleLib::getById($eSale['id'])['paymentStatus'], 'contrôle : la vente ne compte pas le règlement de sa facture');

		InvoiceLib::updateStatus(InvoiceLib::getById($eInvoice['id']), Invoice::CANCELED);

		$this->assertSaleIsPaid($eInvoice, 'la facture réglée puis annulée');

	}

	private function createPaidInvoice(string $status = Invoice::CONFIRMED): Invoice {

		$eSale = $this->createSale(Sale::DELIVERED);
		$this->createPayment($eSale, 20.0);

		$this->assertEquals(Sale::PAID, SaleLib::getById($eSale['id'])['paymentStatus'], 'contrôle : la vente réglée est payée');

		$eInvoice = $this->buildFinal($eSale);
		$eInvoice['status'] = $status;

		$fw = new \FailWatch();
		InvoiceLib::create($eInvoice);
		$this->assertTrue($fw->ok(), 'contrôle : la vente se facture, '.$fw);

		return InvoiceLib::getById($eInvoice['id']);

	}

	private function assertSaleIsPaid(Invoice $eInvoice, string $case): void {

		$eSale = SaleLib::getById($eInvoice['sales'][0]);

		$this->assertTrue($eSale['invoice']->empty(), 'contrôle : '.$case.' libère la vente');
		$this->assertEquals(1, \payment\Payment::model()->whereSale($eSale)->whereSource(\payment\Payment::SALE)->whereStatus(\payment\Payment::PAID)->count(), 'contrôle : le règlement revient à la vente');
		$this->assertEquals(Sale::PAID, $eSale['paymentStatus'], 'après '.$case.', la vente est payée par son règlement');
		$this->assertEquals(20.0, $eSale['paymentAmount'], 'et porte son montant');

	}

	private function buildFinal(Sale $eSale): Invoice {

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL)->merge([
			'customer' => CustomerLib::getById($this->eCustomer['id']),
		]);

		$this->build($eInvoice, [
			'sales' => [$eSale['id']],
			'dueDate' => date('Y-m-d', strtotime(\Clock::date().' +30 days')),
		]);

		return $eInvoice;

	}

	private function build(Invoice $eInvoice, array $input): void {

		$eInvoice['id'] = NULL;

		$fw = new \FailWatch();

		$eInvoice->build(InvoiceLib::getPropertiesCreate()($eInvoice), $input + [
			'date' => \Clock::date(),
			'paymentCondition' => '',
			'header' => '',
			'footer' => '',
			'status' => Invoice::CONFIRMED,
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('facture refusée : '.$fw));

	}

	private function createCustomer(): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'user' => new \user\User()
		]);

		$fw = new \FailWatch();

		// Le formulaire « Nouveau client », construit comme son doCreate (forme de InvoiceCreateSaleTest)
		$eCustomer->build(['category', 'firstName', 'lastName', 'commercialName', 'email', 'deliveryCountry', 'invoiceCountry'], [
			'category' => Customer::PRIVATE,
			'firstName' => 'Facture',
			'lastName' => 'Décor',
			'commercialName' => '',
			'email' => '',
			'deliveryCountry' => $this->eStructure['legalCountry']['id'],
			'invoiceCountry' => $this->eStructure['legalCountry']['id']
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('client refusé : '.$fw));

		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	private function createSale(string $preparationStatus): Sale {

		// Sans build() : la création d'une vente vérifie le client, la boutique et la date de livraison contre ce que
		// la structure propose, et naît en brouillon. Le décor veut une vente déjà livrée ou confirmée, qu'aucun
		// formulaire de création ne pose (forme de InvoiceCreateSaleTest)
		$eSale = new Sale([
			'structure' => $this->eStructure,
			'profile' => Sale::SALE,
			'customer' => $this->eCustomer,
			'type' => $this->eCustomer['type'],
			'taxes' => Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => Sale::NORMAL,
			'preparationStatus' => $preparationStatus,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
			'shopShared' => FALSE,
		]);

		SaleLib::create($eSale);

		// Une ligne comme le formulaire de la vente la poste : l'acompte se répartit sur les lignes
		// (`\preaccounting\RatioTransactionLib`)
		$this->addItem($eSale);

		return SaleLib::getById($eSale['id']);

	}

	private function addItem(Sale $eSale): void {

		$fw = new \FailWatch();

		$cItem = ItemLib::buildFromInput($eSale, [
			'product' => [''],
			'nature' => [Item::GOOD],
			'organic' => [\product\Product::NO],
			'qualities' => [[]],
			'name' => ['Article du décor'],
			'packaging' => [''],
			'locked' => [Item::PRICE],
			'unit' => [''],
			'unitPrice' => [20.0],
			'unitPriceDiscount' => [''],
			'number' => [1],
			'price' => [''],
			'vatRate' => [5.5],
		], TRUE);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('ligne refusée : '.$fw));

		ItemLib::createCollection($eSale, $cItem);

	}

	private function createPayment(Sale $eSale, float $amount): \payment\Payment {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH);

		$this->assertDecorPresent($eMethod->notEmpty(), 'le mode Espèces de F2');

		$ePayment = new \payment\Payment([
			'method' => $eMethod,
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		\payment\PaymentTransactionLib::createForTransaction($eSale, $ePayment);

		return \payment\PaymentLib::getById($ePayment['id']);

	}

}
?>

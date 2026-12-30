<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Deux demandes de facture parties ensemble, de deux onglets ou de deux personnes, sur la même vente ou le même
 * règlement : la seconde est refusée par le message de la page, et une seule facture existe.
 *
 * Les deux demandes passent le `build()` de la page avant que l'une n'écrive, comme deux requêtes simultanées : la
 * garde de `build()` les accepte toutes deux, et seule sa relecture sous verrou dans `InvoiceLib::create()` refuse
 * la seconde (`InvoiceLib::acceptCreateLocked()`).
 *
 * Décor : F2, un client et ses ventes créés le temps d'une méthode.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(). L'heure n'est pas figée : une heure figée
 * dans le passé ferait refuser la facture, datée avant la dernière facture de la structure (`Invoice::date.past`).
 *
 * Lancement : dev/test package=selling file=InvoiceCreateTwice
 */
class InvoiceCreateTwiceTest extends \dev\TransactionTest {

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

	public function testASaleIsInvoicedOnce(): void {

		$eSale = $this->createSale(Sale::DELIVERED);

		$eInvoiceFirst = $this->buildFinal($eSale);
		$eInvoiceSecond = $this->buildFinal($eSale);

		$fw = new \FailWatch();

		InvoiceLib::create($eInvoiceFirst);
		$this->assertTrue($fw->ok(), 'la première demande crée sa facture');

		InvoiceLib::create($eInvoiceSecond);
		$this->assertEquals('selling\\Invoice::sales.complete', $fw->getLast(), 'la seconde demande est refusée par le message de la page');
		$this->assertEquals(NULL, $eInvoiceSecond['id'], 'la seconde demande ne crée pas de facture');

		$this->assertEquals(1, Invoice::model()->whereStructure($this->eStructure)->whereCustomer($this->eCustomer)->count(), 'une seule facture pour la vente');
		$this->assertTrue(SaleLib::getById($eSale['id'])['invoice']->is($eInvoiceFirst), 'la vente porte la première facture');

	}

	/**
	 * Une ligne ajoutée à la vente entre le `build()` de la facture et sa création, d'un autre onglet : la facture porte
	 * les lignes et le total d'après. Le client est un particulier, dont la facture reprend les totaux de ses ventes.
	 */
	public function testALineAddedMeanwhileIsInTheTotal(): void {

		$eSale = $this->createSale(Sale::DELIVERED);

		$eInvoice = $this->buildFinal($eSale);

		$this->addItem(SaleLib::getById($eSale['id']));

		$fw = new \FailWatch();

		InvoiceLib::create($eInvoice);
		$this->assertTrue($fw->ok(), 'la facture est créée');

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals(40.0, SaleLib::getById($eSale['id'])['priceIncludingVat'], 'contrôle : la vente porte ses deux lignes');
		$this->assertEquals(40.0, $eInvoice['priceIncludingVat'], 'la facture porte le total des deux lignes');
		$this->assertEquals(40.0, round(array_sum(array_column($eInvoice['vatByRate'], 'amount')), 2), 'et leur base par taux');

	}

	/** La vente annulée entre le `build()` de la facture et sa création ne se facture plus. */
	public function testASaleCanceledMeanwhileIsNotInvoiced(): void {

		$eSale = $this->createSale(Sale::DELIVERED);

		$eInvoice = $this->buildFinal($eSale);

		// Hors Lib : seul l'état que la création relit compte ici
		Sale::model()->update($eSale, ['preparationStatus' => Sale::CANCELED]);

		$fw = new \FailWatch();

		InvoiceLib::create($eInvoice);

		$this->assertEquals('selling\\Invoice::sales.complete', $fw->getLast(), 'la demande est refusée par le message de la page');
		$this->assertEquals(0, Invoice::model()->whereStructure($this->eStructure)->whereCustomer($this->eCustomer)->count(), 'aucune facture');

	}

	/**
	 * Une ligne envoyée d'un onglet ouvert avant la facture : la page a jugé la vente sans facture, l'écriture la relit
	 * sous verrou et la refuse. Sans facture, la même écriture passe.
	 */
	public function testALineIsRefusedOnASaleInvoicedMeanwhile(): void {

		$eSale = $this->createSale(Sale::CONFIRMED);

		$write = function(Sale $eSale): \FailWatch {

			$fw = new \FailWatch();

			ItemLib::writeUnderLock($eSale, fn() => $eSale->acceptCreateItems(), fn() => $this->addItem($eSale));

			return $fw;

		};

		$this->assertTrue($write(SaleLib::getById($eSale['id']))->ok(), 'contrôle : la ligne s\'ajoute avant la facture');
		$this->assertEquals(40.0, SaleLib::getById($eSale['id'])['priceIncludingVat'], 'contrôle : la vente porte ses deux lignes');

		$eSaleRead = SaleLib::getById($eSale['id']);

		$this->createPayment($eSaleRead, 40.0);

		$fw = new \FailWatch();
		InvoiceLib::create($this->buildFinal($eSale));
		$this->assertTrue($fw->ok(), 'contrôle : la vente payée se facture');

		$this->assertTrue($eSaleRead->acceptCreateItems(), 'contrôle : la page lisait une vente sans facture');
		$this->assertEquals('selling\\Item::saleLocked', $write($eSaleRead)->getLast(), 'la ligne est refusée');
		$this->assertEquals(2, Item::model()->whereSale($eSale)->count(), 'la vente garde ses deux lignes');

	}

	/** `POST saleItem` confie la ligne à `ItemLib::create()`, avec la vente lue avant la facture. */
	public function testALineCreatedThroughTheApiIsRefusedMeanwhile(): void {

		$eSale = $this->createSale(Sale::CONFIRMED);

		$getItem = function() use($eSale): Item {

			$eItem = ItemLib::getBySale($eSale)->first();
			$eItem['sale'] = SaleLib::getById($eSale['id']);

			return new Item(['id' => NULL] + $eItem->getArrayCopy());

		};

		$fw = new \FailWatch();
		ItemLib::create($getItem());
		$this->assertTrue($fw->ok(), 'contrôle : la ligne s\'ajoute avant la facture, '.$fw);

		$eItemRead = $getItem();

		$this->createPayment(SaleLib::getById($eSale['id']), 40.0);

		$fw = new \FailWatch();
		InvoiceLib::create($this->buildFinal($eSale));
		$this->assertTrue($fw->ok(), 'contrôle : la vente payée se facture');

		ItemLib::create($eItemRead);
		$this->assertEquals('selling\\Item::saleLockedApi', $fw->getLast(), 'la ligne est refusée');
		$this->assertEquals(2, Item::model()->whereSale($eSale)->count(), 'la vente garde ses deux lignes');

	}

	/** La date de la vente change pendant l'attente du verrou : la ligne s'écrit à la date relue, pas à celle de la demande. */
	public function testALineCreatedThroughTheApiTakesTheSaleReread(): void {

		$eSale = $this->createSale(Sale::CONFIRMED);

		$eItem = ItemLib::getBySale($eSale)->first();
		$eItem['sale'] = SaleLib::getById($eSale['id']);

		$deliveredAt = date('Y-m-d', strtotime($eItem['sale']['deliveredAt'].' +1 day'));

		// Hors Lib : seule la date que la création relit compte ici
		Sale::model()->update($eSale, ['deliveredAt' => $deliveredAt]);

		$eItemNew = new Item(['id' => NULL] + $eItem->getArrayCopy());

		$fw = new \FailWatch();
		ItemLib::create($eItemNew);
		$this->assertTrue($fw->ok(), 'contrôle : la ligne s\'ajoute, '.$fw);

		$this->assertEquals($deliveredAt, Item::model()->select(['deliveredAt'])->whereId($eItemNew['id'])->get()['deliveredAt'], 'la ligne porte la date de la vente relue');

	}

	public function testAPaymentIsInvoicedAsDepositOnce(): void {

		$eSale = $this->createSale(Sale::CONFIRMED);
		$ePayment = $this->createPayment($eSale, 5.0);

		$eInvoiceFirst = $this->buildDeposit($eSale, $ePayment);
		$eInvoiceSecond = $this->buildDeposit($eSale, $ePayment);

		$fw = new \FailWatch();

		InvoiceLib::create($eInvoiceFirst);
		$this->assertTrue($fw->ok(), 'la première demande crée sa facture d\'acompte');

		InvoiceLib::create($eInvoiceSecond);
		$this->assertEquals('selling\\Invoice::sales.complete', $fw->getLast(), 'la seconde demande est refusée par le message de la page');
		$this->assertEquals(NULL, $eInvoiceSecond['id'], 'la seconde demande ne crée pas de facture d\'acompte');

		$this->assertEquals(1, Invoice::model()->whereStructure($this->eStructure)->whereDepositSale($eSale)->count(), 'une seule facture d\'acompte pour le règlement');
		$this->assertTrue(\payment\PaymentLib::getById($ePayment['id'])['invoice']->is($eInvoiceFirst), 'le règlement porte la première facture d\'acompte');

	}

	/** La facture finale comme la construit `invoice:doCreate`, ses ventes lues par le `build()` de `sales`. */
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

	/** La facture d'acompte comme la construit `invoice:doCreateDeposit`. */
	private function buildDeposit(Sale $eSale, \payment\Payment $ePayment): Invoice {

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::DEPOSIT)->merge([
			'customer' => CustomerLib::getById($this->eCustomer['id']),
			'depositSale' => SaleLib::getById($eSale['id']),
			'depositPayment' => $ePayment,
		]);

		$this->build($eInvoice, []);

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

	/** Une ligne à 20 € toutes taxes comprises. */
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

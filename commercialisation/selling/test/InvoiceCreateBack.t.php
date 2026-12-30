<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La création d'une facture, rouverte sur une vente qui a déjà la sienne : par un retour arrière après le geste, ou par
 * une adresse gardée. La facture s'ouvre, là où la page se disait introuvable.
 *
 * Décor : un client, ses ventes et une facture de F1, créés dans la transaction de chaque méthode. Le réseau est fermé.
 *
 * Lancement : dev/test package=selling file=InvoiceCreateBack
 */
class InvoiceCreateBackTest extends \dev\TransactionTest {

	use \structure\PageReplayFixture;

	private const DATE = '2026-10-20';

	private \user\User $eUserInitial;
	private \user\User $eUser;

	protected function getTransactionModel(): \ModuleModel {
		return Sale::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::DATE.' 10:00:00');

		\util\CurlLib::setLocked(TRUE);

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->eUser = \user\UserLib::getByEmail('decor.f1.admin@example.org');

		\user\ConnectionLib::setOnline($this->eUser);

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\util\CurlLib::setLocked(FALSE);

		parent::tearDown();

	}

	public function testAnInvoicedSaleOpensItsInvoice(): void {

		$eCustomer = $this->createCustomer();
		$eSale = $this->createSale($eCustomer);

		$thrown = $this->openCreate($eCustomer, $eSale);
		$this->assertTrue($thrown instanceof \ViewAction, 'témoin : une vente sans facture ouvre la création, '.$this->describeThrown($thrown));

		$eInvoice = $this->createInvoice($eSale);

		$thrown = $this->openCreate($eCustomer, $eSale);

		if($this->assertTrue($thrown instanceof \RedirectAction, 'la vente facturée mène ailleurs, '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals('/facture/'.$eInvoice['id'], new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown), 'à sa facture');
		$this->assertEquals('HTTP/1.1 302 Found', new \ReflectionProperty(\RedirectAction::class, 'httpStatus')->getValue($thrown), 'sans que le navigateur le retienne');

	}

	/** Rien d'autre ne change : une vente qui ne se facture pas, ou celle d'un autre client, garde sa page introuvable. */
	public function testAnyOtherSaleStaysUnknown(): void {

		$eCustomer = $this->createCustomer();

		$eSaleOther = $this->createSale($this->createCustomer());
		$this->createInvoice($eSaleOther);

		$this->assertUnknown($this->openCreate($eCustomer, $eSaleOther), 'la vente facturée d\'un autre client');
		$this->assertUnknown($this->openCreate($eCustomer, $this->createSale($eCustomer, Sale::CONFIRMED)), 'une vente pas encore livrée ni payée');
		$this->assertUnknown($this->openCreate($eCustomer, new Sale(['id' => NULL])), 'aucune vente');

	}

	private function assertUnknown(\Throwable $thrown, string $message): void {
		$this->assertTrue($thrown instanceof \NotExpectedAction or $thrown instanceof \NotExistsAction, $message.', '.$this->describeThrown($thrown));
	}

	private function openCreate(Customer $eCustomer, Sale $eSale): \Throwable {
		return $this->replayPage('selling/invoice', 'create', 'GET', $this->eUser, ['customer' => (string)$eCustomer['id'], 'sale' => (string)$eSale['id'], 'origin' => 'sales']);
	}

	private function createCustomer(): Customer {

		$eCustomer = new Customer([
			'structure' => $this->getStructure(),
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'name' => 'Client déjà facturé '.uniqid(),
			'firstName' => 'Décor',
			'lastName' => 'Facture',
			'email' => '',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build() : le décor veut un client tel quel, sans formulaire à valider
		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	private function createSale(Customer $eCustomer, string $preparationStatus = Sale::DELIVERED): Sale {

		$eSale = new Sale([
			'structure' => $this->getStructure(),
			'profile' => Sale::SALE,
			'customer' => $eCustomer,
			'type' => $eCustomer['type'],
			'taxes' => Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => Sale::NORMAL,
			'preparationStatus' => $preparationStatus,
			'deliveredAt' => self::DATE,
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		// Sans build() : il jugerait le client, la date et les articles d'un formulaire, et le décor ne monte pas d'articles
		SaleLib::create($eSale);

		// Le nombre d'articles et le total se calculent depuis des articles que le décor ne monte pas
		Sale::model()->update($eSale, ['items' => 1, 'priceIncludingVat' => 10.55, 'priceExcludingVat' => 10.0, 'vat' => 0.55]);

		return SaleLib::getById($eSale['id']);

	}

	private function createInvoice(Sale $eSale): Invoice {

		$eInvoice = new Invoice([
			'structure' => $this->getStructure(),
			'customer' => $eSale['customer'],
			'number' => 'DECOR-'.uniqid(),
			'profile' => Invoice::FINAL,
			'sales' => [$eSale['id']],
			'taxes' => Invoice::INCLUDING,
			'hasVat' => TRUE,
			'vatByRate' => [['vatRate' => 5.5, 'amount' => 10.55, 'vat' => 0.55]],
			'vat' => 0.55,
			'priceExcludingVat' => 10.0,
			'priceIncludingVat' => 10.55,
			'netPriceIncludingVat' => 10.55,
			'status' => Invoice::GENERATED,
			'date' => self::DATE,
		]);

		// Par le modèle : `InvoiceLib::createFinal()` fabriquerait aussi le PDF et le numéro, qui n'ont rien à voir ici
		Invoice::model()->insert($eInvoice);
		Sale::model()->update($eSale, ['invoice' => $eInvoice]);

		return $eInvoice;

	}

	private function getStructure(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::F1);
	}

}
?>

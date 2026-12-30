<?php
namespace selling;

/**
 * Les gardes d'état d'une vente qu'aucun test ne tenait : chacune est jugée sur une vente dans l'état qu'elle
 * refuse, et, quand la garde ne lit rien d'autre que la vente, dans l'état qu'elle accepte. Une garde qui
 * rendrait toujours TRUE fait rougir sa méthode.
 *
 * En mémoire, sans base : la vente, son client et sa structure se construisent ici. `acceptCommonDocument()` lit la
 * cible des documents dans les réglages de la structure (`Structure::conf()`) : le test les range dans le mémo de
 * `ConfigurationLib` sous une structure qui n'existe pas en base, et les retire en `tearDown()`.
 *
 * `acceptDisplayPaymentLink()` ne se juge que refusée : l'accepter demande un prestataire de paiement relié à la
 * structure (`\payment\LinkLib::getPartners()`), que seule la base sait dire. Sans prestataire, elle refuse aussi une
 * vente admise : l'état se juge donc sur `acceptTerminalPayment()`, qui lit la même condition et rien en base.
 *
 * Lancement : dev/test package=selling file=SaleStateGuards
 */
class SaleStateGuardsTest extends \Test {

	// Une structure que la base ne porte pas : rien ne se lit ni ne s'écrit sous elle
	private const STRUCTURE_ABSENT = 2147483647;

	private \ReflectionProperty $cacheConfiguration;

	public function setUp() {

		parent::setUp();

		$this->cacheConfiguration = new \ReflectionProperty(ConfigurationLib::class, 'cachedByStructure');

		$cache = $this->cacheConfiguration->getValue();
		$cache[self::STRUCTURE_ABSENT] = new Configuration([
			'structure' => $this->createStructure(),
			'documentTarget' => Configuration::ALL,
		]);
		$this->cacheConfiguration->setValue(NULL, $cache);

	}

	public function tearDown() {

		$cache = $this->cacheConfiguration->getValue();
		unset($cache[self::STRUCTURE_ABSENT]);
		$this->cacheConfiguration->setValue(NULL, $cache);

		parent::tearDown();

	}

	public function testPaymentLinkAndTerminal(): void {

		$this->assertTrue($this->createSale()->acceptTerminalPayment(), 'témoin : la vente qui attend son règlement part au TPE');

		$states = [
			'réglée' => ['paymentStatus' => Sale::PAID],
			'en brouillon' => ['preparationStatus' => Sale::DRAFT],
			'facturée' => ['invoice' => new Invoice(['id' => 1])],
			'd\'un marché' => ['profile' => Sale::MARKET],
		];

		foreach($states as $case => $values) {

			$eSale = $this->createSale($values);

			$this->assertFalse($eSale->acceptTerminalPayment(), 'la vente '.$case.' ne part pas au TPE');
			$this->assertFalse($eSale->acceptDisplayPaymentLink(), 'la vente '.$case.' n\'ouvre pas le panneau des liens de paiement');

		}

	}

	public function testAccountingIgnore(): void {

		$this->assertTrue($this->createSale(['preparationStatus' => Sale::DELIVERED])->acceptAccountingIgnore(), 'une vente livrée sans facture ne s\'écarte pas de la comptabilité');

		$this->assertFalse($this->createSale(['preparationStatus' => Sale::CONFIRMED])->acceptAccountingIgnore(), 'une vente non livrée s\'écarte de la comptabilité');
		$this->assertFalse($this->createSale(['preparationStatus' => Sale::DELIVERED, 'invoice' => new Invoice(['id' => 1])])->acceptAccountingIgnore(), 'une vente facturée s\'écarte de la comptabilité');
		$this->assertFalse($this->createSale(['preparationStatus' => Sale::DELIVERED, 'accountingIgnoredAt' => '2026-01-01 00:00:00'])->acceptAccountingIgnore(), 'une vente déjà écartée s\'écarte une seconde fois');

	}

	public function testPayPayment(): void {

		$this->assertTrue($this->createSale()->acceptPayPayment(), 'une vente confirmée non réglée ne se règle pas');

		$this->assertFalse($this->createSale(['paymentStatus' => Sale::PAID])->acceptPayPayment(), 'une vente réglée se règle une seconde fois');
		$this->assertFalse($this->createSale(['paymentStatus' => Sale::PARTIAL_PAID])->acceptPayPayment(), 'une vente en partie réglée se règle en entier');
		$this->assertFalse($this->createSale(['closed' => TRUE])->acceptPayPayment(), 'une vente close se règle');
		$this->assertFalse($this->createSale(['preparationStatus' => Sale::CANCELED])->acceptPayPayment(), 'une vente annulée se règle');

	}

	public function testAccess(): void {

		foreach([Sale::CONFIRMED, Sale::PREPARED, Sale::DELIVERED, Sale::CANCELED] as $preparationStatus) {
			$this->assertTrue($this->createSale(['preparationStatus' => $preparationStatus])->acceptAccess(), 'une vente '.$preparationStatus.' ne s\'ouvre pas');
		}

		foreach([Sale::DRAFT, Sale::BASKET, Sale::SELLING, Sale::EXPIRED] as $preparationStatus) {
			$this->assertFalse($this->createSale(['preparationStatus' => $preparationStatus])->acceptAccess(), 'une vente '.$preparationStatus.' s\'ouvre');
		}

	}

	public function testOrderForm(): void {

		$this->assertTrue($this->createSale()->acceptOrderForm(), 'une vente confirmée non réglée n\'a pas de bon de commande');

		$this->assertFalse($this->createSale(['profile' => Sale::MARKET])->acceptOrderForm(), 'un marché a un bon de commande');
		$this->assertFalse($this->createSale(['imported' => TRUE])->acceptOrderForm(), 'une vente importée a un bon de commande');
		$this->assertFalse($this->createSale(['customer' => $this->createCustomer(Customer::COLLECTIVE)])->acceptOrderForm(), 'la vente d\'un client collectif a un bon de commande');
		$this->assertFalse($this->createSale(['shop' => new \shop\Shop(['id' => 1])])->acceptOrderForm(), 'une vente de boutique a un bon de commande');
		$this->assertFalse($this->createSale(['invoice' => new Invoice(['id' => 1])])->acceptOrderForm(), 'une vente facturée a un bon de commande');
		$this->assertFalse($this->createSale(['paymentStatus' => Sale::PAID])->acceptOrderForm(), 'une vente réglée a un bon de commande');

	}

	public function testInvoice(): void {

		$this->assertTrue($this->createSale()->acceptInvoice(), 'une vente à un client individuel ne se facture pas');

		$this->assertFalse($this->createSale(['customer' => new Customer()])->acceptInvoice(), 'une vente sans client se facture');
		$this->assertFalse($this->createSale(['customer' => $this->createCustomer(Customer::COLLECTIVE)])->acceptInvoice(), 'la vente d\'un client collectif se facture');
		$this->assertFalse($this->createSale(['profile' => Sale::MARKET])->acceptInvoice(), 'un marché se facture');
		$this->assertFalse($this->createSale(['imported' => TRUE])->acceptInvoice(), 'une vente importée se facture');

	}

	public function testAssociateShop(): void {

		$this->assertTrue($this->createSale(['preparationStatus' => Sale::CONFIRMED])->acceptAssociateShop(), 'une vente confirmée ne se rattache pas à une boutique');
		$this->assertTrue($this->createSale(['preparationStatus' => Sale::PREPARED])->acceptAssociateShop(), 'une vente préparée ne se rattache pas à une boutique');

		$this->assertFalse($this->createSale(['preparationStatus' => Sale::DELIVERED])->acceptAssociateShop(), 'une vente livrée se rattache à une boutique');
		$this->assertFalse($this->createSale(['preparationStatus' => Sale::DRAFT])->acceptAssociateShop(), 'une vente en brouillon se rattache à une boutique');
		$this->assertFalse($this->createSale(['shop' => new \shop\Shop(['id' => 1])])->acceptAssociateShop(), 'une vente de boutique se rattache à une autre');
		$this->assertFalse($this->createSale(['profile' => Sale::MARKET])->acceptAssociateShop(), 'un marché se rattache à une boutique');

	}

	private function createStructure(): \structure\Structure {
		return new \structure\Structure(['id' => self::STRUCTURE_ABSENT]);
	}

	private function createCustomer(string $destination): Customer {

		return new Customer([
			'id' => 1,
			'type' => Customer::PRIVATE,
			'destination' => $destination,
		]);

	}

	/** Une vente confirmée à un particulier, non réglée, sans boutique ni facture : l'état que chaque garde accepte. */
	private function createSale(array $values = []): Sale {

		return new Sale($values + [
			'id' => 1,
			'structure' => $this->createStructure(),
			'customer' => $this->createCustomer(Customer::INDIVIDUAL),
			'profile' => Sale::SALE,
			'type' => Sale::PRIVATE,
			'imported' => FALSE,
			'preparationStatus' => Sale::CONFIRMED,
			'paymentStatus' => Sale::NOT_PAID,
			'priceIncludingVat' => 100.0,
			'paymentAmount' => NULL,
			'closed' => FALSE,
			'accountingIgnoredAt' => NULL,
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
			'invoice' => new Invoice(),
			'pass' => new \pass\Pass(),
			'cPayment' => new \Collection(),
		]);

	}

}

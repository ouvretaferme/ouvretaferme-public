<?php
namespace payment;

require_once __DIR__.'/PartnerProviderFixture.php';

/**
 * Un lien de paiement sur une vente ordinaire, sans abonnement, créé par `LinkLib::create()`. `create()` lit le mode de
 * règlement de l'offre de la vente qu'il juge (`\pass\PaymentLib::fillPaymentMode()`), ce qui ne coûte une requête
 * qu'à la vente d'une souscription : une vente ordinaire se crée avec les requêtes d'avant cette lecture.
 *
 * Le nombre attendu a été mesuré par ce test sur `create()` sans la lecture du mode, le 2026-12-21.
 *
 * Une facture ordinaire ne lit pas l'abonnement qu'elle n'a pas (`LinkLib::getPass()`) : sa propre garde, puis le lien.
 *
 * Décor : une vente livrée de la structure du décor, posée par le test, et la structure reliée au prestataire des
 * tests (`PartnerProviderFixture`), qui crée le lien sans appeler personne. Isolation : une transaction par méthode,
 * annulée en tearDown().
 *
 * Lancement : dev/test package=payment file=LinkCreateSale
 */
class LinkCreateSaleTest extends \catalog\CatalogFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	/** Les requêtes de `LinkLib::create()` sur une vente ordinaire. */
	const QUERIES = 3;

	protected function getTransactionModel(): \ModuleModel {
		return new PaymentModel();
	}

	public function setUp(): void {

		parent::setUp();

		PartnerProviderFixture::install(Link::STRIPE);
		PartnerProviderFixture::link($this->eStructure);
		PartnerLib::clearCache();

	}

	public function tearDown(): void {

		parent::tearDown();

		PartnerLib::clearCache();

		$this->assertEquals([], PartnerProviderFixture::getRefused(), 'le test n\'appelle le prestataire que pour ce qu\'il sait faire sans lui');
		PartnerProviderFixture::uninstall();

	}

	public function testOrdinarySaleCostsNoMoreQueries(): void {

		$eSale = $this->createSale($this->getCustomer());
		$this->createItem($eSale);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertTrue($eSale['pass']->empty(), 'décor : une vente sans abonnement');

		$eLink = new Link([
			'source' => Link::SALE,
			'partner' => Link::STRIPE,
			'sale' => $eSale,
			'amountIncludingVat' => 1.0,
			'validUntil' => date('Y-m-d', \Clock::shift('NOW + 5 DAYS')),
		]);

		// La connexion du prestataire se lit d'abord, comme le panneau qui propose le lien
		LinkLib::getPartners($this->eStructure);

		$queries = $this->countQueries(fn() => LinkLib::create($eLink));

		$this->assertEquals(1, Link::model()->whereSale($eSale)->count(), 'témoin : le lien est créé');
		$this->assertEquals(self::QUERIES, $queries, 'la vente ordinaire ne paie aucune requête de plus');

	}

	public function testOrdinaryInvoiceCostsNoMoreQueries(): void {

		$eCustomer = $this->getCustomer();
		$eSale = $this->createSale($eCustomer);

		$eInvoice = new \selling\Invoice([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'number' => 'zz-'.uniqid(),
			'profile' => \selling\Invoice::FINAL,
			'sales' => [$eSale['id']],
			'taxes' => \selling\Invoice::INCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 10.0,
			'priceIncludingVat' => 10.0,
			'netPriceIncludingVat' => 10.0,
			'status' => \selling\Invoice::GENERATED,
			'date' => \Clock::date(),
		]);

		// Par le modèle : `InvoiceLib::createFinal()` tirerait un numéro et fabriquerait le PDF
		\selling\Invoice::model()->insert($eInvoice);
		\selling\Sale::model()->update($eSale, ['invoice' => $eInvoice]);

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$eLink = new Link([
			'source' => Link::INVOICE,
			'partner' => Link::STRIPE,
			'invoice' => $eInvoice,
			'amountIncludingVat' => 1.0,
			'validUntil' => date('Y-m-d', \Clock::shift('NOW + 5 DAYS')),
		]);

		LinkLib::getPartners($this->eStructure);

		$queriesGuard = $this->countQueries(fn() => $eInvoice->validate('acceptPaymentLink', 'acceptPaymentUncovered'));
		$queries = $this->countQueries(fn() => LinkLib::create($eLink));

		$this->assertEquals(1, Link::model()->whereInvoice($eInvoice)->count(), 'témoin : le lien est créé');
		$this->assertEquals($queriesGuard + 2, $queries, 'la facture ordinaire ne paie que sa garde, le lien et son adresse');

	}

}
?>

<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le mode de règlement par défaut d'une boutique qui ne demande pas à ses clients d'en choisir un
 * (`shop/configuration:doUpdatePaymentMethod`) : il s'écrit par sa page, et la commande suivante, passée par la page de
 * la boutique, l'attend comme règlement.
 *
 * Décor : deux boutiques de F1 sans choix du règlement, une livraison ouverte dans chacune sur le même catalogue, et le
 * client du décor, qui n'a pas de mode par défaut à lui.
 *
 * Lancement : dev/test package=shop file=ShopPaymentMethod
 */
class ShopPaymentMethodTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	private array $devSendOnly = [];

	public function setUp(): void {

		parent::setUp();

		// La commande confirmée écrit au client et au producteur : rien ne part, les lignes d'e-mail s'annulent avec la transaction
		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testNextOrderCarriesTheMethodOfTheShop(): void {

		$eShop = $this->createShopWithoutChoice('Boutique réglée par virement');
		$eShopOther = $this->createShopWithoutChoice('Boutique sans mode par défaut');

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		if($this->assertDecorPresent($eMethod->notEmpty() and $this->getCustomer()['defaultPaymentMethod']->empty(), 'le virement de F1, et un client sans mode par défaut') === FALSE) {
			return;
		}

		$thrown = $this->post($eShop, $eMethod);
		$this->assertTrue($thrown instanceof \ReloadAction, 'la page enregistre ('.$this->describeThrown($thrown).')');

		$this->assertEquals($eMethod['id'], $this->getMethod($eShop), 'le virement est le mode par défaut de la boutique');
		$this->assertEquals(NULL, $this->getMethod($eShopOther), 'l\'autre boutique reste sans mode par défaut');

		$eCatalog = $this->createCatalog();

		$this->assertEquals([[$eMethod['id'], \payment\Payment::NOT_PAID]], $this->order($eShop, $eCatalog), 'la commande attend un virement');
		$this->assertEquals([], $this->order($eShopOther, $eCatalog), 'celle de l\'autre boutique n\'attend aucun mode de règlement');

	}

	/** Le paiement en ligne est demandé au client pendant sa commande : une boutique qui ne lui demande rien ne peut pas l'attendre. */
	public function testOnlineMethodIsRefused(): void {

		$eShop = $this->createShopWithoutChoice('Boutique réglée en espèces');

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH);
		$eMethodOnline = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::ONLINE_CARD);

		if($this->assertDecorPresent($eMethod->notEmpty() and $eMethodOnline->notEmpty() and $eMethodOnline['online'], 'les espèces et la carte en ligne de F1') === FALSE) {
			return;
		}

		$thrown = $this->post($eShop, $eMethod);
		$this->assertTrue($thrown instanceof \ReloadAction, 'témoin : les espèces s\'enregistrent ('.$this->describeThrown($thrown).')');

		$thrown = $this->post($eShop, $eMethodOnline);
		$this->assertEquals(['Shop::paymentMethod.check'], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), 'la carte en ligne est refusée');
		$this->assertEquals($eMethod['id'], $this->getMethod($eShop), 'et la boutique garde les espèces');

	}

	private function post(Shop $eShop, \payment\Method $eMethod): \Throwable {
		return $this->replayPage('shop/configuration', 'doUpdatePaymentMethod', 'POST', $this->getAdmin(), ['id' => (string)$eShop['id'], 'paymentMethod' => (string)$eMethod['id']]);
	}

	private function getMethod(Shop $eShop): ?int {

		$eMethod = Shop::model()
			->whereId($eShop)
			->getValue('paymentMethod');

		return $eMethod->empty() ? NULL : $eMethod['id'];

	}

	private function createShopWithoutChoice(string $name): Shop {
		return $this->createShop($name, ['hasPayment' => FALSE, 'hasPoint' => FALSE, 'orderMin' => NULL]);
	}

	/** Un catalogue qui propose le produit du décor à 5 €. */
	private function createCatalog(): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog([
			'structure' => $this->eStructure,
			'name' => 'Catalogue '.uniqid(),
			'type' => \catalog\Catalog::PRIVATE,
			'status' => \catalog\Catalog::ACTIVE,
		]);

		// Sans build() : il ne jugerait que le nom saisi
		\catalog\CatalogLib::create($eCatalog);

		// L'offre retrouve son catalogue par un cache par structure (`CatalogCrud::$cache`), lu avant qu'il existe
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		// Sans build() : il jugerait le prix saisi, un nombre positif ici
		\catalog\OfferLib::create(new \catalog\Offer([
			'structure' => $this->eStructure,
			'type' => \catalog\Offer::PRIVATE,
			'catalog' => $eCatalog,
			'product' => $this->getProduct(),
			'price' => 5.0,
			'priceInitial' => NULL,
		]));

		return $eCatalog;

	}

	/**
	 * Une commande du client du décor sur une livraison neuve de la boutique, par la page qui la reçoit.
	 *
	 * @return array<int, array{0: int, 1: string}> Le mode et l'état de chaque règlement de la commande
	 */
	private function order(Shop $eShop, \catalog\Catalog $eCatalog): array {

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => new \DateTimeImmutable(\Clock::datetime())->modify('-1 day')->format('Y-m-d H:i:s'),
			'orderEndAt' => new \DateTimeImmutable(\Clock::datetime())->modify('+2 days')->format('Y-m-d H:i:s'),
			'deliveryDate' => new \DateTimeImmutable(\Clock::date())->modify('+3 days')->format('Y-m-d'),
			'points' => [],
			'catalogs' => [$eCatalog['id']],
			'source' => 'date-catalog',
		]);

		// Sans build() : il jugerait les dates de commande et de livraison saisies, que le test fixe à des valeurs valides
		DateLib::create($eDate);

		$eUser = $this->getUser();

		// La page demande un téléphone au client avant sa première commande. Sans build() : il ne refuserait ce numéro qu'à un
		// administrateur, que ce client n'est pas
		\user\User::model()->update($eUser, ['phone' => '0600000000']);

		$thrown = $this->replayPage('shop/public', '/shop/public/{fqn}/{date}/:doCreateSale', 'POST', \user\UserLib::getById($eUser['id']), [
			'products' => [$this->getProduct()['id'] => ['number' => '4']],
			'shopPoint' => '',
		], ['fqn' => $eShop['fqn'], 'date' => (string)$eDate['id']]);

		$eSale = \selling\Sale::model()
			->select(['id', 'preparationStatus'])
			->whereShopDate($eDate)
			->get();

		if($this->assertTrue($eSale->notEmpty() and $eSale['preparationStatus'] === \selling\Sale::CONFIRMED, 'la commande est confirmée ('.$this->describeThrown($thrown).')') === FALSE) {
			return [];
		}

		return \payment\Payment::model()
			->select(['method', 'status'])
			->whereSale($eSale)
			->getCollection()
			->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['method']['id'], $ePayment['status']]);

	}

}
?>

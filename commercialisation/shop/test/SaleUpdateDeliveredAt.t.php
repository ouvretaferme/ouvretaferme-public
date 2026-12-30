<?php
namespace shop;

/**
 * Une commande passée sur un créneau sans date de livraison est datée du jour de sa création. Modifiée un autre jour
 * par le client, elle garde cette date, et les lignes qu'elle recrée la portent aussi : jusqu'au 20/12/2026,
 * `SaleLib::buildReference()` posait la date du jour sur la commande en mémoire, qui sert de référence à ses lignes,
 * et la vente se retrouvait avec deux dates, la sienne en base et celle de la modification sur ses lignes.
 *
 * Décor : la boutique de particuliers du décor (`CatalogFixtureTest::getShop()`), un créneau sans date de livraison
 * sur un catalogue de la transaction, un compte fictif en `example.org`.
 *
 * Lancement : dev/test package=shop file=SaleUpdateDeliveredAt
 */
class SaleUpdateDeliveredAtTest extends \catalog\CatalogFixtureTest {

	private Shop $eShop;
	private \user\User $eUser;

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	public function init(): void {

		parent::init();

		// La commande et sa modification notifient le client : rien ne part, les lignes d'e-mail s'annulent avec la transaction
		\mail\MailSetting::$devSendOnly = [];

	}

	public function setUp(): void {

		parent::setUp();

		$this->eShop = $this->getShop();

		$this->eUser = new \user\User([
			'type' => \user\User::PRIVATE,
			'firstName' => 'Décor',
			'lastName' => 'Client',
			'email' => 'shop-update-delivered-'.uniqid().'@example.org',
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => TRUE,
		]);

		\user\UserLib::create($this->eUser);

		$this->eUser = \user\UserLib::getById($this->eUser['id']);

		\user\ConnectionLib::setOnline($this->eUser);

	}

	public function testUpdatedOrderKeepsItsDateOnItsItems(): void {

		$this->setClock('2026-12-01 10:00:00');

		$eDate = $this->createDate();

		$eSale = $this->order($eDate);

		$this->assertEquals('2026-12-01', $eSale['deliveredAt'], 'la commande est datée du jour de sa création');
		$this->assertItemsAreDated($eSale, '2026-12-01');

		$this->setClock('2026-12-03 10:00:00');

		$eDateUpdate = $this->reloadDate($eDate);
		$eDateUpdate['cOffer'] = \catalog\OfferLib::getByDate($eDateUpdate, $eSale['customer'], cSaleExclude: new \Collection([$eSale]), withIngredients: TRUE, public: TRUE);

		$eSaleUpdate = $this->getSale($eSale)->merge([
			'shop' => $this->eShop,
			'shopDate' => $eDateUpdate,
			'cItem' => $this->getItems($eSale)
		]);

		$_POST = ['products' => [
			$this->getProduct()['id'] => ['number' => 10],
			$this->getProductOther()['id'] => ['number' => 2]
		], 'shopPoint' => ''];

		$fw = new \FailWatch();
		$eSaleUpdate->build(['productsBasket', 'shopPoint'], $_POST);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		SaleLib::updateForShop($eSaleUpdate, new \Collection([$this->eStructure['id'] => $eSaleUpdate]), $this->eUser, []);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$this->assertEquals('2026-12-01', $this->getSale($eSale)['deliveredAt'], 'la commande modifiée garde sa date');
		$this->assertEquals(2, $this->getItems($eSale)->count(), 'la commande modifiée porte ses deux lignes');
		$this->assertItemsAreDated($eSale, '2026-12-01');

	}

	private function assertItemsAreDated(\selling\Sale $eSale, string $date): void {

		foreach($this->getItems($eSale) as $eItem) {
			$this->assertEquals($date, $eItem['deliveredAt'], 'la ligne du produit '.$eItem['product']['id'].' porte la date de sa vente');
		}

	}

	private function createDate(): Date {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);

		$fw = new \FailWatch();
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Boutique sans date '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		\catalog\CatalogLib::create($eCatalog);

		// Offer::getSelection() résout le catalogue par un cache par structure (CatalogCrud::$cache)
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		foreach([$this->getProduct(), $this->getProductOther()] as $eProduct) {

			\catalog\OfferLib::create(new \catalog\Offer([
				'structure' => $this->eStructure,
				'type' => \catalog\Offer::PRIVATE,
				'catalog' => $eCatalog,
				'product' => $eProduct,
				'price' => 3.0,
				'priceInitial' => NULL
			]));

		}

		$eDate = new Date([
			'shop' => $this->eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => '2026-11-30 00:00:00',
			'orderEndAt' => '2026-12-31 00:00:00',
			'deliveryDate' => NULL,
			'points' => [],
			'catalogs' => [$eCatalog['id']],
			'source' => 'date-catalog'
		]);

		DateLib::create($eDate);

		return $this->reloadDate($eDate);

	}

	private function reloadDate(Date $eDate): Date {

		$eDate = DateLib::getById($eDate['id']);
		$eDate['shop'] = $this->eShop;
		$eDate['structure'] = $this->eStructure;
		$eDate['ccPoint'] = new \Collection();

		return $eDate;

	}

	/** Rejoue :doCreateSale : build() du panier, puis `SaleLib::createForShop()`, au nom du compte. */
	private function order(Date $eDate): \selling\Sale {

		$eDate['cOffer'] = \catalog\OfferLib::getByDate($eDate, new \selling\Customer(), withIngredients: TRUE, public: TRUE);

		$eSaleCreate = new \selling\Sale([
			'shop' => $this->eShop,
			'shopDate' => $eDate,
			'shopShared' => FALSE,
			'cItem' => new \Collection()
		]);

		$_POST = ['products' => [$this->getProduct()['id'] => ['number' => 10]], 'shopPoint' => ''];

		$fw = new \FailWatch();
		$eSaleCreate->build(['productsBasket', 'shopPoint'], $_POST);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		SaleLib::createForShop($eSaleCreate, $this->eUser, []);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$eCustomer = \selling\CustomerLib::getByUserAndStructure($this->eUser, $this->eStructure);

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDate)
			->whereCustomer($eCustomer)
			->get();

	}

	private function getSale(\selling\Sale $eSale): \selling\Sale {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale['id'])
			->get();

	}

	private function getItems(\selling\Sale $eSale): \Collection {

		return \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale($eSale)
			->whereIngredientOf(NULL)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'product');

	}

}

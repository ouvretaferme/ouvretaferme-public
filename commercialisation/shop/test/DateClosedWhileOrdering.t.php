<?php
namespace shop;

/**
 * La livraison se ferme, s'annule ou perd un produit pendant que le client valide son panier : la page a jugé la commande
 * avant que le vendeur n'écrive, et l'enregistrement la rejuge derrière le verrou de la date.
 *
 * Ce qui s'y prouve :
 *  1. une livraison mise hors ligne entre le panier et l'enregistrement ne prend plus de commande, en boutique personnelle
 *     comme en boutique collective, et rien ne s'écrit ;
 *  2. l'heure de fin des commandes, avancée entre-temps, se relit de même ;
 *  3. un produit retiré de la vente refuse la commande entière, et le panier le dit ;
 *  4. un catalogue retiré de la livraison retire ses produits ;
 *  5. une boutique sans livraison suit la même règle ;
 *  6. la commande d'une livraison ouverte passe, produit de la date ou d'un catalogue ;
 *  7. une commande annulée pendant que son client la modifie reste annulée, avec ce qu'elle portait ;
 *  8. la vente qu'un producteur annule seul, dans une commande collective qui garde les autres, n'est pas rouverte non plus ;
 *  9. un produit retiré de la vente, ou son catalogue de la livraison, refuse la modification entière ;
 * 10. une commande restée ouverte se modifie ;
 * 11. le client lit une seule phrase sur une livraison sans produit, avec ou sans date de livraison.
 *
 * Décor : une boutique et sa livraison dans trois jours, un produit à 12 €, dix disponibles.
 *
 * Lancement : dev/test package=shop file=DateClosedWhileOrdering
 */
class DateClosedWhileOrderingTest extends ShopSharedFixtureTest {

	private \user\User $eUserCustomer;

	public function init(): void {

		parent::init();

		\mail\MailSetting::$devSendOnly = [];

		$this->eUserCustomer = \user\UserLib::getById($this->getAdmin()['id'], \user\User::getSelection());

	}

	public function testADeliveryTakenOfflineTakesNoOrder(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $shared) {

			[$eDate, $eSaleCreate, $cOffer] = $this->basketScene($shared);

			$this->takeOffline($eDate);

			$this->assertOrderRefused($eSaleCreate, 'Date::order.closed', $cOffer, $shared ? 'boutique collective' : 'boutique personnelle');

		}

	}

	public function testTheEndOfOrdersIsReadAgain(): void {

		[$eDate, $eSaleCreate, $cOffer] = $this->basketScene();

		$eDateClosed = DateLib::getById($eDate['id']);
		$eDateClosed['orderEndAt'] = date('Y-m-d H:i:s', \Clock::shift('-1 minute'));

		DateLib::update($eDateClosed, ['orderEndAt']);

		$this->assertOrderRefused($eSaleCreate, 'Date::order.closed', $cOffer, 'heure de fin passée');

	}

	public function testAProductTakenOffSaleRefusesTheOrder(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $shared) {

			[, $eSaleCreate, $cOffer] = $this->basketScene($shared);

			$this->takeOffSale($cOffer->last());

			$this->assertOrderRefused($eSaleCreate, 'Sale::productsBasket.check', $cOffer, $shared ? 'boutique collective' : 'boutique personnelle');

		}

	}

	public function testACatalogTakenOutOfTheDeliveryTakesItsProducts(): void {

		[$eDate, $eSaleCreate, $cOffer] = $this->basketScene(catalog: TRUE);

		DateLib::updateCatalog(DateLib::getById($eDate['id']), $cOffer->first()['catalog'], FALSE);

		$this->assertOrderRefused($eSaleCreate, 'Sale::productsBasket.check', $cOffer, 'catalogue retiré');

	}

	public function testASaleWithoutDeliveryFollowsTheSameRule(): void {

		[$eDate, $eSaleCreate, $cOffer] = $this->basketScene(days: NULL);

		$this->takeOffline($eDate);

		$this->assertOrderRefused($eSaleCreate, 'Date::order.closed', $cOffer, 'vente sans livraison');

	}

	public function testAnOpenDeliveryTakesTheOrder(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach([
			'boutique personnelle' => ['shared' => FALSE, 'catalog' => FALSE, 'days' => 3],
			'boutique collective' => ['shared' => TRUE, 'catalog' => FALSE, 'days' => 3],
			'produit d\'un catalogue' => ['shared' => FALSE, 'catalog' => TRUE, 'days' => 3],
			'vente sans livraison' => ['shared' => FALSE, 'catalog' => FALSE, 'days' => NULL]
		] as $case => ['shared' => $shared, 'catalog' => $catalog, 'days' => $days]) {

			[$eDate, $eSaleCreate, $cOffer] = $this->basketScene($shared, $catalog, $days);

			$fw = new \FailWatch();

			$url = SaleLib::createForShop($eSaleCreate, $this->eUserCustomer, []);

			$this->assertTrue($fw->ok(), $case.' : aucun refus '.json_encode($fw->get()));
			$this->assertTrue($url !== NULL, $case.' : la commande mène à la suite');
			$this->assertEquals($shared ? 3 : 1, $this->countSales($eDate), $case.' : la commande est enregistrée');
			$this->assertEquals([9.0], array_values(array_unique($this->getAvailable($cOffer))), $case.' : le stock baisse');

			$this->releaseCustomer();

		}

	}

	public function testACanceledOrderStaysCanceledWhileItsCustomerModifiesIt(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $shared) {

			$case = $shared ? 'boutique collective' : 'boutique personnelle';

			[$eSaleReference, $cSaleExisting, $cOffer] = $this->modificationScene($shared);

			// L'annulation d'une livraison annule ses commandes, et celle d'une vente fille réaligne sa commande
			\selling\SaleLib::updatePreparationStatusCollection(
				$this->readSales($cSaleExisting),
				\selling\Sale::CANCELED
			);

			$this->assertEquals(\selling\Sale::CANCELED, $this->getSale($eSaleReference)['preparationStatus'], $case.' : la commande est annulée avant l\'envoi du client');

			$availableBefore = $this->getAvailable($cOffer);

			$url = SaleLib::updateForShop($eSaleReference, $cSaleExisting, $this->eUserCustomer, []);

			$this->assertEquals(ShopUi::confirmationUrl($eSaleReference['shop'], $eSaleReference['shopDate'], $eSaleReference), $url, $case.' : le client arrive sur sa commande annulée');
			$this->assertEquals(\selling\Sale::CANCELED, $this->getSale($eSaleReference)['preparationStatus'], $case.' : la commande reste annulée');
			$this->assertEquals([\selling\Sale::CANCELED], array_values(array_unique($this->readSales($cSaleExisting)->getColumn('preparationStatus'))), $case.' : ses ventes aussi');
			$this->assertEquals([1.0], $this->getNumbers($cSaleExisting), $case.' : elle garde ce qu\'elle portait');
			$this->assertEquals($availableBefore, $this->getAvailable($cOffer), $case.' : le stock ne bouge pas');

			$this->releaseCustomer();

		}

	}

	public function testASaleCanceledByItsProducerIsNotReopened(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		[$eSaleReference, $cSaleExisting, $cOffer] = $this->modificationScene(TRUE);

		$eSaleCanceled = $cSaleExisting[$this->eStructureA['id']];

		\selling\SaleLib::updatePreparationStatusCollection(
			$this->readSales(new \Collection([$eSaleCanceled])),
			\selling\Sale::CANCELED
		);

		$this->assertEquals(\selling\Sale::CONFIRMED, $this->getSale($eSaleReference)['preparationStatus'], 'la commande garde l\'autre producteur');

		$availableBefore = $this->getAvailable($cOffer);

		$fw = new \FailWatch();

		$url = SaleLib::updateForShop($eSaleReference, $cSaleExisting, $this->eUserCustomer, []);

		$this->assertEquals(NULL, $url, 'la modification est refusée');
		$this->assertTrue($fw->has('Sale::productsBasket.check'), 'le client revoit son panier '.json_encode($fw->get()));
		$this->assertEquals(\selling\Sale::CANCELED, $this->getSale($eSaleCanceled)['preparationStatus'], 'la vente annulée le reste');
		$this->assertEquals(\selling\Sale::CONFIRMED, $this->getSale($cSaleExisting[$this->eStructureB['id']])['preparationStatus'], 'l\'autre vente reste confirmée');
		$this->assertEquals([1.0], $this->getNumbers($cSaleExisting), 'aucune quantité ne change');
		$this->assertEquals($availableBefore, $this->getAvailable($cOffer), 'le stock ne bouge pas');

	}

	public function testACatalogTakenOutOfTheDeliveryRefusesTheModification(): void {

		[$eSaleReference, $cSaleExisting, $cOffer] = $this->modificationScene(FALSE, TRUE);

		DateLib::updateCatalog(DateLib::getById($eSaleReference['shopDate']['id']), $cOffer->first()['catalog'], FALSE);

		$fw = new \FailWatch();

		$url = SaleLib::updateForShop($eSaleReference, $cSaleExisting, $this->eUserCustomer, []);

		$this->assertEquals(NULL, $url, 'la modification est refusée');
		$this->assertTrue($fw->has('Sale::productsBasket.check'), 'le client revoit son panier '.json_encode($fw->get()));
		$this->assertEquals([1.0], $this->getNumbers($cSaleExisting), 'la commande garde ses quantités');

	}

	public function testAProductTakenOffSaleRefusesTheModification(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach([FALSE, TRUE] as $shared) {

			$case = $shared ? 'boutique collective' : 'boutique personnelle';

			[$eSaleReference, $cSaleExisting, $cOffer] = $this->modificationScene($shared);

			$this->takeOffSale($cOffer->last());

			$fw = new \FailWatch();

			$url = SaleLib::updateForShop($eSaleReference, $cSaleExisting, $this->eUserCustomer, []);

			$this->assertEquals(NULL, $url, $case.' : la modification est refusée');
			$this->assertTrue($fw->has('Sale::productsBasket.check'), $case.' : le panier dit le produit '.json_encode($fw->get()));
			$this->assertEquals([1.0], $this->getNumbers($cSaleExisting), $case.' : la commande garde ses quantités');
			$this->assertEquals([9.0], array_values(array_unique($this->getAvailable($cOffer))), $case.' : le stock ne bouge pas');

			$this->releaseCustomer();

		}

	}

	public function testAnOpenOrderIsModified(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach([
			'boutique personnelle' => ['shared' => FALSE, 'catalog' => FALSE],
			'boutique collective' => ['shared' => TRUE, 'catalog' => FALSE],
			'produit d\'un catalogue' => ['shared' => FALSE, 'catalog' => TRUE]
		] as $case => ['shared' => $shared, 'catalog' => $catalog]) {

			[$eSaleReference, $cSaleExisting, $cOffer] = $this->modificationScene($shared, $catalog);

			$fw = new \FailWatch();

			$url = SaleLib::updateForShop($eSaleReference, $cSaleExisting, $this->eUserCustomer, []);

			$this->assertTrue($fw->ok() and $url !== NULL, $case.' : aucun refus '.json_encode($fw->get()));
			$this->assertEquals([2.0], $this->getNumbers($cSaleExisting), $case.' : les quantités passent à deux');
			$this->assertEquals([8.0], array_values(array_unique($this->getAvailable($cOffer))), $case.' : le stock suit');

			$this->releaseCustomer();

		}

	}

	public function testADeliveryWithoutProductSaysOneSentence(): void {

		$eShop = $this->createShop();

		foreach([
			3 => s("Aucun produit n'est en vente pour cette livraison."),
			0 => s("Aucun produit n'est en vente pour le moment.")
		] as $days => $sentence) {

			$eDate = DateLib::getById($this->createDate($eShop, $days ?: NULL)['id']);

			\catalog\OfferLib::applyIndexing($eShop, $eDate, new \Collection());

			$h = new \catalog\OfferUi()->getList($eShop, $eDate, new \selling\Sale(), new \Collection(), 0.0, new \Collection(), NULL, TRUE, NULL);

			$this->assertEquals($sentence, html_entity_decode(trim(strip_tags($h)), ENT_QUOTES), ($days ? 'avec' : 'sans').' livraison');

		}

	}

	/**
	 * Le panier jugé par la page, prêt à s'enregistrer : la livraison telle que la page l'a lue, un produit par structure.
	 */
	private function basketScene(bool $shared = FALSE, bool $catalog = FALSE, ?int $days = 3): array {

		$eShop = $shared ? $this->createSharedShop() : $this->createShop();
		$cStructure = $shared ?
			new \Collection([$this->eStructureA['id'] => $this->eStructureA, $this->eStructureB['id'] => $this->eStructureB]) :
			new \Collection([$this->eStructure['id'] => $this->eStructure]);

		$eDate = $this->createDate($eShop, $days);

		$cOffer = new \Collection();

		foreach($cStructure as $eStructure) {
			$cOffer[] = $this->createOfferAvailable($eStructure, $eDate, $catalog);
		}

		$eShop = ShopLib::getById($eShop['id']);
		$eShop['structure'] = \structure\StructureLib::getById($eShop['structure']);
		$eShop['cStructure'] = $cStructure;

		if($shared) {
			$eShop['cShare'] = ShareLib::getByShop($eShop);
		}

		$eDate = DateLib::getById($eDate['id']);

		$eSaleCreate = new \selling\Sale([
			'shop' => $eShop,
			'shopDate' => $eDate,
			'shopShared' => $shared,
			'shopPoint' => new Point(),
			'type' => $eDate['type'],
			'basket' => $this->basket($cOffer, 1.0)
		]);
		$eSaleCreate['taxes'] = $eSaleCreate->getTaxesFromType();

		return [$eDate, $eSaleCreate, $cOffer];

	}

	/** Une commande d'un produit par structure, que son client passe à deux : la page l'a lue confirmée. */
	private function modificationScene(bool $shared, bool $catalog = FALSE): array {

		[$eDate, $eSaleCreate, $cOffer] = $this->basketScene($shared, $catalog);

		SaleLib::createForShop($eSaleCreate, $this->eUserCustomer, []);

		$cSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDate)
			->getCollection();

		$eSaleReference = $shared ? $cSale->find(fn(\selling\Sale $eSale) => $eSale['profile'] === \selling\Sale::SHARED)->first() : $cSale->first();

		$cSaleExisting = new \Collection();

		foreach($cSale as $eSale) {
			if($eSale['profile'] === \selling\Sale::SALE) {
				$cSaleExisting[$eSale['structure']['id']] = $eSale;
			}
		}

		$eSaleReference->merge([
			'shop' => $eSaleCreate['shop'],
			'shopDate' => $eDate,
			'shopPoint' => new Point(),
			'basket' => $this->basket($cOffer, 2.0)
		]);

		return [$eSaleReference, $cSaleExisting, $cOffer];

	}

	private function basket(\Collection $cOffer, float $number): array {

		$basket = [];

		foreach($cOffer as $eOffer) {
			$basket[$eOffer['product']['id']] = ['offer' => $eOffer, 'number' => $number];
		}

		return $basket;

	}

	private function createOfferAvailable(\structure\Structure $eStructure, Date $eDate, bool $catalog): \catalog\Offer {

		$eProduct = new \product\Product([
			'structure' => $eStructure,
			'name' => 'zzTest produit '.uniqid(),
			'profile' => \product\Product::OTHER,
			'distribution' => \product\Product::PRODUCTION,
			'pro' => FALSE,
			'private' => TRUE,
			'privatePrice' => 12.0,
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			'vat' => \product\ProductSetting::getStartVat($eStructure),
			'discountable' => TRUE,
			'duplicateOf' => new \product\Product()
		]);

		\product\ProductLib::create($eProduct);

		$eOffer = new \catalog\Offer([
			'structure' => $eStructure,
			'type' => $eDate['type'],
			'date' => $eDate,
			'catalog' => new \catalog\Catalog(),
			'product' => \product\ProductLib::getById($eProduct['id']),
			'packaging' => NULL,
			'price' => 12.0,
			'priceInitial' => NULL,
			'priceSteps' => []
		]);

		// Sans build(), pour la raison que donne `SaleSharedCancelTest::createProducerOffer()`
		\catalog\OfferLib::create($eOffer);

		// Sans build() : le décor pose le stock et le catalogue que le vendeur aurait saisis, les bornes du formulaire ne sont pas en cause ici
		\catalog\Offer::model()->update($eOffer, ['available' => 10.0]);

		if($catalog) {

			$eCatalog = $this->createCatalog($eStructure);

			// Une offre de catalogue ne porte ni date ni boutique
			\catalog\Offer::model()->update($eOffer, ['catalog' => $eCatalog, 'date' => new Date(), 'shop' => new Shop()]);

			DateLib::updateCatalog(DateLib::getById($eDate['id']), $eCatalog, TRUE);

			$eOffer['catalog'] = $eCatalog;
			$eOffer['date'] = new Date();

		}

		return $eOffer;

	}

	private function createCatalog(\structure\Structure $eStructure): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog(['structure' => $eStructure]);

		$fw = new \FailWatch();
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'zzTest catalogue '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM]);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		\catalog\CatalogLib::create($eCatalog);

		// `Offer::getSelection()` résout le catalogue par un cache par structure
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		return $eCatalog;

	}

	/** Le vendeur met la livraison hors ligne, comme l'annulation d'une distribution le fait. */
	private function takeOffline(Date $eDate): void {

		$eDateOffline = DateLib::getById($eDate['id']);
		$eDateOffline['status'] = Date::INACTIVE;

		DateLib::update($eDateOffline, ['status']);

	}

	private function takeOffSale(\catalog\Offer $eOffer): void {

		// Sans build() ni Lib : le vendeur décoche le produit, et seule la ligne en base change, comme depuis une autre page
		\catalog\Offer::model()->update($eOffer, ['status' => \catalog\Offer::INACTIVE]);

		$eOffer['status'] = \catalog\Offer::ACTIVE;

	}

	private function assertOrderRefused(\selling\Sale $eSaleCreate, string $refusal, \Collection $cOffer, string $case): void {

		$eDate = $eSaleCreate['shopDate'];

		$fw = new \FailWatch();

		$url = SaleLib::createForShop($eSaleCreate, $this->eUserCustomer, []);

		$this->assertEquals(NULL, $url, $case.' : la commande est refusée');
		$this->assertTrue($fw->has($refusal), $case.' : le client lit '.$refusal.', reçu '.json_encode($fw->get()));
		$this->assertTrue((string)$fw !== '', $case.' : le refus a sa phrase');
		$this->assertEquals(0, $this->countSales($eDate), $case.' : aucune vente ne s\'écrit');
		$this->assertEquals(0, \selling\Item::model()->whereShopDate($eDate)->count(), $case.' : aucune ligne ne s\'écrit');
		$this->assertEquals([10.0], array_values(array_unique($this->getAvailable($cOffer))), $case.' : le stock ne bouge pas');

		$this->releaseCustomer();

	}

	// Une fiche client par structure et par utilisateur : la commande suivante du même client en crée de nouvelles
	private function releaseCustomer(): void {

		\selling\Customer::model()
			->whereUser($this->eUserCustomer)
			->update(['user' => NULL]);

	}

	private function getSale(\selling\Sale $eSale): \selling\Sale {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale['id'])
			->get();

	}

	private function countSales(Date $eDate): int {

		return \selling\Sale::model()
			->whereShopDate($eDate)
			->count();

	}

	private function readSales(\Collection $cSale): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId('IN', $cSale)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/** Les quantités des ventes, sans répétition. */
	private function getNumbers(\Collection $cSale): array {

		return array_values(array_unique(\selling\Item::model()
			->select('id', 'number')
			->whereSale('IN', $cSale)
			->getCollection()
			->getColumn('number')));

	}

	private function getAvailable(\Collection $cOffer): array {

		return \catalog\Offer::model()
			->select('id', 'available')
			->whereId('IN', $cOffer)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('available');

	}

}

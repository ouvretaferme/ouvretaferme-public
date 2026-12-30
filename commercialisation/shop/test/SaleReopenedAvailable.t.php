<?php
namespace shop;

/**
 * La fermeture d'une commande rend ses articles au disponible de la boutique, et la commande qui revient les reprend. Sans
 * cela, le vendeur qui confirme une commande expirée vend deux fois les mêmes produits.
 *
 * Ce qui s'y prouve :
 *  1. une commande expirée que le vendeur confirme reprend le disponible, qu'il soit porté par le produit de la livraison,
 *     par un catalogue ou par le stock du produit ;
 *  2. fermée avec sa livraison après avoir expiré, elle le reprend aussi ;
 *  3. annulée par son client, elle le reprend une seule fois, au brouillon comme confirmée ;
 *  4. annulée par le vendeur, qui n'a rien rendu, elle ne le prend pas une seconde fois, même si elle avait expiré avant ;
 *  5. un panier confirmé garde ce qu'il avait pris ;
 *  6. un stock devenu trop bas tombe à zéro et la commande revient ;
 *  7. le producteur que le client retire de sa commande collective retrouve son disponible.
 *
 * Décor : trois unités commandées sur les dix d'un produit à 12 €, dans une boutique et sa livraison dans trois jours.
 *
 * Lancement : dev/test package=shop file=SaleReopenedAvailable
 */
class SaleReopenedAvailableTest extends ShopSharedFixtureTest {

	/** Ce qui porte le disponible : le produit de la livraison, le catalogue, le stock du produit. */
	const DATE = 'date';
	const CATALOG = 'catalogue';
	const STOCK = 'stock';

	private \user\User $eUserCustomer;

	public function init(): void {

		parent::init();

		\mail\MailSetting::$devSendOnly = [];

		$this->eUserCustomer = \user\UserLib::getById($this->getAdmin()['id'], \user\User::getSelection());

	}

	public function testAnExpiredOrderTakesItsProductsBack(): void {

		foreach([self::DATE, self::CATALOG, self::STOCK] as $availability) {

			$scene = $this->order($availability);
			$this->assertAvailable(7.0, $scene, $availability.' : la commande prend trois produits');

			$this->expire($scene);
			$this->assertAvailable(10.0, $scene, $availability.' : l\'expiration les rend');

			$this->updateBySeller($scene, \selling\Sale::CONFIRMED);
			$this->assertAvailable(7.0, $scene, $availability.' : la commande confirmée les reprend');

			$this->releaseCustomer();

		}

	}

	public function testAnExpiredOrderClosedWithItsDeliveryTakesItsProductsBack(): void {

		$scene = $this->order(self::STOCK);
		$this->expire($scene);

		\user\ConnectionLib::setOnline(new \user\User());
		DateLib::close(DateLib::getById($scene['eDate']['id']));

		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($scene), 'la fermeture de la livraison annule la commande expirée');
		$this->assertAvailable(10.0, $scene, 'elle ne rend rien une seconde fois');

		$this->updateBySeller($scene, \selling\Sale::CONFIRMED);
		$this->assertAvailable(7.0, $scene, 'la commande confirmée reprend ses produits');

	}

	public function testAnOrderCanceledByItsCustomerTakesItsProductsBackOnce(): void {

		$scene = $this->order(self::STOCK, basket: FALSE);

		\user\ConnectionLib::setOnline($this->eUserCustomer);
		SaleLib::cancelForShop($scene['eShop'], $scene['eDate'], $scene['eSale'], new \Collection([$scene['eSale']]));

		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($scene), 'le client annule sa commande');
		$this->assertAvailable(10.0, $scene, 'l\'annulation du client rend les produits');

		$this->updateBySeller($scene, \selling\Sale::DRAFT);
		$this->assertAvailable(7.0, $scene, 'la commande au brouillon les reprend, comme une vente saisie');

		$this->updateBySeller($scene, \selling\Sale::CONFIRMED);
		$this->assertAvailable(7.0, $scene, 'et ne les prend pas deux fois en se confirmant');

	}

	public function testAnOrderCanceledByTheSellerTakesNothingBack(): void {

		$scene = $this->order(self::STOCK);

		$this->expire($scene);
		$this->updateBySeller($scene, \selling\Sale::CONFIRMED);

		$this->updateBySeller($scene, \selling\Sale::CANCELED);
		$this->assertAvailable(7.0, $scene, 'l\'annulation du vendeur ne rend rien');

		$this->updateBySeller($scene, \selling\Sale::CONFIRMED);
		$this->assertAvailable(7.0, $scene, 'la commande confirmée de nouveau ne prend rien de plus');

	}

	public function testAConfirmedBasketKeepsItsProducts(): void {

		$scene = $this->order(self::STOCK);

		$this->updateBySeller($scene, \selling\Sale::CONFIRMED);
		$this->assertAvailable(7.0, $scene, 'le panier confirmé garde les produits qu\'il avait pris');

	}

	public function testAStockTooLowDoesNotHoldTheOrder(): void {

		$scene = $this->order(self::STOCK);
		$this->expire($scene);

		\product\StockLib::set($this->getProduct($scene), 1.0);

		$this->updateBySeller($scene, \selling\Sale::CONFIRMED);
		$this->assertAvailable(0.0, $scene, 'le stock tombe à zéro');

	}

	public function testAProducerRemovedFromTheOrderGetsItsProductsBack(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$scene = $this->order(self::DATE, shared: TRUE, basket: FALSE);

		$this->assertEquals([7.0, 7.0], $this->getAvailable($scene), 'la commande prend trois produits à chaque producteur');

		$cSale = $this->getSales($scene);
		$eSaleReference = $cSale->find(fn(\selling\Sale $eSale) => $eSale['profile'] === \selling\Sale::SHARED)->first();
		$cSaleExisting = new \Collection();

		foreach($cSale->find(fn(\selling\Sale $eSale) => $eSale['profile'] === \selling\Sale::SALE) as $eSale) {
			$cSaleExisting[$eSale['structure']['id']] = $eSale;
		}

		$eSaleReference->merge([
			'shop' => $scene['eShop'],
			'shopDate' => $scene['eDate'],
			'shopPoint' => new Point(),
			'basket' => $this->basket(new \Collection([$scene['cOffer']->first()]), 3.0)
		]);

		$fw = new \FailWatch();

		\user\ConnectionLib::setOnline($this->eUserCustomer);
		SaleLib::updateForShop($eSaleReference, $cSaleExisting, $this->eUserCustomer, []);

		$this->assertTrue($fw->ok(), 'le client modifie sa commande '.json_encode($fw->get()));
		$this->assertEquals([7.0, 10.0], $this->getAvailable($scene), 'le producteur retiré retrouve ses produits, l\'autre garde les siens pris');

		$scene['eSale'] = $cSaleExisting[$this->eStructureB['id']];
		$this->assertEquals(\selling\Sale::CANCELED, $this->getStatus($scene), 'sa vente est annulée');

		$this->updateBySeller($scene, \selling\Sale::CONFIRMED);
		$this->assertEquals([7.0, 7.0], $this->getAvailable($scene), 'elle les reprend si le producteur la confirme');

	}

	// ---- Les gestes

	/**
	 * Le passage de la tâche `SaleLib::cancelExpired()` sur le panier du cas. La tâche parcourt tout le parc : le cas
	 * n'expire que ce qu'il a créé.
	 */
	private function expire(array $scene): void {

		// Sans build() : l'échéance se pose à la commande, et le cas ne peut pas attendre qu'elle passe
		\selling\Sale::model()->update($scene['eSale'], ['expiresAt' => date('Y-m-d H:i:s', \Clock::shift('-1 hour'))]);

		$sharedExpired = [];

		new \ReflectionMethod(SaleLib::class, 'cancelExpiredSale')->invokeArgs(NULL, [$scene['eSale'], &$sharedExpired]);

		$this->assertEquals(\selling\Sale::EXPIRED, $this->getStatus($scene), 'le panier expire');

	}

	private function updateBySeller(array $scene, string $preparationStatus): void {

		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

		$fw = new \FailWatch();

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->getSale($scene)]), $preparationStatus);

		$this->assertTrue($fw->ok(), 'le vendeur n\'est pas refusé '.json_encode($fw->get()));
		$this->assertEquals($preparationStatus, $this->getStatus($scene), 'la vente prend l\'état demandé par le vendeur');

	}

	// ---- Décor

	/** La commande d'un client, un produit par structure. Au panier, elle attend le règlement de son client. */
	private function order(string $availability, bool $shared = FALSE, bool $basket = TRUE): array {

		$cStructure = $shared ?
			new \Collection([$this->eStructureA['id'] => $this->eStructureA, $this->eStructureB['id'] => $this->eStructureB]) :
			new \Collection([$this->eStructure['id'] => $this->eStructure]);

		// La fiche client avant la boutique et le stock : elle verrouille le compteur de clients de la structure, eux ses
		// fonctionnalités, et les tests des abonnements prennent les deux verrous dans cet ordre. La structure qui tient
		// une boutique collective en crée une aussi, pour la commande de tous les producteurs.
		foreach([$this->eStructure, ...($shared ? [$this->eStructureA, $this->eStructureB] : [])] as $eStructure) {
			ShopLib::getOrAutocreateCustomer($this->eUserCustomer, $eStructure);
		}

		$eShop = $shared ? $this->createSharedShop() : $this->createShop();

		$eDate = $this->createDate($eShop, 3);

		$cOffer = new \Collection();

		foreach($cStructure as $eStructure) {
			$cOffer[] = $this->createOfferAvailable($eStructure, $eDate, $availability);
		}

		$eShop = ShopLib::getById($eShop['id']);
		$eShop['structure'] = \structure\StructureLib::getById($eShop['structure']);
		$eShop['cStructure'] = $cStructure;
		$eShop['hasPayment'] = $basket;

		if($shared) {
			$eShop['cShare'] = ShareLib::getByShop($eShop);
		}

		$scene = [
			'eShop' => $eShop,
			'eDate' => DateLib::getById($eDate['id']),
			'cOffer' => $cOffer
		];

		$eSaleCreate = new \selling\Sale([
			'shop' => $eShop,
			'shopDate' => $scene['eDate'],
			'shopShared' => $shared,
			'shopPoint' => new Point(),
			'type' => $scene['eDate']['type'],
			'basket' => $this->basket($cOffer, 3.0)
		]);
		$eSaleCreate['taxes'] = $eSaleCreate->getTaxesFromType();

		$fw = new \FailWatch();

		\user\ConnectionLib::setOnline($this->eUserCustomer);
		SaleLib::createForShop($eSaleCreate, $this->eUserCustomer, []);

		$this->assertTrue($fw->ok(), 'la commande est enregistrée '.json_encode($fw->get()));

		$scene['eSale'] = $this->getSales($scene)->first();

		$this->assertEquals($basket ? \selling\Sale::BASKET : \selling\Sale::CONFIRMED, $this->getStatus($scene), 'la commande attend son règlement, ou nait confirmée');

		return $scene;

	}

	private function basket(\Collection $cOffer, float $number): array {

		$basket = [];

		foreach($cOffer as $eOffer) {
			$basket[$eOffer['product']['id']] = ['offer' => $eOffer, 'number' => $number];
		}

		return $basket;

	}

	private function createOfferAvailable(\structure\Structure $eStructure, Date $eDate, string $availability): \catalog\Offer {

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

		if($availability === self::STOCK) {
			\product\StockLib::enable($eProduct);
			\product\StockLib::set($eProduct, 10.0);
		}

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

		if($availability !== self::STOCK) {
			// Sans build() : le décor pose le disponible que le vendeur aurait saisi, les bornes du formulaire ne sont pas en cause ici
			\catalog\Offer::model()->update($eOffer, ['available' => 10.0]);
		}

		if($availability !== self::DATE) {

			$eCatalog = $this->createCatalog($eStructure, ($availability === self::STOCK) ? \catalog\Catalog::STOCK : \catalog\Catalog::CUSTOM);

			// Sans build() : une offre de catalogue ne porte ni date ni boutique, et celle du décor est née sur la date
			\catalog\Offer::model()->update($eOffer, ['catalog' => $eCatalog, 'date' => new Date(), 'shop' => new Shop()]);

			DateLib::updateCatalog(DateLib::getById($eDate['id']), $eCatalog, TRUE);

			$eOffer['catalog'] = $eCatalog;
			$eOffer['date'] = new Date();

		}

		return $eOffer;

	}

	private function createCatalog(\structure\Structure $eStructure, string $availability): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog(['structure' => $eStructure]);

		$fw = new \FailWatch();
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'zzTest catalogue '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => $availability]);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		\catalog\CatalogLib::create($eCatalog);

		// `Offer::getSelection()` résout le catalogue par un cache par structure
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		return $eCatalog;

	}

	// Une fiche client par structure et par utilisateur : la commande suivante du même client en crée de nouvelles
	private function releaseCustomer(): void {

		\selling\Customer::model()
			->whereUser($this->eUserCustomer)
			->update(['user' => NULL]);

	}

	// ---- Ce qui se constate

	private function getSales(array $scene): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($scene['eDate'])
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function getSale(array $scene): \selling\Sale {
		return \selling\SaleLib::getById($scene['eSale']['id']);
	}

	private function getStatus(array $scene): string {
		return $this->getSale($scene)['preparationStatus'];
	}

	private function getProduct(array $scene): \product\Product {
		return \product\ProductLib::getById($scene['cOffer']->first()['product']['id']);
	}

	/** Le disponible de chaque produit commandé, lu là où la commande le prend. */
	private function getAvailable(array $scene): array {

		if($scene['cOffer']->first()['catalog']->notEmpty() and $scene['cOffer']->first()['catalog']['availability'] === \catalog\Catalog::STOCK) {
			return [$this->getProduct($scene)['stock']];
		}

		return array_values(\catalog\Offer::model()
			->select('id', 'available')
			->whereId('IN', $scene['cOffer'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('available'));

	}

	private function assertAvailable(float $expected, array $scene, string $message): void {
		$this->assertEquals([$expected], $this->getAvailable($scene), $message);
	}

}

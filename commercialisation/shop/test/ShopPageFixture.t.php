<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Le décor des tests de la page d'une boutique (`ShopRhythm`, `ShopDeckList`) : une boutique, ses
 * livraisons et ses ventes, montées dans la transaction de chaque méthode par les Lib du produit, puis la
 * vraie route de la page exécutée comme une requête.
 *
 * La page ne s'ouvre qu'à un membre connecté : c'est l'administrateur de la structure du test, porteur
 * du jeton de dev (`\dev\ApiTest::getAdmin()`).
 */
abstract class ShopPageFixtureTest extends \dev\ApiTest {

	use \structure\StructureConnectionFixture;

	/**
	 * Un test n'ouvre aucune structure de lui-même : celle du test, qui tient la boutique, est ouverte à chaque
	 * méthode.
	 */
	public function setUp(): void {

		parent::setUp();

		$this->openStructure($this->eStructure);

	}

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}


	protected function createShop(bool $shared = FALSE): Shop {

		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

		$eShop = new Shop([
			'name' => 'Boutique page '.uniqid(),
			'fqn' => 'test-page-'.uniqid(),
			'structure' => $this->eStructure,
			'type' => Shop::PRIVATE,
			'shared' => $shared,
			'hasPoint' => FALSE
		]);

		ShopLib::create($eShop);

		return $eShop;

	}

	/** `$days` NULL pose une ligne En continu, sinon une date livrée dans `$days` jours (négatif : passée). */
	protected function createDate(Shop $eShop, ?int $days, string $status = Date::ACTIVE): Date {

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => $status,
			'orderStartAt' => ($days === NULL) ? NULL : date('Y-m-d H:i:s', strtotime(($days - 4).' day')),
			'orderEndAt' => ($days === NULL) ? NULL : date('Y-m-d H:i:s', strtotime(($days - 1).' day')),
			'deliveryDate' => ($days === NULL) ? NULL : date('Y-m-d', strtotime($days.' day')),
			'points' => [],
			'catalogs' => [],
			'source' => 'date-catalog'
		]);

		DateLib::create($eDate);

		return $eDate;

	}

	/** Un produit actif de la structure, posé dans la transaction : le test ne dépend pas du catalogue qu'elle tient. */
	protected function createProduct(): \product\Product {

		$vat = array_search(5.5, \product\ProductSetting::getVatRates($this->eStructure));
		$this->assertTrue($vat !== FALSE, 'le pays de la structure connait le taux de TVA 5,5 %');

		$eProduct = new \product\Product([
			'structure' => $this->eStructure,
			'status' => \product\Product::ACTIVE,
			'profile' => \product\Product::OTHER,
			'name' => 'Produit du décor '.uniqid(),
			'vat' => (int)$vat,
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			'private' => TRUE,
			'privatePrice' => 3.0,
			'pro' => TRUE,
			'proPrice' => 2.0,
		]);

		// Sans build() : il jugerait l'unité (une unité de la structure), la TVA (un taux du pays) et les prix des canaux ouverts ; le test fixe la TVA à 5,5 %, aucune unité et les deux prix, et ne veut qu'un produit vendable à proposer
		\product\ProductLib::create($eProduct);

		return \product\ProductLib::getById($eProduct['id']);

	}

	/** Une offre à 1 € de la date, sur un produit neuf, que la méthode rend. */
	protected function createOffer(Date $eDate): \product\Product {

		$eProduct = $this->createProduct();

		\catalog\OfferLib::create(new \catalog\Offer([
			'structure' => $this->eStructure,
			'type' => \catalog\Offer::PRIVATE,
			'shop' => $eDate['shop'],
			'date' => $eDate,
			'catalog' => new \catalog\Catalog(),
			'product' => $eProduct,
			'price' => 1.0,
			'priceInitial' => NULL
		]));

		return $eProduct;

	}

	protected function updateOrder(Date $eDate, int $startDays, int $endDays): void {

		$eDate['orderStartAt'] = date('Y-m-d H:i:s', strtotime($startDays.' day'));
		$eDate['orderEndAt'] = date('Y-m-d H:i:s', strtotime($endDays.' day'));

		Date::model()->update($eDate, $eDate->extracts(['orderStartAt', 'orderEndAt']));

	}

	protected function createSale(Shop $eShop, Date $eDate, string $status = \selling\Sale::CONFIRMED, \structure\Structure $eStructure = new \structure\Structure()): \selling\Sale {

		$eStructureSale = $eStructure->empty() ? $this->eStructure : $eStructure;

		$eCustomer = new \selling\Customer([
			'structure' => $eStructureSale,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Client',
			'lastName' => 'Page '.uniqid(),
			'invoiceCountry' => new \user\Country(['id' => 75]),
			'deliveryCountry' => new \user\Country(['id' => 75])
		]);

		$eSale = new \selling\Sale([
			'structure' => \structure\StructureLib::getById($eStructureSale['id']),
			'profile' => \selling\Sale::SALE,
			'customer' => $eCustomer,
			'type' => \selling\Customer::PRIVATE,
			'taxes' => \selling\Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => \selling\Sale::NORMAL,
			'preparationStatus' => $status,
			'deliveredAt' => $eDate['deliveryDate'] ?? \Clock::date(),
			'shop' => $eShop,
			'shopDate' => $eDate,
			'shopShared' => $eShop['shared'],
			'priceIncludingVat' => 12.0,
			'priceExcludingVat' => 10.0
		]);

		// Le client et la vente sont des lignes de la structure qui vend, qui les écrit
		$this->inStructure($eStructureSale, function() use($eCustomer, $eSale) {
			\selling\CustomerLib::create($eCustomer);
			\selling\SaleLib::create($eSale);
		});

		return $eSale;

	}

	/** La vente telle que la page de paiement la prépare, ses règlements lus à l'appel. */
	protected function getSaleReference(Shop $eShop, Date $eDate, \selling\Sale $eSale): \selling\Sale {

		[$eSaleReference, $cSale] = SaleLib::getWriteSaleForDate($eShop, $eDate, SaleLib::getReference($eSale));

		$eSaleReference['cItem'] = \selling\ItemLib::getBySales($cSale, withIngredients: TRUE, public: TRUE);
		$eSaleReference['shop'] = ShopLib::getById($eShop['id']);
		$eSaleReference['shop']['structure'] = $eSaleReference['structure'];

		// La page ne s'ouvre qu'à un client connecté, qui a donc une adresse, et la confirmation lui écrit. Son compte
		// est celui de la fiche, seul à pouvoir en dépenser la cagnotte (`Customer::canSpendWalletFromShop()`)
		$eSaleReference['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);
		$eSaleReference['customer']['email'] = 'client@example.org';
		$eSaleReference['customer']['user'] = \user\ConnectionLib::getOnline();

		return $eSaleReference;

	}

	/** Le bloc `<div … id="…">` de la liste des livraisons, jusqu'à la fermeture de sa div, l'id avant ou après la classe. Vide s'il n'est pas rendu. */
	protected function getBlock(string $h, string $id): string {

		if(preg_match('#<div\s[^>]*?(?<=\s)id="'.preg_quote($id, '#').'"#', $h, $match, PREG_OFFSET_CAPTURE) === 0) {
			return '';
		}

		$start = $match[0][1];

		$depth = 0;
		$offset = $start;

		while(preg_match('#<div[ >]|</div>#', $h, $match, PREG_OFFSET_CAPTURE, $offset)) {

			$depth += ($match[0][0] === '</div>') ? -1 : 1;
			$offset = $match[0][1] + strlen($match[0][0]);

			if($depth === 0) {
				return substr($h, $start, $offset - $start);
			}

		}

		return '';

	}

	/** La tête d'un bloc, jusqu'à ses onglets, son premier `util-deck-fold` ou `util-deck-band`. */
	protected function getHead(string $block): string {

		$positions = array_filter([strpos($block, 'util-deck-tabs'), strpos($block, 'util-deck-fold'), strpos($block, 'util-deck-band')], fn($position) => $position !== FALSE);

		return ($positions === []) ? $block : substr($block, 0, min($positions));

	}

	/** Exécute la vraie route de la boutique et rend ce que la page prépare. */
	protected function runShopPage(Shop $eShop, array $get = [], \user\User $eUser = new \user\User(), \structure\Structure $eStructure = new \structure\Structure()): Shop {

		$eStructurePage = $eStructure->empty() ? $this->eStructure : $eStructure;

		return $this->runPage('ferme/'.$eStructurePage['id'].'/boutique/'.$eShop['id'], $get, $eUser)?->eShop ?? new Shop();

	}

	protected function runPage(string $path, array $get, \user\User $eUser): ?\stdClass {

		[$data, $action] = $this->executePage($path, $get, $eUser);

		if($action === NULL) {
			$this->assertFail('la page '.$path.' n\'a levé aucune action');
		} else if($action instanceof \ViewAction === FALSE) {
			$this->assertFail('la page '.$path.' a rendu '.get_class($action));
		}

		return ($action instanceof \ViewAction) ? $data : NULL;

	}

	/**
	 * Exécute une route, en POST avec `$post`, et rend ce qu'elle prépare avec l'action qu'elle lève, NULL si elle n'en
	 * lève aucune.
	 */
	protected function executePage(string $path, array $get, \user\User $eUser, ?array $post = NULL): array {

		$this->forgetConnection();

		\user\ConnectionLib::setOnline($eUser->empty() ? $this->getAdmin() : $eUser);

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, ($post === NULL) ? 'GET' : 'POST');

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		if(defined('LIME_REQUEST') === FALSE) {
			define('LIME_REQUEST', '/'.$path);
		}

		[$getBefore, $postBefore, $requestBefore] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [$get, $post ?? [], $get + ($post ?? [])];
		$data = new \stdClass();
		$data->isLogged = TRUE;

		try {
			\Page::execute(\Route::getCompatiblePages($path), $data);
			return [$data, NULL];
		} catch(\Action $action) {
			return [$data, $action];
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getBefore, $postBefore, $requestBefore];
			$method->setValue(NULL, $methodBefore);
			// `forgetConnection()` a retiré la structure ouverte : la suite du test lit et écrit de nouveau sous la sienne
			$this->openStructure($this->eStructure);
		}

	}

	/** Le client choisit la carte sur la page de paiement, et lit ce message d'erreur, NULL quand le choix est accepté. */
	protected function getCardPaymentError(\selling\Sale $eSale): ?string {

		// Sans build() : la carte se coche dans la configuration de la boutique, et sans compte demandé la référence de la
		// commande suffit à ouvrir sa page
		Shop::model()->update($eSale['shop'], ['paymentCard' => TRUE, 'hasPayment' => TRUE, 'anonymous' => TRUE]);

		$path = 'shop/public/'.$eSale['shop']['fqn'].'/'.$eSale['shopDate']['id'].'/:doCreatePayment';

		// La page consigne l'erreur du prestataire, qui n'est pas ce que le cas éprouve
		$saveError = \dev\ErrorPhpLib::$saveError;
		\dev\ErrorPhpLib::saveError(FALSE);

		try {
			[, $action] = $this->executePage($path, ['reference' => SaleLib::getReference($eSale)], new \user\User(), ['payment' => \payment\MethodLib::ONLINE_CARD]);
		} finally {
			\dev\ErrorPhpLib::saveError($saveError);
		}

		return ($action instanceof \FailAction) ? (string)$action->getFailWatch() : NULL;

	}

	/**
	 * Le client renvoie son panier modifié, `$number` du produit `$eProduct`, ou annule sa commande (`$eProduct` NULL),
	 * par la route de la page. Rend le nom du refus qu'il lit, NULL sans refus, et l'adresse où la page l'envoie.
	 *
	 * @return array{0: ?string, 1: ?string}
	 */
	protected function executeCustomerChange(\selling\Sale $eSale, \product\Product $eProduct = new \product\Product(), int $number = 1): array {

		// Sans build() : comme `getCardPaymentError()`
		Shop::model()->update($eSale['shop'], ['paymentCard' => TRUE, 'hasPayment' => TRUE, 'anonymous' => TRUE]);

		// L'annulation ne s'ouvre qu'à une commande dont la fiche porte un compte (`Sale::acceptUpdateByCustomer()`), que le
		// décor pose ici. Sans build() : la fiche d'un client de boutique naît de son compte, que le décor n'a pas
		if($eProduct->empty()) {

			$eUser = new \user\User([
				'type' => \user\User::PRIVATE,
				'firstName' => 'Décor',
				'lastName' => 'Client',
				'email' => 'shop-page-customer-'.uniqid().'@example.org',
				'visibility' => \user\User::PRIVATE,
				'roleCustomer' => TRUE,
			]);

			// Sans build(), qui vérifierait le formulaire d'inscription : un compte de décor n'en remplit aucun
			\user\UserLib::create($eUser);

			\selling\Customer::model()->update($eSale['customer'], ['user' => $eUser]);

		}

		$path = 'shop/public/'.$eSale['shop']['fqn'].'/'.$eSale['shopDate']['id'].'/'.($eProduct->empty() ? ':doCancelCustomer' : ':doUpdateSale');
		$post = $eProduct->empty() ? [] : ['products' => [$eProduct['id'] => ['number' => $number]], 'shopPoint' => ''];

		// La page consigne l'erreur du prestataire, qui n'est pas ce que le cas éprouve
		$saveError = \dev\ErrorPhpLib::$saveError;
		\dev\ErrorPhpLib::saveError(FALSE);

		try {
			[$data, $action] = $this->executePage($path, ['reference' => SaleLib::getReference($eSale)], new \user\User(), $post);
		} finally {
			\dev\ErrorPhpLib::saveError($saveError);
		}

		if($action instanceof \FailAction) {
			return [(string)$action->getFailWatch(), NULL];
		}

		$this->assertTrue($action instanceof \ViewAction, 'la page '.$path.' a rendu '.($action === NULL ? 'aucune action' : get_class($action)));

		return [NULL, $data->url ?? NULL];

	}

	/** Les mémoïsations de membre et de structure d'une connexion survivraient à la suivante dans le même processus. */
	protected function forgetConnection(): void {

		foreach([\structure\Structure::class, \structure\ConfigurationLib::class, \structure\FeatureLib::class, \structure\MemberLib::class] as $class) {

			foreach(new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_STATIC) as $property) {

				if($property->getDeclaringClass()->getName() === $class and $property->hasDefaultValue()) {
					$property->setValue(NULL, $property->getDefaultValue());
				}

			}

		}

	}

}
?>

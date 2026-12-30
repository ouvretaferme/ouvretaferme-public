<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * Le même panier envoyé deux fois, par un double clic ou depuis deux onglets : la page a jugé les deux envois avant que
 * le premier n'écrive sa commande. Une seule commande s'enregistre, le stock ne baisse qu'une fois, un seul e-mail part, et
 * le second envoi mène à la commande du premier.
 *
 * Avec un compte, la commande en cours pour la livraison suffit à le reconnaitre. Elle ne dit rien d'une personne sans
 * compte, d'une boutique qui accepte plusieurs commandes par livraison ni d'une date sans livraison : le panier s'y
 * reconnait à la clé que le navigateur lui donne, et un panier sans clé, ou d'une autre clé, garde sa commande.
 *
 * Ne sont pas concernés l'autre client et la commande qui suit une commande annulée.
 *
 * Lancement : dev/test package=shop file=SaleSentTwice
 */
class SaleSentTwiceTest extends \pass\PassFixtureTest {

	use \structure\PageReplayFixture;
	use \mail\RefusedMailFixture;

	const NOW = '2026-03-02 10:00:00';

	const STRUCTURE_EMAIL = 'zztest.structure.panier@example.org';

	// Une adresse de test (TEST-NET-3), dont le compteur de commandes sans compte s'efface en sortant
	const IP = '203.0.113.45';

	private array $devSendOnlyInitial;

	private string $basketKey;

	public function setUp(): void {

		parent::setUp();

		$this->devSendOnlyInitial = \mail\MailSetting::$devSendOnly;
		$this->basketKey = bin2hex(random_bytes(16));

		$this->setClock(self::NOW);

		// Les fiches existent avant la commande, qui les retrouve par le compte au lieu d'en créer une
		$this->getCustomer();

		\user\ConnectionLib::setOnline($this->getUser());

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;

		\Cache::redis()->delete(SaleLib::getSentCacheKey($this->basketKey));
		\user\ThrottleLib::clear('anonymous-sale-ip', self::IP);

		parent::tearDown();

	}

	public function testSecondSendLeadsToTheFirstOrder(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect());

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleSecond = $this->buildBasket($eDate, 3);

		$lastEmail = $this->getLastEmail();

		$urlFirst = $this->send($eSaleFirst);
		$emailsFirst = $this->countEmails($lastEmail);

		$this->assertEquals(1, $this->getOrders($eDate)->count(), 'le premier envoi enregistre la commande');
		$this->assertEquals(7.0, $this->getAvailable($eDate), 'il prend trois produits sur les dix');
		$this->assertEquals(2, $emailsFirst, 'il prévient le client et la structure');

		$urlSecond = $this->send($eSaleSecond);

		$cSale = $this->getOrders($eDate);

		$this->assertEquals(1, $cSale->count(), 'le second n\'enregistre pas d\'autre commande');
		$this->assertEquals(1, \selling\Item::model()->whereSale('IN', $cSale)->count(), 'ni d\'autre article');
		$this->assertEquals(7.0, $this->getAvailable($eDate), 'il ne reprend rien au stock');
		$this->assertEquals($emailsFirst, $this->countEmails($lastEmail), 'et n\'envoie aucun e-mail');

		$eSale = $cSale->first();

		$this->assertEquals(ShopUi::confirmationUrl($eDate['shop'], $eDate, $eSale), $urlFirst);
		$this->assertEquals(ShopUi::paymentUrl($eDate['shop'], $eDate, $eSale), $urlSecond, 'le second envoi mène à la commande du premier');

	}

	public function testSecondSendLeadsToThePaymentOfTheFirstOrder(): void {

		$eDate = $this->createDate($this->getShopCard());

		$eSaleFirst = $this->buildBasket($eDate, 6);
		$eSaleSecond = $this->buildBasket($eDate, 6);

		$urlFirst = $this->send($eSaleFirst);
		$urlSecond = $this->send($eSaleSecond);

		$cSale = $this->getOrders($eDate);

		$this->assertEquals(1, $cSale->count());
		$this->assertEquals(\selling\Sale::BASKET, $cSale->first()['preparationStatus'], 'la commande attend son règlement');
		$this->assertEquals(4.0, $this->getAvailable($eDate));
		$this->assertEquals(ShopUi::paymentUrl($eDate['shop'], $eDate, $cSale->first()), $urlFirst);
		$this->assertEquals($urlFirst, $urlSecond, 'les deux envois mènent au même règlement');

	}

	public function testAnotherCustomerStillOrders(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect());

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleOther = $this->buildBasket($eDate, 3);

		$this->send($eSaleFirst);

		$eUserOther = \user\UserLib::getByEmail('decor.a1.referent@example.org');
		$this->assertDecorPresent($eUserOther->notEmpty(), 'le compte decor.a1.referent@example.org');

		\user\ConnectionLib::setOnline($eUserOther);
		$this->send($eSaleOther, $eUserOther);

		$this->assertEquals(2, $this->getOrders($eDate)->count(), 'chaque client a sa commande');
		$this->assertEquals(4.0, $this->getAvailable($eDate));

	}

	/**
	 * Une commande sans compte retrouve la fiche client par l'adresse saisie. Le second envoi ne rend donc jamais la
	 * commande du premier : quiconque connait l'adresse d'un client ouvrirait la sienne.
	 */
	public function testAnonymousNeverReachesTheOrderOfTheAddress(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect());

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleSecond = $this->buildBasket($eDate, 2);

		\user\ConnectionLib::setOnline(new \user\User());

		$urlFirst = $this->send($eSaleFirst, $this->getAnonymous());
		$urlSecond = $this->send($eSaleSecond, $this->getAnonymous());

		$cSale = $this->getOrders($eDate);

		$this->assertEquals(2, $cSale->count(), 'chaque envoi sans compte garde sa commande');
		$this->assertTrue($cSale->first()['customer']->notEmpty(), 'la première a sa fiche');
		$this->assertTrue($cSale->first()['customer']->is($cSale->last()['customer']), 'la fiche de l\'adresse sert aux deux');
		$this->assertEquals(ShopUi::confirmationUrl($eDate['shop'], $eDate, $cSale->first()), $urlFirst);
		$this->assertEquals(ShopUi::confirmationUrl($eDate['shop'], $eDate, $cSale->last()), $urlSecond, 'le second mène à sa propre commande');

	}

	/** Les deux envois jugés par la page avant que le premier n'écrive : seule la clé du panier les rapproche. */
	public function testAnonymousSecondSendLeadsToTheFirstOrder(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect());

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleSecond = $this->buildBasket($eDate, 3);

		\user\ConnectionLib::setOnline(new \user\User());

		$lastEmail = $this->getLastEmail();

		$this->send($eSaleFirst, $this->getAnonymous(), $this->basketKey);
		$emailsFirst = $this->countEmails($lastEmail);

		$url = $this->send($eSaleSecond, $this->getAnonymous(), $this->basketKey);

		$cSale = $this->getOrders($eDate);

		$this->assertEquals(1, $cSale->count(), 'une seule commande');
		$this->assertEquals(7.0, $this->getAvailable($eDate), 'le stock ne baisse qu\'une fois');
		$this->assertTrue($emailsFirst > 0, 'le premier envoi prévient la structure');
		$this->assertEquals($emailsFirst, $this->countEmails($lastEmail), 'le second n\'envoie rien');
		$this->assertEquals(ShopUi::paymentUrl($eDate['shop'], $eDate, $cSale->first()), $url, 'il mène à la commande du premier');

	}

	/** La clé d'un autre panier ne rend pas la commande, même quand l'adresse saisie est celle du client. */
	public function testAnonymousWithAnotherKeyKeepsItsOrder(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect());

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleOther = $this->buildBasket($eDate, 3);
		$eSaleWrong = $this->buildBasket($eDate, 1);

		\user\ConnectionLib::setOnline(new \user\User());

		$this->send($eSaleFirst, $this->getAnonymous(), $this->basketKey);

		$url = $this->send($eSaleOther, $this->getAnonymous(), strrev($this->basketKey));
		\Cache::redis()->delete(SaleLib::getSentCacheKey(strrev($this->basketKey)));

		$cSale = $this->getOrders($eDate);

		$this->assertEquals(2, $cSale->count(), 'une autre clé, une autre commande');
		$this->assertEquals(ShopUi::confirmationUrl($eDate['shop'], $eDate, $cSale->last()), $url);

		// Une clé qui n'a pas la forme de celles du navigateur ne se garde ni ne se cherche
		$this->send($eSaleWrong, $this->getAnonymous(), 'zz');
		$this->assertEquals(3, $this->getOrders($eDate)->count());
		$this->assertTrue(SaleLib::getSent($eDate['shop'], $eDate, 'zz')->empty());
		$this->assertTrue(SaleLib::getSent($eDate['shop'], $eDate, $this->basketKey)->is($cSale->first()), 'la bonne clé retrouve la commande');

	}

	/** La clé vaut pour une date : portée sur une autre, elle ne rend rien. */
	public function testKeyIsBoundToItsDate(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect());
		$eDateOther = $this->createDate($this->getShopDirect(), '2026-03-12');

		$eSaleFirst = $this->buildBasket($eDate, 3);

		\user\ConnectionLib::setOnline(new \user\User());

		$this->send($eSaleFirst, $this->getAnonymous(), $this->basketKey);

		$this->assertTrue(SaleLib::getSent($eDate['shop'], $eDate, $this->basketKey)->notEmpty());
		$this->assertTrue(SaleLib::getSent($eDate['shop'], $eDateOther, $this->basketKey)->empty());

	}

	public function testKeyFollowsNoCanceledOrder(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect());

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleSecond = $this->buildBasket($eDate, 3);

		\user\ConnectionLib::setOnline(new \user\User());

		$this->send($eSaleFirst, $this->getAnonymous(), $this->basketKey);

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->getOrders($eDate)->first()]), \selling\Sale::CANCELED);

		$url = $this->send($eSaleSecond, $this->getAnonymous(), $this->basketKey);

		$cSale = $this->getOrders($eDate);

		$this->assertEquals(2, $cSale->count(), 'la commande annulée ne retient pas la suivante');
		$this->assertEquals(ShopUi::confirmationUrl($eDate['shop'], $eDate, $cSale->last()), $url);

	}

	/**
	 * La réponse du premier envoi n'est pas arrivée, et le client valide de nouveau : la page le mène à sa commande, même
	 * quand elle a pris les derniers produits. Un premier envoi refusé, lui, n'a rien enregistré et ne retient pas le suivant.
	 */
	public function testAnonymousSendsAgainThroughThePage(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->createShop('Boutique sans compte', [
			'anonymous' => TRUE,
			'hasPoint' => FALSE,
			'hasPayment' => FALSE,
			'paymentCard' => FALSE,
			'orderMin' => NULL,
			'email' => self::STRUCTURE_EMAIL,
			'emailNewSale' => TRUE,
		]));

		$input = [
			'products' => [$this->getProduct()['id'] => ['number' => 10]],
			'email' => 'zztest.sans.compte@example.org',
			'phone' => '0102030405',
			'firstName' => 'Test',
			'lastName' => 'Sans compte',
			'password' => '',
			'basketKey' => $this->basketKey
		];

		$refused = $this->sendPage($eDate, ['phone' => ''] + $input);
		$this->assertTrue($refused instanceof \FailAction, $this->describeThrown($refused));
		$this->assertEquals(0, $this->getOrders($eDate)->count(), 'sans téléphone, rien n\'est enregistré');

		$first = $this->sendPage($eDate, $input);
		$this->assertTrue($first instanceof \ViewAction, $this->describeThrown($first));
		$this->assertEquals(1, $this->getOrders($eDate)->count(), 'le téléphone donné, le même panier s\'enregistre');
		$this->assertEquals(0.0, $this->getAvailable($eDate), 'il prend les dix produits');

		$again = $this->sendPage($eDate, $input);
		$this->assertTrue($again instanceof \ViewAction, $this->describeThrown($again));
		$this->assertEquals(1, $this->getOrders($eDate)->count(), 'aucune commande de plus');
		$this->assertEquals(
			ShopUi::paymentUrl($eDate['shop'], $eDate, $this->getOrders($eDate)->first()),
			new \ReflectionProperty(\ViewAction::class, 'data')->getValue($again)->url
		);

		// Le même envoi sans la clé, comme une personne qui connait l'adresse : la rupture le refuse
		$other = $this->sendPage($eDate, array_diff_key($input, ['basketKey' => NULL]));
		$this->assertTrue($other instanceof \RedirectAction, $this->describeThrown($other));
		$this->assertEquals(1, $this->getOrders($eDate)->count());

	}

	/** Une boutique qui accepte plusieurs commandes par livraison garde chaque panier, et reconnait le même. */
	public function testShopWithSeveralOrdersRecognizesTheSameBasket(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->createShop('Boutique à plusieurs commandes', [
			'hasPoint' => FALSE,
			'hasPayment' => FALSE,
			'paymentCard' => FALSE,
			'orderMin' => NULL,
			'openingFrequencySeveral' => TRUE,
		]));

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleSecond = $this->buildBasket($eDate, 3);

		$this->send($eSaleFirst, basketKey: $this->basketKey);
		$url = $this->send($eSaleSecond, basketKey: $this->basketKey);

		$this->assertEquals(1, $this->getOrders($eDate)->count());
		$this->assertEquals(ShopUi::paymentUrl($eDate['shop'], $eDate, $this->getOrders($eDate)->first()), $url);

	}

	public function testShopWithSeveralOrdersKeepsBoth(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->createShop('Boutique à plusieurs commandes', [
			'hasPoint' => FALSE,
			'hasPayment' => FALSE,
			'paymentCard' => FALSE,
			'orderMin' => NULL,
			'openingFrequencySeveral' => TRUE,
		]));

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleSecond = $this->buildBasket($eDate, 3);

		$this->assertDiffer($this->send($eSaleFirst), $this->send($eSaleSecond));
		$this->assertEquals(2, $this->getOrders($eDate)->count());

	}

	public function testDateWithoutDeliveryKeepsBoth(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect(), NULL);

		$eSaleFirst = $this->buildBasket($eDate, 3);
		$eSaleSecond = $this->buildBasket($eDate, 3);

		$this->assertDiffer($this->send($eSaleFirst), $this->send($eSaleSecond));
		$this->assertEquals(2, $this->getOrders($eDate)->count());

	}

	public function testOrderFollowsACanceledOne(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate($this->getShopDirect());

		$eSaleSecond = $this->buildBasket($eDate, 3);
		$this->send($this->buildBasket($eDate, 3));

		$eSaleCanceled = $this->getOrders($eDate)->first();
		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$eSaleCanceled]), \selling\Sale::CANCELED);

		$url = $this->send($eSaleSecond);

		$cSale = $this->getOrders($eDate);

		$this->assertEquals(2, $cSale->count(), 'la commande annulée ne retient pas la suivante');
		$this->assertEquals(ShopUi::confirmationUrl($eDate['shop'], $eDate, $cSale->last()), $url);

	}

	/** Une personne sans compte, avec ce que le panier lui demande. */
	private function getAnonymous(): \user\User {

		return ShopLib::getUser()->merge([
			'email' => 'zztest.sans.compte@example.org',
			'phone' => '0102030405',
			'firstName' => 'Test',
			'lastName' => 'Sans compte'
		]);

	}

	/** Une boutique sans paiement en ligne, dont la commande nait confirmée. */
	private function getShopDirect(): Shop {

		return $this->once('shopDirect', fn() => $this->createShop('Boutique sans paiement', [
			'hasPoint' => FALSE,
			'hasPayment' => FALSE,
			'paymentCard' => FALSE,
			'orderMin' => NULL,
			'email' => self::STRUCTURE_EMAIL,
			'emailNewSale' => TRUE,
		]));

	}

	private function getShopCard(): Shop {
		return $this->once('shopCard', fn() => $this->createShop('Boutique payée par carte', ['hasPoint' => FALSE]));
	}

	/** Une date ouverte aux commandes, qui propose dix unités d'un produit à 3 €. */
	private function createDate(Shop $eShop, ?string $deliveryDate = '2026-03-05'): Date {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);

		$fw = new \FailWatch();
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Panier envoyé deux fois '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		\catalog\CatalogLib::create($eCatalog);

		// Offer::getSelection() résout le catalogue par un cache par structure (CatalogCrud::$cache)
		new \ReflectionProperty(\catalog\CatalogCrud::class, 'cache')->setValue(NULL, []);

		\catalog\OfferLib::create(new \catalog\Offer([
			'structure' => $this->eStructure,
			'type' => \catalog\Offer::PRIVATE,
			'catalog' => $eCatalog,
			'product' => $this->getProduct(),
			'price' => 3.0,
			'priceInitial' => NULL,
			'available' => 10.0
		]));

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => '2026-03-01 00:00:00',
			'orderEndAt' => '2026-03-04 00:00:00',
			'deliveryDate' => $deliveryDate,
			'points' => [],
			'catalogs' => [$eCatalog['id']],
			'source' => 'date-catalog'
		]);

		DateLib::create($eDate);

		$eDate = DateLib::getById($eDate['id']);
		$eDate['shop'] = $eShop;
		$eDate['structure'] = $this->eStructure;
		$eDate['ccPoint'] = new \Collection();
		$eDate['eCatalog'] = $eCatalog;

		return $eDate;

	}

	/** Un panier que la page a jugé bon, avec la date et les offres lues pour lui, comme deux requêtes. */
	private function buildBasket(Date $eDate, int $number): \selling\Sale {

		$eDateRequest = clone $eDate;
		$eDateRequest['cOffer'] = \catalog\OfferLib::getByDate($eDateRequest, $this->getCustomer(), withIngredients: TRUE, public: TRUE);

		$eSale = new \selling\Sale([
			'shop' => $eDate['shop'],
			'shopDate' => $eDateRequest,
			'shopShared' => FALSE,
			'cItem' => new \Collection()
		]);

		$_POST = ['products' => [$this->getProduct()['id'] => ['number' => $number]], 'shopPoint' => ''];

		$fw = new \FailWatch();
		$eSale->build(['productsBasket', 'shopPoint'], $_POST);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$this->assertTrue(new \selling\Sale()->canBasket($eDate['shop'], $eDate, $this->getCustomer()), 'la page accepte ce panier');

		return $eSale;

	}

	// Les e-mails s'enregistrent pour les deux adresses du décor, les requêtes HTTP sont fermées : rien ne sort de la machine
	private function send(\selling\Sale $eSale, \user\User $eUser = new \user\User(), ?string $basketKey = NULL): string {

		$fw = new \FailWatch();

		$url = $this->runOffline(fn() => SaleLib::createForShop($eSale, $eUser->empty() ? $this->getUser() : $eUser, [], $basketKey));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		return $url;

	}

	/** Le même envoi par la page, sans compte connecté. */
	private function sendPage(Date $eDate, array $input): \Throwable {

		return $this->runOffline(fn() => $this->replayPage('shop/public', '/shop/public/{fqn}/{date}/:doCreateSale', 'POST', new \user\User(), $input, [
			'fqn' => $eDate['shop']['fqn'],
			'date' => $eDate['id']
		], ['REMOTE_ADDR' => self::IP]));

	}

	private function runOffline(\Closure $callback): mixed {

		\util\CurlLib::setLocked(TRUE);

		\mail\MailSetting::$devSendOnly = [$this->getUser()['email'], self::STRUCTURE_EMAIL];

		try {
			return $callback();
		} finally {
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;
		}

	}

	private function getOrders(Date $eDate): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDate)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function getAvailable(Date $eDate): float {

		return \catalog\Offer::model()
			->select('available')
			->whereCatalog($eDate['eCatalog'])
			->whereProduct($this->getProduct())
			->get()['available'];

	}

	// Aucun index sur l'adresse : sans borne sur l'identifiant, le comptage parcourt la table entière sous les verrous du test
	private function getLastEmail(): int {
		return (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];
	}

	private function countEmails(int $after): int {

		return \mail\Email::model()
			->where('id', '>', $after)
			->whereTo('IN', [$this->getUser()['email'], self::STRUCTURE_EMAIL])
			->count();

	}

}

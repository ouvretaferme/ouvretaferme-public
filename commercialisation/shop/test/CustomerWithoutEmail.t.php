<?php
namespace shop;

require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * La fiche d'un client peut ne pas avoir d'adresse e-mail alors que son compte en a une : la structure l'a créée sans, ou
 * l'a retirée. Le client commande quand même dans la boutique, et aucun e-mail ne part à la fiche : sa commande s'écrit,
 * se modifie, se paie ou échoue comme celle d'un autre, et la confirmation ne lui annonce pas un e-mail qu'il ne recevra
 * pas.
 *
 * Chaque cas se joue deux fois, sur une fiche avec son adresse, où l'e-mail s'enregistre, puis sur la même sans adresse.
 * L'e-mail que la boutique envoie au producteur à chaque commande part dans les deux cas.
 *
 * Lancement : dev/test package=shop file=CustomerWithoutEmail
 */
class CustomerWithoutEmailTest extends \pass\PassFixtureTest {

	use \mail\RefusedMailFixture;

	const NOW = '2026-03-02 10:00:00';

	const STRUCTURE_EMAIL = 'zztest.structure.boutique@example.org';

	private array $devSendOnlyInitial;

	public function setUp(): void {

		parent::setUp();

		$this->devSendOnlyInitial = \mail\MailSetting::$devSendOnly;

		$this->setClock(self::NOW);

		// La fiche existe avant la commande, qui la retrouve par le compte au lieu d'en créer une
		$this->getCustomer();

		\user\ConnectionLib::setOnline($this->getUser());

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;

		parent::tearDown();

	}

	public function testOrderIsCreated(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate();

		$this->assertEquals([1, 1], $this->countNewEmails(fn() => $this->order($eDate)), 'témoin : le client reçoit sa confirmation, le producteur est prévenu');

		$this->setEmail(NULL);

		$eDateWithout = $this->createDate();

		$this->assertEquals([0, 1], $this->countNewEmails(fn() => $this->order($eDateWithout)), 'sans adresse, seul le producteur est prévenu');

		$eSale = $this->getOrder($eDateWithout);

		$this->assertEquals(\selling\Sale::CONFIRMED, $eSale['preparationStatus'], 'la commande est confirmée');
		$this->assertEquals([30.0, 1], [$eSale['priceIncludingVat'], $this->getOrderItems($eSale)->count()], 'la commande porte ses dix produits à 3 €');

	}

	public function testOrderIsUpdated(): void {

		$this->expectRefusedMail();

		$eDate = $this->createDate();
		$this->order($eDate);

		$this->assertEquals([1, 1], $this->countNewEmails(fn() => $this->update($eDate, 12)), 'témoin : le client et le producteur apprennent la modification');

		$this->setEmail(NULL);

		$this->assertEquals([0, 1], $this->countNewEmails(fn() => $this->update($eDate, 15)), 'sans adresse, seul le producteur apprend la modification');
		$this->assertEquals(45.0, $this->getOrder($eDate)['priceIncludingVat'], 'la commande porte sa nouvelle quantité');

	}

	public function testOrderIsPaid(): void {

		$this->expectRefusedMail();

		foreach([TRUE, FALSE] as $hasEmail) {

			$case = $hasEmail ? 'témoin' : 'sans adresse';

			$eSale = $this->createBasket($hasEmail);

			$emails = $this->countNewEmails(fn() => SaleLib::paymentSucceeded($this->getForPayment($eSale), $this->getEvent($eSale)));

			$this->assertEquals([$hasEmail ? 1 : 0, 1], $emails, $case.' : e-mails au client et au producteur pour une commande payée');

			$eSale = \selling\SaleLib::getById($eSale['id']);

			$this->assertEquals([\selling\Sale::CONFIRMED, \selling\Sale::PAID], [$eSale['preparationStatus'], $eSale['paymentStatus']], $case.' : la commande est confirmée et payée');

		}

	}

	/** Un paiement refusé n'écrit à personne : le client le lit sur la page de sa commande, d'où il retente. Payée ensuite, elle se confirme. */
	public function testPaymentFails(): void {

		$this->expectRefusedMail();

		$eSale = $this->createBasket(TRUE);

		$emails = $this->countNewEmails(fn() => SaleLib::paymentFailed($this->getForPayment($eSale), $this->getEvent($eSale)));

		$this->assertEquals([\payment\Payment::FAILED], $this->getPaymentStatuses($eSale), 'le règlement est en échec');
		$this->assertEquals([0, 0], $emails, 'aucun e-mail au client ni au producteur pour un paiement refusé');

		$emails = $this->countNewEmails(fn() => SaleLib::paymentSucceeded($this->getForPayment($eSale), $this->getEvent($eSale)));

		$this->assertEquals([1, 1], $emails, 'témoin : les deux e-mails de la commande payée ensuite');

	}

	/** Ce que la page de confirmation annonce, pour chaque état d'une commande qui parle de l'e-mail. */
	public function testConfirmationOnlyAnnouncesASentEmail(): void {

		$this->expectRefusedMail();

		$cases = [
			'commande confirmée, à régler en direct' => [fn() => NULL, NULL],
			'commande payée par carte' => [fn(\selling\Sale $eSale) => SaleLib::paymentSucceeded($this->getForPayment($eSale), $this->getEvent($eSale)), NULL],
			'paiement reçu, avis en attente' => [fn() => NULL, \payment\PaymentOnlineLib::CHECKOUT_PAID],
			'paiement que rien ne confirme encore' => [fn() => NULL, \payment\PaymentOnlineLib::CHECKOUT_UNVERIFIED],
		];

		foreach($cases as $case => [$prepare, $checkoutWaiting]) {

			foreach([TRUE, FALSE] as $hasEmail) {

				if($case === 'commande confirmée, à régler en direct') {

					$this->setEmail($hasEmail ? $this->getUser()['email'] : NULL);

					$eDate = $this->createDate();
					$this->runOffline(fn() => $this->order($eDate));
					$eSale = $this->getOrder($eDate);

				} else {

					$eSale = $this->createBasket($hasEmail);
					$this->runOffline(fn() => $prepare($eSale));

				}

				$text = $this->readConfirmation($eSale, $checkoutWaiting);

				$this->assertTrue(mb_strlen($text) > 20, $case.' : la confirmation dit l\'état de la commande');
				$this->assertEquals($hasEmail, str_contains($text, 'e-mail de confirmation'), $case.($hasEmail ? ' : témoin, l\'e-mail est annoncé' : ' : sans adresse, aucun e-mail n\'est annoncé').', lu « '.$text.' »');

			}

		}

	}

	/** Le résumé de la commande donne l'adresse de la fiche, et ne montre pas un libellé sans valeur quand elle n'en a pas. */
	public function testSummaryOnlyShowsAnExistingEmail(): void {

		$this->expectRefusedMail();

		$email = $this->getUser()['email'];

		foreach([$email, NULL] as $emailCustomer) {

			$this->setEmail($emailCustomer);

			$eDate = $this->createDate();
			$this->runOffline(fn() => $this->order($eDate));

			$text = $this->readSummary($this->getOrder($eDate));

			$this->assertTrue(str_contains($text, 'Votre numéro de téléphone'), 'le résumé donne les coordonnées du client');
			$this->assertEquals($emailCustomer !== NULL, str_contains($text, 'Votre adresse e-mail'), ($emailCustomer !== NULL ? 'témoin, l\'adresse a son libellé' : 'sans adresse, aucun libellé vide').', lu « '.$text.' »');
			$this->assertEquals($emailCustomer !== NULL, str_contains($text, $email), $emailCustomer !== NULL ? 'témoin, l\'adresse de la fiche est donnée' : 'l\'adresse du compte n\'est pas donnée pour celle de la fiche');

		}

	}

	/** Un paiement refusé se retente tant que la boutique est ouverte. Fermée, la page dit seulement que rien n'est débité. */
	public function testFailedPaymentIsNotRetriedOnAClosedShop(): void {

		$eSale = $this->createBasket(TRUE);

		$this->runOffline(fn() => SaleLib::paymentFailed($this->getForPayment($eSale), $this->getEvent($eSale)));

		foreach([Shop::OPEN => TRUE, Shop::CLOSED => FALSE] as $status => $isRetried) {

			ShopLib::update($this->loadShop($eSale['shop']['id'])->merge(['status' => $status]), ['status']);

			$text = $this->readConfirmation($eSale, NULL);

			$this->assertTrue(str_contains($text, 'Votre compte n\'a pas été débité'), $status.' : la page dit que rien n\'est débité');
			$this->assertEquals($isRetried, str_contains($text, 'Retenter un paiement'), $status.' : la page propose de retenter le paiement');

		}

	}

	private function readSummary(\selling\Sale $eSale): string {

		$eShop = $this->loadShop($eSale['shop']['id']);
		$cSale = new \Collection([$eSale['id'] => $eSale]);

		// Posé par la page : le décor ne vend rien au poids
		$eSale['isApproximate'] = FALSE;

		return $this->readText(new BasketUi()->getConfirmation($eShop, $eSale['shopDate'], $eSale, $cSale, \selling\ItemLib::getBySales($cSale, withIngredients: TRUE, public: TRUE)));

	}

	private function readConfirmation(\selling\Sale $eSale, ?string $checkoutWaiting): string {

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale['id'])
			->get();

		$eShop = $this->loadShop($eSale['shop']['id']);

		$eSale['cItem'] = $this->getOrderItems($eSale);
		$eSale['sharedAttempt'] = NULL;
		$eSale['checkoutWaiting'] = $checkoutWaiting;

		return $this->readText(new BasketUi()->getPaymentStatus($eShop, $eSale['shopDate'], $eSale));

	}

	private function readText(string $html): string {

		return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));

	}

	/** Une boutique qui prévient la structure de chaque commande, à son adresse à elle. */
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

		return $this->once('shopCard', fn() => $this->createShop('Boutique payée par carte', [
			'email' => self::STRUCTURE_EMAIL,
			'emailNewSale' => TRUE,
		]));

	}

	/** Une date ouverte aux commandes, avec son catalogue de deux produits à 3 €. */
	private function createDate(): Date {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure]);

		$fw = new \FailWatch();
		$eCatalog->build(\catalog\CatalogLib::getPropertiesCreate(), ['name' => 'Commande sans adresse '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM], new \PropertyList('create'));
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

		return $this->openDate($this->getShopDirect(), [$eCatalog['id']]);

	}

	private function openDate(Shop $eShop, array $catalogs): Date {

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => '2026-03-01 00:00:00',
			'orderEndAt' => '2026-03-04 00:00:00',
			'deliveryDate' => '2026-03-05',
			'points' => [],
			'catalogs' => $catalogs,
			'source' => 'date-catalog'
		]);

		DateLib::create($eDate);

		return $this->reloadDate($eDate, $eShop);

	}

	private function reloadDate(Date $eDate, Shop $eShop): Date {

		$eDate = DateLib::getById($eDate['id']);
		$eDate['shop'] = $eShop;
		$eDate['structure'] = $this->eStructure;
		$eDate['ccPoint'] = new \Collection();

		return $eDate;

	}

	/** Dix produits commandés dans la boutique, par le chemin de la page. */
	private function order(Date $eDate): void {

		$eDate['cOffer'] = \catalog\OfferLib::getByDate($eDate, $this->getCustomer(), withIngredients: TRUE, public: TRUE);

		$eSale = new \selling\Sale([
			'shop' => $eDate['shop'],
			'shopDate' => $eDate,
			'shopShared' => FALSE,
			'cItem' => new \Collection()
		]);

		$this->buildBasket($eSale, 10);

		$fw = new \FailWatch();
		SaleLib::createForShop($eSale, $this->getUser(), []);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

	}

	/** La même commande portée à `$number` produits, par le chemin de la page. */
	private function update(Date $eDate, int $number): void {

		$eSale = $this->getOrder($eDate);

		$eDateUpdate = $this->reloadDate($eDate, $eDate['shop']);
		$eDateUpdate['cOffer'] = \catalog\OfferLib::getByDate($eDateUpdate, $eSale['customer'], cSaleExclude: new \Collection([$eSale]), withIngredients: TRUE, public: TRUE);

		$eSale->merge([
			'shop' => $eDate['shop'],
			'shopDate' => $eDateUpdate,
			'cItem' => $this->getOrderItems($eSale),
		]);

		$this->buildBasket($eSale, $number);

		$fw = new \FailWatch();
		SaleLib::updateForShop($eSale, new \Collection([$this->eStructure['id'] => $eSale]), $this->getUser(), []);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

	}

	private function buildBasket(\selling\Sale $eSale, int $number): void {

		$_POST = ['products' => [$this->getProduct()['id'] => ['number' => $number]], 'shopPoint' => ''];

		$fw = new \FailWatch();
		$eSale->build(['productsBasket', 'shopPoint'], $_POST);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

	}

	private function getOrder(Date $eDate): \selling\Sale {

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDate)
			->whereCustomer($this->getCustomer())
			->get();

		$this->assertTrue($eSale->notEmpty(), 'la commande est enregistrée sur la fiche du client');

		return $eSale;

	}

	private function getOrderItems(\selling\Sale $eSale): \Collection {

		return \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale($eSale)
			->whereIngredientOf(NULL)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'product');

	}

	/** Une commande au panier dont le client a ouvert la page de paiement par carte. */
	private function createBasket(bool $hasEmail): \selling\Sale {

		$this->setEmail($hasEmail ? $this->getUser()['email'] : NULL);

		$eDate = $this->openDate($this->getShopCard(), []);

		// Sans build(), qui refuse le statut BASKET à une création : `SaleLib::createForShop()` le pose de même
		$eSale = new \selling\Sale([
			'structure' => $this->eStructure,
			'profile' => \selling\Sale::SALE,
			'customer' => $this->getCustomer(),
			'type' => $this->getCustomer()['type'],
			'taxes' => \selling\Sale::INCLUDING,
			'preparationStatus' => \selling\Sale::BASKET,
			'deliveredAt' => $eDate['deliveryDate'],
			'shop' => $eDate['shop'],
			'shopDate' => $eDate,
			'shopShared' => FALSE,
			'shopPoint' => new Point(),
			'discountPercent' => 0,
			'discountValue' => 0,
		]);
		$eSale['cItemCreate'] = new \Collection([$this->newItem($eSale)]);

		\selling\SaleLib::fillVat($eSale);
		\selling\SaleLib::create($eSale);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		\payment\PaymentTransactionLib::replaceCollection($eSale, new \Collection([
			new \payment\Payment([
				'sale' => $eSale,
				'amountIncludingVat' => $eSale['priceIncludingVat'],
				'method' => \payment\MethodLib::getByFqn($eSale['structure'], \payment\MethodLib::ONLINE_CARD),
				'status' => \payment\Payment::NOT_PAID,
				'externalId' => 'pi_zzCustomerWithoutEmail'.$eSale['id'],
				'onlineCheckoutId' => 'cs_zzCustomerWithoutEmail'.$eSale['id'],
			]),
		]));

		return \selling\SaleLib::getById($eSale['id']);

	}

	// La ligne écrite sans build(), comme `\pass\PassLib::buildSale()` : le décor veut une ligne à ce prix, sans catalogue
	// de date ni grille à juger
	private function newItem(\selling\Sale $eSale): \selling\Item {

		return new \selling\Item([
			'sale' => $eSale,
			'structure' => $this->eStructure,
			'name' => $this->getProduct()['name'],
			'product' => $this->getProduct(),
			'unitPrice' => 12.0,
			'unitPriceInitial' => NULL,
			'number' => 1,
			'vatRate' => 5.5,
			'organic' => \selling\Item::NO,
			'qualities' => new \Set(),
			'locked' => \selling\Item::PRICE,
			'packaging' => NULL,
			'discountable' => FALSE,
		]);

	}

	/** La vente telle que l'avis du prestataire la charge. */
	private function getForPayment(\selling\Sale $eSale): \selling\Sale {

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$eSale['shop']['structure'] = $eSale['structure'];

		return $eSale;

	}

	private function getEvent(\selling\Sale $eSale): array {

		return [
			'id' => 'evt_zzCustomerWithoutEmail'.$eSale['id'],
			'type' => 'payment_intent.payment_failed',
			'data' => ['object' => [
				'id' => 'pi_zzCustomerWithoutEmail'.$eSale['id'],
				'amount_received' => (int)round($eSale['priceIncludingVat'] * 100),
				'metadata' => ['type' => 'shop'],
			]],
		];

	}

	private function getPaymentStatuses(\selling\Sale $eSale): array {

		return \payment\Payment::model()
			->select('status')
			->whereSale($eSale)
			->getCollection()
			->getColumn('status');

	}

	/**
	 * Les e-mails que `$run` a fait enregistrer, au client puis au producteur. Une adresse hors de la liste de dev ne
	 * s'enregistre pas (`\main\MailLib::send()`).
	 *
	 * @return array{0: int, 1: int}
	 */
	private function countNewEmails(\Closure $run): array {

		// Aucun index sur l'adresse : sans cette borne, le comptage parcourt la table entière sous les verrous du test
		$last = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];

		$this->runOffline($run);

		return [
			\mail\Email::model()->where('id', '>', $last)->whereTo($this->getUser()['email'])->count(),
			\mail\Email::model()->where('id', '>', $last)->whereTo(self::STRUCTURE_EMAIL)->count(),
		];

	}

	// Les deux adresses écoutées, les requêtes HTTP fermées : rien ne sort de la machine
	private function runOffline(\Closure $run): void {

		\util\CurlLib::setLocked(TRUE);

		\mail\MailSetting::$devSendOnly = [$this->getUser()['email'], self::STRUCTURE_EMAIL];

		try {
			$run();
		} finally {
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;
		}

	}

	// Sans build(), le décor choisit l'adresse et n'a pas de saisie à juger : `oldEmail` est ce que pose l'étape `save` de
	// `Customer::properties()`, que `CustomerLib::update()` lit pour synchroniser le contact
	private function setEmail(?string $email): void {

		$eCustomer = $this->getCustomer();
		$eCustomer['oldEmail'] = $eCustomer['email'];
		$eCustomer['email'] = $email;

		\selling\CustomerLib::update($eCustomer, ['email']);

		$this->assertEquals($email, \selling\CustomerLib::getById($eCustomer['id'])['email'], 'la fiche porte l\'adresse du cas');

	}

}
?>

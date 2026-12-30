<?php
namespace pass;

/**
 * Une souscription en ligne payée par carte au même instant qu'un autre geste sur la même offre : le producteur ferme la
 * date de sa première livraison, passe l'offre à la cagnotte ou abonne le client lui-même, ou un autre client confirme la
 * sienne par virement.
 *
 * Fermer une date prend l'offre, que l'avis de paiement prend aussi avant de calculer ses livraisons
 * (`PassLib::subscribeFromSale()`) : dans un ordre comme dans l'autre, aucune livraison ne reste sur la date fermée.
 *
 * Une confirmation tient l'offre puis signe sa vente, un avis de paiement signe la sienne puis attend l'offre. Le premier que
 * MySQL arrête n'écrit rien : ici l'avis, au bout de `SimultaneousDatabaseFixture::LOCK_WAIT` secondes. Son erreur remonte à
 * la route de Stripe, qui le renvoie : un avis avalé garderait un paiement sans abonnement. L'ajout du producteur, à régler,
 * ne signe pas : il passe pendant que l'avis attend. Réglé à la saisie, il signerait, et croiserait l'avis comme la
 * confirmation.
 *
 * Le lien de l'offre abonne sans panier ni paiement : rien d'autre que ce verrou ne sépare deux envois du même client. Il
 * relit aussi derrière lui la dernière livraison du client, après laquelle son nouvel abonnement commence.
 *
 * Le décor est validé en base (`SimultaneousFixtureTest`) : celui de `ShopConfirmTest` vit dans la transaction du cas, que la
 * seconde connexion ne voit pas. Le panier s'écrit donc sans `PassLib::createBasket()`, dont la vente tire un numéro de
 * document. Seuls l'ajout du producteur et l'abonnement par le lien en tirent un, leur écriture étant le geste éprouvé.
 * Aucun appel ne part chez Stripe : l'avis se joue sur la vente, comme `\stripe\StripeLib::webhookPaymentIntent()` le passe.
 *
 * Lancement : dev/test package=pass file=SimultaneousShop
 */
class SimultaneousShopTest extends SimultaneousFixtureTest {

	const DECOR = 'Décor SimultaneousShop';

	const PAYMENT_INTENT = 'pi_zzSimultaneousShop';

	// Celles de `DATES` une fois le 10 fermé : une liste donne autant de livraisons, la première date ouverte en recevant deux
	const DATES_CLOSED = ['2026-12-17', '2026-12-17', '2026-12-24', '2026-12-31'];

	private \shop\Shop $eShop;
	private Offer $eOffer;

	private \Closure $enabledInitial;

	public function setUp(): void {

		// Une notification validée partirait pour de bon. Avant le décor : le lanceur joue tearDown() même quand il a levé
		$this->enabledInitial = \notification\NotificationSetting::$enabled;
		\notification\NotificationSetting::$enabled = fn(\structure\Structure $eStructure): bool => FALSE;

		parent::setUp();

		$this->eShop = new \shop\Shop([
			'name' => self::DECOR,
			'fqn' => 'zz-simultaneous-shop',
			'structure' => $this->eStructure,
			'type' => \shop\Shop::PRIVATE,
			'shared' => FALSE,
			'paymentTransfer' => TRUE,
			'customDisplay' => \shop\Shop::GRID,
			'productInput' => \shop\Shop::PLUS_MINUS,
		]);

		// Sans build() : il jugerait ce que le gérant saisit, ici des valeurs du décor
		\shop\Shop::model()->insert($this->eShop);

		$this->eOffer = $this->createOffer(['shops' => [$this->eShop['id']]]);

		$eOfferProduct = new OfferProduct([
			'offer' => $this->eOffer,
			'structure' => $this->eStructure,
			'product' => $this->createProduct($this->eStructure),
			'number' => 1.0,
		]);

		OfferProduct::model()->insert($eOfferProduct);

	}

	public function tearDown(): void {

		try {
			parent::tearDown();
		} finally {
			\notification\NotificationSetting::$enabled = $this->enabledInitial;
		}

	}

	/** Le producteur ferme la date pendant que l'avis de paiement attend l'offre : l'abonnement nait sur les dates d'après. */
	public function testCloseDateDuringPayment(): void {

		$eSale = $this->createBasket($this->eCustomer);
		$this->openCardPage($eSale);

		SimultaneousDatabaseFixture::play(
			fn() => $this->notice($eSale),
			$this->getOfferAwaited(),
			fn() => $this->assertTrue($this->closeFirstDate(), 'témoin : la date se ferme')
		);

		$this->assertBornOnOpenDates($eSale);

	}

	/** Le producteur passe l'offre à la cagnotte pendant que l'avis l'attend : rien ne nait, et l'argent reçu se signale. */
	public function testWalletDuringPayment(): void {

		$eSale = $this->createBasket($this->eCustomer);
		$this->openCardPage($eSale);

		$this->expectWarning('Sale #'.$eSale['id'].' of customer #'.$this->eCustomer['id'].' paid as a pass without a pass to create');

		SimultaneousDatabaseFixture::play(
			fn() => $this->notice($eSale),
			$this->getOfferAwaited(),
			function(): void {

				$eOffer = $this->loadOffer($this->eOffer);
				$eOffer['paymentMode'] = Offer::WALLET;

				OfferLib::update($eOffer, ['paymentMode']);

			}
		);

		$this->assertTrue($this->loadOffer($this->eOffer)->isWallet(), 'témoin : l\'offre est passée à la cagnotte');
		$this->assertEquals([\selling\Sale::CONFIRMED, 0, [[\payment\MethodLib::ONLINE_CARD, \payment\Payment::PAID]]], $this->readSubscription($eSale), 'aucun abonnement, et la vente garde l\'argent reçu');

	}

	/**
	 * Le producteur abonne le client, sans règlement, pendant que l'avis attend l'offre : l'ajout n'attend rien de ce que
	 * l'avis tient, et le paiement reçu fait naitre un second abonnement.
	 *
	 * Le panier d'un autre client sépare les deux ventes. L'avis, qui confirme la sienne, tient l'index des articles jusqu'à la
	 * vente suivante : les articles de l'ajout, juste après, l'attendraient.
	 */
	public function testProducerSubscribesDuringPayment(): void {

		$eSale = $this->createBasket($this->eCustomer);
		$this->openCardPage($eSale);

		$this->createBasket($this->createCustomer($this->eStructure));

		$ePassProducer = new Pass();

		SimultaneousDatabaseFixture::play(
			fn() => $this->notice($eSale),
			$this->getOfferAwaited(),
			function() use(&$ePassProducer): void {
				$ePassProducer = $this->subscribeByProducer($this->eCustomer);
			}
		);

		$this->assertEquals([\selling\Sale::DELIVERED, 2, [[\payment\MethodLib::ONLINE_CARD, \payment\Payment::PAID]]], $this->readSubscription($eSale), 'la carte payée donne son abonnement');
		$this->assertEquals([\selling\Sale::DELIVERED, 2, []], $this->readSubscription($ePassProducer['sale']), 'celui du producteur reste à régler');
		$this->assertEquals([self::DATES, self::DATES], [$this->readDates($eSale), $this->readDates($ePassProducer['sale'])], 'chacun a ses livraisons');

	}

	/** L'avis de paiement fait naitre l'abonnement pendant que la fermeture attend l'offre : sa livraison se reporte. */
	public function testPaymentDuringCloseDate(): void {

		$eSale = $this->createBasket($this->eCustomer);
		$this->openCardPage($eSale);

		$closed = SimultaneousDatabaseFixture::play(
			fn() => $this->closeFirstDate(),
			fn(string $query) => $this->findLock([$query], $this->eOffer) !== NULL,
			function() use($eSale): void {
				$this->notice($eSale);
				$this->assertEquals(self::DATES, $this->readDates($eSale), 'témoin : l\'abonnement nait sur la date encore ouverte');
			}
		);

		$this->assertTrue($closed, 'la date se ferme');
		$this->assertBornOnOpenDates($eSale);

	}

	/**
	 * Un client confirme par virement pendant que la carte d'un autre est payée. L'avis, qui attend l'offre en tenant la
	 * signature, s'annule entier, et son renvoi fait naitre l'abonnement : chaque client a le sien et son seul règlement.
	 */
	public function testPaymentCanceledThenReplayed(): void {

		$eSaleTransfer = $this->createBasket($this->eCustomer);
		$eSaleCard = $this->createBasket($this->createCustomer($this->eStructure));

		$this->openCardPage($eSaleCard);

		$canceled = FALSE;

		$ePassTransfer = SimultaneousDatabaseFixture::play(
			fn() => PassLib::confirmBasket($eSaleTransfer, $this->loadOffer($this->eOffer), \payment\MethodLib::TRANSFER, 1),
			// L'offre est prise depuis le début de la transaction, et la signature ne l'est pas encore
			fn(string $query) => $this->isLock($query, \securing\Signature::model()),
			function() use($eSaleCard, &$canceled): void {

				try {
					$this->notice($eSaleCard);
				} catch(\Exception $exception) {

					if(\ModuleModel::isLockFailure($exception) === FALSE) {
						throw $exception;
					}

					$canceled = TRUE;

				}

			}
		);

		// Sans le texte de MySQL : il se lirait comme la gêne d'un autre test lancé au même moment
		$this->assertTrue($canceled, 'l\'erreur de l\'avis arrêté remonte à la route');
		$this->assertTrue($ePassTransfer->notEmpty(), 'la souscription par virement est confirmée');
		$this->assertEquals([\selling\Sale::BASKET, 0, [[\payment\MethodLib::ONLINE_CARD, \payment\Payment::NOT_PAID]]], $this->readSubscription($eSaleCard), 'rien n\'est écrit de l\'avis arrêté');

		$this->notice($eSaleCard);

		$this->assertEquals([\selling\Sale::DELIVERED, 1, [[\payment\MethodLib::ONLINE_CARD, \payment\Payment::PAID]]], $this->readSubscription($eSaleCard), 'renvoyé, il fait naitre un abonnement, réglé une fois');
		$this->assertEquals([\selling\Sale::DELIVERED, 1, [[\payment\MethodLib::TRANSFER, \payment\Payment::NOT_PAID]]], $this->readSubscription($eSaleTransfer), 'l\'autre client garde le sien, son virement attendu');
		$this->assertEquals(self::DATES, $this->readDates($eSaleCard), 'aucune date n\'a changé');

	}

	/** Le client envoie deux fois son abonnement par le lien : l'envoi qui attend l'offre trouve l'abonné de l'autre. */
	public function testLinkSentTwiceAtOnce(): void {

		$eOffer = $this->createOffer(['key' => Offer::getNewKey()]);

		$eOfferProduct = new OfferProduct([
			'offer' => $eOffer,
			'structure' => $this->eStructure,
			'product' => $this->createProduct($this->eStructure),
			'number' => 1.0,
		]);

		OfferProduct::model()->insert($eOfferProduct);

		$fails = [];

		$send = function(string $rank) use($eOffer, &$fails): void {

			$fw = new \FailWatch();

			$ePass = $this->buildLinkPass($eOffer);

			PassLib::subscribeFromLink($ePass, $ePass['conditions']);

			$fails[$rank] = array_column($fw->get(), 1);

		};

		$this->withContracts(fn() => SimultaneousDatabaseFixture::play(
			fn() => $send('celui qui attend'),
			$this->getOfferAwaited($eOffer),
			fn() => $send('le premier')
		));

		$this->assertEquals(['le premier' => [], 'celui qui attend' => ['Pass::customer.shopDuplicate']], $fails, 'un envoi abonne, l\'autre est refusé');
		$this->assertEquals(1, Pass::model()->whereOffer($eOffer)->whereCustomer($this->eCustomer)->count(), 'un seul abonnement');

	}

	/**
	 * Le client, abonné aux 10 et 17 et livré du 10, reprend l'offre au 24 par le lien. Le producteur décale au 24 sa dernière
	 * livraison pendant que l'envoi attend l'offre : l'envoi est refusé.
	 */
	public function testLastDeliveryMovedDuringLink(): void {

		$eOffer = $this->createOffer(['key' => Offer::getNewKey()]);

		$eOfferProduct = new OfferProduct([
			'offer' => $eOffer,
			'structure' => $this->eStructure,
			'product' => $this->createProduct($this->eStructure),
			'number' => 1.0,
		]);

		OfferProduct::model()->insert($eOfferProduct);

		$ePass = $this->createPass($eOffer, array_slice(self::DATES, 0, 2));
		$this->setDone($ePass, 1);

		$ePassNext = $this->buildLinkPass($eOffer, self::DATES[2]);

		$this->assertTrue(PassLib::checkLink($ePassNext, $ePassNext['conditions']), 'témoin : avant le décalage, le 24 est accepté');

		$fw = new \FailWatch();

		$this->withContracts(fn() => SimultaneousDatabaseFixture::play(
			fn() => PassLib::subscribeFromLink($ePassNext, $ePassNext['conditions']),
			$this->getOfferAwaited($eOffer),
			function() use($ePass): void {

				$eDelivery = $this->getDelivery($ePass, 2);
				$eDelivery['date'] = self::DATES[2];

				$this->assertTrue(DeliveryLib::move($eDelivery), 'témoin : la dernière livraison passe au 24');

			}
		));

		$this->assertEquals(['Pass::startAt.closed'], array_column($fw->get(), 1), 'le 24 n\'est plus après elle');
		$this->assertEquals(1, Pass::model()->whereOffer($eOffer)->whereCustomer($this->eCustomer)->count(), 'aucun abonnement de plus');

	}

	/** L'abonnement payé, dont aucune livraison ne tombe le 10, ni l'échéance. */
	private function assertBornOnOpenDates(\selling\Sale $eSale): void {

		$this->assertEquals(['2026-12-10'], $this->loadOffer($this->eOffer)['closedDates'], 'témoin : le 10 est fermé');
		$this->assertEquals([\selling\Sale::DELIVERED, 1, [[\payment\MethodLib::ONLINE_CARD, \payment\Payment::PAID]]], $this->readSubscription($eSale), 'un abonnement, réglé une fois');
		$this->assertEquals(self::DATES_CLOSED, $this->readDates($eSale), 'aucune livraison sur la date fermée');
		$this->assertEquals('2026-12-17', Payment::model()->wherePass('IN', $this->getPasses($eSale))->getValue('dueAt'), 'l\'échéance suit la première livraison');

	}

	/**
	 * L'abonnement que la page d'un lien passe à `PassLib::subscribeFromLink()`. Le nom, la commune et le téléphone que F9 n'a
	 * pas sont posés sur l'offre lue, sans s'écrire : d'autres tests lisent cette structure.
	 */
	private function buildLinkPass(Offer $eOffer, string $startAt = self::DATES[0]): Pass {

		$eOfferLink = $this->loadOffer($eOffer);
		$eOfferLink['cOfferProduct'] = OfferProductLib::getByOffer($eOfferLink);
		OfferLib::fillKey($eOfferLink);

		$eOfferLink['structure']->merge([
			'legalName' => self::DECOR,
			'legalCity' => 'Riom',
			'phone' => '0639980000',
		]);

		$ePass = new Pass([
			'structure' => $this->eStructure,
			'offer' => $eOfferLink,
			'customer' => \selling\CustomerLib::getById($this->eCustomer['id']),
			'startAt' => $startAt,
		]);

		PassLib::fillConditions($ePass);

		return $ePass;

	}

	/**
	 * Joue `$run` sous la fonctionnalité Abonnements, et comme si la structure avait déjà vendu : la première vente d'une
	 * structure le note (`\selling\SaleLib::create()`), et F9 le garderait une fois le décor retiré. Les deux réglages ne changent
	 * que dans ce processus.
	 */
	private function withContracts(\Closure $run): mixed {

		$eFeature = $this->eStructure->conf(\structure\Feature::class);
		$initial = $eFeature->extracts(['hasContracts', 'hasSales']);

		$eFeature->merge(['hasContracts' => TRUE, 'hasSales' => TRUE]);

		try {
			return $run();
		} finally {
			$eFeature->merge($initial);
		}

	}

	/**
	 * La requête où une souscription attend l'offre. À défaut de ce verrou, l'écriture de l'abonnement, quand tout ce qu'elle
	 * lit de l'offre est lu : l'autre geste se joue quand même, et le cas dit ce que le verrou retiré laisse passer.
	 */
	private function getOfferAwaited(Offer $eOffer = new Offer()): \Closure {

		if($eOffer->empty()) {
			$eOffer = $this->eOffer;
		}

		$mPass = Pass::model();

		return fn(string $query) => (
			$this->findLock([$query], $eOffer) !== NULL or
			str_starts_with($query, 'INSERT INTO `'.$mPass->getDatabase().'`.`'.$mPass->getTable().'`(')
		);

	}

	/** « Ajouter un abonné », sans règlement, comme la route l'écrit. */
	private function subscribeByProducer(\selling\Customer $eCustomer): Pass {

		$ePass = new Pass([
			'structure' => $this->eStructure,
			'offer' => OfferLib::getWithProducts($this->eOffer['id']),
		]);

		$fw = new \FailWatch();

		$ePass->build(PassLib::getPropertiesCreate(), [
			'customer' => $eCustomer['id'],
			'startAt' => self::DATES[0],
			'price' => self::PRICE,
		], new \PropertyList('create'));

		PassLib::buildPayment($ePass, []);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Souscription refusée : '.json_encode($fw->get())));

		$this->withContracts(fn() => PassLib::subscribe($ePass));

		return $ePass;

	}

	private function closeFirstDate(): bool {
		return DeliveryLib::closeDate(new \Collection([$this->loadOffer($this->eOffer)]), '2026-12-10');
	}

	/** Le panier que `PassLib::createBasket()` laisse au client, relu comme la route le lit. */
	private function createBasket(\selling\Customer $eCustomer): \selling\Sale {

		$eSale = $this->createSale([
			'customer' => $eCustomer,
			'preparationStatus' => \selling\Sale::BASKET,
			'priceIncludingVat' => self::PRICE,
			'priceExcludingVat' => self::PRICE,
			'deliveredAt' => self::DATES[0],
			'shop' => $this->eShop,
		]);

		// Sans le Lib, qui recalculerait la vente. Au taux zéro, celui du produit du contenu (`createProduct()`) : les parts par
		// taux de l'offre sont celles du panier
		$eItem = new \selling\Item([
			'structure' => $eSale['structure'],
			'sale' => $eSale,
			'customer' => $eCustomer,
			'product' => $this->eProduct,
			'name' => self::DECOR,
			'profile' => $eSale['profile'],
			'type' => $eSale['type'],
			'status' => $eSale['preparationStatus'],
			'nature' => \selling\Item::SERVICE,
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			'unitPrice' => self::PRICE,
			'number' => 1.0,
			'price' => self::PRICE,
			'netPriceIncludingVat' => self::PRICE,
			'netPriceExcludingVat' => self::PRICE,
			'vatRate' => 0.0,
			'vatCode' => \selling\Item::E,
			'deliveredAt' => $eSale['deliveredAt'],
		]);

		\selling\Item::model()->insert($eItem);

		return PassLib::getBasket($this->eOffer, $this->eShop, $eCustomer);

	}

	/** Le règlement que laisse l'ouverture de la page de carte. */
	private function openCardPage(\selling\Sale $eSale): void {

		\payment\PaymentTransactionLib::replaceCollection(\selling\SaleLib::getById($eSale['id']), new \Collection([
			new \payment\Payment([
				'sale' => $eSale,
				'amountIncludingVat' => self::PRICE,
				'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::ONLINE_CARD),
				'status' => \payment\Payment::NOT_PAID,
				'externalId' => self::PAYMENT_INTENT.$eSale['id'],
			]),
		]));

	}

	/** L'avis de paiement, sur la vente relue. */
	private function notice(\selling\Sale $eSale): void {

		$eSalePaid = \selling\SaleLib::getById($eSale['id']);
		$eSalePaid['shop']['structure'] = $eSalePaid['structure'];

		\shop\SaleLib::paymentSucceeded($eSalePaid, [
			'id' => 'evt_zzSimultaneousShop'.$eSale['id'],
			'data' => ['object' => [
				'id' => self::PAYMENT_INTENT.$eSale['id'],
				'amount_received' => (int)round(self::PRICE * 100),
				'metadata' => ['type' => 'pass'],
			]],
		]);

	}

	private function getPasses(\selling\Sale $eSale): \Collection {

		return Pass::model()
			->select(['id'])
			->whereSale($eSale)
			->getCollection();

	}

	/**
	 * L'état de la vente, le nombre d'abonnements de son client à l'offre, et chaque règlement de la vente.
	 *
	 * @return array{0: string, 1: int, 2: array<int, array{0: string, 1: string}>}
	 */
	private function readSubscription(\selling\Sale $eSale): array {

		$payments = [];

		foreach(\payment\PaymentTransactionLib::getAll($eSale) as $ePayment) {
			$payments[] = [$ePayment['method']['fqn'], $ePayment['status']];
		}

		return [
			\selling\SaleLib::getById($eSale['id'])['preparationStatus'],
			Pass::model()->whereOffer($this->eOffer)->whereCustomer($eSale['customer'])->count(),
			$payments,
		];

	}

	/** Les dates des livraisons de l'abonnement né de la vente, en ordre croissant. */
	private function readDates(\selling\Sale $eSale): array {

		return array_values(Delivery::model()
			->select(['date'])
			->wherePass('IN', $this->getPasses($eSale))
			->sort(['date' => SORT_ASC])
			->getCollection()
			->getColumn('date'));

	}

	#[\Override]
	protected function clean(): void {

		// Ce que le décor commun n'écrit pas, retiré avant les offres et les abonnements qui y mènent
		$cOffer = Offer::model()
			->select(['id'])
			->whereStructure('IN', $this->cStructure)
			->whereName(self::DECOR)
			->getCollection();

		if($cOffer->notEmpty()) {

			$cPass = Pass::model()
				->select(['id'])
				->whereOffer('IN', $cOffer)
				->getCollection();

			if($cPass->notEmpty()) {
				PassProduct::model()->wherePass('IN', $cPass)->delete();
			}

			OfferProduct::model()->whereOffer('IN', $cOffer)->delete();

		}

		parent::clean();

		\shop\Shop::model()
			->whereStructure('IN', $this->cStructure)
			->whereName(self::DECOR)
			->delete();

	}

}
?>

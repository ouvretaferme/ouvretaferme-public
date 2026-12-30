<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le renouvellement d'un abonnement (lot S2-3, arbitrage N1) à sa dernière livraison : la fiche propose « Renouveler
 * l'abonnement », qui ouvre « Ajouter un abonné » au client posé, sur la même offre, à partir de la première date
 * d'après la dernière livraison. L'abonnement à qui il ne reste qu'une livraison ne court plus (`Pass::isRunning()`) :
 * l'ajout l'accepte sans y voir un doublon, et le panneau du groupe propose son client. Le renouvellement d'un abonnement
 * qui court encore est dans `RenewEarly`.
 *
 * Le panneau, son champ « Règlement » et son envoi s'atteignent aussi par leur adresse, avec l'abonnement dans `from` :
 * une offre archivée, un client professionnel, un abonnement déjà suivi d'un autre, celui d'une autre offre et celui d'une
 * autre structure ferment les trois, que l'abonnement soit en cours ou résilié.
 *
 * « À renouveler », dans la page des abonnements, garde un terminé trente jours, tant qu'aucun carnet ne le suit. Elle lit
 * le même suivant que la fiche et que la page d'une date.
 *
 * L'horloge est le dimanche 29 novembre 2026, et l'offre livre deux fois, chaque jeudi : le 3 et le 10 décembre.
 *
 * Lancement : dev/test package=pass file=Renew
 */
class RenewTest extends PassFixtureTest {

	use \structure\PageReplayFixture;

	const TODAY = '2026-11-29';

	const OFFER = [
		'name' => 'Panier du jeudi',
		'type' => Offer::DATES,
		'deliveries' => 2,
		'frequency' => Offer::W1,
		'weekday' => 4,
		'dates' => NULL,
		'price' => 20.0,
	];

	public function testRunning(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribe($eOffer);

		$this->assertEquals(1, PassLib::countRunningByCustomer($eOffer, $this->getCustomer()), 'deux livraisons à faire, l\'abonnement court');
		$this->assertEquals([$this->getCustomer()['id']], PassLib::getRunningCustomers($eOffer)->getIds(), 'le panneau du groupe écarte le client');

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()));

		$this->assertEquals(0, PassLib::countRunningByCustomer($eOffer, $this->getCustomer()), 'une livraison faite et une à faire, il ne court plus');
		$this->assertEquals([], PassLib::getRunningCustomers($eOffer)->getIds(), 'le panneau du groupe propose le client');

		// Une offre d'une seule livraison : rien de fait, l'abonnement court encore
		$eOfferOne = $this->createOffer(['name' => 'Colis unique', 'deliveries' => 1] + self::OFFER);
		$ePassOne = $this->subscribe($eOfferOne);

		$this->assertEquals(1, PassLib::countRunningByCustomer($eOfferOne, $this->getCustomer()), 'une seule livraison, pas encore faite : l\'abonnement court');
		$this->assertFalse($this->getRenewable($ePassOne)->acceptRenew(), 'pas de renouvellement avant la livraison');

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePassOne)->first()));
		$this->assertTrue($this->getRenewable($ePassOne)->acceptRenew(), 'la livraison faite, le carnet suivant se prend');

	}

	public function testAcceptRenew(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribe($eOffer);

		$this->assertFalse($this->getRenewable($ePass)->acceptRenew(), 'deux livraisons à faire, pas de renouvellement');

		$cDelivery = $this->getDeliveries($ePass);
		$this->assertTrue(DeliveryLib::done($cDelivery->first()));

		$ePassRenewable = $this->getRenewable($ePass);

		$this->assertTrue($ePassRenewable->acceptRenew(), 'il reste la dernière livraison');
		$this->assertEquals('2026-12-10', $ePassRenewable['lastDate']);
		$this->assertEquals(['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07'], $ePassRenewable['renewStarts'], 'les jeudis d\'après la dernière livraison');

		$this->assertTrue(DeliveryLib::done($cDelivery->last()));
		$this->assertEquals(Pass::CLOSED, PassLib::getById($ePass['id'], ['status'])['status'], 'prémisse : tout livré, l\'abonnement est terminé');
		$this->assertTrue($this->getRenewable($ePass)->acceptRenew(), 'un abonnement terminé se renouvelle');

		// Écrit sans build() : seul compte le statut que l'archivage laisse
		Offer::model()->update($eOffer, ['status' => Offer::ARCHIVED]);
		$this->assertFalse($this->getRenewable($ePass)->acceptRenew(), 'une offre archivée ne se renouvelle pas');
		Offer::model()->update($eOffer, ['status' => Offer::ACTIVE]);

		// Écrit sans build() : la résiliation n'est pas le sujet du test, seul compte le statut qu'elle laisse
		Pass::model()->update($ePass, ['status' => Pass::CANCELED]);
		$this->assertFalse($this->getRenewable($ePass)->acceptRenew(), 'un abonnement résilié ne se renouvelle pas');

	}

	// Une liste de dates épuisée n'a plus de première livraison à proposer
	public function testListExhausted(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer([
			'frequency' => '',
			'weekday' => NULL,
			'dates' => ['2026-12-03', '2026-12-10'],
		] + self::OFFER);

		$ePass = $this->subscribe($eOffer);
		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()));

		$ePassRenewable = $this->getRenewable($ePass);

		$this->assertEquals([], $ePassRenewable['renewStarts']);
		$this->assertFalse($ePassRenewable->acceptRenew(), 'aucune date après la dernière livraison, pas de bouton');

	}

	public function testPanel(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribe($eOffer);

		$action = $this->openPanel($eOffer, $ePass);
		$this->assertFalse($action instanceof \ViewAction, 'deux livraisons à faire, le panneau ne s\'ouvre pas ('.get_class($action).')');

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()));

		$data = $this->getViewData($this->openPanel($eOffer, $ePass));

		$this->assertEquals($ePass['id'], $data->ePassFrom['id']);
		$this->assertEquals(['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07'], $data->starts, 'les premières livraisons d\'après la dernière');
		$this->assertEquals('2026-12-17', $data->start);

		$html = (string)new PassUi()->create($data->eOffer, $data->ePassFrom, $data->starts, $data->datesByStart, $data->priceByStart, $data->start, $data->paymentsMax, $data->cPayment, $data->cMethod, new \Collection(), $data->walletShare)->body;

		$this->assertEquals(1, preg_match('/<input(?=[^>]*name="from")(?=[^>]*value="'.$ePass['id'].'")[^>]*>/', $html), 'le panneau poste l\'abonnement renouvelé, que la route juge');

	}

	public function testRenew(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribe($eOffer);

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()));

		// Une date d'avant la dernière livraison
		$this->assertFailed($this->renew($eOffer, $ePass, ['startAt' => '2026-12-10']), 'startAt.offered', 'la première livraison suit la dernière du carnet en cours');

		// Un autre client que celui de l'abonnement
		$eCustomerOther = $this->getCustomerOther();
		$this->assertFailed($this->renew($eOffer, $ePass, ['customer' => $eCustomerOther['id']]), 'customer.renewed', 'le renouvellement garde son client');

		$this->assertEquals(1, Pass::model()->whereOffer($eOffer)->count(), 'aucun refus n\'a rien écrit');

		// Le renouvellement
		$action = $this->renew($eOffer, $ePass);
		$this->assertTrue($action instanceof \RedirectAction, get_class($action));

		$ePassNew = Pass::model()
			->select(['id', 'customer', 'startAt', 'status'])
			->whereOffer($eOffer)
			->whereId('!=', $ePass['id'])
			->get();

		$this->assertTrue($ePassNew['customer']->is($this->getCustomer()));
		$this->assertEquals('2026-12-17', $ePassNew['startAt']);
		$this->assertEquals(Pass::ACTIVE, $ePassNew['status']);

		$this->assertFalse($this->getRenewable($ePass)->acceptRenew(), 'l\'abonnement renouvelé n\'a plus de bouton');

		// Un second envoi trouve le carnet neuf, qui court
		$action = $this->renew($eOffer, $ePass);
		$this->assertFalse($action instanceof \RedirectAction, 'un second renouvellement est refusé ('.get_class($action).')');
		$this->assertEquals(2, Pass::model()->whereOffer($eOffer)->count(), 'un seul carnet neuf');

		// Renouvelé, le carnet se corrige tant qu'il lui reste une livraison à faire
		$eDeliveryDone = $this->getDeliveries($ePass)->first();
		\pass\PassLib::fillRenew($eDeliveryDone['pass']);

		$this->assertTrue($eDeliveryDone->acceptUndo(), 'renouvelé, une livraison à faire : la première se remet à livrer');
		$this->assertTrue(DeliveryLib::undo($eDeliveryDone), 'et sous les verrous');
		$this->assertEquals(Delivery::PLANNED, Delivery::model()->select(['status'])->whereId($eDeliveryDone)->get()['status']);

		// Terminé, il lui reste une livraison faite quand la dernière se remet à livrer
		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()) and DeliveryLib::done($this->getDeliveries($ePass)->last()));
		$eDeliveryLast = $this->getDeliveries($ePass)->last();
		\pass\PassLib::fillRenew($eDeliveryLast['pass']);

		$this->assertTrue($eDeliveryLast->acceptUndo(), 'la dernière se remet à livrer : il ne reste qu\'elle');

	}

	public function testFromArchivedOffer(): void {

		[$eOffer, $passes] = $this->subscribeStates();

		// Sans build() : seul compte le statut que l'archivage laisse
		Offer::model()->update($eOffer, ['status' => Offer::ARCHIVED]);

		foreach($passes as $state => $ePass) {
			$this->assertFromRefused($eOffer, $ePass, 'Pass::offer.closed', 'offre archivée, abonnement '.$state);
		}

		Offer::model()->update($eOffer, ['status' => Offer::ACTIVE]);

		$this->assertFromAccepted($eOffer, $passes);

	}

	public function testFromProfessional(): void {

		[$eOffer, $passes] = $this->subscribeStates();

		foreach($passes as $state => $ePass) {

			// Sans build() : l'étape `category.pass` refuserait la fiche d'un abonnement encore livré, et seul compte le type
			\selling\Customer::model()->update($ePass['customer'], ['type' => \selling\Customer::PRO]);

			$this->assertFromRefused($eOffer, $ePass, ($state === 'en cours') ? 'Pass::from.renew' : 'Pass::from.resume', 'client professionnel, abonnement '.$state);

			\selling\Customer::model()->update($ePass['customer'], ['type' => \selling\Customer::PRIVATE]);

		}

		$this->assertFromAccepted($eOffer, $passes);

	}

	public function testFromFollowed(): void {

		[$eOffer, $passes] = $this->subscribeStates();

		$this->assertFromAccepted($eOffer, $passes);

		foreach($passes as $state => $ePass) {
			$this->assertFromRefused($eOffer, $ePass, ($state === 'en cours') ? 'Pass::from.renew' : 'Pass::from.resume', 'un autre abonnement pris depuis, abonnement '.$state);
		}

	}

	public function testFromOtherOffer(): void {

		[$eOffer, $passes] = $this->subscribeStates();

		$eOfferOther = $this->createOffer(['name' => 'Autre panier', 'deliveries' => 3] + self::OFFER);

		foreach($passes as $state => $ePass) {
			$this->assertFromForeign($eOfferOther, $ePass, 'ouvert depuis une autre offre, abonnement '.$state);
		}

		$this->assertFromAccepted($eOffer, $passes);

	}

	// L'abonnement de F2 accepterait un renouvellement chez elle, en cours puis résilié : ici, il n'est pas de l'offre
	public function testFromOtherStructure(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribeForeign();

		$eStructureForeign = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		// Sans build(), comme `setContracts()` sur la structure du test
		$eFeature = \structure\FeatureLib::readByStructure($eStructureForeign);
		$eFeature['hasContracts'] = TRUE;
		\structure\FeatureLib::update($eFeature, ['hasContracts']);

		$acceptFrom = fn() => $this->inStructure($eStructureForeign, fn() => $this->getRenewable($ePass)->acceptFrom());

		$this->assertTrue($this->inStructure($eStructureForeign, fn() => DeliveryLib::done($this->getDeliveries($ePass)->first())), 'décor : sa première livraison faite');

		$this->assertTrue($acceptFrom(), 'témoin : chez elle, il se renouvelle');
		$this->assertFromForeign($eOffer, $ePass, 'une autre structure, abonnement en cours');

		// Sans build() : la résiliation n'est pas le sujet du test, seule compte la date qu'elle laisse à sa dernière livraison
		Pass::model()->update($ePass, ['canceledAt' => \Clock::datetime()]);

		$this->assertTrue($acceptFrom(), 'témoin : chez elle, son client se réabonne');
		$this->assertFromForeign($eOffer, $ePass, 'une autre structure, abonnement résilié');

	}

	// Le carnet suivant pris, une livraison se remet à livrer, sauf quand c'est la seule livraison de l'abonnement
	public function testUndoOnlyDelivery(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['deliveries' => 1] + self::OFFER);
		$ePass = $this->subscribe($eOffer);

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()));
		$this->assertTrue($this->renew($eOffer, $ePass, ['startAt' => '2026-12-10']) instanceof \RedirectAction, 'décor : le carnet suivant pris');

		$eDeliveryDone = $this->getDeliveries($ePass)->first();
		\pass\PassLib::fillRenew($eDeliveryDone['pass']);

		$this->assertFalse($eDeliveryDone->acceptUndo(), 'renouvelé, sa seule livraison ne se remet pas à livrer');
		$this->assertFalse(DeliveryLib::undo($eDeliveryDone), 'refusé sous les verrous');
		$this->assertEquals(Delivery::DONE, Delivery::model()->select(['status'])->whereId($eDeliveryDone)->get()['status']);

	}

	// Sous le verrou de l'offre : une livraison décalée après la première du carnet neuf refuse le renouvellement
	public function testLastDateUnderLock(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribe($eOffer);

		$cDelivery = $this->getDeliveries($ePass);
		$this->assertTrue(DeliveryLib::done($cDelivery->first()));

		$ePassFrom = $this->getRenewable($ePass);

		$ePassNew = new Pass([
			'structure' => $this->eStructure,
			'offer' => $eOffer,
			'from' => $ePassFrom,
		]);

		$fw = new \FailWatch();

		$ePassNew->build(PassLib::getPropertiesCreate(), [
			'customer' => $this->getCustomer()['id'],
			'startAt' => '2026-12-17',
			'price' => $eOffer['price'],
		], new \PropertyList('create'));

		PassLib::buildPayment($ePassNew, []);

		$this->assertTrue($fw->ok(), 'prémisse : la construction passe');

		// Écrit sans build() : seule compte la date que le décalage laisse, entre la construction et le verrou
		Delivery::model()->update($cDelivery->last(), ['date' => '2026-12-17']);

		$this->assertTrue($this->catchFail(fn() => PassLib::subscribe($ePassNew)), 'la date est rejugée sous le verrou');
		$this->assertEquals(1, Pass::model()->whereOffer($eOffer)->count(), 'rien n\'est écrit');

	}

	// La fonctionnalité Abonnements sur la structure du décor, que `acceptSubscribe()` exige
	public function setUp(): void {

		parent::setUp();

		$this->setContracts();

		$this->assertTrue($this->eStructure->acceptContracts(), 'prémisse : la structure du décor ouvre les abonnements');

	}

	// L'ajout par groupe construit ses abonnements sans abonnement renouvelé : il propose le client qui ne court plus
	public function testCollection(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribe($eOffer);

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()));

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreateCollection', 'POST', [
			'offer' => $eOffer['id'],
			'customers' => [$this->getCustomer()['id'], $this->getCustomerOther()['id']],
			'startAt' => '2026-12-03',
			'price' => $eOffer['price'],
			'payments' => 1,
		]));

		$this->assertTrue($action instanceof \RedirectAction, 'l\'ajout par groupe aboutit ('.get_class($action).')');

		$cPass = Pass::model()
			->select(['customer', 'startAt'])
			->whereOffer($eOffer)
			->whereId('>', $ePass['id'])
			->getCollection();

		$this->assertEquals(2, $cPass->count(), 'un abonnement par client, celui qui ne court plus compris');
		$this->assertEquals(['2026-12-03', '2026-12-03'], $cPass->getColumn('startAt'), 'la date de l\'offre, sans borne de renouvellement');

	}

	/**
	 * L'ajout d'un groupe lit les abonnés de l'offre une fois pour tous ses clients, puis relit chacun sous le verrou de
	 * l'offre, avant d'écrire sa souscription.
	 */
	public function testCollectionReadsSubscribersOnce(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$this->subscribe($eOffer);

		$customers = [];

		foreach(['Un', 'Deux', 'Trois', 'Quatre'] as $firstName) {
			$customers[] = $this->createCustomer($firstName)['id'];
		}

		$add = function(array $customers, ?\Action &$action) use($eOffer): array {
			return \Database::capture(function() use($customers, $eOffer, &$action) {
				$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreateCollection', 'POST', [
					'offer' => $eOffer['id'],
					'customers' => $customers,
					'startAt' => '2026-12-03',
					'price' => $eOffer['price'],
					'payments' => 1,
				]));
			});
		};

		$countReads = fn(array $queries) => count(array_filter($queries, fn(string $query) => (
			str_contains($query, '`pass` AS `m1` WHERE ((`offer` = '.$eOffer['id'].'))') and
			str_contains($query, "(`status` = 'active')")
		)));

		// Le déjà abonné en dernier : les quatre autres se vérifient avant que son refus arrête l'envoi
		$queries = $add([...$customers, $this->getCustomer()['id']], $action);

		$this->assertEquals([\FailAction::class, ['Pass::customer.duplicate', 'Pass::customersCollection']], $this->describeAction($action), 'le groupe est refusé sur le client déjà abonné');
		$this->assertEquals(1, $countReads($queries), 'cinq clients vérifiés, une lecture des abonnés de l\'offre');

		$queriesAdded = $add($customers, $action);

		$this->assertTrue($action instanceof \RedirectAction, 'sans lui, le groupe s\'ajoute');
		$this->assertEquals(1 + count($customers), $countReads($queriesAdded), 'la même lecture, puis une par client sous le verrou');

	}

	/**
	 * La fiche lie chaque abonnement à ses voisins du même client sur l'offre, dans l'ordre de souscription : celui d'avant,
	 * et le premier d'après qui n'est pas résilié, ou le premier d'après quand ils le sont tous. Cinq à la suite : le
	 * deuxième et le troisième résiliés, le quatrième terminé, le cinquième en cours. Un résilié n'est pas un renouvellement.
	 */
	public function testNeighbors(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$eOfferOther = $this->createOffer(['name' => 'Panier du jeudi, autre offre'] + self::OFFER);

		$ePassFirst = $this->subscribe($eOffer);

		$this->assertNeighbors($ePassFirst, new Pass(), new Pass(), 'un seul abonnement, aucun voisin');

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePassFirst)->first()));
		$ePassSecond = $this->subscribeStarted($eOffer, $this->getCustomer());

		// Ni un autre client sur l'offre, ni le même client sur une autre offre ne sont des voisins
		$this->subscribe($eOffer, eCustomer: $this->getCustomerOther());
		$this->subscribe($eOfferOther);

		$this->cancelAfterFirst($ePassSecond);

		$ePassThird = $this->subscribeStarted($eOffer, $this->getCustomer());
		$this->cancelAfterFirst($ePassThird);

		$this->assertEquals([Pass::CANCELED, Pass::CANCELED], [PassLib::getById($ePassSecond['id'])['status'], PassLib::getById($ePassThird['id'])['status']], 'décor : le deuxième et le troisième sont résiliés, sans livraison à venir');

		$this->assertNeighbors($ePassFirst, new Pass(), $ePassSecond, 'tous les suivants résiliés, le premier mène à celui qui le suit');
		$this->assertFalse($this->getRenewable($ePassFirst)['renewed'], 'deux suivants résiliés ne renouvellent pas le premier');

		$ePassFourth = $this->subscribe($eOffer);

		$this->assertNeighbors($ePassFirst, new Pass(), $ePassFourth, 'le quatrième en cours, le premier y mène sans passer par les résiliés');
		$this->assertNeighbors($ePassSecond, $ePassFirst, $ePassFourth, 'le deuxième, résilié, y mène aussi');
		$this->assertNeighbors($ePassFourth, $ePassThird, new Pass(), 'le quatrième revient au troisième, résilié');
		$this->assertNeighbors($ePassThird, $ePassSecond, $ePassFourth, 'et le troisième au deuxième');

		$this->assertTrue($this->getRenewable($ePassFirst)['renewed'], 'le quatrième renouvelle le premier');

		$this->doneAll($ePassFourth);
		$ePassFifth = $this->subscribe($eOffer);

		$this->assertEquals(Pass::CLOSED, PassLib::getById($ePassFourth['id'])['status'], 'décor : le quatrième est terminé');
		$this->assertNeighbors($ePassFirst, new Pass(), $ePassFourth, 'terminé, le quatrième reste le premier non résilié');
		$this->assertNeighbors($ePassFourth, $ePassThird, $ePassFifth, 'et mène au cinquième');

	}

	// Livré pour la dernière fois le lundi 21 décembre, un terminé se propose à renouveler jusqu'au 19 janvier
	public function testConsoleClosedThirtyDays(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['name' => 'Panier du lundi', 'weekday' => 1] + self::OFFER);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-14']);

		$this->assertEquals([], $this->getConsoleData()->cPassRenew->getIds(), 'témoin : rien de livré, il n\'est pas à renouveler');

		$this->doneAll($ePass);

		$this->assertEquals([Pass::CLOSED, '2026-12-21'], [PassLib::getById($ePass['id'])['status'], $this->getDeliveries($ePass)->last()['date']], 'décor : terminé le 21 décembre');

		$this->setClock('2027-01-19');
		$this->assertEquals([$ePass['id']], $this->getConsoleData()->cPassRenew->getIds(), 'à renouveler vingt-neuf jours après');

		$this->setClock('2027-01-20');
		$this->assertEquals([], $this->getConsoleData()->cPassRenew->getIds(), 'plus au trentième jour');
		$this->assertTrue($this->getRenewable($ePass)->acceptRenew(), 'sa fiche le propose toujours');

	}

	public function testConsoleClosedFollowed(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribe($eOffer);

		$this->doneAll($ePass);

		$this->assertEquals([$ePass['id']], $this->getConsoleData()->cPassRenew->getIds(), 'témoin : terminé, il est à renouveler');

		$ePassNext = $this->subscribe($eOffer);

		$this->assertEquals([], $this->getConsoleData()->cPassRenew->getIds(), 'suivi d\'un autre, il ne l\'est plus');

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePassNext)->first()));
		$this->cancelAfterFirst($ePassNext);

		$this->assertEquals([$ePass['id']], $this->getConsoleData()->cPassRenew->getIds(), 'le suivant résilié, il y revient, et le résilié n\'y entre pas');

	}

	/**
	 * La page des abonnements, la fiche et la page d'une date lisent le même suivant. Chaque client porte sa suite de
	 * carnets sur l'offre, un seul par défaut, et le premier se lit.
	 */
	public function testConsoleRenewed(): void {

		$cases = [
			'seul' => [[], FALSE],
			'suivi d\'un en cours' => [[Pass::ACTIVE], TRUE],
			'suivi d\'un résilié' => [[Pass::CANCELED], FALSE],
			'suivi d\'un résilié puis d\'un en cours' => [[Pass::CANCELED, Pass::ACTIVE], TRUE],
			'suivi d\'un en cours puis d\'un résilié' => [[Pass::ACTIVE, Pass::CANCELED], TRUE],
			'suivi sur une autre offre' => [[], FALSE],
			'suivi par un autre client' => [[], FALSE],
		];

		$customers = [];

		foreach(array_keys($cases) as $position => $case) {
			$customers[$case] = $this->createCustomer('Suite '.$position);
		}

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$eOfferOther = $this->createOffer(['name' => 'Panier du jeudi, autre offre'] + self::OFFER);

		$cPass = new \Collection();
		$passes = [];

		foreach($cases as $case => [$followers]) {

			$ePass = $this->subscribeStarted($eOffer, $customers[$case]);

			foreach($followers as $status) {

				$ePassNext = $this->subscribeStarted($eOffer, $customers[$case]);

				if($status === Pass::CANCELED) {
					$this->cancelAfterFirst($ePassNext);
				}

				$this->assertEquals($status, PassLib::getById($ePassNext['id'])['status'], 'décor, '.$case);

			}

			$passes[$case] = $ePass;
			$cPass[$ePass['id']] = PassLib::getById($ePass['id'], Pass::getSelection());

		}

		$this->subscribeStarted($eOfferOther, $customers['suivi sur une autre offre']);
		$this->subscribeStarted($eOffer, $this->getCustomerOther());

		$cPassConsole = $this->getConsoleData()->cPass;
		PassLib::fillRenewedByPasses($cPass);

		foreach($cases as $case => [, $renewed]) {

			$ePass = $passes[$case];

			$this->assertEquals($renewed, $cPassConsole[$ePass['id']]['renewed'], $case.' : la page des abonnements');
			$this->assertEquals($renewed, $this->getRenewable($ePass)['renewed'], $case.' : la fiche');
			$this->assertEquals($renewed, $cPass[$ePass['id']]['renewed'], $case.' : la page d\'une date');

		}

	}

	// Un abonné dont la première des deux livraisons est faite : son client peut reprendre un carnet
	private function subscribeStarted(Offer $eOffer, \selling\Customer $eCustomer): Pass {

		$ePass = $this->subscribe($eOffer, eCustomer: $eCustomer);

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : première livraison faite');

		return $ePass;

	}

	// Chaque livraison marquée faite le jour de sa date
	private function doneAll(Pass $ePass): void {

		foreach($this->getDeliveries($ePass) as $eDelivery) {
			$this->setClock($eDelivery['date']);
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée le '.$eDelivery['date']);
		}

	}

	private function cancelAfterFirst(Pass $ePass): void {

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $this->getDeliveries($ePass)->first()['id'],
		])), 'décor : résilié après sa première livraison');

	}

	private function assertNeighbors(Pass $ePass, Pass $ePassPrevious, Pass $ePassNext, string $message): void {

		$ePass = $this->getRenewable($ePass);

		$this->assertTrue($ePass['ePassPrevious']->is($ePassPrevious), $message.' (précédent)');
		$this->assertTrue($ePass['ePassNext']->is($ePassNext), $message.' (suivant)');

	}

	private function getRenewable(Pass $ePass): Pass {

		$ePass = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillRenew($ePass);

		return $ePass;

	}

	private function openPanel(Offer $eOffer, Pass $ePass): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/pass', 'create', 'GET', ['offer' => $eOffer['id'], 'from' => $ePass['id']]));
	}

	/**
	 * Un abonnement de F2, autre structure du décor, souscrit comme le panneau « Ajouter un abonné » le poste : son offre,
	 * son produit et son client sont ceux de F2. Une base neuve n'en porte aucun, et le refus se juge sur un abonnement
	 * qu'une souscription laisse, pas sur une ligne posée à la main.
	 */
	private function subscribeForeign(): Pass {

		$eStructureForeign = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		return $this->inStructure($eStructureForeign, function() use($eStructureForeign) {

			$eProduct = $this->createProduct('Salade de F2', [
				'structure' => $eStructureForeign,
				'profile' => \product\Product::OTHER,
				'unit' => \product\UnitLib::getOneByStructure($eStructureForeign, 'kg'),
				'plant' => new \plant\Plant(),
			]);

			$eOffer = new Offer([
				'structure' => $eStructureForeign,
			]);

			$fw = new \FailWatch();

			$eOffer->build(OfferLib::getPropertiesCreate(), ['name' => 'Panier de F2', 'paymentMode' => Offer::SUBSCRIPTION] + self::OFFER, new \PropertyList('create'));
			$eOffer['cOfferProduct'] = OfferLib::buildProducts($eOffer, [$eProduct['id']], [$eProduct['id'] => 1]);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Offre de F2 refusée : '.json_encode($fw->get())));

			OfferLib::create($eOffer);

			$eCustomer = new \selling\Customer([
				'structure' => $eStructureForeign,
				'type' => \selling\Customer::PRIVATE,
				'destination' => \selling\Customer::INDIVIDUAL,
				'user' => new \user\User(),
				'firstName' => 'Abonné',
				'lastName' => 'de F2',
				'invoiceCountry' => \user\CountryLib::getByCode('FR'),
				'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			]);

			// Sans build() : il aurait vérifié les noms et les pays postés par le formulaire, que le décor fixe lui-même
			\selling\CustomerLib::create($eCustomer);

			$ePass = new Pass([
				'structure' => $eStructureForeign,
				'offer' => $eOffer,
			]);

			$ePass->build(PassLib::getPropertiesCreate(), [
				'customer' => $eCustomer['id'],
				'startAt' => OfferLib::getStarts($eOffer)[0] ?? NULL,
				'price' => $eOffer['price'],
			], new \PropertyList('create'));

			PassLib::buildPayment($ePass, []);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Souscription de F2 refusée : '.json_encode($fw->get())));

			self::runDepositsWithoutPdf($eStructureForeign, fn() => PassLib::subscribe($ePass));

			return PassLib::getById($ePass['id']);

		});

	}

	private function renew(Offer $eOffer, Pass $ePass, array $input = []): \Action {

		return $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreate', 'POST', $input + [
			'offer' => $eOffer['id'],
			'from' => $ePass['id'],
			'customer' => $this->getCustomer()['id'],
			'startAt' => '2026-12-17',
			'price' => $eOffer['price'],
			'payments' => 1,
		]));

	}

	/**
	 * Trois abonnés d'une offre de trois livraisons, la première faite, d'où part un ajout : un abonnement en cours, un
	 * résilié encore livré jusqu'à la deuxième, et un résilié clos. L'horloge reste au jour de la première livraison, et le
	 * 24 décembre, proposé aux trois, suit la dernière livraison de chacun.
	 *
	 * @return array{0: Offer, 1: array<string, Pass>}
	 */
	private function subscribeStates(): array {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['deliveries' => 3] + self::OFFER);
		$passes = [];

		// Le rang de la dernière livraison prise, NULL sans résiliation
		foreach(['en cours' => NULL, 'résilié encore livré' => 2, 'résilié clos' => 1] as $state => $last) {

			$this->setClock(self::TODAY);

			$ePass = $this->subscribe($eOffer, eCustomer: $this->createCustomer('Abonné '.$state));
			$cDelivery = $this->getDeliveries($ePass);

			$this->setClock($cDelivery->first()['date']);

			$this->assertTrue(DeliveryLib::done($cDelivery->first()), 'décor : première livraison faite');

			if($last !== NULL) {
				$this->assertTrue(PassLib::cancel(new Pass([
					'id' => $ePass['id'],
					'canceledReason' => 'Déménagement',
					'cancelEnd' => $cDelivery->offsetGet($last - 1)['id'],
				])), 'décor : '.$state);
			}

			$passes[$state] = $ePass;

		}

		return [$eOffer, $passes];

	}

	private function renewFrom(Offer $eOffer, Pass $ePass): \Action {
		return $this->renew($eOffer, $ePass, ['customer' => $ePass['customer']['id'], 'startAt' => '2026-12-24']);
	}

	// Le champ « Règlement » du panneau, rendu de nouveau pour une première livraison
	private function reloadPayments(Offer $eOffer, Pass $ePass): \Action {

		return $this->runOpen(fn() => $this->runPage('pass/pass', 'payments', 'POST', [
			'offer' => $eOffer['id'],
			'from' => $ePass['id'],
			'startAt' => '2026-12-24',
			'payments' => 1,
		]));

	}

	// Le panneau, son champ « Règlement » et son envoi refusés par le message `$fail`, sans rien écrire
	private function assertFromRefused(Offer $eOffer, Pass $ePass, string $fail, string $message): void {

		foreach($this->runFrom($eOffer, $ePass, $message) as $gesture => $action) {
			$this->assertEquals([\FailAction::class, [$fail]], $this->describeAction($action), $message.', '.$gesture);
		}

	}

	// Un abonnement d'une autre offre ne vient que d'une adresse forgée : il se refuse sans message du produit
	private function assertFromForeign(Offer $eOffer, Pass $ePass, string $message): void {

		foreach($this->runFrom($eOffer, $ePass, $message) as $gesture => $action) {
			$text = ($action instanceof \NotExpectedAction) ? (string)$this->getRefusedText($action) : get_class($action);
			$this->assertTrue(str_ends_with($text, '(can not validate property offer)'), $message.', '.$gesture.' : '.$text);
		}

	}

	/** @return array<string, \Action> */
	private function runFrom(Offer $eOffer, Pass $ePass, string $message): array {

		$count = Pass::model()->whereCustomer($ePass['customer'])->count();

		$actions = [
			'ouverture' => $this->openPanel($eOffer, $ePass),
			'règlement' => $this->reloadPayments($eOffer, $ePass),
			'envoi' => $this->renewFrom($eOffer, $ePass),
		];

		$this->assertEquals($count, Pass::model()->whereCustomer($ePass['customer'])->count(), $message.' : aucun abonnement écrit');

		return $actions;

	}

	// Les mêmes gestes aboutissent quand rien ne les ferme
	private function assertFromAccepted(Offer $eOffer, array $passes): void {

		foreach($passes as $state => $ePass) {

			$action = $this->openPanel($eOffer, $ePass);
			$this->assertTrue($action instanceof \ViewAction, 'témoin : le panneau s\'ouvre, abonnement '.$state.' ('.get_class($action).')');

			$action = $this->reloadPayments($eOffer, $ePass);
			$this->assertTrue($action instanceof \ViewAction, 'témoin : le règlement se rend de nouveau, abonnement '.$state.' ('.get_class($action).')');

			$action = $this->renewFrom($eOffer, $ePass);
			$this->assertTrue($action instanceof \RedirectAction, 'témoin : l\'envoi aboutit, abonnement '.$state.' ('.json_encode($this->describeAction($action)).')');

		}

	}

	private function assertFailed(\Action $action, string $error, string $message): void {

		$this->assertTrue($action instanceof \FailAction, $message.' ('.get_class($action).')');

		if($action instanceof \FailAction) {
			$this->assertTrue(str_contains(json_encode(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->get()), $error), $message.' : '.$error);
		}

	}

	private function catchFail(\Closure $run): bool {

		try {
			$run();
			return FALSE;
		} catch(\FailAction) {
			return TRUE;
		}

	}

	private function createCustomer(string $firstName): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => $firstName,
			'lastName' => 'Du groupe',
			'email' => 'pass-renew-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

}
?>

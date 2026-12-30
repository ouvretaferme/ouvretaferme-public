<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Renouveler un abonnement avant sa fin, et ce que l'abonnement suivant ferme sur celui qu'il suit.
 *
 * - Le renouvellement s'ouvre dès qu'une livraison est faite et que la dernière tombe dans les trente jours, ou qu'il n'en
 *   reste qu'une à faire, même plus lointaine. Un nombre de livraisons, sans dates, attend celle-ci (`Pass::isEnding()`) ;
 * - l'ajout refuse un second abonnement, sauf celui qui renouvelle, et une seule fois. Il le rejuge sous le verrou, sur
 *   ce que les livraisons sont devenues entre-temps ;
 * - un abonnement terminé se renouvelle, et le client d'un résilié se réabonne, clos ou au même moment que l'on
 *   renouvelle un abonnement en cours ;
 * - le dernier abonnement dit seul si le client est abonné, sur sa fiche comme dans l'ajout d'un groupe : celui qu'il suit
 *   peut garder des livraisons jamais marquées livrées ;
 * - le nouvel abonnement commence après la dernière livraison du client à l'offre, de quelque abonnement qu'elle soit ;
 * - renouvelé, l'abonnement se corrige encore : le retour à Confirmé ne se ferme que sur sa seule livraison ;
 * - une livraison du jour ou à venir, placée avant le début de l'abonnement suivant, se décale à une date d'avant ce début,
 *   sur un rythme comme sur une liste. Quand il n'y en a aucune, la page d'une date la dit à annuler, et ni la fiche ni
 *   son panneau ne la décalent. Résilié, l'abonnement suivant ne ferme plus rien, et une livraison dont la date est
 *   passée reprend toutes ses dates. De deux abonnements pris depuis, c'est le début du premier qui compte ;
 * - la fiche dit d'avance ce qui se refuse : « Réabonner le client » n'y est pas tant qu'un autre abonnement du client à
 *   la même offre court encore, il est éteint sur une offre archivée, et « Décaler une livraison » s'éteint avec sa cause ;
 * - elle nomme l'abonnement voisin avec l'état que dit la fiche de celui-ci, résilié alors qu'il est encore livré. Un
 *   abonnement pris après ce résilié prend sa place dans « Nouvel abonnement », et le résilié reste l'abonnement précédent
 *   de celui-là.
 *
 * Ce que la boutique vend à côté d'un abonnement qui se termine est dans `ShopSubscribe`.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026, à une offre du jeudi. L'horloge passe au jeudi 3 décembre, jour
 * de leur première livraison, qui est faite.
 *
 * Lancement : dev/test package=pass file=RenewEarly
 */
class RenewEarlyTest extends DeliveryDateFixtureTest {

	use \structure\PageReplayFixture;

	const TODAY = '2026-11-29';
	const DATE = '2026-12-03';

	// La fonctionnalité Abonnements sur la structure du décor, que `Offer::acceptSubscribe()` exige
	public function setUp(): void {

		parent::setUp();

		$this->setContracts();

	}

	// Six livraisons, la dernière le jeudi 7 janvier
	public function testThirtyDays(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(6));

		$this->assertEquals('2027-01-07', $this->getRenewable($ePass)['lastDate'], 'décor : la dernière livraison est le 7 janvier');

		$this->setClock('2026-12-07');
		$this->assertFalse($this->getRenewable($ePass)->acceptRenew(), 'le 7 décembre, la dernière livraison est dans trente et un jours');

		$this->setClock('2026-12-08');
		$this->assertTrue($this->getRenewable($ePass)->acceptRenew(), 'le 8 décembre, elle est dans trente jours');

	}

	// Le premier jeudi de chaque mois : une seule livraison à faire, le 7 janvier, dans trente-cinq jours
	public function testLastDeliveryFar(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2, Offer::M1), $this->createCustomer('Ana', 'Petit'));
		$ePassCanceled = $this->subscribeDone($this->createThursdayOffer(3, Offer::M1), $this->createCustomer('Luc', 'Morel'));

		$this->assertEquals([FALSE, FALSE, FALSE], $this->describeAccepted($ePassCanceled), 'témoin : deux livraisons à faire, la dernière en février');
		$this->cancel($ePassCanceled, '2027-01-07');

		$describe = fn(Pass $e) => [$e['planned'], $e['lastDate']];

		$this->assertEquals([[1, '2027-01-07'], [1, '2027-01-07']], [$describe($this->getRenewable($ePass)), $describe($this->getRenewable($ePassCanceled))], 'décor : la dernière livraison de chacun');

		$this->assertEquals([TRUE, FALSE, TRUE], $this->describeAccepted($ePass), 'en cours, il se renouvelle');
		$this->assertEquals([FALSE, TRUE, TRUE], $this->describeAccepted($ePassCanceled), 'résilié, son client se réabonne');

		$this->assertCreated($this->create($ePass, $this->getRenewable($ePass)['renewStarts'][0]), $ePass);
		$this->assertCreated($this->create($ePassCanceled, $this->getRenewable($ePassCanceled)['renewStarts'][0]), $ePassCanceled);

	}

	public function testNothingDelivered(): void {

		$eOffer = $this->createThursdayOffer(4);
		$ePass = $this->subscribe($eOffer, ['startAt' => self::DATE]);

		$this->setClock(self::DATE);

		$this->assertFalse($this->getRenewable($ePass)->acceptRenew(), 'aucune livraison faite, alors que la dernière est dans vingt et un jours');

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, self::DATE)));
		$this->assertTrue($this->getRenewable($ePass)->acceptRenew(), 'témoin : la première faite, il se renouvelle');

	}

	public function testCount(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(['name' => 'Trois paniers', 'type' => Offer::COUNT, 'deliveries' => 3]), ['startAt' => NULL]);

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->offsetGet(0)));
		$this->assertFalse($this->getRenewable($ePass)->acceptRenew(), 'deux livraisons à faire, pas de renouvellement');

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->offsetGet(1)));
		$this->assertTrue($this->getRenewable($ePass)->acceptRenew(), 'témoin : à la dernière, il se renouvelle');

	}

	// Quatre livraisons, la dernière le 24 décembre, dont trois sont encore à faire
	public function testRenewByRoute(): void {

		$eOffer = $this->createThursdayOffer(4);
		$ePass = $this->subscribeDone($eOffer);

		$this->assertRefused($this->create($ePass, '2026-12-24', from: FALSE), 'Pass::customer.duplicate', 'sans dire ce qu\'il renouvelle, le même ajout est un doublon');
		$this->assertEquals(1, $this->getPasses($ePass)->count(), 'rien n\'est écrit');

		$this->assertCreated($this->create($ePass, '2026-12-31'), $ePass);

		$cPass = $this->getPasses($ePass);

		$this->assertEquals([Pass::ACTIVE, Pass::ACTIVE], $cPass->getColumn('status'), 'les deux abonnements sont en cours');
		$this->assertEquals(['2026-12-03', '2026-12-10', '2026-12-17', '2026-12-24'], $this->getDeliveries($cPass->first())->getColumn('date'), 'le premier garde ses dates');
		$this->assertEquals(['2026-12-31', '2027-01-07', '2027-01-14', '2027-01-21'], $this->getDeliveries($cPass->last())->getColumn('date'), 'le second commence après sa dernière livraison');

	}

	public function testRenewTwice(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(4));

		$this->assertTrue($this->getRenewable($ePass)->acceptFrom(), 'témoin : il se renouvelle');
		$this->assertCreated($this->create($ePass, '2026-12-31'), $ePass);

		$this->assertFalse($this->getRenewable($ePass)->acceptFrom(), 'renouvelé, il ne se renouvelle plus');

		$this->assertRefused($this->create($ePass, '2026-12-31'), 'Pass::from.renew', 'le second envoi est refusé');
		$this->assertEquals(2, $this->getPasses($ePass)->count(), 'un seul abonnement neuf');

	}

	// Trois abonnements à la suite, dont le premier garde deux livraisons jamais marquées livrées
	public function testRenewWithLateDeliveries(): void {

		[$ePass, $ePassNext] = $this->subscribeLate($this->createThursdayOffer(4));

		$this->assertTrue($this->getRenewable($ePassNext)->acceptRenew(), 'la fiche du deuxième propose de le renouveler');
		$this->assertRefused($this->create($ePassNext, '2027-01-21', from: FALSE), 'Pass::customer.duplicate', 'témoin : sans dire ce qu\'il renouvelle, le deuxième court encore');

		$ePassLate = $this->buildNext($ePassNext, '2027-01-28');

		$this->assertCreated($this->create($ePassNext, '2027-01-28'), $ePass, 3);

		$this->assertRefused($this->create($ePassNext, '2027-01-28'), 'Pass::from.renew', 'un second envoi est refusé');
		$this->assertLateRefused($ePassLate, ['Pass::customer.duplicate', 'Pass::startAt.offered'], 'et celui construit avant le premier, sous le verrou');
		$this->assertEquals(3, $this->getPasses($ePass)->count(), 'un seul abonnement neuf');

	}

	/**
	 * Deux clients gardent trois livraisons à faire, et leur abonnement suivant est résilié : il en reste trois à recevoir
	 * au premier, aucune au second.
	 */
	public function testNextCanceledCounts(): void {

		$eOffer = $this->createThursdayOffer(4);

		$ePassKept = $this->subscribeDone($eOffer, $this->createCustomer('Ana', 'Petit'));
		$this->cancel($this->subscribeNext($ePassKept, '2026-12-31'), '2027-01-14');

		$this->assertRefused($this->create($ePassKept, '2026-12-24', from: FALSE), 'Pass::customer.canceled', 'le dernier, résilié et encore livré, dit seul le refus');

		$ePass = $this->subscribeDone($eOffer, $this->createCustomer('Luc', 'Morel'));
		$ePassCanceled = $this->subscribeNext($ePass, '2026-12-31');
		$this->cancel($ePassCanceled);

		$this->assertRefused($this->create($ePass, '2026-12-24', from: FALSE), 'Pass::customer.duplicate', 'le dernier résilié en entier, celui d\'avant compte de nouveau');
		$this->assertRefused($this->create($ePassCanceled, '2026-12-31'), 'Pass::from.resume', 'depuis le résilié, l\'envoi est refusé avant le formulaire');
		$this->assertEquals(2, $this->getPasses($ePass)->count(), 'rien n\'est écrit');

		$this->assertCreated($this->create($ePass, '2026-12-31'), $ePass, 3);

	}

	// L'ajout d'un groupe ne part d'aucun abonnement : le client y revient à la dernière livraison de son dernier abonnement
	public function testCollectionWithLateDeliveries(): void {

		$eCustomer = $this->getCustomer();
		$eCustomer['groups'] = [$this->getCustomerGroup()['id']];
		\selling\CustomerLib::update($eCustomer, ['groups']);

		$eOffer = $this->createThursdayOffer(4);
		[$ePass, $ePassNext] = $this->subscribeLate($eOffer);

		$getSubscribed = fn() => $this->getViewData($this->runOpen(fn() => $this->runPage('pass/pass', 'createCollection', 'GET', [
			'offer' => (string)$eOffer['id'],
			'group' => (string)$this->getCustomerGroup()['id'],
		])))->cCustomerSubscribed->getIds();

		$add = fn() => $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreateCollection', 'POST', [
			'offer' => (string)$eOffer['id'],
			'customers' => [(string)$eCustomer['id']],
			'startAt' => '2027-01-21',
			'price' => (string)$eOffer['price'],
			'payments' => '1',
		]));

		$this->assertEquals([$eCustomer['id']], $getSubscribed(), 'trois livraisons du dernier à faire, le panneau dit le client abonné');
		$this->assertEquals([\FailAction::class, ['Pass::customer.duplicate', 'Pass::customersCollection']], $this->describeAction($add()), 'et l\'envoi le refuse');

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePassNext, '2027-01-07')) and DeliveryLib::done($this->getDeliveryAt($ePassNext, '2027-01-14')), 'décor : les deux suivantes faites');

		$this->assertEquals([], $getSubscribed(), 'à la dernière, le panneau propose le client');

		$action = $add();
		$this->assertEquals(3, $this->getPasses($ePass)->count(), 'et l\'envoi l\'abonne : '.json_encode($this->describeAction($action)));

	}

	// Le premier n'a plus de livraison à faire : il ne court plus, et c'est pourtant de lui que part l'ajout
	public function testFromEnded(): void {

		$eOffer = $this->createThursdayOffer(2);

		$ePassClosed = $this->subscribeDone($eOffer, $this->createCustomer('Ana', 'Petit'));
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePassClosed, '2026-12-10')));

		$ePassCanceled = $this->subscribeDone($eOffer, $this->createCustomer('Luc', 'Morel'));
		$this->cancel($ePassCanceled, self::DATE);

		$this->assertEquals([Pass::CLOSED, Pass::CANCELED], [$this->getRenewable($ePassClosed)['status'], $this->getRenewable($ePassCanceled)['status']], 'décor : l\'un terminé, l\'autre résilié sans livraison à faire');

		$getPanel = fn(Pass $ePass) => $this->renderPanel('pass/pass', 'create', ['offer' => (string)$ePass['offer']['id'], 'from' => (string)$ePass['id']]);

		$this->assertFalse(str_contains($getPanel($ePassClosed), s("Réabonner le client")), 'le panneau d\'un terminé renouvelle');
		$this->assertTrue(str_contains($getPanel($ePassCanceled), s("Réabonner le client")), 'celui d\'un résilié réabonne');

		$this->assertCreated($this->create($ePassClosed, '2026-12-17'), $ePassClosed);
		$this->assertCreated($this->create($ePassCanceled, '2026-12-10'), $ePassCanceled);

		$this->assertFalse($this->getRenewable($ePassCanceled)->acceptFrom(), 'réabonné, le client ne se réabonne pas une seconde fois');

	}

	public function testResume(): void {

		$eOffer = $this->createThursdayOffer(3);
		$eCustomer = $this->createCustomer('Ana', 'Petit');

		$ePass = $this->subscribeDone($eOffer, $eCustomer);
		$this->assertEquals([TRUE, FALSE, TRUE], $this->describeAccepted($ePass), 'en cours, il se renouvelle');

		$this->cancel($ePass, self::DATE);
		$this->assertEquals([FALSE, TRUE, TRUE], $this->describeAccepted($ePass), 'résilié sans livraison à faire : il ne se renouvelle pas, son client se réabonne');

		// Sans CustomerLib : la fiche passée pro, ce que l'étape `category.pass` laisse faire sur un abonnement résilié
		\selling\Customer::model()->update($eCustomer, ['type' => \selling\Customer::PRO]);
		$this->assertEquals([FALSE, FALSE, FALSE], $this->describeAccepted($ePass), 'client devenu professionnel');
		\selling\Customer::model()->update($eCustomer, ['type' => \selling\Customer::PRIVATE]);

		// Sans build() : seul compte le statut que l'archivage laisse
		Offer::model()->update($eOffer, ['status' => Offer::ARCHIVED]);
		$this->assertEquals([FALSE, FALSE, FALSE], $this->describeAccepted($ePass), 'offre archivée');
		Offer::model()->update($eOffer, ['status' => Offer::ACTIVE]);

		$ePassDelivered = $this->subscribeDone($eOffer, $this->createCustomer('Luc', 'Morel'));
		$this->cancel($ePassDelivered, '2026-12-10');

		$this->assertEquals([1, 1], [$this->getRenewable($ePassDelivered)['planned'], $this->getRenewable($ePassDelivered)['done']], 'décor : résilié, une livraison encore à faire');
		$this->assertEquals([FALSE, TRUE, TRUE], $this->describeAccepted($ePassDelivered), 'résilié et encore livré, à sa dernière livraison');

	}

	// Résilié après la livraison du 10 décembre, qui reste à faire
	public function testResumeLastDelivery(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(4));
		$this->cancel($ePass, '2026-12-10');

		$this->assertEquals('2026-12-17', $this->getViewData($this->open($ePass))->starts[0], 'la première date proposée suit la dernière livraison');
		$this->assertTrue(str_contains($this->renderPanel('pass/pass', 'create', ['offer' => (string)$ePass['offer']['id'], 'from' => (string)$ePass['id']]), s("Réabonner le client")), 'le panneau réabonne');

		$this->assertRefused($this->create($ePass, '2026-12-10'), 'Pass::startAt.offered', 'le jour de la dernière livraison');
		$this->assertRefused($this->create($ePass, self::DATE), 'Pass::startAt.offered', 'avant elle');
		$this->assertEquals(1, $this->getPasses($ePass)->count(), 'rien n\'est écrit');

		$this->assertCreated($this->create($ePass, '2026-12-17'), $ePass);
		$this->assertEquals([Pass::ACTIVE, Pass::ACTIVE], $this->getPasses($ePass)->getColumn('status'), 'le résilié reste livré jusqu\'à sa dernière livraison');

	}

	/**
	 * Deux livraisons, la seconde à faire le 10 décembre, et l'abonnement suivant résilié en entier : c'est de lui, qui n'a
	 * plus de livraison, que le client se réabonne.
	 */
	public function testResumeAfterOtherPass(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2));
		$ePassCanceled = $this->subscribeNext($ePass, '2026-12-17');
		$this->cancel($ePassCanceled);

		$this->assertEquals(NULL, $this->getRenewable($ePassCanceled)['lastDate'], 'décor : le résilié n\'a pas de dernière livraison');

		$this->assertEquals('2026-12-17', $this->getViewData($this->open($ePassCanceled))->starts[0], 'la première date proposée suit la dernière livraison de l\'autre');

		$this->assertRefused($this->create($ePassCanceled, '2026-12-10'), 'Pass::startAt.offered', 'le jour de cette livraison');
		$this->assertEquals(['Pass::startAt.offered'], $this->getBuildFails($ePassCanceled, '2026-12-10'), 'dès la construction, avant le verrou');
		$this->assertEquals([\NotExpectedAction::class, \ViewAction::class], [get_class($this->reloadPayments($ePassCanceled, '2026-12-10')), get_class($this->reloadPayments($ePassCanceled, '2026-12-17'))], 'le règlement se rend de nouveau pour les seules dates proposées');

		$ePassLate = $this->buildNext($ePassCanceled, '2026-12-17');
		$this->assertTrue(DeliveryLib::move($this->buildMove($ePass, '2026-12-17')), 'décor : cette livraison décalée au jour choisi');

		$this->assertLateRefused($ePassLate, ['Pass::startAt.offered'], 'sous le verrou, la date se rejuge sur tous les abonnements du client');
		$this->assertEquals(2, $this->getPasses($ePass)->count(), 'rien n\'est écrit');

		$this->assertCreated($this->create($ePassCanceled, '2026-12-24'), $ePass, 3);

	}

	/**
	 * Renouvelé, puis le nouvel abonnement résilié à sa première livraison, faite : l'ancien garde deux livraisons à faire
	 * et court encore. L'envoi refuserait le client déjà abonné, la fiche du résilié et son panneau le refusent avant lui.
	 * Une livraison de l'ancien faite, il ne lui en reste qu'une, et le client se réabonne.
	 */
	public function testResumeOtherRunning(): void {

		[$ePass, $ePassCanceled] = $this->subscribeLate($this->createThursdayOffer(4));
		$this->cancel($ePassCanceled, '2026-12-31');

		$ePassRecord = $this->getRenewable($ePassCanceled);
		$this->assertEquals([Pass::CANCELED, 0, 1], [$ePassRecord['status'], $ePassRecord['planned'], $ePassRecord['done']], 'décor : résilié, toutes ses livraisons faites');

		$this->assertEquals([FALSE, FALSE, FALSE], $this->describeAccepted($ePassCanceled), 'l\'ancien court encore');
		$this->assertEquals([], $this->getResumeDisc($ePassCanceled), 'la fiche ne propose pas de le réabonner');
		$this->assertRefused($this->open($ePassCanceled), 'Pass::from.resume', 'le panneau ne s\'ouvre pas');
		$this->assertEquals(2, $this->getPasses($ePass)->count(), 'rien n\'est écrit');

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, '2026-12-17')), 'décor : l\'avant-dernière de l\'ancien faite');

		$this->assertEquals([s("Réabonner le client") => TRUE], $this->getResumeDisc($ePassCanceled), 'l\'ancien se termine, le geste revient');
		$this->assertTrue($this->open($ePassCanceled) instanceof \ViewAction, 'et le panneau s\'ouvre');

	}

	// Sur une offre archivée, le geste reste à sa place, éteint. Au client passé pro, il ne se dit pas
	public function testResumeArchived(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(3));
		$this->cancel($ePass, self::DATE);

		$this->assertEquals([s("Réabonner le client") => TRUE], $this->getResumeDisc($ePass), 'témoin : l\'offre en vente, le client se réabonne');

		// Sans build() : seul compte le statut que l'archivage laisse
		Offer::model()->update($ePass['offer'], ['status' => Offer::ARCHIVED]);

		$this->assertEquals([s("Réabonner le client").' '.s("Offre archivée") => FALSE], $this->getResumeDisc($ePass), 'éteint, avec sa cause');

		// Sans CustomerLib : la fiche passée pro, ce que l'étape `category.pass` laisse faire sur un abonnement résilié
		\selling\Customer::model()->update($ePass['customer'], ['type' => \selling\Customer::PRO]);

		$this->assertEquals([], $this->getResumeDisc($ePass), 'l\'offre n\'est plus la cause');

	}

	/**
	 * Résilié après la livraison du 14 janvier : six livraisons restent à faire. La fiche n'a pas encore le geste, et son
	 * adresse dit que le client ne se réabonne pas.
	 */
	public function testResumeFar(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(8));
		$this->cancel($ePass, '2027-01-14');

		$this->assertEquals([6, '2027-01-14'], [$this->getRenewable($ePass)['planned'], $this->getRenewable($ePass)['lastDate']], 'décor : la dernière est dans quarante-deux jours');

		$this->assertRefused($this->open($ePass), 'Pass::from.resume', 'le panneau ne s\'ouvre pas');
		$this->assertRefused($this->create($ePass, '2027-01-21'), 'Pass::from.resume', 'l\'envoi est refusé de même');

		$this->assertRefused($this->create($ePass, '2026-12-24', from: FALSE), 'Pass::customer.canceled', 'depuis l\'offre, l\'ajout dit que l\'abonnement résilié n\'est pas terminé');
		$this->assertEquals(1, $this->getPasses($ePass)->count(), 'rien n\'est écrit');

		$this->setClock('2026-12-15');
		$this->assertCreated($this->create($ePass, '2027-01-21'), $ePass);

	}

	// Trois livraisons dans les trente jours. Une fois la première remise à livrer, l'abonnement n'a pas commencé
	public function testUndoneBeforeSubscribe(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(3));
		$ePassNext = $this->buildNext($ePass, '2026-12-24');

		$this->assertTrue(DeliveryLib::undo($this->getDeliveryAt($ePass, self::DATE)), 'décor : la livraison faite remise à livrer');

		$this->assertLateRefused($ePassNext, ['Pass::customer.duplicate'], 'l\'abonnement court de nouveau');
		$this->assertEquals(1, $this->getPasses($ePass)->count(), 'aucun abonnement écrit');

	}

	// Résilié après la livraison du 17 décembre, avec deux livraisons à faire, puis la première remise à livrer
	public function testUndoneBeforeResume(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(4));
		$this->cancel($ePass, '2026-12-17');

		$ePassNext = $this->buildNext($ePass, '2026-12-24');

		$this->assertTrue(DeliveryLib::undo($this->getDeliveryAt($ePass, self::DATE)), 'décor : la livraison faite remise à livrer');

		$this->assertLateRefused($ePassNext, ['Pass::customer.canceled'], 'le résilié court de nouveau');
		$this->assertEquals(1, $this->getPasses($ePass)->count(), 'aucun abonnement écrit');

	}

	// Une offre de deux livraisons, renouvelée avant la seconde, et une offre d'une seule livraison
	public function testUndoRenewed(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2), $this->createCustomer('Ana', 'Petit'));
		$this->subscribeNext($ePass, '2026-12-17');

		$ePassOne = $this->subscribeDone($this->createThursdayOffer(1), $this->createCustomer('Luc', 'Morel'));
		$this->subscribeNext($ePassOne, '2026-12-10');

		$eDelivery = $this->getDeliveryAt($ePass, self::DATE);
		$eDeliveryOne = $this->getDeliveryAt($ePassOne, self::DATE);

		$this->assertEquals([TRUE, TRUE], $this->describeUndo($eDelivery, self::DATE), 'le menu de la ligne et le glissé repassent à Confirmé celle de l\'abonnement qui court encore');
		$this->assertEquals([FALSE, FALSE], $this->describeUndo($eDeliveryOne, self::DATE), 'pas la seule livraison de l\'autre');
		$this->assertEquals([NULL, s("Abonnement renouvelé")], [$this->readUndoRefusal($eDelivery), $this->readUndoRefusal($eDeliveryOne)], 'et sa fiche dit pourquoi');

		$this->assertRefused($this->undo($eDeliveryOne), 'Delivery::undo.refused', 'la seule livraison d\'un abonnement renouvelé ne se remet pas à livrer');

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->undo($eDelivery)));
		$this->assertEquals([Delivery::PLANNED, Delivery::DONE], [$this->getStatus($eDelivery), $this->getStatus($eDeliveryOne)], 'l\'abonnement qui court encore se corrige');

	}

	/**
	 * Un abonnement à deux livraisons, renouvelé au 17 décembre pendant que deux panneaux « Décaler une livraison » sont
	 * ouverts, l'un sur le 17 et l'autre sur le 24.
	 */
	public function testMoveAfterRenew(): void {

		$eOffer = $this->createThursdayOffer(2);
		$ePass = $this->subscribeDone($eOffer, $this->createCustomer('Ana', 'Petit'));
		$ePassAlone = $this->subscribeDone($eOffer, $this->createCustomer('Luc', 'Morel'));

		$eDeliverySame = $this->buildMove($ePass, '2026-12-17');
		$eDeliveryAfter = $this->buildMove($ePass, '2026-12-24');
		$eDeliveryAlone = $this->buildMove($ePassAlone, '2026-12-17');

		$this->subscribeNext($ePass, '2026-12-17');

		$this->assertFalse(DeliveryLib::move($eDeliverySame), 'le jour où commence le nouvel abonnement');
		$this->assertFalse(DeliveryLib::move($eDeliveryAfter), 'après ce jour');
		$this->assertEquals(['2026-12-03', '2026-12-10'], $this->getDeliveries($ePass)->getColumn('date'), 'la livraison n\'a pas bougé');

		$this->assertTrue(DeliveryLib::move($eDeliveryAlone), 'témoin : sans nouvel abonnement, elle se décale');
		$this->assertEquals(['2026-12-03', '2026-12-17'], $this->getDeliveries($ePassAlone)->getColumn('date'));

	}

	// Le nouvel abonnement commence le 24 décembre : le jeudi d'avant est libre
	public function testMoveBeforeNext(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2));
		$this->subscribeNext($ePass, '2026-12-24');

		$eDelivery = $this->getDeliveryAt($ePass, '2026-12-10');

		$this->assertEquals(['2026-12-17'], DeliveryLib::getMoveDates($eDelivery), 'une seule date, avant le nouvel abonnement');

		$eDelivery['date'] = '2026-12-24';
		$this->assertFalse(DeliveryLib::move($eDelivery), 'le jour où il commence');
		$this->assertEquals('2026-12-10', DeliveryLib::getById($eDelivery['id'])['date'], 'la livraison n\'a pas bougé');

		$eDelivery = $this->getDeliveryAt($ePass, '2026-12-10');
		$eDelivery['date'] = '2026-12-17';

		$this->assertTrue(DeliveryLib::move($eDelivery), 'la date libre');
		$this->assertEquals('2026-12-17', DeliveryLib::getById($eDelivery['id'])['date']);

	}

	// Deux abonnements pris depuis, le premier à commencer le 24 décembre, le second le 7 janvier
	public function testMoveBeforeNearest(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2));
		$ePassNext = $this->subscribeNext($ePass, '2026-12-24');

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePassNext, '2026-12-24')), 'décor : la première livraison du deuxième faite');
		$this->subscribeNext($ePassNext, '2027-01-07');

		$this->assertEquals([$ePass['id'] => '2026-12-24', $ePassNext['id'] => '2027-01-07'], PassLib::getNextStarts(new \Collection([$ePass, $ePassNext])), 'chacun est suivi du premier pris après lui');
		$this->assertEquals(['2026-12-17'], DeliveryLib::getMoveDates($this->getDeliveryAt($ePass, '2026-12-10')), 'la livraison à faire reste avant le deuxième');

	}

	// Le jour de la livraison, le nouvel abonnement commence deux semaines plus tard
	public function testMoveToday(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2));
		$this->subscribeNext($ePass, '2026-12-24');

		$this->setClock('2026-12-10');

		$eDelivery = $this->getDeliveryAt($ePass, '2026-12-10');
		$this->assertEquals(['2026-12-17'], DeliveryLib::getMoveDates($eDelivery), 'elle garde la seule date d\'avant le nouvel abonnement');

		$eDelivery['date'] = '2026-12-24';
		$this->assertFalse(DeliveryLib::move($eDelivery), 'le jour où il commence');
		$this->assertEquals('2026-12-10', DeliveryLib::getById($eDelivery['id'])['date'], 'la livraison n\'a pas bougé');

	}

	/**
	 * Deux abonnés renouvelés au 17 décembre, dont la livraison du 10 n'a pas été faite. Sa date passée, elle reste due au
	 * client, que le nouvel abonnement ait commencé ou non.
	 */
	public function testMovePast(): void {

		$eOffer = $this->createThursdayOffer(2);
		$ePass = $this->subscribeDone($eOffer, $this->createCustomer('Ana', 'Petit'));
		$ePassLater = $this->subscribeDone($eOffer, $this->createCustomer('Luc', 'Morel'));

		$this->subscribeNext($ePass, '2026-12-17');
		$this->subscribeNext($ePassLater, '2026-12-17');

		$this->assertEquals([], DeliveryLib::getMoveDates($this->getDeliveryAt($ePass, '2026-12-10')), 'décor : à venir, aucune date libre avant le nouvel abonnement');

		$this->setClock('2026-12-16');

		$eDelivery = $this->getDeliveryAt($ePass, '2026-12-10');
		$this->assertEquals(['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07'], DeliveryLib::getMoveDates($eDelivery), 'la veille du nouvel abonnement, le jour où il commence compris');

		$this->assertTrue(DeliveryLib::move($this->buildMove($ePass, '2026-12-17')), 'elle passe au jour où il commence');
		$this->assertEquals('2026-12-17', DeliveryLib::getById($eDelivery['id'])['date']);

		$this->setClock('2026-12-18');

		$eDeliveryLater = $this->getDeliveryAt($ePassLater, '2026-12-10');
		$this->assertEquals(['2026-12-24', '2026-12-31', '2027-01-07'], DeliveryLib::getMoveDates($eDeliveryLater), 'le nouvel abonnement commencé, à partir d\'aujourd\'hui');
		$this->assertEquals($eDeliveryLater['id'], $this->getMoveLink($ePassLater), 'la fiche la décale');

		$this->assertTrue(DeliveryLib::move($this->buildMove($ePassLater, '2026-12-24')), 'elle passe après le début du nouvel abonnement');
		$this->assertEquals('2026-12-24', DeliveryLib::getById($eDeliveryLater['id'])['date']);

	}

	/**
	 * Une liste de trois dates. La livraison du 17 décembre décalée au 10, il reste le 17 pour le nouvel abonnement :
	 * une liste souscrite ne s'allonge plus.
	 */
	public function testMoveBeforeNextOnList(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeDone($this->createOffer([
			'name' => 'Colis de décembre',
			'deliveries' => 3,
			'frequency' => NULL,
			'weekday' => NULL,
			'dates' => ['2026-12-03', '2026-12-10', '2026-12-17'],
		]));

		$this->assertTrue(DeliveryLib::move($this->buildMove($ePass, '2026-12-10', from: '2026-12-17')), 'décor : la troisième décalée au 10');
		$this->subscribeNext($ePass, '2026-12-17');

		$eDelivery = $this->getDeliveries($ePass)->last();
		$this->assertEquals('2026-12-10', $eDelivery['date'], 'décor : elle est au 10');

		$this->assertEquals([self::DATE], DeliveryLib::getMoveDates($eDelivery), 'des deux autres dates de la liste, celle d\'avant le nouvel abonnement');

		$eDelivery['date'] = '2026-12-17';
		$this->assertFalse(DeliveryLib::move($eDelivery), 'le jour où il commence');
		$this->assertEquals('2026-12-10', DeliveryLib::getById($eDelivery['id'])['date'], 'la livraison n\'a pas bougé');

	}

	public function testNextCanceled(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2));
		$ePassNext = $this->subscribeNext($ePass, '2026-12-17');

		$eDelivery = $this->getDeliveryAt($ePass, '2026-12-10');
		$this->assertEquals([], DeliveryLib::getMoveDates($eDelivery), 'décor : aucune date libre avant le nouvel abonnement');

		$this->cancel($ePassNext);

		$this->assertEquals(['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07'], DeliveryLib::getMoveDates($eDelivery), 'les quatre dates reviennent');

	}

	/**
	 * Deux abonnés à deux livraisons, l'un renouvelé au 17 décembre. La date du 3 fermée, leur première livraison revient à
	 * livrer sur cette date.
	 */
	public function testClosedDate(): void {

		$eOffer = $this->createThursdayOffer(2);
		$ePass = $this->subscribeDone($eOffer, $this->createCustomer('Ana', 'Petit'));
		$ePassAlone = $this->subscribeDone($eOffer, $this->createCustomer('Luc', 'Morel'));

		$this->subscribeNext($ePass, '2026-12-17');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => self::DATE,
		]));

		$this->assertEquals([\ReloadAction::class, 'Delivery::dateClosed'], $this->describeAction($action), 'décor : la date fermée');

		$eDelivery = $this->getDeliveryAt($ePass, self::DATE);
		$eDeliveryAlone = $this->getDeliveryAt($ePassAlone, self::DATE);

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->undo($eDelivery)), 'décor : remise à livrer');
		$this->assertEquals([\ViewAction::class], $this->describeAction($this->undo($eDeliveryAlone)), 'décor : remise à livrer');

		[$data, $html] = $this->renderDate(self::DATE);

		$this->assertEquals([FALSE, []], [$data->cDelivery[$eDelivery['id']]->isToMove(), $data->cDelivery[$eDelivery['id']]['moveDates']], 'renouvelé, aucune date libre avant le nouvel abonnement');
		$this->assertTrue(str_contains((string)$this->getRow($html, $eDelivery), '>'.s("À annuler, date fermée").'<'), 'la ligne la dit à annuler');

		$this->assertEquals([TRUE, '2026-12-17'], [$data->cDelivery[$eDeliveryAlone['id']]->isToMove(), $data->cDelivery[$eDeliveryAlone['id']]['moveDates'][0] ?? NULL], 'témoin : sans renouveler, la semaine que prenait le nouvel abonnement');
		$this->assertTrue(str_contains((string)$this->getRow($html, $eDeliveryAlone), '>'.s("À décaler, date fermée").'<'), 'et la ligne la dit à décaler');

		$this->setClock('2026-12-04');

		[$data, $html] = $this->renderDate(self::DATE);

		$this->assertEquals([TRUE, '2026-12-17'], [$data->cDelivery[$eDelivery['id']]->isToMove(), $data->cDelivery[$eDelivery['id']]['moveDates'][0] ?? NULL], 'la date fermée passée, le jour où commence le nouvel abonnement la reçoit');
		$this->assertTrue(str_contains((string)$this->getRow($html, $eDelivery), '>'.s("À décaler, date fermée").'<'), 'et la ligne la dit à décaler');

	}

	public function testMoveOffered(): void {

		$eOffer = $this->createThursdayOffer(2);

		$ePassAlone = $this->subscribeDone($eOffer, $this->createCustomer('Ana', 'Petit'));
		$ePass = $this->subscribeDone($eOffer, $this->createCustomer('Luc', 'Morel'));
		$ePassLater = $this->subscribeDone($eOffer, $this->createCustomer('Rose', 'Blanc'));
		$ePassCanceled = $this->subscribeDone($this->createThursdayOffer(3), $this->createCustomer('Zoé', 'Aubert'));

		$this->subscribeNext($ePass, '2026-12-17');
		$this->subscribeNext($ePassLater, '2026-12-24');
		$this->cancel($ePassCanceled, '2026-12-10');

		$id = $this->getDeliveryAt($ePass, '2026-12-10')['id'];
		$idAlone = $this->getDeliveryAt($ePassAlone, '2026-12-10')['id'];
		$idLater = $this->getDeliveryAt($ePassLater, '2026-12-10')['id'];

		$this->assertEquals($idAlone, $this->getMoveLink($ePassAlone), 'sans renouveler, la fiche décale la livraison du 10');
		$this->assertEquals(NULL, $this->getMoveLink($ePass), 'renouvelé à la première date proposée, plus aucune date libre');
		$this->assertEquals($idLater, $this->getMoveLink($ePassLater), 'renouvelé une semaine plus tard, il en reste une');

		$this->assertEquals(Delivery::PLANNED, $this->getStatus($this->getDeliveryAt($ePassCanceled, '2026-12-10')), 'décor : résilié, une livraison encore à faire');
		$this->assertEquals(NULL, $this->getMoveLink($ePassCanceled), 'la livraison d\'un résilié ne se décale pas');

		// Le panneau, ouvert par une fiche restée affichée depuis le renouvellement
		$open = fn(int $id) => $this->runOpen(fn() => $this->runPage('pass/delivery', 'move', 'GET', ['id' => (string)$id]));

		$this->assertRefused($open($id), 'Delivery::move', 'sans date, le panneau se refuse');
		$this->assertEquals([$idLater => ['2026-12-17']], $this->getViewData($open($idLater))->cDelivery->getColumn('moveDates', 'id'), 'avec une date, il la propose');

	}

	// Renouvelé au 17 décembre, la livraison du 10 n'a plus de date avant lui
	public function testMoveRefusedRenewed(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2));
		$this->assertEquals([s("Décaler une livraison") => TRUE], $this->getMoveDisc($ePass), 'témoin : sans renouveler, elle se décale');

		$this->subscribeNext($ePass, '2026-12-17');

		$this->assertEquals([s("Décaler une livraison").' '.s("Aucune date libre avant le début du nouvel abonnement") => FALSE], $this->getMoveDisc($ePass), 'éteint, le nouvel abonnement en est la cause');

	}

	// Deux dates, les 3 et 10 décembre, la première livrée : le 3, l'autre peut encore y passer, le 4 non
	public function testMoveRefusedOnList(): void {

		$ePass = $this->subscribeDone($this->createListOffer(['2026-12-03', '2026-12-10']));
		$this->assertEquals([s("Décaler une livraison") => TRUE], $this->getMoveDisc($ePass), 'témoin : le jour même, la première date la reçoit');

		$this->setClock('2026-12-04');

		$this->assertEquals([s("Décaler une livraison").' '.s("Aucune autre date possible") => FALSE], $this->getMoveDisc($ePass), 'éteint, l\'offre n\'a plus d\'autre date');

	}

	// Les quatre jeudis où la livraison du 10 pouvait passer sont fermés
	public function testMoveRefusedClosedDates(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(2));
		$dates = DeliveryLib::getMoveDates($this->getDeliveryAt($ePass, '2026-12-10'));

		$this->assertEquals(['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07'], $dates, 'décor : les quatre dates du décalage');

		// Sans `closeDate()` : seules comptent les dates fermées de l'offre, aucune livraison n'y est
		Offer::model()->update($ePass['offer'], ['closedDates' => $dates]);

		$this->assertEquals([s("Décaler une livraison").' '.s("Aucune autre date possible") => FALSE], $this->getMoveDisc($ePass), 'éteint, sans nouvel abonnement en cause');

		Offer::model()->update($ePass['offer'], ['closedDates' => array_slice($dates, 1)]);

		$this->assertEquals([s("Décaler une livraison") => TRUE], $this->getMoveDisc($ePass), 'témoin : la première des quatre rouverte, elle la reçoit');

	}

	/**
	 * Trois dates, les 3, 10 et 17 décembre, la première livrée, la troisième décalée au 10, renouvelé au 17. Le 4, le 17
	 * les recevrait sans le nouvel abonnement. Le 18, l'offre n'a plus de date, avec ou sans lui.
	 */
	public function testMoveRefusedOfferFirst(): void {

		$ePass = $this->subscribeDone($this->createListOffer(['2026-12-03', '2026-12-10', '2026-12-17']));

		$this->assertTrue(DeliveryLib::move($this->buildMove($ePass, '2026-12-10', from: '2026-12-17')), 'décor : la troisième décalée au 10');
		$this->subscribeNext($ePass, '2026-12-17');

		$this->setClock('2026-12-04');
		$this->assertEquals([s("Décaler une livraison").' '.s("Aucune date libre avant le début du nouvel abonnement") => FALSE], $this->getMoveDisc($ePass), 'le 4, le nouvel abonnement en est la cause');

		$this->setClock('2026-12-18');
		$this->assertEquals([s("Décaler une livraison").' '.s("Aucune autre date possible") => FALSE], $this->getMoveDisc($ePass), 'le 18, l\'offre n\'a plus de date');

	}

	/** Les mêmes dates sans renouvellement, le 11 : celle du 10, en retard, peut passer au 17, celle du 17 n'a pas d'autre date. */
	public function testMoveOfferedForOne(): void {

		$ePass = $this->subscribeDone($this->createListOffer(['2026-12-03', '2026-12-10', '2026-12-17']));
		$id = $this->getDeliveryAt($ePass, '2026-12-10')['id'];

		$this->setClock('2026-12-11');

		$this->assertEquals([$id, NULL], [$this->getMoveLink($ePass), $this->getRecordData($ePass)['moveRefused']], 'une livraison à décaler suffit, et le disque ouvre celle-là');

		$cDelivery = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'move', 'GET', ['id' => (string)$id])))->cDelivery;
		$this->assertEquals([$id => ['2026-12-17']], $cDelivery->getColumn('moveDates', 'id'), 'le panneau ne propose qu\'elle, au 17');

	}

	/** Renouvelé au 31 décembre pour quatre livraisons, puis ce nouvel abonnement résilié jusqu'au 14 janvier, trois à livrer. */
	public function testNeighborCanceled(): void {

		$ePass = $this->subscribeDone($this->createThursdayOffer(4));
		$ePassNext = $this->subscribeNext($ePass, '2026-12-31');

		$read = function() use($ePass): array {

			$next = $this->getRecordItems($this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1])[s("Nouvel abonnement")];

			preg_match('/<div class="util-annotation">([^<]*)<\/div>/', $next, $state);

			return [$this->getRecordData($ePass)['ePassNext']['planned'], $state[1] ?? NULL];

		};

		$this->assertEquals([4, p("{value} livraison à livrer", "{value} livraisons à livrer", 4)], $read(), 'témoin : en cours, la fiche compte ce qui lui reste à livrer');

		$this->cancel($ePassNext, '2027-01-14');

		$this->assertEquals([Pass::ACTIVE, Pass::CANCELED], [$this->getRecordData($ePassNext)['status'], $this->getRecordData($ePassNext)->getStatusShown()], 'témoin : résilié, il est encore livré');
		$this->assertEquals([3, s("résilié")], $read(), 'la fiche le dit résilié, comme la sienne');

	}

	/**
	 * Renouvelé, puis ce deuxième abonnement résilié jusqu'au 7 janvier, avec une livraison à faire, et le client réabonné
	 * au 14 pour quatre livraisons. Le premier en garde deux jamais marquées livrées.
	 */
	public function testNeighborAfterCanceled(): void {

		[$ePass, $ePassCanceled] = $this->subscribeLate($this->createThursdayOffer(4));
		$this->cancel($ePassCanceled, '2027-01-07');

		$this->assertEquals([Pass::ACTIVE, Pass::CANCELED], [$this->getRecordData($ePassCanceled)['status'], $this->getRecordData($ePassCanceled)->getStatusShown()], 'décor : résilié, il est encore livré');
		$this->assertEquals([s("Nouvel abonnement") => [$ePassCanceled['id'], 1]], $this->getNeighbors($ePass), 'témoin : seul après le premier, le résilié est son nouvel abonnement');

		$ePassLast = $this->subscribeNext($ePassCanceled, '2027-01-14');

		$this->assertEquals([s("Nouvel abonnement") => [$ePassLast['id'], 4]], $this->getNeighbors($ePass), 'le nouvel abonnement est celui qui court, avec ce qui lui reste à livrer');
		$this->assertEquals([s("Nouvel abonnement") => [$ePassLast['id'], 4], s("Abonnement précédent") => [$ePass['id'], 2]], $this->getNeighbors($ePassCanceled), 'la fiche du résilié mène aux deux autres');
		$this->assertEquals([s("Abonnement précédent") => [$ePassCanceled['id'], 1]], $this->getNeighbors($ePassLast), 'et celle du dernier au résilié');

	}

	/**
	 * L'abonnement que la fiche lie dans « Nouvel abonnement » et dans « Abonnement précédent », avec ce qui lui reste à
	 * livrer, sans la rangée qu'elle n'a pas.
	 *
	 * @return array<string, array{0: int, 1: int}>
	 */
	private function getNeighbors(Pass $ePass): array {

		$items = $this->getRecordItems($this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1]);
		$ePassRecord = $this->getRecordData($ePass);

		$neighbors = [];

		foreach([s("Nouvel abonnement") => 'ePassNext', s("Abonnement précédent") => 'ePassPrevious'] as $label => $property) {

			if(array_key_exists($label, $items)) {
				$this->assertDecorPresent(preg_match('/href="\/abonnement\/(\d+)"/', $items[$label], $matches) === 1, 'le lien de « '.$label.' »');
				$neighbors[$label] = [(int)$matches[1], $ePassRecord[$property]['planned']];
			}

		}

		return $neighbors;

	}

	// Un colis à ces dates, une livraison par date
	private function createListOffer(array $dates): Offer {

		$this->setClock(self::TODAY);

		return $this->createOffer([
			'name' => 'Colis de décembre',
			'deliveries' => count($dates),
			'frequency' => NULL,
			'weekday' => NULL,
			'dates' => $dates,
		]);

	}

	private function createThursdayOffer(int $deliveries, string $frequency = Offer::W1): Offer {

		$this->setClock(self::TODAY);

		return $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => $deliveries, 'frequency' => $frequency, 'weekday' => 4]);

	}

	// Un abonné de l'offre, sa livraison du 3 décembre faite, et l'horloge à ce jour
	private function subscribeDone(Offer $eOffer, \selling\Customer $eCustomer = new \selling\Customer()): Pass {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($eOffer, ['startAt' => self::DATE], $eCustomer);

		$this->setClock(self::DATE);

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, self::DATE)), 'décor : la première livraison faite');

		return $ePass;

	}

	/**
	 * Une offre de quatre livraisons, les 3, 10, 17 et 24 décembre, renouvelée au 31. L'horloge passe à ce jour : la
	 * première livraison du nouvel abonnement est faite, et celles des 17 et 24 n'ont jamais été marquées livrées.
	 *
	 * @return array{0: Pass, 1: Pass}
	 */
	private function subscribeLate(Offer $eOffer): array {

		$ePass = $this->subscribeDone($eOffer);
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, '2026-12-10')), 'décor : la deuxième livraison faite');

		$ePassNext = $this->subscribeNext($ePass, '2026-12-31');

		$this->setClock('2026-12-31');
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePassNext, '2026-12-31')), 'décor : la première livraison du nouvel abonnement faite');

		$ePassRenewed = $this->getRenewable($ePass);
		$this->assertEquals([2, TRUE], [$ePassRenewed['planned'], $ePassRenewed['renewed']], 'décor : l\'ancien garde deux livraisons en retard');

		return [$ePass, $ePassNext];

	}

	// La résiliation après la livraison de cette date, la dernière reçue, ou de tout l'abonnement sans date
	private function cancel(Pass $ePass, ?string $date = NULL): void {

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => ($date === NULL) ? 0 : $this->getDeliveryAt($ePass, $date)['id'],
		])), 'décor : résilié '.(($date === NULL) ? 'en entier' : 'après le '.$date));

	}

	// L'abonnement qui en renouvelle un autre, construit comme `pass:doCreate`, avant d'être écrit
	private function buildNext(Pass $ePass, string $startAt): Pass {

		$fw = new \FailWatch();

		$ePassNext = $this->buildFrom($ePass, $startAt);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Renouvellement refusé : '.json_encode($fw->get())));

		return $ePassNext;

	}

	// Ce que cette construction refuse
	private function getBuildFails(Pass $ePass, string $startAt): array {

		$fw = new \FailWatch();

		$this->buildFrom($ePass, $startAt);

		return array_column($fw->get(), 1);

	}

	private function buildFrom(Pass $ePass, string $startAt): Pass {

		$ePassNext = new Pass([
			'structure' => $this->eStructure,
			'offer' => $this->loadOffer($ePass['offer']),
			'from' => $this->getRenewable($ePass),
		]);

		$ePassNext->build(PassLib::getPropertiesCreate(), [
			'customer' => $ePass['customer']['id'],
			'startAt' => $startAt,
			'price' => $ePassNext['offer']['price'],
		], new \PropertyList('create'));

		PassLib::buildPayment($ePassNext, []);

		return $ePassNext;

	}

	private function subscribeNext(Pass $ePass, string $startAt): Pass {

		$ePassNext = $this->buildNext($ePass, $startAt);
		PassLib::subscribe($ePassNext);

		$this->assertEquals($startAt, $this->getPasses($ePass)->last()['startAt'], 'décor : le nouvel abonnement commence le '.$startAt);

		return PassLib::getById($ePassNext['id']);

	}

	// La livraison du 10 décembre, ou de `$from`, avec la date choisie au panneau « Décaler une livraison »
	private function buildMove(Pass $ePass, string $date, string $from = '2026-12-10'): Delivery {

		$eDelivery = $this->getDeliveryAt($ePass, $from);

		$fw = new \FailWatch();
		$eDelivery->build(['date'], ['date' => $date]);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Date refusée : '.json_encode($fw->get())));

		return $eDelivery;

	}

	// Le panneau ouvert depuis cet abonnement
	private function open(Pass $ePass): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/pass', 'create', 'GET', ['offer' => (string)$ePass['offer']['id'], 'from' => (string)$ePass['id']]));
	}

	// L'ajout du client de `$ePass`, posté par le panneau ouvert depuis cet abonnement ou, sans `$from`, depuis l'offre
	private function create(Pass $ePass, string $startAt, bool $from = TRUE): \Action {

		return $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreate', 'POST', [
			'offer' => (string)$ePass['offer']['id'],
			'customer' => (string)$ePass['customer']['id'],
			'startAt' => $startAt,
			'price' => (string)$ePass['price'],
			'payments' => '1',
		] + ($from ? ['from' => (string)$ePass['id']] : [])));

	}

	// Le champ « Règlement » du panneau ouvert depuis cet abonnement, rendu de nouveau pour une première livraison
	private function reloadPayments(Pass $ePass, string $startAt): \Action {

		return $this->runOpen(fn() => $this->runPage('pass/pass', 'payments', 'POST', [
			'offer' => (string)$ePass['offer']['id'],
			'from' => (string)$ePass['id'],
			'startAt' => $startAt,
			'payments' => '1',
		]));

	}

	private function undo(Delivery $eDelivery): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUndo', 'POST', ['id' => (string)$eDelivery['id']]));
	}

	// Les abonnements du client de `$ePass` à la même offre, dans l'ordre de souscription
	private function getPasses(Pass $ePass): \Collection {

		return Pass::model()
			->select(['id', 'startAt', 'status'])
			->whereOffer($ePass['offer'])
			->whereCustomer($ePass['customer'])
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function getRenewable(Pass $ePass): Pass {

		$ePass = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillRenew($ePass);

		return $ePass;

	}

	// Si l'abonnement se renouvelle, si son client se réabonne, et si l'ajout peut en partir
	private function describeAccepted(Pass $ePass): array {

		$ePass = $this->getRenewable($ePass);

		return [$ePass->acceptRenew(), $ePass->acceptResume(), $ePass->acceptFrom()];

	}

	// Les disques de la fiche, chacun ouvert ou éteint, sa cause à la suite de son nom
	private function getRecordDiscs(Pass $ePass): array {
		return $this->getDiscs($this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1]);
	}

	private function getResumeDisc(Pass $ePass): array {
		return array_filter($this->getRecordDiscs($ePass), fn(string $label) => str_starts_with($label, s("Réabonner le client")), ARRAY_FILTER_USE_KEY);
	}

	private function getMoveDisc(Pass $ePass): array {
		return array_filter($this->getRecordDiscs($ePass), fn(string $label) => str_starts_with($label, s("Décaler une livraison")), ARRAY_FILTER_USE_KEY);
	}

	// La livraison que le disque « Décaler une livraison » de la fiche ouvre, NULL quand la fiche ne le montre pas
	private function getMoveLink(Pass $ePass): ?int {

		[, $body] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		return preg_match('/"\/pass\/delivery:move\?id=(\d+)"/', $body, $matches) ? (int)$matches[1] : NULL;

	}

	// L'ajout a écrit le deuxième abonnement du client, ou celui de rang `$rank`, dont il ouvre la fiche avec le message du
	// renouvellement
	private function assertCreated(\Action $action, Pass $ePass, int $rank = 2): void {

		$cPass = $this->getPasses($ePass);

		$this->assertEquals($rank, $cPass->count(), 'un abonnement de plus est écrit : '.json_encode($this->describeAction($action)));
		$this->assertEquals([\RedirectAction::class, PassUi::url($cPass->last()).'?success=pass\\Pass::renewed'], array_slice($this->describeAction($action), 0, 2));

	}

	private function assertRefused(\Action $action, string $fail, string $message): void {
		$this->assertEquals([\FailAction::class, [$fail]], $this->describeAction($action), $message);
	}

	// Un ajout construit avant qu'un autre geste change les abonnements du client, rejugé sous le verrou de l'offre
	private function assertLateRefused(Pass $ePassNext, array $fails, string $message): void {

		try {
			PassLib::subscribe($ePassNext);
			$this->assertFail($message.' : l\'ajout est accepté');
		} catch(\FailAction $action) {
			$this->assertEquals([\FailAction::class, $fails], $this->describeAction($action), $message);
		}

	}

}
?>

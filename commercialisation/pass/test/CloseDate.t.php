<?php
namespace pass;

/**
 * « Fermer une date » et « Rouvrir » (lot S1-f) :
 *
 * - chaque livraison à faire de la date fermée passe à la première date libre de son abonnement après elle, et retient
 *   la date qu'elle quitte ; la vente déjà créée la suit, une livraison faite reste ;
 * - une date fermée n'est plus proposée en première livraison, ni par « Décaler », et la suite d'un nouvel abonné la
 *   saute sans changer son nombre de livraisons ;
 * - sur une liste de dates, la livraison passe à la date suivante de la liste, même déjà prise, et une date qu'aucune
 *   date à venir de la liste ne suit ne peut pas être fermée, la dernière comme une date passée suivie de dates passées ;
 * - quand un client recevra plusieurs livraisons le jour où passe la sienne, le panneau dit combien au lieu d'annoncer
 *   une date libre, sur une liste comme sur un rythme : ses abonnements aux offres fermées comptent, ses autres offres
 *   non ;
 * - une date passée se ferme vers une date d'aujourd'hui ou plus tard, et une date fermée ne l'est pas deux fois ;
 * - « Rouvrir » ramène les livraisons reportées, sauf celles qu'on a décalées ou livrées depuis ;
 * - une souscription ou un « Décaler » construits avant la fermeture sont refusés sous le verrou de l'offre ;
 * - les routes ferment et rouvrent une date, rendent l'alerte d'une date qui ne peut plus être fermée, refusent l'offre
 *   d'une autre structure, et restent fermées hors des structures du package ;
 * - « Rouvrir une date », depuis la page des abonnements, liste les dates fermées de l'offre à partir d'aujourd'hui, avec
 *   où sont parties les livraisons de chacune ;
 * - depuis la liste de préparation, la date se ferme pour les offres du jour qui le peuvent, et le panneau nomme les
 *   autres ;
 * - le message d'une date fermée ou rouverte ne nomme les offres que lorsqu'une autre livre le même jour.
 *
 * L'horloge est le dimanche 29 novembre 2026, et l'offre à rythme livre chaque jeudi.
 *
 * Lancement : dev/test package=pass file=CloseDate
 */
class CloseDateTest extends PassFixtureTest {

	const TODAY = '2026-11-29';

	const RHYTHM = [
		'name' => 'Panier du jeudi',
		'type' => Offer::DATES,
		'deliveries' => 6,
		'frequency' => Offer::W1,
		'weekday' => 4,
		'dates' => NULL,
		'price' => 30.0,
	];

	const LIST = [
		'name' => 'Colis des fêtes',
		'type' => Offer::DATES,
		'deliveries' => 2,
		'frequency' => NULL,
		'weekday' => NULL,
		'dates' => ['2026-12-19', '2026-12-24'],
		'price' => 20.0,
	];

	// Trois dates, dont la deuxième se ferme vers la troisième
	const LIST_THREE = [
		'deliveries' => 3,
		'dates' => ['2026-12-19', '2026-12-24', '2026-12-31'],
	] + self::LIST;

	public function testRhythm(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePassFirst = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);
		$ePassSecond = $this->subscribe($eOffer, ['startAt' => '2026-12-10'], $this->getCustomerOther());

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'));

		$this->assertEquals(['2026-12-10'], $this->loadOffer($eOffer)['closedDates']);

		$eDelivery = $this->getDeliveries($ePassFirst)->find(fn(Delivery $e) => $e['dateClosed'] === '2026-12-10')->first();
		$this->assertEquals('2027-01-14', $eDelivery['date'], 'le premier abonné passe au jeudi qui suit sa dernière livraison');
		$this->assertEquals('2026-12-10', $eDelivery['dateInitial'], 'la date d\'origine reste, comme « Décaler »');

		$dates = $this->getDeliveries($ePassSecond)->getColumn('date');
		sort($dates);

		$this->assertEquals(
			['2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07', '2027-01-14', '2027-01-21'],
			$dates,
			'le second abonné, qui commençait le 10, passe au 21 janvier'
		);

		$this->assertEquals(6, $this->getDeliveries($ePassFirst)->count(), 'le nombre de livraisons ne change pas');

		$eOffer = $this->loadOffer($eOffer);

		$this->assertEquals(['2026-12-03', '2026-12-17', '2026-12-24', '2026-12-31'], OfferLib::getStarts($eOffer), 'la date fermée n\'est plus une première livraison');
		$this->assertEquals(
			['2026-12-03', '2026-12-17', '2026-12-24', '2026-12-31', '2027-01-07', '2027-01-14'],
			OfferLib::getDates($eOffer, '2026-12-03'),
			'la suite d\'un nouvel abonné saute la date fermée, six livraisons comprises'
		);

		$eDeliveryMove = $this->getDeliveries($ePassFirst)->first();
		$this->assertFalse(in_array('2026-12-10', DeliveryLib::getMoveDates($eDeliveryMove), TRUE), '« Décaler » ne propose plus la date fermée');

		$this->assertFalse(array_key_exists('2026-12-10', OfferLib::getClosable($eOffer)), 'une date fermée ne l\'est pas deux fois');

	}

	// La première date libre remplit un trou de la suite, et saute une autre date fermée
	public function testTarget(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['date'] === '2026-12-17')->first();
		$eDelivery['date'] = '2027-01-14';
		$this->assertTrue(DeliveryLib::move($eDelivery));

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'));
		$this->assertEquals('2026-12-17', $this->getDelivery($ePass, '2026-12-10')['date'], 'le trou du 17 est rempli');

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-24'));
		$this->assertEquals('2027-01-21', $this->getDelivery($ePass, '2026-12-24')['date'], 'le 24 passe après la dernière livraison');

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-03'));
		$this->assertEquals('2027-01-28', $this->getDelivery($ePass, '2026-12-03')['date'], 'les dates prises et fermées sont sautées');

	}

	// V1 et L1 : la vente créée suit sa livraison, une livraison faite reste à sa date
	public function testSaleAndDone(): void {

		$this->setClock('2026-12-03');

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePassFirst = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);
		$ePassSecond = $this->subscribe($eOffer, ['startAt' => '2026-12-03'], $this->getCustomerOther());

		$this->assertEquals(2, DeliveryLib::createSales($this->eStructure, '2026-12-03'));

		$eDeliveryDone = $this->getDelivery($ePassFirst, '2026-12-03', 'date');
		$this->assertTrue(DeliveryLib::done($eDeliveryDone));

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-03'));

		$eDeliveryDone = $this->getDeliveries($ePassFirst)->first();
		$this->assertEquals('2026-12-03', $eDeliveryDone['date'], 'la livraison faite reste');
		$this->assertEquals(Delivery::DONE, $eDeliveryDone['status']);
		$this->assertEquals(NULL, $eDeliveryDone['dateClosed']);

		$eDeliveryMoved = $this->getDelivery($ePassSecond, '2026-12-03');
		$this->assertEquals('2027-01-14', $eDeliveryMoved['date']);
		$this->assertEquals('2027-01-14', \selling\SaleLib::getById($eDeliveryMoved['sale'])['deliveredAt'], 'la vente suit sa livraison');

	}

	// Une date passée qui garde une livraison à faire : la livraison et sa vente ne partent pas avant aujourd'hui
	public function testPastDate(): void {

		$this->setClock('2026-11-12');

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-11-12']);

		$this->assertEquals(1, DeliveryLib::createSales($this->eStructure, '2026-11-12'));

		$this->setClock(self::TODAY);

		$this->assertTrue(array_key_exists('2026-11-12', OfferLib::getClosable($this->loadOffer($eOffer))), 'une date passée qui a une livraison à faire se ferme');
		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-11-12'));

		$eDelivery = $this->getDelivery($ePass, '2026-11-12');
		$this->assertTrue($eDelivery['date'] >= self::TODAY, 'la livraison ne passe pas à une date avant aujourd\'hui');
		$this->assertEquals('2026-12-24', $eDelivery['date'], 'le premier jeudi libre de l\'abonné à partir d\'aujourd\'hui');
		$this->assertEquals($eDelivery['date'], \selling\SaleLib::getById($eDelivery['sale'])['deliveredAt'], 'la vente suit sa livraison');

	}

	// Une date déjà fermée n'est pas fermée deux fois, et rien n'est écrit
	public function testClosedTwice(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'));

		$dates = $this->getDeliveries($ePass)->getColumn('date');

		$fw = new \FailWatch();

		$this->assertFalse(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'));
		$this->assertTrue($fw->has('Offer::closedDates.closed'), 'le refus dit que la date est déjà fermée');
		$this->assertEquals(['2026-12-10'], $this->loadOffer($eOffer)['closedDates']);
		$this->assertEquals($dates, $this->getDeliveries($ePass)->getColumn('date'), 'aucune livraison ne bouge');

	}

	// Une liste : la date suivante de la liste, même prise, et jamais la dernière
	public function testList(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-19']);

		$this->assertEquals(['2026-12-19' => 1], OfferLib::getClosable($eOffer), 'la dernière date de la liste ne peut pas être fermée');

		$fw = new \FailWatch();

		$this->assertFalse(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-24'), 'la liste est épuisée après le 24');
		$this->assertTrue($fw->has('Offer::closedDates.next'));
		$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates'], 'rien n\'est écrit');

		$fw = new \FailWatch();

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-19'));
		$this->assertEquals(['2026-12-24', '2026-12-24'], $this->getDeliveries($ePass)->getColumn('date'), 'deux livraisons le 24');

		$eOffer = $this->loadOffer($eOffer);

		$this->assertEquals(['2026-12-24'], OfferLib::getStarts($eOffer));
		$this->assertEquals(['2026-12-24'], OfferLib::getDates($eOffer, '2026-12-24'));
		$this->assertEquals(['2026-12-24', '2026-12-24'], OfferLib::getDates($eOffer, '2026-12-19'), 'deux dates comptées, la fermée passée au 24');

	}

	// Une liste dont les dates qui suivent sont passées : la date n'est pas proposée, et sa fermeture est refusée sans rien écrire
	public function testListPast(): void {

		$this->setClock('2026-11-01');

		$eOfferPast = $this->createOffer(['name' => 'Colis passés', 'deliveries' => 3, 'dates' => ['2026-11-12', '2026-11-19', '2026-11-26']] + self::LIST);
		$ePassPast = $this->subscribe($eOfferPast, ['startAt' => '2026-11-12']);

		$eOfferNext = $this->createOffer(['name' => 'Colis suivis', 'deliveries' => 3, 'dates' => ['2026-11-12', '2026-11-19', '2026-12-24']] + self::LIST);
		$this->subscribe($eOfferNext, ['startAt' => '2026-11-12'], $this->getCustomerOther());

		$this->setClock(self::TODAY);

		$this->assertEquals([], OfferLib::getClosable($this->loadOffer($eOfferPast)), 'aucune date à venir ne suit les dates de la liste');
		$this->assertEquals(['2026-11-12' => 1, '2026-11-19' => 1], OfferLib::getClosable($this->loadOffer($eOfferNext)), 'le 24 décembre suit les deux dates passées');

		$fw = new \FailWatch();

		$this->assertFalse(DeliveryLib::closeDate($this->getOffers($eOfferPast), '2026-11-12'));
		$this->assertTrue($fw->has('Offer::closedDates.next'));
		$this->assertEquals(NULL, $this->loadOffer($eOfferPast)['closedDates'], 'rien n\'est écrit');
		$this->assertEquals(['2026-11-12', '2026-11-19', '2026-11-26'], $this->getDeliveries($ePassPast)->getColumn('date'), 'aucune livraison ne bouge');

		// Le panneau de la console n'a aucune date à proposer, et ne plante pas
		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'closeDate', 'GET', [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOfferPast['id'],
		]));

		$this->assertTrue($action instanceof \ViewAction);

	}

	// La date suivante prise : le panneau dit deux livraisons ce jour-là, et n'annonce pas une date libre
	public function testListTaken(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-19']);

		$this->assertEquals([[$ePass['id'], '2026-12-24', TRUE, 2]], $this->getReport($eOffer, '2026-12-19'), 'reportée au 24, déjà pris');

		$html = $this->renderClose('2026-12-19', $eOffer);

		$this->assertTrue(str_contains($html, $this->getMoved(1, '2026-12-24').' '.$this->getReceived(1, 'deux')), 'le panneau dit le nombre reçu');
		$this->assertFalse(str_contains($html, $this->getFree(1, '2026-12-24')), 'et non une date libre');

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-19'));
		$this->assertEquals(2, $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['date'] === '2026-12-24')->count(), 'ce que la fermeture écrit');

	}

	// La date suivante libre, celle du 24 décalée au 31 : le panneau l'annonce, comme sur un rythme
	public function testListFree(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST_THREE);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-19']);

		$eDelivery = $this->getDelivery($ePass, '2026-12-24', 'date');
		$eDelivery['date'] = '2026-12-31';
		$this->assertTrue(DeliveryLib::move($eDelivery), 'décor : le 24 décalé au 31');

		$this->assertEquals([[$ePass['id'], '2026-12-24', FALSE, 1]], $this->getReport($eOffer, '2026-12-19'), 'le 24 est libre');
		$this->assertTrue(str_contains($this->renderClose('2026-12-19', $eOffer), $this->getFree(1, '2026-12-24')), 'le panneau annonce la date libre');

	}

	/**
	 * Le 19 fermé, le premier abonné a deux livraisons le 24 et une le 31 ; le second, abonné depuis, une à chaque date.
	 * Le 24 fermé à son tour, le premier en recevra trois le 31, le second deux : une phrase par nombre.
	 */
	public function testListReceived(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST_THREE);
		$ePassFirst = $this->subscribe($eOffer, ['startAt' => '2026-12-19']);

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-19'), 'décor : le 19 fermé');

		$ePassSecond = $this->subscribe($this->loadOffer($eOffer), ['startAt' => '2026-12-24'], $this->getCustomerOther());

		$report = $this->getReport($eOffer, '2026-12-24');
		sort($report);

		$this->assertEquals([
			[$ePassFirst['id'], '2026-12-31', TRUE, 3],
			[$ePassFirst['id'], '2026-12-31', TRUE, 3],
			[$ePassSecond['id'], '2026-12-31', TRUE, 2],
		], $report, 'trois le 31 pour le premier, deux pour le second');

		$this->assertTrue(str_contains($this->renderClose('2026-12-24', $eOffer), $this->getReceived(1, 'deux').' '.$this->getReceived(1, 'trois')), 'une phrase par nombre');

	}

	/**
	 * Un client renouvelé a deux abonnements à l'offre : le premier n'a plus que le 24 à livrer, sa livraison du 31
	 * annulée, le second commence le 31. Le 24 fermé, le client en recevra deux le 31, compté une fois.
	 */
	public function testListRenewed(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST_THREE);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-19'] + $this->getPaid(self::TODAY));

		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePass, '2026-12-19', 'date')), 'décor : le 19 livré');
		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePass, '2026-12-31', 'date')), 'décor : le 31 annulé');

		$this->assertEquals([[$ePass['id'], '2026-12-31', FALSE, 1]], $this->getReport($eOffer, '2026-12-24'), 'témoin : seul, la livraison annulée ne prend pas le 31');

		$ePassRenewed = $this->subscribe($eOffer, ['startAt' => '2026-12-31']);
		$this->assertEquals(['2026-12-31'], $this->getDeliveries($ePassRenewed)->getColumn('date'), 'décor : le second commence le 31');

		$this->assertEquals([[$ePass['id'], '2026-12-31', TRUE, 2]], $this->getReport($eOffer, '2026-12-24'), 'le 31 est pris par l\'autre abonnement du client');
		$this->assertTrue(str_contains($this->renderClose('2026-12-24', $eOffer), $this->getReceived(1, 'deux')), 'un client, deux livraisons');

	}

	/**
	 * Le même client renouvelé sur un rythme : la date libre se cherche dans la suite de l'abonnement, sans regarder
	 * l'autre, qui livre ce jour-là. Le client en recevra deux, et le panneau n'annonce pas une date libre.
	 */
	public function testRhythmRenewed(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['deliveries' => 2] + self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePass, '2026-12-03', 'date')), 'décor : le 3 livré');

		$ePassRenewed = $this->subscribe($eOffer, ['startAt' => '2026-12-17']);
		$this->assertEquals(['2026-12-17', '2026-12-24'], $this->getDeliveries($ePassRenewed)->getColumn('date'), 'décor : le second commence le 17');

		$this->assertEquals([[$ePass['id'], '2026-12-17', TRUE, 2]], $this->getReport($eOffer, '2026-12-10'), 'reportée au 17, où livre l\'autre abonnement');

		$html = $this->renderClose('2026-12-10', $eOffer);

		$this->assertTrue(str_contains($html, $this->getMoved(1, '2026-12-17').' '.$this->getReceived(1, 'deux')), 'le panneau dit le nombre reçu');
		$this->assertFalse(str_contains($html, $this->getFree(1, '2026-12-17')), 'et non une date libre');
		$this->assertEquals(1, substr_count($html, s("déjà une livraison")), 'la rangée le dit aussi');

	}

	/**
	 * Deux abonnements d'un même client livrent le 10 : le premier finit ce jour-là, le second y commence et a décalé au
	 * 24 sa livraison du 17. Fermé, le 10 passe pour les deux au 17, libre jusque-là : le client en recevra deux.
	 */
	public function testRhythmTogether(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['deliveries' => 2] + self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePass, '2026-12-03', 'date')), 'décor : le 3 livré');

		$ePassRenewed = $this->subscribe($eOffer, ['startAt' => '2026-12-10']);

		$eDelivery = $this->getDelivery($ePassRenewed, '2026-12-17', 'date');
		$eDelivery['date'] = '2026-12-24';
		$this->assertTrue(DeliveryLib::move($eDelivery), 'décor : le 17 décalé au 24');

		$report = $this->getReport($eOffer, '2026-12-10');
		sort($report);

		$this->assertEquals([
			[$ePass['id'], '2026-12-17', FALSE, 2],
			[$ePassRenewed['id'], '2026-12-17', FALSE, 2],
		], $report, 'les deux passent au 17, où le client n\'avait rien');

		$html = $this->renderClose('2026-12-10', $eOffer);

		$this->assertTrue(str_contains($html, $this->getMoved(2, '2026-12-17').' '.$this->getReceived(1, 'deux')), 'un client, deux livraisons');
		$this->assertFalse(str_contains($html, $this->getFree(2, '2026-12-17')), 'et non une date libre');
		$this->assertFalse(str_contains($html, s("déjà une livraison")), 'aucune n\'y était déjà');

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'));

		$this->assertEquals(
			['2026-12-17', '2026-12-17'],
			[$this->getDelivery($ePass, '2026-12-10')['date'], $this->getDelivery($ePassRenewed, '2026-12-10')['date']],
			'ce que la fermeture écrit'
		);

	}

	/**
	 * Un abonnement a deux livraisons à faire le 10 : celle du 3, faite puis corrigée au 10, et remise à livrer. Fermé,
	 * le 10 les envoie à deux dates, la seconde ne reprenant pas celle de la première : le panneau annonce pour chacune
	 * la date où la fermeture l'écrit, et une seule livraison par jour.
	 */
	public function testRhythmTwice(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$this->setClock('2026-12-10');

		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePass, '2026-12-03', 'date')), 'décor : le 3 livré');

		$eDelivery = $this->getDelivery($ePass, '2026-12-03', 'date');
		$eDelivery['date'] = '2026-12-10';
		$this->assertTrue(DeliveryLib::updateDate($eDelivery), 'décor : corrigé au 10');
		$this->assertTrue(DeliveryLib::undo($this->getDelivery($ePass, '2026-12-03', 'dateInitial')), 'décor : remis à livrer');

		$cDeliveryReport = DeliveryLib::getCloseReport(DeliveryLib::getByDate($this->eStructure, '2026-12-10'), $this->getOffers($eOffer), '2026-12-10');
		$announced = [];

		foreach($cDeliveryReport as $eDeliveryReport) {
			$announced[$eDeliveryReport['id']] = $eDeliveryReport['dateTarget'];
		}

		ksort($announced);

		$this->assertEquals(['2027-01-14', '2027-01-21'], array_values($announced), 'la seconde passe au jeudi qui suit la première');
		$this->assertEquals([[$ePass['id'], FALSE, 1], [$ePass['id'], FALSE, 1]], array_map(fn(array $report) => [$report[0], $report[2], $report[3]], $this->getReport($eOffer, '2026-12-10')), 'une livraison par jour');
		$this->assertFalse(str_contains($this->renderClose('2026-12-10', $eOffer), $this->getReceived(1, 'deux')), 'le panneau n\'en annonce pas deux le même jour');

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'));

		$written = [];

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['dateClosed'] === '2026-12-10') as $eDeliveryClosed) {
			$written[$eDeliveryClosed['id']] = $eDeliveryClosed['date'];
		}

		ksort($written);

		$this->assertEquals($written, $announced, 'chaque livraison à la date que la fermeture écrit');

	}

	/**
	 * Le client a un abonnement à une autre offre, qui livre le jour où passe la sienne. Fermée depuis l'offre, l'autre ne
	 * compte pas : la date est libre pour cet abonnement. Fermée depuis la page de la date pour les deux offres, elles
	 * comptent ensemble.
	 */
	public function testOtherOffer(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$eOfferOther = $this->createOffer(['name' => 'Œufs du jeudi'] + self::RHYTHM);
		$ePassOther = $this->subscribe($eOfferOther, ['startAt' => '2026-12-17']);

		$this->assertTrue($this->getDelivery($ePassOther, '2027-01-14', 'date')->notEmpty(), 'décor : l\'autre offre livre le 14 janvier');

		$this->assertEquals([[$ePass['id'], '2027-01-14', FALSE, 1]], $this->getReport($eOffer, '2026-12-10'), 'l\'autre offre ne compte pas');
		$this->assertTrue(str_contains($this->renderClose('2026-12-10', $eOffer), $this->getFree(1, '2027-01-14')), 'le panneau annonce la date libre');

		$html = $this->renderClose('2026-12-17');

		$this->assertTrue(str_contains($html, $this->getMovedApart(2).' '.$this->getReceivedApart(1, 'deux')), 'les deux offres fermées, le client en recevra deux le 14 janvier');
		$this->assertEquals(1, substr_count($html, s("déjà une livraison")), 'une seule des deux passe à un jour déjà livré');

	}

	// La livraison gardée d'un abonnement résilié reste à la date fermée : le panneau ne compte que l'autre abonné
	public function testListCanceled(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-19']);
		$ePassCanceled = $this->subscribe($eOffer, ['startAt' => '2026-12-19'] + $this->getPaid(self::TODAY), $this->getCustomerOther());

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePassCanceled['id'], 'canceledReason' => NULL, 'cancelEnd' => $this->getDelivery($ePassCanceled, '2026-12-19', 'date')['id']])), 'décor : résilié après le 19');

		$this->assertEquals([[$ePass['id'], '2026-12-24', TRUE, 2]], $this->getReport($eOffer, '2026-12-19'), 'celle de l\'abonnement résilié ne se reporte pas');

		$html = $this->renderClose('2026-12-19', $eOffer);
		$this->assertTrue(str_contains($html, $this->getReceived(1, 'deux')), 'un abonné en recevra deux');
		$this->assertFalse(str_contains($html, $this->getReceived(2, 'deux')), 'et non deux');

	}

	// Une date passée qui garde sa livraison : le report en retard dit aussi le nombre reçu
	public function testListLate(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST);
		$this->subscribe($eOffer, ['startAt' => '2026-12-19']);

		$this->setClock('2026-12-20');

		$this->assertTrue(str_contains(
			$this->renderClose('2026-12-19', $eOffer),
			p("<b>{value} livraison</b> en retard est reportée au <b>{target}</b>.", "<b>{value} livraisons</b> en retard sont reportées au <b>{target}</b>.", 1, ['target' => PassUi::getDate('2026-12-24')]).' '.$this->getReceived(1, 'deux')
		), 'en retard, et deux le 24');

	}

	/**
	 * Fermée depuis la page de la date, pour un rythme et une liste livrés le même jeudi : les livraisons ne passent pas
	 * au même jour, et seul l'abonné de la liste en recevra deux. Le rythme seul, sa date libre reste annoncée. Le
	 * lendemain, le même report se dit en retard.
	 */
	public function testListWithRhythm(): void {

		$this->setClock(self::TODAY);

		$eOfferRhythm = $this->createOffer(self::RHYTHM);
		$ePassRhythm = $this->subscribe($eOfferRhythm, ['startAt' => '2026-12-03']);

		$this->assertEquals([[$ePassRhythm['id'], '2027-01-14', FALSE, 1]], $this->getReport($eOfferRhythm, '2026-12-10'));
		$this->assertTrue(str_contains($this->renderClose('2026-12-10'), $this->getFree(1, '2027-01-14')), 'le rythme seul garde sa phrase');

		$eOfferList = $this->createOffer(['dates' => ['2026-12-10', '2026-12-17']] + self::LIST);
		$this->subscribe($eOfferList, ['startAt' => '2026-12-10'], $this->getCustomerOther());

		$this->assertTrue(str_contains(
			$this->renderClose('2026-12-10'),
			$this->getMovedApart(2).' '.$this->getReceivedApart(1, 'deux')
		), 'deux livraisons reportées, un abonné en recevra deux');

		$this->setClock('2026-12-11');

		$this->assertTrue(str_contains(
			$this->renderClose('2026-12-10'),
			p("<b>{value} livraison</b> en retard est reportée.", "<b>{value} livraisons</b> en retard sont reportées.", 2).' '.$this->getReceivedApart(1, 'deux')
		), 'le lendemain, les deux sont en retard');

	}

	// O1 : les livraisons reportées reviennent, sauf celle qu'on a décalée depuis
	public function testReopen(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePassFirst = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);
		$ePassSecond = $this->subscribe($eOffer, ['startAt' => '2026-12-03'], $this->getCustomerOther());

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'));

		$eDeliveryHand = $this->getDelivery($ePassSecond, '2026-12-10');
		$eDeliveryHand['date'] = '2027-01-21';
		$this->assertTrue(DeliveryLib::move($eDeliveryHand));

		$this->assertEquals([$eOffer['id'] => ['2026-12-10' => ['2027-01-14']]], DeliveryLib::getReopenDates($this->eStructure, $this->getOffers($eOffer), ['2026-12-10']));

		$this->assertTrue(DeliveryLib::reopenDate($this->loadOffer($eOffer), '2026-12-10'));

		$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates']);

		$eDelivery = $this->getDeliveries($ePassFirst)->find(fn(Delivery $e) => $e['dateInitial'] === '2026-12-10')->first();
		$this->assertEquals('2026-12-10', $eDelivery['date'], 'la livraison reportée revient');
		$this->assertEquals(NULL, $eDelivery['dateClosed']);

		$eDeliveryHand = $this->getDeliveries($ePassSecond)->find(fn(Delivery $e) => $e['dateInitial'] === '2026-12-10')->first();
		$this->assertEquals('2027-01-21', $eDeliveryHand['date'], 'la livraison décalée à la main reste');

		$this->assertFalse(DeliveryLib::reopenDate($this->loadOffer($eOffer), '2026-12-10'), 'une date rouverte ne l\'est pas deux fois');

	}

	// O1 : une livraison reportée puis marquée livrée reste à sa date, et ne retient plus la date fermée
	public function testReopenDone(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'));

		$eDelivery = $this->getDelivery($ePass, '2026-12-10');
		$this->assertEquals('2027-01-14', $eDelivery['date']);
		$this->assertTrue(DeliveryLib::done($eDelivery));

		$this->assertTrue(DeliveryLib::reopenDate($this->loadOffer($eOffer), '2026-12-10'));

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['dateInitial'] === '2026-12-10')->first();
		$this->assertEquals('2027-01-14', $eDelivery['date'], 'la livraison livrée reste où elle est');
		$this->assertEquals(Delivery::DONE, $eDelivery['status']);
		$this->assertEquals(NULL, $eDelivery['dateClosed'], 'elle ne retient plus la date rouverte');
		$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates']);

	}

	public function testReopenPanel(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$this->assertTrue(str_contains($this->renderReopen($eOffer), s("Aucune date à venir n'est fermée.")), 'témoin : rien de fermé, le panneau le dit');

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'), 'décor : le 10 fermé');
		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-17'), 'décor : le 17 fermé');

		$panel = $this->renderReopen($eOffer);
		$text = $this->getText($panel);

		$this->assertEquals(['2026-12-10', '2026-12-17'], $this->getReopenedDates($panel), 'les deux dates, chacune avec son geste');

		foreach(['2026-12-10' => '2027-01-14', '2026-12-17' => '2027-01-21'] as $date => $target) {
			$moved = p("{value} livraison reportée au {date}", "{value} livraisons reportées au {date}", 1, ['date' => \util\DateUi::textual($target, PassUi::getDateFormat($target))]);
			$this->assertTrue(str_contains($text, mb_ucfirst(PassUi::getDate($date)).' '.s("Fermée").' '.$moved), 'le '.$date.' avec où est partie sa livraison : '.$text);
		}

		$this->setClock('2026-12-11');

		$this->assertEquals(['2026-12-17'], $this->getReopenedDates($this->renderReopen($eOffer)), 'une date passée ne se rouvre plus d\'ici');

	}

	/** « Rouvrir une date » lit ses dates fermées ensemble : trois ne demandent pas plus de requêtes qu'une. */
	public function testReopenPanelQueries(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$count = function() use($eOffer): array {

			// Une première fois sans compter : la page y remplit les caches qui durent d'une requête à l'autre
			$dates = $this->getReopenedDates($this->renderReopen($eOffer));

			return [$dates, $this->countQueries(fn() => $this->renderReopen($eOffer))];

		};

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'), 'décor : le 10 fermé');

		[$dates, $queries] = $count();

		$this->assertEquals(['2026-12-10'], $dates, 'décor : une date à rouvrir');

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-17'), 'décor : le 17 fermé');
		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-24'), 'décor : le 24 fermé');

		[$dates, $queriesAfter] = $count();

		$this->assertEquals(['2026-12-10', '2026-12-17', '2026-12-24'], $dates, 'décor : trois dates à rouvrir');
		$this->assertEquals($queries, $queriesAfter, 'autant de requêtes');

	}

	/**
	 * Une souscription et un « Décaler » construits avant la fermeture : refusés sous le verrou de l'offre.
	 */
	public function testRaces(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-17']);

		$ePassNew = new Pass([
			'structure' => $this->eStructure,
			'offer' => $eOffer,
		]);

		$fw = new \FailWatch();

		$ePassNew->build(PassLib::getPropertiesCreate(), [
			'customer' => $this->getCustomerOther()['id'],
			'startAt' => '2026-12-10',
			'price' => $eOffer['price'],
		], new \PropertyList('create'));

		PassLib::buildPayment($ePassNew, []);

		$this->assertTrue($fw->ok());

		$eDeliveryMove = $this->getDeliveries($ePass)->first();
		$eDeliveryMove['date'] = '2026-12-10';

		$this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'), 'une date sans livraison se ferme');

		$this->assertFalse(DeliveryLib::move($eDeliveryMove), '« Décaler » vers une date fermée entre-temps est refusé');
		$this->assertEquals('2026-12-17', $this->getDeliveries($ePass)->first()['date']);

		try {
			PassLib::subscribe($ePassNew);
		} catch(\FailAction) {
		}

		$this->assertTrue($fw->has('Pass::startAt.offered'), 'la première livraison choisie est entrée dans les dates fermées');
		$this->assertEquals(1, Pass::model()->whereOffer($eOffer)->count(), 'aucun abonné n\'est écrit');

	}

	// Sur une structure hors du package, aucune route n'écrit
	public function testRoutesRefused(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$action = $this->runPage('pass/delivery', 'doCloseDate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => '2026-12-10',
		]);

		$this->assertTrue($action instanceof \NotExistsAction);
		$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates'], 'rien n\'est écrit');

		$action = $this->runPage('pass/delivery', 'doReopenDate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => '2026-12-10',
		]);

		$this->assertTrue($action instanceof \NotExistsAction);

		$this->assertTrue($this->runPage('pass/delivery', 'reopenDate', 'GET', [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
		]) instanceof \NotExistsAction, 'le panneau « Rouvrir une date » ne s\'ouvre pas');

	}

	// « Fermer la date » puis « Rouvrir » joués par les routes, sur la structure du décor ouverte au package
	public function testRoutes(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$input = [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => '2026-12-10',
		];

		// Le panneau annonce la date où passe chaque livraison à faire, celle que la fermeture écrit ensuite
		$cDelivery = DeliveryLib::getCloseReport(DeliveryLib::getByDate($this->eStructure, '2026-12-10'), $this->getOffers($eOffer), '2026-12-10');
		$this->assertEquals(['2027-01-14'], $cDelivery->getColumn('dateTarget'));
		$this->assertEquals([FALSE], $cDelivery->getColumn('taken'));

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', $input));

		$this->assertTrue($action instanceof \ReloadAction, 'la date est fermée');
		$this->assertEquals([], $this->getOfferNames($action), 'fermée pour la seule offre de la date : le message n\'en nomme aucune');
		$this->assertEquals(['2026-12-10'], $this->loadOffer($eOffer)['closedDates']);
		$this->assertEquals('2027-01-14', $this->getDelivery($ePass, '2026-12-10')['date']);

		// Une liste de préparation restée ouverte : son panneau rend l'alerte, comme le second envoi de doCloseDate
		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'closeDate', 'GET', [
			'structure' => (string)$this->eStructure['id'],
			'date' => '2026-12-10',
		]));

		$this->assertTrue($action instanceof \FailAction);
		$this->assertTrue($action->getFailWatch()->has('Offer::closedDates.closed'), 'le panneau dit que la date est déjà fermée');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', $input));

		$this->assertTrue($action instanceof \FailAction);
		$this->assertTrue($action->getFailWatch()->has('Offer::closedDates.closed'), 'un second envoi dit que la date est déjà fermée');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doReopenDate', 'POST', $input));

		$this->assertTrue($action instanceof \ReloadAction, 'la date est rouverte');
		$this->assertEquals([], $this->getOfferNames($action), 'rouverte pour la seule offre de la date : le message n\'en nomme aucune');
		$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates']);

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['dateInitial'] === '2026-12-10')->first();
		$this->assertEquals('2026-12-10', $eDelivery['date'], 'la livraison reportée revient');

	}

	/**
	 * L'offre d'une autre structure, dont les livraisons seraient pourtant de celle du décor : les deux panneaux et la
	 * fermeture la refusent. La même offre rendue à sa structure se ferme.
	 */
	public function testRoutesOtherStructure(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$input = [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => '2026-12-10',
		];

		// Écrit sans `build()` : aucun formulaire ne change la structure d'une offre, et c'est cet état que le cas éprouve
		Offer::model()->update($eOffer, ['structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2])]);

		foreach(['closeDate' => 'GET', 'reopenDate' => 'GET', 'doCloseDate' => 'POST'] as $action => $method) {
			$result = $this->runOpen(fn() => $this->runPage('pass/delivery', $action, $method, $input));
			$this->assertTrue($result instanceof \NotExpectedAction, $action.' refuse l\'offre : '.$result::class);
		}

		$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates'], 'rien n\'est fermé');

		Offer::model()->update($eOffer, ['structure' => $this->eStructure]);

		$this->assertTrue($this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', $input)) instanceof \ReloadAction, 'témoin : rendue à sa structure, elle se ferme');
		$this->assertEquals(['2026-12-10'], $this->getReopenedDates($this->renderReopen($eOffer)), 'témoin : et le panneau la propose à rouvrir');

	}

	/**
	 * Fermer une date et la rouvrir reportent les livraisons de tous ses abonnés : ces gestes demandent d'administrer la
	 * structure, comme une date de boutique. Un membre au rôle vente qui n'administre pas est refusé sur chaque route,
	 * depuis une offre comme depuis la liste de préparation, et garde « Décaler ».
	 */
	public function testRoutesSellerRefused(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$withOffer = [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => '2026-12-10',
		];
		$fromList = [
			'structure' => (string)$this->eStructure['id'],
			'date' => '2026-12-10',
		];

		$this->runAsSeller(function() use($eOffer, $ePass, $withOffer, $fromList) {

			$this->assertTrue($this->eStructure->canWriteSelling(), 'témoin : le membre a le rôle vente');
			$this->assertFalse($this->eStructure->canManage(), 'témoin : il n\'administre pas la structure');
			$eDelivery = $this->getDelivery($ePass, '2026-12-10', 'date');
			$this->assertTrue($this->runOpen(fn() => $this->runPage('pass/delivery', 'move', 'GET', ['id' => $eDelivery['id']])) instanceof \ViewAction, '« Décaler » lui reste');

			$this->assertFalse($this->loadOffer($eOffer)->canCloseDate(), 'le menu de l\'offre ne propose pas « Fermer une date »');

			foreach([
				'du panneau ouvert depuis l\'offre' => ['closeDate', 'GET', $withOffer],
				'du panneau ouvert depuis la liste' => ['closeDate', 'GET', $fromList],
				'du panneau des dates fermées' => ['reopenDate', 'GET', $withOffer],
				'de la fermeture depuis l\'offre' => ['doCloseDate', 'POST', $withOffer],
				'de la fermeture depuis la liste' => ['doCloseDate', 'POST', $fromList],
			] as $label => [$action, $method, $input]) {

				$result = $this->runOpen(fn() => $this->runPage('pass/delivery', $action, $method, $input));

				$this->assertTrue($result instanceof \NotAllowedAction, 'refus '.$label.' : '.$result::class);

			}

			$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates'], 'rien n\'est fermé');
			$this->assertEquals('2026-12-10', $this->getDelivery($ePass, '2026-12-10', 'date')['date'], 'la livraison reste à sa date');

		});

		// Fermée par l'administrateur, la date ne se rouvre pas sous le rôle vente
		$this->assertTrue($this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', $withOffer)) instanceof \ReloadAction, 'témoin : l\'administrateur ferme la date');

		$this->runAsSeller(function() use($eOffer, $withOffer) {

			$result = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doReopenDate', 'POST', $withOffer));

			$this->assertTrue($result instanceof \NotAllowedAction, 'la réouverture est refusée : '.$result::class);
			$this->assertEquals(['2026-12-10'], $this->loadOffer($eOffer)['closedDates'], 'la date reste fermée');

		});

	}

	// Une offre du jour qui ne peut pas fermer la date laisse « Fermer la date » aux autres, et garde ses livraisons
	public function testRoutesPartial(): void {

		$this->setClock(self::TODAY);

		$eOfferRhythm = $this->createOffer(self::RHYTHM);
		$ePassRhythm = $this->subscribe($eOfferRhythm, ['startAt' => '2026-12-03']);

		$eOfferList = $this->createOffer(['dates' => ['2026-12-10', '2026-12-17']] + self::LIST);
		$ePassList = $this->subscribe($eOfferList, ['startAt' => '2026-12-10'], $this->getCustomerOther());

		$input = [
			'structure' => (string)$this->eStructure['id'],
			'date' => '2026-12-17',
		];

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', '/ferme/{id}/abonnements/livraisons/{date}', 'GET', ['id' => (string)$this->eStructure['id']] + $input)));
		$this->assertTrue($data->closable, 'la liste propose « Fermer la date », l\'offre à rythme pouvant la fermer');

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'closeDate', 'GET', $input)));
		$this->assertEquals([$eOfferRhythm['id']], $data->cOffer->getIds(), 'le panneau ferme l\'offre à rythme');
		$this->assertEquals([$eOfferList['id']], $data->cOfferRefused->getIds(), 'le panneau nomme la liste, sans date après le 17');
		$this->assertEquals([$ePassRhythm['id']], array_values(array_unique($data->cDelivery->getColumnCollection('pass')->getIds())), 'l\'inventaire ne compte que ce qui ferme');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', $input));

		$this->assertTrue($action instanceof \ReloadAction, 'la date est fermée pour l\'offre qui le peut');
		$this->assertEquals(['Panier du jeudi'], $this->getOfferNames($action), 'le message la nomme, l\'autre livrant encore ce jour-là');
		$this->assertEquals(['2026-12-17'], $this->loadOffer($eOfferRhythm)['closedDates']);
		$this->assertEquals(NULL, $this->loadOffer($eOfferList)['closedDates'], 'la liste ne ferme pas la date');
		$this->assertEquals(['2026-12-10', '2026-12-17'], $this->getDeliveries($ePassList)->getColumn('date'), 'les livraisons de la liste restent');

		// Il ne reste que la liste, qui ne peut pas fermer : le second envoi rend son refus
		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', $input));

		$this->assertTrue($action instanceof \FailAction);
		$this->assertTrue($action->getFailWatch()->has('Offer::closedDates.next'));

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doReopenDate', 'POST', ['offer' => (string)$eOfferRhythm['id']] + $input));

		$this->assertTrue($action instanceof \ReloadAction, 'la date est rouverte pour l\'offre qui l\'avait fermée');
		$this->assertEquals(['Panier du jeudi'], $this->getOfferNames($action), 'et le message la nomme');

	}

	// Deux offres de la date ferment et la troisième livre encore : le message joint leurs noms, rangés, comme une phrase
	public function testRoutesPartialMessage(): void {

		$this->setClock(self::TODAY);

		$this->subscribe($this->createOffer(self::RHYTHM), ['startAt' => '2026-12-03']);
		$this->subscribe($this->createOffer(['name' => 'Lait & œufs'] + self::RHYTHM), ['startAt' => '2026-12-03']);
		$this->subscribe($this->createOffer(['dates' => ['2026-12-10', '2026-12-17']] + self::LIST), ['startAt' => '2026-12-10'], $this->getCustomerOther());

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'date' => '2026-12-17',
		]));

		$this->assertTrue($action instanceof \ReloadAction, 'la date est fermée pour les deux offres qui le peuvent');
		$this->assertEquals(s("Le {date} est fermé pour {offer}.", ['date' => PassUi::getDate('2026-12-17'), 'offer' => 'Lait &amp; œufs et Panier du jeudi']), AlertUi::getSuccess('Delivery::dateClosed', $this->getOptions($action)));

	}

	// Les offres que nomme le message d'une date fermée ou rouverte
	private function getOfferNames(\ReloadAction $action): array {
		return $this->getOptions($action)['offers'];
	}

	private function getOptions(\ReloadAction $action): array {
		return new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action);
	}

	// Ce que le panneau reporterait de `$date` : l'abonnement, la date d'arrivée, si elle est prise et le nombre reçu
	private function getReport(Offer $eOffer, string $date): array {

		$cDelivery = DeliveryLib::getCloseReport(DeliveryLib::getByDate($this->eStructure, $date), $this->getOffers($eOffer), $date);
		$report = [];

		foreach($cDelivery->find(fn(Delivery $e) => $e->acceptMove()) as $eDelivery) {
			$report[] = [$eDelivery['pass']['id'], $eDelivery['dateTarget'], $eDelivery['taken'], $eDelivery['received']];
		}

		return $report;

	}

	// Le panneau « Fermer une date », ouvert depuis l'offre, ou depuis la page de la date sans elle
	private function renderClose(string $date, Offer $eOffer = new Offer()): string {
		return $this->renderPanel('pass/delivery', 'closeDate', ['structure' => (string)$this->eStructure['id'], 'date' => $date] + ($eOffer->empty() ? [] : ['offer' => (string)$eOffer['id']]));
	}

	private function renderReopen(Offer $eOffer): string {
		return $this->renderPanel('pass/delivery', 'reopenDate', ['structure' => (string)$this->eStructure['id'], 'offer' => (string)$eOffer['id']]);
	}

	// Les dates que le panneau propose de rouvrir, par ce que leur bouton poste
	private function getReopenedDates(string $panel): array {

		preg_match_all('/<a data-ajax="\/pass\/delivery:doReopenDate"[^>]* post-date="([^"]*)"/', $panel, $matches);

		return $matches[1];

	}

	private function getMoved(int $number, string $date): string {
		return p("<b>{value} livraison</b> est reportée au <b>{target}</b>.", "<b>{value} livraisons</b> sont reportées au <b>{target}</b>.", $number, ['target' => PassUi::getDate($date)]);
	}

	// Passées à des jours différents, que l'inventaire dit seul
	private function getMovedApart(int $number): string {
		return p("<b>{value} livraison</b> est reportée.", "<b>{value} livraisons</b> sont reportées.", $number);
	}

	private function getReceivedApart(int $customers, string $received): string {
		return p("<b>{value} abonné</b> en recevra {received} le même jour.", "<b>{value} abonnés</b> en recevront {received} le même jour.", $customers, ['received' => $received]);
	}

	private function getReceived(int $customers, string $received): string {
		return p("<b>{value} abonné</b> en recevra {received} ce jour-là.", "<b>{value} abonnés</b> en recevront {received} ce jour-là.", $customers, ['received' => $received]);
	}

	private function getFree(int $number, string $date): string {
		return p("<b>{value} livraison</b> est reportée au <b>{target}</b>, la première date libre de l'abonnement.", "<b>{value} livraisons</b> sont reportées au <b>{target}</b>, la première date libre de chaque abonnement.", $number, ['target' => PassUi::getDate($date)]);
	}

	private function getOffers(Offer $eOffer): \Collection {

		$eOffer = $this->loadOffer($eOffer);

		return new \Collection([$eOffer['id'] => $eOffer]);

	}

	// La livraison d'un abonné qui était, ou qu'une fermeture a quittée, à `$date`
	private function getDelivery(Pass $ePass, string $date, string $property = 'dateClosed'): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e[$property] === $date)->first();
	}

}
?>

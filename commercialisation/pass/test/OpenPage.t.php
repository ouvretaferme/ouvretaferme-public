<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';

/**
 * Une page d'abonnement restée ouverte pendant qu'un autre geste change l'état : le bouton qu'elle montre encore répond
 * par le succès quand le geste est déjà fait, sans rien réécrire, ou par un refus qui dit pourquoi, jamais par « La page
 * n'existe pas ».
 *
 * - déjà fait, le geste réussit : la carte retirée, la livraison livrée depuis la liste des ventes ou remise à livrer ;
 * - fermé entre-temps, il dit son refus : enregistrer ou demander la carte, livrer, remettre à livrer, décaler ou redater
 *   une livraison, modifier une offre, fermer ou rouvrir une date, ajouter un abonné ;
 * - sans droit, la réponse est la même avant et après le changement.
 *
 * « Résilier » et « Annuler la livraison » se jouent dans `PanelClosed`, « Renouveler » et « Réabonner » dans `Renew` et
 * `RenewEarly`, la facture dans `InvoiceOrdinary`, la cagnotte désactivée dans `WalletDisable`.
 *
 * L'offre livre quatre jeudis à partir du 3 décembre 2026, l'abonné est ajouté le 29 novembre et réglé ce jour-là.
 *
 * Lancement : dev/test package=pass file=OpenPage
 */
class OpenPageTest extends PassFixtureTest {

	const TODAY = '2026-11-29';
	const DATE = '2026-12-03';
	const NEXT = '2026-12-10';
	const CLOSED = '2026-12-17';

	const OFFER = ['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4];

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->setAdminOnline();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	// Le panneau ouvert dans deux onglets : le second remettait à livrer une livraison qui l'est déjà, et perdait la page
	public function testUndoneElsewhere(): void {

		$ePass = $this->subscribeDone();
		$eDelivery = $this->getPosition($ePass, 1);

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runDelivery('undo', 'GET', $eDelivery)), 'témoin : le panneau s\'ouvre');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::undo($this->getPosition($ePass, 1))), 'remise à livrer dans un autre onglet');

		$history = $this->countHistory($eDelivery['sale']);

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runDelivery('doUndo', 'POST', $eDelivery)), 'déjà à livrer, le geste réussit');
		$this->assertEquals([Delivery::PLANNED, self::DATE], [$this->getPosition($ePass, 1)['status'], $this->getPosition($ePass, 1)['date']], 'la livraison ne bouge pas');
		$this->assertEquals($history, $this->countHistory($eDelivery['sale']), 'sa vente non plus');

		$this->assertRefused('Delivery::undo', $this->runDelivery('undo', 'GET', $eDelivery), 'le panneau ne se rouvre pas');
		$this->assertRefused('Delivery::undo', $this->runSale('undoSale', 'GET', $eDelivery['sale']), 'ni depuis la liste des ventes');

	}

	/**
	 * Deux clics au même instant : le second a lu la livraison faite, et la trouve à livrer sous le verrou. Il réussit sans
	 * écrire, et porte de quoi nommer le client dans son message.
	 */
	public function testUndoneUnderLock(): void {

		$ePass = $this->subscribeDone();
		$eDelivery = $this->getPosition($ePass, 1);
		$name = $eDelivery['pass']['customer']->getName();

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::undoOnce($this->getPosition($ePass, 1))), 'le premier clic remet à livrer');

		$history = $this->countHistory($eDelivery['sale']);

		$this->assertEquals(Delivery::DONE, $eDelivery['status'], 'décor : le second clic l\'a lue faite');
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::undoOnce($eDelivery)), 'le second réussit');

		$this->assertEquals($history, $this->countHistory($eDelivery['sale']), 'une seule écriture');
		$this->assertEquals($name, $eDelivery['pass']['customer']->getName(), 'le message nomme le client');

	}

	/**
	 * Remise à livrer puis annulée dans un autre onglet, la livraison ne se remet plus à livrer : « Cette livraison est déjà
	 * à livrer. » serait faux.
	 */
	public function testUndoCanceledElsewhere(): void {

		$ePass = $this->subscribeDone();
		$eDelivery = $this->getPosition($ePass, 1);
		$eDeliveryRead = $this->getPosition($ePass, 1);

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::undo($this->getPosition($ePass, 1))), 'décor : remise à livrer');
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($this->getPosition($ePass, 1))), 'décor : puis annulée');

		$this->assertRefused('Delivery::undo.refused', $this->runDelivery('doUndo', 'POST', $eDelivery), 'le geste');
		$this->assertRefused('Delivery::undo.refused', $this->runDelivery('undo', 'GET', $eDelivery), 'le panneau');
		$this->assertRefused('Delivery::undo.refused', $this->runDelivery('correct', 'GET', $eDelivery), 'le panneau « Corriger une livraison »');
		$this->assertRefused('Delivery::undo.refused', $this->runSale('undoSale', 'GET', $eDelivery['sale']), 'la liste des ventes');

		$this->assertFalse($this->runOpen(fn() => DeliveryLib::undoOnce($eDeliveryRead)), 'annulée entre la lecture et le verrou');
		$this->assertEquals('undo.refused', $eDeliveryRead->getUndoRefusal(), 'le refus se choisit sur l\'état relu');

		$this->assertEquals(Delivery::CANCELED, $this->getPosition($ePass, 1)['status'], 'elle reste annulée');

	}

	// La fiche du client passée au professionnel ferme le geste : la livraison est faite, pas « déjà à livrer »
	public function testUndoProElsewhere(): void {

		$ePass = $this->subscribeDone();
		$eDelivery = $this->getPosition($ePass, 1);

		// Sans build() : l'étape `category.pass` refuserait la fiche d'un abonnement encore livré, et seul compte le type
		\selling\Customer::model()->update($ePass['customer'], ['type' => \selling\Customer::PRO]);

		$this->assertRefused('Delivery::undo.refused', $this->runDelivery('undo', 'GET', $eDelivery), 'le panneau');
		$this->assertRefused('Delivery::undo.refused', $this->runDelivery('doUndo', 'POST', $eDelivery), 'le geste');
		$this->assertRefused('Delivery::pro', $this->runSale('undoSale', 'GET', $eDelivery['sale']), 'la liste des ventes dit comment le rouvrir');

		$this->assertEquals(Delivery::DONE, $this->getPosition($ePass, 1)['status'], 'elle reste faite');

	}

	/**
	 * « Livré » de la liste des ventes sur une livraison déjà faite, qui réussit sans rien écrire, puis sur une livraison
	 * annulée. Celle du 10 décembre est annulée avant sa date : dire d'attendre sa date ferait revenir pour rien.
	 */
	public function testDoneSaleElsewhere(): void {

		$ePass = $this->subscribeFirst();

		$this->assertEquals([1, 1], $this->runOpen(fn() => [DeliveryLib::createSales($this->eStructure, self::DATE), DeliveryLib::createSales($this->eStructure, self::NEXT)]), 'décor : les ventes des deux premières livraisons');

		$eDelivery = $this->getPosition($ePass, 1);
		$eDeliveryNext = $this->getPosition($ePass, 2);

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getPosition($ePass, 1))), 'livrée dans un autre onglet');

		$history = $this->countHistory($eDelivery['sale']);

		$this->assertEquals([\ReloadAction::class, 'Delivery::done'], $this->describeAction($this->runSale('doDoneSale', 'POST', $eDelivery['sale'])), 'déjà livrée, le geste réussit');
		$this->assertEquals($history, $this->countHistory($eDelivery['sale']), 'sa vente ne bouge pas');

		$this->assertRefused('Delivery::future', $this->runSale('doDoneSale', 'POST', $eDeliveryNext['sale']), 'témoin : à venir, elle attend sa date');
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($this->getPosition($ePass, 2))), 'annulée dans un autre onglet');

		$this->assertRefused('Delivery::doneCanceled', $this->runSale('doDoneSale', 'POST', $eDeliveryNext['sale']), 'annulée');
		$this->assertEquals(\selling\Sale::CANCELED, \selling\SaleLib::getById($eDeliveryNext['sale']['id'])['preparationStatus'], 'sa vente reste annulée');

	}

	// Décaler une livraison faite, annulée, ou d'un abonnement résilié depuis l'ouverture du panneau
	public function testMoveElsewhere(): void {

		$ePass = $this->subscribeFirst();
		$eDelivery = $this->getPosition($ePass, 1);
		$eDeliveryNext = $this->getPosition($ePass, 2);
		$eDeliveryKept = $this->getPosition($ePass, 3);

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runDelivery('move', 'GET', $eDelivery)), 'témoin : le panneau s\'ouvre');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getPosition($ePass, 1))), 'faite dans un autre onglet');
		$this->assertMoveRefused($eDelivery, 'faite');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($this->getPosition($ePass, 2))), 'annulée dans un autre onglet');
		$this->assertMoveRefused($eDeliveryNext, 'annulée');

		$this->cancel($ePass, $eDeliveryKept);
		$this->assertEquals(Delivery::PLANNED, $this->getPosition($ePass, 3)['status'], 'décor : la troisième, dernière prise, reste à livrer');
		$this->assertMoveRefused($eDeliveryKept, 'd\'un abonnement résilié');

	}

	// La date d'une livraison faite, corrigée depuis une fiche ouverte avant qu'elle soit remise à livrer
	public function testUpdateDateElsewhere(): void {

		$ePass = $this->subscribeDone();
		$eDelivery = $this->getPosition($ePass, 1);

		$this->assertEquals([\ReloadAction::class, 'Delivery::dateUpdated'], $this->describeAction($this->runDelivery('doUpdateDate', 'POST', $eDelivery, ['date' => '2026-12-02'])), 'témoin : faite, sa date se corrige');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::undo($this->getPosition($ePass, 1))), 'remise à livrer dans un autre onglet');

		$this->assertRefused('Delivery::updateDate', $this->runDelivery('doUpdateDate', 'POST', $eDelivery, ['date' => '2026-12-01']), 'à livrer, sa date ne se corrige plus');
		$this->assertEquals('2026-12-02', $this->getPosition($ePass, 1)['date'], 'la date ne bouge pas');

	}

	// Une offre archivée pendant que son panneau « Modifier l'offre » est ouvert
	public function testOfferArchivedElsewhere(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$input = ['id' => (string)$eOffer['id']];

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runOffer('update', 'GET', $input)), 'témoin : le panneau s\'ouvre');

		$this->archive($eOffer);

		$this->assertRefused('Offer::update.archived', $this->runOffer('update', 'GET', $input), 'le panneau');
		$this->assertRefused('Offer::update.archived', $this->runOffer('queryProduct', 'POST', $input + ['query' => 'courgette']), 'la recherche du contenu');
		$this->assertRefused('Offer::update.archived', $this->runOffer('addProduct', 'POST', $input + ['product' => (string)$this->getProduct()['id']]), 'l\'ajout d\'un produit');
		$this->assertRefused('Offer::update.archived', $this->runOffer('doUpdate', 'POST', $input + ['name' => 'Panier du vendredi', 'price' => '40']), 'l\'enregistrement');

		$this->assertEquals([self::OFFER['name'], 30.0], [$this->loadOffer($eOffer)['name'], $this->loadOffer($eOffer)['price']], 'l\'offre ne bouge pas');

	}

	/**
	 * Une date à fermer ou à rouvrir depuis le menu d'une offre archivée entre-temps. Fermer disait qu'aucune date ne suit
	 * celle-ci, ce qui est faux, et rouvrir ramenait la livraison reportée. Celle du 17 décembre est fermée avant l'archivage.
	 */
	public function testCloseDateArchivedElsewhere(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::OFFER);
		$ePass = $this->subscribe($eOffer, ['startAt' => self::DATE] + $this->getPaid(self::TODAY));

		$input = [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => self::NEXT,
		];
		$inputClosed = ['date' => self::CLOSED] + $input;

		$this->assertEquals([\ReloadAction::class, 'Delivery::dateClosed'], $this->describeAction($this->runDate('doCloseDate', 'POST', $inputClosed)), 'décor : le 17 décembre fermé');

		$dates = $this->getDeliveries($ePass)->getColumn('date');
		$this->assertFalse(in_array(self::CLOSED, $dates, TRUE), 'décor : sa livraison est reportée');

		$eOfferRead = $this->loadOffer($eOffer);

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runDate('closeDate', 'GET', $input)), 'témoin : le panneau « Fermer une date » s\'ouvre');
		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runDate('reopenDate', 'GET', $input)), 'témoin : le panneau « Rouvrir une date » aussi');
		$this->assertRefused('Offer::closedDates.reopen', $this->runDate('doReopenDate', 'POST', $input), 'témoin : une date ouverte se dit déjà rouverte');

		$this->archive($eOffer);

		$this->assertRefused('Offer::closedDates.refused', $this->runDate('closeDate', 'GET', $input), 'le panneau « Fermer une date »');
		$this->assertRefused('Offer::closedDates.refused', $this->runDate('reopenDate', 'GET', $input), 'le panneau « Rouvrir une date »');
		$this->assertRefused('Offer::closedDates.refused', $this->runDate('doCloseDate', 'POST', $input), 'la fermeture');
		$this->assertRefused('Offer::closedDates.refused', $this->runDate('doReopenDate', 'POST', $inputClosed), 'la réouverture');

		$fw = new \FailWatch();

		$this->assertFalse($this->runOpen(fn() => DeliveryLib::closeDate(new \Collection([$eOfferRead['id'] => $eOfferRead]), self::NEXT)), 'à fermer, archivée entre la lecture et le verrou');
		$this->assertEquals(['Offer::closedDates.refused'], array_column($fw->get(), 1), 'le même refus');

		$fw = new \FailWatch();

		$this->assertFalse($this->runOpen(fn() => DeliveryLib::reopenDate($eOfferRead, self::CLOSED)), 'à rouvrir, de même');
		$this->assertEquals(['Offer::closedDates.refused'], array_column($fw->get(), 1), 'le même refus');

		$this->assertEquals([self::CLOSED], $this->loadOffer($eOffer)['closedDates'], 'le 17 décembre seul reste fermé');
		$this->assertEquals($dates, $this->getDeliveries($ePass)->getColumn('date'), 'aucune livraison ne bouge');

	}

	// L'ajout d'un abonné, ou des clients d'un groupe, à une offre archivée pendant que le panneau est ouvert
	public function testSubscribeArchivedElsewhere(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();

		$eOffer = $this->createOffer(self::OFFER);
		$input = ['offer' => (string)$eOffer['id']];
		$customer = (string)$this->getCustomer()['id'];

		$this->assertEquals([\ViewAction::class], $this->describeAction($this->runPass('create', 'GET', $input)), 'témoin : le panneau s\'ouvre');

		$this->archive($eOffer);

		$this->assertRefused('Pass::offer.closed', $this->runPass('create', 'GET', $input), 'le panneau');
		$this->assertRefused('Pass::offer.closed', $this->runPass('createCollection', 'GET', $input), 'le panneau d\'un groupe');
		$this->assertRefused('Pass::offer.closed', $this->runPass('payments', 'POST', $input + ['startAt' => self::DATE, 'payments' => '1']), 'le champ « Règlement »');
		$this->assertRefused('Pass::offer.closed', $this->runPass('doCreate', 'POST', $input + ['customer' => $customer, 'startAt' => self::DATE, 'price' => '30', 'payments' => '1']), 'l\'ajout');
		$this->assertRefused('Pass::offer.closed', $this->runPass('doCreateCollection', 'POST', $input + ['customers' => [$customer], 'startAt' => self::DATE, 'price' => '30', 'payments' => '1']), 'l\'ajout d\'un groupe, en un seul refus');

		$this->assertEquals(0, Pass::model()->whereOffer($eOffer)->count(), 'aucun abonné');

	}

	// Le client saisit sa carte sur une page ouverte avant la résiliation de son abonnement
	public function testSaveCardCanceledElsewhere(): void {

		$ePass = $this->subscribeCard();

		$this->assertEquals([\JsonAction::class], $this->describeAction($this->runCard('doCreateSetup', $ePass)), 'témoin : le formulaire s\'ouvre');

		$this->cancel($ePass);

		$this->assertRefused('Pass::card.refused', $this->runCard('doCreateSetup', $ePass), 'l\'ouverture du formulaire');
		$this->assertRefused('Pass::card.refused', $this->runCard('doSaveCard', $ePass, ['setupIntent' => 'seti_1']), 'l\'enregistrement');

		$this->assertEquals(NULL, $this->getPass($ePass)['cardExternalId'], 'aucune carte n\'est enregistrée');

	}

	/**
	 * La carte retirée par la structure puis par le client, dans les deux sens, et pendant que son retrait chez le
	 * prestataire attend encore : le second geste réussit, sans second retrait ni seconde ligne d'historique.
	 */
	public function testStopCardElsewhere(): void {

		$ePass = $this->subscribeCard();

		$stopByCustomer = fn() => $this->runCard('doStopCard', $ePass);
		$stopByStructure = fn() => $this->runPass('doStopCard', 'POST', ['id' => (string)$ePass['id']]);

		foreach([
			'par la structure, puis par le client' => ['seti_1', $stopByStructure, $stopByCustomer, TRUE],
			'par le client, puis par la structure' => ['seti_2', $stopByCustomer, $stopByStructure, TRUE],
			'par la structure, le retrait en attente, puis par le client' => ['seti_3', $stopByStructure, $stopByCustomer, FALSE],
		] as $case => [$setupIntent, $stopFirst, $stopSecond, $forgotten]) {

			$this->assertEquals([\ReloadAction::class, 'Pass::cardSaved'], $this->describeAction($this->runCard('doSaveCard', $ePass, ['setupIntent' => $setupIntent])), 'décor : carte enregistrée, '.$case);

			CardProviderFixture::$forgotten = $forgotten;
			CardProviderFixture::$forgets = [];

			$history = $this->countHistory($ePass['sale'], 'pass-card-removed');

			$this->assertEquals([\ReloadAction::class, 'Pass::cardStopped'], $this->describeAction($stopFirst()), $case.' : le premier');
			$this->assertEquals([\ReloadAction::class, 'Pass::cardStopped'], $this->describeAction($stopSecond()), $case.' : le second réussit aussi');

			$this->assertEquals([$setupIntent], CardProviderFixture::$forgets, $case.' : un seul retrait chez le prestataire');
			$this->assertEquals($history + 1, $this->countHistory($ePass['sale'], 'pass-card-removed'), $case.' : une seule ligne d\'historique');

		}

	}

	// La structure demande sa carte au client, qui vient de l'enregistrer, ou dont l'abonnement vient d'être résilié
	public function testRequestCardElsewhere(): void {

		$ePass = $this->subscribeCard();
		$input = ['id' => (string)$ePass['id']];

		$this->assertTrue($this->acceptRequestCard($ePass), 'témoin : la fiche propose de la demander');

		$this->assertEquals([\ReloadAction::class, 'Pass::cardSaved'], $this->describeAction($this->runCard('doSaveCard', $ePass, ['setupIntent' => 'seti_1'])), 'enregistrée par le client');
		$this->assertRefused('Pass::cardRequested.refused', $this->runPass('doRequestCard', 'POST', $input), 'carte enregistrée');

		$this->assertEquals([\ReloadAction::class, 'Pass::cardStopped'], $this->describeAction($this->runCard('doStopCard', $ePass)), 'décor : retirée');
		$this->assertTrue($this->acceptRequestCard($ePass), 'témoin : elle se demande de nouveau');

		$this->cancel($ePass);
		$this->assertRefused('Pass::cardRequested.refused', $this->runPass('doRequestCard', 'POST', $input), 'abonnement résilié');

		$this->assertEquals(0, $this->countHistory($ePass['sale'], 'pass-card-requested'), 'aucune demande n\'est partie');

	}

	/**
	 * Sans droit sur l'abonnement, l'offre ou la carte, la réponse est la même avant et après le changement : elle ne dit ni
	 * qu'il est résilié, ni que l'offre est archivée.
	 */
	public function testWithoutRight(): void {

		$ePass = $this->subscribeDone();
		$this->assertEquals(1, $this->runOpen(fn() => DeliveryLib::createSales($this->eStructure, self::NEXT)), 'décor : la vente de la deuxième livraison');

		$eDeliveryDone = $this->getPosition($ePass, 1);
		$eDeliveryNext = $this->getPosition($ePass, 2);

		$offer = (string)$ePass['offer']['id'];
		$date = ['structure' => (string)$this->eStructure['id'], 'offer' => $offer, 'date' => self::NEXT];

		// Le client de l'abonnement sur les gestes de la structure, et la structure sur ceux du client
		$run = function() use($ePass, $eDeliveryDone, $eDeliveryNext, $offer, $date): array {

			$actions = [];

			$this->runAsReader(function() use(&$actions, $ePass, $eDeliveryDone, $eDeliveryNext, $offer, $date): void {

				$actions = [
					'undo' => $this->runDelivery('undo', 'GET', $eDeliveryDone),
					'doUndo' => $this->runDelivery('doUndo', 'POST', $eDeliveryDone),
					'correct' => $this->runDelivery('correct', 'GET', $eDeliveryDone),
					'undoSale' => $this->runSale('undoSale', 'GET', $eDeliveryDone['sale']),
					'doUpdateDate' => $this->runDelivery('doUpdateDate', 'POST', $eDeliveryDone, ['date' => '2026-12-02']),
					'doDoneSale' => $this->runSale('doDoneSale', 'POST', $eDeliveryNext['sale']),
					'move' => $this->runDelivery('move', 'GET', $eDeliveryNext),
					'doMove' => $this->runDelivery('doMove', 'POST', $eDeliveryNext, ['date' => '2026-12-11']),
					'delivery:cancel' => $this->runDelivery('cancel', 'GET', $eDeliveryNext),
					'closeDate' => $this->runDate('closeDate', 'GET', $date),
					'reopenDate' => $this->runDate('reopenDate', 'GET', $date),
					'doCloseDate' => $this->runDate('doCloseDate', 'POST', $date),
					'offer:update' => $this->runOffer('update', 'GET', ['id' => $offer]),
					'offer:queryProduct' => $this->runOffer('queryProduct', 'POST', ['id' => $offer, 'query' => 'courgette']),
					'offer:doUpdate' => $this->runOffer('doUpdate', 'POST', ['id' => $offer, 'name' => 'Panier du vendredi']),
					'create' => $this->runPass('create', 'GET', ['offer' => $offer]),
					'create, from' => $this->runPass('create', 'GET', ['offer' => $offer, 'from' => (string)$ePass['id']]),
					'doCreateCollection' => $this->runPass('doCreateCollection', 'POST', ['offer' => $offer]),
					'pass:cancel' => $this->runPass('cancel', 'GET', ['id' => (string)$ePass['id']]),
					'doRequestCard' => $this->runPass('doRequestCard', 'POST', ['id' => (string)$ePass['id']]),
					'doStopCard' => $this->runPass('doStopCard', 'POST', ['id' => (string)$ePass['id']]),
				];

			});

			// Le salarié voit l'offre sans pouvoir la modifier
			$this->runAsSeller(function() use(&$actions, $offer): void {

				$actions += [
					'salarié, offer:update' => $this->runOffer('update', 'GET', ['id' => $offer]),
					'salarié, offer:queryProduct' => $this->runOffer('queryProduct', 'POST', ['id' => $offer, 'query' => 'courgette']),
					'salarié, offer:doUpdate' => $this->runOffer('doUpdate', 'POST', ['id' => $offer, 'name' => 'Panier du vendredi']),
				];

			});

			$input = ['id' => (string)$ePass['sale']['id']];

			$actions['carte, doCreateSetup'] = $this->runOpen(fn() => $this->runPage('pass/card', '/commande/{id}/carte/:doCreateSetup', 'POST', $input));
			$actions['carte, doSaveCard'] = $this->runOpen(fn() => $this->runPage('pass/card', '/commande/{id}/carte/:doSaveCard', 'POST', $input + ['setupIntent' => 'seti_1']));
			$actions['carte, doStopCard'] = $this->runOpen(fn() => $this->runPage('pass/card', '/commande/{id}/carte/:doStopCard', 'POST', $input));

			return array_map($this->describeAction(...), $actions);

		};

		$refused = $run();

		foreach($refused as $gesture => $description) {
			$this->assertEquals([\NotAllowedAction::class], $description, $gesture.' : refusé faute de droit');
		}

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::undo($this->getPosition($ePass, 1))), 'la première livraison remise à livrer');
		$this->cancel($ePass);
		$this->archive($ePass['offer']);

		$this->assertEquals($refused, $run(), 'résilié et archivée, la réponse ne change pas');

	}

	// L'abonné du 29 novembre, le jour de sa première livraison
	private function subscribeFirst(): Pass {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(self::OFFER), ['startAt' => self::DATE] + $this->getPaid(self::TODAY));

		$this->setClock(self::DATE);

		$this->assertEquals([self::DATE, self::NEXT], array_slice($this->getDeliveries($ePass)->getColumn('date'), 0, 2), 'décor : les 3 et 10 décembre');

		return $ePass;

	}

	private function subscribeDone(): Pass {

		$ePass = $this->subscribeFirst();

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getPosition($ePass, 1))), 'décor : la première livraison faite');

		return $ePass;

	}

	// Un abonnement en trois échéances, la veille de la première, dont le client peut enregistrer sa carte
	private function subscribeCard(): Pass {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(self::OFFER), ['startAt' => self::DATE, 'payments' => 3]);

		$this->setClock(date('Y-m-d', strtotime(PaymentLib::getByPass($ePass)->first()['dueAt'].' - 1 day')).' 18:00:00');

		return $ePass;

	}

	// Résilié tout de suite, ou après la livraison `$eDeliveryEnd`
	private function cancel(Pass $ePass, Delivery $eDeliveryEnd = new Delivery()): void {

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $eDeliveryEnd->empty() ? 0 : $eDeliveryEnd['id'],
		]))), 'résilié dans un autre onglet');

	}

	// Sans build() : seul compte le statut que l'archivage laisse
	private function archive(Offer $eOffer): void {
		Offer::model()->update($eOffer, ['status' => Offer::ARCHIVED]);
	}

	private function assertRefused(string $fail, \Action $action, string $message): void {
		$this->assertEquals([\FailAction::class, [$fail]], $this->describeAction($action), $message);
	}

	private function assertMoveRefused(Delivery $eDelivery, string $case): void {

		$this->assertRefused('Delivery::move', $this->runDelivery('move', 'GET', $eDelivery), $case.' : le panneau');
		$this->assertRefused('Delivery::move', $this->runDelivery('doMove', 'POST', $eDelivery, ['date' => '2026-12-11']), $case.' : l\'enregistrement');
		$this->assertEquals($eDelivery['date'], DeliveryLib::getById($eDelivery['id'])['date'], $case.' : la date ne bouge pas');

	}

	private function runDelivery(string $action, string $method, Delivery $eDelivery, array $input = []): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', $action, $method, ['id' => (string)$eDelivery['id']] + $input));
	}

	private function runSale(string $action, string $method, \selling\Sale $eSale): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', $action, $method, ['sale' => (string)$eSale['id']]));
	}

	private function runDate(string $action, string $method, array $input): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/delivery', $action, $method, $input));
	}

	private function runOffer(string $action, string $method, array $input): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/offer', $action, $method, $input));
	}

	private function runPass(string $action, string $method, array $input): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/pass', $action, $method, $input));
	}

	// Un geste de la page de la carte, joué par le client de l'abonnement
	private function runCard(string $action, Pass $ePass, array $input = []): \Action {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser());

		try {
			return $this->runOpen(fn() => $this->runPage('pass/card', '/commande/{id}/carte/:'.$action, 'POST', ['id' => (string)$ePass['sale']['id']] + $input));
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	private function acceptRequestCard(Pass $ePass): bool {

		$ePassRead = $this->getPass($ePass);
		PassLib::fillCard($ePassRead);

		return $this->runOpen(fn() => $ePassRead->acceptRequestCard());

	}

	private function getPass(Pass $ePass): Pass {
		return PassLib::getById($ePass['id'], Pass::getSelection());
	}

	private function getPosition(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	// Les lignes d'historique d'une vente, celles d'un événement avec `$fqn`
	private function countHistory(\selling\Sale $eSale, ?string $fqn = NULL): int {

		return \selling\History::model()
			->whereSale($eSale)
			->whereEvent(fn() => \selling\Event::model()->select('id')->whereFqn($fqn)->get(), if: $fqn !== NULL)
			->count();

	}

}
?>

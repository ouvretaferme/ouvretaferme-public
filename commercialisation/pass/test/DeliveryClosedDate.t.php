<?php
namespace pass;

/**
 * Une livraison à faire restée sur une date que son offre a fermée. Fermer la date décale les livraisons à faire, et
 * il n'en reste que deux sortes : celle remise à livrer après coup, qui se décale, et celle d'un abonnement résilié, qui
 * s'annule.
 *
 * - Ni « Créer les ventes » ni « Marquer livrées » ne la prennent, sa ligne n'offre pas de la marquer livrée et sa case
 *   ne se coche pas ;
 * - la ligne dit « À décaler » et mène au panneau qui la décale, facture ou non, ou dit « À annuler » et mène au panneau
 *   qui l'annule quand l'annulation est permise ;
 * - quand aucune date ne peut plus la recevoir, la livraison à décaler devient à annuler ; un acompte facturé sans
 *   facture finale, ou dans un exercice clos, la ligne le dit sans geste ;
 * - la fiche de l'abonnement en dit le même état, avec le même geste ;
 * - sur une date ouverte dont l'exercice est clos, l'état porte un cadenas sur la page, sans menu ;
 * - « Annuler la livraison » est éteint de même dans un exercice clos, ou tant qu'un acompte facturé attend la facture ;
 * - la feuille de distribution et le fichier ne la portent pas, même cochée, et refusent de sortir quand elle est cochée
 *   seule ;
 * - le panneau « Créer les ventes » la range sous « Date fermée », avec ce qu'elle attend ;
 * - « Remettre à livrer » sur une date fermée la laisse à cette date, par sa ligne comme par la barre, et les deux
 *   panneaux disent d'avance ce qu'elle attendra ;
 * - réglée par la cagnotte, elle dit et ouvre la même chose ;
 * - le titre dit « Fermée » quand il ne reste qu'elle à faire, même la date passée, et la rangée « À livrer » dit « En
 *   retard » seulement pour une livraison que la date peut encore livrer ;
 * - la page des abonnements la dit avec le même mot, dans la liste des abonnés, sur la page de l'offre et sur la ligne de sa
 *   date, le lendemain compris, et le nombre à livrer d'un abonné ne la compte pas, comme sa fiche ;
 * - les dates où la décaler se lisent en deux requêtes au plus, et les factures d'acompte qui la retiennent en une, quel
 *   que soit le nombre de livraisons.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026, puis l'horloge passe au samedi 19 décembre.
 *
 * Lancement : dev/test package=pass file=DeliveryClosedDate
 */
class DeliveryClosedDateTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-29';
	const DATE = '2026-12-19';
	const NEXT = '2026-12-24';

	// La clôture de l'exercice 2025 de la structure du décor
	const CLOSED = '2025-12-20';

	const LIST = [
		'name' => 'Colis des fêtes',
		'type' => Offer::DATES,
		'deliveries' => 2,
		'frequency' => NULL,
		'weekday' => NULL,
		'dates' => [self::DATE, self::NEXT],
		'price' => 20.0,
	];

	const RHYTHM = [
		'name' => 'Panier du samedi',
		'type' => Offer::DATES,
		'deliveries' => 4,
		'frequency' => Offer::W1,
		'weekday' => 6,
		'dates' => NULL,
		'price' => 30.0,
	];

	public function testLeftNeitherSoldNorDone(): void {

		[$eOffer, $eDeliveryMove, $eDeliveryCancel] = $this->subscribeLeft();
		[, $eDeliveryOpen] = $this->subscribeOpen();
		$this->closeLeft($eOffer, $eDeliveryMove);

		$rows = $this->describeRows([$eDeliveryMove, $eDeliveryCancel, $eDeliveryOpen]);

		$this->assertEquals([
			[s("À décaler, date fermée"), 'move?id='.$eDeliveryMove['id'], TRUE],
			[s("À annuler, date fermée"), 'cancel?id='.$eDeliveryCancel['id'], TRUE],
			[NULL, 'doUpdateDeliveredCollection', FALSE],
		], $rows, 'les deux restées ne se marquent pas livrées et leur case est éteinte, l\'autre se marque livrée');

		$saleMove = $this->reload($eDeliveryMove)['sale']['id'];
		$sales = $this->countSales();

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCreateSales', 'POST', $this->getInput([])));

		$this->assertEquals([\ReloadAction::class, 'Delivery::salesCreated'], $this->describeAction($action));
		$this->assertEquals($sales + 1, $this->countSales(), 'une seule vente créée');
		$this->assertTrue($this->reload($eDeliveryOpen)['sale']->notEmpty(), 'celle de la livraison d\'une date ouverte');
		$this->assertTrue($this->reload($eDeliveryCancel)['sale']->empty(), 'aucune vente pour celle à annuler');
		$this->assertEquals($saleMove, $this->reload($eDeliveryMove)['sale']['id'], 'celle à décaler garde sa vente');

		$action = $this->runDone([$eDeliveryMove['id'], $eDeliveryCancel['id'], $eDeliveryOpen['id']]);

		$this->assertEquals(1, $this->getViewData($action)->done, 'des trois cochées, une seule est marquée livrée');
		$this->assertEquals(
			[Delivery::PLANNED, Delivery::PLANNED, Delivery::DONE],
			[$this->getStatus($eDeliveryMove), $this->getStatus($eDeliveryCancel), $this->getStatus($eDeliveryOpen)],
			'les deux restées sont encore à livrer'
		);

	}

	public function testCancelFromRow(): void {

		[$eOffer, $eDeliveryMove, $eDeliveryCancel] = $this->subscribeLeft($this->getPaid(self::TODAY));
		$this->closeLeft($eOffer, $eDeliveryMove);

		[$data, $html] = $this->renderDate(self::DATE);

		$this->assertTrue($data->cDelivery[$eDeliveryMove['id']]->acceptCancel(), 'décor : le produit accepterait d\'annuler celle à décaler');
		$this->assertEquals([s("À décaler, date fermée"), 'move?id='.$eDeliveryMove['id'], TRUE], $this->describeRow($html, $eDeliveryMove), 'la ligne ne propose que de la décaler');
		$this->assertEquals([s("À annuler, date fermée"), 'cancel?id='.$eDeliveryCancel['id'], TRUE], $this->describeRow($html, $eDeliveryCancel));

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCancel', 'POST', ['id' => (string)$eDeliveryCancel['id']]));

		$this->assertEquals([\ReloadAction::class, 'Delivery::canceled'], $this->describeAction($action));
		$this->assertEquals(['customer' => $data->cDelivery[$eDeliveryCancel['id']]['pass']['customer']->getName()], new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action), 'et nomme son client');
		$this->assertEquals([Delivery::PLANNED, Delivery::CANCELED], [$this->getStatus($eDeliveryMove), $this->getStatus($eDeliveryCancel)], 'annulée depuis sa ligne, l\'autre reste');

	}

	/**
	 * Les deux abonnés réglés par la cagnotte : le produit accepterait d'annuler celle qui se décale, et sa ligne ne propose
	 * pourtant que de la décaler. Celle du résilié s'annule depuis la sienne, sans avoir.
	 */
	public function testWalletRows(): void {

		[$eOffer, $eDeliveryMove, $eDeliveryCancel] = $this->runOpen(fn() => $this->subscribeLeft(paymentMode: Offer::WALLET));
		$this->runOpen(fn() => $this->closeLeft($eOffer, $eDeliveryMove));

		[$data, $html] = $this->renderDate(self::DATE);

		$this->assertTrue($data->cDelivery[$eDeliveryMove['id']]->acceptCancel(), 'décor : en cagnotte, le produit accepterait d\'annuler celle à décaler');
		$this->assertEquals([s("À décaler, date fermée"), 'move?id='.$eDeliveryMove['id'], TRUE], $this->describeRow($html, $eDeliveryMove), 'la ligne ne propose que de la décaler');
		$this->assertFalse(str_contains($html, '/pass/delivery:cancel?id='.$eDeliveryMove['id'].'"'), 'et nulle part de l\'annuler');
		$this->assertEquals([s("À annuler, date fermée"), 'cancel?id='.$eDeliveryCancel['id'], TRUE], $this->describeRow($html, $eDeliveryCancel), 'celle du résilié s\'annule');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCancel', 'POST', ['id' => (string)$eDeliveryCancel['id']]));

		$this->assertEquals([\ReloadAction::class, 'Delivery::canceledWallet'], $this->describeAction($action), 'le message ne parle pas d\'avoir');
		$this->assertEquals([Delivery::PLANNED, Delivery::CANCELED], [$this->getStatus($eDeliveryMove), $this->getStatus($eDeliveryCancel)], 'annulée depuis sa ligne, l\'autre reste');

	}

	/**
	 * Rien le jour même ; le lendemain, tant que rien n'est livré, « En retard » se lit sur la fiche, et le titre ne le redit
	 * pas. La date fermée, il n'y reste que des livraisons à décaler ou à annuler : le titre dit « Fermée », le jour même
	 * comme le lendemain.
	 */
	public function testTitleState(): void {

		[$eOffer, $eDeliveryMove] = $this->subscribeLeft();

		$this->assertEquals([[], []], $this->getDateStates(), 'le jour de la livraison, aucun état');

		$this->setClock('2026-12-20');
		$this->assertEquals([[], [s("En retard")]], $this->getDateStates(), 'le lendemain, la fiche dit le retard, pas le titre');

		$this->setClock(self::DATE);
		$this->closeLeft($eOffer, $eDeliveryMove);
		$this->assertEquals([[s("Fermée")], []], $this->getDateStates(), 'fermée, le titre le dit');

		$this->setClock('2026-12-20');
		$this->assertEquals([[s("Fermée")], []], $this->getDateStates(), 'et la fiche ne dit pas en retard ce que la date ne livrera plus');

	}

	public function testMoveFromRow(): void {

		[$eOffer, $eDeliveryMove, $eDeliveryCancel] = $this->subscribeLeft();
		$this->closeLeft($eOffer, $eDeliveryMove);

		[, $html] = $this->renderDate(self::DATE);

		$this->assertEquals([s("À décaler, date fermée"), 'move?id='.$eDeliveryMove['id'], TRUE], $this->describeRow($html, $eDeliveryMove), 'sans facture, la ligne la décale');

		$html = $this->renderPanel('pass/delivery', 'move', ['id' => (string)$eDeliveryMove['id']]);

		$this->assertEquals(1, preg_match('/<option value="'.$eDeliveryMove['id'].'" selected="selected"/', $html), 'le panneau s\'ouvre sur cette livraison');
		$this->assertEquals([self::NEXT], $this->getMoveDates($html, $eDeliveryMove), 'et propose la seule date ouverte');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doMove', 'POST', ['id' => (string)$eDeliveryMove['id'], 'date' => self::NEXT]));

		$this->assertEquals([\ReloadAction::class, 'Delivery::moved'], $this->describeAction($action));

		[, $html] = $this->renderDate(self::DATE);

		$this->assertTrue($this->getRow($html, $eDeliveryMove) === NULL, 'décalée, elle quitte la date fermée');
		$this->assertTrue($this->getRow($html, $eDeliveryCancel) !== NULL, 'celle à annuler y reste');

		[, $html] = $this->renderDate(self::NEXT);

		$this->assertEquals([NULL, 'cancel?id='.$eDeliveryMove['id'], FALSE], $this->describeRow($html, $eDeliveryMove), 'à sa nouvelle date, à venir, son menu l\'annule sans la livrer, et sa case se coche');

	}

	/**
	 * Une date de l'offre est encore à venir le 23, aucune le 25 : la même livraison passe de « À décaler » à « À annuler ».
	 * Elle s'annule depuis la ligne et la fiche, l'abonnement facturé ou non. Un acompte facturé sans facture finale, les
	 * deux le disent sans l'ouvrir, et la ligne le garde, éteint, avec sa cause.
	 */
	public function testNoDateLeft(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST);
		$ePassInvoice = $this->subscribe($eOffer, $this->getPaid(self::TODAY), $this->createCustomer('Ana', 'Petit'));
		$ePassUnpaid = $this->subscribe($eOffer, [], $this->createCustomer('Luc', 'Morel'));
		$ePassDeposit = $this->subscribe($eOffer, ['payments' => 2] + $this->getPaid(self::TODAY), $this->createCustomer('Rose', 'Blanc'));

		$this->assertEquals([[TRUE, 0], [FALSE, 0], [FALSE, 1]], array_map(fn(Pass $ePass) => [
			\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->notEmpty(),
			\selling\Invoice::model()->whereDepositSale($ePass['sale'])->count(),
		], [$ePassInvoice, $ePassUnpaid, $ePassDeposit]), 'décor : un facturé, un sans facture, un acompte facturé sans facture finale');

		$this->setClock(self::DATE);

		$eDeliveryInvoice = $this->getDeliveryAt($ePassInvoice, self::DATE);
		$eDeliveryUnpaid = $this->getDeliveryAt($ePassUnpaid, self::DATE);
		$eDeliveryDeposit = $this->getDeliveryAt($ePassDeposit, self::DATE);

		$this->assertTrue(DeliveryLib::done($eDeliveryInvoice) and DeliveryLib::done($eDeliveryUnpaid) and DeliveryLib::done($eDeliveryDeposit), 'décor : les trois livrées');
		$this->closeDate($eOffer);

		$this->setClock('2026-12-23');

		$this->undoFromRow($eDeliveryInvoice);
		$this->undoFromRow($eDeliveryUnpaid);
		$this->undoFromRow($eDeliveryDeposit);

		$this->assertEquals([
			[s("À décaler, date fermée"), 'move?id='.$eDeliveryInvoice['id'], TRUE],
			[s("À décaler, date fermée"), 'move?id='.$eDeliveryUnpaid['id'], TRUE],
			[s("À décaler, date fermée"), 'move?id='.$eDeliveryDeposit['id'], TRUE],
		], $this->describeRows([$eDeliveryInvoice, $eDeliveryUnpaid, $eDeliveryDeposit]), 'le 23, le 24 peut les recevoir');
		$this->assertEquals([s("À décaler, date fermée"), 'move?id='.$eDeliveryInvoice['id']], $this->describeRecordRow($ePassInvoice), 'et la fiche de l\'abonnement les décale aussi');

		$this->setClock('2026-12-25');

		[, $html] = $this->renderDate(self::DATE);

		$this->assertEquals([s("À annuler, date fermée"), 'cancel?id='.$eDeliveryInvoice['id'], TRUE], $this->describeRow($html, $eDeliveryInvoice), 'le 25, celle qui a une facture s\'annule');
		$this->assertEquals([s("À annuler, date fermée"), 'cancel?id='.$eDeliveryUnpaid['id'], TRUE], $this->describeRow($html, $eDeliveryUnpaid), 'sans facture, elle s\'annule aussi');
		$this->assertEquals([s("À annuler, date fermée"), NULL, TRUE], $this->describeRow($html, $eDeliveryDeposit), 'un acompte facturé sans facture finale, la ligne le dit sans geste');
		$this->assertEquals([s("Annuler la livraison"), s("Acompte facturé")], $this->getGestureRefused($html, $eDeliveryDeposit), 'qui reste, éteint, avec sa cause');
		$this->assertEquals([
			[s("À annuler, date fermée"), 'cancel?id='.$eDeliveryInvoice['id']],
			[s("À annuler, date fermée"), 'cancel?id='.$eDeliveryUnpaid['id']],
			[s("À annuler, date fermée"), NULL],
		], array_map($this->describeRecordRow(...), [$ePassInvoice, $ePassUnpaid, $ePassDeposit]), 'chaque fiche dit et propose la même chose');
		$this->assertTrue(str_contains((string)$this->getRow($html, $eDeliveryDeposit), 'href="'.PassUi::url($ePassDeposit).'?'), 'et mène à la fiche de l\'abonnement');

	}

	/**
	 * La date est restée ouverte et son exercice est clos : « Livré », que la route refuse, n'est plus proposé sur la ligne
	 * de la page, dont l'état porte un cadenas, et ne s'ouvre pas non plus de la fiche, qui dit toujours la livraison en retard.
	 */
	public function testFrozenWithoutDone(): void {

		$this->setClock(self::TODAY);
		$ePass = $this->subscribe($this->createOffer(self::RHYTHM), ['startAt' => self::DATE]);
		$this->setClock(self::DATE);

		$eDelivery = $this->getDeliveryAt($ePass, self::DATE);

		$this->assertEquals([NULL, 'doUpdateDeliveredCollection', FALSE], $this->describeRow($this->renderDate(self::DATE)[1], $eDelivery), 'témoin : à sa date, la page la marque livrée');
		$this->assertEquals([NULL, 'doDone'], $this->describeRecordRow($ePass), 'témoin : la fiche aussi');

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::CLOSED, \financialYear\FinancialYearLib::getAll());

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $eFinancialYear->isClosed(), 'la structure '.static::STRUCTURE.' porte un exercice clos le '.self::CLOSED) === FALSE) {
			return;
		}

		// Sans DeliveryLib : la clôture est venue après la date prévue, que le produit refuse d'écrire après coup
		Delivery::model()->update($eDelivery, ['date' => self::CLOSED]);

		[, $html] = $this->renderDate(self::CLOSED);

		$this->assertEquals([NULL, NULL], array_slice($this->describeRow($html, $eDelivery), 0, 2), 'la page n\'ouvre plus le geste');
		$this->assertEquals([s("En retard"), NULL], $this->describeRecordRow($ePass), 'la fiche non plus');
		$this->assertEquals(['Confirmé', TRUE], [trim(self::readRendered($this->findRendered($html, '.pass-delivery-list .btn-badge')->innerHTML)), $this->findRendered($html, '.pass-delivery-list .btn-badge')->querySelector('.asset-icon-lock-fill') !== NULL], 'son état porte un cadenas, sans menu');

	}

	// L'exercice de la date est clos : la livraison d'un résilié y reste sans qu'aucun geste la prenne
	public function testFrozenWithoutGesture(): void {

		[$eOffer, , $eDeliveryCancel] = $this->subscribeLeft();

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::CLOSED, \financialYear\FinancialYearLib::getAll());

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $eFinancialYear->isClosed(), 'la structure '.static::STRUCTURE.' porte un exercice clos le '.self::CLOSED) === FALSE) {
			return;
		}

		// Sans DeliveryLib ni `closeDate()` : la clôture est venue après la fermeture de la date, et le produit refuse
		// d'écrire après coup dans un exercice clos comme de fermer une date passée
		Delivery::model()->update($eDeliveryCancel, ['date' => self::CLOSED]);
		Offer::model()->update($eOffer, ['closedDates' => [self::CLOSED]]);

		[, $html] = $this->renderDate(self::CLOSED);

		$this->assertEquals([s("À annuler, date fermée"), NULL, TRUE], $this->describeRow($html, $eDeliveryCancel), 'la ligne n\'ouvre pas le geste');
		$this->assertEquals([s("Annuler la livraison"), s("Exercice clos")], $this->getGestureRefused($html, $eDeliveryCancel), 'elle le garde, éteint, avec sa cause');

	}

	public function testSheetWithoutLeft(): void {

		[$eOffer, $eDeliveryMove, $eDeliveryCancel] = $this->subscribeLeft();
		$deliveriesOpen = $this->subscribeOpen();
		$idOpen = $deliveriesOpen[0]['id'];

		$data = $this->getRemoteData([]);

		$this->assertEquals($this->sortIds([$eDeliveryMove, $eDeliveryCancel, ...$deliveriesOpen]), $this->getDeliveryIds($data->ccDelivery), 'avant la fermeture, la feuille porte les quatre livraisons');
		$this->assertEquals([4.0, 8.0], $this->getTotals($data), 'et ce qu\'il faut préparer pour quatre abonnés');

		$this->closeLeft($eOffer, $eDeliveryMove);

		$data = $this->getRemoteData([]);

		$this->assertEquals($this->sortIds($deliveriesOpen), $this->getDeliveryIds($data->ccDelivery), 'la date fermée, elle ne porte que les deux de l\'offre restée ouverte');
		$this->assertEquals([2, [2.0, 4.0]], [$data->deliveries, $this->getTotals($data)], 'et ce qu\'il faut préparer pour deux');

		foreach([[$eDeliveryMove, 'à décaler'], [$eDeliveryCancel, 'à annuler']] as [$eDelivery, $case]) {

			$data = $this->getRemoteData([$eDelivery['id'], $idOpen]);
			$this->assertEquals([$idOpen], $this->getDeliveryIds($data->ccDelivery), $case.', cochée avec une autre : la feuille ne porte que l\'autre');

			$this->assertSelectionRefused($this->runPdf([$eDelivery['id']]), $case.', cochée seule : la feuille se refuse');
			$this->assertSelectionRefused($this->runRemote([$eDelivery['id']]), $case.', cochée seule : la route distante se refuse');

		}

	}

	public function testCsvWithoutLeft(): void {

		[$eOffer, $eDeliveryMove, $eDeliveryCancel] = $this->subscribeLeft();
		[$eDeliveryOpen] = $this->subscribeOpen();

		$customers = $this->getCsvCustomers([]);
		sort($customers);
		$this->assertEquals(['Aubert Zoé', 'Garnier Noé', 'Morel Luc', 'Petit Ana'], $customers, 'avant la fermeture, le fichier porte les quatre abonnés');

		$this->closeLeft($eOffer, $eDeliveryMove);

		$customers = $this->getCsvCustomers([]);
		sort($customers);
		$this->assertEquals(['Aubert Zoé', 'Garnier Noé'], $customers, 'la date fermée, il ne porte que les deux de l\'offre restée ouverte');

		foreach([[$eDeliveryMove, 'à décaler'], [$eDeliveryCancel, 'à annuler']] as [$eDelivery, $case]) {
			$this->assertEquals(['Aubert Zoé'], $this->getCsvCustomers([$eDelivery['id'], $eDeliveryOpen['id']]), $case.', cochée avec une autre : le fichier ne porte que l\'autre');
			$this->assertSelectionRefused($this->runCsv([$eDelivery['id']]), $case.', cochée seule : le fichier se refuse');
		}

	}

	public function testCreateSalesPanel(): void {

		[$eOffer, $eDeliveryMove] = $this->subscribeLeft();
		$this->subscribeOpen();
		$this->closeLeft($eOffer, $eDeliveryMove);

		$html = $this->renderPanel('pass/delivery', 'createSales', ['structure' => (string)$this->eStructure['id'], 'date' => self::DATE]);

		$this->assertEquals([
			s("Ventes déjà créées") => [['Zoé AUBERT', '']],
			s("Date fermée") => [['Luc MOREL', s("À annuler")], ['Ana PETIT', s("À décaler")]],
		], $this->getFolds($html), 'chaque livraison restée dit ce qu\'elle attend, et n\'est pas rangée avec les ventes déjà créées');

	}

	/**
	 * La page des abonnements lit une livraison à décaler et une à annuler le même jour : la ligne de la date les dit toutes
	 * les deux, et chaque abonné dit la sienne, le résilié avec ce qui est à lui rendre. Le lendemain, la date passée, sa
	 * ligne les dit encore.
	 */
	public function testConsoleSaysTheSame(): void {

		$this->setClock(self::TODAY);

		[$eOffer, $eDeliveryMove, $eDeliveryCancel] = $this->subscribeLeft();
		$this->closeLeft($eOffer, $eDeliveryMove);

		$this->assertEquals([s("À décaler, date fermée"), s("À annuler, date fermée")], array_column($this->describeRows([$eDeliveryMove, $eDeliveryCancel]), 0), 'témoin : les mots de la page de la date');

		$input = ['id' => (string)$this->eStructure['id']];

		[$data, $htmlDates] = $this->renderView('pass/index', '/ferme/{id}/abonnements', $input);

		$this->assertEquals([self::DATE => ['move' => 1, 'cancel' => 1]], $data->closedDates, 'une à décaler et une à annuler');
		$this->assertEquals(2, $data->dates[self::DATE]['closed'], 'ensemble, celles que la date compte restées');

		$date = $this->getShortDate(self::DATE);

		$move = [s("{value} à décaler", $date)];
		$cancel = [s("{value} à annuler", $date), s("{value} à rembourser", \util\TextUi::money(10.0))];

		$htmlPasses = $this->renderView('pass/index', '/ferme/{id}/abonnements', $input + ['tab' => 'passes'])[1];

		$this->assertEquals([$move, $cancel], [$this->getWaiting($htmlPasses, $eDeliveryMove['pass'], 'console'), $this->getWaiting($htmlPasses, $eDeliveryCancel['pass'], 'console')], 'la ligne de chaque abonné');

		$htmlOffer = $this->renderOfferPage($eOffer)[1];

		$this->assertEquals([$move, $cancel], [$this->getWaiting($htmlOffer, $eDeliveryMove['pass'], 'offer'), $this->getWaiting($htmlOffer, $eDeliveryCancel['pass'], 'offer')], 'et la même sur la page de l\'offre');

		$waiting = ['', '', '1 '.s("à décaler").' 1 '.s("à annuler")];
		$readDate = fn(string $html) => array_map(fn(int $cell) => $this->getListRows($html, 'pass-dates')[0][$cell] ?? NULL, [2, 3, 5]);

		$this->assertEquals($waiting, $readDate($htmlDates), 'la date dit les deux, sans rien à livrer ni montant');

		$this->setClock('2026-12-20');

		$this->assertEquals($waiting, $readDate($this->renderView('pass/index', '/ferme/{id}/abonnements', $input)[1]), 'le lendemain aussi');

	}

	/**
	 * L'abonnée a deux livraisons à faire, dont celle du 19, le résilié n'a gardé que la sienne du 19. La date fermée, l'une est
	 * à décaler et l'autre à annuler : le nombre à livrer ne les compte plus, sous « Abonnés » et sur la page de l'offre.
	 */
	public function testLeftNotCounted(): void {

		[$eOffer, $eDeliveryMove, $eDeliveryCancel] = $this->subscribeLeft();

		$read = function() use($eOffer, $eDeliveryMove, $eDeliveryCancel): array {

			$htmlPasses = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'passes'])[1];
			$htmlOffer = $this->renderOfferPage($eOffer)[1];

			return array_map(fn(Delivery $e) => [
				$this->getPlanned($htmlPasses, $e['pass'], 'console'),
				$this->getPlanned($htmlOffer, $e['pass'], 'offer'),
				$this->readRecordItem($this->renderRecordHead($e['pass'])[1], s("Livraisons")),
			], [$eDeliveryMove, $eDeliveryCancel]);

		};

		$this->assertEquals([['2', '2', '2 à livrer'], ['1', '1', '1 à livrer 1 annulée']], $read(), 'témoin : la date ouverte, tout est à livrer');

		$this->closeLeft($eOffer, $eDeliveryMove);

		$this->assertEquals([['1', '1', '1 à livrer 1 à décaler'], ['', '', '1 à annuler 1 annulée']], $read(), 'la date fermée, les deux lignes et la fiche comptent pareil');

	}

	public function testUndoOnClosedDate(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST);
		$ePassRow = $this->subscribe($eOffer, [], $this->createCustomer('Ana', 'Petit'));
		$ePassBatch = $this->subscribe($eOffer, [], $this->createCustomer('Luc', 'Morel'));
		$ePassCanceled = $this->subscribeCanceled($eOffer, $this->createCustomer('Rose', 'Blanc'));
		$deliveriesOpen = $this->subscribeOpen();

		// Sans PassLib : la résiliation et le marquage se datent de l'horloge de MySQL, la même seconde ici, et la
		// livraison n'a clos l'abonnement que si elle est marquée après la résiliation
		Pass::model()->update($ePassCanceled, ['canceledAt' => '2026-12-04 10:00:00']);

		$this->setClock(self::DATE);

		$eDeliveryRow = $this->getDeliveryAt($ePassRow, self::DATE);
		$eDeliveryBatch = $this->getDeliveryAt($ePassBatch, self::DATE);
		$eDeliveryCanceled = $this->getDeliveryAt($ePassCanceled, self::DATE);

		$deliveries = [$eDeliveryRow, $eDeliveryBatch, $eDeliveryCanceled];
		$sales = [];

		foreach($deliveries as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
			$sales[] = $this->reload($eDelivery)['sale']['id'];
		}

		$this->assertEquals(Pass::CANCELED, PassLib::getById($ePassCanceled['id'])['status'], 'décor : sa dernière livraison faite a clos l\'abonnement résilié');

		$idsBatch = [$eDeliveryBatch['id'], $eDeliveryCanceled['id']];

		$this->assertEquals([[], [], []], [$this->getUndoWarnings([$eDeliveryRow['id']]), $this->getUndoWarnings([$eDeliveryCanceled['id']]), $this->getUndoWarnings($idsBatch)], 'témoin : la date ouverte, aucun panneau n\'en parle');

		$this->closeDate($eOffer);

		$this->assertEquals([s("La livraison sera à décaler, sa date est fermée.")], $this->getUndoWarnings([$eDeliveryRow['id']]), 'le panneau d\'un abonné en cours dit que la livraison sera à décaler');
		$this->assertEquals([s("La livraison sera à annuler, sa date est fermée.")], $this->getUndoWarnings([$eDeliveryCanceled['id']]), 'celui du résilié, qu\'elle sera à annuler');
		$this->assertEquals([
			p("{value} livraison sera à décaler, sa date est fermée.", "{value} livraisons seront à décaler, leur date est fermée.", 1),
			p("{value} livraison sera à annuler, sa date est fermée.", "{value} livraisons seront à annuler, leur date est fermée.", 1),
		], $this->getUndoWarnings($idsBatch), 'celui de la barre compte les unes et les autres');

		$html = $this->renderUndoPanel($this->getPosted($idsBatch));

		$this->assertTrue(str_contains($html, p("L'abonnement résilié reprend jusqu'à sa livraison.", "Les {value} abonnements résiliés reprennent jusqu'à leur livraison.", 1)), 'il dit le seul abonnement résilié qui reprend');
		$this->assertTrue(str_contains($html, p("La vente repasse à l'état Confirmé.", "Les {value} ventes repassent à l'état Confirmé.", 2)), 'et les deux ventes');

		$this->undoFromRow($eDeliveryRow);
		$this->assertEquals(2, $this->getViewData($this->runUndo($idsBatch))->done, 'la barre remet les deux autres');

		$this->assertEquals([
			[s("À décaler, date fermée"), 'move?id='.$eDeliveryRow['id'], TRUE],
			[s("À décaler, date fermée"), 'move?id='.$eDeliveryBatch['id'], TRUE],
			[s("À annuler, date fermée"), 'cancel?id='.$eDeliveryCanceled['id'], TRUE],
		], $this->describeRows($deliveries), 'par la ligne ou par la barre, chacune dit ce qu\'elle attend');

		foreach($deliveries as $key => $eDelivery) {

			$eDelivery = $this->reload($eDelivery);

			$this->assertEquals([Delivery::PLANNED, self::DATE, $sales[$key]], [$eDelivery['status'], $eDelivery['date'], $eDelivery['sale']['id']], 'à livrer, à la même date, avec sa vente');
			$this->assertEquals(\selling\Sale::CONFIRMED, \selling\SaleLib::getById($sales[$key])['preparationStatus'], 'la vente repasse confirmée');

		}

		$this->assertEquals($this->sortIds($deliveriesOpen), $this->getDeliveryIds($this->getRemoteData([])->ccDelivery), 'aucune n\'est sur la feuille');

	}

	// Deux offres à rythme, l'une à 3 abonnés et l'autre à 12, dont toutes les livraisons du 19 sont remises à livrer
	public function testMoveDatesQueries(): void {

		$this->setClock(self::TODAY);

		$eOfferSmall = $this->createOffer(['name' => 'Petit panier'] + self::RHYTHM);
		$eOfferLarge = $this->createOffer(['name' => 'Grand panier'] + self::RHYTHM);

		$ids = [];

		for($i = 0; $i < 12; $i++) {

			$eCustomer = $this->createCustomer('Abonné', 'Numéro '.$i);

			foreach($i < 3 ? [$eOfferSmall, $eOfferLarge] : [$eOfferLarge] as $eOffer) {
				$ids[] = $this->getDeliveryAt($this->subscribe($eOffer, ['startAt' => self::DATE], $eCustomer), self::DATE)['id'];
			}

		}

		$this->setClock(self::DATE);

		$this->assertEquals(15, $this->getViewData($this->runDone($ids))->done, 'décor : les quinze livrées');
		$this->closeDate($eOfferSmall);
		$this->closeDate($eOfferLarge);
		$this->assertEquals(15, $this->getViewData($this->runUndo($ids))->done, 'décor : les quinze remises à livrer');

		$this->assertEquals([3, 3, 2], $this->countMoveDates($eOfferSmall), 'trois livraisons à décaler, les abonnements suivants et les dates prises');
		$this->assertEquals([12, 12, 2], $this->countMoveDates($eOfferLarge), 'douze livraisons à décaler, autant de requêtes');

		$canceled = 0;

		$queries = \Database::capture(function() use($ids, &$canceled) {
			$canceled = DeliveryLib::getByDate($this->eStructure, self::DATE)->find(fn(Delivery $e) => in_array($e['id'], $ids) and $e->acceptCancel())->count();
		});

		$this->assertEquals([15, 1], [$canceled, count(array_filter($queries, fn(string $query) => str_contains($query, 'depositSale')))], 'aucune n\'a d\'acompte facturé : les quinze s\'annuleraient, leurs acomptes lus une fois');

	}

	// Une liste porte ses dates, seuls les abonnements suivants se lisent. La livraison d'un résilié ne se décale pas, rien
	// à lire
	public function testMoveDatesQueriesOnList(): void {

		[$eOffer, $eDeliveryMove] = $this->subscribeLeft();

		$this->setClock(self::TODAY);
		$eOfferRhythm = $this->createOffer(self::RHYTHM);
		$this->subscribeCanceled($eOfferRhythm, $this->createCustomer('Rose', 'Blanc'));
		$this->setClock(self::DATE);

		$this->closeLeft($eOffer, $eDeliveryMove);
		$this->closeDate($eOfferRhythm);

		$this->assertEquals([2, 1, 1], $this->countMoveDates($eOffer), 'une offre à liste, dont une livraison se décale');
		$this->assertEquals([1, 0, 0], $this->countMoveDates($eOfferRhythm), 'un résilié sur une offre à rythme');

	}

	/**
	 * Deux abonnés de l'offre à liste et leur livraison du 19 : le premier, en cours et réglé selon `$input`, puis un
	 * résilié, réglé sauf en cagnotte, dont cette livraison est la dernière.
	 *
	 * @return array{0: Offer, 1: Delivery, 2: Delivery}
	 */
	private function subscribeLeft(array $input = [], string $paymentMode = Offer::SUBSCRIPTION): array {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::LIST + ['paymentMode' => $paymentMode]);
		$ePassMove = $this->subscribe($eOffer, $input, $this->createCustomer('Ana', 'Petit'));
		$ePassCancel = $this->subscribeCanceled($eOffer, $this->createCustomer('Luc', 'Morel'));

		$this->setClock(self::DATE);

		return [$eOffer, $this->getDeliveryAt($ePassMove, self::DATE), $this->getDeliveryAt($ePassCancel, self::DATE)];

	}

	// Un abonné réglé, ou que sa cagnotte réglera à chaque livraison, résilié en gardant sa livraison du 19
	private function subscribeCanceled(Offer $eOffer, \selling\Customer $eCustomer): Pass {

		$ePass = $this->subscribe($eOffer, ['startAt' => self::DATE] + ($eOffer->isWallet() ? [] : $this->getPaid(self::TODAY)), $eCustomer);

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => NULL,
			'cancelEnd' => $this->getDeliveryAt($ePass, self::DATE)['id'],
		])), 'décor : résilié après le 19');

		return $ePass;

	}

	/**
	 * Deux abonnés d'une autre offre, que la date reste ouverte à livrer : l'un avec sa vente, sa livraison ayant été faite
	 * puis remise à livrer, l'autre sans vente.
	 *
	 * @return array{0: Delivery, 1: Delivery}
	 */
	private function subscribeOpen(): array {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::RHYTHM);
		$ePassSale = $this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Zoé', 'Aubert'));
		$ePass = $this->subscribe($eOffer, ['startAt' => self::DATE], $this->createCustomer('Noé', 'Garnier'));

		$this->setClock(self::DATE);

		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePassSale, self::DATE)), 'décor : livrée');
		$this->undoFromRow($this->getDeliveryAt($ePassSale, self::DATE));

		return [$this->getDeliveryAt($ePassSale, self::DATE), $this->getDeliveryAt($ePass, self::DATE)];

	}

	// Livrée, la livraison échappe à la fermeture de la date, puis revient à livrer sur la date fermée
	private function closeLeft(Offer $eOffer, Delivery $eDelivery): void {

		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
		$this->closeDate($eOffer);
		$this->undoFromRow($eDelivery);

	}

	private function closeDate(Offer $eOffer): void {

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => self::DATE,
		]));

		$this->assertEquals([\ReloadAction::class, 'Delivery::dateClosed'], $this->describeAction($action), 'décor : la date fermée');

	}

	private function undoFromRow(Delivery $eDelivery): void {

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUndo', 'POST', ['id' => (string)$eDelivery['id']]));

		$this->assertEquals([\ViewAction::class], $this->describeAction($action), 'remise à livrer');

	}

	/**
	 * Ce que dit la ligne d'une livraison : ce qu'attend une livraison restée, le geste que son bouton porte, avec la
	 * livraison qu'il vise, et si sa case est éteinte.
	 *
	 * @return array{0: ?string, 1: ?string, 2: bool}
	 */
	private function describeRow(string $html, Delivery $eDelivery): array {

		$row = $this->getRow($html, $eDelivery);

		$this->assertDecorPresent($row !== NULL, 'la livraison '.$eDelivery['id'].' est sur la page');

		preg_match('/"\/pass\/delivery:((?:doUpdateDeliveredCollection|undoCollection|move|cancel)(?:\?id=\d+)?)"/', (string)$row, $gesture);

		return [
			array_find([s("À décaler, date fermée"), s("À annuler, date fermée")], fn(string $state) => str_contains((string)$row, '>'.$state.'<')),
			$gesture[1] ?? NULL,
			$this->isCheckboxDisabled((string)$row),
		];

	}

	/**
	 * Ce que la fiche dit de la première livraison de l'abonnement, à la suite de sa date, et le geste de sa ligne.
	 *
	 * @return array{0: ?string, 1: ?string}
	 */
	private function describeRecordRow(Pass $ePass): array {

		$row = $this->getRecordRows($this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1], 'deliveries')[0] ?? '';

		$this->assertDecorPresent($row !== '', 'une livraison sur la fiche de l\'abonnement');

		preg_match('/<span class="badge badge-warning [^"]*">([^<]*)<\/span>/', $row, $state);
		preg_match('/"\/pass\/delivery:((?:doDone|undo|move|cancel)(?:\?id=\d+)?)"/', $row, $gesture);

		return [$state[1] ?? NULL, $gesture[1] ?? NULL];

	}

	private function describeRows(array $deliveries): array {

		[, $html] = $this->renderDate(self::DATE);

		return array_map(fn(Delivery $e) => $this->describeRow($html, $e), $deliveries);

	}

	// Ce que la ligne d'un abonné attend, dans une liste d'où sa fiche s'ouvre avec `$origin`
	private function getWaiting(string $html, Pass $ePass, string $origin): array {

		$row = $this->findRendered($html, '.util-table-row:has(a[href="'.PassUi::url($ePass).'?origin='.$origin.'"])');

		return array_map(self::readElement(...), iterator_to_array($row->querySelectorAll('.badge-warning'), FALSE));

	}

	// Le nombre à livrer sur la ligne d'un abonné, dans une liste d'où sa fiche s'ouvre avec `$origin`
	private function getPlanned(string $html, Pass $ePass, string $origin): string {
		return self::readElement(iterator_to_array($this->findRendered($html, '.util-table-row:has(a[href="'.PassUi::url($ePass).'?origin='.$origin.'"])')->children, FALSE)[1]);
	}

	/**
	 * Le geste éteint d'une ligne et la cause écrite au-dessus, NULL quand la ligne n'en a pas.
	 *
	 * @return ?array{0: string, 1: string}
	 */
	private function getGestureRefused(string $html, Delivery $eDelivery): ?array {

		if(preg_match('/>([^<>]+)<\/div><a class="[^"]* disabled">([^<]*)<\/a>/', (string)$this->getRow($html, $eDelivery), $refused) !== 1) {
			return NULL;
		}

		return [$refused[2], $refused[1]];

	}

	/**
	 * Les états de la date, dans son titre puis dans les rangées de sa fiche.
	 *
	 * @return array{0: list<string>, 1: list<string>}
	 */
	private function getDateStates(): array {

		[, $html, $title] = $this->renderDate(self::DATE);

		return array_map(
			fn(string $rendered) => array_values(array_filter([s("En retard"), s("Fermée")], fn(string $state) => str_contains($rendered, '>'.$state.'<'))),
			[$title, implode('', $this->getRecordItems($html))]
		);

	}

	// Ce que « Remettre à livrer » dit d'une date fermée, dans le panneau d'une livraison ou dans celui de la barre
	private function getUndoWarnings(array $ids): array {

		$html = (count($ids) === 1) ?
			$this->renderPanel('pass/delivery', 'undo', ['id' => (string)$ids[0]]) :
			$this->renderUndoPanel($this->getPosted($ids));

		return array_values(array_filter([
			s("La livraison sera à décaler, sa date est fermée."),
			s("La livraison sera à annuler, sa date est fermée."),
			p("{value} livraison sera à décaler, sa date est fermée.", "{value} livraisons seront à décaler, leur date est fermée.", 1),
			p("{value} livraison sera à annuler, sa date est fermée.", "{value} livraisons seront à annuler, leur date est fermée.", 1),
		], fn(string $warning) => str_contains($html, $warning)));

	}

	// Les dates que le panneau « Décaler une livraison » propose pour cette livraison
	private function getMoveDates(string $html, Delivery $eDelivery): array {

		preg_match('/<div data-delivery="'.$eDelivery['id'].'">(.*?)<\/div>/s', $html, $select);
		preg_match_all('/<option value="(\d{4}-\d{2}-\d{2})"/', $select[1] ?? '', $dates);

		return $dates[1];

	}

	/**
	 * Les replis du panneau « Créer les ventes », par leur titre : le client de chaque ligne et ce que sa livraison attend.
	 *
	 * @return array<string, list<array{0: string, 1: string}>>
	 */
	private function getFolds(string $html): array {

		$folds = [];

		foreach(array_slice(explode('<a class="util-table-group-toggle">', $html), 1) as $fold) {

			preg_match_all('/<div class="util-table-row util-table-group-sub hide"><div>([^<]*)<\/div><div>([^<]*)<\/div>/', $fold, $rows, PREG_SET_ORDER);

			$folds[substr($fold, 0, strpos($fold, '<'))] = array_map(fn(array $row) => [$row[1], $row[2]], $rows);

		}

		return $folds;

	}

	// Les livraisons de l'offre à la date, celles qui ont une date où passer, et les requêtes que cette lecture coute
	private function countMoveDates(Offer $eOffer): array {

		$cDelivery = DeliveryLib::getByDate($this->eStructure, self::DATE)->find(fn(Delivery $e) => $e['pass']['offer']->is($eOffer));
		$queries = $this->countQueries(fn() => DeliveryLib::fillMoveDates($cDelivery));

		return [$cDelivery->count(), $cDelivery->find(fn(Delivery $e) => $e['moveDates'] !== [])->count(), $queries];

	}

	// Les quantités à préparer, de la plus petite à la plus grande
	private function getTotals(\stdClass $data): array {

		$totals = array_column($data->products, 'total');
		sort($totals);

		return $totals;

	}

	private function sortIds(array $deliveries): array {

		$ids = array_map(fn(Delivery $e) => $e['id'], $deliveries);
		sort($ids);

		return $ids;

	}

	private function countSales(): int {

		return \selling\Sale::model()
			->whereStructure($this->eStructure)
			->count();

	}

	private function reload(Delivery $eDelivery): Delivery {
		return DeliveryLib::getById($eDelivery['id']);
	}

}
?>

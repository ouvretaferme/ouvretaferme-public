<?php
namespace pass;

/**
 * « Modifier l'offre » et « Archiver » (lot S2-9e), par les routes que le navigateur appelle :
 *
 * - les livraisons (forme, nombre, rythme, dates) changent tant qu'aucun abonnement de l'offre n'a été souscrit,
 *   résilié compris, et un envoi forgé ne les change plus ensuite ;
 * - renommer l'offre renomme son produit d'abonnement, et les ventes et avoirs déjà émis gardent leur nom ;
 * - les bornes de la première livraison se lisent avec les mêmes mots avant et après le premier abonné, et la fiche de
 *   l'offre dit le choix qu'elles laissent ;
 * - une offre archivée ne se renouvelle pas, se réactive tant qu'un abonné peut y démarrer, et reste parmi les
 *   offres en cours tant qu'elle a des abonnés ; une date fermée garde sa ligne pour une livraison à annuler.
 *
 * L'horloge est le dimanche 29 novembre 2026.
 *
 * Lancement : dev/test package=pass file=OfferUpdate
 */
class OfferUpdateTest extends PassFixtureTest {

	const TODAY = '2026-11-29';

	// Ordre des verrous : la création du client avant celle de l'offre, sans quoi deux tests s'interbloquent
	public function setUp(): void {

		parent::setUp();
		$this->getCustomer();

	}

	public function testDeliveriesWithoutPass(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();

		$this->assertEquals(['name', 'description', 'type', 'deliveries', 'frequency', 'weekday', 'dates', 'startsStartAt', 'startsEndAt', 'startsDelay', 'price', 'paymentMode', 'payments', 'shops'], $this->getPanelProperties($eOffer), 'le panneau ouvre les livraisons et le mode de règlement');

		$action = $this->postUpdate($eOffer, [
			'name' => 'Panier renommé',
			'type' => Offer::DATES,
			'deliveries' => '2',
			'frequency' => '',
			'dates' => ['2026-12-10', '2026-12-24'],
			'price' => '18.50',
		], [$this->getProduct()['id'] => '3']);

		$this->assertTrue($action instanceof \ReloadAction, get_class($action));

		$eOffer = $this->loadOffer($eOffer);

		$this->assertEquals(['Panier renommé', 2, NULL, NULL, ['2026-12-10', '2026-12-24'], 18.5], [$eOffer['name'], $eOffer['deliveries'], $eOffer['frequency'], $eOffer['weekday'], $eOffer['dates'], $eOffer['price']], 'sans abonnement, les livraisons changent avec le reste');
		$this->assertEquals([$this->getProduct()['id'] => 3.0], $this->getContent($eOffer), 'le contenu est remplacé');
		$this->assertEquals('Panier renommé', \product\ProductLib::getById($eOffer['product']['id'])['name'], 'le produit d\'abonnement est renommé');

	}

	// Les dates fermées qui ne sont plus des dates de livraison partent avec l'ancienne forme
	public function testClosedDatesKept(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();

		// Écrit sans DeliveryLib::closeDate() : l'offre n'a aucun abonné à reporter
		Offer::model()->update($eOffer, ['closedDates' => ['2026-12-10', '2026-12-24']]);

		$this->assertTrue($this->postUpdate($eOffer, [
			'name' => 'Panier du décor',
			'type' => Offer::DATES,
			'deliveries' => '2',
			'frequency' => '',
			'dates' => ['2026-12-17', '2026-12-24'],
			'price' => '30',
		]) instanceof \ReloadAction);

		$this->assertEquals(['2026-12-24'], $this->loadOffer($eOffer)['closedDates'], 'la liste garde la date fermée qu\'elle livre encore');

		$this->assertTrue($this->postUpdate($eOffer, ['name' => 'Panier du décor', 'type' => Offer::COUNT, 'deliveries' => '3', 'frequency' => '', 'price' => '30']) instanceof \ReloadAction);

		$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates'], 'un nombre de livraisons n\'a pas de date fermée');

	}

	// Un produit du contenu sorti du catalogue reste dans l'offre qui le contient, sans entrer dans une autre
	public function testContentProductRetired(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();
		$this->subscribe($eOffer);
		$eOfferOther = $this->createOffer(['name' => 'Panier sans ce produit'], [$this->getProductContent()['id'] => 1]);
		$this->subscribe($eOfferOther);

		$eProductRetired = $this->getProduct();

		// Écrit sans ProductLib : seul compte que le produit ne se vend plus aux particuliers
		\product\Product::model()->update($eProductRetired, ['privatePrice' => NULL]);

		// Le panneau rendu comme la vue le rend : un prix particulier vide ne l'empêche pas de s'ouvrir
		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/offer', 'update', 'GET', ['id' => (string)$eOffer['id']])));
		$this->assertTrue(new OfferUi()->update($data->e, $data->cProduct, $data->products, $data->period) instanceof \Panel, 'le panneau s\'ouvre');

		$this->assertTrue($this->postUpdate($eOffer, ['name' => 'Panier renommé', 'price' => '30']) instanceof \ReloadAction, 'l\'offre qui le contient s\'enregistre');
		$this->assertEquals('Panier renommé', $this->loadOffer($eOffer)['name']);

		$action = $this->postUpdate($eOfferOther, ['name' => 'Panier sans ce produit', 'price' => '30'], [$eProductRetired['id'] => '1']);
		$this->assertTrue($action instanceof \FailAction, get_class($action));
		$this->assertTrue($action->getFailWatch()->has('OfferProduct::product.owned'), 'il n\'entre pas dans une autre offre');

	}

	// Souscrit avant que le producteur le décoche, un produit du contenu sans prix particulier est figé à zéro
	public function testSubscribeContentProductWithoutPrice(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();
		$eProductRetired = $this->getProduct();

		// Écrit sans ProductLib : seul compte que le produit ne se vend plus aux particuliers
		\product\Product::model()->update($eProductRetired, ['privatePrice' => NULL]);

		// L'offre relue en base, comme la route de souscription la lit
		$ePass = $this->subscribe($this->loadOffer($eOffer));

		$unitPrices = [];

		foreach(PassLib::getProducts($ePass) as $ePassProduct) {
			$unitPrices[$ePassProduct['product']['id']] = $ePassProduct['unitPrice'];
		}

		$this->assertEquals([$eProductRetired['id'] => 0.0, $this->getProductContent()['id'] => 4.0], $unitPrices, 'le produit sans prix est figé à zéro');
		$this->assertEquals([0.0, 30.0], PassLib::getTotals($ePass, PassLib::getProducts($ePass)), 'il ne prend aucune part du prix');

	}

	/**
	 * La recherche du contenu du panneau se garde comme son enregistrement : la structure du décor, sans la
	 * fonctionnalité Abonnements, ne crée plus d'offre et modifie encore la sienne.
	 */
	public function testContentSearchFromPanel(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();
		$eProduct = $this->getProductContent();

		if($this->assertDecorPresent($this->eStructure->acceptContracts() === FALSE, 'une structure du décor sans la fonctionnalité Abonnements') === FALSE) {
			return;
		}

		$input = ['structure' => (string)$this->eStructure['id'], 'id' => (string)$eOffer['id']];

		$action = $this->runOpen(fn() => $this->runPage('pass/offer', 'addProduct', 'POST', $input + ['product' => (string)$eProduct['id']]));
		$this->assertTrue($action instanceof \ViewAction, 'le panneau ajoute un produit : '.get_class($action));
		$this->assertTrue($this->getViewData($action)->eProduct->is($eProduct));

		// Par son numéro : l'index plein texte ne voit pas un produit créé dans la transaction du test
		$action = $this->runOpen(fn() => $this->runPage('pass/offer', 'queryProduct', 'POST', $input + ['query' => '#'.$eProduct['id']]));
		$this->assertTrue($action instanceof \ViewAction, 'le panneau cherche un produit : '.get_class($action));
		$this->assertEquals([$eProduct['id']], $this->getViewData($action)->cProduct->getIds());

		// Témoins : le tunnel, sans offre, se garde comme la création ; une offre archivée ne se modifie pas
		$action = $this->runOpen(fn() => $this->runPage('pass/offer', 'addProduct', 'POST', ['structure' => (string)$this->eStructure['id'], 'product' => (string)$eProduct['id']]));
		$this->assertFalse($action instanceof \ViewAction, 'le tunnel reste fermé : '.get_class($action));

		$this->assertTrue($this->postStatus($eOffer, Offer::ARCHIVED) instanceof \RedirectAction);
		$action = $this->runOpen(fn() => $this->runPage('pass/offer', 'addProduct', 'POST', $input + ['product' => (string)$eProduct['id']]));
		$this->assertFalse($action instanceof \ViewAction, 'une offre archivée reste fermée : '.get_class($action));

	}

	public function testDeliveriesFrozenWithPass(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();
		$this->subscribe($eOffer);

		$this->assertDeliveriesFrozen($eOffer, 'un abonné en cours');

	}

	// Une fois souscrite, l'offre garde ses livraisons, et la première livraison qu'on y règle est celle des abonnés à venir
	public function testStartsNamedWithPass(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();

		$isNamed = fn() => str_contains($this->renderPanel('pass/offer', 'update', ['id' => (string)$eOffer['id']]), s("Première livraison des prochains abonnés"));

		$this->assertFalse($isNamed(), 'témoin : sans abonné, « Première livraison »');

		$this->subscribe($eOffer);

		$this->assertTrue($isNamed(), 'le premier abonné souscrit, le champ nomme les prochains');

	}

	public function testStartsFieldsNamed(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['startsStartAt' => '2026-12-28', 'startsDelay' => 3]);

		$expected = [
			'Au choix à partir du' => ['startsStartAt', '2026-12-28', ''],
			'Jusqu\'au' => ['startsEndAt', '', ''],
			'Délai minimum après la souscription' => ['startsDelay', '3', 'jours'],
		];

		$read = fn() => $this->getStartsFields($this->renderPanel('pass/offer', 'update', ['id' => (string)$eOffer['id']]));

		$this->assertEquals($expected, $read(), 'sans abonné, la fin restée vide');

		$this->subscribe($eOffer);

		$this->assertEquals($expected, $read(), 'le premier abonné souscrit, les mêmes champs');

	}

	// La fiche de l'offre répond au formulaire : une date à choisir entre deux, et non une période où livrer
	public function testStartsShownInRecord(): void {

		$this->setClock(self::TODAY);

		$cases = [
			['Entre le 28 décembre et le 31 janvier 2027', ['startsStartAt' => '2026-12-28', 'startsEndAt' => '2027-01-31']],
			['À partir du 28 décembre', ['startsStartAt' => '2026-12-28']],
			['Jusqu\'au 31 janvier 2027', ['startsEndAt' => '2027-01-31']],
			[NULL, ['startsDelay' => 3]],
		];

		$offers = array_map(fn(array $case) => $this->createOffer($case[1]), $cases);

		foreach($cases as $position => [$expected, $input]) {

			$items = $this->getRecordItems($this->renderOfferPage($offers[$position])[1]);

			$this->assertTrue(isset($items['Livraisons']), 'témoin : la fiche de l\'offre se lit');
			$this->assertEquals(
				($expected === NULL) ? NULL : 'Première livraison '.$expected,
				isset($items['Première livraison']) ? $this->getText($items['Première livraison']) : NULL,
				json_encode($input)
			);

		}

	}

	// Le mode de règlement se fige au premier abonné, comme les livraisons : un envoi forgé ne le change pas
	public function testPaymentModeFrozenWithPass(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();

		// Sans abonné, le panneau poste aussi les livraisons de l'offre
		$input = ['name' => 'Panier du décor', 'type' => Offer::DATES, 'deliveries' => '6', 'frequency' => Offer::W1, 'weekday' => '2', 'price' => '30'];

		$this->assertTrue($this->postUpdate($eOffer, $input + ['paymentMode' => Offer::WALLET]) instanceof \ReloadAction);
		$this->assertEquals(Offer::WALLET, $this->loadOffer($eOffer)['paymentMode'], 'sans abonné, le mode change');

		$this->assertTrue($this->postUpdate($eOffer, $input + ['paymentMode' => Offer::SUBSCRIPTION]) instanceof \ReloadAction);

		$this->subscribe($this->loadOffer($eOffer));

		$this->assertFalse(in_array('paymentMode', $this->getPanelProperties($eOffer), TRUE), 'le panneau ferme le mode');

		$this->assertTrue($this->postUpdate($eOffer, ['name' => 'Panier renommé', 'price' => '30', 'paymentMode' => Offer::WALLET]) instanceof \ReloadAction);

		$eOffer = $this->loadOffer($eOffer);

		$this->assertEquals(Offer::SUBSCRIPTION, $eOffer['paymentMode'], 'le mode reste celui de la souscription');
		$this->assertEquals('Panier renommé', $eOffer['name'], 'témoin : le reste s\'enregistre');

	}

	public function testDeliveriesFrozenWithCanceledPassOnly(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();
		$ePass = $this->subscribe($eOffer);

		// Écrit sans PassLib::cancel() : seul compte qu'un abonnement résilié reste un abonnement souscrit
		Pass::model()->update($ePass, ['status' => Pass::CANCELED, 'canceledAt' => \Clock::datetime()]);

		$this->assertDeliveriesFrozen($eOffer, 'un abonnement résilié seul');

	}

	// La souscription et l'avoir copient le nom du produit sur leurs lignes : renommer l'offre ne les touche pas
	public function testNameFrozenOnIssuedSales(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]);
		$ePass = $this->subscribe($eOffer, ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePass, 3)));
		$eSaleCredit = \selling\SaleLib::getById($this->getDelivery($ePass, 3)['creditNote']['id']);

		$this->assertTrue($this->postUpdate($eOffer, ['name' => 'Carnet renommé', 'price' => '30']) instanceof \ReloadAction);

		$this->assertEquals('Carnet renommé', \product\ProductLib::getById($eOffer['product']['id'])['name'], 'le produit est renommé');
		$this->assertEquals(['Panier du décor'], array_values(array_unique($this->getItems($ePass['sale'])->getColumn('name'))), 'la souscription garde son nom');
		$this->assertEquals(['Panier du décor'], array_values(array_unique($this->getItems($eSaleCredit)->getColumn('name'))), 'l\'avoir émis garde son nom');
		$this->assertTrue(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->notEmpty(), 'la souscription est facturée');

		// Témoin : un avoir émis après le renommage prend le nom nouveau
		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePass, 4)));
		$eSaleCreditAfter = \selling\SaleLib::getById($this->getDelivery($ePass, 4)['creditNote']['id']);
		$this->assertEquals(['Carnet renommé'], array_values(array_unique($this->getItems($eSaleCreditAfter)->getColumn('name'))));

	}

	public function testArchiveAndReactivate(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();
		$this->subscribe($eOffer);

		// « Archiver » part du panneau de modification, que l'offre archivée ferme : le recharger redemanderait une page refusée
		$this->assertEquals(
			[\RedirectAction::class, OfferUi::url($eOffer).'?success=pass\Offer::archived'],
			array_slice($this->describeAction($this->postStatus($eOffer, Offer::ARCHIVED)), 0, 2),
			'archivée, l\'offre mène à sa page'
		);
		$this->assertEquals(Offer::ARCHIVED, $this->loadOffer($eOffer)['status']);

		$this->assertTrue($this->postUpdate($eOffer, ['name' => 'Archivée modifiée', 'price' => '30']) instanceof \ReloadAction === FALSE, '« Modifier » est fermé sur une offre archivée');
		$this->assertEquals('Panier du décor', $this->loadOffer($eOffer)['name']);

		$this->assertEquals(
			[\RedirectAction::class, OfferUi::url($eOffer).'?success=pass\Offer::reactivated'],
			array_slice($this->describeAction($this->postStatus($eOffer, Offer::ACTIVE)), 0, 2),
			'réactivée, l\'offre mène à sa page'
		);
		$this->assertEquals(Offer::ACTIVE, $this->loadOffer($eOffer)['status']);

	}

	/** Une offre archivée le dit sur sa page, et sa place dans l'onglet « Offres » dépend de ses abonnés en cours. */
	public function testStatusShown(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();

		$eOfferPass = $this->createOffer(['name' => 'Panier avec abonné']);
		$this->subscribe($eOfferPass);
		$eOfferEmpty = $this->createOffer(['name' => 'Panier sans abonné']);

		// Le contexte et les gestes de la page de l'offre, puis son nom, ses ventes et son glissé dans la liste des offres en
		// cours, et si elle est dans le pli
		$read = function(Offer $eOffer): array {

			[, $html, $template] = $this->renderOfferPage($eOffer);

			$context = self::parseRendered($template->mainTitle)->querySelector('.util-page-header-context');
			$htmlOffers = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'offers'])[1];
			$deck = self::parseRendered($htmlOffers)->querySelector('.util-deck');
			$rows = array_filter($this->getPhoneRows($htmlOffers, 'pass-offers-list'), fn(array $row) => str_starts_with($row[0][0], $eOffer['name']));

			return [
				($context === NULL) ? '' : self::readElement($context),
				array_map(self::readElement(...), iterator_to_array($this->findRendered($html, '.util-discs')->querySelectorAll('.util-disc-link'), FALSE)),
				array_values(array_map(fn(array $row) => [$row[0][0], array_last($row[0]), $row[2]], $rows)),
				($deck !== NULL and str_contains($deck->innerHTML, 'href="'.OfferUi::url($eOffer).'"')),
			];

		};

		$subscribe = [s("Ajouter un abonné")];
		$gestures = [...$subscribe, s("Partager le lien d'abonnement"), s("Fermer une date"), 'Plus d\'actions'];
		$archived = [s("Réactiver")];
		$open = 'Ventes '.s("Ouvertes");

		$this->assertEquals(['', $gestures, [['Panier avec abonné', $open, $subscribe]], FALSE], $read($eOfferPass), 'témoin : active, elle est en vente, et un abonné s\'ajoute au glissé');

		foreach([$eOfferPass, $eOfferEmpty] as $eOffer) {
			$this->assertTrue($this->postStatus($eOffer, Offer::ARCHIVED) instanceof \RedirectAction, 'décor : archivée');
		}

		$state = s("Archivée");

		$this->assertEquals([$state, $archived, [['Panier avec abonné', $state, $archived]], FALSE], $read($eOfferPass), 'l\'archivée qui a un abonné reste parmi les offres en cours, et se réactive au glissé');
		$this->assertEquals([$state, $archived, [], TRUE], $read($eOfferEmpty), 'l\'archivée sans abonné est dans le pli, où son nom mène à sa page');

		$this->assertTrue($this->postStatus($eOfferEmpty, Offer::ACTIVE) instanceof \RedirectAction, 'décor : réactivée');

		$this->assertEquals(['', $gestures, [['Panier sans abonné', $open, $subscribe]], FALSE], $read($eOfferEmpty), 'réactivée, elle revient parmi les offres en cours');

	}

	public function testReactivateRefused(): void {

		$this->setClock(self::TODAY);

		$eOfferList = $this->createOffer(['deliveries' => 2, 'frequency' => '', 'weekday' => NULL, 'dates' => ['2026-12-01', '2026-12-08']]);
		$eOfferRhythm = $this->createOffer(['startsEndAt' => '2026-12-08']);
		$eOfferCount = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 3]);

		foreach([$eOfferList, $eOfferRhythm, $eOfferCount] as $eOffer) {
			$this->assertTrue($this->postStatus($eOffer, Offer::ARCHIVED) instanceof \RedirectAction);
		}

		$this->setClock('2026-12-09');

		foreach(['liste aux dates passées' => $eOfferList, 'rythme à la période close' => $eOfferRhythm] as $label => $eOffer) {

			$this->assertFalse($this->loadOffer($eOffer)->acceptReactivate(), $label);

			$action = $this->postStatus($eOffer, Offer::ACTIVE);

			$this->assertTrue($action instanceof \FailAction, $label.' : '.get_class($action));
			$this->assertTrue($action->getFailWatch()->has('Offer::status.reactivate'), $label);
			$this->assertEquals(Offer::ARCHIVED, $this->loadOffer($eOffer)['status'], $label.' : rien n\'est écrit');

		}

		$this->assertTrue($this->postStatus($eOfferCount, Offer::ACTIVE) instanceof \RedirectAction, 'témoin : un nombre de livraisons se réactive toujours');

	}

	// Une offre archivée ne se renouvelle pas, par l'archivage de la route
	public function testArchivedNotRenewed(): void {

		$this->setClock(self::TODAY);

		// La fonctionnalité Abonnements, que `acceptSubscribe()` exige
		$this->setContracts();

		$eOffer = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 1]);
		$ePass = $this->subscribe($eOffer, ['startAt' => NULL]);

		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePass, 1)), 'le carnet est livré');
		$this->assertTrue($this->getRenewable($ePass)->acceptRenew(), 'témoin : le carnet terminé se renouvelle');

		$this->assertTrue($this->postStatus($eOffer, Offer::ARCHIVED) instanceof \RedirectAction);
		$this->assertFalse($this->getRenewable($ePass)->acceptRenew(), 'archivée, l\'offre ne se renouvelle pas');

	}

	/**
	 * L'onglet « Offres » garde sous les actives une offre archivée qui a des abonnés en cours, et range les autres dans le
	 * pli. Une date que l'archivée a fermée garde sa ligne, pour la seule livraison restée dessus, à annuler ; une autre à
	 * faire ce jour-là s'y compterait à part (`DeliveryDate::testNextDateWithClosedOffer()`).
	 */
	public function testConsoleArchived(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();
		$ePass = $this->subscribe($eOffer);
		$eOfferEmpty = $this->createOffer(['name' => 'Panier sans abonné']);

		$date = $this->getDelivery($ePass, 2)['date'];

		// Écrit sans DeliveryLib::closeDate(), qui reporterait la livraison : la date fermée garde la sienne, comme
		// celle d'un abonnement résilié qui y reste
		Offer::model()->update($eOffer, ['closedDates' => [$date]]);

		$this->assertEquals(['open' => 1, 'done' => 0, 'closed' => 0], DeliveryLib::getNextDates($this->eStructure, new \Collection())[$date] ?? [], 'témoin : la livraison reste sur la date fermée, à faire sans l\'offre');

		$this->assertTrue($this->postStatus($eOffer, Offer::ARCHIVED) instanceof \RedirectAction);
		$this->assertTrue($this->postStatus($eOfferEmpty, Offer::ARCHIVED) instanceof \RedirectAction);

		$data = $this->getConsoleData(['tab' => 'offers']);

		$this->assertTrue($data->cOffer->offsetExists($eOffer['id']), 'l\'archivée qui a un abonné en cours reste dans la console');
		$this->assertTrue($data->ccPass[$eOffer['id']]->offsetExists($ePass['id']), 'avec son abonné');
		$this->assertFalse($data->cOffer->offsetExists($eOfferEmpty['id']));
		$this->assertTrue($data->cOfferArchived->offsetExists($eOfferEmpty['id']), 'l\'archivée sans abonné va dans le pli');
		$this->assertFalse($data->cOfferArchived->offsetExists($eOffer['id']));

		$data = $this->getConsoleData(['tab' => 'deliveries']);

		$this->assertEquals(['open' => 0, 'done' => 0, 'closed' => 1], $data->dates[$date] ?? [], 'la date fermée d\'une offre archivée garde sa ligne, pour la livraison à annuler');
		$this->assertEquals(['open' => 1, 'done' => 0, 'closed' => 0], $data->dates[$this->getDelivery($ePass, 3)['date']] ?? [], 'témoin : elle compte les autres livraisons de l\'archivée');

	}

	// Un abonnement souscrit fige les livraisons : un envoi forgé change le nom, le prix et le contenu, rien d'autre
	private function assertDeliveriesFrozen(Offer $eOffer, string $label): void {

		$this->assertEquals(['name', 'description', 'startsStartAt', 'startsEndAt', 'startsDelay', 'price', 'payments', 'shops'], $this->getPanelProperties($eOffer), $label.' : le panneau ferme les livraisons');

		$action = $this->postUpdate($eOffer, [
			'name' => 'Panier renommé',
			'type' => Offer::COUNT,
			'deliveries' => '12',
			'frequency' => Offer::W2,
			'weekday' => '5',
			'price' => '45',
		], [$this->getProduct()['id'] => '2']);

		$this->assertTrue($action instanceof \ReloadAction, $label.' : '.get_class($action));

		$eOffer = $this->loadOffer($eOffer);

		$this->assertEquals([Offer::DATES, 6, Offer::W1, 2], [$eOffer['type'], $eOffer['deliveries'], $eOffer['frequency'], $eOffer['weekday']], $label.' : les livraisons ne changent pas');
		$this->assertEquals(['Panier renommé', 45.0], [$eOffer['name'], $eOffer['price']], $label.' : le nom et le prix changent');
		$this->assertEquals([$this->getProduct()['id'] => 2.0], $this->getContent($eOffer), $label.' : le contenu change');

	}

	/**
	 * Un client souscrit pendant que le panneau est ouvert : la page a lu l'offre sans abonné, et l'écriture, qui relit
	 * l'existence d'un abonnement sous le verrou de la souscription, refuse de changer les livraisons.
	 */
	public function testSubscribedMeanwhileKeepsDeliveries(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer();

		$eOfferRead = $this->loadOffer($eOffer);
		OfferLib::fillPasses($eOfferRead);

		$this->assertFalse($eOfferRead['subscribed'], 'la page lit l\'offre sans abonné');

		$deliveries = $eOfferRead['deliveries'];

		$this->subscribe($eOffer);

		$eOfferRead['deliveries'] = $deliveries + 1;

		$fw = new \FailWatch();

		OfferLib::update($eOfferRead, ['deliveries']);

		$this->assertTrue($fw->has('Offer::subscribed'), 'la modification des livraisons est refusée');
		$this->assertEquals($deliveries, $this->loadOffer($eOffer)['deliveries'], 'les livraisons restent celles de la souscription');

	}

	/**
	 * `offer:doUpdate` comme le panneau le poste : le nom, le démarrage vide, le prix, le mode de règlement à la
	 * souscription que les tuiles cochent par défaut, et le contenu, celui de l'offre quand `$numbers` est vide.
	 */
	private function postUpdate(Offer $eOffer, array $input, array $numbers = []): \Action {

		if($numbers === []) {
			foreach($this->loadOffer($eOffer)['cOfferProduct'] as $eOfferProduct) {
				$numbers[$eOfferProduct['product']['id']] = (string)$eOfferProduct['number'];
			}
		}

		return $this->runOpen(fn() => $this->runPage('pass/offer', 'doUpdate', 'POST', [
			'id' => (string)$eOffer['id'],
			'startsStartAt' => '',
			'startsEndAt' => '',
			'startsDelay' => '',
			'products' => array_map(strval(...), array_keys($numbers)),
			'number' => $numbers,
		] + $input + [
			'paymentMode' => Offer::SUBSCRIPTION,
		]));

	}

	// Les propriétés que le panneau « Modifier l'offre » rend, telles que le cadriciel les a construites
	private function getPanelProperties(Offer $eOffer): array {
		return $this->getViewData($this->runOpen(fn() => $this->runPage('pass/offer', 'update', 'GET', ['id' => (string)$eOffer['id']])))->properties;
	}

	private function postStatus(Offer $eOffer, string $status): \Action {

		return $this->runOpen(fn() => $this->runPage('pass/offer', 'doUpdateStatus', 'POST', [
			'id' => (string)$eOffer['id'],
			'status' => $status,
		]));

	}

	private function getContent(Offer $eOffer): array {

		$content = [];

		foreach($eOffer['cOfferProduct'] as $eOfferProduct) {
			$content[$eOfferProduct['product']['id']] = $eOfferProduct['number'];
		}

		return $content;

	}

	private function getDelivery(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	// L'abonnement tel que sa fiche le lit pour « Renouveler » (`PassLib::fillRenew()`)
	private function getRenewable(Pass $ePass): Pass {

		$ePass = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillRenew($ePass);

		return $ePass;

	}

}
?>

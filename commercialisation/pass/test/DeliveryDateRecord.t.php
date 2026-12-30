<?php
namespace pass;

/**
 * La fiche de la page d'une date (lot page-date), lue dans la page rendue, et ses gestes joués à l'adresse que le bouton
 * porte :
 *
 * - « À livrer » dit combien de livraisons restent à faire, « En retard » le lendemain et pas le jour même ; tout livré, la
 *   rangée dit « Livrées », sans retard ;
 * - à côté du nombre se dit ce qui est déjà livré et ce qui est resté sur une date fermée, « 1 livrée, 1 à annuler », et ce
 *   qui est resté prend la rangée quand il ne reste que cela, sans alerte même la date passée. La ligne de la date, dans la
 *   page des abonnements, dit les mêmes nombres sous les mêmes mots, et garde sur une date passée ce qui y est livré ;
 * - « À préparer » additionne chaque produit des livraisons à faire, sans les livrées ni celle restée sur une date que
 *   son offre a fermée, chacun avec sa photo, ou l'icône de `ProductUi::getVignette()` quand il n'en a pas ;
 * - « Date fermée » nomme l'offre, dit où sont parties ses livraisons, et « Rouvrir » les ramène ;
 * - les quatre gestes sont des disques, dans un ordre qui ne change pas : chacun ouvre sa route sur cette date, et s'en va
 *   avec la condition qui le portait ;
 * - un salarié n'a ni le fichier, ni « Fermer la date », ni « Rouvrir » ;
 * - la liste « Livraisons » n'a aucun de ces gestes ;
 * - « Reste dû » est un lien, et sa rangée s'ouvre entière sur la même adresse ; elle est la dernière, après « Date
 *   fermée » ;
 * - la livraison restée sur la date fermée d'une offre archivée depuis se dit encore, sans « Rouvrir » ni disque, et une
 *   date sans livraison n'a pas de fiche.
 *
 * Le compte de « Reste dû » et la vue qu'il ouvre sont éprouvés par `DeliveryDateConsoleTest`, l'état dans le titre par
 * `DeliveryClosedDateTest::testTitleState()`.
 *
 * Les abonnés souscrivent le dimanche 29 novembre 2026, réglés, à une offre qui livre quatre jeudis de suite à partir du
 * 10 décembre : une courgette et deux salades par livraison, au kilo.
 *
 * Lancement : dev/test package=pass file=DeliveryDateRecord
 */
class DeliveryDateRecordTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-29';
	// La date a sa ligne dans la page des abonnements (`PassSetting::DATES_DAYS`)
	const BEFORE = '2026-12-08';
	const DATE = '2026-12-10';
	const AFTER = '2026-12-11';

	public function testToDeliver(): void {

		[$eDeliveryFirst, $eDeliverySecond] = $this->subscribeThursday(['Ana', 'Luc']);

		$this->setClock(self::DATE);
		$this->assertEquals(['2', FALSE], $this->readRecord($this->renderDate(self::DATE)[1])['À livrer'] ?? NULL, 'le jour même, deux livraisons à faire, sans retard');

		$this->setClock(self::AFTER);
		$this->assertEquals(['2 En retard', TRUE], $this->readRecord($this->renderDate(self::DATE)[1])['À livrer'] ?? NULL, 'le lendemain, elles sont en retard');

		$this->assertTrue(DeliveryLib::done($eDeliveryFirst), 'décor : la première livrée');
		$record = $this->readRecord($this->renderDate(self::DATE)[1]);
		$this->assertEquals(['1 En retard', TRUE], $record['À livrer'] ?? NULL, 'il en reste une');
		$this->assertFalse(array_key_exists('Livrées', $record), 'et la rangée ne dit pas encore « Livrées »');

		$this->assertTrue(DeliveryLib::done($eDeliverySecond), 'décor : la seconde livrée');
		$this->assertEquals(['Livrées' => ['2', FALSE]], $this->readRecord($this->renderDate(self::DATE)[1]), 'tout livré, une seule rangée, sans retard ni rien à préparer');

	}

	/**
	 * Trois abonnés de l'offre du jeudi, et un quatrième d'une seconde offre qui livre le même jour. Une livraison du jeudi
	 * est faite, puis la seconde offre ferme la date en y laissant la livraison de son abonné : il ne reste à préparer que
	 * deux paniers sur quatre.
	 */
	public function testPreparation(): void {

		// Sans ProductLib : la photo s'envoie par \media, qui écrit un fichier. Seul compte ici qu'un produit en ait une
		\product\Product::model()->update($this->getProduct(), ['vignette' => '0123456789abcdef012j1700000003']);

		[$eDeliveryDone] = $this->subscribeThursday(['Ana', 'Luc', 'Zoé']);
		[$eDeliveryLeft] = $this->subscribeThursday(['Noé'], 'Colis du jeudi');

		$this->setClock(self::DATE);

		$html = $this->renderDate(self::DATE)[1];

		$this->assertEquals('4', $this->readRecord($html)['À livrer'][0] ?? NULL, 'décor : quatre livraisons à faire');
		$this->assertEquals("Courgette du décor 4\u{A0}kg Salade du décor 8\u{A0}kg", $this->readRecord($html)['À préparer'][0] ?? NULL, 'quatre paniers à préparer');

		$vignettes = [];

		foreach(self::parseRendered($html)->querySelectorAll('.util-record-item .util-vignette') as $vignette) {
			$vignettes[] = [$vignette->querySelector('.media-circle-view') !== NULL, $vignette->querySelector('.media-vignette-default') !== NULL];
		}

		$this->assertEquals([[TRUE, FALSE], [TRUE, TRUE]], $vignettes, 'la courgette a sa photo, la salade sans photo a son icône');

		$this->assertTrue(DeliveryLib::done($eDeliveryDone), 'décor : une livraison du jeudi faite');
		$this->closeLeft($eDeliveryLeft);

		$data = $this->renderDate(self::DATE);
		$record = $this->readRecord($data[1]);

		$this->assertEquals(4, $data[0]->cDelivery->count(), 'décor : les quatre livraisons sont encore sur la page');
		$this->assertEquals('2 1 livrée, 1 à décaler', $record['À livrer'][0] ?? NULL, 'la livrée et celle de la date fermée ne sont plus à livrer, et se disent à côté');
		$this->assertEquals("Courgette du décor 2\u{A0}kg Salade du décor 4\u{A0}kg", $record['À préparer'][0] ?? NULL, 'ni à préparer');

	}

	/** Huit livraisons à faire, et celle d'un résilié restée sur la date que son offre a fermée. */
	public function testWaitingBeside(): void {

		$this->subscribeThursday(['Ana', 'Luc', 'Zoé', 'Noé', 'Rose', 'Nina', 'Inès', 'Hugo']);

		$this->setClock(self::BEFORE);
		$this->assertWaiting(['8', 'à livrer', '', ''], 'témoin : rien d\'autre que huit livraisons');

		$this->leaveCanceled();

		$this->setClock(self::BEFORE);
		$this->assertWaiting(['8', 'à livrer', '1 à annuler', ''], 'celle du résilié se dit à côté des huit');

	}

	/**
	 * Deux livraisons à faire, marquées l'une après l'autre, à côté de celle d'un résilié restée sur la date fermée : ce qui
	 * est livré se dit à côté du nombre, sauf une fois la date passée, et n'ouvre pas de rangée tant que la date attend.
	 */
	public function testWaitingPartlyDone(): void {

		$this->leaveCanceled();
		[$eDeliveryFirst, $eDeliverySecond] = $this->subscribeThursday(['Ana', 'Luc']);

		$this->setClock(self::DATE);
		$this->assertWaiting(['2', 'à livrer', '1 à annuler', ''], 'témoin : rien de livré');

		$this->assertTrue(DeliveryLib::done($eDeliveryFirst), 'décor : la première livrée');
		$this->assertWaiting(['1', 'à livrer', '1 livrée, 1 à annuler', ''], 'la livrée se dit la première');

		$this->setClock(self::AFTER);
		$this->assertWaiting(['1', 'à livrer', '1 à annuler', 'warning'], 'le lendemain, seul ce qui presse se dit');

		$this->setClock(self::DATE);
		$this->assertTrue(DeliveryLib::done($eDeliverySecond), 'décor : la seconde livrée');
		$this->assertWaiting(['1', 'à annuler', '2 livrées', 'todo'], 'il ne reste que celle du résilié');
		$this->assertFalse(array_key_exists('Livrées', $this->readRecord($this->renderDate(self::DATE)[1])), 'les livrées ne se disent pas deux fois');

	}

	/**
	 * Le lendemain, une livraison reste à faire à côté de celle d'un résilié, restée sur la date fermée : la date est en
	 * retard. La première faite, il ne reste qu'à annuler l'autre, et la date ne l'est plus.
	 */
	public function testWaitingPast(): void {

		$this->leaveCanceled();
		[$eDelivery] = $this->subscribeThursday(['Ana']);

		$this->setClock(self::AFTER);
		$this->assertWaiting(['1', 'à livrer', '1 à annuler', 'warning'], 'une livraison à faire, en retard');

		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : la livraison marquée');
		$this->assertWaiting(['1', 'à annuler', '', 'todo'], 'il ne reste qu\'à annuler, sans alerte');

	}

	/** Une seule livraison, remise à livrer après la fermeture de la date : la première rangée la dit, le lendemain aussi. */
	public function testWaitingMoveOnly(): void {

		[$eDelivery] = $this->subscribeThursday(['Ana']);

		$this->setClock(self::DATE);
		$this->closeLeft($eDelivery);

		$this->assertWaiting(['1', 'à décaler', '', 'todo'], 'le jour même, un geste attendu');

		$this->setClock(self::AFTER);
		$this->assertWaiting(['1', 'à décaler', '', 'todo'], 'le lendemain, le même geste, sans alerte');

	}

	/** Celle d'un résilié seule sur la date, puis à côté d'une livraison à décaler, qui passe devant elle. */
	public function testWaitingCancelOnly(): void {

		$this->leaveCanceled();

		$this->setClock(self::DATE);
		$this->assertWaiting(['1', 'à annuler', '', 'todo'], 'le jour même, un geste attendu');

		$this->setClock(self::AFTER);
		$this->assertWaiting(['1', 'à annuler', '', 'todo'], 'le lendemain, le même geste, sans alerte');

		[$eDelivery] = $this->subscribeThursday(['Ana']);

		$this->setClock(self::DATE);
		$this->closeLeft($eDelivery);

		$this->assertWaiting(['1', 'à décaler', '1 à annuler', 'todo'], 'les deux, celle à décaler la première');

	}

	/** Un abonné livré sans avoir réglé : « 1 abonnement » est un lien comme le client d'une fiche, et la rangée s'ouvre entière. */
	public function testOwedIsLink(): void {

		$this->setClock(self::TODAY);

		$this->subscribe($this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4]), ['startAt' => self::DATE], $this->createCustomer('Ana', 'Garnier'));

		$item = array_find(
			iterator_to_array(self::parseRendered($this->renderDate(self::DATE)[1])->querySelectorAll('.util-record-item'), FALSE),
			fn(\Dom\Element $item) => $item->querySelector('.util-record-label')->textContent === 'Reste dû'
		) ?? throw new \Exception('La fiche n\'a pas de rangée « Reste dû »');

		$url = '/ferme/'.$this->eStructure['id'].'/abonnements?tab=passes&due=owed&date='.self::DATE;
		$link = $item->querySelector('.util-record-value a');

		$this->assertEquals(['1 abonnement', $url], [($link === NULL) ? NULL : self::readElement($link), $link?->getAttribute('href')], 'le nombre est un lien vers les abonnements de la date qui doivent');
		$this->assertEquals([TRUE, $url], [$item->matches('.util-record-item-open'), $item->querySelector('.util-record-action a')?->getAttribute('href')], 'et la rangée s\'ouvre entière sur la même adresse');

	}

	/** Une offre a fermé la date, une autre y livre un abonné qui n'a pas réglé : les quatre rangées. */
	public function testOrder(): void {

		[$eDeliveryClosed] = $this->subscribeThursday(['Noé'], 'Colis du jeudi');
		$this->closeDate($eDeliveryClosed);

		$this->subscribe($this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4]), ['startAt' => self::DATE], $this->createCustomer('Ana', 'Garnier'));

		$this->assertEquals(['À livrer', 'À préparer', 'Date fermée', 'Reste dû'], array_keys($this->readRecord($this->renderDate(self::DATE)[1])), 'ce qui touche les livraisons, puis l\'argent');

	}

	/** L'offre ferme la date par le disque, la page n'a plus que la rangée qui le dit, et « Rouvrir » défait le geste. */
	public function testCloseThenReopen(): void {

		$this->subscribeThursday(['Ana', 'Luc'], 'Panier <du> jeudi');

		$url = parse_url($this->findDisc($this->renderDate(self::DATE)[1], 'Fermer la date')->getAttribute('href'));
		parse_str($url['query'], $input);

		$this->assertEquals('/pass/delivery:closeDate', $url['path']);
		$this->assertEquals([\ReloadAction::class, 'Delivery::dateClosed'], $this->describeAction($this->postRendered('/pass/delivery:doCloseDate', $input)), 'décor : la date fermée');

		$html = $this->renderDate(self::DATE)[1];

		$this->assertEquals(['Date fermée' => ["Panier <du> jeudi 2 livraisons reportées au 7 janvier 2027", FALSE]], $this->readRecord($html), 'plus rien à livrer ni à préparer, la date dit qui l\'a fermée et où sont parties ses livraisons');
		$this->assertEquals([], array_keys($this->getDiscs($html)), 'aucun geste sur une date sans livraison');
		$this->assertTrue(self::parseRendered($html)->querySelector('.pass-search-scope') === NULL, 'ni liste d\'abonnés');

		$button = $this->findRendered($html, '.util-record-item .util-record-action a');

		$this->assertEquals('Rouvrir', self::readElement($button));
		$this->assertEquals('Les 2 livraisons reportées au 7 janvier 2027 reviennent au 10 décembre.', $button->getAttribute('data-confirm'), 'le geste dit ce qu\'il ramène');
		$this->assertEquals([\ReloadAction::class, 'Delivery::dateReopened'], $this->describeAction($this->clickRendered($button)));

		$html = $this->renderDate(self::DATE)[1];
		$record = $this->readRecord($html);

		$this->assertEquals('2', $record['À livrer'][0] ?? NULL, 'rouverte, les deux livraisons sont revenues');
		$this->assertFalse(array_key_exists('Date fermée', $record), 'et la date n\'est plus fermée');
		$this->assertTrue($this->getDiscs($html)['Fermer la date'] ?? FALSE, 'elle se ferme de nouveau');

	}

	/**
	 * Les quatre disques, puis ceux qui restent à mesure que la date avance : une vente créée sur deux, toutes les deux, et
	 * tout livré.
	 */
	public function testDiscs(): void {

		[$eDeliveryFirst, $eDeliverySecond] = $this->subscribeThursday(['Ana', 'Luc']);

		$this->setClock(self::DATE);

		$this->assertEquals([
			'Feuille de distribution' => TRUE,
			'Exporter en CSV' => TRUE,
			'Créer les ventes' => TRUE,
			'Fermer la date' => TRUE,
		], $this->getDiscs($this->renderDate(self::DATE)[1]), 'deux ventes à créer');

		$this->assertTrue(DeliveryLib::done($eDeliveryFirst), 'décor : la première livrée, avec sa vente');
		$this->assertEquals(['Feuille de distribution', 'Exporter en CSV', 'Créer la vente', 'Fermer la date'], array_keys($this->getDiscs($this->renderDate(self::DATE)[1])), 'une seule vente à créer');

		$this->assertEquals([\ReloadAction::class, 'Delivery::salesCreated'], $this->describeAction($this->postRendered('/pass/delivery:doCreateSales', $this->getInput([]))), 'décor : la seconde vente créée');
		$this->assertEquals(['Feuille de distribution', 'Exporter en CSV', 'Fermer la date'], array_keys($this->getDiscs($this->renderDate(self::DATE)[1])), 'plus aucune vente à créer');

		$this->setClock(self::AFTER);
		$this->assertTrue(DeliveryLib::done($eDeliverySecond), 'décor : tout livré');
		$this->assertEquals(['Feuille de distribution', 'Exporter en CSV'], array_keys($this->getDiscs($this->renderDate(self::DATE)[1])), 'plus rien à reporter, la date ne se ferme plus');

	}

	/** Chaque disque ouvre sa route pour cette structure et cette date, et la liste des livraisons n'en a aucun. */
	public function testDiscsPlayed(): void {

		$this->subscribeThursday(['Ana', 'Luc']);

		$html = $this->renderDate(self::DATE)[1];

		$actionPdf = $this->openDisc($html, 'Feuille de distribution');
		$this->assertTrue($actionPdf instanceof \PdfAction, 'la feuille sort : '.$actionPdf::class);

		$actionCsv = $this->openDisc($html, 'Exporter en CSV');
		$this->assertTrue($actionCsv instanceof \CsvAction, 'le fichier sort : '.$actionCsv::class);
		$this->assertEquals(4, count(new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($actionCsv)) - 1, 'avec les deux produits des deux abonnés');

		$dataSales = $this->getViewData($this->openDisc($html, 'Créer les ventes'));
		$this->assertEquals([self::DATE, 2], [$dataSales->date, $dataSales->cDelivery->count()], 'le panneau des ventes s\'ouvre sur les deux livraisons');

		$dataClose = $this->getViewData($this->openDisc($html, 'Fermer la date'));
		$this->assertEquals(self::DATE, $dataClose->date, 'le panneau de fermeture s\'ouvre sur cette date');

		$scope = $this->findRendered($html, '.pass-search-scope');

		$this->assertEquals('Livraisons 2', self::readElement($scope->querySelector('.util-title')), 'la liste a son titre et son nombre, sans bouton');
		$this->assertTrue($scope->querySelector('input[name="search"]') !== NULL, 'et sa recherche');
		$this->assertEquals(0, $scope->querySelectorAll('[href*="?structure="], [data-ajax*="?structure="]')->length, 'aucun geste de la date n\'est resté dans la liste');

	}

	/** Un salarié sur une date qu'une offre a fermée et qu'une autre livre, à côté de ce qu'en voit l'administrateur. */
	public function testSeller(): void {

		$this->subscribeThursday(['Ana', 'Luc']);
		[$eDeliveryClosed] = $this->subscribeThursday(['Noé'], 'Colis du jeudi');

		$this->closeDate($eDeliveryClosed);

		$html = $this->renderDate(self::DATE)[1];

		$this->assertEquals(['Feuille de distribution', 'Exporter en CSV', 'Créer les ventes', 'Fermer la date'], array_keys($this->getDiscs($html)), 'témoin : l\'administrateur a les quatre gestes');
		$this->assertEquals('Rouvrir', self::readElement($this->findRendered($html, '.util-record-item .btn')), 'témoin : et « Rouvrir »');

		$this->runAsSeller(function() {

			$html = $this->renderDate(self::DATE)[1];

			$this->assertEquals(['Feuille de distribution', 'Créer les ventes'], array_keys($this->getDiscs($html)), 'ni fichier ni fermeture pour le salarié');
			$this->assertEquals('Colis du jeudi 1 livraison reportée au 7 janvier 2027', $this->readRecord($html)['Date fermée'][0] ?? NULL, 'il lit que la date est fermée');
			$this->assertFalse(str_contains($html, 'doReopenDate'), 'sans pouvoir la rouvrir');

		});

	}

	/**
	 * La page ne lit pas les offres archivées : celle qui a fermé la date puis s'est archivée n'y a plus sa rangée « Date
	 * fermée ». La livraison qu'elle y a laissée se dit encore, comme sur la ligne de la date, et ne s'imprime ni
	 * ne s'exporte.
	 */
	public function testArchivedLeft(): void {

		[$eDelivery] = $this->subscribeThursday(['Ana']);

		$this->setClock(self::DATE);
		$this->closeLeft($eDelivery);

		$html = $this->renderDate(self::DATE)[1];

		$this->assertEquals(['À décaler', 'Date fermée'], array_keys($this->readRecord($html)), 'témoin : active, l\'offre a sa rangée');

		$this->assertTrue($this->runOpen(fn() => $this->runPage('pass/offer', 'doUpdateStatus', 'POST', [
			'id' => (string)$eDelivery['pass']['offer']['id'],
			'status' => Offer::ARCHIVED,
		])) instanceof \RedirectAction, 'décor : l\'offre archivée');

		$html = $this->renderDate(self::DATE)[1];

		$this->assertTrue($this->getRow($html, $eDelivery) !== NULL, 'la livraison restée est dans la liste');
		$this->assertEquals(['À décaler'], array_keys($this->readRecord($html)), 'et sur la fiche, seule');
		$this->assertEquals([], array_keys($this->getDiscs($html)), 'sans geste');
		$this->assertWaiting(['1', 'à décaler', '', 'todo'], 'comme sur la ligne de la date');

	}

	public function testNoDelivery(): void {

		$this->subscribeThursday(['Ana']);

		$html = $this->renderDate(self::AFTER)[1];

		$this->assertEquals('Aucune livraison à cette date.', self::getText($html), 'un vendredi, la page ne dit que cela');
		$this->assertTrue(self::parseRendered($this->renderDate(self::DATE)[1])->querySelector('.util-record') !== NULL, 'témoin : le jeudi a sa fiche');

	}

	/**
	 * Un abonné par prénom, réglé le jour de la souscription, chacun livré à partir du 10 décembre.
	 *
	 * @return list<Delivery> Leur livraison du 10, dans le même ordre
	 */
	private function subscribeThursday(array $firstNames, string $offer = 'Panier du jeudi'): array {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['name' => $offer, 'deliveries' => 4, 'weekday' => 4]);
		$deliveries = [];

		foreach($firstNames as $firstName) {
			$ePass = $this->subscribe($eOffer, ['startAt' => self::DATE] + $this->getPaid(self::TODAY), $this->createCustomer($firstName, 'Garnier'));
			$deliveries[] = $this->getDeliveryAt($ePass, self::DATE);
		}

		return $deliveries;

	}

	// L'offre de la livraison ferme la date, seule
	private function closeDate(Delivery $eDelivery): void {

		$action = $this->postRendered('/pass/delivery:doCloseDate', [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eDelivery['pass']['offer']['id'],
			'date' => self::DATE,
		]);

		$this->assertEquals([\ReloadAction::class, 'Delivery::dateClosed'], $this->describeAction($action), 'décor : la date fermée');

	}

	/**
	 * Livrée, la livraison échappe à la fermeture de la date par son offre, puis revient à livrer sur la date fermée, comme
	 * dans `DeliveryClosedDateTest::closeLeft()`.
	 */
	private function closeLeft(Delivery $eDelivery): void {

		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
		$this->closeDate($eDelivery);

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUndo', 'POST', ['id' => (string)$eDelivery['id']]));

		$this->assertEquals([\ViewAction::class], $this->describeAction($action), 'décor : remise à livrer');

	}

	// L'abonné résilié garde sa livraison du 10, que la fermeture de la date par son offre ne reporte pas
	private function leaveCanceled(): void {

		[$eDelivery] = $this->subscribeThursday(['Léa'], 'Colis du jeudi');

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $eDelivery['pass']['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDelivery['id']]))), 'décor : résilié après le 10');
		$this->closeDate($eDelivery);

	}

	/**
	 * Ce que la date attend, dit pareil par la première rangée de sa page et par sa ligne de la page des abonnements : le
	 * nombre, son mot, la précision à côté, et la teinte de la rangée, `todo`, `warning` ou aucune. La ligne n'a que l'encre
	 * d'alerte, sur ce qui reste à livrer d'une date passée.
	 *
	 * @param array{0: string, 1: string, 2: string, 3: string} $expected
	 */
	private function assertWaiting(array $expected, string $message): void {

		$read = fn(?\Dom\Element $element): string => ($element === NULL) ? '' : self::readElement($element);

		$row = $this->findRendered(
			$this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'deliveries'])[1],
			'.pass-dates > .util-table-row:has(a[href="'.DeliveryUi::urlDate($this->eStructure, self::DATE).'"])'
		);

		// La ligne a une colonne pour ce qui est à livrer, sous ce mot, et une pastille pour chaque autre chose attendue
		$open = $row->querySelector('.util-table-unit');
		$details = array_map($read, iterator_to_array(iterator_to_array($row->children, FALSE)[5]->querySelectorAll('.badge-warning, .util-annotation'), FALSE));

		if($read($open) !== '') {
			array_unshift($details, $read($open).' '.$open->getAttribute('data-unit'));
		}

		// Les livrées ont leur pastille sur la ligne (`DeliveryStatusMenu`)
		$waiting = array_filter([$expected[0].' '.$expected[1], ...explode(', ', $expected[2])], fn(string $text) => $text !== '' and str_contains($text, 'livrée') === FALSE);

		sort($waiting);
		sort($details);

		$this->assertEquals($waiting, $details, 'la ligne, '.$message);
		$this->assertEquals($expected[1] === 'à livrer' and $expected[3] === 'warning', $open->querySelector('.util-deck-accent-warning') !== NULL, 'la ligne, l\'encre du nombre, '.$message);

		$item = $this->findRendered($this->renderDate(self::DATE)[1], '.util-record-item');

		$this->assertEquals($expected, [
			$read($item->querySelector('.util-record-lead')),
			mb_lcfirst($read($item->querySelector('.util-record-label'))),
			$read($item->querySelector('.util-annotation')),
			$this->getTone($item, '.util-record-item-todo.util-deck-accent-warning', '.util-record-item-todo'),
		], 'la page, '.$message);

	}

	// La teinte d'une rangée, par les classes qui la portent
	private function getTone(\Dom\Element $element, string $warning, string $todo): string {

		if($element->matches($warning)) {
			return 'warning';
		} else if($element->matches($todo)) {
			return 'todo';
		}

		return '';

	}

	/**
	 * Les rangées de la fiche dans leur ordre, par leur libellé : le texte de la valeur, et si la rangée est en alerte.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	private function readRecord(string $html): array {

		$rows = [];

		foreach(self::parseRendered($html)->querySelectorAll('.util-record-item') as $item) {
			$rows[$item->querySelector('.util-record-label')->textContent] = [
				self::readElement($item->querySelector('.util-record-value')),
				$item->matches('.util-record-item-todo.util-deck-accent-warning'),
			];
		}

		return $rows;

	}

	private function findDisc(string $html, string $label): \Dom\Element {

		return array_find(
			iterator_to_array(self::parseRendered($html)->querySelectorAll('.util-discs a.util-disc-link'), FALSE),
			fn(\Dom\Element $link) => self::readElement($link) === $label
		) ?? throw new \Exception('La page rendue n\'a pas le disque « '.$label.' »');

	}

	// Un disque ouvert comme au clic : à l'adresse de son lien, ou de son `data-ajax` pour un export
	private function openDisc(string $html, string $label): \Action {

		$link = $this->findDisc($html, $label);
		$url = parse_url($link->getAttribute('href') ?? $link->getAttribute('data-ajax'));

		parse_str($url['query'], $input);

		return $this->runAddress($url['path'], 'GET', $input);

	}

}
?>

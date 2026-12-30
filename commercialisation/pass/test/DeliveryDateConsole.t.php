<?php
namespace pass;

/**
 * Ce que la page d'une date et la console comptent, et ce qu'elles disent quand un geste n'est pas là :
 *
 * - la liste d'une date compte ses lignes, une par livraison (décidé le 2026-12-22) : un client livré deux fois le même
 *   jour, ou par deux abonnements, y compte deux fois ;
 * - la rangée « Reste dû » de sa fiche compte les abonnements qui doivent, deux pour un client qui doit sur deux, et mène à
 *   la page « Reste dû » de la date, qui les liste, résilié livré ce jour-là compris ;
 * - deux livraisons d'un abonnement le même jour en disent le règlement une fois, sur celle à faire, et sur la première
 *   quand les deux sont livrées, à la page comme dans le fichier ;
 * - cette page nomme la date et ramène à la sienne, comme pour une date où aucun abonné livré ne doit ;
 * - « Fermer la date » compte des clients, depuis la liste et depuis l'offre, et nomme l'offre archivée qui garde ses
 *   livraisons, puis les offres sans date fixée qui y livrent, que la fermeture ne touche pas ;
 * - le pli des archivées de la console compte et nomme des offres, les seules sans abonné en cours ;
 * - « Fermer la date » sur une date passée dont tout est livré dit qu'aucune livraison n'est à reporter, et non
 *   qu'aucune date ne la suit ;
 * - une livraison faite avant la résiliation de son abonnement n'a pas « Remettre à livrer », et sa rangée dit « résilié »
 *   à la suite du nom (`Delivery::acceptUndoCanceled()`) ;
 * - le message d'une livraison marquée livrée ou remise à livrer depuis sa ligne nomme son client.
 *
 * Les carnets sont livrés le jour du geste, le 2 décembre ; l'offre à rythme livre chaque jeudi.
 *
 * Lancement : dev/test package=pass file=DeliveryDateConsole
 */
class DeliveryDateConsoleTest extends DeliveryDateFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const SUBSCRIBED = '2026-12-01';
	const TODAY = '2026-12-02';

	/**
	 * Un client dont le carnet est livré deux fois le même jour, un autre qui a deux carnets livrés ce jour-là : quatre
	 * livraisons, trois abonnements, deux clients, et le compteur de la liste dit quatre, autant que ses lignes.
	 */
	public function testLinesCounted(): void {

		$ePass = $this->subscribeCount();

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));

		$eCustomerOther = $this->getCustomerOther();

		$ePassOtherFirst = $this->subscribeCount($eCustomerOther);
		$ePassOtherSecond = $this->subscribeCount($eCustomerOther);

		$this->assertTrue($this->done($ePassOtherFirst, 1));
		$this->assertTrue($this->done($ePassOtherSecond, 1));

		[$data, $html] = $this->renderDate(self::TODAY);

		$this->assertEquals(4, $data->cDelivery->count(), 'décor : quatre livraisons le même jour');
		$this->assertEquals(3, $data->cDelivery->getColumnCollection('pass', 'pass')->count(), 'décor : trois abonnements');
		$this->assertEquals(4, preg_match_all('/<input [^>]*name="batch\[\]"/', $html), 'décor : quatre lignes');

		preg_match('/'.preg_quote(s("Livraisons"), '/').' (?:<[^>]*>)+(\d+)/', $html, $counter);
		$this->assertEquals('4', $counter[1] ?? NULL, 'le compteur de la liste dit quatre, ni les abonnements ni les clients');

	}

	/**
	 * Deux abonnés en cours doivent, l'un livré le jour, l'autre non, et un abonnement résilié la veille, livré ce
	 * jour-là, doit encore sa livraison faite : la rangée « Reste dû » de la date mène à la page qui ne garde que le premier,
	 * comme le compte de la rangée ; sans la date, la vue garde les deux abonnés en cours et le résilié.
	 */
	public function testOwedLinkScopedToDate(): void {

		$ePassToday = $this->subscribeCount();
		$ePassOther = $this->subscribeCount($this->getCustomerOther());
		$ePassEnded = $this->subscribeCount($this->getCustomerOther());

		$this->setClock(self::SUBSCRIBED);
		$this->assertTrue($this->done($ePassEnded, 1), 'décor : le résilié livré la veille');
		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $ePassEnded['id'], 'canceledReason' => NULL, 'cancelEnd' => $this->getPosition($ePassEnded, 1)['id']]))), 'décor : résilié après sa livraison');
		$this->setClock(self::TODAY);

		$this->assertTrue($this->done($ePassToday, 1));

		[$data, $html] = $this->renderDate(self::TODAY);

		$this->assertEquals(1, $data->owed, 'décor : un abonnement du jour doit');

		$url = $this->findOwed($html, '.util-record-action a')->getAttribute('href');

		$this->assertEquals('/ferme/'.$this->eStructure['id'].'/abonnements', parse_url($url, PHP_URL_PATH), 'la rangée mène à la page des abonnements');

		parse_str(parse_url($url, PHP_URL_QUERY), $input);

		$dataDate = $this->getConsoleData($input);
		$this->assertEquals(self::TODAY, $dataDate->owedDate, 'sous « Reste dû » de la date');
		$this->assertEquals([$ePassToday['id']], $this->getOwedPasses($dataDate->owed)->getIds(), 'qui garde l\'abonné du jour, seul');

		$dataAll = $this->getConsoleData(['due' => 'owed']);
		$passes = [$ePassToday['id'], $ePassOther['id'], $ePassEnded['id']];
		$this->assertEquals($passes, array_values(array_intersect($passes, $this->getOwedPasses($dataAll->owed)->getIds())), 'témoin : sans date, la vue garde les deux et le résilié, qui doit');

	}

	/**
	 * Un client livré le même jour par deux carnets qu'il n'a pas réglés : la rangée « Reste dû » dit deux abonnements, les
	 * deux lignes de la page qu'elle ouvre. Un second client, livré et qui doit lui aussi, en ajoute un.
	 */
	public function testOwedCountsPasses(): void {

		$eCustomerOther = $this->getCustomerOther();

		$ePassFirst = $this->subscribeCount($eCustomerOther);
		$ePassSecond = $this->subscribeCount($eCustomerOther);

		$this->assertTrue($this->done($ePassFirst, 1), 'décor : le premier carnet livré');
		$this->assertTrue($this->done($ePassSecond, 1), 'décor : le second le même jour');

		[$data, $html] = $this->renderDate(self::TODAY);

		$this->assertEquals([TRUE, TRUE], array_values($data->cDelivery->makeArray(fn(Delivery $e) => $e['pass']->isUnsettled())), 'décor : les deux carnets doivent');
		$this->assertEquals('2 abonnements', self::readElement($this->findOwed($html, '.util-record-value')), 'deux abonnements, d\'un seul client');

		$ids = array_values($this->getOwedPasses($this->getConsoleData(['due' => 'owed', 'date' => self::TODAY])->owed)->getIds());
		sort($ids);
		$this->assertEquals([$ePassFirst['id'], $ePassSecond['id']], $ids, 'ceux de la page qu\'elle ouvre');

		$ePass = $this->subscribeCount();
		$this->assertTrue($this->done($ePass, 1), 'décor : un second client livré');

		[, $html] = $this->renderDate(self::TODAY);

		$this->assertEquals('3 abonnements', self::readElement($this->findOwed($html, '.util-record-value')), 'celui du second client en plus');

	}

	/**
	 * Un abonnement du jeudi en retard de sa première échéance, 10 € dus le 3 décembre, dont la livraison du 3 a été
	 * remise le 10 avec celle de ce jeudi. Livrée, la première vient après celle à faire : le retard se lit sur celle à
	 * faire, seule, et le fichier l'écrit une fois sur elle. Les deux livrées, il se lit une fois, sur la première.
	 */
	public function testPaymentOnPlanned(): void {

		$this->setClock('2026-11-29');

		$ePass = $this->subscribe(
			$this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 6, 'weekday' => 4]),
			['startAt' => '2026-12-03', 'payments' => 3]
		);

		$this->setClock(self::DATE);

		$this->assertTrue($this->done($ePass, 1), 'décor : la livraison du 3 faite');

		$eDeliveryFirst = $this->getPosition($ePass, 1);
		$eDeliveryFirst['date'] = self::DATE;
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::updateDate($eDeliveryFirst)), 'décor : et datée du 10, jour de sa remise');

		$eDeliverySecond = $this->getPosition($ePass, 2);
		$this->assertEquals([self::DATE, Delivery::PLANNED], [$eDeliverySecond['date'], $eDeliverySecond['status']], 'décor : la deuxième est à faire le 10');

		$late = s("{value} en retard", \util\TextUi::money(10.0));
		$owed = \util\TextUi::csvNumber(10.0);
		$ids = [$eDeliveryFirst['id'], $eDeliverySecond['id']];

		[, $html] = $this->renderDate(self::DATE);

		$this->assertTrue(str_contains($this->getRow($html, $eDeliverySecond) ?? '', $late), 'le retard se lit sur la livraison à faire');
		$this->assertFalse(str_contains($this->getRow($html, $eDeliveryFirst) ?? $late, $late), 'et non sur la livrée');
		$this->assertEquals(1, substr_count($html, $late), 'une fois dans la page');
		$this->assertEquals('1 abonnement', self::readElement($this->findOwed($html, '.util-record-value')), 'et la fiche compte un abonnement');
		$this->assertEquals([NULL, NULL, $owed, NULL], $this->getCsvOwed($ids), 'le fichier l\'écrit une fois, sur le premier produit de la livraison à faire');

		$this->assertTrue($this->done($ePass, 2), 'décor : la deuxième livrée à son tour');

		[, $html] = $this->renderDate(self::DATE);

		$this->assertTrue(str_contains($this->getRow($html, $eDeliveryFirst) ?? '', $late), 'les deux livrées, le retard se lit sur la première');
		$this->assertEquals(1, substr_count($html, $late), 'toujours une fois dans la page');
		$this->assertEquals([$owed, NULL, NULL, NULL], $this->getCsvOwed($ids), 'comme dans le fichier');

	}

	/**
	 * Un abonnement résilié après sa livraison du jour, qui la doit encore, à côté d'un résilié livré la veille : la
	 * rangée « Reste dû » de la date le compte, et la page qu'elle ouvre le garde, seul.
	 */
	public function testOwedEndedDeliveredOnDate(): void {

		$ePassEndedToday = $this->subscribeCount();
		$ePassEndedBefore = $this->subscribeCount($this->getCustomerOther());

		$this->setClock(self::SUBSCRIBED);
		$this->assertTrue($this->done($ePassEndedBefore, 1), 'décor : un résilié livré la veille');
		$this->assertTrue($this->cancelAfter($ePassEndedBefore, 1), 'décor : résilié après sa livraison');
		$this->setClock(self::TODAY);

		$this->assertTrue($this->done($ePassEndedToday, 1), 'décor : l\'autre livré ce jour-là');
		$this->assertTrue($this->cancelAfter($ePassEndedToday, 1), 'décor : résilié après sa livraison');

		[$data] = $this->renderDate(self::TODAY);

		$this->assertEquals(1, $data->owed, 'la date compte le résilié livré ce jour-là, qui doit');

		$dataDate = $this->getConsoleData(['due' => 'owed', 'date' => self::TODAY]);
		$this->assertEquals([$ePassEndedToday['id']], $this->getOwedPasses($dataDate->owed)->getIds(), 'la page « Reste dû » de la date le garde, sans le résilié livré la veille');

		$dataAll = $this->getConsoleData(['due' => 'owed']);
		$this->assertTrue($this->getOwedPasses($dataAll->owed)->offsetExists($ePassEndedBefore['id']), 'témoin : sans date, le résilié de la veille doit aussi');

	}

	/**
	 * « Reste dû » d'une date, rendu. Un client a deux carnets livrés ce jour-là, qu'il doit tous les deux : ses deux lignes
	 * sont seules sur la page, qui nomme la date et ramène à la sienne. Une date où aucun abonné livré ne doit, alors qu'un
	 * abonné d'un autre jour doit encore, le dit en la nommant, sans recherche.
	 */
	public function testOwedConsoleScopedRendered(): void {

		$this->assertTrue($this->done($this->subscribeCount(), 1), 'décor : un premier carnet livré');
		$this->assertTrue($this->done($this->subscribeCount(), 1), 'décor : un second, du même client');
		$this->subscribeCount($this->getCustomerOther());

		$isSearched = fn(string $html): bool => str_contains($html, 'pass-search-empty');

		[$data, $html, $template] = $this->renderConsole(['due' => 'owed', 'date' => self::TODAY]);

		$this->assertEquals(2, $data->owed['passes'], 'décor : deux abonnements de ce client doivent');
		$this->assertEquals([''], array_keys($this->getConsoleSections($html)), 'une seule liste, sans échéance à venir');
		$this->assertEquals([2, TRUE], [count($this->getRowUrls($html)), $isSearched($html)], 'ses deux lignes, sous la recherche');
		$this->assertTrue(str_contains($template->mainTitle, s("Reste dû le {value}", PassUi::getDate(self::TODAY))), 'le titre nomme la date');
		$this->assertEquals(DeliveryUi::urlDate($this->eStructure, self::TODAY), $this->findRendered($template->mainTitle, '.util-page-header-back')->getAttribute('href'), 'et ramène à sa page');

		$dateEmpty = '2026-12-03';

		[$dataEmpty, $htmlEmpty] = $this->renderConsole(['due' => 'owed', 'date' => $dateEmpty]);

		$this->assertEquals(0, $dataEmpty->owed['passes'], 'décor : personne n\'est livré le 3 décembre');
		$this->assertEquals([TRUE, [], FALSE], [str_contains($htmlEmpty, s("Aucun abonné avec une livraison le {value} n'a de reste dû.", PassUi::getDate($dateEmpty))), $this->getConsoleSections($htmlEmpty), $isSearched($htmlEmpty)], 'la date vide est nommée, sans liste ni recherche');

		$this->assertTrue($this->renderConsole(['due' => 'owed'])[0]->owed['passes'] >= 3, 'témoin : sans date, les trois abonnements des deux abonnés doivent');

	}

	/**
	 * Un client abonné à deux offres livrées le même jeudi, un autre à l'une d'elles : « Fermer la date » de la liste
	 * dit deux abonnés, pour trois abonnements reportés.
	 */
	public function testCloseDateCountsCustomers(): void {

		$this->setClock('2026-11-29');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 6, 'weekday' => 4]);
		$eOfferOther = $this->createOffer(['name' => 'Colis du jeudi', 'deliveries' => 6, 'weekday' => 4]);

		$this->subscribe($eOffer, ['startAt' => '2026-12-03']);
		$this->subscribe($eOffer, ['startAt' => '2026-12-03'], $this->getCustomerOther());
		$this->subscribe($eOfferOther, ['startAt' => '2026-12-03'], $this->getCustomerOther());

		$date = '2026-12-03';

		[$data] = $this->renderDate($date);

		$this->assertEquals(3, $data->cDelivery->getColumnCollection('pass', 'pass')->count(), 'décor : trois abonnements livrés ce jeudi');

		$html = $this->renderPanel('pass/delivery', 'closeDate', ['structure' => (string)$this->eStructure['id'], 'date' => $date]);

		$this->assertTrue(str_contains($html, p("Vous fermez le {day} pour <b>{value} abonné</b>.", "Vous fermez le {day} pour <b>{value} abonnés</b>.", 2, ['day' => PassUi::getDate($date)])), 'le panneau dit deux abonnés');
		$this->assertFalse(str_contains($html, p("Vous fermez le {day} pour <b>{value} abonné</b>.", "Vous fermez le {day} pour <b>{value} abonnés</b>.", 3, ['day' => PassUi::getDate($date)])), 'et non trois abonnements');

	}

	/**
	 * Deux offres sans date fixée livrées un jeudi où une offre à rythme livre aussi : « Fermer la date » de la liste les
	 * nomme, à la suite, parmi ce qui ne change pas. Ouvert depuis l'offre à rythme, le panneau ne parle que d'elle.
	 */
	public function testCloseDateNamesOffersWithoutDate(): void {

		$this->setClock('2026-11-29');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 6, 'weekday' => 4]);
		$this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$ePassMilk = $this->subscribe($this->createOffer(['name' => 'Lait & œufs', 'type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL]);
		$ePassPoultry = $this->subscribe($this->createOffer(['name' => 'Volailles', 'type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL], $this->getCustomerOther());

		$date = '2026-12-03';
		$this->setClock($date);

		$this->assertTrue($this->done($ePassMilk, 1), 'décor : une première offre sans date livrée ce jeudi');
		$this->assertTrue($this->done($ePassPoultry, 1), 'décor : une seconde');

		$line = s("Rien ne change pour {value}, sans date fixée.", 'Lait &amp; œufs et Volailles');
		$input = ['structure' => (string)$this->eStructure['id'], 'date' => $date];

		$this->assertTrue(str_contains($this->renderPanel('pass/delivery', 'closeDate', $input), $line), 'depuis la liste, le panneau nomme les deux offres sans date');
		$this->assertFalse(str_contains($this->renderPanel('pass/delivery', 'closeDate', $input + ['offer' => (string)$eOffer['id']]), $line), 'témoin : depuis l\'offre à rythme, il n\'en parle pas');

	}

	/**
	 * Un client dont l'abonnement n'a plus que sa dernière livraison à faire, le 10 décembre, n'est plus en cours
	 * (`Pass::isRunning()`) et se réabonne à la même offre depuis le 10 : le choix de la date depuis l'offre dit un
	 * abonné ce jeudi-là, pour deux abonnements reportés.
	 */
	public function testCloseDateOfferCountsCustomers(): void {

		$this->setClock('2026-11-29');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 2, 'weekday' => 4]);
		$eCustomer = $this->getCustomerOther();

		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03'], $eCustomer);
		$this->assertTrue($this->done($ePass, 1), 'décor : la première livraison faite');

		$ePassAgain = $this->subscribe($eOffer, ['startAt' => '2026-12-10'], $eCustomer);

		$date = '2026-12-10';

		$this->assertEquals($date, $this->getPosition($ePass, 2)['date'], 'décor : la dernière livraison du premier abonnement le 10');
		$this->assertEquals($date, $this->getPosition($ePassAgain, 1)['date'], 'décor : la première du second le même jour');

		$this->assertEquals(1, OfferLib::getClosable($this->loadOffer($eOffer))[$date], 'un client, compté une fois');

		$html = $this->renderPanel('pass/delivery', 'closeDate', [
			'structure' => (string)$this->eStructure['id'],
			'offer' => (string)$eOffer['id'],
			'date' => $date,
		]);

		$label = mb_ucfirst(PassUi::getDate($date));

		$this->assertTrue(str_contains($html, $label.', '.p("{value} abonné", "{value} abonnés", 1)), 'le choix de la date dit un abonné');
		$this->assertFalse(str_contains($html, $label.', '.p("{value} abonné", "{value} abonnés", 2)), 'et non deux abonnements');

	}

	/**
	 * Une offre archivée qui livre encore un abonné ce jeudi-là, à côté d'une offre active : « Fermer la date » de la
	 * liste nomme l'archivée avec sa raison, et l'envoi ne reporte que la livraison de l'active.
	 */
	public function testCloseDateArchivedOfferKept(): void {

		$this->setClock('2026-11-29');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 6, 'weekday' => 4]);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$eOfferArchived = $this->createOffer(['name' => 'Colis du jeudi', 'deliveries' => 6, 'weekday' => 4]);
		$ePassArchived = $this->subscribe($eOfferArchived, ['startAt' => '2026-12-03'], $this->getCustomerOther());

		$this->assertTrue($this->postStatus($eOfferArchived, Offer::ARCHIVED) instanceof \RedirectAction, 'décor : l\'offre archivée garde son abonné');

		$date = '2026-12-03';
		$input = ['structure' => (string)$this->eStructure['id'], 'date' => $date];

		$html = $this->renderPanel('pass/delivery', 'closeDate', $input);

		$this->assertTrue(str_contains($html, s("Cette offre est archivée, ses livraisons ne sont pas reportées.")), 'le panneau dit pourquoi l\'archivée garde ses livraisons');
		$this->assertFalse(str_contains($html, AlertUi::getError('Offer::closedDates.next', ['date' => $date])), 'et non faute de date qui suive');
		$this->assertFalse(str_contains($html, AlertUi::getError('Offer::closedDates.nothing', ['date' => $date])), 'ni faute de livraison à reporter');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', $input));
		$this->assertEquals([\ReloadAction::class, 'Delivery::dateClosed'], $this->describeAction($action), 'la date se ferme pour l\'offre active');

		$this->assertEquals($date, $this->getPosition($ePassArchived, 1)['date'], 'la livraison de l\'archivée reste le 3 décembre');
		$this->assertTrue($this->getPosition($ePass, 1)['date'] !== $date, 'témoin : celle de l\'active est reportée');

	}

	// Le pli des archivées compte les offres qu'il montre, et les nomme ainsi
	public function testArchivedFoldNamesOffers(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(['name' => 'Panier archivé']);
		$this->assertTrue($this->postStatus($eOffer, Offer::ARCHIVED) instanceof \RedirectAction, 'décor : archivée');

		[$data, $html] = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'offers']);

		$this->assertTrue($data->cOfferArchived->offsetExists($eOffer['id']), 'décor : l\'offre est dans le pli');

		$archived = $data->cOfferArchived->count();

		$this->assertTrue(str_contains($html, s("Offres archivées")), 'le pli nomme des offres');
		$this->assertTrue(str_contains($html, p("{value} offre sans abonné en cours", "{value} offres sans abonné en cours", $archived)), 'et les compte');
		$this->assertFalse(str_contains($html, 'Abonnements archivés'), 'et non des abonnements');

	}

	/**
	 * Une date passée, deux offres du jeudi, la livraison de l'une faite, celle de l'autre restée à faire : le panneau
	 * ferme la date pour la seconde et dit de la première qu'aucune livraison n'est à reporter. La seconde livrée à son
	 * tour, la date ne se ferme plus, pour la même raison, et non faute de date qui la suive.
	 */
	public function testCloseDateNothingToMove(): void {

		$this->setClock('2026-11-29');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 6, 'weekday' => 4]);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03']);

		$eOfferOther = $this->createOffer(['name' => 'Colis du jeudi', 'deliveries' => 6, 'weekday' => 4]);
		$ePassOther = $this->subscribe($eOfferOther, ['startAt' => '2026-12-03'], $this->getCustomerOther());

		$this->setClock('2026-12-03');

		$this->assertTrue($this->done($ePass, 1), 'décor : la livraison du jeudi faite');

		$this->setClock('2026-12-05');

		$input = ['structure' => (string)$this->eStructure['id'], 'date' => '2026-12-03'];

		$html = $this->renderPanel('pass/delivery', 'closeDate', $input);

		$this->assertTrue(str_contains($html, AlertUi::getError('Offer::closedDates.nothing', ['date' => '2026-12-03'])), 'l\'offre à rythme n\'a rien à reporter');
		$this->assertFalse(str_contains($html, AlertUi::getError('Offer::closedDates.next', ['date' => '2026-12-03'])), 'et non faute de date qui suive');

		$this->assertTrue($this->done($ePassOther, 1), 'décor : l\'autre offre livrée à son tour');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'closeDate', 'GET', $input));
		$this->assertEquals([\FailAction::class, ['Offer::closedDates.nothing']], $this->describeAction($action), 'le panneau ne s\'ouvre pas : rien à reporter');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doCloseDate', 'POST', $input));
		$this->assertEquals([\FailAction::class, ['Offer::closedDates.nothing']], $this->describeAction($action), 'l\'envoi est refusé pour la même raison');

	}

	// Faite puis résiliée, la livraison n'a pas « Remettre à livrer », et sa rangée dit « résilié » ; celle d'un abonné en cours l'a
	public function testDoneThenCanceledShown(): void {

		$ePassActive = $this->subscribeCount();
		$ePassCanceled = $this->subscribeCount($this->getCustomerOther(), paid: TRUE);

		$this->assertTrue($this->done($ePassActive, 1));
		$this->assertTrue($this->done($ePassCanceled, 1));

		$eDeliveryCanceled = $this->getPosition($ePassCanceled, 1);

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $ePassCanceled['id'], 'canceledReason' => NULL, 'cancelEnd' => $eDeliveryCanceled['id']]))), 'décor : résilié après la livraison faite');

		// Sans PassLib : le marquage et la résiliation datent tous deux de `NOW()`, la résiliation se place après le marquage
		Delivery::model()->update($eDeliveryCanceled, ['doneAt' => self::TODAY.' 09:00:00']);
		Pass::model()->update($ePassCanceled, ['canceledAt' => self::TODAY.' 10:00:00']);

		[$data, $html] = $this->renderDate(self::TODAY);

		$this->assertFalse($data->cDelivery[$eDeliveryCanceled['id']]->acceptUndo(), 'décor : le geste est fermé');
		$this->assertFalse(str_contains((string)$this->getRow($html, $eDeliveryCanceled), '"/pass/delivery:undoCollection"'), 'pas de retour à Confirmé');

		$eDeliveryActive = $this->getPosition($ePassActive, 1);
		$isCanceled = fn(Delivery $e): bool => str_contains(mb_strtolower(self::getText((string)$this->getRow($html, $e))), mb_strtolower(PassUi::p('status')->values[Pass::CANCELED]));

		$this->assertEquals([TRUE, FALSE], [$isCanceled($eDeliveryCanceled), $isCanceled($eDeliveryActive)], 'sa ligne le dit résilié, pas celle de l\'abonné en cours');
		$this->assertTrue(str_contains((string)$this->getRow($html, $eDeliveryActive), '"/pass/delivery:undoCollection"'), 'témoin : l\'abonné en cours a le geste');

	}

	public function testRowMessagesNameCustomer(): void {

		$eCustomer = $this->createCustomer('Ana', 'Petit');
		$eDelivery = $this->getPosition($this->subscribeCount($eCustomer), 1);
		$name = \entry\IntentionUi::of($eCustomer->getName(), lower: FALSE);

		$this->assertEquals([s("La livraison {value} est marquée livrée.", $name)], $this->postGesture('doDone', $eDelivery));
		$this->assertEquals(Delivery::DONE, $this->getStatus($eDelivery));

		$this->assertEquals([s("La livraison {value} est de nouveau à livrer.", $name)], $this->postGesture('doUndo', $eDelivery));
		$this->assertEquals(Delivery::PLANNED, $this->getStatus($eDelivery));

	}

	// Les messages que la réponse d'un geste affiche
	private function postGesture(string $name, Delivery $eDelivery): array {

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', $name, 'POST', ['id' => (string)$eDelivery['id']])));
		$output = new \ReflectionMethod(\View::class, 'getOutput')->invoke($this->getView('pass/delivery', $name), $data, NULL);

		$messages = [];

		foreach($output['__instructions'] as [$type, $instructions]) {
			if($type === 'js') {
				foreach(array_filter($instructions, fn(array $instruction) => $instruction[0] === 'success') as [, [$message]]) {
					$messages[] = $message;
				}
			}
		}

		return $messages;

	}

	// Un carnet de quatre livraisons souscrit la veille, l'horloge au jour des livraisons
	private function subscribeCount(\selling\Customer $eCustomer = new \selling\Customer(), bool $paid = FALSE): Pass {

		$this->setClock(self::SUBSCRIBED);

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL] + ($paid ? $this->getPaid(self::SUBSCRIBED) : []), $eCustomer);

		$this->setClock(self::TODAY);

		return $ePass;

	}

	private function done(Pass $ePass, int $position): bool {
		return $this->runOpen(fn() => DeliveryLib::done($this->getPosition($ePass, $position)));
	}

	// Ce que `$selector` désigne dans la rangée « Reste dû » de la page d'une date
	private function findOwed(string $html, string $selector): \Dom\Element {
		return $this->findRendered($this->getRecordItems($html)['Reste dû'] ?? '', $selector);
	}

	private function getPosition(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	// La colonne « Reste à régler » du fichier de ces livraisons, une valeur par ligne, donc par produit
	private function getCsvOwed(array $ids): array {

		$action = $this->runCsv($ids);

		$this->assertTrue($action instanceof \CsvAction, get_class($action));

		return array_column(array_slice(new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($action), 1), 11);

	}

	// Résilié après sa livraison `$position`, faite
	private function cancelAfter(Pass $ePass, int $position): bool {
		return $this->runOpen(fn() => PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => $this->getPosition($ePass, $position)['id']])));
	}

	// La console de la structure : ce qu'elle prépare et le corps que sa vue en rend
	private function renderConsole(array $input): array {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id']] + $input);
	}

	private function postStatus(Offer $eOffer, string $status): \Action {

		return $this->runOpen(fn() => $this->runPage('pass/offer', 'doUpdateStatus', 'POST', [
			'id' => (string)$eOffer['id'],
			'status' => $status,
		]));

	}

}
?>

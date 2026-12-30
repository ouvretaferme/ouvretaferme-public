<?php
namespace pass;

/**
 * Ce que la page des abonnements d'une structure (`/ferme/{id}/abonnements`) montre dans l'onglet « Abonnés » :
 *
 * - chaque état et chaque règlement cherché dit sur ses lignes le client, ce qui lui reste à livrer, l'offre, la prochaine
 *   livraison ou la fin, et le règlement ou le geste ; « Reste dû » a une ligne par abonnement, avec son échéance, puis celles
 *   à venir dans un pli ;
 * - au téléphone, la somme de « Reste dû » et celle de « À rembourser » sont au bout du nom, et la seconde ne redit pas sur
 *   chaque ligne ce que sa tuile annonce déjà ;
 * - une tuile porte son montant quand elle en a un, sinon son nombre d'abonnements, et le garde marquée ; elle est éteinte à
 *   zéro, et en alerte pour une échéance en retard comme pour une somme à rembourser ;
 * - « À rembourser » compte et montre un abonnement résilié, et n'a pas de tuile sans lui ;
 * - « En cours » ne montre que ceux qui courent, « Terminés » et « Résiliés » le jour de la fin de chacun ;
 * - trois ans après sa fin, un abonnement est encore sous son état et sur la page de son offre, et sa ligne en dit l'année ;
 * - sans offre ni abonné, l'adresse d'une recherche ou d'un onglet ouvre l'accueil de la page, sans onglets ;
 * - toutes les offres archivées, « Nouvelle offre » reste sous « Offres », une seule fois ;
 * - une offre compte ses clients, une fois chacun, « En cours » et l'onglet « Abonnés » les abonnements ;
 * - le nombre de requêtes ne dépend ni du nombre d'abonnés, dans aucun onglet ni sur la page d'une offre, ni de ce qui est
 *   cherché ;
 * - un compte qui lit les ventes sans y écrire a les dates, leurs nombres et leurs montants, sans lien vers la page d'une date
 *   ni geste.
 *
 * Les montants dus sont dans `OwedFilter`, `OwedCard` et `WalletOwed`, les mots du règlement dans `PaymentCell`, les
 * renouvellements dans `Renew`, les dates dans `ConsoleDates`, la page d'une offre dans `OfferPage`, les onglets avec leurs
 * adresses dans `ConsoleTabs`, et ce que chaque critère laisse dans `ConsoleCriteria`.
 *
 * L'horloge est le lundi 30 novembre 2026.
 *
 * Lancement : dev/test package=pass file=Console
 */
class ConsoleTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-30';

	const COUNT = [
		'name' => 'Carnet du stand',
		'type' => Offer::COUNT,
		'deliveries' => 2,
		'price' => 20.0,
	];

	public function testOverpaidCanceled(): void {

		$this->setClock(self::TODAY);

		$eCustomer = $this->createCustomer('Luc', 'Morel');
		$eCustomerCanceled = $this->createCustomer('Rose', 'Blanc');

		$eOffer = $this->createOffer(self::COUNT);
		$this->subscribe($eOffer, ['startAt' => NULL] + $this->getPaid(self::TODAY), $eCustomer);
		$ePass = $this->subscribe($eOffer, ['startAt' => NULL] + $this->getPaid(self::TODAY), $eCustomerCanceled);

		$this->assertEquals([
			s("En cours") => ['2', 'abonnements', '', TRUE],
			s("Reste dû") => [\util\TextUi::money(0.0), '', 'muted', FALSE],
			s("À renouveler") => ['0', '', 'muted', FALSE],
		], $this->getConsoleViews($this->renderConsole()[1]), 'témoin : deux abonnés réglés, rien à rembourser');

		$this->cancelAfterFirst($ePass);

		// Sans PassLib : la résiliation se date de l'horloge de MySQL, que celle du test ne déplace pas
		Pass::model()->update($ePass, ['canceledAt' => self::TODAY.' 10:00:00']);

		[$data, $html] = $this->renderConsole(['due' => 'overpaid']);

		$this->assertEquals([$ePass['id']], $data->cPassOverpaid->getIds(), 'le résilié, et lui seul');
		$views = $this->getConsoleViews($html);

		$this->assertEquals(['1', 'abonnement', '', FALSE], $views[s("En cours")], '« En cours » ne compte que celui qui court');
		$this->assertEquals([\util\TextUi::money(10.0), '1 abonnement', 'warning', TRUE], $views[s("À rembourser")] ?? NULL, 'la tuile marquée dit la livraison réglée qu\'il n\'a pas prise, en alerte');
		$this->assertEquals([\util\TextUi::money(10.0), '1 abonnement', 'warning', FALSE], $this->getConsoleViews($this->renderConsole()[1])[s("À rembourser")] ?? NULL, 'et l\'est déjà sous « En cours »');

		$this->assertEquals([PassUi::url($ePass)], $this->getRowUrls($html), 'sa ligne mène à sa fiche');

		$this->assertEquals([
			'' => [NULL, [
				['Rose BLANC', '', 'Carnet du stand', s("Résilié le {value}", $this->getDayMonth(self::TODAY)), \util\TextUi::money(10.0), ''],
			]]
		], $this->getConsoleSections($html), 'la liste le nomme, avec son offre, sa fin et la somme');

		$this->assertEquals([[['Rose BLANC', 'Carnet du stand', 'Résilié le 30 nov.'], ['10,00 €'], []]], $this->getPhoneRows($html, 'pass-found'), 'au téléphone, la somme seule au bout du nom');
		$this->assertEquals(['10,00 € à rembourser'], $this->getPhoneRows($this->renderConsole(['filter' => 'canceled'])[1], 'pass-found')[0][1] ?? NULL, 'parmi les résiliés, elle dit ce qu\'elle est');

	}

	/**
	 * Le 22 décembre, deux abonnés en trois échéances n'ont rien réglé : celle du 8 est en retard, celle du jour à régler,
	 * celle du 5 janvier à venir. Le carnet du troisième, en une fois et sans livraison faite, est à régler depuis sa
	 * souscription, sans échéance.
	 */
	public function testOwedView(): void {

		$this->setClock(self::TODAY);

		$eCustomer = $this->createCustomer('Rose', 'Vidal');
		$eCustomerLarge = $this->createCustomer('Ana', 'Blanc');
		$eCustomerCount = $this->createCustomer('Luc', 'Morel');

		$instalments = ['startAt' => '2026-12-08', 'payments' => 3];

		$passes = [
			$this->subscribe($this->createOffer(), $instalments, $eCustomer),
			$this->subscribe($this->createOffer(['name' => 'Grand panier', 'price' => 60.0]), $instalments, $eCustomerLarge),
			$this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL], $eCustomerCount),
		];

		// Sans PassLib : la souscription se date de l'horloge de MySQL, que celle du test ne déplace pas
		foreach($passes as $ePass) {
			Pass::model()->update($ePass, ['createdAt' => self::TODAY.' 10:00:00']);
		}

		$this->setClock('2026-12-22');

		$html = $this->renderConsole(['due' => 'owed'])[1];

		// Une livraison en retard se dit deux fois, dans la table et sur la carte du téléphone
		$late = $this->getShortDate('2026-12-08');
		$next = s("{value} en retard", $late).' '.s("Livraison du {value} en retard", mb_lcfirst($late));

		$getOwed = fn(float $owed, float $late): string => s("{value} à régler", \util\TextUi::money($owed)).' '.s("dont {value} en retard", \util\TextUi::money($late)).' '.s("échéance du {value}", '08/12/2026');
		$dueAt = PassUi::getDate('2027-01-05');
		$getDue = fn(float $amount): array => [mb_ucfirst($dueAt).' '.s("échéance du {value}", $dueAt), \util\TextUi::money($amount)];

		$this->assertEquals([
			'' => [NULL, [
				['Ana BLANC', '6', 'Grand panier', $next, $getOwed(40.0, 20.0), ''],
				['Rose VIDAL', '6', 'Panier du décor', $next, $getOwed(20.0, 10.0), ''],
				['Luc MOREL', '2', 'Carnet du stand', s("À la demande"), s("{value} à régler", \util\TextUi::money(20.0)).' '.s("sans échéance"), ''],
			]],
			s("Échéances d'ici le {value}", \util\DateUi::textual('2027-01-21', \util\DateUi::DATE)).' 2' => [\util\TextUi::money(30.0), [
				['Ana BLANC', 'Grand panier', ...$getDue(20.0)],
				['Rose VIDAL', 'Panier du décor', ...$getDue(10.0)],
			]],
		], $this->getConsoleSections($html), 'un abonnement par ligne, le retard d\'abord, puis les échéances à venir et leur total');

		$this->assertEquals([
			['Ana BLANC', ['40,00 € à régler dont 20,00 € en retard échéance du 08/12/2026']],
			['Rose VIDAL', ['20,00 € à régler dont 10,00 € en retard échéance du 08/12/2026']],
			['Luc MOREL', ['20,00 € à régler sans échéance']],
		], array_map(fn(array $row) => [$row[0][0], $row[1]], $this->getPhoneRows($html, 'pass-found')), 'au téléphone, la somme et son échéance au bout du nom');

		$this->assertFalse($this->findRendered($html, '.util-fold:has(.pass-dues)')->classList->contains('util-fold-open'), 'repliées tant qu\'autre chose est dû');

		$this->assertEquals([\util\TextUi::money(80.0), '3 abonnements', 'warning', TRUE], $this->getConsoleViews($html)[s("Reste dû")], 'la tuile dit les trois, sans l\'échéance à venir, en alerte pour le retard');

	}

	/** Un abonné dont l'unique échéance est à venir : « Reste dû » n'a que le pli, ouvert, et sa tuile dit zéro. */
	public function testOwedViewNextOnly(): void {

		$this->setClock(self::TODAY);

		$this->subscribe($this->createOffer(), ['startAt' => '2026-12-08'], $this->createCustomer('Rose', 'Vidal'));

		$html = $this->renderConsole(['due' => 'owed'])[1];
		$dueAt = PassUi::getDate('2026-12-08');

		$this->assertEquals([
			s("Échéances d'ici le {value}", \util\DateUi::textual('2026-12-30', \util\DateUi::DAY_MONTH)).' 1' => [\util\TextUi::money(30.0), [
				['Rose VIDAL', 'Panier du décor', mb_ucfirst($dueAt).' '.s("échéance du {value}", $dueAt), \util\TextUi::money(30.0)],
			]],
		], $this->getConsoleSections($html), 'l\'échéance à venir, seule');

		$this->assertTrue($this->findRendered($html, '.util-fold:has(.pass-dues)')->classList->contains('util-fold-open'), 'dans son pli ouvert');
		$this->assertEquals([\util\TextUi::money(0.0), '', '', TRUE], $this->getConsoleViews($html)[s("Reste dû")], 'elle n\'est pas encore une dette');

	}

	/** Deux paniers de deux livraisons, le 10 décembre : l'un est terminé, l'autre a encore celle du jour à livrer. */
	public function testRenewView(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();

		$eCustomer = $this->createCustomer('Rose', 'Vidal');
		$eCustomerClosed = $this->createCustomer('Luc', 'Morel');

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 2, 'weekday' => 4, 'price' => 20.0]);
		$ePass = $this->subscribe($eOffer, ['startAt' => '2026-12-03'], $eCustomer);
		$ePassClosed = $this->subscribe($eOffer, ['startAt' => '2026-12-03'], $eCustomerClosed);

		$this->setClock('2026-12-03');
		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : la première livraison faite');

		$this->setClock('2026-12-10');
		$this->done($ePassClosed);

		$read = function(): array {

			$html = $this->renderConsole(['filter' => 'renew'])[1];
			preg_match_all('/href="([^"]*&from=\d+)"/', $html, $urls);

			$this->assertEquals(['2', 'abonnements', '', TRUE], $this->getConsoleViews($html)[s("À renouveler")], 'la tuile compte les deux');

			return [$this->getConsoleSections($html), $urls[1]];

		};

		$last = $this->getShortDate('2026-12-10');
		$late = s("{value} en retard", \util\TextUi::money(20.0));

		$getExpected = fn(string $gesture): array => [
			'' => [NULL, [
				['Luc MOREL', '', 'Panier du jeudi', s("Terminé le {value}", '10/12/2026'), $late, $gesture, ''],
				['Rose VIDAL', '1', 'Panier du jeudi', $last.' '.s("dernière livraison le {value}", mb_lcfirst($last)), $late, $gesture, ''],
			]]
		];

		$this->assertEquals([$getExpected(s("Renouveler l'abonnement")), [PassUi::urlRenew($ePassClosed), PassUi::urlRenew($ePass)]], $read(), 'chaque ligne dit la fin de l\'abonnement, et son bouton le renouvelle');

		// Sans build() : une structure école est posée par le groupe qui l'affilie, aucun formulaire ne propose cette valeur
		\structure\Structure::model()->update($this->eStructure, ['producerType' => \structure\Structure::SCHOOL]);

		$this->runAsReader(fn() => $this->assertEquals([$getExpected(''), []], $read(), 'un compte qui lit sans écrire a les lignes, sans le bouton'));

	}

	/** Un carnet souscrit du jour, qui n'est pas réglé : la somme est due sans être en retard. */
	public function testOwedTileNotLate(): void {

		$this->setClock(self::TODAY);

		$eCustomer = $this->createCustomer('Luc', 'Morel');
		$this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL], $eCustomer);

		$owed = [\util\TextUi::money(20.0), '1 abonnement', ''];

		$this->assertEquals([...$owed, FALSE], $this->getConsoleViews($this->renderConsole()[1])[s("Reste dû")], 'la tuile dit la somme, sans alerte');

		$html = $this->renderConsole(['due' => 'owed'])[1];

		$this->assertEquals([[...$owed, TRUE], FALSE], [$this->getConsoleViews($html)[s("Reste dû")], $this->getConsoleViews($html)[s("En cours")][3]], 'marquée, elle est la seule à l\'être');

	}

	/** Sans offre ni abonné, la page n'a pas d'onglets : l'adresse d'une recherche ou d'un onglet y ouvre l'accueil. */
	public function testViewsWithoutOffer(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();

		$start = s("Vos clients s'abonnent pour plusieurs livraisons. Vous suivez ce qu'il reste à livrer et à régler.");

		[$data, $html] = $this->renderConsole();

		$this->assertDecorPresent($data->withTabs === FALSE, 'une structure sans offre ni abonné');
		$this->assertTrue(str_contains($html, $start), 'témoin : l\'accueil');

		foreach([
			...array_map(fn(string $filter) => ['filter' => $filter], PassSetting::FILTERS),
			...array_map(fn(string $due) => ['due' => $due], PassSetting::DUES),
			['search' => 'Vidal'], ['tab' => 'deliveries'], ['tab' => 'offers'], ['tab' => NULL]
		] as $input) {

			$html = $this->renderConsole($input)[1];

			$this->assertEquals([TRUE, [], []], [str_contains($html, $start), $this->getConsoleTabs($html), $this->getConsoleViews($html)], json_encode($input).' : l\'accueil, sans onglets ni tuiles');

		}

		$this->createOffer(self::COUNT);

		$emptySearch = s("Aucun abonnement pour cette recherche");

		foreach([
			[[], s("Aucun abonnement en cours")],
			[['filter' => 'running'], s("Aucun abonnement en cours")],
			[['due' => 'owed'], $emptySearch],
			[['filter' => 'renew'], $emptySearch],
		] as [$input, $empty]) {

			[$data, $html] = $this->renderConsole($input);

			$this->assertEquals([$input, TRUE, 3, '0'], [$data->search->toArray(), str_contains($html, $empty), count($this->getConsoleTabs($html)), $this->getConsoleViews($html)[s("En cours")][0]], 'témoin, une offre sans abonné, '.json_encode($input).' : la page dit qu\'il n\'y a personne, sous ses tuiles et ses onglets');

		}

	}

	/** Une offre archivée, dont le seul abonné, résilié, est à rembourser : « Offres » n'a plus d'offre en cours à montrer. */
	public function testCreateAllArchived(): void {

		$this->setClock(self::TODAY);
		$this->setContracts();

		$eCustomer = $this->createCustomer('Rose', 'Vidal');
		$eOffer = $this->createOffer(self::COUNT);
		$this->cancelAfterFirst($this->subscribe($eOffer, ['startAt' => NULL] + $this->getPaid(self::TODAY), $eCustomer));

		$create = 'href="'.OfferUi::urlCreate($this->eStructure).'"';

		$read = function(array $input) use($create): array {

			[, $html, $template] = $this->renderConsole($input);

			return [substr_count($template->mainTitle, $create), substr_count($html, $create)];

		};

		$this->assertEquals([1, 0], $read(['tab' => 'offers']), 'témoin, l\'offre active : « Nouvelle offre » en tête de page');

		// Sans OfferLib : seul compte le statut que l'archivage laisse
		Offer::model()->update($eOffer, ['status' => Offer::ARCHIVED]);

		$this->assertEquals([0, 1], $read(['tab' => 'offers']), 'archivée : dans l\'accueil, et pas une seconde fois en tête');

		foreach([['tab' => 'passes'], ['due' => 'overpaid'], ['filter' => 'canceled']] as $input) {
			$this->assertEquals([0, 0], $read($input), json_encode($input).' : « Abonnés » n\'ajoute pas d\'offre');
		}

	}

	/** Une abonnée en cours, une qui a tout reçu et un qui a résilié, tous sans règlement. */
	public function testEndedLists(): void {

		$this->setClock(self::TODAY);

		$customers = [
			'en cours' => $this->createCustomer('Rose', 'Vidal'),
			'terminé' => $this->createCustomer('Ana', 'Blanc'),
			'résilié' => $this->createCustomer('Luc', 'Morel'),
		];

		$eOffer = $this->createOffer(self::COUNT);
		$passes = array_map(fn(\selling\Customer $eCustomer) => $this->subscribe($eOffer, ['startAt' => NULL], $eCustomer), $customers);

		$this->assertEquals(3, count($this->getRowUrls($this->renderConsole()[1])), 'témoin : tous en cours');

		$this->done($passes['terminé']);
		$this->cancelAfterFirst($passes['résilié']);

		// Sans PassLib : la résiliation se date de l'horloge de MySQL, que celle du test ne déplace pas
		Pass::model()->update($passes['résilié'], ['canceledAt' => self::TODAY.' 10:00:00']);

		$this->assertEquals(
			['en cours' => Pass::ACTIVE, 'terminé' => Pass::CLOSED, 'résilié' => Pass::CANCELED],
			array_map(fn(Pass $ePass) => PassLib::getById($ePass['id'])['status'], $passes),
			'décor : un de chaque état'
		);

		$this->assertEquals([PassUi::url($passes['en cours'])], $this->getRowUrls($this->renderConsole()[1]), '« En cours » ne montre que celle qui court');

		$getHeads = fn(array $input): array => array_map(self::readElement(...), iterator_to_array(self::parseRendered($this->renderConsole($input)[1])->querySelectorAll('.pass-found > .util-table-head > div'), FALSE));

		$this->assertEquals([
			[s("Client"), s("À livrer"), s("Offre"), s("Prochaine livraison"), s("Règlement"), ''],
			[s("Client"), s("Offre"), s("Fin"), s("Règlement"), ''],
			[s("Client"), s("À livrer"), s("Offre"), s("Résiliation"), s("Règlement"), ''],
		], [$getHeads([]), $getHeads(['filter' => 'closed']), $getHeads(['filter' => 'canceled'])], 'la colonne dit la prochaine livraison, la fin ou la résiliation');

		$this->assertEquals([
			'' => [NULL, [
				['Ana BLANC', 'Carnet du stand', s("Terminé le {value}", '30/11/2026'), s("{value} à régler", \util\TextUi::money(20.0)), ''],
			]]
		], $this->getConsoleSections($this->renderConsole(['filter' => 'closed'])[1]), '« Terminés » dit la dernière livraison et ce qui est dû, sans colonne « À livrer »');

		$this->assertEquals([
			'' => [NULL, [
				['Luc MOREL', '', 'Carnet du stand', s("Résilié le {value}", '30/11/2026'), s("{value} à régler", \util\TextUi::money(10.0)), ''],
			]]
		], $this->getConsoleSections($this->renderConsole(['filter' => 'canceled'])[1]), '« Résiliés » dit le jour de la résiliation');

		$this->done($passes['en cours']);

		[$data, $html] = $this->renderConsole();

		$this->assertEquals([0, [], TRUE], [$data->cPass->count(), $this->getConsoleSections($html), str_contains($html, s("Aucun abonnement en cours"))], 'plus personne en cours : la page le dit, sans liste');

	}

	/** Quatre abonnements finis le 1er décembre 2026, lus trois ans plus tard : les listes où chacun a sa ligne. */
	public function testEndedLongAgo(): void {

		$this->setClock(self::TODAY);

		$expected = [
			'terminé, soldé' => ['closed', 'offer'],
			'terminé, qui doit' => ['owed', 'closed', 'offer'],
			'terminé, à rembourser' => ['overpaid', 'closed', 'offer'],
			'résilié, qui doit' => ['owed', 'canceled', 'offer'],
		];

		$eOffer = $this->createOffer(self::COUNT);
		$passes = [];

		foreach(array_keys($expected) as $position => $case) {
			$passes[$case] = $this->subscribe($eOffer, ['startAt' => NULL] + (str_ends_with($case, 'qui doit') ? [] : $this->getPaid(self::TODAY)), $this->createCustomer('Client', 'Numéro '.$position));
		}

		$eDeliveryCanceled = $this->getDeliveries($passes['terminé, à rembourser'])->last();
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($eDeliveryCanceled)), 'décor : une livraison réglée annulée');

		$this->setClock('2026-12-01');

		foreach(['terminé, soldé', 'terminé, qui doit', 'terminé, à rembourser'] as $case) {
			$this->done($passes[$case]);
		}

		$this->cancelAfterFirst($passes['résilié, qui doit']);

		// Sans PassLib : la résiliation se date de l'horloge de MySQL, que celle du test ne déplace pas
		Pass::model()->update($passes['résilié, qui doit'], ['canceledAt' => '2026-12-01 10:00:00']);

		$this->setClock('2029-12-02');

		$urls = array_map(fn(array $input) => $this->getRowUrls($this->renderConsole($input)[1]), [
			'running' => [],
			'owed' => ['due' => 'owed'],
			'renew' => ['filter' => 'renew'],
			'overpaid' => ['due' => 'overpaid'],
			'closed' => ['filter' => 'closed'],
			'canceled' => ['filter' => 'canceled'],
		]);

		[$data, $html] = $this->renderOfferPage($eOffer);

		$urls['offer'] = $data->cPassEnded->makeArray(fn(Pass $ePass) => PassUi::url($ePass));

		$this->assertEquals($expected, array_map(fn(Pass $ePass) => array_keys(array_filter($urls, fn(array $urls) => in_array(PassUi::url($ePass), $urls, TRUE))), $passes), 'chacun sous son état, son règlement et son offre');
		$this->assertEquals(4, count($this->getListRows($html, 'pass-subscribers-ended')), 'et la page de l\'offre a une ligne pour les quatre');

		[$data, $html] = $this->renderConsole(['due' => 'owed']);

		$this->assertEquals([30.0, 2], [$data->owed['total'], $data->owed['passes']], 'le montant de « Reste dû » compte les deux qui doivent, 20 € et 10 €');

		$ends = array_column($this->getListRows($html, 'pass-found'), 3, 0);
		ksort($ends);

		$date = $this->getDayMonth('2026-12-01')."\u{A0}2026";

		$this->assertEquals(['Client NUMÉRO 1' => s("Terminé le {value}", $date), 'Client NUMÉRO 3' => s("Résilié le {value}", $date)], $ends, 'et leurs lignes disent l\'année de leur fin');

	}

	/** Un client qui a pris le carnet suivant avant la fin du sien, un second client, et un troisième qui a fini deux carnets. */
	public function testCustomersCounted(): void {

		$this->setClock(self::TODAY);

		$eCustomerTwice = $this->createCustomer('Rose', 'Vidal');
		$eCustomerOnce = $this->createCustomer('Ana', 'Blanc');
		$eCustomerEnded = $this->createCustomer('Luc', 'Morel');

		$eOffer = $this->createOffer(self::COUNT);

		$ePass = $this->subscribe($eOffer, ['startAt' => NULL], $eCustomerTwice);
		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : il ne lui reste qu\'une livraison');
		$this->subscribe($eOffer, ['startAt' => NULL], $eCustomerTwice);

		$this->subscribe($eOffer, ['startAt' => NULL], $eCustomerOnce);

		$this->done($this->subscribe($eOffer, ['startAt' => NULL], $eCustomerEnded));
		$this->done($this->subscribe($eOffer, ['startAt' => NULL], $eCustomerEnded));

		[$data, $html] = $this->renderConsole();

		$this->assertEquals([3, 2], [$data->cPass->count(), $data->cPassFound->count() - $data->cPass->count()], 'décor : trois abonnements en cours, deux terminés');
		$this->assertEquals(['3', 'abonnements', '', TRUE], $this->getConsoleViews($html)[s("En cours")], '« En cours » compte les abonnements');
		$this->assertEquals('3', $this->getConsoleTabs($html)[s("Abonnés")][2], 'et l\'onglet aussi');

		$this->assertEquals([['Carnet du stand', '2']], array_map(fn(array $row) => array_slice($row, 0, 2), $this->getListRows($this->renderConsole(['tab' => 'offers'])[1], 'pass-offers-list')), 'la ligne de l\'offre, ses clients');

		$owed = $this->renderConsole(['due' => 'owed', 'date' => self::TODAY])[0]->owed;

		$this->assertEquals(3, $owed['passes'], 'trois des abonnements livrés ce jour doivent, dont deux du même abonné');

		$panel = $this->renderPanel('pass/offer', 'update', ['id' => (string)$eOffer['id']]);

		$this->assertTrue(str_contains($panel, p("L'abonné en cours garde son prix, son contenu et ses échéances. Le changement vaut pour les prochains abonnés et les renouvellements.", "Les {value} abonnés en cours gardent leur prix, leur contenu et leurs échéances. Le changement vaut pour les prochains abonnés et les renouvellements.", 2)), '« Modifier l\'offre » dit les mêmes deux abonnés');

	}

	/** Chaque client a un abonnement en cours, qui doit une échéance, et un terminé. */
	public function testQueriesStable(): void {

		$this->setClock(self::TODAY);

		$customers = [];

		for($position = 1; $position <= 12; $position++) {
			$customers[] = $this->createCustomer('Client', 'Numéro '.$position);
		}

		$eOffer = $this->createOffer();
		$eOfferEnded = $this->createOffer(['deliveries' => 1] + self::COUNT);

		$subscribe = function(array $customers) use($eOffer, $eOfferEnded): void {

			foreach($customers as $eCustomer) {
				$this->subscribe($eOffer, ['payments' => 3], $eCustomer);
				$this->done($this->subscribe($eOfferEnded, ['startAt' => NULL], $eCustomer));
			}

		};

		$renders = [
			'Livraisons' => fn() => $this->renderConsole(['tab' => 'deliveries']),
			'Abonnés' => fn() => $this->renderConsole(),
			'quatre critères' => fn() => $this->renderConsole(['search' => 'client', 'filter' => 'closed', 'due' => 'owed', 'offers' => (string)$eOfferEnded['id']]),
			'Terminés' => fn() => $this->renderConsole(['filter' => 'closed']),
			'Offres' => fn() => $this->renderConsole(['tab' => 'offers']),
			'une offre' => fn() => $this->renderOfferPage($eOffer),
			'une offre terminée' => fn() => $this->renderOfferPage($eOfferEnded),
		];

		// Une première fois sans compter : la page y remplit les caches qui durent d'une requête à l'autre
		$count = function() use($renders): array {

			$datas = array_map(fn(\Closure $render) => $render()[0], $renders);

			return [
				[$datas['Abonnés']->cPass->count(), $datas['quatre critères']->cPassSearch->count(), $datas['Terminés']->cPassSearch->count(), array_sum(array_column($datas['Livraisons']->dates, 'open'))],
				array_map($this->countQueries(...), $renders)
			];

		};

		$subscribe(array_slice($customers, 0, 3));
		[$passes, $queries] = $count();

		$this->assertEquals([3, 3, 3, 18], $passes, 'décor : trois en cours, avec six livraisons à faire chacun, et trois terminés, qui répondent aux quatre critères');
		$this->assertEquals([$queries['Abonnés'], $queries['Abonnés']], [$queries['quatre critères'], $queries['Terminés']], 'la recherche n\'ajoute aucune requête');

		$subscribe(array_slice($customers, 3));
		[$passes, $queriesAfter] = $count();

		$this->assertEquals([12, 12, 12, 72], $passes, 'décor : douze de chaque');
		$this->assertEquals($queries, $queriesAfter, 'autant de requêtes, onglet par onglet');

	}

	/** Une structure école, lue par un compte qui n'en est pas membre. */
	public function testReaderWithoutGesture(): void {

		$dates = ['2026-12-01', '2026-12-03', '2026-12-08', '2026-12-10', '2026-12-15'];

		$this->setClock('2026-11-29');
		$this->setContracts();

		$eCustomer = $this->createCustomer('Rose', 'Blanc');

		$eOffer = $this->createOffer([
			'deliveries' => count($dates),
			'frequency' => NULL,
			'weekday' => NULL,
			'dates' => $dates,
		]);
		$this->subscribe($eOffer, [], $eCustomer);

		$eOfferClosed = $this->createOffer(['name' => 'Panier du samedi', 'weekday' => 6]);
		$this->assertTrue(DeliveryLib::closeDate(new \Collection([$eOfferClosed['id'] => $eOfferClosed]), '2026-12-05'), 'décor : un samedi fermé');

		$this->setClock(self::TODAY);

		$hasLink = fn(string $html, string $url): bool => array_any(
			iterator_to_array(self::parseRendered($html)->querySelectorAll('a[href]'), FALSE),
			fn(\Dom\Element $link) => $link->getAttribute('href') === $url
		);

		// Les gestes de chaque offre, dans sa roue de l'onglet puis en disques sur sa page
		$getGestures = function(string $html, Offer $e) use($hasLink): array {

			$getUrl = fn(string $gesture): string => '/pass/delivery:'.$gesture.'?structure='.$this->eStructure['id'].'&offer='.$e['id'];

			return array_map(fn(string $url) => $hasLink($html, $url), ['ajouter' => PassUi::urlCreate($e), 'fermer' => $getUrl('closeDate'), 'rouvrir' => $getUrl('reopenDate'), 'modifier' => OfferUi::urlUpdate($e)]);

		};

		$read = function() use($getGestures, $eOffer, $eOfferClosed): array {

			$htmlDates = $this->renderConsole(['tab' => 'deliveries'])[1];
			$htmlOffers = $this->renderConsole(['tab' => 'offers'])[1];
			$htmlOffer = $this->renderOfferPage($eOfferClosed)[1];

			return [
				'dates' => array_map(fn(array $row) => array_slice($row, 1, 3), $this->getListRows($htmlDates, 'pass-dates')),
				'date fermée' => $this->readRecordItem($htmlOffer, s("Date fermée")),
				'liens des dates' => substr_count($htmlDates, '/livraisons/'),
				'lien de la date fermée' => substr_count($htmlOffer, '/livraisons/'),
				'roues' => [$getGestures($htmlOffers, $eOffer), $getGestures($htmlOffers, $eOfferClosed)],
				'disques' => $getGestures($htmlOffer, $eOfferClosed),
			];

		};

		$gestures = ['ajouter' => TRUE, 'fermer' => TRUE, 'rouvrir' => TRUE, 'modifier' => TRUE];
		$nothing = array_fill_keys(array_keys($gestures), FALSE);

		$expected = [
			'dates' => array_map(fn(string $date) => [$this->getShortDate($date), '1', \util\TextUi::money(6.0).' '.s("TTC")], $dates),
			'date fermée' => self::readRendered(mb_ucfirst(PassUi::getDate('2026-12-05'))),
		];

		$this->assertEquals($expected + [
			'liens des dates' => 5,
			'lien de la date fermée' => 1,
			'roues' => [array_replace($gestures, ['rouvrir' => FALSE]), $gestures],
			'disques' => $gestures,
		], $read(), 'témoin : l\'administrateur a un lien par date et un sur la date fermée, et rouvre une date de la seule offre qui en a fermé une');

		// Sans build() : une structure école est posée par le groupe qui l'affilie, aucun formulaire ne propose cette valeur
		\structure\Structure::model()->update($this->eStructure, ['producerType' => \structure\Structure::SCHOOL]);

		$this->runAsReader(function() use($read, $expected, $nothing) {

			$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

			$this->assertEquals([TRUE, FALSE], [$eStructure->canSelling(), $eStructure->canWriteSelling()], 'témoin : le compte lit les ventes sans y écrire');
			$this->assertEquals($expected + [
				'liens des dates' => 0,
				'lien de la date fermée' => 0,
				'roues' => [$nothing, $nothing],
				'disques' => $nothing,
			], $read(), 'les dates, leurs nombres et leurs montants, sans lien ni geste');

		});

	}

	// L'onglet « Abonnés » si `$input` n'en nomme pas un autre
	private function renderConsole(array $input = []): array {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id']] + $input + ['tab' => 'passes']);
	}

	private function done(Pass $ePass): void {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['status'] === Delivery::PLANNED) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
		}

	}

	private function cancelAfterFirst(Pass $ePass): void {

		$eDelivery = $this->getDeliveries($ePass)->first();

		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : première livraison faite');
		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $eDelivery['id']])), 'décor : résilié');

	}

}
?>

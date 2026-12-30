<?php
namespace pass;

/**
 * Les trois onglets de la page des abonnements (`/ferme/{id}/abonnements`), « Livraisons », « Abonnés » et « Offres » :
 *
 * - l'adresse nue ouvre « Livraisons », ou « Offres » sans aucune date ; une adresse qui cherche un client, un état, un
 *   règlement ou une offre ouvre « Abonnés », où « À rembourser » et « Débits à confirmer » ne se cherchent plus quand il n'y
 *   a personne ; une valeur inconnue, un critère reçu en tableau et un nom sans lettre ni chiffre ne cherchent rien, un
 *   nom trop long se coupe, et `offer` mène à la page de l'offre ;
 * - « Reste dû » d'une date est une page sans onglets, qui ramène à la page de la date ;
 * - la fiche d'un abonnement ramène sous « Abonnés », avec tout ce qui y était cherché, ou à la page de son offre, « Nouvelle
 *   offre » sous « Offres », la page d'une date sous « Livraisons », et l'ajout de plusieurs abonnés mène à la page de leur
 *   offre ;
 * - chaque onglet dit son compte, quel que soit l'onglet ouvert : les livraisons en retard, qui partent avec la dernière, les
 *   abonnements en cours et les offres de sa liste, dont les archivées qui ont un abonné en cours ;
 * - un onglet ne lit pas ce que les autres montrent : ni les abonnés et leurs échéances hors de « Abonnés », ni les dates à
 *   venir et ce qu'il faut y préparer hors de « Livraisons », ni les boutiques hors de « Offres » ;
 * - « Nouvelle offre » est en tête sous « Offres » seulement ;
 * - toutes les offres terminées, la page garde ses onglets tant qu'il lui reste un abonnement, et « Livraisons » dit qu'il
 *   n'y en a aucune.
 *
 * Les tuiles et la page sans offre ni abonné sont dans `Console`, ce que chaque critère laisse dans `ConsoleCriteria`, les
 * dates dans `ConsoleDates`, la page d'une offre dans `OfferPage`, l'offre créée dans `OfferCreateTunnel`, l'offre archivée ou
 * réactivée dans `OfferUpdate`.
 *
 * L'horloge est le samedi 5 décembre 2026. L'offre livre chaque jeudi, et ses deux abonnés, à partir du 3 décembre, ont
 * chacun une livraison en retard et trois à venir.
 *
 * Lancement : dev/test package=pass file=ConsoleTabs
 */
class ConsoleTabsTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-12-05';
	const LATE = '2026-12-03';

	const COUNT = [
		'name' => 'Carnet du stand',
		'type' => Offer::COUNT,
		'deliveries' => 2,
		'price' => 20.0,
	];

	public function testAddress(): void {

		[$eOffer] = $this->subscribeThursday();

		$deliveries = ['deliveries', [], [s("Livraisons")]];
		$getPasses = fn(array $search): array => ['passes', $search, [s("Abonnés")]];

		foreach([
			'nue' => [[], $deliveries],
			'tab=deliveries' => [['tab' => 'deliveries'], $deliveries],
			'tab=passes' => [['tab' => 'passes'], $getPasses([])],
			'tab=offers' => [['tab' => 'offers'], ['offers', [], [s("Offres")]]],
			'onglet inconnu' => [['tab' => 'dates'], $deliveries],
			'reste dû' => [['due' => 'owed'], $getPasses(['due' => 'owed'])],
			'à renouveler' => [['filter' => 'renew'], $getPasses(['filter' => 'renew'])],
			'terminés, sans aucun' => [['filter' => 'closed'], $getPasses(['filter' => 'closed'])],
			'à rembourser, sans personne' => [['due' => 'overpaid'], $getPasses([])],
			'débits à confirmer, sans aucun' => [['due' => 'debits'], $getPasses([])],
			'terminés à rembourser, sans personne' => [['filter' => 'closed', 'due' => 'overpaid'], $getPasses(['filter' => 'closed'])],
			'état et règlement' => [['filter' => 'closed', 'due' => 'owed'], $getPasses(['filter' => 'closed', 'due' => 'owed'])],
			'état inconnu' => [['filter' => 'ended'], $deliveries],
			'état inconnu, sous les abonnés' => [['tab' => 'passes', 'filter' => 'ended'], $getPasses([])],
			'règlement donné pour un état' => [['tab' => 'passes', 'filter' => 'owed'], $getPasses([])],
			'règlement inconnu' => [['due' => 'closed'], $deliveries],
			'offre illisible' => [['offers' => 'panier'], $deliveries],
			'reste dû d\'une date' => [['due' => 'owed', 'date' => self::LATE], ['passes', ['due' => 'owed'], []]],
			'date seule' => [['date' => self::LATE], $deliveries],
			'recherche' => [['search' => 'Vidal'], $getPasses(['search' => 'Vidal'])],
			'recherche vide' => [['search' => ''], $deliveries],
			'recherche sans lettre ni chiffre' => [['search' => '??'], $deliveries],
			'recherche sans lettre ni chiffre, et reste dû' => [['search' => '??', 'due' => 'owed'], $getPasses(['due' => 'owed'])],
			'recherche trop longue' => [['search' => str_repeat('é', PassSetting::SEARCH_LENGTH_MAX + 50)], $getPasses(['search' => str_repeat('é', PassSetting::SEARCH_LENGTH_MAX)])],
			'recherche en tableau' => [['search' => ['Vidal']], $deliveries],
			'état en tableau' => [['filter' => ['closed']], $deliveries],
			'règlement en tableau' => [['due' => ['owed']], $deliveries],
			'offre en tableau' => [['offers' => [(string)$eOffer['id']]], $deliveries],
			'recherche sous un autre onglet' => [['tab' => 'offers', 'search' => 'Vidal'], $getPasses(['search' => 'Vidal'])],
			'règlement sous un autre onglet' => [['tab' => 'deliveries', 'due' => 'owed'], $getPasses(['due' => 'owed'])],
		] as $case => [$input, $expected]) {

			[$data, $html] = $this->renderConsole($input);

			$open = array_keys(array_filter($this->getConsoleTabs($html), fn(array $tab) => $tab[1]));

			$this->assertEquals($expected, [$data->tab, $data->search->toArray(), $open], $case);

		}

	}

	/** Chaque valeur de `PassSetting::FILTERS` et de `PassSetting::DUES` se rend, avec ou sans abonné. */
	public function testEveryFilter(): void {

		[, $cPass] = $this->subscribeThursday();

		$this->setClock('2026-12-24');

		foreach($this->getDeliveries($cPass->first()) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
		}

		$read = fn(string $name, array $values): array => array_map(fn(string $value) => $this->renderConsole([$name => $value])[0]->search->get($name), $values);

		$this->assertEquals(PassSetting::FILTERS, $read('filter', PassSetting::FILTERS), 'chaque état se cherche, même sans personne');
		$this->assertEquals(['owed', NULL, NULL], $read('due', PassSetting::DUES), 'et « Reste dû » seul, sans personne à rembourser ni débit à confirmer');

	}

	/** L'adresse gardée d'avant la page d'une offre : la console n'a plus de volet à y ouvrir. */
	public function testOfferAddress(): void {

		[$eOffer] = $this->subscribeThursday();

		$open = fn(array $input): array => $this->describeAction($this->runOpen(fn() => $this->runPage('pass/index', '/ferme/{id}/abonnements', 'GET', ['id' => (string)$this->eStructure['id']] + $input)));

		foreach([[], ['tab' => 'offers'], ['tab' => 'offers', 'search' => 'Vidal']] as $input) {
			$this->assertEquals([\RedirectAction::class, OfferUi::url($eOffer)], array_slice($open(['offer' => (string)$eOffer['id']] + $input), 0, 2), json_encode($input).' : l\'adresse mène à la page de l\'offre');
		}

		$this->assertEquals('deliveries', $this->renderConsole(['offer' => ''])[0]->tab, 'sans offre nommée, la page s\'ouvre');

	}

	/** Chaque onglet mène aux trois, et « Nouvelle offre » n'est en tête que sous « Offres ». */
	public function testTabsLead(): void {

		$this->subscribeThursday();

		$create = 'href="'.OfferUi::urlCreate($this->eStructure).'"';
		$expected = [s("Livraisons") => 'deliveries', s("Abonnés") => 'passes', s("Offres") => 'offers'];

		foreach($expected as $from => $tab) {

			[$data, $html, $template] = $this->renderConsole(['tab' => $tab]);

			$this->assertEquals([$tab, $expected], [$data->tab, array_map(fn(array $link) => $this->openUrl($link[0])[0]->tab, $this->getConsoleTabs($html))], $from.' : les trois onglets, dans cet ordre, chacun à son adresse');
			$this->assertEquals($tab === 'offers', str_contains($template->mainTitle, $create), $from.' : « Nouvelle offre » en tête sous « Offres » seulement');

		}

	}

	/** « Reste dû » d'une date, une page à elle, qui ramène à celle de la date. */
	public function testOwedDatePage(): void {

		$this->subscribeThursday();

		[$data, $html, $template] = $this->renderConsole(['due' => 'owed', 'date' => self::LATE]);

		$this->assertEquals([self::LATE, [], []], [$data->owedDate, $this->getConsoleTabs($html), $this->getConsoleViews($html)], 'la date, sans onglets ni tuiles');
		$this->assertEquals(s("Reste dû le {value}", PassUi::getDate(self::LATE)), self::readElement($this->findRendered($template->mainTitle, 'h1')), 'son titre la nomme');
		$this->assertEquals(DeliveryUi::urlDate($this->eStructure, self::LATE), $this->findRendered($template->mainTitle, '.util-page-header-back')->getAttribute('href'), 'et son retour ramène à sa page');

	}

	/** Un carnet, livré à la demande, n'a pas de date : l'adresse nue ouvre les offres, et l'onglet demandé dit qu'il est vide. */
	public function testNoDate(): void {

		$this->setClock(self::TODAY);

		$eCustomer = $this->createCustomer('Rose', 'Vidal');
		$eOffer = $this->createOffer(self::COUNT);
		$ePass = $this->subscribe($eOffer, ['startAt' => NULL], $eCustomer);

		$empty = s("Aucune date de livraison à venir.");

		// La page à son adresse nue, puis l'onglet « Livraisons » qu'elle ouvre
		$read = function() use($empty): array {

			[$data, $html] = $this->renderConsole();
			[$dataDates, $htmlDates] = $this->openUrl($this->getConsoleTabs($html)[s("Livraisons")][0]);

			return [
				[$data->tab, str_contains($html, $empty)],
				[$dataDates->tab, str_contains($htmlDates, $empty), count($this->getConsoleTabs($htmlDates))],
			];

		};

		$this->assertEquals([['offers', FALSE], ['deliveries', TRUE, 3]], $read(), 'l\'adresse nue ouvre « Offres », et « Livraisons » s\'ouvre, vide');

		// Seul l'abonné à retrouver garde la page
		$this->endAndArchive($ePass);

		$this->assertEquals([['offers', FALSE], ['deliveries', TRUE, 3]], $read(), 'sans offre en cours, les trois onglets s\'ouvrent encore');

	}

	/** Un carnet de 20 € jamais réglé, seul abonnement d'une offre archivée, fini depuis plus d'un an. */
	public function testOwedLongAgo(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL], $this->createCustomer('Rose', 'Vidal'));

		$this->endAndArchive($ePass);

		$this->setClock('2028-01-10');

		$this->assertEquals([3, 'passes', [PassUi::url($ePass)]], $this->readSearch(['due' => 'owed']), 'il est sous « Reste dû »');
		$this->assertEquals([3, 'passes', []], $this->readSearch(['tab' => 'passes']), 'et n\'est pas « En cours »');

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->assertEquals([3, 'passes', []], $this->readSearch(['due' => 'owed']), 'marqué « Ne sera pas payé », il ne doit plus rien');
		$this->assertEquals([3, 'passes', [PassUi::url($ePass)]], $this->readSearch(['filter' => 'closed']), 'et les onglets restent, pour le retrouver sous « Terminés »');

	}

	/** Le même carnet, réglé en entier, dont la seconde livraison a été annulée : il reste 10 € à rembourser. */
	public function testOverpaidLongAgo(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL] + $this->getPaid(self::TODAY), $this->createCustomer('Rose', 'Vidal'));
		$eDelivery = $this->getDeliveries($ePass)->last();

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($eDelivery)), 'décor : la seconde livraison annulée');

		$this->endAndArchive($ePass);

		$this->setClock('2028-01-10');

		$this->assertEquals([3, 'passes', [PassUi::url($ePass)]], $this->readSearch(['due' => 'overpaid']), 'il est sous « À rembourser »');

	}

	/**
	 * Deux livraisons en retard le même jour, et une abonnée au panier qui prend aussi un carnet : « Livraisons » compte des
	 * livraisons et non des dates, « Abonnés » des abonnements et non des clients.
	 */
	public function testCounts(): void {

		[, $cPass] = $this->subscribeThursday();

		$this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL], $cPass->first()['customer']);

		$read = fn(array $input): array => array_column($this->getConsoleTabs($this->renderConsole($input)[1]), 2);

		foreach([[], ['tab' => 'passes'], ['tab' => 'offers'], ['due' => 'owed']] as $input) {
			$this->assertEquals([s("{value} en retard", 2), '3', '2'], $read($input), json_encode($input).' : deux livraisons en retard, trois abonnements et deux offres');
		}

		foreach($cPass as $ePass) {
			$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, self::LATE)), 'décor : livrée');
		}

		foreach([[], ['tab' => 'passes'], ['tab' => 'offers']] as $input) {
			$this->assertEquals(['', '3', '2'], $read($input), json_encode($input).' : tout livré, plus aucun retard à compter');
		}

	}

	/**
	 * Rose a deux abonnements, dont un à une offre archivée. Luc a résilié le sien en gardant une livraison à venir, et Ana a
	 * tout reçu.
	 */
	public function testPassesCounted(): void {

		$this->setClock(self::TODAY);

		$eCustomer = $this->createCustomer('Rose', 'Vidal');

		$eOffer = $this->createOffer(self::COUNT);
		$eOfferArchived = $this->createOffer(['name' => 'Carnet suivi'] + self::COUNT);

		$ePass = $this->subscribe($eOffer, ['startAt' => NULL], $eCustomer);
		$ePassArchived = $this->subscribe($eOfferArchived, ['startAt' => NULL], $eCustomer);
		$ePassCanceled = $this->subscribe($this->createOffer(['name' => 'Carnet résilié'] + self::COUNT), ['startAt' => NULL], $this->createCustomer('Luc', 'Morel'));

		$this->archive($eOfferArchived);
		$this->endAndArchive($this->subscribe($this->createOffer(['name' => 'Carnet fini'] + self::COUNT), ['startAt' => NULL], $this->createCustomer('Ana', 'Garnier')));

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePassCanceled['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $this->getDeliveries($ePassCanceled)->first()['id']])), 'décor : résilié après la première livraison, qui reste à faire');

		$ePassRead = PassLib::getById($ePassCanceled['id']);

		$this->assertEquals([TRUE, Pass::ACTIVE], [$ePassRead['canceledAt'] !== NULL, $ePassRead['status']], 'décor : résilié, avec une livraison à venir');

		// Le nombre de l'onglet « Abonnés » lu depuis chacun des trois, puis les lignes de sa liste
		$read = fn(): array => [
			array_map(fn(string $tab) => $this->getConsoleTabs($this->renderConsole(['tab' => $tab])[1])[s("Abonnés")][2], ['deliveries', 'passes', 'offers']),
			$this->getRowUrls($this->renderConsole(['tab' => 'passes'])[1])
		];

		$this->assertEquals([['3', '3', '3'], [PassUi::url($ePassCanceled), PassUi::url($ePass), PassUi::url($ePassArchived)]], $read(), 'le résilié à livrer et l\'abonnement à l\'archivée ont leur ligne, et comptent');

		$this->endAndArchive($ePassCanceled);

		$this->assertEquals([['2', '2', '2'], [PassUi::url($ePass), PassUi::url($ePassArchived)]], $read(), 'livré, le résilié n\'est plus en cours, et ne compte plus');

	}

	/**
	 * Une offre en cours, une archivée sans abonné, une qu'une abonnée suit jusqu'au bout, et une dont l'abonné a résilié en
	 * gardant une livraison à venir.
	 */
	public function testOffersCounted(): void {

		$this->setClock(self::TODAY);

		$create = fn(string $name): Offer => $this->createOffer(['name' => $name] + self::COUNT);

		$create('Carnet en cours');
		$this->archive($create('Carnet sans abonné'));

		$ePass = $this->subscribe($create('Carnet suivi'), ['startAt' => NULL], $this->createCustomer('Rose', 'Vidal'));
		$this->archive($ePass['offer']);

		// Le nombre de l'onglet « Offres » lu depuis chacun des trois, puis les lignes de sa liste et celles du pli des archivées
		$read = function(): array {

			$counts = array_map(fn(string $tab) => $this->getConsoleTabs($this->renderConsole(['tab' => $tab])[1])[s("Offres")][2], ['deliveries', 'passes', 'offers']);
			$html = $this->renderConsole(['tab' => 'offers'])[1];

			return [$counts, array_column($this->getListRows($html, 'pass-offers-list'), 0), self::parseRendered($html)->querySelectorAll('.util-deck-row')->length];

		};

		$this->assertEquals([['2', '2', '2'], ['Carnet en cours', 'Carnet suivi'], 1], $read(), 'l\'archivée qui a une abonnée en cours compte, comme elle a sa ligne');

		$this->endAndArchive($ePass);

		$this->assertEquals([['1', '1', '1'], ['Carnet en cours'], 2], $read(), 'son abonnement terminé, elle passe dans le pli et ne compte plus');

		$ePassCanceled = $this->subscribe($create('Carnet résilié'), ['startAt' => NULL], $this->createCustomer('Luc', 'Morel'));

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePassCanceled['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $this->getDeliveries($ePassCanceled)->first()['id']])), 'décor : résilié après la première livraison, qui reste à faire');
		$this->archive($ePassCanceled['offer']);

		$ePassRead = PassLib::getById($ePassCanceled['id']);

		$this->assertEquals([TRUE, Pass::ACTIVE], [$ePassRead['canceledAt'] !== NULL, $ePassRead['status']], 'décor : résilié, avec une livraison à venir');
		$this->assertEquals([['2', '2', '2'], ['Carnet en cours', 'Carnet résilié'], 2], $read(), 'l\'archivée du résilié à livrer a sa ligne, et compte');

		$this->endAndArchive($ePassCanceled);

		$this->assertEquals([['1', '1', '1'], ['Carnet en cours'], 3], $read(), 'livré, il n\'est plus en cours, et elle rejoint le pli');

	}

	/** Une offre archivée qui a un abonné, puis douze. */
	public function testArchivedQueriesStable(): void {

		$this->setClock(self::TODAY);

		$create = function(int $from, int $to): void {
			for($position = $from; $position <= $to; $position++) {
				$this->archive($this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL], $this->createCustomer('Client', 'Numéro '.$position))['offer']);
			}
		};

		$count = function(): array {

			$offers = [];
			$queries = [];

			foreach(['deliveries', 'passes', 'offers'] as $tab) {

				// Une première fois sans compter : la page y remplit les caches qui durent d'une requête à l'autre
				$offers[$tab] = $this->renderConsole(['tab' => $tab])[0]->offers;
				$queries[$tab] = $this->countQueries(fn() => $this->renderConsole(['tab' => $tab]));

			}

			return [$offers, $queries];

		};

		$create(1, 1);
		[$offers, $queries] = $count();

		$this->assertEquals(['deliveries' => 1, 'passes' => 1, 'offers' => 1], $offers, 'décor : une archivée');

		$create(2, 12);
		[$offers, $queriesAfter] = $count();

		$this->assertEquals(['deliveries' => 12, 'passes' => 12, 'offers' => 12], $offers, 'décor : douze archivées');
		$this->assertEquals($queries, $queriesAfter, 'autant de requêtes, onglet par onglet');

	}

	/**
	 * Ce que chaque onglet lit : `passPayment` les échéances des abonnés, `passPassProduct` ce qu'il faut leur préparer, et
	 * `passOfferProduct` le contenu des offres, que seule la page de chacune montre.
	 */
	public function testClosedTabNotRead(): void {

		$this->subscribeThursday();

		$read = function(string $tab): array {

			$queries = \Database::capture(function() use($tab, &$data) {
				[$data] = $this->renderConsole(['tab' => $tab]);
			});

			return [
				'échéances' => array_any($queries, fn(string $query) => str_contains($query, '`passPayment`')),
				'à préparer' => array_any($queries, fn(string $query) => str_contains($query, '`passPassProduct`')),
				'contenu des offres' => array_any($queries, fn(string $query) => str_contains($query, '`passOfferProduct`')),
				'abonnés' => property_exists($data, 'cPass'),
				'boutiques' => property_exists($data, 'cShop'),
				'dates' => array_keys($data->dates),
			];

		};

		$nothing = ['échéances' => FALSE, 'à préparer' => FALSE, 'contenu des offres' => FALSE, 'abonnés' => FALSE, 'boutiques' => FALSE, 'dates' => [self::LATE]];

		$this->assertEquals(array_replace($nothing, ['à préparer' => TRUE, 'dates' => [self::LATE, '2026-12-10', '2026-12-17', '2026-12-24']]), $read('deliveries'), '« Livraisons » lit toutes les dates et leur contenu, et rien des abonnés');
		$this->assertEquals(array_replace($nothing, ['échéances' => TRUE, 'abonnés' => TRUE]), $read('passes'), '« Abonnés » ne lit des dates que les retards, pour leur compte');
		$this->assertEquals(array_replace($nothing, ['boutiques' => TRUE]), $read('offers'), '« Offres » non plus');

	}

	/** Le lien d'une ligne ouvre la fiche, dont le retour ramène à la même recherche, à la date, ou à la page de l'offre. */
	public function testRecordBack(): void {

		[$eOffer, $cPass] = $this->subscribeThursday();
		$ePass = $cPass->first();

		$getBackUrl = function(string $url): string {

			parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $input);

			$title = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => basename(parse_url($url, PHP_URL_PATH))] + $input)[2]->mainTitle;

			return $this->findRendered($title, '.util-page-header-back')->getAttribute('href');

		};

		$getBack = function(string $url) use($getBackUrl): array {

			$data = $this->openUrl($getBackUrl($url))[0];

			return [$data->tab, $data->search->toArray(), $data->owedDate];

		};

		$findUrl = fn(string $html): string => $this->findRendered($html, 'a[href^="'.PassUi::url($ePass).'?"]')->getAttribute('href');
		$getUrl = fn(array $input): string => $findUrl($this->renderConsole($input)[1]);

		$this->assertEquals(['passes', [], NULL], $getBack($getUrl(['tab' => 'passes'])), 'ouverte sans rien chercher');
		$this->assertEquals(['passes', ['due' => 'owed'], NULL], $getBack($getUrl(['due' => 'owed'])), 'depuis « Reste dû »');
		$this->assertEquals(['passes', ['due' => 'owed'], self::LATE], $getBack($getUrl(['due' => 'owed', 'date' => self::LATE])), 'depuis « Reste dû » d\'une date');

		// `PassSearch` ajoute la saisie au lien de la ligne
		$this->assertEquals(['passes', ['search' => 'Vidal', 'due' => 'owed'], self::LATE], $getBack($getUrl(['due' => 'owed', 'date' => self::LATE]).'&search=Vidal'), 'et avec le nom qui y est cherché');

		[$tab, $search] = $getBack($getUrl(['search' => 'Vidal', 'filter' => 'running', 'due' => 'owed', 'offers' => (string)$eOffer['id']]));

		$this->assertEquals(['passes', 'Vidal', 'running', 'owed', (string)$eOffer['id']], [$tab, $search['search'] ?? NULL, $search['filter'] ?? NULL, $search['due'] ?? NULL, (string)($search['offers'] ?? '')], 'ouverte depuis une recherche par client, état, règlement et offre : les quatre reviennent');

		$this->assertEquals(['passes', [], NULL], $getBack(PassUi::url($ePass)), 'sans origine, comme depuis un e-mail');

		$htmlOffer = $this->renderOfferPage($eOffer)[1];

		$this->assertEquals(OfferUi::url($eOffer), $getBackUrl($findUrl($htmlOffer)), 'ouverte depuis la page de son offre');

	}

	/** Les autres retours à la page : la page d'une date, « Nouvelle offre », et l'ajout de plusieurs abonnés. */
	public function testOtherBacks(): void {

		[$eOffer] = $this->subscribeThursday();

		$title = $this->renderDate(self::DATE)[2];
		$this->assertEquals('deliveries', $this->openUrl($this->findRendered($title, '.util-page-header-back')->getAttribute('href'))[0]->tab, 'la page d\'une date ramène aux livraisons');

		$title = $this->renderView('pass/offer', 'create', ['structure' => (string)$this->eStructure['id']])[2]->mainTitle;
		$this->assertEquals('offers', $this->openUrl($this->findRendered($title, '.util-page-header-back')->getAttribute('href'))[0]->tab, '« Nouvelle offre » ramène aux offres');

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doCreateCollection', 'POST', [
			'offer' => (string)$eOffer['id'],
			'customers' => [(string)$this->createCustomer('Luc', 'Morel')['id']],
			'startAt' => self::DATE,
			'price' => (string)$eOffer['price'],
			'payments' => '1',
		]));

		$this->assertEquals([\RedirectAction::class, OfferUi::url($eOffer).'?success=pass\\Pass::createdCollection'], array_slice($this->describeAction($action), 0, 2), 'l\'ajout de plusieurs abonnés mène à la page de leur offre');

	}

	/**
	 * Une offre du jeudi et ses deux abonnés, qui n'ont rien réglé.
	 *
	 * @return array{0: Offer, 1: \Collection}
	 */
	private function subscribeThursday(): array {

		$this->setClock('2026-11-29');
		$this->setContracts();

		$eOffer = $this->createOffer(['name' => 'Panier du jeudi', 'deliveries' => 4, 'weekday' => 4]);
		$cPass = new \Collection();

		foreach([['Rose', 'Vidal'], ['Ana', 'Blanc']] as [$firstName, $lastName]) {
			$cPass[] = $this->subscribe($eOffer, ['startAt' => self::LATE], $this->createCustomer($firstName, $lastName));
		}

		$this->setClock(self::TODAY);

		return [$eOffer, $cPass];

	}

	// L'abonnement a reçu ce qui lui restait à recevoir, et son offre est archivée
	private function endAndArchive(Pass $ePass): void {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['status'] === Delivery::PLANNED) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
		}

		$this->archive($ePass['offer']);

	}

	// Sans OfferLib : seul compte le statut que l'archivage laisse
	private function archive(Offer $eOffer): void {
		Offer::model()->update($eOffer, ['status' => Offer::ARCHIVED]);
	}

	/**
	 * Une recherche à son adresse : le nombre des onglets de la page, celui qu'elle ouvre, et les fiches de ses lignes.
	 *
	 * @return array{0: int, 1: string, 2: list<string>}
	 */
	private function readSearch(array $input): array {

		[$data, $html] = $this->renderConsole($input);

		return [count($this->getConsoleTabs($html)), $data->tab, $this->getRowUrls($html)];

	}

	private function renderConsole(array $input = []): array {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id']] + $input);
	}

	// La page des abonnements ouverte à une adresse que le produit rend
	private function openUrl(string $url): array {

		$this->assertEquals('/ferme/'.$this->eStructure['id'].'/abonnements', parse_url($url, PHP_URL_PATH), 'l\'adresse est celle de la page');

		parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $input);

		return $this->renderConsole($input);

	}

}
?>

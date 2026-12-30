<?php
namespace pass;

/**
 * Ce que chaque critère de l'onglet « Abonnés » de la page des abonnements laisse dans sa liste (`PassLib::getBySearch()`) :
 *
 * - sans critère, les abonnements en cours ; avec un nom, un règlement ou une offre, ceux de tous les états, une fois chacun,
 *   ceux qui courent d'abord ;
 * - un résilié qui garde une livraison à venir est à la fois « En cours » et « Résiliés » ;
 * - le nom se cherche sans accent, sans casse et par morceau ; « 0 » se cherche comme un autre, et un nom sans lettre ni
 *   chiffre ne cherche rien ;
 * - une ligne ne dit l'état de son abonnement qu'une fois : sa fin à la place de la prochaine livraison, ou « résilié »
 *   derrière le nom tant qu'il reste à livrer ;
 * - plusieurs critères ne gardent que les abonnements qui répondent à tous ;
 * - les tuiles comptent toute la structure, quoi que la recherche en laisse ; la marquée est celle du seul état ou du seul
 *   règlement cherché, et une tuile garde l'offre et le nom ;
 * - une recherche sans réponse le dit ;
 * - « À rembourser » ne se propose que quand il y a quelqu'un, et une offre que quand elle a un abonné, deux du même nom
 *   gardant chacune les siens ;
 * - une offre inconnue ou d'une autre structure n'a aucune ligne, et la page ne dit pas son nom ;
 * - les échéances à venir ne suivent « Reste dû » que s'il est seul cherché.
 *
 * Les colonnes de chaque liste et les abonnements finis depuis des années sont dans `Console`, les valeurs que l'adresse
 * accepte et le retour de la fiche dans `ConsoleTabs`, la recherche de la page d'une date dans `ConsoleSearch`.
 *
 * L'horloge est le lundi 30 novembre 2026.
 *
 * Lancement : dev/test package=pass file=ConsoleCriteria
 */
class ConsoleCriteriaTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-30';

	const COUNT = [
		'name' => 'Carnet du stand',
		'type' => Offer::COUNT,
		'deliveries' => 2,
		'price' => 20.0,
	];

	public function testStates(): void {

		[$passes] = $this->subscribeAll();

		$ePassLeft = PassLib::getById($passes['résilié, à livrer']['id']);

		$this->assertEquals([TRUE, Pass::ACTIVE], [$ePassLeft['canceledAt'] !== NULL, $ePassLeft['status']], 'décor : résilié, avec une livraison à venir');

		$this->assertEquals(['résilié, à livrer', 'en cours'], $this->find($passes), 'sans critère, ceux qui ont une livraison à venir');
		$this->assertEquals(['résilié, à livrer', 'en cours'], $this->find($passes, ['filter' => 'running']), '« En cours » dit les mêmes');
		$this->assertEquals(['terminé', 'terminé, qui doit'], $this->find($passes, ['filter' => 'closed']), '« Terminés », sans les résiliés');
		$this->assertEquals(['résilié, à livrer', 'résilié'], $this->find($passes, ['filter' => 'canceled']), '« Résiliés », même avec une livraison à venir');

	}

	public function testName(): void {

		[$passes] = $this->subscribeAll();

		$this->assertEquals(['résilié, à livrer', 'en cours', 'terminé', 'résilié'], $this->find($passes, ['search' => 'vidal']), 'un nom seul cherche dans tous les états, une ligne par abonnement, ceux qui courent d\'abord');

		foreach(['eloise', 'ÉLOÏSE', 'Éloïse Vid', 'loise vidal'] as $search) {
			$this->assertEquals(['résilié'], $this->find($passes, ['search' => $search]), '« '.$search.' » trouve Éloïse Vidal');
		}

	}

	/** Un client au nom en chiffres : « 0 » ne trouve que lui, « ?? » laisse la page telle qu'elle s'ouvre. */
	public function testNameReduced(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::COUNT);

		$passes = [
			'numéro' => $this->subscribe($eOffer, ['startAt' => NULL], $this->createCustomer('Client', 'Numéro 10')),
			'nom' => $this->subscribe($eOffer, ['startAt' => NULL], $this->createCustomer('Rose', 'Vidal')),
		];

		$read = function(array $input) use($passes): array {

			$html = $this->renderConsole($input)[1];
			$names = [];

			foreach(self::parseRendered($html)->querySelectorAll('a.util-figure, .pass-found > .util-table-row a') as $link) {
				parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
				$names[] = $query['search'] ?? NULL;
			}

			return [
				'abonnements' => $this->find($passes, $input),
				'jetons' => $this->getTokens($html),
				'tuiles marquées' => array_keys(array_filter($this->getConsoleViews($html), fn(array $view) => $view[3])),
				'nom porté par les liens' => array_values(array_unique($names)),
			];

		};

		$bare = ['abonnements' => ['numéro', 'nom'], 'jetons' => [], 'tuiles marquées' => [s("En cours")], 'nom porté par les liens' => [NULL]];

		$this->assertEquals($bare, $read([]), 'témoin : rien de cherché');
		$this->assertEquals(['abonnements' => ['numéro'], 'jetons' => [s("Clients nommés {value}", '0')], 'tuiles marquées' => [], 'nom porté par les liens' => ['0']], $read(['search' => '0']), '« 0 » se cherche');
		$this->assertEquals($bare, $read(['search' => '??']), '« ?? » ne cherche rien');

	}

	/** Un nom qui réunit une abonnée en cours, une résiliée encore à livrer, une terminée et une résiliée. */
	public function testMixedRows(): void {

		[$passes] = $this->subscribeAll();

		// Sans PassLib : la résiliation se date de l'horloge de MySQL, que celle du test ne déplace pas
		Pass::model()->update($passes['résilié'], ['canceledAt' => self::TODAY.' 10:00:00']);

		$html = $this->renderConsole(['search' => 'vidal'])[1];
		$date = $this->getDayMonth(self::TODAY);

		// Les quatre premières cellules de chaque ligne, puis celles qui sont en gris
		$rows = array_combine(
			$this->find($passes, ['search' => 'vidal']),
			array_map(fn(array $row) => array_slice($row, 0, 4), $this->getListRows($html, 'pass-found'))
		);

		$muted = array_map(self::readElement(...), iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-found > .util-table-row > .color-muted'), FALSE));

		foreach([
			'en cours' => ['Rose VIDAL', '2', 'Carnet du stand', s("À la demande")],
			'résilié, à livrer' => ['Hélène VIDAL '.lcfirst(PassUi::p('status')->values[Pass::CANCELED]), '1', 'Carnet suivi', s("À la demande")],
			'terminé' => ['Ana VIDAL', '', 'Carnet du stand', s("Terminé le {value}", $date)],
			'résilié' => ['Éloïse VIDAL', '', 'Carnet suivi', s("Résilié le {value}", $date)],
		] as $case => $expected) {

			$this->assertEquals($expected, $rows[$case] ?? NULL, $case.' : son nom, son état dit une fois, et sa livraison ou sa fin');
			$this->assertEquals(in_array($case, ['terminé', 'résilié'], TRUE), in_array($expected[3], $muted, TRUE), $case.' : seule une fin est en gris');

		}

		$this->assertEquals(['Hélène VIDAL', 'Éloïse VIDAL'], array_column($this->getListRows($this->renderConsole(['search' => 'vidal', 'filter' => 'canceled'])[1], 'pass-found'), 0), 'parmi les résiliés, le nom seul');

	}

	public function testIntersection(): void {

		[$passes, $eOffer, $eOfferOther] = $this->subscribeAll();

		// Sans PassLib : la souscription se date de l'horloge de MySQL, que celle du test ne déplace pas
		foreach($passes as $ePass) {
			Pass::model()->update($ePass, ['createdAt' => self::TODAY.' 10:00:00']);
		}

		$findOwed = fn(array $input): array => $this->find($passes, ['due' => 'owed'] + $input);

		$this->assertEquals(['résilié', 'résilié, à livrer', 'terminé, qui doit', 'en cours'], $findOwed([]), '« Reste dû » cherche dans tous les états, par nom à la même date, sans celle qui a réglé');
		$this->assertEquals(['résilié, à livrer', 'en cours'], $findOwed(['filter' => 'running']), 'parmi ceux qui courent, dans le même ordre');
		$this->assertEquals(['terminé, qui doit'], $findOwed(['filter' => 'closed']), 'parmi les terminés, celui qui doit');
		$this->assertEquals(['résilié'], $findOwed(['search' => 'éloïse']), 'à ce nom, son seul abonnement');
		$this->assertEquals(['résilié', 'résilié, à livrer'], $findOwed(['offers' => (string)$eOfferOther['id']]), 'à cette offre, les siens');

		$this->assertEquals(['en cours', 'terminé', 'terminé, qui doit'], $this->find($passes, ['offers' => (string)$eOffer['id']]), 'une offre seule cherche dans tous les états');
		$this->assertEquals(['terminé'], $this->find($passes, ['search' => 'vidal', 'filter' => 'closed', 'offers' => (string)$eOffer['id']]), 'un nom, un état et une offre');

		$input = ['search' => 'morel', 'filter' => 'closed', 'due' => 'owed', 'offers' => (string)$eOffer['id']];
		$html = $this->renderConsole($input)[1];

		$this->assertEquals(['terminé, qui doit'], $this->find($passes, $input), 'les quatre critères ensemble');
		$this->assertEquals([
			[s("Clients nommés {value}", 'morel'), s("Terminés"), s("Reste dû"), 'Carnet du stand'],
			'1 abonnement'
		], [
			$this->getTokens($html),
			self::readElement($this->findRendered($html, '.util-omnibox-count'))
		], 'la recherche les nomme tous, et compte la ligne');

	}

	/** Chaque recherche, avec les tuiles qu'elle marque. */
	public function testTiles(): void {

		[$passes, $eOffer] = $this->subscribeAll();

		$running = s("En cours");
		$owed = s("Reste dû");

		$getNumbers = fn(array $views): array => array_map(fn(array $view) => array_slice($view, 0, 2), $views);

		$numbers = $getNumbers($this->getConsoleViews($this->renderConsole()[1]));

		$this->assertEquals(['2', 'abonnements'], $numbers[$running], 'témoin : deux abonnements en cours');

		foreach([
			[[], [$running]],
			[['filter' => 'running'], [$running]],
			[['filter' => 'running', 'search' => 'rose'], [$running]],
			[['due' => 'owed'], [$owed]],
			[['due' => 'owed', 'offers' => (string)$eOffer['id']], [$owed]],
			[['due' => 'owed', 'filter' => 'running'], []],
			[['filter' => 'closed'], []],
			[['search' => 'rose'], []],
			[['search' => 'garnier'], []],
		] as [$input, $selected]) {

			$views = $this->getConsoleViews($this->renderConsole($input)[1]);

			$this->assertEquals($selected, array_keys(array_filter($views, fn(array $view) => $view[3])), json_encode($input).' : la tuile marquée');
			$this->assertEquals($numbers, $getNumbers($views), json_encode($input).' : les mêmes nombres');

		}

	}

	/** Les tuiles d'une recherche par nom, par état et par offre, puis celles de « Reste dû ». */
	public function testTileLinks(): void {

		[, $eOffer] = $this->subscribeAll();

		$getLinks = function(array $input): array {

			$links = [];

			foreach(self::parseRendered($this->renderConsole($input)[1])->querySelectorAll('a.util-figure') as $figure) {

				parse_str(parse_url($figure->getAttribute('href'), PHP_URL_QUERY), $query);
				ksort($query);

				$links[self::readElement($figure->querySelector('.util-figure-label-top'))] = $query;

			}

			return $links;

		};

		$kept = ['offers' => (string)$eOffer['id'], 'search' => 'vidal', 'tab' => 'passes'];
		$links = $getLinks(['filter' => 'closed'] + $kept);

		$this->assertEquals(['due' => 'owed'] + $kept, $links[s("Reste dû")], 'un règlement remplace l\'état, et garde l\'offre et le nom');
		$this->assertEquals(['filter' => 'renew'] + $kept, $links[s("À renouveler")], 'un autre état aussi');
		$this->assertEquals(['filter' => 'running', 'tab' => 'passes'], $getLinks(['due' => 'owed'])[s("En cours")], 'un état remplace le règlement');

	}

	public function testNoAnswer(): void {

		[$passes] = $this->subscribeAll();

		$empty = s("Aucun abonnement pour cette recherche");

		$this->assertFalse(str_contains($this->renderConsole(['search' => 'rose'])[1], $empty), 'témoin : une recherche qui trouve ne le dit pas');

		foreach([['search' => 'garnier'], ['search' => 'rose', 'filter' => 'closed'], ['search' => 'ana', 'due' => 'owed']] as $input) {
			$this->assertEquals([[], TRUE], [$this->find($passes, $input), str_contains($this->renderConsole($input)[1], $empty)], json_encode($input).' : personne, et la page le dit');
		}

	}

	/** Un règlement entier dont une livraison a été annulée : « À rembourser » se propose, et ne garde que lui. */
	public function testOverpaid(): void {

		[$passes, $eOffer] = $this->subscribeAll();

		$getDues = fn(): array => array_column($this->getChoices($this->renderConsole()[1], s("Règlement")), 0);

		$this->assertEquals(['owed'], $getDues(), 'témoin : personne à rembourser, le choix n\'est pas proposé');

		$passes['à rembourser'] = $this->subscribe($eOffer, ['startAt' => NULL] + $this->getPaid(self::TODAY), $this->createCustomer('Jean', 'Vidal'));

		$eDelivery = $this->getDeliveries($passes['à rembourser'])->last();
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel($eDelivery)), 'décor : une livraison réglée annulée');

		$this->assertEquals(['owed', 'overpaid'], $getDues(), 'proposé');
		$this->assertEquals(['à rembourser'], $this->find($passes, ['due' => 'overpaid']), 'lui seul');
		$this->assertEquals([], $this->find($passes, ['due' => 'overpaid', 'filter' => 'closed']), 'et pas parmi les terminés');

	}

	/** Deux offres du même nom, chacune avec une abonnée, et une troisième sans personne. */
	public function testSameName(): void {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::COUNT);
		$eOfferSame = $this->createOffer(self::COUNT);
		$this->createOffer(['name' => 'Carnet sans abonné'] + self::COUNT);

		$passes = [
			'première' => $this->subscribe($eOffer, ['startAt' => NULL], $this->createCustomer('Rose', 'Vidal')),
			'seconde' => $this->subscribe($eOfferSame, ['startAt' => NULL], $this->createCustomer('Ana', 'Blanc')),
		];

		$this->assertEquals([[(string)$eOffer['id'], 'Carnet du stand'], [(string)$eOfferSame['id'], 'Carnet du stand']], $this->getChoices($this->renderConsole()[1], s("Offre")), 'les deux se proposent, et pas celle qui n\'a personne');
		$this->assertEquals([['première'], ['seconde']], [$this->find($passes, ['offers' => (string)$eOffer['id']]), $this->find($passes, ['offers' => (string)$eOfferSame['id']])], 'chacune a la sienne');

	}

	public function testOfferUnknown(): void {

		[$passes] = $this->subscribeAll();

		$name = 'Panier du voisin';
		$eOfferOther = $this->createOffer(['name' => $name] + self::COUNT);

		$this->assertTrue(str_contains($this->renderConsole(['tab' => 'offers'])[1], $name), 'témoin : la page dit le nom d\'une offre de la structure');

		// Sans OfferLib : une offre ne change pas de structure, et la créer là-bas demanderait d'ouvrir sa base
		Offer::model()->update($eOfferOther, ['structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2])]);

		$idAbsent = (int)Offer::model()->getValue(new \Sql('MAX(id)', 'int')) + 1000;

		foreach(['d\'une autre structure' => $eOfferOther['id'], 'inconnue' => $idAbsent] as $case => $id) {

			$html = $this->renderConsole(['offers' => (string)$id])[1];

			$this->assertEquals([[], TRUE, FALSE], [$this->find($passes, ['offers' => (string)$id]), str_contains($html, s("Aucun abonnement pour cette recherche")), str_contains($html, $name)], 'offre '.$case.' : aucune ligne, et rien d\'elle');

		}

	}

	/** Une abonnée dont l'unique échéance est à venir. */
	public function testNextPayments(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribe($this->createOffer(), ['startAt' => '2026-12-08'], $this->createCustomer('Rose', 'Vidal'));

		$count = fn(array $input): int => count($this->getListRows($this->renderConsole(['due' => 'owed'] + $input)[1], 'pass-dues'));

		$this->assertEquals(1, $count([]), 'témoin : « Reste dû » seul montre l\'échéance à venir');

		foreach([['filter' => 'running'], ['search' => 'rose'], ['offers' => (string)$ePass['offer']['id']]] as $input) {
			$this->assertEquals(0, $count($input), json_encode($input).' : avec un autre critère, elle n\'y est plus');
		}

	}

	/**
	 * Cinq abonnements de deux carnets. Rose en a un en cours, Hélène a résilié le sien avant une livraison qui reste à faire,
	 * Ana et Luc ont tout reçu, et Éloïse a résilié après sa première livraison. Seule Ana a réglé.
	 *
	 * @return array{0: array<string, Pass>, 1: Offer, 2: Offer} Les abonnements, l'offre de Rose, d'Ana et de Luc, puis
	 *                                                         celle d'Hélène et d'Éloïse
	 */
	private function subscribeAll(): array {

		$this->setClock(self::TODAY);

		$eOffer = $this->createOffer(self::COUNT);
		$eOfferOther = $this->createOffer(['name' => 'Carnet suivi'] + self::COUNT);

		$passes = [
			'en cours' => $this->subscribe($eOffer, ['startAt' => NULL], $this->createCustomer('Rose', 'Vidal')),
			'résilié, à livrer' => $this->subscribe($eOfferOther, ['startAt' => NULL], $this->createCustomer('Hélène', 'Vidal')),
			'terminé' => $this->subscribe($eOffer, ['startAt' => NULL] + $this->getPaid(self::TODAY), $this->createCustomer('Ana', 'Vidal')),
			'terminé, qui doit' => $this->subscribe($eOffer, ['startAt' => NULL], $this->createCustomer('Luc', 'Morel')),
			'résilié' => $this->subscribe($eOfferOther, ['startAt' => NULL], $this->createCustomer('Éloïse', 'Vidal')),
		];

		foreach(['terminé', 'terminé, qui doit'] as $case) {
			foreach($this->getDeliveries($passes[$case]) as $eDelivery) {
				$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livrée');
			}
		}

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($passes['résilié'])->first()), 'décor : la première livraison faite');

		foreach(['résilié, à livrer', 'résilié'] as $case) {
			$this->assertTrue(PassLib::cancel(new Pass(['id' => $passes[$case]['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $this->getDeliveries($passes[$case])->first()['id']])), 'décor : résilié après la première livraison');
		}

		return [$passes, $eOffer, $eOfferOther];

	}

	/**
	 * Les abonnements de `$passes` que la recherche laisse, par leur nom dans le décor, dans l'ordre de la page.
	 *
	 * @return list<string>
	 */
	private function find(array $passes, array $input = []): array {

		$cases = array_flip(array_map(PassUi::url(...), $passes));

		return array_map(fn(string $url) => $cases[$url] ?? $url, $this->getRowUrls($this->renderConsole($input)[1]));

	}

	// Les critères que la recherche montre, chacun dans son jeton
	private function getTokens(string $html): array {
		return array_map(self::readElement(...), iterator_to_array(self::parseRendered($html)->querySelectorAll('.util-omnibox-token-label'), FALSE));
	}

	/**
	 * Les choix que la recherche propose dans une de ses familles : la valeur que chacun pose, puis son nom.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private function getChoices(string $html, string $group): array {

		$suggestions = json_decode($this->findRendered($html, '.util-omnibox')->getAttribute('data-suggestions'), TRUE, flags: JSON_THROW_ON_ERROR);

		return array_values(array_map(
			fn(array $suggestion) => [$suggestion['value'], $suggestion['label']],
			array_filter($suggestions, fn(array $suggestion) => $suggestion['group'] === $group)
		));

	}

	// L'onglet « Abonnés » si `$input` n'en nomme pas un autre
	private function renderConsole(array $input = []): array {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id']] + $input + ['tab' => 'passes']);
	}

}
?>

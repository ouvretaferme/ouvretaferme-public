<?php
namespace search;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';

/**
 * Ce que « Chercher une page » trouve pour un texte, et dans quel ordre : la casse et les accents ne comptent
 * pas, chaque mot doit commencer un mot de l'entrée, et le titre passe avant les mots-clés, qui passent avant le
 * chemin, qui passe avant la phrase sous le titre. « adhérer » mène à l'Abonnement de qui le voit au Bureau, et une AMAP n'a pas de recherche.
 *
 * Les entrées du rapprochement sont écrites ici. Les deux derniers cas lisent le décor sous un membre fabriqué,
 * injecté dans le cache de `MemberLib`. Aucune écriture en base.
 *
 * Lancement : dev/test package=search file=SearchMatch
 */
class SearchMatchTest extends \Test {

	use \structure\PageReplayFixture;

	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;
	private \Closure $enabledInitial;

	private int $userFabricated = 950000;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();
		$this->enabledInitial = \dashboard\DashboardSetting::$enabled;

		// Abonnement est une entrée du Bureau, ouvert ici quel que soit le drapeau du poste.
		\dashboard\DashboardSetting::$enabled = fn(\structure\Structure $eStructure): bool => TRUE;

	}

	public function finalize(): void {

		\dashboard\DashboardSetting::$enabled = $this->enabledInitial;
		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	public function testCaseAndAccentsDoNotCount(): void {

		$entries = [
			$this->getEntry('harvest', 'Récoltes', 'Production, Cultures'),
			$this->getEntry('sale', 'Ventes', 'Vente, Commercialisation'),
		];

		$this->assertEquals(['harvest'], $this->find($entries, 'RECOLTE'), 'les majuscules et l\'accent absent trouvent « Récoltes »');
		$this->assertEquals(['harvest'], $this->find($entries, 'récol'), 'le début d\'un mot suffit');
		$this->assertEquals([], $this->find($entries, 'oltes'), 'le milieu d\'un mot ne trouve rien');
		$this->assertEquals([], $this->find($entries, '  '), 'un texte sans mot ne trouve rien');
		$this->assertEquals([], $this->find($entries, 'récoltes ventes'), 'chaque mot doit répondre dans la même entrée');

	}

	/**
	 * Le singulier et le pluriel se trouvent l'un l'autre, et les petits mots ne comptent pas, au même rang que le texte
	 * sans eux. Un texte fait de seuls petits mots garde le dernier, tel quel : un petit mot seul trouve ce qu'il trouvait
	 * sans la liste.
	 */
	public function testPluralAndSmallWordsDoNotCount(): void {

		$entries = [
			$this->getEntry('purchase', 'Achat', 'Gestion'),
			$this->getEntry('depreciation', 'Amortissements', 'Gestion, Comptabilité'),
			$this->getEntry('order', 'Commandes', 'Vente'),
			$this->getEntry('planning', 'Planning', 'Production'),
			$this->getEntry('invoice', 'Factures', 'Vente, Commercialisation'),
			$this->getEntry('customer', 'Clients', 'Vente, Commercialisation'),
			$this->getEntry('product', 'Produits', 'Vente, Commercialisation'),
			$this->getEntry('bank', 'Banque', 'Gestion'),
			$this->getEntry('journal', 'Journal', 'Gestion, Comptabilité'),
			$this->getEntry('message', 'Messages', 'Bureau'),
		];

		foreach([
			'purchase' => ['achat', 'achats'],
			'depreciation' => ['amortissement', 'amortissements'],
			'order' => ['commande', 'commandes'],
			'planning' => ['planning', 'plannings'],
			'invoice' => ['facture', 'factures', 'les factures', 'factures à', 'pour ces factures'],
			'customer' => ['client', 'clients', 'mes clients', 'un client'],
			'product' => ['mes produits', 'produits en vente', 'produits dans cette vente'],
			'bank' => ['de la banque', 'banques'],
			'journal' => ['journaux'],
		] as $key => $queries) {
			foreach($queries as $query) {
				$this->assertEquals([$key], $this->find($entries, $query), '« '.$query.' » trouve '.$key.', et lui seul');
			}
		}

		$this->assertEquals(
			SearchUi::filter($entries, 'clients'),
			SearchUi::filter($entries, 'mes clients'),
			'le petit mot ne change ni le résultat ni son rang'
		);
		$this->assertEquals(SearchUi::RANK_TITLE_START, SearchUi::getRank($entries[5], SearchUi::getQueryWords('mes clients')), '« clients » commence le titre, « mes » ne compte pas');

		$this->assertEquals(['message'], $this->find($entries, 'messages'), '« messages » trouve toujours les messages');
		$this->assertEquals(['message'], $this->find($entries, 'mes'), '« mes » seul reste le début de « messages »');
		$this->assertEquals(['ma'], SearchUi::getQueryWords('ma'), 'un petit mot tapé seul reste un début de mot');
		$this->assertEquals(['dans'], SearchUi::getQueryWords('dans'), 'et n\'est pas ramené au singulier');
		$this->assertEquals(['la'], SearchUi::getQueryWords('de la'), 'des petits mots seuls gardent le dernier');
		$this->assertEquals(['a'], SearchUi::getQueryWords('À'), '« à » est un petit mot, sans son accent');
		$this->assertEquals(['vente'], SearchUi::getQueryWords('à la vente'), 'à côté d\'un autre mot, il ne compte pas');
		$this->assertTrue(SearchLib::hasWord('mes'), 'un petit mot seul lit les leçons et les questions, comme avant');
		$this->assertFalse(SearchLib::hasWord('!!'), 'un texte sans lettre ne les lit pas');
		$this->assertTrue(SearchLib::hasWord('mes clients'), 'un vrai mot les lit');

		$this->assertEquals(['prix', 'bus', 'journa', 'jeu', 'tableau'], array_map(SearchUi::getSingular(...), ['prix', 'bus', 'journaux', 'jeux', 'tableau']), 'les terminaisons du pluriel, et les mots qu\'elles ne touchent pas');

	}

	/**
	 * Une carte d'Exporter ou d'Importer passe après les écrans et les autres cartes quand le texte trouve un écran de
	 * travail ; sans lui, elle garde son rang, et « exporter » rend l'écran Exporter devant ses cartes.
	 */
	public function testAFileComesAfterTheScreens(): void {

		$entries = [
			$this->getEntry('export-sales', 'Exporter les ventes', 'Paramètres, Données, Exporter les données', screen: 'export', file: TRUE),
			$this->getEntry('import-customers', 'Importer des clients', 'Paramètres, Données, Importer des données', screen: 'import', file: TRUE),
			$this->getEntry('export-harvests', 'Exporter les récoltes', 'Paramètres, Données, Exporter les données', screen: 'export', file: TRUE),
			$this->getEntry('sale', 'Ventes', 'Vente, Commercialisation', universe: 'commercialisation'),
			$this->getEntry('customer', 'Clients', 'Vente, Commercialisation', universe: 'commercialisation'),
			$this->getEntry('units', 'Les unités de vente', 'Paramètres, Modules, Commercialisation', screen: 'commercialisation'),
			$this->getEntry('report', 'Rapports', 'Vente, Analyse', ['ventes'], universe: 'commercialisation'),
			$this->getEntry('export', 'Exporter les données', 'Paramètres, Données', universe: 'settings'),
		];

		$this->assertEquals(['sale', 'units', 'report', 'customer', 'export-sales'], $this->find($entries, 'vente'), 'l\'écran, la carte des unités, l\'écran trouvé par un mot-clé et celui trouvé par son chemin, puis l\'export');
		$this->assertEquals(['customer', 'import-customers'], $this->find($entries, 'clients'), 'l\'écran des clients, puis l\'import');
		$this->assertEquals(['export-harvests'], $this->find($entries, 'récolte'), 'sans écran de travail, l\'export garde sa place');
		$this->assertEquals(['export-sales', 'units'], $this->find([$entries[0], $entries[5]], 'vente'), 'sans écran de travail, l\'export garde sa place dans l\'alphabet, devant une carte de Paramètres');
		$this->assertEquals(['export', 'export-harvests', 'export-sales'], $this->find($entries, 'exporter'), '« exporter » rend l\'écran Exporter devant ses cartes');
		$this->assertEquals(['export-sales'], $this->find($entries, 'exporter les ventes'), 'l\'export nommé en entier sort seul');

	}

	public function testTheTitleComesFirstThenTheTermsThenThePath(): void {

		$entries = [
			$this->getEntry('path', 'Synthèse', 'Gestion, Stocks'),
			$this->getEntry('terms', 'Abonnement', 'Bureau', ['stockage']),
			$this->getEntry('title', 'Suivi des stocks', 'Vente, Commercialisation'),
			$this->getEntry('start-b', 'Stocks de semences', 'Production'),
			$this->getEntry('start-a', 'Stock', 'Vente'),
		];

		$this->assertEquals(['start-a', 'start-b', 'title', 'terms', 'path'], $this->find($entries, 'stock'), 'le titre qui commence par le mot, puis le mot du titre, les mots-clés et le chemin, l\'alphabet dans chaque groupe');

		$this->assertEquals(['title'], $this->find($entries, 'stocks suivi'), 'l\'ordre des mots ne compte pas');

	}

	/**
	 * La phrase d'une carte ne trouve qu'en dernier, et ne déplace aucun résultat que le titre, les mots-clés ou le
	 * chemin trouvent : les entrées du menu, sans phrase, gardent leur ordre.
	 */
	public function testThePreviewComesLast(): void {

		$entries = [
			$this->getEntry('preview', 'Stripe', 'Paramètres, Modules, Commercialisation', preview: 'Le paiement par carte dans vos boutiques en ligne'),
			$this->getEntry('path', 'Synthèse', 'Gestion, Paiements'),
			$this->getEntry('terms', 'Abonnement', 'Bureau', ['paiement']),
			$this->getEntry('title', 'Les modes de paiement', 'Vente'),
		];

		$this->assertEquals(['title', 'terms', 'path', 'preview'], $this->find($entries, 'paiement'), 'le titre, les mots-clés, le chemin, puis la phrase');
		$this->assertEquals(['preview'], $this->find($entries, 'stripe carte'), 'les mots se rapprochent dans la réunion du titre et de la phrase');
		$this->assertEquals([], $this->find($entries, 'carte bancaire'), 'un mot absent de toute l\'entrée ne trouve rien');

	}

	/**
	 * À rang égal, un écran sort au plus tard juste avant la première des cartes qui le nomment (`screen`) ; ses
	 * autres cartes et toute autre entrée gardent leur place dans l'alphabet du titre. Seules les cartes rattachent un
	 * écran : une entrée dont le chemin désigne une autre, comme un outil épinglé sous la Boîte à outils, ne la
	 * déplace pas.
	 */
	public function testAScreenComesBeforeItsCards(): void {

		$entries = [
			$this->getEntry('screen', 'Commercialisation', 'Paramètres, Modules', ['carte']),
			$this->getEntry('card-a', 'Avoirs', 'Paramètres, Modules, Commercialisation', ['carte'], screen: 'screen'),
			$this->getEntry('card-b', 'Stripe', 'Paramètres, Modules, Commercialisation', ['carte'], screen: 'screen'),
			$this->getEntry('other', 'Boutiques', 'Vente', ['carte']),
			$this->getEntry('elsewhere', 'Abonnement', 'Bureau, Commercialisation', ['carte']),
		];

		$this->assertEquals(['elsewhere', 'screen', 'card-a', 'other', 'card-b'], $this->find($entries, 'carte'), 'l\'écran prend la place de « Avoirs », les autres gardent l\'alphabet');

		// Le groupe se juge au rang : une carte d'un meilleur rang ne tire pas son écran devant « Abonnement »
		$best = [...$entries, $this->getEntry('card-best', 'Abo carte', 'Paramètres, Modules, Commercialisation', screen: 'screen')];

		$this->assertEquals(['card-best', 'elsewhere', 'screen', 'card-a', 'other', 'card-b'], $this->find($best, 'carte'), 'une carte d\'un meilleur rang garde sa place, et l\'écran ne prend pas son titre');

		// Un écran dont le titre précède déjà celui de ses cartes garde le sien
		$before = [
			$this->getEntry('screen', 'Achats', 'Paramètres', ['carte']),
			$this->getEntry('other', 'Boutiques', 'Vente', ['carte']),
			$this->getEntry('card', 'Zinc', 'Paramètres, Achats', ['carte'], screen: 'screen'),
		];

		$this->assertEquals(['screen', 'other', 'card'], $this->find($before, 'carte'), 'l\'écran qui précède ses cartes ne recule pas jusqu\'à elles');

		// Placée avant son écran dans la liste, la carte de même titre le suit encore, et une entrée sans écran de même
		// titre ne s'intercale pas entre eux
		$same = [
			$this->getEntry('card', 'Avoirs', 'Paramètres, Commercialisation', ['carte'], screen: 'screen'),
			$this->getEntry('screen', 'Commercialisation', 'Paramètres', ['carte']),
			$this->getEntry('homonym', 'Avoirs', 'Vente', ['carte']),
		];

		$this->assertEquals(['homonym', 'screen', 'card'], $this->find($same, 'carte'), 'l\'écran passe devant sa carte quel que soit l\'ordre des entrées, et l\'homonyme reste hors du groupe');

		// Les outils épinglés portent le chemin de la Boîte à outils sans en être les cartes
		$toolbox = [
			$this->getEntry('toolbox', 'Boite à outils', 'Production', ['carte']),
			$this->getEntry('tool', 'Aides agricoles', 'Production, Boite à outils', ['carte']),
			$this->getEntry('other', 'Besoins en fertilisation', 'Production', ['carte']),
		];

		$this->assertEquals(['tool', 'other', 'toolbox'], $this->find($toolbox, 'carte'), 'la Boîte à outils garde sa place derrière ses outils épinglés');

	}

	/**
	 * À rang égal, un écran passe avant une ressource d'aide, quel que soit l'alphabet ; une ressource d'un meilleur
	 * rang garde sa place, et une leçon trouvée par son seul texte vient après tout le reste.
	 */
	public function testAScreenComesBeforeAResource(): void {

		$resource = fn(string $key, string $title, bool $text = FALSE) => ['resource' => TRUE, 'text' => $text] + $this->getEntry($key, $title, '');

		$entries = [
			$resource('lesson', 'Avoirs et factures'),
			$this->getEntry('screen', 'Factures', 'Vente'),
			$resource('lesson-start', 'Facture du mois'),
			$this->getEntry('screen-terms', 'Ventes', 'Vente', ['facture']),
			$resource('lesson-text', 'Aaa', TRUE),
		];

		$this->assertEquals(['screen', 'lesson-start', 'lesson', 'screen-terms', 'lesson-text'], $this->find($entries, 'facture'), 'l\'écran avant la leçon au même rang, même quand l\'alphabet la mettrait devant, la leçon du titre avant l\'écran des mots-clés, le texte en dernier');

	}

	/**
	 * Quand aucune entrée ne porte tous les mots, la liste rend celles qui en portent le plus, marquées `partial`, sans
	 * rien changer à un texte dont chaque mot répond. Un seul mot, ou des petits mots seuls, ne déclenchent pas ce repli.
	 */
	public function testAPartialMatchRanksByTheWordsFound(): void {

		$entries = [
			$this->getEntry('planning', 'Planning', 'Production', ['heure', 'tâche']),
			$this->getEntry('vat', 'TVA', 'Paramètres, Général'),
			$this->getEntry('analyze', 'Synthèse', 'Gestion, Comptabilité', ['déclaration de TVA', 'taux réduit']),
			$this->getEntry('seedling', 'Semences et plants', 'Production, Cultures', ['graine']),
		];

		$this->assertEquals([], SearchUi::filter($entries, 'feuille d\'heures'), 'aucune entrée ne porte « feuille » et « heures »');
		$this->assertEquals(['planning'], $this->findPartial($entries, 'feuille d\'heures'), 'le Planning porte « heures »');
		$this->assertEquals(['analyze', 'vat'], $this->findPartial($entries, 'taux de TVA fiscale'), 'deux mots trouvés passent devant un seul');
		$this->assertEquals(['seedling'], $this->findPartial($entries, 'commander des graines'), '« graines » trouve « graine », « des » ne compte pas');

		$results = SearchUi::filterPartial($entries, 'feuille d\'heures');
		$this->assertTrue($results[0]['partial'], 'le résultat du repli est marqué');

		$this->assertEquals([], $this->findPartial($entries, 'feuille'), 'un seul mot ne se replie pas');
		$this->assertEquals([], $this->findPartial($entries, 'de la'), 'des petits mots seuls ne se replient pas');

		foreach(SearchUi::filter($entries, 'TVA') as $entry) {
			$this->assertFalse($entry['partial'], 'un texte dont chaque mot répond ne marque rien : '.$entry['key']);
		}

	}

	/**
	 * Dans le repli, un mot se compare à un mot entier : « jour » ne prend pas « journal », alors que « journaux » trouve
	 * « journal », et « journal » trouve « journaux ».
	 */
	public function testAPartialMatchComparesWholeWords(): void {

		$entries = [
			$this->getEntry('sale', 'Ventes', 'Vente, Commercialisation', ['commande']),
			$this->getEntry('journal', 'Livre journal', 'Gestion, Comptabilité'),
			$this->getEntry('codes', 'Les journaux', 'Paramètres, Comptabilité'),
		];

		$this->assertEquals(['sale'], $this->findPartial($entries, 'commandes du jour'), '« jour » ne commence pas un mot entier, « commandes » trouve Ventes');
		$this->assertEquals(['journal', 'codes'], $this->findPartial($entries, 'journaux livre'), 'le Livre journal porte les deux mots, Les journaux un seul');
		$this->assertEquals(['codes', 'journal'], $this->findPartial($entries, 'journaux fiscaux'), '« journaux » trouve « journal » comme « journaux », au même rang, dans l\'alphabet');
		$this->assertEquals(['journal', 'codes'], $this->findPartial($entries, 'journal fiscal'), 'et « journal » trouve « journaux », après le titre qu\'il commence');
		$this->assertEquals('journa', SearchUi::getWholeWord('journal'), '« journal » et « journaux » se rejoignent');
		$this->assertEquals('journa', SearchUi::getWholeWord('journaux'), 'sous la même forme');
		$this->assertEquals(SearchUi::getWholeWord('tableau'), SearchUi::getWholeWord('tableaux'), '« tableau » et « tableaux » se rejoignent');
		$this->assertEquals(SearchUi::getWholeWord('travail'), SearchUi::getWholeWord('travaux'), '« travail » et « travaux » se rejoignent');
		$this->assertEquals(['dashboard'], $this->findPartial([$this->getEntry('dashboard', 'Tableau de bord', 'Bureau'), $this->getEntry('journal', 'Livre journal', 'Gestion')], 'tableaux financiers'), '« tableaux » trouve « Tableau de bord »');

	}

	/**
	 * Dans le repli, à nombre de mots égal, un écran passe devant une carte de Paramètres, une ressource d'aide et un
	 * univers fermé, sans adresse : Entrée ouvre le premier résultat. Une leçon y entre par son nom.
	 */
	public function testAPartialMatchPutsOpenScreensFirst(): void {

		$entries = [
			SearchUi::getEntry(['key' => 'closed', 'url' => NULL, 'title' => 'Vente', 'path' => '', 'kind' => '', 'terms' => ['client'], 'icon' => '', 'section' => 'muted']),
			SearchUi::getEntry(['key' => 'lesson', 'url' => '/lesson', 'title' => 'Ajouter des clients', 'path' => 'Tutoriels', 'icon' => '', 'section' => 'brand', 'resource' => TRUE]),
			$this->getEntry('planning', 'Planning', 'Production', ['client']),
			$this->getEntry('card', 'Les clients et leurs groupes', 'Paramètres, Modules, Commercialisation', screen: 'commercialisation'),
		];

		$this->assertEquals(['planning', 'card', 'lesson', 'closed'], $this->findPartial($entries, 'retrouver un client'), 'l\'écran, la carte dont le titre porte le mot, la leçon par son nom, puis l\'univers fermé');

	}

	/**
	 * Le texte cherché ne sert jamais de motif : un texte qui en aurait la forme ne trouve que ce qui commence par
	 * ses mots, et la phrase « rien trouvé » le rend encodé.
	 */
	public function testTheQueryIsNeverAPattern(): void {

		$entries = [$this->getEntry('harvest', 'Récoltes', 'Production')];

		$this->assertEquals([], $this->find($entries, '.*'), 'un motif ne trouve rien');
		$this->assertEquals(['harvest'], $this->find($entries, 'réc.*'), 'seul le mot avant le motif compte');

		$html = new SearchUi()->getResults('<b>x</b>', [], [], FALSE);

		$this->assertTrue(str_contains($html, '&lt;b&gt;x&lt;/b&gt;'), 'le texte est encodé dans la phrase');
		$this->assertFalse(str_contains($html, '<b>x</b>'), 'le texte ne se rend jamais en balises');

		$this->assertEquals(SearchSetting::QUERY_MAX_LENGTH, mb_strlen(SearchLib::getQuery(str_repeat('é', 500))), 'le texte se coupe à sa longueur maximale');

		// Entrée compare `data-search-list` au champ tel quel (search.js, `openFirst()`) : la liste porte le texte reçu
		$received = ' <b>'.str_repeat('é', 120).'</b>'."\u{A0}";
		$html = new SearchUi()->getResults(SearchLib::getQuery($received), [$this->getEntry('harvest', 'Récoltes', 'Production')], [], FALSE, received: $received);
		$this->assertTrue(str_contains($html, 'data-search-list="'.encode($received).'"'), 'la liste porte le texte reçu, encodé, ni coupé ni raccourci');

	}

	/**
	 * « adhérer » mène à l'Abonnement pour qui gère la structure et pour qui tient sa comptabilité, même sans
	 * l'administrer, et ne trouve rien pour qui n'a aucun des deux droits.
	 */
	public function testJoiningLeadsToTheSubscriptionForWhoSeesIt(): void {

		$cases = [
			'admin' => [['admin' => TRUE], TRUE],
			'accounting-full' => [['accounting' => \structure\Role::FULL], TRUE],
			'none' => [[], FALSE],
		];

		foreach($cases as $profile => [$role, $expected]) {

			$this->connectAs(\structure\FixtureLib::F1, $role);

			$keys = array_column(new SearchUi()->find($this->getStructure(\structure\FixtureLib::F1), 'adherer'), 'key');

			// Sans le package des abonnements, aucun profil n'y est mené
			$expected = ($expected and \structure\StructureSetting::hasSubscriptionPackage());

			$this->assertEquals($expected, in_array('subscription-subscription', $keys, TRUE), $profile.' : « adhérer » '.($expected ? 'mène' : 'ne mène pas').' à l\'Abonnement');

		}

	}

	/** Une AMAP, un groupe ou un réseau n'ont pas de recherche : la page refuse. */
	public function testAnAmapHasNoSearch(): void {

		$this->connectAs(\structure\FixtureLib::A1, ['admin' => TRUE]);

		$eStructureAmap = $this->getStructure(\structure\FixtureLib::A1);

		if($this->assertDecorPresent($eStructureAmap->isAmap(), 'l\'AMAP du décor') === FALSE) {
			return;
		}

		$this->assertTrue($eStructureAmap->canRead(), 'son administrateur la lit');
		$this->assertFalse(SearchSetting::isEnabled($eStructureAmap), 'la recherche est fermée');
		$this->assertEquals(\NotExpectedAction::class, get_debug_type($this->executeRoute(\structure\FixtureLib::A1)), 'la page refuse');

		$this->connectAs(\structure\FixtureLib::F1, ['admin' => TRUE]);

		$this->assertEquals(\ViewAction::class, get_debug_type($this->executeRoute(\structure\FixtureLib::F1)), 'une ferme rend sa page');

	}

	/**
	 * Le drapeau éteint, celui de la production tant que la recherche n'est pas ouverte à tous : une ferme n'a plus de
	 * recherche, et la page refuse son administrateur. Le gabarit et l'accueil lisent le même prédicat.
	 */
	public function testFlagOffClosesSearch(): void {

		$this->connectAs(\structure\FixtureLib::F1, ['admin' => TRUE]);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);

		$this->assertTrue(SearchSetting::isEnabled($eStructure), 'drapeau allumé, la ferme a sa recherche');

		$enabledInitial = SearchSetting::$enabled;
		SearchSetting::$enabled = fn(\structure\Structure $eStructure): bool => FALSE;

		try {

			$this->assertFalse(SearchSetting::isEnabled($eStructure), 'drapeau éteint, la ferme n\'a plus de recherche');
			$this->assertEquals(\NotExpectedAction::class, get_debug_type($this->executeRoute(\structure\FixtureLib::F1)), 'drapeau éteint, la page refuse');

		} finally {
			SearchSetting::$enabled = $enabledInitial;
		}

	}

	private function findPartial(array $entries, string $query): array {
		return array_column(SearchUi::filterPartial($entries, $query), 'key');
	}

	private function find(array $entries, string $query): array {
		return array_column(SearchUi::filter($entries, $query), 'key');
	}

	private function getEntry(string $key, string $title, string $path, array $terms = [], string $preview = '', ?string $screen = NULL, bool $file = FALSE, ?string $universe = NULL): array {

		return SearchUi::getEntry([
			'file' => $file,
			'universe' => $universe,
			'key' => $key,
			'url' => '/'.$key,
			'title' => $title,
			'preview' => $preview,
			'path' => $path,
			'terms' => $terms,
			'icon' => '',
			'section' => 'production',
			'screen' => $screen,
		]);

	}

	/** Sans migration, comme `structure\MenuEntriesTest::getStructure()`. */
	private function getStructure(int $structureId): \structure\Structure {

		$eStructure = \structure\StructureLib::getById($structureId);

		if($eStructure->hasAccounting()) {
			\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);
		} else {
			\structure\Structure::setConnected($eStructure);
		}

		return $eStructure;

	}

	private function connectAs(int $structureId, array $role): void {

		$eUser = new \user\User(['id' => $this->userFabricated++]);
		\user\ConnectionLib::setOnline($eUser);

		// Un membre du décor de F1 prête ses vues, que le Bureau lit
		$eMember = \structure\Member::model()
			->select(\structure\Member::getSelection())
			->whereStructure(\structure\FixtureLib::F1)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->get();

		$eMember['structure'] = new \structure\Structure(['id' => $structureId]);
		$eMember['role'] = new \structure\Role($role + [
			'admin' => FALSE,
			'planning' => \structure\Role::DENIED,
			'selling' => FALSE,
			'productionAnalyze' => FALSE,
			'productionObserve' => FALSE,
			'productionExport' => FALSE,
			'commercialisationAnalyze' => FALSE,
			'accounting' => \structure\Role::DENIED,
			'accountingAnalyze' => FALSE,
			'accountingProof' => FALSE,
			'sections' => \structure\Role::ALL,
			'fqn' => NULL,
		]);

		\structure\MemberLib::clearCache();

		self::getMemberCache()->setValue(NULL, [
			$eUser['id'] => new \Collection([$structureId => $eMember]),
		]);

	}

	/** La page de la recherche jouée par le routeur, hors ajax, et l'action qu'elle lève, NULL sans action. */
	private function executeRoute(int $structureId): ?\Action {

		$thrown = $this->replayPage('search/search', '/ferme/{id}/chercher', 'GET', \user\ConnectionLib::getOnline(), ['id' => (string)$structureId]);

		if($thrown instanceof \Action) {
			return $thrown;
		} else if($thrown instanceof \structure\ReplayWithoutActionException) {
			return NULL;
		}

		throw $thrown;

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

}
?>

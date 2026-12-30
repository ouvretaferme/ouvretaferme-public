<?php
namespace search;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';

/**
 * Les cartes des écrans de Paramètres que « Chercher une page » propose sont celles que l'écran montre au lecteur,
 * ni plus ni moins : pour chaque profil, l'écran est joué par le routeur, et ses cartes n'entrent dans la recherche
 * que si sa page rend sa vue et que le menu y mène. La garde de chaque carte vient de la liste que l'écran lit
 * lui-même ; celle de la page est écrite une fois par écran dans `SearchUi`. Pour les profils du décor, le menu
 * refuse déjà ce que cette garde refuse : un membre sans rôle l'éprouve seule, par un appel direct à
 * `getCardEntries()`. Les cartes ne lisent pas la base de la structure.
 *
 * Une carte d'Exporter mène à l'écran et jamais au fichier, une même page ne sort qu'une fois, et « SumUp »,
 * « adhérer » et « encaisser par carte » trouvent leur page en premier sans règle écrite pour eux.
 *
 * Les profils sont ceux de `SearchEntriesTest`. Les pages jouées datent la visite du membre : chaque méthode tourne
 * dans une transaction annulée à sa fin.
 *
 * Lancement : dev/test package=search file=SearchSettings
 */
class SearchSettingsTest extends \dev\TransactionTest {

	use \structure\PageReplayFixture;

	/**
	 * Les écrans de Paramètres, chacun avec l'entrée du menu qui y mène, le préfixe de ses cartes dans la recherche et
	 * la page qui le rend.
	 */
	const SCREENS = [
		'production' => ['feature', 'settings-production', 'structure-card-production', ['structure/index', '/ferme/{id}/configuration/production', 'id']],
		'commercialisation' => ['feature', 'settings-commercialisation', 'structure-card-commercialisation', ['structure/index', '/ferme/{id}/configuration/commercialisation', 'id']],
		'accounting' => ['feature', 'settings-accounting', 'company-card', ['company/configuration', '/@/configuration/accounting', 'structure']],
		'export' => ['data', 'export', 'structure-card-export', ['structure/structure', 'export', 'id']],
		'import' => ['data', 'import', 'structure-card-import', ['structure/structure', 'import', 'id']],
	];

	/** Les cartes de Paramètres, Comptabilité, que la recherche propose : ni les journaux, ni ce qui lit la base. */
	const ACCOUNTING_SEARCHED = ['thirdParty', 'account', 'pattern'];

	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;
	private array $sharedInitial;
	private \Closure $enabledInitial;

	private int $userFabricated = 960000;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();
		$this->sharedInitial = self::getSharedCache()->getValue();
		$this->enabledInitial = \dashboard\DashboardSetting::$enabled;

		\dashboard\DashboardSetting::$enabled = fn(\structure\Structure $eStructure): bool => TRUE;

	}

	public function finalize(): void {

		\dashboard\DashboardSetting::$enabled = $this->enabledInitial;
		self::getSharedCache()->setValue(NULL, $this->sharedInitial);
		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Member::model();
	}

	/**
	 * La garde de page de `SearchUi::getCardEntries()`, appelée sans le menu, qui refuse déjà ce que ces gardes
	 * refusent. Trois profils de F1 séparent les gardes : le membre sans rôle, qu'elles refusent toutes ; le comptable,
	 * que `canSettingsCommercialisation` et `canManageAccounting` acceptent et que `canManage` et `canPersonalData`
	 * refusent ; l'administrateur, qu'elles acceptent toutes. Chaque écran rend des cartes au profil exactement quand
	 * la garde de sa page l'accepte, ce qui fait rougir une garde remplacée par une autre qui ne la vaut pas.
	 *
	 * Deux couples ne se séparent par aucun profil, et ce test ne voit pas qu'on les intervertisse :
	 * - `canManage` et `canPersonalData`, la seconde rendant la première (`Structure::canPersonalData()`) ;
	 * - `canSettingsCommercialisation` et `canManageAccounting`, que seul séparerait un administrateur sans le droit de
	 *   la comptabilité, alors qu'un administrateur passe toute garde de rôle, ou une structure sans application de
	 *   comptabilité, que le décor du poste n'a pas.
	 */
	public function testThePageGuardHoldsWithoutTheMenu(): void {

		$guards = [
			'production' => fn(\structure\Structure $eStructure) => $eStructure->canManage(),
			'commercialisation' => fn(\structure\Structure $eStructure) => $eStructure->canSettingsCommercialisation(),
			'accounting' => fn(\structure\Structure $eStructure) => $eStructure->canManageAccounting(),
			'export' => fn(\structure\Structure $eStructure) => $eStructure->canPersonalData(),
			'import' => fn(\structure\Structure $eStructure) => $eStructure->canManage(),
		];

		$profiles = [
			'sans rôle' => [],
			'comptable' => ['accounting' => \structure\Role::FULL],
			'administrateur' => ['admin' => TRUE],
		];

		foreach($profiles as $profile => $role) {

			$this->connectAs($this->getMemberTemplate(), \structure\FixtureLib::F1, $role);

			$eStructure = $this->getStructure(\structure\FixtureLib::F1);

			if($profile === 'comptable') {
				$separated = ($eStructure->canSettingsCommercialisation() and $eStructure->canManageAccounting() and $eStructure->canManage() === FALSE and $eStructure->canPersonalData() === FALSE);
				if($this->assertDecorPresent($separated, 'le comptable de F1 sépare les gardes de la Commercialisation et de la Comptabilité de celles de la gestion') === FALSE) {
					return;
				}
			}

			foreach(self::SCREENS as $screen => [$tab, $name]) {

				$pages = $this->getPages($screen, $this->getStructure(\structure\FixtureLib::F1));

				if($this->assertDecorPresent($pages !== [], 'la liste '.$screen.' rend des pages au profil '.$profile.' de F1') === FALSE) {
					continue;
				}

				$isAccepted = $guards[$screen]($this->getStructure(\structure\FixtureLib::F1));
				$cards = $this->getCardEntries($this->getStructure(\structure\FixtureLib::F1), $tab, $name);

				$this->assertEquals($isAccepted, $cards !== [], 'la garde de page de '.$screen.' pour le profil '.$profile);

			}

		}

	}

	/**
	 * La recherche se rejoue à chaque lettre tapée : ses cartes ne lisent que la base commune. Les mémos des réglages
	 * (`structure\ConfLib`) sont vidés, puis chaque écran du menu de l'administrateur rend ses cartes sous la trace
	 * des requêtes, dont aucune ne lit une table des packages que porte une base de structure
	 * (`StructureSetting::getPackages()`), quelle que soit la base où elle part : une structure qui n'ouvre pas la
	 * sienne envoie la lecture vers la base commune, ou vers celle qu'une structure lue avant elle a laissée ouverte.
	 * Chaque structure de la boucle se juge ainsi sans dépendre de celles qui la précèdent.
	 */
	public function testTheCardsDoNotReadTheStructureDatabase(): void {

		foreach([\structure\FixtureLib::F1, \structure\FixtureLib::F3] as $structureId) {

			$this->connectAs($this->getMemberTemplate(), $structureId, ['admin' => TRUE]);

			$eStructure = $this->getStructure($structureId);
			$table = self::getStructureTablePattern();
			$menu = new \structure\MenuUi()->getOpenEntries(clone $eStructure);

			foreach(get_declared_classes() as $class) {
				if(in_array(\structure\ConfLib::class, class_uses($class), TRUE)) {
					new \ReflectionProperty($class, 'cachedByStructure')->setValue(NULL, []);
				}
			}

			$cards = [];

			$queries = \Database::capture(function() use($menu, $eStructure, &$cards): void {
				foreach($menu as $entry) {
					array_push($cards, ...$this->getCardEntries(clone $eStructure, $entry['tab'], $entry['name']));
				}
			});

			$this->assertTrue($cards !== [], 'l\'administrateur de '.$structureId.' voit des cartes');
			// Le témoin : les cartes lisent la base commune, et la capture le voit
			$this->assertTrue($queries !== [], 'les cartes de '.$structureId.' envoient des requêtes');

			$rank = $this->findQuery($queries, fn(string $query) => preg_match($table, $query) === 1);
			$this->assertEquals(NULL, $rank, 'les cartes de '.$structureId.' lisent une table d\'une base de structure'.($rank === NULL ? '' : ' : '.$queries[$rank]));

		}

	}

	public function testTheCardsAreThoseOfTheScreen(): void {

		$eMemberTemplate = $this->getMemberTemplate();

		if($this->assertDecorPresent($eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$differences = [];
		$screensOpen = [];

		foreach(SearchEntriesTest::STRUCTURES as $structureId => $code) {

			foreach($this->getMembers($structureId) as $email => $eUser) {
				\user\ConnectionLib::setOnline($eUser);
				\structure\MemberLib::clearCache();
				$differences += $this->compare($structureId, $code.'/'.$email, $screensOpen);
			}

			foreach(SearchEntriesTest::ROLES as $name => $role) {
				$this->connectAs($eMemberTemplate, $structureId, $role);
				$differences += $this->compare($structureId, $code.'/'.$name, $screensOpen);
			}

		}

		$this->assertEquals([], $differences, 'les cartes de la recherche ne sont pas celles que l\'écran montre');
		$this->assertEquals(array_keys(self::SCREENS), array_keys(array_intersect_key(self::SCREENS, $screensOpen)), 'chaque écran s\'ouvre à au moins un profil du décor');

	}

	/**
	 * Les profils que la fiche de sécurité nomme : un membre sans rôle comptable d'une ferme qui tient sa comptabilité,
	 * dont la page de la Comptabilité des Paramètres refuse l'accès ; un comptable qui n'administre pas ; l'école et le
	 * partage, qui ne voient aucune carte.
	 */
	public function testTheProfilesTheSecurityNames(): void {

		$eMemberTemplate = $this->getMemberTemplate();

		$this->connectAs($eMemberTemplate, \structure\FixtureLib::F1, ['selling' => TRUE]);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);

		if($this->assertDecorPresent($eStructure->acceptAccounting(), 'F1 accepte la comptabilité') === FALSE) {
			return;
		}

		$this->assertEquals([], $this->getCardKeys($eStructure, 'company-card'), 'qui vend sans rôle comptable ne voit aucune carte de la Comptabilité');
		$this->assertTrue(get_debug_type($this->executeScreen('accounting', \structure\FixtureLib::F1)) !== \ViewAction::class, 'et sa page ne rend pas sa vue');

		$this->connectAs($eMemberTemplate, \structure\FixtureLib::F1, ['accounting' => \structure\Role::FULL]);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);

		$this->assertEquals(['structure-card-commercialisation-preaccounting'], $this->getCardKeys($eStructure, 'structure-card-commercialisation'), 'le comptable ne voit de la Commercialisation que la Précomptabilité');

		foreach(['structure-card-production', 'structure-card-export', 'structure-card-import'] as $prefix) {
			$this->assertEquals([], $this->getCardKeys($eStructure, $prefix), 'le comptable ne voit aucune carte '.$prefix);
		}

		foreach([\structure\FixtureLib::F1, \structure\FixtureLib::F2] as $structureId) {

			$this->connectAsVisitor();
			$eStructure = $this->getStructure($structureId);
			$eStructure['producerType'] = \structure\Structure::SCHOOL;

			$this->assertEquals([], $this->getCardKeys($eStructure, ''), 'l\'école ne voit aucune carte');

			$this->connectAsVisitor();
			$this->share($structureId);

			$this->assertEquals([], $this->getCardKeys($this->getStructure($structureId), ''), 'le partage de la production ne voit aucune carte');

		}

	}

	/**
	 * Pour qui administre une ferme du décor : « sumup » rend SumUp en premier, « encaisser par carte » les modes de règlement, Stripe et SumUp,
	 * « adhérer » l'Abonnement en premier ; aucune entrée ne mène à un fichier, et aucune page ne sort deux fois.
	 */
	public function testTheFirstResultsAndTheAddresses(): void {

		$this->connectAs($this->getMemberTemplate(), \structure\FixtureLib::F1, ['admin' => TRUE]);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);
		$entries = new SearchUi()->getEntries(clone $eStructure);
		$keys = array_column($entries, 'key');

		if($this->assertDecorPresent(in_array('structure-card-commercialisation-sumup', $keys, TRUE), 'la carte SumUp chez l\'administrateur de F1') === FALSE) {
			return;
		}

		$this->assertEquals('structure-card-commercialisation-sumup', first(SearchUi::filter($entries, 'sumup'))['key'], '« sumup » rend SumUp en premier');

		$found = array_column(SearchUi::filter($entries, 'encaisser par carte'), 'key');
		sort($found);

		$this->assertEquals(['structure-card-commercialisation-methods', 'structure-card-commercialisation-stripe', 'structure-card-commercialisation-sumup'], $found, '« encaisser par carte » rend les modes de règlement, Stripe et SumUp');

		if(\structure\StructureSetting::hasSubscriptionPackage()) {
			$this->assertEquals('subscription-subscription', first(SearchUi::filter($entries, 'adhérer'))['key'], '« adhérer » rend l\'Abonnement en premier');
		} else {
			$this->assertFalse(in_array('subscription-subscription', $keys, TRUE), 'sans le package des abonnements, aucune entrée n\'y mène');
		}

		$production = array_column(array_filter(new \structure\MenuUi()->getOpenEntries(clone $eStructure), fn(array $entry) => $entry['name'] === 'settings-production'), 'url');
		$crop = array_column(array_filter($entries, fn(array $entry) => $entry['key'] === 'structure-card-production-crop'), 'url');

		$this->assertEquals($production, $crop, '« Les cultures », dont l\'adresse lit la base de la structure, mène à l\'écran de la Production');

		foreach(['exporter' => 'data-export', 'importer' => 'data-import'] as $query => $screen) {

			$found = array_column(SearchUi::filter($entries, $query), 'key');
			$cards = array_filter($found, fn(string $key) => str_starts_with($key, 'structure-card-'.substr($screen, 5).'-'));

			$this->assertTrue(count($cards) > 1, '« '.$query.' » trouve des cartes de l\'écran');
			$this->assertEquals('structure-'.$screen, first($found), '« '.$query.' » rend l\'écran avant ses cartes');

		}

		$exportCards = array_filter($entries, fn(array $entry) => str_starts_with($entry['key'], 'structure-card-export-'));

		$this->assertTrue($exportCards !== [], 'l\'administrateur voit les cartes d\'Exporter');
		foreach($exportCards as $entry) {
			$this->assertEquals(\structure\StructureUi::urlDataExport($eStructure).'#'.\structure\StructureUi::getExportAnchor(substr($entry['key'], strlen('structure-card-export-'))), $entry['url'], $entry['key'].' mène à sa carte sur l\'écran');
		}

		// L'écran porte l'ancre de chaque carte, une fois : c'est là que le résultat arrive
		$html = new \structure\StructureUi()->export($eStructure, 2026, 2025);

		foreach($exportCards as $entry) {
			$this->assertEquals(1, substr_count($html, 'id="'.substr($entry['url'], strpos($entry['url'], '#') + 1).'"'), $entry['key'].' : l\'écran porte son ancre');
		}

		// search.js arrête la page d'une carte annuelle sur l'élément que nomme `data-export-year` : il est sur l'écran
		$this->assertEquals(1, preg_match('/data-export-year="([^"]+)"/', $html, $match), 'les cartes annuelles nomment où la page s\'arrête');
		$this->assertEquals(1, substr_count($html, 'id="'.$match[1].'"'), 'l\'écran porte cet arrêt, une fois');

		$files = array_filter(array_column($entries, 'url'), fn(string $url) => str_contains($url, 'csv:export') or str_contains($url, 'download'));
		$this->assertEquals([], array_values($files), 'aucune entrée ne mène à un fichier');

		$signatures = array_map(fn(array $entry) => $entry['url'].' '.implode(' ', SearchUi::getWords($entry['title'])), $entries);
		$this->assertEquals([], array_values(array_unique(array_diff_assoc($signatures, array_unique($signatures)))), 'aucune page ne sort deux fois sous le même nom');

	}

	/**
	 * La recherche jouée comme la page la joue à chaque lettre tapée, sous chaque rôle du décor et chaque membre de
	 * chaque structure : la route `query`, le texte « banque » dans `q`, entouré d'espaces sous les rôles, puis la liste
	 * que sa vue rend, qui porte le texte tel qu'il a été envoyé. Rien ne
	 * connecte la structure avant la route, comme dans une requête du navigateur : une structure sans comptabilité ne
	 * l'est jamais, et une liste qui lirait la structure connectée au lieu de la sienne lèverait.
	 */
	public function testTheSearchRendersAsThePagePlaysIt(): void {

		$eMemberTemplate = $this->getMemberTemplate();

		if($this->assertDecorPresent($eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$errors = [];
		$withoutAccounting = FALSE;

		foreach(SearchEntriesTest::STRUCTURES as $structureId => $code) {

			$withoutAccounting = ($withoutAccounting or \structure\StructureLib::getById($structureId)->hasAccounting() === FALSE);

			foreach($this->getMembers($structureId) as $email => $eUser) {
				\user\ConnectionLib::setOnline($eUser);
				\structure\MemberLib::clearCache();
				$errors[$code.'/'.$email] = $this->playSearch($structureId, 'banque');
			}

			foreach(SearchEntriesTest::ROLES as $name => $role) {
				$this->connectAs($eMemberTemplate, $structureId, $role);
				$errors[$code.'/'.$name] = $this->playSearch($structureId, ' banque ');
			}

		}

		$this->assertDecorPresent($withoutAccounting, 'une structure du décor sans comptabilité');
		$this->assertEquals([], array_filter($errors), 'la recherche ne se rend pas comme la page la joue');

	}

	/**
	 * Les listes de cartes ne lisent que la structure qu'elles reçoivent, sous chaque rôle du décor : appelées sans
	 * structure connectée, comme la recherche d'une structure sans comptabilité, ou quand une autre l'est, elles ne
	 * lèvent pas et rendent les adresses qu'elles rendent quand la leur l'est.
	 */
	public function testTheListsReadOnlyTheirStructure(): void {

		$eMemberTemplate = $this->getMemberTemplate();

		if($this->assertDecorPresent($eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$differences = [];

		foreach(SearchEntriesTest::STRUCTURES as $structureId => $code) {

			$eStructureOther = \structure\StructureLib::getById(($structureId === \structure\FixtureLib::F2) ? \structure\FixtureLib::F1 : \structure\FixtureLib::F2);

			foreach(SearchEntriesTest::ROLES as $name => $role) {

				$this->connectAs($eMemberTemplate, $structureId, $role);
				$eStructure = \structure\StructureLib::getById($structureId);

				$this->connectOnly($eStructure);
				$expected = $this->getUrls($eStructure);

				// Chaque résultat d'Exporter mène à l'ancre de sa carte sur l'écran (`/ecran` pour ce harnais), jamais au fichier
				foreach($expected as $key => $url) {
					if(str_starts_with($key, 'search-export/') and $url !== '/ecran#'.\structure\StructureUi::getExportAnchor(substr($key, strlen('search-export/structure-card-export-')))) {
						$differences[$code.'/'.$name.'/ancre'][$key] = $url;
					}
				}

				foreach(['aucune' => NULL, 'une autre' => $eStructureOther] as $connected => $eStructureConnected) {

					$this->connectOnly($eStructureConnected);

					try {
						$urls = $this->getUrls($eStructure);
					} catch(\Exception $e) {
						$urls = $e->getMessage();
					}

					if($urls !== $expected) {
						$differences[$code.'/'.$name.'/'.$connected] = is_string($urls) ? $urls : array_diff_assoc($urls, $expected);
					}

				}

			}

		}

		$this->assertEquals([], $differences, 'une liste lit la structure connectée au lieu de la sienne');

	}

	/**
	 * Pour un profil, écran par écran : les cartes que la recherche propose, et celles de la liste de l'écran quand sa
	 * page rend sa vue et que le menu y mène.
	 *
	 * @return array [profil => [écran => ['recherche' => …, 'écran' => …]]], vide quand tout tient
	 */
	private function compare(int $structureId, string $profile, array &$screensOpen): array {

		$eStructure = $this->getStructure($structureId);
		$menu = array_map(fn(array $entry) => $entry['tab'].'/'.$entry['name'], new \structure\MenuUi()->getOpenEntries(clone $eStructure));

		$differences = [];

		foreach(self::SCREENS as $screen => [$tab, $name, $prefix]) {

			$found = $this->getCardKeys($this->getStructure($structureId), $prefix);

			$isOpen = (
				in_array($tab.'/'.$name, $menu, TRUE) and
				get_debug_type($this->executeScreen($screen, $structureId)) === \ViewAction::class
			);

			if($isOpen) {
				$screensOpen[$screen] = TRUE;
				$expected = array_map(fn(string $key) => $prefix.'-'.$key, array_keys($this->getPages($screen, $this->getStructure($structureId))));
			} else {
				$expected = [];
			}

			sort($expected);

			if($found !== $expected) {
				$differences[$screen] = ['recherche' => $found, 'écran' => $expected];
			}

		}

		return ($differences === []) ? [] : [$profile => $differences];

	}

	/**
	 * Les adresses des cinq listes, chacune sous la clé de sa liste et de sa page. Une adresse qu'une fonction calcule au
	 * rendu de l'écran vaut 'fonction', puisque la recherche ne l'appelle jamais. Ce test, publié, ne nomme pas le
	 * package de la comptabilité : il lit les adresses de sa liste dans les entrées de la recherche.
	 *
	 * @return array [clé => adresse]
	 */
	private function getUrls(\structure\Structure $eStructure): array {

		$lists = [
			'production' => \structure\StructureUi::getSettingsProductionPages(clone $eStructure),
			'commercialisation' => \structure\StructureUi::getSettingsCommercialisationPages(clone $eStructure),
			'export' => \structure\StructureUi::getExportPages(clone $eStructure),
			'import' => \structure\StructureUi::getImportPages(clone $eStructure),
			'accounting' => array_column($this->getCardEntries(clone $eStructure, 'feature', 'settings-accounting'), NULL, 'key'),
			'search-export' => array_column($this->getCardEntries(clone $eStructure, 'data', 'export'), NULL, 'key'),
		];

		$urls = [];

		foreach($lists as $list => $pages) {
			foreach($pages as $key => $page) {
				$urls[$list.'/'.$key] = ($page['url'] instanceof \Closure) ? 'fonction' : $page['url'];
			}
		}

		return $urls;

	}

	/** Seule la structure connectée change, aucune base : les listes ne lisent que la base commune. */
	private function connectOnly(?\structure\Structure $eStructure): void {

		if($eStructure === NULL) {
			\structure\Structure::resetConnected();
		} else {
			\structure\Structure::setConnected($eStructure);
		}

	}

	/**
	 * `/search/search:query?id=…&q=$query`, la requête de chaque lettre tapée, jouée par le routeur sans structure
	 * connectée avant elle, puis la liste que sa vue rend (`search.v.php`, vue `query`), sans le gabarit ajax, qui lit
	 * la session du navigateur. Rend ce qu'elle a levé, une liste qui ne porte pas le texte envoyé, ou une chaîne vide.
	 */
	private function playSearch(int $structureId, string $query): string {

		$thrown = $this->replayPage('search/search', 'query', 'GET', \user\ConnectionLib::getOnline(), ['id' => (string)$structureId, 'q' => $query]);

		if($thrown instanceof \structure\ReplayWithoutActionException) {
			return 'la page ne lève aucune vue';
		} else if($thrown instanceof \ViewAction === FALSE) {
			return get_class($thrown).' '.$thrown->getMessage();
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		try {
			$html = new SearchUi()->getList($data->eStructure, $data->query, $data->received, $data->cLesson, $data->cFaq, $data->excerpts, $data->all, $data->hasFaq);
			// Entrée compare la liste au champ tel quel (search.js, `openFirst()`) : une liste rendue porte le texte envoyé
			if(str_contains($html, 'data-search-list=') and str_contains($html, 'data-search-list="'.encode($query).'"') === FALSE) {
				return 'la liste ne porte pas le texte envoyé';
			}
			return '';
		} catch(\Throwable $e) {
			return get_class($e).' '.$e->getMessage().' '.str_replace(LIME_DIRECTORY.'/', '', $e->getFile()).':'.$e->getLine();
		}

	}

	/** Les pages que l'écran rend en cartes, lues dans la liste qu'il lit lui-même. */
	private function getPages(string $screen, \structure\Structure $eStructure): array {

		return match($screen) {
			'production' => \structure\StructureUi::getSettingsProductionPages($eStructure),
			'commercialisation' => \structure\StructureUi::getSettingsCommercialisationPages($eStructure),
			// Les pages de la Comptabilité que la liste ouvre à la recherche (`search`), écrites ici : le test, publié, ne
			// nomme pas le package de la comptabilité, qui ne l'est pas encore
			'accounting' => array_flip(self::ACCOUNTING_SEARCHED),
			'export' => \structure\StructureUi::getExportPages($eStructure),
			'import' => \structure\StructureUi::getImportPages($eStructure),
		};

	}

	/**
	 * Le motif d'une table des packages que porte une base de structure, nommée du package seul (`plant`) ou suivie de
	 * son module (`mapConfiguration`), quelle que soit la base où part la requête. La base n'ancre pas le motif : une
	 * structure qui n'ouvre pas la sienne envoie sa lecture vers la base commune. Un package de la base commune dont
	 * le nom prolonge celui d'un package de structure (`ediRegister` après `edi`, et ses tables `ediRegisterHistory`,
	 * `ediRegisterMandate`, `ediRegisterTransmission`) est écarté par son nom.
	 */
	private static function getStructureTablePattern(): string {

		$packages = \structure\StructureSetting::getPackages();

		$commons = array_filter(
			array_keys(\Package::getList()),
			fn(string $package) => in_array($package, $packages, TRUE) === FALSE and array_filter($packages, fn(string $structurePackage) => str_starts_with($package, $structurePackage)) !== []
		);

		$exclude = ($commons === []) ? '' : '(?!(?:'.implode('|', $commons).')(?:[A-Z]|`))';

		return '/`[^`]+`\.`('.$exclude.'(?:'.implode('|', $packages).')(?:[A-Z][^`]*)?)`/';

	}

	/** `SearchUi::getCardEntries()` pour l'entrée de menu `$tab`/`$name`, sans le menu qui la garde aussi. */
	private function getCardEntries(\structure\Structure $eStructure, string $tab, ?string $name): array {
		return new \ReflectionMethod(SearchUi::class, 'getCardEntries')->invoke(new SearchUi(), $eStructure, $tab, $name, 'structure-ecran', '/ecran', 'Paramètres');
	}

	private function getCardKeys(\structure\Structure $eStructure, string $prefix): array {

		$keys = array_column(new SearchUi()->getEntries(clone $eStructure), 'key');
		$keys = array_values(array_filter($keys, fn(string $key) => str_contains($key, '-card-') and str_starts_with($key, $prefix)));

		sort($keys);

		return $keys;

	}

	/** La page de l'écran jouée par le routeur, hors ajax, et l'action qu'elle lève, NULL sans action. */
	private function executeScreen(string $screen, int $structureId): ?\Action {

		[$request, $route, $parameter] = self::SCREENS[$screen][3];

		$thrown = $this->replayPage($request, $route, 'GET', \user\ConnectionLib::getOnline(), [$parameter => (string)$structureId, 'id' => (string)$structureId]);

		if($thrown instanceof \Action) {
			return $thrown;
		} else if($thrown instanceof \structure\ReplayWithoutActionException) {
			return NULL;
		}

		throw $thrown;

	}

	private function getMemberTemplate(): \structure\Member {

		return \structure\Member::model()
			->select(\structure\Member::getSelection())
			->whereStructure(\structure\FixtureLib::F1)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->get();

	}

	/**
	 * Sans migration, comme `structure\MenuEntriesTest::getStructure()`, mais une structure sans comptabilité n'est pas
	 * connectée : la recherche ne la connecte pas, et une liste qui lirait la structure connectée lèverait comme sur la
	 * page.
	 */
	private function getStructure(int $structureId): \structure\Structure {

		$eStructure = \structure\StructureLib::getById($structureId);

		if($eStructure->hasAccounting()) {
			\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);
		} else {
			\structure\Structure::resetConnected();
		}

		return $eStructure;

	}

	/**
	 * @return array [adresse => utilisateur]
	 */
	private function getMembers(int $structureId): array {

		$cMember = \structure\Member::model()
			->select([
				'user' => ['email']
			])
			->whereStructure($structureId)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$members = [];

		foreach($cMember as $eMember) {
			$members[$eMember['user']['email']] = $eMember['user'];
		}

		return $members;

	}

	private function connectAs(\structure\Member $eMemberTemplate, int $structureId, array $role): void {

		$eUser = new \user\User(['id' => $this->userFabricated++]);
		\user\ConnectionLib::setOnline($eUser);

		$eMember = clone $eMemberTemplate;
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

	/** Un compte connecté, membre d'aucune structure. */
	private function connectAsVisitor(): void {

		$eUser = new \user\User(['id' => $this->userFabricated++]);
		\user\ConnectionLib::setOnline($eUser);

		\structure\MemberLib::clearCache();

		self::getMemberCache()->setValue(NULL, [
			$eUser['id'] => new \Collection(),
		]);

	}

	/** Le partage de la production par un groupe dont le compte connecté est membre, comme `SearchEntriesTest::share()`. */
	private function share(int $structureId): void {

		$eUser = \user\ConnectionLib::getOnline();
		$key = $structureId."\0".$eUser['id']."\0".'shareProduction'."\0".\user\ConnectionLib::getRestrictionKey();

		$shared = self::getSharedCache()->getValue();
		$shared[$key] = TRUE;
		self::getSharedCache()->setValue(NULL, $shared);

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

	private static function getSharedCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\Structure::class, 'sharedWithCommunity');
	}

}
?>

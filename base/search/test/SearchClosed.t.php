<?php
namespace search;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';

/**
 * Ce que « Chercher une page » montre au-delà des écrans ouverts : l'univers fermé au membre, l'écran de Gestion d'une
 * structure sans comptabilité, la liste coupée avant « Voir les N autres », et les exemples de la phrase « rien
 * trouvé ».
 *
 * Un univers fermé ne dit que ce que le type de la structure, son identité légale et ses applications décident
 * (`MenuUi::getClosedUniverses()`) : aucun administrateur n'en reçoit, la production éteinte comprise ; deux fermes
 * qui ne diffèrent que par ce qu'elles ont activé (F2 tient sa comptabilité, F3 non et a la facturation électronique)
 * rendent les mêmes au même profil ; et un lecteur qui n'est pas membre n'en reçoit aucun.
 *
 * Les profils sont des membres fabriqués par jeu de droits, injectés dans le cache de `MemberLib` comme
 * `SearchEntriesTest`. Aucune écriture en base : la production éteinte se pose sur la configuration gardée en mémoire,
 * remise ensuite.
 *
 * Lancement : dev/test package=search file=SearchClosed
 */
class SearchClosedTest extends \Test {

	use \structure\PageReplayFixture;

	const STRUCTURES = [
		\structure\FixtureLib::F1 => 'F1',
		\structure\FixtureLib::F2 => 'F2',
		\structure\FixtureLib::F3 => 'F3',
		\structure\FixtureLib::B1 => 'B1',
	];

	const ROLES = [
		'admin' => ['admin' => TRUE, 'planning' => \structure\Role::FULL, 'selling' => TRUE, 'accounting' => \structure\Role::FULL, 'productionAnalyze' => TRUE, 'commercialisationAnalyze' => TRUE, 'accountingAnalyze' => TRUE],
		'planning-full' => ['planning' => \structure\Role::FULL],
		'planning-limited' => ['planning' => \structure\Role::LIMITED],
		'selling' => ['selling' => TRUE],
		'accounting-full' => ['accounting' => \structure\Role::FULL],
		'accounting-limited' => ['accounting' => \structure\Role::LIMITED],
		'accounting-analyze' => ['accountingAnalyze' => TRUE],
		'production-observe' => ['productionAnalyze' => TRUE, 'productionObserve' => TRUE],
		'commercialisation-analyze' => ['commercialisationAnalyze' => TRUE],
		'none' => [],
	];

	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;
	private array $sharedInitial;
	private \Closure $enabledInitial;
	private \structure\Member $eMemberTemplate;

	private int $userFabricated = 945000;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();
		$this->sharedInitial = self::getSharedCache()->getValue();
		$this->enabledInitial = \dashboard\DashboardSetting::$enabled;

		// Le Bureau ouvert, quel que soit le drapeau du poste, comme `SearchEntriesTest`
		\dashboard\DashboardSetting::$enabled = fn(\structure\Structure $eStructure): bool => TRUE;

		$eMember = \structure\Member::model()
			->select(\structure\Member::getSelection())
			->whereStructure(\structure\FixtureLib::F1)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->get();

		$this->eMemberTemplate = $eMember;

	}

	public function finalize(): void {

		\dashboard\DashboardSetting::$enabled = $this->enabledInitial;
		self::getSharedCache()->setValue(NULL, $this->sharedInitial);
		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	public function testAdministratorsHaveNoClosedEntry(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		foreach(self::STRUCTURES as $structureId => $code) {
			$this->connectAs($structureId, self::ROLES['admin']);
			$this->assertEquals([], $this->getClosed($this->getStructure($structureId)), $code.' : l\'administrateur n\'a aucun univers fermé');
		}

		// La production éteinte ferme l'univers Production à tous, administrateur compris : il n'a personne à qui la demander
		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['admin']);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);
		$eFeature = $eStructure->conf(\structure\Feature::class);
		$production = $eFeature['production'];

		try {

			$eFeature['production'] = FALSE;

			$this->assertFalse(array_key_exists('production', new \structure\MenuUi()->getUniverses($eStructure)), 'F1 production éteinte : l\'univers Production quitte le menu');
			$this->assertEquals([], $this->getClosed($eStructure), 'F1 production éteinte : l\'administrateur n\'a aucun univers fermé');

			$this->connectAs(\structure\FixtureLib::F1, self::ROLES['selling']);
			$this->assertEquals(['structure-closed-accounting', 'structure-closed-settings'], array_keys($this->getClosed($eStructure)), 'F1 production éteinte : le vendeur ne reçoit pas Production');

		} finally {
			$eFeature['production'] = $production;
		}

	}

	/**
	 * Les univers fermés d'un profil ne dépendent pas de ce que la structure a activé : F2, qui tient sa comptabilité,
	 * et F3, sans comptabilité et avec la facturation électronique, rendent les mêmes, avec les mêmes mots.
	 */
	public function testClosedEntriesDependOnTheTypeOnly(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$eStructureF2 = $this->getStructure(\structure\FixtureLib::F2);
		$eStructureF3 = $this->getStructure(\structure\FixtureLib::F3);

		if($this->assertDecorPresent(($eStructureF2->hasAccounting() and $eStructureF3->hasAccounting() === FALSE), 'F2 qui tient sa comptabilité et F3 qui ne la tient pas') === FALSE) {
			return;
		}

		foreach(self::ROLES as $name => $role) {

			$this->connectAs(\structure\FixtureLib::F2, $role);
			$closedF2 = array_map(fn(array $entry) => [$entry['title'], $entry['terms']], $this->getClosed($this->getStructure(\structure\FixtureLib::F2)));

			$this->connectAs(\structure\FixtureLib::F3, $role);
			$closedF3 = array_map(fn(array $entry) => [$entry['title'], $entry['terms']], $this->getClosed($this->getStructure(\structure\FixtureLib::F3)));

			$this->assertEquals($closedF2, $closedF3, $name.' : F2 et F3 rendent les mêmes univers fermés');

		}

		$expected = [
			'selling' => ['structure-closed-production', 'structure-closed-accounting', 'structure-closed-settings'],
			'accounting-full' => ['structure-closed-production', 'structure-closed-commercialisation'],
			'none' => ['structure-closed-production', 'structure-closed-commercialisation', 'structure-closed-accounting', 'structure-closed-settings'],
		];

		foreach($expected as $name => $keys) {
			$this->connectAs(\structure\FixtureLib::F1, self::ROLES[$name]);
			$this->assertEquals($keys, array_keys($this->getClosed($this->getStructure(\structure\FixtureLib::F1))), 'F1/'.$name.' : les univers fermés');
		}

	}

	/**
	 * Les états de `MenuUi::getClosedUniverses()` recopient la part d'état des gardes `assert*` que lit
	 * `getUniverses()` : ce test les tient ensemble sans écrire la règle une troisième fois. L'administrateur a tous
	 * les droits, donc ses univers sont exactement ceux dont la part d'état est vraie ; les univers fermés d'un profil
	 * sont alors ceux de l'administrateur qu'il n'ouvre pas, ni plus ni moins, et ses univers ouverts en sont une
	 * partie. Une garde qui gagne ou perd une condition d'état sans que sa copie suive sépare les deux listes.
	 * L'AMAP A1 et le groupe G3 y entrent, que la recherche refuse : la règle est celle du menu, et G3 est la seule
	 * structure du décor dont la vente n'existe pas (`acceptCommercialisation()`).
	 */
	public function testClosedUniversesFollowTheGuards(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$menuUi = new \structure\MenuUi();

		$check = function(int $structureId, string $code, ?\Closure $prepare = NULL) use ($menuUi): void {

			$universes = function(array $role) use ($structureId, $prepare): \structure\Structure {
				$this->connectAs($structureId, $role);
				$eStructure = $this->getStructure($structureId);
				if($prepare !== NULL) {
					$prepare($eStructure);
				}
				return $eStructure;
			};

			$eStructure = $universes(self::ROLES['admin']);
			$accepted = array_keys($menuUi->getUniverses($eStructure));

			foreach(self::ROLES as $name => $role) {

				$eStructure = $universes($role);

				$open = array_keys($menuUi->getUniverses($eStructure));
				$closed = $menuUi->getClosedUniverses($eStructure);

				$this->assertEquals([], array_values(array_diff($open, $accepted)), $code.'/'.$name.' : un univers ouvert l\'est aussi à l\'administrateur');
				$this->assertEquals(array_values(array_diff($accepted, $open)), array_keys($closed), $code.'/'.$name.' : les univers fermés sont ceux de l\'administrateur que le profil n\'ouvre pas');

				foreach($closed as $universe => [, , , $accept]) {
					$this->assertTrue($accept($eStructure), $code.'/'.$name.'/'.$universe.' : la part d\'état de l\'univers fermé est vraie');
				}

			}

		};

		foreach(self::STRUCTURES + [\structure\FixtureLib::A1 => 'A1', \structure\FixtureLib::G3 => 'G3'] as $structureId => $code) {
			$check($structureId, $code);
		}

		// La production éteinte se pose sur la configuration gardée en mémoire, la même pour chaque profil
		$eFeature = $this->getStructure(\structure\FixtureLib::F1)->conf(\structure\Feature::class);
		$production = $eFeature['production'];

		try {
			$check(\structure\FixtureLib::F1, 'F1 production éteinte', function(\structure\Structure $eStructure) {
				$eStructure->conf(\structure\Feature::class)['production'] = FALSE;
			});
		} finally {
			$eFeature['production'] = $production;
		}

	}

	/**
	 * Une école s'ouvre à tout compte connecté, et un groupe peut partager la production d'une ferme : ni l'un ni
	 * l'autre n'est membre, et aucun ne reçoit d'univers fermé.
	 */
	public function testReadersWhoAreNotMembersHaveNoClosedEntry(): void {

		$this->connectAsVisitor();

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);
		$eStructure['producerType'] = \structure\Structure::SCHOOL;

		if($this->assertDecorPresent($eStructure->canRead(), 'une école lisible de tout compte connecté') === FALSE) {
			return;
		}

		$this->assertEquals([], $this->getClosed($eStructure), 'l\'élève d\'une école n\'a aucun univers fermé');

		$this->connectAsVisitor();
		$this->share(\structure\FixtureLib::F1);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);

		$this->assertTrue($eStructure->canObserveProduction(), 'le partage ouvre l\'observation de la production');
		$this->assertEquals([], $this->getClosed($eStructure), 'le lecteur d\'une production partagée n\'a aucun univers fermé');

	}

	/**
	 * L'univers fermé ne mène nulle part, se ferme par le droit et non par l'état, et sa raison ne se cherche pas : le
	 * nom de la structure qu'elle porte ne le fait pas sortir.
	 */
	public function testAClosedEntryLeadsNowhere(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['none']);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);
		$entries = new SearchUi()->getEntries($eStructure);
		$closed = $this->getClosed($eStructure);

		$this->assertEquals(4, count($closed), 'le membre sans rôle a quatre univers fermés');

		foreach($closed as $key => $entry) {
			$this->assertTrue(($entry['accept'])($eStructure), $key.' : la structure tient l\'univers');
			$this->assertFalse(($entry['can'])($eStructure), $key.' : le membre ne l\'ouvre pas');
			$this->assertFalse(SearchUi::isOpen($entry, $eStructure), $key.' : l\'entrée est fermée');
			$this->assertEquals('', $entry['preview'], $key.' : la raison n\'est pas dans la phrase cherchée');
			$this->assertEquals('', $entry['kind'], $key.' : un grand menu ne porte pas de nature');
			$this->assertDiffer(NULL, $entry['reason'], $key.' : la raison est dite');
		}

		$this->assertEquals([], array_filter(SearchUi::filter($entries, $eStructure['name']), fn(array $entry) => $entry['url'] === NULL), 'le nom de la structure ne fait sortir aucun univers fermé');
		$this->assertEquals(['structure-closed-accounting'], array_column(SearchUi::filter($entries, 'banque'), 'key'), 'un nom d\'onglet fait sortir son univers fermé');

	}

	/**
	 * Un mot d'un écran qu'on n'ouvre pas fait sortir la carte fermée de son univers : « clients » sort la carte « Vente »
	 * au saisonnier, qui n'a pas la vente, sans adresse ; et une recherche qui ne trouve qu'une partie de ses mots la range
	 * après les écrans ouverts.
	 */
	public function testAScreenWordFindsItsClosedUniverse(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['planning-limited']);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);
		$entries = new SearchUi()->getEntries($eStructure);

		if($this->assertDecorPresent(array_key_exists('structure-closed-commercialisation', $this->getClosed($eStructure)), 'la vente fermée au saisonnier de F1') === FALSE) {
			return;
		}

		$found = SearchUi::filter($entries, 'clients');

		$this->assertEquals(['structure-closed-commercialisation'], array_column($found, 'key'), '« clients » sort la carte « Vente », et elle seule');
		$this->assertEquals(NULL, $found[0]['url'], 'sans adresse');

		$partial = SearchUi::filterPartial($entries, 'heures clients');

		$this->assertEquals('structure-planning', $partial[0]['key'], 'un mot de chaque côté : le Planning ouvert passe devant la carte fermée');
		$this->assertTrue(in_array('structure-closed-commercialisation', array_column($partial, 'key'), TRUE), 'qui vient après');

	}

	/**
	 * Sans comptabilité, les écrans de Gestion ouverts au lecteur disent qu'elle n'est pas activée, sauf la facturation
	 * électronique, qui s'en passe, et « Démarrer la comptabilité » ; avec elle, aucun.
	 */
	public function testAccountingNotActivatedIsSaid(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$this->connectAs(\structure\FixtureLib::F3, self::ROLES['admin']);

		$eStructure = $this->getStructure(\structure\FixtureLib::F3);

		if($this->assertDecorPresent($eStructure->hasAccounting() === FALSE, 'F3 sans comptabilité') === FALSE) {
			return;
		}

		$said = [];
		$silent = [];

		foreach(new SearchUi()->getEntries($eStructure) as $entry) {
			if($entry['section'] === 'accounting' and str_starts_with($entry['key'], 'structure-') and str_contains($entry['key'], '-card-') === FALSE) {
				if($entry['reason'] === NULL) {
					$silent[] = $entry['key'];
				} else {
					$this->assertDiffer(NULL, $entry['url'], $entry['key'].' : l\'écran garde son adresse');
					$said[] = $entry['key'];
				}
			}
		}

		$this->assertTrue(in_array('structure-accounting-assets', $said, TRUE), 'F3 : les immobilisations disent que la comptabilité n\'est pas activée');
		$this->assertTrue(in_array('structure-accounting-start', $silent, TRUE), 'F3 : « Démarrer la comptabilité » ne le dit pas');
		$this->assertEquals([], array_filter($silent, fn(string $key) => ($key !== 'structure-accounting-start' and str_starts_with($key, 'structure-invoicing') === FALSE)), 'F3 : seules la facturation électronique et la découverte se taisent');

		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['admin']);

		$eStructure = $this->getStructure(\structure\FixtureLib::F1);

		$this->assertEquals([], array_filter(new SearchUi()->getEntries($eStructure), fn(array $entry) => $entry['reason'] !== NULL), 'F1, qui tient sa comptabilité : aucun résultat ne porte de raison');

	}

	public function testTheListStopsAtTheFirstResults(): void {

		$entry = fn(int $position) => SearchUi::getEntry(['key' => 'test-'.$position, 'url' => '/'.$position, 'title' => 'Écran '.$position, 'path' => '']);

		$eight = array_map($entry, range(1, SearchSetting::RESULTS_FIRST));
		$nine = array_map($entry, range(1, SearchSetting::RESULTS_FIRST + 1));

		$this->assertEquals($eight, SearchUi::getShown($eight, FALSE), 'huit résultats se montrent tous');
		$this->assertEquals($eight, SearchUi::getShown($nine, FALSE), 'neuf résultats s\'arrêtent aux huit premiers');
		$this->assertEquals($nine, SearchUi::getShown($nine, TRUE), 'demandés, les neuf se montrent');

	}

	/**
	 * Chaque exemple proposé trouve au moins un écran ouvert au lecteur, jamais par un univers fermé seul ; sans écran
	 * qui réponde, la phrase n'en propose aucun.
	 */
	public function testEveryExampleFindsAnOpenScreen(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		foreach(self::STRUCTURES as $structureId => $code) {

			foreach(self::ROLES as $name => $role) {

				$this->connectAs($structureId, $role);

				$eStructure = $this->getStructure($structureId);
				$entries = new SearchUi()->getEntries($eStructure);
				$open = array_values(array_filter($entries, fn(array $entry) => SearchUi::isOpen($entry, $eStructure)));

				$examples = SearchUi::getExamples($eStructure, $entries);

				$this->assertTrue(count($examples) <= 2, $code.'/'.$name.' : deux exemples au plus');

				if($open !== []) {
					$this->assertDiffer([], $examples, $code.'/'.$name.' : un profil qui ouvre un écran reçoit un exemple');
				}

				foreach($examples as $example) {

					$results = SearchUi::filter($open, $example);

					if($this->assertDiffer([], $results, $code.'/'.$name.' : « '.$example.' » trouve un écran ouvert') === FALSE) {
						continue;
					}

					// Le premier résultat est un écran où l'on travaille, ni une carte de Paramètres ni un export
					$first = $results[0];
					$this->assertTrue(
						$first['url'] !== NULL and $first['reason'] === NULL and $first['screen'] === NULL and $first['resource'] === FALSE and $first['universe'] !== 'settings',
						$code.'/'.$name.' : « '.$example.' » mène d\'abord à un écran de travail, et non à '.$first['key']
					);

				}

			}

		}

		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['admin']);
		$this->assertDiffer([], SearchUi::getExamples($this->getStructure(\structure\FixtureLib::F1), new SearchUi()->getEntries($this->getStructure(\structure\FixtureLib::F1))), 'F1/admin : au moins un exemple');

		$this->assertEquals([], SearchUi::getExamples($this->getStructure(\structure\FixtureLib::F1), []), 'sans écran, aucun exemple');

	}

	/**
	 * Un exemple dont le premier résultat est une carte d'Exporter, un écran de Paramètres, une ressource d'aide ou un
	 * écran qui renvoie à la découverte de la comptabilité n'est pas proposé, comme « factures » sur une structure sans
	 * vente, où seule la carte « Exporter les factures » répond.
	 */
	public function testAnExampleLeadsToAWorkScreen(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		$entry = fn(array $values) => SearchUi::getEntry($values + ['url' => '/'.$values['key'], 'path' => '', 'icon' => '', 'section' => 'commercialisation']);

		$examples = fn(array $entries) => SearchUi::getExamples($eStructure, $entries);

		$this->assertEquals([], $examples([
			$entry(['key' => 'card', 'title' => 'Exporter les factures', 'screen' => 'structure-data-export']),
			$entry(['key' => 'settings', 'title' => 'Ventes', 'universe' => 'settings']),
			$entry(['key' => 'lesson', 'title' => 'Planning', 'resource' => TRUE]),
			$entry(['key' => 'discover', 'title' => 'Banque', 'universe' => 'accounting', 'reason' => 'pas activée']),
			$entry(['key' => 'closed', 'title' => 'Clients', 'url' => NULL]),
		]), 'aucun de ces premiers résultats n\'est un écran de travail');

		$this->assertEquals([s("factures"), s("clients")], $examples([
			$entry(['key' => 'card', 'title' => 'Exporter les factures', 'screen' => 'structure-data-export']),
			$entry(['key' => 'invoice', 'title' => 'Factures', 'universe' => 'commercialisation']),
			$entry(['key' => 'customer', 'title' => 'Clients', 'universe' => 'commercialisation']),
		]), 'l\'écran des factures passe devant la carte, et l\'exemple sort');

		$this->assertEquals([s("tableau de bord")], $examples([
			$entry(['key' => 'dashboard-dashboard', 'title' => 'Tableau de bord', 'section' => 'settings']),
		]), 'le Bureau est un écran de travail, même sous la couleur de Paramètres');

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		// Les entrées du menu portent leur univers : « Exporter les données » est un écran de Paramètres
		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['admin']);

		$entries = array_column(new SearchUi()->getEntries($this->getStructure(\structure\FixtureLib::F1)), NULL, 'key');

		if($this->assertDecorPresent(isset($entries['structure-data-export'], $entries['structure-selling-invoice']), 'F1 ouvre à son administrateur l\'export et les factures') === FALSE) {
			return;
		}

		$this->assertFalse(SearchUi::isWorkScreen($entries['structure-data-export']), 'F1 : « Exporter les données » n\'est pas un écran de travail');
		$this->assertTrue(SearchUi::isWorkScreen($entries['structure-selling-invoice']), 'F1 : « Factures » en est un');

	}

	/**
	 * « Questions fréquentes » suit le réseau des tutoriels ouvert aux formations, pour tout texte qui ne trouve rien,
	 * un mot ou non ; la FAQ ne se relit que pour un texte qui porte un mot.
	 */
	public function testTheFaqFollowsTheTutorialCommunity(): void {

		// G7 tient le rôle du réseau des tutoriels, qu'une installation n'a pas tous à désigner
		$structureTutorialInitial = \learning\LearningSetting::$structureTutorial;
		\learning\LearningSetting::$structureTutorial = \structure\FixtureLib::G7;

		try {
			$this->assertFaqOfTheTutorialCommunity();
		} finally {
			\learning\LearningSetting::$structureTutorial = $structureTutorialInitial;
		}

	}

	private function assertFaqOfTheTutorialCommunity(): void {

		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['admin']);

		$open = \learning\CourseLib::getTutorialCommunity()->notEmpty();

		if($this->assertDecorPresent($open, 'le réseau des tutoriels ouvert aux formations') === FALSE) {
			return;
		}

		$data = $this->playQuery('!!');
		$this->assertTrue($data->hasFaq, '« !! » : le lien vers la FAQ sort');
		$this->assertTrue($data->cFaq->empty(), '« !! » : la FAQ ne se relit pas');

		$data = $this->playQuery('zzzz');
		$this->assertTrue($data->hasFaq, '« zzzz » : le lien vers la FAQ sort');

		$data = $this->playQuery('');
		$this->assertFalse($data->hasFaq, 'sans texte, rien ne se lit');

	}

	/** La route `query` jouée, sans structure connectée avant elle : rend ce qu'elle pose sur `$data`. */
	private function playQuery(string $query): \stdClass {

		$thrown = $this->replayPage('search/search', 'query', 'GET', \user\ConnectionLib::getOnline(), ['id' => (string)\structure\FixtureLib::F1, 'q' => $query]);

		if($thrown instanceof \ViewAction) {
			return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		} else if($thrown instanceof \structure\ReplayWithoutActionException) {
			return new \stdClass();
		}

		throw $thrown;

	}

	/** @return array [clé => entrée] des univers fermés */
	private function getClosed(\structure\Structure $eStructure): array {

		$closed = [];

		foreach(new SearchUi()->getEntries(clone $eStructure) as $entry) {
			if($entry['url'] === NULL) {
				$closed[$entry['key']] = $entry;
			}
		}

		return $closed;

	}

	/** Sans migration, comme `SearchEntriesTest::getStructure()`. */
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

		$eMember = clone $this->eMemberTemplate;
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

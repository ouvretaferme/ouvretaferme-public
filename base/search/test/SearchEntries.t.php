<?php
namespace search;

/**
 * « Chercher une page » trouve exactement les écrans que le menu ouvre au lecteur, ni plus ni moins : les
 * adresses des liens du menu rendu (`data-nav`, `data-sub-nav`, `data-home-nav`) sont celles de l'index que
 * `SearchUi::getEntries()` prépare, et chaque titre de l'index est un nom sans balise. Les deux listes viennent des mêmes règles (`MenuUi::getOpenEntries()`,
 * `PilotageUi::getOpenEntries()`) : ce test dit qu'une règle qui changerait d'un côté seulement les séparerait.
 *
 * Les profils sont ceux de `structure\MenuEntriesTest` : les membres du décor, puis un membre fabriqué par jeu de
 * droits, injecté dans le cache de `MemberLib`. S'y ajoutent les deux lecteurs qui ne sont pas membres et que
 * `canRead()` admet, celui d'une école et celui à qui un groupe partage la production. Aucune écriture en base.
 *
 * Les gestes de la formation (« Revenir à la formation », « Recommencer à zéro ») ne sont pas des écrans :
 * l'index ne les porte pas, et le test ne les compte pas.
 *
 * Lancement : dev/test package=search file=SearchEntries
 */
class SearchEntriesTest extends \Test {

	/** Les structures de `structure\MenuEntriesTest::STRUCTURES` où la recherche existe : l'AMAP A1 est refusée. */
	const STRUCTURES = [
		\structure\FixtureLib::F1 => 'F1',
		\structure\FixtureLib::F2 => 'F2',
		\structure\FixtureLib::F3 => 'F3',
		\structure\FixtureLib::B1 => 'B1',
	];

	/** Les jeux de droits de `structure\MenuEntriesTest::ROLES`. */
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

	private int $userFabricated = 940000;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();
		$this->sharedInitial = self::getSharedCache()->getValue();
		$this->enabledInitial = \dashboard\DashboardSetting::$enabled;

		// Le Bureau ouvert, quel que soit le drapeau du poste : ses entrées entrent dans l'index sous la même garde
		// que dans le menu, et le test les veut des deux côtés.
		\dashboard\DashboardSetting::$enabled = fn(\structure\Structure $eStructure): bool => TRUE;

	}

	public function finalize(): void {

		\dashboard\DashboardSetting::$enabled = $this->enabledInitial;
		self::getSharedCache()->setValue(NULL, $this->sharedInitial);
		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	public function testTheIndexIsTheMenu(): void {

		$eMemberTemplate = \structure\Member::model()
			->select(\structure\Member::getSelection())
			->whereStructure(\structure\FixtureLib::F1)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->get();

		if($this->assertDecorPresent($eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$profiles = 0;
		$differences = [];

		foreach(self::STRUCTURES as $structureId => $code) {

			\structure\ProductionLib::deleteCache(new \structure\Structure(['id' => $structureId]));

			foreach($this->getMembers($structureId) as $email => $eUser) {
				\user\ConnectionLib::setOnline($eUser);
				\structure\MemberLib::clearCache();
				$differences += $this->compare($structureId, $code.'/'.$email);
				$profiles++;
			}

			foreach(self::ROLES as $name => $role) {
				$this->connectAs($eMemberTemplate, $structureId, $role);
				$differences += $this->compare($structureId, $code.'/'.$name);
				$profiles++;
			}

		}

		$this->assertTrue($profiles > count(self::STRUCTURES) * count(self::ROLES), 'les membres du décor s\'ajoutent aux profils fabriqués');
		$this->assertEquals([], $differences, 'le menu et l\'index de la recherche divergent, ou un titre porte une balise');

	}

	/**
	 * La recherche rend chaque outil que la Boite propose (`ToolboxSetting::isOpen()`), favori ou non, à l'adresse de
	 * l'outil : le menu n'en porte que les favoris, et sans favori, aucun.
	 */
	public function testEveryOpenToolIsFound(): void {

		$eMemberTemplate = \structure\Member::model()
			->select(\structure\Member::getSelection())
			->whereStructure(\structure\FixtureLib::F1)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->get();

		if($this->assertDecorPresent($eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$this->connectAs($eMemberTemplate, \structure\FixtureLib::F1, self::ROLES['admin']);
		$eStructure = $this->getStructure(\structure\FixtureLib::F1);

		$tools = array_values(array_filter(\toolbox\ToolboxSetting::TOOLS, fn(string $tool) => \toolbox\ToolboxSetting::isOpen($eStructure, $tool)));

		$entries = array_values(array_filter(new SearchUi()->getEntries(clone $eStructure), fn(array $entry) => in_array(str_replace('structure-farm-', '', $entry['key']), \toolbox\ToolboxSetting::TOOLS, TRUE)));

		$this->assertEquals(array_map(fn(string $tool) => 'structure-farm-'.$tool, $tools), array_column($entries, 'key'), 'chaque outil ouvert, dans l\'ordre de la Boite');
		$this->assertEquals(array_map(fn(string $tool) => \toolbox\ToolUi::urlTool($eStructure, $tool), $tools), array_column($entries, 'url'), 'chacun à l\'adresse de son outil');
		$this->assertTrue(count($tools) > count(\toolbox\ToolLib::getFavorites($eStructure)), 'plus d\'outils que de favoris au menu : '.count($tools));

		$this->assertEquals('structure-farm-'.\toolbox\ToolboxSetting::TOOL_RAIN, first(SearchUi::filter($entries, 'pluviométrie'))['key'], '« pluviométrie » rend l\'outil, favori ou non');

	}

	/**
	 * Une école s'ouvre à tout compte connecté, et un groupe peut partager la production d'une ferme à ses
	 * membres : ni l'un ni l'autre n'est membre de la structure, et la recherche ne leur rend que leur menu.
	 */
	public function testTheReadersWhoAreNotMembersFindTheirMenu(): void {

		$differences = [];

		foreach([\structure\FixtureLib::F1 => 'F1', \structure\FixtureLib::F2 => 'F2'] as $structureId => $code) {

			$this->connectAsVisitor();

			$eStructure = $this->getStructure($structureId);
			$eStructure['producerType'] = \structure\Structure::SCHOOL;

			if($this->assertDecorPresent($eStructure->canRead(), 'une école lisible de tout compte connecté') === FALSE) {
				return;
			}

			$differences += $this->compareStructure($eStructure, $code.'/école');

			$this->connectAsVisitor();
			$this->share($structureId);

			$eStructure = $this->getStructure($structureId);

			$this->assertTrue($eStructure->canRead(), $code.' : la production partagée se lit sans adhésion');
			$this->assertTrue($eStructure->canObserveProduction(), $code.' : le partage ouvre l\'observation de la production');

			$differences += $this->compareStructure($eStructure, $code.'/partage');

		}

		$this->assertEquals([], $differences, 'le menu et l\'index de la recherche divergent pour un lecteur non membre');

	}

	private function compare(int $structureId, string $profile): array {
		return $this->compareStructure($this->getStructure($structureId), $profile);
	}

	/**
	 * Les adresses comparées, et le titre de chaque entrée, qui est le nom seul : une source qui y poserait un
	 * cachet ou une balise le ferait chercher et rendre comme un mot du nom (`SearchUi::getEntry()`).
	 *
	 * @return array [profil => ce qui manque d'un côté ou de l'autre, et les titres balisés], vide quand tout tient
	 */
	private function compareStructure(\structure\Structure $eStructure, string $profile): array {

		// Les cartes des écrans de Paramètres ne sont pas des liens du menu : `SearchSettings` les compare à leur écran. Un
		// univers fermé n'est pas au menu non plus, et n'a pas d'adresse : `SearchClosed` le tient. Le menu ne porte que les
		// outils favoris, la recherche tous ceux que la Boite propose : `testEveryOpenToolIsFound()` les tient
		$entries = array_filter(new SearchUi()->getEntries(clone $eStructure), fn(array $entry) => (
			str_contains($entry['key'], '-card-') === FALSE and
			in_array(str_replace('structure-farm-', '', $entry['key']), \toolbox\ToolboxSetting::TOOLS, TRUE) === FALSE and
			$entry['url'] !== NULL
		));

		$menu = $this->getMenuUrls(clone $eStructure);
		$index = array_values(array_unique(array_column($entries, 'url')));

		sort($menu);
		sort($index);

		$tagged = array_values(array_filter(array_column($entries, 'title'), fn(string $title) => strip_tags($title) !== $title));

		if($menu === $index and $tagged === []) {
			return [];
		}

		return [
			$profile => [
				'menu sans index' => array_values(array_diff($menu, $index)),
				'index sans menu' => array_values(array_diff($index, $menu)),
				'titres balisés' => $tagged,
			],
		];

	}

	/**
	 * Les adresses des liens du menu, rendu comme le gabarit le demande (`StructureTemplate::getStructureNav()`) :
	 * les univers ouverts au lecteur, le groupe Bureau quand l'accueil est ouvert, sans les gestes de la formation.
	 */
	private function getMenuUrls(\structure\Structure $eStructure): array {

		$titles = array_map(fn(array $universe) => $universe[1], new \structure\MenuUi()->getUniverses($eStructure));

		if(\dashboard\DashboardSetting::isEnabled($eStructure)) {
			$titles = ['home' => 'Bureau'] + $titles;
			$home = new \dashboard\PilotageUi()->get($eStructure, TRUE, NULL);
		} else {
			$home = NULL;
		}

		$html = new \structure\MenuUi()->getMainTabs(
			$eStructure,
			NULL,
			NULL,
			$titles,
			array_fill_keys(array_keys($titles), ''),
			$home
		);

		// Le HTML5 du menu (svg, use) n'est pas du HTML 4 : les remarques du lecteur se taisent sans finir en erreurs de dev
		$errors = libxml_use_internal_errors(TRUE);

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>');

		libxml_clear_errors();
		libxml_use_internal_errors($errors);

		$urls = [];

		foreach(new \DOMXPath($document)->query('//a[@href][@data-nav or @data-sub-nav or @data-home-nav]') as $node) {

			if(in_array($node->getAttribute('data-nav'), ['training', 'training-reset'], TRUE)) {
				continue;
			}

			$urls[] = $node->getAttribute('href');

		}

		return array_values(array_unique($urls));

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
			// Le groupe Bureau lit ce que `structure\MenuEntriesTest` ne rend pas : le dépôt des justificatifs et
			// la nature du rôle.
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

	/**
	 * Le partage de la production par un groupe dont le compte connecté est membre, posé dans la mémoire que
	 * `Structure::sharesWithMemberCommunity()` lit avant tout calcul.
	 */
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

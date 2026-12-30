<?php
namespace search;

/**
 * Les mots qui font trouver un écran du menu (`structure\MenuSearchUi::getWords()`, `toolbox\ToolUi::getSearchTerms()`)
 * arrivent sur son entrée de recherche tels quels : les mots dans `terms`, la phrase dans `preview`, sous le titre. Un
 * univers fermé reçoit les mots de tous ses écrans, et jamais leur phrase. Le nom d'un écran passe toujours devant un
 * mot, et les mots des recherches ratées des glaçons du 2026-12-11 mènent à l'écran qui fait la chose.
 *
 * Que chaque entrée du menu ait sa ligne est tenu par `structure\MenuSearchWordsSentinel`, sur les sources.
 *
 * Les profils sont des membres fabriqués, injectés dans le cache de `MemberLib` comme `SearchClosedTest`. Aucune
 * écriture en base.
 *
 * Lancement : dev/test package=search file=SearchWords
 */
class SearchWordsTest extends \Test {

	const STRUCTURES = SearchClosedTest::STRUCTURES;

	const ROLES = SearchClosedTest::ROLES;

	/** Des mots d'écran, chacun de l'univers qui le porte : une carte fermée les porte tous, et seulement les siens. */
	const CLOSED_WORDS = [
		'production' => ['feuille d\'heures', 'graine'],
		'commercialisation' => ['fiche client', 'grille tarifaire'],
		'accounting' => ['rapprochement', 'fond de caisse'],
		'settings' => ['SIRET', 'CSV'],
	];

	/**
	 * Les recherches ratées des glaçons du 2026-12-11, chacune avec l'entrée qu'elle doit rendre en premier, chez
	 * l'administrateur de F1 : par tous ses mots quand un mot de l'écran les porte, par une partie sinon.
	 */
	const NEEDS = [
		'feuille d\'heures' => 'structure-planning',
		'taux de TVA' => 'structure-structure-vat',
		'commandes du jour' => 'structure-selling-sale',
		'commander des graines' => 'structure-cultivation-seedling',
		'ticket Z' => 'structure-selling-market',
		'clôture de caisse' => 'structure-selling-market',
		'3310' => 'structure-accounting-analyze',
		'2033' => 'structure-accounting-analyze',
		'liasse fiscale' => 'structure-accounting-analyze',
		'grille tarifaire' => 'structure-selling-catalog',
		'rupture' => 'structure-selling-catalog',
		'relancer une facture' => 'structure-selling-invoice',
		'export CSV' => 'structure-data-export',
		'import CSV' => 'structure-data-import',
		'solde bancaire' => 'structure-bank',
		'pointage' => 'structure-bank',
		'fond de caisse' => 'structure-cash',
		'PCG' => 'company-card-account',
		'rôles' => 'dashboard-team',
		'inviter mon comptable' => 'dashboard-team',
		'stagiaire' => 'dashboard-team',
	];

	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;
	private \Closure $enabledInitial;
	private \structure\Member $eMemberTemplate;

	private int $userFabricated = 946000;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();
		$this->enabledInitial = \dashboard\DashboardSetting::$enabled;

		\dashboard\DashboardSetting::$enabled = fn(\structure\Structure $eStructure): bool => TRUE;

		$this->eMemberTemplate = \structure\Member::model()
			->select(\structure\Member::getSelection())
			->whereStructure(\structure\FixtureLib::F1)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->get();

	}

	public function finalize(): void {

		\dashboard\DashboardSetting::$enabled = $this->enabledInitial;
		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	/**
	 * Sur chaque structure et chaque profil, une entrée du menu porte les mots et la phrase de sa ligne, et une entrée
	 * qui n'en a pas n'en porte aucun. Aucune phrase ne porte le nom de la structure : elle est cherchée, et ferait
	 * sortir l'écran sur ce nom.
	 */
	public function testTheMenuEntriesCarryTheirWords(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$words = \structure\MenuSearchUi::getWords();
		$checked = 0;
		$withWords = 0;

		foreach(self::STRUCTURES as $structureId => $code) {

			foreach(self::ROLES as $profile => $role) {

				$this->connectAs($structureId, $role);
				$eStructure = $this->getStructure($structureId);

				$expected = [];

				foreach(new \structure\MenuUi()->getOpenEntries(clone $eStructure) as $entry) {

					$key = 'structure-'.$entry['tab'].($entry['name'] === NULL ? '' : '-'.$entry['name']);

					$expected[$key] = ($entry['tab'] === 'farm' and in_array($entry['name'], \toolbox\ToolboxSetting::TOOLS, TRUE)) ?
						['terms' => \toolbox\ToolUi::getSearchTerms()[$entry['name']], 'text' => \toolbox\ToolUi::getDescription($entry['name'])] :
						$words[($entry['name'] === NULL) ? $entry['tab'] : $entry['tab'].'/'.$entry['name']];

				}

				foreach(new SearchUi()->getEntries(clone $eStructure) as $entry) {

					if(array_key_exists($entry['key'], $expected) === FALSE) {
						continue;
					}

					$this->assertEquals($expected[$entry['key']]['terms'], $entry['terms'], $code.'/'.$profile.' '.$entry['key'].' : les mots de sa ligne');
					$this->assertEquals($expected[$entry['key']]['text'], $entry['preview'], $code.'/'.$profile.' '.$entry['key'].' : la phrase de sa ligne, sous le titre');
					$this->assertFalse($entry['text'], $code.'/'.$profile.' '.$entry['key'].' : un écran n\'est pas une leçon trouvée par son texte');
					$this->assertFalse(str_contains(SearchUi::normalize($entry['preview']), SearchUi::normalize($eStructure['name'])), $code.'/'.$profile.' '.$entry['key'].' : la phrase ne nomme pas la structure');

					$checked++;

					if($entry['terms'] !== [] or $entry['preview'] !== '') {
						$withWords++;
					}

				}

			}

		}

		$this->assertTrue($checked > 100, 'les entrées du menu relues sur les quatre structures et les dix profils : '.$checked);
		$this->assertTrue($withWords > 50, 'dont des entrées qui portent des mots : '.$withWords);

	}

	/**
	 * Un univers que le membre n'ouvre pas porte les noms de ses onglets et les mots de tous ses écrans, pour sortir sur
	 * ce qu'on fait dans un écran qu'on n'ouvre pas ; jamais leur phrase, et jamais les mots d'un autre univers.
	 */
	public function testAClosedUniverseCarriesItsScreensWords(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$closed = 0;

		foreach(self::STRUCTURES as $structureId => $code) {

			foreach(['none', 'selling', 'planning-limited'] as $profile) {

				$this->connectAs($structureId, self::ROLES[$profile]);
				$eStructure = $this->getStructure($structureId);

				$universes = new \structure\MenuUi()->getClosedUniverses($eStructure);

				foreach(new SearchUi()->getEntries(clone $eStructure) as $entry) {

					if(str_starts_with($entry['key'], 'structure-closed-') === FALSE) {
						continue;
					}

					$universe = substr($entry['key'], strlen('structure-closed-'));

					$this->assertEquals($universes[$universe][2], $entry['terms'], $code.'/'.$profile.' '.$entry['key'].' : les mots de l\'univers');
					$this->assertEquals('', $entry['preview'], $code.'/'.$profile.' '.$entry['key'].' : aucune phrase');

					$terms = array_map(SearchUi::normalize(...), $entry['terms']);

					foreach(self::CLOSED_WORDS as $owner => $words) {
						foreach($words as $word) {
							$this->assertEquals($owner === $universe, in_array(SearchUi::normalize($word), $terms, TRUE), $code.'/'.$profile.' '.$entry['key'].' : « '.$word.' », mot d\'un écran de '.$owner);
						}
					}

					$closed++;

				}

			}

		}

		$this->assertTrue($closed > 0, 'des univers fermés relus : '.$closed);

	}

	/**
	 * Le nom d'un écran passe devant un mot : « temps de travail » rend l'analyse Temps de travail avant le Planning,
	 * qui porte ces mots ; et le mot fait sortir l'écran qui le porte quand aucun nom ne le dit (« rapprochement »
	 * rend Banque, « facturer » Factures).
	 */
	public function testANameComesBeforeAWord(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['admin']);
		$entries = new SearchUi()->getEntries(clone $this->getStructure(\structure\FixtureLib::F1));
		$keys = array_column($entries, 'key');

		if($this->assertDecorPresent((in_array('structure-planning', $keys, TRUE) and in_array('structure-analyze-production-working-time', $keys, TRUE)), 'le Planning et l\'analyse Temps de travail chez l\'administrateur de F1') === FALSE) {
			return;
		}

		$found = array_column(SearchUi::filter($entries, 'temps de travail'), 'key');

		$this->assertEquals('structure-analyze-production-working-time', $found[0], '« temps de travail » rend d\'abord l\'écran qui porte ce nom');
		$this->assertTrue(in_array('structure-planning', $found, TRUE), '« temps de travail » rend aussi le Planning, par ses mots');

		$this->assertEquals('structure-planning', first(SearchUi::filter($entries, 'récolter'))['key'], '« récolter » rend le Planning');

		if(in_array('structure-bank', $keys, TRUE)) {
			$this->assertEquals('structure-bank', first(SearchUi::filter($entries, 'rapprochement'))['key'], '« rapprochement » rend Banque');
		}

		if(in_array('structure-selling-invoice', $keys, TRUE)) {
			$this->assertEquals('structure-selling-invoice', first(SearchUi::filter($entries, 'facturer'))['key'], '« facturer » rend Factures');
		}

	}

	/**
	 * Chaque recherche de `NEEDS` rend son entrée en premier, et le repli ne marque que celles qui ne trouvent pas tous
	 * leurs mots. Une entrée que F1 n'ouvre pas sur ce poste se dit, sans faire échouer les autres.
	 */
	public function testTheNeedsLeadToTheirScreen(): void {

		if($this->assertDecorPresent($this->eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$this->connectAs(\structure\FixtureLib::F1, self::ROLES['admin']);
		$eStructure = $this->getStructure(\structure\FixtureLib::F1);
		$searchUi = new SearchUi();

		$keys = array_column($searchUi->getEntries(clone $eStructure), 'key');
		$checked = 0;

		foreach(self::NEEDS as $query => $key) {

			if($this->assertDecorPresent(in_array($key, $keys, TRUE), $key.' chez l\'administrateur de F1') === FALSE) {
				continue;
			}

			$results = $searchUi->find(clone $eStructure, $query);

			$this->assertEquals($key, first($results)['key'] ?? NULL, '« '.$query.' » rend d\'abord '.$key);

			$checked++;

		}

		$this->assertTrue($checked >= count(self::NEEDS) - 3, 'les recherches jouées : '.$checked.' sur '.count(self::NEEDS));

		$this->assertTrue(first($searchUi->find(clone $eStructure, 'commandes du jour'))['partial'], '« commandes du jour » ne trouve pas « jour » : le repli le dit');
		$this->assertFalse(first($searchUi->find(clone $eStructure, 'feuille d\'heures'))['partial'], '« feuille d\'heures » est un mot du Planning');

	}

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

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

}
?>

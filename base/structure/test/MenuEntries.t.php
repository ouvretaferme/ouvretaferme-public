<?php
namespace structure;

/**
 * Le menu rend ce que `MenuLib` dit ouvert, et le lire là plutôt que de le recalculer ne change rien au
 * rendu. Les conditions de droit et d'ouverture des univers, des onglets et de leurs sous-entrées ont
 * quitté `MenuUi` pour `MenuLib` (lot L42b du tableau de bord) : ce test tient l'empreinte de ce que le
 * menu rendait avant ce déplacement, et la compare à ce qu'il rend aujourd'hui.
 *
 * Une empreinte par structure du décor et par profil : le rendu de `getMainTabs()` tel que le gabarit
 * le demande (univers nommés, groupe Bureau, ce qui fait aussi le panneau du téléphone), puis sans
 * univers nommés sur chaque onglet de `NAVS`, pour que le fil d'Ariane lise les sous-entrées de chacun.
 *
 * Les profils sont les membres de la structure, puis un membre fabriqué par jeu de droits de `ROLES`,
 * injecté dans le cache de `MemberLib` comme le fait `AccessSectionTest` : F3 n'a aucun membre, et
 * les membres du décor ne couvrent pas chaque droit que le menu interroge. Aucune écriture en base.
 *
 * Les ateliers, les fonctionnalités, les réglages de l'AMAP, le démarrage de la comptabilité, l'adresse des intégrations,
 * la clé de la copie d'hier et la plateforme agréée sont fixés en mémoire le temps du fichier (`setData()`, `init()`) :
 * ni la base, ni Redis, ni le secret du poste ne les donnent. Les entrées des packages privés sont tues, pour que la
 * version publique, qui ne les a pas, rende les mêmes empreintes.
 *
 * Une empreinte qui change dit qu'un rendu a changé, sans dire lequel. Pour le voir, comparer le rendu
 * de la structure et du profil nommés avant et après le diff, dans `getRender()`.
 *
 * Lancement : dev/test package=structure file=MenuEntries
 */
class MenuEntriesTest extends \Test {

	const STRUCTURES = [
		FixtureLib::F1 => 'F1',
		FixtureLib::F2 => 'F2',
		FixtureLib::F3 => 'F3',
		FixtureLib::A1 => 'A1',
		FixtureLib::B1 => 'B1',
	];

	/**
	 * Les ateliers de chaque structure. Le maraichage ouvre les relevés de prix (`Structure::acceptQuotation()`).
	 */
	const PRODUCTIONS = [
		FixtureLib::F1 => ['maraichage'],
		FixtureLib::F2 => ['maraichage'],
		FixtureLib::F3 => [],
		FixtureLib::A1 => [],
		FixtureLib::B1 => [],
	];

	/**
	 * Les structures que ce test tient pour démarrées en comptabilité : le menu n'y montre plus l'entrée de démarrage,
	 * que F2 garde.
	 */
	const MONEY_STEP_DONE = [FixtureLib::F1];

	/**
	 * Un onglet par menu qui a des sous-entrées, avec l'une d'elles, et deux onglets sans sous-entrée.
	 */
	const NAVS = [
		['planning', NULL],
		['cultivation', 'series'],
		['farm', 'treatment'],
		['analyze-production', 'cultivation'],
		['selling', 'sale'],
		['communications', 'website'],
		['analyze-commercialisation', 'sales'],
		['accounting', 'operations'],
		['structure', 'general'],
		['feature', 'settings-production'],
		['data', 'export'],
	];

	/**
	 * Les jeux de droits fabriqués, un par question que le menu pose au rôle.
	 */
	const ROLES = [
		'admin' => ['admin' => TRUE, 'planning' => Role::FULL, 'selling' => TRUE, 'accounting' => Role::FULL, 'productionAnalyze' => TRUE, 'commercialisationAnalyze' => TRUE, 'accountingAnalyze' => TRUE],
		'planning-full' => ['planning' => Role::FULL],
		'planning-limited' => ['planning' => Role::LIMITED],
		'selling' => ['selling' => TRUE],
		'accounting-full' => ['accounting' => Role::FULL],
		'accounting-limited' => ['accounting' => Role::LIMITED],
		'accounting-analyze' => ['accountingAnalyze' => TRUE],
		'production-observe' => ['productionAnalyze' => TRUE, 'productionObserve' => TRUE],
		'commercialisation-analyze' => ['commercialisationAnalyze' => TRUE],
		'none' => [],
	];

	/**
	 * Prises avant le déplacement des conditions dans `MenuLib`, le 15/10, sur le décor tel que
	 * `FixtureLib::DECOR` le décrit, et reprises le 17/10 quand la colonne de l'AMAP a laissé place
	 * aux menus de son bandeau (`MenuLib::getAmapGroupMenus()`) : rendues avant et après sur les mêmes
	 * `NAVS`, elles ne diffèrent que pour trois profils de A1, ceux dont la colonne portait l'AMAP.
	 * Reprises toutes le 17/10 au retrait des raccourcis et des nombres (L49) : le rendu ne porte plus
	 * `getEntries()`, et le groupe Bureau n'a plus que ses entrées `data-home-nav` et l'emplacement
	 * de « Les nouveautés ».
	 * Reprises le 18/10 pour les administrateurs de F1, F2 et F3, qui gagnent l'entrée « Fonctionnalités » de la
	 * catégorie Général (lot 5-fonctionnalites de la RH).
	 * Reprise le 18/10 pour l'administrateur de B1, qui gagne l'onglet Données et ses intégrations sans
	 * identité légale (`MenuDataTest`).
	 * Reprises le 18/10 pour les profils qui voient la section des réglages à la plume, renommée
	 * « Modules » (lot 5-fonctionnalites de la RH).
	 * Reprises le 29/10 pour les administrateurs et les profils de la comptabilité, après deux renommages
	 * de l'amont : le lien des circuits courts mène à `/local/listing`, et le logo de la facturation
	 * électronique se sert sous `/static/main/`. Les vues des membres sont depuis fixées aux défauts
	 * du schéma (`resetViews()`).
	 * Reprises le 31/10 pour les profils qui voient « Nouveau planning » : son badge « beta » devient le
	 * cachet « Bêta » (`FeatureUi::getBetaStamp()`).
	 * Reprises le 13/11 pour tous les profils : au téléphone la feuille d'un secteur porte sa croix de
	 * fermeture, et chaque entrée un libellé long et un libellé court.
	 * Reprises le 15/11 pour tous les profils : l'onglet « Équipe » quitte les paramètres pour le
	 * groupe Bureau, et sort de `NAVS`.
	 * Reprises le 15/11 pour tous les profils sauf `F1/decor.f1.admin@example.org` : l'entrée « Abonnement »
	 * quitte les paramètres, que le rendu force pour chaque profil (`getRender()`). Celle du membre
	 * administrateur du décor de F1, déjà rouge sur l'amont, n'est pas reprise, pour ne pas y enfouir une
	 * dérive qui n'est pas celle du menu.
	 * Reprises le 07/12 pour 42 profils, après sept changements voulus du menu que personne n'avait reportés ici : le
	 * chevron des onglets retiré (26ab891213, le seul qui touche tous les profils), l'essai des AMAP ouvert puis retiré
	 * (154c96664d, 421185dea3), la Copie d'hier dans Données (40c4890173, 474b18ffad), les Abonnements (12db0af510) et
	 * les entrées du jeu de Noël retirées (76d4880eba). La dérive de l'administrateur de F1 était l'exercice que Redis
	 * garde pour son compte : le rendu se prend désormais sans les vues gardées (`resetViewsCached()`).
	 * Reprises le 18/12 pour tous les profils, l'onglet Ferme entrant dans `NAVS` : il remplace la Boite à outils, qui
	 * y devient une entrée, et range le plan des parcelles et le registre phytosanitaire (lot phyto-registre-ferme).
	 * Reprises le 19/12 pour tous les profils : l'onglet Ferme prend une icône dessinée, servie par son propre sprite.
	 * Reprises le 22/12 pour les profils de la comptabilité de F2, au livre des recettes : la section garde le nom du
	 * livre et ne montre plus la précomptabilité sur les pages qui ne chargent pas l'exercice.
	 * Reprises le 23/12 pour 21 profils, après deux changements voulus du menu : « Livre-journal » prend son trait d'union
	 * (afc9412fc1), et les rapports de production se ferment à qui n'analyse que les ventes (e1c1321372).
	 * Reprises le 23/12 pour les sept administrateurs, quand ce test a fixé ses données : l'adresse des intégrations ne
	 * dépend plus des salons de la communauté, et A1 porte les fonctionnalités d'une AMAP neuve, donc ses rappels.
	 * Reprises le 24/12 pour tous les profils : la rangée du fil d'Ariane prend le fondu des rangées qui défilent
	 * (`util-scroll-fade-md-down`), et l'appel qui centre son entrée ouverte perd un paramètre que le script ne lisait pas.
	 * Reprises le 28/12 pour les profils de A1 et de B1, quand les itinéraires techniques sont devenus activables : ni
	 * une AMAP ni une boutique ne les allument, et les onglets de `NAVS`, que ce test leur fait rendre, ne les
	 * listent plus.
	 * Reprises le 30/12 pour 37 profils : la section IA, l'onglet Circuits courts et les rapports de production sortent
	 * du rendu, et la facturation électronique mène à l'adresse d'une plateforme posée par ce test.
	 * Reprises le 30/12 pour les 11 profils de la comptabilité de F1 et de F2 : le rendu porte le rang d'un exercice, et
	 * non plus son identifiant.
	 * Clé : `<structure>/<profil>`, le profil étant l'adresse d'un membre ou un jeu de `ROLES`.
	 */
	const FINGERPRINTS = [
		'F1/decor.f1.admin@example.org' => '3313833d69e74c8fac8b816d2acca560',
		'F1/decor.f1.planning@example.org' => '428fa9bac9221bc678ab81645e284fe3',
		'F1/decor.f1.comptable@example.org' => '66a97344e0bb421f24a1496fadbfcb3d',
		'F1/decor.f1.observateur@example.org' => '98231e2548c23474f6428c33cb608206',
		'F1/admin' => '3313833d69e74c8fac8b816d2acca560',
		'F1/planning-full' => '428fa9bac9221bc678ab81645e284fe3',
		'F1/planning-limited' => '428fa9bac9221bc678ab81645e284fe3',
		'F1/selling' => 'c2a10074524beead1fe974d5ddd076b0',
		'F1/accounting-full' => '66a97344e0bb421f24a1496fadbfcb3d',
		'F1/accounting-limited' => '15a989c94f96b3fcc8d8612620d46fac',
		'F1/accounting-analyze' => '9caef1d38291ec0eece07e677ac6a843',
		'F1/production-observe' => '98231e2548c23474f6428c33cb608206',
		'F1/commercialisation-analyze' => 'fe5b19c134286a1d5cac7d34aa6bcf0f',
		'F1/none' => '1477922ff02b5a17e1c9787c9e8e7611',
		'F2/decor.f2.admin@example.org' => '105a4952b38c2335aabda6d812de14ef',
		'F2/admin' => '105a4952b38c2335aabda6d812de14ef',
		'F2/planning-full' => '08b634dac2df3d435e86572051a7ef98',
		'F2/planning-limited' => '08b634dac2df3d435e86572051a7ef98',
		'F2/selling' => 'b1d95466998dfa2585c169930a0dedbb',
		'F2/accounting-full' => '47db1329d7be8e5575be049d58e3add9',
		'F2/accounting-limited' => 'd008e26707fb99f1069d3d29e83c86df',
		'F2/accounting-analyze' => 'a5c4ec98fc01de68e38dc996d46e1650',
		'F2/production-observe' => '667696069181e8b260ab1f0e24047850',
		'F2/commercialisation-analyze' => 'cfa208ec592ddde7efbaa02367967605',
		'F2/none' => '2717cb64f8f657944d61234a0d1b2a4a',
		'F3/admin' => '1b12cb4d701c55b97b349099aad3e9a6',
		'F3/planning-full' => '8142f09fe9958b77efa05601afdbe333',
		'F3/planning-limited' => '8142f09fe9958b77efa05601afdbe333',
		'F3/selling' => 'a25de90667ed65b087f4f32013b4f2db',
		'F3/accounting-full' => '652ed4516d62b9d12a44be74250a493c',
		'F3/accounting-limited' => '0dc07584969884cbc50abb5bca702c7a',
		'F3/accounting-analyze' => '0f0a10d59f56916eda8e1561d4582e33',
		'F3/production-observe' => '3083e5b3c7deee65a718dfe8ebeaeb28',
		'F3/commercialisation-analyze' => '8ff934c2825efdd282e1dec00212fe61',
		'F3/none' => '76daff5d4168b63e14682321623affcc',
		'A1/decor.a1.referent@example.org' => '6d52ccc8eaba0f40d15ace7b53a5e29e',
		'A1/admin' => 'd448762bee60d7df15139b1d761b771c',
		'A1/planning-full' => '6d52ccc8eaba0f40d15ace7b53a5e29e',
		'A1/planning-limited' => '6d52ccc8eaba0f40d15ace7b53a5e29e',
		'A1/selling' => 'ba2ad3c96a4208a77fb079274af8a4b8',
		'A1/accounting-full' => 'e7cc79965e2eb913e9f0994cfab596ce',
		'A1/accounting-limited' => 'e7cc79965e2eb913e9f0994cfab596ce',
		'A1/accounting-analyze' => '6d52ccc8eaba0f40d15ace7b53a5e29e',
		'A1/production-observe' => 'ec9e894b5b4ae3305eae744bc7783c99',
		'A1/commercialisation-analyze' => '4dc0771e10f2e85f03f08551b22aba94',
		'A1/none' => '6d52ccc8eaba0f40d15ace7b53a5e29e',
		'B1/admin' => '2b40ed6ffe5cc188e05106607b500781',
		'B1/planning-full' => '470781f64c801485ccdf9fb330137d69',
		'B1/planning-limited' => '470781f64c801485ccdf9fb330137d69',
		'B1/selling' => 'c39d184d08b5765247dfaf6d6dfaa6dc',
		'B1/accounting-full' => '5fb7ad6b3dab2ef4286d769ca356cf84',
		'B1/accounting-limited' => 'c74b1fd7afcac725155dcf4fa20ac296',
		'B1/accounting-analyze' => '470781f64c801485ccdf9fb330137d69',
		'B1/production-observe' => '01ef71e6daf39b6937c318b230892eeb',
		'B1/commercialisation-analyze' => 'fc47510d06ad22941abf78913ffc0fd8',
		'B1/none' => '470781f64c801485ccdf9fb330137d69',
	];

	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;
	private array $viewsCachedInitial;
	private array $featureInitial;
	private array $configurationAmapInitial;
	private array $moneyStepInitial;
	private array $observersInitial;
	private array $packagesInitial;

	private int $userFabricated = 930000;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();
		$this->viewsCachedInitial = self::getViewsCache()->getValue();
		$this->featureInitial = self::getFeatureCache()->getValue();
		$this->configurationAmapInitial = self::getConfigurationAmapCache()->getValue();
		$this->moneyStepInitial = self::getMoneyStepCache()->getValue();
		$this->observersInitial = \Package::getObservers();
		$this->packagesInitial = \Package::getList();

		// Vidé une seule fois, et jamais rempli d'avance : le menu pose sa question sur chaque structure, et un mémo qui
		// répondrait pour une autre se voit.
		self::getMoneyStepCache()->setValue(NULL, []);

		// La copie d'hier entre au menu Données là où le secret du poste porte sa clé : son package se tait, et tout
		// autre qui ajouterait une page à ce menu continue de répondre.
		$observers = $this->observersInitial;
		$observers['lib']['structure']['getDataCategories'] = array_diff($observers['lib']['structure']['getDataCategories'] ?? [], ['yesterday']);

		// La section IA, l'onglet Circuits courts et les rapports de production viennent de packages que la version publique
		// n'a pas
		$observers['lib']['structure']['getSettingsMenus'] = array_diff($observers['lib']['structure']['getSettingsMenus'] ?? [], ['mcp']);
		$observers['lib']['structure']['getCommunicationCategories'] = array_diff($observers['lib']['structure']['getCommunicationCategories'] ?? [], ['local']);

		// Les intégrations mènent à la communauté tant qu'un de ses salons est ouvert au compte. Sans réponse à cet
		// événement, l'adresse reste celle de la page des clés, que la base porte des salons ou non.
		unset($observers['ui']['structure']['getApiUrlEntries']);

		\Package::setObservers($observers);
		\Package::setList(array_diff_key($this->packagesInitial, ['analyze' => TRUE]));

		// Le menu ne propose la facturation électronique qu'avec une plateforme agréée, que la version publique n'a pas
		self::setPlatform(['url' => fn(Structure $eStructure, string $page) => '/plateforme-du-test'.$page]);

	}

	public function finalize(): void {

		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		self::getViewsCache()->setValue(NULL, $this->viewsCachedInitial);
		self::getFeatureCache()->setValue(NULL, $this->featureInitial);
		self::getConfigurationAmapCache()->setValue(NULL, $this->configurationAmapInitial);
		self::getMoneyStepCache()->setValue(NULL, $this->moneyStepInitial);
		\Package::setObservers($this->observersInitial);
		\Package::setList($this->packagesInitial);
		self::setPlatform(NULL);
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	public function testRenderIsUnchanged(): void {

		$eMemberTemplate = Member::model()
			->select(Member::getSelection())
			->whereStructure(FixtureLib::F1)
			->whereStatus(Member::IN)
			->sort(['id' => SORT_ASC])
			->get();

		if($this->assertDecorPresent($eMemberTemplate->notEmpty(), 'un membre de F1, dont les membres fabriqués reprennent les vues') === FALSE) {
			return;
		}

		$found = [];

		foreach(self::STRUCTURES as $structureId => $code) {

			foreach($this->getMembers($structureId) as $email => $eUser) {
				\user\ConnectionLib::setOnline($eUser);
				MemberLib::clearCache();
				self::resetViews(MemberLib::getOnline());
				self::resetViewsCached($structureId);
				$found[$code.'/'.$email] = md5($this->getRender($structureId));
			}

			foreach(self::ROLES as $name => $role) {
				$this->connectAs($eMemberTemplate, $structureId, $role);
				self::resetViewsCached($structureId);
				$found[$code.'/'.$name] = md5($this->getRender($structureId));
			}

		}

		$changed = array_keys(array_diff_assoc($found, self::FINGERPRINTS));
		$missing = array_keys(array_diff_key(self::FINGERPRINTS, $found));

		$this->assertEquals([], $changed, 'le menu ne rend plus la même chose pour '.implode(', ', array_map(fn(string $key) => $key.' ('.$found[$key].')', $changed)));
		$this->assertEquals([], $missing, 'profils de l\'empreinte qui ne sont plus rendus, à retirer de FINGERPRINTS s\'ils ont quitté le décor : '.implode(', ', $missing));

	}

	/**
	 * La structure est relue à chaque rendu : le menu y pose l'exercice qu'il affiche.
	 */
	public function getRender(int $structureId): string {

		$eStructure = $this->getStructure($structureId);

		$sections = ['home', 'production', 'commercialisation', 'accounting', 'settings'];

		$h = new MenuUi()->getMainTabs(
			$eStructure,
			NULL,
			NULL,
			array_combine($sections, $sections),
			array_fill_keys($sections, ''),
			'<div>home</div>'
		);

		foreach(self::NAVS as [$nav, $subNav]) {
			$h .= "\n".new MenuUi()->getMainTabs($this->getStructure($structureId), $nav, $subNav);
		}

		// La version d'une image change à chaque requête en dev, et l'empreinte du sprite à chaque icône ajoutée : elles
		// ne sont pas le menu.
		$h = preg_replace('#(/static/[^"?]+)\?[0-9a-f]+#', '$1', $h);

		// Un exercice garde l'identifiant de sa création, dont l'ordre change d'une base à l'autre : le rendu porte son rang
		// par date de début, et garde tel quel un identifiant qui n'est pas de la structure.
		$starts = [];

		foreach($eStructure['cFinancialYear?']() as $eFinancialYear) {
			$starts[$eFinancialYear['id']] = $eFinancialYear['startDate'];
		}

		asort($starts);

		$ranks = array_flip(array_keys($starts));

		return preg_replace_callback('#(/exercice/|financialYear=)([0-9]+)#', fn(array $match) => isset($ranks[$match[2]]) ? $match[1].'rang-'.($ranks[$match[2]] + 1) : $match[0], $h);

	}

	/**
	 * Sans migration : ce test ne fait que lire, et `connectDatabase()` migre par défaut la base qu'il
	 * ouvre. Une structure sans comptabilité n'a pas de base à ouvrir, et le menu n'en lit rien.
	 */
	private function getStructure(int $structureId): Structure {

		$eStructure = StructureLib::getById($structureId);
		self::setData($eStructure);

		if($eStructure->hasAccounting()) {
			StructureLib::connectDatabase($eStructure, migrate: FALSE);
		} else {
			Structure::setConnected($eStructure);
		}

		return $eStructure;

	}

	/**
	 * Une recette ou un rechargement de la base changent les ateliers, les fonctionnalités, les réglages de l'AMAP et le
	 * démarrage de la comptabilité, et Redis garde les ateliers 24 h. Le rendu se prend sur les défauts du schéma, sur
	 * `FixtureLib::DECOR` et sur les constantes de ce test, posés sur la structure et dans les mémos du processus : ni la
	 * base ni Redis ne sont écrits. Les éléments sont neufs, ceux des mémos étant partagés.
	 */
	private static function setData(Structure $eStructure): void {

		$cProductionReference = \reference\ProductionLib::getAll();

		$eStructure['cProduction'] = new \Collection(array_map(fn(string $fqn) => new Production([
			'fqn' => $fqn,
			'structure' => $eStructure,
			'production' => $cProductionReference[$fqn],
		]), self::PRODUCTIONS[$eStructure['id']]));

		$eFeature = new Feature(FixtureLib::DECOR[$eStructure['id']]['features'] + ['structure' => $eStructure] + self::getDefaults(Feature::model()));
		self::getFeatureCache()->setValue(NULL, [$eStructure['id'] => $eFeature] + self::getFeatureCache()->getValue());

		// Les fonctionnalités d'une AMAP neuve : le défaut du schéma est vide, ce qu'aucune création ne laisse
		$eConfigurationAmap = new \amap\Configuration(['amap' => $eStructure, 'features' => \amap\Configuration::FEATURES_DEFAULT] + self::getDefaults(\amap\Configuration::model()));
		self::getConfigurationAmapCache()->setValue(NULL, [$eStructure['id'] => $eConfigurationAmap] + self::getConfigurationAmapCache()->getValue());

		$eStructure['moneyStepDone?'] = fn() => in_array($eStructure['id'], self::MONEY_STEP_DONE, TRUE);

	}

	/**
	 * @return array [propriété => défaut du schéma]
	 */
	private static function getDefaults(\ModuleModel $model): array {

		$properties = $model->getProperties();

		return array_combine($properties, array_map(fn(string $property) => $model->getDefaultValue($property), $properties));

	}

	/**
	 * @return array [adresse => utilisateur]
	 */
	private function getMembers(int $structureId): array {

		$cMember = Member::model()
			->select([
				'user' => ['email']
			])
			->whereStructure($structureId)
			->whereStatus(Member::IN)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$members = [];

		foreach($cMember as $eMember) {
			$members[$eMember['user']['email']] = $eMember['user'];
		}

		return $members;

	}

	private function connectAs(Member $eMemberTemplate, int $structureId, array $role): void {

		$eUser = new \user\User(['id' => $this->userFabricated++]);
		\user\ConnectionLib::setOnline($eUser);

		$eMember = clone $eMemberTemplate;
		self::resetViews(new \Collection([$eMember]));
		$eMember['structure'] = new Structure(['id' => $structureId]);
		$eMember['role'] = new Role($role + [
			'admin' => FALSE,
			'planning' => Role::DENIED,
			'selling' => FALSE,
			'productionAnalyze' => FALSE,
			'productionObserve' => FALSE,
			'productionExport' => FALSE,
			'commercialisationAnalyze' => FALSE,
			'accounting' => Role::DENIED,
			'accountingAnalyze' => FALSE,
			'sections' => Role::ALL,
		]);

		MemberLib::clearCache();

		self::getMemberCache()->setValue(NULL, [
			$eUser['id'] => new \Collection([$structureId => $eMember]),
		]);

	}

	/**
	 * Les vues d'un membre changent à chaque écran qu'il ouvre, et une adresse du menu peut en dépendre :
	 * une recette jouée sous un compte du décor déplacerait sinon les empreintes.
	 * Le rendu se prend donc sur les défauts du schéma, quelles que soient les vues en base.
	 */
	private static function resetViews(\Collection $cMember): void {

		$properties = array_filter(Member::model()->getProperties(), fn(string $property) => str_starts_with($property, 'view'));

		foreach($cMember as $eMember) {
			foreach($properties as $property) {
				$eMember[$property] = Member::model()->getDefaultValue($property);
			}
		}

	}

	/**
	 * Les vues que Redis garde par structure et par compte (`MemberLib::VIEWS_CACHED`) ne sont pas sur le membre, et
	 * `resetViews()` ne les atteint pas : l'exercice que le menu de la comptabilité affiche se lit dans
	 * `viewAccountingYear`, que toute visite de la comptabilité de F1 sous un compte du décor écrit. Le rendu se prend
	 * sans elles, comme pour un compte qui n'a encore rien choisi, en vidant leur mémo du processus pour le compte
	 * connecté : Redis n'est ni lu ni écrit.
	 */
	private static function resetViewsCached(int $structureId): void {

		$views = self::getViewsCache()->getValue();
		$views[new \ReflectionMethod(MemberLib::class, 'getViewsCachedKey')->invoke(NULL, $structureId, \user\ConnectionLib::getOnline()['id'])] = [];

		self::getViewsCache()->setValue(NULL, $views);

	}

	private static function setPlatform(?array $platform): void {

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, $platform);
		new \ReflectionProperty(\invoicing\PlatformUi::class, 'platform')->setValue(NULL, $platform);

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(MemberLib::class, 'cMemberOnline');
	}

	private static function getViewsCache(): \ReflectionProperty {
		return new \ReflectionProperty(MemberLib::class, 'viewsCached');
	}

	private static function getFeatureCache(): \ReflectionProperty {
		return new \ReflectionProperty(FeatureLib::class, 'cachedByStructure');
	}

	private static function getConfigurationAmapCache(): \ReflectionProperty {
		return new \ReflectionProperty(\amap\ConfigurationLib::class, 'cachedByStructure');
	}

	private static function getMoneyStepCache(): \ReflectionProperty {
		return new \ReflectionProperty(MenuUi::class, 'moneyStepDoneByStructure');
	}

}
?>

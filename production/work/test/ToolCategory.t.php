<?php
namespace work;

/**
 * Les catégories du matériel d'une structure (`ToolCategoryLib`) : celles que le logiciel lui donne, le rangement d'un
 * matériel qui arrive sans catégorie, et ce que devient le matériel quand une catégorie se renomme, se déplace ou se
 * supprime.
 *
 * Chaque cas part de ses propres catégories : celles de la structure hôte s'effacent dans la transaction du cas, que
 * `tearDown()` annule.
 *
 * Lancement : dev/test package=work file=ToolCategory
 */
class ToolCategoryTest extends WorkFixtureTest {

	public function setUp(): void {

		parent::setUp();

		ToolCategory::model()
			->whereStructure($this->eStructure)
			->delete();

	}

	private function createCategory(string $name): ToolCategory {

		$eToolCategory = new ToolCategory(['structure' => $this->eStructure]);
		$eToolCategory->build(ToolCategoryLib::getPropertiesCreate(), ['name' => $name], new \PropertyList('create'));

		ToolCategoryLib::create($eToolCategory);

		return $eToolCategory;

	}

	private function getOwn(string $fqn): ToolCategory {
		return ToolCategoryLib::getByStructure($this->eStructure)->find(fn(ToolCategory $eToolCategory) => $eToolCategory['fqn'] === $fqn, limit: 1, default: new ToolCategory());
	}

	/** Un matériel tel qu'une série ou l'API le crée, sans qu'une catégorie ait été demandée. */
	private function createToolNamed(string $name, array $values = []): Tool {

		$eTool = ToolLib::getNewTool($this->eStructure, NULL);
		$eTool->merge(['name' => $name] + $values);

		ToolLib::create($eTool);

		return $eTool;

	}

	/** Le code de la catégorie lue en base, NULL sans catégorie. */
	private function readFqn(Tool $eTool): ?string {

		$eToolCategory = Tool::model()
			->select(['category' => ['fqn']])
			->whereId($eTool)
			->get()['category'];

		return $eToolCategory->empty() ? NULL : $eToolCategory['fqn'];

	}

	private function readNames(): array {
		return ToolCategoryLib::getByStructure($this->eStructure)->getColumn('name', 'position');
	}

	/** Le nom range le matériel, et un nom que deux catégories se disputent va à celle que son usage désigne. */
	public function testNameSorts(): void {

		$expected = [
			'Tracteur' => 'engin',
			'Motobineuse' => 'engin',
			'Fourgon' => 'engin',
			'Bineuse à étoiles' => 'outil-attele',
			'Broyeur' => 'outil-attele',
			'Pulvérisateur à dos' => 'pulverisateur',
			'Fourche-bêche' => 'outil-main',
			'Houe maraichère' => 'outil-main',
			'BÂCHE TISSÉE 8 m' => 'bache',
			'Film biodégradable 15 µ' => 'bache',
			'Mulch de paille' => 'bache',
			'Silo-sac 30 m' => 'bache',
			'Film 500 trous' => 'voile',
			'P17' => 'voile',
			'P 30' => 'voile',
			'Arceaux' => 'voile',
			'Filet anti-insectes' => 'voile',
			'Filet à ramer' => 'palissage',
			'Filet électrique 50 m' => 'cloture',
			'Plaque de 150' => 'plateau',
			'QP 96' => 'plateau',
			'Semoir 6 rangs' => 'semis',
			'Goutte à goutte' => 'irrigation',
			'Micro-aspersion' => 'irrigation',
			'Caisse plastique' => 'recolte',
			'Ébranchoir' => 'taille',
			'Silo de 40 t' => 'grain',
			'Pressoir' => 'cuverie',
			'Claies de séchage' => 'sechage',
			'Abreuvoir' => 'mangeoire',
			'Cornadis' => 'contention',
			'Tank à lait' => 'traite',
			'Poulailler mobile' => 'abri',
			'Ruchette 6 cadres' => 'ruche',
			'Cadres de corps' => 'hausse',
			'Extracteur 9 cadres' => 'miel',
			'Enfumoir' => 'tenue',
			'Four à pain' => 'cuisson',
			'Congélateur' => 'froid',
			'Sertisseuse' => 'bocal',
			'Cuve de vendange' => 'vendange',
			'Seau' => NULL,
			'Partner' => NULL,
			'Décapeur' => NULL, // Un mot de la règle au milieu d'un autre ne compte pas

			// Ce que le matériel est se lit avant ce à quoi il sert
			'Fourche à foin' => 'outil-main',
			'Couteau à asperges' => 'outil-main',
			'Caisse à abricots' => 'recolte',
			'Remorque à foin' => 'outil-attele',
			'Tondeuse mulching' => 'engin',
			'Bâche de remorque' => 'bache',

			// Un même mot désigne deux matériels
			'Houe rotative' => 'outil-attele',
			'Mini-pelle' => 'engin',
			'Pelle mécanique' => 'engin',
			'Pelle' => 'outil-main',
			'BCS 740' => 'engin',
			'BCS - Broyeur' => 'outil-attele',
			'Plateau fourrager' => 'outil-attele',
			'Rampe' => 'irrigation',
			'Rampe de désherbage' => 'pulverisateur',
			'Cuve de traitement' => 'pulverisateur',
			'Machine de traite' => 'traite',
			'Cellule frigorifique' => 'froid',
			'Cellule à grain' => 'grain',
			'Cadre Dadant' => 'hausse',
			'Cadre à planter' => 'semis',
			'Filets à ramer' => 'palissage',
			'Filet treillis horizontal' => 'palissage',
			'Piquets de clôture' => 'cloture',
			'Abri à cochons' => 'abri',

			'Filet de clôture' => 'cloture',
			'Filets à moutons' => 'cloture',
			'Filet électrifié' => 'cloture',
			'Piquet électrique' => 'cloture',
			'Abris volailles' => 'abri',
			'Abri mobile pour poules' => 'abri',
			'Caissettes de récolte' => 'recolte',
			'Peseuse' => 'recolte',
			'Pèse-bétail' => 'contention',
			'Pompe doseuse' => 'bocal',
			'Plaque de cuisson' => 'cuisson',
			'BCS faucheuse' => 'engin',
			'Faucheuse BCS' => 'engin',
			'Pelle rétro' => 'engin',
			'Plateau tracteur' => 'outil-attele',
			'Fourche à palettes' => 'outil-attele',
			'Godet de chargeur' => 'outil-attele',
			'Bâcheuse' => 'outil-attele',
			'Pailleuse' => 'outil-attele',

			'Rotovator' => 'outil-attele',
			'Rotobêche' => 'outil-attele',
			'Cultirateau' => 'outil-attele',
			'Cultibutte' => 'outil-attele',
			'Sous-soleuse' => 'outil-attele',
			'Décompacteur' => 'outil-attele',
			'Actisol' => 'outil-attele',
			'Cover crop' => 'outil-attele',
			'Girobroyeur' => 'outil-attele',
			'Vibro' => 'outil-attele',
			'Vibroplanche' => 'outil-attele',
			'Fraise rotative' => 'outil-attele',
			'Fraise' => 'outil-attele',
			'Buttoir' => 'outil-attele',
			'Buteuse' => 'outil-attele',
			'Enfouisseur' => 'outil-attele',
			'Faucheuse' => 'outil-attele',
			'Kassine' => 'outil-attele',
			'Benette' => 'outil-attele',
			'Bennette' => 'outil-attele',
			'Rotofil' => 'engin',
			'Enjambeur' => 'engin',
			'Microculteur' => 'engin',
			'Pulvé à dos' => 'pulverisateur',
			'Pousse-pousse' => 'outil-main',
			'Griffe' => 'outil-main',
			'Désherbeur thermique' => 'outil-main',
			'Brûleur thermique' => 'outil-main',
			'Épinette' => 'recolte',
			'Épinette de vendange' => 'vendange',

			// Le nom ne suffit pas à ranger
			'Extracteur à jus' => NULL,
			'Extracteur d\'huiles essentielles' => NULL,
			'Pompe à lisier' => NULL,
			'Plaque vibrante' => NULL,
			'Plateau à fromage' => NULL,
			'Tondeuse à moutons' => NULL,
			'Tank de stockage' => NULL,
			'Traitement de semences' => NULL,
			'Griffe d\'asperge' => NULL,
			'Griffes d\'asperges' => NULL,
			'Fraises' => NULL,
			'Barquette à fraise' => NULL,
			'Vibro-compacteur' => NULL,
			'Chaux pulvérulente' => NULL,
			'Brûleur à gaz' => NULL,
			'Abri froid' => NULL,
			'Bassine de récolte' => NULL,
			'Extracteur de jus' => NULL,
			'Extracteur d\'air' => NULL,
			'Caisse enregistreuse' => NULL,
			'Caisses à outils' => NULL,
		];

		$found = [];

		foreach(array_keys($expected) as $name) {
			$found[$name] = ToolCategoryLib::guess(new Tool(['name' => $name, 'routineName' => NULL, 'action' => new Action()]));
		}

		$this->assertEquals($expected, $found);

	}

	/** Sans nom qui le dise, l'intervention du matériel le range. Un produit n'est jamais rangé, quel que soit son nom. */
	public function testActionThenRoutineSort(): void {

		$guess = fn(string $name, ?string $routineName, ?string $actionFqn, string $actionName) => ToolCategoryLib::guess(new Tool([
			'name' => $name,
			'routineName' => $routineName,
			'action' => new Action(['fqn' => $actionFqn, 'name' => $actionName])
		]));

		$this->assertEquals('recolte', $guess('Seau', NULL, ACTION_RECOLTE, 'Récolte 🧺'), 'l\'intervention de récolte range un seau');
		$this->assertEquals('semis', $guess('Modèle A', NULL, ACTION_SEMIS_DIRECT, 'Semis direct'), 'celle de semis direct');
		$this->assertEquals('semis', $guess('Modèle A', NULL, ACTION_PLANTATION, 'Plantation'), 'celle de plantation');
		$this->assertEquals('plateau', $guess('Modèle A', NULL, ACTION_SEMIS_PEPINIERE, 'Semis pépinière'), 'celle de la pépinière');
		$this->assertEquals('palissage', $guess('Modèle A', NULL, NULL, 'Pose des tuteurs'), 'une intervention créée par la structure range par son nom');
		$this->assertEquals('bache', $guess('Bâche', NULL, ACTION_RECOLTE, 'Récolte'), 'le nom passe avant l\'intervention');
		$this->assertEquals(NULL, $guess('Modèle A', NULL, ACTION_TRAITEMENT, 'Traitement'), 'une intervention qui ne dit rien du matériel');

		$this->assertEquals('plateau', $guess('Bâche de 77', 'tray', ACTION_SEMIS_PEPINIERE, 'Semis pépinière'), 'un plateau de semis est rangé par son type');
		$this->assertEquals('pulverisateur', $guess('Tracteur', 'sprayer', ACTION_TRAITEMENT, 'Traitement'), 'un pulvérisateur aussi');
		$this->assertEquals(NULL, $guess('Paillage de lin', 'fertilizer', ACTION_FERTILISATION, 'Fertilisation'), 'un intrant n\'est pas rangé');
		$this->assertEquals(NULL, $guess('Bâche', 'phyto', ACTION_TRAITEMENT, 'Traitement'), 'un produit de traitement non plus');

	}

	/** Chaque atelier du référentiel dit ses catégories, et tout code que les règles rendent est une catégorie du logiciel. */
	public function testCodesAreKnown(): void {

		$fqns = ToolCategoryLib::getFqns();

		$productions = \reference\Production::model()->getColumn('fqn');
		$this->assertEquals([], array_values(array_diff($productions, array_keys(ToolCategoryLib::PRODUCTIONS))), 'un atelier du référentiel sans catégories');
		$this->assertEquals([], array_values(array_diff(array_keys(ToolCategoryLib::PRODUCTIONS), $productions)), 'des catégories pour un atelier qui n\'existe pas');

		$guessed = array_column([...ToolCategoryLib::NAMES, ...ToolCategoryLib::ACTIONS], 0);
		$this->assertEquals([], array_values(array_diff($guessed, $fqns)), 'une règle rend un code qu\'aucune structure ne peut avoir');

		$names = array_map(fn(string $fqn) => ToolCategoryUi::getName($fqn), $fqns);
		$this->assertEquals($names, array_values(array_unique($names)), 'deux catégories du logiciel portent le même nom');

		$this->assertTrue(count($fqns) < WorkSetting::TOOL_CATEGORIES_LIMIT, 'toutes les catégories du logiciel tiennent sous le plafond');

	}

	/** Un matériel créé sans qu'on ait demandé sa catégorie prend celle de son nom, si la structure l'a. */
	public function testCreatedToolIsSorted(): void {

		ToolCategoryLib::createMissing($this->eStructure, ['bache', 'recolte']);

		$this->assertEquals('bache', $this->readFqn($this->createToolNamed('Bâche du test '.uniqid())), 'un matériel nommé depuis une série');
		$this->assertEquals(NULL, $this->readFqn($this->createToolNamed('Filet à ramer du test '.uniqid())), 'sans la catégorie Palissage, il n\'est pas rangé ailleurs');

		if($this->requireAction(ACTION_RECOLTE)) {
			$this->assertEquals('recolte', $this->readFqn($this->createToolNamed('Seau du test '.uniqid(), ['action' => $this->getAction(ACTION_RECOLTE)])), 'et par son intervention');
		}

	}

	/** Ce que la personne a choisi au formulaire reste, « Non catégorisé » compris. */
	public function testChosenCategoryStays(): void {

		ToolCategoryLib::createMissing($this->eStructure, ['bache', 'voile']);

		$this->assertEquals('voile', $this->readFqn($this->createToolNamed('Bâche du test '.uniqid(), ['category' => $this->getOwn('voile')])), 'une autre catégorie que celle du nom');

		$eTool = $this->createToolNamed('Bâche du test '.uniqid(), ['category' => new ToolCategory()]);
		$this->assertEquals(NULL, $this->readFqn($eTool), '« Non catégorisé »');

		$eTool['name'] = 'Bâche renommée '.uniqid();
		ToolLib::update($eTool, ['name']);
		$this->assertEquals(NULL, $this->readFqn($eTool), 'un matériel qu\'on modifie n\'est pas rangé à nouveau');

	}

	/** Une catégorie supprimée entre l'affichage du formulaire et son enregistrement n'en laisse aucune trace. */
	public function testCategoryGoneBeforeSaving(): void {

		ToolCategoryLib::createMissing($this->eStructure, ['bache', 'voile']);

		$eToolCategory = $this->getOwn('voile');
		$eTool = $this->createToolNamed('Bâche du test '.uniqid());

		ToolCategoryLib::delete($this->getOwn('voile'));

		$eTool['category'] = $eToolCategory;
		ToolLib::update($eTool, ['category']);
		$this->assertEquals(0, Tool::model()->whereId($eTool)->whereCategory('!=', NULL)->count(), 'le matériel modifié est sans catégorie');

		$eTool = $this->createToolNamed('Filet du test '.uniqid(), ['category' => $eToolCategory]);
		$this->assertEquals(0, Tool::model()->whereId($eTool)->whereCategory('!=', NULL)->count(), 'le matériel créé aussi');

	}

	/**
	 * Créer, déplacer ou supprimer une catégorie, y ranger un matériel prend d'abord la ligne de la structure. Une série crée
	 * tout son matériel dans une transaction, dans l'ordre de sa saisie : sans ce premier verrou commun, deux séries qui
	 * rangent dans les deux mêmes catégories en ordre inverse, ou une série et une suppression, s'interbloquent
	 * (`1213 Deadlock found`, mesuré le 2026-12-22 à deux processus). La course ne se rejoue pas dans la transaction d'un
	 * test : l'ordre se lit aux requêtes du geste.
	 */
	public function testStructureIsLockedFirst(): void {

		$eToolCategory = $this->createCategory('Tenue du test');
		$this->createCategory('Suivante du test');

		$eTool = $this->createToolNamed('Bâche du test '.uniqid(), ['category' => new ToolCategory()]);

		$gestures = [
			'créer un matériel rangé' => fn() => $this->createToolNamed('Filet du test '.uniqid(), ['category' => $eToolCategory]),
			'ranger un matériel' => function() use($eTool, $eToolCategory) {
				$eTool['category'] = $eToolCategory;
				ToolLib::update($eTool, ['category']);
			},
			'créer une catégorie' => fn() => $this->createCategory('Neuve du test'),
			'ajouter celles du logiciel' => fn() => ToolCategoryLib::createMissing($this->eStructure, ['bache']),
			'déplacer une catégorie' => fn() => ToolCategoryLib::incrementPosition($eToolCategory, 1),
			'supprimer une catégorie' => fn() => ToolCategoryLib::delete($eToolCategory),
		];

		foreach($gestures as $label => $gesture) {

			$queries = \Database::capture($gesture);

			$structure = $this->findLockOn($queries, \structure\Structure::model());

			$this->assertTrue($structure !== NULL and $structure === $this->findLockOn($queries), $label.' : la structure se verrouille en premier');
			$this->assertTrue($structure < $this->findQuery($queries, fn(string $query) => preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/', $query) === 1), $label.' : et avant toute écriture');

		}

	}

	/**
	 * Un matériel sans catégorie s'enregistre sans prendre la structure, un produit aussi. Sa ligne reste tenue jusqu'à la fin
	 * de la série qui le crée : supprimer une catégorie ne lit donc que le matériel qu'elle range, sans quoi la série et la
	 * suppression s'interbloquent.
	 */
	public function testStructureStaysFreeWithoutCategory(): void {

		$eToolCategory = $this->createCategory('Tenue du test');

		$eTool = $this->createToolNamed('Engrais du test '.uniqid(), ['category' => new ToolCategory()]);

		$gestures = [
			'créer un matériel sans catégorie' => fn() => $this->createToolNamed('Seau du test '.uniqid(), ['category' => new ToolCategory()]),
			'enregistrer un produit' => function() use($eTool) {
				$eTool->merge(['routineName' => 'fertilizer', 'routineValue' => []]);
				ToolLib::update($eTool, ['routineName', 'routineValue']);
			},
		];

		foreach($gestures as $label => $gesture) {
			$this->assertEquals(NULL, $this->findLockOn(\Database::capture($gesture), \structure\Structure::model()), $label.' : la structure reste libre');
		}

		$queries = \Database::capture(fn() => ToolCategoryLib::delete($eToolCategory));
		$detach = $this->findQuery($queries, fn(string $query) => str_contains($query, 'UPDATE') and str_contains($query, '`workTool`'));

		$this->assertTrue($detach !== NULL and str_contains($queries[$detach], 'FORCE INDEX(`workTool_index_0`)'), 'supprimer une catégorie passe par l\'index de la catégorie : '.($queries[$detach] ?? 'aucune requête'));

	}

	/** Un matériel qui devient un produit quitte sa catégorie, par sa fiche comme par l'ajout d'un produit du même nom. */
	public function testProductLosesItsCategory(): void {

		if($this->requireAction(ACTION_TRAITEMENT) === FALSE or $this->requireAction(ACTION_FERTILISATION) === FALSE) {
			return;
		}

		ToolCategoryLib::createMissing($this->eStructure, ['bache']);

		$eTool = $this->createToolNamed('Paillage du test '.uniqid(), ['action' => $this->getAction(ACTION_FERTILISATION)]);
		$this->assertEquals('bache', $this->readFqn($eTool), 'le matériel est rangé');

		$eTool->merge(['routineName' => 'fertilizer', 'routineValue' => []]);
		ToolLib::update($eTool, ['routineName', 'routineValue']);
		$this->assertEquals(NULL, $this->readFqn($eTool), 'devenu un intrant, il n\'a plus de catégorie');

		$name = 'Bâche du test '.uniqid();
		$eTool = $this->createToolNamed($name);

		ToolLib::create(new Tool([
			'structure' => $this->eStructure,
			'name' => $name,
			'action' => $this->getAction(ACTION_TRAITEMENT),
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => 'phyto',
			'routineValue' => ['amm' => NULL, 'dose' => 1.0, 'unit' => 'L/ha', 'water' => NULL]
		]));

		$this->assertEquals('phyto', Tool::model()->whereId($eTool)->getValue('routineName'), 'le matériel du même nom est devenu le produit');
		$this->assertEquals(NULL, $this->readFqn($eTool), 'et n\'a plus de catégorie');

	}

	/** Seule une catégorie de la structure se choisit, et jamais pour un produit. */
	public function testCategoryPosted(): void {

		if($this->requireStructureForeign() === FALSE) {
			return;
		}

		ToolCategoryLib::createMissing($this->eStructure, ['bache']);

		$eToolCategoryForeign = new ToolCategory([
			'name' => 'Catégorie témoin '.uniqid(),
			'structure' => $this->getStructureForeign(),
			'position' => 1
		]);
		// Posée par le modèle : le témoin n'a besoin que d'une ligne portant une autre structure
		ToolCategory::model()->insert($eToolCategoryForeign);

		$build = function(?string $routineName, ?int $category): \FailWatch {

			$eTool = new Tool(['structure' => $this->eStructure, 'routineName' => $routineName]);

			$fw = new \FailWatch();
			$eTool->build(['category'], ['category' => $category], new \PropertyList('create'));

			return $fw;

		};

		$this->assertTrue($build(NULL, $this->getOwn('bache')['id'])->ok(), 'une catégorie de la structure est acceptée');
		$this->assertTrue($build('tray', $this->getOwn('bache')['id'])->ok(), 'pour un plateau de semis aussi');
		$this->assertTrue($build(NULL, NULL)->ok(), '« Non catégorisé » est accepté');
		$this->assertTrue($build(NULL, $eToolCategoryForeign['id'])->has('Tool::category.owned'), 'celle d\'une autre structure est refusée');
		$this->assertTrue($build('phyto', $this->getOwn('bache')['id'])->has('Tool::category.product'), 'un produit n\'en reçoit pas');
		$this->assertTrue($build('phyto', NULL)->ok(), 'un produit sans catégorie est accepté');

	}

	/** Les catégories du logiciel s'ajoutent à la suite, sans doubler ni toucher celles que la structure a. */
	public function testMissingAreAdded(): void {

		ToolCategoryLib::createMissing($this->eStructure, ['voile', 'bache', 'engin']);
		$this->assertEquals([1 => 'Engin à moteur', 2 => 'Bâche et paillage', 3 => 'Voile, filet et arceau'], $this->readNames(), 'dans l\'ordre du logiciel, quel que soit celui de la demande');

		$eToolCategory = $this->getOwn('bache');
		$eToolCategory['name'] = 'Bâches';
		ToolCategoryLib::update($eToolCategory, ['name']);

		$this->createCategory('IRRIGATION');
		$this->createCategory('cloture');

		ToolCategoryLib::createMissing($this->eStructure, ['bache', 'irrigation', 'cloture', 'froid']);

		$this->assertEquals([1 => 'Engin à moteur', 2 => 'Bâches', 3 => 'Voile, filet et arceau', 4 => 'IRRIGATION', 5 => 'cloture', 6 => 'Froid'], $this->readNames(), 'ni la catégorie renommée, ni un nom déjà pris à la casse et aux accents près');
		$this->assertTrue($this->getOwn('irrigation')->empty(), 'la catégorie de la structure ne devient pas celle du logiciel');

		$this->assertEquals('bache', $this->readFqn($this->createToolNamed('Bâche du test '.uniqid())), 'une catégorie renommée reçoit toujours son matériel');

	}

	/** Renommer une catégorie ne change rien au type du matériel qu'elle range. */
	public function testRenameKeepsTheRoutine(): void {

		if($this->requireAction(ACTION_SEMIS_PEPINIERE) === FALSE) {
			return;
		}

		ToolCategoryLib::createMissing($this->eStructure, ['plateau']);

		$eTool = $this->createToolNamed('Modèle du test '.uniqid(), [
			'action' => $this->getAction(ACTION_SEMIS_PEPINIERE),
			'routineName' => 'tray',
			'routineValue' => ['value' => 150]
		]);

		$eToolCategory = $this->getOwn('plateau');
		$eToolCategory['name'] = 'Plaques';
		ToolCategoryLib::update($eToolCategory, ['name']);

		$eToolRead = ToolLib::getById($eTool['id']);

		$this->assertEquals('tray', $eToolRead['routineName']);
		$this->assertEquals(150, $eToolRead['routineValue']['value']);
		$this->assertTrue($eToolRead['category']->is($eToolCategory), 'le plateau reste dans la catégorie renommée');

	}

	/** Un nom déjà pris se refuse à la création comme au renommage, sans rien écrire. */
	public function testNameIsTaken(): void {

		$this->createCategory('Arrosage');
		$eToolCategory = $this->createCategory('Outillage');

		$fw = new \FailWatch();
		$this->createCategory('ARROSAGE');
		$this->assertTrue($fw->has('ToolCategory::name.duplicate'), 'une seconde catégorie du même nom');

		$eToolCategory['name'] = 'arrosage';

		$fw = new \FailWatch();
		ToolCategoryLib::update($eToolCategory, ['name']);
		$this->assertTrue($fw->has('ToolCategory::name.duplicate'), 'un renommage vers un nom pris');

		$this->assertEquals([1 => 'Arrosage', 2 => 'Outillage'], $this->readNames());

	}

	/** Au plafond, une catégorie de plus se refuse. */
	public function testLimit(): void {

		$cToolCategory = new \Collection();

		for($position = 1; $position < WorkSetting::TOOL_CATEGORIES_LIMIT; $position++) {
			$cToolCategory[] = new ToolCategory(['structure' => $this->eStructure, 'name' => 'Catégorie '.$position, 'position' => $position]);
		}

		// Posées par le modèle, en une requête : seul leur nombre compte
		ToolCategory::model()->insert($cToolCategory);

		$fw = new \FailWatch();

		$this->createCategory('La dernière');
		$this->assertTrue($fw->ok(), 'la dernière place est libre');

		$this->createCategory('Une de trop');
		$this->assertTrue($fw->has('ToolCategory::limitReached'), 'la suivante est refusée');

		$this->assertEquals(WorkSetting::TOOL_CATEGORIES_LIMIT, ToolCategory::model()->whereStructure($this->eStructure)->count());

	}

	/** Supprimer une catégorie garde son matériel, le sort de toute catégorie, et resserre les suivantes. */
	public function testDeleteKeepsTheTools(): void {

		ToolCategoryLib::createMissing($this->eStructure, ['engin', 'bache', 'voile']);

		$eTool = $this->createToolNamed('Bâche du test '.uniqid());
		$eToolInactive = $this->createToolNamed('Bâche du test '.uniqid());
		$eToolOther = $this->createToolNamed('Filet du test '.uniqid());

		$eToolInactive['status'] = Tool::INACTIVE;
		ToolLib::update($eToolInactive, ['status']);

		ToolCategoryLib::delete($this->getOwn('bache'));

		$this->assertEquals([1 => 'Engin à moteur', 2 => 'Voile, filet et arceau'], $this->readNames());

		$read = fn(Tool $eTool) => Tool::model()->select(['status', 'category'])->whereId($eTool)->get();

		$this->assertEquals(Tool::ACTIVE, $read($eTool)['status'], 'le matériel reste');
		$this->assertTrue($read($eTool)['category']->empty(), 'sans catégorie');
		$this->assertTrue($read($eToolInactive)['category']->empty(), 'le matériel désactivé aussi');
		$this->assertEquals('voile', $this->readFqn($eToolOther), 'celui d\'une autre catégorie ne bouge pas');

		$this->createCategory('Arrosage');
		$this->assertEquals([1 => 'Engin à moteur', 2 => 'Voile, filet et arceau', 3 => 'Arrosage'], $this->readNames(), 'la suivante se place après la dernière');

	}

	/** Supprimer une catégorie qu'une autre requête a déjà supprimée laisse les autres à leur rang. */
	public function testDeleteOnceGone(): void {

		ToolCategoryLib::createMissing($this->eStructure, ['engin', 'bache', 'voile']);

		$eToolCategory = $this->getOwn('engin');

		ToolCategoryLib::delete($this->getOwn('engin'));

		ToolCategoryLib::delete($eToolCategory);

		$this->assertEquals([1 => 'Bâche et paillage', 2 => 'Voile, filet et arceau'], $this->readNames());

	}

	/** Une flèche échange deux voisines, et ne fait rien au bord. */
	public function testMove(): void {

		ToolCategoryLib::createMissing($this->eStructure, ['engin', 'bache', 'voile']);

		ToolCategoryLib::incrementPosition($this->getOwn('voile'), -1);
		$this->assertEquals([1 => 'Engin à moteur', 2 => 'Voile, filet et arceau', 3 => 'Bâche et paillage'], $this->readNames());

		ToolCategoryLib::incrementPosition($this->getOwn('engin'), 1);
		$this->assertEquals([1 => 'Voile, filet et arceau', 2 => 'Engin à moteur', 3 => 'Bâche et paillage'], $this->readNames());

		ToolCategoryLib::incrementPosition($this->getOwn('voile'), -1);
		ToolCategoryLib::incrementPosition($this->getOwn('bache'), 1);
		ToolCategoryLib::incrementPosition($this->getOwn('engin'), -2);
		$this->assertEquals([1 => 'Voile, filet et arceau', 2 => 'Engin à moteur', 3 => 'Bâche et paillage'], $this->readNames(), 'ni au bord, ni de deux rangs');

	}

	/** L'API range le matériel qu'elle crée, sans rien changer à ce qu'elle rend ni à ce qu'une modification laisse. */
	public function testApi(): void {

		ToolCategoryLib::createMissing($this->eStructure, ['bache', 'voile']);

		$body = ['action' => NULL, 'stock' => NULL, 'comment' => NULL, 'routineName' => NULL, 'routineValue' => NULL];

		$create = $this->callApi('POST', 'tool', body: ['name' => 'Bâche du test '.uniqid()] + $body);

		$this->assertEquals(201, $create['status']);
		$this->assertFalse(array_key_exists('category', $create['body']), 'la réponse garde ses champs');

		$eTool = new Tool(['id' => $create['body']['id']]);

		$this->assertEquals('bache', $this->readFqn($eTool), 'le matériel créé par l\'API est rangé');

		$update = $this->callApi('PUT', 'tool/{id}', body: ['name' => 'Filet du test '.uniqid()] + $body, get: ['id' => $eTool['id']]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('bache', $this->readFqn($eTool), 'renommé, il garde sa catégorie');

	}

}
?>

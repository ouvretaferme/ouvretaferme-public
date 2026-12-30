<?php
namespace map;

/**
 * Le plan d'une structure pour une saison, à plat, tel que le lit une scène 3D.
 *
 * `version` (`MapSetting::SCENE_VERSION`) ne monte que sur un retrait, un changement de sens ou un
 * changement d'ordre dans un tuple, jamais sur une clé ajoutée ni sur une colonne ajoutée en fin de
 * tuple : une scène lit `tasks`, `harvests` et `crew` par les noms de `columns`, pas par leur rang.
 *
 * Chaque bloc se lit seul et se borne par la structure reçue, les identifiants passant de l'un à
 * l'autre en `IN` : les tâches, les récoltes et l'équipe peuvent partir dans une seconde réponse sans
 * que le format change.
 */
class SceneLib {

	const COLUMNS_TASK = \series\TaskLib::COLUMNS_SCENE;
	const COLUMNS_HARVEST = \series\HarvestLib::COLUMNS_SCENE;
	const COLUMNS_CREW = ['date', 'members', 'team'];

	/**
	 * Les espèces du référentiel que la scène dessine selon leur sorte (`getKind()`), par `fqn`, et ce que chaque tag de leurs variétés
	 * (`\reference\PlantTag`) en dit. Une sorte se nomme par son slug au catalogue de la scène (`base/scene/model/species.json`).
	 * - `plain`, l'espèce elle-même, pour celles qu'une couleur suffit à distinguer : une variété sans type y prend sa teinte ;
	 * - `types`, la sorte, NULL quand la scène ne la dessine pas ;
	 * - `precedences`, le tag qui se tait à côté d'un autre, qui dit le type plus précisément ;
	 * - `colors`, la couleur ;
	 * - `tints`, la sorte que devient un type dans une couleur, NULL quand aucun modèle ne la montre : une couleur absente garde le type ;
	 * - `bicolor`, si une variété de deux couleurs garde son type, sinon elles se contredisent.
	 */
	const KINDS_BY_TAG = [
		'courge' => [
			'types' => [
				'butternut' => 'butternut',
				'potimarron' => 'potimarron',
				'spaghetti' => 'courge-spaghetti',
				'potiron' => NULL,
				'citrouille' => NULL,
				'musquee' => NULL,
			],
			// Une butternut est une courge musquée, un potimarron se dit aussi potiron
			'precedences' => ['butternut' => 'musquee', 'potimarron' => 'potiron'],
			'colors' => [
				'vert' => 'dark', 'bleu' => 'dark', 'noir' => 'dark',
				'rouge' => 'red', 'rose' => 'red',
				'orange' => 'orange',
				'jaune' => 'yellow',
			],
			'tints' => [
				'potimarron' => ['dark' => NULL],
				'courge-spaghetti' => ['dark' => NULL, 'red' => NULL, 'orange' => 'courge-spaghetti-orange'],
			],
			'bicolor' => FALSE,
		],
		'melon' => [
			'types' => [
				'charentais' => 'melon-charentais',
				'galia' => 'melon-galia',
				'jaune' => 'melon-jaune',
				'vert' => 'melon-vert',
			],
			// L'un et l'autre jaunissent en mûrissant
			'precedences' => ['charentais' => 'jaune', 'galia' => 'jaune'],
			'colors' => [],
			'tints' => [],
			'bicolor' => FALSE,
		],
		'laitue' => [
			'types' => [
				'batavia' => 'laitue-batavia',
				'romaine' => 'laitue-romaine',
				'sucrine' => 'sucrine',
				'pommee' => 'laitue-pommee',
				'beurre' => 'laitue-pommee',
				'feuille-de-chene' => NULL,
			],
			'precedences' => [],
			// Le référentiel dit la même variété brune et rouge, ou blonde et verte
			'colors' => [
				'rouge' => 'red', 'brune' => 'red', 'rougette' => 'red',
				'verte' => 'green', 'blonde' => 'green',
			],
			'tints' => [
				'laitue-batavia' => ['red' => 'laitue-batavia~batavia-rouge'],
				'laitue-romaine' => ['red' => NULL],
				'sucrine' => ['red' => NULL],
				'laitue-pommee' => ['red' => NULL],
			],
			// Une salade verte et rouge prend son type dans sa forme verte
			'bicolor' => TRUE,
		],
		'radis-botte' => [
			'types' => [
				'rond' => 'radis-botte-rond',
				'demi-long' => NULL,
				'long' => NULL,
			],
			'precedences' => [],
			'colors' => [
				'rouge' => 'red', 'rose' => 'red',
				'blanc' => 'white',
				'violet' => 'purple',
			],
			'tints' => [
				'radis-botte-rond' => ['white' => NULL, 'purple' => NULL],
			],
			'bicolor' => FALSE,
		],
		'betterave' => [
			'plain' => 'betterave',
			'types' => [],
			'precedences' => [],
			'colors' => [
				'rouge' => 'red',
				'jaune' => 'yellow',
				'blanche' => 'white',
			],
			'tints' => [
				'betterave' => ['yellow' => 'betterave~betterave-jaune'],
			],
			'bicolor' => FALSE,
		],
		'blette' => [
			'plain' => 'blette',
			'types' => [],
			'precedences' => [],
			'colors' => [
				'blanche' => 'white',
				'jaune' => 'yellow',
				'multicolore' => 'mixed',
				'rouge' => 'red',
				'verte' => 'green',
			],
			'tints' => [
				'blette' => ['white' => 'blette~blette-blanche'],
			],
			'bicolor' => FALSE,
		],
		'carotte' => [
			'plain' => 'carotte',
			'types' => [],
			'precedences' => [],
			'colors' => [
				'orange' => 'orange',
				'violette' => 'purple',
				'jaune' => 'yellow',
				'blanche' => 'white',
				'rouge' => 'red',
			],
			'tints' => [
				'carotte' => ['purple' => 'carotte~carotte-violette', 'yellow' => 'carotte~carotte-jaune'],
			],
			'bicolor' => FALSE,
		],
		'chou-rave' => [
			'plain' => 'chou-rave',
			'types' => [],
			'precedences' => [],
			'colors' => [
				'blanc' => 'green', 'vert' => 'green',
				'violet' => 'purple',
			],
			'tints' => [
				'chou-rave' => ['purple' => 'chou-rave~chou-rave-violet'],
			],
			'bicolor' => FALSE,
		],
		'courgette' => [
			'plain' => 'courgette',
			'types' => [],
			'precedences' => [],
			'colors' => [
				'verte' => 'green',
				'jaune' => 'yellow',
				'blanche' => 'white',
			],
			'tints' => [
				'courgette' => ['yellow' => 'courgette~courgette-jaune'],
			],
			'bicolor' => FALSE,
		],
		'navet' => [
			'plain' => 'navet',
			'types' => [],
			'precedences' => [],
			'colors' => [
				// La couleur d'un navet est celle de son collet
				'violet' => 'purple', 'rose' => 'purple',
				'jaune' => 'yellow',
				'blanc' => 'white',
			],
			'tints' => [
				'navet' => ['yellow' => 'navet~navet-jaune', 'white' => 'navet~navet-blanc'],
			],
			'bicolor' => FALSE,
		],
		'oignon' => [
			'plain' => 'oignon',
			'types' => [],
			'precedences' => [],
			'colors' => [
				'jaune' => 'yellow',
				'rouge' => 'red', 'rose' => 'red',
				'blanc' => 'white',
			],
			'tints' => [
				'oignon' => ['red' => 'oignon~oignon-rouge', 'white' => 'oignon~oignon-blanc'],
			],
			'bicolor' => FALSE,
		],
		'radis-rave' => [
			'plain' => 'radis-rave',
			'types' => [],
			'precedences' => [],
			'colors' => [
				'noir' => 'black',
				'blanc' => 'white',
				'violet' => 'purple',
				'rose' => 'pink', 'rouge' => 'pink',
			],
			'tints' => [
				'radis-rave' => ['white' => 'radis-rave~radis-rave-blanc', 'purple' => 'radis-rave~radis-rave-violet', 'pink' => 'radis-rave~radis-rave-rose'],
			],
			'bicolor' => FALSE,
		],
		'haricot' => [
			'plain' => 'haricot',
			'types' => [],
			'precedences' => [],
			'colors' => [
				'vert' => 'green',
				'beurre' => 'yellow',
				'violet' => 'purple',
			],
			'tints' => [
				'haricot' => ['yellow' => 'haricot-beurre', 'purple' => 'haricot-violet'],
			],
			'bicolor' => FALSE,
		],
		'poivron' => [
			'plain' => 'poivron',
			'types' => [
				'cornu' => 'poivron-cornu',
			],
			'precedences' => [],
			'colors' => [
				'rouge' => 'red',
				'jaune' => 'yellow',
				'orange' => 'orange',
				'chocolat' => 'brown',
				'vert' => 'green',
				'violet' => 'purple',
				'blanc' => 'white',
			],
			'tints' => [
				'poivron' => ['red' => 'poivron-rouge', 'yellow' => 'poivron-jaune', 'orange' => 'poivron-orange', 'brown' => 'poivron-chocolat'],
				'poivron-cornu' => ['yellow' => 'poivron-cornu-jaune'],
			],
			'bicolor' => FALSE,
		],
		'tomate' => [
			'plain' => 'tomate',
			'types' => [
				'cerise' => 'tomate-cerise', 'cocktail' => 'tomate-cerise',
				'allongee' => 'tomate-allongee',
				'coeur-de-boeuf' => 'tomate-coeur',
			],
			'precedences' => [],
			'colors' => [
				'rouge' => 'red',
				'rose' => 'pink',
				'noire' => 'black',
				'jaune' => 'yellow',
				'orange' => 'orange',
				'verte' => 'green',
				'blanche' => 'white',
			],
			'tints' => [
				'tomate' => ['black' => 'tomate-noire', 'yellow' => 'tomate-jaune'],
				'tomate-cerise' => ['black' => 'tomate-cerise-noire', 'yellow' => 'tomate-cerise-jaune'],
				'tomate-allongee' => ['black' => 'tomate-allongee-noire'],
			],
			'bicolor' => FALSE,
		],
	];

	/**
	 * La 3D est-elle ouverte à l'une des structures du compte ? Seule une structure qui a la production a un
	 * plan, donc une scène où paraître : l'avatar se fait pour elle, et ses entrées n'existent qu'à cette
	 * condition. `$ccStructure` est la liste des structures du compte par type (`StructureLib::getOnline()`),
	 * déjà chargée pour le menu, comme pour `CourseLib::isOpenByStructures()`.
	 */
	public static function isOpenByStructures(\Collection $ccStructure): bool {

		foreach($ccStructure as $cStructure) {
			foreach($cStructure as $eStructure) {
				if($eStructure->hasFeatureProduction()) {
					return TRUE;
				}
			}
		}

		return FALSE;

	}

	/**
	 * `$crew` dit si l'équipe du planning sort (`getCrew()`). Une scène qui ne la montre pas, le bourg ou la page publique, ne
	 * fait pas lire les présences : `crew` et `team` sortent vides.
	 *
	 * `$avatars` dit si l'équipe sort avec ses avatars, et ne joue donc qu'avec elle : le lecteur voit alors qui est présent
	 * chaque jour de la saison, ce que le planning ne montre qu'à un membre qui a le droit d'y voir les autres. La page le
	 * décide, toute autre scène reçoit l'équipe anonyme.
	 *
	 * `$sceneToken` est le jeton de la page publique qui monte la scène : les modèles importés s'y servent par une route qui ne
	 * demande aucun compte (`DecorUploadLib::getScene()`).
	 */
	public static function getByStructure(\structure\Structure $eStructure, int $season, bool $crew = TRUE, bool $avatars = FALSE, ?string $sceneToken = NULL): array {

		$eStructure->expects(['id', 'name']);

		$ground = self::getGround($eStructure, $season);
		$bedIds = array_column($ground['beds'], 'id');
		$series = \series\SeriesLib::getForScene($eStructure, $season, $bedIds);
		$seriesIds = array_column($series['series'], 'id');
		$tasks = \series\TaskLib::getForScene($eStructure, $seriesIds);
		$eConfiguration = $eStructure->conf(Configuration::class);
		$decorAdopted = DecorLib::isAdopted($eStructure, $eConfiguration);
		$bedsDrawn = self::getBedsDrawn($eStructure, $season, array_column($ground['plots'], 'id'), $bedIds);
		$planning = $crew ? self::getCrew($eStructure, $season, $avatars) : ['crew' => [], 'team' => []];

		$tags = self::getTags($series['series'], $series['cSlice']);

		// La sorte se dit au serveur : la page publique ne reçoit pas les variétés, où elle se lit
		foreach($series['series'] as $position => ['cultivations' => $cultivations]) {
			$series['series'][$position]['cultivations'] = array_map(fn(array $cultivation) => $cultivation + ['kind' => self::getKind($cultivation['fqn'], $tags[$cultivation['id']] ?? [])], $cultivations);
		}

		return [
			'version' => MapSetting::SCENE_VERSION,
			'structure' => $eStructure['id'],
			'name' => $eStructure['name'],
			'season' => $season,
			'center' => self::getCenter($ground['zones']),
			'zones' => $ground['zones'],
			'plots' => $ground['plots'],
			'beds' => $ground['beds'],
			'bedsDrawn' => $bedsDrawn,
			'layers' => self::getLayers($eStructure),
			'decor' => self::getDecor($eStructure, $ground),
			// Les bâtiments que la structure a composés, posés ou non : une pose `batiment` cite l'un d'eux, la rangée les montre tous
			'buildings' => DecorBuildingLib::getForScene($eStructure, $sceneToken),
			// Les éléments importés dans Eau, Nature et Matériel, de même : une pose `objet-*` cite l'un d'eux
			'objects' => DecorObjectLib::getForScene($eStructure, $sceneToken),
			// Le décor par défaut ne se tire que tant que la structure n'a pas son propre décor, même vidé depuis : il se copie au
			// premier geste, ce que `DecorLib::adopt()` refuse une fois l'adoption faite
			'decorAdopted' => $decorAdopted,
			// Le décor par défaut ne tire que ce que `DecorLib::adopt()` enregistrera : la règle `near` se lit autour du centre de
			// toutes les parcelles tracées, que la saison affichée peut ne pas toutes montrer
			'decorReach' => $decorAdopted ? NULL : [
				'center' => DecorLib::getCenter($eStructure),
				'distance' => MapSetting::DECOR_NEAR
			],
			'terrain' => self::getTerrain($eConfiguration),
			'places' => $series['places'],
			'series' => $series['series'],
			'actions' => $tasks['actions'],
			'columns' => [
				'tasks' => self::COLUMNS_TASK,
				'harvests' => self::COLUMNS_HARVEST,
				'crew' => self::COLUMNS_CREW,
			],
			'tasks' => $tasks['tasks'],
			'harvests' => \series\HarvestLib::getForScene($eStructure, $season, $seriesIds),
			'crew' => $planning['crew'],
			'team' => $planning['team'],
		];

	}

	/**
	 * La scène du plan 3D, que la page monte et que la bascule du relief relit : celle du bourg, plus l'équipe du planning, avec
	 * les avatars pour un membre qui voit les autres au planning, et le relief, que le bourg n'a pas. La date du jour dit à l'équipe
	 * ce qui reste à récolter ; elle vient de l'horloge qui choisit la semaine d'ouverture (`getWeekOpen()`).
	 */
	public static function getForPlan(\structure\Structure $eStructure, int $season): array {

		$scene = self::getByStructure($eStructure, $season, avatars: ($eStructure->isMember() and $eStructure->canPlanningLimited()));
		$scene['relief'] = ReliefLib::getForScene($eStructure);
		$scene['today'] = \Clock::date();
		$scene['landscape'] = LandscapeLib::hasTiles($eStructure);

		return $scene;

	}

	/**
	 * La page est demandée par la frise d'une scène ouverte sur une autre saison, qu'elle garde à l'écran si la page refuse.
	 */
	public static function isTimeline(): bool {
		return (\Route::getRequestedOrigin() === SceneUi::ORIGIN_SEASON);
	}

	/**
	 * Refuse la frise d'une session expirée, avec son message. À juger avant la structure, dont le refus mènerait à la connexion.
	 */
	public static function validateTimeline(): void {

		if(self::isTimeline() and \user\ConnectionLib::isLogged() === FALSE) {
			throw new \FailAction('dev\403');
		}

	}

	/**
	 * Refuse la saison que la frise demande quand la scène n'a rien à en montrer : la page garde alors la sienne à l'écran. À juger avant
	 * que la page ne lise la saison, qu'elle remplacerait par la dernière de la structure si elle n'est pas ouverte, et sans parcelle elle
	 * mènerait à la création du plan.
	 */
	public static function validateSeason(\structure\Structure $eStructure, int $season): void {

		$eStructure->validate('canProduction');

		if(
			$eStructure->conf(Configuration::class)->checkSeason($season) === FALSE or
			SeasonLib::whereSeason(Zone::model(), $season)
				->whereStructure($eStructure)
				->whereCoordinates('!=', NULL)
				->exists() === FALSE
		) {
			throw new \FailAction('map\Scene::season.empty');
		}

	}

	/**
	 * Ce qu'une page de la scène du plan passe à `SceneUi::get()` : la scène (`scene`), le catalogue du socle (`bake`), les zones
	 * tracées, id vers nom (`zones`), la semaine et le jour où la scène s'ouvre (`week` sur `weeks`, `day`) et le nombre de planches que la scène
	 * montre sans tracé (`bedsUndrawn`). La 3D du plan de la ferme et celle du plan de culture la montent toutes deux ainsi.
	 */
	public static function load(\stdClass $data, \structure\Structure $eStructure, int $season): void {

		// Les avatars disent qui est présent chaque jour de la saison, et le relief ne se lit que pour le plan : le bourg reçoit la
		// même scène, sans l'un ni l'autre
		$data->scene = self::getForPlan($eStructure, $season);
		$data->bake = self::getBake();

		// Une zone sans contour n'a rien à cadrer dans la scène
		$data->zones = [];

		foreach($data->scene['zones'] as $zone) {
			if($zone['coordinates'] !== NULL) {
				$data->zones[$zone['id']] = $zone['name'];
			}
		}

		// Le même ordre que la liste des zones du plan, que `ZoneLib` trie par nom naturel selon la langue
		uasort($data->zones, fn(string $name1, string $name2) => \L::getCollator(TRUE)->compare($name1, $name2));

		$data->weeks = getWeeksInYear($season);
		$data->week = self::getWeekOpen($season);
		$data->day = self::getDayOpen($season);

		// Une planche qui couvre son jardin ou sa parcelle n'a rien à dessiner ; les autres, la scène les range à la suite dans
		// leur jardin tant qu'elles n'ont pas de tracé (`ScenePlanGeometry::arrange()`)
		$bedsDrawn = array_column($data->scene['bedsDrawn'], 'bed');

		$data->bedsUndrawn = count(array_filter(
			$data->scene['beds'],
			fn(array $bed) => ($bed['plotFill'] === FALSE and $bed['zoneFill'] === FALSE and in_array($bed['id'], $bedsDrawn) === FALSE)
		));

	}

	/**
	 * Ce que les pages de la scène du plan, celle des membres et la publique, passent au conteneur du socle : le catalogue, et l'adresse
	 * de la cuisson des bêtes du paysage, que la scène ne demande que le paysage allumé (`MapSceneLandscape.load()`).
	 */
	public static function getBake(): array {
		return ['pairs' => ['map' => \scene\BakeLib::getPair('map')]] + \scene\BakeLib::getCatalogAndVersions();
	}

	/**
	 * La scène de la page publique, celle du plan pour un visiteur sans compte. Ce qu'il ne voit pas se retire ici, et non à
	 * l'écran : tout ce qui part dans la page se lit dans son source. Ni l'équipe, ni ses présences ; aucun nom libre, la
	 * position des parcelles restant celle du plan ; aucune quantité récoltée, chaque récolte devenant sa part du total de sa
	 * série, le rapport dont la scène tire l'avancement de la récolte.
	 *
	 * Le visiteur n'ouvre pas le détail d'une série : ce que seul ce détail montre ne part pas non plus, ni le nom des
	 * interventions, dont la scène ne lit que la clé (`fqn`), ni les variétés. L'espèce reste, la scène l'écrit sur la planche
	 * qu'elle ne sait pas dessiner et dans sa clé, comme la sorte que disent ses variétés (`kind`), un melon galia ou un oignon rouge, dont elle tire
	 * son modèle. Le modèle d'un bâtiment ou d'un élément qu'aucune pose ne cite n'a pas d'adresse, la route du jeton ne le servant pas
	 * (`DecorUploadLib::getPublic()`).
	 */
	public static function getForPublic(Configuration $eConfiguration, int $season): array {

		$eConfiguration->expects(['sceneToken', 'structure']);

		$scene = self::getByStructure($eConfiguration['structure'], $season, crew: FALSE, sceneToken: $eConfiguration['sceneToken']);
		$scene['relief'] = ReliefLib::getForScene($eConfiguration['structure']);
		$scene['landscape'] = LandscapeLib::hasTiles($eConfiguration['structure']);

		return self::blankForPublic($scene);

	}

	/**
	 * Le plan de `getByStructure()` sans ce que la page publique ne montre pas (`getForPublic()`). La scène range par nom les jardins et
	 * les planches sans tracé (`ScenePlanGeometry.arrange()`) : ils partent dans cet ordre, sans quoi le visiteur, qui n'a plus les
	 * noms, les verrait à une autre place que le membre, et le décor par défaut avec eux.
	 */
	public static function blankForPublic(array $scene): array {

		$collator = \L::getCollator(natural: TRUE);

		usort($scene['plots'], fn(array $first, array $second) => $collator->compare($first['name'] ?? '', $second['name'] ?? ''));

		$ranks = array_flip(array_column($scene['plots'], 'id'));

		usort($scene['beds'], fn(array $first, array $second) => ($ranks[$first['plot']] <=> $ranks[$second['plot']]) ?: $collator->compare($first['name'] ?? '', $second['name'] ?? ''));

		foreach(['zones', 'plots', 'beds', 'series', 'layers', 'buildings', 'objects'] as $key) {
			$scene[$key] = array_map(fn(array $item) => array_replace($item, ['name' => NULL]), $scene[$key]);
		}

		foreach($scene['series'] as $position => $series) {
			$scene['series'][$position]['cultivations'] = array_map(fn(array $cultivation) => array_replace($cultivation, ['harvested' => NULL, 'varieties' => []]), $series['cultivations']);
		}

		$scene['actions'] = array_map(fn(array $action) => array_replace($action, ['name' => NULL]), $scene['actions']);

		foreach(['buildings' => 'building', 'objects' => 'object'] as $key => $column) {

			$posed = array_flip(array_filter(array_column($scene['decor'], $column)));

			$scene[$key] = array_map(fn(array $item) => isset($posed[$item['id']]) ? $item : array_replace($item, ['upload' => NULL]), $scene[$key]);

		}

		$scene['tasks'] = self::blankColumns($scene['tasks'], self::COLUMNS_TASK, ['harvest', 'harvestUnit']);

		$columnSeries = array_search('series', self::COLUMNS_HARVEST, TRUE);
		$columnQuantity = array_search('quantity', self::COLUMNS_HARVEST, TRUE);

		$totals = [];

		foreach($scene['harvests'] as $harvest) {
			$totals[$harvest[$columnSeries]] = ($totals[$harvest[$columnSeries]] ?? 0) + $harvest[$columnQuantity];
		}

		foreach($scene['harvests'] as $position => $harvest) {
			$total = $totals[$harvest[$columnSeries]];
			$scene['harvests'][$position][$columnQuantity] = ($total > 0) ? $harvest[$columnQuantity] / $total : 0;
		}

		$scene['harvests'] = self::blankColumns($scene['harvests'], self::COLUMNS_HARVEST, ['unit']);

		return $scene;

	}

	/**
	 * Les tags des variétés de chaque culture que la scène dessine selon sa sorte, au format de `getKind()`,
	 * `[id de culture => [[tags, tags de la variété de référence], …]]`. Toutes se lisent en une requête, et en aucune quand rien
	 * n'est à demander au référentiel.
	 */
	private static function getTags(array $series, \Collection $cSlice): array {

		$fqns = array_column(array_merge(...array_column($series, 'cultivations')), 'fqn', 'id');

		$cSliceKind = $cSlice->find(fn(\series\Slice $eSlice) => isset(self::KINDS_BY_TAG[$fqns[$eSlice['cultivation']['id']] ?? '']));

		$isTagged = FALSE;
		$referenceIds = [];

		foreach($cSliceKind as $eSlice) {

			$eVariety = $eSlice['variety'];

			if($eVariety['tags'] !== []) {
				$isTagged = TRUE;
			}

			if($eVariety['reference']->notEmpty()) {
				$referenceIds[] = $eVariety['reference']['id'];
			}

		}

		if($isTagged === FALSE and $referenceIds === []) {
			return [];
		}

		[$tags, $tagsReference] = \reference\PlantTagLib::getFqns(array_values(array_unique($referenceIds)));

		$tagsByCultivation = [];

		foreach($cSliceKind as $eSlice) {

			$eVariety = $eSlice['variety'];

			$tagsByCultivation[$eSlice['cultivation']['id']][] = [
				array_values(array_intersect_key($tags, array_flip($eVariety['tags']))),
				$eVariety['reference']->empty() ? [] : ($tagsReference[$eVariety['reference']['id']] ?? [])
			];

		}

		return $tagsByCultivation;

	}

	/**
	 * La sorte d'une culture (`KINDS_BY_TAG`) quand toutes ses variétés disent la même, NULL sinon : elle garde alors le modèle de son
	 * espèce, `$fqn`. `$varieties` porte, par variété, les tags que la structure lui donne puis ceux de sa variété de référence.
	 *
	 * Une espèce créée par la structure, sans `fqn`, n'a pas de tags : le catalogue de la scène la prend par son nom.
	 */
	public static function getKind(?string $fqn, array $varieties): ?string {

		$family = self::KINDS_BY_TAG[$fqn ?? ''] ?? NULL;

		if($family === NULL) {
			return NULL;
		}

		$kinds = array_unique(array_map(fn(array $variety) => self::getKindOfVariety($family, ...$variety), $varieties));

		if(count($kinds) !== 1 or first($kinds) === ($family['plain'] ?? NULL)) {
			return NULL;
		}

		return first($kinds);

	}

	/**
	 * La sorte d'une variété. Le type et la couleur se cherchent chacun dans les tags de la structure, puis dans ceux de la variété de
	 * référence : une structure qui n'a coché que « F1 » garde le type de la référence.
	 */
	private static function getKindOfVariety(array $family, array $tags, array $tagsReference): ?string {

		$types = self::getTagged($family['types'], $tags) ?: self::getTagged($family['types'], $tagsReference);

		$kinds = ($types === []) ?
			[$family['plain'] ?? NULL] :
			array_unique(array_diff_key($types, array_flip(array_intersect_key($family['precedences'], $types))));

		if(count($kinds) !== 1 or first($kinds) === NULL) {
			return NULL;
		}

		$kind = first($kinds);

		$colors = self::getTagged($family['colors'], $tags) ?: self::getTagged($family['colors'], $tagsReference);

		if($colors === []) {
			return $kind;
		}

		$tints = ($family['tints'][$kind] ?? []) + array_fill_keys($colors, $kind);
		$kindsTinted = array_unique(array_intersect_key($tints, array_flip($colors)));

		if(count($kindsTinted) === 1) {
			return first($kindsTinted);
		}

		return $family['bicolor'] ? $kind : NULL;

	}

	/** Ce que `$values` dit de chacun des tags `$tags`, sans ceux dont elle ne dit rien. */
	private static function getTagged(array $values, array $tags): array {
		return array_intersect_key($values, array_flip($tags));
	}

	private static function blankColumns(array $tuples, array $columns, array $blanks): array {

		$positions = array_map(fn(string $column) => array_search($column, $columns, TRUE), $blanks);

		foreach($tuples as $index => $tuple) {
			foreach($positions as $position) {
				$tuples[$index][$position] = NULL;
			}
		}

		return $tuples;

	}

	/**
	 * La semaine où s'ouvre une saison : celle du jour pour l'année en cours, la première pour une saison passée ou à venir, qu'on
	 * ouvre pour la parcourir depuis son début. Les jours de fin décembre ou de début janvier qui appartiennent à une semaine ISO de
	 * l'année voisine ouvrent l'année en cours à son bord.
	 */
	public static function getWeekOpen(int $season): int {

		if($season !== \Clock::year()) {
			return 1;
		}

		$weeks = getWeeksInYear($season);

		$isoYear = (int)\Clock::format('o');
		$year = (int)\Clock::format('Y');

		if($isoYear > $year) {
			return $weeks;
		} else if($isoYear < $year) {
			return 1;
		} else {
			return min((int)\Clock::format('W'), $weeks);
		}

	}

	/**
	 * Le jour de la semaine d'ouverture (`getWeekOpen()`) où la scène s'ouvre, du lundi (0) au dimanche (6). L'année en cours
	 * s'ouvre au jour même, ou au bord de la frise quand il est dans une semaine ISO de l'année voisine. Une
	 * autre saison s'ouvre au 1er janvier quand sa semaine 1 le porte, ce qui est le cas d'un 1er janvier du lundi au jeudi ; plus tard dans
	 * la semaine, il appartient à la dernière semaine de l'année d'avant, que la frise ne montre pas, et la saison s'ouvre au lundi de sa
	 * semaine 1, son premier jour à l'écran.
	 */
	public static function getDayOpen(int $season): int {

		if($season === \Clock::year()) {

			$isoYear = (int)\Clock::format('o');

			if($isoYear > $season) {
				return 6;
			} else if($isoYear < $season) {
				return 0;
			} else {
				return (int)\Clock::format('N') - 1;
			}

		}

		$day = (int)date('N', strtotime($season.'-01-01')) - 1;

		return ($day <= 3) ? $day : 0;

	}

	private static function getGround(\structure\Structure $eStructure, int $season): array {

		$cZone = SeasonLib::whereSeason(Zone::model(), $season)
			->select(['id', 'name', 'area', 'coordinates', 'decorGrass', 'decorSoil', 'decorMeadow'])
			->whereStructure($eStructure)
			->getCollection();

		$cPlot = SeasonLib::whereSeason(Plot::model(), $season)
			->select(['id', 'name', 'zone', 'zoneFill', 'mode', 'decorGreenhouse', 'length', 'width', 'area', 'coordinates'])
			->whereStructure($eStructure)
			->whereZone('IN', $cZone)
			->getCollection();

		$cBed = SeasonLib::whereSeason(Bed::model(), $season)
			->select(['id', 'name', 'plot', 'zoneFill', 'plotFill', 'length', 'width', 'alleyWidth'])
			->whereStructure($eStructure)
			->whereStatus(Bed::ACTIVE)
			->wherePlot('IN', $cPlot)
			->getCollection();

		$ground = ['zones' => [], 'plots' => [], 'beds' => []];

		foreach($cZone as $eZone) {
			$ground['zones'][] = [
				'id' => $eZone['id'],
				'name' => $eZone['name'],
				'area' => $eZone['area'],
				'coordinates' => $eZone['coordinates'],
				'decorGrass' => $eZone['decorGrass'],
				'decorSoil' => $eZone['decorSoil'],
				'decorMeadow' => $eZone['decorMeadow'],
			];
		}

		foreach($cPlot as $ePlot) {
			$ground['plots'][] = [
				'id' => $ePlot['id'],
				'name' => $ePlot['name'],
				'zone' => $ePlot['zone']['id'],
				'zoneFill' => $ePlot['zoneFill'],
				'mode' => $ePlot['mode'],
				'decorGreenhouse' => $ePlot['decorGreenhouse'],
				'length' => $ePlot['length'],
				'width' => $ePlot['width'],
				'area' => $ePlot['area'],
				'coordinates' => $ePlot['coordinates'],
			];
		}

		foreach($cBed as $eBed) {
			$ground['beds'][] = [
				'id' => $eBed['id'],
				'name' => $eBed['name'],
				'plot' => $eBed['plot']['id'],
				'zoneFill' => $eBed['zoneFill'],
				'plotFill' => $eBed['plotFill'],
				'length' => $eBed['length'],
				'width' => $eBed['width'],
				'alleyWidth' => $eBed['alleyWidth'],
			];
		}

		return $ground;

	}

	/**
	 * L'origine de projection d'une scène, en [longitude, latitude] : la moyenne des sommets des zones
	 * tracées. Rien ne s'enregistre en mètres depuis elle, elle n'a donc pas à être un centre exact.
	 */
	private static function getCenter(array $zones): ?array {

		$coordinates = [];

		foreach($zones as $zone) {
			if($zone['coordinates'] !== NULL) {
				$coordinates = array_merge($coordinates, $zone['coordinates']);
			}
		}

		if($coordinates === []) {
			return NULL;
		}

		return [
			round(array_sum(array_column($coordinates, 0)) / count($coordinates), 6),
			round(array_sum(array_column($coordinates, 1)) / count($coordinates), 6),
		];

	}

	/**
	 * Les planches tracées de la saison, une entrée par planche, par leur coin et leur angle (DrawLib::getLine() en donne le
	 * rectangle). Dans chaque jardin, la saison affichée est la plus récente, marque comprise, et les planches s'y suivent dans
	 * l'ordre de pose.
	 */
	private static function getBedsDrawn(\structure\Structure $eStructure, int $season, array $plotIds, array $bedIds): array {

		$cDraw = Draw::model()
			->select(['id', 'plot', 'season', 'bed' => ['length', 'width'], 'corner', 'angle'])
			->whereStructure($eStructure)
			->wherePlot('IN', $plotIds)
			->whereSeason('<=', $season)
			->sort(['season' => SORT_DESC, 'id' => SORT_ASC])
			->getCollection();

		$bedsDrawn = [];
		$seasons = [];

		foreach($cDraw as $eDraw) {

			$plotId = $eDraw['plot']['id'];
			$seasons[$plotId] ??= $eDraw['season'];

			if(
				$eDraw['season'] !== $seasons[$plotId] or
				$eDraw['bed']->empty() or
				in_array($eDraw['bed']['id'], $bedIds) === FALSE or
				$eDraw['bed']['length'] === NULL or
				$eDraw['bed']['width'] === NULL
			) {
				continue;
			}

			$bedsDrawn[] = [
				'bed' => $eDraw['bed']['id'],
				'plot' => $plotId,
				'season' => $eDraw['season'],
				'corner' => $eDraw['corner'],
				'angle' => $eDraw['angle'],
			];

		}

		return $bedsDrawn;

	}

	/**
	 * Le décor posé, toutes saisons confondues puisqu'un retrait l'efface. Une clôture ne sort que si
	 * l'espace qu'elle entoure est rendu avec un contour, pour que toute référence du format se résolve
	 * dans le format et que la scène ait un tour à dessiner. Celle qui ne sort pas reste en base.
	 */
	private static function getDecor(\structure\Structure $eStructure, array $ground): array {

		$zonesOutlined = [];

		foreach($ground['zones'] as $zone) {
			$zonesOutlined[$zone['id']] = ($zone['coordinates'] !== NULL);
		}

		$plotsOutlined = [];

		foreach($ground['plots'] as $plot) {
			$plotsOutlined[$plot['id']] = $plot['zoneFill'] ? $zonesOutlined[$plot['zone']] : ($plot['coordinates'] !== NULL);
		}

		$cDecor = Decor::model()
			->select(['id', 'layer' => ['type'], 'kit', 'building', 'object', 'coordinates', 'angle', 'size', 'seed', 'width', 'model', 'trace', 'diameter', 'laying', 'zone', 'plot', 'hedge', 'gate'])
			->whereStructure($eStructure)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$irrigation = MapSetting::isIrrigationEnabled($eStructure);

		$decor = [];

		foreach($cDecor as $eDecor) {

			// Hors du drapeau de l'irrigation, ses éléments restent en base sans sortir, rangés dans un calque d'irrigation ou non
			if(
				$irrigation === FALSE and
				(in_array($eDecor['kit'], MapSetting::DECOR_IRRIGATION_KITS, TRUE) or ($eDecor['layer']->notEmpty() and $eDecor['layer']['type'] === DecorLayer::IRRIGATION))
			) {
				continue;
			}

			$zoneId = $eDecor['zone']->empty() ? NULL : $eDecor['zone']['id'];
			$plotId = $eDecor['plot']->empty() ? NULL : $eDecor['plot']['id'];

			if(
				($zoneId !== NULL and ($zonesOutlined[$zoneId] ?? FALSE) === FALSE) or
				($plotId !== NULL and ($plotsOutlined[$plotId] ?? FALSE) === FALSE)
			) {
				continue;
			}

			$decor[] = [
				'id' => $eDecor['id'],
				'layer' => $eDecor['layer']->empty() ? NULL : $eDecor['layer']['id'],
				'kit' => $eDecor['kit'],
				'building' => $eDecor['building']->empty() ? NULL : $eDecor['building']['id'],
				'object' => $eDecor['object']->empty() ? NULL : $eDecor['object']['id'],
				'coordinates' => $eDecor['coordinates'],
				'angle' => $eDecor['angle'],
				'size' => $eDecor['size'],
				'seed' => $eDecor['seed'],
				'width' => $eDecor['width'],
				'model' => $eDecor['model'],
				'trace' => $eDecor['trace'],
				'diameter' => $eDecor['diameter'],
				'laying' => $eDecor['laying'],
				'zone' => $zoneId,
				'plot' => $plotId,
				'hedge' => $eDecor['hedge'],
				'gate' => $eDecor['gate'],
			];

		}

		return $decor;

	}

	/**
	 * Les calques ajoutés au décor, dans l'ordre de la carte des calques. Le calque de base n'en est
	 * pas : un décor dont `layer` est nul lui appartient. Un calque d'irrigation ne sort que sous son drapeau.
	 */
	private static function getLayers(\structure\Structure $eStructure): array {

		$irrigation = MapSetting::isIrrigationEnabled($eStructure);

		$layers = [];

		foreach(DecorLayerLib::getByStructure($eStructure) as $eDecorLayer) {

			if($irrigation === FALSE and $eDecorLayer['type'] === DecorLayer::IRRIGATION) {
				continue;
			}

			$layers[] = [
				'id' => $eDecorLayer['id'],
				'name' => $eDecorLayer['name'],
				'type' => $eDecorLayer['type'],
			];

		}

		return $layers;

	}

	private static function getTerrain(Configuration $eConfiguration): array {

		return [
			'grass' => $eConfiguration['decorGrass'],
			'soil' => $eConfiguration['decorSoil'],
			'meadow' => $eConfiguration['decorMeadow'],
		];

	}

	/**
	 * Combien de membres l'équipe du planning compte chaque jour de l'année de la saison, en tuples au format de
	 * `COLUMNS_CREW`. L'équipe et la présence d'un jour sont celles du planning : la même liste de membres
	 * (`MemberLib::getUsersByStructureForPeriod()`), et le même jugement que le temps de travail de la semaine
	 * (`\hr\Presence::isDatePresent()`, `\hr\Absence::isDateAbsent()`), présent sur sa période et pas en absence
	 * ce jour-là. Un jour où personne n'est présent ne sort pas.
	 *
	 * Deux régimes, selon `$avatars` :
	 * - sans, la scène ne sait de l'équipe que son nombre : `team` est vide et la colonne `team` de chaque jour à `NULL`.
	 *   Un rang stable, même vers un corps anonyme, dirait déjà qui manque quel jour ;
	 * - avec, `team` porte une entrée par présent de la saison (`getTeam()`), et la colonne `team` d'un jour les rangs
	 *   dans `team` de ses présents, dans l'ordre croissant, donc les avatars d'abord. Aucun id d'utilisateur ne sort.
	 */
	private static function getCrew(\structure\Structure $eStructure, int $season, bool $avatars): array {

		$cUser = \structure\MemberLib::getUsersByStructureForPeriod($eStructure, $season.'-01-01', $season.'-12-31', withPresenceAbsence: TRUE);

		$days = [];

		for($date = $season.'-01-01'; $date <= $season.'-12-31'; $date = date('Y-m-d', strtotime($date.' + 1 day'))) {

			$userIds = $cUser->find(fn($eUser) => (
				\hr\Presence::isDatePresent($eUser['cPresence'], $date)->notEmpty() and
				\hr\Absence::isDateAbsent($eUser['cAbsence'], $date)->empty()
			), clone: FALSE)->getIds();

			if($userIds !== []) {
				$days[$date] = $userIds;
			}

		}

		if($avatars === FALSE) {

			$crew = [];

			foreach($days as $date => $userIds) {
				$crew[] = [$date, count($userIds), NULL];
			}

			return ['crew' => $crew, 'team' => []];

		}

		$team = self::getTeam($eStructure, $cUser, array_count_values(array_merge(...array_values($days))));
		$ranks = array_flip(array_keys($team));

		$crew = [];

		foreach($days as $date => $userIds) {

			$present = array_map(fn(int $userId) => $ranks[$userId], $userIds);
			sort($present);

			$crew[] = [$date, count($userIds), $present];

		}

		return ['crew' => $crew, 'team' => array_values($team)];

	}

	/**
	 * Les présents de la saison, indexés par id, dans l'ordre de leurs rangs : ceux dont la scène monte le modèle
	 * téléversé, puis ceux dont elle monte la composition, puis les autres, chaque groupe des plus présents aux moins
	 * présents (`$presences`, id vers nombre de jours). La scène ne montre que neuf corps à la fois : les jours où l'équipe
	 * les dépasse, les premiers rangs passent avant.
	 *
	 * Un avatar ne paraît que pour un auteur que la structure admet (`UserAvatarUploadLib::getAuthorsByStructure()`),
	 * composition comprise : la même règle que la route qui sert le modèle. Les autres, fantôme, ancien membre, compte
	 * suspendu ou banni, ont `NULL`, le corps par défaut. Un avatar porte `fiche` (`UserAvatarLib::getFiche()`) et
	 * `eUserAvatarUpload`, le modèle téléversé pour les `MapSetting::CREW_UPLOADS_MAX` plus présents qui en ont un,
	 * vide pour les autres, que la fiche montre.
	 */
	private static function getTeam(\structure\Structure $eStructure, \Collection $cUser, array $presences): array {

		$cUserAuthor = \user\UserAvatarUploadLib::getAuthorsByStructure($eStructure, $cUser);
		$cUserAvatar = \user\UserAvatarLib::getByUsers($cUserAuthor);
		$cUserAvatarUpload = \user\UserAvatarUploadLib::getByUsers($eStructure, $cUserAuthor);

		$userIds = array_keys($presences);

		// À présence égale, l'id départage : les rangs ne changent pas d'une lecture à l'autre
		usort($userIds, fn(int $userId1, int $userId2) => [$presences[$userId2], $userId1] <=> [$presences[$userId1], $userId2]);

		// Trois groupes : le modèle, la composition, le corps par défaut
		$groups = [[], [], []];
		$uploads = 0;

		foreach($userIds as $userId) {

			if($cUserAvatar->offsetExists($userId) === FALSE) {
				$groups[2][$userId] = NULL;
				continue;
			}

			$upload = ($cUserAvatarUpload->offsetExists($userId) and $uploads < MapSetting::CREW_UPLOADS_MAX);

			if($upload) {
				$uploads++;
			}

			$groups[$upload ? 0 : 1][$userId] = [
				'fiche' => \user\UserAvatarLib::getFiche($cUserAvatar[$userId]),
				'eUserAvatarUpload' => $upload ? $cUserAvatarUpload[$userId] : new \user\UserAvatarUpload()
			];

		}

		return $groups[0] + $groups[1] + $groups[2];

	}

}
?>

<?php
namespace map;

/**
 * Le paysage autour du plan 3D : les champs, les bois, les haies, l'eau, les routes, les bâtiments et les arbres que l'IGN porte
 * autour des zones de la structure, lus en tuiles d'un kilomètre environ.
 *
 * La tuile (x, y) couvre les longitudes de x / LANDSCAPE_DIVISIONS_LNG à (x + 1) / LANDSCAPE_DIVISIONS_LNG et les latitudes de
 * y / LANDSCAPE_DIVISIONS_LAT à (y + 1) / LANDSCAPE_DIVISIONS_LAT. Ses objets s'y écrivent réduits : une sorte tirée d'une table
 * fermée, une taille en décimètres, des positions entières de 0 à LANDSCAPE_SCALE le long de chaque côté, de l'ouest à l'est puis
 * du sud au nord, et pour un bâtiment son usage, son toit et ses étages. Aucun texte de l'IGN n'est gardé : ni nom, ni code de
 * culture, ni identifiant d'îlot ou de parcelle.
 *
 * Seuls le cron et, en dev, la commande `map/landscape` interrogent l'IGN : la scène lit ce que la table porte, rien de plus.
 */
class LandscapeLib extends LandscapeCrud {

	/* La sorte d'une parcelle du registre, par groupe de culture (`code_group`) : le maraîchage des voisins (25) se montre en friche,
	   jamais en planches, qui passeraient pour celles de l'utilisateur */
	const array RPG_GROUPS = [
		'1' => 'ble', '3' => 'ble', '4' => 'ble', '8' => 'ble', '9' => 'ble', '14' => 'ble', '15' => 'ble', '24' => 'ble', '26' => 'ble',
		'2' => 'mais',
		'5' => 'colza', '7' => 'colza',
		'6' => 'tournesol',
		'11' => 'jachere',
		'16' => 'fauche', '19' => 'fauche',
		'17' => 'prairie', '18' => 'prairie',
		'20' => 'verger', '22' => 'verger', '23' => 'verger',
		'21' => 'vigne',
		'25' => 'friche', '28' => 'friche',
	];

	const array VEGETATION_NATURES = [
		'Bois' => 'bois',
		'Forêt fermée de feuillus' => 'bois',
		'Forêt ouverte' => 'bois',
		'Forêt fermée de conifères' => 'conifere',
		'Forêt fermée mixte' => 'mixte',
		'Haie' => 'bocage',
		'Lande ligneuse' => 'lande',
		'Verger' => 'verger',
		'Vigne' => 'vigne',
		'Peupleraie' => 'peupleraie',
	];

	const array BUILDING_NATURES = [
		'Serre' => 'serre',
		'Eglise' => 'eglise',
		'Chapelle' => 'eglise',
		'Industriel, agricole ou commercial' => 'hangar',
	];

	/* L'usage d'un bâtiment (`usage_1`). « Indifférencié » n'en dit rien, et un lieu de culte se connait à sa nature */
	const array BUILDING_USAGES = [
		'Résidentiel' => 'logement',
		'Agricole' => 'agricole',
		'Annexe' => 'annexe',
		'Commercial et services' => 'activite',
		'Industriel' => 'activite',
		'Sportif' => 'activite',
	];

	/* La couverture d'un bâtiment, par le chiffre des fichiers fonciers que l'IGN reprend dans `materiaux_de_la_toiture` : ni le béton
	   (4) ni « autres » (9) ne se dessinent */
	const array BUILDING_COVERS = ['1' => 'tuile', '2' => 'ardoise', '3' => 'zinc'];

	const int BUILDING_FLOORS_MAX = 50;

	/* La largeur d'un cours d'eau en décimètres, par classe de l'IGN (`classe_de_largeur`) : le milieu de la classe, et la borne de la
	   dernière, ouverte */
	const array WATER_WIDTHS = [
		'Entre 0 et 5 m' => 25,
		'Entre 5 et 15 m' => 100,
		'Entre 15 et 50 m' => 325,
		'Plus de 50 m' => 500,
	];

	const array ROAD_NATURES = [
		'Route à 1 chaussée' => 'route',
		'Route à 2 chaussées' => 'route',
		'Type autoroutier' => 'route',
		'Bretelle' => 'route',
		'Rond-point' => 'route',
		'Route empierrée' => 'chemin',
		'Chemin' => 'chemin',
	];

	/**
	 * Les tuiles qui couvrent les zones tracées de la structure élargies de LANDSCAPE_REACH mètres, les plus proches des zones
	 * d'abord, au plus LANDSCAPE_TILES_MAX.
	 *
	 * @return array<array{0: int, 1: int}>
	 */
	public static function getTiles(\structure\Structure $eStructure): array {

		$boxes = [];

		foreach(self::getZones($eStructure) as $coordinates) {

			$lngs = array_column($coordinates, 0);
			$lats = array_column($coordinates, 1);

			$boxes[] = [
				MapLib::getDestination([min($lngs), min($lats)], MapSetting::LANDSCAPE_REACH, -90)[0],
				MapLib::getDestination([min($lngs), min($lats)], MapSetting::LANDSCAPE_REACH, 180)[1],
				MapLib::getDestination([max($lngs), max($lats)], MapSetting::LANDSCAPE_REACH, 90)[0],
				MapLib::getDestination([max($lngs), max($lats)], MapSetting::LANDSCAPE_REACH, 0)[1],
			];

		}

		$tiles = [];

		foreach($boxes as [$west, $south, $east, $north]) {

			// Une zone en lanière sur des degrés compterait des milliers de tuiles : son emprise se borne autour de son milieu, où le
			// plafond les prendrait de toute façon, toutes étant à distance nulle
			[$xFirst, $xLast] = self::clip((int)floor($west * MapSetting::LANDSCAPE_DIVISIONS_LNG), (int)floor($east * MapSetting::LANDSCAPE_DIVISIONS_LNG));
			[$yFirst, $yLast] = self::clip((int)floor($south * MapSetting::LANDSCAPE_DIVISIONS_LAT), (int)floor($north * MapSetting::LANDSCAPE_DIVISIONS_LAT));

			for($y = $yFirst; $y <= $yLast; $y++) {
				for($x = $xFirst; $x <= $xLast; $x++) {

					$center = [($x + .5) / MapSetting::LANDSCAPE_DIVISIONS_LNG, ($y + .5) / MapSetting::LANDSCAPE_DIVISIONS_LAT];
					$distance = min(array_map(fn(array $box) => self::getDistanceToBox($center, $box), $boxes));

					$key = $x.'/'.$y;

					if(array_key_exists($key, $tiles) === FALSE or $distance < $tiles[$key]) {
						$tiles[$key] = $distance;
					}

				}
			}

		}

		asort($tiles);

		return array_map(
			fn(string $key) => array_map(intval(...), explode('/', $key)),
			array_slice(array_keys($tiles), 0, MapSetting::LANDSCAPE_TILES_MAX)
		);

	}

	/**
	 * Les structures que le cron passe, les mêmes que pour le relief : celles qui ont tracé une zone, et celles qui gardent des tuiles
	 * après avoir effacé leurs zones, que synchronize() retire.
	 *
	 * @return int[]
	 */
	public static function getStructures(): array {

		$structuresWithDatabase = array_keys(\structure\StructureLib::getDatabasesWithTable(Landscape::model()->getTable()));

		$cStructure = \structure\Structure::model()
			->select('id')
			->whereId('IN', $structuresWithDatabase)
			->whereStatus(\structure\Structure::ACTIVE)
			->sort('id')
			->getCollection();

		$structures = [];

		// Structure par structure : une requête ne traverse pas la base commune et la base d'une structure. Une base illisible ne prive
		// pas les autres de la passe
		foreach($cStructure as $eStructure) {

			\structure\StructureLib::runInStructurePass($eStructure, 'LandscapeLib::getStructures', FALSE, function(\structure\Structure $eStructure) use(&$structures) {

				if(
					Zone::model()->whereStructure($eStructure)->whereCoordinates('!=', NULL)->exists() or
					Landscape::model()->whereStructure($eStructure)->exists()
				) {
					$structures[] = $eStructure['id'];
				}

			});

		}

		return $structures;

	}

	/**
	 * Aligne les tuiles de la structure sur celles que ses zones demandent, comme `ReliefLib::synchronize()`. Une tuile coûte un appel
	 * par couche : elle ne part que s'il reste de quoi la lire entière, et rend le nombre d'appels faits, `$calls` au plus. Les
	 * couches que le service ne connait plus s'ajoutent à `$layersAbsent`, par nom, pour le journal de la passe. `$made` porte le
	 * même nombre d'appels, que l'appelant lit encore quand la lecture lève en route. Les tuiles en échec s'ajoutent, d'une structure
	 * à l'autre, à `$failed`, et à `$failedInRow`, qu'une tuile lue remet à zéro.
	 */
	public static function synchronize(\structure\Structure $eStructure, int $calls, array &$layersAbsent = [], int &$made = 0, int &$failed = 0, int &$failedInRow = 0): int {

		$made = 0;
		$tiles = self::getTiles($eStructure);

		$cLandscape = Landscape::model()
			->select(['id', 'tileX', 'tileY', 'features', 'failedAt', 'uncoveredAt', 'createdAt'])
			->whereStructure($eStructure)
			->getCollection();

		$wanted = array_flip(array_map(fn(array $tile) => $tile[0].'/'.$tile[1], $tiles));
		$existing = [];

		foreach($cLandscape as $eLandscape) {

			$key = $eLandscape['tileX'].'/'.$eLandscape['tileY'];

			if(array_key_exists($key, $wanted) === FALSE) {
				self::delete($eLandscape);
			} else {
				$existing[$key] = $eLandscape;
			}

		}

		$retry = date('Y-m-d H:i:s', \Clock::timestamp() - MapSetting::LANDSCAPE_RETRY);
		$uncoveredRetry = date('Y-m-d H:i:s', \Clock::timestamp() - MapSetting::LANDSCAPE_UNCOVERED_RETRY);
		$refresh = date('Y-m-d H:i:s', \Clock::timestamp() - MapSetting::LANDSCAPE_REFRESH);

		foreach($tiles as [$x, $y]) {

			if($made + count(MapSetting::LANDSCAPE_LAYERS) > $calls) {
				break;
			}

			$key = $x.'/'.$y;

			$eLandscape = array_key_exists($key, $existing) ? $existing[$key] : new Landscape([
				'structure' => $eStructure,
				'tileX' => $x,
				'tileY' => $y,
				'features' => NULL,
				'failedAt' => NULL,
				'uncoveredAt' => NULL,
			]);

			// `createdAt` d'une tuile lue date sa dernière lecture entière, comme celui d'une invitation renvoyée (`InviteLib::resend()`)
			if(
				($eLandscape['features'] !== NULL and $eLandscape['createdAt'] > $refresh) or
				($eLandscape['failedAt'] !== NULL and $eLandscape['failedAt'] > $retry) or
				($eLandscape['uncoveredAt'] !== NULL and $eLandscape['uncoveredAt'] > $uncoveredRetry)
			) {
				continue;
			}

			$layers = self::fetch($x, $y, $made);

			if($layers !== NULL) {
				foreach(array_diff(MapSetting::LANDSCAPE_LAYERS, array_keys($layers)) as $layer) {
					$layersAbsent[$layer] = TRUE;
				}
			}

			// Une couche sans réponse complète met la tuile entière en échec : rien ne s'écrit à moitié, et la tuile se retente le
			// lendemain. Des couches qui répondent toutes sans un seul objet disent une tuile hors du territoire, en mer ou hors de
			// France, que l'IGN redonnerait telle quelle. Dans les deux cas, une tuile relue garde les objets de sa lecture précédente
			$eLandscape['failedAt'] = NULL;
			$eLandscape['uncoveredAt'] = NULL;

			if($layers === NULL) {

				$eLandscape['failedAt'] = \Clock::datetime();
				$failed++;
				$failedInRow++;

			} else {

				$failedInRow = 0;
				$features = self::reduce($x, $y, $layers);

				if($features === []) {
					$eLandscape['uncoveredAt'] = \Clock::datetime();
				} else {
					$eLandscape['features'] = self::encode($features);
					$eLandscape['createdAt'] = \Clock::datetime();
				}

			}

			if($eLandscape->exists()) {
				self::update($eLandscape, ['features', 'failedAt', 'uncoveredAt', 'createdAt']);
			} else {
				self::create($eLandscape);
			}

		}

		return $made;

	}

	/**
	 * Les objets de chaque couche pour une tuile, par nom de couche ; NULL dès qu'une ne répond pas, répond par autre chose qu'une
	 * collection GeoJSON, ou par une collection tronquée à LANDSCAPE_COUNT objets. Seule LANDSCAPE_LAYER_TREES, quand le service ne
	 * la connait plus, manque aux couches rendues sans les annuler. Chaque appel s'ajoute à `$made` avant de partir : celui qui lève
	 * est compté.
	 */
	public static function fetch(int $x, int $y, int &$made = 0): ?array {

		$south = $y / MapSetting::LANDSCAPE_DIVISIONS_LAT;
		$north = ($y + 1) / MapSetting::LANDSCAPE_DIVISIONS_LAT;
		$west = $x / MapSetting::LANDSCAPE_DIVISIONS_LNG;
		$east = ($x + 1) / MapSetting::LANDSCAPE_DIVISIONS_LNG;

		$layers = [];

		foreach(MapSetting::LANDSCAPE_LAYERS as $layer) {

			$made++;

			// En EPSG:4326, WFS 2.0 range l'emprise latitude d'abord
			$response = (MapSetting::$landscapeTransport)(MapSetting::LANDSCAPE_URL, [
				'SERVICE' => 'WFS',
				'VERSION' => '2.0.0',
				'REQUEST' => 'GetFeature',
				'TYPENAMES' => $layer,
				'OUTPUTFORMAT' => 'application/json',
				'SRSNAME' => 'EPSG:4326',
				'COUNT' => MapSetting::LANDSCAPE_COUNT,
				'BBOX' => sprintf('%.9F,%.9F,%.9F,%.9F,urn:ogc:def:crs:EPSG::4326', $south, $west, $north, $east),
			]);

			$features = ($response === NULL) ? NULL : self::decode($response);

			if($features === NULL) {

				if($layer === MapSetting::LANDSCAPE_LAYER_TREES and self::isUnknownLayer($response)) {
					continue;
				}

				return NULL;

			}

			$layers[$layer] = $features;

		}

		return $layers;

	}

	/* Les objets d'une réponse, ou NULL si elle n'est pas une collection GeoJSON entière */
	private static function decode(string $response): ?array {

		$json = json_decode($response, TRUE, MapSetting::LANDSCAPE_DEPTH);

		if(
			is_array($json) === FALSE or
			($json['type'] ?? NULL) !== 'FeatureCollection' or
			is_array($json['features'] ?? NULL) === FALSE or
			array_is_list($json['features']) === FALSE or
			count($json['features']) >= MapSetting::LANDSCAPE_COUNT
		) {
			return NULL;
		}

		return $json['features'];

	}

	/**
	 * Les objets réduits d'une tuile, chacun `[sorte, taille en décimètres, positions]`, positions à plat (est, nord, est, nord…) en
	 * dix-millièmes de la tuile, et pour un bâtiment ce que `getBuilding()` en sait. Un objet dont la sorte n'est pas dans les tables, ou
	 * dont la géométrie n'est pas celle attendue de sa couche, ne passe pas.
	 */
	public static function reduce(int $x, int $y, array $layers): array {

		$west = $x / MapSetting::LANDSCAPE_DIVISIONS_LNG;
		$south = $y / MapSetting::LANDSCAPE_DIVISIONS_LAT;

		// Les mètres de la tuile, pris à son milieu : un kilomètre de côté ne courbe rien qui se voie
		$kx = 111320 * cos(deg2rad(($y + .5) / MapSetting::LANDSCAPE_DIVISIONS_LAT));
		$ky = 110540;
		$width = $kx / MapSetting::LANDSCAPE_DIVISIONS_LNG;
		$height = $ky / MapSetting::LANDSCAPE_DIVISIONS_LAT;

		$local = fn(array $point): array => [((float)$point[0] - $west) * $kx, ((float)$point[1] - $south) * $ky];

		$output = [];

		foreach($layers as $layer => $features) {

			foreach($features as $feature) {

				if(is_array($feature) === FALSE or is_array($feature['geometry'] ?? NULL) === FALSE or is_array($feature['properties'] ?? NULL) === FALSE) {
					continue;
				}

				[$kind, $size] = self::getKind($layer, $feature['properties']);

				if($kind === NULL) {
					continue;
				}

				$building = ($layer === 'BDTOPO_V3:batiment') ? self::getBuilding($feature['properties']) : [];

				$geometry = $feature['geometry'];
				$type = $geometry['type'] ?? NULL;
				$coordinates = $geometry['coordinates'] ?? NULL;

				if(is_array($coordinates) === FALSE) {
					continue;
				}

				$shapes = match($type) {
					'Polygon' => [[$coordinates[0] ?? []]],
					'MultiPolygon' => array_map(fn($polygon) => [is_array($polygon) ? ($polygon[0] ?? []) : []], $coordinates),
					'LineString' => [$coordinates],
					'MultiLineString' => $coordinates,
					'Point' => [[$coordinates]],
					default => [],
				};

				foreach($shapes as $shape) {

					$points = ($type === 'Polygon' or $type === 'MultiPolygon') ? $shape[0] : $shape;

					if(is_array($points) === FALSE or self::isPoints($points) === FALSE) {
						continue;
					}

					$points = array_map($local, $points);

					$parts = match($type) {
						'Polygon', 'MultiPolygon' => [self::clipPolygon($points, $width, $height)],
						'LineString', 'MultiLineString' => self::clipLine($points, $width, $height),
						'Point' => ($points[0][0] >= 0 and $points[0][0] <= $width and $points[0][1] >= 0 and $points[0][1] <= $height) ? [$points] : [],
					};

					foreach($parts as $part) {

						$closed = ($type === 'Polygon' or $type === 'MultiPolygon');

						// Un contour hors de la tuile en ressort vide
						if($closed and count($part) < 3) {
							continue;
						}

						if($closed) {
							$part = self::simplify([...$part, $part[0]]);
							array_pop($part);
						} else if(count($part) > 1) {
							$part = self::simplify($part);
						}

						if(($closed and count($part) < 3) or ($type !== 'Point' and $closed === FALSE and count($part) < 2)) {
							continue;
						}

						$positions = [];

						foreach($part as [$east, $north]) {
							$positions[] = self::bound((int)round($east / $width * MapSetting::LANDSCAPE_SCALE), MapSetting::LANDSCAPE_SCALE);
							$positions[] = self::bound((int)round($north / $height * MapSetting::LANDSCAPE_SCALE), MapSetting::LANDSCAPE_SCALE);
						}

						$output[] = [$kind, $size, $positions, ...$building];

					}

				}

			}

		}

		return $output;

	}

	/**
	 * La sorte d'un objet et sa taille en décimètres (hauteur d'un bâtiment, largeur d'une route, d'un cours d'eau ou d'un arbre, 0
	 * sans mesure), ou une sorte NULL pour un objet que la scène ne montre pas.
	 *
	 * @return array{0: ?string, 1: int}
	 */
	private static function getKind(string $layer, array $properties): array {

		$text = fn(string $name): ?string => is_string($properties[$name] ?? NULL) ? $properties[$name] : NULL;
		// Bornée avant de devenir un entier, qu'un nombre de l'IGN hors des entiers ne peut donc pas dépasser
		$size = fn(string $name): int => is_numeric($properties[$name] ?? NULL) ? (int)round(max(0.0, min((float)$properties[$name], (float)MapSetting::LANDSCAPE_HEIGHT_MAX)) * 10) : 0;

		return match($layer) {
			'RPG.LATEST:parcelles_graphiques' => [self::RPG_GROUPS[$text('code_group') ?? ''] ?? 'prairie', 0],
			'BDTOPO_V3:zone_de_vegetation' => [self::VEGETATION_NATURES[$text('nature') ?? ''] ?? NULL, 0],
			'BDTOPO_V3:haie' => ['haie', $size('hauteur')],
			'BDTOPO_V3:troncon_hydrographique' => self::getWater($properties),
			'BDTOPO_V3:plan_d_eau' => ['eau', 0],
			'BDTOPO_V3:batiment' => ($text('etat_de_l_objet') === 'En service') ? [self::BUILDING_NATURES[$text('nature') ?? ''] ?? 'maison', $size('hauteur')] : [NULL, 0],
			'BDTOPO_V3:troncon_de_route' => (($properties['fictif'] ?? FALSE) === TRUE) ? [NULL, 0] : [self::ROAD_NATURES[$text('nature') ?? ''] ?? NULL, $size('largeur_de_chaussee')],
			MapSetting::LANDSCAPE_LAYER_TREES => ($text('type') === 'Arbre') ? ['arbre', $size('largeur')] : [NULL, 0],
			default => [NULL, 0],
		};

	}

	/**
	 * Ce que l'IGN sait d'un bâtiment en plus de sa sorte et de ses murs, en un seul élément `[usage, hauteur du toit en décimètres, de
	 * la gouttière au faitage, couverture, étages]`. Une valeur absente, ou que les tables ne connaissent pas, vaut NULL ou 0 ; un
	 * bâtiment dont rien n'est connu n'en porte pas.
	 *
	 * @return array{0?: array{0: ?string, 1: int, 2: ?string, 3: int}}
	 */
	private static function getBuilding(array $properties): array {

		$text = fn(string $name): string => is_string($properties[$name] ?? NULL) ? $properties[$name] : '';
		// Un nombre sans borne passerait les entiers, et la différence de deux infinis n'est pas un nombre
		$number = fn(string $name): ?float => (is_numeric($properties[$name] ?? NULL) and is_finite((float)$properties[$name])) ? (float)$properties[$name] : NULL;

		$gutter = $number('altitude_minimale_toit');
		$ridge = $number('altitude_maximale_toit');

		$building = [
			self::BUILDING_USAGES[$text('usage_1')] ?? NULL,
			($gutter !== NULL and $ridge !== NULL) ? (int)round(max(0.0, min($ridge - $gutter, (float)MapSetting::LANDSCAPE_HEIGHT_MAX)) * 10) : 0,
			// Deux chiffres pour deux matériaux, le principal d'abord, zéro quand il n'est pas dit
			self::BUILDING_COVERS[ltrim($text('materiaux_de_la_toiture'), '0')[0] ?? ''] ?? NULL,
			(int)max(0.0, min($number('nombre_d_etages') ?? 0.0, (float)self::BUILDING_FLOORS_MAX)),
		];

		return ($building === [NULL, 0, NULL, 0]) ? [] : [$building];

	}

	/**
	 * Un tronçon hydrographique. Ni tronçon fictif, qui prolonge un cours d'eau à travers un plan d'eau, ni tronçon sous le sol ; un
	 * fossé ou un canal à part d'une rivière, qui ne se dessine pas comme elle ; la largeur de sa classe.
	 *
	 * @return array{0: ?string, 1: int}
	 */
	private static function getWater(array $properties): array {

		$position = $properties['position_par_rapport_au_sol'] ?? NULL;

		if(($properties['fictif'] ?? FALSE) === TRUE or (is_numeric($position) and (int)$position < 0)) {
			return [NULL, 0];
		}

		$class = is_string($properties['classe_de_largeur'] ?? NULL) ? $properties['classe_de_largeur'] : '';
		$width = self::WATER_WIDTHS[$class] ?? 0;

		if(($properties['fosse'] ?? FALSE) === TRUE or ($properties['nature'] ?? NULL) === 'Canal') {
			return ['fosse', $width];
		}

		return [(($properties['persistance'] ?? NULL) === 'Permanent') ? 'riviere' : 'ruisseau', $width];

	}

	/**
	 * Si la réponse est le rapport d'exception du WFS (OWS 1.1) qui refuse le nom de la couche demandée, espace de noms ou type :
	 * la couche n'existe pas ou plus, et la redemander ne changera rien. Toute autre réponse fautive reste un échec passager.
	 */
	private static function isUnknownLayer(?string $response): bool {

		return (
			$response !== NULL and
			preg_match('/exceptionCode="InvalidParameterValue"\s+locator="(namespace|typeName)"/', $response) === 1
		);

	}

	/* Une liste de positions [longitude, latitude] en degrés, dans leurs bornes : au-delà, la mise à l'échelle dépasserait les entiers */
	private static function isPoints(array $points): bool {

		if($points === [] or array_is_list($points) === FALSE) {
			return FALSE;
		}

		foreach($points as $point) {
			if(is_array($point) === FALSE or is_numeric($point[0] ?? NULL) === FALSE or is_numeric($point[1] ?? NULL) === FALSE or abs((float)$point[0]) > 180 or abs((float)$point[1]) > 90) {
				return FALSE;
			}
		}

		return TRUE;

	}

	/* Un contour coupé au rectangle de la tuile, par ses quatre bords tour à tour (Sutherland-Hodgman) */
	private static function clipPolygon(array $points, float $width, float $height): array {

		$edges = [
			[0, 0.0, TRUE], [0, $width, FALSE],
			[1, 0.0, TRUE], [1, $height, FALSE],
		];

		foreach($edges as [$axis, $limit, $above]) {

			$inside = fn(array $p): bool => $above ? ($p[$axis] >= $limit) : ($p[$axis] <= $limit);
			$cross = function(array $a, array $b) use($axis, $limit): array {
				$t = ($limit - $a[$axis]) / ($b[$axis] - $a[$axis]);
				$point = [$a[0] + $t * ($b[0] - $a[0]), $a[1] + $t * ($b[1] - $a[1])];
				$point[$axis] = $limit;
				return $point;
			};

			$output = [];
			$count = count($points);

			for($i = 0; $i < $count; $i++) {

				$a = $points[($i + $count - 1) % $count];
				$b = $points[$i];

				if($inside($b)) {
					if($inside($a) === FALSE) {
						$output[] = $cross($a, $b);
					}
					$output[] = $b;
				} else if($inside($a)) {
					$output[] = $cross($a, $b);
				}

			}

			$points = $output;

			if($points === []) {
				return [];
			}

		}

		return $points;

	}

	/* Les morceaux d'un tracé qui passent dans la tuile, chaque segment coupé à ses bords (Liang-Barsky) */
	private static function clipLine(array $points, float $width, float $height): array {

		$parts = [];
		$current = [];

		for($i = 1, $count = count($points); $i < $count; $i++) {

			[$ax, $ay] = $points[$i - 1];
			[$bx, $by] = $points[$i];
			$dx = $bx - $ax;
			$dy = $by - $ay;
			$enter = 0.0;
			$leave = 1.0;
			$visible = TRUE;

			foreach([[-$dx, $ax], [$dx, $width - $ax], [-$dy, $ay], [$dy, $height - $ay]] as [$p, $q]) {

				if($p == 0) {
					if($q < 0) {
						$visible = FALSE;
					}
					continue;
				}

				$t = $q / $p;

				if($p < 0) {
					$enter = max($enter, $t);
				} else {
					$leave = min($leave, $t);
				}

			}

			if($visible === FALSE or $enter > $leave) {
				if($current !== []) {
					$parts[] = $current;
					$current = [];
				}
				continue;
			}

			$from = [$ax + $enter * $dx, $ay + $enter * $dy];
			$to = [$ax + $leave * $dx, $ay + $leave * $dy];

			if($current === [] or $enter > 0) {
				if($current !== []) {
					$parts[] = $current;
				}
				$current = [$from];
			}

			$current[] = $to;

			if($leave < 1) {
				$parts[] = $current;
				$current = [];
			}

		}

		if($current !== []) {
			$parts[] = $current;
		}

		return $parts;

	}

	/* Un tracé simplifié à LANDSCAPE_SIMPLIFY mètres (Douglas-Peucker), par tronçons de LANDSCAPE_SIMPLIFY_POINTS points dont les
	   bouts restent ; un tronçon fermé, dont les deux bouts se confondent, se mesure au premier point. Les segments à couper se
	   notent par leurs indices : un tracé hostile, qui cède un point à la fois, se recopierait sinon à chaque coupe */
	private static function simplify(array $points): array {

		$last = count($points) - 1;
		$kept = [$last => TRUE];
		$segments = [];

		for($first = 0; $first < $last; $first += MapSetting::LANDSCAPE_SIMPLIFY_POINTS) {
			$kept[$first] = TRUE;
			$segments[] = [$first, min($first + MapSetting::LANDSCAPE_SIMPLIFY_POINTS, $last)];
		}

		while($segments !== []) {

			[$first, $end] = array_pop($segments);

			[$ax, $ay] = $points[$first];
			[$bx, $by] = $points[$end];
			$dx = $bx - $ax;
			$dy = $by - $ay;
			$length = hypot($dx, $dy);

			$farthest = $first;
			$distanceMax = 0.0;

			for($i = $first + 1; $i < $end; $i++) {

				$distance = ($length > 0) ?
					abs($dy * ($points[$i][0] - $ax) - $dx * ($points[$i][1] - $ay)) / $length :
					hypot($points[$i][0] - $ax, $points[$i][1] - $ay);

				if($distance > $distanceMax) {
					$farthest = $i;
					$distanceMax = $distance;
				}

			}

			if($distanceMax > MapSetting::LANDSCAPE_SIMPLIFY) {
				$kept[$farthest] = TRUE;
				$segments[] = [$first, $farthest];
				$segments[] = [$farthest, $end];
			}

		}

		return array_values(array_intersect_key($points, $kept));

	}

	private static function bound(int $value, int $max): int {
		return max(0, min($max, $value));
	}

	private static function encode(array $features): string {
		return gzencode(json_encode($features, JSON_THROW_ON_ERROR), 9);
	}

	/**
	 * Si la structure a au moins une tuile lue : sans elle, la scène ne propose pas le paysage et ne le demande jamais.
	 */
	public static function hasTiles(\structure\Structure $eStructure): bool {

		return Landscape::model()
			->whereStructure($eStructure)
			->whereFeatures('!=', NULL)
			->exists();

	}

	/**
	 * Ce que la scène reçoit du paysage, ou NULL sans tuile lue : la maille et les objets réduits de chaque tuile.
	 */
	public static function getForScene(\structure\Structure $eStructure): ?array {

		$cLandscape = Landscape::model()
			->select(['tileX', 'tileY', 'features'])
			->whereStructure($eStructure)
			->whereFeatures('!=', NULL)
			->getCollection();

		if($cLandscape->empty()) {
			return NULL;
		}

		$tiles = [];

		foreach($cLandscape as $eLandscape) {
			$tiles[] = [
				'x' => $eLandscape['tileX'],
				'y' => $eLandscape['tileY'],
				'features' => json_decode(gzdecode($eLandscape['features']), TRUE, MapSetting::LANDSCAPE_DEPTH, JSON_THROW_ON_ERROR),
			];
		}

		return [
			'divisions' => ['lat' => MapSetting::LANDSCAPE_DIVISIONS_LAT, 'lng' => MapSetting::LANDSCAPE_DIVISIONS_LNG],
			'scale' => MapSetting::LANDSCAPE_SCALE,
			'tiles' => $tiles,
		];

	}

	/* Les contours des zones tracées, toutes saisons comprises : une zone d'une autre saison se montre aussi dans la scène */
	private static function getZones(\structure\Structure $eStructure): array {

		return Zone::model()
			->whereStructure($eStructure)
			->whereCoordinates('!=', NULL)
			->getColumn('coordinates');

	}

	/**
	 * L'appel au service par `MapSetting::$landscapeTransport`, comme `ReliefLib::call()` : ni redirection ni Referer, https seul, et
	 * un transfert qui passe LANDSCAPE_RESPONSE_MAX octets s'interrompt et vaut un échec.
	 */
	public static function call(string $url, array $arguments): ?string {

		$curl = new \util\CurlLib();

		try {

			$response = $curl->exec($url, $arguments, options: [
				CURLOPT_TIMEOUT => MapSetting::LANDSCAPE_TIMEOUT,
				CURLOPT_CONNECTTIMEOUT => MapSetting::LANDSCAPE_TIMEOUT,
				CURLOPT_FOLLOWLOCATION => FALSE,
				CURLOPT_PROTOCOLS_STR => 'https',
				CURLOPT_REFERER => '',
				CURLOPT_HTTPHEADER => ['Referer:'],
				CURLOPT_NOPROGRESS => FALSE,
				CURLOPT_XFERINFOFUNCTION => fn($curl, int $downloadTotal, int $downloaded): int => ($downloaded > MapSetting::LANDSCAPE_RESPONSE_MAX) ? 1 : 0,
			]);

		} catch(\Exception) {
			return NULL;
		}

		// Un 400 porte le rapport d'exception du WFS, qui seul dit qu'une couche n'existe pas ou plus (`isUnknownLayer()`)
		if(in_array($curl->getLastInfos()['httpCode'], [200, 400], TRUE) === FALSE or is_string($response) === FALSE) {
			return NULL;
		}

		return $response;

	}

	/* Les indices de tuiles d'une emprise sur un axe, LANDSCAPE_TILES_MAX au plus autour de leur milieu */
	private static function clip(int $first, int $last): array {

		if($last - $first < MapSetting::LANDSCAPE_TILES_MAX) {
			return [$first, $last];
		}

		$first = intdiv($first + $last, 2) - intdiv(MapSetting::LANDSCAPE_TILES_MAX, 2);

		return [$first, $first + MapSetting::LANDSCAPE_TILES_MAX - 1];

	}

	/* La distance en mètres d'un point à une emprise [ouest, sud, est, nord], nulle dedans */
	private static function getDistanceToBox(array $point, array $box): float {

		[$lng, $lat] = $point;
		[$west, $south, $east, $north] = $box;

		return MapLib::getDistance($point, [max($west, min($east, $lng)), max($south, min($north, $lat))]);

	}

}
?>

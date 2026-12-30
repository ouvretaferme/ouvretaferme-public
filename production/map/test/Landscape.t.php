<?php
namespace map;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le paysage autour du plan 3D (`LandscapeLib`) : les tuiles qu'une structure demande, leur lecture couche par couche au service
 * de l'IGN, l'échec daté qui attend la nuit suivante, la tuile hors du territoire qui attend 90 jours, la tuile lue qui se relit au
 * bout d'un an, la réduction des objets, et ce que la scène reçoit, du membre qui a accès à la production comme du visiteur de la
 * page publique.
 * Le service n'est jamais appelé : `MapSetting::$landscapeTransport` rend ici des collections GeoJSON écrites à la main, couche par
 * couche.
 *
 * Les zones se posent sur la structure `FixtureLib::F1`, qui n'en a aucune, dans la transaction de chaque méthode.
 *
 * Lancement : dev/test package=map file=Landscape
 */
class LandscapeTest extends \dev\ApiTest {

	use \structure\PageReplayFixture;

	/*
	 * Un carré d'environ 78 m sur 111 m près de Clermont-Ferrand, dans la tuile 241/5061 : à 200 m environ de la tuile 242 à l'est,
	 * à 490 m de la tuile 5060 au sud et à 400 m de la tuile 5062 au nord, et à 720 m de la tuile 240 à l'ouest
	 */
	const array SQUARE = [[3.099, 45.599], [3.1, 45.599], [3.1, 45.6], [3.099, 45.6], [3.099, 45.599]];

	// Le rapport d'exception que le WFS de l'IGN rend, en HTTP 400, à une couche d'un millésime qu'il ne publie pas (relevé le 21/12)
	const string UNKNOWN_NAMESPACE = '<?xml version="1.0" encoding="UTF-8"?><ows:ExceptionReport xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:ows="http://www.opengis.net/ows/1.1" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="2.0.0" xsi:schemaLocation="http://www.opengis.net/ows/1.1 https://data.geopf.fr/wfs/schemas/ows/1.1.0/owsAll.xsd">
  <ows:Exception exceptionCode="InvalidParameterValue" locator="namespace">
    <ows:ExceptionText>Unknown namespace [IGNF_RPG_SURFACES-NON-AGRICOLES_2019]</ows:ExceptionText>
  </ows:Exception>
</ows:ExceptionReport>';

	private \Closure $transport;
	private \Closure $scenePublicInitial;

	// Les couches demandées au faux service, une par appel
	private array $calls = [];

	protected function getTransactionModel(): \ModuleModel {
		return new LandscapeModel();
	}

	public function setUp(): void {

		parent::setUp();

		\user\ConnectionLib::setOnline($this->getAdmin());

		$this->transport = MapSetting::$landscapeTransport;
		$this->scenePublicInitial = MapSetting::$scenePublicEnabled;
		$this->calls = [];

		$this->answer(fn(string $layer, array $box) => ($layer === 'BDTOPO_V3:batiment') ? [$this->building($box)] : []);

	}

	public function tearDown(): void {

		MapSetting::$landscapeTransport = $this->transport;
		MapSetting::$scenePublicEnabled = $this->scenePublicInitial;

		parent::tearDown();

	}

	public function testTheTilesCoverTheZoneAndItsReach(): void {

		$this->createZone(self::SQUARE);

		$tiles = LandscapeLib::getTiles($this->eStructure);

		$this->assertEquals('241/5061', $tiles[0][0].'/'.$tiles[0][1], 'la tuile de la zone d\'abord');
		$this->assertEquals(
			['241/5060', '241/5061', '241/5062', '242/5060', '242/5061', '242/5062'],
			$this->sorted(array_map(fn(array $tile) => $tile[0].'/'.$tile[1], $tiles)),
			'les tuiles à moins de 500 m de la zone, et pas celle de l\'ouest à 720 m'
		);

	}

	public function testSynchronizeReadsEachLayerOfEachTileOnce(): void {

		$this->createZone(self::SQUARE);

		$tiles = count(LandscapeLib::getTiles($this->eStructure));
		$layers = count(MapSetting::LANDSCAPE_LAYERS);

		$this->assertEquals($tiles * $layers, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'un appel par couche et par tuile');
		$this->assertEquals($tiles * $layers, count($this->calls), 'autant d\'appels reçus');
		$this->assertEquals($layers, count(array_unique(array_column($this->calls, 0))), 'chaque couche demandée');
		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereFeatures('!=', NULL)->count(), 'chaque tuile a ses objets');

		$this->assertEquals(0, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'une tuile lue ne se relit pas');

	}

	public function testSynchronizeReadsOnlyWholeTilesWithinItsCalls(): void {

		$this->createZone(self::SQUARE);

		$layers = count(MapSetting::LANDSCAPE_LAYERS);

		$this->assertEquals(2 * $layers, LandscapeLib::synchronize($this->eStructure, 2 * $layers + 3), 'deux tuiles entières, pas un morceau de la troisième');
		$this->assertEquals(2 * $layers, count($this->calls), 'aucun appel au-delà');
		$this->assertEquals(2, Landscape::model()->whereStructure($this->eStructure)->count(), 'deux tuiles écrites');

	}

	/** Une lecture qui lève au milieu d'une tuile compte aussi l'appel qui a levé : ils sont tous partis au service. */
	public function testAnInterruptedTileCountsItsCalls(): void {

		$this->createZone(self::SQUARE);

		$layers = count(MapSetting::LANDSCAPE_LAYERS);
		$answer = MapSetting::$landscapeTransport;

		MapSetting::$landscapeTransport = fn(string $url, array $arguments): ?string => (count($this->calls) === $layers + 4) ? throw new \Exception('zztest service coupé') : $answer($url, $arguments);

		$layersAbsent = [];
		$made = 0;
		$thrown = NULL;

		try {
			LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX, $layersAbsent, $made);
		} catch(\Exception $e) {
			$thrown = $e->getMessage();
		}

		$this->assertEquals('zztest service coupé', $thrown, 'la lecture lève');
		$this->assertEquals($layers + 5, $made, 'une tuile entière, quatre couches de la suivante et l\'appel qui a levé');

	}

	/**
	 * Le cron part à 02:45 : une tuile en échec cinq minutes plus tard se retente dès le début de la passe suivante, et pas avant.
	 */
	public function testALayerWithoutAnswerFailsTheWholeTileUntilTheNextNight(): void {

		$this->setClock('2037-06-15 02:50:00');

		$this->createZone(self::SQUARE);

		// Le bâti répond, les routes ne répondent pas
		$this->answer(fn(string $layer, array $box) => match($layer) {
			'BDTOPO_V3:batiment' => [$this->building($box)],
			'BDTOPO_V3:troncon_de_route' => NULL,
			default => [],
		});

		$tiles = count(LandscapeLib::getTiles($this->eStructure));

		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereFailedAt('2037-06-15 02:50:00')->whereFeatures(NULL)->count(), 'chaque tuile en échec, datée, sans les objets du bâti');
		$this->assertFalse(LandscapeLib::hasTiles($this->eStructure), 'aucun paysage à proposer');
		$this->assertEquals(NULL, LandscapeLib::getForScene($this->eStructure), 'ni à servir');

		$this->setClock('2037-06-15 22:00:00');
		$this->assertEquals(0, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'pas de nouvel essai le jour même');

		$this->setClock('2037-06-16 02:45:00');
		$this->answer(fn(string $layer, array $box) => ($layer === 'BDTOPO_V3:batiment') ? [$this->building($box)] : []);

		$this->assertEquals($tiles * count(MapSetting::LANDSCAPE_LAYERS), LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'un nouvel essai la nuit suivante');
		$this->assertEquals(0, Landscape::model()->whereStructure($this->eStructure)->whereFailedAt('!=', NULL)->count(), 'la date d\'échec s\'efface');
		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereFeatures('!=', NULL)->count(), 'chaque tuile a ses objets');

	}

	public function testATruncatedOrMalformedAnswerIsRefused(): void {

		$box = $this->box(241, 5061);

		$this->assertEquals(1, count(LandscapeLib::fetch(241, 5061)['BDTOPO_V3:batiment']), 'une réponse entière');

		// Le service coupe à COUNT objets : une réponse qui les atteint en a peut-être laissé
		$this->answer(fn(string $layer, array $box) => ($layer === 'BDTOPO_V3:batiment') ? array_fill(0, MapSetting::LANDSCAPE_COUNT, $this->building($box)) : []);
		$this->assertEquals(NULL, LandscapeLib::fetch(241, 5061), 'une réponse tronquée');

		$this->answer(fn(string $layer, array $box) => ($layer === 'BDTOPO_V3:batiment') ? array_fill(0, MapSetting::LANDSCAPE_COUNT - 1, $this->building($box)) : []);
		$this->assertEquals(MapSetting::LANDSCAPE_COUNT - 1, count(LandscapeLib::fetch(241, 5061)['BDTOPO_V3:batiment']), 'un objet de moins passe');

		MapSetting::$landscapeTransport = fn(string $url, array $arguments): ?string => '<html>Service indisponible</html>';
		$this->assertEquals(NULL, LandscapeLib::fetch(241, 5061), 'une page d\'erreur');

		MapSetting::$landscapeTransport = fn(string $url, array $arguments): ?string => '{"type": "FeatureCollection", "features": [';
		$this->assertEquals(NULL, LandscapeLib::fetch(241, 5061), 'une collection coupée en route');

		MapSetting::$landscapeTransport = fn(string $url, array $arguments): ?string => json_encode(['type' => 'Feature', 'features' => [$this->building($box)]]);
		$this->assertEquals(NULL, LandscapeLib::fetch(241, 5061), 'autre chose qu\'une collection');

	}

	public function testAnEmptyTileWaitsNinetyDays(): void {

		$this->setClock('2037-06-15 10:00:00');

		$this->createZone(self::SQUARE);
		$this->answer(fn(string $layer, array $box) => []);

		$tiles = count(LandscapeLib::getTiles($this->eStructure));

		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereUncoveredAt('2037-06-15 10:00:00')->whereFailedAt(NULL)->whereFeatures(NULL)->count(), 'chaque tuile hors du territoire, datée, sans échec');

		$this->setClock('2037-09-12 10:00:00');
		$this->assertEquals(0, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'pas de nouvel essai avant 90 jours');

		$this->setClock('2037-09-13 10:01:00');
		$this->assertEquals($tiles * count(MapSetting::LANDSCAPE_LAYERS), LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'un nouvel essai après 90 jours');

	}

	/**
	 * Le registre parcellaire change de cultures chaque année : une tuile lue se relit un an après sa lecture. Tant que la relecture
	 * échoue, la scène garde les objets de la lecture précédente ; une relecture entière les remplace et repart pour un an.
	 */
	public function testAReadTileIsReadAgainAfterAYear(): void {

		// Le 29 février 2036 précède la première lecture : un an fait 365 jours jusqu'à la relecture
		$this->setClock('2036-03-01 10:00:00');

		$this->createZone(self::SQUARE);

		$tiles = count(LandscapeLib::getTiles($this->eStructure));
		$layers = count(MapSetting::LANDSCAPE_LAYERS);

		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereCreatedAt('2036-03-01 10:00:00')->whereFeatures('!=', NULL)->count(), 'chaque tuile lue, datée de sa lecture');

		$this->setClock('2037-03-01 09:59:00');
		$this->assertEquals(0, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'pas de relecture avant un an');

		// Un an après, les routes ne répondent pas : la relecture échoue
		$this->setClock('2037-03-01 10:01:00');
		$this->answer(fn(string $layer, array $box) => match($layer) {
			'BDTOPO_V3:batiment' => [array_replace_recursive($this->building($box), ['properties' => ['hauteur' => 9]])],
			'BDTOPO_V3:troncon_de_route' => NULL,
			default => [],
		});

		$this->assertTrue(LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX) > 0, 'une relecture après un an');
		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereFailedAt('2037-03-01 10:01:00')->whereCreatedAt('2036-03-01 10:00:00')->count(), 'chaque relecture en échec, la lecture précédente gardée');
		$this->assertEquals([60], array_unique(array_map(fn(array $tile) => $tile['features'][0][1], LandscapeLib::getForScene($this->eStructure)['tiles'])), 'la scène reçoit encore les bâtiments de 6 m');

		$this->setClock('2037-03-01 22:00:00');
		$this->assertEquals(0, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'pas de nouvel essai le jour même');

		$this->setClock('2037-03-02 10:02:00');
		$this->answer(fn(string $layer, array $box) => ($layer === 'BDTOPO_V3:batiment') ? [array_replace_recursive($this->building($box), ['properties' => ['hauteur' => 9]])] : []);

		$this->assertEquals($tiles * $layers, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'chaque tuile relue entière');
		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereCreatedAt('2037-03-02 10:02:00')->whereFailedAt(NULL)->count(), 'datée de sa relecture, sans échec');
		$this->assertEquals([90], array_unique(array_map(fn(array $tile) => $tile['features'][0][1], LandscapeLib::getForScene($this->eStructure)['tiles'])), 'la scène reçoit les bâtiments de 9 m');

		// Plus d'un an après la première lecture, moins d'un an après la relecture
		$this->setClock('2037-06-01 10:00:00');
		$this->assertEquals(0, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'le délai d\'un an repart de la relecture');

	}

	/**
	 * La couche des arbres isolés est publiée par millésime : quand le service ne la connait plus, la tuile s'écrit avec ses autres
	 * couches et sans arbres, au lieu d'échouer chaque jour, et la couche absente remonte une fois à la passe. Le même refus sur une
	 * autre couche, ou un autre refus sur celle-ci, reste un échec de la tuile.
	 */
	public function testAnUnknownDatedLayerLeavesTheTileWithoutItsTrees(): void {

		$this->createZone(self::SQUARE);

		$tiles = count(LandscapeLib::getTiles($this->eStructure));

		$this->answer(fn(string $layer, array $box) => match($layer) {
			'BDTOPO_V3:batiment' => [$this->building($box)],
			MapSetting::LANDSCAPE_LAYER_TREES => [$this->feature('Point', [($box[0] + $box[2]) / 2, ($box[1] + $box[3]) / 2], ['type' => 'Arbre', 'largeur' => 8])],
			default => [],
		});

		$answer = MapSetting::$landscapeTransport;
		$refuse = fn(string $layerRefused, string $response) => MapSetting::$landscapeTransport = fn(string $url, array $arguments): ?string => ($arguments['TYPENAMES'] === $layerRefused) ? $response : $answer($url, $arguments);

		$layers = LandscapeLib::fetch(241, 5061);
		$this->assertEquals(1, count($layers[MapSetting::LANDSCAPE_LAYER_TREES]), 'tant que le service la connait, la couche rend son arbre');

		$refuse('BDTOPO_V3:haie', self::UNKNOWN_NAMESPACE);
		$this->assertEquals(NULL, LandscapeLib::fetch(241, 5061), 'une autre couche inconnue fait échouer la tuile');

		$refuse(MapSetting::LANDSCAPE_LAYER_TREES, str_replace('InvalidParameterValue', 'OperationProcessingFailed', self::UNKNOWN_NAMESPACE));
		$this->assertEquals(NULL, LandscapeLib::fetch(241, 5061), 'un autre refus de la couche datée fait échouer la tuile');

		$refuse(MapSetting::LANDSCAPE_LAYER_TREES, self::UNKNOWN_NAMESPACE);
		$this->calls = [];
		$layersAbsent = [];

		$this->assertEquals($tiles * count(MapSetting::LANDSCAPE_LAYERS), LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX, $layersAbsent), 'chaque couche demandée une fois');
		$this->assertEquals([MapSetting::LANDSCAPE_LAYER_TREES => TRUE], $layersAbsent, 'la couche absente remonte une fois pour toutes les tuiles');
		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereFailedAt(NULL)->whereUncoveredAt(NULL)->whereFeatures('!=', NULL)->count(), 'chaque tuile écrite, sans échec');
		$this->assertEquals([[['maison', 60, [4000, 4000, 6000, 4000, 6000, 6000, 4000, 6000]]]], array_values(array_unique(array_column(LandscapeLib::getForScene($this->eStructure)['tiles'], 'features'), SORT_REGULAR)), 'chaque tuile garde son bâtiment, sans arbre');

	}

	/**
	 * Une relecture où toutes les couches répondent sans un objet dit un service qui a perdu la tuile, pas un territoire qui a
	 * disparu : la tuile garde les objets de sa lecture précédente et attend 90 jours, comme une tuile hors du territoire.
	 */
	public function testAnEmptyReadingKeepsThePreviousObjects(): void {

		$this->setClock('2036-03-01 10:00:00');

		$this->createZone(self::SQUARE);

		$tiles = count(LandscapeLib::getTiles($this->eStructure));

		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		$this->setClock('2037-03-01 10:01:00');
		$this->answer(fn(string $layer, array $box) => []);

		$this->assertEquals($tiles * count(MapSetting::LANDSCAPE_LAYERS), LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'chaque tuile relue');
		$this->assertEquals($tiles, Landscape::model()->whereStructure($this->eStructure)->whereUncoveredAt('2037-03-01 10:01:00')->whereCreatedAt('2036-03-01 10:00:00')->whereFeatures('!=', NULL)->count(), 'chaque relecture vide datée, la lecture précédente gardée');
		$this->assertEquals([[['maison', 60, [4000, 4000, 6000, 4000, 6000, 6000, 4000, 6000]]]], array_values(array_unique(array_column(LandscapeLib::getForScene($this->eStructure)['tiles'], 'features'), SORT_REGULAR)), 'la scène reçoit encore le bâtiment de chaque tuile');

		$this->setClock('2037-03-02 10:02:00');
		$this->assertEquals(0, LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX), 'pas de relecture chaque nuit');

	}

	/**
	 * Une position hors des degrés de la Terre, ou une taille hors des nombres entiers, ne dépasse pas la mise à l'échelle : l'objet
	 * sans position valable s'écarte, la taille s'arrête au plafond.
	 */
	public function testANumberOutOfBoundsIsSetAside(): void {

		[$west, $south, $east, $north] = $this->box(241, 5061);
		$lng = fn(float $part): float => $west + ($east - $west) * $part;
		$lat = fn(float $part): float => $south + ($north - $south) * $part;

		$building = fn(array $corner, mixed $height): array => $this->feature('Polygon', [[[$lng(.4), $lat(.4)], $corner, [$lng(.6), $lat(.6)], [$lng(.4), $lat(.6)], [$lng(.4), $lat(.4)]]], ['nature' => 'Indifférenciée', 'etat_de_l_objet' => 'En service', 'hauteur' => $height]);

		$features = LandscapeLib::reduce(241, 5061, [
			'BDTOPO_V3:batiment' => [
				$building([INF, $lat(.4)], 6),
				$building([1e305, $lat(.4)], 6),
				$building([$lng(.6), -91], 6),
				$building([$lng(.6), $lat(.4)], INF),
				$building([$lng(.6), $lat(.4)], 1e305),
			],
		]);

		$this->assertEquals([
			['maison', 1000, [4000, 4000, 6000, 4000, 6000, 6000, 4000, 6000]],
			['maison', 1000, [4000, 4000, 6000, 4000, 6000, 6000, 4000, 6000]],
		], $features, 'trois bâtiments sans position valable écartés, deux tailles au plafond de 100 m');

	}

	/** Une haie de 800 m en 4 501 points, plus que n'en porte un tronçon, droite à vingt centimètres près sauf une pointe de 5 m. */
	public function testALongTraceKeepsItsEndsAndItsShape(): void {

		[$west, $south, $east, $north] = $this->box(241, 5061);
		$at = fn(float $lng, float $lat): array => [$west + ($east - $west) * $lng, $south + ($north - $south) * $lat];

		$this->assertTrue(4501 > MapSetting::LANDSCAPE_SIMPLIFY_POINTS, 'le décor : la haie passe un tronçon');

		$hedge = array_map(fn(int $i): array => $at(.1 + .8 * $i / 4500, ($i === 3000) ? .505 : .5 + ($i % 2) * .0002), range(0, 4500));

		$features = LandscapeLib::reduce(241, 5061, ['BDTOPO_V3:haie' => [$this->feature('LineString', $hedge, ['hauteur' => 3])]]);

		$this->assertEquals(1, count($features), 'une seule haie, d\'un seul tenant');

		$positions = array_chunk($features[0][2], 2);

		$this->assertEquals([1000, 5000], array_first($positions), 'son premier bout');
		$this->assertEquals([9000, 5000], array_last($positions), 'son dernier bout');
		$this->assertTrue(in_array([6333, 5050], $positions, TRUE), 'sa pointe');
		$this->assertTrue(count($positions) < 20, 'et presque aucun des autres points, lu : '.count($positions));

	}

	/**
	 * Un bois dont le contour passe et repasse 8 000 fois par trois points : chaque coupe n'en détache qu'un. Une copie du reste à
	 * chaque coupe demandait 467 Mo, et quatre fois plus à chaque doublement.
	 */
	public function testAHostileTraceTakesLittleMemory(): void {

		[$west, $south, $east, $north] = $this->box(241, 5061);
		$at = fn(float $lng, float $lat): array => [$west + ($east - $west) * $lng, $south + ($north - $south) * $lat];
		$corners = [$at(.1, .1), $at(.9, .1), $at(.1, .9)];

		$layers = ['BDTOPO_V3:zone_de_vegetation' => [$this->feature('Polygon', [array_map(fn(int $i): array => $corners[$i % 3], range(0, 8000))], ['nature' => 'Bois'])]];

		memory_reset_peak_usage();
		$before = memory_get_usage();

		$features = LandscapeLib::reduce(241, 5061, $layers);

		$taken = intdiv(memory_get_peak_usage() - $before, 1024 * 1024);

		$this->assertEquals(1, count($features), 'le bois reste');
		$this->assertTrue($taken < 64, 'moins de 64 Mo, lu : '.$taken);

	}

	public function testTilesNoLongerWantedGoAway(): void {

		$eZone = $this->createZone(self::SQUARE);
		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		$this->assertTrue(Landscape::model()->whereStructure($this->eStructure)->count() > 0, 'des tuiles');

		ZoneLib::delete($eZone);
		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		$this->assertEquals(0, Landscape::model()->whereStructure($this->eStructure)->count(), 'plus aucune zone, plus aucune tuile');

	}

	public function testReduceKeepsTheKindTheSizeAndThePositions(): void {

		[$west, $south, $east, $north] = $this->box(241, 5061);
		$lng = fn(float $part): float => $west + ($east - $west) * $part;
		$lat = fn(float $part): float => $south + ($north - $south) * $part;

		$features = LandscapeLib::reduce(241, 5061, [
			'BDTOPO_V3:batiment' => [
				// Un hangar de 7,25 m dans le quart sud-ouest, et le même débordant de la tuile à l'ouest
				$this->feature('Polygon', [[[$lng(.1), $lat(.1)], [$lng(.3), $lat(.1)], [$lng(.3), $lat(.3)], [$lng(.1), $lat(.3)], [$lng(.1), $lat(.1)]]], ['nature' => 'Industriel, agricole ou commercial', 'etat_de_l_objet' => 'En service', 'hauteur' => 7.25]),
				$this->feature('Polygon', [[[$lng(-.1), $lat(.5)], [$lng(.2), $lat(.5)], [$lng(.2), $lat(.7)], [$lng(-.1), $lat(.7)], [$lng(-.1), $lat(.5)]]], ['nature' => 'Indifférenciée', 'etat_de_l_objet' => 'En service', 'hauteur' => 4]),
				// Une ruine, et un bâtiment tout entier hors de la tuile
				$this->feature('Polygon', [[[$lng(.5), $lat(.5)], [$lng(.6), $lat(.5)], [$lng(.6), $lat(.6)], [$lng(.5), $lat(.5)]]], ['nature' => 'Indifférenciée', 'etat_de_l_objet' => 'En ruine', 'hauteur' => 4]),
				$this->feature('Polygon', [[[$lng(1.2), $lat(.5)], [$lng(1.4), $lat(.5)], [$lng(1.4), $lat(.6)], [$lng(1.2), $lat(.5)]]], ['nature' => 'Indifférenciée', 'etat_de_l_objet' => 'En service', 'hauteur' => 4]),
			],
			'BDTOPO_V3:troncon_de_route' => [
				$this->feature('LineString', [[$lng(.5), $lat(-.5)], [$lng(.5), $lat(.5)]], ['nature' => 'Chemin', 'fictif' => FALSE]),
				$this->feature('LineString', [[$lng(.2), $lat(.2)], [$lng(.8), $lat(.8)]], ['nature' => 'Route à 1 chaussée', 'fictif' => TRUE]),
			],
			'BDTOPO_V3:zone_de_vegetation' => [
				$this->feature('Polygon', [[[$lng(.6), $lat(.6)], [$lng(.9), $lat(.6)], [$lng(.9), $lat(.9)], [$lng(.6), $lat(.6)]]], ['nature' => 'Forêt fermée de conifères']),
				$this->feature('Polygon', [[[$lng(.6), $lat(.1)], [$lng(.9), $lat(.1)], [$lng(.9), $lat(.4)], [$lng(.6), $lat(.1)]]], ['nature' => 'Bosquet inconnu']),
			],
			'RPG.LATEST:parcelles_graphiques' => [
				$this->feature('Polygon', [[[$lng(.1), $lat(.8)], [$lng(.3), $lat(.8)], [$lng(.3), $lat(.95)], [$lng(.1), $lat(.8)]]], ['code_group' => '2', 'code_cultu' => 'MIS']),
			],
		]);

		$this->assertEquals([
			['hangar', 73, [1000, 1000, 3000, 1000, 3000, 3000, 1000, 3000]],
			['maison', 40, [0, 5000, 2000, 5000, 2000, 7000, 0, 7000]],
			['chemin', 0, [5000, 0, 5000, 5000]],
			['conifere', 0, [6000, 6000, 9000, 6000, 9000, 9000]],
			['mais', 0, [1000, 8000, 3000, 8000, 3000, 9500]],
		], $features, 'la sorte, la taille en décimètres et les positions en dix-millièmes, coupées au bord ; ni ruine, ni objet hors de la tuile, ni tronçon fictif, ni nature hors des tables, ni code de culture');

	}

	/**
	 * Un bâtiment garde son usage, la hauteur de son toit, sa couverture et ses étages quand l'IGN les donne. Une valeur absente, inconnue
	 * ou démesurée n'arrête pas la lecture de la tuile, et un bâtiment dont rien n'est connu garde la forme des autres objets.
	 */
	public function testABuildingKeepsWhatTheIgnKnowsOfIt(): void {

		[$west, $south, $east, $north] = $this->box(241, 5061);
		$at = fn(float $lng, float $lat): array => [$west + ($east - $west) * $lng, $south + ($north - $south) * $lat];
		$square = [[$at(.1, .1), $at(.3, .1), $at(.3, .3), $at(.1, .3), $at(.1, .1)]];
		$known = fn(array $properties, string $type = 'Polygon'): array => LandscapeLib::reduce(241, 5061, [
			'BDTOPO_V3:batiment' => [$this->feature($type, $type === 'Polygon' ? $square : [$square], $properties + ['nature' => 'Indifférenciée', 'etat_de_l_objet' => 'En service', 'hauteur' => 6])],
		])[0];

		$building = ['usage_1' => 'Résidentiel', 'altitude_minimale_toit' => 412.3, 'altitude_maximale_toit' => 415.1, 'materiaux_de_la_toiture' => '10', 'nombre_d_etages' => 2];

		$this->assertEquals(['maison', 60, [1000, 1000, 3000, 1000, 3000, 3000, 1000, 3000], ['logement', 28, 'tuile', 2]], $known($building), 'l\'usage, le toit de la gouttière au faitage en décimètres, la couverture et les étages');
		$this->assertEquals(['logement', 28, 'tuile', 2], $known($building, 'MultiPolygon')[3], 'le même en plusieurs contours');

		foreach([
			'rien n\'est connu' => [],
			'chaque valeur est nulle' => ['usage_1' => NULL, 'altitude_minimale_toit' => NULL, 'altitude_maximale_toit' => NULL, 'materiaux_de_la_toiture' => NULL, 'nombre_d_etages' => NULL],
			'aucune n\'est dans les tables' => ['usage_1' => 'Indifférencié', 'altitude_minimale_toit' => 412.3, 'materiaux_de_la_toiture' => '90', 'nombre_d_etages' => 0],
			'aucune n\'a le bon type' => ['usage_1' => ['Agricole'], 'altitude_minimale_toit' => 'bas', 'altitude_maximale_toit' => 415.1, 'materiaux_de_la_toiture' => 10, 'nombre_d_etages' => 'deux'],
			'les altitudes sont infinies' => ['altitude_minimale_toit' => INF, 'altitude_maximale_toit' => INF, 'materiaux_de_la_toiture' => '', 'nombre_d_etages' => INF],
			'le faitage est sous la gouttière' => ['altitude_minimale_toit' => 415.1, 'altitude_maximale_toit' => 412.3, 'materiaux_de_la_toiture' => '00', 'nombre_d_etages' => -3],
		] as $case => $properties) {
			$this->assertEquals(3, count($known($properties)), 'trois éléments quand '.$case);
		}

		$cover = fn(string $code): ?string => $known(['usage_1' => 'Agricole', 'materiaux_de_la_toiture' => $code])[3][2];

		$this->assertEquals(['tuile', 'ardoise', 'zinc', 'tuile', 'ardoise', NULL, NULL, NULL], array_map($cover, ['10', '20', '30', '01', '21', '40', '94', 'zz']), 'le premier matériau dit, et lui seul');
		$this->assertEquals([NULL, 1000, NULL, 50], $known(['altitude_minimale_toit' => 0, 'altitude_maximale_toit' => 1e12, 'nombre_d_etages' => 1e12])[3], 'un nombre démesuré se borne');
		$this->assertEquals(['agricole', 'annexe', 'activite', 'activite', 'activite'], array_map(fn(string $usage): ?string => $known(['usage_1' => $usage])[3][0], ['Agricole', 'Annexe', 'Commercial et services', 'Industriel', 'Sportif']), 'chaque usage de la table');

		$hedge = $this->feature('LineString', [$at(.1, .5), $at(.5, .5)], $building + ['hauteur' => 3]);
		$this->assertEquals(3, count(LandscapeLib::reduce(241, 5061, ['BDTOPO_V3:haie' => [$hedge]])[0]), 'un objet d\'une autre couche n\'en porte pas');

	}

	public function testAHedgeIsAnAreaOrALineAccordingToItsLayer(): void {

		[$west, $south, $east, $north] = $this->box(241, 5061);
		$at = fn(float $lng, float $lat): array => [$west + ($east - $west) * $lng, $south + ($north - $south) * $lat];

		$features = LandscapeLib::reduce(241, 5061, [
			'BDTOPO_V3:zone_de_vegetation' => [$this->feature('Polygon', [[$at(.1, .1), $at(.5, .1), $at(.5, .2), $at(.1, .1)]], ['nature' => 'Haie'])],
			'BDTOPO_V3:haie' => [$this->feature('LineString', [$at(.1, .5), $at(.3, .6), $at(.5, .5)], ['hauteur' => 3])],
		]);

		$this->assertEquals([
			['bocage', 0, [1000, 1000, 5000, 1000, 5000, 2000]],
			['haie', 30, [1000, 5000, 3000, 6000, 5000, 5000]],
		], $features, 'la surface de haie se plante sur toute sa largeur, la ligne de haie le long de son tracé');

	}

	/**
	 * Un cours d'eau prend la largeur de sa classe ; un fossé ou un canal se distingue d'une rivière ; ni tronçon fictif ni tronçon
	 * sous le sol.
	 */
	public function testAWatercourseKeepsItsWidthAndItsNature(): void {

		[$west, $south, $east, $north] = $this->box(241, 5061);
		$lng = fn(float $part): float => $west + ($east - $west) * $part;
		$lat = fn(float $part): float => $south + ($north - $south) * $part;

		$water = fn(float $at, array $properties): array => $this->feature('LineString', [[$lng($at), $lat(.1)], [$lng($at), $lat(.9)]], $properties + ['fictif' => FALSE, 'fosse' => FALSE, 'nature' => 'Ecoulement naturel', 'persistance' => 'Permanent', 'position_par_rapport_au_sol' => '0', 'classe_de_largeur' => 'Entre 0 et 5 m']);

		$features = LandscapeLib::reduce(241, 5061, [
			'BDTOPO_V3:troncon_hydrographique' => [
				$water(.1, []),
				$water(.2, ['persistance' => 'Intermittent', 'classe_de_largeur' => 'Entre 15 et 50 m']),
				$water(.3, ['fosse' => TRUE]),
				$water(.4, ['nature' => 'Canal', 'classe_de_largeur' => 'Entre 5 et 15 m']),
				$water(.5, ['fictif' => TRUE]),
				$water(.6, ['position_par_rapport_au_sol' => '-1']),
				$water(.7, ['classe_de_largeur' => 'Sans objet']),
			],
		]);

		$this->assertEquals([
			['riviere', 25, [1000, 1000, 1000, 9000]],
			['ruisseau', 325, [2000, 1000, 2000, 9000]],
			['fosse', 25, [3000, 1000, 3000, 9000]],
			['fosse', 100, [4000, 1000, 4000, 9000]],
			['riviere', 0, [7000, 1000, 7000, 9000]],
		], $features, 'la largeur de la classe en décimètres, un fossé et un canal à part, ni tronçon fictif ni tronçon souterrain, aucune largeur hors des classes');

	}

	public function testTheSceneReceivesTheTilesRead(): void {

		$this->createZone(self::SQUARE);

		$this->assertFalse(LandscapeLib::hasTiles($this->eStructure), 'aucune tuile, aucun paysage');
		$this->assertEquals(NULL, LandscapeLib::getForScene($this->eStructure), 'rien à servir');

		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		$landscape = LandscapeLib::getForScene($this->eStructure);

		$this->assertTrue(LandscapeLib::hasTiles($this->eStructure), 'un paysage à proposer');
		$this->assertEquals(['lat' => 111, 'lng' => 78], $landscape['divisions'], 'la maille');
		$this->assertEquals(10000, $landscape['scale'], 'l\'échelle des positions');
		$this->assertEquals(6, count($landscape['tiles']), 'chaque tuile lue');

		foreach($landscape['tiles'] as $tile) {
			$this->assertEquals([['maison', 60, [4000, 4000, 6000, 4000, 6000, 6000, 4000, 6000]]], $tile['features'], 'le bâtiment du milieu de la tuile '.$tile['x'].'/'.$tile['y']);
		}

	}

	public function testThePublicPageServesTheLandscapeUnderItsTokenOnly(): void {

		$this->createZone(self::SQUARE);
		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		MapSetting::$scenePublicEnabled = fn(\structure\Structure $eStructure): bool => TRUE;

		$eConfiguration = Configuration::model()
			->select(Configuration::getSelection())
			->whereStructure($this->eStructure)
			->get();

		$this->assertTrue($eConfiguration->notEmpty(), 'la configuration de la structure du décor');

		ConfigurationLib::openScene($eConfiguration);
		$token = $eConfiguration['sceneToken'];

		$action = $this->visit($this->eStructure, $token);

		$this->assertTrue($action instanceof \JsonAction, 'le paysage sous le jeton de la page');
		$this->assertEquals(6, count($this->json($action)['landscape']['tiles']), 'avec ses tuiles');

		$eStructureOther = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(\structure\FixtureLib::F2)
			->get();

		foreach([
			'un jeton faux' => [$this->eStructure, str_repeat('0', 30)],
			'le jeton sous une autre structure' => [$eStructureOther, $token],
		] as $label => [$eStructure, $tokenVisited]) {
			$this->assertEquals(':closed', $this->closed($this->visit($eStructure, $tokenVisited)), $label.' rend l\'écran fermé');
		}

		ConfigurationLib::closeScene($eConfiguration);

		$this->assertEquals(':closed', $this->closed($this->visit($this->eStructure, $token)), 'la page refermée rend l\'écran fermé');

	}

	/**
	 * La route membre ouvre le paysage à qui ouvre le plan 3D de la structure, et à personne d'autre : l'administrateur ; pas le
	 * comptable, qui lit la structure sans accès à la production ; l'administrateur de la structure F2, qui observe la production de
	 * F1 par la communauté que le décor leur fait partager, comme sur le plan 3D ; pas un visiteur sans compte.
	 */
	public function testTheMemberRouteFollowsThePlanRights(): void {

		$this->createZone(self::SQUARE);
		LandscapeLib::synchronize($this->eStructure, MapSetting::LANDSCAPE_CALLS_MAX);

		$id = (string)$this->eStructure['id'];

		$action = $this->execute(\user\UserLib::getByEmail('decor.f1.admin@example.org'), 'map/scene:landscape', ['id' => $id]);

		$this->assertTrue($action instanceof \JsonAction, 'l\'administrateur de la structure reçoit le paysage');
		$this->assertEquals(6, count($this->json($action)['landscape']['tiles']), 'avec ses tuiles');

		$eUserAccountant = \user\UserLib::getByEmail('decor.f1.comptable@example.org');

		$this->assertTrue($eUserAccountant->notEmpty(), 'le comptable du décor');
		$this->assertEquals(\NotAllowedAction::class, $this->closed($this->execute($eUserAccountant, 'map/scene:landscape', ['id' => $id])), 'le comptable, qui lit la structure sans accès à la production, ne reçoit rien');

		$users = [
			'l\'administrateur' => \user\UserLib::getByEmail('decor.f1.admin@example.org'),
			'le comptable' => $eUserAccountant,
			'l\'administrateur de F2' => \user\UserLib::getByEmail('decor.f2.admin@example.org'),
			'un visiteur sans compte' => new \user\User(),
		];

		$this->assertEquals(4, count($users), 'quatre comptes comparés');

		foreach($users as $label => $eUser) {

			$plan = $this->execute($eUser, 'ferme/'.$id.'/plan-3d', []);
			$landscape = $this->execute($eUser, 'map/scene:landscape', ['id' => $id]);

			$this->assertEquals(
				($plan instanceof \ViewAction) ? 'ouvert' : $this->closed($plan),
				($landscape instanceof \JsonAction) ? 'ouvert' : $this->closed($landscape),
				$label.' : le paysage suit le plan 3D'
			);

		}

	}

	/**
	 * Le faux service : la collection d'une couche sur l'emprise demandée, ou NULL pour une couche qui ne répond pas.
	 */
	private function answer(\Closure $features): void {

		MapSetting::$landscapeTransport = function(string $url, array $arguments) use($features): ?string {

			[$south, $west, $north, $east] = array_map(floatval(...), array_slice(explode(',', $arguments['BBOX']), 0, 4));

			$this->calls[] = [$arguments['TYPENAMES'], $arguments['BBOX']];

			$layer = $features($arguments['TYPENAMES'], [$west, $south, $east, $north]);

			return ($layer === NULL) ? NULL : json_encode(['type' => 'FeatureCollection', 'features' => $layer]);

		};

	}

	/* Une maison de 6 m au milieu de l'emprise, d'un cinquième de son côté */
	private function building(array $box): array {

		[$west, $south, $east, $north] = $box;
		$lng = fn(float $part): float => $west + ($east - $west) * $part;
		$lat = fn(float $part): float => $south + ($north - $south) * $part;

		return $this->feature('Polygon', [[[$lng(.4), $lat(.4)], [$lng(.6), $lat(.4)], [$lng(.6), $lat(.6)], [$lng(.4), $lat(.6)], [$lng(.4), $lat(.4)]]], ['nature' => 'Indifférenciée', 'etat_de_l_objet' => 'En service', 'hauteur' => 6]);

	}

	private function feature(string $type, array $coordinates, array $properties): array {
		return ['type' => 'Feature', 'geometry' => ['type' => $type, 'coordinates' => $coordinates], 'properties' => $properties];
	}

	/* L'emprise [ouest, sud, est, nord] d'une tuile */
	private function box(int $x, int $y): array {
		return [$x / 78, $y / 111, ($x + 1) / 78, ($y + 1) / 111];
	}

	private function sorted(array $values): array {

		sort($values);

		return $values;

	}

	/* Le nom de la vue que rend un refus, ou la classe de l'action qui n'en est pas un */
	private function closed(\Action $action): string {

		if($action instanceof \ViewAction) {
			return new \ReflectionProperty(\ViewAction::class, 'path')->getValue($action) ?? 'scene';
		}

		return get_class($action);

	}

	private function json(\JsonAction $action): array {
		return new \ReflectionProperty(\JsonAction::class, 'data')->getValue($action);
	}

	private function createZone(array $coordinates): Zone {

		// Le décor du test : une parcelle tracée, que le formulaire du plan construit en traçant ; build() y vérifierait le contour
		// dessiné et la surface calculée, que le test pose lui-même pour connaitre exactement l'emprise
		$eZone = new Zone([
			'name' => 'Paysage',
			'structure' => $this->eStructure,
			'area' => 8000,
			'coordinates' => $coordinates,
			'seasonFirst' => NULL,
			'seasonLast' => NULL,
		]);

		ZoneLib::create($eZone);

		return $eZone;

	}

	/** La route publique du paysage, vue par un visiteur sans compte. */
	private function visit(\structure\Structure $eStructure, string $token): \Action {
		return $this->execute(new \user\User(), 'ferme/'.$eStructure['id'].'/3d/'.$token.'/paysage', []);
	}

	/** Une page jouée en GET ; une panne arrête le cas au lieu de se lire comme un refus. */
	private function execute(\user\User $eUser, string $request, array $input): \Action {
		return $this->replayPage($request, NULL, 'GET', $eUser, $input, rethrow: TRUE);
	}

}
?>

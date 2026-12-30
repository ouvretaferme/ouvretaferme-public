<?php
namespace map;

/**
 * Le décor par défaut du plan 3D (`static/js/sceneDecorDefault.js`), les pancartes (`MapSceneBoards`) et l'enseigne (`MapSceneSign`,
 * static/js/scene.js) : la scène s'ouvre sur le coin le plus vivant du jour, et l'enseigne se place face à lui. Le décor par défaut ne
 * suit que le parcellaire : il est le même à chaque semaine d'ouverture, pour le membre, pour le visiteur, qui ne reçoit aucun nom et
 * n'a donc pas de pancarte, et à toute taille d'écran. Rien n'en couvre une planche, une serre, un jardin ni une culture en aplat, ni
 * n'en cache une planche, et ce qui s'ajoute au parcellaire ne déplace que ce qu'il touche. Les pancartes et l'enseigne l'évitent, comme
 * un décor posé, à plat comme en pente, l'enseigne au plus près des planches, et la structure qui adopte ce décor le reçoit entier.
 * L'enseigne est à la même place pour le visiteur : elle laisse libre celle des pancartes qu'il n'a pas.
 *
 * Éprouvé sous node, sur la scène entière que monte `MapScene.draw()`. Aucune écriture, aucune base ouverte : le plan est écrit ici, et
 * le visiteur reçoit le sien de `SceneLib::blankForPublic()`, comme sa page. Le rendu, le document et les textes sont des doublures.
 * L'envoi de l'adoption s'arrête à ses valeurs : son écriture est à `DecorAdopt`.
 *
 * Lancement : dev/test package=map file=DecorDefault
 */
class DecorDefaultTest extends \Test {

	const GROUNDS = ['flat' => 'à plat', 'slope' => 'en pente'];

	// L'id de la structure entre dans la graine de chaque place. Avec le premier, un arbre tombe là où l'enseigne se poserait, aux deux
	// semaines, à plat comme en pente ; avec le second, là où se planterait une pancarte. Aucune structure ne les porte : ils dépassent
	// la plus grande valeur de la colonne
	const STRUCTURE = 4294967336;
	const STRUCTURE_BOARDS = 4294967356;

	const CENTER = [-1.42, 47.245];

	private static ?array $result = NULL;

	public function testDecorIsTheSameEveryWeek(): void {

		foreach(self::GROUNDS as $ground => $label) {

			['spring' => $spring, 'autumn' => $autumn] = $this->scenes()[$ground] ?? ['spring' => ['decor' => [], 'sign' => [0, 0]], 'autumn' => ['decor' => NULL, 'sign' => [0, 0]]];

			$moved = hypot($spring['sign'][0] - $autumn['sign'][0], $spring['sign'][1] - $autumn['sign'][1]);

			$this->assertTrue($moved > 50, 'l\'enseigne suit le coin vivant du jour, '.$label.' : '.round($moved).' m entre les deux semaines');
			$this->assertTrue(count($spring['decor']) >= 7, 'des bosquets et des arbres sont posés, '.$label.' : '.count($spring['decor']));
			$this->assertEquals($spring['decor'], $autumn['decor'], 'chaque élément garde sa place, son essence et sa taille d\'une semaine à l\'autre, '.$label);

		}

	}

	/**
	 * Le tirage de vingt structures sur le même parcellaire, chaque élément jugé à toutes ses feuilles.
	 */
	public function testNothingCoversABedNorACrop(): void {

		['fallow' => $fallow, 'sown' => $sown, 'rows' => $rows] = $this->scenes()['ground'] ?? ['fallow' => ['whole' => 0], 'sown' => ['drawn' => 0, 'beds' => NULL, 'plots' => NULL, 'whole' => NULL, 'glass' => NULL, 'watched' => 0, 'hidden' => NULL], 'rows' => ['drawn' => 0, 'beds' => NULL, 'watched' => 0, 'hidden' => NULL]];

		$this->assertTrue($fallow['whole'] > 0, 'dans une parcelle en herbe, le tirage pose des éléments : '.$fallow['whole']);
		$this->assertTrue($sown['drawn'] >= 140, 'les vingt tirages posent leurs bosquets et leurs arbres : '.$sown['drawn']);
		$this->assertEquals([0, 0], [$sown['beds'], $sown['plots']], 'aucun ne couvre une planche ni un jardin tracé, sa cime comprise');
		$this->assertEquals(0, $sown['whole'], 'aucun ne couvre la parcelle dont le jardin, sans tracé, est cultivé d\'un bord à l\'autre');
		$this->assertEquals(0, $sown['glass'], 'aucun ne couvre une serre sans tracé, dont la bâche tient toute sa parcelle');
		$this->assertTrue($sown['watched'] > 400, 'chaque planche se regarde depuis la caméra d\'ouverture : '.$sown['watched'].' points');
		$this->assertEquals(0, $sown['hidden'], 'aucun ne passe devant une planche');
		$this->assertEquals([847, TRUE], [$rows['watched'], $rows['drawn'] >= 140], 'entre des planches sans jardin tracé, le tirage plante aussi : '.$rows['drawn']);
		$this->assertEquals([0, 0], [$rows['beds'], $rows['hidden']], 'sans en couvrir ni en cacher une');

	}

	public function testNothingStandsBeforeNorAgainstTheSign(): void {

		foreach(self::GROUNDS as $ground => $label) {

			$scenes = $this->scenes()[$ground] ?? [];

			$this->assertEquals(2, count($scenes), 'la scène se monte aux deux semaines, '.$label);

			foreach($scenes as $week => ['veiled' => $veiled, 'bare' => $bare]) {

				$where = $label.', '.$week;

				$this->assertTrue($bare['hidden'] + $bare['close'] > 0, 'posée sans regarder le décor, l\'enseigne aurait un arbre devant ou contre elle, '.$where);
				$this->assertTrue($veiled['points'] > 1000, 'l\'enseigne se sonde, '.$where.' : '.$veiled['points'].' points');
				$this->assertEquals([0, 0], [$veiled['hidden'], $veiled['close']], 'le décor ne cache ni ses lettres, ni ses piquets, ni le sol à leur pied, et n\'en approche pas, '.$where);

			}

		}

	}

	/**
	 * Un élément avancé pas à pas d'avant l'enseigne jusque derrière elle, sur son axe : où qu'il soit et de quelque côté qu'il
	 * se présente, elle s'en écarte, et de ce qu'il faut seulement. Un arbre à sa taille du décor par défaut, le même à la plus grande
	 * taille que la pose permet, un élément importé de Nature, et un massif de buissons, assez bas pour ne passer que devant les piquets.
	 */
	public function testSignTakesTheNearestClearPlace(): void {

		foreach(['flat' => 'un arbre, à plat', 'slope' => 'un arbre, en pente', 'grown' => 'un arbre à sa plus grande taille', 'imported' => 'un élément importé', 'low' => 'des buissons'] as $case => $label) {

			$walk = $this->scenes()['walk'][$case] ?? ['tried' => 0, 'bare' => 0, 'struck' => NULL, 'far' => NULL];

			$this->assertEquals(32, $walk['tried'], $label.' passe par chaque place');
			$this->assertTrue($walk['bare'] > 3, $label.' cacherait ou toucherait une enseigne qui ne le voit pas : '.$walk['bare'].' places');
			$this->assertEquals([], $walk['struck'], 'aucune place où il cache ou touche l\'enseigne, en mètres depuis elle, '.$label);
			$this->assertEquals([], $walk['far'], 'aucune où l\'enseigne en laisse une plus proche des planches, '.$label);

		}

	}

	/**
	 * Un jardin sans tracé cultivé d'un bord à l'autre couvre toute sa parcelle. Cultivé en partie, il laisse le reste en herbe.
	 */
	public function testSignNeverStandsOnACrop(): void {

		['fallow' => $fallow, 'sown' => $sown, 'strip' => $strip] = $this->scenes()['crop'] ?? ['fallow' => ['foot' => 0], 'sown' => ['foot' => NULL, 'covered' => NULL], 'strip' => ['area' => NULL, 'line' => 0, 'inside' => NULL, 'foot' => NULL, 'covered' => NULL]];

		$this->assertTrue($fallow['foot'] > 0, 'sans culture, l\'enseigne se tient dans la parcelle de derrière : '.$fallow['foot'].' points de son pied');
		$this->assertEquals([0, 0], [$sown['foot'], $sown['covered']], 'cultivée d\'un bord à l\'autre, cette parcelle ne porte pas l\'enseigne, et les lettres n\'en cachent rien');

		$this->assertEquals(2400, $strip['area'], 'une parcelle seule porte une culture en bande');
		$this->assertTrue($strip['line'] > 80 and $strip['inside'] === $strip['line'], 'l\'enseigne se plante devant elle, dans la parcelle que la vue d\'ouverture montre : '.$strip['inside'].' points de son pied sur '.$strip['line']);
		$this->assertEquals([0, 0], [$strip['foot'], $strip['covered']], 'elle n\'est pas sur la culture, et ses lettres n\'en cachent rien');

	}

	public function testScreenAndAccountDoNotMoveTheDecor(): void {

		$scenes = $this->scenes();
		$decor = $scenes['flat']['spring']['decor'] ?? NULL;

		$this->assertTrue(($scenes['phone']['size'] ?? NULL) === [360, 640], 'la scène se monte aussi à la taille d\'un téléphone');
		$this->assertEquals($decor, $scenes['phone']['decor'] ?? NULL, 'le téléphone montre le décor de l\'ordinateur');

		$this->assertEquals([0, 0], [$scenes['flat']['spring']['named'] ?? NULL, $scenes['flat']['spring']['boards'] ?? NULL], 'le plan du visiteur ne porte aucun nom, et sa scène aucune pancarte');
		$this->assertEquals(2, $scenes['member']['spring']['boards'] ?? NULL, 'le membre a ses pancartes');
		$this->assertEquals($scenes['flat']['spring']['beds'] ?? NULL, $scenes['member']['spring']['beds'] ?? NULL, 'le visiteur voit chaque planche où le membre la voit');
		$this->assertEquals($decor, $scenes['member']['spring']['decor'] ?? NULL, 'le membre voit le décor du visiteur');

		$this->assertTrue(($scenes['sheltered']['visitor'] ?? []) !== [], 'la structure dont un arbre tient la place d\'une pancarte a son décor');
		$this->assertEquals($scenes['sheltered']['visitor'] ?? NULL, $scenes['sheltered']['member'] ?? NULL, 'le membre y voit le décor du visiteur, qui n\'a pas de pancarte');

	}

	/**
	 * Un troisième jardin, vide, derrière celui du printemps : l'enseigne recule pour laisser voir la pancarte que le membre y lit, et recule
	 * autant pour le visiteur, qui n'a pas de pancarte.
	 */
	public function testTheSignStandsAtTheSamePlaceForEveryone(): void {

		$scenes = $this->scenes();

		foreach(['spring', 'autumn'] as $week) {
			$this->assertEquals($scenes['flat'][$week]['sign'] ?? NULL, $scenes['member'][$week]['sign'] ?? 0, 'le membre voit l\'enseigne où le visiteur la voit, '.$week);
		}

		['member' => $member, 'visitor' => $visitor, 'boards' => $boards, 'masked' => $masked, 'blind' => $blind] = $scenes['joint'] ?? ['member' => NULL, 'visitor' => 0, 'boards' => NULL, 'masked' => NULL, 'blind' => NULL];

		$this->assertEquals([3, 0], $boards, 'le membre a trois pancartes, le visiteur aucune');
		$this->assertEquals(0, $masked, 'aucune pancarte derrière les lettres');
		$this->assertTrue($blind !== $member, 'sans les pancartes, l\'enseigne se dresserait ailleurs');
		$this->assertEquals($member, $visitor, 'elle est au même endroit pour le visiteur');

	}

	/**
	 * Les deux jardins cultivés la même semaine, à surface égale, et les cultures reçues dans un ordre puis dans l'autre, comme la base les
	 * rend d'un chargement à l'autre.
	 */
	public function testTheOrderOfTheCropsDoesNotMoveTheOpeningView(): void {

		$twins = $this->scenes()['twins'] ?? ['member' => NULL, 'visitor' => 0, 'whole' => [NULL, 0]];

		$this->assertEquals($twins['member'], $twins['visitor'], 'la vue s\'ouvre au même endroit, et l\'enseigne s\'y tient');
		$this->assertEquals([1, 1], $twins['whole'], 'entre deux jardins entiers de même surface aussi, dont les sommes s\'arrondissent autrement');

	}

	public function testBoardsGiveWayToTheTrees(): void {

		$boards = $this->scenes()['boards'] ?? [];

		$this->assertTrue(array_sum(array_column($boards, 'bare')) > 0, 'plantée sans regarder le décor, une pancarte serait sous un arbre ou derrière lui');
		$this->assertEquals([0, 0], array_column($boards, 'planted'), 'aucune ne l\'est');

	}

	/**
	 * Une planche tracée sur un élément du décor, d'un bout à l'autre de la file où ils se tirent.
	 */
	public function testABedOnlyMovesWhatItTouches(): void {

		$before = $this->scenes()['flat']['spring']['decor'] ?? [];
		$beds = $this->scenes()['bed'] ?? [];

		$this->assertEquals([0, 2, 4], array_keys($beds), 'la planche se pose sur trois éléments');

		foreach($beds as $rank => ['decor' => $decor, 'near' => $near]) {

			$moved = array_keys(array_filter($before, fn(array $element) => in_array($element, $decor) === FALSE));

			$this->assertTrue(in_array($rank, $moved), 'l\'élément '.$rank.' lui laisse la place');
			$this->assertEquals([], array_values(array_diff($moved, $near)), 'aucun autre que ceux qu\'elle touche ne bouge, élément '.$rank);
			$this->assertEquals(count($before), count($decor), 'un autre le remplace, élément '.$rank);

		}

	}

	/**
	 * D'une saison à l'autre, le parcellaire change : un tracé repris décale le centre du plan, d'où la scène se mesure, et une parcelle
	 * s'ajoute au loin.
	 */
	public function testNextSeasonKeepsTheDecorInPlace(): void {

		$scenes = $this->scenes();
		$before = $scenes['season']['before'] ?? [];

		$this->assertTrue(count($before) >= 7, 'le décor de la saison');
		$this->assertTrue(($scenes['season']['shift'] ?? 0) > 10, 'le centre du plan se décale : '.($scenes['season']['shift'] ?? 0).' m');
		$this->assertEquals($before, $scenes['season']['redrawn'] ?? NULL, 'aucun élément ne bouge sur le terrain');

		$joined = $scenes['season']['joined'] ?? [];
		$here = array_filter($joined, fn(array $element) => $element[1] > -1.43);

		$this->assertTrue(count($here) >= 3 and count($here) < count($joined), 'la parcelle ajoutée prend sa part du décor');
		$this->assertEquals([], array_values(array_filter($here, fn(array $element) => in_array($element, $before) === FALSE)), 'ce qui reste sur la première n\'a pas bougé');

	}

	public function testAdoptionKeepsEveryElementAndTheSign(): void {

		$scenes = $this->scenes();

		foreach(['spring', 'autumn'] as $week) {

			$member = $scenes['member'][$week] ?? ['decor' => [], 'posted' => NULL, 'route' => NULL, 'absent' => NULL, 'sign' => NULL];
			$adopted = $scenes['adopted'][$week] ?? ['decor' => NULL, 'sign' => NULL];

			$this->assertEquals('doAdopt', $member['route'], 'le premier geste adopte le décor, '.$week);
			$this->assertTrue(count($member['decor']) >= 7 and $member['absent'] === 0, 'tout le décor se voit avant l\'adoption, '.$week);
			$this->assertEquals($member['decor'], $member['posted'], 'la structure reçoit chaque élément qu\'elle voit, '.$week);
			$this->assertEquals($member['decor'], $adopted['decor'], 'le décor enregistré revient tel quel, '.$week);
			$this->assertEquals($member['sign'], $adopted['sign'], 'l\'enseigne ne bouge pas quand le décor devient celui de la structure, '.$week);

		}

	}

	/**
	 * Le décor par défaut se tire sans connaitre le paysage : des arbres poussaient au milieu d'un carrefour. Ce que la structure a posé reste
	 * où elle l'a mis, même au milieu de la route.
	 */
	public function testTheLandscapeHidesTheDefaultItRunsThrough(): void {

		['member' => $member, 'adopted' => $adopted] = $this->scenes()['crossed'] ?? ['member' => NULL, 'adopted' => NULL];

		$this->assertTrue(($member['count'] ?? 0) >= 7, 'la structure a un décor par défaut');
		$this->assertEquals(range(0, $member['count'] - 1, 2), $member['on'], 'une route sous un pied d\'un élément sur deux : ils ne se montrent plus');
		$this->assertEquals($member['on'], $member['again'], 'et leur calque ne les rallume pas');
		$this->assertEquals([], $member['off'], 'le paysage éteint, tous se montrent');
		$this->assertEquals([TRUE, []], [$adopted['count'] >= 7, $adopted['on']], 'le décor que la structure a adopté se montre en entier');

	}

	public function testPoseKnowsWhereTheSignAndTheBoardsStand(): void {

		foreach(['member', 'adopted'] as $owner) {

			$scene = $this->scenes()[$owner]['spring'] ?? ['footprint' => [], 'known' => NULL, 'shown' => NULL];

			$this->assertEquals(4, count($scene['footprint']), 'l\'enseigne a son emprise au sol, '.$owner);
			$this->assertEquals([$scene['footprint'], 0], $scene['known'], 'la pose connait l\'emprise de l\'enseigne et ce dont ses lettres sont montées, que son message ne doit pas couvrir, '.$owner);
			$this->assertTrue($scene['shown'], 'et les pancartes, que ses outils ne doivent pas couvrir, '.$owner);

		}

	}

	/**
	 * Deux jardins aux deux bouts d'une parcelle de 300 m sur 200, l'un cultivé au printemps, l'autre à l'automne : la vue
	 * d'ouverture, et l'enseigne avec elle, passent de l'un à l'autre. Leurs planches n'ont ni la même largeur ni leurs noms dans
	 * l'ordre de leurs ids.
	 */
	private function plan(): array {

		$zone = ['id' => 1, 'name' => 'La plaine', 'area' => 60000, 'coordinates' => $this->trace(-150, -100, 150, 100), 'decorGrass' => NULL, 'decorSoil' => NULL, 'decorMeadow' => NULL];

		$plots = array_map(fn(array $plot) => [
			'id' => $plot[0], 'name' => 'Jardin '.$plot[0], 'zone' => 1, 'zoneFill' => FALSE, 'mode' => Plot::OPEN_FIELD, 'decorGreenhouse' => NULL,
			'length' => NULL, 'width' => NULL, 'area' => 1600, 'coordinates' => $this->trace($plot[1], $plot[2], $plot[1] + 40, $plot[2] + 40)
		], [[1, -100, -60], [2, 60, 20]]);

		$series = fn(int $id, string $start, string $stop) => [
			'id' => $id, 'name' => 'Laitue', 'season' => 2026, 'area' => 576, 'cycle' => 'annual', 'status' => 'open', 'start' => $start, 'stop' => $stop,
			'cultivations' => [[
				'id' => $id, 'fqn' => 'laitue', 'plant' => 'Laitue', 'color' => '#7ab648', 'varieties' => [], 'startAction' => 'planting', 'harvested' => NULL, 'unit' => 'kg',
				'weights' => [], 'harvestWeeks' => [], 'harvestWeeksExpected' => [], 'harvestDone' => FALSE, 'kind' => NULL
			]]
		];

		$beds = [];
		$places = [];

		foreach([1, 2] as $plot) {
			for($i = 0; $i < 20; $i++) {
				$id = $plot * 100 + $i;
				$beds[] = ['id' => $id, 'name' => (string)(20 - $i), 'plot' => $plot, 'zoneFill' => FALSE, 'plotFill' => FALSE, 'length' => 36, 'width' => ($i < 10) ? 120 : 80, 'alleyWidth' => 40];
				$places[] = ['id' => $id, 'bed' => $id, 'series' => $plot, 'length' => 36, 'area' => 28.8];
			}
		}

		return [
			'version' => 2, 'structure' => self::STRUCTURE, 'name' => 'Les Jardins du Val', 'season' => 2026, 'center' => self::CENTER,
			'zones' => [$zone], 'plots' => $plots, 'beds' => $beds, 'bedsDrawn' => [], 'layers' => [], 'decor' => [], 'buildings' => [],
			'objects' => [['id' => 1, 'name' => 'Souche', 'upload' => NULL]],
			'decorAdopted' => FALSE, 'decorReach' => ['center' => self::CENTER, 'distance' => 5000], 'terrain' => ['grass' => 'tender', 'soil' => 'loam', 'meadow' => 'mixed'],
			'places' => $places, 'series' => [$series(1, '2026-03-02', '2026-06-28'), $series(2, '2026-08-03', '2026-11-29')], 'actions' => [],
			'columns' => ['tasks' => SceneLib::COLUMNS_TASK, 'harvests' => SceneLib::COLUMNS_HARVEST, 'crew' => SceneLib::COLUMNS_CREW], 'tasks' => [], 'harvests' => [], 'crew' => [], 'team' => []
		];

	}

	// Le tour d'un rectangle, en mètres depuis CENTER, tel que la carte l'enregistre
	private function trace(int $x0, int $n0, int $x1, int $n1): array {

		[$lng, $lat] = self::CENTER;

		return array_map(fn(array $corner) => [$lng + $corner[0] / (111320 * cos(deg2rad($lat))), $lat + $corner[1] / 110540], [[$x0, $n0], [$x1, $n0], [$x1, $n1], [$x0, $n1], [$x0, $n0]]);

	}

	private function scenes(): array {

		if(self::$result !== NULL) {
			return self::$result;
		}

		$plan = $this->plan();

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const PLANS = '.json_encode(['member' => $plan, 'visitor' => SceneLib::blankForPublic($plan)]).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const lib = directory + "/base/scene/static/lib/";
				const js = directory + "/base/scene/static/js/";
				const THREE = await import("file://" + lib + "three-0.170.0.module.min.js");
				const utils = await import("file://" + lib + "three-0.170.0.BufferGeometryUtils.js");
				const { sceneBuildModel } = await import("file://" + js + "model.js");

				const modules = {};
				for(const name of ["geometry", "species", "stage", "crop", "fruit", "figure", "building"]) {
					modules[name] = await import("file://" + js + name + ".js");
				}

				const read = file => readFileSync(directory + "/" + file);
				const json = file => JSON.parse(read(file).toString("utf8"));

				// Ce que la page tient hors de la scène (rendu, document, observateurs) répond à tout sans rien faire
				const any = () => new Proxy(function() {}, {
					get: (target, key) => (key === Symbol.toPrimitive) ? () => 0 : (key === Symbol.iterator) ? function* () {} : (key === "then") ? undefined : (key in target) ? target[key] : (target[key] = any()),
					set: (target, key, value) => { target[key] = value; return true; },
					apply: () => any(),
					construct: () => any()
				});

				// Le canevas et la frise ont une taille, sans quoi la vue d\'ouverture ne se cadre pas. La frise couvre les 120 pixels du bas
				let [width, height] = [1200, 700];
				const box = (top, bottom) => ({ left: 0, right: width, top, bottom, width, height: bottom - top });
				const document = any();
				document.createElement = () => Object.assign(any(), { clientWidth: width, clientHeight: height, getBoundingClientRect: () => box(0, height) });

				const files = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneBreak.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneMore.js", "production/map/static/js/sceneRecord.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneDecorDefault.js", "production/map/static/js/sceneFauna.js", "production/map/static/js/sceneHedgehog.js", "production/map/static/js/sceneLimits.js"];
				const source = files.map(file => read(file).toString("utf8")).join("\n");
				const media = () => ({ matches: false, addEventListener: () => {} });
				const context = vm.createContext({ window: { devicePixelRatio: 1, addEventListener: () => {}, removeEventListener: () => {}, matchMedia: media }, document, console, clearTimeout, setTimeout, requestAnimationFrame: () => 0, cancelAnimationFrame: () => {}, matchMedia: media, getComputedStyle: () => ({ position: "absolute", marginTop: "0px", getPropertyValue: () => "#ffffff" }), ResizeObserver: any(), IntersectionObserver: any(), MutationObserver: any(), Lime: any(), localStorage: { getItem: () => null, setItem: () => {} }, SceneScroll: any(), SceneSwap: any(), SceneSpeed: any(), SceneDropdown: any(), Intl, atob, location: { search: "" }, URLSearchParams, structuredClone, performance });
				const { MapScene, MapSceneField, MapSceneCrops, MapSceneBoards, MapSceneSign, MapSceneDecor, MapSceneDecorDefault, SceneLoader, ScenePlanGeometry: G } = vm.runInContext(source + "\n;({ MapScene, MapSceneField, MapSceneCrops, MapSceneBoards, MapSceneSign, MapSceneDecor, MapSceneDecorDefault, SceneLoader, ScenePlanGeometry })", context);

				const bin = read("base/scene/static/model/models.bin");
				const baked = { index: json("base/scene/static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const catalog = { species: json("base/scene/model/species.json"), alias: json("base/scene/model/alias.json") };
				const CSS2DObject = class extends THREE.Object3D { constructor(element) { super(); this.element = element; this.center = new THREE.Vector2(); } };
				const MapControls = class { constructor() { this.target = new THREE.Vector3(); this.minZoom = 0; this.maxZoom = Infinity; } addEventListener() {} update() { return false; } };
				const WebGLRenderer = function({ canvas }) { return Object.assign(any(), { domElement: canvas }); };
				const socle = SceneLoader.create({ three: { THREE: { ...THREE, WebGLRenderer }, addons: { mergeGeometries: utils.mergeGeometries, mergeVertices: utils.mergeVertices, toCreasedNormals: utils.toCreasedNormals, CSS2DObject, CSS2DRenderer: any(), MapControls }, sceneBuildModel }, modules, baked, catalog }, ["species.get", "species.woody", "crop.models", "crop.layout", "crop.scatter", "crop.material", "crop.pool", "crop.tint", "crop.ridge", "crop.ridgeGeometry", "crop.placeRidges", "fruit.shapes", "fruit.material", "fruit.place", "fruit.harvestedWhole", "fruit.underground", "stage.timeline", "stage.at", "stage.monday", "stage.week", "figure.prop", "figure.assemble", "figure.hold", "figure.pose", "figure.face"]);

				// Un texte de la page qui se lit comme une chaine à toute profondeur
				const text = new Proxy(new String("{week}"), { get: (target, key) => (key in target) ? ((typeof target[key] === "function") ? target[key].bind(target) : target[key]) : text });

				const [lng0, lat0] = PLANS.member.center;
				const at = (x, n) => [lng0 + x / (111320 * Math.cos(lat0 * Math.PI / 180)), lat0 + n / 110540];
				const trace = (x0, n0, x1, n1) => [at(x0, n0), at(x1, n0), at(x1, n1), at(x0, n1), at(x0, n0)];

				// Les tuiles de l\'IGN d\'un versant qui descend droit derrière l\'enseigne, vers le nord-ouest
				const slope = (() => {

					const size = 64, divisions = { lat: 27000, lng: 19000 };
					const [column, row] = [Math.floor(lng0 * divisions.lng / size), Math.floor(lat0 * divisions.lat / size)];
					const tiles = [-2, -1, 0, 1, 2].flatMap(x => [-2, -1, 0, 1, 2].map(y => ({
						x: column + x, y: row + y,
						altitudes: Buffer.from(Int16Array.from({ length: size * size }, (_, k) => 2000 + 9 * (x * size + k % size) - 9 * (y * size + Math.floor(k / size))).buffer).toString("base64")
					})));

					return { size, divisions, tiles };

				})();

				const WEEKS = { spring: 18, autumn: 40 };
				// La scène d\'une structure qui a adopté le décor par défaut
				let adopter = null;
				const round = value => Math.round(value * 10) / 10;

				// La scène d\'une semaine. `own` est le décor enregistré d\'une structure qui a le sien, `change` retouche le plan avant de le monter
				const mount = (week, { relief = null, member = false, own = null, change = plan => plan } = {}) => {

					const container = any(), input = any(), timeline = any();
					container.dataset = member ? {} : { public: "true" };
					Object.assign(input, { value: String((WEEKS[week] - 1) * 7 + 1) });
					Object.assign(timeline, { classList: { contains: () => false, toggle() {}, add() {}, remove() {} }, getBoundingClientRect: () => box(height - 120, height) });

					const others = {};
					container.qs = selector => (selector === "[data-scene-day]") ? input : (selector === ".map-scene-timeline") ? timeline : (others[selector] ??= any());

					const plan = change({ ...structuredClone(member ? PLANS.member : PLANS.visitor), relief, ...((own === null) ? {} : { decor: own, decorAdopted: true, decorReach: null }) });
					const scene = new MapScene(container);
					scene.texts = text;
					scene.draw(socle, plan, any(), null);

					return Object.assign(scene, { plan });

				};

				const turn = angle => round(((angle * 180 / Math.PI) % 360 + 360) % 360);
				// Les coordonnées partent à sept décimales, au centimètre : une place rendue à moins de cinq centimètres est la même
				const back = (coordinates, e, geometry) => {
					const p = geometry.project(coordinates);
					return (G.length(G.sub(p, e.p)) < .05) ? e.p : p;
				};
				const told = ({ kit, p, size, angle, seed }) => [kit, round(p.x), round(p.n), round(size), turn(angle), seed];

				// Le même, à sa place sur le terrain : le centre du plan, d\'où la scène se mesure, change d\'une saison à l\'autre
				const settled = ({ geometry, decor }) => decor.elements.map(e => {
					const { offset } = geometry.land.islands.find(island => G.inside(e.p, island.plateau));
					const [kit, , , ...rest] = told(e);
					return [kit, ...geometry.unproject(G.sub(e.p, offset)).map(degrees => Math.round(degrees * 1e5) / 1e5), ...rest];
				});

				// Le pied des lettres : son milieu, son premier bout, sa longueur, son axe et celui du regard
				const foot = ({ group }) => {
					const [plate] = group.children, turned = group.rotation.y, center = { x: group.position.x, n: -group.position.z };
					plate.geometry.computeBoundingBox();
					const { min, max } = plate.geometry.boundingBox, along = { x: Math.cos(turned), n: Math.sin(turned) };
					return { center, start: G.add(center, G.mul(along, min.x)), length: max.x - min.x, along, away: { x: -along.n, n: along.x } };
				};
				const place = sign => [round(sign.group.position.x), round(-sign.group.position.z)];

				// Les sommets et le milieu des arêtes d\'un élément du décor, à leur place dans la scène
				const vertices = e => {

					const [mesh] = e.root.children, { position } = ((mesh.geometry.index === null) ? mesh.geometry : mesh.geometry.toNonIndexed()).attributes;

					e.root.updateMatrixWorld(true);

					const corners = Array.from({ length: position.count }, (_, i) => new THREE.Vector3().fromBufferAttribute(position, i).applyMatrix4(mesh.matrixWorld));

					return corners.flatMap((corner, i) => [corner, corner.clone().lerp(corners[(i % 3 === 2) ? i - 2 : i + 1], .5)]);

				};

				// L\'enseigne sondée tous les cinquante centimètres, jusqu\'à `free` mètres au-delà de ses bouts, du sol à `free` mètres devant elle au
				// haut de ses lettres : les points que le regard perd derrière un élément du décor, et les éléments à moins de `free` mètres de son
				// pied. `back` l\'avance vers la caméra
				const veil = (scene, sign, { elements = scene.decor.elements, free = 1.7, back = 0 } = {}) => {

					const { start, length, along, away } = foot(sign), nearer = G.sub(start, G.mul(away, back)), top = sign.group.children[0].geometry.boundingBox.max.y;
					const gaze = scene.camera.position.clone().sub(scene.controls.target).normalize(), ray = new THREE.Raycaster();
					const at = (p, lift) => new THREE.Vector3(p.x, scene.geometry.height(p.x, p.n) + lift, -p.n);

					elements.forEach(e => e.root.updateMatrixWorld(true));

					const points = Array.from({ length: Math.ceil((length + 2 * free) * 2) }, (_, i) => G.add(nearer, G.mul(along, i / 2 - free))).flatMap(p => [
						at(G.sub(p, G.mul(away, free)), .05), at(G.sub(p, G.mul(away, free / 2)), .05),
						...Array.from({ length: Math.floor(top * 2) }, (_, i) => at(p, .1 + i / 2))
					]);
					const seen = point => { ray.set(point, gaze); return elements.every(e => e.root.visible === false || ray.intersectObject(e.root, true).length === 0); };
					const close = e => vertices(e).some(({ x, z }) => {
						const q = G.sub({ x, n: -z }, nearer), s = G.dot(q, along);
						return s > -free && s < length + free && Math.abs(G.dot(q, away)) < free;
					});

					return { points, seen, close: () => elements.filter(close).length };

				};
				const sounded = (scene, sign) => { const { points, seen, close } = veil(scene, sign); return { points: points.length, hidden: points.filter(point => seen(point) === false).length, close: close() }; };

				// Les pancartes sous un arbre, à moins d\'un mètre de leur face, ou dont il cache le pied ou la face
				const planted = (scene, boards) => boards.boards.filter(({ base }) => scene.decor.elements.some(e => {

					const gaze = scene.camera.position.clone().sub(scene.controls.target).normalize();
					const from = lift => new THREE.Vector3(base.x, scene.geometry.height(base.x, base.n) + lift, -base.n);
					const away = G.norm({ x: -gaze.x, n: gaze.z });

					e.root.updateMatrixWorld(true);

					if([.2, 1, 2].some(lift => new THREE.Raycaster(from(lift), gaze).intersectObject(e.root, true).length > 0)) {
						return true;
					}

					const [mesh] = e.root.children, { position } = mesh.geometry.attributes;

					return Array.from({ length: position.count }, (_, i) => new THREE.Vector3().fromBufferAttribute(position, i).applyMatrix4(mesh.matrixWorld)).some(v => {
						const q = G.sub({ x: v.x, n: -v.z }, base);
						return Math.abs(G.dot(q, away)) < 1 && Math.abs(q.x * away.n - q.n * away.x) < MapSceneBoards.BOARD.width / 2 + 1;
					});

				})).length;

				const result = { flat: {}, slope: {}, member: {}, adopted: {}, walk: {}, crop: {}, ground: {}, bed: {}, season: {} };

				// Les pancartes et l\'enseigne d\'une scène montée, posées face au même coin devant d\'autres éléments
				const face = (scene, elements) => ({ THREE, addons: socle.addons, geometry: scene.geometry, camera: scene.camera, controls: scene.controls, decor: { elements }, parent: new THREE.Group(), gradientMap: null });
				const nail = (scene, elements) => new MapSceneBoards({ ...face(scene, elements), plan: scene.plan });
				const plant = (scene, elements, name = scene.plan.name, boards = scene.boards) => new MapSceneSign({ ...face(scene, elements), plan: { ...scene.plan, name }, opening: scene.crops.lively(scene.date(scene.plan)).points, crops: scene.crops, boards });

				// Un élément avancé mètre après mètre le long de l\'axe d\'une enseigne au nom court : les places où il passe devant elle ou la
				// touche, et celles où elle aurait tenu plus près des planches
				const walk = (scene, e) => {

					const blind = plant(scene, [], "Val"), { center, away } = foot(blind);
					const walked = { tried: 0, bare: 0, struck: [], far: [] };
					const strikes = (sign, options = {}) => { const { points, seen, close } = veil(scene, sign, { elements: [e], ...options }); return close() > 0 || points.every(seen) === false; };

					for(let step = -20; step < 12; step++) {

						e.p = G.add(center, G.mul(away, step));
						// Un houppier n\'est pas rond : l\'élément tourne d\'un pas à l\'autre, et présente aussi son côté le plus large
						e.angle = step;
						scene.decor.settle(e);

						const sign = plant(scene, [e], "Val"), moved = G.length(G.sub(foot(sign).center, center));

						walked.tried++;
						walked.bare += strikes(blind) ? 1 : 0;

						if(strikes(sign)) {
							walked.struck.push(step);
						}

						if(Array.from({ length: Math.floor(moved + .1) }, (_, i) => i + 1).some(back => strikes(sign, { free: 2.4, back }) === false)) {
							walked.far.push(step);
						}

					}

					return walked;

				};

				for(const week of ["spring", "autumn"]) {

					for(const [ground, relief] of [["flat", null], ["slope", slope]]) {

						const scene = mount(week, { relief });

						result[ground][week] = {
							decor: scene.decor.elements.map(told), sign: place(scene.sign), veiled: sounded(scene, scene.sign), bare: sounded(scene, plant(scene, [])),
							boards: scene.boards.boards.length, named: [scene.plan.zones, scene.plan.plots, scene.plan.beds].flat().filter(({ name }) => name !== null).length,
							beds: scene.geometry.beds.map(bed => [bed.id, round(bed.origin.x), round(bed.origin.n)]).sort((a, b) => a[0] - b[0])
						};

						if(week === "autumn") {
							continue;
						}

						const tree = scene.decor.elements.find(e => e.kit === "arbre");
						result.walk[ground] = walk(scene, tree);

						if(ground === "flat") {

							tree.size = MapSceneDecor.KITS.arbre.size[1];
							scene.decor.build(tree);
							result.walk.grown = walk(scene, tree);

							const imported = Object.assign(MapSceneDecor.element("objet-nature", tree.p), { object: 1, size: 3 });
							scene.decor.build(imported);
							result.walk.imported = walk(scene, imported);

							const low = Object.assign(MapSceneDecor.element("buissons", tree.p), { size: 1.5, seed: 1 });
							scene.decor.build(low);
							result.walk.low = walk(scene, low);

						}

					}

					// Le premier geste du membre : ce qui partirait au serveur, puis la scène que rend le décor enregistré, dont la graine tient dans
					// une colonne d\'entiers
					const member = mount(week, { member: true }), { decor, sign } = member;
					const drawn = decor.elements, before = drawn.map(told), absent = drawn.filter(e => e.root.visible === false).length;
					let sent = null;
					decor.send = (route, values) => { sent = { route, ...values() }; return new Promise(() => {}); };
					decor.adopt();

					const rows = sent.kit.map((kit, i) => ({ id: i + 1, layer: null, kit, building: null, object: null, coordinates: JSON.parse(sent.coordinates[i]), angle: sent.angle[i], size: sent.size[i], seed: Math.trunc(sent.seed[i]), width: null, model: null, trace: null, diameter: null, laying: null, zone: null, plot: null, hedge: false, gate: null }));
					const own = adopter = mount(week, { member: true, own: rows });

					result.member[week] = { decor: before, absent, route: sent.route, posted: rows.map((row, i) => told({ ...row, p: back(row.coordinates, drawn[i] ?? drawn[0], decor.geometry) })), sign: place(sign), footprint: sign.footprint, known: [decor.sign.footprint, decor.sign.raise], boards: member.boards.boards.length, shown: decor.boards === member.boards.boards, beds: member.geometry.beds.map(bed => [bed.id, round(bed.origin.x), round(bed.origin.n)]).sort((a, b) => a[0] - b[0]) };
					result.adopted[week] = { decor: own.decor.elements.map((e, i) => told({ ...e, p: back(rows[i].coordinates, drawn[i], decor.geometry) })), sign: place(own.sign), footprint: own.sign.footprint, known: [own.decor.sign.footprint, own.decor.sign.raise], shown: own.decor.boards === own.boards.boards };

				}

				// Une route qui passe sous le dernier pied d\'un élément sur deux, et les rangs des éléments qu\'elle masque
				const crossed = ({ decor }) => {
					const { elements } = decor, marks = elements.filter((_, i) => i % 2 === 0).map(e => MapSceneBoards.center(MapSceneDecor.footprint(e).pieces.at(-1).rectangle));
					const hidden = () => elements.flatMap((e, i) => e.root.visible ? [] : [i]), read = gesture => { gesture(); return hidden(); };
					return { count: elements.length, on: read(() => decor.cover(p => marks.some(mark => G.length(G.sub(p, mark)) < .5))), again: read(() => decor.layersChanged()), off: read(() => decor.cover(null)) };
				};

				// Chaque pancarte de la seconde structure, là où elle se plante et là où elle se planterait sans décor
				const change = plan => ({ ...plan, structure: '.self::STRUCTURE_BOARDS.' });
				const sheltered = mount("spring", { member: true, change }), free = nail(sheltered, []);
				result.boards = sheltered.boards.boards.map((board, i) => ({ planted: planted(sheltered, { boards: [board] }), bare: planted(sheltered, { boards: [free.boards[i]] }) }));
				result.crossed = { member: crossed(sheltered), adopted: crossed(adopter) };
				result.sheltered = { member: sheltered.decor.elements.map(told), visitor: mount("spring", { change }).decor.elements.map(told) };

				// Un jardin de dix mètres de côté derrière celui du printemps, sans décor. Les pancartes derrière les lettres, à leur plus
				// grande taille
				const beyond = { own: [], change: plan => ({ ...plan, plots: [...plan.plots, { ...plan.plots[0], id: 3, name: (plan.plots[0].name === null) ? null : "Jardin 3", area: 100, coordinates: trace(-117, -10, -107, 0) }] }) };
				const masked = ({ camera, controls, sign, boards }) => {

					const gaze = camera.position.clone().sub(controls.target).normalize(), [plate] = sign.group.children, { width, height } = MapSceneBoards.BOARD;
					const points = Array.from({ length: 7 }, (_, i) => Array.from({ length: 5 }, (_, j) => new THREE.Vector3((i / 6 - .5) * width, (j + .1) / 5 * height, 0))).flat();

					sign.group.updateMatrixWorld(true);

					return boards.boards.filter(({ board }) => {

						board.scale.setScalar(MapSceneBoards.SCALE_MAX);
						board.rotation.y = sign.group.rotation.y;
						board.updateMatrixWorld(true);

						return points.some(point => new THREE.Raycaster(board.localToWorld(point.clone()), gaze).intersectObject(plate, false).length > 0);

					}).length;

				};
				const owner = mount("spring", { ...beyond, member: true }), guest = mount("spring", beyond);

				result.joint = { member: place(owner.sign), visitor: place(guest.sign), boards: [owner, guest].map(({ boards }) => boards.boards.length), masked: masked(owner), blind: place(plant(owner, owner.decor.elements, owner.plan.name, { boards: [], places: [] })) };

				// Tout est de la première série, et les cultures du visiteur arrivent à l\'envers
				const [twin, other] = [true, false].map(member => mount("spring", { own: [], member, change: ({ places, ...plan }) => ({ ...plan, places: (member ? places : [...places].reverse()).map(place => ({ ...place, series: 1 })) }) }));
				const opened = ({ controls, sign }) => [round(controls.target.x), round(controls.target.z), ...place(sign)];

				// Le jardin où s\'ouvre la vue, de deux jardins entiers de trois bandes : .1 + .2 + .3 dépasse .3 + .2 + .1 d\'un arrondi
				const whole = [[.1, .2, .3], [.3, .2, .1]].map((areas, i, orders) => {

					const beds = new Map([areas, orders[1 - i]].map((bands, k) => [k + 1, {
						id: k + 1, zone: k + 1, places: bands.map((_, id) => ({ id, series: 1 })), bands: new Map(bands.map((area, id) => [id, { area }])),
						whole: { points: [{ x: 100 * k, n: 0 }, { x: 100 * k + 10, n: 0 }, { x: 100 * k, n: 10 }] }
					}]));

					return MapSceneCrops.prototype.lively.call({ beds, series: new Map([[1, {}]]), stage: { at: () => ({ on: true }) }, geometry: { beds: [] } }).zone;

				});

				result.twins = { member: opened(twin), visitor: opened(other), whole };

				// Le décor par défaut de vingt structures sur le parcellaire d\'une scène, chaque élément jugé à toutes ses feuilles
				const twenty = (scene, { whole = [], glass = [], every = 3 } = {}) => {

					const { beds, plots } = scene.geometry, count = { drawn: 0, beds: 0, plots: 0, whole: 0, glass: 0, watched: 0, hidden: 0 };
					const gaze = new THREE.Vector3(...["x", "y", "z"].map(axis => MapSceneField.EYE[axis])).normalize();
					// Le milieu de chaque planche, un point tous les `every` mètres
					const watched = beds.flatMap(({ origin, u, w, length, width }) => Array.from({ length: Math.ceil(length / every) + 1 }, (_, i) => G.add(G.add(origin, G.mul(w, width / 2)), G.mul(u, Math.min(length, i * every))))).map(({ x, n }) => new THREE.Vector3(x, .1, -n));
					count.watched = watched.length;

					const over = (tips, polygons) => tips.some(p => polygons.some(polygon => G.inside(p, polygon))) ? 1 : 0;

					for(let structure = 1; structure <= 20; structure++) {
						for(const e of new MapSceneDecorDefault({ decor: scene.decor, plan: { ...scene.plan, structure }, geometry: scene.geometry, eye: MapSceneField.EYE }).draw()) {

							const tips = vertices(e).map(({ x, z }) => ({ x, n: -z }));

							count.drawn++;
							count.beds += over(tips, beds.map(bed => scene.geometry.corners(bed)));
							count.plots += over(tips, [...plots.values()].filter(({ drawn }) => drawn).map(({ points }) => points));
							count.whole += over(tips, whole);
							count.glass += over(tips, glass);
							count.hidden += watched.some(point => new THREE.Raycaster(point, gaze).intersectObject(e.root, true).length > 0) ? 1 : 0;
							scene.decor.drop(e);

						}
					}

					return count;

				};

				// Derrière le jardin d\'automne, une seconde parcelle dont le jardin n\'a pas de tracé, sans rien puis cultivé d\'un bord à l\'autre
				const parcel = (plan, sown) => ({
					...plan,
					zones: [{ ...plan.zones[0], coordinates: trace(-150, -100, 150, 62) }, { ...plan.zones[0], id: 2, coordinates: trace(-150, 64, 150, 164) }],
					plots: [...plan.plots, { ...plan.plots[0], id: 3, zone: 2, coordinates: null }],
					beds: [...plan.beds, { ...plan.beds[0], id: 300, plot: 3, plotFill: true, length: null, width: null }],
					places: [...plan.places, ...(sown ? [{ id: 300, bed: 300, series: 3, length: null, area: null }] : [])],
					series: [...plan.series, { ...plan.series[1], id: 3 }]
				});
				// Le pied d\'une enseigne, point par mètre, et ce que ses lettres cachent du sol derrière lui
				const stand = ({ sign }) => {
					const { start, length, along, away } = foot(sign), line = Array.from({ length: Math.ceil(length) + 1 }, (_, i) => G.add(start, G.mul(along, i)));
					return { line, covered: line.flatMap(p => [2, 4, 6, 8].map(depth => G.add(p, G.mul(away, depth)))) };
				};

				for(const sown of [false, true]) {

					// Une troisième parcelle, tenue d\'un bord à l\'autre par la bâche d\'une serre sans tracé ni planche
					const scene = mount("autumn", { own: [], change: plan => {

						const { zones, plots, beds, ...rest } = parcel(plan, sown);

						return { ...rest, zones: [...zones, { ...zones[0], id: 3, coordinates: trace(-150, -176, 150, -106) }], plots: [...plots, { ...plots[0], id: 4, zone: 3, mode: "'.Plot::GREENHOUSE.'", area: 21000, coordinates: null }], beds };

					} }), zone = scene.geometry.zones.get(2), { line, covered } = stand(scene);

					result.crop[sown ? "sown" : "fallow"] = { foot: line.filter(p => G.inside(p, zone)).length, covered: covered.filter(p => G.inside(p, zone)).length };

					result.ground[sown ? "sown" : "fallow"] = twenty(scene, { whole: [zone], glass: [scene.geometry.corners(scene.geometry.plots.get(4).rectangle)] });

				}

				// Sept planches de cent vingt mètres en travers du regard, à vingt-cinq mètres l\'une de l\'autre dans un jardin sans tracé : le tirage a
				// la place de planter entre elles, et la marge de cinq mètres ne suffit pas à un arbre haut
				const rows = Array.from({ length: 7 }, (_, i) => 25 * (i - 3));
				result.ground.rows = twenty(mount("autumn", { own: [], change: plan => ({
					...plan,
					zones: [{ ...plan.zones[0], id: 2, coordinates: trace(-100, -100, 100, 100) }],
					plots: [{ ...plan.plots[0], id: 3, zone: 2, coordinates: null }],
					beds: rows.map((_, i) => ({ ...plan.beds[0], id: 300 + i, plot: 3, length: 120, width: 80 })),
					bedsDrawn: rows.map((row, i) => ({ bed: 300 + i, plot: 3, corner: at(-(60 + row) * Math.SQRT1_2, (row - 60) * Math.SQRT1_2), angle: -Math.PI / 4 })),
					places: []
				}) }), { every: 1 });

				// Une parcelle seule, carrée, dont le jardin sans tracé porte une bande de culture de vingt mètres sur cent vingt
				const alone = mount("autumn", { own: [], change: plan => ({
					...parcel(plan, true),
					zones: [{ ...plan.zones[0], id: 2, coordinates: trace(-60, -60, 60, 60) }],
					plots: [{ ...plan.plots[0], id: 3, zone: 2, coordinates: null }],
					beds: [{ ...plan.beds[0], id: 300, plot: 3, plotFill: true, length: null, width: null }],
					places: [{ id: 300, bed: 300, series: 3, length: null, area: 2400 }]
				}) });
				const { outline: strip } = alone.crops.beds.get(300).bands.get(300), { line, covered } = stand(alone);

				result.crop.strip = { area: Math.round(G.area(strip) / 10) * 10, line: line.length, inside: line.filter(p => G.inside(p, alone.geometry.zones.get(2))).length, foot: line.filter(p => G.inside(p, strip)).length, covered: covered.filter(p => G.inside(p, strip)).length };

				// Une planche de dix mètres tracée sur un élément, dans un jardin sans tracé qui n\'a qu\'elle
				const flat = mount("spring");

				for(const rank of [0, 2, 4]) {

					const { p } = flat.decor.elements[rank], corner = at(p.x - 5, p.n);
					const scene = mount("spring", { change: plan => ({
						...plan,
						plots: [...plan.plots, { ...plan.plots[0], id: 3, coordinates: null }],
						beds: [...plan.beds, { ...plan.beds[0], id: 300, plot: 3, length: 10, width: 80 }],
						bedsDrawn: [{ bed: 300, plot: 3, corner, angle: 0 }]
					}) });
					const added = scene.geometry.beds.find(bed => bed.id === 300);

					result.bed[rank] = { decor: scene.decor.elements.map(told), near: flat.decor.elements.flatMap((e, i) => (G.length(G.sub(e.p, added.origin)) < 30) ? [i] : []) };

				}

				// La saison suivante : un point de plus sur un côté du tracé, qui déplace le centre du plan, puis une parcelle neuve à six cent cinquante mètres
				const center = at(20, -10), [first, ...others] = PLANS.visitor.zones[0].coordinates;
				const redrawn = plan => ({ ...plan, center, zones: [{ ...plan.zones[0], coordinates: [first, at(100, -100), ...others] }] });

				result.season = {
					before: settled(flat), shift: round(G.length(flat.geometry.project(center))),
					redrawn: settled(mount("spring", { change: redrawn })),
					joined: settled(mount("spring", { change: plan => ({ ...redrawn(plan), zones: [...redrawn(plan).zones, { ...plan.zones[0], id: 2, coordinates: trace(-900, -100, -800, 0) }] }) }))
				};

				[width, height] = [360, 640];
				const phone = mount("spring");
				result.phone = { size: [phone.renderer.domElement.clientWidth, phone.renderer.domElement.clientHeight], decor: phone.decor.elements.map(told) };

				emit(result);
			})();
		';

		// Le script dure une minute sur un poste au repos, et bien plus sur un poste chargé
		self::$result = \scene\NodeTest::run($this, $script, 'ce test éprouve le décor par défaut du plan 3D', timeout: 900);

		return self::$result;

	}

}
?>

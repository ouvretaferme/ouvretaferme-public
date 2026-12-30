<?php
namespace map;

/**
 * Le calque « Parcelles et jardins » de la scène (`static/js/sceneLimits.js`, `MapSceneLimits`), éprouvé sous node
 * tel que le navigateur charge le fichier : un trait par côté de parcelle et de jardin tracé, aucun pour un jardin qui occupe sa
 * parcelle ni pour un bord que deux contours partagent, posé sur le sol rendu du relief, les coins raccordés et les tirets comptés
 * d'un coin à l'autre, et un calque éteint tant que l'utilisateur ne l'a pas allumé.
 *
 * La largeur à l'écran et le lissage vivent dans le nuanceur, que node ne joue pas : le test lit ce que le trait lui donne.
 *
 * Aucune écriture, aucune base ouverte : le plan, la grille d'altitudes, le stockage et la carte des calques sont écrits dans le
 * scénario.
 *
 * Lancement : dev/test package=map file=SceneLimits
 */
class SceneLimitsTest extends \Test {

	public function testOutlinesFollowTheGround(): void {

		$result = $this->run();

		$this->assertEquals(['zone' => 4 * 2, 'plot' => 4], $result['flat']['sides'] ?? NULL, 'à plat, un segment par côté des deux parcelles et du seul jardin tracé, rien pour celui qui occupe sa parcelle');
		$this->assertTrue(($result['flat']['gap'] ?? 1) < 1e-6, 'à plat, tous les sommets à la levée du trait');

		$this->assertTrue(($result['relief']['sides']['zone'] ?? 0) > 4 * 2, 'sur le relief, les côtés se coupent où le sol se plie');
		$this->assertTrue(($result['relief']['sides']['zone'] ?? INF) < ($result['relief']['cuts'] ?? 0) / 2, 'un pli que le trait suit à deux centimètres près ne coute pas de segment');
		$this->assertTrue(($result['relief']['gap'] ?? 1) < .021, 'tout le long du trait, et pas seulement à ses sommets, l\'écart au sol reste sous deux centimètres : '.json_encode($result['relief']['gap'] ?? NULL));
		$this->assertTrue(($result['carved'] ?? 1) < .021, 'un sol qui descend refait le tracé à la hauteur neuve');
		$this->assertEquals([TRUE, TRUE], $result['asleep'] ?? NULL, 'éteint, le calque ne se trace pas, ni à l\'ouverture ni quand le sol change');
		$this->assertTrue(($result['awake'] ?? 1) < .021, 'allumé ensuite, il se trace sur le sol du moment');

	}

	public function testAPlotStandsApartFromItsParcel(): void {

		$result = $this->run()['looks'] ?? [];

		$this->assertEquals([FALSE, TRUE], [$result['zone']['dashed'] ?? NULL, $result['plot']['dashed'] ?? NULL], 'la parcelle en trait plein, le jardin en tirets');
		$this->assertTrue(($result['zone']['width'] ?? 0) >= 3 and ($result['plot']['width'] ?? 0) >= 2 and $result['zone']['width'] > $result['plot']['width'], 'trois pixels pour la parcelle, deux pour le jardin, au moins');
		$this->assertTrue(($result['zone']['casing'] ?? 0) >= 1 and ($result['plot']['casing'] ?? 0) >= 1, 'chacun déborde sur un cerne d\'un pixel au moins');
		$this->assertTrue($result['casingsFirst'] ?? NULL, 'les cernes se dessinent avant tous les traits, sans quoi celui d\'un contour couvrirait le trait de son voisin');
		$this->assertTrue($result['zonesLast'] ?? NULL, 'une parcelle passe sur les tirets d\'un jardin qui la croise');

	}

	/**
	 * Deux parcelles voisines, tracées à trente centimètres l'une de l'autre, et un jardin tracé à trente centimètres du bord de sa
	 * parcelle : le bord commun se dessine une fois. À deux mètres, les deux bords se dessinent.
	 */
	public function testASharedEdgeIsDrawnOnce(): void {

		$result = $this->run()['shared'] ?? [];

		$this->assertEquals([1, 1], [$result['zones']['near'] ?? NULL, $result['plot']['near'] ?? NULL], 'un seul trait au milieu du bord commun');
		$this->assertEquals([2, 2], [$result['zones']['apart'] ?? NULL, $result['plot']['apart'] ?? NULL], 'deux bords à deux mètres l\'un de l\'autre gardent chacun leur trait');
		$this->assertEquals([0, 0], [$result['zones']['loose'] ?? NULL, $result['plot']['loose'] ?? NULL], 'un côté coupé finit sur le bord qu\'il rejoint, sans jour');
		$this->assertEquals(1, $result['half'] ?? NULL, 'un côté qui ne longe l\'autre que sur sa moitié se dessine sur le reste');

	}

	public function testCornersCloseAndDashesCountFromOneToTheNext(): void {

		$result = $this->run()['corners'] ?? [];

		$this->assertEquals(0, $result['open'] ?? NULL, 'chaque bout de segment connait son voisin, qui ferme le coin');
		$this->assertTrue(($result['jump'] ?? 1) < 1e-3, 'le compte des tirets continue d\'un segment au suivant sur le relief');
		$this->assertTrue(($result['ends'] ?? 1) < 1e-3, 'il va de zéro, à un coin, à la longueur du côté, au coin suivant');
		$this->assertEquals([TRUE, TRUE], $result['round'] ?? NULL, 'un contour rond, sans coin, fait un seul compte, qui se referme');

	}

	public function testTheLayerIsOffUntilTurnedOn(): void {

		$result = $this->run()['toggle'] ?? [];

		$this->assertEquals([FALSE, 'field-switch-off'], $result['start'] ?? NULL, 'éteint par défaut');
		$this->assertEquals([TRUE, 'field-switch-on', '1'], $result['on'] ?? NULL, 'la ligne l\'allume et le retient pour la structure et l\'utilisateur');
		$this->assertEquals([FALSE, 'field-switch-off', NULL], $result['off'] ?? NULL, 'le second clic l\'éteint et oublie le choix');
		$this->assertEquals([TRUE, 'field-switch-on'], $result['remembered'] ?? NULL, 'une scène remontée retrouve le calque allumé');
		$this->assertEquals([FALSE, 'field-switch-off'], $result['blocked'] ?? NULL, 'sans stockage, éteint');
		$this->assertEquals('map-scene-limits-shown-4087-12', $result['key'] ?? NULL, 'la clé porte la structure et l\'utilisateur');

	}

	private ?array $result = NULL;

	private function run(): array {

		if($this->result !== NULL) {
			return $this->result;
		}

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const THREE = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.module.min.js");

				const storage = new Map();
				const localStorage = {
					blocked: false,
					getItem(key) { if(this.blocked) { throw new Error("bloqué"); } return storage.get(key) ?? null; },
					setItem(key, value) { if(this.blocked) { throw new Error("bloqué"); } storage.set(key, value); },
					removeItem(key) { if(this.blocked) { throw new Error("bloqué"); } storage.delete(key); }
				};

				const document = { addEventListener: () => {}, createElement: () => ({ getContext: () => new Proxy({}, { get: () => () => ({}) }) }) };
				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneLimits.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const { MapSceneRelief, MapSceneDecor, MapSceneStroke, MapSceneLimits, ScenePlanGeometry } = vm.runInContext(source + "\n;({ MapSceneRelief, MapSceneDecor, MapSceneStroke, MapSceneLimits, ScenePlanGeometry })", vm.createContext({ window: {}, document, console, localStorage }));

				// Deux parcelles de 40 m sur 30 m, l\'une portant un jardin tracé et l\'autre un jardin qui l\'occupe
				const square = (x, n, w, d) => [{ x, n }, { x: x + w, n }, { x: x + w, n: n + d }, { x, n: n + d }];
				const geometry = {
					relief: null,
					zones: new Map([[1, square(-50, -20, 40, 30)], [2, square(10, -20, 40, 30)]]),
					plots: new Map([
						[11, { drawn: true, points: square(-45, -15, 20, 10) }],
						// En retrait de sa parcelle : sur son bord, il serait tu comme tout bord commun
						[12, { drawn: false, points: square(14, -16, 32, 22) }]
					])
				};

				const ground = (positions, a, b, lift) => MapSceneDecor.prototype.groundLine.call({ geometry }, positions, a, b, lift);
				const result = {};
				const limits = () => new MapSceneLimits({ THREE, geometry, ground, parent: new THREE.Group() });
				const shown = () => {
					const layer = limits();
					layer.mesh.visible = true;
					layer.draw();
					return layer;
				};

				// Les segments que le trait donne au nuanceur, les cernes à part
				const read = (mesh, casing = false) => {
					const { before, start, end, after, along, look } = mesh.geometry.attributes;
					const at = (attribute, i) => ({ x: attribute.getX(i), y: attribute.getY(i), n: -attribute.getZ(i) });
					return Array.from({ length: mesh.geometry.instanceCount }, (_, i) => ({ i, before: at(before, i), a: at(start, i), b: at(end, i), after: at(after, i), from: along.getX(i), to: along.getY(i), run: along.getZ(i), width: 2 * look.getX(i), casing: look.getY(i), dashed: look.getZ(i) < 1 })).filter(segment => (segment.casing > 0) === casing);
				};
				const sides = mesh => ({ zone: read(mesh).filter(({ dashed }) => dashed === false).length, plot: read(mesh).filter(({ dashed }) => dashed).length });
				const same = (p, q) => Math.hypot(p.x - q.x, p.y - q.y, p.n - q.n) < 1e-4;
				// Le plus grand écart à la levée, lu en vingt points de chaque segment
				const gap = mesh => Math.max(...read(mesh).flatMap(({ a, b }) => Array.from({ length: 21 }, (_, k) => {
					const p = { x: a.x + (b.x - a.x) * k / 20, y: a.y + (b.y - a.y) * k / 20, n: a.n + (b.n - a.n) * k / 20 };
					return Math.abs(p.y - (geometry.relief?.height(p.x, p.n) ?? 0) - .06);
				})));

				const flat = shown().mesh;
				result.flat = { sides: sides(flat), gap: gap(flat) };

				const [zone, plot] = [MapSceneStroke.ZONE, MapSceneStroke.PLOT].map(({ width }) => read(flat).find(segment => segment.width === width));
				const [under, over] = [read(flat, true), read(flat)];
				result.looks = {
					zone: { ...zone, casing: under.find(({ width }) => width === zone.width).casing },
					plot: { ...plot, casing: under.find(({ width }) => width === plot.width).casing },
					casingsFirst: Math.max(...under.map(({ i }) => i)) < Math.min(...over.map(({ i }) => i)),
					zonesLast: Math.max(...over.filter(({ dashed }) => dashed).map(({ i }) => i)) < Math.min(...over.filter(({ dashed }) => dashed === false).map(({ i }) => i))
				};

				// Deux contours au bord commun, à `space` mètres l\'un de l\'autre : combien de traits au milieu de ce bord, et combien de bouts
				// qui ne touchent rien
				const pair = (look, space, second = square(20 + space, 0, 20, 10)) => {
					const mesh = MapSceneStroke.mesh(THREE, null, 0);
					MapSceneStroke.draw(THREE, mesh, [{ look: MapSceneStroke.ZONE, points: square(0, 0, 20, 10) }, { look: MapSceneStroke[look], points: second }], ground);
					const segments = read(mesh);
					const far = (p, { a, b }) => ScenePlanGeometry.distanceToSegment(p, a, b);
					return {
						near: segments.filter(({ a, b }) => Math.abs(a.x - b.x) < 1 && Math.abs((a.x + b.x) / 2 - 20) < 3 && Math.min(a.n, b.n) < 5 && Math.max(a.n, b.n) > 5).length,
						loose: segments.reduce((sum, s) => sum + [s.a, s.b].filter(p => segments.every(t => t === s || far(p, t) > .01)).length, 0),
						segments
					};
				};
				const inside = space => square(space, 2, 20 - 2 * space, 6);
				const shared = (look, near, apart) => ({ near: near.near, loose: near.loose, apart: apart.near });
				result.shared = {
					zones: shared("ZONE", pair("ZONE", .3), pair("ZONE", 2)),
					plot: shared("PLOT", pair("PLOT", 0, inside(.3)), pair("PLOT", 0, inside(2))),
					// Le voisin commence au milieu du bord et le dépasse : le reste de son côté, de dix à quinze, se dessine seul
					half: pair("ZONE", 0, square(20.3, 5, 20, 10)).segments.filter(({ a, b }) => Math.abs(a.x - b.x) < 1 && Math.abs(a.x - 20.2) < .3 && Math.abs(Math.abs(a.n - b.n) - 5) < .01 && Math.min(a.n, b.n) > 9.9).length
				};

				// Une grille de 200 m au pas de 4 m, en creux et en bosses de quelques mètres, comme dans ReliefGround
				const relief = Object.create(MapSceneRelief.prototype);
				Object.assign(relief, { x0: -100, n0: -100, x1: 100, n1: 100, nx: 51, nn: 51, base: 0, plain: 0, contours: () => {} });
				relief.altitudes = Float32Array.from({ length: 51 * 51 }, (_, k) => 1.5 * Math.sin((k % 51) / 7) + Math.cos(Math.floor(k / 51) / 6));
				relief.lattice({ land: { islands: [{ plateau: [{ x: -20, n: -20 }, { x: 20, n: 10 }] }] } });
				geometry.relief = relief;

				const draped = shown();
				const cuts = [...geometry.zones.values()].flatMap(points => points.map((a, i) => relief.section(a, points[(i + 1) % points.length]).length - 1)).reduce((sum, count) => sum + count, 0);
				result.relief = { sides: sides(draped.mesh), cuts, gap: gap(draped.mesh) };

				// Les bouts sans voisin, puis le compte des tirets d\'un segment au suivant, et ce qu\'il vaut à chaque coin
				const all = read(draped.mesh);
				const follows = all.map(segment => all.find(next => next.dashed === segment.dashed && same(next.a, segment.b)));
				const rounded = MapSceneStroke.mesh(THREE, null, 0);
				const circle = Array.from({ length: 40 }, (_, i) => ({ x: 10 * Math.cos(i * Math.PI / 20), n: 10 * Math.sin(i * Math.PI / 20) }));
				MapSceneStroke.draw(THREE, rounded, [{ look: MapSceneStroke.PLOT, points: circle }], ground);
				const ring = read(rounded);
				const turn = circle.reduce((sum, p, i) => sum + Math.hypot(p.x - circle[(i + 1) % 40].x, p.n - circle[(i + 1) % 40].n), 0);
				result.corners = {
					open: all.filter((segment, i) => same(segment.before, segment.a) || same(segment.after, segment.b) || follows[i] === undefined || same(follows[i].before, segment.a) === false || same(segment.after, follows[i].b) === false).length,
					jump: Math.max(...all.map((segment, i) => (follows[i].from === 0) ? 0 : Math.abs(follows[i].from - segment.to))),
					ends: Math.max(...all.filter((_, i) => follows[i].from === 0).map(segment => Math.abs(segment.to - segment.run))),
					round: [ring.every(({ run }) => Math.abs(run - turn) < .01), Math.abs(Math.max(...ring.map(({ to }) => to)) - turn) < .01]
				};

				// Le sol descend partout de 1,5 m, comme sous un creux : le tracé refait le suit
				relief.heights = relief.heights.map(h => h - 1.5);
				draped.draw();
				result.carved = gap(draped.mesh);

				// Un creux fait pendant que le calque est éteint, puis le calque rallumé
				draped.toggle = { classList: { toggle: () => {} } };
				draped.show(false);
				const kept = draped.mesh.geometry;
				relief.heights = relief.heights.map(h => h - 1);
				draped.draw();
				result.asleep = [draped.mesh.geometry === kept, limits().mesh.geometry.attributes.start === undefined];
				draped.show(true);
				result.awake = gap(draped.mesh);

				// La ligne de la carte des calques
				const make = () => {
					const toggle = { classes: new Set(), classList: { toggle(name, on) { on ? toggle.classes.add(name) : toggle.classes.delete(name); } } };
					const row = { listeners: [], qs: () => toggle, addEventListener(type, listener) { this.listeners.push(listener); } };
					const card = { dataset: { structure: "4087", user: "12" } };
					const container = { qs: selector => (selector === "[data-scene-limits]") ? row : card };
					const scene = limits();
					scene.attach(container);
					const state = () => [scene.mesh.visible, [...toggle.classes][0]];
					return { scene, row, container, state };
				};

				const key = MapSceneLimits.key(make().container);
				const first = make();
				const toggle = { key, start: first.state() };
				first.row.listeners.forEach(listener => listener());
				toggle.on = [...first.state(), storage.get(key) ?? null];
				first.row.listeners.forEach(listener => listener());
				toggle.off = [...first.state(), storage.get(key) ?? null];
				first.row.listeners.forEach(listener => listener());
				toggle.remembered = make().state();
				localStorage.blocked = true;
				toggle.blocked = make().state();
				result.toggle = toggle;

				emit(result);
			})();
		';

		$this->result = $this->evalNode($script) ?? [];

		return $this->result;

	}

}
?>

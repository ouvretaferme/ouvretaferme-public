<?php
namespace map;

/**
 * Le trait du geste sur la scène (`static/js/sceneDecor.js`, `MapSceneStroke` et `MapSceneDecor.surround()`) : le tour d'un tracé
 * et celui d'une parcelle choisie prennent le trait des limites, un peu plus large, dans les couleurs que la pose lui donne. Le trait
 * est de quelques pixels à tout recul ; ce que le nuanceur en fait se juge à l'image, node ne le joue pas.
 *
 * Un tracé commencé que la carte des calques masque se termine et suit son calque (`MapSceneDecor.layersChanged()`).
 *
 * Éprouvé sous node, sur un décor qu'aucun écran n'attache, et pour les couleurs et les calques sur une page qui répond à tout. Aucune
 * écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=DecorStroke
 */
class DecorStrokeTest extends \Test {

	public function testTheChosenTourReadsAboveTheLimits(): void {

		$result = $this->run('
			const mesh = MapSceneStroke.mesh(THREE, new THREE.MeshBasicMaterial(), 5);
			decor.surround(mesh, square(8, 35));
			const { look, start } = mesh.geometry.attributes;
			const values = Array.from({ length: mesh.geometry.instanceCount }, (_, i) => ({ width: 2 * look.getX(i), casing: look.getY(i), dash: look.getZ(i), y: start.getY(i) }));
			emit({
				children: mesh.children.length,
				segments: values.length,
				chosen: values.at(-1),
				casing: values[0].casing,
				zone: MapSceneStroke.ZONE,
				lift: values.every(({ y }) => Math.abs(y - .06) < 1e-6)
			});
		');

		$this->assertEquals([0, 8], [$result['children'] ?? NULL, $result['segments'] ?? NULL], 'un seul maillage, un segment par côté pour le cerne et un pour le trait');
		$this->assertTrue(($result['chosen']['width'] ?? 0) > $result['zone']['width'] and ($result['chosen']['width'] ?? INF) <= 4, 'le tour choisi est plus large que celui d\'une parcelle, sans passer quatre pixels');
		$this->assertTrue(($result['casing'] ?? 0) >= 2 * $result['zone']['casing'], 'son cerne est deux fois celui d\'une parcelle, sans quoi le choix se perd dans le calque allumé');
		$this->assertEquals(1, $result['chosen']['dash'] ?? NULL, 'il est plein');
		$this->assertTrue($result['lift'] ?? NULL, 'il est au sol, à la levée du trait');

	}

	/**
	 * Le trait lit à chaque image combien de pixels de la page fait un mètre : sa largeur reste la même quand la vue zoome, sur un
	 * écran dense et dans une image d'une autre taille.
	 */
	public function testTheStrokeKeepsItsPixelsAtAnyZoom(): void {

		$result = $this->run('
			const mesh = MapSceneStroke.mesh(THREE, MapSceneStroke.material(THREE, "#ffffff", "#000000"), 5);
			const read = (height, ratio, zoom, target = null) => {
				mesh.onBeforeRender({ domElement: { height }, getPixelRatio: () => ratio, getRenderTarget: () => target }, null, { zoom, top: 100, bottom: -100 });
				const { uPixels, uSoft } = mesh.material.uniforms;
				return [uPixels.value, uSoft.value];
			};
			const ray = new THREE.Raycaster(new THREE.Vector3(.5, 0, 5), new THREE.Vector3(0, 0, -1));
			decor.surround(mesh, square(8, 35));
			emit({ near: read(800, 1, 4), far: read(800, 1, 1), dense: read(1600, 2, 4), image: read(800, 1, 4, { height: 400 }), hit: ray.intersectObject(mesh, true).length, culled: mesh.frustumCulled });
		');

		$this->assertEquals([16, 1], $result['near'] ?? NULL, 'seize pixels au mètre');
		$this->assertEquals([4, 1], $result['far'] ?? NULL, 'quatre fois moins au recul');
		$this->assertEquals([16, .5], $result['dense'] ?? NULL, 'un écran deux fois plus dense garde les pixels de la page et lisse sur un demi-pixel');
		$this->assertEquals([8, 1], $result['image'] ?? NULL, 'une image rendue à part suit sa propre hauteur');
		$this->assertEquals(0, $result['hit'] ?? NULL, 'le trait ne répond pas au pointeur, qui viserait à travers lui un rectangle d\'un mètre');
		$this->assertFalse($result['culled'] ?? NULL, 'il se dessine même quand ce rectangle sort de la vue');

	}

	public function testAStrokeRedrawnFreesItsFormerLine(): void {

		$result = $this->run('
			const mesh = MapSceneStroke.mesh(THREE, new THREE.MeshBasicMaterial(), 5);
			decor.surround(mesh, square(8, 35));

			let freed = 0;
			mesh.geometry.addEventListener("dispose", () => freed++);
			decor.surround(mesh, square(8, 35).slice(1));

			emit({ freed, segments: mesh.geometry.instanceCount });
		');

		$this->assertEquals([1, 6], [$result['freed'] ?? NULL, $result['segments'] ?? NULL], 'le trait redessiné libère son ancienne ligne et prend la neuve');

	}

	/**
	 * La pose attachée à une page qui répond à tout, dont la couleur du geste de la Carte est un cyan : ni l'aplat ni le trait ne la
	 * prennent, et le refus garde le rouge.
	 */
	public function testTheGestureIsLightAndTheRefusalRed(): void {

		$result = $this->run('
			decor.layers = any();
			screen();

			const hex = color => "#" + color.getHexString();
			const { allowed, refused, allowedLine, refusedLine } = decor.pads;
			const e = { def: {}, path: [], pad: { material: null }, bad: "bed" };
			decor.paintRefusal(e);
			const red = (e.pad.material === refusedLine);
			decor.paintRefusal(Object.assign(e, { bad: null }));
			emit({
				pads: [hex(allowed.color), hex(refused.color)],
				lines: [allowedLine, refusedLine].map(({ uniforms }) => [hex(uniforms.uLight.value), hex(uniforms.uDark.value)]),
				painted: [red, e.pad.material === allowedLine],
				chosen: decor.outline.material === allowedLine && decor.outline.visible === false
			});
		');

		$this->assertEquals(['#ffffff', '#b8432c'], $result['pads'] ?? NULL, 'l\'aplat clair, et rouge au refus');
		$this->assertEquals([['#ffffff', '#1d3b22'], ['#b8432c', '#ffffff']], $result['lines'] ?? NULL, 'le trait blanc cerné de vert sombre, et rouge cerné de blanc au refus');
		$this->assertEquals([TRUE, TRUE], $result['painted'] ?? NULL, 'un tracé refusé prend le trait rouge, et le rend quand il est accepté');
		$this->assertTrue($result['chosen'] ?? NULL, 'le tour d\'une parcelle choisie prend le même trait, caché tant que rien n\'est choisi');

	}

	/**
	 * Un chemin de deux points se trace au clic dans un calque ajouté, qui se masque : il s'enregistre et se masque avec lui. Il restait
	 * affiché, et choisi. Un autre calque se masque ensuite, et le chemin suivant reste.
	 */
	public function testATraceEndedByItsHiddenLayerGoesWithIt(): void {

		$result = $this->run('
			const { sent } = screen();
			const read = () => ({ sent: sent.splice(0), tracing: decor.tracing !== null, shown: decor.elements.map(e => e.root.visible), selected: decor.selected !== null, pads: decor.elements.map(e => e.pad.visible) });
			const trace = n => {
				decor.arm("chemin", null);
				decor.plot({ x: 0, n });
				decor.plot({ x: 10, n });
			};

			decor.layers.pick(3);
			trace(0);
			decor.layers.switch(3);
			const hidden = read();
			decor.layers.switch(3);
			const back = read();

			trace(20);
			decor.layers.switch(4);
			emit({ hidden, back, other: read() });
		');

		$this->assertEquals(['sent' => ['doCreate'], 'tracing' => FALSE, 'shown' => [FALSE], 'selected' => FALSE, 'pads' => [FALSE]], $result['hidden'] ?? NULL, 'le chemin terminé par le masquage s\'enregistre, se masque avec son calque et n\'est plus choisi');
		$this->assertEquals(['sent' => [], 'tracing' => FALSE, 'shown' => [TRUE], 'selected' => FALSE, 'pads' => [FALSE]], $result['back'] ?? NULL, 'il revient avec lui, sans être choisi');
		$this->assertEquals(['sent' => ['doCreate'], 'tracing' => FALSE, 'shown' => [TRUE, TRUE], 'selected' => TRUE, 'pads' => [FALSE, TRUE]], $result['other'] ?? NULL, 'celui que termine le masquage d\'un autre calque reste montré et choisi');

	}

	/**
	 * Un chemin repris par « Continuer » garde au masquage les points qu'on vient d'y poser, comme un chemin neuf : il les perdait. Un chemin
	 * d'un seul point, qui ne peut pas se terminer, s'abandonne avec son calque : il restait en main, et la suite se posait sans se voir. Le
	 * masquage d'un autre calque le laisse en main. Changer de calque actif, lui, abandonne un chemin même assez long.
	 */
	public function testAResumedTraceKeepsItsPointsAndAShortOneIsDropped(): void {

		$result = $this->run('
			const { sent } = screen();
			decor.layers.pick(3);
			const read = () => ({ sent: sent.splice(0), tracing: decor.tracing !== null, armed: decor.armed !== null, points: decor.elements.map(e => e.trace.length), shown: decor.elements.map(e => e.root.visible), selected: decor.selected !== null });

			decor.arm("chemin", null);
			decor.plot({ x: 0, n: 0 });
			decor.plot({ x: 10, n: 0 });
			decor.endTrace();
			sent.splice(0);
			decor.point = 1;
			decor.extend();
			decor.plot({ x: 20, n: 0 });
			decor.layers.switch(3);
			const resumed = read();
			decor.layers.switch(3);

			decor.arm("chemin", null);
			decor.plot({ x: 0, n: 20 });
			decor.layers.switch(4);
			const other = read();
			decor.layers.switch(3);
			const short = read();
			decor.layers.switch(3);

			decor.arm("chemin", null);
			decor.plot({ x: 0, n: 20 });
			decor.plot({ x: 10, n: 20 });
			decor.layers.pick(4);
			emit({ resumed, other, short, left: read() });
		');

		$this->assertEquals(['sent' => ['doUpdatePosition'], 'tracing' => FALSE, 'armed' => FALSE, 'points' => [3], 'shown' => [FALSE], 'selected' => FALSE], $result['resumed'] ?? NULL, 'le chemin repris s\'enregistre avec son point neuf, se masque et n\'est plus choisi');
		$this->assertEquals(['sent' => [], 'tracing' => TRUE, 'armed' => TRUE, 'points' => [3], 'shown' => [TRUE], 'selected' => FALSE], $result['other'] ?? NULL, 'le chemin d\'un point reste en main quand un autre calque se masque');
		$this->assertEquals(['sent' => [], 'tracing' => FALSE, 'armed' => FALSE, 'points' => [3], 'shown' => [FALSE], 'selected' => FALSE], $result['short'] ?? NULL, 'il s\'abandonne sans rien enregistrer quand le sien se masque');
		$this->assertEquals(['sent' => [], 'tracing' => FALSE, 'armed' => FALSE, 'points' => [3], 'shown' => [TRUE], 'selected' => FALSE], $result['left'] ?? NULL, 'le chemin de deux points s\'abandonne quand on change de calque actif');

	}

	/**
	 * Joue un scénario sous node avec les fichiers de la scène chargés comme le navigateur les charge, et three, sur un décor
	 * vide qu'aucun écran n'attache (`DecorWithoutScreen`), et rend ce qu'il émet. `screen()` l'attache à une page qui répond à tout, la pose
	 * ouverte : le pointeur y est le point du plan qu'il vise, et `sent` relève la route de chaque écriture, sans réponse du serveur.
	 */
	private function run(string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const THREE = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.module.min.js");
				const addons = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.BufferGeometryUtils.js");

				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const page = vm.createContext({ window: {}, document: { addEventListener: () => {} }, console, clearTimeout });
				const { MapSceneDecor, MapSceneStroke } = vm.runInContext(source + "\n;({ MapSceneDecor, MapSceneStroke })", page);
				const square = (wide, deep) => [{ x: 0, n: 0 }, { x: wide, n: 0 }, { x: wide, n: deep }, { x: 0, n: deep }];

				const decor = new MapSceneDecor({
					socle: { THREE, addons, figure: null, baked: null },
					plan: { center: [4.85, 45.75], terrain: { grass: "meadow", soil: "brown" }, zones: [], decor: [], layers: [{ id: 3, name: "Irrigation", type: "irrigation" }, { id: 4, name: "Goutte à goutte", type: "irrigation" }] },
					geometry: { beds: [], plots: new Map(), zones: new Map(), height: () => 0, relief: null },
					parent: new THREE.Group(),
					gradientMap: null,
					diameterLabel: null,
					changed: () => {},
					walked: () => {}
				});

				const any = () => new Proxy(function() {}, {
					get: (target, key) => (key === Symbol.toPrimitive) ? () => 0 : (key === Symbol.iterator) ? function* () {} : (key in target) ? target[key] : (target[key] = any()),
					set: (target, key, value) => { target[key] = value; return true; },
					apply: () => any(),
					construct: () => any()
				});
				const screen = () => {
					const tokens = { "--maptool-ring": "#22d3ee", "--maptool-danger": "#b8432c", "--maptool-ink": "#3b2a12" }, sent = [];
					Object.assign(page, { getComputedStyle: () => ({ getPropertyValue: name => tokens[name] ?? "" }), Lime: any(), matchMedia: any(), MutationObserver: any(), ResizeObserver: any(), SceneScroll: any(), queueMicrotask, setTimeout: () => 0 });
					Object.assign(page.window, { addEventListener: () => {} });
					page.document.createElement = () => any();
					decor.addons = { ...addons, CSS2DObject: class extends THREE.Object3D { constructor(element) { super(); this.element = element; } } };
					decor.attach({ container: any(), canvas: any(), camera: any(), controls: any(), crew: null, switched: () => {}, terrain: () => {}, zoneTerrain: () => {} });
					Object.assign(decor, { active: true, tracePoints: 200, pick: p => p, refusal: () => null, startRefusal: () => null, contacts: () => ({ islands: new Set([1]), bed: false, element: false }), showHandles: () => {}, placeTools: () => {}, send: route => { sent.push(route); return new Promise(() => {}); } });
					decor.sheet.dataset = { length: "{value} m" };
					return { sent };
				};

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

}
?>

<?php
namespace map;

/**
 * La terre d'une planche ou d'un jardin entier posée sur le relief de la scène (`static/js/scene.js`, `MapScene.bed()` et
 * `MapSceneRelief::sheet()`), éprouvée sous node telle que le navigateur charge le fichier : elle suit le sol dessiné à un
 * centimètre près, ne se coupe que là où ce sol plie, couvre toute la planche et ne laisse aucun jour. Un grand jardin n'essaie pas
 * chaque pli sur chaque morceau. Le sol dessiné se lit par `height()`, que `ReliefGroundTest` compare au maillage du sol.
 *
 * Aucune écriture, aucune base ouverte : chaque relief est écrit dans le scénario.
 *
 * Lancement : dev/test package=map file=ReliefSoil
 */
class ReliefSoilTest extends \Test {

	/**
	 * L'écart de la terre au sol, en mètres. La terre se pose cinq centimètres au-dessus du sol : elle ne passe pas sous l'herbe
	 */
	const float GAP = .01;

	/**
	 * Une planche sur une pente régulière tient en deux triangles, quelle que soit sa longueur.
	 */
	public function testARegularSlopeIsNotCut(): void {

		$result = $this->run('
			const slope = relief((x, n) => .08 * x + .03 * n);
			emit([20, 160].map(length => look(slope, bed(length, 1.5, .4))));
		');

		$this->assertEquals([2, 2], array_column($result, 'triangles'), 'triangles d\'une planche de 20 m et d\'une de 160 m');
		$this->assertTrue(max(array_column($result, 'gap')) < .0001, 'la terre est dans la pente : '.json_encode(array_column($result, 'gap')));

	}

	/**
	 * Une bosse se suit, et ne coupe la planche qu'à sa place. Un jardin entier la suit aussi quand elle tient toute au milieu de lui.
	 */
	public function testABumpIsCutWhereItStands(): void {

		$result = $this->run('
			const bump = relief((x, n) => .08 * x + 1.5 * Math.max(0, 1 - Math.hypot(x, n) / 10));
			const found = look(bump, bed(160, 1.5, .4));
			emit({ ...found, cuts: found.cuts.map(({ x, n }) => Math.hypot(x, n)), garden: look(bump, bed(80, 50, .4)).gap });
		');

		$this->assertTrue(count($result['cuts']) > 4, 'la bosse coupe la planche');
		$this->assertTrue(max($result['cuts']) < 20, 'aucune coupe à plus de 20 m du milieu de la bosse, qui en a 10 de rayon : '.json_encode(max($result['cuts'])));
		$this->assertTrue($result['gap'] <= self::GAP, 'écart au sol : '.$result['gap']);
		$this->assertTrue($result['garden'] <= self::GAP, 'écart au sol du jardin entier : '.$result['garden']);

	}

	/**
	 * Sur un sol qui ondule partout, sous des planches de toutes les directions et des jardins au contour creux, tracés dans un sens ou
	 * dans l'autre : la terre suit le sol, couvre tout le contour, se tourne vers le ciel et ne s'ouvre nulle part.
	 */
	public function testTheSoilFollowsTheGroundWithoutAGap(): void {

		$result = $this->run('
			const shaped = outline => ({ ...bed(60, 40, 0), outline });
			const hollow = [{ x: -40, n: -30 }, { x: 35, n: -20 }, { x: 5, n: 5 }, { x: 30, n: 35 }, { x: -45, n: 25 }, { x: -15, n: 0 }];

			emit(Object.fromEntries([
				...[0, .4, Math.PI / 4, 1.2, Math.PI / 2, 2.6].map(turn => ["planche tournée de " + turn.toFixed(1), bed(160, 1.5, turn)]),
				["planche courte", bed(14, .8, 1.2)],
				["planche tracée dans l\'autre sens", shaped([...bed(80, 1.5, .4).outline].reverse())],
				["planche entre deux plis du sol", shaped([{ x: -40, n: 0 }, { x: 40, n: 0 }, { x: 40, n: 4 }, { x: -40, n: 4 }])],
				["jardin", bed(80, 50, .3)],
				["jardin creux", shaped(hollow)],
				["jardin creux tracé dans l\'autre sens", shaped([...hollow].reverse())]
			].map(([name, bed]) => [name, look(waves, bed)])));
		');

		$this->assertEquals(12, count($result), 'chaque terre est regardée');

		foreach($result as $name => $soil) {
			$this->assertTrue($soil['triangles'] > 2, $name.' : le sol la coupe');
			$this->assertTrue($soil['gap'] <= self::GAP, $name.' : écart au sol de '.$soil['gap'].' m');
			$this->assertTrue(abs($soil['area'] - $soil['wanted']) < .001 * $soil['wanted'], $name.' : '.$soil['area'].' m² pour '.$soil['wanted']);
			$this->assertEquals(0, $soil['down'], $name.' : triangles tournés vers le sol, que la scène ne dessine pas');
			$this->assertEquals(0, $soil['hidden'], $name.' : triangles dont la normale ne regarde pas le ciel, que le nuanceur écarte');
			$this->assertEquals(0, $soil['open'], $name.' : bords ouverts entre deux triangles');
		}

	}

	/**
	 * La terre pèse selon la longueur de la planche, et non selon son carré : c'est ce qui tient une grande structure sous le plafond
	 * de triangles de la scène.
	 */
	public function testALongBedWeighsAsItsLength(): void {

		$result = $this->run('emit([40, 80, 160].map(length => look(waves, bed(length, 1.5, .4)).triangles));');

		$this->assertTrue($result[0] > 10, 'le sol coupe la plus courte : '.json_encode($result));
		$this->assertTrue($result[1] < 2.6 * $result[0] and $result[2] < 2.6 * $result[1], 'une planche deux fois plus longue ne pèse pas plus de deux fois et demie : '.json_encode($result));

	}

	/**
	 * Un grand jardin d'un seul tenant se coupe le long de beaucoup de plis, en beaucoup de morceaux. Quand chaque pli essaie chaque sommet
	 * de chaque morceau, le nombre d'essais grandit comme le carré du jardin. Ces essais se comptent ici, leur durée non.
	 */
	public function testALargeGardenDoesNotTryEveryFoldOnEveryPiece(): void {

		$result = $this->run('
			const { side } = MapSceneRelief;
			let tried = 0;
			MapSceneRelief.side = (...values) => {
				tried++;
				return side(...values);
			};
			emit([[70, 60], [140, 120]].map(([length, width]) => {
				tried = 0;
				const triangles = soil(waves, bed(length, width, .3)).attributes.position.count / 3;
				return { triangles, tried };
			}));
		');

		[$small, $large] = $result;

		$this->assertTrue($small['triangles'] > 300 and $large['triangles'] > 3 * $small['triangles'], 'le sol coupe les deux jardins en beaucoup de morceaux : '.json_encode($result));
		$this->assertTrue($large['tried'] < 5 * $small['tried'], 'un jardin quatre fois plus grand ne demande pas plus de cinq fois les essais : '.json_encode($result));

	}

	/**
	 * Chaque sommet que la coupe ajoute sait où il est dans sa planche : le nuanceur y lit le bord que l'herbe grignote.
	 */
	public function testEveryCutKnowsItsPlaceInTheBed(): void {

		$result = $this->run('
			const placed = bed(160, 1.5, .4);
			const { position, bedEdge, bedSize } = soil(waves, placed).attributes;
			const { origin, u, w } = placed;
			const errors = Array.from({ length: position.count }, (_, i) => {
				const [along, across] = [bedEdge.getX(i), bedEdge.getY(i)];
				return Math.hypot(origin.x + u.x * along + w.x * across - position.getX(i), origin.n + u.n * along + w.n * across + position.getZ(i));
			});
			emit({ count: position.count, error: Math.max(...errors), sizes: [...new Set(Array.from({ length: position.count }, (_, i) => bedSize.getX(i) + " " + bedSize.getY(i)))] });
		');

		$this->assertTrue($result['count'] > 6, 'des sommets sont ajoutés');
		$this->assertTrue($result['error'] < .001, 'écart entre la place écrite et la place posée : '.$result['error']);
		$this->assertEquals(['160 1.5'], $result['sizes'], 'la taille de la planche, la même partout');

	}

	/**
	 * Charge la scène et joue un scénario, qui dispose de :
	 * - `relief(altitude)`, un sol de 240 m de côté dessiné tous les 4 m, d'altitude `altitude(x, n)`, et `waves`, un qui ondule partout ;
	 * - `bed(length, width, turn)`, une planche au milieu du sol, tournée de `turn` radians, et `soil(relief, bed)`, sa terre ;
	 * - `look(relief, bed)`, ce que cette terre montre : ses `triangles`, son plus grand écart au sol `gap`, son aire `area` pour celle
	 *   du contour `wanted`, ses triangles `down` tournés vers le sol, ceux `hidden` que le nuanceur écarte sur leur normale, ses bords
	 *   `open` qu'un seul triangle tient ailleurs que sur le contour, et les sommets `cuts` que la coupe ajoute.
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

				globalThis.window = {};
				globalThis.document = { addEventListener: () => {}, createElement: () => ({ getContext: () => new Proxy({}, { get: () => () => ({}) }) }) };
				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const { MapScene, MapSceneRelief, ScenePlanGeometry } = vm.runInThisContext(source + "\n;({ MapScene, MapSceneRelief, ScenePlanGeometry })");

				const relief = altitude => {
					const made = Object.create(MapSceneRelief.prototype);
					Object.assign(made, { x0: -120, n0: -120, x1: 120, n1: 120, nx: 61, nn: 61, base: 0, plain: 0, contours: () => {} });
					made.altitudes = Float64Array.from({ length: 61 * 61 }, (_, k) => altitude(k % 61 * 4 - 120, Math.floor(k / 61) * 4 - 120));
					made.lattice({ land: { islands: [{ plateau: [{ x: -110, n: -110 }, { x: 110, n: 110 }] }] } });
					return made;
				};
				const waves = relief((x, n) => 2 * Math.sin((x + .6 * n) / 9) + 1.5 * Math.cos(n / 11) * Math.sin(x / 13));

				const bed = (length, width, turn) => {
					const u = { x: Math.cos(turn), n: Math.sin(turn) }, w = { x: -u.n, n: u.x };
					const at = (along, across) => ({ x: u.x * along + w.x * across, n: u.n * along + w.n * across });
					return { id: 1, origin: at(-length / 2, -width / 2), u, w, length, width, outline: [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([a, b]) => at(a * length / 2, b * width / 2)) };
				};
				const soil = (relief, bed) => MapScene.bed(THREE, { relief }, bed, bed.outline);

				const look = (relief, bed) => {

					const { position, normal } = soil(relief, bed).attributes;
					const edges = new Map(), cuts = [];
					const at = i => ({ x: position.getX(i), n: -position.getZ(i), y: position.getY(i) - MapScene.BED_HEIGHT });
					const away = p => Math.min(...bed.outline.map((a, i) => ScenePlanGeometry.distanceToSegment(p, a, bed.outline[(i + 1) % bed.outline.length])));
					let gap = 0, area = 0, down = 0, hidden = 0;

					for(let i = 0; i < position.count; i += 3) {

						const [a, b, c] = [at(i), at(i + 1), at(i + 2)];
						const twice = (b.x - a.x) * (c.n - a.n) - (b.n - a.n) * (c.x - a.x);
						area += Math.abs(twice) / 2;
						down += (twice <= 0) ? 1 : 0;
						// Le seuil sous lequel le nuanceur de la terre ne dessine pas un pixel (`vBedUp`)
						hidden += [i, i + 1, i + 2].some(k => normal.getY(k) < .5) ? 1 : 0;

						// Un point tous les vingt-cinq centimètres au plus, et jusqu\'aux bords du triangle
						const steps = Math.ceil(Math.max(Math.hypot(a.x - b.x, a.n - b.n), Math.hypot(b.x - c.x, b.n - c.n), Math.hypot(c.x - a.x, c.n - a.n)) / .25);
						for(let s = 0; s <= steps; s++) {
							for(let t = 0; t <= steps - s; t++) {
								const point = key => (a[key] * s + b[key] * t + c[key] * (steps - s - t)) / steps;
								gap = Math.max(gap, Math.abs(point("y") - relief.height(point("x"), point("n"))));
							}
						}

						// Un bord partagé se parcourt une fois dans chaque sens, d\'un sommet au même sommet
						[[a, b], [b, c], [c, a]].forEach(([p, q]) => {
							const [way, back] = [[p, q], [q, p]].map(ends => JSON.stringify(ends));
							edges.has(back) ? edges.delete(back) : edges.set(way, { x: (p.x + q.x) / 2, n: (p.n + q.n) / 2 });
						});

						cuts.push(...[a, b, c].filter(p => bed.outline.every(corner => Math.hypot(corner.x - p.x, corner.n - p.n) > .01)));

					}

					return { triangles: position.count / 3, gap, area, wanted: ScenePlanGeometry.area(bed.outline), down, hidden, open: [...edges.values()].filter(p => away(p) > .002).length, cuts };

				};

				'.$scenario.'
			})();
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve la terre des planches sur le relief du plan 3D');

	}

}
?>

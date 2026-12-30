<?php
namespace scene;

/**
 * Une forme éclaircie (`crop.thinned()`) remplace un pied vu de loin, quand la scène porte plus de triangles qu'elle n'en peut dessiner.
 * Elle a peu de triangles, et le pied garde ce qui se voit à cette distance : ce qu'il couvre de terre, sa teinte et sa hauteur. Sans
 * quoi un champ blanchirait, ou laisserait voir sa terre, au moment où l'on recule.
 *
 * Toutes les formes du catalogue passent, nues, fleuries, cueillies et fruits compris, à la moitié, au huitième et au trente-deuxième de
 * leurs triangles, jamais sous neuf : les crans extrêmes et celui du milieu de `MapSceneDetail` (production/map/static/js/scene.js). La couverture, la teinte
 * et la hauteur se lisent sur une image de chaque forme à la proportion de son pied, prise de quatre côtés qui ne sont pas ceux d'où le
 * calcul la regarde. Ce que le calcul rend se compare aussi à l'octet, sur un pied écrit dans le test. Un champ entier, fruits posés compris, se regarde dans `map\SceneDetailTest`.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=scene file=Thinned
 */
class ThinnedTest extends \Test {

	const array SHARES = ['1/2', '1/8', '1/32'];

	/**
	 * Ce que chaque forme garde de la terre qu'elle couvrait et de sa hauteur. Deux branches d'un pied nu valent un seul triangle, et un
	 * pied dressé en prend de plus hauts : ce qui dépasse la forme pleine a donc sa borne aussi.
	 */
	const array COVERED = [.7, 1.2];
	const array TALL = [.7, 1.5];

	/**
	 * Au plus d'écart de teinte d'un pied seul, sur 255, à chaque part : au dernier cran, neuf triangles ne rendent plus chaque couleur.
	 */
	const array TINTED = ['1/2' => 16, '1/8' => 32, '1/32' => 45];

	/**
	 * L'empreinte des formes de `testAShapeIsTheSameToTheByte()`, telles que le premier calcul les a rendues
	 */
	const string MADE = '0c737112fb2de254f0501217c39ccbe2';

	public function testAThinnedShapeIsLightAndStaysInItsBox(): void {

		foreach($this->shapes() as $share => $rows) {

			$this->assertTrue(count($rows) > 200, $share.' : toutes les formes du catalogue passent ('.count($rows).')');

			// La scène compte une forme éclaircie avant qu'elle ne soit faite : un triangle de plus par pied lui ferait passer son plafond
			$this->assertEquals([], $this->names($rows, fn(array $row) => $row['kept'] > $row['asked']), $share.' : formes qui gardent plus de triangles que demandé');
			$this->assertEquals([], $this->names($rows, fn(array $row) => $row['kept'] < 1 or $row['broken']), $share.' : formes vides, ou aux coordonnées illisibles');
			$this->assertEquals([], $this->names($rows, fn(array $row) => $row['out'] > 1e-5), $share.' : formes qui sortent de leur boite');
			$this->assertEquals([], $this->names($rows, fn(array $row) => $row['attributes'] === FALSE), $share.' : formes qui perdent un attribut que le matériau lit');

		}

	}

	public function testAThinnedShapeLooksTheSameFromAfar(): void {

		foreach($this->shapes() as $share => $rows) {

			$this->assertEquals([], $this->names($rows, fn(array $row) => $row['covered'] < self::COVERED[0] or $row['covered'] > self::COVERED[1]), $share.' : formes qui ne couvrent plus la même terre');
			$this->assertEquals([], $this->names($rows, fn(array $row) => $row['tall'] < self::TALL[0] or $row['tall'] > self::TALL[1]), $share.' : formes étêtées ou montées');
			$this->assertEquals([], $this->names($rows, fn(array $row) => $row['tinted'] > self::TINTED[$share]), $share.' : formes d\'une autre teinte');

		}

	}

	/**
	 * La lecture de l'année attend ces formes, et leur calcul se refait pour aller plus vite : aucune ne doit y changer d'un octet. Un pied de
	 * trois cents triangles, toujours les mêmes, se regarde seul puis dans une nappe où ses voisins le cachent, écrasé, droit et dressé. Un sur
	 * dix y est en double, d'une autre couleur : l'arrondi de leur distance dit seul lequel se voit, comme pour les sarments et les fils de la
	 * vigne, faits dans le même plan.
	 */
	public function testAShapeIsTheSameToTheByte(): void {

		$result = NodeTest::run($this, '
			const directory = "file://" + '.json_encode(LIME_DIRECTORY.'/base/scene').';
			require("node:module").register(directory + "/bake/resolve.mjs");

			(async () => {
				const { createHash } = await import("node:crypto");
				const load = name => import(directory + "/static/js/" + name + ".js");
				const THREE = await import(directory + "/static/lib/three-0.170.0.module.min.js");
				const addons = await import(directory + "/static/lib/three-0.170.0.BufferGeometryUtils.js");
				const { sceneBuildModel } = await load("model");
				const { sceneCreateGeometry } = await load("geometry");
				const { sceneCreateCrop } = await load("crop");
				const crop = sceneCreateCrop(THREE, addons, sceneCreateGeometry(THREE, addons), sceneBuildModel, () => false);

				// Un tirage entier, le même sur tous les postes
				let seed = 7;
				const draw = () => (seed = seed * 48271 % 2147483647) % 1000 / 1000;

				const position = [], color = [];
				const add = (corners, paint) => corners.forEach(corner => {
					position.push(...corner);
					color.push(...paint);
				});
				for(let i = 0; i < 300; i++) {
					const [x, y, z] = [draw() * .8 - .4, draw() * .9, draw() * .8 - .4];
					const corners = Array.from({ length: 3 }, () => [x + draw() * .2 - .1, y + draw() * .1, z + draw() * .2 - .1]);
					add(corners, [[.2, .5, .1], [.8, .3, .1], [.4, .4, .2]][i % 7 % 3]);
					if(i % 10 === 0) {
						add([...corners].reverse(), [.7, .2, .5]);
					}
				}
				const foot = new THREE.BufferGeometry();
				foot.setAttribute("position", new THREE.Float32BufferAttribute(position, 3));
				foot.setAttribute("color", new THREE.Float32BufferAttribute(color, 3));

				const field = Array.from({ length: 12 }, (_, i) => ({ x: i % 4 * .6, z: Math.floor(i / 4) * .5, turn: i * .7, wide: 1 - i * .02, tall: 1 + i * .03 }));
				const hash = createHash("md5"), counts = [];

				for(const rise of [.4, 1, 2.3]) {
					for(const kept of [9, 40, 150]) {
						for(const feet of [null, field.map(place => ({ ...place, tall: place.tall * rise }))]) {
							const made = crop.thinned(foot, kept, rise, feet);
							counts.push(made.attributes.position.count / 3);
							for(const { array } of Object.values(made.attributes)) {
								hash.update(Buffer.from(array.buffer, array.byteOffset, array.byteLength));
							}
						}
					}
				}

				return { counts, made: hash.digest("hex") };

			})().then(result => process.stdout.write(JSON.stringify(result)));
		', 'ce test éprouve une forme éclaircie du socle 3D');

		$this->assertEquals(18, count($result['counts'] ?? []), 'chaque forme est faite');
		$this->assertTrue(min($result['counts'] ?? [0]) > 0 and max($result['counts'] ?? [0]) > 100, 'elles portent des triangles : '.json_encode($result['counts'] ?? []));
		$this->assertEquals(self::MADE, $result['made'] ?? NULL, 'empreinte des formes');

	}

	private function names(array $rows, \Closure $wrong): array {
		return array_column(array_filter($rows, $wrong), 'name');
	}

	/**
	 * Toutes les formes du catalogue à chaque part, une ligne par forme.
	 */
	private function shapes(): array {

		$rows = NodeTest::run($this, '
			const directory = "file://" + '.json_encode(LIME_DIRECTORY.'/base/scene').';

			// Les crochets de la cuisson font lire en modules ES les .js du package, qu\'aucun package.json ne déclare tels
			require("node:module").register(directory + "/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const load = name => import(directory + "/static/js/" + name + ".js");
				const json = file => JSON.parse(readFileSync(new URL(directory + "/" + file), "utf8"));
				const THREE = await import(directory + "/static/lib/three-0.170.0.module.min.js");
				const addons = await import(directory + "/static/lib/three-0.170.0.BufferGeometryUtils.js");
				const { sceneBuildModel } = await load("model");
				const { sceneCreateGeometry } = await load("geometry");
				const { sceneCreateSpecies } = await load("species");
				const { sceneCreateCrop } = await load("crop");
				const { sceneCreateFruit } = await load("fruit");

				const bin = readFileSync(new URL(directory + "/static/model/models.bin"));
				const baked = { index: json("static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const species = sceneCreateSpecies({ species: json("model/species.json"), alias: json("model/alias.json") });
				const geometry = sceneCreateGeometry(THREE, addons);
				const crop = sceneCreateCrop(THREE, addons, geometry, sceneBuildModel, species.woody);
				const fruit = sceneCreateFruit(THREE, geometry, species.woody);

				// Une image de 64 points de côté : le point le plus proche de l\'œil y donne sa couleur
				const SIDE = 64;
				const see = (shape, turn, slant, rise) => {
					const flat = shape.index ? shape.toNonIndexed() : shape;
					const { position, color } = flat.attributes;
					const lines = Math.ceil(SIDE * (.6 + rise / 2.4));
					const near = new Float32Array(SIDE * lines).fill(-Infinity), seen = new Int32Array(SIDE * lines).fill(-1);
					const corner = i => {
						const x = position.getX(i), y = position.getY(i) * rise, z = position.getZ(i), away = x * Math.cos(turn) + z * Math.sin(turn);
						return [
							(.5 + (z * Math.cos(turn) - x * Math.sin(turn)) / 2.4) * SIDE,
							(.3 + (y * Math.cos(slant) - away * Math.sin(slant)) / 2.4) * SIDE,
							y * Math.sin(slant) + away * Math.cos(slant)
						];
					};
					for(let i = 0; i < position.count; i += 3) {
						const [a, b, c] = [corner(i), corner(i + 1), corner(i + 2)];
						const whole = (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]);
						if(whole === 0) {
							continue;
						}
						for(let v = Math.max(0, Math.floor(Math.min(a[1], b[1], c[1]))); v < Math.min(lines, Math.max(a[1], b[1], c[1])); v++) {
							for(let u = Math.max(0, Math.floor(Math.min(a[0], b[0], c[0]))); u < Math.min(SIDE, Math.max(a[0], b[0], c[0])); u++) {
								const x = u + .5, y = v + .5;
								const s = ((b[0] - x) * (c[1] - y) - (b[1] - y) * (c[0] - x)) / whole;
								const t = ((c[0] - x) * (a[1] - y) - (c[1] - y) * (a[0] - x)) / whole;
								const depth = s * a[2] + t * b[2] + (1 - s - t) * c[2];
								if(s >= 0 && t >= 0 && s + t <= 1 && depth > near[v * SIDE + u]) {
									near[v * SIDE + u] = depth;
									seen[v * SIDE + u] = i;
								}
							}
						}
					}
					const points = [...seen].filter(i => i !== -1);
					return {
						count: points.length,
						color: [0, 1, 2].map(k => 255 * Math.sqrt(points.reduce((sum, i) => sum + color.array[i * 3 + k], 0) / points.length)),
						top: Math.floor(Math.max(...[...seen.keys()].filter(at => seen[at] !== -1)) / SIDE) - .3 * SIDE
					};
				};

				// Chaque forme avec la hauteur de son pied, en part de son emprise : un fruit posé est à peu près aussi haut que large
				const forms = [...fruit.shapes()].map(([name, shape]) => ["fruit " + name, shape, 1]);
				for(const [slug, model] of crop.models(baked, species.list)) {
					for(const [kind, variant] of [["", model], [" nu", model.bare], [" en feuilles", model.leaves], [" cueilli", model.picked], [" en fruits", model.dressed], [" en fruits seuls", model.dressed?.fruits]]) {
						if(variant) {
							forms.push([slug + kind, variant.geometry, variant.h / variant.d]);
						}
					}
				}

				const SIDES = [[.3, .6], [1.9, .9], [3.5, .5], [5.1, .75]];
				const mean = values => values.reduce((sum, value) => sum + value, 0) / values.length;
				const count = shape => (shape.index ? shape.index.count : shape.attributes.position.count) / 3;
				const result = {};

				for(const share of '.json_encode(self::SHARES).') {

					const [over, under] = share.split("/").map(Number);

					result[share] = forms.map(([name, shape, rise]) => {

						const asked = Math.max(9, Math.round(count(shape) * over / under)), thin = crop.thinned(shape, asked, rise);
						const box = new THREE.Box3().setFromBufferAttribute(shape.attributes.position), thinBox = new THREE.Box3().setFromBufferAttribute(thin.attributes.position);
						const views = SIDES.map(([turn, slant]) => [see(shape, turn, slant, rise), see(thin, turn, slant, rise)]);

						return {
							name, asked: Math.min(asked, count(shape)), kept: count(thin),
							broken: thin.attributes.position.array.some(value => Number.isFinite(value) === false),
							out: Math.max(...["x", "y", "z"].flatMap(axis => [box.min[axis] - thinBox.min[axis], thinBox.max[axis] - box.max[axis]])),
							attributes: Object.keys(shape.attributes).every(key => thin.attributes[key]?.count === thin.attributes.position.count),
							covered: mean(views.map(([before, after]) => after.count / before.count)),
							tinted: mean(views.map(([before, after]) => Math.hypot(...before.color.map((value, k) => value - after.color[k])))),
							tall: mean(views.map(([before, after]) => after.top / before.top))
						};

					});

				}

				return result;

			})().then(result => process.stdout.write(JSON.stringify(result)));
		', 'ce test éprouve une forme éclaircie du socle 3D');

		$this->assertEquals(self::SHARES, array_keys($rows), 'chaque part est mesurée');

		return $rows;

	}

}
?>

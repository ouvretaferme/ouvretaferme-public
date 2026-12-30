<?php
namespace map;

/**
 * Les fruits au sol du plan 3D (`static/js/scene.js`, `MapSceneCrops.plant()`), éprouvés sous node tels que le navigateur charge les
 * fichiers : chacun tombe sur la part de planche de sa série, telle que le plan la dessine. La scène donne à `fruit.place()` les bords de la
 * planche vus de chaque pied (`bed`) : sans eux, ou comptés depuis l'autre bord, une courge se dessine sur la planche voisine, où
 * elle fait croire à la série. Ce que le socle en fait à chaque largeur est dans `base/scene/test/BedFit.t.php`.
 *
 * Une butternut et un potimarron sont des courges au nom près : la sorte que le plan donne à leur culture (`kind`) choisit leur fruit,
 * et sans elle leur planche porte des courges orange.
 *
 * Une plante couchée le long de son rang (courge) s'y pose dans les deux sens, tirés au sort : dans un seul, deux pieds voisins se
 * lisent comme une copie. Un palissage (vigne) garde son sens, qui est celui de ses poteaux et de ses fils.
 *
 * Sur un versant, un fruit suit la pente comme son pied : celui qui est couché loin du collet ne s'enfonce ni ne flotte, celui qui
 * est porté haut reste à la même hauteur au-dessus du sol. Le même plan se monte à plat et sur un relief de l'IGN tout en pente
 * droite, où chaque point monte de la hauteur du sol sous lui, et de rien d'autre.
 *
 * Un fruit posé le reste jusqu'à la récolte, pendant que son pied grandit : sur une série d'un mètre, il disparaitrait le jour où il ne
 * tient plus dans la part de sa série. Le plan donne pour cela à `fruit.place()` la taille du pied adulte (`adult`).
 *
 * Aucune écriture, aucune base ouverte : le plan est écrit dans le scénario, le rendu, le document et les textes sont des
 * doublures.
 *
 * Lancement : dev/test package=map file=SceneGroundFruits
 */
class SceneGroundFruitsTest extends \Test {

	/**
	 * Ce qu'une pointe de fruit peut dépasser, en mètres, comme dans `BedFit.t.php`.
	 */
	const float TOLERANCE = .01;

	/**
	 * La pente du versant, en décimètres d'un point de l'IGN au suivant, vers l'est puis vers le nord : le long des rangs, puis en
	 * travers des planches. Un point tous les quatre mètres environ, soit 12 %.
	 */
	const array SLOPES = ['le long des rangs' => [4, 3], 'en travers des planches' => [-3, 4]];

	/**
	 * Les jours où le plan se lit sur le versant, l'un après l'autre dans la même scène : une récolte, le même jour encore, une
	 * récolte qui a retiré des pieds, et retour.
	 */
	const array DAYS = ['2026-09-03', '2026-09-03', '2026-09-17', '2026-09-03'];

	/**
	 * Ce que le plan montre chacun de ces jours : les fruits couchés au sol, ceux que portent la tomate sous son abri (boule), le
	 * pommier et la vigne (gousse), leurs pieds, et les buttes de la pomme de terre.
	 */
	const array PIECES = ['fruits courge', 'fruits butternut', 'fruits potimarron', 'fruits pasteque', 'fruits patate', 'fruits boule', 'fruits gousse', 'pieds courge', 'pieds tomate', 'pieds pomme', 'pieds vigne', 'buttes'];

	private ?array $result = NULL;

	public function testGroundFruitsLieOnTheBedOfTheirSeries(): void {

		$result = $this->run();

		$this->assertTrue(($result['backward']['reversed'] ?? 0) > ($result['forward']['reversed'] ?? INF), 'des planches suivent un rang tracé à rebours');

		foreach(['forward' => 'aucune planche tracée', 'backward' => 'rang tracé à rebours'] as $row => $label) {

			foreach(['courge', 'butternut', 'potimarron', 'patate', 'pasteque'] as $shape) {

				['fruits' => $fruits, 'outside' => $outside] = $result[$row]['shapes'][$shape] ?? ['fruits' => 0, 'outside' => INF];

				$this->assertTrue($fruits > 0, 'des fruits sont posés : '.$shape.', '.$label);
				$this->assertTrue($outside <= self::TOLERANCE, 'les fruits restent sur la part de planche de leur série (bed et kind, MapSceneCrops) : '.$shape.', '.$label.', '.round($outside * 100, 1).' cm dehors');

			}

		}

	}

	public function testLyingPlantsTurnAroundOnTheirRow(): void {

		$turned = $this->run()['forward']['turned'] ?? [];

		$this->assertTrue(($turned['courge'] ?? 0) > .25, 'un quart au moins des pieds de courge vont dans l\'autre sens que leurs voisins (rotation, MapSceneCrops.plant()) : '.round(($turned['courge'] ?? 0) * 100).' %');
		$this->assertTrue(($turned['vigne'] ?? INF) === 0, 'les pieds de vigne suivent tous le même sens, celui de leur palissage (rotation, MapSceneCrops.plant())');

	}

	public function testFruitsFollowTheSlope(): void {

		$slopes = $this->run()['slopes'] ?? [];

		$this->assertEquals(array_keys(self::SLOPES), array_keys($slopes), 'le plan se monte sur chaque versant');

		foreach($slopes as $slope => $days) {

			$this->assertEquals(count(self::DAYS), count($days), 'le plan se lit chaque jour, '.$slope);
			$this->assertTrue(($days[2]['pieces']['fruits patate'] ?? INF) < ($days[0]['pieces']['fruits patate'] ?? 0), 'une récolte retire des fruits, et le plan les repose, '.$slope);

			foreach($days as $rank => ['pieces' => $pieces, 'climb' => $climb, 'gaps' => $gaps]) {

				$when = $slope.', '.self::DAYS[$rank].', lecture '.($rank + 1);

				$this->assertTrue($climb > 2, 'les planches montent d\'un bout à l\'autre du plan, '.$when);

				foreach(self::PIECES as $name) {
					$this->assertTrue(($pieces[$name] ?? 0) > 0, 'des fruits couchés ou portés, des pieds et des buttes sont posés : '.$name.', '.$when);
				}

				foreach($gaps as $name => ['sunk' => $sunk, 'floating' => $floating]) {
					$this->assertTrue($sunk <= self::TOLERANCE and $floating <= self::TOLERANCE, 'chaque point suit le sol sous lui (lean(), MapSceneCrops.render()) : '.$name.', '.$when.', enfoncé de '.round($sunk * 100, 1).' cm, flottant de '.round($floating * 100, 1).' cm');
				}

			}

		}

	}

	public function testFruitsStayWhileTheirPlantGrows(): void {

		$counts = $this->run()['growing'] ?? [];

		$this->assertEquals(['piment', 'physalis'], array_keys($counts), 'le plan porte des séries d\'un mètre de chaque espèce');

		foreach($counts as $slug => $days) {

			$borne = array_values(array_filter($days));

			$this->assertTrue(count($borne) > 20 and $borne[0] > 100, 'des fruits se voient grossir plus de vingt jours : '.$slug.', '.count($borne).' jours');
			$this->assertEquals([$borne[0] ?? NULL], array_values(array_unique($borne)), 'aucun fruit ne disparait pendant que son pied grandit (adult, MapSceneCrops.plant()) : '.$slug);

		}

	}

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

				// Ce que la page tient hors du champ (rendu, contrôles, document, observateurs) répond à tout sans rien faire
				const any = () => new Proxy(function() {}, {
					get: (target, key) => (key === Symbol.toPrimitive) ? () => 0 : (key === Symbol.iterator) ? function* () {} : (key === "then") ? undefined : (key in target) ? target[key] : (target[key] = any()),
					set: (target, key, value) => { target[key] = value; return true; },
					apply: () => any(),
					construct: () => any()
				});

				const files = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneBreak.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneMore.js", "production/map/static/js/sceneRecord.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneDecorDefault.js", "production/map/static/js/sceneFauna.js", "production/map/static/js/sceneHedgehog.js", "production/map/static/js/sceneLimits.js"];
				const source = files.map(file => read(file).toString("utf8")).join("\n");
				const media = () => ({ matches: false, addEventListener: () => {} });
				const context = vm.createContext({ window: { devicePixelRatio: 1, addEventListener: () => {}, removeEventListener: () => {}, matchMedia: media }, document: any(), console, clearTimeout, setTimeout, requestAnimationFrame: () => 0, cancelAnimationFrame: () => {}, matchMedia: media, getComputedStyle: () => ({ getPropertyValue: () => "#ffffff" }), ResizeObserver: any(), IntersectionObserver: any(), localStorage: { getItem: () => null, setItem: () => {} }, SceneScroll: any(), SceneSwap: any(), SceneSpeed: any(), SceneDropdown: any(), Intl, atob, location: { search: "" }, URLSearchParams, structuredClone, performance });
				const { MapScene, MapSceneField, SceneLoader, ScenePlanGeometry: G } = vm.runInContext(source + "\n;({ MapScene, MapSceneField, SceneLoader, ScenePlanGeometry })", context);

				const bin = read("base/scene/static/model/models.bin");
				const baked = { index: json("base/scene/static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const catalog = { species: json("base/scene/model/species.json"), alias: json("base/scene/model/alias.json") };
				const CSS2DObject = class extends THREE.Object3D { constructor(element) { super(); this.element = element; this.center = new THREE.Vector2(); } };
				const socle = SceneLoader.create({ three: { THREE: { ...THREE, WebGLRenderer: any() }, addons: { mergeGeometries: utils.mergeGeometries, mergeVertices: utils.mergeVertices, toCreasedNormals: utils.toCreasedNormals, CSS2DObject, CSS2DRenderer: any(), MapControls: any() }, sceneBuildModel }, modules, baked, catalog }, ["species.get", "species.woody", "crop.models", "crop.layout", "crop.scatter", "crop.material", "crop.pool", "crop.tint", "crop.ridge", "crop.ridgeGeometry", "crop.placeRidges", "fruit.shapes", "fruit.material", "fruit.place", "fruit.harvestedWhole", "fruit.underground", "stage.timeline", "stage.at", "stage.monday", "stage.week", "figure.prop", "figure.assemble", "figure.hold", "figure.pose", "figure.face"]);

				// Un texte de la page qui se lit comme une chaine à toute profondeur
				const text = new Proxy(new String("{week}"), { get: (target, key) => (key in target) ? ((typeof target[key] === "function") ? target[key].bind(target) : target[key]) : text });

				// Un jardin de planches de 30 m, tourné pour que ses rangs ne suivent aucun axe de la scène, leurs séries en récolte. Une
				// planche alterne deux espèces, et la plus large porte deux rangs, dont aucun n\'est en son milieu. Un abri et un second
				// jardin tiennent les fruits portés et les buttes
				const [lng0, lat0] = [-1.42, 47.245];
				const kx = 111320 * Math.cos(lat0 * Math.PI / 180), ky = 110540;
				const at = (x, n) => [lng0 + (x * .8 - n * .6) / kx, lat0 + (x * .6 + n * .8) / ky];
				const trace = (x, n) => [at(-x, -n), at(x, -n), at(x, n), at(-x, n), at(-x, -n)];
				const series = (id, fqn, plant, kind = null) => ({ id, name: plant, season: 2026, area: 24, cycle: "annual", status: "open", start: "2026-05-11", stop: "2026-10-11", cultivations: [{ id, fqn, plant, color: "#e57a1a", varieties: [], startAction: "planting", harvested: null, unit: "kg", weights: [], harvestWeeks: [], harvestWeeksExpected: ["2026-W35", "2026-W39"], harvestDone: false, kind }] });
				const shifted = (x, n, to) => [at(-x, to - n), at(x, to - n), at(x, to + n), at(-x, to + n), at(-x, to - n)];
				const plan = (bedsDrawn, relief) => ({
					// Sans nom, le jardin n\'a pas d\'enseigne : la caméra factice la poserait à une hauteur NaN sur le relief, et three
					// l\'écrirait lettre après lettre sur la sortie d\'erreur
					version: 2, structure: 1, name: "", season: 2026, center: [lng0, lat0],
					zones: [{ id: 1, name: "La zone", area: 2400, coordinates: trace(30, 20) }],
					plots: [
						{ id: 1, name: "Jardin", zone: 1, zoneFill: false, mode: "'.\map\Plot::OPEN_FIELD.'", decorGreenhouse: null, length: null, width: null, area: 231, coordinates: trace(17, 4) },
						{ id: 2, name: "Abri", zone: 1, zoneFill: false, mode: "'.\map\Plot::GREENHOUSE.'", decorGreenhouse: "straight", length: null, width: null, area: 100, coordinates: shifted(17, 2, 14) },
						{ id: 3, name: "Verger", zone: 1, zoneFill: false, mode: "'.\map\Plot::OPEN_FIELD.'", decorGreenhouse: null, length: null, width: null, area: 270, coordinates: shifted(17, 4, -14) }
					],
					beds: [80, 80, 80, 80, 250, 80, 80, 80, 250, 80, 80].map((width, i) => ({ id: i + 1, name: String(i + 1), plot: [1, 1, 1, 1, 1, 1, 2, 3, 3, 3, 3][i], zoneFill: false, plotFill: false, length: 30, width, alleyWidth: 50 })), bedsDrawn, layers: [], decor: [], buildings: [], objects: [], decorAdopted: true, decorReach: null,
					terrain: { grass: "tender", soil: "loam", meadow: "mixed" },
					places: [[1, 2, 30], [2, 1, 30], [3, 2, 30], [4, 2, 6], [4, 1, 6], [4, 2, 6], [4, 1, 6], [4, 2, 6], [5, 3, 30], [6, 4, 30], [7, 5, 30], [8, 6, 30], [9, 7, 30], [10, 8, 30], [11, 9, 30]].map(([bed, series, length], i) => ({ id: i + 1, bed, series, length, area: length * ((bed === 5) ? 2.5 : .8) })),
					series: [series(1, "courge", "Courge"), series(2, "patate-douce", "Patate douce"), series(3, "pasteque", "Pastèque"), series(4, "vigne", "Vigne"), series(5, "tomate", "Tomate"), series(6, "pomme-de-terre", "Pomme de terre"), series(7, "pomme", "Pomme"), series(8, "courge", "Courge", "butternut"), series(9, "courge", "Courge", "potimarron")],
					actions: [],
					columns: { tasks: ["id", "series", "cultivation", "action", "plannedWeek", "doneWeek", "doneDate", "done", "harvest", "harvestUnit"], harvests: ["date", "series", "cultivation", "quantity", "unit"], crew: ["date", "members"] },
					tasks: [], harvests: [], crew: [], team: [], relief
				});

				const draw = (bedsDrawn, relief = null, sown = {}) => {

					const container = any();
					container.dataset = { public: "true" };

					const scene = new MapScene(container);
					scene.texts = text;
					scene.draw(socle, { ...plan(bedsDrawn, relief), ...sown }, any(), null);

					return scene.crops;

				};

				// Les tuiles de l\'IGN d\'un versant qui monte tout droit, autour du plan
				const versant = ([east, north]) => {

					const size = 64, divisions = { lat: 27000, lng: 19000 };
					const [column, row] = [Math.floor(lng0 * divisions.lng / size), Math.floor(lat0 * divisions.lat / size)];
					const tiles = [-1, 0, 1].flatMap(x => [-1, 0, 1].map(y => ({
						x: column + x, y: row + y,
						altitudes: Buffer.from(Int16Array.from({ length: size * size }, (_, k) => east * (x * size + k % size) + north * (y * size + Math.floor(k / size))).buffer).toString("base64")
					})));

					return { size, divisions, tiles };

				};

				// Ce dont chaque pièce du plan s\'écarte de sa place à plat levée de la hauteur du sol, le jour donné, aux six bouts d\'une
				// instance et en son milieu
				const climb = (flat, slope, day) => {

					flat.render(day, null, null, false);
					slope.render(day, null, null, false);

					const { relief } = slope.geometry, level = new THREE.Matrix4(), leaning = new THREE.Matrix4(), a = new THREE.Vector3(), b = new THREE.Vector3();
					const ends = [[0, 0, 0], [.5, 0, 0], [-.5, 0, 0], [0, .5, 0], [0, -.5, 0], [0, 0, .5], [0, 0, -.5]];
					// Un fruit et son pied portent souvent le même nom
					const pools = crops => [...[...crops.fruitPools].map(([shape, pool]) => ["fruits " + shape, pool]), ...[...crops.pools].map(([slug, pool]) => ["pieds " + slug, pool]), ["buttes", crops.ridgePool]].filter(([, { mesh }]) => mesh.count > 0);
					const others = new Map(pools(slope)), pieces = {}, gaps = {}, heights = [];

					for(const [name, { mesh }] of pools(flat)) {

						const other = others.get(name)?.mesh ?? null, gap = { sunk: 0, floating: 0 };

						// Les mêmes pièces dans le même ordre, sans quoi leur écart ne dit rien. Un infini sortirait en null du JSON
						if(other === null || other.count !== mesh.count) {
							gap.sunk = gap.floating = 1e6;
						} else {
							for(let i = 0; i < mesh.count; i++) {
								mesh.getMatrixAt(i, level);
								other.getMatrixAt(i, leaning);
								for(const end of ends) {
									a.set(...end).applyMatrix4(level);
									b.set(...end).applyMatrix4(leaning);
									const ground = relief.height(a.x, -a.z), beside = Math.hypot(b.x - a.x, b.z - a.z);
									heights.push(ground);
									gap.sunk = Math.max(gap.sunk, a.y + ground - b.y, beside);
									gap.floating = Math.max(gap.floating, b.y - a.y - ground);
								}
							}
						}

						pieces[name] = mesh.count;
						gaps[name] = gap;

					}

					return { pieces, gaps, climb: heights.reduce((most, height) => Math.max(most, height), -Infinity) - heights.reduce((least, height) => Math.min(least, height), Infinity) };

				};

				// Les fruits d\'un plan et ce dont ils sortent de leur planche, par forme
				const lay = bedsDrawn => {

					const crops = draw(bedsDrawn);
					crops.render("2026-09-03", null, null, false);

					const matrix = new THREE.Matrix4(), point = new THREE.Vector3(), result = {};

					// Par forme de fruit, les parts de planche où elle a sa place : la planche, puis du et au en mètres le long du rang
					for(const [shape, parts] of [["courge", [[2, 0, 30], [4, 6, 12], [4, 18, 24]]], ["patate", [[1, 0, 30], [3, 0, 30], [4, 0, 6], [4, 12, 18], [4, 24, 30]]], ["pasteque", [[5, 0, 30]]], ["butternut", [[10, 0, 30]]], ["potimarron", [[11, 0, 30]]]]) {

						// Une planche qui prendrait le fruit d\'une autre espèce ne porte aucun des siens
						if(!crops.fruitPools.has(shape)) {
							result[shape] = { fruits: 0, outside: 0 };
							continue;
						}

						const { mesh } = crops.fruitPools.get(shape), { position } = mesh.geometry.attributes;

						result[shape] = { fruits: mesh.count, outside: 0 };

						for(let i = 0; i < mesh.count; i++) {

							mesh.getMatrixAt(i, matrix);

							// Un fruit est sur la part dont il sort le moins
							result[shape].outside = Math.max(result[shape].outside, Math.min(...parts.map(([id, from, to]) => {

								// Les deux axes d\'une planche ne sont pas tout à fait d\'équerre : la place d\'un point s\'y lit en résolvant les deux
								const { origin, u, w, width } = crops.beds.get(id).rectangle;
								const area = u.x * w.n - u.n * w.x;

								let outside = 0;

								for(let k = 0; k < position.count; k++) {
									point.fromBufferAttribute(position, k).applyMatrix4(matrix);
									const x = point.x - origin.x, n = -point.z - origin.n;
									const along = (x * w.n - n * w.x) / area, across = (u.x * n - u.n * x) / area;
									outside = Math.max(outside, from - along, along - to, -across, across - width);
								}

								return outside;

							})));

						}

					}

					// La part des pieds d\'une espèce tournés à l\'opposé des autres : toutes les planches suivent ici la même direction
					const opposite = slug => {
						const { mesh } = crops.pools.get(slug), along = new THREE.Vector3(), first = new THREE.Vector3();
						mesh.getMatrixAt(0, matrix);
						first.setFromMatrixColumn(matrix, 0);
						const against = Array.from({ length: mesh.count }, (_, i) => {
							mesh.getMatrixAt(i, matrix);
							return along.setFromMatrixColumn(matrix, 0).dot(first) < 0;
						}).filter(Boolean).length;
						return Math.min(against, mesh.count - against) / mesh.count;
					};

					// Les planches dont le rang voit l\'autre bord à sa droite
					return { shapes: result, turned: { courge: opposite("courge"), vigne: opposite("vigne") }, reversed: [...crops.beds.values()].filter(({ rectangle: { u, w } }) => u.x * w.n < u.n * w.x).length };

				};

				// Une planche tracée à la main, de son coin et de son angle : la seconde posée devant la première, le rang continue à rebours sur
				// les planches qui ne le sont pas, et leur largeur part de l\'autre côté
				const drawn = (bed, n) => ({ bed, plot: 1, season: 2026, corner: [lng0, lat0 + n / ky], angle: 0 });

				const flat = draw([]);
				const slopes = Object.fromEntries(Object.entries('.json_encode(self::SLOPES).').map(([name, slope]) => {
					const crops = draw([], versant(slope));
					return [name, '.json_encode(self::DAYS).'.map(day => climb(flat, crops, day))];
				}));

				// Quatre planches d\'une seule espèce, une série par mètre, lues chaque jour du nouage à la récolte : leurs fruits
				const grow = fqn => {
					const crops = draw([], null, { series: [series(1, fqn, fqn)], places: Array.from({ length: 112 }, (_, i) => ({ id: i + 1, bed: i % 4 + 1, series: 1, length: 1, area: .8 })) });
					return Array.from({ length: 50 }, (_, i) => {
						crops.render(new Date(Date.UTC(2026, 6, 1 + i)).toISOString().slice(0, 10), null, null, false);
						return [...crops.fruitPools.values()].reduce((sum, { mesh }) => sum + mesh.count, 0);
					});
				};

				emit({ forward: lay([]), backward: lay([drawn(1, 0), drawn(2, -1.3)]), slopes, growing: { piment: grow("piment"), physalis: grow("physalis") } });
			})();
		';

		$this->result = \scene\NodeTest::run($this, $script, 'ce test éprouve la place des fruits au sol du plan 3D');

		return $this->result;

	}

}
?>

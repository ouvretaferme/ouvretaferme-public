<?php
namespace map;

/**
 * Les hirondelles du plan (`static/js/scene.js`, `MapSceneSwallows`) et leur vol, commun avec le bourg (`MapSceneFlight`), éprouvés
 * sous node sur leur vrai modèle : quels jours et de quelle distance elles se dessinent, à quelle taille, où elles volent, et
 * comment. Ce que la scène entière leur dit, la photo, le film et « Moins d'animations », est dans `SceneDetail`, et le vol du
 * bourg dans `accounting/town/test/Animals.t.php`.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=Swallows
 */
class SwallowsTest extends \Test {

	public function testTheyComeFromAprilToSeptember(): void {

		$result = $this->run('
			const scene = stage();
			emit(["2026-01-15", "2026-03-31", "2026-04-01", "2026-07-15", "2026-09-30", "2026-10-01", "2026-12-31", "2027-04-01"].map(date => {
				scene.frame(1000, date, 14, true);
				return drawn(scene);
			}));
		');

		$this->assertEquals([[0, 0], [0, 0], [3, 1260], [3, 1260], [3, 1260], [0, 0], [0, 0], [3, 1260]], $result, 'trois hirondelles en trois appels du premier avril au dernier jour de septembre, chaque année, et rien les autres jours');

	}

	public function testTheyLeaveBeforeBecomingADot(): void {

		$result = $this->run('
			const scene = stage();
			emit([1, 3.3, 3.5, 7, 14, 40].map(pixels => {
				scene.frame(1000, "2026-07-15", pixels, true);
				return [drawn(scene)[0], span(scene) * pixels, span(scene)];
			}));
		');

		$this->assertEquals([0, 0, 3, 3, 3, 3], array_column($result ?? [], 0), 'elles se dessinent dès la vue d\'un jardin entier, 3,5 pixels par mètre, et pas de plus loin');

		foreach(array_slice($result ?? [], 2) as [, $pixels, $meters]) {
			$this->assertTrue($pixels >= 13, 'dessinée, une hirondelle a au moins treize pixels d\'envergure : '.$pixels);
			$this->assertTrue($meters >= .99 and $meters <= 4.01, 'sans dépasser quatre mètres : '.$meters.' m');
		}

	}

	public function testNothingIsDrawnWhenTheSceneFreezes(): void {

		$result = $this->run('
			const scene = stage();
			scene.frame(1000, "2026-07-15", 14, true);
			const flying = drawn(scene);
			scene.frame(1016, "2026-07-15", 14, false);
			const frozen = drawn(scene);
			// Leur place reste comptée : `MapSceneDetail.read()` ne se rejoue pas quand elles reparaissent
			const counted = scene.meshes.every(mesh => mesh.visible);
			scene.frame(1032, "2026-07-15", 14, true);
			const sent = scene.meshes.map(mesh => mesh.instanceMatrix.version); scene.frame(1048, "2026-07-15", 14, true);
			emit({ flying, frozen, counted, back: drawn(scene), sent: scene.meshes.every((mesh, index) => mesh.instanceMatrix.version > sent[index]), culled: scene.meshes.some(mesh => mesh.frustumCulled) });
		');

		$this->assertEquals([[3, 1260], [0, 0], TRUE, [3, 1260]], [$result['flying'] ?? NULL, $result['frozen'] ?? NULL, $result['counted'] ?? NULL, $result['back'] ?? NULL], 'une scène figée n\'en montre aucune, et le plafond de triangles compte toujours leur place');
		$this->assertEquals([TRUE, FALSE], [$result['sent'] ?? NULL, $result['culled'] ?? NULL], 'chaque image envoie leurs places à la carte, et aucune ne se retire sur son emprise du premier jour');

	}

	/**
	 * Un plan de 300 mètres sur 80 dont une butte de 25 mètres tient le côté nord, un autre d'une seule parcelle de 20 mètres.
	 */
	public function testTheyFlyOverTheZonesAboveTheHighestGround(): void {

		$result = $this->run('
			const seen = (scene, ground) => {
				const reach = { west: Infinity, east: -Infinity, south: Infinity, north: -Infinity, low: Infinity, high: -Infinity };
				for(let time = 0; time < 600; time += .25) {
					scene.frame(time * 1000, "2026-07-15", 14, true);
					for(const [x, y, z] of places(scene)) {
						reach.west = Math.min(reach.west, x); reach.east = Math.max(reach.east, x);
						reach.south = Math.min(reach.south, -z); reach.north = Math.max(reach.north, -z);
						reach.low = Math.min(reach.low, y - ground(x, -z)); reach.high = Math.max(reach.high, y);
					}
				}
				return Object.fromEntries(Object.entries(reach).map(([key, value]) => [key, Math.round(value)]));
			};
			const hill = (x, n) => 25 * Math.max(0, 1 - Math.hypot(x - 120, n - 90) / 90);
			emit({ wide: seen(stage([[0, 0], [300, 0], [300, 80], [0, 80]], hill), hill), small: seen(stage([[100, 200], [120, 200], [120, 220], [100, 220]]), () => 0) });
		');

		['wide' => $wide, 'small' => $small] = $result ?? ['wide' => NULL, 'small' => NULL];

		$this->assertTrue($wide !== NULL and $wide['low'] >= 27, 'au-dessus de la butte comme ailleurs, elles gardent la hauteur qui passe tout ce qu\'un plan porte : '.json_encode($wide));
		$this->assertTrue($wide !== NULL and $wide['west'] >= -25 and $wide['east'] <= 325 and $wide['south'] >= -35 and $wide['north'] <= 115, 'elles restent au-dessus des parcelles et de leurs abords : '.json_encode($wide));
		$this->assertTrue($wide !== NULL and $wide['east'] - $wide['west'] > 200, 'et vont d\'un bout à l\'autre : '.json_encode($wide));
		$this->assertTrue($small !== NULL and $small['low'] >= 27 and $small['high'] <= 45 and $small['east'] - $small['west'] > 80 and $small['west'] >= 35 and $small['east'] <= 185 and $small['south'] >= 135 and $small['north'] <= 285, 'autour d\'une seule petite parcelle, elles gardent la place de voler : '.json_encode($small));

	}

	public function testTheyFlyForwardWithoutAJump(): void {

		$result = $this->run('
			const scene = stage();
			const step = 1 / 60;
			let [slowest, fastest, aside] = [Infinity, 0, 1];
			const wings = [];
			let before = null;
			for(let time = 0; time < 120; time += step) {
				scene.frame(time * 1000, "2026-07-15", 14, true);
				const now = places(scene);
				if(before !== null) {
					now.forEach(([x, y, z, noseX, , noseZ], index) => {
						const [dx, dy, dz] = [x - before[index][0], y - before[index][1], z - before[index][2]];
						const speed = Math.hypot(dx, dy, dz) / step;
						slowest = Math.min(slowest, speed); fastest = Math.max(fastest, speed);
						// Le bec, +Z au repos, contre le déplacement, vus de dessus
						aside = Math.min(aside, (dx * noseX + dz * noseZ) / Math.hypot(dx, dz) / Math.hypot(noseX, noseZ));
					});
				}
				before = now;
				if(time < 12) {
					wings.push(lift(scene, 0));
				}
			}
			emit({ slowest, fastest, aside, left: [Math.min(...wings.map(([left]) => left)), Math.max(...wings.map(([left]) => left))], mirrored: Math.max(...wings.map(([left, right]) => Math.abs(left + right))) });
		');

		$this->assertTrue(($result['slowest'] ?? 0) > 8 and ($result['fastest'] ?? 99) < 15, 'd\'une image à la suivante, elles avancent de 9 à 14 mètres par seconde, sans arrêt ni saut : '.json_encode($result));
		$this->assertTrue(($result['aside'] ?? 0) > .98, 'le bec devant : '.json_encode($result['aside'] ?? NULL));
		$this->assertTrue(($result['left'][0] ?? 0) < -.4 and ($result['left'][1] ?? 0) > .4, 'leurs ailes battent : '.json_encode($result['left'] ?? NULL));
		$this->assertTrue(($result['mirrored'] ?? 1) < .001, 'et montent ensemble');

	}

	// Le virage se lit sur les places, le roulis sur l'aile basse : le bout gauche est à +X du corps, au repos
	public function testTheyLeanIntoTheTurn(): void {

		$result = $this->run('
			const scene = stage();
			let [into, against, steepest] = [0, 0, 0];
			for(let time = 0; time < 120; time += .1) {
				scene.frame(time * 1000, "2026-07-15", 14, true);
				const now = places(scene);
				scene.frame((time + .1) * 1000, "2026-07-15", 14, true);
				const next = places(scene);
				now.forEach(([, , , noseX, , noseZ, left], index) => {
					const turned = Math.atan2(next[index][3], next[index][5]) - Math.atan2(noseX, noseZ);
					const change = Math.atan2(Math.sin(turned), Math.cos(turned));
					steepest = Math.max(steepest, Math.asin(Math.abs(left)));
					// Un cap qui augmente tourne à gauche
					if(Math.abs(change) > .01) {
						(left < 0) === (change > 0) ? into++ : against++;
					}
				});
			}
			emit({ into, against, steepest });
		');

		$this->assertTrue(($result['into'] ?? 0) > 500, 'le vol tourne assez pour se juger : '.json_encode($result));
		$this->assertEquals(0, $result['against'] ?? NULL, 'elles se penchent du côté où elles tournent');
		$this->assertTrue(($result['steepest'] ?? 0) > .3 and $result['steepest'] <= .601, 'sans se mettre sur la tranche : '.json_encode($result['steepest'] ?? NULL));

	}

	public function testTheirGeometryLeavesWithTheScene(): void {

		$result = $this->run('
			const scene = stage();
			let freed = 0;
			scene.meshes.forEach(mesh => { mesh.addEventListener("dispose", () => freed++); mesh.geometry.addEventListener("dispose", () => freed++); });
			scene.material.addEventListener("dispose", () => freed++);
			const before = scene.parent.children.length;
			scene.dispose();
			emit([before, freed, scene.parent.children.length]);
		');

		$this->assertEquals([3, 7, 0], $result, 'la scène fermée rend leurs trois maillages et leur matière');

	}

	/**
	 * Joue un scénario sous node. Il dispose de :
	 * - `stage(zone, height)`, qui monte les hirondelles d'un plan d'une parcelle, ses coins `[x, n]` en mètres, sur un sol donné ;
	 * - `drawn(scene)`, les appels et les triangles que la caméra dessine ;
	 * - `span(scene)`, l'envergure d'un oiseau en mètres ;
	 * - `places(scene)`, par oiseau, la place du corps, la direction du bec, et de combien pointe vers le haut son côté gauche ;
	 * - `lift(scene, index)`, l'angle de chaque aile au corps, en radians.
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
				const js = directory + "/base/scene/static/js/";
				const lib = directory + "/base/scene/static/lib/";
				const THREE = await import("file://" + lib + "three-0.170.0.module.min.js");
				const addons = await import("file://" + lib + "three-0.170.0.BufferGeometryUtils.js");
				const { sceneBuildModel } = await import("file://" + js + "model.js");
				const { sceneCreateGeometry } = await import("file://" + js + "geometry.js");
				const { sceneCreateFigure } = await import("file://" + js + "figure.js");

				const source = ["base/scene/static/js/plan.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneFauna.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const { MapSceneSwallows } = vm.runInContext(source + "\n;({ MapSceneSwallows })", vm.createContext({ window: {}, document: { addEventListener: () => {} }, console }));

				const bin = readFileSync(directory + "/base/scene/static/model/models.bin");
				const baked = { index: JSON.parse(readFileSync(directory + "/base/scene/static/model/models.json", "utf8")), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const socle = { baked, figure: sceneCreateFigure(THREE, addons, sceneCreateGeometry(THREE, addons), sceneBuildModel) };

				const stage = (zone = [[0, 0], [160, 0], [160, 120], [0, 120]], height = () => 0) => new MapSceneSwallows({
					THREE, socle, material: new THREE.MeshBasicMaterial(), parent: new THREE.Group(),
					geometry: { zones: new Map([[1, zone.map(([x, n]) => ({ x, n }))]]), height }
				});

				const camera = new THREE.OrthographicCamera();
				const drawn = scene => {
					const meshes = scene.meshes.filter(mesh => mesh.visible && mesh.layers.test(camera.layers));
					return [meshes.length, meshes.reduce((sum, mesh) => sum + mesh.count * mesh.geometry.attributes.position.count / 3, 0)];
				};

				const [body, left, right] = ["corps", "aile-g", "aile-d"].map(name => Object.keys(baked.index.models.hirondelle.pivots).indexOf(name));
				const at = (scene, part, index) => {
					const matrix = new THREE.Matrix4();
					scene.meshes[part].getMatrixAt(index, matrix);
					return matrix;
				};
				const axis = (matrix, column) => new THREE.Vector3().setFromMatrixColumn(matrix, column).normalize();

				const span = scene => baked.index.models.hirondelle.d * at(scene, body, 0).getMaxScaleOnAxis();
				const places = scene => [0, 1, 2].map(index => {
					const matrix = at(scene, body, index);
					return [...new THREE.Vector3().setFromMatrixPosition(matrix).toArray(), ...axis(matrix, 2).toArray(), axis(matrix, 0).y];
				});
				const lift = (scene, index) => [left, right].map(part => Math.asin(axis(at(scene, part, index), 0).dot(axis(at(scene, body, index), 1))));

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

}

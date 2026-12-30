<?php
namespace map;

/**
 * Le plafond de triangles du plan 3D (`static/js/scene.js`, `MapSceneDetail`), éprouvé sous node sur les fichiers servis : le plan entier se
 * monte par `MapScene.draw()`, sa boucle d'images tourne, et chaque image dessinée est relevée telle que le rendu la reçoit.
 *
 * - une structure sous le plafond se dessine à l'identique avec et sans lui, chaque mois, de loin comme de près ;
 * - une structure très au-dessus tient sous le plafond à chaque image, de l'ouverture à la vue d'ensemble, pendant un glissé, un zoom, une
 *   rotation et la lecture ;
 * - chaque pied et chaque fruit posé qui se trouve à l'écran se dessine, et la vue d'ensemble les porte tous ;
 * - de près, chaque pied garde sa forme pleine, et de loin chaque espèce du catalogue sait s'alléger ;
 * - une forme ne reprend un cran que la vue immobile, même quand le jour change pendant le geste, et ne va pas et vient d'un jour à
 *   l'autre au bord du plafond ;
 * - le plafond tient quand le décor change sans que le jour change, un modèle importé qui arrive tard compris ;
 * - une forme allégée se peint comme la pleine, des deux côtés, et un champ garde sa couleur, fruits et feuillage ensemble ;
 * - fermer la scène libère tout ce que l'allègement a créé ;
 * - la photo porte les cultures pleines, et l'écran reprend ensuite les siennes ;
 * - une planche qui explose rend tous ses pieds.
 *
 * Le même montage dit ce que l'équipe porte de la récolte de sa planche, où ses outils touchent la terre, et que ses caisses et ses brouettes
 * garnies ne pèsent pas plus que leur modèle et n'ont pas de trou.
 *
 * Le même montage dit ce qui se tient immobile quand le système demande moins d'animations, et que le vent des arbres et des haies est celui
 * des cultures.
 *
 * Le même montage dit que les cultures sous abri ne prennent pas la rafale, à l'écran comme à la pose, et qu'un champ monté comme celui du
 * bourg ne les distingue pas.
 *
 * Le même montage dit où la vue s'ouvre, paysage allumé ou éteint, que la boucle des images laisse la vue où la scène l'a cadrée, et que le
 * paysage suit son interrupteur pendant qu'il se lit.
 *
 * Les plans sont écrits ici, au format de `\map\SceneLib::getByStructure()` : seize planches pour la petite structure, trois cents de cent
 * mètres pour la grande, dont un tiers en engrais vert, l'espèce la plus lourde des structures qui passent le plafond.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=SceneDetail
 */
class SceneDetailTest extends \Test {

	/**
	 * Le plafond de la scène entière
	 */
	const CEILING = 1390000;

	/**
	 * Des espèces dont la scène pose les fruits à part du pied, couchées, palissées et en touffe
	 */
	const array FRUITED = ['courge', 'potimarron', 'butternut', 'courge-spaghetti', 'pasteque', 'melon', 'melon-charentais', 'concombre', 'tomate', 'aubergine', 'poivron', 'fraise'];

	/**
	 * Des espèces dont la hauteur gagne sur l'emprise pendant qu'elles poussent, assez pour changer de forme éclaircie
	 */
	const array SOWN = ['engrais-vert', 'mache', 'haricot'];

	/**
	 * Des espèces qui se cueillent en long, que la scène leur connaisse un fruit ou non
	 */
	const array LONG = ['asperge', 'carotte', 'celeri-branche', 'citronnelle', 'concombre', 'courgette', 'crosne', 'daikon', 'haricot', 'mais', 'panais', 'persil-tubereux', 'poireau', 'rhubarbe', 'salsifis', 'scorsonere', 'carotte~carotte-violette'];

	/**
	 * L'écart de couleur d'un champ allégé à sa forme pleine, en CIE Lab. L'engrais vert, à sept triangles, s'en écarte un peu plus
	 */
	const float TINTED = 3;
	const float TINTED_SOWN = 3.5;

	/**
	 * Ce qu'un champ allégé peut changer de couleur d'un jour au suivant, en plus de ce que change le champ plein
	 */
	const float JUMP = 2;
	const float JUMP_SOWN = 3.5;

	/**
	 * Où est le sommet d'un plant à l'air quatre secondes après le début du vent, au point (3, -7) du plan, en part de sa hauteur : le balancement le long de
	 * ses deux axes, puis la rafale à pleine force
	 */
	const array OPEN_AIR = [-0.057125, -0.008702, 0.15493];

	public function testAPlanUnderTheCeilingDoesNotChangeByAPixel(): void {

		$result = $this->run('
			const scene = mount(plan(16, 40));
			const views = [];

			for(const month of months) {
				for(const zoom of [2, 12, 50]) {
					show(scene, month + "-15");
					look(scene, 20, 20, zoom);
					frame(scene);
					const on = print(scene);
					scene.detail.constructor.CEILING = Infinity;
					scene.detail.renew();
					frame(scene);
					views.push([on, print(scene), last.triangles]);
					scene.detail.constructor.CEILING = '.self::CEILING.';
				}
			}

			emit({ same: views.filter(([on, off]) => on === off).length, distinct: new Set(views.map(([on]) => on)).size, most: Math.max(...views.map(view => view[2])), copies: scene.detail.copies.size });
		');

		$this->assertTrue(($result['most'] ?? self::CEILING) < self::CEILING, 'la petite structure tient sous le plafond : '.($result['most'] ?? 'rien'));
		$this->assertTrue(($result['distinct'] ?? 0) >= 6, 'l\'empreinte distingue deux jours : '.($result['distinct'] ?? 'aucune').' empreintes');
		$this->assertEquals(36, $result['same'] ?? NULL, 'chaque image est la même avec et sans le plafond');
		$this->assertEquals(0, $result['copies'] ?? NULL, 'aucun maillage n\'est recopié');

	}

	public function testEveryFrameOfAHugePlanHoldsTheCeiling(): void {

		$result = $this->run('
			const scene = mount(plan(300, 100));
			const drawn = {};
			const keep = name => { drawn[name] = Math.max(drawn[name] ?? 0, last.triangles); };

			for(let i = 0; i < 6; i++) {
				frame(scene);
				keep("ouverture");
			}

			show(scene, "2026-08-15");
			const weight = full(scene);

			for(const zoom of [.7, 2, 6, 12, 25, 60]) {
				look(scene, 120, 120, zoom);
				rest(scene);
				keep("arrêt");
			}

			look(scene, 0, 120, 14);
			for(let i = 0; i < 60; i++) {
				look(scene, i * 4, 120 + i, 14);
				frame(scene);
				keep("glissé");
			}

			for(let i = 0; i < 60; i++) {
				look(scene, 120, 120, 60 * .93 ** i);
				frame(scene);
				keep("zoom");
			}

			for(let i = 0; i < 40; i++) {
				look(scene, 120, 120, 8, i * .16);
				frame(scene);
				keep("rotation");
			}

			look(scene, 120, 120, 3);
			for(const month of months) {
				for(const day of ["05", "19"]) {
					show(scene, month + "-" + day);
					frame(scene);
					keep("lecture");
				}
			}

			emit({ drawn, weight });
		');

		$this->assertTrue(($result['weight'] ?? 0) > 3 * self::CEILING, 'la grande structure pèse plus de trois fois le plafond : '.($result['weight'] ?? 'rien'));
		$this->assertEquals(['ouverture', 'arrêt', 'glissé', 'zoom', 'rotation', 'lecture'], array_keys($result['drawn'] ?? []));

		foreach($result['drawn'] ?? [] as $gesture => $triangles) {
			$this->assertTrue($triangles <= self::CEILING, $gesture.' : '.$triangles.' triangles à la pire image');
			$this->assertTrue($triangles > 100000, $gesture.' : les cultures se dessinent ('.$triangles.')');
		}

	}

	public function testEveryPlantOnScreenIsDrawn(): void {

		$result = $this->run('
			const scene = mount(plan(300, 100));

			// Un feuillage ne tombe en roussissant que pendant la lecture
			scene.player = 1;
			show(scene, "2026-11-08");

			const out = {};
			const all = posed(scene);

			const check = name => {
				const seen = all.filter(({ x, y, z }) => {
					const at = new THREE.Vector3(x, y, z).project(scene.camera);
					return Math.abs(at.x) <= 1 && Math.abs(at.y) <= 1;
				});
				const drawn = new Set(copied(scene).map(({ key }) => key));
				out[name] ??= { views: 0, seen: 0, fruits: 0, missing: 0 };
				out[name].views++;
				out[name].seen += seen.length;
				out[name].fruits += seen.filter(({ fruit }) => fruit).length;
				out[name].missing += seen.filter(({ key }) => drawn.has(key) === false).length;
			};

			for(const [x, n] of [[10, 10], [120, 120], [150, 200]]) {
				look(scene, x, n, 30);
				rest(scene);
				check("de près");
			}

			// L\'ombre des ligneux ne se refait que sur demande : ceux qui entrent à l\'écran la demandent
			let shaded = 0;
			for(let i = 0; i < 20; i++) {
				look(scene, 40 + i * 3, 60 + i, 30);
				scene.renderer.shadowMap.needsUpdate = false;
				frame(scene);
				shaded += (scene.renderer.shadowMap.needsUpdate === true) ? 1 : 0;
				check("pendant un glissé");
			}

			look(scene, 80, 80, 30);
			rest(scene);
			for(let i = 0; i < 20; i++) {
				look(scene, 80, 80, 30, i * .08);
				frame(scene);
				check("pendant une rotation");
			}

			look(scene, 120, 120, .5);
			rest(scene);
			check("d\'ensemble");

			emit({ out, shaded, turned: all.filter(({ turned }) => turned).length, posed: all.length, copied: copied(scene).length });
		');

		foreach(['de près' => 3, 'pendant un glissé' => 20, 'pendant une rotation' => 20, 'd\'ensemble' => 1] as $view => $count) {

			$row = $result['out'][$view] ?? [];

			$this->assertEquals($count, $row['views'] ?? NULL, $view.' : chaque vue est relevée');
			$this->assertTrue(($row['seen'] ?? 0) > 300 and ($row['fruits'] ?? 0) > 20, $view.' : des pieds et des fruits sont à l\'écran ('.json_encode($row).')');
			$this->assertEquals(0, $row['missing'] ?? NULL, $view.' : aucun pied à l\'écran ne manque');

		}

		$this->assertTrue(($result['turned'] ?? 0) > 50, 'des ligneux roussissent : '.($result['turned'] ?? 'aucun'));
		$this->assertTrue(($result['shaded'] ?? 0) > 0, 'l\'ombre se refait pendant le glissé');
		$this->assertTrue(($result['posed'] ?? 0) > 20000, 'la grande structure pose '.($result['posed'] ?? 'aucun').' pieds et fruits');
		$this->assertEquals($result['posed'] ?? NULL, $result['copied'] ?? 0, 'la vue d\'ensemble porte chaque pied et chaque fruit posé');

	}

	public function testPlantsSeenFromNearKeepTheirFullShape(): void {

		$result = $this->run('
			const scene = mount(plan(300, 100));
			show(scene, "2026-08-15");

			const shapes = zoom => {
				look(scene, 120, 120, zoom);
				rest(scene);
				const rows = [...scene.detail.copies].filter(([, { mesh }]) => mesh.visible && mesh.count > 0);
				return { shown: rows.length, full: rows.filter(([key, { mesh }]) => mesh.geometry.attributes.position === (key.startsWith("fruit:") ? scene.crops.fruitShapes.get(key.slice(6)) : scene.crops.variants.get(key).geometry).attributes.position).length };
			};

			emit({ far: shapes(.7), near: shapes(40) });
		');

		$this->assertTrue(($result['near']['shown'] ?? 0) >= 3, 'plusieurs espèces sont à l\'écran de près');
		$this->assertEquals($result['near']['shown'] ?? NULL, $result['near']['full'] ?? 0, 'de près, chaque maillage porte la forme pleine');
		$this->assertTrue(($result['far']['full'] ?? 0) < ($result['far']['shown'] ?? 0), 'à la vue d\'ensemble, des espèces sont allégées');

	}

	/**
	 * Une seule espèce qui ne s'allégerait pas ferait passer le plafond à la structure qui en couvre ses champs.
	 */
	public function testEveryShapeCanBeLightened(): void {

		$result = $this->run('
			const species = catalog.species.map(({ slug }) => slug);
			const scene = mount(plan(species.length, 10, species));
			show(scene, "2026-08-15");
			scene.detail.constructor.CEILING = 1;
			scene.detail.renew();
			frame(scene);

			emit({ species: species.length, shapes: scene.detail.sources.map(source => {
				const steps = [], weights = [];
				for(let level = 0; scene.detail.rung(source, level) !== null; level++) {
					steps.push(triangles(scene.detail.shape(source, level)));
					weights.push(scene.detail.rung(source, level).triangles);
				}
				return { key: source.key, steps, weights };
			}) });
		');

		$shapes = $result['shapes'] ?? [];

		$this->assertTrue(($result['species'] ?? 0) > 100 and count($shapes) > 100, count($shapes).' formes de pieds et de fruits, pour '.($result['species'] ?? 'aucune').' espèces');

		// Neuf triangles au moins par pied et par fruit, sept pour l'engrais vert, dont une grande structure porte assez de gerbes pour
		// passer le plafond à elles seules. Une forme pleine qui en a moins ne s'allège pas
		$weights = array_column($shapes, 'weights', 'key');

		$this->assertEquals(7, min($weights['engrais-vert'] ?? [0]), 'le plancher de l\'engrais vert');
		$this->assertEquals([], array_filter($weights, fn(array $steps, string $key) => min($steps) < min(9, $steps[0]) and $key !== 'engrais-vert', ARRAY_FILTER_USE_BOTH), 'formes qui descendent sous neuf triangles');
		$this->assertEquals([], array_column(array_filter($shapes, fn(array $shape) => end($shape['steps']) > max(10, .07 * $shape['steps'][0])), 'steps', 'key'), 'formes dont le dernier cran pèse encore');
		$this->assertEquals([], array_column(array_filter($shapes, fn(array $shape) => $shape['steps'][0] > 20 and count($shape['steps']) < 4), 'steps', 'key'), 'formes qui passent d\'un coup de la pleine à la plus légère');

	}

	public function testAShapeComesBackOnlyOnceTheViewIsStill(): void {

		$result = $this->run('
			const scene = mount(plan(300, 100));
			show(scene, "2026-08-15");

			const lowered = () => [...scene.detail.levels.values()].reduce((sum, level) => sum + level, 0);

			look(scene, 120, 120, .7);
			rest(scene);
			const far = lowered();

			const during = [];
			for(let i = 0; i < 80; i++) {
				look(scene, 120, 120, .7 * 1.055 ** i);
				frame(scene);
				during.push(lowered());
			}

			rest(scene);
			const still = lowered();

			// Combien de fois une espèce remonte d\'une image à la suivante, le long d\'un geste
			const raised = (steps, step) => {
				let count = 0, before = new Map(scene.detail.levels);
				for(let i = 0; i < steps; i++) {
					look(scene, ...step(i));
					frame(scene);
					count += [...before].filter(([key, level]) => scene.detail.levels.get(key) < level).length;
					before = new Map(scene.detail.levels);
				}
				return count;
			};

			const out = raised(80, i => [120, 120, 45 / 1.055 ** i]);
			const back = lowered();

			look(scene, 80, 100, 6);
			rest(scene);
			const middle = lowered();
			const away = raised(80, i => [80 + i * 3, 100, 6]);
			rest(scene);

			emit({ far, during: [...new Set(during)], still, out, back, middle, away, edge: lowered() });
		');

		$this->assertTrue(($result['far'] ?? 0) > 3, 'la vue d\'ensemble allège plusieurs espèces');
		$this->assertEquals([$result['far'] ?? NULL], $result['during'] ?? NULL, 'aucune forme ne change pendant le zoom avant');
		$this->assertEquals(0, $result['still'] ?? NULL, 'la vue immobile, chaque espèce reprend sa forme pleine');
		$this->assertTrue(($result['back'] ?? 0) > 3, 'le zoom arrière allège de nouveau plusieurs espèces');
		$this->assertEquals(0, $result['out'] ?? NULL, 'pendant le zoom arrière, aucune espèce ne remonte d\'un cran');
		$this->assertTrue(($result['middle'] ?? 0) > ($result['edge'] ?? PHP_INT_MAX), 'une vue du milieu allège plus d\'espèces qu\'une vue du bord');
		$this->assertEquals(0, $result['away'] ?? NULL, 'pendant un glissé vers le bord, aucune espèce ne remonte d\'un cran');

	}

	/**
	 * La lecture avance pendant qu'on fait glisser la vue, et le nouveau jour tiendrait sous le plafond en formes pleines.
	 */
	public function testANewDayDuringAGestureKeepsTheShapesLightened(): void {

		$result = $this->run('
			// La moitié des cultures se plante en juillet : juin pèse moins que le plein été
			const sown = plan(16, 40);
			const scene = mount({ ...sown, series: sown.series.map((series, index) => (index % 2 === 0) ? series : { ...series, start: "2026-07-01" }) });
			const [light, heavy] = ["2026-06-20", "2026-08-15"];
			look(scene, 20, 20, 3);

			const [least, most] = [light, heavy].map(day => {
				show(scene, day);
				frame(scene);
				return last.triangles;
			});

			// Le jour léger tient sous neuf dixièmes du plafond, le jour lourd le passe
			scene.detail.constructor.CEILING = most - 1;
			show(scene, heavy);
			rest(scene);

			const before = new Map([...scene.detail.levels].filter(([, level]) => level > 0));

			for(let i = 1; i <= 10; i++) {
				look(scene, 18 + i * .2, 20, 3);
				if(i === 5) {
					show(scene, light);
				}
				frame(scene);
			}

			const still = new Set(scene.detail.sources.map(({ key }) => key));
			const kept = [...before].filter(([key]) => still.has(key));
			const raised = kept.filter(([key, level]) => (scene.detail.levels.get(key) ?? 0) < level).map(([key]) => key);

			rest(scene);

			emit({ least, most, lightened: before.size, kept: kept.length, raised, left: [...still].filter(key => (scene.detail.levels.get(key) ?? 0) > 0).length, triangles: last.triangles });
		');

		$this->assertTrue(($result['least'] ?? PHP_INT_MAX) < .85 * ($result['most'] ?? 0), 'un jour est bien plus léger que l\'autre : '.($result['least'] ?? 'rien').' et '.($result['most'] ?? 'rien'));
		$this->assertTrue(($result['kept'] ?? 0) > 0, 'le jour lourd allège '.($result['lightened'] ?? 'aucune').' forme, encore posée le jour léger');
		$this->assertEquals([], $result['raised'] ?? NULL, 'aucune forme ne redevient pleine pendant le glissé');
		$this->assertEquals([0, $result['least'] ?? NULL], [$result['left'] ?? NULL, $result['triangles'] ?? NULL], 'la vue immobile, le jour léger se dessine en formes pleines');

	}

	/**
	 * Le décor compte dans le plafond, et il change sans que le jour change : le modèle d'un élément importé arrive après les cultures,
	 * son calque se cache et se remontre.
	 */
	public function testTheCeilingHoldsWhenTheDecorChangesAfterTheDay(): void {

		$result = $this->run('
			// Soixante poses d\'un élément importé, un cube gris tant que son fichier n\'est pas lu
			const model = imported("other", 5000);
			let arrive = null;
			globalThis.fetch = () => new Promise(resolve => {
				arrive = () => resolve({ ok: true, arrayBuffer: () => Promise.resolve(model.buffer) });
			});

			const sown = plan(16, 40);
			const scene = mount({ ...sown,
				layers: [{ id: 9, name: "Irrigation", type: "irrigation" }],
				objects: [{ id: 1, name: "Outil", family: "other", upload: { url: "/outil.bin", index: model.index } }],
				decor: Array.from({ length: 60 }, (_, i) => ({ id: i + 1, kit: "objet-materiel", object: 1, building: null, seed: i, angle: 0, size: 1, layer: 9, width: null, model: null, diameter: null, laying: null, hedge: false, gate: null, zone: null, plot: null, trace: null, coordinates: [sown.center[0] - .0004 - .00004 * (i % 10), sown.center[1] + .00004 * Math.floor(i / 10)] }))
			});

			look(scene, 20, 20, 3);
			rest(scene);

			const drawn = { cubes: last.triangles };
			const levels = () => [...scene.detail.levels.values()].filter(level => level > 0).length;

			// Les cultures et les cubes tiennent largement, les modèles arrivés ne tiennent plus
			const ceiling = scene.detail.constructor.CEILING = Math.round(last.triangles * 1.2);
			scene.detail.renew();
			rest(scene);
			const whole = levels();

			arrive();
			await new Promise(resolve => setTimeout(resolve, 0));
			frame(scene);
			drawn.arrived = last.triangles;
			const lightened = levels();

			// Ce que fait l\'interrupteur d\'un calque ajouté
			const { layers } = scene.decor;
			const toggle = shown => {
				layers.hidden[shown ? "delete" : "add"](9);
				scene.decor.layersChanged();
			};

			toggle(false);
			rest(scene);
			const hidden = levels();

			toggle(true);
			frame(scene);
			drawn.shown = last.triangles;

			scene.detail.constructor.CEILING = Infinity;
			scene.detail.renew();
			rest(scene);

			emit({ drawn, ceiling, weight: last.triangles, whole, lightened, hidden });
		');

		$ceiling = $result['ceiling'] ?? 0;

		$this->assertTrue(($result['drawn']['cubes'] ?? PHP_INT_MAX) < $ceiling and ($result['weight'] ?? 0) > $ceiling, 'le plafond passe entre la scène sans le modèle et la scène avec lui : '.json_encode($result));
		$this->assertEquals(0, $result['whole'] ?? NULL, 'avant le modèle, les cultures sont pleines');
		$this->assertTrue(($result['drawn']['arrived'] ?? PHP_INT_MAX) <= $ceiling, 'à l\'image qui suit l\'arrivée du modèle : '.($result['drawn']['arrived'] ?? 'rien').' triangles pour '.$ceiling);
		$this->assertTrue(($result['lightened'] ?? 0) > 0, 'des cultures s\'allègent à son arrivée');
		$this->assertEquals(0, $result['hidden'] ?? NULL, 'le calque caché, les cultures reprennent leur forme pleine');
		$this->assertTrue(($result['drawn']['shown'] ?? PHP_INT_MAX) <= $ceiling, 'à l\'image qui suit le calque remontré : '.($result['drawn']['shown'] ?? 'rien').' triangles pour '.$ceiling);

	}

	/**
	 * Le paysage arrive bien après les cultures, s'éteint sans que le jour change, et ne dessine que ce que la vue montre : ouvert de près, il
	 * pèse quelques arbres, et tout un bois dès que la vue recule. Il se monte pendant plusieurs secondes, où une lecture change le jour.
	 */
	public function testTheCeilingHoldsWithTheLandscape(): void {

		$result = $this->run('
			// Le paysage tel que la scène le monte et le retire, sans l\'IGN : un bois de deux mille arbres autour des planches, en modèle de loin puis de près
			const { MapSceneLandscape } = vm.runInThisContext("({ MapSceneLandscape })");
			MapSceneLandscape.load = () => Promise.resolve({});
			MapSceneLandscape.prototype.season = () => {};
			let building = true;
			MapSceneLandscape.prototype.steps = function*() {
				yield;
				const items = Array.from({ length: 2000 }, (_, i) => ({ x: 80 + (i % 50) * 8, n: -150 + Math.floor(i / 50) * 8, y: 0, t: 0, s: 1, h: 1, c: 1, d: i }));
				this.kinds = [["loin", 40, { min: 0, max: 11 }], ["pres", 300, { min: 11, max: 1e9 }]].map(([name, tri, seen]) => ({ name, tri, ...seen, family: "tree", items, material: new THREE.MeshBasicMaterial(), geometry: new THREE.BufferGeometry().setAttribute("position", new THREE.BufferAttribute(new Float32Array(tri * 9), 3)) }));
				// Les arbres tirés, le montage dure encore
				while(building) yield;
				Object.assign(this, { still: 0, day: 1, uniforms: { pTime: { value: 0 } } });
				yield* this.seedMatrices();
				this.s.scene.add(this.group);
			};
			const stored = new Map();
			globalThis.localStorage = { getItem: key => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value), removeItem: key => stored.delete(key) };
			let click = null;
			// La ligne « Paysage » de la carte des calques
			const blank = any(), row = new Proxy({ dataset: { structure: "900001", user: "", url: "/paysage" }, addEventListener: (type, listener) => { click = listener; } }, { get: (own, key) => own[key] ?? blank[key] });

			// Il s\'allume au clic : le plafond se lit d\'abord sans lui
			MapSceneLandscape.remember({ qs: () => row }, false);
			const scene = mount(plan(24, 40), { "[data-scene-landscape]": row });
			const levels = () => [...scene.detail.levels.values()].filter(level => level > 0).length;
			const far = () => look(scene, 200, 0, 1.5), near = () => look(scene, 20, 20, 60);
			const at = move => { move(); frame(scene); const first = last.triangles; rest(scene); return { first, still: last.triangles, lightened: levels() }; };
			const wait = async () => { for(let i = 0; i < 20; i++) await new Promise(resolve => setTimeout(resolve, 0)); }, press = () => { click(); return wait(); };

			const bare = at(far), forest = 2000 * 40;
			// Les cultures seules tiennent, le bois en plus ne tient plus
			const ceiling = scene.detail.constructor.CEILING = bare.still + forest / 2;
			scene.detail.renew();
			const before = at(near), alone = at(far);

			// Un plafond que les cultures passent à elles seules, sans paysage, puis pendant qu\'il se monte
			const tight = { ceiling: scene.detail.constructor.CEILING = Math.round(bare.still * .7) };
			scene.detail.renew();
			tight.without = at(far);
			await press();
			scene.detail.renew();
			tight.during = at(far);
			tight.mounted = scene.landscape?.mounted;
			scene.detail.constructor.CEILING = ceiling;
			scene.detail.restore();

			near();
			building = false;
			await wait();
			const mounted = scene.landscape?.mounted === true, close = at(near), away = at(far);
			await press();
			const off = { gone: scene.landscape === null, ...at(far) };
			emit({ forest, ceiling, bare, alone, tight, mounted, close, away, off });
		');

		$ceiling = $result['ceiling'] ?? 0;

		$this->assertTrue($result['mounted'] ?? FALSE, 'le scénario monte le paysage');
		$this->assertEquals([$result['bare']['still'], 0], [$result['alone']['still'], $result['alone']['lightened']], 'sans lui, les cultures tiennent sous le plafond, pleines');

		$tight = $result['tight'];

		$this->assertEquals(FALSE, $tight['mounted'], 'le scénario lit le plafond pendant le montage du paysage');
		$this->assertTrue($tight['without']['lightened'] > 0 and $tight['without']['still'] <= $tight['ceiling'], 'sous un plafond plus bas, les cultures s\'allègent sans lui : '.json_encode($tight));
		$this->assertEquals($tight['without'], $tight['during'], 'et pas autrement tant qu\'il se monte, rien de lui n\'étant dessiné');

		$this->assertTrue($result['close']['still'] < $ceiling and $result['close']['lightened'] === 0, 'ouvert de près, il ne dessine que quelques arbres, et les cultures restent pleines : '.json_encode($result['close']));
		$this->assertTrue($result['away']['lightened'] > 0 and $result['bare']['still'] + $result['forest'] > $ceiling, 'de loin, le bois et les cultures pleines passeraient le plafond : elles s\'allègent');
		$this->assertTrue(max($result['away']['first'], $result['away']['still']) <= $ceiling, 'la vue recule, et le compte reste sous le plafond dès la première image : '.json_encode($result['away']).' pour '.$ceiling);
		$this->assertTrue($result['off']['gone'], 'le paysage s\'éteint');
		$this->assertEquals([$result['bare']['still'], 0], [$result['off']['still'], $result['off']['lightened']], 'éteint, les cultures reviennent entières');

	}

	/**
	 * Paysage allumé, le plan s'ouvre sur la vue que la liste donne à « Toute la ferme », enseigne comprise, et non sur le cadrage des planches
	 * seules, qu'il y pousse quelque chose ou non. Éteint, il s'ouvre de près, ou sur ses planches quand rien n'y pousse.
	 */
	public function testThePlanOpensOnTheViewOfTheWholeFarm(): void {

		$result = $this->run('
			const { MapSceneLandscape } = vm.runInThisContext("({ MapSceneLandscape })");
			// Le paysage ne se monte pas : la vue ne l\'attend pas pour s\'ouvrir
			MapSceneLandscape.load = () => new Promise(() => {});
			let shown = true;
			MapSceneLandscape.shown = () => shown;

			const state = ({ camera, controls }) => [camera.zoom, controls.minZoom, ...controls.target.toArray()].map(value => Math.round(value * 1e6) / 1e6);
			const opened = (lit, farm = plan(24, 40)) => {
				shown = lit;
				const scene = mount(farm, { "[data-scene-landscape]": any() });
				scene.ambience.landIntro();
				const open = state(scene);
				scene.zone = null;
				scene.landscaped = true;
				scene.controls.minZoom = scene.zoomFloor(scene.usable(), false);
				scene.frameChosen(THREE);
				return { open, list: state(scene) };
			};
			const fallow = { ...plan(24, 40), places: [], series: [] };
			const cases = { whole: opened(true), near: opened(false), fallow: opened(true, fallow) };

			// Un plan sans culture, rien de vivant à montrer de près : il s\'ouvre sur ses planches, et l\'allumage part de là
			shown = false;
			const bare = mount(fallow, { "[data-scene-landscape]": any() }), list = () => { bare.frameChosen(THREE); return state(bare); };
			bare.ambience.landIntro();
			cases.bare = [state(bare)];
			bare.setLandscaped(true);
			bare.landscape = { mounted: true };
			bare.followLandscape();
			[0, 4000].forEach(time => bare.ambience.fly(time, bare.camera, bare.controls));
			cases.bare.push(state(bare), list());
			emit(cases);
		');

		$this->assertEquals($result['whole']['list'] ?? NULL, $result['whole']['open'] ?? FALSE, 'la vue de la liste');
		$this->assertEquals($result['whole']['list'] ?? NULL, $result['near']['list'] ?? FALSE, 'la même que le plan ouvert de près donne ensuite, paysage allumé');
		$this->assertDiffer($result['near']['list'] ?? NULL, $result['near']['open'] ?? NULL, 'et qui n\'est pas celle où il s\'ouvre');
		$this->assertEquals($result['fallow']['list'] ?? NULL, $result['fallow']['open'] ?? FALSE, 'un jour sans culture, il s\'ouvre sur la même vue');
		$this->assertDiffer($result['bare'][0] ?? NULL, $result['fallow']['open'] ?? NULL, 'et non sur ses planches seules');

		[$open, $lit, $list] = $result['bare'] ?? [NULL, NULL, FALSE];

		$this->assertEquals($list, $lit, 'ouvert sur toutes ses planches, le paysage allumé ensuite mène à la même vue');
		$this->assertDiffer($open, $lit, 'qui a changé');

	}

	/**
	 * Le plan de plusieurs lieux s'ouvrait sans galettes ni distances, dans une autre vue que celle du paysage, puis tout changeait à son arrivée.
	 * Ce que la première image montre ne bouge plus. Paysage éteint, elle a d'emblée les galettes resserrées. Un seul lieu garde ses deux ouvertures.
	 */
	public function testTheFirstImageOfSeveralPlacesIsTheOneTheLandscapeWillHave(): void {

		$result = $this->run('
			const { MapSceneLandscape, MapSceneBreak } = vm.runInThisContext("({ MapSceneLandscape, MapSceneBreak })");
			MapSceneLandscape.load = () => new Promise(() => {});
			// Une tranche de la coupe par image, quelle que soit la vitesse de la machine
			MapSceneBreak.FIRST = 0;
			let shown = true;
			MapSceneLandscape.shown = () => shown;

			const near = plan(24, 40), [lng, lat] = near.center, far = [[500, 0], [530, 0], [530, 30], [500, 30], [500, 0]];
			const farms = { one: near, two: { ...near, zones: [...near.zones, { ...near.zones[0], id: 2, coordinates: far.map(([x, n]) => [lng + x / (111320 * Math.cos(lat * Math.PI / 180)), lat + n / 110540]) }] } };
			const state = ({ camera, controls }) => [camera.zoom, controls.minZoom, ...controls.target.toArray()].map(value => Math.round(value * 1e6) / 1e6 + 0);
			const opened = (farm, lit) => {
				shown = lit;
				const scene = mount(farm, { "[data-scene-landscape]": any() }), { renderer } = scene, seen = [], draw = renderer.render;
				scene.ambience.landIntro();
				// Ce que la première image a sous les yeux : la coupe que le sol lit, ses distances et leur trait
				renderer.render = (...given) => { const cut = scene.break; seen.push(cut && [cut.shown, cut.uniforms.rMap.value === cut.texture, scene.scene.children.includes(cut.group), cut.tags.map(({ label }) => label.position.toArray().map(Math.round))]); return draw.apply(renderer, given); };
				let images = 0;
				while(seen.length === 0 && images < 1e4) { renderer.loop(clock += 16); images++; }
				// Un geste sur le décor refait la coupe, sauf sous un paysage, même en montage, qui s\'en charge
				let renewed = 0;
				if(scene.break) scene.break.renew = () => { renewed++; };
				const told = [null, { mounted: false, frame() {}, spare: () => 0 }].map(landscape => { scene.landscape = landscape; renewed = 0; renderer.loop(clock += 16); return renewed; });
				return { state: state(scene), told, near: scene.break && scene.break.near, first: seen[0], waited: images > 1, texture: scene.break && createHash("md5").update(Buffer.from(scene.break.values.buffer)).digest("hex") };
			};
			emit(Object.fromEntries(Object.entries(farms).map(([name, farm]) => [name, [opened(farm, false), opened(farm, true)]])));
		');

		[$off, $on] = $result['two'] ?? [NULL, NULL];

		foreach(['éteint' => $off, 'allumé, avant même qu\'il ne soit lu' => $on] as $case => $opened) {
			$this->assertEquals([TRUE, TRUE, TRUE], array_slice($opened['first'] ?? [], 0, 3), 'deux lieux, paysage '.$case.' : la première image a la coupe sous le sol, et ses distances');
			$this->assertEquals(1, count($opened['first'][3] ?? []), 'une distance entre deux lieux');
			$this->assertTrue($opened['waited'] ?? FALSE, 'elle attend que la coupe soit faite');
			$this->assertEquals([1, 0], $opened['told'] ?? NULL, 'la coupe suit le décor à chaque image, sauf sous un paysage');
		}

		$this->assertEquals([TRUE, FALSE], [$off['near'] ?? NULL, $on['near'] ?? NULL], 'paysage éteint, la terre se tient au plus près des parcelles');
		$this->assertTrue(($off['state'][1] ?? 0) > ($on['state'][1] ?? 1), 'et le plancher du zoom la serre');

		[$off, $on] = $result['one'] ?? [NULL, NULL];

		$this->assertEquals([NULL, FALSE, NULL], [$off['first'] ?? NULL, $off['waited'] ?? NULL, $off['texture'] ?? NULL], 'un seul lieu : aucune coupe, et la première image n\'attend rien');
		$this->assertDiffer($on['state'] ?? NULL, $off['state'] ?? NULL, 'il s\'ouvre de près quand le paysage est éteint');

	}

	/**
	 * Le paysage s'éteint : les galettes se resserrent sur leurs parcelles, et la vue de toute la ferme va les montrer entières. Une vue plus proche ne
	 * bouge pas. Rallumé, il rend les galettes et la vue d'avant.
	 */
	public function testTheViewFollowsTheGroundThatTightensAroundThePlots(): void {

		$result = $this->run('
			const { MapSceneLandscape, MapSceneDecor, ScenePlanLand } = vm.runInThisContext("({ MapSceneLandscape, MapSceneDecor, ScenePlanLand })");
			MapSceneLandscape.load = () => new Promise(() => {});
			let shown = true, posing = null;
			MapSceneLandscape.shown = () => shown;
			MapScene.prototype.usable = () => .6;
			MapSceneDecor.prototype.attach = function({ switched }) { this.switched = posing = switched; };

			const base = plan(24, 40), [lng, lat] = base.center, far = [[500, 0], [530, 0], [530, 30], [500, 30], [500, 0]];
			const farm = { ...base, landscape: true, zones: [...base.zones, { ...base.zones[0], id: 2, coordinates: far.map(([x, n]) => [lng + x / (111320 * Math.cos(lat * Math.PI / 180)), lat + n / 110540]) }] };
			const opened = (lit, plan = farm) => { shown = lit; const scene = mount(plan, { "[data-scene-landscape]": any() }, {}); scene.ambience.landIntro(); frame(scene); return scene; };
			const state = ({ camera, controls }) => [camera.zoom, controls.minZoom, controls.target.x, controls.target.z].map(value => Math.round(value * 100) / 100 + 0);
			// Joue les images d\'un vol et du montage d\'une coupe, et rend le plus grand saut du zoom d\'une image à l\'autre
			const play = scene => { let jump = 0; for(let i = 0; i < 4000 && (i < 300 || scene.break?.next); i++) { const { zoom } = scene.camera; frame(scene); jump = Math.max(jump, Math.abs(scene.camera.zoom / zoom - 1)); } return jump < .05; };
			const lit = scene => { scene.landscape = { mounted: true, frame() {}, spare: () => 0, changed() {}, dispose() {}, next: null }; };
			const turn = (scene, on) => { scene.showLandscape(farm, on); if(on) lit(scene); return play(scene); };
			// Les galettes, à quarante mètres des parcelles, tiennent dans la part visible
			const holds = ({ camera, geometry }) => { camera.updateMatrixWorld(); return geometry.land.islands.flatMap(island => ScenePlanLand.swollen(geometry.land.moved(island), 40)).every(({ x, n }) => { const p = new THREE.Vector3(x, 0, -n).project(camera); return Math.abs(p.x) < 1 && p.y < 1 && (1 - p.y) / 2 < .6; }); };
			const plots = ({ geometry }) => JSON.stringify([...geometry.zones.values()]);

			const scene = opened(true);
			lit(scene); play(scene);
			const whole = [state(scene)], cuts = [scene.break], where = plots(scene), smooth = [turn(scene, false)];
			whole.push(state(scene)); cuts.push(scene.break);
			const entire = holds(scene);
			smooth.push(turn(scene, true)); whole.push(state(scene)); cuts.push(scene.break);
			smooth.push(turn(scene, false)); whole.push(state(scene)); cuts.push(scene.break);

			const close = opened(true);
			lit(close); play(close);
			close.camera.zoom *= 5; close.camera.updateProjectionMatrix(); close.controls.target.x += 12; close.camera.position.x += 12;
			const at = scene => [scene.camera.zoom, ...scene.camera.position.toArray(), ...scene.controls.target.toArray()].map(value => Math.round(value * 1e4) / 1e4), views = [at(close)];
			turn(close, false); views.push(at(close)); const tightened = close.break.near;
			turn(close, true); views.push(at(close));

			// Ouvert paysage éteint, puis la pose du décor s\'ouvre et se ferme
			const off = opened(false);
			play(off);
			const pose = [[state(off), off.break.near]];
			for(const active of [true, false]) { off.decor.active = active; posing(); play(off); pose.push([state(off), off.break.near]); }

			// Allumé, le paysage ne rend rien
			const missing = opened(true), empty = [missing.break.near];
			missing.landscapeMissing = true; play(missing);
			empty.push(missing.break.near, missing.composing);

			// Une photo prise juste après l\'extinction
			const photo = opened(true), waits = [photo.composing];
			photo.showLandscape(farm, false); frame(photo); waits.push(photo.composing);
			play(photo); waits.push(photo.composing);

			const one = opened(true, { ...base, landscape: true });
			lit(one); play(one);
			turn(one, false);
			emit({ whole, near: cuts.map(cut => cut.near), kept: [cuts[2] === cuts[0], cuts[3] === cuts[1]], still: plots(scene) === where, smooth, entire, views, tightened, pose, empty, emptied: state(missing), waits, one: [one.break, one.gathered] });
		');

		[$lit, $off, $back, $again] = $result['whole'] ?? array_fill(0, 4, [0, 0]);

		$this->assertEquals([FALSE, TRUE, FALSE, TRUE], $result['near'] ?? NULL, 'éteint, la terre se resserre ; rallumé, elle revient');
		$this->assertEquals([TRUE, TRUE], $result['kept'] ?? NULL, 'chacune des deux coupes ressert, sans se remonter');
		$this->assertTrue($result['still'] ?? FALSE, 'les parcelles ne bougent pas');
		$this->assertTrue($off[1] > $lit[1], 'le plancher du zoom serre les galettes resserrées : '.json_encode($result['whole'] ?? NULL));
		$this->assertTrue($result['entire'] ?? FALSE, 'et la vue de toute la ferme les montre entières');
		$this->assertEquals([$lit, $off], [$back, $again], 'rallumé, la vue d\'avant revient, et éteint de nouveau, l\'autre');
		$this->assertEquals([TRUE, TRUE, TRUE], $result['smooth'] ?? NULL, 'le zoom ne saute jamais de plus de 5 % d\'une image à l\'autre');

		$this->assertTrue($result['tightened'] ?? FALSE, 'vue de près, la terre se resserre aussi');
		$this->assertEquals(1, count(array_unique($result['views'] ?? [], SORT_REGULAR)), 'et la vue reste au même endroit, éteint comme rallumé : '.json_encode($result['views'] ?? NULL));

		$this->assertEquals([$off, TRUE], $result['pose'][0] ?? NULL, 'ouvert paysage éteint, le plan montre d\'emblée la même chose');
		$this->assertEquals([FALSE, TRUE], array_column(array_slice($result['pose'] ?? [], 1), 1), 'la pose du décor, qui va plus loin, a la plus grande terre, et la rend en se fermant');
		$this->assertEquals($off, $result['pose'][2][0] ?? NULL, 'sans que la vue en garde rien');

		$this->assertEquals([[FALSE, TRUE, FALSE], $off], [$result['empty'] ?? NULL, $result['emptied'] ?? NULL], 'un paysage qui n\'a rien rendu s\'éteint, et le plan montre la même chose qu\'éteint à la main');
		$this->assertEquals([FALSE, TRUE, FALSE], $result['waits'] ?? NULL, 'une photo attend que la terre se soit resserrée');

		$this->assertEquals([NULL, TRUE], $result['one'] ?? NULL, 'un seul lieu n\'a toujours pas de coupe');

	}

	/**
	 * Le relief basculé remonte la scène, souvent avant que le paysage allumé d'emblée ne se voie. La vue de l'utilisateur reste la sienne, et
	 * celle de toute la ferme aussi, sans survol, quand le paysage se montre et déplace l'enseigne.
	 */
	public function testAReliefToggledBeforeTheLandscapeShowsKeepsTheView(): void {

		$result = $this->run('
			const { MapSceneLandscape, MapSceneDecor } = vm.runInThisContext("({ MapSceneLandscape, MapSceneDecor })");
			MapSceneLandscape.load = () => new Promise(() => {});
			MapSceneLandscape.shown = () => true;
			// La carte des calques et la pose ne sont pas de ce scénario
			Object.assign(MapSceneDecor.prototype, { suspend: () => null, resume: () => {} });
			// Ce que `restart()` passe à la scène neuve
			const { draw } = MapScene.prototype;
			let resumed = null;
			MapScene.prototype.draw = function(...given) { this.resumed = resumed; return draw.apply(this, given); };

			// Le zoom, son plancher, et le point du sol que la vue regarde
			const state = ({ camera, controls: { minZoom, target } }) => {
				const sight = camera.position.clone().sub(target), { x, z } = target.clone().addScaledVector(sight, -target.y / sight.y);
				return [camera.zoom, minZoom, x, -z].map(value => Math.round(value * 1000) / 1000 + 0);
			};
			// Le paysage plante l\'enseigne plus au fond, à l\'image
			const farther = (scene, metres) => {
				const { home } = scene.sign, move = ({ x, n }) => ({ x: x - metres, n: n + metres }), place = { at: move(home.at), raise: 0, footprint: home.footprint.map(move) };
				for(const _ of scene.sign.draw(place));
				scene.moveSign(THREE, place);
			};
			const opened = () => mount(plan(24, 40), { "[data-scene-landscape]": any() });
			// En hauteur, la vue aurait de quoi glisser jusqu\'à elle
			Object.assign(sizes, { clientWidth: 390, clientHeight: 844 });
			const toggled = act => {
				resumed = null;
				const scene = opened();
				act(scene);
				resumed = scene.suspend();
				const before = state(scene), next = opened(), flies = (next.ambience.flight !== null), seen = [state(next)];
				frame(next);
				seen.push(state(next));
				next.landscape = { mounted: true, frame() {}, spare: () => 0 };
				farther(next, 100);
				for(let i = 0; i < 400; i++) frame(next);
				const after = state(next);
				next.zone = null;
				next.frameChosen(THREE);
				return { before, flies, seen, after, list: state(next) };
			};
			const land = scene => scene.ambience.landIntro();
			emit({
				flying: toggled(scene => { for(let i = 0; i < 30; i++) frame(scene); }),
				moved: toggled(scene => { land(scene); scene.camera.zoom *= 3; scene.controls.target.x += 12; scene.camera.position.x += 12; }),
				chosen: toggled(scene => { scene.zone = 1; scene.frameChosen(THREE); })
			});
		');

		foreach(['flying' => 'basculé pendant le survol d\'ouverture', 'moved' => 'une vue déplacée', 'chosen' => 'une parcelle choisie'] as $case => $label) {
			['before' => $before, 'flies' => $flies, 'seen' => $seen] = $result[$case] ?? ['before' => NULL, 'flies' => NULL, 'seen' => FALSE];
			$this->assertEquals([$before, $before], $seen, $label.' : la scène remontée la retrouve, à la première image aussi');
			$this->assertFalse($flies, $label.' : sans survol');
		}

		$this->assertEquals($result['flying']['before'] ?? NULL, $result['flying']['after'] ?? FALSE, 'le paysage se montre, et la vue de toute la ferme ne bouge pas');
		$this->assertEquals($result['flying']['list'] ?? NULL, $result['flying']['after'] ?? FALSE, 'c\'est celle que la liste donne');
		$this->assertEquals($result['moved']['before'] ?? NULL, $result['moved']['after'] ?? FALSE, 'le paysage se montre, et la vue déplacée reste où elle est');
		$this->assertEquals($result['chosen']['before'] ?? NULL, $result['chosen']['after'] ?? FALSE, 'comme celle de la parcelle choisie');

	}

	/**
	 * Ce qui arrive entre la demande du paysage et sa réponse, à chaque ouverture : il se monte si son interrupteur est allumé quand elle
	 * arrive, une seule fois, et jamais dans une scène fermée. Le stockage du navigateur n'en décide pas.
	 */
	public function testTheLandscapeFollowsItsSwitchWhileItIsRead(): void {

		$result = $this->run('
			const { MapSceneLandscape } = vm.runInThisContext("({ MapSceneLandscape })");
			let built = 0;
			MapSceneLandscape.prototype.season = () => {};
			MapSceneLandscape.prototype.steps = function*() { built++; Object.assign(this, { kinds: [], still: 0, day: 1, uniforms: { pTime: { value: 0 } } }); this.s.scene.add(this.group); };

			const key = "map-scene-landscape-hidden-900001-12", stored = new Map();
			const kept = { getItem: name => stored.get(name) ?? null, setItem: (name, value) => stored.set(name, value), removeItem: name => stored.delete(name) };
			const refused = Object.fromEntries(Object.keys(kept).map(name => [name, () => { throw new Error("stockage refusé"); }]));
			let watched = [];
			globalThis.ResizeObserver = class { constructor(changed) { this.changed = changed; watched.push(this); } observe() {} disconnect() {} };

			// Une page dont le paysage se lit : `click()` est celui de l\'interrupteur, `answer()` répond à toutes les demandes en attente,
			// `fail()` les fait échouer, et `state()` dit si l\'interrupteur est allumé, si le paysage se voit, combien se sont montés et ce que le
			// navigateur retient
			const visit = (storage = kept) => {
				globalThis.localStorage = storage;
				stored.clear();
				built = 0;
				watched = [];
				let click = null;
				const waiting = [], lit = new Set(), blank = any(), row = new Proxy({ dataset: { structure: "900001", user: "12", url: "/paysage" }, addEventListener: (type, listener) => { click = listener; } }, { get: (own, name) => own[name] ?? blank[name] });
				MapSceneLandscape.load = () => new Promise((resolve, reject) => waiting.push({ resolve, reject }));
				const scene = mount(plan(4, 20), { "[data-scene-landscape]": row, "[data-scene-landscape] .field-switch": { classList: { toggle: (name, on) => on ? lit.add(name) : lit.delete(name) } } });
				const play = async () => { for(let i = 0; i < 400; i++) frame(scene); for(let i = 0; i < 5; i++) await new Promise(resolve => setTimeout(resolve)); frame(scene); };
				return { scene, play, click: () => click(), answer: landscape => { waiting.splice(0).forEach(({ resolve }) => resolve(landscape)); return play(); }, fail: () => { waiting.splice(0).forEach(({ reject }) => reject(new Error("réseau"))); return play(); }, state: () => [[...lit].join(), scene.landscape?.mounted === true, built, [...stored.keys()].join()] };
			};
			const cases = {};

			const lit = visit();
			await lit.answer({});
			cases.lit = lit.state();

			for(const [name, storage] of [["off", kept], ["refused", refused]]) {
				const { click, answer, state } = visit(storage);
				click();
				await answer({});
				cases[name] = state();
			}

			const twice = visit();
			twice.click();
			twice.click();
			await twice.answer({});
			cases.twice = twice.state();

			const elsewhere = visit();
			stored.set(key, "1");
			await elsewhere.answer({});
			cases.elsewhere = elsewhere.state();

			const closed = visit();
			closed.scene.close();
			closed.scene.renderer = { loop() {} };
			await closed.answer({});
			cases.closed = [closed.scene.landscape, built];

			// La page s\'ouvre dans un canevas sans taille : la vue se cadre quand il en prend une, après la lecture
			const { clientWidth, clientHeight } = sizes;
			Object.assign(sizes, { clientWidth: 0, clientHeight: 0 });
			const hidden = visit();
			const loop = hidden.scene.renderer.loop;
			hidden.scene.renderer.loop = () => {};
			await hidden.answer({});
			Object.assign(sizes, { clientWidth, clientHeight });
			hidden.scene.observer.changed();
			hidden.scene.renderer.loop = loop;
			await hidden.play();
			cases.hidden = hidden.state();

			// De même, sans rien à montrer, puis le premier clic
			for(const [name, read] of [["hiddenEmpty", visited => visited.answer(null)], ["hiddenFailed", visited => visited.fail()]]) {
				Object.assign(sizes, { clientWidth: 0, clientHeight: 0 });
				const visited = visit();
				await read(visited);
				Object.assign(sizes, { clientWidth, clientHeight });
				visited.scene.observer.changed();
				await visited.play();
				const seen = [visited.state(), visited.scene.landscaped];
				visited.click();
				cases[name] = [...seen, visited.state()];
			}

			// Éteinte avant ce cadrage, et la lecture qui répond ensuite
			Object.assign(sizes, { clientWidth: 0, clientHeight: 0 });
			const early = visit();
			early.click();
			Object.assign(sizes, { clientWidth, clientHeight });
			early.scene.observer.changed();
			await early.play();
			await early.answer({});
			cases.early = [early.state(), early.scene.landscaped];

			const empty = visit();
			await empty.answer(null);
			cases.empty = empty.state();

			// Une lecture en échec, que le geste suivant redemande (`ReliefToggle`), et qui rend cette fois un paysage
			const failed = visit();
			await failed.fail();
			cases.failed = failed.state();
			failed.click();
			await failed.play();
			cases.again = failed.state();
			await failed.answer({});
			cases.found = failed.state();

			emit(cases);
		');

		$key = 'map-scene-landscape-hidden-900001-12';
		$shown = ['field-switch-on', TRUE, 1, ''];

		$this->assertEquals($shown, $result['lit'] ?? NULL, 'allumé, il se monte');
		$this->assertEquals(['field-switch-off', FALSE, 0, $key], $result['off'] ?? NULL, 'éteint pendant la lecture, il ne se monte pas');
		$this->assertEquals(['field-switch-off', FALSE, 0, ''], $result['refused'] ?? NULL, 'de même quand le navigateur refuse de retenir le choix');
		$this->assertEquals($shown, $result['twice'] ?? NULL, 'éteint puis rallumé pendant la lecture, il se monte une fois');
		$this->assertEquals(['field-switch-on', TRUE, 1, $key], $result['elsewhere'] ?? NULL, 'éteint dans un autre onglet, il se monte ici, où l\'interrupteur est allumé');
		$this->assertEquals([NULL, 0], $result['closed'] ?? NULL, 'une scène fermée pendant la lecture ne monte rien');
		$this->assertEquals($shown, $result['hidden'] ?? NULL, 'lu avant que la vue d\'ouverture ne soit cadrée, il se monte');

		foreach(['hiddenEmpty' => 'vide', 'hiddenFailed' => 'en échec'] as $case => $label) {
			$this->assertEquals([['field-switch-off', FALSE, 0, ''], FALSE, ['field-switch-on', FALSE, 0, '']], $result[$case] ?? NULL, 'une lecture '.$label.' avant ce cadrage l\'éteint une fois la vue cadrée, et le premier clic le rallume');
		}

		$this->assertEquals([['field-switch-off', FALSE, 0, $key], FALSE], $result['early'] ?? NULL, 'éteinte avant ce cadrage, elle ne monte ni ne cadre aucun paysage');

		$this->assertEquals(['field-switch-off', FALSE, 0, ''], $result['empty'] ?? NULL, 'une lecture vide l\'éteint sans retenir ce choix pour l\'utilisateur');
		$this->assertEquals(['field-switch-off', FALSE, 0, ''], $result['failed'] ?? NULL, 'une lecture en échec aussi');
		$this->assertEquals(['field-switch-on', FALSE, 0, ''], $result['again'] ?? NULL, 'rallumé, il le reste le temps de la nouvelle lecture');
		$this->assertEquals($shown, $result['found'] ?? NULL, 'qui le montre');

	}

	/**
	 * Un membre devant la carte des calques, avec ou sans calque ajouté, avec ou sans paysage lu à l'IGN, et le visiteur de la page partagée :
	 * ce que `lines()` lit de la scène montée, décor réel compris.
	 */
	const LINES = '
		const { MapSceneLandscape, MapSceneLayer } = vm.runInThisContext("({ MapSceneLandscape, MapSceneLayer })");
		const stored = new Map();
		globalThis.localStorage = { getItem: name => stored.get(name) ?? null, setItem: (name, value) => stored.set(name, value), removeItem: name => stored.delete(name) };
		globalThis.Lime = any();
		let asked = 0;
		MapSceneLandscape.load = () => { asked++; return new Promise(() => {}); };

		// Un arbre du décor de la structure et un autre dans son calque ajouté, si elle en a un
		const farm = plan(4, 20), [lng, lat] = farm.center;
		const tree = (id, layer) => ({ id, kit: "arbre", seed: id, coordinates: [lng + id * 1e-4, lat - 3e-4], angle: 0, size: 1, trace: null, zone: null, plot: null, building: null, object: null, width: null, model: null, diameter: null, laying: null, layer, hedge: null, gate: null });
		const lines = ({ added = false, ign = true, visitor = false, keep = {} } = {}) => {
			stored.clear();
			Object.entries(keep).forEach(([name, value]) => stored.set(name, value));
			asked = 0;
			const lit = new Set(), blank = any();
			let click = null, pose = null;
			const row = new Proxy({
				dataset: { structure: "900001", user: visitor ? "" : "12", url: "/paysage" },
				addEventListener: (type, listener) => { click = listener; }
			}, { get: (own, name) => own[name] ?? blank[name] });
			const card = new Proxy({ dataset: { structure: "900001", user: "12" }, qs: selector => (selector === "[data-scene-layers-row]") ? null : any(), qsa: () => [], classList: { contains: () => true, toggle() {} } }, { get: (own, name) => own[name] ?? blank[name] });
			const button = new Proxy({ addEventListener: (type, listener) => { pose = listener; } }, { get: (own, name) => own[name] ?? blank[name] });
			const scene = mount({ ...farm, layers: added ? [{ id: 9, name: "Irrigation", type: "irrigation" }] : [], decor: [tree(1, null), ...(added ? [tree(2, 9)] : [])] }, {
				...(ign ? { "[data-scene-landscape]": row, "[data-scene-landscape] .field-switch": { classList: { toggle: (name, on) => on ? lit.add(name) : lit.delete(name) } } } : {}),
				...(visitor ? {} : { "[data-scene-layers-card]": card, "[data-scene-decor]": button })
			}, visitor ? { public: "true" } : {});
			if(visitor === false) {
				// Le modèle de ligne, que la page rend et que ce scénario ne range pas
				scene.decor.layers.template = { content: { firstElementChild: { cloneNode: () => any() } } };
				scene.decor.layers.render();
			}
			// L\'interrupteur allumé, ce qui se voit du décor de la structure puis du calque, le calque actif, les lectures du paysage
			const state = () => [lit.has("field-switch-on"), ...scene.decor.elements.map(e => e.root.visible), scene.decor.layers.active, asked];
			return { scene, state, toggle: () => { click(); return state(); }, pose: () => { pose(); return state(); } };
		};
	';

	/**
	 * Jusqu'au 2026-12-27, un navigateur a pu retenir un décor caché, par la ligne « Décor » puis par la ligne « Paysage ». Il n'en cache plus
	 * rien. Le paysage de l'IGN éteint par sa propre ligne le reste, et un calque ajouté garde son réglage.
	 */
	public function testNothingTheBrowserKeptHidesTheDecor(): void {

		$result = $this->run(self::LINES.'
			const land = "map-scene-landscape-hidden-900001-12", layers = "map-scene-layers-hidden-900001-12", line = "map-scene-landscape-900001-12";
			const kept = (keep, options) => lines({ added: true, ...options, keep }).state();
			const former = { nothing: {}, land: { [land]: "1" }, decor: { [layers]: "[0]" }, both: { [land]: "1", [layers]: "[0]" }, line: { [line]: "hidden" }, added: { [layers]: "[0,9]" }, damaged: { [layers]: "{" } };
			emit({
				ign: Object.values(former).map(keep => kept(keep)),
				bare: Object.values(former).map(keep => kept(keep, { ign: false })),
				visitor: [{ "map-scene-landscape-hidden-900001-": "1" }, { "map-scene-landscape-900001-": "hidden" }].map(keep => kept(keep, { visitor: true }))
			});
		');

		// L'interrupteur, le décor de la structure, celui de son calque ajouté, le calque actif et les lectures du paysage
		$shown = [TRUE, TRUE, TRUE, 0, 1];
		$off = [FALSE, TRUE, TRUE, 0, 0];

		$this->assertEquals([$shown, $off, $shown, $off, $shown, [TRUE, TRUE, FALSE, 0, 1], $shown], $result['ign'] ?? NULL, 'le décor se montre quoi que le navigateur ait retenu, et seul le paysage éteint par sa ligne le reste');
		$this->assertEquals([$off, $off, $off, $off, $off, [FALSE, TRUE, FALSE, 0, 0], $off], $result['bare'] ?? NULL, 'de même sans paysage lu à l\'IGN, où aucune ligne ne s\'allume');
		$this->assertEquals([$off, $shown], $result['visitor'] ?? NULL, 'et chez le visiteur');

	}

	/**
	 * La ligne « Paysage » n'éteint que le paysage de l'IGN, et ne change pas le calque où l'on pose. Le décor n'a pas de ligne : toucher le
	 * calque ajouté qui est actif le lâche, et la pose revient au décor. Masqué, le même geste le remontre.
	 */
	public function testTheLandscapeLineLeavesTheDecor(): void {

		$result = $this->run(self::LINES.'
			const played = (options, act) => { const page = lines(options); return [page.state(), ...act(page)]; };
			emit({
				alone: played({}, ({ toggle }) => [toggle(), toggle()]),
				visitor: played({ added: true, visitor: true }, ({ toggle }) => [toggle(), toggle()]),
				added: played({ added: true }, ({ scene: { decor: { layers } }, toggle, state }) => {
					const touch = act => { layers[act](9); return state(); };
					return [touch("pick"), toggle(), touch("pick"), touch("pick"), touch("switch"), touch("pick")];
				})
			});
		');

		$this->assertEquals([[TRUE, TRUE, 0, 1], [FALSE, TRUE, 0, 1], [TRUE, TRUE, 0, 2]], $result['alone'] ?? NULL, 'éteinte, le décor reste montré');
		$this->assertEquals([[TRUE, TRUE, TRUE, 0, 1], [FALSE, TRUE, TRUE, 0, 1], [TRUE, TRUE, TRUE, 0, 2]], $result['visitor'] ?? NULL, 'chez le visiteur aussi');
		$this->assertEquals([
			[TRUE, TRUE, TRUE, 0, 1],
			[TRUE, TRUE, TRUE, 9, 1],
			[FALSE, TRUE, TRUE, 9, 1],
			[FALSE, TRUE, TRUE, 0, 1],
			[FALSE, TRUE, TRUE, 9, 1],
			[FALSE, TRUE, FALSE, 9, 1],
			[FALSE, TRUE, TRUE, 9, 1]
		], $result['added'] ?? NULL, 'le calque touché devient actif, le reste paysage éteint, se lâche au second geste, et se remontre s\'il est masqué');

	}

	/**
	 * Toucher un élément pendant la pose rend actif son calque, ou le décor s'il n'en a pas, et le choisit du même geste : il fallait d'abord
	 * retoucher la ligne du calque actif. Un objet pris au catalogue, lui, se pose où on l'a pris.
	 */
	public function testTouchingAnElementMovesThePoseToItsLayer(): void {

		$result = $this->run(self::LINES.'
			const { pose, scene: { decor } } = lines({ added: true }), [oak, valve] = decor.elements;
			pose();
			const touch = e => {
				decor.target = () => ({ person: false, e });
				decor.pick = () => ({ ...e.p });
				decor.down({ button: 0, isPrimary: true, clientX: 0, clientY: 0, pointerId: 1, stopImmediatePropagation() {}, preventDefault() {} });
				const seen = [decor.layers.active, decor.selected === e, decor.held?.e === e];
				decor.held?.end();
				return seen;
			};
			decor.layers.pick(9);
			const seen = { decor: touch(oak), added: touch(valve) };
			decor.select(null);
			decor.armed = decor.elements[1];
			emit({ ...seen, armed: touch(oak) });
		');

		$this->assertEquals([0, TRUE, TRUE], $result['decor'] ?? NULL, 'un arbre du décor touché rend la main au décor, se choisit et se laisse glisser');
		$this->assertEquals([9, TRUE, TRUE], $result['added'] ?? NULL, 'un élément d\'un calque ajouté rend le sien actif, de même');
		$this->assertEquals([9, FALSE, FALSE], $result['armed'] ?? NULL, 'un objet en main, rien ne change de calque');

	}

	/**
	 * La pose fermée gardait le calque ajouté actif, et se rouvrait sur lui. « Terminer » et « Annuler » le lâchent, sans remontrer celui qui est
	 * masqué.
	 */
	public function testThePoseReopensOnTheDecor(): void {

		$result = $this->run(self::LINES.'
			const closed = (act, masked = false) => {
				const { pose, scene: { decor } } = lines({ added: true });
				pose();
				decor.layers.pick(9);
				if(masked) decor.layers.switch(9);
				const held = decor.layers.active;
				decor[act === "done" ? "done" : "cancel"]();
				const left = [decor.active, decor.layers.active, decor.layers.isShown(9)];
				pose();
				return [held, ...left, decor.active, decor.layers.active];
			};
			emit([closed("done"), closed("cancel"), closed("done", true)]);
		');

		$this->assertEquals([
			[9, FALSE, 0, TRUE, TRUE, 0],
			[9, FALSE, 0, TRUE, TRUE, 0],
			[9, FALSE, 0, FALSE, TRUE, 0]
		], $result, 'fermée par « Terminer », par « Annuler », puis sur un calque masqué, la pose rouvre sur le décor');

	}

	/**
	 * « Poser » rallumait la ligne « Paysage », qui cachait le décor : la pose s'ouvre désormais sans y toucher.
	 */
	public function testOpeningThePoseLeavesTheLandscapeOff(): void {

		$result = $this->run(self::LINES.'
			const line = "map-scene-landscape-hidden-900001-12", { pose, scene } = lines({ keep: { [line]: "1" } });
			emit([pose(), scene.decor.active, stored.get(line)]);
		');

		$this->assertEquals([[FALSE, TRUE, 0, 0], TRUE, '1'], $result, 'la pose est ouverte, le décor montré, le paysage éteint et le choix gardé');

	}

	/**
	 * Un déplacement s'arrête avant le bord du pré. Le pré gardait la taille de l'ouverture, paysage éteint : allumé, la vue de toute la structure
	 * était tirée hors de son cadrage à la première image, et l'extinction ne la reconnaissait plus.
	 */
	public function testTheMeadowGrowsWithTheLandscape(): void {

		$result = $this->run('
			// Deux parcelles d\'un même lieu, dont la première seule a des planches, et deux lieux à cinq cents mètres
			const near = plan(24, 40), [lng, lat] = near.center, far = [[130, 0], [330, 0], [330, 30], [130, 30], [130, 0]], away = far.map(([x, n]) => [x + 500, n]);
			const [twice, apart] = [far, away].map(outline => ({ ...near, landscape: true, zones: [...near.zones, { ...near.zones[0], id: 2, coordinates: outline.map(([x, n]) => [lng + x / (111320 * Math.cos(lat * Math.PI / 180)), lat + n / 110540]) }] }));
			const opened = (lit, source = twice) => {
				const scene = mount(source), { camera, controls } = scene, meadow = scene.scene.children.find(({ geometry }) => geometry?.type === "CircleGeometry");
				// La frise couvre plus de la moitié du canevas, comme dans une fenêtre basse
				Object.assign(scene, { landscaped: lit, landscape: lit ? landscape : null, usable: () => .4 });
				controls.minZoom = scene.zoomFloor(scene.usable(), false);
				scene.zone = null;
				scene.frameChosen(THREE);
				return { scene, camera, controls, meadow, edge: Infinity };
			};
			const landscape = { mounted: true, frame() {}, spare: () => 0 };
			const state = ({ camera, controls }) => [camera.zoom, controls.minZoom, controls.target.x, -controls.target.z].map(value => Math.round(value * 1000) / 1000 + 0);
			// Ce qui reste de pré entre le bord et le coin de la vue qui en est le plus près, sur toutes les images d\'un vol
			const play = (v, images = 240) => {
				const { scene, camera, meadow } = v;
				for(let i = 0; i < images; i++) {
					frame(scene);
					camera.updateMatrixWorld();
					const look = camera.getWorldDirection(new THREE.Vector3());
					for(const [x, y] of [[-1, -1], [1, -1], [1, 1], [-1, 1]]) {
						const corner = new THREE.Vector3(x, y, 0).unproject(camera);
						corner.addScaledVector(look, -corner.y / look.y);
						v.edge = Math.min(v.edge, meadow.scale.x - Math.hypot(corner.x - meadow.position.x, corner.z - meadow.position.z));
					}
				}
				return state(v);
			};
			const turn = (v, lit) => { v.scene.landscape = lit ? landscape : null; v.scene.setLandscaped(lit); return play(v); };
			// Jusqu\'où l\'utilisateur mène la vue, vers l\'est
			const push = v => { v.controls.target.x += 1e5; v.camera.position.x += 1e5; return play(v, 2)[2]; };

			const v = opened(false), framed = [state(v)], played = [play(v)];
			played.push(turn(v, true));
			v.scene.frameChosen(THREE);
			framed.push(state(v));
			const listed = play(v), back = turn(v, false), reached = push(v);

			// Ouverte paysage allumé, puis poussée au bout du pré avant qu\'il ne s\'éteigne
			const lit = opened(true), whole = state(lit), kept = play(lit), wide = push(lit), pulled = turn(lit, false);

			// Le même plan dans un paysage dix fois plus large
			const vast = opened(false), { framingLandscape: rims } = vast.scene;
			vast.scene.framingLandscape = { ...rims, width: rims.width * 10, height: rims.height * 10, radius: rims.radius * 10 };

			// Ce que la boucle des images mesure dans la page, paysage allumé, la vue posée
			const { getBoundingClientRect: rect } = sizes, still = opened(true);
			let measured = 0;
			play(still, 2);
			sizes.getBoundingClientRect = () => { measured++; return rect(); };
			play(still, 10);
			sizes.getBoundingClientRect = rect;

			// En deux lieux, éteint puis allumé, ou l\'inverse
			const places = [false, true].map(lit => { const v = opened(lit, apart), first = state(v); return [first, play(v), turn(v, lit === false), turn(v, lit), push(v)]; });

			emit({ places, measured, framed, played, listed, back, whole, kept, reached: [push(opened(false)), reached, push(lit), push(vast)], wide: [wide, pulled], edge: [v.edge, lit.edge] });
		');

		[$off, $on] = $result['framed'] ?? [NULL, NULL];

		$this->assertTrue($on !== NULL and $on[0] < $off[0] / 2 and $on[2] > $off[2] + 50, 'le scénario recule vers une terre où il n\'y a pas de planche : '.json_encode([$off, $on]));
		$this->assertEquals([$off, $on, $on, $off], [...($result['played'] ?? []), $result['listed'] ?? NULL, $result['back'] ?? NULL], 'la vue reste où elle est cadrée, éteint, allumé, choisi dans la liste, puis éteint');
		$this->assertEquals([$on, $on], [$result['whole'] ?? NULL, $result['kept'] ?? NULL], 'ouverte paysage allumé aussi');

		[$first, $after, $opened, $vast] = $result['reached'] ?? [NULL, FALSE, FALSE, FALSE];

		$this->assertEquals([$first, $first, $first], [$after, $opened, $vast], 'éteint, le paysage n\'élargit pas ce que l\'utilisateur parcourt, qu\'il ait été allumé ou non');
		$this->assertTrue(($result['wide'][0] ?? 0) > 100, 'allumé, il l\'élargit');
		$this->assertEquals($off, $result['wide'][1] ?? NULL, 'une vue poussée jusque-là revient à la structure');

		[$dark, $bright] = $result['places'] ?? [NULL, FALSE];

		$this->assertEquals($dark, $bright, 'deux lieux se cadrent et se parcourent pareil, paysage éteint ou allumé');
		$this->assertTrue($dark !== NULL and count(array_unique(array_slice($dark, 0, 4), SORT_REGULAR)) === 1, 'et la vue ne bouge pas quand il s\'allume ou s\'éteint : '.json_encode($dark));
		$this->assertEquals(0, $result['measured'] ?? NULL, 'au repos, aucune image ne mesure un bouton dans la page');
		$this->assertTrue(min($result['edge'] ?? [-1]) >= 0, 'et le bord du pré n\'entre jamais dans la vue : '.json_encode($result['edge'] ?? NULL));

	}

	/**
	 * La ligne « Paysage », éteinte puis rallumée, sur un plan au sol en pente qui porte une sorte de décor par famille : pas un sommet de la
	 * scène ne bouge, volumes du pré, creux de la mare et pancartes compris, chez le visiteur comme chez qui peut poser. L'eau et le vent
	 * avancent, les poules et les bêtes ont leurs places, et chaque élément se choisit.
	 */
	public function testTheLandscapeRowLeavesTheWholeDecorInPlace(): void {

		$result = $this->run('
			const near = plan(24, 40), [lng, lat] = near.center, at = (x, n) => [lng + x / (111320 * Math.cos(lat * Math.PI / 180)), lat + n / 110540];
			const size = 64, divisions = { lat: 27000, lng: 19000 };
			globalThis.Lime = any();
			vm.runInThisContext("MapSceneLandscape").load = () => new Promise(() => {});
			// Une tuile dont chaque ligne monte de quarante centimètres : une pente vers le nord
			const relief = { size, divisions, tiles: [{ x: Math.floor(lng * divisions.lng / size), y: Math.floor(lat * divisions.lat / size), altitudes: Buffer.from(Int16Array.from({ length: size * size }, (_, i) => 2000 + 4 * Math.floor(i / size)).buffer).toString("base64") }] };
			const laid = (id, kit, x, n, more = {}) => ({ id, layer: null, kit, building: null, object: null, coordinates: at(x, n), angle: 0, size: 1, seed: id, width: null, model: null, trace: null, diameter: null, laying: null, zone: null, plot: null, hedge: false, gate: null, ...more });
			const farm = { ...near, relief, terrain: { ...near.terrain, meadow: "tufted" }, decor: [laid(1, "mare", -9, 10), laid(2, "hangar", -9, 30), laid(3, "chene", 48, 20), laid(4, "haie", 60, 0, { trace: [at(60, 0), at(60, 20)] }), laid(5, "chemin", 70, 0, { width: 2, trace: [at(70, 0), at(70, 20)] }), laid(6, "cours-eau", 80, 0, { width: 2, trace: [at(80, 0), at(80, 20)] }), laid(7, "poulailler-mobile", 48, -20), laid(8, "panneau", 60, -20)] };

			// Tout ce qui se voit, sommet par sommet et volume par volume, avec sa place, sauf les hirondelles, qui volent où elles veulent
			const whole = scene => {
				const seen = [];
				scene.scene.updateMatrixWorld(true);
				scene.scene.traverseVisible(object => {
					if(object.isMesh !== true || scene.swallows.meshes.includes(object)) return;
					const { geometry, instanceMatrix, instanceColor, matrixWorld } = object, hash = createHash("md5");
					const count = object.isInstancedMesh ? object.count : 1;
					for(const { array } of Object.values(geometry.attributes)) hash.update(Buffer.from(array.buffer, array.byteOffset, array.byteLength));
					for(const attribute of [instanceMatrix, instanceColor]) if(attribute) hash.update(Buffer.from(attribute.array.buffer, attribute.array.byteOffset, count * attribute.itemSize * 4));
					seen.push(hash.update(matrixWorld.elements.join(" ")).digest("hex"));
				});
				return seen;
			};

			const turned = dataset => {
				const scene = mount(farm, {}, dataset), { geometry: { relief: ground }, meadow, decor } = scene;
				// La vue recule et revient avec le paysage, et les pancartes tournent avec elle : elle ne bouge pas ici
				scene.setLandscaped = () => {};
				// Le vent, l\'eau et les bêtes suivent l\'heure : elle s\'arrête
				const settle = () => { let left = 40; do scene.renderer.loop(clock); while(--left > 0 && (meadow.work !== null || meadow.dirty)); };
				const open = () => ground.heights.reduce((count, h, k) => count + (h !== ground.raw[k] ? 1 : 0), 0);
				// Ce que vise un pointeur à la verticale de chaque élément, au milieu de son tracé s\'il en a un
				const aimed = () => {
					decor.ray ??= new THREE.Raycaster();
					decor.crew ??= new THREE.Group();
					Object.assign(decor, { canvas: sizes, camera: scene.camera, aim: ({ x, n }) => decor.ray.set(new THREE.Vector3(x, 500, -n), new THREE.Vector3(0, -1, 0)), pick: p => p });
					scene.scene.updateMatrixWorld(true);
					return decor.elements.map(e => {
						const [a, b] = e.path ?? [{ x: 0, n: 0 }, { x: 0, n: 0 }];
						return decor.target({ x: e.p.x + (a.x + b.x) / 2, n: e.p.n + (a.n + b.n) / 2 }).e === e;
					});
				};
				const water = () => { const { waterTime } = decor.clock, from = waterTime.value; scene.renderer.loop(clock + 500); const to = waterTime.value; scene.renderer.loop(clock); return to > from; };
				const read = () => {
					settle();
					return {
						print: whole(scene), open: open(), shown: decor.elements.map(e => e.root.visible), aimed: aimed(), water: water(),
						hens: scene.hens.hens.length, trees: scene.fauna.habitat().trees.length
					};
				};
				read();
				const before = read();
				scene.showLandscape(farm, false);
				const off = read();
				scene.showLandscape(farm, true);
				return { before, off, on: read() };
			};
			emit({ owner: turned({ public: "false" }), visitor: turned({ public: "true" }) });
		');

		foreach(['owner' => 'qui peut poser', 'visitor' => 'le visiteur'] as $case => $who) {

			['before' => $before, 'off' => $off, 'on' => $on] = $result[$case] ?? ['before' => [], 'off' => [], 'on' => []];

			if($this->assertDecorPresent(($before['open'] ?? 0) > 0 and count($before['shown'] ?? []) === 8 and ($before['trees'] ?? 0) > 0 and ($before['hens'] ?? 0) > 0, 'une mare creusée dans la pente, huit éléments posés, un arbre pour les bêtes et des poules ('.json_encode($result).')') === FALSE) {
				return;
			}

			foreach(['éteint' => $off, 'rallumé' => $on] as $state => $read) {
				$this->assertEquals(array_fill(0, 8, TRUE), $read['shown'], 'chez '.$who.', paysage '.$state.', chaque sorte de décor se voit');
				$this->assertEquals(array_fill(0, 8, TRUE), $read['aimed'], 'chacune se choisit au pointeur');
				$this->assertEquals([TRUE, $before['hens'], $before['trees']], [$read['water'], $read['hens'], $read['trees']], 'l\'eau avance, et les bêtes gardent leurs places');
				$this->assertEquals([], array_diff_assoc($before['print'], $read['print']), 'chacun des '.count($before['print']).' maillages garde ses sommets et sa place');
			}

		}

	}

	/**
	 * Le pré d'une grande structure va à plus de six kilomètres dans une fenêtre large et basse, paysage allumé : un sol du relief étendu à
	 * cinq kilomètres seulement laisserait voir son bord.
	 */
	public function testTheReliefCarriesTheMeadowOfALargeFarm(): void {

		$result = $this->run('
			Object.assign(sizes, { clientWidth: 926, clientHeight: 364 });

			const near = plan(24, 40), [lng, lat] = near.center, at = (x, n) => [lng + x / (111320 * Math.cos(lat * Math.PI / 180)), lat + n / 110540];
			const zone = (id, x, n, width, height) => ({ ...near.zones[0], id, coordinates: [[x, n], [x + width, n], [x + width, n + height], [x, n + height], [x, n]].map(([x, n]) => at(x, n)) });
			// Une tuile plate sous la première parcelle : le sol prolonge ce que l\'IGN n\'a pas mesuré
			const size = 64, divisions = { lat: 27000, lng: 19000 };
			const relief = { size, divisions, tiles: [{ x: Math.floor(lng * divisions.lng / size), y: Math.floor(lat * divisions.lat / size), altitudes: Buffer.from(Int16Array.from({ length: size * size }, () => 2000).buffer).toString("base64") }] };
			const scene = mount({ ...near, landscape: true, relief, zones: [...near.zones, zone(2, 500, 0, 500, 300), zone(3, 0, 700, 500, 300)] });
			Object.assign(scene, { landscaped: true, landscape: { mounted: true, frame() {}, spare: () => 0 } });
			frame(scene);

			const { position: { x, z }, scale } = scene.scene.children.find(({ geometry }) => geometry?.type === "CircleGeometry"), { xs, ns } = scene.geometry.relief;
			emit({ meadow: Math.round(scale.x), ground: Math.round(Math.min(x - xs[0], xs.at(-1) - x, -z - ns[0], ns.at(-1) + z)) });
		');

		$this->assertTrue(($result['meadow'] ?? 0) > 6000, 'le scénario étend le pré à plus de six kilomètres : '.json_encode($result));
		$this->assertTrue($result['ground'] > $result['meadow'], 'et le sol le porte jusqu\'à son bord : '.json_encode($result));

	}

	/**
	 * « Toute la ferme » s'ouvrait sur la terre entière de chaque lieu, et ses parcelles n'y faisaient que quelques pixels. Elle se serre sur
	 * elles, et la terre dessinée, jusqu'à celle qu'ajoute un arbre posé au bord d'un lieu, se voit toujours au plus grand recul. La coupe se
	 * lit ici dans sa grille, montée sur la scène.
	 */
	public function testTheWholeFarmShowsItsPlotsAndTheLargestViewAllTheGroundDrawn(): void {

		$result = $this->run('
			const { MapSceneLandscape, MapSceneBreak, MapSceneDecor } = vm.runInThisContext("({ MapSceneLandscape, MapSceneBreak, MapSceneDecor })");
			MapSceneLandscape.load = () => new Promise(() => {});
			MapSceneLandscape.shown = () => true;
			let posing = null;
			// L\'étiquette de la distance, entre les lieux, ne compte pas ici
			MapSceneBreak.prototype.distances = function*() {};
			// La part du canevas que la frise laisse
			const usable = .6;
			MapScene.prototype.usable = () => usable;
			// Le plan de l\'utilisateur, sans la carte ni la feuille de pose : `posing()` ouvre et ferme la pose
			MapSceneDecor.prototype.attach = function({ switched }) { this.switched = posing = switched; };

			// Deux lieux à cinq cents mètres, et deux arbres de proche en proche au nord du premier, à 54 et à 94 m de sa parcelle
			const near = plan(24, 40), [lng, lat] = near.center, at = (x, n) => [lng + x / (111320 * Math.cos(lat * Math.PI / 180)), lat + n / 110540];
			const tree = (id, x, n) => ({ id, layer: null, kit: "arbre", building: null, object: null, coordinates: at(x, n), angle: 0, size: 1, seed: id, width: null, model: null, trace: null, diameter: null, laying: null, zone: null, plot: null, hedge: false, gate: null });
			const zone = { ...near.zones[0], id: 2, coordinates: [[500, 0], [530, 0], [530, 30], [500, 30], [500, 0]].map(([x, n]) => at(x, n)) };
			const farm = { ...near, landscape: true, zones: [...near.zones, zone], decor: [tree(1, 20, 100), { ...tree(2, 20, 140), layer: 9 }], layers: [{ id: 9, name: "Bois", type: null }] };

			const state = ({ camera, controls }) => [camera.zoom, controls.minZoom, ...controls.target.toArray()].map(value => Math.round(value * 1e6) / 1e6 + 0);
			// Ce qui reste entre des points du plan et le bord le plus proche de la part visible, en parts de celle-ci : gauche ou droite, haut et bas
			const margins = ({ camera, geometry }, points) => {
				camera.updateMatrixWorld();
				return points.reduce((left, { x, n }) => {
					const p = new THREE.Vector3(x, geometry.height(x, n), -n).project(camera);
					return [(1 - Math.abs(p.x)) / 2, (1 - p.y) / 2 / usable, 1 - (1 - p.y) / 2 / usable].map((value, i) => Math.min(left[i], value));
				}, [Infinity, Infinity, Infinity]).map(value => Math.round(value * 1000) / 1000);
			};
			// La part visible que prend la terre dessinée, en largeur et en hauteur, au plus grand recul
			const drawn = scene => {
				const L = new MapSceneLandscape(scene, farm, {}), { camera, controls: { minZoom }, geometry } = scene, N = MapSceneBreak.SIZE;
				for(const _ of L.bounds());
				const cut = MapSceneBreak.of(scene);
				for(const _ of cut.build());
				camera.updateMatrixWorld();
				const seen = [...cut.values.keys()].filter(c => cut.values[c] > 0).map(c => {
					const x = cut.C.x - cut.H + (c % N) * cut.step, n = cut.C.n + cut.H - Math.floor(c / N) * cut.step;
					return new THREE.Vector3(x, geometry.height(x, n), -n).project(camera);
				});
				const wide = axis => (Math.max(...seen.map(p => p[axis])) - Math.min(...seen.map(p => p[axis]))) / 2 * minZoom / camera.zoom;
				return [wide("x"), wide("y") / usable].map(value => Math.round(value * 1000) / 1000);
			};
			const plots = ({ geometry }) => [...geometry.zones.values()].flat();
			const mounted = () => {
				const scene = mount(farm, { "[data-scene-landscape]": any() }, {});
				scene.ambience.landIntro();
				return scene;
			};
			const choose = (scene, zone) => { scene.zone = zone; scene.frameChosen(THREE); return state(scene); };

			// Une parcelle au tracé plus court que ses planches, qui en débordent
			const short = { ...farm, decor: [], zones: [{ ...near.zones[0], coordinates: [[-1, -1], [14, -1], [14, 20], [-1, 20], [-1, -1]].map(([x, n]) => at(x, n)) }] };
			const overflowing = mount(short, { "[data-scene-landscape]": any() }, {});
			overflowing.ambience.landIntro();

			// La seconde page passe par une parcelle avant de choisir « Toute la ferme »
			const opened = mounted(), scene = mounted();
			choose(scene, 1);
			const views = { opened: [margins(opened, plots(opened)), state(opened), choose(opened, null)], chosen: [choose(scene, null), margins(scene, plots(scene))], overflowing: [plots, ({ geometry }) => geometry.beds.flatMap(bed => geometry.corners(bed))].map(points => margins(overflowing, points(overflowing))), drawn: drawn(scene) };
			views.back = [choose(scene, 1), choose(scene, null)];

			// L\'arbre le plus loin se retire pendant la pose, l\'utilisateur recule autant qu\'il le peut, puis l\'arbre revient
			const edited = [state(scene)], [, farthest] = scene.decor.elements, still = () => { frame(scene); edited.push(state(scene)); };
			scene.decor.elements.splice(1, 1); still();
			scene.camera.zoom = scene.controls.minZoom;
			posing(); edited.push(state(scene));
			scene.decor.elements.push(farthest); still();
			posing(); edited.push(state(scene));
			const trees = scene.decor.elements.length;
			scene.decor.removeLayer(9); edited.push(state(scene));
			emit({ ...views, edited, trees });
		');

		$this->assertEquals(2, $result['trees'] ?? NULL, 'le scénario pose ses deux arbres');

		// `FRAME_FILL` laisse 4 % de la part visible de chaque côté
		foreach(['opened' => $result['opened'][0] ?? [-1], 'chosen' => $result['chosen'][1] ?? [-1]] as $way => $margins) {
			$this->assertTrue(min($margins) >= .039 and min($margins) < .05, $way.' : les parcelles remplissent la vue, à la marge du cadrage : '.json_encode($margins));
		}

		[$short, $beds] = $result['overflowing'] ?? [[-1], [-1]];
		$this->assertTrue(min($beds) < min($short) and min($beds) >= 0, 'des planches qui débordent du tracé de leur parcelle y sont entières aussi : '.json_encode([$short, $beds]));

		$this->assertTrue(max($result['drawn'] ?? [2]) < .93 and max($result['drawn']) > .85, 'et toute la terre dessinée y tient encore au plus grand recul : '.json_encode($result['drawn'] ?? NULL));

		$this->assertEquals($result['opened'][2] ?? NULL, $result['opened'][1] ?? FALSE, 'la page ouverte sur toute la ferme montre ce que la liste donne');
		$this->assertEquals($result['chosen'][0] ?? NULL, $result['back'][1] ?? FALSE, 'et le retour d\'une parcelle aussi');

		[$whole, $removed, $closed, $planted, $wider, $narrower] = $result['edited'] ?? array_fill(0, 6, [NULL, NULL]);

		$this->assertEquals($whole, $removed, 'un élément retiré pendant la pose ne bouge ni la vue ni le plancher du zoom');
		$this->assertTrue($closed[1] > $whole[1], 'la pose se ferme, et le plancher serre la terre qui reste');
		$this->assertEquals([$whole[0], ...array_slice($whole, 2)], [$closed[0], ...array_slice($closed, 2)], 'la vue, plus loin que lui, revient à celle de toute la ferme');
		$this->assertEquals($closed, $planted, 'un élément posé ne les bouge pas non plus');
		$this->assertEquals([$closed[0], $whole[1]], array_slice($wider, 0, 2), 'puis le plancher laisse voir sa terre, et la vue reste où elle est');
		$this->assertEquals($closed, $narrower, 'son calque supprimé hors de la pose, le plancher ne la laisse plus voir');

	}

	/**
	 * La vue de toute la ferme ne tenait que les sommets des parcelles hors des boutons : entre deux sommets, un côté passait dessous.
	 */
	public function testTheSidesOfAPlotStayClearOfTheButtons(): void {

		$result = $this->run('
			const { MapSceneLandscape } = vm.runInThisContext("({ MapSceneLandscape })");
			MapSceneLandscape.load = () => new Promise(() => {});
			MapSceneLandscape.shown = () => true;
			MapScene.prototype.usable = () => .6;
			// La rangée du haut, et la place entre ses boutons où passe la pointe de la parcelle
			const buttons = [[20, 20, 500, 73], [969, 20, 1449, 73]];
			MapScene.prototype.measureCovers = () => buttons;

			// À l\'écran, un cerf-volant de 320 m sur 104, en hauteur 120 : sa pointe au milieu, et deux côtés presque à plat de part et d\'autre
			const near = plan(24, 40), [lng, lat] = near.center, at = (x, n) => [lng + x / (111320 * Math.cos(lat * Math.PI / 180)), lat + n / 110540];
			const kite = [[-73, 73], [64, 162], [73, -73], [-162, -64], [-73, 73]].map(([x, n]) => at(x, n));
			const scene = mount({ ...near, landscape: true, name: "***", zones: [{ ...near.zones[0], coordinates: kite }] }, { "[data-scene-landscape]": any() });
			scene.ambience.landIntro();

			const { camera, geometry } = scene, [corners] = [...geometry.zones.values()];
			camera.updateMatrixWorld();
			const pixel = ({ x, n }) => { const p = new THREE.Vector3(x, geometry.height(x, n), -n).project(camera); return [(1 + p.x) / 2 * 1469, (1 - p.y) / 2 * 820]; };
			// Le plus loin qu\'un point entre sous un bouton, en pixels : son bord le plus proche, vers le bas ou vers la place libre
			const under = points => Math.round(Math.max(...points.map(pixel).flatMap(([x, y]) => buttons.map(([left, top, right, bottom]) => Math.min(x - left, right - x, y - top, bottom - y)))) * 10) / 10;
			const sides = corners.flatMap((from, i) => Array.from({ length: 200 }, (_, k) => { const to = corners[(i + 1) % corners.length]; return { x: from.x + (to.x - from.x) * k / 200, n: from.n + (to.n - from.n) * k / 200 }; }));
			const [tip] = corners.map(pixel).sort((a, b) => a[1] - b[1]);
			emit({ corners: under(corners), sides: under(sides), tip });
		');

		$this->assertTrue(($result['tip'][1] ?? 100) < 73 and $result['tip'][0] > 500 and $result['tip'][0] < 969, 'la pointe de la parcelle passe entre les boutons : '.json_encode($result));
		$this->assertTrue(($result['corners'] ?? 1) <= 0, 'aucun sommet ne passe dessous');
		$this->assertTrue(($result['sides'] ?? 1) <= .5, 'ni aucun côté, entre deux sommets : '.json_encode($result));

	}

	/**
	 * « Toute la ferme », puis le plein écran : la vue gardait son milieu, et la moitié de la ferme sortait de l'écran. Elle se recadre quand sa
	 * place change, si l'utilisateur n'y a pas touché.
	 */
	public function testTheWholeFarmStaysWholeWhenThePlanChangesSize(): void {

		$result = $this->run('
			// Ce que la page rappelle quand le canevas, la frise ou les boutons changent de taille
			let watched = [];
			globalThis.ResizeObserver = class { constructor(changed) { this.changed = changed; watched.push(this); } observe() {} disconnect() {} };
			let usable = .6;
			const { usable: measured } = MapScene.prototype;
			// La hauteur retient la ferme dans le premier, la largeur dans le second
			const small = { clientWidth: 926, clientHeight: 364 }, tall = { clientWidth: 390, clientHeight: 844 };

			const near = plan(24, 40), [lng, lat] = near.center, far = [[130, 0], [330, 0], [330, 30], [130, 30], [130, 0]];
			const farm = { ...near, landscape: true, zones: [...near.zones, { ...near.zones[0], id: 2, coordinates: far.map(([x, n]) => [lng + x / (111320 * Math.cos(lat * Math.PI / 180)), lat + n / 110540]) }] };
			const landscape = { mounted: true, frame() {}, spare: () => 0 };

			const state = ({ camera, controls }) => [camera.zoom, controls.minZoom, ...controls.target.toArray()].map(value => Math.round(value * 1000) / 1000 + 0);
			const mounted = (plan = farm) => {
				Object.assign(sizes, small);
				usable = .6;
				MapScene.prototype.usable = () => usable;
				watched = [];
				const scene = mount(plan), told = watched;
				scene.resized = (size, share = usable) => {
					// Le canevas garde sa taille quand seule la frise change : son observateur n\'est pas rappelé
					const same = Object.entries(size).every(([side, length]) => sizes[side] === length);
					Object.assign(sizes, size);
					usable = share;
					told.filter(watcher => same === false || watcher !== scene.observer).forEach(({ changed }) => changed([]));
					return state(scene);
				};
				return scene;
			};
			const choose = (scene, zone = null) => { scene.zone = zone; scene.frameChosen(THREE); return state(scene); };
			// La vue choisie dans la liste, paysage éteint ou allumé
			const opened = lit => {
				const scene = mounted();
				Object.assign(scene, { landscaped: lit, landscape: lit ? landscape : null });
				scene.controls.minZoom = scene.zoomFloor(usable, false);
				return [scene, choose(scene)];
			};
			// Ce que la scène montre après chaque changement, avant toute image, et ce que la liste donne à la même place
			const sized = lit => {
				const [scene, first] = opened(lit), seen = [[tall], [tall, .8], [small, .8], [small, .6]].map(change => [scene.resized(...change), choose(scene)]);
				return { first, seen };
			};
			// Le zoom, le point du sol qu\'elle regarde et la direction du regard
			const gaze = ({ camera, controls: { target } }) => {
				const sight = camera.position.clone().sub(target).normalize(), { x, z } = target.clone().addScaledVector(sight, -target.y / sight.y);
				return [camera.zoom, x, z, ...sight.toArray()].map(value => Math.round(value * 1000) / 1000 + 0);
			};
			// La scène que le relief basculé remonte
			const remounted = scene => {
				// La carte des calques n\'est pas de ce scénario
				scene.decor.suspend = () => null;
				const resumed = scene.suspend(), next = mounted();
				next.decor.resume = () => {};
				// Une scène remontée n\'a pas de survol d\'ouverture
				next.ambience.landIntro();
				Object.assign(next, { landscaped: scene.landscaped, resumed });
				next.controls.minZoom = next.zoomFloor(usable, false);
				next.resume(THREE, farm, next.geometry);
				return next;
			};
			// Ce qu\'elle regarde après un geste de l\'utilisateur, puis le relief basculé, et après un changement de taille
			const touched = (act, zone = null) => {
				const [scene] = opened(true);
				choose(scene, zone);
				act(scene);
				const before = gaze(scene), after = gaze(remounted(scene));
				scene.resized(tall);
				return [before, after, gaze(scene)];
			};
			// Le regard passe de l\'est au sud, ou descend à la verticale
			const turned = ({ camera, controls: { target } }) => { camera.position.sub(target).applyAxisAngle(new THREE.Vector3(0, 1, 0), Math.PI / 2).add(target); camera.lookAt(target); };
			const above = ({ camera, controls: { target } }) => { camera.position.sub(target).applyAxisAngle(new THREE.Vector3(1, 0, -1).normalize(), -.9).add(target); camera.lookAt(target); };
			// Tournée, puis « Toute la ferme » : ce que la liste donne, le relief basculé, puis la même chose dans un autre canevas
			const chosen = () => {
				const [scene] = opened(true);
				turned(scene);
				choose(scene);
				const seen = [gaze(scene), gaze(remounted(scene))];
				scene.resized(tall);
				seen.push(gaze(scene));
				choose(scene);
				return [...seen, gaze(scene)];
			};
			// Pendant la pose ou la photo, dont le plancher peut serrer la vue, puis après
			const held = (start, stop) => {
				const [scene] = opened(true), before = scene.resized(tall);
				start(scene);
				const during = [scene.resized(small), scene.resized(tall)];
				stop(scene);
				return { before, during, after: scene.resized(tall), list: choose(scene) };
			};
			// Le changement de taille au milieu d\'un vol : sa fin, ce que la liste y donne, et les images qu\'il a prises
			const ended = (scene, images = 0) => { while(scene.ambience.flight !== null && images < 1000) { frame(scene); images++; } return images; };
			const flown = scene => {
				for(let i = 0; i < 60; i++) frame(scene);
				const { zoom } = scene.camera, before = gaze(scene).slice(3);
				scene.resized(tall);
				frame(scene);
				const jump = Math.abs(scene.camera.zoom / zoom - 1), after = gaze(scene).slice(3);
				return { directions: [before, after], jump, images: ended(scene, 61), end: state(scene), list: choose(scene) };
			};
			// L\'interrupteur touché : le paysage éteint, elle se rapproche, allumé, elle recule
			const crossed = lit => {
				const [scene] = opened(lit === false);
				scene.landscape = lit ? landscape : null;
				scene.setLandscaped(lit);
				frame(scene);
				return scene;
			};
			// L\'interrupteur, un autre écran, puis le paysage qui se voit enfin
			const awaited = () => {
				const [scene] = opened(false), told = type => scene.controls.told[type].forEach(listener => listener());
				const off = [tall, small].map(size => (scene.resized(size), gaze(scene)));
				scene.setLandscaped(true);
				scene.resized(tall);
				const waiting = [gaze(scene)];
				// Monté, un doigt posé tient encore la vue, qui part quand il se lève
				scene.landscape = landscape;
				told("start");
				scene.resized(small);
				waiting.push(gaze(scene));
				const still = [state(scene)];
				for(let i = 0; i < 20; i++) frame(scene);
				still.push(state(scene));
				told("end");
				frame(scene);
				ended(scene);
				return { off, waiting, still, end: state(scene), list: choose(scene) };
			};
			// Le paysage éteint, puis rallumé pendant que la vue se rapproche, et un autre écran avant qu\'il se voie
			const relit = () => {
				const [scene] = opened(true);
				scene.landscape = null;
				scene.setLandscaped(false);
				for(let i = 0; i < 20; i++) frame(scene);
				scene.setLandscaped(true);
				scene.resized(tall);
				ended(scene);
				return gaze(scene);
			};
			// La page ouverte sur toute la ferme, paysage resté allumé : éteint, allumé mais pas encore monté, puis monté, dans un autre écran
			const reopened = () => {
				const scene = bare();
				ended(scene);
				scene.resized(tall);
				const seen = [gaze(scene)];
				scene.resized(small);
				scene.landscaped = true;
				scene.resized(tall);
				seen.push(gaze(scene));
				scene.landscape = landscape;
				frame(scene);
				ended(scene);
				seen.push(gaze(scene));
				choose(scene);
				return [...seen, gaze(scene)];
			};
			// Le paysage plante l\'enseigne plus au fond, à l\'image
			const farther = (scene, metres) => {
				const { home } = scene.sign, move = ({ x, n }) => ({ x: x - metres, n: n + metres }), place = { at: move(home.at), raise: 0, footprint: home.footprint.map(move) };
				for(const _ of scene.sign.draw(place));
				scene.moveSign(THREE, place);
			};
			// « Toute la ferme » avant que le paysage soit monté
			const early = () => {
				const [scene] = opened(true);
				// En hauteur, la vue a de quoi glisser jusqu\'à elle
				scene.resized(tall);
				scene.landscape = null;
				const before = choose(scene);
				scene.landscape = landscape;
				farther(scene, 150);
				frame(scene);
				ended(scene);
				return { before, end: state(scene), list: choose(scene) };
			};
			// Le canevas sans hauteur, puis sans largeur, « Toute la ferme » choisie entre les deux, puis un autre écran où elle s\'était déjà cadrée
			const emptied = lit => {
				const [scene] = opened(lit), lost = [];
				MapScene.prototype.usable = measured;
				scene.resized(tall);
				const list = choose(scene);
				scene.resized(small);
				choose(scene);
				lost.push(scene.resized({ clientHeight: 0 }), choose(scene), scene.resized({ ...small, clientWidth: 0 }));
				return { list, lost, back: scene.resized(tall) };
			};
			// Le relief basculé dans un écran, puis le paysage monté : un vol entre deux zooms égaux à un arrondi près,
			// puis un autre écran
			const landed = () => {
				const [scene] = opened(true), next = remounted(scene);
				next.resized(tall);
				next.landscape = landscape;
				next.camera.zoom = next.landscapeView.zoom = next.wholeView.zoom *= 1 + 1e-14;
				frame(next);
				const from = (next.ambience.flight?.from ?? 1) - 1;
				ended(next);
				return { from, end: next.resized(small), list: choose(next) };
			};
			// Les boutons s\'élargissent dans le même canevas
			const covered = () => {
				const [scene, before] = opened(true);
				scene.measureCovers = () => [[0, 0, 500, 120]];
				return { before, end: scene.resized(small), list: choose(scene) };
			};
			// Une parcelle bien plus large que les planches tient le plancher : le paysage éteint laisse la vue en place, et la page rappelle la même
			const darkened = () => {
				const [scene] = opened(true), seen = [gaze(scene)];
				scene.framings = scene.framings.map(({ width, height }) => ({ width: width * 20, height: height * 20 }));
				scene.landscape = null;
				scene.setLandscaped(false);
				seen.push(gaze(scene));
				scene.resized(small);
				return [...seen, gaze(scene)];
			};
			// Une parcelle choisie, puis la vue ramenée à la main là où toute la ferme se cadrait, et un autre écran
			const regained = () => {
				const [scene] = opened(false), { camera, controls } = scene, [position, target, zoom] = [camera.position.clone(), controls.target.clone(), camera.zoom], seen = [gaze(scene)];
				choose(scene, 1);
				camera.position.copy(position);
				controls.target.copy(target);
				camera.zoom = zoom;
				seen.push(gaze(scene));
				scene.resized(tall);
				return [...seen, gaze(scene)];
			};

			mounted().controls.constructor.prototype.addEventListener = function(type, listener) { this.told ??= {}; (this.told[type] ??= []).push(listener); };

			// Rien n\'y pousse : la page s\'ouvre sur toutes ses planches, et le premier rappel de la page n\'apprend rien
			const bare = () => mounted({ ...farm, places: [], series: [] }), quiet = bare();
			const arrival = scene => { const { target, zoom } = scene.ambience.flight; return [zoom, ...target.toArray()].map(value => Math.round(value * 1000) / 1000); };
			const before = arrival(quiet);
			quiet.resized(small);

			emit({
				off: sized(false), on: sized(true),
				slid: touched(({ camera, controls }) => { controls.target.x += 60; camera.position.x += 60; }),
				nearer: touched(({ camera }) => { camera.zoom *= 1.5; }), turned: touched(turned), above: touched(above), plot: touched(() => {}, 1), chosen: chosen(),
				posing: held(scene => { scene.decor.active = true; }, scene => { scene.decor.active = false; }), photo: held(scene => { scene.photo = true; }, scene => { scene.photo = false; }),
				opening: [before, arrival(quiet)], flights: [flown(bare()), flown(crossed(false)), flown(crossed(true))], alone: ended(bare()), awaited: awaited(), relit: relit(), reopened: reopened(), early: early(),
				emptied: [false, true].map(emptied), landed: landed(), covered: covered(), darkened: darkened(), regained: regained()
			});
		');

		foreach(['off' => 'éteint', 'on' => 'allumé'] as $lit => $name) {
			['first' => $first, 'seen' => $seen] = $result[$lit] ?? ['first' => NULL, 'seen' => []];
			$this->assertEquals(4, count(array_unique(array_map(json_encode(...), array_column($seen, 1)))), 'le scénario change de vue à chaque taille, paysage '.$name);
			foreach($seen as [$view, $list]) {
				$this->assertEquals($list, $view, 'paysage '.$name.', la vue est aussitôt celle de la liste');
			}
			$this->assertEquals($first, $seen[3][0] ?? FALSE, 'et la taille de départ lui rend celle de départ');
		}

		foreach(['slid' => 'glissée', 'nearer' => 'rapprochée', 'turned' => 'tournée', 'above' => 'vue de dessus', 'plot' => 'sur une parcelle'] as $gesture => $name) {
			[$before, $remounted, $resized] = $result[$gesture] ?? [NULL, FALSE, FALSE];
			$this->assertEquals($before, $resized, $name.', elle ne bouge pas');
			$this->assertEquals($before, $remounted, $name.', elle ne bouge pas non plus quand le relief bascule');
		}

		[$turned, $remounted, $resized, $list] = $result['chosen'] ?? [NULL, FALSE, FALSE, NULL];
		$this->assertTrue(abs($turned[5] - ($result['slid'][0][5] ?? 0)) > .5, 'le scénario tourne la vue');
		$this->assertEquals($turned, $remounted, 'choisie dans une vue tournée, elle le reste quand le relief bascule');
		$this->assertEquals($list, $resized, 'et quand le plan change de taille');

		foreach(['posing' => 'la pose du décor', 'photo' => 'la photo'] as $case => $name) {
			['before' => $before, 'during' => $during, 'after' => $after, 'list' => $list] = $result[$case] ?? ['before' => NULL, 'during' => [[]], 'after' => NULL, 'list' => FALSE];
			foreach($during as $view) {
				$this->assertEquals(array_slice($before, 2), array_slice($view, 2), $name.' garde sa vue');
			}
			$this->assertEquals($list, $after, 'et la rend à la ferme entière quand elle finit');
		}

		$this->assertEquals($result['opening'][0] ?? NULL, $result['opening'][1] ?? FALSE, 'à la même taille, le survol va où il allait');

		foreach([...($result['flights'] ?? [[]]), $result['awaited'] ?? [], $result['early'] ?? []] as $flight) {
			$this->assertEquals($flight['list'] ?? NULL, $flight['end'] ?? FALSE, 'un vol finit dans la nouvelle place');
		}

		$this->assertEquals($result['early']['before'] ?? NULL, $result['early']['end'] ?? FALSE, 'le paysage qui se monte et déplace l\'enseigne ne la bouge pas');

		['off' => $off, 'waiting' => $waiting, 'still' => $still] = $result['awaited'] ?? ['off' => [NULL, NULL], 'waiting' => [FALSE, FALSE], 'still' => [[0, 0]]];
		$this->assertEquals($off[0], $waiting[0], 'allumé mais pas encore monté, le paysage ne la fait pas reculer');
		$this->assertEquals($off[1], $waiting[1], 'monté mais pas encore vu, non plus');
		$this->assertEquals($off[0], $result['relit'] ?? FALSE, 'ni rallumé pendant un vol');
		$this->assertEquals($result['on']['first'][1] ?? NULL, $still[0][1], 'mais l\'utilisateur peut déjà reculer jusqu\'à lui');

		[$unlit, $waiting, $seen, $list] = $result['reopened'] ?? [NULL, FALSE, FALSE, NULL];
		$this->assertEquals($unlit, $waiting, 'ni resté allumé quand la page s\'ouvre');
		$this->assertEquals($list, $seen, 'et elle y va quand il se voit');

		foreach($result['emptied'] ?? [[]] as $lit => ['list' => $list, 'lost' => $lost, 'back' => $back]) {
			$name = $lit ? 'allumé' : 'éteint';
			$this->assertFalse(in_array(NULL, array_merge($list, ...$lost), TRUE), 'paysage '.$name.', un canevas réduit à rien garde une vue : '.json_encode($lost));
			$this->assertEquals($list, $back, 'et la ferme y est entière quand il revient');
		}

		['from' => $from, 'end' => $end, 'list' => $list] = $result['landed'] ?? ['from' => 0, 'end' => FALSE, 'list' => NULL];
		$this->assertTrue($from > 0 and $from < 1e-12, 'le scénario part d\'un zoom plus proche d\'un arrondi : '.$from);
		$this->assertEquals($list, $end, 'le vol fini, elle suit encore la taille du plan');

		['before' => $before, 'end' => $end, 'list' => $list] = $result['covered'] ?? ['before' => NULL, 'end' => NULL, 'list' => FALSE];
		$this->assertTrue($before !== $end, 'le scénario met la ferme sous les boutons');
		$this->assertEquals($list, $end, 'paysage allumé, des boutons plus larges la décalent');

		foreach(['darkened' => 'le paysage éteint sans la bouger', 'regained' => 'une parcelle choisie, puis la vue ramenée à la main'] as $case => $name) {
			[$before, $same, $told] = $result[$case] ?? [NULL, FALSE, FALSE];
			$this->assertEquals($before, $same, 'le scénario garde la même vue, '.$name);
			$this->assertEquals($before, $told, $name.', la page ne la bouge plus');
		}

		$this->assertEquals($result['awaited']['still'][0] ?? NULL, $result['awaited']['still'][1] ?? FALSE, 'elle ne part pas sous un doigt posé');
		$this->assertTrue($result['awaited']['still'][0] !== $result['awaited']['end'], 'le scénario la mène ailleurs');
		foreach([1 => 'se rapproche', 2 => 'recule'] as $flight => $name) {
			['directions' => [$before, $after], 'jump' => $jump] = $result['flights'][$flight] ?? ['directions' => [NULL, FALSE], 'jump' => 1];
			$this->assertEquals($before, $after, 'une vue qui '.$name.' ne tourne pas');
			$this->assertTrue($jump < .05, 'et continue sans sauter');
		}

		$this->assertEquals($result['alone'] ?? NULL, $result['flights'][0]['images'] ?? FALSE, 'le survol d\'ouverture n\'en dure pas plus');

	}

	/**
	 * Le bétail du paysage ne se dessine que dans la vue : ouverte sur les planches, elle ne montre aucune bête, et tout un troupeau dès qu'elle
	 * recule.
	 */
	public function testTheCeilingHoldsWithTheLivestock(): void {

		$result = $this->run('
			// Le paysage réduit à son bétail, sans l\'IGN : quarante vaches dans un pré à l\'est des planches
			const { MapSceneLandscape, MapSceneHerd } = vm.runInThisContext(read("production/map/static/js/sceneHerd.js").toString("utf8") + "\n;({ MapSceneLandscape, MapSceneHerd })");
			const bytes = read("production/map/static/model/models.bin"), beasts = { index: json("production/map/static/model/models.json"), buffer: bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength) };
			MapSceneLandscape.load = () => Promise.resolve({});
			MapSceneLandscape.prototype.season = () => {};
			MapSceneLandscape.prototype.steps = function*() {
				yield;
				Object.assign(this, { still: 0, day: 1, uniforms: { pTime: { value: 0 } } });
				const [near, far] = ["vache", "vache.loin"].map(slug => MapSceneHerd.read(THREE, { figure: this.s.decor.figure, baked: beasts }, slug)), troop = MapSceneHerd.troop();
				this.gathered = this.herd = new MapSceneHerd({ THREE, ground: { height: () => 0 }, models: { vache: { near, far } }, sun: () => new THREE.Vector3(0, 1, 0), still: true });
				for(let i = 0; i < 40; i++) this.herd.add({ kind: "vache", x: 90 + (i % 8) * 6, n: Math.floor(i / 8) * 6, t: 0, size: 1.35, troop, breed: MapSceneHerd.BREEDS.vache[0] });
				yield* this.herd.mount();
				this.group.add(this.herd.group);
				this.s.scene.add(this.group);
			};
			const stored = new Map();
			globalThis.localStorage = { getItem: key => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value), removeItem: key => stored.delete(key) };
			let click = null;
			// La ligne « Paysage » de la carte des calques
			const blank = any(), row = new Proxy({ dataset: { structure: "900001", user: "", url: "/paysage" }, addEventListener: (type, listener) => { click = listener; } }, { get: (own, key) => own[key] ?? blank[key] });

			// Il s\'allume au clic : les cultures se comptent d\'abord sans lui
			MapSceneLandscape.remember({ qs: () => row }, false);
			const scene = mount(plan(24, 40), { "[data-scene-landscape]": row }), { detail } = scene;
			const at = (x, n, zoom) => { look(scene, x, n, zoom); frame(scene); const first = last.triangles; rest(scene); return { first, still: last.triangles, lightened: [...detail.levels.values()].filter(level => level > 0).length }; };
			const far = () => at(200, 0, 1.5), near = () => at(20, 20, 60), drawn = () => scene.landscape.herd.kinds.vache.rows.length;
			// Le plafond, puis les cultures relues comme à l\'ouverture
			const limit = ceiling => { detail.constructor.CEILING = ceiling; detail.restore(); return ceiling; };

			limit(Infinity);
			const bare = far();
			click();
			for(let i = 0; i < 200 && scene.landscape?.mounted !== true; i++) await new Promise(resolve => setTimeout(resolve, 5));
			const all = far(), herd = all.still - bare.still, shown = [drawn()];

			// Les cultures seules tiennent, les trois quarts du troupeau en plus aussi, le troupeau entier non : sans leurs ombres, les bêtes n\'en pèsent que la moitié
			near();
			const ceiling = limit(bare.still + Math.round(herd * .75)), close = near();
			shown.push(drawn());
			const away = far();

			// Un plafond où il tient entier, relu quand toute la vue le montre
			limit(bare.still + Math.round(herd * 1.2));
			emit({ bare, herd, shown, ceiling, close, away, loose: far() });
		');

		$ceiling = $result['ceiling'] ?? 0;

		$this->assertEquals([[40, 0], 0], [$result['shown'], $result['bare']['lightened']], 'le scénario montre quarante vaches de loin, aucune de près, et des cultures pleines');
		$this->assertTrue($result['herd'] > 10000, 'un troupeau pèse '.$result['herd'].' triangles');
		$this->assertEquals(0, $result['close']['lightened'], 'de près, les cultures restent pleines');
		$this->assertTrue(max($result['away']['first'], $result['away']['still']) <= $ceiling and $result['away']['lightened'] > 0, 'la vue recule, le troupeau entre, et le compte reste sous le plafond dès la première image : '.json_encode($result['away']).' pour '.$ceiling);
		$this->assertEquals([$result['bare']['still'] + $result['herd'], 0], [$result['loose']['still'], $result['loose']['lightened']], 'une bête déjà à l\'écran ne se compte pas deux fois : sous un plafond où tout tient, les cultures restent pleines');

	}

	/**
	 * three dessine la bâche d'une serre deux fois, l'envers puis l'endroit : compté une fois, le plafond se passait de quelques centaines de
	 * triangles.
	 */
	public function testACoverSeenFromBothSidesCountsTwice(): void {

		$result = $this->run('
			const scene = mount(plan(24, 40));
			look(scene, 200, 0, 1.5);
			rest(scene);
			// Un voile de vingt mille triangles, sous un plafond qui en laisse trente mille
			const bare = last.triangles, ceiling = scene.detail.constructor.CEILING = bare + 30000;
			const veiled = side => {
				const cover = new THREE.Mesh(new THREE.BufferGeometry().setAttribute("position", new THREE.BufferAttribute(new Float32Array(180000), 3)), new THREE.MeshBasicMaterial({ transparent: true, side }));
				scene.scene.add(cover);
				scene.detail.renew();
				rest(scene);
				scene.scene.remove(cover);
				return [last.triangles, [...scene.detail.levels.values()].filter(level => level > 0).length];
			};
			emit({ bare, ceiling, front: veiled(THREE.FrontSide), both: veiled(THREE.DoubleSide) });
		');

		$this->assertEquals([$result['bare'] + 20000, 0], $result['front'], 'vu d\'un côté, le voile laisse les cultures pleines');
		$this->assertTrue($result['both'][0] <= $result['ceiling'] and $result['both'][1] > 0, 'vu des deux, il pèse le double, et les cultures s\'allègent : '.json_encode($result));

	}

	/**
	 * Une copie de matière perd les crochets de l'originale, donc le balancement au vent et la teinte propre à chaque pied. Une forme éclaircie n'est
	 * plus un volume fermé : peinte d'un seul côté, elle perd la moitié de ses feuilles selon le côté d'où on la regarde.
	 */
	public function testALightenedShapeIsPaintedLikeTheFullOne(): void {

		$result = $this->run('
			const scene = mount(plan(300, 100));
			show(scene, "2026-08-15");
			look(scene, 120, 120, .7);
			rest(scene);

			// Ce que la carte graphique reçoit d\'une matière une fois ses crochets passés
			const { vertexShader, fragmentShader } = THREE.ShaderLib.toon;
			const program = material => {
				const shader = { uniforms: {}, vertexShader, fragmentShader };
				material.onBeforeCompile(shader);
				return { code: shader.vertexShader + shader.fragmentShader, uniforms: shader.uniforms, key: material.customProgramCacheKey() };
			};

			emit(scene.detail.sources.map(({ key, mesh }) => {
				const { mesh: copy, geometry } = scene.detail.copies.get(key);
				const [before, after] = [mesh.material, copy.material].map(program);
				return {
					key, thinned: scene.detail.open.has(geometry),
					hooked: before.code !== vertexShader + fragmentShader && Object.keys(before.uniforms).length > 0,
					same: before.code === after.code && before.key === after.key && Object.entries(before.uniforms).every(([name, uniform]) => after.uniforms[name] === uniform),
					open: copy.material.side === THREE.DoubleSide
				};
			}));
		');

		$thinned = array_filter($result, fn(array $row) => $row['thinned']);

		$this->assertTrue(count($thinned) >= 5, count($thinned).' formes éclaircies à la vue d\'ensemble');
		$this->assertTrue(count(array_filter($thinned, fn(array $row) => $row['hooked'])) >= 3, 'des matières pleines suivent le vent et la teinte de chaque pied');
		$this->assertEquals([], array_column(array_filter($result, fn(array $row) => $row['same'] === FALSE), 'key'), 'formes peintes autrement que la pleine');
		$this->assertEquals([], array_column(array_filter($thinned, fn(array $row) => $row['open'] === FALSE), 'key'), 'formes éclaircies qui ne se voient que d\'un côté');

	}

	public function testClosingTheSceneFreesTheLightenedShapes(): void {

		$result = $this->run('
			const made = { géométries: new Set(), matières: new Set(), maillages: new Set() };
			const freed = new Set();
			const keep = (kind, item) => {
				if(made[kind].has(item) === false) {
					made[kind].add(item);
					item.addEventListener("dispose", () => freed.add(item));
				}
				return item;
			};

			const { thinned, models } = socle.crop;
			socle.crop.thinned = (...values) => keep("géométries", thinned(...values));
			socle.crop.models = (baked, list, options) => {
				const found = models(baked, list, options);
				if(options.light === true) {
					found.forEach(({ geometry }) => keep("géométries", geometry));
				}
				return found;
			};

			const { shapes } = socle.fruit;
			socle.fruit.shapes = options => {
				const found = shapes(options);
				if(options?.light === true) {
					found.forEach(shape => keep("géométries", shape));
				}
				return found;
			};

			const scene = mount(plan(300, 100));
			for(const date of ["2026-08-15", "2026-10-05"]) {
				show(scene, date);
				for(const zoom of [.7, 6, 40]) {
					look(scene, 120, 120, zoom);
					rest(scene);
					for(const [key, { mesh }] of scene.detail.copies) {
						keep("maillages", mesh);
						if(mesh.material !== scene.detail.sources.find(source => source.key === key)?.mesh.material) {
							keep("matières", mesh.material);
						}
					}
				}
			}

			const early = [...made.géométries].filter(item => freed.has(item)).length;
			scene.close();

			emit({ early, made: Object.fromEntries(Object.entries(made).map(([kind, items]) => [kind, items.size])), left: Object.fromEntries(Object.entries(made).map(([kind, items]) => [kind, [...items].filter(item => freed.has(item) === false).length])) });
		');

		$this->assertTrue(($result['made']['géométries'] ?? 0) > 10 and ($result['made']['maillages'] ?? 0) > 5 and ($result['made']['matières'] ?? 0) > 0, 'l\'allègement crée des formes, des maillages et des matières : '.json_encode($result['made'] ?? NULL));
		$this->assertEquals(0, $result['early'] ?? NULL, 'aucune forme ne se libère tant que la scène peut la reprendre');
		$this->assertEquals(['géométries' => 0, 'matières' => 0, 'maillages' => 0], $result['left'] ?? NULL, 'ce qui reste une fois la scène fermée');

	}

	/**
	 * Un feuillage éclairci qui couvre moins de terre découvre ses fruits : un champ de courges virait du vert à l'ocre en vue d'ensemble.
	 * Le champ entier se regarde donc, pieds et fruits posés par la scène, à chaque cran, les deux au même. L'engrais vert se regarde
	 * haut et serré : sa forme éclaircie n'y garde la couleur du champ que si sa teinte se règle au milieu de ses voisines.
	 */
	public function testAFieldKeepsItsColourFruitsAndLeavesTogether(): void {

		$result = $this->run('
			const species = '.json_encode(self::FRUITED).';
			const judge = (scene, middle, slug) => {
				const full = field(scene, middle, 0, slug);
				return { fruits: full.fruits, gaps: [2, 4, 6, 9].map(level => Math.hypot(...field(scene, middle, level, slug).colour.map((value, k) => value - full.colour[k]))) };
			};
			const open = (plan, date) => {
				const scene = mount(plan);
				show(scene, date);
				scene.detail.constructor.CEILING = 1;
				scene.detail.renew();
				frame(scene);
				return scene;
			};

			const scene = open(plan(species.length * 5, 12, species.flatMap(slug => Array(5).fill(slug))), "2026-10-12");
			const found = species.map((slug, index) => [slug, judge(scene, [(index * 5 + 2.5) * 1.7 - .25, 6], slug)]);
			emit(Object.fromEntries([...found, ["engrais-vert", judge(open(greenManure(), "2026-10-02"), [4.85, 30], "engrais-vert")]]));
		');

		$this->assertEquals([...self::FRUITED, 'engrais-vert'], array_keys($result), 'chaque champ est regardé');
		$this->assertEquals([], array_filter(self::FRUITED, fn(string $slug) => $result[$slug]['fruits'] < .01), 'champs sans fruit à voir');
		$this->assertEquals([], array_map(fn(array $row) => implode(', ', array_map(fn(float $gap) => round($gap, 1), $row['gaps'])), array_filter($result, fn(array $row) => max($row['gaps']) > self::TINTED)), 'champs dont la couleur change trop');

	}

	/**
	 * Un engrais vert qui lève passe entre deux formes éclaircies, chacune faite pour une hauteur : un champ semé le 14 septembre
	 * s'écartait de sa couleur les 22 et 23, quand il en suivait une de trop loin.
	 */
	public function testARisingSownFieldKeepsItsColour(): void {

		$result = $this->run('
			const scene = mount(greenManure());
			scene.detail.constructor.CEILING = 1;

			emit(Object.fromEntries(["2026-09-22", "2026-09-23"].map(day => {
				show(scene, day);
				rest(scene);
				return [day, [12, 30, 48].map(n => {
					const [full, light] = [0, 9].map(level => field(scene, [4.85, n], level, "engrais-vert").colour);
					return Math.hypot(...full.map((value, k) => value - light[k]));
				})];
			})));
		');

		$this->assertEquals(['2026-09-22', '2026-09-23'], array_keys($result), 'les deux jours sont regardés');
		$this->assertEquals([], array_map(fn(array $gaps) => implode(', ', array_map(fn(float $gap) => round($gap, 1), $gaps)), array_filter($result, fn(array $gaps) => max($gaps) > self::TINTED)), 'jours où le champ s\'écarte de sa couleur');

	}

	/**
	 * Une espèce qui pousse change de forme éclaircie en route : cela ne doit pas se voir d'un jour au suivant.
	 */
	public function testAGrowingFieldDoesNotChangeColourOvernight(): void {

		$result = $this->run('
			const species = '.json_encode(self::SOWN).';
			const sown = plan(species.length * 5, 12, species.flatMap(slug => Array(5).fill(slug)));
			const scene = mount({ ...sown, series: sown.series.map(series => ({ ...series, cultivations: series.cultivations.map(cultivation => ({ ...cultivation, startAction: "sowing" })) })) });
			scene.detail.constructor.CEILING = 1;

			// Le champ de chaque espèce se regarde la veille et le jour où elle change de forme éclaircie
			const LAST = 9, days = Array.from({ length: 120 }, (_, i) => new Date(Date.UTC(2026, 3, 20 + i)).toISOString().slice(0, 10));
			const middle = index => [(index * 5 + 2.5) * 1.7 - .25, 6];
			const gap = (a, b) => Math.hypot(...a.map((value, k) => value - b[k]));
			const shapes = day => {
				show(scene, day);
				rest(scene);
				return new Map(species.map(slug => {
					const source = scene.detail.sources.find(({ key }) => key === slug);
					return [slug, source ? scene.detail.copies.get(slug).geometry : null];
				}));
			};
			const colours = (day, index) => {
				show(scene, day);
				rest(scene);
				return [0, LAST].map(level => field(scene, middle(index), level, species[index]).colour);
			};

			const changes = [];
			let before = null;
			for(const [i, day] of days.entries()) {
				const now = shapes(day);
				species.forEach((slug, index) => {
					if(before !== null && before.get(slug) !== null && now.get(slug) !== null && before.get(slug) !== now.get(slug)) {
						changes.push([slug, index, days[i - 1], day]);
					}
				});
				before = now;
			}

			emit(changes.map(([slug, index, eve, day]) => {
				const [[full, light], [fullAfter, lightAfter]] = [colours(eve, index), colours(day, index)];
				return { slug, day, jump: gap(light, lightAfter) - gap(full, fullAfter), gap: Math.max(gap(full, light), gap(fullAfter, lightAfter)) };
			}));
		');

		$this->assertEquals([], array_diff(self::SOWN, array_column($result, 'slug')), 'espèces dont la forme ne change pas de la saison');
		$this->assertEquals([], array_values(array_map(fn(array $row) => $row['slug'].' le '.$row['day'].' : '.round($row['jump'], 1), array_filter($result, fn(array $row) => $row['jump'] > self::jump($row['slug'])))), 'champs dont la couleur saute en une nuit');
		$this->assertEquals([], array_values(array_map(fn(array $row) => $row['slug'].' le '.$row['day'].' : '.round($row['gap'], 1), array_filter($result, fn(array $row) => $row['gap'] > self::tinted($row['slug'])))), 'champs qui s\'écartent de leur couleur');

	}

	/**
	 * La lecture passe et repasse au bord du plafond : deux jours dont l'un le dépasse d'un cheveu et l'autre non.
	 */
	public function testAShapeDoesNotFlickerAroundTheCeiling(): void {

		$result = $this->run('
			const scene = mount(plan(16, 40));
			look(scene, 20, 20, 3);

			const weights = ["2026-08-14", "2026-08-15"].map(day => {
				show(scene, day);
				frame(scene);
				return last.triangles;
			});

			scene.detail.constructor.CEILING = Math.min(...weights) - 1;
			show(scene, "2026-08-14");
			rest(scene);

			const levels = () => JSON.stringify([...scene.detail.levels].filter(([, level]) => level > 0).sort());
			const seen = [levels()];

			for(let i = 0; i < 6; i++) {
				scene.detail.constructor.CEILING = Math.min(...weights) + ((i % 2 === 0) ? 200 : -200);
				show(scene, (i % 2 === 0) ? "2026-08-15" : "2026-08-14");
				rest(scene);
				seen.push(levels());
			}

			emit({ seen: [...new Set(seen)] });
		');

		$this->assertEquals(1, count($result['seen'] ?? []), 'les mêmes espèces restent allégées d\'un jour à l\'autre : '.implode(' puis ', $result['seen'] ?? []));
		$this->assertTrue(($result['seen'][0] ?? '[]') !== '[]', 'une espèce au moins est allégée');

	}

	public function testThePhotoCarriesFullCrops(): void {

		$result = $this->run('
			const scene = mount(plan(300, 100));
			show(scene, "2026-08-15");
			look(scene, 120, 120, .7);
			rest(scene);

			// La page publique, que mount() monte, n\'a pas de mode photo
			scene.bindPhoto(scene.plan, () => {}, () => {});

			const before = [last.triangles, print(scene)];
			const clicks = listeners.filter(({ type, listener }) => type === "click" && String(listener).includes("toBlob"));
			clicks.forEach(({ listener }) => listener());
			const photo = last.triangles;
			frame(scene);

			emit({ clicks: clicks.length, screen: before[0], photo, full: full(scene), same: before[1] === print(scene) });
		');

		$this->assertEquals(1, $result['clicks'] ?? NULL, 'le bouton d\'enregistrement de la photo se retrouve');
		$this->assertTrue(($result['screen'] ?? PHP_INT_MAX) <= self::CEILING, 'l\'écran tient sous le plafond');
		$this->assertTrue(($result['photo'] ?? 0) >= ($result['full'] ?? PHP_INT_MAX), 'la photo porte toutes les cultures, pleines : '.($result['photo'] ?? 0).' pour '.($result['full'] ?? 0));
		$this->assertTrue($result['same'] ?? FALSE, 'l\'écran reprend ses cultures après la photo');

	}

	/**
	 * Un plan de seize planches avec un poulailler à l'est, puis le même sans lui : ce que la scène entière en fait de près, de loin, figée
	 * pour une photo, dans un film, sous un clic, sous un paysage, une fois fermée et sous « Moins d'animations ».
	 */
	public function testHensLiveInFrontOfTheirCoop(): void {

		$result = $this->run('
			const made = plan(16, 20);
			const row = { id: 1, layer: null, kit: "poulailler-mobile", building: null, object: null, coordinates: [3.1 + 36 / (111320 * Math.cos(45.6 * Math.PI / 180)), 45.6 + 14 / 110540], angle: 0, size: 1, seed: null, width: null, model: null, trace: null, diameter: null, laying: null, zone: null, plot: null, hedge: false, gate: null };
			const scene = mount({ ...made, decor: [row] }), none = mount(made);
			scene.ambience.stopIntro();
			none.ambience.stopIntro();
			look(scene, 32, 10, 14);
			show(scene, "2026-07-15");
			frame(scene);
			const { hens } = scene, { mesh } = hens;
			const drawn = () => {
				frame(scene);
				return (scene.scene.children.includes(mesh) && mesh.visible && mesh.layers.test(scene.camera.layers)) ? mesh.count : 0;
			};
			// Une demi-minute de la vraie boucle, à dix images par seconde
			const lives = () => {
				const before = JSON.stringify(hens.hens.map(({ stance }) => stance));
				for(let i = 0; i < 300; i++) {
					clock += 84;
					frame(scene);
				}
				return JSON.stringify(hens.hens.map(({ stance }) => stance)) !== before;
			};
			const seen = { near: drawn(), lives: lives() };
			scene.photo = true;
			scene.record = { active: false, frame: () => {} };
			seen.photo = drawn();
			scene.record.active = true;
			seen.film = drawn();
			scene.photo = false;
			scene.record = null;
			look(scene, 32, 10, 5);
			seen.far = drawn();
			look(scene, 32, 10, 14);
			show(scene, "2026-07-15");
			frame(scene);
			const { room } = scene.detail;
			scene.scene.remove(mesh);
			show(scene, "2026-07-15");
			frame(scene);
			const counted = scene.detail.room - room;
			scene.scene.add(mesh);
			// Une poule au bout est de la dernière planche, la caméra à l\'est : sa tête se dessine sur la planche
			const [hen] = hens.hens, bed = scene.geometry.beds[15], head = new THREE.Vector3(bed.origin.x + 1.6, 1, -10);
			hen.stance = { x: head.x, z: head.z, turn: 0 };
			scene.camera.updateMatrixWorld();
			head.project(scene.camera);
			const touched = scene.target(scene.ground({ getBoundingClientRect: () => ({ left: 0, top: 0, width: 1469, height: 820 }) }, { clientX: (head.x + 1) / 2 * 1469, clientY: (1 - head.y) / 2 * 820 }), scene.geometry);
			// Le pied de la rampe tel que le modèle posé le montre : ses sommets au ras du sol, devant et à droite
			const [coop] = scene.decor.elements, { position } = coop.root.children[0].geometry.attributes, low = [];
			coop.root.updateMatrixWorld(true);
			for(let i = 0; i < position.count; i++) {
				if(position.getY(i) < .02 && position.getX(i) > .5 && position.getZ(i) > 3.5) {
					low.push(new THREE.Vector3().fromBufferAttribute(position, i).applyMatrix4(coop.root.matrixWorld));
				}
			}
			const { foot } = hens.flocks[0], ramp = Math.max(...low.map(({ x, z }) => Math.hypot(x - foot.x, z + foot.n)));
			// Ce que la scène leur donne : le paysage monté après elles, et de quoi rendre leur mémoire en se fermant
			scene.landscape = { hamlet: { clear: () => false }, dispose: () => {}, frame: () => {}, spare: () => 0 };
			hens.frame(clock += 16, 14, scene.camera);
			const housed = hens.hens.length;
			let freed = 0;
			mesh.addEventListener("dispose", () => freed++);
			scene.close();
			// Le même plan ouvert sous « Moins d\'animations »
			const { matchMedia } = window;
			window.matchMedia = query => ({ matches: query.includes("reduced-motion"), addEventListener: () => {} });
			const still = mount({ ...made, decor: [row] });
			window.matchMedia = matchMedia;
			look(still, 32, 10, 14);
			show(still, "2026-07-15");
			frame(still);
			const pose = () => JSON.stringify([still.hens.hens.map(({ stance }) => stance), [...still.hens.data]]);
			const first = pose();
			for(let i = 0; i < 100; i++) {
				clock += 84;
				frame(still);
			}
			emit({ seen, counted, ramp: [low.length > 0, ramp], touched: touched?.bed ?? null, bed: bed.id, none: [none.hens.mesh, none.hens.hens.length], housed, freed, still: [still.hens.hens.length, pose() === first] });
		');

		$this->assertEquals(['near' => 5, 'lives' => TRUE, 'photo' => 5, 'film' => 5, 'far' => 0], $result['seen'] ?? NULL, 'cinq poules vivent devant le poulailler, sur une photo et dans un film aussi, et ne se dessinent plus au recul');
		$this->assertTrue(($result['ramp'][0] ?? FALSE) and $result['ramp'][1] < .3, 'autour du pied de sa rampe : '.json_encode($result['ramp'] ?? NULL));
		$this->assertEquals(3780, $result['counted'] ?? NULL, 'le plafond de triangles les compte');
		$this->assertEquals($result['bed'] ?? NULL, $result['touched'] ?? NULL, 'un clic sur une poule choisit la planche qu\'elle cache');
		$this->assertEquals([NULL, 0], $result['none'] ?? [], 'le même plan sans poulailler n\'en monte aucune');
		$this->assertEquals(0, $result['housed'] ?? NULL, 'les maisons du paysage allumé après elles les font partir');
		$this->assertEquals(1, $result['freed'] ?? NULL, 'la scène fermée rend leur maillage');
		$this->assertEquals([5, TRUE], $result['still'] ?? NULL, 'ouverte sous « Moins d\'animations », la scène les montre immobiles');

	}

	/**
	 * Les hirondelles quittent la scène figée, la photo ou « Moins d'animations », et volent dans un film. Leur poids reste compté.
	 */
	public function testSwallowsFlyOnlyWhileTheSceneMoves(): void {

		$result = $this->run('
			const scene = mount(plan(16, 20));
			scene.ambience.stopIntro();
			look(scene, 13, 10, 14);
			const { meshes } = scene.swallows;
			const drawn = () => {
				frame(scene);
				return meshes.filter(mesh => mesh.visible && mesh.layers.test(scene.camera.layers)).length;
			};
			const seen = {};
			show(scene, "2026-01-15");
			seen.winter = drawn();
			show(scene, "2026-07-15");
			seen.summer = drawn();
			const near = scene.detail.room;
			look(scene, 13, 10, 1);
			show(scene, "2026-07-15");
			seen.far = drawn();
			const far = scene.detail.room;
			look(scene, 13, 10, 14);
			scene.photo = true;
			scene.record = { active: false, frame: () => {} };
			seen.photo = drawn();
			scene.record.active = true;
			seen.film = drawn();
			scene.photo = false;
			seen.after = drawn();
			scene.still = true;
			seen.still = drawn();
			// Les mêmes vues lues sans elles
			meshes.forEach(mesh => scene.scene.remove(mesh));
			const kept = [[14, near], [1, far]].map(([zoom, room]) => {
				look(scene, 13, 10, zoom);
				show(scene, "2026-07-15");
				frame(scene);
				return scene.detail.room - room;
			});
			emit({ seen, kept });
		');

		$this->assertEquals(['winter' => 0, 'summer' => 3, 'far' => 0, 'photo' => 0, 'film' => 3, 'after' => 3, 'still' => 0], $result['seen'] ?? NULL, 'elles volent l\'été, de près, dans la scène qui bouge et dans un film');
		$this->assertEquals([1260, 1260], $result['kept'] ?? NULL, 'le plafond garde leur place, de près comme de loin, où un retour de la vue ne le relit pas');

	}

	/**
	 * Gardée pendant que le paysage arrive, l'image montrait des arbres à moitié dressés. Elle attend qu'il soit entier, quelques secondes au plus.
	 */
	public function testAKeptImageWaitsForTheLandscape(): void {

		$result = $this->run('
			const scene = mount(plan(4, 10)), wait = ms => new Promise(resolve => setTimeout(resolve, ms));
			scene.bindPhoto(scene.plan, () => {}, () => {});
			const [{ listener: keep }] = listeners.filter(({ type, listener }) => type === "click" && String(listener).includes("toBlob"));
			let kept = 0;
			scene.detail.full = () => { kept++; };
			const after = async (landscape, clicks, ms) => { kept = 0; scene.landscape = landscape; for(let i = 0; i < clicks; i++) keep(); const first = kept; await wait(ms); return [first, kept]; };

			const seen = { none: await after(null, 1, 0), whole: await after({ whole: true }, 1, 0) };
			const rising = { whole: false };
			seen.rising = await after(rising, 3, 200);
			rising.whole = true;
			await wait(200);
			seen.risen = kept;
			// Un montage qui ne finit pas
			scene.constructor.COMPOSING = 100;
			seen.stuck = await after({ whole: false }, 1, 400);
			// Le mode photo quitté, puis la scène fermée, pendant que l\'image attend
			const [{ listener: leave }] = listeners.filter(({ type, listener }) => type === "click" && String(listener) === "() => photo(false)");
			const waiting = { whole: false, dispose() {} };
			scene.record = { active: false, frame() {}, cancel() {}, dispose() {} };
			seen.left = [await after(waiting, 1, 0)];
			leave();
			await wait(300);
			seen.left.push(kept);
			seen.closed = [await after(waiting, 1, 0)];
			scene.close();
			await wait(300);
			seen.closed.push(kept);
			emit(seen);
		');

		$this->assertEquals([[1, 1], [1, 1]], [$result['none'] ?? NULL, $result['whole'] ?? NULL], 'sans paysage ou devant un paysage entier, l\'image se garde au clic');
		$this->assertEquals([[0, 0], 1], [$result['rising'] ?? NULL, $result['risen'] ?? NULL], 'tant qu\'il arrive, elle attend, et trois clics n\'en gardent qu\'une');
		$this->assertEquals([0, 1], $result['stuck'] ?? NULL, 'un paysage qui ne vient pas ne la retient pas');
		$this->assertEquals([[[0, 0], 0], [[0, 0], 0]], [$result['left'] ?? NULL, $result['closed'] ?? NULL], 'le mode photo quitté ou la scène fermée, rien ne se garde plus');

	}

	/**
	 * « Moins d'animations » demandé au système : ce qui bouge tout seul se tient posé, et la vue s'ouvre à sa place. Sans ce
	 * réglage, chaque chose bouge.
	 */
	public function testReducedMotionHoldsTheSceneStill(): void {

		$result = $this->run('
			const made = plan(16, 20, ["tomate", "carotte", "poireau"]);
			const [lng0, lat0] = made.center;
			const at = (x, n) => [lng0 + x / (111320 * Math.cos(lat0 * Math.PI / 180)), lat0 + n / 110540];
			const tree = { size: 1, angle: 0, trace: null, zone: null, plot: null, width: null, model: null, layer: null, diameter: null, laying: null, building: null, object: null };
			Object.assign(made, {
				plots: [{ ...made.plots[0] }],
				zones: [{ ...made.zones[0], coordinates: [at(-25, -25), at(50, -25), at(50, 45), at(-25, 45), at(-25, -25)] }],
				decor: [
					...[[-8, 4], [-10, 16], [34, 4], [36, 18]].map(([x, n], index) => ({ ...tree, id: index + 1, kit: "chene", seed: index + 1, coordinates: at(x, n) })),
					{ ...tree, id: 5, kit: "haie", seed: 5, coordinates: at(13, -14), trace: [at(-6, -14), at(32, -14)] }
				],
				crew: [["2026-06-17", 3]],
				harvests: [["2026-06-16", 1, 1, 12, "kg"]],
				today: "2026-06-17"
			});

			// La sieste se fait entre midi et deux
			const { getHours } = Date.prototype;
			Date.prototype.getHours = () => 13;

			const seen = matches => {

				window.matchMedia = () => ({ matches, addEventListener: () => {} });
				// L\'équipe parait une fois le planning lu, dans un temps libre que ce scénario, joué d\'un trait, n\'a jamais
				globalThis.requestIdleCallback = callback => callback();

				const scene = mount(made);
				const flight = scene.ambience.intro !== null;
				show(scene, "2026-06-17");
				// La semaine se lit sur la frise, que ce banc n\'a pas, et un geste arrête le survol
				scene.week = 25;
				scene.ambience.stopIntro();
				look(scene, 13, 10, 14);
				scene.choose(scene.plan, { kind: "bed", id: 8 });

				const { crew, insects, fauna, antics, ambience } = scene;
				const mesh = ({ count, instanceMatrix }) => [count, ...Array.from(instanceMatrix.array.subarray(0, count * 16), value => Math.round(value * 1e5))];
				const pose = root => {
					const list = [];
					root.updateWorldMatrix(true, true);
					root.traverseVisible(object => list.push(...object.matrixWorld.elements.map(value => Math.round(value * 1e5))));
					return list;
				};
				const parts = {
					team: () => crew.farmers.filter(farmer => farmer.on).map(farmer => pose(farmer.root)),
					gust: () => ambience.gustForce.value,
					butterflies: () => insects.pieces.map(piece => mesh(piece.mesh)),
					bees: () => mesh(insects.bee),
					birds: () => fauna.birds.map(bird => [pose(bird.perched.root), pose(bird.flying.root)]),
					hedgehog: () => pose(fauna.hedgehog.figure.root),
					nap: () => [pose(antics.nap), mesh(antics.letters)],
					spills: () => antics.spills.length,
					marker: () => pose(scene.marker)
				};

				// Vingt secondes pour que chacun prenne sa place, puis soixante, et la course du repère
				const heights = [];
				const run = seconds => {
					const poses = Object.fromEntries(Object.keys(parts).map(name => [name, new Set()]));
					for(let i = 0; i < seconds * 10; i++) {
						scene.renderer.loop(clock += 100);
						Object.entries(parts).forEach(([name, read]) => poses[name].add(JSON.stringify(read())));
						heights.push(scene.marker.position.y);
					}
					return Object.fromEntries(Object.entries(poses).map(([name, set]) => [name, set.size]));
				};
				const count = () => ({
					team: crew.farmers.filter(farmer => farmer.root.visible).length,
					butterflies: insects.pieces[0].mesh.count,
					bees: insects.bee.count,
					perched: fauna.birds.filter(bird => bird.perched.root.visible).length,
					flying: fauna.birds.filter(bird => bird.flying.root.visible).length,
					hedgehog: fauna.hedgehog.figure.root.visible,
					nap: antics.nap.visible,
					marker: scene.marker.visible
				});

				run(20);
				const poses = run(60);
				const middle = (Math.min(...heights) + Math.max(...heights)) / 2;
				const shown = count();

				// Une vue neuve a ses papillons et ses oiseaux elle aussi
				look(scene, 24, 10, 20);
				run(30);

				return { flight, poses, middle, shown, moved: count() };

			};

			const [moving, still] = [seen(false), seen(true)];
			Date.prototype.getHours = getHours;
			emit({ moving, still });
		');

		[$moving, $still] = [$result['moving'] ?? [], $result['still'] ?? []];

		$this->assertEquals([], array_keys(array_filter($moving['poses'] ?? ['aucune image' => 1], fn($count) => $count < 2)), 'sans le réglage, chaque chose bouge en une minute : '.json_encode($moving));
		$this->assertTrue($moving['flight'] ?? FALSE, 'et la vue s\'ouvre par son survol');
		$this->assertEquals([], array_filter($still['poses'] ?? ['aucune image' => 2], fn($count) => $count > 1), 'avec lui, rien ne change en une minute, ce qui bouge encore : '.json_encode(array_filter($still['poses'] ?? [], fn($count) => $count > 1)));
		$this->assertEquals(FALSE, $still['flight'] ?? NULL, 'et le survol ne part pas');
		$this->assertTrue(abs(($still['middle'] ?? 0) - ($moving['middle'] ?? 9)) < .01, 'le repère de la planche choisie se tient à mi-hauteur de sa course : '.json_encode([$still['middle'] ?? NULL, $moving['middle'] ?? NULL]));

		foreach(['shown' => 'dans la vue d\'ouverture', 'moved' => 'dans une vue neuve'] as $view => $where) {
			$this->assertEquals([3, 12, 2, 0, TRUE, TRUE, TRUE], [$still[$view]['team'] ?? NULL, $still[$view]['butterflies'] ?? NULL, $still[$view]['perched'] ?? NULL, $still[$view]['flying'] ?? NULL, $still[$view]['hedgehog'] ?? NULL, $still[$view]['nap'] ?? NULL, $still[$view]['marker'] ?? NULL], 'chacun est là et posé '.$where.', l\'équipe, les papillons, les oiseaux, le hérisson, la sieste et le repère : '.json_encode($still[$view] ?? NULL));
			$this->assertTrue(($still[$view]['bees'] ?? 0) > 0, 'les abeilles aussi '.$where);
		}

	}

	/**
	 * Les planches 1 à 4 portent des tomates et des carottes associées, dont seules les carottes se récoltent, les suivantes des poireaux et des
	 * tomates, qui se récoltent ensemble. Chacun ne porte qu'une des cultures que sa planche récolte, et l'équipe se les partage. La semaine
	 * d'après, le fer de la houe frappe le lit, posé au-dessus du sol des pieds, et le sol dans un jardin de pommiers, qui n'a pas de lit.
	 */
	public function testTheCrewCarriesWhatItsBedGrows(): void {

		$result = $this->run($this->getCarried().'
			globalThis.requestIdleCallback = callback => callback();
			const hoed = made => Object.assign(made, {
				actions: [{ id: 1, fqn: null, name: "Binage" }],
				tasks: made.series.map(({ id }) => [id, id, null, 1, "2026-W26", null, null, false, null, null]),
				crew: [["2026-06-17", 4], ["2026-06-24", 4]],
				today: "2026-06-17"
			});
			const present = ({ crew }) => crew.farmers.filter(({ on, shown }) => on && shown === 1);

			// Le plus bas où descend le fer de chacun, en vingt-cinq secondes de binage
			const dig = scene => {
				scene.week = 26;
				show(scene, "2026-06-24");
				const low = new Map(), point = new THREE.Vector3();
				for(let i = 0; i < 25 * 60; i++) {
					frame(scene);
					present(scene).filter(({ pose, path, facing, heading }) => pose === "hoe" && path.length === 0 && facing === heading).forEach(farmer => {
						const { mesh } = farmer.body.tool, { position } = mesh.geometry.attributes;
						farmer.root.updateWorldMatrix(true, true);
						for(let k = 0; k < position.count; k++) {
							low.set(farmer, Math.min(low.get(farmer) ?? Infinity, point.fromBufferAttribute(position, k).applyMatrix4(mesh.matrixWorld).y));
						}
					});
				}
				return [...low.values()];
			};

			const made = hoed(plan(8, 20, [...Array(4).fill("tomate"), ...Array(4).fill("poireau")]));
			made.series.forEach(({ id, cultivations }) => {
				const fqn = (id > 4) ? "tomate" : "carotte";
				cultivations.push({ ...cultivations[0], id: id + 10, fqn, plant: fqn });
			});
			made.harvests = made.series.flatMap(({ id, cultivations }) => cultivations.slice((id > 4) ? 0 : 1).map(cultivation => ["2026-06-16", id, cultivation.id, 12, "kg"]));
			const scene = mount(made);

			// La semaine se lit sur la frise, que ce banc n\'a pas
			scene.week = 25;
			show(scene, "2026-06-17");
			for(let i = 0; i < 40 * 60; i++) {
				frame(scene);
			}
			const loads = present(scene).map(farmer => [(farmer.task.bed > 4) ? "poireaux et tomates" : "carottes et tomates", ...carried(farmer.crate ?? farmer.barrow)].join(" : ")).sort();

			emit({ loads, bed: MapScene.BED_BASE + MapScene.BED_HEIGHT, low: dig(scene), orchard: dig(mount(hoed(plan(4, 20, ["pomme"])))) });
		');

		$this->assertEquals(4, count($result['loads'] ?? []), 'quatre personnes cueillent');
		$this->assertEquals(['carottes et tomates : carotte', 'poireaux et tomates : poireau', 'poireaux et tomates : tomate'], array_values(array_unique($result['loads'] ?? [])), 'des carottes sans tomates aux quatre premières planches, et aux autres des poireaux pour l\'un, des tomates pour l\'autre');

		if($this->assertDecorPresent([count($result['low'] ?? []), count($result['orchard'] ?? [])] === [4, 4], 'quatre personnes qui binent la semaine suivante, dans chacun des deux jardins ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertTrue(max($result['low']) < $result['bed'], 'le fer entre dans le lit, haut de '.$result['bed'].' m : '.json_encode($result['low']));
		$this->assertTrue(min($result['low']) > 0, 'sans descendre sous le sol des pieds : '.json_encode($result['low']));
		$this->assertTrue(max($result['orchard']) < 0, 'sous les pommiers, sans lit, il entre dans le sol des pieds : '.json_encode($result['orchard']));
		$this->assertTrue(min($result['orchard']) > -.07, 'sans y disparaitre : '.json_encode($result['orchard']));

	}

	/**
	 * Une série sans dates ne se dessine pas, et une intervention peut la récolter : la caisse porte la culture que le plan lui donne, et
	 * jamais ce que porte le modèle, même quand la série n'a pas de culture.
	 */
	public function testAnUndatedSeriesFillsItsCrate(): void {

		$result = $this->run($this->getCarried().'
			globalThis.requestIdleCallback = callback => callback();
			const made = plan(4, 20, Array(4).fill("carotte"));
			made.series.forEach((series, index) => Object.assign(series, { start: null, stop: null, cultivations: (index < 2) ? series.cultivations : [] }));
			Object.assign(made, {
				harvests: made.series.map(({ id, cultivations }) => ["2026-06-16", id, cultivations[0]?.id ?? null, 12, "kg"]),
				crew: [["2026-06-17", 2]],
				today: "2026-06-17"
			});
			const scene = mount(made);

			scene.week = 25;
			show(scene, "2026-06-17");

			const seen = { named: new Set(), unnamed: new Set() };
			for(let i = 0; i < 150 * 60; i++) {
				frame(scene);
				scene.crew.farmers.filter(({ on, shown, task, path, content, fill }) => on && shown === 1 && task !== null && path.length === 0 && (content === null || fill > 1)).forEach(farmer => {
					const { mesh, garnish } = farmer.gear.crate;
					seen[(farmer.task.bed < 3) ? "named" : "unnamed"].add((mesh.geometry === garnish) ? "celle du modèle" : carried(mesh).join());
				});
			}

			emit({ drawn: scene.crops.series.size, named: [...seen.named], unnamed: [...seen.unnamed] });
		');

		$this->assertEquals(0, $result['drawn'] ?? NULL, 'aucune de ces séries ne se dessine');
		$this->assertEquals(['carotte'], $result['named'] ?? NULL, 'des carottes, celles de la série : '.json_encode($result['named'] ?? NULL));
		$this->assertEquals([''], $result['unnamed'] ?? NULL, 'sans culture, un tas sans couleur connue, et pas la caisse du modèle : '.json_encode($result['unnamed'] ?? NULL));

	}

	/**
	 * Une caisse garnie remplace celle du modèle : chaque culture du catalogue, à chaque palier, y tient sans un triangle de plus, et son tas
	 * monte ou s'étend d'un palier à l'autre. Ce qui se cueille en long y est couché.
	 */
	public function testAFilledCrateWeighsNoMoreThanItsModel(): void {

		$result = $this->run('
			const { crew, crops } = mount(plan(2, 20, ["tomate"]));
			const count = geometry => geometry.attributes.position.count / 3;
			const judged = {};

			// La hauteur d\'un triangle rapportée à sa longueur au sol, la plus grande d\'un tas
			const steepness = ({ attributes: { position } }) => Math.max(...Array.from({ length: position.count / 3 }, (_, i) => {
				const corners = [0, 1, 2].map(k => new THREE.Vector3().fromBufferAttribute(position, i * 3 + k));
				const { x, y, z } = new THREE.Box3().setFromPoints(corners).getSize(new THREE.Vector3());
				return y / Math.hypot(x, z);
			}));

			for(const [role, name] of [["crate", "caisse"], ["barrow", "brouette"]]) {
				crew.equip(crew.cast[0], role);
				const most = count(crew.cast[0].gear[role].garnish);
				const wrong = { heavy: [], broken: [], alike: [] }, laid = [];
				for(const entry of [...catalog.species, socle.species.get(null, "carotte violette"), null]) {
					const slug = entry?.slug ?? null, crop = { entry, color: "#888888" };
					const steep = [];
					const content = { key: String(slug), heap: room => {
						const heap = socle.fruit.heap({ ...socle.fruit.picked(crop.entry), color: crops.colorOf(crop) }, room);
						steep.push(steepness(heap));
						return heap;
					} };
					const levels = [0, 1, 2, 3].map(level => crew.filled(role, content, level));
					// Le volume que le tas occupe : la surface de ses pièces par leur hauteur
					const sizes = levels.map(({ attributes: { position } }) => {
						const [a, b, c] = [0, 1, 2].map(() => new THREE.Vector3());
						let sum = 0;
						for(let i = 0; i < position.count; i += 3) {
							[a, b, c].forEach((point, k) => point.fromBufferAttribute(position, i + k));
							const up = b.clone().sub(a).cross(c.clone().sub(a)).y / 2;
							sum += (up > 0) ? up * (a.y + b.y + c.y) / 3 : 0;
						}
						return sum;
					});
					levels.some(geometry => count(geometry) > most) && wrong.heavy.push(slug + " " + levels.map(count).join("/"));
					levels.some(({ attributes }) => ["position", "normal", "color"].some(name => attributes[name].array.some(value => Number.isFinite(value) === false))) && wrong.broken.push(slug);
					sizes.some((size, level) => level > 0 && size < sizes[level - 1] + .005) && wrong.alike.push(slug + " " + sizes.map(size => size.toFixed(3)).join("/"));
					steep.length === 3 && steep.every(value => value < .5) && socle.fruit.picked(entry).lying && laid.push(slug);
				}
				judged[role] = { most, species: catalog.species.length + 1, ...wrong, laid };
			}
			emit(judged);
		');

		foreach(['crate' => ['la caisse', 80], 'barrow' => ['la brouette', 152]] as $role => [$name, $most]) {
			$this->assertEquals($most, $result[$role]['most'] ?? NULL, $name.' du modèle a '.$most.' triangles');
			$this->assertTrue(($result[$role]['species'] ?? 0) > 150, $name.' se garnit de chaque culture du catalogue');
			$this->assertEquals([], $result[$role]['heavy'] ?? NULL, $name.' ne dépasse le modèle pour aucune culture');
			$this->assertEquals([], $result[$role]['broken'] ?? NULL, $name.' a des sommets justes');
			$this->assertEquals([], $result[$role]['alike'] ?? NULL, $name.' se remplit d\'un palier à l\'autre');
			$this->assertEquals([], array_values(array_diff(self::LONG, $result[$role]['laid'] ?? [])), $name.' ne porte debout rien de ce qui se cueille en long');
		}

	}

	/**
	 * Une plante qui se cueille en feuille garnit la caisse de la couleur de ses feuilles, et celle dont on cueille la fleur, de sa fleur,
	 * chacune une couleur de son modèle.
	 */
	public function testAPickedLeafFillsTheCrateWithItsOwnGreen(): void {

		$leaves = ['tabac' => '#7fa246', 'geranium-rosat' => '#86ac78', 'absinthe' => '#a9bba6', 'ail-des-ours' => '#4f9444'];
		$flowers = ['angelique' => '#d3e07f', 'cataire' => '#9d8fd6', 'melilot' => '#f5d22c', 'tanaisie' => '#f2c21c'];

		$models = json_decode(file_get_contents(LIME_DIRECTORY.'/base/scene/static/model/models.json'), TRUE)['models'];

		$result = $this->run('
			const { crops } = mount(plan(2, 20, ["tomate"]));
			emit(Object.fromEntries('.json_encode(array_keys($leaves + $flowers)).'.map(slug => {
				const entry = catalog.species.find(entry => entry.slug === slug), color = crops.colorOf({ entry, color: "#888888" });
				const { r, g, b } = new THREE.Color(color);
				return [slug, { color, green: g > r && g > b }];
			})));
		');

		foreach($leaves + $flowers as $slug => $color) {
			$this->assertEquals($color, $result[$slug]['color'] ?? NULL, $slug.' : la couleur de son tas (colorOf(), production/map/static/js/scene.js)');
			$this->assertTrue(in_array(ltrim($color, '#'), array_column($models[$slug]['parts'] ?? [], 'color')), $slug.' : une couleur de son modèle');
		}

		foreach($leaves as $slug => $color) {
			$this->assertTrue($result[$slug]['green'] ?? NULL, $slug.' se cueille en feuille, son tas est vert');
		}

	}

	/**
	 * Une face ne se dessine que de l'endroit : là où le regard rencontre un envers sans un endroit contre lui, à l'épaisseur d'une paroi
	 * près, on voit le sol à travers la caisse. Elle se regarde d'en haut et de huit côtés, à la pente de la vue d'ouverture.
	 */
	public function testAFilledCrateHasNoHole(): void {

		$result = $this->run('
			const { crew, crops } = mount(plan(2, 20, ["tomate"]));
			const [rays, center, size] = [new THREE.Raycaster(), new THREE.Vector3(), new THREE.Vector3()];
			const sides = [new THREE.Vector3(0, -1, .001), ...Array.from({ length: 8 }, (_, i) => new THREE.Vector3(Math.cos(i * Math.PI / 4 + .2) * 240, -173, Math.sin(i * Math.PI / 4 + .2) * 240))].map(side => side.normalize());

			// Les regards qui passent au travers, et ceux qui rencontrent quelque chose
			const holes = geometry => {
				const mesh = new THREE.Mesh(geometry, new THREE.MeshBasicMaterial({ side: THREE.DoubleSide }));
				geometry.computeBoundingBox();
				geometry.boundingBox.getCenter(center);
				const reach = geometry.boundingBox.getSize(size).length() / 2;
				const seen = { hit: 0, through: 0 };
				for(const side of sides) {
					const across = new THREE.Vector3(0, 0, 1).cross(side).normalize(), up = across.clone().cross(side);
					for(let i = 0; i < 28 * 28; i++) {
						const from = center.clone().addScaledVector(side, -3).addScaledVector(across, ((i % 28 + .5) / 14 - 1) * reach).addScaledVector(up, ((Math.floor(i / 28) + .5) / 14 - 1) * reach);
						rays.set(from, side);
						const hits = rays.intersectObject(mesh);
						if(hits.length > 0) {
							seen.hit++;
							seen.through += hits.some(({ distance, face }) => distance < hits[0].distance + .06 && face.normal.dot(side) < 0) ? 0 : 1;
						}
					}
				}
				return seen;
			};

			const judged = {};
			for(const role of ["crate", "barrow"]) {
				crew.equip(crew.cast[0], role);
				judged[role + " du modèle"] = holes(crew.cast[0].gear[role].garnish);
				for(const slug of ["tomate", "laitue", "poireau"]) {
					const entry = catalog.species.find(entry => entry.slug === slug);
					const content = { key: slug, heap: room => socle.fruit.heap({ ...socle.fruit.picked(entry), color: "#888888" }, room) };
					[0, 1, 2, 3].forEach(level => { judged[[role, slug, level].join(" ")] = holes(crew.filled(role, content, level)); });
				}
			}
			emit(judged);
		');

		$this->assertEquals(26, count($result), 'la caisse et la brouette du modèle, et leurs quatre paliers pour trois cultures');
		$this->assertTrue(min(array_column($result, 'hit') ?: [0]) > 500, 'chacune se regarde');
		$this->assertEquals([], array_keys(array_filter($result, fn($seen) => $seen['through'] > $seen['hit'] * .02)), 'on ne voit à travers aucune, à deux regards sur cent près, qui rasent son pied ou un joint : '.json_encode($result));

	}

	/**
	 * Les arbres et les haies prennent la rafale des cultures, au même moment et dans le même sens. Celle des cultures garde sa force. Quand le
	 * système demande moins d'animations, le décor se dessine par le programme qu'il a sans le vent.
	 */
	public function testTreesLeanWithTheGustOfTheCrops(): void {

		$result = $this->run('
			const compile = material => {
				const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
				material.onBeforeCompile(shader);
				return shader;
			};
			const seen = matches => {
				window.matchMedia = () => ({ matches, addEventListener: () => {} });
				const scene = mount(plan(16, 20)), { material } = scene.decor, decor = compile(material), crops = [scene.crops.material, scene.crops.leafMaterial].map(compile);
				const wave = ({ vertexShader }, at) => vertexShader.match(/Wave = (pow.*? . ambGust)/)?.[1].replace(at, "PLACE") ?? null;
				return {
					still: scene.still, key: material.customProgramCacheKey(), lean: wave(decor, "leanAt"), crops: crops.map(shader => wave(shader, "windRoot.xz")),
					strength: crops.map(shader => shader.vertexShader.match(/ambWave . ([0-9.]+) . windLift/)?.[1] ?? null),
					shared: ["windTime", "ambGust", "ambGustDir"].filter(name => decor.uniforms[name] !== undefined && crops.every(shader => shader.uniforms[name] === decor.uniforms[name])),
					names: ["sway", "ambGust", "windTime"].filter(name => decor.vertexShader.includes(name)), given: material.defaultAttributeValues ?? null
				};
			};
			emit({ moving: seen(false), still: seen(true) });
		');

		[$moving, $still] = [$result['moving'] ?? [], $result['still'] ?? []];
		$wave = 'pow(max(0.0, sin(dot(PLACE, ambGustDir) * .045 - windTime * 1.1)), 4.0) * ambGust';

		$this->assertEquals([FALSE, TRUE], [$moving['still'] ?? NULL, $still['still'] ?? NULL], 'la scène lit le réglage du système');
		$this->assertEquals([[$wave, $wave], ['0.194', '0.194']], [$moving['crops'] ?? NULL, $moving['strength'] ?? NULL], 'la rafale des cultures garde son pas et sa force, pied et feuillage');
		$this->assertEquals($wave, $moving['lean'] ?? NULL, 'celle des arbres et des haies est la même');
		$this->assertEquals(['windTime', 'ambGust', 'ambGustDir'], $moving['shared'] ?? NULL, 'elles lisent la même heure, la même force et la même direction');

		$this->assertEquals([$wave, $wave], $still['crops'] ?? NULL, 'les cultures gardent leur rafale figée quand le système demande moins d\'animations');
		$this->assertEquals(['map-scene-decor', [], NULL], [$still['key'] ?? NULL, $still['names'] ?? NULL, $still['given'] ?? NULL], 'le décor, lui, se dessine sans le vent');

	}

	public function testABedOnScreenBreaksWithAllItsPlants(): void {

		$result = $this->run('
			const scene = mount(plan(300, 100));
			show(scene, "2026-08-15");
			const bed = scene.crops.geometry.beds[0];

			scene.detail.constructor.CEILING = Infinity;
			scene.detail.renew();
			look(scene, 5, 50, 30);
			rest(scene);
			const whole = scene.crops.parts(bed).length;

			scene.detail.constructor.CEILING = '.self::CEILING.';
			scene.detail.renew();
			look(scene, 5, 50, 6);
			rest(scene);

			emit({ whole, cut: scene.crops.parts(bed).length, copies: scene.detail.copies.size });
		');

		$this->assertTrue(($result['copies'] ?? 0) > 0, 'la structure passe le plafond');
		$this->assertTrue(($result['whole'] ?? 0) > 20, 'la planche porte '.($result['whole'] ?? 'aucun').' pieds');
		$this->assertEquals($result['whole'] ?? NULL, $result['cut'] ?? NULL, 'la planche rend chacun de ses pieds');

	}

	/**
	 * L'écart de couleur et le saut d'un jour permis au champ d'une espèce
	 */
	private static function tinted(string $slug): float {
		return ($slug === 'engrais-vert') ? self::TINTED_SOWN : self::TINTED;
	}

	private static function jump(string $slug): float {
		return ($slug === 'engrais-vert') ? self::JUMP_SOWN : self::JUMP;
	}

	/**
	 * Le relief basculé remonte la scène, et l'image y glissait : sans relief, une vue cadrée au-dessus de la frise laisse la cible de la caméra sous
	 * le sol, et la scène neuve la pose dessus. Avec lui, la cible est sur le sol, et la scène suivante la repose à plat.
	 */
	public function testTheReliefToggledKeepsTheMiddleOfTheView(): void {

		$result = $this->run('
			// La part du canevas que la frise laisse
			MapScene.prototype.usable = () => .6;

			const made = plan(24, 40);
			const hills = Object.assign(Object.create(MapSceneRelief.prototype), { heights: [4, 16], height: (x, n) => 10 + 3 * Math.sin(x / 9) + 3 * Math.cos(n / 9) });
			const [before, raised, flat] = [null, hills, null].map(relief => {
				const scene = mount(made);
				scene.geometry.relief = relief;
				scene.ambience.landIntro();
				// La pose du décor n\'est pas de ce scénario
				scene.decor.suspend = () => null;
				scene.decor.resume = () => {};
				return scene;
			});
			// Le zoom, et le point du sol au milieu de l\'image
			const seen = ({ camera, controls: { target }, geometry }) => {
				const sight = target.clone().sub(camera.position), at = camera.position.clone();
				for(let step = 1; step > 1e-7; step /= 2) {
					at.addScaledVector(sight, step);
					if(at.y < geometry.height(at.x, -at.z)) {
						at.addScaledVector(sight, -step);
					}
				}
				return [camera.zoom, at.x, at.z].map(value => Math.round(value * 100) / 100);
			};
			const toggled = (from, to) => {
				to.resumed = from.suspend();
				to.resume(THREE, made, to.geometry);
				return seen(to);
			};

			before.frameChosen(THREE);
			const { y } = before.controls.target;
			// L\'utilisateur la glisse de trois mètres
			before.controls.target.x += 3;
			before.camera.position.x += 3;

			const left = seen(before), under = hills.height(left[1], -left[2]);
			emit({ y, under, left, raised: toggled(before, raised), flat: toggled(raised, flat) });
		');

		$this->assertTrue(($result['y'] ?? 0) < -1, 'le scénario laisse la cible sous le sol');
		$this->assertTrue(($result['under'] ?? 0) > 1, 'et le relief monte à cet endroit');
		$this->assertEquals($result['left'] ?? NULL, $result['raised'] ?? FALSE, 'le relief allumé, le même point du sol reste au milieu, au même zoom');
		$this->assertEquals($result['left'] ?? NULL, $result['flat'] ?? FALSE, 'éteint, aussi');

	}

	/**
	 * Un plant sous abri frémit à peine et ne prend pas la rafale, le même à l'air les prend comme avant. L'abri est celui du jardin : la
	 * planche d'une serre, le jardin entier d'un tunnel, et celui dont le plan ne pose pas la bâche, un plus grand le couvrant déjà. Chaque
	 * forme d'un pied suit : un feuillage, un fruit qui bougerait sans son bois s'en détacherait. Une culture à l'air et la même sous abri
	 * tiennent dans un seul maillage.
	 */
	public function testCropsUnderCoverDoNotTakeTheGust(): void {

		$result = $this->run($this->getCovered().'
			const seen = made => {
				const scene = mount(made), moves = {}, tinted = {}, drawn = [], late = [];
				// L\'été qui pousse, la nouaison, la récolte, l\'automne
				for(const date of ["2026-06-10", "2026-07-28", "2026-08-15", "2026-10-26"]) {
					show(scene, date);
					drawn.push([...scene.crops.pools.values()].filter(({ mesh }) => mesh.count > 0).length);
					for(const [key, { mesh }] of scene.crops.pools) {
						const move = wind(mesh.material), shape = key.slice(key.indexOf("+") + 1 || key.length);
						if(mesh.count > 0 && mesh.geometry.attributes.instanceTint.version !== mesh.instanceMatrix.version) {
							late.push(date + " " + key);
						}
						for(let i = 0; i < mesh.count; i++) {
							const { root, force } = foot(mesh, i), reach = { bent: 0, aside: 0, pushed: 0 };
							for(let time = 0; time < 6; time += .03) {
								const { bent, aside, pushed } = move(root, force, time);
								reach.bent = Math.max(reach.bent, Math.abs(bent));
								reach.aside = Math.max(reach.aside, Math.abs(aside));
								reach.pushed = Math.max(reach.pushed, pushed);
							}
							((moves[place(key, root)] ??= {})[shape] ??= {})[[reach.pushed, reach.bent, reach.aside].map(value => value.toFixed(3)).join(" ")] = true;
							((tinted[place(key, root)] ??= {})[shape] ??= new Set()).add(move(root, force, 0).tinted.toFixed(3));
						}
					}
				}
				return { moves: Object.fromEntries(Object.entries(moves).map(([place, shapes]) => [place, Object.fromEntries(Object.entries(shapes).map(([shape, reach]) => [shape, Object.keys(reach)]))])), tinted: Object.fromEntries(Object.entries(tinted).map(([place, shapes]) => [place, Object.entries(shapes).map(([shape, forces]) => [shape, ...forces].join(" ")).sort()])), drawn, late };
			};

			const scene = mount(covered), [mesh, i] = [...scene.crops.pools].flatMap(([key, { mesh }]) => Array.from({ length: mesh.count }, (_, i) => [mesh, i, place(key, foot(mesh, i).root)])).find(([, , place]) => place === "air");
			const { bent, aside, pushed } = wind(mesh.material)({ x: 3, y: 0, z: -7 }, foot(mesh, i).force, 4);

			// La serre démolie, en octobre : les morceaux reprennent la teinte des pieds, qui dit aussi leur abri
			show(scene, "2026-10-26");
			const ruined = [6, 7, 8, 9, 10].flatMap(id => scene.crops.parts(scene.geometry.beds.find(bed => bed.id === id))).filter(({ tint }) => tint !== null).map(({ tint }) => tint.w.toFixed(3));

			emit({
				ruined: [...new Set(ruined)].sort(),
				bare: scene.geometry.plots.get(5).bare, same: [bent, aside, pushed].map(value => Number(value.toFixed(6))),
				...seen(covered), opened: seen({ ...covered, plots: covered.plots.map(plot => ({ ...plot, mode: "open-field" })) }).drawn
			});
		');

		$moves = $result['moves'] ?? [];
		$shapes = ['', 'cueilli', 'feuilles', 'fruits', 'fruits+seuls', 'nu'];

		foreach(['air' => ['0.194 0.107 0.064', 'à l\'air, prend la rafale et son balancement'], 'serre' => ['0.000 0.016 0.010', 'sous la serre, ne prend pas la rafale et frémit de 15 % de son balancement']] as $place => [$reach, $what]) {
			ksort($moves[$place]);
			$this->assertEquals($shapes, array_map(strval(...), array_keys($moves[$place] ?? [])), 'chaque forme d\'un pied est posée, '.$place);
			$this->assertEquals([[$reach]], array_values(array_unique($moves[$place] ?? [], SORT_REGULAR)), 'chacune, '.$what.' : '.json_encode($moves[$place] ?? NULL));
		}

		$this->assertEquals(['0.194 0.107 0.064'], $moves['jardin à l\'air'][''] ?? NULL, 'le jardin entier à l\'air prend la rafale');
		$this->assertEquals(['0.000 0.016 0.010'], $moves['jardin sous abri'][''] ?? NULL, 'le jardin entier sous abri ne la prend pas');
		$this->assertTrue($result['bare'] ?? NULL, 'le petit abri, dessous le grand, n\'a pas de bâche');
		$this->assertEquals(['0.000 0.016 0.010'], $moves['abri sans bâche'][''] ?? NULL, 'ses cultures ne prennent pas la rafale non plus');

		// En octobre le feuillage a pris tout son roux
		$tinted = [' 0.000', 'cueilli 0.000', 'feuilles 0.700', 'fruits 0.000', 'fruits+seuls 0.000', 'nu 0.000'];
		$this->assertEquals([$tinted, $tinted], [$result['tinted']['air'] ?? NULL, $result['tinted']['serre'] ?? NULL], 'un pied sous abri garde la teinte du même à l\'air');
		$this->assertEquals(['0.000', '0.700'], $result['ruined'] ?? NULL, 'les morceaux d\'une serre démolie aussi');

		$this->assertEquals([], $result['late'] ?? NULL, 'la part de vent part à la carte graphique avec la place des pieds, chaque jour');

		// Relevé sur le nuanceur d'avant l'abri, au même endroit et au même moment
		$this->assertEquals(self::OPEN_AIR, $result['same'] ?? NULL, 'à l\'air, un plant va où il allait');
		$this->assertTrue(min($result['drawn'] ?? [0]) > 0, 'des cultures se dessinent chaque jour');
		$this->assertEquals($result['opened'] ?? NULL, $result['drawn'] ?? FALSE, 'l\'abri n\'ajoute aucun maillage');

	}

	/**
	 * Au-dessus du plafond, l'écran dessine des copies allégées des seuls pieds qu'il voit, refaites quand la vue change : chacune garde la part de
	 * vent de son pied.
	 */
	public function testACropDrawnKeepsTheWindOfItsPlant(): void {

		$result = $this->run($this->getCovered().'
			const scene = mount(covered);
			show(scene, "2026-08-15");
			const spot = (key, { root }) => [key, root.x, root.y, root.z].join(" ");
			const feet = pools => pools.flatMap(([key, { mesh }]) => mesh.visible ? Array.from({ length: mesh.count }, (_, i) => [spot(key, foot(mesh, i)), wind(mesh.material)(foot(mesh, i).root, foot(mesh, i).force, 0).share]) : []);
			const shares = new Map(feet([...scene.crops.pools]));

			scene.detail.constructor.CEILING = 20000;
			scene.detail.renew();

			emit(Object.fromEntries(Object.entries({ serre: 38, air: 2, "les deux": 8.4 }).map(([view, x]) => {
				look(scene, x, 10, 150);
				rest(scene);
				const copied = feet([...scene.detail.copies].filter(([key]) => scene.crops.pools.has(key)));
				return [view, { feet: copied.length, posed: shares.size, sheltered: copied.filter(([, share]) => share === 0).length, wrong: copied.filter(([spot, share]) => share !== shares.get(spot)).length, light: Math.max(...scene.detail.levels.values()) }];
			})));
		');

		foreach(['serre', 'air', 'les deux'] as $view) {

			$read = $result[$view] ?? [];

			$this->assertTrue(($read['feet'] ?? 0) > 0 and $read['feet'] < $read['posed'], $view.' : une partie des pieds est à l\'écran : '.json_encode($read));
			$this->assertTrue(($read['light'] ?? 0) > 0, $view.' : sous une forme allégée');
			$this->assertEquals(0, $read['wrong'] ?? NULL, $view.' : chacun garde sa part de vent');

		}

		$this->assertTrue(($result['serre']['sheltered'] ?? 0) > ($result['air']['sheltered'] ?? 0), 'les vues ne montrent pas les mêmes pieds : '.json_encode($result));
		$this->assertTrue(($result['les deux']['sheltered'] ?? 0) > 0 and $result['les deux']['sheltered'] < $result['les deux']['feet'], 'la dernière montre les deux côtés de la bâche');

	}

	/**
	 * Un champ monté sans `calm`, comme celui du bourg, balance ses serres comme le reste, et la teinte de ses pieds ne dit rien de leur abri.
	 */
	public function testAFieldWithoutCalmSwaysAllItsCrops(): void {

		$result = $this->run($this->getCovered().'
			const flat = new THREE.MeshBasicMaterial(), lines = new THREE.LineBasicMaterial();
			const { plan: made, geometry } = ScenePlanGeometry.straighten(covered);
			const { crops } = new MapSceneField({
				socle, plan: made, geometry, parent: new THREE.Group(), gradientMap: null, wind: { value: 0 }, soil: flat, soilGreenhouse: flat,
				shelter: () => ({ film: flat, meshes: [], pieces: [], rectangle: null }), arches: lines, spacing: 1, diameterLabel: null, changed: () => {}, crew: false
			});
			crops.render("2026-10-26", null, null, false, null);

			const bent = {}, carried = new Set(), forces = new Set();
			for(const [key, { mesh }] of crops.pools) {
				const move = wind(mesh.material);
				Object.keys(mesh.geometry.attributes).filter(name => name.startsWith("instance")).forEach(name => carried.add(name));
				for(let i = 0; i < mesh.count; i++) {
					const { root, force } = foot(mesh, i);
					forces.add(force);
					(bent[place(key, root)] ??= new Set()).add(Math.max(...Array.from({ length: 200 }, (_, k) => Math.abs(move(root, force, k * .03).bent))).toFixed(3));
				}
			}
			emit({ bent: Object.fromEntries(Object.entries(bent).map(([place, reach]) => [place, [...reach]])), carried: [...carried].sort(), strongest: Math.max(...forces) });
		');

		$this->assertEquals([['0.107'], ['0.107']], [$result['bent']['air'] ?? NULL, $result['bent']['serre'] ?? NULL], 'une serre et un champ à l\'air se balancent autant');
		$this->assertEquals(['instanceLeaf', 'instanceTint'], $result['carried'] ?? NULL, 'un pied n\'y porte que sa teinte et son feuillage');
		$this->assertTrue(($result['strongest'] ?? 0) > 0 and $result['strongest'] <= 1, 'dont la force reste celle du roux d\'octobre : '.json_encode($result['strongest'] ?? NULL));

	}

	// Un fragment de scénario : `carried()` dit les cultures dont une caisse ou une brouette porte la couleur
	private function getCarried(): string {

		return '
			// Une couleur se reconnait sous l\'ombre d\'un triangle à ses proportions
			const hue = (r, g, b) => [r, g, b].map(value => value / (r + g + b));
			const crops = Object.fromEntries(Object.entries({ tomate: "#d8262b", carotte: "#e78404", poireau: "#006633" }).map(([name, hex]) => [name, hue(...new THREE.Color(hex).toArray())]));
			const carried = ({ geometry: { attributes: { color } } }) => Object.keys(crops).filter(name => Array.from({ length: color.count }, (_, i) => hue(color.getX(i), color.getY(i), color.getZ(i))).some(one => one.every((value, k) => Math.abs(value - crops[name][k]) < .005)));
		';

	}

	/**
	 * Un fragment de scénario : `covered`, un plan qui porte les mêmes séries sur des planches à l'air puis sous une serre, un jardin entier à
	 * l'air, un autre sous un tunnel, et dans celui-ci un abri plus petit, que le plan laisse sans bâche ; `place(key, root)`, où est un pied ;
	 * `foot(mesh, i)`, son pied au sol et la force de sa teinte, qui dit aussi son abri ; et `wind(material)`, ce que le nuanceur en tire à un
	 * instant : `share` sa part de vent, `tinted` ce que sa couleur prend de sa teinte, puis ce dont son sommet s'écarte, en part de sa hauteur,
	 * `bent` et `aside` le balancement le long de ses deux axes, `pushed` la rafale à pleine force. Ce sont les lignes du nuanceur, dont les
	 * noms et les opérations se lisent comme du JavaScript une fois leurs types ôtés.
	 */
	private function getCovered(): string {

		return '
			const species = ["tomate", "pomme", "courgette", "rhubarbe", "carotte"], gardens = { oignon: "jardin à l\'air", laitue: "jardin sous abri", poireau: "abri sans bâche" };
			const covered = (() => {
				const made = plan(species.length * 2, 20, [...species, ...Object.keys(gardens)]), [lng0, lat0] = made.center;
				const box = (west, south, east, north) => [[west, south], [east, south], [east, north], [west, north], [west, south]].map(([x, n]) => [lng0 + x / (111320 * Math.cos(lat0 * Math.PI / 180)), lat0 + n / 110540]);
				const plot = (id, mode, bounds) => ({ ...made.plots[0], id, zoneFill: false, mode, area: (bounds[2] - bounds[0]) * (bounds[3] - bounds[1]), coordinates: box(...bounds) });
				const side = ({ id }) => (id > species.length) ? 2 : 1;
				return {
					...made,
					zones: [{ ...made.zones[0], coordinates: box(-5, -5, 60, 30) }],
					plots: [plot(1, "open-field", [-.2, -.2, 8.3, 20.2]), plot(2, "greenhouse", [8.4, -.2, 16.9, 20.2]), plot(3, "open-field", [20, 0, 28, 20]), plot(4, "greenhouse", [32, 0, 40, 20]), plot(5, "greenhouse", [34, 4, 38, 12])],
					beds: [...made.beds.map(bed => ({ ...bed, plot: side(bed) })), ...[3, 4, 5].map(id => ({ ...made.beds[0], id: 100 + id, plot: id, plotFill: true, length: null, width: null }))],
					bedsDrawn: made.bedsDrawn.map(drawn => ({ ...drawn, plot: side({ id: drawn.bed }) })),
					places: [...made.places.map((place, index) => ({ ...place, series: index % species.length + 1 })), ...[3, 4, 5].map((id, index) => ({ id: 100 + id, bed: 100 + id, series: species.length + index + 1, length: null, area: null }))]
				};
			})();

			const place = (key, { x }) => gardens[key.split("+")[0]] ?? ((x > 8.35) ? "serre" : "air");
			const foot = (mesh, i) => {
				const { array } = mesh.instanceMatrix;
				return { root: { x: array[i * 16 + 12], y: array[i * 16 + 13], z: array[i * 16 + 14] }, force: mesh.geometry.attributes.instanceTint.getW(i) };
			};
			const wind = material => {
				const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
				material.onBeforeCompile(shader);
				const [tint, sway, gust = ""] = [/(?:float windShare[^;]*;\s*)?vColor\.rgb = mix\(vColor\.rgb, instanceTint[^;]*;/, /float windPhase[^]*?transformed\.z [^;]*;/, /float ambWave[^]*?(?=#include <project_vertex>)/].map(part => shader.vertexShader.match(part)?.[0]);
				const lines = (tint + sway + gust).replace(/vec3 ambLocal[^;]*;/, "").replace(/float (?=wind|amb)/g, "const ")
					.replace("const windShare =", "const windShare = seen.share =").replace(/vColor\.rgb = mix\(vColor\.rgb, instanceTint\.rgb, ([^;]*)\);/, "seen.tinted = $1;").replaceAll("instanceTint.a", "force")
					.replace("transformed.x +=", "seen.bent =").replace("transformed.z +=", "seen.aside =").replace("transformed += ambLocal *", "seen.pushed =").replace("dot(windRoot.xz, ambGustDir)", "along");
				const compute = new Function("seen", "windRoot", "along", "force", "windTime", "ambGust", "position", "sway", "{ max, sin, cos, pow }", lines + "return seen;");
				const { x, y } = shader.uniforms.ambGustDir?.value ?? { x: 0, y: 0 };
				return (root, force, time) => compute({ share: null, pushed: 0 }, root, root.x * x + root.z * y, force, time, 1, { y: 1 }, 1, Math);
			};
		';

	}

	/**
	 * Monte les fichiers de la scène comme la page les charge et joue un scénario, qui dispose de :
	 * - `plan(beds, length)`, `mount(plan, elements, dataset)` et `show(scene, date)`, le plan, la scène, avec les éléments de sa page que le scénario tient
	 *   et les attributs de cette page, celle du visiteur par défaut, et le jour montré ; `greenManure()`, le plan d'un champ
	 *   d'engrais vert semé le 14 septembre, en six planches de 60 m sur 1,5 m ;
	 * - `look(scene, x, n, zoom, turn)`, la caméra au-dessus d'un point, `zoom` en pixels par mètre, `frame(scene)` une image de la boucle et
	 *   `rest(scene)` la vue laissée immobile ;
	 * - `last.triangles`, ce que la dernière image dessinait, et `print(scene)` son empreinte ;
	 * - `posed(scene)` et `copied(scene)`, les pieds et les fruits que le jour pose et ceux qui se dessinent, `full(scene)` leur poids plein ;
	 * - `field(scene, [x, n], level, slug)`, la couleur des huit mètres de champ autour d'un point, les pieds de l'espèce `slug` et les fruits à
	 *   leur cran `level` ou à leur dernier, les espèces voisines pleines, et la part qu'y tiennent les fruits ;
	 * - `imported(family, count)`, l'index et le fichier d'un modèle importé de `count` triangles.
	 */
	private function run(string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const { createHash } = await import("node:crypto");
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

				// La page répond à tout sans rien faire, à la taille d\'une fenêtre d\'ordinateur, et garde ce que la scène écoute
				const listeners = [];
				const sizes = {
					clientWidth: 1469, clientHeight: 820, offsetWidth: 1469, offsetHeight: 820,
					getBoundingClientRect: () => ({ left: 0, top: 0, right: 1469, bottom: 820, width: 1469, height: 820 }),
					addEventListener: (type, listener) => listeners.push({ type, listener })
				};
				const any = () => new Proxy(function() {}, {
					get: (target, key) => (key in sizes) ? sizes[key] : (key === Symbol.toPrimitive) ? () => 0 : (key === Symbol.iterator) ? function* () {} : (key === "then") ? undefined : (key in target) ? target[key] : (target[key] = any()),
					set: (target, key, value) => { target[key] = value; return true; },
					apply: () => any(),
					construct: () => any()
				});

				const triangles = geometry => (geometry.index ? geometry.index.count : geometry.attributes.position?.count ?? 0) / 3;
				const last = { triangles: 0 };

				const WebGLRenderer = class {
					domElement = any();
					shadowMap = {};
					capabilities = any();
					info = { render: {} };
					setAnimationLoop(loop) { this.loop = loop; }
					render(scene) {
						last.triangles = 0;
						scene.traverseVisible(object => {
							if(object.isMesh === true) {
								// L\'envers puis l\'endroit de ce qui est transparent et se voit des deux côtés, comme le vrai
								const { transparent, side, forceSinglePass } = object.material, passes = (transparent && side === THREE.DoubleSide && forceSinglePass === false) ? 2 : 1;
								last.triangles += triangles(object.geometry) * (object.isInstancedMesh ? object.count : object.geometry.instanceCount ?? 1) * passes;
							}
						});
						last.triangles = Math.round(last.triangles);
					}
					getSize(target) { return target.set(1469, 820); }
					getPixelRatio() { return 1; }
					getContext() { return { drawingBufferWidth: 1, drawingBufferHeight: 1, readPixels: () => {} }; }
					setSize() {}
					setPixelRatio() {}
					compile() {}
					dispose() {}
					forceContextLoss() {}
				};
				const MapControls = class {
					constructor(object) { this.object = object; this.target = new THREE.Vector3(); }
					update() { return false; }
					addEventListener() {}
					dispose() {}
				};
				const CSS2DRenderer = class {
					domElement = any();
					// Comme celui de three, qui rend une taille indéfinie tant qu\'il n\'en a pas reçu
					size = {};
					setSize(width, height) { this.size = { width, height }; }
					getSize() { return this.size; }
					render() {}
				};
				const CSS2DObject = class extends THREE.Object3D {
					constructor(element) { super(); this.element = element; this.center = new THREE.Vector2(); }
				};

				const media = () => ({ matches: false, addEventListener: () => {} });
				const page = { window: { devicePixelRatio: 1, addEventListener: () => {}, removeEventListener: () => {}, matchMedia: media }, document: any(), matchMedia: media, requestAnimationFrame: () => 0, cancelAnimationFrame: () => {}, getComputedStyle: () => ({ getPropertyValue: () => "#ffffff" }), ResizeObserver: any(), IntersectionObserver: any(), MutationObserver: any(), localStorage: { getItem: () => null, setItem: () => {} }, SceneScroll: any(), SceneSwap: any(), SceneSpeed: any(), SceneDropdown: any(), location: { search: "" } };

				// Dans le contexte de node et non dans un contexte à part, où chaque lecture de Math coute cent fois plus
				for(const [name, value] of Object.entries(page)) {
					Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
				}

				const files = ["framework/util/static/js/number.js", "base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", ...["scene", "sceneLayer", "sceneMore", "sceneRecord", "sceneDecor", "sceneDecorDefault", "sceneFauna", "sceneGait", "sceneLimits", "sceneHedgehog", "sceneBreak", "sceneLandscape"].map(name => "production/map/static/js/" + name + ".js")];
				const { MapScene, SceneLoader } = vm.runInThisContext(files.map(file => read(file).toString("utf8")).join("\n") + "\n;({ MapScene, SceneLoader })");

				const bin = read("base/scene/static/model/models.bin");
				const baked = { index: json("base/scene/static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const catalog = { species: json("base/scene/model/species.json"), alias: json("base/scene/model/alias.json") };
				const addons = { mergeGeometries: utils.mergeGeometries, mergeVertices: utils.mergeVertices, toCreasedNormals: utils.toCreasedNormals, CSS2DObject, CSS2DRenderer, MapControls };

				// Les noms que la page demande, lus dans la page elle-même
				const names = [...read("production/map/static/js/scene.js").toString("utf8").match(/loadCrop\(target, \[([^\]]*)\]/)[1].matchAll(/\'([\w.]+)\'/g)].map(([, name]) => name);
				const socle = SceneLoader.create({ three: { THREE: { ...THREE, WebGLRenderer }, addons, sceneBuildModel }, modules, baked, catalog }, names);

				const months = Array.from({ length: 12 }, (_, month) => "2026-" + String(month + 1).padStart(2, "0"));
				const texts = new Proxy(new String("{week}"), { get: (target, key) => (key in target) ? ((typeof target[key] === "function") ? target[key].bind(target) : target[key]) : texts });

				// Des planches de 1,2 m tous les 1,7 m, par rangées de cent, une série par planche ; une planche sur trois porte un engrais vert
				const mixed = ["engrais-vert", "tomate", "carotte", "engrais-vert", "courge", "poireau", "engrais-vert", "pomme", "pomme-de-terre"];
				const plan = (count, length, species = mixed) => {
					const [lng0, lat0] = [3.1, 45.6];
					const at = (x, n) => [lng0 + x / (111320 * Math.cos(lat0 * Math.PI / 180)), lat0 + n / 110540];
					const rows = Array.from({ length: count }, (_, index) => index);
					const corner = index => [(index % 100) * 1.7, Math.floor(index / 100) * (length + 5)];
					const width = Math.min(count, 100) * 1.7, height = Math.ceil(count / 100) * (length + 5);
					return {
						version: 2, structure: 900001, name: "Structure", season: 2026, center: [lng0, lat0], relief: null,
						zones: [{ id: 1, name: "Parcelle", area: width * height, coordinates: [at(-1, -1), at(width + 1, -1), at(width + 1, height + 1), at(-1, height + 1), at(-1, -1)] }],
						plots: [{ id: 1, name: null, zone: 1, zoneFill: true, mode: "open-field", decorGreenhouse: "straight", length: null, width: null, area: width * height, coordinates: null }],
						beds: rows.map(index => ({ id: index + 1, name: String(index + 1), plot: 1, zoneFill: false, plotFill: false, length, width: 120, alleyWidth: 50 })),
						bedsDrawn: rows.map(index => { const [x, n] = corner(index); return { bed: index + 1, plot: 1, season: 2026, corner: at(x, n + length), angle: Math.PI / 2 }; }),
						layers: [], decor: [], buildings: [], objects: [], decorAdopted: true, decorReach: null, terrain: { grass: "tender", soil: "loam" },
						places: rows.map(index => ({ id: index + 1, bed: index + 1, series: index % species.length + 1, length })),
						series: species.map((fqn, index) => ({ id: index + 1, name: fqn, season: 2026, cycle: (fqn === "pomme") ? "perennial" : "annual", status: "open", start: (fqn === "pomme") ? "2022-01-15" : "2026-04-15", stop: (fqn === "pomme") ? "2032-12-31" : "2026-11-20", cultivations: [{ id: index + 1, fqn, plant: fqn, color: "#6a9f3c", varieties: [], startAction: "planting", harvested: null, unit: "kg", harvestWeeks: [], harvestWeeksExpected: ["2026-W32", "2026-W40", "2026-W46"], harvestDone: false }] })),
						actions: [], columns: { tasks: ["id", "series", "cultivation", "action", "plannedWeek", "doneWeek", "doneDate", "done", "harvest", "harvestUnit"], harvests: ["date", "series", "cultivation", "quantity", "unit"], crew: ["date", "members"] },
						tasks: [], harvests: [], crew: [], team: []
					};
				};

				const greenManure = () => {
					const made = plan(6, 60, Array(6).fill("engrais-vert"));
					return {
						...made,
						beds: made.beds.map(bed => ({ ...bed, width: 150, alleyWidth: 20 })),
						series: made.series.map(series => ({ ...series, start: "2026-09-14", stop: "2026-10-04", cultivations: series.cultivations.map(cultivation => ({ ...cultivation, startAction: "sowing", harvestWeeksExpected: null })) }))
					};
				};

				const mount = (plan, elements = {}, dataset = { public: "true" }) => {
					const container = any(), { qs } = container;
					container.qs = (selector, act) => (selector in elements) ? (act?.(elements[selector]), elements[selector]) : qs(selector, act);
					container.dataset = { distance: "{value} m", distanceFar: "{value} km", ...dataset };
					const scene = new MapScene(container);
					scene.texts = texts;
					scene.date = () => "2026-08-15";
					scene.draw(socle, plan, any(), null);
					scene.plan = plan;
					return scene;
				};

				let clock = 1000;
				// Les images qui attendent la coupe entre deux lieux ne montrent rien : la première qui se dessine est la suivante
				const frame = scene => { do { scene.renderer.loop(clock += 16); } while(scene.break?.shown === false); };
				const rest = scene => {
					frame(scene);
					clock += 1000;
					frame(scene);
				};

				// Le jour se montre comme show() le montre, la frise en moins
				const show = (scene, date) => {
					scene.date = () => date;
					scene.show(scene.plan);
				};

				const look = (scene, x, n, zoom, turn = 0) => {
					const { camera, controls } = scene;
					scene.ambience.fly = () => {};
					controls.target.set(x, 0, -n);
					camera.position.set(x + 170 * Math.cos(turn), 173, -n + 170 * Math.sin(turn));
					camera.zoom = zoom * 2 * MapScene.FRUSTUM / 820;
					camera.lookAt(controls.target);
					camera.updateProjectionMatrix();
					camera.updateMatrixWorld();
				};

				const print = scene => {
					const hash = createHash("md5");
					const bytes = (attribute, count) => Buffer.from(attribute.array.buffer, attribute.array.byteOffset, count * attribute.itemSize * attribute.array.BYTES_PER_ELEMENT);
					scene.crops.parent.traverseVisible(object => {
						const count = object.isInstancedMesh ? object.count : 1;
						if(object.isMesh !== true || count === 0) {
							return;
						}
						hash.update([count, object.castShadow, object.receiveShadow, object.material.side].join(" "));
						for(const [name, attribute] of Object.entries(object.geometry.attributes)) {
							hash.update(name).update(bytes(attribute, attribute.isInstancedBufferAttribute ? count : attribute.count));
						}
						hash.update(object.isInstancedMesh ? bytes(object.instanceMatrix, count) : object.matrixWorld.elements.join(" "));
						if(object.instanceColor) {
							hash.update(bytes(object.instanceColor, count));
						}
					});
					return hash.digest("hex");
				};

				// Un pied se reconnait à sa place, à sa taille et à sa teinte, qu\'un fruit porte dans la couleur de son instance
				const plants = rows => rows.flatMap(([name, mesh]) => {
					const { instanceTint, instanceLeaf } = name.startsWith("fruit:") ? {} : mesh.geometry.attributes;
					const marks = [[mesh.instanceMatrix, 0], [mesh.instanceMatrix, 5], [mesh.instanceColor, 0], [instanceTint, 0], [instanceTint, 3], [instanceLeaf, 0]].filter(([attribute]) => attribute).map(([{ array, itemSize }, at]) => ({ array, itemSize, at }));
					const { array } = mesh.instanceMatrix;
					return Array.from({ length: mesh.count }, (_, i) => {
						const x = array[i * 16 + 12], y = array[i * 16 + 13], z = array[i * 16 + 14];
						return { key: marks.reduce((key, { array, itemSize, at }) => key + " " + array[i * itemSize + at], name + " " + x + " " + y + " " + z), fruit: name.startsWith("fruit:"), turned: instanceTint !== undefined && instanceTint.array[i * 4 + 3] > 0, x, y, z };
					});
				});
				const sources = scene => [...[...scene.crops.pools].map(([name, { mesh }]) => [name, mesh]), ...[...scene.crops.fruitPools].map(([name, { mesh }]) => ["fruit:" + name, mesh])];
				const posed = scene => plants(sources(scene));
				const copied = scene => plants([...scene.detail.copies].filter(([, { mesh }]) => mesh.visible).map(([name, { mesh }]) => [name, mesh]));
				// La caméra d\'ouverture regarde le champ de biais : le point le plus proche de l\'œil y donne sa couleur, la terre partout ailleurs
				const SIDE = 200, WINDOW = 8;
				const field = (scene, [x, n], level, slug) => {
					const eye = new THREE.Vector3(170, 173, 170).normalize();
					const right = new THREE.Vector3(0, 1, 0).cross(eye).normalize(), up = new THREE.Vector3().crossVectors(eye, right);
					const near = new Float32Array(SIDE * SIDE).fill(-Infinity), seen = new Float32Array(SIDE * SIDE * 3).fill(.08), fruit = new Uint8Array(SIDE * SIDE);
					const at = new THREE.Vector3(), matrix = new THREE.Matrix4(), tint = new THREE.Color();
					for(const source of scene.detail.sources) {
						const own = (source.shape !== null || source.key === slug || source.key.startsWith(slug + "+"));
						let last = 0;
						while(own && last < level && scene.detail.rung(source, last + 1) !== null) {
							last++;
						}
						const shape = scene.detail.shape(source, last), flat = shape.index ? shape.toNonIndexed() : shape;
						const { position, color } = flat.attributes;
						for(let i = 0; i < source.mesh.count; i++) {
							source.mesh.getMatrixAt(i, matrix);
							if(Math.hypot(matrix.elements[12] - x, matrix.elements[14] + n) > WINDOW) {
								continue;
							}
							source.mesh.instanceColor ? source.mesh.getColorAt(i, tint) : tint.set(1, 1, 1);
							for(let j = 0; j < position.count; j += 3) {
								const [a, b, c] = [j, j + 1, j + 2].map(k => {
									at.fromBufferAttribute(position, k).applyMatrix4(matrix);
									at.x -= x;
									at.z += n;
									return [(at.dot(right) / WINDOW + .5) * SIDE, (at.dot(up) / WINDOW + .5) * SIDE, at.dot(eye)];
								});
								const whole = (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]);
								if(whole === 0) {
									continue;
								}
								for(let v = Math.max(0, Math.floor(Math.min(a[1], b[1], c[1]))); v < Math.min(SIDE, Math.max(a[1], b[1], c[1])); v++) {
									for(let u = Math.max(0, Math.floor(Math.min(a[0], b[0], c[0]))); u < Math.min(SIDE, Math.max(a[0], b[0], c[0])); u++) {
										const s = ((b[0] - u - .5) * (c[1] - v - .5) - (b[1] - v - .5) * (c[0] - u - .5)) / whole;
										const t = ((c[0] - u - .5) * (a[1] - v - .5) - (c[1] - v - .5) * (a[0] - u - .5)) / whole;
										const depth = s * a[2] + t * b[2] + (1 - s - t) * c[2], cell = v * SIDE + u;
										if(s >= 0 && t >= 0 && s + t <= 1 && depth > near[cell]) {
											near[cell] = depth;
											fruit[cell] = (source.shape === null) ? 0 : 1;
											seen.set([color.getX(j) * tint.r, color.getY(j) * tint.g, color.getZ(j) * tint.b], cell * 3);
										}
									}
								}
							}
						}
					}
					// La moyenne des points tels que l\'écran les affiche, en CIE Lab, où deux couleurs à moins de 3 l\'une de l\'autre se confondent presque
					const shown = value => (value <= .0031308) ? value * 12.92 : 1.055 * value ** (1 / 2.4) - .055, light = value => (value <= .04045) ? value / 12.92 : ((value + .055) / 1.055) ** 2.4;
					const [r, g, b] = [0, 1, 2].map(k => light(seen.reduce((sum, value, i) => (i % 3 === k) ? sum + shown(value) : sum, 0) / (SIDE * SIDE)));
					const [X, Y, Z] = [(.4124 * r + .3576 * g + .1805 * b) / .9505, .2126 * r + .7152 * g + .0722 * b, (.0193 * r + .1192 * g + .9505 * b) / 1.089].map(value => (value > .008856) ? Math.cbrt(value) : 7.787 * value + 16 / 116);
					return {
						colour: [116 * Y - 16, 500 * (X - Y), 200 * (Y - Z)],
						fruits: fruit.reduce((sum, value) => sum + value, 0) / (SIDE * SIDE)
					};
				};

				// Un modèle comme la conversion d\'un envoi le rend : des triangles d\'un mètre au plus, d\'une couleur, dans un seul fichier
				const imported = (family, count) => {
					const buffer = new ArrayBuffer(count * 3 * 9);
					new Int16Array(buffer, 0, count * 9).forEach((_, i, positions) => { positions[i] = i * 7919 % 60000 - 30000; });
					return { buffer, index: { vertices: count * 3, models: { [family]: { d: 1, h: 1, aligned: false, offset: 0, box: [[-.5, 0, -.5], [.5, 1, .5]], parts: [{ offset: 0, count: count * 3, color: "808080", sway: 0 }] } } } };
				};

				const full = scene => sources(scene).reduce((sum, [, mesh]) => sum + triangles(mesh.geometry) * mesh.count, 0);

				'.$scenario.'
				process.exit();
			})();
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve le plafond de triangles du plan 3D');

	}

}
?>

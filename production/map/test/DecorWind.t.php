<?php
namespace map;

/**
 * Le vent dans le décor du plan (`MapSceneAmbience.lean()` dans `static/js/scene.js`, `MapSceneDecor.sway()` dans
 * `static/js/sceneDecor.js`) : les arbres, les haies et les buissons penchent dans la rafale, et rien d'autre. Un tronc tient droit
 * jusqu'aux premières feuilles, un arbre penche de moins en moins quand ses feuilles tombent, un sapin autant toute l'année, une clôture
 * ne suit pas la haie qui la double, un modèle importé et une ruine restent en place, et le relief ne change rien au penchant.
 *
 * Dans le paysage (`MapSceneLandscape.models()` dans `static/js/sceneLandscape.js`), les arbres, les haies et les bois penchent de même,
 * chacun quand la rafale passe sur lui : une même forme y sert à des centaines de pieds, posés chacun par sa matrice.
 *
 * Que ce soit la rafale des cultures, et que rien ne penche quand le système demande moins d'animations, se lit sur la scène montée :
 * `SceneDetailTest::testTreesLeanWithTheGustOfTheCrops()`.
 *
 * Éprouvé sous node : le décor est bâti par le produit, et le penchant se calcule par les lignes mêmes de son nuanceur. Aucune image
 * n'est rendue, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=DecorWind
 */
class DecorWindTest extends \Test {

	/**
	 * Chaque sorte d'élément du catalogue, bâtie : une plante oubliée resterait raide au milieu des autres, et une serre, un rocher ou
	 * un cours d'eau qui prendrait le vent se tordrait.
	 */
	public function testOnlyTreesAndHedgesLean(): void {

		$result = $this->run('
			const built = Object.entries(MapSceneDecor.KITS).map(([kit, def]) => {
				const model = (kit === "cloture") ? "sheep" : null;
				const [e] = draw([row(1, kit, { ...(def.traced ? { trace: [[-20, 0], [20, 0]] } : {}), ...(def.enclosure ? { zone: 1, gate: .1 } : {}), ...(def.building ? { building: 5 } : {}), ...(def.object ? { object: 6 } : {}), ...(def.widths ? { width: 2 } : {}), ...(def.pipe ? { diameter: 32, laying: "ground" } : {}), ...(def.layer ? { layer: 12 } : {}), model })]).elements;
				const { position, sway } = shape(e).attributes;
				return [kit, position.count, sway === undefined ? null : Math.max(...sway.array.map(Math.abs))];
			});
			emit({
				kits: Object.keys(MapSceneDecor.KITS).length,
				built: built.filter(([, count]) => count > 0).length,
				unmarked: built.filter(([, , most]) => most === null).map(([kit]) => kit),
				leaning: built.filter(([, , most]) => most > .05).map(([kit]) => kit).sort(),
				still: built.filter(([, , most]) => most === 0).length
			});
		');

		$leaning = ['alignement', 'arbre', 'bosquet', 'bouleau', 'buissons', 'chene', 'enclos', 'fruitier', 'haie', 'massif', 'saule', 'verger'];

		$this->assertTrue($result['kits'] >= 50, 'le catalogue est lu : '.$result['kits'].' sortes d\'éléments');
		$this->assertEquals($result['kits'], $result['built'], 'chaque sorte d\'élément est bâtie');
		$this->assertEquals([], $result['unmarked'], 'chaque géométrie du décor dit ce que le vent en fait');
		$this->assertEquals($leaning, $result['leaning'], 'les arbres, les buissons et les haies penchent, une haie d\'enclos comprise');
		$this->assertEquals($result['kits'] - count($leaning), $result['still'], 'tout le reste ne bouge pas du tout');

	}

	/**
	 * Un enclos planté est une seule géométrie, clôture, portail et haie : la clôture et son portail tiennent droits pendant que la haie
	 * penche.
	 */
	public function testTheFenceOfAPlantedEnclosureStands(): void {

		$result = $this->run('
			const enclosure = hedge => shape(draw([row(1, "enclos", { model: "sheep", zone: 1, gate: .1, hedge })]).elements[0]).attributes;
			const key = ({ position, color }, i) => [position, color].flatMap(({ array }) => [0, 1, 2].map(k => array[i * 3 + k].toFixed(3))).join(" ");
			const bare = enclosure(false), planted = enclosure(true);
			const fence = new Set(Array.from({ length: bare.position.count }, (_, i) => key(bare, i)));
			const vertices = Array.from({ length: planted.position.count }, (_, i) => ({ fence: fence.has(key(planted, i)), leans: planted.sway.getX(i) !== 0 }));
			const count = (fence, leans) => vertices.filter(v => v.fence === fence && v.leans === leans).length;
			emit({ bare: bare.position.count, fence: count(true, false), bent: count(true, true), hedge: count(false, true) });
		');

		$this->assertTrue($result['bare'] > 100 and $result['fence'] + $result['bent'] >= $result['bare'], 'la clôture et son portail se retrouvent dans l\'enclos planté : '.json_encode($result));
		$this->assertTrue($result['hedge'] > 100, 'la haie penche : '.$result['hedge'].' sommets');
		$this->assertEquals(0, $result['bent'], 'aucun sommet de la clôture ni du portail ne penche avec elle');

	}

	/**
	 * Un tronc qui partirait avec sa cime sortirait de son pied, et une branche qui ne suivrait pas ses feuilles s'en détacherait.
	 */
	public function testATrunkStandsAndItsBranchesFollowTheirLeaves(): void {

		$result = $this->run('
			const read = kit => draw(Array.from({ length: 12 }, (_, i) => row(i + 1, kit, { seed: i * 7 + 1 }))).elements.flatMap(e => e.feet.map(({ first, last }) => {
				const { position, color, sway } = shape(e).attributes;
				const vertices = Array.from({ length: last - first }, (_, k) => first + k).map(i => ({ y: position.getY(i), leaf: color.getY(i) > color.getX(i) * 1.3, sway: Math.abs(sway.getX(i)) }));
				const leaves = vertices.filter(v => v.leaf), crown = Math.min(...leaves.map(v => v.y));
				// Chaque sommet de bois pris dans le feuillage, et la feuille à sa hauteur, à trois centimètres près
				const pairs = vertices.filter(v => v.leaf === false && v.y > crown).map(wood => [wood, leaves.reduce((near, leaf) => Math.abs(leaf.y - wood.y) < Math.abs(near.y - wood.y) ? leaf : near)]).filter(([wood, leaf]) => Math.abs(leaf.y - wood.y) < .03);
				return {
					crown, below: vertices.filter(v => v.y < crown).length, trunk: Math.max(0, ...vertices.filter(v => v.y <= crown).map(v => v.sway)),
					top: Math.max(...leaves.map(v => v.sway)), wood: Math.max(0, ...pairs.map(([wood]) => wood.sway)), torn: Math.max(0, ...pairs.map(([wood, leaf]) => Math.abs(wood.sway - leaf.sway)))
				};
			}));
			const trees = ["arbre", "fruitier", "chene", "saule", "bouleau"].flatMap(read);
			emit({
				trees: trees.length, bare: trees.filter(tree => tree.crown < .2 || tree.below === 0).length, trunk: Math.max(...trees.map(tree => tree.trunk)),
				top: Math.min(...trees.map(tree => tree.top)), wood: trees.filter(tree => tree.wood > .01).length, torn: Math.max(...trees.map(tree => tree.torn))
			});
		');

		$this->assertEquals([60, 0], [$result['trees'], $result['bare']], 'soixante arbres, tous avec un tronc sous leurs feuilles');
		$this->assertTrue($result['top'] > .1, 'chaque cime penche : '.$result['top'].' m pour celle qui penche le moins');
		$this->assertEquals(0, $result['trunk'], 'aucun tronc ne bouge sous ses premières feuilles');
		$this->assertTrue($result['wood'] > 20, 'les branches prises dans le feuillage penchent aussi : '.$result['wood'].' arbres');
		$this->assertTrue($result['torn'] < .02, 'à la même hauteur, le bois et la feuille penchent d\'autant : '.$result['torn'].' m d\'écart au plus');

	}

	/**
	 * Au plus fort de la même rafale, un arbre nu n'offre que ses branches, un sapin garde ses aiguilles. Dans une rafale, la cime part
	 * du côté où va le vent.
	 */
	public function testABareTreeLeansLess(): void {

		$result = $this->run('
			// Un arbre du catalogue se tire entre plusieurs essences : la première graine qui donne un sapin
			const seed = Array.from({ length: 50 }, (_, seed) => seed).find(seed => MapSceneDecor.KITS.arbre.plants(MapSceneCrops.random(seed))[0].slug === "arbre.sapin");
			const decor = draw([row(1, "chene", {}), row(2, "arbre", { seed })]);
			// Le penchant du sommet qui penche le plus, tel que le nuanceur le lit
			const [oak, fir] = decor.elements.map(e => shape(e).attributes.sway.array.reduce((most, value) => Math.abs(value) > Math.abs(most) ? value : most));
			const lean = wind(decor), at = { x: 0, y: 0 }, peak = Math.PI * 1.5 / 1.1;
			const day = date => { decor.season(date, [1, .9, .8]); decor.glide(0); return { oak: lean({ sway: oak, at, time: peak }), fir: lean({ sway: fir, at, time: peak }) }; };
			emit({ oak, fir, summer: day("2026-07-15"), winter: day("2026-01-15"), calm: lean({ sway: fir, at, time: Math.PI / 2 / 1.1 }), big: lean({ sway: fir, at, time: peak, size: 2 }) });
		');

		$this->assertTrue(abs($result['oak']) > .3 and abs($result['fir']) > .3, 'le décor porte un chêne et un sapin : '.$result['oak'].' et '.$result['fir']);

		$length = fn(array $lean): float => hypot($lean['x'], $lean['z']);

		$this->assertTrue($length($result['summer']['oak']) > .25, 'en juillet, la cime du chêne penche de '.$length($result['summer']['oak']).' m');
		$this->assertTrue($length($result['winter']['oak']) < $length($result['summer']['oak']) * .5, 'nu en janvier, elle penche moins de moitié : '.$length($result['winter']['oak']).' m');
		$this->assertTrue($length($result['winter']['oak']) > $length($result['summer']['oak']) * .2, 'ses branches bougent encore');
		$this->assertEquals($result['summer']['fir'], $result['winter']['fir'], 'un sapin penche en janvier comme en juillet');

		$this->assertTrue($result['summer']['fir']['x'] > 0 and $result['summer']['fir']['y'] === 0 and abs($result['summer']['fir']['z'] / $result['summer']['fir']['x'] - .34 / .94) < .001, 'la cime part du côté où va la rafale, sans monter ni descendre : '.json_encode($result['summer']['fir']));
		$this->assertTrue($length($result['calm']) < $length($result['summer']['fir']) * .2, 'entre deux rafales, elle ne garde qu\'un balancement : '.$length($result['calm']).' m');
		$this->assertTrue(abs($length($result['big']) / $length($result['summer']['fir']) - 2) < .001, 'un arbre agrandi deux fois penche deux fois plus, à sa taille');

	}

	/**
	 * Les feuilles tombent en un mois, et le penchant suit ce qu'il en reste : compté sur la première à tomber, un chêne encore plein
	 * pencherait comme un arbre nu dès la fin d'octobre.
	 */
	public function testAnAutumnTreeLeansWithTheLeavesItKeeps(): void {

		$result = $this->run('
			const decor = draw([row(1, "chene", {})]), sway = shape(decor.elements[0]).attributes.sway.array.reduce((most, value) => Math.abs(value) > Math.abs(most) ? value : most);
			const lean = wind(decor), peak = Math.PI * 1.5 / 1.1;
			const [summer, ...days] = ["2026-07-15", "2026-10-31", "2026-11-07", "2026-12-01", "2026-01-15"].map(date => {
				decor.season(date, [1, .9, .8]); decor.glide(0);
				const { x, z } = lean({ sway, at: { x: 0, y: 0 }, time: peak });
				return Math.hypot(x, z);
			});
			emit({ summer, shares: days.map(day => day / summer) });
		');

		$this->assertTrue($result['summer'] > .25, 'en juillet, la cime du chêne penche de '.$result['summer'].' m');

		[$october, $november, $december, $january] = $result['shares'];

		$this->assertTrue($october > .8 and $october < .95, 'le 31 octobre, il garde quatre feuilles sur cinq et plus de 80 % de son penchant : '.$october);
		$this->assertTrue($november > .6 and $november < .75, 'le 7 novembre, au milieu de la chute, il lui reste la moitié de ses feuilles et les deux tiers de son penchant : '.$november);
		$this->assertEquals($january, $december, 'le 1er décembre, il est nu comme en janvier');

	}

	/**
	 * Au printemps et à l'automne, un houppier fond vers son coeur, où le bois penche moins que la cime : des feuilles qui garderaient leur
	 * penchant d'été quitteraient leurs branches à chaque rafale. Chaque arbre du catalogue et du paysage, chaque jour où il a perdu
	 * une part de ses feuilles, contre ce que le même arbre penche l'été à la hauteur où la feuille est descendue.
	 */
	public function testAMeltingCrownLeansWithItsBranches(): void {

		$result = $this->run('
			const kits = ["arbre", "fruitier", "chene", "saule", "bouleau", "verger", "bosquet", "alignement"];
			const decor = draw(kits.flatMap((kit, k) => Array.from({ length: 6 }, (_, i) => row(k * 10 + i + 1, kit, { seed: i * 7 + 1 })))), lean = wind(decor), at = { x: 0, y: 0 }, time = Math.PI * 1.5 / 1.1;
			const apart = (a, b) => Math.hypot(a.x - b.x, a.z - b.z), day = date => { decor.season(date, [1, .9, .8]); decor.glide(0); };
			// Les feuilles d\'un arbre, une par hauteur, et tous ses sommets, bois compris, du plus bas au plus haut
			const crown = (name, { position, season, anchor, sway }, first = 0, last = position.count) => {
				const vertices = Array.from({ length: last - first }, (_, i) => first + i).map(i => ({ season: { x: season.getX(i), z: season.getZ(i) }, late: season.getY(i), y: position.getY(i), melt: anchor.getY(i), sway: sway.getX(i) }));
				const once = list => [...new Map(list.map(v => [v.y.toFixed(3), v])).values()].sort((a, b) => a.y - b.y);
				return { name, leaves: once(vertices.filter(({ season }) => season.x === MapSceneDecor.SEASON_LEAF)), rungs: once(vertices), fruits: vertices.filter(({ season }) => season.x === MapSceneDecor.SEASON_FRUIT) };
			};
			const { L } = landscape(decor), woods = L.kinds.filter(({ geometry: { attributes: { season, sway } } }) => season !== undefined && sway !== undefined);
			const trees = decor.elements.flatMap(e => {
				const plants = MapSceneDecor.KITS[e.kit].plants(MapSceneCrops.random(e.seed));
				return e.feet.map(({ first, last }, k) => crown(plants[k].slug, shape(e).attributes, first, last));
			}).concat(woods.map(({ name, geometry }) => crown("bois " + name, geometry.attributes))).filter(({ leaves }) => leaves.length > 0);
			// Ce que l\'arbre en feuilles penche à cette hauteur, entre deux de ses sommets
			const wood = (rungs, y) => { const k = Math.max(1, rungs.findIndex(rung => rung.y >= y)), [low, high] = [rungs[k - 1], rungs[k]]; return low.sway + (high.sway - low.sway) * (y - low.y) / (high.y - low.y); };

			day("2026-07-15");
			const summer = Math.max(...trees.flatMap(({ leaves }) => leaves.map(({ sway, season, late }) => apart(lean({ sway, season, left: decor.leaves(late), at, time }), lean({ sway, at, time })))));

			const worst = {}, melting = { autumn: 0, spring: 0 };
			for(const [part, start, days] of [["autumn", Date.UTC(2026, 9, 21), 35], ["spring", Date.UTC(2026, 2, 10), 60]]) {
				for(let k = 0; k < days; k++) {
					const date = new Date(start + k * 864e5).toISOString().slice(0, 10);
					day(date);
					for(const { name, leaves, rungs } of trees) {
						const left = decor.leaves(leaves[0].late);
						if(left <= 0 || left >= 1) continue;
						melting[part]++;
						for(const { sway, season, y, melt } of leaves) {
							const gap = apart(lean({ sway, season, left, at, time }), lean({ sway: wood(rungs, melt + (y - melt) * left), at, time }));
							if(!(worst[name]?.gap > gap)) worst[name] = { gap, date, left };
						}
					}
				}
			}
			// Un fruit se rétrécit à sa place, sous des feuilles entières
			const fruits = trees.flatMap(({ fruits }) => fruits.map(({ sway, season }) => apart(lean({ sway, season, left: .5, at, time }), lean({ sway, at, time }))));
			emit({ slugs: MapSceneDecor.DECIDUOUS, melting, worst, summer, fruits: [fruits.length, Math.max(...fruits)] });
		');

		$this->assertEquals([], array_values(array_diff($result['slugs'], array_keys($result['worst']))), 'chaque essence du catalogue qui perd ses feuilles fond');

		$woods = array_values(array_filter(array_keys($result['worst']), fn(string $name): bool => str_starts_with($name, 'bois ')));
		sort($woods);

		$this->assertEquals(['bois cep', 'bois charme0', 'bois charme1', 'bois chene0', 'bois chene1', 'bois epineverte', 'bois fourrecaduc', 'bois fourrecaduc1', 'bois fruitier0', 'bois fruitier1', 'bois hetre0', 'bois hetre1', 'bois masse', 'bois masse1', 'bois peuplier', 'bois saule0', 'bois saule1', 'bois taillis'], $woods, 'chaque modèle du paysage qui perd les siennes aussi');
		$this->assertTrue($result['melting']['autumn'] > 1000 and $result['melting']['spring'] > 1000, 'à l\'automne et au printemps : '.json_encode($result['melting']));

		foreach($result['worst'] as $name => $worst) {
			$this->assertTrue($worst['gap'] < .02, 'sous la plus forte rafale, une feuille de '.$name.' reste à moins de deux centimètres de ses branches : '.json_encode($worst));
		}

		$this->assertEquals(0, $result['summer'], 'en juillet, aucune ne perd rien de son penchant');
		$this->assertTrue($result['fruits'][0] > 100 and $result['fruits'][1] === 0, 'un fruit qui grandit ou tombe garde celui de sa branche : '.json_encode($result['fruits']));

	}

	/**
	 * three calcule la place d'un sommet à l'image avant le penchant : si elle ne se refaisait pas après lui, les arbres resteraient droits
	 * à l'écran.
	 */
	public function testTheImageIsDrawnWhereTheTreeLeans(): void {

		$result = $this->run('
			const { vertexShader } = compiled(draw([row(1, "chene", {})]));
			emit(Array.from(vertexShader.matchAll(/#include <project_vertex>|mvPosition\.xyz \+=|gl_Position\s*=[^;]*;/g), ([line]) => line));
		');

		$this->assertEquals(['#include <project_vertex>', 'mvPosition.xyz +=', 'gl_Position = projectionMatrix * mvPosition;'], $result, 'le penchant s\'ajoute après la projection de three, et l\'image se dessine après lui');

	}

	/**
	 * Un nom que le vent lit et que l'en-tête du nuanceur ne déclare pas, ou un entier là où il attend un nombre à virgule, et la carte
	 * graphique refuse la matière entière : le décor disparait.
	 */
	public function testTheShaderDeclaresWhatTheWindReads(): void {

		$result = $this->run('
			const { vertexShader } = compiled(draw([row(1, "chene", {})]));
			const [head] = vertexShader.split("void main()"), [lines] = vertexShader.match(/vec4 leanFrom[^]*?leanBy\);/);
			const read = ["sway", "windTime", "ambGust", "ambGustDir", "ambFoliage", "season", "vDecorLeft"].filter(name => lines.match(/\w+/g).includes(name));
			emit({
				declared: Object.fromEntries(read.map(name => [name, head.split("\n").find(line => line.endsWith(" " + name + ";")) ?? null])),
				integers: lines.replaceAll("Matrix[1]", "").match(/(?<![\w.])\d+(?![\w.])/g) ?? []
			});
		');

		$this->assertEquals([
			'sway' => 'attribute float sway;',
			'windTime' => 'uniform float windTime;',
			'ambGust' => 'uniform float ambGust;',
			'ambGustDir' => 'uniform vec2 ambGustDir;',
			'ambFoliage' => 'uniform float ambFoliage;',
			'season' => 'attribute vec3 season;',
			'vDecorLeft' => 'varying float vDecorLeft;'
		], $result['declared'], 'chaque nom que lit le penchant est déclaré, à son type');
		$this->assertEquals([], $result['integers'], 'aucun entier dans son calcul');

	}

	/**
	 * Un modèle importé dans la bibliothèque n'a pas les pièces du catalogue : rien n'y dit où finit un tronc ni ce qui est une feuille.
	 * Un arbre importé reste droit, comme un outil et un bâtiment importés.
	 */
	public function testAnImportedModelStands(): void {

		$result = $this->run('
			const { sceneUploadBake, sceneUploadRules } = await import("file://" + directory + "/base/scene/upload/upload.mjs");
			const imported = Object.entries({ tree: "conforme-nature", other: "conforme-materiel", building: "conforme" }).map(([family, name], i) => {
				const { index, buffer } = sceneUploadBake(sceneUploadRules(JSON.parse(load("base/scene/upload/decor.json").toString("utf8")), family), load("base/scene/upload/decor/exemples/" + name + ".glb"));
				files.set("/" + name + ".bin", Uint8Array.from(Buffer.from(buffer, "base64")).buffer);
				return { id: 100 + i, name, family, upload: { url: "/" + name + ".bin", index } };
			});
			const decor = draw([row(1, "objet-nature", { object: 100 }), row(2, "objet-materiel", { object: 101 }), row(3, "batiment", { building: 102 }), row(4, "chene", {})], null, { objects: imported.slice(0, 2), buildings: imported.slice(2) });
			// Le binaire arrive après le décor, qui se refait avec lui
			const boxes = decor.elements.map(e => shape(e).attributes.position.count);
			await new Promise(resolve => setTimeout(resolve, 0));
			emit(Object.fromEntries(decor.elements.map((e, k) => {
				const { position, sway } = shape(e).attributes;
				return [e.kit, { arrived: position.count !== boxes[k], vertices: position.count, trunk: e.feet?.[0]?.trunk ?? null, most: Math.max(...sway.array.map(Math.abs)) }];
			})));
		');

		$this->assertEquals([TRUE, TRUE, TRUE], array_map(fn($kit) => $result[$kit]['arrived'], ['objet-nature', 'objet-materiel', 'batiment']), 'les trois modèles importés sont lus et montés : '.json_encode($result));
		$this->assertTrue($result['objet-nature']['trunk'] > 0, 'le premier est un arbre, avec son tronc');
		$this->assertTrue($result['chene']['most'] > .3, 'le chêne du catalogue, à côté, penche');
		$this->assertEquals([0, 0, 0], array_map(fn($kit) => $result[$kit]['most'], ['objet-nature', 'objet-materiel', 'batiment']), 'aucun modèle importé ne penche');

	}

	/**
	 * Les morceaux d'un arbre tombé en ruine gardent le nuanceur du décor, qui lit un penchant que leur géométrie n'a pas : leur matière le
	 * donne nul. Ceux d'un arbre tombé en novembre portent des feuilles qui fondent, et ne penchent pas davantage.
	 */
	public function testARuinDoesNotLean(): void {

		$result = $this->run('
			const decor = draw([row(1, "chene", {})]), [e] = decor.elements;
			wind(decor);
			e.root.updateMatrixWorld(true);
			const ruins = new MapSceneRuins({ THREE, parent: new THREE.Group(), gradientMap: null, shadow: () => {}, still: false });
			ruins.prepare(MapSceneRuins.measure(THREE, { floor: () => 0, ...MapScene.prototype.decorRuin.call({ decor }, e) }));
			const { mesh, chunks } = ruins.prepared.get(e), shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
			mesh.material.onBeforeCompile(shader);
			emit({ chunks: chunks.length, reads: shader.vertexShader.includes("attribute float sway;"), carried: mesh.geometry.attributes.sway !== undefined, given: mesh.material.defaultAttributeValues ?? null, leaf: wind(decor, mesh.material)({ sway: 0, season: { x: MapSceneDecor.SEASON_LEAF, z: .4 }, left: .3, at: { x: 0, y: 0 }, time: Math.PI * 1.5 / 1.1 }) });
		');

		$this->assertTrue($result['chunks'] > 1 and $result['reads'], 'le chêne tombe en morceaux, qui gardent le nuanceur du décor : '.json_encode($result));
		$this->assertEquals([FALSE, ['sway' => [0]]], [$result['carried'], $result['given']], 'les morceaux n\'ont pas de penchant, et le lisent nul');
		$this->assertEquals([0, 0], [$result['leaf']['x'], $result['leaf']['z']], 'une feuille qui fond n\'y penche pas non plus');

	}

	/**
	 * Sur une pente, une haie et un verger suivent le sol, chaque sommet monté de la hauteur sous lui : compté de cette hauteur-là, leur
	 * penchant doublerait en haut du terrain et tomberait à rien en bas.
	 */
	public function testAReliefDoesNotChangeTheLean(): void {

		$result = $this->run('
			const rows = [row(1, "haie", { trace: [[-30, 0], [30, 0]], seed: 11 }), row(2, "verger", { coordinates: [20, 25] })];
			const [flat, sloped] = [null, .1].map(slope => draw(rows, slope).elements.map(e => shape(e).attributes));
			emit(flat.map(({ position, sway }, k) => ({
				vertices: [position.count, sloped[k].position.count],
				climbed: Math.max(...position.array.map((value, i) => Math.abs(value - sloped[k].position.array[i]))),
				most: Math.max(...sway.array.map(Math.abs)),
				apart: Math.max(...sway.array.map((value, i) => Math.abs(value - sloped[k].sway.array[i])))
			})));
		');

		$this->assertEquals(2, count($result));

		foreach($result as $k => $element) {

			$name = ['la haie', 'le verger'][$k];

			$this->assertTrue($element['vertices'][0] === $element['vertices'][1] and $element['climbed'] > .3, $name.' suit la pente : '.json_encode($element));
			$this->assertTrue($element['most'] > .1, $name.' penche');
			$this->assertTrue($element['apart'] < .001, $name.' penche en pente comme à plat : '.$element['apart'].' m d\'écart');

		}

	}

	/**
	 * Un bois de trois cents pieds n'a qu'une forme et qu'un maillage : la rafale lue à la place du maillage les coucherait tous ensemble.
	 */
	public function testALandscapeTreeLeansWhenTheGustReachesIt(): void {

		$result = $this->run('
			const decor = draw([row(1, "chene", {})]), { masse } = landscape(decor).L, lean = wind(decor, masse.material), sway = tip(masse), [gx, gz] = MapSceneAmbience.GUST_DIRECTION, off = Math.hypot(gx, gz);
			// Deux pieds de la même masse, à soixante mètres l\'un de l\'autre dans le sens du vent, et l\'heure où la rafale passe sur chacun
			const foot = (along, turn = 0, size = 1) => new THREE.Matrix4().compose(new THREE.Vector3(along * gx / off, 0, along * gz / off), new THREE.Quaternion().setFromAxisAngle(THREE.Object3D.DEFAULT_UP, turn), new THREE.Vector3(size, size, size));
			const passes = along => (along * off * .045 + Math.PI * 1.5) / 1.1, long = ({ x, z }) => Math.hypot(x, z);
			const row60 = [0, 60].map(at => [0, 60].map(along => long(lean({ sway, instance: foot(along, along), time: passes(at) }))));
			// Au même endroit, un arbre du décor et un pied du paysage du même penchant
			const at = { x: 60 * gx / off, y: 60 * gz / off }, twins = [0, .7, 1.9, 3.1, 4.6].map(time => [lean({ sway, at, time, size: 1.3 }), lean({ sway, instance: foot(60, 2.2, 1.3), time })]);
			emit({ row60, apart: Math.max(...twins.map(([a, b]) => Math.hypot(a.x - b.x, a.y - b.y, a.z - b.z))), moved: Math.max(...twins.map(([a]) => long(a))) });
		');

		foreach($result['row60'] as $k => $trees) {
			$this->assertTrue($trees[$k] > .8, 'la rafale sur lui, l\'arbre penche : '.$trees[$k].' m');
			$this->assertTrue($trees[1 - $k] < $trees[$k] * .25, 'celui qui se tient à soixante mètres ne garde qu\'un balancement : '.$trees[1 - $k].' m');
		}

		$this->assertEquals(2, count($result['row60']));
		$this->assertTrue($result['moved'] > .3, 'l\'arbre du décor penche : '.$result['moved'].' m');
		$this->assertTrue($result['apart'] < .001, 'à la même place et à la même taille, celui du paysage penche comme lui, tourné ou non : '.$result['apart'].' m d\'écart');

	}

	/**
	 * Chaque sorte de pied du paysage : une essence oubliée se tiendrait raide au milieu du bois, et une cheminée ou une serre qui prendrait
	 * le vent se tordrait.
	 */
	public function testEveryTreeAndHedgeOfTheLandscapeLeans(): void {

		$result = $this->run('
			const { L } = landscape(draw([row(1, "chene", {})]));
			emit(L.kinds.map(({ name, family, geometry, material }) => {
				const { position, color, sway } = geometry.attributes, vertices = Array.from({ length: position.count }, (_, i) => [position.getY(i), Math.abs(sway?.getX(i) ?? 0), family === "tree" && color.getY(i) > color.getX(i) * 1.3]);
				// Un arbre tient droit sous sa première feuille, ou nu sous ses premières branches, une haie au ras du sol
				const leaves = vertices.filter(([, , leaf]) => leaf).map(([y]) => y), foot = (family !== "tree") ? .05 : (leaves.length > 0) ? Math.min(...leaves) : 2.2, below = vertices.filter(([y]) => y <= foot);
				return { name, family, most: Math.max(...vertices.map(([, by]) => by)), foot: Math.max(...below.map(([, by]) => by)), below: below.length, high: Math.max(...vertices.map(([y]) => y)), reads: shaded(material).includes("attribute float sway;"), given: (sway === undefined) ? material.defaultAttributeValues?.sway ?? null : null };
			}));
		');

		$leaning = array_column(array_filter($result, fn(array $kind) => $kind['most'] > .05 and $kind['reads']), 'name');
		sort($leaning);

		$this->assertEquals(['buisson', 'charme0', 'charme1', 'chene0', 'chene1', 'epine', 'epineverte', 'fourre', 'fourre1', 'fourrecaduc', 'fourrecaduc1', 'fourrenu', 'fourrenu1', 'fruitier0', 'fruitier1', 'hetre0', 'hetre1', 'masse', 'masse1', 'massesapin', 'nu', 'nubouleau', 'nuhaut', 'numasse', 'numasse1', 'peuplier', 'sapin', 'saule0', 'saule1', 'taillis'], $leaning, 'les arbres, les haies et les bois penchent, en feuilles et nus');

		foreach($result as $kind) {

			if(in_array($kind['name'], $leaning)) {
				$this->assertTrue($kind['below'] > 0 and $kind['foot'] < .003, $kind['name'].' tient au sol : son pied bouge de '.$kind['foot'].' m, sur '.$kind['below'].' sommets');
				$this->assertTrue($kind['most'] < $kind['high'] * .3, $kind['name'].' penche de '.$kind['most'].' m pour '.$kind['high'].' m de haut');
			} else {
				$this->assertEquals(0, $kind['most'], $kind['name'].' ne penche pas');
			}

		}

		$plain = array_column(array_filter($result, fn(array $kind) => $kind['family'] === 'building' and $kind['reads']), 'given', 'name');

		$this->assertEquals(['cheminee' => [0], 'fleche' => [0], 'serre' => [0]], $plain, 'une cheminée, une flèche et une serre ont la matière des arbres nus, et y lisent un penchant nul');

	}

	/**
	 * Une haie de l'IGN et une haie que l'utilisateur a plantée se suivent au bord d'une parcelle : à la taille de leurs modèles, elles
	 * penchent d'autant à la même hauteur. Un pied de l'IGN posé plus petit ou plus grand garde le penchant de son modèle, réduit ou
	 * agrandi avec lui.
	 */
	public function testAHedgeOfTheLandscapeLeansLikeAPlantedOne(): void {

		$result = $this->run('
			// Trop courte pour un arbre de bocage, qui penche depuis sa couronne
			const decor = draw([row(1, "haie", { trace: [[-5, 0], [5, 0]], seed: 11 }), row(2, "buissons", {})]), { L, vertices } = landscape(decor);
			const planted = decor.elements.flatMap(e => vertices({ geometry: shape(e) }));
			emit({ trunks: planted.filter(({ y, sway }) => y > .1 && sway === 0).length, hedges: ["fourre", "fourre1", "fourrecaduc", "fourrecaduc1", "fourrenu", "fourrenu1", "buisson", "taillis", "epine", "epineverte"].map(name => {
				const gaps = vertices(L[name]).flatMap(({ y, sway }) => { const near = planted.reduce((near, v) => Math.abs(v.y - y) < Math.abs(near.y - y) ? v : near); return (y > .5 && Math.abs(near.y - y) < .03) ? [Math.abs(Math.abs(sway) - Math.abs(near.sway))] : []; });
				return { name, seen: gaps.length, most: Math.max(...gaps) };
			}) });
		');

		$this->assertEquals([0, 10], [$result['trunks'], count($result['hedges'])], 'aucun tronc dans la haie plantée');

		foreach($result['hedges'] as ['name' => $name, 'seen' => $seen, 'most' => $most]) {
			$this->assertTrue($seen > 5 and $most < .02, $name.' penche comme la haie plantée à '.$most.' m près, sur '.$seen.' sommets');
		}

	}

	/**
	 * Les branches nues d'un bois n'offrent presque rien au vent, un sapin et une ronce gardent tout. L'automne, les branches se montrent
	 * sous les feuilles qui restent : si elles ne penchaient pas avec elles, elles en sortiraient.
	 */
	public function testABareWoodLeansLess(): void {

		$result = $this->run('
			const decor = draw([row(1, "chene", {})]), { L, vertices } = landscape(decor), peak = Math.PI * 1.5 / 1.1;
			const day = date => { decor.season(date, [1, .9, .8]); decor.glide(0); const by = (kind, sway = tip(kind)) => { const { x, z } = wind(decor, kind.material)({ sway, time: peak }); return Math.hypot(x, z); }; return by; };
			const tops = names => Object.fromEntries(names.map(name => [name, ["2026-07-15", "2026-01-15"].map(date => day(date)(L[name]))]));
			const by = day("2026-11-07");
			// Chaque bout de branche, et le sommet à la même hauteur du feuillage qui l\'entoure, celui de loin puis celui de près, agrandi
			const torn = L.kinds.filter(({ nude }) => nude).flatMap(kind => [[kind, 1], [L[kind.twin[0]], kind.twin[1]]].map(([leafy, size]) => {
				const nude = L[L[kind.nude].twin?.[0] ?? kind.nude], leaves = vertices(leafy).map(({ y, sway }) => ({ y: y * size, sway })), gaps = vertices(nude).flatMap(({ y, sway }) => { const near = leaves.reduce((near, leaf) => Math.abs(leaf.y - y) < Math.abs(near.y - y) ? leaf : near); return (Math.abs(near.y - y) < .1) ? [Math.abs(by(nude, sway) - by(leafy, near.sway) * size)] : []; });
				return { name: leafy.name, seen: gaps.length, most: Math.max(...gaps) };
			}));
			emit({ sheds: tops(["masse", "numasse", "nu", "fourrenu"]), keeps: tops(["sapin", "massesapin", "fourre", "fourre1", "buisson"]), torn });
		');

		foreach($result['sheds'] as $name => [$summer, $winter]) {
			$this->assertTrue($winter > .1 and abs($winter / $summer - .35) < .01, $name.' garde en janvier la part du vent d\'un arbre nu : '.$winter.' m pour '.$summer.' m en juillet');
		}

		foreach($result['keeps'] as $name => [$summer, $winter]) {
			$this->assertTrue($summer > .1 and $winter === $summer, $name.' penche en janvier comme en juillet : '.$winter.' et '.$summer.' m');
		}

		$this->assertEquals([4, 5, 12], [count($result['sheds']), count($result['keeps']), count($result['torn'])]);

		// Le saule emprunte les branches nues du chêne, plus hautes que lui, et ne penche pas comme lui
		foreach($result['torn'] as ['name' => $name, 'seen' => $seen, 'most' => $most]) {
			$this->assertTrue($seen > 20 and $most < (in_array($name, ['saule0', 'saule1']) ? .2 : .1), 'le 7 novembre, les branches de '.$name.' suivent leurs feuilles à '.$most.' m près, sur '.$seen.' sommets');
		}

	}

	/**
	 * Quand la vue s'approche, un arbre change de modèle : sa cime sauterait de côté si les deux ne penchaient pas pareil. Le chêne et le
	 * fruitier n'y sont pas, leurs deux modèles gardent chacun le leur.
	 */
	public function testATreeKeepsItsLeanWhenTheViewComesClose(): void {

		$result = $this->run('
			const { L, vertices } = landscape(draw([row(1, "chene", {})]));
			emit(["hetre0", "charme0", "saule0", "masse"].map(name => {
				const [twin, size] = L[name].twin, near = vertices(L[twin]).map(({ y, sway }) => ({ y: y * size, by: Math.abs(sway) * size }));
				const gaps = vertices(L[name]).flatMap(({ y, sway }) => { const same = near.reduce((same, v) => Math.abs(v.y - y) < Math.abs(same.y - y) ? v : same); return (Math.abs(same.y - y) < .1) ? [Math.abs(Math.abs(sway) - same.by)] : []; });
				return { name, seen: gaps.length, most: Math.max(...gaps) };
			}));
		');

		$this->assertEquals(4, count($result));

		foreach($result as ['name' => $name, 'seen' => $seen, 'most' => $most]) {
			$this->assertTrue($seen > 20 and $most < .05, $name.' et son modèle de près penchent à '.$most.' m l\'un de l\'autre, sur '.$seen.' sommets');
		}

	}

	/**
	 * Un arbre nu et un arbre en feuilles lisent l'heure et la force du vent des cultures, pas l'heure de l'herbe du paysage : la rafale passerait
	 * sur le bois à un autre moment que sur les planches. Un arbre nu n'a ni saison ni feuille : un nom du décor que sa matière ne déclare
	 * pas, et la carte graphique la refuse.
	 */
	public function testTheLandscapeReadsTheWindOfThePlan(): void {

		$result = $this->run('
			const decor = draw([row(1, "chene", {})]), { L } = landscape(decor);
			emit(L.kinds.filter(({ family }) => family === "tree" || family === "shrub").map(({ name, material }) => {
				const { uniforms: { windTime, ambGust, ambGustDir }, vertexShader } = compiled(decor, material), [head] = vertexShader.split("void main()"), [lines] = vertexShader.match(/vec4 leanFrom[^]*?leanBy\);/);
				const missing = ["sway", "windTime", "ambGust", "ambGustDir", "ambFoliage", "season", "vDecorLeft"].filter(name => lines.match(/\w+/g).includes(name) && head.includes(" " + name + ";") === false);
				return { name, missing, bare: material !== L.material, shared: [windTime === L.s.wind, ambGust === ambience.gustForce, ambGustDir === ambience.gustDirection] };
			}));
		');

		$this->assertEquals(['nu', 'nubouleau', 'nuhaut', 'numasse', 'numasse1', 'fourrenu', 'fourrenu1'], array_column(array_filter($result, fn(array $kind) => $kind['bare']), 'name'), 'les arbres et les haies nus ont leur matière');
		$this->assertTrue(count($result) > 25, count($result).' sortes d\'arbres et de haies');
		$this->assertEquals([], array_column(array_filter($result, fn(array $kind) => $kind['shared'] !== [TRUE, TRUE, TRUE]), 'name'), 'l\'heure, la force et le sens sont ceux du plan');
		$this->assertEquals([], array_merge(...array_column($result, 'missing')), 'chaque matière déclare ce que le vent y lit');

	}

	/**
	 * Le système demande moins d'animations : la scène n'a pas posé le vent sur le décor, et le paysage ne le pose pas de son côté.
	 */
	public function testALandscapeStandsStill(): void {

		$result = $this->run('
			const reads = still => { const { L } = landscape(draw([row(1, "chene", {})]), still); return L.kinds.filter(({ family }) => family === "tree" || family === "shrub").map(({ material }) => shaded(material).includes("windTime")); };
			emit({ moving: reads(false), still: reads(true) });
		');

		$this->assertTrue(count($result['moving'] ?? []) > 25 and in_array(FALSE, $result['moving'], TRUE) === FALSE, 'les arbres et les haies du paysage lisent l\'heure du vent');
		$this->assertEquals(array_fill(0, count($result['moving']), FALSE), $result['still'], 'aucun ne la lit plus');

	}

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
				const { sceneBuildModel } = await import("file://" + directory + "/base/scene/static/js/model.js");
				const { sceneCreateGeometry } = await import("file://" + directory + "/base/scene/static/js/geometry.js");
				const { sceneCreateFigure } = await import("file://" + directory + "/base/scene/static/js/figure.js");

				const load = file => readFileSync(directory + "/" + file);
				const bin = load("base/scene/static/model/models.bin");
				const baked = { index: JSON.parse(load("base/scene/static/model/models.json").toString("utf8")), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const figure = sceneCreateFigure(THREE, addons, sceneCreateGeometry(THREE, addons), sceneBuildModel);

				// Les binaires des modèles importés, par adresse
				const files = new Map();
				const SceneLoader = { read: url => Promise.resolve(files.get(url)) };
				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneLandscape.js", "production/map/static/js/sceneHamlet.js"].map(file => load(file).toString("utf8")).join("\n");
				const context = vm.createContext({ window: { matchMedia: () => ({ matches: false }) }, document: { addEventListener: () => {}, createElement: () => ({}) }, console, clearTimeout, queueMicrotask, SceneLoader });
				const { MapScene, MapSceneAmbience, MapSceneCrops, MapSceneDecor, MapSceneLandscape, MapSceneRelief, MapSceneRuins, ScenePlanLand } = vm.runInContext(source + "\n;({ MapScene, MapSceneAmbience, MapSceneCrops, MapSceneDecor, MapSceneLandscape, MapSceneRelief, MapSceneRuins, ScenePlanLand })", context);

				// Un sol plat, ou qui monte de `slope` par mètre vers l\'est, sur une grille de 4 m
				const geometry = slope => {
					let relief = null;
					if(slope !== null) {
						relief = Object.create(MapSceneRelief.prototype);
						relief.xs = Array.from({ length: 101 }, (_, i) => -200 + 4 * i);
						relief.ns = relief.xs.slice();
						relief.heights = new Float32Array(101 * 101).map((_, k) => slope * relief.xs[k % 101]);
						relief.raw = relief.heights.slice();
						relief.carves = new Map();
						relief.base = 0;
						relief.surface = new THREE.BufferGeometry();
						relief.surface.setAttribute("position", new THREE.BufferAttribute(Float32Array.from({ length: 101 * 101 * 3 }, (_, k) => (k % 3 === 1) ? relief.heights[(k - 1) / 3] : 0), 3));
						relief.surface.setAttribute("reliefAltitude", new THREE.BufferAttribute(relief.heights.slice(), 1));
					}
					const zones = new Map([[1, [{ x: -30, n: 40 }, { x: 30, n: 40 }, { x: 30, n: 52 }, { x: -30, n: 52 }]]]);
					return { beds: [], plots: new Map(), zones, land: new ScenePlanLand([]), project: ([x, n]) => ({ x, n }), relief, height: (x, n) => (relief === null) ? 0 : relief.height(x, n) };
				};

				const row = (id, kit, values) => ({ id, kit, seed: id, angle: 0, size: 1, building: null, object: null, layer: null, diameter: null, laying: null, width: null, model: null, hedge: false, gate: null, zone: null, plot: null, coordinates: [0, 0], trace: null, ...values });
				const draw = (rows, slope = null, stock = {}) => new MapSceneDecor({
					socle: { THREE, addons, figure, baked, building: { uploaded: (index, buffer, family = "building") => sceneBuildModel(THREE, { index, buffer }, family), build: () => ({ parts: [{ geometry: new THREE.BoxGeometry(8, 4, 6).translate(0, 2, 0), color: "#b0a08a" }] }) } },
					plan: { center: [0, 0], terrain: { grass: "meadow", soil: "brown" }, zones: [{ id: 1, name: "Pré" }], buildings: [{ id: 5, name: "Atelier", upload: null }], objects: [{ id: 6, name: "Outil", family: "other", upload: null }], decor: rows, layers: [{ id: 12, name: "Irrigation", type: "irrigation" }], ...stock },
					geometry: geometry(slope),
					parent: new THREE.Group(),
					gradientMap: null,
					diameterLabel: null,
					changed: () => {},
					walked: () => {}
				});
				const shape = e => e.root.children[0].geometry;

				// Le vent posé sur la matière d\'un décor, comme la scène le fait, à l\'heure qu\'elle donne aussi au paysage
				const ambience = new MapSceneAmbience(THREE, new THREE.Scene(), { center: [0, 0] }), clock = { value: 0 }, blown = new Set();
				const blow = decor => { if(blown.has(decor) === false) ambience.lean(decor, clock); blown.add(decor); };

				const compiled = (decor, material = decor.material) => {
					blow(decor);
					const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
					material.onBeforeCompile(shader);
					return shader;
				};

				// Ce dont le vent déplace un sommet, en mètres : les lignes du nuanceur, dont les noms et les opérations se lisent comme du
				// JavaScript une fois leurs types ôtés. `instance` est la matrice d\'un pied du paysage, dont le maillage est à l\'origine,
				// `season` ce que le sommet en porte et `left` ce qu\'il en reste
				const wind = (decor, material = decor.material) => {
					const shader = compiled(decor, material), lines = shader.vertexShader.match(/vec4 leanFrom[^]*?leanBy\);/)[0]
						.replace("vec4(transformed, 1.0)", "from").replace("instanceMatrix * leanFrom", "through(instance, leanFrom)").replace("(modelMatrix * leanFrom).xz", "ground(through(model, leanFrom))").replace("modelMatrix[1].y", "model.elements[5]").replace("instanceMatrix[1].y", "instance.elements[5]")
						.replace("mvPosition.xyz += mat3(viewMatrix) *", "return").replace(/\b(vec4|vec2|float) (?=lean)/g, "let ");
					const compute = [lines.replace(/#ifdef USE_INSTANCING[^]*?#endif/, ""), lines.replace(/#(ifdef USE_INSTANCING|endif)/g, "")].map(lines => new Function("from", "model", "instance", "sway", "windTime", "ambGust", "ambGustDir", "ambFoliage", "{ pow, max, sin, abs }", "dot", "mix", "vec2", "vec3", "through", "ground", "season", "vDecorLeft", lines));
					return ({ sway, at = { x: 0, y: 0 }, time, size = 1, instance = null, season = { x: 0, z: 0 }, left = 1 }) => compute[(instance === null) ? 0 : 1](
						new THREE.Vector4(0, 0, 0, 1), new THREE.Matrix4().makeScale(size, size, size).setPosition(at.x, 0, at.y), instance, sway, time, 1, shader.uniforms.ambGustDir.value, shader.uniforms.ambFoliage.value, Math,
						(a, b) => a.x * b.x + a.y * b.y, (a, b, share) => a + (b - a) * share, (x, y) => ({ x, y }), (x, y, z) => ({ x, y, z }), (matrix, v) => v.clone().applyMatrix4(matrix), ({ x, z }) => ({ x, y: z }), season, left
					);
				};

				// Les modèles du paysage, montés sur un décor que la scène vient de poser, son vent compris si rien ne le retient
				const landscape = (decor, still = false) => {
					if(still === false) blow(decor);
					const L = Object.assign(Object.create(MapSceneLandscape.prototype), { T: THREE, s: { decor, ambience, still, wind: clock }, kinds: [], disposables: [], time: { value: 0 } });
					for(const _ of L.models());
					return { L, vertices: ({ geometry: { attributes: { position, sway } } }) => Array.from({ length: position.count }, (_, i) => ({ y: position.getY(i), sway: sway.getX(i) })) };
				};
				// Le penchant du sommet qui penche le plus, et le nuanceur d\'une matière tel que three le reçoit
				const tip = ({ geometry }) => geometry.attributes.sway.array.reduce((most, value) => Math.abs(value) > Math.abs(most) ? value : most);
				const shaded = material => { const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader }; material.onBeforeCompile(shader); return shader.vertexShader; };

				'.$scenario.'
			})().catch(error => {
				process.stderr.write(String(error.stack));
				process.exit(1);
			});
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve le vent dans le décor du plan 3D');

	}

}
?>

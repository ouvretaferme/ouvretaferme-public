<?php
namespace map;

/**
 * La brouette qui tressaute au cahot (`static/js/scene.js`, `MapSceneAntics`), jouée sous node avec l'équipe du plan
 * (`SceneCrew`), ses modèles cuits et three, dans l'ordre d'une image de la page : l'équipe d'abord, le tressaut ensuite. Ce qui en
 * tombe est ce qu'elle porte de la récolte, sinon ce que les planches (`MapSceneCrops`) montrent en récolte le jour montré.
 *
 * Le mode photo fige l'équipe : l'image n'appelle plus que le tressaut. Le scénario reprend cet appel, il ne passe pas par le
 * bouton de la page.
 *
 * Et la sieste, au pied d'un arbre que l'on voit.
 *
 * Aucune écriture, aucune base ouverte : le plan est écrit dans le scénario, au format de `SceneLib::getByStructure()`.
 *
 * Lancement : dev/test package=map file=Antics
 */
class AnticsTest extends \Test {

	const IMAGES_PER_SECOND = 60;

	public function testBarrowStaysInHandDuringPhoto(): void {

		$result = $this->run('
			until(() => farmer.pose === "walk" && jolt().next > 1 && lifted() === 0);

			const before = { held: held(), axle: axle(), spills: antics.spills.length, next: jolt().next };
			const photo = freeze(60);

			emit({ pose: farmer.pose, before, after: { held: held(), axle: axle(), spills: antics.spills.length }, highest: Math.max(...photo.map(image => image.lifted)), tilted: Math.max(...photo.map(image => Math.abs(image.tilt))) });
		');

		if($this->assertDecorPresent(($result['pose'] ?? NULL) === 'walk' and ($result['before']['next'] ?? 60) < 60, 'quelqu\'un qui pousse sa brouette, un cahot attendu dans la minute ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertTrue($result['before']['held'] < 0.05, 'avant la photo, les poignées sont dans les mains, à '.$result['before']['held'].' m');
		$this->assertTrue(abs($result['highest']) < 1e-9, 'en une minute de mode photo, la brouette ne quitte pas la place que l\'équipe lui a donnée : '.$result['highest'].' m');
		$this->assertTrue($result['tilted'] < 1e-9, 'ni ne penche : '.$result['tilted'].' rad');
		$this->assertTrue(abs($result['after']['axle'] - $result['before']['axle']) < 1e-9, 'l\'axe de sa roue reste à la même hauteur du sol, '.$result['before']['axle'].' m puis '.$result['after']['axle'].' m');
		$this->assertTrue(abs($result['after']['held'] - $result['before']['held']) < 1e-9, 'ses poignées restent dans les mains, à '.$result['before']['held'].' m puis '.$result['after']['held'].' m');
		$this->assertEquals($result['before']['spills'], $result['after']['spills'], 'aucun légume ne tombe d\'une brouette à l\'arrêt');

	}

	public function testPhotoTakenDuringAJoltLaysTheBarrowDown(): void {

		$result = $this->run('
			until(() => lifted() > .1);

			const raised = lifted();
			const photo = freeze(1);

			// L\'équipe reprend : la brouette suit de nouveau son pas
			image();

			emit({ raised, first: photo[0], last: photo.at(-1), resumed: held() });
		');

		if($this->assertDecorPresent(($result['raised'] ?? 0) > 0.1, 'une photo prise pendant un cahot ('.json_encode($result).')') === FALSE) {
			return;
		}

		foreach(['first' => 'dès la première image', 'last' => 'une seconde après'] as $image => $when) {
			$this->assertTrue(abs($result[$image]['lifted']) < 1e-9 and abs($result[$image]['tilt']) < 1e-9, 'la brouette levée par un cahot est reposée '.$when.' : '.json_encode($result[$image]));
		}

		$this->assertTrue($result['resumed'] < 0.05, 'la photo quittée, les poignées sont dans les mains, à '.$result['resumed'].' m');

	}

	public function testJoltPlaysOnceWhileTheCrewWorks(): void {

		$result = $this->run('
			until(() => farmer.pose === "walk" && jolt().next < .1 && lifted() === 0);

			const spills = antics.spills.length;
			const images = [];

			for(let i = 0; i < 90; i++) {
				image();
				images.push(lifted());
			}

			emit({ highest: Math.max(...images), raised: images.filter(height => height > 1e-9).length, last: images.at(-1), fallen: antics.spills.length - spills });
		');

		// Le tressaut est une demi-sinusoïde de 14 cm sur 35 centièmes de seconde, soit 20 images sur 60 entre ses deux bouts au sol
		$this->assertTrue(($result['highest'] ?? 0) > 0.135 and $result['highest'] <= 0.14, 'l\'équipe au travail, un cahot lève la brouette de 14 cm au plus : '.($result['highest'] ?? 0).' m');
		$this->assertEquals(20, $result['raised'] ?? NULL, 'le temps de 20 images');
		$this->assertEquals(0, $result['last'] ?? NULL, 'puis elle est revenue au sol');
		$this->assertTrue(in_array($result['fallen'] ?? 0, [2, 3], TRUE), 'et deux ou trois légumes en tombent : '.($result['fallen'] ?? 0));

	}

	/**
	 * Ce qui tombe de la brouette est ce que les planches montrent en récolte le jour montré : d'une série commencée et pas finie,
	 * saisie, prévue ou par une intervention. Un jour sans planche en récolte, rien ne tombe.
	 */
	public function testTheBarrowDropsWhatTheBedsShowInHarvest(): void {

		$result = $this->run('
			const dates = Object.fromEntries(["2026-06-10", "2026-06-15", "2026-06-24", "2026-07-08", "2026-07-15", "2026-07-22", "2026-07-29", "2026-08-05", "2026-08-12", "2027-01-05"].map(date => [date, dropped(date)]));

			// Le chou-fleur et le poivron, sur leur planche où ils tiennent tous deux
			crops.beds.get(3).places.forEach(place => { place.length = 5; });
			emit({ dates, both: dropped("2026-07-22").colors });
		', [
			['carotte', ['2026-W24', '2026-W27']],
			['tomate', ['2026-W29'], 'closed'],
			['chou-fleur', []],
			['aubergine', ['2026-W31', '2026-W32']],
			[NULL, ['2026-W32']],
			['poireau', ['2026-W53', '2027-W01']],
			['poivron', [], 'closed', 3]
		]);

		$expected = [
			'2026-06-10' => [[], 'semaine 24, la carotte prévue ce jour-là, dont la récolte saisie ne commence que le 15 juin'],
			'2026-06-15' => [['#e78404'], 'semaine 25, la carotte dont la récolte commence'],
			'2026-06-24' => [['#e78404'], 'semaine 26, entre deux récoltes, la carotte dont la planche est encore en récolte'],
			'2026-07-08' => [['#d8262b'], 'semaine 28, la tomate récoltée le 6 juillet, la carotte finie depuis le 5'],
			'2026-07-15' => [[], 'semaine 29, la tomate prévue, dont la série close a fini sa récolte'],
			'2026-07-22' => [['#f4ecd6'], 'semaine 30, l\'intervention de récolte du chou-fleur, à la couleur de sa pomme, et pas le poivron clos récolté le 20, qui lui a cédé sa planche'],
			'2026-07-29' => [['#573a79'], 'semaine 31, l\'aubergine, dont le fruit est peint dans sa forme'],
			'2026-08-05' => [['#123456', '#573a79'], 'semaine 32, l\'aubergine et une culture hors du catalogue, à la couleur de sa série'],
			'2026-08-12' => [[], 'semaine 33, toutes les récoltes de l\'été finies'],
			'2027-01-05' => [['#006633'], 'la première semaine de 2027, le poireau de la saison 2026']
		];

		$both = $result['both'] ?? NULL;
		$result = $result['dates'] ?? [];

		$this->assertEquals(array_keys($expected), array_keys($result), 'chaque date se joue');
		$this->assertEquals(['#d01c1c', '#f4ecd6'], $both, 'sur une planche où les deux tiennent, le poivron clos tombe avec le chou-fleur : '.json_encode($both));

		foreach($expected as $date => [$colors, $message]) {
			$this->assertEquals($colors, $result[$date]['colors'] ?? NULL, $message.', tombent : '.json_encode($result[$date]['colors'] ?? NULL));
			$this->assertTrue(($result[$date]['jolts'] ?? 0) >= 1 and ($result[$date]['highest'] ?? 0) > 0.135, 'le '.$date.', récolte ou non, la brouette roule et tressaute : '.json_encode($result[$date] ?? NULL));
		}

	}

	/**
	 * Des tomates récoltées jusqu'au 19 juillet et l'aubergine de la même série, récoltée la semaine 31.
	 */
	public function testTheBarrowDropsOnlyTheAssociatedCropInHarvest(): void {

		$result = $this->run('
			emit(["2026-07-15", "2026-07-22", "2026-07-29"].map(date => dropped(date).colors));
		', [['tomate', ['2026-W29'], 'open', NULL, ['aubergine', ['2026-W31']]]]);

		$this->assertEquals([['#d8262b'], [], ['#573a79']], $result, 'les tomates, rien entre les deux récoltes, puis les aubergines, tombent : '.json_encode($result));

	}

	/**
	 * Au travail, il ne tombe d'une brouette que ce qu'elle porte : rien tant qu'elle est vide, et des tomates d'une brouette de tomates,
	 * quand les autres planches sont en carottes.
	 */
	public function testAWorkingBarrowDropsWhatItCarries(): void {

		$result = $this->run('
			context.requestIdleCallback = callback => callback();
			// Les passe-pieds de ce plan sont trop étroits pour travailler avec une brouette : ceux-ci la laissent entrer
			crew.alleys.forEach(alley => { alley.barrow = true; });
			crew.days.set("2026-06-22", 3);
			crew.assign(() => new Map([["2026-06-22", rows.map(index => ({ bed: index + 1, series: 2, work: "harvest", crops: null }))]]), { load: ({ series, crops: picked }, rank) => crops.picked(series, picked, rank) });
			crew.staff("2026-06-22", [22, 23, 24, 25, 26, 27, 28].map(date => "2026-06-" + date), false, 1);
			until(() => farmer.barrow !== null && farmer.content !== null && farmer.shown === 1);

			const seen = new Set(antics.spills);
			const fallen = images => {
				const colors = new Set();
				for(let i = 0; i < images; i++) {
					image();
					antics.spills.filter(spill => seen.has(spill) === false).forEach(spill => {
						seen.add(spill);
						colors.add("#" + new THREE.Color(spill.color).getHexString());
					});
				}
				return [...colors];
			};

			// Vide, elle attend à la planche : le cahot se demande, il ne viendrait qu\'en roulant
			const { pose } = farmer;
			farmer.pose = "walk";
			jolt().next = 0;
			antics.frame(count * 1000 / '.self::IMAGES_PER_SECOND.', day, 5, false, null, null);
			const jolted = jolt().next > 0;
			farmer.pose = pose;

			emit({ jolted, level: SceneCrew.level(farmer), empty: fallen(60), full: fallen(300 * '.self::IMAGES_PER_SECOND.') });
		', [['carotte', []], ['tomate', ['2026-W25']]]);

		if($this->assertDecorPresent(($result['jolted'] ?? FALSE) and $result['level'] === 0, 'un cahot de brouette vide ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertEquals([], $result['empty'], 'rien ne tombe d\'une brouette vide');
		$this->assertEquals(['#d8262b'], $result['full'], 'des tomates tombent de la brouette de tomates');

	}

	/**
	 * Qui change de planche s'efface sans que l'équipe repose sa brouette à chaque image : un cahot commencé là s'y ajouterait d'une
	 * image à l'autre, et elle monterait dans les airs.
	 */
	public function testABarrowFadesOnTheGround(): void {

		$result = $this->run('
			context.requestIdleCallback = callback => callback();
			crew.days.set("2026-06-22", 3);
			crew.assign(() => new Map([["2026-06-22", rows.map(index => ({ bed: index + 1, series: 1, work: "hoe" }))]]));

			until(() => farmer.barrow !== null && farmer.pose === "walk" && jolt().next < .1 && lifted() === 0);

			// La semaine suivante lui demande la houe : la brouette s\'efface avec lui
			const { barrow } = farmer;
			const heights = [];
			crew.staff("2026-06-22", [22, 23, 24, 25, 26, 27, 28].map(date => "2026-06-" + date), false, 1);

			for(let i = 0; i < 300 && farmer.barrow === barrow; i++) {
				image();
				if(farmer.goal === 0 && farmer.barrow === barrow) {
					heights.push(barrow.position.y);
				}
			}

			emit({ images: heights.length, moved: Math.max(...heights) - Math.min(...heights), work: farmer.task?.work ?? null });
		');

		if($this->assertDecorPresent(($result['images'] ?? 0) > 10 and $result['work'] === 'hoe', 'une brouette qui s\'efface, laissée pour une houe ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertTrue($result['moved'] < 1e-9, 'pendant le fondu, elle garde la hauteur où il l\'a prise : '.round($result['moved'], 2).' m');

	}

	/**
	 * « Moins d'animations » : l'équipe se tient dans une pose fixe, sa brouette posée, d'un bout à l'autre.
	 */
	public function testReducedMotionHoldsTheCrewStill(): void {

		$result = $this->run('
			const pose = () => crew.farmers.filter(farmer => farmer.on).map(farmer => {
				farmer.root.updateWorldMatrix(true, true);
				const places = [];
				farmer.root.traverse(object => places.push(...object.matrixWorld.elements.map(value => Math.round(value * 1e6))));
				return [farmer.root.visible, places.join(" ")];
			});

			// Trente secondes, avec puis sans le réglage
			const seen = still => {
				crew.still = still;
				const poses = new Set();
				for(let i = 0; i < 30 * '.self::IMAGES_PER_SECOND.'; i++) {
					play(true, still);
					poses.add(JSON.stringify(pose()));
				}
				return poses.size;
			};

			// Un jour de lecture : l\'équipe arrive d\'un coup, sans le fondu
			crew.still = true;
			crew.staff(day, [day], true, 1);
			image();
			const arrived = farmer.root.visible && farmer.root.scale.x > 1;
			crew.staff(day, [day], false, 1);

			const still = seen(true);
			const first = { shown: pose().filter(([visible]) => visible).length, scale: farmer.root.scale.x, pose: farmer.pose, lifted: lifted(), spills: antics.spills.length };

			emit({ ...first, arrived, still, moving: seen(false) });
		');

		$this->assertTrue(($result['moving'] ?? 0) > 1000, 'sans le réglage, l\'équipe bouge d\'une image à l\'autre : '.($result['moving'] ?? 0).' poses en 30 s');
		$this->assertEquals(1, $result['still'] ?? NULL, 'avec lui, elle garde la même pose pendant 30 s');
		$this->assertTrue($result['arrived'] ?? FALSE, 'à la lecture aussi, elle se montre dès la première image de sa journée');
		$this->assertEquals(3, $result['shown'] ?? NULL, 'les trois personnes du jour se voient');
		$this->assertTrue(($result['scale'] ?? 0) > 1, 'à leur taille');
		$this->assertTrue(($result['pose'] ?? NULL) === 'stand' and abs($result['lifted'] ?? 1) < 1e-9, 'celle qui a la brouette se tient à côté, la brouette posée : '.json_encode($result));
		$this->assertEquals(0, $result['spills'] ?? NULL, 'rien ne tombe d\'une brouette immobile');

	}

	/**
	 * Après manger, un paysan dort au pied de l'arbre le plus proche. Son arbre caché, il va dormir au suivant, sinon il ne dort
	 * pas. L'arbre revenu, il y dort à la même place, le corps comme ses « z », et la sieste finie ne la garde pas pour le lendemain.
	 */
	public function testNobodySleepsUnderAHiddenTree(): void {

		$result = $this->run('
			const { KITS } = vm.runInContext("MapSceneDecor", context);
			const clock = hour => vm.runInContext("Date.prototype.getHours = () => " + hour, context);
			const tree = (x, n) => ({ kit: "chene", def: KITS.chene, root: {}, p: { x, n }, angle: 0, size: 1, width: 4, depth: 4, feet: [{ x: 0, z: 0, half: 2, trunk: .3 }] });
			const [near, far] = [tree(30, 20), tree(-20, 35)], hidden = new Set();
			antics.decor = { elements: [near, far], laid: e => hidden.has(e) === false };
			const camera = new THREE.OrthographicCamera(), controls = { target: new THREE.Vector3(30, 0, -20) };
			camera.position.set(300, 300, 300);
			camera.lookAt(controls.target);
			const look = (hour, ...masked) => {
				clock(hour);
				hidden.clear();
				masked.forEach(e => hidden.add(e));
				antics.frame(1000, day, 25, false, camera, controls);
				if(antics.nap.visible === false) {
					return { tree: null, letters: antics.letters.visible };
				}
				const { position, rotation } = antics.nap;
				const [close] = [near, far].sort((a, b) => Math.hypot(a.p.x - position.x, a.p.n + position.z) - Math.hypot(b.p.x - position.x, b.p.n + position.z));
				return { tree: (close === near) ? "near" : "far", letters: antics.letters.visible, place: [...position.toArray(), rotation.y, ...antics.letters.instanceMatrix.array] };
			};
			const first = look(13), other = look(13, near), none = look(13, near, far), back = look(13);
			const awake = look(15);
			// Le lendemain, l\'arbre d\'hier est caché dès midi
			const next = look(13, near), again = look(13);
			// Une haie seule : il dort à son pied tant qu\'elle se voit
			const hedge = { kit: "haie", def: KITS.haie, root: {}, p: { x: 30, n: 20 }, angle: 0, size: 1, thick: 1, path: [{ x: -6, n: 0 }, { x: 0, n: 0 }, { x: 6, n: 0 }] };
			antics.decor.elements = [hedge];
			look(15);
			const foot = [look(13), look(13, hedge)].map(({ tree }) => tree !== null);
			emit({ first, other, none, back, awake, next: next.tree, again: again.tree, foot });
		');

		$this->assertEquals(['near', TRUE], [$result['first']['tree'] ?? NULL, $result['first']['letters'] ?? NULL], 'il dort au pied de l\'arbre le plus proche');
		$this->assertEquals('far', $result['other']['tree'] ?? NULL, 'cet arbre caché, il dort au pied de l\'autre');
		$this->assertEquals(['tree' => NULL, 'letters' => FALSE], $result['none'] ?? NULL, 'les deux cachés, personne ne dort');
		$this->assertEquals($result['first'] ?? NULL, $result['back'] ?? NULL, 'les arbres revenus, il dort là où il dormait');
		$this->assertEquals(['tree' => NULL, 'letters' => FALSE], $result['awake'] ?? NULL, 'la sieste finie, il est levé');
		$this->assertEquals(['far', 'far'], [$result['next'] ?? NULL, $result['again'] ?? NULL], 'la sieste suivante commence là où un arbre se voit, et n\'en change pas pour celui d\'hier');
		$this->assertEquals([TRUE, FALSE], $result['foot'] ?? NULL, 'au pied d\'une haie, il se lève quand elle se cache');

	}

	/**
	 * L'équipe d'un jour, `crew`, celui qui pousse la brouette, `farmer`, et le tressaut, `antics`, sur un pré plat. `$series` porte, par
	 * série, son espèce, ses semaines de récolte prévues, son statut, sa planche, chacune la sienne par défaut, puis les cultures qui lui
	 * sont associées, chacune son espèce et ses semaines ; sans elle, une carotte se récolte le jour montré.
	 */
	private function run(string $scenario, array $series = [['carotte', []]]): array {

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
				for(const name of ["geometry", "species", "stage", "crop", "fruit", "figure", "avatar"]) {
					modules[name] = await import("file://" + js + name + ".js");
				}

				const read = file => readFileSync(directory + "/" + file);
				const catalog = { species: JSON.parse(read("base/scene/model/species.json")), alias: JSON.parse(read("base/scene/model/alias.json")) };
				const bin = read("base/scene/static/model/models.bin");
				const baked = { index: JSON.parse(read("base/scene/static/model/models.json").toString("utf8")), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };

				const source = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js"].map(file => read(file).toString("utf8")).join("\n");
				// Une culture hors du catalogue écrit son nom sur sa planche
				const canvas = () => ({ getContext: () => ({ measureText: name => ({ width: 40 * name.length }), strokeText: () => {}, fillText: () => {} }) });
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {}, createElement: canvas }, console, clearTimeout, structuredClone });
				const { SceneLoader, SceneCrew, ScenePlanGeometry, MapSceneAntics, MapSceneCrops } = vm.runInContext(source + "\n;({ SceneLoader, SceneCrew, ScenePlanGeometry, MapSceneAntics, MapSceneCrops })", context);

				const addons = { mergeGeometries: utils.mergeGeometries, mergeVertices: utils.mergeVertices, toCreasedNormals: utils.toCreasedNormals };
				const socle = SceneLoader.create({ three: { THREE, addons, sceneBuildModel }, modules, baked, catalog }, ["species.get", "species.woody", "crop.models", "crop.layout", "crop.scatter", "crop.material", "crop.pool", "crop.tint", "crop.ridge", "crop.ridgeGeometry", "crop.placeRidges", "fruit.shapes", "fruit.material", "fruit.place", "fruit.registry", "fruit.harvestedWhole", "fruit.underground", "fruit.picked", "fruit.heap", "stage.timeline", "stage.at", "stage.monday", "stage.week", "figure.assemble", "figure.prop", "figure.pose", "figure.hold"]);

				// Une parcelle de 100 m sur 100, six planches côte à côte, une équipe de trois le 15 juin : le troisième pousse la brouette
				const [lng0, lat0] = [3.1, 45.6];
				const at = (x, n) => [lng0 + x / (111320 * Math.cos(lat0 * Math.PI / 180)), lat0 + n / 110540];
				const rows = [0, 1, 2, 3, 4, 5];
				const series = '.json_encode($series).';
				const plan = {
					version: 2, structure: 1, name: null, season: 2026, center: [lng0, lat0],
					zones: [{ id: 1, name: "Parcelle", area: 10000, coordinates: [at(-50, -50), at(50, -50), at(50, 50), at(-50, 50), at(-50, -50)] }],
					plots: [{ id: 1, name: null, zone: 1, zoneFill: true, mode: "open-field", decorGreenhouse: "straight", length: null, width: null, area: 10000, coordinates: null }],
					beds: rows.map(index => ({ id: index + 1, name: String(index + 1), plot: 1, zoneFill: false, plotFill: false, length: 10, width: 80, alleyWidth: 40 })),
					bedsDrawn: rows.map(index => ({ bed: index + 1, plot: 1, season: 2026, corner: at(-40 + index * 1.2, -30), angle: Math.PI / 2 })),
					layers: [], decor: [], buildings: [], decorAdopted: false, decorReach: { center: [lng0, lat0], distance: 5000 }, terrain: { grass: "tender", soil: "loam" },
					places: series.map(([fqn, weeks, status, bed = null], index) => ({ id: index + 1, bed: bed ?? index + 1, series: index + 1, length: 10 })),
					series: series.map(([fqn, harvestWeeksExpected, status = "open", bed = null, ...associated], index) => ({
						id: index + 1, name: "Série", season: 2026, cycle: "annual", status, start: "2026-03-02", stop: "2026-08-30",
						cultivations: [[fqn, harvestWeeksExpected], ...associated].map(([fqn, harvestWeeksExpected], rank) => ({ id: index + 11 + rank * 10, fqn, plant: fqn ?? "Plante inconnue", color: "#123456", harvestWeeksExpected }))
					})),
					actions: [{ id: 1, fqn: "recolte" }],
					columns: { tasks: ["id", "series", "cultivation", "action", "plannedWeek", "doneWeek", "doneDate", "done", "harvest", "harvestUnit"], harvests: ["date", "series", "cultivation", "quantity", "unit"], crew: ["date", "members"] },
					// La récolte du chou-fleur est une intervention à faire
					tasks: [[1, 3, 13, 1, "2026-W30", null, null, false, null, null]],
					harvests: [["2026-06-15", 1, 11, 12, "kg"], ["2026-07-06", 2, 12, 8, "kg"], ["2026-07-20", 7, 17, 5, "kg"]], crew: [["2026-06-15", 3]]
				};

				const geometry = new ScenePlanGeometry(plan);
				const crew = new SceneCrew(socle, plan, geometry, new THREE.Group(), null, [], [], MapSceneCrops.random);
				const soil = new THREE.MeshToonMaterial();
				const crops = new MapSceneCrops(socle, plan, geometry, new THREE.Group(), null, null, { value: 0 }, soil, soil, 1, false, false);
				const antics = new MapSceneAntics({ THREE, addons, socle, crops, crew, decor: { elements: [] }, geometry, parent: new THREE.Group(), gradientMap: null });

				let day = "2026-06-15";
				crops.render(day, null, null, false);
				crew.staff(day, [15, 16, 17, 18, 19, 20, 21].map(date => "2026-06-" + date), false, 1);

				const farmer = crew.farmers.find(farmer => farmer.on && farmer.barrow !== null);
				const jolt = () => antics.jolts.get(farmer);

				let count = 0;
				let posed = null;

				// La semaine 5 est hors de la saison de la sieste, qui lirait l\'heure du poste
				const play = (working, still = false) => {

					const time = ++count * 1000 / '.self::IMAGES_PER_SECOND.';

					if(working) {
						crew.update(time);
						// Rangée pour un autre outil, la brouette garde sa dernière place
						posed = farmer.barrow?.position.clone() ?? posed;
					}

					antics.frame(still ? 0 : time, day, 5, false, null, null);

				};

				const image = () => play(true);

				// De combien la brouette est au-dessus de la dernière place que l\'équipe lui a donnée
				const lifted = () => farmer.barrow.position.y - posed.y;

				// `seconds` secondes de mode photo, l\'équipe figée
				const freeze = seconds => Array.from({ length: seconds * '.self::IMAGES_PER_SECOND.' }, () => {
					play(false);
					return { lifted: lifted(), tilt: farmer.barrow.rotation.z };
				});

				const until = ready => {
					do {
						image();
					} while(ready() === false && count < 600 * '.self::IMAGES_PER_SECOND.');
				};

				// Une minute de travail de l\'équipe du 15 juin, la date `date` montrée : ce qui tombe de la brouette
				const dropped = date => {

					day = date;
					crops.render(day, null, null, false);
					const colors = new Set();
					let jolts = 0, highest = 0, raised = false;

					for(let i = 0; i < 60 * '.self::IMAGES_PER_SECOND.'; i++) {
						image();
						jolts += (raised === false && lifted() > 1e-9) ? 1 : 0;
						raised = (lifted() > 1e-9);
						highest = Math.max(highest, lifted());
						antics.spills.forEach(({ color }) => colors.add("#" + new THREE.Color(color).getHexString()));
					}

					return { colors: [...colors].sort(), jolts, highest };

				};

				const world = (object, point) => {
					farmer.root.updateWorldMatrix(true, true);
					return object.localToWorld(new THREE.Vector3(...point));
				};

				const axle = () => {
					const wheel = world(farmer.barrow, farmer.barrow.userData.anchors.roue);
					return wheel.y - geometry.height(wheel.x, -wheel.z);
				};

				// Le plus loin que les poings sont des longerons qu\'ils tiennent
				const held = () => Math.max(...farmer.body.arms.map((arm, k) => {
					const end = farmer.barrow.userData.ends[(arm.position.x > 0) ? 1 : 0];
					const shaft = new THREE.Line3(world(farmer.barrow, end.toArray()), world(farmer.barrow, farmer.barrow.userData.anchors.roue));
					const fist = world(arm, farmer.body.fists[k].toArray());
					return shaft.closestPointToPoint(fist, true, new THREE.Vector3()).distanceTo(fist);
				}));

				'.$scenario.'
			})().catch(error => {
				process.stderr.write(String(error.stack));
				process.exit(1);
			});
		';

		return $this->evalNode($script) ?? [];

	}

}
?>

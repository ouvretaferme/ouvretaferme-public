<?php
namespace map;

/**
 * La pose du décor sur le relief (F-relief R4, `static/js/sceneDecor.js`, `static/js/scene.js`) : le clic de pose touche le sol
 * rendu (`MapSceneDecor::pick()`), les plants d'un kit montent chacun avec le sol sous leur pied et l'emprise suit le sol, y compris
 * sous un bâtiment posé au plus haut (`MapSceneDecor::fitGround()`), le tour d'un tracé et celui d'une parcelle choisie se drapent,
 * la grille et la limite se coupent aux triangles du sol (`MapSceneDecor::groundLine()`, `MapSceneRelief::section()`), les
 * poignées d'un tracé se posent à la hauteur du sol (`showHandles()`, `project()`), et une pancarte au plus bas de ses deux poteaux
 * (`MapSceneBoards::frame()`). L'objet qu'on mène reste sous le pointeur, contre une place prise ou refusé sur elle
 * (`MapSceneDecor::lead()`), et deux mares ne se superposent pas. Deux poses d'un même élément importé suivent chacune leur sol sans se déformer l'une l'autre.
 *
 * Éprouvé sous node, avec le vrai modèle cuit, sur un sol qui monte de 10 % vers l'est (grille de 4 m), bombé ou bosselé selon le
 * cas. Sans relief, chaque position est celle d'avant le relief. Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=DecorPoseRelief
 */
class DecorPoseReliefTest extends \Test {

	/**
	 * La pose ouverte sur une parcelle de 100 m de côté, vue de biais, avec les vrais refus. `at` est le pointeur au-dessus d'un point
	 * du sol, `read` ce qu'un élément montre, `sent` les places enregistrées, avant et après.
	 */
	private const HAND = '
		const hand = (shape, rows, beds = []) => {

			const decor = aimed(session(padded(draw(rows, shape))), [120, 120, 120], [0, 0, 0]);
			const sent = [], listeners = new Map();
			let told = null;

			decor.geometry.land = new ScenePlanLand([{ id: 1, points: [[-50, -50], [50, -50], [50, 50], [-50, 50]].map(([x, n]) => ({ x, n })) }]);
			decor.blockers = beds.map(rectangle => ({ rectangle, box: MapSceneDecor.extent(MapSceneDecor.corners(rectangle)) }));
			decor.refusal = MapSceneDecor.prototype.refusal;
			decor.controls.target.set(0, 0, 0);

			Object.assign(decor.canvas, {
				style: {}, setPointerCapture: () => {},
				addEventListener: (type, listener) => listeners.set(type, listener),
				removeEventListener: type => listeners.delete(type)
			});
			Object.assign(decor, {
				tracing: null, tools: {}, refusals: { bed: "refus bed", element: "refus element", outside: "refus outside" },
				tell: (e, text, refused) => { told = refused ? text : null; }, hush: () => { told = null; },
				target: event => ({ person: false, e: decor.elements.findLast(e => MapSceneDecor.footprint(e).pieces.some(({ rectangle }) => ScenePlanGeometry.inside(decor.pick(event), MapSceneDecor.corners(rectangle)))) ?? null }),
				create: () => {}, delete: () => {}, update: (e, before, after) => sent.push([before.p.x, after.p.x].map(x => Math.round(x)))
			});

			const at = (x, n) => {
				const [{ x: clientX, y: clientY }] = decor.project([{ x, n }], decor.canvas.getBoundingClientRect());
				return { clientX, clientY, button: 0, buttons: 0, isPrimary: true, pointerId: 1, pointerType: "mouse", preventDefault() {}, stopImmediatePropagation() {} };
			};
			const read = e => (e === null) ? null : ({ x: Math.round(e.p.x * 100) / 100, n: Math.round(e.p.n * 100) / 100, bad: e.bad, told });

			// Un clic de pose, et le nombre d\'éléments qu\'il ajoute
			const click = (x, n) => {
				const count = decor.elements.length;
				decor.down(at(x, n));
				decor.up(at(x, n));
				return decor.elements.length - count;
			};

			return { decor, read, at, click, sent, fire: (type, event) => listeners.get(type)?.(event) };

		};
	';

	/**
	 * Le point visé par le pointeur est sur le sol rendu sous le rayon, à 1 cm près, sous une vue plongeante comme sous une vue
	 * rasante face à la pente. Sans relief, c'est le point du plan y = 0, comme avant le relief.
	 */
	public function testThePickMeetsTheGround(): void {

		$result = $this->run('
			const gaps = (decor, ground) => {
				let gap = 0, off = 0, missed = 0;
				for(let x = 40; x <= 760; x += 80) {
					for(let y = 40; y <= 560; y += 80) {
						const p = decor.pick({ clientX: x, clientY: y });
						if(p === null) {
							missed++;
							continue;
						}
						const { origin, direction } = decor.ray.ray;
						const t = (p.x - origin.x) / direction.x;
						gap = Math.max(gap, Math.abs(origin.y + t * direction.y - ground(p.x, p.n)));
						off = Math.max(off, Math.abs(-(origin.z + t * direction.z) - p.n));
					}
				}
				return { gap, off, missed };
			};
			const plunging = aimed(draw([], .1), [-60, 80, 70], [20, 2, -10]);
			const grazing = aimed(draw([], .1), [-120, 9, 10], [0, 0, 0]);
			const flat = aimed(draw([], null), [-60, 80, 70], [20, 2, -10]);
			const p = flat.pick({ clientX: 300, clientY: 200 });
			const { origin, direction } = flat.ray.ray;
			const t = -origin.y / direction.y;
			emit({
				plunging: gaps(plunging, (x, n) => .1 * x),
				grazing: gaps(grazing, (x, n) => .1 * x),
				flat: [p.x - (origin.x + t * direction.x), p.n + origin.z + t * direction.z, Object.keys(p)],
				keys: Object.keys(plunging.pick({ clientX: 400, clientY: 300 }))
			});
		');

		foreach(['plunging' => 'plongeante', 'grazing' => 'rasante'] as $view => $label) {
			$this->assertEquals(0, $result[$view]['missed'] ?? NULL, 'sous une vue '.$label.', chaque point visé touche le sol');
			$this->assertTrue(($result[$view]['gap'] ?? 1) < .01, 'sous une vue '.$label.', le point visé est sur le sol rendu à 1 cm près : '.($result[$view]['gap'] ?? 'rien'));
			$this->assertTrue(($result[$view]['off'] ?? 1) < 1e-6, 'sous une vue '.$label.', le point visé est sur le rayon');
		}

		$this->assertEquals([0.0, 0.0, ['x', 'n']], [round($result['flat'][0] ?? 1, 9), round($result['flat'][1] ?? 1, 9), $result['flat'][2] ?? NULL], 'sans relief, le point visé est celui du plan y = 0');
		$this->assertEquals(['x', 'n'], $result['keys'] ?? NULL, 'sur le relief, pick() rend un point du plan, sans hauteur');

	}

	/**
	 * Un bosquet, un verger et un massif tournés et grandis : chaque plant monte d'un seul tenant, son pied à la hauteur du sol sous
	 * lui, le point d'attache de ses feuilles avec lui, et une pose de plus ne cumule rien. Sur un relief plat, aucun sommet ne bouge.
	 */
	public function testKitPlantsStandOnTheGround(): void {

		$result = $this->run('
			const rows = [
				row(1, "bosquet", { coordinates: [40, 20], angle: .7, size: 1.6 }),
				row(2, "verger", { coordinates: [-40, 10], angle: 2.1, size: .8 }),
				row(3, "massif", { coordinates: [10, -30], angle: -1.2, size: 2.2 })
			];
			const decor = draw(rows, .1);
			const measure = e => {
				const geometry = e.root.children[0].geometry;
				const position = geometry.attributes.position;
				const anchor = geometry.attributes.anchor;
				let spread = 0, foot = 0, leaves = 0;
				e.feet.forEach(f => {
					const lifts = [];
					for(let i = f.first; i < f.last; i++) {
						const lift = position.getY(i) - e.plain.kit[i * 3 + 1];
						lifts.push(lift);
						leaves = Math.max(leaves, Math.abs(anchor.getY(i) - e.plain.anchor[i * 3 + 1] - lift));
					}
					spread = Math.max(spread, Math.max(...lifts) - Math.min(...lifts));
					const at = new THREE.Vector3(f.x, lifts[0], f.z).applyMatrix4(e.root.children[0].matrixWorld);
					foot = Math.max(foot, Math.abs(at.y - .1 * at.x));
				});
				return { spread, foot, leaves, blocks: e.feet.length, covered: e.feet.at(-1).last === position.count && e.feet[0].first === 0, printed: print(e) };
			};
			const once = decor.elements.map(e => { e.root.updateMatrixWorld(true); return measure(e); });
			decor.elements.forEach(e => { decor.settle(e); decor.settle(e); e.root.updateMatrixWorld(true); });
			const twice = decor.elements.map(measure);
			const flat = draw(rows, 0).elements.map(print);
			const none = draw(rows, null).elements.map(print);
			emit({ once: once.map(({ printed, ...rest }) => rest), twice: twice.map(({ printed, ...rest }) => rest), same: once.every((m, i) => m.printed === twice[i].printed), flat: flat.every((p, i) => p === none[i]) });
		');

		foreach($result['twice'] ?? [] as $k => $kit) {
			$this->assertTrue($kit['blocks'] > 1 and $kit['covered'], 'le kit '.$k.' a ses plants, et leurs plages couvrent tout son volume');
			$this->assertTrue($kit['spread'] < 1e-5, 'chaque plant du kit '.$k.' monte d\'un seul tenant : '.$kit['spread']);
			$this->assertTrue($kit['foot'] < 1e-3, 'chaque pied du kit '.$k.' est sur le sol : écart '.$kit['foot']);
			$this->assertTrue($kit['leaves'] < 1e-5, 'le point d\'attache des feuilles du kit '.$k.' monte avec son plant : '.$kit['leaves']);
		}

		$this->assertEquals(3, count($result['twice'] ?? []), 'les trois kits se montent');
		$this->assertTrue($result['same'] ?? FALSE, 'deux poses de plus ne cumulent rien');
		$this->assertTrue($result['flat'] ?? FALSE, 'sur un relief plat, aucun sommet d\'un kit ne bouge');

	}

	/**
	 * Un arbre importé posé une, deux ou dix fois sur une pente : le plan s'ouvre, pour un visiteur comme pour qui peut poser, avant
	 * que son fichier soit lu comme après, chaque pose a son pied sur le sol, et aucune ne change la forme des autres ni celle que
	 * montre la vignette.
	 */
	public function testEachPoseOfAnImportedPlantFollowsItsOwnGround(): void {

		$result = $this->run('
			const model = planted();
			const measure = (decor, flat) => {
				const sample = decor.make(row(1, "objet-nature", { def: MapSceneDecor.KITS["objet-nature"], object: 900001 })).geometry;
				return {
					thumbnail: same(sample, shape(flat.elements[0])),
					poses: decor.elements.map((e, i) => {
						const position = shape(e).attributes.position;
						const before = shape(flat.elements[i]).attributes.position;
						const lifts = Array.from({ length: position.count }, (_, k) => position.getY(k) - before.getY(k));
						return { count: position.count, rise: lifts[0], spread: Math.max(...lifts) - Math.min(...lifts), foot: offGround(decor, e, before.array) };
					})
				};
			};
			const cases = [];
			for(const [count, writer] of [[1, true], [2, false], [2, true], [10, false], [10, true]]) {
				const told = { count, writer, error: "aucune", cubes: null, read: null };
				cases.push(told);
				try {
					const [decor, flat] = [bent, null].map(ground => draw(poses(count), ground, { objects: [model] }));
					if(writer) {
						padded(decor);
					}
					told.cubes = measure(decor, flat);
					await arrive(model);
					told.read = measure(decor, flat);
				} catch(error) {
					told.error = error.message;
				}
			}
			emit(cases);
		');

		$this->assertEquals(5, count($result), 'les cinq plans se montent');

		foreach($result as $case) {

			$label = $case['count'].' pose(s) d\'un arbre importé, '.($case['writer'] ? 'pour qui peut poser' : 'pour un visiteur');

			$this->assertEquals('aucune', $case['error'], $label.' : le plan s\'ouvre sur une pente');

			foreach(['cubes' => 12 * 3, 'read' => 24 * 3] as $state => $least) {

				$poses = $case[$state]['poses'] ?? [];
				$when = ($state === 'cubes') ? 'avant la lecture de son fichier' : 'son fichier lu';

				$this->assertEquals($case['count'], count($poses), $label.', '.$when.' : chaque pose se mesure');
				$this->assertTrue($case[$state]['thumbnail'] ?? FALSE, $label.', '.$when.' : la vignette garde la forme à plat');

				foreach($poses as $k => $pose) {
					$this->assertTrue($pose['count'] >= $least, 'la pose '.$k.' a ses sommets : '.$pose['count']);
					$this->assertTrue($pose['spread'] < 1e-5, $label.', '.$when.' : la pose '.$k.' garde sa forme et monte d\'un seul tenant : '.$pose['spread']);
					$this->assertTrue($pose['foot'] < 1e-3, $label.', '.$when.' : le pied de la pose '.$k.' est sur le sol : écart '.$pose['foot']);
				}

			}

			// Un tronc planté loin du milieu de son modèle : chaque pose tournée ailleurs monte d'une autre hauteur
			$rises = array_map(fn($pose) => round($pose['rise'], 3), $case['read']['poses'] ?? []);
			$this->assertEquals($case['count'], count(array_unique($rises)), $label.' : aucune ne prend la pente d\'une autre : '.json_encode($rises));

		}

	}

	/**
	 * Déplacer, tourner, agrandir, poser de nouveau, retirer puis « Annuler » : chaque geste sur une pose laisse les autres comme
	 * elles étaient, et « Annuler » rend la première à sa place et à sa forme.
	 */
	public function testAGestureOnAPoseLeavesTheOthersAlone(): void {

		$result = $this->run('
			const told = { error: "aucune", steps: [] };
			try {
				const model = planted();
				const decor = session(padded(draw(poses(3), bent, { objects: [model] })));
				await arrive(model);

				const [first, ...others] = decor.elements;
				const state = e => print(e) + e.root.matrixWorld.elements.map(value => value.toFixed(5)).join(",");
				const before = state(first);
				const kept = others.map(state);
				const step = (name, act) => {
					act();
					told.steps.push({
						name,
						kept: others.every((e, i) => decor.elements.includes(e) && state(e) === kept[i]),
						changed: first.root === null || state(first) !== before,
						foot: Math.max(...decor.elements.map(e => offGround(decor, e))),
						count: decor.elements.length
					});
				};
				const change = (values, act) => {
					const from = decor.describe(first);
					Object.assign(first, values);
					act.call(decor, first);
					decor.update(first, from, decor.describe(first), true);
				};

				step("déplacer", () => change({ p: { x: 90, n: 70 } }, decor.settle));
				step("tourner", () => change({ angle: 2.4 }, decor.settle));
				step("agrandir", () => change({ size: 1.9 }, decor.build));
				step("poser de nouveau", () => {
					decor.arm("objet-nature", null, null, 900001);
					told.landed = decor.land();
				});
				step("retirer", () => {
					decor.selected = first;
					decor.remove();
				});
				step("annuler", () => decor.cancel());
			} catch(error) {
				told.error = error.message;
			}
			emit(told);
		');

		$this->assertEquals('aucune', $result['error'] ?? NULL, 'aucun geste n\'arrête la pose');
		$this->assertTrue($result['landed'] ?? FALSE, 'une autre pose du même élément se prend à la vignette et se pose');

		$expected = ['déplacer' => [3, TRUE], 'tourner' => [3, TRUE], 'agrandir' => [3, TRUE], 'poser de nouveau' => [4, TRUE], 'retirer' => [3, TRUE], 'annuler' => [3, FALSE]];
		$steps = array_column($result['steps'] ?? [], NULL, 'name');

		$this->assertEquals(array_keys($expected), array_keys($steps), 'chaque geste est joué');

		foreach($steps as $name => $step) {
			$this->assertTrue($step['kept'], $name.' : les autres poses ne bougent pas');
			$this->assertEquals($expected[$name], [$step['count'], $step['changed']], $name.' : le nombre de poses, et la première qui a changé ou est revenue comme avant');
			$this->assertTrue($step['foot'] < 1e-3, $name.' : chaque pied est sur le sol : écart '.$step['foot']);
		}

	}

	/**
	 * Chaque kit du catalogue posé deux fois, tourné et agrandi, éléments importés des trois rangées et bâtiment téléversé compris :
	 * la forme que ses poses partagent est la même sur une pente que sans relief. Seul un plant, dont le sol monte les sommets, prend
	 * sa copie ; sans relief, il partage sa forme comme les autres.
	 */
	public function testASharedShapeIsNeverBent(): void {

		$result = $this->run('
			const told = { error: "aucune", kits: [] };
			try {
				const objects = [planted(), stocked(900002, "water"), stocked(900003, "other")];
				const building = stocked(900004, "building");
				const kits = Object.keys(MapSceneDecor.KITS).filter(kit => MapSceneDecor.KITS[kit].traced !== true && MapSceneDecor.KITS[kit].enclosure !== true);
				const rows = kits.flatMap((kit, k) => [0, 1].map(i => row(2 * k + i + 1, kit, {
					coordinates: [k % 8 * 60 - 200, Math.floor(k / 8) * 80 - 200 + 40 * i], angle: .4 + i, size: 1 + .2 * i, seed: k + 1,
					building: (kit === "batiment") ? 900004 : null,
					object: objects.find(({ family }) => MapSceneDecor.KITS[kit].object === true && MapSceneDecor.KITS[kit].family === family)?.id ?? null
				})));
				const [decor, flat] = [bent, null].map(ground => draw(rows, ground, { objects, buildings: [building] }));

				for(const model of [...objects, building]) {
					await arrive(model);
				}

				// Chaque pose tourne, puis change de taille, comme sous les outils de la feuille de pose
				for(const drawn of [decor, flat]) {
					drawn.elements.forEach(e => {
						e.angle += 1;
						drawn.settle(e);
						e.size *= 1.1;
						drawn.build(e);
					});
				}

				told.kits = kits.map((kit, k) => {
					const pair = ({ elements }) => elements.slice(2 * k, 2 * k + 2);
					const shared = drawn => shape(pair(drawn)[0]) === shape(pair(drawn)[1]);
					return { kit, seated: pair(decor).every(e => e.kit === kit), intact: pair(decor).every((e, i) => same(decor.make(e).geometry, flat.make(pair(flat)[i]).geometry)), flat: shared(flat), slope: shared(decor) };
				});
			} catch(error) {
				told.error = error.message;
			}
			emit(told);
		');

		$this->assertEquals('aucune', $result['error'] ?? NULL, 'le plan s\'ouvre avec deux poses de chaque kit');

		$kits = $result['kits'] ?? [];
		$names = fn(string $key, bool $value) => array_column(array_filter($kits, fn($kit) => $kit[$key] === $value), 'kit');

		$this->assertEquals([], $names('seated', FALSE), 'chaque kit a ses deux poses');
		$this->assertEquals([], $names('intact', FALSE), 'aucune pose sur une pente ne change la forme de son kit');
		$this->assertTrue(count($names('flat', TRUE)) > 20 and array_diff(['batiment', 'objet-eau', 'objet-nature', 'objet-materiel'], $names('flat', TRUE)) === [], 'sans relief, les poses d\'un modèle partagent sa forme : '.json_encode($names('flat', TRUE)));
		$this->assertEquals(['objet-nature'], array_values(array_diff($names('flat', TRUE), $names('slope', TRUE))), 'sur le relief, seul l\'élément importé de la rangée Nature prend une copie par pose');

	}

	/**
	 * Le fichier d'un arbre importé arrive après l'ouverture du plan : ses trois poses quittent leur cube gris, et chaque copie se
	 * libère quand sa pose se refait ou part, sans emporter la forme commune. Sans relief, une pose qui part ne libère rien.
	 */
	public function testTheCopyOfAPoseLeavesWithIt(): void {

		$result = $this->run('
			const told = { error: "aucune" };
			try {
				const model = planted();
				const life = async ground => {
					const freed = new Set();
					const watch = geometry => {
						geometry.addEventListener("dispose", () => freed.add(geometry));
						return geometry;
					};
					const count = list => list.filter(geometry => freed.has(geometry)).length;
					const decor = draw(poses(3), ground, { objects: [model] });
					const watched = () => [...new Set([decor.objectGeometry(900001), ...decor.elements.filter(e => e.root !== null).map(shape)])].map(watch);
					const cubes = watched();

					await arrive(model);
					const read = watched();
					const arrived = { cubes: count(cubes), read: count(read), vertices: decor.elements.map(e => shape(e).attributes.position.count) };

					const [first, second] = decor.elements;
					const [gone, old] = [shape(first), shape(second)];
					decor.drop(first);
					const dropped = [count(read), freed.has(gone)];
					decor.build(second);
					const rebuilt = [count(read), freed.has(old), freed.has(shape(second))];
					const last = watched();
					decor.dispose();
					return { shapes: [cubes.length, read.length], arrived, dropped, rebuilt, closed: last.length - count(last) };
				};
				told.slope = await life(bent);
				told.flat = await life(null);
			} catch(error) {
				told.error = error.message;
			}
			emit(told);
		');

		$this->assertEquals('aucune', $result['error'] ?? NULL, 'le fichier arrive après l\'ouverture du plan, et ses poses se refont');

		foreach(['slope' => 'sur une pente', 'flat' => 'sans relief'] as $case => $label) {
			$vertices = $result[$case]['arrived']['vertices'] ?? [];
			$this->assertTrue(count($vertices) === 3 and min($vertices) > 12 * 3, $label.', les trois poses quittent leur cube : '.json_encode($vertices));
			$this->assertEquals(0, $result[$case]['closed'] ?? NULL, $label.', la scène fermée ne garde aucune forme');
		}

		$this->assertEquals([4, 4], $result['slope']['shapes'] ?? NULL, 'sur une pente, trois copies et la forme commune');
		$this->assertEquals([4, 0], [$result['slope']['arrived']['cubes'] ?? NULL, $result['slope']['arrived']['read'] ?? NULL], 'le fichier lu, les cubes se libèrent et rien d\'autre');
		$this->assertEquals([1, TRUE], $result['slope']['dropped'] ?? NULL, 'une pose qui part libère sa copie, et elle seule');
		$this->assertEquals([2, TRUE, FALSE], $result['slope']['rebuilt'] ?? NULL, 'une pose refaite libère la copie d\'avant et garde la neuve');

		$this->assertEquals([1, 1], $result['flat']['shapes'] ?? NULL, 'sans relief, une seule forme pour les trois poses');
		$this->assertEquals([[0, FALSE], [0, FALSE, FALSE]], [$result['flat']['dropped'] ?? NULL, $result['flat']['rebuilt'] ?? NULL], 'sans relief, une pose qui part ou se refait ne libère rien');

	}

	/**
	 * Sur un sol bombé qui monte de 10 % vers l'est, l'emprise d'un hangar posé au plus haut, celle d'un objet tourné, les carrés de
	 * pied d'un kit et le tour d'un chemin restent au-dessus du sol de leur levée, à chaque sommet comme au milieu de chaque case du
	 * carreau. Sans relief, l'emprise reste un carreau d'une case à .12.
	 */
	public function testPadsLieOnTheGround(): void {

		$result = $this->run('
			const rows = [
				row(1, "hangar", { coordinates: [0, 0], angle: .5 }),
				row(2, "tracteur", { coordinates: [-30, 15], angle: 1.1, size: 1.5 }),
				row(3, "bosquet", { coordinates: [40, 20], angle: .7, size: 1.6 }),
				row(4, "chemin", { width: 2, trace: [[-30, -20], [0, -25], [30, -20]] })
			];
			const ground = (x, n) => .1 * x + .002 * n * n;
			const decor = padded(draw(rows, ground));
			decor.elements.forEach(e => decor.settle(e));
			const measure = e => {
				e.root.updateMatrixWorld(true);
				const out = [];
				// Le tour d\'un tracé se lit le long de ses segments, que le nuanceur élargit ; une autre emprise, sur son carreau
				const stroke = e.pad.geometry.attributes.start;
				if(stroke !== undefined) {
					const { end } = e.pad.geometry.attributes, heights = [];
					for(let i = 0; i < stroke.count; i++) {
						const [a, b] = [stroke, end].map(attribute => new THREE.Vector3().fromBufferAttribute(attribute, i).applyMatrix4(e.pad.matrixWorld));
						for(let k = 0; k <= 10; k++) {
							const p = a.clone().lerp(b, k / 10);
							heights.push(p.y - decor.geometry.relief.height(p.x, -p.z));
						}
					}
					out.push({ low: Math.min(...heights), high: Math.max(...heights), triangles: stroke.count * 2 });
				} else {
					const mesh = e.pad;
					const position = mesh.geometry.attributes.position;
					const index = mesh.geometry.index;
					const v = new THREE.Vector3();
					const world = i => v.fromBufferAttribute(position, i).applyMatrix4(mesh.matrixWorld).clone();
					const above = p => p.y - decor.geometry.relief.height(p.x, -p.z);
					let low = Infinity, high = -Infinity;
					for(let i = 0; i < position.count; i++) {
						low = Math.min(low, above(world(i)));
						high = Math.max(high, above(world(i)));
					}
					const triangles = (index === null) ? position.count / 3 : index.count / 3;
					for(let t = 0; t < triangles; t++) {
						const [a, b, c] = [0, 1, 2].map(k => world((index === null) ? t * 3 + k : index.getX(t * 3 + k)));
						const middle = a.add(b).add(c).divideScalar(3);
						low = Math.min(low, above(middle));
						high = Math.max(high, above(middle));
					}
					out.push({ low, high, triangles });
				}
				return { kit: e.kit, pieces: out, root: e.root.position.y - decor.geometry.relief.height(e.p.x, e.p.n) };
			};
			const none = padded(draw(rows, null));
			const rectangle = none.elements[0].pad.geometry.attributes.position;
			emit({
				pads: decor.elements.map(measure),
				flat: { count: rectangle.count, heights: [...new Set(Array.from({ length: rectangle.count }, (_, i) => rectangle.getY(i)))] }
			});
		');

		$this->assertEquals(4, count($result['pads'] ?? []), 'les quatre éléments ont leur emprise');
		$this->assertTrue(($result['pads'][0]['root'] ?? 0) > .3, 'le hangar est posé au plus haut du sol, au-dessus du sol sous son centre : '.($result['pads'][0]['root'] ?? 'rien'));
		$this->assertTrue(($result['pads'][0]['pieces'][0]['triangles'] ?? 0) > 2, 'l\'emprise du hangar se coupe au pas du sol');

		foreach($result['pads'] ?? [] as $pad) {
			foreach($pad['pieces'] as $piece) {
				$this->assertTrue($piece['low'] > .035 and $piece['high'] < .2, 'l\'emprise du '.$pad['kit'].' reste au-dessus du sol de sa levée, au milieu de chaque case comme à chaque sommet : de '.$piece['low'].' à '.$piece['high']);
			}
		}

		$this->assertEquals(['count' => 4, 'heights' => [0.12]], ['count' => $result['flat']['count'] ?? NULL, 'heights' => array_map(fn($h) => round($h, 6), $result['flat']['heights'] ?? [])], 'sans relief, l\'emprise reste un carreau d\'une case à .12');

	}

	/**
	 * Sur un sol bosselé, chaque segment de la grille, de la grille fine et de la limite passe à sa levée au-dessus du sol en
	 * son milieu, comme à ses deux bouts : il reste dans un triangle du sol. Sans relief, les lignes sont celles d'avant le relief.
	 */
	public function testLinesStayAboveTheGround(): void {

		$result = $this->run('
			const noise = (x, n) => .1 * x + .4 * (Math.abs(Math.sin(x * 12.9898 + n * 78.233) * 43758.5453) % 1 - .5);
			const check = (decor, geometry, lift) => {
				const position = geometry.attributes.position;
				let gap = 0;
				for(let i = 0; i < position.count; i += 2) {
					const x = (position.getX(i) + position.getX(i + 1)) / 2;
					const z = (position.getZ(i) + position.getZ(i + 1)) / 2;
					const y = (position.getY(i) + position.getY(i + 1)) / 2;
					for(const k of [i, i + 1]) {
						gap = Math.max(gap, Math.abs(position.getY(k) - decor.geometry.relief.height(position.getX(k), -position.getZ(k)) - lift));
					}
					gap = Math.max(gap, Math.abs(y - decor.geometry.relief.height(x, -z) - lift));
				}
				return { gap, segments: position.count / 2 };
			};
			const bounds = { x0: -20, x1: 20, n0: -15, n1: 15 };
			const island = { id: 1 };
			const lines = slope => {
				const decor = draw([], slope);
				decor.islandOf = p => (Math.hypot(p.x, p.n) > 14) ? null : island;
				const [nodes, fine] = [5, 1].map(step => decor.gridNodes(bounds, step));
				return { decor, grid: decor.gridLines(nodes), fine: decor.gridLines(fine), limit: decor.limitLines(nodes) };
			};
			const bumpy = lines(noise);
			const none = lines(null);
			// Les lignes d\'avant le relief, à plat : deux points par segment, à leur levée
			const before = (geometry, lift) => Array.from(geometry.attributes.position.array).every((value, k) => (k % 3 !== 1) || Math.abs(value - lift) < 1e-6);
			emit({
				grid: check(bumpy.decor, bumpy.grid, MapSceneDecor.GRID_LIFT),
				fine: check(bumpy.decor, bumpy.fine, MapSceneDecor.GRID_LIFT),
				limit: check(bumpy.decor, bumpy.limit, MapSceneDecor.LIMIT_LIFT),
				flat: [none.grid.attributes.position.count, bumpy.grid.attributes.position.count, before(none.grid, MapSceneDecor.GRID_LIFT), before(none.limit, MapSceneDecor.LIMIT_LIFT), none.limit.attributes.position.count, bumpy.limit.attributes.position.count]
			});
		');

		foreach(['grid' => 'la grille', 'fine' => 'la grille fine', 'limit' => 'la limite'] as $line => $label) {
			$this->assertTrue(($result[$line]['segments'] ?? 0) > 0, $label.' a des segments');
			$this->assertTrue(($result[$line]['gap'] ?? 1) < 1e-4, $label.' passe à sa levée au-dessus du sol, en son milieu comme à ses bouts : écart '.($result[$line]['gap'] ?? 'rien'));
		}

		[$noneGrid, $bumpyGrid, $gridFlat, $limitFlat, $noneLimit, $bumpyLimit] = $result['flat'] ?? [0, 0, FALSE, FALSE, 0, 0];

		$this->assertTrue($gridFlat and $limitFlat, 'sans relief, chaque ligne reste à sa levée');
		$this->assertTrue($bumpyGrid > $noneGrid and $bumpyGrid <= 4 * $noneGrid, 'sur le relief, la grille se coupe sans quadrupler : '.$noneGrid.' sommets à plat, '.$bumpyGrid.' sur le relief');
		$this->assertTrue($bumpyLimit > $noneLimit, 'sur le relief, la limite se coupe aussi');

	}

	/**
	 * Une mare creuse le sol sous la grille déjà tracée : la grille et la limite s'abaissent avec lui, puis remontent quand
	 * la mare part ou se retire. Avant la feuille de pose, la grille n'existe pas et le creux se
	 * fait sans elle.
	 */
	public function testTheGridFollowsACarve(): void {

		$result = $this->run('
			const decor = draw([row(1, "mare", { coordinates: [30, 0] })], .1);
			const [mare] = decor.elements;
			const relief = decor.geometry.relief;
			const unborn = (decor.grid === null);

			decor.islandOf = p => (Math.abs(p.n) > 18 || p.x < -18 || p.x > 78) ? null : { id: 1 };
			const nodes = decor.gridNodes({ x0: -20, x1: 80, n0: -20, n1: 20 }, 5);
			decor.grid = new THREE.LineSegments(decor.gridLines(nodes));
			decor.grid.add(new THREE.LineSegments(decor.limitLines(nodes)));

			// Le plus grand écart à la levée, ligne par ligne
			const gap = () => [decor.grid, ...decor.grid.children].map((line, k) => {
				const position = line.geometry.attributes.position;
				let worst = 0;
				for(let i = 0; i < position.count; i++) {
					worst = Math.max(worst, Math.abs(position.getY(i) - relief.height(position.getX(i), -position.getZ(i)) - ((k === 0) ? MapSceneDecor.GRID_LIFT : MapSceneDecor.LIMIT_LIFT)));
				}
				return worst;
			});
			mare.p = { x: 60, n: 0 };
			decor.settle(mare);
			const moved = { gap: gap(), deep: .1 * 60 - relief.height(60, 0) };
			decor.drop(mare);
			emit({ unborn, moved, dropped: gap() });
		');

		$this->assertTrue($result['unborn'] ?? FALSE, 'avant la feuille de pose, la grille est nulle et le creux se fait sans elle');
		$this->assertTrue(($result['moved']['deep'] ?? -1) > 0, 'la mare déplacée creuse le sol sous elle : '.($result['moved']['deep'] ?? 'rien'));

		foreach(['moved' => 'la mare déplacée', 'dropped' => 'la mare retirée'] as $key => $label) {
			$gaps = ($key === 'moved') ? ($result['moved']['gap'] ?? []) : ($result['dropped'] ?? []);
			$this->assertEquals(2, count($gaps), $label.' : la grille et la limite se mesurent');
			$this->assertTrue($gaps !== [] and max($gaps) < 1e-4, $label.' : la grille et la limite restent à leur levée au-dessus du sol : '.json_encode($gaps));
		}

	}

	/**
	 * Les poignées d'un tracé se posent à la hauteur du sol sous leur point, et `project()` en rend la place à l'écran : la pastille
	 * qui retire un point revient de l'écran à la profondeur du sol.
	 */
	public function testHandlesStandOnTheGround(): void {

		$result = $this->run('
			const decor = aimed(draw([], .1), [-60, 80, 70], [20, 2, -10]);
			const points = [{ x: -20, n: 5 }, { x: 10, n: -5 }, { x: 35, n: 12 }];
			const box = decor.canvas.getBoundingClientRect();
			const screen = decor.project(points, box);
			const back = screen.map(at => decor.unproject(at, box));
			decor.active = true;
			decor.tracing = { e: { bad: null, def: {} }, points, kept: points.length, cursor: null, freehand: null };
			decor.point = null;
			decor.handles = [];
			decor.tools = {};
			decor.unpoint = { visible: false, position: new THREE.Vector3() };
			decor.ending = { visible: false, position: new THREE.Vector3() };
			decor.handle = () => ({ position: new THREE.Vector3(), visible: false, element: { dataset: {}, classList: { toggle: () => {} } } });
			decor.showHandles();
			emit({
				back: Math.max(...back.map((v, i) => Math.hypot(v.x - points[i].x, v.y - .1 * points[i].x, v.z + points[i].n))),
				handles: Math.max(...decor.handles.filter(h => h.visible).map(h => Math.abs(h.position.y - .1 * h.position.x))),
				shown: decor.handles.filter(h => h.visible).length
			});
		');

		$this->assertTrue(($result['back'] ?? 1) < 1e-3, 'la place à l\'écran d\'un point est celle du sol sous lui : écart '.($result['back'] ?? 'rien'));
		$this->assertEquals(3, $result['shown'] ?? NULL, 'les trois points du tracé ont leur poignée');
		$this->assertTrue(($result['handles'] ?? 1) < 1e-6, 'chaque poignée est à la hauteur du sol sous son point');

	}

	/**
	 * Le tour d'une parcelle choisie, en coordonnées de la scène, se drape : chacun de ses sommets est à sa levée au-dessus du sol.
	 */
	public function testTheChosenOutlineDrapes(): void {

		$result = $this->run('
			const decor = padded(draw([], .1));
			decor.outline = MapSceneStroke.mesh(THREE, decor.pads.allowedLine, 5);
			decor.outlined = null;
			decor.loopOf = () => [{ x: -20, n: -10 }, { x: 30, n: -10 }, { x: 30, n: 15 }, { x: -20, n: 15 }];
			decor.refresh = () => {};
			decor.reveal = () => {};
			decor.choose({ id: 1 });
			const { start, end } = decor.outline.geometry.attributes;
			const lifts = [start, end].flatMap(position => Array.from({ length: position.count }, (_, i) => position.getY(i) - .1 * position.getX(i)));
			emit({ segments: start.count, low: Math.min(...lifts), high: Math.max(...lifts) });
		');

		$this->assertTrue(($result['segments'] ?? 0) >= 8, 'le tour a ses quatre côtés, et leur cerne');
		$this->assertEquals([0.06, 0.06], [round($result['low'] ?? 0, 4), round($result['high'] ?? 0, 4)], 'le trait du tour est à .06 au-dessus du sol');

	}

	/**
	 * Une pancarte, tournée vers la caméra et grandie avec le recul, se pose au plus bas du sol sous ses deux poteaux ; sans relief,
	 * à 0.
	 */
	public function testTheBoardStandsOnItsLowerPost(): void {

		$result = $this->run('
			const camera = new THREE.OrthographicCamera(-50, 50, 37.5, -37.5, .1, 2000);
			camera.position.set(-60, 80, 70);
			camera.zoom = .5;
			const controls = { target: new THREE.Vector3(20, 0, -10) };
			const posts = (slope, turned) => {
				const plan = geometry(slope);
				const board = new THREE.Object3D();
				board.position.set(12, 0, 4);
				const boards = { boards: [{ board, base: { x: 12, n: -4 } }], ground: plan };
				MapSceneBoards.prototype.frame.call(boards, camera, controls);
				if(turned) {
					camera.position.set(70, 80, 60);
					MapSceneBoards.prototype.frame.call(boards, camera, controls);
				}
				board.updateMatrixWorld(true);
				const feet = [-1, 1].map(side => new THREE.Vector3(side * MapSceneBoards.POST, 0, 0).applyMatrix4(board.matrixWorld));
				return { y: board.position.y, feet: feet.map(foot => foot.y - plan.height(foot.x, -foot.z)) };
			};
			emit({ slope: posts(.1, false), turned: posts(.1, true), none: posts(null, false) });
		');

		foreach(['slope' => 'tournée vers la caméra', 'turned' => 'après un tour de la caméra'] as $case => $label) {
			$feet = $result[$case]['feet'] ?? [1, 1];
			$this->assertTrue(abs(max($feet)) < 1e-6 and min($feet) < -.1, 'une pancarte '.$label.' se pose sur son poteau le plus bas, l\'autre dans le sol : '.json_encode($feet));
		}

		$this->assertEquals(0, $result['none']['y'] ?? NULL, 'sans relief, une pancarte reste à 0');

	}

	/**
	 * Un objet mené au-dessus d'une place prise glisse au contact tant que le pointeur est à une demi-cible de lui, puis passe sous le
	 * pointeur, refusé avec sa raison, et le clic n'y pose rien. Il ne reprend le contact que quand le pointeur revient sur lui. De
	 * même pour un objet posé qu'on tire, tourné, sur le relief, et au bord du terrain permis.
	 */
	public function testAnObjectStaysUnderThePointer(): void {

		$result = $this->run(self::HAND.'
			// Une planche de 30 m sur 40, dont le bord ouest est à x = 20
			const bed = { origin: { x: 20, n: -20 }, w: { x: 1, n: 0 }, u: { x: 0, n: 1 }, width: 30, length: 40 };

			const carried = shape => {
				const { decor, read, at, click } = hand(shape, [], [bed]);
				decor.arm("caisses", null);
				const over = x => { decor.hover(at(x, 0)); return read(decor.armed); };
				const steps = { free: over(10), held: over(21), away: over(28) };
				steps.landed = click(28, 0);
				steps.back = over(21);
				steps.on = over(19.6);
				steps.beyond = over(60);
				steps.outside = over(170);
				over(10);
				over(19.6);
				steps.posed = click(19.6, 0);
				steps.count = decor.elements.length;
				return steps;
			};

			// Un hangar tourné, pris par son centre et lâché au-dessus de la planche, puis à côté d\'elle
			const dragged = (shape, stops) => {
				const { decor, read, at, sent, fire } = hand(shape, [row(1, "hangar", { coordinates: [-10, 0], angle: .5 })], [bed]);
				const [e] = decor.elements;
				decor.down(at(-10, 0));
				const steps = stops.map(x => { fire("pointermove", at(x, 0)); return read(e); });
				fire("pointerup", at(stops.at(-1), 0));
				return { steps, end: read(e), sent };
			};

			// Le pointeur tremble d\'un pixel de part et d\'autre de la limite : l\'objet change de place une fois au plus
			const along = () => {
				const { decor, read, at } = hand(null, [], [bed]);
				decor.arm("caisses", null);
				decor.hover(at(10, 0));
				let x = 20;
				do {
					x += .05;
					decor.hover(at(x, 0));
				} while(read(decor.armed).bad === null && x < 40);
				const seen = [];
				for(let i = 0; i < 20; i++) {
					decor.hover(at(x + ((i % 2 === 0) ? -.15 : .15), i * .4));
					seen.push(read(decor.armed).bad);
				}
				return { x, seen: [...new Set(seen)] };
			};

			// Le pointeur sur la cime d\'un chêne arrêté au bord sud de la planche, huit mètres au-delà de son tronc
			const crowned = () => {
				const { decor, read, at } = hand(null, [], [bed]);
				decor.arm("chene", null);
				decor.hover(at(35, -35));
				decor.hover(at(27, -13));
				return read(decor.armed);
			};

			// Un objet rendu au catalogue pendant qu\'il était refusé, puis un autre pris au-dessus de la planche, sans place permise encore
			const again = () => {
				const { decor, read, at } = hand(null, [], [bed]);
				decor.arm("caisses", null);
				decor.hover(at(10, 0));
				decor.hover(at(28, 0));
				decor.disarm();
				decor.controls.target.set(30, 0, 0);
				decor.arm("caisses", null);
				decor.hover(at(19.6, 0));
				return read(decor.armed);
			};

			emit({
				crowned: crowned(), again: again(),
				flat: carried(null), slope: carried(.1),
				drag: dragged(null, [-5, 0, 35]), dragSlope: dragged(.1, [-5, 0, 35]), dragOut: dragged(null, [-5, 0, 35, 70]),
				along: along()
			});
		');

		foreach(['flat' => 'à plat', 'slope' => 'sur le relief'] as $case => $label) {

			$steps = $result[$case] ?? [];

			$this->assertEquals([10, NULL], [$steps['free']['x'] ?? NULL, $steps['free']['bad'] ?? NULL], $label.' : sur une place libre, l\'objet est sous le pointeur');
			$this->assertTrue(isset($steps['held']) and $steps['held']['bad'] === NULL and $steps['held']['x'] > 17 and $steps['held']['x'] < 20, $label.' : à un mètre de lui, le pointeur le garde contre la planche : '.json_encode($steps['held'] ?? NULL));
			$this->assertEquals(['x' => 28, 'n' => 0, 'bad' => 'bed', 'told' => 'refus bed'], $steps['away'] ?? NULL, $label.' : plus loin, il est sous le pointeur, refusé, et dit pourquoi');
			$this->assertEquals(0, $steps['landed'] ?? NULL, $label.' : le clic n\'y pose rien');
			$this->assertEquals('bed', $steps['back']['bad'] ?? NULL, $label.' : le pointeur revenu à la limite ne le fait pas ressauter');
			$this->assertTrue(isset($steps['held'], $steps['on']) and abs($steps['on']['x'] - $steps['held']['x']) < .05 and $steps['on']['bad'] === NULL and $steps['on']['told'] === NULL, $label.' : revenu sur lui, il reprend le contact, à trois centimètres près, sans un mot : '.json_encode($steps['on'] ?? NULL));
			$this->assertEquals([60, NULL], [$steps['beyond']['x'] ?? NULL, $steps['beyond']['bad'] ?? NULL], $label.' : passé la planche, il se pose de nouveau sous le pointeur');
			$this->assertEquals([170, 'refus outside'], [$steps['outside']['x'] ?? NULL, $steps['outside']['told'] ?? NULL], $label.' : loin des parcelles, le refus dit la distance');
			$this->assertEquals([1, 1], [$steps['posed'] ?? NULL, $steps['count'] ?? NULL], $label.' : au contact, le clic pose');

		}

		foreach(['drag' => 'à plat', 'dragSlope' => 'sur le relief'] as $case => $label) {

			['steps' => $steps, 'end' => $end, 'sent' => $sent] = ($result[$case] ?? []) + ['steps' => [[], [], []], 'end' => [], 'sent' => []];

			$this->assertEquals([35, 'bed', 'refus bed'], [$steps[2]['x'] ?? NULL, $steps[2]['bad'] ?? NULL, $steps[2]['told'] ?? NULL], $label.' : un hangar tiré sur la planche reste sous le pointeur, refusé');
			$this->assertEquals([0, NULL], [$end['x'] ?? NULL, $end['bad'] ?? NULL], $label.' : lâché là, il revient à sa dernière place permise');
			$this->assertEquals([[-10, 0]], $sent, $label.' : cette place s\'enregistre une fois, depuis celle d\'avant');

		}

		$this->assertEquals([[-10, 70]], $result['dragOut']['sent'] ?? NULL, 'tiré par-dessus la planche, il se pose de l\'autre côté');
		$this->assertTrue(isset($result['crowned']) and $result['crowned']['bad'] === NULL and $result['crowned']['n'] < -20, 'le pointeur sur la cime d\'un arbre le garde au contact : '.json_encode($result['crowned'] ?? NULL));
		$this->assertEquals([20, 'bed'], [$result['again']['x'] ?? NULL, $result['again']['bad'] ?? NULL], 'un objet qui n\'a pas encore eu de place permise est sous le pointeur, refusé, sans reprendre le contact du précédent');
		$this->assertTrue(($result['along']['x'] ?? 40) < 30, 'la limite est à une demi-cible de l\'objet');
		$this->assertEquals(['bed'], $result['along']['seen'] ?? NULL, 'le pointeur qui longe la limite ne fait pas clignoter le refus');

	}

	/**
	 * Une mare ne se pose pas sur une autre, un cours d'eau y arrive. Deux mares déjà superposées restent permises à leur place, se
	 * choisissent, se tournent, se rapetissent et se retirent, et ne se refusent que menées l'une sur l'autre. L'élément resté sous
	 * celle qu'on mène ne se refuse pas.
	 */
	public function testTwoPondsDoNotOverlap(): void {

		$result = $this->run(self::HAND.'
			const pond = (id, x) => row(id, "mare", { coordinates: [x, 0] });

			const armed = shape => {
				const { decor, read, at, click } = hand(shape, [pond(1, 0)]);
				decor.arm("mare", null);
				decor.hover(at(0, 0));
				return { ...read(decor.armed), landed: click(0, 0), free: click(40, 0) };
			};

			const stacked = shape => {
				const { decor, read, at, sent, fire } = hand(shape, [pond(1, 0), pond(2, 1)]);
				const [, e] = decor.elements;
				const drag = stops => {
					decor.down(at(e.p.x, 0));
					const steps = stops.map(x => { fire("pointermove", at(x, 0)); return read(e); });
					fire("pointerup", at(stops.at(-1), 0));
					return steps;
				};
				decor.elements.forEach(other => decor.settle(other));
				const told = { opened: decor.elements.map(other => other.bad) };
				decor.down(at(1, 0));
				fire("pointerup", at(1, 0));
				told.chosen = decor.selected === e;
				told.over = drag([-1]).at(-1).bad;
				told.back = [e.p.x, e.bad, sent.length];
				told.apart = drag([40]).at(-1).bad;
				told.moved = [...sent];
				told.again = drag([-3]).at(-1).bad;
				told.kept = [e.p.x, e.bad];
				decor.selected = e;
				decor.remove();
				told.left = decor.elements.length;
				return told;
			};

			// Une mare menée en rouge sur un hangar, dont elle creuse le sol : `under` est le refus du hangar resté en place
			const over = () => {
				const { decor, at, fire } = hand(.1, [pond(1, -20), row(2, "hangar", { coordinates: [15, 0] })]);
				const [e, shed] = decor.elements;
				decor.down(at(-20, 0));
				fire("pointermove", at(15, 0));
				const led = { bad: e.bad, under: shed.bad };
				fire("pointerup", at(15, 0));
				return led;
			};

			// Un outil change la mare choisie : son angle, sa taille et le nombre d\'écritures au relâché
			const tooled = (x, change) => {
				const listeners = new Map();
				context.window.addEventListener = (type, listener) => listeners.set(type, listener);
				context.window.removeEventListener = type => listeners.delete(type);
				const { decor, at, sent } = hand(null, [pond(1, 0), pond(2, x)]);
				const [e] = decor.elements;
				decor.elements.forEach(other => decor.settle(other));
				decor.selected = e;
				decor.gesture(at(0, 0), item => { change(item); decor.build(item); return () => ""; });
				listeners.get("pointermove")(at(2, 2));
				listeners.get("pointerup")();
				return [Math.round(e.angle * 10) / 10, e.size, e.bad, sent.length];
			};

			const { decor } = hand(null, [pond(1, 0), row(2, "cours-eau", { coordinates: [-30, 0], trace: [[-30, 0], [0, 0]], width: 2 })]);
			const stream = decor.elements[1];
			decor.held = { e: stream };

			emit({ flat: armed(null), slope: armed(.1), stacked: stacked(null), stackedSlope: stacked(.1), stream: [stream?.kit, decor.refusal(stream)], over: over(),
				turned: tooled(1, e => { e.angle = .3; }), shrunk: tooled(1, e => { e.size = .8; }), grown: tooled(14, e => { e.size = 3; })
			});
		');

		foreach(['flat' => 'à plat', 'slope' => 'sur le relief'] as $case => $label) {
			$this->assertEquals([0, 'element', 'refus element', 0, 1], array_map(fn($key) => $result[$case][$key] ?? NULL, ['x', 'bad', 'told', 'landed', 'free']), $label.' : une mare sur une autre est refusée et ne se pose pas, à côté elle se pose');
		}

		foreach(['stacked' => 'à plat', 'stackedSlope' => 'sur le relief'] as $case => $label) {

			$told = $result[$case] ?? [];

			$this->assertEquals([NULL, NULL], $told['opened'] ?? NULL, $label.' : deux mares superposées ne sont pas refusées à l\'ouverture');
			$this->assertTrue($told['chosen'] ?? FALSE, $label.' : celle du dessus se choisit');
			$this->assertEquals('element', $told['over'] ?? NULL, $label.' : tirée sur l\'autre, elle est refusée');
			$this->assertEquals([1, NULL, 0], $told['back'] ?? NULL, $label.' : lâchée là, elle revient à sa place, sans rien enregistrer');
			$this->assertTrue(array_key_exists('apart', $told) and $told['apart'] === NULL, $label.' : tirée à côté, elle est permise');
			$this->assertEquals([[1, 40]], $told['moved'] ?? NULL, $label.' : et s\'enregistre');
			$this->assertEquals('element', $told['again'] ?? NULL, $label.' : ramenée sur l\'autre, elle est refusée');
			$this->assertEquals([40, NULL], $told['kept'] ?? NULL, $label.' : et garde sa place d\'à côté');
			$this->assertEquals(1, $told['left'] ?? NULL, $label.' : elle se retire');

		}

		$this->assertEquals(['cours-eau', NULL], $result['stream'] ?? NULL, 'un cours d\'eau arrive dans une mare');
		$this->assertEquals(['bad' => 'element', 'under' => NULL], $result['over'] ?? NULL, 'une mare tirée sur un hangar est refusée, le hangar ne l\'est pas');
		$this->assertEquals([[.3, 1, NULL, 1], [0, .8, NULL, 1]], [$result['turned'] ?? NULL, $result['shrunk'] ?? NULL], 'une mare déjà superposée se tourne et se rapetisse sur place');
		$this->assertEquals([0, 1, NULL, 0], $result['grown'] ?? NULL, 'agrandie jusque sur sa voisine, une mare garde sa taille');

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
				const { sceneUploadBake, sceneUploadRules } = await import("file://" + directory + "/base/scene/upload/upload.mjs");

				const load = file => readFileSync(directory + "/" + file);
				const bin = load("base/scene/static/model/models.bin");
				const baked = { index: JSON.parse(load("base/scene/static/model/models.json").toString("utf8")), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const figure = sceneCreateFigure(THREE, addons, sceneCreateGeometry(THREE, addons), sceneBuildModel);

				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				// Les poignées lisent la taille d\'une cible sur la feuille de pose
				const reads = new Map();
				const SceneLoader = { read: url => new Promise(resolve => reads.set(url, [...(reads.get(url) ?? []), resolve])) };
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {} }, console, clearTimeout, queueMicrotask, SceneLoader, getComputedStyle: () => ({ getPropertyValue: () => "40", left: "12" }) });
				// Un nom global se lit hors du moteur dans un contexte `vm`, bien plus lentement : `pick()` lit `Math` à chaque hauteur du sol,
				// un demi-million de fois par point visé. Déclaré par le script, il se lit comme dans une page
				const { MapSceneDecor, MapSceneStroke, MapSceneRelief, MapSceneBoards, ScenePlanGeometry, ScenePlanLand } = vm.runInContext("const { Math } = globalThis;\n" + source + "\n;({ MapSceneDecor, MapSceneStroke, MapSceneRelief, MapSceneBoards, ScenePlanGeometry, ScenePlanLand })", context);

				// Le sol rendu, une grille de 4 m sur 2 km : `shape` est la pente vers l\'est, ou la hauteur de chaque sommet
				const geometry = shape => {
					let relief = null;
					if(shape !== null) {
						const at = (typeof shape === "function") ? shape : (x => shape * x);
						relief = Object.create(MapSceneRelief.prototype);
						relief.xs = Array.from({ length: 501 }, (_, i) => -1000 + 4 * i);
						relief.ns = relief.xs.slice();
						relief.heights = new Float32Array(501 * 501);
						relief.ns.forEach((n, j) => relief.xs.forEach((x, i) => { relief.heights[j * 501 + i] = at(x, n); }));
						relief.raw = relief.heights.slice();
						relief.carves = new Map();
						relief.base = 0;
						relief.surface = new THREE.BufferGeometry();
						relief.surface.setAttribute("position", new THREE.BufferAttribute(Float32Array.from({ length: 501 * 501 * 3 }, (_, k) => (k % 3 === 1) ? relief.heights[(k - 1) / 3] : 0), 3));
						relief.surface.setAttribute("reliefAltitude", new THREE.BufferAttribute(relief.heights.slice(), 1));
					}
					return { beds: [], plots: new Map(), zones: new Map(), land: new ScenePlanLand([]), project: ([x, n]) => ({ x, n }), relief, height: (x, n) => (relief === null) ? 0 : relief.height(x, n) };
				};

				const row = (id, kit, values) => ({ id, kit, seed: id, angle: 0, size: 1, building: null, layer: null, diameter: null, laying: null, width: null, model: null, hedge: false, gate: null, zone: null, plot: null, coordinates: [0, 0], trace: null, ...values });
				const draw = (rows, shape, stock = {}) => new MapSceneDecor({
					socle: { THREE, addons, figure, baked, building: { uploaded: (index, buffer, family = "building") => sceneBuildModel(THREE, { index, buffer }, family), build: () => ({ parts: [{ geometry: new THREE.BoxGeometry(8, 4, 6).translate(0, 2, 0), color: "#b0a08a" }] }) } },
					plan: { center: [0, 0], terrain: { grass: "meadow", soil: "brown" }, zones: [], buildings: [], decor: rows, layers: [], ...stock },
					geometry: geometry(shape),
					parent: new THREE.Group(),
					gradientMap: null,
					diameterLabel: null,
					changed: () => {},
					walked: () => {}
				});

				// Les emprises n\'existent que sur la feuille de pose (`attach()`) : chaque élément se refait avec elles
				const padded = decor => {
					const material = () => new THREE.MeshBasicMaterial();
					decor.pads = { allowed: material(), refused: material(), allowedLine: material(), refusedLine: material() };
					decor.elements.forEach(e => decor.build(e));
					return decor;
				};

				// Une caméra orthographique de 800 × 600 pixels, de `from` vers `to`
				const aimed = (decor, from, to) => {
					const camera = new THREE.OrthographicCamera(-50, 50, 37.5, -37.5, .1, 2000);
					camera.position.set(...from);
					camera.lookAt(...to);
					camera.updateMatrixWorld();
					decor.camera = camera;
					decor.canvas = { getBoundingClientRect: () => ({ left: 0, top: 0, width: 800, height: 600 }) };
					decor.ray = new THREE.Raycaster();
					return decor;
				};

				// Un élément ou un bâtiment importé, de l\'exemple de sa famille converti comme un envoi. Son fichier se lit quand `arrive()` le rend
				const stocked = (id, family) => {
					const name = { building: "conforme", water: "conforme-eau", tree: "conforme-nature", other: "conforme-materiel" }[family];
					const { index, buffer } = sceneUploadBake(sceneUploadRules(JSON.parse(load("base/scene/upload/decor.json").toString("utf8")), family), load("base/scene/upload/decor/exemples/" + name + ".glb"));
					return { id, name, family, upload: { url: "/" + name + ".bin", index }, buffer: Uint8Array.from(Buffer.from(buffer, "base64")).buffer };
				};
				const arrive = ({ upload, buffer }) => {
					reads.get(upload.url).splice(0).forEach(resolve => resolve(buffer));
					return new Promise(resolve => setImmediate(resolve));
				};

				// Un arbre dont le tronc n\'est pas au milieu du modèle : le sol monte sous son pied d\'autre chose que sous son centre
				const planted = () => {
					const tree = stocked(900001, "tree");
					tree.upload.index.models.tree.anchors.arbre = [1.2, 0, -.8];
					return tree;
				};
				const bent = (x, n) => .1 * x + .002 * n * n;
				const poses = count => Array.from({ length: count }, (_, i) => row(i + 1, "objet-nature", { object: 900001, coordinates: [14 * i - 60, 9 * i - 40], angle: .6 * i, size: 1 + .1 * i }));

				const shape = e => e.root.children[0].geometry;
				const same = (a, b) => ["position", "anchor"].every(name => a.attributes[name].array.every((value, k) => value === b.attributes[name].array[k]) && a.attributes[name].count === b.attributes[name].count);

				// L\'écart entre le sol et le pied d\'un plant, monté avec ses sommets depuis `plain`, sa forme à plat
				const offGround = (decor, e, plain = e.plain.kit) => {
					const [foot] = e.feet;
					const lift = shape(e).attributes.position.getY(foot.first) - plain[foot.first * 3 + 1];
					const at = new THREE.Vector3(foot.x, lift, foot.z).applyMatrix4(e.root.children[0].matrixWorld);
					return Math.abs(at.y - decor.geometry.relief.height(at.x, -at.z));
				};

				// La séance de pose ouverte, sans ses vignettes ni ses envois
				const session = decor => Object.assign(decor, {
					active: true, selected: null, armed: null, held: null, journal: [], removals: [], tiles: [], zoneTerrainOpening: new Map(),
					controls: { target: new THREE.Vector3(-20, 0, 30) }, fine: { visible: false },
					send: () => new Promise(() => {}), select: e => { decor.selected = e; },
					...Object.fromEntries(["adopt", "chooseTerrain", "hush", "placeTools", "queueWalk", "refresh", "setMode", "showFine"].map(name => [name, () => {}])),
					cost: () => 0, refusal: () => null
				});

				const print = e => {
					const parts = [];
					e.root.traverse(object => {
						if(object.isMesh) {
							parts.push(Array.from(object.geometry.attributes.position.array, value => value.toFixed(5)).join(","));
						}
					});
					return parts.join("|");
				};

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

}

<?php
namespace town;

/**
 * Les animaux du bourg (`static/js/townAnimals.js`, `TownAnimals`) et le saut du cochon (`TownPiggyBank.jump()`), éprouvés
 * sous node sur les fichiers servis et sur les deux paires cuites, avec three : le geste qu'un clic arme et que la première
 * image qui suit date, la fin de chaque geste là où il a commencé, le clic de la scène qui joue un geste sans ouvrir de fiche
 * sauf pour le cochon, rien qui bouge sous `prefers-reduced-motion`, les hirondelles d'avril à septembre, la grenouille qui
 * attend sa mare, le cochon qui saute sans sa racine, et ce qui porte chaque animal : des poules qui courent sur leurs pattes,
 * des corbeaux qui ne tournent que la tête, une grenouille qui revient d'un bond.
 *
 * `Date` n'y est servi qu'avec un argument, et `Date.now()`, `performance.now()` et `Math.random()` lèvent : un geste suit
 * l'horloge que `TownScene.frame()` passe, jamais celle de la machine, et les animaux sont les mêmes à chaque ouverture.
 *
 * Lancement : dev/test package=town file=Animals
 */
class AnimalsTest extends \Test {

	public function testGestureStartsOnTheImageAfterTheClick(): void {

		$gestures = $this->run('
			const { animals } = create();
			const at = (gesture, target) => {
				animals.update(1000, "2025-06-15");
				target.userData.gesture();
				const armed = animals.started[gesture];
				animals.update(2000, "2025-06-15");
				const started = animals.started[gesture];
				target.userData.gesture();
				animals.update(2500, "2025-06-15");
				return { armed: Number.isFinite(armed), started, again: animals.started[gesture] };
			};

			const [hen] = animals.hens;
			const flee = at("flee", hen.root);
			animals.update(3000, "2025-06-15");
			const fled = animals.hens.map(hen => Math.hypot(hen.root.position.x - hen.x, hen.root.position.z - hen.z));

			const flight = at("flight", animals.crows[0].root);
			animals.update(4000, "2025-06-15");
			const flown = animals.crows.map(crow => crow.root.position.y - crow.perch.y);

			const dive = at("dive", animals.frog.root);
			animals.update(2000 + TownAnimals.DIVE[0] * 1000 + 500, "2025-06-15");
			const under = animals.frog.root.visible;

			emit({ flee, fled, flight, flown, dive, under });
		');

		foreach(['flee', 'flight', 'dive'] as $gesture) {
			$this->assertFalse($gestures[$gesture]['armed'], 'le geste « '.$gesture.' » ne commence pas au clic, qui n\'a pas l\'horloge de la page');
			$this->assertEquals(2, $gestures[$gesture]['started'], 'le geste « '.$gesture.' » commence à la première image qui suit le clic');
			$this->assertEquals(2, $gestures[$gesture]['again'], 'un clic pendant le geste « '.$gesture.' » ne le recommence pas');
		}

		foreach($gestures['fled'] as $index => $distance) {
			$this->assertTrue($distance > 1, 'la poule '.$index.' s\'égaille');
		}

		foreach($gestures['flown'] as $index => $height) {
			$this->assertTrue($height > 1, 'le corbeau '.$index.' s\'envole');
		}

		$this->assertFalse($gestures['under'], 'la grenouille est sous l\'eau après son bond');

	}

	/**
	 * En vol, un corbeau grandit de 80 % sur sa taille posé, comme dans la maquette (`scenettes.js`), puis la retrouve sur
	 * son perchoir.
	 */
	public function testCrowsGrowByFourFifthsInFlight(): void {

		$sizes = $this->run('
			const { animals } = create();
			const [crow] = animals.crows;
			animals.update(1000, "2025-06-15");
			const rest = crow.root.scale.x;
			crow.root.userData.gesture();
			animals.update(2000, "2025-06-15");
			animals.update(4500, "2025-06-15");
			const high = crow.root.scale.x;
			animals.update(2000 + TownAnimals.FLIGHT * 1000 + 100, "2025-06-15");
			emit({ rest, high, back: crow.root.scale.x });
		');

		$this->assertEquals(1.8, round($sizes['high'] / $sizes['rest'], 3), 'au plus haut du vol, le corbeau est de 80 % plus grand que posé');
		$this->assertEquals($sizes['rest'], $sizes['back'], 'revenu sur son perchoir, il reprend sa taille');

	}

	/**
	 * Les poules picorent là où le champ les met (`getHens()`), au pied du hangar avec un plan, sur le plateau sans plan, et
	 * s'égaillent autour de ce centre.
	 */
	public function testHensPeckWhereTheFieldPutsThem(): void {

		$result = $this->run('
			const measure = drawnField => {

				const { animals } = create({ drawnField });
				const [x, z] = TownAnimals.getHens(drawnField);
				const gaps = () => animals.hens.map(hen => Math.hypot(hen.root.position.x - x, hen.root.position.z - z));

				animals.update(1000, "2025-06-15");
				const placed = animals.hens.map((hen, index) => {
					const [dx, dz] = TownAnimals.HENS.hens[index];
					return Math.hypot(hen.root.position.x - x - dx, hen.root.position.z - z - dz);
				});
				const before = gaps();

				animals.hens[0].root.userData.gesture();
				animals.update(1100, "2025-06-15");
				animals.update(2100, "2025-06-15");
				const fled = gaps();

				return { placed: Math.max(...placed), wider: fled.every((gap, index) => gap > before[index] + 1) };

			};

			emit({ field: measure(false), drawn: measure(true) });
		');

		foreach(['field' => 'avec un plan', 'drawn' => 'sans plan'] as $mode => $label) {
			$this->assertEquals(0.0, round($result[$mode]['placed'] ?? 1, 3), $label.', chaque poule est à sa place autour du centre que rend getHens()');
			$this->assertTrue($result[$mode]['wider'] ?? FALSE, $label.', effrayées, elles s\'écartent de ce centre');
		}

	}

	/**
	 * Sans plan, l'épouvantail garde dans le champ dessiné la place que la maquette lui donne (`scenettes.js`) ; avec
	 * un plan, il reste à la sienne, hors du champ.
	 */
	public function testScarecrowStandsInTheDrawnField(): void {

		$places = $this->run('
			const { TownField } = vm.runInContext("({ TownField })", context);
			const [x, z] = TownAnimals.getScarecrow(true);
			emit({ drawn: [x - TownField.PLACE[0], z - TownField.PLACE[1]], plan: TownAnimals.getScarecrow(false) });
		');

		$this->assertEquals([-11.5, -9.25], $places['drawn'] ?? NULL, 'sans plan, l\'épouvantail est à sa place dans le champ dessiné');
		$this->assertEquals([-14, -46], $places['plan'] ?? NULL, 'avec un plan, il est à la sienne');

	}

	/**
	 * Sans plan, l'épouvantail du champ dessiné se balance au vent sur son pied, autour de l'axe Z du champ, de
	 * 0,06 sin(2,2 s), comme la maquette (`saisons.js`), sans quitter son cap ; les corbeaux gardent leur perchoir. Avec un
	 * plan, il est planté sur l'herbe et ne bouge pas, ni sous `prefers-reduced-motion`. Son cap est celui de la maquette,
	 * 0,35 sans plan, celui de la pièce de son champ (`champ.js:71`), 0,15 avec un plan (`scenettes.js:141`), et celui
	 * des corbeaux, 0,5 et -0,5, ne le suit pas (`scenettes.js:147`).
	 */
	public function testScarecrowSwaysOnlyInTheDrawnField(): void {

		$sway = $this->run('
			const read = (drawnField, moving) => {
				const { animals } = create({ drawnField, moving });
				const scarecrow = animals.targets.find(target => animals.crows.every(crow => crow.root !== target) && target.userData.gesture !== undefined && Math.abs(target.position.x - TownAnimals.getScarecrow(drawnField)[0]) < 1e-9);
				const top = () => { scarecrow.updateMatrixWorld(true); return scarecrow.localToWorld(new THREE.Vector3(0, 2.6, 0)).toArray(); };
				const rest = top();
				const perches = animals.crows.map(crow => crow.perch.toArray());
				const crows = animals.crows.map(crow => crow.turn);
				return Object.fromEntries([...[0, 1.3, 7].map(seconds => {
					animals.update(seconds * 1000, "2025-06-15");
					return [seconds, { angle: scarecrow.rotation.z, wanted: (drawnField && moving) ? .06 * Math.sin(2.2 * seconds) : 0, turn: scarecrow.rotation.y, foot: scarecrow.position.toArray(), top: top(), rest, perches: animals.crows.map(crow => crow.perch.toArray()), perched: perches }];
				}), ["crows", crows]]);
			};
			emit({ drawn: read(true, true), plan: read(false, true), still: read(true, false), at: TownAnimals.getScarecrow(true) });
		');

		foreach(['drawn' => [.35, 'sans plan'], 'plan' => [.15, 'avec un plan'], 'still' => [.35, 'sous prefers-reduced-motion']] as $mode => [$turn, $label]) {

			$this->assertEquals([.5, -.5], $sway[$mode]['crows'], $label.', les corbeaux ont le cap de la maquette, quel que soit celui de l\'épouvantail');
			unset($sway[$mode]['crows']);

			foreach($sway[$mode] as $seconds => $instant) {
				$this->assertTrue(abs($instant['angle'] - $instant['wanted']) < 1e-12, $label.', à '.$seconds.' s, l\'épouvantail penche de '.$instant['wanted'].' rad');
				$this->assertTrue(abs($instant['turn'] - $turn) < 1e-12, $label.', à '.$seconds.' s, il garde son cap de '.$turn.' rad');
				$this->assertEquals($instant['perched'], $instant['perches'], $label.', à '.$seconds.' s, les corbeaux gardent leur perchoir');
				$this->assertTrue(abs($instant['top'][2] - $instant['rest'][2]) < 1e-9, $label.', à '.$seconds.' s, sa tête ne bouge pas selon Z : il penche autour de l\'axe Z du champ');
			}

		}

		$this->assertEquals([$sway['at'][0], 0, $sway['at'][1]], $sway['drawn']['1.3']['foot'], 'il se balance sur son pied');
		$shift = $sway['drawn']['1.3']['top'][0] - $sway['drawn']['1.3']['rest'][0];
		$this->assertTrue(abs($shift) > .01, 'sans plan, sa tête passe d\'un côté à l\'autre ('.$shift.' m)');

	}

	public function testPondClickMakesTheFrogDive(): void {

		$dive = $this->run('
			const { animals } = create();
			animals.update(1000, "2025-06-15");
			animals.pond.root.userData.gesture();
			animals.update(2000, "2025-06-15");
			emit({ started: animals.started.dive });
		');

		$this->assertEquals(2, $dive['started'], 'un clic sur la mare fait plonger la grenouille');

	}

	public function testEachGestureEndsWhereItStarted(): void {

		$ends = $this->run('
			const { animals } = create();
			const read = () => ({
				hens: animals.hens.map(hen => [...hen.root.position.toArray(), hen.root.rotation.y]),
				crows: animals.crows.map(crow => [...crow.root.position.toArray(), crow.root.scale.x, crow.bones["aile-g"].rotation.y]),
				frog: [...animals.frog.root.position.toArray(), animals.frog.root.visible, animals.frog.root.scale.x, animals.frog.root.rotation.x]
			});

			animals.update(1000, "2025-06-15");
			const before = read();

			for(const target of [animals.hens[0].root, animals.crows[0].root, animals.frog.root]) {
				target.userData.gesture();
			}

			animals.update(2000, "2025-06-15");
			animals.update(10000, "2025-06-15");
			const after = read();

			const round = value => (typeof value === "number") ? Math.round(value * 1000) / 1000 : value;

			emit({ before: JSON.parse(JSON.stringify(before, (key, value) => round(value))), after: JSON.parse(JSON.stringify(after, (key, value) => round(value))), perches: animals.crows.map(crow => crow.perch.toArray().map(round)), scale: round(TownAnimals.SCALE), folded: TownAnimals.FOLDED[0] });
		');

		foreach($ends['after']['hens'] as $index => $hen) {
			$this->assertEquals(array_slice($ends['before']['hens'][$index], 0, 3), array_slice($hen, 0, 3), 'la poule '.$index.' revient à sa place');
		}

		foreach($ends['after']['crows'] as $index => [$x, $y, $z, $scale, $wing]) {
			$this->assertEquals($ends['perches'][$index], [$x, $y, $z], 'le corbeau '.$index.' se repose sur son perchoir');
			$this->assertEquals([$ends['scale'], $ends['folded']], [$scale, $wing], 'le corbeau '.$index.' reprend sa taille et replie ses ailes');
		}

		[$x, $y, $z, $visible, $scale] = $ends['after']['frog'];
		$this->assertEquals(array_slice($ends['before']['frog'], 0, 3), [$x, $y, $z], 'la grenouille revient sur sa berge');
		$this->assertTrue($visible, 'la grenouille reparait');
		$this->assertEquals($ends['scale'], $scale, 'la grenouille reprend sa taille');

	}

	/**
	 * Une poule qui fuit court et revient sur ses pattes : le pied qui touche le sol n'en bouge pas, elle se retourne en marchant,
	 * et ses pattes restent d'une pièce de la hanche au pied. Un pied se juge aux points de sa plante qui touchent le sol : le talon
	 * levé, il ne reste que le bout des doigts.
	 */
	public function testHensRunOnTheirLegs(): void {

		$hens = $this->run('
			const { animals } = create();
			const S = TownAnimals.SCALE;
			animals.update(1000, "2025-06-15");

			const sides = ["g", "d"];
			const world = (bone, x = 0, y = 0, z = 0) => bone.localToWorld(new THREE.Vector3(x, y, z));
			const pose = hen => sides.flatMap(side => ["cuisse-", "tarse-", "pied-"].flatMap(name => [...hen.bones[name + side].position.toArray(), ...hen.bones[name + side].rotation.toArray().slice(0, 3)]));

			const followed = animals.hens.map(hen => {

				const feet = sides.map(side => {

					const [thigh, shank, foot] = ["cuisse-", "tarse-", "pied-"].map(name => hen.bones[name + side]);
					const sole = [];

					foot.traverse(object => {
						if(object.isMesh) {
							const { position } = object.geometry.attributes;
							const low = Math.min(...Array.from({ length: position.count }, (_, index) => position.getY(index)));
							for(let index = 0; index < position.count; index++) {
								if(position.getY(index) < low + .01) {
									sole.push([object, new THREE.Vector3().fromBufferAttribute(position, index)]);
								}
							}
						}
					});

					return { thigh, shank, foot, sole, knee: shank.position.clone().sub(thigh.position), ankle: foot.position.clone().sub(shank.position), down: false, slip: 0, points: [] };

				});

				return { hen, feet, rest: pose(hen), last: null, way: 0, carried: 0, slips: [], pivot: 0, low: 0, apart: 0 };

			});

			animals.hens[0].root.userData.gesture();

			for(let time = 2000; time < 9000; time += 10) {

				animals.update(time, "2025-06-15");

				for(const seen of followed) {

					const { root } = seen.hen;
					root.updateMatrixWorld(true);

					const now = { x: root.position.x, z: root.position.z, turn: root.rotation.y };
					const step = (seen.last === null) ? 0 : Math.hypot(now.x - seen.last.x, now.z - seen.last.z);
					let held = false;

					for(const foot of seen.feet) {

						const points = foot.sole.map(([mesh, point]) => mesh.localToWorld(point.clone()));
						const y = Math.min(...points.map(point => point.y));
						const touching = points.map((point, index) => [point, foot.points[index]]).filter(pair => pair.every(point => point !== undefined && point.y < .01 * S));

						if(touching.length > 0) {
							const slip = touching.reduce((sum, [point, before]) => sum + Math.hypot(point.x - before.x, point.z - before.z), 0) / touching.length;
							foot.slip += slip;
							foot.down = true;
							held = held || slip < .05 * step;
						} else if(foot.down) {
							seen.slips.push(foot.slip);
							Object.assign(foot, { slip: 0, down: false });
						}

						foot.points = points;
						seen.low = Math.min(seen.low, y);

						// Le bas de la cuisse est au haut du tarse, et le bas du tarse à la cheville
						seen.apart = Math.max(seen.apart, world(foot.thigh, ...foot.knee.toArray()).distanceTo(world(foot.shank)), world(foot.shank, ...foot.ankle.toArray()).distanceTo(world(foot.foot)));

					}

					if(seen.last !== null) {
						const turn = now.turn - seen.last.turn;
						seen.way += step;
						seen.carried += held ? step : 0;
						seen.pivot = Math.max(seen.pivot, Math.abs(Math.atan2(Math.sin(turn), Math.cos(turn))));
					}

					seen.last = now;

				}

			}

			emit(followed.map(({ hen, rest, way, carried, slips, pivot, low, apart }) => ({
				way, carried: carried / way, stances: slips.length, slip: Math.max(...slips), pivot: pivot * 180 / Math.PI, low, apart,
				rest: pose(hen).every((value, index) => Math.abs(value - rest[index]) < 1e-9)
			})));
		');

		$this->assertEquals(3, count($hens), 'les trois poules sont suivies');

		foreach($hens as $index => $hen) {
			$this->assertTrue($hen['way'] > 6 and $hen['stances'] > 15, 'la poule '.$index.' s\'éloigne et revient : '.round($hen['way'], 1).' m en '.$hen['stances'].' appuis');
			$this->assertTrue($hen['slip'] < .017, 'le pied posé de la poule '.$index.' ne glisse pas : au pire '.round(100 * $hen['slip'], 1).' cm pendant un appui, pour une foulée de 85 cm');
			$this->assertTrue($hen['carried'] > .9, 'un pied immobile au sol la porte, hors des temps de vol de sa course : '.round(100 * $hen['carried']).' % de son chemin');
			$this->assertTrue($hen['pivot'] < 5, 'elle se retourne en marchant : au plus '.round($hen['pivot'], 1).'° en un centième de seconde');
			$this->assertTrue($hen['low'] > -.01, 'ses pieds ne s\'enfoncent pas dans le sol : au plus bas '.round(100 * $hen['low'], 1).' cm');
			$this->assertTrue($hen['apart'] < .001, 'ses pattes restent d\'une pièce, du jarret à la cheville : '.round(100 * $hen['apart'], 2).' cm d\'écart');
			$this->assertTrue($hen['rest'], 'revenue à sa place, elle se tient comme avant le clic');
		}

	}

	/**
	 * Posé, un corbeau regarde autour de lui sans bouger ni les pattes ni le corps. En s'envolant, il ne prend le cap de son tour
	 * qu'une fois en l'air, et il en change peu à peu, de l'envol à son retour.
	 */
	public function testPerchedCrowTurnsOnlyItsHead(): void {

		$crows = $this->run('
			const { animals } = create();
			const seen = animals.crows.map(() => ({ bodies: new Set(), heads: [], turned: 0, pivot: 0, last: null }));

			for(let time = 1000; time < 21000; time += 40) {
				animals.update(time, "2025-06-15");
				for(const [index, crow] of animals.crows.entries()) {
					seen[index].bodies.add([...crow.root.position.toArray(), ...crow.root.rotation.toArray().slice(0, 3)].join());
					seen[index].heads.push(crow.bones.tete.rotation.y);
				}
			}

			animals.crows[0].root.userData.gesture();

			for(let time = 21000; time < 21000 + TownAnimals.FLIGHT * 1000 + 200; time += 10) {
				animals.update(time, "2025-06-15");
				for(const [index, crow] of animals.crows.entries()) {
					const heading = crow.root.rotation.y;
					const away = from => Math.abs(Math.atan2(Math.sin(heading - from), Math.cos(heading - from)));
					if(crow.root.position.y - crow.perch.y < .02) {
						seen[index].turned = Math.max(seen[index].turned, away(crow.turn));
					}
					seen[index].pivot = Math.max(seen[index].pivot, away(seen[index].last ?? heading));
					seen[index].last = heading;
				}
			}

			emit(seen.map(({ bodies, heads, turned, pivot }) => ({ bodies: bodies.size, left: Math.min(...heads), right: Math.max(...heads), turned, pivot: pivot * 180 / Math.PI })));
		');

		$this->assertTrue(count($crows) > 0, 'des corbeaux sont perchés');

		foreach($crows as $index => $crow) {
			$this->assertEquals(1, $crow['bodies'], 'en vingt secondes, le corps du corbeau '.$index.' ne bouge pas de son perchoir');
			$this->assertTrue($crow['left'] < -.5 and $crow['right'] > .5, 'sa tête regarde d\'un côté puis de l\'autre');
			$this->assertTrue($crow['turned'] < .05, 'à l\'envol et à l\'arrivée, il ne pivote pas sur ses pattes : '.round($crow['turned'], 3).' radian à moins de 2 cm de son perchoir');
			$this->assertTrue($crow['pivot'] > 0 and $crow['pivot'] < 15, 'en vol, il ne change pas de cap d\'un coup : au plus '.round($crow['pivot'], 1).'° en un centième de seconde');
		}

	}

	/**
	 * La grenouille sort de l'eau comme elle y est entrée, d'un bond, à sa taille, le museau devant, puis se retourne en sautant.
	 */
	public function testFrogLeapsBackOntoTheBank(): void {

		$frog = $this->run('
			const { animals } = create();
			const { root, bank, middle } = animals.frog;
			animals.update(1000, "2025-06-15");
			root.userData.gesture();

			const sizes = new Set();
			let last = null;
			let back = null;
			let step = 0;
			let grounded = 0;
			let ahead = 1;
			const advanced = { out: 0, home: 0 };

			for(let time = 2000; time < 8000; time += 10) {

				animals.update(time, "2025-06-15");

				if(root.visible === false) {
					last = null;
					continue;
				}

				sizes.add([root.scale.x, root.scale.z].map(value => Math.round(value * 1e6) / 1e6).join());

				const now = { x: root.position.x, y: root.position.y, z: root.position.z, turn: root.rotation.y };

				if(last === null && time > 2000) {
					back = { shore: Math.hypot(now.x - middle.x, now.z - middle.z) / Math.hypot(bank.x - middle.x, bank.z - middle.z), y: now.y };
				}

				if(last !== null) {
					const turn = now.turn - last.turn;
					step = Math.max(step, Math.hypot(now.x - last.x, now.y - last.y, now.z - last.z));
					// Le museau du modèle est vers +Z : de 1 quand elle avance droit devant elle à -1 à reculons
					const way = Math.hypot(now.x - last.x, now.z - last.z);
					ahead = (way > 1e-6) ? Math.min(ahead, ((now.x - last.x) * Math.sin(now.turn) + (now.z - last.z) * Math.cos(now.turn)) / way) : ahead;
					advanced[(back === null) ? "out" : "home"] += way;
					grounded += (now.y < 1e-6 && last.y < 1e-6) ? Math.abs(Math.atan2(Math.sin(turn), Math.cos(turn))) : 0;
				}

				last = now;

			}

			emit({ sizes: [...sizes], scale: TownAnimals.SCALE, back, step, grounded, ahead, advanced, home: Math.hypot(last.x - bank.x, last.z - bank.z), top: TownAnimals.LEAP });
		');

		$this->assertEquals([$frog['scale'].','.$frog['scale']], $frog['sizes'], 'elle garde sa taille du plongeon au retour');
		$this->assertTrue(($frog['back']['shore'] ?? 1) < .05 and ($frog['back']['y'] ?? 1) <= 0, 'elle reparait au milieu de la mare, sous la surface : à '.round(100 * ($frog['back']['shore'] ?? 1)).' % du chemin de la berge');
		$this->assertTrue($frog['step'] < .2, 'elle revient d\'un bond, sans sauter une image : au plus '.round($frog['step'], 2).' m en un centième de seconde');
		$this->assertTrue(($frog['advanced']['out'] ?? 0) > 1 and ($frog['advanced']['home'] ?? 0) > 1, 'l\'aller et le retour sont suivis');
		$this->assertTrue($frog['ahead'] > .99, 'elle avance le museau devant, à l\'aller comme au retour : '.round($frog['ahead'], 2).', où -1 est à reculons');
		$this->assertEquals(0.0, round($frog['home'], 3), 'jusqu\'à sa place');
		$this->assertTrue($frog['grounded'] < 1e-6, 'et ne se tourne vers l\'eau qu\'en l\'air : '.round($frog['grounded'], 3).' radian au sol');

	}

	public function testNothingMovesUnderReducedMotion(): void {

		$still = $this->run('
			const { animals } = create({ moving: false });
			const read = () => {
				const values = [];
				animals.root.traverse(object => values.push(...object.position.toArray(), ...object.rotation.toArray().slice(0, 3), ...object.scale.toArray(), object.visible));
				return values;
			};

			animals.update(1000, "2025-06-15");
			const before = read();

			for(const target of animals.getTargets()) {
				target.userData.gesture();
			}

			animals.update(2000, "2025-06-15");
			animals.update(2500, "2025-06-15");
			const after = read();

			emit({ same: before.every((value, index) => value === after[index]), started: Object.values(animals.started).every(value => value === -Infinity), swallows: animals.swallows.map(swallow => swallow.root.visible) });
		');

		$this->assertTrue($still['same'], 'sous prefers-reduced-motion, aucun animal ne bouge, même cliqué');
		$this->assertTrue($still['started'], 'sous prefers-reduced-motion, un clic n\'arme aucun geste');
		$this->assertEquals([FALSE, FALSE, FALSE], $still['swallows'], 'sous prefers-reduced-motion, les hirondelles ne se montrent pas, même en juin');

	}

	public function testSwallowsFlyFromAprilToSeptember(): void {

		$months = $this->run('
			const { animals } = create();
			const seen = first => {
				const shown = {};
				for(let time = 0; time < 120; time += .5) {
					const date = TownSeason.getDate(months(first, 12), time, 10);
					animals.update(time * 1000, date);
					const month = date.slice(5, 7);
					shown[month] = (shown[month] ?? []).concat(animals.swallows.every(swallow => swallow.root.visible));
				}
				return Object.fromEntries(Object.entries(shown).map(([month, values]) => [month, [...new Set(values)]]));
			};

			animals.update(0, null);
			const before = animals.swallows.map(swallow => swallow.root.visible);

			emit({ civil: seen("2025-01"), shifted: seen("2025-07"), before });
		');

		$expected = ['01' => [FALSE], '02' => [FALSE], '03' => [FALSE], '04' => [TRUE], '05' => [TRUE], '06' => [TRUE], '07' => [TRUE], '08' => [TRUE], '09' => [TRUE], '10' => [FALSE], '11' => [FALSE], '12' => [FALSE]];

		ksort($months['civil']);
		ksort($months['shifted']);

		$this->assertEquals($expected, $months['civil'], 'les hirondelles volent d\'avril à septembre, sur un exercice civil');
		$this->assertEquals($expected, $months['shifted'], 'et sur un exercice qui commence en juillet : elles suivent le mois montré, pas le rang du mois dans l\'exercice');
		$this->assertEquals([FALSE, FALSE, FALSE], $months['before'], 'avant la première image, aucun jour n\'est montré et les hirondelles ne se montrent pas');

	}

	/**
	 * Les hirondelles parcourent le plateau et le champ, sans préférence pour la place, à leur hauteur, au-dessus de tout ce
	 * que le bourg porte, et à leur vitesse. Leurs vols suivent la graine : deux ouvertures du même décor les montrent aux
	 * mêmes places. Sans champ, elles restent sur le plateau.
	 */
	public function testSwallowsRoamTheWholeDecor(): void {

		$flights = $this->run('
			// Un champ de plan à l\'ouest du plateau, de la taille de celui de la 7
			const field = [[-250, 0, -167], [-81, 0, -167], [-81, 0, 82], [-250, 0, 82]];
			const fly = given => {
				const { animals } = create({ field: given ? field : [] });
				const track = [];
				for(let time = 0; time < 600; time += .25) {
					animals.update(time * 1000, "2025-06-15");
					track.push(animals.swallows.map(({ root: { position, rotation } }) => [position.x, position.y, position.z, rotation.z]));
				}
				return track;
			};

			const track = fly(true);
			const again = fly(true);
			const plateau = fly(false);
			const points = track.flat();
			const [west, east, north, south] = [-250, TownScene.PLATEAU[1], -167, 82];
			const middleX = (west + east) / 2;
			const middleZ = (north + south) / 2;
			const [plazaX, plazaZ] = TownScene.PLAZA;
			const steps = track.slice(1).flatMap((image, index) => image.map(([x, y, z], swallow) => {
				const [x0, y0, z0] = track[index][swallow];
				return Math.hypot(x - x0, y - y0, z - z0) / .25;
			}));

			emit({
				same: JSON.stringify(track) === JSON.stringify(again),
				inside: points.every(([x, , z]) => x >= west && x <= east && z >= north && z <= south),
				quarters: [[-1, -1], [-1, 1], [1, -1], [1, 1]].map(([sideX, sideZ]) => points.some(([x, , z]) => (x - middleX) * sideX > 0 && (z - middleZ) * sideZ > 0)),
				plaza: [0, 1, 2].map(index => track.filter(image => Math.hypot(image[index][0] - plazaX, image[index][2] - plazaZ) < 25).length / track.length),
				low: Math.min(...points.map(([, y]) => y)),
				high: Math.max(...points.map(([, y]) => y)),
				slow: Math.min(...steps),
				fast: Math.max(...steps),
				roll: Math.max(...points.map(([, , , roll]) => Math.abs(roll))),
				turning: points.filter(([, , , roll]) => Math.abs(roll) > .05).length / points.length,
				// Le cap augmente dans un virage à gauche, où l\'aile gauche, celle qu\'un roulis positif lève, doit descendre
				inward: track.slice(2).flatMap((image, index) => image.map(([x, , z, roll], swallow) => {
					const [[x0, , z0], [x1, , z1]] = [track[index][swallow], track[index + 1][swallow]];
					const change = Math.atan2(x - x1, z - z1) - Math.atan2(x1 - x0, z1 - z0);
					const turn = Math.atan2(Math.sin(change), Math.cos(change));
					return (Math.abs(turn) < .01 || Math.abs(roll) < .05) ? null : (turn * roll < 0);
				})).filter(inward => inward !== null),
				plateau: plateau.flat().every(([x, , z]) => x >= TownScene.PLATEAU[0] && x <= TownScene.PLATEAU[1] && z >= TownScene.PLATEAU[2] && z <= TownScene.PLATEAU[3])
			});
		');

		$this->assertTrue($flights['same'], 'deux ouvertures du même décor montrent les hirondelles aux mêmes places');
		$this->assertTrue($flights['inside'], 'les hirondelles restent dans la boite du plateau et du champ, que la vue d\'ensemble tient');
		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $flights['quarters'], 'les hirondelles passent dans les quatre quarts du plateau et du champ');
		foreach($flights['plaza'] as $index => $share) {
			$this->assertTrue($share < .1, 'l\'hirondelle '.$index.' passe moins de 10 % du temps à moins de 25 m du centre de la place');
		}
		// Le bas de la bande, 30 m, moins ce dont la courbe peut passer sous ses points
		$this->assertTrue($flights['low'] > 28.3, 'une hirondelle vole dans sa bande, au-dessus des toits et des arbres');
		$this->assertTrue($flights['high'] < 43, 'une hirondelle ne monte pas au-delà de sa bande');
		$this->assertTrue($flights['slow'] > 8 and $flights['fast'] < 14.5, 'une hirondelle vole à sa vitesse, sans ralentir ni faire demi-tour sur place');
		$this->assertTrue($flights['roll'] <= .6 and $flights['turning'] > .1, 'une hirondelle se penche dans ses virages, sans passer son roulis le plus fort');
		// Le virage se lit ici sur les pas passés, et le roulis sur la tangente d'un dixième de seconde plus loin : quand le virage
		// change de sens, le roulis le précède de quelques images
		$this->assertTrue(count($flights['inward']) > 100 and count(array_filter($flights['inward'])) > .99 * count($flights['inward']), 'une hirondelle se penche vers l\'intérieur de son virage');
		$this->assertTrue($flights['plateau'], 'sans champ, les hirondelles restent sur le plateau');

	}

	public function testFrogWaitsForThePond(): void {

		$pond = $this->run('
			const { animals } = create({ pond: false });
			const before = [animals.frog === null, animals.getTargets().length];

			animals.mount(sceneBuildModel, { index: { models: {} } });
			const missing = [animals.frog === null, animals.getTargets().length];

			animals.mount(sceneBuildModel, common);
			const mounted = [animals.frog === null, animals.getTargets().length, animals.getTargets().includes(animals.frog.root), animals.getTargets().includes(animals.pond.root)];

			emit({ before, missing, mounted });
		');

		$this->assertEquals([TRUE, 6], $pond['before'], 'avant la paire commune, ni mare ni grenouille : seuls les poules, l\'épouvantail et les corbeaux se cliquent');
		$this->assertEquals([TRUE, 6], $pond['missing'], 'une paire commune sans mare ne pose pas la grenouille');
		$this->assertEquals([FALSE, 8, TRUE, TRUE], $pond['mounted'], 'la mare montée, la grenouille se pose sur sa berge et toutes deux se cliquent');

	}

	public function testMaterialsComeFromTheCacheAndSwallowsCastNoShadow(): void {

		$meshes = $this->run('
			const { animals, materials } = create();
			const cached = new Set(materials.values());
			const all = [];
			animals.root.traverse(object => object.isMesh && all.push(object));
			const swallows = new Set();
			animals.swallows.forEach(swallow => swallow.root.traverse(object => object.isMesh && swallows.add(object)));

			emit({
				cached: all.every(mesh => cached.has(mesh.material)),
				swallows: [...swallows].some(mesh => mesh.castShadow || mesh.receiveShadow),
				ground: all.filter(mesh => swallows.has(mesh) === false).every(mesh => mesh.castShadow && mesh.receiveShadow),
				plumage: animals.hens.map(hen => hen.bones.tete.children.map(mesh => mesh.material.color.getHexString())[0])
			});
		');

		$this->assertTrue($meshes['cached'], 'chaque matière des animaux vient du cache du bourg, que TownScene.close() rend');
		$this->assertFalse($meshes['swallows'], 'une hirondelle ne porte ni ne reçoit d\'ombre');
		$this->assertTrue($meshes['ground'], 'un animal au sol porte et reçoit l\'ombre');
		$this->assertEquals(['f6f3ea', 'e2b74e', 'b9553a'], $meshes['plumage'], 'les trois poules ont chacune leur plumage');

	}

	/**
	 * Les animaux sont des gestes du clic, qui l'arrêtent : ils n'ouvrent aucune fiche et ne laissent pas passer vers ce qui
	 * est derrière eux, et `?sans=animaux` les retire. L'ordre du rayon est éprouvé par Click.
	 */
	public function testAnimalsAreGesturesThatStopTheClick(): void {

		$gestures = $this->run('
			const animal = { userData: { gesture() {} } };
			const none = { getTargets: () => [] };

			const read = search => Object.assign(Object.create(TownScene.prototype), {
				address: TownScene.getAddress(search, 100),
				animals: { getTargets: () => [animal] },
				decor: { barrow: null, getTargets: () => [] },
				trees: none, season: none, balloon: none, people: { ...none, getBarrows: () => [] }, vehicles: none, field: null
			}).getGestures().filter(({ targets }) => targets.includes(animal)).map(({ name, passes }) => [name, passes]);

			emit({ shown: read(""), cut: read("?sans=animaux") });
		');

		$this->assertEquals([['animaux', FALSE]], $gestures['shown'], 'les animaux portent un geste qui arrête le clic');
		$this->assertEquals([], $gestures['cut'], '`?sans=animaux` les retire du rayon');

	}

	/**
	 * La queue du cochon remue au vent, comme la girouette de la maquette (`saisons.js`), de 0,7 sin(0,6 s) + 0,25 sin(2,1 s),
	 * que le solde soit au-dessus de zéro ou en dessous. Sous `prefers-reduced-motion`, elle reste à l'instant 0.
	 */
	public function testPigTailWagsInTheWind(): void {

		$tail = $this->run('
			const model = { parts: [{ geometry: new THREE.BoxGeometry(1, 1, 1), color: "d2647c", name: "girouette" }], pivots: { girouette: [-4.8, 6.9, 1.1] }, anchors: {}, h: 11.4, d: 14 };
			const addons = { CSS2DObject: class extends THREE.Object3D {} };
			const read = moving => {
				const pig = new TownPiggyBank(THREE, addons, model, [[-7, 0, -4], [7, 11.4, 6]], () => new THREE.MeshToonMaterial(), "Trésorerie", moving);
				return [0, 1.3, 7].map(seconds => { pig.update(1, seconds, 0); return [pig.tail.rotation.y, moving ? .7 * Math.sin(.6 * seconds) + .25 * Math.sin(2.1 * seconds) : 0]; });
			};
			emit({ moving: read(true), still: read(false) });
		');

		foreach(['moving' => 'quand la scène bouge', 'still' => 'sous prefers-reduced-motion'] as $mode => $label) {
			foreach($tail[$mode] as [$angle, $wanted]) {
				$this->assertTrue(abs($angle - $wanted) < 1e-12, $label.', la queue tourne de '.$wanted.' rad, et non '.$angle);
			}
		}

	}

	public function testPigJumpsWithItsBodyOnly(): void {

		$jump = $this->run('
			const read = moving => {

				const model = {
					parts: [{ geometry: new THREE.BoxGeometry(14, 10, 8), color: "f08fa6" }, { geometry: new THREE.BoxGeometry(1, 1, 1), color: "d2647c", name: "girouette" }],
					pivots: { girouette: [-4.8, 6.9, 1.1] },
					anchors: { fente: [0, 10.5, 1.1] },
					h: 11.4
				};
				const addons = { CSS2DObject: class extends THREE.Object3D {} };

				// Le cochon respire : sa racine, son étiquette et sa fente se comparent à celles d\'un cochon jamais cliqué, au même instant
				const [pig, still] = [0, 1].map(() => new TownPiggyBank(THREE, addons, model, [[-7, 0, -4], [7, 11.4, 6]], color => new THREE.MeshToonMaterial(), "Trésorerie", moving));
				const update = seconds => [pig, still].forEach(each => each.update(1, seconds, 0));
				const state = each => [each.body.position.y, each.root.position.y, each.label.position.y, each.anchor("fente", new THREE.Vector3()).y, Math.max(...each.bounds.map(([x, y]) => y)), Math.min(...each.bounds.map(([x, y]) => y))].map(value => Math.round(value * 1e6) / 1e6);

				update(10);

				// Le clic arme le saut, l\'image suivante le date, la suivante le montre en l\'air
				pig.jump();
				update(10.2);
				update(10.4);
				const air = [state(pig), state(still)];

				pig.jump();
				update(10.5);
				const again = pig.jumpedAt;

				update(12);
				const landed = [state(pig), state(still)];

				// La couche des étiquettes reconnaît la sienne à sa classe, qui fait sauter le cochon au clic (`TownScene.bind()`)
				return { air, again, landed, jump: Math.round(TownPiggyBank.JUMP_HEIGHT * pig.scale * 1e6) / 1e6, label: pig.element.className.split(" ").includes("town-scene-label") };

			};

			emit({ moving: read(true), still: read(false) });
		');

		[$jumping, $resting] = $jump['moving']['air'];

		$this->assertTrue($jumping[0] > 1, 'cliqué, le corps du cochon saute');
		$this->assertEquals(array_slice($resting, 1, 3), array_slice($jumping, 1, 3), 'sa racine, son étiquette et la fente que visent les pièces restent en place');
		$this->assertEquals(round($resting[4] + $jump['moving']['jump'], 4), round($jumping[4], 4), 'le temps du saut, le haut de sa boite monte de toute sa hauteur : son nom passe au-dessus du dos le plus haut');
		$this->assertEquals($resting[5], $jumping[5], 'le bas de sa boite reste au sol : seul son haut monte');
		$this->assertEquals(10.2, $jump['moving']['again'], 'un clic en l\'air ne relance pas le saut');
		$this->assertEquals($jump['moving']['landed'][1], $jump['moving']['landed'][0], 'le saut fini, le cochon est revenu au sol');
		$this->assertEquals($jump['still']['air'][1], $jump['still']['air'][0], 'sous prefers-reduced-motion, il ne saute pas');
		$this->assertTrue($jump['moving']['label'], 'son étiquette garde la classe des étiquettes, qu\'un clic reconnaît');

	}

	/**
	 * L'étiquette du cochon dit son nom puis le solde, comme celle d'un lieu, en rouge sous zéro. Elle ne réécrit la page
	 * que quand le texte change.
	 */
	public function testPigWritesTheBalanceUnderItsName(): void {

		$label = $this->run('
			const model = { parts: [{ geometry: new THREE.BoxGeometry(1, 1, 1), color: "d2647c", name: "girouette" }], pivots: { girouette: [-4.8, 6.9, 1.1] }, anchors: {}, h: 11.4 };
			const addons = { CSS2DObject: class extends THREE.Object3D {} };
			const pig = new TownPiggyBank(THREE, addons, model, [[-7, 0, -4], [7, 11.4, 6]], () => new THREE.MeshToonMaterial(), "La trésorerie", false);

			// Ce que la page reçoit : chaque écriture du montant et chaque bascule du rouge
			const writes = [];
			const toggles = [];
			pig.element.lastChild = { set textContent(value) { writes.push(value); } };
			pig.element.classList = { toggle: (name, on) => toggles.push([name, on]) };

			// Chaque image passe le solde avec la taille
			pig.update(1, 0, 0, "17 101 €", false);
			pig.update(1, .1, 0, "17 101 €", false);
			pig.update(1, .2, 0, "−250 €", true);

			emit({ name: pig.element.firstChild.textContent, classes: pig.element.className.split(" "), writes, toggles });
		');

		$this->assertEquals('La trésorerie', $label['name'], 'le nom du cochon reste en tête de son étiquette');
		$this->assertEquals(['town-scene-label', 'town-scene-place'], $label['classes'], 'l\'étiquette prend la forme de celle d\'un lieu, et garde la classe qu\'un clic reconnaît');
		$this->assertEquals(['17 101 €', '−250 €'], $label['writes'], 'le solde s\'écrit sous le nom, une fois par texte nouveau');
		$this->assertEquals([['town-scene-negative', FALSE], ['town-scene-negative', TRUE]], $label['toggles'], 'le solde passe en rouge sous zéro');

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
				const { sceneBuildModel } = await import("file://" + directory + "/base/scene/static/js/model.js");

				// L\'horloge et le hasard de la machine lèvent : les animaux suivent l\'horloge de la page et sont les mêmes à chaque
				// ouverture
				const Clockless = class extends Date {
					constructor(...values) {
						if(values.length === 0) {
							throw new Error("Date sans argument dans les animaux du bourg");
						}
						super(...values);
					}
					static now() {
						throw new Error("Date.now() dans les animaux du bourg");
					}
				};
				const performance = { now() { throw new Error("performance.now() dans les animaux du bourg"); } };
				const random = new Proxy(Math, { get: (target, key) => (key === "random") ? () => { throw new Error("Math.random() dans les animaux du bourg"); } : target[key] });

				const load = file => readFileSync(directory + "/" + file);
				const json = file => JSON.parse(load(file).toString("utf8"));
				const pair = folder => {
					const bin = load(folder + "/models.bin");
					return { index: json(folder + "/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				};
				const common = pair("base/scene/static/model");
				const town = pair("accounting/town/static/model");

				const files = ["crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneGait.js", "accounting/town/static/js/town.js", "accounting/town/static/js/townVehicles.js", "accounting/town/static/js/townCurves.js", "accounting/town/static/js/townField.js", "accounting/town/static/js/townSeason.js", "accounting/town/static/js/townAnimals.js"];
				const source = files.map(file => load(file).toString("utf8")).join("\n");
				// L\'étiquette du cochon est un élément de la page, dont le saut ne lit que les deux enfants
				const element = () => ({ firstChild: { textContent: "" }, lastChild: { textContent: "" }, classList: { toggle() {} } });
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {}, createElement: element }, console, clearTimeout, matchMedia: () => ({ matches: false }), Date: Clockless, performance, Math: random, URLSearchParams });
				const { TownScene, TownPiggyBank, TownSeason, TownAnimals } = vm.runInContext(source + "\n;({ TownScene, TownPiggyBank, TownSeason, TownAnimals })", context);

				const months = (first, count) => {
					const [year, month] = first.split("-").map(Number);
					return Array.from({ length: count }, (_, index) => {
						const at = year * 12 + month - 1 + index;
						return Math.floor(at / 12) + "-" + String(at % 12 + 1).padStart(2, "0");
					});
				};

				// Les animaux tels que `TownScene.draw()` les monte, sur la paire du bourg et le cache de ses matières, puis la mare
				// comme `TownScene.dig()` la creuse, sur la paire commune
				const create = ({ moving = true, pond = true, drawnField = false, field = [] } = {}) => {
					const materials = new Map();
					const material = color => {
						if(materials.has(color) === false) {
							materials.set(color, new THREE.MeshToonMaterial({ color: new THREE.Color(color.startsWith("#") ? color : "#" + color) }));
						}
						return materials.get(color);
					};
					const build = slug => sceneBuildModel(THREE, town, slug);
					const animals = new TownAnimals(THREE, { build, material, drawnField, field, moving });
					if(pond) {
						animals.mount(sceneBuildModel, common);
					}
					return { animals, materials };
				};

				'.$scenario.'
			})().catch(error => {
				process.stderr.write(String(error.stack));
				process.exit(1);
			});
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve les animaux');

	}

}
?>

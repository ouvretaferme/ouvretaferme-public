<?php
namespace map;

/**
 * Les poules des poulaillers posés sur le plan (`static/js/scene.js`, `MapSceneHens`), éprouvées sous node sur leur vrai modèle et sur
 * l'emprise que le décor donne à ses éléments : combien elles sont, où elles vont, comment elles marchent et picorent, et ce qui les
 * fait partir. Leurs pattes, communes avec celles du bourg (`MapSceneHen`), s'éprouvent aussi dans `accounting/town/test/Animals.t.php`,
 * et la scène entière, son plafond de triangles, la photo et le clic, dans `SceneDetail`.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=Hens
 */
class HensTest extends \Test {

	/**
	 * Le devant du poulailler est chargé : une planche, une serre, une route, une clôture, une mare et un hangar. Chaque sommet de chaque
	 * poule se lit à chaque dixième de seconde, contre les emprises écrites en clair dans `yard`.
	 */
	public function testTwoMinutesOfWalkTouchNothing(): void {

		$result = $this->run('
			const scene = stage(yard.elements, yard);
			const seen = { hens: [], touched: {}, far: 0, crossed: 0, close: Infinity, walked: [0, 0, 0, 0, 0] };
			let before = null;
			for(let step = 0; step <= 1200; step++) {
				scene.frame(step * 100);
				const bodies = shapes(scene);
				seen.hens.push(bodies.length);
				bodies.forEach((body, rank) => {
					for(const [x, , z] of body) {
						for(const [name, [x0, n0, x1, n1]] of Object.entries(yard.closed)) {
							if(x > x0 && x < x1 && -z > n0 && -z < n1) {
								seen.touched[name] = (seen.touched[name] ?? 0) + 1;
							}
						}
						seen.far = Math.max(seen.far, Math.hypot(x - ramp.x, -z - ramp.n));
						seen.crossed += (-z < -9.5) ? 1 : 0;
					}
				});
				const at = places(scene);
				at.forEach(([x, z], a) => at.slice(a + 1).forEach(([x1, z1]) => { seen.close = Math.min(seen.close, Math.hypot(x - x1, z - z1)); }));
				before?.forEach(([x, z], rank) => { seen.walked[rank] += Math.hypot(at[rank][0] - x, at[rank][1] - z); });
				before = at;
			}
			emit({ ...seen, hens: [...new Set(seen.hens)] });
		');

		$this->assertEquals([5], $result['hens'] ?? NULL, 'cinq poules, d\'un bout à l\'autre');
		$this->assertEquals([], $result['touched'] ?? NULL, 'pas un sommet sur une planche, dans une serre, un hangar ou une mare, sur une route ou dans une clôture : '.json_encode($result['touched'] ?? NULL));
		$this->assertEquals(0, $result['crossed'] ?? NULL, 'aucune de l\'autre côté de la clôture');
		$this->assertTrue(($result['far'] ?? 99) < 6.5, 'à quelques mètres de la rampe : '.json_encode($result['far'] ?? NULL));
		$this->assertTrue(($result['close'] ?? 0) > 1.2, 'jamais l\'une dans l\'autre : '.json_encode($result['close'] ?? NULL));

		foreach($result['walked'] ?? [0] as $walked) {
			$this->assertTrue($walked > 1, 'et chacune marche, en mètres sur deux minutes : '.json_encode($result['walked'] ?? NULL));
		}

	}

	/**
	 * Le bout des doigts d'un pied au sol ne bouge pas d'une image à la suivante, le corps avance vers le bec, et rien ne saute.
	 */
	public function testTheyWalkWithoutSliding(): void {

		$result = $this->run('
			const scene = stage([coop()]);
			const seen = { planted: 0, slid: 0, sunk: 0, floating: 0, ahead: 1, jump: 0, acts: {} };
			let before = null;
			for(let step = 0; step <= 60 * 60; step++) {
				scene.frame(step / 60 * 1000);
				const now = scene.hens.map((hen, rank) => ({ act: hen.act, nose: nose(scene, rank), at: places(scene)[rank], toes: toes(scene, rank) }));
				now.forEach(({ act, nose, at, toes }, rank) => {
					seen.acts[act] = (seen.acts[act] ?? 0) + 1;
					const last = before?.[rank];
					if(last === undefined) {
						return;
					}
					const [dx, dz] = [at[0] - last.at[0], at[1] - last.at[1]], gone = Math.hypot(dx, dz);
					seen.jump = Math.max(seen.jump, gone);
					if(gone > .004) {
						seen.ahead = Math.min(seen.ahead, (dx * nose[0] + dz * nose[1]) / gone);
					}
					const down = toes.map(([x, y, z], foot) => {
						const up = y - scene.geometry.height(x, -z);
						seen.sunk = Math.min(seen.sunk, up);
						if(up < .004 && last.act === act && act !== "scratch") {
							const [x0, y0, z0] = last.toes[foot];
							if(y0 - scene.geometry.height(x0, -z0) < .004) {
								seen.planted++;
								seen.slid = Math.max(seen.slid, Math.hypot(x - x0, z - z0));
							}
						}
						return up;
					});
					// Une poule garde un pied au sol
					seen.floating = Math.max(seen.floating, Math.min(...down));
				});
				before = now;
			}
			emit(seen);
		');

		$this->assertEquals(['look', 'peck', 'scratch', 'walk'], $this->sort(array_keys($result['acts'] ?? [])), 'elles marchent, picorent, grattent et s\'arrêtent');
		$this->assertTrue(($result['planted'] ?? 0) > 10000, 'assez de pieds posés pour juger : '.json_encode($result['planted'] ?? NULL));
		$this->assertTrue(($result['slid'] ?? 1) < .003, 'un pied posé ne glisse pas, en mètres d\'une image à la suivante : '.json_encode($result['slid'] ?? NULL));
		$this->assertTrue(($result['sunk'] ?? -1) > -.01 and ($result['floating'] ?? 1) < .02, 'ni enfoncées ni en l\'air, d\'une image à l\'autre : '.json_encode($result));
		$this->assertTrue(($result['ahead'] ?? 0) > .9, 'le bec devant : '.json_encode($result['ahead'] ?? NULL));
		$this->assertTrue(($result['jump'] ?? 1) < .03, 'sans un saut d\'une image à la suivante : '.json_encode($result['jump'] ?? NULL));

	}

	/**
	 * Un sol qui monte de dix mètres sur cent vers l'est : chaque pied se pose sur le sien, sous la cheville.
	 */
	public function testEachFootStandsOnItsOwnGround(): void {

		$result = $this->run('
			const scene = stage([coop()], { height: (x, n) => .1 * x + 40 });
			let [under, over] = [Infinity, -Infinity];
			for(let step = 0; step <= 20 * 60; step++) {
				scene.frame(step / 20 * 1000);
				scene.hens.forEach((hen, rank) => {
					const soles = ["pied-g", "pied-d"].map(name => place(scene, rank, names.indexOf(name), [0, -baked.index.models.poule.pivots[name][1], 0])).map(([x, y]) => y - .1 * x - 40);
					if(hen.act !== "walk") {
						under = Math.min(under, ...soles);
						over = Math.max(over, Math.min(...soles));
					}
				});
			}
			emit([under, over]);
		');

		$this->assertTrue(($result[0] ?? -1) > -.005 and ($result[1] ?? 1) < .005, 'le pied du haut et celui du bas touchent chacun leur sol : '.json_encode($result));

	}

	public function testTheBeakReachesTheGrass(): void {

		$result = $this->run('
			const scene = stage([coop()]);
			const lowest = {};
			let reach = 0;
			for(let step = 0; step <= 1800; step++) {
				scene.frame(step / 15 * 1000);
				shapes(scene, "tete").forEach((head, rank) => {
					const { act, stance } = scene.hens[rank];
					lowest[act] = Math.min(lowest[act] ?? Infinity, ...head.map(([, y]) => y));
					reach = Math.max(reach, ...head.map(([x, , z]) => Math.hypot(x - stance.x, z - stance.z)));
				});
			}
			emit({ ...lowest, spare: MapSceneHens.ROOM - reach });
		');

		$this->assertTrue(abs($result['peck'] ?? 1) < .03, 'le bec d\'une poule qui picore touche l\'herbe : '.json_encode($result));
		$this->assertTrue(($result['look'] ?? 0) > .4 and ($result['walk'] ?? 0) > .4, 'et sa tête est haute quand elle regarde ou marche : '.json_encode($result));
		$this->assertTrue(($result['spare'] ?? -1) >= 0, 'sans sortir de la place gardée libre autour d\'elle : '.json_encode($result));

	}

	public function testNoCoopNoHen(): void {

		$result = $this->run('
			const without = stage([element("arbre", { x: 3, n: 0 }, 2, 2)]);
			const bare = stage([]);
			for(let time = 0; time < 3000; time += 100) {
				without.frame(time);
				bare.frame(time);
			}
			const scene = stage([coop()]);
			scene.frame(0);
			emit({ without: [without.parent.children.length, without.scene.mesh], bare: bare.parent.children.length, coop: drawn(scene), colors: colors(scene) });
		');

		$this->assertEquals([[0, NULL], 0], [$result['without'] ?? NULL, $result['bare'] ?? NULL], 'sans poulailler, rien ne se monte');
		$this->assertEquals([1, 3780], $result['coop'] ?? NULL, 'avec un, cinq poules de 756 triangles en un seul appel');
		$this->assertEquals(['b9553a' => 2, 'e2b74e' => 1, 'f6f3ea' => 2], $result['colors'] ?? NULL, 'deux blanches, deux rousses et une dorée');

	}

	/**
	 * Une planche à moins d'un mètre de la rampe et une clôture serrée : la place manque. Le témoin est le même poulailler au large.
	 */
	public function testLessRoomFewerHens(): void {

		$result = $this->run('
			const count = (elements, beds = []) => {
				const scene = stage(elements, { beds });
				scene.frame(0);
				return places(scene).map(([x, z]) => [Math.round((x - ramp.x) * 10) / 10, Math.round((-z - ramp.n) * 10) / 10]);
			};
			const fence = line => element("cloture", { x: 0, n: 0 }, 0, 0, { path: line, thick: .3 });
			emit({
				open: count([coop()]).length,
				buried: count([coop()], [rectangle(-12, -14, 14, 9)]).length,
				tight: count([coop(), fence([{ x: -3, n: 6 }, { x: -3, n: -7.6 }, { x: 3.2, n: -7.6 }, { x: 3.2, n: 6 }])]),
				beside: count([coop(), fence([{ x: -20, n: -7 }, { x: 20, n: -7 }])])
			});
		');

		$this->assertEquals([5, 0], [$result['open'] ?? NULL, $result['buried'] ?? NULL], 'cinq au large, aucune au milieu d\'une planche');
		$this->assertTrue(count($result['tight'] ?? []) >= 1 and count($result['tight']) < 5, 'dans une cour étroite, moins de cinq : '.json_encode($result['tight'] ?? NULL));
		$this->assertTrue(count($result['beside'] ?? []) >= 3, 'contre une clôture, il en reste : '.json_encode($result['beside'] ?? NULL));

		foreach($result['beside'] ?? [] as [, $n]) {
			$this->assertTrue($n > -2.7, 'et aucune derrière elle, où la rampe ne mène pas : '.json_encode($result['beside']));
		}

	}

	public function testTwentyHensAtMost(): void {

		$result = $this->run('
			const elements = [0, 1, 2, 3, 4].map(rank => coop({ x: rank * 40, n: 0 }));
			const scene = stage(elements);
			const around = () => { scene.frame(clock += 100); return elements.map(({ p }) => places(scene).filter(([x]) => Math.abs(x - p.x) < 12).length); };
			let clock = 0;
			const all = around(), call = drawn(scene);
			hidden.add(elements[1]);
			emit({ all, call, masked: around() });
		');

		$this->assertEquals([[5, 5, 5, 5, 0], [1, 15120]], [$result['all'] ?? NULL, $result['call'] ?? NULL], 'cinq par poulailler et vingt sur le plan, en un seul appel');
		$this->assertEquals([5, 0, 5, 5, 5], $result['masked'] ?? NULL, 'un poulailler masqué ou en ruine perd les siennes, et le cinquième a sa place');

	}

	/**
	 * Un hangar posé sur l'herbe où mène la rampe, puis masqué : les poules y vont comme s'il n'existait pas.
	 */
	public function testAHiddenShedLeavesThemTheGrass(): void {

		$result = $this->run('
			const shed = element("hangar", { x: ramp.x, n: ramp.n - 4 }, 30, 14), elements = [shed, coop()];
			const count = elements => { const scene = stage(elements); scene.frame(0); return places(scene); };
			const [free, held] = [count([coop()]), count(elements)];
			hidden.add(shed);
			emit({ free, held: held.length, masked: count(elements) });
		');

		$this->assertEquals([5, 0], [count($result['free'] ?? []), $result['held'] ?? NULL], 'cinq poules sans hangar, aucune dessous');
		$this->assertEquals($result['free'] ?? NULL, $result['masked'] ?? NULL, 'le hangar masqué, les mêmes aux mêmes places que sans lui');

	}

	/**
	 * Le poulailler tiré à la souris change de place à chaque image, et l'outil du décor le tourne et l'agrandit sans prévenir personne.
	 */
	public function testTheyFollowTheirCoop(): void {

		$result = $this->run('
			const [moved, other] = [coop(), coop({ x: 60, n: 0 })], elements = [moved, other];
			const scene = stage(elements);
			let clock = 0;
			const frame = () => { scene.frame(clock += 50); return places(scene); };
			const round = value => Math.round(value * 1000) / 1000;
			// Les places d\'une couvée dans le repère de son poulailler
			const seen = (list, { p, angle }) => list.map(([x, z]) => { const [dx, dn] = [x - p.x, -z - p.n]; return [round(dx * Math.cos(angle) + dn * Math.sin(angle)), round(dn * Math.cos(angle) - dx * Math.sin(angle))]; });
			const start = frame(), dragged = [];
			for(let step = 1; step <= 20; step++) {
				moved.p = { x: 0, n: -step };
				dragged.push(JSON.stringify(seen(frame().slice(0, 5), moved)));
			}
			moved.angle = 1;
			const turned = seen(frame().slice(0, 5), moved);
			moved.size = 2;
			const grown = Math.min(...frame().slice(0, 5).map(([x, z]) => Math.hypot(x - moved.p.x, -z - moved.p.n)));
			const away = frame().slice(5).map(([x, z], rank) => Math.hypot(x - start[5 + rank][0], z - start[5 + rank][1]));
			elements.splice(0, 1);
			const left = frame();
			elements.splice(0, 1);
			frame();
			emit({ first: seen(start.slice(0, 5), { p: { x: 0, n: 0 }, angle: 0 }), dragged: [...new Set(dragged)].map(value => JSON.parse(value)), turned, grown, away: Math.max(...away), left: [left.length, Math.min(...left.map(([x]) => x)) > 45], none: [scene.hens.length, scene.mesh.visible] });
		');

		$this->assertEquals([$result['first'] ?? NULL], $result['dragged'] ?? [], 'le poulailler déplacé emmène ses cinq poules, chacune à sa place devant la rampe');
		$this->assertEquals($result['first'] ?? NULL, $result['turned'] ?? [], 'tourné, il les tourne avec lui');
		$this->assertTrue(($result['grown'] ?? 0) > 6, 'agrandi, elles restent devant et non dedans : '.json_encode($result['grown'] ?? NULL));
		$this->assertTrue(($result['away'] ?? 9) < 2.5, 'celles du voisin restent où elles vivent : '.json_encode($result['away'] ?? NULL));
		$this->assertEquals([[5, TRUE], [0, FALSE]], [$result['left'] ?? NULL, $result['none'] ?? NULL], 'un poulailler retiré emporte les siennes, le dernier les emporte toutes');

	}

	/**
	 * Un obstacle posé, le sol que le paysage ferme et les maisons qu'il bâtit arrivent après elles.
	 */
	public function testTheyLeaveWhatClosesUnderThem(): void {

		$result = $this->run('
			const west = p => p.x < ramp.x;
			const count = act => {
				const elements = [coop()], scene = stage(elements);
				scene.frame(0);
				const before = places(scene).filter(([x]) => x < ramp.x - .8).length;
				act(scene, elements);
				scene.frame(50);
				return [before > 0, places(scene).filter(([x]) => x < ramp.x - .8).length, places(scene).length > 0];
			};
			emit([
				count((scene, elements) => { elements.push(element("mare", { x: ramp.x - 6, n: ramp.n }, 12, 20)); }),
				count(scene => { scene.meadow.barred = west; }),
				count(scene => { scene.landscape = { hamlet: { clear: (x, n, r) => x - r > ramp.x } }; })
			]);
		');

		$this->assertEquals([[TRUE, 0, TRUE], [TRUE, 0, TRUE], [TRUE, 0, TRUE]], $result, 'une mare posée, une route du paysage et une maison voisine vident leur côté, les autres restent');

	}

	/**
	 * Une pancarte plantée devant la rampe, puis l'enseigne que le paysage déplace après elles : aucun sommet dans leurs pieds. Le témoin est
	 * le même poulailler sans elles, dont les poules y passent.
	 */
	public function testTheyKeepOffTheSigns(): void {

		$result = $this->run('
			const post = { x: ramp.x - 1.5, n: ramp.n - 1.5 };
			const foot = [{ x: ramp.x, n: ramp.n - 3 }, { x: ramp.x + 3, n: ramp.n - 3 }];
			const inside = (x, n) => [Math.abs(x - post.x) < .3 && Math.abs(n - post.n) < .3, x > foot[0].x && x < foot[1].x && Math.abs(n - foot[0].n) < .3];
			const touched = (boards, sign) => {
				const scene = stage([coop()], { boards }), seen = [0, 0];
				scene.frame(0);
				scene.scene.decor.sign = sign;
				for(let step = 1; step <= 1200; step++) {
					scene.frame(step * 100);
					shapes(scene).forEach(body => body.forEach(([x, , z]) => inside(x, -z).forEach((held, rank) => { seen[rank] += held ? 1 : 0; })));
				}
				return [scene.hens.length, seen.map(count => count > 0)];
			};
			emit([touched([], { footprint: [] }), touched([{ base: post }], { footprint: [...foot, ...foot] })]);
		');

		$this->assertEquals([5, [TRUE, TRUE]], $result[0] ?? NULL, 'sans elles, les poules passent là');
		$this->assertEquals([FALSE, FALSE], $result[1][1] ?? NULL, 'aucune dans le pied d\'une pancarte, ni dans celui de l\'enseigne déplacée');
		$this->assertTrue(($result[1][0] ?? 0) >= 3, 'et il en reste devant la rampe : '.json_encode($result[1][0] ?? NULL));

	}

	/**
	 * Deux poulaillers côte à côte : dix poules sur la même herbe, dont les routes ne se coupent pas.
	 */
	public function testTwoFlocksShareTheGrass(): void {

		$result = $this->run('
			const scene = stage([coop(), coop({ x: 5, n: 0 })]);
			let close = Infinity;
			for(let step = 0; step <= 6000; step++) {
				scene.frame(step * 100);
				const at = places(scene);
				at.forEach(([x, z], a) => at.slice(a + 1).forEach(([x1, z1]) => { close = Math.min(close, Math.hypot(x - x1, z - z1)); }));
			}
			emit([scene.hens.length, close]);
		');

		$this->assertTrue(($result[0] ?? 0) >= 8, 'elles tiennent à huit au moins : '.json_encode($result));
		$this->assertTrue(($result[1] ?? 0) > 1.2, 'jamais l\'une dans l\'autre en dix minutes : '.json_encode($result));

	}

	/**
	 * Un onglet laissé dix minutes, puis une image : chacune reprend où elle en était.
	 */
	public function testAReturningTabDoesNotJump(): void {

		$result = $this->run('
			const scene = stage([coop()]);
			let clock = 0, jump = 0, walking = 0;
			for(let turn = 0; turn < 20; turn++) {
				for(let step = 0; step < 30; step++) {
					scene.frame(clock += 100);
				}
				const before = places(scene);
				walking += scene.hens.filter(({ act }) => act === "walk").length;
				scene.frame(clock += 600000);
				places(scene).forEach(([x, z], rank) => { jump = Math.max(jump, Math.hypot(x - before[rank][0], z - before[rank][1])); });
			}
			emit({ walking, jump });
		');

		$this->assertTrue(($result['walking'] ?? 0) > 5, 'des poules marchaient au départ : '.json_encode($result));
		$this->assertTrue(($result['jump'] ?? 9) < .1, 'aucune ne saute au retour, en mètres : '.json_encode($result));

	}

	/**
	 * Ce que la carte graphique reçoit : sans un envoi à chaque image, les poules restent figées à l'écran quand leurs places changent en
	 * mémoire, et three les retire selon l'emprise de leur première image s'il la garde.
	 */
	public function testTheCardReceivesEachFrame(): void {

		$result = $this->run('
			const elements = [coop(), coop({ x: 40, n: 0 })], scene = stage(elements);
			scene.frame(0);
			const { mesh, texture } = scene, before = [mesh.instanceMatrix.version, texture.version];
			scene.frame(16);
			const sent = [mesh.instanceMatrix.version - before[0], texture.version - before[1]], painted = mesh.instanceColor.version;
			hidden.add(elements[0]);
			scene.frame(32);
			emit({ sent, colors: mesh.instanceColor.version > painted, culled: mesh.frustumCulled });
		');

		$this->assertEquals([1, 1], $result['sent'] ?? NULL, 'les places et les os partent une fois par image');
		$this->assertTrue($result['colors'] ?? FALSE, 'et les plumages quand les poules changent de rang');
		$this->assertFalse($result['culled'] ?? TRUE, 'three ne les retire pas sur une emprise périmée');

	}

	/**
	 * Le corps et les pattes d'une poule qui regarde ou qui tapote l'herbe ne se recalculent pas, et cela ne se voit pas : les mêmes poules,
	 * qu'on oblige à tout recalculer à chaque image, envoient à la carte les mêmes places et les mêmes os. La vue les perd le temps de chaque
	 * marche de la première, qui reparait arrêtée ailleurs.
	 */
	public function testAStandingHenKeepsItsLegs(): void {

		$result = $this->run('
			const { step: fold } = MapSceneHen;
			let legs = 0;
			MapSceneHen.step = (...given) => { legs++; fold(...given); };
			const [first, scene, whole] = [stage([coop()]), stage([coop()]), stage([coop()])];
			// Elles vivent pareil d\'un montage à l\'autre, vues ou non
			const walking = Array.from({ length: 60 * 60 }, (_, step) => { first.frame(step / 60 * 1000); return first.hens[0].act === "walk"; });
			const seen = { kept: 0, whole: 0, differ: 0, away: 0 };
			for(const [step, lost] of walking.entries()) {
				camera.position.x = lost ? 5000 : 0;
				legs = 0;
				scene.frame(step / 60 * 1000);
				seen.kept += legs;
				legs = 0;
				whole.scene.hens.forEach(hen => { hen.held.lean = null; });
				whole.frame(step / 60 * 1000);
				seen.whole += legs;
				const print = ({ mesh, data }) => JSON.stringify([[...mesh.instanceMatrix.array.subarray(0, 80)], [...data.subarray(0, 5 * 96)]]);
				seen.differ += (print(scene) === print(whole)) ? 0 : 1;
				seen.away += (lost && walking[step - 1] === false) ? 1 : 0;
			}
			camera.position.x = 0;
			emit(seen);
		');

		$this->assertEquals(0, $result['differ'] ?? NULL, 'aucune image ne diffère d\'un calcul entier : '.json_encode($result));
		$this->assertTrue(($result['away'] ?? 0) >= 3, 'la première a marché plusieurs fois hors de la vue : '.json_encode($result['away'] ?? NULL));
		$this->assertTrue(($result['whole'] ?? 0) > 10000 and ($result['kept'] ?? INF) < .75 * $result['whole'], 'et un quart au moins des pattes ne se recalcule pas : '.json_encode($result));

	}

	/**
	 * Vues de loin, elles ne se posent qu'une image sur deux à soixante par seconde, une sur trois à cent vingt et à chacune à trente, à
	 * intervalle égal. De près, toujours à chacune. Ce qu'elles font ne dépend pas de la vue : la minute écoulée, chacune est au même
	 * endroit.
	 */
	public function testAFarHenPosesEveryOtherImage(): void {

		$result = $this->run('
			const play = (pixels, rate) => {
				const scene = stage([coop()]);
				scene.frame(0, pixels);
				const before = [scene.texture.version, scene.mesh.instanceMatrix.version];
				let missed = 0;
				for(let step = 1; step <= 60 * rate; step++) {
					scene.frame(step / rate * 1000, pixels);
					missed += (drawn(scene)[0] === 1) ? 0 : 1;
				}
				return { sent: [scene.texture.version - before[0], scene.mesh.instanceMatrix.version - before[1]], missed, places: places(scene) };
			};
			const [far, slow, fast, near, close] = [play(14, 60), play(14, 30), play(14, 120), play(16, 60), play(65, 60)];
			// Un second poulailler arrive entre deux poses : les rangs changent, et les os partent avec eux
			const elements = [coop()], joined = stage(elements);
			joined.frame(0, 14);
			elements.unshift(coop({ x: 40, n: 0 }));
			const sent = joined.texture.version;
			joined.frame(16, 14);
			emit({ sent: [far, slow, fast, near, close].map(({ sent }) => sent), missed: [far, slow, fast, near, close].map(({ missed }) => missed), same: JSON.stringify(far.places) === JSON.stringify(close.places), joined: [joined.hens.length, joined.texture.version - sent] });
		');

		$this->assertEquals([[1800, 1800], [1800, 1800], [2400, 2400], [3600, 3600], [3600, 3600]], $result['sent'] ?? NULL, 'de loin, une image sur deux à soixante par seconde, toutes à trente et une sur trois à cent vingt ; de près, toutes');
		$this->assertEquals([0, 0, 0, 0, 0], $result['missed'] ?? NULL, 'elles restent à l\'écran entre deux poses');
		$this->assertEquals([10, 1], $result['joined'] ?? NULL, 'et celles qui changent de rang se posent aussitôt');
		$this->assertTrue($result['same'] ?? FALSE, 'elles vont au même endroit, vues de loin ou de près');

	}

	/**
	 * Chercher où marcher ne trace que les routes dont le bout est libre, et lire ce qui entoure le poulailler ne mesure pas les planches de
	 * l'autre bout du plan. Une planche si longue qu'elle commence au loin et passe sous elles compte toujours.
	 */
	public function testTheySpareWhatTheyDoNotNeed(): void {

		$result = $this->run('
			const { trace } = MapSceneHen, { corners } = MapSceneDecor;
			let [traced, measured] = [0, 0];
			MapSceneHen.trace = (...given) => { traced++; return trace(...given); };
			MapSceneDecor.corners = (...given) => { measured++; return corners(...given); };

			const walks = new Set(), scene = stage(yard.elements, yard);
			for(let step = 0; step <= 6000; step++) {
				scene.frame(step * 100);
				scene.hens.forEach(({ walk }) => { if(walk !== null) { walks.add(walk); } });
			}

			// Un plan qui a déjà un poulailler les monte avant sa première image, et rien ne s\'en voit tant que son modèle n\'est pas arrivé
			const waiting = stage([{ ...coop(), root: null }]), mounted = [waiting.mesh !== null, stage([]).mesh !== null];
			waiting.frame(0);
			mounted.push(drawn(waiting)[0]);

			const beds = Array.from({ length: 400 }, (_, rank) => rectangle(100 + rank * 2, 0, 101 + rank * 2, 30));
			const read = beds => { measured = 0; const scene = stage([coop()], { beds }); scene.frame(0); return [measured, scene.hens.length]; };
			// En biais, ses deux côtés comptent pour l\'atteindre
			const half = Math.SQRT1_2, slanted = { origin: { x: ramp.x - 75, n: ramp.n }, u: { x: half, n: half }, w: { x: half, n: -half }, length: 60, width: 60 };
			emit({ traced, walks: walks.size, alone: read([]), among: read(beds), under: [rectangle(-60, -60, 60, 60), slanted].map(bed => read([bed])[1]), mounted });
		');

		$this->assertTrue(($result['walks'] ?? 0) > 100, 'assez de marches pour juger : '.json_encode($result));
		$this->assertTrue(($result['traced'] ?? INF) < 5 * $result['walks'], 'peu de routes tracées par marche, sans celles dont le bout est pris : '.json_encode($result));
		$this->assertEquals($result['alone'] ?? NULL, $result['among'] ?? [], 'quatre cents planches au loin ne coutent aucune mesure');
		$this->assertEquals(5, $result['among'][1] ?? NULL, 'et les cinq poules sont là');
		$this->assertEquals([0, 0], $result['under'] ?? NULL, 'aucune sur une planche qui commence à soixante mètres et passe devant la rampe, droite ou en biais');

		$this->assertEquals([TRUE, FALSE, 0], $result['mounted'] ?? NULL, 'leur géométrie se monte avec la scène, au seul plan qui a un poulailler, et ne se dessine pas sans elles');

	}

	/**
	 * « Moins d'animations » les tient dans des poses qui diffèrent, à toute heure les mêmes.
	 */
	public function testTheyStandStillWithoutAnimation(): void {

		$result = $this->run('
			const scene = stage([coop()], { still: true });
			scene.frame(0);
			const print = () => JSON.stringify([scene.mesh.instanceMatrix.array, scene.data].map(array => [...array]));
			const first = print();
			for(let time = 0; time < 30000; time += 500) {
				scene.frame(time);
			}
			emit({ same: print() === first, heads: shapes(scene, "tete").map(head => Math.min(...head.map(([, y]) => y))) });
		');

		$this->assertEquals([TRUE, 5], [$result['same'] ?? NULL, count($result['heads'] ?? [])], 'les cinq sont là et rien ne bouge');
		$this->assertTrue(min($result['heads'] ?? [1]) < .1 and max($result['heads'] ?? [0]) > .4, 'certaines picorent, d\'autres ont la tête haute : '.json_encode($result['heads'] ?? NULL));

	}

	public function testTheyLeaveBeforeBecomingADot(): void {

		$result = $this->run('
			const scene = stage([coop()]);
			emit([40, 14, 9, 8, 3].map((pixels, step) => {
				scene.frame(step * 100, pixels);
				return [drawn(scene)[0], scene.mesh.visible && scene.mesh.count === 5];
			}));
		');

		$this->assertEquals([[1, TRUE], [1, TRUE], [1, TRUE], [0, TRUE], [0, TRUE]], $result, 'elles se dessinent tant qu\'elles font huit pixels, et leur place reste comptée au-delà');

	}

	/**
	 * Trois poulaillers, le dernier hors du cadre. Le premier retiré, les poules du dernier prennent dans le maillage les rangs de celles du
	 * deuxième, que la caméra voit : elles ne se dessinent pas à leur place.
	 */
	public function testOnlyTheHensInTheFrameAreDrawn(): void {

		$result = $this->run('
			const elements = [coop(), coop({ x: 60, n: 0 }), coop({ x: 900, n: 0 })], scene = stage(elements);
			// Ce que chaque poulailler montre de ses poules : un maillage réduit à un point ne se dessine pas
			const seen = () => scene.scene.flocks.map(({ hens, foot }) => shapes(scene).filter((shape, rank) => hens.includes(scene.hens[rank]) && new Set(shape.map(([x]) => x.toFixed(2))).size > 1).map(shape => Math.round(shape[0][0] - foot.x)));
			scene.frame(0);
			const [first, second, away] = seen();
			elements.splice(0, 1);
			scene.frame(50);
			const [kept, still] = seen();
			emit([[first.length, second.length, away.length], kept.length, kept.every(x => Math.abs(x) < 7), still.length]);
		');

		$this->assertEquals([[5, 5, 0], 5, TRUE, 0], $result, 'le poulailler que la caméra ne voit pas n\'en dessine aucune, avant comme après');

	}

	/**
	 * Le nuanceur tient dans WebGL 2, que la scène exige, et ce que three lui donne à remplacer y est bien.
	 */
	public function testTheirShaderReadsTheBones(): void {

		$result = $this->run('
			const scene = stage([coop()]);
			scene.frame(0);
			const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader };
			scene.mesh.material.onBeforeCompile(shader);
			// Par os, les sommets de plumage et les autres
			const { henBone, henFeather } = scene.mesh.geometry.attributes, feathers = Object.fromEntries(names.map(name => [name, [0, 0]]));
			for(let i = 0; i < henBone.count; i++) {
				feathers[names[henBone.getX(i)]][1 - henFeather.getX(i)]++;
			}
			emit({ left: ["color_vertex", "beginnormal_vertex", "begin_vertex"].filter(name => shader.vertexShader.includes("#include <" + name + ">")), bones: shader.uniforms.henBones.value === scene.texture, source: scene.source.onBeforeCompile === scene.mesh.material.onBeforeCompile, feathers });
		');

		$this->assertEquals([[], TRUE, FALSE], [$result['left'] ?? NULL, $result['bones'] ?? NULL, $result['source'] ?? NULL], 'le plumage, les normales et les places se lisent dans les os, sans toucher à la matière de l\'équipe');
		$this->assertEquals(['corps' => [1068, 48], 'cuisse-d' => [48, 0], 'cuisse-g' => [48, 0], 'pied-d' => [0, 24], 'pied-g' => [0, 24], 'tarse-d' => [0, 18], 'tarse-g' => [0, 18], 'tete' => [498, 474]], $result['feathers'] ?? NULL, 'le plumage prend la couleur de chacune, le bec, la crête, l\'oeil et les pattes gardent la leur');

	}

	public function testTheirGeometryLeavesWithTheScene(): void {

		$result = $this->run('
			const scene = stage([coop()]), none = stage([]);
			scene.frame(0);
			none.frame(0);
			let freed = 0;
			for(const held of [scene.mesh, scene.mesh.geometry, scene.mesh.material, scene.texture]) {
				held.addEventListener("dispose", () => freed++);
			}
			const before = scene.parent.children.length;
			scene.dispose();
			none.dispose();
			emit([before, freed, scene.parent.children.length]);
		');

		$this->assertEquals([1, 4, 0], $result, 'la scène fermée rend leur maillage, sa géométrie, sa matière et leurs os');

	}

	private function sort(array $values): array {
		sort($values);
		return $values;
	}

	/**
	 * Joue un scénario sous node, `x` vers l'est et `n` vers le nord. Il dispose de :
	 * - `coop(p)`, un poulailler tel que `MapSceneDecor` le monte, son devant au sud, `ramp`, le pied de sa rampe quand il est à l'origine, et
	 *   `element(kit, p, width, depth, more)`, un autre élément du décor ;
	 * - `rectangle(x0, n0, x1, n1)`, une planche ou une serre ;
	 * - `yard`, un poulailler entouré d'obstacles : `elements`, `beds` et `plots`, et `closed`, leurs emprises `[x0, n0, x1, n1]` écrites en
	 *   clair ;
	 * - `stage(elements, { beds, plots, height, still, boards })`, les poules d'un plan, `boards` ses pancartes, et `hidden`, les éléments que
	 *   le décor masque. Sa méthode `frame(time, pixels)` joue une image à la suite du pré, vue par `camera`, à l'aplomb de l'origine ;
	 * - `drawn(scene)`, les appels et les triangles que la caméra dessine, et `colors(scene)`, le nombre de poules par plumage ;
	 * - `shapes(scene, bone)`, les sommets de chaque poule dans la scène, tels que le nuanceur les place, ou ceux d'un seul os ;
	 * - `places(scene)`, `[x, z]` de chaque poule, `nose(scene, rank)`, la direction de son bec, et `toes(scene, rank)`, le bout de ses doigts.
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

				const source = ["base/scene/static/js/plan.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneFauna.js", "production/map/static/js/sceneGait.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const { MapSceneHens, MapSceneHen, MapSceneFauna, MapSceneDecor, MapSceneMeadow } = vm.runInContext(source + "\n;({ MapSceneHens, MapSceneHen, MapSceneFauna, MapSceneDecor, MapSceneMeadow })", vm.createContext({ window: {}, document: { addEventListener: () => {} }, console }));

				const bin = readFileSync(directory + "/base/scene/static/model/models.bin");
				const baked = { index: JSON.parse(readFileSync(directory + "/base/scene/static/model/models.json", "utf8")), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const socle = { baked, addons, figure: sceneCreateFigure(THREE, addons, sceneCreateGeometry(THREE, addons), sceneBuildModel) };

				const element = (kit, p, width, depth, more = {}) => ({ kit, def: MapSceneDecor.KITS[kit], root: {}, p, angle: 0, size: 1, width, depth, ...more });
				const [low, high] = baked.index.models["poulailler-mobile"].box;
				const coop = (p = { x: 0, n: 0 }) => {
					const made = element("poulailler-mobile", p, 0, 0);
					// L\'emprise suit la taille, comme `MapSceneDecor.build()` la pose
					Object.defineProperties(made, { width: { get: () => (high[0] - low[0]) * made.size }, depth: { get: () => (high[2] - low[2]) * made.size } });
					return made;
				};
				const ramp = { x: 1.16 - (low[0] + high[0]) / 2, n: (low[2] + high[2]) / 2 - 5.01 };
				const rectangle = (x0, n0, x1, n1) => ({ origin: { x: x0, n: n0 }, u: { x: 1, n: 0 }, w: { x: 0, n: 1 }, length: x1 - x0, width: n1 - n0 });

				const yard = {
					elements: [
						coop(),
						element("route", { x: 0, n: 0 }, 0, 0, { path: [{ x: 7, n: -20 }, { x: 7, n: 20 }], thick: 2 }),
						element("cloture", { x: 0, n: 0 }, 0, 0, { path: [{ x: -20, n: -9.5 }, { x: 20, n: -9.5 }], thick: .2 }),
						element("mare", { x: -5, n: -7 }, 3, 2),
						element("hangar", { x: -6.5, n: 1 }, 5, 6)
					],
					beds: [rectangle(-1.2, -8.8, 0, -7.6)],
					plots: new Map([[1, { plot: { mode: "greenhouse" }, rectangle: rectangle(4, -9, 5, -8) }], [2, { plot: { mode: "open-field" }, rectangle: rectangle(-20, -20, 20, 20) }]]),
					closed: { route: [6, -20, 8, 20], cloture: [-20, -9.6, 20, -9.4], mare: [-6.5, -8, -3.5, -6], hangar: [-9, -2, -4, 4], planche: [-1.2, -8.8, 0, -7.6], serre: [4, -9, 5, -8], poulailler: [low[0] - (low[0] + high[0]) / 2, -(high[2] - low[2]) / 2, high[0] - (low[0] + high[0]) / 2, (high[2] - low[2]) / 2] }
				};

				const hidden = new Set();
				const camera = new THREE.OrthographicCamera(-500, 500, 500, -500, .1, 2000);
				camera.position.set(0, 500, 0);
				camera.lookAt(0, 0, 0);

				const stage = (elements, { beds = [], plots = new Map(), height = () => 0, still = false, boards = [] } = {}) => {

					const geometry = { beds, plots, height };
					const meadow = { print: null, barred: null, footprints: [], areas: new WeakMap() };
					const made = { geometry, meadow, landscape: null, parent: new THREE.Group() };
					const seen = e => hidden.has(e) === false;
					const decor = { elements, shows: seen, laid: seen, boards, sign: { footprint: [] } };

					made.scene = new MapSceneHens({
						THREE, socle, material: new THREE.MeshToonMaterial({ vertexColors: true }), geometry, meadow, still, parent: made.parent,
						decor,
						fauna: Object.assign(Object.create(MapSceneFauna.prototype), { projection: new THREE.Matrix4(), probe: new THREE.Vector3() }),
						landscape: () => made.landscape
					});

					// Le pré relit les emprises du décor avant elles : ce qu\'il en écrit change quand l\'une d\'elles change
					made.frame = (time, pixels = 40) => {
						meadow.print = JSON.stringify(elements.map(({ p, angle, size, path, width }) => [p, angle, size, path, width]));
						meadow.footprints = MapSceneMeadow.prototype.occupied.call({ decor, areas: meadow.areas });
						made.scene.frame(time, pixels, camera);
					};
					made.dispose = () => made.scene.dispose();

					for(const name of ["hens", "mesh", "data", "texture", "source"]) {
						Object.defineProperty(made, name, { get: () => made.scene[name] });
					}

					return made;

				};

				const drawn = ({ parent }) => {
					const meshes = parent.children.filter(mesh => mesh.visible && mesh.layers.test(camera.layers));
					return [meshes.length, meshes.reduce((sum, mesh) => sum + mesh.count * mesh.geometry.attributes.position.count / 3, 0)];
				};
				const colors = ({ mesh }) => {
					const found = {}, color = new THREE.Color();
					for(let rank = 0; rank < mesh.count; rank++) {
						mesh.getColorAt(rank, color);
						found[color.getHexString()] = (found[color.getHexString()] ?? 0) + 1;
					}
					return Object.fromEntries(Object.entries(found).sort(([a], [b]) => (a < b) ? -1 : 1));
				};

				// Un sommet comme le nuanceur le place : ses os lus dans la texture, puis l\'instance
				const names = Object.keys(baked.index.models.poule.pivots);
				const place = ({ mesh: { instanceMatrix: { array: m } }, data }, rank, bone, [x, y, z]) => {
					const at = (rank * names.length + bone) * 12, to = rank * 16;
					const [bx, by, bz] = [0, 4, 8].map(row => data[at + row] * x + data[at + row + 1] * y + data[at + row + 2] * z + data[at + row + 3]);
					return [0, 1, 2].map(row => m[to + row] * bx + m[to + 4 + row] * by + m[to + 8 + row] * bz + m[to + 12 + row]);
				};
				// Les sommets du modèle, une fois chacun
				let points = null;
				const shapes = (scene, only = null) => {
					if(points === null) {
						const { position, henBone } = scene.mesh.geometry.attributes, found = new Map();
						for(let i = 0; i < position.count; i++) {
							const point = [position.getX(i), position.getY(i), position.getZ(i)];
							found.set(henBone.getX(i) + " " + point.map(value => value.toFixed(3)), [henBone.getX(i), point]);
						}
						points = [...found.values()];
					}
					const kept = points.filter(([bone]) => only === null || names[bone] === only);
					return scene.hens.map((hen, rank) => kept.map(([bone, point]) => place(scene, rank, bone, point)));
				};
				const places = scene => scene.hens.map(({ stance }) => [stance.x, stance.z]);
				const nose = (scene, rank) => {
					const [from, to] = [[0, 0, 0], [0, 0, 1]].map(point => place(scene, rank, names.indexOf("corps"), point));
					const [x, z] = [to[0] - from[0], to[2] - from[2]], length = Math.hypot(x, z);
					return [x / length, z / length];
				};
				// Le bout des doigts de devant, sous la cheville
				const toes = (scene, rank) => ["pied-g", "pied-d"].map(name => place(scene, rank, names.indexOf(name), [0, -baked.index.models.poule.pivots[name][1], .15]));

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

}

<?php
namespace map;

/**
 * Le tracé dessiné d'un glissé (`static/js/sceneDecor.js`, `MapSceneDecor.startFreehand()` et `finishFreehand()`), éprouvé sous
 * node : un appui qui ne bouge pas de 4 px reste un clic, un glissé relève sa ligne puis la simplifie au relâché sous le plafond
 * de points et le poids du décor, et termine le tracé. Échap retire un glissé refusé d'un coup, un second doigt ou un pointeur
 * perdu annulent le glissé en cours, et la vue retrouve son déplacement à chaque sortie. Un tracé dessiné franchit la portée du
 * terrain, un tuyau non.
 *
 * La fin d'un tracé posé au clic s'éprouve ici aussi, par les mêmes gestes du pointeur : un clic sur le dernier point le termine
 * (`press()`), la souris posée dessus ou sortie du plan retire le bout volant (`hover()`, `leave()`), et la pastille qui le termine
 * se tient à côté de son bout (`beside()`). `listen()` branche ces gestes sur le canevas ; le clic sur la pastille se voit dans Chrome.
 *
 * Aucune écriture, aucune base ouverte : `land()` et `update()` relèvent ce qui partirait.
 *
 * Lancement : dev/test package=map file=DecorFreehand
 */
class DecorFreehandTest extends \Test {

	public function testSimplifyKeepsTheEndsWithinTheTolerance(): void {

		$result = $this->run('
			const arc = Array.from({ length: 401 }, (_, i) => ({ x: 50 * Math.cos(i / 400 * Math.PI / 2), n: 50 * Math.sin(i / 400 * Math.PI / 2) }));
			const kept = MapSceneDecor.simplify(arc, .25);

			// L\'écart de chaque point de la main à la ligne gardée
			const away = p => Math.min(...kept.slice(1).map((q, i) => ScenePlanGeometry.distanceToSegment(p, kept[i], q)));

			emit({
				count: kept.length,
				ends: kept[0] === arc[0] && kept.at(-1) === arc.at(-1),
				worst: Math.max(...arc.map(away)),
				straight: MapSceneDecor.simplify([{ x: 0, n: 0 }, { x: 1, n: 0 }, { x: 2, n: 0 }, { x: 3, n: 0 }], .25).length
			});
		');

		$this->assertTrue(($result['count'] ?? 401) < 30, "un quart de cercle de 50 m garde moins de 30 points des 401 relevés");
		$this->assertTrue(($result['count'] ?? 0) > 2, "et plus que ses deux bouts");
		$this->assertTrue($result['ends'] ?? FALSE, "les deux bouts restent");
		$this->assertTrue(($result['worst'] ?? 1) <= .25, "aucun point de la main ne s'écarte de plus de la tolérance");
		$this->assertEquals(2, $result['straight'] ?? NULL, "une ligne droite se réduit à ses deux bouts");

	}

	public function testAPressThatDoesNotMoveIsAClick(): void {

		$result = $this->run('
			const decor = session("cloture");

			decor.down(press(10.4, 0));
			const panning = decor.controls.enablePan;
			decor.up(press(10.4, 0));

			emit({ panning, points: decor.tracing.points.map(p => [p.x, p.n]), freehand: decor.tracing.freehand === null, pan: decor.controls.enablePan, listeners: listening() });
		');

		$this->assertFalse($result['panning'] ?? TRUE, "l'appui d'un tracé neuf retient la vue tant qu'il peut devenir un glissé");
		$this->assertEquals([[10, 0]], $result['points'] ?? NULL, "relâché sur place, il pose un point au mètre, comme un clic");
		$this->assertTrue($result['freehand'] ?? FALSE, "aucun glissé ne reste en cours");
		$this->assertTrue($result['pan'] ?? FALSE, "la vue se déplace de nouveau");
		$this->assertEquals(0, $result['listeners'] ?? NULL, "le glissé ne laisse aucun écouteur");

	}

	public function testAShakyClickUnderAMetreStaysAClick(): void {

		$result = $this->run('
			const decor = session("cloture");

			draw(decor, [{ x: 10.4, n: 0 }, { x: 10.8, n: 0 }, { x: 11.1, n: 0 }]);

			emit({ points: decor.tracing.points.map(p => [p.x, p.n]), strokes: decor.tracing.strokes.length, landed: decor.landed.length, pan: decor.controls.enablePan });
		');

		$this->assertEquals([[11, 0]], $result['points'] ?? NULL, "une main de moins d'un mètre pose un point au relâché, comme un clic");
		$this->assertEquals(0, $result['strokes'] ?? NULL, "elle ne compte pas comme un glissé");
		$this->assertEquals(0, $result['landed'] ?? NULL, "le tracé reste en main");
		$this->assertTrue($result['pan'] ?? FALSE, "la vue se déplace de nouveau");

	}

	public function testAStrokeIsSimplifiedAndEndsTheTrace(): void {

		$result = $this->run('
			const decor = session("cloture");
			const hand = Array.from({ length: 401 }, (_, i) => ({ x: 50 * Math.cos(i / 400 * Math.PI / 2) + .003, n: 50 * Math.sin(i / 400 * Math.PI / 2) }));

			let relieved = 0;
			draw(decor, hand, () => { relieved = Math.max(relieved, decor.armed.trace?.length ?? 0); });

			const line = decor.landed[0] ?? [];

			emit({
				landed: decor.landed.length,
				relieved,
				count: line.length,
				first: line[0],
				last: line.at(-1),
				centimetres: line.every(p => Math.abs(p.x * 100 - Math.round(p.x * 100)) < 1e-6 && Math.abs(p.n * 100 - Math.round(p.n * 100)) < 1e-6),
				spaced: line.slice(1, -1).every((p, i) => ScenePlanGeometry.length(ScenePlanGeometry.sub(p, line[i])) >= MapSceneDecor.FREEHAND_STEP - 1e-6),
				tracing: decor.tracing === null,
				pan: decor.controls.enablePan,
				listeners: listening()
			});
		');

		$this->assertEquals(1, $result['landed'] ?? NULL, "le relâché pose le tracé, d'une seule écriture");
		$this->assertTrue(($result['relieved'] ?? 0) > 60 and ($result['relieved'] ?? 999) <= 80, "pendant le glissé, la main se relève à un point par mètre, 79 au plus sur 78,5 m");
		$this->assertTrue(($result['count'] ?? 0) > 2 and ($result['count'] ?? 99) < 30, "la courbe garde ses virages, sans un point par mètre");
		$this->assertEquals(['x' => 50, 'n' => 0], $result['first'] ?? NULL, "le tracé part du point d'appui, au centimètre");
		$this->assertEquals(['x' => 0, 'n' => 50], $result['last'] ?? NULL, "et finit au point du relâché");
		$this->assertTrue($result['centimetres'] ?? FALSE, "chaque point est arrondi au centimètre");
		$this->assertTrue($result['spaced'] ?? FALSE, "deux points gardés sont à un mètre au moins l'un de l'autre, sauf le point du relâché");
		$this->assertTrue($result['tracing'] ?? FALSE, "le tracé est terminé");
		$this->assertTrue($result['pan'] ?? FALSE, "la vue se déplace de nouveau");
		$this->assertEquals(0, $result['listeners'] ?? NULL, "le glissé ne laisse aucun écouteur");

	}

	public function testPointsAndWeightAreJudgedAfterTheSimplification(): void {

		$result = $this->run('
			const wiggle = Array.from({ length: 401 }, (_, i) => ({ x: i / 2, n: 3 * Math.sin(i / 2 / 10 * Math.PI * 2) }));

			// Pendant le glissé, le tracé passe le plafond de points sans refus, qu\'il tiendra une fois simplifié
			const capped = session("cloture", { tracePoints: 20 });
			const during = [];
			draw(capped, wiggle, () => during.push([capped.armed.trace.length, capped.armed.bad]));

			// Le poids du décor admet six points de cette ligne, sans plus
			const weighed = session("cloture");
			const limit = weighed.traceLimit;
			weighed.traceLimit = { ...limit, length: (MapSceneDecor.lengthOf(wiggle) + limit.corner * 4) * (limit.weights.cloture ?? 1) + (limit.starts.cloture ?? 0) };
			draw(weighed, wiggle);

			const plain = session("cloture");
			draw(plain, wiggle);

			emit({
				passed: during.some(([count, bad]) => count > 20 && bad === null),
				refusedDuring: during.filter(([count, bad]) => bad !== null).length,
				capped: (capped.landed[0] ?? []).length,
				weighed: (weighed.landed[0] ?? []).length,
				plain: (plain.landed[0] ?? []).length
			});
		');

		$this->assertTrue($result['passed'] ?? FALSE, "pendant le glissé, plus de points que le plafond ne font pas refuser la ligne");
		$this->assertEquals(0, $result['refusedDuring'] ?? NULL, "ni le nombre de points ni le poids ne se disent pendant le glissé");
		$this->assertTrue(($result['plain'] ?? 0) > 20, "sans plafond serré, la ligne garde plus de 20 points");
		$this->assertTrue(($result['capped'] ?? 99) <= 20 and ($result['capped'] ?? 0) >= 2, "sous un plafond de 20 points, la tolérance double jusqu'à le tenir");
		$this->assertTrue(($result['weighed'] ?? 99) <= 6 and ($result['weighed'] ?? 0) >= 2, "sous le poids du décor, elle double jusqu'à le tenir");

	}

	public function testAFullTraceRefusesTheStrokeAndEscapeTakesItBack(): void {

		$result = $this->run('
			const line = Array.from({ length: 20 }, (_, i) => ({ x: i * 2, n: 0 }));
			const decor = session("cloture", { tracePoints: 20, line });
			const wiggle = Array.from({ length: 101 }, (_, i) => ({ x: 38 + i / 2, n: 3 * Math.sin(i / 20 * Math.PI * 2) }));

			draw(decor, wiggle);

			const refused = { bad: decor.selected.bad, tracing: decor.tracing !== null, points: decor.tracing?.points.length, strokes: decor.tracing?.strokes.length };

			decor.unplot();
			const back = { points: decor.tracing?.points.length, strokes: decor.tracing?.strokes.length };

			decor.unplot();

			emit({ refused, back, dropped: decor.tracing === null, updates: decor.updates.length, restored: decor.restored });
		');

		$this->assertEquals('points', $result['refused']['bad'] ?? NULL, "un tracé plein refuse le glissé, la tolérance ne pouvant pas le réduire sous deux points");
		$this->assertTrue($result['refused']['tracing'] ?? FALSE, "le tracé refusé reste en main");
		$this->assertEquals(21, $result['refused']['points'] ?? NULL, "avec le glissé, réduit à son point d'arrivée");
		$this->assertEquals(['points' => 20, 'strokes' => 0], $result['back'] ?? NULL, "Échap retire le glissé d'un coup");
		$this->assertTrue($result['dropped'] ?? FALSE, "Échap suivant abandonne la reprise");
		$this->assertEquals(0, $result['updates'] ?? NULL, "rien ne s'écrit");
		$this->assertEquals(1, $result['restored'] ?? NULL, "le tracé revient à sa ligne d'avant");

	}

	public function testASecondFingerOrALostPointerCancelsTheStroke(): void {

		$result = $this->run('
			const cancelled = finish => {
				const decor = session("cloture");
				decor.down(press(0, 0));
				[1, 2, 3, 4, 5].forEach(x => fire("pointermove", press(x, x)));
				const drawing = decor.tracing.freehand !== null && decor.armed.trace.length > 1;
				finish(decor);
				decor.up(press(5, 5));
				return { drawing, freehand: decor.tracing.freehand === null, points: decor.tracing.points.length, landed: decor.landed.length, pan: decor.controls.enablePan, listeners: listening() };
			};

			emit({
				finger: cancelled(decor => decor.down(press(9, 9, { pointerId: 2, isPrimary: false }))),
				lost: cancelled(() => fire("pointercancel", press(5, 5)))
			});
		');

		foreach(['finger' => "un second doigt", 'lost' => "un pointeur perdu"] as $case => $label) {
			$this->assertTrue($result[$case]['drawing'] ?? FALSE, "le glissé dessine avant ".$label);
			$this->assertTrue($result[$case]['freehand'] ?? FALSE, $label." annule le glissé");
			$this->assertEquals(0, $result[$case]['points'] ?? NULL, $label." rend le tracé à ses points d'avant, aucun");
			$this->assertEquals(0, $result[$case]['landed'] ?? NULL, "après ".$label.", le relâché ne pose rien");
			$this->assertTrue($result[$case]['pan'] ?? FALSE, "après ".$label.", la vue se déplace de nouveau");
			$this->assertEquals(0, $result[$case]['listeners'] ?? NULL, "après ".$label.", le glissé ne laisse aucun écouteur");
		}

	}

	public function testOnlyTheFreeEndOrAnEmptyTraceStartsAStroke(): void {

		$result = $this->run('
			const decor = session("cloture");
			decor.down(press(0, 0));
			decor.up(press(0, 0));
			decor.down(press(10, 0));
			decor.up(press(10, 0));

			// À 3 m du bout libre, l\'appui reste à la vue ; sur son rond, il dessine depuis lui
			decor.down(press(13, 0));
			const away = { freehand: decor.tracing.freehand === null, pan: decor.controls.enablePan };
			decor.up(press(30, 0));

			decor.down(press(10.5, .5));
			const onEnd = decor.tracing.freehand !== null;
			[12, 14, 16, 18, 20].forEach(x => fire("pointermove", press(x, 0)));
			decor.up(press(20, 0));

			const modifier = session("cloture");
			modifier.down(press(0, 0, { shiftKey: true }));

			const pipe = session("tuyau");
			pipe.down(press(0, 0));

			emit({ away, onEnd, line: (decor.landed[0] ?? []).map(p => [p.x, p.n]), modifier: modifier.tracing.freehand === null, pipe: pipe.tracing.freehand === null, pipePan: pipe.controls.enablePan });
		');

		$this->assertTrue($result['away']['freehand'] ?? FALSE, "loin du bout libre, l'appui ne dessine pas");
		$this->assertTrue($result['away']['pan'] ?? FALSE, "il laisse la vue se déplacer");
		$this->assertTrue($result['onEnd'] ?? FALSE, "sur le rond du bout libre, l'appui dessine");
		$this->assertEquals([[0, 0], [10, 0], [20, 0]], $result['line'] ?? NULL, "le glissé part du bout libre, compté une fois, et le relâché termine le tracé");
		$this->assertTrue($result['modifier'] ?? FALSE, "Maj fait tourner la vue, l'appui ne dessine pas");
		$this->assertTrue($result['pipe'] ?? FALSE, "un tuyau ne se dessine pas, il se pose au clic");
		$this->assertTrue($result['pipePan'] ?? FALSE, "et la vue reste libre");

	}

	public function testAClickOnTheLastPointEndsTheTraceThere(): void {

		$result = $this->run('
			const kits = Object.keys(MapSceneDecor.KITS).filter(kit => MapSceneDecor.KITS[kit].traced === true);

			// À 10 px par mètre, 21 px du dernier point, sur une autre case de la grille, puis 23 px
			const ended = (kit, x) => {
				const decor = session(kit);
				click(decor, 0, 0);
				click(decor, 10, 0);
				click(decor, x, 0);
				return { landed: decor.landed.map(line => line.map(p => [p.x, p.n])), points: decor.tracing?.points.length ?? null };
			};

			emit({ kits, on: kits.map(kit => ended(kit, 12.1)), off: ended("chemin", 12.3) });
		');

		$this->assertTrue(count($result['kits'] ?? []) >= 6, "la clôture, la haie, le chemin, la route, le cours d'eau et les tuyaux se tracent");

		foreach($result['kits'] ?? [] as $index => $kit) {
			$this->assertEquals(['landed' => [[[0, 0], [10, 0]]], 'points' => NULL], $result['on'][$index] ?? NULL, $kit." : un clic à 21 px du dernier point termine le tracé sur lui, sans point de plus");
		}

		$this->assertEquals(['landed' => [], 'points' => 3], $result['off'] ?? NULL, "à 23 px, au-delà d'une demi-cible, le clic pose un point");

	}

	public function testADoubleClickAcrossACellEndsOnItsFirstClick(): void {

		$result = $this->run('
			// De près, à 100 px par mètre : la case change à x = 10,5, à 50 px du point posé
			scale = 100;

			const decor = session("chemin");
			click(decor, 0, 0);
			click(decor, 10.49, 0);
			click(decor, 10.51, 0);
			const line = (decor.landed[0] ?? []).map(p => [p.x, p.n]);

			// Un vrai point, à un mètre du dernier, se pose
			const near = session("chemin");
			click(near, 0, 0);
			click(near, 10, 0);
			click(near, 11, 0);

			emit({ line, near: near.tracing?.points.map(p => [p.x, p.n]) });
		');

		$this->assertEquals([[0, 0], [10, 0]], $result['line'] ?? NULL, "la souris qui passe la case de 2 px entre les deux clics ne pose pas de point de plus");
		$this->assertEquals([[0, 0], [10, 0], [11, 0]], $result['near'] ?? NULL, "de près, un point voulu à un mètre du dernier se pose");

	}

	public function testTheMouseOnTheLastPointOrOutsideHoldsNoTail(): void {

		$result = $this->run('
			const state = decor => ({ length: MapSceneDecor.lengthOf(MapSceneDecor.lineOf(decor.armed)), tail: decor.tracing.tail === null ? null : MapSceneDecor.lengthOf(decor.tracing.tail.trace), cursor: decor.canvas.style.cursor });
			const started = () => {
				const decor = session("chemin");
				click(decor, 0, 0);
				click(decor, 10, 0);
				decor.hover(press(20, 0));
				return decor;
			};

			const decor = started();
			const away = state(decor);
			decor.hover(press(11.5, 0));
			const over = state(decor);

			const left = started();
			left.leave(press(20, 0));

			// Un doigt levé quitte aussi le canevas : rien ne change, le refus du toucher reste lisible
			const finger = started();
			finger.leave(press(20, 0, { pointerType: "touch" }));

			const drawing = started();
			drawing.down(press(10, 0));
			[12, 14, 16].forEach(x => fire("pointermove", press(x, 0)));
			drawing.leave(press(16, 0));

			emit({ away, over, left: state(left), finger: state(finger), drawing: drawing.tracing.freehand?.line.length ?? null });
		');

		$this->assertEquals(['length' => 10, 'tail' => 10, 'cursor' => 'crosshair'], $result['away'] ?? NULL, "loin du dernier point, un bout de 10 m va jusqu'à la souris");
		$this->assertEquals(['length' => 10, 'tail' => NULL, 'cursor' => 'pointer'], $result['over'] ?? NULL, "sur le dernier point, la ligne se montre telle qu'elle sera");
		$this->assertEquals(NULL, $result['left']['tail'] ?? NULL, "la souris sortie du plan n'y laisse pas de bout");
		$this->assertEquals(10, $result['left']['length'] ?? NULL, "et la ligne garde ses points posés");
		$this->assertEquals(10, $result['finger']['tail'] ?? NULL, "un doigt levé ne change rien");
		$this->assertEquals(3, $result['drawing'] ?? NULL, "un glissé qui sort du plan continue");

	}

	public function testAClickOnTheStartClosesAndEndsTheLine(): void {

		$result = $this->run('
			const kits = Object.keys(MapSceneDecor.KITS).filter(kit => MapSceneDecor.KITS[kit].traced === true);
			const pairs = line => line.map(p => [p.x, p.n]);

			const laid = (kit, corners, [x, n]) => {
				const decor = session(kit);
				corners.forEach(([x, n]) => click(decor, x, n));
				click(decor, x, n);
				return { landed: decor.landed.map(pairs), tracing: decor.tracing === null ? null : pairs(decor.tracing.points) };
			};

			// À 10 px par mètre, le clic tombe à 20 px du départ, sur une autre case de la grille
			const corners = [[0, 0], [10, 0], [10, 10]];
			const aside = Object.fromEntries(kits.map(kit => [kit, laid(kit, corners, [-2, 0])]));

			emit({
				aside,
				road: laid("route", corners, [0, 0]),
				near: laid("cloture", [[0, 0], [10, 0], [10, 10], [0, 3]], [0, 1]),
				two: laid("cloture", [[0, 0], [10, 0]], [0, 0])
			});
		');

		$closed = ['landed' => [[[0, 0], [10, 0], [10, 10], [0, 0]]], 'tracing' => NULL];
		$free = ['landed' => [], 'tracing' => [[0, 0], [10, 0], [10, 10], [-2, 0]]];

		foreach(['cloture', 'haie', 'bande-fleurie'] as $kit) {
			$this->assertEquals($closed, $result['aside'][$kit] ?? NULL, $kit." : un clic à 20 px du départ ferme la ligne sur lui et la termine");
		}

		foreach(['cours-eau', 'route', 'chemin', 'tuyau', 'rampe'] as $kit) {
			$this->assertEquals($free, $result['aside'][$kit] ?? NULL, $kit." : le même clic pose un point et la ligne continue");
		}

		$this->assertEquals(['landed' => [], 'tracing' => [[0, 0], [10, 0], [10, 10], [0, 0]]], $result['road'] ?? NULL, "une route qui repasse sur son départ continue");
		$this->assertEquals([[[0, 0], [10, 0], [10, 10], [0, 3], [0, 0]]], $result['near']['landed'] ?? NULL, "entre le départ et le dernier point, tous deux à portée, le plus proche l'emporte");
		$this->assertEquals(['landed' => [], 'tracing' => [[0, 0], [10, 0], [0, 0]]], $result['two'] ?? NULL, "à deux points, il n'y a rien à fermer");

	}

	public function testTheStartOfALineThatClosesIsATarget(): void {

		$result = $this->run('
			const marks = decor => {
				const marked = new Map();
				decor.handle = () => {
					const element = { dataset: {}, classList: { toggle: (name, on) => { if(name === "selected") { marked.set(element, on); } } } };
					return { position: { set: () => {} }, element };
				};
				decor.showHandles();
				return decor.handles.filter(handle => handle.visible).flatMap((handle, k) => marked.get(handle.element) ? [k] : []);
			};
			const hovered = (kit, count, bad = null) => {
				const decor = marked(session(kit));
				[[50, -50], [60, -50], [60, -40]].slice(0, count).forEach(([x, n]) => click(decor, x, n));
				const before = marks(decor);
				if(bad !== null) {
					decor.contacts = () => ({ islands: new Set([1]), bed: true, element: false });
				}
				decor.hover(press(48.5, -50));
				return { before, cursor: decor.canvas.style.cursor, aimed: [decor.tracing.cursor.x, decor.tracing.cursor.n] };
			};

			emit({ fence: hovered("cloture", 3), two: hovered("cloture", 2), road: hovered("route", 3), refused: hovered("cloture", 3, "bed").cursor });
		');

		$this->assertEquals([0], $result['fence']['before'] ?? NULL, "le départ se marque dès que la ligne peut se fermer, sans attendre la souris");
		$this->assertEquals(['pointer', [50, -50]], [$result['fence']['cursor'] ?? NULL, $result['fence']['aimed'] ?? NULL], "la souris à 15 px du départ montre la ligne fermée sur lui");
		$this->assertEquals([[], 'crosshair'], [$result['two']['before'] ?? NULL, $result['two']['cursor'] ?? NULL], "à deux points, il n'est pas une cible");
		$this->assertEquals([[], 'crosshair'], [$result['road']['before'] ?? NULL, $result['road']['cursor'] ?? NULL], "celui d'une route non plus");
		$this->assertEquals('crosshair', $result['refused'] ?? NULL, "une fermeture refusée ne se propose pas");

	}

	/**
	 * Une ligne neuve de trois points et plus, appuyée sur son départ, avec les vraies commandes de la vue (`MapControls`) : la main qui
	 * tremble dans le rond ferme la ligne sans bouger la vue, celle qui en sort déplace la vue sans rien poser.
	 */
	public function testThePressOnTheStartOfANewLineClosesItOrMovesTheView(): void {

		$result = $this->run('
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");
			const THREE = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.module.min.js");
			const { MapControls } = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.MapControls.js");

			const pressed = (pointerType, act, corners = [[50, -50], [70, -50], [70, -70], [50, -70]]) => {

				Object.keys(listeners).forEach(type => { delete listeners[type]; });

				const decor = session("cloture");
				corners.forEach(([x, n]) => click(decor, x, n));

				// La pose écoute l\'appui avant la vue, comme `listen()` le branche en capture
				canvas.addEventListener("pointerdown", event => decor.down(event));
				Object.assign(canvas, { clientWidth: 2000, clientHeight: 2000, setPointerCapture: () => {}, releasePointerCapture: () => {}, getRootNode: () => canvas, ownerDocument: canvas });
				const camera = new THREE.OrthographicCamera(-100, 100, 100, -100, .1, 1000);
				camera.position.set(0, 100, 100);
				decor.controls = new MapControls(camera, canvas);
				canvas.addEventListener("pointerup", event => decor.up(event));

				const from = decor.controls.target.clone();
				const travel = () => Math.round(decor.controls.target.distanceTo(from) * 10) / 10;
				const at = (dx, dy, more = {}) => ({ ...press(50 + dx / 10, -50 - dy / 10, { pointerType, buttons: 1, ...more }), pageX: 500 + dx, pageY: 500 + dy, preventDefault: () => {} });
				const inside = [];
				const steps = { down: (dx, dy, more) => fire("pointerdown", at(dx, dy, more)), move: (dx, dy, more) => { fire("pointermove", at(dx, dy, more)); inside.push(travel()); }, up: (dx, dy, more) => fire("pointerup", at(dx, dy, more)), fire: (type, dx, dy) => fire(type, at(dx, dy)), decor };

				act(steps);

				return { landed: decor.landed.map(line => line.length), points: decor.tracing?.points.length ?? null, freehand: (decor.tracing?.freehand ?? null) === null, pan: decor.controls.enablePan, travels: inside };

			};

			const shaken = ({ down, move, up }) => { down(0, 0); move(3, 1); move(6, 2); up(6, 2); };
			const left = ({ down, move, up }) => { down(0, 0); move(10, 0); move(40, 0); move(60, 0); up(60, 0); };

			emit({
				mouse: pressed("mouse", shaken),
				touch: pressed("touch", shaken),
				pen: pressed("pen", shaken),
				three: pressed("mouse", shaken, [[50, -50], [70, -50], [70, -70]]),
				left: pressed("mouse", left),
				leftTouch: pressed("touch", left),
				back: pressed("mouse", ({ down, move, up }) => { down(0, 0); move(40, 0); move(1, 0); up(1, 0); }),
				jump: pressed("mouse", ({ down, move, up }) => { down(0, 0); move(6, 0); up(40, 0); }),
				finger: pressed("touch", ({ down, move, up }) => { down(0, 0); move(2, 0); down(100, 100, { pointerId: 2, isPrimary: false }); up(100, 100, { pointerId: 2, isPrimary: false }); up(2, 0); }),
				escape: pressed("mouse", ({ down, move, up, decor }) => { down(0, 0); move(2, 0); decor.cancelFreehand(); up(2, 0); }),
				lost: pressed("touch", ({ down, move, fire }) => { down(0, 0); move(6, 0); fire("pointercancel", 6, 0); })
			});
		');

		foreach(['mouse' => 5, 'touch' => 5, 'pen' => 5, 'three' => 4] as $case => $count) {
			$this->assertEquals([[$count], [0, 0]], [$result[$case]['landed'] ?? NULL, $result[$case]['travels'] ?? NULL], $case." : un appui sur le départ qui tremble de 6 px ferme la ligne et la termine, sans bouger la vue");
		}

		foreach(['left' => "la souris", 'leftTouch' => "le doigt"] as $case => $label) {
			$this->assertEquals([[], 4, TRUE], [$result[$case]['landed'] ?? NULL, $result[$case]['points'] ?? NULL, $result[$case]['freehand'] ?? NULL], $label." qui sort du rond ne pose ni ne dessine rien");
			$this->assertEquals([0, 4, 6], $result[$case]['travels'] ?? NULL, $label." qui sort du rond déplace la vue de tout le chemin fait depuis l'appui");
		}

		foreach(['back' => "revenu sur le départ après avoir déplacé la vue", 'jump' => "relâché hors du rond sans y être passé", 'finger' => "suivi d'un second doigt", 'escape' => "annulé par Échap", 'lost' => "dont le pointeur est perdu"] as $case => $label) {
			$this->assertEquals([[], 4, TRUE, TRUE], [$result[$case]['landed'] ?? NULL, $result[$case]['points'] ?? NULL, $result[$case]['freehand'] ?? NULL, $result[$case]['pan'] ?? NULL], "un appui ".$label." laisse la ligne à ses quatre points, et la vue libre");
		}

	}

	public function testTheCornerOfAClosedLineHasOneHandle(): void {

		$result = $this->run('
			const points = line => {
				const decor = marked(session("cloture", { line: line.map(([x, n]) => ({ x, n })) }));
				decor.tracing = null;
				decor.showHandles();
				return decor.handles.filter(handle => handle.visible && handle.element.dataset.handle === "point").map(handle => handle.element.dataset.index);
			};

			emit({ closed: points([[20, -20], [40, -20], [40, -40], [20, -20]]), open: points([[20, -20], [40, -20], [40, -40], [20, -40]]) });
		');

		$this->assertEquals([0, 1, 2], $result['closed'] ?? NULL, "le coin où la clôture se ferme n'a qu'une poignée, celle de son premier point");
		$this->assertEquals([0, 1, 2, 3], $result['open'] ?? NULL, "une ligne ouverte en a une à chaque point");

	}

	public function testARefusedClosingSaysWhyAndKeepsTheLine(): void {

		$result = $this->run('
			const closing = (change, corners = [[0, 0], [10, 0], [10, 10]], options = {}) => {
				const decor = session("cloture", options);
				const said = [];
				decor.tell = (e, text, refused) => { if(refused) { said.push(text); } };
				Object.assign(decor.refusals, { bed: "planche", element: "autre élément" });
				corners.forEach(([x, n]) => click(decor, x, n));
				change(decor);
				click(decor, 0, 0);
				return [said.at(-1), decor.tracing?.points.length ?? null, decor.landed.length];
			};
			const touching = found => decor => { decor.contacts = () => ({ islands: new Set([1]), bed: false, element: false, ...found }); };

			emit({
				bed: closing(touching({ bed: true })),
				element: closing(touching({ element: true })),
				points: closing(() => {}, [[0, 0], [10, 0], [10, 10]], { tracePoints: 3 })
			});
		');

		$this->assertEquals(['planche', 3, 0], $result['bed'] ?? NULL, "une planche sous le côté qui ferme se dit, et la ligne reste en main sans lui");
		$this->assertEquals(['autre élément', 3, 0], $result['element'] ?? NULL, "un autre élément aussi");
		$this->assertEquals(['plus de 3 points', 3, 0], $result['points'] ?? NULL, "et le point de trop");

	}

	public function testAContinuedFenceClosesOnItsOtherEnd(): void {

		$result = $this->run('
			const line = [{ x: 0, n: 0 }, { x: 10, n: 0 }, { x: 10, n: 10 }];
			const closed = reversed => {
				const decor = session("cloture", { line: reversed ? line.slice().reverse() : line });
				decor.tracing.reversed = reversed;
				click(decor, -1, 0);
				return [decor.tracing === null, decor.updates.length, MapSceneDecor.lineOf(decor.selected).map(p => [p.x, p.n])];
			};
			// Reprise par son premier point, la ligne se ferme sur son dernier
			const first = session("cloture", { line: line.slice().reverse() });
			first.tracing.reversed = true;
			click(first, 10, 11);

			emit({ last: closed(false), first: [first.tracing === null, first.updates.length, MapSceneDecor.lineOf(first.selected).map(p => [p.x, p.n])] });
		');

		$this->assertEquals([TRUE, 1, [[0, 0], [10, 0], [10, 10], [0, 0]]], $result['last'] ?? NULL, "« Continuer » depuis le dernier point ferme la clôture sur le premier, d'une écriture");
		$this->assertEquals([TRUE, 1, [[10, 10], [0, 0], [10, 0], [10, 10]]], $result['first'] ?? NULL, "et depuis le premier point, sur le dernier, dans l'ordre de la ligne");

	}

	public function testThePressThatShakesOnTheStartClosesTheFence(): void {

		$result = $this->run('
			// En vue large, à 4 px par mètre, 8 px font deux mètres
			scale = 4;

			const line = [{ x: 0, n: 0 }, { x: 40, n: 0 }, { x: 40, n: 40 }];
			const drawn = hand => {
				const decor = session("cloture", { line });
				draw(decor, hand.map(([x, n]) => ({ x, n })));
				return [decor.tracing === null, decor.updates.length, MapSceneDecor.lineOf(decor.selected).map(p => [p.x, p.n])];
			};

			emit({ shaken: drawn([[0, 0], [1, 0], [2, 0]]), left: drawn([[0, 0], [10, 0], [20, 20]])[2].length });
		');

		$this->assertEquals([TRUE, 1, [[0, 0], [40, 0], [40, 40], [0, 0]]], $result['shaken'] ?? NULL, "un appui sur le départ qui tremble de 8 px sans quitter son rond ferme la clôture, sans crochet de deux mètres");
		$this->assertTrue(($result['left'] ?? 0) > 4, "un glissé qui sort du rond dessine");

	}

	public function testAContinuedTraceEndsOnItsNewPointOnly(): void {

		$result = $this->run('
			const decor = session("chemin", { line: [{ x: 0, n: 0 }, { x: 10, n: 0 }] });

			click(decor, 11, 0);
			const untouched = { tracing: decor.tracing !== null, points: decor.tracing?.points.length, endable: decor.endable() };

			click(decor, 20, 0);
			const ready = decor.endable();
			click(decor, 21, 0);

			emit({ untouched, ready, tracing: decor.tracing === null, updates: decor.updates.length, line: MapSceneDecor.lineOf(decor.selected).map(p => [p.x, p.n]) });
		');

		$this->assertEquals(['tracing' => TRUE, 'points' => 2, 'endable' => FALSE], $result['untouched'] ?? NULL, "sans point neuf, un clic sur le bout repris n'abandonne pas la reprise et n'y pose rien");
		$this->assertTrue($result['ready'] ?? FALSE, "un point neuf, et la reprise peut se terminer");
		$this->assertTrue($result['tracing'] ?? FALSE, "un clic sur lui la termine");
		$this->assertEquals(1, $result['updates'] ?? NULL, "d'une seule écriture");
		$this->assertEquals([[0, 0], [10, 0], [20, 0]], $result['line'] ?? NULL, "sans point de plus");

	}

	public function testTheEndingMarkStaysBesideTheLastPoint(): void {

		$result = $this->run('
			const decor = marked(session("chemin"));
			const shown = () => {
				decor.showHandles();
				const [from, to] = decor.endingCorners;
				return decor.ending.visible ? [(from.x + to.x) / 2, (from.y + to.y) / 2] : null;
			};

			// À 40 px par mètre, un second point à un mètre se pose
			scale = 40;
			const tiny = marked(session("chemin"));
			click(tiny, 10, -10);
			click(tiny, 11, -10);
			tiny.showHandles();
			const short = [tiny.tracing.points.length, tiny.ending.visible];
			scale = 10;

			click(decor, 50, -50);
			const one = shown();
			click(decor, 60, -50);
			const posted = shown();
			decor.hover(press(60, -56));
			const aimed = shown();
			decor.down(press(60, -50));
			const pressed = shown();
			decor.up(press(60, -50));
			const ended = shown();

			// La distance de la pastille à la ligne, dans une vue de 2 000 px de côté : au milieu, dans un coin, et dans un angle serré
			const area = { left: 16, right: 1984, top: 16, bottom: 1984 };
			const away = (line, half = 0) => {
				const at = MapSceneDecor.beside(line.map(([x, y]) => ({ x, y, z: 0 })), half, area, 44);
				const plane = line.map(([x, y]) => ({ x, n: y }));
				return {
					line: Math.min(...plane.slice(1).map((p, i) => ScenePlanGeometry.distanceToSegment({ x: at.x, n: at.y }, plane[i], p))),
					inside: at.x >= area.left + 22 && at.x <= area.right - 22 && at.y >= area.top + 22 && at.y <= area.bottom - 22
				};
			};

			emit({
				one, short, posted, aimed, pressed, ended,
				places: {
					wide: away([[500, 500], [900, 500]], 60),
					corner: away([[1500, 1900], [1960, 1960]]),
					hook: away([[500, 500], [900, 500], [880, 560]]),
					back: away([[500, 560], [900, 560], [900, 500], [500, 500]])
				}
			});
		');

		$this->assertEquals(NULL, $result['one'] ?? NULL, "un seul point : rien à terminer");
		$this->assertEquals([2, FALSE], $result['short'] ?? NULL, "deux points à un mètre : trop court pour se terminer");
		$this->assertTrue(($result['posted'] ?? NULL) !== NULL, "dès que le tracé peut se terminer, la pastille se montre");
		$this->assertTrue(hypot(($result['posted'][0] ?? 0) - 600, ($result['posted'][1] ?? 0) - 500) < 60, "à côté du dernier point");
		$this->assertEquals($result['posted'] ?? 'absente', $result['aimed'] ?? NULL, "elle ne suit pas la souris");
		$this->assertEquals(NULL, $result['pressed'] ?? NULL, "elle se retire pendant un appui qui peut dessiner");
		$this->assertEquals(NULL, $result['ended'] ?? NULL, "et quand le tracé est terminé");

		foreach(['wide' => 60, 'corner' => 0, 'hook' => 0, 'back' => 0] as $case => $half) {
			$this->assertTrue(($result['places'][$case]['line'] ?? 0) >= 22 + $half - 0.001, $case." : la pastille ne couvre pas la ligne : ".($result['places'][$case]['line'] ?? 'rien'));
			$this->assertTrue($result['places'][$case]['inside'] ?? FALSE, $case." : elle tient dans la place libre");
		}

	}

	public function testThePressThatShakesOnTheEndEndsTheTraceThere(): void {

		$result = $this->run('
			// En vue large, à 4 px par mètre, 8 px font deux mètres
			scale = 4;

			const shaken = (kit, line) => {
				const decor = session(kit);
				click(decor, 0, 0);
				click(decor, 40, 0);
				draw(decor, line);
				return { landed: decor.landed.map(points => points.map(p => [p.x, p.n])), tracing: decor.tracing !== null };
			};

			// Un tour qui revient sur le bout est un dessin
			const loop = shaken("chemin", [[40, 0], [50, 0], [50, 10], [40, 10], [40, 1]].map(([x, n]) => ({ x, n })));

			emit({
				shaken: shaken("chemin", [{ x: 40, n: 0 }, { x: 41, n: 1 }, { x: 42, n: 0 }]),
				drawn: shaken("chemin", [{ x: 40, n: 0 }, { x: 43, n: 0 }, { x: 50, n: 0 }]).landed[0]?.at(-1),
				loop: loop.landed[0]?.length ?? null
			});
		');

		$this->assertEquals(['landed' => [[[0, 0], [40, 0]]], 'tracing' => FALSE], $result['shaken'] ?? NULL, "un appui sur le bout qui tremble de 8 px termine la ligne sur lui, sans crochet");
		$this->assertEquals([50, 0], $result['drawn'] ?? NULL, "un glissé qui sort du rond dessine");
		$this->assertTrue(($result['loop'] ?? 0) >= 5, "et un tour qui revient sur le bout garde sa forme");

	}

	public function testASmallFenceIsNotEndedByAClickBesideItsStart(): void {

		$result = $this->run('
			// À 5 px par mètre, le départ est à 25 px du dernier point et une case en fait 5
			scale = 5;

			const fence = (x, n) => {
				const decor = session("cloture");
				[[0, 0], [20, 0], [20, 20], [0, 20], [0, 5]].forEach(([x, n]) => click(decor, x, n));
				click(decor, x, n);
				return [decor.landed.length, decor.tracing?.points.length ?? null, decor.landed[0]?.length ?? null];
			};

			// Vu de loin après coup, à 1 px par mètre, un clic à 2 px du dernier point, vers un départ à 3 px de lui
			const far = () => {
				scale = 10;
				const decor = session("cloture");
				[[0, 0], [200, 0], [200, 200], [0, 3]].forEach(([x, n]) => click(decor, x, n));
				scale = 1;
				click(decor, 0, 1);
				return [decor.landed.length, decor.landed[0]?.length ?? null];
			};

			emit({ start: fence(0, 0), beside: fence(0, 2), end: fence(0, 4), far: far() });
		');

		$this->assertEquals([1, NULL, 6], $result['start'] ?? NULL, "un clic sur le départ ferme la clôture");
		$this->assertEquals([1, NULL, 6], $result['beside'] ?? NULL, "un clic à 10 px du départ et à 15 px du dernier point aussi, au lieu de la terminer ouverte sur le dernier point");
		$this->assertEquals([1, NULL, 5], $result['end'] ?? NULL, "un clic à 5 px du dernier point la termine");
		$this->assertEquals([1, 4], $result['far'] ?? NULL, "de loin, un clic sur le dernier point la termine sans point de plus");

	}

	public function testTheEndingMarkLeavesTheNextPointFree(): void {

		$result = $this->run('
			const area = { left: 16, right: 1984, top: 16, bottom: 1984 };

			// La pastille au bout de lignes de tous les sens, et les points suivants à l\'équerre et devant, de 24 à 120 px du bout
			const hit = Array.from({ length: 24 }, (_, k) => k * Math.PI / 12).flatMap(angle => [0, 6].flatMap(half => {
				const end = { x: 1000, y: 1000, z: 0 };
				const at = MapSceneDecor.beside([{ x: end.x - 300 * Math.cos(angle), y: end.y - 300 * Math.sin(angle), z: 0 }, end], half, area, 44);
				return [-90, -45, 0, 45, 90].flatMap(turn => [24, 40, 60, 90, 120].filter(d => {
					const aim = angle + turn * Math.PI / 180;
					// Le rond de la pastille, 17 px de rayon
					return Math.hypot(end.x + d * Math.cos(aim) - at.x, end.y + d * Math.sin(aim) - at.y) <= 17;
				}));
			})).length;

			emit({ hit });
		');

		$this->assertEquals(0, $result['hit'] ?? NULL, "la pastille ne se pose ni devant le bout ni à l'équerre, où le point suivant se vise");

	}

	public function testATraceContinuedFromItsStartKeepsItsOrder(): void {

		$result = $this->run('
			const decor = session("chemin", { line: [{ x: 10, n: 0 }, { x: 0, n: 0 }] });
			decor.tracing.reversed = true;

			click(decor, -10, 0);
			click(decor, -11, 0);

			emit({ updates: decor.updates.length, line: MapSceneDecor.lineOf(decor.selected).map(p => [p.x, p.n]) });
		');

		$this->assertEquals(1, $result['updates'] ?? NULL, "un clic sur le point neuf termine la reprise");
		$this->assertEquals([[-10, 0], [0, 0], [10, 0]], $result['line'] ?? NULL, "et la ligne garde l'ordre de ses points, le neuf en tête");

	}

	public function testADoubleClickNeverHidesARefusal(): void {

		$result = $this->run('
			// Les gestes passent par les écouteurs du canevas, dans l\'ordre d\'un navigateur : deux clics, puis le double-clic
			const listened = decor => {
				Object.keys(listeners).forEach(type => delete listeners[type]);
				decor.listen();
				const said = [];
				decor.tell = decor.tellPoint = (at, text) => { said.push(text); };
				decor.refusals.element = "autre élément";
				return said;
			};
			const doubleClick = (x, n) => {
				[1, 2].forEach(() => ["pointerdown", "pointerup"].forEach(type => fire(type, press(x, n))));
				fire("dblclick", press(x, n));
			};

			const second = session("route");
			const said = listened(second);
			click(second, 0, 0);
			second.refusal = () => "element";
			doubleClick(20, 0);

			const first = session("route");
			listened(first);
			first.startRefusal = () => "element";
			doubleClick(0, 0);

			const continued = session("chemin", { line: [{ x: 0, n: 0 }, { x: 10, n: 0 }] });
			listened(continued);
			doubleClick(10, 0);

			const posted = session("route");
			listened(posted);
			click(posted, 0, 0);
			doubleClick(20, 0);

			const out = session("chemin");
			listened(out);
			click(out, 0, 0);
			click(out, 10, 0);
			fire("pointermove", press(20, 0));
			const tail = out.tracing.tail !== null;
			fire("pointerleave", press(20, 0));

			emit({
				said: said.at(-1), points: second.tracing?.points.length ?? null,
				first: first.tracing !== null,
				continued: [continued.tracing !== null, continued.restored],
				posted: posted.landed.map(line => line.map(p => [p.x, p.n])),
				tail: [tail, out.tracing.tail !== null]
			});
		');

		$this->assertEquals("autre élément", $result['said'] ?? NULL, "le refus du second point reste dit après le double-clic");
		$this->assertEquals(1, $result['points'] ?? NULL, "et le premier point reste en main");
		$this->assertTrue($result['first'] ?? FALSE, "un double-clic sur un premier point refusé garde le kit en main");
		$this->assertEquals([TRUE, 0], $result['continued'] ?? NULL, "sur le bout repris par « Continuer », il n'abandonne pas la reprise");
		$this->assertEquals([[[0, 0], [20, 0]]], $result['posted'] ?? NULL, "un point permis se pose et termine la ligne");
		$this->assertEquals([TRUE, FALSE], $result['tail'] ?? NULL, "la souris qui sort du canevas y retire le bout volant");

	}

	public function testAFreehandTraceCrossesTheReach(): void {

		$result = $this->run('
			const square = (x, n, half) => [{ x: x - half, n: n - half }, { x: x + half, n: n - half }, { x: x + half, n: n + half }, { x: x - half, n: n + half }];
			const land = new ScenePlanLand([{ id: 1, points: square(0, 0, 50) }, { id: 2, points: square(250, 0, 50) }]);
			const east = land.islands.find(island => island.zones[0].id === 2);
			const origin = { lng0: 0, lat0: 0, kx: 1, ky: 1 };
			const decor = Object.assign(Object.create(MapSceneDecor.prototype), { geometry: { land }, origin, blockers: [] });
			const far = { x: Math.max(...land.moved(east).map(q => q.x)) + 160, n: 0 };
			const real = ScenePlanGeometry.sub(far, east.offset);

			emit({
				bounded: decor.islandOf(far) === null,
				road: decor.startRefusal({ def: MapSceneDecor.KITS.route }, far) === null,
				pipe: decor.startRefusal({ def: MapSceneDecor.KITS.tuyau }, far),
				coordinates: decor.coordinates(far),
				real: [real.x, real.n],
				reread: land.at(real) === east
			});
		');

		$this->assertTrue($result['bounded'] ?? FALSE, "à 160 m de l'îlot, le point est hors de portée");
		$this->assertTrue($result['road'] ?? FALSE, "une route y commence, au-delà du trait");
		$this->assertEquals('outside', $result['pipe'] ?? NULL, "un tuyau y reste refusé");
		$this->assertEquals($result['real'] ?? 'absent', $result['coordinates'] ?? NULL, "le point s'enregistre sur l'îlot le plus proche, sans son décalage");
		$this->assertTrue($result['reread'] ?? FALSE, "et se relit sur cet îlot");

	}

	public function testHandlesThinOutOnTheScreen(): void {

		$result = $this->run('
			const screen = Array.from({ length: 21 }, (_, i) => ({ x: i * 10, y: 0 }));
			emit({ plain: MapSceneDecor.sparse(screen, 44, null), chosen: MapSceneDecor.sparse(screen, 44, 7) });
		');

		$this->assertEquals([0, 5, 10, 15, 20], $result['plain'] ?? NULL, "un rond par cible de 44 px, les deux bouts compris");
		$this->assertEquals([0, 5, 7, 12, 17, 20], $result['chosen'] ?? NULL, "le point choisi garde son rond, et les suivants se comptent depuis lui");

	}

	/**
	 * Joue un scénario sous node avec les fichiers de la scène, et rend ce qu'il émet. `session(kit, { tracePoints, line })` ouvre
	 * une pose dont le tracé est en main : neuf, ou repris par « Continuer » depuis le dernier point de `line`. Le plan s'y voit à
	 * `scale` pixels par mètre, 10 par défaut, `press(x, n)` est l'événement d'un pointeur sur ce point, `fire()` le rejoue aux écouteurs du canevas et
	 * `draw()` un glissé entier sur une ligne, `click()` un clic. `marked()` donne à la pose de quoi montrer ses poignées et la
	 * pastille qui termine. `land()` relève la ligne posée dans `landed`, `update()` dans `updates`, et
	 * `listening()` compte les écouteurs que le glissé a laissés sur le canevas.
	 */
	private function run(string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");

				const page = { window: {}, document: { addEventListener: () => {} }, console, getComputedStyle: () => ({ left: "16px", getPropertyValue: () => "44px" }) };
				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const { MapSceneDecor, ScenePlanGeometry, ScenePlanLand } = vm.runInContext(source + "\n;({ MapSceneDecor, ScenePlanGeometry, ScenePlanLand })", vm.createContext(page));

				const listeners = {};
				const canvas = {
					addEventListener: (type, listener) => { listeners[type] = [...(listeners[type] ?? []), listener]; },
					removeEventListener: (type, listener) => { listeners[type] = (listeners[type] ?? []).filter(other => other !== listener); },
					getBoundingClientRect: () => ({ left: 0, top: 0, right: 2000, bottom: 2000, width: 2000, height: 2000 }),
					style: {}
				};
				const fire = (type, event) => (listeners[type] ?? []).slice().forEach(listener => listener(event));
				const listening = () => Object.values(listeners).reduce((total, list) => total + list.length, 0);

				let scale = 10;

				const press = (x, n, more = {}) => ({ clientX: x * scale, clientY: -n * scale, pointerId: 1, pointerType: "mouse", button: 0, buttons: 0, isPrimary: true, shiftKey: false, ctrlKey: false, metaKey: false, p: { x, n }, ...more });

				const click = (decor, x, n) => {
					decor.down(press(x, n));
					decor.up(press(x, n));
				};

				const draw = (decor, line, each = () => {}) => {
					decor.down(press(line[0].x, line[0].n));
					line.slice(1).forEach(p => {
						fire("pointermove", press(p.x, p.n));
						each();
					});
					decor.up(press(line.at(-1).x, line.at(-1).n));
				};

				const traceLimit = '.$this->getTraceLimit().';

				const session = (kit, { tracePoints = '.MapSetting::DECOR_TRACE_POINTS.', line = null } = {}) => {

					const decor = Object.create(MapSceneDecor.prototype);
					const e = { ...MapSceneDecor.element(kit, { x: 0, n: 0 }), thick: .6, bad: null };

					Object.assign(decor, {
						active: true, armed: null, selected: null, tracing: null, held: null, point: null, downAt: null,
						elements: [], removals: [], areas: [], landed: [], updates: [], restored: 0,
						tracePoints, traceLimit, canvas, tools: {}, controls: { enablePan: true },
						layers: { typeOf: () => null, active: e.layer },
						sheet: { dataset: { length: "{value} m" } },
						refusals: { points: "plus de {value} points", limit: "trop lourd", short: "trop court", long: "trop long" },
						pick: event => event.p,
						project: points => points.map(p => ({ x: p.x * scale, y: -p.n * scale, z: 0 })),
						geometry: { land: new ScenePlanLand([]) },
						landRefusal: () => null,
						startRefusal: () => null,
						onBed: () => false,
						contacts: () => ({ islands: new Set([1]), bed: false, element: false }),
						paintRefusal: () => {},
						build: built => {
							built.path = built.trace;
							built.root = (built.trace.length > 1) ? {} : null;
							built.bad = decor.refusal(built);
						},
						drop: dropped => { dropped.root = null; },
						tell: () => {}, tellPoint: () => {}, hush: () => {}, refresh: () => {}, showTracing: () => {},
						disarm: () => { decor.tracing = null; decor.armed = null; },
						land: () => { decor.landed.push(MapSceneDecor.lineOf(decor.armed)); },
						update: (updated, before, after) => decor.updates.push(after),
						restore: () => { decor.restored++; },
						describe: described => ({ trace: described.trace })
					});

					if(line === null) {
						decor.armed = e;
						decor.tracing = { e, points: [], kept: 0, cursor: null, before: null, reversed: false, freehand: null, strokes: [], shaped: null, verdict: null, contacts: null, tail: null };
					} else {
						e.id = 1;
						decor.lay(e, line);
						decor.elements.push(e);
						decor.selected = e;
						decor.point = line.length - 1;
						decor.extend();
					}

					return decor;

				};

				const marked = decor => Object.assign(decor, {
					handles: [],
					asideLabel: null,
					container: { qs: () => ({ getBoundingClientRect: () => ({ bottom: 0 }) }) },
					sheet: { ...decor.sheet, getBoundingClientRect: () => ({ top: 2000 }) },
					geometry: { ...decor.geometry, height: () => 0 },
					unproject: at => at,
					unpoint: { position: { copy: () => {} } },
					ending: { position: { copy: () => {} } },
					handle: () => ({ position: { set: () => {} }, element: { dataset: {}, classList: { toggle: () => {} } } })
				});

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

	// Le plafond du décor tel que la page le donne au navigateur
	private function getTraceLimit(): string {

		$h = new \ReflectionMethod(SceneUi::class, 'getDecorSheet')->invoke(NULL, new \structure\Structure(['id' => \structure\FixtureLib::F1]));

		return preg_match('/data-trace-limit="([^"]*)"/', $h, $match) ? html_entity_decode($match[1], ENT_QUOTES) : 'null';

	}

}
?>

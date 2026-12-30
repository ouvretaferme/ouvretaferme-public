<?php
namespace map;

/**
 * « Continuer » sur un tracé posé (`static/js/sceneDecor.js`, `MapSceneDecor`), éprouvé sous node : il ne se propose que sur un
 * point d'extrémité choisi, prolonge depuis ce point, à la fin depuis le dernier et avant le premier depuis le premier, et Échap
 * n'y retire que les points neufs avant de rendre le tracé d'avant. Suppr sur un bout d'un tracé de deux points, qui se choisit
 * désormais pour « Continuer », retire le tracé. Le coin où une ligne se ferme se tire et se retire d'un bloc, sans l'ouvrir.
 *
 * Aucune écriture, aucune base ouverte : `update()` relève ce qui partirait.
 *
 * Lancement : dev/test package=map file=DecorContinue
 */
class DecorContinueTest extends \Test {

	public function testOnlyAnEndOffersToContinue(): void {

		$result = $this->run('
			const ends = (line, points) => {
				const decor = session(line);
				return points.map(point => {
					decor.point = point;
					return decor.chosenEnd();
				});
			};

			emit({ three: ends(LINE, [0, 1, 2, null]), two: ends(LINE.slice(0, 2), [0, 1]) });
		');

		$this->assertEquals(['first', NULL, 'last', NULL], $result['three'] ?? NULL, "sur trois points, seuls le premier et le dernier proposent « Continuer », ni le milieu ni le tracé entier");
		$this->assertEquals(['first', 'last'], $result['two'] ?? NULL, "sur deux points, chacun est un bout");

	}

	public function testAMiddlePointStartsNothing(): void {

		$result = $this->run('
			const middle = session(LINE);
			middle.point = 1;
			middle.extend();

			const whole = session(LINE);
			whole.point = null;
			whole.extend();

			emit({ middle: middle.tracing === null, whole: whole.tracing === null });
		');

		$this->assertTrue($result['middle'] ?? FALSE, "un point du milieu ne reprend pas le tracé");
		$this->assertTrue($result['whole'] ?? FALSE, "le tracé entier ne se reprend pas");

	}

	public function testFromTheLastPointNewPointsGoAtTheEnd(): void {

		$result = $this->run('
			const decor = session(LINE);
			decor.point = 2;
			decor.extend();
			decor.plot({ x: 30, n: 0 });
			decor.plot({ x: 40, n: 5 });
			decor.endTrace();

			emit({ line: line(decor.selected), updates: decor.updates.length, tracing: decor.tracing === null });
		');

		$this->assertEquals([[0, 0], [10, 0], [20, 0], [30, 0], [40, 5]], $result['line'] ?? NULL, "depuis le dernier point, les points neufs s'ajoutent à la fin");
		$this->assertEquals(1, $result['updates'] ?? NULL, "la reprise s'écrit d'une seule mise à jour");
		$this->assertTrue($result['tracing'] ?? FALSE, "la reprise est terminée");

	}

	public function testFromTheFirstPointNewPointsGoBefore(): void {

		$result = $this->run('
			const decor = session(LINE);
			decor.point = 0;
			decor.extend();
			decor.plot({ x: -10, n: 0 });

			const drawn = line(decor.selected);

			decor.plot({ x: -20, n: 5 });
			decor.endTrace();

			emit({ drawn, line: line(decor.selected), updates: decor.updates.length });
		');

		$this->assertEquals([[-10, 0], [0, 0], [10, 0], [20, 0]], $result['drawn'] ?? NULL, "pendant le geste, le tracé garde déjà son sens");
		$this->assertEquals([[-20, 5], [-10, 0], [0, 0], [10, 0], [20, 0]], $result['line'] ?? NULL, "depuis le premier point, les points neufs s'ajoutent avant, et le tracé garde son sens");
		$this->assertEquals(1, $result['updates'] ?? NULL, "la reprise s'écrit d'une seule mise à jour");

	}

	public function testEscapeRemovesOnlyTheNewPoints(): void {

		$result = $this->run('
			const steps = [];
			const decor = session(LINE);
			const before = decor.selected.trace;

			decor.point = 0;
			decor.extend();
			decor.plot({ x: -10, n: 0 });
			decor.plot({ x: -20, n: 0 });

			// Le pointeur quitte la scène : la ligne ne va plus jusqu\'à lui, elle s\'arrête à ses points
			decor.aimTrace(null);

			decor.unplot();
			steps.push(line(decor.selected));
			decor.unplot();
			steps.push(line(decor.selected));
			decor.unplot();

			emit({ steps, line: line(decor.selected), restored: decor.selected.trace === before, tracing: decor.tracing === null, updates: decor.updates.length });
		');

		$this->assertEquals([[[-10, 0], [0, 0], [10, 0], [20, 0]], [[0, 0], [10, 0], [20, 0]]], $result['steps'] ?? NULL, "Échap retire les points neufs, du dernier posé au premier");
		$this->assertEquals([[0, 0], [10, 0], [20, 0]], $result['line'] ?? NULL, "Échap ne retire aucun point du tracé repris");
		$this->assertTrue($result['restored'] ?? FALSE, "le dernier Échap rend la ligne d'avant");
		$this->assertTrue($result['tracing'] ?? FALSE, "et abandonne la reprise");
		$this->assertEquals(0, $result['updates'] ?? NULL, "une reprise abandonnée n'écrit rien");

	}

	public function testDeleteOnAnEndOfTwoPointsRemovesTheTrace(): void {

		$result = $this->run('
			const erased = (points, point) => {
				const decor = session(points);
				const calls = [];
				Object.assign(decor, { point, remove: () => calls.push("remove"), unbend: () => calls.push("unbend") });
				decor.erase();
				return calls;
			};

			emit({ two: erased(LINE.slice(0, 2), 1), three: erased(LINE, 2), none: erased(LINE, null) });
		');

		$this->assertEquals(['remove'], $result['two'] ?? NULL, "Suppr sur un bout d'un tracé de deux points retire le tracé, ce point ne pouvant pas se retirer");
		$this->assertEquals(['unbend'], $result['three'] ?? NULL, "Suppr sur un point d'un tracé de trois points retire ce point");
		$this->assertEquals(['remove'], $result['none'] ?? NULL, "Suppr sans point choisi retire le tracé");

	}

	public function testTheCornerWhereALineClosesMovesAsOne(): void {

		$result = $this->run('
			const square = [[0, 0], [20, 0], [20, 20], [0, 20], [0, 0]].map(([x, n]) => ({ x, n }));
			const dragged = (kit, points, index, steps, refused = () => false) => {
				const decor = session(points, kit);
				decor.reshape = (e, line) => { decor.lay(e, line); e.bad = refused(line) ? "bed" : null; };
				decor.refusals = { bed: "planche" };
				drag(decor, index, steps);
				return { line: line(decor.selected), updates: decor.updates.length, point: decor.point };
			};

			emit({
				first: dragged("cloture", square, 0, [{ x: -3, n: 0 }, { x: -5, n: -5 }]),
				last: dragged("haie", square, 4, [{ x: -5, n: -5 }]),
				path: dragged("chemin", square, 4, [{ x: -5, n: -5 }]),
				middle: dragged("cloture", square, 2, [{ x: 25, n: 25 }]),
				refused: dragged("cloture", square, 0, [{ x: -3, n: 0 }, { x: -9, n: 0 }], line => line[0].x < -5),
				// Le bout d\'une ligne ouverte passe sur son départ, puis continue : il ne l\'emmène pas
				through: dragged("cloture", [...square.slice(0, 4), { x: 0, n: 5 }], 4, [{ x: 0, n: 0 }, { x: -5, n: 0 }]),
				onto: dragged("cloture", [...square.slice(0, 4), { x: 0, n: 5 }], 4, [{ x: 0, n: 0 }])
			});
		');

		$moved = [[-5, -5], [20, 0], [20, 20], [0, 20], [-5, -5]];

		$this->assertEquals(['line' => $moved, 'updates' => 1, 'point' => 0], $result['first'] ?? NULL, "le coin d'une clôture fermée emmène ses deux côtés, d'une seule écriture");
		$this->assertEquals($moved, $result['last']['line'] ?? NULL, "par son dernier point comme par son premier");
		$this->assertEquals($moved, $result['path']['line'] ?? NULL, "un chemin qui fait un tour aussi");
		$this->assertEquals([[0, 0], [20, 0], [25, 25], [0, 20], [0, 0]], $result['middle']['line'] ?? NULL, "un autre point bouge seul");
		$this->assertEquals([[-3, 0], [20, 0], [20, 20], [0, 20], [-3, 0]], $result['refused']['line'] ?? NULL, "refusé, il reste à sa dernière place permise, toujours fermé");
		$this->assertEquals([[0, 0], [20, 0], [20, 20], [0, 20], [-5, 0]], $result['through']['line'] ?? NULL, "un bout ouvert qui passe sur l'autre ne l'emmène pas");
		$this->assertEquals(0, $result['onto']['point'] ?? NULL, "amené sur l'autre, il ferme la ligne, et c'est son coin qui est choisi");

	}

	public function testRemovingACornerKeepsTheLineClosed(): void {

		$result = $this->run('
			const square = [[0, 0], [20, 0], [20, 20], [0, 20], [0, 0]].map(([x, n]) => ({ x, n }));
			const triangle = [square[0], square[1], square[2], square[0]];
			const removed = (points, index) => {
				const decor = session(points, "cloture");
				decor.point = index;
				decor.unbend();
				return line(decor.selected);
			};

			emit({
				first: removed(square, 0), last: removed(square, 4), middle: removed(square, 1),
				corner: removed(triangle, 0), side: removed(triangle, 1), open: removed(square.slice(0, 4), 0),
				// Deux de ses points ont été amenés au même endroit
				stacked: removed([square[0], square[0], square[2], square[3], square[0]], 3)
			});
		');

		$this->assertEquals([[20, 0], [20, 20], [0, 20], [20, 0]], $result['first'] ?? NULL, "le coin retiré, la clôture se ferme sur le suivant");
		$this->assertEquals($result['first'] ?? 'absent', $result['last'] ?? NULL, "par son dernier point comme par son premier");
		$this->assertEquals([[0, 0], [20, 20], [0, 20], [0, 0]], $result['middle'] ?? NULL, "un autre point retiré la laisse fermée");
		$this->assertEquals([[20, 0], [20, 20]], $result['corner'] ?? NULL, "à moins de trois points distincts, elle s'ouvre sur les deux qui restent");
		$this->assertEquals([[0, 0], [20, 20]], $result['side'] ?? NULL, "quel que soit le point retiré, sans repasser sur elle-même");
		$this->assertEquals([[0, 0], [20, 20]], $result['stacked'] ?? NULL, "deux points au même endroit ne comptent que pour un");
		$this->assertEquals([[20, 0], [20, 20], [0, 20]], $result['open'] ?? NULL, "une ligne ouverte perd seulement son bout");

	}

	public function testAnEndBroughtOntoAStoredPointClosesTheLine(): void {

		$result = $this->run('
			// Relus de la base, à sept décimales de degré, les points s\'écartent de la grille de quelques millimètres
			const stored = [[.004, -.003], [20.002, .001], [20.003, 20.004], [-.002, 19.996], [.001, 5.002]].map(([x, n]) => ({ x, n }));
			const brought = (index, step) => {
				const decor = session(stored, "cloture");
				drag(decor, index, [step]);
				const e = decor.selected;
				return { looped: MapSceneDecor.looped(MapSceneDecor.lineOf(e)), point: decor.point, line: line(e).map(([x, n]) => [Math.round(x), Math.round(n)]) };
			};

			emit({ last: brought(4, { x: .3, n: .2 }), first: brought(0, { x: .2, n: 5.3 }), beside: brought(4, { x: 1, n: 0 }).looped });
		');

		$this->assertEquals(['looped' => TRUE, 'point' => 0, 'line' => [[0, 0], [20, 0], [20, 20], [0, 20], [0, 0]]], $result['last'] ?? NULL, "le dernier point amené sur le premier ferme une clôture relue de la base");
		$this->assertEquals([[0, 5], [20, 0], [20, 20], [0, 20], [0, 5]], ($result['first']['looped'] ?? FALSE) ? $result['first']['line'] : NULL, "et le premier amené sur le dernier aussi");
		$this->assertFalse($result['beside'] ?? TRUE, "une case à côté, la ligne reste ouverte");

	}

	public function testAClosedFenceHasNoEndToContinue(): void {

		$result = $this->run('
			const square = [[0, 0], [20, 0], [20, 20], [0, 20], [0, 0]].map(([x, n]) => ({ x, n }));
			const ends = kit => [0, 4].map(point => {
				const decor = session(square, kit);
				decor.point = point;
				const end = decor.chosenEnd();
				decor.extend();
				return [end, decor.tracing !== null];
			});

			emit({ fence: ends("cloture"), hedge: ends("haie"), path: ends("chemin") });
		');

		$this->assertEquals([[NULL, FALSE], [NULL, FALSE]], $result['fence'] ?? NULL, "une clôture fermée ne propose pas « Continuer »");
		$this->assertEquals([[NULL, FALSE], [NULL, FALSE]], $result['hedge'] ?? NULL, "une haie non plus");
		$this->assertEquals([['first', TRUE], ['last', TRUE]], $result['path'] ?? NULL, "un chemin qui revient sur son départ peut en repartir");

	}

	/**
	 * Joue un scénario sous node avec les fichiers de la scène, et rend ce qu'il émet. `session(points, kit)` ouvre une pose sur un chemin
	 * de ces points, choisi, dont `update()` relève chaque écriture dans `updates` ; le dessin et la mise en page sont neutres, et
	 * le pointeur d'un clic est le point du plan qu'il vise. `drag(decor, index, steps)` tire la poignée d'un point.
	 * `line(e)` rend la ligne d'un tracé en paires `[x, n]`, et `LINE` est un
	 * chemin droit de trois points.
	 */
	private function run(string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			(async () => {
				const { readFileSync } = await import("node:fs");
				const listeners = {};
				const vm = await import("node:vm");

				const source = ["base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				const { MapSceneDecor } = vm.runInContext(source + "\n;({ MapSceneDecor })", vm.createContext({ window: { addEventListener: (type, listener) => { listeners[type] = listener; }, removeEventListener: type => { delete listeners[type]; } }, document: { addEventListener: () => {} }, console, setTimeout: () => 0, clearTimeout: () => {} }));

				const LINE = [{ x: 0, n: 0 }, { x: 10, n: 0 }, { x: 20, n: 0 }];

				const line = e => MapSceneDecor.lineOf(e).map(q => [q.x, q.n]);

				const drag = (decor, index, steps) => {
					decor.bend({ button: 0, isPrimary: true, preventDefault: () => {}, clientX: 0, clientY: 0 }, { dataset: { handle: "point", index: String(index) } });
					steps.forEach(p => listeners.pointermove({ ...p, clientX: 100, clientY: 100 }));
					listeners.pointerup();
				};

				const session = (points, kit = "chemin") => {

					const decor = Object.create(MapSceneDecor.prototype);
					const e = { ...MapSceneDecor.element(kit, points[0]), id: 1, bad: null };

					decor.lay(e, points);

					return Object.assign(decor, {
						active: true,
						tracing: null,
						selected: e,
						point: null,
						elements: [e],
						updates: [],
						sheet: { dataset: { length: "{value} m" } },
						pick: event => event,
						build: () => {},
						settle: () => {},
						drop: () => {},
						contacts: () => ({ islands: new Set([1]), bed: false, element: false }),
						paintRefusal: () => {},
						tell: () => {},
						hush: () => {},
						refresh: () => {},
						showTracing: () => {},
						update: (e, before, after) => decor.updates.push(after)
					});

				};

				'.$scenario.'
			})();
		';

		return $this->evalNode($script) ?? [];

	}

}
?>

<?php
namespace map;

/**
 * La rupture entre deux lieux que l'affichage rapproche (`static/js/sceneBreak.js`, `MapSceneBreak`), éprouvée sous node tel que le
 * navigateur charge les fichiers : ce qui fait deux lieux, la terre que chacun garde, le fond entre eux et ce qui n'y tient pas, le
 * pré gardé sous ce que l'utilisateur a posé, la distance écrite et sa place à l'écran, et la coupe que la scène garde quand le paysage arrive,
 * s'éteint ou manque.
 *
 * Aucune écriture, aucune base ouverte : les parcelles et le décor sont écrits dans le scénario, en mètres. Le nuanceur qui coupe le sol,
 * l'eau et les chemins ne se compile pas sous node : il se juge dans Chrome.
 *
 * Lancement : dev/test package=map file=SceneBreak
 */
class SceneBreakTest extends \Test {

	public function testTwoPlacesStartWhereTheDisplayBringsThemCloser(): void {

		$result = $this->run('
			const count = gap => { const { L, cut } = scene([plot(0, 0), plot(100 + gap, 0)]); return [L.g.land.islands.length, cut !== null, Math.round(shown(L))]; };
			emit({ one: scene([plot(0, 0)]).cut === null, near: count(119), exact: count(120), far: count(121), away: count(4000) });
		');

		$this->assertTrue($result['one'], 'une seule parcelle : aucune coupe');
		$this->assertEquals([1, FALSE], array_slice($result['near'], 0, 2), 'deux parcelles à 119 m sont au même endroit, sans coupe : tout est exact entre elles');
		$this->assertEquals([[2, TRUE, 120], [2, TRUE, 120], [2, TRUE, 120]], [$result['exact'], $result['far'], $result['away']], 'à partir de 120 m elles font deux lieux, que l\'affichage range à 120 m : jamais plus loin que sur le terrain');

	}

	/**
	 * Le plan 3D, qui coupe le sol entre deux lieux, les range plus loin l'un de l'autre, que la structure ait des données de paysage ou
	 * non. Celui qui ne le coupe pas garde sa règle, et un plan déjà rangé, comme celui du bourg, ne bouge jamais.
	 */
	public function testThePlanSpreadsOnlyWhenItCutsTheGround(): void {

		$result = $this->run('
			const turned = Math.cos(45 * Math.PI / 180), ring = points => [...points, points[0]].map(({ x, n }) => [3 + x / 111320 / turned, 45 + n / 110540]);
			// Le coin sud-ouest de la plus petite de deux parcelles, à `gap` mètres à l\'est de l\'autre, et la ligne qui les sépare
			const read = (gap, more) => {
				const { zones, land } = new G({ center: [3, 45], zones: [plot(0, 0, 120), plot(120.2 + gap, 9.7, 100.6)].map((points, id) => ({ id: id + 1, coordinates: ring(points) })), plots: [], beds: [], bedsDrawn: [], ...more });
				return [Math.round(zones.get(2)[0].x * 10) / 10, ...land.folds().map(({ center }) => Math.round(center.x))];
			};
			emit({ without: [60, 90, 400].map(gap => read(gap)), tiles: read(400, { landscape: true }), given: [60, 90, 400].map(gap => read(gap, { cut: true })), joined: read(400, { joined: true, cut: true }) });
		');

		$this->assertEquals([[180.2], [188.7, 154], [188.7, 154]], $result['without'], 'sans coupe, deux parcelles à 90 ou 400 m se rangent à 68 m, et celles à 60 m restent à leur place');
		$this->assertEquals([188.7, 154], $result['tiles'], 'les données de paysage n\'y changent rien');
		$this->assertEquals([[180.2], [210.2], [240.7, 180]], $result['given'], 'avec elle, celles à 90 m gardent aussi leur place, et celles à 400 m se rangent à 120 m');
		$this->assertEquals([520.2], $result['joined'], 'un plan déjà rangé par sa propre règle garde le sien');

	}

	/**
	 * Entre deux lieux, le fond serrait les parcelles : il ne laissait qu'une vingtaine de mètres de terre de chaque côté.
	 */
	public function testFortyMetresOfGroundSeparateAPlotFromTheBackdrop(): void {

		$result = $this->run('
			// Le point du fond le plus proche d\'une parcelle, en mètres
			const read = plots => {
				const { L, cut } = scene(plots), rims = [...L.g.zones.values()].map(ring => [...ring, ring[0]]), N = MapSceneBreak.SIZE;
				run(cut.build());
				let least = Infinity;
				for(let j = 0; j < N; j++) for(let i = 0; i < N; i++) if(cut.values[j * N + i] < 0) least = Math.min(least, MapSceneLandscape.nearest(rims, { x: cut.C.x - cut.H + i * cut.step, n: cut.C.n + cut.H - j * cut.step }).L);
				return Math.round(least);
			};
			emit({ facing: read([plot(0, 0), plot(400, 0)]), askew: read([plot(0, 0), plot(350, 300)]), wide: read([plot(0, 0, 400), plot(900, 0, 400)]), three: read([plot(0, 0), plot(400, 60), plot(-90, 900, 60)]) });
		');

		foreach(['facing' => 'deux parcelles face à face', 'askew' => 'deux parcelles en biais', 'wide' => 'deux grandes parcelles', 'three' => 'trois lieux'] as $case => $name) {
			$this->assertTrue($result[$case] >= 40 and $result[$case] <= 60, $name.' : quarante mètres de terre au moins avant le fond : '.$result[$case]);
		}

	}

	/**
	 * Le relief raccorde les altitudes de deux lieux sur tout l'écart que l'affichage leur laisse : plus court, le raccord ferait un talus.
	 */
	public function testTheReliefOfTwoPlacesMeetsOverTheirWholeGap(): void {

		$result = $this->run('
			const Relief = vm.runInThisContext("MapSceneRelief"), size = 64, step = Relief.STEP;
			// Des tuiles d\'un point par pas : cent mètres d\'altitude à l\'ouest, cent quarante à l\'est de quatre cents mètres
			const tile = (x, y) => ({ x, y, altitudes: Buffer.from(Int16Array.from({ length: size * size }, (_, c) => ((x * size + c % size) * step < 400) ? 1000 : 1400).buffer).toString("base64") });
			const relief = { size, divisions: { lat: 1, lng: 1 }, tiles: [0, 1, 2, 3].flatMap(x => [0, 1].map(y => tile(x, y))) };
			// L\'altitude au milieu de l\'écart, puis à dix-sept et à trente mètres de ce milieu, du côté du lieu le plus bas
			const read = options => {
				const land = new ScenePlanLand([plot(100, 100), plot(600, 100)].map((points, id) => ({ id: id + 1, points })), options), zones = new Map(land.islands.flatMap(({ zones, offset }) => zones.map(({ id, points }) => [id, points.map(p => G.add(p, offset))])));
				const built = new Relief(relief, { land, zones, unproject: ({ x, n }) => [x / step + .5, n / step + .5] }), [west, east] = [1, 2].map(id => zones.get(id).map(({ x }) => x)), middle = (Math.max(...west) + Math.min(...east)) / 2;
				return [0, 17, 30].map(d => Math.round(built.altitude(middle - d, 150) * 10) / 10);
			};
			emit({ without: read({}), given: read({ cut: true }) });
		');

		foreach(['without' => 'sans coupe', 'given' => 'avec elle'] as $case => $name) {
			[$middle, , $end] = $result[$case];
			$this->assertTrue(abs($middle - 120) < 1.5 and $end < 102, $name.' : les deux altitudes se rejoignent au milieu, et chacun garde la sienne : '.json_encode($result[$case]));
		}

		$this->assertTrue($result['without'][1] < 102, 'sans coupe, le raccord tient dans les trente-quatre mètres du milieu : '.$result['without'][1]);
		$this->assertTrue($result['given'][1] > 105, 'avec elle, il va sur soixante : '.$result['given'][1]);

	}

	public function testASinglePlaceKeepsItsGround(): void {

		$result = $this->run('
			const read = plots => {
				const { L, cut } = scene(plots);
				if(cut !== null) run(cut.build());
				L.break = cut;
				const mat = L.s.materials.ground;
				L.ground();
				const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.standard.vertexShader, fragmentShader: THREE.ShaderLib.standard.fragmentShader };
				mat.onBeforeCompile(shader);
				return { key: mat.customProgramCacheKey(), uniforms: Object.keys(shader.uniforms).filter(name => ["rMap", "rBox", "rCrumbs"].includes(name)).length, middle: [L.fringe(...between(L)), L.faded(...between(L))] };
			};
			emit({ one: read([plot(0, 0)]), two: read([plot(0, 0), plot(400, 0)]) });
		');

		$this->assertEquals(['sol-landscape', 0, [1, 1]], [$result['one']['key'], $result['one']['uniforms'], $result['one']['middle']], 'un seul lieu : le sol garde son programme, et les volumes vont partout');
		$this->assertEquals(['sol-break-landscape', 3, [0, 1]], [$result['two']['key'], $result['two']['uniforms'], $result['two']['middle']], 'deux lieux : le sol a le sien, et aucun volume ne se tient entre eux');

	}

	public function testEachPlaceKeepsItsPlotsAndTheBackdropRunsBetweenThem(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 60), plot(-90, 900, 60)]);
			L.s.break = cut;
			run(L.split());

			const { islands } = L.g.land, rim = islands.map((island, k) => around(L, island).map(p => ({ at: cut.at(p.x, p.n), own: cut.place(p.x, p.n) === k })));
			// D\'une parcelle à l\'autre par le plus court, la largeur du fond et le nombre de bords
			const across = L.g.land.links.map(({ a, b }) => {
				const { a: p, b: q } = G.gap(L.g.land.moved(a), L.g.land.moved(b)), line = Array.from({ length: 401 }, (_, i) => cut.at(...Object.values(G.lerp(p, q, i / 400))) > 0);
				return [Math.round(line.filter(land => land === false).length / 400 * G.length(G.sub(q, p))), line.filter((land, i) => i > 0 && land !== line[i - 1]).length];
			});
			// Loin de tout, le fond reste nu
			const far = [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([i, j]) => cut.at(cut.C.x + i * (cut.H - 2), cut.C.n + j * (cut.H - 2)) < 0);
			emit({ places: islands.length, least: Math.min(...rim.flat().map(p => p.at)), own: rim.flat().every(p => p.own), ground: islands.every((island, k) => around(L, island).every(p => L.region(p.x, p.n) === k)), keep: Math.min(...islands.flatMap(island => around(L, island)).map(p => cut.keep(p.x, p.n))), across, far });
		');

		$this->assertEquals(3, $result['places'], 'le scénario porte trois lieux');
		$this->assertTrue($result['own'], 'le contour de chaque parcelle est dans son lieu');
		$this->assertTrue($result['ground'], 'et le sol y porte le paysage de ce lieu, pas celui d\'un voisin');
		$this->assertTrue($result['least'] > 16, 'la coupe passe à plus de seize mètres de chaque parcelle, où les volumes sont entiers : '.$result['least']);
		$this->assertEquals(1, $result['keep'], 'aucun volume ne s\'amenuise au bord d\'une parcelle');
		$this->assertEquals(2, count($result['across']), 'l\'affichage relie les trois lieux par deux écarts');

		foreach($result['across'] as [$wide, $edges]) {
			$this->assertEquals(2, $edges, 'entre deux parcelles voisines, une terre, le fond, l\'autre terre');
			$this->assertTrue($wide >= 14 and $wide <= 40, 'le fond fait entre quatorze et quarante mètres de large : '.$wide);
		}

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $result['far'], 'le paysage de chaque lieu s\'arrête autour de lui');

	}

	/**
	 * Autour des parcelles, le paysage va aussi loin que la terre de leur lieu, volumes compris, où que ce lieu se range. Une structure d'un seul
	 * tenant n'a pas de coupe, et son paysage va plus loin.
	 */
	public function testTheLandscapeGoesTwoHundredMetresAroundThePlots(): void {

		$result = $this->run('
			// De chaque coin des parcelles, vers le dehors du plan : jusqu\'où va la terre, et ce qui reste des volumes à cent soixante mètres
			const read = plots => {
				const { L, cut } = scene(plots);
				if(cut !== null) run(cut.build());
				L.break = cut;
				const rims = [...L.g.zones.values()].map(ring => [...ring, ring[0]]), away = p => MapSceneLandscape.nearest(rims, p).L, corners = [...L.g.zones.values()].flat();
				return corners.map(p => {
					const way = G.norm(G.sub(p, L.C)), at = d => G.add(p, G.mul(way, d));
					// Un coin tourné vers un autre lieu ne regarde pas le dehors
					if([60, 120, 180, 240].some(d => away(at(d)) < .85 * d)) return null;
					const land = (cut === null) ? null : Array.from({ length: 300 }, (_, d) => d).find(d => cut.at(...Object.values(at(d))) < 0);
					return { land: land && Math.round(away(at(land))), volumes: Array.from({ length: 18 }, (_, i) => i * 10 + 10).map(d => at(d)).filter(p => away(p) <= 160).every(({ x, n }) => L.fringe(x, n) === 1) };
				}).filter(corner => corner !== null);
			};
			// Cinq lieux de quatre cents mètres, que l\'affichage range à plus de six cents mètres du centre de la structure, puis un seul de quatorze cents
			emit({ two: read([plot(0, 0), plot(400, 0)]), wide: read([plot(0, 0, 400), plot(900, 0, 400), plot(-900, 0, 400), plot(0, 900, 400), plot(0, -900, 400)]), one: read([plot(0, 0)]), long: read([plot(0, 0, 1400)]) });
		');

		foreach(['two' => 'deux lieux', 'wide' => 'cinq grands lieux'] as $case => $name) {
			$this->assertTrue(count($result[$case]) >= 4, $name.' : des coins regardent le dehors : '.count($result[$case]));
			$lands = array_column($result[$case], 'land');
			$this->assertTrue(count($lands) === count($result[$case]) and min($lands) >= 190 and max($lands) <= 210, $name.' : la terre va à deux cents mètres des parcelles : '.json_encode($lands));
			$this->assertEquals([TRUE], array_values(array_unique(array_column($result[$case], 'volumes'))), $name.' : ses arbres et ses maisons vont avec elle');
		}

		foreach(['one' => 'un seul lieu', 'long' => 'un seul lieu de quatorze cents mètres'] as $case => $name) {
			$this->assertEquals(array_fill(0, 4, ['land' => NULL, 'volumes' => TRUE]), $result[$case], $name.' : aucune coupe, et son paysage est entier à la même distance');
		}

	}

	/**
	 * Paysage éteint, les galettes gardaient la terre du paysage, à deux cents mètres des parcelles et arrêtée par le lieu voisin : chacune
	 * portait les siennes contre un de ses bords. Les parcelles et l'écart entre deux lieux ne bougent pas.
	 */
	public function testWithoutALandscapeEachPlaceIsCentredOnItsPlots(): void {

		$result = $this->run('
			const read = (plots, options = {}) => [false, true].map(gathered => {
				const { L, cut } = scene(plots, { ...options, gathered });
				if(cut === null) return null;
				run(cut.build());
				const N = MapSceneBreak.SIZE, { land } = L.g;
				return {
					plots: [...L.g.zones.values()], tags: cut.tags.map(written), strokes: cut.tags.map(({ strokes }) => strokes.length > 0),
					// À gauche, à droite, en bas et en haut des parcelles de chaque lieu, la largeur de terre
					sides: land.islands.map((island, k) => {
						const own = [...cut.values.keys()].filter(c => cut.values[c] > 0 && cut.owner[c] === k), xs = own.map(c => cut.C.x - cut.H + (c % N) * cut.step), ns = own.map(c => cut.C.n + cut.H - Math.floor(c / N) * cut.step), hull = land.moved(island), at = axis => hull.map(p => p[axis]);
						const most = list => list.reduce((a, b) => Math.max(a, b)), least = list => list.reduce((a, b) => Math.min(a, b));
						return [least(at("x")) - least(xs), most(xs) - most(at("x")), least(at("n")) - least(ns), most(ns) - most(at("n"))].map(Math.round);
					})
				};
			});
			emit({ two: read([plot(0, 0), plot(400, 0)]), three: read([plot(0, 0, 300), plot(700, 60), plot(-90, 900, 60)]), small: read([plot(0, 0, 200), plot(400, 0, 20)]), one: read([plot(0, 0)]) });
		');

		foreach(['two' => 'deux lieux', 'three' => 'trois lieux', 'small' => 'une parcelle de vingt mètres'] as $case => $name) {

			[$lit, $off] = $result[$case];

			$this->assertEquals([$lit['plots'], $lit['tags']], [$off['plots'], $off['tags']], $name.' : les parcelles et les distances écrites ne changent pas');
			$this->assertEquals(array_fill(0, count($off['tags']), TRUE), $off['strokes'], $name.' : chaque distance a encore où se poser');
			$this->assertTrue(max(array_merge(...$lit['sides'])) > 180, $name.' : le scénario part de la terre du paysage : '.json_encode($lit['sides']));

			foreach($off['sides'] as $sides) {
				$this->assertTrue(min($sides) >= 36 and max($sides) <= 54, $name.' : la même largeur de terre de chaque côté des parcelles, vers l\'autre lieu comme au dehors : '.json_encode($sides));
			}

		}

		$this->assertEquals([NULL, NULL], $result['one'], 'un seul lieu n\'a pas de coupe, avec ou sans paysage');

	}

	/**
	 * La terre resserrée porte encore ce que la personne a posé, avec un pré autour, et ne va pas plus loin.
	 */
	public function testWithoutALandscapeWhatIsPlacedKeepsItsGround(): void {

		$result = $this->run('
			const plots = [plot(0, 0), plot(500, 0)], line = (from, to) => ({ kit: "chemin", p: from, angle: 0, thick: 2, wide: 2, trace: [{ x: 0, n: 0 }, G.sub(to, from)], path: [{ x: 0, n: 0 }, G.sub(to, from)] });
			const read = (elements, spots, options = {}) => {
				const [lit, off] = [false, true].map(gathered => { const { cut } = scene(plots, { ...options, elements, gathered }); run(cut.build()); return cut; }), N = MapSceneBreak.SIZE;
				// Les terres d\'un seul tenant que la grille porte
				const parts = cut => {
					const seen = new Uint8Array(N * N);
					let count = 0;
					for(let c = 0; c < N * N; c++) if(cut.values[c] > 0 && seen[c] === 0) {
						count++;
						for(const queue = [c]; queue.length > 0;) { const at = queue.pop(); if(seen[at] || !(cut.values[at] > 0)) continue; seen[at] = 1; queue.push(at - 1, at + 1, at - N, at + N); }
					}
					return count;
				};
				const west = [...off.values.keys()].filter(c => off.values[c] > 0).reduce((least, c) => Math.min(least, off.C.x - off.H + (c % N) * off.step), Infinity);
				return { ground: spots.map(p => [lit, off].map(cut => cut.at(p.x, p.n) > MapSceneBreak.EDGE)), room: spots.map(p => off.at(p.x, p.n) > 10), parts: parts(off), west: Math.round(west), crossing: off.crossing.length };
			};
			const posed = (x, n, kit = {}) => ({ kit: "arbre", p: { x, n }, angle: 0, size: 1, width: 5, depth: 5, ...kit }), along = (from, to) => Array.from({ length: 21 }, (_, i) => G.lerp(from, to, i / 20));
			const stream = [{ x: -10, n: 50 }, { x: -170, n: 50 }];
			emit({
				beside: read([posed(50, 150)], [{ x: 50, n: 150 }]), away: read([posed(-130, 50)], [{ x: -130, n: 50 }, { x: -90, n: 50 }]),
				hangar: read([posed(-60, 50, { building: 1, width: 12, depth: 40 })], [{ x: -60, n: 32 }, { x: -60, n: 68 }]),
				stream: read([line(...stream)], along(...stream)),
				sign: read([], [{ x: 2, n: 150 }, { x: 98, n: 150 }], { sign: { home: { footprint: [[0, 147], [100, 147], [100, 153], [0, 153]].map(([x, n]) => ({ x, n })) } } }),
				bare: read([], [])
			});
		');

		foreach(['beside' => 'un arbre à cinquante mètres', 'away' => 'un arbre à cent trente mètres', 'hangar' => 'un hangar', 'stream' => 'un cours d\'eau de cent soixante mètres', 'sign' => 'l\'enseigne'] as $case => $name) {
			$this->assertEquals([[TRUE, TRUE]], array_values(array_unique($result[$case]['ground'], SORT_REGULAR)), $name.' garde partout la terre que le paysage lui donnait');
			$this->assertEquals([TRUE], array_values(array_unique($result[$case]['room'])), $name.' : et un pré autour');
			$this->assertEquals(2, $result[$case]['parts'], $name.' tient à son lieu d\'un seul tenant');
		}

		$this->assertEquals(0, $result['stream']['crossing'], 'le cours d\'eau ne se coupe nulle part');
		$this->assertTrue($result['bare']['west'] <= -38 and $result['bare']['west'] >= -52, 'sans rien, la terre s\'arrête à 45 m : '.$result['bare']['west']);
		$this->assertTrue($result['stream']['west'] <= -180 and $result['stream']['west'] >= -206, 'et une trentaine de mètres après le bout du cours d\'eau : '.$result['stream']['west']);

	}

	/**
	 * Le paysage s'éteint : la coupe resserrée se monte sans rien changer à l'image, puis prend la place de l'autre. Il se rallume : l'autre revient
	 * tout de suite, telle quelle, et l'extinction suivante n'attend plus.
	 */
	public function testTheLandscapeTurnedOffAndOnGivesTheSameGroundBack(): void {

		$result = $this->run('
			const tree = { kit: "arbre", p: { x: 50, n: 60 }, angle: 0, width: 4, depth: 4, size: 1 }, { L, cut } = scene([plot(0, 0), plot(400, 0)], { elements: [tree] }), { s } = L;
			Object.assign(s, { break: cut, landscape: null });
			while(cut.advance(1000) === false);
			s.lay(cut);
			const turn = gathered => { s.gathered = gathered; const before = s.break; before.turn(); let images = 0; for(; images < 1e5 && s.break.near !== gathered; images++) s.break.renew(); return images; };
			const laid = () => [s.break.uniforms.rMap.value === s.break.texture, s.scene.children.length === 1 && s.scene.children[0] === s.break.group, s.break.removed];
			const image = () => createHash("md5").update(Buffer.from(s.break.texture.image.data.buffer)).digest("hex") + s.break.uniforms.rBox.value.toArray();
			const { createHash } = await import("node:crypto"), first = image(), steps = [], gone = [];
			cut.texture.addEventListener("dispose", () => gone.push("paysage"));

			const waited = turn(true), near = s.break;
			near.texture.addEventListener("dispose", () => gone.push("parcelles"));
			steps.push(waited > 0, near !== cut, image() !== first, laid());
			steps.push(turn(false), s.break === cut, image() === first, laid());
			steps.push(turn(true), s.break === near, laid());

			// Rallumé avant que la coupe resserrée ne soit finie, rien ne change
			turn(false);
			s.break.other.dispose(); s.break.other = null; gone.length = 0;
			s.gathered = true; cut.turn(); cut.renew(); s.gathered = false; cut.turn(); cut.renew();
			const hasty = [s.break === cut, cut.next === null, laid()];

			// Un arbre posé entre-temps : la coupe gardée ne vaut plus
			turn(true);
			tree.p = { x: 50, n: 150 };
			const stale = [turn(false) > 0, s.break !== cut, s.break.at(50, 330) > 0, gone.join()];

			const last = s.break, kept = last.other;
			let left = 0;
			for(const one of [last, kept]) one?.texture.addEventListener("dispose", () => left++);
			last.dispose();
			emit({ steps, hasty, stale, left: [left, kept === null ? 1 : 2], scene: s.scene.children.length });
		');

		$shown = [TRUE, TRUE, FALSE];

		$this->assertEquals([TRUE, TRUE, TRUE, $shown], array_slice($result['steps'], 0, 4), 'éteint : la coupe se monte en plusieurs images, puis le sol la lit');
		$this->assertEquals([0, TRUE, TRUE, $shown], array_slice($result['steps'], 4, 4), 'rallumé : la première revient aussitôt, au point près');
		$this->assertEquals([0, TRUE, $shown], array_slice($result['steps'], 8), 'éteint de nouveau : la seconde aussi');
		$this->assertEquals([TRUE, TRUE, $shown], $result['hasty'], 'deux clics de suite ne laissent rien en chemin');
		$this->assertEquals([TRUE, TRUE, TRUE, 'paysage'], $result['stale'], 'ce qui a été posé entre-temps y est, et l\'ancienne coupe se libère');
		$this->assertEquals($result['left'][1], $result['left'][0], 'la scène fermée, aucune ne reste en mémoire');
		$this->assertEquals(0, $result['scene'], 'ni à l\'image');

	}

	/**
	 * Le décor prévient à chaque jour d'une lecture : l'extinction du paysage n'attend pas qu'elle finisse.
	 */
	public function testTheLandscapeTurnedOffWhileTheSeasonPlaysTightensTheGround(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]), { s } = L;
			Object.assign(s, { break: cut, landscape: null });
			while(cut.advance(1000) === false);
			s.lay(cut);
			s.gathered = true;
			cut.turn();
			for(let i = 0; i < 1e4 && s.break === cut; i++) { s.break.changed(); s.break.renew(); }
			emit([s.break !== cut, s.break.near]);
		');

		$this->assertEquals([TRUE, TRUE], $result, 'un jour passe à chaque image, et la coupe resserrée se monte');

	}

	/**
	 * Un arbre à mi-chemin de deux lieux, en dehors du plan, n'est d'aucun : la grille resserrée va jusqu'à lui.
	 */
	public function testWithoutALandscapeATreeBetweenTwoPlacesKeepsItsMeadow(): void {

		$result = $this->run('
			const plots = [plot(0, 0), plot(0, 400), plot(900, 200)], hulls = outlines(scene(plots).L).map(hull => ["x", "n"].map(axis => hull.map(p => p[axis])));
			const [low, high] = hulls.sort(([a], [b]) => Math.min(...a) - Math.min(...b)).slice(0, 2).sort(([, a], [, b]) => Math.min(...a) - Math.min(...b));
			const p = { x: Math.min(...low[0], ...high[0]) - 95, n: (Math.max(...low[1]) + Math.min(...high[1])) / 2 };
			emit([false, true].map(gathered => {
				const { cut } = scene(plots, { elements: [{ kit: "arbre", p, angle: 0, size: 1, width: 5, depth: 5 }], gathered });
				run(cut.build());
				return cut.at(p.x, p.n) > MapSceneBreak.EDGE;
			}));
		');

		$this->assertEquals([TRUE, TRUE], $result, 'paysage allumé ou éteint, il a son pré');

	}

	/**
	 * Le fond entre les lieux est une herbe du plan, qui change avec la saison et avec la lumière, et le paysage n'y est pas calculé. Un ilot
	 * s'en détache par sa teinte, quelle que soit l'herbe de la structure, et par son liseré foncé. Le nuanceur se lit tel que la scène le
	 * monte, et ses deux fonctions, le fond et le bord, s'y calculent canal par canal.
	 */
	public function testTheBackdropIsAMeadowThatEachPlaceStandsOutFrom(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]), mat = new THREE.MeshToonMaterial(), zones = MapScene.grassZones(THREE), season = new MapScenePlanSeason(THREE);
			// La saison de la scène est là avant tout paysage, et dure autant que la matière du sol
			L.s.season = season;
			run(cut.build());
			L.break = cut;
			MapScene.grassTexture(mat, { value: 0 }, zones);
			L.s.materials.ground = mat;
			L.ground();
			const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
			mat.onBeforeCompile(shader);

			// Ce que rend le nuanceur loin de tout lieu et au bord d\'un lieu, et les fonctions qui en donnent la couleur
			const text = shader.fragmentShader, main = text.slice(text.indexOf("void main() {"));
			const far = main.match(/if\(rAt\(vGround\) < [^\n]*\n\s*gl_FragColor = vec4\((\w+)\((.*)\), 1\.\);[^}]*return;/), edge = main.match(/outgoingLight = (\w+)\(outgoingLight, ([^,]+),/);
			const glsl = { mix: (a, b, k) => a + (b - a) * k, fract: x => x - Math.floor(x), smoothstep: MapScene.smooth, floor: Math.floor, max: Math.max, int: Math.trunc, normalize: x => x, vec4: () => 1, viewMatrix: 1, RECIPROCAL_PI: 1 / Math.PI, getGradientIrradiance: () => 1, getHemisphereLightIrradiance: light => light };
			const read = name => {
				const at = text.indexOf("vec3 " + name + "("), open = text.indexOf("{", at), args = text.slice(text.indexOf("(", at) + 1, text.indexOf(")", at));
				return `const ${name} = (${args.replace(/\w+ (?=\w+)/g, "")}) => {${text.slice(open + 1, text.indexOf("\n}", open)).replace(/\b(vec3|float|int) (?=\w+ =)/g, "const ")}};`;
			};
			const paint = (k, day, call) => {
				const names = { ...glsl, vec3: (...rgb) => rgb[k] ?? rgb[0], diffuse: day.grass[k], directionalLights: [{ color: day.sun }], hemisphereLights: [1], rBackdrop: { x: shader.uniforms.rBackdrop.value[0], y: shader.uniforms.rBackdrop.value[1] }, grassRatio: shader.uniforms.grassRatio.value.map(ratio => ratio.getComponent(k)), grassSteps: shader.uniforms.grassSteps.value, rGrain: () => 0 };
				return new Function(...Object.keys(names), `${read(far[1])} ${read(edge[1])} return ${call};`)(...Object.values(names));
			};
			const shade = (day, call) => [0, 1, 2].map(k => paint(k, day, call));

			// Les semaines 5, 20, 31 et 42 de 2026, sous un soleil blanc : `grass`, l\'herbe d\'un ilot sans ses aplats, et `far`, le fond
			const light = 3 / Math.PI, backdrop = far[1] + "(2.)";
			const days = grass => {
				season.useGrass(grass);
				return ["2026-01-26", "2026-05-11", "2026-07-27", "2026-10-12"].map(date => {
					const day = { grass: season.at(date).grass, sun: 2 };
					MapScene.grassRatios(zones, season.at(date));
					return { grass: day.grass.map(channel => channel * light), far: shade(day, backdrop), flat: shade(day, far[1] + "(1.)"), dim: shade({ ...day, sun: 1 }, backdrop) };
				});
			};
			const all = Object.fromEntries(Object.keys(MapScene.GRASSES).map(grass => [grass, days(grass)]));

			// Le bord d\'un ilot gris, de deux mètres dans le fond à dix mètres dans la terre : `rGrain()` écarté, la coupe passe à un mètre
			season.useGrass("lush");
			const summer = season.at("2026-07-27");
			MapScene.grassRatios(zones, summer);
			const rim = [-2, 1.4, 10].map(f => shade({ grass: summer.grass, sun: 2 }, edge[1] + "(.5, 2., 0., " + f + ", .1)"));

			emit({ all, rim, flats: edge[2] === far[2], order: [main.indexOf("float tone ="), main.indexOf(far[0]), main.indexOf("pTexel(")] });
		');

		$this->assertEquals(6, count($result['all']), 'les six herbes du plan');

		foreach($result['all'] as $grass => $days) {

			$this->assertEquals(4, count($days), 'quatre semaines pour l\'herbe '.$grass);

			foreach($days as $day => ['grass' => $place, 'far' => $far, 'flat' => $flat, 'dim' => $dim]) {
				$gap = $this->deltaE($place, $far);
				$this->assertTrue($gap >= 10, 'un ilot se détache du fond par sa teinte, herbe '.$grass.', semaine '.[5, 20, 31, 42][$day].' : '.round($gap, 1));
				$this->assertTrue($far[1] > 1.1 * $far[0] and $far[1] > 1.1 * $far[2], 'le fond est un pré vert, ni crème, ni paille, ni gris, herbe '.$grass.' : '.json_encode($far));
				$this->assertTrue($far[1] > 1.01 * $flat[1], 'il porte les aplats de l\'herbe : '.json_encode([$flat, $far]));
				$this->assertTrue($dim[1] < .8 * $far[1], 'sous un soleil deux fois plus faible, il s\'assombrit');
				$this->assertTrue($far !== $days[($day + 1) % 4]['far'], 'et il n\'a pas la même couleur d\'une saison à l\'autre, herbe '.$grass);
			}

		}

		foreach(['tender', 'lush'] as $grass) {
			foreach($result['all'][$grass] as ['grass' => $place, 'far' => $far]) {
				$this->assertTrue(min($far[0] / $place[0], $far[1] / $place[1], $far[2] / $place[2]) > 1.1, 'sous une herbe soutenue, le fond est plus pâle qu\'elle : '.json_encode([$place, $far]));
			}
		}

		[$out, $line, $in] = $result['rim'];
		$this->assertEquals(json_encode($result['all']['lush'][2]['far']), json_encode($out), 'le bord d\'un lieu se fond dans la même herbe que le reste du fond');
		$this->assertTrue(max($line) < .75 * .5, 'un liseré foncé cerne la terre : '.json_encode($line));
		$this->assertTrue(abs(min($in) - .5) < 1e-9 and abs(max($in) - .5) < 1e-9, 'et il s\'arrête à quelques mètres du bord : '.json_encode($in));
		$this->assertTrue($result['flats'], 'les aplats de l\'herbe passent du fond à son bord');

		$this->assertTrue(0 < $result['order'][0] and $result['order'][0] < $result['order'][1] and $result['order'][1] < $result['order'][2], 'loin de tout lieu, le nuanceur rend le fond avant de lire le paysage');

	}

	/**
	 * La matière du sol garde les uniformes de la première coupe tant que la scène est ouverte : ils retenaient avec eux le premier paysage, et
	 * ses cartes de plusieurs dizaines de mégaoctets, bien après son retrait.
	 */
	public function testAWithdrawnLandscapeIsNotKeptByTheGround(): void {

		$result = $this->run('
			require("node:v8").setFlagsFromString("--expose_gc");
			const gc = vm.runInNewContext("gc"), soil = { userData: {}, onBeforeCompile() {}, customProgramCacheKey: () => "sol" }, season = { grassName: "lush" };

			// Un seul sol et une seule saison pour les deux paysages, comme dans la scène
			const pass = () => {
				const { L, cut } = scene([plot(0, 0), plot(400, 0)]);
				L.s.materials.ground = soil;
				L.s.season = season;
				L.break = cut;
				run(cut.build());
				cut.lay();
				const shown = soil.userData.break.rMap.value === cut.texture && cut.texture !== null;
				cut.dispose();
				return { shown, land: new WeakRef(L), cut: new WeakRef(cut) };
			};
			const passed = [pass(), pass()], read = () => soil.userData.break.rBackdrop.value.join();

			// Ce que le moteur compile en tâche de fond tient encore un instant le dernier paysage : il a soixante tours pour le rendre, quand un
			// paysage que le sol retient ne part jamais
			const held = () => passed.map(({ land, cut }) => [land, cut].filter(ref => ref.deref() !== undefined).length);
			let kept = null;
			for(let k = 0; k < 60 && (kept === null || Math.max(...kept) > 0); k++) {
				await new Promise(resolve => setImmediate(resolve));
				gc();
				kept = held();
			}
			const lush = read();
			season.grassName = "pale";
			emit({ shown: passed.map(({ shown }) => shown), kept, follows: lush !== read() });
		');

		$this->assertEquals([TRUE, TRUE], $result['shown'], 'le sol lit la coupe de chaque paysage à son tour');
		$this->assertEquals([0, 0], $result['kept'], 'retiré, aucun des deux ne reste en mémoire');
		$this->assertTrue($result['follows'], 'et le fond suit encore l\'herbe de la structure');

	}

	/**
	 * Un arbre près d'une parcelle fait partie de son lieu, et la coupe le contourne : là où elle passait de la parcelle à l'arbre, la grille
	 * sautait de plusieurs mètres et le fond faisait une encoche.
	 */
	public function testTheEdgeOfTheBackdropHasNoNotch(): void {

		$result = $this->run('
			const plots = [plot(0, 0), plot(400, 0)], { L } = scene(plots), solid = (x, n, width, depth) => ({ kit: "massif", p: { x, n }, angle: 0, width, depth, size: 1 });
			const [p, q] = ends(L), middle = G.lerp(p, q, .5), sides = L.g.land.islands.map(island => { const rim = around(L, island), xs = rim.map(({ x }) => x), east = xs[0] < middle.x; return { x: east ? Math.max(...xs) : Math.min(...xs), way: east ? 1 : -1, n: Math.min(...rim.map(({ n }) => n)) }; });
			// Au bord de la coupe, les points où la grille grandit de plus de deux mètres en un mètre : le grain du bord en fait un et demi au plus
			const read = elements => {
				const { cut } = scene(plots, { elements }), N = MapSceneBreak.SIZE, found = { edge: 0, jumps: 0 };
				run(cut.build());
				for(let j = 0; j < N - 1; j++) for(let i = 0; i < N - 1; i++) {
					const c = j * N + i, slope = Math.max(Math.abs(cut.values[c + 1] - cut.values[c]), Math.abs(cut.values[c + N] - cut.values[c])) / cut.step;
					if(Math.abs(cut.values[c]) < 3) { found.edge++; if(slope > 2) found.jumps++; }
				}
				return found;
			};
			emit({
				bare: read([]),
				trees: read(sides.flatMap(({ x, way, n }, side) => [12, 48, 91].map((at, i) => solid(x + way * (8 + 3 * i), n + at + side * 9, 8, 8)))),
				barn: read([solid(middle.x, middle.n, 24, 10)])
			});
		');

		foreach(['bare' => 'rien de posé', 'trees' => 'des arbres à huit, onze et quatorze mètres des parcelles', 'barn' => 'un hangar sur le fond'] as $case => $name) {
			$this->assertTrue($result[$case]['edge'] > 500, $name.' : le bord est lu en '.$result[$case]['edge'].' points');
			$this->assertEquals(0, $result[$case]['jumps'], $name.' : le bord ondule sans encoche');
		}

	}

	public function testNothingStandsOnTheBackdrop(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]);
			run(cut.build());
			L.break = cut;
			// Un pré nu : rien d\'autre que la coupe n\'écarte un arbre ni une bête
			for(const grid of ["dZone", "dBed", "dPlot", "dDecor", "dRoad", "dWater", "dSign"]) L[grid] = new Float32Array(L.N * L.N).fill(500);
			let grows = null;
			Object.assign(L, { decor: () => 500, lane: () => 500, shore: () => 500, sign: () => 500, zone: () => 500, outside: () => 500, bed: () => 500, tilled: () => false });
			Object.assign(L.s, { meadow: { bar: barred => { grows = p => barred(p) === false; } } });
			Object.assign(L.s.decor, { cover() {} });
			L.settle();

			const [p, q] = ends(L), line = Array.from({ length: 200 }, (_, i) => G.lerp(p, q, (i + .5) / 200)).map(({ x, n }) => ({ f: cut.at(x, n), tree: L.free(x, n, 2, 6), hedge: L.free(x, n, .5, 1), beast: L.grazes({ x, n }), flower: grows({ x, n }) }));
			const backdrop = line.filter(({ f }) => f < 0), land = line.filter(({ f }) => f > 12), edge = line.filter(({ f }) => f > 0 && f < 3.8);
			emit({
				backdrop: [backdrop.length > 20, backdrop.some(({ tree, hedge, beast, flower }) => tree || hedge || beast || flower)],
				land: [land.length > 20, land.every(({ tree, hedge, beast, flower }) => tree && hedge && beast && flower)],
				edge: [edge.length > 2, edge.some(({ tree, hedge, beast }) => tree || hedge || beast)],
				// Un arbre de six mètres de cime demande plus de terre qu\'un buisson
				reach: ["hedge", "tree", "beast"].map(name => Math.min(...line.filter(p => p[name]).map(({ f }) => f))),
			});
		');

		$this->assertEquals([TRUE, FALSE], $result['backdrop'], 'ni arbre, ni haie, ni bête, ni fleur sur le fond');
		$this->assertEquals([TRUE, TRUE], $result['land'], 'à douze mètres de la coupe, tout y tient');
		$this->assertEquals([TRUE, FALSE], $result['edge'], 'et rien au bord, où le lavis ronge la terre');
		$this->assertTrue($result['reach'][0] > 3.8 and $result['reach'][1] > 7, 'une cime ne déborde pas de sa terre : '.json_encode($result['reach']));
		$this->assertTrue($result['reach'][2] > 4.5, 'et une bête, qui fait quelques pas, reste plus loin du bord qu\'un buisson : '.$result['reach'][2]);

	}

	public function testWhatTheUserPlacedOnTheBackdropKeepsItsMeadow(): void {

		$result = $this->run('
			const plots = [plot(0, 0), plot(400, 0)], bare = scene(plots), [p, q] = ends(bare.L);
			run(bare.cut.build());

			// Une cabane de quatre mètres sur six, posée tous les six mètres d\'une parcelle à l\'autre
			const read = (element, corners) => {
				const { L, cut } = scene(plots, element);
				run(cut.build());
				// Le bord de la terre depuis ce qui est posé, vers chacun des deux lieux
				const walk = (from, to) => { for(let i = 0; i <= 400; i++) { const { x, n } = G.lerp(from, to, i / 400); if(cut.at(x, n) < 0) return true; } return false; };
				const middle = corners.reduce((sum, c) => G.add(sum, G.mul(c, 1 / corners.length)), { x: 0, n: 0 });
				// Le fond franc, grain du lavis compris, que chaque bout de ce qui est posé laisse d\'un côté ou de l\'autre, en mètres
				const lines = Array.from({ length: 9 }, (_, i) => corners.reduce((sum, c, k) => G.add(sum, G.mul(c, (k < 2 ? 8 - i : i) / 16)), { x: 0, n: 0 }));
				const open = lines.map(at => Math.max(...[-1, 1].map(way => Array.from({ length: 240 }, (_, i) => cut.at(at.x + way * i / 4, at.n)).filter(f => f < -.7).length / 4)));
				// Et la terre la plus basse qui le relie à l\'un des deux lieux
				const root = lines.map(at => Math.max(...[-1, 1].map(way => Math.min(...Array.from({ length: 120 }, (_, i) => cut.at(at.x + way * i / 4, at.n))))));
				return { open: Math.min(...open), root: Math.min(...root), least: Math.min(...corners.map(c => cut.at(c.x, c.n))), split: [walk(middle, p), walk(middle, q)], plots: Math.min(...L.g.land.islands.flatMap(island => around(L, island)).map(c => cut.at(c.x, c.n))) };
			};
			const sheds = Array.from({ length: 21 }, (_, i) => G.lerp(p, q, i / 20)).filter(at => bare.cut.at(at.x, at.n) < 6);
			const shed = (at, w = 4, d = 6) => read({ elements: [{ kit: "cabane", p: at, angle: 0, width: w, depth: d, size: 1 }] }, [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([x, n]) => ({ x: at.x + x * w / 2, n: at.n + n * d / 2 })));
			const middle = G.lerp(p, q, .5), board = [[-3, -.5], [3, -.5], [3, .5], [-3, .5]].map(([x, n]) => ({ x: middle.x + x, n: middle.n + n }));
			// Une enseigne couchée tout le long du fond
			const long = [[-.5, -22], [.5, -22], [.5, 22], [-.5, 22]].map(([x, n]) => ({ x: middle.x + x, n: middle.n + n }));
			// Le paysage plante l\'enseigne ailleurs une fois le fond posé
			const signed = ring => ({ sign: { home: { footprint: ring }, scenic: { footprint: ring.map(({ x, n }) => ({ x: x + 300, n })) } } });
			// Deux hangars face à face, à `slip` mètres du milieu, le second large de `wide` mètres : le fond franc qui reste entre leurs murs, la
			// terre sous leurs coins, et le nombre de lieux qui les portent
			const facing = ([gap, wide = 24, slip = 0]) => {
				const walls = [-gap / 2 - 24, -gap / 2, gap / 2, gap / 2 + wide].map(x => middle.x + slip + x), barns = [0, 2].map(i => ({ kit: "cabane", p: { x: (walls[i] + walls[i + 1]) / 2, n: middle.n }, angle: 0, width: walls[i + 1] - walls[i], depth: 14, size: 1 }));
				const { cut } = scene(plots, { elements: barns });
				run(cut.build());
				const across = n => Array.from({ length: 321 }, (_, i) => cut.at(middle.x + (i - 160) / 8, middle.n + n)).filter(f => f < -.7).length / 8;
				return { open: Math.min(...[-7, -4, 0, 4, 7].map(across)), under: Math.min(...[walls[0], walls[3]].flatMap(x => [-7, 7].map(n => cut.at(x, middle.n + n)))), home: new Set(barns.map(({ p }) => cut.place(p.x, p.n))).size };
			};
			// Une cabane dans sa parcelle, et une autre sur le fond, du côté de l\'autre lieu : la terre la plus basse entre la première et le fond
			const land = (() => {
				const east = Math.sign(q.x - p.x), { cut } = scene(plots, { elements: [G.add(p, { x: -5 * east, n: 0 }), G.add(middle, { x: 6 * east, n: 0 })].map(p => ({ kit: "cabane", p, angle: 0, width: 4, depth: 6, size: 1 })) });
				run(cut.build());
				return Math.min(...Array.from({ length: 69 }, (_, i) => cut.at(p.x + i / 2 * east, p.n)));
			})();
			emit({ facing: [[12], [6], [2], [6, 8, 3]].map(facing), land, before: bare.cut.at(middle.x, middle.n), sheds: sheds.map(at => shed(at)), barn: shed(middle, 24, 10), sign: read(signed(board), board), long: read(signed(long), long) });
		');

		$this->assertTrue($result['before'] < 0, 'sans rien de posé, le milieu est sur le fond');
		$this->assertTrue(count($result['sheds']) >= 4, 'le scénario pose des cabanes sur le fond : '.count($result['sheds']));

		$this->assertTrue($result['long']['open'] > 4, 'le long d\'une enseigne, le fond reste ouvert jusqu\'à l\'autre lieu : '.$result['long']['open'].' mètres');
		$this->assertTrue($result['long']['root'] > 2.4, 'et de l\'autre côté, son pré rejoint son lieu sans que le grain du lavis le troue : '.$result['long']['root']);

		// La quatrième fois, le second hangar est si court que son milieu est sur le pré que prend le premier
		foreach([12, 6, 2, 6] as $position => $gap) {
			['open' => $open, 'under' => $under, 'home' => $home] = $result['facing'][$position];
			$this->assertTrue($open >= 4, 'entre deux hangars à '.$gap.' mètres l\'un de l\'autre, le fond reste ouvert de quatre mètres : '.$open);
			$this->assertTrue($under > 1.5, 'et ils gardent leur terre de l\'autre côté : '.$under);
			$this->assertEquals(2, $home, 'chacun celle de son lieu');
		}

		$this->assertTrue($result['land'] > 5, 'entre deux cabanes éloignées, la terre d\'un lieu ne s\'ouvre pas : '.$result['land']);

		foreach([...$result['sheds'], 'hangar' => $result['barn'], 'enseigne' => $result['sign']] as $position => $placed) {
			$this->assertTrue($placed['open'] >= 4, 'à côté de ce qui est posé en '.$position.' aussi : '.$placed['open']);
		}

		// Un hangar aussi long que le fond est large y poserait un pont si l'autre lieu ne reculait pas
		foreach([...$result['sheds'], 'hangar' => $result['barn'], 'enseigne' => $result['sign'], 'longue enseigne' => $result['long']] as $position => $placed) {
			$this->assertTrue($placed['least'] > 1.5, 'ce qui est posé en '.$position.' garde de la terre sous ses quatre coins : '.$placed['least']);
			$this->assertTrue($placed['split'][0] or $placed['split'][1], 'son pré ne fait pas de pont d\'un lieu à l\'autre');
			$this->assertTrue($placed['plots'] > 4, 'et les parcelles gardent leur terre : '.$placed['plots']);
		}

	}

	/**
	 * Une enseigne de cent mètres est presque aussi longue que l'écart de deux lieux. Plantée en travers du fond, elle avait un bout rattaché à
	 * chacun d'eux, et une langue de terre passait dessous de l'un à l'autre. Rattachée au premier, elle ne prend rien aux parcelles de l'autre.
	 */
	public function testALongSignAcrossTheBackdropStandsOnASinglePlace(): void {

		$result = $this->run('
			// Une enseigne de `long` mètres, le milieu à `slip` mètres de celui du fond vers le second lieu et à `side` le long du fond, tournée de `turn`
			const read = (plots, long, { slip = 0, side = 0, turn = 0, elements = () => [] }) => {
				const [a, b] = ends(scene(plots).L), across = G.norm(G.sub(b, a)), along = { x: -across.n, n: across.x }, spot = (u, v) => G.add(G.lerp(a, b, .5), G.add(G.mul(across, u), G.mul(along, v)));
				const u = G.add(G.mul(across, Math.cos(turn)), G.mul(along, Math.sin(turn))), v = { x: -u.n, n: u.x }, ring = [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([i, j]) => G.add(spot(slip, side), G.add(G.mul(u, i * long / 2), G.mul(v, j * 3))));
				const { L, cut } = scene(plots, { sign: { home: { footprint: ring } }, elements: elements(spot) });
				run(cut.build());
				// La terre que l\'on atteint depuis chaque lieu sans passer par le fond franc, grain du lavis compris
				const { SIZE: N } = MapSceneBreak, cell = ({ x, n }) => Math.round((cut.C.n + cut.H - n) / cut.step) * N + Math.round((x - cut.C.x + cut.H) / cut.step);
				const lands = L.g.land.islands.map(island => {
					const next = [cell(G.centroid(L.g.land.moved(island)))], land = new Uint8Array(N * N).fill(0);
					land[next[0]] = 1;
					while(next.length > 0) { const at = next.pop(); for(const to of [at - 1, at + 1, at - N, at + N]) if(land[to] === 0 && cut.values[to] > -.7) { land[to] = 1; next.push(to); } }
					return land;
				});
				return { places: ring.map(p => lands.filter(land => land[cell(p)] === 1).length), least: Math.min(...ring.map(p => cut.at(p.x, p.n))), plots: Math.min(...L.g.land.islands.flatMap(island => around(L, island)).map(p => cut.at(p.x, p.n))) };
			};
			const facing = [plot(0, 0), plot(400, 0)], askew = [plot(0, 0), plot(350, 300)], at = [{}, { slip: 9 }, { side: 18 }, { turn: .7 }];
			emit({
				...Object.fromEntries(Object.entries({ facing, askew }).flatMap(([name, plots]) => [18, 90].map(long => [name + " " + long, at.map(where => read(plots, long, where))]))),
				// Le milieu de l\'enseigne du côté du premier lieu, et contre elle un hangar du côté de l\'autre
				shed: [read(facing, 90, { slip: -12, elements: spot => [{ kit: "cabane", p: spot(10, 20), angle: 0, width: 10, depth: 6, size: 1 }] })]
			});
		');

		$this->assertEquals([4, 4, 4, 4, 1], array_values(array_map(count(...), $result)), 'deux longueurs d\'enseigne entre deux lieux de face puis en biais, chacune à quatre places, et une près d\'un hangar');

		foreach($result as $case => $signs) {
			foreach($signs as $position => ['places' => $places, 'least' => $least, 'plots' => $plots]) {
				$this->assertEquals([1, 1, 1, 1], $places, 'enseigne '.$case.', place '.$position.' : ses quatre coins sont sur la terre d\'un seul lieu, que rien ne relie à l\'autre');
				$this->assertTrue($least > 1.5, 'enseigne '.$case.', place '.$position.' : et le grain du lavis ne les atteint pas : '.$least);
				$this->assertTrue($plots > 4, 'enseigne '.$case.', place '.$position.' : et les parcelles gardent leur terre : '.$plots);
			}
		}

	}

	/**
	 * Un chemin de l'IGN qui passe sous le fond ressortait sur le pré d'un objet posé là, en une tache beige à son pied.
	 */
	public function testAPathOfTheIgnLeavesNoStainAtTheFootOfAShed(): void {

		$result = $this->run('
			const plots = [plot(0, 0), plot(400, 0)], [p, q] = ends(scene(plots).L), east = Math.sign(q.x - p.x);
			// Une cabane sur le fond, quatre mètres plus près du premier lieu : au milieu, un arrondi de la grille dirait lequel garde son pré
			const at = G.add(G.lerp(p, q, .5), { x: -4 * east, n: 0 }), shed = { kit: "cabane", p: at, angle: 0, width: 6, depth: 6, size: 1 };
			const up = (from, to) => Array.from({ length: 41 }, (_, i) => ({ x: at.x + 5, n: at.n + from + (to - from) * i / 40 }));
			// Les chemins tels que le paysage les dessine, en mètres visibles sur la terre : tous, puis ceux du pied de la cabane
			const read = (elements, ...lines) => {
				const { L, cut } = scene(plots, { elements });
				run(cut.build());
				Object.assign(L, { break: cut, elements, objects: [], roads: lines.map(line => ({ line, wide: 2.5, kind: "chemin", island: 0 })), zone: () => 500, outside: () => 500 });
				const steps = L.led();
				let step = steps.next();
				while(step.done === false) step = steps.next();
				const seen = step.value.flatMap(({ line }) => MapSceneDecor.cut(line, 1)).filter(({ x, n }) => cut.at(x, n) > 0);
				return { drawn: step.value.length, seen: seen.length, foot: seen.filter(({ x, n }) => Math.hypot(x - at.x, n - at.n) < 9).length };
			};
			const along = up(-40, 40), across = [G.add(p, { x: -20 * east, n: 0 }), at], facing = [G.add(q, { x: 20 * east, n: 0 }), at];
			emit({ bare: read([], along), along: read([shed], along), alone: read([shed], up(-6, 8)), across: [read([], across), read([shed], across)], facing: read([shed], facing) });
		');

		$this->assertEquals(0, $result['bare']['seen'], 'sans rien de posé, le chemin passe entier sous le fond');
		$this->assertEquals([0, 2], [$result['along']['seen'], $result['along']['drawn']], 'le pré d\'une cabane ne le découvre pas : il s\'arrête avant elle et reprend après');
		$this->assertEquals(0, $result['alone']['seen'], 'un bout de chemin qui n\'existe que là s\'en va');
		$this->assertTrue($result['across'][0]['seen'] > 20 and $result['across'][0]['foot'] === 0, 'un chemin qui vient d\'une terre s\'arrête au bord du fond');
		$this->assertTrue($result['across'][1]['foot'] > 4, 'et va jusqu\'à la cabane quand son pré l\'y mène : '.json_encode($result['across']));
		$this->assertTrue($result['facing']['seen'] > 20 and $result['facing']['foot'] === 0, 'celui de l\'autre lieu s\'arrête à sa terre : '.json_encode($result['facing']));

	}

	/**
	 * L'eau et ce qui se pose à plat courent d'un lieu à l'autre : c'est leur matière qui s'arrête au bord du fond.
	 */
	public function testARiverAndACrossingStopAtTheBackdrop(): void {

		$result = $this->run('
			const line = n => [{ x: 40, n }, { x: 230, n }], river = { bed: line(50), line: line(50), wide: 2.5, ends: [1, 1], kind: "ruisseau", span: line(50), sense: 1, drains: [] }, lane = { id: 0, kind: "chemin", line: line(60), wide: 2.5 };
			// Ce que le paysage pose à plat, avec une rivière de l\'IGN, un de ses chemins, et celui de l\'utilisateur qui le croise au milieu
			const poured = plots => {
				const trace = [{ x: 146, n: 56 }, { x: 174, n: 64 }], path = { kit: "chemin", p: trace[0], angle: 0, thick: 2, wide: 2, trace, path: trace.map(q => G.sub(q, trace[0])) }, { L, cut } = scene(plots);
				if(cut !== null) run(cut.build());
				Object.assign(L, { break: cut, elements: [path], courses: [], rivers: [river], trails: [lane], roads: [lane], lakes: [], decor: () => 500, lane: () => 500, shore: () => 500 });
				Object.assign(L.s.decor, { material: new THREE.MeshToonMaterial(), depthMaterial: null, clock: { waterTime: { value: 0 } }, bridgeCuts: () => ({ ramps: 2.4 }), shows: () => true, raise: () => new THREE.BufferGeometry(), mark: piece => piece });
				L.s.decor.addons.mergeGeometries = ([piece]) => piece;
				run(L.water());
				return { cut, meshes: L.group.children };
			};
			const shade = (material, cut) => {
				const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
				material.onBeforeCompile(shader, null);
				return [cut !== null && shader.uniforms.rMap === cut.uniforms.rMap, /rEdge = rAt\(rGround\)[^;]*;\s*if\(rEdge < 0\.\) discard;/.test(shader.fragmentShader), shader.vertexShader.includes("rGround = ")];
			};
			const spots = ({ geometry: { attributes: { position } } }) => Array.from({ length: position.count }, (_, i) => ({ i, x: position.getX(i), n: -position.getZ(i) }));

			const two = poured([plot(0, 0), plot(400, 0)]), one = poured([plot(0, 0)]), { cut } = two, [water] = two.meshes, { color, flow } = water.geometry.attributes;
			emit({
				meshes: two.meshes.map(mesh => ({ backdrop: spots(mesh).filter(({ x, n }) => cut.at(x, n) < 0).length > 3, cut: shade(mesh.material, cut) })),
				one: one.meshes.map(({ material }) => shade(material, null)),
				// L\'eau au milieu du courant, sur la terre des deux lieux, jusqu\'au bord du fond
				full: [...new Set(spots(water).filter(({ i, x, n }) => flow.getZ(i) > 0 && cut.at(x, n) > 0).map(({ i }) => color.getW(i)))]
			});
		');

		$this->assertEquals(array_fill(0, 2, ['backdrop' => TRUE, 'cut' => [TRUE, TRUE, TRUE]]), $result['meshes'], 'la rivière et le croisement passent sur le fond, et leur matière s\'y arrête');
		$this->assertEquals([1], $result['full'], 'l\'eau garde sa couleur jusqu\'au bord');
		$this->assertEquals(array_fill(0, 2, [FALSE, FALSE, FALSE]), $result['one'], 'sur un seul lieu, elle garde sa matière');

	}

	public function testATraceStopsAtTheBackdrop(): void {

		$result = $this->run('
			const plots = [plot(0, 0), plot(400, 0)], { L } = scene(plots), [p, q] = ends(L), at = share => G.lerp(p, q, share);
			const way = (...points) => ({ kit: "chemin", p: points[0], angle: 0, thick: 2, wide: 2, trace: points.map(point => G.sub(point, points[0])), path: points.map(point => G.sub(point, points[0])) });
			// Ce que la coupe fait du tracé, la terre sous son milieu, et ce qu\'il reste de fond entre les deux parcelles
			const read = (...points) => { const { cut } = scene(plots, { elements: [way(...points)] }), middle = G.lerp(points[0], points.at(-1), .5); run(cut.build()); return [cut.crossing.length, cut.at(middle.x, middle.n) > 0, Array.from({ length: 101 }, (_, i) => at(i / 100)).filter(({ x, n }) => cut.at(x, n) < 0).length > 15]; };
			emit({ through: read(p, q), leaving: read(p, at(.55)), inside: read(p, G.add(p, { x: -40, n: 0 })), alone: read(at(.46), at(.54)) });
		');

		$this->assertEquals([1, FALSE, TRUE], $result['through'], 'un chemin qui va d\'une parcelle à l\'autre se coupe des deux côtés du fond');
		$this->assertEquals([1, TRUE, TRUE], $result['leaving'], 'celui qui finit sur le fond s\'arrête au bord de sa terre, sans l\'allonger');
		$this->assertEquals([0, TRUE, TRUE], $result['inside'], 'celui qui reste dans son lieu garde sa matière');
		$this->assertEquals([0, TRUE], array_slice($result['alone'], 0, 2), 'et celui qui tient entier sur le fond garde son pré, comme un objet posé là');

	}

	/**
	 * Dans l'éditeur du décor, les tracés passaient tous sur le fond. Seul celui que la personne modifie y reste entier.
	 */
	public function testATraceThatCrossesTheBackdropIsWholeWhileItIsEdited(): void {

		$result = $this->run('
			const plots = [plot(0, 0), plot(400, 0)], [p, q] = ends(scene(plots).L), trace = [{ x: 0, n: 0 }, G.sub(q, p)];
			const whole = new THREE.MeshToonMaterial(), mesh = () => new THREE.Mesh(new THREE.BufferGeometry(), whole);
			const crossing = { kit: "chemin", p, angle: 0, thick: 2, wide: 2, trace, path: trace, root: new THREE.Group().add(mesh(), mesh()) }, other = { kit: "rocher", p: { x: 0, n: 0 }, angle: 0, width: 1, depth: 1, size: 1, root: new THREE.Group().add(mesh()) };
			const { L, cut } = scene(plots, { elements: [crossing, other] });
			Object.assign(L.s.decor, { material: whole, xray: new THREE.MeshBasicMaterial(), stripes: mesh(), bridges: null, active: false });
			run(cut.build());

			const read = () => [...crossing.root.children, L.s.decor.stripes, ...other.root.children].map(({ material }) => material === whole ? "entier" : material.customProgramCacheKey().endsWith("-break") ? "coupé" : "autre");
			const steps = {};
			const step = name => { cut.dress(); steps[name] = read(); };
			step("shown");
			L.s.decor.active = true; step("open");
			for(const [name, held] of [["other", { selected: other }], ["selected", { selected: crossing }], ["armed", { armed: crossing }], ["traced", { tracing: { e: crossing } }]]) {
				Object.assign(L.s.decor, { selected: null, armed: null, tracing: null }, held); step(name);
			}
			L.s.decor.active = false; step("closed");
			// Le décor remonte un tracé à chaque geste, avec sa matière
			crossing.root.children[0].material = whole; step("moved");
			cut.dispose(); steps.off = read();
			emit(steps);
		');

		$cut = ['coupé', 'coupé', 'coupé', 'entier'];
		$this->assertEquals($cut, $result['shown'], 'le chemin et le marquage qui le suit se coupent, le rocher garde sa matière');
		$this->assertEquals([$cut, $cut], [$result['open'], $result['other']], 'l\'éditeur du décor ouvert, ou un autre élément choisi, le chemin reste coupé');
		$this->assertEquals(array_fill(0, 3, array_fill(0, 4, 'entier')), [$result['selected'], $result['armed'], $result['traced']], 'choisi, pris en main ou en cours de tracé, il est entier, jusque sur le fond');
		$this->assertEquals($cut, $result['closed'], 'la pose finie, la coupe revient');
		$this->assertEquals($cut, $result['moved'], 'et reprend un chemin que le décor vient de remonter');
		$this->assertEquals(array_fill(0, 4, 'entier'), $result['off'], 'la coupe retirée, le plan retrouve ses matières');

	}

	/**
	 * La grille de pose passait d'un lieu à l'autre par-dessus le fond.
	 */
	public function testTheGridOfTheEditorStopsWithTheGround(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]), { decor } = L.s, names = ["grid", "limit", "fine"], lines = Object.fromEntries(names.map(name => [name, new THREE.LineBasicMaterial({ transparent: true, opacity: .5 })]));
			run(cut.build());
			// La grille se trace à la première ouverture de l\'éditeur, bien après le paysage
			Object.assign(decor, { lines, grid: null, limit: null, fine: new THREE.LineSegments(new THREE.BufferGeometry(), lines.fine) });
			cut.dress();
			const early = decor.fine.material !== lines.fine;
			for(const name of ["grid", "limit"]) decor[name] = new THREE.LineSegments(new THREE.BufferGeometry(), lines[name]);
			// Son opacité suit le zoom
			lines.grid.opacity = .2;
			cut.dress();
			const drawn = names.map(name => {
				const { material } = decor[name], shader = { uniforms: {}, vertexShader: THREE.ShaderLib.basic.vertexShader, fragmentShader: THREE.ShaderLib.basic.fragmentShader };
				material.onBeforeCompile(shader, null);
				return [shader.uniforms.rMap === cut.uniforms.rMap, shader.vertexShader.includes("rGround = "), /rEdge = rAt\(rGround\)[^;]*;\s*if\(rEdge < 0\.\) discard;/.test(shader.fragmentShader), shader.fragmentShader.includes("rCrumbs[i].z) discard"), material.opacity];
			});
			L.removed = true; cut.dispose();
			emit({ early, drawn, off: names.map(name => decor[name].material === lines[name]) });
		');

		$this->assertTrue($result['early'], 'la grille fine se coupe sans attendre l\'autre');
		$this->assertEquals([[TRUE, TRUE, TRUE, FALSE, 0.2], [TRUE, TRUE, TRUE, FALSE, 0.5], [TRUE, TRUE, TRUE, FALSE, 0.5]], $result['drawn'], 'la grille, son contour et la grille fine s\'arrêtent au bord de la terre, sans trou, à l\'opacité de l\'éditeur');
		$this->assertEquals([TRUE, TRUE, TRUE], $result['off'], 'le paysage éteint, elles vont partout où l\'on pose');

	}

	public function testALakeStaysOnTheGroundOfItsPlace(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]);
			L.s.break = cut;
			run(L.split());
			const [p, q] = ends(L), middle = G.lerp(p, q, .5);
			// Un étang de trente mètres de rayon à cheval sur le fond, lu une fois par chacun des deux lieux
			const round = Array.from({ length: 32 }, (_, k) => ({ x: middle.x + 30 * Math.cos(k * Math.PI / 16), n: middle.n + 30 * Math.sin(k * Math.PI / 16) }));
			const area = ring => Math.abs(ring.reduce((sum, a, i) => { const b = ring[(i + 1) % ring.length]; return sum + a.x * b.n - b.x * a.n; }, 0)) / 2;
			L.break = cut;
			const halves = [0, 1].map(island => L.folded({ points: round, island }));
			// De combien une rive entre dans la terre d\'en face
			const over = halves.map((ring, k) => Math.max(0, ...ring.filter(({ x, n }) => cut.place(x, n) !== k).map(({ x, n }) => cut.at(x, n))));
			const apart = round.map(({ x, n }) => ({ x: x - 60, n })), alone = cut.shored(apart, cut.place(middle.x - 60, middle.n));
			emit({ over, areas: halves.map(ring => Math.round(area(ring))), whole: Math.round(area(round)), alone: alone.length });
		');

		$this->assertEquals([0, 0], $result['over'], 'la rive d\'un lieu ne passe pas sur la terre de l\'autre');
		$this->assertTrue(min($result['areas']) > 600 and abs(array_sum($result['areas']) - $result['whole']) < 150, 'les deux parts font l\'étang entier : '.json_encode($result['areas']).' sur '.$result['whole']);
		$this->assertEquals(32, $result['alone'], 'un étang d\'un seul lieu garde ses points');

	}

	public function testTheDistanceIsTheOneOnTheGround(): void {

		$result = $this->run('
			const read = gap => { const { cut } = scene([plot(0, 0), plot(100 + gap, 0)]); run(cut.build()); return cut.tags.map(tag => written(tag)); };
			emit({ texts: [4, 12, 264, 994, 995, 1000, 1049, 1051, 4706, 12340].map(meters => plain(MapSceneBreak.written(meters, { distance: "{value} m", distanceFar: "{value} km" }))), scenes: [read(320), read(2500)] });
		');

		$this->assertEquals(['10 m', '10 m', '260 m', '990 m', '1 km', '1 km', '1 km', '1,1 km', '4,7 km', '12,3 km'], $result['texts'], 'en mètres à la dizaine, puis en kilomètres à une décimale');
		$this->assertEquals([['320 m'], ['2,5 km']], $result['scenes'], 'c\'est l\'écart des parcelles sur le terrain, et non les 120 m où l\'affichage les range');

	}

	public function testTheDistanceLeavesNamesAndPanelsReadable(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]);
			run(cut.build());

			const [p, q] = ends(L), middle = G.lerp(p, q, .5), camera = new THREE.OrthographicCamera(-45, 45, 100, -100, 1, 2000), canvas = { clientWidth: 360, clientHeight: 800 };
			camera.position.set(middle.x + 300, 300, -middle.n + 300); camera.lookAt(middle.x, 0, -middle.n); camera.updateMatrixWorld(true);

			// La boite de l\'étiquette à l\'écran, de la taille qu\'elle a dans la page
			const box = () => {
				const [{ label }] = cut.tags, at = label.position.clone().project(camera), w = 78, h = 30, x = (at.x + 1) / 2 * 360 - w * label.center.x, y = (1 - at.y) / 2 * 800 - h * label.center.y;
				return label.visible ? [x, y, x + w, y + h] : null;
			};
			const settle = () => { for(let i = 0; i < 120; i++) cut.frame(camera, canvas); return box(); };
			const inside = ([x0, y0, x1, y1]) => x0 >= 0 && y0 >= 0 && x1 <= 360 && y1 <= 800, apart = (a, b) => a[2] < b[0] || a[0] > b[2] || a[3] < b[1] || a[1] > b[3];
			const strokes = () => { const m = new THREE.Matrix4(); cut.marks[0].getMatrixAt(0, m); return m.elements[0] !== 0 || m.elements[1] !== 0 || m.elements[2] !== 0; };

			const free = settle();
			// Un panneau, puis un nom de jardin, posés là où l\'étiquette se tient
			L.s.covers = [free]; const panel = settle(), covered = L.s.covers[0];
			L.s.covers = [];
			const seen = [(free[0] + free[2]) / 2, (free[1] + free[3]) / 2], ground = new THREE.Vector3(seen[0] / 180 - 1, 1 - seen[1] / 400, 0).unproject(camera);
			L.s.plotLabels = [{ visible: true, element: { style: { visibility: "" } }, userData: { size: [80, 30] }, position: ground, center: new THREE.Vector2(.5, .5) }];
			const name = settle(), label = [seen[0] - 40, seen[1] - 15, seen[0] + 40, seen[1] + 15];
			L.s.plotLabels = [];
			// Plus une place à l\'écran
			L.s.covers = [[0, 0, 360, 800]]; const full = settle(), bare = strokes();
			L.s.covers = []; const back = settle(), drawn = strokes();
			L.s.photo = true; cut.frame(camera, canvas); const photo = cut.marks.map(mesh => mesh.visible);
			emit({ free: inside(free), panel: [panel !== null && inside(panel), panel !== null && apart(panel, covered)], name: name !== null && apart(name, label), full, bare, back: back !== null, drawn, photo, calls: cut.marks.length });
		');

		$this->assertTrue($result['free'], 'l\'étiquette tient dans un écran de 360 pixels');
		$this->assertEquals([TRUE, TRUE], $result['panel'], 'elle glisse le long de la coupe quand un panneau prend sa place');
		$this->assertTrue($result['name'], 'comme devant le nom d\'un jardin');
		$this->assertEquals([NULL, FALSE], [$result['full'], $result['bare']], 'sans place, ni l\'étiquette ni son trait ne se montrent');
		$this->assertEquals([TRUE, TRUE], [$result['back'], $result['drawn']], 'et ils reviennent avec la place');
		$this->assertEquals([FALSE, FALSE], $result['photo'], 'le mode photo, qui retire les étiquettes, retire le trait');
		$this->assertEquals(2, $result['calls'], 'les traits et les points de toutes les distances sont deux appels de dessin');

	}

	/**
	 * Le trait allait d'une parcelle à l'autre et finissait sur leurs planches, et l'étiquette pouvait les couvrir. Tout ce qui sépare deux lieux
	 * se tient entre eux : le trait sur le fond, d'un bord à l'autre, et l'étiquette hors des parcelles, de leurs planches, des serres et de ce que
	 * la personne a posé.
	 */
	public function testTheDistanceNeverCoversAPlotNorWhatIsPlaced(): void {

		$result = $this->run('
			const canvas = { clientWidth: 1080, clientHeight: 720 };
			const ring = (x, n, w, d) => [[0, 0], [w, 0], [w, d], [0, d]].map(([i, j]) => ({ x: x + i, n: n + j }));
			const read = (plots, props = {}) => {
				const { L, cut } = scene(plots, props), camera = new THREE.OrthographicCamera(-150, 150, 100, -100, 1, 3000), m = new THREE.Matrix4(), v = new THREE.Vector3();
				run(cut.build());
				const [{ label }] = cut.tags, home = G.lerp(...ends(L), .5), counts = { views: 0, shown: 0, off: 0, short: 0, plots: 0, placed: 0 };
				// Ce que l\'étiquette ne couvre pas, en volumes : ce qu\'un regard qui passe par elle toucherait
				const wood = new THREE.MeshBasicMaterial({ side: THREE.DoubleSide }), solid = (points, high) => { const shape = new THREE.Shape(points.map(({ x, n }) => new THREE.Vector2(x, n))), mesh = new THREE.Mesh(new THREE.ExtrudeGeometry(shape, { depth: high, bevelEnabled: false }).rotateX(-Math.PI / 2), wood); mesh.updateMatrixWorld(true); return mesh; };
				const grounds = [...[...L.g.zones.values()].map(points => solid(points, .1)), ...(props.beds ?? []).map(bed => solid(L.g.corners(bed), .1)), ...(props.gardens ?? []).map(({ points, high }) => solid(points, high))];
				const placed = (props.elements ?? []).map(e => solid(MapSceneDecor.corners(MapSceneDecor.rectangle(e)), e.height)), ray = new THREE.Raycaster();
				for(const zoom of [.6, 1, 2, 4]) for(let turn = 0; turn < 16; turn++) {
					const way = turn * Math.PI / 8;
					camera.zoom = zoom; camera.updateProjectionMatrix();
					camera.position.set(home.x + 424 * Math.sin(way), 300, -home.n + 424 * Math.cos(way)); camera.lookAt(home.x, 0, -home.n); camera.updateMatrixWorld(true);
					// Une seule image après un quart de tour, où elle glisse encore, puis sa place
					for(const images of [1, 60]) {
						for(let i = 0; i < images; i++) cut.frame(camera, canvas);
						counts.views++;
						if(label.visible === false) continue;
						counts.shown++;
						const dots = [0, 1].map(i => { cut.marks[1].getMatrixAt(i, m); return { ...v.setFromMatrixPosition(m).clone(), r: m.getMaxScaleOnAxis() }; }), [a, b] = dots.map(({ x, z }) => ({ x, n: -z }));
						if(Array.from({ length: 41 }, (_, i) => G.lerp(a, b, i / 40)).some(({ x, n }) => cut.at(x, n) >= 0)) counts.off++;
						// Chaque point touche le bord du fond, à son rayon près, ou un quart du trait quand il est très petit
						const out = G.norm(G.sub(b, a));
						if([[a, -1], [b, 1]].some(([p, side], i) => { const q = G.add(p, G.mul(out, side * (dots[i].r + 2))); return cut.at(q.x, q.n) < 0; })) counts.short++;
						const at = label.position.clone().project(camera), [w, h] = [78, 30], x0 = (at.x + 1) * 540 - w * label.center.x, y0 = (1 - at.y) * 360 - h * label.center.y;
						const over = meshes => Array.from({ length: 21 * 9 }, (_, i) => [x0 + w * (i % 21) / 20, y0 + h * Math.floor(i / 21) / 8]).some(([x, y]) => { ray.setFromCamera(v.set(x / 540 - 1, 1 - y / 360, 0), camera); return ray.intersectObjects(meshes).length > 0; });
						if(over(grounds)) counts.plots++;
						if(over(placed)) counts.placed++;
					}
				}
				return counts;
			};
			const plots = [plot(0, 0), plot(400, 0)], [p, q] = ends(scene(plots).L), east = Math.sign(q.x - p.x), middle = G.lerp(p, q, .5), side = way => ({ x: middle.x + way * east * 16, n: middle.n });
			const box = (kit, at, width, depth, height) => ({ kit, p: at, angle: 0, width, depth, size: 1, height });
			emit({
				facing: read(plots),
				askew: read([plot(0, 0), plot(220, 170)]),
				hollow: read([[[0, 0], [100, 0], [100, 40], [50, 40], [50, 60], [100, 60], [100, 100], [0, 100]].map(([x, n]) => ({ x, n })), plot(400, 0)]),
				// Un hangar et des arbres au bord du fond, puis des planches et une multichapelle de six mètres cinquante qui sortent de la parcelle
				placed: read(plots, { elements: [box("cabane", side(-1), 6, 20, 7), ...[-30, -18, 18, 30].map(n => box("massif", { ...side(1), n: middle.n + n }, 7, 7, 9))] }),
				beds: read(plots, { beds: [-20, -10, 0, 10, 20].map(n => ({ origin: { x: p.x - east * 2, n: middle.n + n }, w: { x: 0, n: 1 }, u: { x: east, n: 0 }, width: 1, length: 44 })), gardens: [{ plot: { mode: "greenhouse", decorGreenhouse: "chapel-3" }, high: 6.5, points: ring(q.x - (east > 0 ? 42 : 0), middle.n - 20, 42, 40), rectangle: { origin: { x: q.x - (east > 0 ? 42 : 0), n: middle.n - 20 }, w: { x: 0, n: 1 }, u: { x: 1, n: 0 }, width: 40, length: 42 } }] })
			});
		');

		foreach(['facing' => 'deux parcelles face à face', 'askew' => 'deux parcelles en biais', 'hollow' => 'une parcelle en creux', 'placed' => 'un hangar et des arbres au bord du fond', 'beds' => 'des planches et une serre hors de leur parcelle'] as $case => $name) {
			$counts = $result[$case];
			$this->assertEquals(128, $counts['views'], $name.' : seize côtés, quatre zooms, en chemin et en place');
			$this->assertTrue($counts['shown'] >= 60, $name.' : la distance se montre : '.json_encode($counts));
			$this->assertEquals([0, 0], [$counts['off'], $counts['short']], $name.' : le trait va d\'un bord du fond à l\'autre et n\'en sort pas');
			$this->assertEquals([0, 0], [$counts['plots'], $counts['placed']], $name.' : l\'étiquette ne couvre ni une parcelle, ni une planche, ni une serre, ni un élément posé');
		}

	}

	/**
	 * L'éditeur du décor déplace un élément sous l'étiquette : elle s'en va aussitôt, sans attendre que le paysage se relise, et l'élément retiré
	 * ne la gêne plus.
	 */
	public function testTheDistanceLeavesAnElementThatMovesUnderIt(): void {

		$result = $this->run('
			const shed = { kit: "cabane", p: { x: 0, n: 600 }, angle: 0, width: 8, depth: 8, size: 1 }, { L, cut, label, camera, canvas, settle, covers } = labelled([shed]);
			const free = settle();
			L.s.decor.active = true;
			shed.p = { x: free[0], n: free[1] };
			const under = covers(shed);
			cut.frame(camera, canvas);
			const over = label.visible && covers(shed);
			const moved = settle();
			// Il se retire, puis la pose se ferme par « Annuler », qui en repose un pareil
			shed.root = null; L.s.decor.elements = [];
			const back = settle(), restored = { ...shed, root: new THREE.Group() };
			L.s.decor.elements = [restored]; L.s.decor.active = false;
			cut.frame(camera, canvas);
			emit({ under, over, moved: moved !== false && Math.hypot(moved[0] - free[0], moved[1] - free[1]) > 1, back: back.map((v, i) => Math.round(v - free[i])), cancelled: label.visible && covers(restored) });
		');

		$this->assertTrue($result['under'], 'la cabane arrive sous l\'étiquette');
		$this->assertFalse($result['over'], 'dès l\'image suivante, l\'étiquette n\'est plus sur elle');
		$this->assertTrue($result['moved'], 'elle se montre plus loin sur le fond');
		$this->assertEquals([0, 0], $result['back'], 'et revient à sa place quand la cabane s\'en va');
		$this->assertFalse($result['cancelled'], 'la pose annulée repose la cabane, et l\'étiquette s\'en écarte encore');

	}

	/**
	 * Un élément se tourne sans que son milieu bouge : c'est un de ses bouts qui vient sous l'étiquette.
	 */
	public function testTheDistanceLeavesAnElementThatTurnsUnderIt(): void {

		$result = $this->run('
			const barn = { kit: "cabane", p: { x: 0, n: 600 }, angle: 0, width: 50, depth: 4, size: 1 }, { cut, label, camera, canvas, settle, covers } = labelled([barn]);
			const free = settle();
			// Couché en travers du fond, à dix-huit mètres de l\'étiquette
			barn.p = { x: free[0], n: free[1] + 18 };
			const beside = settle(), clear = covers(barn);
			barn.angle = Math.PI / 2;
			const under = covers(barn);
			cut.frame(camera, canvas);
			const over = label.visible && covers(barn), turned = settle();
			emit({ beside: beside.map((v, i) => Math.round(v - free[i])), clear, under, over, turned: [turned !== false, covers(barn)] });
		');

		$this->assertEquals([[0, 0], FALSE], [$result['beside'], $result['clear']], 'un hangar posé plus loin sur le fond ne gêne pas l\'étiquette');
		$this->assertTrue($result['under'], 'tourné d\'un quart de tour, il passe dessous');
		$this->assertFalse($result['over'], 'dès l\'image suivante, elle n\'est plus sur lui');
		$this->assertEquals([TRUE, FALSE], $result['turned'], 'et elle se montre à une autre place, hors de lui');

	}

	/**
	 * Un calque du décor éteint ses éléments sans les retirer du plan : l'étiquette n'a pas à s'écarter de ce qui ne se voit plus.
	 */
	public function testTheDistanceIgnoresAnElementWhoseLayerIsOff(): void {

		$result = $this->run('
			const shed = { kit: "cabane", p: { x: 0, n: 600 }, angle: 0, width: 8, depth: 8, size: 1 }, { cut, label, camera, canvas, settle, covers } = labelled([shed]);
			const free = settle(), shift = at => at && at.map((v, i) => Math.round(v - free[i]));
			shed.p = { x: free[0], n: free[1] };
			shed.root.visible = false;
			const off = shift(settle()), under = covers(shed);
			shed.root.visible = true;
			cut.frame(camera, canvas);
			const over = label.visible && covers(shed), lit = settle();
			shed.root.visible = false;
			emit({ off, under, over, moved: lit !== false && Math.hypot(...shift(lit)) > 1, again: shift(settle()) });
		');

		$this->assertEquals([[0, 0], TRUE], [$result['off'], $result['under']], 'le calque éteint, l\'étiquette garde sa place, là où se tient la cabane');
		$this->assertEquals([FALSE, TRUE], [$result['over'], $result['moved']], 'rallumé, elle s\'en écarte dès l\'image suivante');
		$this->assertEquals([0, 0], $result['again'], 'et y revient quand il s\'éteint');

	}

	/**
	 * Un chemin tracé d'un lieu à l'autre se coupe au bord du fond : ce qui ne s'y voit pas ne prend pas la place de l'étiquette. Choisi dans
	 * l'éditeur, il se montre en entier.
	 */
	public function testTheDistanceIgnoresTheHiddenPartOfATrace(): void {

		$result = $this->run('
			const free = labelled([]).settle(), [p, q] = ends(scene([plot(0, 0), plot(400, 0)]).L), long = q.x - p.x, trace = [{ x: 0, n: 0 }, { x: long, n: 0 }];
			// Le chemin passe quatre mètres au nord du trait, sous l\'étiquette
			const path = { kit: "chemin", p: { x: p.x, n: free[1] + 4 }, angle: 0, thick: 3, wide: 3, trace, path: trace }, { L, cut, label, camera, canvas, settle, covers } = labelled([path]);
			const under = () => label.visible && covers({ p: { x: p.x + long / 2, n: path.p.n }, angle: 0, width: Math.abs(long), depth: 3 }), shift = at => at && at.map((v, i) => Math.round(v - free[i]));
			const hidden = [shift(settle()), under()];
			Object.assign(L.s.decor, { active: true, selected: path });
			cut.frame(camera, canvas);
			const over = under(), chosen = [settle() !== false, under()];
			Object.assign(L.s.decor, { active: false, selected: null });
			emit({ crossing: cut.crossing.length, hidden, over, chosen, again: [shift(settle()), under()] });
		');

		$this->assertEquals(1, $result['crossing'], 'le chemin passe d\'un lieu à l\'autre et se coupe au bord du fond');
		$this->assertEquals([[0, 0], TRUE], $result['hidden'], 'l\'étiquette garde sa place, là où il passerait');
		$this->assertEquals([FALSE, [TRUE, FALSE]], [$result['over'], $result['chosen']], 'choisi, il se voit sur le fond, et elle se montre à une autre place');
		$this->assertEquals([[0, 0], TRUE], $result['again'], 'puis elle revient');

	}

	/**
	 * Une étiquette tient dans la page la place que son texte demande, plus petite sur un téléphone. Quatre places s'offrent à elle contre son
	 * trait, et il lui en suffit une.
	 */
	public function testTheDistanceFitsInAnyPlaceOfItsSizeAlongItsLine(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]);
			run(cut.build());

			const [p, q] = ends(L), middle = G.lerp(p, q, .5), camera = new THREE.OrthographicCamera(-90, 90, 60, -60, 1, 2000), canvas = { clientWidth: 1080, clientHeight: 720 }, [{ label }] = cut.tags;
			// Le trait se couche à l\'écran quand la vue vient du sud, et monte quand elle vient de l\'est
			const look = way => { camera.position.set(middle.x + 300 * way.x, 300, -middle.n + 300 * way.z); camera.lookAt(middle.x, 0, -middle.n); camera.updateMatrixWorld(true); };
			const settle = covers => { L.s.covers = covers; for(let i = 0; i < 120; i++) cut.frame(camera, canvas); };
			const anchor = () => { const at = label.position.clone().project(camera); return [(at.x + 1) / 2 * canvas.clientWidth, (1 - at.y) / 2 * canvas.clientHeight]; };
			const size = () => [label.element.offsetWidth, label.element.offsetHeight], box = () => { const [x, y] = anchor(), [w, h] = size(); return [x - w * label.center.x, y - h * label.center.y, x + w * (1 - label.center.x), y + h * (1 - label.center.y)]; };
			// Tout le canevas couvert, sauf la bande de six pixels où passe le trait et une place de `room` pixels de plus que l\'étiquette, d\'un côté
			const slot = ([x, y], side, flat, room) => {
				const [w, h] = size().map(length => length + room), { clientWidth: W, clientHeight: H } = canvas;
				const [x0, y0] = { above: [x - w / 2, y - 3 - h], below: [x - w / 2, y + 3], right: [x + 3, y - h / 2], left: [x - 3 - w, y - h / 2] }[side], [x1, y1] = [x0 + w, y0 + h], lane = flat ? [0, y - 3, W, y + 3] : [x - 3, 0, x + 3, H];
				// Les rectangles que laissent entre elles la bande et la place, sur la grille de leurs bords
				const xs = [0, x0, x1, lane[0], lane[2], W].sort((a, b) => a - b), ys = [0, y0, y1, lane[1], lane[3], H].sort((a, b) => a - b), holds = ([a, b, c, d], u, v) => u > a && u < c && v > b && v < d;
				return { place: [x0, y0, x1, y1], covers: xs.slice(1).flatMap((u, i) => ys.slice(1).map((v, j) => [xs[i], ys[j], u, v])).filter(([a, b, c, d]) => c > a && d > b && holds([x0, y0, x1, y1], (a + c) / 2, (b + d) / 2) === false && holds(lane, (a + c) / 2, (b + d) / 2) === false) };
			};
			const within = (a, b) => a[0] >= b[0] && a[1] >= b[1] && a[2] <= b[2] && a[3] <= b[3];

			const rows = {};
			for(const [name, way] of [["flat", { x: 0, z: 1 }], ["steep", { x: 1, z: 0 }]]) {
				look(way); settle([]);
				const at = anchor(), [x0, y0, x1, y1] = box();
				rows[name] = { free: [Math.sign(Math.round(x0 + x1 - 2 * at[0])), Math.sign(Math.round(y0 + y1 - 2 * at[1]))] };
				// La place qu\'elle prend d\'abord, couverte : elle passe de l\'autre côté du même trait
				settle([box()]);
				rows[name].turned = [0, 1].map(axis => Math.sign(Math.round(box()[axis] + box()[axis + 2] - 2 * anchor()[axis])));
				rows[name].moved = Math.round(Math.hypot(anchor()[0] - at[0], anchor()[1] - at[1]));
				for(const side of ["above", "below", "right", "left"]) {
					const wide = slot(at, side, name === "flat", 26), tight = slot(at, side, name === "flat", 2);
					settle(tight.covers); const none = label.visible === false;
					settle(wide.covers); rows[name][side] = [none, label.visible, label.visible && within(box(), wide.place)];
				}
			}

			// La page passe sur un écran plus étroit, où le texte est plus petit, et l\'étiquette n\'y était pas affichée
			look({ x: 0, z: 1 }); settle([]);
			label.element.text = [48, 24];
			const small = () => slot(anchor(), "above", true, 26), before = small();
			settle(before.covers); const kept = label.visible;
			label.element.style.display = "none";
			canvas.clientWidth = 720; Object.assign(camera, { left: -60, right: 60 }); camera.updateProjectionMatrix();
			settle([]); settle(small().covers);
			emit({ ...rows, resized: [kept, label.visible] });
		');

		$this->assertEquals([[0, -1], [1, 0]], [$result['flat']['free'], $result['steep']['free']], 'sans rien autour, l\'étiquette se tient au-dessus d\'un trait couché, et à droite d\'un trait qui monte');
		$this->assertEquals([[0, 1], [-1, 0]], [$result['flat']['turned'], $result['steep']['turned']], 'cette place prise, elle passe de l\'autre côté, sans couvrir le trait');
		$this->assertEquals([0, 0], [$result['flat']['moved'], $result['steep']['moved']], 'et le trait ne bouge pas');

		foreach(['flat' => 'un trait couché', 'steep' => 'un trait qui monte'] as $line => $name) {
			foreach(['above' => 'au-dessus', 'below' => 'au-dessous', 'right' => 'à droite', 'left' => 'à gauche'] as $side => $where) {
				$this->assertEquals([TRUE, TRUE, TRUE], $result[$line][$side], $name.' : la seule place libre est '.$where.', et l\'étiquette la prend quand elle y tient');
			}
		}

		$this->assertEquals([FALSE, TRUE], $result['resized'], 'sa taille se relit quand la largeur de l\'écran change');

	}

	/**
	 * Deux parcelles en biais ne se regardent que par un coin, et la coupe qui les sépare s'éloigne de l'une et de l'autre.
	 */
	public function testTheDistanceGoesAsFarAsTheGroundOfItsPlaces(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(220, 170)]);
			run(cut.build());

			// La vue tournée pour que la coupe passe de gauche à droite et que chaque trait monte
			const [{ label }] = cut.tags, [a, b] = outlines(L), corner = [a[2], b[0]], home = G.lerp(...corner, .5), camera = new THREE.OrthographicCamera(-360, 360, 240, -240, 1, 2000), canvas = { clientWidth: 1080, clientHeight: 720 };
			camera.position.set(home.x - 300, 300, -home.n + 300); camera.lookAt(home.x, 0, -home.n); camera.updateMatrixWorld(true);
			const screen = ({ x, n }) => { const at = new THREE.Vector3(x, 1, -n).project(camera); return (at.x + 1) / 2 * 1080; };
			const settle = covers => { L.s.covers = covers; for(let i = 0; i < 120; i++) cut.frame(camera, canvas); };
			// Où passe à l\'écran le trait le plus à droite parmi ceux d\'une coupe à moins de `far` mètres des parcelles
			const lines = outlines(L).map(outline => [[...outline, outline[0]]]), front = [...cut.fronts.values()][0].map(p => { const [m, k] = lines.map(line => MapSceneLandscape.nearest(line, p)); return { x: screen(p), d: Math.min(m.L, k.L) }; });
			const at = far => Math.max(...front.filter(({ d }) => d < far).map(({ x }) => x));
			settle([]); const free = label.visible;
			settle([[0, 0, at(150), 720]]); const far = label.visible, x = far ? screen({ x: label.position.x, n: -label.position.z }) : 0, land = far && cut.at(label.position.x, -label.position.z) < 0;
			settle([[0, 0, at(200), 720]]);
			emit({ free, far, beyond: x > at(150), wide: at(200) < 1080 - 78, land, none: label.visible });
		');

		$this->assertEquals([TRUE, TRUE], [$result['free'], $result['wide']], 'le scénario montre une distance, et la vue va plus loin que la terre des deux lieux');
		$this->assertEquals([TRUE, TRUE, TRUE], [$result['far'], $result['beyond'], $result['land']], 'tout étant pris jusqu\'à cent cinquante mètres des parcelles, elle se tient plus loin sur le fond');
		$this->assertFalse($result['none'], 'et pas au-delà de la terre des deux lieux');

	}

	/**
	 * Les outils de l'élément choisi se posent sous lui, donc parfois là où la distance s'écrit.
	 */
	public function testTheDistanceLeavesTheToolsOfTheEditorReadable(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]), [p, q] = ends(L), middle = G.lerp(p, q, .5), camera = new THREE.OrthographicCamera(-90, 90, 60, -60, 1, 2000);
			run(cut.build());
			camera.position.set(middle.x, 300, -middle.n + 300); camera.lookAt(middle.x, 0, -middle.n); camera.updateMatrixWorld(true);

			// Le canevas dans la page, et la rangée d\'outils telle que l\'éditeur la place
			const rect = (left, top, width, height) => ({ left, top, width, height, right: left + width, bottom: top + height }), canvas = { clientWidth: 1080, clientHeight: 720, getBoundingClientRect: () => rect(40, 100, 1080, 720) };
			globalThis.getComputedStyle = () => ({ left: "15px", getPropertyValue: () => "36px" });
			const tools = { style: {}, offsetWidth: 240, offsetHeight: 60, qsa() {}, classList: { add() {}, remove() {} } };
			const editor = Object.assign(Object.create(MapSceneDecor.prototype), L.s.decor, {
				THREE, camera, canvas, tools, active: true, tracing: null, selected: null, boards: [], labelsOf: () => [], sheet: { getBoundingClientRect: () => rect(40, 760, 1080, 60) },
				container: { getBoundingClientRect: () => rect(30, 90, 1100, 740), qs: () => ({ getBoundingClientRect: () => rect(40, 100, 1080, 40) }) }
			});
			L.s.decor = editor;

			const [{ label }] = cut.tags, settle = () => { for(let i = 0; i < 120; i++) cut.frame(camera, canvas); };
			const box = () => { const at = label.position.clone().project(camera), x = (at.x + 1) * 540 - 78 * label.center.x, y = (1 - at.y) * 360 - 30 * label.center.y; return [x, y, x + 78, y + 30]; };
			const apart = (a, b) => a[2] < b[0] || a[0] > b[2] || a[3] < b[1] || a[1] > b[3];
			// La place des outils à l\'écran, d\'après ce que la page écrit
			const row = () => { const [x, y] = tools.style.transform.match(/-?\d+/g).map(Number), left = x + 30 + 15 - 40, top = y + 90 + 15 - 100; return [left, top, left + 240, top + 60]; };

			settle();
			const free = box(), spot = label.position.clone();
			// Un objet posé juste au nord de l\'étiquette, dont les outils tombent sur elle
			editor.selected = { p: { x: spot.x, n: -spot.z + 22 }, angle: 0, width: 6, depth: 6, size: 1, height: 3, id: null, kit: "rocher", def: {}, root: { position: { y: 0 } } };
			editor.placeTools();
			const over = apart(free, row()) === false;
			settle();
			const chosen = [label.visible === false || apart(box(), row()), label.visible];
			editor.selected = null; editor.placeTools(); settle();
			emit({ over, chosen, back: label.visible && Math.hypot(box()[0] - free[0], box()[1] - free[1]) < 1 });
		');

		$this->assertTrue($result['over'], 'les outils tombent sur la place de l\'étiquette');
		$this->assertEquals([TRUE, TRUE], $result['chosen'], 'elle se tient alors ailleurs, hors d\'eux');
		$this->assertTrue($result['back'], 'et revient quand l\'objet n\'est plus choisi');

	}

	/**
	 * L'étiquette tient au milieu du fond et son trait le passe. Un point de l'une ou de l'autre est sur l'enseigne quand le regard qui y passe
	 * la touche.
	 */
	public function testTheDistanceCrossesNeitherTheSignNorABoard(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]);
			run(cut.build());

			const [p, q] = ends(L), middle = G.lerp(p, q, .5), camera = new THREE.OrthographicCamera(-100, 100, 60, -60, 1, 2000), canvas = { clientWidth: 1200, clientHeight: 720 };
			const look = turn => { camera.position.set(middle.x + 424 * Math.sin(turn), 300, -middle.n + 424 * Math.cos(turn)); camera.lookAt(middle.x, 0, -middle.n); camera.updateMatrixWorld(true); };

			const screen = v => { const at = v.clone().project(camera); return [at.x, at.y]; }, ray = new THREE.Raycaster();
			const dot = i => { const m = new THREE.Matrix4(); cut.marks[1].getMatrixAt(i, m); return new THREE.Vector3().setFromMatrixPosition(m); };
			const settle = () => { for(let i = 0; i < 120; i++) cut.frame(camera, canvas); };
			// Ce que le trait puis l\'étiquette touchent parmi `meshes`
			const hits = meshes => {
				const [{ label }] = cut.tags, a = screen(dot(0)), b = screen(dot(1)), [x, y] = screen(label.position), w = 80 / 600, h = 30 / 360;
				const line = Array.from({ length: 301 }, (_, i) => [a[0] + (b[0] - a[0]) * i / 300, a[1] + (b[1] - a[1]) * i / 300]), box = Array.from({ length: 231 }, (_, i) => [x - w * label.center.x + w * (i % 21) / 20, y + h * label.center.y - h * Math.floor(i / 21) / 10]);
				return [line, box].map(points => points.filter(([x, y]) => { ray.setFromCamera(new THREE.Vector2(x, y), camera); return ray.intersectObjects(meshes).length > 0; }).length);
			};
			// Chaque bout du trait se tient sur le fond, l\'un du côté de chaque lieu
			const feet = () => [dot(0), dot(1)].map(({ x, z }) => [cut.at(x, -z) < 0, cut.place(x, -z)]);
			const backdrop = () => { const { x, z } = cut.tags[0].label.position; return cut.at(x, -z) < 0; };

			const wood = new THREE.MeshBasicMaterial({ side: THREE.DoubleSide }), part = () => new THREE.Mesh(new THREE.BoxGeometry(.1, 1, .1).translate(0, 1, 0), wood);
			const sign = (wide, at, turn) => { const outline = new THREE.Mesh(new THREE.BoxGeometry(wide, 6, .4).translate(0, 4.6, 0), wood), group = new THREE.Group().add(part(), part(), outline); group.position.set(at.x, 0, -at.n); group.rotation.y = turn; group.updateMatrixWorld(true); return { readable: () => group.visible, group, footprint: [], outline }; };
			const board = (at, turn) => { const mesh = new THREE.Mesh(new THREE.BoxGeometry(2.8, 2.35, .1).translate(0, 1.175, 0), wood); mesh.position.set(at.x, 0, -at.n); mesh.rotation.y = turn; mesh.scale.setScalar(2.5); mesh.updateMatrixWorld(true); return { board: mesh, base: at }; };
			const meshes = ({ sign, boards }) => [...(sign ? [sign.outline] : []), ...boards.map(({ board }) => board)];
			const plant = ({ sign, boards }) => { Object.assign(L.s, { sign, boards: { boards } }); settle(); };

			look(Math.PI / 4); settle();
			// Les deux bords du fond, d\'où se comptent les places : l\'écart de deux lieux à l\'écran peut changer
			const free = feet(), start = dot(0), stop = dot(1), east = Math.sign(stop.x - start.x), line = [new THREE.Vector3(p.x, 1, -p.n), new THREE.Vector3(q.x, 1, -q.n)], on = (share, back) => { const at = line[0].clone().lerp(line[1], share); return { x: at.x + back, n: -at.z - back }; };
			// Ce que le trait touche à sa place d\'origine, puis une fois ces choses plantées
			const read = props => {
				plant({ sign: null, boards: [] });
				const before = hits(meshes(props));
				plant(props);
				return { before, after: hits(meshes(props)), shown: cut.tags[0].label.visible, feet: feet(), backdrop: backdrop() };
			};
			const turn = Math.PI / 4, wall = sign(130, { x: start.x + 5 * east, n: p.n + 50 - 100 * (p.n > middle.n) }, Math.PI / 2);
			const rows = {
				sign: read({ sign: sign(16, on(.42, 1.5), turn), boards: [] }),
				board: read({ sign: null, boards: [board(on(.42, 3), turn)] }),
				label: read({ sign: null, boards: [board(on(.5, -2.5), turn)] }),
				wall: read({ sign: wall, boards: [] })
			};
			const parted = dot(0).distanceTo(start);
			wall.group.visible = false; settle();
			const ruined = [parted, dot(0).distanceTo(start)].map(Math.round);

			// Une enseigne, et des pancartes aux deux bords du fond, vues de tous les côtés
			const planted = { sign: sign(40, { x: start.x + 5 * east, n: middle.n + 30 }, 0), boards: [] }, turned = Array.from({ length: 16 }, (_, i) => i * Math.PI / 8).map(turn => {
				look(turn);
				planted.boards = Array.from({ length: 10 }, (_, i) => board({ x: (i % 2 ? stop : start).x + (i % 2 ? -3 : 3) * east, n: middle.n - 50 + i * 11 }, turn));
				plant({ sign: null, boards: [] });
				const before = hits(meshes(planted));
				plant(planted);
				return { before: before[0] + before[1] > 0, shown: cut.tags[0].label.visible, after: hits(meshes(planted)) };
			});
			emit({ free, rows, ruined, turned: { crossed: turned.filter(({ before }) => before).length, shown: turned.filter(({ shown }) => shown).length, hits: turned.filter(({ shown, after }) => shown && after[0] + after[1] > 0).length } });
		');

		$this->assertEquals([[TRUE, 0], [TRUE, 1]], $result['free'], 'sans rien devant, le trait passe le fond d\'un lieu à l\'autre');

		foreach(['sign' => 'une enseigne sur le trait', 'board' => 'une pancarte sur le trait', 'label' => 'une pancarte sous l\'étiquette', 'wall' => 'une enseigne tout le long du fond'] as $case => $name) {
			$row = $result['rows'][$case];
			$this->assertTrue(array_sum($row['before']) > 0, $name.' : elle barre la place d\'origine');
			$this->assertEquals([0, 0], $row['after'], $name.' : ni le trait ni l\'étiquette ne la croisent');
			$this->assertTrue($row['shown'] and $row['backdrop'], $name.' : l\'étiquette reste montrée, sur le fond');
			$this->assertEquals([[TRUE, 0], [TRUE, 1]], $row['feet'], $name.' : le trait passe encore le fond en entier');
		}

		$this->assertTrue($result['ruined'][0] > 5, 'devant une enseigne tout le long du fond, le trait passe ailleurs : '.$result['ruined'][0]);
		$this->assertEquals(0, $result['ruined'][1], 'démolie, elle ne gêne plus : il reprend sa place');
		$this->assertTrue($result['turned']['crossed'] > 8 and $result['turned']['shown'] > 8, 'en tournant autour, l\'enseigne et les pancartes barrent la place d\'origine, et la distance reste montrée : '.json_encode($result['turned']));
		$this->assertEquals(0, $result['turned']['hits'], 'd\'aucun côté l\'étiquette ni son trait n\'en couvrent une');

	}

	/**
	 * Trois lieux qui se touchent ont trois distances, dont les étiquettes se gênent de loin. Trois lieux à la file n'en ont que deux.
	 */
	public function testDistancesStayBetweenNeighboursAndApartFromEachOther(): void {

		$result = $this->run('
			const pairs = plots => { const { L, cut } = scene(plots); run(cut.build()); return { L, cut }; };
			const { L, cut } = pairs([plot(0, 0), plot(400, 0), plot(200, 500)]), camera = new THREE.OrthographicCamera(-100, 100, 60, -60, 1, 4000), canvas = { clientWidth: 1200, clientHeight: 720 };
			// La boite d\'une étiquette à l\'écran, de la taille qu\'elle a dans la page, ici un texte plus long et plus haut
			for(const { label } of cut.tags) label.element.text = [110, 44];
			const box = ({ label }) => { const at = label.position.clone().project(camera), w = 110, h = 44, x = (at.x + 1) * 600 - w * label.center.x, y = (1 - at.y) * 360 - h * label.center.y; return [x, y, x + w, y + h]; };
			const apart = (a, b) => a[2] < b[0] || a[0] > b[2] || a[3] < b[1] || a[1] > b[3];
			const views = [1, .5, .3, .2, .14].flatMap(zoom => Array.from({ length: 16 }, (_, turn) => ({ zoom, way: turn * Math.PI / 8 }))).map(({ zoom, way }) => {
				camera.zoom = zoom; camera.updateProjectionMatrix();
				camera.position.set(L.C.x + 566 * Math.sin(way), 400, -L.C.n + 566 * Math.cos(way)); camera.lookAt(L.C.x, 0, -L.C.n); camera.updateMatrixWorld(true);
				const settle = covers => { L.s.covers = covers; for(let i = 0; i < 90; i++) cut.frame(camera, canvas); return cut.tags.filter(({ label }) => label.visible).map(box); };
				// La première s\'écarte d\'un panneau ouvert sur elle, puis revient quand il se ferme
				settle(settle([]).slice(0, 1));
				const boxes = settle([]);
				return { shown: boxes.length, apart: boxes.every((a, i) => boxes.slice(0, i).every(b => apart(a, b))) };
			});
			const row = pairs([plot(0, 0), plot(300, 0, 10), plot(510, 0)]);
			emit({ tags: cut.tags.length, views, row: row.cut.tags.map(tag => written(tag)).sort(), places: row.cut.places.length, touching: [...row.cut.fronts.keys()].length });
		');

		$this->assertEquals(3, $result['tags'], 'le scénario porte trois distances');
		$this->assertTrue(count(array_filter($result['views'], fn(array $view) => $view['shown'] > 1)) >= 20, 'il en montre plusieurs à la fois : '.json_encode($result['views']));
		$this->assertEquals([80, 0], [count($result['views']), count(array_filter($result['views'], fn(array $view) => $view['apart'] === FALSE))], 'et aucune n\'en couvre une autre, de près comme de loin, de quelque côté qu\'on regarde');
		$this->assertEquals([3, 3], [$result['places'], $result['touching']], 'à la file, les terres des deux lieux du bout se touchent derrière celui du milieu');
		$this->assertEquals(['200 m', '200 m'], $result['row'], 'mais leur distance n\'est pas dite : un autre lieu les sépare');

	}

	/**
	 * Une étiquette choisit sa place pendant qu'une autre glisse encore vers la sienne, et la garde ensuite. Choisie contre l'endroit où l'autre
	 * passe et non contre celui où elle va, cette place finirait dessous.
	 */
	public function testADistanceLeavesRoomForTheOneStillOnItsWay(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0, 40), plot(300, 0, 40), plot(150, 300, 40)]), camera = new THREE.OrthographicCamera(-100, 100, 60, -60, 1, 4000), canvas = { clientWidth: 1200, clientHeight: 720 };
			run(cut.build());
			const box = ({ label, size: [w, h] }) => { const at = label.position.clone().project(camera), x = (at.x + 1) * 600 - w * label.center.x, y = (1 - at.y) * 360 - h * label.center.y; return [x, y, x + w, y + h]; };
			const covers = (a, b) => a[2] >= b[0] && a[0] <= b[2] && a[3] >= b[1] && a[1] <= b[3], tags = cut.tags;
			const settle = (covers, images = 90) => { L.s.covers = covers; for(let i = 0; i < images; i++) cut.frame(camera, canvas); return cut.tags.map(tag => tag.label.visible && box(tag)); };
			const views = [.19, .195, .2].map(zoom => {
				camera.zoom = zoom; camera.updateProjectionMatrix();
				camera.position.set(L.C.x + 566 * Math.sin(5 * Math.PI / 8), 400, -L.C.n + 566 * Math.cos(5 * Math.PI / 8)); camera.lookAt(L.C.x, 0, -L.C.n); camera.updateMatrixWorld(true);
				// Un panneau couvre la moitié gauche de la vue, puis se ferme : une image plus tard, la première étiquette est encore en chemin
				const panel = [[0, 0, 600, 720]];
				settle([]); settle(panel);
				const [away] = settle([], 1), [first, second] = settle([]);
				// Les mêmes gestes sans la première : la seconde se tiendrait là où celle-ci arrive
				cut.tags = tags.slice(1, 2);
				settle([]); settle(panel);
				const [alone] = settle([]);
				cut.tags = tags;
				return { shown: [away, first, second, alone].every(at => at !== false), way: Math.hypot(first[0] - away[0], first[1] - away[1]), alone: covers(alone, first), together: covers(second, first) };
			});
			emit({ views });
		');

		$this->assertEquals(3, count($result['views']), 'trois vues, d\'un peu plus loin à un peu plus près');

		foreach($result['views'] as $view) {
			$this->assertTrue($view['shown'] and $view['way'] > 20, 'la première étiquette glisse encore quand la seconde choisit sa place : '.json_encode($view));
			$this->assertTrue($view['alone'], 'seule, la seconde se tiendrait là où la première arrive');
			$this->assertFalse($view['together'], 'elle s\'en écarte');
		}

	}

	/**
	 * Un chemin tracé qui passe le fond et finit quelques mètres plus loin y laisserait un morceau isolé.
	 */
	public function testTheTipOfATraceDoesNotShowAcrossTheBackdrop(): void {

		$result = $this->run('
			const plots = [plot(0, 0), plot(400, 0)], bare = scene(plots), [p, q] = ends(bare.L);
			run(bare.cut.build());
			// Où finit la terre d\'en face, en mètres depuis la première parcelle
			const long = G.length(G.sub(q, p)), at = meters => G.lerp(p, q, meters / long), shore = Array.from({ length: Math.floor(long) }, (_, i) => i).filter(i => { const { x, n } = at(i); return bare.cut.at(x, n) < MapSceneBreak.EDGE; }).at(-1);
			const read = beyond => {
				const trace = [p, at(shore + beyond)].map(q => G.sub(q, p)), { cut } = scene(plots, { elements: [{ kit: "chemin", p, angle: 0, thick: 2, wide: 2, trace, path: trace }] });
				run(cut.build());
				cut.lay();
				const holes = cut.uniforms.rCrumbs.value.filter(({ z }) => z > 0), hidden = meters => { const { x, n } = at(meters); return holes.some(hole => Math.hypot(hole.x - x, hole.y - n) < hole.z); };
				return [holes.length, Array.from({ length: beyond }, (_, i) => shore + 1 + i).filter(hidden).length, hidden(2)];
			};
			emit({ tip: read(5), end: read(20) });
		');

		$this->assertEquals([1, 5, FALSE], $result['tip'], 'un bout de cinq mètres sur l\'autre lieu ne se montre pas, et le départ du chemin reste');
		$this->assertEquals([0, 0, FALSE], $result['end'], 'vingt mètres de chemin se montrent');

	}

	/**
	 * La vue d'ensemble se cadre sur le tour du paysage, qui passait à 210 m des parcelles : la coupe contourne aussi ce qui est posé près
	 * d'elles, et la terre sortait du cadre. Le tour d'un seul lieu s'arrête plus près que la coupe.
	 */
	public function testTheOverviewHoldsTheWholeGroundOfEachPlace(): void {

		$result = $this->run('
			// Dans chaque direction du plan, ce qui reste de fond entre la terre dessinée et le tour, en mètres : le moins et le plus
			const read = (posed, plots = [plot(0, 0), plot(400, 0)]) => {
				const { L, cut } = scene(plots, posed), rims = MapScene.prototype.landscapeRims.call({ ...L.s, geometry: L.g });
				if(cut === null) return Math.round(rims.reduce((least, p) => Math.min(least, MapSceneLandscape.nearest([[...outlines(L)[0], outlines(L)[0][0]]], p).L), Infinity));
				run(cut.build());
				const N = MapSceneBreak.SIZE, land = Array.from(cut.values, (value, c) => value > 0 ? { x: cut.C.x - cut.H + (c % N) * cut.step, n: cut.C.n + cut.H - Math.floor(c / N) * cut.step } : null).filter(p => p !== null);
				const left = Array.from({ length: 72 }, (_, i) => i * Math.PI / 36).map(turn => { const far = points => points.reduce((most, { x, n }) => Math.max(most, x * Math.cos(turn) + n * Math.sin(turn)), -Infinity); return far(rims) - far(land); });
				return [Math.min(...left), Math.max(...left)];
			};
			// Jusqu\'où va le tour vers le nord, et de combien il s\'écarte au plus de sa distance au premier lieu
			const north = posed => { const { L } = scene([plot(0, 0), plot(400, 0)], posed); return Math.round(Math.max(...MapScene.prototype.landscapeRims.call({ ...L.s, geometry: L.g }).map(({ n }) => n))); };
			const strayed = (elements, plots) => { const reach = MapScene.LANDSCAPE_BACKDROP, [place] = MapSceneBreak.places(scene(plots, { elements }).L.g.land, elements).places; return Math.max(...MapSceneBreak.rims([place], reach).map(({ x, n }) => Math.abs(reach - MapSceneBreak.away(x, n, place)))); };
			const posed = (x, n, kit = {}) => ({ kit: "arbre", p: { x, n }, angle: 0, size: 1, width: 5, depth: 5, ...kit }), rows = (count, at) => Array.from({ length: count }, (_, i) => at(i));
			// Le nom de la structure, en travers à 57 m au nord du premier lieu
			const name = { home: { footprint: [[0, 147], [100, 147], [100, 157], [0, 157]].map(([x, n]) => ({ x, n })) } };

			emit({
				bare: read({}), tree: read({ elements: [posed(50, 155)] }), hangar: read({ elements: [posed(-50, 50, { building: 1, width: 12, depth: 12 })] }),
				// Le second tient au lieu par le premier
				chain: read({ elements: [posed(50, -50), posed(50, -95)] }), sign: read({ sign: name }),
				// Vingt-cinq arbres de front au milieu d\'un côté de quatre cents mètres, chacun avançant un peu la terre des autres, et un arbre à chaque bout
				row: read({ elements: [posed(0, 451), posed(400, 451), ...rows(25, i => posed(140 + 5 * i, 450))] }, [plot(0, 0, 400), plot(900, 0)]),
				one: read({ elements: [posed(50, 155)], sign: name }, [plot(0, 0)]), around: MapScene.LANDSCAPE_AROUND,
				north: [{}, { building: 1 }, { model: 1 }].map(kit => north({ elements: [posed(50, 155, kit)] })),
				// Le nom tient au lieu par un arbre, à 90 m des parcelles
				named: north({ elements: [posed(50, 155)], sign: { home: { footprint: [[20, 190], [80, 190], [80, 200], [20, 200]].map(([x, n]) => ({ x, n })) } } }),
				strayed: strayed([posed(10, 450), posed(10, 500), posed(10, 550)], [plot(0, 0, 400), plot(900, 0)])
			});
		');

		// La terre s'arrête à 200 m, et son bord ondule de 6,2 : il reste 3,8 m de fond avant le tour, à 210
		foreach(['bare' => 'des parcelles', 'tree' => 'd\'un arbre', 'hangar' => 'd\'un bâtiment', 'chain' => 'de deux arbres de proche en proche', 'sign' => 'de l\'enseigne', 'row' => 'd\'un rang d\'arbres'] as $case => $around) {
			[$least, $most] = $result[$case];
			$this->assertTrue($least > 3.8 and $most < 20, 'la terre autour '.$around.' tient dans le tour, et le tour la suit de près : '.json_encode($result[$case]));
		}

		$this->assertEquals($result['around'], $result['one'], 'un seul lieu garde le sien, quoi qu\'on y pose');
		$this->assertEquals([155 + 4 + 210, 155 + 8 + 210, 155 + 8 + 210], $result['north'], 'un bâtiment ou un modèle importé écarte le tour du double d\'un arbre');
		$this->assertTrue(abs($result['named'] - (200 + 5 + 210)) < 2, 'le nom que seul un arbre rattache au lieu écarte le tour aussi : '.$result['named']);
		$this->assertTrue($result['strayed'] < 5, 'au pied d\'un rang d\'arbres, le tour reste à 210 m du lieu : à '.round($result['strayed'], 1).' m près');

	}

	public function testInsectsAndBirdsStayInTheirPlace(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]), barred = {};
			for(const name of ["insects", "fauna"]) L.s[name] = { bar: value => { barred[name] = value; } };
			run(cut.build());
			cut.lay();
			const [p, q] = ends(L), middle = G.lerp(p, q, .5), laid = cut.uniforms.rMap.value !== null, left = new Set(cut.tags.map(({ label }) => label.element)), labels = left.size;
			const rules = Object.values(barred).map(bar => [bar(p), bar(middle), bar(q), bar(q, p), bar(p, p)]);
			for(const element of left) element.remove = () => left.delete(element);
			cut.dispose();
			emit({ rules, laid, labels: [labels, left.size], off: [barred.insects, barred.fauna, cut.uniforms.rMap.value].map(value => value === null) });
		');

		$this->assertEquals(array_fill(0, 2, [FALSE, TRUE, FALSE, TRUE, FALSE]), $result['rules'], 'chaque lieu leur est ouvert, le fond fermé, et l\'autre lieu aussi à qui se voit dans le premier');
		$this->assertTrue($result['laid'], 'le sol lit la coupe posée');
		$this->assertEquals([1, 0], $result['labels'], 'la coupe retirée, l\'étiquette de la distance quitte la page');
		$this->assertEquals([TRUE, TRUE, TRUE], $result['off'], 'la coupe retirée, tout le plan leur est rendu et le sol ne lit plus rien');

	}

	/**
	 * Le plan s'ouvrait sans galettes ni distances, qui arrivaient avec le paysage quelques secondes plus tard. La scène porte la coupe, le
	 * paysage lit la sienne, et rien n'en bouge quand il arrive ni quand il s'éteint.
	 */
	public function testTheLandscapeArrivesOnTheBreakAlreadyShown(): void {

		$result = $this->run('
			const land = L => {
				const none = function*() {};
				for(const step of ["read", "masks", "raster", "paint", "water", "models", "sow", "gather", "seedMatrices", "litter"]) L[step] = none;
				for(const step of ["season", "cull"]) L[step] = () => {};
				L.settle = () => L.s.meadow.bar("paysage");
				Object.assign(L, { former: null, moved: null, mounted: true, next: null, herd: null, shownDay: 1 });
				return L;
			};
			const read = (plots, { elements = [], before = () => {} } = {}) => {
				const { L, cut } = scene(plots, { elements }), { s } = L, bars = [];
				s.meadow = { bar: barred => bars.push(typeof barred) };
				Object.assign(s.decor, { narrow: function*() {}, cover() {}, course() {} });
				Object.assign(s, { break: cut, landscape: null, closed: false, shown: 1, attribute() {} });
				if(cut !== null) { while(cut.advance(50) === false); s.lay(cut); }
				// Ce que la coupe donne à l\'image : sa carte, son cadre, ses galettes, son trait, son étiquette et ce que le sol en fait
				const shown = () => (s.break === null) ? null : [s.break.uniforms.rMap.value?.uuid, ...s.break.uniforms.rBox.value.toArray(), ...s.break.tags.flatMap(({ label }) => [label.uuid, ...label.position.toArray(), label.element.textContent]), ...s.scene.children.map(({ uuid }) => uuid), s.materials.ground.customProgramCacheKey().replace("-landscape", "")];
				const seen = [shown()];
				before(elements);
				s.landscape = land(L);
				const steps = L.steps(), same = [];
				for(;;) {
					const { done } = steps.next();
					if(done) break;
					same.push(JSON.stringify(shown()) === JSON.stringify(seen[0]));
				}
				// Le paysage a sa propre place dans la scène
				s.scene.remove(L.group);
				seen.push(shown());
				const own = [L.break === cut, s.break === L.break];
				L.dispose();
				s.landscape = null;
				seen.push(shown());
				return { mounting: same.length > 5 && same.every(value => value), landed: JSON.stringify(seen[1]) === JSON.stringify(seen[0]), off: JSON.stringify(seen[2]) === JSON.stringify(seen[1]), own, bars, key: s.materials.ground.customProgramCacheKey(), none: seen[0] === null };
			};
			const two = [plot(0, 0), plot(400, 0)], tree = { kit: "arbre", p: { x: 50, n: 60 }, angle: 0, width: 4, depth: 4, size: 1 };
			emit({ two: read(two), moved: read(two, { elements: [tree], before: ([tree]) => { tree.p = { x: 50, n: -100 }; } }), one: read([plot(0, 0)]) });
		');

		$this->assertEquals([TRUE, TRUE], [$result['two']['mounting'], $result['two']['landed']], 'pendant que le paysage se monte et quand il arrive, le sol, les distances et le fond restent ceux de la première image');
		$this->assertEquals([[TRUE, TRUE], TRUE], [$result['two']['own'], $result['two']['off']], 'c\'est la même coupe, que la scène garde quand il s\'éteint');
		$this->assertEquals([['function', 'string', 'object', 'function'], 'sol-break'], [$result['two']['bars'], $result['two']['key']], 'le pré reprend alors la règle de la coupe, et le sol son nuanceur');
		$this->assertEquals([TRUE, FALSE, [FALSE, TRUE], TRUE], [$result['moved']['mounting'], $result['moved']['landed'], $result['moved']['own'], $result['moved']['off']], 'un arbre déplacé entre-temps : la coupe change en une fois, avec le paysage, et la scène garde la nouvelle');
		$this->assertEquals([TRUE, [TRUE, TRUE], ['string', 'object'], 'sol'], [$result['one']['none'], $result['one']['own'], $result['one']['bars'], $result['one']['key']], 'un seul lieu : aucune coupe, et le sol garde son programme');

	}

	/**
	 * Sans paysage, la coupe suit ce que la personne pose : elle attend la fin du geste, se monte sans rien changer à l'image, puis prend la
	 * place de l'autre. Sous un paysage, elle ne change qu'avec lui.
	 */
	public function testTheBreakFollowsTheDecorWithoutALandscape(): void {

		$result = $this->run('
			const { performance } = globalThis, tree = { kit: "arbre", p: { x: 50, n: 60 }, angle: 0, width: 4, depth: 4, size: 1 }, { L, cut } = scene([plot(0, 0), plot(400, 0)], { elements: [tree] }), { s } = L;
			// Une demi-milliseconde par lecture, plus ce que le scénario y ajoute
			let now = 0;
			Object.defineProperty(globalThis, "performance", { value: { now: () => now += .5 }, configurable: true });
			Object.assign(s, { break: cut, landscape: null });
			while(cut.advance(0) === false);
			s.lay(cut);
			// Le nord de la terre du premier lieu, où l\'arbre se pose
			const far = { x: 50, n: 330 }, land = () => s.break.at(far.x, far.n) > 0, images = () => { let count = 0; for(; s.break === cut && count < 1e5; count++) s.break.renew(); return count; };
			const steps = [land()];
			s.break.renew();
			steps.push(cut.next === null);

			// Un geste qui ne change rien de ce que la coupe lit
			s.break.changed(); now += 600; s.break.renew();
			steps.push(cut.next === null);

			tree.p = { x: 50, n: 150 };
			s.break.changed(); now += 400; s.break.renew();
			steps.push(cut.next === null);
			now += 200; s.break.renew();
			steps.push(cut.next !== null, s.break === cut, s.scene.children.length);
			const count = images();
			steps.push(count > 30 && count < 1e5, land(), cut.removed, s.scene.children.length, s.break.uniforms.rMap.value === s.break.texture);
			Object.defineProperty(globalThis, "performance", { value: performance, configurable: true });
			emit(steps);
		');

		$this->assertEquals([FALSE, TRUE, TRUE], array_slice($result, 0, 3), 'rien ne se refait sans geste, ni pour un geste qui ne déplace rien');
		$this->assertTrue($result[3] ?? FALSE, 'ni pendant qu\'on pose : la coupe attend une demi-seconde');
		$this->assertEquals([TRUE, TRUE, 1], array_slice($result, 4, 3), 'puis elle se monte, l\'ancienne à l\'écran');
		$this->assertEquals([TRUE, TRUE, TRUE, 1, TRUE], array_slice($result, 7), 'par tranches, et la terre s\'étend alors sous l\'arbre, l\'ancienne retirée');

	}

	/**
	 * La matière d'un chemin coupé, ou de la grille de pose, passe d'une coupe à la suivante : refaite à chaque geste, son nuanceur se
	 * recompilerait dans l'image où la coupe change.
	 */
	public function testARebuiltBreakKeepsTheMaterialsAlreadyCut(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]), { s } = L, material = new THREE.MeshLambertMaterial();
			Object.assign(s, { break: cut, landscape: null });
			while(cut.advance(1000) === false);
			s.lay(cut);
			let gone = 0;
			const kept = cut.cut(material);
			kept.addEventListener("dispose", () => gone++);
			const next = new MapSceneBreak(s);
			while(next.advance(1000) === false);
			s.lay(next);
			const steps = [cut.removed, next.cut(material) === kept, gone];
			next.dispose();
			emit([...steps, gone]);
		');

		$this->assertEquals([TRUE, TRUE, 0, 1], $result, 'la nouvelle coupe reprend la matière, retirée une seule fois, avec la dernière');

	}

	/**
	 * La bascule du paysage peut s'éteindre avant la première image, la coupe montée et pas encore posée.
	 */
	public function testALandscapeWithdrawnBeforeTheFirstImageLeavesTheBreak(): void {

		$result = $this->run('
			const { L, cut } = scene([plot(0, 0), plot(400, 0)]), { s } = L, none = function*() {};
			for(const step of ["read", "masks", "raster", "paint", "water", "models", "sow", "life", "seedMatrices", "litter"]) L[step] = none;
			Object.assign(s, { break: cut, landscape: L, closed: false });
			Object.assign(s.decor, { narrow: none, cover() {}, course() {} });
			Object.assign(L, { break: null, former: null, moved: null, mounted: true, next: null, herd: null, shownDay: 1 });
			const steps = L.steps();
			while(L.break === null && steps.next().done === false);
			const taken = [L.break === cut, cut.shown];
			L.dispose();
			while(cut.advance(1000) === false);
			s.lay(cut);
			emit([...taken, cut.removed, cut.uniforms.rMap.value === cut.texture]);
		');

		$this->assertEquals([TRUE, FALSE, FALSE, TRUE], $result, 'la coupe reste à la scène, qui la pose à sa première image');

	}

	/**
	 * Une image dessinée avant la coupe montrerait le pré d'un seul tenant, puis les galettes. Les distances se posent dans l'image même.
	 */
	public function testTheImagesWaitForTheBreak(): void {

		// `MapScene` ne monte pas sa boucle sous node : l'ordre de ses appels se lit dans sa source
		$source = file_get_contents(LIME_DIRECTORY.'/production/map/static/js/scene.js');
		$loop = strstr(strstr($source, "\t\tthis.renderer.setAnimationLoop(time => {\n") ?: '', "\n\t\t});\n", TRUE) ?: '';
		$calls = array_map(fn($call) => strpos($loop, $call), ['this.break.advance(MapSceneBreak.FIRST) === false', 'this.lay(this.break);', 'this.ambience.fly(', 'this.landscape?.frame(time);', 'this.break?.frame(this.camera, canvas);', 'this.renderer.render(this.scene, this.camera);']);
		$sorted = $calls;
		sort($sorted);

		$this->assertTrue(in_array(FALSE, $calls, TRUE) === FALSE, 'la boucle monte la coupe, la pose, joue le vol, le paysage, les distances, puis dessine');
		$this->assertEquals($sorted, $calls, 'dans cet ordre');

	}

	public function testTheBreakIsBuiltInSlices(): void {

		$result = $this->run('
			// Un chemin en lacets tout entier sur le fond, dont chaque morceau garde son pré
			const plots = [plot(0, 0), plot(400, 0)], [p, q] = ends(scene(plots).L), middle = G.lerp(p, q, .5), trace = Array.from({ length: 31 }, (_, i) => ({ x: (i % 2) * 6 - 3, n: 1.5 * i }));
			const { cut } = scene(plots, { elements: [{ kit: "chemin", p: G.add(middle, { x: 0, n: -22 }), angle: 0, thick: 2, wide: 2, trace, path: trace }] }), { measure, mixed } = cut;
			let points = 0, texels = 0, kept = 0;
			// Ce que chaque tranche calcule : les points de la grille, ceux de la texture, et les points relus sous ce qui est posé
			cut.measure = function(...at) { points++; return measure.apply(this, at); };
			cut.mixed = function(...at) { kept++; return mixed.apply(this, at); };
			cut.T = { ...THREE, DataUtils: { toHalfFloat: value => { texels++; return THREE.DataUtils.toHalfFloat(value); } } };
			const most = [0, 0, 0], all = [0, 0, 0];
			for(const steps = cut.build(); ;) {
				points = texels = kept = 0;
				const { done } = steps.next();
				[points, texels, kept].forEach((count, i) => { most[i] = Math.max(most[i], count); all[i] += count; });
				if(done) break;
			}
			emit({ most, all: all.map((count, i) => count > (i === 1 ? 200000 : 20000)) });
		');

		$this->assertEquals([TRUE, TRUE, TRUE], $result['all'], 'le montage calcule plus de deux cent mille points de la texture et vingt mille de la grille, et en relit vingt mille autour du chemin');
		$this->assertTrue($result['most'][0] <= 2000 and $result['most'][1] <= 40000 and $result['most'][2] <= 2000, 'aucune tranche n\'en calcule assez pour retenir une image : '.json_encode($result['most']));

	}

	/**
	 * La terre de chaque élément posé se cherchait d'une traite à l'image qui suit l'extinction du paysage.
	 */
	public function testTheGroundOfWhatIsPlacedIsSoughtInSlices(): void {

		$result = $this->run('
			// Quatre cents arbres autour de deux parcelles, à soixante mètres au plus
			const elements = Array.from({ length: 400 }, (_, i) => ({ kit: "arbre", p: { x: (i % 40) * 12 - 40, n: Math.floor(i / 40) * 20 - 45 }, angle: 0, size: 1, width: 5, depth: 5 })), { away } = MapSceneBreak;
			emit([false, true].map(gathered => {
				const { cut } = scene([plot(0, 0), plot(400, 0)], { elements, gathered });
				let read = 0, most = 0, all = 0;
				MapSceneBreak.away = (...at) => { read++; return away(...at); };
				for(const steps = cut.build(); cut.places === undefined;) { read = 0; steps.next(); most = Math.max(most, read); all += read; }
				MapSceneBreak.away = away;
				return [all > 800, most];
			}));
		');

		foreach(['allumé' => $result[0], 'éteint' => $result[1]] as $case => [$all, $most]) {
			$this->assertTrue($all, 'paysage '.$case.' : le montage lit la distance de chaque arbre aux parcelles');
			$this->assertTrue($most > 0 and $most <= 30, 'paysage '.$case.' : une tranche n\'en lit que pour un arbre : '.$most);
		}

	}

	public function testTheGridIsExactNearTheBreak(): void {

		$result = $this->run('
			// Trois lieux et un arbre au bord du premier : la grille montée contre la même mesurée en chaque point
			const { cut } = scene([plot(0, 0), plot(400, 60), plot(-90, 900, 60)], { elements: [{ kit: "chene", p: { x: 60, n: 20 }, angle: 0, thick: 1, wide: 1 }] });
			const { measure } = cut, { SIZE: N } = MapSceneBreak;
			let measured = 0;
			cut.measure = function(...at) { measured++; return measure.apply(this, at); };
			cut.hold = function *() {};
			run(cut.build());
			cut.measure = measure;
			const count = { near: 0, moved: 0, side: 0, owner: 0 };
			for(let j = 0; j < N; j++) for(let i = 0; i < N; i++) {
				const c = j * N + i, exact = Math.fround(cut.measure(cut.C.x - cut.H + i * cut.step, cut.C.n + cut.H - j * cut.step)), value = cut.values[c];
				if(Math.abs(exact) < 40) { count.near++; if(value !== exact) count.moved++; }
				else if(Math.abs(value) < 40 || Math.sign(value) !== Math.sign(exact)) count.side++;
				if(cut.owner[c] !== cut.home) count.owner++;
			}
			emit({ ...count, near: count.near > 5000, less: measured < N * N * .6 });
		');

		$this->assertEquals(['near' => TRUE, 'moved' => 0, 'side' => 0, 'owner' => 0, 'less' => TRUE], $result, 'près de la coupe chaque point est mesuré, et loin d\'elle un carreau déduit garde son côté et son lieu');

	}

	/**
	 * L'écart CIE76 entre deux couleurs linéaires, sous l'illuminant D65.
	 */
	private function deltaE(array $first, array $second): float {

		$f = fn(float $t) => ($t > 0.008856) ? $t ** (1 / 3) : 7.787 * $t + 16 / 116;
		$lab = function(array $color) use($f): array {
			[$red, $green, $blue] = array_map(fn($channel) => min(1, $channel), $color);
			$x = $f(($red * 0.4124 + $green * 0.3576 + $blue * 0.1805) / 0.95047);
			$y = $f($red * 0.2126 + $green * 0.7152 + $blue * 0.0722);
			$z = $f(($red * 0.0193 + $green * 0.1192 + $blue * 0.9505) / 1.08883);
			return [116 * $y - 16, 500 * ($x - $y), 200 * ($y - $z)];
		};

		return sqrt(array_sum(array_map(fn($a, $b) => ($a - $b) ** 2, $lab($first), $lab($second))));

	}

	/**
	 * Le scénario reçoit `scene()`, qui range des parcelles comme la scène les range et prépare leur coupe, sans la monter, avec des planches, des
	 * jardins et des éléments posés, aux places de la scène ; `plot()`, un carré de `side` mètres dont le coin sud-ouest est donné ; `ends()`, les deux points par où deux parcelles se regardent, et `between()` leur
	 * milieu ; `around()`, le contour des parcelles d'un lieu, point par point ; `shown()`, l'écart de deux lieux à l'écran. `labelled()` montre deux lieux
	 * de biais, avec leur étiquette et ce qu'on y pose : `settle()` la laisse prendre sa place et la rend, ou faux quand elle n'en a pas, et
	 * `covers()` dit si elle passe devant un élément, haut de trois mètres, qu'il se montre ou non.
	 */
	private function run(string $scenario): array {

		return $this->evalNode('
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const THREE = await import("file://" + directory + "/base/scene/static/lib/three-0.170.0.module.min.js");

				const source = ["framework/util/static/js/number.js", "base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", ...["scene", "sceneLayer", "sceneDecor", "sceneFauna", "sceneGait", "sceneHerd", "sceneBreak", "sceneLandscape", "sceneHamlet"].map(name => "production/map/static/js/" + name + ".js")].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
				// Une étiquette n\'a de taille qu\'une fois dans la page et affichée
				const element = () => ({ style: {}, text: [78, 30], placed: false, sized(axis) { return (this.placed && this.style.display !== "none") ? this.text[axis] : 0; }, get offsetWidth() { return this.sized(0); }, get offsetHeight() { return this.sized(1); }, remove() {}, append() {} });
				// Dans le contexte de node et non dans un autre : la coupe se calcule point par point, et y lire `Math` coûte vingt fois moins
				Object.assign(globalThis, { window: {}, document: { addEventListener() {}, createElement: element, documentElement: { lang: "fr" } } });
				const { MapScene, MapSceneDecor, MapSceneLandscape, MapSceneBreak, MapScenePlanSeason, ScenePlanLand, G } = vm.runInThisContext(source + "\n;({ MapScene, MapSceneDecor, MapSceneLandscape, MapSceneBreak, MapScenePlanSeason, ScenePlanLand, G: ScenePlanGeometry })");

				const run = steps => { for(const _ of steps); };
				const plot = (x, n, side = 100) => [[0, 0], [side, 0], [side, side], [0, side]].map(([i, j]) => ({ x: x + i, n: n + j }));

				const scene = (plots, { elements = [], sign = null, beds = [], gardens = [], gathered = false } = {}) => {
					const L = Object.create(MapSceneLandscape.prototype), mute = { bar() {} }, land = new ScenePlanLand(plots.map((points, id) => ({ id: id + 1, points })), { cut: true });
					const zones = new Map(land.islands.flatMap(({ zones, offset }) => zones.map(({ id, points }) => [id, points.map(p => G.add(p, offset))])));
					for(const e of elements) { e.root ??= new THREE.Group(); e.height ??= 3; }
					class CSS2DObject extends THREE.Object3D { constructor(element) { super(); this.element = element; this.center = new THREE.Vector2(.5, .5); } }
					Object.assign(L, {
						T: THREE, former: null, next: null, moved: null, herd: null, before: null, g: { land, zones, beds, plots: new Map(gardens.map((garden, id) => [id, garden])), corners: G.prototype.corners, relief: null, height: () => 0 }, group: new THREE.Group(), time: { value: 0 }, disposables: [], removed: false,
						s: { gathered, decor: { elements, addons: { CSS2DObject }, seasonUniforms: { decorPath: { value: null } } }, sign, boards: null, labels: { domElement: { append: (...labels) => labels.forEach(label => { label.placed = true; }) } }, container: { dataset: { distance: "{value} m", distanceFar: "{value} km" } }, insects: mute, fauna: mute, meadow: mute, covers: [], plotLabels: [], bedLabels: [], photo: false, landscape: null, break: null, crops: { THREE }, scene: new THREE.Scene(), lay: MapScene.prototype.lay, materials: { ground: { userData: {}, onBeforeCompile() {}, customProgramCacheKey: () => "sol" } } }
					});
					L.s.geometry = L.g;
					run(L.bounds());
					Object.assign(L, { texMap: {}, texPal: {}, texPalData: {}, ways: {}, basin: { C: L.C, H: 0 } });
					return { L, cut: MapSceneBreak.of(L.s) };
				};

				const outlines = L => L.g.land.islands.map(island => L.g.land.moved(island));
				const ends = L => { const { a, b } = G.gap(...L.g.land.islands.map(island => around(L, island, 101))); return [a, b]; };
				const between = L => (L.g.land.islands.length < 2) ? [L.C.x + 90, L.C.n] : Object.values(G.lerp(...ends(L), .5));
				const shown = L => (L.g.land.islands.length < 2) ? 0 : G.gap(...outlines(L)).distance;
				const around = (L, { zones, offset }, cuts = 20) => zones.flatMap(({ points }) => points.flatMap((p, i) => Array.from({ length: cuts }, (_, k) => G.add(offset, G.lerp(p, points[(i + 1) % points.length], k / cuts)))));

				const labelled = elements => {
					const { L, cut } = scene([plot(0, 0), plot(400, 0)], { elements }), middle = G.lerp(...ends(L), .5), camera = new THREE.OrthographicCamera(-60, 60, 40, -40, 1, 2000), canvas = { clientWidth: 1080, clientHeight: 720 };
					run(cut.build());
					camera.position.set(middle.x + 300, 300, -middle.n + 300); camera.lookAt(middle.x, 0, -middle.n); camera.updateMatrixWorld(true);
					const [{ label }] = cut.tags, ray = new THREE.Raycaster(), at = new THREE.Vector3(), [w, h] = label.element.text;
					const settle = () => { for(let i = 0; i < 60; i++) cut.frame(camera, canvas); return label.visible && [label.position.x, -label.position.z]; };
					const covers = ({ p, angle, width, depth }) => {
						const box = new THREE.Mesh(new THREE.BoxGeometry(width, 3, depth)); box.position.set(p.x, 1.5, -p.n); box.rotation.y = angle; box.updateMatrixWorld(true);
						at.copy(label.position).project(camera);
						const x = (at.x + 1) * 540 - w * label.center.x, y = (1 - at.y) * 360 - h * label.center.y;
						return Array.from({ length: 40 * 16 }, (_, i) => [x + w * (i % 40) / 39, y + h * Math.floor(i / 40) / 15]).some(([u, v]) => { ray.setFromCamera(at.set(u / 540 - 1, 1 - v / 360, 0), camera); return ray.intersectObject(box).length > 0; });
					};
					return { L, cut, label, camera, canvas, settle, covers };
				};

				// Le texte lu par une personne : une espace vaut une espace, insécable ou non
				const plain = text => text.replace(/\s/g, " ");
				const written = ({ label }) => plain(label.element.textContent);

				'.$scenario.'
			})();
		') ?? [];

	}

}

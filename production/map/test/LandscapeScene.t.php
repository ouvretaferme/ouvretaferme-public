<?php
namespace map;

/**
 * Le paysage réel de la scène (`static/js/sceneLandscape.js`, `MapSceneLandscape`), éprouvé sous node tel que le navigateur charge
 * les fichiers : la part du sol de chaque îlot, un cours d'eau de l'IGN qui ne s'efface que là où celui
 * que l'utilisateur a tracé le remplace, vient à son bout sans faire de boucle et contourne la structure, le sol d'un calque rallumé, les
 * bâtiments sur leur contour, et le recul de la vue à l'allumage.
 *
 * Aucune écriture, aucune base ouverte : les îlots, la part de chacun et le décor sont écrits dans le scénario, en mètres. La vraie coupe
 * entre deux îlots s'éprouve dans `SceneBreak`.
 *
 * Lancement : dev/test package=map file=LandscapeScene
 */
class LandscapeSceneTest extends \Test {

	public function testTheRealLandscapeIsReadOncePerPointOfTheGround(): void {

		$result = $this->run('
			// Deux îlots au même décalage : leurs copies se superposent, et chacune ne garde que la part de son îlot
			const L = land(2);
			const m = (x, n) => [3 + x / kx, 45 + n / ky];
			L.plan = { center: [3, 45] };
			L.source = { divisions: { lat: 1, lng: 1 }, scale: 1, tiles: [{ x: 0, y: 0, features: [
				["route", 50, [...m(-200, 40), ...m(200, 40)]],
				["maison", 70, [...m(-60, -20), ...m(-50, -20), ...m(-50, -10), ...m(-60, -10)]],
				["maison", 70, [...m(-5, -20), ...m(5, -20), ...m(5, -10), ...m(-5, -10)]],
				["ble", 0, [...m(-100, -100), ...m(100, -100), ...m(100, 100), ...m(-100, 100)]],
			] }] };
			run(L.read());
			L.random = () => .5;
			run(L.raster());

			const roads = L.objects.filter(o => o.kind === "route");
			emit({
				roads: roads.map(o => [o.island, Math.round(o.points[0].x), Math.round(o.points.at(-1).x)]),
				sides: roads.map(o => o.points.every(p => L.region(p.x, p.n) === o.island)),
				houses: L.objects.filter(o => o.kind === "maison").map(o => [o.island, Math.round(o.points[0].x)]),
				fields: L.objects.filter(o => o.kind === "ble").map(o => o.island),
				ground: [-90, -1, 1, 90].map(x => L.leaf(x, 0).island),
			});
		');

		$this->assertEquals([[0, -200, 0], [1, 0, 200]], $result['roads'], 'une route qui passe d\'un îlot à l\'autre se coupe entre les deux : la moitié ouest pour l\'îlot 0, la moitié est pour l\'îlot 1');
		$this->assertEquals([TRUE, TRUE], $result['sides'], 'chaque morceau de route reste dans la part de son îlot');
		$this->assertEquals([0, 0, 1, 1], $result['ground'], 'la carte du sol montre le champ de chaque îlot dans la part de cet îlot');
		$this->assertEquals([[0, -60]], $result['houses'], 'un bâtiment entier dans une part se pose une fois, et un bâtiment à cheval sur la coupe ne se pose pas');
		$this->assertEquals([0, 1], $result['fields'], 'une parcelle se lit pour chaque îlot, la carte du sol la coupe ensuite à sa part');

	}

	public function testAStreamOfTheIgnDoesNotDoubleTheStreamTraced(): void {

		$result = $this->run('
			const L = land(1);
			const D = MapSceneLandscape.DOUBLE;
			// Le cours d\'eau tracé par l\'utilisateur, de x = 0 à x = 200 sur n = 0
			L.elements = [{ kit: "cours-eau", p: { x: 0, n: 0 }, trace: [{ x: 0, n: 0 }, { x: 200, n: 0 }] }];

			const along = L.undoubled([{ x: -100, n: 5 }, { x: 300, n: 5 }]);
			const across = L.undoubled([{ x: 100, n: -100 }, { x: 100, n: 100 }]);
			const away = L.undoubled([{ x: 0, n: D + 5 }, { x: 200, n: D + 5 }]);

			const near = run => run.filter(p => Math.abs(p.n) < D && p.x > 2 && p.x < 198).length;
			emit({
				along: along.map(run => [Math.round(run[0].x), Math.round(run[0].n), Math.round(run.at(-1).x), Math.round(run.at(-1).n), near(run)]),
				across: across.length,
				away: away.length,
			});
		');

		$this->assertEquals([[-100, 5, 0, 0, 0], [200, 0, 300, 5, 0]], $result['along'], 'le tronçon qui longe le cours d\'eau tracé à moins de DOUBLE mètres s\'en retire, et chaque morceau gardé se jette dans le tracé');
		$this->assertEquals(1, $result['across'], 'un tronçon qui croise le tracé reste entier : il ne le longe pas');
		$this->assertEquals(1, $result['away'], 'un tronçon à plus de DOUBLE mètres reste entier');

	}

	/**
	 * Un point loin de tout se comparait quand même à chaque segment de l'autre ligne, dans une seule tranche. Le travail se compte en segments
	 * mesurés, et le résultat reste celui d'une mesure de tous les points.
	 */
	public function testAFarPointIsNotMeasuredAgainstEverySegment(): void {

		$result = $this->run('
			const { nearest } = MapSceneLandscape, D = MapSceneLandscape.DOUBLE;
			let segments = 0;
			MapSceneLandscape.nearest = (lines, p) => { for(const line of lines) segments += line.length - 1; return nearest(lines, p); };
			const cost = work => { segments = 0; const made = work(); return [made, segments]; };

			// Deux étangs de six cents points, en biais l\'un de l\'autre, à treize centimètres puis à cinquante-cinq. Puis deux rives qui se frôlent par un coin
			const pond = at => Array.from({ length: 600 }, (_, i) => ({ x: at + 50 * Math.cos(i * Math.PI / 300), n: at + 50 * Math.sin(i * Math.PI / 300) }));
			const ponds = [70.8, 71.1].map(at => cost(() => MapSceneLandscape.touching(pond(0), pond(at))));
			const bank = (...list) => list.map(([x, n]) => ({ x, n }));
			ponds.push(cost(() => MapSceneLandscape.touching(bank([0, 0], [60, 0], [49.85, 50], [0, 50]), bank([50, 50.15], [100, 40], [100, 100], [50, 100]))));

			// Une rivière de quatre kilomètres, et cent mètres de cours d\'eau tracés le long d\'elle, à cinq mètres
			const L = land(1), trace = Array.from({ length: 101 }, (_, i) => ({ x: i, n: 5 })), river = [{ x: -2000, n: 0 }, { x: 2000, n: 0 }];
			const [runs, along] = cost(() => L.undoubled(river, [trace]));
			emit({ ponds, along, runs: runs.map(run => [Math.round(run[0].x), Math.round(run.at(-1).x), run.filter(p => p.x > 2 && p.x < 98 && Math.abs(p.n - 5) < D).length]) });
		');

		$this->assertEquals([TRUE, FALSE, TRUE], array_column($result['ponds'], 0), 'deux étangs se touchent à moins de trente centimètres, par un coin aussi, et pas au-delà');
		foreach($result['ponds'] as [, $segments]) {
			$this->assertTrue($segments < 100000, $segments.' segments mesurés entre deux étangs, dont tous les points en demanderaient 720 000');
		}
		$this->assertEquals([[-2000, 0, 0], [100, 2000, 0]], $result['runs'], 'la rivière laisse sa place au tracé, et garde le reste');
		$this->assertTrue($result['along'] > 0 and $result['along'] < 40000, $result['along'].' segments mesurés le long de la rivière, dont tous les points en demanderaient 200 000');

	}

	/**
	 * three.js garde le programme déjà compilé d'une matière : `onBeforeCompile` ne rejoue pas quand le calque se rallume. Le sol lisait
	 * alors la palette du paysage éteint et restait à la date de l'extinction.
	 */
	public function testTheGroundReadsThePaletteOfTheLandscapeTurnedOnAgain(): void {

		$result = $this->run('
			// La matière du sol, et ce que three.js en fait : une compilation par clé, les uniforms du dernier programme compilé
			const mat = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" };
			const programs = new Set();
			let uniforms = null;
			const render = () => {
				const key = mat.customProgramCacheKey();
				if(programs.has(key)) return uniforms;
				const shader = { uniforms: {}, vertexShader: "", fragmentShader: "" };
				mat.onBeforeCompile(shader, null);
				programs.add(key);
				return uniforms = shader.uniforms;
			};

			const mount = day => {
				const L = Object.assign(land(1), {
					T: { Vector3: class { constructor(x, y, z) { Object.assign(this, { x, y, z }); } } },
					s: socle(mat), time: { value: 0 }, ways: { meadow: day, wet: day, path: day, road: day, water: day, litter: day },
					texMap: "carte " + day, texPal: "palette " + day, texPalData: "matière " + day, disposables: [],
				});
				L.ground();
				return L;
			};
			const read = () => ["pMap", "pPal", "pPalData", "pMeadow", "pLitter"].map(name => render()[name].value);

			render();
			const january = mount("janvier");
			const on = read();
			january.dispose();
			const off = [mat.customProgramCacheKey(), render().pPal.value];
			mount("juin");
			emit({ on, off, again: read() });
		');

		$this->assertEquals(['carte janvier', 'palette janvier', 'matière janvier', 'janvier', 'janvier'], $result['on'], 'le sol lit le paysage allumé');
		$this->assertEquals(['sol', NULL], $result['off'], 'le calque éteint rend sa matière au sol, qui ne garde pas la palette en mémoire');
		$this->assertEquals(['carte juin', 'palette juin', 'matière juin', 'juin', 'juin'], $result['again'], 'le calque rallumé après un changement de date se lit à la nouvelle date, sans que la matière soit recompilée');

	}

	/**
	 * L'ombrage du sol lit dans le poids de la palette ce qu'il fait d'une parcelle : nul, il laisse voir le pré du plan ; au-delà de
	 * trois quarts, il peint la couleur de la table ; entre les deux, il reporte l'écart de cette couleur sur l'herbe du plan. Une
	 * friche de l'IGN passait en aplat ocre entre les planches et la serre d'une structure.
	 */
	public function testTheGroundsInGrassFollowTheGrassOfThePlan(): void {

		$result = $this->run('
			const grounds = ["prairie", "bois", "friche", "lande", "fauche", "jachere", "verger", "ble", "mais", "colza", "tournesol", "vigne"];
			const L = land(1);
			const color = () => ({ setRGB() {} });
			Object.assign(L, {
				T: { SRGBColorSpace: "srgb" }, texPal: {}, texPalData: {}, pal: new Uint8Array(1024), palData: new Uint8Array(1024),
				ways: { meadow: color(), wet: color(), path: color(), road: color(), water: color(), litter: color() },
				leaves: grounds.map((ground, i) => ({ id: i + 1, ground, pick: 0, tone: 1, angle: 0 })),
			});

			const read = date => {
				L.season(date);
				return Object.fromEntries(L.leaves.map(l => {
					const weight = L.pal[l.id * 4 + 3] / 255;
					return [l.ground, weight === 0 ? "pré" : weight > .75 ? "table" : weight * 2 >= 1 ? "herbe" : "translucide"];
				}));
			};
			emit([read("2026-01-08"), read("2026-06-18")]);
		');

		$expected = [
			'prairie' => 'pré', 'bois' => 'pré', 'friche' => 'pré', 'lande' => 'pré',
			'fauche' => 'herbe', 'jachere' => 'herbe', 'verger' => 'herbe',
			'ble' => 'table', 'mais' => 'table', 'colza' => 'table', 'tournesol' => 'table', 'vigne' => 'table',
		];

		$this->assertEquals($expected, $result[0], 'en janvier, une prairie, un bois, une friche et une lande montrent le pré du plan, un sol en herbe en suit la teinte, une culture garde la couleur de sa table');
		$this->assertEquals($expected, $result[1], 'en juin aussi, pendant la fauche');

	}

	/**
	 * Chaque grand bâtiment était cerné d'une tache floue, et chaque haie de l'hiver d'une litière brune : le sol paraissait sale.
	 */
	public function testNoStainAtTheFootOfAHedgeNorOfABuilding(): void {

		$result = $this->run('
			// Une haie de cinq mètres à l\'ouest, un hangar de vingt à l\'est : ce que `litter()` en écrit dans la carte du sol
			const M = MapSceneLandscape.TEX, L = land(1), free = () => new Float32Array(L.N * L.N).fill(100);
			const shed = { x: 100, n: 0, s: 1 };
			Object.assign(L, {
				px: 2 * L.H / M, map: new Uint8Array(M * M * 4), texMap: {}, dRoad: free(), dWater: free(), dDecor: free(), numasse: null,
				kinds: [{ family: "shrub", wide: 5, items: [{ x: -100, n: 0, s: 1 }] }, { family: "building", items: [shed] }],
				built: [{ ...shed, u: { x: 1, n: 0 }, w: { x: 0, n: 1 }, length: 20, width: 10 }]
			});
			run(L.litter());
			const under = x => (L.map[(Math.floor(M / 2) * M + Math.floor((x + L.H) / L.px)) * 4 + 3] >> 3) & 15;

			// La ligne de l\'ombrage qui en teinte le sol, jouée canal par canal
			const mat = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" };
			const shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <emissivemap_fragment>" };
			Object.assign(L, { T: { Vector3: class {} }, s: socle(mat), time: { value: 0 }, ways: {}, disposables: [] });
			L.ground();
			mat.onBeforeCompile(shader, null);
			const line = shader.fragmentShader.split("\n").filter(line => line.includes("pLitter") && line.includes("diffuseColor"));
			const stain = new Function("diffuseColor", "pLitter", "pMeadow", "drawn", "pu", "eaten", "vec3", "mix", "smoothstep", line.join("\n") + "return diffuseColor.rgb;");
			const redness = ([red, green]) => red / green, tint = (table, day) => MapSceneLandscape.tint(table, day);
			// De combien le pied d\'une haie rougit un sol, et la part de clarté qu\'il lui laisse
			const shift = (ground, day) => {
				const litter = tint(MapSceneLandscape.LITTER, day), meadow = tint(MapSceneLandscape.TINTS.prairie, day);
				const foot = ground.map((value, i) => stain({ rgb: value }, litter[i], meadow[i], 1, 1, 0, v => v, (a, b, t) => a + (b - a) * t, () => 1));
				return [redness(foot) / redness(ground), foot[1] / ground[1]];
			};
			const year = Array.from({ length: 365 }, (_, day) => shift(tint(MapSceneLandscape.TINTS.prairie, day), day));
			emit({
				under: [under(-100), under(100), under(92)], lines: line.length,
				red: Math.max(...year.map(([red]) => red)), dark: Math.min(...year.map(([, light]) => light)), light: Math.max(...year.map(([, light]) => light)),
				field: shift(tint(MapSceneLandscape.TINTS.mais, 14), 14),
			});
		');

		$this->assertEquals([15, 0, 0], $result['under'], 'la carte du sol porte la haie, et rien au pied du hangar');
		$this->assertEquals(1, $result['lines'], 'une seule ligne de l\'ombrage teinte le sol sous un arbre');
		$this->assertTrue($result['red'] < 1.06, 'aucun jour de l\'année, l\'herbe ne brunit au pied d\'une haie : le rouge y gagne au plus '.round(100 * $result['red'] - 100, 1).' %');
		$this->assertTrue($result['dark'] > .75 and $result['light'] <= 1, 'elle y fonce un peu, sans jamais s\'éclaircir');
		$this->assertTrue(abs($result['field'][0] - 1) < .03, 'une terre nue y garde sa teinte de janvier, à '.round(100 * $result['field'][0] - 100, 1).' % près');

	}

	/**
	 * L'herbe du bord de l'eau perdait surtout du vert d'octobre à avril : à côté du pré, elle virait au rose puis au gris mauve.
	 */
	public function testTheWetEdgeOfTheWaterStaysAGreenerGrassAllYear(): void {

		$result = $this->three('
				const MapScenePlanSeason = vm.runInContext("MapScenePlanSeason", context), mat = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" };
				const shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <emissivemap_fragment>" }, ways = { meadow: new THREE.Color(), wet: new THREE.Color(), litter: new THREE.Color() };
				const L = Object.assign(land(1), { T: THREE, s: socle(mat), time: { value: 0 }, ways, texPal: {}, texPalData: {}, leaves: [], disposables: [] });
				L.ground();
				mat.onBeforeCompile(shader, null);

				// `pGrass()`, jouée canal par canal : le rouge et le bleu y sont bornés par le vert
				const [, shifted, bounded] = shader.fragmentShader.match(/vec3 pGrass\(vec3 c, vec3 grass\) \{\s*vec3 own = (.+);\s*return (.+);/), same = value => value;
				const shift = new Function("c", "grass", "pMeadow", "vec3", "max", "clamp", "return " + shifted), bound = new Function("own", "grass", "vec2", "vec3", "min", "max", "return " + bounded);
				const shown = (color, grass) => {
					const own = color.map((value, i) => shift(value, grass[i], ways.meadow.toArray()[i], same, Math.max, (v, a, b) => Math.max(a, Math.min(b, v)))), [, green] = own;
					const [red, blue] = [0, 2].map(i => bound({ rb: own[i], g: green }, { rb: grass[i], g: grass[1] }, same, (rb, g) => ({ xzy: rb }), Math.min, Math.max));
					return [red, green, blue];
				};
				const levels = color => new THREE.Color(...color).getRGB(new THREE.Color(), THREE.SRGBColorSpace).toArray().map(value => 255 * value);

				// Au pire jour de l\'année, sur chaque herbe du plan : ce que le vert de la bande garde d\'avance sur le rouge et sur le bleu, ce
				// que cette avance gagne sur celle du pré voisin, et ce que la bande perd de clarté
				const season = new MapScenePlanSeason(THREE), worst = {};
				for(let day = 0; day < 365; day++) {
					const date = new Date(Date.UTC(2026, 0, 1 + day)).toISOString().slice(0, 10), light = season.at(date);
					L.season(date);
					for(const name of Object.keys(MapScene.GRASSES)) {
						const grass = light["grass." + name], [wet, dry] = [shown(ways.wet.toArray(), grass), grass].map(levels), lead = ([red, green, blue]) => [green - red, green - blue];
						const read = [...lead(wet), ...lead(wet).map((value, i) => value - lead(dry)[i]), dry[1] - wet[1] + dry[0] - wet[0] + dry[2] - wet[2]];
						worst[name] = read.map((value, i) => Math.min(value, worst[name]?.[i] ?? Infinity));
					}
				}
				emit(worst);
		');

		$this->assertEquals(['tender', 'pale', 'clear', 'dry', 'lush', 'grazed'], array_keys($result), 'la bande se lit sur chaque herbe du plan');
		$this->assertTrue(min($result['tender'][0], $result['tender'][1]) >= 35, 'sur la verte tendre, le vert de la bande passe le rouge et le bleu d\'au moins 35 niveaux chaque jour : '.round(min($result['tender'][0], $result['tender'][1]), 1));

		foreach($result as $grass => [, , $red, $blue, $dark]) {
			$this->assertTrue($red > 0, 'elle n\'est jamais plus rouge que l\'herbe '.$grass.' : le vert y gagne au moins '.round($red, 1).' niveaux sur le rouge');
			// L'été en perd jusqu'à 4,4, sans que la bande y paraisse mauve
			$this->assertTrue($blue > -5, 'ni plus bleue que l\'herbe '.$grass.', à cinq niveaux près : '.round($blue, 1));
			$this->assertTrue($dark > 10, 'et elle reste plus soutenue que l\'herbe '.$grass.' : '.round($dark, 1).' niveaux de moins, les trois canaux ensemble');
		}

	}

	/**
	 * Un bâtiment tourné se posait en miroir de son contour : il traversait ses voisins et tournait le dos à sa rue.
	 */
	public function testABuildingStandsOnTheContourOfTheIgn(): void {

		$result = $this->hamlet('
			// Une maison de vingt mètres sur huit, à trente degrés, puis la même à moins quarante
			const house = turn => rectangle(0, 0, 20, 8, turn);
			const gap = turn => { const { corps } = village([maison(house(turn))]); return Math.max(...house(turn).map(p => Math.min(...corners(corps, 0).map(q => Math.hypot(p.x - q.x, p.n - q.n))))); };

			emit({ gaps: [gap(30), gap(-40)], bodies: village([maison(house(30))]).corps.items.length });
		');

		$this->assertEquals(1, $result['bodies'], 'un contour en rectangle fait un seul corps');
		$this->assertTrue(max($result['gaps']) < .2, 'chaque coin du contour a le sien sur le bâtiment, à '.round(max($result['gaps']), 2).' m au plus');

	}

	/**
	 * Un contour en équerre devenait son rectangle englobant, qui recouvrait la maison logée dans son angle, ou laissait un trou au coude.
	 */
	public function testAnAngledBuildingFollowsItsContour(): void {

		$result = $this->hamlet('
			// Une équerre d\'équerre, une dont le coude fait cent sept degrés, et une maison dont un redan de deux mètres loge un abri
			const square = points([0, 0], [20, 0], [20, 8], [8, 8], [8, 22], [0, 22]);
			const skewed = points([151.3, 259.2], [160.1, 258.7], [161.2, 274.9], [144.3, 280.2], [141.8, 273.3], [151.5, 270]).map(p => ({ x: p.x - 150, n: p.n - 268 }));
			const notched = points([0, 0], [20, 0], [20, 7.8], [15, 7.8], [15, 10], [0, 10]), shed = points([15.2, 8], [20, 8], [20, 10], [15.2, 10]);

			// La part du contour que les corps couvrent, et ce qu\'ils couvrent dehors, au point près tous les cinquante centimètres
			const share = (contour, ...others) => {
				const { corps } = village([maison(contour), ...others.map(o => maison(o))]), seen = { in: 0, covered: 0, out: 0 };
				for(let x = -15; x < 35; x += .5) for(let n = -15; n < 35; n += .5) {
					const inside = within(contour, { x, n }), covered = corps.items.some((o, i) => o.of === 0 && within(corners(corps, i), { x, n }));
					if(inside) { seen.in++; if(covered) seen.covered++; } else if(covered) seen.out++;
				}
				return [seen.covered / seen.in, seen.out / seen.in];
			};
			const { corps } = village([maison(notched), maison(shed)]), body = corners(corps, 0);
			emit({ square: share(square), skewed: share(skewed), shed: shed.map(p => ({ x: p.x + (17.6 - p.x) * .1, n: p.n + (9 - p.n) * .1 })).filter(p => within(body, p)).length, bodies: village([maison(square)]).corps.items.length });
		');

		$this->assertEquals(2, $result['bodies'], 'une équerre fait deux corps');

		foreach(['square' => 'une équerre', 'skewed' => 'une équerre au coude de biais'] as $name => $label) {
			[$covered, $out] = $result[$name];
			$this->assertTrue($covered > .9, $label.' couvre son contour sans trou, à '.round(100 * $covered).' %');
			$this->assertTrue($out < .05, $label.' ne déborde pas de son contour, de '.round(100 * $out).' % au plus');
		}

		$this->assertEquals(0, $result['shed'], 'le bâtiment s\'arrête à l\'abri logé dans son redan');

	}

	/**
	 * L'IGN mesure un bâtiment à sa gouttière. Les murs s'arrêtaient à 72 % de cette hauteur, sous un toit d'autant plus haut que le mur
	 * l'était : un grand bâtiment se lisait comme une boite écrasée.
	 */
	public function testTheWallsReachTheGutterMeasuredByTheIgn(): void {

		$result = $this->hamlet('
			const read = (length, width, size, kind = "maison") => { const { corps } = village([{ kind, size, island: 0, points: rectangle(0, 0, length, width, 0) }]); return [height(corps, 0), corps.items[0].form[0]]; };
			emit({ low: read(12, 8, 3), tall: read(12, 8, 7), shed: read(50, 25, 6, "hangar"), unknown: read(12, 8, 0) });
		');

		$this->assertEquals([3.0, 7.0, 6.0], [round($result['low'][0], 2), round($result['tall'][0], 2), round($result['shed'][0], 2)], 'le mur s\'arrête à la hauteur de l\'IGN');
		$this->assertEquals($result['low'][1], $result['tall'][1], 'le toit de deux maisons aussi larges monte autant, quelle que soit la hauteur de leurs murs');
		$this->assertTrue($result['low'][1] > 1.5 and $result['low'][1] < 4, 'une maison de huit mètres de large porte un toit de '.round($result['low'][1], 1).' m');
		$this->assertTrue($result['shed'][1] < $result['shed'][0] * .75, 'le toit d\'un hangar de vingt-cinq mètres de large reste plus bas que ses murs');
		$this->assertTrue($result['unknown'][0] > 3, 'sans hauteur de l\'IGN, une maison garde la hauteur d\'une maison');

	}

	/**
	 * Tuile, ardoise et tôle se tiraient bâtiment par bâtiment : une rangée de maisons mitoyennes se lisait comme un empilement.
	 */
	public function testBuildingsThatTouchShareTheirRoof(): void {

		$result = $this->hamlet('
			// Six maisons mitoyennes, et trente à l\'écart
			const row = Array.from({ length: 6 }, (_, i) => maison(rectangle(i * 9 - 200, -200, 9, 8 + i % 3, 0)));
			const apart = Array.from({ length: 30 }, (_, i) => maison(rectangle(i % 6 * 30, Math.floor(i / 6) * 30, 10, 8, 0)));
			const { corps } = village([...row, ...apart]), roof = o => JSON.stringify([o.roof.slice(0, 3), Math.floor(o.roof[3])]);
			// Deux maisons à seize mètres l\'une de l\'autre, puis une petite qui les relie : les douze tirages gardent à la plus grande sa couverture
			const large = maison(rectangle(-11, 0, 18, 12, 0)), second = maison(rectangle(12, 0, 16, 12, 0)), link = maison(rectangle(1, 0, 6, 8, 0));
			const roofs = (list, seed) => village(list, { seed }).corps.items.map(roof), kept = Array.from({ length: 12 }, (_, seed) => { const [own] = roofs([large, second], seed); return roofs([large, second, link], seed).every(of => of === own); });
			emit({ row: new Set(corps.items.filter(o => o.of < 6).map(roof)).size, apart: new Set(corps.items.filter(o => o.of >= 6).map(roof)).size, count: corps.items.length, kept: kept.filter(same => same).length });
		');

		$this->assertEquals(36, $result['count'], 'chaque maison a son corps');
		$this->assertEquals(1, $result['row'], 'six maisons mitoyennes ont une seule couverture');
		$this->assertTrue($result['apart'] > 2, 'trente maisons à l\'écart en ont plusieurs');
		$this->assertEquals(12, $result['kept'], 'deux grandes maisons qu\'une petite relie prennent celle de la plus grande');

	}

	/**
	 * Un toit passait de la tuile à l'ardoise d'une semaine à l'autre : il se tirait à la suite des arbres, et l'enseigne de la structure, posée
	 * d'après la vue d'ouverture, en écarte plus ou moins. Un bâtiment garde ses murs, ses teintes et ses fenêtres quoi que le paysage sème avant lui,
	 * et la lumière que son nuanceur ajoute ne suit pas la date.
	 */
	public function testABuildingKeepsItsColorsFromOneWeekToTheNext(): void {

		$result = $this->hamlet('
			// Quarante maisons de douze mètres sur neuf, telles que la base les garde, un bout de tuile autour du centre du plan
			const features = Array.from({ length: 40 }, (_, i) => { const x = i % 8 * 400 + 100, y = Math.floor(i / 8) * 400 + 100; return ["maison", 45, [x, y, x + 119, y, x + 119, y + 90, x, y + 90]]; });
			const read = (center, before = []) => { const L = land(1); Object.assign(L, { plan: { center }, source: { divisions: { lng: 78, lat: 111 }, scale: 10000, tiles: [...before, { x: 0, y: 4995, features }] }, inside: () => true, region: () => 0 }); run(L.read()); return L.objects; };
			const looks = (objects, seed) => { const { corps } = village(objects, { seed }); return objects.map((_, i) => JSON.stringify(corps.items.filter(o => o.of === i).map(o => [o.s.toFixed(2), o.sx.toFixed(2), o.form, o.open, o.wall, o.roof]))); };
			// Tout ce que le nuanceur des murs et des toits reçoit à une date, sous le soleil de cette date
			const { L, corps } = village([maison(rectangle(0, 0, 10, 10, 0))]);
			const shader = (date, ...sun) => {
				const compiled = { uniforms: {}, vertexShader: "#include <begin_vertex>", fragmentShader: "#include <clipping_planes_fragment>\n#include <emissivemap_fragment>" };
				L.s.ambience.sun = () => new THREE.Vector3(...sun);
				L.season(date);
				corps.material.onBeforeCompile(compiled);
				return JSON.stringify([Object.entries(compiled.uniforms).map(([name, { value }]) => [name, value]), compiled.fragmentShader]);
			};
			const june = looks(read([0, 45]), 7), changed = list => list.filter((look, i) => look !== june[i + 40 - list.length]).length;
			emit({
				count: june.length, looks: new Set(june).size, bare: june.filter(look => look === "[]").length,
				// Le paysage a tiré autre chose avant elles, la première maison manque, une parcelle de plus déplace le centre et fait lire une autre tuile
				week: changed(looks(read([0, 45]), 8)), hidden: changed(looks(read([0, 45]).slice(1), 7)), moved: changed(looks(read([.0004, 45.0003], [{ x: -1, y: 4995, features: features.slice(0, 1) }]), 7).slice(1)),
				light: shader("2026-06-21", 1, 3, 0) === shader("2026-12-21", 1, 1, 1)
			});
		');

		$this->assertEquals([40, 0], [$result['count'], $result['bare']], 'quarante maisons posées');
		$this->assertTrue($result['looks'] > 30, 'elles ne se ressemblent pas, '.$result['looks'].' aspects');
		$this->assertEquals(0, $result['week'], 'aucune ne change quand le paysage a tiré autre chose avant elles');
		$this->assertEquals(0, $result['hidden'], 'ni quand l\'une d\'elles manque');
		$this->assertEquals(0, $result['moved'], 'ni quand le plan change de centre');
		$this->assertTrue($result['light'], 'un toit reçoit la même lumière en juin et en décembre');

	}

	/**
	 * Les arbres et les haies changeaient de place, d'essence et de taille avec la semaine : le paysage tirait à la suite, et l'enseigne de la
	 * structure, posée d'après la vue d'ouverture, en écartait à chaque fois d'autres. Un hangar posé en faisait autant à la réouverture.
	 */
	public function testATreeKeepsItsPlaceFromOneWeekToTheNext(): void {

		$result = $this->sown('
			// L\'enseigne de trois semaines, 92 m sur 11 de biais, sur le bois, sur le verger et sur la haie, à huit mètres d\'un de ses chênes,
			// puis quatre hangars, dans le bois, au départ de la haie et du ruisseau, sur un arbre isolé
			const board = (x, n) => { const u = { x: .77, n: .64 }; return [[-46, 0], [46, 0], [46, 11], [-46, 11]].map(([a, b]) => ({ x: x + u.x * a - u.n * b, n: n + u.n * a + u.x * b })); };
			// Avec les dix-neuf mètres devant elle que cache le plus haut des arbres
			const ahead = ([a, b, ...back]) => [a, b].map(({ x, n }) => ({ x: x + .64 * 19, n: n - .77 * 19 })).concat(back);
			const rings = [board(140, 20), board(-135, 60), board(11.1, -91.4)], sheds = [{ x: 150, n: 0 }, { x: -150, n: -107 }, { x: -150, n: -206 }, { x: -72, n: 96 }];
			// Les arbres dont une part, du pied à la cime, passe devant les lettres à la caméra d\'ouverture : un mètre de haut en cache 1,42 au sol
			const veiling = (L, ring) => L.kinds.filter(({ family }) => family === "tree").flatMap(({ geometry, items }) => items.filter(o => [0, .25, .5, .75, 1].some(part => {
				const lean = part * geometry.boundingBox.max.y * o.s * o.h * 1.42;
				return G.inside({ x: o.x - .64 * lean, n: o.n + .77 * lean }, ring);
			}))).length;
			const bare = await grow(null), weeks = await Promise.all(rings.map(ring => grow(ring))), built = await grow(null, { elements: sheds.map(p => ({ kit: "hangar", p })) });
			// La dernière avec ses lettres montées de quatre mètres
			const raised = await grow(rings[2], { raise: 4 });
			// Un plafond que le paysage atteint, puis trois haies lues à l\'IGN, chacune avec sa graine
			const tight = { ...CAPS, tree: 300, shrub: 1500, near: 250 }, full = [await grow(null, { caps: tight }), await grow(rings[0], { caps: tight })];
			const lines = Object.assign(land(1), { plan: { center: [0, 45] }, source: { divisions: { lng: 78, lat: 111 }, scale: 10000, tiles: [{ x: 0, y: 4995, features: [100, 500, 900].map(y => ["haie", 20, [100, y, 900, y]]) }] }, inside: () => true, region: () => 0 });
			run(lines.read());
			emit({
				seeds: new Set(lines.objects.map(o => o.seed)).size, full: { feet: full[0].feet.size, ...compare(...full, [ahead(rings[0])], 7.5) },
				planted: ["chene0", "masse", "sapin", "fruitier0", "fourre", "fourrecaduc", "cep", "saule0", "roseau", "herbe"].filter(name => bare.L[name].items.length === 0), feet: bare.feet.size,
				weeks: weeks.map((week, i) => compare(bare, week, [ahead(rings[i])], 7.5)), veiling: weeks.map(({ L }, i) => [bare.L, L].map(shown => veiling(shown, rings[i]))), under: weeks.map((week, i) => [...week.feet.keys()].filter(key => away(rings[i], place(key)) < 1.5).length),
				sheds: compare(bare, built, sheds.map(p => square(p.x, p.n, .01)), 20),
				front: [weeks[2], raised].map(({ L }) => [7, 13, 16].map(out => L.sign(11.1 + .64 * out, -91.4 - .77 * out, 10))), order: raised.order,
				graze: [bare, weeks[2]].map(({ L }) => [-8, 4, 9].map(out => L.grazes({ x: 11.1 + .64 * out, n: -91.4 - .77 * out })))
			});
		');

		$this->assertEquals([], $result['planted'], 'chaque sorte de l\'IGN plante ses arbres, '.$result['feet'].' pieds en tout');
		foreach($result['weeks'] as $week => $compared) {
			$this->assertEquals([0, 0], [$compared['moved'], $compared['changed']], 'enseigne '.($week + 1).' : aucun pied ne change de place, d\'essence ni de taille');
			$this->assertTrue($compared['hidden'] > 20, 'elle en cache '.$compared['hidden']);
			[$without, $with] = $result['veiling'][$week];
			$this->assertTrue($without > 0 and $with === 0, 'aucun arbre ne passe devant ses lettres : '.$with.', '.$without.' sans elle');
		}
		$this->assertEquals([0, 0, 0], $result['under'], 'rien ne pousse sous une enseigne, d\'un bout à l\'autre');
		$this->assertEquals([0, 0], [$result['sheds']['moved'], $result['sheds']['changed']], 'un hangar ne change que ses abords, à la réouverture aussi');
		$this->assertTrue($result['sheds']['hidden'] > 5, 'les quatre en écartent '.$result['sheds']['hidden']);
		$this->assertTrue($result['full']['feet'] < $result['feet'] and $result['full']['hidden'] > 20, 'au plafond, '.$result['full']['feet'].' pieds sont gardés');
		$this->assertEquals(0, $result['full']['moved'], 'et l\'enseigne n\'en fait pas revenir d\'autres au loin');
		$this->assertEquals(3, $result['seeds'], 'trois haies ont trois graines');
		[$front, $raised] = $result['front'];
		$this->assertTrue($front[1] === 0 and $front[2] > 1, 'dix mètres de haut cachent les lettres à treize mètres devant elles, pas à seize');
		$this->assertTrue($raised[0] === 0 and $raised[1] > 1, 'des lettres montées de quatre mètres, à sept mètres encore, plus à treize');
		$this->assertEquals(['bâtiments', 'enseigne', 'pancartes'], $result['order'], 'l\'enseigne cherche sa place une fois les bâtiments posés, et les pancartes une fois la sienne prise');
		$this->assertEquals([[TRUE, TRUE, TRUE], [FALSE, FALSE, TRUE]], $result['graze'], 'une bête reste à cinq mètres de l\'enseigne');

	}

	/**
	 * Un tirage commun à toute une colonne d'un verger, ou à toute une haie, y répète le même arbre.
	 */
	public function testEachFootHasItsOwnDraw(): void {

		$result = $this->sown('
			const { L } = await grow(null), hedge = [{ x: -200, n: -110 }, { x: 60, n: -95 }, { x: 210, n: -60 }];
			const sizes = (names, keep) => { const list = names.flatMap(name => L[name].items).filter(keep).map(o => o.s.toFixed(6)); return [list.length, new Set(list).size]; };
			emit({ orchard: sizes(["fruitier0"], () => true), hedge: sizes(["fourre", "fourrecaduc"], p => nearest([hedge], p).L < .1) });
		');

		foreach(['orchard' => 'le verger', 'hedge' => 'la haie'] as $case => $label) {
			[$feet, $sizes] = $result[$case];
			$this->assertTrue($feet > 60, $label.' a '.$feet.' pieds');
			$this->assertTrue($sizes > $feet * .95, $label.' en a de '.$sizes.' tailles');
		}

	}

	/**
	 * Un cours d'eau tracé, ou un étang de plus à l'IGN, changeait les roseaux et les saules de toutes les autres rives.
	 */
	public function testABankDoesNotChangeWithTheOthers(): void {

		$result = $this->sown('
			// Un tracé de quatre-vingts mètres qui part du ruisseau, le longe à six mètres et y revient, et un étang de trente à l\'autre bout
			const [from] = brook.slice(15), path = brook.slice(15, 20).map(({ x, n }, i) => ({ x, n: n + ((i % 4 === 0) ? 0 : 6) })), trace = path.map(p => ({ x: p.x - from.x, n: p.n - from.n })), pond = square(-190, 120, 15);
			const bare = await grow(null), after = { trace: await grow(null, { elements: [{ kit: "cours-eau", p: from, wide: 2, trace }] }), pond: await grow(null, { others: [{ kind: "eau", size: 0, island: 0, cuts: [], shut: [], seed: 5, points: pond }] }) };
			const reeds = ({ feet }, ring, room) => [...feet.keys()].filter(key => key.startsWith("roseau") && away(ring, place(key)) < room).length;
			const banks = [square(60, 215, 18), brook], feet = bare.L.roseau.items;
			emit({
				twice: feet.length - new Set(feet.map(({ x, n }) => x + " " + n)).size, shore: Math.max(...bare.L.saule0.items.map(o => nearest([brook], o).L)) - 1.25,
				reeds: banks.map(ring => reeds(bare, ring, 4)), willows: bare.L.saule0.items.length, trace: compare(bare, after.trace, [[...path, ...[...path].reverse()]], 30), pond: compare(bare, after.pond, [pond], 30), grown: reeds(after.pond, pond, 4)
			});
		');

		$this->assertTrue(min([...$result['reeds'], $result['willows']]) > 5, 'l\'étang, le ruisseau et leurs saules sont là : '.json_encode([$result['reeds'], $result['willows']]));
		$this->assertEquals(0, $result['twice'], 'aucun roseau ne pousse deux fois à la même place');
		$this->assertTrue($result['shore'] < 4, 'un saule se tient à '.round($result['shore'], 1).' m de l\'eau au plus');
		foreach(['trace' => 'un cours d\'eau tracé', 'pond' => 'un étang de plus'] as $case => $label) {
			$this->assertEquals([0, 0], [$result[$case]['moved'], $result[$case]['changed']], $label.' ne change aucun pied à plus de trente mètres');
			$this->assertTrue($result[$case]['hidden'] > 5, $label.' en change '.$result[$case]['hidden'].' à ses abords');
		}
		$this->assertTrue($result['grown'] > 5, 'l\'étang de plus a ses roseaux');

	}

	/**
	 * Deux îlots montrés côte à côte ont chacun leur ruisseau près de la coupe qui les sépare. Les roseaux de l'un ne la passent pas, et n'ôtent
	 * rien à ceux de l'autre.
	 */
	public function testABankStaysOnTheGroundOfItsIsland(): void {

		$result = $this->sown('
			// La coupe tombe aux deux tiers d\'une case de roseaux
			const FOLD = 100, stream = (x, island) => ({ kind: "ruisseau", size: 2.5, island, cuts: [], seed: 5, points: [{ x, n: -120 }, { x, n: 120 }] });
			const reeds = async (list, count = 2) => {
				const { L } = await grow(null, { only: list, ground: land(count, FOLD) });
				return L.roseau.items.filter(({ x }) => x > FOLD && x < FOLD + .75).map(({ x, n }) => x.toFixed(2) + " " + n.toFixed(2)).sort();
			};
			emit({ alone: await reeds([stream(FOLD - 1.95, 0)]), flat: (await reeds([stream(FOLD - 1.95, 0)], 1)).length, own: await reeds([stream(FOLD + 2.85, 1)]), both: await reeds([stream(FOLD - 3.15, 0), stream(FOLD + 2.85, 1)]) });
		');

		$this->assertTrue($result['flat'] > 5, 'sans coupe, '.$result['flat'].' roseaux du ruisseau poussent là');
		$this->assertEquals([], $result['alone'], 'aucun ne passe sur l\'îlot voisin');
		$this->assertTrue(count($result['own']) > 5, 'l\'îlot voisin a '.count($result['own']).' roseaux au bord de la coupe');
		$this->assertEquals($result['own'], $result['both'], 'et les garde tous quand un ruisseau longe la coupe de l\'autre côté');

	}

	/**
	 * Un chemin qui longe un étang écarte les roseaux qu'il touche, et eux seuls.
	 */
	public function testAPathAlongABankMovesNoOtherReed(): void {

		$result = $this->sown('
			// Un chemin de trois mètres autour de l\'étang, à trois mètres vingt : un roseau s\'en tient à soixante-dix centimètres
			const line = square(60, 215, 21.2), way = [...line, line[0]], bare = await grow(null), after = await grow(null, { others: [{ kind: "chemin", size: 3, island: 0, cuts: [], seed: 5, points: way }] });
			const alone = [[bare, after], [after, bare]].flatMap(([a, b]) => [...a.feet.keys()].filter(key => key.startsWith("roseau") && b.feet.has(key) === false)).map(key => nearest([way], place(key)).L);
			emit({ count: alone.length, far: Math.max(...alone) });
		');

		$this->assertTrue($result['count'] > 10, 'le chemin écarte '.$result['count'].' roseaux');
		$this->assertTrue($result['far'] < 1.5 + .7 + .1, 'le plus loin de lui est à '.round($result['far'], 2).' m de son milieu');

	}

	/**
	 * Au plafond, chaque arbre qu'un hangar écarte en faisait revenir un à l'autre bout du paysage pendant que l'utilisateur le posait.
	 */
	public function testAShedBringsBackNoTreeFarAway(): void {

		$result = $this->sown('
			const tight = { ...CAPS, tree: 300, shrub: 1500, near: 250 }, shed = { x: 150, n: 0 }, before = await grow(null, { caps: tight });
			const after = await grow(null, { caps: tight, elements: [{ kit: "hangar", p: shed }], former: before.L });
			emit({ all: (await grow(null)).feet.size, feet: before.feet.size, ...compare(before, after, [square(shed.x, shed.n, .01)], 20) });
		');

		$this->assertTrue($result['feet'] < $result['all'] * .8, 'le paysage est au plafond, '.$result['feet'].' pieds sur '.$result['all']);
		$this->assertTrue($result['hidden'] > 2, 'le hangar en écarte '.$result['hidden']);
		$this->assertEquals(0, $result['moved'], 'et aucun autre ne vient ni ne part');

	}

	/**
	 * La couronne d'un grand arbre passait devant les lettres de l'enseigne, et les fleurs venaient à leur pied.
	 */
	public function testNothingComesInFrontOfTheSign(): void {

		$result = $this->sown('
			// L\'enseigne au milieu d\'un pré. À 3, 5,2 et 8 m d\'elle, un arbre de deux mètres de couronne et un de sept
			const ring = [[100, -80], [111, -80], [111, 80], [100, 80]].map(([x, n]) => ({ x, n })), aways = [3, 5.2, 8];
			const trees = [3.5, 12.6].flatMap((size, k) => aways.map((d, i) => ({ kind: "arbre", size, points: [{ x: 111 + d, n: -60 + 40 * i + 20 * k }] })));
			const only = [...trees, { kind: "prairie", points: square(110, 0, 65) }].map((o, i) => ({ island: 0, cuts: [], seed: 7919 * (i + 3), size: 0, ...o }));
			const { L } = await grow(ring, { only }), kept = family => L.kinds.filter(kind => kind.family === family).flatMap(({ items }) => items);
			const shown = trees.map(({ points: [p] }) => kept("tree").some(o => Math.hypot(o.x - p.x, o.n - p.n) < .1)), flowers = kept("near").map(o => away(ring, o));
			emit({ small: shown.slice(0, 3), large: shown.slice(3), flowers: flowers.filter(d => d < 6).length, near: Math.min(...flowers) });
		');

		$this->assertEquals([FALSE, TRUE, TRUE], $result['small'], 'un petit arbre se tient à cinq mètres de l\'enseigne');
		$this->assertEquals([FALSE, FALSE, TRUE], $result['large'], 'un grand s\'en écarte de la largeur de sa couronne en plus');
		$this->assertTrue($result['flowers'] > 5, 'le pré fleurit jusqu\'à l\'enseigne');
		$this->assertTrue($result['near'] >= 1.5, 'la fleur la plus proche en est à '.round($result['near'], 2).' m');

	}

	/**
	 * Un bois couvre parfois des dizaines d'hectares : la page reprend la main pendant qu'il se sème.
	 */
	public function testAWoodIsSownInSlices(): void {

		$result = $this->sown('
			const slices = async half => (await grow(null, { only: [{ kind: "bois", size: 0, island: 0, cuts: [], seed: 7919, points: square(0, 300, half) }] })).slices;
			emit({ copse: await slices(20), wood: await slices(280) });
		');

		// Une place tous les six mètres soixante, une tranche toutes les deux mille
		$this->assertTrue($result['wood'] - $result['copse'] >= 3, 'trente hectares se sèment en '.$result['wood'].' tranches, un bosquet en '.$result['copse']);

	}

	/**
	 * Un pré long de cinq cents mètres restait nu jusqu'au bord de la structure, parce que son milieu en est loin.
	 */
	public function testALongMeadowFlowersNearThePlan(): void {

		$result = $this->sown('
			const { NEAR } = MapSceneLandscape, seen = {};
			for(const [side, turn] of Object.entries({ "est": ([x, n]) => ({ x, n }), "nord": ([x, n]) => ({ x: -n, n: x }), "ouest": ([x, n]) => ({ x: -x, n: -n }), "sud": ([x, n]) => ({ x: n, n: -x }) })) {
				const { L } = await grow(null, { only: [{ kind: "prairie", size: 0, island: 0, cuts: [], seed: 7919, points: [[60, -60], [560, -60], [560, 60], [60, 60]].map(turn) }] });
				const aways = L.kinds.filter(({ family }) => family === "near").flatMap(({ items }) => items.map(o => Math.hypot(o.x, o.n)));
				seen[side] = { close: aways.filter(d => d < NEAR / 2).length, count: aways.length, far: Math.max(...aways) };
			}
			emit({ near: NEAR, seen });
		');

		foreach($result['seen'] as $side => ['close' => $close, 'count' => $count, 'far' => $far]) {
			$this->assertTrue($close > 50, 'au '.$side.', '.$close.' fleurs et touffes près du plan');
			$this->assertTrue($count > $close and $far < $result['near'] and $far > $result['near'] - 6, 'et jusqu\'à '.round($far).' m, où elles s\'arrêtent');
		}

	}

	/**
	 * Le même pré perdait son troupeau, ou l'emmenait à l'autre bout.
	 */
	public function testALongMeadowKeepsItsHerdNearThePlan(): void {

		$result = $this->three('
			// Les cinq premières graines qui donnent un troupeau à un pré
			const seeds = Array.from({ length: 60 }, (_, seed) => seed).filter(seed => MapSceneCrops.random(seed)() <= .34).slice(0, 5), seen = {};
			for(const [side, turn] of Object.entries({ "est": ([x, n]) => ({ x, n }), "nord": ([x, n]) => ({ x: -n, n: x }), "ouest": ([x, n]) => ({ x: -x, n: -n }), "sud": ([x, n]) => ({ x: n, n: -x }) })) {
				const points = [[60, -60], [1100, -60], [1100, 60], [60, 60]].map(turn), box = MapSceneDecor.extent(points);
				seen[side] = [];
				for(const seed of seeds) {
					const leaf = { ground: "prairie", seed, points, cells: 1e5, x: (box.x0 + box.x1) / 2, n: (box.n0 + box.n1) / 2 };
					const L = await pasture(land(1), { source: { beasts: baked() }, free: () => true, shore: () => 1e3, leaves: [leaf] });
					L.leaf = (x, n) => (x > box.x0 && x < box.x1 && n > box.n0 && n < box.n1) ? leaf : null;
					run(L.gather()); run(L.release());
					seen[side].push(L.herd.beasts.length > 0 ? Math.round(Math.hypot(L.herd.beasts[0].x, L.herd.beasts[0].n)) : null);
				}
			}
			emit(seen);
		');

		foreach($result as $side => $first) {
			$this->assertEquals(5, count(array_filter($first)), 'au '.$side.', les cinq prés ont leur troupeau');
			$this->assertTrue(max($first) < 330, 'et le premier de chacun se tient à '.implode(', ', $first).' m du plan');
		}

	}

	/**
	 * L'enseigne cachait le bâtiment de l'IGN qu'elle traversait, ou celui qui la contenait. Le paysage montre le lieu tel qu'il est : c'est elle
	 * qui s'écarte (`SignTest::testTheSignStepsAsideInTheLandscape()`).
	 */
	public function testTheSignHidesNoBuilding(): void {

		$result = $this->hamlet('
			// Une longue maison que l\'enseigne traverse sans toucher un de ses angles, un hangar qui en contient une autre, une maison derrière
			const houses = [maison(rectangle(0, 0, 24, 7, 90), 5), maison(rectangle(90, 0, 70, 40, 15), 6), maison(rectangle(0, 20, 14, 9, 20), 5)];
			const show = sign => {
				const { L, hamlet, corps } = village(houses, { sign }), { SHADE } = MapSceneHamlet, { data } = hamlet.texture.image;
				const ink = (x, n) => data[(Math.floor((L.H - n) / (2 * L.H / SHADE)) * SHADE + Math.floor((x + L.H) / (2 * L.H / SHADE))) * 2 + 1];
				run(L.seedMatrices());
				// Tout ce qui place, taille et peint un corps ou une souche
				const drawn = [...corps.items, ...hamlet.cheminee.items].map(o => ({ ...o, hidden: undefined }));
				return { bodies: houses.map((_, of) => corps.items.filter(o => o.of === of && o.hidden === false).length), chimneys: hamlet.cheminee.items.filter(o => o.hidden === false).length, ink: [ink(0, 0) > 0, ink(90, 0) > 0, ink(0, 20) > 0], drawn };
			};
			emit({ bare: show(null), across: show({ footprint: rectangle(0, 3, 60, 12, 0) }), inside: show({ footprint: rectangle(90, 0, 40, 6, 0) }) });
		');

		['bare' => $bare] = $result;

		$this->assertTrue(min($bare['bodies']) > 0 and $bare['chimneys'] > 0, 'sans enseigne, les trois bâtiments et leurs cheminées sont là');
		$this->assertEquals([TRUE, TRUE, TRUE], $bare['ink'], 'avec leur ombre');

		foreach(['qui traverse une maison, une autre à ses pieds,' => $result['across'], 'qu\'un hangar contient' => $result['inside']] as $where => $signed) {
			$this->assertEquals([$bare['bodies'], $bare['chimneys'], $bare['ink']], [$signed['bodies'], $signed['chimneys'], $signed['ink']], 'une enseigne '.$where.' n\'en cache aucun');
			$this->assertEquals($bare['drawn'], $signed['drawn'], 'et n\'en change ni la place, ni la taille, ni les murs, ni le toit');
		}

	}

	public function testNoBuildingStandsOnTheBackdropBetweenTwoPlaces(): void {

		$result = $this->hamlet('
			// Le fond passe entre x = -6 et x = 6 : une maison au milieu, deux à cheval sur ses bords, deux sur la terre
			const houses = [-60, -8, 0, 9, 60].map(x => maison(rectangle(x, 0, 14, 9, 20), 5)), clear = x => Math.abs(x) > 6;
			const show = cut => { const { corps } = village(houses, { cut }); return houses.map((house, of) => corps.items.some(o => o.of === of)); };
			emit({ bare: show(null), cut: show({ clear }) });
		');

		$this->assertEquals(array_fill(0, 5, TRUE), $result['bare'], 'un seul lieu : les cinq maisons sont là');
		$this->assertEquals([TRUE, FALSE, FALSE, FALSE, TRUE], $result['cut'], 'ni maison sur le fond, ni demi-maison à son bord');

	}

	/**
	 * Une maison à cheval sur deux tuiles avait deux couleurs de mur et deux toits, un par morceau.
	 */
	public function testABuildingCutByATileIsOneBuilding(): void {

		$result = $this->tiled('
			const shapes = {
				droite: [box(-60, 300, 160, 90)], coin: [box(-70, -40, 150, 90)], equerre: [[[-80, 300], [90, 300], [90, 400], [20, 400], [20, 520], [-80, 520]]],
				cour: [[[-120, 300], [70, 300], [70, 380], [-40, 380], [-40, 440], [70, 440], [70, 520], [-120, 520]]], mitoyennes: [box(-60, 300, 160, 90), box(-60, 390, 160, 80)]
			};
			const seen = Object.fromEntries(Object.entries(shapes).map(([name, rings]) => {
				const [split, whole] = [true, false].map(tiled => {
					const objects = read(cut(rings.map(ring => ({ ring })), tiled)), { corps } = village(objects.map(o => ({ ...o, seed: 5 })));
					return { objects, count: objects.length, corners: objects.map(o => o.points.length).join(), area: objects.reduce((sum, o) => sum + G.area(o.points), 0), looks: corps.items.map(o => [o.x, o.n, o.s, o.sx].map(v => v.toFixed(0)).join() + JSON.stringify([o.wall, o.roof])).sort() };
				});
				return [name, { pieces: cut(rings.map(ring => ({ ring }))).flatMap(({ features }) => features).length, count: split.count, expected: whole.count, areas: whole.objects.map(o => Math.round(G.area(o.points))), off: Math.abs(split.area - whole.area), corners: [split.corners, whole.corners], alike: JSON.stringify(split.looks) === JSON.stringify(whole.looks) }];
			}));
			// L\'IGN donne un contour dans un sens ou dans l\'autre : ici, celui d\'un morceau sur deux tourne à rebours
			const backwards = tiles => tiles.map((tile, i) => ({ ...tile, features: tile.features.map(([kind, size, positions, building]) => [kind, size, (i % 2 === 0) ? positions : positions.map((_, k) => positions[positions.length - 2 - k + 2 * (k % 2)]), building]) }));
			const back = Object.fromEntries(Object.entries(shapes).map(([name, rings]) => [name, read(backwards(cut(rings.map(ring => ({ ring }))))).map(o => Math.round(G.area(o.points)))]));
			// Deux voisins de part et d\'autre du bord ne sont pas les deux moitiés d\'un seul : ni la même hauteur, ni le même usage, ni le même toit
			const beside = (first, second) => read([{ x: 0, y: 4996, features: [["maison", first[0], [9940, 300, 10000, 300, 10000, 390, 9940, 390], first[1]]] }, { x: 1, y: 4996, features: [["maison", second[0], [0, 300, 100, 300, 100, 390, 0, 390], second[1]]] }]).length;
			const strangers = { hauteur: beside([60], [45]), usage: beside([60, ["Résidentiel", 80, 1, 1]], [60, ["Agricole", 80, 1, 1]]), toit: beside([60, ["Résidentiel", 80, 1, 1]], [60, ["Résidentiel", 95, 1, 1]]), aucune: beside([60, ["Résidentiel", 80, 1, 1]], [60, ["Résidentiel", 80, 1, 1]]) };
			emit({ seen, back, strangers });
		');

		foreach(['droite' => 2, 'coin' => 4, 'equerre' => 2, 'cour' => 2, 'mitoyennes' => 4] as $shape => $pieces) {
			$seen = $result['seen'][$shape];
			$this->assertEquals($pieces, $seen['pieces'], $shape.' : les tuiles en font '.$pieces.' morceaux');
			$this->assertEquals($seen['expected'], $seen['count'], $shape.' : le paysage en refait le compte');
			$this->assertTrue($seen['off'] < .5, $shape.' : à la même surface, '.round($seen['off'], 2).' m² près');
			$this->assertEquals($seen['corners'][1], $seen['corners'][0], $shape.' : sans angle de plus à la couture');
			$this->assertTrue($seen['alike'], $shape.' : mêmes corps, mêmes murs et mêmes toits que sans tuile');
			$this->assertEquals($seen['areas'], $result['back'][$shape], $shape.' : le même bâtiment quand un morceau tourne à rebours');
		}
		$this->assertEquals(['hauteur' => 2, 'usage' => 2, 'toit' => 2, 'aucune' => 1], $result['strangers'], 'deux voisins que leur hauteur, leur usage ou leur toit distingue restent deux');

	}

	/**
	 * Un champ à cheval sur deux tuiles montrait deux sens de rangs, deux tons et une moitié fauchée, un par morceau, et les rangs d'un
	 * morceau suivaient parfois le bord de la tuile.
	 */
	public function testAParcelCutByATileIsOneParcel(): void {

		$result = $this->tiled('
			const shapes = {
				// Le bord de la tuile y est plus long que chacun de ses côtés
				biais: slanted(0, 1500, 900, 600, 110), coin: slanted(100, 50, 1500, 900, 30),
				// Deux avancées que la coupe relie par le bord
				avancees: [[-300, 200], [400, 200], [400, 300], [-100, 300], [-100, 500], [400, 500], [400, 600], [-300, 600]],
				// L\'angle du bord y est à moins d\'un mètre de la ligne qui le remplace, et la tuile de droite l\'a perdu
				simplifiee: [[-300, 250], [0, 300], [6, 295], [400, 200], [400, 600], [-300, 600]]
			};
			const lost = tiles => tiles.map(tile => ({ ...tile, features: tile.features.map(([kind, size, positions]) => [kind, size, (tile.x === 0) ? positions : positions.filter((_, i) => (positions[i - i % 2] === 0 && positions[i - i % 2 + 1] === 300) === false)]) }));
			const look = ({ leaves }) => leaves.map(({ kind, points, angle }) => ({ kind, angle, area: G.area(points) }));
			const seen = Object.fromEntries(Object.entries(shapes).map(([name, ring]) => {
				const tiles = cut([{ ring, kind: "fauche", size: 0 }]), [split, whole] = [(name === "simplifiee") ? lost(tiles) : tiles, cut([{ ring, kind: "fauche", size: 0 }], false)].map(tiles => look(fields(tiles)));
				return [name, { pieces: tiles.flatMap(({ features }) => features).length, count: split.length, turn: Math.abs(Math.sin(split[0].angle - whole[0].angle)), off: Math.abs(split[0].area / whole[0].area - 1) }];
			}));
			// Le même champ là où la tuile de droite n\'a pas été lue
			const [alone] = look(fields(cut([{ ring: shapes.biais, kind: "fauche", size: 0 }]).filter(({ x }) => x === 0)));
			// Le même verger au registre et à la BD TOPO, à un mètre près, et deux cultures de part et d\'autre du bord
			const doubled = look(fields(cut([box(-100, 990, 700, 900), box(-600, 1000, 700, 900)].map(ring => ({ ring, kind: "verger", size: 0 })))));
			const beside = look(fields(cut([{ ring: box(-500, 300, 500, 400), kind: "ble", size: 0 }, { ring: box(0, 300, 500, 400), kind: "mais", size: 0 }])));
			// Un pré qui fait le tour du coin des quatre tuiles : ce qu\'il entoure n\'est pas une seconde parcelle
			const ringed = look(fields([[0, 4995, 1], [1, 4995, 0], [0, 4996, 1], [1, 4996, 0]].map(([x, y, west]) => { const at = v => west ? 10000 - v : v, up = v => (y === 4995) ? 10000 - v : v; return { x, y, features: [["fauche", 0, [[0, 300], [300, 300], [300, 0], [600, 0], [600, 600], [0, 600]].flatMap(([a, b]) => [at(a), up(b)])]] }; })));
			// Un bois de dix-huit cents mètres de côté, dont aucun angle n\'est dans le paysage
			const { L } = fields(cut([{ ring: box(-9000, -9000, 18000, 18000), kind: "bois", size: 0 }]));
			// Un triangle au nord-ouest du paysage, dont seule l\'emprise y entre
			const { L: bare } = fields(cut([{ ring: [[-7000, 5800], [-6400, 5800], [-5600, 6600]], kind: "ble", size: 0 }]));
			emit({ seen, outside: bare.leaf(0, 0).kind, alone: alone.angle * 180 / Math.PI, doubled: doubled.map(({ area }) => area), ringed: ringed.map(({ area }) => area), beside: beside.map(({ kind }) => kind).sort(), around: L.leaf(0, 0).kind });
		');

		foreach(['biais' => 2, 'coin' => 4, 'avancees' => 2, 'simplifiee' => 2] as $shape => $pieces) {
			$seen = $result['seen'][$shape];
			$this->assertEquals([$pieces, 1], [$seen['pieces'], $seen['count']], $shape.' : les '.$pieces.' morceaux font une seule parcelle, donc un ton et une fauche');
			$this->assertTrue($seen['turn'] < .01, $shape.' : ses rangs ont le sens qu\'ils auraient sans tuile');
			$this->assertTrue($seen['off'] < .01, $shape.' : et elle garde sa surface, à '.round($seen['off'] * 100, 2).' % près');
		}
		$this->assertTrue(abs($result['alone'] - 110) < 1 or abs($result['alone'] + 70) < 1, 'au bout de la donnée, les rangs suivent un vrai côté, à '.round($result['alone']).' degrés');
		$this->assertEquals(2, count($result['doubled']), 'deux vergers presque confondus restent deux');
		foreach($result['doubled'] as $area) {
			$this->assertTrue(abs($area / 6300 - 1) < .02, 'et chacun se recoud à sa moitié, '.round($area).' m² pour 6 300');
		}
		$this->assertTrue(count($result['ringed']) === 1 and abs($result['ringed'][0] / 14400 - 1) < .02, 'un pré qui se referme sur lui-même est une parcelle, '.json_encode($result['ringed']));
		$this->assertEquals(['ble', 'mais'], $result['beside'], 'deux cultures qui se touchent au bord restent deux');
		$this->assertEquals('bois', $result['around'], 'un bois qui entoure tout le paysage y reste');
		$this->assertEquals('prairie', $result['outside'], 'un champ qui passe à côté n\'y peint rien');

	}

	/**
	 * Une parcelle que deux tuiles se partagent en deux bouts garde les deux, et deux champs de même culture qui se touchent d'un vingtième
	 * de leur bord restent deux. Une tuile arrive parfois un jour après sa voisine : le champ montre déjà le ton et la fauche qu'il gardera.
	 */
	public function testSewingAParcelLosesNoPartAndJoinsNoNeighbour(): void {

		$result = $this->tiled('
			const look = tiles => fields(tiles).leaves.map(({ tone, pick, angle, points }) => ({ look: tone + " " + pick, turn: Math.round(angle * 180 / Math.PI), area: Math.round(G.area(points)) }));
			const field = ring => ({ ring, kind: "fauche", size: 0 }), north = tiles => tiles.filter(({ y }) => y === 4996);
			// Deux bras de part et d\'autre du bord, réunis par un pied dont la tuile n\'a pas été lue
			const arms = field([[-600, -300], [600, -300], [600, 700], [-100, 700], [-100, 600], [400, 600], [400, -100], [-400, -100], [-400, 200], [100, 200], [100, 300], [-600, 300]]);
			// Un champ aux trois quarts dans une tuile, celle de gauche puis celle de droite : sans l\'autre tuile, puis avec elle
			const early = [-900, -300].map((x, i) => { const tiles = cut([field(box(x, 300, 1200, 400))]); return [tiles.filter(tile => tile.x === i), tiles].map(list => look(list)[0].look); });
			emit({
				arms: look(north(cut([arms]))).map(({ area }) => area).sort((a, b) => a - b), kin: look(cut([field(box(-500, 300, 500, 400)), field(box(0, 680, 500, 400))])).map(({ area }) => area), early,
				// Un rectangle tourné de trente degrés, dont la donnée s\'arrête au milieu : le bord y est son plus long côté, par quelque angle que
				// l\'IGN commence son contour
				turn: [0, 1, 2, 3].flatMap(k => { const ring = slanted(-300, 0, 1500, 900, 30); return look(north(cut([field([...ring.slice(k), ...ring.slice(0, k)])]))).map(({ turn }) => (turn + 180) % 180); })
			});
		');

		$this->assertEquals(2, count($result['arms']), 'les deux bras sont là');
		foreach([1100, 1900] as $i => $area) {
			$this->assertTrue(abs($result['arms'][$i] / $area - 1) < .02, 'un bras de '.$result['arms'][$i].' m² pour '.$area);
		}
		$this->assertEquals(2, count($result['kin']), 'deux champs de même culture restent deux');
		foreach($result['early'] as $i => [$before, $after]) {
			$this->assertEquals($after, $before, 'la part '.['de gauche', 'de droite'][$i].' avait déjà le ton et la fauche du champ');
		}
		$this->assertEquals([30, 30, 30, 30], $result['turn'], 'recousu, un champ coupé par la fin de la donnée garde ses rangs le long d\'un vrai côté');

	}

	/**
	 * Une grande parcelle couvre des hectares de la carte du sol : la page reprend la main après chacune.
	 */
	public function testTheGroundIsPaintedInSlices(): void {

		$result = $this->tiled('
			const slices = count => [...landscape(cut(Array.from({ length: count }, (_, i) => ({ ring: box(100 + 60 * i, 100, 4000, 4000), kind: "ble", size: 0 })))).raster()].length;
			emit([0, 6].map(slices));
		');

		$this->assertEquals($result[0] + 18, $result[1], 'six champs de seize hectares et de sept cents rangées font dix-huit tranches de plus');

	}

	/**
	 * Une parcelle de plus, peinte avant les autres parce qu'elle est la plus grande, changeait leur ton et leur fauche.
	 */
	public function testAParcelKeepsItsToneWhenAnotherIsAdded(): void {

		$result = $this->tiled('
			const list = Array.from({ length: 12 }, (_, i) => ({ ring: box(200 + i % 4 * 700, 200 + Math.floor(i / 4) * 700, 500, 400), kind: "fauche", size: 0 }));
			const tones = list => fields(cut(list)).leaves.map(({ x, n, tone, pick }) => [Math.round(x) + " " + Math.round(n), tone + " " + pick]);
			const alone = new Map(tones(list)), after = tones([{ ring: box(200, 2600, 900, 900), kind: "fauche", size: 0 }, ...list]);
			emit({ count: after.length, held: after.filter(([place]) => alone.has(place)).length, same: after.filter(([place, look]) => alone.get(place) === look).length, looks: new Set(alone.values()).size });
		');

		$this->assertEquals([13, 12], [$result['count'], $result['held']], 'les douze parcelles sont là, et la treizième');
		$this->assertEquals(12, $result['same'], 'aucune des douze ne change de ton ni de fauche');
		$this->assertEquals(12, $result['looks'], 'et chacune a les siens');

	}

	/**
	 * La base rend les tuiles et l'IGN leurs objets dans un ordre qui n'est promis nulle part : deux parcelles qui se recouvrent ou deux
	 * ruisseaux qui se rejoignent se départageaient à leur rang.
	 */
	public function testTheOrderOfTheTilesChangesNothing(): void {

		$result = $this->tiled('
			// Un bois de la BD TOPO sur un verger du registre, deux blés l\'un sur l\'autre, un champ et une maison que le bord coupe,
			// une sapinière dans un bois, un maïs et un tournesol au même contour, dont le premier point est à la même place qu\'un des blés, une
			// vigne sous un bois, deux ruisseaux et une haie
			const list = [
				[box(50, 50, 800, 800), "bois"], [box(100, 100, 800, 800), "verger"], [box(-2000, 1000, 900, 600), "ble"], [box(-1600, 1200, 900, 600), "ble"], [slanted(0, -1500, 1200, 600, 20), "fauche"], [box(-70, -340, 150, 90), "maison"],
				[box(-3000, 3000, 900, 900), "bois"], [box(-3050, 2950, 400, 400), "conifere"],
				[box(-2000, 2600, 500, 300), "mais"], [box(-2000, 2600, 500, 300), "tournesol"], [box(3000, 100, 700, 700), "bois"], [box(3050, 150, 400, 400), "vigne"]
			].map(([ring, kind]) => ({ ring, kind, size: 0 }));
			const tiles = cut(list), lines = [["ruisseau", 25, [2000, 2000, 2600, 2300, 3000, 2900]], ["ruisseau", 25, [2600, 2300, 3400, 2200]], ["haie", 20, [1200, 300, 1900, 900]]];
			tiles[3].features.push(...lines);
			const orders = {
				envers: list => [...list].reverse(), decale: list => [...list.slice(1), ...list.slice(0, 1)], paires: list => list.flatMap((v, i) => (i % 2 === 0) ? [list[i + 1], v].filter(v => v !== undefined) : [])
			};
			const look = tiles => { const { L, leaves } = fields(tiles); return { objects: JSON.stringify(L.objects), count: L.objects.length, leaves: leaves.length, over: L.leaf(40, 40).kind, firs: L.leaf(-285, 315).kind, vine: L.leaf(325, 35).kind, wheat: L.leaf(-140, 140).seed }; }, first = look(tiles);
			emit({ first, others: Object.values(orders).map(order => look(order(tiles.map(tile => ({ ...tile, features: order(tile.features) }))))) });
		');

		['first' => $first] = $result;

		$this->assertEquals([15, 9], [$first['count'], $first['leaves']], 'quinze objets, dont neuf parcelles qui se voient');
		$this->assertEquals(['bois', 'bois'], [$first['over'], $first['vine']], 'le bois de la BD TOPO couvre le verger et la vigne du registre');
		$this->assertEquals('conifere', $first['firs'], 'la sapinière se voit dans le bois');
		$this->assertEquals([$first, $first, $first], $result['others'], 'dans un autre ordre, les mêmes objets, au même rang, sur les mêmes sols');

	}

	/**
	 * L'IGN donne le mur d'une maison et le bord de sa rue à un ou deux mètres près : des maisons se tenaient sur la chaussée. Le mur qui y
	 * entre recule jusqu'au bord, et un bâtiment que la route traverse garde sa place, faute de savoir lequel des deux se trompe. Un corps trop
	 * étroit pour y perdre sa moitié y restait : il recule entier, sauf dans son voisin.
	 */
	public function testAWallStopsAtTheEdgeOfTheRoad(): void {

		$result = $this->hamlet('
			// Une route le long de l\'axe est-ouest, large de quatre mètres. Un mur peut la longer ou la prendre de biais
			const lane = (x, n) => Math.abs(n) - 2, shown = (house, others = [], roads = lane) => { const { corps } = village([house, ...others].map(ring => maison(ring)), { lane: roads }), at = corners(corps, corps.items.findIndex(o => o.of === 0)); return { bite: Math.min(...at.map(p => lane(p.x, p.n))), area: G.area(at), far: Math.max(...at.map(p => p.n)) }; };
			emit({
				along: shown(rectangle(0, 5.5, 12, 9, 0)), gable: shown(rectangle(0, 7, 12, 9, 90)), slanted: shown(rectangle(0, 6.5, 12, 9, 8)), narrow: shown(rectangle(0, 2.4, 8, 2, 0)),
				clear: shown(rectangle(0, 12, 12, 9, 0)), crossed: shown(rectangle(0, 3, 12, 9, 0)),
				thin: shown(rectangle(0, 1.9, 21, 4, 0)), blocked: shown(rectangle(0, 1.9, 21, 4, 0), [rectangle(0, 8.2, 21, 8, 0)]),
				// Une seconde route sept mètres plus loin : reculer de l\'une fait entrer dans l\'autre
				between: shown(rectangle(0, 2.2, 21, 4, 0), [], (x, n) => Math.min(lane(x, n), lane(x, n - 7)))
			});
		');

		foreach(['along' => 'par son long mur', 'gable' => 'par son pignon', 'slanted' => 'de biais', 'narrow' => 'un appentis de deux mètres'] as $case => $label) {
			$this->assertTrue($result[$case]['bite'] > 0, $label.', le mur s\'arrête à '.round($result[$case]['bite'], 2).' m de la chaussée');
		}
		$this->assertTrue($result['thin']['bite'] > 0 and $result['thin']['area'] > 75, 'un corps de quatre mètres recule entier, à '.round($result['thin']['bite'], 2).' m de la chaussée et sur '.round($result['thin']['area']).' m²');
		$this->assertTrue($result['blocked']['far'] < 4.1, 'il ne recule pas dans son voisin');
		$this->assertTrue($result['between']['area'] > 82 and round($result['between']['far'], 1) === 4.2, 'entre deux routes, il garde sa place plutôt que de reculer de plus de trois mètres');
		$this->assertEquals([10.0, 13.0, 3.4], [round($result['along']['far'], 1), round($result['gable']['far'], 1), round($result['narrow']['far'], 1)], 'le mur d\'en face ne bouge pas');
		$this->assertTrue(min($result['clear']['area'], $result['crossed']['area']) > 105, 'loin de la route, ou en travers d\'elle, une maison garde les 108 m² de son contour, ici '.round($result['clear']['area']).' et '.round($result['crossed']['area']));

	}

	/**
	 * Une haie, un verger ou un arbre que l'IGN donne contre une maison poussait à travers son toit, et l'herbe d'un pré dans ses murs.
	 */
	public function testNothingGrowsThroughARoof(): void {

		$result = $this->hamlet('
			// Une maison au milieu d\'un verger, d\'un bocage puis d\'un bois, une haie qui la traverse et un arbre du registre dans sa cour
			const house = rectangle(0, 0, 14, 9, 20), square = points([-60, -60], [60, -60], [60, 60], [-60, 60]);
			const sown = kind => {
				const { L } = village([]), feet = [], sow = (x, n) => feet.push({ x, n }), leaf = { id: 1, kind, points: square, cells: 900, x: 0, n: 0, angle: 0, pick: 0 };
				Object.assign(L, {
					objects: [{ ...maison(house), seed: 1 }, { kind: "haie", size: 3, island: 0, points: points([-50, 2], [50, 2]) }, { kind: "arbre", size: 7, island: 0, points: points([3, 1]) }],
					leaves: [leaf], leaf: () => leaf, rivers: [], shore: () => 500, inside: () => true, mine: () => true, noise: () => .7, lakes: [],
					add: (k, ...rest) => k ? MapSceneLandscape.prototype.add.call(L, k, ...rest) : (sow(...rest), null), plant: (name, x, n) => sow(x, n), thicket: sow, stand: (k, x, n) => sow(x, n)
				});
				run(L.sow());
				const { bodies: [body] } = L.hamlet;
				return { feet: feet.length, near: Math.min(...feet.map(({ x, n }) => { const dx = x - body.x, dn = n - body.n; return Math.max(Math.abs(dx * body.u.x + dn * body.u.n) - body.length / 2, Math.abs(dn * body.u.x - dx * body.u.n) - body.width / 2); })) };
			};
			emit({ verger: sown("verger"), bocage: sown("bocage"), chenaie: sown("bois"), meadow: sown("prairie") });
		');

		['meadow' => $meadow] = $result;
		unset($result['meadow']);

		$this->assertTrue($meadow['feet'] > 500 and $meadow['near'] > .4 and $meadow['near'] < 1, 'les fleurs d\'un pré viennent jusqu\'à '.round($meadow['near'], 2).' m du mur');

		foreach($result as $kind => $sown) {
			$this->assertTrue($sown['feet'] > 20, $kind.' : '.$sown['feet'].' pieds plantés');
			$this->assertTrue($sown['near'] > 2, $kind.' : le plus proche du mur en est à '.round($sown['near'], 2).' m');
		}

	}

	/**
	 * L'usage, la hauteur du toit, la couverture et les étages que l'IGN donne d'un bâtiment passent avant ce que la scène en suppose, et une
	 * valeur absente, inconnue ou qui ne va pas avec ses murs laisse la règle générale.
	 */
	public function testABuildingFollowsWhatTheIgnKnowsOfIt(): void {

		$result = $this->hamlet('
			const seen = (building, points = rectangle(0, 0, 16, 10, 0), size = 8) => {
				const { corps } = village([{ ...maison(points, size), building }]), { form, roof } = corps.items[0];
				return { rise: +form[0].toFixed(2), use: form[1], floors: (form[2] >> 15) & 7, cover: Math.floor(roof[3]) };
			};
			const rule = seen(undefined), large = rectangle(0, 0, 24, 14, 0), small = rectangle(0, 0, 8, 6, 0);
			// Deux maisons mitoyennes, dont l\'IGN ne connait que la couverture de la plus petite, puis de chacune
			const covers = (...known) => village([[0, 16], [13, 10]].map(([x, length], i) => ({ ...maison(rectangle(x, 0, length, 10, 0), 6), building: [null, 0, known[i], 0] }))).corps.items.map(o => Math.floor(o.roof[3]));
			// La tuile telle que la base la garde, un bâtiment avec son quatrième élément et un sans
			const L = land(1);
			Object.assign(L, { plan: { center: [0, 45] }, source: { divisions: { lng: 78, lat: 111 }, scale: 10000, tiles: [{ x: 0, y: 4995, features: [["maison", 60, [100, 100, 300, 100, 300, 200], ["annexe", 12, null, 0]], ["maison", 60, [100, 100, 300, 100, 300, 200]]] }] }, inside: () => true, region: () => 0 });
			run(L.read());

			emit({
				rule,
				full: seen(["logement", 21, "ardoise", 2]), empty: seen([null, 0, null, 0]), unknown: seen(["chateau", 0, "chaume", 0]),
				odd: [seen([null, 3, null, 9]), seen([null, 95, null, 0])],
				uses: [undefined, ["logement"], ["activite"]].map(building => seen(building, large).use), smalls: [undefined, ["annexe"], ["agricole"]].map(building => seen(building, small, 3).use), barn: seen(["agricole"]).use,
				covers: [covers(null, "ardoise"), covers("zinc", "tuile")],
				read: L.objects.map(o => o.building ?? null)
			});
		');

		$this->assertEquals([2.5, 3, 0], [round($result['rule']['rise'], 1), $result['rule']['floors'], $result['rule']['cover']], 'sans l\'IGN, un toit de 2,5 m, trois étages et de la tuile');
		$this->assertEquals([2.1, 2, 1], [round($result['full']['rise'], 1), $result['full']['floors'], $result['full']['cover']], 'le toit de 2,1 m, les deux étages et l\'ardoise que l\'IGN donne');
		$this->assertEquals([$result['rule'], $result['rule']], [$result['empty'], $result['unknown']], 'une valeur absente ou inconnue laisse la règle générale');
		$this->assertEquals([$result['rule']['rise'], $result['rule']['rise']], array_column($result['odd'], 'rise'), 'un toit presque plat ou plus raide qu\'une flèche n\'est pas celui d\'une maison');
		$this->assertEquals(3, $result['odd'][0]['floors'], 'neuf étages ne tiennent pas dans huit mètres de mur');
		$this->assertEquals([[2, 1, 3], [1, 0, 0], 2], [$result['uses'], $result['smalls'], $result['barn']], 'l\'usage départage la grange, le logement et l\'atelier, puis la maison et l\'abri');
		$this->assertEquals([[1, 1], [2, 2]], $result['covers'], 'deux maisons mitoyennes gardent une même couverture, la première connue du plus grand au plus petit');
		$this->assertEquals([['annexe', 12, NULL, 0], NULL], $result['read'], 'la tuile rend le quatrième élément d\'un bâtiment, et se lit sans lui');

	}

	/**
	 * Une maison étroite prenait un toit à un seul pan contre un bout de voisin que la découpe n'avait pas gardé : une moitié de maison, seule.
	 */
	public function testALeanToHasAWallBehindIt(): void {

		$result = $this->hamlet('
			// Un corps de vingt mètres et un muret d\'un mètre vingt qui en part vers le nord, trop mince pour faire une aile
			const big = maison(points([0, 0], [20, 0], [20, 10], [1.2, 10], [1.2, 20], [0, 20]), 8), roof = (...list) => village([big, ...list]).corps.items.filter(o => o.of === 1).map(o => o.roof[3] % 1 >= .5);
			emit({ wall: roof(maison(rectangle(-2, 5, 4, 7, 0), 4)), gone: roof(maison(rectangle(-2, 15, 4, 7, 0), 4)) });
		');

		$this->assertEquals([TRUE], $result['wall'], 'contre le grand corps, elle s\'y adosse d\'un seul pan');
		$this->assertEquals([FALSE], $result['gone'], 'contre le muret, elle garde ses deux pans');

	}

	/**
	 * Le toit d'un appentis monte vers le mur qui le porte, et son ombre s'allonge de ce côté : lu à l'envers, il couvrait les fenêtres
	 * qu'il laisse libres, et l'ombre partait de son bord bas.
	 */
	public function testALeanToRisesTowardsItsWall(): void {

		$result = $this->hamlet('
			// Un corps bas de cinq mètres et demi de profondeur, contre le mur ouest d\'un corps deux fois plus haut, le soleil au sud
			const { hamlet, L } = village([maison(rectangle(10, 0, 20, 10, 0), 8), maison(rectangle(-2.75, 0, 5.5, 7, 0), 4)], { sun: new THREE.Vector3(0, 1, 1) });
			const S = MapSceneHamlet.SHADE, px = 2 * L.H / S, dark = (x, n) => hamlet.texture.image.data[(Math.floor((L.H - n) / px) * S + Math.floor((x + L.H) / px)) * 2] > 128;
			// La hauteur du toit, et jusqu\'où son ombre va vers le nord, près du mur puis au bord libre
			const reach = x => { let n = 3; while(dark(x, n) && n < 40) n += px / 4; return n; };
			emit({ lean: hamlet.bodies.filter(body => body.lean).length, roof: [-.9, -4.6].map(x => hamlet.covered({ x, n: 0 })), shadow: [-.9, -4.6].map(reach) });
		');

		$this->assertEquals(1, $result['lean'], 'le corps bas s\'adosse au plus haut');
		$this->assertTrue($result['roof'][0] - $result['roof'][1] > 1, 'son toit monte de '.round($result['roof'][0] - $result['roof'][1], 1).' m vers le mur');
		$this->assertTrue($result['shadow'][0] - $result['shadow'][1] > .6, 'son ombre va '.round($result['shadow'][0] - $result['shadow'][1], 1).' m plus loin près du mur');

	}

	/**
	 * Une ouverture ne se peint que sur un mur libre : ni derrière une annexe, ni sous le terrain qui monte.
	 */
	public function testNothingCutsAnOpening(): void {

		$result = $this->hamlet('
			// Une maison de vingt mètres d\'est en ouest, seule, puis une annexe basse devant la moitié ouest de sa façade sud, puis un talus au nord
			const house = rectangle(0, 0, 20, 8, 0), annex = rectangle(-6, -6, 8, 4, 0);
			// Les travées ouvertes au rez-de-chaussée d\'un côté, chacune par la place de son milieu le long du mur
			const open = ({ corps, hamlet }, out) => {
				const body = hamlet.bodies.find(b => b.item === corps.items.find(o => o.of === 0 && o.s > 15)), i = MapSceneHamlet.sides(body).findIndex(side => Math.hypot(side.out.x - out.x, side.out.n - out.n) < .01), side = MapSceneHamlet.sides(body)[i], { bays } = MapSceneHamlet.openings(body, i, false);
				return Array.from({ length: bays }, (_, bay) => bay).filter(bay => Math.floor(body.item.open[i] / 2 ** bay) % 2 === 1).map(bay => Math.round(side.at((bay + .5) / bays - .5, 0).x));
			};
			const door = ({ corps }) => corps.items.find(o => o.s > 15).form[2] % 8;
			const south = { x: 0, n: -1 }, north = { x: 0, n: 1 }, alone = [], shaded = [], buried = [], doors = [];
			// Le tirage laisse des travées fermées : quarante maisons disent ce qui peut s\'ouvrir
			for(let k = 0; k < 40; k++) {
				const free = village([maison(house)], { seed: k }), behind = village([maison(house), maison(annex)], { seed: k }), slope = village([maison(house)], { seed: k, ground: (x, n) => n > 0 ? 2.4 : 0 });
				alone.push(...open(free, south)); shaded.push(...open(behind, south)); buried.push(...open(slope, north)); doors.push(door(free), door(behind), door(slope));
			}
			emit({ alone: [Math.min(...alone), Math.max(...alone)], shaded: Math.min(...shaded), buried: buried.length, doors: doors.filter(side => side > 3).length, houses: doors.length });
		');

		$this->assertTrue($result['alone'][0] < -7 and $result['alone'][1] > 7, 'une maison seule s\'ouvre d\'un bout à l\'autre de sa façade');
		$this->assertTrue($result['shaded'] >= -1, 'rien ne s\'ouvre derrière l\'annexe, qui couvre la façade jusqu\'à deux mètres à l\'ouest de son milieu');
		$this->assertEquals(0, $result['buried'], 'rien ne s\'ouvre au rez-de-chaussée sous un talus');
		$this->assertEquals([120, 0], [$result['houses'], $result['doors']], 'chacune des maisons a sa porte');

	}

	/**
	 * Un pignon qui porte une lucarne perdait sa porte, ou l'ouvrait à la travée voisine : le nuanceur arrondissait un masque trop grand pour
	 * garder un demi. La ligne qui le lit se joue ici telle quelle, sur des nombres arrondis comme ceux de la carte graphique.
	 */
	public function testTheShaderReadsEveryOpening(): void {

		$result = $this->hamlet('
			const { hamlet, corps } = village(Array.from({ length: 30 }, (_, i) => maison(rectangle(i % 6 * 40 - 100, Math.floor(i / 6) * 40, 14, 9, i * 7), 5.5)));
			const shader = { uniforms: {}, vertexShader: "#include <begin_vertex>", fragmentShader: "#include <clipping_planes_fragment>\n#include <emissivemap_fragment>" };
			corps.material.onBeforeCompile(shader);

			const decode = new Function("vOpen", "side", "int", "return " + shader.fragmentShader.match(/mask = (.+);/)[1]);
			const read = ([x, y, z, w], side) => decode({ x, y, z, w }, side, value => Math.trunc(Math.fround(value)));
			const masks = hamlet.bodies.flatMap(body => body.item.open.map((mask, side) => ({ mask, read: read(body.item.open, side) })));
			emit({ wrong: masks.filter(({ mask, read }) => mask !== read).length, dormers: masks.filter(({ mask }) => mask > 2 ** 23 && mask % 2 === 1).length });
		');

		$this->assertTrue($result['dormers'] > 5, $result['dormers'].' pignons portent une lucarne et une première travée ouverte');
		$this->assertEquals(0, $result['wrong'], 'le nuanceur ouvre les travées que la scène a choisies, et elles seules');

	}

	/**
	 * Les nuanceurs des murs et du sol appellent un tirage écrit dans `scene.js`. L'un d'eux qui l'appelle sans le porter ne se compile plus, et
	 * tous les bâtiments, ou tout le sol, manquent à l'écran.
	 */
	public function testEveryShaderCarriesTheHashItCalls(): void {

		$result = $this->hamlet('
			const { L, corps } = village([maison(rectangle(0, 0, 10, 10, 0), 6)]), soil = L.s.materials.ground;
			const zones = { grassSteps: { value: [1, 2] }, grassRatio: { value: [1, 2] }, grassMask: { value: 0 }, grassBox: { value: 0 } };
			// Le sol passe par les mêmes mains que dans la scène : le grain de l\'herbe, le pré, puis le paysage
			MapScene.grassTexture(soil, { value: 1 }, zones);
			MapScene.meadowTexture(soil, {});
			L.ground();

			// Chaque tirage appelé, et s\'il est défini une seule fois, avant son premier appel
			const hashes = material => {
				const shader = { uniforms: {}, vertexShader: "#include <begin_vertex>\n#include <project_vertex>", fragmentShader: "#include <clipping_planes_fragment>\n#include <color_fragment>\n#include <emissivemap_fragment>" };
				material.onBeforeCompile(shader, null);
				const text = shader.fragmentShader, names = [...new Set(text.match(/\b\w*Hash(?=\()/g))];
				return Object.fromEntries(names.map(name => [name, text.split("float " + name + "(vec2 p) {").length === 2 && text.indexOf("float " + name + "(") < text.search(new RegExp("(?<!float )\\\\b" + name + "\\\\("))]));
			};
			emit({ walls: hashes(corps.material), ground: hashes(soil) });
		');

		foreach(['walls' => 'des murs', 'ground' => 'du sol'] as $name => $label) {
			$this->assertTrue(isset($result[$name]['meadowHash']), 'le nuanceur '.$label.' tire ses cases');
			$this->assertEquals([], array_keys($result[$name], FALSE, TRUE), 'le nuanceur '.$label.' porte chaque tirage qu\'il appelle, une seule fois et avant son appel');
		}

	}

	/**
	 * Un seul vent souffle sur le plan : la houle du pré et la vague qui passe sur l'herbe partaient quarante degrés à côté de la rafale des
	 * cultures, des arbres et des haies, et chaque touffe, tournée sur son pied, pliait d'un côté à elle.
	 */
	public function testTheGrassBendsWithTheWindOfThePlan(): void {

		$ground = $this->hamlet('
			const { L } = village([maison(rectangle(0, 0, 10, 10, 0), 6)]), soil = L.s.materials.ground;
			L.ground();
			const shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <emissivemap_fragment>" };
			soil.onBeforeCompile(shader, null);
			emit(shader.fragmentShader.match(/dot\(g, vec2\(([^)]*)\)/)[1].split(",").map(Number));
		');

		$grass = $this->three('
			const L = land(1);
			Object.assign(L, { T: THREE, source: { beasts: null }, disposables: [], kinds: [], time: { value: 0 }, receded: () => null, recede: material => material });
			L.s = { decor: catalogue(), still: true };
			run(L.models());
			const { material } = L.kinds.find(({ material }) => material?.customProgramCacheKey() === "landscape-sway");
			const shader = { uniforms: {}, vertexShader: "#include <begin_vertex>", fragmentShader: "" };
			material.onBeforeCompile(shader, null);
			// Ce dont plient quatre touffes tournées, dans le repère du plan : les lignes du nuanceur se lisent comme du JavaScript une fois
			// leurs types ôtés. À l\'heure et à la place choisies, aucune ne balance de côté
			const lines = shader.vertexShader.split("#include <begin_vertex>")[1].replace("(instanceMatrix * vec4(0., 0., 0., 1.)).xyz", "place").replace("transpose(mat3(instanceMatrix)) * vec3(", "own(").replace(/\b(float|vec3) (?=\w+ = )/g, "const ");
			const bend = new Function("place", "own", "position", "pTime", "transformed", "{ sin, pow }", "dot", "vec2", "vec3", "normalize", lines + "; return transformed;");
			const bent = [0, 1, 2.5, 4].map(turn => {
				const frame = new THREE.Matrix3().setFromMatrix4(new THREE.Matrix4().compose(new THREE.Vector3(3, 0, 0), new THREE.Quaternion().setFromAxisAngle(THREE.Object3D.DEFAULT_UP, turn), new THREE.Vector3(1.3, 1.6, 1.3)));
				const vec3 = (x, y, z) => new THREE.Vector3(x, y, z);
				const { x, z } = bend({ x: 3, y: 0, z: 0, xz: [3, 0] }, (...at) => vec3(...at).applyMatrix3(frame.clone().transpose()), { y: 1 }, 0, { x: 0, z: 0 }, Math, (a, b) => a[0] * b[0] + a[1] * b[1], (...at) => at, vec3, v => v.normalize());
				const at = vec3(x, 0, z).applyMatrix3(frame), long = Math.hypot(at.x, at.z);
				return { long, off: Math.abs(Math.atan2(at.z, at.x) - Math.atan2(.34, .94)) };
			});
			emit({ grass: shader.vertexShader.match(/dot\(root\.xz, vec2\(([^)]*)\)/)[1].split(",").map(Number), bent, plan: vm.runInContext("[...MapSceneAmbience.GUST_DIRECTION]", context) });
		');

		$this->assertEquals([.94, .34], $grass['plan'] ?? NULL, 'la rafale des cultures, des arbres et des haies');
		$this->assertEquals($grass['plan'], $ground, 'la houle du pré suit sa direction');
		$this->assertEquals($grass['plan'], $grass['grass'], 'la vague qui passe sur l\'herbe et les fleurs aussi');
		$this->assertEquals(4, count($grass['bent']), 'quatre touffes tournées chacune de son côté');
		$this->assertTrue(min(array_column($grass['bent'], 'long')) > .05, 'chacune plie : '.json_encode($grass['bent']));
		$this->assertTrue(max(array_column($grass['bent'], 'off')) < .001, 'et du côté où va le vent : '.json_encode($grass['bent']));

	}

	/**
	 * Un bâtiment n'avait pas d'ombre : la carte d'ombre de la scène ne couvre que le milieu de la vue.
	 */
	public function testABuildingCastsItsShadowAwayFromTheSun(): void {

		$result = $this->hamlet('
			const { hamlet, L } = village([maison(rectangle(0, 0, 10, 10, 0), 6)], { sun: new THREE.Vector3(1, 2, 0) });
			// Le soleil à l\'est, à deux de haut pour un de côté : six mètres de mur portent à trois mètres à l\'ouest
			const read = (x, n, channel) => { const S = MapSceneHamlet.SHADE, px = 2 * L.H / S; return hamlet.texture.image.data[(Math.floor((L.H - n) / px) * S + Math.floor((x + L.H) / px)) * 2 + channel] > 128; };
			const at = channel => [-14, -7, 0, 7].map(x => read(x, 0, channel)), first = [at(0), at(1)];
			// Le soleil passe à l\'ouest
			L.s.ambience.sun = () => new THREE.Vector3(-1, 2, 0);
			const mat = L.s.materials.ground, shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <emissivemap_fragment>" };
			L.season("2026-10-01");
			// Le sol lit cette carte, et la rend quand le paysage s\'éteint
			L.ground();
			mat.onBeforeCompile(shader, null);
			const painted = shader.uniforms.pShade?.value === hamlet.texture && shader.fragmentShader.indexOf("texture2D(pShade") > 0;
			L.dispose();
			emit({ first, then: at(0), ground: [painted, shader.uniforms.pShade?.value === null] });
		');

		$this->assertEquals([FALSE, TRUE, TRUE, FALSE], $result['first'][0], 'l\'ombre d\'un soleil à l\'est tombe à l\'ouest, à la longueur du mur');
		$this->assertEquals([FALSE, FALSE, TRUE, FALSE], $result['first'][1], 'le pied du mur se lit à part de l\'ombre');
		$this->assertEquals([FALSE, FALSE, TRUE, TRUE], $result['then'], 'elle change de côté avec le soleil, et l\'ancienne s\'efface');
		$this->assertEquals([TRUE, TRUE], $result['ground'], 'le sol lit la carte des ombres, et ne la garde pas en mémoire paysage éteint');

	}

	/**
	 * L'ombre d'un seul grand bâtiment tenait dans une tranche, la plus longue de tout le semis. Le travail se compte en points du sol lus, sur
	 * une pente où chaque point de la carte en lit un.
	 */
	public function testTheShadowOfALargeRoofIsDrawnInSlices(): void {

		$result = $this->hamlet('
			let read = 0;
			const { hamlet, L } = village([{ kind: "hangar", size: 9, island: 0, points: rectangle(0, 0, 110, 60, 20) }], { ground: x => { read++; return x * .05; } }), whole = hamlet.texture.image.data;
			const work = hamlet.draw(), weights = [];
			for(let done = false; done === false;) { const before = read; ({ done } = work.next()); weights.push(read - before); }
			// L\'emprise du hangar va jusqu\'à ses quatre coins, à un mètre près
			const S = MapSceneHamlet.SHADE, px = 2 * L.H / S, angles = rectangle(0, 0, 108, 58, 20).map(({ x, n }) => whole[(Math.floor((L.H - n) / px) * S + Math.floor((x + L.H) / px)) * 2 + 1] > 128);
			emit({ angles, all: weights.reduce((sum, weight) => sum + weight, 0), most: Math.max(...weights), dark: whole.filter(value => value > 128).length, same: hamlet.texture.image.data.every((value, i) => value === whole[i]) });
		');

		$this->assertTrue($result['all'] > 30000 and $result['dark'] > 10000, $result['all'].' points du sol lus pour l\'ombre et l\'emprise d\'un hangar');
		$this->assertTrue($result['most'] < 6000, 'une tranche en lit '.$result['most']);
		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $result['angles'], 'aucune rangée ne manque');
		$this->assertTrue($result['same'], 'l\'ombre retracée est la même');

	}

	/**
	 * Le tracé des ombres d'un village figeait la scène plus de cent millisecondes à chaque pas du soleil. Il se fait par tranches, et le sol
	 * garde les ombres d'avant jusqu'à ce que toutes les suivantes soient prêtes.
	 */
	public function testTheShadowsAreDrawnBetweenTwoImages(): void {

		$result = $this->hamlet('
			const houses = Array.from({ length: 12 }, (_, i) => i * 30 - 180), { hamlet, L } = village(houses.map(x => maison(rectangle(x, 0, 10, 10, 0), 6)), { sun: new THREE.Vector3(1, 2, 0) });
			// De quel côté tombe l\'ombre de chaque maison, sur la carte que le sol lit
			const S = MapSceneHamlet.SHADE, px = 2 * L.H / S, dark = (x, n) => hamlet.texture.image.data[(Math.floor((L.H - n) / px) * S + Math.floor((x + L.H) / px)) * 2] > 128;
			const sides = () => houses.map(x => Object.entries({ o: [-7, 0], e: [7, 0], n: [0, 7], s: [0, -7] }).filter(([, [dx, dn]]) => dark(x + dx, dn)).map(([side]) => side).join("")).join(" ");

			const seen = [sides()], works = [], turn = (...sun) => { L.s.ambience.sun = () => new THREE.Vector3(...sun); L.season("2026-10-01"); };
			let slices = 0;
			L.spread = steps => { works.push(steps); };
			turn(-1, 2, 0);
			while(works[0].next().done === false) {
				slices++;
				if(seen.at(-1) !== sides()) seen.push(sides());
				// Le soleil tourne encore pendant le tracé
				if(slices === 3) turn(0, 2, 1);
			}
			if(seen.at(-1) !== sides()) seen.push(sides());
			// Le montage passe par le même découpage, et se dit fini
			const other = Object.assign(land(1), { s: {}, removed: false, mounted: false, steps: function*() { yield; yield; } });
			const mounted = await other.mount();
			emit({ seen, works: works.length, slices, mounted: mounted === other && other.mounted });
		');

		$all = fn(string $side): string => implode(' ', array_fill(0, 12, $side));

		$this->assertEquals([$all('o'), $all('e'), $all('n')], $result['seen'], 'les douze ombres changent de côté ensemble, et suivent le soleil jusqu\'à sa dernière place');
		$this->assertTrue($result['slices'] >= 12, 'le tracé rend la main après chaque maison, '.$result['slices'].' fois');
		$this->assertEquals(1, $result['works'], 'un soleil qui tourne pendant le tracé n\'en lance pas un second');
		$this->assertTrue($result['mounted'], 'un paysage monté par tranches se dit monté');

	}

	/**
	 * Une année qui défile tourne le soleil plus vite que les ombres ne se tracent. Une carte finie sans être renvoyée à la carte graphique, ou
	 * un tracé qui n'en permet plus d'autre, et les ombres restent à l'écran là où elles étaient au premier jour.
	 */
	public function testTheShadowsKeepFollowingTheSun(): void {

		$result = $this->drawing('
			const { hamlet } = shown, version = hamlet.texture.version, suns = [[0, 2, 1], [0, 2, -1], [1, 2, 0], [-1, 2, 1], [1, 3, 1], [-1, 1, -1]];
			let data = hamlet.texture.image.data, copy = data.slice(), maps = 0, torn = 0, most = 0;
			turn(shown, -1, 2, 0);

			for(let k = 1; queue.length > 0; k++) {
				most = Math.max(most, queue.length);
				tick();
				if(hamlet.texture.image.data !== data) {
					maps++;
					data = hamlet.texture.image.data;
					copy = data.slice();
				} else if(k % 4 === 0 && same(data, copy) === false) {
					torn++;
				}
				if(k % 5 === 0 && suns.length > 0) turn(shown, ...suns.shift());
			}

			const like = (...sun) => same(hamlet.texture.image.data, village(houses, { sun: new THREE.Vector3(...sun) }).hamlet.texture.image.data);
			const first = { maps, sent: hamlet.texture.version - version, torn, most, left: suns.length, last: like(-1, 1, -1) };
			// Tout est tracé, puis le soleil tourne encore
			turn(shown, 1, 2, 0);
			const again = queue.length;
			drain();
			emit({ ...first, again, next: like(1, 2, 0) });
		');

		$this->assertTrue($result['maps'] > 1 and $result['left'] === 0, 'le soleil tourne six fois pendant le tracé, et '.$result['maps'].' cartes se finissent');
		$this->assertEquals($result['maps'], $result['sent'], 'chaque carte finie part une fois à la carte graphique');
		$this->assertEquals(0, $result['torn'], 'la carte montrée ne bouge pas pendant le tracé de la suivante');
		$this->assertEquals(1, $result['most'], 'un seul tracé à la fois');
		$this->assertTrue($result['last'], 'la dernière carte est celle du dernier soleil');
		$this->assertEquals([1, TRUE], [$result['again'], $result['next']], 'le tracé fini, un soleil qui tourne encore en lance un autre');

	}

	/**
	 * Le paysage s'éteint pendant que ses ombres se tracent : le tracé continuait pour rien, et sa carte de huit mégaoctets restait en mémoire.
	 */
	public function testAClosedLandscapeStopsDrawingItsShadows(): void {

		$result = $this->drawing('
			require("node:v8").setFlagsFromString("--expose_gc");
			const gc = vm.runInNewContext("gc"), maps = new Set();

			const close = shown => {
				const { hamlet, L } = shown, soil = L.s.materials.ground, { trace } = hamlet, { data } = hamlet.texture.image, version = hamlet.texture.version;
				let freed = 0;
				hamlet.trace = function(map, ...rest) { if([...maps].every(ref => ref.deref() !== map)) maps.add(new WeakRef(map)); return trace.call(this, map, ...rest); };
				hamlet.texture.addEventListener("dispose", () => freed++);
				L.ground();
				turn(shown, -1, 2, 0);
				for(let k = 0; k < 5; k++) tick();
				const flying = queue.length;
				L.dispose();
				return { flying, calls: drain(), kept: hamlet.texture.image.data === data && hamlet.texture.version === version, freed, soil: soil.userData.hamlet.pShade.value };
			};
			const seen = close(shown);

			for(let k = 0; k < 2; k++) {
				await new Promise(resolve => setImmediate(resolve));
				gc();
			}
			emit({ ...seen, drawn: maps.size, alive: [...maps].filter(ref => ref.deref() !== undefined).length });
		');

		$this->assertEquals([1, 1], [$result['flying'], $result['calls']], 'le tracé en cours s\'arrête au rappel suivant');
		$this->assertTrue($result['kept'], 'aucune carte ne se pose après la fermeture');
		$this->assertEquals([1, NULL], [$result['freed'], $result['soil']], 'la carte montrée se libère, et le sol ne la garde pas');
		$this->assertEquals([1, 0], [$result['drawn'], $result['alive']], 'la carte en cours de tracé ne reste pas en mémoire');

	}

	/**
	 * Un geste sur le décor abandonne le paysage en montage : ce dernier avait déjà posé ses ombres sur le sol, et l'ancien, encore à
	 * l'écran, restait sans les siennes.
	 */
	public function testAnAbandonedLandscapeLeavesTheShadowsOnTheGround(): void {

		$result = $this->hamlet('
			// Un seul sol pour tous les paysages, comme dans la scène
			const soil = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" }, build = x => village([maison(rectangle(x, 0, 10, 10, 0), 6)], { soil });
			const shown = build(0), reads = ({ hamlet }) => soil.userData.hamlet?.pShade.value === hamlet.texture && hamlet.texture !== null;
			shown.L.ground();
			const seen = [reads(shown)], dropped = build(30);
			seen.push(reads(shown));
			dropped.L.dispose();
			seen.push(reads(shown));
			// Le suivant va au bout, et prend la place du premier
			const next = build(60);
			shown.L.dispose();
			next.L.ground();
			seen.push(reads(next));
			// Un paysage sans bâtiment n\'a pas de carte, et un contour dont les points se confondent n\'en fait pas un
			next.L.dispose();
			const bare = village([maison(points([0, 0], [0, 0], [0, 0], [0, 0]))], { soil });
			bare.L.ground();
			bare.L.season("2026-10-01");
			emit({ seen, bare: [bare.hamlet.bodies.length, bare.hamlet.texture, soil.userData.hamlet.pShade.value] });
		');

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $result['seen'], 'le sol lit les ombres du paysage montré, pendant le montage du suivant, après son abandon, puis après un remplacement');
		$this->assertEquals([0, NULL, NULL], $result['bare'], 'un paysage sans bâtiment ne garde pas de carte en mémoire');

	}

	/**
	 * Une maison enterrée dans une pente jetait sur le versant une ombre de plusieurs dizaines de mètres, comme sur un sol plat à son pied.
	 */
	public function testAShadowFollowsTheSlope(): void {

		$result = $this->hamlet('
			// Une maison de dix mètres, le soleil à l\'est : jusqu\'où son ombre va vers l\'ouest, au-delà de son mur, sur un sol qui part à cinq mètres
			const reach = ground => {
				const { hamlet, L } = village([maison(rectangle(0, 0, 10, 10, 0), 6)], { ground, sun: new THREE.Vector3(1, 1, 0) }), S = MapSceneHamlet.SHADE, px = 2 * L.H / S;
				const dark = x => hamlet.texture.image.data[(Math.floor(L.H / px) * S + Math.floor((x + L.H) / px)) * 2] > 128;
				let x = -5.5;
				while(dark(x) && x > -60) x -= px / 2;
				return -5 - x;
			};
			const slope = rise => x => (x < -5) ? (-5 - x) * rise : 0;
			emit({ flat: reach(slope(0)), up: reach(slope(.5)), down: reach(slope(-.3)), cliff: reach(slope(12)) });
		');

		$this->assertTrue($result['flat'] > 5.5 and $result['flat'] < 9, 'sous un soleil à quarante-cinq degrés, six mètres de mur portent à '.round($result['flat'], 1).' m');
		$this->assertTrue($result['up'] < $result['flat'] * .8 and $result['up'] > $result['flat'] * .5, 'un versant qui monte la raccourcit, à '.round($result['up'], 1).' m');
		$this->assertTrue($result['down'] > $result['flat'] * 1.2, 'un versant qui descend l\'allonge, à '.round($result['down'], 1).' m');
		$this->assertTrue($result['cliff'] < 1.5, 'elle ne monte pas sur un sol plus haut que le toit, à '.round($result['cliff'], 1).' m');

	}

	/**
	 * Un bâtiment se pose à son sol le plus bas : dans une pente, le terrain d'amont passait par-dessus son toit, et l'ombre de son emprise
	 * se peignait en carré sur l'herbe qui le recouvrait.
	 */
	public function testTheRoofStaysAboveASlope(): void {

		$result = $this->hamlet('
			// Une maison de vingt mètres sur huit, trois mètres de mur, sur un sol qui monte vers l\'est
			const stand = rise => {
				const ground = x => (x + 10) * rise, { hamlet, L, corps } = village([maison(rectangle(0, 0, 20, 8, 0), 3)], { ground }), S = MapSceneHamlet.SHADE, px = 2 * L.H / S, foot = corps.items[0].y;
				const map = (x, n) => { const at = (Math.floor((L.H - n) / px) * S + Math.floor((x + L.H) / px)) * 2; return Math.max(hamlet.texture.image.data[at], hamlet.texture.image.data[at + 1]); };
				return { high: height(corps, 0), clear: foot + height(corps, 0) - ground(9.9), low: foot - ground(-10), dark: Math.max(map(8.5, 3), map(8.5, -3), map(11, 0)), wall: map(-9.5, 3), eave: Math.max(map(6.5, 3.3), map(6.5, -3.3)) };
			};
			emit({ flat: stand(0), slope: stand(.2), bank: stand(.5), cliff: stand(2) });
		');

		$this->assertEquals(3.0, round($result['flat']['high'], 2), 'sur un sol plat, le mur garde la hauteur de l\'IGN');
		$this->assertTrue($result['slope']['clear'] > .5, 'dans une pente, la gouttière passe à '.round($result['slope']['clear'], 1).' m au-dessus du terrain d\'amont');
		$this->assertTrue(abs($result['slope']['low']) < .1, 'le mur d\'aval touche encore le sol');
		$this->assertTrue($result['cliff']['high'] <= 7.01, 'devant une falaise, le mur ne devient pas une tour de '.round($result['cliff']['high'], 1).' m');
		$this->assertTrue($result['cliff']['dark'] < 128, 'le terrain qui recouvre le toit ne reçoit pas son emprise');
		$this->assertTrue($result['bank']['eave'] < 128, 'ni celui qui passe entre la gouttière et le faitage');
		$this->assertTrue($result['cliff']['wall'] > 128 and $result['slope']['wall'] > 128, 'l\'emprise se peint au pied du mur');

	}

	/**
	 * L'IGN donne souvent une église en plusieurs contours : chacun recevait un clocher, et la tour qu'elle donne à part se lisait comme un
	 * immeuble de six étages contre la nef.
	 */
	public function testAChurchHasOneSteeple(): void {

		$result = $this->hamlet('
			const church = (x, n, length, width, size) => ({ kind: "eglise", size, island: 0, points: rectangle(x, n, length, width, 0) });
			const nave = church(0, 0, 30, 12, 10), aisle = church(0, 9, 20, 6, 8), tower = maison(rectangle(18, 0, 6, 6, 0), 18), house = maison(rectangle(-20, 0, 10, 12, 0), 9);
			// Où sont les flèches
			const spires = list => { const { hamlet } = village(list); return hamlet.fleche.items.map(o => [Math.round(o.x), Math.round(o.n)]); };
			emit({ parts: spires([nave, aisle, house]), given: spires([nave, aisle, tower, house]), alone: spires([tower, house]) });
		');

		$this->assertEquals(1, count($result['parts']), 'une église en deux contours a un seul clocher');
		$this->assertTrue(abs($result['parts'][0][0] ?? 99) < 15 and abs($result['parts'][0][1] ?? 99) < 6, 'il se tient dans l\'emprise de la nef');
		$this->assertEquals([[18, 0]], $result['given'], 'la tour de l\'IGN est ce clocher');
		$this->assertEquals([], $result['alone'], 'une tour sans église n\'en porte pas');

	}

	/**
	 * Une cheminée sortait du pan de toit d'un voisin plus haut, qui recouvre ce bout de la maison.
	 */
	public function testAChimneyStaysOutOfTheRoofNextDoor(): void {

		$result = $this->hamlet('
			// Une maison de quinze mètres dont le bout est entre dans un corps plus haut, puis ses deux bouts
			const low = maison(rectangle(0, 0, 15, 8, 0), 4), high = maison(rectangle(11, 0, 16, 10, 90), 10);
			const beyond = maison(rectangle(-11, 0, 16, 10, 90), 10), seen = { alone: 0, inside: 0, houses: 0, between: 0 };
			// Le tirage choisit son pignon : quarante maisons donnent les deux
			for(let k = 0; k < 40; k++) {
				const near = o => Math.abs(o.n) < 4 && Math.abs(o.x) < 7.5;
				const alone = village([low], { seed: k }).hamlet.cheminee.items, both = village([low, high], { seed: k }).hamlet.cheminee.items.filter(near);
				seen.houses += both.length; seen.alone += alone.filter(o => o.x > 4).length; seen.inside += both.filter(o => o.x > 4).length;
				if(k < 10) seen.between += village([low, high, beyond], { seed: k }).hamlet.cheminee.items.filter(near).length;
			}
			emit(seen);
		');

		$this->assertTrue($result['alone'] > 8, 'seule, la maison porte sa cheminée au bout est '.$result['alone'].' fois sur quarante');
		$this->assertEquals(0, $result['inside'], 'aucune ne sort du toit du voisin qui recouvre ce bout');
		$this->assertEquals(40, $result['houses'], 'elle passe alors à l\'autre pignon');
		$this->assertEquals(0, $result['between'], 'prise entre deux toits plus hauts, la maison n\'en a plus');

	}

	/**
	 * Un hangar disparaissait d'un coup dès que son milieu sortait de l'écran.
	 */
	public function testALargeBuildingStaysInViewByItsEdge(): void {

		$result = $this->hamlet('
			// Un hangar de quatre-vingts mètres, la vue de deux cents mètres centrée de plus en plus loin de lui
			const { L, corps } = village([{ kind: "hangar", size: 6, island: 0, points: rectangle(0, 0, 80, 30, 0) }]);
			run(L.seedMatrices());
			const seen = away => {
				const camera = new THREE.OrthographicCamera(-100, 100, 100, -100, 1, 2000);
				camera.position.set(away, 500, 0); camera.up.set(0, 0, -1); camera.lookAt(away, 0, 0); camera.updateProjectionMatrix();
				Object.assign(L, { view: "", day: 172, still: 0 }); L.s.camera = camera; L.s.renderer = { domElement: { clientWidth: 1000, clientHeight: 1000 } };
				L.cull();
				return corps.mesh.count;
			};
			emit({ seen: [0, 135, 400].map(seen), form: Array.from(corps.geometry.attributes.pForm.array) });
		');

		$this->assertEquals([1, 1, 0], $result['seen'], 'son bout dans la vue le garde à l\'écran, et il s\'efface quand il en est sorti');
		$this->assertEquals(3, $result['form'][1] ?? NULL, 'ce que le nuanceur lit de lui descend avec sa place');

	}

	public function testAStreamOfTheIgnComesToTheEndOfTheStreamTraced(): void {

		$result = $this->run('
			const trace = [{ x: 0, n: 0 }, { x: 100, n: 0 }];
			const join = (trace, line) => {
				const L = land(1);
				L.elements = trace ? [{ kit: "cours-eau", p: trace[0], trace }] : [];
				return L.joined([{ kind: "ruisseau", wide: 2, line }]).map(river => river.line);
			};
			const round = p => [Math.round(p.x), Math.round(p.n)];
			const holes = line => Math.max(...line.slice(1).map((p, i) => Math.hypot(p.x - line[i].x, p.n - line[i].n)));
			const straight = (from, to, n) => Array.from({ length: (to - from) / 10 + 1 }, (_, i) => ({ x: from + 10 * i, n }));

			// Un tronçon qui commence 30 m au nord du bout tracé et s\'éloigne vers l\'est, puis le même hors de portée
			const J = MapSceneLandscape.JOIN;
			const near = join(trace, straight(110, 300, 30)), away = join(trace, straight(110, 300, J + 5)), alone = join(null, straight(110, 300, 30));
			emit({
				ends: near.map(line => [round(line[0]), round(line.at(-1))]),
				hole: holes(near[0]) <= 10.5,
				away: away.map(line => [round(line[0]), line.length]),
				alone: alone.map(line => [round(line[0]), line.length]),
				trace: trace.map(round),
			});
		');

		$this->assertEquals([[[100, 0], [300, 30]]], $result['ends'], 'le ruisseau de l\'IGN part du bout du cours d\'eau tracé et garde son autre bout');
		$this->assertTrue($result['hole'], 'le raccord ne laisse pas de trou entre les deux');
		$this->assertEquals([[[110, 65], 20]], $result['away'], 'un ruisseau à plus de JOIN mètres ne bouge pas : le bout tracé reste comme l\'utilisateur l\'a posé');
		$this->assertEquals([[[110, 30], 20]], $result['alone'], 'sans cours d\'eau tracé, celui de l\'IGN reste entier');
		$this->assertEquals([[0, 0], [100, 0]], $result['trace'], 'le tracé de l\'utilisateur ne bouge jamais');

	}

	/**
	 * Un ruisseau tracé entre un premier tracé et le lit de l'IGN qui le prolongeait effaçait ce lit sur une centaine de mètres, et le bout du
	 * premier revenait sur lui-même.
	 */
	public function testAStreamTracedAlongTheBedReplacesOnlyItsOwnLength(): void {

		$result = $this->bed('
			const river = [[-290, 0], [290, 0]];
			// Le premier tracé longe le lit puis s\'en écarte de quarante-cinq mètres ; le second le longe plus bas, à six mètres
			const first = traced([-200, 0], [-120, 0], [-60, 45]), second = traced([20, 6], [100, 6]);
			// Un tracé qui arrive au-dessus du lit, dix mètres avant que le second le remplace
			const over = traced([-70, 90], [10, 40]);
			emit({
				alone: judge([river], [first]), both: judge([river], [first, second], [first]), upstream: judge([[...river].reverse()], [first, second], [first]),
				beside: judge([river], [over, second], [second]), close: judge([river], [first, traced([-5, 6], [75, 6])], [first])
			});
		');

		$this->assertEquals([[[-290, 0], [-200, 0]], [[-60, 45], [290, 0]]], $result['alone']['rivers'], 'le lit va au bout du premier tracé, et repart de l\'autre');
		$this->assertEquals([[[-290, 0], [-200, 0]], [[-60, 45], [20, 6]], [[100, 6], [290, 0]]], $result['both']['rivers'], 'le second tracé ne remplace que sa longueur : le lit reste entre les deux, et après lui');
		$this->assertEquals($result['both']['rivers'], $result['upstream']['rivers'], 'de même quand l\'IGN a saisi le lit dans l\'autre sens');
		$this->assertEquals([[[-290, 0], [-200, 0]], [[-60, 45], [-5, 6]], [[75, 6], [290, 0]]], $result['close']['rivers'], 'et quand il n\'en reste que cinquante-cinq mètres entre les deux');
		$this->assertTrue(in_array([[-290, 0], [20, 6]], $result['beside']['rivers'], TRUE), 'le lit qui mène à un tracé y va encore quand un autre vient à côté : '.json_encode($result['beside']['rivers']));
		$this->assertSound($result['alone'], 1, 'alone', 60);
		// Le raccord du premier tracé tourne plus court, et quitte celui d'avant
		$this->assertSound($result['close'], 1, 'close', 60);
		foreach(['both' => 1, 'upstream' => -1, 'beside' => 1] as $key => $way) {
			$this->assertSound($result[$key], $way, $key);
		}

	}

	/**
	 * L'IGN venait aux deux bouts du tracé qui le croise, et l'eau y passait deux fois.
	 */
	public function testAStreamTracedAcrossTheBedLeavesItWhole(): void {

		$result = $this->bed('
			// Un tracé qui passe le lit en son milieu, `degrees` le séparant de lui
			const across = (degrees, half) => { const a = degrees * Math.PI / 180, [x, n] = [half * Math.cos(a), half * Math.sin(a)]; return [traced([-x, -n], [0, 0], [x, n])]; };
			emit({
				right: judge([[[-290, 0], [290, 0]]], across(90, 45)), slanted: judge([[[-290, 0], [290, 0]]], across(60, 45)), low: judge([[[-290, 0], [290, 0]]], across(35, 60)), lower: judge([[[-290, 0], [290, 0]]], across(20, 80)),
				short: judge([[[-290, 0], [290, 0]]], [traced([0, 50], [0, -12])]), along: judge([[[-290, 0], [290, 0]]], across(8, 150)),
				// Passé le lit, il le longe à quinze mètres de lui, sur quarante mètres ou sur cent quatre-vingts, puis s\'en va
				beyond: judge([[[-290, 0], [290, 0]]], [traced([-60, -45], [20, 15], [60, 15], [110, 52])]), further: judge([[[-290, 0], [290, 0]]], [traced([-60, -45], [20, 15], [200, 15], [250, 52])]),
			});
		');

		foreach(['right' => 'à angle droit', 'slanted' => 'à soixante degrés', 'low' => 'à trente-cinq', 'lower' => 'à vingt', 'short' => 'et s\'arrête peu après', 'beyond' => 'puis longe à quinze mètres'] as $key => $case) {
			$this->assertEquals([[[-290, 0], [290, 0]]], $result[$key]['rivers'], 'le lit que le tracé croise '.$case.' reste entier, et rien ne le relie à ses bouts');
			$this->assertEquals([0, 0], [$result[$key]['lost'], $result[$key]['gained']], 'aucun mètre d\'eau n\'y change ('.$key.')');
		}
		$this->assertEquals([[[-290, 0], [-149, -21]], [[149, 21], [290, 0]]], $result['along']['rivers'], 'à huit degrés, il le longe plus qu\'il ne le passe : le lit se retire devant lui et vient à ses deux bouts');
		$this->assertEquals([[[-290, 0], [-60, -45]], [[202, 16], [290, 0]]], $result['further']['rivers'], 'le lit qu\'il croise puis longe cent quatre-vingts mètres se retire devant lui');
		foreach(['right', 'slanted', 'low', 'lower', 'short', 'beyond'] as $key) {
			$this->assertSound($result[$key], 1, $key);
		}

	}

	/**
	 * Entre deux longueurs communes, le bras de l'IGN laissé d'un côté du tracé partait de lui et y revenait.
	 */
	public function testAStreamTracedBesideAMeanderMakesNoLoop(): void {

		$result = $this->bed('
			const river = [[-290, 0], [290, 0]], swerve = far => [traced([-150, 4], [-80, 4], [-35, far], [35, far], [80, 4], [150, 4])];
			// Un lit qui serpente, relevé sur le terrain
			const winding = [[[189, -442], [194, -428], [191, -416], [158, -398], [165, -392], [198, -376], [202, -368], [182, -349], [174, -334], [175, -315], [192.7, -285.2], [192.1, -283.3], [189.7, -281.5], [164.7, -276.1], [161.7, -271.7], [162.4, -268], [164.4, -264.3], [171.2, -262.1], [194.6, -264.6], [205.5, -259.4], [210.5, -254.7], [210.3, -248.2], [180.1, -230.3], [177.8, -222.2], [179.8, -211.7], [182.9, -208.6], [212.9, -198.1], [227.4, -189.8], [230.6, -186], [230.7, -179], [222.8, -169.3], [222.2, -164.5], [229, -141.8], [228.4, -129.8], [225.2, -127], [221.7, -126.8], [211.1, -135.6], [206.1, -135.1], [204, -133.2]]];
			// Un méandre de l\'IGN, haut de `high` mètres, et le tracé qui coupe tout droit ou qui le suit à huit mètres
			const meander = high => [[-290, 0], [-60, 0], [-40, high], [40, high], [60, 0], [290, 0]], straight = [traced([-150, 3], [150, 3])];
			emit({
				swerve: judge([river], swerve(45)), away: judge([river], swerve(90)), cut: judge([meander(45)], straight), through: judge([meander(45)], [traced([-90, 30], [90, 30])]), kept: judge([meander(120)], straight),
				follow: judge([meander(70)], [traced([-100, 8], [-66, 8], [-46, 78], [46, 78], [66, 8], [100, 8])]),
				own: judge([river], [traced([-50, 0], [-25, 45], [25, 45], [50, 0])]),
				// Un lit qui part du milieu du tracé, passe à quarante mètres de son bout et se perd trente mètres plus loin
				tail: judge([[[50, 2], [50, 40], [130, 40]]], [traced([0, 0], [100, 0])]),
				// Il part du lit à angle droit, s\'en écarte, puis le rejoint et le longe
				corner: judge([river], [traced([-100, 0], [-100, 45], [-20, 45], [0, 6], [80, 6])]),
				// Il s\'arrête à quinze mètres du creux d\'un autre méandre
				hollow: judge(winding, [traced([119.1, -425.9], [142.4, -401.2], [166.6, -377.1])]),
				// Le lit fait un zigzag que le tracé coupe tout droit
				zigzag: judge([[[-290, 0], [-20, 0], [5, -20], [-15, 40], [290, -35]]], [traced([-25, 40], [35, 10])]),
				// Il longe deux méandres serrés à dix mètres, au bout d\'un autre tracé
				bends: judge(winding, [traced([201.7, -364.9], [203.4, -216.7], [191.2, -246.5]), traced([181.2, -239.1], [184.8, -225.5], [190.1, -213.2], [197.7, -201.8], [209.9, -189.6], [221.1, -182.6])], [traced([201.7, -364.9], [203.4, -216.7], [191.2, -246.5])]),
			});
		');

		foreach(['swerve' => 'le tracé s\'écarte du lit de quarante-cinq mètres et y revient', 'cut' => 'il coupe un méandre de quarante-cinq mètres', 'through' => 'il le passe deux fois', 'follow' => 'il suit un méandre'] as $key => $case) {
			$this->assertEquals([[-290, 0], [290, 0]], [$result[$key]['rivers'][0][0], end($result[$key]['rivers'])[1]], $case.' : le lit garde ses deux bouts');
			$this->assertEquals(2, count($result[$key]['rivers']), $case.' : l\'IGN ne garde que l\'amont et l\'aval');
			$this->assertSound($result[$key], 1, $key, 130);
		}
		$this->assertEquals([[[-290, 0], [-100, 0]], [[80, 6], [290, 0]]], $result['corner']['rivers'], 'un tracé qui part du lit puis le longe plus loin : le lit s\'arrête au point où il part');
		$this->assertSound($result['corner'], 1, 'corner', 100);
		$this->assertTrue(in_array([130, 40], array_merge(...$result['tail']['rivers']), TRUE), 'un lit qui se perd à trente mètres du bout du tracé garde sa fin : y venir l\'effacerait. '.json_encode($result['tail']['rivers']));
		foreach(['away' => 'un bras à quatre-vingt-dix mètres', 'kept' => 'un méandre de cent vingt mètres'] as $key => $case) {
			$this->assertEquals(3, count($result[$key]['rivers']), $case.' du tracé est une autre eau, et reste');
		}
		$this->assertTrue(in_array([167, -377], array_merge(...$result['hollow']['rivers']), TRUE), 'le lit vient au bout du tracé, même quand le raccord tourne près de lui : '.json_encode($result['hollow']['rivers']));
		$this->assertEquals([[[-290, 0], [-25, 40]], [[35, 10], [290, -35]]], $result['zigzag']['rivers'], 'le lit vient au bout du tracé, même quand le raccord part en tournant autour de ce bout');
		$this->assertEquals(0, $result['bends']['loops'], 'le bras se retire d\'un contact à l\'autre, sans laisser d\'île : '.json_encode($result['bends']['rivers']));
		$this->assertEquals([[[-290, 0], [290, 0]]], $result['own']['rivers'], 'un détour que l\'utilisateur trace d\'un point du lit à un autre laisse le lit entier');

	}

	/**
	 * Un tracé court près d'un long lit lui prenait jusqu'à cent vingt mètres.
	 */
	public function testAShortStreamTracedNearALongBedTakesNothingFromIt(): void {

		$result = $this->bed('
			const river = [[-190, 0], [290, 0]], beside = [traced([0, 25], [60, 25])];
			emit({
				far: judge([river], [traced([-120, 75], [-100, 40])]), source: judge([river], [traced([-230, 60], [-205, 25])]), along: judge([river], [traced([0, 5], [30, 5])]),
				downstream: judge([river], beside), upstream: judge([[...river].reverse()], beside), slope: judge([[...river].reverse()], beside, [], x => -x / 20),
				// Le lit nait derrière le bout du tracé, qui s\'en éloigne
				behind: judge([[[50, 0], [290, 0]]], [traced([200, 95], [100, 60], [40, 30])]),
				// Il finit à douze mètres d\'un affluent, juste avant que celui-ci se jette dans le lit
				fed: judge([river, [[100, 200], [100, 0]]], [traced([40, 50], [88, 14])]),
				// Il arrive de biais et s\'arrête à huit mètres du lit, puis longe le lit à cinq mètres jusqu\'à un coude
				slant: judge([river], [traced([-87, 58], [0, 8])]), bend: judge([[[-290, 0], [20, 0], [26, -30], [290, -60]]], [traced([-5, -5], [15, -5])]),
				// Le tracé finit déjà sur le lit, son autre bout à trente mètres de lui
				touching: judge([river], [traced([0, 0], [40, 30])]),
			});
		');

		$this->assertEquals([[[-190, 0], [290, 0]], [[-100, 40], [-100, 0]]], $result['far']['rivers'], 'le lit garde ses quatre-vingt-dix mètres d\'amont, et le tracé s\'y jette');
		$this->assertEquals([[[-205, 25], [290, 0]]], $result['source']['rivers'], 'un lit qui nait à quelques mètres du raccord part du bout du tracé');
		$this->assertEquals([[[-190, 0], [0, 5]], [[30, 5], [290, 0]]], $result['along']['rivers'], 'un tracé de trente mètres sur le lit le remplace sur cette longueur');
		foreach(['downstream' => 1, 'upstream' => -1, 'slope' => 1] as $key => $way) {
			$this->assertEquals([[[-190, 0], [290, 0]], [[0, 25], [0, 0]], [[60, 25], [60, 0]]], $result[$key]['rivers'], 'un tracé qui longe le lit de loin en est un bras, relié par ses deux bouts ('.$key.')');
			$this->assertSound($result[$key], $way, $key, 0, 1);
		}
		$this->assertEquals([[[50, 0], [290, 0]]], $result['behind']['rivers'], 'un lit derrière le bout du tracé n\'y vient pas en épingle');
		$this->assertEquals([[[-190, 0], [290, 0]], [[88, 14], [100, 14]], [[100, 200], [100, 0]]], $result['fed']['rivers'], 'l\'affluent garde ses quatorze derniers mètres, qui mènent au lit, et reçoit le tracé');
		$this->assertEquals([[[-190, 0], [290, 0]], [[0, 8], [0, 0]]], $result['slant']['rivers'], 'un tracé qui arrive de biais s\'y jette, et le lit reste entier');
		$this->assertEquals([[[-290, 0], [-5, -5]], [[15, -5], [290, -60]]], $result['bend']['rivers'], 'un tracé qui longe le lit jusqu\'à un coude le remplace : le lit tourne autour de son bout, il ne le croise pas');
		$this->assertEquals([[[-190, 0], [290, 0]]], $result['touching']['rivers'], 'un tracé qui touche le lit ne le rejoint pas une seconde fois');
		$this->assertSound($result['source'], 1, 'source', 15);
		foreach(['far' => 1, 'along' => 1, 'fed' => 1, 'slant' => 1, 'bend' => 1] as $key => $way) {
			$this->assertSound($result[$key], $way, $key);
		}

	}

	/**
	 * Un tracé posé à la main sur le lit, tantôt à gauche tantôt à droite, passait pour un croisement : le lit restait, et les deux eaux se
	 * nouaient. Le tirage est toujours le même.
	 */
	public function testAStreamLaidOnTheBedReplacesIt(): void {

		$result = $this->bed('
			// Un lit qui serpente, un point par mètre, et des tracés posés dessus : un point tous les dix à vingt mètres, à trois mètres près
			const bend = MapSceneDecor.cut(Array.from({ length: 60 }, (_, i) => ({ x: i * 6 - 180, n: 18 * Math.sin(i / 4.7) + 6 * Math.sin(i / 1.9) })), 1), L = land(1);
			let seed = 7;
			const draw = () => (seed = seed * 16807 % 2147483647) / 2147483647, gauss = () => Math.sqrt(-2 * Math.log(draw())) * Math.cos(2 * Math.PI * draw());
			const hand = (from, long) => {
				const at = [0];
				while(at.at(-1) < long) at.push(Math.min(long, at.at(-1) + Math.round(10 + 10 * draw())));
				return at.map(k => { const a = bend[from + k - 1], b = bend[from + k + 1], size = Math.hypot(b.x - a.x, b.n - a.n), off = 3 * gauss() / size; return { x: bend[from + k].x - (b.n - a.n) * off, n: bend[from + k].n + (b.x - a.x) * off }; });
			};
			const under = long => Array.from({ length: 40 }, () => hand(30 + Math.floor(draw() * (bend.length - 60 - long)), long)).filter(trace => { const kept = L.undoubled(bend, [trace]), dots = metres(trace); return dots.filter(p => kept.some(line => nearest([line], p).L < 4)).length > dots.length / 2; }).length;
			const river = [[-290, 0], [290, 0]];
			emit({
				under: [30, 45, 60, 80].map(under),
				hand: judge([river], [traced([0, -6], [13, 6], [27, 5], [42, -4], [56, 3])]),
				// Il arrive d\'un côté, suit le lit sur cent mètres et repart de l\'autre
				along: judge([river], [traced([-20, 40], [0, 5], [100, 5], [120, -40])]),
				// Il longe le lit à treize mètres, et le lit tourne autour de son bout
				round: judge([[[-290, 0], [34, 0], [34, -290]]], [traced([-160, -90], [-60, -13], [20, -13])]),
				// Il suit la fin du lit, et continue quand le lit s\'arrête
				end: judge([river], [traced([265, -4], [285, 4], [300, 15], [320, 40])]),
				// Il est posé sur le lit, puis le quitte
				leaves: judge([river], [traced([0, -3], [15, 4], [30, -2], [45, 3], [45, 60], [45, 110])]),
			});
		');

		$this->assertEquals([0, 0, 0, 0], $result['under'], 'sur quarante tracés de 30, 45, 60 et 80 mètres posés à la main sur un lit qui serpente, aucun ne garde le lit sous lui');
		$this->assertEquals([[[-290, 0], [0, -6]], [[56, 3], [290, 0]]], $result['hand']['rivers'], 'l\'eau est d\'un seul tenant : le lit vient au premier bout et repart de l\'autre');
		$this->assertEquals(2, count($result['along']['rivers']), 'un tracé qui suit le lit entre deux côtés le remplace');
		$this->assertEquals([[[-290, 0], [0, -3]], [[45, 3], [290, 0]]], $result['leaves']['rivers'], 'un tracé posé sur le lit, puis qui le quitte, le remplace jusqu\'où il le quitte');
		$this->assertEquals([[[-290, 0], [265, -4]]], $result['end']['rivers'], 'un tracé qui suit la fin du lit et la prolonge la remplace');
		$this->assertEquals([[20, -13], [34, -290]], end($result['round']['rivers']), 'un lit qui longe le tracé puis tourne autour de son bout ne le croise pas : il s\'efface à côté de lui');
		$this->assertEquals(0, $result['hand']['twice'], 'deux eaux ne courent pas l\'une à côté de l\'autre');
		$this->assertSound($result['hand'], 1, 'hand');

	}

	/**
	 * Un tracé qui en prolonge un autre finissait en pointe près du lit, comme celui dont un nœud de l'IGN retient le lit : l'eau les reliait
	 * déjà ailleurs.
	 */
	public function testAStreamTracedOnFromAnotherReachesTheBed(): void {

		$result = $this->bed('
			const river = [[-290, 0], [290, 0]], first = traced([-200, 0], [-120, 0], [-60, 45]);
			emit({
				once: judge([river], [traced([-200, 0], [-120, 0], [-60, 45], [-30, 35], [0, 11])]), further: judge([river], [first, traced([-60, 45], [-30, 35], [0, 11])], [first]),
				// Le lit part du milieu du tracé, passe un nœud de l\'IGN et revient à quarante-cinq mètres de son bout
				node: judge([[[80, 0], [60, 45]], [[60, 45], [-290, 45]]], [traced([0, 0], [200, 0])]),
				// Un second tracé suit le raccord du premier, passe le lit et le longe à six mètres
				beside: judge([[[-60, 0], [45, 0], [75, 20], [290, 20]]], [traced([-60, 90], [-60, 45]), traced([-52, 40], [-45, 14], [-20, 6], [0, -6], [45, -6])]),
			});
		');

		$this->assertEquals([[[-290, 0], [-200, 0]], [[0, 11], [290, 0]]], $result['further']['rivers'], 'le lit vient au bout du second tracé');
		$this->assertEquals($result['once']['rivers'], $result['further']['rivers'], 'comme si les deux n\'en faisaient qu\'un');
		$this->assertTrue(in_array([[0, 0], [0, 45]], $result['node']['rivers'], TRUE), 'le tracé rejoint par son bout le lit que le nœud retient : '.json_encode($result['node']['rivers']));
		$this->assertTrue(in_array([[45, -6], [290, 20]], $result['beside']['rivers'], TRUE), 'le raccord et le lit s\'effacent devant le tracé qui les suit : '.json_encode($result['beside']['rivers']));
		$this->assertSound($result['further'], 1, 'further', 60);

	}

	/**
	 * Un second tracé posé le long du raccord du premier laissait ce raccord courir à côté de lui sur soixante-sept mètres. Quand ce second
	 * tracé reculait, un autre bras partait du raccord et finissait en pointe dans l'herbe.
	 */
	public function testAStreamTracedAlongTheLinkOfAnotherTakesItsPlace(): void {

		$result = $this->bed('
			// Le premier tracé suit le lit, puis le quitte et s\'arrête à quarante mètres de lui
			const river = [[50, 290], [60, -48], [70, -95], [91, -127], [119, -154], [138, -207], [146, -258], [160, -290]], first = traced([54, 180], [64, -72], [94, -198]);
			const after = second => judge([river], [first, second], [first]);
			emit({
				along: after(traced([101.5, -206.4], [111.6, -207.6], [122.2, -208.9], [132.8, -210.8], [143.4, -220.1], [147, -232.6])),
				middle: after(traced([96, -205], [104.5, -213.8], [114, -215.5])), short: after(traced([99.7, -199.2], [107.2, -204.2], [115.2, -205.6])),
				upstream: judge([[...river].reverse()], [first, traced([99.7, -199.2], [107.2, -204.2], [115.2, -205.6])], [first]),
				// Il commence à onze mètres du bout du premier, de l\'autre côté du raccord
				back: after(traced([83.8, -202.3], [98.1, -215.8], [109.8, -219.2], [120.5, -221.7], [128.1, -222.8], [131.6, -225.3])),
				// Un tracé dont le bout revient en crochet, trente mètres au bout desquels le lit passe derrière lui
				hook: judge([[[189, -442], [194, -420], [158, -398], [202, -372], [174, -334], [189, -293], [162, -272], [205, -259], [210, -248], [178, -222], [231, -186], [223, -169], [229, -142], [222, -127], [204, -133]]], [traced([201.7, -364.9], [203.4, -216.7], [191.2, -246.5])]).twice,
				// Il commence à huit mètres du bout du premier, tourné vers le lit que le premier vient de croiser
				facing: judge([[[-203, 463], [-212, 446], [-216, 431], [-231, 419], [-242, 423], [-282, 423], [-284, 420], [-290, 386], [-295, 377]], [[-255, 249], [-261, 279], [-258, 287], [-274, 311], [-290, 340], [-295, 377], [-317, 381], [-329, 400], [-341, 430], [-387, 419]]], [traced([-235.7, 472.1], [-262.5, 440.8], [-289.3, 409.6]), traced([-281.8, 406.1], [-280.5, 390], [-287.8, 371.7])]),
				// Il commence à vingt-cinq mètres du bout du premier : le raccord de l\'un mène à l\'autre
				reach: judge([[[-290, 0], [-20, 0], [-30, -5], [10, -35], [15, -20], [290, 35]]], [traced([-55, 30], [40, -15]), traced([60, -30], [70, 10])]),
				// Il passe devant le bout du premier sans le suivre
				across: after(traced([114, -180], [104, -208], [94, -237])),
			});
		');

		foreach(['along' => 'jusqu\'au lit', 'middle' => 'sur vingt-six mètres', 'short' => 'sur dix-sept mètres'] as $key => $case) {
			$this->assertEquals(0, $result[$key]['twice'], 'aucune eau de l\'IGN ne court à côté du tracé qui suit le raccord '.$case);
			$this->assertEquals(3, count($result[$key]['rivers']), 'l\'eau va d\'un tracé à l\'autre, puis au lit, d\'un seul tenant ('.$key.') : '.json_encode($result[$key]['rivers']));
			$this->assertSound($result[$key], 1, $key, 60);
		}
		$this->assertSound($result['upstream'], -1, 'upstream', 60);
		$this->assertTrue(in_array([[84, -202], [94, -198]], $result['back']['rivers'], TRUE), 'le raccord va au bout du second tracé, pas à son flanc : '.json_encode($result['back']['rivers']));
		$this->assertEquals([0, 0, 0, [1, 1]], [$result['back']['loops'], $result['back']['hairpins'], $result['back']['stray'], $result['back']['flow']], 'sans boucle ni épingle, et l\'eau suit les deux tracés dans le même sens');
		$this->assertTrue($result['hook'] < 25, 'aucun raccord ne revient le long du tracé d\'où il part : '.$result['hook'].' m');
		$this->assertEquals(1, count(array_keys($result['facing']['rivers'], [[-289, 410], [-282, 406]], TRUE)), 'un seul raccord entre deux tracés qui se font face : '.json_encode($result['facing']['rivers']));
		$this->assertEquals(1, count(array_keys($result['reach']['rivers'], [[40, -15], [60, -30]], TRUE)), 'l\'eau ne passe qu\'une fois d\'un tracé à l\'autre : '.json_encode($result['reach']['rivers']));
		$this->assertTrue($result['along']['elbow'] < 30, 'l\'eau entre dans le lit sans coude, à trois mètres du bout du tracé : '.round($result['along']['elbow']).' degrés');
		$this->assertTrue(in_array([[94, -198], [105, -204]], $result['across']['rivers'], TRUE), 'le raccord s\'arrête au tracé qui passe devant lui : '.json_encode($result['across']['rivers']));
		$this->assertSound($result['across'], 1, 'across', 60);

	}

	/**
	 * Le lit qui croise un tracé et en longe un autre passait pour les croiser tous les deux : il restait à côté du second.
	 */
	public function testTheBedCrossesAStreamTracedAndGivesWayToTheNext(): void {

		$result = $this->bed('
			const river = [[-290, 0], [290, 0]], first = traced([-20, -40], [20, 40]);
			emit({ next: judge([river], [first, traced([10, -4], [60, -4], [110, -4])], [first]), after: judge([river], [first, traced([40, -4], [90, -4], [140, -4])], [first]), alone: judge([river], [first]) });
		');

		$this->assertEquals([[[-290, 0], [290, 0]]], $result['alone']['rivers'], 'le lit que le premier tracé croise reste entier');
		$this->assertEquals([[[-290, 0], [10, -4]], [[110, -4], [290, 0]]], $result['next']['rivers'], 'il va au bout du second tracé, qui le longe, et repart de l\'autre');
		$this->assertEquals([[[-290, 0], [40, -4]], [[140, -4], [290, 0]]], $result['after']['rivers'], 'de même quand le second commence trente mètres plus loin');
		$this->assertSound($result['next'], 1, 'next');
		$this->assertSound($result['after'], 1, 'after');

	}

	/**
	 * Deux tracés posés l'un sur l'autre, ou de part et d'autre d'une ile, revenaient à leur départ une fois mis bout à bout : un seul de leurs
	 * bouts recevait l'eau.
	 */
	public function testAStreamTracedTwiceIsFedAtBothEnds(): void {

		$result = $this->bed('
			const river = [[-190, 0], [290, 0]], points = [[0, 35], [40, 36], [80, 35]], half = [[40, 36], [80, 35]], isle = [[0, 35], [40, 60], [80, 35]], tight = [[[0, 12], [40, 14], [80, 12]], [[0, 12], [40, 30], [80, 12]]];
			const lay = (...lines) => judge([river], lines.map(line => traced(...line))).rivers;
			emit({
				alone: lay(points), same: lay(points, points), back: lay(points, [...points].reverse()), near: lay(points, [[0, 36], [40, 35], [80, 34]]), thrice: lay(points, points, points),
				half: lay(points, half), first: lay(half, points), isle: lay(points, isle), other: lay(isle, points),
				// Un troisième tracé finit sur le bras de l\'ile, à l\'un de ses points ou à son flanc
				onto: lay(points, isle, [[40, 110], [40, 60]]), flank: lay(points, isle, [[-20, 110], [20, 47.5]]), tight: [lay(...tight), lay(...tight, [[40, 110], [40, 30]])],
			});
		');

		$this->assertEquals([[[-190, 0], [290, 0]], [[0, 35], [0, 0]], [[80, 35], [80, 0]]], $result['alone'], 'un tracé à trente-cinq mètres du lit lui est relié par ses deux bouts');
		foreach(['same' => 'repassé à l\'identique', 'back' => 'repassé dans l\'autre sens', 'near' => 'repassé à un mètre près', 'thrice' => 'repassé deux fois', 'half' => 'repassé sur sa seconde moitié', 'first' => 'tracé en entier après cette moitié', 'isle' => 'doublé d\'un bras autour d\'une ile', 'onto' => 'son bras rejoint par un autre tracé', 'flank' => 'ce bras rejoint à son flanc'] as $key => $case) {
			$this->assertEquals($result['alone'], $result[$key], $case.', il reçoit la même eau');
		}
		$this->assertEquals([[-190, 0], [0, 35], [80, 35]], array_column($result['other'], 0), 'de même quand le bras le plus long est tracé le premier');
		$this->assertEquals($result['tight'][0], $result['tight'][1], 'un tracé qui finit sur le bras d\'une ile étroite n\'en repart pas vers l\'autre bras');

	}

	/**
	 * Un tracé qui s'arrête près d'une ile est relié au bras qu'il rencontre. Quand ce bras avait été dessiné après l'autre, le raccord le
	 * traversait, puis l'ile, et un affluent de l'IGN posé sur ce bras le quittait pour le tracé.
	 */
	public function testAnIsletReadsTheSameInWhicheverOrderItsArmsAreTraced(): void {

		$result = $this->bed('
			const river = [[-190, 0], [290, 0]], feeder = [[40, 200], [40, 30]];
			// Les deux bras d\'une ile étroite, et d\'une plus large et plus loin du lit
			const slim = [[[0, 12], [40, 14], [80, 12]], [[0, 12], [40, 30], [80, 12]]], wide = [[[0, 35], [40, 36], [80, 35]], [[0, 35], [40, 60], [80, 35]]];
			const lay = (rivers, ...lines) => masked(() => 500, lines.map(line => traced(...line)), rivers.map(points => stream(...points))).rivers;
			// Les lits au décimètre, puis les bouts de ceux qui touchent le point `at`
			const exact = rivers => JSON.stringify(rivers.map(({ line }) => line.map(p => [p.x, p.n].map(v => Math.round(v * 10) / 10)))), from = (rivers, [x, n]) => rivers.filter(({ line }) => [line[0], line.at(-1)].some(p => Math.hypot(p.x - x, p.n - n) < .1)).map(tips);
			const both = (rivers, at, end, start, isle = slim) => { const [a, b] = [isle, [...isle].reverse()].map(arms => lay(rivers, ...arms, [start, end])); return { same: exact(a) === exact(b), met: from(a, at) }; };
			const out = { near: {}, feeder: {} };
			for(const d of [0, 2, 4, 6, 10, 15]) {
				out.near[d] = both([river], [40, 30 + d], [40, 30 + d], [40, 130]);
				out.feeder[d] = both([river, feeder], [40, 200], [30, 30 + d], [-60, 60]);
			}
			// Un lit mène du bras le plus long de l\'ile large au tracé, que son autre bout relie à ce bras
			const around = lay([river, [[40, 60], [50, 90], [90, 90]]], ...wide, [[200, 90], [90, 90], [60, 53.5]]);
			emit({ ...out, kept: [wide, [...wide].reverse()].map(arms => exact(lay([river], ...arms)) === exact(lay([river], wide[0]))), wide: both([river], [20, 53.5], [20, 53.5], [-20, 137.5], wide), around: from(around, [80, 35]) });
		');

		$this->assertEquals([0, 2, 4, 6, 10, 15], array_keys($result['near']));
		foreach($result['near'] as $away => ['same' => $same, 'met' => $met]) {
			$this->assertTrue($same, 'un tracé à '.$away.' m : l\'eau est la même dans les deux ordres');
			$this->assertEquals(($away < 3) ? [] : [[[40, 30 + $away], [40, 30]]], $met, 'à '.$away.' m, il est relié au bras qu\'il rencontre, et à lui seul');
		}
		foreach($result['feeder'] as $away => ['same' => $same, 'met' => $met]) {
			$this->assertTrue($same, 'un affluent et un tracé à '.$away.' m : l\'eau est la même dans les deux ordres');
			$this->assertEquals([[[40, 200], [40, 30]]], $met, 'l\'affluent reste sur le bras où il se jette, un tracé à '.$away.' m');
		}
		$this->assertEquals([TRUE, TRUE], $result['kept'], 'une ile est reliée au lit comme son bras le plus court, dans les deux ordres');
		$this->assertTrue($result['wide']['same'], 'de même avec un tracé voisin');
		$this->assertEquals([[[20, 54], [22, 49]]], $result['wide']['met'], 'et le tracé s\'arrête sur elle');
		$this->assertEquals([[[80, 35], [80, 0]]], $result['around'], 'l\'ile garde son raccord au lit quand un autre lit part de son bras');

	}

	/**
	 * Un tracé qui passait le lit de quelques mètres finissait en pointe dans l'herbe.
	 */
	public function testTheBedComesToAStreamTracedJustPastIt(): void {

		$result = $this->bed('
			const river = [[-290, 0], [290, 0]], down = [[0, 60], [0, -8]];
			// Le plus long lit : ses deux bouts, son point le plus au sud, jusqu\'où il s\'écarte de sa place, et ce qui le sépare du bout sud du tracé
			const read = (points, { objects = [stream(...river)], zone = () => 500, others = [] } = {}) => {
				const element = traced(...points), end = [...element.trace].sort((a, b) => a.n - b.n)[0], { rivers } = masked(zone, [element, ...others], objects);
				const { line } = rivers.reduce((a, b) => (MapSceneDecor.lengthOf(b.line) > MapSceneDecor.lengthOf(a.line)) ? b : a);
				return { count: rivers.length, tips: tips({ line }), low: Math.round(Math.min(...line.map(p => p.n))), reach: Math.round(Math.max(0, ...line.filter(p => Math.abs(p.n) > .1).map(p => Math.abs(p.x)))), gap: Math.round(nearest([line], end).L) };
			};
			emit({
				last: read(down), first: read([...down].reverse()), barely: read([[0, 60], [0, -4]]), slanted: read([[-35, 27], [10, -8]]), judged: judge([river], [traced(...down)]),
				shallow: read([[-104, 30], [0, -8]]), beyond: read([[0, 60], [0, -13]]), wide: read(down, { objects: [{ ...stream(...river), size: 25 }] }), near: read([[6, -60], [4, -6], [0, -11]]),
				fed: read(down, { objects: [stream(...river), stream([21, 90], [21, 0])] }), source: read(down, { objects: [stream([-12, 0], [290, 0])] }), other: read(down, { others: [traced([-40, -48], [40, 32])] }), plot: read(down, { zone: plot(-10, 10, -60, -6) }),
			});
		');

		foreach(['last' => ['par son dernier bout', -8], 'first' => ['par son premier bout', -8], 'barely' => ['à quatre mètres', -4], 'slanted' => ['de biais', -8], 'shallow' => ['à vingt degrés', -8]] as $key => [$case, $low]) {
			$this->assertEquals([1, [[-290, 0], [290, 0]], $low, 0], [$result[$key]['count'], $result[$key]['tips'], $result[$key]['low'], $result[$key]['gap']], 'le lit d\'un seul tenant vient au tracé qui finit juste derrière lui, '.$case);
		}
		$this->assertTrue($result['last']['reach'] > 12 and $result['last']['reach'] < 26, 'il s\'écarte et revient sans coude, sur une vingtaine de mètres de chaque côté : '.$result['last']['reach'].' m');
		$this->assertSound($result['judged'], 1, 'judged');
		foreach([
			'beyond' => 'un tracé qui finit treize mètres derrière le lit le croise', 'wide' => 'le bout est déjà dans l\'eau d\'une rivière de vingt-cinq mètres', 'near' => 'un tracé qui s\'approche du lit et s\'en éloigne ne l\'a pas passé',
			'fed' => 'un affluent qui finit à une vingtaine de mètres garde le lit à sa place', 'source' => 'un lit qui nait à douze mètres garde sa source', 'other' => 'un bout qui touche un autre tracé a déjà de l\'eau', 'plot' => 'le lit ne vient pas sur la structure',
		] as $key => $case) {
			$this->assertEquals([0, 0], [$result[$key]['low'], $result[$key]['reach']], $case);
		}

	}

	/**
	 * Un tracé de quelques mètres, plus court que l'écart où deux eaux se touchent ou se doublent.
	 */
	public function testAStreamOfAFewMetresKeepsTheWaterOfItsEnds(): void {

		$result = $this->bed('
			const lay = (...points) => judge([[[-190, 0], [290, 0]]], [traced(...points)]);
			emit({ toward: lay([0, 36], [0, 28]), beside: lay([0, 30], [8, 30]), across: lay([0, 5], [0, -4.5]), on: lay([0, 1], [8, 1]), from: lay([-5, 1], [0, -6]) });
		');

		$this->assertEquals([[[-190, 0], [290, 0]], [[0, 28], [0, 0]]], $result['toward']['rivers'], 'tourné vers le lit à vingt-huit mètres, il s\'y jette par ce bout');
		$this->assertEquals([[-190, 0], [290, 0]], $result['beside']['rivers'][0], 'posé à trente mètres le long du lit, il le laisse entier');
		$this->assertTrue(count($result['beside']['rivers']) > 1, 'et il lui est relié');
		$this->assertEquals([[[-190, 0], [290, 0]]], $result['across']['rivers'], 'en travers du lit, il le laisse d\'un seul tenant');
		$this->assertEquals([[[-190, 0], [0, 1]], [[8, 1], [290, 0]]], $result['on']['rivers'], 'posé sur le lit, il le remplace sur sa longueur');
		$this->assertEquals([[[-190, 0], [-5, 1]], [[0, -6], [290, 0]]], $result['from']['rivers'], 'parti du lit, il le reçoit par un bout et le rend par l\'autre');
		foreach(['toward', 'beside', 'across', 'on', 'from'] as $key) {
			$this->assertSound($result[$key], 1, $key);
		}

	}

	/**
	 * L'eau de deux lieux rapprochés se touche à la coupe sans être la même : sur le terrain, des centaines de mètres les séparent.
	 */
	public function testTwoPlacesKeepTheirOwnWaterAtTheFold(): void {

		$result = $this->run('
			const lay = (elements, ...objects) => masked(() => 500, elements, objects, land(2)).rivers.map(river => [...tips(river).sort((a, b) => a[0] - b[0]), river.island]).sort((a, b) => a[2] - b[2] || a[0][0] - b[0][0]);
			const west = stream([-290, 0], [0, 0]), east = { ...stream([0, 0], [290, 0]), island: 1 };
			emit({
				alone: lay([], west, { ...east, island: 0 }), apart: lay([], west, east),
				// Chacun des deux lits reçoit un tracé
				meet: lay([traced([-60, 80], [-60, 30]), traced([60, 80], [60, 30])], west, east),
				// Un tracé posé en travers de la coupe, sur les deux lits
				across: lay([traced([-40, 2], [40, 2])], west, east),
			});
		');

		$this->assertEquals([[[-290, 0], [290, 0], 0]], $result['alone'], 'dans un même lieu, deux tronçons qui se touchent sont un seul lit');
		$this->assertEquals([[[-290, 0], [0, 0], 0], [[0, 0], [290, 0], 1]], $result['apart'], 'de deux lieux, ils restent deux lits');
		$this->assertEquals([[[-290, 0], [0, 0], 0], [[-60, 30], [-60, 0], 0], [[0, 0], [290, 0], 1], [[60, 30], [60, 0], 1]], $result['meet'], 'chaque raccord est du lieu du lit où il entre');
		$this->assertEquals([[[-290, 0], [-40, 2], 0], [[40, 2], [290, 0], 1]], $result['across'], 'le tracé posé en travers remplace la fin de l\'un et le début de l\'autre');

	}

	/**
	 * Un tracé qui s'arrête où le lit change de largeur en laissait un seul point, que la suite ne savait pas dessiner, et la scène ne
	 * s'ouvrait plus.
	 */
	public function testAStreamTracedUpToAChangeOfWidthLeavesNoLoneDot(): void {

		$result = $this->run('
			const river = (size, ...points) => ({ ...stream(...points), size });
			const L = masked(() => 500, [traced([-60, 2], [-1, 2])], [river(2.5, [-290, 0], [0, 0]), river(6, [0, 0], [290, 0])]);
			emit({ rivers: L.rivers.map(tips), lone: L.beds.some(({ line }) => line.length < 2) });
		');

		$this->assertEquals([[[-290, 0], [-60, 2]], [[-1, 2], [290, 0]]], $result['rivers'], 'le lit repart du bout du tracé, à la largeur qu\'il prend là');
		$this->assertFalse($result['lone'], 'aucun tronçon ne tient en un point');

	}

	/**
	 * L'eau de l'IGN disparaissait sous la pelouse de la structure et repartait plus loin, coupée au carré. Joué depuis `masks()`, qui
	 * pose les cours d'eau que la scène dessine.
	 */
	public function testAStreamOfTheIgnGoesRoundTheStructureWithoutACut(): void {

		$result = $this->run('
			// La structure va de x = -50 à 50 et de n = -30 à 30
			const zone = (x, n) => Math.hypot(Math.max(0, Math.abs(x) - 50), Math.max(0, Math.abs(n) - 30));
			const L = masked(zone, [], [stream([-200, 10], [200, 10])]), line = L.rivers[0].line;
			// L\'eau et sa berge, à la limite de la bande que la scène pose autour de la structure
			const clear = L.border + (2.5 + 1.2) / 2;
			const spring = masked(zone, [], [stream([0, 0], [200, 0])]);

			emit({
				runs: L.rivers.length,
				ends: [line[0], line.at(-1)].map(p => [Math.round(p.x), Math.round(p.n)]),
				dry: line.every(p => zone(p.x, p.n) > clear - 1.5),
				hole: hole(line) < 4,
				near: Math.min(...line.map(p => p.n)) > 0 && Math.max(...line.map(p => p.n)) < 30 + clear + 3,
				taper: L.rivers[0].ends,
				source: spring.rivers.map(river => [river.line[0].x > 50 + clear - 2, Math.round(river.line.at(-1).x), river.ends[0]]),
				width: spring.widths(spring.rivers[0].line, spring.rivers[0].ends).slice(0, 12).map(p => p.k).every((k, i, all) => i === 0 || k >= all[i - 1]),
			});
		');

		$this->assertEquals(1, $result['runs'], 'un ruisseau qui traverse la structure reste d\'un seul tenant');
		$this->assertEquals([[-200, 10], [200, 10]], $result['ends'], 'le contournement ne touche pas ses deux bouts');
		$this->assertTrue($result['dry'], 'aucun point du ruisseau ne passe sur la structure ni sur la pelouse qui la borde');
		$this->assertTrue($result['hole'], 'le contournement ne laisse pas de trou');
		$this->assertTrue($result['near'], 'le ruisseau passe au nord, du côté le plus proche de son lit, au bord de la structure');
		$this->assertEquals([.02, .02], $result['taper'], 'un bout qui ne rejoint rien s\'affine');
		$this->assertEquals([[TRUE, 200, .02]], $result['source'], 'un ruisseau qui nait dans la structure commence à son bord, en pointe');
		$this->assertTrue($result['width'], 'la largeur croit depuis la source');

	}

	/**
	 * Une rivière passait au sud d'une parcelle que son lit traverse à huit mètres du bord nord : le tour le plus court laissait presque toutes
	 * les planches sur l'autre rive. La parcelle, son lit et ses planches sont ceux de ce signalement, en mètres.
	 */
	public function testARiverKeepsTheBedsOnTheirBank(): void {

		$result = $this->led('
			const flip = ([x, n]) => [x, -n], turned = ({ zones, beds, river }) => ({ zones: zones.map(zone => zone.map(flip)), beds: beds.map(([x, n, ...bed]) => [x, -n - .8, ...bed]), river: river.map(flip) });
			emit({
				north: judge(parcel), back: judge({ ...parcel, river: [...parcel.river].reverse() }), south: judge(turned(parcel)),
				// La même parcelle, dont rien ne dit où elle est cultivée
				bare: judge({ ...parcel, beds: [] }), up: judge({ ...parcel, beds: [], river: [...parcel.river].reverse() }), ditch: judge({ ...parcel, kind: "fosse" }),
				// Au nord, une grande serre et huit planches courtes ; au sud, quatre planches longues sur moins de terre, et un tour plus court
				short: judge({
					zones: [[[-32, -9], [32, -9], [32, 2], [12, 2], [12, 46], [-12, 46], [-12, 2], [-32, 2]]], river: [[-290, 0], [290, 0]], shelters: [[-10, 2, 20, 40]],
					beds: [...Array.from({ length: 4 }, (_, i) => [-30, -7 + 1.5 * i, 60, .8]), ...Array.from({ length: 8 }, (_, i) => [-4, 4 + 1.5 * i, 8, .8])],
				}),
			});
		');

		foreach(['north' => 1, 'back' => 1, 'south' => -1, 'bare' => 1, 'up' => 1, 'ditch' => 1] as $case => $side) {
			$water = $result[$case];
			$this->assertEquals([1, 0], [$water['runs'], $water['loops']], 'la rivière reste d\'un seul tenant, sans boucle ('.$case.')');
			$this->assertTrue($water['middle'] * $side > 14 and $water['middle'] * $side < 26, 'elle passe du côté où son lit touche presque le bord : '.$water['middle'].' m du milieu ('.$case.')');
		}

		foreach(['north', 'back', 'south', 'ditch'] as $case) {
			$this->assertTrue($result[$case]['moved'] > 0 and $result[$case]['moved'] < .3, 'seules les planches que son lit sépare des autres changent de rive : '.$result[$case]['moved'].' ('.$case.')');
			$this->assertTrue($result[$case]['gap'] > 1, 'l\'eau ne touche aucune planche : '.$result[$case]['gap'].' m ('.$case.')');
		}

		$this->assertEquals([1, 0], [$result['short']['runs'], $result['short']['loops']], 'le tour le plus long reste d\'un seul tenant');
		$this->assertTrue($result['short']['middle'] > 42 and $result['short']['gap'] > 1, 'entre deux tours, elle prend celui qui déplace le moins de planches, même plus long et sur plus de terre : '.$result['short']['middle'].' m du milieu');

		foreach(['bare', 'up'] as $case) {
			$this->assertTrue($result[$case]['dry'] > 1, 'sans planche, elle fait le tour de la parcelle entière : '.$result[$case]['dry'].' m ('.$case.')');
		}

	}

	/**
	 * Le bout de la même parcelle n'a pas de planche : la rivière le traverse là où elle passe vraiment, sans en faire le tour.
	 */
	public function testARiverCrossesTheEndOfAPlotWithoutBeds(): void {

		$result = $this->led('
			const tip = ({ x, n }) => x < -44 && n < -8, blocks = [[-100, -60, 200, 120]].map(([x, n, w, h]) => [[x, n], [x + w, n], [x + w, n + h], [x, n + h]]);
			const rows = (n0, n1) => Array.from({ length: Math.floor((n1 - n0) / 1.5) }, (_, i) => [-90, n0 + i * 1.5, 180, .8]), straight = [[-290, 0], [290, 0]];
			emit({
				parcel: judge(parcel, tip),
				// Entre deux jardins d\'une même parcelle, écartés de dix mètres
				between: judge({ zones: blocks, beds: [...rows(-40, -4.5), ...rows(5, 40)], river: straight }),
				// Une serre sans planche dans le bout de parcelle, un hangar, puis un arbre au pied duquel elle passe
				shelter: judge({ zones: blocks, beds: rows(20, 50), shelters: [[-40, -12, 60, 16]], river: straight }),
				barn: judge({ zones: blocks, beds: rows(30, 50), river: straight, elements: [{ kit: "hangar", p: { x: 0, n: -3 }, trace: null, ring: null }] }),
				tree: judge({ zones: blocks, beds: rows(30, 50), river: straight, elements: [{ kit: "arbre", p: { x: 0, n: -3 }, trace: null, ring: null }] }),
				// Une seconde parcelle, sans planche
				second: judge({ zones: [...blocks, [[120, -30], [180, -30], [180, 20], [120, 20]]], beds: rows(30, 50), river: straight }),
			});
		');

		$this->assertTrue($result['parcel']['points'] > 10 and $result['parcel']['off'] < 3.1, 'dans la pointe sans planche, la rivière reste dans son lit : '.$result['parcel']['off'].' m');
		$this->assertTrue($result['parcel']['wet'] > 5, 'son lit y passe sur la parcelle');
		$this->assertTrue($result['between']['off'] < .1, 'elle reste dans son lit entre deux jardins');
		$this->assertTrue($result['shelter']['gap'] > 1 and $result['shelter']['off'] > 4, 'elle contourne une serre : '.$result['shelter']['gap'].' m');
		$this->assertTrue($result['barn']['shown'], 'elle contourne un bâtiment, qui l\'interromprait');
		$this->assertTrue($result['barn']['off'] > 6 and $result['barn']['off'] < 20, 'au plus court : '.$result['barn']['off'].' m');
		$this->assertTrue($result['tree']['off'] < .1, 'elle passe au pied d\'un arbre');
		$this->assertEquals([1, 0], [$result['second']['runs'], $result['second']['loops']], 'et ne se coupe pas');
		$this->assertTrue($result['second']['off'] > 20 and $result['second']['off'] < 30, 'elle contourne une parcelle sans planche par son plus petit côté : '.$result['second']['off'].' m');

	}

	/**
	 * La rivière entre dans une cour que des planches ferment de tous côtés, ou longe de près une haie plantée au bord de la parcelle : elle
	 * s'y interrompait. Elle fait le tour de la parcelle entière.
	 */
	public function testARiverGoesRoundThePlotWhenItsBedsLeaveNoWayOut(): void {

		$result = $this->led('
			const zones = [[[-100, -60], [100, -60], [100, 60], [-100, 60]]], river = [[-290, 0], [290, 0]], block = (x, length, n0, n1) => Array.from({ length: Math.floor((n1 - n0) / 1.5) }, (_, i) => [x, n0 + i * 1.5, length, .8]);
			emit({
				court: judge({ zones, river, beds: [...block(-95, 60, -50, 50), ...block(35, 60, -50, 50), ...block(-34, 68, -50, -20), ...block(-34, 68, 20, 50)] }),
				hedge: judge({ zones: [[[-100, -60], [100, -60], [100, 40], [-100, 40]]], river, beds: block(-95, 190, -56, 37), elements: [{ kit: "haie", p: { x: 0, n: 40.5 }, trace: [{ x: -90, n: 40.5 }, { x: 90, n: 40.5 }], ring: null }] }),
			});
		');

		foreach(['court', 'hedge'] as $case) {
			$this->assertEquals([1, 0], [$result[$case]['runs'], $result[$case]['loops']], 'la rivière reste d\'un seul tenant ('.$case.')');
			$this->assertTrue($result[$case]['shown'], 'rien ne la cache ('.$case.')');
			$this->assertTrue($result[$case]['gap'] > 1, 'elle ne touche aucune planche : '.$result[$case]['gap'].' m ('.$case.')');
		}

	}

	/**
	 * Le ruisseau de l'IGN et celui de l'utilisateur se suivaient côte à côte, et leur largeur changeait d'un coup là où l'un prolonge
	 * l'autre. Joué depuis `masks()`, comme le précédent.
	 */
	public function testOnlyTheStreamTracedRunsOnTheLengthBothShare(): void {

		$result = $this->run('
			const trace = [{ x: 0, n: 0 }, { x: 200, n: 0 }];
			const L = masked(() => 500, [{ kit: "cours-eau", p: { x: 0, n: 0 }, wide: 2, trace }], [{ kind: "ruisseau", size: 2.5, island: 0, points: [{ x: -100, n: 4 }, { x: 350, n: 4 }] }]);
			emit({
				beside: L.rivers.flatMap(river => MapSceneDecor.cut(river.line, 2)).filter(p => p.x > 2 && p.x < 198).length,
				rivers: L.rivers.map(river => [river.line[0], river.line.at(-1)].map(p => [Math.round(p.x), Math.round(p.n)])),
				ends: L.rivers.map(river => river.ends),
			});
		');

		$this->assertEquals(0, $result['beside'], 'sur la longueur commune, seul le tracé de l\'utilisateur reste');
		$this->assertEquals([[[-100, 4], [0, 0]], [[200, 0], [350, 4]]], $result['rivers'], 'l\'IGN garde l\'amont et l\'aval, menés aux deux bouts du tracé');
		$this->assertEquals([[.02, .8], [.8, .02]], $result['ends'], 'à chaque raccord, l\'IGN prend la largeur du tracé');

	}

	/**
	 * Le contournement retirait le bout amené au tracé, trop proche de la structure : l'eau s'arrêtait à cinq mètres du tracé et
	 * repartait cinq mètres après lui, en pointe.
	 */
	public function testAStreamTracedInTheStructureKeepsItsJunctions(): void {

		$result = $this->run('
			const zone = plot(-50, 50, -30, 30), ign = [stream([-200, 4], [-120, 4]), stream([200, 4], [-120, 4])];
			const rivers = (from, to) => masked(zone, [traced([from, 0], [to, 0])], ign).rivers.map(river => [tips(river), river.ends]);
			// Le tracé s\'arrête dans la structure, face au lit de l\'IGN qui passe au nord : contre son bord, ou à trente-huit mètres de lui
			const across = (...points) => masked(zone, [traced(...points)], [stream([-200, 45], [60, 45]), stream([60, 45], [200, 45])]).rivers.flatMap(tips).some(p => p.join() === points[0].join());
			emit({ edge: rivers(-50, 50), over: rivers(-52, 52), inside: rivers(-20, 20), across: across([48, 26], [48, -10]), deep: across([0, -8], [0, -25]) });
		');

		$this->assertEquals([[[[-200, 4], [-50, 0]], [.02, .8]], [[[50, 0], [200, 4]], [.8, .02]]], $result['edge'], 'l\'eau de l\'IGN arrive au tracé et repart de lui, à sa largeur, quand il s\'arrête au bord de la structure');
		$this->assertEquals([[[[-200, 4], [-52, 0]], [.02, .8]], [[[52, 0], [200, 4]], [.8, .02]]], $result['over'], 'de même quand il la dépasse de deux mètres');
		$this->assertEquals([[[[-200, 4], [-20, 0]], [.02, .8]], [[[20, 0], [200, 4]], [.8, .02]]], $result['inside'], 'de même quand il s\'arrête dans la structure');
		$this->assertTrue($result['across'], 'un ruisseau voisin vient au bout d\'un tracé posé dans la structure, contre son bord');
		$this->assertFalse($result['deep'], 'il ne traverse pas la structure pour trouver celui qui s\'arrête loin de son bord');

	}

	/**
	 * L'IGN coupe un cours d'eau à chaque confluent et à chaque bord de tuile : le morceau qui finissait sur la structure s'y arrêtait au
	 * lieu de la contourner, et laissait un trou de la largeur de la structure.
	 */
	public function testAStreamCutInPiecesByTheIgnGoesRoundTheStructureInOnePiece(): void {

		$result = $this->run('
			const zone = plot(-50, 50, -30, 30), trace = [traced([200, 10], [300, 10])];
			// Le second tronçon est écrit à l\'envers, et un affluent plus étroit arrive au nœud
			const pieces = [stream([-200, 10], [0, 10]), stream([200, 10], [0, 10])];
			const crossing = masked(zone, trace, pieces).rivers;
			const fed = masked(zone, trace, [...pieces, { ...stream([0, 200], [0, 10]), size: 1.5 }]).rivers.filter(river => river.wide === 2.5);
			const wider = masked(zone, trace, [pieces[0], { ...pieces[1], size: 5 }]).rivers;
			// Le long de la limite sud, à trois mètres d\'elle, avec un nœud
			const along = masked(zone, trace, [stream([-200, -33], [0, -33]), stream([0, -33], [150, -33])]).rivers;
			// Une boucle autour d\'une parcelle ronde, à trois mètres, puis décalée jusqu\'à l\'entamer d\'un côté ou de l\'autre
			const loop = shift => masked((x, n) => Math.max(0, Math.hypot(x, n) - 60), trace, [stream(...Array.from({ length: 73 }, (_, i) => [shift + 63 * Math.cos(i * Math.PI / 36), 63 * Math.sin(i * Math.PI / 36)]))]).rivers;
			const length = river => river.line.slice(1).reduce((L, p, i) => L + Math.hypot(p.x - river.line[i].x, p.n - river.line[i].n), 0);
			const dry = river => river.line.every(p => zone(p.x, p.n) > 3);

			emit({
				crossing: crossing.map(river => [tips(river).map(p => p[0]).sort((a, b) => a - b), hole(river.line) < 6, dry(river)]),
				fed: fed.map(river => [tips(river).map(p => p[0]).sort((a, b) => a - b), hole(river.line) < 6, dry(river)]),
				wider: [wider.map(river => river.wide), wider.every(dry), Math.hypot(wider[0].line.at(-1).x - wider[1].line[0].x, wider[0].line.at(-1).n - wider[1].line[0].n)],
				along: along.map(river => [Math.round(length(river)), river.line.every(p => p.n === -33 || p.x > 149)]),
				loops: [0, 12, -12].map(shift => loop(shift).map(river => length(river) > 350 && hole(river.line) < 6)),
			});
		');

		$this->assertEquals([[[-200, 200], TRUE, TRUE]], $result['crossing'], 'deux tronçons qui se touchent dans la structure la contournent d\'un seul tenant, jusqu\'au tracé de l\'utilisateur');
		$this->assertEquals([[[-200, 200], TRUE, TRUE]], $result['fed'], 'un affluent qui arrive au même nœud ne coupe pas le lit');
		$this->assertEquals([[2.5, 5], TRUE, 0], $result['wider'], 'deux tronçons de largeurs différentes gardent chacun la leur, et se touchent');
		$this->assertEquals(1, count($result['along']), 'un ruisseau qui longe la limite avec un nœud reste d\'un seul tenant');
		$this->assertTrue($result['along'][0][1], 'et reste dans son lit');
		$this->assertEquals([[TRUE], [TRUE], [TRUE]], $result['loops'], 'une boucle fermée autour d\'une parcelle reste entière, qu\'elle la longe ou l\'entame');

	}

	/**
	 * Un ruisseau qui passait entre deux parcelles écartées de huit mètres faisait le tour de l'une d'elles, à cent mètres de son lit.
	 */
	public function testAStreamBetweenTwoPlotsStaysInItsBed(): void {

		$result = $this->run('
			const west = plot(-104, -4, -28, 28), east = plot(4, 104, -28, 28), zone = (x, n) => Math.min(west(x, n), east(x, n));
			const trace = [traced([0, 200], [0, 260])];
			const between = masked(zone, trace, [stream([0, -200], [0, 0]), stream([0, 0], [0, 200])]).rivers;
			// Le même ruisseau contre une seule parcelle, qui l\'écarte de son lit
			const across = masked(zone, trace, [stream([-50, -200], [-50, 0]), stream([-50, 0], [-50, 200])]).rivers;
			const drift = (rivers, x) => Math.max(...rivers.flatMap(river => river.line).filter(p => p.n < 100).map(p => Math.abs(p.x - x)));
			// Le même entre les deux parcelles, qui en traverse une troisième plus au nord
			const north = plot(-20, 20, 60, 100), then = masked((x, n) => Math.min(zone(x, n), north(x, n)), [traced([0, 260], [0, 300])], [stream([0, -200], [0, 0]), stream([0, 0], [0, 260])]).rivers;
			const bed = then.flatMap(river => river.line).filter(p => p.n < 28);
			emit({ runs: between.length, drift: drift(between, 0), moved: drift(across, -50) > 40, bed: [then.length, Math.max(...bed.map(p => Math.abs(p.x))), then[0].line.every(p => north(p.x, p.n) > 3)] });
		');

		$this->assertEquals([1, 0], [$result['runs'], $result['drift']], 'un ruisseau qui n\'entre dans aucune parcelle reste dans son lit, même étroit entre deux');
		$this->assertTrue($result['moved'], 'celui qui traverse une parcelle en fait le tour');
		$this->assertEquals([1, 0, TRUE], $result['bed'], 'et il ne quitte son lit que devant celle qu\'il traverse');

	}

	/**
	 * Un cours d'eau mis bout à bout se jugeait à la largeur de son tronçon le plus large : un ruisseau qui passait entre deux parcelles
	 * faisait le tour de l'une d'elles parce qu'il s'élargissait en aval.
	 */
	public function testAStreamThatWidensDownstreamIsJudgedAtTheWidthOfEachPart(): void {

		$result = $this->run('
			const west = plot(-104, -4, -28, 28), east = plot(4, 104, -28, 28), between = (x, n) => Math.min(west(x, n), east(x, n));
			// Une troisième parcelle, plus au nord, à trois mètres du lit : le ruisseau la longerait, dix mètres d\'eau y entrent
			const north = plot(3, 60, 160, 200), all = (x, n) => Math.min(between(x, n), north(x, n));
			const wide = (from, to, size) => ({ ...stream(from, to), size }), trace = [traced([0, 380], [0, 420])];
			const read = (zone, upper) => {
				const rivers = masked(zone, trace, [stream([0, -200], [0, 100]), wide([0, 100], [0, 300], upper)]).rivers, points = rivers.flatMap(river => river.line);
				return {
					widths: rivers.map(river => river.wide),
					bed: Math.max(...points.filter(p => p.n < 90).map(p => Math.abs(p.x))),
					off: Math.max(...points.filter(p => p.n > 150 && p.n < 210).map(p => Math.abs(p.x))),
					dry: rivers.every(river => river.line.every(p => zone(p.x, p.n) >= river.wide / 2)),
					touch: rivers.slice(1).every((river, i) => hole([rivers[i].line.at(-1), river.line[0]]) === 0) && rivers.every(river => hole(river.line) < 12),
				};
			};
			emit({ free: read(between, 10), bitten: read(all, 10), narrow: read(all, 2.5) });
		');

		$this->assertEquals([2.5, 10], $result['free']['widths'], 'le ruisseau et son aval gardent chacun leur largeur');
		$this->assertEquals(0, $result['free']['bed'], 'le ruisseau reste dans son lit entre les deux parcelles, même s\'il s\'élargit plus loin');
		$this->assertEquals(0, $result['bitten']['bed'], 'et même si son aval contourne une parcelle');
		$this->assertTrue($result['bitten']['off'] > 2, 'la partie large s\'écarte de la parcelle où son eau entrerait');
		$this->assertTrue($result['bitten']['dry'], 'aucune eau ne passe sur la structure');
		$this->assertTrue($result['bitten']['touch'], 'et le lit ne se coupe pas');
		$this->assertEquals(0, $result['narrow']['off'], 'au même endroit, un ruisseau étroit reste dans son lit');

	}

	/**
	 * Le paysage gardait le décor de son montage : un arbre de l'IGN restait dans le bâtiment qu'on venait de poser.
	 */
	public function testTheLandscapeIsReadAgainWhenTheDecorMoved(): void {

		$result = $this->run('
			const L = land(1), mounted = [];
			const elements = [{ kit: "hangar", p: { x: 10, n: 10 } }];
			L.s = { decor: { elements } }; L.next = null; L.moved = null;
			L.print = JSON.stringify(L.placed());
			MapSceneLandscape.prototype.mount = function() { this.print = JSON.stringify(this.placed()); mounted.push(this); };
			Object.assign(L.s, { crops: { THREE: { Group: class { traverse() {} } } }, geometry: L.g }); L.plan = { structure: 7 };
			// Le geste s\'est arrêté il y a plus de REST millisecondes
			const settle = () => { L.changed(); const early = mounted.length; L.renew(); const soon = mounted.length - early; L.moved -= 1e4; L.renew(); return soon; };

			const counts = [];
			const soon = [settle()]; counts.push(mounted.length);
			elements.push({ kit: "arbre", p: { x: 50, n: 60 } });
			soon.push(settle()); counts.push(mounted.length);
			soon.push(settle()); counts.push(mounted.length);
			elements.pop();
			soon.push(settle()); counts.push(mounted.length);

			// Un montage entier, dont seuls comptent le décor lu et les gestes : l\'un entre la coupe et `masks()`, l\'autre après
			const during = (first, then) => {
				const e = { kit: "arbre", p: { x: 50, n: 60 } }, M = masked(() => 500, decor({ height: () => 0 }, [e]), []), none = function*() {}, before = mounted.length;
				for(const step of ["bounds", "paint", "water", "models", "sow", "gather", "seedMatrices", "litter"]) M[step] = none;
				Object.assign(M, { *read() { first(e); }, *raster() { then(e); }, season() {}, ground() {}, settle() {}, former: null, next: null, plan: L.plan });
				Object.assign(M.s, { still: true, crops: L.s.crops, geometry: L.g, scene: { add() {} }, attribute() {} });
				M.s.decor.narrow = none;
				run(M.steps());
				M.changed(); M.moved -= 1e4; M.renew();
				return mounted.length - before;
			};
			const stay = () => {}, away = e => { e.p = { x: 80, n: 60 }; }, back = e => { e.p = { x: 50, n: 60 }; };
			emit({ soon, counts, former: mounted[0].former === L, dropped: mounted[0].removed, last: L.next === mounted[1], during: [during(stay, stay), during(away, stay), during(away, back), during(stay, away)] });
		');

		$this->assertEquals([0, 0, 0, 0], $result['soon'], 'pendant le geste, rien ne se remonte');
		$this->assertEquals([0, 1, 1, 2], $result['counts'], 'le paysage se remonte à chaque élément posé ou retiré, et pas quand rien n\'a bougé');
		$this->assertTrue($result['former'], 'le nouveau paysage connait celui qu\'il remplace');
		$this->assertTrue($result['dropped'], 'un montage dépassé par un second geste s\'arrête');
		$this->assertTrue($result['last'], 'le dernier geste l\'emporte');
		$this->assertEquals([0, 1, 1, 1], $result['during'], 'un élément déplacé pendant le montage, puis remis ou non, fait relire le paysage');

	}

	/**
	 * Le détour changeait de distance avec la largeur du tronçon le plus proche : une rivière large qui se resserrait contre la structure
	 * manquait son arrivée et se coupait, ou posait un coin d'eau sur la parcelle.
	 */
	public function testAWideRiverThatNarrowsAgainstTheStructureGoesRoundItInOnePiece(): void {

		$result = $this->run('
			const zone = plot(-50, 50, -30, 30), trace = [traced([0, 380], [0, 420])];
			const read = (n, sizes) => {
				const at = [-300, 0, 300], rivers = masked(zone, trace, sizes.map((size, i) => ({ ...stream([at[i], n], [at[i + 1], n]), size }))).rivers;
				return {
					widths: rivers.map(river => river.wide),
					dry: rivers.every(river => river.line.every(p => zone(p.x, p.n) >= river.wide / 2)),
					touch: rivers.slice(1).every((river, i) => hole([rivers[i].line.at(-1), river.line[0]]) === 0) && rivers.every(river => hole(river.line) < 12),
					tips: [tips(rivers[0])[0], tips(rivers.at(-1))[1]],
				};
			};
			// Le lit passe à dix mètres de la parcelle, puis dedans ; le large est en amont, puis en aval
			emit({ beside: read(40, [32.5, 2.5]), back: read(40, [2.5, 32.5]), through: read(10, [32.5, 10]), largest: read(10, [50, 32.5]) });
		');

		foreach(['beside' => [[32.5, 2.5], 40], 'back' => [[2.5, 32.5], 40], 'through' => [[32.5, 10], 10], 'largest' => [[50, 32.5], 10]] as $case => [$widths, $north]) {
			$this->assertEquals($widths, $result[$case]['widths'], $case.' : chaque tronçon garde sa largeur');
			$this->assertTrue($result[$case]['dry'], $case.' : aucune eau ne passe sur la structure');
			$this->assertTrue($result[$case]['touch'], $case.' : le lit ne se coupe pas');
			$this->assertEquals([[-300, $north], [300, $north]], $result[$case]['tips'], $case.' : la rivière va d\'un bout à l\'autre de son lit');
		}

	}

	/**
	 * La mention citait la BD TOPO et le RPG dès l'ouverture de la page, plusieurs secondes avant que le paysage ne se voie, puis une fois
	 * ses arbres placés, une seconde après que son sol se voyait.
	 */
	public function testTheSourcesOfTheLandscapeAreNamedAsSoonAsItsGroundShows(): void {

		$result = $this->run('
			const node = () => { const hidden = new Set(); return { classList: { toggle: (name, on) => on ? hidden.add(name) : hidden.delete(name) }, shown: () => hidden.has("hide") === false }; };
			const sources = { relief: node(), landscape: node() }, attribution = { ...node(), qs: (selector, then) => then(sources[selector.match(/source="(\\w+)"/)[1]]) };
			const scene = Object.assign(Object.create(MapScene.prototype), { scene: {}, landscape: null, openingFramed: true, landscaped: true, decor: { *narrow() {} }, geometry: { relief: null }, container: { qs: (selector, then) => then(attribution) } });
			const read = () => attribution.shown() && sources.landscape.shown();

			let lay = null, mounted = null;
			MapSceneLandscape.load = () => Promise.resolve({});
			MapSceneLandscape.shown = () => true;
			MapSceneLandscape.prototype.dispose = () => {};
			// Le sol entre par la vraie étape, sans ce qu\'il dessine ; les arbres finissent le montage
			for(const name of ["ground", "settle"]) MapSceneLandscape.prototype[name] = () => {};
			MapSceneLandscape.prototype.mount = function() { lay = () => run(this.surface()); return new Promise(resolve => { mounted = () => { this.mounted = true; resolve(this); }; }); };
			Object.assign(scene, { scene: { add() {} }, crops: { THREE: { Group: class {} } } });

			(async () => {
				const wait = () => new Promise(resolve => setTimeout(resolve));
				scene.attribute();
				const off = read();
				scene.mountLandscape({ structure: 7 });
				await wait();
				scene.attribute();
				const during = [scene.landscape !== null, read()];
				lay();
				const ground = read();
				mounted();
				await wait();
				const on = read();
				scene.landscape = null;
				scene.attribute();
				emit({ off, during, ground, on, gone: read() });
			})();
		');

		$this->assertFalse($result['off'], 'sans paysage, ses sources ne se lisent pas');
		$this->assertEquals([TRUE, FALSE], $result['during'], 'pendant qu\'il se calcule non plus');
		$this->assertTrue($result['ground'], 'elles se lisent dès que son sol se voit, sans attendre ses arbres');
		$this->assertTrue($result['on'], 'et une fois qu\'il est monté');
		$this->assertFalse($result['gone'], 'et repartent avec lui');

	}

	/**
	 * Un geste fait pendant que le paysage se remontait se notait sur l'ancien, libéré à l'échange : les arbres de l'IGN restaient dans le
	 * second bâtiment jusqu'au geste suivant.
	 */
	public function testAMoveMadeWhileTheLandscapeIsReadAgainIsNotLost(): void {

		$result = $this->run('
			const P = MapSceneLandscape.prototype, wait = ms => new Promise(resolve => setTimeout(resolve, ms));
			// Le montage, son découpage et l\'échange sont les vrais, comme la lecture du décor. Ne manquent que les étapes qui dessinent, sans
			// canevas sous node ; `raster()` tient le montage ouvert le temps d\'un geste
			let open = false;
			for(const name of ["read", "paint", "models", "sow", "seedMatrices", "litter", "water", "gather"]) P[name] = function*() {};
			for(const name of ["season", "ground"]) P[name] = () => {};
			P.raster = function*() { while(open) yield; };
			P.field = function*() { return new Float32Array(this.N * this.N).fill(500); };
			P.objects = [];
			MapSceneLandscape.GRID = 100; MapSceneLandscape.REST = 200;

			const elements = [{ kit: "hangar", p: { x: 10, n: 10 } }], corners = [{ x: -50, n: -50 }, { x: 50, n: -50 }, { x: 50, n: 50 }];
			const s = {
				decor: decor({ height: () => 0 }, elements), meadow: { bar() {} }, sign: null, scene: { add() {}, remove() {} }, attribute() {}, crops: { THREE: { Group: class { traverse() {} } } },
				geometry: { land: { islands: [0], moved: () => corners }, beds: [], zones: new Map(), plots: new Map() },
			};
			const pose = x => { elements.push({ kit: "hangar", p: { x, n: 80 } }); s.landscape.changed(); };
			// La scène appelle `renew()` à chaque image du paysage montré
			const until = async done => { for(let k = 0; k < 300 && done() === false; k++) { s.landscape.renew(); await wait(10); } return done(); };

			(async () => {
				const first = s.landscape = new MapSceneLandscape(s, { structure: 7 }, {});
				await first.mount();
				open = true;
				pose(20);
				const started = await until(() => first.next?.elements?.length === 2);
				pose(40);
				open = false;
				const swapped = await until(() => s.landscape !== first);
				const second = s.landscape;
				second.renew();
				const early = second.next !== null, before = second.elements.length;
				await until(() => s.landscape !== second);
				const last = s.landscape;
				await wait(300);
				last.renew();
				emit({ started, swapped, removed: first.removed, before, early, after: last.elements.length, quiet: last.next === null });
			})();
		');

		$this->assertTrue($result['started'], 'le premier geste relance un montage');
		$this->assertTrue($result['swapped'] and $result['removed'], 'le paysage monté prend la place de l\'ancien');
		$this->assertEquals(2, $result['before'], 'il ne porte pas le second geste, fait après sa lecture du décor');
		$this->assertFalse($result['early'], 'et attend la fin du geste pour se relire');
		$this->assertEquals(3, $result['after'], 'le second geste est lu à son tour');
		$this->assertTrue($result['quiet'], 'et rien ne se remonte ensuite');

	}

	public function testAPathOfTheIgnGivesWayToThePathTraced(): void {

		$result = $this->run('
			const trace = [{ x: 0, n: 0 }, { x: 200, n: 0 }], along = [{ x: -100, n: 12 }, { x: 300, n: 12 }];
			const roads = (kit, kind) => masked(() => 500, [{ kit, p: trace[0], wide: 2, trace }], [{ kind, size: 0, island: 0, points: along }]).roads;
			const beside = list => list.map(road => MapSceneDecor.cut(road.line, 2).filter(p => p.x > 20 && p.x < 180).length > 0).includes(true);
			const L = land(1);
			// Un chemin de l\'IGN qui quitte le tracé, s\'en écarte de trente mètres et y revient
			const walk = masked(() => 500, [{ kit: "chemin", p: trace[0], wide: 2, trace }], [{ kind: "chemin", size: 0, island: 0, points: [[-100, 5], [60, 5], [80, 30], [120, 30], [140, 5], [300, 5]].map(([x, n]) => ({ x, n })) }]).roads;
			// Un chemin tracé d\'un trait, puis en deux fois, à dix-neuf mètres de celui de l\'IGN
			const strokes = (...xs) => masked(() => 500, xs.slice(1).map((x, k) => ({ kit: "chemin", p: { x: xs[k], n: 0 }, wide: 2, trace: [{ x: xs[k], n: 0 }, { x, n: 0 }] })), [{ kind: "chemin", size: 0, island: 0, points: [{ x: -100, n: 19 }, { x: 300, n: 19 }] }]).roads.map(({ line }) => [line[0], line.at(-1)]);
			emit({ strokes: [strokes(0, 50), strokes(0, 25, 50)], path: beside(roads("chemin", "chemin")), kept: roads("chemin", "chemin").length, road: beside(roads("chemin", "route")), stream: beside(roads("cours-eau", "chemin")), walk: walk.length });
		');

		$this->assertFalse($result['path'], 'sur la longueur commune, seul le chemin de l\'utilisateur reste');
		$this->assertEquals(2, $result['kept'], 'le chemin de l\'IGN garde ses deux morceaux d\'avant et d\'après');
		$this->assertTrue($result['road'], 'une route de l\'IGN ne s\'efface pas devant un chemin');
		$this->assertTrue($result['stream'], 'un chemin de l\'IGN qui longe un cours d\'eau tracé reste');
		$this->assertEquals(2, count($result['strokes'][0]), 'un chemin tracé sur cinquante mètres prend sa longueur à celui de l\'IGN');
		$this->assertEquals($result['strokes'][0], $result['strokes'][1], 'tracé en deux fois, il lui prend la même');
		$this->assertEquals(3, $result['walk'], 'la boucle qu\'un chemin de l\'IGN fait d\'un côté du tracé reste, là où un bras d\'eau se retire');

	}

	/**
	 * Un bout de chemin ou de ruisseau restait seul dans le pré, là où la suite de l'IGN s'efface devant le tracé de l'utilisateur.
	 */
	public function testAnIsolatedRemnantOfTheIgnIsNotDrawn(): void {

		$result = $this->run('
			const path = (...points) => ({ ...stream(...points), kind: "chemin" });
			const user = (kit, ...points) => ({ ...traced(...points), kit });
			// Les tronçons dessinés, par leur premier point
			const drawn = (objects, elements = []) => { const L = masked(() => 500, elements, objects); return [...L.roads, ...L.rivers].map(o => Math.round(o.line[0].x) + 0).sort((a, b) => a - b); };
			const A = MapSceneLandscape.ALONE;

			emit({
				path: [drawn([path([0, 0], [A - 1, 0])]), drawn([path([0, 0], [A + 1, 0])])],
				stream: [drawn([stream([0, 0], [A - 1, 0])]), drawn([stream([0, 0], [A + 1, 0])])],
				chained: drawn([path([0, 0], [25, 0]), path([25, 0], [50, 0]), path([50, 0], [50, 30])]),
				group: drawn([path([0, 0], [20, 0]), path([20, 0], [20, 30])]),
				network: drawn([path([0, 0], [10, 0]), path([10, -100], [10, 100])]),
				edge: drawn([path([560, 0], [599, 0])]),
				one: [drawn([path([0, 0], [0, 40])], [user("chemin", [-200, 0], [200, 0])]), drawn([stream([0, 0], [0, 40])], [user("cours-eau", [-200, 0], [200, 0])])],
				two: drawn([path([0, 0], [0, 40])], [user("chemin", [-200, 0], [200, 0]), user("route", [-200, 40], [200, 40])]),
				relay: drawn([path([0, 0], [0, 20]), path([0, 20], [0, 40])], [user("chemin", [-200, 0], [200, 0]), user("route", [-200, 40], [200, 40])]),
				shore: [2, 4].map(gap => drawn([stream([0, 0], [40 - gap, 0]), { ...stream([40, -20], [80, -20], [80, 20], [40, 20]), kind: "eau", shut: [] }])),
				lake: drawn([stream([0, 0], [40, 0]), { ...stream([40, -20], [80, -20], [80, 20], [40, 20]), kind: "eau", shut: [] }]),
			});
		');

		$this->assertEquals([[], [0]], $result['path'], 'un chemin seul au milieu du pré ne se dessine qu\'à partir de ALONE mètres');
		$this->assertEquals([[], [0]], $result['stream'], 'un ruisseau de même');
		$this->assertEquals([0, 25, 50], $result['chained'], 'des tronçons courts bout à bout comptent ensemble');
		$this->assertEquals([], $result['group'], 'et se retirent ensemble quand ils restent trop courts');
		$this->assertEquals([0, 10], $result['network'], 'un tronçon court raccordé à un long reste');
		$this->assertEquals([560], $result['edge'], 'comme celui qui sort du paysage');
		$this->assertEquals([[], []], $result['one'], 'au bout d\'un seul tracé de l\'utilisateur, c\'est un reste');
		$this->assertEquals([0], $result['two'], 'entre deux de ses tracés, il mène de l\'un à l\'autre et reste');
		$this->assertEquals([0, 0], $result['relay'], 'même en plusieurs morceaux');
		$this->assertEquals([[0], []], $result['shore'], 'un ruisseau court qui s\'arrête à moins de MEET mètres d\'un plan d\'eau reste, plus loin il se retire');
		$this->assertEquals([0], $result['lake'], 'un ruisseau court qui va à un plan d\'eau reste');

	}

	/**
	 * L'eau et la berge de l'IGN s'arrêtaient net de part et d'autre d'un chemin de l'utilisateur. Le chemin et la route se tracent sur
	 * un sol en pente, où l'eau prend ailleurs la hauteur de la rive la plus haute.
	 */
	public function testAStreamOfTheIgnRunsUnderThePathTraced(): void {

		$result = $this->three('
			const ground = (x, n) => .05 * x + .08 * n;
			// Le ruisseau suit n = 0 ; `trace` le croise en x = 0
			const flood = (kit, wide) => {
				const trace = [{ x: 0, n: -30 }, { x: 0, n: 30 }], L = masked(() => 500, kit ? [{ kit, p: trace[0], wide, trace }] : [], [stream([-90, 0], [90, 0])]);
				let mesh;
				// L\'eau d\'abord, puis ce qui se pose dessus
				Object.assign(L, { T: THREE, disposables: [], group: { add: added => mesh ??= added }, inside: () => true, fringe: () => 1, decor: (x, n) => kit ? MapSceneLandscape.nearest([trace], { x, n }).L - (wide ?? 2) / 2 - 1 : 1e3 });
				L.g.height = ground;
				Object.assign(L.s.decor, { material: { gradientMap: null }, bridgeCuts: () => ({ ramps: 2.4 }), raise: () => new THREE.BufferGeometry(), mark: piece => piece, addons: { mergeGeometries: ([piece]) => piece } });
				run(L.water());

				// Les triangles de l\'eau, bleus, et ceux de la berge
				const { position, color } = mesh.geometry.attributes, faces = [];
				for(let i = 0; i < mesh.geometry.index.count; i += 3) {
					const [a, b, c] = [0, 1, 2].map(k => mesh.geometry.index.getX(i + k));
					faces.push({ blue: color.getZ(a) > color.getX(a), at: [a, b, c].map(k => [position.getX(k), -position.getZ(k), position.getY(k)]) });
				}
				// La hauteur de l\'eau ou de la berge au-dessus du sol en un point, null où il n\'y en a pas
				const lift = (x, n, blue) => {
					const found = faces.filter(face => face.blue === blue).flatMap(({ at: [[ax, an, ay], [bx, bn, by], [cx, cn, cy]] }) => {
						const d = (bn - cn) * (ax - cx) + (cx - bx) * (an - cn), u = ((bn - cn) * (x - cx) + (cx - bx) * (n - cn)) / d, v = ((cn - an) * (x - cx) + (ax - cx) * (n - cn)) / d;
						return u > -1e-6 && v > -1e-6 && u + v < 1 + 1e-6 ? [u * ay + v * by + (1 - u - v) * cy - ground(x, n)] : [];
					});
					return found.length ? Math.max(...found) : null;
				};
				const span = (from, to, step) => Array.from({ length: Math.round((to - from) / step) + 1 }, (_, i) => from + i * step);
				const half = (wide ?? MapSceneDecor.KITS[kit]?.wide ?? 2) / 2 + .5;
				const crossed = span(-half, half, .25).flatMap(x => span(-1.8, 1.8, .2).flatMap(n => [lift(x, n, true), lift(x, n, false)])).filter(value => value !== null);

				return {
					hole: span(-75, 75, .5).filter(x => lift(x, 0, true) === null || lift(x, 0, false) === null).length,
					crossed: [crossed.length, Math.min(...crossed), Math.max(...crossed)],
					away: lift(40, 0, true),
					faces: faces.length,
				};
			};
			const plain = flood(null);
			emit({ plain, path: flood("chemin", 2), road: flood("route"), fence: flood("cloture"), tracks: [MapSceneDecor.TRACK, MapSceneDecor.ROAD].map(layers => Math.min(...layers.map(([, lift]) => lift))) });
		');

		foreach(['path' => 'chemin', 'road' => 'route'] as $case => $name) {
			$this->assertEquals(0, $result[$case]['hole'], $name.' : l\'eau et sa berge passent d\'un seul tenant');
			$this->assertTrue($result[$case]['crossed'][1] > 0, $name.' : l\'eau reste au-dessus du sol sous lui : '.$result[$case]['crossed'][1].' m');
			$this->assertTrue($result[$case]['crossed'][2] < $result['tracks'][$case === 'path' ? 0 : 1], $name.' : il se voit par-dessus l\'eau, qui monte à '.$result[$case]['crossed'][2].' m');
			$this->assertEquals($result['plain']['faces'], $result[$case]['faces'], $name.' : le croisement ne coute aucun triangle');
			$this->assertEquals($result['plain']['away'], $result[$case]['away'], $name.' : loin de lui, l\'eau garde sa hauteur');
		}
		$this->assertTrue($result['plain']['away'] > max($result['tracks']), 'ailleurs, l\'eau passe au-dessus de la rive la plus haute');
		$this->assertTrue($result['fence']['hole'] > 0, 'une clôture arrête toujours l\'eau');

	}

	/**
	 * Des fleurs flottaient sur la rivière et des touffes poussaient au milieu de la route : le pré du plan ne connaissait pas ce que le
	 * paysage pose, et le semis du paysage lisait un chemin de 2,5 m sur une grille de 4.
	 */
	public function testNothingGrowsOnAPathNorInTheWater(): void {

		$result = $this->run('
			const lake = { ...stream([100, 100], [160, 100], [160, 160], [100, 160]), kind: "eau", shut: [] };
			const L = masked(() => 500, [], [{ ...stream([-300, -41.3], [300, -57.9]), kind: "chemin" }, stream([-300, 41.3], [300, 57.9]), lake]);
			let barred = null;
			// La vraie grille des distances se peint au canvas : ici, tout est près de l\'eau, et le tour de l\'étang décide
			L.dWater.fill(0);
			Object.assign(L, { random: () => .5 });
			run(L.raster());
			Object.assign(L.s, { meadow: { bar: rule => barred = rule } });
			L.settle();

			// Le milieu du chemin et du ruisseau, tous les mètres, l\'étang, et le pré à cinq mètres d\'eux
			const along = line => MapSceneDecor.cut(line, 1).slice(8, -8), path = along(L.trails[0].line), river = along(L.rivers[0].bed);
			const aside = (line, by) => line.map(({ x, n }) => ({ x, n: n + by }));
			const pond = [[130, 130], [103, 130], [130, 157]].map(([x, n]) => ({ x, n }));
			const share = (points, rule) => points.filter(rule).length / points.length;
			const sown = ({ x, n }) => L.free(x, n, 0, .1);
			emit({
				counted: [path.length, river.length],
				meadow: [path, river, pond].map(points => share(points, barred)), sown: [path, river, pond].map(points => share(points, sown)),
				beside: [aside(path, -5), aside(river, 5), [{ x: 130, n: 170 }]].map(points => [share(points, barred), share(points, sown)]),
			});
		');

		$this->assertTrue(min($result['counted']) > 300, 'le chemin et le ruisseau se sondent sur toute leur longueur');
		$this->assertEquals([1, 1, 1], $result['meadow'], 'aucune touffe ni fleur du plan sur le chemin, dans le ruisseau ni dans l\'étang');
		$this->assertEquals([0, 0, 0], $result['sown'], 'et rien du paysage ne s\'y sème');
		$this->assertEquals([[0, 1], [0, 1], [0, 1]], $result['beside'], 'à côté, le pré et le semis reprennent');

	}

	/**
	 * Un champ rayé était semé de fleurs et de touffes : celles du pré du plan, et celles que le paysage donnait à un pré de fauche. L'IGN
	 * donne aussi en culture le sol de la structure, que le paysage ne peint pas : le pré du plan y reste.
	 */
	public function testNoFlowerGrowsInACultivatedField(): void {

		$result = $this->sown('
			const tilled = ["fauche", "ble", "mais", "colza", "tournesol", "verger", "vigne"], wild = ["prairie", "friche", "jachere", "lande", "bois"];
			// Douze parcelles en rond, un ruisseau à travers la première, et un blé sous la structure et ses abords
			const places = new Map([...tilled, ...wild].map((kind, i) => [kind, [150 * Math.cos(i * Math.PI / 6), 150 * Math.sin(i * Math.PI / 6)]]));
			const parcels = [...places].map(([kind, [x, n]]) => ({ kind, points: square(x, n, 27) })), bed = [{ x: 150, n: -40 }, { x: 150, n: 40 }];
			const only = [...parcels, { kind: "ble", points: square(0, 0, 60) }, { kind: "ruisseau", size: 2.5, points: bed }].map((o, i) => ({ size: 0, island: 0, cuts: [], seed: 7919 * (i + 3), ...o }));
			const { L } = await grow(null, { only });
			let barred = null;
			Object.assign(L.s, { meadow: { bar: rule => barred = rule } });
			L.settle();

			const grid = (x, n, half) => Array.from({ length: 121 }, (_, i) => ({ x: x + (i % 11 / 5 - 1) * half, n: n + (Math.floor(i / 11) / 5 - 1) * half }));
			const gap = p => nearest([bed], p).L, dry = p => gap(p) > 10, share = points => points.filter(barred).length / points.length;
			const plants = L.kinds.filter(({ family, name }) => family === "near" && name !== "roseau").flatMap(({ items }) => items);
			const grown = (kind, keep) => plants.filter(p => away(square(...places.get(kind), 27), p) === 0 && keep(p)).length;
			const all = (kinds, f) => Object.fromEntries(kinds.map(kind => [kind, f(kind)]));
			emit({
				tilled: all(tilled, kind => [share(grid(...places.get(kind), 24).filter(dry)), grown(kind, dry)]),
				wild: all(wild, kind => share(grid(...places.get(kind), 24))), sown: all(["prairie", "friche", "jachere"], kind => grown(kind, dry)),
				bank: [share([-20, -10, 0, 10, 20].flatMap(n => [{ x: 146.8, n }, { x: 153.2, n }])), grown("fauche", p => gap(p) < 6)],
				structure: share(grid(0, 0, 38)), around: share(grid(0, 0, 58).filter(({ x, n }) => Math.max(Math.abs(x), Math.abs(n)) > 46)),
			});
		');

		foreach($result['tilled'] as $kind => $seen) {
			$this->assertEquals([1, 0], $seen, $kind.' : le pré du plan n\'y pousse nulle part, et le paysage n\'y sème ni fleur ni touffe');
		}
		$this->assertEquals(['prairie' => 0, 'friche' => 0, 'jachere' => 0, 'lande' => 0, 'bois' => 0], $result['wild'], 'une prairie, une friche, une jachère, une lande et un bois gardent le pré du plan');
		$this->assertTrue(min($result['sown']) > 20, 'et ce que le paysage y sème : '.json_encode($result['sown']));
		$this->assertEquals(0, $result['bank'][0], 'l\'herbe fraiche du bord de l\'eau garde le pré du plan au milieu d\'un pré de fauche');
		$this->assertTrue($result['bank'][1] > 5, 'et ses '.$result['bank'][1].' fleurs et touffes');
		$this->assertEquals([0, 1], [$result['structure'], $result['around']], 'le pré du plan reste sur le sol de la structure, et le champ commence à son bord');

	}

	/**
	 * Les branches d'un bois sortaient toutes le 2 novembre : un jour changeait la vue d'un coup. Elles rentrent une à une au printemps, celles
	 * qui sont entre deux houppiers avant qu'ils soient pleins, sans quoi l'arbre se lirait mort au milieu des feuilles.
	 */
	public function testTheBranchesOfAWoodComeOutOneTreeAfterAnother(): void {

		$result = $this->sheds('
			const winter = seen("2026-01-15"), summer = seen("2026-07-15"), all = [...winter.bare], autumn = days("2026-10-15", 47), spring = days("2026-03-01", 75);
			// Les branches qu\'un jour ajoute et celles qu\'il retire, en part de celles de l\'hiver
			const steps = list => list.slice(1).map((day, i) => [[day, list[i]], [list[i], day]].map(([one, other]) => all.filter(key => one.bare.has(key) && other.bare.has(key) === false).length / all.length));
			emit({
				winter: [all.length, all.filter(key => crowns.has(key) === false).length, winter.leafy.size], summer: [summer.bare.size, summer.leafy.size],
				ends: [autumn.at(0), autumn.at(-1), spring.at(0), spring.at(-1)].map(({ bare }) => bare.size / all.length),
				out: Math.max(...steps(autumn).map(([more]) => more)), back: Math.max(...steps(autumn).map(([, less]) => less), ...steps(spring).map(([more]) => more)),
				spring: Math.max(...[true, false].map(own => { const some = all.filter(key => crowns.has(key) === own); return Math.max(...spring.slice(1).map(({ bare }, i) => some.filter(key => spring[i].bare.has(key) && bare.has(key) === false).length / some.length)); })),
				days: steps(autumn).filter(([more]) => more > 0).length, late: ((bare) => all.filter(key => crowns.has(key) === false && bare.has(key) === false).length)(seen("2026-11-01").bare),
				alone: ["2026-04-04", "2026-04-15", "2026-04-26"].map(seen).map(({ bare }) => all.filter(key => crowns.has(key) === false && bare.has(key)).length),
			});
		');

		[$count, $alone, $crowns] = $result['winter'];
		$this->assertTrue($count > 200 and $alone > 50, 'l\'hiver, '.$count.' arbres nus, dont '.$alone.' entre deux houppiers');
		$this->assertEquals(0, $crowns, 'et aucun houppier');
		$this->assertTrue($result['summer'][0] === 0 and $result['summer'][1] > 100, 'l\'été, '.$result['summer'][1].' houppiers et aucune branche');
		$this->assertEquals([0, 1, 1, 0], $result['ends'], 'l\'automne les sort toutes et le printemps les rentre toutes');
		$this->assertTrue($result['out'] < .12, 'un jour d\'automne en sort au plus '.round(100 * $result['out'], 1).' %');
		$this->assertTrue($result['days'] > 20, 'elles sortent sur '.$result['days'].' jours');
		$this->assertEquals(0, $result['late'], 'le 1er novembre, au tiers de la chute, celles qui sont entre deux houppiers sont toutes sorties');
		$this->assertTrue($result['spring'] < .12, 'un jour de printemps en rentre au plus '.round(100 * $result['spring'], 1).' %, entre deux houppiers comme sous le sien');
		$this->assertTrue($result['alone'][0] === $alone and $result['alone'][1] > $alone * .3 and $result['alone'][1] < $alone * .8 and $result['alone'][2] === 0, 'entre deux houppiers, elles y sont toutes le 4 avril, et plus aucune le 26 : '.json_encode($result['alone']));
		$this->assertEquals(0, $result['back'], 'aucune ne rentre à l\'automne ni ne ressort au printemps');

	}

	/**
	 * Les branches perçaient des houppiers encore presque pleins. Chacune attend que le sien ait fondu, au jour où le décor le dessine, et
	 * un houppier qui a presque disparu n'est plus sans elles. Le printemps dure : un houppier y garde les siennes jusqu'aux trois dixièmes
	 * de sa taille, sans quoi il resterait des jours une boule de feuilles sur un tronc.
	 */
	public function testNoBranchPiercesAWholeCrown(): void {

		$result = $this->sheds('
			const D = shed(), early = new Set(), missing = new Set(), wrong = new Set(), melting = new Set();
			for(const day of [...days("2026-10-15", 47), ...days("2026-03-01", 75)]) {
				D.season(day.date, [1, .9, .8]); D.glide(0);
				for(const [key, late] of crowns) {
					const left = D.leaves(late);
					if(left > 0 && left < 1) melting.add(key);
					if(left > .7 && day.bare.has(key)) early.add(day.date);
					if(day.leafy.has(key) !== (left > 0)) wrong.add(day.date);
					if(left < (day.date < "2026-06" ? .3 : .05) && day.bare.has(key) === false) missing.add(day.date);
				}
			}
			emit({ crowns: crowns.size, melting: melting.size, late: new Set(crowns.values()).size, early: [...early], missing: [...missing], wrong: [...wrong] });
		');

		$this->assertTrue($result['crowns'] > 100 and $result['late'] > 3, $result['crowns'].' houppiers doublés d\'un arbre nu, de '.$result['late'].' retards');
		$this->assertEquals($result['crowns'], $result['melting'], 'chacun est vu pendant qu\'il fond');
		$this->assertEquals([], $result['early'], 'aucun n\'a ses branches tant qu\'il lui reste plus des sept dixièmes de ses feuilles');
		$this->assertEquals([], $result['missing'], 'chacun a les siennes avant sa dernière feuille, et au printemps tant qu\'il n\'a pas les trois dixièmes de sa taille');
		$this->assertEquals([], $result['wrong'], 'et se dessine tant qu\'il en a une');

	}

	/**
	 * Une aubépine passait d'un jour à l'autre d'un buisson aux trois quarts de sa taille en moyenne à un buisson plein et en fleurs, toutes le 20 avril, et
	 * toutes défleurissaient le 2 juin.
	 */
	public function testAHawthornFlowersOnceInFullLeaf(): void {

		$result = $this->sheds('
			const D = shed(), forms = [L.epine, L.epineverte], feetOf = L.epine.items.map(({ x, n }) => key(x, -n)), small = new Set(), shared = new Set(), flowers = new Map(feetOf.map(foot => [foot, []]));
			for(const { date } of days("2026-01-01", 365)) {
				seen(date); D.season(date, [1, .9, .8]); D.glide(0);
				const [flower, green] = forms.map(k => new Set(feet(k)));
				for(const { x, n, late } of L.epine.items) {
					const foot = key(x, -n);
					if(flower.has(foot)) flowers.get(foot).push(date);
					if(flower.has(foot) && D.leaves(late) < 1) small.add(date);
					if(flower.has(foot) === green.has(foot)) shared.add(date);
				}
			}
			const each = [...flowers.values()], tally = read => each.map(read).reduce((sum, date) => ({ ...sum, [date]: (sum[date] ?? 0) + 1 }), {});
			emit({ count: feetOf.length, small: [...small], shared: [...shared], first: tally(dates => dates.at(0)), last: tally(dates => dates.at(-1)), days: each.map(dates => dates.length), spans: each.map(dates => (Date.parse(dates.at(-1)) - Date.parse(dates.at(0))) / 864e5 + 1) });
		');

		$count = $result['count'];
		$this->assertTrue($count > 7, $count.' aubépines');
		$this->assertEquals([], $result['small'], 'aucune ne fleurit avant sa dernière feuille');
		$this->assertEquals([], $result['shared'], 'chaque jour de l\'année, chacune se dessine une fois et une seule, verte ou en fleurs');
		$this->assertEquals($result['spans'], $result['days'], 'chacune fleurit une seule fois, sans repasser au vert entre deux jours');

		foreach(['first' => ['2026-04-30', '2026-05-07', 'fleurissent'], 'last' => ['2026-06-01', '2026-06-08', 'sont en fleurs pour la dernière fois']] as $side => [$from, $to, $what]) {
			$dates = $result[$side];
			$this->assertTrue(min(array_keys($dates)) >= $from and max(array_keys($dates)) <= $to, 'elles '.$what.' du '.$from.' au '.$to.' : '.json_encode($dates));
			$this->assertTrue(count($dates) > 3 and max($dates) <= $count / 2, 'l\'une après l\'autre, jamais plus de la moitié le même jour : '.json_encode($dates));
		}

	}

	/**
	 * Un bois entier verdissait en quatre jours, chaque sorte d'arbre ayant un seul retard : chaque pied a maintenant le sien, comme un arbre du
	 * décor, et le nuanceur du bois le suit comme celui du décor.
	 */
	public function testEachTreeOfAWoodHasItsOwnSeason(): void {

		$result = $this->sheds('
			const D = shed(), shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
			MapSceneLandscape.prototype.receded.call(L, D.material).onBeforeCompile(shader);
			// Ce qui reste d\'une feuille, d\'après les lignes du nuanceur, qui se lisent comme du JavaScript une fois leurs types ôtés
			const [lines] = shader.vertexShader.match(/float fall = [^]*?vDecorLeft = [^;]*;/), { decorAutumn, decorSpring } = D.seasonUniforms;
			const left = new Function("season", "pLate", "decorAutumn", "decorSpring", "smoothstep", "abs", "let vDecorLeft; " + lines.replace(/\bfloat /g, "let ") + " return vDecorLeft;");
			const gaps = [], lates = Array.from({ length: MapSceneDecor.calendar().late }, (_, late) => late), melting = new Set();
			for(let day = 0; day < 365; day++) {
				D.season(new Date(Date.UTC(2026, 0, 1 + day)).toISOString().slice(0, 10), [1, .9, .8]); D.glide(0);
				for(const late of lates) {
					const drawn = left({ x: MapSceneDecor.SEASON_LEAF, y: 99, z: .3 }, { x: late }, decorAutumn.value, decorSpring.value, MapScene.smooth, Math.abs);
					gaps.push(Math.abs(drawn - D.leaves(late)));
					if(drawn > 0 && drawn < 1) melting.add(late);
				}
			}
			// Ce que la carte lit de chaque pied dessiné, quand des houppiers n\'ont plus une feuille, dans une vue qui coupe le bois, contre le
			// retard de ce pied
			const read = [.4, 5, 14].map(px => {
				step(px);
				const { drawn, whole } = slice("2026-11-08", "2026-11-19");
				return { part: drawn.length / whole, lates: new Set(drawn.map(({ own }) => own)).size, wrong: drawn.filter(({ own, card }) => own !== card).length };
			});
			// Le même arbre de loin, de près et nu
			const own = new Map();
			for(const { items } of L.kinds.filter(({ leafy, bare }) => leafy || bare)) for(const { x, n, late } of items) own.set(key(x, -n), (own.get(key(x, -n)) ?? new Set()).add(late));
			emit({ read, gap: Math.max(...gaps), melting: melting.size, shares: lates.map(late => [...crowns.values()].filter(value => value === late).length / crowns.size), torn: [...own.values()].filter(({ size }) => size > 1).length, apart: [...crowns].filter(([foot, late]) => own.get(foot).has(late) === false).length, crowns: crowns.size, turned: shader.vertexShader.includes("vSeason = vec3(season.x, pLate.x, season.z);") });
		');

		$this->assertTrue($result['gap'] < 1e-9, 'chaque jour et à chaque retard, il reste d\'un houppier du bois ce qui reste d\'un arbre du décor, à '.$result['gap'].' près');
		$this->assertEquals(count($result['shares']), $result['melting'], 'chaque retard est vu pendant qu\'il fond');
		$this->assertTrue(min($result['shares']) > .04 and max($result['shares']) < .25, 'les '.$result['crowns'].' houppiers se partagent les retards : '.json_encode($result['shares']));
		$this->assertEquals([0, 0], [$result['torn'], $result['apart']], 'un arbre garde le sien de loin, de près et nu');

		foreach($result['read'] as ['part' => $part, 'lates' => $lates]) {
			$this->assertTrue($part > 0 and $part < .8 and $lates > 3, 'la vue coupe le bois, elle en garde '.round(100 * $part).' %, de '.$lates.' retards');
		}
		$this->assertEquals([0, 0, 0], array_column($result['read'], 'wrong'), 'de loin comme de près, la carte graphique lit pour chaque houppier dessiné le retard de son pied');
		$this->assertTrue($result['turned'], 'sa couleur d\'automne le suit aussi');

	}

	/**
	 * Tant que les houppiers fondent, un bois se dessine deux fois, en feuilles et nu : une vue large passait de 295 000 triangles à 819 000. Les
	 * cultures s'allègent d'après ce que cette vue dessinerait (`spare()`).
	 */
	public function testAFarWoodStaysLightWhileItSheds(): void {

		$result = $this->sheds('
			const { spare } = MapSceneLandscape.prototype;
			const look = (date, x) => { camera.position.x = x; camera.updateMatrixWorld(); L.season(date); L.view = ""; cull.call(L); return L.tris; };
			const weights = Array.from({ length: 365 }, (_, i) => { const date = new Date(Date.UTC(2026, 0, 1 + i)).toISOString().slice(0, 10), whole = look(date, 0); return { date, whole, empty: look(date, 5000), spare: spare.call(L) }; });
			const { whole: summer } = weights.find(({ date }) => date === "2026-07-15"), worst = weights.reduce((worst, day) => day.whole > worst.whole ? day : worst);
			// Les arbres et les haies nus d\'un jour, à chaque recul
			const forms = date => [.4, 1.9, 2, 4.9, 5].map(px => { step(px); look(date, 0); return L.kinds.filter(({ bare }) => bare).flatMap(k => feet(k).map(foot => foot + k.family)).sort(); });
			// L\'hiver, pendant que sortent les arbres entre deux houppiers, puis ceux des houppiers, et pendant que les uns et les autres rentrent
			const seasons = ["2026-01-15", "2026-10-28", "2026-11-08", "2026-04-15"].map(forms), twice = list => list.filter((foot, i) => foot === list[i - 1]).length, moved = ([first, ...others]) => others.map(list => new Set(list).symmetricDifference(new Set(first)).size);
			emit({ summer, worst, unsaid: weights.filter(({ whole, empty, spare }) => empty !== 0 || whole !== spare).map(({ date }) => date), feet: seasons.map(([first]) => first.length), twice: seasons.flat().map(twice), moved: seasons.map(moved), light: Object.fromEntries(L.kinds.filter(({ bare, twin }) => bare && twin).map(({ name, twin, tri }) => [name, tri / L[twin[0]].tri])) });
		');

		$this->assertTrue($result['summer'] > 5000, 'l\'été, '.$result['summer'].' triangles');
		$this->assertTrue($result['worst']['whole'] < 3 * $result['summer'], 'au pire jour, le '.$result['worst']['date'].', '.$result['worst']['whole']);
		$this->assertEquals([], $result['unsaid'], 'chaque jour, ce que la vue large dessinerait est ce qu\'elle dessine');

		$this->assertEquals(['numasse', 'fourrenu'], array_keys($result['light']), 'au coeur d\'un bois et dans une haie, l\'arbre nu a une forme de loin');
		$this->assertTrue(max($result['light']) < .55, 'qui pèse à peine plus de la moitié de celle de près au plus : '.json_encode($result['light']));

		[$winter, $october, $november, $april] = $result['feet'];
		$this->assertTrue($winter > 200 and $winter > $november and $november > $october and $october > 50 and $winter > $april and $april > 50, $winter.' arbres et haies nus l\'hiver, '.$october.' le 28 octobre, '.$november.' le 8 novembre, '.$april.' le 15 avril');
		$this->assertEquals(array_fill(0, 20, 0), $result['twice'], 'aucun n\'a deux formes, à aucun recul');
		$this->assertEquals(array_fill(0, 4, [0, 0, 0, 0]), $result['moved'], 'l\'hiver comme pendant la chute et la pousse, ce sont les mêmes à tout recul');

	}

	/**
	 * Le sol peignait des fleurs dans un champ : celles de la parcelle, et sous sa couleur la trace de celles du pré qu'il couvre. La palette dit
	 * au nuanceur quel sol est cultivé. Son rendu se juge à l'écran, ce test tient ce qu'il lit.
	 */
	public function testTheGroundPaintsNoFlowerInACultivatedField(): void {

		$result = $this->run('
			const grounds = ["prairie", "bois", "friche", "lande", "jachere", "fauche", "verger", "ble", "mais", "colza", "tournesol", "vigne"];
			const color = () => ({ setRGB() {} }), soil = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" };
			const L = Object.assign(land(1), {
				T: { SRGBColorSpace: "srgb", Vector3: class {} }, s: socle(soil), time: { value: 0 }, texPal: {}, texPalData: {}, pal: new Uint8Array(1024), palData: new Uint8Array(1024),
				ways: { meadow: color(), wet: color(), litter: color() }, leaves: grounds.map((ground, i) => ({ id: i + 1, ground, pick: 0, tone: 1, angle: 0 })),
			});
			MapScene.meadowTexture(soil, {});
			L.ground();
			const shader = { uniforms: {}, vertexShader: "", fragmentShader: "void main() {\n#include <emissivemap_fragment>\n}" };
			soil.onBeforeCompile(shader, null);
			const text = shader.fragmentShader, floor = Number(text.match(/bool tilled = c\.a > ([\d.]+);/)?.[1]);
			const read = date => { L.season(date); return L.leaves.filter(({ id }) => L.pal[id * 4 + 3] / 255 > floor).map(({ ground }) => ground); };
			// Le pré se retient après ses brins et avant sa première fleur, et le champ le lit ensuite
			const steps = ["mShade += ", "meadowBare = diffuseColor.rgb;", "meadowHash(mSquare)", "dot(meadowBare, seen)", "(tilled ? held.y : held.x)"].map(part => text.indexOf(part));
			emit({ tilled: [read("2026-01-08"), read("2026-06-18")], order: steps.slice(0, 4), held: steps[4] > 0, own: ["if(tilled) d.a = -.001;", "pd.a < 0. ? 0. : step(meadowHash(cell + 1.), dense * .55)"].every(part => text.includes(part)) });
		');

		$tilled = ['fauche', 'verger', 'ble', 'mais', 'colza', 'tournesol', 'vigne'];
		$this->assertEquals([$tilled, $tilled], $result['tilled'], 'en janvier comme en juin, le nuanceur tient pour cultivés les champs, et pas la jachère ni le pré');
		$order = $result['order'];
		sort($order);
		$this->assertTrue($order === $result['order'] and $order[0] >= 0, 'le pré se retient entre ses brins et ses fleurs, avant que le champ ne le lise : '.json_encode($result['order']));
		$this->assertEquals([TRUE, TRUE], [$result['held'], $result['own']], 'un champ cultivé prend le pré sans ses fleurs, et n\'en peint aucune');

	}

	/**
	 * Une rivière était doublée d'une tache bleue, que la carte du sol peignait plus large que sa berge. L'eau se dessine à part : la carte
	 * n'en porte que l'herbe fraiche de la rive.
	 */
	public function testTheGroundPaintsNoWaterAroundTheRiver(): void {

		$result = $this->three('
			const lake = { ...stream([100, 100], [160, 100], [160, 160], [100, 160]), kind: "eau", shut: [] };
			const L = masked(() => 500, [], [stream([-300, 0], [300, 0]), lake]);
			Object.assign(L, { T: THREE, disposables: [], random: () => .5 });
			// La distance au ruisseau, que la vraie grille peint au canvas
			L.dWater.forEach((_, c, grid) => { grid[c] = Math.max(0, Math.abs(L.H - (Math.floor(c / L.N) + .5) * L.step) - 1.25); });
			run(L.raster());
			run(L.paint());
			L.season("2026-06-24");
			const M = MapSceneLandscape.TEX, texel = (x, n) => (Math.floor((L.H - n) / L.px) * M + Math.floor((x + L.H) / L.px)) * 4;
			// La matière d\'un texel, et la couleur que sa parcelle y pose
			const read = (x, n) => { const o = texel(x, n), id = (L.map[o] + 256 * L.map[o + 1]) * 4; return { fresh: L.map[o + 3] & 127, bare: L.pal[id + 3] === 0, blue: L.pal[id + 2] > L.pal[id + 1] }; };
			// De l\'axe du ruisseau à dix mètres de lui, et dix mètres de pré au bord de l\'étang, que son eau ne couvre pas
			const across = Array.from({ length: 40 }, (_, k) => [read(-100, k / 4), read(99 - k / 4, 130)]).flat();
			emit({ codes: [...new Set(across.map(({ fresh }) => fresh))].sort(), blue: across.filter(({ blue }) => blue).length, bare: across.every(({ bare }) => bare), far: read(-100, 60).fresh, pond: read(130, 130).blue });
		');

		$this->assertEquals([0, 1], $result['codes'], 'de l\'eau au pré, la carte du sol ne porte que l\'herbe de la rive, sans code d\'eau ni de chemin');
		$this->assertEquals([0, TRUE], [$result['blue'], $result['bare']], 'et aucun texel bleu, ni d\'une autre couleur que le pré');
		$this->assertTrue($result['pond'], 'le fond de l\'étang, lui, est bleu');
		$this->assertEquals(0, $result['far'], 'loin de l\'eau, le pré reste le pré');

	}

	/**
	 * Des bouts de route s'arrêtaient net à quelques mètres d'une autre, ou au milieu du pré.
	 */
	public function testAPathJoinsTheOneItReachesOrFades(): void {

		$result = $this->run('
			const path = (...points) => ({ ...stream(...points), kind: "chemin" }), house = { ...stream([-4, 204], [4, 204], [4, 212], [-4, 212]), kind: "maison" };
			const { LEAD, STOP } = MapSceneLandscape;
			// Le chemin qui monte vers le nord depuis `gap` mètres au-dessus de celui qui va d\'ouest en est, d\'un bord à l\'autre du paysage
			const rising = (gap, ...more) => {
				const L = masked(() => 500, [], [path([-599, 0], [599, 0]), path([0, gap], [0, 200]), ...more]), trail = L.trails.find(({ line }) => MapSceneDecor.extent(line).n1 > 100);
				const low = trail.line[0].n < trail.line.at(-1).n ? 0 : 1;
				return { foot: Math.round(trail.line.at(-low).n * 10) / 10 + 0, ends: [trail.ends[low], trail.ends[1 - low]], code: trail.code & 12, low };
			};
			// Une boucle de deux cents mètres, qui revient à cinq mètres du chemin d\'où elle part
			const [loop] = masked(() => 500, [], [path([-599, -100], [50, -100], [50, 0], [-50, 0], [-50, -95])]).trails;
			const fades = ({ code, low }) => code === (low === 0 ? 8 : 4);
			const near = rising(LEAD - 2), far = rising(LEAD + 20), home = rising(LEAD - 2, house);
			// La même maison contre la structure, que le paysage ne pose donc pas
			const [absent] = masked(plot(-50, 50, 214, 300), [], [path([0, 20], [0, 200]), house]).trails.map(({ line, ends }) => ends[line[0].n < line.at(-1).n ? 1 : 0]);

			// Ce que le paysage ajoute au bout nord d\'un chemin de l\'utilisateur, à `gap` mètres d\'un chemin de l\'IGN ou d\'un autre des siens, le
			// bout sud menant déjà quelque part : la longueur de la ligne et ses bouts
			const user = (...points) => ({ ...traced(...points), kit: "chemin" }), across = n => [[-599, n], [599, n]], garden = [{ x: -3, n: 16 }, { x: 3, n: 16 }, { x: 3, n: 30 }, { x: -3, n: 30 }];
			const added = (brought, elements, beds = []) => {
				const L = land(1);
				L.g.corners = bed => bed;
				const trails = masked(() => 500, [user([0, -60], [0, 0]), user([-20, -60], [20, -60]), ...elements], brought, L, beds).trails.filter(({ line }) => line[0].x === 0 && line[0].n === 0);
				return trails.map(({ line, ends }) => [Math.round(MapSceneDecor.lengthOf(line)), ends]);
			};
			const lead = [added([path(...across(LEAD - 2))], []), added([path(...across(LEAD + 5))], []), added([], [user(...across(LEAD / 2 - 1))]), added([], [user(...across(LEAD / 2 + 5))]), added([], [], [garden]), added([], [], [garden.map(({ x, n }) => ({ x, n: n - 12 }))])];

			// Ce qui part d\'une route sur `length` mètres, sans rien au bout ou jusqu\'à une maison
			const stub = (length, ...more) => masked(() => 500, [], [path([-599, 0], [599, 0]), path([0, 0], [0, length]), ...more]).trails.length - 1;
			const { FADE } = MapSceneLandscape, stubs = [stub(FADE - 5), stub(FADE + 20), stub(FADE - 5, { ...stream([-4, FADE], [4, FADE], [4, FADE + 8], [-4, FADE + 8]), kind: "maison" })];

			// Un chemin qui s\'arrête à quatre mètres de la structure, seul, long de douze mètres ou de sept, ou devant une maison dessinée
			const entry = (length, ...more) => masked(plot(-50, 50, 214, 300), [], [path([-599, 210 - length], [599, 210 - length]), path([0, 210 - length], [0, 210]), ...more]).trails.filter(({ line }) => MapSceneDecor.extent(line).n1 > 209).map(({ ends, code, line }) => { const at = (line.at(-1).n > 209) ? 1 : 0; return [ends[at], (code & 48) === 16 * (at + 1)]; });
			const gate = [entry(100), entry(12), entry(7), entry(100, { ...stream([-14, 192], [-6, 192], [-6, 200], [-14, 200]), kind: "maison" })];

			emit({ gate, near, far, home, absent, faded: [fades(near), fades(far), fades(home)], loop: [Math.round(loop.line.at(-1).n), loop.ends], lead, stubs });
		');

		$this->assertEquals(0.0, (float)$result['near']['foot'], 'à moins de LEAD mètres, il va jusqu\'à l\'autre');
		$this->assertEquals([1, 0], $result['near']['ends'], 'son autre bout, seul dans le pré, s\'efface');
		$this->assertEquals([0, 0], $result['far']['ends'], 'plus loin, il ne s\'invente pas de raccord et s\'efface aux deux bouts');
		$this->assertEquals([1, 1], $result['home']['ends'], 'un chemin qui mène à une maison garde son bout entier');
		$this->assertEquals(0, $result['absent'], 'il s\'efface quand cette maison ne se dessine pas');
		$this->assertEquals([TRUE, FALSE, FALSE], $result['faded'], 'le nuanceur reçoit le bout qui s\'efface dans le nom de la ligne, et lui seul');
		$this->assertEquals([-100, [1, 1]], $result['loop'], 'un chemin qui boucle se raccorde à lui-même');
		$this->assertEquals([[10, [1, 1]]], $result['lead'][0], 'du bout d\'un chemin tracé à dix mètres d\'un autre, une amorce va jusqu\'à lui');
		$this->assertEquals([[9, [1, 0]]], $result['lead'][1], 'à dix-sept mètres, le chemin tracé se perd dans l\'herbe au lieu de le rejoindre');
		$this->assertEquals([[[5, [1, 1]]], [[9, [1, 0]]]], [$result['lead'][2], $result['lead'][3]], 'entre deux chemins tracés, l\'amorce porte deux fois moins loin');
		$this->assertEquals([[[9, [1, 0]]], []], [$result['lead'][4], $result['lead'][5]], 'une planche à quatre mètres ne laisse pas la place de s\'effacer, et rien ne s\'ajoute');
		$this->assertEquals([[[0, TRUE]], [[0, TRUE]], []], array_slice($result['gate'], 0, 3), 'contre la structure, il s\'efface sur TAIL mètres, et ne se dessine pas plus court');
		$this->assertEquals([[1, FALSE]], $result['gate'][3], 'et y garde son bout entier au pied d\'une maison dessinée');
		$this->assertEquals([0, 1, 1], $result['stubs'], 'un moignon trop court pour s\'effacer ne se dessine pas, sauf s\'il mène à une maison');

	}

	/**
	 * Une amorce de moins de deux mètres ne se dessinait pas, et laissait un trou d'herbe entre deux chemins.
	 */
	public function testAShortPathIsDrawn(): void {

		$result = $this->run('
			const mat = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" };
			const shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <emissivemap_fragment>" }, L = land(1);
			Object.assign(L, { T: { Vector3: class {} }, s: socle(mat), time: { value: 0 }, ways: {}, disposables: [] });
			L.ground();
			mat.onBeforeCompile(shader, null);
			const [kept, full] = [/\bkept = (min\(.*\));/, /\bwhole = (max\(.*\));/].map(line => shader.fragmentShader.match(line)[1]);
			// Ce que le sol dessine d\'un point à `run` mètres du départ d\'une ligne de `length` mètres, dont le bout s\'efface ou non
			const read = (code, length, run) => new Function("code", "run", "rest", "m", "min", "max", "const whole = " + full + "; return " + kept)(code, run, length - run, { z: length }, Math.min, Math.max), shown = (length, run, fades) => read(fades ? 8 : 0, length, run);
			const { TAIL, FADE } = MapSceneLandscape;
			// À quelle distance de son bout un chemin de cent mètres se voit entier, loin de la structure puis contre elle, au départ et à l\'arrivée
			const reach = (code, from) => Array.from({ length: 100 }, (_, far) => far).find(far => read(code, 100, from ? far : 100 - far) >= 1);
			// Un chemin que la structure coupe en deux, et un autre plus loin : le nom que le nuanceur donne à chaque morceau
			const across = [[[-599, 0], [300, 0]], [[-599, 200], [599, 200]]].map(points => ({ ...stream(...points), kind: "chemin" })), { trails } = masked(plot(-50, 50, -50, 50), [], across);
			const name = new Function("code", "return " + shader.fragmentShader.match(/\bown = \(i < count\) \? (.+) : -1;/)[1]), [cut, other] = [0, 200].map(n => trails.filter(({ line }) => line[0].n === n));
			emit({ codes: new Set(cut.map(({ code }) => code)).size, names: [cut.length, new Set(cut.map(({ code }) => name(code))).size, other.some(({ code }) => name(code) === name(cut[0].code))], short: [shown(.9, .1, false), shown(.9, .8, false)], long: [shown(100, 50, true), shown(100, 100, true)], small: [shown(.9, 0, true), shown(.9, .9, true)], reach: [reach(4, true), reach(8, false), reach(4 + 16, true), reach(8 + 32, false)], told: [FADE, FADE, TAIL, TAIL] });
		');

		$this->assertTrue(min($result['short']) >= 1, 'une ligne de moins d\'un mètre se dessine entière : '.json_encode($result['short']));
		$this->assertTrue($result['long'][0] >= 1 and $result['long'][1] === 0, 'le bout d\'un long chemin s\'efface : '.json_encode($result['long']));
		$this->assertTrue($result['small'][0] > .5 and $result['small'][1] === 0, 'celui d\'une ligne courte aussi : '.json_encode($result['small']));
		$this->assertEquals([2, [2, 1, FALSE]], [$result['codes'], $result['names']], 'les deux morceaux d\'un chemin portent un même nom, leurs bouts effacés autrement ou non, et un autre chemin le sien');
		$this->assertEquals($result['told'], $result['reach'], 'sur FADE mètres loin de la structure, sur TAIL contre elle, à l\'un et l\'autre bout');

	}

	/**
	 * Le tracé de l'IGN a des coudes nets. Il s'arrondit sans qu'une route s'écarte de plus d'un mètre de sa place.
	 */
	public function testAPathIsRoundedWithinAMetreOfItsPlace(): void {

		$result = $this->run('
			const G = vm.runInContext("ScenePlanGeometry", context), line = [[0, 0], [60, 0], [60, 60], [120, 90]].map(([x, n]) => ({ x, n }));
			const turns = run => run.slice(1, -1).map((p, i) => { const a = G.norm(G.sub(p, run[i])), b = G.norm(G.sub(run[i + 2], p)); return Math.acos(Math.min(1, G.dot(a, b))) * 180 / Math.PI; });
			const round = MapSceneLandscape.rounded(line), off = round.map(p => MapSceneLandscape.nearest([line], p).L);
			emit({ sharp: Math.max(...turns(line)), soft: Math.max(...turns(round)), corner: MapSceneLandscape.nearest([round], line[1]).L, off: Math.max(...off), ends: [round[0], round.at(-1)] });
		');

		$this->assertEquals(90.0, round($result['sharp']), 'le tracé de ce test a un angle droit');
		$this->assertTrue($result['soft'] < 15, 'aucun coude n\'en reste un : '.round($result['soft']).'°');
		$this->assertTrue($result['off'] <= 1 and $result['corner'] > .5 and $result['corner'] <= 1.001, 'la route reste à moins d\'un mètre de sa place, au coude aussi : '.round($result['off'], 2).' et '.round($result['corner'], 2).' m');
		$this->assertEquals([['x' => 0, 'n' => 0], ['x' => 120, 'n' => 90]], $result['ends'], 'et ses deux bouts ne bougent pas');

	}

	/**
	 * Un plan d'eau finissait en ligne droite sans berge là où il passe d'un lieu à l'autre. La couture de deux tuiles de l'IGN, elle,
	 * ne se voit pas : l'eau y continue.
	 */
	public function testALakeHasAShoreAtTheFoldAndNoneBetweenTwoTiles(): void {

		$result = $this->run('
			const water = (points, island = 0) => ({ ...stream(...points), kind: "eau", shut: [], island });
			// Le nom des segments de rive le long de x = 0, et de ceux qui en sont loin
			const rims = L => {
				const codes = { seam: new Set(), shore: new Set() }, { data, count, C } = L.basin;
				for(let k = 0; k < count; k++) { const [ax, bx] = [data[k * 8] + C.x, data[k * 8 + 2] + C.x], code = data[k * 8 + 7]; if(Math.max(Math.abs(ax), Math.abs(bx)) < .5) codes.seam.add(code); else if(Math.min(Math.abs(ax), Math.abs(bx)) > 3) codes.shore.add(code); }
				return [[...codes.seam], [...codes.shore]];
			};
			const wet = L => { L.dWater.fill(0); return [-10, -2, 2, 10].map(x => L.shore(x, 3) < 0); };

			// Un étang à cheval sur la coupe, lu une fois par chacun des deux lieux
			const both = land(2), round = Array.from({ length: 24 }, (_, k) => [30 * Math.cos(k * Math.PI / 12), 20 * Math.sin(k * Math.PI / 12)]);
			const folded = masked(() => 500, [], [water(round, 1)], both);
			// Le même étang, coupé en deux par le bord d\'une tuile
			const tiled = masked(() => 500, [], [water([[-30, -20], [0, -20], [0, 20], [-30, 20]]), water([[0, -20], [30, -20], [30, 20], [0, 20]])]);
			emit({ folded: rims(folded), foldedWet: wet(folded), west: Math.min(...folded.lakes.flat().map(p => p.x)), tiled: rims(tiled), tiledWet: wet(tiled) });
		');

		$this->assertEquals([[0], [0]], $result['folded'], 'le bord d\'un étang à la coupe est une rive comme les autres');
		$this->assertTrue($result['west'] > -1, 'l\'étang d\'un lieu ne déborde pas dans l\'autre');
		$this->assertEquals([FALSE, FALSE, TRUE, TRUE], $result['foldedWet'], 'et rien ne prend le pré d\'en face pour de l\'eau');
		$this->assertEquals([[1], [0]], $result['tiled'], 'la couture de deux tuiles porte un autre nom que la rive, sans sable');
		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $result['tiledWet'], 'l\'eau continue de l\'une à l\'autre');

	}

	/**
	 * Un plan d'eau que le carré du paysage coupe se perdait en brouillard dans l'herbe. Il se lit de tuile en tuile jusqu'à sa rive, et là
	 * où la donnée s'arrête, il se ferme en deçà par une rive irrégulière.
	 */
	public function testALakeIsReadToItsShorePastTheLandscape(): void {

		$result = $this->run('
			// Deux tuiles d\'un kilomètre côte à côte, et rien au-delà ; le paysage s\'arrête à 600 m
			const L = land(1), [east, north] = [kx / 80, ky / 110];
			const pond = (tile, x0, x1, n0, n1) => ["eau", 0, [[x0, n0], [x1, n0], [x1, n1], [x0, n1]].flatMap(([x, n]) => [x / east - tile, n / north])];
			L.plan = { center: [3, 45] };
			L.source = { divisions: { lng: 80, lat: 110 }, scale: 1, tiles: [
				{ x: 240, y: 4950, features: [pond(0, 500, east, 100, 200), pond(0, 700, 760, 300, 360), pond(0, 100, 300, 500, north)] },
				{ x: 241, y: 4950, features: [pond(1, east, 1500, 100, 200), pond(1, 1600, 1700, 100, 200)] },
			] };
			run(L.read());

			const { C, H, cells, data } = masked(() => 500, [], L.objects, L).basin, M = MapSceneLandscape.CELLS;
			// Ce que le nuanceur dit d\'un point : le milieu de sa case est dans l\'eau ou non, et chaque rive passée de lui au point change de côté
			const wet = ([x, n]) => {
				const p = { x: x - C.x, n: C.n - n }, [i, j] = [p.x, p.n].map(v => Math.floor((v / H / 2 + .5) * M)), at = (j * M + i) * 2;
				if(Math.max(Math.abs(p.x), Math.abs(p.n)) >= H) return false;
				const middle = { x: ((i + .5) / M * 2 - 1) * H, n: ((j + .5) / M * 2 - 1) * H }, rims = Array.from({ length: Math.floor(cells[at + 1]) }, (_, k) => data.slice((cells[at] + k) * 8, (cells[at] + k) * 8 + 4));
				return rims.reduce((within, [ax, an, bx, bn]) => vm.runInContext("ScenePlanGeometry", context).crosses(middle, p, { x: ax, n: an }, { x: bx, n: bn }) ? !within : within, cells[at + 1] % 1 > .25);
			};
			const top = L.lakes.flat().filter(p => p.n > 800 && p.x > 110 && p.x < 290).map(p => north - p.n);
			emit({
				inside: wet([550.3, 150.2]), beyond: [[650.3, 150.2], [980.1, 111.3], [990.2, 150.4], [1499.4, 150.2], [200.3, 700.9]].map(wet),
				dry: [[550.3, 210.2], [1500.6, 150.2], [980.1, 99.4], [400.3, 700.9], [730.2, 330.3], [1650.4, 150.2], [200.3, north - 3]].map(wet),
				edge: Math.min(...top), wave: Math.max(...top) - Math.min(...top),
			});
		');

		$this->assertTrue($result['inside'], 'le plan d\'eau se dessine dans le paysage');
		$this->assertEquals([TRUE, TRUE, TRUE, TRUE, TRUE], $result['beyond'], 'et au-delà, jusqu\'à sa rive, dans la tuile d\'à côté aussi');
		$this->assertEquals([FALSE, FALSE, FALSE, FALSE, FALSE, FALSE, FALSE], $result['dry'], 'pas plus loin que sa rive, et sans les étangs qui n\'entrent pas dans le paysage');
		$this->assertTrue($result['edge'] >= 5, 'il se ferme avant le bord de la donnée : '.round($result['edge'], 1).' m');
		$this->assertTrue($result['wave'] > 5, 'par une rive irrégulière : '.round($result['wave'], 1).' m d\'écart');

	}

	/**
	 * Le sol s'efface au bord du paysage, et l'eau s'effaçait avec lui.
	 */
	public function testALakeDoesNotFadeWithTheLandscape(): void {

		$result = $this->run('
			const mat = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" };
			const shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <emissivemap_fragment>" }, L = land(1);
			Object.assign(L, { T: { Vector3: class {} }, s: socle(mat), time: { value: 0 }, ways: {}, disposables: [], foot: null, roseau: { items: [] }, saule: { items: [] } });
			L.g.height = () => 0;
			L.ground();
			mat.onBeforeCompile(shader, null);
			const [, line] = shader.fragmentShader.match(/laid = (.*?);/);
			// L\'eau d\'un point à `far` mètres du milieu, `drawn` étant ce qu\'il reste du paysage et `a` ce que la carte y peint
			const laid = (far, drawn, a) => new Function("away", "drawn", "pc", "pBox", "max", "smoothstep", "return " + line)({ x: far, y: 0 }, drawn, { a }, { z: 1200 }, Math.max, (a, b, v) => Math.max(0, Math.min(1, (v - a) / (b - a))));
			for(let n = 0; n < 50; n++) { L.add(L.roseau, 580, n, 1, 0); L.add(L.saule, 590, n, 1, 0); }
			// Où le pré se calcule : partout, sauf au large d\'une eau qui le recouvre tout entier
			const [, open] = shader.fragmentShader.match(/if\((within == false .*?)\) \{/), meadow = (within, shore, laid) => new Function("within", "shore", "laid", "return " + open)(within, shore, laid);
			emit({
				water: [laid(0, 1, 1), laid(560, .3, 1), laid(590, 0, 1), laid(700, 0, 0)], under: laid(0, 1, 0), reeds: L.roseau.items.length, willows: L.saule.items.length,
				meadow: [meadow(true, false, 1), meadow(true, true, 1), meadow(false, false, 1), meadow(true, false, 0), meadow(true, false, .5)],
			});
		');

		$this->assertEquals([1, 1, 1, 1], $result['water'], 'l\'eau est entière au milieu du paysage, dans son fondu, et au-delà');
		$this->assertEquals(0, $result['under'], 'elle s\'arrête là où la carte ne peint pas, comme sous une parcelle');
		$this->assertEquals([50, 0], [$result['reeds'], $result['willows']], 'les roseaux de sa rive restent avec elle, pas les arbres');
		$this->assertEquals([FALSE, TRUE, TRUE, TRUE, TRUE], $result['meadow'], 'le pré ne se calcule pas au large ; il se calcule à la rive, à terre, sous une parcelle et au bord de celle-ci');

	}

	/**
	 * Coupé entre deux îlots, un plan d'eau n'y laissait parfois qu'un éclat de quelques mètres, qui se lit comme une tache.
	 */
	public function testASliverOfALakeIsNotDrawn(): void {

		$result = $this->run('
			const water = (x0, x1, n0, n1) => ({ ...stream([x0, n0], [x1, n0], [x1, n1], [x0, n1]), kind: "eau", shut: [] });
			// Le lieu 0 est à l\'ouest de la coupe, en x = 0
			const drawn = (...ponds) => masked(() => 500, [], ponds, land(2)).lakes.map(lake => Math.round(Math.min(...lake.map(p => p.x))));
			emit({ gone: [drawn(water(20, 60, -10, 10)), drawn(water(-60, -60, 0, 0))], sliver: drawn(water(-5, 60, -10, 10)), part: drawn(water(-20, 60, -10, 10)), small: drawn(water(-108, -100, 0, 8)), carried: drawn(water(-5, 60, -10, 10), water(-60, -5, -10, 10)).sort() });
		');

		$this->assertEquals([[], []], $result['gone'], 'un étang que la coupe emporte tout entier ne laisse rien, un étang sans surface non plus');
		$this->assertEquals([], $result['sliver'], 'cent mètres carrés d\'un étang coupé ne se dessinent pas');
		$this->assertEquals([-20], $result['part'], 'quatre cents, si');
		$this->assertEquals([-108], $result['small'], 'une mare entière reste, si petite soit-elle');
		$this->assertEquals([-5, -60], $result['carried'], 'et le bout d\'un plan d\'eau que la tuile voisine prolonge reste avec lui');

	}

	/**
	 * L'IGN arrête un ruisseau au milieu du fossé où il se jette, ou contre sa berge : l'eau va de l'un à l'autre dans les deux cas. Et un
	 * cours d'eau n'a pas de coude.
	 */
	public function testAStreamRunsIntoTheOneItReaches(): void {

		$result = $this->run('
			const ditch = { ...stream([-90, 0], [90, 0]), kind: "fosse" };
			// Le bout sud du ruisseau, puis celui de l\'eau dessinée, au décimètre
			const mouth = (elements, objects) => { const L = masked(() => 500, elements, objects), river = L.rivers.find(({ kind }) => kind === "ruisseau"), low = run => Math.round(10 * Math.min(...run.map(p => p.n))) / 10; return [low(river.line), low(river.bed)]; };
			const bend = masked(() => 500, [], [stream([-90, 0], [0, 0], [0, 90])]).rivers[0], corner = { x: 0, n: 0 };
			emit({
				bank: mouth([], [ditch, stream([0, 90], [0, .7])]), away: mouth([], [ditch, stream([0, 90], [0, 9])]),
				mine: mouth([traced([-90, 0], [90, 0])], [stream([0, 90], [0, 2])]),
				bend: [bend.line, bend.bed].map(run => MapSceneLandscape.nearest([run], corner).L),
			});
		');

		$this->assertEquals([.7, 0], $result['bank'], 'l\'eau du ruisseau entre dans celle du fossé, dont la berge arrêtait le tracé');
		$this->assertEquals([9, 9], $result['away'], 'un ruisseau qui finit plus loin reste où l\'IGN l\'arrête');
		$this->assertEquals([2, 0], $result['mine'], 'il rejoint aussi le ruisseau tracé par l\'utilisateur');
		$this->assertEquals(0, $result['bend'][0], 'le tracé de ce test a un angle droit');
		$this->assertTrue($result['bend'][1] > 2 and $result['bend'][1] <= 3.001, 'l\'eau le prend en courbe, à trois mètres au plus : '.round($result['bend'][1], 2).' m');

	}

	/**
	 * Le courant descend la pente, garde l'ordre où l'IGN a saisi le cours d'eau sur un sol plat, et le ruisseau que l'utilisateur a tracé
	 * coule dans le sens de la rivière qu'il prolonge.
	 */
	public function testTheCurrentGoesDownhillAndOnIntoTheStreamTraced(): void {

		$result = $this->run('
			// La rivière va d\'ouest en est ; `slope` est ce que le sol monte par mètre vers l\'est
			const way = (slope, ...runs) => { const L = masked(() => 500, [], (runs.length > 0 ? runs : [[[-90, 0], [90, 0]]]).map(points => stream(...points))); L.g.height = x => slope * x; const [river] = L.rivers; return L.current(river) * Math.sign(river.line.at(-1).x - river.line[0].x); };
			// Le ruisseau de l\'utilisateur part du bout est de la rivière, ou y arrive
			const course = (slope, ...points) => {
				const mine = traced(...points), L = masked(() => 500, [mine], [stream([-290, 0], [0, 0])]), given = [];
				L.g.height = x => slope * x;
				// Le décor garde le tracé d\'un élément depuis son premier point
				L.s = { meadow: { bar() {} }, decor: { elements: [{ ...mine, trace: mine.trace.map(({ x, n }) => ({ x: x - mine.p.x, n: n - mine.p.n })) }], course: (e, flow) => given.push(flow), cover() {} } };
				L.settle();
				return given;
			};
			emit({
				down: way(-.05), up: way(.05), flat: way(0), reversed: way(0, [[90, 0], [-90, 0]]),
				// Deux tronçons bout à bout, lus d\'un trait : chacun dans l\'ordre du premier, puis du second
				chained: [way(0, [[0, 0], [90, 0]], [[-90, 0], [0, 0]]), way(0, [[0, 0], [-90, 0]], [[90, 0], [0, 0]]), way(0, [[-90, 0], [0, 0]], [[0, 0], [90, 0]]), way(0, [[90, 0], [0, 0]], [[0, 0], [-90, 0]])],
				out: [course(-.05, [0, 0], [80, 0]), course(-.05, [80, 0], [0, 0])], into: [course(.05, [0, 0], [80, 0]), course(.05, [80, 0], [0, 0])],
				alone: course(-.05, [0, 200], [80, 200]),
			});
		');

		$this->assertEquals([1, -1], [$result['down'], $result['up']], 'l\'eau descend, que l\'IGN ait saisi la rivière dans ce sens ou dans l\'autre');
		$this->assertEquals([1, -1], [$result['flat'], $result['reversed']], 'à plat, elle suit l\'ordre de l\'IGN');
		$this->assertEquals([1, -1, 1, -1], $result['chained'], 'une rivière que l\'IGN coupe en deux aussi, quel que soit le tronçon lu en premier');
		$this->assertEquals([[1], [-1]], $result['out'], 'la rivière se jette dans le ruisseau tracé, quel que soit le sens où il l\'a été');
		$this->assertEquals([[-1], [1]], $result['into'], 'ou en reçoit l\'eau quand la pente va de lui vers elle');
		$this->assertEquals([], $result['alone'], 'un ruisseau loin de tout garde son sens');

	}

	/**
	 * Le ruisseau tracé descendait la pente à l'ouverture du plan, et la remontait dès que s'affichait un paysage dont une rivière part de
	 * son bout haut. Sa berge gardait ce sens une fois le paysage éteint. À plat, où rien ne dit la pente, l'eau suit la rivière tant qu'elle
	 * se voit, et son tracé sans elle.
	 */
	public function testAStreamTracedGoesDownhillWithOrWithoutTheLandscape(): void {

		$result = $this->three('
			const D = MapSceneDecor;
			// Le sens que portent l\'eau puis la berge, 1 vers l\'est, où que commence le tracé. Un sens par sommet qui en diffère
			const senses = (e, way) => { const { season, anchor } = e.root.children[0].geometry.attributes; return [D.SEASON_WATER, D.SEASON_BANK].map(kind => [...new Set(Array.from({ length: season.count }, (_, i) => i).filter(i => season.getX(i) === kind).map(i => way * Math.round(anchor.getY(i) / D.PACE)))]); };
			// Le ruisseau va de la rivière à 80 m vers l\'est, `ground` est la hauteur du sol
			const played = async (ground, reversed) => {
				const mine = Object.assign(await posing(), { cover() {} }), line = [{ x: 0, n: 0 }, { x: 80, n: 0 }], trace = reversed ? line.reverse() : line;
				if(ground !== null) Object.assign(mine.geometry, { height: ground, relief: Object.assign(Object.create(MapSceneRelief.prototype), { carves: new Map(), height: ground }) });
				const e = Object.assign(D.element("cours-eau", trace[0]), { wide: 2, trace: trace.map(q => ({ x: q.x - trace[0].x, n: 0 })) }), told = [], say = () => told.push(senses(e, reversed ? -1 : 1));
				mine.elements.push(e);
				mine.build(e);
				say();
				for(const turn of [1, 2]) {
					const sloped = land(1);
					sloped.g.height = mine.geometry.height;
					// La rivière part du bout ouest du ruisseau, vers l\'ouest
					const L = masked(() => 500, mine, [stream([0, 0], [-290, 0])], sloped), s = L.s;
					Object.assign(L, { disposables: [], before: {} });
					Object.assign(s, { landscape: L, closed: false, meadow: { bar() {} }, materials: { ground: { userData: { landscape: new Proxy({}, { get: () => ({}) }) } } } });
					run(mine.narrow((e, line) => L.ends(e, line)));
					L.settle();
					say();
					L.dispose();
					say();
				}
				return told;
			};
			const hill = x => -.05 * Math.abs(x);
			emit({ relief: [await played(hill, false), await played(hill, true)], flat: [await played(null, false), await played(null, true)] });
		');

		$east = [[1], [1]];
		$west = [[-1], [-1]];

		foreach(['du haut vers le bas', 'du bas vers le haut'] as $i => $drawn) {
			[$open, $on, $off, $again, $end] = $result['relief'][$i];
			$this->assertEquals($east, $open, 'tracé '.$drawn.', il descend à l\'ouverture du plan');
			$this->assertEquals($east, $on, 'tracé '.$drawn.', il descend encore, paysage affiché');
			$this->assertEquals($east, $off, 'tracé '.$drawn.', paysage éteint, son eau et sa berge descendent');
			$this->assertEquals($east, $again, 'tracé '.$drawn.', paysage rallumé');
			$this->assertEquals($east, $end, 'tracé '.$drawn.', paysage éteint une seconde fois');
		}

		$this->assertEquals([$east, $west, $east, $west, $east], $result['flat'][0], 'à plat, il part avec la rivière tant qu\'elle se voit, et suit son tracé sans elle, eau et berge ensemble');
		$this->assertEquals([$west, $west, $west, $west, $west], $result['flat'][1], 'tracé vers la rivière, il ne change jamais');

	}

	/**
	 * L'eau de l'IGN rejoint celle de l'utilisateur à la hauteur où elle est tracée, d'une rive à l'autre d'un sol qui penche.
	 */
	public function testARiverReachesTheStreamTracedAtItsHeight(): void {

		$result = $this->three('
			// Le sol penche d\'une rive à l\'autre ; la rivière arrive de l\'ouest au bout du ruisseau tracé
			const L = masked(() => 500, [traced([0, 0], [80, 0])], [stream([-290, 0], [0, 0])]);
			L.g.height = (x, n) => .08 * n;
			const points = wet(poured(L)[0]).filter(({ x }) => x < .01);
			const at = (from, to) => points.filter(({ x, bank }) => bank === false && x >= from && x <= to);
			emit({
				counted: points.length, lift: at(-.01, .01).map(({ y, n }) => Math.round((y - .08 * n) * 1000) / 1000),
				level: new Set(at(-60, -40).map(({ y, x }) => Math.round(x) + ":" + Math.round(y * 1e4))).size / new Set(at(-60, -40).map(({ x }) => Math.round(x))).size
			});
		');

		$this->assertTrue($result['counted'] > 1000, 'la rivière se lit sur toute sa longueur');
		$this->assertTrue(count($result['lift']) > 1 and min($result['lift']) > .07 and max($result['lift']) < .09, 'elle y suit le sol au-dessus de l\'eau tracée et sous un chemin, d\'une rive à l\'autre : '.json_encode($result['lift']));
		$this->assertEquals(1, $result['level'], 'et reste de niveau plus loin');

	}

	/**
	 * Où deux cours d'eau se rejoignent, des dents de berge mordaient sur l'eau, et la teinte de l'un s'arrêtait net au bord de l'autre. Ce que
	 * chaque point du confluent montre se peint ici comme la carte graphique le fait, triangle par triangle.
	 */
	public function testWatersThatMeetAreOneWater(): void {

		$result = $this->three('
			// La distance du produit, lue pour chaque point de l\'image : dans le contexte de la scène, elle prendrait l\'essentiel du test
			const { nearest } = new Function("return { " + MapSceneLandscape.nearest + " }")();
			const D = MapSceneDecor, G = vm.runInContext("ScenePlanGeometry", context), slope = (x, n) => .05 * x + .08 * n;
			const wavy = (x, n) => slope(x, n) + .05 * Math.cos(x * 1.3) * Math.cos(n * .9), saddle = (x, n) => slope(x, n) + .04 * (Math.cos(x * 1.3) - Math.cos(n * 1.3));
			// Un cours d\'eau, sa largeur puis ses points. Une branche arrive au confluent, en (0, 0), une ligne le traverse
			const at = (turn, far) => [far * Math.cos(turn * Math.PI / 180), far * Math.sin(turn * Math.PI / 180)];
			const branch = (wide, turn) => [wide, at(turn, 120), at(turn, 40), [0, 0]], line = (wide, turn) => [wide, at(turn, 120), [0, 0], at(turn, -120)];

			// `main` est la largeur du cours d\'eau qui passe tout droit, le long de l\'axe x, quand l\'autre s\'y jette
			const meeting = async (traces, rivers, main = null, ground = wavy) => {
				const mine = await posing();
				Object.assign(mine.geometry, { height: ground, relief: Object.assign(Object.create(MapSceneRelief.prototype), { carves: new Map(), height: ground }) });
				for(const [wide, ...points] of traces) {
					const trace = points.map(([x, n]) => ({ x, n })), e = Object.assign(D.element("cours-eau", trace[0]), { wide, trace: trace.map(q => G.sub(q, trace[0])) });
					mine.elements.push(e);
					mine.build(e);
				}
				const sloped = land(1, cell => [0, 0]);
				sloped.g.height = ground;
				const L = masked(() => 500, mine, rivers.map(([size, ...points]) => ({ ...stream(...points), size })), sloped);
				run(mine.narrow((e, line) => L.ends(e, line)));
				const [river] = poured(L);

				// Ce qu\'une eau du paysage laisse à celles d\'avant, d\'après son nuanceur
				const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
				river.material.onBeforeCompile(shader, null);
				const [, mid, share] = shader.fragmentShader.match(/float mid = (.*?);\s*if\(vFlow\.z >= 0\.\) diffuseColor\.a \*= (.*?);/) ?? [null, "0", "1"];
				const gone = shader.fragmentShader.match(/else if\(vLap < (.*?)\) discard;/)?.[1] ?? -Infinity;
				const left = new Function("vFlow", "vLap", "min", "max", "abs", "clamp", "const mid = " + mid + "; return " + share);
				// Le bord de l\'eau d\'où une berge s\'éclaircit
				const [, reach] = shader.fragmentShader.match(/bankShade\(diffuseColor\.rgb, vec2\(vFlow\.x, (.*?)\), -vFlow\.z/) ?? [null, "vFlow.y"];
				const dry = new Function("vFlow", "vLap", "min", "max", "abs", "sign", "return abs(" + reach + ") + vFlow.z");
				const clamp = (v, low, high) => Math.min(high, Math.max(low, v));

				// Un carré de seize mètres au pas de dix centimètres
				const N = 160, cell = i => (i + .5) / 10 - 8, cells = Array.from({ length: N * N }, (_, c) => ({ x: cell(c % N), n: cell(Math.floor(c / N)), y: ground(cell(c % N), cell(Math.floor(c / N))), bank: 0, water: 0, tone: 0, dry: 0 }));
				// `read(v)` rend, d\'un sommet, sa place en travers, la demi-largeur, négative sur la berge, l\'opacité et la place dans les autres eaux
				const paint = ({ geometry: { index, attributes: { position } } }, root, read, writes) => {
					for(let i = 0; i < (index ?? position).count; i += 3) {
						const V = [0, 1, 2].map(k => index ? index.getX(i + k) : i + k), [a, b, c] = V.map(v => [(root.x + position.getX(v) + 8) * 10 - .5, (8 - root.z - position.getZ(v)) * 10 - .5, root.y + position.getY(v)]);
						const area = (b[1] - c[1]) * (a[0] - c[0]) + (c[0] - b[0]) * (a[1] - c[1]), [i0, i1, j0, j1] = [0, 1].flatMap(k => [Math.max(0, Math.ceil(Math.min(a[k], b[k], c[k]))), Math.min(N - 1, Math.floor(Math.max(a[k], b[k], c[k])))]);
						if(Math.abs(area) < 1e-9 || i0 > i1 || j0 > j1) continue;
						const F = V.map(read);
						for(let j = j0; j <= j1; j++) for(let i = i0; i <= i1; i++) {
							const u = ((b[1] - c[1]) * (i - c[0]) + (c[0] - b[0]) * (j - c[1])) / area, v = ((c[1] - a[1]) * (i - c[0]) + (a[0] - c[0]) * (j - c[1])) / area, w = 1 - u - v, p = cells[j * N + i], y = u * a[2] + v * b[2] + w * c[2];
							if(Math.min(u, v, w) < -1e-9 || y < p.y - 1e-6) continue;
							const [across, half, full, lap] = F[0].map((_, k) => u * F[0][k] + v * F[1][k] + w * F[2][k]), wet = half >= 0;
							const alpha = full * (wet ? left({ y: across, z: half }, lap, Math.min, Math.max, Math.abs, clamp) : (lap < gone) ? 0 : 1);
							for(const key of ["bank", "water", "tone"]) p[key] *= 1 - alpha;
							p[wet ? "water" : "bank"] += alpha;
							if(wet) p.tone += alpha * Math.min(1, Math.abs(across) / Math.max(half, .01));
							else if(alpha > 0) p.dry = dry({ y: across, z: half }, lap, Math.min, Math.max, Math.abs, Math.sign);
							if(writes) p.y = y;
						}
					}
				};
				for(const { root } of mine.elements) for(const mesh of root.children) {
					const { season, anchor } = mesh.geometry?.attributes ?? {};
					if(season) paint(mesh, root.position, v => [season.getZ(v), (season.getX(v) === D.SEASON_WATER) ? anchor.getX(v) : -anchor.getX(v), 1, 2], true);
				}
				const { flow, color, lap } = river.geometry.attributes;
				paint(river, { x: 0, y: 0, z: 0 }, v => [flow.getY(v), flow.getZ(v), color.getW(v), lap?.getX(v) ?? 2], river.material.depthWrite);

				// L\'eau due est à moins de la demi-largeur d\'un lit, à ce que la rive ondule près, et la berge commence à son bord. L\'affluent n\'en
				// doit ni après son bout ni au-delà du milieu de l\'autre
				const beds = [...L.rivers.map(({ bed, wide, ends }) => ({ line: L.widths(D.cut(bed, 1), ends), half: wide / 2 })), ...traces.map(([wide], k) => ({ line: D.cut(D.smooth(L.elements[k].trace), 1), half: wide / 2 }))]
					.map(({ line, half }) => ({ half, line: line.filter(({ x, n }) => Math.hypot(x, n) < 16) })).filter(({ line }) => line.length > 1)
					.map(bed => ({ ...bed, up: [bed.line[0], bed.line.at(-1)].sort((a, b) => G.length(b) - G.length(a))[0] }));
				for(const p of cells) p.out = Math.min(...beds.filter(({ half, up }) => main === null || half * 2 === main || p.n >= 0 && G.dot(p, up) > 0).map(({ line, half }) => { const { L, to } = nearest([line], p); return L - half * (line[to].k ?? 1); }));
				const due = c => cells[c].out < -.25, near = cells.map((_, c) => c).filter(c => c % N < N - 1 && c < N * (N - 1)), edge = near.filter(c => cells[c].out > 0 && cells[c].out < .2);
				const area = list => Math.round(list.length) / 100, jump = c => Math.max(...[c + 1, c + N].map(d => due(d) ? Math.abs(cells[d].tone - cells[c].tone) : 0));
				return {
					beds: L.rivers.length + traces.length, water: area(near.filter(due)), pierced: area(near.filter(c => due(c) && cells[c].water < .75)),
					step: area(near.filter(c => due(c) && jump(c) > .3)), spilled: area(near.filter(c => main !== null && cells[c].n < -main / 2 - .5 && cells[c].water > .25)),
					light: Math.round(edge.filter(c => cells[c].bank > .75 && cells[c].dry > .5).length / edge.length * 100) / 100,
					edged: Math.round(edge.filter(c => cells[c].bank + cells[c].water > .75).length / edge.length * 100) / 100
				};
			};

			const cases = {};
			for(const turn of [20, 40, 90]) {
				cases["deux rivières, " + turn] = [[], [line(5, 0), branch(2.5, turn)], 5];
				cases["une rivière dans une plus étroite, " + turn] = [[], [line(2.5, 0), branch(5, turn)], 2.5];
				cases["un tracé dans la rivière, " + turn] = [[branch(2, turn)], [line(2.5, 0)], 2.5];
				cases["la rivière dans un tracé, " + turn] = [[line(3, 0)], [branch(2.5, turn)], 3];
				cases["deux tracés, " + turn] = [[branch(1, turn), line(2, 0)], [], 2];
			}
			// L\'utilisateur arrête le sien au bord de l\'autre
			cases["deux tracés, l\'un au bord de l\'autre"] = [[line(2, 0), [2, at(60, 120), at(60, 1.4)]], []];
			// L\'affluent se pose avant l\'autre, qui passe par-dessus son bout
			cases["une rivière posée avant l\'autre"] = [[], [branch(2.5, 40), line(5, 0)], 5];
			for(const turn of [30, 90]) {
				cases["deux rivières en croix, " + turn] = [[], [line(2.5, 0), line(2.5, turn)]];
				cases["un tracé en croix, " + turn] = [[line(2, turn)], [line(2.5, 0)]];
				cases["deux tracés en croix, " + turn] = [[line(2, 0), line(2, turn)], []];
			}
			// Une berge qui passe d\'une bosse à l\'autre se tient plus haut que l\'eau du creux
			cases["un tracé en croix, sur une selle"] = [[line(2, 90)], [line(2.5, 0)], null, saddle];
			// Le dedans d\'un coude vif repasse sur l\'eau de l\'autre branche
			cases["un tracé contre le coude d\'un autre"] = [[branch(2, 200), [3, at(0, 120), [0, 0], at(60, 120)]], [], null, slope];
			// Une eau large cède sa place loin de son milieu, à un tracé de biais, puis à un autre d\'un point par mètre
			for(const trace of [line(2, 30), [2, ...Array.from({ length: 81 }, (_, i) => [0, 40 - i])]]) cases["une rivière large, un tracé de " + (trace.length - 1) + " points"] = [[trace], [[32.5, [-120, -12], [120, -12]]]];
			cases["la rivière au bout d\'un tracé"] = [[branch(2, 0)], [branch(2.5, 180)]];
			const out = {};
			for(const [name, meet] of Object.entries(cases)) out[name] = await meeting(...meet);
			emit(out);
		');

		$this->assertEquals(28, count($result), 'chaque rencontre se peint');

		foreach($result as $case => ['beds' => $beds, 'water' => $water, 'pierced' => $pierced, 'step' => $step, 'spilled' => $spilled, 'light' => $light, 'edged' => $edged]) {
			$this->assertTrue($beds >= 2 and $water > 20, 'les deux eaux sont là ('.$case.') : '.$beds.' lits, '.$water.' m²');
			$this->assertTrue($pierced < .02, 'rien ne perce l\'eau ('.$case.') : '.$pierced.' m²');
			$this->assertTrue($step < .02, 'la teinte ne saute pas d\'une eau à l\'autre ('.$case.') : '.$step.' m²');
			$this->assertTrue($spilled < .02, 'l\'affluent ne passe pas la rive d\'en face ('.$case.') : '.$spilled.' m²');
			$this->assertTrue($light < .02, 'la berge fonce au bord de chacune ('.$case.') : '.$light.' de ce bord');
			$this->assertTrue($edged > .8, 'la berge suit le bord des deux ('.$case.') : '.$edged.' de ce bord');
		}

	}

	/**
	 * Le ruisseau de l'utilisateur commençait net au milieu du pré, puis sa pointe le dépassait une fois posé, jusqu'à quatorze mètres
	 * au-delà de ses poignées. Elle s'affine à l'intérieur du tracé, son contour avec elle, et la pose ne change plus rien à ce que
	 * montrait le geste.
	 */
	public function testAStreamTracedTapersWithinItsHandles(): void {

		$result = $this->three('
			const D = MapSceneDecor, garden = masked(() => 500, [], []);
			// Pour chaque mètre du cours, sa demi-largeur d\'eau et de berge, corps et bout qui suit le pointeur réunis
			const profile = (...pieces) => {
				const at = new Map();
				for(const { root } of pieces.filter(piece => piece !== null && piece.root !== null)) {
					const { season } = root.children[0].geometry.attributes;
					for(let i = 0; i < season.count; i++) { const k = Math.round(season.getY(i)); at.set(k, Math.max(at.get(k) ?? 0, Math.abs(season.getZ(i)))); }
				}
				return at;
			};
			const gap = (one, other) => Math.max(...[...new Set([...one.keys(), ...other.keys()])].map(k => Math.abs((one.get(k) ?? 0) - (other.get(k) ?? 0))));
			// Ce qui dépasse des deux bouts d\'un tracé d\'ouest en est, en mètres : son eau, puis son contour
			const beyond = (e, points) => [e.root.children[0].geometry.attributes.position, null].map(position => {
				const xs = (position === null) ? D.rim(e).map(q => q.x) : Array.from({ length: position.count }, (_, i) => position.getX(i));
				return Math.max(points[0].x - e.p.x - Math.min(...xs), Math.max(...xs) - points.at(-1).x + e.p.x);
			});
			// Un cours d\'eau tracé au clic ou d\'un glissé, tel que la scène le mène. `shown` est ce qu\'il montrait, le pointeur au dernier point
			const trace = async ({ points, held = [], on = true, reversed = false }) => {
				const decor = await posing(), e = D.element("cours-eau", points[0]);
				garden.s.decor = decor;
				if(on) run(decor.narrow((e, line) => garden.ends(e, line)));
				decor.armed = e;
				decor.tracing = { e, points: [], kept: 0, cursor: null, before: null, reversed, freehand: null, strokes: [], shaped: null, verdict: null, contacts: null, cut: null, tail: null };
				// `aim` est la demi-largeur du bout qui suit le pointeur à un mètre de chacune de ses extrémités, null quand le tracé se refait
				// en entier
				let shown = null, aim = null;
				const look = () => { const { tail } = decor.tracing; shown = profile(e, tail); aim = (tail === null) ? null : (at => { const from = Math.round(tail.start), to = Math.round(tail.start + D.lengthOf(tail.path)); return [from + 1, to - 1].map(k => at.get(k) ?? null); })(profile(tail)); };
				for(const p of points) { decor.aimTrace(p); look(); decor.plot(p); }
				if(held.length > 0) {
					decor.tracing.freehand = { line: held };
					decor.tracing.cursor = held.at(-1);
					decor.shapeTrace();
					look();
					Object.assign(decor.tracing, { points: [...points, ...held], freehand: null, cursor: null });
					decor.shapeTrace();
				}
				const laid = profile(e), out = beyond(e, [...points, ...held]);
				return { out, gap: gap(shown, laid), aim, half: [0, 2, 7, 14, 22].map(k => Math.round((laid.get(k) ?? 0) * 100) / 100), wide: Math.max(...laid.values()) };
			};
			const line = (...xs) => xs.map(x => ({ x, n: 0 }));

			emit({
				pair: await trace({ points: line(0, 44) }), bent: await trace({ points: [{ x: 0, n: 0 }, { x: 24, n: 3 }, { x: 60, n: 0 }] }), near: await trace({ points: line(0, 30, 50, 56) }),
				short: await trace({ points: line(0, 9) }), held: await trace({ points: line(0), held: line(...Array.from({ length: 73 }, (_, i) => i + 1)) }), back: await trace({ points: line(0, 30, 60).reverse(), reversed: true }),
				off: await trace({ points: line(0, 44), on: false }),
			});
		');

		foreach(['pair' => 'deux points à 44 m', 'bent' => 'trois points et un coude', 'near' => 'un dernier point à six mètres du précédent', 'short' => 'neuf mètres', 'held' => 'un glissé'] as $key => $case) {
			$this->assertTrue(($result[$key]['out'][0] ?? 9) < .05, 'l\'eau et sa berge s\'arrêtent aux poignées, '.$case.' : '.json_encode($result[$key]['out'][0] ?? NULL).' m au-delà');
			$this->assertTrue(($result[$key]['out'][1] ?? 9) < .6, 'le contour en reste à un demi-mètre, '.$case.' : '.json_encode($result[$key]['out'][1] ?? NULL).' m au-delà');
			$this->assertTrue(($result[$key]['wide'] ?? 0) > .9, 'il garde sa largeur entre ses deux pointes, '.$case.' : '.json_encode($result[$key]['wide'] ?? NULL).' m');
		}
		foreach(['pair' => 'deux points à 44 m', 'near' => 'un dernier point à six mètres du précédent', 'short' => 'neuf mètres', 'held' => 'un glissé'] as $key => $case) {
			$this->assertTrue(($result[$key]['gap'] ?? 9) < .12, 'il était déjà de cette largeur sous le pointeur, '.$case.' : '.json_encode($result[$key]['gap'] ?? NULL).' m d\'écart');
		}
		$this->assertEquals([NULL, NULL], [$result['pair']['aim'], $result['short']['aim']], 'un tracé trop court pour un corps et sa pointe se refait en entier');
		foreach(['bent' => [0, 1], 'near' => [0, 1], 'held' => [0, 1], 'back' => [1, 0]] as $key => [$joint, $free]) {
			$aim = $result[$key]['aim'] ?? [0, 9];
			$this->assertTrue($aim[$joint] > .9 and $aim[$free] < .35, 'un plus long ne refait que son bout, plein contre son corps et fin sous le pointeur ('.$key.') : '.json_encode($aim));
		}
		$half = $result['pair']['half'] ?? [];
		$this->assertTrue($half !== [] and $half[0] < .1 and $half[0] < $half[1] and $half[1] < $half[2] and $half[2] < $half[3], 'la pointe s\'élargit sur quatorze mètres : '.json_encode($half));
		$this->assertTrue(($result['off']['out'][0] ?? 0) > .9, 'sans paysage, le bout reste rond autour de sa poignée : '.json_encode($result['off']['out'] ?? NULL));

	}

	/**
	 * Un cours d'eau retiré pendant que les autres s'affinent ne revient pas, et celui que l'utilisateur a choisi garde son emprise.
	 */
	public function testAGestureWhileTheStreamsTaperHolds(): void {

		$result = $this->three('
			const card = new THREE.MeshBasicMaterial(), seen = { stops: 0, back: 0, hidden: 0, read: [] }, brook = n => Object.assign(MapSceneDecor.element("cours-eau", { x: 0, n }), { trace: [{ x: 0, n: 0 }, { x: 80, n: 0 }] });
			for(let done = false; done === false; seen.stops++) {
				const mine = Object.assign(await posing(), { pads: { allowedLine: card, casing: card } });
				mine.elements.push(...[0, 50, 100].map(brook));
				mine.elements.forEach(e => mine.build(e));
				const [chosen, , gone] = mine.elements, steps = mine.narrow(function*() { return [.02, .02]; });
				chosen.pad.visible = true;
				for(let k = 0; k <= seen.stops && done === false; k++) ({ done } = steps.next());
				if(chosen.pad.visible === false) seen.hidden++;
				mine.drop(mine.elements.pop());
				run(steps);
				if(gone.root !== null) seen.back++;
			}
			// Les lignes dont la pointe se lit, le geste venant entre la lecture et la pose
			for(const gesture of [() => {}, (mine, e) => { e.p = { x: 5, n: 0 }; }, (mine, e) => { e.trace = [...e.trace, { x: 120, n: 0 }]; mine.build(e); }]) {
				const e = brook(0), mine = Object.assign(await posing(), { elements: [e] }), lines = [], steps = mine.narrow(function*(e, line) { lines.push([line[0].x, line.at(-1).x]); return [.02, .02]; });
				mine.build(e);
				steps.next();
				gesture(mine, e);
				run(steps);
				seen.read.push([lines.length, ...lines.at(-1)]);
			}
			emit(seen);
		');

		$this->assertTrue($result['stops'] > 6, 'trois cours d\'eau s\'affinent en '.$result['stops'].' tranches');
		$this->assertEquals([0, 0], [$result['back'], $result['hidden']], 'le retiré revenu dans la scène, puis l\'emprise du choisi cachée, tranche par tranche');
		$this->assertEquals([[1, 0, 80], [2, 5, 85], [3, 0, 120]], $result['read'], 'la pointe d\'un cours d\'eau se lit une fois, et de nouveau s\'il est déplacé ou prolongé avant la pose');

	}

	/**
	 * Un long cours d'eau affiné se refaisait en une seule tranche. Sa berge et son eau se font chacune dans la leur, et il ne change à l'écran
	 * qu'une fois fini.
	 */
	public function testAStreamIsMadeInSlicesAndLaidInOne(): void {

		$result = $this->three('
			const TIP = [.02, .02], shape = e => [JSON.stringify(e.tip), ...e.root.children[0].geometry.attributes.position.array].join();
			const brook = () => Object.assign(MapSceneDecor.element("cours-eau", { x: 0, n: 0 }), { trace: [{ x: 0, n: 0 }, { x: 80, n: 5 }, { x: 160, n: 0 }] });
			const fresh = async (ends, move) => { const mine = Object.assign(await posing(), { ends }), e = brook(); mine.elements.push(e); move(e); mine.build(e); return shape(e); };
			const before = await fresh(null, () => {}), seen = { most: 0, stops: 0, torn: 0, wrong: 0, changed: 0 };

			for(const move of [() => {}, e => { e.p = { x: 5, n: 0 }; }, e => { e.trace = [...e.trace, { x: 200, n: 0 }]; }]) {
				const after = await fresh(function*() { return TIP; }, move), thin = await fresh(function*() { return TIP; }, () => {});
				if(after !== before) seen.changed++;
				for(let stop = 1, done = false; done === false; stop++) {
					const mine = await posing(), e = brook(), { strip } = mine;
					mine.elements.push(e);
					mine.build(e);
					let strips = 0;
					mine.strip = function(...values) { strips++; return strip.apply(this, values); };
					const steps = mine.narrow(function*() { return TIP; });
					for(let k = 0; k < stop && done === false; k++) {
						strips = 0;
						({ done } = steps.next());
						seen.most = Math.max(seen.most, strips);
						if([before, thin].includes(shape(e)) === false) seen.torn++;
					}
					// Le geste vient entre deux tranches, et refait le cours d\'eau
					if(move.length > 0) { move(e); mine.build(e); }
					run(steps);
					if(shape(e) !== after) seen.wrong++;
					seen.stops++;
				}
			}
			emit(seen);
		');

		$this->assertTrue($result['stops'] > 12 and $result['changed'] === 3, $result['stops'].' arrêts, sur des cours d\'eau que leurs pointes changent');
		$this->assertEquals(1, $result['most'], 'une tranche ne fait que la berge ou que l\'eau');
		$this->assertEquals([0, 0], [$result['torn'], $result['wrong']], 'ni la vieille forme et la nouvelle pointe à la fois, ni un cours d\'eau déplacé ou prolongé en route laissé dans son ancien tracé');

	}

	/**
	 * Une mare posée entre la berge et l'eau d'un cours d'eau qui s'affine creuse le sol sous lui : la berge gardait l'ancien, et le cours
	 * d'eau entier s'enfonçait du creux quand la mare couvrait son centre.
	 */
	public function testAPondLaidBetweenTwoSlicesDoesNotSinkTheStream(): void {

		$result = $this->three('
			// La mare baisse d\'un mètre le sol sous le centre du cours d\'eau et sous sa première moitié
			const laid = async dig => {
				const mine = await posing(), relief = Object.assign(Object.create(MapSceneRelief.prototype), { carves: new Map(), height: x => (relief.carves.size > 0 && x < 80) ? -1 : 0 });
				Object.assign(mine.geometry, { relief, height: relief.height });
				const e = Object.assign(MapSceneDecor.element("cours-eau", { x: 0, n: 0 }), { trace: [{ x: 0, n: 0 }, { x: 80, n: 5 }, { x: 160, n: 0 }] });
				mine.elements.push(e);
				mine.build(e);
				const steps = mine.narrow(function*() { return [.02, .02]; });
				let stops = 0;
				for(let done = false; done === false; stops++) {
					if(stops === dig) relief.carves.set("mare", {});
					({ done } = steps.next());
				}
				const { position } = e.root.children[0].geometry.attributes;
				return [stops, Array.from({ length: position.count }, (_, i) => (e.root.position.y + position.getY(i)).toFixed(2)).join()];
			};
			// Posée avant tout, puis jamais : le cours d\'eau épouse le sol creusé, ou l\'ancien
			const [stops, low] = await laid(0), [, high] = await laid(-1), seen = [];
			for(let dig = 0; dig < stops; dig++) seen.push([low, high].indexOf((await laid(dig))[1]));
			emit({ differ: low !== high, seen });
		');

		$this->assertTrue($result['differ'], 'le creux se voit sur le cours d\'eau');
		$this->assertTrue(count($result['seen']) > 2, count($result['seen']).' tranches');
		$this->assertFalse(in_array(-1, $result['seen'], TRUE), 'entier sur le sol creusé ou entier sur l\'ancien, tranche par tranche : '.implode(' ', $result['seen']));

	}

	/**
	 * L'eau tracée se redessine où une autre la joint, et jusque dans la pointe où elle finit juste après. La page dessine entre deux tranches.
	 */
	public function testAStreamTracedPastAJunctionEndsInAPoint(): void {

		$result = $this->three('
			const crossed = async trace => {
				const mine = await posing(), e = Object.assign(MapSceneDecor.element("cours-eau", { x: 0, n: 0 }), { trace });
				mine.elements.push(e);
				mine.build(e);
				const L = masked(() => 500, mine, [stream([0, -290], [0, 290])]);
				run(mine.narrow((e, line) => L.ends(e, line)));
				return { L, e };
			};
			const { slices } = MapScene, { L } = await crossed([{ x: -200, n: 0 }, { x: 13, n: 0 }]), { water } = L;
			let steps = 0, most = 0;
			MapScene.slices = (count, size, each) => slices(count, size, i => { steps++; each(i); });
			L.water = function*() { for(let work = water.call(this), done = false, before = 0; done === false; before = steps) { ({ done } = work.next()); most = Math.max(most, steps - before); } };
			const { position, flow } = poured(L)[0].geometry.attributes;
			// La demi-largeur du tracé, `x` mètres après le milieu de l\'autre eau
			const half = x => Math.max(...Array.from(flow.array.keys()).filter(i => i < flow.count && flow.getZ(i) > 0 && Math.abs(position.getZ(i)) < 1.2 && Math.abs(position.getX(i) - x) < .6).map(i => flow.getZ(i)));
			// Un bout qui tourne, un point par mètre : la demi-largeur redessinée après l\'autre eau, contre celle du décor au même mètre
			const bent = await crossed([{ x: -100, n: 0 }, ...Array.from({ length: 15 }, (_, i) => ({ x: 40 * Math.sin(i / 40), n: 40 - 40 * Math.cos(i / 40) }))]), { season, anchor } = bent.e.root.children[0].geometry.attributes;
			const again = poured(bent.L)[0].geometry.attributes, wide = new Map(Array.from({ length: season.count }, (_, i) => [season.getY(i).toFixed(1), anchor.getX(i)]));
			const gaps = Array.from({ length: again.flow.count }, (_, i) => i).filter(i => again.flow.getZ(i) > 0 && again.position.getX(i) > 1.5 && Math.abs(again.position.getZ(i)) < 6).flatMap(i => { const own = wide.get(again.flow.getX(i).toFixed(1)); return (own === undefined) ? [] : [Math.abs(own - again.flow.getZ(i))]; });
			emit({ half: [-2, 2, 3].map(half), steps, most, gaps: [gaps.length, Math.max(...gaps)] });
		');

		[$whole, $thin, $thinner] = $result['half'];
		$this->assertTrue($whole === 1 and $thin < 1 and $thinner < $thin, 'sa demi-largeur avant l\'autre eau, puis après : '.json_encode($result['half']));
		$this->assertTrue($result['steps'] > 2000 and $result['most'] <= 256, 'une tranche porte '.$result['most'].' des '.$result['steps'].' sections et points de l\'eau');
		$this->assertTrue($result['gaps'][0] > 3 and $result['gaps'][1] < .02, 'un bout qui tourne s\'affine comme celui du décor : '.json_encode($result['gaps']));

	}

	/**
	 * Où une autre eau le joint, le cours d'eau tracé se redessine avec le paysage. Son calque éteint, réduit en ruines ou bougé, il y laissait
	 * une barrette d'eau en travers de l'autre.
	 */
	public function testAStreamTracedThatGoesTakesItsJunctionsWithIt(): void {

		$result = $this->three('
			const brook = (p, wide, end, more) => Object.assign(MapSceneDecor.element("cours-eau", p), { wide, trace: [{ x: 0, n: 0 }, end] }, more);
			const crossed = async (elements = [brook({ x: 0, n: -90 }, 3, { x: 0, n: 180 })]) => {
				const mine = await posing();
				for(const e of elements) { mine.elements.push(e); mine.build(e); }
				return { mine, e: elements[0] };
			};
			// Ce que devient l\'eau d\'un cours d\'eau, d\'après les places de ses sommets
			const fate = laps => { const lost = laps.filter(lap => lap === -1000).length; return (lost > 0) ? ((lost === laps.length) ? "effacée" : "trouée") : (Math.min(...laps) < 1) ? "cède" : "entière"; };
			// Le paysage monté, puis ce que la rencontre montre à l\'image d\'après : plus rien du tracé, l\'autre eau entière, et toutes ses places
			const mounted = (mine, during = () => {}) => {
				const L = masked(() => 500, mine, [stream([-90, 0], [90, 0])]), { water } = L;
				L.water = function*() { let n = 0; for(const _ of water.call(this)) { during(n++); yield; } during(null); };
				const [{ geometry: { attributes: { flow, lap } } }] = poured(L);
				Object.assign(L, { mounted: true, moved: null, next: null, herd: null, time: { value: 0 }, uniforms: { pTime: { value: 0 } }, season() {}, cull() {} });
				mine.changed = () => L.changed();
				return () => { L.frame(0); const laps = [...lap.array], own = laps.filter((_, i) => Math.abs(flow.getZ(i)) === 1.5), other = laps.filter((_, i) => Math.abs(flow.getZ(i)) !== 1.5); return { gone: Math.max(...own) < -1, whole: Math.min(...other) >= 1, laps: [own.length, other.length, laps.join()], waters: [1.5, 1, 1.25].map(half => fate(laps.filter((_, i) => flow.getZ(i) === half))) }; };
			};
			const put = (mine, e, p) => { e.p = p; mine.settle(e); }, layer = (mine, shown) => { mine.layers.hidden[shown ? "delete" : "add"](mine.elements[0].layer); mine.layersChanged(); }, bad = (mine, e, value) => { mine.active = (value !== null); mine.refusal = () => value; mine.settle(e); mine.active = false; };
			const { mine, e } = await crossed(), look = mounted(mine), first = look(), home = e.p, seen = {};
			for(const [name, leave, back] of [
				["calque", () => layer(mine, false), () => layer(mine, true)], ["ruines", () => mine.mask(e, true), () => mine.mask(e, false)], ["déplacé", () => put(mine, e, { x: 5, n: -90 }), () => put(mine, e, home)],
				["refusé", () => bad(mine, e, "bed"), () => bad(mine, e, null)], ["retiré", () => mine.drop(mine.elements.pop()), () => { const again = { ...e, id: 9 }; mine.elements.push(again); mine.build(again); }]
			]) { leave(); const { gone, whole } = look(); back(); seen[name] = [gone, whole, look().laps[2] === first.laps[2]]; }
			// Monté calque éteint, puis rallumé ; et le tracé déplacé et rétréci pendant que l\'eau se monte, puis remis
			const off = await crossed(), aside = await crossed(), at = aside.e.p;
			layer(off.mine, false);
			const unseen = mounted(off.mine), hidden = unseen();
			layer(off.mine, true);
			const lit = unseen(), nudged = mounted(aside.mine, n => { aside.e.wide = (n === null) ? 3 : 2; put(aside.mine, aside.e, (n === null) ? at : { x: 5, n: -90 }); })();
			// Deux tracés, de trois et deux mètres de large, se croisent sur la rivière ; l\'un se cache, puis l\'autre
			const two = await crossed([brook({ x: 0, n: -90 }, 3, { x: 0, n: 180 }, { layer: 5 }), brook({ x: -60, n: -60 }, 2, { x: 120, n: 120 }, { layer: 6 })]), both = mounted(two.mine), start = both(), pair = { "aucun": start.waters };
			for(const [name, layer] of [["le large", 5], ["l\'étroit", 6]]) { two.mine.layers.hidden.add(layer); two.mine.layersChanged(); pair[name] = both().waters; two.mine.layers.hidden.delete(layer); two.mine.layersChanged(); pair[name].push(both().laps[2] === start.laps[2]); }
			emit({ pair, first: [first.gone, first.whole, first.laps[0] > 20, first.laps[1] > 200], seen, off: [hidden.gone, hidden.whole, lit.laps[2] === first.laps[2]], nudged: nudged.laps[2] === first.laps[2] });
		');

		$this->assertEquals([FALSE, FALSE, TRUE, TRUE], $result['first'], 'à la rencontre, le tracé se redessine, et l\'autre eau, bien plus longue, lui cède la place');
		$this->assertEquals(array_fill_keys(['calque', 'ruines', 'déplacé', 'refusé', 'retiré'], [TRUE, TRUE, TRUE]), $result['seen'], 'il emporte l\'eau redessinée pour lui, l\'autre redevient entière, et la rencontre revient avec lui');
		$this->assertEquals([TRUE, TRUE, TRUE], $result['off'], 'de même quand le paysage se monte calque éteint, puis que le calque se rallume');
		$this->assertTrue($result['nudged'], 'déplacé et rétréci pendant que l\'eau se monte, puis remis, il la retrouve');
		// Le large, l'étroit, la rivière, et si tout revient quand le tracé caché se montre de nouveau
		$this->assertEquals([
			'aucun' => ['entière', 'cède', 'cède'],
			'le large' => ['effacée', 'entière', 'cède', TRUE],
			'l\'étroit' => ['entière', 'effacée', 'cède', TRUE],
		], $result['pair'], 'de deux tracés qui se croisent, seul celui qui se cache emporte son eau, et la rivière cède encore à l\'autre');

	}

	/**
	 * Un bout que prolonge une autre eau garde sa largeur, pendant le geste comme une fois le paysage relu. Un reste de l'IGN trop court
	 * pour être dessiné ne prolonge rien.
	 */
	public function testAnEndWithWaterAheadKeepsItsWidth(): void {

		$result = $this->run('
			const lake = (...points) => ({ kind: "eau", shut: [], size: 0, island: 0, points: points.map(([x, n]) => ({ x, n })) });
			const mine = traced([0, 0], [80, 0]), line = mine.trace;
			// Ce que garde chaque bout de ce tracé, en main puis relu avec le paysage. `objects` vient de l\'IGN, `others` de l\'utilisateur
			const kept = (objects, others = []) => [false, true].map(laid => {
				// Le décor garde le tracé d\'un élément depuis sa place
				const e = { ...mine, root: null }, rest = others.map(other => ({ ...other, trace: other.trace?.map(({ x, n }) => ({ x: x - other.p.x, n: n - other.p.n })) ?? null }));
				const L = masked(() => 500, [...others, ...(laid ? [mine] : [])], objects);
				L.s.decor.elements = [...rest, ...(laid ? [e] : [])];
				return MapScene.through(L.ends(e, line)).map(end => (end === 1) ? 1 : 0);
			});
			const pond = (x, n) => ({ kit: "mare", p: { x, n }, trace: null, ring: null, width: 12, depth: 8, size: 1 });
			emit({
				alone: kept([]), west: kept([stream([-290, 0], [0, 0])]), east: kept([stream([80, 0], [290, 0])]), drawn: kept([stream([-290, 3], [-4, 3])]), across: kept([stream([80, -290], [80, 290])]),
				past: kept([stream([72, -290], [72, 290])]), beyond: kept([stream([60, -290], [60, 290])]),
				far: kept([stream([-290, 150], [290, 150])]), stub: kept([stream([-30, 0], [0, 0])]), lake: kept([lake([78, -30], [140, -30], [140, 30], [78, 30])]), other: kept([], [traced([80, 0], [80, 60])]), pond: kept([], [pond(-5, 0)]), away: kept([], [pond(-30, 0)]),
				path: kept([], [{ ...traced([80, 0], [80, 60]), kit: "chemin" }]),
			});
		');

		foreach([
			'alone' => [0, 0], 'west' => [1, 0], 'east' => [0, 1], 'drawn' => [1, 0], 'across' => [0, 1], 'past' => [0, 1], 'beyond' => [0, 0], 'far' => [0, 0], 'stub' => [0, 0], 'lake' => [0, 1], 'other' => [0, 1], 'pond' => [1, 0], 'away' => [0, 0], 'path' => [0, 0]
		] as $key => $ends) {
			$this->assertEquals([$ends, $ends], $result[$key] ?? NULL, 'le bout ouest, puis le bout est, en main et une fois posé ('.$key.')');
		}

	}

	/**
	 * La berge d'un ruisseau finissait sous le chemin qu'il longe, et le pont se posait de biais.
	 */
	public function testAStreamLeavesThePathItRunsAlong(): void {

		$result = $this->run('
			const path = (...points) => ({ ...stream(...points), kind: "chemin" });
			// Il finit à vingt mètres au-delà du chemin : contre lui, il entrerait dans une buse
			const beside = masked(() => 500, [], [path([-180, 0], [180, 0]), stream([-200, 3], [200, 3])]), [river] = beside.rivers;
			const middle = MapSceneDecor.cut(river.bed, 1).filter(({ x }) => Math.abs(x) < 150);
			// Entre l\'eau et le chemin, ce qu\'il reste de place en mètres : un chemin et un ruisseau de deux mètres et demi
			const room = middle.map(({ n }) => n - 1.25 - 1.25);
			// Un ruisseau qui le croise à soixante-dix degrés : son écart à la ligne droite de l\'IGN
			const crossed = masked(() => 500, [], [path([-300, 0], [300, 0]), stream([-73, -200], [73, 200])]).rivers[0].bed;
			emit({ counted: middle.length, room: Math.min(...room), far: Math.max(...room), ends: [river.bed[0], river.bed.at(-1)].map(({ x, n }) => [x, n]), crossed: Math.max(...crossed.map(({ x, n }) => Math.abs(x * 200 - n * 73) / Math.hypot(200, 73))) });
		');

		$this->assertTrue($result['counted'] > 250, 'le ruisseau se sonde le long du chemin');
		$this->assertTrue($result['room'] > 1.14, 'sa berge, de 1,14 m au plus large, laisse le chemin libre : '.$result['room'].' m');
		$this->assertTrue($result['far'] < 4, 'sans que l\'eau s\'éloigne de plus de quelques mètres : '.$result['far'].' m');
		$this->assertEquals([[-200, 3], [200, 3]], $result['ends'], 'ses deux bouts ne bougent pas');
		$this->assertTrue($result['crossed'] < .05, 'un ruisseau qui croise le chemin garde sa place : '.$result['crossed'].' m');

	}

	/**
	 * Écarté d'un chemin, un ruisseau pouvait finir sur la planche qui le borde de l'autre côté.
	 */
	public function testAStreamLeavingAPathDoesNotGoOntoABed(): void {

		$result = $this->run('
			// Un ruisseau à trois mètres au nord d\'un chemin, et une planche dont le bord est à `far` mètres au nord de lui
			const highest = far => {
				const [river] = masked(plot(-100, 100, 3 + far, 40), [], [{ ...stream([-300, 0], [300, 0]), kind: "chemin" }, stream([-200, 3], [200, 3])]).rivers;
				return Math.max(...MapSceneDecor.cut(river.bed, 1).filter(({ x }) => Math.abs(x) < 80).map(({ n }) => n));
			};
			emit({ free: highest(60), tight: highest(3) });
		');

		$this->assertTrue($result['free'] > 3.5, 'sans planche, il s\'écarte du chemin : '.$result['free'].' m');
		$this->assertTrue($result['tight'] < 3.05, 'à trois mètres d\'une planche, il garde la place que l\'IGN lui donne : '.$result['tight'].' m');

	}

	/**
	 * Une bande de chemin était posée à plat sur l'eau. Chaque passage a son pont, ou sa buse sur un fossé, et un seul des deux.
	 */
	public function testAPathCrossesTheWaterOnABridgeOrInACulvert(): void {

		$result = $this->run('
			const road = (kind, ...points) => ({ ...stream(...points), kind, size: 4 });
			const crossed = (kind, wide, road2 = []) => {
				const L = masked(() => 500, [], [road("route", [-200, 0], [200, 0]), ...road2, { ...stream([0, -200], [0, 200]), kind, size: wide }]);
				Object.assign(L.s.decor, { shows: () => true, bridgeCuts: () => ({ ramps: 2.4 }) });
				Object.assign(L, { fringe: () => 1 });
				L.g.height = () => 0;
				const bridges = whole(L.span()), place = ({ point }) => [Math.round(point.x) + 0, Math.round(point.n) + 0];
				return { bridges: bridges.map(place), culverts: L.culverts(bridges).map(place), track: bridges[0]?.track };
			};
			// Un chemin dont le fossé suit le bord, et le coupe en biais d\'un côté à l\'autre
			const along = crossed("fosse", 2.5, [road("chemin", [-4, -190], [4, -20], [60, -10])]);
			emit({ river: crossed("ruisseau", 2.5), ditch: crossed("fosse", 2.5), twice: crossed("ruisseau", 2.5, [road("chemin", [-200, 80], [200, 80])]), along: [along.bridges, along.culverts] });
		');

		$this->assertEquals([[[0, 0]], []], [$result['river']['bridges'], $result['river']['culverts']], 'une route passe un ruisseau sur un pont');
		$this->assertEquals([[], [[0, 0]]], [$result['ditch']['bridges'], $result['ditch']['culverts']], 'et un fossé sur une buse');
		$this->assertEquals([[0, 0], [0, 80]], $result['twice']['bridges'], 'chaque chemin a son pont');
		$this->assertEquals([[], [[0, 0]]], $result['along'], 'un chemin qui longe un fossé n\'y pose rien, même là où il le coupe en long');
		$this->assertEquals(4, $result['river']['track'], 'le tablier prend la largeur de la chaussée, sans l\'accotement');

	}

	/**
	 * L'IGN arrête un ruisseau sous la chaussée, ou devant elle, sans rien de l'autre côté : il finissait en pointe contre la route.
	 */
	public function testAStreamThatStopsAtARoadEntersACulvert(): void {

		$result = $this->three('
			const { CULVERT } = MapSceneLandscape, road = { ...stream([-200, 0], [200, 0]), kind: "route", size: 4 };
			// Le ruisseau, et ce que sa buse porte de murets : combien, et de quel côté de la route
			const ending = (points, kind = "ruisseau", more = [road]) => {
				const L = masked(() => 500, [], [...more, { ...stream(...points), kind }]), [river] = L.rivers;
				Object.assign(L, { T: THREE, fringe: () => 1 });
				L.g.height = () => 0;
				Object.assign(L.s.decor, { THREE, shows: () => true, bridgeCuts: () => ({ ramps: 2.4 }), addons: { mergeGeometries: walls => walls[0] ?? null } });
				const bridges = whole(L.span()), culverts = L.culverts(bridges), wall = (culverts.length > 0) ? L.headwalls(culverts).attributes.position : { count: 0 }, ns = Array.from({ length: wall.count }, (_, i) => -wall.getZ(i));
				const tip = river.bed.reduce((near, p) => (Math.abs(p.n) < Math.abs(near.n)) ? p : near);
				return { tip: Math.round(tip.n * 100) / 100, open: river.ends.includes(1), bridges: bridges.length, walls: (ns.length > 0) ? [Math.min(...ns), Math.max(...ns)].map(n => Math.round(n * 100) / 100) : null };
			};
			const face = 2 + .05 + CULVERT.thick / 2;
			emit({
				face: Math.round(face * 100) / 100, wall: [2.05, 2.05 + CULVERT.thick].map(n => Math.round(n * 100) / 100),
				short: ending([[0, 200], [0, 6]]), under: ending([[0, 200], [0, -1]]), reversed: ending([[0, 6], [0, 200]]), south: ending([[0, -200], [0, -6]]), slanted: ending([[120, 90], [10, 7]]),
				far: ending([[0, 200], [0, 9]]), beyond: ending([[0, 200], [0, -6]]), beside: ending([[-150, 9], [60, 5]]), ditch: ending([[0, 200], [0, 6]], "fosse")
			});
		');

		foreach(['short' => 'arrêté devant la route', 'under' => 'arrêté sous elle', 'reversed' => 'saisi dans l\'autre sens', 'slanted' => 'venu de biais'] as $case => $label) {
			$this->assertEquals(['tip' => $result['face'], 'open' => TRUE, 'bridges' => 0, 'walls' => $result['wall']], $result[$case], $label.', il va d\'une largeur égale jusqu\'à un muret, au bord de la chaussée et du seul côté de l\'eau');
		}

		$this->assertEquals([-$result['face'], [-$result['wall'][1], -$result['wall'][0]]], [$result['south']['tip'], $result['south']['walls']], 'de même au sud de la route');
		$this->assertEquals([9.0, FALSE, NULL], [(float)$result['far']['tip'], $result['far']['open'], $result['far']['walls']], 'à plus de DRAIN mètres, il finit où l\'IGN l\'arrête');
		$this->assertEquals([1, FALSE], [$result['beyond']['bridges'], $result['beyond']['open']], 'une fois la route passée sur son pont, il n\'y revient pas');
		$this->assertEquals([$result['face'], $result['wall']], [$result['beside']['tip'], $result['beside']['walls']], 'celui qui la longe et s\'arrête contre elle tourne pour y entrer');
		$this->assertEquals([FALSE, NULL], [$result['ditch']['open'], $result['ditch']['walls']], 'un fossé s\'arrête au bord d\'une route');

	}

	/**
	 * Un fossé d'un mètre gardait la berge d'un ruisseau : plus de sable que d'eau, il se lisait de loin comme un chemin gris.
	 */
	public function testADitchShowsMoreWaterThanBank(): void {

		$result = $this->three('
			// La largeur de l\'eau et celle de ses deux berges, au milieu du tracé
			const across = (kind, size) => {
				const [water] = poured(masked(() => 500, [], [{ ...stream([-90, 0], [90, 0]), kind, size }])), middle = wet(water).filter(({ x }) => Math.abs(x) < 3);
				const [flood, whole] = [false, true].map(bank => middle.filter(p => p.bank === bank).map(({ n }) => Math.abs(n))).map(sides => 2 * sides.reduce((sum, n) => sum + n, 0) / sides.length);
				return [flood, whole - flood].map(wide => Math.round(wide * 100) / 100);
			};
			emit({ ditch: across("fosse", 2.5), stream: across("ruisseau", 2.5), river: across("riviere", 10) });
		');

		$this->assertTrue($result['ditch'][1] > 0 and $result['ditch'][1] < $result['ditch'][0], 'un fossé de '.$result['ditch'][0].' m d\'eau porte '.$result['ditch'][1].' m de berge');
		$this->assertTrue($result['stream'][1] > 2 * $result['ditch'][1] and abs($result['stream'][1] - $result['river'][1]) < .3, 'un ruisseau garde la sienne, celle d\'une rivière : '.$result['stream'][1].' et '.$result['river'][1].' m');

	}

	/**
	 * L'eau coule sous l'arche dans le sens de la rivière de l'IGN, et non dans celui où elle a été saisie.
	 */
	public function testTheWaterUnderABridgeFollowsTheRiverOfTheIgn(): void {

		$result = $this->run('
			// Vers où va l\'eau de la rivière, puis celle de son pont : 1 vers le nord, `slope` étant ce que le sol monte par mètre vers lui
			const heads = (slope, ...runs) => {
				const L = masked(() => 500, [], [{ ...stream([-200, 0], [200, 0]), kind: "route", size: 4 }, ...runs.map(points => stream(...points))]), [river] = L.rivers;
				Object.assign(L, { fringe: () => 1 });
				Object.assign(L.s.decor, { shows: () => true, bridgeCuts: () => ({ ramps: 2.4 }) });
				L.g.height = (x, n) => slope * n;
				const bridges = whole(L.span()), north = line => Math.sign(line.at(-1).n - line[0].n);
				return [L.current(river) * north(river.bed), ...bridges.map(({ stream }) => L.s.decor.current(stream, stream.path) * north(stream.path))];
			};
			emit({
				down: heads(-.05, [[0, -200], [0, 200]]), up: heads(.05, [[0, -200], [0, 200]]),
				// Deux tronçons saisis vers le sud sur un sol plat, le second lu en premier : la rivière se lit contre son courant
				flat: heads(0, [[0, 0], [0, -200]], [[0, 200], [0, 0]]),
			});
		');

		$this->assertEquals([1, 1], $result['down'], 'la rivière descend vers le nord, et l\'eau sous le pont avec elle');
		$this->assertEquals([-1, -1], $result['up'], 'saisie contre la pente, les deux vont vers le sud');
		$this->assertEquals([-1, -1], $result['flat'], 'à plat, le pont suit l\'ordre de l\'IGN comme la rivière');

	}

	/**
	 * Les murets d'une buse se posaient en travers du fossé quand il passe de biais sous le chemin, ou sur l'accotement.
	 */
	public function testTheWallsOfACulvertStandAcrossTheDitch(): void {

		$result = $this->three('
			// Un fossé de 2,60 m passe sous le chemin de l\'utilisateur, large de 2 m entre ses bas-côtés de 15 cm, à `degrees` degrés de lui
			const walls = degrees => {
				const a = degrees * Math.PI / 180, flow = { x: Math.cos(a), n: Math.sin(a) }, mine = { ...traced([-60, 0], [60, 0]), kit: "chemin" };
				const L = masked(() => 500, [mine], [{ ...stream([-80 * flow.x, -80 * flow.n], [80 * flow.x, 80 * flow.n]), kind: "fosse", size: 2.6 }]);
				Object.assign(L, { T: THREE, fringe: () => 1 });
				L.g.height = () => 0;
				Object.assign(L.s.decor, { THREE, shows: () => true, elements: [{ ...mine, p: { x: 0, n: 0 }, path: mine.trace, def: MapSceneDecor.KITS.chemin }], addons: { mergeGeometries: ([wall]) => wall } });
				const culverts = L.culverts([]), { position } = L.headwalls(culverts).attributes, points = Array.from({ length: position.count }, (_, i) => ({ x: position.getX(i), n: -position.getZ(i) }));
				// De chaque côté du chemin : sa place la plus proche de l\'axe, et ce que le muret dépasse des deux bords de l\'eau à son milieu
				return [culverts.length, ...[-1, 1].map(side => {
					const wall = points.filter(({ n }) => n * side > 0), near = Math.min(...wall.map(({ n }) => n * side)), far = Math.max(...wall.map(({ n }) => n * side));
					const middle = side * (near + far) / 2 / Math.tan(a), half = 1.3 / Math.sin(a), xs = wall.map(({ x }) => x);
					return [near - 1.15, middle - half - Math.min(...xs), Math.max(...xs) - middle - half].map(gap => Math.round(gap * 100) / 100);
				})];
			};
			emit({ square: walls(90), biased: walls(50), other: walls(130), over: MapSceneLandscape.CULVERT.over });
		');

		foreach(['à angle droit' => 'square', 'à cinquante degrés' => 'biased', 'à cinquante degrés de l\'autre côté' => 'other'] as $case => $key) {
			$this->assertEquals([1, [.05, $result['over'], $result['over']], [.05, $result['over'], $result['over']]], $result[$key], $case.', chaque muret longe le bas-côté à 5 cm et dépasse autant des deux bords de l\'eau');
		}

	}

	/**
	 * Le chemin de l'utilisateur est un volume bordé : son bord barrait la route de l'IGN qui le croise. Une bande de chaussée le couvre.
	 */
	public function testARoadPassesOverTheEdgeOfThePathTraced(): void {

		$result = $this->three('
			const mine = { ...traced([0, -60], [0, 60]), kit: "chemin" }, road = { ...stream([-200, 0], [200, 0]), kind: "route", size: 4 };
			const laid = elements => poured(masked(() => 500, elements, [road])).slice(1).filter(({ castShadow }) => castShadow === false).map(({ geometry: { attributes: { position } } }) => {
				const list = pick => Array.from({ length: position.count }, (_, i) => position[pick](i)), [xs, ys, zs] = ["getX", "getY", "getZ"].map(list);
				return { x: [Math.min(...xs), Math.max(...xs)], n: [-Math.max(...zs), -Math.min(...zs)], low: Math.min(...ys) };
			// Celles qui couvrent l\'axe de la route : le bout d\'un chemin tracé a la sienne
			}).filter(({ n: [south, north] }) => south < 0 && north > 0);
			emit({ crossed: laid([mine]), apart: laid([{ ...mine, ...traced([0, 40], [0, 160]), kit: "chemin" }]), top: Math.max(...MapSceneDecor.TRACK.map(([, lift]) => lift)) });
		');

		$this->assertEquals([1, 0], [count($result['crossed']), count($result['apart'])], 'la bande se pose où la route croise le chemin tracé, et là seulement');
		[$band] = $result['crossed'];
		$this->assertTrue($band['x'][0] < -1.15 and $band['x'][1] > 1.15, 'elle va d\'un bord du chemin à l\'autre, bas-côtés compris : '.json_encode($band['x']));
		$this->assertTrue($band['x'][0] > -6 and $band['x'][1] < 6, 'et s\'arrête aussitôt après');
		$this->assertTrue($band['n'][1] - $band['n'][0] > 3.9 and $band['low'] > $result['top'], 'de la largeur de la chaussée, au-dessus du chemin : '.json_encode($band));

	}

	/**
	 * Entre les chemins du paysage, les courbes de niveau se lisaient comme des sentiers : elles s'effacent tant qu'il est posé, et
	 * reviennent quand il s'éteint (décidé le 2026-12-22).
	 */
	public function testTheContourLinesFadeWhileTheLandscapeIsShown(): void {

		$result = $this->run('
			const three = { BufferAttribute: class {}, Vector3: class {}, Vector4: class {} };
			const relief = Object.assign(Object.create(MapSceneRelief.prototype), { xs: [0, 1], ns: [0, 1], weight: () => 1, surface: { setAttribute() {} }, disposables: [], mask: () => null, shelters: () => ({ texture: null, count: 0 }) });
			const mat = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" };
			relief.contours(three, {}, mat);

			// L\'encre d\'une courbe à son milieu : la ligne du nuanceur, jouée avec les uniforms de la matière
			const ink = () => {
				const shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <color_fragment>\n#include <emissivemap_fragment>" };
				mat.onBeforeCompile(shader, null);
				const [, line] = shader.fragmentShader.match(/float line = (.*);/), names = ["reliefContourShown"];
				return new Function("minor", "major", "vReliefContour", "max", ...names, "return " + line)(1, 0, 1, Math.max, ...names.map(name => shader.uniforms[name].value));
			};
			const L = land(1);
			L.g.relief = relief;
			Object.assign(L, { T: three, s: socle(mat), time: { value: 0 }, ways: {}, disposables: [] });

			const before = ink();
			L.ground();
			const on = ink();
			L.dispose();
			emit({ before, on, off: ink() });
		');

		$this->assertTrue($result['before'] > .3, 'sans paysage, le relief trace ses courbes');
		$this->assertEquals(0, $result['on'], 'paysage allumé, elles ne se dessinent pas');
		$this->assertEquals($result['before'], $result['off'], 'paysage éteint, elles reviennent');

	}

	/**
	 * Le paysage éteint, l'herbe du plan gardait la trace des chemins de l'IGN, et le cours d'eau tracé le sens de la rivière.
	 */
	public function testTheLandscapeTurnedOffGivesThePlanBack(): void {

		$result = $this->run('
			const mat = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" };
			// La rivière arrive de l\'est au bout d\'un ruisseau tracé d\'ouest en est, qui coule alors contre son tracé
			const mine = traced([0, 0], [80, 0]), L = masked(() => 500, [mine], [stream([290, 0], [80, 0])]), rules = [];
			const e = { kit: "cours-eau", trace: mine.trace, path: mine.trace, p: { x: 0, n: 0 }, flow: null, tip: null, root: { traverse() {} } };
			Object.assign(L, { T: { Vector3: class {} }, time: { value: 0 }, ways: {}, disposables: [], s: socle(mat, { bar: rule => rules.push(rule) }) });
			Object.assign(L.s, { landscape: L, closed: false, still: true, break: null, geometry: L.g, attribute() {} });
			const [home, scenic] = ["chez elle", "dans le paysage"], signs = [];
			Object.assign(L.s, { sign: { home, scenic }, moveSign: (T, place) => signs.push(place) });
			// Une pancarte en change aussi, et le décor par défaut laisse la rivière et ses abords
			const places = ["chez elle"], boards = [], covers = [];
			Object.assign(L.s, { boards: { places, scenic: ["au sec"] }, moveBoards: ([place]) => boards.push(place) });
			L.s.decor.cover = on => covers.push(on && [250, 80].map(x => [0, 2].map(gap => on({ x, n: 1.25 + gap }))));
			// Ce que le décor refait : le seul bout qu\'aucune rivière ne prolonge
			Object.assign(L.s.decor, { elements: [e], *makeTrace() {}, build(e, tip = this.tipOf(e, e.path)) { e.tip = tip; } });
			// Le montage entier, dont seules les dernières étapes sont vraies
			for(const name of ["bounds", "read", "masks", "raster", "paint", "water", "models", "sow", "gather", "seedMatrices", "litter"]) L[name] = function*() {};
			let entered = null;
			Object.assign(L, { season() {}, former: null });
			L.s.scene = { add() { entered = e.tip?.ends ?? null; }, remove() {} };
			const read = () => [typeof rules.at(-1), e.flow, e.tip?.ends ?? null], steps = L.steps();
			// Abandonné une fois le bout affiné, avant que rien ne se voie
			while(e.tip === null && steps.next().done === false);
			L.dispose();
			const dropped = [entered, ...read()];
			run(L.steps());
			const on = read();
			// Un paysage relu prend la place du premier, qui ne reprend rien à ce que l\'autre tient
			L.s.landscape = {};
			L.dispose();
			const relayed = e.tip?.ends ?? null, held = [...signs, boards.length, covers.length];
			L.s.landscape = L;
			L.dispose();
			emit({ dropped, entered, on, relayed, off: read(), signs: [held, signs], boards, covers });
		');

		$this->assertEquals([NULL, 'undefined', NULL, NULL], $result['dropped'], 'abandonné en cours de montage, le paysage rend sa largeur au ruisseau');
		$this->assertEquals([.02, 1], $result['entered'], 'le bout est affiné quand le paysage entre : il se montre d\'un coup');
		$this->assertEquals(['function', -1, [.02, 1]], $result['on'], 'allumé, le paysage retient le pré, donne son sens au ruisseau tracé et affine son bout ouest');
		$this->assertEquals([.02, 1], $result['relayed'], 'relu, il le laisse affiné');
		$this->assertEquals(['object', NULL, NULL], $result['off'], 'éteint, il rend le pré, le sens et la largeur');
		$this->assertEquals([['dans le paysage', 1, 1], ['dans le paysage', 'chez elle']], $result['signs'], 'l\'enseigne prend la place qu\'il lui donne, la garde quand il est relu, et retrouve la sienne quand il s\'éteint');
		$this->assertEquals(['au sec', 'chez elle'], $result['boards'], 'les pancartes de même');
		$this->assertEquals([[[TRUE, FALSE], [TRUE, FALSE]], NULL], $result['covers'], 'le décor par défaut laisse l\'eau et un mètre de rive, et les reprend quand il s\'éteint');

	}

	/**
	 * L'eau et le vent ont une seule horloge : ils avancent ensemble, et le réglage « moins d'animations » les arrête tous les deux. Le
	 * paysage et le décor de l'utilisateur lisent la même heure, chacun dans son nuanceur.
	 */
	public function testTheWaterRunsWithTheWind(): void {

		$result = $this->three('
			const mine = Object.assign(decor({ height: () => 0 }), { THREE, attached: false, calendar: MapSceneDecor.calendar(), material: new THREE.MeshToonMaterial(), depthMaterial: new THREE.MeshDepthMaterial() });
			mine.seasonize();
			// L\'heure que lit une matière de l\'eau, une fois compilée
			const shade = material => { const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader }; material.onBeforeCompile(shader, null); return shader; };
			const L = masked(() => 500, [], [stream([-90, 0], [90, 0])]);
			L.s.decor = Object.assign(mine, { bridgeCuts: () => ({ ramps: 2.4 }) });
			let river = null;
			Object.assign(L, { T: THREE, disposables: [], group: { add: added => river ??= added }, inside: () => true });
			run(L.water());

			const seen = still => {
				const scene = Object.assign(Object.create(MapScene.prototype), { still, wind: { value: null }, decor: mine });
				return [4000, 7000].map(time => { scene.blow(time); return [scene.wind.value, ...[mine.material, river.material].map(material => shade(material).uniforms.waterTime?.value ?? null)]; });
			};
			const shaders = [mine.material, river.material].map(material => shade(material).fragmentShader);
			emit({ runs: seen(false), still: seen(true), pace: MapScene.WIND_PACE, called: [...new Set(shaders[1].match(/\b\w*Hash(?=\()/g))], shared: shaders.map(text => [MapScene.HASH, MapSceneDecor.WATER].map(part => text.split(part).length - 1)) });
		');

		$pace = $result['pace'];
		$this->assertTrue($pace > 0, 'le vent souffle');
		$this->assertEquals([[4 * $pace, 4, 4], [7 * $pace, 7, 7]], $result['runs'], 'le vent, l\'eau du décor et celle du paysage avancent de la même durée');
		$this->assertEquals([[0, 0, 0], [0, 0, 0]], $result['still'], 'et s\'arrêtent ensemble avec moins d\'animations');
		$this->assertEquals([[1, 1], [1, 1]], $result['shared'], 'une seule matière d\'eau et un seul tirage pour les deux');
		$this->assertEquals(['meadowHash'], $result['called'], 'et le nuanceur du paysage n\'en appelle pas d\'autre');

	}

	/**
	 * L'ombre d'une arche faisait une plaque bleu nuit sur l'eau. Elle y est plus légère, dans le décor comme dans le paysage, et entière
	 * partout ailleurs.
	 */
	public function testAShadowIsLighterOnTheWater(): void {

		$result = $this->three('
			const D = MapSceneDecor, mine = Object.assign(decor({ height: () => 0 }), { THREE, calendar: D.calendar(), material: new THREE.MeshToonMaterial(), depthMaterial: new THREE.MeshDepthMaterial() });
			mine.seasonize();
			const [river] = poured(masked(() => 500, [], [stream([-90, 0], [90, 0])]));
			// Ce qu\'une matière garde de l\'ombre portée, d\'après la donnée que lit son nuanceur
			const kept = (material, name) => {
				const shader = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
				material.onBeforeCompile(shader, null);
				const [, share] = shader.fragmentShader.match(/directionalLightShadow\.shadowIntensity \* (\(\(.*? : 1\.\))/);
				return value => new Function(name, "abs", "return " + share)(value, Math.abs);
			};
			const land = kept(river.material, "vFlow"), plan = kept(mine.material, "vSeason");
			emit({ water: [land({ z: 1.2 }), plan({ x: D.SEASON_WATER })], rest: [land({ z: -1.2 }), plan({ x: D.SEASON_BANK }), plan({ x: D.SEASON_LEAF }), plan({ x: 0 })] });
		');

		$this->assertEquals([.45, .45], $result['water'], 'l\'eau du paysage et celle du décor prennent moins de la moitié de l\'ombre');
		$this->assertEquals([1, 1, 1, 1], $result['rest'], 'les berges, une feuille et le reste du décor la prennent entière');

	}

	/**
	 * Un buisson était une boule posée sur des tiges, avec du jour dessous. Au ras du sol, son contour doit approcher celui qu'il a à
	 * mi-hauteur.
	 */
	public function testABushStandsOnTheGround(): void {

		$result = $this->three('
			const L = land(1);
			Object.assign(L, { T: THREE, source: { beasts: null }, disposables: [], kinds: [], time: { value: 0 }, receded: () => null, recede: material => material });
			L.s = { decor: catalogue(), still: true };
			run(L.models());

			// La longueur du contour d\'un modèle à la hauteur `y`
			const outline = ({ geometry }, y) => {
				const p = geometry.attributes.position;
				let length = 0;
				for(let i = 0; i < p.count; i += 3) {
					const cuts = [0, 1, 2].flatMap(k => {
						const [a, b] = [i + k, i + (k + 1) % 3], [ya, yb] = [p.getY(a), p.getY(b)], t = (y - ya) / (yb - ya);
						return (ya - y) * (yb - y) < 0 ? [[p.getX(a) + t * (p.getX(b) - p.getX(a)), p.getZ(a) + t * (p.getZ(b) - p.getZ(a))]] : [];
					});
					if(cuts.length === 2) length += Math.hypot(cuts[0][0] - cuts[1][0], cuts[0][1] - cuts[1][1]);
				}
				return length;
			};
			emit(Object.fromEntries(["fourre1", "fourrecaduc1", "taillis", "epine", "epineverte"].map(name => [name, outline(L[name], .02) / outline(L[name], .9)])));
		');

		$this->assertEquals(5, count($result));
		foreach($result as $name => $share) {
			$this->assertTrue($share > .6, $name.' : son feuillage descend au sol sur '.round(100 * $share).' % de son contour');
		}

	}

	/**
	 * Une vache se tenait à cheval sur la berge et l'eau : sa parcelle a les deux rives, et ses pas allaient droit de l'une à l'autre.
	 * Le décor, le chemin et la pente de la même parcelle l'arrêtent aussi.
	 */
	public function testABeastNeverGoesInTheWater(): void {

		$result = $this->three('
			vm.runInContext("Math.random = MapSceneCrops.random(11)", context);

			// Le ruisseau, né au milieu de la prairie, la coupe vers le nord. Assez de parcelles semblables pour tirer des vaches et des moutons
			const L = masked(() => 500, [], [stream([0, 0], [0, 120])]), river = L.rivers[0], rivers = L.rivers;
			// La distance d\'un point au tracé, droit, puis à son eau, dont la grille ne compte pas la pointe
			const source = Math.min(...river.line.map(p => p.n)), kept = Math.min(...L.widths(MapSceneDecor.cut(river.line, 3), river.ends).filter(p => p.k > .7).map(p => p.n));
			const away = (x, n, from) => Math.sqrt(x * x + Math.min(0, n - from) ** 2);
			// Deux arbres, dont le tronc se contourne
			const trees = [[-18, 8], [15, -20]];
			// Un puits, un chemin au sud, et un talus à l\'ouest qui descend de six mètres pour dix
			const well = (x, n) => Math.hypot(x - 24, n - 18), path = (x, n) => Math.abs(n + 30), bank = { edge: -28, slope: .6 };
			await pasture(L, { source: { beasts: baked() }, rivers, kinds: [{ family: "tree", items: trees.map(([x, n]) => ({ x, n, d: 50 })) }], decor: well, lane: path, shore: (x, n) => away(x, n, kept) - river.wide / 2 });
			L.g.height = x => Math.min(0, x - bank.edge) * bank.slope;
			const leaves = L.leaves;
			// Un fossé de vingt centimètres, qui n\'est pas du pré, le traverse au sud : plus étroit que l\'écart entre deux poses d\'une bête en marche
			const ditch = -14;
			L.leaf = (x, n) => Math.abs(x) < 40 && Math.abs(n) < 40 && Math.abs(n - ditch) > .1 ? L.leaves[0] : null;
			// La caméra regarde ailleurs : le troupeau vit sans se dessiner
			L.s.camera.position.x = 1e4; L.s.camera.updateMatrixWorld(true);

			// Le jour entre deux corps, chacun pris pour un segment de la croupe au mufle, épais de son tonneau
			const cow = kind => kind === "vache" || kind === "veau", spine = ({ kind, x, n, t, size }) => Array.from({ length: 6 }, (_, i) => (cow(kind) ? -.52 + i * .308 : -.32 + i * .16) * size).map(d => [x + Math.cos(t) * d, n + Math.sin(t) * d]);
			const between = (a, b) => Math.min(...spine(a).flatMap(p => spine(b).map(q => Math.hypot(p[0] - q[0], p[1] - q[1])))) - (a.size + b.size) * (cow(a.kind) ? .4 : .32);

			// Un troupeau par parcelle, sa marche de dix minutes, image par image
			let shore = 1e9, tip = 1e9, trunk = 1e9, near = 1e9, decor = 1e9, lane = 1e9, down = 1e9, walked = 0, beasts = 0, cows = 0, edge = 1e9;
			const over = new Set(), born = new Set();
			for(const leaf of leaves) {
				L.leaves = [leaf];
				run(L.gather()); run(L.release());
				const herd = L.herd.beasts, from = herd.map(b => [b.x, b.n]);
				beasts += herd.length; cows += herd.filter(b => cow(b.kind)).length; herd.forEach(b => b.mother === null || born.add(b.mother.kind + " " + b.kind));
				for(let time = 0; time < 600e3; time += 100) {
					herd.forEach((b, i) => {
						shore = Math.min(shore, L.shore(b.x, b.n)); tip = Math.min(tip, away(b.x, b.n, source));
						decor = Math.min(decor, well(b.x, b.n)); lane = Math.min(lane, path(b.x, b.n)); down = Math.min(down, b.x - bank.edge); edge = Math.min(edge, Math.abs(b.n - ditch));
						if(b.n > ditch !== from[i][1] > ditch) over.add(b);
						for(const [x, n] of trees) trunk = Math.min(trunk, Math.hypot(b.x - x, b.n - n));
						for(const other of herd.slice(i + 1)) if(Math.hypot(b.x - other.x, b.n - other.n) < 5) near = Math.min(near, between(b, other));
					});
					L.frame(time);
				}
				walked += herd.filter((b, i) => Math.hypot(b.x - from[i][0], b.n - from[i][1]) > 3).length;
			}
			// Une même pente partout, en montée, en descente et de biais, de part et d\'autre de celle qu\'une bête accepte
			const tilted = (east, north) => { L.g.height = (x, n) => x * east + n * north; return L.grazes({ x: -15, n: -15 }); };
			const slopes = [[.39, 0], [-.39, 0], [.27, .27], [.41, 0], [0, -.41], [.29, .29]].map(slope => tilted(...slope));
			emit({ beasts, cows, born: [...born].sort(), walked, crossed: over.size, edge, shore, tip, trunk, near, decor, lane, down, slopes, straight: Math.max(...river.line.map(p => Math.abs(p.x))), pointed: kept - source, kept: MapSceneLandscape.GRAZE });
		');

		$this->assertTrue($result['cows'] > 0 and $result['beasts'] > $result['cows'], 'la scène porte des vaches et des moutons : '.json_encode($result));
		$this->assertEquals(['mouton agneau', 'vache veau'], $result['born'], 'un petit a son propre modèle, jamais celui de sa mère');
		$this->assertTrue($result['walked'] > $result['beasts'] / 2, 'les bêtes marchent');
		$this->assertTrue($result['kept'] > 3.3, 'une bête garde de l\'eau plus que la berge et son propre corps, du pied au mufle');
		$this->assertTrue($result['shore'] >= $result['kept'], 'elle garde cette distance en marche comme à l\'arrêt, le plus près à '.$result['shore'].' m');
		$this->assertEquals(0, $result['straight'], 'le ruisseau du décor de ce test est droit');
		$this->assertTrue($result['pointed'] > 3, 'il nait en pointe');
		$this->assertTrue($result['tip'] > 1.8, 'aucune bête ne se tient sur la pointe d\'une source, le plus près à '.$result['tip'].' m');
		$this->assertTrue($result['decor'] > 4.5 and $result['lane'] > 1.5, 'elle ne traverse ni le décor ni un chemin, le plus près à '.round($result['decor'], 2).' m et '.round($result['lane'], 2).' m');
		$this->assertTrue($result['decor'] < 8 and $result['lane'] < 6 and $result['down'] < 5, 'le troupeau va pourtant jusqu\'au décor, au chemin et au talus');
		$this->assertTrue($result['down'] > -.5, 'elle ne descend pas un talus de soixante pour cent, au plus près à '.round($result['down'], 2).' m de son bord');
		$this->assertEquals([TRUE, TRUE, TRUE, FALSE, FALSE, FALSE], $result['slopes'], 'une bête se tient sur une pente de moins de 40 %, dans tous les sens');
		$this->assertEquals(0, $result['crossed'], 'aucune ne saute un fossé étroit : chaque point de son trajet est jugé');
		$this->assertTrue($result['edge'] < .6, 'des bêtes vont pourtant jusqu\'à lui, à '.round($result['edge'], 2).' m');
		$this->assertTrue($result['trunk'] > 2.5, 'une bête passe à côté d\'un tronc, le plus près à '.round($result['trunk'], 2).' m');
		$this->assertTrue($result['near'] > .2, 'deux bêtes ne se traversent pas, un petit et sa mère compris : les plus proches ont '.round($result['near'], 2).' m entre elles');

	}

	/**
	 * Un hangar posé dans un pré changeait les bêtes de tous les autres : le tirage de la structure se décalait d'un pré au suivant.
	 */
	public function testAShedInAMeadowLeavesTheOtherHerdsAsTheyWere(): void {

		$result = $this->three('
			// Douze prés de 80 m, tels que la carte de l\'IGN les rend, chacun avec sa graine
			const meadows = Array.from({ length: 12 }, (_, k) => ({ x: -180 + 120 * (k % 4), n: -120 + 120 * Math.floor(k / 4) }));
			const objects = meadows.map(({ x, n }, k) => ({ kind: "prairie", size: 0, island: 0, seed: 7919 * (k + 1), cuts: [], points: [[-40, -40], [40, -40], [40, 40], [-40, 40]].map(([dx, dn]) => ({ x: x + dx, n: n + dn })) }));
			const herds = async (shed, drawn) => {
				const L = masked(() => 500, [], objects);
				Object.assign(L, { T: THREE, random: MapSceneCrops.random(drawn) });
				run(L.raster());
				await pasture(L, { source: { beasts: baked() }, leaves: L.leaves, px: L.px, shore: () => 1e3, lane: () => 1e3, decor: (x, n) => shed === null ? 1e3 : Math.hypot(x - shed.x, n - shed.n) - 9 });
				run(L.gather()); run(L.release());
				return meadows.map((_, k) => L.herd.beasts.filter(b => b.troop.leaf.points === objects[k].points).map(({ kind, x, n, t, size, breed }) => [kind, x, n, t, size, breed]));
			};
			const alone = await herds(null, 1), held = alone.flatMap((beasts, k) => beasts.length > 0 ? [k] : []);
			// Le hangar dans chaque pré à son tour, sur une de ses bêtes quand il en a. Le tirage de la structure n\'en est plus au même point
			const after = await Promise.all(meadows.map((meadow, k) => herds(alone[k].length > 0 ? { x: alone[k][0][1], n: alone[k][0][2] } : meadow, 2 + k))), same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
			emit({
				held: held.length, alike: new Set(held.map(k => JSON.stringify(alone[k].map(([kind,, , t]) => [kind, t])))).size,
				moved: held.filter(k => same(after[k][k], alone[k]) === false).length,
				others: after.flatMap((herds, shed) => herds.flatMap((beasts, k) => k !== shed && same(beasts, alone[k]) === false ? [[shed, k]] : []))
			});
		');

		$this->assertTrue($result['held'] > 1 and $result['held'] < 12, $result['held'].' prés sur douze portent un troupeau');
		$this->assertEquals($result['held'], $result['alike'], 'et aucun ne ressemble à un autre');
		$this->assertEquals($result['held'], $result['moved'], 'un hangar posé sur une bête change son troupeau');
		$this->assertEquals([], $result['others'], 'les autres prés gardent leurs bêtes, à leur place');

	}

	/**
	 * La photo se prend sur un troupeau arrêté, un film montre un troupeau qui vit, et le paysage qui se ferme rend ce que ses bêtes ont
	 * pris à la carte graphique.
	 */
	public function testThePhotoHoldsTheHerdAndTheFilmLetsItLive(): void {

		$result = $this->three('
			vm.runInContext("Math.random = MapSceneCrops.random(11)", context);
			let time = 0;
			const raise = async still => {
				const L = await pasture(land(1), { source: { beasts: baked() }, free: () => true, shore: () => 1e3 });
				L.leaf = (x, n) => Math.abs(x) < 40 && Math.abs(n) < 40 ? L.leaves[0] : null;
				L.leaves = L.leaves.slice(0, 1); L.s.still = still;
				run(L.gather()); run(L.release());
				return L;
			};
			// Les mètres que le troupeau fait en `seconds`
			const walked = (L, seconds) => {
				let metres = 0;
				for(let k = 0; k < seconds * 20; k++) {
					const from = L.herd.beasts.map(({ x, n }) => [x, n]);
					L.frame(time += 50);
					metres += L.herd.beasts.reduce((sum, b, i) => sum + Math.hypot(b.x - from[i][0], b.n - from[i][1]), 0);
				}
				return metres;
			};

			const L = await raise(false), alive = walked(L, 60);
			// Quatre secondes laissent finir le pas commencé
			L.s.photo = true; walked(L, 4);
			const photo = walked(L, 60);
			L.s.record.active = true;
			const film = walked(L, 60);
			L.s.photo = L.s.record.active = false;
			const after = walked(L, 60), still = walked(await raise(true), 60);

			// Ce que le troupeau garde sur la carte graphique, et ce qui en reste pris après la fermeture
			const held = new Set(L.herd.disposables);
			L.herd.group.traverse(({ geometry, material }) => [geometry, material].forEach(o => o && held.add(o)));
			const kept = new Set(held), shown = L.herd.group.parent === L.group;
			held.forEach(o => o.addEventListener("dispose", () => kept.delete(o)));
			L.dispose();
			emit({ beasts: L.herd.beasts.length, alive, photo, film, after, still, shown, held: held.size, kept: kept.size, gone: L.herd.group.parent === null });
		');

		foreach(['alive' => 'le troupeau marche', 'film' => 'il marche pendant un film', 'after' => 'il repart après la photo'] as $case => $label) {
			$this->assertTrue($result[$case] > 5, $label.', '.round($result[$case], 1).' m en une minute');
		}
		$this->assertEquals(0, $result['photo'], 'la photo l\'arrête');
		$this->assertEquals(0, $result['still'], '« Moins d\'animations » le tient immobile');
		$this->assertTrue($result['shown'] and $result['held'] >= 6, 'le troupeau montré tient '.$result['held'].' ressources');
		$this->assertEquals([0, TRUE], [$result['kept'], $result['gone']], 'le paysage fermé les libère toutes et retire le troupeau');

	}

	/**
	 * Les troupeaux se montaient d'une traite, près de trois cents millisecondes sans rendre la main à la page.
	 */
	public function testTheHerdsAreRaisedInSlices(): void {

		$result = $this->three('
			const raise = async () => Object.assign(await pasture(land(1), { source: { beasts: baked() }, free: () => true, shore: () => 1e3 }), { former: null, leaf: () => null });
			const slices = steps => { let count = 1; while(steps.next().done === false) count++; return count; };
			const L = await raise(), B = await raise();
			B.leaves = [];
			const life = slices(L.gather()) + slices(L.release()), bare = slices(B.gather()) + slices(B.release());

			// Le montage entier, dont seul le bétail est vrai
			const M = await raise();
			Object.assign(M.s, { still: true, scene: { add() {} }, attribute() {}, break: null, geometry: M.g });
			Object.assign(M.s.decor, { elements: [], *narrow() {} });
			for(const name of ["bounds", "read", "masks", "raster", "paint", "water", "models", "sow", "seedMatrices", "litter"]) M[name] = function*() {};
			for(const name of ["season", "ground", "settle"]) M[name] = () => {};
			emit({ life, bare, whole: slices(M.steps()) + slices(M.release()), models: Object.keys(MapSceneHerd.GAITS).length * 2 });
		');

		$this->assertTrue($result['bare'] > $result['models'], 'chaque modèle se lit dans sa tranche, '.$result['bare'].' avant le premier pré');
		$this->assertTrue($result['life'] > $result['bare'] + 1, 'chaque troupeau a la sienne, '.$result['life'].' en tout');
		$this->assertTrue($result['whole'] > $result['life'], 'et le montage du paysage rend la main après chacune, '.$result['whole'].' fois');

	}

	/**
	 * Le paysage surgissait en une image, plusieurs secondes après le plan. Son sol gagne le pré depuis les parcelles sans attendre que tout
	 * soit monté, puis ses arbres et ses maisons se dressent dans le même ordre, en une seconde et demie au plus.
	 */
	public function testTheLandscapeArrivesFromThePlotsToItsEdge(): void {

		$result = $this->three('
			// Trois arbres et une maison, tous plus loin des parcelles les uns que les autres, et ce que la carte graphique en reçoit à chaque image
			const raise = (props = {}) => {
				const camera = new THREE.OrthographicCamera(-1e4, 1e4, 1e4, -1e4, 1, 1e4), square = [[-50, -50], [50, -50], [50, 50], [-50, 50]].map(([x, n]) => ({ x, n }));
				camera.position.set(0, 5e3, 0); camera.lookAt(0, 0, 0); camera.updateMatrixWorld(true);
				const feet = [60, 200, 500].map(x => ({ x, n: 0, y: 2, s: 1.5, h: 1.2, t: .4, c: 1, d: x })), house = { x: 300, n: 0, y: 5 };
				const walls = [{ x: 300, n: 0, y: 5, s: 10, h: .4, t: 0, c: 1, d: 300, house }], roof = [{ ...walls[0], y: 9, h: .3 }];
				const L = Object.assign(Object.create(MapSceneLandscape.prototype), {
					T: THREE, C: { x: 0, n: 0 }, H: 500, g: { land: { islands: [square], moved: island => island }, height: () => 0 }, group: new THREE.Group(), view: "", mounted: false, laid: true, former: null, day: 160, still: 0, stale: false, moved: null, gathered: null, herd: null, time: { value: 0 }, uniforms: { pTime: { value: 0 } }, shownDay: 1,
					s: { camera, renderer: { domElement: { clientWidth: 800, clientHeight: 800 }, shadowMap: { needsUpdate: false } }, shown: 1, photo: false, still: false, decor: { clock: { waterTime: { value: 0 } } } },
					kinds: [["arbre", "tree", feet], ["murs", "building", walls], ["toit", "building", roof]].map(([name, family, items]) => ({ name, family, items, min: 0, max: 1e9, tri: 10, geometry: new THREE.BoxGeometry(1, 1, 1), material: new THREE.MeshBasicMaterial() }))
				}, props);
				run(L.seedMatrices());
				L.arrival = new MapSceneArrival(L, false);
				return L;
			};
			const sent = L => L.kinds.map(({ mesh }) => Array.from(mesh.instanceMatrix.array.slice(0, mesh.count * 16)));
			// Les instants, en secondes, où une image montre `done` pour la première fois
			const play = (L, from = 0) => {
				const seen = [];
				for(let time = from; time < from + 3000; time += 20) {
					L.frame(time);
					const heights = sent(L).map(all => Array.from({ length: all.length / 16 }, (_, i) => Math.hypot(...all.slice(i * 16 + 4, i * 16 + 7))));
					seen.push({ at: (time - from) / 1000, ground: L.arrival.tide.x, stand: L.arrival.tide.y, trees: heights[0], over: L.arrival.over, matrices: sent(L), sends: L.kinds[0].mesh.instanceMatrix.version });
				}
				return seen;
			};

			// Le sol, pendant que le montage continue : les arbres attendent
			const L = raise(), all = MapSceneArrival.ALL, ground = play(L), reach = ground.map(image => image.ground);
			L.mounted = true;
			const rise = play(L, 10000), full = sent(L), when = done => rise.find(done)?.at ?? null;
			const half = rise.find(({ matrices }) => matrices[1].length > 0 && matrices[1][5] < full[1][5] * .7);

			// Le même paysage, monté sans arrivée
			const plain = raise({ mounted: true });
			plain.arrival = new MapSceneArrival(plain, true);
			plain.frame(0);

			// Une photo ouverte au milieu de l\'arrivée
			const shot = raise({ mounted: true });
			for(const time of [0, 20, 200]) shot.frame(time);
			const before = shot.whole;
			shot.s.photo = true;
			shot.frame(220);
			// Ses bêtes ne l\'ont pas encore rejoint
			const kept = shot.whole;
			shot.gathered = {};
			const missing = shot.whole;

			// Une photo ouverte et refermée pendant que le montage continue
			const early = raise(), eyed = [];
			early.s.photo = true;
			early.frame(0);
			eyed.push(early.arrival.tide.x);
			early.s.photo = false;
			for(const time of [20, 40, 60]) { early.frame(time); eyed.push(early.arrival.tide.x); }

			// Deux bêtes, l\'une contre les parcelles et l\'autre au bord : l\'instant où chacune se montre
			const grazing = raise({ mounted: true }), met = [null, null];
			let clock = 0;
			grazing.s.record = { active: false };
			grazing.herd = grazing.gathered = { frame(time, px, seen) { [60, 480].forEach((x, i) => { if(met[i] === null && seen({ x, n: 0, feet: [{ y: 0 }] })) met[i] = clock / 1000; }); } };
			for(; clock < 3000; clock += 20) grazing.frame(clock);

			// Un pont, dans un paysage éteint avant la fin de son arrivée
			const gone = raise({ disposables: [] }), bridge = new THREE.Object3D();
			gone.arrival.hold(bridge);
			const shown = [bridge.visible], shadows = gone.s.renderer.shadowMap;
			for(const time of [0, 20, 300]) gone.frame(time);
			shown.push(bridge.visible);
			gone.dispose();
			gone.frame(320);

			emit({
				bridge: [...shown, bridge.visible, shadows.needsUpdate], eyed: eyed.every(x => x === all), met, tide: Object.values(gone.arrival.tide).every(value => value === all),
				first: reach.slice(0, 2), grows: reach.every((r, i) => i === 0 || r >= reach[i - 1]), laid: ground.find(image => image.ground === all)?.at, empty: ground.every(({ trees }) => trees.length === 0),
				trees: [1, 2, 3].map(count => when(({ trees }) => trees.length >= count)), over: when(({ over }) => over),
				// La maison à mi-hauteur : le haut de ses murs, et le bas de son toit
				house: half ? [half.matrices[1][13] + half.matrices[1][5], half.matrices[2][13]].map(y => Math.round(y * 1000)) : null, height: half ? half.matrices[1][5] / full[1][5] : null,
				same: JSON.stringify(full) === JSON.stringify(sent(plain)), sends: rise.at(-1).sends - rise.find(({ over }) => over).sends,
				whole: [before, kept, missing, JSON.stringify(sent(shot)) === JSON.stringify(full)]
			});
		');

		$this->assertEquals([0, 0], $result['first'], 'la première image compile, et l\'arrivée part à la seconde');
		$this->assertTrue($result['grows'], 'le sol ne recule jamais');
		$this->assertTrue($result['laid'] > .5 and $result['laid'] <= 1, 'il est posé en '.$result['laid'].' s');
		$this->assertTrue($result['empty'], 'tant que le montage continue, aucun arbre ne se dresse sur lui');
		$this->assertTrue($result['trees'][0] < $result['trees'][1] and $result['trees'][1] < $result['trees'][2], 'les arbres se dressent des parcelles vers le bord, à '.implode(', ', $result['trees']).' s');
		$this->assertTrue($result['over'] > .8 and $result['over'] <= 1.5, 'tout est debout '.$result['over'].' s après le calcul');
		$this->assertTrue($result['height'] > .05 and $result['height'] < .7, 'la maison se voit sortir de terre, à '.round($result['height'], 2).' de sa hauteur');
		$this->assertTrue(abs($result['house'][0] - $result['house'][1]) <= 1, 'son toit posé sur ses murs : '.implode(' et ', $result['house']).' mm');
		$this->assertTrue($result['same'], 'l\'image finie est celle d\'un paysage monté d\'un coup');
		$this->assertEquals(0, $result['sends'], 'et plus rien ne part à la carte graphique');
		$this->assertEquals([FALSE, TRUE, FALSE, TRUE], $result['whole'], 'une photo ouverte pendant l\'arrivée montre le paysage entier, et une image à garder attend encore ses bêtes');
		$this->assertTrue($result['eyed'], 'la photo refermée avant la fin du montage, le sol qu\'elle montrait entier le reste');
		$this->assertTrue($result['met'][0] > .2 and $result['met'][0] < $result['met'][1] and $result['met'][1] <= 1.5, 'une bête se montre quand son pré se dresse, à '.implode(' et ', $result['met']).' s');
		$this->assertEquals([[FALSE, FALSE, TRUE, TRUE], TRUE], [$result['bridge'], $result['tide']], 'un pont attend sa route et sa rivière, prend son ombre avec elles, et un paysage éteint avant la fin ne laisse rien en route');

	}

	/**
	 * Le fondu se joue dans les nuanceurs : le sol, l'eau et ce que les arbres et les maisons assombrissent n'arrivent qu'avec leur vague, lue à
	 * la même distance des parcelles que celle des arbres. Au-delà des lieux que le nuanceur sait lire, les derniers partagent leur boite.
	 */
	public function testTheShadersFollowTheArrival(): void {

		$result = $this->hamlet('
			// Dix lieux de tailles diverses, au nord comme au sud
			const { L } = village([maison(rectangle(0, 0, 10, 10, 0), 6)]), soil = L.s.materials.ground;
			L.g.land = { islands: Array.from({ length: 10 }, (_, k) => rectangle(k * 90 - 400, (k % 3 - 1) * 200 + k * 7, 40 + k, 20 + k, 0)), moved: island => island };
			L.arrival = new MapSceneArrival(L, false);
			L.ground();
			const shader = { uniforms: {}, vertexShader: "", fragmentShader: "void main() {\n#include <emissivemap_fragment>\n}" };
			soil.onBeforeCompile(shader, null);

			// Le calcul de `pArrived()`, sur ce que le nuanceur reçoit : au sol, sa seconde coordonnée va vers le sud
			const lands = shader.uniforms.pLands.value, away = ({ x, n }) => Math.min(...Array.from({ length: MapSceneArrival.LANDS }, (_, i) => Math.hypot(Math.max(0, Math.abs(x - lands[i * 4]) - lands[i * 4 + 2]), Math.max(0, Math.abs(-n - lands[i * 4 + 1]) - lands[i * 4 + 3]))));
			const spots = Array.from({ length: 200 }, (_, k) => ({ x: (k % 20) * 50 - 500, n: Math.floor(k / 20) * 100 - 450 }));
			const text = shader.fragmentShader, at = part => text.lastIndexOf(part);

			const river = masked(() => 500, [], [stream([-90, 0], [90, 0])]);
			river.s.decor = Object.assign(river.s.decor, { material: new THREE.MeshToonMaterial(), bridgeCuts: () => ({ ramps: 2.4 }) });
			let water = null;
			Object.assign(river, { T: THREE, disposables: [], group: { add: added => water ??= added }, inside: () => true, arrival: L.arrival });
			run(river.water());
			const flood = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
			water.material.onBeforeCompile(flood, null);

			emit({
				apart: Math.max(...spots.map(p => Math.abs(away(p) - L.arrival.outward(p)))), home: Math.max(...L.g.land.islands.flat().map(away)), far: Math.max(...spots.map(away)),
				tide: [shader, flood].every(({ uniforms }) => uniforms.pTide.value === L.arrival.tide),
				// Le pré d\'avant se retient le premier, et le fondu vient après tout ce que le paysage peint
				ground: [text.indexOf("vec3 plain = diffuseColor.rgb;"), text.indexOf("diffuseColor.rgb = mix(diffuseColor.rgb, base"), at("diffuseColor.rgb = mix(plain, diffuseColor.rgb, pArrived(g, pTide.x));")],
				last: text.slice(at("pArrived(g, pTide.x)")).split("diffuseColor").length - 1,
				trees: [at("pu *= pArrived(g, pTide.y);"), at("smoothstep(.15, .8, pu + eaten)")], houses: [at("dark *= pArrived(vGround, pTide.y);"), at("mix(vec3(1.), vec3(.55, .63, .67), dark)")],
				water: flood.fragmentShader.includes("diffuseColor.a *= pArrived(vStream, pTide.x);") && flood.vertexShader.includes("vStream = position.xz;")
			});
		');

		$this->assertTrue($result['far'] > 100 and $result['apart'] < .1, 'le sol et les arbres lisent la même distance aux parcelles, à '.$result['apart'].' m près');
		$this->assertTrue($result['home'] < .01, 'aucun des dix lieux n\'est oublié');
		$this->assertTrue($result['tide'], 'le sol et l\'eau lisent la vague du paysage');
		[$plain, $painted, $faded] = $result['ground'];
		$this->assertTrue($plain >= 0 and $plain < $painted and $painted < $faded, 'le sol part du pré, et y revient là où la vague n\'est pas : '.json_encode($result['ground']));
		$this->assertEquals(1, $result['last'], 'seule l\'ombre des maisons se pose après le fondu');
		foreach(['trees' => 'des arbres', 'houses' => 'des maisons'] as $name => $label) {
			$this->assertTrue($result[$name][0] >= 0 and $result[$name][0] < $result[$name][1], 'l\'ombre '.$label.' ne les précède pas');
		}
		$this->assertTrue($result['water'], 'une rivière arrive avec le sol');

	}

	/**
	 * Le sol entre dès que les bâtiments sont posés. « Moins d'animations » et un paysage relu après un geste n'ont pas d'arrivée : tout y entre
	 * ensemble.
	 */
	public function testTheGroundDoesNotWaitForTheTrees(): void {

		$result = $this->three('
			const read = async (still, former = null) => {
				const log = [], L = Object.assign(await pasture(land(1), { source: { beasts: null } }), { former, removed: false, mounted: false, laid: false, arrival: null, next: null, break: null, objects: [], leaves: [], rivers: [], lakes: [] });
				L.g.land = { islands: [[{ x: -9, n: -9 }, { x: 9, n: -9 }, { x: 9, n: 9 }]], moved: island => island };
				Object.assign(L.s, { still, scene: { add: () => log.push("sol") }, attribute: () => log.push("mention"), landscape: L });
				Object.assign(L.s.decor, { elements: [], *narrow() {} });
				for(const name of ["bounds", "split", "read", "masks", "raster", "paint", "water", "models", "gather", "litter"]) L[name] = function*() {};
				for(const name of ["season", "ground", "settle"]) L[name] = () => {};
				L.hamlet = { *sow() { log.push("maisons"); } };
				L.seedMatrices = function*() { log.push("arbres"); };
				L.s.sign = { *lodge() { log.push("nom"); } };
				run(L.steps());
				return log;
			};
			emit({ opened: await read(false), still: await read(true), again: await read(false, { dispose() {} }) });
		');

		$this->assertEquals(['maisons', 'nom', 'sol', 'mention', 'arbres'], $result['opened'], 'à l\'ouverture, le sol entre avant que les arbres ne soient placés, une fois trouvée la place du nom, et sa source avec lui');
		$this->assertEquals(['maisons', 'nom', 'arbres', 'sol', 'mention'], $result['still'], 'sans animation, il les attend');
		$this->assertEquals(['maisons', 'nom', 'arbres', 'sol', 'mention'], $result['again'], 'relu après un geste aussi');

	}

	/**
	 * Le paysage attendait la peau de ses bêtes pour entrer, un cinquième de seconde de calcul pour ce qu'une vue d'ensemble ne montre pas.
	 * Relu après un geste sur le décor, il remplace un paysage dont les bêtes se voyaient, et n'entre donc qu'avec les siennes. Retiré
	 * pendant qu'elles se calculent, il ne laisse rien derrière lui.
	 */
	public function testTheLandscapeDoesNotWaitForItsBeastsWhenItOpens(): void {

		$result = $this->three('
			const raise = async (props = {}) => {
				const log = [], L = Object.assign(await pasture(land(1), { source: { beasts: baked() }, free: () => true, shore: () => 1e3 }), { former: null, removed: false, mounted: false, next: null, break: null, log });
				L.leaf = (x, n) => Math.abs(x) < 40 && Math.abs(n) < 40 ? L.leaves[0] : null;
				L.leaves = L.leaves.slice(0, 1);
				const herd = () => L.group.children.length > 0;
				Object.assign(L.s, { still: true, scene: { add: () => log.push(["entre", herd()]), remove() {} }, attribute() {}, detail: { renew: () => log.push(["plafond", herd()]) }, landscape: L });
				Object.assign(L.s.decor, { elements: [], *narrow() {} });
				for(const name of ["bounds", "split", "read", "masks", "raster", "paint", "water", "models", "sow", "seedMatrices", "litter"]) L[name] = function*() {};
				for(const name of ["season", "ground", "settle"]) L[name] = () => {};
				return Object.assign(L, props);
			};
			const until = async done => { for(let k = 0; k < 500 && done() === false; k++) await new Promise(resolve => setTimeout(resolve, 10)); return done(); };

			const opened = await raise();
			await opened.mount();
			const first = { mounted: opened.mounted, herd: opened.herd !== null };
			first.joined = await until(() => opened.herd !== null && opened.log.length > 1);
			first.beasts = opened.herd?.beasts.length ?? 0;

			const former = { next: 1, moved: null, dispose() { this.gone = true; } }, again = await raise({ former });
			await again.mount();

			const closed = await raise();
			await closed.mount();
			const { gathered } = closed;
			closed.dispose();
			await new Promise(resolve => setTimeout(resolve, 600));

			emit({ first, opened: opened.log, again: again.log.slice(0, 1), replaced: former.gone === true, closed: { placed: gathered.beasts.length, herd: closed.herd !== null, inside: gathered.group.parent !== null } });
		');

		$this->assertEquals(['mounted' => TRUE, 'herd' => FALSE], array_slice($result['first'], 0, 2), 'à l\'ouverture, le paysage est là avant ses bêtes');
		$this->assertTrue($result['first']['joined'] and $result['first']['beasts'] > 2, 'elles le rejoignent, '.$result['first']['beasts'].' en tout');
		$this->assertEquals([['entre', FALSE], ['plafond', TRUE]], $result['opened'], 'et le plafond de la scène se recompte avec elles');
		$this->assertEquals([[['entre', TRUE]], TRUE], [$result['again'], $result['replaced']], 'relu après un geste, il prend la place de l\'ancien avec ses bêtes');
		$this->assertTrue($result['closed']['placed'] > 2, 'le paysage fermé avait des bêtes à montrer');
		$this->assertEquals([FALSE, FALSE], [$result['closed']['herd'], $result['closed']['inside']], 'elles n\'y entrent plus');

	}

	/**
	 * Les modèles, une grille de distances ou les places de tous les arbres prenaient chacun une seule tranche, jusqu'à soixante-dix
	 * millisecondes sans rendre la main à la page. Le travail se compte et ne se chronomètre pas : le même sur tous les postes.
	 */
	public function testNoSliceCarriesAWholeStep(): void {

		$result = $this->sown('
			const { slices } = MapScene, { GRID, TEX } = MapSceneLandscape;
			let steps = 0;
			MapScene.slices = (count, size, each) => slices(count, size, i => { steps++; each(i); });
			// Ce que `read` compte en tout, et dans la tranche la plus lourde
			const weigh = (work, read = () => steps) => {
				const weights = [];
				for(let done = false; done === false;) {
					const before = read();
					({ done } = work.next());
					weights.push(read() - before);
				}
				return [weights.reduce((sum, weight) => sum + weight, 0), Math.max(...weights)];
			};

			// La grille telle que `masks()` la demande, sur un canevas où rien n\'est peint
			context.document.createElement = () => ({ getContext: () => ({ getImageData: () => ({ data: new Uint8ClampedArray(GRID * GRID * 4) }) }) });
			const grid = weigh(MapSceneLandscape.prototype.field.call({ N: GRID, H: 1, C: { x: 0, n: 0 }, step: 1 }, () => {}));
			const { L } = await grow(null);
			L.kinds = [];
			const vertices = () => L.kinds.reduce((sum, { geometry }) => sum + geometry.attributes.position.count, 0), models = weigh(L.models(), vertices);
			// Un bois de vingt mille pieds, que son plafond garde tous
			L.masse.items = Array.from({ length: 20000 }, (_, i) => ({ x: i % 200, n: i / 100, y: 0, s: 1, t: 0, c: 1, h: 1, sx: null, d: 1, hidden: false }));
			Object.assign(L, { former: { reach: { tree: 1e9 } }, map: new Uint8Array(TEX * TEX * 4), texMap: {} });
			emit({ grid, models, places: weigh(L.seedMatrices()), litter: weigh(L.litter()) });
		');

		foreach(['grid' => [2400, 150, 'rangées et colonnes d\'une grille, de l\'image lue aux distances'], 'models' => [5000, 1500, 'sommets de modèles'], 'places' => [20000, 1500, 'places d\'arbres'], 'litter' => [22300, 2000, 'pieds, rangées de la grille et de la carte dans l\'herbe ternie sous les arbres']] as $step => [$all, $most, $label]) {
			$this->assertTrue($result[$step][0] >= $all, $result[$step][0].' '.$label.' à calculer');
			$this->assertTrue($result[$step][1] <= $most, 'une tranche en porte '.$result[$step][1].', pour '.$most.' au plus');
		}

	}

	/**
	 * Le paysage éteint, ou la scène quittée, entre deux tranches des modèles ou des places ne laisse rien à la carte graphique.
	 */
	public function testALandscapeLeftBetweenTwoSlicesKeepsNothing(): void {

		$result = $this->three('
			const left = [];
			let seen = 0;
			for(let stop = 1, done = false; done === false; stop++) {
				const L = Object.assign(await pasture(land(1), {}), { former: null, next: null, removed: false }), steps = (function*() { yield* L.models(); yield* L.seedMatrices(); })();
				for(let k = 0; k < stop && done === false; k++) ({ done } = steps.next());
				const held = new Set(L.kinds.flatMap(({ geometry, material, mesh }) => [geometry, material, mesh]).filter(object => object));
				seen = held.size;
				held.forEach(object => object.addEventListener("dispose", () => held.delete(object)));
				L.dispose();
				left.push(held.size);
			}
			emit({ seen, stops: left.length, left: Math.max(...left) });
		');

		$this->assertTrue($result['seen'] > 80 and $result['stops'] > 40, $result['seen'].' objets montés en '.$result['stops'].' tranches');
		$this->assertEquals(0, $result['left'], 'arrêté à chacune, le paysage a tout libéré');

	}

	/**
	 * Une cuisson perdue ou dépareillée ne doit pas emporter le paysage : il se monte sans bêtes, et la redemande la fois suivante,
	 * à l'adresse que portent les pages de la scène.
	 */
	public function testTheLandscapeStandsWithoutItsBeasts(): void {

		$result = $this->three('
			const answer = value => ({ ok: true, json: async () => JSON.parse(new TextDecoder().decode(value)), arrayBuffer: async () => value });
			let asked = [], bake = null, landscape = { scale: 1 };
			Object.assign(context, {
				fetch: async url => { asked.push(url); return bake(url.match(/^\/static\/production\/map\/model\/(models\.(?:json|bin))\?[0-9a-f]{8}$/)[1]); },
				Ajax: { Query: class { method() { return this; } url() { return this; } fetch() { return Promise.resolve({ landscape }); } } }
			});
			const nodes = { "[data-scene-landscape]": { dataset: { url: "/map/landscape" } }, "[data-scene-directory]": { dataset: { sceneBake: '.json_encode(json_encode(SceneLib::getBake())).' } } };
			const container = { qs: selector => nodes[selector] };

			const mount = async answers => {
				bake = answers; asked = [];
				const source = await MapSceneLandscape.load(container), L = await pasture(land(1), { source, free: () => true, shore: () => 1e3 });
				L.leaf = () => L.leaves[0];
				run(L.models());
				run(L.gather()); run(L.release());
				const look = x => { L.s.camera.position.x = x; L.s.camera.updateMatrixWorld(true); L.frame(0); return L.herd === null ? 0 : sum("near") + sum("far"); };
				const kinds = Object.values(L.herd?.kinds ?? {}).filter(({ beasts }) => beasts.length > 0), sum = name => kinds.reduce((total, { meshes }) => total + (meshes[name].visible ? meshes[name].geometry.instanceCount : 0), 0);
				return { scale: source.scale, asked: asked.length, herds: L.herd?.beasts.length ?? 0, bodies: look(0), shades: sum("shade"), away: look(1e4) };
			};

			const result = {
				lost: await mount(name => name === "models.bin" ? { ok: false, status: 404 } : answer(bytes(name))),
				mismatched: await mount(name => answer(name === "models.bin" ? new ArrayBuffer(9) : bytes(name))),
				whole: await mount(name => answer(bytes(name)))
			};

			// Une autre structure, sans tuile lue
			nodes["[data-scene-landscape]"].dataset.url = "/map/landscape/none";
			landscape = null;
			emit({ ...result, none: await MapSceneLandscape.load(container) });
		');

		foreach(['lost' => 'une cuisson perdue', 'mismatched' => 'un binaire d\'une autre cuisson'] as $case => $label) {
			$this->assertEquals(['scale' => 1, 'asked' => 2, 'herds' => 0, 'bodies' => 0, 'shades' => 0, 'away' => 0], $result[$case], $label.' laisse le paysage et n\'y pose aucune bête');
		}
		$this->assertEquals([1, 2], [$result['whole']['scale'], $result['whole']['asked']], 'la cuisson se redemande au paysage suivant');
		$this->assertTrue($result['whole']['herds'] > 0, 'et ses bêtes reviennent');
		$this->assertEquals([$result['whole']['herds'], $result['whole']['herds']], [$result['whole']['bodies'], $result['whole']['shades']], 'chacune dessinée une fois, avec son ombre');
		$this->assertEquals(0, $result['whole']['away'], 'et aucune quand la vue est ailleurs');
		$this->assertTrue(array_key_exists('none', $result) and $result['none'] === NULL, 'sans tuile lue, les bêtes seules ne font pas un paysage');

	}

	/**
	 * Le paysage s'allumait sur une vue serrée, où il ne montrait qu'un sol et un coin de toit.
	 */
	public function testTheViewStepsBackWhenTheLandscapeIsTurnedOn(): void {

		$result = $this->view('
			const from = (options, time = 4000) => { const v = open(options), before = v.pose(); v.scene.stepBack(); v.play(0, time); return { zoom: round(v.camera.zoom), still: v.pose() === before }; };

			const v = open({ zoom: 1.8 });
			v.scene.stepBack();
			v.play(0, 500);
			const middle = v.camera.zoom;
			listeners.get("pointerdown")();
			const stopped = v.camera.zoom;
			v.play(500, 5000);

			// Le bord du pré ramène la cible, et la caméra avec elle, pendant que la vue recule
			const pushed = open({ zoom: 1.8 });
			pushed.scene.stepBack();
			pushed.play(0, 500);
			pushed.controls.target.x += 30;
			pushed.camera.position.x += 30;
			const shifted = pushed.pose();
			pushed.play(500, 5000);

			const reduced = open({ zoom: 1.8, reduced: true });
			reduced.scene.stepBack();

			emit({
				large: from({ zoom: 1.8 }), small: from({ zoom: 3, on: 1 }), far: from({ zoom: 4 }), floor: from({ zoom: 1.8, minZoom: 1.5 }), wide: from({ zoom: .9 }),
				gesture: [middle > 1.1 && middle < 1.7, stopped === middle, v.camera.zoom === middle, listeners.size],
				pushed: pushed.pose() === shifted,
				reduced: [round(reduced.camera.zoom), listeners.size],
			});
		');

		// Vue de dessus, 200 m de haut au zoom 1, cadrée à 92 % : 100 m de parcelle et 40 m de chaque côté donnent 200 / 180 x .92,
		// 20 m de parcelle, 200 / 100 x .92
		$this->assertEquals(['zoom' => 1.022, 'still' => TRUE], $result['large'], 'la vue recule jusqu\'à montrer 40 m autour de la parcelle, sans quitter son centre ni tourner');
		$this->assertEquals(['zoom' => 1.84, 'still' => TRUE], $result['small'], 'autour de la parcelle qu\'elle regarde, pas de la plus grande');
		$this->assertEquals(2, $result['far']['zoom'], 'une vue très serrée ne recule que du double');
		$this->assertEquals(1.5, $result['floor']['zoom'], 'sans passer le plancher du zoom');
		$this->assertEquals(['zoom' => 0.9, 'still' => TRUE], $result['wide'], 'une vue déjà plus large ne bouge pas');
		$this->assertEquals([TRUE, TRUE, TRUE, 0], $result['gesture'], 'un geste l\'arrête où elle est, et plus rien ne la bouge ensuite');
		$this->assertTrue($result['pushed'], 'une cible déplacée en route le reste, sans que la vue y revienne');
		$this->assertEquals([1.022, 0], $result['reduced'], 'avec moins d\'animations demandées, elle y est d\'un coup, sans vol');

	}

	/**
	 * Le recul s'arrêtait sur un nom de structure coupé par le haut de la vue ou caché par les boutons.
	 */
	public function testTheNameIsReadWholeWhereTheViewStopsSteppingBack(): void {

		$result = $this->view('
			// Le zoom d\'arrivée et le déplacement de la vue vers l\'est et vers le nord, en mètres
			const back = (options, time = 4000) => {
				const v = open(options), { x, z } = v.controls.target, from = v.camera.position.clone();
				v.scene.stepBack();
				v.play(0, time);
				const moved = [v.controls.target.x - x, z - v.controls.target.z], followed = v.camera.position.clone().sub(from);
				return { zoom: round(v.camera.zoom), moved: moved.map(d => Math.round(d * 10) / 10 + 0), together: round(followed.x) === round(moved[0]) && round(-followed.z) === round(moved[1]) };
			};
			const sign = (low, high) => [-20, 20, low, high];

			emit({
				inside: back({ zoom: 1.8, sign: sign(60, 70) }),
				slid: back({ zoom: 1.8, sign: sign(95, 105) }),
				reduced: back({ zoom: 1.8, sign: sign(95, 105), reduced: true }, 0),
				side: back({ zoom: 1.8, sign: [170, 200, 0, 10] }),
				further: back({ zoom: 1.8, sign: sign(135, 145) }),
				tight: back({ zoom: 1.8, sign: sign(210, 220) }),
				last: back({ zoom: 1.8, sign: sign(223, 233) }),
				away: back({ zoom: 1.8, sign: sign(230, 240) }),
				floor: back({ zoom: 1.8, sign: sign(160, 170), minZoom: 1 }),
				buttons: back({ zoom: 1.8, sign: sign(75, 85), row: 40 }),
				over: back({ zoom: 1.8, sign: sign(135, 145), row: 150 }),
				masked: back({ zoom: 1.8, sign: sign(100, 110), usable: .6, row: 40 }),
				between: back({ zoom: 1.8, sign: sign(105, 115), row: 40, gap: [100, 350] }),
				published: back({ zoom: 1.8, sign: sign(105, 115), row: 40, gap: [100, 350], published: true }),
				hidden: back({ zoom: 1.8, sign: sign(95, 105), hidden: true }),
				covered: back({ zoom: 1.8, sign: sign(90, 100), usable: .5 }),
				part: back({ zoom: 1.8, sign: sign(90, 100), usable: .4 }),
				corner: back({ zoom: 1.8, sign: sign(98, 108), usable: .633 }),
				frieze: back({ zoom: 3.2, usable: .75 }),
				meadow: back({ zoom: 2.2, on: 1, usable: .75 }),
				around: back({ zoom: 1.9, aside: 40 }),
				wider: back({ zoom: 4.6, east: 80 }),
				aside: back({ zoom: 1.8, sign: sign(95, 105), aside: 200 }),
				wide: back({ zoom: 1, sign: sign(95, 105) }),
				flat: (() => {
					const v = open({ zoom: 1.8, sign: sign(150, 160), oblique: true }), { x, z } = v.controls.target;
					v.scene.stepBack();
					v.play(0, 4000);
					return [Math.hypot(v.controls.target.x - x, v.controls.target.z - z) > 1, round(v.controls.target.y) + 0];
				})(),
			});
		');

		// Vue de dessus, 400 m sur 200 au zoom 1, cadrée à 92 %. La parcelle va de -50 à 50, et le recul s'arrête au zoom 1.022, où la
		// vue tient de -90 à 90 vers le nord et de -180 à 180 vers l'est
		$this->assertEquals(['zoom' => 1.022, 'moved' => [0, 0], 'together' => TRUE], $result['inside'], 'un nom déjà entier ne déplace pas la vue');
		$this->assertEquals(['zoom' => 1.022, 'moved' => [0, 15], 'together' => TRUE], $result['slid'], 'un nom qui dépasse de 15 m déplace la vue de 15 m, au même recul, la caméra avec sa cible');
		$this->assertEquals($result['slid'], $result['reduced'], 'avec moins d\'animations demandées, elle y est d\'un coup');
		$this->assertEquals([20, 0], $result['side']['moved'], 'de même sur le côté');
		$this->assertEquals(['zoom' => .944, 'moved' => [0, 47.5], 'together' => TRUE], $result['further'], 'un décalage qui couperait la parcelle ne suffit pas : la vue recule jusqu\'à la montrer avec le nom, 195 m');
		$this->assertEquals(['zoom' => .741, 'moved' => [0, 85], 'together' => TRUE], $result['tight'], 'quand la marge des cadrages manque, le nom et la parcelle vont jusqu\'aux bords de la vue');
		$this->assertEquals(['zoom' => .707, 'moved' => [0, 91.5], 'together' => TRUE], $result['last'], 'un nom qui demande de reculer deux fois et demie, et un peu plus, se lit encore');
		$this->assertEquals(['zoom' => 1.022, 'moved' => [0, 0], 'together' => TRUE], $result['away'], 'un nom qui en demande plus de 2,6 est laissé, et la parcelle garde la vue');
		$this->assertEquals(['zoom' => 1.022, 'moved' => [0, 0], 'together' => TRUE], $result['floor'], 'comme celui qui passerait sous le plancher du zoom');
		$this->assertEquals([0, 13.8], $result['buttons']['moved'], 'les boutons du haut ne couvrent pas le nom');
		$this->assertEquals($result['further'], $result['over'], 'sauf s\'il ne tient pas entre eux et la frise : il va alors jusqu\'au haut de la vue');
		$this->assertEquals(['zoom' => .753, 'moved' => [0, 9.1], 'together' => TRUE], $result['masked'], 'quand les boutons couvriraient le nom à côté de la parcelle entière, le nom passe dessous, avec ce que la vue montrait d\'elle');
		$this->assertEquals(['zoom' => 1.022, 'moved' => [49.3, 25], 'together' => TRUE], $result['between'], 'ou entre les boutons de gauche et ceux de droite, si la vue y recule moins');
		$this->assertEquals($result['between'], $result['published'], 'le nom que porte la page publique ne couvre pas l\'enseigne non plus');
		$this->assertEquals($result['inside'], $result['hidden'], 'une enseigne effacée ne déplace pas la vue');
		$this->assertEquals(['zoom' => .9, 'moved' => [0, -54.4], 'together' => TRUE], $result['covered'], 'la frise couvrait une moitié de la parcelle : la vue la montre entière, et laisse un nom qui n\'y tient pas avec elle');
		$this->assertEquals(['zoom' => .828, 'moved' => [0, -16.9], 'together' => TRUE], $result['part'], 'une parcelle plus grande que la vue ne retient que ce qui s\'en voyait');
		$this->assertEquals(['zoom' => .737, 'moved' => [0, -20.8], 'together' => TRUE], $result['corner'], 'la vue recule pour garder la parcelle entière avec le nom, au-dessus de la frise');
		$this->assertEquals(['zoom' => 1.6, 'moved' => [0, -7.8], 'together' => TRUE], $result['frieze'], 'la frise couvre le quart du bas : la vue recule depuis le milieu de ce qu\'elle laisse voir, et ne rapproche pas la parcelle d\'elle');
		$this->assertEquals(['zoom' => 1.124, 'moved' => [0, -10.9], 'together' => TRUE], $result['meadow'], 'quand ils tiennent, les 40 m du bas se voient au-dessus de la frise');
		$this->assertEquals(['zoom' => .95, 'moved' => [0, -33.2], 'together' => TRUE], $result['around'], 'la vue regardait un bord de la parcelle : elle se décale pour en montrer aussi les 40 m autour, qui y tiennent');
		$this->assertEquals(['zoom' => 2.3, 'moved' => [-43, 0], 'together' => TRUE], $result['wider'], 'quand ils n\'y tiennent pas, elle montre au moins toute la largeur de la parcelle, même trop haute pour elle');
		$this->assertEquals(['zoom' => .9, 'moved' => [0, 0], 'together' => TRUE], $result['aside'], 'une vue qui ne montrait rien de la parcelle recule sur place');
		$this->assertEquals(['zoom' => 1, 'moved' => [0, 0], 'together' => TRUE], $result['wide'], 'une vue déjà aussi large ne bouge pas');
		$this->assertEquals([TRUE, 0], $result['flat'], 'vue de biais, la cible se décale sans quitter le sol');

	}

	/**
	 * Le clic qui allume commence par un `pointerdown`, qui pose le survol d'ouverture : le recul part de la vue posée.
	 */
	public function testTheLandscapeTurnedOnDuringTheOpeningFlightDoesNotMakeTheViewJump(): void {

		$result = $this->view('
			const v = open({ zoom: 2.5, oblique: true }), arrival = v.pose();
			v.ambience.startIntro(v.camera, v.controls);
			v.play(0, 1000);
			const turned = v.pose() !== arrival;

			listeners.get("pointerdown")();
			const landed = [v.pose() === arrival, v.camera.zoom];
			v.scene.stepBack();
			const same = v.camera.zoom;
			const jump = v.play(1050, 6000);

			emit({ turned, landed, same, still: v.pose() === arrival, jump, zoom: round(v.camera.zoom), listeners: listeners.size });
		');

		$this->assertTrue($result['turned'], 'le survol d\'ouverture est en cours');
		$this->assertEquals([TRUE, 2.5], $result['landed'], 'le geste le pose à son arrivée');
		$this->assertEquals(2.5, $result['same'], 'l\'allumage part de cette vue');
		$this->assertTrue($result['jump'] < 0.05, 'd\'une image à l\'autre, l\'échelle ne change jamais de plus de 5 %');
		$this->assertTrue($result['still'], 'et la vue garde son centre et son orientation');
		// Vue de l'angle de la scène : le coin de la parcelle est à 100 / √6 + 40 / √3 m du centre en hauteur, soit 200 / 127,8 x .92
		$this->assertTrue(abs($result['zoom'] - 1.44) < 0.01, 'elle recule jusqu\'à son cadrage');
		$this->assertEquals(0, $result['listeners'], 'et n\'écoute plus aucun geste');

	}

	/**
	 * Sur une structure d'une seule parcelle, la vue d'ensemble est déjà au plancher du zoom : sans plancher plus large, le paysage
	 * s'allumait sans que la vue bouge.
	 */
	public function testTheZoomFloorFollowsTheLandscape(): void {

		$result = $this->view('
			const scene = options => {
				const v = open(options);
				Object.assign(v.scene, { decor: { active: false }, landscape: { mounted: true }, landscaped: false, framings: [{ width: 100, height: 100 }], framingLandscape: { width: 180, height: 180 } });
				v.controls.maxZoom = 10;
				v.controls.minZoom = v.scene.zoomFloor(1, false);
				return v;
			};
			const state = v => [round(v.controls.minZoom), round(v.camera.zoom)];

			// La vue d\'ensemble, au plancher
			const v = scene({ zoom: 1.84 }), closed = state(v);
			v.scene.setLandscaped(true);
			const widened = state(v);
			v.play(0, 4000);
			const back = state(v);

			// Éteint : la vue revient avec le plancher, image par image
			v.scene.setLandscaped(false);
			const off = state(v), jump = v.play(5000, 9000), returned = state(v);

			// Un geste pendant le retour : il n\'arrête pas la vue sous le plancher, et s\'il la rapproche, elle garde ce qu\'il a choisi
			const away = scene({ zoom: 1.022 });
			away.scene.landscaped = true;
			away.scene.setLandscaped(false);
			away.play(0, 400);
			const gestures = listeners.size;
			away.camera.zoom = 2.5;
			away.play(400, 4000);

			// Rallumé pendant le retour, le paysage le laisse finir, puis la vue recule
			const again = scene({ zoom: 1.022 });
			again.scene.landscaped = true;
			again.scene.setLandscaped(false);
			again.play(0, 400);
			const middle = again.camera.zoom;
			again.scene.setLandscaped(true);
			const turned = [again.camera.zoom === middle, middle > 1.03 && middle < 1.8, again.play(400, 9000) < .05, state(again)];

			// Une vue plus proche que le plancher ne bouge pas quand le paysage s\'éteint
			const near = scene({ zoom: 5 });
			near.scene.landscaped = true;
			near.scene.setLandscaped(false);
			near.play(0, 4000);

			const reduced = scene({ zoom: 1.84, reduced: true });
			reduced.scene.setLandscaped(true);
			reduced.play(0, 0);
			const direct = [state(reduced)];
			reduced.scene.setLandscaped(false);
			direct.push(state(reduced));

			emit({ closed, widened, back, off, jump, returned, gestures, away: state(away), turned, near: state(near), direct });
		');

		$this->assertEquals([1.84, 1.84], $result['closed'], 'paysage éteint, la vue d\'ensemble est au plancher');
		$this->assertEquals([1.022, 1.84], $result['widened'], 'allumé, le plancher s\'élargit de 40 m autour de la structure, sans que la vue saute');
		$this->assertEquals([1.022, 1.022], $result['back'], 'et la vue recule jusque-là');
		$this->assertEquals([1.022, 1.022], $result['off'], 'éteint, le plancher ne remonte pas avant la vue, qu\'il ferait sauter');
		$this->assertTrue($result['jump'] < 0.05, 'd\'une image à l\'autre, l\'échelle ne change jamais de plus de 5 %');
		$this->assertEquals([1.84, 1.84], $result['returned'], 'il retrouve sa place avec elle');
		$this->assertEquals(0, $result['gestures'], 'aucun geste n\'arrête la vue sous le plancher');
		$this->assertEquals([1.84, 2.5], $result['away'], 'une vue rapprochée en route garde son zoom, au-dessus du plancher revenu');
		$this->assertEquals([TRUE, TRUE, TRUE, [1.022, 1.022]], $result['turned'], 'rallumé en route, le paysage retrouve son plancher sans que la vue saute');
		$this->assertEquals([1.84, 5], $result['near'], 'une vue plus proche ne bouge pas');
		$this->assertEquals([[1.022, 1.022], [1.84, 1.84]], $result['direct'], 'avec moins d\'animations demandées, l\'un et l\'autre d\'un coup');

	}

	/**
	 * Le paysage se lit, puis se monte par tranches, et l'image qui le montre la première est longue à dessiner : un recul parti au
	 * clic avançait d'un pas pendant qu'elle se dessinait, et partait pour rien quand la lecture échouait.
	 */
	public function testTheViewStepsBackOnceTheLandscapeIsSeen(): void {

		$result = $this->view('
			const v = open({ zoom: 3 }), before = v.pose();
			Object.assign(v.scene, { decor: { active: false }, framings: [{ width: 100, height: 100 }], framingLandscape: { width: 180, height: 180 } });
			v.controls.maxZoom = 10;
			v.scene.setLandscaped(true);

			// La donnée n\'est pas là, puis le paysage se monte
			v.play(0, 10000);
			const unread = v.camera.zoom;
			v.scene.landscape = { mounted: false };
			v.play(10000, 12000);
			const mounting = v.camera.zoom;

			// L\'image qui le montre dure 400 ms : la suivante est la première du recul
			v.scene.landscape.mounted = true;
			v.play(12000, 12000);
			v.play(12400, 12400);
			const seen = v.camera.zoom, leaving = v.ambience.flight !== null, jump = v.play(12400, 16000), back = round(v.camera.zoom);

			// Éteint, la vue revient au plancher. Rallumé, la donnée est en mémoire, et le paysage remonté la fait repartir dès qu\'il se voit
			v.scene.landscape = null;
			v.scene.setLandscaped(false);
			v.play(16000, 20000);
			const returned = v.camera.zoom;
			v.scene.setLandscaped(true);
			v.scene.landscape = { mounted: true };
			v.play(20000, 20000);
			v.play(20016, 20050);

			emit({ unread, mounting, seen, leaving, jump, back, still: v.pose() === before, again: v.camera.zoom < returned });
		');

		$this->assertEquals(3, $result['unread'], 'sans la donnée du paysage, la vue ne bouge pas');
		$this->assertEquals(3, $result['mounting'], 'ni pendant qu\'il se monte');
		$this->assertEquals([3, TRUE], [$result['seen'], $result['leaving']], 'une fois qu\'il se voit, le recul part de la vue telle qu\'elle est, sans compter le temps que l\'image a pris');
		$this->assertTrue($result['jump'] < 0.05, 'd\'une image à l\'autre, l\'échelle ne change jamais de plus de 5 %');
		$this->assertEquals([1.5, TRUE], [$result['back'], $result['still']], 'la vue recule du double, sans quitter son centre');
		$this->assertTrue($result['again'], 'rallumé, le paysage déjà lu la fait reculer dès l\'image qui suit la sienne');

		// `MapScene` ne monte pas sa boucle sous node : l'ordre de ses appels se lit dans sa source
		$source = file_get_contents(LIME_DIRECTORY.'/production/map/static/js/scene.js');
		$loop = strstr(strstr($source, "\t\tthis.renderer.setAnimationLoop(time => {\n") ?: '', "\n\t\t});\n", TRUE) ?: '';
		$calls = array_map(fn($call) => strpos($loop, "\t\t\t".$call."\n"), ['this.ambience.fly(time, this.camera, this.controls);', 'this.renderer.render(this.scene, this.camera);', 'this.followLandscape();']);

		$this->assertTrue(in_array(FALSE, $calls, TRUE) === FALSE, 'la boucle des images joue le vol, dessine, puis regarde si le paysage se voit');
		$this->assertTrue($calls[0] < $calls[1] and $calls[1] < $calls[2], 'dans cet ordre');

	}

	/**
	 * Entre le clic et la pose, l'utilisateur garde la main : ce qu'il regarde n'est plus la vue que le recul devait élargir.
	 */
	public function testAViewMovedBeforeTheLandscapeIsSeenStaysThere(): void {

		$result = $this->view('
			const zoomed = act => {
				const v = open({ zoom: 3 });
				Object.assign(v.scene, { decor: { active: false }, framings: [{ width: 100, height: 100 }], framingLandscape: { width: 180, height: 180 } });
				v.controls.maxZoom = 10;
				v.scene.setLandscaped(true);
				v.play(0, 500);
				act(v);
				const { zoom } = v.camera, pose = v.pose();
				v.scene.landscape ??= { mounted: true };
				v.play(600, 5000);
				return [v.camera.zoom === zoom, v.pose() === pose];
			};
			const move = (v, x) => { v.controls.target.x += x; v.camera.position.x += x; };

			emit({
				still: zoomed(() => {}),
				closer: zoomed(v => { v.camera.zoom = 3.2; }),
				farther: zoomed(v => { v.camera.zoom = 2.5; }),
				panned: zoomed(v => move(v, 10)),
				turned: zoomed(v => { v.camera.position.x += 60; v.camera.lookAt(v.controls.target); }),
				settling: zoomed(v => move(v, .3)),
				off: zoomed(v => v.scene.setLandscaped(false)),
				// L\'autre parcelle, au même zoom : le cadrage déplace la caméra et sa cible
				plot: zoomed(v => move(v, 500)),
			});
		');

		$this->assertEquals([FALSE, TRUE], $result['still'], 'une vue laissée en place recule');
		$this->assertEquals([TRUE, TRUE], $result['closer'], 'une vue rapprochée ne bouge plus');
		$this->assertEquals([TRUE, TRUE], $result['farther'], 'une vue éloignée non plus');
		$this->assertEquals([TRUE, TRUE], $result['panned'], 'ni une vue déplacée');
		$this->assertEquals([TRUE, TRUE], $result['turned'], 'ni une vue tournée');
		$this->assertEquals([TRUE, TRUE], $result['plot'], 'ni une autre parcelle choisie');
		$this->assertEquals([TRUE, TRUE], $result['off'], 'éteint avant de se voir, le paysage ne la fait pas reculer');
		$this->assertEquals([FALSE, TRUE], $result['settling'], 'l\'amorti d\'un geste d\'avant le clic, 30 cm sur 67 m vus, ne retient pas le recul');

	}

	/**
	 * Chaque allumage reculait de la vue du moment, déjà reculée par le précédent : elle s'éloignait un peu plus à chaque fois.
	 */
	public function testTheLandscapeTurnedOnAgainGivesTheSameView(): void {

		$result = $this->view('
			'.self::SWITCHES.'
			const state = v => round(v.camera.zoom) + " " + v.pose();
			// Dix allumages, et la vue de chacun
			const ten = (v, start) => {
				const on = [], off = [];
				for(let i = 0; i < 10; i++) {
					light(v);
					on.push(state(v));
					dark(v);
					off.push(state(v));
				}
				return { on: new Set(on).size, off: new Set(off).size, zooms: [on[0], off[0]].map(parseFloat), moved: on[0].split(" ")[1] !== start };
			};
			const tens = options => { const v = made(options); return ten(v, v.pose()); };

			// Le clic qui éteint arrête le recul une demi-seconde après son départ. Sur le relief, la caméra a glissé le long de son regard entre
			// les deux
			const cut = seat => {
				const v = made({ zoom: 1.8, sign: sign(150, 160), oblique: true }), whole = made({ zoom: 1.8, sign: sign(150, 160), oblique: true });
				light(whole);
				light(v, 500);
				listeners.get("pointerdown")();
				if(seat) [v.controls.target, v.camera.position].forEach(p => p.addScaledVector(v.camera.getWorldDirection(new THREE.Vector3()), 30));
				const middle = state(v), short = v.camera.zoom > whole.camera.zoom * 1.05;
				dark(v);
				light(v);
				return [short, state(v) === middle];
			};

			// La page s\'est ouverte paysage allumé
			const opened = made({ zoom: 2.5, sign: sign(223, 233) }), first = state(opened);
			Object.assign(opened.scene, { landscaped: true, landscape: { mounted: true } });
			dark(opened);
			light(opened);

			// Éteint avant de s\'être vu
			const unseen = made({ zoom: 2.5 });
			unseen.scene.setLandscaped(true);
			dark(unseen);
			const waited = unseen.camera.zoom;
			light(unseen);

			emit({
				far: tens({ zoom: 2.5, sign: sign(223, 233) }),
				slid: tens({ zoom: 1.8, sign: sign(95, 105) }),
				small: tens({ zoom: 1.84, small: true }),
				both: tens({ zoom: 1.9, sign: sign(95, 105), small: true }),
				reduced: tens({ zoom: 1.9, sign: sign(95, 105), small: true, reduced: true }),
				// Un demi-mètre de décalage passe sous l\'écart que la vue tolère
				nudged: tens({ zoom: 1.8, sign: sign(84.5, 90.5), reduced: true }),
				wide: tens({ zoom: .9 }),
				cut: cut(false), seated: cut(true),
				opened: state(opened) === first,
				unseen: [waited, round(unseen.camera.zoom)],
			});
		');

		$this->assertEquals(['on' => 1, 'off' => 1, 'zooms' => [1.25, 1.25], 'moved' => FALSE], $result['far'], 'dix allumages rendent la vue du premier, reculée du double');
		$this->assertEquals(['on' => 1, 'off' => 1, 'zooms' => [1.022, 1.022], 'moved' => TRUE], $result['slid'], 'de même quand elle s\'est décalée pour montrer le nom');
		$this->assertEquals(['on' => 1, 'off' => 1, 'zooms' => [1.022, 1.84], 'moved' => FALSE], $result['small'], 'et quand elle revient à la parcelle choisie à chaque fois que le paysage s\'éteint');
		$this->assertEquals(['on' => 1, 'off' => 1, 'zooms' => [1.022, 1.84], 'moved' => TRUE], $result['both'], 'avec le décalage et le retour');
		$this->assertEquals(['on' => 1, 'off' => 1, 'zooms' => [1.022, 1.84], 'moved' => TRUE], $result['reduced'], 'avec moins d\'animations demandées aussi');
		$this->assertEquals(['on' => 1, 'off' => 1, 'zooms' => [1.022, 1.022], 'moved' => TRUE], $result['nudged'], 'et un décalage trop petit pour passer pour un geste ne s\'ajoute pas d\'un allumage à l\'autre');
		$this->assertEquals(['on' => 1, 'off' => 1, 'zooms' => [.9, .9], 'moved' => FALSE], $result['wide'], 'une vue déjà aussi large ne bouge à aucun des dix');
		$this->assertEquals([TRUE, TRUE], $result['cut'], 'éteint pendant le recul, le paysage rallumé laisse la vue où le clic l\'a arrêtée');
		$this->assertEquals([TRUE, TRUE], $result['seated'], 'sur le relief aussi, où la caméra glisse le long de son regard');
		$this->assertTrue($result['opened'], 'une page ouverte paysage allumé garde sa vue');
		$this->assertEquals([2.5, 1.25], $result['unseen'], 'un paysage éteint avant de s\'être vu recule la vue la fois suivante');

	}

	/**
	 * Une parcelle choisie dans la liste entre deux allumages restait serrée : le paysage rallumé prenait le cadrage de la scène pour un geste.
	 */
	public function testAViewTheSceneFramesStepsBackAgain(): void {

		$result = $this->view('
			'.self::SWITCHES.'
			// Le paysage s\'éteint depuis `time` millisecondes quand `act` se joue : le zoom qu\'il laisse, puis celui du paysage rallumé
			const again = (options, time, act) => {
				const v = made(options);
				light(v);
				dark(v, time);
				act(v);
				const { zoom } = v.camera;
				light(v);
				return [zoom, v.camera.zoom].map(round);
			};
			const small = { zoom: 3, small: true }, pan = (v, x) => { v.controls.target.x += x; v.camera.position.x += x; };
			// Comme la page : une vue que le nouveau canevas laisse trop loin revient au cadrage choisi
			const resize = v => { if(v.scene.boundZoom(1)) v.scene.frameChosen(THREE); };

			emit({
				chosen: again({ zoom: 2.5 }, 4000, v => { v.scene.zone = 1; v.scene.frameChosen(THREE); }),
				edited: again(small, 400, v => { v.scene.zone = 0; [true, false].forEach(active => { v.scene.decor.active = active; v.scene.setPosing(THREE); }); }),
				resized: again(small, 4000, v => { v.scene.zone = 0; Object.assign(v.camera, { left: -100, right: 100 }); v.scene.framings = [{ width: 80, height: 80 }]; resize(v); pan(v, 20); }),
				panned: again(small, 400, v => { pan(v, 10); resize(v); v.play(clock, clock += 4000); }),
			});
		');

		// Une parcelle de 20 m se cadre à 200 / 20 x .92, et la vue recule du double au plus
		$this->assertEquals([9.2, 4.6], $result['chosen'], 'une parcelle choisie paysage éteint recule comme au premier allumage');
		$this->assertEquals([1.84, 1.022], $result['edited'], 'de même quand la pose du décor, ouverte puis fermée pendant le retour au plancher, ramène la vue à la parcelle');
		$this->assertEquals([2.3, 1.15], $result['resized'], 'et quand un canevas agrandi la recadre');
		$this->assertEquals([1.84, 1.022], $result['panned'], 'et quand le canevas change de taille au milieu du retour');

	}

	/**
	 * Une fois que le paysage s'est vu, la vue que l'utilisateur choisit est la sienne, paysage allumé ou éteint.
	 */
	public function testAViewMovedSinceTheLandscapeWasSeenStaysThere(): void {

		$result = $this->view('
			'.self::SWITCHES.'
			const moves = {
				closer: v => { v.camera.zoom = 3.2; },
				farther: v => { v.camera.zoom *= .9; },
				panned: v => { v.controls.target.x += 10; v.camera.position.x += 10; },
				turned: v => { v.camera.position.x += 60; v.camera.lookAt(v.controls.target); },
			};
			const again = v => { dark(v); light(v); };
			// La vue du geste est celle des trois allumages qui suivent, dont `next` joue le premier
			const kept = (v, act, next) => {
				act(v);
				const chosen = [round(v.camera.zoom), v.pose()].join();
				return [next, again, again].every(play => { play(v); return [round(v.camera.zoom), v.pose()].join() === chosen; });
			};
			const each = play => Object.fromEntries(Object.entries(moves).map(([name, act]) => [name, play(act)]));
			const seen = (options = { zoom: 2.5, sign: sign(223, 233) }) => { const v = made(options); light(v); return v; };

			// Pendant que la vue revient à la parcelle : le retour finit, le reste est à l\'utilisateur
			const returning = act => {
				const v = seen({ zoom: 3, small: true });
				dark(v, 400);
				act(v);
				v.play(clock, clock += 4000);
				return [v.camera.zoom, v.controls.target.x].map(round);
			};

			// Plus loin que le plancher du paysage éteint, qui la ramène à la parcelle à chaque fois
			const beyond = seen({ zoom: 3, small: true });
			beyond.camera.zoom = 1.2;
			const zooms = [1, 2].flatMap(() => { dark(beyond); const off = round(beyond.camera.zoom); light(beyond); return [off, round(beyond.camera.zoom)]; });

			emit({
				zooms,
				lit: each(act => kept(seen(), act, again)),
				unlit: each(act => { const v = seen(); dark(v); return kept(v, act, light); }),
				// Rallumé, avant qu\'il se voie
				pending: each(act => { const v = seen(); dark(v); v.scene.setLandscaped(true); return kept(v, act, v => { v.scene.landscape = { mounted: true }; v.play(clock, clock += 4000); }); }),
				returning: [returning(moves.panned), returning(moves.closer)],
			});
		');

		$stays = ['closer' => TRUE, 'farther' => TRUE, 'panned' => TRUE, 'turned' => TRUE];

		$this->assertEquals($stays, $result['lit'], 'une vue déplacée paysage allumé la garde quand il s\'éteint et se rallume');
		$this->assertEquals($stays, $result['unlit'], 'une vue déplacée paysage éteint aussi');
		$this->assertEquals($stays, $result['pending'], 'et une vue déplacée pendant qu\'il se remonte');
		$this->assertEquals([1.84, 1.022, 1.84, 1.022], $result['zooms'], 'une vue plus loin que le plancher retrouvé revient à la parcelle choisie, d\'où le paysage rallumé recule');
		$this->assertEquals([[1.84, 10], [3.2, 0]], $result['returning'], 'une vue déplacée ou rapprochée pendant ce retour garde le geste');

	}

	/**
	 * Le canevas change de taille : au téléphone, la carte des calques qu'on referme après son interrupteur suffit. Le recadrage que
	 * reçoit une vue restée trop loin annulerait le recul, et ferait sauter le retour.
	 */
	public function testAResizedCanvasKeepsTheView(): void {

		$result = $this->view('
			// Le demi-champ du canevas en largeur : la structure tient au zoom 0.92 pour 100, 1.38 pour 150 et 1.84 pour 200
			const narrow = (v, half) => { v.camera.left = -half; v.camera.right = half; return v.scene.boundZoom(1); };
			const scene = (zoom, landscaped) => {
				const v = open({ zoom });
				Object.assign(v.scene, { decor: { active: false }, landscaped, framings: [{ width: 200, height: 10 }], framingLandscape: { width: 400, height: 10 } });
				v.controls.maxZoom = 10;
				return v;
			};
			const state = v => [round(v.controls.minZoom), round(v.camera.zoom)];

			const off = scene(1, false), before = narrow(off, 100), wide = state(off);
			const far = scene(.5, false), reframed = narrow(far, 200);

			const on = scene(.5, true), kept = [narrow(on, 100), narrow(on, 200)], floor = state(on);

			const back = scene(.6, true);
			narrow(back, 200);
			back.scene.setLandscaped(false);
			back.play(0, 400);
			const middle = back.camera.zoom, asked = narrow(back, 150), jump = Math.abs(back.camera.zoom / middle - 1);
			const last = back.play(500, 4500);

			emit({ before, wide, reframed, kept, floor, asked, jump, last, returned: state(back), least: round(back.scene.zoomFloor(1, false)) });
		');

		$this->assertEquals([FALSE, TRUE], [$result['before'], $result['reframed']], 'paysage éteint, seule une vue restée plus loin que le plancher se recadre');
		$this->assertEquals([FALSE, FALSE], $result['kept'], 'paysage allumé, aucune');
		$this->assertEquals($result['floor'][0], $result['floor'][1], 'elle suit le plancher');
		$this->assertEquals(FALSE, $result['asked'], 'pendant le retour, pas de recadrage');
		$this->assertEquals(0, $result['jump'], 'la vue ne saute pas');
		$this->assertTrue($result['last'] < 0.05, 'elle continue image par image');
		$this->assertEquals([$result['least'], 1.84], $result['returned'], 'jusqu\'au cadrage de la parcelle, au plancher du nouveau canevas');

	}

	/**
	 * La page s'ouvre paysage allumé : le plancher s'élargit pendant le survol, qui garde le sien.
	 */
	public function testAFloorWidenedDuringTheOpeningFlightDoesNotChangeIt(): void {

		$result = $this->view('
			const path = widen => {
				const v = open({ zoom: 2, minZoom: 1.6, oblique: true });
				v.ambience.startIntro(v.camera, v.controls);
				if(widen) v.controls.minZoom = 1;
				return [0, 300, 900, 2000, 4000].map(time => { v.ambience.fly(time, v.camera, v.controls); return [round(v.camera.zoom), v.pose()]; });
			};
			emit({ kept: path(false), widened: path(true) });
		');

		$this->assertEquals(1.6, $result['kept'][0][0] ?? NULL, 'le survol part du plancher');
		$this->assertEquals($result['kept'], $result['widened'], 'le survol est le même, image par image');

	}

	/**
	 * « Toute la ferme », paysage allumé, reculait jusqu'à montrer la terre entière de chaque lieu : les parcelles n'y faisaient que quelques
	 * pixels. Elle se serre sur elles, dans la place que laissent les boutons et la frise. Le nom et les bâtiments posés la font glisser, et
	 * jamais reculer.
	 */
	public function testTheWholeFarmFitsBetweenTheButtonsAndTheTimeline(): void {

		$result = $this->view('
			const building = (x, height = 5) => ({ kit: "hangar", def: { family: "building" }, p: { x, n: 0 }, angle: 0, width: 20, depth: 20, height });
			// Le cadrage que la liste demande : le zoom, le milieu du canevas vers l\'est et vers le nord, et l\'écart de l\'ombre du soleil à ce milieu
			const framed = ({ lands = 1, buildings = [], trees = [], landscaped = true, zone = null, outline = null, floor = null, ...options }) => {
				const v = open({ zoom: 3, ...options }), { scene, controls, camera } = v;
				scene.geometry.land = settled(lands);
				if(outline !== null) {
					Object.defineProperty(scene, "parcels", { value: outline });
				}
				Object.assign(scene, { landscaped, zone, framings: [{ width: 100, height: 100 }], framingLandscape: { width: 980, height: 520 } });
				scene.decor.elements = [...buildings, ...trees.map(([x, n]) => ({ kit: "arbre", def: { family: "tree" }, p: { x, n } }))];
				controls.maxZoom = 10;
				controls.minZoom = floor ?? scene.zoomFloor(scene.usable(), false);
				scene.frameChosen(THREE);
				return [round(camera.zoom), Math.round(controls.target.x * 10) / 10 + 0, Math.round(-controls.target.z * 10) / 10 + 0, round(scene.sun.target.position.distanceTo(controls.target))];
			};
			const floored = lands => {
				const { scene, controls } = open({ row: 40 });
				Object.assign(scene, { landscaped: true, framings: [{ width: 100, height: 100 }], framingLandscape: { width: 980, height: 520 } });
				scene.geometry.land = settled(lands);
				controls.maxZoom = 10;
				return round(scene.zoomFloor(1, false));
			};
			const sign = [-60, -20, 40, 50], wide = [100, 700], tight = [300, 500], lozenge = [[0, 50], [50, 0], [0, -50], [-50, 0]].map(([x, n]) => ({ x, n }));
			// Une parcelle de 200 m sur 20, qui laisse de la place au-dessus d\'elle
			const strip = { row: 40, gap: [400, 400], outline: [[-100, -10], [100, -10], [100, 10], [-100, 10]].map(([x, n]) => ({ x, n })) };
			// La même, telle que la vue de biais la montre à plat, et une tour au milieu
			const tower = { oblique: true, outline: [[-50, -50], [50, 50]].map(([x, n]) => ({ x, n })), buildings: [building(0, 50)] };

			emit({
				off: framed({ landscaped: false, row: 40, sign, buildings: [building(200)] }), zone: framed({ zone: 1, row: 40, sign, lands: 2 }),
				bare: framed({}), slid: framed({ row: 20 }), back: framed({ row: 40 }), between: framed({ row: 40, gap: wide }), frieze: framed({ row: 40, usable: .6 }),
				sign: framed({ ...strip, sign }), hidden: framed({ ...strip, sign, hidden: true }), published: framed({ ...strip, sign, published: true }), moved: framed({ ...strip, sign, moved: [-60, -20, 150, 160] }), amid: framed({ ...strip, gap: [160, 800], sign }), distant: framed({ ...strip, sign: [-60, -20, 150, 160] }), sideways: framed({ row: 40, gap: tight, sign: [40, 80, 50, 56] }),
				building: framed({ buildings: [building(120)] }), both: framed({ buildings: [building(120), building(122)] }), away: framed({ buildings: [building(200)] }), nearest: [[-125, 115], [115, -125]].map(places => framed({ buildings: places.map(x => building(x)) })), low: framed({ ...tower, buildings: [building(0, 5)] }), tower: framed(tower), raised: framed({ ...tower, altitude: 100 }), edge: framed({ row: 40, gap: [300, 402], outline: lozenge }), tall: framed({ row: 40, gap: [300, 402], outline: lozenge.map(({ x, n }) => ({ x, n: (x === 0) ? n : 41 })) }),
				lands: framed({ lands: 2 }), planted: framed({ lands: 2, trees: [[0, 100]], floor: .1 }), under: framed({ lands: 2, row: 40 }), floor: framed({ lands: 2, floor: .8, row: 40, usable: .6 }), stopped: framed({ row: 40, floor: 1.75 }), pinned: framed({ row: 40, gap: tight, floor: 3 }),
				aside: framed({ row: 80, gap: [130, 530] }), middle: framed({ row: 80, gap: [60, 460] }), even: framed({ row: 80, gap: [100.4, 500.4] }), least: framed({ row: 80, gap: [60, 460], floor: 1.55 }), held: framed({ row: 80, gap: [60, 460], floor: 1.65 }), floors: [1, 2].map(floored)
			});
		');

		// Vue de dessus, 400 m sur 200 au zoom 1 pour 800 pixels sur 400. La parcelle de 100 m s'y cadre à 200 / 100 x .92
		$this->assertEquals([1.84, 0, 0, 0], array_map(fn($value) => $value + 0, $result['off'] ?? []), 'paysage éteint, le cadrage d\'avant');
		$this->assertEquals([9.2, 500, 0, 0], $result['zone'] ?? NULL, 'une parcelle choisie aussi, paysage allumé');
		$this->assertEquals([1.84, 0, 0, 0], $result['bare'] ?? NULL, 'paysage allumé, une ferme d\'un seul lieu garde sa taille');
		$this->assertEquals([1.84, 0, 1.1, 0], $result['slid'] ?? NULL, 'elle descend sous les boutons sans rapetisser quand la place y suffit : 50 - 90 / 1.84');
		// Une vue qui recule garde sa marge, 4 % de la place de chaque côté
		$this->assertEquals([1.656, 0, 6, 0], $result['back'] ?? NULL, 'et recule quand elle n\'y suffit pas : 180 x .92 / 100');
		$this->assertEquals([1.84, 0, 0, 0], $result['between'] ?? NULL, 'entre deux boutons assez écartés, rien ne bouge');
		$this->assertEquals([.92, 0, -32.6, 0], $result['frieze'] ?? NULL, 'entre les boutons et la frise, 100 m x .92');
		// La parcelle en longueur, à 400 / 200 x .92, laisse 43,5 m au-dessus du milieu, sous la rangée
		$this->assertEquals([1.84, 0, 6.5, 0], $result['sign'] ?? NULL, 'le nom la fait glisser sous les boutons, sans la faire reculer : 50 - 80 / 1.84');
		$this->assertEquals($result['sign'] ?? NULL, $result['published'] ?? NULL, 'celui que porte la page publique compte comme un bouton');
		$this->assertEquals($result['sign'] ?? NULL, $result['moved'] ?? FALSE, 'que le paysage l\'ait déplacée n\'y change rien : elle compte à sa place sur le plan');
		$this->assertEquals([1.84, 0, 0, 0], $result['hidden'] ?? NULL, 'une enseigne effacée ne la bouge pas');
		$this->assertEquals([1.84, 0, 0, 0], $result['amid'] ?? NULL, 'ni un nom qui se voit déjà entre les boutons');
		$this->assertEquals([1.84, 0, 0, 0], $result['distant'] ?? NULL, 'ni un nom trop loin pour tenir avec la parcelle : la vue ne recule pas pour lui');
		$this->assertEquals($result['back'] ?? NULL, $result['sideways'] ?? FALSE, 'elle ne va pas de côté pour le passer entre deux boutons');
		$this->assertEquals([1.84, 21.3, 0, 0], $result['building'] ?? NULL, 'elle glisse vers un bâtiment posé à côté des planches : 130 - 200 / 1.84');
		$this->assertEquals([1.84, 23.3, 0, 0], $result['both'] ?? NULL, 'et vers un second qui y tient avec le premier : 132 - 200 / 1.84');
		$this->assertEquals([1.84, 0, 0, 0], $result['away'] ?? NULL, 'mais pas vers celui qui n\'y tient pas avec la parcelle');
		$this->assertEquals([[1.84, 16.3, 0, 0], [1.84, 16.3, 0, 0]], $result['nearest'] ?? NULL, 'de deux qui n\'y tiennent pas ensemble, le plus proche, quel que soit l\'ordre où ils sont posés : 125 - 200 / 1.84');
		// De biais, 50 m de haut en font 40,8 à l'image, et 8,2 le coin du fond, quand la vue, dont le milieu tient deux mètres de cultures, en montre
		// 39,3 : 9,8 m, soit 12 vers l'ouest et 12 vers le nord
		$this->assertEquals([2.602, -.3, .3, 0], $result['low'] ?? NULL, 'un bâtiment bas s\'y voit déjà entier');
		$this->assertEquals([2.602, -12.3, 12.3, 0], $result['tower'] ?? NULL, 'un haut la fait glisser jusqu\'à son sommet');
		$this->assertEquals($result['tower'] ?? NULL, $result['raised'] ?? NULL, 'sur un sol en altitude aussi');
		$this->assertEquals([1.84, .6, 0, 0], $result['edge'] ?? NULL, 'un coin qui frôlerait un bouton s\'en écarte quand la vue a de la place : 1.04 / 1.84');
		$this->assertEquals([1.84, .6, 0, 0], $result['tall'] ?? NULL, 'même quand elle n\'en a plus en hauteur : 41 x 1.84 sous une rangée qui descend à 80');
		// Deux parcelles de 100 et 20 m, de 560 m d'un bout à l'autre, dans une terre de 980 m sur 520
		$this->assertEquals([.657, 230, 0, 0], $result['lands'] ?? NULL, 'plusieurs lieux : leurs parcelles remplissent la vue, et la terre autour d\'elles en déborde, 400 x .92 / 560');
		$this->assertEquals($result['lands'] ?? NULL, $result['planted'] ?? NULL, 'un arbre planté au bord d\'un lieu ne la fait pas reculer');
		$this->assertEquals($result['lands'] ?? NULL, $result['under'] ?? NULL, 'ni les boutons, quand elles passent dessous');
		$this->assertEquals([.8, 230, -50, 0], $result['floor'] ?? NULL, 'une vue que le plancher du zoom arrête garde ce qu\'elle ne tient pas au milieu de sa part visible : 40 / .8');
		$this->assertEquals([1.75, 0, 4.3, 0], $result['stopped'] ?? NULL, 'elle prend la marge qui lui reste quand il l\'arrête avant, sans rien laisser sous un bouton : 50 - 80 / 1.75');
		$this->assertEquals([3, 0, 0, 0], $result['pinned'] ?? NULL, 'et aucune quand rien ne tient');
		// Entre deux boutons décalés vers la gauche, elle garde 1.84 en s'écartant du milieu ; au milieu, sous la rangée, 160 x .92 / 100
		$this->assertEquals([1.84, 19, 0, 0], $result['aside'] ?? NULL, 'écartée de 9 % de la largeur du plan, elle est assez plus serrée : 35 / 1.84');
		$this->assertEquals([1.472, 0, 13.6, 0], $result['middle'] ?? NULL, 'de 17 %, elle ne l\'est pas et revient au milieu : 20 / 1.472');
		$this->assertEquals([1.472, 0, 13.6, 0], $result['even'] ?? NULL, 'comme de 12,5 %, où les deux se valent à un millième près');
		$this->assertEquals([1.55, 0, 11.3, 0], $result['least'] ?? NULL, 'au plancher du zoom s\'il l\'arrête avant, avec la marge qui lui reste');
		$this->assertEquals([1.84, 38, 0, 0], $result['held'] ?? NULL, 'mais pas quand elle passerait alors sous les boutons, au-delà de 160 / 100 : 70 / 1.84');
		$this->assertEquals([.354, .318], $result['floors'] ?? NULL, 'le plancher ne laisse la place des boutons qu\'à une structure en plusieurs lieux');

	}

	/**
	 * « Toute la ferme » reste entière quand le paysage change sous elle : allumé, il laissait les ilots coupés, et éteint, il envoyait la ferme
	 * hors de l'écran au moindre geste fait entre les deux.
	 */
	public function testTheWholeFarmStaysWholeWhenTheLandscapeChanges(): void {

		$result = $this->view('
			'.self::SWITCHES.'
			// Deux parcelles d\'un même lieu, dont les planches de la première font toute la structure, et « Toute la ferme » choisie dans la liste, paysage éteint ou `lit`
			const farm = ({ lit = false, plan = 100, ...options } = {}) => {
				const v = open({ zoom: 3, zone: null, row: 40, ...options }), { scene, controls } = v;
				scene.geometry.land = settled(1);
				Object.defineProperty(scene, "parcels", { configurable: true, get() { return [...this.geometry.zones.values()].flat(); } });
				Object.assign(scene, { landscaped: lit, landscape: lit ? { mounted: true } : null, player: null, speed: { items: [{ classList: { contains: () => true }, dataset: { sceneSpeedItem: 1 } }], choose() {} }, framings: [{ width: plan, height: plan }], framingReach: { width: 600, height: 600 }, framingLandscape: { width: 980, height: 520 } });
				controls.maxZoom = 10;
				controls.minZoom = scene.zoomFloor(scene.usable(), false);
				scene.frameChosen(THREE);
				return v;
			};
			// Le zoom, le milieu du canevas vers l\'est et vers le nord, et le plancher
			const state = ({ camera, controls }) => [round(camera.zoom), Math.round(controls.target.x * 10) / 10 + 0, Math.round(-controls.target.z * 10) / 10 + 0, round(controls.minZoom)];
			const after = (options, ...acts) => { const v = farm(options); return acts.map(act => { act(v); return state(v); }); };
			const pan = (v, metres = 20) => { v.controls.target.x += metres; v.camera.position.x += metres; };
			// Allumé, le paysage n\'est pas encore à l\'écran
			const wait = v => { v.scene.setLandscaped(true); v.play(clock, clock += 1000); };

			// Entre « Toute la ferme » et l\'extinction, ce que l\'utilisateur fait à la vue. Le canevas a 400 pixels de haut
			const zoomed = times => v => { v.camera.zoom *= times; v.camera.updateProjectionMatrix(); };
			const gestures = {
				none: () => {},
				slid: v => pan(v, 6 * 200 / 400 / v.camera.zoom),
				away: v => pan(v, 400),
				notch: v => { zoomed(1.1)(v); pan(v, 30); },
				enlarged: v => { v.scene.usable = () => 1; v.scene.boundZoom(1); },
				hurried: v => { dark(v, 400); wait(v); },
			};
			const turnedOff = Object.fromEntries(Object.entries(gestures).map(([name, gesture]) => {
				const v = farm({ lit: true, usable: (name === "enlarged") ? .7 : 1 }), before = state(v);
				gesture(v);
				const moved = (state(v).join() !== before.join());
				dark(v);
				return [name, [moved, state(v)]];
			}));

			// La scène se remonte : elle relit ses données, ou le relief change et `rise` déplace à l\'image ce que la vue tient. `then` joue la
			// suite, l\'interrupteur par défaut
			const again = (v, act = () => {}, then = next => (next.scene.landscaped ? dark : light)(next), rise = 0) => {
				act(v);
				v.scene.decor.suspend = () => null;
				const next = farm({ lit: v.scene.landscaped, row: 40 });
				Object.assign(next.scene, { resumed: v.scene.suspend(), show: () => {} });
				next.scene.container.qs = () => null;
				const raised = points => points.map(({ x, n }) => ({ x, n: n + rise }));
				next.scene.everything = raised(next.scene.everything);
				next.scene.geometry.zones = new Map([...zones].map(([id, zone]) => [id, raised(zone)]));
				next.scene.decor.resume = () => {};
				// Le paysage se monte après elle
				const { landscape } = next.scene;
				next.scene.landscape = null;
				next.scene.resume(THREE, null, next.scene.geometry);
				next.scene.landscape = landscape;
				then(next);
				return state(next);
			};
			const stay = () => {};

			// Le canevas devient carré au milieu du vol : la carte des calques se ferme
			const carded = (v, turn) => {
				turn(v, 400);
				const middle = v.camera.zoom;
				Object.assign(v.camera, { left: -100, right: 100 });
				v.scene.framings = [{ width: 125, height: 125 }];
				const asked = v.scene.boundZoom(1), jump = Math.max(Math.abs(v.camera.zoom / middle - 1), v.play(clock, clock += 4000));
				return { asked, smooth: jump < .05, lit: v.scene.landscaped, state: state(v) };
			};
			// En un seul lieu, où ce que la vue doit tenir rapetisse de 100 à 80 m quand l\'enseigne n\'y compte plus : elle se rapproche en s\'allumant
			const closer = farm();
			closer.scene.geometry.land = settled(1);
			closer.scene.framingLandscape = { width: 180, height: 180 };
			Object.defineProperty(closer.scene, "parcels", { value: closer.scene.everything.map(({ x, n }) => ({ x: x * .8, n: n * .8 - 5 })) });

			// Vue tournée d\'un quart de tour, une structure tout en longueur s\'y cadre de plus près que dans l\'orientation d\'ouverture
			const aslant = farm();
			aslant.camera.up.set(1, 0, 0);
			aslant.camera.lookAt(aslant.controls.target);
			aslant.scene.everything = aslant.scene.everything.map(({ x, n }) => ({ x: x * .4, n: n * 1.6 }));
			aslant.scene.framings = [{ width: 40, height: 160 }];
			aslant.controls.minZoom = aslant.scene.zoomFloor(1, false);
			aslant.scene.frameChosen(THREE);
			const across = [state(aslant)];
			light(aslant);
			across.push(state(aslant));
			aslant.scene.frameChosen(THREE);
			across.push(state(aslant));

			// Ce qui sépare les planches du milieu de la vue, à l\'image, tout au long du retour
			const path = farm({ lit: true }), aways = [];
			path.scene.landscape = null;
			path.scene.setLandscaped(false);
			for(let i = 0; i < 32; i++) {
				aways.push(Math.hypot(path.controls.target.x, path.controls.target.z) * path.camera.zoom);
				path.play(clock, clock += 100);
			}

			emit({
				closed: after({}, () => {}, light, dark, light, dark),
				chosen: after({ lit: true }, () => {}, dark, light, dark),
				reduced: after({ reduced: true }, light, dark, light), slow: [...after({}, v => light(v, 50)), ...after({ lit: true }, v => dark(v, 50))],
				turnedOff, across, clamped: after({ plan: 80 }, () => {}, light), notched: after({}, v => { v.camera.zoom = 1.95; }, light), passing: after({ lit: true, plan: 200 }, v => dark(v, 1000), wait, dark), path: aways.every((away, i) => i === 0 || away <= aways[i - 1] + 1e-6) && aways[0] > 70 && aways.at(-1) < 1e-6,
				cut: after({}, v => { light(v, 500); listeners.get("pointerdown")(); }, dark, light).slice(1),
				turned: after({ lit: true }, v => dark(v, 400), v => light(v, 9000), dark).slice(1),
				unseen: after({}, wait, v => pan(v), zoomed(1 + 1e-9), dark, light),
				bare: [false, true].flatMap(reduced => after({ lit: true, plan: 200, reduced }, dark)), landed: after({ lit: true, plan: 200 }, v => { dark(v, 400); v.scene.zone = 0; v.scene.frameChosen(THREE); }),
				carded: carded(farm({ lit: true }), dark), closer: carded(closer, light),
				again: [again(farm()), again(farm({ lit: true }))], midway: [again(farm({ lit: true }), v => dark(v, 500), stay, 10), again(farm(), v => light(v, 500), stay), again(farm(), v => { v.scene.zone = 0; v.scene.frameChosen(THREE); light(v, 500); }, stay), again(farm(), v => { pan(v); wait(v); dark(v, 500); }, stay, 10), again(farm({ lit: true }), v => { v.scene.zone = 0; v.scene.frameChosen(THREE); v.camera.zoom = 1; dark(v, 500); }, stay, 10)],
				raised: [...[{}, { lit: true }].map(options => again(farm(options), stay, stay, 10)), again(farm(), v => pan(v), stay, 10), again(farm(), v => { v.camera.zoom = 1.95; }, stay, 10), again(farm(), v => { pan(v); v.camera.zoom = 3; }, stay, 10), again(farm(), v => { v.scene.zone = 0; v.scene.frameChosen(THREE); }, stay, 10), again(farm({ lit: true }), v => { v.camera.zoom = 1; }, stay, 10)],
				followed: [next => next.play(clock, clock += 4000), next => next.scene.frameChosen(THREE), next => { pan(next); next.play(clock, clock += 4000); }].map(then => again(farm({ lit: true }), stay, next => {
					// Le paysage se monte, et l\'enseigne passe loin au nord
					next.scene.sign = open({ sign: sign(380, 400) }).scene.sign;
					then(next);
				})),
				slid: after({}, v => pan(v), light, v => pan(v), dark, light),
				near: after({ lit: true }, v => { pan(v); v.camera.zoom = 1.9; }, dark, light), hand: after({}, v => { v.camera.zoom = 3; }, light, dark),
				plot: again(farm(), v => { v.scene.zone = 0; v.scene.frameChosen(THREE); })
			});
		');

		// Vue de dessus, 400 m sur 200 au zoom 1. Éteint, 100 m de planches s'y cadrent à 200 / 100 x .92. Allumé, les deux parcelles, de 560 m d'un
		// bout à l'autre, à 400 / 560 x .92, et l'utilisateur recule jusqu'à leur terre, 980 m sur 520 à 200 / 520 x .92
		$off = [1.84, 0, 0, 1.84];
		$on = [.657, 230, 0, .354];

		$this->assertEquals([$off, $on, $off, $on, $off], $result['closed'] ?? NULL, 'allumé, elle montre les deux parcelles, éteint, les planches, à chaque fois');
		$this->assertEquals([$on, $off, $on, $off], $result['chosen'] ?? NULL, 'choisie paysage allumé aussi');
		$this->assertEquals([$on, $off, $on], $result['reduced'] ?? NULL, 'd\'un coup avec moins d\'animations demandées');
		$this->assertTrue(($result['slow'][0][0] ?? 0) > 1.7 and ($result['slow'][1][0] ?? 9) < .8, 'sans sauter : après 50 ms, '.json_encode($result['slow'] ?? NULL));

		$gestures = $result['turnedOff'] ?? [];

		$this->assertEquals([FALSE, $off], $gestures['none'] ?? NULL, 'éteinte sans y avoir touché');
		$this->assertEquals([TRUE, $off], $gestures['slid'] ?? NULL, 'glissée de 6 pixels, elle revient entière');
		$this->assertEquals([TRUE, $off], $gestures['away'] ?? NULL, 'glissée loin des planches aussi');
		$this->assertEquals([TRUE, $off], $gestures['notch'] ?? NULL, 'rapprochée d\'un cran de molette aussi');
		$this->assertEquals([TRUE, $off], $gestures['enlarged'] ?? NULL, 'le canevas agrandi aussi');
		$this->assertEquals([TRUE, $off], $gestures['hurried'] ?? NULL, 'éteinte, rallumée, puis éteinte avant que le paysage se voie aussi');
		$this->assertEquals([1.84, 0, 0, .92], $result['passing'][2] ?? NULL, 'même quand le retour avait passé le plancher');
		$this->assertTrue($result['path'] ?? FALSE, 'et les planches ne s\'éloignent pas du milieu de l\'image en chemin');

		$this->assertEquals([[2.3, 0, 0, 2.3], $on], $result['clamped'] ?? NULL, 'tenue de plus près par le plancher du zoom, elle va aussi aux deux parcelles');
		$this->assertEquals([[1.95, 0, 0, 1.84], $on], $result['notched'] ?? NULL, 'resserrée d\'un cran, elle montre encore toutes les planches, et y va de même : 200 / 100 au plus');
		$this->assertEquals(2.3, $result['across'][0][0] ?? NULL, 'tournée, elle se cadre de plus près : 400 x .92 / 160');
		$this->assertEquals($result['across'][2] ?? NULL, $result['across'][1] ?? NULL, 'et l\'allumage la mène là où la liste la mènerait');

		$this->assertEquals([$off, $on], $result['cut'] ?? NULL, 'éteinte au milieu du recul, elle revient');
		$this->assertEquals([$on, $off], $result['turned'] ?? NULL, 'rallumée au milieu du retour, elle le finit et repart');
		$this->assertEquals([[1.84, 0, 0, .354], [1.84, 20, 0, .354], [1.84, 20, 0, .354], $off, $on], $result['unseen'] ?? NULL, 'elle attend de le voir ; éteinte avant, au plancher à un arrondi près, elle revient aux planches');
		$this->assertEquals([[1.84, 0, 0, .92], [1.84, 0, 0, .92]], $result['bare'] ?? NULL, 'une parcelle sans planche, plus large qu\'elles, garde son plancher du zoom, animations ou non');
		$this->assertEquals([[1.84, 0, 0, .92]], $result['landed'] ?? NULL, 'même choisie au milieu du retour');
		// Un canevas carré : 125 m y tiennent à 200 / 125 x .92 en plancher, les 100 m de planches à 1.84, et 80 m à 2.3
		$this->assertEquals(['asked' => FALSE, 'smooth' => TRUE, 'lit' => FALSE, 'state' => [1.84, 0, 0, 1.472]], $result['carded'] ?? NULL, 'la carte des calques refermée au milieu du retour, elle continue sans sauter');
		$this->assertEquals(['asked' => FALSE, 'smooth' => TRUE, 'lit' => TRUE, 'state' => [2.07, 0, -.2, 1.022]], $result['closer'] ?? NULL, 'au milieu d\'un allumage qui la rapproche aussi, et le paysage garde son plancher');
		$this->assertEquals([$on, $off], $result['again'] ?? NULL, 'la scène remontée la retrouve');
		$this->assertEquals([[1.84, 0, 10, 1.84], $on, [1.022, 0, 0, .354], [1.84, 0, 10, 1.84], [1.84, 0, 10, 1.84]], $result['midway'] ?? NULL, 'remontée au milieu d\'un vol, elle est là où il allait, ce que la liste nomme cadré sur le sol neuf');
		$raised = [1.84, 0, 10, 1.84];
		$this->assertEquals([$raised, [.657, 230, 10, .354]], array_slice($result['raised'] ?? [], 0, 2), 'le relief change sous elle : paysage éteint ou allumé, elle se cadre sur le sol neuf');
		$this->assertEquals([[1.84, 20, 10, 1.84], [1.95, 0, 10, 1.84], [3, 20, 10, 1.84], [1.84, 0, 10, 1.84], [1, 230, 10, .354]], array_slice($result['raised'] ?? [], 2), 'glissée, resserrée d\'un cran, plus proche, sur une parcelle, ou resserrée paysage allumé, elle garde le point qu\'elle regardait, à sa place dans la parcelle');
		[$followed, $listed, $moved] = $result['followed'] ?? [NULL, NULL, NULL];
		$this->assertEquals([$on, $on], [$followed, $listed], 'le paysage remonté, la vue de toute la structure ne court pas après l\'enseigne, dans la liste non plus');
		$this->assertEquals([.657, 250, 0], array_slice($moved ?? [], 0, 3), 'glissée entre-temps, elle le reste');
		$this->assertEquals([[1.84, 20, 0, 1.84], $on, [.657, 250, 0, .354], $off, $on], $result['slid'] ?? NULL, 'glissée paysage éteint ou allumé, elle va de l\'une à l\'autre');

		$this->assertEquals([[1.9, 250, 0, .354], [1.9, 250, 0, 1.84], [1.9, 250, 0, .354]], $result['near'] ?? NULL, 'plus proche que le plancher sans paysage, elle ne bouge ni éteinte ni rallumée');
		$this->assertEquals([[3, 0, 0, 1.84], [1.5, 0, 0, .354], $off], $result['hand'] ?? NULL, 'serrée à la main sur une parcelle, elle recule autour d\'elle, puis revient à ce que la liste nomme');
		$this->assertEquals([1.022, 0], array_slice($result['plot'] ?? [], 0, 2), 'une parcelle choisie, cadrée comme elle, recule jusqu\'à 40 m autour : 200 / 180 x .92');

	}

	/**
	 * L'enseigne cherche sa place dans la vue d'ouverture : jugée sur une autre, elle se poserait sous un bouton ou hors de l'écran.
	 */
	public function testTheOpeningViewOfTheWholeFarmSaysWhatItShows(): void {

		$result = $this->view('
			const opened = gap => {
				const { scene, controls, camera } = open({ zoom: 3, zone: null, row: 40, gap, sign: [-20, 20, 0, 10] });
				scene.geometry.land = settled(2);
				Object.assign(scene, { opensWhole: true, framings: [{ width: 100, height: 100 }], framingLandscape: { width: 980, height: 520 } });
				Object.assign(controls, { minZoom: 1.84, maxZoom: 10 });
				scene.openWhole(THREE, 1);
				const at = [round(camera.zoom), Math.round(controls.target.x), Math.round(-controls.target.z)];
				// La vue s\'en va, la réponse reste celle de l\'ouverture
				camera.position.x += 900; camera.zoom = 3; camera.updateMatrixWorld();
				const seen = (...points) => scene.sign.inView(points.map(([x, n]) => new THREE.Vector3(x, 0, -n)));
				return [scene.landscaped, at, seen([230, 0]), seen([230, 0], [900, 0]), seen([230, 115]), seen([240, 140]), seen([500, 140])];
			};
			emit({ row: opened([400, 400]), gap: opened([300, 500]) });
		');

		// 609 m sur 304 au zoom 0.657, dont la rangée de boutons couvre les 30 du haut, au nord de 122
		$this->assertEquals([TRUE, [.657, 230, 0], TRUE, FALSE, TRUE, FALSE, FALSE], $result['row'] ?? NULL, 'ni hors de l\'écran ni sous la rangée de boutons');
		$this->assertEquals([TRUE, [.657, 230, 0], TRUE, FALSE, TRUE, TRUE, FALSE], $result['gap'] ?? NULL, 'entre deux boutons, elle tient');

	}

	/**
	 * À la première visite, le paysage est allumé et le plan s'ouvre sur toute la ferme. Éteint, le plan s'ouvre sur le coin le plus vivant du
	 * jour, et le choix se retrouve à la visite suivante, pour cette personne et sur cette structure seulement.
	 */
	public function testThePlanOpensOnTheWholeFarmUnlessItsLandscapeIsOff(): void {

		$result = $this->run('
			const any = () => new Proxy(function() {}, { get: (target, key) => (key === Symbol.toPrimitive) ? () => 0 : (key === Symbol.iterator) ? function* () {} : (target[key] ??= any()), set: (target, key, value) => { target[key] = value; return true; }, apply: () => any(), construct: () => any() });
			const stored = new Map(), storage = { getItem: key => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value), removeItem: key => stored.delete(key) };
			const blocked = Object.fromEntries(Object.keys(storage).map(name => [name, () => { throw new Error("stockage bloqué"); }]));
			Object.assign(context, { localStorage: storage, SceneSpeed: any(), SceneScroll: any(), SceneSwap: any(), Lime: any() });

			// Ce que la page montre à l\'ouverture : la vue, la parcelle choisie, l\'interrupteur, et si le paysage se demande. `click()` est celui
			// de l\'interrupteur
			const visit = ({ structure = "7", user = "12", row = true } = {}) => {

				const lit = new Set(), seen = { asked: 0 };
				let click = null;
				const list = { value: "", querySelector: () => ({}), addEventListener: () => {} };
				const nodes = {
					"[data-scene-landscape]": row ? { dataset: { structure, user, url: "/paysage" }, addEventListener: (type, listener) => { click = listener; } } : null,
					"[data-scene-landscape] .field-switch": { classList: { toggle: (name, on) => on ? lit.add(name) : lit.delete(name) } }
				};
				const container = { dataset: {}, qs: (selector, act) => {
					if(selector in nodes === false) return (selector === "[data-scene-zone]") ? list : any();
					if(nodes[selector] !== null) act?.(nodes[selector]);
					return nodes[selector];
				}, qsa: () => [], addEventListener: () => {} };
				const scene = Object.assign(Object.create(MapScene.prototype), { container, public: true, zone: null, opensWhole: false, crops: { lively: () => ({ zone: 3, points: "coin" }) }, disposables: [], renderer: { domElement: any() }, decor: any(), detail: any(), openingFramed: true, landscaped: false, geometry: { relief: null, land: { islands: [{}] } }, landscape: null });
				for(const quiet of ["date", "show", "bindTimeline", "bindSeasons", "bindSpecies", "bindPhoto", "attribute"]) scene[quiet] = () => {};
				scene.mountLandscape = () => { seen.asked++; };
				scene.setLandscaped = shown => { scene.landscaped = shown; };

				const opening = scene.bind(any(), any(), scene.geometry, "ferme");
				scene.landscaped = scene.opensWhole;

				return { opened: [opening, scene.zone, list.value, [...lit].join(), seen.asked], click: () => { click(); return [[...lit].join(), seen.asked]; } };

			};
			const open = options => visit(options).opened;

			const first = visit(), result = { first: first.opened };
			result.off = first.click();
			result.again = open();
			result.others = [open({ user: "13" }), open({ structure: "8" }), open({ user: "" })];
			const back = visit();
			result.on = back.click();
			result.lit = open();
			visit({ user: "" }).click();
			result.visitor = [open({ user: "" }), open()];
			result.bare = open({ row: false });
			context.localStorage = blocked;
			const closed = visit();
			result.blocked = [closed.opened, closed.click(), closed.click()];
			emit(result);
		');

		$whole = ['ferme', NULL, '', 'field-switch-on', 1];
		$near = ['coin', 3, '3', 'field-switch-off', 0];

		$this->assertEquals($whole, $result['first'] ?? NULL, 'à la première visite, toute la ferme, aucune parcelle choisie, et le paysage se demande');
		$this->assertEquals(['field-switch-off', 1], $result['off'] ?? NULL, 'le clic l\'éteint');
		$this->assertEquals($near, $result['again'] ?? NULL, 'éteint, il le reste à la visite suivante, et le plan s\'ouvre sur le coin du jour');
		$this->assertEquals([$whole, $whole, $whole], $result['others'] ?? NULL, 'une autre personne, une autre structure et la page partagée gardent le leur');
		$this->assertEquals(['field-switch-on', 1], $result['on'] ?? NULL, 'un second clic le rallume');
		$this->assertEquals($whole, $result['lit'] ?? NULL, 'et la visite suivante le retrouve');
		$this->assertEquals([$near, $whole], $result['visitor'] ?? NULL, 'le visiteur de la page partagée l\'éteint pour lui seul');
		$this->assertEquals(['coin', 3, '3', '', 0], $result['bare'] ?? NULL, 'une structure sans paysage à montrer s\'ouvre sur le coin du jour, et ne demande rien');
		$this->assertEquals([$whole, ['field-switch-off', 1], ['field-switch-on', 2]], $result['blocked'] ?? NULL, 'un navigateur qui refuse le stockage l\'ouvre allumé, l\'éteint au clic et le rallume');

	}

	/**
	 * Le paysage allumé d'emblée se lit pendant le survol d'ouverture. Sans rien à montrer, il laissait un interrupteur allumé sur du vide et la vue
	 * reculée vers un pré nu.
	 */
	public function testALandscapeWithNothingToShowGoesOut(): void {

		$result = $this->view('
			'.self::SWITCHES.'
			const state = ({ scene, camera, controls }) => [scene.landscaped, round(camera.zoom), Math.round(controls.target.x), round(controls.minZoom)];
			// Deux parcelles d\'un même lieu, dont le paysage se demande à l\'ouverture, sur toute la ferme
			const opened = async answer => {
				MapSceneLandscape.load = answer;
				MapSceneLandscape.shown = () => true;
				const v = open({ zoom: 3, zone: null, row: 40 }), { scene, controls } = v, lit = new Set(["field-switch-on"]);
				scene.geometry.land = settled(1);
				Object.assign(scene, { scene: {}, landscaped: false, framings: [{ width: 100, height: 100 }], framingReach: { width: 600, height: 600 }, framingLandscape: { width: 980, height: 520 } });
				Object.assign(scene.container, { qs: () => ({ classList: { toggle: (name, on) => on ? lit.add(name) : lit.delete(name) } }) });
				scene.sign = { readable: () => false };
				Object.assign(controls, { minZoom: 1.84, maxZoom: 10 });
				scene.openWhole(THREE, 1);
				v.ambience.startIntro(v.camera, controls);
				scene.mountLandscape({});
				await new Promise(resolve => setTimeout(resolve));
				v.play(clock, clock += 1000);
				const flying = [v.ambience.intro !== null, ...lit], jump = Math.max(v.play(clock, clock += 1990), v.play(clock, clock += 8000));
				const seen = [state(v), ...lit];
				scene.frameChosen(THREE);
				// Posée d\'un coup, la vue grossirait de près de trois fois d\'une image à l\'autre
				return { flying, smooth: jump < .2, seen, list: state(v) };
			};
			emit({ empty: await opened(() => Promise.resolve(null)), failed: await opened(() => Promise.reject(new Error("réseau"))) });
		');

		foreach(['empty' => 'une lecture vide', 'failed' => 'une lecture en échec'] as $case => $label) {
			$this->assertEquals([TRUE, 'field-switch-on'], $result[$case]['flying'] ?? NULL, $label.' laisse le survol d\'ouverture se finir');
			$this->assertEquals([[FALSE, 1.84, 0, 1.84], 'field-switch-off'], $result[$case]['seen'] ?? NULL, $label.' éteint l\'interrupteur, et la vue revient aux planches');
			$this->assertEquals($result[$case]['list'] ?? FALSE, $result[$case]['seen'][0] ?? NULL, $label.' : c\'est la vue que la liste donne');
			$this->assertTrue($result[$case]['smooth'] ?? FALSE, $label.' : elle y va sans sauter');
		}

	}

	/**
	 * La pose du décor ou la photo s'ouvrent parfois avant que le paysage qui vient de s'allumer ne soit monté : la vue partait sous l'élément
	 * que l'utilisateur plaçait, ou sous le cadrage de sa photo.
	 */
	public function testTheViewDoesNotLeaveUnderAPoseOrAPhoto(): void {

		$result = $this->view('
			'.self::SWITCHES.'
			const state = ({ camera, controls }) => [round(camera.zoom), Math.round(controls.target.x * 10) / 10, Math.round(-controls.target.z * 10) / 10];
			const held = (start, stop, act = () => {}) => {
				const v = open({ zoom: 3, zone: null, row: 40 }), { scene, controls } = v;
				scene.geometry.land = settled(2);
				Object.assign(scene, { landscaped: false, photo: false, framings: [{ width: 100, height: 100 }], framingReach: { width: 600, height: 600 }, framingLandscape: { width: 980, height: 520 } });
				scene.sign = { readable: () => false };
				Object.assign(controls, { minZoom: 1.84, maxZoom: 10 });
				scene.frameChosen(THREE);
				scene.setLandscaped(true);
				const before = state(v);
				start(scene);
				scene.landscape = { mounted: true };
				v.play(clock, clock += 4000);
				const during = state(v);
				act(v);
				const left = state(v);
				stop(scene);
				v.play(clock, clock += 4000);
				const after = state(v);
				scene.frameChosen(THREE);
				return { before, during, left, after, list: state(v) };
			};
			const pose = [scene => { scene.decor.active = true; }, scene => { scene.decor.active = false; }], photo = [scene => { scene.photo = true; }, scene => { scene.photo = false; }];
			const pan = v => { v.controls.target.x += 40; v.camera.position.x += 40; };
			emit({ free: held(() => {}, () => {}), pose: held(...pose), photo: held(...photo), moved: held(...photo, pan) });
		');

		$free = $result['free'] ?? ['before' => NULL, 'during' => NULL];

		$this->assertTrue($free['before'] !== $free['during'], 'le scénario mène la vue ailleurs quand le paysage se montre : '.json_encode($free));

		foreach(['pose' => 'la pose du décor', 'photo' => 'la photo'] as $case => $label) {
			$this->assertEquals($result[$case]['before'] ?? NULL, $result[$case]['during'] ?? FALSE, $label.' ouverte, la vue ne bouge pas');
			$this->assertEquals($result[$case]['list'] ?? NULL, $result[$case]['after'] ?? FALSE, $label.' fermée, elle va où le paysage la mène');
		}

		$this->assertEquals($result['moved']['left'] ?? NULL, $result['moved']['after'] ?? FALSE, 'sauf si l\'utilisateur l\'a déplacée entre-temps');

	}

	// Dans un scénario de `view()`, l'interrupteur du paysage : `made()` ouvre la vue d'une grande structure, dont le plancher du zoom est loin,
	// ou d'une `small`, au plancher 1.84 paysage éteint et 1.022 allumé. `light()` et `dark()` l'allument et l'éteignent comme le clic, puis
	// jouent `time` millisecondes
	const string SWITCHES = '
		let clock = 0;
		const sign = (low, high) => [-20, 20, low, high];
		const made = ({ small = false, ...options }) => {
			const v = open(options), [plan, landscape] = small ? [100, 180] : [400, 480];
			Object.assign(v.scene, { landscaped: false, framings: [{ width: plan, height: plan }], framingReach: { width: 600, height: 600 }, framingLandscape: { width: landscape, height: landscape } });
			v.controls.maxZoom = 10;
			v.controls.minZoom = v.scene.zoomFloor(1, false);
			return v;
		};
		const light = (v, time = 4000) => { v.scene.setLandscaped(true); v.scene.landscape = { mounted: true }; v.play(clock, clock += time); };
		const dark = (v, time = 4000) => { v.scene.landscape = null; v.scene.setLandscaped(false); v.play(clock, clock += time); };
	';

	/**
	 * Une vue de dessus, ou `oblique` comme celle de la scène, sur deux parcelles carrées de 100 et 20 m de côté, centrée sur celle que
	 * `on` nomme. `play()` joue la vue comme la boucle des images, soixante fois par seconde, et rend le plus grand changement d'échelle
	 * entre deux images.
	 */
	private function view(string $scenario): array {

		return $this->three('
			const { MapSceneAmbience } = vm.runInContext("({ MapSceneAmbience })", context);
			const listeners = new Map(), round = value => Math.round(value * 1000) / 1000;

			const plots = [{ x: 0, n: 0, half: 50 }, { x: 500, n: 0, half: 10 }];
			const zones = new Map(plots.map(({ x, n, half }, id) => [id, [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([i, j]) => ({ x: x + i * half, n: n + j * half }))]));

			// La terre d\'une structure en un lieu, ou en deux, un par parcelle
			const settled = lands => ({ islands: plots.slice(0, lands).map((plot, id) => ({ hull: zones.get(id), zones: [] })), moved: ({ hull }) => hull });

			// `sign` est l\'emprise de l\'enseigne sur le plan, `usable` la part que la frise laisse, `row` le bas des boutons en pixels
			// et `gap` ce qu\'ils laissent entre eux, `aside` et `east` ce dont la vue regarde au nord et à l\'est de la parcelle,
			// `moved` la place que le paysage donne à l\'enseigne, `published` pour la page publique, qui a son nom à la place du choix de
			// la parcelle, `hidden` pour une enseigne effacée, et
			// `altitude` celle du sol. `zone` est la parcelle choisie dans la liste, null pour toute la structure, que
			// l\'enseigne, dont les quatre coins ferment `everything`, ne déborde pas
			const open = ({ zoom, on = 0, minZoom = .5, reduced = false, oblique = false, sign = null, moved = sign, usable = 1, row = 0, gap = [0, 0], aside = 0, east = 0, published = false, hidden = false, altitude = 0, zone = on }) => {

				listeners.clear();
				Object.assign(context.window, { addEventListener: (type, listener) => listeners.set(type, listener), removeEventListener: type => listeners.delete(type), matchMedia: () => ({ matches: reduced }) });

				const controls = { target: new THREE.Vector3(plots[on].x + east, 0, -plots[on].n - aside), minZoom, update: () => {} };
				const camera = new THREE.OrthographicCamera(-200, 200, 100, -100, 1, 5000);
				if(oblique === false) camera.up.set(0, 0, -1);
				camera.position.copy(controls.target).add(oblique ? new THREE.Vector3(300, 300, 300) : new THREE.Vector3(0, 500, 0));
				camera.zoom = zoom;
				camera.lookAt(controls.target);

				const ambience = new MapSceneAmbience(THREE, {}, { center: null });
				const scene = Object.assign(Object.create(MapScene.prototype), { ambience, camera, controls, landscape: null, landscapeView: null, wholeView: null, landscapeSeen: false, zone, everything: [...zones.get(0), ...zones.get(0)], sun: new THREE.DirectionalLight(), crops: { THREE }, decor: { active: false, elements: [] }, geometry: { beds: [], zones, height: () => altitude, land: settled(1) }, usable: () => usable });
				// Le tracé des parcelles, que la vue de toute la structure serre paysage allumé : une par lieu de `land`
				Object.defineProperty(scene, "parcels", { configurable: true, get() { return [...this.geometry.zones.values()].slice(0, this.geometry.land.islands.length).flat(); } });
				const element = (left, right, bottom) => ({ clientWidth: right - left, clientHeight: bottom, getBoundingClientRect: () => ({ left, right, top: 0, bottom }) });
				const bars = (row > 0) ? [[published ? ".map-scene-public-name" : ".map-scene-zone", element(0, gap[0], row)], [".map-scene-screen", element(gap[1], 800, row)]] : [];
				scene.container = { qsa: selector => bars.filter(([name]) => selector.includes(name)).map(([, bar]) => bar) };
				scene.renderer = { domElement: element(0, 800, 400), shadowMap: {} };
				const corners = place => [[0, 2], [1, 3]].map(([x, n]) => new THREE.Vector3(place[x], 0, -place[n]));
				scene.sign = sign && { readable: () => hidden === false, home: "plan", points: at => corners((at === "plan") ? sign : moved) };
				const pose = () => [...camera.position.toArray(), ...camera.quaternion.toArray(), ...controls.target.toArray()].map(round).join();
				const play = (start, end) => {
					let jump = 0;
					for(let time = start; time <= end; time += 1000 / 60) {
						const last = camera.zoom;
						ambience.fly(time, camera, controls);
						scene.followLandscape();
						if(time > start) jump = Math.max(jump, Math.abs(camera.zoom / last - 1));
					}
					return jump;
				};

				return { ambience, scene, camera, controls, pose, play };

			};

			'.$scenario.'
		');

	}

	/**
	 * Un scénario de `run()` avec three tel que le navigateur le charge.
	 */
	private function three(string $scenario): array {

		return $this->run('
			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const load = file => import("file://" + directory + "/base/scene/static/" + file);
				const THREE = await load("lib/three-0.170.0.module.min.js");

				// Ce qui monte un modèle cuit, et la cuisson des bêtes
				const figure = async () => {
					const [addons, { sceneBuildModel }, { sceneCreateGeometry }, { sceneCreateFigure }] = await Promise.all(["lib/three-0.170.0.BufferGeometryUtils.js", "js/model.js", "js/geometry.js", "js/figure.js"].map(load));
					return sceneCreateFigure(THREE, addons, sceneCreateGeometry(THREE, addons), sceneBuildModel);
				};
				const bytes = path => { const { buffer, byteOffset, byteLength } = readFileSync(directory + "/production/map/static/model/" + path); return buffer.slice(byteOffset, byteOffset + byteLength); };
				// Ce que `water()` pose, l\'eau et sa berge en premier
				const poured = L => {
					const meshes = [];
					Object.assign(L.s.decor, { THREE, material: { gradientMap: null }, bridgeCuts: () => ({ ramps: 2.4 }), raise: () => new THREE.BufferGeometry(), addons: { mergeGeometries: ([piece]) => piece } });
					run(Object.assign(L, { T: THREE, disposables: [], group: { add: mesh => meshes.push(mesh) }, inside: () => true }).water());
					return meshes;
				};
				// Les sommets d\'un maillage de l\'eau : leur place au sol, leur hauteur, ce qu\'ils ont d\'opaque et leur courant, une demi-largeur
				// négative disant la berge
				const wet = ({ geometry: { attributes: { position, color, flow } } }) => Array.from({ length: position.count }, (_, i) => ({ x: position.getX(i), n: -position.getZ(i), y: position.getY(i), full: color.getW(i), along: flow.getX(i), bank: flow.getZ(i) < 0 }));
				const baked = () => ({ index: JSON.parse(new TextDecoder().decode(bytes("models.json"))), buffer: bytes("models.bin") });
				// Ce que `models()` lit du décor, un cube de feuilles pour chaque modèle du catalogue
				const catalogue = () => {
					const { crownFoot, sway } = MapSceneDecor.prototype, cube = new THREE.BoxGeometry(1, 1, 1).toNonIndexed(), vertices = value => new THREE.Float32BufferAttribute(Array.from({ length: 36 }, () => value).flat(), value.length);
					return { material: { gradientMap: null }, base: () => cube.clone().setAttribute("season", vertices([1, 1])).setAttribute("color", vertices([.2, .6, .1])), mark: g => g, crownFoot, sway };
				};
				// La scène que le bétail lit : une prairie de 80 m de côté par parcelle, et une vue qui la tient entière
				const pasture = async (L, props) => {
					L.g.height = () => 0;
					const camera = new THREE.OrthographicCamera(-100, 100, 100, -100, 1, 1000);
					camera.position.set(0, 500, 0); camera.lookAt(0, 0, 0); camera.updateMatrixWorld(true);
					const square = [[-40, -40], [40, -40], [40, 40], [-40, 40]].map(([x, n]) => ({ x, n }));
					Object.assign(L, {
						T: THREE, group: new THREE.Group(), gathered: null, herd: null, disposables: [], kinds: [], rivers: [], time: { value: 0 }, uniforms: { pTime: { value: 0 } }, seed: 7, px: 1, mounted: true, shownDay: 160,
						receded: () => null, recede: material => material, renew: () => {}, cull: () => {},
						leaves: Array.from({ length: 12 }, (_, seed) => ({ ground: "prairie", seed, points: square, cells: 6400, x: 0, n: 0 })),
						s: {
							decor: { ...catalogue(), clock: { waterTime: { value: 0 } }, figure: await figure() }, wind: { value: 0 }, ambience: { lean() {} },
							sun: { position: new THREE.Vector3(1, 2, 1), target: new THREE.Object3D() }, camera, renderer: { domElement: { clientWidth: 900, clientHeight: 900 } }, still: false, photo: false, record: { active: false }, shown: 160
						}
					}, props);
					return L;
				};
				// Le décor vide et sur sol plat où l\'utilisateur trace, sa feuille de pose muette
				const posing = async () => {
					const flat = { beds: [], plots: new Map(), zones: new Map(), land: new (vm.runInContext("ScenePlanLand", context))([]), project: ([x, n]) => ({ x, n }), relief: null, height: () => 0 };
					const made = new MapSceneDecor({ socle: { THREE, addons: await load("lib/three-0.170.0.BufferGeometryUtils.js"), figure: null, baked: { index: { models: {} } }, building: null }, plan: { center: [0, 0], terrain: {}, zones: [], buildings: [], decor: [], layers: [] }, geometry: flat, parent: new THREE.Group(), gradientMap: null, diameterLabel: null, changed: () => {}, walked: () => {} });
					for(const quiet of ["tell", "hush", "refresh", "showTracing", "select"]) made[quiet] = () => {};
					return Object.assign(made, { sheet: { dataset: { length: "" } }, tiles: [], fine: { visible: false }, pick: p => p, startRefusal: () => null, contacts: () => ({ islands: new Set([1]), bed: false, element: false }) });
				};

				'.$scenario.'
			})();
		');

	}

	/**
	 * Un scénario de `three()` avec un paysage semé en entier : `grow()` le monte sous l'enseigne `ring`, avec les éléments que l'utilisateur a
	 * posés et d'autres objets de l'IGN, et rend ses pieds. `compare()` compte ceux qui changent à plus de `room` mètres de ce qui sépare deux
	 * paysages.
	 */
	private function sown(string $scenario): array {

		return $this->three('
			const { G, MapSceneMeadow } = vm.runInContext("({ G: ScenePlanGeometry, MapSceneMeadow })", context), { nearest } = MapSceneLandscape;
			const square = (x, n, half) => [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([i, j]) => ({ x: x + i * half, n: n + j * half }));
			const away = (ring, p) => G.inside(p, ring) ? 0 : nearest([[...ring, ring[0]]], p).L;
			const brook = Array.from({ length: 27 }, (_, i) => ({ x: -260 + 20 * i, n: -205 + 6 * Math.sin(i * 1.1) }));
			// Autour d\'une structure de 80 m de côté, ce que l\'IGN fait planter
			const objects = [
				...["bois", "mixte", "bocage", "verger", "lande", "vigne", "prairie"].map((kind, i) => ({ kind, points: square(150 * Math.cos(i * .9), 150 * Math.sin(i * .9), 42) })),
				{ kind: "haie", points: [{ x: -200, n: -110 }, { x: 60, n: -95 }, { x: 210, n: -60 }] }, { kind: "ruisseau", size: 2.5, points: brook },
				...Array.from({ length: 12 }, (_, i) => ({ kind: "arbre", points: [{ x: -120 + i * 24, n: 78 + 9 * (i % 3) }] })), { kind: "eau", points: square(60, 215, 18), shut: [] }
			].map((o, i) => ({ size: 0, island: 0, cuts: [], seed: 7919 * (i + 3), ...o }));

			const { CAPS } = MapSceneLandscape;
			const grow = async (ring, { raise = 0, elements = [], caps = CAPS, others = [], only = objects, former = null, ground = land(1) } = {}) => {
				MapSceneLandscape.CAPS = caps;
				const order = [];
				const L = await pasture(Object.assign(new MapSceneLandscape({ crops: { THREE }, geometry: null }, { structure: 7 }, {}), ground), { objects: [...only, ...others], former });
				Object.assign(L.g, { beds: [], plots: new Map(), zones: new Map([[1, square(0, 0, 40)]]) });
				L.s.decor = Object.assign(decor(L.g, elements), L.s.decor, { elements });
				// L\'enseigne n\'est à cette place que dans le paysage
				L.s.sign = ring && { footprint: [], *lodge() { this.scenic = { footprint: ring, raise }; order.push("enseigne"); } };
				L.s.boards = { *lodge() { order.push("pancartes"); } };
				L.field = painted(L);
				run(L.masks()); run(L.raster()); run(L.models());
				const { hamlet } = L, { sow } = hamlet;
				hamlet.sow = function*() { yield* sow.call(hamlet); order.push("bâtiments"); };
				const slices = [...L.sow()].length;
				run(L.seedMatrices());
				return { L, slices, order, feet: new Map(L.kinds.filter(({ family }) => family === "tree" || family === "shrub" || family === "near").flatMap(k => k.items.map(o => [[k.name, o.x.toFixed(2), o.n.toFixed(2)].join(" "), [o.s, o.h, o.t, o.c].map(v => v.toFixed(3)).join(" ")]))) };
			};
			// Ce qui change d\'un paysage à l\'autre à plus de `room` mètres de ce qui les sépare
			const place = key => { const [, x, n] = key.split(" ").map(Number); return { x, n }; };
			const compare = (a, b, rings, room) => {
				const alone = [[a, b], [b, a]].flatMap(([from, to]) => [...from.feet.keys()].filter(key => to.feet.has(key) === false));
				return { moved: alone.filter(key => Math.min(...rings.map(ring => away(ring, place(key)))) > room).length, hidden: alone.length, changed: [...a.feet].filter(([key, look]) => (b.feet.get(key) ?? look) !== look).length };
			};

			'.$scenario.'
		');

	}

	/**
	 * Un scénario de `sown()` sur un bois et un bocage que la vue tient en entier : `seen()` rend, un jour donné, les pieds dont les branches se
	 * dessinent et ceux dont le houppier se dessine, `crowns` le retard que la carte graphique lit pour chaque houppier doublé d'un arbre nu.
	 */
	private function sheds(string $scenario): array {

		return $this->sown('
			const { L } = await grow(null, { only: [{ kind: "bois", size: 0, island: 0, cuts: [], seed: 7919, points: square(0, 0, 90) }, { kind: "bocage", size: 0, island: 0, cuts: [], seed: 41, points: square(-70, 70, 28) }] }), { cull } = MapSceneLandscape.prototype, { camera } = L.s;
			// Ni palette du sol ni village, et la vue la plus large
			Object.assign(L, { still: 0, leaves: [], hamlet: null, texPal: {}, texPalData: {}, ways: { meadow: new THREE.Color(), wet: new THREE.Color(), litter: new THREE.Color() } });
			const step = px => { step.px = px; camera.zoom = px * 200 / L.s.renderer.domElement.clientHeight; camera.updateProjectionMatrix(); };
			step(.4);
			const key = (x, z) => [x, -z].map(Math.fround).join(" "), feet = k => Array.from({ length: k.mesh.count }, (_, c) => key(...[12, 14].map(i => k.mesh.instanceMatrix.array[c * 16 + i])));
			const seen = date => { L.season(date); L.view = ""; cull.call(L); return { date, bare: new Set(L.kinds.filter(({ bare }) => bare).flatMap(feet)), leafy: new Set(L.kinds.filter(({ leafy }) => leafy).flatMap(feet)) }; };
			// La vue poussée de côté jusqu\'à couper le bois, puis le jour qui passe sans qu\'elle bouge : pour chaque houppier gardé, le retard de son
			// pied et celui que la carte graphique a reçu depuis
			const slice = (date, next) => {
				const shed = L.kinds.filter(({ geometry }) => geometry.sheds), count = () => { camera.updateMatrixWorld(); seen(date); return shed.reduce((sum, { mesh }) => sum + mesh.count, 0); };
				const whole = shed.flatMap(k => (step.px >= k.min && step.px < k.max) ? k.items : []).length;
				for(let shown = count(); camera.position.x < 5000 && (shown > whole * .7 || shown < whole * .05); shown = count()) camera.position.x += 5;
				const sent = shed.map(({ geometry }) => geometry.attributes.pLate?.version);
				seen(next);
				const drawn = shed.flatMap((k, i) => { const { pLate } = k.geometry.attributes, lates = new Map(k.items.map(({ x, n, late }) => [key(x, -n), late])); return feet(k).map((foot, c) => ({ own: lates.get(foot), card: (pLate?.version > sent[i]) ? pLate.array[c * 4] : null })); });
				camera.position.x = 0; camera.updateMatrixWorld();
				return { drawn, whole };
			};
			const days = (from, count) => Array.from({ length: count }, (_, i) => seen(new Date(Date.parse(from) + i * 864e5).toISOString().slice(0, 10)));
			// Le décor, réduit à ses saisons
			const shed = () => { const D = Object.assign(decor(L.g), { THREE, calendar: MapSceneDecor.calendar(), material: new THREE.MeshToonMaterial(), depthMaterial: new THREE.MeshDepthMaterial(), changed() {} }); D.seasonize(); return D; };
			seen("2026-07-15");
			const crowns = new Map(L.kinds.filter(({ nude, mesh }) => nude && mesh.count > 0).flatMap(k => feet(k).map((foot, c) => [foot, k.geometry.attributes.pLate?.array[c * 4] ?? 0])));

			'.$scenario.'
		');

	}

	/**
	 * Un scénario de `three()` avec un village : `village()` pose les bâtiments qu'on lui donne, loin de la structure, sur un sol plat, et rend
	 * la sorte `corps`, dont chaque pied dit par `of` de quel bâtiment il est.
	 */
	private function hamlet(string $scenario): array {

		return $this->three('
			const { MapSceneHamlet, G } = vm.runInContext("({ MapSceneHamlet, G: ScenePlanGeometry })", context);
			const points = (...list) => list.map(([x, n]) => ({ x, n }));
			const rectangle = (x, n, length, width, turn) => {
				const a = turn * Math.PI / 180, u = { x: Math.cos(a), n: Math.sin(a) };
				return points(...[[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([p, q]) => [x + u.x * p * length / 2 - u.n * q * width / 2, n + u.n * p * length / 2 + u.x * q * width / 2]));
			};
			const maison = (points, size = 4.5) => ({ kind: "maison", size, island: 0, points });
			const within = (ring, p) => ring.reduce((odd, a, i) => { const b = ring[(i + 1) % ring.length]; return ((a.n > p.n) !== (b.n > p.n) && p.x < (b.x - a.x) * (p.n - a.n) / (b.n - a.n) + a.x) ? !odd : odd; }, false);

			// Safari n\'a les aides d\'itérateur que depuis sa version 18.4
			vm.runInContext("for(const name of [\"map\", \"filter\", \"find\", \"some\", \"every\", \"flatMap\", \"reduce\", \"toArray\", \"forEach\", \"take\", \"drop\"]) delete Object.getPrototypeOf(Object.getPrototypeOf([].values()))[name]", context);

			const village = (objects, { ground = () => 0, sun = new THREE.Vector3(1, 2, 1), seed = 7, lane = () => 500, sign = null, cut = null, soil = { userData: {}, onBeforeCompile: () => {}, customProgramCacheKey: () => "sol" } } = {}) => {
				const L = land(1);
				let state = seed * 7919 + 1;
				// Une maison écrite à la main n\'a pas de place à l\'IGN, dont partirait son tirage
				const placed = objects.map((o, i) => ({ seed: seed * 7919 + i, ...o }));
				Object.assign(L, {
					T: THREE, objects: placed, kinds: [], disposables: [], group: new THREE.Group(), foot: null, outside: () => 500, decor: () => 500, lane, fringe: () => 1, spread: run, break: cut,
					leaves: [], texMap: {}, texPal: {}, texPalData: {}, time: { value: 0 }, ways: new Proxy({}, { get: (ways, name) => ways[name] ??= new THREE.Color() }),
					random: () => { state = (state * 16807) % 2147483647; return state / 2147483647; },
					s: { sign, shown: "2026-06-21", materials: { ground: soil }, decor: { elements: [], material: { gradientMap: null }, seasonUniforms: { decorPath: { value: null } }, clock: {} }, meadow: { bar() {} }, ambience: { sun: () => sun.clone() }, season: { at: () => ({ offset: 0 }) } }
				});
				Object.assign(L.g, { height: ground, relief: null });
				const hamlet = L.hamlet = new MapSceneHamlet(L);
				hamlet.models((name, geometry, options) => { const kind = { name, geometry, items: [], min: 0, max: 1e9, tri: 1, ...options }; L.kinds.push(kind); return kind; }, new THREE.MeshBasicMaterial());
				const raise = hamlet.raise;
				hamlet.raise = function(house) { const from = this.corps.items.length; raise.call(this, house); this.corps.items.slice(from).forEach(o => { o.of = objects.findIndex(object => object.points === house.points); }); };
				run(hamlet.sow());
				return { L, hamlet, corps: hamlet.corps };
			};

			// Les quatre coins et la hauteur des murs d\'un corps, lus sur la matrice que la scène lui donne
			const matrix = (corps, i) => { const o = corps.items[i]; return new THREE.Matrix4().compose(new THREE.Vector3(o.x, o.y, -o.n), new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 1, 0), o.t), new THREE.Vector3(o.s, o.s * o.h, o.sx ?? o.s)); };
			const corners = (corps, i) => [[-.5, -.5], [.5, -.5], [.5, .5], [-.5, .5]].map(([x, z]) => new THREE.Vector3(x, 0, z).applyMatrix4(matrix(corps, i))).map(v => ({ x: v.x, n: -v.z }));
			const height = (corps, i) => new THREE.Vector3().setFromMatrixScale(matrix(corps, i)).y;

			'.$scenario.'
		');

	}

	/**
	 * Un scénario de `hamlet()` sur les quatre tuiles autour d'un coin, qui est le centre du plan. `cut()` y coupe des contours, donnés en
	 * dixièmes de mètre depuis ce coin, `read()` rend les objets que le paysage en tire et `fields()` les parcelles qu'il en peint.
	 */
	private function tiled(string $scenario): array {

		return $this->hamlet('
			// Chaque contour se coupe comme `LandscapeLib::clipPolygon()` le coupe, au dixième de mètre
			const X = 10000, Y = 49960000, scale = 10000;
			const clip = (ring, axis, at, sense) => ring.flatMap((a, i) => {
				const b = ring[(i + 1) % ring.length], [p, q] = [a, b].map(v => (v[axis] - at) * sense), cross = () => { const k = p / (p - q), c = [a[0] + (b[0] - a[0]) * k, a[1] + (b[1] - a[1]) * k]; c[axis] = at; return c.map(Math.round); };
				return [...(p >= 0 ? [a] : []), ...((p > 0 && q < 0) || (p < 0 && q > 0) ? [cross()] : [])];
			});
			// `tiled` à faux rend les contours entiers dans la première tuile, ce que l\'IGN rendrait sans les couper
			const cut = (list, tiled = true) => [[0, 4995], [1, 4995], [0, 4996], [1, 4996]].map(([x, y]) => ({ x, y, features: list.flatMap(({ ring, kind = "maison", size = 60, building }) => {
				const global = ring.map(([a, b]) => [X + a, Y + b]), part = tiled ? clip(clip(clip(clip(global, 0, x * scale, 1), 0, (x + 1) * scale, -1), 1, y * scale, 1), 1, (y + 1) * scale, -1) : (x + y === 4995 ? global : []);
				return part.length < 3 ? [] : [[kind, size, part.flatMap(([a, b]) => [a - x * scale, b - y * scale]), building]];
			}) }));
			const landscape = tiles => { const L = land(1); Object.assign(L, { plan: { center: [1 / 78, 4996 / 111] }, source: { divisions: { lng: 78, lat: 111 }, scale, tiles }, region: () => 0, random: () => L.dice() }); L.toss(7); run(L.read()); return L; };
			const read = tiles => landscape(tiles).objects;
			// La première parcelle est la prairie tirée là où aucune couche ne répond
			const fields = tiles => { const L = landscape(tiles); run(L.raster()); return { L, leaves: L.leaves.slice(1).filter(l => l.cells > 0) }; };
			const box = (x, y, width, height) => [[x, y], [x + width, y], [x + width, y + height], [x, y + height]];
			// Un rectangle de `length` sur `width` tourné de `turn` degrés autour de son milieu
			const slanted = (x, y, length, width, turn) => { const a = turn * Math.PI / 180; return [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([i, j]) => [i * length / 2, j * width / 2]).map(([u, v]) => [Math.round(x + u * Math.cos(a) - v * Math.sin(a)), Math.round(y + u * Math.sin(a) + v * Math.cos(a))]); };

			'.$scenario.'
		');

	}

	/**
	 * Un scénario de `hamlet()` sur `shown`, douze maisons en ligne dont les ombres se tracent par le vrai découpage. La file des rappels se
	 * déroule à la main, et l'horloge avance de plus d'une tranche à chaque lecture : un rappel, une maison.
	 */
	private function drawing(string $scenario): array {

		return $this->hamlet('
			const queue = [];
			let clock = 0;
			context.setTimeout = next => { queue.push(next); };
			context.performance = { now: () => clock += 25 };
			const tick = () => queue.shift()();
			const drain = () => { let calls = 0; for(; queue.length > 0; calls++) tick(); return calls; };

			const houses = Array.from({ length: 12 }, (_, i) => maison(rectangle(i * 30 - 180, 0, 10, 10, 0), 6)), shown = village(houses);
			Object.assign(shown.L, { spread: MapSceneLandscape.prototype.spread, removed: false });
			const turn = ({ L }, ...sun) => { L.s.ambience.sun = () => new THREE.Vector3(...sun); L.season("2026-10-01"); };
			const same = (a, b) => Buffer.compare(a, b) === 0;

			'.$scenario.'
		');

	}

	/**
	 * Un scénario de `run()` sur un lit de l'IGN et des cours d'eau tracés. `judge()` rend l'eau que `masks()` pose, et ce qui la rend fausse :
	 * le lit perdu loin du tracé posé en dernier, celui qui le double, les boucles, les épingles, les bouts que rien ne relie à un bout du lit,
	 * et le sens de l'eau.
	 */
	private function bed(string $scenario): array {

		return $this->run('
			const { nearest, MEET } = MapSceneLandscape, metres = line => MapSceneDecor.cut(line, 1), touch = (line, p) => nearest([line], p).L < MEET;
			// Le lit d\'avant l\'essai se pose une fois
			const known = new Map(), once = (key, lay) => known.get(key) ?? known.set(key, lay()).get(key);
			const judge = (rivers, elements, before = [], height = () => 0) => {
				const laid = elements => { const L = land(1); L.g.height = height; return masked(() => 500, elements, rivers.map(points => stream(...points)), L); }, bare = once(JSON.stringify([rivers, before, String(height)]), () => laid(before)), L = laid(elements), traces = elements.map(e => e.trace), last = traces.at(-1);
				const waters = [...L.rivers.map(river => metres(river.line)), ...traces.map(metres)], was = [...bare.rivers.map(river => river.line), ...before.map(e => e.trace)];
				// Où deux eaux se touchent, chaque endroit une fois : elles restent côte à côte sur vingt mètres là où elles se croisent de biais. Une boucle est un lien de plus que ce qu\'il en faut pour les relier toutes
				const spots = [];
				for(const [k, water] of waters.entries()) for(const p of water) for(const other of waters.slice(k + 1)) if(touch(other, p) && spots.every(q => Math.hypot(p.x - q.x, p.n - q.n) > ((touch(water, q) && touch(other, q)) ? 25 : 12))) spots.push(p);
				const links = spots.flatMap((p, k) => waters.flatMap((water, w) => touch(water, p) ? [["w" + w, "s" + k]] : [])), root = new Map(), find = a => (root.get(a) ?? a) === a ? a : find(root.get(a));
				let loops = 0;
				for(const [a, b] of links) { if(find(a) === find(b)) loops++; else root.set(find(a), find(b)); }
				const mouths = rivers.flatMap(points => [points[0], points.at(-1)]).map(([x, n]) => ({ x, n })), whole = new Set(waters.flatMap((water, w) => mouths.some(p => touch(water, p)) ? [find("w" + w)] : []));
				return {
					rivers: L.rivers.map(river => tips(river).sort((a, b) => a[0] - b[0])).sort((a, b) => a[0][0] - b[0][0]), loops, stray: L.rivers.filter((_, w) => whole.has(find("w" + w)) === false).length,
					lost: was.flatMap(metres).filter(p => nearest([last], p).L > MapSceneLandscape.DOUBLE + 1 && waters.every(water => touch(water, p) === false)).length,
					gained: L.rivers.flatMap(river => metres(river.line)).filter(p => [...was, ...traces].every(line => touch(line, p) === false)).length,
					// Le lit resté à moins de douze mètres du dernier tracé, au droit de lui et non de ses bouts : deux eaux y courent l\'une à côté de l\'autre
					twice: L.rivers.flatMap(river => metres(river.line)).filter(p => { const { q, L } = nearest([last], p); return L < 12 && [last[0], last.at(-1)].every(end => Math.hypot(q.x - end.x, q.n - end.n) > 1); }).length,
					hairpins: L.rivers.filter(({ line }) => { const run = MapSceneDecor.cut(line, 2); return run.some((p, i) => run.slice(i + 8).some(q => Math.hypot(p.x - q.x, p.n - q.n) < 8)); }).length,
					// Le coude le plus fermé, en degrés, d\'un lit à moins de douze mètres du second bout du dernier tracé, à compter du sens du tracé
					elbow: Math.max(0, ...L.rivers.filter(({ line }) => [line[0], line.at(-1)].some(p => Math.hypot(p.x - last.at(-1).x, p.n - last.at(-1).n) < .01)).flatMap(({ line }) => {
						const run = [last.at(-2), ...((Math.hypot(line[0].x - last.at(-1).x, line[0].n - last.at(-1).n) < .01) ? line : [...line].reverse())], ways = run.slice(1).map((p, i) => Math.atan2(p.n - run[i].n, p.x - run[i].x));
						return ways.slice(1).map((way, i) => (Math.hypot(run[i + 1].x - last.at(-1).x, run[i + 1].n - last.at(-1).n) < 12) ? Math.abs(Math.atan2(Math.sin(way - ways[i]), Math.cos(way - ways[i]))) * 180 / Math.PI : 0);
					})),
					// Le sens de chaque lit, puis celui qu\'ils donnent au tracé, 1 vers l\'est
					ways: L.rivers.map(river => L.current(river) * Math.sign(river.line.at(-1).x - river.line[0].x)).filter(way => way !== 0), flow: traces.map(trace => (L.onto(trace) ?? 0) * Math.sign(trace.at(-1).x - trace[0].x)).filter(way => way !== 0),
				};
			};

			'.$scenario.'
		');

	}

	// L'eau d'un essai de `bed()` se tient, et coule partout vers l'est, 1, ou vers l'ouest, -1. `lost` est ce que le raccord ou le bras retiré
	// prend au lit au-delà de DOUBLE mètres du tracé, `loops` les boucles que le tracé fait avec un lit dont il est un bras
	private function assertSound(array $result, int $way, string $case, int $lost = 0, int $loops = 0): void {

		$this->assertEquals([$loops, 0, 0], [$result['loops'], $result['hairpins'], $result['stray']], 'ni boucle, ni épingle, ni bout de lit isolé ('.$case.')');
		$this->assertTrue($result['lost'] <= $lost, 'le lit ne s\'efface pas plus loin du tracé : '.$result['lost'].' m pour '.$lost.' au plus ('.$case.')');
		$this->assertEquals([$way], array_values(array_unique([...$result['ways'], ...$result['flow']])), 'l\'eau garde son sens d\'un bout à l\'autre ('.$case.')');

	}

	/**
	 * Un scénario de `run()` sur une rivière qui traverse des parcelles cultivées, d'ouest en est ou l'inverse. `judge()` rend le lit que
	 * `masks()` pose : ses morceaux, ses boucles, sa place au droit du milieu, la part des planches qui changent de rive, ce qui le sépare
	 * d'une planche ou d'un abri, puis des parcelles, et de combien il s'écarte du lit de l'IGN aux points que `among` retient.
	 */
	private function led(string $scenario): array {

		return $this->run('
			const G = vm.runInContext("ScenePlanGeometry", context), { nearest } = MapSceneLandscape, at = ([x, n]) => ({ x, n });
			const judge = ({ zones, beds, shelters = [], river, elements = [], kind = "riviere" }, among = () => true) => {
				const L = land(1), box = ([x, n, length, width]) => [[x, n], [x + length, n], [x + length, n + width], [x, n + width]].map(at);
				// Des cases de deux mètres, comme celles d\'une structure
				Object.assign(L, { H: 300, step: 2, field: painted(L), objects: [{ ...stream(...river), kind }], elements });
				Object.assign(L.g, {
					corners: G.prototype.corners, zones: new Map(zones.map((zone, k) => [k + 1, zone.map(at)])), plots: new Map(shelters.map((shelter, k) => [k + 1, { plot: { mode: "greenhouse" }, points: box(shelter) }])),
					beds: beds.map(([x, n, length, width]) => ({ origin: { x, n }, u: { x: 1, n: 0 }, w: { x: 0, n: 1 }, length, width, zone: 1 })),
				});
				L.s = { sign: null, decor: decor(L.g) };
				Object.defineProperty(L, "elements", { get: () => elements, set: () => {} });
				run(L.masks());

				const real = river.map(at), laid = L.rivers.flatMap(({ bed }) => bed), points = MapSceneDecor.cut(laid, 1), metres = MapSceneDecor.along(laid, 1), wide = L.rivers[0].wide, closed = rings => rings.map(ring => [...ring, ring[0]]);
				const apart = rings => Math.min(...points.map(p => rings.some(ring => G.inside(p, ring)) ? -1 : nearest(closed(rings), p)?.L ?? 1e3)) - wide / 2;
				// Le côté d\'un point : combien de fois la ligne passe au nord de lui
				const north = (line, p) => line.slice(1).filter((b, i) => { const a = line[i]; return (a.x > p.x) !== (b.x > p.x) && a.n + (p.x - a.x) / (b.x - a.x) * (b.n - a.n) > p.n; }).length % 2;
				const middles = L.g.beds.map(bed => G.centroid(L.g.corners(bed))), kept = points.filter(among);
				return {
					runs: L.rivers.length, loops: metres.filter((p, i) => metres.slice(i + 24).some(q => Math.hypot(p.x - q.x, p.n - q.n) < 6)).length,
					middle: points.reduce((a, b) => (Math.abs(a.x) < Math.abs(b.x)) ? a : b).n, moved: middles.filter(p => north(real, p) !== north(laid, p)).length / middles.length,
					gap: apart([...L.g.beds.map(bed => L.g.corners(bed)), ...shelters.map(box)]), dry: apart([...L.g.zones.values()]),
					points: kept.length, off: Math.max(...kept.map(p => nearest([real], p).L)), wet: kept.filter(p => L.zone(p.x, p.n) === 0).length, shown: points.every(p => L.decor(p.x, p.n) > 1 || L.flows(p)),
				};
			};
			// La parcelle va en pointe vers l\'ouest, où elle n\'a pas de planche
			const parcel = {
				zones: [[[-68, -40], [-53, -15], [53, -20], [58, 17], [25, 20], [-2, 17], [-40, 17], [-47, 17], [-56, 10], [-65, -3], [-88, -31], [-74, -33]]],
				beds: [[-49, 25], [-22, 26], [6, 26], [34, 20]].flatMap(([x, length]) => Array.from({ length: 19 }, (_, i) => [x, -14 + 1.5 * i, length, .8])),
				river: [[-290, -60], [-99, -48], [-79, -41], [-53, -39], [-48, -32], [-48, -24], [-54, -12], [-55, -4], [-51, 2], [-43, 7], [-33, 9], [74, 9], [110, 6], [290, 0]],
			};

			'.$scenario.'
		');

	}

	private function run(string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			const { readFileSync } = require("node:fs");
			const vm = require("node:vm");

			const source = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneFauna.js", "production/map/static/js/sceneGait.js", "production/map/static/js/sceneHerd.js", "production/map/static/js/sceneBreak.js", "production/map/static/js/sceneLandscape.js", "production/map/static/js/sceneHamlet.js"].map(file => readFileSync(directory + "/" + file, "utf8")).join("\n");
			const context = vm.createContext({ window: {}, document: { addEventListener: () => {}, createElement: () => ({}) }, console, performance, setTimeout });
			const { MapScene, MapSceneArrival, MapSceneBreak, MapSceneLandscape, MapSceneHerd, MapSceneCrops, MapSceneDecor, MapSceneRelief } = vm.runInContext(source + "\n;({ MapScene, MapSceneArrival, MapSceneBreak, MapSceneLandscape, MapSceneHerd, MapSceneCrops, MapSceneDecor, MapSceneRelief })", context);

			const kx = 111320 * Math.cos(45 * Math.PI / 180), ky = 110540;

			// Un paysage de 600 m de demi-côté sur une grille de 4 m, `count` îlots au même endroit. De deux îlots, l\'un a l\'ouest de la ligne
			// x = `fold`, un bord de case, et l\'autre l\'est
			const land = (count, fold = 0) => {
				const L = Object.create(MapSceneLandscape.prototype);
				L.C = { x: 0, n: 0 }; L.H = 600; L.far = MapSceneLandscape.FAR; L.N = 300; L.step = 4;
				L.g = { land: { islands: Array.from({ length: count }, () => ({ offset: { x: 0, n: 0 } })) }, relief: null, height: () => 0 };
				const place = x => (count > 1 && x >= fold) ? 1 : 0;
				L.shares = Uint16Array.from({ length: L.N * L.N }, (_, c) => place(-L.H + (c % L.N + .5) * L.step));
				L.break = (count === 1) ? null : Object.assign(Object.create(MapSceneBreak.prototype), { bare: null, place, fronted: ({ n }) => ({ x: fold, n }), keep: () => 1, clear: () => true });
				L.elements = [];
				L.basin = { C: L.C, H: 0, cells: null, data: [], count: 0 };
				// La structure est loin de tout
				L.dZone = new Float32Array(L.N * L.N).fill(500); L.border = 3;
				return L;
			};
			const run = steps => { for(const _ of steps); };
			// Ce que rend une étape découpée, jouée d\'une traite
			const whole = steps => { for(;;) { const { done, value } = steps.next(); if(done) return value; } };
			// Le décor de l\'utilisateur, ses cours d\'eau posés sur le sol `g`, avec le vrai sens de leur courant
			const decor = (g, elements = []) => Object.assign(Object.create(MapSceneDecor.prototype), { geometry: g, elements, fallback: [], covered: new Set(), layers: { isShown: () => true }, seasonUniforms: { decorPath: { value: null } }, clock: { waterTime: { value: 0 } }, ends: null, tracing: null, queueBridges() {} });
			// Ce que le sol lit du décor et rend au pré
			const socle = (ground, meadow = { bar() {} }) => ({ materials: { ground }, decor: decor({ height: () => 0 }), meadow });

			// node n\'a pas de canevas : chaque grille de L se remplit case par case de ce qu\'on y trace
			const painted = L => draw => {
				const { ScenePlanGeometry: G, MapSceneMeadow } = vm.runInContext("({ ScenePlanGeometry, MapSceneMeadow })", context), { N, H, step } = L, held = new Uint8Array(N * N);
				const fill = (list, reach, holds) => {
					const { x0, x1, n0, n1 } = MapSceneDecor.extent(list), cell = v => Math.max(0, Math.min(N - 1, Math.floor(v / step)));
					for(let j = cell(H - n1 - reach); j <= cell(H - n0 + reach); j++) for(let i = cell(x0 - reach + H); i <= cell(x1 + reach + H); i++) if(holds({ x: (i + .5) * step - H, n: H - (j + .5) * step })) held[j * N + i] = 1;
				};
				draw(ring => fill(ring, 0, p => G.inside(p, ring)), (line, wide) => line.slice(1).forEach((b, i) => fill([line[i], b], step, p => G.distanceToSegment(p, line[i], b) < Math.max(wide, step) / 2)), (at, r) => fill([at], r, p => Math.hypot(p.x - at.x, p.n - at.n) < r));
				return MapSceneMeadow.distance(held, N, N, step);
			};

			// Les cours d\'eau tels que `masks()` les pose, `zone` donnant la distance à la structure. node n\'a pas de canevas : la première
			// grille que `masks()` demande est celle de la structure, les autres sont vides. `elements` est ce qu\'il lit du décor, ou ce décor
			const masked = (zone, elements, objects, L = land(1), beds = []) => {
				let grids = 0;
				L.field = function*() { return Float32Array.from({ length: L.N * L.N }, (_, c) => (c === 0 && grids++, grids > 1) ? 1e3 : zone(-L.H + (c % L.N + .5) * L.step, L.H - (Math.floor(c / L.N) + .5) * L.step)); };
				Object.assign(L.g, { beds, zones: new Map(), plots: new Map() });
				L.objects = objects;
				const mine = (elements instanceof MapSceneDecor);
				L.s = { sign: null, decor: mine ? elements : decor(L.g) };
				if(mine === false) Object.defineProperty(L, "elements", { get: () => elements, set: () => {} });
				run(L.masks());
				return L;
			};
			// La distance à un rectangle, le plus grand écart entre deux points d\'un tracé, et ses deux bouts au mètre
			const plot = (x0, x1, n0, n1) => (x, n) => Math.hypot(Math.max(0, x0 - x, x - x1), Math.max(0, n0 - n, n - n1));
			const hole = line => Math.max(...line.slice(1).map((p, i) => Math.hypot(p.x - line[i].x, p.n - line[i].n)));
			const tips = river => [river.line[0], river.line.at(-1)].map(p => [Math.round(p.x), Math.round(p.n)]);
			const stream = (...points) => ({ kind: "ruisseau", size: 2.5, island: 0, cuts: [], points: points.map(([x, n]) => ({ x, n })) });
			const traced = (...points) => { const trace = points.map(([x, n]) => ({ x, n })); return { kit: "cours-eau", p: trace[0], wide: 2, trace }; };

			'.$scenario.'
		';

		return $this->evalNode($script) ?? [];

	}

}

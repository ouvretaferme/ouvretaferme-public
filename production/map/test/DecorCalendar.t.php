<?php
namespace map;

/**
 * L'année des arbres du décor (`static/js/sceneDecor.js`, `MapSceneDecor.calendar()` et le paramètre `calendar` du constructeur) :
 * le plan ne passe pas de calendrier, et le sien doit rester celui que les statiques du décor écrivent. Une scène qui suit une autre
 * année (le bourg de la compta, `accounting/town/static/js/townTrees.js`) en passe un, qui change ses nuanceurs, sa clé de
 * programme et les attributs que le décor cuit. Au printemps et à l'automne, un houppier pousse et fond d'un bloc, sans s'ouvrir ni quitter
 * ses branches. Avec l'année, la forme de chaque arbre : l'une de celles que base/scene cuit par
 * graine, que le plan tire et qu'une scène peut donner (paramètre `graine` du constructeur). Et les teintes de saison du plan : le vert
 * tendre des feuilles neuves, les tons d'automne que ses arbres partagent avec ceux du paysage (`static/js/sceneLandscape.js`), et la
 * haie, qui garde ses feuilles et change avec eux.
 *
 * Éprouvé sous node, sur la paire de modèles commune, avec des arbres de chaque kit à fruits ou à feuilles caduques. Aucune
 * écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=DecorCalendar
 */
class DecorCalendarTest extends \Test {

	/**
	 * Sans calendrier, le décor du plan cuit et teint ses arbres comme avec un calendrier écrit à la main d'après les statiques :
	 * mêmes nuanceurs, même clé de programme, mêmes attributs `season`, `anchor` et `position`, mêmes uniformes d'un bout à l'autre
	 * de l'année. Le calendrier par défaut est ce calendrier, valeur pour valeur.
	 */
	public function testThePlanKeepsItsYear(): void {

		$result = $this->run('
			const D = MapSceneDecor;
			const written = {
				late: D.LEAF_LATE_DAYS,
				grow: { from: MapSceneCrops.LEAF_ON, days: D.LEAF_GROW_DAYS },
				fall: { from: D.LEAF_FALL_START, days: D.LEAF_FALL_DAYS },
				turn: { days: D.LEAF_TURN_DAYS, share: 1 },
				fruit: { from: D.FRUIT_ON, days: D.FRUIT_FADE_DAYS, share: 1, fall: { from: D.LEAF_FALL_START, days: D.LEAF_FALL_DAYS, fade: D.FRUIT_FADE_DAYS }, pivot: null },
				tint: null,
				crown: null
			};

			const none = read({});
			const plan = read({ calendar: written });

			emit({
				calendar: JSON.stringify(D.calendar()) === JSON.stringify(written),
				different: Object.keys(none).filter(key => none[key] !== plan[key]),
				key: none.key,
				tinted: none.fragment.includes("decorTint"),
				elements: none.elements
			});
		');

		$this->assertEquals(TRUE, $result['calendar'] ?? NULL, 'MapSceneDecor.calendar() rend les statiques du décor, valeur pour valeur');
		$this->assertEquals([], $result['different'] ?? NULL, 'sans calendrier, le décor du plan cuit et teint ses arbres comme avec celui des statiques');
		$this->assertEquals('map-scene-decor|map-scene-decor-depth', $result['key'] ?? NULL, 'le plan garde ses clés de programme');
		$this->assertEquals(FALSE, $result['tinted'] ?? NULL, 'le nuanceur du plan ne porte pas de table de teinte');
		$this->assertTrue(($result['elements'] ?? 0) >= 40, 'les arbres de chaque kit sont montés');

	}

	/**
	 * Un autre calendrier change ce que le décor cuit et ses nuanceurs, et ne partage pas le programme du plan : deux scènes
	 * ouvertes ensemble garderaient sinon le premier compilé.
	 */
	public function testAnotherYearIsItsOwn(): void {

		$result = $this->run('
			const D = MapSceneDecor;
			const other = {
				...D.calendar(),
				late: 16,
				fall: { from: 22, days: 33, fade: 33 },
				turn: { days: D.LEAF_TURN_DAYS, share: .5 },
				fruit: { from: 201, days: 30, share: 0, fall: { from: 13, days: 15 }, pivot: () => 2.5 },
				tint: [[0, [1.6, 1.5, .7]], [140, [1, 1, 1]], [300, [8.5, .42, .4]], [365, [1.6, 1.5, .7]]],
				crown: () => 3.5
			};

			const none = read({});
			const town = read({ calendar: other });

			emit({ different: Object.keys(none).filter(key => none[key] !== town[key]), key: town.key.startsWith("map-scene-decor:"), tinted: town.fragment.includes("decorTint") });
		');

		$this->assertEquals(['vertex', 'fragment', 'depthVertex', 'key', 'attributes'], $result['different'] ?? NULL, 'un autre calendrier change les nuanceurs, la clé de programme et les attributs cuits, pas les uniformes du jour');
		$this->assertEquals(TRUE, $result['key'] ?? NULL, 'la clé de programme porte le calendrier');
		$this->assertEquals(TRUE, $result['tinted'] ?? NULL, 'une table de teinte entre dans le nuanceur');

	}

	/**
	 * Les feuilles neuves d'un saule, d'un arbre rond et d'un chêne se distinguent à l'oeil de celles de l'été, plus claires et plus
	 * vertes, pas plus jaunes, de la première feuille à la mi-avril. Les arbres d'une scène qui porte sa teinte n'en prennent rien.
	 */
	public function testNewLeavesAreAClearerGreen(): void {

		$result = $this->run('
			const D = MapSceneDecor;
			const kits = ["saule", "arbre", "chene"];
			const decor = make({ plan: { ...forest, decor: rows.filter(row => row.id <= 36).map((row, index) => ({ ...row, kit: kits[index % 3] })) } });

			// Une couleur linéaire en CIE Lab, blanc D65
			const lab = ([r, g, b]) => {
				const [x, y, z] = [(.4124 * r + .3576 * g + .1805 * b) / .95047, .2126 * r + .7152 * g + .0722 * b, (.0193 * r + .1192 * g + .9505 * b) / 1.08883].map(value => (value > .008856) ? Math.cbrt(value) : 7.787 * value + 16 / 116);
				return [116 * y - 16, 500 * (x - y), 200 * (y - z)];
			};

			// La feuille verte moyenne de chaque essence, telle que le décor la cuit
			const leaf = kit => {
				const sum = [0, 0, 0, 0];
				decor.elements.filter(e => e.kit === kit).forEach(e => e.root.traverse(({ geometry }) => {
					const { season, color } = geometry?.attributes ?? {};
					for(let i = 0; i < (season?.count ?? 0); i++) {
						if(season.getX(i) === D.SEASON_LEAF && color.getY(i) > color.getX(i) * D.LEAF_GREEN && color.getY(i) > color.getZ(i)) {
							[color.getX(i), color.getY(i), color.getZ(i), 1].forEach((value, k) => { sum[k] += value; });
						}
					}
				}));
				return sum.slice(0, 3).map(value => value / sum[3]);
			};

			const at = date => {
				decor.season(date, [1, 1, 1]);
				return decor.seasonUniforms.decorFoliage.value.toArray();
			};

			const summer = at("2026-06-24");
			const april = at("2026-04-08");
			const first = at("2026-03-16");
			const leaves = Object.fromEntries(kits.map(kit => {
				const color = leaf(kit), [new_, old] = [april, summer].map(tint => lab(color.map((value, k) => value * tint[k])));
				const hue = ([, a, b]) => Math.atan2(b, a) * 180 / Math.PI;
				return [kit, { apart: Math.hypot(...new_.map((value, k) => value - old[k])), clearer: new_[0] - old[0], hue: hue(new_) - hue(old) }];
			}));

			let jump = 0;

			for(let day = 74, last = first; day < 200; day++) {
				const tint = at(new Date(Date.UTC(2026, 0, 1 + day)).toISOString().slice(0, 10));
				jump = Math.max(jump, ...tint.map((value, k) => Math.abs(value - last[k])));
				last = tint;
			}

			const uses = options => read(options).fragment.split("decorFoliage").length - 1;

			emit({ summer, first: first.map((value, k) => value - april[k]), leaves, jump, plan: uses({}), own: uses({ calendar: { ...D.calendar(), tint: [[0, [1, 1, 1]], [365, [1, 1, 1]]] } }) });
		');

		$near = fn($values) => (is_array($values) and count($values) === 3 and max(array_map(abs(...), $values)) < 1e-6);

		$this->assertEquals(['saule', 'arbre', 'chene'], array_keys($result['leaves'] ?? []), 'les trois essences se lisent');

		foreach($result['leaves'] ?? [] as $kit => $leaf) {
			$this->assertTrue($leaf['apart'] > 7, $kit.' : la feuille du 8 avril s\'écarte de celle du 24 juin de plus de 7 en CIE Lab, un écart que l\'oeil voit : '.round($leaf['apart'], 1));
			$this->assertTrue($leaf['clearer'] > 3, $kit.' : elle est plus claire : '.round($leaf['clearer'], 1));
			$this->assertTrue($leaf['hue'] > -1, $kit.' : elle ne tire pas vers le jaune : '.round($leaf['hue'], 1).'°');
		}

		$this->assertTrue($near(array_map(fn($value) => $value - 1, $result['summer'] ?? [])), 'en juin, chaque feuille a la couleur de son modèle');
		$this->assertTrue($near($result['first'] ?? NULL), 'le vert tendre est celui de la première feuille, le 16 mars');
		$this->assertTrue(($result['jump'] ?? 1) < 0.02, 'il rejoint l\'été sans saut d\'un jour au suivant : '.($result['jump'] ?? NULL));
		$this->assertTrue(($result['plan'] ?? 0) > 1, 'le nuanceur du plan prend la teinte de saison');
		$this->assertEquals(1, $result['own'] ?? NULL, 'celui d\'une scène qui porte sa table de teinte, comme le bourg, la déclare et ne la prend pas');

	}

	/**
	 * Fin octobre, la feuille d'un arbre du plan a l'un des tons du paysage, d'après le retard de l'arbre : deux voisins de la même espèce
	 * diffèrent, et chacun garde le sien l'année d'après et quand on le déplace. Le paysage lit la même liste, et y tire par la place de
	 * chaque arbre, dessiné en nombre depuis un seul modèle qui n'a qu'un retard.
	 */
	public function testAutumnTonesAreThoseOfTheLandscape(): void {

		$result = $this->run('
			const D = MapSceneDecor;
			const tones = D.AUTUMN_TONES.map(([, color]) => new THREE.Color(color).toArray());

			// Huit chênes et huit fruitiers, un par retard, `shift` mètres plus loin
			const lay = shift => make({ plan: { ...forest, decor: ["chene", "fruitier"].flatMap((kit, k) => rows.slice(0, D.LEAF_LATE_DAYS).map((row, i) => ({ ...row, id: k * 20 + i + 1, kit, seed: k * 80 + i, coordinates: coordinates(k * 20 + shift, i * 15 + shift) }))) } });

			// Le ton de chaque arbre au jour `date`, celui que ses feuilles peintes portent à leur clarté près, et ses clartés extrêmes
			const tonesAt = (shift, date) => {
				const decor = lay(shift), { paint } = painter(decor.material);
				decor.season(date, [1, 1, 1]);
				return decor.elements.map(e => {
					const taken = new Set(), lights = [];
					e.root.traverse(({ geometry }) => {
						const { season, color } = geometry?.attributes ?? {};
						for(let i = 0; i < (season?.count ?? 0); i++) {
							if(season.getX(i) === D.SEASON_LEAF) {
								const painted = paint([color.getX(i), color.getY(i), color.getZ(i)], season.getY(i));
								const shares = tones.map(tone => tone.map((value, k) => painted[k] / value));
								const tone = shares.findIndex(share => Math.max(...share) - Math.min(...share) < .002);
								taken.add(tone);
								lights.push(shares[tone]?.[0] ?? null);
							}
						}
					});
					return { kit: e.kit, tones: [...taken], light: [Math.min(...lights), Math.max(...lights)] };
				});
			};

			const turned = tonesAt(0, "2026-10-29");
			const plan = painter(make({}).material);
			const wood = painter(MapSceneLandscape.prototype.receded.call(Object.assign(Object.create(MapSceneLandscape.prototype), { T: THREE, disposables: [] }), make({}).material));

			// Un arbre par mètre dans chaque carré de quatorze mètres : la part de l\'éventail qu\'ils se partagent, le tour moins le plus grand vide
			const squares = Array.from({ length: 100 }, (_, i) => Array.from({ length: 13 }, (_, j) => wood.placed(i % 10 * 14 + j + .6, Math.floor(i / 10) * 14 + j * 5 % 13 + .6)).sort((a, b) => a - b));
			const spans = squares.map(hues => 1 - Math.max(...hues.map((hue, i) => (hues[i + 1] ?? hues[0] + 1) - hue)));
			const hues = squares.flat();

			emit({
				trees: turned, count: tones.length, kept: [tonesAt(0, "2027-10-29"), tonesAt(3.7, "2026-10-29")].map(others => JSON.stringify(others) === JSON.stringify(turned)),
				same: [wood.lines === plan.lines, wood.instanced === plan.instanced], painted: [wood, plan].map(({ compiled }) => compiled.fragmentShader.match(/diffuseColor\S* \S?= /g).length).reduce((more, own) => more - own),
				spans: [Math.min(...spans), Math.max(...spans)], parts: D.AUTUMN_TONES.map(([to], k) => hues.filter(hue => hue < to && hue >= (D.AUTUMN_TONES[k - 1]?.[0] ?? 0)).length / hues.length)
			});
		');

		$trees = $result['trees'] ?? [];

		foreach(['chene', 'fruitier'] as $kit) {

			$own = array_values(array_filter($trees, fn(array $tree): bool => $tree['kit'] === $kit));
			$taken = array_merge(...array_column($own, 'tones'));

			$this->assertEquals([8, 8], [count($own), count($taken)], $kit.' : huit arbres, un seul ton chacun');
			$this->assertFalse(in_array(-1, $taken, TRUE), $kit.' : une feuille est de l\'un des tons de la liste');
			$this->assertEquals($result['count'] ?? NULL, count(array_unique($taken)), $kit.' : huit voisins de la même espèce les prennent tous');
			$this->assertTrue(max(array_count_values($taken)) <= 3, $kit.' : aucun ton n\'en prend plus de trois sur huit : '.json_encode($taken));
			$this->assertTrue(min(array_merge(...array_column($own, 'light'))) > 0.5 and max(array_merge(...array_column($own, 'light'))) < 1.5, $kit.' : la feuille garde la clarté de son ton, à moitié près : '.json_encode(array_column($own, 'light')));

		}

		$this->assertEquals([TRUE, TRUE], $result['kept'] ?? NULL, 'chacun garde le sien l\'année d\'après, et à une autre place');
		$this->assertEquals([TRUE, TRUE], $result['same'] ?? NULL, 'le paysage prend les mêmes tons, et les peint de même');
		$this->assertEquals(1, $result['painted'] ?? NULL, 'le paysage ne repeint pas la feuille : une seule écriture de plus que le plan, sa brume');

		// Un bois change de ton par taches, sans semis de confettis : voisins proches, éventail entier
		[$least, $most] = $result['spans'] ?? [0, 1];

		$this->assertTrue($least > 0.1 and $most <= 0.45, 'les arbres d\'un même carré diffèrent, sur 45 % de l\'éventail au plus : '.json_encode([$least, $most]));
		$this->assertTrue(min($result['parts'] ?? [0]) > 0.1, 'le bois entier prend tous les tons : '.json_encode($result['parts'] ?? NULL));

	}

	/**
	 * Une feuille a la couleur de son modèle tout l'été, vire en vingt et un jours à partir du 1er octobre, plus tard d'autant de jours que
	 * son arbre a de retard, et garde ensuite son ton. Le sommet et la feuille se passent leurs nombres sous le même type, sans quoi le
	 * programme ne se lie pas et l'arbre ne se dessine plus.
	 */
	public function testALeafTurnsInItsTime(): void {

		$result = $this->run('
			const D = MapSceneDecor;
			const decor = make({});
			const { compiled, paint } = painter(decor.material);
			const green = new THREE.Color(D.FOLIAGE_SUMMER).toArray();
			const apart = (a, b) => Math.max(...a.map((value, k) => Math.abs(value - b[k])));

			// La même feuille du 1er juin au 31 décembre, sur un arbre de chaque retard
			const days = DATES.filter(date => date >= "2026-06-01");
			const painted = days.map(date => {
				decor.season(date, [1, 1, 1]);
				return Array.from({ length: D.LEAF_LATE_DAYS }, (_, late) => paint(green, late));
			});

			const depth = { uniforms: {}, vertexShader: THREE.ShaderLib.depth.vertexShader, fragmentShader: THREE.ShaderLib.depth.fragmentShader };
			decor.depthMaterial.onBeforeCompile(depth);

			const declared = (name, sources) => sources.map(source => source.match(new RegExp("(?:uniform|varying) \\\\w+ " + name + ";", "g")) ?? []);

			emit({
				july: apart(painted[days.indexOf("2026-07-15")][0], green),
				turning: Array.from({ length: D.LEAF_LATE_DAYS }, (_, late) => [
					days[painted.findLastIndex(leaves => apart(leaves[late], green) < 1e-9)],
					days[painted.findIndex(leaves => apart(leaves[late], painted.at(-1)[late]) < 1e-9)]
				]),
				middle: painted[days.indexOf("2026-10-11")][0].map((value, k) => (value - green[k]) / (painted.at(-1)[0][k] - green[k])),
				tone: declared("vTone", [compiled.vertexShader, compiled.fragmentShader]),
				autumn: declared("decorAutumn", [compiled.vertexShader, compiled.fragmentShader, depth.vertexShader, depth.fragmentShader])
			});
		');

		$this->assertTrue(($result['july'] ?? 1) < 1e-9, 'le 15 juillet, une feuille a la couleur de son modèle');

		$expected = array_map(fn(int $late): array => [date('Y-m-d', mktime(12, 0, 0, 10, 1 + $late, 2026)), date('Y-m-d', mktime(12, 0, 0, 10, 22 + $late, 2026))], range(0, 7));

		$this->assertEquals($expected, $result['turning'] ?? NULL, 'le dernier jour vert et le premier au ton entier, un jour plus tard par jour de retard');
		$this->assertTrue(min($result['middle'] ?? [0]) > 0.4 and max($result['middle'] ?? [1]) < 0.6, 'le 11 octobre, le premier arbre est à moitié viré : '.json_encode($result['middle'] ?? NULL));
		$this->assertEquals(array_fill(0, 2, ['varying float vTone;']), $result['tone'] ?? NULL, 'le ton passe du sommet à la feuille');
		$this->assertEquals(array_fill(0, 4, ['uniform float decorAutumn;']), $result['autumn'] ?? NULL, 'les jours d\'automne ont le même type partout, ombre comprise');

	}

	/**
	 * La haie garde ses feuilles et suit la saison sans qu'aucun jour ne saute : vert tendre à la mi-avril, un peu d'or fin octobre, et la
	 * couleur de son modèle en plein été. Un buisson change avec elle.
	 */
	public function testAHedgeTurnsWithTheSeason(): void {

		$result = $this->run('
			const decor = make({});
			const green = new THREE.Color(MapSceneDecor.HEDGE_SUMMER), { hedge } = painter(decor.material);

			// La haie telle qu\'on la voit, sur 255, un jour après l\'autre
			const year = Object.fromEntries(DATES.map(date => {
				decor.season(date, [1, 1, 1]);
				const [r, g, b] = hedge([1, 1, 1]);
				return [date, { ratio: [r, g, b], seen: new THREE.Color(r * green.r, g * green.g, b * green.b).convertLinearToSRGB().toArray().map(value => value * 255) }];
			}));

			const steps = DATES.slice(1).map((date, i) => [Math.max(...year[date].seen.map((value, k) => Math.abs(value - year[DATES[i]].seen[k]))), date]).sort(([a], [b]) => b - a);

			emit({
				summer: DATES.filter(date => date >= "2026-06-01" && date <= "2026-10-01" && year[date].ratio.some(value => value !== 1)),
				april: year["2026-04-13"].seen, july: year["2026-07-15"].seen, october: year["2026-10-26"].seen, step: steps[0],
				bushes: decor.elements.filter(e => e.kit === "buissons").map(e => {
					let hedged = 0;
					e.root.traverse(({ geometry }) => { hedged += [...geometry?.attributes.season?.array ?? []].filter((kind, i) => i % 3 === 0 && kind === MapSceneDecor.SEASON_HEDGE).length; });
					return hedged > 0;
				})
			});
		');

		$this->assertEquals([], $result['summer'] ?? NULL, 'du 1er juin au 1er octobre, la haie a la couleur de son modèle');

		[$april, $july, $october] = [$result['april'] ?? [0, 0, 0], $result['july'] ?? [0, 0, 0], $result['october'] ?? [0, 0, 0]];

		$this->assertTrue($april[1] - $july[1] > 10 and abs($april[0] - $july[0]) < 5, 'à la mi-avril, son vert est plus vif sans tirer sur le jaune : '.json_encode([$april, $july]));
		$this->assertTrue($october[0] - $july[0] > 20 and $october[1] > $october[0], 'le 26 octobre, elle se dore et reste plus verte que rousse : '.json_encode([$october, $july]));
		$this->assertTrue(($result['step'][0] ?? 255) < 4, 'aucun jour ne la change de plus de 4 sur 255 : '.json_encode($result['step'] ?? NULL));
		$this->assertEquals(array_fill(0, 12, TRUE), $result['bushes'] ?? NULL, 'les feuilles de chaque buisson prennent la teinte de la haie');

	}

	/**
	 * `leaves()` et `fruits()` rendent ce que le nuanceur garde d'une feuille et d'un fruit, au jour montré, et `glide()` les fait
	 * avancer d'une fraction de jour, au printemps comme à l'automne.
	 */
	public function testLeavesAndFruitsReadTheShaderYear(): void {

		$result = $this->run('
			const D = MapSceneDecor;
			const decor = make({});
			const smooth = (a, b, x) => { const k = Math.max(0, Math.min(1, (x - a) / (b - a))); return k * k * (3 - 2 * k); };
			// Un houppier met des semaines à pousser et toute la chute à fondre, un fruit quatre jours
			const left = (late, spring, autumn, grown, days) => smooth(late, late + grown, spring) * (1 - smooth(0, days, autumn - late - D.LEAF_FALL_START));

			let error = 0;
			let seen = 0;

			for(let day = 0; day < 365; day += 2) {

				const date = new Date(Date.UTC(2026, 0, 1 + day)).toISOString().slice(0, 10);
				decor.season(date, [1, 1, 1]);
				decor.glide(.5);

				// Le 1er octobre est le jour 273 d\'une année de 365 jours
				const [spring, autumn] = [day + .5 - MapSceneCrops.LEAF_ON, day + .5 - 273];

				for(const late of [0, 3, 7]) {
					const leaves = left(late, spring, autumn, D.LEAF_GROW_DAYS, D.LEAF_FALL_DAYS);
					const fruits = left(late, spring - (D.FRUIT_ON - MapSceneCrops.LEAF_ON), autumn, D.FRUIT_FADE_DAYS, D.FRUIT_FADE_DAYS);
					error = Math.max(error, Math.abs(decor.leaves(late) - leaves), Math.abs(decor.fruits(late) - fruits));
					seen += (leaves > 0 && leaves < 1) ? 1 : 0;
				}

			}

			emit({ error, seen });
		');

		$this->assertTrue(($result['error'] ?? 1) < 1e-9, 'leaves() et fruits() suivent le nuanceur du plan');
		$this->assertTrue(($result['seen'] ?? 0) > 0, 'les feuilles poussent ou tombent au moins un jour lu');

	}

	/**
	 * Un houppier est une coque creuse : ses facettes restent jointes chaque jour de l'année, à l'automne comme au printemps, sans quoi
	 * l'herbe se verrait au travers, et la lumière dans son ombre. Chaque arbre du décor, dans chacune de ses formes, les plants d'un
	 * bosquet ou d'un verger compris. La coque entière garde un seul point de fonte et une seule taille par jour : les quinze coques du
	 * peuplier ne s'écartent pas l'une de l'autre.
	 */
	public function testACrownShrinksWithoutOpening(): void {

		$result = $this->run('
			const posed = new Set();
			let gap = 0, joints = 0, moved = 0, spread = 0;

			for(const tree of trees()) {

				// Les sommets que plusieurs facettes partagent, à un dixième de millimètre
				const joined = new Map();

				tree.leaves.forEach(i => {
					const key = tree.at(i).toArray().map(value => Math.round(value * 1e4)).join(",");
					joined.set(key, [...joined.get(key) ?? [], i]);
				});

				const shared = [...joined.values()].filter(group => group.length > 1);

				joints += shared.length;
				posed.add(tree.form);

				for(const day of CHANGING) {

					const place = tree.on(day);
					const [first] = tree.leaves, size = tree.left(first, day);

					moved += (size > 0 && size < 1) ? 1 : 0;

					for(const group of shared) {
						const [from, ...others] = group.map(place);
						others.forEach(other => { gap = Math.max(gap, from.distanceTo(other)); });
					}

					tree.leaves.forEach(i => { spread = Math.max(spread, Math.abs(tree.left(i, day) - size), tree.anchor(i).distanceTo(tree.anchor(first))); });

				}

			}

			emit({ posed: posed.size, missed: cooked().filter(form => posed.has(form) === false), gap, joints, moved, spread });
		');

		$this->assertTrue(($result['posed'] ?? 0) > 0, 'des houppiers sont montés');
		$this->assertEquals([], $result['missed'] ?? NULL, 'chaque forme cuite d\'un arbre qui perd ses feuilles est éprouvée');
		$this->assertTrue(($result['joints'] ?? 0) > 5000, 'les facettes d\'un houppier se touchent par leurs sommets : '.($result['joints'] ?? 0));
		$this->assertTrue(($result['moved'] ?? 0) > 1000, 'les houppiers poussent et fondent aux jours lus : '.($result['moved'] ?? 0));
		$this->assertTrue(($result['gap'] ?? 1) < 1e-3, 'deux facettes jointes le restent chaque jour, écart '.round($result['gap'] ?? 1, 3).' m');
		$this->assertTrue(($result['spread'] ?? 1) < 1e-5, 'un houppier n\'a qu\'une taille et qu\'un point de fonte par jour, écart '.($result['spread'] ?? '?'));

	}

	/**
	 * Un houppier qui fond reste dans son arbre : jamais plus d'un demi-mètre sous sa feuille la plus basse, jamais hors de la place qu'il
	 * avait plein, et il finit contre du bois. Le milieu des feuilles d'un fruitier est à 80 cm de toute branche, au creux de son
	 * gobelet : un houppier qui y fondrait finirait en l'air. Le bois et le feuillage qui reste l'hiver ne bougent pas.
	 */
	public function testACrownEndsOnItsBranches(): void {

		$result = $this->run('
			const ends = {};
			let low = Infinity, drop = 0, out = 0, still = 0, stirred = 0;

			for(const tree of trees()) {

				const heart = tree.anchor(tree.leaves[0]);
				const box = new THREE.Box3().setFromPoints(tree.leaves.map(tree.at)).expandByPoint(heart);
				const facet = new THREE.Triangle(), near = new THREE.Vector3();
				const foot = Math.min(...tree.leaves.map(i => tree.at(i).y));
				// Sans bois, le coeur en est à cent mètres
				let end = 100;

				for(let k = 0; k < tree.wood.length; k += 3) {
					facet.set(...[0, 1, 2].map(corner => tree.at(tree.wood[k + corner])));
					end = Math.min(end, facet.closestPointToPoint(heart, near).distanceTo(heart));
				}

				ends[tree.slug] = Math.max(ends[tree.slug] ?? 0, end / tree.scale);

				for(const day of CHANGING) {
					const place = tree.on(day);
					tree.leaves.forEach(i => { const point = place(i); low = Math.min(low, point.y); drop = Math.max(drop, (foot - point.y) / tree.scale); out = Math.max(out, box.distanceToPoint(point)); });
					[...tree.wood, ...tree.evergreen].forEach(i => { still++; stirred = Math.max(stirred, place(i).distanceTo(tree.at(i))); });
				}

			}

			// Un buisson et un sapin gardent leur feuillage
			const kept = make({}).elements.flatMap(e => {
				const plants = MapSceneDecor.KITS[e.kit].plants(MapSceneCrops.random(e.seed)).map(({ slug }) => slug);
				return plants.every(slug => MapSceneDecor.DECIDUOUS.includes(slug) === false) ? [...plants.map(slug => [slug, new Set(e.root.children[0].geometry.attributes.season.array.filter((_, i) => i % 3 === 0)).has(MapSceneDecor.SEASON_LEAF)])] : [];
			});

			emit({ ends, low, drop, out, still, stirred, kept: Object.fromEntries(kept) });
		');

		foreach($result['ends'] ?? [] as $slug => $end) {
			$this->assertTrue($end < 0.4, $slug.' : le houppier finit contre une branche, à '.round($end, 2).' m');
		}

		$this->assertTrue(count($result['ends'] ?? []) >= 11, 'chaque arbre qui perd ses feuilles est éprouvé');
		$this->assertTrue(($result['low'] ?? 0) > 0.5, 'la feuille la plus basse de l\'année est au-dessus du sol : '.round($result['low'] ?? 0, 2).' m');
		$this->assertTrue(($result['drop'] ?? 1) < 0.5, 'aucune feuille ne passe loin sous les plus basses de l\'été, écart '.round($result['drop'] ?? 1, 2).' m');
		$this->assertTrue(($result['out'] ?? 1) < 1e-4, 'aucune feuille ne sort de l\'arbre, écart '.($result['out'] ?? '?'));
		$this->assertTrue(($result['still'] ?? 0) > 0, 'les arbres ont du bois');
		$this->assertEquals(0, $result['stirred'] ?? NULL, 'le tronc et les branches ne bougent pas de l\'année');
		$this->assertEquals(['arbre.sapin' => FALSE, 'buisson' => FALSE], array_intersect_key($result['kept'] ?? [], ['arbre.sapin' => 0, 'buisson' => 0]), 'un sapin et un buisson gardent leurs feuilles');

	}

	/**
	 * Les fruits d'un arbre tombent avant que son houppier ne s'éloigne d'eux : aucun ne reste en l'air. Ceux d'une haie, dont le
	 * feuillage reste, tombent à leur tour jusqu'au dernier jour de la chute, chacun en quatre jours. Tous poussent sur place.
	 */
	public function testFruitsDoNotHangInTheAir(): void {

		$result = $this->run('
			const facet = new THREE.Triangle(), near = new THREE.Vector3();
			const middle = points => points.reduce((sum, point) => sum.add(point), new THREE.Vector3()).divideScalar(points.length);
			let fruits = 0, hanging = 0, shifted = 0;

			for(const tree of trees().filter(({ fruits }) => fruits.length > 0).slice(0, 12)) {
				for(const day of CHANGING) {

					const place = tree.on(day), size = tree.left(tree.leaves[0], day);
					const crown = [];

					for(let k = 0; k < tree.leaves.length; k += 3) {
						crown.push([0, 1, 2].map(corner => tree.leaves[k + corner]));
					}

					for(const fruit of tree.fruits) {

						const left = tree.left(fruit[0], day);

						if(left < .02) {
							continue;
						}

						const points = fruit.map(place), centre = middle(points);
						const gap = Math.min(...crown.map(corners => { facet.set(...corners.map(place)); return facet.closestPointToPoint(centre, near).distanceTo(centre); }));
						const full = middle(fruit.map(tree.at)), wide = Math.max(...fruit.map(i => tree.at(i).distanceTo(full)));

						fruits++;
						// En juillet, un fruit est posé dans les feuilles, son milieu à moins de son rayon d\'elles
						hanging = Math.max(hanging, (gap - wide) / tree.scale);
						shifted = Math.max(shifted, centre.distanceTo(full));

					}

				}
			}

			// Une travée de haie, par ce que le nuanceur garde de ses baies, au premier et au dernier rang de chute
			const { decor, year } = shader();
			const hedge = rank => Array.from(year, (_, day) => year[day]([MapSceneDecor.SEASON_FRUIT, 0, rank]));
			const span = rank => { const left = hedge(rank).map((value, day) => [day, value]).filter(([day]) => day > 260); return { whole: left.filter(([, value]) => value === 1).at(-1)[0] - 273, gone: left.find(([, value]) => value === 0)[0] - 273 }; };

			emit({ fruits, hanging, shifted, first: span(0), last: span(1) });
		');

		$this->assertTrue(($result['fruits'] ?? 0) > 500, 'des fruits se lisent sur les arbres : '.($result['fruits'] ?? 0));
		$this->assertTrue(($result['hanging'] ?? 1) < 0.02, 'un fruit tient aux feuilles tant qu\'il se voit, écart '.round($result['hanging'] ?? 1, 3).' m');
		$this->assertTrue(($result['shifted'] ?? 1) < 1e-4, 'un fruit pousse et tombe sur place, écart '.round($result['shifted'] ?? 1, 3).' m');
		$this->assertEquals([['whole' => 20, 'gone' => 24], ['whole' => 43, 'gone' => 47]], [$result['first'] ?? NULL, $result['last'] ?? NULL], 'les baies d\'une haie tombent du 21 octobre au 17 novembre, chaque travée en quatre jours');

	}

	/**
	 * Un arbre est plein jusqu'au 21 octobre et le dernier est nu le 24 novembre. `foliage()`, qui règle le vent dans les arbres, est la
	 * moyenne de ce qu'ils gardent, chaque jour de l'année.
	 */
	public function testTheFallKeepsItsDays(): void {

		$result = $this->run('
			const { decor, year } = shader();
			const lates = Array.from({ length: MapSceneDecor.LEAF_LATE_DAYS }, (_, late) => late);
			const shown = lates.map(late => year.map(left => [0, .5, .999].map(rank => left([MapSceneDecor.SEASON_LEAF, late, rank]))));
			let mean = 0, shaded = 0, partly = 0;

			DATES.forEach((date, day) => {
				decor.season(date, [1, 1, 1]);
				decor.glide(0);
				const average = values => values.reduce((sum, value) => sum + value, 0) / values.length;
				const foliage = decor.foliage();
				mean = Math.max(mean, Math.abs(foliage - average(lates.map(late => decor.leaves(late)))));
				shaded = Math.max(shaded, Math.abs(foliage - average(lates.map(late => average(shown[late][day])))));
				partly += (foliage > 0 && foliage < 1) ? 1 : 0;
			});

			const autumn = late => shown[late].map((ranks, day) => [DATES[day], ranks]).filter(([date]) => date > "2026-09");
			emit({
				first: autumn(0).find(([, ranks]) => Math.min(...ranks) < 1)[0],
				last: autumn(lates.at(-1)).find(([, ranks]) => Math.max(...ranks) === 0)[0],
				summer: shown.every(tree => Math.min(...tree[DATES.indexOf("2026-10-21")]) === 1),
				half: decor.season("2026-11-03", [1, 1, 1]) ?? decor.leaves(0),
				mean, shaded, partly
			});
		');

		$this->assertTrue($result['summer'] ?? FALSE, 'le 21 octobre, chaque arbre est encore plein');
		$this->assertEquals('2026-10-22', $result['first'] ?? NULL, 'le premier arbre commence à se dépouiller le lendemain');
		$this->assertEquals('2026-11-24', $result['last'] ?? NULL, 'le dernier est nu le 24 novembre');
		$this->assertTrue(abs(($result['half'] ?? 0) - 0.5) < 0.05, 'à mi-chute, le 3 novembre, il reste la moitié du premier arbre : '.round($result['half'] ?? 0, 2));
		$this->assertTrue(($result['partly'] ?? 0) > 80, 'les arbres poussent ou se dépouillent plus de quatre-vingts jours : '.($result['partly'] ?? 0));
		$this->assertTrue(($result['mean'] ?? 1) < 1e-9, 'foliage() est la moyenne de leaves() sur les retards, écart '.($result['mean'] ?? '?'));
		$this->assertTrue(($result['shaded'] ?? 1) < 1e-6, 'foliage() est la moyenne de ce que le nuanceur garde des arbres, écart '.($result['shaded'] ?? '?'));

	}

	/**
	 * Un arbre passait de nu à plein en quatre jours, fin mars. Il y met plus de six semaines, chacun avec son retard, et aucun jour ne le
	 * change beaucoup. Ses fruits gardent leurs quatre jours de juin. Tout se lit dans ce que le nuanceur dessine.
	 */
	public function testTheSpringTakesItsWeeks(): void {

		$result = $this->run('
			const { year } = shader();
			const lates = Array.from({ length: MapSceneDecor.LEAF_LATE_DAYS }, (_, late) => late), summer = DATES.indexOf("2026-08-01");
			const shown = (kind, late) => year.slice(0, summer).map(left => left([kind, late, 0]));
			// Le premier jour où il s\'en voit, et le premier où rien ne manque
			const span = values => [DATES[values.findIndex(value => value > 0)], DATES[values.findIndex(value => value === 1)]];
			const leaves = lates.map(late => shown(MapSceneDecor.SEASON_LEAF, late)), step = Math.max(...leaves.flatMap(values => values.slice(1).map((value, day) => value - values[day])));

			emit({ leaves: leaves.map(span), fruits: [0, lates.at(-1)].map(late => span(shown(MapSceneDecor.SEASON_FRUIT, late))), april: leaves.map(values => values[DATES.indexOf("2026-04-13")]), step, back: leaves.some(values => values.some((value, day) => day > 0 && value < values[day - 1])) });
		');

		$this->assertEquals(array_map(fn(int $late): array => [date('Y-m-d', mktime(12, 0, 0, 3, 17 + $late, 2026)), date('Y-m-d', mktime(12, 0, 0, 4, 30 + $late, 2026))], range(0, 7)), $result['leaves'] ?? NULL, 'la première feuille du premier arbre le 17 mars, la dernière le 30 avril, et un jour plus tard par jour de retard');
		$this->assertTrue(min($result['april'] ?? [0]) > .4 and max($result['april'] ?? [1]) < .75, 'le 13 avril, chaque houppier est à mi-taille : '.json_encode($result['april'] ?? NULL));
		$this->assertTrue(($result['step'] ?? 1) < .04, 'aucun jour ne le grossit de plus de quatre centièmes : '.round($result['step'] ?? 1, 3));
		$this->assertEquals(FALSE, $result['back'] ?? NULL, 'il ne rétrécit aucun jour');
		$this->assertEquals([['2026-06-26', '2026-06-29'], ['2026-07-03', '2026-07-06']], $result['fruits'] ?? NULL, 'les fruits du premier et du dernier arbre viennent en quatre jours, fin juin');

	}

	/**
	 * Un arbre du plan prend l'une des formes que son module cuit par graine (`forms`, `<slug>@<graine>`), ou son modèle quand le
	 * module n'en cuit pas, tirée de la suite de son kit après ses plants : aucune place, aucun cap ni aucun vert ne change. Le
	 * volume posé, le pied, le tronc et la hauteur suivent la forme. Une scène qui donne la graine (`graine`, le bourg) la pose telle quelle.
	 */
	public function testEveryTreeTakesAForm(): void {

		$result = $this->run('
			const D = MapSceneDecor;
			const decor = make({});
			const models = socle.baked.index.models;

			let foreign = 0, feet = 0, trunks = 0, heights = 0;
			const drawn = {};

			for(const e of decor.elements) {

				const random = MapSceneCrops.random(e.seed);
				const plants = D.KITS[e.kit].plants(random);
				const forms = plants.map((plant, index) => decor.form(e, plant, index, random));

				forms.forEach((form, k) => {
					const slug = plants[k].slug;
					foreign += ((models[slug].forms.length === 0 && form === slug) || models[slug].forms.some(graine => form === slug + "@" + graine)) ? 0 : 1;
					(drawn[slug] ??= new Set()).add(form);
					const foot = decor.foot(form);
					feet = Math.max(feet, Math.abs(e.feet[k].half - foot.half * plants[k].scale));
					if(slug !== "buisson" && D.STONES.includes(slug) === false) {
						const reach = Math.max(...models[form].box.flatMap(corner => [Math.abs(corner[0]), Math.abs(corner[2])])) * plants[k].scale;
						trunks = Math.max(trunks, Math.abs(e.feet[k].trunk - Math.max(D.TRUNK_MIN / 2, D.TRUNK_SHARE * reach)));
					}
				});

				const height = Math.max(...plants.map((plant, k) => models[forms[k]].h * plant.scale));
				heights = Math.max(heights, Math.abs(e.height - height * e.size));

			}

			// Le même arbre, à deux graines données par la scène : deux volumes, à la même place
			const given = graine => {
				const one = make({ graine: (e, plant) => (plant.slug === "arbre") ? graine : null });
				const e = one.elements.find(e => e.kit === "arbre" && D.KITS.arbre.plants(MapSceneCrops.random(e.seed))[0].slug === "arbre");
				const position = e.root.children[0].geometry.attributes.position;
				const result = { sha: sha(Buffer.from(position.array.buffer)), x: e.root.position.x, z: e.root.position.z };
				one.dispose();
				return result;
			};
			const [two, four] = [given(2), given(4)];

			// Les modèles que leur module cuit en plusieurs formes, et combien le décor en prend. Un modèle que rien ne pose en prend zéro
			const formed = ["arbre", "arbre.sapin", "arbre.peuplier", "fruitier", "fruitier.rouge", "fruitier.or", "fruitier.verger", "fruitier.verger.rouge", "fruitier.verger.or"];
			const placed = Object.keys(drawn).filter(slug => models[slug].forms.length > 0);

			emit({
				foreign, feet, trunks, heights,
				varied: Object.fromEntries([...new Set([...formed, ...placed])].map(slug => [slug, drawn[slug]?.size ?? 0])),
				given: two.sha !== four.sha, still: two.x === four.x && two.z === four.z,
				graines: formed.every(slug => models[slug].forms.length > 0)
			});
		');

		$few = array_filter($result['varied'] ?? [], fn($forms) => $forms < 3);

		$this->assertEquals(0, $result['foreign'] ?? NULL, 'chaque plant du plan prend l\'une des formes cuites de son module, ou son modèle quand le module n\'en cuit pas');
		$this->assertTrue(($result['feet'] ?? 1) < 1e-9, 'le pied de chaque plant est celui de sa forme');
		$this->assertTrue(($result['trunks'] ?? 1) < 1e-9, 'le tronc de chaque arbre se prend à l\'emprise de sa forme');
		$this->assertTrue(($result['heights'] ?? 1) < 1e-6, 'la hauteur de chaque kit est celle de ses formes');
		$this->assertTrue(($result['varied'] ?? []) !== [], 'le décor pose des modèles à formes');
		$this->assertEquals([], $few, 'chaque modèle à formes posé sur le plan y prend au moins trois formes, en dessous : '.implode(', ', array_map(fn($slug) => $slug.' '.$few[$slug], array_keys($few))));
		$this->assertTrue($result['given'] ?? FALSE, 'une graine donnée par la scène change le volume posé');
		$this->assertTrue($result['still'] ?? FALSE, 'une graine donnée par la scène ne déplace pas l\'arbre');
		$this->assertTrue($result['graines'] ?? FALSE, 'les feuillus, les sapins, les peupliers et les fruitiers ont leurs formes cuites');

	}

	/**
	 * Joue un scénario sous node avec les fichiers de la scène chargés comme le navigateur les charge, three et la paire de modèles
	 * commune, et rend ce qu'il émet. `make(options)` monte un décor de chaque kit à arbres sans écran, `read(options)` rend ce
	 * qu'il cuit et teint, en empreintes : ses nuanceurs après `onBeforeCompile`, ses clés de programme, ses attributs et ses
	 * uniformes un jour sur trois de l'année.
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
				const THREE = await import("file://" + lib + "three-0.170.0.module.min.js");
				const { mergeGeometries, mergeVertices, toCreasedNormals } = await import("file://" + lib + "three-0.170.0.BufferGeometryUtils.js");
				const { sceneBuildModel } = await import("file://" + directory + "/base/scene/static/js/model.js");
				const modules = Object.fromEntries(await Promise.all(["geometry", "species", "stage", "crop", "fruit", "figure"].map(async name => [name, await import("file://" + directory + "/base/scene/static/js/" + name + ".js")])));

				const load = file => readFileSync(directory + "/" + file);
				const json = file => JSON.parse(load(file).toString("utf8"));
				const bin = load("base/scene/static/model/models.bin");
				const common = { index: json("base/scene/static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const catalog = { species: json("base/scene/model/species.json"), alias: json("base/scene/model/alias.json") };

				const source = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneLandscape.js"].map(file => load(file).toString("utf8")).join("\n");
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {} }, console, clearTimeout });
				const { SceneLoader, MapSceneDecor, MapSceneCrops, MapSceneLandscape, ScenePlanGeometry } = vm.runInContext(source + "\n;({ SceneLoader, MapSceneDecor, MapSceneCrops, MapSceneLandscape, ScenePlanGeometry })", context);

				const socle = SceneLoader.create({ three: { THREE, addons: { mergeGeometries, mergeVertices, toCreasedNormals }, sceneBuildModel }, modules, baked: common, catalog }, ["figure.prop"]);
				const sha = value => createHash("sha1").update(value).digest("hex");

				// Douze éléments de chaque kit à fruits ou à feuilles caduques, sur une zone qui les porte tous, autour de (0 ; 0). Le fruitier
				// seul revient trois fois : un pied par élément, tiré entre trois arbres, il en faut assez de chacun pour voir ses formes
				const coordinates = (x, n) => [x / 111320, n / 110540];
				const rows = ["arbre", "fruitier", "bosquet", "massif", "verger", "buissons", "fruitier", "fruitier"].flatMap((kit, k) => Array.from({ length: 12 }, (_, i) => ({
					id: k * 12 + i + 1, kit, seed: i * 7 + k + 1, size: 1, angle: i, coordinates: coordinates(k * 20, i * 15),
					trace: null, zone: null, plot: null, width: null, model: null, layer: null, diameter: null, laying: null
				})));
				const corners = [[-50, 250], [150, 250], [150, -50], [-50, -50], [-50, 250]].map(([x, n]) => coordinates(x, n));
				const forest = { center: [0, 0], zones: [{ id: 1, name: null, area: 0, coordinates: corners }], plots: [], beds: [], bedsDrawn: [], layers: [], decor: rows, decorAdopted: true, terrain: { grass: "tender", soil: "loam" } };

				const make = options => new MapSceneDecor({ socle, plan: forest, geometry: new ScenePlanGeometry(forest), parent: new THREE.Group(), gradientMap: null, diameterLabel: null, changed: () => {}, walked: () => {}, ...options });

				const read = options => {

					const decor = make(options);
					const shader = name => ({ uniforms: {}, vertexShader: THREE.ShaderLib[name].vertexShader, fragmentShader: THREE.ShaderLib[name].fragmentShader });
					const toon = shader("toon");
					const depth = shader("depth");

					decor.material.onBeforeCompile(toon);
					decor.depthMaterial.onBeforeCompile(depth);

					const attributes = [];

					for(const e of decor.elements) {
						e.root.traverse(object => {
							if(object.geometry !== undefined && object.geometry.attributes.season !== undefined) {
								attributes.push(["season", "anchor", "position"].map(name => sha(Buffer.from(object.geometry.attributes[name].array.buffer))).join(""));
							}
						});
					}

					const uniforms = [];

					for(let day = 0; day < 366; day += 3) {
						decor.season(new Date(Date.UTC(2026, 0, 1 + day)).toISOString().slice(0, 10), [1, .9, .8]);
						decor.glide(.5);
						uniforms.push(Object.values(decor.seasonUniforms).map(({ value }) => (typeof value === "number") ? value : value.toArray()));
					}

					const result = {
						vertex: toon.vertexShader, fragment: toon.fragmentShader, depthVertex: depth.vertexShader, depthFragment: depth.fragmentShader,
						key: decor.material.customProgramCacheKey() +"|"+ decor.depthMaterial.customProgramCacheKey(),
						attributes: sha(attributes.join("")), uniforms: sha(JSON.stringify(uniforms)), elements: decor.elements.length
					};

					decor.dispose();

					return result;

				};

				const DATES = Array.from({ length: 365 }, (_, day) => new Date(Date.UTC(2026, 0, 1 + day)).toISOString().slice(0, 10));

				// Ce que le nuanceur du plan garde d\'un sommet, un jour après l\'autre : `year[jour]([sorte, retard, rang])`, de 0 à 1. Ses lignes se
				// lisent comme du JavaScript une fois leurs types ôtés
				const shader = () => {
					const decor = make({});
					const compiled = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
					decor.material.onBeforeCompile(compiled);
					const lines = compiled.vertexShader.match(/vDecorLeft = 1\.;[^]*?(?=transformed = anchor)/)[0].replaceAll("float ", "const ") + "}";
					const compute = new Function("season", "decorAutumn", "decorSpring", "abs", "smoothstep", "let vDecorLeft;" + lines + "return vDecorLeft;");
					const smooth = (a, b, x) => { const k = Math.max(0, Math.min(1, (x - a) / (b - a))); return k * k * (3 - 2 * k); };
					const year = DATES.map(date => {
						decor.season(date, [1, 1, 1]);
						decor.glide(0);
						const { decorAutumn: { value: autumn }, decorSpring: { value: spring } } = decor.seasonUniforms;
						return ([x, y, z]) => compute({ x, y, z }, autumn, spring, Math.abs, smooth);
					});
					return { decor, year };
				};

				// Ce qu\'une matière du décor ou du paysage peint au jour de `season()` : `paint(couleur, retard)` sur une feuille, `hedge(couleur)`
				// sur une haie. `placed(x, n)` rend la part de l\'éventail d\'un arbre du paysage. Les lignes du nuanceur se lisent comme du
				// JavaScript, une couleur après l\'autre
				const painter = material => {

					const compiled = { uniforms: {}, vertexShader: THREE.ShaderLib.toon.vertexShader, fragmentShader: THREE.ShaderLib.toon.fragmentShader };
					material.onBeforeCompile(compiled);

					const [, instanced, alone] = compiled.vertexShader.match(/#ifdef USE_INSTANCING\n([^#]*vTone[^#]*)#else\n([^#]*vTone[^#]*)#endif/);
					const branch = kind => compiled.fragmentShader.split("if(abs(vSeason.x - " + kind + ".) < .5) {")[1].split("} else if")[0].replace("if(vDecorLeft <= 0.) discard;", "").replaceAll(/(?:float|vec3) (?=\w+ =)/g, "const ").replaceAll(/dot\(vColor\.rgb, vec3\(([^)]*)\)\)/g, "luma($1)");
					const lines = branch(MapSceneDecor.SEASON_LEAF);
					const brush = new Function("season", "vSeason", "vColor", "diffuseColor", "decorFoliage", "decorAutumn", "vec3", "luma", "mix", "smoothstep", "let vTone;" + alone + lines + "return diffuseColor.rgb;");
					const dye = new Function("diffuseColor", "decorHedge", "vec3", branch(MapSceneDecor.SEASON_HEDGE) + "return diffuseColor.rgb;");
					const hedge = color => color.map((value, k) => dye({ rgb: value }, compiled.uniforms.decorHedge.value.toArray()[k], x => x));
					const smooth = (a, b, x) => { const k = Math.max(0, Math.min(1, (x - a) / (b - a))); return k * k * (3 - 2 * k); };

					const paint = (color, late) => {
						const { decorFoliage, decorAutumn } = compiled.uniforms, [r, g, b] = color;
						return color.map((value, k) => brush(
							{ y: late }, { y: late }, { r, g, b }, { rgb: value }, decorFoliage.value.toArray()[k], decorAutumn.value,
							(...rgb) => rgb[k] ?? rgb[0], (...parts) => parts.reduce((sum, part, i) => sum + part * color[i], 0), (a, b, share) => a + (b - a) * share, smooth
						));
					};

					const vector = values => Object.assign(values, { x: values[0], y: values[1], xy: values.slice(0, 2), zw: values.slice(2) });
					const each = compute => value => Array.isArray(value) ? vector(value.map(compute)) : compute(value);
					const pick = new Function("instanceMatrix", "vec2", "vec4", "times", "dot", "floor", "fract", "sin", "let vTone;" + instanced.replaceAll(/vec[24] (?=\w+ =)/g, "const ").replaceAll(/(instanceMatrix\[3\]\.xz|sin\(.*\)) ([*\/]) ([\d.]+)/g, "times($1, \"$2\", $3)") + "return vTone;");
					const placed = (x, n) => pick(
						[, , , { xz: [x, n] }], (...parts) => vector(parts), (...parts) => vector(parts.flat()), (values, sign, by) => vector(values.map(value => (sign === "/") ? value / by : value * by)),
						(a, b) => a[0] * b[0] + a[1] * b[1], each(Math.floor), each(value => value - Math.floor(value)), each(Math.sin)
					);

					return { compiled, instanced, lines, paint, placed, hedge };

				};

				// Les jours où une feuille ou un fruit change de taille, un sur trois au printemps, qui dure, et un jour de chaque saison
				const CHANGING = DATES.map((date, day) => day).filter(day => day === 10 || (day >= 72 && day <= 128 && day % 3 === 0) || (day >= 174 && day <= 188) || (day >= 292 && day <= 330));

				// Les formes cuites des arbres qui perdent leurs feuilles, dont un plant tire la sienne
				const cooked = () => MapSceneDecor.DECIDUOUS.flatMap(slug => {
					const { forms } = socle.baked.index.models[slug];
					return (forms.length > 0) ? forms.map(form => slug + "@" + form) : [slug];
				});

				// Chaque plant qui perd ses feuilles, tel que le décor le pose, une fois par forme : les numéros des sommets de ses feuilles, de son
				// bois et de chacun de ses fruits, la place `at` et le point de fonte `anchor` d\'un sommet, ce qu\'il en reste un jour, `left`, et
				// sa place ce jour-là, `on`
				const trees = () => {

					const D = MapSceneDecor;
					const { year } = shader();
					const seen = new Set();

					// Chaque plant prend la forme suivante de son essence, et le décor s\'allonge jusqu\'à les avoir toutes posées
					const waiting = Object.fromEntries(D.DECIDUOUS.map(slug => [slug, cooked().filter(form => form.split("@")[0] === slug)]));
					const sown = [], given = new Map();
					const slugs = ({ kit, seed }) => D.KITS[kit].plants(MapSceneCrops.random(seed)).map(({ slug }) => slug);
					const sow = row => {
						sown.push(row);
						slugs(row).forEach((slug, index) => given.set(row.id + "/" + index, waiting[slug]?.shift()?.split("@")[1]));
					};

					rows.forEach(sow);

					for(let seed = 1; seed < 200; seed++) {
						for(const kit of ["arbre", "fruitier", "verger", "chene", "saule", "bouleau"]) {
							if(slugs({ kit, seed }).some(slug => waiting[slug]?.length > 0)) {
								sow({ ...rows[0], id: sown.length + 1, kit, seed });
							}
						}
					}

					const decor = make({ plan: { ...forest, decor: sown }, graine: (e, plant, index) => given.get(e.id + "/" + index) ?? null });

					return decor.elements.flatMap(e => {

						const { position, season, anchor } = e.root.children[0].geometry.attributes;
						const random = MapSceneCrops.random(e.seed);
						const plants = D.KITS[e.kit].plants(random);
						const forms = plants.map((plant, index) => decor.form(e, plant, index, random));
						const vector = attribute => i => new THREE.Vector3().fromBufferAttribute(attribute, i);
						const at = vector(position), pivot = vector(anchor);
						let from = 0;

						return plants.flatMap((plant, k) => {

							const parts = socle.baked.index.models[forms[k]].parts;
							const first = from;
							const fruits = [];

							for(const { name, count } of parts) {
								if(name === "fruit") {
									fruits.push(Array.from({ length: count }, (_, i) => from + i));
								}
								from += count;
							}

							if(D.DECIDUOUS.includes(plant.slug) === false || seen.has(forms[k])) {
								return [];
							}

							seen.add(forms[k]);

							const own = Array.from({ length: from - first }, (_, i) => first + i).filter(i => fruits.flat().includes(i) === false);
							const of = kind => own.filter(i => season.getX(i) === kind);
							const kept = new Map();
							const left = (i, day) => {
								const key = [season.getX(i), season.getY(i), season.getZ(i)], name = key.join() + "/" + day;
								if(kept.has(name) === false) {
									kept.set(name, year[day](key));
								}
								return kept.get(name);
							};

							return [{
								slug: plant.slug, form: forms[k], scale: plant.scale, fruits, leaves: of(D.SEASON_LEAF), wood: of(0), evergreen: of(D.SEASON_HEDGE), at, anchor: pivot, left,
								on: day => i => pivot(i).lerp(at(i), left(i, day))
							}];

						});

					});

				};

				'.$scenario.'
			})().catch(error => {
				process.stderr.write(String(error.stack));
				process.exit(1);
			});
		';

		return $this->evalNode($script) ?? [];

	}

}

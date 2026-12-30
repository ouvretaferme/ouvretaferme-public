<?php
namespace map;

/**
 * Le bétail du paysage (`static/js/sceneHerd.js`, `MapSceneHerd`), joué sous node avec les modèles cuits que la page charge. Tout se lit
 * sur la peau telle que le nuanceur la pose, à partir de la texture des os : un sabot posé ne glisse pas, en marche, en tournant, sur
 * la pente la plus forte et en s'arrêtant, une patte garde sa longueur, une bête tourne en marchant, aucune ne traverse sa voisine ni son
 * petit, deux bêtes d'un troupeau ne font pas le même geste au même moment, une bête s'arrête d'aplomb quand la scène se fige, aucune ne
 * part avant d'être debout, même après un onglet caché, son mufle descend jusqu'à l'herbe et son ventre s'y couche, le genou rond et sans
 * jour dessous.
 *
 * Le décor est un pré en pente écrit dans le scénario, et le hasard suit une graine. Aucune écriture, aucune base ouverte. Où un
 * troupeau peut aller est éprouvé dans `LandscapeScene`.
 *
 * Lancement : dev/test package=map file=Herd
 */
class HerdTest extends \Test {

	/* Le bas de chaque sabot, suivi point par point : il est posé tant qu'il reste à un centimètre de sa hauteur au repos */
	const string STEPS = '
		const steps = herd => {
			const feet = MapSceneHerd.FEET.map(foot => MapSceneHerd.BONES.indexOf(foot + "-sabot")), seen = { slip: 0, steps: 0, walked: 0, buried: 0, held: 4, lift: 0 };
			const down = new Map(herd.beasts.map(b => [b, new Map()])), last = new Map();
			const look = () => herd.beasts.forEach(b => {
				const at = last.get(b) ?? b, skin = drawn(herd, b), from = down.get(b);
				seen.walked += Math.hypot(b.x - at.x, b.n - at.n); last.set(b, { x: b.x, n: b.n });
				if(b.down > 0) { from.clear(); return; }
				let held = 0;
				for(const bone of feet) {
					let low = Infinity;
					for(const [i, rest] of skin.soles(bone)) {
						const p = skin.point(i), up = p[1] - ground(p[0], -p[2]) - rest * b.size, first = from.get(i);
						low = Math.min(low, up);
						if(up > .01) from.delete(i);
						else if(first === undefined) { from.set(i, p); seen.steps++; }
						else seen.slip = Math.max(seen.slip, Math.hypot(p[0] - first[0], p[2] - first[2]));
					}
					held += (low < .01); seen.lift = Math.max(seen.lift, low); seen.buried = Math.max(seen.buried, -low);
				}
				seen.held = Math.min(seen.held, held);
			});
			return { seen, look };
		};
	';

	public function testAHoofOnTheGroundDoesNotSlide(): void {

		// Le tirage des vaches est celui où un talon posé trop tôt se voit le mieux : le veau patine alors de 3 cm, contre 1,9 autrement
		foreach(['mouton' => 7, 'vache' => 61] as $kind => $from) {

			$result = $this->herd(self::STEPS.'
				seed = '.$from.';
				const herd = flock("'.$kind.'"), { seen, look } = steps(herd);
				play(herd, 60, look);
				const free = { ...seen };
				// La scène se fige puis repart, à tout moment d\'une foulée
				for(let i = 0; i < 8; i++) { herd.calm = true; play(herd, 4, look); herd.calm = false; play(herd, 3.3, look); }
				// La photo se prend quand un sabot va toucher le sol, la bête encore à trois foulées du but : la route coupée garde l\'endroit où il
				// se pose. Plus près du but, elle ne se coupe pas
				const landing = b => b.walk !== null && b.walk.gait.steps - b.walk.at > 2.6 && b.feet.some(({ swing }) => swing !== null && swing.k > .97);
				let cut = 0, caught = 0;
				for(let i = 0; i < 20000 && caught < 40; i++) {
					play(herd, .1, undefined, { dt: 1 / 20, blind: true });
					if(herd.beasts.some(landing)) {
						const stop = steps(herd);
						show(herd); stop.look(); caught++;
						herd.calm = true; play(herd, .1, stop.look); herd.calm = false;
						cut = Math.max(cut, stop.seen.slip);
						play(herd, 1.4, undefined, { dt: 1 / 20, blind: true });
					}
				}
				emit({ free, all: seen, cut, caught });
			');

			$this->assertTrue($result['free']['steps'] > 300 and $result['free']['walked'] > 30, $kind.' : le troupeau marche, '.round($result['free']['walked']).' m en '.$result['free']['steps'].' appuis');
			$this->assertTrue($result['free']['slip'] < .02, $kind.' : un sabot posé glisse de '.round($result['free']['slip'] * 100, 2).' cm au plus');
			$this->assertTrue($result['all']['slip'] < .02, $kind.' : arrêté en pleine foulée, de '.round($result['all']['slip'] * 100, 2).' cm au plus');
			$this->assertTrue($result['caught'] === 40 and $result['cut'] < .02, $kind.' : pris en photo '.$result['caught'].' fois quand il se pose, il saute de '.round($result['cut'] * 100, 2).' cm au plus');
			$this->assertTrue($result['all']['buried'] < .01, $kind.' : un sabot s\'enfonce de '.round($result['all']['buried'] * 100, 1).' cm au plus dans la pente');
			$this->assertTrue($result['free']['held'] >= 2, $kind.' : au pas, deux pieds au moins portent la bête, '.$result['free']['held'].' au plus bas');
			$this->assertTrue($result['free']['lift'] > .05, $kind.' : le sabot se lève pour avancer, de '.round($result['free']['lift'] * 100).' cm au plus');

		}

	}

	/**
	 * Le pré le plus raide où la scène laisse aller une bête (`MapSceneLandscape.STEEP`), qui monte vers l'est puis vers le sud. Un sabot y
	 * suivait la pente du corps et non celle du sol sous lui : il entrait dans l'herbe et glissait de plus de quatre centimètres.
	 */
	public function testAHoofHoldsOnTheSteepestSlope(): void {

		foreach(['vers l\'est' => 'steepest * x', 'vers le sud' => '-steepest * n'] as $way => $relief) {

			foreach(['mouton', 'vache'] as $kind) {

				$result = $this->herd(self::STEPS.'
					relief = (x, n) => '.$relief.';
					const herd = flock("'.$kind.'"), { seen, look } = steps(herd);
					play(herd, 60, look);
					emit(seen);
				');

				$this->assertTrue($result['steps'] > 300 and $result['walked'] > 30, $kind.', '.$way.' : le troupeau marche, '.round($result['walked']).' m en '.$result['steps'].' appuis');
				$this->assertTrue($result['slip'] < .02, $kind.', '.$way.' : un sabot posé glisse de '.round($result['slip'] * 100, 2).' cm au plus');
				$this->assertTrue($result['buried'] < .01, $kind.', '.$way.' : un sabot s\'enfonce de '.round($result['buried'] * 100, 1).' cm au plus');
				$this->assertTrue($result['held'] >= 2, $kind.', '.$way.' : au pas, deux pieds au moins portent la bête, '.$result['held'].' au plus bas');

			}

		}

	}

	/**
	 * Un sabot tenu au sol ne vaut rien si la patte s'allonge ou se détache du corps pour le joindre.
	 */
	public function testALegKeepsItsLength(): void {

		$result = $this->herd('
			const stretched = kind => {
				const herd = flock(kind);
				let long = 0, bent = 9, loose = 0;
				play(herd, 45, () => herd.beasts.filter(b => b.down === 0).forEach(b => {
					const { joint } = drawn(herd, b);
					for(const foot of MapSceneHerd.FEET) {
						const [hip, knee, ankle] = MapSceneHerd.LIMB.map(part => joint(foot + "-" + part)), rest = MapSceneHerd.LIMB.map(part => herd.kinds[b.kind].near.pivots[foot + "-" + part]);
						const part = (a, b, c, d) => far(a, b) / far(c, d);
						long = Math.max(long, part(hip, knee, rest[0], rest[1]) / b.size, part(knee, ankle, rest[1], rest[2]) / b.size);
						bent = Math.min(bent, far(hip, ankle) / b.size / (far(rest[0], rest[1]) + far(rest[1], rest[2])));
						loose = Math.max(loose, Math.abs(joint(foot + "-haut", foot.startsWith("avant") ? "poitrail" : "bassin")[1] - hip[1]) / b.size);
					}
				}));
				return { long, bent, loose };
			};
			emit({ mouton: stretched("mouton"), vache: stretched("vache") });
		');

		$this->assertEquals(2, count($result));
		foreach($result as $kind => $leg) {
			$this->assertTrue($leg['long'] < 1.03, $kind.' : un os de patte s\'allonge de '.round(100 * ($leg['long'] - 1), 1).' % au plus');
			$this->assertTrue($leg['bent'] < .92, $kind.' : la patte se plie en avançant, jusqu\'à '.round(100 * $leg['bent']).' % de sa longueur');
			$this->assertTrue($leg['loose'] < .02, $kind.' : la hanche et l\'épaule restent à leur hauteur dans le corps, à '.round(100 * $leg['loose'], 1).' cm près');
		}

	}

	public function testABeastTurnsWhileItWalks(): void {

		$result = $this->herd('
			const turning = kind => {
				const herd = flock(kind), last = new Map(), turned = new Map(herd.beasts.map(b => [b, 0]));
				let spin = 0, rush = 0;
				play(herd, 300, dt => herd.beasts.forEach(b => {
					const was = last.get(b);
					if(was !== undefined) {
						const speed = Math.hypot(b.x - was.x, b.n - was.n) / dt, turn = Math.abs(b.t - was.t) / dt;
						if(speed < .05) spin = Math.max(spin, turn);
						if(was.speed !== undefined) rush = Math.max(rush, Math.abs(speed - was.speed) / dt);
						turned.set(b, turned.get(b) + turn * dt);
						last.set(b, { x: b.x, n: b.n, t: b.t, speed });
					} else last.set(b, { x: b.x, n: b.n, t: b.t });
				}), { blind: true });
				return { spin, rush, turned: Math.max(...turned.values()) };
			};
			emit({ mouton: turning("mouton"), vache: turning("vache") });
		');

		$this->assertEquals(2, count($result));
		foreach($result as $kind => $turn) {
			$this->assertTrue($turn['turned'] > M_PI, $kind.' : une bête change de cap, de '.round(rad2deg($turn['turned'])).'° en cinq minutes');
			$this->assertTrue($turn['spin'] < .12, $kind.' : à l\'arrêt, elle pivote de '.round(rad2deg($turn['spin']), 1).'° par seconde au plus');
			$this->assertTrue($turn['rush'] < 4, $kind.' : sa vitesse change de '.round($turn['rush'], 1).' m/s par seconde au plus, elle part et s\'arrête sans à-coup');
		}

	}

	/**
	 * Un geste qui commence reprend la pose où l'autre l'a laissée : ni la tête, ni un pied ne saute d'une image à l'autre, même quand la scène se fige.
	 */
	public function testAPoseNeverJumps(): void {

		$result = $this->herd('
			const jumps = kind => {
				const herd = flock(kind), last = new Map(), bones = ["poitrail", "nuque", "tete", ...MapSceneHerd.FEET.map(foot => foot + "-sabot")], out = Object.fromEntries(bones.map(bone => [bone, 0])), acts = new Set();
				let drop = 0, jolt = 0;
				const look = () => herd.beasts.forEach(b => {
					const { joint } = drawn(herd, b), now = bones.map(bone => joint(bone)), was = last.get(b);
					acts.add(b.act);
					if(was !== undefined) bones.forEach((bone, i) => { out[bone] = Math.max(out[bone], far(now[i], was[i]) / b.size); if(i > 2 && b.down === 0) drop = Math.max(drop, Math.abs(now[i][1] - was[i][1]) / b.size); });
					// Le corps monte et descend avec le sol qu\'il suit : ce qui reste est un à-coup
					if(was !== undefined && b.down === 0) jolt = Math.max(jolt, Math.abs(now[0][1] - was[0][1] - ground(now[0][0], -now[0][2]) + ground(was[0][0], -was[0][2])) / b.size);
					last.set(b, now);
				});
				play(herd, 60, look, { dt: 1 / 30 });
				// La scène se fige et repart, au milieu d\'une foulée comme à l\'arrêt
				for(let i = 0; i < 8; i++) { herd.calm = i % 2 === 0; play(herd, 3.7, look, { dt: 1 / 30 }); }
				return { out, drop, jolt, acts: [...acts].sort() };
			};
			emit({ mouton: jumps("mouton"), vache: jumps("vache") });
		');

		$this->assertEquals(2, count($result));
		foreach($result as $kind => $pose) {
			$this->assertTrue($pose['drop'] < .06, $kind.' : un sabot monte ou descend de '.round(100 * $pose['drop'], 1).' cm au plus en un trentième de seconde');
			$this->assertTrue($pose['jolt'] < .03, $kind.' : le corps monte ou descend de '.round(100 * $pose['jolt'], 1).' cm au plus en un trentième de seconde');
			$this->assertEquals(['graze', 'lie', 'walk', 'watch'], $pose['acts'], $kind.' : chaque geste est vu');
			foreach($pose['out'] as $bone => $jump) {
				$this->assertTrue($jump < (str_ends_with($bone, 'sabot') ? .2 : .08), $kind.' : '.$bone.' bouge de '.round(100 * $jump, 1).' cm au plus en un trentième de seconde');
			}
		}

	}

	/**
	 * L'écart se lit d'une peau à l'autre : deux centres à deux mètres laissent une encolure passer dans un flanc.
	 */
	public function testTwoBodiesNeverTouch(): void {

		$seeds = [61, 91];
		$result = $this->herd('
			// Un troupeau serré comme la scène le pose, chaque petit contre sa mère. Deux bêtes arrêtées gardent l\'écart qu\'elles avaient
			const passing = (kind, from) => {
				seed = from;
				const herd = flock(kind, { gap: 1, near: .52 }), clear = { alone: 9, family: 9 }, longest = { mouton: 2.4, vache: 4 }[kind];
				let went = 0, look = 0;
				play(herd, 150, () => {
					const skins = new Map(), skin = b => { if(skins.has(b) === false) { const all = drawn(herd, b); skins.set(b, all.body().map(i => all.point(i))); } return skins.get(b); }, first = (look++ === 0);
					herd.beasts.forEach((b, i) => {
						went += (b.walk !== null);
						herd.beasts.slice(i + 1).forEach(o => {
							if(Math.hypot(b.x - o.x, b.n - o.n) > longest || (first === false && b.walk === null && o.walk === null)) return;
							const who = (b.mother === o || o.mother === b) ? "family" : "alone";
							for(const p of skin(b)) for(const q of skin(o)) clear[who] = Math.min(clear[who], far(p, q));
						});
					});
				}, { dt: 1 / 4 });
				return { ...clear, went };
			};
			const seeds = '.json_encode($seeds).';
			emit(Object.fromEntries(["mouton", "vache"].flatMap(kind => seeds.map(from => [kind + ", troupeau " + from, passing(kind, from)]))));
		');

		$this->assertEquals(4, count($result));
		foreach($result as $kind => $clear) {
			$this->assertTrue($clear['went'] > 500, $kind.' : le troupeau marche');
			$this->assertTrue($clear['alone'] > .3, $kind.' : deux bêtes passent à '.round(100 * $clear['alone']).' cm l\'une de l\'autre au plus près');
			$this->assertTrue($clear['family'] > .2, $kind.' : un petit et sa mère à '.round(100 * $clear['family']).' cm');
		}

	}

	public function testTwoBeastsNeverMakeTheSameGestureAtOnce(): void {

		$result = $this->herd('
			const herd = flock("mouton", { troops: 2 }), starts = new Map(), last = new Map();
			play(herd, 900, () => herd.beasts.forEach(b => {
				const was = last.get(b) ?? { act: b.act, ear: b.ear, tail: b.tail };
				const began = [
					b.act !== was.act && { lie: "se couche", watch: was.act === "lie" ? "se lève" : "lève la tête", walk: "part" }[b.act],
					b.ear !== was.ear && "bouge une oreille",
					b.tail !== was.tail && "bat de la queue"
				].filter(Boolean);
				began.forEach(name => { const troop = herd.beasts.findIndex(o => o.troop === b.troop), key = troop + ":" + name; starts.set(key, [...starts.get(key) ?? [], clock.now]); });
				last.set(b, { act: b.act, ear: b.ear, tail: b.tail });
			}), { dt: 1 / 20, blind: true });
			emit(Object.fromEntries([...starts].map(([key, times]) => [key, { times: times.length, gap: Math.min(...times.slice(1).map((t, i) => t - times[i])) }])));
		');

		$gestures = array_unique(array_map(fn($key) => explode(':', $key)[1], array_keys($result)));
		sort($gestures);
		$this->assertEquals(['bat de la queue', 'bouge une oreille', 'lève la tête', 'part', 'se couche', 'se lève'], $gestures, 'en un quart d\'heure, le troupeau fait tous ses gestes');

		foreach($result as $key => $gesture) {
			$this->assertTrue($gesture['gap'] === NULL or $gesture['gap'] > .8, 'troupeau '.$key.', '.$gesture['times'].' fois, deux bêtes à '.round($gesture['gap'] ?? 0, 2).' s l\'une de l\'autre au plus près');
		}

	}

	/**
	 * Le mode photo figeait une patte en l'air.
	 */
	public function testABeastStopsUprightWhenTheSceneFreezes(): void {

		$result = $this->herd(self::STEPS.'
			const frozen = kind => {
				const herd = flock(kind), out = { caught: 0, raised: 0, moved: 0, went: 0, again: 0 }, up = b => b.down > 0 ? 0 : Math.max(...drawn(herd, b).feet());
				for(let i = 0; i < 30; i++) {
					play(herd, 6.1, undefined, { blind: true }); show(herd);
					out.caught += herd.beasts.filter(b => up(b) > .02).length;
					const from = herd.beasts.map(b => [b.x, b.n]);
					herd.calm = true;
					// Deux foulées et demie de vache : celle où elle se trouve, le pied levé qu\'elle repose, puis celle où elle ralentit
					play(herd, 5, undefined, { blind: true }); show(herd);
					out.raised = Math.max(out.raised, ...herd.beasts.map(up));
					out.went = Math.max(out.went, ...herd.beasts.map((b, i) => Math.hypot(b.x - from[i][0], b.n - from[i][1])));
					const still = herd.beasts.map(b => [b.x, b.n, b.t]);
					play(herd, 3, undefined, { blind: true });
					out.moved = Math.max(out.moved, ...herd.beasts.map((b, i) => Math.hypot(b.x - still[i][0], b.n - still[i][1], b.t - still[i][2])));
					herd.calm = false;
				}
				play(herd, 30, undefined, { blind: true }); out.again = herd.beasts.filter(b => b.walk !== null).length;
				return out;
			};
			emit({ mouton: frozen("mouton"), vache: frozen("vache") });
		');

		$this->assertEquals(2, count($result));
		foreach($result as $kind => $stop) {
			$this->assertTrue($stop['caught'] > 10, $kind.' : la scène se fige sur des pattes levées, '.$stop['caught'].' en trente arrêts');
			$this->assertTrue($stop['raised'] < .01, $kind.' : cinq secondes plus tard, un sabot est à '.round(100 * $stop['raised'], 1).' cm du sol au plus');
			$this->assertTrue($stop['went'] < 3.5, $kind.' : elle finit son pas, et fait '.round($stop['went'], 2).' m au plus');
			$this->assertEquals(0, $stop['moved'], $kind.' : puis elle ne bouge plus de place');
			$this->assertTrue($stop['again'] > 0, $kind.' : elle repart avec la scène');
		}

	}

	/**
	 * L'heure saute quand un onglet revient, quand une page tourne à trois images par seconde ou quand une photo a duré : une bête à demi
	 * levée partait et glissait sur le ventre, et la moitié du troupeau partait d'un coup.
	 */
	public function testABeastNeverTravelsLyingDown(): void {

		$result = $this->herd('
			const leaping = kind => {
				const seen = { dragged: 0, together: 0, rising: 0, went: 0 }, half = b => b.down > 0 && b.down < 1 && b.act !== "lie";
				// Les mètres faits par une bête qui n\'est pas debout, et le plus de départs à une même image
				const watch = herd => {
					let last = herd.beasts.map(({ x, n, walk }) => ({ x, n, walk }));
					return () => {
						const moved = herd.beasts.map((b, i) => Math.hypot(b.x - last[i].x, b.n - last[i].n));
						herd.beasts.forEach((b, i) => { seen.went += moved[i]; if(b.down > 0) seen.dragged += moved[i]; });
						seen.rising += herd.beasts.filter(half).length;
						seen.together = Math.max(seen.together, herd.beasts.filter((b, i) => last[i].walk === null && b.walk !== null).length);
						last = herd.beasts.map(({ x, n, walk }) => ({ x, n, walk }));
					};
				};

				for(const rate of [5, 4, 3]) { const herd = flock(kind, { troops: 2 }); play(herd, 200, watch(herd), { dt: 1 / rate, blind: true }); }

				for(const hidden of [12, 30, 60]) {
					const herd = flock(kind, { troops: 2 });
					for(let i = 0; i < 6000 && herd.beasts.some(half) === false; i++) play(herd, 1 / 20, undefined, { dt: 1 / 20, blind: true });
					const look = watch(herd);
					clock.now += hidden;
					play(herd, 6, look, { dt: 1 / 30, blind: true });
				}

				for(const before of [21, 47]) {
					const herd = flock(kind, { troops: 2 });
					play(herd, before, undefined, { dt: 1 / 20, blind: true });
					const look = watch(herd);
					herd.calm = true; play(herd, 30, look, { dt: 1 / 30, blind: true });
					herd.calm = false; play(herd, 6, look, { dt: 1 / 30, blind: true });
				}

				// Même quand l\'heure de son prochain geste est déjà passée
				const herd = flock(kind, { troops: 2 }), look = watch(herd);
				play(herd, 100, () => { look(); herd.beasts.filter(half).forEach(b => { b.until = 0; }); }, { dt: 1 / 20, blind: true });

				return seen;
			};
			emit({ mouton: leaping("mouton"), vache: leaping("vache") });
		');

		$this->assertEquals(2, count($result));
		foreach($result as $kind => $seen) {
			$this->assertTrue($seen['rising'] > 500 and $seen['went'] > 200, $kind.' : des bêtes se lèvent, et le troupeau fait '.round($seen['went']).' m');
			$this->assertEquals(0, $seen['dragged'], $kind.' : une bête qui n\'est pas debout ne change pas de place');
			$this->assertTrue($seen['together'] <= 4, $kind.' : '.$seen['together'].' bêtes sur vingt-quatre partent au plus à la même image');
		}

	}

	public function testAHerdWithFewerAnimationsHoldsStill(): void {

		$result = $this->herd('
			const herd = flock("mouton", { still: true }), poses = [0, 1, 60].map(sec => { herd.frame(sec); return [...herd.kinds.mouton.data, ...herd.kinds.agneau.data]; });
			const heads = herd.beasts.map(b => { const skin = drawn(herd, b), p = skin.joint("tete"); return (p[1] - ground(p[0], -p[2])) / b.size; });
			const feet = herd.beasts.filter(b => b.down === 0).flatMap(b => drawn(herd, b).feet());
			emit({ same: poses.every(pose => pose.every((v, i) => v === poses[0][i])), filled: poses[0].filter(v => v !== 0).length, heads: Math.max(...heads) - Math.min(...heads), feet: [feet.length, Math.max(...feet)] });
		');

		$this->assertTrue($result['filled'] > 1000, 'le troupeau est posé');
		$this->assertTrue($result['same'], 'une minute plus tard, rien n\'a bougé');
		$this->assertTrue($result['heads'] > .3, 'des têtes hautes et des têtes dans l\'herbe, à '.round($result['heads'], 2).' m d\'écart');
		$this->assertTrue($result['feet'][0] > 20 and $result['feet'][1] < .01, 'chaque sabot des bêtes debout au sol, le plus haut à '.round(100 * $result['feet'][1], 1).' cm');

	}

	/**
	 * Le mufle s'arrêtait au-dessus de l'herbe, ou y entrait, selon la pente.
	 */
	public function testAMuzzleReachesTheGrassWithoutEnteringIt(): void {

		$result = $this->herd('
			const grazing = kind => {
				const herd = flock(kind), out = { low: 9, high: -9, raised: 0, bites: 0 };
				play(herd, 120, () => herd.beasts.filter(b => b.down === 0).forEach(b => {
					const skin = drawn(herd, b), low = Math.min(...skin.near("tete", herd.kinds[b.kind].near.anchors.mufle, .16).map(i => skin.point(i)).map(p => p[1] - ground(p[0], -p[2])));
					if(b.act === "graze" && b.walk === null && b.graze > .97 && b.graze < 1.03) { out.low = Math.min(out.low, low); out.high = Math.max(out.high, low); out.bites++; }
					out.raised = Math.max(out.raised, low);
				}), { dt: 1 / 20 });
				return out;
			};
			emit({ mouton: grazing("mouton"), vache: grazing("vache") });
		');

		$this->assertEquals(2, count($result));
		foreach($result as $kind => $muzzle) {
			$this->assertTrue($muzzle['bites'] > 500, $kind.' : le troupeau broute');
			$this->assertTrue($muzzle['low'] > -.07 and $muzzle['high'] < .11, $kind.' : le mufle qui broute est entre '.round(100 * $muzzle['low'], 1).' et '.round(100 * $muzzle['high'], 1).' cm du sol');
			$this->assertTrue($muzzle['raised'] > .6, $kind.' : la tête se lève, le mufle jusqu\'à '.round(100 * $muzzle['raised']).' cm');
		}

	}

	public function testABeastLiesDownInTheGrass(): void {

		$result = $this->herd('
			const lying = kind => {
				const herd = flock(kind), out = { lying: 0, low: 9, high: -9, standing: 9 };
				for(let i = 0; i < 60; i++) { play(herd, 10, undefined, { dt: 1 / 20, blind: true }); show(herd); herd.beasts.forEach(b => {
					if(b.down > 0 && b.down < 1) return;
					const skin = drawn(herd, b), low = Math.min(...skin.trunk().map(i => skin.point(i)).map(p => p[1] - ground(p[0], -p[2])));
					if(b.down === 1) { out.lying++; out.low = Math.min(out.low, low); out.high = Math.max(out.high, low); }
					else if(b.walk === null) out.standing = Math.min(out.standing, low / b.size);
				}); }
				return out;
			};
			emit({ mouton: lying("mouton"), vache: lying("vache") });
		');

		$this->assertEquals(2, count($result));
		foreach($result as $kind => $belly) {
			$this->assertTrue($belly['lying'] > 100, $kind.' : des bêtes se couchent');
			$this->assertTrue($belly['low'] > -.05 and $belly['high'] < .03, $kind.' : couchée, le bas du ventre est entre '.round(100 * $belly['low'], 1).' et '.round(100 * $belly['high'], 1).' cm du sol');
			$this->assertTrue($belly['standing'] > .2, $kind.' : debout, il en est à '.round(100 * $belly['standing']).' cm au moins');
		}

	}

	/**
	 * Si la laine des cuisses suivait la patte repliée, la croupe resterait dressée, et l'on verrait le jour entre les jarrets et le ventre, dont
	 * le point le plus bas touche pourtant l'herbe. Le jour se lit de profil, de la première à la dernière patte.
	 */
	public function testNoDaylightShowsUnderALyingSheep(): void {

		$result = $this->herd('
			relief = () => 0;
			const STEP = .004, out = { mouton: [], agneau: [] };
			// Le plus haut jour sous une bête : dans chaque colonne de sa silhouette, ce que ni la laine ni une patte ne cache
			const daylight = (herd, b) => {
				const { index, attributes: { position, herdBone } } = herd.kinds[b.kind].meshes.near.geometry, skin = drawn(herd, b), { cos, sin, min, max, ceil } = Math;
				const flat = Array.from({ length: position.count }, (_, i) => { const [x, y, z] = skin.point(i); return [((x - b.x) * cos(b.t) - (z + b.n) * sin(b.t)) / STEP, y / STEP]; });
				const hidden = new Set(), legs = flat.filter((_, i) => /-(bas|sabot)$/.test(MapSceneHerd.BONES[herdBone.getX(i)])).map(([x]) => x);
				for(let t = 0; t < index.count; t += 3) {
					const [[ax, ay], [bx, by], [cx, cy]] = [0, 1, 2].map(k => flat[index.getX(t + k)]), area = (bx - ax) * (cy - ay) - (cx - ax) * (by - ay);
					if(Math.abs(area) < 1e-4) continue;
					for(let x = ceil(min(ax, bx, cx)); x <= max(ax, bx, cx); x++) for(let y = max(1, ceil(min(ay, by, cy))); y <= max(ay, by, cy); y++) {
						const u = ((x - ax) * (cy - ay) - (cx - ax) * (y - ay)) / area, v = ((bx - ax) * (y - ay) - (x - ax) * (by - ay)) / area;
						if(u > -1e-6 && v > -1e-6 && u + v < 1 + 1e-6) hidden.add(x + "," + y);
					}
				}
				let most = 0;
				for(let x = ceil(min(...legs)); x <= max(...legs); x++) { let open = 0; for(let y = 1; y < .3 * b.size / STEP; y++) open += (hidden.has(x + "," + y) === false); most = max(most, open * STEP); }
				return most;
			};
			const herd = flock("mouton", { troops: 2 });
			herd.beasts.forEach(b => Object.assign(b, { act: "lie", until: 1e9 }));
			play(herd, 6, undefined, { dt: 1 / 20, blind: true });
			show(herd);
			herd.beasts.filter(b => b.down === 1).forEach(b => out[b.kind].push([daylight(herd, b), Math.sin(b.seed) > 0]));
			emit(out);
		');

		foreach(['mouton' => 18, 'agneau' => 6] as $kind => $beasts) {
			$this->assertEquals($beasts, count($result[$kind]), $kind.' : tout le troupeau est couché');
			$this->assertEquals(2, count(array_unique(array_column($result[$kind], 1))), $kind.' : des bêtes couchées sur chaque hanche');
			$this->assertTrue(max(array_column($result[$kind], 0)) < .025, $kind.' : '.round(100 * max(array_column($result[$kind], 0)), 1).' cm de jour au plus sous une bête couchée');
		}

	}

	/**
	 * Un genou replié de cent trente degrés sur une seule arête finit en pointe plate. L'angle se lit de profil, sur le contour de la peau autour
	 * du genou, devant son os, des premiers temps du coucher à la bête couchée.
	 */
	public function testAFoldedKneeIsRound(): void {

		$result = $this->herd('
			relief = () => 0;
			const herd = flock("mouton", { troops: 2 }), turn = (o, a, b) => (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0]);
			const half = points => points.reduce((kept, p) => { while(kept.length > 1 && turn(kept.at(-2), kept.at(-1), p) <= 1e-9) kept.pop(); kept.push(p); return kept; }, []).slice(0, -1);
			const hull = points => { const sorted = [...points].sort((p, q) => p[0] - q[0] || p[1] - q[1]); return [...half(sorted), ...half(sorted.reverse())]; };
			// Le coin le plus fermé du contour, devant le genou
			const sharpest = (b, foot) => {
				const { near: { pivots }, meshes } = herd.kinds[b.kind], { position } = meshes.near.geometry.attributes, skin = drawn(herd, b), name = foot + "-bas";
				const side = ([x, y, z]) => [((x - b.x) * Math.cos(b.t) - (z + b.n) * Math.sin(b.t)) / b.size, y / b.size], [knee] = side(skin.joint(name));
				const edge = hull(Array.from({ length: position.count }, (_, i) => i).filter(i => far([position.getX(i), position.getY(i), position.getZ(i)], pivots[name]) < .1 * pivots.tete[1]).map(i => side(skin.point(i))));
				return Math.min(...edge.flatMap((p, i) => { const [u, v] = [edge.at(i - 1), edge[(i + 1) % edge.length]].map(q => [q[0] - p[0], q[1] - p[1]]); return p[0] - knee > .01 ? [Math.acos((u[0] * v[0] + u[1] * v[1]) / Math.hypot(...u) / Math.hypot(...v))] : []; }));
			};
			herd.beasts.forEach(b => Object.assign(b, { act: "lie", until: 1e9, down: 0, front: 0, rear: 0 }));
			const sheep = herd.beasts.filter(b => b.kind === "mouton"), out = [];
			for(const sec of [1, 1.4, 2, 4]) { while(clock.now < sec) herd.frame(clock.now += 1 / 30); out.push([sheep[0].front, ...sheep.flatMap(b => ["avant-gauche", "avant-droite"].map(foot => sharpest(b, foot)))]); }
			emit(out);
		');

		$this->assertEquals(4, count($result));
		foreach($result as [0 => $fold, 1 => $first]) {
			$this->assertTrue($fold > .5 and $first > 0, 'le genou est replié à '.round(100 * $fold).' %');
		}
		foreach($result as $angles) {
			$fold = array_shift($angles);
			$this->assertEquals(36, count($angles), 'deux genoux par mouton');
			$this->assertTrue(min($angles) > deg2rad(100), 'replié à '.round(100 * $fold).' %, le coin le plus fermé d\'un genou fait '.round(rad2deg(min($angles))).'°');
		}

	}

	/**
	 * Le haut des pattes est de la peau du modèle, que le nuanceur couvre de laine jusqu'à `hem` : sans lui, un mouton a les cuisses nues. Ses
	 * trois lignes, le bord, la matière et la couleur, se jouent ici sur les sommets du modèle.
	 */
	public function testTheWoolCoversTheThighs(): void {

		$result = $this->herd('
			const herd = flock("mouton"), out = {};
			for(const kind of ["mouton", "agneau"]) {
				const { near: { pivots, bones, tones, positions }, meshes } = herd.kinds[kind], shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <color_fragment>" };
				meshes.near.material.onBeforeCompile(shader);
				// Le bruit qui brouille le bord est à sa moyenne, et une couleur va de la peau, 0, à la laine, 1
				const [, hem, worn, color] = shader.fragmentShader.match(/float hem = (.*);\s*(if\(hem .*;)[^]*?(if\(hem .*herdColor = .*;)/), { herdHem, herdTall } = shader.uniforms;
				const paint = new Function("vTone", "vRest", "herdHem", "herdTall", "smoothstep", "herdNoise", "mix", "let tone = vTone, herdColor = 1; const vHide = { rgb: 0 }, hem = " + hem + "; " + worn + color + " return tone === 0 && herdColor > .5;");
				const woolly = y => paint(1, { y }, herdHem.value, herdTall.value, (a, b, x) => { const k = Math.max(0, Math.min(1, (x - a) / (b - a))); return k * k * (3 - 2 * k); }, () => .5, (a, b, k) => a + (b - a) * k);
				const thighs = bones.flatMap((bone, i) => /^arriere-.*-haut$/.test(bone) && tones[i] === 1 ? [positions[i * 3 + 1]] : []);
				out[kind] = { corners: thighs.length, covered: thighs.filter(woolly).length, hock: woolly(pivots["arriere-gauche-bas"][1]) };
			}
			emit(out);
		');

		$this->assertEquals(2, count($result));
		foreach($result as $kind => $thigh) {
			$this->assertTrue($thigh['corners'] > 50, $kind.' : les cuisses ont '.$thigh['corners'].' sommets de peau');
			$this->assertTrue($thigh['covered'] > .5 * $thigh['corners'], $kind.' : la laine en couvre '.$thigh['covered']);
			$this->assertFalse($thigh['hock'], $kind.' : elle s\'arrête au-dessus du jarret');
		}

	}

	/**
	 * `ModelSentinel` compte les triangles d'un modèle cuit, et la peau en ajoute à un genou : le plafond vaut pour ce qui se dessine.
	 */
	public function testADrawnSkinKeepsToTheCeilingOfItsModel(): void {

		$result = $this->herd('
			const counts = kind => Object.entries(flock(kind).kinds).map(([name, { meshes }]) => [name, [meshes.near, meshes.far].map(({ geometry: { index } }) => index.count / 3)]);
			emit(Object.fromEntries(["vache", "mouton"].flatMap(counts)));
		');

		$this->assertEquals(['vache', 'veau', 'mouton', 'agneau'], array_keys($result));
		foreach($result as $kind => [$near, $far]) {
			$this->assertTrue($near > $far and $near <= ModelSentinelTest::NEAR, $kind.' : '.$near.' triangles dessinés de près, pour '.ModelSentinelTest::NEAR);
			$this->assertTrue($far > 0 and $far <= ModelSentinelTest::FAR, $kind.' : '.$far.' triangles dessinés de loin, pour '.ModelSentinelTest::FAR);
		}

	}

	/**
	 * Un troupeau coute deux appels de dessin par modèle, et son modèle léger dès qu'il est petit à l'écran.
	 */
	public function testAFarHerdIsDrawnWithItsLightModel(): void {

		$result = $this->herd('
			const herd = flock("vache"), { meshes, beasts } = herd.kinds.vache, triangles = mesh => mesh.geometry.index.count / 3;
			const view = (pixels, seen) => { herd.frame(clock.now += .1, pixels, seen); return Object.values(meshes).filter(mesh => mesh.visible).map(mesh => [triangles(mesh), mesh.geometry.instanceCount]); };
			emit({ close: view(60), away: view(6), half: view(60, b => b.x > beasts[0].x), none: view(60, () => false), beasts: beasts.length, east: beasts.filter(b => b.x > beasts[0].x).length });
		');

		$this->assertEquals([[892, $result['beasts']], [249, $result['beasts']]], $result['close'], 'de près, la vache entière et son ombre');
		$this->assertEquals([[249, $result['beasts']], [249, $result['beasts']]], $result['away'], 'de loin, le modèle léger pour l\'une et l\'autre');
		$this->assertTrue($result['east'] > 0 and $result['east'] < $result['beasts'], 'une partie du troupeau est hors de la vue');
		$this->assertEquals([[892, $result['east']], [249, $result['east']]], $result['half'], 'seules les bêtes de la vue se dessinent');
		$this->assertEquals([], $result['none'], 'une vue sans bête ne dessine rien');

	}

	/**
	 * Le relief de la peau s'éteint avant le modèle léger, qui n'en a pas : la laine ne s'efface pas d'un coup quand l'un remplace l'autre. Elle
	 * le garde jusque-là, et ses mèches ne tiennent qu'à la taille d'un pixel, la même sur les deux modèles.
	 */
	public function testTheReliefFadesBeforeTheLightModel(): void {

		$result = $this->herd('
			const herd = flock("mouton"), { NEAR } = MapSceneHerd, plain = pixels => { herd.frame(clock.now += .1, pixels); return herd.plain.value; };
			const { near, far: light } = herd.kinds.mouton.meshes, list = ({ geometry: { attributes } }, name) => attributes[name], tones = list(near, "herdTone");
			// L\'écart entre les normales de deux sommets voisins de la laine : de près, puis fondue
			const { index } = near.geometry, bumps = name => { const n = list(near, name); let sum = 0, count = 0; for(let i = 0; i < index.count; i += 3) { const [a, b] = [index.getX(i), index.getX(i + 1)]; if(tones.getX(a) === 0) { sum += Math.hypot(n.getX(a) - n.getX(b), n.getY(a) - n.getY(b), n.getZ(a) - n.getZ(b)); count++; } } return sum / count; };
			const shader = { uniforms: {}, vertexShader: "", fragmentShader: "#include <color_fragment>\n#include <normal_fragment_maps>" };
			near.material.onBeforeCompile(shader);
			const text = shader.fragmentShader, locks = new Function("tone", "vHide", "fine", "herdFar", "smoothstep", "return " + text.match(/float locks = (.*);/)[1]);
			// La force des mèches d\'une bête vue de face : `fine` est ce qu\'un pixel avance sur sa peau
			const strand = pixels => locks(0, { a: 1 }, Math.SQRT2 / pixels / 1.35, plain(pixels), (a, b, x) => { const k = Math.max(0, Math.min(1, (x - a) / (b - a))); return k * k * (3 - 2 * k); });
			const long = [near, light].flatMap(mesh => { const n = list(mesh, "herdPlain"); return Array.from({ length: n.count }, (_, i) => Math.hypot(n.getX(i), n.getY(i), n.getZ(i))); });
			emit({ close: plain(80), wool: plain(22), half: plain((MapSceneHerd.PLAIN + NEAR) / 2), locks: [60, 22, NEAR].map(strand), same: near.material === light.material, uses: text.match(/locks \\* (-herdCurl\\.w|\\.55)/g)?.length, distance: text.includes("herdFar"), edge: plain(NEAR), light: plain(NEAR - .001), away: plain(4), own: bumps("normal"), faded: bumps("herdPlain"), short: Math.min(...long), long: Math.max(...long) });
		');

		$this->assertEquals(0, $result['close'], 'de près, tout le relief');
		$this->assertEquals(0, $result['wool'], 'à vingt-deux pixels par mètre, encore tout le relief');
		$this->assertTrue($result['half'] > .2 and $result['half'] < .8, 'à mi-chemin, une part du relief');
		$this->assertEquals([1, 1, 1], [$result['edge'], $result['light'], $result['away']], 'plus aucun relief au passage du modèle léger, ni plus loin');

		[$close, $wool, $edge] = $result['locks'];
		$this->assertTrue($close > .99 and $wool > .5, 'à vingt-deux pixels par mètre, les mèches gardent '.round(100 * $wool).' % de leur force');
		$this->assertTrue($edge > 0 and $edge < $wool, 'elles pâlissent sans disparaitre au passage du modèle léger, à '.round(100 * $edge).' %');
		$this->assertTrue($result['same'], 'les deux modèles ont les mêmes mèches');
		$this->assertEquals(2, $result['uses'], 'la même force règle la teinte des mèches et leur pente');
		$this->assertFalse($result['distance'], 'la distance qui fond le relief n\'efface pas les mèches');

		$this->assertTrue($result['faded'] < .8 * $result['own'], 'fondue, la laine a '.round(100 * $result['faded'] / $result['own']).' % de ses bosses');
		$this->assertTrue($result['short'] > .99 and $result['long'] < 1.01, 'une normale fondue garde sa longueur');

	}

	/**
	 * Une scène qui se remonte reprend les peaux déjà calculées, dans des géométries à elle : arrêter la première ne retire rien à la suivante.
	 */
	public function testASkinIsStretchedOnce(): void {

		$result = $this->herd('
			const first = flock("mouton"), steps = [...first.mount()].length, second = flock("mouton"), names = ["mouton", "agneau"];
			const geometries = herd => names.flatMap(name => ["near", "far"].map(part => herd.kinds[name].meshes[part].geometry)), [before, after] = [first, second].map(geometries);
			first.dispose();
			second.frame(clock.now += .1);
			emit({ steps, same: before.map((g, i) => Object.keys(g.attributes).every(name => g.attributes[name].array === after[i].attributes[name].array)), apart: before.map((g, i) => g !== after[i] && Object.keys(g.attributes).every(name => g.attributes[name] !== after[i].attributes[name])), distinct: new Set(after.map(g => g.attributes.position.array)).size, shown: second.kinds.mouton.meshes.near.geometry.instanceCount });
		');

		$this->assertEquals(0, $result['steps'], 'une peau déjà calculée se monte d\'un trait');
		$this->assertEquals(array_fill(0, 4, TRUE), $result['same'], 'les mêmes sommets d\'un montage à l\'autre');
		$this->assertEquals(array_fill(0, 4, TRUE), $result['apart'], 'chaque montage a sa géométrie');
		$this->assertEquals(4, $result['distinct'], 'chaque modèle garde sa propre peau');
		$this->assertTrue($result['shown'] > 0, 'le second troupeau se dessine après l\'arrêt du premier');

	}

	/**
	 * Vue de loin, une bête se pose une image sur quatre, sans jamais porter la robe ni la place d'une autre. De près, elle se pose à
	 * chaque image.
	 */
	public function testAFarBeastIsPosedOneFrameInFour(): void {

		$result = $this->herd('
			const herd = flock("vache"), kinds = Object.values(herd.kinds).filter(kind => kind.beasts.length > 0), { ROBE, GROUND, WIDTH } = MapSceneHerd, pose = herd.pose;
			let posed = [];
			herd.pose = function(beast, ...rest) { posed.push(beast); pose.call(this, beast, ...rest); };
			const rows = seen => { posed = []; herd.frame(clock.now += 1 / 60, pixels, seen); return posed; };
			const first = herd.beasts[0], away = b => b !== first;
			let pixels = 60;
			rows();
			const close = [rows(), rows()].map(list => list.length);
			pixels = 6;
			const four = [rows(), rows(), rows(), rows()];
			// La première bête sort de la vue : toutes les rangées de son modèle se décalent
			const left = rows(away).filter(b => b.kind === first.kind).length, shown = kinds.flatMap(({ data, beasts }) => beasts.filter(away).map((b, i) => [data, b, i]));
			const worn = ([data, b, i]) => { const o = i * WIDTH * 4; return far([...data.slice(o + ROBE * 4, o + ROBE * 4 + 3)], [...b.robe.slice(0, 3)]) < 1e-6 && Math.hypot(data[o + GROUND * 4] - b.x, data[o + GROUND * 4 + 2] + b.n) < 1e-3; }, own = shown.map(worn);
			// Elle y revient quand la dernière de son modèle en sort : autant de rangées, qui ne sont plus les mêmes bêtes
			const alike = herd.beasts.filter(b => b.kind === first.kind), other = b => b !== alike.at(-1);
			rows(other);
			const swapped = kinds.flatMap(({ data, beasts }) => beasts.filter(other).map((b, i) => [data, b, i])).map(worn);
			pixels = 60;
			const back = rows(away).length;
			emit({ beasts: herd.beasts.length, same: herd.beasts.filter(b => b.kind === first.kind).length, quarter: kinds.reduce((sum, { beasts }) => sum + Math.ceil(beasts.length / 4), 0), close, most: Math.max(...four.map(list => list.length)), each: herd.beasts.map(b => four.flat().filter(o => o === b).length), left, own, swapped, back });
		');

		$beasts = $result['beasts'];

		$this->assertTrue($beasts > 4, 'le troupeau a plus de quatre bêtes');
		$this->assertEquals([$beasts, $beasts], $result['close'], 'de près, toutes se posent à chaque image');
		$this->assertEquals(array_fill(0, $beasts, 1), $result['each'], 'de loin, chacune se pose une fois en quatre images');
		$this->assertTrue($result['most'] <= $result['quarter'], 'de loin, aucune image ne pose plus du quart de chaque modèle');
		$this->assertEquals($result['same'] - 1, $result['left'], 'une bête qui sort de la vue fait poser toutes les autres de son modèle');
		$this->assertEquals(array_fill(0, $beasts - 1, TRUE), $result['own'], 'chaque rangée porte la robe et la place de sa bête');
		$this->assertEquals(array_fill(0, $beasts - 1, TRUE), $result['swapped'], 'et encore quand une bête en remplace une autre à l\'écran');
		$this->assertEquals($beasts - 1, $result['back'], 'de retour près, toutes se posent aussitôt');

	}

	/**
	 * La peau d'une vache se liait à ses os d'une traite, trente millisecondes sans rendre la main à la page.
	 */
	public function testASkinIsMadeInSlices(): void {

		$result = $this->herd('
			const herd = flock("vache"), models = Object.values(herd.kinds).filter(({ beasts }) => beasts.length > 0).flatMap(({ near, far }) => [near, far]);
			// Le premier montage a gardé ses peaux : la page qui s\'ouvre n\'en a aucune
			MapSceneHerd.SKINS = new WeakMap();
			// Ce que la peau voit du ciel a ses tranches à lui, comptées à part
			const { relief: seen } = herd;
			let sky = 0;
			herd.relief = function*(...list) { const steps = seen.apply(this, list); for(;;) { const { done, value } = steps.next(); if(done) return value; sky++; yield; } };
			const slices = [...herd.mount()].length;
			emit({ slices: slices - sky, sky, corners: models.reduce((sum, { positions }) => sum + positions.length / 3, 0), full: models.reduce((sum, { positions }) => sum + Math.floor(positions.length / 900), 0), models: models.length });
		');

		$this->assertTrue($result['corners'] > 5000, 'les '.$result['models'].' modèles ont '.$result['corners'].' sommets');
		$this->assertTrue($result['sky'] > 0, 'le calcul du ciel rend la main '.$result['sky'].' fois');
		// Chaque sommet passe deux fois de plus : pour ses os, puis pour sa place dans la peau
		$this->assertTrue($result['slices'] >= 2 * $result['full'], 'la page reprend la main tous les trois cents sommets, '.$result['slices'].' fois');

	}

	/**
	 * Un scénario node avec `MapSceneHerd`, les modèles cuits du package et three, tels que la page les charge.
	 */
	private function herd(string $scenario): array {

		return \scene\NodeTest::run($this, '
			const directory = '.json_encode(LIME_DIRECTORY).';
			// JSON écrit null une mesure qui n\'est pas un nombre, et PHP la tient pour plus petite que tout seuil
			const emit = value => process.stdout.write(JSON.stringify(value, (key, v) => { if(typeof v === "number" && Number.isFinite(v) === false) throw new Error(key + " n\'est pas un nombre"); return v; }));
			const { readFileSync } = require("node:fs");
			const vm = require("node:vm");

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const load = file => import("file://" + directory + "/base/scene/static/" + file);
				const [THREE, addons, { sceneBuildModel }, { sceneCreateGeometry }, { sceneCreateFigure }] = await Promise.all(["lib/three-0.170.0.module.min.js", "lib/three-0.170.0.BufferGeometryUtils.js", "js/model.js", "js/geometry.js", "js/figure.js"].map(load));
				const figure = sceneCreateFigure(THREE, addons, sceneCreateGeometry(THREE, addons), sceneBuildModel);
				const bytes = path => { const { buffer, byteOffset, byteLength } = readFileSync(directory + "/production/map/static/model/" + path); return buffer.slice(byteOffset, byteOffset + byteLength); };
				const baked = { index: JSON.parse(new TextDecoder().decode(bytes("models.json"))), buffer: bytes("models.bin") };

				let seed = 7;
				const random = () => (seed = seed * 16807 % 2147483647) / 2147483647;
				// Dans le contexte de node et non dans un autre, où chaque lecture de `Math` coute vingt fois plus. La graine n\'est que pour la scène :
				// three tire aussi au hasard, pour nommer ses objets
				const { MapSceneHerd, MapSceneLandscape } = vm.runInThisContext("((Math, window, document) => {" + ["scene.js", "sceneGait.js", "sceneHerd.js", "sceneBreak.js", "sceneLandscape.js"].map(file => readFileSync(directory + "/production/map/static/js/" + file, "utf8")).join("\n") + "\n;return { MapSceneHerd, MapSceneLandscape }; })")(Object.assign(Object.create(Math), { random }), {}, { addEventListener: () => {} });

				const far = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]);
				// Un pré qui monte vers l\'est et ondule, de 40 m de demi-côté
				let relief = (x, n) => .18 * x + .3 * Math.sin(x / 6) * Math.cos(n / 7);
				const ground = (x, n) => relief(x, n), clock = { now: 0 }, steepest = MapSceneLandscape.STEEP;

				// Un troupeau de douze bêtes, une sur quatre étant le petit de la précédente
				const flock = (kind, { troops = 1, still = false, gap: loose = 1.4, near = loose } = {}) => {
					const model = slug => MapSceneHerd.read(THREE, { figure, baked }, slug);
					const herd = new MapSceneHerd({ THREE, ground: { height: ground }, models: Object.fromEntries([kind, MapSceneHerd.YOUNG[kind]].map(slug => [slug, { near: model(slug), far: model(slug + ".loin") }])), sun: null, still, may: (b, { x, n }) => Math.abs(x) < 40 && Math.abs(n) < 40 });
					for(let g = 0; g < troops; g++) {
						const troop = MapSceneHerd.troop();
						for(let i = 0; i < 12; i++) {
							const mother = (i % 4 === 2) ? troop.beasts.at(-1) : null, own = mother === null ? kind : MapSceneHerd.YOUNG[kind], wide = MapSceneHerd.GAITS[kind].gap, gap = wide * loose, size = mother === null ? 1.35 : .85;
							const place = () => { const t = random() * 6, a = random() * 6; return { x: (i % 4) * gap - 20 + g * 30, n: Math.floor(i / 4) * gap, t, ...near < loose && mother !== null && { x: mother.x + Math.cos(a) * wide * near, n: mother.n + Math.sin(a) * wide * near } }; };
							let at = place();
							while(herd.fits({ kind: own, ...at, size }) === false) at = place();
							herd.add({ kind: own, ...at, size, troop, mother, breed: MapSceneHerd.BREEDS[kind][0], random });
						}
					}
					clock.now = 0;
					[...herd.mount()];
					return herd;
				};
				// Le troupeau vit `seconds` ; `blind` ne pose aucune peau, ce qu\'un scénario qui ne lit que la place des bêtes peut se passer de payer
				const play = (herd, seconds, look = () => {}, { dt = 1 / 60, blind = false } = {}) => { for(let i = 0; i < seconds / dt; i++) { herd.frame(clock.now += dt, Infinity, () => blind === false); look(dt); } };
				const show = herd => herd.frame(clock.now);

				// La peau d\'une bête telle que le nuanceur la pose : ses os lus dans la texture, pesés sommet par sommet
				const kept = new Map();
				const drawn = (herd, beast) => {
					const { near, data, texture, beasts, meshes } = herd.kinds[beast.kind], { position, herdBone, herdWeight } = meshes.near.geometry.attributes, row = beasts.indexOf(beast) * texture.image.width * 4;
					const through = (bone, [x, y, z], w, out) => { for(let r = 0; r < 3; r++) { const o = row + bone * 12 + r * 4; out[r] += w * (data[o] * x + data[o + 1] * y + data[o + 2] * z + data[o + 3]); } return out; };
					const at = i => [position.getX(i), position.getY(i), position.getZ(i)], main = i => herdBone.getX(i);
					const list = (name, test) => { const key = beast.kind + name; if(kept.has(key) === false) kept.set(key, Array.from({ length: position.count }, (_, i) => i).filter(test)); return kept.get(key); };
					const skin = {
						point: i => { const out = [0, 0, 0]; for(let k = 0; k < 4; k++) if(herdWeight.array[i * 4 + k] > 0) through(herdBone.array[i * 4 + k], at(i), herdWeight.array[i * 4 + k], out); return out; },
						// Le pivot d\'un os, là où cet os le tient, ou là où un autre le porte
						joint: (name, by = name) => through(MapSceneHerd.BONES.indexOf(by), near.pivots[name], 1, [0, 0, 0]),
						soles: bone => {
							const key = beast.kind + "sole" + bone;
							if(kept.has(key) === false) {
								const hoof = Array.from({ length: position.count }, (_, i) => [i, position.getY(i)]).filter(([i]) => main(i) === bone), low = Math.min(...hoof.map(([, y]) => y));
								kept.set(key, hoof.filter(([, y]) => y < low + .008));
							}
							return kept.get(key);
						},
						near: (name, point, away) => list(name, i => main(i) === MapSceneHerd.BONES.indexOf(name) && far(at(i), point) < away),
						trunk: () => list("tronc", i => main(i) < 2),
						body: () => list("corps", i => i % 3 === 0),
						// De combien chaque sabot est levé
						feet: () => MapSceneHerd.FEET.map(foot => Math.min(...skin.soles(MapSceneHerd.BONES.indexOf(foot + "-sabot")).map(([i, rest]) => { const p = skin.point(i); return p[1] - ground(p[0], -p[2]) - rest * beast.size; })))
					};

					return skin;
				};

				'.$scenario.'
			})();
		', 'ce test éprouve le bétail du paysage');

	}

}
?>

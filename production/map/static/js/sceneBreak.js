/**
 * La rupture entre deux lieux que l'affichage rapproche. `ScenePlanLand` range deux îlots éloignés à `APART_CUT` mètres l'un de l'autre : la
 * terre et le paysage de l'IGN, exacts autour de chacun, sont faux entre eux. Chaque lieu garde donc les siens jusqu'à une coupe, peinte
 * comme le bord d'une aquarelle, un fond d'herbe prend la suite, et la distance réelle s'écrit entre les parcelles.
 *
 * La scène porte sa coupe avec ou sans paysage : elle est faite avant la première image, et le paysage qui arrive la laisse en place. Éteint
 * par la personne, il rend la terre qui le portait : une coupe plus serrée la prend au plus près des parcelles (`NEAR`), et les deux se
 * gardent pour passer de l'une à l'autre. Quand ce que la personne a posé change, une autre se monte entre deux images et prend sa
 * place (`MapScene.lay()`).
 *
 * Tout part d'une grille de distances signées, en mètres : positive dans la terre d'un lieu, nulle à la coupe, négative sur le fond. Le
 * sol, l'eau et les chemins tracés s'y coupent dans leur nuanceur, et tout ce qui se dresse la lit avant de se poser.
 */
class MapSceneBreak {

	// Jusqu'où va la terre d'un lieu autour de ses parcelles, la moitié du fond entre deux lieux, et l'arrondi des coins de la coupe, en
	// mètres. Il reste quarante mètres de terre au moins de chaque côté du fond (`ScenePlanLand.APART_CUT`)
	static REACH = 200;
	static HALF = 13;
	static ROUND = 60;

	// Où les volumes reprennent, en mètres de la coupe : aucun avant le premier, tous à partir du second
	static KEEP = [6, 16];

	// Les points de la grille, par côté, ceux d'un carreau, par côté aussi, dont les quatre coins se mesurent d'abord, et ceux qu'une tranche
	// relit autour de ce qui est posé
	static SIZE = 448;
	static TILE = 8;
	static SLICE = 2000;

	// À plus de SURE mètres de la coupe, rien ne lit plus que son côté : ni le lavis, ni les volumes, ni les prés de ce qui est posé
	static SURE = 60;

	// Où l'eau et les chemins s'arrêtent, en mètres de la coupe : sous le lavis, dont le grain ronge le bord
	static EDGE = 2.8;

	// Le pré que garde autour de lui ce que la personne a posé sur le fond, et le fond qui l'écarte de l'autre lieu, en mètres
	static HELD = 5;
	static STRIP = 8;

	// Le fond entre deux éléments posés face à face, chacun sur la terre d'un lieu : quatre mètres au moins, grain du lavis compris. Leurs prés
	// se resserrent pour le lui laisser. À moins de six mètres l'un de l'autre, le fond garde cette largeur et passe sous leurs murs
	static OPEN = 6;

	// L'arrondi, en mètres, là où le bord d'un lieu quitte ses parcelles pour ce qui est posé près d'elles
	static JOINT = 12;

	// L'arrondi, en mètres, qui rattache à son lieu le pré d'un élément posé jusqu'au milieu du fond. Plus court, il laisserait entre les
	// deux une terre trop basse, que le grain du lavis trouerait
	static ROOT = 32;

	// Les mêmes distances quand le paysage est éteint (`MapScene.gathered`) : la terre d'un lieu suit ses parcelles à `reach` mètres, et ce qui est
	// posé près d'elles à `around`. La grille s'y déduit de ses carreaux dès `sure` mètres, moins que `reach` : elle se mesurerait sinon point par
	// point jusqu'au milieu des parcelles. `across` va jusqu'où un trait cherche une terre depuis la frontière
	static NEAR = { reach: 45, around: 25, round: 16, joint: 30, sure: 38, across: 64 };

	// Les distances d'une coupe, paysage éteint ou non
	static lands(near) {
		const { REACH: reach, ROUND: round, SURE: sure, ACROSS: across } = MapSceneBreak;
		return near ? MapSceneBreak.NEAR : { reach, round, sure, across };
	}

	// Le plus long écart entre deux points du tour d'un lieu (`rims()`), en mètres
	static RIM = 40;

	// Les bouts de chemins qu'une coupe peut laisser de l'autre côté du fond, et la longueur sous laquelle un bout ne se montre pas, en
	// mètres. Le nuanceur en lit autant à chaque point d'un chemin coupé
	static CRUMBS = 8;
	static CRUMB = 11;

	// Le pré du fond sous chaque herbe de la structure : une clé de `MapScene.GRASSES`, et sa part d'un blanc un peu jauni. À toute saison, la
	// teinte seule détache un ilot. Aucun fond plus pâle ne se lirait contre une herbe déjà claire : elle a pour fond une plus soutenue. La sèche
	// éclaircie tirerait sur le crème : elle a pour fond un pré vert
	static BACKDROPS = {
		tender: ['tender', .42],
		pale: ['tender', 0],
		clear: ['tender', .33],
		dry: ['tender', .33],
		lush: ['lush', .33],
		grazed: ['lush', 0]
	};

	// Le même, tel que le nuanceur du sol le lit : le rang de l'herbe dans `MapScene.grassZones()`, et la part de blanc
	static backdrop(grass) {
		const [name, white] = MapSceneBreak.BACKDROPS[grass];
		return [Object.keys(MapScene.GRASSES).indexOf(name) + 1, white];
	}

	// Ce que la matière du sol garde d'une coupe à la suivante. Le fond suit l'herbe de la structure, que l'éditeur du décor change sans refaire
	// la coupe. Ces uniformes survivent à la coupe qui les crée : ils ne tiennent que la saison, qui dure autant que la scène
	static uniforms(T, season) {
		return {
			rMap: { value: null }, rBox: { value: new T.Vector4() }, rCrumbs: { value: Array.from({ length: MapSceneBreak.CRUMBS }, () => new T.Vector3()) },
			rBackdrop: { get value() { return MapSceneBreak.backdrop(season.grassName); } }
		};
	}

	// Ce qu'une image donne au montage d'une coupe, en millisecondes : avant la première, où rien ne bouge encore à l'écran, puis pendant qu'on
	// regarde la scène
	static FIRST = 100;
	static SPARE = 4;

	// Le temps sans geste sur le décor avant qu'une coupe se refasse, en millisecondes
	static REST = 500;

	// La coupe de la scène, ou null quand la structure tient en un seul lieu : `ScenePlanLand` dit ce qui en fait deux
	static of(scene) {
		return (scene.geometry.land.islands.length < 2) ? null : new MapSceneBreak(scene);
	}

	constructor(scene, print = null) {

		this.s = scene;
		this.T = scene.crops.THREE;
		this.g = scene.geometry;
		this.group = new this.T.Group();
		// La terre au plus près des parcelles, ou celle du paysage, et la coupe de l'autre des deux qu'on a déjà vue
		this.near = (scene.gathered === true);
		this.lands = MapSceneBreak.lands(this.near);
		this.other = null;
		this.print = print;
		this.steps = this.build();
		this.built = false;
		this.shown = false;
		this.moved = null;
		this.next = null;
		this.removed = false;
		this.disposables = [];
		this.tags = [];
		this.crossing = [];
		this.beasts = [];
		this.marks = null;
		this.trimmed = new Map();

	}

	// Le plus petit des deux, par un arrondi de `r` mètres là où ils se croisent
	static least(a, b, r) { const h = Math.max(0, r - Math.abs(a - b)) / r; return Math.min(a, b) - h * h * r / 4; }

	// --- La grille

	*build() {

		const { SIZE: N } = MapSceneBreak, { s } = this, { decor } = s, sign = s.sign?.home;

		this.print ??= MapSceneBreak.print(s);

		const { places, homes } = yield* MapSceneBreak.placing(this.g.land, decor.elements, sign, this.near), { C, H } = MapSceneLandscape.square(this.g.land);

		this.places = places;

		// Un lieu éloigné dépasse le carré du paysage, borné : sa terre tient quand même dans la grille. Sans le paysage, elle ne tient que la terre et
		// ce qui est posé, à mi-chemin de deux lieux compris, qui garde son pré (`hold()`)
		const posed = this.near ? decor.elements.flatMap(e => (e.ring ?? e.trace ?? [{ x: 0, n: 0 }]).map(q => ScenePlanGeometry.add(e.p, q))) : [];
		this.C = C;
		this.H = Math.max(this.near ? Math.min(H, posed.reduce((far, p) => Math.max(far, Math.abs(p.x - C.x), Math.abs(p.n - C.n)), 0)) : H, ...this.places.flatMap(({ outline, points }) => [...outline, ...points]).map(p => Math.max(Math.abs(p.x - C.x), Math.abs(p.n - C.n)) + this.lands.reach)) + 40;
		this.step = 2 * this.H / (N - 1);
		this.values = new Float32Array(N * N);
		this.owner = new Uint8Array(N * N);
		yield;

		yield* this.survey();

		yield* this.borders();

		// La grille sans rien de posé, et par lieu les prés de ce qu'on y a posé, le temps de les mêler
		this.bare = this.values.slice();
		this.nearest = this.owner.slice();
		this.helds = [];

		for(const e of decor.elements) {
			yield* this.hold(MapSceneDecor.footprint(e).pieces, homes.get(e), e);
			yield;
		}

		if(sign) {
			const [a, b, c, d] = sign.footprint, G = ScenePlanGeometry;
			yield* this.hold(MapSceneDecor.spread([{ origin: a, w: G.norm(G.sub(b, a)), u: G.norm(G.sub(d, a)), width: G.length(G.sub(b, a)), length: G.length(G.sub(d, a)) }]).pieces, homes.get(sign));
			yield;
		}

		// Les chemins de l'IGN lisent la première (`cleared()`), à chaque paysage qui se monte
		if(this.helds.length === 0) this.bare = null;
		this.nearest = this.helds = null;

		const halves = new Uint16Array(N * N);
		yield* MapScene.slices(halves.length, 32768, i => {
			halves[i] = this.T.DataUtils.toHalfFloat(this.values[i]);
		});
		this.texture = new this.T.DataTexture(halves, N, N, this.T.RedFormat, this.T.HalfFloatType);
		this.texture.minFilter = this.texture.magFilter = this.T.LinearFilter;
		this.texture.needsUpdate = true;
		this.disposables.push(this.texture);
		yield;

		// La matière du sol passe d'une coupe à la suivante, et son programme garde les uniformes de sa première compilation : les mêmes
		// servent à toutes les coupes de la scène, et `lay()` y pose les valeurs de celle qu'on voit
		this.uniforms = s.materials.ground.userData.break ??= MapSceneBreak.uniforms(this.T, s.season);

		yield* this.distances();

	}

	// Avance le montage pendant `budget` millisecondes, une tranche au moins, et dit s'il est fini. La scène et le paysage qui l'attend
	// avancent le même
	advance(budget) {

		const until = performance.now() + budget;

		do {
			this.built ||= this.steps.next().done;
		} while(this.built === false && performance.now() < until);

		return this.built;

	}

	// Ce que la coupe lit de la scène, à comparer : le paysage éteint ou non, ce que la personne a posé et l'enseigne
	static print({ decor, sign, gathered }) {
		return JSON.stringify([
			gathered === true,
			decor.elements.map(e => [e.p, Boolean(e.building || e.model), e.trace, e.ring, MapSceneDecor.footprint(e).pieces.map(({ rectangle }) => rectangle)]),
			sign?.home?.footprint
		]);
	}

	// Le décor prévient de tout ce qui change son rendu, donc à chaque pas d'un élément qu'on déplace et à chaque jour d'une lecture. La coupe que
	// le paysage vient de demander (`turn()`) n'attend pas ce repos : une lecture l'en priverait jusqu'à sa fin
	changed() {
		if(this.moved !== -Infinity) {
			this.moved = performance.now();
		}
	}

	// Le pré gardé sous un bâtiment suit celui qu'on vient de poser. La coupe montrée reste en place pendant que la suivante se monte
	renew() {

		if(this.moved !== null && performance.now() - this.moved >= MapSceneBreak.REST) {

			this.moved = null;

			const print = MapSceneBreak.print(this.s);

			if(print !== (this.next ?? this).print) {
				const { next } = this, heir = this.heir(print);
				if(this.next === next) next?.dispose();
				this.next = (heir === this) ? null : heir;
				// Relire tout le décor a pris sa part de cette image : une coupe neuve se monte à partir de la suivante
				if(this.next?.built === false) return;
			}

		}

		const { next } = this;

		if(next?.advance(MapSceneBreak.SPARE)) {
			// Un geste fait pendant ce montage s'est noté sur celle-ci
			next.moved = this.moved;
			this.next = null;
			this.s.lay(next);
		}

	}

	// La coupe que demande la scène telle qu'elle est : celle-ci, celle qui se monte, celle qu'on a déjà vue avec ou sans le paysage, ou une neuve.
	// Qui la reçoit la tient seul
	heir(print = MapSceneBreak.print(this.s)) {

		if(print === this.print) {
			return this;
		}

		for(const name of ['next', 'other']) {

			const cut = this[name];

			if(cut?.print === print) {
				this[name] = null;
				return cut;
			}

		}

		return new MapSceneBreak(this.s, print);

	}

	// Le paysage s'éteint ou se rallume : une coupe déjà vue revient tout de suite, une neuve se monte dès l'image suivante
	turn() {

		if(this.near === (this.s.gathered === true) && this.next === null) {
			return;
		}

		this.moved = -Infinity;

		if(this.other !== null) {
			this.renew();
		}

	}

	static places(...given) {
		return MapScene.through(MapSceneBreak.placing(...given));
	}

	/**
	 * Les lieux de la structure et ce que la personne a posé près d'eux, que la coupe contourne et que la vue d'ensemble montre entiers. `homes`
	 * dit le rang du lieu de chaque élément et de l'enseigne `sign`, null loin de tous ou à mi-chemin de deux. `near`, la terre se tient au plus
	 * près des parcelles. Un élément par tranche (`build()`), ou tout d'une traite par `places()`.
	 */
	static *placing(land, elements, sign = null, near = false) {

		const places = land.islands.map(island => {
			const outline = land.moved(island);
			return { island, outline, edges: MapSceneBreak.edges(outline), parcels: island.zones.map(({ points }) => [...points, points[0]].map(q => ScenePlanGeometry.add(q, island.offset))), points: [] };
		});

		// Les parcelles disent d'abord de quel lieu est un point, et à défaut ce qui en fait déjà partie : un hangar y amènerait sinon celui qui lui
		// fait face, sur la terre de l'autre
		const empty = places.map(place => ({ ...place, points: [] })), among = (p, places) => {
			const [near, next] = places.map((place, k) => ({ k, d: MapSceneBreak.away(p.x, p.n, place) })).sort((a, b) => a.d - b.d);
			return (near.d < 60 && next.d - near.d > 14) ? near.k : null;
		}, homeOf = p => among(p, empty) ?? among(p, places);
		// Un élément est d'un seul lieu, celui de son milieu : partagée entre deux, une enseigne en travers du fond les relierait. Ses coins qui
		// tendent vers l'autre lieu ne déplacent pas la coupe, qui mangerait les parcelles d'en face : ils n'ont que leur pré (`hold()`)
		const attach = (middle, points) => {

			const home = homeOf(middle);

			if(home !== null) {
				for(const p of points) if(homeOf(p) === home && MapSceneBreak.away(p.x, p.n, places[home]) > 0) places[home].points.push(p);
			}

			return home;

		};
		const homes = new Map();

		for(const e of elements) {
			homes.set(e, attach(e.p, [{ x: e.p.x, n: e.p.n, r: (e.building || e.model) ? 8 : 4 }]));
			yield;
		}

		if(sign !== null) {
			homes.set(sign, attach(ScenePlanGeometry.lerp(sign.footprint[0], sign.footprint[2], .5), sign.footprint.map(({ x, n }) => ({ x, n, r: 5 }))));
		}

		return { places: near ? yield* MapSceneBreak.nearer(places, homes) : places, homes };

	}

	/**
	 * Les mêmes lieux, la terre au plus près des parcelles et de ce qui est posé. Ce que portait celle du paysage garde la sienne : un chemin ou un
	 * cours d'eau sur toute sa longueur, et un élément éloigné d'un seul tenant avec ses parcelles.
	 */
	static *nearer(places, homes) {

		const G = ScenePlanGeometry, { REACH, HALF, NEAR: { reach, around, joint } } = MapSceneBreak;
		const nearer = places.map(place => ({ ...place, points: [], joint })), bare = places.map(place => ({ ...place, points: [] }));

		// Une distance se compte depuis les parcelles : ce qui garde moins de terre qu'elles autour de lui se lit d'autant plus loin. Un arbre contre un
		// autre n'y ajoute rien, et la grille relit chaque point
		const add = (k, { x, n }, r) => {
			const { points } = nearer[k], own = r + around - reach;
			if(points.some(p => Math.hypot(x - p.x, n - p.n) < p.r - own + 3) === false) points.push({ x, n, r: own });
		};

		for(const [e, home] of homes) {

			yield;

			let nearest = null;

			// De même d'un seul coup d'œil pour ce qui est posé contre elles, le plus gros du décor
			if(home !== null && e.p && !e.path && !e.trace && MapSceneBreak.away(e.p.x, e.p.n, bare[home]) + Math.hypot(e.width, e.depth) / 2 <= reach - around) {
				continue;
			}

			for(const { x, n, r } of MapSceneBreak.spots(e)) {

				const away = bare.map(place => MapSceneBreak.away(x, n, place)), k = away.indexOf(Math.min(...away)), d = away[k];

				// La marge des parcelles le couvre déjà, avec sa terre
				if(d + r <= reach - around) {
					continue;
				}

				if((home === null || e.trace) ? (d < REACH && away.every((other, i) => i === k || other - d > 2 * HALF)) : (k === home)) {
					add(k, { x, n }, r);
					if(nearest === null || d < nearest.d) nearest = { k, x, n, d };
				}

			}

			// De ce qui est posé trop loin pour que les deux terres se touchent, une bande mène aux parcelles
			if(nearest !== null) {
				const { k, x, n, d } = nearest, way = [0, 0];
				MapSceneBreak.away(x, n, bare[k], way);
				for(let back = around; d - back > reach - around; back += around) add(k, G.sub({ x, n }, { x: way[0] * back, n: way[1] * back }), 0);
			}

		}

		return nearer;

	}

	// Ce qu'un élément ou l'enseigne couvre au sol, en disques { x, n, r } : le long d'un tracé ou d'un enclos, ou de son plus long côté
	static spots(e) {

		const G = ScenePlanGeometry, step = 10;

		if(e.path || e.trace) {
			const line = (e.path ?? e.trace).map(q => G.add(e.p, q));
			return MapSceneDecor.cut(line, step).map(({ x, n }) => ({ x, n, r: (e.wide ?? e.thick ?? 2) / 2 }));
		}

		const [a, b, c, d] = e.footprint ?? MapSceneDecor.corners(MapSceneDecor.rectangle(e)), wide = G.length(G.sub(b, a)), deep = G.length(G.sub(d, a));
		const [from, to] = (wide > deep) ? [G.lerp(a, d, .5), G.lerp(b, c, .5)] : [G.lerp(a, b, .5), G.lerp(d, c, .5)], r = Math.min(wide, deep) / 2, long = Math.max(wide, deep), inset = Math.min(.5, r / long);

		return MapSceneDecor.cut([G.lerp(from, to, inset), G.lerp(from, to, 1 - inset)], step).map(({ x, n }) => ({ x, n, r }));

	}

	/**
	 * Le tour de chaque lieu, à `reach` mètres de ce qui en fait partie. La coupe se mesure à la même distance : elle tient dedans dès que `reach`
	 * dépasse celle de sa terre (`lands()`) des six mètres dont son bord ondule (`measure()`).
	 */
	static rims(places, reach) {

		return places.flatMap(place => {

			const ring = ScenePlanLand.swollen(ScenePlanGeometry.hull([...place.outline, ...place.points]), reach), way = [0, 0];

			return MapSceneDecor.cut([...ring, ring[0]], MapSceneBreak.RIM).map(({ x, n }) => {

				// Deux pas mènent au tour un point qui en est à quelques mètres
				for(let k = 0; k < 2; k++) {
					const gap = reach - MapSceneBreak.away(x, n, place, way);
					x += way[0] * gap;
					n += way[1] * gap;
				}

				return { x, n };

			});

		});

	}

	static edges(outline) {
		return outline.map((q, i) => { const b = outline[(i + 1) % outline.length], dx = b.x - q.x, dn = b.n - q.n; return [q.x, q.n, dx, dn, dx * dx + dn * dn || 1]; });
	}

	// La distance d'un point à un lieu et à ce qui en fait partie, et dans `out` la direction d'où elle grandit. Les deux passent d'une parcelle
	// à un élément posé près d'elle sur JOINT mètres : la coupe se mesure à cette direction (`measure()`), et la tourner d'un coup y ferait
	// une encoche
	static away(x, n, place, out = [0, 0]) {

		out[0] = out[1] = 0;

		if(ScenePlanGeometry.inside({ x, n }, place.outline)) {
			return 0;
		}

		const { edges, points, joint: JOINT = MapSceneBreak.JOINT } = place;
		let best = Infinity;

		// La grille passe ici des centaines de milliers de fois, et la première image l'attend : ni itérateur ni `Math.hypot()`
		for(let i = 0; i < edges.length; i++) {
			const edge = edges[i], dx = edge[2], dn = edge[3], rx = x - edge[0], rn = n - edge[1], t = Math.max(0, Math.min(1, (rx * dx + rn * dn) / edge[4])), ex = rx - dx * t, en = rn - dn * t, d = ex * ex + en * en;
			if(d < best) { best = d; out[0] = ex; out[1] = en; }
		}

		let d = Math.sqrt(best);
		out[0] /= d || 1;
		out[1] /= d || 1;

		for(let i = 0; i < points.length; i++) {

			const p = points[i], ex = x - p.x, en = n - p.n, long = Math.sqrt(ex * ex + en * en) || 1, near = long - p.r;

			if(near >= d + JOINT) {
				continue;
			}

			const share = Math.max(0, JOINT - Math.abs(d - near)) / JOINT / 2;

			// La part de cet élément dans la direction, celle de sa distance dans l'arrondi de `least()`
			const turn = (near < d) ? 1 - share : share;
			d = MapSceneBreak.least(d, near, JOINT);
			out[0] += (ex / long - out[0]) * turn;
			out[1] += (en / long - out[1]) * turn;

		}

		return Math.max(0, d);

	}

	// La valeur de la grille en un point, `this.home` prenant le rang du lieu le plus proche, ou celle que donne le seul lieu `island`. `places`
	// sont les lieux, avec tous leurs éléments ou ceux des abords (`around()`)
	measure(x, n, island = null, places = this.places) {

		const { HALF } = MapSceneBreak, { reach, round } = this.lands, ways = this.ways ??= this.places.map(() => [0, 0]), far = this.far ??= [];
		let k = 0;

		for(let i = 0; i < places.length; i++) {
			far[i] = MapSceneBreak.away(x, n, places[i], ways[i]);
			if(far[i] < far[k]) k = i;
		}

		k = island ?? k;

		let f = reach - far[k];

		// L'écart de deux distances, ramené en mètres du sol par la vitesse à laquelle il grandit
		for(let i = 0; i < places.length; i++) if(i !== k) {
			const dx = ways[i][0] - ways[k][0], dn = ways[i][1] - ways[k][1];
			f = MapSceneBreak.least(f, (far[i] - far[k]) / Math.max(.5, Math.sqrt(dx * dx + dn * dn)) - HALF, round);
		}

		// Le bord d'un lavis n'est pas une courbe de compas. Loin de lui, la grille s'arrête à 120 mètres, que ses six mètres ne changent pas
		if(Math.abs(f) < 127) f += (MapScene.noise(x * .025 + 3, n * .025 + 8) - .5) * 10 + (MapScene.noise(x * .07 + 30, n * .07) - .5) * 2.4;

		this.home = k;

		return Math.max(-120, Math.min(120, f));

	}

	at(x, n, f = this.values) {
		const { SIZE: N } = MapSceneBreak, u = Math.max(0, Math.min(N - 1.001, (x - this.C.x + this.H) / this.step)), v = Math.max(0, Math.min(N - 1.001, (this.C.n + this.H - n) / this.step));
		const i = Math.floor(u), j = Math.floor(v), a = u - i, b = v - j, c = j * N + i;
		return (f[c] * (1 - a) + f[c + 1] * a) * (1 - b) + (f[c + N] * (1 - a) + f[c + N + 1] * a) * b;
	}

	place(x, n) {
		const last = MapSceneBreak.SIZE - 1, i = Math.max(0, Math.min(last, Math.round((x - this.C.x + this.H) / this.step))), j = Math.max(0, Math.min(last, Math.round((this.C.n + this.H - n) / this.step)));
		return this.owner[j * MapSceneBreak.SIZE + i];
	}

	// Ce qui reste des volumes à l'approche de la coupe, de 1 à 0
	keep(x, n) { return MapScene.smooth(...MapSceneBreak.KEEP, this.at(x, n)); }

	// Vrai où un volume qui demande `room` mètres autour de lui reste sur la terre d'un lieu, un mètre avant le bord de l'eau et des chemins
	// au moins
	clear(x, n, room = 0) { return this.at(x, n) > Math.max(room, MapSceneBreak.EDGE + 1); }

	// Le tour d'un plan d'eau dans la part du lieu `island`. Sous le fond, la rive qui le ferme suit la frontière des deux lieux
	shored(points, island) {

		const G = ScenePlanGeometry, mine = p => this.place(p.x, p.n) === island, out = [];
		// Chaque sommet, et tous les deux mètres de quoi voir où la rive passe la frontière
		const line = points.flatMap((p, i) => { const q = points[(i + 1) % points.length], cuts = Math.max(1, Math.ceil(G.length(G.sub(q, p)) / 2)); return Array.from({ length: cuts }, (_, k) => ({ p: (k === 0) ? p : G.lerp(p, q, k / cuts), corner: k === 0 })); });
		const inside = line.map(({ p }) => mine(p)), first = inside.findIndex((own, i) => own && inside.at(i - 1) === false);

		if(first === -1) {
			return points;
		}

		let left = null;

		for(let i = 0; i <= line.length; i++) {

			const at = (first + i) % line.length, { p, corner } = line[at];

			if(inside[at] === false) {
				left ??= line.at(at - 1).p;
				continue;
			}

			if(left !== null) {
				const cuts = Math.max(1, Math.ceil(G.length(G.sub(p, left)) / 6));
				out.push(...Array.from({ length: cuts + 1 }, (_, k) => this.fronted(G.lerp(left, p, k / cuts), island)));
				left = null;
			}

			if(corner && i < line.length) out.push(p);

		}

		return out;

	}

	// Un point mené à la frontière du lieu `island`, là où il est aussi loin de lui que du plus proche des autres
	fronted({ x, n }, island) {

		for(let k = 0; k < 8; k++) {

			this.measure(x, n);

			const { far, ways } = this, other = far.reduce((best, d, i) => (i !== island && (best === -1 || d < far[best])) ? i : best, -1);
			const gap = far[other] - far[island], dx = ways[island][0] - ways[other][0], dn = ways[island][1] - ways[other][1], pace = Math.max(-30, Math.min(30, gap)) / Math.max(.25, dx * dx + dn * dn);

			if(Math.abs(gap) < .5) break;

			x += dx * pace;
			n += dn * pace;

		}

		return { x, n };

	}

	// --- Ce que la personne a posé

	// Un élément que la terre d'aucun lieu ne porte garde sous lui son pré, d'un seul tenant avec le lieu le plus proche quand il le touche.
	// L'autre lieu s'en écarte, sans quoi ce pré ferait un pont sur le fond. Un tracé qui vient d'un lieu s'arrête à la coupe, comme les
	// chemins et l'eau de l'IGN : sous toute sa longueur, ce pré serait une langue de terre qu'aucun lieu ne porte. Un élément de trente
	// morceaux relit des dizaines de milliers de points : ils se comptent d'un morceau à l'autre, et chaque tranche en prend SLICE. `home` est le
	// rang du lieu auquel l'élément est rattaché (`build()`), et à défaut celui de la terre où il se tient le mieux
	*hold(pieces, home, e = null) {

		const { SIZE: N, SLICE, HELD, STRIP, JOINT, EDGE, CRUMB, KEEP, least } = MapSceneBreak, { sure } = this.lands, G = ScenePlanGeometry, centre = ({ rectangle: r }) => G.add(r.origin, G.add(G.mul(r.w, r.width / 2), G.mul(r.u, r.length / 2)));

		if(e?.trace) {
			const line = MapSceneDecor.cut(MapSceneBreak.path(e), 1), grounded = line.filter(p => this.at(p.x, p.n) > EDGE).length;
			if(grounded >= Math.min(CRUMB, line.length)) {
				if(grounded < line.length) this.crossing.push(e);
				return;
			}
		}

		const own = home ?? pieces.map(centre).map(p => ({ k: this.place(p.x, p.n), f: this.at(p.x, p.n) })).reduce((best, p) => (p.f > best.f) ? p : best).k;
		// Au-delà de `beyond`, la terre de l'autre lieu a retrouvé ses volumes et ne change plus
		const beyond = HELD + STRIP + KEEP[1] + JOINT, held = this.helds[own] ??= new Float32Array(N * N).fill(-1e4), cell = v => Math.max(0, Math.min(N - 1, Math.round(v / this.step)));
		const ring = e?.ring ? e.ring.map(q => G.add(e.p, q)) : null;
		const spots = pieces.map(({ rectangle: { origin, w, u, width, length }, box }) => ({ box, far: p => { const d = G.sub(p, origin), a = G.dot(d, w), b = G.dot(d, u); return Math.hypot(Math.max(0, -a, a - width), Math.max(0, -b, b - length)); } }))
			.concat(ring ? [{ box: MapSceneDecor.extent(ring), far: p => G.inside(p, ring) ? 0 : Infinity }] : []);
		let read = 0;

		for(const { box, far } of spots) {

			const i0 = cell(box.x0 - beyond - this.C.x + this.H), i1 = cell(box.x1 + beyond - this.C.x + this.H), j0 = cell(this.C.n + this.H - box.n1 - beyond), j1 = cell(this.C.n + this.H - box.n0 + beyond);

			for(let j = j0; j <= j1; j++) for(let i = i0; i <= i1; i++) {

				if(++read % SLICE === 0) {
					yield;
				}

				const c = j * N + i;

				// Un pré n'élargit pas la terre de son lieu là où elle va déjà loin autour de lui
				if(this.nearest[c] === own && this.bare[c] > sure) {
					continue;
				}

				const p = { x: this.C.x - this.H + i * this.step, n: this.C.n + this.H - j * this.step }, d = far(p);

				if(d > beyond) {
					continue;
				}

				held[c] = -least(-held[c], d - HELD, JOINT);
				[this.values[c], this.owner[c]] = this.mixed(c, p);

			}

		}

	}

	// La valeur et le lieu d'un point de la grille, une fois comptés les prés que les lieux gardent sous ce qui est posé. Chaque pré ne se
	// fond que dans la terre de son lieu : fondu dans celle de l'autre, il refermerait le fond qui l'en écarte
	mixed(c, { x, n }) {

		const { HELD, STRIP, JOINT, ROOT, OPEN, least } = MapSceneBreak, k = this.nearest[c];
		// La terre `f` du lieu `own`, élargie des prés qu'il garde. L'arrondi de ROOT les étend de plusieurs mètres : face à ceux d'un autre lieu, ce
		// qu'ils ajoutent à cette terre s'arrête à la moitié de l'écart qui les sépare
		const rooted = (f, own) => {

			const held = this.helds[own]?.[c];

			if(held === undefined) {
				return f;
			}

			return Math.max(f, this.helds.reduce((wide, other, i) => (i !== own && other[c] > -1e4) ? least(wide, (held - other[c] - OPEN) / 2, OPEN) : wide, -least(-f, -held, ROOT)));

		};
		let f = this.bare[c], best = k;

		this.helds.forEach((held, i) => {
			// Jamais dans les parcelles du lieu
			if(i !== k && held[c] > -1e4) f = least(f, Math.max(-held[c] - STRIP, HELD - MapSceneBreak.away(x, n, this.places[k])), JOINT);
		});

		f = rooted(f, k);

		this.helds.forEach((held, i) => {
			const own = (i !== k && held[c] > -1e4) ? rooted(this.measure(x, n, i), i) : -Infinity;
			if(own > f) { f = own; best = i; }
		});

		return [f, best];

	}

	// La ligne d'un tracé, en mètres de la scène
	static path(e) {
		return e.trace.map(q => ScenePlanGeometry.add(e.p, q));
	}

	// Le bout d'un tracé qui ressort de quelques mètres du fond, sur le lieu d'en face, ne se montre pas : [x, n, rayon] de chacun
	crumbs() {

		const out = [];

		for(const e of this.crossing) {

			const pieces = [];
			let piece = null;

			for(const p of MapSceneDecor.cut(MapSceneBreak.path(e), 1)) {
				if(this.at(p.x, p.n) < MapSceneBreak.EDGE) { piece = null; continue; }
				if(piece === null) pieces.push(piece = []);
				piece.push(p);
			}

			for(const part of pieces) if(pieces.length > 1 && part.length < MapSceneBreak.CRUMB) {
				const a = part[0], b = part.at(-1);
				out.push([(a.x + b.x) / 2, (a.n + b.n) / 2, Math.hypot(b.x - a.x, b.n - a.n) / 2 + (e.wide ?? 2) / 2 + 1]);
			}

		}

		return out.slice(0, MapSceneBreak.CRUMBS);

	}

	// Un chemin de l'IGN ne se montre pas sur le pré d'un objet posé quand il n'y vient d'aucune terre : il n'en resterait qu'une tache au
	// pied de l'objet
	*cleared(trails) {

		const { bare } = this, kept = [];

		if(bare === null) {
			return trails;
		}

		const clear = trail => {

			// Un chemin se voit jusqu'à son flanc, au grain du lavis près
			const rim = -trail.wide / 2 - 1.5, line = MapSceneDecor.cut(trail.line, 1), runs = [];

			line.forEach((p, i) => {
				const shown = this.at(p.x, p.n) > rim;
				if(shown !== runs.at(-1)?.shown) runs.push({ shown, from: i, to: i, rooted: false });
				const run = runs.at(-1);
				run.to = i + 1;
				run.rooted ||= this.at(p.x, p.n, bare) > rim;
			});

			const stains = runs.filter(({ shown, rooted }) => shown && rooted === false);

			if(stains.length === 0) {
				return [trail];
			}

			// Ce qui reste du chemin avant, entre et après ces taches s'arrête sous le fond
			return [...stains, { from: line.length }].map(({ from }, k) => [stains[k - 1]?.to ?? 0, from]).filter(([from, to]) => to - from > 1)
				.map(([from, to]) => ({ ...trail, line: line.slice(from, to), ends: [(from === 0) ? trail.ends[0] : 1, (to === line.length) ? trail.ends[1] : 1] }));

		};

		yield* MapScene.slices(trails.length, 1, i => kept.push(...clear(trails[i])));
		return kept;

	}

	// --- Les nuanceurs

	static GLSL = `uniform sampler2D rMap;
uniform vec4 rBox;
uniform vec3 rCrumbs[${MapSceneBreak.CRUMBS}];
float rAt(vec2 g) { return texture2D(rMap, (vec2(g.x - rBox.x, rBox.y + g.y) / rBox.z + .5) / rBox.w).r; }
`;

	// Un lavis franc, son bord où le pigment sèche, puis un pré uni, le fond : l'herbe de `BACKDROPS` et ses aplats (`grassTexture()`), un peu
	// jaunis, un blanc franc ferait une rivière entre deux lieux. Il prend la lumière du jour sur un sol plat, le relief entre deux
	// lieux rapprochés n'étant celui d'aucun
	static WASH = `uniform vec2 rBackdrop;
float rGrain(vec2 p) { return (mapNoise(p * .16) - .5) * 2.4 + (mapNoise(p * .7 + 9.) - .5) * .4; }
vec3 rMeadow(float tone) {
	vec3 up = normalize((viewMatrix * vec4(0., 1., 0., 0.)).xyz);
	vec3 light = getGradientIrradiance(up, directionalLights[0].direction) * directionalLights[0].color + getHemisphereLightIrradiance(hemisphereLights[0], up);
	int rank = int(rBackdrop.x);
	vec3 grass = diffuse * grassRatio[rank] * (1. + grassSteps[rank] * (floor(tone) + smoothstep(.45, .55, fract(tone)) - 2.089));
	return mix(grass, vec3(1.1, 1.1, .8), rBackdrop.y) * light * RECIPROCAL_PI;
}
vec3 rWash(vec3 color, float tone, vec2 p, float f, float px) {
	float soft = max(.3, px), d = f + rGrain(p) - 1., wash = smoothstep(-soft, soft, d);
	return mix(rMeadow(tone), color, wash) * (1. - .38 * wash * (1. - smoothstep(soft, 2.4 + soft, d)));
}
`;

	// Le sol : `shader` porte déjà vGround, mapNoise() et `tone`, le bruit des aplats de l'herbe. Loin de tout lieu, le fond seul : ni les
	// brins du pré ni le paysage n'y sont calculés. La limite passe à quelques pixels de la coupe, où les dérivées des pixels voisins servent
	// encore, et aucune n'est prise dans la branche. `uniforms` sont ceux de `uniforms()`
	static ground(shader, uniforms) {

		const start = 'void main() {', toned = '#include <alphamap_fragment>', end = '#include <opaque_fragment>';

		Object.assign(shader.uniforms, uniforms);
		shader.fragmentShader = MapSceneBreak.GLSL + shader.fragmentShader.replace(start, MapSceneBreak.WASH + start).replace(toned, `${toned}
	float rPixel = fwidth(rAt(vGround));
	if(rAt(vGround) < -6. - 4. * rPixel) {
		gl_FragColor = vec4(rMeadow(tone), 1.);
		#include <tonemapping_fragment>
		#include <colorspace_fragment>
		return;
	}`).replace(end, `outgoingLight = rWash(outgoingLight, tone, vGround, rAt(vGround), rPixel);
${end}`);

	}

	// La première coupe d'une scène donne au sol son nuanceur, que les suivantes lisent aussi. Celui du paysage s'y ajoute et se retire.
	// Statique, sans quoi la matière garderait cette première coupe en mémoire
	static wash(material, uniforms) {

		if(material.userData.washed === true) {
			return;
		}

		const compile = material.onBeforeCompile, key = material.customProgramCacheKey();

		material.onBeforeCompile = (shader, renderer) => {
			compile.call(material, shader, renderer);
			MapSceneBreak.ground(shader, uniforms);
		};
		material.customProgramCacheKey = () => key + '-break';
		material.userData.washed = material.needsUpdate = true;

	}

	// Une matière posée au ras du sol, l'eau, un chemin ou la grille de pose, s'arrête où son sol s'arrête, et l'eau pâlit vers le bord comme un
	// lavis. Les bouts de chemins qui ne se montrent pas (`crumbs()`) ne trouent pas la grille
	trim(material) {

		const compile = material.onBeforeCompile, key = material.customProgramCacheKey, start = 'void main() {', end = '#include <opaque_fragment>';

		material.onBeforeCompile = (shader, renderer) => {
			compile.call(material, shader, renderer);
			Object.assign(shader.uniforms, this.uniforms);
			shader.vertexShader = 'varying vec2 rGround;\n' + shader.vertexShader.replace('#include <project_vertex>', '#include <project_vertex>\n	rGround = (modelMatrix * vec4(transformed, 1.)).xz;');
			shader.fragmentShader = 'varying vec2 rGround;\n' + MapSceneBreak.GLSL + shader.fragmentShader.replace(start, `${start}
	float rEdge = rAt(rGround) - ${MapSceneBreak.EDGE};
	if(rEdge < 0.) discard;${material.isLineBasicMaterial ? '' : `
	for(int i = 0; i < ${MapSceneBreak.CRUMBS}; i++) if(distance(rGround, vec2(rCrumbs[i].x, -rCrumbs[i].y)) < rCrumbs[i].z) discard;`}`).replace(end, (material.transparent ? 'diffuseColor.a *= .7 + .3 * smoothstep(0., 4., rEdge);\n' : '') + end);
		};
		material.customProgramCacheKey = () => key.call(material) + '-break';

		return material;

	}

	// Une matière du décor coupée au bord du fond, pour les tracés qui le passent et la chaussée que l'IGN pose par-dessus. Le reste du
	// décor garde la sienne
	cut(material) {

		if(this.trimmed.has(material) === false) {
			this.trimmed.set(material, this.trim(MapSceneDecor.tinted(material, material.color)));
		}

		return this.trimmed.get(material);

	}

	// Le sol lit la grille de la coupe que l'on voit : elle se pose quand cette coupe prend la place de la précédente (`MapScene.lay()`), et un
	// montage abandonné en chemin n'y touche pas
	lay() {

		const { rMap, rBox, rCrumbs } = this.uniforms, crumbs = this.crumbs();

		MapSceneBreak.wash(this.s.materials.ground, this.uniforms);

		rMap.value = this.texture;
		rBox.value.set(this.C.x - this.H, this.C.n + this.H, this.step, MapSceneBreak.SIZE);
		rCrumbs.value.forEach((crumb, i) => crumb.set(...(crumbs[i] ?? [0, 0, 0])));
		this.s.scene.add(this.group);
		this.shown = true;
		this.removed = false;

		// Les insectes, les oiseaux et le hérisson restent dans leur lieu : un point sur le fond ou dans un autre lieu que `from` leur est fermé
		this.beasts = [this.s.insects, this.s.fauna];
		this.beasts.forEach(beasts => beasts.bar((p, from = p) => this.clear(p.x, p.n) === false || this.place(p.x, p.n) !== this.place(from.x, from.n)));
		this.graze();

	}

	// Rien du pré ne pousse sur le fond. Le paysage y ajoute ce qu'il pose au sol (`MapSceneLandscape.settle()`)
	graze() {
		this.s.meadow.bar(({ x, n }) => this.clear(x, n) === false);
	}

	// Ce que la personne modifie dans l'éditeur du décor : l'élément choisi, celui qu'elle s'apprête à poser, le tracé qu'elle dessine
	edited() {
		const { decor } = this.s;
		return decor.active ? [decor.selected, decor.armed, decor.tracing?.e].filter(e => e) : [];
	}

	// Un tracé qui passe sur le fond se coupe, avec les ponts et le marquage qui le suivent. Le décor le remonte à chaque geste et lui rend sa
	// matière : elle se reprend à l'image suivante. Celui que la personne modifie reste entier, ses poignées tenant à sa ligne jusque sur le
	// fond. La grille de pose et son contour s'arrêtent avec la terre, et leur opacité suit encore la vue
	dress() {

		const { removed, s: { decor } } = this, edited = this.edited(), whole = e => removed || edited.includes(e);

		for(const [name, material] of Object.entries(decor.lines ?? {})) {
			if(decor[name] !== null) {
				decor[name].material = removed ? material : this.cut(material);
				decor[name].material.opacity = material.opacity;
			}
		}

		if(this.crossing.length === 0) {
			return;
		}

		// Tous les ponts et tout le marquage tiennent en deux maillages : ils suivent le tracé modifié
		const shared = this.crossing.some(whole);

		for(const [root, kept] of [...this.crossing.map(e => [e.root, whole(e)]), [decor.stripes, shared], [decor.bridges, shared]]) for(const mesh of root ? [root, ...root.children] : []) {
			// `xray` est le tuyau enterré, vu à travers ce qui le cache
			for(const material of [decor.material, decor.xray]) if(mesh.material === (kept ? this.trimmed.get(material) : material) && mesh.material) mesh.material = kept ? material : this.cut(material);
		}

	}

	// --- La distance réelle

	// À dix mètres près, puis en kilomètres à une décimale : c'est l'éloignement qui compte, pas la mesure. `distance` et `distanceFar` sont les
	// gabarits de la page
	static written(meters, { distance, distanceFar }) {
		const text = value => visibleThousands(value.toLocaleString(document.documentElement.lang || 'fr', { maximumFractionDigits: 1 }));
		return (meters < 995) ? distance.replace('{value}', text(Math.max(10, Math.round(meters / 10) * 10))) : distanceFar.replace('{value}', text(meters / 1000));
	}

	// Entre les parcelles telles qu'elles sont sur le terrain. `ScenePlanLand.apart` est l'écart où l'affichage range deux îlots
	static trueGap(a, b) {
		return Math.min(...a.zones.flatMap(za => b.zones.map(zb => ScenePlanGeometry.gap(za.points, zb.points).distance)));
	}

	// Loin de la coupe, un carreau de la grille se déduit de ses quatre coins. Près d'elle, chaque point se mesure
	*survey() {

		const { SIZE: N, TILE } = MapSceneBreak, { sure: SURE } = this.lands, tiles = N / TILE, side = tiles + 1, corners = new Float32Array(side * side), owners = new Uint8Array(side * side);
		const x = i => this.C.x - this.H + i * this.step, n = j => this.C.n + this.H - j * this.step, half = (TILE - 1) / 2;

		yield* MapScene.slices(corners.length, 64, k => {
			corners[k] = this.measure(x(k % side * TILE), n(Math.floor(k / side) * TILE));
			owners[k] = this.home;
		});

		yield* MapScene.slices(tiles * tiles, 2, tile => {

			const i0 = tile % tiles, j0 = Math.floor(tile / tiles), k = j0 * side + i0, own = owners[k], around = [k, k + 1, k + side, k + side + 1], [a, b, c, d] = around.map(k => corners[k]);
			const sure = around.every(k => owners[k] === own) && (Math.min(a, b, c, d) > SURE || Math.max(a, b, c, d) < -SURE), places = sure ? null : this.around(x(i0 * TILE + half), n(j0 * TILE + half), half * this.step * Math.SQRT2);

			for(let v = 0; v < TILE; v++) for(let u = 0; u < TILE; u++) {
				const cell = (j0 * TILE + v) * N + i0 * TILE + u, right = u / TILE, down = v / TILE;
				this.values[cell] = sure ? (a * (1 - right) + b * right) * (1 - down) + (c * (1 - right) + d * right) * down : this.measure(x(i0 * TILE + u), n(j0 * TILE + v), null, places);
				this.owner[cell] = sure ? own : this.home;
			}

		});

	}

	// Les lieux, avec les seuls éléments que `away()` peut compter à `r` mètres au plus de (x, n) : la même distance, sans relire tout le décor
	around(x, n, r) {

		return this.places.map(place => {
			const bare = { ...place, points: [] }, reach = MapSceneBreak.away(x, n, bare) + (place.joint ?? MapSceneBreak.JOINT) + 2 * r + .01;
			bare.points = place.points.filter(p => Math.hypot(x - p.x, n - p.n) - p.r < reach);
			return bare;
		});

	}

	// Où passe la frontière de chaque paire de lieux, point par point : c'est le long d'elle que l'étiquette glisse
	*borders() {

		const { SIZE: N } = MapSceneBreak;

		this.fronts = new Map();

		yield* MapScene.slices(N / 2 - 1, 32, row => {

			const j = 2 * row + 1;

			for(let i = 1; i < N - 1; i += 2) {

				const a = this.owner[j * N + i];

				for(const [di, dj] of [[1, 0], [0, 1]]) {
					const b = this.owner[(j + 2 * dj) * N + i + 2 * di];
					if(b === undefined || a === b) continue;
					const key = Math.min(a, b) * 256 + Math.max(a, b);
					if(this.fronts.has(key) === false) this.fronts.set(key, []);
					this.fronts.get(key).push({ x: this.C.x - this.H + (i + di) * this.step, n: this.C.n + this.H - (j + dj) * this.step });
				}

			}

		});

	}

	// L'étiquette de chaque paire de lieux voisins et son trait en tirets, d'un bord à l'autre du fond
	*distances() {

		const T = this.T, G = ScenePlanGeometry, { group, s: { decor, container } } = this, { links } = this.g.land;

		for(const [key, points] of this.fronts) {

			const pair = [Math.floor(key / 256), key % 256], [a, b] = pair.map(k => this.places[k]), gap = G.gap(a.outline, b.outline);

			// Au-delà de l'écart où l'affichage range deux îlots, un autre lieu ou le large les sépare à l'écran
			if(gap.distance > this.g.land.apart + MapSceneBreak.BEYOND) continue;

			const home = G.lerp(gap.a, gap.b, .5), spots = points.map(p => ({ ...p, d: Math.min(...[a, b].map(({ parcels }) => MapSceneLandscape.nearest(parcels, p).L)), away: G.length(G.sub(p, home)) }))
				.filter(({ d }) => d < MapSceneBreak.REACH).sort((p, q) => p.away - q.away);

			yield;

			const starts = spots.filter((p, i) => i % 3 === 0 || i < 6), strokes = [];

			yield* MapScene.slices(starts.length, 8, i => {
				const stroke = this.stroke(starts[i], pair);
				if(stroke !== null) strokes.push(stroke);
			});
			yield;

			if(strokes.length === 0) continue;

			const element = document.createElement('div');
			element.className = 'map-scene-label map-scene-distance';
			element.textContent = MapSceneBreak.written(MapSceneBreak.trueGap(a.island, b.island), container.dataset);

			const label = new decor.addons.CSS2DObject(element);
			label.visible = false;
			group.add(label);

			this.tags.push({ strokes, label, size: null, at: null, steep: null, linked: links.some(link => [a, b].every(({ island }) => link.a === island || link.b === island)) });

		}

		// Quand deux étiquettes veulent la même place, celle des deux lieux que l'affichage a rapprochés l'un de l'autre la garde
		this.tags.sort((s, t) => Number(t.linked) - Number(s.linked));

		if(this.tags.length === 0) {
			return;
		}

		this.plots = this.sown();
		yield;

		const ink = new T.MeshBasicMaterial({ color: MapSceneBreak.INK, depthTest: false, transparent: true });
		this.marks = [[new T.PlaneGeometry(1, 1), MapSceneBreak.DASHES], [new T.CircleGeometry(1, 20), 2]].map(([geometry, each]) => {
			const mesh = new T.InstancedMesh(geometry.rotateX(-Math.PI / 2), ink, each * this.tags.length);
			mesh.renderOrder = 20;
			// Le trait suit son étiquette à chaque image : une sphère englobante calculée une fois serait fausse
			mesh.frustumCulled = false;
			group.add(mesh);
			this.disposables.push(geometry);
			return mesh;
		});
		this.disposables.push(ink);

	}

	// Le trait qui passe le fond au point `p` de la frontière de deux lieux, en travers de la coupe : ses deux bouts au bord du fond, l'un et
	// l'autre contre la terre de `pair`, et `at`, son milieu, où se tient l'étiquette. Un mètre au-dessus du sol, où une pente ne le cache pas. Il
	// n'y en a pas là où un pré gardé couvre la frontière, ni là où un troisième lieu ou le large prend la place d'une des deux terres
	stroke(p, pair) {

		const G = ScenePlanGeometry, raised = q => ({ x: q.x, n: q.n, y: this.g.height(q.x, q.n) + 1 });

		this.measure(p.x, p.n);

		const [a, b] = pair.map(k => this.ways[k]), way = G.norm({ x: a[0] - b[0], n: a[1] - b[1] });
		const ends = pair.map((place, i) => {

			let end = null;

			for(let d = 0; d < this.lands.across; d += .5) {

				const q = G.add(p, G.mul(way, i === 0 ? -d : d));

				if(this.at(q.x, q.n) > 0) {
					return (this.place(q.x, q.n) === place) ? end : null;
				}

				end = q;

			}

			return null;

		});

		return ends.includes(null) ? null : { from: raised(ends[0]), at: raised(G.lerp(...ends, .5)), to: raised(ends[1]) };

	}

	// Ce que ni une étiquette ni un trait ne couvre sur la terre d'un lieu : ses parcelles, les planches et les jardins qui en sortent, et toutes
	// les serres, plus hautes que ce qui pousse autour d'elles. Chaque contour au ras du sol, puis à TALL mètres ou au sommet de la serre
	sown() {

		const G = ScenePlanGeometry, { TALL } = MapSceneBreak, { zones, beds, plots } = this.g, lands = [...zones.values()], out = ring => lands.every(zone => ring.some(p => G.inside(p, zone) === false));
		const more = [...beds.map(bed => this.g.corners(bed)), ...[...plots.values()].map(({ points }) => points)].filter(out);
		const shelters = [...plots.values()].filter(({ plot }) => plot.mode === 'greenhouse').map(({ plot, rectangle }) => [this.g.corners(rectangle), Math.max(TALL, G.greenhouse(plot.decorGreenhouse, rectangle.width).height)]);

		return [...[...lands, ...more].map(ring => [ring, TALL]), ...shelters].map(([ring, tall]) => [0, tall].map(lift => ring.map(p => this.lifted(p, lift))));

	}

	// Et ce que la personne a posé, rectangle par rectangle, du sol à son sommet. Un tracé ne se montre pas sur le fond, sauf quand elle le modifie
	posed() {

		const { decor } = this.s, edited = this.edited(), hidden = (e, { rectangle: { origin, u, length, w, width } }) => {
			const { x, n } = ScenePlanGeometry.add(origin, ScenePlanGeometry.add(ScenePlanGeometry.mul(u, length / 2), ScenePlanGeometry.mul(w, width / 2)));
			return edited.includes(e) === false && this.crossing.includes(e) && this.at(x, n) < MapSceneBreak.EDGE;
		};

		return decor.elements.flatMap(e => MapSceneDecor.footprint(e).pieces.filter(piece => hidden(e, piece) === false)
			.map(({ rectangle }) => ({ e, points: [0, e.height].flatMap(lift => MapSceneDecor.corners(rectangle).map(p => this.lifted(p, lift))) })));

	}

	lifted({ x, n }, lift) {
		return { x, n, y: this.g.height(x, n) + lift };
	}

	// L'encre des écriteaux (`--map-scene-ink`)
	static INK = '#5a3d22';
	// Les tirets d'un trait, DASHES au plus, chacun de DASH mètres avec l'espace qui le suit, et de DASH_PX pixels au moins
	static DASHES = 10;
	static DASH = 4;
	static DASH_PX = 9;

	// Le rayon des deux points d'un trait, vu de loin : une part de sa longueur, sans quoi ils se toucheraient
	static DOT = 10;

	// Ce que deux lieux voisins ont de plus que l'écart où l'affichage range deux îlots, au plus, pour que leur distance s'écrive, en mètres
	static BEYOND = 42;

	// Jusqu'où un trait cherche une terre de chaque côté de la frontière, et la hauteur de ce qui pousse sur une parcelle, en mètres
	static ACROSS = 40;
	static TALL = 3.5;

	// Les noms de jardins et de planches que le tri de la scène montre, en pixels du canevas : une distance leur laisse la place
	names(seen) {

		return [...this.s.plotLabels, ...this.s.bedLabels].filter(({ visible, element, userData: { size } }) => visible && size && element.style.visibility !== 'hidden').map(({ position, center, userData: { size: [w, h] } }) => {
			const [x, y] = seen({ x: position.x, y: position.y, n: -position.z });
			return [x - w * center.x, y - h * center.y, x + w * (1 - center.x), y + h * (1 - center.y)];
		});

	}

	// L'enseigne et les pancartes, piquets et poteaux compris, telles que la caméra les voit : quatre coins chacune, `room` mètres autour d'elle
	standing(camera, seen, room) {

		const { sign, boards } = this.s, p = this.probe, out = [], { width, height } = MapSceneBoards.BOARD;
		const add = ({ matrixWorld }, x0, x1, y0, y1, scale = 1) => {
			const more = room / scale;
			out.push(MapSceneBreak.shape([[x0 - more, y0 - more], [x1 + more, y0 - more], [x1 + more, y1 + more], [x0 - more, y1 + more]].map(([x, y]) => { p.set(x, y, 0).applyMatrix4(matrixWorld); return seen({ x: p.x, y: p.y, n: -p.z }); })));
		};

		if(sign?.readable()) {
			const boxes = sign.group.children.map(({ geometry }) => { if(geometry.boundingBox === null) geometry.computeBoundingBox(); return geometry.boundingBox; });
			add(sign.group, Math.min(...boxes.map(({ min }) => min.x)), Math.max(...boxes.map(({ max }) => max.x)), Math.min(...boxes.map(({ min }) => min.y)), Math.max(...boxes.map(({ max }) => max.y)));
		}

		for(const { board } of boards?.boards ?? []) add(board, -width / 2, width / 2, 0, height, board.scale.x);

		return out;

	}

	// Ce qui sépare une étiquette de son trait, et l'air qu'elle garde autour d'elle, en pixels
	static GAP = 11;
	static AIR = 3;

	// Les deux places d'une étiquette de `w` sur `h` pixels, au-dessus et au-dessous de son trait, ou à sa droite et à sa gauche : la part
	// d'elle qui se tient au point d'attache, comme le `center` d'un CSS2DObject
	static sides(w, h, beside) {
		const { GAP } = MapSceneBreak;
		return beside ? [[-GAP / w, .5], [1 + GAP / w, .5]] : [[.5, 1 + GAP / h], [.5, -GAP / h]];
	}

	// La taille des étiquettes dans la page, relue quand la largeur du canevas change : le corps du texte en dépend. Le rendu qui suit cache
	// celles qui n'ont pas de place
	size() {
		const elements = this.tags.map(({ label }) => label.element);
		elements.forEach(element => { element.style.display = ''; });
		this.s.labels.domElement.append(...elements);
		elements.map(({ offsetWidth, offsetHeight }) => [offsetWidth, offsetHeight]).forEach((size, i) => { this.tags[i].size = size; });
	}

	// Une forme convexe de l'écran et la boite qui la tient
	static shape(points) {
		const xs = points.map(([x]) => x), ys = points.map(([, y]) => y);
		return { points, box: [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)] };
	}

	static corners([x0, y0, x1, y1]) {
		return [[x0, y0], [x1, y0], [x1, y1], [x0, y1]];
	}

	// Deux formes convexes se touchent, un trait compris, quand aucun de leurs côtés ne les sépare
	static touches(a, b) {

		if(MapSceneBreak.disjoint(a.box, b.box)) {
			return false;
		}

		return [a, b].every(({ points }) => points.every(([x, y], i) => {
			const [u, v] = points[(i + 1) % points.length], [as, bs] = [a, b].map(shape => shape.points.map(([s, t]) => (s - x) * (v - y) - (t - y) * (u - x)));
			return Math.max(...as) >= Math.min(...bs) && Math.max(...bs) >= Math.min(...as);
		}));

	}

	// Un contour de l'écran, creux ou non, au ras du sol et à sa hauteur : la bande que balaie chacun de ses côtés de l'un à l'autre
	static swept([low, high]) {
		return { rings: [low, high], sides: low.map((p, i) => MapSceneBreak.shape([p, low[(i + 1) % low.length], high[(i + 1) % low.length], high[i]])), box: MapSceneBreak.shape([...low, ...high]).box };
	}

	// Une forme convexe passe sur un tel contour, ou se tient dedans
	static meets(own, { rings, sides, box }) {
		const at = ([x, y]) => ({ x, n: y });
		return MapSceneBreak.disjoint(own.box, box) === false && (rings.some(ring => ScenePlanGeometry.inside(at(own.points[0]), ring.map(at))) || sides.some(side => MapSceneBreak.touches(own, side)));
	}

	static disjoint(a, b) {
		return a[0] > b[2] || a[2] < b[0] || a[1] > b[3] || a[3] < b[1];
	}

	// Les parcelles et ce qui est posé, tels que la caméra les voit : ils se relisent quand elle bouge, et dès qu'un élément se pose, change ou se
	// retire, bien avant que la coupe ne se refasse
	grounds(camera, seen, width, height) {

		const { decor } = this.s;

		const laid = [...this.edited(), ...decor.elements.flatMap(e => [e, e.p.x, e.p.n, e.angle, e.width, e.depth, e.height, e.path, e.feet])];

		if(laid.length !== this.laid?.length || laid.some((value, i) => value !== this.laid[i])) {
			this.laid = laid;
			this.things = this.posed();
			this.view = null;
		}

		const shown = this.things.filter(({ e }) => e.root?.visible === true), view = [width, height, ...camera.projectionMatrix.elements, ...camera.matrixWorldInverse.elements].join();

		// Ce qu'un calque cache garde son contour tant que la vue ne bouge pas : il se remontre sans rien recompter
		const outline = thing => thing.outline ??= MapSceneBreak.shape(ScenePlanGeometry.hull(thing.points.map(seen).map(([x, n]) => ({ x, n }))).map(({ x, n }) => [x, n]));

		if(view !== this.view) {
			this.view = view;
			this.things.forEach(thing => { thing.outline = null; });
			this.grounded = { plots: this.plots.map(rings => MapSceneBreak.swept(rings.map(ring => ring.map(seen)))), things: shown.map(outline), shown: shown.length };
		} else if(shown.length !== this.grounded.shown) {
			this.grounded = { ...this.grounded, things: shown.map(outline), shown: shown.length };
		}

		return this.grounded;

	}

	frame(camera, canvas) {

		this.dress();

		if(this.marks === null) {
			return;
		}

		const T = this.T, p = this.probe ??= new T.Vector3(), mark = this.mark ??= new T.Object3D(), { covers, decor, photo } = this.s, { DASHES, DASH, DASH_PX, DOT, AIR, shape, corners, touches, meets } = MapSceneBreak;
		const width = canvas.clientWidth, height = canvas.clientHeight, pixel = 2 * MapScene.FRUSTUM / (height * camera.zoom), thick = 2.6 * pixel, [dashes, dots] = this.marks;
		const seen = ({ x, y, n }) => { p.set(x, y, -n).project(camera); return [(p.x + 1) / 2 * width, (1 - p.y) / 2 * height]; };

		// Le mode photo retire les étiquettes : le trait seul ne dirait rien
		dashes.visible = dots.visible = (photo !== true);

		if(photo) {
			return;
		}

		mark.rotation.order = 'YXZ';

		if(this.wide !== width) {
			this.wide = width;
			this.size();
		}

		// Ce que ni une étiquette ni son trait ne couvre, l'enseigne et les pancartes à six pixels près, et les outils de l'élément choisi.
		// L'étiquette peut passer sur le paysage quand le fond est étroit, jamais sur une parcelle ni sur ce que la personne a posé
		const { plots, things } = this.grounds(camera, seen, width, height);
		const panels = [...covers, ...(decor.toolsAt ? [decor.toolsAt] : []), ...this.names(seen)], raised = this.standing(camera, seen, 6 * pixel), taken = [...panels.map(box => shape(corners(box))), ...raised, ...things];
		const free = points => { const own = shape(points); return taken.every(other => touches(own, other) === false) && plots.every(plot => meets(own, plot) === false); };
		const around = ([x, y], center, [w, h]) => [x - w * center[0] - AIR, y - h * center[1] - AIR, x + w * (1 - center[0]) + AIR, y + h * (1 - center[1]) + AIR];

		// Une étiquette se tient contre son trait et non dessus : à côté quand il monte à l'écran, au-dessus ou au-dessous quand il est couché.
		// `across` essaie l'inverse, où elle en couvre un bout
		const held = ({ at, from, to }, { steep, size }, across) => {

			const spot = seen(at), [a, b] = [from, to].map(seen), rise = Math.abs(b[1] - a[1]) / (Math.abs(b[0] - a[0]) + 1), up = rise > ((steep === null) ? 1 : steep ? .75 : 1.35);

			if(free([a, b]) === false) {
				return null;
			}

			const center = MapSceneBreak.sides(...size, up !== across).find(center => { const box = around(spot, center, size); return box[0] >= 0 && box[1] >= 0 && box[2] <= width && box[3] <= height && free(corners(box)); });

			return (center === undefined) ? null : { at, from, to, up, center };

		};

		// Rien n'a bougé depuis l'image d'avant : chaque étiquette garde sa place, que des centaines d'essais ont cherchée
		const boxes = [...panels, ...raised.map(({ box }) => box)].flat().join(), still = (things === this.settled?.things && boxes === this.settled.boxes);
		this.settled = { things, boxes };

		this.tags.forEach((tag, rank) => {

			// Elle reste au plus court entre les deux lieux, et glisse le long de la coupe quand cette place est prise ou sort de la vue
			if(still === false) {
				tag.spot = null;
				for(const across of [false, true]) for(const stroke of tag.strokes) tag.spot ??= held(stroke, tag, across);
			}

			const { spot } = tag;

			tag.label.visible = (spot !== null);

			if(spot === null) {
				tag.at = null;
				mark.scale.setScalar(0);
				mark.updateMatrix();
				for(let i = 0; i < DASHES; i++) dashes.setMatrixAt(rank * DASHES + i, mark.matrix);
				for(let i = 0; i < 2; i++) dots.setMatrixAt(rank * 2 + i, mark.matrix);
				return;
			}

			// Elle y glisse, tant qu'en chemin elle ne quitte pas le fond ni ne passe sur quelque chose, et sinon y va d'un coup
			const slid = Object.fromEntries(['at', 'from', 'to'].map(end => { const goal = spot[end], last = tag.at?.[end] ?? goal; return [end, { x: last.x + (goal.x - last.x) * .16, y: last.y + (goal.y - last.y) * .16, n: last.n + (goal.n - last.n) * .16 }]; }));
			const over = Object.values(slid).every(({ x, n }) => this.at(x, n) <= 0) && free([seen(slid.from), seen(slid.to)]) && free(corners(around(seen(slid.at), spot.center, tag.size)));

			const { at, from, to } = tag.at = over ? slid : spot;

			// L'étiquette suivante s'écarte de là où celle-ci va, et non de là où elle passe : elle gardera la place qu'elle choisit tant que la vue ne
			// bouge plus
			taken.push(shape(corners(around(seen(spot.at), spot.center, tag.size))), shape([seen(spot.from), seen(spot.to)]));

			tag.steep = spot.up;
			tag.label.position.set(at.x, at.y, -at.n);
			tag.label.center.set(...spot.center);

			// Ses deux points tiennent sur le fond, contre le bord : le trait va du centre de l'un à celui de l'autre, chaque moitié à la pente de son sol
			const width = Math.hypot(to.x - from.x, to.n - from.n) || .01, dot = Math.min(thick * 1.9, width / DOT);
			const ends = [from, to].map(end => { const t = 2 * dot / width; return { x: end.x + (at.x - end.x) * t, y: end.y + (at.y - end.y) * t, n: end.n + (at.n - end.n) * t }; });
			const halves = [[ends[0], at], [at, ends[1]]].map(([a, b]) => ({ a, b, flat: Math.hypot(b.x - a.x, b.n - a.n) || .01, long: Math.hypot(b.x - a.x, b.n - a.n, b.y - a.y) || .01 })), long = halves[0].long + halves[1].long, count = Math.max(2, Math.min(DASHES, Math.round(long / Math.max(DASH, DASH_PX * pixel))));

			for(let i = 0; i < DASHES; i++) {

				const run = (i + .5) / count * long, second = (run > halves[0].long), { a, b, flat, long: half } = halves[Number(second)], t = (run - (second ? halves[0].long : 0)) / half;

				mark.rotation.set(0, Math.atan2(b.n - a.n, b.x - a.x), Math.atan2(b.y - a.y, flat));
				mark.scale.set((i < count) ? long / count * .62 : 0, 1, thick);
				mark.position.set(a.x + (b.x - a.x) * t, a.y + (b.y - a.y) * t, -a.n - (b.n - a.n) * t);
				mark.updateMatrix();
				dashes.setMatrixAt(rank * DASHES + i, mark.matrix);

			}

			ends.forEach((end, side) => {
				mark.position.set(end.x, end.y, -end.n);
				mark.scale.setScalar(dot);
				mark.updateMatrix();
				dots.setMatrixAt(rank * 2 + side, mark.matrix);
			});

		});

		dashes.instanceMatrix.needsUpdate = dots.instanceMatrix.needsUpdate = true;

	}

	// Laisse la place à `heir`, qui garde celle-ci pour le retour quand elle passe de la terre du paysage à celle des parcelles, ou l'inverse
	leave(heir) {

		if(heir.near === this.near) {
			heir.other ??= this.other;
			this.other = null;
			this.dispose(heir);
			return;
		}

		// Celle qu'elle gardait ne vaut plus : le décor a changé depuis, et `heir` en est une neuve
		this.other?.dispose();
		this.next?.dispose();
		this.other = this.next = null;
		heir.other = this;
		this.withdraw(heir);

	}

	// Quitte la scène sans rien perdre de ce qui la refait. `heir` reprend les matières déjà coupées, qui lisent les uniformes de la scène :
	// refaites, la carte graphique en recompilerait le nuanceur dans l'image même
	withdraw(heir = null) {

		this.removed = true;
		this.dress();

		for(const [material, trimmed] of this.trimmed) {
			if(heir === null || heir.trimmed.has(material)) {
				trimmed.dispose();
			} else {
				heir.trimmed.set(material, trimmed);
			}
		}

		this.trimmed.clear();

		this.s.scene?.remove(this.group);

		if(this.beasts.length > 0) {
			[...this.beasts, this.s.meadow].forEach(living => living.bar(null));
			this.beasts = [];
			this.uniforms.rMap.value = null;
		}

		this.tags.forEach(tag => {
			tag.label.element.remove();
			tag.at = null;
		});
		// Ses étiquettes se remettent dans la page et cherchent leur place quand elle revient
		this.wide = this.view = this.settled = null;
		this.shown = false;

	}

	dispose(heir = null) {

		this.next?.dispose();
		this.other?.dispose();

		// Celle qui attend son tour a déjà quitté la scène, où une autre se montre
		if(this.shown || this.removed === false) {
			this.withdraw(heir);
		}

		this.marks?.forEach(mesh => mesh.dispose());
		this.disposables.forEach(disposable => disposable.dispose());

	}

}

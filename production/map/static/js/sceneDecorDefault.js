/**
 * Le décor par défaut d'une structure qui n'a encore rien posé, repris du prototype de la scène (`landDecor()`) :
 * des bosquets et des arbres en lisière et dans les vides d'herbe. Seuls des éléments ponctuels s'y tirent, jamais un élément
 * qui se trace sur un parcours (haie, clôture, chemin, cours d'eau), ni un bâtiment, que la structure pose elle-même.
 *
 * Il ne suit que le parcellaire : ni le jour montré, ni l'écran, ni les noms, que la page publique ne reçoit pas. Le regard qui sert
 * à ne cacher aucune planche est celui de la caméra d'ouverture, dont l'azimut ne change pas. Chaque place a sa propre graine
 * (`spots()`), et les places se choisissent sans regarder les planches, à bonne distance les unes des autres (`spread()`) : une planche
 * ajoutée n'écarte que l'élément qu'elle touche ou qu'il cacherait, un autre le remplace ailleurs, et le reste ne bouge pas.
 *
 * Les éléments sont ceux du catalogue de pose (`MapSceneDecor.KITS`), montés par `MapSceneDecor` comme un décor posé, sans id.
 * Rien ne se pose sur une planche, une serre, une parcelle tracée ou cultivée en aplat, ni entre deux îlots, et rien ne
 * cache une planche. Les pancartes et l'enseigne se posent après ce décor et l'évitent, comme un décor posé (`MapSceneBoards`,
 * `MapSceneSign`).
 */
class MapSceneDecorDefault {

	// Les arbres du décor par défaut sont grossis : à l'échelle du site, un arbre à sa taille de catalogue se lit moins que son ombre.
	// Un bosquet y garde un seul massif : grossi, le bosquet de trois massifs couvrirait 30 m d'herbe d'un seul tenant. Un kit revient
	// autant de fois qu'il doit sortir
	static GROVES = ['massif', 'verger', 'buissons', 'massif', 'alignement', 'massif', 'buissons', 'verger'];
	static GROVE_SCALE = [1.3, 1.9];
	static GROVE_EVERY = 150;
	static GROVE_COUNT = [4, 12];
	static TREES = ['arbre', 'fruitier', 'arbre'];
	static TREE_SCALE = [1.2, 1.9];
	static TREE_EVERY = 200;
	static TREE_COUNT = [3, 8];

	// L'écart entre deux places de bosquet, entre une place d'arbre et une place de bosquet, et entre deux places d'arbre, en mètres :
	// deux éléments ne s'y touchent que par un coin, et à leur plus grande taille
	static GROVE_APART = 20;
	static TREE_ASIDE = 14;
	static TREE_APART = 12;

	// Une place par carré de STEP mètres, dans l'îlot ou en lisière, à EDGE_OUT mètres au-delà
	static STEP = 6;
	static EDGE_OUT = [8, 14];

	constructor({ decor, plan, geometry, eye }) {

		const G = ScenePlanGeometry;

		this.decor = decor;
		this.geometry = geometry;
		this.structure = plan.structure;

		this.away = G.norm({ x: -eye.x, n: eye.z });
		this.slope = eye.y / Math.hypot(eye.x, eye.z);

		this.beds = geometry.beds.filter(bed => bed.greenhouse === false);
		this.glass = [...geometry.plots.values()].filter(({ plot }) => plot.mode === 'greenhouse').map(({ rectangle }) => rectangle);

		// Un jardin sans tracé ni planche, cultivé en aplat, couvre toute sa parcelle
		const bedded = new Set(geometry.beds.map(bed => bed.plot));
		const placed = new Set(plan.places.map(place => place.bed));
		const sown = new Set(plan.beds.filter(bed => placed.has(bed.id)).map(bed => bed.plot));

		this.plots = [...geometry.plots.values()].filter(({ plot, drawn }) => drawn || (sown.has(plot.id) && bedded.has(plot.id) === false)).map(({ points }) => points);
		this.zones = [...geometry.zones.values()];
		this.folds = geometry.land.folds().map(fold => [G.sub(fold.center, G.mul(fold.along, fold.length / 2)), G.add(fold.center, G.mul(fold.along, fold.length / 2))]);

		// Ce qu'un volume ne doit pas cacher : chaque planche tous les trois mètres
		this.watched = geometry.beds.flatMap(bed => Array.from({ length: Math.ceil(bed.length / 3) + 1 }, (_, i) => G.add(G.add(bed.origin, G.mul(bed.w, bed.width / 2)), G.mul(bed.u, Math.min(bed.length, i * 3)))));

		this.elements = [];

	}

	/**
	 * Les bosquets et les arbres seuls, en lisière du foncier et dans ses vides d'herbe : un groupe pour GROVE_EVERY mètres de
	 * pourtour, un arbre pour TREE_EVERY. Une place d'arbre s'écarte de toutes les places de bosquet, plantées ou non : un bosquet qui
	 * change de place n'en chasse aucun arbre.
	 */
	draw() {

		const B = MapSceneDecorDefault;
		const land = this.geometry.land;
		const perimeter = land.islands.reduce((sum, island) => sum + MapSceneDecor.loopLength(island.hull), 0);
		const count = (every, [min, max]) => Math.max(min, Math.min(max, Math.round(perimeter / every)));

		const spots = land.islands.map(island => this.spots(island));
		const groves = spots.map(list => B.spread(list, B.GROVE_APART));
		const trees = spots.map((list, i) => B.spread(list.filter(({ p }) => B.clear(p, groves[i], B.TREE_ASIDE)), B.TREE_APART));

		this.plant(groves, B.GROVES, B.GROVE_SCALE, count(B.GROVE_EVERY, B.GROVE_COUNT));
		this.plant(trees, B.TREES, B.TREE_SCALE, count(B.TREE_EVERY, B.TREE_COUNT));

		return this.elements;

	}

	/**
	 * Les places d'un îlot, par rang : une par carré de STEP mètres, là où elle tombe dans son enveloppe ou en lisière. Les carrés se
	 * comptent depuis l'équateur et le méridien d'origine : une parcelle ajoutée décale le centre du plan, et chaque carré garde
	 * pourtant sa place sur le terrain. Sa graine, tirée de son rang et de sa colonne, donne tout ce qui distingue la place : son point
	 * dans le carré, son rang, et de quoi choisir l'essence, la taille, l'angle et la forme de ce qui s'y plante.
	 */
	spots(island) {

		const G = ScenePlanGeometry;
		const B = MapSceneDecorDefault;
		const [near, far] = B.EDGE_OUT.map(by => ScenePlanLand.swollen(island.hull, by));
		const [lngs, lats] = [0, 1].map(axis => far.map(q => this.geometry.unproject(q)[axis]));

		// Un degré de longitude et un de latitude, en mètres du plan, comptés depuis son centre
		const [lng0, lat0] = this.geometry.unproject({ x: 0, n: 0 });
		const [lng1, lat1] = this.geometry.unproject({ x: 1, n: 1 });
		const real = (lng, lat) => ({ x: (lng - lng0) / (lng1 - lng0), n: (lat - lat0) / (lat1 - lat0) });

		// Un degré de longitude se mesure au milieu de sa rangée, et non au centre du plan
		const height = B.STEP / 110540;
		const spots = [];

		for(let row = Math.floor(Math.min(...lats) / height); row * height < Math.max(...lats); row++) {

			const width = B.STEP / (111320 * Math.cos((row + .5) * height * Math.PI / 180));

			for(let column = Math.floor(Math.min(...lngs) / width); column * width < Math.max(...lngs); column++) {

				const r = MapSceneCrops.random(this.structure + Math.imul(column, 0x9E3779B1) + Math.imul(row, 0x85EBCA6B));
				const at = real((column + r()) * width, (row + r()) * height);
				const edge = (G.inside(at, island.hull) === false);

				if(edge && (G.inside(at, near) || G.inside(at, far) === false)) {
					continue;
				}

				spots.push({ p: G.add(at, island.offset), edge, rank: r(), kit: r(), size: r(), angle: Math.floor(r() * 24) * Math.PI / 12, seed: Math.floor(r() * 2 ** 31) });

			}

		}

		return spots.sort((a, b) => a.rank - b.rank);

	}

	static clear(p, spots, apart) {
		return spots.every(spot => (spot.p.x - p.x) ** 2 + (spot.p.n - p.n) ** 2 >= apart ** 2);
	}

	// Les places, prises par rang, dont chacune est à `apart` mètres au moins de toute place déjà prise
	static spread(spots, apart) {

		const kept = [];

		for(const spot of spots) {
			if(MapSceneDecorDefault.clear(spot.p, kept, apart)) {
				kept.push(spot);
			}
		}

		return kept;

	}

	/**
	 * Plante `wanted` éléments sur les places de chaque îlot, prises îlot après îlot, à tour de rôle : prises d'un seul tas, elles iraient
	 * presque toutes au plus grand. La place suivante d'un îlot remplace celle où rien ne tient.
	 */
	plant(islands, kits, scale, wanted) {

		let left = wanted;
		let waiting = islands;

		while(left > 0 && waiting.length > 0) {

			waiting = waiting.filter(spots => {

				const planted = (left > 0 && this.plantNext(spots, kits, scale));
				left -= planted ? 1 : 0;

				return planted;

			});

		}

	}

	/**
	 * Plante l'élément de la première place où il tient, retirée de la liste avec celles qui la précèdent, et dit s'il y en avait une.
	 * Un élément ne se monte, pour connaitre son emprise, que si son seul point est déjà libre.
	 */
	plantNext(spots, kits, [low, high]) {

		while(spots.length > 0) {

			const { p, edge, kit, size, angle, seed } = spots.shift();
			const e = Object.assign(MapSceneDecor.element(kits[Math.floor(kit * kits.length)], p), { angle, size: low + size * (high - low), seed });

			if(this.fits(MapSceneDecor.rectangle({ ...e, width: 0, depth: 0 }), 0, edge) === false) {
				continue;
			}

			this.decor.build(e);

			if(this.fits(MapSceneDecor.rectangle(e), e.height, edge)) {
				this.elements.push(e);
				return true;
			}

			this.decor.drop(e);

		}

		return false;

	}

	// Un contour étroit passe entre les points sondés d'une emprise sans y poser un seul sommet : ses côtés la coupent
	static straddles(points, corners) {
		return points.some((q, i) => corners.some((c, j) => MapSceneDecorDefault.crosses(q, points[(i + 1) % points.length], c, corners[(j + 1) % 4])));
	}

	static crosses(a, b, c, d) {

		const side = (p, q, r) => (q.x - p.x) * (r.n - p.n) - (q.n - p.n) * (r.x - p.x);

		return side(a, b, c) * side(a, b, d) < 0 && side(c, d, a) * side(c, d, b) < 0;

	}

	static grown(rectangle, by) {

		const G = ScenePlanGeometry;

		return { origin: G.sub(rectangle.origin, G.add(G.mul(rectangle.u, by), G.mul(rectangle.w, by))), w: rectangle.w, u: rectangle.u, width: rectangle.width + 2 * by, length: rectangle.length + 2 * by };

	}

	// Un volume cache le sol derrière lui sur sa hauteur divisée par la pente du regard
	hides(rectangle, height) {

		const G = ScenePlanGeometry;
		const long = (rectangle.length > rectangle.width);
		const radius = Math.min(rectangle.length, rectangle.width) / 2 + .5;
		const count = Math.ceil(Math.max(rectangle.length, rectangle.width) / (radius * 2));
		const middle = MapSceneBoards.center(rectangle);
		const axis = long ? rectangle.u : rectangle.w;
		const reach = height / this.slope + radius;
		const span = reach + Math.max(rectangle.length, rectangle.width);
		const close = this.watched.filter(q => Math.abs(q.x - middle.x) < span && Math.abs(q.n - middle.n) < span);

		return Array.from({ length: count }, (_, i) => G.add(middle, G.mul(axis, (i + .5 - count / 2) * radius * 2))).some(c => close.some(q => {
			const d = G.sub(q, c);
			const along = G.dot(d, this.away);
			return along > 0 && along < reach && Math.abs(d.x * this.away.n - d.n * this.away.x) < radius;
		}));

	}

	/**
	 * L'îlot dont l'emprise porte un point, ou null hors de toute emprise. Le décor par défaut se tient dans l'emprise des îlots,
	 * à MARGIN de leurs parcelles, et non dans la portée où l'utilisateur pose (`MapSceneDecor.islandOf()`) : tiré pour habiller
	 * les parcelles, il n'a rien à faire loin d'elles dans le pré.
	 */
	islandOf(p) {

		const G = ScenePlanGeometry;
		const land = this.geometry.land;

		return land.islands.find(island => G.inside(p, island.plateau) && land.at(G.sub(p, island.offset)) === island) ?? null;

	}

	/**
	 * Une emprise tient : sur un seul îlot et loin de la ligne qui le sépare d'un autre, hors de toute parcelle tracée ou cultivée en
	 * aplat, à cinq mètres des planches et des serres, sans cacher de planche. En lisière (`edge`), elle reste aussi à trois mètres de
	 * toute zone ; dans l'îlot, elle peut tenir sur l'herbe d'une zone.
	 */
	fits(rectangle, height, edge) {

		const G = ScenePlanGeometry;
		const D = MapSceneDecor;
		const corners = D.corners(rectangle);
		const middle = MapSceneBoards.center(rectangle);
		const probes = [...corners, middle, ...corners.map((q, i) => G.lerp(q, corners[(i + 1) % 4], .5))];
		const islands = new Set(probes.map(p => this.islandOf(p)));

		if(islands.has(null) || islands.size > 1 || this.folds.some(([a, b]) => G.distanceToSegment(middle, a, b) <= Math.max(rectangle.width, rectangle.length) / 2 + 2)) {
			return false;
		}

		if(probes.some(q => this.plots.some(points => G.inside(q, points))) || this.plots.some(points => points.some(q => G.inside(q, corners)) || MapSceneDecorDefault.straddles(points, corners))) {
			return false;
		}

		if(edge && probes.some(q => this.zones.some(points => G.inside(q, points) || Math.min(...points.map((a, i) => G.distanceToSegment(q, a, points[(i + 1) % points.length]))) < 3))) {
			return false;
		}

		const grown = MapSceneDecorDefault.grown(rectangle, 5);

		return this.beds.every(bed => D.overlaps(bed, grown) === false) &&
			this.glass.every(other => D.overlaps(other, grown) === false) &&
			this.hides(rectangle, height) === false;

	}

}

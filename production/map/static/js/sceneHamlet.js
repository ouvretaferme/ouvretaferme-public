/**
 * Les bâtiments de l'IGN dans le paysage (`MapSceneLandscape`). La BD TOPO en donne la sorte, le contour et la hauteur du sol à la
 * gouttière : le corps se pose sur ce contour, à cette hauteur. L'usage, la hauteur du toit, sa couverture et les étages n'y sont pas
 * pour tous : ce qui manque, les ouvertures et les teintes se tirent de la sorte et de la surface.
 *
 * Un contour en L ou en T se découpe en ailes (`wings()`), chacune un corps à deux pans dont le toit entre dans celui de l'aile
 * qui la porte. Tous les corps sont les instances d'un même volume : les ouvertures, les tuiles et le bardage se peignent en mètres dans
 * le nuanceur, sans un triangle de plus. Leur ombre se peint sur le sol, partout où le paysage se voit : la carte d'ombre de la scène
 * n'en couvre que le milieu.
 */
class MapSceneHamlet {

	// Les sortes que la BD TOPO donne aux bâtiments
	static KINDS = ['maison', 'hangar', 'serre', 'eglise'];

	// La part de son rectangle qu'une pièce remplit pour ne plus se couper, celle d'un contour où un autre bâtiment occupe un creux, et
	// la distance sous laquelle une coupe rejoint un coin voisin, en mètres
	static WHOLE = .9;
	static SHARED = .97;
	static SNAP = .9;

	// Le plus d'ailes d'un bâtiment, et la plus petite, en mètres de côté et en part du contour
	static WINGS = 5;
	static WING = { side: 1.7, part: .035 };

	// Ce qui sépare les murs alignés de deux corps qui se touchent, en mètres
	static INSET = .04;

	// Les ouvertures, en mètres. Une travée porte la largeur visée, puis ce que les angles en gardent ; un mur n'en compte pas plus de onze
	static BAYS = { cabane: [Infinity, 0], maison: [3.1, .4], grange: [5.5, 0], hangar: [5.5, 0], eglise: [4.2, 0] };
	static MAXIMUM = 11;
	static FLOOR = 2.7;
	static WINDOW = { half: .54, shutters: 1.05, top: 2.2, foot: .85, eave: .85 };
	static DOOR = { half: .64, top: 2.15 };
	static GATE = { half: 1.7, top: 3.6 };

	// Ce que devient chaque sorte. `pitch` est la pente du toit par largeur du corps, relevée sur les bâtiments dont l'IGN donne aussi
	// le faitage, et `rise` la plus grande hauteur de toit, en mètres ; `high` la hauteur d'un corps que l'IGN ne mesure pas
	static USES = {
		cabane: { code: 0, pitch: [[4, .7], [Infinity, .5]], rise: 2, high: 2.4 },
		maison: { code: 1, pitch: [[4, .9], [7, .7], [10, .58], [Infinity, .5]], rise: 4.5, high: 4.6 },
		grange: { code: 2, pitch: [[10, .6], [14, .5], [Infinity, .37]], rise: 5, high: 5 },
		hangar: { code: 3, pitch: [[10, .34], [Infinity, .2]], rise: 4, high: 5 },
		eglise: { code: 4, pitch: [[Infinity, 1]], rise: 7, high: 8 }
	};

	static TILE = 0;
	static SLATE = 1;
	static METAL = 2;

	// Les pentes, en hauteur de toit par largeur de corps, où celle de l'IGN se suit : plus plat, il a souvent relevé deux fois la
	// gouttière ; plus raide, le sommet est celui d'une tour ou d'une antenne
	static SLOPES = { low: .08, high: .7 };

	// La hauteur d'un étage, en mètres, hors de laquelle le nombre d'étages de l'IGN ne va pas avec ses murs
	static STOREY = { low: 2.2, high: 4.5 };

	static WALLS = {
		cabane: ['#a9835a', '#8f7657', '#b59a74'],
		maison: ['#efe3cc', '#f2ebdc', '#e6d2b0', '#dccbb0', '#ecd9c4'],
		grange: ['#d5c6ab', '#c9b895', '#dccbb0'],
		hangar: ['#c4c8c2', '#b3bdb4', '#d2ccbc'],
		eglise: ['#d9ceb8']
	};
	static COVERS = [
		['#c4694a', '#b95f42', '#cc7a56', '#ae5a44'],
		['#66727f', '#5d6873', '#747b80'],
		['#a7b0b3', '#98a19f', '#b4b3a8']
	];

	// L'IGN donne un mur et une route à un ou deux mètres près : ce que le mur garde du bord de la route, et de combien il recule au plus,
	// en mètres
	static ROAD = { gap: .3, most: 3 };

	// Le soleil de la mi-octobre, vers l'est, le haut et le sud. Il éclaire les murs et les pans toute l'année : à celui de la date, un
	// versant nord perdait un dixième de sa clarté de juin à décembre, et un toit changeait de teinte avec la semaine
	static SUN = 'vec3(.286, .831, .476)';

	// De combien, en mètres, un mur s'allonge au plus dans une pente. Au-delà, le terrain de la scène est trop raide pour porter un
	// bâtiment, et un pan de vingt mètres se lirait comme une tour
	static BANK = 4;

	// Les ombres portées : la carte de distances où elles se lisent, l'écart qu'elle code de part et d'autre d'un bord en mètres, et le
	// mouvement du soleil, en mètres au pied d'un toit de huit, sous lequel elles ne se refont pas
	static SHADE = 2048;
	static RANGE = 2.5;
	static MOVED = .8;

	constructor(landscape) {
		this.L = landscape;
		this.T = landscape.T;
		this.bodies = [];
		this.cells = new Map();
		this.aim = null;
		this.cast = null;
		this.texture = null;
		this.drawing = false;
	}

	// --- La découpe d'un contour

	/**
	 * Les ailes d'un contour, la plus grande d'abord, chacune en `{ x, n, u, length, width, host, side }` : son centre, la direction de son
	 * faitage, ses côtés, puis l'aile qui la porte, `end` quand elle y entre par son pignon et `long` quand elle s'y adosse. Le contour se
	 * coupe à ses angles rentrants, le long d'un de ses murs, tant qu'une pièce s'écarte de son rectangle.
	 */
	static wings(points, whole = MapSceneHamlet.WHOLE) {

		const G = ScenePlanGeometry, { WINGS, WING } = MapSceneHamlet, total = G.area(points);
		const sum = points.reduce((s, a, i) => { const b = points[(i + 1) % points.length]; return s + a.x * b.n - b.x * a.n; }, 0);
		const read = ring => { const rect = G.minRectangle(ring), area = G.area(ring); return { ring, rect, area, miss: rect.length * rect.width - area, done: area >= whole * rect.length * rect.width }; };
		const pieces = [read(sum < 0 ? [...points].reverse() : points)];

		while(pieces.length < WINGS) {

			const piece = pieces.filter(p => p.done === false).sort((a, b) => b.miss - a.miss)[0];

			if(piece === undefined) {
				break;
			}

			const best = MapSceneHamlet.cuts(piece.ring).map(cut => cut.map(read)).map(cut => ({ cut, score: cut[0].miss + cut[1].miss - .5 * Math.max(cut[0].area, cut[1].area) })).sort((a, b) => a.score - b.score)[0];

			if(best === undefined) {
				piece.done = true;
				continue;
			}

			// Un redan trop petit pour faire une aile se perd, le reste garde son mur droit
			const kept = best.cut.filter(p => p.area >= Math.max(5, WING.part * total) && p.rect.width >= WING.side);
			pieces.splice(pieces.indexOf(piece), 1, ...(kept.length ? kept : [{ ...piece, done: true }]));

		}

		const left = pieces.sort((a, b) => b.area - a.area).map(p => MapSceneHamlet.fit(p.ring, p.rect)), out = [left.shift()];

		while(left.length) {

			// L'aile qui touche le mieux ce qui est déjà posé, par lequel de ses quatre côtés
			const found = left.flatMap(wing => out.flatMap((other, host) => MapSceneHamlet.sides(wing).map(side => ({ wing, host, side, share: [-.4, -.2, 0, .2, .4].filter(part => MapSceneHamlet.within(other, side.at(part, .6), .3)).length })))).sort((a, b) => b.share - a.share || a.host - b.host)[0];
			const { wing, host, side, share } = found;

			left.splice(left.indexOf(wing), 1);

			if(share < 3) {
				out.push(wing);
				continue;
			}

			// La profondeur part de l'aile porteuse, la largeur la longe
			const { x, n } = wing, depth = side.gable ? wing.length : wing.width, span = side.gable ? wing.width : wing.length, to = side.out;

			out.push((depth > .5 * span && depth > 3) ? { x, n, u: to, length: depth, width: span, host, side: 'end' } : { x, n, u: { x: to.n, n: -to.x }, length: span, width: depth, host, side: 'long' });

		}

		return out;

	}

	// Les coupes d'un contour en deux, de chacun de ses angles rentrants au mur d'en face, dans le prolongement d'un de ses deux murs
	static cuts(ring) {

		const G = ScenePlanGeometry, { SNAP } = MapSceneHamlet, count = ring.length, out = [], cross = (a, b) => a.x * b.n - a.n * b.x;

		for(let i = 0; i < count; i++) {

			const v = ring[i], into = G.norm(G.sub(v, ring[(i + count - 1) % count])), from = G.norm(G.sub(ring[(i + 1) % count], v));

			if(cross(into, from) > -.3) {
				continue;
			}

			for(const d of [into, G.mul(from, -1)]) {

				let hit = null;
				for(let k = 1; k < count - 1; k++) {
					const j = (i + k) % count, a = ring[j], e = G.sub(ring[(j + 1) % count], a), side = cross(d, e);
					if(Math.abs(side) < 1e-6) continue;
					const far = cross(G.sub(a, v), e) / side, along = cross(G.sub(a, v), d) / side;
					if(far > .3 && along > -1e-6 && along < 1 + 1e-6 && far < (hit?.far ?? Infinity)) hit = { far, k, p: G.add(v, G.mul(d, far)) };
				}

				if(hit === null) {
					continue;
				}

				const near = [hit.k, hit.k + 1].find(k => k > 1 && k < count - 1 && G.length(G.sub(ring[(i + k) % count], hit.p)) < SNAP), at = k => ring[(i + k) % count], span = (k0, k1) => Array.from({ length: k1 - k0 + 1 }, (_, k) => at(k0 + k));
				const pair = (near === undefined) ? [[...span(0, hit.k), hit.p], [hit.p, ...span(hit.k + 1, count)]] : [span(0, near), span(near, count)];

				if(pair.every(part => part.length > 2 && G.area(part) > .1)) {
					out.push(pair);
				}

			}

		}

		return out;

	}

	// Le rectangle d'une pièce, chaque côté posé à la moyenne du mur qu'il remplace : un mur de biais ne le fait pas déborder d'autant
	static fit(ring, { origin, u, w, length, width }) {

		const G = ScenePlanGeometry, local = ring.map(p => { const d = G.sub(p, origin); return [G.dot(d, u), G.dot(d, w)]; });
		const mean = (key, size) => {
			const low = [], high = [];
			for(const part of [.1, .3, .5, .7, .9]) {
				const at = part * size, hits = local.flatMap((a, i) => { const b = local[(i + 1) % local.length]; return (a[1 - key] > at) === (b[1 - key] > at) ? [] : [a[key] + (b[key] - a[key]) * (at - a[1 - key]) / (b[1 - key] - a[1 - key])]; });
				if(hits.length) { low.push(Math.min(...hits)); high.push(Math.max(...hits)); }
			}
			return [low, high].map(list => list.reduce((s, v) => s + v, 0) / list.length);
		};
		const [a0, a1] = mean(0, width), [b0, b1] = mean(1, length), { x, n } = G.add(origin, G.add(G.mul(u, (a0 + a1) / 2), G.mul(w, (b0 + b1) / 2)));
		const wing = { x, n, host: null, side: null };

		return (a1 - a0 >= b1 - b0) ? { ...wing, u, length: a1 - a0, width: b1 - b0 } : { ...wing, u: w, length: b1 - b0, width: a1 - a0 };

	}

	/**
	 * Les quatre côtés d'un corps dans l'ordre où le nuanceur les compte (`z` tourne le dos à `w`), chacun avec sa direction du dehors et
	 * `at(part, away)`, le point du mur à `part` de sa largeur depuis son milieu, `away` mètres devant lui.
	 */
	static sides({ x, n, u, length, width }) {
		const w = { x: -u.n, n: u.x };
		return [[{ x: u.n, n: -u.x }, u, width, length, false], [w, u, width, length, false], [u, { x: u.n, n: -u.x }, length, width, true], [{ x: -u.x, n: -u.n }, { x: u.n, n: -u.x }, length, width, true]].map(([out, along, depth, wide, gable]) => ({
			out, wide, gable, at: (part, away) => { const far = depth / 2 + away; return { x: x + out.x * far + along.x * part * wide, n: n + out.n * far + along.n * part * wide }; }
		}));
	}

	static within({ x, n, u, length, width }, p, margin = 0) {
		const dx = p.x - x, dn = p.n - n;
		return Math.abs(dx * u.x + dn * u.n) <= length / 2 + margin && Math.abs(dn * u.x - dx * u.n) <= width / 2 + margin;
	}

	// Le chemin d'une aile large de `span` jusqu'au mur de celle qui la porte, depuis son milieu et dans la direction `to` : de biais, le
	// plus long de ses deux bords
	static reach({ x, n, u, length, width }, from, to, span) {
		const G = ScenePlanGeometry, w = { x: -u.n, n: u.x }, across = { x: -to.n, n: to.x }, end = Math.abs(G.dot(to, u)) > Math.abs(G.dot(to, w)), axis = end ? u : w, speed = G.dot(to, axis);
		return Math.max(...[-.5, .5].map(part => (-Math.sign(speed) * (end ? length : width) / 2 - G.dot(G.sub(G.add(from, G.mul(across, part * span)), { x, n }), axis)) / speed));
	}

	// Ce qu'un corps couvre au-dessus d'un point, du pied au toit, en mètres
	static cover(body, p) {
		const { x, n, u, width, high, rise, lean } = body, across = (p.n - n) * u.x - (p.x - x) * u.n;
		return MapSceneHamlet.within(body, p, .02) ? high + rise * (lean ? .5 + across / width : 1 - 2 * Math.abs(across) / width) : -Infinity;
	}

	// Jusqu'où un corps cache ce qui se dresse en p, à un regard qui vient de `to` et baisse de `fall` par mètre. Un pan de toit monte ou descend
	// d'un trait : il cache le plus à son bord ou à son faite. Ses débords et son épaisseur sont ceux que lui donne le nuanceur
	// (`material()`), les mêmes pour une serre ou une flèche
	static veil({ x, n, u, length, width, high, rise, lean, ground }, p, to, fall) {

		const [rake, eave, thick] = [Math.min(.35, .05 * width), Math.min(.42, .06 * width), .1], G = ScenePlanGeometry, w = { x: -u.n, n: u.x }, from = G.sub(p, { x, n });
		const [along, across, headway, drift] = [G.dot(from, u), G.dot(from, w), G.dot(to, u), G.dot(to, w)];
		const spans = [[along, headway, length / 2 + rake], [across, drift, width / 2 + eave]].map(([at, speed, edge]) => [-edge, edge].map(side => (side - at) / speed).sort((a, b) => a - b));
		const [near, far] = [Math.max(0, ...spans.map(([near]) => near)), Math.min(...spans.map(([, far]) => far))];
		const roof = at => high + thick + rise * (lean ? Math.min(1, .5 + at / width) : 1 - 2 * Math.abs(at) / width);

		return Math.max(...[near, far, -across / drift, (width / 2 - across) / drift].filter(d => d >= near && d <= far).map(d => ground + roof(across + drift * d) - d * fall));

	}

	// Ce que l'IGN sait d'un bâtiment (`LandscapeLib::getBuilding()`), le toit en mètres. Une tuile lue sans lui, une valeur absente ou
	// une couverture inconnue laissent la règle générale
	static known([usage = null, ridge = 0, cover = null, floors = 0] = []) {
		const { TILE, SLATE, METAL } = MapSceneHamlet;
		return { usage, ridge: ridge / 10, cover: { tuile: TILE, ardoise: SLATE, zinc: METAL }[cover] ?? null, floors };
	}

	// Une emprise de cabane sous plus de quatre mètres de mur est une tour ou un corps de maison étroit, pas un abri de planches. L'usage
	// de l'IGN départage ce que la surface confond : un grand logement n'est pas une grange, une petite annexe n'est pas une maison
	static use(kind, area, width, high, usage = null) {
		if(kind !== 'maison') return kind;
		const use = (area < 22 && high <= 4) ? 'cabane' : (width >= 15) ? 'hangar' : (area > 260) ? 'grange' : 'maison';
		if(usage === 'logement') return (use === 'cabane') ? use : 'maison';
		if((usage === 'agricole' || usage === 'annexe') && area < 60 && high <= 4) return 'cabane';
		if(usage === 'agricole' && use === 'maison') return 'grange';
		return (usage === 'activite' && use === 'grange') ? 'hangar' : use;
	}

	static pitch(use, width) { return MapSceneHamlet.USES[use].pitch.find(([under]) => width < under)[1]; }

	// --- Les modèles

	models(add, plain) {

		const L = this.L, building = { family: 'building' };

		this.corps = add('corps', this.volume(), { ...building, material: this.material(), attributes: { pForm: o => o.form, pOpen: o => o.open, pWall: o => o.wall, pRoof: o => o.roof } });

		// La souche se pose en travers du faitage, et la flèche sur la tour
		this.cheminee = add('cheminee', L.soup([['#b98f77', L.box(-.5, 0, -.5, .5, .86, .5, true).slice(2)], ['#8d6f60', L.box(-.62, .86, -.62, .62, 1, .62, true)]]), { ...building, material: plain, min: 4.5, echo: true });
		const top = [0, 1, 0], foot = [[-.56, 0, .56], [.56, 0, .56], [.56, 0, -.56], [-.56, 0, -.56]];
		this.fleche = add('fleche', L.soup([['#5d6873', [[foot[0], foot[1], top], [foot[1], foot[2], top]]], ['#6c7884', [[foot[2], foot[3], top], [foot[3], foot[0], top]]]]), { ...building, material: plain, echo: true });

		// Une serre en tunnel, fermée à ses deux bouts, d'un gris vert qui ne brille pas plus que les tunnels de la structure
		const arch = (t, z) => [Math.cos(t) * .5, Math.sin(t), z], steps = Array.from({ length: 8 }, (_, k) => [k / 8 * Math.PI, (k + 1) / 8 * Math.PI]);
		const along = (z0, z1) => steps.flatMap(([a, b]) => [[arch(a, z1), arch(a, z0), arch(b, z0)], [arch(a, z1), arch(b, z0), arch(b, z1)]]);
		this.serre = add('serre', L.soup([['#d9ded6', along(-.5, .5)], ['#c9cfc5', steps.flatMap(([a, b]) => [[[0, 0, .5], arch(a, .5), arch(b, .5)], [[0, 0, -.5], arch(b, -.5), arch(a, -.5)]])]]), { ...building, material: plain });

	}

	/**
	 * Un corps d'un mètre : quatre murs, deux pans et l'épaisseur de leurs bords, vingt-six triangles. `pPart` dit de chaque sommet la
	 * hauteur où le nuanceur le porte (le pied, la gouttière, le faitage, le bord du toit, sa crête, puis leur dessous) et de chaque face
	 * ce qu'elle est (un long pan de mur, un pignon, un pan du toit, un bord).
	 */
	volume() {

		const T = this.T, at = [], parts = [], [FOOT, GUTTER, RIDGE, EAVE, CREST, EAVE_LOW, CREST_LOW] = [0, 1, 2, 3, 4, 5, 6], [LONG, GABLE, ROOF, EDGE] = [0, 1, 2, 3];
		const face = (kind, ...corners) => { for(let i = 1; i < corners.length - 1; i++) for(const [x, role, z] of [corners[0], corners[i], corners[i + 1]]) { at.push(x, 0, z); parts.push(role, kind); } };

		for(const s of [-.5, .5]) {
			face(LONG, [-.5, FOOT, s], [.5, FOOT, s], [.5, GUTTER, s], [-.5, GUTTER, s]);
			face(GABLE, [s, FOOT, -.5], [s, FOOT, .5], [s, GUTTER, .5], [s, RIDGE, 0], [s, GUTTER, -.5]);
			face(ROOF, [-.5, EAVE, s], [.5, EAVE, s], [.5, CREST, 0], [-.5, CREST, 0]);
			face(EDGE, [-.5, EAVE, s], [.5, EAVE, s], [.5, EAVE_LOW, s], [-.5, EAVE_LOW, s]);
			for(const z of [-.5, .5]) face(EDGE, [s, EAVE, z], [s, CREST, 0], [s, CREST_LOW, 0], [s, EAVE_LOW, z]);
		}

		const geometry = new T.BufferGeometry();
		geometry.setAttribute('position', new T.Float32BufferAttribute(at, 3));
		geometry.setAttribute('normal', new T.Float32BufferAttribute(at.map((_, i) => i % 3 === 1 ? 1 : 0), 3));
		geometry.setAttribute('pPart', new T.Float32BufferAttribute(parts, 2));

		return geometry;

	}

	material() {

		const { T, L } = this, tone = hex => { const c = new T.Color(hex); return 'vec3('+ [c.r, c.g, c.b].map(v => v.toFixed(4)).join() +')'; }, f = v => v.toFixed(2);
		const { WINDOW, DOOR, GATE } = MapSceneHamlet;
		const material = new T.MeshToonMaterial({ gradientMap: L.s.decor.material.gradientMap, side: T.DoubleSide });
		// Les normales se lisent sur la face : le nuanceur donne sa pente à chaque toit
		material.flatShading = true;

		material.onBeforeCompile = shader => {

			// `pForm` : la hauteur du toit, l'usage, les travées et la porte (`pack()`), un tirage. `pOpen` : ce qui s'ouvre sur chaque côté
			// (`pierce()`). `pWall` et `pRoof` : une teinte, puis la longueur qui entre dans l'aile porteuse, et la couverture, plus un demi pour
			// un toit à un seul pan
			const shared = `flat varying vec4 vForm;
flat varying vec4 vOpen;
flat varying vec4 vWall;
flat varying vec4 vRoof;
flat varying vec4 vBody;
varying vec3 vAt;
`;

			shader.vertexShader = `attribute vec2 pPart;
attribute vec4 pForm;
attribute vec4 pOpen;
attribute vec4 pWall;
attribute vec4 pRoof;
` + shared + shader.vertexShader.replace('#include <begin_vertex>', `#include <begin_vertex>
	vec3 size = vec3(length(instanceMatrix[0].xyz), length(instanceMatrix[1].xyz), length(instanceMatrix[2].xyz));
	float rise = pForm.x, lean = step(.25, fract(pRoof.w)), role = pPart.x, face = pPart.y, side = sign(position.z), back = lean * step(position.z, -.25);
	float slope = rise / (size.z * mix(.5, 1., lean)), eave = min(.42, .06 * size.z);
	// Un pignon contre un autre bâtiment n'a pas de débord : il entrerait dans son toit
	float rake = ((int(position.x > 0. ? pOpen.z : pOpen.w) >> 22) & 1) == 1 ? .02 : min(.35, .05 * size.z);
	bool crest = role == 2. || role == 4. || role == 6.;
	vec3 at = position * size;
	at.y = role < .5 ? -1.5 : role < 1.5 ? size.y : crest ? size.y + rise : size.y - slope * eave * (1. - back);
	if(crest) at.z = -.5 * lean * size.z;
	if(role > 2.5) {
		at.x += sign(position.x) * rake;
		at.z += side * eave * (1. - back);
		if(crest || back < .5) at.y += role < 4.5 ? .1 : -.12;
	}
	// Derrière un toit à un seul pan, le mur monte jusqu'au faitage
	if(back > .5 && face == 2.) face = 0.;
	transformed = at / size;
	vAt = at;
	vForm = pForm; vOpen = pOpen; vWall = pWall; vRoof = pRoof; vBody = vec4(size, face);`);

			shader.fragmentShader = shared + MapScene.HASH + `// La part d'un pixel large de p que couvre une bande, puis un rectangle, de demi-côté r autour de zéro
float bSpan(float d, float r, float p) { return clamp((r - abs(d)) / p + .5, 0., 1.) * min(1., 2. * r / p); }
float bBlock(vec2 d, vec2 r, vec2 p) { return bSpan(d.x, r.x, p.x) * bSpan(d.y, r.y, p.y); }

vec3 bWall(vec3 at, vec3 px, float use, float seed) {

	bool gable = vBody.w > .5;
	float high = vBody.y, wide = gable ? vBody.z : vBody.x, u = gable ? at.z : at.x, y = at.y;
	vec2 p = vec2(gable ? px.z : px.x, px.y);
	// Un masque passe 2^23, où un flottant n'a plus de demi : lui en ajouter un pour l'arrondir ouvrirait la travée voisine
	int pack = int(vForm.z), side = gable ? (at.x > 0. ? 2 : 3) : (at.z > 0. ? 0 : 1), mask = int(side == 0 ? vOpen.x : side == 1 ? vOpen.y : side == 2 ? vOpen.z : vOpen.w);
	int many = (pack >> (gable ? 11 : 7)) & 15;
	float cell = wide / float(many), i = clamp(floor((u + wide * .5) / cell), 0., float(many - 1)), x = u + wide * .5 - (i + .5) * cell;
	bool low = y > 0. && ((mask >> int(i)) & 1) == 1, up = ((mask >> (int(i) + 11)) & 1) == 1, door = low && (pack & 7) == side && ((pack >> 3) & 15) == int(i);
	float floors = float((pack >> 15) & 7), base = float((pack >> 18) & 31) * .1;
	float fine = 1. - smoothstep(.05, .14, max(p.x, p.y));
	vec3 c = vWall.rgb, white = ${tone('#f6f3ea')}, glass = ${tone('#7f9ba6')}, dark = ${tone('#4c4640')};

	if(use == 0.) {
		c *= 1. - .2 * fine * bSpan(abs(fract(u / .22) - .5) - .5, .08, p.x / .22);
		if(door) c = mix(c, c * .55, bBlock(vec2(x, y - base - min(${f(DOOR.top)}, high - .3) * .5), vec2(min(.45, wide * .3), min(${f(DOOR.top)}, high - .3) * .5), p));
	}

	if(use == 1.) {
		float tall = high / floors, j = min(floors - 1., floor(y / tall)), tint = floor(seed * 4.);
		vec3 shutter = tint < 1. ? ${tone('#7d98a3')} : tint < 2. ? ${tone('#7c9a80')} : tint < 3. ? ${tone('#a96f55')} : ${tone('#c9bfa9')};
		if(door && j == 0.) {
			float top = min(${f(DOOR.top)}, high - .3);
			c = mix(c, white, bBlock(vec2(x, y - base - top * .5), vec2(${f(DOOR.half)}, top * .5 + .1), p));
			c = mix(c, shutter * .8, bBlock(vec2(x, y - base - top * .5 + .04), vec2(${f(DOOR.half - .14)}, top * .5), p));
		} else if(y < high && (j == 0. ? low : up)) {
			float top = min(j * tall + min(${f(WINDOW.top)}, tall - .3), high - ${f(WINDOW.eave)}), foot = min(j * tall + ${f(WINDOW.foot)}, top - .7);
			vec2 d = vec2(x, y - (top + foot) * .5), r = vec2(${f(WINDOW.half)}, (top - foot) * .5);
			if(cell > ${f(2 * WINDOW.shutters + .3)}) c = mix(c, shutter, bBlock(vec2(abs(d.x) - .8, d.y), vec2(.25, r.y - .04), p));
			c = mix(c, white, bBlock(d, r, p));
			c = mix(c, glass, bBlock(d, r - .11, p));
			c = mix(c, white, fine * bBlock(d, vec2(.035, r.y - .11), p));
		}
		if(gable && ((mask >> 23) & 1) == 1) c = mix(c, glass * .8, bBlock(vec2(u, y - high - .45), vec2(.32, .4), p));
		c *= mix(.87, 1., clamp((y - .4) / p.y + .5, 0., 1.));
	}

	if(use == 2.) {
		c *= 1. + fine * .09 * (meadowHash(vec2(floor(u / .55 + .5 * mod(floor(y / .32), 2.)), floor(y / .32))) - .5) * 2.;
		if(door) {
			vec2 r = vec2(min(${f(GATE.half)}, cell * .4), min(high - .5, ${f(GATE.top)}) * .5), d = vec2(x, y - base - r.y);
			c = mix(c, ${tone('#e6dcc6')}, bBlock(vec2(d.x, d.y - .1), r + vec2(.22, .1), p));
			c = mix(c, ${tone('#8a5f3d')} * (1. - .25 * fine * bSpan(abs(fract(u / .3) - .5) - .5, .08, p.x / .3)), bBlock(d, r, p));
			c = mix(c, dark, bBlock(d, vec2(.05, r.y), p));
		} else if(low && y < high) {
			c = mix(c, dark, bBlock(vec2(x, y - high * .6), vec2(.32, .45), p));
		}
	}

	if(use == 3.) {
		float lintel = high - .7;
		c *= 1. - .13 * (1. - smoothstep(.08, .22, p.x)) * bSpan(abs(fract(u / .8) - .5) - .5, .16, p.x / .8);
		c = mix(c, ${tone('#b9b5aa')}, clamp((.9 - y) / p.y + .5, 0., 1.));
		// Sur le devant, des travées ouvertes ou des portes coulissantes ; ailleurs, un bandeau qui laisse passer le jour
		if(low && gable == false && seed < .5) c = mix(c, dark * (.8 + .5 * smoothstep(0., lintel, y)), bBlock(vec2(x, y - lintel * .5), vec2(cell * .5 - .16, lintel * .5), p));
		else if(low) c = mix(c, ${tone('#7f8f8b')}, bBlock(vec2(x, y - (high - 1.7) * .5), vec2(min(1.9, cell * .42), (high - 1.7) * .5), p));
		if(up && y < high) c = mix(c, ${tone('#e2e6df')}, bBlock(vec2(x, y - high + 1.05), vec2(cell * .5, .35), p));
	}

	if(use == 4.) {
		// La baie d'un clocher est sous sa flèche, celle d'une nef à mi-mur
		bool tower = vForm.x < .1;
		float tall = tower ? .95 : min(1.7, high * .22);
		c *= 1. + fine * .08 * (meadowHash(vec2(floor(u / .6 + .5 * mod(floor(y / .34), 2.)), floor(y / .34))) - .5) * 2.;
		vec2 d = vec2(x, y - (tower ? high - 1.5 : high * .56));
		if(up && y < high) c = mix(c, glass * .7, bBlock(d, vec2(.42 * (d.y > tall - .45 ? 1. - .6 * pow(clamp((d.y - tall + .45) / .45, 0., 1.), 2.) : 1.), tall), p));
		if(door) {
			c = mix(c, white * .82, bBlock(vec2(x, y - base - 1.55), vec2(1.15, 1.6), p));
			c = mix(c, ${tone('#7a5233')}, bBlock(vec2(x, y - base - 1.4), vec2(.9, 1.4), p));
		}
	}

	// L'ombre que le débord du toit porte sur le mur, et le pied, qui touche la terre
	if(gable == false) c *= 1. - .2 * clamp((y - high + .55) / .35, 0., 1.);
	return c * mix(.74, 1., smoothstep(-.1, .7, y));

}

vec3 bRoof(vec3 at, vec3 px, float use, float seed) {

	float cover = floor(vRoof.w), ridge = fract(vRoof.w) > .25 ? -.5 * vBody.z : 0., s = abs(at.z - ridge), fall = ridge < 0. ? vBody.z : vBody.z * .5, pz = max(px.z, .001);
	float fine = 1. - smoothstep(.05, .15, max(px.x, pz)), mid = 1. - smoothstep(.12, .5, max(px.x, pz)), row = cover == ${MapSceneHamlet.TILE}. ? .42 : .3;
	vec3 c = vRoof.rgb;

	if(cover == ${MapSceneHamlet.METAL}.) {
		c *= 1. - .14 * mid * bSpan(abs(fract(at.x) - .5) - .5, .07, px.x);
		if(use == 3. && vBody.z > 9.) c = mix(c, ${tone('#dfe7e3')}, .75 * bBlock(vec2(mod(at.x + vBody.x * .5, 6.) - 3., s - fall * .52), vec2(.55, fall * .24), vec2(px.x, pz)));
	} else {
		c *= 1. - .2 * fine * smoothstep(.55, 1., fract(s / row));
		c *= 1. + .11 * mid * (meadowHash(vec2(floor(at.x / .9), floor(s / (row * 2.)) + (at.z > ridge ? 0. : 50.) + floor(seed * 89.))) - .5);
		c = mix(c, c * 1.16, bSpan(s, .17, pz));
	}

	return c;

}

vec3 bPaint(vec3 at, vec3 up) {
	vec3 px = max(fwidth(at), vec3(.001));
	float light = dot(up, ${MapSceneHamlet.SUN}), use = floor(vForm.y + .5);
	if(vBody.w < 1.5) return bWall(at, px, use, vForm.w) * mix(.88, 1.03, smoothstep(-.5, .8, light));
	// Deux pans que le soleil prend pareil gardent un ton d'écart : le faitage reste lisible sous tous les angles
	vec3 c = vBody.w > 2.5 ? vRoof.rgb * .7 : bRoof(at, px, use, vForm.w);
	return c * mix(.76, 1.07, smoothstep(.1, .98, light)) * (at.z < 0. ? .95 : 1.02);
}
` + shader.fragmentShader.replace('#include <clipping_planes_fragment>', `#include <clipping_planes_fragment>
	// Ce qui entre dans l'aile porteuse n'a pas de débord : il sortirait de son pignon
	if(vWall.w > 0. && vAt.x > vBody.x * .5 - vWall.w && abs(vAt.z) > vBody.z * .5 + .03) discard;`).replace('#include <emissivemap_fragment>', `diffuseColor.rgb *= bPaint(vAt, inverseTransformDirection(normal, viewMatrix));
#include <emissivemap_fragment>`);

		};
		material.customProgramCacheKey = () => 'landscape-hamlet';

		L.recede(material);
		L.disposables.push(material);

		return material;

	}

	// --- La pose

	/**
	 * Un bâtiment de l'IGN dont `points` est le contour se pose. Dans la structure ou contre un décor, non : la BD TOPO porte aussi ceux de la
	 * structure. Entre deux lieux, il tient entier sur la terre du sien ou ne se pose pas (`MapSceneBreak`).
	 */
	static stands(L, points) {
		return points.every(({ x, n }) => L.outside(x, n) >= MapSceneMeadow.RING + 1 && L.decor(x, n) >= 1 && L.inside(x, n) && L.break?.clear(x, n) !== false);
	}

	/**
	 * Pose les bâtiments de l'IGN.
	 */
	*sow() {

		const { L } = this, G = ScenePlanGeometry, { SHARED } = MapSceneHamlet, kept = [];

		for(const o of L.objects) {

			if(MapSceneHamlet.KINDS.includes(o.kind) === false || o.points.length < 3) {
				continue;
			}

			if(MapSceneHamlet.stands(L, o.points) === false) {
				continue;
			}

			const xs = o.points.map(p => p.x), ns = o.points.map(p => p.n);

			// Ses coins ramenés à mi-chemin de son milieu : dans l'emprise d'un autre, ils disent qu'il l'occupe et non qu'il la touche
			const middle = G.mul(o.points.reduce(G.add), 1 / o.points.length), heart = o.points.map(p => G.add(p, G.mul(G.sub(middle, p), .5)));

			// Le hasard d'un bâtiment est à lui, comme celui d'un arbre (`toss()`) : un toit garde sa couleur d'une semaine à l'autre
			const r = MapSceneCrops.random(o.seed);

			kept.push({ ...MapSceneHamlet.known(o.building), kind: o.kind, size: o.size, points: o.points, heart, area: G.area(o.points), box: [Math.min(...xs), Math.max(...xs), Math.min(...ns), Math.max(...ns)], draws: [r(), r(), r(), r()] });

		}
		yield;

		// Les bâtiments qui se touchent font un ensemble, sous une même couverture : celle du plus grand
		const touches = (a, b) => a.points.some(p => b.points.some((q, i) => G.distanceToSegment(p, q, b.points[(i + 1) % b.points.length]) < .7));
		const head = house => { while(house.with !== undefined) house = house.with; return house; };
		kept.sort((a, b) => b.area - a.area).forEach((house, rank) => { house.rank = rank; });

		for(const house of kept) {

			const [x0, x1, n0, n1] = house.box;
			house.near = kept.filter(other => other !== house && other.box[0] < x1 + 1 && other.box[1] > x0 - 1 && other.box[2] < n1 + 1 && other.box[3] > n0 - 1);

			for(const other of house.near) {
				if(other.rank > house.rank && (touches(house, other) || touches(other, house))) {
					const [first, second] = [head(house), head(other)].sort((a, b) => a.rank - b.rank);
					if(first !== second) {
						second.with = first;
					}
					// Une tour que l'IGN donne à part, contre une église et plus haute qu'elle, en est le clocher
					if(house.kind === 'eglise' && house.size > 0 && other.kind !== 'serre' && other.area < 110 && other.size > house.size + 3) {
						other.steeple = true;
					}
				}
			}
			yield;

		}

		// L'IGN donne souvent une église en plusieurs contours : un ensemble n'a qu'un clocher, le sien ou celui que porte son plus grand corps
		for(const house of kept.filter(house => house.steeple)) {
			head(house).belfry ??= house;
		}

		// Sa couverture est la première que l'IGN connait, du plus grand au plus petit
		for(const house of kept) {
			head(house).shared ??= house.cover;
		}
		yield;

		for(const house of kept) {

			// Un voisin dans un creux du contour : le corps s'y arrête, même pour un creux que l'œil négligerait
			let wings = MapSceneHamlet.wings(house.points);
			if(house.near.some(other => wings.some(wing => other.heart.filter(p => MapSceneHamlet.within(wing, p)).length > 1))) {
				wings = MapSceneHamlet.wings(house.points, SHARED);
			}

			const [main] = wings;

			// Un contour de points confondus n'a pas de côtés, et rien ne se compare à ce qu'il en reste
			if((main.length >= 1.5 && main.width >= 1.5) === false) {
				continue;
			}

			Object.assign(house, { wings, use: house.steeple ? 'eglise' : MapSceneHamlet.use(house.kind, house.area, main.width, house.size, house.usage), head: head(house) });
			wings.forEach(wing => this.withdraw(wing, house.near));
			house.high = (house.size > 0) ? Math.max(2, house.size) : MapSceneHamlet.USES[house.use]?.high;

			// Le pied d'un bâtiment est son sol le plus bas : dans une pente, le terrain d'amont passerait par-dessus son toit
			if(house.use !== 'serre') {
				const soils = house.points.map(p => L.g.height(p.x, p.n));
				house.high += Math.max(0, Math.min(MapSceneHamlet.BANK, Math.max(...soils) - Math.min(...soils) + .8 - house.high));
			}

			if(house.use === 'serre') {
				this.tunnels(house);
			} else if(house.steeple) {
				this.stand(house);
				this.tower(main, house.high, house);
			} else {
				this.raise(house);
			}

			yield;

		}

		for(const body of this.bodies) {

			if(body.item?.open) {
				this.pierce(body);
			}

			if(body.chimney) {
				this.vent(body);
			}

			yield;

		}

		if(this.bodies.length > 0) {
			this.follow(L.s.shown);
			yield* this.draw();
		}

	}

	// Un corps qui mord sur une route s'arrête à son bord : le mur qui y entre le plus recule, puis le suivant. Trop étroit pour y perdre sa
	// moitié, il recule entier, si aucun de ses voisins `near` n'est derrière. Celui que la route traverse garde sa place
	withdraw(wing, near = []) {

		const { ROAD } = MapSceneHamlet, G = ScenePlanGeometry, { x, n, length, width } = wing, whole = { length, width };
		let slid = 0;

		for(let turn = 0; turn < 4; turn++) {

			const { out, gable, bites } = MapSceneHamlet.sides(wing).map(({ out, gable, at }) => ({ out, gable, bites: [-.5, -.25, 0, .25, .5].map(part => at(part, 0)).map(p => Math.max(0, ROAD.gap - this.L.lane(p.x, p.n))) }))
				.reduce((worst, side) => (side.bites.reduce((a, b) => a + b) > worst.bites.reduce((a, b) => a + b)) ? side : worst);
			const deep = Math.max(...bites), depth = gable ? 'length' : 'width';

			if(deep === 0) {
				return;
			}

			const lost = whole[depth] - wing[depth] + deep, thin = lost > whole[depth] / 2, move = G.mul(out, thin ? -deep : -deep / 2);
			const pushes = thin && MapSceneHamlet.sides(wing).some(side => [-.5, 0, .5].some(part => near.some(({ points }) => G.inside(side.at(part, 0), points) === false && G.inside(G.add(side.at(part, 0), move), points))));

			if(lost + slid > ROAD.most || pushes) {
				Object.assign(wing, { x, n, length, width });
				return;
			}

			if(thin) {
				slid += deep;
			} else {
				wing[depth] -= deep;
			}

			wing.x += move.x;
			wing.n += move.n;

		}

	}

	// Le pied commun à toutes les pièces d'un bâtiment : son sol le plus bas, là d'où l'IGN compte la hauteur
	stand({ points }) {
		this.ground = Math.min(...points.map(p => this.L.g.height(p.x, p.n)));
		this.shown = null;
		// Ce que toutes ses pièces ont en commun, pour sortir de terre ensemble (`MapSceneArrival`)
		this.house = { x: points[0].x, n: points[0].n, y: this.ground };
	}

	// Une pièce d'un bâtiment. `add()` retient le dernier pied tiré au bord du paysage : toutes les pièces reprennent celui de la première,
	// et le bâtiment s'efface entier. L'enseigne ne cache aucun bâtiment : c'est elle qui s'écarte (`MapSceneSign.lodge()`)
	put(kind, x, n, length, high, width, turn, tint, lift = 0) {
		const { L } = this;
		if(this.shown !== null) L.foot = { ...this.shown, x, n };
		const item = L.add(kind, x, n, length, turn, tint, high / length, 0, width);
		this.shown ??= L.foot;
		if(item !== null) Object.assign(item, { y: this.ground + lift, hidden: false, house: this.house });
		return item;
	}

	// Range un corps posé, avec les cases de vingt mètres d'où ses voisins le trouvent
	keep(body) {

		// Quatre mètres de plus : la place qu'un arbre demande autour de lui (`clear()`)
		const reach = Math.hypot(body.length, body.width) / 2 + 4, cell = v => Math.floor(v / 20);

		this.bodies.push(body);
		for(let i = cell(body.x - reach); i <= cell(body.x + reach); i++) for(let j = cell(body.n - reach); j <= cell(body.n + reach); j++) {
			const key = i + ' ' + j;
			if(this.cells.has(key) === false) this.cells.set(key, []);
			this.cells.get(key).push(body);
		}

	}

	// Ce que les autres corps couvrent au-dessus d'un point, en altitude
	covered(p, except) {
		return (this.cells.get(Math.floor(p.x / 20) + ' ' + Math.floor(p.n / 20)) ?? []).reduce((top, body) => body === except ? top : Math.max(top, body.ground + MapSceneHamlet.cover(body, p)), -Infinity);
	}

	// Si aucun mur n'est à moins de `r` mètres
	clear(x, n, r) {
		return (this.cells.get(Math.floor(x / 20) + ' ' + Math.floor(n / 20)) ?? []).every(body => MapSceneHamlet.within(body, { x, n }, r) === false);
	}

	tunnels(house) {

		const { wings: [{ x, n, u, length, width }], high, draws } = house, count = Math.max(1, Math.round(width / 8.5)), wide = width / count, w = { x: -u.n, n: u.x };
		const tall = Math.max(2.2, Math.min(4.6, wide * .48, high ? high + 1.2 : Infinity));

		this.stand(house);

		for(let k = 0; k < count; k++) {
			const off = (k + .5) * wide - width / 2, center = { x: x + w.x * off, n: n + w.n * off };
			// L'arche s'ouvre en travers de la longueur
			if(this.put(this.serre, center.x, center.n, wide, tall, length, Math.atan2(u.n, u.x) + Math.PI / 2, .96 + draws[0] * .08) !== null) {
				this.keep({ ...center, u, length, width: wide, high: tall * .6, rise: tall * .4, lean: false, ground: this.ground });
			}
		}

	}

	raise(house) {

		const { L } = this, G = ScenePlanGeometry, { wings, use, head, near, draws: [d0, d1, d2, d3] } = house, { USES, WALLS, COVERS, TILE, SLATE, METAL, INSET, SLOPES } = MapSceneHamlet;
		const { code } = USES[use], pick = (list, draw) => list[Math.floor(draw * list.length)], color = hex => new this.T.Color(hex).toArray(), turn = u => Math.atan2(u.n, u.x);
		// Une annexe basse peut seule se couvrir de tôle à côté d'une maison
		const annex = use === 'cabane' && d1 < .3 && (head === house || house.high + 1 < (head.high ?? 0));
		const cover = (use === 'hangar' || annex) ? house.cover ?? METAL : head.shared ?? ((use === 'eglise' || head.draws[1] > .84) ? SLATE : TILE);
		const wall = color(pick(WALLS[use], d2)), roof = color(pick(COVERS[cover], head.draws[3])), tint = .96 + head.draws[0] * .06;
		// Le toit mesuré est celui du plus grand corps : les ailes en prennent la pente
		const slope = house.ridge / wings[0].width, measured = use !== 'eglise' && slope > SLOPES.low && slope < SLOPES.high, most = measured ? Infinity : USES[use].rise;
		const beside = near.filter(other => other.wings !== undefined && other.high >= house.high - .4);

		this.stand(house);

		for(const [k, wing] of wings.entries()) {

			let { x, n, u, length, width } = wing, high = house.high, lean = wing.side === 'long', join = 0, rise;
			const host = wing.host === null ? null : wings[wing.host], pitch = measured ? 2 * slope : MapSceneHamlet.pitch(use, width);

			if(lean) {
				// Un appentis prolonge vers le bas le pan de l'aile qui le porte, et la touche
				const w = { x: -u.n, n: u.x }, more = MapSceneHamlet.reach(host, wing, w, length) + .05 - width / 2;
				lean = Math.abs(more) < 1.5;
				if(lean) {
					width += more;
					x += w.x * more / 2;
					n += w.n * more / 2;
				}
			}

			if(lean) {
				high = Math.max(Math.min(1.9, high - .3), high - .32 * width);
				rise = house.high - high;
			} else {
				rise = Math.min(most, pitch * width / 2, host ? host.rise - .04 : Infinity);
			}

			// Une aile en retour entre dans le toit qui la porte jusqu'où il atteint son faitage, et de quoi fermer l'angle d'un mur de biais
			if(wing.side === 'end') {
				const across = Math.abs(G.dot(u, host.u));
				join = (across < .75 && host.lean === false) ? Math.min(host.width / 2, rise / (host.rise / (host.width / 2)) + across * width / 2) : Math.min(1, host.width / 3);
				const more = Math.max(0, Math.min(length / 2 + 1.5, MapSceneHamlet.reach(host, wing, u, width)) + join - length / 2);
				length += more;
				x += u.x * more / 2;
				n += u.n * more / 2;
			}

			// Chaque corps un peu plus court que son voisin : deux murs dans le même plan clignoteraient
			const trim = INSET * (k + Math.floor(d3 * 3));
			length -= trim;
			width -= trim;

			// Un corps étroit au pied d'un plus haut s'y adosse d'un seul pan, son bord haut contre lui. Le contour du voisin dit où il
			// touche, et son corps s'il s'y tient encore un mur : la découpe a pu en laisser un bout
			if(wing.side !== 'long' && width < 6 && use !== 'eglise') {
				const to = MapSceneHamlet.sides({ x, n, u, length, width }).slice(0, 2).find(side => [-.3, 0, .3].every(part => beside.some(other => (width < 4.5 || other.high > house.high + 1) && G.inside(side.at(part, .8), other.points)) && this.covered(side.at(part, .5)) > this.ground + house.high - .4));
				if(to !== undefined) {
					lean = true;
					u = { x: to.out.n, n: -to.out.x };
					rise = Math.min(.36 * width, 2);
				}
			}

			Object.assign(wing, { rise, lean });

			const item = this.put(this.corps, x, n, length, high, width, turn(u), tint);

			if(item === null) {
				return;
			}

			item.form = [rise, code, 0, d0];
			item.open = [0, 0, 0, 0];
			item.wall = [...wall, join];
			item.roof = [...roof, cover + (lean ? .5 : 0)];
			const body = { x, n, u, length, width, high, rise, lean, use, item, floors: house.floors, ground: this.ground, door: k === 0, chimney: null };
			this.keep(body);

			if(k > 0) {
				continue;
			}

			if(use === 'maison' && lean === false && length > 6) {
				const at = (d2 < .5 ? 1 : -1) * (length / 2 - .8);
				body.chimney = this.put(this.cheminee, x + u.x * at - u.n * .35, n + u.n * at + u.x * .35, .62, 1.5, .8, turn(u), tint, high + rise - .65);
			}

			// Un clocher que l'IGN ne donne pas reste dans l'emprise, à l'un des pignons
			if(use === 'eglise' && (head.belfry ??= house) === house) {
				const size = Math.max(2.6, Math.min(5, width * .48)), at = (d0 < .5 ? 1 : -1) * (length / 2 - size / 2 - .15);
				this.tower({ x: x + u.x * at, n: n + u.n * at, u, length: size, width: size }, high + rise + size * .5, house);
			}

		}

	}

	// Un clocher : une tour haute de `high` jusqu'à sa flèche
	tower({ x, n, u, length, width }, high, { draws: [seed, , wall], head }) {

		const { WALLS, COVERS, SLATE, USES } = MapSceneHamlet, pick = (list, draw) => new this.T.Color(list[Math.floor(draw * list.length)]).toArray(), turn = Math.atan2(u.n, u.x), tint = .96 + head.draws[0] * .06;
		const rise = Math.min(9, 1.5 * Math.min(length, width)), item = this.put(this.corps, x, n, length, high, width, turn, tint);

		if(item === null) {
			return;
		}

		item.form = [.05, USES.eglise.code, 0, seed];
		item.open = [0, 0, 0, 0];
		item.wall = [...pick(WALLS.eglise, wall), 0];
		item.roof = [...pick(COVERS[SLATE], head.draws[3]), SLATE];
		this.put(this.fleche, x, n, length, rise, width, turn, tint, high);
		this.keep({ x, n, u, length, width, high, rise, lean: false, spire: true, use: 'eglise', item, ground: this.ground, door: false });

	}

	// --- Les ouvertures

	/**
	 * Ce que chaque travée d'un côté peut ouvrir, en `{ bay, bit, half, low, high }` : un cadre centré sur la travée, du bas au haut, et le
	 * rang de ce qu'il ouvre dans le masque du côté. Les mêmes cotes que `bWall()`.
	 */
	static openings({ use, width, length, high, rise, lean, spire, floors: known = 0 }, index, door) {

		const { BAYS, MAXIMUM, FLOOR, STOREY, WINDOW, DOOR, GATE } = MapSceneHamlet, gable = index > 1, wide = gable ? width : length, [aim, margin] = BAYS[use];
		const one = gable && (use === 'hangar' || use === 'eglise'), bays = one ? 1 : Math.min(MAXIMUM, Math.max(1, Math.floor((wide - margin) / aim))), cell = wide / bays;
		const floors = Math.min(7, Math.max(1, known ? Math.min(Math.max(known, Math.ceil(high / STOREY.high)), Math.floor(high / STOREY.low)) : Math.floor((high + .7) / FLOOR)));
		const out = [], add = (bit, half, low, top) => { for(let bay = 0; bay < bays; bay++) if(half <= cell / 2 && top > low) out.push({ bay, bit: bit + bay, half, low, high: top }); };

		if(door) {
			if(use === 'cabane') add(0, Math.min(.45, wide * .3), 0, Math.min(DOOR.top, high - .3));
			if(use === 'maison') add(0, DOOR.half, 0, Math.min(DOOR.top, high - .3) + .1);
			if(use === 'grange') add(0, Math.min(GATE.half, cell * .4) + .22, 0, Math.min(high - .5, GATE.top) + .2);
			if(use === 'eglise' && gable) add(0, 1.15, 0, 3.15);
			return { bays, floors, cell, list: out };
		}

		if(use === 'maison') {
			const tall = high / floors;
			for(let j = 0; j < floors; j++) {
				const top = Math.min(j * tall + Math.min(WINDOW.top, tall - .3), high - WINDOW.eave);
				add(j ? MAXIMUM : 0, cell > 2 * WINDOW.shutters + .3 ? WINDOW.shutters : WINDOW.half, Math.min(j * tall + WINDOW.foot, top - .7), top);
			}
			if(gable && lean === false && rise > 1.7) out.push({ bay: null, bit: 23, half: .32, low: high + .05, high: high + .85 });
		}
		if(use === 'grange') add(0, .32, high * .6 - .45, high * .6 + .45);
		if(use === 'hangar') {
			add(0, gable ? Math.min(1.9, cell * .42) : cell / 2 - .16, 0, high - .7);
			if(gable === false) add(MAXIMUM, cell / 2, high - 1.4, high - .7);
		}
		if(use === 'eglise' && spire) add(MAXIMUM, .42, high - 2.45, high - .55);
		else if(use === 'eglise' && gable === false) add(MAXIMUM, .42, high * .56 - Math.min(1.7, high * .22), high * .56 + Math.min(1.7, high * .22));

		return { bays, floors, cell, list: out };

	}

	/**
	 * Ouvre un corps là où rien ne coupe l'ouverture : ni un autre corps, ni son toit, ni le terrain qui monte. Le masque d'un côté porte
	 * une travée par rang, le rez-de-chaussée d'abord, puis les étages, son mitoyen (22) et la lucarne du pignon (23).
	 */
	pierce(body) {

		const { L } = this, { use, item, ground } = body, { MAXIMUM } = MapSceneHamlet, sides = MapSceneHamlet.sides(body), earth = p => L.g.height(p.x, p.n) - ground;
		const drawn = [item.form[3] * 7.13 % 1, item.form[3] * 31.7 % 1];
		const spot = (side, cell, { bay }, across) => bay === null ? across / side.wide : ((bay + .5) * cell + across) / side.wide - .5;
		const clear = (side, cell, o, base = 0) => [.05, .6].every(away => [-1, -.5, 0, .5, 1].every(k => {
			const p = side.at(spot(side, cell, o, k * o.half), away);
			return earth(p) - base < (o.low > 0 ? o.low : .3) && this.covered(p, body) - ground < o.low + base;
		}));

		const masks = sides.map((side, i) => {

			const { cell, list } = MapSceneHamlet.openings(body, i, false), blocked = new Set(), free = new Set();
			for(const o of list) (clear(side, cell, o) ? free : blocked).add(o.bit);

			let mask = 0;
			for(const bit of free) if(blocked.has(bit) === false && this.opens(use, i, bit, cell, drawn)) mask += 2 ** bit;
			if([-.3, 0, .3].filter(part => this.covered(side.at(part, .7), body) - ground > body.high - .6).length > 1) mask += 2 ** 22;

			return mask;

		});

		// La porte : au pignon d'une église, sinon sur un long pan, sinon à un pignon
		const entry = { side: 4, bay: 0, base: 0 }, order = (body.door && use !== 'hangar') ? this.fronts(use, sides) : [];

		for(const i of order) {

			const { cell, bays, list } = MapSceneHamlet.openings(body, i, true), aim = Math.floor(drawn[0] * bays), base = o => Math.max(0, Math.min(3.1, Math.round(earth(sides[i].at(spot(sides[i], cell, o, 0), .25)) * 10) / 10));
			const found = list.filter(o => o.high + base(o) < body.high && clear(sides[i], cell, { ...o, low: 0 }, base(o)) && this.covered(sides[i].at(spot(sides[i], cell, o, 0), 1.2), body) === -Infinity).sort((a, b) => Math.abs(a.bay - aim) - Math.abs(b.bay - aim))[0];

			if(found !== undefined) {
				Object.assign(entry, { side: i, bay: found.bay, base: base(found) });
				// La travée porte la porte : son rang s'ouvre, quoi que la fenêtre qu'elle remplace ait donné
				if(Math.floor(masks[i] / 2 ** found.bay) % 2 === 0) masks[i] += 2 ** found.bay;
				break;
			}

		}

		const long = MapSceneHamlet.openings(body, 0, false), gable = MapSceneHamlet.openings(body, 2, false);

		// Un hangar s'ouvre d'un seul côté
		if(use === 'hangar') {
			const [front] = this.fronts(use, sides).filter(i => masks[i] % 2 ** MAXIMUM > 0);
			for(const i of [0, 1, 2, 3]) if(i !== front) masks[i] -= masks[i] % 2 ** MAXIMUM;
		}

		item.open = masks;
		item.form[2] = entry.side + entry.bay * 2 ** 3 + long.bays * 2 ** 7 + gable.bays * 2 ** 11 + long.floors * 2 ** 15 + Math.round(entry.base * 10) * 2 ** 18;

	}

	// Une souche que le toit d'un voisin recouvre passe à l'autre bout du faitage, ou se retire
	vent(body) {

		const { chimney, x, n, u, ground, high, rise } = body, buried = () => this.covered(chimney, body) > ground + high + rise - .3;

		if(buried()) {
			const at = (chimney.x - x) * u.x + (chimney.n - n) * u.n;
			chimney.x -= 2 * at * u.x;
			chimney.n -= 2 * at * u.n;
			if(buried()) this.cheminee.items = this.cheminee.items.filter(item => item !== chimney);
		}

	}

	// Les travées libres qui portent vraiment une ouverture : toutes ne s'ouvrent pas, et un pignon s'ouvre moins qu'une façade
	opens(use, side, bit, cell, [first, second]) {

		const draw = (first * 97 + second * 57 + side * 3.7 + (bit % MapSceneHamlet.MAXIMUM) * 1.618 + (bit === 23 ? .4 : 0)) % 1;

		if(use === 'maison') return bit === 23 || draw > (side > 1 ? .4 : .12);
		if(use === 'grange') return draw > .35;

		return true;

	}

	// Les côtés où chercher l'entrée, le meilleur d'abord : vers l'aval dans une pente, puis vers la route proche, puis au sud
	fronts(use, sides) {

		const { L } = this, at = sides.map(side => side.at(0, 7)), low = at.map(p => -L.g.height(p.x, p.n)), lane = at.map(p => -L.lane(p.x, p.n));
		const slope = Math.abs(low[0] - low[1]) > 1.6, road = Math.max(lane[0], lane[1]) > -22 && Math.abs(lane[0] - lane[1]) > 2;
		const score = slope ? low : road ? lane : sides.map(side => -side.out.n), by = (a, b) => score[b] - score[a];

		return (use === 'eglise') ? [2, 3].sort(by) : [...[0, 1].sort(by), ...[2, 3].sort(by)];

	}

	// --- L'ombre portée

	// Le chemin que l'ombre fait sur le sol par mètre de hauteur, sous le soleil d'un jour
	follow(date) {
		const { L } = this, d = L.s.ambience.sun(date, L.s.season.at(date).offset);
		this.aim = { x: -d.x / d.y, n: d.z / d.y };
	}

	stale() {
		return 8 * Math.hypot(this.aim.x - this.cast.x, this.aim.n - this.cast.n) >= MapSceneHamlet.MOVED;
	}

	// Le sol garde ses ombres tant que celles d'une nouvelle date se tracent
	shade(date) {

		this.follow(date);

		if(this.texture !== null && this.drawing === false && this.stale()) {
			this.drawing = true;
			this.L.spread(this.draw());
		}

	}

	/**
	 * L'ombre de chaque corps sur le sol, puis son emprise, écrites en distances signées à leur bord : lues entre leurs points, elles gardent
	 * un bord net de près. Un corps est convexe, son ombre est donc l'enveloppe de ses sommets poussés à l'opposé du soleil.
	 *
	 * Un grand village demande plus de cent millisecondes, qu'une image ne peut pas attendre : les corps se tracent par tranches, sur une
	 * carte à part qui remplace l'ancienne une fois finie. Un soleil qui a tourné entre-temps la fait reprendre.
	 */
	*draw() {

		const { L, T, bodies } = this, { SHADE } = MapSceneHamlet;

		do {

			const cast = this.cast = this.aim, map = new Uint8Array(SHADE * SHADE * 2);
			yield;

			for(const body of bodies) {
				yield* this.trace(map, body, null);
				yield* this.trace(map, body, cast);
				yield;
			}

			if(this.texture === null) {
				this.texture = new T.DataTexture(map, SHADE, SHADE, T.RGFormat, T.UnsignedByteType);
				this.texture.minFilter = this.texture.magFilter = T.LinearFilter;
				L.disposables.push(this.texture);
			} else {
				this.texture.image.data = map;
			}

			this.texture.needsUpdate = true;

		} while(this.stale());

		this.drawing = false;

	}

	/**
	 * Écrit un corps dans une voie de la carte : son ombre, que `cast` allonge par mètre de hauteur, ou son emprise sans lui. Deux corps qui
	 * se touchent s'y recouvrent de quelques centimètres, sans quoi un filet de lumière passerait entre leurs ombres. Dans une pente,
	 * l'ombre se raccourcit sur le sol qui monte et s'allonge sur celui qui descend, et rien ne se peint là où le sol passe au-dessus de la
	 * gouttière. L'ombre se retrace quand le soleil avance : deux points de la carte au-delà de son bord lui suffisent.
	 */
	*trace(map, body, cast) {

		const { L } = this, G = ScenePlanGeometry, { SHADE, RANGE } = MapSceneHamlet, px = 2 * L.H / SHADE, x0 = L.C.x - L.H, n0 = L.C.n + L.H;
		const hull = MapSceneHamlet.hull(body, cast), margin = cast ? 2.1 * px : RANGE, top = body.high + (body.spire ? body.rise : 0), rising = p => L.g.height(p.x, p.n) - body.ground, slopes = hull.map(rising), slope = Math.max(...slopes) > 1 || Math.min(...slopes) < -1;
		const edges = hull.map((a, i) => { const e = G.norm(G.sub(hull[(i + 1) % hull.length], a)); return [-e.n, e.x, e.n * a.x - e.x * a.n + .15]; });
		// Lue pour chaque point de la carte autour de chaque corps : une boucle qui s'arrête au premier bord trop loin
		const inside = (x, n) => {
			let inner = RANGE;
			for(let i = 0; i < edges.length && inner > -RANGE; i++) {
				const edge = edges[i], to = edge[0] * x + edge[1] * n + edge[2];
				if(to < inner) inner = to;
			}
			return inner;
		};
		const drop = (slope && cast) ? Math.min(6, Math.max(0, -Math.min(...slopes))) : 0, far = drop ? hull.flatMap(p => [p, { x: p.x + cast.x * drop, n: p.n + cast.n * drop }]) : hull;
		const xs = far.map(p => p.x), ns = far.map(p => p.n), clip = v => Math.max(0, Math.min(SHADE - 1, v));
		const i0 = clip(Math.floor((Math.min(...xs) - margin - x0) / px)), i1 = clip(Math.ceil((Math.max(...xs) + margin - x0) / px));
		const j0 = clip(Math.floor((n0 - Math.max(...ns) - margin) / px)), j1 = clip(Math.ceil((n0 - Math.min(...ns) + margin) / px));

		yield* MapScene.slices(j1 - j0 + 1, 16, row => { for(let i = i0, j = j0 + row; i <= i1; i++) {

			const x = x0 + (i + .5) * px, n = n0 - (j + .5) * px, at = (j * SHADE + i) * 2 + (cast ? 0 : 1);
			let inner = inside(x, n);

			if(slope && (inner > -RANGE || drop)) {
				const up = Math.max(-drop, rising({ x, n }));
				if(up > top) continue;
				// Le rayon qui passe par ce point du sol, suivi jusqu'au pied du corps
				if(cast) inner = (up > 0) ? Math.min(inner, inside(x + cast.x * up, n + cast.n * up)) : inside(x + cast.x * up, n + cast.n * up);
			}

			const value = Math.max(0, Math.round((inner / RANGE * .5 + .5) * 255));
			if(value > map[at]) map[at] = value;

		} });

	}

	// Le contour au sol de l'ombre d'un corps, dans le sens direct : `cast` est le chemin que l'ombre fait par mètre de hauteur. Sans lui,
	// l'emprise du corps
	static hull({ x, n, u, length, width, high, rise, lean, spire }, cast) {
		cast ??= { x: 0, n: 0 };
		const w = { x: -u.n, n: u.x }, at = (a, b, y) => ({ x: x + u.x * a + w.x * b + cast.x * y, n: n + u.n * a + w.n * b + cast.n * y }), a = length / 2, b = width / 2;
		return ScenePlanGeometry.hull([
			...[-a, a].flatMap(p => [-b, b].flatMap(q => [at(p, q, 0), at(p, q, high)])),
			...(spire ? [at(0, 0, high + rise)] : [at(-a, lean ? b : 0, high + rise), at(a, lean ? b : 0, high + rise)])
		]);
	}

	// Le sol lit la carte du paysage que l'on voit. Elle se pose comme ses autres cartes, quand ce paysage prend la place du précédent : un
	// montage abandonné en chemin n'y touche pas. La matière survit au paysage et garde les uniformes de son premier montage
	lay(material) {
		const { pShade } = material.userData.hamlet ??= { pShade: { value: null } };
		pShade.value = this.texture;
		this.L.disposables.push({ dispose: () => { pShade.value = null; } });
	}

	// Le sol s'assombrit dans l'ombre d'un bâtiment, et sur moins d'un mètre au pied de ses murs. Ces lignes viennent après les couleurs
	// du paysage, chemins compris
	paint(shader) {

		const at = '#include <emissivemap_fragment>';

		Object.assign(shader.uniforms, this.L.s.materials.ground.userData.hamlet);
		shader.fragmentShader = 'uniform sampler2D pShade;\n' + shader.fragmentShader.replace(at, `{
	vec2 hut = (texture2D(pShade, vec2(vGround.x - pBox.x, pBox.y + vGround.y) / pBox.z).rg - .5) * ${(2 * MapSceneHamlet.RANGE).toFixed(1)};
	float px = max(fwidth(vGround.x), fwidth(vGround.y));
	float dark = max(smoothstep(-.7 * px - .04, .7 * px + .04, hut.r), .8 * smoothstep(-.85, .1, hut.g));
	if(pTide.y < pTide.z) dark *= pArrived(vGround, pTide.y);
	diffuseColor.rgb *= mix(vec3(1.), vec3(.55, .63, .67), dark);
}
` + at);

	}

}

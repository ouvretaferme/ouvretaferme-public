/**
 * Le bétail du paysage (`MapSceneLandscape`) : chaque bête est une peau tendue sur des os, qui marche, broute, rumine et se couche.
 *
 * La marche part des sabots et non du corps. Un déplacement trace d'abord son chemin, un virage puis une droite, et l'empreinte de
 * chaque pied s'en déduit : l'endroit où il sera d'aplomb sous le corps au milieu de son appui. Un pied posé reste sur son empreinte
 * jusqu'à ce qu'il se lève, le corps avance au-dessus, et la patte se plie pour joindre les deux. Un sabot posé glisse de moins de deux
 * centimètres, en ligne droite, en tournant comme en ralentissant, et jusque sur la pente la plus forte où la scène laisse aller une bête
 * (`MapSceneLandscape.STEEP`, `production/map/test/Herd.t.php`).
 *
 * L'adulte et le petit d'une espèce ont chacun leur géométrie, dont chaque sommet suit jusqu'à quatre os. Les os de toutes les bêtes qui la
 * partagent tiennent dans une texture, une ligne par bête, que le nuanceur lit : deux appels de dessin, les bêtes et leur ombre au sol, donc
 * quatre par espèce.
 *
 * Une bête vit à son heure : l'horloge des images et le hasard, jamais la frise. `calm` lui fait finir son pas et s'arrêter d'aplomb,
 * et `still` ne la fait jamais bouger.
 */
class MapSceneHerd {

	// Les pieds dans l'ordre où ils se lèvent au pas : un postérieur, puis l'antérieur du même côté
	static FEET = ['arriere-gauche', 'avant-gauche', 'arriere-droite', 'avant-droite'];
	static LIMB = ['haut', 'bas', 'sabot'];
	// Ce qui place un sabot au sol
	static PRINT = ['x', 'n', 'y', 't'];

	// Les os, dans l'ordre de leurs lignes de la texture. La laine qui couvre le haut d'une patte a le sien, `laine`, et le genou avant aussi,
	// `genou`, à mi-chemin du bras et du canon
	static BONES = [
		'bassin', 'poitrail', 'encolure', 'nuque', 'tete', 'oreille-gauche', 'oreille-droite', 'queue', 'fouet', 'toupet', 'corne', 'pis',
		...MapSceneHerd.FEET.flatMap(foot => MapSceneHerd.LIMB.map(part => foot +'-'+ part)), ...MapSceneHerd.FEET.map(foot => foot +'-laine'),
		...MapSceneHerd.FEET.filter(foot => foot.startsWith('avant')).map(foot => foot +'-genou')
	];

	// Une ligne de la texture : trois texels par os, puis la robe, puis le plan du sol sous la bête
	static ROBE = MapSceneHerd.BONES.length * 3;
	static GROUND = MapSceneHerd.ROBE + 3;
	static WIDTH = MapSceneHerd.GROUND + 2;

	// La largeur sur laquelle un os cède la peau au suivant, en part de la hauteur de la tête. Une corne et un pis n'en ont pas : ils
	// tiennent d'une pièce à leur os
	static BLEND = { tronc: .4, encolure: .19, nuque: .14, tete: .09, oreille: .015, queue: .04, fouet: .09, toupet: .08, haut: .11, bas: .035, sabot: .02 };

	/**
	 * L'allure de chaque bête, en mètres du modèle et en secondes : la foulée et sa durée, la part de la foulée où un pied porte, la
	 * hauteur dont il se lève, le rayon du plus court virage, l'écart entre deux bêtes, en mètres de la scène, ce dont l'encolure penche
	 * vers l'avant quand la tête est haute, à l'arrêt puis en marche, ce dont le chanfrein se relève alors, ce dont la tête hoche au pas,
	 * sa vivacité à se redresser, et la couleur de l'oeil. Couchée (`settle`), une bête entre dans l'herbe, d'une part de la hauteur de la
	 * tête, sa croupe s'affaisse d'un angle, et son pied arrière du dessus sort du flanc, d'une part de l'écart des hanches. La laine descend
	 * sur les cuisses jusqu'à une part de la hauteur de la tête (`hem`), celle d'un agneau est plus serrée (`fleece`), et le naseau est en
	 * retrait du bout du mufle, moins chez le mouton que chez la vache (`nostril`). Un genou avant qui se replie en deux temps (`knee`)
	 * dit, en parts de la hauteur de la tête, où un sommet s'ajoute au-dessus de son pivot, de combien le milieu du pli passe dessous, et la
	 * demi-largeur du pli. Une vache qui regarde porte la tête à peine plus haut que le dos, un mouton la dresse. Un petit va à sa taille,
	 * un veau à l'allure de sa mère, un agneau à pas plus courts que la sienne. Mesures et sources dans
	 * `production/map/model/<bête>.reference.md`.
	 */
	static GAITS = {
		mouton: { stride: .68, beat: 1.0, duty: .64, lift: .055, turn: .95, gap: 2.8, droop: [.05, .15], brow: .22, nod: .15, alert: 4.2, settle: [0, .03, 1.15], iris: '#bb8a4a', nostril: -.008, hem: .4, knee: [.012, .04, .075] },
		agneau: { stride: .62, beat: .94, duty: .64, lift: .075, turn: .95, gap: 2.8, droop: [.14, .16], brow: .34, nod: .08, alert: 4.2, settle: [.038, .08, 1.15], iris: '#bb8a4a', nostril: -.004, fleece: 1.55, hem: .4 },
		vache: { stride: 1.1, beat: 1.65, duty: .66, lift: .07, turn: 1.7, gap: 4.6, droop: [.18, .20], brow: .14, nod: .15, alert: 3.2, settle: [0, 0, 1.5], iris: '#5a3a26' },
		veau: { stride: 1.1, beat: 1.65, duty: .66, lift: .055, turn: 1.7, gap: 4.6, droop: [.14, -.06], brow: .30, nod: .08, alert: 3.2, settle: [0, 0, 1.5], iris: '#5a3a26' }
	};

	// Le petit de chaque espèce a son propre modèle, à la hauteur de l'adulte : tête large, corps court, pattes longues. La scène le réduit
	static YOUNG = { mouton: 'agneau', vache: 'veau' };

	/**
	 * Les robes de chaque espèce : le pelage, la peau et le mufle, puis les taches et la part du pelage qu'elles laissent (`patches`), la
	 * force de la frisure (`curl`), et le pis des laitières. Sans taches, `spot` est le poil clair du tour de l'oeil, du mufle et du
	 * ventre. Une robe `rare` est celle d'une bête isolée, jamais d'un troupeau.
	 */
	static BREEDS = {
		vache: [
			{ coat: '#f2e8d9', hide: '#dba592', spot: '#a4502b', patches: .44, milk: true },
			{ coat: '#f4efe6', hide: '#d9a496', spot: '#2d2a29', patches: .44, milk: true },
			{ coat: '#efe4cd', hide: '#e0ad98' },
			{ coat: '#bd6d33', hide: '#dca88e', spot: '#e8bd8c' },
			{ coat: '#8b6b50', hide: '#4c3a30', spot: '#dccbb0', milk: true, rare: true }
		],
		mouton: [
			{ coat: '#faf4e8', hide: '#453b35', curl: .8 },
			{ coat: '#fbf5e9', hide: '#d8b596', curl: .8 },
			{ coat: '#f3e6cd', hide: '#8a5a38', curl: .8 },
			{ coat: '#c3a07c', hide: '#5c3b2a', curl: .8, rare: true },
			{ coat: '#b9b0a2', hide: '#4a4340', curl: .8, rare: true }
		]
	};

	// Ce que deux bêtes laissent entre leurs corps, en mètres. Un petit suit sa mère de plus près
	static CLEAR = { family: .4, others: .6 };

	// La longueur de sol, en mètres, dont un sabot prend la pente
	static PALM = .15;

	// De combien une patte tendue s'étire avant que le corps ne s'abaisse
	static TAUT = 1.015;

	// La part de la flexion que l'encolure prend dès l'épaule : elle descend vers l'avant, et ne s'enroule pas sous le poitrail
	static NECK = .8;

	// Sous cette échelle, en pixels par mètre, une bête se dessine par son modèle léger. Son ombre le prend à toute échelle
	static NEAR = 15;

	// Le relief de la peau s'éteint peu à peu avec la distance, depuis cette échelle jusqu'à celle du modèle léger, qui n'en a pas : le
	// passage de l'un à l'autre ne change plus que le contour
	static PLAIN = 20;

	// La distance sur laquelle ce relief se fond, en part de la hauteur de la tête : la largeur d'un lobe de laine
	static LOBE = .15;

	// Sous cette échelle, une bête qui marche avance de moins d'un demi-pixel en quatre images : elle ne se pose plus qu'une image sur quatre
	static SMALL = 8;

	// Le nombre de sommets que la peau relie à leurs os entre deux images, quelques millisecondes de calcul
	static SLICE = 300;

	// La peau de chaque modèle cuit, qui ne dépend que de lui : la page la garde d'un montage à l'autre
	static SKINS = new WeakMap();

	// Le squelette posé, commun à la bête et à son ombre
	static SKIN = `
attribute vec4 herdBone; attribute vec4 herdWeight; attribute float herdTone; attribute vec2 herdShade; attribute vec3 herdPlain;
uniform highp sampler2D herd;
mat4 herdPose() {
	vec4 a = vec4(0.), b = vec4(0.), c = vec4(0.);
	for(int i = 0; i < 4; i++) {
		int o = int(herdBone[i]) * 3;
		a += herdWeight[i] * texelFetch(herd, ivec2(o, gl_InstanceID), 0);
		b += herdWeight[i] * texelFetch(herd, ivec2(o + 1, gl_InstanceID), 0);
		c += herdWeight[i] * texelFetch(herd, ivec2(o + 2, gl_InstanceID), 0);
	}
	return transpose(mat4(a, b, c, vec4(0., 0., 0., 1.)));
}
`;

	/**
	 * `models` donne pour chaque bête, adulte ou petit, ses modèles `near` et `far` (`read()`), et son squelette `rig` s'il est déjà lu.
	 * `may(beast, point)` dit si une bête peut passer en un point de son chemin, et `sun` est la direction du soleil, du sol vers lui.
	 */
	constructor({ THREE, ground, models, gradientMap, sun, may = () => true, still = false, dress = material => material }) {

		Object.assign(this, { THREE, ground, may, sun, still, dress, gradientMap });

		this.calm = false;
		this.beasts = [];
		this.last = null;
		this.now = 0;
		this.image = 0;
		this.disposables = [];
		// Ce que la distance éteint du relief, de 0 de près à 1 au modèle léger, commun à toutes les matières
		this.plain = { value: 0 };
		this.group = new THREE.Group();
		this.kinds = Object.fromEntries(Object.entries(models).map(([kind, { near, far, rig = MapSceneHerd.rig(near) }]) => [kind, { near, far, rig, beasts: [], rows: [] }]));

	}

	/* ------------------------------------------------------------------ Le squelette et la peau */

	/**
	 * Un modèle cuit, tel que le troupeau le lit : ses triangles, l'os de chaque sommet, et sa matière, pelage (0), peau (1) ou corne (2).
	 * Le pelage est ce qui couvre le poitrail, la corne ce qui couvre un sabot, et la peau tout le reste.
	 */
	static read(THREE, { figure, baked }, slug) {

		const source = baked.index.models[slug], { parts, pivots, anchors } = source, { attributes: { position, normal, color } } = figure.prop(baked, slug, new THREE.MeshBasicMaterial()).geometry;
		const bones = parts.flatMap(part => Array.from({ length: part.count }, () => part.name));
		const shade = i => [color.getX(i), color.getY(i), color.getZ(i)].map(v => v.toFixed(3)).join();
		const coat = shade(bones.indexOf('poitrail')), horn = shade(bones.findIndex(bone => bone.endsWith('sabot')));

		return {
			source, positions: position.array, normals: normal.array, bones, pivots, anchors, knee: MapSceneHerd.GAITS[slug]?.knee ?? null,
			tones: bones.map((_, i) => [coat, null, horn].indexOf(shade(i))).map(tone => tone === -1 ? 1 : tone)
		};

	}

	static distance(a, b) {
		return Math.hypot(b[0] - a[0], b[1] - a[1], b[2] - a[2]);
	}

	/**
	 * Le repère d'un segment de `a` à `b` : son axe, son avant et son côté droit, qui reste au plus près de `side`.
	 */
	static frame(a, b, side = [0, 0, 1]) {

		const length = MapSceneHerd.distance(a, b), e = [(b[0] - a[0]) / length, (b[1] - a[1]) / length, (b[2] - a[2]) / length];
		const along = e[0] * side[0] + e[1] * side[1] + e[2] * side[2], m = [side[0] - e[0] * along, side[1] - e[1] * along, side[2] - e[2] * along];
		const wide = Math.hypot(m[0], m[1], m[2]);
		m[0] /= wide; m[1] /= wide; m[2] /= wide;

		return [e, [m[1] * e[2] - m[2] * e[1], m[2] * e[0] - m[0] * e[2], m[0] * e[1] - m[1] * e[0]], m];

	}

	// Le repère à mi-chemin de deux segments
	static half([a, b]) {
		return MapSceneHerd.frame([0, 0, 0], a[0].map((v, c) => v + b[0][c]), a[2]);
	}

	// Le squelette au repos d'un modèle, et pour chaque patte ses deux segments
	static rig({ pivots, anchors, positions, bones, knee: bent }) {

		const legs = MapSceneHerd.FEET.map(foot => {

			const [hip, knee, ankle] = MapSceneHerd.LIMB.map(part => pivots[foot +'-'+ part]), fore = foot.startsWith('avant');
			const [, , side] = MapSceneHerd.frame(hip, ankle), rest = [MapSceneHerd.frame(hip, knee, side), MapSceneHerd.frame(knee, ankle, side)];

			return {
				fore, hip, knee, ankle,
				toe: [anchors[fore ? 'pince-avant' : 'pince-arriere'][0], 0, ankle[2]],
				bones: MapSceneHerd.LIMB.map(part => MapSceneHerd.BONES.indexOf(foot +'-'+ part)),
				wool: MapSceneHerd.BONES.indexOf(foot +'-laine'),
				upper: MapSceneHerd.distance(hip, knee),
				lower: MapSceneHerd.distance(knee, ankle),
				rest,
				// L'os d'un genou qui se plie en deux temps, et son repère au repos
				cap: (fore && bent !== null) ? { bone: MapSceneHerd.BONES.indexOf(foot +'-genou'), rest: MapSceneHerd.half(rest) } : null,
				// Le genou plie vers l'avant, le jarret vers l'arrière
				bend: fore ? 1 : -1
			};

		});
		const [hind, fore] = legs;
		// Le dessous du tronc, à l'avant et à l'arrière : ce qu'une bête couchée pose dans l'herbe. Il se lit entre les pattes, la laine des
		// cuisses pend plus bas et se replie avec elles
		const belly = part => bones.reduce((low, bone, i) => bone === part && Math.abs(positions[i * 3 + 2]) < Math.abs(fore.hip[2]) / 2 ? Math.min(low, positions[i * 3 + 1]) : low, Infinity);
		// Son emprise au sol, de la croupe au mufle, et la demi-largeur du tronc
		const reach = (axis, test = () => true) => bones.flatMap((bone, i) => test(bone) ? [positions[i * 3 + axis]] : []);

		// L'angle où l'encolure porte la tête au plus bas. Elle s'arrête un peu avant : au plus bas, un creux d'un centimètre dans l'herbe la
		// ferait battre d'une main
		const { encolure, nuque, tete } = pivots, { NECK } = MapSceneHerd;
		const poll = a => Math.sin(a * NECK) * (nuque[0] - encolure[0]) + Math.cos(a * NECK) * (nuque[1] - encolure[1]) + Math.sin(a) * (tete[0] - nuque[0]) + Math.cos(a) * (tete[1] - nuque[1]);
		let lowest = 0;
		while(poll(lowest - .01) < poll(lowest)) lowest -= .01;

		return {
			pivots, anchors, legs, lowest: lowest + .3,
			center: [0, (hind.hip[1] + fore.hip[1]) / 2, 0],
			base: fore.toe[0] - hind.toe[0],
			track: Math.abs(fore.toe[2] * 2),
			belly: { front: belly('poitrail'), rear: belly('bassin') },
			body: { back: Math.min(...reach(0)), front: Math.max(...reach(0)), half: Math.max(...reach(2, bone => bone === 'bassin' || bone === 'poitrail')) },
			tufted: pivots.toupet !== undefined,
			horned: pivots.corne !== undefined
		};

	}

	// La géométrie d'un modèle, par tranches : sa peau, calculée une fois par page
	*skin(model) {

		const T = this.THREE, { SKINS } = MapSceneHerd, geometry = new T.InstancedBufferGeometry();

		if(SKINS.has(model.source) === false) {
			SKINS.set(model.source, yield* this.stretch(model));
		}

		const { index, attributes } = SKINS.get(model.source);
		for(const [name, { values, size }] of Object.entries(attributes)) {
			geometry.setAttribute(name, new T.BufferAttribute(values, size));
		}
		geometry.setIndex(index);
		geometry.instanceCount = 0;
		this.disposables.push(geometry);

		return geometry;

	}

	/**
	 * La peau d'un modèle, par tranches : ses triangles, et pour chaque sommet les os qu'il suit. Un modèle dit seulement l'os de chaque
	 * pièce ; de part et d'autre d'une articulation, la peau passe d'un os à l'autre en fondu.
	 */
	*stretch({ positions, normals, tones, bones, pivots, anchors, knee }) {

		const height = pivots.tete[1], { BLEND, BONES } = MapSceneHerd;
		const fade = t => { const k = Math.max(0, Math.min(1, t)); return k * k * (3 - 2 * k); };

		// Les pattes d'un mouton n'ont pas de laine à elles : celle du corps en couvre le haut
		const woolly = bones.every((bone, i) => bone.endsWith('bas') === false || tones[i] !== 0);

		const joints = Object.fromEntries(Object.keys(pivots).filter(bone => BLEND[bone.split('-').at(bone.startsWith('oreille') ? 0 : -1)] !== undefined).map(bone => {

			const [limb, side, part] = bone.split('-'), pivot = pivots[bone];
			const parent = (part === undefined) ? { nuque: 'encolure', tete: 'nuque', oreille: 'tete', fouet: 'queue', toupet: 'fouet' }[limb] : { bas: [limb, side, 'haut'].join('-'), sabot: [limb, side, 'bas'].join('-') }[part];
			const end = {
				encolure: pivots.nuque, nuque: pivots.tete, tete: anchors.mufle, queue: pivots.fouet, fouet: pivots.toupet, oreille: [pivot[0], pivot[1], pivot[2] * 2],
				haut: pivots[[limb, side, 'bas'].join('-')], bas: pivots[[limb, side, 'sabot'].join('-')]
			}[part ?? limb] ?? [pivot[0], pivot[1] - 1, pivot[2]];

			// Sous la cheville, tout suit le sabot : une semelle que le canon tirerait à lui glisserait sur l'herbe. La laine de l'épaule avance
			// avec le bras sur toute sa largeur, sinon elle s'étirerait en pointe jusqu'au genou
			const wide = (part === 'sabot') ? 5 : (woolly && limb === 'avant' && part === 'haut') ? 1.4 : 1;
			const cap = (knee !== null && limb === 'avant' && part === 'bas') ? knee : null, [, low, blend] = cap ?? [0, 0, BLEND[part ?? limb]];

			return [bone, { bone, parent: parent ?? 'tronc', pivot, end, axis: MapSceneHerd.frame(pivot, end)[0], blend: blend * height, low: low * height, wide, cap }];

		}));

		// La part d'un sommet passée au-delà d'une articulation, et sa proximité de l'os qui en part
		const past = ({ pivot, axis, blend, low, wide }, v) => {
			const d = [v[0] - pivot[0], v[1] - pivot[1], v[2] - pivot[2]], along = d[0] * axis[0] + d[1] * axis[1] + d[2] * axis[2];
			return { part: fade((along - low + blend) / (2 * blend)), close: fade(1.5 - Math.sqrt(Math.max(0, d[0] ** 2 + d[1] ** 2 + d[2] ** 2 - along ** 2)) / (blend * wide)) };
		};

		const weigh = (v, bone) => {

			if(bone === 'corne' || bone === 'pis') {
				return new Map([[bone, 1]]);
			}

			const weights = new Map(), add = (name, w) => weights.set(name, (weights.get(name) ?? 0) + w), front = fade(v[0] / (BLEND.tronc * height) + .5);
			const own = (bone === 'bassin' || bone === 'poitrail') ? 'tronc' : bone;
			let left = 1;

			// La laine du corps qui touche une patte suit l'os de laine de cette patte, et non la patte. La cuisse aussi, de moins en moins
			// à l'approche du jarret
			const follow = (name, w) => {
				const { pivot, end } = joints[name] ?? {}, wool = (woolly && name.endsWith('haut') && (own === 'tronc' || name.startsWith('arriere'))) ? fade((v[1] - end[1]) / (pivot[1] - end[1]) / .4) : 0;
				if(wool > 0) add(name.replace('haut', 'laine'), w * wool);
				if(wool < 1) add(name, w * (1 - wool));
			};

			// Un genou qui se replie en deux temps passe du bras à son os, puis de son os au canon
			const take = ({ bone, cap }, part) => (cap === null) ? [[bone, part]] : [[bone, Math.max(0, 2 * part - 1)], [bone.replace('bas', 'genou'), 1 - Math.abs(2 * part - 1)]];

			// Un sommet proche d'une patte ou de l'encolure la suit déjà un peu avant l'articulation
			const pulls = Object.values(joints).filter(joint => joint.parent === own).flatMap(joint => { const { part, close } = past(joint, v); return take(joint, part * close); });
			const total = pulls.reduce((sum, [, w]) => sum + w, 0), share = Math.min(1, total);
			pulls.forEach(([name, w]) => { if(w > 0) follow(name, w / total * share); });
			left -= share;

			for(let at = own; at !== 'tronc'; at = joints[at].parent) {
				const taken = take(joints[at], past(joints[at], v).part);
				taken.forEach(([name, w]) => follow(name, left * w));
				left *= 1 - taken.reduce((sum, [, w]) => sum + w, 0);
			}

			add('poitrail', left * front);
			add('bassin', left * (1 - front));

			return weights;

		};

		// Deux pièces se touchent par des sommets au même endroit : ils suivent les mêmes os, sinon la peau s'ouvrirait entre elles
		const count = positions.length / 3, at = i => [positions[i * 3], positions[i * 3 + 1], positions[i * 3 + 2]];
		const place = i => at(i).map(v => Math.round(v * 2000)).join(), shared = new Map(), weighed = new Map();

		yield* MapScene.slices(count, MapSceneHerd.SLICE, i => {

			// Un sommet revient dans chaque triangle qui le touche, avec les mêmes os
			const own = at(i).join() + bones[i], weights = weighed.get(own) ?? weigh(at(i), bones[i]), key = place(i), sum = shared.get(key) ?? new Map();
			weighed.set(own, weights);
			weights.forEach((w, name) => sum.set(name, (sum.get(name) ?? 0) + w));
			shared.set(key, sum);

		});

		const kept = new Map(), index = [], out = { position: [], normal: [], herdBone: [], herdWeight: [], herdTone: [] };

		yield* MapScene.slices(count, MapSceneHerd.SLICE, i => {

			const normal = [normals[i * 3], normals[i * 3 + 1], normals[i * 3 + 2]], key = [place(i), ...normal.map(v => Math.round(v * 50)), tones[i]].join();
			let rank = kept.get(key);

			if(rank === undefined) {

				const strongest = [...shared.get(place(i))].sort((a, b) => b[1] - a[1]).slice(0, 4), total = strongest.reduce((sum, [, w]) => sum + w, 0);
				kept.set(key, rank = kept.size);
				out.position.push(...at(i));
				out.normal.push(...normal);
				out.herdTone.push(tones[i]);
				for(let k = 0; k < 4; k++) {
					const [name, w] = strongest[k] ?? ['bassin', 0];
					out.herdBone.push(BONES.indexOf(name));
					out.herdWeight.push(w / total);
				}

			}

			index.push(rank);

		});

		Object.assign(out, yield* this.relief(positions, place, kept, shared, height * MapSceneHerd.LOBE));

		for(const joint of Object.values(joints).filter(({ cap }) => cap !== null)) {
			yield;
			MapSceneHerd.crease(out, index, joint, joint.cap[0] * height, BONES.indexOf(joint.parent));
		}

		const sizes = { herdBone: 4, herdWeight: 4, herdTone: 1, herdShade: 2 };

		return { index, attributes: Object.fromEntries(Object.entries(out).map(([name, values]) => [name, { values: new Float32Array(values), size: sizes[name] ?? 3 }])) };

	}

	/**
	 * Un sommet de plus sur l'arête la plus en avant d'un genou, `above` mètres au-dessus de son pivot, et les deux triangles de cette arête
	 * coupés en deux. Il ne suit que le bras : couchée, une bête replie la patte de cent trente degrés, et sans lui l'arête, tendue de la
	 * laine au genou, finirait en pointe.
	 */
	static crease({ position, normal, herdPlain, herdShade, herdTone, herdBone, herdWeight }, index, { pivot, axis }, above, arm) {

		const point = i => position.slice(i * 3, i * 3 + 3), place = i => point(i).map(v => Math.round(v * 2000)).join();
		const depth = i => point(i).reduce((sum, v, c) => sum + (v - pivot[c]) * axis[c], above);
		const mix = (values, size, [a, b, k]) => Array.from({ length: size }, (_, c) => values[a * size + c] + (values[b * size + c] - values[a * size + c]) * k);
		const unit = v => v.map(c => c / Math.hypot(...v));
		let front = null;

		for(const [i, a] of index.entries()) {

			const b = index[(i % 3 === 2) ? i - 2 : i + 1], [from, to] = [depth(a), depth(b)];

			if(from < 0 && to >= 0) {

				const part = from / (from - to), at = mix(position, 3, [a, b, part]);

				// L'autre patte est de l'autre côté du corps
				if(at[2] * pivot[2] > 0 && (front === null || at[0] > front.at[0])) {
					front = { at, part, ends: [place(a), place(b)] };
				}

			}

		}

		for(let t = index.length - 3; t >= 0; t -= 3) {

			const corners = index.slice(t, t + 3), places = corners.map(place), [a, b] = front.ends.map(end => places.indexOf(end));

			if(a === -1 || b === -1) {
				continue;
			}

			const ends = [corners[a], corners[b], front.part], added = position.length / 3;

			position.push(...front.at);
			normal.push(...unit(mix(normal, 3, ends)));
			herdPlain.push(...unit(mix(herdPlain, 3, ends)));
			herdShade.push(...mix(herdShade, 2, ends));
			herdTone.push(herdTone[corners[a]]);
			herdBone.push(arm, 0, 0, 0);
			herdWeight.push(1, 0, 0, 0);
			index[t + b] = added;
			index.push(...corners.map((corner, c) => (c === a) ? added : corner));

		}

	}

	/**
	 * Ce que chaque sommet voit du ciel au repos, de 0 à 1 : le corps se le cache à lui-même entre les cuisses, sous le ventre et au pli de
	 * l'encolure. Chaque sommet compte pour un disque de la surface de ses triangles, et cache ce qu'il couvre de l'hémisphère des autres. Un
	 * pli ou une arête y ajoute sa part : le résultat va de -0,05 à 1,38 sur les huit modèles.
	 *
	 * De loin, un sommet prend le ciel et la normale moyens de la peau à `wide` mètres de lui, du même côté du corps, sans pli ni arête : ceux-ci
	 * tiennent à la taille des triangles, et le modèle léger en serait plus clair. `herdShade` porte les deux ciels, `herdPlain` cette normale.
	 */
	*relief(positions, place, kept, shared, wide) {

		const rank = new Map([...shared.keys()].map((key, i) => [key, i])), size = rank.size, at = new Float64Array(size * 3), face = new Float64Array(size * 3);
		const corners = Array.from({ length: positions.length / 3 }, (_, i) => rank.get(place(i)));

		corners.forEach((v, i) => at.set([positions[i * 3], positions[i * 3 + 1], positions[i * 3 + 2]], v * 3));
		yield;

		yield* MapScene.slices(corners.length / 3, MapSceneHerd.SLICE / 3, triangle => {
			const i = 3 * triangle, [a, b, c] = [0, 1, 2].map(k => corners[i + k] * 3), u = [0, 1, 2].map(k => at[b + k] - at[a + k]), v = [0, 1, 2].map(k => at[c + k] - at[a + k]);
			const cross = [u[1] * v[2] - u[2] * v[1], u[2] * v[0] - u[0] * v[2], u[0] * v[1] - u[1] * v[0]];
			for(const corner of [a, b, c]) for(let k = 0; k < 3; k++) face[corner + k] += cross[k] / 6;

		});

		// De combien la peau tombe autour de lui : une arête sort de l'ombre, un pli y rentre
		const fall = new Float64Array(size), near = new Float64Array(size);
		yield* MapScene.slices(corners.length / 3, MapSceneHerd.SLICE / 3, triangle => {

			const i = 3 * triangle;

			for(let k = 0; k < 6; k++) {
				const v = corners[i + k % 3] * 3, w = corners[i + (k + 1 + (k > 2)) % 3] * 3, d = [0, 1, 2].map(c => at[v + c] - at[w + c]), wide = Math.hypot(face[v], face[v + 1], face[v + 2]) * Math.hypot(...d);
				if(wide > 0) { fall[v / 3] += (d[0] * face[v] + d[1] * face[v + 1] + d[2] * face[v + 2]) / wide; near[v / 3]++; }
			}

		});

		const area = Array.from({ length: size }, (_, i) => Math.hypot(face[i * 3], face[i * 3 + 1], face[i * 3 + 2])), clear = new Float64Array(size), open = new Float64Array(size);
		yield;

		yield* MapScene.slices(size, 20, i => {

			const a = i * 3, own = area[i] || 1;
			let hidden = 0;

			for(let j = 0; j < size; j++) {

				const b = j * 3, x = at[b] - at[a], y = at[b + 1] - at[a + 1], z = at[b + 2] - at[a + 2], up = (x * face[a] + y * face[a + 1] + z * face[a + 2]) / own;

				// La face tournée vers lui, et non celle du dos de la même pièce, qui la compterait deux fois
				if(up > 0) {
					const away = -(x * face[b] + y * face[b + 1] + z * face[b + 2]), square = x * x + y * y + z * z;
					if(away > 0) {
						hidden += up * away / (square * (Math.PI * square + area[j]));
					}
				}

			}

			// .24 est la chute médiane de la peau d'une bête, qui ne change rien au ciel ; .7, réglé à l'oeil, dose les plis et les arêtes
			clear[i] = Math.max(0, 1 - hidden);
			open[i] = clear[i] + .7 * (fall[i] / Math.max(1, near[i]) - .24);

		});

		const plain = new Float64Array(size * 3), sky = new Float64Array(size);

		yield* MapScene.slices(size, 20, i => {

			const a = i * 3;
			let total = 0;

			for(let j = 0; j < size; j++) {

				const b = j * 3, square = (at[b] - at[a]) ** 2 + (at[b + 1] - at[a + 1]) ** 2 + (at[b + 2] - at[a + 2]) ** 2;

				if(square < 5 * wide * wide) {
					const alike = face[a] * face[b] + face[a + 1] * face[b + 1] + face[a + 2] * face[b + 2];
					if(alike > 0) {
						const w = Math.exp(-square / (wide * wide)) * alike / area[j];
						for(let k = 0; k < 3; k++) plain[a + k] += w * face[b + k];
						sky[i] += w * area[j] * clear[j];
						total += w * area[j];
					}
				}

			}

			const long = Math.hypot(plain[a], plain[a + 1], plain[a + 2]) || 1;
			for(let k = 0; k < 3; k++) plain[a + k] /= long;
			sky[i] = (total > 0) ? sky[i] / total : clear[i];

		});

		const ranks = [...kept.keys()].map(key => rank.get(key.split(',').slice(0, 3).join()));

		return { herdShade: ranks.flatMap(i => [open[i], sky[i]]), herdPlain: ranks.flatMap(i => [plain[i * 3], plain[i * 3 + 1], plain[i * 3 + 2]]) };

	}

	/**
	 * La matière d'une espèce : la robe de chaque bête, ses taches, la laine qui frise, l'oeil et le mufle, peints sur la peau au repos
	 * pour qu'ils la suivent dans ses gestes.
	 */
	material({ anchors, pivots }, { iris, nostril = -.022, fleece = 1, hem = 1 }, herd) {

		const T = this.THREE, vec = ([x, y, z]) => new T.Vector3(x, y, Math.abs(z)), uniforms = {
			herd: { value: herd }, herdEye: { value: vec(anchors.oeil) }, herdNose: { value: vec(anchors.mufle) }, herdNostril: { value: nostril }, herdIris: { value: new T.Color(iris) }, herdTall: { value: pivots.tete[1] }, herdFleece: { value: fleece }, herdHem: { value: hem }, herdTag: { value: vec(anchors.boucle) },
			// L'écart des oreilles, en part de la hauteur de la tête
			herdEar: { value: Math.abs(pivots['oreille-gauche'][2]) / pivots.tete[1] }
		};
		const material = new T.MeshToonMaterial({ gradientMap: this.gradientMap });

		material.onBeforeCompile = shader => {

			Object.assign(shader.uniforms, uniforms, { herdFar: this.plain });
			const { ROBE } = MapSceneHerd, robe = i => `texelFetch(herd, ivec2(${ROBE + i}, gl_InstanceID), 0)`;

			shader.vertexShader = MapSceneHerd.SKIN + `
uniform float herdFar;
varying vec3 vRest; varying vec3 vRestNormal; varying float vTone; varying float vOpen;
flat varying vec4 vCoat; flat varying vec4 vHide; flat varying vec4 vSpot;
` + shader.vertexShader
				.replace('#include <beginnormal_vertex>', `mat4 herdMatrix = herdPose();
	vRest = position; vRestNormal = normalize(mix(normal, herdPlain, herdFar)); vTone = herdTone; vOpen = mix(herdShade.x, herdShade.y, herdFar); vCoat = ${robe(0)}; vHide = ${robe(1)}; vSpot = ${robe(2)};
	vec3 objectNormal = normalize(mat3(herdMatrix) * vRestNormal);`)
				.replace('#include <begin_vertex>', 'vec3 transformed = (herdMatrix * vec4(position, 1.)).xyz;');

			shader.fragmentShader = `
varying vec3 vRest; varying vec3 vRestNormal; varying float vTone; varying float vOpen;
flat varying vec4 vCoat; flat varying vec4 vHide; flat varying vec4 vSpot;
uniform vec3 herdEye; uniform vec3 herdNose; uniform float herdNostril; uniform vec3 herdIris; uniform float herdTall; uniform float herdEar; uniform vec3 herdTag; uniform float herdFleece; uniform float herdHem;
float herdHash(vec3 p) { p = fract(p * .3183099 + .1); p *= 17.; return fract(p.x * p.y * p.z * (p.x + p.y + p.z)); }
float herdNoise(vec3 p) {
	vec3 i = floor(p), f = fract(p); f = f * f * (3. - 2. * f);
	return mix(mix(mix(herdHash(i), herdHash(i + vec3(1., 0., 0.)), f.x), mix(herdHash(i + vec3(0., 1., 0.)), herdHash(i + vec3(1., 1., 0.)), f.x), f.y),
		mix(mix(herdHash(i + vec3(0., 0., 1.)), herdHash(i + vec3(1., 0., 1.)), f.x), mix(herdHash(i + vec3(0., 1., 1.)), herdHash(i + vec3(1.)), f.x), f.y), f.z);
}
// Quatre hasards d'un coup, au prix d'un seul
vec4 herdDice(vec3 p) { vec4 q = fract(p.xyzx * vec4(.1031, .1030, .0973, .1099)); q += dot(q, q.wzxy + 33.33); return fract((q.xxyz + q.yzzw) * q.zywx); }
vec3 herdDrift(vec3 p) {
	vec3 i = floor(p), f = fract(p); f = f * f * (3. - 2. * f);
	return mix(mix(mix(herdDice(i).xyz, herdDice(i + vec3(1., 0., 0.)).xyz, f.x), mix(herdDice(i + vec3(0., 1., 0.)).xyz, herdDice(i + vec3(1., 1., 0.)).xyz, f.x), f.y),
		mix(mix(herdDice(i + vec3(0., 0., 1.)).xyz, herdDice(i + vec3(1., 0., 1.)).xyz, f.x), mix(herdDice(i + vec3(0., 1., 1.)).xyz, herdDice(i + vec3(1.)).xyz, f.x), f.y), f.z);
}
// Des touffes de laine au contour brouillé, une par case, où les plus lourdes prennent la place des autres : la pente de leur surface,
// puis leur hauteur, 0 au sommet et -1 au creux
vec4 herdLock(vec3 p) {
	p += (herdDrift(p * 2.1) - .5) * .55;
	vec3 i = floor(p), f = p - i, slope = vec3(0.); float total = 0., deep = 0.;
	for(int x = -1; x <= 1; x++) for(int y = -1; y <= 1; y++) for(int z = -1; z <= 1; z++) {
		vec3 o = vec3(x, y, z); vec4 dice = herdDice(i + o); vec3 c = o + .5 + .4 * sin(6.2831 * dice.xyz) - f;
		float d = dot(c, c), w = exp(-9. * d) * exp2(5. * dice.w);
		slope += w * c; total += w; deep += w * d;
	}
	return vec4(slope / total, -smoothstep(.1, .42, deep / total));
}
vec4 herdCurl;
` + shader.fragmentShader
				.replace('#include <color_fragment>', `
	float fine = max(length(fwidth(vRest)), 1e-5), tone = vTone;
	// La laine couvre les pattes jusqu'au genou et au jarret, où elle devient rase
	float hem = (vTone > .5 && vTone < 1.5 && vRest.y < herdTall * .74) ? smoothstep(-.022, .022, vRest.y / herdTall - herdHem + (herdNoise(vRest * 62.) - .5) * .03) : 0.;
	if(hem > 0.) tone = 0.;
	// La laine garde ses mèches tant que l'écran en montre une. Elles tiennent à la place d'un point sur la peau : le modèle léger a les mêmes
	float locks = (tone < .5) ? vHide.a * smoothstep(.09, .03, fine) : 0.;
	herdCurl = (locks > 0.) ? herdLock(vRest / herdTall * herdFleece * mix(10.5, 6.6, smoothstep(.62, .2, length(vec2(vRest.x / herdTall + .12, max(0., .78 - vRest.y / herdTall) * 1.6)))) + vSpot.a) : vec4(0.);
	vec3 herdColor = vCoat.rgb, side = vec3(vRest.xy, abs(vRest.z));
	if(vCoat.a == 0.) {
		float pale = max(smoothstep(.17, .10, length(side - herdNose) / herdTall), smoothstep(.060, .034, length(side - herdEye) / herdTall) * .3);
		// Le bas des pattes pâlit aussi, et le poil n'a pas partout la même teinte
		pale = max(pale, smoothstep(.30, .10, vRest.y / herdTall) * .5);
		// L'arrière des cuisses aussi, sous la queue : on ne voit que lui d'une bête de dos
		pale = max(pale, smoothstep(-.35, -.95, vRestNormal.x) * smoothstep(.74, .52, vRest.y / herdTall) * .45);
		herdColor = mix(herdColor, vSpot.rgb, max(pale, smoothstep(-.2, -.9, vRestNormal.y) * .6)) * (1. + (herdNoise(vRest / herdTall * 4.2 + vSpot.a) - .5) * .16);
	} else {
		// Six plaques rondes, trois par côté, que chaque bête a plus ou moins grandes et décalées : l'épaule, le flanc et la croupe. Un bruit
		// en ondule le bord, le ventre, les pattes et la tête restent clairs
		vec3 at = vRest / herdTall, q = at + (herdDrift(at * 7.5 + vSpot.a) - .5) * .15;
		float plate = -9.;
		for(int i = 0; i < 6; i++) {
			vec4 dice = herdDice(vec3(float(i) * 7.3, vSpot.a * 3.1, 11.));
			float k = float(i / 2), hand = (i % 2 == 0) ? 1. : -1.;
			vec3 c = vec3(.36 - .40 * k + (dice.x - .5) * .22, .80 + (dice.y - .5) * .16, hand * (.14 + dice.z * .10));
			vec3 r = vec3(.19, .26, .20) * (.66 + .58 * dice.w) * (.55 + vCoat.a);
			float near = 1. - length((q - c) / r), join = max(.14 - abs(plate - near), 0.);
			plate = max(plate, near) + join * join * 1.8;
		}
		plate = min(plate, (at.y - .47) * 3.2);
		// Les joues et les oreilles, de part et d'autre d'une liste blanche, plus large au mufle
		vec3 face = (vRest - herdEye) / herdTall;
		plate = max(plate, min(min((face.x + .13) * 6., (.10 - face.x) * 6.), (abs(q.z) - .035 - max(0., face.x + .02) * .5) * 8.));
		float edge = max(fwidth(plate), 1e-4);
		herdColor = mix(herdColor, vSpot.rgb, smoothstep(-edge, edge, plate));
	}
	// Le creux de l'oreille montre la peau
	float ear = smoothstep(1.5, 1.85, side.z / herdTall / herdEar) * step(herdEye.x - .22 * herdTall, vRest.x) * smoothstep(.35, .7, vRestNormal.y);
	if(tone < .5 && vHide.a == 0.) herdColor = mix(herdColor, vHide.rgb, ear * .6);
	bool horn = tone > 1.5 && vRest.y > herdTall * .5;
	if(tone > .5 && (tone < 1.5 || vHide.a > 0.)) herdColor = mix(vHide.rgb, vec3(.72, .36, .29), vHide.a > 0. ? ear * .42 : 0.);
	if(hem > 0.) herdColor = mix(vHide.rgb, herdColor, hem);
	// Une corne est claire à pointe sombre ; un sabot, sombre jusqu'à la couronne, au bord net quel que soit le maillage
	if(horn) herdColor = mix(vec3(.62, .50, .33), vec3(.028, .021, .017), smoothstep(herdTall * 1.075, herdTall * 1.115, vRest.y));
	herdColor = mix(herdColor, vec3(.028, .021, .017), smoothstep(herdTall * .070 + fine, herdTall * .070 - fine, vRest.y));
	if(tone < .5) {
		// Le dos prend la lumière du ciel
		herdColor *= mix(vHide.a > 0. ? .84 : .74, vHide.a > 0. ? 1.12 : 1.20, smoothstep(-.35, .9, vRestNormal.y));
		// Le ventre et l'entre-cuisse restent dans l'ombre du corps
		herdColor *= mix(vec3(1.), vec3(.66, .62, .62), smoothstep(.1, -.85, vRestNormal.y) * smoothstep(.8, .5, vRest.y / herdTall));
		// Une laine sombre a des mèches à peine plus claires que leur creux : le contraste d'une laine blanche y ferait des plaques
		float dark = smoothstep(.40, .15, dot(vCoat.rgb, vec3(.3, .6, .1)));
		if(vHide.a > 0.) herdColor *= mix(mix(vec3(1.04), vec3(1.08, 1.07, 1.05), dark), mix(vec3(.87, .82, .75), vec3(.88, .86, .83), dark), locks * -herdCurl.w) * (1. + (herdNoise(vRest * 62.) - .5) * .16 * smoothstep(.02, .006, fine));
	}
	// Les creux que le corps prive de ciel restent dans l'ombre
	herdColor *= mix(vHide.a > 0. ? vec3(.40, .31, .32) : vec3(.26, .19, .21), vec3(1.22, 1.20, 1.15), clamp(vOpen * vOpen * .82, 0., 1.));
	// Un poil ras, couché le long du corps
	if(vHide.a == 0. && tone < .5) herdColor *= 1. + (herdNoise(vRest / herdTall * vec3(26., 74., 74.)) - .5) * .20 * smoothstep(.02, .006, fine / herdTall);
	// La boucle d'identification, jaune, sur les deux faces de chaque oreille
	vec3 tag = abs(side - herdTag) / herdTall;
	if(tone < 1.5) herdColor = mix(herdColor, vec3(.89, .51, .015), smoothstep(.017 + fine / herdTall, .017 - fine / herdTall, max(tag.z, tag.x * .85)) * step(tag.y, .06));
	// L'oeil : un cerne sombre, l'iris, la pupille couchée, un reflet
	vec3 eye = (side - herdEye) * vec3(1., 1.2, 1.); float size = herdTall * .027, ring = length(eye);
	// Sur une tête noire, un liseré clair le détache
	if(vHide.a == 0.) herdColor = mix(herdColor, vHide.rgb * .4, smoothstep(size * 1.3 + fine, size * 1.3 - fine, ring) * smoothstep(.30, .05, herdColor.r));
	herdColor = mix(herdColor, vec3(.010, .008, .007), smoothstep(size + fine, size - fine, ring));
	herdColor = mix(herdColor, herdIris, smoothstep(size * .8 + fine, size * .8 - fine, ring) * smoothstep(size * .4 - fine * .5, size * .4 + fine * .5, length(eye * vec3(.6, 1.35, .6))));
	herdColor = mix(herdColor, vec3(.9), smoothstep(size * .24 + fine * .5, size * .24 - fine * .5, length(side - herdEye - vec3(.2, .42, .2) * size)) * .9);
	// Les naseaux
	vec3 nose = (side - herdNose - vec3(herdNostril, .034, .027) * herdTall) * vec3(1., .75, 1.);
	herdColor = mix(herdColor, herdColor * .22, smoothstep(herdTall * .013 + fine, herdTall * .013 - fine, length(nose)));
	diffuseColor.rgb = herdColor;`)
				.replace('#include <normal_fragment_maps>', `
	if(locks > 0.) {
		// Chaque boucle est bombée : les dérivées de l'écran portent la pente de la laine sur la normale
		vec3 sx = dFdx(-vViewPosition), sy = dFdy(-vViewPosition), r1 = cross(sy, normal), r2 = cross(normal, sx); float det = dot(sx, r1);
		vec2 slope = vec2(dot(herdCurl.xyz, dFdx(vRest)), dot(herdCurl.xyz, dFdy(vRest))) * locks * .55 * length(sx) / max(length(dFdx(vRest)), 1e-6);
		normal = normalize(abs(det) * normal - sign(det) * (slope.x * r1 + slope.y * r2));
	}`);

		};
		material.customProgramCacheKey = () => 'herd';

		this.dress(material);
		this.disposables.push(material);

		return material;

	}

	/**
	 * L'ombre d'une bête : la même peau, couchée sur le plan du sol à l'opposé du soleil. Le corps et les pattes s'y recouvrent : chaque
	 * point y prend la profondeur exacte du plan, et seul le premier dessiné assombrit le sol.
	 */
	shade(herd) {

		const T = this.THREE, view = new T.Vector4(), material = new T.ShaderMaterial({
			uniforms: { herd: { value: herd }, view: { value: view }, sun: { value: new T.Vector3(0, 1, 0) }, color: { value: new T.Color('#2f5a2c') }, opacity: { value: .38 } },
			vertexShader: MapSceneHerd.SKIN + `
uniform vec3 sun; flat varying vec3 vPlane;
void main() {
	vec4 foot = texelFetch(herd, ivec2(${MapSceneHerd.GROUND}, gl_InstanceID), 0), lean = texelFetch(herd, ivec2(${MapSceneHerd.GROUND + 1}, gl_InstanceID), 0);
	vec3 p = (herdPose() * vec4(position, 1.)).xyz;
	p -= sun * max(0., p.y - foot.y - dot(lean.xy, p.xz - foot.xz)) / (sun.y - dot(lean.xy, sun.xz));
	p.y = foot.y + dot(lean.xy, p.xz - foot.xz) + .035;
	mat4 screen = projectionMatrix * viewMatrix;
	gl_Position = screen * vec4(p, 1.);
	vec3 o = (screen * vec4(foot.x, foot.y + .035, foot.z, 1.)).xyz, u = (screen * vec4(1., lean.x, 0., 0.)).xyz, v = (screen * vec4(0., lean.y, 1., 0.)).xyz;
	vPlane.xy = vec2(u.z * v.y - v.z * u.y, u.x * v.z - v.x * u.z) / (u.x * v.y - v.x * u.y);
	vPlane.z = o.z - dot(vPlane.xy, o.xy);
}`,
			fragmentShader: `
uniform vec4 view; uniform vec3 color; uniform float opacity; flat varying vec3 vPlane;
void main() {
	gl_FragDepth = .5 + .5 * (dot(vPlane.xy, (gl_FragCoord.xy - view.xy) / view.zw * 2. - 1.) + vPlane.z);
	gl_FragColor = vec4(color, opacity);
	#include <colorspace_fragment>
}`,
			transparent: true, side: T.DoubleSide, depthFunc: T.LessDepth
		});

		this.disposables.push(material);

		return material;

	}

	/* ------------------------------------------------------------------ Les bêtes */

	/**
	 * Une bête de plus, d'aplomb sur ses pieds. `size` est son échelle dans la scène, `troop` son troupeau (`troop()`), `breed` sa robe
	 * (`BREEDS`), et `mother` la bête qu'un petit suit.
	 */
	add({ kind, x, n, t, size, troop, breed, mother = null, random = Math.random }) {

		const { rig, beasts } = this.kinds[kind], gait = MapSceneHerd.GAITS[kind], young = (mother !== null), between = (a, b) => a + random() * (b - a);
		// La carrure : la longueur, la hauteur et la largeur du tronc. Celle d'un petit est dans son modèle
		const build = young ? [1, 1, 1] : [between(.92, 1.0), between(.96, 1.05), between(.95, 1.12)];
		const beast = {
			kind, x, n, t, size, troop, breed, young, mother, rig, gait,
			robe: this.robe(breed, random),
			build,
			head: young ? 1 : between(1.02, 1.12),
			neck: young ? 1 : .93,
			// On écorne une partie des bêtes, jamais une robe d'une seule teinte : sans cornes ni taches, plus rien ne la distingue
			horn: (breed.patches !== undefined && random() < .4) ? .01 : between(.8, 1.15),
			udder: breed.milk === true ? between(.85, 1.1) : between(.55, .7),
			// Des pattes courtes battent plus vite, comme un pendule
			beat: gait.beat * Math.sqrt(size / 1.35) * between(.93, 1.08),
			seed: random() * 1000,
			walk: null, pace: 0, turning: 0,
			act: null, until: 0, step: 0,
			graze: 1, dip: 0, low: 0, look: 0, lookTo: 0, glance: 0, twitch: 0,
			down: 0, front: 0, rear: 0,
			ear: null, tail: null
		};

		// Ses aplombs, la place de chaque pied sous le corps : aucune bête ne se tient d'équerre
		beast.stance = rig.legs.map(({ toe }) => [toe[0] * build[0] + between(-.05, .05), toe[2] * build[2]]);
		beast.feet = beast.stance.map(([ahead, right]) => {
			const c = Math.cos(t), s = Math.sin(t);
			return { ...this.print(x + (ahead * c + right * s) * size, n + (ahead * s - right * c) * size, t), heel: 0, lift: 0, swing: null };
		});

		beasts.push(beast);
		troop.beasts.push(beast);
		this.beasts.push(beast);

		return beast;

	}

	static troop() {
		return { beasts: [], turn: {} };
	}

	// La ligne de couleurs d'une bête dans la texture : sa robe, un peu plus claire ou plus foncée que celle de sa voisine, et ses taches
	robe({ coat, hide, spot = coat, patches = 0, curl = 0 }, random) {

		const color = new this.THREE.Color(), shade = .92 + random() * .1, laid = (patches === 0) ? 0 : patches + (random() - .5) * .08;

		return [[coat, laid], [hide, curl], [spot, random() * 90]].flatMap(([tone, w]) => [...color.set(tone).multiplyScalar(shade).toArray(), w]);

	}

	// L'empreinte d'un pied : la place de sa pince, son cap, et la pente du sol qu'il épouse, vers l'avant (`dip`) et vers la droite (`lean`)
	print(x, n, t) {

		const { PALM } = MapSceneHerd, c = Math.cos(t) * PALM, s = Math.sin(t) * PALM, y = this.ground.height(x, n);

		return { x, n, y, t, dip: Math.atan((this.ground.height(x + c, n + s) - y) / PALM), lean: Math.atan((this.ground.height(x + s, n - c) - y) / PALM) };

	}

	/**
	 * Monte ce que la scène dessine, une fois toutes les bêtes ajoutées.
	 */
	*mount() {

		const T = this.THREE;

		for(const [name, kind] of Object.entries(this.kinds)) {

			if(kind.beasts.length === 0) {
				continue;
			}

			kind.data = new Float32Array(MapSceneHerd.WIDTH * 4 * kind.beasts.length);
			kind.texture = new T.DataTexture(kind.data, MapSceneHerd.WIDTH, kind.beasts.length, T.RGBAFormat, T.FloatType);

			const material = this.material(kind.near, MapSceneHerd.GAITS[name], kind.texture), shade = this.shade(kind.texture), near = yield* this.skin(kind.near), far = yield* this.skin(kind.far);
			// L'ombre partage la peau légère, avec son propre compte de bêtes
			const flat = new T.InstancedBufferGeometry().copy(far);
			this.disposables.push(kind.texture, flat);
			kind.meshes = { near: new T.Mesh(near, material), far: new T.Mesh(far, material), shade: new T.Mesh(flat, shade) };
			kind.meshes.shade.onBeforeRender = renderer => {
				const { sun, view } = shade.uniforms;
				renderer.getCurrentViewport(view.value);
				sun.value.copy(this.sun()).normalize();
				// Un soleil bas étirerait l'ombre au-delà de ce que le plan sous la bête sait porter
				sun.value.y = Math.max(.4, sun.value.y);
				shade.uniformsNeedUpdate = true;
			};

			for(const mesh of Object.values(kind.meshes)) {
				mesh.frustumCulled = false;
				this.group.add(mesh);
			}

		}

	}

	/**
	 * En triangles, ombres comprises, ce que tout le bétail dessinerait vu de loin, puis ce que l'image en dessine.
	 */
	weight() {

		const triangles = ({ geometry }) => geometry.index.count / 3;
		let far = 0, drawn = 0;

		for(const { beasts, meshes } of Object.values(this.kinds).filter(({ beasts }) => beasts.length > 0)) {
			far += beasts.length * (triangles(meshes.far) + triangles(meshes.shade));
			drawn += Object.values(meshes).filter(({ visible }) => visible).reduce((sum, mesh) => sum + triangles(mesh) * mesh.geometry.instanceCount, 0);
		}

		return [far, drawn];

	}

	dispose() {

		this.group.removeFromParent();
		this.disposables.forEach(o => o.dispose());

	}

	/* ------------------------------------------------------------------ La marche */

	/**
	 * Le chemin d'une bête vers `goal`, une pose tous les `ds` mètres, au contrat de `MapSceneGait` : elle tourne en marchant, sur un rayon
	 * qu'elle peut tenir, puis va droit. Null quand le but est trop près sur le côté pour être rejoint sans pivoter.
	 */
	static route(from, goal, turn, ds) {

		const points = [{ x: from.x, z: -from.n, turn: from.t }], tight = 1 / turn;
		let { x, n, t } = from, bend = 0;

		for(let i = 0; i < 600; i++) {

			const dx = goal.x - x, dn = goal.n - n, away = Math.hypot(dx, dn), off = Math.atan2(dn, dx) - t, aside = Math.atan2(Math.sin(off), Math.cos(off));

			if(away < ds || (Math.abs(aside) > 1.5 && away < turn * .3)) {
				return points;
			}

			// La courbure vient peu à peu : le corps se plie avant de tourner, et se redresse avant d'aller droit
			const wanted = Math.max(-1, Math.min(1, aside / .45)) * tight, slew = tight * ds / (turn * .35);
			bend += Math.max(-slew, Math.min(slew, wanted - bend));
			t += bend * ds;
			x += Math.cos(t) * ds;
			n += Math.sin(t) * ds;
			points.push({ x, z: -n, turn: t });

		}

		return null;

	}

	/**
	 * Met une bête en marche sur `points`, écartés de `ds` mètres. `MapSceneGait` y pose ses pieds, au temps compté en foulées, et la route
	 * se coupe à la dernière foulée entière : la bête n'allonge pas le pas pour finir au but.
	 */
	start(beast, points, ds, slow = 1) {

		const { duty, stride } = beast.gait, longest = stride * beast.size, ramp = 1, tail = .75 - duty;
		const steps = Math.floor((points.length - 1) * ds / longest + ramp - tail), last = (steps < 2) ? points.length - 1 : Math.floor(longest * (steps + tail - ramp) / ds);
		// Le pied qui part le premier change d'une marche à l'autre
		const first = Math.floor(Math.random() * 4), feet = beast.stance.map(([ahead, right], i) => [ahead, right, ((i - first + 4) % 4) / 4]);

		beast.walk = {
			gait: new MapSceneGait({ points: points.slice(0, last + 1), length: last * ds, feet, stride: longest, pace: 1, duty, ramp }),
			at: 0, first, beat: beast.beat * slow
		};

	}

	/**
	 * Arrête une bête en marche au plus tôt : sa route se coupe après la foulée où elle ralentit, la même jusque-là, et ses pieds levés
	 * finissent leur pas.
	 */
	halt(beast) {

		const { walk } = beast;

		if(walk === null) {
			return;
		}

		// Le pas lent d'une bête qui broute finit au rythme de la marche
		walk.beat = Math.min(walk.beat, beast.beat);

		const { gait: { steps: planned, span, stride, ramp, feet, pace, duty } } = walk, tail = span - planned;
		// Chaque pied garde l'empreinte où il est, ou celle qu'il va toucher : une route coupée plus tôt la déplacerait de plusieurs centimètres
		const kept = Math.max(ramp, ...feet.map(([, , off]) => off + Math.floor(walk.at - off) + 1 - duty / 2)), steps = Math.ceil(kept + ramp - tail);

		if(steps < planned) {
			const length = stride * (steps + tail - ramp), count = Math.ceil(length / stride * 24);
			const points = Array.from({ length: count + 1 }, (_, i) => { const point = {}; walk.gait.place(length * i / count, point); return point; });
			walk.gait = new MapSceneGait({ points, length, feet, stride, pace, duty, ramp });
		}

	}

	stride(beast, dt) {

		const { walk, size, rig } = beast, { gait } = walk, [body, ahead, behind, spot, next] = this.spots ??= Array.from({ length: 5 }, () => ({}));

		walk.at += dt / walk.beat;

		const pace = gait.drive(walk.at), way = gait.covered(walk.at), reach = .25 * size;
		gait.place(way, body);
		gait.place(way + reach, ahead);
		gait.place(way - reach, behind);

		Object.assign(beast, { x: body.x, n: -body.z, t: body.turn, pace });
		beast.turning += ((ahead.turn - behind.turn) / (2 * reach) * Math.min(1, pace * 3) - beast.turning) * Math.min(1, dt * 6);

		let raised = false;

		beast.feet.forEach((foot, i) => {

			const since = walk.at - gait.feet[i][2], step = Math.floor(since);
			gait.foot(i, walk.at, size, spot);

			if(spot.swing > 0) {

				const { x, n, y, t, dip, lean, heel } = foot, k = spot.swing;
				if(foot.swing === null) {
					gait.print(gait.feet[i], step + 1, size, next);
					foot.swing = { from: { x, n, y, t, dip, lean, heel }, to: this.print(next.x, -next.z, next.turn) };
				}

				const { from, to } = foot.swing, wide = Math.min(1, Math.hypot(to.x - from.x, to.n - from.n) / (gait.stride * .6));
				foot.swing.k = k;
				Object.assign(foot, this.print(spot.x, -spot.z, spot.turn));
				foot.lift = spot.air * beast.gait.lift * (.45 + .55 * wide) * (rig.legs[i].fore ? 1.1 : .85);

				// Le sabot bascule sur sa pince en quittant le sol, pend, puis se remet à plat avant de se poser
				const drop = Math.min(1, k / .3), flat = MapSceneGait.reach((k - .35) / .55), hang = .7 * (.5 + .5 * wide);
				foot.heel = (from.heel + (hang - from.heel) * drop * (2 - drop)) * (1 - flat) - .06 * Math.sin(Math.PI * Math.max(0, (k - .7) / .3)) * wide;

			} else {

				if(foot.swing !== null) {
					Object.assign(foot, this.print(spot.x, -spot.z, spot.turn), { swing: null, lift: 0, heel: 0 });
				}

				// En fin d'appui le talon se lève, et le sabot roule sur sa pince, qui ne bouge pas
				const rolling = (step + 1 < gait.steps) ? Math.max(0, 1 - (step + 1 - since) / .13) : 0;
				foot.heel = Math.max(rolling * rolling * .5 * pace, foot.heel - dt * 3);

			}

			raised ||= (foot.swing !== null || foot.heel > 0);

		});

		if(walk.at >= gait.span && raised === false) {
			beast.walk = null;
			beast.pace = 0;
		}

	}

	/* ------------------------------------------------------------------ La vie */

	/**
	 * Ce qu'une bête décide : brouter, relever la tête, partir plus loin, se coucher. Un geste ne se joue pas à deux dans un même
	 * troupeau : la bête qui le trouve pris attend son tour.
	 */
	live(beast, sec, dt) {

		const { troop, gait } = beast, between = (a, b) => a + Math.random() * (b - a), ease = k => { const t = Math.max(0, Math.min(1, k)); return t * t * (3 - 2 * t); };
		const mine = (gesture, hold) => {

			if(sec < (troop.turn[gesture] ?? 0)) {
				return false;
			}

			troop.turn[gesture] = sec + hold;

			return true;

		};

		if(beast.act === null) {
			// Un troupeau s'ouvre en pleine vie : des bêtes couchées, d'autres la tête haute, les autres au pré
			const share = Math.random();
			beast.act = share < .16 ? 'lie' : share < .3 ? 'watch' : 'graze';
			beast.until = sec + (beast.act === 'lie' ? between(5, 90) : between(2, 16));
			beast.step = sec + between(1, 7);
			beast.graze = beast.act === 'graze' ? 1 : 0;
			beast.down = beast.front = beast.rear = beast.act === 'lie' ? 1 : 0;
			beast.lookTo = beast.look = between(-.5, .5);
			beast.glance = sec + between(1, 6);
			beast.twitch = sec + between(1, 8);
		}

		if(this.still) {
			return;
		}

		// Une bête qui se couche ou se relève finit son geste avant d'en décider un autre : partie trop tôt, elle glisserait couchée
		if(beast.walk === null && this.calm === false && beast.down === (beast.act === 'lie' ? 1 : 0)) {

			if(beast.act === 'walk') {
				beast.act = 'graze';
				beast.until = sec + between(9, 26);
				beast.step = sec + between(3, 7);
			} else if(beast.act === 'graze' && sec > beast.step && beast.graze > .9) {
				// Elle avance d'un pas, le mufle dans l'herbe
				const a = beast.t + between(-.45, .45), d = between(.45, .95) * beast.size * gait.stride;
				beast.step = sec + between(3.5, 9);
				this.go(beast, { x: beast.x + Math.cos(a) * d, n: beast.n + Math.sin(a) * d }, { slow: 1.45, detour: 1.3 });
			} else if(sec > beast.until) {
				this.decide(beast, sec, between, mine);
			}

		}

		// Couchée, elle s'agenouille de l'avant puis pose l'arrière ; levée, elle lève l'arrière puis l'avant
		const lying = (beast.act === 'lie');

		if(beast.walk === null && beast.down !== (lying ? 1 : 0)) {
			beast.down = Math.max(0, Math.min(1, beast.down + (lying ? dt / 3.4 : -dt / 2.8)));
			beast.front = ease(beast.down / .5);
			beast.rear = lying ? ease((beast.down - .35) / .65) : ease((beast.down - .5) / .5);
		}

		// L'encolure suit son but comme une masse, sans à-coup
		const wanted = { graze: 1, watch: 0, lie: .06, walk: beast.low }[beast.act], pull = (beast.act === 'watch') ? beast.gait.alert : 2.6;
		beast.dip += ((wanted - beast.graze) * pull * pull - 2 * pull * beast.dip) * dt;
		beast.graze += beast.dip * dt;

		if(sec > beast.glance) {
			beast.glance = sec + between(2, 7);
			// Une bête qui guette regarde d'un côté ou de l'autre, jamais droit devant : de dos, on voit sa face
			const aside = between(-.5, .5), alert = (beast.act === 'watch' || beast.act === 'lie');
			beast.lookTo = alert ? aside + Math.sign(aside) * .25 : aside * .56;
		}

		beast.look += (beast.lookTo - beast.look) * Math.min(1, dt * 1.6);

		if(beast.walk === null) {
			beast.turning -= beast.turning * Math.min(1, dt * 3);
		}

		// Une oreille, la queue : à son tour
		if(sec > beast.twitch) {

			const lasts = between(1.6, 3.4), side = Math.random() < .5 ? 0 : 1;
			beast.twitch = sec + between(2.5, 9);

			if(Math.random() < .55) {
				if(mine('ear', .9)) {
					beast.ear = { from: sec, side };
				}
			} else if(mine('tail', lasts)) {
				beast.tail = { from: sec, to: sec + lasts, side: side * 2 - 1 };
			}

		}

	}

	decide(beast, sec, between, mine) {

		const { act, troop: { beasts } } = beast, draw = Math.random();

		if(act === 'lie') {
			beast.until = sec + 2;
			if(mine('rise', 4)) {
				beast.act = 'watch';
				beast.until = sec + between(5, 9);
			}
		} else if(act === 'graze' && draw < .3 && mine('raise', 3)) {
			beast.act = 'watch';
			beast.until = sec + between(4, 9);
		} else if(draw > .88 && beasts.filter(o => o.act === 'lie').length < Math.max(1, beasts.length * .25) && mine('lie', 5)) {
			beast.act = 'lie';
			beast.until = sec + between(35, 90);
		} else if(mine('leave', 1.7)) {
			const goal = this.goal(beast, between), far = Math.hypot(goal.x - beast.x, goal.n - beast.n);
			beast.act = 'graze';
			beast.until = sec + between(1.5, 4);
			if(this.go(beast, goal, { detour: 2.2 })) {
				beast.act = 'walk';
				beast.low = far < 4 ? .5 : .16;
			}
		} else {
			beast.until = sec + between(1, 3);
		}

	}

	// Où aller : devant soi, sans trop quitter le troupeau, et pour un petit jamais loin de sa mère
	goal(beast, between) {

		const { mother, gait, size, troop: { beasts } } = beast;

		if(mother !== null && Math.hypot(mother.x - beast.x, mother.n - beast.n) > gait.gap * 1.3) {
			const a = Math.atan2(beast.n - mother.n, beast.x - mother.x) + between(-.6, .6), d = gait.gap * between(.65, .9);
			return { x: mother.x + Math.cos(a) * d, n: mother.n + Math.sin(a) * d };
		}

		const middle = axis => beasts.reduce((sum, o) => sum + o[axis], 0) / beasts.length, x = middle('x') - beast.x, n = middle('n') - beast.n;
		const home = Math.atan2(n, x) - beast.t, back = Math.atan2(Math.sin(home), Math.cos(home)) * Math.min(.8, Math.hypot(x, n) / 40);
		const a = beast.t + back + between(-1.2, 1.2), d = between(3, 9) * Math.min(1, size / 1.2);

		return { x: beast.x + Math.cos(a) * d, n: beast.n + Math.sin(a) * d };

	}

	/**
	 * Vrai si une bête tient là sans en serrer une autre.
	 */
	fits({ kind, x, n, t, size }) {

		const body = { rig: this.kinds[kind].rig, build: [1, 1, 1], x, n, t, size };

		return this.beasts.every(o => MapSceneHerd.room(body, o) >= MapSceneHerd.CLEAR.family);

	}

	/**
	 * L'écart au sol entre deux bêtes, en mètres, `a` et `b` pouvant se tenir ailleurs qu'où elles sont : chaque corps est quatre disques
	 * de la croupe au mufle. Négatif quand elles se traversent. De loin, l'écart de leurs centres suffit.
	 */
	static room(a, b, from = a, to = b) {

		const apart = Math.hypot(from.x - to.x, from.n - to.n) - a.rig.body.front * a.size - b.rig.body.front * b.size;

		if(apart > 1) {
			return apart;
		}

		const body = ({ rig: { body: { back, front, half } }, build, size }, { x, n, t }) => {
			const round = half * build[2] * size, rump = back * size + round, long = (front - back) * size - 2 * round;
			return { round, discs: [0, 1, 2, 3].map(i => rump + long * i / 3).map(d => [x + Math.cos(t) * d, n + Math.sin(t) * d]) };
		};
		const one = body(a, from), other = body(b, to);

		return Math.min(...one.discs.flatMap(p => other.discs.map(q => Math.hypot(p[0] - q[0], p[1] - q[1])))) - one.round - other.round;

	}

	/**
	 * Part vers `goal` si le chemin est libre d'un bout à l'autre et ne dépasse pas `detour` fois la ligne droite.
	 */
	go(beast, goal, { slow = 1, detour = 2 } = {}) {

		const { size, gait } = beast, ds = .06 * size, points = MapSceneHerd.route(beast, goal, gait.turn * size, ds), length = (points === null) ? 0 : (points.length - 1) * ds;

		if(length < .2 * size || length > detour * Math.hypot(goal.x - beast.x, goal.n - beast.n)) {
			return false;
		}

		const poses = points => points.filter((_, i) => i % 6 === 0 || i === points.length - 1).map(({ x, z, turn }) => ({ x, n: -z, t: turn })), path = poses(points), end = path.at(-1);

		const free = this.beasts.every(o => {

			if(o === beast) {
				return true;
			}

			const family = (beast.mother === o || o.mother === beast), gap = Math.max(gait.gap, o.gait.gap) * (family ? .5 : (beast.young || o.young) ? .75 : 1), clear = MapSceneHerd.CLEAR[family ? 'family' : 'others'];

			// Deux bêtes déjà proches peuvent toujours s'écarter
			return (o.walk ? poses(o.walk.gait.points) : [o]).every(q => {
				const now = MapSceneHerd.room(beast, o, beast, q);
				return Math.hypot(q.x - end.x, q.n - end.n) >= Math.min(gap, Math.hypot(q.x - beast.x, q.n - beast.n)) && path.every(p => MapSceneHerd.room(beast, o, p, q) >= Math.min(clear, now));
			});

		});

		// Le sol se juge à chaque point du trajet : entre deux poses, un virage passe plus près de l'eau qu'elles
		if(free === false || points.every(({ x, z }) => this.may(beast, { x, n: -z })) === false) {
			return false;
		}

		this.start(beast, points, ds, slow);

		return true;

	}

	/* ------------------------------------------------------------------ La pose */

	// La rotation d'un cap, d'une assiette et d'un roulis, par lignes. Un cap positif tourne à gauche, une assiette positive lève l'avant,
	// un roulis positif penche à droite
	static turn(yaw, pitch, roll, out) {

		const ca = Math.cos(yaw), sa = Math.sin(yaw), cb = Math.cos(pitch), sb = Math.sin(pitch), cc = Math.cos(roll), sc = Math.sin(roll);

		out[0] = ca * cb; out[1] = sa * sc - ca * sb * cc; out[2] = ca * sb * sc + sa * cc;
		out[3] = sb; out[4] = cb * cc; out[5] = -cb * sc;
		out[6] = -sa * cb; out[7] = sa * sb * cc + ca * sc; out[8] = ca * cc - sa * sb * sc;

		return out;

	}

	static times(a, b, out) {

		for(let i = 0; i < 9; i += 3) {
			const x = a[i], y = a[i + 1], z = a[i + 2];
			out[i] = x * b[0] + y * b[3] + z * b[6];
			out[i + 1] = x * b[1] + y * b[4] + z * b[7];
			out[i + 2] = x * b[2] + y * b[5] + z * b[8];
		}

		return out;

	}

	// Le point `b` d'un os tourné par `R`, dont le point de repos `a` est en `from`
	static carry(R, from, a, b, k = 1) {

		const x = (b[0] - a[0]) * k, y = (b[1] - a[1]) * k, z = (b[2] - a[2]) * k;

		return [from[0] + R[0] * x + R[1] * y + R[2] * z, from[1] + R[3] * x + R[4] * y + R[5] * z, from[2] + R[6] * x + R[7] * y + R[8] * z];

	}

	/**
	 * Écrit dans `data`, à partir de `row`, les os d'une bête à l'instant `sec`. Tout se calcule dans le repère de la bête, à la taille du
	 * modèle, puis passe dans la scène.
	 */
	pose(beast, sec, data, row) {

		const { rig, feet, build, size, gait, walk, pace, seed, head: big } = beast, { pivots, center } = rig, { carry, turn, NECK } = MapSceneHerd;
		const [bassin, poitrail, neck, nape, head, bone, hoof] = this.turns ??= Array.from({ length: 7 }, () => new Float64Array(9));

		/* Le corps suit le sol sous ses quatre appuis, et non ses pieds : une patte qui monte une pente le ferait monter par à-coups */

		const ct = Math.cos(beast.t), st = Math.sin(beast.t);
		const [hl, fl, hr, fr] = rig.legs.map(({ toe }) => this.ground.height(beast.x + (toe[0] * ct + toe[2] * st) * size, beast.n + (toe[0] * st - toe[2] * ct) * size));
		const front = (fl + fr) / 2, rear = (hl + hr) / 2, level = (front + rear) / 2;
		const uphill = (front - rear) / (rig.base * build[0] * size), aside = (hr + fr - hl - fl) / 2 / (rig.track * size), slope = Math.atan(uphill);

		// Au pas, la croupe puis le garrot montent quand la patte qui porte passe à la verticale, et le corps passe sur le côté qui porte
		const at = (walk === null) ? 0 : (walk.at + walk.first / 4) * 2 * Math.PI, sway = Math.cos(at - 5.1) * pace, breath = Math.sin(sec * 1.7 + seed);
		const highRear = Math.cos(2 * at - 2.3) * .017 * pace, highFront = Math.cos(2 * at + .8) * .017 * pace;
		// Le tronc grandit autour de son centre : le ventre d'une bête haute est plus bas que celui du modèle
		const [sunk, sag, splay] = gait.settle, belly = low => center[1] + (low - center[1]) * build[1] + sunk * pivots.tete[1], lowFront = belly(rig.belly.front) * beast.front, lowRear = belly(rig.belly.rear) * beast.rear;
		// La tête au sol tire l'avant un peu vers le bas
		const bow = .035 * Math.max(0, beast.graze - .3) * (1 - beast.front);
		// L'échine se creuse et se bombe à chaque pas : la croupe et le garrot descendent quand le milieu du dos monte
		const arch = Math.cos(2 * at - .75) * .045 * pace;
		const dy = (highFront + highRear - lowFront - lowRear - bow) / 2 - .008 + arch * rig.base * .25, dz = -sway * .016;
		const pitch = slope + (highFront - highRear + lowRear - lowFront - bow) / rig.base;
		const roll = -Math.atan(aside) * .3 - sway * .03, flex = Math.max(-.34, Math.min(.34, beast.turning * .3 * size));

		// Couchée, elle bascule sur une hanche, et le poitrail reste presque droit
		const hip = Math.sign(Math.sin(seed)) * beast.rear;

		// Au pas, la hanche avance avec sa patte et tombe quand celle-ci se lève, et le dos ondule entre la croupe et les épaules
		const twist = Math.sin(at - 1.2) * pace;

		turn(-flex - twist * .095, pitch + arch + sag * beast.rear, roll + twist * .085 + hip * .2, bassin);
		turn(flex + twist * .07, pitch - arch, roll - twist * .06 + hip * .07, poitrail);

		// L'os `i` dans la scène : tourné par `R`, étiré de `k`, son point de repos `rest` en `p`
		const write = (i, R, k, p, rest) => {

			const o = row + i * 12;

			for(let c = 0; c < 3; c++) {
				const s = size * (typeof k === 'number' ? k : k[c]), x = R[c] * s, z = R[c + 6] * s;
				data[o + c] = x * ct + z * st;
				data[o + 4 + c] = R[c + 3] * s;
				data[o + 8 + c] = z * ct - x * st;
			}

			const back = r => data[o + r] * rest[0] + data[o + r + 1] * rest[1] + data[o + r + 2] * rest[2];
			data[o + 3] = beast.x + (p[0] * ct + p[2] * st) * size - back(0);
			data[o + 7] = level + p[1] * size - back(4);
			data[o + 11] = -beast.n + (p[2] * ct - p[0] * st) * size - back(8);

		};
		const middle = [center[0], center[1] + dy, center[2] + dz], trunk = (R, p) => carry(R, middle, center, [center[0] + (p[0] - center[0]) * build[0], center[1] + (p[1] - center[1]) * build[1], center[2] + (p[2] - center[2]) * build[2]]);
		const wide = [build[0], build[1] * (1 + breath * .004), build[2] * (1 + breath * .009)];

		// Chaque sabot sur son empreinte, et la hanche que le tronc lui donne. L'épaule et la hanche accompagnent le pied, d'une part de son
		// chemin réglée à l'oeil : moins, la patte est trop courte pour la foulée et le corps descend à chaque pas ; plus, elle quitte la cuisse
		const stand = (leg, fold, { x, n, y, t, dip, lean, lift = 0, heel = 0 }, gone = 0) => {

			const dx = (x - beast.x) / size, dn = (n - beast.n) / size, tilt = [t - beast.t, dip - heel - fold * (leg.fore ? 1.75 : -.2), -lean];
			const ankle = carry(turn(...tilt, hoof), [dx * ct + dn * st - gone, (y - level) / size + lift, dx * st - dn * ct], leg.toe, leg.ankle), hip = trunk(leg.fore ? poitrail : bassin, leg.hip);

			hip[0] += (ankle[0] - leg.ankle[0] * build[0]) * (leg.fore ? .42 : .38) * (1 - fold);

			// Ce dont le corps doit descendre pour que la patte, au bout de sa longueur, touche
			const length = (leg.upper + leg.lower) * MapSceneHerd.TAUT;

			return { tilt, ankle, hip, short: hip[1] - ankle[1] - Math.sqrt(Math.max(0, length * length - (hip[0] - ankle[0]) ** 2 - (hip[2] - ankle[2]) ** 2)) };

		};
		const limbs = rig.legs.map((leg, i) => {

			const foot = feet[i], fold = leg.fore ? beast.front : beast.rear, now = stand(leg, fold, foot);

			if(foot.swing === null) {
				return { leg, fold, ...now, free: false, short: now.short * (1 - fold) };
			}

			// Une patte levée ne porte rien : le corps se défait de l'empreinte qu'elle quitte, et s'abaisse peu à peu vers celle qui l'attend
			const { k, from, to } = foot.swing, stretch = (1 - gait.duty) * walk.gait.stride / size * pace, left = stand(leg, fold, from, -k * stretch), next = stand(leg, fold, to, (1 - k) * stretch);

			return { leg, fold, ...now, free: true, short: Math.max(left.short * (1 - MapSceneGait.reach(k / .6)), next.short * MapSceneGait.reach((k - .1) / .85)) * (1 - fold) };

		});

		// Une patte loin de sa hanche est au bout de sa longueur : le corps s'abaisse sur elle
		const sink = Math.max(0, ...limbs.map(({ short }) => short));

		middle[1] -= sink;

		write(0, bassin, wide, middle, center);
		write(1, poitrail, wide, middle, center);

		/* La tête : l'encolure et la nuque se partagent la flexion, de la tête haute au mufle dans l'herbe */

		const low = Math.max(0, Math.min(1.05, beast.graze)), biting = (low > .9 && walk === null);
		const chewing = (beast.act === 'walk') ? 0 : Math.sin(sec * (biting ? 5.1 : 7.2) + seed), nod = Math.cos(2 * at - .7) * gait.nod * pace;
		// Le chanfrein descend vers la verticale quand elle broute
		const tilt = -.72 * low + (1 - low) * (gait.brow + .04 * Math.sin(sec * .5 + seed)) + chewing * (biting ? .035 : .018) + nod * .6;
		const root = trunk(poitrail, pivots.encolure), { mufle } = rig.anchors, long = beast.neck * big * (1 + .18 * low), span = (a, b, k = long) => [(b[0] - a[0]) * k, (b[1] - a[1]) * k];
		// L'épaule accompagne l'encolure vers l'herbe : elle avance et descend, et le cou s'allonge
		root[0] += .075 * low * pivots.encolure[1];
		root[1] -= .13 * low * pivots.encolure[1];

		const [ux, uy] = span(pivots.encolure, pivots.nuque), [vx, vy] = span(pivots.nuque, pivots.tete), [mx, my] = span(pivots.tete, mufle, big), muzzle = Math.sin(tilt) * mx + Math.cos(tilt) * my;
		// La hauteur du mufle décroit avec la flexion : la bissection trouve celle qui le pose sur l'herbe
		const muzzled = a => root[1] + Math.sin(a * NECK) * ux + Math.cos(a * NECK) * uy + Math.sin(a) * vx + Math.cos(a) * vy + muzzle;
		const grass = this.grass(beast, level) - .005 + (biting ? .02 * Math.max(0, Math.sin(sec * 1.3 + seed * 3)) : 0);
		let down = rig.lowest, up = 0;

		for(let i = 0; i < 12; i++) {
			const half = (down + up) / 2;
			if(muzzled(half) > grass) {
				up = half;
			} else {
				down = half;
			}
		}

		const bend = up * low - (gait.droop[0] + (gait.droop[1] - gait.droop[0]) * pace) * (1 - low) + nod + breath * .006, yaw = flex * 1.1 + beast.look * (1 - .35 * low);

		turn(yaw * .45, bend * NECK, 0, neck);
		turn(yaw * .8, bend, 0, nape);
		turn(yaw, tilt, chewing * .01, head);

		const nuque = carry(neck, root, pivots.encolure, pivots.nuque, long), poll = carry(nape, nuque, pivots.nuque, pivots.tete, long);

		write(2, neck, long, root, pivots.encolure);
		write(3, nape, long, nuque, pivots.nuque);
		write(4, head, big, poll, pivots.tete);

		// Une oreille garde son plat vers le ciel, tête haute ou basse : c'est d'en haut qu'on la voit. Celle qui chasse une mouche bat
		for(const [side, sign, name] of [[0, 1, 'oreille-gauche'], [1, -1, 'oreille-droite']]) {
			const since = (beast.ear?.side === side) ? sec - beast.ear.from : 1, flick = (since < .5) ? Math.sin(since * 25) * Math.sin(since * 2 * Math.PI) : 0;
			MapSceneHerd.times(head, turn(sign * (flick * .5 + .12 * Math.sin(sec * .6 + seed + side)), .7 * low, -sign * (.14 * low + flick * .4), hoof), bone);
			write(5 + side, bone, big, carry(head, poll, pivots.tete, pivots[name], big), pivots[name]);
		}

		/* La queue pend, balance au pas, et bat quand la bête chasse les mouches */

		const { from = 0, to = 0, side = 1 } = beast.tail ?? {}, beating = (sec < to) ? Math.min(1, (sec - from) * 2, (to - sec) * 2) * side : 0;
		// Chaque tronçon suit le précédent avec un temps de retard, comme un fouet
		const whip = (late, step, beat) => Math.cos(at - 5.1 - late) * pace * step + beating * Math.sin((sec - from) * 5.2 - late) * beat, tail = trunk(bassin, pivots.queue);

		turn(0, pitch * .4 + Math.abs(beating) * .15, whip(0, .13, .55), bone);
		write(7, bone, 1, tail, pivots.queue);

		if(rig.horned) {
			write(10, head, big * beast.horn, carry(head, poll, pivots.tete, pivots.corne, big), pivots.corne);
			write(11, bassin, beast.udder, trunk(bassin, pivots.pis), pivots.pis);
		}

		if(rig.tufted) {
			const lash = carry(bone, tail, pivots.queue, pivots.fouet);
			turn(0, Math.abs(beating) * .2, whip(0, .13, .55) + whip(.8, .1, .5), bone);
			write(8, bone, 1, lash, pivots.fouet);
			turn(0, Math.abs(beating) * .25, whip(0, .13, .55) + whip(.8, .1, .5) + whip(1.7, .12, .6), hoof);
			write(9, hoof, 1, carry(bone, lash, pivots.fouet, pivots.toupet), pivots.toupet);
		}

		/* Les pattes : de la hanche que porte le tronc au sabot que tient le sol */

		for(const { leg, fold, tilt, ankle, hip, free } of limbs) {

			hip[1] -= sink;
			turn(...tilt, hoof);

			if(fold > 0) {
				// Couchée, la patte se range contre le flanc : son haut remonte dans le corps, le genou part vers l'avant ou le jarret vers
				// l'arrière, à terre, et le canon se replie dessous. Du côté où la bête bascule, le postérieur passe sous le ventre
				const { upper, lower, bend } = leg, ground = .17 * lower, side = Math.sign(leg.hip[2]), under = (leg.fore === false && side * Math.sin(seed) > 0);
				hip[0] -= bend * .2 * upper * fold;
				hip[1] += Math.max(0, ground + (leg.fore ? .8 : .86) * upper - hip[1]) * fold;
				const lying = [hip[0] + bend * (Math.sqrt(Math.max(0, upper * upper - (hip[1] - ground) ** 2)) - lower), ground, leg.hip[2] * (leg.fore ? .95 : under ? .6 : splay)];
				for(let c = 0; c < 3; c++) {
					ankle[c] += (lying[c] - ankle[c]) * fold;
				}
				ankle[1] += Math.sin(Math.PI * fold) * .03;
			}

			// Une patte levée plus loin que sa longueur se replie vers sa hanche
			const over = free ? Math.max(1, MapSceneHerd.distance(hip, ankle) / ((leg.upper + leg.lower) * MapSceneHerd.TAUT)) : 1;
			for(let c = 0; c < 3; c++) {
				ankle[c] = hip[c] + (ankle[c] - hip[c]) / over;
			}

			// Le genou se place là où les deux segments se joignent. Au bout de sa course, la patte s'étire à peine plutôt que de quitter le sol
			const reach = MapSceneHerd.distance(hip, ankle), k = Math.max(1, reach / ((leg.upper + leg.lower) * .999)), upper = leg.upper * k, lower = leg.lower * k;
			const span = Math.max(reach, Math.abs(upper - lower) + .001), a = (upper * upper - lower * lower + span * span) / (2 * span), h = Math.sqrt(Math.max(0, upper * upper - a * a)) * leg.bend;
			const [e, f, right] = MapSceneHerd.frame(hip, ankle), knee = [hip[0] + e[0] * a + f[0] * h, hip[1] + e[1] * a + f[1] * h, hip[2] + e[2] * a + f[2] * h];

			const now = [MapSceneHerd.frame(hip, knee, right), MapSceneHerd.frame(knee, ankle, right)], lay = (i, now, then, from, rest) => {

				for(let r = 0; r < 3; r++) {
					for(let c = 0; c < 3; c++) {
						bone[r * 3 + c] = now[0][r] * then[0][c] + now[1][r] * then[1][c] + now[2][r] * then[2][c];
					}
				}

				write(i, bone, k, from, rest);

			};

			lay(leg.bones[0], now[0], leg.rest[0], hip, leg.hip);
			lay(leg.bones[1], now[1], leg.rest[1], knee, leg.knee);

			if(leg.cap !== null) {
				lay(leg.cap.bone, MapSceneHerd.half(now), leg.cap.rest, knee, leg.knee);
			}

			write(leg.bones[2], hoof, 1, ankle, leg.ankle);

			// La laine suit la patte debout, et revient au tronc à mesure que la bête se couche : dressée sur une patte repliée, elle laisserait
			// voir le jour sous le corps
			const wool = row + leg.wool * 12, upright = row + leg.bones[0] * 12, body = row + (leg.fore ? 12 : 0);
			for(let c = 0; c < 12; c++) {
				data[wool + c] = data[upright + c] * (1 - fold) + data[body + c] * fold;
			}

		}

		data.set(beast.robe, row + MapSceneHerd.ROBE * 4);
		// La place de la bête, puis la pente du sol vers l'est et vers le sud
		data.set([beast.x, level, -beast.n, seed, uphill * ct + aside * st, aside * ct - uphill * st, 0, 0], row + MapSceneHerd.GROUND * 4);

	}

	// La hauteur du sol sous le mufle d'une bête qui broute, au-dessus de `level`, en mètres du modèle
	grass({ rig, x, n, t, look, size }, level) {

		const far = (rig.anchors['pince-avant'][0] + .45 * rig.pivots.tete[1]) * size, a = t + look * .3, high = away => this.ground.height(x + Math.cos(a) * away, n + Math.sin(a) * away) - level;

		// Plus le sol descend devant elle, plus l'encolure pend droit, et plus le mufle se pose près des pieds
		return high(far + .8 * high(far)) / size;

	}

	/* ------------------------------------------------------------------ L'image */

	/**
	 * Fait vivre le bétail à l'instant `sec`, puis pose celui que `seen(beast)` dit dans la vue. `pixels` est l'échelle de la vue, en
	 * pixels par mètre.
	 */
	frame(sec, pixels = Infinity, seen = () => true) {

		// Un onglet qui revient ne rattrape pas son absence, et une photo n'en laisse pas une à rattraper : aucun départ en rafale
		const dt = Math.min(.1, sec - (this.last ?? sec));

		this.last = sec;
		this.now += this.calm ? 0 : dt;

		for(const beast of this.beasts) {

			this.live(beast, this.now, dt);

			if(this.calm) {
				this.halt(beast);
			}

			if(beast.walk !== null) {
				this.stride(beast, dt);
			}

		}

		const share = (pixels < MapSceneHerd.SMALL) ? 4 : 1, { NEAR, PLAIN } = MapSceneHerd;

		this.plain.value = Math.max(0, Math.min(1, (PLAIN - pixels) / (PLAIN - NEAR)));

		this.image++;

		for(const kind of Object.values(this.kinds)) {

			const { beasts, data, texture, meshes, rows } = kind;

			if(beasts.length === 0) {
				continue;
			}

			kind.rows = beasts.filter(seen);

			const { length: count } = kind.rows, turned = (count !== rows.length || kind.rows.some((beast, i) => beast !== rows[i]));

			kind.rows.forEach((beast, i) => {
				// Une rangée qui change de bête se pose aussitôt : elle porte encore la robe et la place d'une autre
				if(turned || (this.image + i) % share === 0) {
					this.pose(beast, this.still ? beast.seed : this.now, data, i * MapSceneHerd.WIDTH * 4);
				}
			});

			// Sans bête à l'écran, l'envoi des poses à la carte graphique ne servirait à rien
			texture.needsUpdate = (count > 0);

			for(const [name, shown] of Object.entries({ near: pixels >= NEAR, far: pixels < NEAR, shade: true })) {
				meshes[name].visible = (shown && count > 0);
				meshes[name].geometry.instanceCount = count;
			}

		}

	}

}

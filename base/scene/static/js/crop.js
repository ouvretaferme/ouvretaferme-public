// Les plants d'une culture : la fusion d'un modèle cuit en une géométrie par espèce, la taille d'un plant sur sa planche,
// son pas, ses rangs, son matériau et son pool d'instances.
// Module ES sans import : three, ses compléments, les pièces de géométrie (geometry.js), le lecteur des modèles cuits
// (model.js) et la règle des ligneux (species.js) sont passés en argument. Rien ici ne crée de scène ni ne lit l'heure :
// ce qui se pose l'est sur un parent fourni, dans son repère, et le vent est un uniform de l'appelant.
// Les tailles et les pas parlent en mètres réels. Une scène qui réduit son plan convertit ce qu'elle passe (largeur,
// longueur, pas minimal, retrait) : le plancher de lisibilité et le plafond de hauteur sont des mètres, pas des fractions.

export function sceneCreateCrop(THREE, addons, geometry, sceneBuildModel, woody) {

	// Plus grande dimension qu'un plant adulte atteint au moins, soit 14 px à la vue de travail (20 px/m)
	const LEGIBLE = .7;

	// Écart au rang d'un pied de parterre, en pas, dans chaque sens
	const PITCH_SCATTER = .15;

	// Hauteur d'un plant grossi, en mètres, pour passer sous les tunnels : un plant plus grand en vrai garde 1,3 fois sa taille
	const HEIGHT_MAX = 2.4;

	// Un chou d'une espèce qui plafonne ses rangs s'élargit au plus jusqu'au double de la taille que size() lui donne
	const CABBAGE_GROWTH = 2;

	// Au-delà de 1,6 fois le chou que size() donne, un rang de chou s'ouvre en un rang de plus : un chou géant seul sur sa
	// planche ne se lit plus comme un chou
	const CABBAGE_SPLIT = 1.6;

	// Part de la largeur de la planche où se posent les rangs, centrée, que layout() rend à la scène avec eux
	const ROW_BAND = .86;

	// Écart de deux pieds de parterre sur le rang, en part de leur emprise
	const PARTERRE_PITCH = .7;

	// Le passe-pied le plus courant, en mètres : une feuille le couvre, elle n'atteint pas la planche voisine
	const ALLEY = .4;

	// Le plus grand facteur de taille qu'une scène tire pour un pied
	const TALLER = 1.12;

	// L'eucalyptus et le laurier gardent leur feuillage l'hiver
	const BARE_NEVER = new Set(['agrume', 'eucalyptus', 'laurier']);

	// Le balancement du bois, pour les modules dont le bois ploie : les cannes du framboisier et du mûrier passent l'hiver sur les fils de
	// leur palissage. Celui des autres est rigide, et la même souplesse y est celle de feuilles (sureau, myrtille)
	const WOOD_SWAY = { framboise: .2, mure: .2 };

	// La variante légère d'un module se cuit sous son nom suivi de ce suffixe : mêmes d, h, aligned, boite, couleurs et pièces
	// nommées que lui, la moitié de ses triangles au plus (test/ModelSentinel.t.php). Elle se trouve par le nom de son module et
	// non par une entrée du catalogue, si bien qu'un module partagé (concombre pour le cornichon) l'est aussi de sa variante, et
	// qu'un module qui n'en a pas reste plein
	const LIGHT = '.leger';

	// width et height en fraction de l'emprise et de la hauteur du plant, calées sur la butte du modèle pour que les deux se confondent
	const RIDGES = {
		'pomme-de-terre': { width: .68, height: .31, color: '#a87549' }
	};

	const LEAF_VERTEX = 'transformed = anchor + (transformed - anchor) * instanceLeaf.x;';

	// La floraison d'un feuillage va de 0 à 2 : à 0 il a le vert de son module, jusqu'à 1 la fleur s'ouvre, à 1 tout le houppier est en
	// fleur, puis elle passe. Chaque morceau prend son ton et le quitte d'un coup, les plus petits d'abord (flowersOf()) : mêlés, le blanc
	// et le vert font un pan gris. Un morceau qui n'a pas fleuri, ou qui vient de défleurir, a le vert de sa jeune feuille, qui passe au
	// vert du module YOUNG_LASTS plus tard : du blanc au vert sombre sans lui, le houppier est un damier.
	// flowered() est la même règle, pour une copie peinte d'avance
	const YOUNG_LEAF = new THREE.Color('#b4d274');
	const YOUNG_SHARE = .75;
	const YOUNG_LASTS = .5;
	const FLOWER_VERTEX = `float faded = instanceLeaf.y - 1.0 - flower.a * ${(1 - YOUNG_LASTS).toFixed(2)};
					if(instanceLeaf.y > 0.0 && faded <= ${YOUNG_LASTS.toFixed(2)}) {
						vColor.rgb = (instanceLeaf.y > flower.a && faded <= 0.0) ? flower.rgb : mix(vColor.rgb, vec3(${YOUNG_LEAF.toArray().map(part => part.toFixed(4)).join(', ')}), ${YOUNG_SHARE.toFixed(2)});
					}`;

	// Où la floraison trouve le premier morceau et le dernier : ni ouverts à 0, ni encore fermés à 1
	const FLOWER_RANKS = [.02, .98];

	// Le rang d'un vert qui ne fleurit pas : la floraison y est toujours passée (FLOWER_VERTEX)
	const FLOWER_NONE = -9;

	// Le pas du nombre d'or, qui répartit une part des triangles sans que deux voisins la prennent souvent ensemble
	const SCATTER_STEP = .6180339887;

	// Un seul matériau de profondeur pour tous les feuillages de l'instance : il ne dépend d'aucune espèce
	let depth = null;
	const leafDepth = () => {
		if(depth === null) {
			depth = new THREE.MeshDepthMaterial({ depthPacking: THREE.RGBADepthPacking });
			depth.onBeforeCompile = shader => {
				shader.vertexShader = 'attribute vec3 anchor;\nattribute vec2 instanceLeaf;\n' + shader.vertexShader.replace('#include <begin_vertex>', '#include <begin_vertex>\n\t' + LEAF_VERTEX);
			};
			depth.customProgramCacheKey = () => 'leafDepth';
		}
		return depth;
	};

	// L'index cuit écrit une couleur en six chiffres, sans croisillon, et le lecteur la rend telle quelle
	const colorOf = part => new THREE.Color('#' + part.color);

	// Les morceaux d'un feuillage, donné par ses pièces, une par vert, en deux partages qui donnent chacun un numéro à chaque sommet. patches
	// réunit les triangles d'une même pièce qui se touchent. tufts réunit de plus ceux de deux pièces qui ont une arête en commun : une coque
	// peinte en deux ou trois verts y est une seule touffe. Deux feuilles de verts différents qui ne se touchent que par un coin restent deux
	function tuftsOf(pieces) {

		const count = pieces.reduce((sum, { attributes: { position } }) => sum + position.count, 0);
		const spots = new Map(), corners = new Int32Array(count), greens = new Int32Array(count), parent = new Int32Array(count);
		let at = 0;

		pieces.forEach(({ attributes: { position } }, green) => {
			for(let i = 0; i < position.count; i++, at++) {
				const key = `${Math.round(position.getX(i) * 1e4)},${Math.round(position.getY(i) * 1e4)},${Math.round(position.getZ(i) * 1e4)}`;
				if(spots.has(key) === false) {
					spots.set(key, spots.size);
				}
				corners[at] = spots.get(key);
				greens[at] = green;
				parent[at] = at - at % 3;
			}
		});

		const find = i => {
			while(parent[i] !== i) {
				i = parent[i] = parent[parent[i]];
			}
			return i;
		};
		// Joint les sommets d'une même clé, et numérote ce qui est joint jusque-là
		const share = keyOf => {
			const first = new Map();
			for(let i = 0; i < count; i++) {
				const key = keyOf(i);
				if(first.has(key)) {
					parent[find(i)] = find(first.get(key));
				} else {
					first.set(key, i);
				}
			}
			return parent.map((_, i) => find(i));
		};

		return {
			patches: share(i => corners[i] * pieces.length + greens[i]),
			tufts: share(i => {
				const from = corners[i], to = corners[(i % 3 === 2) ? i - 2 : i + 1];
				return Math.min(from, to) * count + Math.max(from, to);
			})
		};

	}

	// Le point d'attache de chaque sommet d'un feuillage, vers lequel le nuanceur rétrécit d'un bloc la touffe à laquelle il appartient : le
	// centre de cette touffe, ramené au bois le plus proche. Ce centre est souvent entre deux branches, ou au bout d'une tige que le modèle ne
	// dessine pas, et la touffe y finirait en l'air.
	// wood : les pièces du bois, dans le repère du modèle
	function anchorsOf({ attributes: { position } }, tufts, wood) {

		const count = position.count, sums = new Map(), corner = new THREE.Vector3(), face = new THREE.Triangle();

		for(let i = 0; i < count; i++) {
			if(sums.has(tufts[i]) === false) {
				sums.set(tufts[i], { center: new THREE.Vector3(), corners: 0, point: new THREE.Vector3(), distance: Infinity });
			}
			const sum = sums.get(tufts[i]);
			sum.center.add(corner.fromBufferAttribute(position, i));
			sum.corners++;
		}

		for(const { center, corners } of sums.values()) {
			center.divideScalar(corners);
		}

		for(const { attributes: { position } } of wood.map(geometry.flat)) {
			for(let i = 0; i < position.count; i += 3) {
				face.setFromAttributeAndIndices(position, i, i + 1, i + 2);
				for(const sum of sums.values()) {
					const distance = face.closestPointToPoint(sum.center, corner).distanceToSquared(sum.center);
					if(distance < sum.distance) {
						sum.distance = distance;
						sum.point.copy(corner);
					}
				}
			}
		}

		const anchors = new Float32Array(count * 3);
		for(let i = 0; i < count; i++) {
			sums.get(tufts[i]).point.toArray(anchors, i * 3);
		}

		return new THREE.BufferAttribute(anchors, 3);

	}

	// La fleur de chaque sommet d'un feuillage : le ton que son triangle prend, puis le rang de son morceau, la part du houppier que
	// tiennent les morceaux plus petits que lui. Compté en surface, le rang fait passer autant de houppier d'un jour au suivant, d'un
	// module en trois grands pans comme d'un autre en cent feuilles.
	// tones va du vert le plus sombre du module au plus clair, null pour un vert que la fleur laisse tel quel. Avec share, il n'en a que
	// deux, et le premier prend cette part des triangles, sans regarder leur vert
	function flowersOf({ attributes: { position, color } }, patches, { tones, share = null }) {

		const at = [0, 1, 2].map(() => new THREE.Vector3());
		const keyOf = (attribute, i) => attribute.getX(i) + ' ' + attribute.getY(i) + ' ' + attribute.getZ(i);
		const areas = new Map(), greens = new Map();

		for(let i = 0; i < position.count; i += 3) {
			at.forEach((corner, k) => corner.fromBufferAttribute(position, i + k));
			const area = at[1].sub(at[0]).cross(at[2].sub(at[0])).length();
			areas.set(patches[i], (areas.get(patches[i]) ?? 0) + area);
			greens.set(keyOf(color, i), .2126 * color.getX(i) + .7152 * color.getY(i) + .0722 * color.getZ(i));
		}

		const whole = [...areas.values()].reduce((sum, area) => sum + area, 0), ranks = new Map(), [first, last] = FLOWER_RANKS;
		let below = 0;

		for(const [piece, area] of [...areas].sort(([, a], [, b]) => a - b)) {
			ranks.set(piece, first + (last - first) * below / whole);
			below += area;
		}

		const shades = [...greens].sort(([, a], [, b]) => a - b).map(([green]) => green);
		const paints = tones.map(tone => (tone === null) ? null : new THREE.Color(tone).toArray());
		const flowers = new Float32Array(position.count * 4);

		for(let i = 0; i < position.count; i++) {
			const face = Math.floor(i / 3), tone = (share === null) ? shades.indexOf(keyOf(color, i)) : (face * SCATTER_STEP % 1 < share) ? 0 : 1;
			flowers.set((paints[tone] === null) ? [0, 0, 0, FLOWER_NONE] : [...paints[tone], ranks.get(patches[i])], i * 4);
		}

		return new THREE.BufferAttribute(flowers, 4);

	}

	// Un plant = UNE géométrie, couleurs et balancement portés par les sommets, donc un seul appel de dessin par espèce.
	// sink enfonce le plant d'une fraction de la hauteur de sa racine : posée sur la planche, une racine entière se lit comme
	// un légume déjà arraché, avec une ombre détachée du pied. La racine est l'ensemble des pièces rigides (sway 0), que le
	// vent ne fait pas bouger parce qu'elles sont en terre ; un modèle sans pièce rigide prend sa pièce la plus basse
	// wood, pour un feuillage seul : ce qui dit d'une pièce qu'elle est du bois où ses touffes tiennent
	function fuse(model, { sink = 0, keep = null, wood = null, flowers = null } = {}) {

		const build = parts => parts.map(part => {
			const piece = geometry.paint(geometry.flat(part.geometry), colorOf(part));
			const count = piece.attributes.position.count;
			piece.setAttribute('sway', new THREE.BufferAttribute(new Float32Array(count).fill(part.sway), 1));
			return piece;
		});

		// Les sommets identiques (position, normale, couleur, balancement) sont fusionnés : la géométrie indexée passe chaque
		// sommet une seule fois dans le nuanceur de sommets au lieu d'une fois par triangle, et les cultures sont limitées par
		// ce nuanceur
		const whole = addons.mergeVertices(addons.mergeGeometries(build(model.parts)));

		// Emprise ramenée à 1 m, hauteur à 1 m, pied à y = 0 : l'instance donne la taille réelle
		whole.computeBoundingBox();
		const box = whole.boundingBox, size = box.getSize(new THREE.Vector3());
		const k = 1 / Math.max(size.x, size.z);

		// keep ne garde qu'une partie des pièces (le bois d'un arbre sans ses feuilles), mise à l'échelle par la boite du modèle
		// entier : les pièces gardées restent exactement où elles sont dans le modèle complet, à la même taille
		const pieces = keep === null ? null : build(model.parts.filter(keep)), merged = pieces === null ? null : addons.mergeGeometries(pieces);

		if(wood !== null) {

			const { patches, tufts } = tuftsOf(pieces);
			merged.setAttribute('anchor', anchorsOf(merged, tufts, model.parts.filter(wood).map(part => part.geometry)));

			// La fleur garde le partage par vert : une touffe entière qui blanchirait d'un coup ferait fleurir l'arbre par grands pans
			if(flowers !== null) {
				merged.setAttribute('flower', flowersOf(merged, patches, flowers));
			}

		}

		const fused = keep === null ? whole : addons.mergeVertices(merged);

		fused.translate(0, -box.min.y, 0);
		fused.scale(k, 1 / size.y, k);

		let sunk = 0;
		if(sink > 0) {
			const boxes = model.parts.map(part => ({ sway: part.sway, box: new THREE.Box3().setFromBufferAttribute(part.geometry.attributes.position) }));
			const rigid = boxes.filter(part => part.sway === 0);
			const root = rigid.length ? rigid.reduce((union, part) => union.union(part.box), new THREE.Box3()) : boxes.reduce((low, part) => part.box.min.y < low.box.min.y ? part : low).box;
			sunk = sink * (root.max.y - root.min.y) / size.y;
			fused.translate(0, -sunk, 0);
		}

		// translate et scale ne déplacent que les positions : les points d'attache suivent le même chemin, à la main
		const anchor = fused.attributes.anchor;
		if(anchor) {
			for(let i = 0; i < anchor.count; i++) {
				anchor.setXYZ(i, anchor.getX(i) * k, (anchor.getY(i) - box.min.y) / size.y - sunk, anchor.getZ(i) * k);
			}
		}

		fused.computeBoundingSphere();

		return { geometry: fused, d: model.d, h: model.h, aligned: model.aligned, triangles: geometry.triangles(fused), reach: reachOf(fused, model.aligned) };

	}

	// Du pied au bout de sa plus longue feuille, en part de l'emprise : le long du rang et en travers pour un modèle aligné, à la
	// ronde pour un pied qui tourne au hasard
	function reachOf({ attributes: { position } }, aligned) {
		const reach = { along: 0, across: 0 };
		for(let i = 0; i < position.count; i++) {
			const x = Math.abs(position.getX(i)), z = Math.abs(position.getZ(i)), round = Math.hypot(x, z);
			reach.along = Math.max(reach.along, aligned ? x : round);
			reach.across = Math.max(reach.across, aligned ? z : round);
		}
		return reach;
	}

	// Le modèle d'un module du catalogue pour une entrée : le pied entier, et ce que la scène en montre à part.
	// Une entrée peut montrer un module qui ne porte pas son nom (couvert, pour l'engrais vert), et fixer alors son emprise par d et sa
	// hauteur par h
	function read(baked, entry, module, light, flowers) {

		const model = sceneBuildModel(THREE, baked, (light && baked.index.models[module + LIGHT] !== undefined) ? module + LIGHT : module);

		const repaint = (from, to) => {
			for(const part of model.parts.filter(part => colorOf(part).equals(new THREE.Color(from)))) {
				part.color = to.slice(1);
			}
		};

		if(entry.base) {
			for(const key of ['color', 'leaf', 'accent']) {
				if(entry[key] !== entry.base[key]) {
					repaint(entry.base[key], entry[key]);
				}
			}
		}

		// Les teintes d'un module emprunté que l'espèce ne partage pas, comme la peau noire du radis rave pour le radis rond
		for(const [from, to] of Object.entries(entry.repaint ?? {})) {
			repaint(from, to);
		}

		const sink = entry.sink ?? 0;
		const own = fused => ({ ...fused, d: entry.d ?? fused.d, h: entry.h ?? fused.h, species: entry });
		const some = keep => model.parts.some(keep);

		// Un arbre ou un arbuste sans ses feuilles : le bois du même modèle (tronc, charpente, cannes, palissage), rien d'autre.
		// Un module qui ne sépare pas son bois garde ses feuilles toute l'année
		const limber = WOOD_SWAY[module] ?? 0;
		const wood = part => part.sway <= limber, foliage = part => part.sway > limber, fruit = part => part.name === 'fruit';
		const sheds = woody(entry) && !BARE_NEVER.has(module) && some(wood) && some(foliage);

		return {
			...own(fuse(model, { sink })),
			bare: sheds ? own(fuse(model, { sink, keep: wood })) : null,
			// Le feuillage seul, avec ses points d'attache : posé sur le bois, il pousse et tombe sans que le tronc bouge
			leaves: sheds ? own(fuse(model, { sink, keep: foliage, wood, flowers: flowers[entry.slug.split('~')[0]] ?? null })) : null,
			// Les fruits seuls d'un module qui porte les siens, dans la boite du modèle entier : posés sur le pied nu à la même
			// échelle, ils tombent exactement où le module complet les montre
			fruits: some(fruit) ? own(fuse(model, { sink, keep: fruit })) : null
		};

	}

	// La hauteur d'un plant grossi, jamais au-delà de HEIGHT_MAX sauf pour garder 1,3 fois sa taille vraie
	const ceiling = model => Math.max(model.h * 1.3, HEIGHT_MAX);

	// L'emprise que prend au plus un pied sur la part de planche de sa série, une fois ses rangs posés : ses feuilles couvrent au plus un
	// passe-pied (spill, models()) au-delà de chaque bord. Aux bouts, où la planche porte une autre série, la borne est celle d'un pied
	// seul, au milieu de la sienne : ses feuilles n'y entrent pas de plus d'un passe-pied, et les fruits que porte son module n'y entrent
	// pas (carried). À plusieurs, le premier et le dernier sont plus près du bout, et leurs feuilles vont plus loin sur la série voisine,
	// comme celles de tout pied sur le suivant. La part que l'espèce déclare (fill) vaut de la longueur de la série comme de la largeur
	// de la planche, sauf pour un modèle aligné, qui y déclare sa longueur
	const room = (model, width, length, lines) => {
		if(model.spill === Infinity) {
			return Infinity;
		}
		const stray = model.species.parterre ? PITCH_SCATTER * PARTERRE_PITCH : 0;
		const side = width / 2 - ROW_BAND * width * (lines - 1) / (2 * lines);
		return Math.min(
			(side + model.spill) / (model.reach.across * TALLER + stray),
			(length / 2 + model.spill) / (model.reach.along * TALLER + stray),
			length / 2 / (model.carried * TALLER),
			(model.species.fill === undefined || model.aligned) ? Infinity : length * model.species.fill
		);
	};

	// widest est l'emprise à ne pas dépasser, celle que room() laisse au pied
	const size = (model, width, scale, widest = Infinity) => {

		// Un arbre ou une liane garde sa taille vraie : grossi comme un légume, un noyer couvrirait la parcelle, et sa taille
		// vraie le fait déjà lire de loin
		if(model.species.family === 'tree') {
			return { d: model.d, h: model.h };
		}

		// Un seul facteur grossit l'emprise et la hauteur : avec deux, l'emprise bornée par la planche et la hauteur libre,
		// un buisson large devient un vase plus haut que large. L'emprise vise 1,3 fois la largeur de la planche, avec un
		// grossissement minimal de 1,2 tant que le pied tient dans sa place (widest). L'espèce qui déclare une taille réduite (size sous 1) n'a pas ce minimum : elle demande
		// à tenir dans sa planche, et il ferait déborder son module dès qu'il est plus large qu'elle. Celle qui déclare la
		// part de la planche que son pied couvre au plus (fill) non plus : la fraise et la courgette, dont les fruits, au bord des
		// feuilles, sortiraient de leur planche, la sucrine, que le plancher de lisibilité rendrait aussi grande qu'une romaine, jusqu'à
		// 10 cm hors de sa planche, les laitues pommée et batavia, dont la collerette étalée en sortirait de 17 cm au plus
		const least = (model.species.size < 1 || model.species.fill !== undefined) ? 0 : 1.2;
		const declared = model.species.size ?? 1;
		// Une taille réduite s'applique plus bas : la borne porte sur l'emprise qu'elle laissera
		const k = Math.min(scale, widest / Math.min(1, declared) / model.d, Math.max(least, width * (model.species.fill ?? 1.3) / model.d));
		// La hauteur reçoit au plus un quart de plus que l'emprise, pour rester lisible de loin, et ne dépasse pas ceiling()
		// pour passer sous les tunnels
		const d = model.d * k, h = Math.min(model.h * Math.min(scale, k * 1.25), ceiling(model));

		// L'emprise suit le plancher de lisibilité dans la limite de deux rangs par planche, la hauteur n'a pas de voisin à gêner.
		// L'espèce qui déclare sa part de planche (fill) rapetisse d'un bloc : la hauteur montée seule fait d'une touffe basse un bouquet
		const floor = model.species.fill === undefined ? LEGIBLE / Math.max(d, h) : 1;
		const fitted = floor > 1 ? { d: Math.max(d, Math.min(d * floor, width * .43)), h: h * floor } : { d, h };

		// Une espèce peut déclarer sa taille (size), en fraction de celle que la planche lui donnerait : l'emprise du module ne
		// suffit pas à la régler, le grossissement se cale sur la largeur de la planche et la rattrape. Au-dessus de 1, elle
		// s'arrête à ce que la planche peut porter : un rang ne déborde pas dans l'allée
		const factor = declared > 1 ? Math.max(1, Math.min(declared, width * .9 / fitted.d, widest / fitted.d)) : declared;

		return factor === 1 ? fitted : { d: fitted.d * factor, h: fitted.h * factor };

	};

	// Une culture semée dru (module couvert) se plante à la moitié de son emprise, ses gerbes se chevauchent en nappe sans
	// terre visible, et une espèce en parterre à 0,7 fois son emprise pour former un tapis. Une espèce au feuillage fin laisse
	// voir la terre entre deux pieds au pas commun : elle déclare son pas (pitch), en fraction de son emprise
	const pitch = (model, d, density) => d * (model.species.module === 'couvert' ? .5 : model.species.parterre ? PARTERRE_PITCH : model.species.pitch ?? density);

	// Deux rangs par défaut : au-delà, les plants rapetissent jusqu'à ne plus se reconnaitre de loin. Une espèce semée très
	// dense déclare les siens (rows), un parterre en garde trois pour ne pas montrer la terre, et un couvert quatre : sa
	// touffe est une gerbe étroite au pied, trois rangs laissent une bande de terre entre eux
	const rows = model => model.species.rows ?? (model.species.module === 'couvert' ? 4 : model.species.parterre ? 3 : 2);

	// Ce que chaque triangle d'un modèle montre à qui le regarde de haut, compté en cases d'une grille et additionné sur huit côtés : ce
	// qu'il y couvre seul (alone), et ce qu'il en reste une fois ôté ce que les autres cachent (seen). Un modèle tient dans un cube et
	// l'instance l'aplatit ou l'étire : il se regarde à sa vraie proportion, rise étant la hauteur du pied en part de son emprise. Jugé dans
	// son cube, un feuillage étalé comptait pour couverte la terre qu'il ne cache que debout, et ses fruits se découvraient
	//
	// feet, les pieds où la forme se répète : { x, z, turn, wide, tall }, en part de l'emprise d'un pied. Un pied seul par défaut. cells compte
	// les cases d'une emprise
	const SIDES = 8, CELLS = 36, SLANT = Math.PI / 4;
	const seen = (position, rise, feet = [{ x: 0, z: 0, turn: 0, wide: 1, tall: rise }], sides = SIDES, cells = CELLS) => {

		const total = position.count / 3, faces = Array.from({ length: total }, () => ({ alone: 0, seen: 0 }));
		const reach = Math.max(...feet.map(({ x, z }) => Math.hypot(x, z))), low = .5 + reach * Math.sin(SLANT);
		const columns = Math.ceil(2 * cells * (1 + reach)), lines = Math.ceil(cells * (2 * low + rise * Math.cos(SLANT)));

		// Le triangle qui se voit dans chaque case, compté depuis 1, et sa distance. Les pieds d'une nappe, loin l'un de l'autre pour leur
		// taille, font une grille presque toute vide : seules les cases d'un triangle s'écrivent et s'effacent
		const depth = new Float32Array(columns * lines), front = new Int32Array(columns * lines);
		const across = new Float64Array(total * 3), up = new Float64Array(total * 3), toward = new Float64Array(total * 3);

		// Les cases où un triangle se voit de ce côté
		const drawn = [];

		// Le pied tourné sur lui-même, vu de ce côté : sa place d'abord, puis la forme dans son propre repère
		const look = (side, foot) => {

			const eye = (side + .5) * 2 * Math.PI / sides, turn = eye + foot.turn, cos = Math.cos(turn) * foot.wide, sin = Math.sin(turn) * foot.wide;
			const middle = 1 + reach + (foot.z * Math.cos(eye) - foot.x * Math.sin(eye)), back = foot.x * Math.cos(eye) + foot.z * Math.sin(eye);

			for(let i = 0; i < total * 3; i++) {
				const x = position.getX(i), y = position.getY(i) * foot.tall, z = position.getZ(i), away = back + x * cos + z * sin;
				across[i] = (middle + z * cos - x * sin) * cells;
				up[i] = (low + y * Math.cos(SLANT) - away * Math.sin(SLANT)) * cells;
				toward[i] = y * Math.sin(SLANT) + away * Math.cos(SLANT);
			}

			for(let i = 0; i < total; i++) {

				const x0 = across[i * 3], x1 = across[i * 3 + 1], x2 = across[i * 3 + 2], y0 = up[i * 3], y1 = up[i * 3 + 1], y2 = up[i * 3 + 2];
				const area = (x1 - x0) * (y2 - y0) - (y1 - y0) * (x2 - x0);

				if(area === 0) {
					continue;
				}

				const left = Math.max(0, Math.floor(Math.min(x0, x1, x2))), right = Math.min(columns - 1, Math.max(x0, x1, x2)), top = Math.min(lines - 1, Math.max(y0, y1, y2));

				for(let v = Math.max(0, Math.floor(Math.min(y0, y1, y2))); v <= top; v++) {

					const y = v + .5;

					for(let u = left; u <= right; u++) {

						const x = u + .5;
						const a = ((x1 - x) * (y2 - y) - (y1 - y) * (x2 - x)) / area;

						if(a < 0) {
							continue;
						}

						const b = ((x2 - x) * (y0 - y) - (y2 - y) * (x0 - x)) / area, c = 1 - a - b;

						if(b < 0 || c < 0) {
							continue;
						}

						const near = a * toward[i * 3] + b * toward[i * 3 + 1] + c * toward[i * 3 + 2], cell = v * columns + u;
						faces[i].alone++;

						if(front[cell] === 0) {
							drawn.push(cell);
						} else if(near <= depth[cell]) {
							continue;
						}

						depth[cell] = near;
						front[cell] = i + 1;

					}

				}

			}

		};

		for(let side = 0; side < sides; side++) {

			for(const foot of feet) {
				look(side, foot);
			}

			for(const cell of drawn) {
				faces[front[cell] - 1].seen++;
				front[cell] = 0;
			}

			drawn.length = 0;

		}

		return faces;

	};

	// La teinte d'une forme éclaircie, ramenée à celle que full montre dans la même nappe. Des pieds serrés se cachent l'un l'autre et n'y
	// montrent que leur haut : une forme qui rend la couleur du pied seul y change celle du champ. feet, une part de la nappe, comme seen()
	// les prend
	const toned = (full, thin, rise, feet) => {

		const mean = geometry => {

			const { position, color } = geometry.attributes, sum = [0, 0, 0];
			let shown = 0;

			seen(position, rise, feet, 4, 12).forEach((face, i) => {
				shown += face.seen;
				[color.getX(i * 3), color.getY(i * 3), color.getZ(i * 3)].forEach((part, k) => sum[k] += part * face.seen);
			});

			return sum.map(part => part / shown);

		};

		const wanted = mean(full), now = mean(thin), { color } = thin.attributes;

		for(let i = 0; i < color.count; i++) {
			color.setXYZ(i, ...[color.getX(i), color.getY(i), color.getZ(i)].map((part, k) => part * wanted[k] / (now[k] || 1)));
		}

		return thin;

	};

	// Une géométrie ramenée à kept triangles au plus, pour une vue si éloignée que ses feuilles font moins d'un pixel. Le pied y garde sa
	// teinte, sa hauteur et ce qu'il couvre de terre : dans chaque couleur, les triangles qui se voient se rangent par hauteur en
	// tranches égales, et le plus large de chaque tranche s'agrandit jusqu'à ce que la couleur se voie autant qu'avant. Une couleur trop
	// peu vue pour garder un triangle se fond dans la première. Agrandis, les triangles se cachent l'un l'autre : leur taille se corrige
	// FITS fois. Aucun ne sort de la boite du modèle, que ses voisins et sa planche lui comptent. feet, une part de la nappe où le pied se
	// fond, y règle la teinte ; sans elle, le pied garde la sienne
	const FITS = 6;
	const thinned = (geometry, kept, rise = 1, feet = null) => {

		const flat = geometry.index ? geometry.toNonIndexed() : geometry;
		const { position, color } = flat.attributes, total = position.count / 3;

		if(kept >= total) {
			return geometry;
		}

		const found = new Map();
		let whole = 0;

		seen(position, rise).forEach((face, i) => {

			if(face.seen === 0) {
				return;
			}

			const paint = [color.getX(i * 3), color.getY(i * 3), color.getZ(i * 3)], key = paint.map(part => part.toFixed(3)).join(' ');

			if(found.has(key) === false) {
				found.set(key, { faces: [], shown: 0, paint });
			}

			found.get(key).faces.push({ ...face, i, height: position.getY(i * 3) + position.getY(i * 3 + 1) + position.getY(i * 3 + 2) });
			found.get(key).shown += face.seen;
			whole += face.seen;

		});

		const colors = [];
		let above = 0, given = 0;

		for(const group of [...found.values()].sort((a, b) => b.shown - a.shown)) {

			// L'arrondi se fait sur la somme : couleur par couleur, il donnerait plus de triangles que kept
			above += group.shown;
			group.slices = Math.max((colors.length === 0) ? 1 : 0, Math.round(kept * above / whole) - given);
			given += group.slices;

			if(group.slices === 0) {
				const [first] = colors, part = group.shown / (first.shown + group.shown);
				first.paint = first.paint.map((value, k) => value + (group.paint[k] - value) * part);
				first.shown += group.shown;
			} else {
				colors.push(group);
			}

		}

		const chosen = [];

		for(const group of colors) {

			const widest = new Map(), sum = group.faces.reduce((sum, face) => sum + face.seen, 0);
			let below = 0;

			for(const face of group.faces.sort((a, b) => a.height - b.height)) {
				const slice = Math.floor((below + face.seen / 2) / sum * group.slices);
				below += face.seen;
				if(widest.has(slice) === false || face.alone > widest.get(slice).alone) {
					widest.set(slice, face);
				}
			}

			for(const { i } of widest.values()) {
				chosen.push({ i, group, grown: 1 });
			}

		}

		const thin = new THREE.BufferGeometry();

		for(const [name, { array, itemSize }] of Object.entries(flat.attributes)) {
			const size = itemSize * 3, values = new Float32Array(chosen.length * size);
			chosen.forEach(({ i }, k) => values.set(array.subarray(i * size, (i + 1) * size), k * size));
			thin.setAttribute(name, new THREE.BufferAttribute(values, itemSize));
		}

		chosen.forEach(({ group }, k) => {
			for(let j = 0; j < 3; j++) {
				thin.attributes.color.setXYZ(k * 3 + j, ...group.paint);
			}
		});

		const box = new THREE.Box3().setFromBufferAttribute(position), corner = new THREE.Vector3(), middle = new THREE.Vector3();

		for(let fit = 0; fit < FITS; fit++) {

			chosen.forEach(({ i, grown }, k) => {

				middle.set(0, 0, 0);

				for(let j = 0; j < 3; j++) {
					middle.add(corner.fromBufferAttribute(position, i * 3 + j));
				}

				middle.divideScalar(3);

				for(let j = 0; j < 3; j++) {
					corner.fromBufferAttribute(position, i * 3 + j).sub(middle).multiplyScalar(grown).add(middle).clamp(box.min, box.max);
					thin.attributes.position.setXYZ(k * 3 + j, corner.x, corner.y, corner.z);
				}

			});

			colors.forEach(group => group.now = 0);
			seen(thin.attributes.position, rise).forEach((face, k) => chosen[k].group.now += face.seen);
			chosen.forEach(triangle => triangle.grown *= Math.sqrt(triangle.group.shown / Math.max(1, triangle.group.now)));

		}

		thin.computeBoundingSphere();

		return (feet === null) ? thin : toned(flat, thin, rise, feet);

	};

	return {

		// baked : { index, buffer }, les deux fichiers cuits. list : les entrées du catalogue à fusionner.
		// Rend une Map slug → { geometry, d, h, aligned, triangles, species, bare, leaves, fruits, picked, dressed, reach, carried, spill }.
		// bare, leaves et fruits portent { geometry, d, h, aligned, triangles, species }, ou null quand le module ne les sépare pas.
		// picked est le pied allégé de ce qui se cueille (pickedModule), dressed le pied qui porte ses fruits (fruitModule) :
		// chacun avec ses propres bare, leaves et fruits, ou null quand l'entrée ne le déclare pas.
		// reach est la portée des feuilles, carried celle, le long du rang, des fruits que porte le module, 0 s'il n'en porte pas. spill est
		// ce que les feuilles couvrent au plus au-delà de la planche : un arbre garde sa taille vraie, son houppier passe au-dessus de
		// ses voisines.
		// light prend pour chacun de ces modules sa variante légère quand la cuisson en porte une (LIGHT).
		// flowers : slug → { tones, share }, les tons de la fleur des ligneux qui fleurissent (flowersOf()), aucun par défaut
		models(baked, list, { light = false, flowers = {} } = {}) {

			const out = new Map();

			for(const entry of list) {
				const model = read(baked, entry, entry.module ?? entry.slug, light, flowers);
				const dressed = entry.fruitModule ? read(baked, entry, entry.fruitModule, light, flowers) : null;
				out.set(entry.slug, {
					...model,
					picked: entry.pickedModule ? read(baked, entry, entry.pickedModule, light, flowers) : null,
					dressed,
					carried: dressed?.fruits ? dressed.fruits.reach.along * dressed.d / model.d : 0,
					spill: entry.family === 'tree' ? Infinity : ALLEY
				});
			}

			return out;

		},

		// thinned(geometry, kept, rise, feet) : la même géométrie en kept triangles au plus, pour une vue où un pied ne fait que quelques pixels ;
		// rise, la hauteur du pied en part de son emprise, 1 par défaut ; feet, quelques pieds de la nappe où il se fond, chacun
		// { x, z, turn, wide, tall } en part de l'emprise du premier, aucun par défaut
		thinned,

		// Le feuillage d'un ligneux peint à une floraison (0 à 2), pour une copie que le matériau des feuilles ne dessine pas : la même
		// géométrie, à ses couleurs près
		flowered(geometry, flowering) {

			const { color, flower } = geometry.attributes;

			if(flowering === 0 || flower === undefined) {
				return geometry;
			}

			const painted = new THREE.BufferGeometry().setIndex(geometry.index), paint = new THREE.Color(), colors = color.clone();

			for(let i = 0; i < color.count; i++) {

				const rank = flower.getW(i), faded = flowering - 1 - rank * (1 - YOUNG_LASTS);

				if(faded > YOUNG_LASTS) {
					continue;
				}

				if(flowering > rank && faded <= 0) {
					paint.fromBufferAttribute(flower, i);
				} else {
					paint.fromBufferAttribute(color, i).lerp(YOUNG_LEAF, YOUNG_SHARE);
				}

				colors.setXYZ(i, paint.r, paint.g, paint.b);

			}

			for(const [name, attribute] of Object.entries({ ...geometry.attributes, color: colors })) {
				painted.setAttribute(name, attribute);
			}

			return painted;

		},

		size,
		pitch,
		rows,

		// Les rangs et les plants d'une série sur sa longueur de planche. inset est ce que la série laisse libre à ses bouts.
		// Un arbre tient un rang, à un pas qui suit son emprise.
		// whole : { bed, plants } pour une série qui tient une parcelle sans planche. Ses plants ont la taille qu'ils auraient
		// sur une planche de bed mètres sans voisine, la parcelle n'en porte pas plus que plants (le pas s'élargit pour le tenir) et ses
		// rangs n'ont pas de plafond.
		// spacing écarte les pieds sur le rang, toutes espèces comprises, sans changer ni leur taille ni le nombre de rangs : une
		// scène qui montre plus de planches qu'elle ne peut en dessiner garde chaque planche plantée d'un bout à l'autre, avec moins
		// de pieds. À 1, le pas est celui que l'espèce et la planche donnent
		layout(model, { width, length, scale, density, minPitch = 0, inset = 0, whole = null, spacing = 1 }) {

			const stepOf = d => Math.max(pitch(model, d, density), minPitch, whole === null ? 0 : Math.sqrt(length * width / whole.plants));
			const rowsOf = d => Math.max(1, Math.min(whole === null ? rows(model) : Infinity, Math.floor(width / stepOf(d) + .2)));

			// Une parcelle sans planche n'a ni passe-pied ni série voisine. Sur une planche, deux rangs sont plus près des bords qu'un seul et
			// laissent moins de place au pied : les rangs s'ouvrent d'abord
			let plant = (whole === null) ? size(model, width, scale, room(model, width, length, 1)) : size(model, whole.bed, scale);
			const opened = rowsOf(plant.d);

			if(whole === null && opened > 1) {
				plant = size(model, width, scale, room(model, width, length, opened));
			}

			const step = stepOf(plant.d);

			if(whole === null && model.species.family === 'tree') {
				return { size: plant, pitch: step * spacing, rows: 1, count: Math.max(1, Math.round(length / (plant.d * 1.15 * spacing))), band: ROW_BAND };
			}

			// Un chou adulte couvre sa part de planche : il s'élargit jusqu'à la largeur de son rang, et son pas sur le rang est
			// son emprise, deux pieds voisins se touchant presque. Il passe ainsi le grossissement (scale) que l'appelant donne aux
			// autres espèces, qui laissait un tiers de planche au chou. La planche ouvre un rang de plus dès qu'un rang
			// dépasserait CABBAGE_SPLIT fois le chou, ce qui borne le grossissement ; une espèce qui plafonne ses rangs (rows)
			// est bornée par CABBAGE_GROWTH. La hauteur suit le même facteur, pour garder la silhouette du modèle, sous
			// ceiling(). Il ne perd rien de la taille que size() lui donne, celle qui le fait lire de loin : sur une planche juste
			// assez large pour ouvrir un rang de plus, il mord plutôt sur le rang voisin
			if(whole === null && model.species.family === 'cabbage') {

				const lines = Math.max(1, Math.min(model.species.rows ?? Infinity, Math.ceil(ROW_BAND * width / (CABBAGE_SPLIT * plant.d))));
				const k = Math.max(1, Math.min(room(model, width, length, lines) / plant.d, ROW_BAND * width / lines / plant.d, CABBAGE_GROWTH, ceiling(model) / plant.h));
				const cabbage = { d: plant.d * k, h: plant.h * k };
				const along = Math.max(cabbage.d * (model.species.pitch ?? 1), minPitch) * spacing;

				return { size: cabbage, pitch: along, rows: lines, count: Math.max(1, Math.floor((length - inset) / along)), band: ROW_BAND };

			}

			return {
				size: plant,
				pitch: step * spacing,
				rows: opened,
				count: Math.max(1, Math.floor((length - inset) / (step * spacing))),
				band: ROW_BAND
			};

		},

		// Part du pas dont un pied s'écarte de son rang : le parterre se déclare par espèce, pas par famille
		scatter: model => model.species.parterre ? PITCH_SCATTER : 0,

		// Matériau commun : toon, couleurs de sommet, vent pondéré par l'attribut sway, et une teinte d'instance (rgb + force)
		// qui ramène le plant vers la paille, le gris ou la neige. wind est l'uniform { value } que l'appelant fait avancer.
		// leaves : le matériau du feuillage seul d'un ligneux. instanceLeaf porte sa taille (0 à 1), qui rétrécit chaque touffe vers son
		// point d'attache, et sa floraison (0 à 2, FLOWER_VERTEX), que seul un feuillage qui a des tons de fleur peut prendre.
		// calm : ce qu'un plant sous abri garde de son balancement, pour une scène qui le distingue des autres. Ce plant ajoute 2 à la force
		// de sa teinte, un attribut de plus coutant à chaque sommet, et windShare en tire sa part de vent : 1 à l'air, 0 sous abri
		material({ gradientMap, wind, sway = .22, leaves = false, calm = null }) {

			const material = new THREE.MeshToonMaterial({ gradientMap, side: THREE.DoubleSide, vertexColors: true });
			const sheltered = (calm !== null);

			material.onBeforeCompile = shader => {
				shader.uniforms.windTime = wind;
				shader.vertexShader = 'uniform float windTime;\nattribute float sway;\nattribute vec4 instanceTint;\n' + (leaves ? 'attribute vec3 anchor;\nattribute vec4 flower;\nattribute vec2 instanceLeaf;\n' : '') + shader.vertexShader
					.replace('#include <color_vertex>', `#include <color_vertex>
					${leaves ? FLOWER_VERTEX : ''}
					${sheltered ? 'float windShare = (instanceTint.a < 2.0) ? 1.0 : 0.0;\n' : ''}vColor.rgb = mix(vColor.rgb, instanceTint.rgb, instanceTint.a${sheltered ? ' - 2.0 * (1.0 - windShare)' : ''});`)
					.replace('#include <begin_vertex>', `#include <begin_vertex>
					${leaves ? LEAF_VERTEX : ''}
					vec3 windRoot = instanceMatrix[3].xyz;
					float windPhase = windTime * 1.6 + windRoot.x * .31 + windRoot.z * .23;
					float windLift = max(position.y, 0.0) * sway${sheltered ? ` * max(windShare, ${calm.toFixed(3)})` : ''};
					transformed.x += sin(windPhase) * ${sway.toFixed(3)} * windLift;
					transformed.z += cos(windPhase * .8) * ${(sway * .6).toFixed(3)} * windLift;`);
			};

			// three partage un programme entre deux matériaux de même clé : sans elle, deux balancements liraient le même nuanceur
			material.customProgramCacheKey = () => 'crop' + sway + (leaves ? 'leaves' : '') + (sheltered ? 'calm' + calm : '');

			return material;

		},

		// Compose des passages successifs vers des couleurs cibles en une seule teinte (des mix itérés font un seul mix).
		// target est un Vector4 que la fonction remplit, steps une liste de [couleur, force]
		tint(target, steps) {

			let a = 0;
			const x = new THREE.Color(0, 0, 0);

			for(const [color, amount] of steps) {
				const next = 1 - (1 - a) * (1 - amount);
				if(next === 0) {
					continue;
				}
				x.multiplyScalar(a * (1 - amount)).add(color.clone().multiplyScalar(amount)).multiplyScalar(1 / next);
				a = next;
			}

			return target.set(x.r, x.g, x.b, a);

		},

		// Pool d'instances d'une espèce : un InstancedMesh qui grandit au besoin, posé sur parent
		pool(parent, material, model, needed, pool = null) {

			if(pool !== null && needed <= pool.capacity) {
				return pool;
			}

			// La géométrie de l'ancien pool se libère sans les attributs du modèle, que le nouveau reprend : three libère avec une
			// géométrie son index et tous ses attributs, et les rechargerait aussitôt sur la carte graphique
			if(pool !== null) {
				parent.remove(pool.mesh);
				pool.mesh.dispose();
				const old = pool.mesh.geometry;
				old.setIndex(null);
				for(const name of Object.keys(model.geometry.attributes)) {
					old.deleteAttribute(name);
				}
				old.dispose();
			}

			const capacity = Math.max(32, Math.ceil(needed * 1.3));

			// Le modèle est partagé entre les pools successifs d'une espèce : chaque pool a sa géométrie, pour ses attributs
			// d'instance, mais elle reprend les attributs du modèle au lieu de les copier. Copiés, un pool qui grandit pendant
			// la lecture de l'année recharge tout le modèle sur la carte graphique et laisse l'ancienne copie au ramasse-miettes
			const shared = new THREE.BufferGeometry();
			shared.setIndex(model.geometry.index);
			for(const [name, attribute] of Object.entries(model.geometry.attributes)) {
				shared.setAttribute(name, attribute);
			}
			shared.boundingSphere = model.geometry.boundingSphere;
			shared.boundingBox = model.geometry.boundingBox;

			const mesh = new THREE.InstancedMesh(shared, material, capacity);
			const tints = new THREE.InstancedBufferAttribute(new Float32Array(capacity * 4), 4);
			shared.setAttribute('instanceTint', tints);

			// Un feuillage seul porte en plus sa taille et sa floraison par instance, et son ombre suit sa taille : sans ce matériau de
			// profondeur, un arbre aux feuilles naissantes porterait l'ombre d'une couronne pleine
			const leaf = model.geometry.attributes.anchor ? new THREE.InstancedBufferAttribute(new Float32Array(capacity * 2).map((_, i) => 1 - i % 2), 2) : null;
			if(leaf !== null) {
				shared.setAttribute('instanceLeaf', leaf);
				mesh.customDepthMaterial = leafDepth();
			}

			mesh.castShadow = mesh.receiveShadow = true;
			// Les instances débordent la sphère du modèle, qui ne borne qu'un plant à l'origine
			mesh.frustumCulled = false;
			parent.add(mesh);

			return { mesh, tints, leaf, capacity };

		},

		// La butte d'une espèce buttée, { width, height, color }, ou null. Le plant porte sa propre butte, mais son pas laisse
		// un creux entre deux pieds : le rang continu se pose par placeRidges()
		ridge: slug => RIDGES[slug] ?? null,

		// Prisme de section triangulaire, longueur et largeur 1 centrées, arête haute à y = 1 : 6 triangles, normales plates
		ridgeGeometry() {

			const prism = new THREE.BufferGeometry();
			const quad = (a, b, c, d) => [...a, ...b, ...c, ...a, ...c, ...d];
			const A = [-.5, 0, .5], B = [.5, 0, .5], C = [.5, 1, 0], D = [-.5, 1, 0], E = [.5, 0, -.5], F = [-.5, 0, -.5];

			prism.setAttribute('position', new THREE.Float32BufferAttribute([...quad(A, B, C, D), ...quad(E, F, D, C), ...B, ...E, ...C, ...F, ...A, ...D], 3));
			prism.computeVertexNormals();
			prism.setAttribute('color', new THREE.Float32BufferAttribute(new Array(prism.attributes.position.count * 3).fill(1), 3));

			return prism;

		},

		// rows : [{ x, y, z, rot, length, width, height, color }] dans le repère de parent, rot autour de y comme les plants
		placeRidges(parent, material, ridgeGeometry, rows, pool = null) {

			if(pool === null || pool.capacity < rows.length) {
				if(pool !== null) {
					parent.remove(pool.mesh);
					pool.mesh.dispose();
				}
				const capacity = Math.max(32, Math.ceil(rows.length * 1.3));
				const mesh = new THREE.InstancedMesh(ridgeGeometry, material, capacity);
				// La couleur d'instance n'existe qu'après une première écriture
				mesh.setColorAt(0, new THREE.Color('#ffffff'));
				mesh.receiveShadow = mesh.castShadow = true;
				mesh.frustumCulled = false;
				parent.add(mesh);
				pool = { mesh, capacity };
			}

			const matrix = new THREE.Matrix4(), position = new THREE.Vector3(), turn = new THREE.Quaternion(), scale = new THREE.Vector3();
			const up = new THREE.Vector3(0, 1, 0), color = new THREE.Color();

			rows.forEach((row, i) => {
				matrix.compose(position.set(row.x, row.y, row.z), turn.setFromAxisAngle(up, row.rot), scale.set(row.length, row.height, row.width));
				pool.mesh.setMatrixAt(i, matrix);
				pool.mesh.setColorAt(i, color.set(row.color));
			});

			pool.mesh.count = rows.length;
			pool.mesh.visible = rows.length > 0;
			pool.mesh.instanceMatrix.needsUpdate = true;
			pool.mesh.instanceColor.needsUpdate = true;

			return pool;

		}

	};

}

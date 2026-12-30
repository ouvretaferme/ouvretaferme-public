// Les fruits d'une culture, de leur nouaison à la récolte : une forme et une couleur mûre par espèce, un pool d'instances par forme.
// Module ES sans import : three, les pièces de géométrie (geometry.js) et la règle des ligneux (species.js) sont passés
// en argument. Rien ici ne crée de scène, ne lit l'heure ni ne touche au document : les fruits se posent sur un parent
// fourni, dans son repère, et le hasard est une fonction de l'appelant, random(graine) rendant un tirage de 0 à 1.
// Les tampons de pose, les tirages gardés et la texture du melon vivent dans l'instance que rend la fabrique : deux scènes
// d'une même page ne partagent ni une pose en cours ni un générateur en pause.

export function sceneCreateFruit(THREE, geometry, woody) {

	// Une forme = une géométrie à couleurs de sommet, de taille 1 m, centrée, axe long vertical. La couleur d'instance la
	// multiplie : les formes blanches prennent la couleur de l'espèce, celles qui portent deux couleurs (pastèque rayée,
	// aubergine et son calice) sont dessinées une fois pour toutes.
	// smooth : normales arrondies, pour les fruits ronds.
	// vertex : la couleur se lit à chaque sommet et s'interpole sur la face. Un motif peint face par face suit les diagonales
	// des quadrilatères et crante en dents de scie ; peint aux sommets, son bord devient un dégradé. paint(sommet, face,
	// centre de la face) rend la même couleur pour deux sommets confondus, sans quoi la couture se verrait
	const painted = (shape, paint, smooth = false, vertex = false) => {
		const flat = smooth ? geometry.smooth(geometry.flat(shape)) : geometry.facets(geometry.flat(shape));
		const position = flat.attributes.position, colors = [];
		const a = new THREE.Vector3(), b = new THREE.Vector3(), c = new THREE.Vector3(), center = new THREE.Vector3(), color = new THREE.Color();
		for(let i = 0; i < position.count; i += 3) {
			a.fromBufferAttribute(position, i);
			b.fromBufferAttribute(position, i + 1);
			c.fromBufferAttribute(position, i + 2);
			center.copy(a).add(b).add(c).divideScalar(3);
			for(const point of [a, b, c]) {
				color.set(paint(vertex ? point : center, i / 3, center));
				colors.push(color.r, color.g, color.b);
			}
		}
		flat.setAttribute('color', new THREE.Float32BufferAttribute(colors, 3));
		return flat;
	};
	const white = () => '#ffffff';

	// Un profil qui touche l'axe replie en segments la moitié des triangles de sa première et de sa dernière tranche : sans
	// surface, ils ne dessinent rien et se compteraient quand même, sur chaque fruit de la scène. Le tour les laisse de côté
	const lathe = (profile, sides, ...arc) => {
		const position = new THREE.LatheGeometry(profile.map(([r, y]) => new THREE.Vector2(r, y)), sides, ...arc).toNonIndexed().attributes.position;
		const kept = [], a = new THREE.Vector3(), b = new THREE.Vector3(), c = new THREE.Vector3();
		for(let i = 0; i < position.count; i += 3) {
			a.fromBufferAttribute(position, i);
			b.fromBufferAttribute(position, i + 1);
			c.fromBufferAttribute(position, i + 2);
			if(c.clone().sub(b).cross(a.clone().sub(b)).lengthSq() > 1e-16) {
				kept.push(...a.toArray(), ...b.toArray(), ...c.toArray());
			}
		}
		const turned = new THREE.BufferGeometry();
		turned.setAttribute('position', new THREE.Float32BufferAttribute(kept, 3));
		return turned;
	};

	// Profil de boule de rayon 0,5, d'un pôle à l'autre, en `rings` tranches
	const globe = rings => Array.from({ length: rings + 1 }, (_, i) => [.5 * Math.sin(Math.PI * i / rings), -.5 * Math.cos(Math.PI * i / rings)]);

	// Réseau du melon : des mailles claires sur un fond vert-beige, cellules de 8 × 8 points en quinconce, décalés au hasard. Un
	// pixel est sur le réseau quand il est presque aussi proche de deux points, ou du bord : chaque face de melonSphere porte
	// la texture entière, et le demi-trait de bord de deux faces voisines fait un trait plein sur l'arête, qui cache le
	// raccord des mailles.
	// La texture se calcule dans un tableau d'octets, sans canvas : le module ne dépend alors d'aucun document. Le melon et le galia ont le même
	// réseau sur deux fonds, `ground`, dont les octets passent tels quels à la texture, qui les lit en sRGB
	const NET_SIZE = 128;
	let melonShares = null;
	// La part du réseau, de 0 à 1, à chaque pixel : deux textures la lisent, elle se calcule une fois
	const netShares = () => {
		if(melonShares !== null) {
			return melonShares;
		}
		const SIZE = NET_SIZE, COLUMNS = 8, ROWS = 8, LINE = 3.6;
		const draw = i => {
			const x = Math.sin(i * 12.9898 + 7.3) * 43758.5453;
			return x - Math.floor(x);
		};
		const seeds = Array.from({ length: COLUMNS * ROWS }, (_, i) => {
			const column = i % COLUMNS, row = Math.floor(i / COLUMNS);
			return [(column + .5 + (row % 2 ? .25 : -.25) + (draw(i) - .5) * .6) * SIZE / COLUMNS, (row + .5 + (draw(i + 100) - .5) * .6) * SIZE / ROWS];
		});
		melonShares = new Float64Array(SIZE * SIZE);
		for(let y = 0; y < SIZE; y++) {
			for(let x = 0; x < SIZE; x++) {
				let first = Infinity, second = Infinity;
				for(const [sx, sy] of seeds) {
					const distance = Math.hypot(x + .5 - sx, y + .5 - sy);
					if(distance < first) {
						second = first;
						first = distance;
					} else if(distance < second) {
						second = distance;
					}
				}
				const border = 2 * Math.min(x + .5, SIZE - x - .5, y + .5, SIZE - y - .5);
				melonShares[y * SIZE + x] = 1 - THREE.MathUtils.smoothstep(Math.min(second - first, border), LINE * .4, LINE);
			}
		}
		return melonShares;
	};
	const melonTextures = new Map();
	const melonNet = ground => {
		if(melonTextures.has(ground)) {
			return melonTextures.get(ground);
		}
		const SIZE = NET_SIZE, shares = netShares();
		// Un tableau borné arrondit au plus proche, là où un Uint8Array tronque : les octets sont ceux qu'un canvas recevrait
		const pixels = new Uint8ClampedArray(SIZE * SIZE * 4);
		const skin = new THREE.Color().setStyle(ground, THREE.LinearSRGBColorSpace), net = new THREE.Color('#ffffff'), color = new THREE.Color();
		for(let y = 0; y < SIZE; y++) {
			for(let x = 0; x < SIZE; x++) {
				color.copy(skin).lerp(net, shares[y * SIZE + x]);
				// Une texture de données se lit de bas en haut, une image de haut en bas : la ligne y s'écrit à l'envers pour
				// que le réseau tombe sur les faces comme une image le ferait
				const at = ((SIZE - 1 - y) * SIZE + x) * 4;
				pixels[at] = color.r * 255;
				pixels[at + 1] = color.g * 255;
				pixels[at + 2] = color.b * 255;
				pixels[at + 3] = 255;
			}
		}
		const melonTexture = new THREE.DataTexture(new Uint8Array(pixels.buffer), SIZE, SIZE, THREE.RGBAFormat);
		melonTexture.colorSpace = THREE.SRGBColorSpace;
		// Une texture de données nait sans filtrage ni niveaux réduits : vu de loin, le réseau scintillerait
		melonTexture.magFilter = THREE.LinearFilter;
		melonTexture.minFilter = THREE.LinearMipmapLinearFilter;
		melonTexture.generateMipmaps = true;
		melonTexture.needsUpdate = true;
		melonTextures.set(ground, melonTexture);
		return melonTexture;
	};

	// Boule de rayon 0,5 faite d'un cube dont chaque face est un quadrillage de n × n, gonflé en sphère (12 n² triangles),
	// chaque face portant la texture entière. Un tour avec ses deux pôles resserre toutes les mailles en étoile au pôle, que le
	// melon couché montre de face ; une texture projetée triangle par triangle crante aux raccords. Ici chaque raccord suit une
	// arête du cube, sous un trait du réseau. La tangente répartit les sommets à angles égaux plutôt qu'à pas égaux sur la face plate
	const melonSphere = (n, ground) => {
		const axes = [[0, 1, 2], [0, 2, 1], [1, 2, 0]];
		// La texture tourne d'un quart de tour d'une face à l'autre, pour que les six faces ne se lisent pas comme un même carreau
		const turned = (u, v, quarter) => [[u, v], [v, 1 - u], [1 - u, 1 - v], [1 - v, u]][quarter % 4];
		const positions = [], uvs = [], vertex = new THREE.Vector3(), normal = new THREE.Vector3(), edge1 = new THREE.Vector3(), edge2 = new THREE.Vector3();
		const corner = (axis, sign, i, j) => {
			const [u, v, w] = axes[axis], point = [0, 0, 0];
			point[u] = Math.tan((i / n * 2 - 1) * Math.PI / 4);
			point[v] = Math.tan((j / n * 2 - 1) * Math.PI / 4);
			point[w] = sign;
			return vertex.fromArray(point).normalize().multiplyScalar(.5).toArray();
		};
		axes.forEach((_, axis) => [1, -1].forEach(sign => {
			for(let i = 0; i < n; i++) {
				for(let j = 0; j < n; j++) {
					const quad = [[i, j], [i + 1, j], [i + 1, j + 1], [i, j + 1]];
					const points = quad.map(([a, b]) => corner(axis, sign, a, b));
					const coordinates = quad.map(([a, b]) => turned(a / n, b / n, axis * 2 + (sign > 0 ? 0 : 1)));
					// Triangles tournés vers l'extérieur : l'ordre du quadrillage s'inverse d'une face à son opposée
					edge1.fromArray(points[1]).sub(vertex.fromArray(points[0]));
					edge2.fromArray(points[2]).sub(vertex.fromArray(points[0]));
					const outward = normal.crossVectors(edge1, edge2).dot(vertex.fromArray(points[0])) > 0;
					const order = outward ? [0, 1, 2, 0, 2, 3] : [0, 2, 1, 0, 3, 2];
					for(const index of order) {
						positions.push(...points[index]);
						uvs.push(...coordinates[index]);
					}
				}
			}
		}));
		const cube = new THREE.BufferGeometry();
		cube.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
		const sphere = painted(cube, white, true);
		sphere.setAttribute('uv', new THREE.Float32BufferAttribute(uvs, 2));
		sphere.userData.map = melonNet(ground);
		return sphere;
	};

	// Le fond du melon brodé et celui du galia, que la couleur d'instance multiplie : assez clairs pour garder le vert-beige de l'un et le
	// jaune de l'autre, et peu éloignés du réseau, qui se lirait sinon comme une carapace
	const MELON = '#c3d0b6', GALIA = '#e0d4a6';

	// Le tour g creusé de count côtes autour de son axe : le rayon va de 1 − 2 depth, au creux, à 1, au sommet d'une côte
	const ribbed = (g, count, depth) => {
		const position = g.attributes.position;
		for(let i = 0; i < position.count; i++) {
			const x = position.getX(i), z = position.getZ(i);
			const k = 1 - depth + depth * Math.cos(count * Math.atan2(z, x));
			position.setXYZ(i, x * k, position.getY(i), z * k);
		}
		return g;
	};

	// Profil du poivron, fond creusé, que ribbed() ouvre en quatre lobes
	const PEPPER = [[0, -.36], [.42, -.5], [.5, .15], [.34, .5], [0, .5]];

	// Profil de la coque d'arachide, deux renflements et un étranglement, dans l'ellipsoïde dont keepOnBed() mesure l'étendue
	const PEANUT = [[0, -.5], [.26, -.42], [.45, -.2], [.27, .05], [.38, .32], [0, .5]];

	// La peinture de la pastèque : des bandes sombres sur fond clair, chacune de largeur et de place tirées d'une graine fixe,
	// aux bords ondulés d'un pôle à l'autre, car des pans réguliers faisaient un ballon de plage. Peintes par sommet, leurs bords
	// se fondent au lieu de suivre les pans du tour
	const watermelon = () => {
		const draw = i => { const x = Math.sin(i * 12.9898 + 4.1) * 43758.5453; return x - Math.floor(x); };
		const STRIPES = 9;
		const stripes = Array.from({ length: STRIPES }, (_, i) => ({
			center: (i + (draw(i) - .5) * .5) / STRIPES,
			half: (.22 + draw(i + 20) * .2) / STRIPES,
			wave: .25 / STRIPES, phase: draw(i + 40) * 6.28, folds: 2 + Math.floor(draw(i + 60) * 2),
		}));
		const light = new THREE.Color('#8fbf6a'), dark = new THREE.Color('#2f6b2f'), color = new THREE.Color();
		const paint = p => {
			const turn = (Math.atan2(p.x, p.z) / (Math.PI * 2) + 1) % 1, along = p.y + .5;
			const inside = stripes.some(({ center, half, wave, phase, folds }) => {
				const offset = Math.abs(((turn - center - wave * Math.sin(along * Math.PI * folds + phase)) % 1 + 1.5) % 1 - .5);
				return offset < half * (.75 + .25 * Math.sin(along * Math.PI));
			});
			return color.copy(inside ? dark : light);
		};
		return paint;
	};

	// Un pédoncule de `sides` pans, penché de lean fois sa hauteur sans que son pied bouge
	const leaning = (stalk, sides, lean) => lathe(stalk, sides).applyMatrix4(new THREE.Matrix4().makeShear(0, 0, lean, 0, 0, 0)).translate(-lean * stalk[0][1], 0, 0);

	// Courge : seize pans creusés en huit côtes, et un pédoncule sec planté dans le creux du dessus, penché et évasé au pied. Le
	// creux d'une côte passe sous la corde entre deux crêtes : sur six côtes et douze pans il la frôlait, et le fruit était un
	// hexagone. Il se peint aussi plus sombre que la crête, parce que la rampe fondue des cultures efface un relief aussi doux. Le
	// pédoncule est dans la forme : pièce à part, il resterait en place quand le bord de la planche ramène le fruit
	const squash = (profile, stalk, sides) => {
		const RIBS = 8, skin = '#fa9026', groove = '#c25f14', straw = '#ccb982';
		const flesh = ribbed(lathe(profile, RIBS * 2), RIBS, .06), count = geometry.triangles(flesh);
		return painted(geometry.merge([flesh, leaning(stalk, sides, .5)]), (vertex, face) => {
			if(face >= count) {
				return straw;
			}
			const hollow = Math.hypot(vertex.x, vertex.z) < .01 || Math.cos(RIBS * Math.atan2(vertex.z, vertex.x)) < 0;
			return hollow ? groove : skin;
		}, true, true);
	};

	// Butternut et potimarron : une chair sans côtes et un pédoncule de liège, pris dans la forme comme celui de la courge. Leur profil
	// tient dans une boule de rayon 0,5 : keepOnBed() borne un fruit par ses trois demi-axes, et ces deux-là se penchent, là où un coin
	// du profil resté hors de la boule sort de la planche
	const corked = (flesh, stalk, cork, skin) => {
		const count = geometry.triangles(flesh);
		return painted(geometry.merge([flesh, stalk]), (vertex, face) => (face < count) ? skin(vertex) : cork, true, true);
	};

	// Plus claire que la vraie, dont le beige est celui de la terre par défaut : elle ne s'y verrait que par son ombre
	const butternut = (profile, stalk, sides) => corked(lathe(profile, sides), leaning(stalk, 3, .2), '#7c6a3c', ({ y }) => (y < -.4) ? '#e0b773' : '#f5dba6');

	// Un pan sur deux porte un filet plus clair, du col au fond : sans lui et sans côtes, le fruit rouge se lit comme une tomate
	const potimarron = (profile, stalk, sides) => corked(lathe(profile, sides), leaning(stalk, 3, .3), '#cdb983', ({ x, y, z }) => {
		return (y > .25 || Math.cos(sides / 2 * Math.atan2(x, z)) > 0) ? '#df5226' : '#d63c1c';
	});

	// Une boule allongée et lisse, sans côte ni réseau, et son pédoncule sec. La couleur d'instance teinte les deux : le pédoncule est
	// peint un peu plus sombre que la peau, et dépasse assez pour se lire comme une tige et non comme un trou
	const oval = (profile, stalk, sides) => corked(lathe(profile, sides), leaning(stalk, 3, .3), '#b8ad92', white);

	// Le melon vert, peint dans sa forme pour la tache pâle du côté où il est couché, étroite pour que le fruit reste vert
	const grounded = (profile, stalk, sides) => corked(lathe(profile, sides), leaning(stalk, 3, .3), '#7d7a4c', ({ x, y, z }) => {
		return (Math.abs(y) < .3 && z > .75 * Math.hypot(x, z)) ? '#c9c283' : '#2c6040';
	});

	// Melon charentais : une boule de huit tranches de `sides` pans, dont le premier, étroit, est le sillon sombre. Chaque face a une seule
	// couleur : en dégradé, un trait si fin sortait de ses teintes de loin et le fruit grésillait
	const furrowed = (profile, sides) => {
		const SLICES = 8, FURROW = .2, slice = Math.PI * 2 / SLICES;
		const edges = [-FURROW / 2, FURROW / 2, .5];
		const flesh = lathe(profile, SLICES * sides), position = flesh.attributes.position;
		for(let i = 0; i < position.count; i++) {
			const x = position.getX(i), z = position.getZ(i), r = Math.hypot(x, z);
			const edge = Math.round((Math.atan2(x, z) / slice + SLICES) * sides), angle = (Math.floor(edge / sides) + edges[edge % sides]) * slice;
			position.setXYZ(i, Math.sin(angle) * r, position.getY(i), Math.cos(angle) * r);
		}
		return painted(flesh, ({ x, z }) => {
			const turn = Math.atan2(x, z) / slice;
			return (Math.abs(turn - Math.round(turn)) < FURROW / 2) ? '#5f7d49' : '#b6c19c';
		}, true);
	};

	const OVAL = [[0, -.415], [.28, -.37], [.42, -.22], [.45, -.02], [.42, .18], [.28, .34], [0, .4]], OVAL_STALK = [[.055, .37], [.035, .49], [0, .49]];
	const OVAL_LIGHT = [[0, -.415], [.45, -.22], [.45, .21], [0, .4]], OVAL_LIGHT_STALK = [[.06, .36], [0, .49]];

	const SHAPES = {
		// Les fruits ronds sont des tours à normales lisses : un icosaèdre gardait ses facettes en gros plan
		// Tomate : 8 pans et 5 tranches, 64 triangles
		boule: () => painted(lathe(globe(5), 8), white, true),
		// Tomate coeur-de-boeuf, 80 triangles : cinq grosses côtes aux creux plus sombres, l'épaule large, le bas en pointe. Le
		// quart de tour met un pan sur deux à la crête d'une côte, l'autre au creux, comme la chayotte : sans lui, tous tombent entre les deux
		coeur: () => painted(ribbed(lathe([[0, -.5], [.24, -.3], [.44, 0], [.5, .24], [.32, .46], [0, .32]], 10).rotateY(Math.PI / 2), 5, .1), ({ x, z }) => (Math.hypot(x, z) < .01 || Math.cos(5 * Math.atan2(z, x)) < 0) ? '#b9a0a0' : '#ffffff', true, true),
		// Courge, 111 triangles : posée sur un ventre presque plat, les épaules rentrées, le dessus creusé
		courge: () => squash([[0, -.5], [.4, -.38], [.5, -.02], [.29, .37], [0, .18]], [[.16, .16], [.055, .5], [0, .5]], 5),
		// Butternut, 105 triangles : un ventre rond au bout de la fleur, une taille, puis un cou droit et long
		butternut: () => butternut([[0, -.5], [.27, -.42], [.44, -.23], [.38, -.08], [.28, .06], [.28, .3], [.18, .42], [0, .42]], [[.09, .38], [.07, .49], [0, .49]], 8),
		// Potimarron, 105 triangles : une toupie, le ventre bas, dont l'épaule monte en col jusqu'au pédoncule
		potimarron: () => potimarron([[0, -.5], [.3, -.4], [.455, -.2], [.45, 0], [.34, .15], [.19, .25], [.11, .34], [0, .35]], [[.1, .31], [.07, .48], [0, .48]], 8),
		// Peau blanche que la couleur d'instance teinte, et réseau porté par une texture (melonNet) : peint par sommet, un trait ne
		// peut pas être plus fin que l'écart entre deux sommets, et le tour de la pastèque (336 triangles) le brisait en taches.
		// 192 triangles : le réseau est dans la texture, la maille ne porte que le galbe
		melon: () => melonSphere(4, MELON),
		galia: () => melonSphere(4, GALIA),
		// Courge spaghetti, 153 triangles : un corps droit aux deux bouts ronds, et un pédoncule épais
		oblongue: () => oval([[0, -.5], [.24, -.435], [.4, -.29], [.48, -.1], [.48, .08], [.41, .25], [.26, .35], [0, .38]], [[.17, .33], [.08, .49], [0, .49]], 12),
		// Melon jaune et melon vert, 129 triangles
		ovale: () => oval(OVAL, OVAL_STALK, 12),
		tache: () => grounded(OVAL, OVAL_STALK, 12),
		// Melon charentais, 192 triangles, le poids du melon brodé
		charentais: () => furrowed([[0, -.5], [.35, -.355], [.5, 0], [.42, .27], [.22, .445], [0, .5]], 3),
		pasteque: () => painted(lathe(globe(8), 24), watermelon(), true, true),
		// Poivron à quatre lobes : seize côtés de rayon alterné 0,5 et 0,4, le fond creusé
		cloche: () => painted(ribbed(lathe(PEPPER, 16), 4, .1), white, true),
		// Peinte dans la forme et non par la couleur d'instance, qui ne fait que foncer : le reflet clair doit dépasser le violet
		aubergine: () => painted(geometry.merge([
			lathe([[0, -.5], [.32, -.38], [.46, -.05], [.36, .3], [.18, .42], [0, .44]], 6),
			geometry.cone(.24, .16, 5).translate(0, .46, 0),
		]), (p, face, center) => {
			// Le calice se décide à la face, pour que sa base ne prenne pas le violet du fruit ; le reflet aux sommets, en dégradé
			if(center.y > .4) return '#4f7a2e';
			return p.x > .2 && p.z > -.15 && p.y > -.3 && p.y < .25 ? '#b07ce0' : '#6a2a9a';
		}, false, true),
		cylindre: () => painted(lathe([[0, -.5], [.4, -.44], [.5, -.3], [.5, .3], [.4, .44], [0, .5]], 5), white),
		gousse: () => painted(geometry.ico(.5, 0), white),
		// Gousse fine, pointue aux deux bouts : 8 triangles, pour pendre par bouquets sans peser plus que les gousses rondes qu'elle remplace
		cosse: () => painted(new THREE.OctahedronGeometry(.5, 0), white),
		// Tubercule pointu aux deux bouts (topinambour), calice d'hibiscus et lanterne de physalis
		fuseau: () => painted(lathe([[0, -.5], [.22, -.36], [.42, -.12], [.5, .06], [.4, .28], [.2, .44], [0, .5]], 5), white),
		// Patate douce : renflée au milieu, effilée aux deux bouts, un peu arquée. Le bout est plus sombre que le ventre
		patate: () => {
			const shape = lathe([[0, -.5], [.4, -.2], [.5, .02], [.36, .24], [0, .5]], 5), position = shape.attributes.position;
			for(let i = 0; i < position.count; i++) {
				position.setX(i, position.getX(i) + .22 * (4 * position.getY(i) ** 2 - .4));
			}
			return painted(shape, p => Math.abs(p.y) > .38 ? '#dcc0b6' : '#ffffff', true, true);
		},
		// Chayotte, 69 triangles : une poire vert pâle à cinq côtes, chaque creux plus sombre, sans quoi elle se lit comme une poire, au
		// bout d'un pédoncule vert
		chayotte: () => {
			const flesh = geometry.flat(ribbed(lathe([[0, -.5], [.44, -.47], [.5, -.24], [.25, .12], [0, .22]], 10).rotateY(Math.PI / 2), 5, .1)), count = geometry.triangles(flesh);
			const stalk = geometry.flat(lathe([[.1, .16], [.05, .5], [0, .5]], 3));
			return painted(geometry.merge([flesh, stalk]), ({ x, y, z }, face) => (face >= count) ? '#5f8f3a' : (y < -.48 || Math.cos(5 * Math.atan2(z, x)) < 0) ? '#84a648' : '#e6f2b8', true, true);
		},
		// Arachide : la coque étranglée au milieu, 40 triangles, une nervure sombre sur deux, puis une demi-coque ouverte sur ses deux graines
		// rousses, 32 triangles. Couchée, elle tourne son côté ouvert vers le ciel
		arachide: () => painted(lathe(PEANUT, 5), ({ x, y, z }) => (Math.sin(3 * Math.atan2(z, x) + 9 * y) > .2) ? '#c69a5c' : '#f0d6a4', true, true),
		coque: () => {
			const edge = [...PEANUT, ...PEANUT.slice(1, -1).reverse().map(([x, y]) => [-x, y])];
			const open = new THREE.ShapeGeometry(new THREE.Shape(edge.map(([x, y]) => new THREE.Vector2(x, y)))).rotateY(Math.PI);
			const back = lathe(PEANUT, 2, -Math.PI / 2, Math.PI);
			const seed = y => new THREE.ConeGeometry(.23, .3, 4, 1, true).scale(1, 1, 1.05).rotateX(-Math.PI / 2).translate(0, y, -.13);
			const pieces = [back, open, seed(-.2), seed(.25)].map(piece => geometry.flat(piece)), shell = geometry.triangles(pieces[0]), inside = shell + geometry.triangles(pieces[1]);
			return painted(geometry.merge(pieces), (vertex, face) => (face < shell) ? '#d9b275' : (face < inside) ? '#fbeecb' : '#b4553a');
		},
		// Noisette, 30 triangles, la pointe en bas et son pied plus clair. Sa collerette est une forme à part, de 10 triangles : chacune passe du vert à sa
		// couleur mûre par sa couleur d'instance. Peinte en brun dans une même forme, la noisette resterait brune tout l'été
		noisette: () => painted(lathe([[0, -.48], [.3, -.35], [.5, -.04], [.42, .33], [0, .5]], 5), ({ y }) => (y > .3) ? '#ffffff' : '#d0d0d0', false, true),
		// Cinq languettes déchirées qui s'évasent, de deux faces chacune, l'une pour le dehors, l'autre pour le dedans
		collerette: () => {
			const lobes = Array.from({ length: 5 }, (_, i) => {
				const [a, b, c] = [[0, .1, .5], [-.5, .5, -.3], [.5, .42, (i % 2) ? -.05 : -.4]].map(([turn, r, y]) => [Math.cos(i * Math.PI * .4 + turn) * r, y, Math.sin(i * Math.PI * .4 + turn) * r]);
				return [...a, ...b, ...c, ...c, ...b, ...a];
			}).flat();
			return painted(new THREE.BufferGeometry().setAttribute('position', new THREE.Float32BufferAttribute(lobes, 3)), ({ y }) => (y < .2) ? '#ffffff' : '#c4c4c4', false, true);
		},
		poire: () => painted(lathe([[0, -.5], [.34, -.42], [.5, -.18], [.42, .08], [.2, .3], [.13, .46], [0, .5]], 5), white),
		// Grenade, 40 triangles : une boule que ferme, en bas, la couronne évasée de son calice
		grenade: () => painted(lathe([[0, -.42], [.24, -.5], [.13, -.32], [.48, -.04], [.4, .34], [0, .5]], 5), white),
		// Pédoncule à trois pans, douze triangles
		pedoncule: () => painted(lathe([[0, -.5], [.5, -.5], [.5, .5], [0, .5]], 3), white),
		cone: () => painted(geometry.cone(.5, 1, 5).rotateX(Math.PI), white),
		// Fraise, 33 triangles : la pointe en bas sous une épaule ronde, une collerette tournée d'un demi-pan, que les cinq arêtes de
		// l'épaule percent pour en laisser cinq sépales, et un pédoncule à trois pans. Couchée, elle montre le dessous de la collerette
		// et le dedans de l'épaule : les deux sont fermés. L'épaule l'est loin sous la collerette, sans quoi son rouge couvrirait les sépales
		fraise: () => painted(geometry.merge([
			lathe([[0, -.5], [.5, .04], [.36, .38], [0, -.3]], 5),
			lathe([[0, .3], [.5, .3], [0, .5]], 5).rotateY(Math.PI / 5),
			lathe([[.06, .42], [0, 1.4]], 3),
		]), (vertex, face) => face < 20 ? '#e3242b' : '#6f9a3c'),
	};

	// La variante légère des formes qui pèsent le plus, pour un champ qui ne tient pas son budget au plein : la même boite, la
	// même peinture, la moitié des triangles au plus. Elle garde l'équateur et ce qui porte une côte, un lobe ou une bande, et
	// ne retire que des tranches et des pans, ou redessine le profil en moins de points dans la même boite : boule (tomate) 32
	// (les points 0, 2, 3 et 5 du profil plein), courge 51 (ses huit côtes, sans le creux du dessus ni le dessous, que la terre
	// cache, et un pédoncule en pointe), butternut 51 (sa taille et son cou), potimarron 51 (son ventre et son épaule), melon 48,
	// comme le galia, oblongue, ovale et tache 35 (deux anneaux : trois garnissent une brouette sans qu'elle dépasse celle du modèle,
	// FILL_MOST), charentais 96 (ses huit sillons), pastèque 144 (ses vingt-quatre pans et ses neuf bandes), cloche (poivron) 48 (huit
	// pans, ses quatre lobes), cylindre et fuseau 20 (cinq pans, un profil de trois tranches)
	const LIGHT = {
		boule: () => {
			const profile = globe(5);
			return painted(lathe([0, 2, 3, 5].map(i => profile[i]), 8), white, true);
		},
		courge: () => squash([[.4, -.5], [.5, -.02], [0, .34]], [[.14, .2], [0, .5]], 3),
		butternut: () => butternut([[0, -.5], [.44, -.23], [.27, .06], [.25, .36], [0, .42]], [[.11, .38], [0, .49]], 8),
		potimarron: () => potimarron([[0, -.5], [.3, -.4], [.455, -.17], [.36, .12], [0, .38]], [[.12, .28], [0, .48]], 8),
		melon: () => melonSphere(2, MELON),
		galia: () => melonSphere(2, GALIA),
		oblongue: () => oval([[0, -.5], [.48, -.14], [.44, .23], [0, .38]], [[.18, .3], [0, .49]], 8),
		ovale: () => oval(OVAL_LIGHT, OVAL_LIGHT_STALK, 8),
		tache: () => grounded(OVAL_LIGHT, OVAL_LIGHT_STALK, 8),
		charentais: () => furrowed([[0, -.5], [.4, -.3], [.5, 0], [.36, .35], [0, .5]], 2),
		pasteque: () => painted(lathe(globe(4), 24), watermelon(), true, true),
		cloche: () => painted(ribbed(lathe(PEPPER, 8), 4, .1), white, true),
		cylindre: () => painted(lathe([[0, -.5], [.5, -.36], [.5, .36], [0, .5]], 5), white),
		fuseau: () => painted(lathe([[0, -.5], [.38, -.22], [.5, .06], [0, .5]], 5), white),
	};

	// Placement dans le repère du plant : x et z en fraction de l'emprise d, y en fraction de la hauteur h, autour du pied.
	// size en mètres, grossissement de la scène compris, tilt penche l'axe long, yaw le tourne autour du plant.
	const around = (count, rnd, make) => Array.from({ length: count }, (_, i) => make((i + rnd() * .5) * Math.PI * 2 / count, i));
	const at = (angle, radius) => ({ x: Math.cos(angle) * radius, z: Math.sin(angle) * radius });
	// Un fruit couché se donne dans le repère de son rang, x le long : une planche étroite n'a de place que là. Un ou deux fruits
	// se couchent de part et d'autre du pied, trois mettent celui du milieu en travers, sans quoi deux tombent du même côté
	const alongRow = rnd => (rnd() < .5) ? 0 : Math.PI;
	const onRow = (count, rnd, make) => {
		const first = alongRow(rnd) + (count === 3 ? Math.PI / 2 : 0);
		return Array.from({ length: count }, (_, i) => make(first + i * Math.PI * 2 / count + (rnd() - .5) * .3, i));
	};
	// Un ou deux melons couchés au bord du feuillage, le pédoncule au-dehors
	// Un fruit long se tourne de `aside` : dans l'axe du pied, les feuilles en cachent un bout et il se lit rond
	const melon = (shape, color, size, aside = 0) => rnd => onRow(1 + Math.floor(rnd() * 2), rnd, angle => ({ shape, color, ...at(angle, .46), y: 0, size, tilt: Math.PI / 2, yaw: Math.PI / 2 - angle + aside, lift: .14 }));
	// Courge spaghetti : couchée en travers du rang comme la butternut, plus loin du collet : fine et longue, les feuilles la cacheraient
	const spaghetti = color => rnd => onRow(2 + Math.floor(rnd() * 2), rnd, angle => ({ shape: 'oblongue', color, ...at(angle, .4 + rnd() * .05), y: 0, size: [.32, .692, .32], tilt: Math.PI / 2, yaw: (rnd() < .5 ? 0 : Math.PI) - angle + (rnd() - .5) * .8, lift: .153 }));
	// Gousses : place(rnd, i) rend le point d'attache du plant (rames en A, filet, tiges), la gousse pend dessous ou se dresse le long de la tige
	// Un bouquet (bunch : le plus petit nombre de gousses, puis ce qui s'y ajoute au hasard) part d'un seul point d'attache et s'ouvre en éventail
	// de ±fan radians. depth aplatit la section : une gousse est plus large qu'épaisse. Son bout mord sur son attache
	const pod = (color, length, width, place, { up = false, fewest = 5, spread = 3, bunch = [1, 0], fan = .25, depth = 1, shape = 'gousse' } = {}) => rnd => Array.from({ length: fewest + Math.floor(rnd() * spread) }, (_, i) => {
		const attach = place(rnd, i), yaw = rnd() * 6.28, count = bunch[0] + Math.floor(rnd() * (bunch[1] + 1));
		return Array.from({ length: count }, (_, k) => ({
			shape, color, ...attach, size: [width, length, width * depth],
			tilt: up ? .15 : count > 1 ? (k / (count - 1) - .5) * 2 * fan + (rnd() - .5) * .08 : (rnd() - .5) * .3,
			yaw: count > 1 ? yaw + (rnd() - .5) * .5 : yaw,
			drop: (up ? -1 : 1) * length * .42,
		}));
	}).flat();
	// Haricot : les deux rames partent des bords de l'emprise et se croisent vers 83 % de la hauteur, dans le plan du filet (x)
	const onPoles = (rnd, i) => { const y = .2 + ((i * .37 + rnd() * .3) % 1) * .5, side = i % 2 ? 1 : -1; return { x: side * .45 * (1 - y / .83), y, z: (rnd() - .5) * .1 }; };
	const onNet = (rnd, i) => ({ x: ((i * .41 + rnd() * .2) % 1 - .5) * .8, y: .3 + rnd() * .45, z: (i % 2 ? 1 : -1) * .07 });
	const onStems = (rnd, i) => ({ ...at(i * 2.4 + rnd(), .24), y: .35 + rnd() * .35 });
	// Fruits des arbres posés en surface de frondaison, sur le dessus et les épaules : vus de haut, un fruit pendu sous le houppier
	// ne se voit pas. Chaque point est relevé sur le houppier cuit de l'espèce, [x, y, z] en fraction de l'emprise et de la hauteur ;
	// le fruit est poussé un peu au-dehors pour sortir à demi des feuilles
	// Un arbre porte des fruits d'une seule couleur : elle se tire une fois par arbre, un arbre sur quatre prend la seconde
	const onCrown = (spots, { shape, colors, size, share, bunch = 1 }) => rnd => {
		const color = colors[rnd() < .25 ? 1 : 0];
		return spots.filter(() => rnd() < share).flatMap(([x, y, z]) => Array.from({ length: bunch }, (_, k) => ({
			shape, color, x: x * 1.07 + k * .035, y: y + .01 - k * .012, z: z * 1.07 + k * .02, size, tilt: (rnd() - .5) * .4, yaw: rnd() * 6.28,
		})));
	};

	// Les points du houppier d'agrume.js, que les agrumes se partagent
	const CITRUS = [[.047, .725, .253], [.061, .84, -.174], [.27, .749, .057], [.056, .502, -.338], [-.186, .512, -.358], [.219, .466, .299], [-.253, .45, .294], [-.289, .739, -.134], [-.362, .509, .012], [.249, .436, -.178], [.369, .489, .057], [.068, .874, .081]];
	// Un agrume ne se distingue de ses voisins que par ses fruits : leur nombre, leur taille, leur forme et leur couleur
	const citrus = (shape, colors, size, { count = CITRUS.length, share = .85, bunch = 1 } = {}) => onCrown(CITRUS.slice(0, count), { shape, colors, size, share, bunch });

	// Deux grappes serrées contre la tige, de part et d'autre, en quinconce pour que les tomates se comptent. Hauteurs, secteurs et
	// rayon se relèvent sur le modèle cuit : au bord du feuillage, une grappe touche encore une feuille mais se lit dans le vide
	const tomato = (color, { shape = 'boule', width = 1, height = .94, fewest = 3 } = {}) => rnd => [[.41, .3], [.58, 3.1]].flatMap(([y, sector]) => {
		const angle = sector + rnd() * .6, count = fewest + Math.floor(rnd() * 2), size = .2 + rnd() * .02;
		return Array.from({ length: count }, (_, k) => ({ shape, color, ...at(angle + (k - (count - 1) / 2) * 1.05, .12), y: y + (k % 2 ? .03 : -.03), size: [size * width, size * height, size * width] }));
	});

	// Tomate cerise : quatre grappes longues, dont les fruits, deux fois plus petits, descendent deux par deux de leur attache. Une forme à vingt
	// triangles : une trentaine de fruits pèse ce que pèseraient neuf tomates rondes
	const cherry = color => rnd => [[.4, 1.2], [.5, 4.2], [.63, .3], [.72, 3.1]].flatMap(([y, sector]) => {
		const base = { shape: 'gousse', color, ...at(sector + rnd() * .6, .15), y, size: [.105, .105, .105] }, turn = rnd() * Math.PI;
		return Array.from({ length: 6 + Math.floor(rnd() * 2) }, (_, k) => {
			const aside = (k % 2 ? .05 : -.05), below = .05 + k * .05;
			return { ...base, tilt: Math.atan2(Math.abs(aside), below), yaw: turn + (k % 2 ? Math.PI : 0), drop: Math.hypot(aside, below) };
		});
	});

	// Une cloche par secteur laissé libre entre les trois tiges de poivron.js, ou une corne. Chacune porte au sommet un petit calice et un court
	// pédoncule vert, comme les cornes du piment, pour se lire pendue à la plante et non posée devant
	const pepper = (colorOf, shape = 'cloche', [WIDTH, HEIGHT] = [.25, .3]) => {
		const CALYX = .03, STALK = .06, SHOULDER = WIDTH * .56;
		return rnd => around(3, rnd, (angle, i) => {
			const fruit = { shape, color: colorOf(i, rnd), ...at(angle, .27), y: .3 + rnd() * .1, size: [WIDTH, HEIGHT, WIDTH] };
			return [
				fruit,
				{ ...fruit, shape: 'cylindre', color: '#4f7a2e', size: [SHOULDER, CALYX, SHOULDER], drop: -(HEIGHT + CALYX) / 2 },
				{ ...fruit, shape: 'cylindre', color: '#7a9a3c', size: [.03, STALK, .03], drop: -(HEIGHT / 2 + CALYX + STALK / 2) },
			];
		}).flat();
	};

	// Une gousse de 42 cm sur 4 (rapport 10,5), à 9 cm de large elle se lisait en concombre. À la vue de travail (20 px/m, fruits
	// grossis de 1,7) elle fait 1,4 px de large : en dessous de 3 cm elle passerait sous le pixel
	const bean = color => pod(color, .42, .04, onPoles, { fewest: 4, spread: 2, bunch: [3, 1], depth: .6, shape: 'cosse' });

	// Pas de maïs : ses épis sont dans le plant. Les fruits sont grossis de 1,5 à 1,8 sur la taille réelle et sortis du feuillage :
	// à 20 px/m, c'est le premier signe vu sur chaque planche
	const registry = {
		// Deux grappes de trois ou quatre fruits, une par bande laissée libre entre les étages de feuilles (tomate.js), sorties du feuillage.
		// Les fruits s'étagent autour du milieu de la bande pour ne pas mordre sur les feuilles du dessus
		// Lanternes : un calice de papier qui s'effile vers le bas (le fuseau tourné sur cinq côtés, cinq côtes, allongé), pendu par un court
		// pédoncule sous les rameaux de physalis.js, car un juge ne reconnait le physalis qu'à elles. Orange paille, une sur quatre vert tendre.
		// Elles pendent aux deux tiers des huit rameaux, dont le bout s'effile jusqu'à ne plus se voir :
		// [azimut en degrés, rayon et hauteur en mètres], relevés sur une boite de
		// 1,352 m d'emprise et 1,892 m de haut : seule compte leur fraction de cette boite, que crop.js porte à la taille du plant.
		physalis: (() => {
			const tips = [[31, .59, .44], [62, .58, .41], [118, .6, .46], [149, .59, .42], [212, .6, .4], [239, .58, .45], [302, .59, .42], [328, .6, .46]]
				.map(([degrees, radius, y]) => ({ angle: degrees * Math.PI / 180, radius: radius / 1.352, y: (y + .003) / 1.892 }));
			const STALK = .035, WIDTH = .1, LENGTH = .14;
			return rnd => {
				const keep = 5 + Math.floor(rnd() * 4), skip = Math.floor(rnd() * 8);
				return tips.filter((_, i) => (i - skip + 8) % 8 < keep).flatMap(tip => {
					const color = rnd() < .25 ? '#b5cf7a' : '#e8b46a';
					const base = { ...at(tip.angle, tip.radius), y: tip.y, yaw: rnd() * 6.28 };
					return [
						{ ...base, shape: 'fuseau', color, size: [WIDTH, LENGTH, WIDTH], drop: STALK + LENGTH / 2 },
						{ ...base, shape: 'cylindre', color: '#6b7a3e', size: [.012, STALK, .012], drop: STALK / 2 },
					];
				});
			};
		})(),
		tomate: tomato('#d8262b'),
		'tomate-noire': tomato('#6e2f2c'),
		'tomate-jaune': tomato('#f6c21c'),
		'tomate-cerise': cherry('#d8262b'),
		'tomate-cerise-noire': cherry('#6e2f2c'),
		'tomate-cerise-jaune': cherry('#f6c21c'),
		'tomate-allongee': tomato('#d8262b', { width: .62, height: 1.6 }),
		'tomate-allongee-noire': tomato('#6e2f2c', { width: .62, height: 1.6 }),
		'tomate-coeur': tomato('#e4474a', { shape: 'coeur', width: 1.55, height: 1.6, fewest: 2 }),
		// Une couronne rouge autour de la touffe : les fraises se couchent sur la terre, la pointe au-dehors. Leur taille suit celle du
		// pied (relative) : en mètres, elles sortent d'une planche étroite, où le pied rapetisse sans elles. Chacune a sa place et
		// sa taille, sur deux teintes, pour que la couronne ne se lise pas comme un anneau régulier. radius se tient à ce que
		// test/BedFit.t.php laisse sortir de la planche. Deux voisines que turn rapproche de plus de .16 peuvent se pénétrer, quand
		// around() les tire déjà au plus près
		fraise: (() => {
			const BERRIES = [
				{ turn: 0, radius: .476, width: .205, length: .25, lift: .084, color: '#ffffff' },
				{ turn: -.16, radius: .475, width: .165, length: .2, lift: .066, color: '#ead4d4' },
				{ turn: .12, radius: .472, width: .215, length: .26, lift: .088, color: '#ffffff' },
				{ turn: -.02, radius: .465, width: .18, length: .215, lift: .072, color: '#ead4d4' },
				{ turn: .15, radius: .48, width: .195, length: .235, lift: .08, color: '#ffffff' },
			];
			return rnd => around(BERRIES.length, rnd, (angle, i) => {
				const { turn, radius, width, length, lift, color } = BERRIES[i];
				return { shape: 'fraise', color, ...at(angle + turn, radius), y: 0, lift, size: [width, length, width], relative: true, tilt: .95 + rnd() * .2, yaw: -Math.PI / 2 - angle + (rnd() - .5) * .6 };
			});
		})(),
		// Les baies sont des `gousse` de 20 triangles et non des `boule` de 64 : à 20 px/m une baie fait un ou deux pixels, et une grappe
		// de boules passerait le plafond de 120 triangles. Deux grappes courtes sous le bout nu de chaque rameau, [azimut en degrés,
		// hauteur en mètres du modèle], à 0,88 et 0,76 m de l'axe, ramenés à l'emprise et à la hauteur que rend crop.js. Relevés sur
		// le cassis écrit à la main (rameaux BRANCHES, boite de 1,831 m d'emprise et 1,632 m de haut), qu'un export Blender a remplacé :
		// un modèle réexporté déplace ses rameaux, et la grappe pend alors au plus proche. Trois baies en file sous une même attache, à
		// peine déhanchées : serrées en bouquet, elles faisaient le cône d'une grappe de raisin
		cassis: (() => {
			const branches = [[14, .82], [63, .7], [118, .88], [171, .74], [222, .86], [274, .68], [325, .78]]
				.map(([degrees, y]) => ({ angle: degrees * Math.PI / 180, y: (y + .011) / 1.632 }));
			const RADII = [.88 / 1.831, .76 / 1.831], SWAY = .013, SIZE = .11;
			return rnd => branches.filter(() => rnd() < .86).flatMap(({ angle, y }) => RADII.flatMap((radius, strig) => Array.from({ length: 3 - (strig && rnd() < .5 ? 1 : 0) }, (_, k) => {
				const drop = .045 + k * .09, size = SIZE * (.88 + rnd() * .2);
				return { shape: 'gousse', color: '#141a3a', ...at(angle, radius), y: y + strig * .012, size: [size, size, size], tilt: (k % 2 ? 1 : -1) * SWAY / drop, yaw: -angle, drop };
			})));
		})(),
		// Baies une à une ou par deux sous les longues branches arquées de caseille.js, [x, y, z] en fraction de l'emprise et de la hauteur,
		// là où le cassis les pend en grappes. Un peu plus petites que les siennes, et d'un noir pourpre
		caseille: rnd => [[.188, .595, -.037], [.252, .795, -.053], [.314, .742, -.073], [.139, .947, -.147], [-.072, .595, -.178], [-.098, .795, -.238], [-.13, .742, -.295], [-.176, .947, -.101], [-.172, .595, .085], [-.23, .795, .116], [-.284, .742, .152], [-.071, .947, .19], [.14, .595, .131], [.19, .795, .174], [.242, .742, .212]].filter(() => rnd() < .9).flatMap(([x, y, z]) => Array.from({ length: rnd() < .35 ? 2 : 1 }, (_, k) => {
			const size = .078 * (.9 + rnd() * .2);
			return { shape: 'gousse', color: '#2b1430', x, y, z, size: [size, size * 1.08, size], drop: .055 + k * .07, tilt: (k ? -1 : 1) * .12, yaw: rnd() * 6.28 };
		})),
		// Au pourtour du dôme de myrtille.js, dans sa moitié haute où sont les rameaux de l'an passé : le bleu clair
		// n'a de contraste que sur le feuillage sombre bleuté, pas sous la couronne
		myrtille: rnd => around(4, rnd, angle => {
			const center = at(angle, .38 + rnd() * .07), y = .55 + rnd() * .25;
			return Array.from({ length: 5 }, () => ({ shape: 'gousse', color: '#6f82b8', x: center.x + (rnd() - .5) * .1, z: center.z + (rnd() - .5) * .1, y: y + (rnd() - .5) * .04, size: [.07, .07, .07], drop: .01 + rnd() * .025 }));
		}).flat(),
		// Chapelets pendus sous les feuilles, dans l'étage que le gobelet de groseille.js laisse dégagé à mi-hauteur, aux azimuts des
		// charpentières. Six baies et pas de pédoncule : six `gousse` font déjà les 120 triangles d'une grappe
		groseille: rnd => {
			const AZIMUTHS = [10, 62, 114, 163, 211, 262, 311];
			return Array.from({ length: 10 + Math.floor(rnd() * 3) }, (_, i) => {
				const angle = (AZIMUTHS[i % 7] + (rnd() - .5) * 30) * Math.PI / 180, base = { ...at(angle, .22 + rnd() * .05), y: .34 + rnd() * .08, tilt: (rnd() - .5) * .3, yaw: rnd() * 6.28 };
				return Array.from({ length: 6 }, (_, k) => ({ ...base, shape: 'gousse', color: '#d42a2e', size: [.045, .045, .045], drop: .0225 + k * .042 }));
			}).flat();
		},
		// Grappes de trois pendues aux feuilles de mure.js, des deux côtés de la souche, devant et derrière le plan des fils. Chaque
		// quart du plant a trois points, relevés sur le modèle cuit : les baies y touchent le plant à toutes les largeurs de
		// planche, et se voient d'au moins la moitié des directions. Les quarts se suivent en croix, pour qu'aucun tirage ne mette
		// tout du même côté. Mêlées de rouges et de vertes, car une ronce cultivée mûrit en continu et c'est ce mélange qui la
		// sépare du cassis
		mure: (() => {
			const spots = [
				[[-.42, .66, -.3], [-.26, .44, -.18], [-.36, .64, -.06]], [[.2, .72, .3], [.42, .54, .04], [.38, .4, .2]],
				[[-.42, .64, .18], [-.24, .7, .3], [-.4, .46, .26]], [[.42, .7, -.22], [.42, .52, -.28], [.42, .32, -.3]],
			];
			return rnd => Array.from({ length: 3 + Math.floor(rnd() * 2) }, (_, i) => {
				const [x, y, z] = spots[i][Math.floor(rnd() * 3)];
				return Array.from({ length: 3 }, (_, k) => {
					const ripe = rnd();
					return { shape: 'gousse', color: ripe < .67 ? '#1d1422' : ripe < .92 ? '#b8203a' : '#8fb04a', x: x + (k - 1) * .05, z, y, size: [.14, .15, .14], drop: .06 + (k % 2) * .05 };
				});
			}).flat();
		})(),
		// Calices rouges de la roselle en chapelet serré sur la moitié haute des quatre tiges de hibiscus.js, qui la laisse nue : c'est
		// cet alignement dressé contre une baguette rouge qui les sépare d'un piment pendant ou d'une grappe de baies. Chacun est couché
		// sur sa tige, dans son axe, et se touche presque avec le suivant. Le fuseau, ovoïde et pointu, est retourné pour porter son
		// ventre vers le bas ; le cône fin se lisait en piment. `wood` reprend le pied et la tête de chaque tige, [x, y, z] en mètres,
		// relevés sur une boite de 0,935 m d'emprise et 1,465 m de haut : seule compte leur fraction de cette boite, que crop.js porte à
		// la taille du plant. 50 triangles par calice, dix-sept calices au plus par plant
		hibiscus: (() => {
			const wood = [[[0, 0, 0], [.03, 1.46, -.02]], [[0, .08, 0], [.21, 1.3, .1]], [[0, .14, 0], [-.2, 1.2, .14]], [[0, .2, 0], [-.03, 1.34, -.23]]];
			const BOX = .935, HEIGHT = 1.465;
			return rnd => wood.flatMap(([from, to], branch) => {
				// Axe de la tige une fois le plant ramené à son emprise (0,8 m) et à sa hauteur (1,5 m)
				const axis = new THREE.Vector3((to[0] - from[0]) / BOX * .8, (to[1] - from[1]) / HEIGHT * 1.5, (to[2] - from[2]) / BOX * .8).normalize();
				const tilt = Math.PI + Math.acos(axis.y), yaw = Math.atan2(axis.x, axis.z);
				return (branch === 0 ? [.52, .64, .76, .87, .97] : [.54, .68, .82, .96]).filter(() => rnd() < .92).map((t, k) => {
					const along = t + (rnd() - .5) * .03, angle = branch * 1.7 + k * 2.4 + rnd() * .6;
					return {
						shape: 'fuseau', color: k % 3 === 2 ? '#a80f2a' : '#c4122f',
						x: (from[0] + (to[0] - from[0]) * along) / BOX + Math.cos(angle) * .035, z: (from[2] + (to[2] - from[2]) * along) / BOX + Math.sin(angle) * .035,
						y: (from[1] + (to[1] - from[1]) * along) / HEIGHT, size: [.12, .175, .12], tilt: tilt + (rnd() - .5) * .16, yaw: yaw + (rnd() - .5) * .16,
					};
				});
			});
		})(),
		framboise: (() => {
			const tips = [[-.256, .537, .26], [-.323, .714, -.173], [-.127, .578, -.286], [-.016, .495, -.218], [-.065, .696, .311], [.027, .514, .217], [.053, .678, -.323], [.125, .513, .258], [.203, .688, -.26], [.266, .573, -.243]];
			return rnd => tips.filter(() => rnd() < .85).flatMap(([x, y, z]) => Array.from({ length: rnd() < .35 ? 2 : 1 }, (_, k) => ({
				shape: 'cone', color: rnd() < .17 ? '#e0607a' : '#c8213e', x: x + k * .045, z, y: y - k * .015,
				size: [.13, .15, .13], tilt: (rnd() - .5) * .3, yaw: rnd() * 6.28, drop: .07,
			})));
		})(),
		poivron: pepper((i, rnd) => (i + Math.floor(rnd() * 3)) % 3 === 2 ? '#f2b705' : '#d01c1c'),
		'poivron-rouge': pepper(() => '#d01c1c'),
		'poivron-jaune': pepper(() => '#f2b705'),
		'poivron-orange': pepper(() => '#ee7a1a'),
		'poivron-chocolat': pepper(() => '#6a3620'),
		'poivron-cornu': pepper(() => '#d01c1c', 'cone', [.19, .44]),
		'poivron-cornu-jaune': pepper(() => '#f2b705', 'cone', [.19, .44]),
		// Cornes pendues chacune à un court pédoncule vert, comme les lanternes du physalis : sans lui, elles paraissaient posées à côté
		// du feuillage. Le pédoncule prend l'inclinaison de sa corne, qui pend sous lui dans le même axe ; une sur cinq encore verte
		piment: (() => {
			const STALK = .04, LENGTH = .3;
			return rnd => around(8 + Math.floor(rnd() * 3), rnd, angle => {
				const color = rnd() < .2 ? '#3f8f2a' : '#c81e1a';
				const base = { ...at(angle, .3 + rnd() * .1), y: .4 + rnd() * .4, tilt: (rnd() - .5) * .5, yaw: rnd() * 6.28 };
				return [
					{ ...base, shape: 'cone', color, size: [.08, LENGTH, .08], drop: STALK + LENGTH / 2 },
					{ ...base, shape: 'cylindre', color: '#7a9a3c', size: [.018, STALK, .018], drop: STALK / 2 },
				];
			}).flat();
		})(),
		// Pendues par le calice, à hauteur des feuilles du bas
		aubergine: rnd => around(3, rnd, angle => ({ shape: 'aubergine', color: '#ffffff', ...at(angle, .34), y: .5 + rnd() * .1, size: [.2, .46, .2], tilt: (rnd() - .5) * .3, yaw: angle, drop: .2 })),
		// Contre le filet, des deux côtés : le filet suit l'axe x du plant
		concombre: rnd => Array.from({ length: 4 }, (_, i) => ({ shape: 'cylindre', color: '#1f4a1c', x: (i - 1.5) * .25, z: (i % 2 ? 1 : -1) * .2, y: .25 + rnd() * .35, size: [.13, .44, .13], tilt: (rnd() - .5) * .2 })),
		// Sur le même filet que le concombre, plus nombreux, deux fois plus courts et d'un vert plus sombre
		cornichon: rnd => Array.from({ length: 7 }, (_, i) => ({ shape: 'cylindre', color: '#163a17', x: (i - 3) * .12, z: (i % 2 ? 1 : -1) * .2, y: .2 + rnd() * .45, size: [.08, .22, .08], tilt: (rnd() - .5) * .3 })),
		// Au bout des tiges qui sortent du palissage de chayotte.js, des deux côtés, pendues par leur pédoncule loin des poteaux et des fils :
		// [x, y, z] en fraction de l'emprise et de la hauteur
		chayotte: rnd => [[-.229, .653, -.145], [.021, .36, -.145], [.239, .653, -.145], [.218, .36, .145], [-.021, .653, .145], [-.239, .36, .145]].filter(() => rnd() < .85)
			.map(([x, y, z]) => ({ shape: 'chayotte', color: '#ffffff', x, y, z, size: [.16, .29, .16], tilt: (rnd() - .5) * .12, yaw: rnd() * 6.28, drop: .14 })),
		// Deux ou trois courges par pied, de la largeur de la pastèque, couchées au bord du feuillage : plus près du collet, il les cache
		courge: rnd => onRow(2 + Math.floor(rnd() * 2), rnd, angle => ({ shape: 'courge', color: '#ffffff', ...at(angle, .34 + rnd() * .08), y: 0, size: [.52, .41, .52], tilt: (rnd() - .5) * .3, yaw: rnd() * 6.28, lift: .195 })),
		// Aux places de la courge. La butternut se couche sur le ventre et le cou, plutôt en travers du rang : le long, les feuilles de
		// son pied en cachent un bout, et il faut voir les deux pour la reconnaitre. Le potimarron reste debout, plus ou moins penché
		butternut: rnd => onRow(2 + Math.floor(rnd() * 2), rnd, angle => ({ shape: 'butternut', color: '#ffffff', ...at(angle, .34 + rnd() * .08), y: 0, size: [.4, .7, .4], tilt: Math.PI / 2 + .1, yaw: (rnd() < .5 ? 0 : Math.PI) - angle + (rnd() - .5) * 1.6, lift: .163 })),
		potimarron: rnd => onRow(2 + Math.floor(rnd() * 2), rnd, angle => ({ shape: 'potimarron', color: '#ffffff', ...at(angle, .34 + rnd() * .08), y: 0, size: [.48, .58, .48], tilt: (rnd() - .5) * .6, yaw: rnd() * 6.28, lift: .27 })),
		'courge-spaghetti': spaghetti('#f0dc7c'),
		'courge-spaghetti-orange': spaghetti('#ee9a32'),
		// Plus petit que la courge, qui reste la grosse boule orange au sol
		melon: melon('melon', '#d9d6a4', [.32, .28, .3]),
		'melon-charentais': melon('charentais', '#ffffff', [.32, .3, .32]),
		'melon-galia': melon('galia', '#f6d067', [.32, .3, .32]),
		'melon-jaune': melon('ovale', '#f5cf1e', [.31, .48, .31], .8),
		'melon-vert': melon('tache', '#ffffff', [.33, .51, .33], .8),
		pasteque: rnd => onRow(1, rnd, angle => ({ shape: 'pasteque', color: '#ffffff', ...at(angle, .3), y: 0, size: [.5, .74, .5], tilt: Math.PI / 2, yaw: rnd() * 6.28, lift: .25 })),
		// Deux tubercules d'un même côté au bord du tapis, à demi sortis de terre le mois d'avant la récolte et entiers ensuite :
		// seul organe qui sépare la planche de la mâche. Un seul, plus gros et dressé, se lisait en ballon posé à côté du pied
		'patate-douce': rnd => {
			const side = alongRow(rnd);
			return [[-.5, .42, .24, .3], [.55, .46, .18, 1.2]].map(([turn, radius, length, slant]) => ({
				shape: 'patate', color: '#d9775c', ...at(side + turn, radius), y: 0, size: [length * .4, length, length * .4], tilt: Math.PI / 2 - .08 - rnd() * .12, yaw: slant - side - turn + (rnd() - .5) * .4, lift: length * .1,
			}));
		},
		// Posés au pied à la récolte seulement : modélisés dans le plant, ils resteraient visibles toute l'année
		// Couchés côte à côte au bord du pied, écartés d'une largeur : serrés, ils se lisaient en un seul bloc rose
		'poire-de-terre': rnd => {
			const side = alongRow(rnd), count = 4 + Math.floor(rnd() * 2);
			return Array.from({ length: count }, (_, i) => {
				const angle = side + (i - (count - 1) / 2) * .52 + (rnd() - .5) * .12;
				return { shape: 'gousse', color: '#c27a68', ...at(angle, .21 + rnd() * .05), y: 0, size: [.12, .28, .12], tilt: Math.PI / 2 - rnd() * .15, yaw: Math.PI / 2 - angle + (rnd() - .5) * .5, lift: .03 };
			});
		},
		// Coques sorties de terre à l'arrachage, couchées en désordre autour du pied, une sur deux ouverte sur ses graines
		arachide: rnd => around(6, rnd, (angle, i) => ({
			shape: (i % 2) ? 'coque' : 'arachide', color: '#ffffff', ...at(angle, .45 + rnd() * .05), y: 0, size: [.11, .22, .11], tilt: Math.PI / 2, yaw: rnd() * 6.28, lift: .045,
		})),
		haricot: bean('#9fca4a'),
		'haricot-beurre': bean('#f0d75e'),
		'haricot-violet': bean('#5d2c70'),
		// Pois : entre le haricot et la fève, par paires sur le filet
		pois: pod('#a6d65a', .3, .06, onNet, { fewest: 6, spread: 3, bunch: [2, 0], fan: .2, depth: .7, shape: 'cosse' }),
		// Fève : une grosse gousse charnue, dressée le long de la tige, à peine aplatie
		feve: pod('#2f5a20', .36, .085, onStems, { up: true, depth: .8 }),
		// Gousses dressées comme la fève, mais en cône pointe en haut (tilt π) et collées à la tige : le cône retourné monte de son point d'attache
		gombo: rnd => Array.from({ length: 4 + Math.floor(rnd() * 3) }, (_, i) => ({ shape: 'cone', color: '#7aa83e', ...at(i * 2.4 + rnd(), .07), y: .5 + rnd() * .35, size: [.08, .38, .08], tilt: Math.PI, yaw: rnd() * 6.28, drop: .19 })),
		// Tubercules bosselés au pied, sortis à la récolte (novembre à mars), à demi couchés
		topinambour: rnd => around(5 + Math.floor(rnd() * 3), rnd, angle => ({ shape: 'fuseau', color: '#c9a07a', ...at(angle, .2 + rnd() * .1), y: 0, size: [.2, .32, .2], tilt: Math.PI / 2 - .4 + rnd() * .3, yaw: Math.PI / 2 - angle, lift: .08 })),
		// Noix mûres, brun doré : le brou vert ne se détache pas du feuillage, c'est le stade de la récolte qui se lit
		noix: onCrown([[.08, .97, 0], [-.24, .77, .31], [-.32, .76, -.17], [.23, .75, .26], [.3, .75, -.19], [.07, .8, -.26], [-.26, .71, .06], [.01, .73, .32], [-.1, .87, .16], [-.12, .83, -.26], [.07, .82, .14]], { shape: 'gousse', colors: ['#b8862e', '#9a6a1e'], size: [.3, .3, .3], share: .75, bunch: 1 }),
		// Noisettes par une ou deux à la lisière du houppier de noisette.js, chacune pendue dans sa collerette verte, la pointe vers le bas
		noisette: rnd => [[-.237, .654, -.105], [.264, .641, .299], [-.271, .44, -.11], [-.272, .633, .113], [.028, .637, -.357], [-.203, .407, -.393], [-.047, .542, .436], [.347, .496, -.177], [.131, .476, .323], [.405, .487, .108], [-.26, .578, .359], [-.287, .297, -.263]].filter(() => rnd() < .85).flatMap(([x, y, z]) => Array.from({ length: rnd() < .3 ? 2 : 1 }, (_, k) => {
			const nut = {
				x: x * 1.03 + k * .05, y: y - k * .03, z: z * 1.03 - k * .04, drop: .06,
				tilt: -.4 - rnd() * .4, yaw: Math.PI / 2 - Math.atan2(z, x) + (rnd() - .5) * .6,
			};
			return [{ ...nut, shape: 'noisette', color: '#d4924c', size: [.15, .17, .15] }, { ...nut, shape: 'collerette', color: '#b9d66c', size: [.28, .2, .28] }];
		}).flat()),
		// Fruitiers : d et h sont la taille réelle de l'arbre, les fruits restent grossis pour se lire à 20 px/m.
		// Pommes à la surface du houppier de pomme.js, sur trois étages (pourtour bas, épaules, sommet), rien sous le tronc dégagé
		pomme: (rnd, color = rnd() < .25 ? '#e8b23a' : '#d42a22') => [[8, .46, .52, .36, .52], [5, .4, .46, .58, .7], [2, .2, .3, .84, .92]].flatMap(([count, r0, r1, y0, y1]) => around(count + Math.floor(rnd() * 2), rnd, angle => ({
			shape: 'gousse', color, ...at(angle, r0 + rnd() * (r1 - r0)), y: y0 + rnd() * (y1 - y0), size: [.36, .32, .36], drop: .1,
		}))),
		// Cerises rouge vif par deux, sur le dessus et les épaules du houppier
		cerise: onCrown([[-.04, .95, .07], [.27, .87, -.19], [-.13, .84, -.28], [.24, .71, .26], [-.32, .7, .04], [.34, .73, .07], [-.18, .85, .25], [.06, .76, -.3], [.03, .84, .3], [-.27, .84, -.13], [-.18, .85, -.01]], { shape: 'gousse', colors: ['#d8121f', '#a30f1c'], size: [.24, .24, .24], share: .85, bunch: 2 }),
		// Mirabelles jaune d'or par deux, une sur quatre rosée
		mirabelle: onCrown([[-.04, .95, .07], [.29, .75, -.18], [-.12, .73, -.29], [.21, .73, .23], [-.29, .72, .06], [.15, .8, .01], [-.2, .74, .26], [.08, .71, -.26], [.01, .69, .24], [-.26, .72, -.14], [-.08, .84, -.15], [-.17, .83, -.01]], { shape: 'gousse', colors: ['#f5c518', '#f29a1c'], size: [.24, .24, .24], share: .85, bunch: 2 }),
		// Abricots orange, une joue plus rouge une fois sur quatre
		abricot: onCrown([[.08, .95, 0], [-.33, .74, .07], [-.12, .74, -.31], [.01, .71, .28], [.3, .75, -.19], [.26, .7, .04], [-.21, .75, .27], [.09, .72, -.27], [-.26, .72, -.14], [.21, .73, .24], [-.09, .83, .14], [-.07, .81, -.14]], { shape: 'gousse', colors: ['#f59a1c', '#e8641c'], size: [.3, .29, .3], share: .8, bunch: 1 }),
		// Coings jaunes, gros et trapus
		coing: onCrown([[-.04, .95, .07], [.27, .73, -.17], [-.3, .75, -.16], [.23, .74, .25], [-.21, .75, .27], [-.09, .69, -.21], [-.23, .69, .05], [.01, .7, .25], [.15, .8, .01], [.08, .7, -.25], [.29, .72, .04], [.07, .8, .14]], { shape: 'poire', colors: ['#e8b81a', '#d9c94a'], size: [.36, .38, .36], share: .7, bunch: 1 }),
		// Ombelles de baies noires, aplaties, posées sur le dessus du buisson
		sureau: onCrown([[.08, .96, 0], [-.39, .8, -.21], [.02, .8, .45], [.14, .81, -.43], [-.26, .8, .07], [-.17, .8, -.41], [.29, .75, -.18], [.26, .77, .29], [-.09, .88, -.17], [.33, .74, .05], [-.23, .77, .3], [.1, .92, .19]], { shape: 'gousse', colors: ['#2b1f33', '#4a2a4e'], size: [.4, .18, .4], share: .7, bunch: 1 }),
		// Amélanches violettes et cenelles rouges, trois baies par grappe
		amelanchier: onCrown([[.215, .474, -.118], [-.338, .601, -.083], [.274, .728, .411], [.065, .836, -.42], [-.293, .547, .234], [.302, .927, .02], [-.245, .673, -.256], [.009, .8, .412], [.193, .511, -.22], [-.459, .746, .05]], { shape: 'gousse', colors: ['#4a2f6e', '#5f3a86'], size: [.115, .115, .115], share: .9, bunch: 3 }),
		aubepine: onCrown([[-.126, .726, -.319], [-.242, .62, -.175], [.144, .676, -.279], [.093, .531, .349], [.242, .6, .259], [-.018, .945, -.062], [.309, .667, .009], [-.118, .816, .208], [.119, .891, .135], [-.331, .534, .062]], { shape: 'gousse', colors: ['#d0282b', '#a51d22'], size: [.115, .115, .115], share: .85, bunch: 3 }),
		// Figues violettes, le stade mûr : vertes, elles se perdaient dans les feuilles
		figue: onCrown([[-.22, .93, -.01], [.31, .76, -.2], [.22, .74, .24], [-.18, .72, .23], [-.11, .8, -.24], [.09, .81, -.13], [.02, .81, .28], [-.28, .73, -.15], [-.25, .7, .05], [-.09, .81, .13], [.08, .71, -.26]], { shape: 'poire', colors: ['#5a2a4e', '#7a3a5e'], size: [.3, .36, .3], share: .75, bunch: 1 }),
		// Pêches collées contre les rameaux rouges de peche.js, deux points d'attache par rameau, [x, y, z] en fraction de l'emprise et
		// de la hauteur ; deux sur trois portent un fruit, une sur trois montre sa joue rouge sombre
		peche: (rnd, color = rnd() < .33 ? '#b3262b' : '#f2a13a') => [[.211, .742, .062], [.215, .846, .096], [.207, .577, -.017], [.258, .652, -.057], [-.122, .742, .217], [-.159, .854, .222], [-.033, .581, .205], [.016, .652, .256], [-.23, .71, -.155], [-.235, .82, -.188], [-.228, .555, -.079], [-.279, .635, -.041], [.06, .781, -.3], [.094, .89, -.309], [-.02, .613, -.283], [-.07, .699, -.328]].filter(() => rnd() < .65).map(([x, y, z]) => ({ shape: 'gousse', color, x: x * 1.1, y, z: z * 1.1, size: [.34, .32, .34] })),
		// Amandes mûres au bout des branches : l'écale vert gris s'ouvre du côté du dehors sur la coque brune, qui vient en premier parce que
		// c'est elle qui se récolte (`picked()`)
		amande: rnd => [[.38, .607, -.015], [.299, .631, -.163], [.073, .745, -.368], [0, .77, -.233], [-.217, .576, -.306], [-.297, .601, -.157], [-.353, .73, .142], [-.2, .754, .128], [-.173, .591, .339], [-.004, .616, .341], [.269, .745, .254], [.193, .77, .121], [.163, .887, -.114], [.016, .911, -.171], [-.109, .856, .17], [.023, .88, .082]].filter(() => rnd() < .9).flatMap(([x, y, z]) => {
			const away = Math.hypot(x, z) || 1, yaw = Math.atan2(x, z);
			return [
				{ shape: 'cosse', color: '#a56c36', x: x * 1.03 + x / away * .02, y: y - .004, z: z * 1.03 + z / away * .02, size: [.1, .2, .13], yaw },
				{ shape: 'gousse', color: '#b3bd92', x: x * 1.03, y, z: z * 1.03, size: [.17, .21, .14], yaw },
			];
		}),
		// Agrumes : le citron pointu aux deux bouts, la clémentine par deux, la mandarine aplatie, le kumquat ovale et menu, le pomelo énorme
		citron: citrus('fuseau', ['#f7dc2e', '#efc81e'], [.25, .37, .25], { count: 10 }),
		clementine: citrus('gousse', ['#f2701c', '#f58a24'], [.23, .22, .23], { bunch: 2, share: .85 }),
		mandarine: citrus('gousse', ['#f5892a', '#f7a03a'], [.31, .22, .31]),
		orange: citrus('gousse', ['#f28318', '#f59a2a'], [.34, .34, .34]),
		kumquat: citrus('gousse', ['#f59a24', '#f28318'], [.13, .2, .13], { bunch: 2, share: .95 }),
		pomelo: citrus('gousse', ['#f3e48c', '#efd982'], [.52, .48, .52], { count: 9, share: .9 }),
		// Kakis orange, un peu aplatis, au bout des rameaux de kaki.js, qui sortent du houppier : le bois les tient quand les feuilles tombent
		kaki: rnd => [[.446, .643, -.086], [.369, .727, .086], [.299, .761, -.201], [.139, .705, -.432], [.253, .789, -.282], [-.032, .823, -.359], [-.328, .643, -.313], [-.144, .727, -.351], [-.337, .761, -.128], [-.445, .705, .087], [-.369, .789, -.085], [-.299, .823, .201], [-.144, .643, .431], [-.256, .727, .279], [.028, .761, .359], [.306, .705, .335], [.12, .789, .36], [.328, .823, .15], [.021, 1, -.008], [.124, .944, -.157], [-.198, .944, -.028], [.076, .944, .185]].filter(() => rnd() < .85).map(([x, y, z]) => ({ shape: 'gousse', color: rnd() < .25 ? '#f58f2a' : '#f0701c', x, y, z, size: [.34, .3, .34], drop: .1, yaw: rnd() * 6.28 })),
		// Grenades rouges, leur couronne tournée vers le bas et le dehors
		grenade: onCrown([[.196, .642, .024], [.146, .339, .418], [.002, .718, .191], [.15, .447, -.116], [-.036, .434, -.368], [-.083, .447, .208], [-.221, .588, -.262], [.098, .852, .008], [-.344, .516, .175]], { shape: 'grenade', colors: ['#c92f2f', '#dc6a3a'], size: [.34, .4, .34], share: .8 }),
		// Jujubes en olive par deux, brun rouge, une sur cinq encore jaune : elles murissent l'une après l'autre sur un même arbre
		jujube: rnd => [[.305, .676, .052], [.322, .736, -.097], [-.021, .555, -.127], [-.003, .697, -.177], [-.008, .863, -.32], [-.099, .459, -.131], [-.204, .584, .048], [-.244, .661, -.197], [-.052, .562, .106], [-.099, .696, .144], [-.135, .78, .247], [-.178, .846, .276], [.188, .623, .098], [.044, .707, .292], [.196, .767, .281]].filter(() => rnd() < .9).flatMap(([x, y, z]) => [0, 1].map(k => ({
			shape: 'gousse', color: rnd() < .2 ? '#c9a43a' : '#93301a', x: x + k * .035, y: y - k * .02, z: z + k * .02, size: [.09, .15, .09], drop: .06, tilt: (rnd() - .5) * .3, yaw: rnd() * 6.28,
		}))),
		// Pistaches roses en grappes de six, deux rangs de trois et de deux sur une pointe
		pistache: rnd => [[.23, .753, -.21], [-.296, .643, -.257], [-.166, .777, -.174], [.243, .725, .145], [-.245, .72, .004], [.159, .753, .334], [-.007, .905, .129], [-.075, .731, .276], [.128, .782, -.395], [.023, .851, -.156], [-.121, .54, -.129]].filter(() => rnd() < .9).flatMap(([x, y, z]) => {
			const turn = rnd() * 6.28;
			return [[0, .036, .03], [2.1, .036, .02], [4.2, .036, .03], [1, .028, -.025], [3.6, .028, -.03], [0, 0, -.075]].map(([angle, radius, up], k) => {
				const aside = at(turn + angle, radius);
				return { shape: 'cosse', color: k % 3 === 1 ? '#efaaa6' : '#d4566f', x: x * 1.05 + aside.x, y: y + up, z: z * 1.05 + aside.z, size: [.15, .2, .15], yaw: turn + k };
			});
		}),
		// Prunes ovales bleu violet par deux, sur le dessus et les épaules du houppier
		prune: onCrown([[.07, .89, 0], [-.25, .7, .05], [.01, .71, .27], [.08, .7, -.25], [.16, .76, .16], [-.08, .8, .13], [.19, .68, -.12], [-.21, .69, -.11], [.09, .81, -.13], [-.16, .81, -.01]], { shape: 'gousse', colors: ['#5a5fae', '#8088c8'], size: [.27, .36, .27], share: .9, bunch: 2 }),
		// Poires à demi sorties des masses de poire.js, au bord d'une couronne qui se resserre vers la cime, aucune sur la flèche. Pendues par
		// le col, elles rentraient dans le feuillage, qui s'élargit sous elles
		poire: (rnd, color = rnd() < .25 ? '#d9c94a' : '#c3cf52') => around(10 + Math.floor(rnd() * 5), rnd, (angle, i) => {
			const y = .31 + ((i * .37 + rnd() * .2) % 1) * .4;
			return { shape: 'poire', color, ...at(angle, .46 - (y - .31) / .4 * .14), y, size: [.27, .38, .27], tilt: (rnd() - .5) * .4, yaw: rnd() * 6.28 };
		}),
		// Kiwis ovales pendus sous le toit de feuilles de kiwi.js, par groupes de 2 à 4 le long des six cannes (x en fraction de
		// l'emprise, côté alterné), entre le tronc et les poteaux. Chacun à un long pédoncule : sans lui, il flotte sous le toit ou s'y cache
		kiwi: (() => {
			const STALK = .16, LENGTH = .32;
			return (rnd, color = rnd() < .25 ? '#74552e' : '#8a6a3c') => [-.34, -.22, -.09, .07, .2, .33].flatMap((x, i) => Array.from({ length: 2 + Math.floor(rnd() * 3) }, () => {
				const base = { x: x + (rnd() - .5) * .04, y: .78, z: (i % 2 ? -1 : 1) * (.06 + rnd() * .18), tilt: (rnd() - .5) * .3, yaw: rnd() * 6.28 };
				return [
					{ ...base, shape: 'gousse', color, size: [.24, LENGTH, .24], drop: STALK + LENGTH / 2 },
					{ ...base, shape: 'pedoncule', color: '#6b7a3e', size: [.03, STALK * 1.1, .03], drop: STALK * .55 },
				];
			}).flat());
		})(),
		// Grappes en amas de six baies sur trois rangs (3, 2, 1), pendues sous les bras de vigne.js au pied des sarments, de part et
		// d'autre du fil porteur, sous le rideau de feuilles. 120 triangles par grappe, le plafond. Les six baies pendent d'une même
		// attache, chacune à son inclinaison : la grappe grossit d'un seul tenant
		vigne: rnd => [-.39, -.24, -.09, .07, .23, .4].filter(() => rnd() < .85).flatMap((x, i) => {
			const base = { shape: 'gousse', color: '#2a1a3a', x: x + (rnd() - .5) * .06, z: (i % 2 ? -.06 : .06), y: .36 + (rnd() - .5) * .06, size: [.11, .11, .11] };
			return [[3, .05], [2, .14], [1, .23]].flatMap(([count, below]) => Array.from({ length: count }, (_, k) => {
				const along = (k - (count - 1) / 2) * .044, aside = (k % 2 ? .018 : -.018), away = Math.hypot(along, aside);
				return { ...base, tilt: Math.atan2(away, below), yaw: Math.atan2(-along, -aside), drop: Math.hypot(away, below) };
			}));
		}),
	};

	// La couleur d'un fruit qui n'a pas commencé à murir, pour les espèces dont il change de couleur, plus claire que leurs feuilles :
	// placePass() la mêle à celle du registre, qui est la couleur du fruit mûr. Une tomate, un poivron et un piment se cueillent aussi
	// verts, un melon vert et un charentais le restent, et une poire l'est encore à la cueillette. Une fraise, une courge, une butternut et
	// un potimarron ont leur couleur dans leur forme : la couleur d'instance, qui la multiplie, n'en ferait pas un vert
	const UNRIPE = {
		amande: '#b3c67e', citron: '#94bd4e', clementine: '#8fb848', grenade: '#b3bf5c', jujube: '#b4cc68', kaki: '#a9c55c', kumquat: '#94bb4c', mandarine: '#94bb4c', orange: '#8fb648', pistache: '#c0c878', pomelo: '#a4c45c',
		abricot: '#a9c964', amelanchier: '#a9c06a', aubepine: '#9dbb58', caseille: '#9dbb58', cassis: '#8fb24e', cerise: '#9ac552', coing: '#b5c07a', figue: '#86ad52', framboise: '#b4c77c', groseille: '#a8c862',
		'courge-spaghetti': '#c6d08e', 'courge-spaghetti-orange': '#c6d08e',
		melon: '#a9c084', 'melon-galia': '#a9c084', 'melon-jaune': '#b5c67c', mirabelle: '#b0cc5a', mure: '#8fb04a', myrtille: '#a9c488', noisette: '#b4cc72', noix: '#8fb356', peche: '#b9cc7a', physalis: '#9dbf5e',
		pomme: '#a5c84e', prune: '#8fb35a', sureau: '#93b85a', vigne: '#a9cb5f',
	};

	// Les organes souterrains du registre : en terre jusqu'à l'arrachage, qui emporte le pied entier, quand les fruits se nouent
	// et grossissent à la vue avant la récolte. Ce qui en affleure avant l'arrachage est un choix de la scène qui les pose
	const underground = new Set(['arachide', 'patate-douce', 'poire-de-terre', 'topinambour']);

	// Ce qui se cueille en long sans fruit au registre, sa largeur et sa longueur en mètres, au grossissement des fruits
	const STICKS = {
		asperge: [.06, .38], carotte: [.11, .32], 'celeri-branche': [.12, .46], citronnelle: [.1, .46], courgette: [.13, .38], crosne: [.08, .18], daikon: [.13, .42], mais: [.14, .36],
		panais: [.12, .34], 'persil-tubereux': [.09, .32], poireau: [.09, .5], rhubarbe: [.07, .5], salsifis: [.07, .42], scorsonere: [.06, .42],
	};
	// Le diamètre d'une pomme de chou, d'un bulbe et d'une racine, par famille ; ce qui reste, feuilles et fleurs, se cueille en bouquets
	const HEADS = { cabbage: .3, stalks: .17, fanes: .17 };
	const BUNCH = .24;

	// Au-delà, une pièce est longue, et se couche
	const LONG = 1.3;

	// Une pièce de `heap()` ne montre que son dessus, la face tournée vers le haut de plus de FACING : le reste est dans le tas
	const FACING = .4;
	// Les pièces d'un tas dont la culture n'a pas de forme au registre, ou une trop lourde pour s'y compter : un dôme de six triangles,
	// son bord dans l'ombre de ses voisins, le même en feuilles, une claire sur deux, et quatre triangles pour une pièce longue
	const GRAINS = {
		round: () => painted(lathe([[.5, 0], [0, .5]], 6), ({ y }) => (y > .1) ? '#ffffff' : '#c8c8c8', true, true),
		bunch: () => painted(lathe([[.5, 0], [0, .3]], 6), (center, face) => (face % 2) ? '#b4b4b4' : '#ffffff'),
		long: () => SHAPES.cosse().rotateZ(Math.PI / 2),
	};

	// Le dessus d'une forme, debout ou couchée le long de x, son pied à y = 0, et `shade` la couleur moyenne qu'il porte
	const tops = new Map();
	const topOf = (name, lying) => {
		const key = name + lying;
		if(tops.has(key) === false) {
			const whole = GRAINS[name]?.() ?? (LIGHT[name] ?? SHAPES[name])();
			if(lying && GRAINS[name] === undefined) {
				whole.rotateZ(Math.PI / 2);
			}
			const { position, normal, color } = whole.attributes, kept = [], points = [0, 1, 2].map(() => new THREE.Vector3());
			for(let i = 0; i < position.count; i += 3) {
				const [a, b, c] = points.map((point, k) => point.fromBufferAttribute(position, i + k));
				if(c.sub(b).cross(a.sub(b)).normalize().y > FACING) {
					kept.push(i, i + 1, i + 2);
				}
			}
			const top = new THREE.BufferGeometry();
			for(const [attribute, { array }] of Object.entries({ position, normal, color })) {
				top.setAttribute(attribute, new THREE.Float32BufferAttribute(kept.flatMap(i => [array[i * 3], array[i * 3 + 1], array[i * 3 + 2]]), 3));
			}
			top.computeBoundingBox();
			top.translate(0, -top.boundingBox.min.y, 0);
			const { array } = top.attributes.color;
			top.userData.shade = [0, 1, 2].map(k => array.reduce((sum, value, i) => sum + (i % 3 === k ? value : 0), 0) / kept.length);
			tops.set(key, top);
		}
		return tops.get(key);
	};

	// Un tirage de graine fixe : le même tas à chaque ouverture, sans demander de hasard à l'appelant
	const scatter = i => { const x = Math.sin(i * 12.9898 + 4.1) * 43758.5453; return x - Math.floor(x); };

	// Les matrices et les couleurs passent par des tableaux gardés d'un appel à l'autre : une scène qui rejoue l'année repose
	// les fruits chaque jour, et une matrice clonée par fruit fait plusieurs mégaoctets de déchets par jour, puis des arrêts
	// du ramasse-miettes
	const fruitMatrix = new THREE.Matrix4(), plantMatrix = new THREE.Matrix4(), placed = new THREE.Matrix4();
	const turn = new THREE.Quaternion(), euler = new THREE.Euler(0, 0, 0, 'YXZ'), scaling = new THREE.Vector3(), position = new THREE.Vector3();
	const up = new THREE.Vector3(0, 1, 0), drop = new THREE.Vector3(), today = new THREE.Vector3();

	// La couleur d'un fruit qui a fait la part `share` du chemin de son vert à sa couleur mûre, mêlée une fois et gardée : une espèce n'en a
	// que quelques-unes, et la mêler pour chaque fruit se paierait à chaque pose
	const ripeColor = new THREE.Color(), dayColor = new THREE.Color(), turned = new Map();
	const turning = (green, color, share) => {
		if(share === 0) {
			return green;
		}
		const key = green + color + share;
		if(!turned.has(key)) {
			turned.set(key, '#' + dayColor.set(green).lerp(ripeColor.set(color), share).getHexString());
		}
		return turned.get(key);
	};

	const fruitRows = new Map();

	// Une forme qui porte sa texture (le réseau du melon) prend une copie du matériau des fruits qui la lit, une seule par
	// matériau et par texture : le reste de la copie, réglages d'ambiance compris, est celui de l'appelant
	const texturedMaterials = new WeakMap();
	const shapeMaterial = (material, shape) => {
		const map = shape.userData.map;
		if(!map) {
			return material;
		}
		if(!texturedMaterials.has(material)) {
			texturedMaterials.set(material, new Map());
		}
		const byMap = texturedMaterials.get(material);
		if(!byMap.has(map)) {
			const textured = material.clone();
			textured.map = map;
			// clone() ne recopie ni l'un ni l'autre
			textured.onBeforeCompile = material.onBeforeCompile;
			textured.customProgramCacheKey = material.customProgramCacheKey;
			byMap.set(map, textured);
		}
		return byMap.get(map);
	};

	// La peau d'un pied : les sommets de ses triangles, neuf nombres chacun, et la sphère qui borne chacun. Le modèle cuit a une
	// emprise et une hauteur de 1 ; y s'étire de tall, sa hauteur sur son emprise, sans quoi le plus proche ne le serait pas
	const skins = new WeakMap();
	const skinOf = ({ geometry: shape, d, h }) => {
		let skin = skins.get(shape);
		if(!skin) {
			const { position } = geometry.flat(shape).attributes, tall = h / d, count = position.count / 3;
			skin = { tall, count, corners: new Float32Array(count * 9), bounds: new Float32Array(count * 4) };
			for(let i = 0; i < count; i++) {
				const middle = [0, 0, 0];
				for(let k = 0; k < 9; k++) {
					const value = position.array[i * 9 + k] * (k % 3 === 1 ? tall : 1);
					skin.corners[i * 9 + k] = value;
					middle[k % 3] += value / 3;
				}
				let reach = 0;
				for(let k = 0; k < 9; k += 3) {
					reach = Math.max(reach, Math.hypot(skin.corners[i * 9 + k] - middle[0], skin.corners[i * 9 + k + 1] - middle[1], skin.corners[i * 9 + k + 2] - middle[2]));
				}
				skin.bounds.set([...middle, reach], i * 4);
			}
			skins.set(shape, skin);
		}
		return skin;
	};

	// Le point de la peau le plus proche de point, rangé dans nearest. Une sphère plus loin que le meilleur point trouvé écarte son
	// triangle sans le mesurer. Rend la distance et le triangle
	const triangle = new THREE.Triangle(), candidate = new THREE.Vector3();
	const touch = ({ count, corners, bounds }, point, nearest) => {
		let least = Infinity, face = 0;
		for(let i = 0; i < count; i++) {
			const x = bounds[i * 4] - point.x, y = bounds[i * 4 + 1] - point.y, z = bounds[i * 4 + 2] - point.z, limit = least + bounds[i * 4 + 3];
			if(x * x + y * y + z * z >= limit * limit) {
				continue;
			}
			triangle.a.fromArray(corners, i * 9);
			triangle.b.fromArray(corners, i * 9 + 3);
			triangle.c.fromArray(corners, i * 9 + 6);
			triangle.closestPointToPoint(point, candidate);
			const distance = candidate.distanceTo(point);
			if(distance < least) {
				least = distance;
				face = i;
				nearest.copy(candidate);
			}
		}
		return { distance: least, face };
	};

	// Ce qui tient chaque fruit d'un plant : le point du pied le plus proche de son attache, et la distance, en mètres pour un fruit à sa
	// taille, dont l'attache peut s'en écarter en le touchant encore. Un fruit centré sur son attache touche par sa peau, dans la
	// direction du pied ; un fruit pendu, par ce que drop laisse de lui autour d'elle, rien s'il pend dessous de toute sa
	// demi-longueur. Les pièces d'un même fruit, ou les baies d'une grappe, partagent leur attache et se tiennent d'un seul tenant.
	// Un fruit couché (lift) tient à la terre.
	// HOLD est la part de cette distance qui se garde, le reste mord sur le pied : une forme à facettes rentre d'un cinquième dans sa
	// taille, si bien qu'à 1 une noix, une pêche ou une poire s'en décolle avant la récolte.
	// below est ce qui pend sous l'attache, en mètres pour un fruit à sa taille : ce qu'il lui faut de haut pour ne pas entrer en terre.
	// wide est ce qu'il étend autour d'elle, à plat
	const attach = new THREE.Vector3(), nearest = new THREE.Vector3(), HOLD = .6;
	const holdsOf = (fruits, skin) => {
		const holds = new Map();
		return fruits.map(fruit => {
			if(fruit.lift !== undefined) {
				return null;
			}
			attach.set(fruit.x, fruit.y * skin.tall, fruit.z);
			const key = attach.toArray().join(' ');
			let hold = holds.get(key);
			if(!hold) {
				touch(skin, attach, nearest);
				holds.set(key, hold = { x: nearest.x, y: nearest.y / skin.tall, z: nearest.z, reach: 0, below: 0, wide: 0 });
			}
			let reach = fruit.size[1] / 2 - Math.abs(fruit.drop ?? 0);
			if(!fruit.drop) {
				turn.setFromEuler(euler.set(fruit.tilt ?? 0, fruit.yaw ?? 0, 0)).invert();
				drop.set(hold.x, hold.y * skin.tall, hold.z).sub(attach).applyQuaternion(turn).normalize();
				reach = .5 / Math.hypot(...drop.toArray().map((part, axis) => part / fruit.size[axis]));
			}
			hold.reach = Math.max(hold.reach, reach * HOLD);
			const along = Math.cos(fruit.tilt ?? 0), across = Math.sin(fruit.tilt ?? 0);
			hold.below = Math.max(hold.below, (fruit.drop ?? 0) * along + Math.hypot(fruit.size[1] * along, fruit.size[2] * across) / 2);
			hold.wide = Math.max(hold.wide, Math.abs((fruit.drop ?? 0) * across) + Math.max(fruit.size[0], Math.abs(fruit.size[1] * across) + Math.abs(fruit.size[2] * along)) / 2);
			return hold;
		});
	};

	// Un fruit couché reste sur la planche de son pied : dessiné sur la planche voisine, il y ferait croire à la série. LAID borne, en
	// part du plus petit côté de la part de planche de sa série, sa longueur, qui peut se trouver en travers, et son épaisseur, qui
	// cacherait le pied, moins quand il est seul (alone). Sous un pied bien plus large que la planche, c'est le fruit qui disparait : son
	// épaisseur peut alors atteindre plant, en part de l'emprise. Un pied qui court sur son rang rapetisse sur une série courte : trail et
	// girth bornent la longueur et l'épaisseur de ses fruits en part de ce que la série lui laisse de rang, débord compris (spill), sans quoi
	// ils le cacheraient. Une taille en part du pied (relative) suit le pied, que son espèce borne elle-même (fill, au catalogue)
	const LAID = { length: .9, thickness: .5, alone: .6, plant: .25, trail: .31, girth: .23 };
	const laidOf = fruits => {
		if(fruits.length === 0 || fruits.some(fruit => fruit.lift === undefined || fruit.relative)) {
			return null;
		}
		const largest = value => Math.max(...fruits.map(value));
		return {
			thickness: largest(fruit => fruit.size[0]), length: largest(fruit => Math.max(...fruit.size)), radius: largest(fruit => Math.hypot(fruit.x, fruit.z)),
			share: (fruits.length === 1) ? LAID.alone : LAID.thickness
		};
	};
	const laidGrow = (laid, { x, z }, { d }, grow, spill) => {
		const side = Math.min(x[1] - x[0], z[1] - z[0]), run = x[1] - x[0] + 2 * spill;
		const length = Math.min(side * LAID.length, run * LAID.trail);
		const thickness = Math.min(Math.max(side * laid.share, d * LAID.plant), run * LAID.girth);
		return Math.min(grow, length / laid.length, thickness / laid.thickness);
	};
	// L'angle dont les fruits couchés d'un pied s'écartent du rang : tiré avec celui du pied, dans ce que la planche leur laisse
	const laidTurn = (laid, { z: [from, to] }, { d }, rot, grow) => {
		const room = Math.min(-from, to) - laid.thickness * grow / 2;
		return Math.asin(Math.min(1, Math.max(0, room / (laid.radius * d)))) * (rot / Math.PI - 1);
	};

	// Ramène entre les bords de la planche le centre d'un fruit posé par sa matrice, dans le repère du rang, au milieu s'il n'y tient
	// pas. Il s'étend le long de x et de z de ce que ses trois demi-axes y portent
	const keepOnBed = (elements, { x, z }) => {
		for(let axis = 0; axis <= 2; axis += 2) {
			const [from, to] = (axis === 0) ? x : z, middle = (from + to) / 2;
			const free = Math.max(0, (to - from) / 2 - Math.hypot(elements[axis], elements[axis + 4], elements[axis + 8]) / 2);
			elements[axis + 12] = Math.max(middle - free, Math.min(middle + free, elements[axis + 12]));
		}
	};

	// Rapproche une attache du point du pied qui la tient, jusqu'à reach
	const hug = (attach, nearest, reach) => {
		const away = attach.distanceTo(nearest);
		if(away > reach) {
			attach.sub(nearest).multiplyScalar(reach / away).add(nearest);
		}
	};

	// La place d'un fruit qui pend, vue de son pied : il suit les feuilles au-dessus du passe-pied (spill, crop.models()), jamais jusqu'à la
	// planche voisine, ni dans la série voisine
	const hungRoom = ({ rot, bed: { angle, x, z } }, spill) => ({ cos: Math.cos(rot - angle), sin: Math.sin(rot - angle), x, z: [z[0] - spill, z[1] + spill] });

	// Ramène l'attache d'un fruit qui pend vers le collet jusqu'à ce que ce qu'il étend autour d'elle (wide) tienne dans sa place, et dit
	// si elle a bougé
	const pullIn = (attach, { cos, sin, x, z }, wide) => {
		const share = (at, [from, to]) => {
			const limit = Math.max(0, (at < 0 ? -from : to) - wide);
			return Math.abs(at) > limit ? limit / Math.abs(at) : 1;
		};
		const k = Math.min(share(attach.x * cos + attach.z * sin, x), share(attach.z * cos - attach.x * sin, z));
		attach.x *= k;
		attach.z *= k;
		return k < 1;
	};

	// Un fruit ramené a quitté la feuille qui le tenait : il prend la plus proche de sa nouvelle place, sans en ressortir. Rend faux quand
	// aucune ne l'y touche
	const holdAgain = (attach, plant, model, hung, hold, scale) => {
		const skin = skinOf(model), tall = skin.tall / plant.h;
		touch(skin, position.set(attach.x / plant.d, attach.y * tall, attach.z / plant.d), nearest);
		hug(attach, nearest.set(nearest.x * plant.d, nearest.y / tall, nearest.z * plant.d), hold.reach * scale);
		pullIn(attach, hung, hold.wide * scale);
		return attach.distanceTo(nearest) <= hold.reach * scale / HOLD;
	};

	// L'attache de la touffe qui porte un point du pied, vers laquelle un feuillage qui tombe la rétrécit (crop.js), en part du pied. Sur le
	// bois, le point lui-même : rien n'y bouge. LEAFY est l'écart en deçà duquel un point relevé sur le pied entier est sur son feuillage,
	// qui porte les mêmes triangles : la précision des tableaux
	const leafed = new THREE.Vector3(), LEAFY = 1e-4;
	const tuftAt = (leaves, { x, y, z }) => {
		const { index, attributes: { anchor } } = leaves.geometry, skin = skinOf(leaves);
		const { distance, face } = touch(skin, position.set(x, y * skin.tall, z), leafed);
		return (distance < LEAFY) ? new THREE.Vector3().fromBufferAttribute(anchor, index.getX(face * 3)) : { x, y, z };
	};

	// Les fruits d'un plant et ce qui les tient ne dépendent que de son espèce, de sa graine et de son modèle : tirés une fois, ils
	// resservent à chaque pose, quelle que soit la taille du pied et celle du fruit
	const fruitDraws = new Map();
	const drawFruits = (slug, seed, random, model) => {
		let draws = fruitDraws.get(slug);
		if(!draws) {
			fruitDraws.set(slug, draws = new Map());
		}
		let draw = draws.get(seed);
		if(!draw) {
			const fruits = registry[slug](random(seed));
			draws.set(seed, draw = { fruits, laid: laidOf(fruits), holds: [], shape: null });
		}
		if(model && draw.shape !== model.geometry) {
			draw.shape = model.geometry;
			draw.holds = holdsOf(draw.fruits, skinOf(model));
		}
		return draw;
	};

	// Plants traités entre deux points de reprise de la pose étalée
	const FRUIT_CHUNK = 16;

	// La pose en générateur : elle rend la main tous les FRUIT_CHUNK plants pendant le calcul des matrices, puis entre deux
	// formes pendant l'écriture des pools, jamais au milieu d'une forme, qui se dessinerait alors à moitié refaite. Le résultat,
	// { pools, count, triangles }, est la valeur de retour.
	// plants : [{ slug, seed, x, y, z, d, h, adult, rot, fruit, ripeness, leaf, bed }] dans le repère de parent, fruit la taille des fruits du
	// jour (1 par défaut), ripeness la part de leur couleur mûre, de 0 à 1 (1 par défaut), que seules lisent les espèces d'UNRIPE, leaf la
	// taille du feuillage d'un ligneux qui perd ses feuilles (1 par défaut) : ses fruits suivent celles qui les tiennent.
	// adult : { d, h }, la taille du pied qui a fini de grandir, d et h par défaut : la place d'un fruit s'y juge, à sa taille mûre,
	// et il la garde du nouage à la récolte. Jugée au jour le jour, elle passerait d'une feuille à l'autre, et le fruit disparaitrait le jour
	// où il ne tient plus dans la part de sa série.
	// bed : { angle, x, z }, l'angle du rang autour de y et les bords de la planche, [du, au] en mètres depuis le pied, x le
	// long du rang et z en travers ; sans lui, un fruit couché garde sa taille et tourne avec son pied, et un fruit qui pend reste où
	// son pied le porte, même au-dessus d'une autre série. Avec lui, celui qui en sortirait revient vers le collet, et ne se pose pas
	// quand aucune feuille ne l'y tient.
	// models : slug → modèle du pied tel que crop.models() le rend, celui que la scène dessine ; sans lui, un fruit reste à la
	// place que dit le registre. grow grossit chaque fruit dont la taille est en mètres autour de son point d'attache, sans toucher à
	// la forme ; un fruit dont la taille suit le pied (relative) n'en reçoit rien. La chute sous l'attache et la levée
	// au-dessus du sol suivent l'échelle du fruit : un fruit pendu reste pendu et un fruit couché reste posé.
	// La place d'un fruit est une fraction du pied, sa taille des mètres : le pied grandit sans lui, il grossit sans le pied, et un
	// modèle repris change de forme sous lui. Son attache se rapproche donc du point du pied le plus proche, jusqu'à le toucher à sa
	// taille du jour, puis remonte de ce que le fruit aurait sous terre : sur une planche étroite, un pied bas porte un fruit plus long
	// que son attache n'est haute, et le fruit se pose sur sa pointe
	function* placePass(parent, material, shapes, plants, pools = new Map(), random, { grow = 1, models } = {}) {

		for(const name of shapes.keys()) {
			// Les tableaux se remplissent par leur compteur et ne sont jamais vidés : vidés par length, ils rendraient leur
			// mémoire à chaque pose
			if(!fruitRows.has(name)) {
				fruitRows.set(name, { matrices: [], colors: [], count: 0 });
			}
			fruitRows.get(name).count = 0;
		}

		let done = 0;
		for(const plant of plants) {
			if(!registry[plant.slug]) {
				continue;
			}
			if(++done % FRUIT_CHUNK === 0) {
				yield;
			}
			const model = models?.get(plant.slug), { fruits, laid, holds } = drawFruits(plant.slug, plant.seed, random, model);
			const bed = (laid === null) ? null : plant.bed ?? null;
			const hung = (laid === null && plant.bed && model && model.spill !== Infinity) ? hungRoom(plant, model.spill) : null;
			const adult = plant.adult ?? plant;
			const green = (plant.ripeness ?? 1) < 1 ? UNRIPE[plant.slug] ?? null : null;
			const full = (bed === null) ? grow : laidGrow(laid, bed, adult, grow, model?.aligned ? model.spill : Infinity);
			const aside = (bed === null) ? 0 : laidTurn(laid, bed, adult, plant.rot, full);
			// Ce que le pied du jour a de sa taille adulte
			today.set(plant.d / adult.d, plant.h / adult.h, plant.d / adult.d);
			plantMatrix.compose(position.set(plant.x, plant.y, plant.z), turn.setFromAxisAngle(up, (bed === null) ? plant.rot : bed.angle), scaling.set(1, 1, 1));
			for(let i = 0; i < fruits.length; i++) {
				// Le tirage gardé porte encore ce qui tenait les fruits à une pose précédente, faite avec un modèle
				const fruit = fruits[i], hold = model ? holds[i] : null;
				// Un fruit donne sa taille en mètres, que grow grossit, ou en part de l'emprise du pied (relative), déjà grossie
				const scale = (fruit.relative ? plant.d : full) * (plant.fruit ?? 1);
				euler.set(fruit.tilt ?? 0, (fruit.yaw ?? 0) + aside, 0);
				turn.setFromEuler(euler);
				// Un fruit posé au sol garde son centre à une demi-épaisseur au-dessus du sol, quel que soit le plant
				attach.set(fruit.x * plant.d, (fruit.lift === undefined) ? fruit.y * plant.h : fruit.lift * scale, fruit.z * plant.d);
				if(bed !== null) {
					attach.applyAxisAngle(up, aside);
				}
				if(hold) {
					const ripe = fruit.relative ? adult.d : full;
					attach.set(fruit.x * adult.d, fruit.y * adult.h, fruit.z * adult.d);
					nearest.set(hold.x * adult.d, hold.y * adult.h, hold.z * adult.d);
					hug(attach, nearest, hold.reach * ripe);
					// Un fruit que rien ne tient dans la part de sa série ne se pose pas
					const pulled = (hung !== null && pullIn(attach, hung, hold.wide * ripe));
					if(pulled && !holdAgain(attach, adult, model, hung, hold, ripe)) {
						continue;
					}
					// À l'automne, le point qui le tient suit sa touffe. Celle d'un fruit ramené change avec la planche et la taille du pied : elle ne
					// se garde pas avec le tirage
					if(plant.leaf < 1) {
						const { x, y, z } = pulled ? tuftAt(model.leaves, { x: nearest.x / adult.d, y: nearest.y / adult.h, z: nearest.z / adult.d }) : hold.tuft ??= tuftAt(model.leaves, hold);
						nearest.lerp(position.set(x * adult.d, y * adult.h, z * adult.d), 1 - plant.leaf);
					}
					// Le fruit du jour, plus petit, se rapproche de la feuille qui le tient
					hug(attach.multiply(today), nearest.multiply(today), hold.reach * scale);
					if(hung !== null) {
						pullIn(attach, hung, hold.wide * scale);
					}
					attach.y = Math.max(attach.y, hold.below * scale);
				}
				drop.set(0, -(fruit.drop ?? 0) * scale, 0).applyQuaternion(turn);
				fruitMatrix.compose(position.copy(attach).add(drop), turn, scaling.fromArray(fruit.size).multiplyScalar(scale));
				if(bed !== null) {
					keepOnBed(fruitMatrix.elements, bed);
				}
				const rows = fruitRows.get(fruit.shape), at = rows.count++;
				placed.multiplyMatrices(plantMatrix, fruitMatrix);
				for(let k = 0; k < 16; k++) {
					rows.matrices[at * 16 + k] = placed.elements[k];
				}
				rows.colors[at] = (green === null) ? fruit.color : turning(green, fruit.color, plant.ripeness);
			}
		}

		let count = 0, triangles = 0;
		const color = new THREE.Color();
		for(const name of shapes.keys()) {
			const { matrices, colors, count: length } = fruitRows.get(name);
			let pool = pools.get(name);
			if(length === 0 && !pool) {
				continue;
			}
			yield;
			if(!pool || pool.capacity < length) {
				if(pool) {
					parent.remove(pool.mesh);
					pool.mesh.dispose();
				}
				const capacity = Math.max(64, Math.ceil(length * 1.3));
				const mesh = new THREE.InstancedMesh(shapes.get(name), shapeMaterial(material, shapes.get(name)), capacity);
				// La couleur d'instance n'existe qu'après une première écriture
				mesh.setColorAt(0, color.set('#ffffff'));
				mesh.castShadow = true;
				// Les instances débordent la sphère de la forme, qui ne borne qu'un fruit à l'origine
				mesh.frustumCulled = false;
				parent.add(mesh);
				pool = { mesh, capacity };
				pools.set(name, pool);
			}
			for(let i = 0; i < length; i++) {
				pool.mesh.setMatrixAt(i, placed.fromArray(matrices, i * 16));
				pool.mesh.setColorAt(i, color.set(colors[i]));
			}
			pool.mesh.count = length;
			pool.mesh.visible = length > 0;
			pool.mesh.instanceMatrix.needsUpdate = true;
			pool.mesh.instanceColor.needsUpdate = true;
			count += length;
			triangles += length * geometry.triangles(shapes.get(name));
		}

		return { pools, count, triangles };

	}

	return {

		// slug → random => [{ shape, color, x, y, z, size, relative, tilt, yaw, drop, lift }], les fruits d'un plant dans son repère
		registry,

		underground,

		// Une Map nom → géométrie, une par forme : un appel de dessin par forme à la pose. light prend la variante légère des
		// formes qui en ont une (LIGHT), sous le même nom
		shapes: ({ light = false } = {}) => new Map(Object.entries(light ? { ...SHAPES, ...LIGHT } : SHAPES).map(([name, make]) => [name, make()])),

		// Ce qui se cueille d'une espèce, une entrée du catalogue, null pour une culture qui n'y est pas : sa forme, sa largeur et sa
		// longueur en mètres, `lying` quand elle se couche, et `painted` quand la forme porte ses propres couleurs. Le premier fruit du
		// registre, sinon l'organe récolté
		picked(entry) {

			const { slug = null, family = null } = entry ?? {};
			const fruit = registry[slug]?.(() => .5)[0];

			if(fruit !== undefined) {
				const { shape, size: [width, length], color, tilt = 0 } = fruit;
				// Un fruit long se couche, et la fraise, qui l'est déjà sur la terre : debout, elle ne montre que sa collerette. Des
				// cylindres côte à côte ne feraient qu'une plaque
				return { shape: (shape === 'cylindre') ? 'long' : shape, size: [width, length], lying: length > width * LONG || tilt > .8, painted: color === '#ffffff' };
			}

			// Une espèce dérivée, la carotte violette de la carotte, se cueille comme celle dont elle prend la forme
			const stick = STICKS[slug?.split('~')[0]];

			if(stick !== undefined) {
				return { shape: 'long', size: stick, lying: true, painted: false };
			}

			const size = HEADS[family] ?? BUNCH;

			return { shape: (HEADS[family] === undefined) ? 'bunch' : 'round', size: [size, size], lying: false, painted: false };

		},

		// Un tas de `piece`, ce que rend picked() avec sa couleur, qui couvre `long` mètres le long de x sur `wide`, posé à y = 0 et bombé
		// de `crown` : une géométrie de `most` triangles au plus, à couleurs de sommet. La forme de la culture quand le tas entier y tient,
		// et y compte `least` pièces, sinon une pièce plus simple de la même couleur, et des pièces plus grosses plutôt que des trous.
		// `share` n'en pose qu'une part. `userData.tint` est la couleur moyenne du tas
		heap({ shape, size: [width, length], lying, painted, color }, { long, wide, most, least = 1, crown = 0, share = 1 }) {

			const reach = lying ? length : width;
			const layout = size => [Math.max(1, Math.round(long / (reach * size))), Math.max(1, Math.round(wide / (width * size)))];
			const fits = (top, [columns, rows]) => columns * rows * geometry.triangles(top) <= most;

			let top = topOf(shape, lying), grid = layout(1);
			const plain = new THREE.Color(painted ? '#ffffff' : color), mean = plain.clone().multiply(new THREE.Color(...top.userData.shade));
			let tint = plain;

			if((fits(top, grid) && grid[0] * grid[1] >= least) === false) {
				tint = mean;
				top = topOf((GRAINS[shape] !== undefined) ? shape : ((length > width * LONG) ? 'long' : 'round'), lying);
				let size = 1;
				for(; grid[0] * grid[1] < least; size *= .95) {
					grid = layout(size);
				}
				for(; fits(top, grid) === false; size *= 1.05) {
					grid = layout(size);
				}
			}

			const [columns, rows] = grid, count = columns * rows;
			// Une pièce remplit sa case dans ses proportions, et déborde un peu sur ses voisines
			const grow = Math.min(long / columns / reach, wide / rows / width) * 1.1;
			const height = lying ? width : length;
			const cells = Array.from({ length: count }, (_, i) => i).sort((i, j) => scatter(i + 7) - scatter(j + 7)).slice(0, Math.max(1, Math.round(count * share)));

			const pieces = cells.map(i => {

				const u = (i % columns + .5) / columns * 2 - 1, v = (Math.floor(i / columns) + .5) / rows * 2 - 1;
				const piece = top.clone();

				piece.scale(reach * grow, height * grow, width * grow).rotateY((scatter(i) - .5) * (lying ? .3 : 6))
					.translate(u * long / 2, crown * (1 - u * u) * (1 - v * v / 2), v * wide / 2);

				const { color: paint } = piece.attributes, shade = .9 + scatter(i * 3 + 1) * .2;

				for(let k = 0; k < paint.count; k++) {
					paint.setXYZ(k, paint.getX(k) * tint.r * shade, paint.getY(k) * tint.g * shade, paint.getZ(k) * tint.b * shade);
				}

				return piece;

			});

			const heap = new THREE.BufferGeometry();

			for(const attribute of ['position', 'normal', 'color']) {
				heap.setAttribute(attribute, new THREE.Float32BufferAttribute(pieces.flatMap(piece => [...piece.attributes[attribute].array]), 3));
			}

			heap.userData.tint = mean;

			return heap;

		},

		material: ({ gradientMap }) => new THREE.MeshToonMaterial({ gradientMap, vertexColors: true }),

		placePass,

		// La même pose, d'une traite
		place(parent, material, shapes, plants, pools = new Map(), random, options = {}) {

			const pass = placePass(parent, material, shapes, plants, pools, random, options);

			let step = pass.next();
			while(!step.done) {
				step = pass.next();
			}

			return step.value;

		},

		// Une espèce récoltée entière (racine, pomme, bulbe, tubercule) quitte la planche à sa récolte. Une espèce récoltée sur
		// pied y reste entière jusqu'à la fin de sa série : un ligneux, une vivace, une fleur ou un couvert en parterre, celle
		// dont on prélève des feuilles, des tiges ou des fruits que son modèle ne sépare pas (standing, au catalogue), et celle
		// qui porte des fruits distincts du pied. entry est une entrée du catalogue, cycle celui de la série, ou celui de
		// l'espèce quand la série en associe plusieurs
		harvestedWhole(entry, cycle) {

			if(woody(entry) || cycle === 'perennial' || entry.parterre || entry.standing) {
				return false;
			}

			const base = entry.slug.split('~')[0];

			return underground.has(base) || !(entry.fruitModule || registry[entry.slug] || registry[base]);

		}

	};

}

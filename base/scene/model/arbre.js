// L'arbre du décor, celui du bourg de la scène comptable, ramené à l'emprise des arbres de la scène.
// Un tronc sombre et court sous une couronne à facettes, dont la silhouette seule dit l'essence : plusieurs masses fondues pour le
// feuillu, ici, étages de branches tombantes pour le sapin (arbre.sapin.js). Le feuillage est une seule peau, partagée en deux
// verts d'après l'orientation de ses faces : la lumière dessus, l'ombre dessous. Il s'appelle « feuillage », pour que la scène le
// teinte à la saison et retire l'hiver celui des feuillus ; la charpente nue garde alors la largeur de la couronne.
// La variante appelle build() avec son essence, parce que la cuisson n'en passe aucune. options : essence ('rond', 'sapin'),
// graine (un entier, qui fait la forme), taille (la couronne d'un feuillu fait `taille` mètres de large, celle d'un sapin
// 0,64 × `taille`).
// GRAINES : les formes que la cuisson tire en plus du modèle, celles des feuillus du bourg du prototype (bourg3d-plan,
// monde.js, forêt 1 + n, bouquets 100 + n, pré 80 + i), que le plan de production pioche aussi.
export const GRAINES = [2, 4, 6, 8, 11, 12, 14, 23, 26, 29, 30, 32, 36, 38, 42, 47, 48, 49, 50, 52, 53, 54, 55, 56, 57, 58, 80, 82, 85, 87, 90, 157, 158, 159, 162];

export function build(THREE, helpers, options = {}) {
	const { P, facets, collector, measure } = helpers;
	const { parts, add } = collector();
	// Le rang d'une essence entre dans sa suite : celui du peuplier, qui a son propre modèle, reste réservé
	const ESSENCES = ['rond', 'peuplier', 'sapin'];
	const essence = options.essence ?? 'rond';
	// La taille de chaque essence à l'échelle 1 du décor du prototype : la scène n'a plus qu'à en varier l'échelle
	const taille = options.taille ?? { rond: 3.6, sapin: 5 }[essence];

	// Suite déterministe (mulberry32) : la même graine rend le même arbre, et deux essences de même graine ne tirent pas les mêmes valeurs
	const suite = seed => () => {
		seed = (seed + 0x6D2B79F5) >>> 0;
		let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
		t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
		return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
	};
	const state = (Math.imul((options.graine ?? 1) | 0, 2654435761) + ESSENCES.indexOf(essence) * 40503) >>> 0;
	const random = suite(state), woodRandom = suite((state ^ 0x9E3779B9) >>> 0);
	const between = (a, b) => a + (b - a) * random();
	// La charpente tire d'une suite à elle : retoucher un rameau ne change pas la couronne d'une graine
	const wood = (a, b) => a + (b - a) * woodRandom();
	const salt = between(0, 50);
	// Bosse de -1 à 1 tirée de la position : les sommets qu'un icosaèdre non indexé duplique reçoivent la même, d'où une peau sans fente
	const bump = (v, shift = 0) => {
		const r = n => Math.round(n * 500) / 500;
		const s = Math.sin(r(v.x) * 127.1 + r(v.y) * 311.7 + r(v.z) * 74.7 + salt + shift) * 43758.5453;
		return (s - Math.floor(s)) * 2 - 1;
	};
	// Les faces tournées vers le sol ou à l'opposé du soleil passent au vert sombre, sous le seuil de l'essence
	const SUN = new THREE.Vector3(-.3, .9, .2).normalize();
	const foliage = (list, threshold) => {
		const light = [], shade = [];
		for(const [a, b, c] of list) {
			const normal = b.clone().sub(a).cross(c.clone().sub(a)).normalize();
			(normal.dot(SUN) < threshold ? shade : light).push(...a.toArray(), ...b.toArray(), ...c.toArray());
		}
		for(const [positions, color] of [[light, P.feuille], [shade, P.feuilleSombre]]) {
			if(positions.length === 0) {
				continue;
			}
			const g = new THREE.BufferGeometry();
			g.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
			add(facets(g), color, 'feuillage');
		}
	};
	// Tronc sans fonds (le pied est au sol, la tête dans le feuillage), penché vers (leanX, leanZ) à son sommet. Il se fait en
	// prismes empilés, un par rayon de la liste, chacun une pièce : la scène suit l'axe de l'arbre d'une pièce à l'autre
	const leanX = between(-.22, .22), leanZ = between(-.22, .22);
	const trunk = (rings, sides) => {
		const height = rings.at(-1)[0], turn = between(0, 1);
		for(let i = 1; i < rings.length; i++) {
			const [[y0, r0], [y1, r1]] = [rings[i - 1], rings[i]];
			const g = new THREE.CylinderGeometry(r1, r0, y1 - y0, sides, 1, true).rotateY(turn).translate(0, (y0 + y1) / 2, 0).toNonIndexed();
			const position = g.attributes.position;
			for(let k = 0; k < position.count; k++) {
				const at = position.getY(k) / height;
				position.setX(k, position.getX(k) + leanX * at);
				position.setZ(k, position.getZ(k) + leanZ * at);
			}
			add(facets(g), P.boisSombre);
		}
	};
	// Point de l'axe du tronc à la hauteur y
	const axis = (y, height) => new THREE.Vector3(leanX * y / height, y, leanZ * y / height);
	// Une branche à trois pans sans fonds, d'un seul tenant le long de ses points, qui finit en pointe. Le rameau est d'un bois plus
	// clair, qui détache le bout de la silhouette sur le pré
	const TWIG = '#8a6444';
	const limb = (points, radii, color = P.boisSombre) => {
		const rings = points.slice(0, -1).map((point, i) => {
			const along = points[i + 1].clone().sub(points[Math.max(0, i - 1)]).normalize();
			const u = new THREE.Vector3(along.z, 0, -along.x).normalize(), w = along.clone().cross(u);
			return [0, 1, 2].map(k => point.clone().addScaledVector(u, Math.cos(k * Math.PI * 2 / 3) * radii[i]).addScaledVector(w, Math.sin(k * Math.PI * 2 / 3) * radii[i]));
		});
		const list = [];
		for(const k of [0, 1, 2]) {
			const next = (k + 1) % 3;
			for(let i = 1; i < rings.length; i++) {
				list.push(rings[i - 1][k], rings[i - 1][next], rings[i][next], rings[i - 1][k], rings[i][next], rings[i][k]);
			}
			list.push(rings.at(-1)[k], rings.at(-1)[next], points.at(-1));
		}
		const g = new THREE.BufferGeometry();
		g.setAttribute('position', new THREE.Float32BufferAttribute(list.flatMap(v => v.toArray()), 3));
		add(facets(g), color);
	};
	const polar = (azimuth, rise, reach) => new THREE.Vector3(Math.cos(azimuth) * Math.cos(rise), Math.sin(rise), Math.sin(azimuth) * Math.cos(rise)).multiplyScalar(reach);

	// Largeur de couronne à laquelle l'essence est dessinée ci-dessous, et celle que `taille` lui demande
	let drawn = 4.2, wanted = taille;
	if(essence === 'rond') {
		// Une couronne de masses fondues autour d'un coeur : l'épaule, qui déborde d'un côté, quatre qui font le tour à des hauteurs
		// inégales, et deux qui font la cime. La peau est un icosaèdre tendu sur leur enveloppe, d'une seule épaisseur
		const center = axis(3.95, 3.2);
		trunk([[0, .5], [.55, .33], [3.2, .24]], 7);
		const spin = between(0, Math.PI * 2), tilt = between(-.4, .4);
		const azimuth = between(0, Math.PI * 2), rise = between(.12, .45), shoulder = between(1.06, 1.22);
		const lobes = [[polar(azimuth, rise, 1.28), shoulder]];
		for(let i = 1; i < 5; i++) {
			lobes.push([polar(azimuth + (i + between(-.2, .2)) * Math.PI * .4, i % 2 === 0 ? between(.1, .35) : between(-.4, -.12), between(.97, 1.11)), between(.97, 1.1)]);
		}
		const crest = azimuth + between(1.6, 4.6);
		lobes.push([polar(crest, between(1, 1.25), 1.2), between(.98, 1.1)], [polar(crest + between(2.4, 3.8), between(.75, .95), 1.02), between(.95, 1.05)]);
		const core = 1.42;
		// La distance du coeur à la peau dans une direction, lobe par lobe : le plus loin de ceux qu'elle traverse
		const reaches = direction => lobes.map(([at, r]) => {
			const along = at.dot(direction), inside = r * r - at.lengthSq() + along * along;
			return inside < 0 ? 0 : along + Math.sqrt(inside);
		}).sort((a, b) => b - a);
		const reach = direction => Math.max(core, reaches(direction)[0]);
		// Un sommet proche du creux entre deux masses y glisse : le pli se lit d'une arête, au lieu de passer au milieu des facettes
		const settle = direction => {
			const gap = d => { const [a, b] = reaches(d); return a - Math.max(b, core); };
			const x = new THREE.Vector3(direction.y, -direction.x, 0).normalize(), y = direction.clone().cross(x), at = direction.clone();
			for(let i = 0; i < 6; i++) {
				const here = gap(at), dx = (gap(at.clone().addScaledVector(x, .02).normalize()) - here) / .02, dy = (gap(at.clone().addScaledVector(y, .02).normalize()) - here) / .02;
				const slope = dx * dx + dy * dy;
				if(slope < .01) {
					break;
				}
				at.addScaledVector(x, -here * dx / slope).addScaledVector(y, -here * dy / slope).normalize();
			}
			return at.distanceTo(direction) < .17 && gap(at) < .05 ? at : null;
		};
		const ball = new THREE.IcosahedronGeometry(1, 2).rotateY(spin).rotateX(tilt).attributes.position, skin = [];
		for(let i = 0; i < ball.count; i++) {
			const direction = new THREE.Vector3().fromBufferAttribute(ball, i), k = bump(direction), fold = settle(direction.normalize());
			skin.push(fold === null ? direction.multiplyScalar(reach(direction) * (1.04 + .035 * k)).add(center) : fold.multiplyScalar(reach(fold) * .97).add(center));
		}
		foliage(Array.from({ length: skin.length / 3 }, (_, i) => skin.slice(i * 3, i * 3 + 3)), .3);
		// Cinq charpentières en couronne et une flèche, parties du haut du tronc, chacune vers une masse : nu, l'arbre garde l'épaule et
		// la largeur de sa couronne d'été. Chacune se coude, puis file en pointe et porte ses rameaux de part et d'autre, à des hauteurs
		// différentes. Tout finit sous la peau : l'été, rien ne la perce
		const under = (point, part) => {
			const out = point.clone().sub(center), length = out.length(), most = reach(out.normalize()) * part;
			return out.multiplyScalar(Math.min(length, most)).add(center);
		};
		for(const [at] of [lobes[5], ...lobes.slice(0, 5)]) {
			const leader = at === lobes[5][0], heading = at.clone().normalize(), side = new THREE.Vector3(heading.z, 0, -heading.x).normalize();
			const from = leader ? axis(3.2, 3.2) : axis(wood(2.4, 2.95), 3.2);
			const elbow = at.clone().multiplyScalar(leader ? .3 : .55).addScaledVector(side, wood(-.22, .22)).add(center);
			elbow.y -= leader ? 0 : .42;
			const tip = under(heading.clone().addScaledVector(side, wood(-.15, .15)).add(new THREE.Vector3(0, .25, 0)).multiplyScalar(4).add(center), .9);
			limb([from, elbow, tip], [.2, .125]);
			const along = tip.clone().sub(elbow).normalize(), first = wood(0, 1) < .5 ? -1 : 1;
			for(let i = 0; i < (leader ? 4 : 6); i++) {
				// Le premier rameau part d'avant le coude, les autres s'échelonnent vers la pointe
				const start = i === 0 && leader === false ? from.clone().lerp(elbow, .7) : elbow.clone().lerp(tip, wood(.02, .1) + i * .13 + (leader && i > 1 ? .2 : 0));
				const out = along.clone().addScaledVector(side, (i % 2 === 0 ? first : -first) * wood(.55, 1)).add(new THREE.Vector3(0, wood(.1, .55), 0)).normalize();
				limb([start, under(start.clone().addScaledVector(out, wood(1.05, 1.45) * (1 - i * .07)), .9)], [.075], TWIG);
			}
		}
	}
	else {
		// Quatre étages en étoile, cinq branches qui retombent et cinq creux chacun, le dessous sombre : c'est le cran entre deux étages
		// qui fait le sapin, un cône lisse serait un cyprès. Deux fois plus haut que large
		trunk([[0, .3], [2, .22]], 5);
		const foot = axis(1.3, 2);
		const tiers = [[1.45, 2, 2.35], [2.95, 1.62, 2.25], [4.4, 1.2, 2.05], [5.65, .78, 2.05]];
		let turn = between(0, Math.PI * 2);
		const list = [];
		for(const [y0, r, h] of tiers) {
			const x = foot.x + between(-.08, .08), z = foot.z + between(-.08, .08), top = new THREE.Vector3(x, y0 + h, z), under = new THREE.Vector3(x, y0 + .32 * r, z), rim = [];
			for(let k = 0; k < 10; k++) {
				const tip = k % 2 === 0, a = turn + (k + between(-.18, .18)) * Math.PI / 5, out = r * (tip ? between(.96, 1.12) : between(.62, .7));
				rim.push(new THREE.Vector3(x + Math.cos(a) * out, y0 + (tip ? between(-.14, .02) * r : between(.2, .28) * r), z + Math.sin(a) * out));
			}
			for(let k = 0; k < 10; k++) {
				const a = rim[k], b = rim[(k + 1) % 10];
				list.push([top, b, a], [under, a, b]);
			}
			turn += Math.PI / 5 + between(-.2, .2);
		}
		foliage(list, .47);
		drawn = 4.3;
		wanted = taille * .64;
	}

	const scale = wanted / drawn;
	for(const part of parts) {
		part.geometry.scale(scale, scale, scale);
	}
	const { d, h } = measure(parts);
	return { d, h, aligned: false, parts, anchors: { cime: [0, h, 0] } };
}

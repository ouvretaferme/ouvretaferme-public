/**
 * Le hérisson de la scène du plan, qui longe les haies et les bandes fleuries. Il vit dans `MapSceneFauna`, dont il emprunte le
 * tirage, le cadre, le décor relu et le grossissement : ce qu'il fait suit comme les oiseaux l'horloge des images, et seule sa
 * saison lit la semaine montrée.
 *
 * Il tient dans un fichier à part parce que le bourg de la comptabilité monte la faune sans hérisson (`hedgehog: false`) : il ne
 * charge que les oiseaux.
 *
 * Il trotte sur ses quatre pattes, que `MapSceneGait` pose l'une après l'autre : un demi-tour se prend en marchant, et une patte
 * au sol n'en bouge pas.
 */
class MapSceneHedgehog {

	// Il hiberne de la semaine 45 à la semaine 12
	static WEEKS = [13, 44];

	// Il s'arrête REST secondes entre deux trottes, à TROT mètres par seconde de sa taille réelle. Il longe la haie à ASIDE mètres de
	// sa taille réelle de son bord, et se juge tous les STEP mètres
	static REST = [5, 15];
	static ASIDE = .35;
	static STEP = 1;
	static TROT = .3;

	// Ses demi-tours, du plus aisé au plus serré, en mètres de sa taille réelle : le rayon, le côté où il se tourne, 1 à l'opposé de la
	// haie et -1 vers elle, et ce qu'il laisse de dégagé autour de lui. Il prend le premier où rien ne le gêne. Le dernier tourne
	// presque sur place, dans ce que `reach()` lui garde de libre à chaque arrêt : au bout d'une planche, il repart toujours. Sa route
	// se trace par pas de GRAIN mètres
	static BENDS = [[.15, 1, MapSceneFauna.ROOM], [.1, 1, MapSceneFauna.ROOM], [.1, -1, MapSceneFauna.ROOM], [.04, 1, 0]];
	static GRAIN = .025;

	// Ses pattes, dans l'ordre où elles se lèvent, et la part de foulée où chacune le fait : il trotte, les deux pattes d'une
	// diagonale presque ensemble. STRIDE est sa foulée et LIFT la hauteur où il porte une patte, en mètres de sa taille réelle
	static FEET = [['patte-arriere-g', 0], ['patte-avant-d', .06], ['patte-arriere-d', .5], ['patte-avant-g', .56]];
	static STRIDE = .11;
	static DUTY = .58;
	static RAMP = .75;
	static LIFT = .014;

	// En marche il se dresse de RISE mètres sur ses pattes, que ses piquants cachent à l'arrêt, et se dandine de SWAY radians
	static RISE = .022;
	static SWAY = .06;

	constructor(fauna, figure, size) {

		const H = MapSceneHedgehog;

		this.fauna = fauna;
		this.figure = figure;
		this.size = size;
		this.scale = 0;
		this.faint = false;
		this.e = null;
		this.side = 1;
		this.aside = 0;
		this.path = null;
		this.s = 0;
		this.goal = 0;
		this.at = { x: 0, n: 0 };
		this.heading = 0;
		this.rest = 0;

		// Le point de sa ligne où il en est, dont un demi-tour l'écarte
		this.rail = { x: 0, n: 0, dx: 1, dn: 0 };

		// La trotte en cours et son âge en secondes, puis la pose et le pied que chaque image y lit
		this.walk = null;
		this.age = 0;
		this.stepping = false;
		this.pose = { x: 0, z: 0, turn: 0 };
		this.paw = { x: 0, z: 0, turn: 0, air: 0, swing: 0 };

		// Une patte est d'une pièce : une matrice la penche de la hanche au pied, au lieu de la faire tourner, ce qui garde sa plante à
		// plat au sol
		this.legs = H.FEET.map(([name]) => {
			const { position } = figure.bones[name];
			figure.bones[name].matrixAutoUpdate = false;
			figure.bones[name].updateMatrix();
			return { matrix: figure.bones[name].matrix, x: position.x, y: position.y, z: position.z };
		});

	}

	/**
	 * La ligne qui longe `line` à `distance` mètres, à sa gauche ou à sa droite selon le signe. Dans un coude le point s'écarte pour
	 * que les deux côtés restent à distance, du double au plus dans un coude serré.
	 */
	static beside(line, distance) {

		const G = ScenePlanGeometry;

		const normals = line.slice(1).map((b, i) => {
			const d = G.norm(G.sub(b, line[i]));
			return { x: -d.n, n: d.x };
		});

		return line.map((p, i) => {

			const before = normals[Math.max(0, i - 1)];
			const middle = G.norm(G.add(before, normals[Math.min(normals.length - 1, i)]));

			return G.add(p, G.mul(middle, distance / Math.max(.5, G.dot(middle, before))));

		});

	}

	// Le point d'une ligne à `s` mètres de son début et sa direction, écrits dans `out` : la trotte le lit à chaque image
	static along(path, s, out) {

		let left = s;

		for(let i = 1; i < path.length; i++) {

			const dx = path[i].x - path[i - 1].x;
			const dn = path[i].n - path[i - 1].n;
			const length = Math.hypot(dx, dn);

			if(length > 0 && (left <= length || i === path.length - 1)) {

				const k = Math.min(1, left / length);

				out.x = path[i - 1].x + dx * k;
				out.n = path[i - 1].n + dn * k;
				out.dx = dx / length;
				out.dn = dn / length;

				return;

			}

			left -= length;

		}

	}

	// L'abscisse du point d'une ligne le plus proche de `p`, et sa distance
	static project(path, p) {

		const G = ScenePlanGeometry;
		let best = { s: 0, distance: Infinity };
		let s = 0;

		for(let i = 1; i < path.length; i++) {

			const d = G.sub(path[i], path[i - 1]);
			const length = G.length(d);
			const k = (length > 0) ? Math.max(0, Math.min(1, G.dot(G.sub(p, path[i - 1]), d) / (length * length))) : 0;
			const distance = G.length(G.sub(p, G.lerp(path[i - 1], path[i], k)));

			if(distance < best.distance) {
				best = { s: s + k * length, distance };
			}

			s += length;

		}

		return best;

	}

	static lengthOf(path) {
		return path.slice(1).reduce((total, p, i) => total + ScenePlanGeometry.length(ScenePlanGeometry.sub(p, path[i])), 0);
	}

	/**
	 * La ligne qu'il longe déjà, relue dans le décor du moment, et son abscisse sur elle. `null` s'il n'en longe aucune, ou si
	 * elle a bougé, s'est masquée ou a disparu.
	 */
	held(lines) {

		const H = MapSceneHedgehog;

		if(this.path === null) {
			return null;
		}

		const line = lines.find(line => line.e === this.e);

		if(line === undefined) {
			return null;
		}

		// La ligne se compare à l'écart où il la longeait, puis se rend à celui de son grossissement du moment : un zoom qui l'a
		// grossi depuis l'écarte de sa haie sans la lui faire perdre
		if(H.project(H.beside(line.line, this.side * (line.half + this.aside)), this.rail).distance >= MapSceneFauna.SAME) {
			return null;
		}

		const path = H.beside(line.line, this.side * (line.half + H.ASIDE * this.scale));

		return { e: this.e, side: this.side, path, s: H.project(path, this.rail).s };

	}

	/**
	 * Une place le long d'une haie ou d'une bande fleurie : dans le cadre, tirée parmi les plus proches du point regardé, et quand
	 * le cadre n'en offre aucune la plus proche de tout le plan ; du côté de la caméra d'abord, où la haie ne le cache pas, de
	 * l'autre sinon. Une ligne longue déborde du cadre : elle se sonde en cinq points.
	 */
	settle(lines, blocks, pick, camera, controls) {

		const G = ScenePlanGeometry;
		const H = MapSceneHedgehog;

		const toCamera = { x: camera.position.x - controls.target.x, n: controls.target.z - camera.position.z };

		for(const [framed, facing] of [[true, 1], [true, -1], [false, 1], [false, -1]]) {

			const found = [];

			for(const { e, line, half } of lines) {

				const d = G.sub(line[line.length - 1], line[0]);
				const side = facing * ((G.dot({ x: -d.n, n: d.x }, toCamera) >= 0) ? 1 : -1);
				const path = H.beside(line, side * (half + H.ASIDE * this.scale));
				const total = H.lengthOf(path);

				for(let i = 0; i < 5; i++) {

					const s = total * (.1 + .8 * i / 4);
					const p = { x: 0, n: 0, dx: 1, dn: 0 };
					H.along(path, s, p);

					if((framed === false || this.fauna.seen(p)) && this.fauna.free(p, blocks, MapSceneFauna.ROOM * this.scale)) {
						found.push({ e, side, path, s, p });
					}

				}

			}

			if(found.length > 0) {
				const near = this.fauna.nearest(found, place => place.p, controls);
				return near[framed ? Math.floor(pick * near.length) : 0];
			}

		}

		return null;

	}

	/**
	 * La décision à la fin d'un arrêt : il repart le long de sa ligne, jusqu'où elle reste libre et dans le cadre. Sorti du cadre,
	 * il y reparait si une place s'y offre, passe à la ligne la plus proche du point regardé si ce n'est plus la sienne, et trotte
	 * sinon où il est. Sa ligne perdue, il en prend une autre, et disparait si le plan n'en a aucune. Comme pour un oiseau, une
	 * décision consomme le même nombre de tirages quoi qu'elle trouve.
	 */
	decide(camera, controls) {

		const H = MapSceneHedgehog;
		const fauna = this.fauna;

		fauna.look(camera);

		const { lines } = fauna.habitat();
		const blocks = (lines.length > 0) ? fauna.blocks() : [];
		const rest = fauna.delay(H.REST);
		const share = fauna.random();
		const pick = fauna.random();

		const held = this.held(lines);
		let place = held;

		if(place === null) {
			place = this.settle(lines, blocks, pick, camera, controls);
		} else if(fauna.seen(this.at) === false) {

			const other = this.settle(lines, blocks, pick, camera, controls);

			// Hors du cadre, il ne quitte sa place que pour y rentrer ou pour une ligne plus proche du point regardé : le long de
			// la sienne, il trotte
			if(other !== null && (fauna.seen(other.p) || other.e !== place.e)) {
				place = other;
			}

		}

		if(place === null) {
			this.path = null;
			this.rest = MapSceneFauna.RETRY;
			return;
		}

		H.along(place.path, place.s, this.rail);

		// Une place neuve se prend avant de choisir où aller : rentré dans le cadre, c'est de là qu'il ne doit plus en sortir
		if(place !== held) {
			this.at.x = this.rail.x;
			this.at.n = this.rail.n;
		}

		this.e = place.e;
		this.side = place.side;
		this.path = place.path;
		this.aside = H.ASIDE * this.scale;
		this.s = place.s;
		this.rest = rest;

		// Il va vers le point tiré, et vers un bout de sa ligne puis l'autre si ce point ne le fait pas avancer d'un pas, pris ou trop
		// proche, ou s'il ne peut pas se tourner vers lui : un arrêt ne se prolonge que s'il est cerné
		const total = H.lengthOf(this.path);
		const goal = share * total;
		let points = null;
		let stuck = false;

		for(const aim of [goal, (goal > this.s) ? 0 : total, (goal > this.s) ? total : 0]) {

			this.goal = this.reach(blocks, aim);

			const way = Math.sign(this.goal - this.s);

			// À une place neuve, il est déjà tourné vers où il va
			if(place !== held) {
				this.heading = Math.atan2(this.rail.dn * (way || 1), this.rail.dx * (way || 1));
			}

			if(way !== 0) {
				points = this.route(way, blocks);
				stuck = (points === null);
			}

			if(points !== null) {
				break;
			}

		}

		if(points === null) {

			this.goal = this.s;

			// Sans la place de se retourner, il lâche sa ligne : la décision suivante lui en cherche une autre
			if(stuck) {
				this.e = null;
			}

			return;

		}

		this.age = 0;
		this.walk = new MapSceneGait({
			points,
			length: (points.length - 1) * H.GRAIN * this.scale,
			feet: H.FEET.map(([, off], index) => [this.legs[index].x, this.legs[index].z, off]),
			stride: H.STRIDE * this.scale,
			pace: H.TROT / H.STRIDE,
			duty: H.DUTY,
			ramp: H.RAMP
		});

	}

	/**
	 * La route d'une trotte, de sa pose du moment à son but : il rejoint sa ligne en marchant, sans jamais tourner plus court que son
	 * rayon, demi-tour compris. `null` si rien ne le laisse se retourner.
	 */
	route(way, blocks) {

		const H = MapSceneHedgehog;
		const grain = H.GRAIN * this.scale;
		const rail = { x: 0, n: 0, dx: 1, dn: 0 };
		const framed = this.fauna.seen(this.at);

		// Au-delà, il tournerait autour de son but sans l'atteindre
		const limit = Math.ceil((Math.abs(this.goal - this.s) + 3 * this.scale) / grain);

		for(const [bend, hand, room] of H.BENDS) {

			const radius = bend * this.scale;
			// La haie est à droite de la ligne quand il la longe du côté positif : il s'en écarte par la gauche dans un sens, par la droite
			// dans l'autre
			const turning = -hand * way * this.side;
			const points = [{ x: this.at.x, z: -this.at.n, turn: this.heading }];
			let { x, n } = this.at;
			let turn = this.heading;
			let s = this.s;
			let free = true;

			while((this.goal - s) * way > 0 && free && points.length <= limit) {

				H.along(this.path, s, rail);

				const dx = rail.dx * way;
				const dn = rail.dn * way;
				const ahead = Math.atan2(dn, dx);
				const off = (n - rail.n) * dx - (x - rail.x) * dn;
				const lead = (x - rail.x) * dx + (n - rail.n) * dn;
				const toward = ahead - Math.atan(off / (2 * radius)) - turn;
				const gap = Math.atan2(Math.sin(toward), Math.cos(toward));

				// Dos à sa route, les deux côtés se valent : il se tourne du côté voulu
				const veer = (Math.abs(gap) > 2) ? turning * Math.abs(gap) : gap;
				const change = Math.max(-1, Math.min(1, veer / .7)) * grain / radius;

				x += Math.cos(turn + change / 2) * grain;
				n += Math.sin(turn + change / 2) * grain;
				turn += change;

				// Dans un coude, il fait plus ou moins de chemin que sa ligne : ce qu'il a d'avance sur elle s'y rattrape peu à peu
				s += way * (grain * Math.cos(turn - ahead) + lead * .2);

				points.push({ x, z: -n, turn });

				// Sa ligne est libre jusqu'au but (`reach()`) : seul un écart se juge, et dans le cadre s'il y est déjà
				if(Math.abs(off) >= MapSceneFauna.SAME || (s - this.s) * way < 0) {
					const p = { x, n };
					free = ((framed === false || this.fauna.seen(p)) && this.fauna.free(p, blocks, room * this.scale));
				}

			}

			if(free && points.length <= limit) {
				return points;
			}

		}

		return null;

	}

	// Jusqu'où il avance vers `goal` le long de sa ligne : le dernier pas libre, et dans le cadre s'il y est déjà
	reach(blocks, goal) {

		const H = MapSceneHedgehog;
		const way = Math.sign(goal - this.s);
		const probe = { x: 0, n: 0, dx: 1, dn: 0 };

		const framed = this.fauna.seen(this.at);
		let reached = this.s;

		for(let s = this.s + way * H.STEP; way !== 0 && (goal - s) * way >= 0; s += way * H.STEP) {

			H.along(this.path, s, probe);

			if((framed && this.fauna.seen(probe) === false) || this.fauna.free(probe, blocks, MapSceneFauna.ROOM * this.scale) === false) {
				break;
			}

			reached = s;

		}

		return reached;

	}

	trot(dt, seconds, week, camera, controls) {

		const H = MapSceneHedgehog;
		const { root, bones } = this.figure;

		if(week < H.WEEKS[0] || week > H.WEEKS[1]) {
			this.path = null;
			this.walk = null;
			this.rest = 0;
			root.visible = false;
			return;
		}

		if(this.walk !== null) {

			this.age += dt;
			this.walk.body(this.age, this.pose);

			this.at.x = this.pose.x;
			this.at.n = -this.pose.z;
			this.heading = this.pose.turn;

			if(this.age >= this.walk.duration) {
				this.walk = null;
				this.s = this.goal;
				H.along(this.path, this.s, this.rail);
			}

		} else {

			this.rest -= dt;

			if(this.rest <= 0) {
				this.decide(camera, controls);
			}

		}

		root.visible = (this.path !== null && this.faint === false);

		if(root.visible === false) {
			return;
		}

		const drive = (this.walk === null) ? 0 : MapScene.smooth(0, 1, this.walk.drive(this.age));
		const beat = 2 * Math.PI * this.age * H.TROT / H.STRIDE;

		root.position.set(this.at.x, this.fauna.geometry.height(this.at.x, this.at.n) + (H.RISE + .003 * Math.sin(2 * beat)) * drive * this.scale, -this.at.n);
		root.rotation.set(0, this.heading, 0);
		root.scale.setScalar(this.scale);

		// En marche il se dandine, à l'arrêt il flaire
		bones.corps.rotation.x = Math.sin(beat) * H.SWAY * drive;
		bones.tete.rotation.y = Math.sin(seconds * 2.1) * .3 * (1 - drive);
		bones.tete.rotation.z = Math.sin(seconds * 3.3) * .12 * (1 - drive);

		// Hors du cadre, ses pattes restent où elles sont ; arrêté, elles ne se replacent qu'une fois
		if((this.walk === null) ? this.stepping : this.fauna.near(root.position, camera)) {
			this.stand();
			this.stepping = (this.walk !== null);
		}

	}

	/**
	 * Place les pattes de l'image : chacune va de sa hanche, que porte le corps, à son pied, que tient le sol ou qu'elle porte vers
	 * l'empreinte suivante.
	 */
	stand() {

		const H = MapSceneHedgehog;
		const { position } = this.figure.root;
		const { paw, scale } = this;
		const cos = Math.cos(this.heading);
		const sin = Math.sin(this.heading);

		for(let index = 0; index < this.legs.length; index++) {

			const { matrix, x, y, z } = this.legs[index];

			let alongX = 0;
			let up = 0;
			let alongZ = 0;
			let turn = 0;

			if(this.walk !== null) {

				this.walk.foot(index, this.age, scale, paw);

				const dx = (paw.x - position.x) / scale;
				const dz = (paw.z - position.z) / scale;

				alongX = dx * cos - dz * sin - x;
				alongZ = dx * sin + dz * cos - z;
				up = (this.fauna.geometry.height(paw.x, -paw.z) - position.y) / scale + H.LIFT * paw.air;
				turn = paw.turn - this.heading;

			}

			// La hanche est à `y` du sol : ce que le pied s'écarte se répartit le long de la patte, de rien à la hanche à tout au sol
			matrix.set(
				Math.cos(turn), -alongX / y, Math.sin(turn), x,
				0, 1 - up / y, 0, y,
				-Math.sin(turn), -alongZ / y, Math.cos(turn), z,
				0, 0, 0, 1
			);

		}

	}

}

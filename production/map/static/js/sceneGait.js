/**
 * La marche d'un animal, à deux ou à quatre pattes. Les empreintes sont posées d'abord, d'après la route : chaque patte attend sur
 * la sienne jusqu'à ce qu'elle se lève, et le corps avance au-dessus. Une patte à l'appui ne glisse donc pas, en virage compris, et
 * une bête ne tourne qu'en marchant.
 *
 * Tout se lit à un âge, en secondes depuis le départ, sans rien retenir d'une image à l'autre : le hérisson et les poules du plan
 * (`MapSceneHedgehog`, `MapSceneHens`) comptent leur âge en images, les poules du bourg (`TownAnimals`) à l'horloge de la page. Une
 * marche se construit à la décision qui la lance ; ensuite, une image n'alloue rien.
 *
 * Le temps se compte en foulées, au rythme constant `pace` : une foulée est le cycle complet d'une patte. La bête part et s'arrête
 * en allongeant puis en raccourcissant ses pas, sur `ramp` foulées, et ses dernières empreintes sont celles de sa pose d'arrivée.
 */
class MapSceneGait {

	/**
	 * `points` est la route, en mètres de la scène : des poses `{ x, z, turn }` à intervalle égal, `turn` étant le `rotation.y` de la
	 * bête, et `length` sa longueur. `feet` place chaque pied au repos dans le modèle, en mètres du modèle, avec la part de foulée où
	 * il se lève : `[x, z, off]`. `stride` est la foulée voulue, que l'arrondi à un nombre entier de pas ajuste, `pace` le nombre de
	 * foulées par seconde, `duty` la part de la foulée qu'un pied passe à l'appui.
	 */
	constructor({ points, length, feet, stride, pace, duty, ramp }) {

		this.points = points;
		this.length = length;
		this.feet = feet;
		this.pace = pace;
		this.duty = duty;
		this.ramp = ramp;

		// Le dernier pied levé se pose à la fin du dernier pas
		const tail = Math.max(...feet.map(([, , off]) => off)) - duty;

		this.steps = Math.max(Math.ceil(2 * ramp - tail), Math.round(length / stride + ramp - tail));
		this.span = this.steps + tail;
		this.stride = length / (this.span - ramp);
		this.duration = this.span / pace;

		this.scratch = { x: 0, z: 0, turn: 0 };

	}

	// Une course de 0 à 1 qui part et finit sans vitesse
	static reach(k) {

		const t = Math.max(0, Math.min(1, k));

		return t * t * t * (t * (6 * t - 15) + 10);

	}

	// Ce que la bête a parcouru de sa route après `a` foulées, en mètres
	covered(a) {

		const { ramp, span, stride } = this;

		if(a <= 0) {
			return 0;
		}

		if(a < ramp) {
			return stride * a * a / (2 * ramp);
		}

		if(a <= span - ramp) {
			return stride * (a - ramp / 2);
		}

		const left = Math.max(0, span - a);

		return this.length - stride * left * left / (2 * ramp);

	}

	// Son allure à l'âge `age`, de 0 à l'arrêt à 1 en pleine marche
	drive(age) {

		const a = age * this.pace;

		return Math.max(0, Math.min(1, a / this.ramp, (this.span - a) / this.ramp));

	}

	// La pose du corps à l'âge `age`
	body(age, out) {
		this.place(this.covered(age * this.pace), out);
	}

	// La pose à `s` mètres du départ
	place(s, out) {

		const { points, length } = this;
		const at = (length > 0) ? Math.max(0, Math.min(1, s / length)) * (points.length - 1) : 0;
		const i = Math.min(points.length - 2, Math.floor(at));
		const k = at - i;
		const from = points[i];
		const to = points[i + 1];

		out.x = from.x + (to.x - from.x) * k;
		out.z = from.z + (to.z - from.z) * k;
		out.turn = from.turn + (to.turn - from.turn) * k;

	}

	// L'empreinte `k` d'un pied : là où il est sous le corps au milieu de son appui, la première et la dernière sous la bête arrêtée
	print(foot, k, scale, out) {

		const [x, z, off] = foot;

		if(k <= 0) {
			this.place(0, out);
		} else if(k >= this.steps) {
			this.place(this.length, out);
		} else {
			this.place(this.covered(off + k - this.duty / 2), out);
		}

		const cos = Math.cos(out.turn);
		const sin = Math.sin(out.turn);

		out.x += (x * cos + z * sin) * scale;
		out.z += (z * cos - x * sin) * scale;

	}

	/**
	 * Le pied `index` à l'âge `age`, pour une bête grossie de `scale` : sa place dans la scène et son cap, puis `air`, sa part de vol,
	 * de 0 à l'appui à 1 au plus haut, et `swing`, où il en est de ce vol.
	 */
	foot(index, age, scale, out) {

		const foot = this.feet[index];
		const since = age * this.pace - foot[2];
		const k = Math.floor(since);
		const share = (since - k) / (1 - this.duty);

		out.air = 0;
		out.swing = 0;

		if(k < 0 || k >= this.steps) {
			this.print(foot, (k < 0) ? 0 : this.steps, scale, out);
			return;
		}

		this.print(foot, k + 1, scale, out);

		if(share >= 1) {
			return;
		}

		const from = this.scratch;
		this.print(foot, k, scale, from);

		// Il quitte son empreinte et touche la suivante sans vitesse
		const left = 1 - MapSceneGait.reach(share);

		out.x += (from.x - out.x) * left;
		out.z += (from.z - out.z) * left;
		out.turn += (from.turn - out.turn) * left;
		out.air = Math.sin(Math.PI * share);
		out.swing = share;

	}

}

/**
 * Les pattes de la poule (`base/scene/model/poule.js`), pour celles du plan (`MapSceneHens`) comme pour celles du bourg (`TownAnimals`) :
 * la route d'une marche, et le pli de chaque patte de la hanche à l'empreinte que `MapSceneGait` lui donne. Un os est ce qui porte une
 * `position` et une `rotation` de three, dans le repère du modèle : un groupe au bourg, un simple objet sur le plan.
 */
class MapSceneHen {

	// Le blanc du plumage dans la cuisson, que chaque poule remplace par le sien
	static PLUMAGE = 'f6f3ea';

	// De combien un pied levé laisse pendre ses doigts, en radians par mètre de hauteur : ils ne descendent pas jusqu'au sol
	static TOES = 3;

	// La longueur de ses doigts de devant, en mètres du modèle : au bout de sa foulée, la patte tendue, le pied roule sur eux et la
	// cheville se lève
	static TIP = .15;

	// Les deux pattes d'une poule d'après ses os, la gauche d'abord
	static legs(bones) {
		return ['g', 'd'].map(side => MapSceneHen.limb(bones['cuisse-'+ side], bones['tarse-'+ side], bones['pied-'+ side]));
	}

	// Ses pieds pour `MapSceneGait` : la gauche se lève d'abord, la droite une demi-foulée après
	static feet(legs) {
		return legs.map(({ ankle }, index) => [ankle.x, ankle.z, index / 2]);
	}

	/**
	 * Une patte articulée, relevée sur le modèle : ses trois pièces, la hanche, le jarret et la cheville au repos, et la longueur de
	 * la cuisse et du tarse. `paw` et `flat` placent la cheville autour du bout des doigts, à plat : sa distance et son angle.
	 */
	static limb(thigh, shank, foot) {

		const hip = thigh.position.clone();
		const hock = shank.position.clone();
		const ankle = foot.position.clone();

		// La patte se penche de côté d'abord, puis se plie dans son plan ; le pied garde son cap et laisse pendre ses doigts
		thigh.rotation.order = 'ZXY';
		shank.rotation.order = 'ZXY';
		foot.rotation.order = 'YXZ';

		return {
			thigh, shank, foot, hip, hock, ankle,
			upper: hip.distanceTo(hock), lower: hock.distanceTo(ankle), slant: Math.atan2(hock.z - ankle.z, hock.y - ankle.y),
			paw: Math.hypot(MapSceneHen.TIP, ankle.y), flat: Math.atan2(ankle.y, -MapSceneHen.TIP)
		};

	}

	/**
	 * La route qui enchaine les tronçons `[longueur, courbure]` depuis la pose `{ x, z, turn }`, en mètres et en radians par mètre, par
	 * points à intervalle égal, au contrat de `MapSceneGait`. Le cap arrondit l'entrée et la sortie de chaque virage.
	 */
	static trace(from, stretches) {

		const length = stretches.reduce((sum, [stretch]) => sum + stretch, 0);
		const count = Math.ceil(length / .05);

		const points = Array.from({ length: count + 1 }, (_, index) => MapSceneHen.along(from, stretches, length * index / count));

		const turns = points.map(({ turn }) => turn);

		for(const [index, point] of points.entries()) {
			const reach = Math.min(5, index, count - index);
			point.turn = turns.slice(index - reach, index + reach + 1).reduce((sum, turn) => sum + turn, 0) / (2 * reach + 1);
		}

		return { points, length };

	}

	// La pose à `left` mètres du départ d'une telle route
	static along({ x, z, turn }, stretches, left) {

		for(const [stretch, bend] of stretches) {

			const run = Math.min(left, stretch);
			const change = run * bend;
			const chord = (Math.abs(change) > 1e-6) ? 2 * Math.sin(change / 2) / bend : run;

			x += chord * Math.sin(turn + change / 2);
			z += chord * Math.cos(turn + change / 2);
			turn += change;
			left -= run;

		}

		return { x, z, turn };

	}

	/**
	 * Pose le pied d'une patte là où `claw` le dit dans la scène, sous un corps en `stance`, à l'échelle `scale` : le corps est à `height`
	 * au-dessus du sol du pied et penché de `lean` vers l'avant, et le pied se lève de `lift`, en mètres du modèle.
	 */
	static step(leg, claw, stance, scale, height, lean, lift) {

		const cos = Math.cos(stance.turn);
		const sin = Math.sin(stance.turn);
		const dx = (claw.x - stance.x) / scale;
		const dz = (claw.z - stance.z) / scale;

		// La cheville dans le repère du corps penché
		const up = leg.ankle.y + lift - height;
		const ahead = dx * sin + dz * cos;

		MapSceneHen.reach(leg, dx * cos - dz * sin, up * Math.cos(lean) + ahead * Math.sin(lean), ahead * Math.cos(lean) - up * Math.sin(lean), claw.turn - stance.turn, lean, MapSceneHen.TOES * lift);

	}

	/**
	 * Pose la cheville d'une patte en `[x, y, z]` du modèle, le pied tourné de `turn` et ses doigts tombant de `droop`, sous un corps
	 * penché de `lean` : la cuisse et le tarse se plient pour la joindre, le jarret vers l'arrière. Trop loin pour la patte tendue, la
	 * cheville se lève et vient vers la hanche : le pied roule sur le bout de ses doigts, qui ne bouge pas.
	 */
	static reach({ thigh, shank, foot, hip, upper, lower, slant, paw, flat }, x, y, z, turn, lean, droop) {

		const cos = Math.cos(turn);
		const sin = Math.sin(turn);
		const length = upper + lower;

		// Le bout des doigts vu de la hanche, dans le plan du pied, puis l'angle dont la cheville tourne autour de lui
		const off = (x - hip.x) * cos - (z - hip.z) * sin;
		const tipAhead = (x - hip.x) * sin + (z - hip.z) * cos - paw * Math.cos(flat + lean);
		const tipUp = y - hip.y - paw * Math.sin(flat + lean);
		const far = Math.sqrt(tipAhead * tipAhead + tipUp * tipUp);
		const taut = Math.acos(Math.max(-1, Math.min(1, (far * far + paw * paw + off * off - length * length) / (2 * far * paw))));
		const roll = Math.max(0, flat + lean - Math.atan2(-tipUp, -tipAhead) - taut);
		const ankle = flat + lean - roll;

		// La cheville, vue de la hanche
		const along = tipAhead + paw * Math.cos(ankle);
		const aside = off * cos + along * sin;
		const ahead = along * cos - off * sin;
		const below = -tipUp - paw * Math.sin(ankle);

		const drop = Math.sqrt(aside * aside + below * below);
		const tilt = Math.atan2(aside, below);
		const span = Math.min(length, Math.sqrt(drop * drop + ahead * ahead));

		const open = Math.acos(Math.max(-1, Math.min(1, (upper * upper + span * span - lower * lower) / (2 * upper * span))));
		const swing = Math.atan2(-ahead, drop) + open;
		const hockY = -upper * Math.cos(swing);
		const hockZ = -upper * Math.sin(swing);

		thigh.rotation.set(swing, 0, tilt);
		shank.position.set(hip.x - Math.sin(tilt) * hockY, hip.y + Math.cos(tilt) * hockY, hip.z + hockZ);
		shank.rotation.set(Math.atan2(hockZ - ahead, hockY + drop) - slant, 0, tilt);
		foot.position.set(hip.x + aside, hip.y - below, hip.z + ahead);
		foot.rotation.set(droop + roll - lean, turn, 0);

	}

}

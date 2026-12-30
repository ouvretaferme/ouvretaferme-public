/**
 * Les animaux du bourg, qui l'animent sans rien dire des comptes : une grenouille au bord d'une mare, trois poules qui
 * picorent, deux corbeaux posés sur un épouvantail et, d'avril à septembre, trois hirondelles qui parcourent tout le décor, bourg
 * et champ. Cliquée, la grenouille plonge, comme quand on clique sur la mare ; les poules s'égaillent et reviennent, les corbeaux
 * font un tour et se reposent. Les hirondelles ne répondent à aucun clic. Le saut du cochon appartient au cochon (`TownPiggyBank.jump()`).
 *
 * Chacun a sa place sur le plateau, à l'écart des lieux, de leurs sentiers et des rues, celle du sud comprise, qui n'existe
 * qu'avec l'étalage (`TownRoads.PARTS`), sauf deux qui suivent le champ, posé à l'ouest du bourg : avec un plan, les
 * poules picorent sur la prairie, au pied du hangar du bourg (`TownField.HANGAR`) ; sans plan, l'épouvantail se tient sur
 * le champ dessiné. Un geste suit l'horloge de la page, que `TownScene.frame()` passe à chaque image : un clic l'arme, et
 * la première image qui suit le date. Sous `prefers-reduced-motion`, les animaux restent posés et un clic ne les fait
 * pas bouger. Les hirondelles ne se montrent pas, car immobiles en plein ciel elles se liraient comme un défaut.
 *
 * Leurs matières sont celles du cache du bourg, rendues avec lui, et leurs géométries sont dans la scène, que
 * `TownScene.close()` parcourt pour les rendre : ils n'ont rien à libérer eux-mêmes.
 */
class TownAnimals {

	// Leur taille, plus grande que celle des gens, à laquelle ils ne se liraient pas à l'ouverture
	static SCALE = 1.8;

	// Ce que la scène lit dans les modèles du bourg, par modèle : les os qu'elle fait tourner et les ancres où elle pose. Un
	// nom que la cuisson ne porte pas fait lever la page, l'ancre au dessin du bourg, l'os à chaque image : PlaceSentinel le
	// tient avant
	static NAMES = {
		poule: { bones: ['tete', 'cuisse-g', 'cuisse-d', 'tarse-g', 'tarse-d', 'pied-g', 'pied-d'], anchors: [] },
		epouvantail: { bones: [], anchors: ['brasG', 'brasD'] },
		corbeau: { bones: ['tete', 'aile-g', 'aile-d'], anchors: [] },
		hirondelle: { bones: ['aile-g', 'aile-d'], anchors: [] }
	};

	// La mare, modèle de la paire commune : sa place `[x, z]` sur le plateau et son cap, en mètres et en radians, puis l'angle,
	// depuis son centre, de la berge où se tient la grenouille, celle du sud-est, à l'écart des roseaux, et sa taille, celle
	// d'un lieu plus que d'un animal, à laquelle son emprise tient entre les chemins
	static POND = { model: 'mare', at: [23, 62], turn: 0, bank: 1, scale: 1.5 };

	// Le plongeon : le bond jusqu'au milieu de la mare, le temps sous l'eau, le bond qui la ramène sur la berge puis les petits
	// sauts qui la retournent vers l'eau, en secondes. Un bond monte de LEAP mètres et coupe la surface aux WATER de son trajet,
	// du côté du milieu : ce qui reste se fait sous l'eau
	static DIVE = [.7, 2.2, .8, .7];
	static LEAP = 2.2;
	static WATER = .9;

	// Les petits sauts : leur nombre et leur hauteur, en mètres
	static HOPS = [2, .35];

	// Les poules : le centre de leur groupe sans plan, sur le plateau, puis avec un plan, au pied du flanc ouest du hangar du
	// bourg (POS-39), à 3,2 m de lui et aux 55 centièmes de sa longueur depuis le fond, comme dans la maquette, et pour
	// chacune son écart à ce centre, son cap et la couleur de son plumage. Le centre avec un plan s'écrit en écart au centre
	// du hangar, comme l'épouvantail sur le champ dessiné. Toutes se tiennent à l'est du centre : l'allée de la première colonne
	// du nord, où les pousseurs passent avec leur brouette, longe ce centre à 0,8 m à l'ouest. Le pousseur qui se retourne au bout
	// de cette allée balaie 3,13 m autour de lui, et les 4 m de terre qu'elle laisse au hangar ne permettent pas de l'éviter
	// partout : celle du milieu se tient au sud du centre, à 0 au détecteur sur onze structures le 2026-11-02, et un plan neuf peut l'atteindre
	// Les deux derniers nombres sont le côté où elle se tourne au bout de sa fuite, puis en rejoignant sa place, 1 quand son cap augmente
	// et -1 quand il diminue : ceux qui la gardent entre l'allée et le hangar
	static HENS = {
		at: [-12, 52],
		hangar: [-10.88, 1.31],
		hens: [[.9, 5.6, 1.2, '#f6f3ea', [-1, 1]], [.7, 2.2, -.5, '#e2b74e', [1, 1]], [1.2, -5.2, 2.6, '#b9553a', [1, -1]]]
	};

	// La fuite : jusqu'où chacune s'éloigne de sa place, demi-tour compris, en mètres, le temps qu'elle guette avant de revenir, en
	// secondes, et le rayon de ses virages, en mètres, en courant puis au pas
	static FLEE_REACH = 3.2;
	static FLEE_WATCH = .45;
	static FLEE_BENDS = [.9, .42];

	// Comment elle court et comment elle marche. Pour `MapSceneGait`, sa foulée en mètres, son nombre de foulées par seconde, la part
	// d'appui et les foulées de départ et d'arrêt ; puis, en mètres et en radians de sa taille réelle, de combien le corps s'abaisse
	// sur les pattes, monte et descend à chaque pas, se penche, et la hauteur où un pied se lève. En course le corps retombe sur le pied
	// qui porte, au pas il passe au-dessus : `bob` change de signe
	static RUN = { stride: 1.35, pace: 3.2, duty: .42, ramp: 1, sink: .05, bob: -.02, lean: .14, lift: .11, neck: .3, nod: 0 };
	static WALK = { stride: .85, pace: 1.9, duty: .62, ramp: .75, sink: .028, bob: .008, lean: .03, lift: .07, neck: 0, nod: .1 };

	// L'épouvantail : sa place `[x, z]` avec un plan, sans plan sa place en mètres du champ dessiné, celle de
	// l'épouvantail de ce champ dans la maquette (`scenettes.js`), puis son cap avec un plan, celui que la maquette lui
	// donne sur l'herbe (POC scenettes.js:141), et sans plan, celui de la pièce de son champ dessiné (POC champ.js:71)
	static SCARECROW = { at: [-14, -46], drawn: [-11.5, -9.25], turn: .15, drawnTurn: .35 };

	// Le balancement de l'épouvantail du champ dessiné au vent, celui de la maquette (`saisons.js`) : son angle, en radians,
	// et son rythme, en radians par seconde
	static SWAY = .06;
	static SWAY_PACE = 2.2;

	// Le tour des corbeaux : sa durée, en secondes, son rayon et sa hauteur au-dessus du perchoir, en mètres, et leur taille au
	// plus haut du vol, pour se lire de loin, de 80 % plus grande que posés, comme dans la maquette (`scenettes.js`)
	static FLIGHT = 5;
	static FLIGHT_REACH = 5.5;
	static FLIGHT_HEIGHT = 4.5;
	static FLIGHT_SCALE = TownAnimals.SCALE * 1.8;

	// Un corbeau posé rabat ses ailes le long du dos : `aile-g` balaie vers l'arrière puis retombe, en radians, et `aile-d`
	// prend l'inverse. C'est la pose de la référence du modèle (`corbeau-pose.png`)
	static FOLDED = [1.36, -.21];

	// Les hirondelles volent comme celles du plan (`MapSceneFlight`), dans l'emprise du décor rentrée de `inset` mètres. Ce qu'un
	// montant élève plus haut que leur bande, un tas ou une pièce lancée, se traverse comme un nuage (décidé le 2026-11-05). Leur
	// taille, pour se lire de si haut, ne suit pas celle des animaux posés
	static SWALLOWS = { inset: 20, scale: 1.91 };

	/**
	 * La part d'un geste à l'âge `age`, en secondes : elle monte de 0 à 1 en `rise`, tient, puis redescend jusqu'à 0 en `fall`,
	 * pour finir à `length`.
	 */
	static bump(age, length, rise, fall) {
		return (age < 0 || age > length) ? 0 : Math.min(MapScene.smooth(0, rise, age), MapScene.smooth(0, fall, length - age));
	}

	// Le centre du groupe des poules, selon que le bourg montre le champ dessiné ou non
	static getHens(drawnField) {

		const [x, z] = TownAnimals.HENS.hangar;

		return drawnField ? TownAnimals.HENS.at : [TownField.HANGAR.at[0] + x, TownField.HANGAR.at[1] + z];

	}

	// La place de l'épouvantail, selon que le bourg montre le champ dessiné ou non
	static getScarecrow(drawnField) {

		const [x, z] = TownAnimals.SCARECROW.drawn;

		return drawnField ? [TownField.PLACE[0] + x, TownField.PLACE[1] + z] : TownAnimals.SCARECROW.at;

	}

	// Le cap de l'épouvantail, selon que le bourg montre le champ dessiné ou non
	static getScarecrowTurn(drawnField) {
		return drawnField ? TownAnimals.SCARECROW.drawnTurn : TownAnimals.SCARECROW.turn;
	}

	/**
	 * `build` monte un modèle de la paire du bourg, `material` rend la matière d'une couleur, `drawnField` dit si le
	 * bourg montre le champ dessiné, `field` porte les coins `[x, y, z]` du champ, celui du plan ou le champ dessiné, que
	 * les hirondelles parcourent avec le plateau, `moving` dit si les animaux bougent (faux sous `prefers-reduced-motion`).
	 */
	constructor(THREE, { build, material, drawnField, field, moving }) {

		this.THREE = THREE;
		this.build = build;
		this.material = material;
		this.moving = moving;

		this.root = new THREE.Group();
		this.targets = [];

		// La durée de chaque geste, l'instant où il a commencé, en secondes de l'horloge de la page, et ceux qu'un clic vient
		// d'armer
		this.lengths = { dive: TownAnimals.DIVE.reduce((sum, length) => sum + length, 0), flee: 0, flight: TownAnimals.FLIGHT };
		this.started = { dive: -Infinity, flee: -Infinity, flight: -Infinity };
		this.armed = new Set();

		const [hensX, hensZ] = TownAnimals.getHens(drawnField);

		this.hensAt = [hensX, hensZ];
		this.hens = TownAnimals.HENS.hens.map(([x, z, turn, plumage, hands], index) => {

			const hen = this.pose('poule', hensX + x, hensZ + z, turn, color => (color === MapSceneHen.PLUMAGE) ? plumage : color);
			this.target(hen.root, 'flee');

			// Le cap d'abord : en course, elle se penche devant elle
			hen.root.rotation.order = 'YXZ';

			return { ...hen, legs: MapSceneHen.legs(hen.bones), x: hensX + x, z: hensZ + z, turn, hands, phase: index * 2.1, out: null, back: null, fleeing: false };

		});

		// La pose et le pied que chaque image d'une fuite lit
		this.stance = { x: 0, z: 0, turn: 0 };
		this.claw = { x: 0, z: 0, turn: 0, air: 0, swing: 0 };

		const scarecrow = this.pose('epouvantail', ...TownAnimals.getScarecrow(drawnField), TownAnimals.getScarecrowTurn(drawnField));
		this.target(scarecrow.root, 'flight');

		scarecrow.root.updateMatrixWorld(true);

		// Sans plan, il est celui du champ dessiné, que le vent balance sur son pied autour de l'axe Z du champ, comme la
		// maquette (`saisons.js`) : le cap d'abord, le balancement ensuite. Avec un plan, la maquette le plante sur l'herbe et
		// il ne bouge pas. Les corbeaux gardent leur perchoir, posé avant tout balancement, comme dans la maquette
		this.scarecrow = drawnField ? scarecrow.root : null;

		if(this.scarecrow !== null) {
			this.scarecrow.rotation.order = 'ZYX';
		}

		this.crows = TownAnimals.NAMES.epouvantail.anchors.map((anchor, index) => {

			const perch = scarecrow.root.localToWorld(new THREE.Vector3(...scarecrow.anchors[anchor]));
			// Leur cap ne suit pas celui de l'épouvantail, comme dans la maquette (POC scenettes.js:147)
			const turn = .5 - index;
			const crow = this.pose('corbeau', perch.x, perch.z, turn);

			this.target(crow.root, 'flight');

			return { ...crow, perch, turn, phase: index * 1.7, way: (index === 0) ? 1 : -1 };

		});

		this.swallows = [0, 1, 2].map(() => {

			const swallow = this.pose('hirondelle', 0, 0, 0, color => color, false);
			swallow.root.scale.setScalar(TownAnimals.SWALLOWS.scale);

			return swallow;

		});

		this.flight = new MapSceneFlight(THREE, this.swallows, TownAnimals.getRange(field));

		this.pond = null;
		this.frog = null;

		this.update(0, null);

	}

	/**
	 * Pose la mare, dont le modèle est dans la paire commune, qui n'arrive qu'après la première image, puis la grenouille sur sa
	 * berge : sans sa mare, elle n'aurait pas où plonger. Jusque-là, ni l'une ni l'autre ne se clique.
	 */
	mount(sceneBuildModel, pair) {

		if(Object.hasOwn(pair.index.models, TownAnimals.POND.model) === false) {
			return;
		}

		const { at: [x, z], turn, bank } = TownAnimals.POND;

		const pond = TownAnimals.assemble(this.THREE, this.material, sceneBuildModel(this.THREE, pair, TownAnimals.POND.model), color => color, true);

		pond.root.scale.setScalar(TownAnimals.POND.scale);
		pond.root.position.set(x, 0, z);
		pond.root.rotation.y = turn;
		pond.root.updateMatrixWorld(true);

		this.root.add(pond.root);
		this.target(pond.root, 'dive');

		// La berge, à un sixième de rayon au-delà du bord de l'eau, où la grenouille tient sans y tremper
		const box = new this.THREE.Box3().setFromObject(pond.root);
		const middle = box.getCenter(new this.THREE.Vector3()).setY(0);
		const radius = box.getSize(new this.THREE.Vector3()).multiplyScalar(.58);

		const frog = this.pose('grenouille', middle.x + radius.x * Math.cos(bank), middle.z + radius.z * Math.sin(bank), 0);

		// Le museau vers l'eau : le cap d'abord, puis le plongeon penche la grenouille dans son propre repère
		frog.root.rotation.order = 'YXZ';
		frog.root.rotation.y = Math.atan2(middle.x - frog.root.position.x, middle.z - frog.root.position.z);

		this.target(frog.root, 'dive');

		this.pond = pond;
		this.frog = { ...frog, bank: frog.root.position.clone(), middle, turn: frog.root.rotation.y };

	}

	/**
	 * Ce que le clic de la scène lit, à côté des lieux : chaque animal qui répond, et la mare.
	 */
	getTargets() {
		return this.targets;
	}

	/**
	 * Les animaux à l'instant `now` de l'horloge de la page, en millisecondes, et au jour montré `date` ('AAAA-MM-JJ', null
	 * avant la première image), celui que `TownSeason` a calculé pour cette image.
	 */
	update(now, date) {

		const seconds = now / 1000;

		// Un clic n'arme pas un geste qui n'a pas fini de se jouer
		for(const gesture of this.armed) {
			if(seconds - this.started[gesture] > this.lengths[gesture]) {

				this.started[gesture] = seconds;

				if(gesture === 'flee') {
					this.scatter();
				}

			}
		}

		this.armed.clear();

		this.updateHens(seconds);
		this.updateCrows(seconds);

		if(this.scarecrow !== null) {
			this.scarecrow.rotation.z = this.moving ? TownAnimals.SWAY * Math.sin(seconds * TownAnimals.SWAY_PACE) : 0;
		}

		this.updateSwallows(seconds, date);

		if(this.frog !== null) {
			this.updateFrog(seconds);
		}

	}

	/**
	 * Trace la fuite de chaque poule, au premier clic : elle court à l'opposé du centre du groupe, puis fait une boucle au pas, un
	 * demi-tour à chaque bout, et finit à sa place et à son cap.
	 */
	scatter() {

		if(this.lengths.flee > 0) {
			return;
		}

		const [centerX, centerZ] = this.hensAt;
		const [wide, tight] = TownAnimals.FLEE_BENDS;

		for(const hen of this.hens) {

			// Chacune a son rythme, sans quoi elles marcheraient du même pas
			const gait = (route, manner) => new MapSceneGait({ ...route, ...manner, pace: manner.pace * (1 + .08 * Math.sin(hen.phase * 2)), feet: MapSceneHen.feet(hen.legs) });

			const around = Math.atan2(hen.x - centerX, hen.z - centerZ) - hen.turn;
			const veer = Math.atan2(Math.sin(around), Math.cos(around));
			const bend = Math.abs(veer) * wide;

			hen.out = gait(MapSceneHen.trace(hen, [[bend, Math.sign(veer) / wide], [Math.max(0, TownAnimals.FLEE_REACH - tight - bend), 0]]), TownAnimals.RUN);

			// Deux virages joints par une ligne droite, tangente à leurs cercles : parallèle à la ligne des centres quand ils tournent du
			// même côté, elle la croise sinon
			const [first, second] = hen.hands;
			const end = hen.out.points.at(-1);
			const spanX = hen.x + second * tight * Math.cos(hen.turn) - end.x - first * tight * Math.cos(end.turn);
			const spanZ = hen.z - second * tight * Math.sin(hen.turn) - end.z + first * tight * Math.sin(end.turn);
			const between = Math.hypot(spanX, spanZ);
			const across = (first - second) * tight;
			const homeward = Math.atan2(spanX, spanZ) + Math.asin(across / between);
			const arc = (hand, from, to) => { const turn = hand * (to - from) % (2 * Math.PI); return (turn + 2 * Math.PI) % (2 * Math.PI) * tight; };

			hen.back = gait(MapSceneHen.trace(end, [[arc(first, end.turn, homeward), first / tight], [Math.sqrt(between * between - across * across), 0], [arc(second, homeward, hen.turn), second / tight]]), TownAnimals.WALK);

		}

		this.lengths.flee = Math.max(...this.hens.map(({ out, back }) => out.duration + TownAnimals.FLEE_WATCH + back.duration));

	}

	/**
	 * Les poules picorent, la tête plongeant par à-coups plus souvent qu'elle ne se relève. Effrayées, elles fuient en courant,
	 * guettent, puis reviennent au pas.
	 */
	updateHens(seconds) {

		const age = seconds - this.started.flee;

		for(const hen of this.hens) {

			const length = (hen.out === null) ? 0 : hen.out.duration + TownAnimals.FLEE_WATCH + hen.back.duration;

			if(age < length) {
				this.flee(hen, age);
				continue;
			}

			if(hen.fleeing) {
				this.settle(hen);
			}

			hen.bones.tete.rotation.x = (this.moving === false) ? 0 : 1.15 * MapScene.smooth(0, 1, Math.sin(seconds * 3.1 + hen.phase) * 2 - .6) * (.6 + .4 * Math.sin(seconds * 11 + hen.phase));

		}

	}

	// Une poule qui fuit, à l'âge `age` de sa fuite : le corps sur la route, puis chaque patte de sa hanche à son empreinte
	flee(hen, age) {

		const S = TownAnimals.SCALE;
		const { root, bones, out, back, legs } = hen;
		const { stance, claw } = this;

		const since = age - out.duration - TownAnimals.FLEE_WATCH;
		const gait = (since < 0) ? out : back;
		const manner = (since < 0) ? TownAnimals.RUN : TownAnimals.WALK;
		const at = (since < 0) ? Math.min(age, out.duration) : since;
		const drive = MapScene.smooth(0, 1, gait.drive(at));
		const beat = 4 * Math.PI * (at * gait.pace + gait.duty / 2);

		hen.fleeing = true;
		gait.body(at, stance);

		const height = (manner.bob * Math.cos(beat) - manner.sink) * drive;
		const lean = manner.lean * drive;

		root.position.set(stance.x, height * S, stance.z);
		root.rotation.set(lean, stance.turn, 0);

		// Elle tend le cou en courant, hoche la tête au pas, et la tourne pour guetter
		bones.tete.rotation.x = manner.neck * drive + manner.nod * Math.sin(beat) * drive;
		bones.tete.rotation.y = .8 * hen.hands[0] * MapScene.smooth(0, .15, age - out.duration) * MapScene.smooth(0, .25, -since);

		for(let index = 0; index < legs.length; index++) {
			gait.foot(index, at, S, claw);
			MapSceneHen.step(legs[index], claw, stance, S, height, lean, manner.lift * claw.air);
		}

	}

	// Rend une poule à sa place et à sa pose de repos, à la fin de sa fuite
	settle(hen) {

		hen.fleeing = false;
		hen.root.position.set(hen.x, 0, hen.z);
		hen.root.rotation.set(0, hen.turn, 0);
		hen.bones.tete.rotation.set(0, 0, 0);

		for(const { thigh, shank, foot, hock, ankle } of hen.legs) {
			thigh.rotation.set(0, 0, 0);
			shank.rotation.set(0, 0, 0);
			foot.rotation.set(0, 0, 0);
			shank.position.copy(hock);
			foot.position.copy(ankle);
		}

	}

	/**
	 * Posés, les corbeaux tournent la tête, d'un côté puis de l'autre, le corps immobile. Effrayés, chacun fait un tour au-dessus de
	 * son perchoir, dans son sens, le rayon et la hauteur s'ouvrant puis se refermant, et ouvre ses ailes pour battre.
	 */
	updateCrows(seconds) {

		const age = seconds - this.started.flight;
		const share = TownAnimals.bump(age, TownAnimals.FLIGHT, 1, 1.2);
		const open = MapScene.smooth(0, .2, share);
		const [sweep, drop] = TownAnimals.FOLDED;

		for(const crow of this.crows) {

			// Un tour jamais joué a un âge infini, dont le sinus n'est pas un nombre : posé, le corbeau est sur son perchoir
			const angle = (share > 0) ? crow.way * age * 1.9 + crow.phase : crow.phase;
			const reach = TownAnimals.FLIGHT_REACH * share;

			crow.root.position.set(crow.perch.x + reach * Math.sin(angle), crow.perch.y + TownAnimals.FLIGHT_HEIGHT * share, crow.perch.z + reach * Math.cos(angle));
			crow.root.scale.setScalar(TownAnimals.SCALE + (TownAnimals.FLIGHT_SCALE - TownAnimals.SCALE) * share);

			// Il prend le cap de son tour en s'envolant et rend le sien en se posant, une fois ses pattes en l'air
			const toward = angle + crow.way * Math.PI / 2 - crow.turn;

			crow.root.rotation.y = crow.turn + Math.atan2(Math.sin(toward), Math.cos(toward)) * open;
			crow.bones.tete.rotation.y = this.moving ? .7 * (2 * MapScene.smooth(-1, 1, 4 * Math.sin(seconds * .8 + crow.phase)) - 1) * (1 - open) : 0;

			const beat = 1.2 * Math.sin(seconds * 10 + crow.phase) * open;

			crow.bones['aile-g'].rotation.set(0, sweep * (1 - open), drop * (1 - open) + beat);
			crow.bones['aile-d'].rotation.set(0, -sweep * (1 - open), -drop * (1 - open) - beat);

		}

	}

	/**
	 * L'emprise que les hirondelles parcourent, la boite du plateau et des coins `[x, y, z]` du champ `field`, en mètres, la même que
	 * celle que la vue d'ensemble cadre au sol (`TownScene.getPoses()`), rentrée.
	 */
	static getRange(field) {

		const { inset } = TownAnimals.SWALLOWS;
		const [west, east, north, south] = TownScene.PLATEAU;
		const corners = [[west, 0, north], [east, 0, south], ...field];
		const xs = corners.map(([x]) => x);
		const zs = corners.map(([, , z]) => z);

		return { west: Math.min(...xs) + inset, east: Math.max(...xs) - inset, north: Math.min(...zs) + inset, south: Math.max(...zs) - inset };

	}

	// D'avril à septembre, les hirondelles parcourent leur boucle, à l'horloge de la page
	updateSwallows(seconds, date) {

		const present = (this.moving && date !== null && MapSceneFlight.flies(date));

		for(const { root } of this.swallows) {
			root.visible = present;
		}

		if(present) {
			this.flight.move(seconds);
		}

	}

	/**
	 * Au repos, la gorge de la grenouille bat : elle respire. Effrayée, elle plonge d'un bond au milieu de la mare, reste sous
	 * l'eau, en ressort d'un bond jusqu'à la berge, puis se retourne vers l'eau en petits sauts.
	 */
	updateFrog(seconds) {

		const [leap, under, back, around] = TownAnimals.DIVE;
		const [hops, hop] = TownAnimals.HOPS;
		const { root, bank, middle, turn } = this.frog;
		const age = seconds - this.started.dive;
		const out = age - leap - under;

		root.visible = (age < leap || out >= 0);

		if(root.visible === false) {
			return;
		}

		let share = 0;
		let height = 0;
		let lean = 0;
		let heading = turn;
		let breath = 1;

		if(age < leap) {

			share = age / leap;
			height = TownAnimals.LEAP * Math.sin(Math.PI * share / TownAnimals.WATER);
			lean = -.5 + 1.4 * share;

		} else if(out < back) {

			share = 1 - out / back;
			height = TownAnimals.LEAP * Math.sin(Math.PI * share / TownAnimals.WATER);
			lean = -.9 * share;
			heading = turn + Math.PI;

		} else if(out < back + around) {

			const at = (out - back) / around * hops;
			const jump = at - Math.floor(at);

			height = hop * Math.sin(Math.PI * jump);
			heading = turn + Math.PI * (1 - (Math.floor(at) + MapScene.smooth(0, 1, jump)) / hops);

		} else if(this.moving) {
			breath = 1 + .05 * Math.sin(seconds * 4);
		}

		root.position.lerpVectors(bank, middle, share).setY(height);
		root.rotation.set(lean, heading, 0);
		root.scale.set(TownAnimals.SCALE, TownAnimals.SCALE * breath, TownAnimals.SCALE);

	}

	/**
	 * Arme le geste `gesture` au clic de `object`, que la scène lit dans son lancer de rayon. Sous `prefers-reduced-motion`,
	 * l'objet arrête le clic sans rien jouer : il ne laisse pas viser ce qu'il cache.
	 */
	target(object, gesture) {

		object.userData.gesture = () => {
			if(this.moving) {
				this.armed.add(gesture);
			}
		};

		this.targets.push(object);

	}

	/**
	 * Pose le modèle `slug` de la paire du bourg à sa taille, à `[x, z]` et au cap `turn`, ses couleurs passées par `recolor`.
	 * Un animal au sol porte et reçoit l'ombre, un oiseau en vol non : sa tache passerait sur la place.
	 */
	pose(slug, x, z, turn, recolor = color => color, shadow = true) {

		const animal = TownAnimals.assemble(this.THREE, this.material, this.build(slug), recolor, shadow);

		animal.root.scale.setScalar(TownAnimals.SCALE);
		animal.root.position.set(x, 0, z);
		animal.root.rotation.y = turn;

		this.root.add(animal.root);

		return animal;

	}

	/**
	 * Un modèle au contrat de `sceneBuildModel()`, monté en groupe sur les matières `material` : chaque pièce nommée d'un os
	 * tourne autour de son pivot, dans un groupe placé sur lui où elle est décalée d'autant. La montgolfière et ses passagers
	 * se montent de même (`TownBalloon`). `shadow` dit si ses pièces portent une ombre, `receive` si elles reçoivent celle
	 * des autres.
	 */
	static assemble(THREE, material, { parts, pivots = {}, anchors = {} }, recolor, shadow, receive = shadow) {

		const root = new THREE.Group();
		const bones = {};

		for(const part of parts) {

			const mesh = new THREE.Mesh(part.geometry, material(recolor(part.color)));
			mesh.castShadow = shadow;
			mesh.receiveShadow = receive;

			if(part.name !== undefined && Object.hasOwn(pivots, part.name)) {

				const pivot = pivots[part.name];

				if(Object.hasOwn(bones, part.name) === false) {
					bones[part.name] = new THREE.Group();
					bones[part.name].position.set(...pivot);
					root.add(bones[part.name]);
				}

				mesh.position.set(-pivot[0], -pivot[1], -pivot[2]);
				bones[part.name].add(mesh);

			} else {
				root.add(mesh);
			}

		}

		return { root, bones, anchors };

	}

}

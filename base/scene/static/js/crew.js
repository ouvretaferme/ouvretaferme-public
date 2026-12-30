/**
 * Les membres de la structure au travail dans les passe-pieds, autant que l'équipe du planning compte de présents le jour
 * montré (`plan.crew`). Un clic sur l'un d'eux ne fait rien.
 *
 * Quand la scène reçoit l'équipe avec ses avatars (`plan.team`, `map\SceneLib::getCrew()`), un présent qui a le sien paraît sous son
 * modèle téléversé ou sa composition, garde ce corps d'un jour à l'autre et passe avant les autres les jours où l'équipe dépasse MAX.
 * Les autres, et tous sans `plan.team`, sont des paysans anonymes, qui ne portent rien du membre qu'ils comptent.
 *
 * Chacun fait le travail que le planning donne à une planche la semaine montrée (`assign()`), le long de cette planche et avec
 * l'outil qu'il demande, et se promène quand il n'y en a pas pour lui. Sa place vient du plan et de son rang dans l'équipe : la
 * scène ne reçoit pas qui a fait quoi, et rien ici ne le lui ferait dire.
 *
 * Ils vont d'un passe-pied à l'autre par un réseau de marche qui ne traverse ni une planche, ni un abri, ni le fond entre deux
 * îlots, et ne se croisent jamais : qui partirait sur la route d'un autre reste à sa tâche et tire une autre destination.
 *
 * Un script classique, posé après `plan.js` par la scène qui s'en sert (`Asset::js('scene', 'crew.js')`) : three, les
 * personnages et la paire cuite lui arrivent par `socle`, ce que rend `SceneLoader.loadCrop()`. Pas un module ES : elle lit
 * `ScenePlanGeometry` en classe globale, et `scene.js` lit ses statiques dans sa boucle d'images, sans import à attendre.
 */
class SceneCrew {

	// Un paysan coûte une dizaine d'appels de dessin : au-delà de neuf, l'équipe en demanderait autant que tout le reste de la scène
	static MAX = 9;

	// Une bouffée de poussière à chaque pas, prise dans une réserve tournante, un seul appel de dessin pour toute l'équipe. Elle
	// gonfle puis s'efface en DUST_LIFE secondes, en montant de DUST_RISE mètres
	static DUST = 120;
	static DUST_COLOR = '#e6d3a4';
	static DUST_SIZE = .14;
	static DUST_LIFE = .7;
	static DUST_RISE = .35;

	// En mètres par seconde de temps réel, et en radians par seconde : un demi-tour prend plus d'une seconde. Un paysan ne marche
	// qu'à moins de TURN_GATE de sa route, sinon il piétine en se tournant
	static WALK_SPEED = 1.15;
	static TURN_SPEED = 2.5;
	static TURN_GATE = 1;

	// Un paysan se lit de loin par un grossissement fixe, et non celui des cultures, qui lui ferait enjamber trois planches. Il reste
	// sous le faîte de l'abri le plus bas de la structure
	static HEIGHT = 1.8;
	static SCALE_MAX = 1.34;

	// Personne ne travaille sous un abri : la tête dépasserait la bâche. On le contourne à cette distance, brouette comprise
	static GREENHOUSE_MARGIN = 1;

	// La moitié du long côté d'une caisse, en mètres du corps, sa largeur suivant le modèle : elle grossit avec le paysan, comme ses
	// outils, sans quoi la prise dépendrait de la structure et une caisse fixe en mètres sortirait de la portée des bras sur un
	// paysan à taille réelle
	static CRATE_LONG = .22;

	// Tenue contre la poitrine (figure.hold), la caisse dépasse loin devant son porteur et balaierait le bord des planches s'il
	// tournait en marchant. Dans un virage, et avant un coude de sa route, il la serre donc plus haut (farmer.lift va de 0, portée
	// bas, à 1, serrée), et il ne marche qu'à moins de CRATE_TURN de sa route : au-delà, il s'arrête et pivote sur place
	// (crateManoeuvre). Son buste devance ses jambes d'au plus CRATE_TWIST, et la caisse avec lui : c'est le buste qui tourne le
	// premier quand on manœuvre une charge. Montée et descente en fraction du geste par seconde
	static CRATE_TURN = .12;
	static CRATE_TWIST = .5;
	static CRATE_RAISE = 12;
	static CRATE_LOWER = 3;

	// La caisse dépasse de près d'un mètre devant son porteur, et un passe-pied est plus étroit qu'elle n'est longue : au nœud même
	// d'un coude, elle entre souvent dans la planche d'en face avant qu'il y soit. Le porteur pivote donc là où elle tourne sans
	// toucher de planche, au nœud ou à moins de CRATE_MANOEUVRE mètres sur l'un des deux tronçons, et passe le nœud en pas chassés.
	// Un geste se juge par pas de CRATE_MANOEUVRE_STEP mètres et CRATE_MANOEUVRE_ANGLE radians, sur CRATE_MANOEUVRE_YAWS
	// orientations pour passer le nœud, et deux gestes à CRATE_MANOEUVRE_SLACK mètres près se départagent par le plus simple
	static CRATE_MANOEUVRE = 1.2;
	static CRATE_MANOEUVRE_STEP = .1;
	static CRATE_MANOEUVRE_ANGLE = .15;
	static CRATE_MANOEUVRE_YAWS = 11;
	static CRATE_MANOEUVRE_SLACK = .01;

	// Portée à hauteur de poitrine, la caisse peut frôler le bord d'une planche de CRATE_GRAZE mètres ; là où la route fait marcher son
	// porteur dans une planche, elle peut y entrer autant que lui. Au-delà, elle est de trop
	static CRATE_GRAZE = .1;

	// Une caisse se juge par ses coins et le milieu de ses côtés, en demi-longueurs et demi-largeurs depuis son milieu
	static CRATE_PROBES = [[1, 1], [1, -1], [-1, 1], [-1, -1], [1, 0], [-1, 0], [0, 1], [0, -1]];

	// La brouette (base/scene/model/brouette.js) a son origine à BARROW_AHEAD devant le paysan, en mètres du modèle. Ses poignées sont
	// à hauteur de hanche, plus haut que des poings bras tombants : pour qu'elles arrivent aux poings, les bras partent en avant et la
	// brouette s'éloigne d'autant. Poussée, elle bascule de BARROW_TILT sur l'axe de sa roue, ce qui lève ses pieds de 7 cm du modèle,
	// et le buste se penche de BARROW_BEND
	static BARROW_AHEAD = 1.14;
	static BARROW_TILT = .08;
	static BARROW_BEND = .1;

	// Au travail, le manche d'un outil est couché d'environ TOOL_LEAN radians, et le poing gauche le tient à TOOL_END mètre du modèle de
	// son bout. Le fer frappe à TOOL_AHEAD devant les pieds et à leur droite, en mètres du modèle, et mord la terre de TOOL_BITE
	static TOOL_LEAN = .3;
	static TOOL_END = { hoe: .08, fork: .02 };
	static TOOL_AHEAD = { hoe: [.68, .05], fork: [.61, .26] };
	static TOOL_BITE = .015;

	// Le contenu d'une caisse que personne n'a remplie : tomates, courges, salades
	static CRATE_CONTENTS = ['#d6452f', '#f2b632', '#9ccc65'];

	// Qui cueille part à vide et remplit sa caisse ou sa brouette de ce qu'il cueille, en FILL secondes un genou à terre et FILL_LEVELS
	// paliers, chacun au milieu de sa part (`level()`) : le premier vient après quelques secondes. FILL_ROOMS est la place du tas à chaque
	// palier, vide compris, dans le repère du modèle : sa hauteur, son milieu, sa longueur et sa largeur ; `share` la part du tas qui y
	// est posée, `crown` de combien il bombe, `least` son plus petit nombre de pièces. Plein ou non, un contenant garni ne pèse pas plus
	// que le modèle garni qu'il remplace : FILL_MOST triangles de tas
	static FILL = 30;
	static FILL_LEVELS = 3;
	static FILL_MOST = 38;
	static FILL_ROOMS = {
		crate: [{ y: .02 }, { y: .1 }, { y: .26 }, { y: .434, crown: .05, long: .84, wide: .54 }].map(room => ({ z: 0, long: .74, wide: .5, ...room })),
		barrow: [{}, { share: 1 / 3 }, { share: 2 / 3 }, { y: .674, z: .1, long: .74, wide: .56, crown: .08 }].map(room => ({ y: .555, z: .09, long: .64, wide: .46, least: 3, ...room }))
	};

	// Ce que ces deux modèles portent déjà et que le tas remplace : ce qui dépasse du bord de la caisse, dont le dessus la ferme, et la
	// terre de la brouette, à sa couleur. La cuve de la brouette a ses parois au-dessus de BARROW_FLOOR, et son bord est un octogone à
	// BARROW_RIM de haut : la demi-largeur, la demi-longueur et le coin coupé de son contour, puis de son ouverture
	static CRATE_LID = .43;
	static BARROW_SOIL = '#9a6b48';
	static BARROW_FLOOR = .53;
	static BARROW_RIM = .67;
	static BARROW_EDGES = [[.35, .449, .09], [.322, .421, .08]];

	// La caisse où il cueille, un genou à terre, monte un peu au-dessus de la place où il la serre debout, pour passer sa cuisse levée
	static CRATE_PICKED = 1.08;

	// Le tour de tête de qui cueille, vers la planche, en radians
	static PICK_LOOK = .6;

	// Les travaux que l'équipe sait faire à une planche : cueillir, planter ou semer, biner, épandre
	static WORKS = ['harvest', 'plant', 'hoe', 'fork'];

	// À sa planche, un paysan avance de WORK_STEP mètres le long du rang après chaque pause de WORK_REST secondes, un nombre de fois
	// tiré dans WORK_STEPS, puis en change pour l'une des WORK_NEAR places de travail les plus proches. Une fois sur quatre, WORK_WHOLE, il
	// finit d'abord son rang. Le moins de pas laisse à une caisse le temps de se remplir (FILL)
	static WORK_STEP = [1, 1.5];
	static WORK_REST = [8, 12];
	static WORK_STEPS = [3, 7];
	static WORK_WHOLE = .25;
	static WORK_NEAR = 4;

	// D'une semaine à l'autre, un paysan garde sa planche tant qu'elle a du travail, WORK_KEEP semaines au plus. Il gagne à pied la
	// suivante quand elle est proche, à moins de WORK_WALK mètres, et que sa route, par le bout des rangs, en fait moins de WORK_ROUTE, en
	// retentant WORK_WAIT secondes quand un autre la croise. Sinon il y passe par un fondu
	static WORK_KEEP = 4;
	static WORK_WALK = 25;
	static WORK_ROUTE = 60;
	static WORK_WAIT = 5;

	// Du bord de sa planche, un paysan se tient à WORK_REACH mètres au plus : le milieu d'un passage large la laisserait hors de portée
	static WORK_REACH = .8;

	// Un paysan parait ou s'efface en 0,4 s, et deux ne commencent jamais ensemble : l'équipe ne clignote pas d'un bloc
	static FADE = .4;
	static FADE_GAP = .25;

	// Pendant la lecture, une pause dure trois fois moins, et une semaine passe plus vite qu'on ne traverse un champ : un paysan reste
	// PLAY_STAY secondes à sa planche, puis passe par le fondu à une planche de la semaine montrée. Comme le fondu, les deux sont à la
	// vitesse Normale et suivent la vitesse choisie, pour qu'une semaine laisse à l'équipe le même temps de jeu à toutes les vitesses
	static PLAY_REST = 3;
	static PLAY_STAY = 3;

	// Un coin du réseau se relie à ses huit voisins les plus proches à moins de 70 m : tout tester deux à deux prendrait une seconde
	// sur une grande structure
	static JOIN = 70;
	static NEIGHBOURS = 8;

	// La grille des obstacles, en mètres : un segment ne teste que ceux des cases qu'il survole
	static CELL = 16;

	// Le bout d'un passe-pied, à la première de ces distances de la planche que le décor laisse libre
	static END_STEPS = [.7, .5, .3, .1];

	// Les deux nœuds d'un portail, à la première de ces distances de part et d'autre de son ouverture qui ne touche aucun obstacle :
	// au-delà de la haie d'un enclos quand rien ne l'empêche, d'où l'on voit le reste de la structure
	static GATE_STEPS = [3.5, 3, 2.5, 2, 1.5, 1, .75, .5, .25, 0];

	// Où l'on franchit un portail, en part de la demi-largeur de son ouverture depuis son milieu : un élément ou une planche posés
	// sur le milieu laissent passer à côté, et seule une ouverture prise d'un bord à l'autre se ferme
	static GATE_SLIDES = [0, .3, -.3, .6, -.6, .9, -.9];

	// Le côté du tour où mène chaque nœud d'un portail se lit à GATE_PROBE mètre de l'ouverture : le nœud lui-même peut être sur la
	// clôture, quand une planche la serre
	static GATE_PROBE = .3;

	// Un lien jeté au travers du décor pour sortir d'un enclos se vérifie tous les BRIDGE_STEP mètres : il reste de son côté du tour
	static BRIDGE_STEP = .25;

	// Les six paysans anonymes dans l'ordre où l'équipe se remplit, chacun avec ce qu'il porte quand il se promène : deux voisins dans
	// l'ordre ne portent jamais la même chose, et la liste reprend au début au-delà de six. La houe et la fourche sont dans le modèle
	// de leur corps, d'où toute l'équipe les prend (`lend()`)
	static CAST = [
		{ role: 'hoe', body: 'paysan-a' },
		{ role: 'crate', body: 'paysan-c' },
		{ role: 'barrow', body: 'paysan-d' },
		{ role: 'fork', body: 'paysan-b' },
		{ role: 'crate', body: 'paysan-e' },
		{ role: 'barrow', body: 'paysan-f' }
	];

	// Ce que porte un avatar qui se promène, par rang
	static AVATAR_ROLES = ['crate', 'barrow'];

	// L'attente au plus, en millisecondes, d'un temps libre pour construire le modèle d'avatar suivant (`buildModels()`). La
	// boucle de rendu tient le fil sans répit et n'en laisse presque jamais : sans échéance, les modèles attendent que la lecture
	// les construise en paraissant, ce que la chaîne doit éviter. Quelques images dessinées entre deux modèles suffisent à ne
	// pas figer la scène, et l'équipe se construit dans les secondes qui suivent l'ouverture
	static BUILDING = 100;

	// Les mains nues : qui plante ou sème, et l'avatar téléversé dont les bras ne tiennent pas l'objet qu'on lui donne
	static BARE = 'bare';

	/**
	 * Ce que `SceneCrew` reçoit en `avatars` pour `plan`, `{ loaded, team, closed }` : le corps commun (`SceneLoader.loadAvatar()`),
	 * une entrée par entrée de `plan.team`, null pour un corps anonyme, sinon sa fiche, son modèle téléversé lu
	 * (`SceneLoader.readUpload()`) et le modèle à monter, null tant que `buildModels()` ne l'a pas construit, et `closed`, que
	 * `dispose()` pose. Rend null sans rien importer quand aucune entrée n'a d'avatar, et quand le corps commun ne se charge pas :
	 * l'équipe reste alors anonyme plutôt que la scène tombe. `container` porte `data-scene-directory`.
	 */
	static prepare(container, plan) {

		if(plan.team.some(member => member !== null) === false) {
			return Promise.resolve(null);
		}

		return Promise.all([
			SceneLoader.loadAvatar(container),
			...plan.team.map(member => (member === null || member.upload === null) ? null : SceneLoader.readUpload(member.upload))
		])
			.then(([loaded, ...uploads]) => {

				const team = plan.team.map((member, rank) => (member === null) ? null : { fiche: member.fiche, upload: uploads[rank], model: null });

				return { loaded, team, closed: false };

			})
			.catch(() => null);

	}

	/**
	 * Construit un à un, quand la page a le temps, le modèle de chaque avatar de `waiting` qui n'en a pas encore, jusqu'à ce que
	 * l'équipe soit fermée. Construire un modèle prend plusieurs images : tous construits à l'ouverture, les modèles la
	 * retarderaient d'autant, et chacun construit au premier jour où son membre paraît (`actor()`) ferait sauter la lecture.
	 * Un modèle n'attend pas plus de `BUILDING` millisecondes que la page ait le temps, sans quoi la lecture le devancerait.
	 */
	static buildModels(avatars, waiting) {

		if(waiting.length === 0) {
			return;
		}

		const next = () => {

			if(avatars.closed) {
				return;
			}

			const avatar = waiting.shift();

			// Un modèle qui ne se construit pas lève ici comme il lèverait dans `actor()`, sans priver les suivants de leur tour
			try {
				avatar.model ??= SceneCrew.buildModel(avatars.loaded, avatar);
			} finally {
				SceneCrew.buildModels(avatars, waiting);
			}

		};

		SceneCrew.whenIdle(next);

	}

	// Sans `requestIdleCallback`, une tâche à part laisse encore la page dessiner avant elle
	static whenIdle(callback) {
		if(typeof requestIdleCallback === 'function') {
			requestIdleCallback(callback, { timeout: SceneCrew.BUILDING });
		} else {
			setTimeout(callback);
		}
	}

	// Le modèle téléversé de l'avatar, ou sa composition si le modèle n'a pas été lu ou ne se monte pas
	static buildModel(loaded, { fiche, upload }) {
		return ((upload === null) ? null : SceneLoader.mountUpload(loaded, fiche, upload)) ?? SceneCrew.compose(loaded, fiche);
	}

	// La composition de l'avatar d'après sa fiche
	static compose(loaded, fiche) {
		return loaded.avatar.build(structuredClone(fiche));
	}

	// Le hasard vient de l'appelant, comme pour tout le socle : random(graine) rend une fonction, dont chaque appel tire de 0 à 1
	// `avatars` est ce que rend `prepare()`, null pour une équipe anonyme
	constructor(socle, plan, geometry, parent, gradientMap, solids, gates, random, avatars = null) {

		const { THREE } = socle;

		this.THREE = THREE;
		this.addons = socle.addons;
		this.figure = socle.figure;
		this.stage = socle.stage;
		this.baked = socle.baked;
		this.parent = parent;
		this.random = random;
		this.avatars = avatars;
		this.geometry = geometry;

		// Les modèles se construisent pour l'équipe montée, pas dès `prepare()` : une scène fermée pendant son chargement n'en
		// monte aucune, et n'a pas de `dispose()` qui arrêterait leur construction
		if(avatars !== null) {
			SceneCrew.buildModels(avatars, avatars.team.filter(avatar => avatar !== null));
		}

		const days = plan.crew.map(row => Object.fromEntries(plan.columns.crew.map((column, index) => [column, row[index]])));

		this.days = new Map(days.map(day => [day.date, day.members]));
		// Les rangs dans `plan.team` des présents de chaque jour, que seule une équipe avec ses avatars a
		this.lineups = (avatars === null) ? null : new Map(days.map(day => [day.date, day.team]));

		const tunnels = [...geometry.plots.values()].filter(({ plot }) => plot.mode === 'greenhouse').map(({ plot, rectangle }) => ScenePlanGeometry.greenhouse(plot.decorGreenhouse, rectangle.width).height);
		this.scale = Math.max(1, Math.min(SceneCrew.SCALE_MAX, .97 * Math.min(Infinity, ...tunnels) / SceneCrew.HEIGHT));

		// D'une épaule à l'autre, bras compris : deux paysans ne passent jamais à moins d'une carrure et de la marge de leurs bras
		this.shoulder = .64 * this.scale;
		this.passRoom = this.shoulder * 1.4;
		// Une brouette se pousse à son origine, puis s'étend encore de .75 m du modèle devant elle
		this.reach = (SceneCrew.BARROW_AHEAD + .75) * this.scale;
		// Du centre du corps au centre de la caisse tenue, et la demi-largeur de la caisse, lus sur les corps qui la portent
		this.crateHeld = 0;
		this.crateWide = 0;

		// Les planches que la caisse d'un porteur ne doit pas balayer, et la manœuvre déjà jugée à chaque coude
		this.beds = geometry.beds;
		this.manoeuvres = new Map();

		// Ce que le réseau a déjà jugé, un passage entre deux points et la place d'une brouette autour d'un point : un geste sur le
		// décor n'en fait rejuger que ce qui est près de ce qui a bougé
		this.passes = new Map();
		this.rooms = new Map();
		this.joins = { layout: null, nodes: [] };

		// Le travail de chaque semaine (`assign()`), null tant qu'il n'est pas lu, ce qui le lira, le jour demandé d'ici là (`staff()`), les
		// places qu'il donne sur le réseau de marche (`season()`), et quelle série tient quelle longueur de chaque planche le jour montré
		this.works = new Map();
		this.read = null;
		this.asked = null;
		this.placed = null;
		this.spans = null;

		// La houe et la fourche des corps anonymes qui en ont une, que toute l'équipe prend (`lend()`)
		this.tools = {};

		// Ce que cueille chaque travail et la hauteur de chaque planche (`assign()`), et les caisses et brouettes garnies, par culture et par
		// palier, que toute l'équipe partage (`filled()`)
		this.load = () => null;
		this.rise = () => 0;
		this.loads = new Map();

		this.network(geometry, solids, gates);

		this.material = new THREE.MeshToonMaterial({ vertexColors: true, gradientMap });
		// L'ombre portée d'un paysan est un disque au sol : une ombre calculée la doublerait
		this.shadowMaterial = new THREE.MeshBasicMaterial({ color: '#000000', transparent: true, opacity: .2, depthWrite: false });
		this.shadowGeometry = new THREE.CircleGeometry(.5, 16).rotateX(-Math.PI / 2);

		// Les corps anonymes, puis les avatars, chacun ajouté au premier jour où il paraît (`actor()`)
		this.cast = (this.alleys.length > 0) ? Array.from({ length: SceneCrew.MAX }, (_, i) => this.build(socle.baked, i)) : [];
		this.farmers = [...this.cast];
		this.actors = new Map();

		this.dust = new THREE.InstancedMesh(new THREE.IcosahedronGeometry(SceneCrew.DUST_SIZE, 0), new THREE.MeshBasicMaterial({ color: SceneCrew.DUST_COLOR, transparent: true, opacity: .6, depthWrite: false }), SceneCrew.DUST);
		this.dust.frustumCulled = false;
		this.dust.count = 0;
		this.parent.add(this.dust);
		this.puffs = Array.from({ length: SceneCrew.DUST }, () => ({ start: -Infinity, at: new THREE.Vector3() }));
		this.puffNext = 0;
		this.puffMatrix = new THREE.Object3D();

		this.date = null;
		this.monday = null;
		this.playing = false;
		this.speed = 1;
		this.last = null;
		// L'instant à partir duquel un autre paysan peut paraitre ou s'effacer
		this.fadeAt = -Infinity;
		// Vrai, l'équipe du jour se tient dans une pose fixe : la scène le pose
		this.still = false;
		this.closed = false;

	}

	/**
	 * Le réseau de marche : un nœud à chaque bout de passe-pied et à sa tournière, assez loin de la planche pour qu'une brouette y
	 * pivote, un poste devant chaque abri d'où l'on y travaille du dehors faute de passe-pied (`alleysFirst()`), et des liens
	 * entre les coins voisins qui ne traversent aucun obstacle. Deux îlots rapprochés restent à des centaines de mètres l'un de
	 * l'autre : aucun lien ne les joint. Le décor posé, `solids`, se contourne au ras de ce qu'il dresse : personne n'y travaille.
	 * Un portail, `gates`, se franchit : un nœud de chaque côté de son ouverture, reliés à travers elle, et chacun joint à ses
	 * voisins de son côté, avec les coins du tour de son enclos par dedans.
	 */
	network(geometry, solids, gates) {

		const G = ScenePlanGeometry;
		const keep = SceneCrew.GREENHOUSE_MARGIN + this.reach;
		const turnRoom = this.reach + .2;

		const around = (r, margin) => ({ origin: G.sub(r.origin, G.add(G.mul(r.u, margin), G.mul(r.w, margin))), u: r.u, w: r.w, length: r.length + 2 * margin, width: r.width + 2 * margin });

		const greenhouses = [...geometry.plots.values()].filter(({ plot }) => plot.mode === 'greenhouse').map(({ rectangle }) => rectangle);

		// Une planche se contourne à 4 cm de son bord, un abri à distance de brouette ; `firm` est ce qu'une brouette qui pivote ne
		// doit pas toucher, l'abri compté à sa seule marge
		const obstacles = [
			...geometry.beds.map(bed => SceneCrew.obstacle(bed, .04, bed)),
			...greenhouses.map(r => SceneCrew.obstacle(around(r, keep), 0, around(r, SceneCrew.GREENHOUSE_MARGIN))),
			...solids.map(r => SceneCrew.obstacle(r, 0, r))
		];

		const walls = obstacles.slice(obstacles.length - solids.length);

		const CELL = SceneCrew.CELL;
		const grid = new Map();
		const cells = (minX, maxX, minN, maxN, callback) => {
			for(let i = Math.floor(minX / CELL); i <= Math.floor(maxX / CELL); i++) {
				for(let j = Math.floor(minN / CELL); j <= Math.floor(maxN / CELL); j++) {
					callback(i * 100003 + j);
				}
			}
		};

		for(const o of obstacles) {
			cells(o.minX, o.maxX, o.minN, o.maxN, key => {
				if(grid.has(key) === false) {
					grid.set(key, []);
				}
				grid.get(key).push(o);
			});
		}

		// Les obstacles des cases qu'une emprise survole, chacun une fois
		const near = (minX, maxX, minN, maxN) => {
			const found = new Set();
			cells(minX, maxX, minN, maxN, key => (grid.get(key) ?? []).forEach(o => found.add(o)));
			return found;
		};

		// Les jugements que cette passe a lus : les autres portent sur des nœuds qui n'existent plus, et se retirent à la fin
		const passesSeen = new Set();
		const roomsSeen = new Set();

		const clear = (a, b) => {

			const key = a.x +' '+ a.n +' '+ b.x +' '+ b.n;
			passesSeen.add(key);

			if(this.passes.has(key) === false) {
				const open = [...near(Math.min(a.x, b.x), Math.max(a.x, b.x), Math.min(a.n, b.n), Math.max(a.n, b.n))].every(o => SceneCrew.spanIn(a, b, o) === null);
				this.passes.set(key, { a, b, open });
			}

			return this.passes.get(key).open;

		};

		// Un îlot du foncier par zone : deux nœuds d'îlots différents ne se relient jamais
		const islandOfZone = new Map();
		geometry.land.islands.forEach((island, i) => island.zones.forEach(zone => islandOfZone.set(zone.id, i)));
		// Une zone hors des ilots est un ilot à elle seule, et ce qui n'a pas de zone n'est relié à rien : rien ne dit qu'on passe à pied
		// de l'un à l'autre
		const islandOf = zone => islandOfZone.get(zone) ?? (zone === null ? Symbol() : 'zone-'+ zone);

		this.nodes = [];

		const node = (p, island) => this.nodes.push({ p, island, links: [] }) - 1;
		const link = (i, j) => {
			const cost = G.length(G.sub(this.nodes[i].p, this.nodes[j].p));
			this.nodes[i].links.push([j, cost]);
			this.nodes[j].links.push([i, cost]);
		};

		const alleys = [];
		const corners = [];
		// Le sens dans lequel on sort d'un passe-pied par chacun de ses bouts
		const outward = new Map();

		for(const group of SceneCrew.groups(geometry.beds)) {

			const island = islandOf(group.zone);
			const at = (w, u) => G.add(G.add(group.origin, G.mul(group.w, w)), G.mul(group.u, u));

			const beds = group.beds;
			const lines = [{ w: beds[0].w0 - .3, from: beds[0].u0, to: beds[0].u1, beds: [beds[0].id] }];

			for(let i = 0; i < beds.length - 1; i++) {
				if(beds[i + 1].w0 - beds[i].w1 > .2) {
					lines.push({ w: (beds[i].w1 + beds[i + 1].w0) / 2, from: Math.min(beds[i].u0, beds[i + 1].u0), to: Math.max(beds[i].u1, beds[i + 1].u1), beds: [beds[i].id, beds[i + 1].id] });
				}
			}

			lines.push({ w: beds.at(-1).w1 + .3, from: beds.at(-1).u0, to: beds.at(-1).u1, beds: [beds.at(-1).id] });

			const rows = lines.map(line => {

				// Le décor qui barre le bout d'un passe-pied, la clôture d'un enclos serré sur son jardin par exemple, en rapproche le bout
				// de la planche plutôt que de le fermer ; une planche ou un abri le ferment comme avant
				const end = (u, out) => {

					const edge = at(line.w, u);
					const far = at(line.w, u + out * SceneCrew.END_STEPS[0]);

					if(walls.every(o => SceneCrew.spanIn(edge, far, o) === null)) {
						return far;
					}

					// Barré jusqu'au ras de la planche, le bout reste au plus loin : le passe-pied tombe alors au test de ses deux bouts
					return SceneCrew.END_STEPS.map(step => at(line.w, u + out * step)).find(p => clear(edge, p)) ?? far;

				};

				const ends = [end(line.from, -1), end(line.to, 1)].map(p => node(p, island));
				const turns = [at(line.w, line.from - turnRoom), at(line.w, line.to + turnRoom)].map(p => node(p, island));

				for(const n of [ends[0], turns[0]]) {
					outward.set(n, G.mul(group.u, -1));
				}

				for(const n of [ends[1], turns[1]]) {
					outward.set(n, group.u);
				}

				const reached = ends.map((end, i) => clear(this.nodes[end].p, this.nodes[turns[i]].p));

				reached.forEach((open, i) => {
					if(open) {
						link(ends[i], turns[i]);
					}
				});

				if(clear(this.nodes[ends[0]].p, this.nodes[ends[1]].p)) {
					link(ends[0], ends[1]);
					alleys.push({ top: ends[0], bottom: ends[1], group: group.key, zone: group.zone, a: group.w, turns: reached.every(open => open) ? turns : null, beds: line.beds });
				}

				return [...ends, ...turns];

			});

			rows.forEach((row, i) => {
				if(i > 0) {
					row.forEach((n, k) => {
						if(clear(this.nodes[rows[i - 1][k]].p, this.nodes[n].p)) {
							link(rows[i - 1][k], n);
						}
					});
				}
			});

			corners.push(...rows[0], ...rows.at(-1));

		}

		// Ce qu'une brouette tendue vers son abri ne doit pas toucher : les autres abris à leur marge, et les planches
		const standing = obstacles.filter(o => o.greenhouse === false);
		const glass = greenhouses.map(r => SceneCrew.obstacle(around(r, SceneCrew.GREENHOUSE_MARGIN), 0, null));

		[...geometry.plots.values()].filter(({ plot }) => plot.mode === 'greenhouse').forEach(({ plot, rectangle: r }, g) => {

			const island = islandOf(plot.zone);
			const margin = keep + .3;
			const edge = around(r, margin);

			corners.push(...SceneCrew.corners(edge).map(p => node(p, island)));

			const on = (along, across) => G.add(edge.origin, G.add(G.mul(edge.u, along), G.mul(edge.w, across)));

			// Du poste à l'abri, la brouette tient debout : rien d'autre que cet abri entre les deux
			const reaches = (p, face) => {
				const tip = G.add(p, G.mul(face, this.reach));
				return [...standing, ...glass.filter((o, other) => other !== g)].every(o => SceneCrew.spanIn(p, tip, o) === null);
			};

			const post = (p, q, a, face) => {

				if(clear(p, q) === false || reaches(p, face) === false || reaches(q, face) === false) {
					return false;
				}

				const top = node(p, island);
				const bottom = node(q, island);
				link(top, bottom);
				alleys.push({ top, bottom, group: 'abri '+ g, zone: plot.zone, a, face, beds: geometry.beds.filter(bed => bed.plot === plot.id).map(bed => bed.id) });
				corners.push(top, bottom);

				return true;

			};

			// Un poste devant chaque pignon, où l'on se tient face à l'abri
			const gables = [[0, r.u], [edge.length, G.mul(r.u, -1)]].filter(([along, face]) => post(on(along, margin + .25 * r.width), on(along, margin + .75 * r.width), r.w, face));

			if(gables.length > 0) {
				return;
			}

			// Les deux pignons pris dans un obstacle : le poste glisse le long d'un pied droit, au plus près d'un pignon
			for(let slide = 0; slide + 2 <= r.length; slide += 2) {
				if([[0, r.w], [edge.width, G.mul(r.w, -1)]].some(([across, face]) => [slide, r.length - slide - 2].some(start => post(on(margin + start, across), on(margin + start + 2, across), r.u, face)))) {
					break;
				}
			}

		});

		// L'îlot d'un portail est celui du nœud le plus proche : un enclos se pose sur une zone ou une parcelle, un portail seul près
		// de ce qu'il ouvre
		const gated = new Set();
		const passages = [];

		for(const gate of gates) {

			const closest = this.nodes.reduce((best, { p, island }) => {
				const distance = G.length(G.sub(p, gate.p));
				return (distance < best.distance) ? { distance, island } : best;
			}, { distance: SceneCrew.JOIN, island: null });

			if(closest.island === null) {
				continue;
			}

			// Chaque nœud s'écarte de l'ouverture autant qu'il le peut sans entrer dans une planche, qu'un enclos serre souvent de près
			const cross = at => [-1, 1].map(k => SceneCrew.GATE_STEPS.map(step => G.add(at, G.mul(gate.across, k * step))).find(p => clear(at, p)));
			const ends = SceneCrew.GATE_SLIDES.map(f => cross(G.add(gate.p, G.mul(gate.along, f * gate.half)))).find(pair => pair.includes(undefined) === false);

			// Une ouverture prise d'un bord à l'autre se passe quand même : l'enclos fermerait sinon son jardin, et ses nœuds se
			// relient plus bas au plus proche de chaque côté
			const sides = (ends ?? [-1, 1].map(k => G.add(gate.p, G.mul(gate.across, k * SceneCrew.GATE_STEPS.at(-2))))).map(p => node(p, closest.island));
			const round = gate.round.map(p => node(p, closest.island));

			link(sides[0], sides[1]);
			passages.push({ gate, sides, own: new Set([...sides, ...round]) });

			// Le tour d'un enclos par dedans mène du portail au bout des passe-pieds, qu'une clôture serrée sur le jardin a rapprochés
			corners.push(...sides, ...round);
			[...sides, ...round].forEach(n => gated.add(n));

		}

		// Un lien qui repart le long de la planche qu'on vient de quitter ferait rebrousser chemin dans l'herbe, au bout du passe-pied
		const back = (from, to) => outward.has(from) && G.dot(G.norm(G.sub(this.nodes[to].p, this.nodes[from].p)), outward.get(from)) < -.8;

		// Les plus proches d'un coin se rangent à mesure, dans l'ordre d'un tri stable : trier tous les coins de l'îlot pour chacun
		// d'eux prenait plusieurs centaines de millisecondes sur une grande structure
		const select = i => {

			const closest = [];

			for(const j of corners) {

				// Un nœud de portail ou de tour se joint lui-même à ce qu'il voit : derrière une clôture, il prendrait la place d'un voisin
				if(j === i || gated.has(j) || this.nodes[j].island !== this.nodes[i].island) {
					continue;
				}

				const distance = G.length(G.sub(this.nodes[j].p, this.nodes[i].p));

				if(distance >= SceneCrew.JOIN || (closest.length === SceneCrew.NEIGHBOURS && distance >= closest.at(-1)[1])) {
					continue;
				}

				let k = closest.length;

				while(k > 0 && closest[k - 1][1] > distance) {
					k--;
				}

				closest.splice(k, 0, [j, distance]);

				if(closest.length > SceneCrew.NEIGHBOURS) {
					closest.pop();
				}

			}

			return closest.map(([j]) => j);

		};

		// Un nœud de portail ou du tour d'un enclos a ses plus proches voisins de l'autre côté de la clôture : il se joint aux plus
		// proches qu'il voit, pris du plus près au plus loin
		const visible = i => {

			const seen = [];
			const candidates = corners
				.filter(j => j !== i && this.nodes[j].island === this.nodes[i].island)
				.map(j => [j, G.length(G.sub(this.nodes[j].p, this.nodes[i].p))])
				.filter(([, distance]) => distance < SceneCrew.JOIN)
				.sort((a, b) => a[1] - b[1]);

			for(const [j] of candidates) {

				if(seen.length === SceneCrew.NEIGHBOURS) {
					break;
				}

				if(clear(this.nodes[i].p, this.nodes[j].p)) {
					seen.push(j);
				}

			}

			return seen;

		};

		// Les voisins ne dépendent que de la place des coins et de leurs îlots : tant qu'un geste sur le décor n'ajoute ni ne retire
		// de coin, un portail ou le poste d'un abri, ils se reprennent tels quels. Deux coins sans zone ont chacun leur îlot, que la
		// clé dit par le rang du premier coin qui le porte
		const first = new Map();
		const layout = corners.map(i => {
			const { p, island } = this.nodes[i];
			if(first.has(island) === false) {
				first.set(island, first.size);
			}
			return p.x +' '+ p.n +' '+ first.get(island);
		}).join('|');

		if(this.joins.layout !== layout) {
			this.joins = { layout, nodes: corners.map(i => gated.has(i) ? [] : select(i)) };
		}

		corners.forEach((i, rank) => {
			for(const j of (gated.has(i) ? visible(i) : this.joins.nodes[rank])) {
				if(this.nodes[i].links.some(([k]) => k === j) === false && back(i, j) === false && back(j, i) === false && clear(this.nodes[i].p, this.nodes[j].p)) {
					link(i, j);
				}
			}
		});

		// Le réseau se découpe en morceaux reliés : un paysan reste dans le sien, et ne traverse jamais à pied vers une zone lointaine.
		// Un morceau porte le plus petit indice de ses nœuds, qui en est un : après un lien de plus, `piece[i]` relit le morceau du
		// nœud i, quel qu'il soit devenu
		const pieces = () => {

			const piece = new Int32Array(this.nodes.length).fill(-1);

			for(let start = 0; start < this.nodes.length; start++) {

				if(piece[start] !== -1) {
					continue;
				}

				const stack = [start];
				piece[start] = start;

				while(stack.length > 0) {
					for(const [j] of this.nodes[stack.pop()].links) {
						if(piece[j] === -1) {
							piece[j] = start;
							stack.push(j);
						}
					}
				}

			}

			return piece;

		};

		// Un enclos n'isole jamais son intérieur. Le nœud de son portail côté dehors rejoint le morceau le plus proche qui porte un
		// passe-pied au dehors, et côté dedans chaque morceau qui porte un passe-pied rejoint le portail. Un tel lien passe au besoin
		// à travers une planche ; il ne passe à travers le décor ou un abri que si aucun autre ne relie les deux morceaux, un portail
		// serré contre la haie d'un autre enclos par exemple, et ne franchit jamais le tour de son propre enclos
		const firm = [...walls, ...glass];
		const free = (a, b) => firm.every(o => SceneCrew.spanIn(a, b, o) === null);
		const alleyEnds = alleys.flatMap(alley => [alley.top, alley.bottom]);

		// Le lien le plus court d'un nœud de `from` à un nœud de `to` que rien ne barre, sinon qui reste de son côté du tour
		const bridge = (from, to, ring, within) => {

			const pairs = from.flatMap(i => to.map(j => [i, j, G.length(G.sub(this.nodes[i].p, this.nodes[j].p))])).sort((x, y) => x[2] - y[2]);
			const aside = ([i, j, length]) => {
				const steps = Math.ceil(length / SceneCrew.BRIDGE_STEP);
				return Array.from({ length: steps + 1 }, (_, k) => G.lerp(this.nodes[i].p, this.nodes[j].p, k / steps)).every(p => G.inside(p, ring) === within);
			};
			const found = pairs.find(([i, j]) => free(this.nodes[i].p, this.nodes[j].p)) ?? pairs.find(aside);

			if(found === undefined) {
				return false;
			}

			link(found[0], found[1]);
			return true;

		};

		for(const { gate, sides, own } of passages.filter(({ gate }) => gate.ring.length > 0)) {

			sides.forEach((side, k) => {

				const within = G.inside(G.add(gate.p, G.mul(gate.across, (2 * k - 1) * SceneCrew.GATE_PROBE)), gate.ring);
				const mine = j => own.has(j) === false && this.nodes[j].island === this.nodes[side].island && G.inside(this.nodes[j].p, gate.ring) === within;
				const nodes = this.nodes.map((n, j) => j).filter(mine);

				let piece = pieces();
				const anchored = [...new Set(alleyEnds.filter(mine).map(j => piece[j]))];

				if(within === false) {
					if(anchored.includes(piece[side]) === false) {
						bridge([side], nodes.filter(j => anchored.includes(piece[j])), gate.ring, within);
					}
					return;
				}

				for(const anchor of anchored) {
					if(piece[anchor] !== piece[side] && bridge(nodes.filter(j => piece[j] === piece[anchor]), [side, ...nodes].filter(j => piece[j] === piece[side]), gate.ring, within)) {
						piece = pieces();
					}
				}

			});

		}

		const component = pieces();

		// Là où une brouette pivote sans rien toucher : aucun bord d'obstacle à sa portée. La distance se prend aux quatre bords, une
		// planche en biais n'ayant pas ses coordonnées à angle droit
		const roomy = p => {

			const key = p.x +' '+ p.n;
			roomsSeen.add(key);

			if(this.rooms.has(key) === false) {
				const open = [...near(p.x - this.reach, p.x + this.reach, p.n - this.reach, p.n + this.reach)].every(o => {
					const c = SceneCrew.corners(o.firm);
					return c.every((corner, i) => G.distanceToSegment(p, corner, c[(i + 1) % 4]) >= this.reach);
				});
				this.rooms.set(key, { p, open });
			}

			return this.rooms.get(key).open;

		};

		this.roomy = this.nodes.map(({ p }) => roomy(p));

		// Une brouette n'entre que là où elle tourne à chaque bout ; à un poste d'abri, elle pivote sur place
		const wheeled = alley => alley.face
			? [0, .25, .5, .75, 1].every(k => roomy(G.lerp(this.nodes[alley.top].p, this.nodes[alley.bottom].p, k)))
			: (alley.turns !== null && alley.turns.every(n => this.roomy[n]));

		this.alleys = alleys.map(alley => ({ ...alley, component: component[alley.top], barrow: wheeled(alley) }));
		this.alleyOfLink = new Map(this.alleys.map(alley => [SceneCrew.linkKey(alley.top, alley.bottom), alley]));
		this.solids = solids;

		this.passes.forEach((pass, key) => {
			if(passesSeen.has(key) === false) {
				this.passes.delete(key);
			}
		});

		this.rooms.forEach((room, key) => {
			if(roomsSeen.has(key) === false) {
				this.rooms.delete(key);
			}
		});

	}

	/**
	 * Le réseau retracé d'après le décor du moment. Un paysan garde son passe-pied et sa route quand le passe-pied existe encore,
	 * au même endroit, qu'il y tient encore, et qu'aucun élément du décor ne barre la route ; sinon il reprend une place, comme au
	 * premier jour. Une brouette ne tient que dans un passe-pied qui la laisse tourner, et le même endroit retracé peut ne plus le
	 * faire. La route ne se juge que contre le décor : celle d'un porteur de caisse frôle les planches en pas chassés, et rien de ce
	 * qu'un geste change ne les déplace. Le réseau se retrace en entier, ses liens joignant des voisins à soixante-dix mètres et ses
	 * morceaux se comptant sur toute la structure : seuls les jugements de passage et de place loin de ce qui a bougé se reprennent.
	 */
	reroute(geometry, solids, gates) {

		// Ce qui a bougé : les rectangles du décor d'avant qui ne sont plus, et ceux d'après qui n'étaient pas
		const sign = r => [r.origin.x, r.origin.n, r.u.x, r.u.n, r.length, r.width].join(' ');
		const was = new Set(this.solids.map(sign));
		const is = new Set(solids.map(sign));
		const moved = [...this.solids.filter(r => is.has(sign(r)) === false), ...solids.filter(r => was.has(sign(r)) === false)].map(r => SceneCrew.obstacle(r, 0, r));

		// Un passage ne change que si son segment traverse ce qui a bougé, et la place d'une brouette que si ce qui a bougé est à sa
		// portée : la boite d'un lien de soixante-dix mètres en biais couvrirait la moitié de la structure
		this.passes.forEach(({ a, b }, key) => {
			if(moved.some(o => SceneCrew.spanIn(a, b, o) !== null)) {
				this.passes.delete(key);
			}
		});

		this.rooms.forEach(({ p }, key) => {
			if(moved.some(o => o.minX <= p.x + this.reach && o.maxX >= p.x - this.reach && o.minN <= p.n + this.reach && o.maxN >= p.n - this.reach)) {
				this.rooms.delete(key);
			}
		});

		const where = alley => alley.group +' '+ [alley.top, alley.bottom].map(n => this.nodes[n].p).map(p => p.x.toFixed(2) +' '+ p.n.toFixed(2)).join(' ');
		const before = new Map(this.alleys.map(alley => [alley, where(alley)]));

		this.network(geometry, solids, gates);
		this.manoeuvres.clear();
		this.placed = null;

		const after = new Map(this.alleys.map(alley => [where(alley), alley]));
		const same = alley => after.get(before.get(alley));
		const barriers = solids.map(r => SceneCrew.obstacle(r, 0, r));

		for(const farmer of this.farmers.filter(farmer => farmer.alley !== null)) {

			const alley = same(farmer.alley);
			const free = farmer.path.slice(1).every((q, i) => barriers.every(o => SceneCrew.spanIn(farmer.path[i], q, o) === null));

			// La planche qu'il allait gagner se juge sur le réseau d'avant : il la redemande
			if(farmer.due !== null) {
				farmer.due = { seat: this.seatOf(farmer) };
			} else if(farmer.move !== null) {
				farmer.move = { seat: this.seatOf(farmer) };
			}

			if(alley !== undefined && free && this.fits(farmer, alley)) {

				farmer.alley = alley;
				farmer.task = (farmer.task === null) ? null : { ...farmer.task, alley };
				farmer.through = farmer.through.map(same).filter(through => through !== undefined);

			} else if(farmer.on) {
				this.post(farmer, this.seatOf(farmer));
			} else {
				// Il s'effaçait d'une place qui n'existe plus ou qui ne lui laisse plus tourner sa brouette : rappelé, il en reprendra une
				farmer.shown = 0;
			}

		}

	}

	/**
	 * Les planches d'un même jardin rangées côte à côte, même sens et même départ : leurs passe-pieds courent entre elles. Chaque
	 * planche y porte sa place en travers (w0, w1) et en long (u0, u1), depuis l'origine du groupe.
	 */
	static groups(beds) {

		const G = ScenePlanGeometry;
		const groups = new Map();

		for(const bed of beds) {

			const turn = Math.round(Math.atan2(bed.u.n, bed.u.x) * 100);
			const hand = Math.sign(bed.u.x * bed.w.n - bed.u.n * bed.w.x);
			const start = Math.round(G.dot(bed.origin, bed.u));
			const key = bed.plot +' '+ turn +' '+ hand +' '+ start;

			if(groups.has(key) === false) {
				groups.set(key, { key, zone: bed.zone, origin: bed.origin, u: bed.u, w: bed.w, beds: [] });
			}

			const group = groups.get(key);
			const offset = G.sub(bed.origin, group.origin);
			const w0 = G.dot(offset, group.w);
			const u0 = G.dot(offset, group.u);

			group.beds.push({ id: bed.id, w0, w1: w0 + bed.width, u0, u1: u0 + bed.length });

		}

		for(const group of groups.values()) {
			group.beds.sort((a, b) => a.w0 - b.w0);
		}

		return groups.values();

	}

	static obstacle(r, margin, firm) {
		const c = SceneCrew.corners(r);
		return { r, margin, firm, greenhouse: firm !== r, minX: Math.min(...c.map(p => p.x)), maxX: Math.max(...c.map(p => p.x)), minN: Math.min(...c.map(p => p.n)), maxN: Math.max(...c.map(p => p.n)) };
	}

	static corners(r) {
		const G = ScenePlanGeometry;
		const far = G.add(r.origin, G.mul(r.u, r.length));
		return [r.origin, far, G.add(far, G.mul(r.w, r.width)), G.add(r.origin, G.mul(r.w, r.width))];
	}

	/**
	 * La part d'un segment prise dans l'emprise d'un obstacle, en fractions de sa longueur, ou null s'il passe à côté.
	 */
	static spanIn(a, b, o) {

		if(Math.max(a.x, b.x) < o.minX || Math.min(a.x, b.x) > o.maxX || Math.max(a.n, b.n) < o.minN || Math.min(a.n, b.n) > o.maxN) {
			return null;
		}

		const r = o.r;
		const m = o.margin;
		const ca = SceneCrew.coordinates(a, r);
		const cb = SceneCrew.coordinates(b, r);

		let k0 = 0;
		let k1 = 1;

		for(const [p0, p1, lo, hi] of [[ca[0], cb[0], m, r.length - m], [ca[1], cb[1], m, r.width - m]]) {

			const d = p1 - p0;

			if(Math.abs(d) < 1e-9) {
				if(p0 < lo || p0 > hi) {
					return null;
				}
				continue;
			}

			let ka = (lo - p0) / d;
			let kb = (hi - p0) / d;

			if(ka > kb) {
				[ka, kb] = [kb, ka];
			}

			k0 = Math.max(k0, ka);
			k1 = Math.min(k1, kb);

			if(k0 >= k1) {
				return null;
			}

		}

		return [k0, k1];

	}

	// Les coordonnées d'un point le long et en travers d'un rectangle, ses côtés pouvant ne pas être tout à fait d'équerre
	static coordinates(p, r) {
		const d = ScenePlanGeometry.sub(p, r.origin);
		const det = r.u.x * r.w.n - r.u.n * r.w.x;
		return [(d.x * r.w.n - d.n * r.w.x) / det, (r.u.x * d.n - r.u.n * d.x) / det];
	}

	// Le cap d'un tronçon de route. Un point peut imposer le sien (face) : le porteur d'une caisse y va en pas chassés, tourné comme
	// sa caisse et non comme ses pas
	static legYaw(from, to) {
		return to.face ?? SceneCrew.heading(ScenePlanGeometry.sub(to, from));
	}

	// Le buste qui porte la caisse devance les jambes vers la route, d'au plus CRATE_TWIST
	static crateTwist(farmer) {
		return Math.max(-SceneCrew.CRATE_TWIST, Math.min(SceneCrew.CRATE_TWIST, SceneCrew.turnSide(farmer.heading, farmer.facing)));
	}

	// Ce dont un point entre dans la planche qui le contient le plus, négatif hors de toute planche. Le calcul de coordinates(), sans
	// objet ni tableau : un seul coude serré (crateManoeuvre) passe ici des dizaines de milliers de fois
	static bedDepth(x, n, beds) {

		let depth = -Infinity;

		for(const { origin, u, w, length, width } of beds) {
			const dx = x - origin.x;
			const dn = n - origin.n;
			const det = u.x * w.n - u.n * w.x;
			const along = (dx * w.n - dn * w.x) / det;
			const across = (u.x * dn - u.n * dx) / det;
			depth = Math.max(depth, Math.min(along, length - along, across, width - across));
		}

		return depth;

	}

	/**
	 * Ce que la caisse tenue a de trop dans les planches, son porteur en `p` et tourné vers `yaw` : ce dont ses coins et le milieu de
	 * ses côtés y entrent, au-delà de ce qu'elle peut frôler et de ce dont le porteur y est lui-même.
	 */
	crateExcess(p, yaw, beds) {

		// Devant lui (sin, -cos), à sa droite (-cos, -sin)
		const sin = Math.sin(yaw);
		const cos = Math.cos(yaw);
		const x = p.x + sin * this.crateHeld;
		const n = p.n - cos * this.crateHeld;

		let depth = -Infinity;

		for(const probe of SceneCrew.CRATE_PROBES) {
			const ahead = probe[0] * SceneCrew.CRATE_LONG * this.scale;
			const right = probe[1] * this.crateWide;
			depth = Math.max(depth, SceneCrew.bedDepth(x + (sin * ahead - cos * right), n - (cos * ahead + sin * right), beds));
		}

		return depth - Math.max(SceneCrew.CRATE_GRAZE, SceneCrew.bedDepth(p.x, p.n, beds) + this.shoulder / 2);

	}

	// La route d'un porteur de caisse, ses coudes remplacés par leur manœuvre
	crateRoute(path) {

		const G = ScenePlanGeometry;
		const out = [path[0]];

		for(let i = 1; i < path.length; i++) {

			const from = out.at(-1);
			const corner = path[i];
			const next = path[i + 1];
			const bends = (next !== undefined && G.length(G.sub(corner, from)) > 1e-6 && G.length(G.sub(next, corner)) > 1e-6 && SceneCrew.turnGap(SceneCrew.legYaw(corner, next), SceneCrew.legYaw(from, corner)) > SceneCrew.CRATE_TURN);

			out.push(...(bends ? this.crateManoeuvre(from, corner, next) : [corner]));

		}

		return out;

	}

	/**
	 * Le geste d'un porteur de caisse à un coude de sa route, de `from` à `next` par `corner` : les points à suivre jusqu'à son second
	 * pivot compris. Il marche de face jusqu'au premier pivot, passe le nœud en pas chassés tourné comme sa caisse, pivote une seconde
	 * fois si cette orientation n'est pas celle de la suite, et repart de face. Le sens de chaque pivot se choisit, le plus court
	 * n'étant pas toujours le plus libre, et les points de pivot sont pris sur la route elle-même : le tracé que les autres évitent
	 * (leave) ne change pas. Chaque geste se juge sur tout son long par ce que la caisse a de trop (crateExcess), au pire de ses
	 * instants puis en tout. Le cas courant, un seul pivot au plus près du nœud, se prend dès qu'elle n'a rien de trop : la recherche
	 * complète ne sert qu'aux coudes serrés, et un geste ne s'y juge que tant qu'il peut encore l'emporter (`lost`).
	 */
	crateManoeuvre(from, corner, next) {

		const G = ScenePlanGeometry;
		const C = SceneCrew;
		const inLength = G.length(G.sub(corner, from));
		const outLength = G.length(G.sub(next, corner));
		const inYaw = C.heading(G.sub(corner, from));
		const outYaw = C.heading(G.sub(next, corner));

		// Seul compte ce qui est à portée du nœud : le départ d'un tronçon plus long que la manœuvre n'y change rien
		const key = [corner.x, corner.n, inYaw, outYaw, Math.min(inLength, C.CRATE_MANOEUVRE + 1), Math.min(outLength, C.CRATE_MANOEUVRE + 1)].map(z => z.toFixed(2)).join();

		if(this.manoeuvres.has(key)) {
			return this.manoeuvres.get(key);
		}

		const inDirection = G.mul(G.sub(corner, from), 1 / inLength);
		const outDirection = G.mul(G.sub(next, corner), 1 / outLength);
		const reach = C.CRATE_MANOEUVRE + this.crateHeld + C.CRATE_LONG * this.scale + this.crateWide;

		const beds = this.beds.filter(bed => {
			const [along, across] = C.coordinates(corner, bed);
			return Math.hypot(Math.max(0, -along, along - bed.length), Math.max(0, -across, across - bed.width)) < reach;
		});

		const none = { worst: -Infinity, total: 0 };

		// À quoi se compare un geste avant qu'on en tienne un : `any`, que tous battent, et `clear`, que seul bat celui où elle n'a rien
		// de trop
		const any = { worst: Infinity, total: Infinity };
		const clear = { worst: -C.CRATE_MANOEUVRE_SLACK, total: Infinity };

		const cost = (...parts) => ({ worst: Math.max(...parts.map(part => part.worst)), total: parts.reduce((sum, part) => sum + part.total, 0) });

		// Vrai quand better() écarte `a` devant `kept`, même si `a` n'est jugé qu'en partie : son pire et son total ne font que monter
		const lost = (a, kept) => a.worst > kept.worst + C.CRATE_MANOEUVRE_SLACK
			|| (a.worst >= kept.worst - C.CRATE_MANOEUVRE_SLACK && a.total > kept.total + C.CRATE_MANOEUVRE_SLACK);

		// steps + 1 instants, ce que la caisse a de trop à l'instant k étant at(k / steps), jusqu'à celui où le geste est perdu
		const gesture = (steps, at, kept) => {

			const judged = { ...none };

			for(let k = 0; k <= steps && lost(judged, kept) === false; k++) {
				const excess = at(k / steps);
				judged.worst = Math.max(judged.worst, excess);
				judged.total += Math.max(0, excess);
			}

			return judged;

		};

		const line = (a, b, yaw, kept) => gesture(Math.max(1, Math.ceil(G.length(G.sub(b, a)) / C.CRATE_MANOEUVRE_STEP)), k => this.crateExcess(G.lerp(a, b, k), yaw, beds), kept);

		// À un centimètre près sur le pire, puis sur le total, le geste le plus simple
		const better = (a, b, simpler) => a.worst < b.worst - C.CRATE_MANOEUVRE_SLACK || (a.worst <= b.worst + C.CRATE_MANOEUVRE_SLACK
			&& (a.total < b.total - C.CRATE_MANOEUVRE_SLACK || (a.total <= b.total + C.CRATE_MANOEUVRE_SLACK && simpler(a, b))));

		// Le pivot sur place de a à b, dans le sens le plus libre : sa rotation, signée, et ce que la caisse a de trop en la faisant.
		// `kept` est le geste entier à battre
		const pivot = (p, a, b, kept) => {

			const short = C.turnSide(b, a);

			if(Math.abs(short) < 1e-6) {
				return { rotation: 0, ...none };
			}

			const turn = (rotation, kept) => ({ rotation, ...gesture(Math.ceil(Math.abs(rotation) / C.CRATE_MANOEUVRE_ANGLE), k => this.crateExcess(p, a + rotation * k, beds), kept) });

			// Les deux sens se départagent à un centimètre près : le premier se juge jusqu'à un centimètre de plus que ce qui le perd, sans
			// quoi le sens pris pourrait changer. Le second n'a plus qu'à battre le premier
			const limit = { worst: kept.worst + C.CRATE_MANOEUVRE_SLACK, total: Infinity };
			const near = turn(short, limit);
			const far = turn(short - Math.sign(short) * 2 * Math.PI, (near.worst > limit.worst) ? limit : near);

			return better(far, near, () => false) ? far : near;

		};

		const places = (length, direction, sign) => {

			const list = [];
			const last = Math.max(0, Math.min(C.CRATE_MANOEUVRE, length - C.CRATE_MANOEUVRE_STEP));

			for(let s = 0; s <= last + 1e-9; s += C.CRATE_MANOEUVRE_STEP) {
				list.push({ s, at: G.add(corner, G.mul(direction, sign * s)) });
			}

			return list;

		};

		const start = G.sub(corner, G.mul(inDirection, Math.min(inLength, C.CRATE_MANOEUVRE)));
		const end = G.add(corner, G.mul(outDirection, Math.min(outLength, C.CRATE_MANOEUVRE)));
		const before = places(inLength, inDirection, -1);
		const after = places(outLength, outDirection, 1);

		// Le pivot est le plus long à juger : il ne l'est que si la marche laisse une chance au geste
		const firstAt = (place, yaw, kept) => {
			place.approach ??= line(start, place.at, inYaw, any);
			const across = line(place.at, corner, yaw, kept);
			const turn = lost(cost(place.approach, across), kept) ? none : pivot(place.at, inYaw, yaw, kept);
			return { ...place, turn, ...cost(place.approach, turn, across) };
		};

		const secondAt = (place, yaw, kept) => {
			place.leave ??= line(place.at, end, outYaw, any);
			const across = line(corner, place.at, yaw, kept);
			const turn = lost(cost(place.leave, across), kept) ? none : pivot(place.at, yaw, outYaw, kept);
			return { ...place, turn, ...cost(place.leave, turn, across) };
		};

		const option = (yaw, first, second, pivots) => ({ yaw, first, second, ...cost(first, second), pivots, s: first.s + second.s });

		let best = null;

		for(const place of before) {
			const candidate = option(outYaw, firstAt(place, outYaw, clear), secondAt(after[0], outYaw, clear), 1);
			if(candidate.worst <= 0) {
				best = candidate;
				break;
			}
		}

		if(best === null) {
			for(const place of after) {
				const candidate = option(inYaw, firstAt(before[0], inYaw, clear), secondAt(place, inYaw, clear), 1);
				if(candidate.worst <= 0) {
					best = candidate;
					break;
				}
			}
		}

		if(best === null) {

			best = any;

			// L'orientation qui passe le nœud : celle de la suite, puis celle d'où il vient, puis toutes les autres
			const yaws = [outYaw, inYaw, ...Array.from({ length: C.CRATE_MANOEUVRE_YAWS }, (_, i) => inYaw + (i + 1) * 2 * Math.PI / (C.CRATE_MANOEUVRE_YAWS + 1))];
			const nearest = (places, judge) => places.reduce((kept, place) => {
				const candidate = judge(place, kept);
				return better(candidate, kept, (a, b) => a.s < b.s) ? candidate : kept;
			}, any);

			yaws.forEach((yaw, index) => {

				// Où qu'il pivote, il passe le nœud tourné ainsi
				if(lost({ worst: this.crateExcess(corner, yaw, beds), total: 0 }, best)) {
					return;
				}

				const first = nearest(before, (place, kept) => firstAt(place, yaw, kept));

				if(lost(first, best)) {
					return;
				}

				const candidate = option(yaw, first, nearest(after, (place, kept) => secondAt(place, yaw, kept)), (index === 0 ? 0 : 1) + (index === 1 ? 0 : 1));

				if(better(candidate, best, (a, b) => a.pivots < b.pivots || (a.pivots === b.pivots && a.s < b.s))) {
					best = candidate;
				}

			});

		}

		// Un point sans face se rejoint de face ; un point qui en porte une se rejoint tourné ainsi, en pas chassés, ou sur place s'il
		// est là où le paysan se tient. Un pivot de plus d'un demi-tour passe par son milieu, pour se faire dans le sens choisi et non
		// dans le plus court
		const { yaw, first, second } = best;
		const points = [{ x: first.at.x, n: first.at.n }];

		const turnAt = (at, turn, origin) => {
			if(Math.abs(turn.rotation) > Math.PI) {
				points.push({ x: at.x, n: at.n, face: origin + turn.rotation / 2 });
			}
		};

		turnAt(first.at, first.turn, inYaw);
		points.push({ x: corner.x, n: corner.n, face: yaw });

		if(second.s > 0) {
			points.push({ x: second.at.x, n: second.at.n, face: yaw });
		}

		turnAt(second.at, second.turn, yaw);

		const kept = points.filter((point, i) => i === 0 || point.face !== points[i - 1].face || G.length(G.sub(point, points[i - 1])) > 1e-6);
		this.manoeuvres.set(key, kept);

		return kept;

	}

	static linkKey(i, j) {
		return Math.min(i, j) +' '+ Math.max(i, j);
	}

	// Le cap d'une direction du plan, l'inverse d'ahead() : la scène porte n en -z
	static heading(direction) {
		return Math.atan2(direction.x, -direction.n);
	}

	static turnSide(to, from) {
		return Math.atan2(Math.sin(to - from), Math.cos(to - from));
	}

	static turnGap(to, from) {
		return Math.abs(SceneCrew.turnSide(to, from));
	}

	static crosses(a, b, c, d) {
		const side = (p, q, r) => (q.x - p.x) * (r.n - p.n) - (q.n - p.n) * (r.x - p.x);
		return side(a, b, c) * side(a, b, d) < 0 && side(c, d, a) * side(c, d, b) < 0;
	}

	static segmentGap(a, b, c, d) {
		const G = ScenePlanGeometry;
		return SceneCrew.crosses(a, b, c, d) ? 0 : Math.min(G.distanceToSegment(a, c, d), G.distanceToSegment(b, c, d), G.distanceToSegment(c, a, b), G.distanceToSegment(d, a, b));
	}

	build(baked, i) {

		const { role, body: slug } = SceneCrew.CAST[i % SceneCrew.CAST.length];

		return this.mount(baked, i, role, this.figure.assemble(baked, slug, this.material, { tool: SceneCrew.isTool(role) }));

	}

	/**
	 * L'avatar du rang `rank` de `plan.team`, monté au premier jour où il paraît puis gardé, sur le modèle que `buildModels()` a
	 * construit, ou construit ici, au prix de quelques images, quand il paraît avant.
	 */
	actor(rank) {

		if(this.actors.has(rank) === false) {

			const avatar = this.avatars.team[rank];
			avatar.model ??= SceneCrew.buildModel(this.avatars.loaded, avatar);

			const farmer = this.mountActor(rank);

			this.actors.set(rank, farmer);
			this.farmers.push(farmer);

		}

		return this.actors.get(rank);

	}

	/**
	 * Monte l'avatar du rang `rank` sur son modèle. Un modèle téléversé vient d'un fichier que la scène n'a pas fait : l'objet
	 * qu'elle lui donne peut lever sur un corps dont les bras ne le tiennent pas (`hold()`, figure.js). Il garde alors son modèle
	 * les mains nues (`BARE`), et ne cède la place à la composition de son auteur que si ce montage lève aussi : l'échec reste à ce
	 * personnage, la scène ne tombe pas. Une composition qui lève est un défaut du produit, qui remonte.
	 */
	mountActor(rank) {

		const avatar = this.avatars.team[rank];
		const role = SceneCrew.AVATAR_ROLES[rank % SceneCrew.AVATAR_ROLES.length];

		if(avatar.model.uploaded === true) {

			for(const tried of [role, SceneCrew.BARE]) {
				try {
					return this.mountModel(rank, tried);
				} catch(error) {
					console.error(error);
				}
			}

			avatar.model = SceneCrew.compose(this.avatars.loaded, avatar.fiche);

		}

		return this.mountModel(rank, role);

	}

	// L'avatar du rang `rank` monté sur son modèle pour le rôle `role`
	mountModel(rank, role) {
		return this.mount(this.baked, SceneCrew.MAX + rank, role, this.avatars.loaded.figure.assemble(this.avatars.team[rank].model, 'avatar', this.material));
	}

	// Monte le paysan `i` sur son corps `body`, avec ce qu'il porte en promenade
	mount(baked, i, role, body) {

		const THREE = this.THREE;
		const root = body.root;
		root.visible = false;

		const shadow = new THREE.Mesh(this.shadowGeometry, this.shadowMaterial);
		shadow.renderOrder = 1;
		root.add(shadow);

		const farmer = { key: i, role: null, own: role, uploaded: this.isUploaded(i), gear: {}, body, root, shadow, crate: null, barrow: null, push: null, hold: null, on: false, shown: 0, goal: 0, r: this.random(i), at: { x: 0, n: 0 }, path: [], through: [], alley: null, task: null, due: null, move: null, pose: 'stand', work: 'stand', pick: null, heading: 0, facing: 0, walkPhase: i, wait: 0, held: 0, retry: 0, steps: 0, stint: 0, last: null, toward: 1, stay: 0, drop: 0, lift: 0, soil: 0, picked: null, content: null, fill: 0 };

		if(body.tool !== null) {
			this.tools[role] ??= SceneCrew.toolOf(THREE, body, role);
			body.tool.mesh.removeFromParent();
			body.tool = null;
		}

		this.equip(farmer, role);
		this.parent.add(root);

		return farmer;

	}

	static isTool(role) {
		return role === 'hoe' || role === 'fork';
	}

	// Le modèle qu'un membre a téléversé : ses bras ne sont pas ceux pour qui les outils sont faits
	isUploaded(key) {
		return key >= SceneCrew.MAX && this.avatars.team[key - SceneCrew.MAX].model.uploaded === true;
	}

	/**
	 * Met `role` dans les mains du paysan et range ce qu'il tenait. Ce qu'il porte se monte à la première semaine qui le demande,
	 * puis se garde, hors de son corps tant qu'il est rangé : une prise se mesure sur tout ce qui pend du bras (`hold()`, figure.js).
	 */
	equip(farmer, role) {

		if(farmer.role === role) {
			return;
		}

		farmer.gear[farmer.role]?.mesh?.removeFromParent();
		farmer.gear[role] ??= this.gear(farmer, role);

		const { mesh, holder, crate = null, hold = null, barrow = null, push = null, tool = null } = farmer.gear[role];

		if(mesh !== null) {
			holder.add(mesh);
		}

		Object.assign(farmer, { role, crate, hold, barrow, push });
		farmer.body.tool = tool;

	}

	// Ce que le paysan prend en main pour `role`, et l'os qui le porte
	gear({ key, body }, role) {

		const THREE = this.THREE;

		// Effacé, son corps est réduit à rien, et une prise ne s'y mesure pas : la prochaine image lui rend l'échelle de son fondu
		body.root.scale.setScalar(this.scale);
		// Une prise se mesure bras tendus : il a pu ranger sa houe les coudes pliés
		this.figure.pose(body, 'stand');
		body.root.updateMatrixWorld(true);

		if(role === 'crate') {

			const crate = this.figure.prop(this.baked, 'caisse', this.material, { contenu: SceneCrew.CRATE_CONTENTS[key % SceneCrew.CRATE_CONTENTS.length] });
			crate.geometry.computeBoundingBox();
			const size = crate.geometry.boundingBox.getSize(new THREE.Vector3());
			this.crateScale = 2 * SceneCrew.CRATE_LONG / size.x;
			crate.scale.setScalar(this.crateScale);

			const hold = this.figure.hold(body, crate);

			// Les mesures de l'équipe ne retiennent qu'une caisse tenue : un essai que `hold()` refuse n'en laisse aucune. Une caisse
			// tenue plus loin que les précédentes change les manœuvres déjà jugées aux coudes
			const held = Math.max(this.crateHeld, hold.depth * this.scale);
			const wide = Math.max(this.crateWide, SceneCrew.CRATE_LONG * size.z / size.x * this.scale);

			if(held !== this.crateHeld || wide !== this.crateWide) {
				this.crateHeld = held;
				this.crateWide = wide;
				this.manoeuvres.clear();
			}

			return { mesh: crate, holder: body.torso, crate, hold, garnish: crate.geometry };

		} else if(role === 'barrow') {
			const { barrow, push } = SceneCrew.wheel(THREE, this.figure, this.baked, body, this.material);
			return { mesh: barrow, holder: body.root, barrow, push, garnish: barrow.geometry };
		} else if(SceneCrew.isTool(role)) {
			return this.lend(body, role);
		} else {
			return { mesh: null };
		}

	}

	/**
	 * Ce que cueille le paysan à sa planche, dans ce qu'il tient ou pousse : vide quand il commence une planche ou une autre culture, et
	 * gardé tant qu'il y reste, d'un tour ou d'une semaine à l'autre. Immobile, l'équipe le montre plein : rien ne s'y remplirait.
	 */
	gather(farmer) {

		const { bed } = farmer.task;
		const content = this.load(farmer.task, farmer.key);

		if(this.still) {
			farmer.fill = SceneCrew.FILL_LEVELS;
		} else if(bed !== farmer.picked || content?.key !== farmer.content?.key) {
			farmer.fill = 0;
		}

		farmer.picked = bed;
		farmer.content = content;
		this.show(farmer);

	}

	// Met dans ce qu'il porte le palier où il en est, ou ce que porte le modèle quand il n'a rien cueilli. Qui part se promener, sa récolte
	// finie, la garde avec lui (`follow()`)
	show(farmer) {

		const { role, content } = farmer;
		const { mesh, garnish = null } = farmer.gear[role];

		if(garnish !== null) {
			mesh.geometry = (content === null) ? garnish : this.filled(role, content, SceneCrew.level(farmer));
		}

	}

	// Le palier où en est ce que porte un paysan, de 0, vide, à FILL_LEVELS, plein
	static level({ fill }) {
		return Math.round(fill);
	}

	/**
	 * La caisse ou la brouette, `role`, garnie de `content` au palier `level`, de 0, vide, à `FILL_LEVELS`, pleine : le modèle sans ce
	 * qu'il porte, un fond, et le tas (`content.heap()`). Faite au premier besoin et gardée jusqu'à la fermeture de la scène.
	 */
	filled(role, content, level) {

		const key = role +' '+ level +' '+ ((level === 0) ? '' : content.key);

		if(this.loads.has(key) === false) {

			const { THREE } = this;
			const full = (level === SceneCrew.FILL_LEVELS);
			const { y, z, long, wide, least = 1, crown = 0, share = 1 } = SceneCrew.FILL_ROOMS[role][level];
			const crate = (role === 'crate');
			const pieces = [this.vessel(role, full)];
			const green = new THREE.Color('#2f7d3d');
			let bed = crate ? new THREE.Color('#593c28') : green.clone().multiplyScalar(.8);

			if(level > 0) {

				// La longueur d'une caisse est le côté x de son modèle, celle d'une brouette son côté z
				const scale = this.scale * (crate ? this.crateScale : 1);
				const heap = content.heap({ long: long * scale, wide: wide * scale, crown: crown * scale, share, least, most: SceneCrew.FILL_MOST });

				pieces.push(heap.rotateY(crate ? 0 : Math.PI / 2).scale(1 / scale, 1 / scale, 1 / scale).translate(0, y, z));

				if(share === 1) {
					bed = heap.userData.tint.clone().multiplyScalar(.6);
				}

			}

			// Le fond, à la couleur du tas quand il le couvre : entre deux pièces, on voit celles du dessous. Celui d'une brouette pleine la
			// ferme, son bord compris
			if(crate === false && full) {
				[green, bed].forEach((color, i) => pieces.push(SceneCrew.painted(THREE, SceneCrew.octagon(THREE, SceneCrew.BARROW_EDGES[i]).translate(0, SceneCrew.BARROW_RIM + i * .004, z), color)));
			} else {
				const [x, n] = crate ? (full ? [.86, .56] : [.9, .6]) : [.48, .64];
				pieces.push(SceneCrew.painted(THREE, new THREE.PlaneGeometry(x, n).rotateX(-Math.PI / 2).translate(0, y, z), bed));
			}

			this.loads.set(key, this.addons.mergeGeometries(pieces));

		}

		return this.loads.get(key);

	}

	/**
	 * Le modèle d'un contenant sans ce qu'il porte ni les faces que personne ne voit : le dessous d'une brouette, sa cuve et son bord
	 * quand elle est pleine, que son fond remplace, le dessus d'une caisse quand elle ne l'est pas. Une caisse ouverte montre alors ses
	 * parois du dedans.
	 */
	vessel(role, full) {

		const { THREE } = this;
		const { attributes } = this.figure.prop(this.baked, (role === 'crate') ? 'caisse' : 'brouette', this.material).geometry;
		const soil = new THREE.Color(SceneCrew.BARROW_SOIL);
		const kept = [];

		for(let i = 0; i < attributes.position.count; i += 3) {

			const low = Math.min(...[0, 1, 2].map(k => attributes.position.getY(i + k)));
			const up = attributes.normal.getY(i);

			const hidden = (role === 'crate') ?
				low > SceneCrew.CRATE_LID + (full ? .001 : -.001) :
				up < -.9 || Math.abs(attributes.color.getX(i) - soil.r) + Math.abs(attributes.color.getY(i) - soil.g) < .01 || (full && low > SceneCrew.BARROW_FLOOR && up > .5);

			if(hidden === false) {
				kept.push(i, i + 1, i + 2);
			}

		}

		const vessel = new THREE.BufferGeometry();

		for(const name of ['position', 'normal', 'color']) {
			const { array } = attributes[name];
			vessel.setAttribute(name, new THREE.Float32BufferAttribute(kept.flatMap(i => [array[i * 3], array[i * 3 + 1], array[i * 3 + 2]]), 3));
		}

		if(role === 'barrow' || full) {
			return vessel;
		}

		const walls = [[.9, .6, 0], [.6, .9, Math.PI / 2], [.9, .6, Math.PI], [.6, .9, -Math.PI / 2]]
			.map(([width, depth, turn]) => SceneCrew.painted(THREE, new THREE.PlaneGeometry(width, SceneCrew.CRATE_LID).translate(0, SceneCrew.CRATE_LID / 2, -depth / 2).rotateY(turn), new THREE.Color('#8f6a48')));

		return this.addons.mergeGeometries([vessel, ...walls]);

	}

	// Un octogone couché, un rectangle aux coins coupés
	static octagon(THREE, [wide, long, cut]) {

		const points = [[wide, long - cut], [wide - cut, long], [cut - wide, long], [-wide, long - cut], [-wide, cut - long], [cut - wide, -long], [wide - cut, -long], [wide, cut - long]];

		return new THREE.ShapeGeometry(new THREE.Shape(points.map(([x, z]) => new THREE.Vector2(x, z)))).rotateX(-Math.PI / 2);

	}

	// Une pièce à une couleur unie, au format des modèles que `figure.prop()` fond
	static painted(THREE, piece, { r, g, b }) {

		const painted = piece.toNonIndexed();
		painted.deleteAttribute('uv');
		painted.setAttribute('color', new THREE.Float32BufferAttribute(Array.from({ length: painted.attributes.position.count }, () => [r, g, b]).flat(), 3));

		return painted;

	}

	/**
	 * L'outil que porte le modèle d'un corps, pour l'équipe entière : sa géométrie dans le repère du bras gauche, comment ce bras le
	 * tourne en marchant (`quaternion`), `grip`, le point du manche que le poing serre alors, et `haft`, ce par quoi les deux mains le
	 * tiennent au travail (`figure.pose()`) : le haut du manche, sa direction depuis le fer, et le bas du fer une fois le manche couché.
	 */
	static toolOf(THREE, { fists, tool: { mesh, quaternion, position, along, top } }, role) {

		const { geometry } = mesh;
		const points = Array.from({ length: geometry.attributes.position.count }, (_, i) => new THREE.Vector3().fromBufferAttribute(geometry.attributes.position, i));
		const depth = ({ y, z }) => y * Math.cos(SceneCrew.TOOL_LEAN) + z * Math.sin(SceneCrew.TOOL_LEAN);
		const bottom = Math.min(...points.map(depth));
		const low = points.filter(point => depth(point) < bottom + .01);

		return {
			geometry,
			quaternion,
			grip: fists[1].clone().sub(position).applyQuaternion(quaternion.clone().invert()),
			haft: {
				high: top.clone().addScaledVector(along, -SceneCrew.TOOL_END[role]),
				along,
				tip: low.reduce((sum, point) => sum.add(point), new THREE.Vector3()).divideScalar(low.length)
			}
		};

	}

	/**
	 * Un outil de l'équipe dans le bras gauche de `body`, son manche dans le poing en marchant et dans les deux au travail.
	 */
	lend(body, role) {

		const { geometry, quaternion, grip, haft } = this.tools[role];
		const mesh = new this.THREE.Mesh(geometry, this.material);

		return { mesh, holder: body.bones.brasG, tool: { mesh, quaternion, position: body.fists[1].clone().sub(grip.clone().applyQuaternion(quaternion)), haft } };

	}

	/**
	 * La brouette que pousse `body`, montée sur son corps depuis la paire `baked`, et la prise de ses bras sur les poignées, que
	 * `figure.pose()` lit en `push` : celle d'un paysan de l'équipe, et celle du pousseur du bourg (`TownPeople`).
	 */
	static wheel(THREE, figure, baked, body, material) {

		const barrow = figure.prop(baked, 'brouette', material);
		body.root.add(barrow);

		// Le bout de chaque poignée, côté -X puis +X : le milieu de ce qui dépasse le plus en arrière, de part et d'autre de l'axe
		const positions = barrow.geometry.attributes.position;
		const points = Array.from({ length: positions.count }, (_, k) => new THREE.Vector3().fromBufferAttribute(positions, k));
		const back = Math.min(...points.map(p => p.z));

		barrow.userData.ends = [-1, 1].map(side => {
			const end = points.filter(p => p.z < back + .06 && Math.sign(p.x) === side);
			return end.reduce((sum, p) => sum.add(p), new THREE.Vector3()).divideScalar(end.length);
		});

		return { barrow, push: { grips: body.arms.map((arm, k) => SceneCrew.grip(THREE, body, arm, body.fists[k], barrow)), bend: SceneCrew.BARROW_BEND } };

	}

	/**
	 * La prise d'un bras sur sa poignée, brouette poussée et buste penché : l'angle du bras en avant et en dehors, et la prise le long
	 * du longeron, depuis le bout de la poignée vers l'axe de la roue. Trois inconnues pour que le poing tombe sur le longeron, trouvées
	 * par la méthode de Newton.
	 */
	static grip(THREE, body, arm, fist, barrow) {

		const side = Math.sign(arm.position.x);
		const end = barrow.userData.ends[side > 0 ? 1 : 0];
		const along = new THREE.Vector3(...barrow.userData.anchors.roue).sub(end).normalize();
		const tilt = new THREE.Euler(SceneCrew.BARROW_TILT, 0, 0);
		const bend = new THREE.Euler(SceneCrew.BARROW_BEND, 0, 0);
		const place = SceneCrew.place(THREE, barrow, SceneCrew.BARROW_TILT, 0);

		const gap = ([forward, outward, slide]) => fist.clone().applyEuler(new THREE.Euler(forward, 0, outward)).add(arm.position).applyEuler(bend).add(body.torso.position)
			.sub(end.clone().addScaledVector(along, slide).applyEuler(tilt).add(place)).toArray();

		let x = [-.8, side * .1, .05];

		for(let step = 0; step < 12; step++) {

			const r = gap(x);
			const columns = [0, 1, 2].map(j => gap(x.map((value, k) => (k === j) ? value + 1e-5 : value)).map((value, k) => (value - r[k]) / 1e-5));
			const jacobian = new THREE.Matrix3().set(...[0, 1, 2].flatMap(k => columns.map(column => column[k])));
			const dx = new THREE.Vector3(...r).applyMatrix3(jacobian.invert());

			x = x.map((value, k) => value - dx.getComponent(k));

		}

		return { forward: x[0], outward: x[1], slide: x[2] };

	}

	/**
	 * Où est la brouette quand elle bascule de `tilt` sur l'axe de sa roue, la roue au sol et le corps descendu de `drop`.
	 */
	static place(THREE, barrow, tilt, drop) {

		const [, y, z] = barrow.userData.anchors.roue;

		return new THREE.Vector3(0, y - (y * Math.cos(tilt) - z * Math.sin(tilt)) - drop, SceneCrew.BARROW_AHEAD + z - (y * Math.sin(tilt) + z * Math.cos(tilt)));

	}

	/**
	 * Pose la brouette de qui la pousse, en `pose`, son corps descendu de `drop`. En marchant, elle bascule sur l'axe de sa roue,
	 * qui reste au sol, et ses poignées suivent les poings quand le corps monte ou descend avec le pas : la hauteur se convertit en
	 * angle au premier ordre, sur la distance de l'axe aux poignées. À l'arrêt, elle repose sur ses pieds et sa roue.
	 */
	static tilt(THREE, barrow, pose, drop) {

		const tilt = (pose === 'walk') ? SceneCrew.BARROW_TILT + drop / (barrow.userData.anchors.roue[2] - barrow.userData.ends[0].z) : 0;

		barrow.rotation.x = tilt;
		barrow.position.copy(SceneCrew.place(THREE, barrow, tilt, drop));

	}

	/**
	 * Autant de paysans un jour donné que l'équipe du planning y compte de présents, neuf au plus.
	 */
	count(date) {
		return Math.min(SceneCrew.MAX, this.days.get(date) ?? 0);
	}

	/**
	 * Qui est là un jour donné, par la clé de chacun (`key`), dans l'ordre où ils prennent place : l'avatar de chaque présent qui en
	 * a un, à son rang, puis des corps anonymes pour les autres.
	 */
	present(date) {

		const count = this.count(date);

		if(this.avatars === null || count === 0) {
			return Array.from({ length: count }, (_, i) => i);
		}

		let anonymous = 0;

		return this.lineups.get(date).slice(0, count).map(rank => (this.avatars.team[rank] === null) ? anonymous++ : SceneCrew.MAX + rank);

	}

	// Les paysans d'un jour, chaque avatar monté au premier jour où il parait
	lineup(date) {
		return this.present(date).map(key => (key < SceneCrew.MAX) ? this.cast[key] : this.actor(key - SceneCrew.MAX));
	}

	/**
	 * Donne son travail à l'équipe. `read` rend, par lundi, les planches que le planning travaille cette semaine-là, `{ bed, series,
	 * work, crops }`, `work` parmi `WORKS`, `crops` les cultures qu'on y cueille. Sans cet appel, et les semaines sans travail, l'équipe
	 * se promène. `load` rend ce que cueille à une de ces planches le paysan d'une clé, `{ key, heap }`, `key` propre à la culture et
	 * `heap` son tas pour une place donnée (`filled()`), ou null : la caisse et la brouette gardent alors ce que porte leur modèle.
	 * `rise` rend de combien une planche dépasse du sol, en mètres.
	 *
	 * Lire une saison puis y placer l'équipe demandent chacun plus d'une image sur une grande structure : les deux se font l'un après
	 * l'autre quand la page a le temps, une fois la scène à l'écran (`update()`), et l'équipe parait ensuite, déjà au travail.
	 */
	assign(read, { load = () => null, rise = () => 0 } = {}) {

		Object.assign(this, { load, rise });

		if(this.cast.length > 0 && this.days.size > 0) {
			this.works = null;
			this.placed = null;
			this.read = read;
		}

	}

	// Lit le travail de la saison, place l'équipe, et la montre au dernier jour demandé
	engage() {

		const { read } = this;
		this.read = null;

		SceneCrew.whenIdle(() => {

			if(this.closed) {
				return;
			}

			let works = new Map();

			// Une lecture qui lève remonte à la page, sans priver la scène de son équipe, qui se promène
			try {
				works = read();
			} finally {
				SceneCrew.whenIdle(() => {

					if(this.closed) {
						return;
					}

					this.works = works;
					this.season();

					if(this.asked !== null) {
						this.staff(...this.asked);
					}

				});
			}

		});

	}

	/**
	 * Les passe-pieds d'où se fait le travail d'une semaine : pour chaque travail, chaque passe-pied qui longe une de ses planches, avec
	 * cette planche et `left`, où le travail y a été laissé par qui est entré par le haut, puis par le bas (`entry()`). Un poste d'abri
	 * n'en longe aucune, et une planche qu'aucun passe-pied ne longe ne se travaille pas.
	 */
	benches(monday, alleys) {

		const benches = new Map(SceneCrew.WORKS.map(work => [work, new Map()]));

		for(const { bed, series, work, crops = null } of this.works.get(monday) ?? []) {
			for(const alley of alleys.get(bed) ?? []) {
				if(benches.get(work).has(alley) === false) {
					benches.get(work).set(alley, { work, alley, bed, series, crops, left: [null, null] });
				}
			}
		}

		return benches;

	}

	// Les passe-pieds qui longent chaque planche
	alleysByBed() {

		const alleys = new Map();

		for(const alley of this.alleys) {
			if(alley.face === undefined) {
				for(const bed of alley.beds) {
					alleys.set(bed, [...(alleys.get(bed) ?? []), alley]);
				}
			}
		}

		return alleys;

	}

	// Les places de la saison, décidées au premier besoin et refaites quand le réseau change (`reroute()`)
	season() {
		this.placed ??= this.schedule();
		return this.placed;
	}

	/**
	 * La place de chacun, semaine par semaine : `seats`, d'un lundi vers une `Map` de la clé d'un paysan vers `{ work, alley, bed,
	 * series, crops, left }`, sans entrée pour qui n'a rien à faire, et `benches`, les passe-pieds de travail de chaque semaine (`benches()`). Un
	 * passe-pied ne se prend qu'une fois par semaine.
	 *
	 * On garde sa planche tant qu'elle a du travail, `WORK_KEEP` semaines au plus ; un travail que personne ne fait passe ensuite
	 * devant, puis le même travail que la semaine d'avant, au plus près. Chaque semaine se déduit de la précédente depuis la première
	 * de la saison : les places ne dépendent que du plan, ni du chemin pris sur la frise ni du moment où la page s'est ouverte.
	 */
	schedule() {

		if(this.works.size === 0) {
			return { seats: new Map(), benches: new Map() };
		}

		const alleys = this.alleysByBed();
		const seasonBenches = new Map();
		const middles = new Map(this.alleys.map(alley => [alley, this.pointOf(alley, .5)]));
		const weeks = new Map();

		for(const date of this.days.keys()) {
			const { year, week } = this.stage.week(date);
			const monday = this.stage.monday(year, week);
			weeks.set(monday, new Set([...(weeks.get(monday) ?? []), ...this.present(date)]));
		}

		const seats = new Map();
		const last = new Map();

		[...weeks.keys()].sort().forEach((monday, index) => {

			const benches = this.benches(monday, alleys);
			seasonBenches.set(monday, benches);
			const works = SceneCrew.WORKS.filter(work => benches.get(work).size > 0);
			const keys = [...weeks.get(monday)].sort((a, b) => a - b);
			const week = new Map();
			const taken = new Set();
			const hands = work => [...week.values()].filter(seat => seat.work === work).length;

			const give = (key, seat, since) => {
				week.set(key, seat);
				taken.add(seat.alley);
				last.set(key, { ...seat, since });
			};

			for(const key of keys) {

				const before = last.get(key);
				const kept = (before === undefined || index - before.since >= SceneCrew.WORK_KEEP) ? undefined : benches.get(before.work).get(before.alley);

				if(kept !== undefined && taken.has(kept.alley) === false) {
					give(key, kept, before.since);
				}

			}

			// Plus de travaux qui attendent que de bras libres : le dernier de ceux qui sont plusieurs au même le quitte
			for(let missing = works.filter(work => hands(work) === 0).length - (keys.length - week.size); missing > 0; missing--) {

				const spare = [...week].reverse().find(([, seat]) => hands(seat.work) > 1);

				if(spare === undefined) {
					break;
				}

				week.delete(spare[0]);
				taken.delete(spare[1].alley);

			}

			for(const key of keys.filter(key => week.has(key) === false)) {

				const before = last.get(key);
				const waiting = works.filter(work => hands(work) === 0);
				const open = list => list.flatMap(work => [...benches.get(work).values()]).filter(({ work, alley }) => taken.has(alley) === false && (alley !== before?.alley || work !== before.work));
				const first = open(waiting);
				const free = (first.length > 0) ? first : open(works);

				if(free.length === 0) {
					continue;
				}

				if(before === undefined) {
					give(key, free[Math.floor(this.random(key * 7919 + 13)() * free.length)], index);
					continue;
				}

				// Au même travail d'abord, puis dans le même morceau du réseau, puis au plus près
				const from = middles.get(before.alley);
				let nearest = null;
				let least = Infinity;

				for(const seat of free) {

					const { x, n } = middles.get(seat.alley);
					const far = Math.hypot(x - from.x, n - from.n) + (seat.alley.component === before.alley.component ? 0 : 1e4) + (seat.work === before.work ? 0 : 1e5);

					if(far < least) {
						nearest = seat;
						least = far;
					}

				}

				give(key, nearest, index);

			}

			seats.set(monday, week);

		});

		return { seats, benches: seasonBenches };

	}

	// La place du paysan la semaine montrée, null quand le planning n'a rien pour lui
	seatOf(farmer) {
		return this.season().seats.get(this.monday)?.get(farmer.key) ?? null;
	}

	// Les passe-pieds d'où se fait `work` la semaine montrée
	benchesOf(work) {
		return this.season().benches.get(this.monday)?.get(work) ?? new Map();
	}

	/**
	 * Place l'équipe du jour montré. Arrêtée, la scène montre les présents du jour choisi ; pendant la lecture, ceux du jour le plus
	 * chargé de la semaine, faute de quoi l'équipe s'effacerait chaque week-end. La semaine donne à chacun son travail et sa planche : un
	 * jour de plus dans la même semaine ne déplace personne, et une semaine de plus mène chacun à la planche suivante (`follow()`).
	 *
	 * `week` porte les sept dates de la semaine montrée, du lundi au dimanche, et `spans` quelle série tient quelle longueur de chaque
	 * planche, `{ from, to, series }` en mètres, ce que rend `MapSceneCrops.render()` : sans elle, une planche se travaille d'un bout à
	 * l'autre.
	 */
	staff(date, week, playing, speed, spans = null) {

		if(this.cast.length === 0) {
			return;
		}

		// Son travail n'est pas encore lu (`assign()`) : elle paraitra le jour montré à ce moment-là
		if(this.works === null) {
			this.asked = [date, week, playing, speed, spans];
			return;
		}

		const turned = (week[0] !== this.monday);
		const lineup = this.lineup(playing ? week.reduce((busiest, day) => (this.count(day) > this.count(busiest)) ? day : busiest) : date);

		Object.assign(this, { date, monday: week[0], playing, speed, spans });

		for(const farmer of this.farmers) {
			if(lineup.includes(farmer) === false) {
				farmer.on = false;
				farmer.due = null;
			}
		}

		// Immobile, l'équipe se replace d'un bloc à chaque jour montré : une place n'y dépend pas de celles du jour d'avant
		if(this.still) {
			this.farmers.forEach(farmer => farmer.alley = null);
		}

		for(const { farmer, seat } of this.seated(lineup)) {

			const back = (farmer.on === false);
			farmer.on = true;

			if(this.still || ((back || turned) && farmer.shown === 0)) {
				this.post(farmer, seat);
			} else if(back || turned) {
				// Rappelé avant d'avoir disparu, il a pu manquer un changement de semaine. Qui s'efface déjà finit de s'effacer, et
				// revient à sa planche de la semaine
				const fading = (farmer.goal === 0);
				farmer.due = fading ? null : { seat };
				farmer.move = fading ? { seat } : null;
				farmer.held = 0;
			}

		}

	}

	// Des paysans et leur planche de la semaine : ceux qui en ont une la prennent avant ceux qui se promènent, qui vont où il reste de
	// la place
	seated(farmers) {
		const seats = farmers.map(farmer => ({ farmer, seat: this.seatOf(farmer) }));
		return [...seats.filter(({ seat }) => seat !== null), ...seats.filter(({ seat }) => seat === null)];
	}

	/**
	 * Met tout de suite à sa place du jour montré, entier, chaque paysan au milieu d'un fondu ou pas encore parti vers elle, et retire
	 * qui s'en allait. Qui travaille, se promène ou marche déjà vers une planche de la semaine montrée ne bouge pas : personne ne saute
	 * quand la photo s'ouvre. Rend vrai quand quelqu'un a changé de place.
	 */
	finish() {

		const moving = this.farmers.filter(SceneCrew.isMoving);

		// Toutes les places qu'ils tenaient se rendent avant que l'un d'eux n'en prenne une
		for(const farmer of moving) {
			const shown = farmer.on ? 1 : 0;
			Object.assign(farmer, { alley: null, through: [], path: [], due: null, move: null, goal: shown, shown });
		}

		for(const { farmer, seat } of this.seated(moving.filter(farmer => farmer.on))) {
			this.post(farmer, seat);
		}

		return moving.length > 0;

	}

	/**
	 * L'équipe figée du mode photo, à chaque image `time` : une photo ne garde ni corps à demi effacé ni travail d'une autre semaine.
	 */
	freeze(time) {

		if(this.finish()) {
			// Une image sans durée les dessine à leur place sans avancer personne
			this.last = null;
			this.update(time);
		}

	}

	// Vrai pour qui parait, s'efface, ou n'a pas encore quitté sa planche de la semaine d'avant
	static isMoving(farmer) {

		if(farmer.on === false) {
			return farmer.shown > 0;
		}

		return farmer.shown < 1 || farmer.goal === 0 || farmer.due !== null || farmer.move !== null;

	}

	pointOf(alley, k) {
		return ScenePlanGeometry.lerp(this.nodes[alley.top].p, this.nodes[alley.bottom].p, k);
	}

	// Où se tenir pour `{ alley, k, task }` : au milieu du passe-pied, ou, au travail dans un passage large, plus près de sa planche
	placeOf({ alley, k, task }) {

		const G = ScenePlanGeometry;
		const p = this.pointOf(alley, k);

		if(task === null) {
			return p;
		}

		const bed = this.beds.find(({ id }) => id === task.bed);
		const across = G.dot(G.sub(p, bed.origin), bed.w);
		const beyond = Math.max(-across, across - bed.width) - SceneCrew.WORK_REACH;

		return (beyond > 0) ? G.add(p, G.mul(bed.w, (across < 0) ? beyond : -beyond)) : p;

	}

	// Les passe-pieds pris par les autres : celui où chacun se tient ou se rend, ceux que son trajet traverse, et celui qu'il va gagner.
	// Un passe-pied ne se partage pas, on ne s'y croise pas sans marcher sur la planche
	taken(farmer) {

		const taken = new Set();

		for(const other of this.farmers.filter(other => other !== farmer)) {

			if(SceneCrew.holds(other)) {
				[other.alley, ...other.through].forEach(alley => taken.add(alley));
			}

			const next = (other.due ?? other.move)?.seat ?? null;

			if(other.on && next !== null) {
				taken.add(next.alley);
			}

		}

		return taken;

	}

	// Un paysan tient sa place dès qu'on la lui donne et tant qu'on l'y voit : effacé, il l'a rendue
	static holds(farmer) {
		return farmer.shown > 0 || (farmer.on && farmer.move === null);
	}

	fits(farmer, alley) {
		return farmer.role !== 'barrow' || alley.barrow;
	}

	// Une brouette ou une caisse dépasse du corps : la place à laisser autour de qui en a une se compte jusqu'au bout de ce qu'il tient
	reachOf(farmer) {
		if(farmer.role === 'barrow') {
			return this.reach;
		} else if(farmer.role === 'crate') {
			return this.crateHeld + SceneCrew.CRATE_LONG * this.scale;
		} else {
			return 0;
		}
	}

	ahead(farmer) {
		return { x: Math.sin(farmer.facing), n: -Math.cos(farmer.facing) };
	}

	/**
	 * Les passe-pieds de `alleys`, et ses postes d'abri seulement quand il n'a qu'eux. Au poste, on se tient dans l'herbe face à la
	 * bâche, loin de toute planche : on n'y travaille que faute de passe-pied qui convienne, sur une structure toute sous abri par
	 * exemple.
	 */
	static alleysFirst(alleys) {
		const open = alleys.filter(alley => alley.face === undefined);
		return (open.length > 0) ? open : alleys;
	}

	// Ce qu'un paysan a en main pour un travail. Qui se promène avec sa brouette cueille avec, là où elle tourne ; qui a un modèle
	// téléversé bine et épand les mains nues, accroupi
	roleFor(farmer, { work, alley }) {

		if(work === 'harvest') {
			return (farmer.own === 'barrow' && alley.barrow) ? 'barrow' : 'crate';
		}

		return (work === 'plant' || farmer.uploaded) ? SceneCrew.BARE : work;

	}

	/**
	 * Met un paysan à sa planche de la semaine, `seat`, avec ce qu'elle demande en main, ou en promenade quand elle est nulle. Une
	 * planche dont un autre tient déjà le passe-pied laisse la place à la plus proche au même travail.
	 */
	post(farmer, seat) {

		farmer.due = null;
		farmer.move = null;
		farmer.path = [];
		farmer.through = [];
		farmer.held = 0;
		farmer.stay = 0;
		farmer.steps = 0;
		farmer.last = null;
		farmer.content = null;
		farmer.r = this.random(Number(this.monday.replaceAll('-', '')) * 31 + farmer.key);

		const task = (seat === null) ? null : this.open(farmer, seat);
		farmer.task = task;

		if(task === null) {
			this.equip(farmer, farmer.own);
			this.show(farmer);
			this.seat(farmer, farmer.r);
			return;
		}

		this.handle(farmer, this.roleFor(farmer, task));
		farmer.alley = task.alley;
		this.stand(farmer, farmer.r, () => this.along(task, farmer.r()));
		farmer.stint = SceneCrew.stint(farmer);

	}

	/**
	 * Donne `role` au paysan. L'objet peut lever sur un modèle téléversé, comme à son montage (`mountActor()`) : il travaille alors les
	 * mains nues.
	 */
	handle(farmer, role) {

		try {
			this.equip(farmer, role);
		} catch(error) {

			if(farmer.uploaded === false) {
				throw error;
			}

			console.error(error);
			farmer.gear[role] = { mesh: null };
			this.equip(farmer, role);

		}

	}

	// La planche `seat` si son passe-pied est libre, sinon la plus proche de la semaine au même travail, null s'il n'en reste pas
	open(farmer, seat) {

		const taken = this.taken(farmer);

		return (taken.has(seat.alley) === false) ? seat : this.around(farmer, seat, taken, this.pointOf(seat.alley, .5))[0] ?? null;

	}

	/**
	 * Les places où le travail de `task` se fait aussi la semaine montrée, de la plus proche de `p` à la plus lointaine, celles du même
	 * jardin d'abord : dans un passe-pied libre qu'on atteint à pied et qui laisse passer ce que le paysan a en main.
	 */
	around(farmer, task, taken, p) {

		const far = alley => this.distanceTo(alley, p) + (alley.group === task.alley.group ? 0 : 1e4);

		return [...this.benchesOf(task.work).values()]
			.filter(({ alley }) => alley !== task.alley && alley.component === task.alley.component && taken.has(alley) === false && this.fits(farmer, alley))
			.map(bench => [far(bench.alley), bench])
			.sort(([a], [b]) => a - b)
			.map(([, bench]) => bench);

	}

	distanceTo(alley, p) {
		return ScenePlanGeometry.distanceToSegment(p, this.nodes[alley.top].p, this.nodes[alley.bottom].p);
	}

	/**
	 * Le bout de passe-pied d'où se travaille une planche, en parts de sa longueur : ce que la série y tient le jour montré, la planche
	 * entière quand elle n'y est pas encore, à un demi-mètre des bouts.
	 */
	stretch({ alley, bed, series }) {

		const G = ScenePlanGeometry;
		const [top, bottom] = [this.nodes[alley.top].p, this.nodes[alley.bottom].p];
		const line = G.sub(bottom, top);
		const length = G.length(line);
		const r = this.beds.find(({ id }) => id === bed);
		const { from, to } = this.spans?.get(bed)?.find(span => span.series === series) ?? { from: 0, to: r.length };
		const at = u => G.dot(G.sub(G.add(r.origin, G.mul(r.u, u)), top), line) / (length * length);
		const [k0, k1] = [at(from), at(to)].sort((a, b) => a - b);
		const edge = Math.min(.5 / length, (k1 - k0) / 2);

		return { from: Math.max(0, k0 + edge), to: Math.min(1, k1 - edge), length };

	}

	// Un point du passe-pied le long de la planche travaillée, de 0 à 1 d'un bout de la série à l'autre
	along(task, k) {
		const { from, to } = this.stretch(task);
		return { alley: task.alley, k: from + (to - from) * k, task };
	}

	/**
	 * Un passe-pied et une place dans ce passe-pied, en promenade.
	 */
	seat(farmer, r) {

		const taken = this.taken(farmer);
		const free = this.alleys.filter(alley => taken.has(alley) === false && this.fits(farmer, alley));
		// Plus de paysans que de passe-pieds libres : il en partage un plutôt que de disparaitre
		const list = SceneCrew.alleysFirst((free.length > 0) ? free : this.alleys.filter(alley => this.fits(farmer, alley)));

		if(list.length === 0) {
			farmer.on = false;
			return;
		}

		this.stand(farmer, r, () => ({ alley: list[Math.floor(r() * list.length)], k: .15 + r() * .7, task: null }));

	}

	/**
	 * Tient le paysan à une place que tire `draw`, `{ alley, k, task }`, déjà à ce qu'il a à y faire.
	 */
	stand(farmer, r, draw) {

		const G = ScenePlanGeometry;

		// Deux passe-pieds peuvent se longer, un poste d'abri posé près d'un passe-pied par exemple : une place ne se prend que hors de
		// l'encombrement de ceux qui sont déjà placés. Après huit tirages il prend la dernière plutôt que de disparaitre
		const crowded = p => this.farmers.some(other => SceneCrew.holds(other) && other !== farmer && other.alley !== null && G.length(G.sub(other.at, p)) < this.shoulder * 1.1 + Math.max(this.reachOf(farmer), this.reachOf(other)));

		for(let attempt = 0; attempt < 8; attempt++) {

			const stop = draw();
			farmer.alley = stop.alley;
			farmer.at = this.placeOf(stop);

			if(crowded(farmer.at) === false) {
				break;
			}

		}

		farmer.path = [];
		farmer.through = [];
		farmer.held = 0;

		// Le plus long du passe-pied devant lui : ce qu'il tient n'en dépasse pas le bout, et il a où avancer
		farmer.facing = SceneCrew.heading(G.sub(this.pointOf(farmer.alley, .5), farmer.at));

		this.startWork(farmer);

		// Un placement n'est pas un trajet : il arrive déjà tourné
		farmer.facing = farmer.heading;
		farmer.lift = SceneCrew.lifted(farmer);
		farmer.wait *= r();

	}

	/**
	 * Met au travail un paysan arrivé dans son passe-pied. Qui cueille reste dans l'axe, un genou à terre, ce qu'il tient ou pousse devant
	 * lui et une main à la planche : tourné vers elle, sa caisse serait dans les plants. Qui plante, bine ou épand lui fait face. Sans travail,
	 * il s'arrête debout : un geste de travail dirait ce que le planning n'a pas.
	 */
	startWork(farmer) {

		const G = ScenePlanGeometry;
		const { alley, task } = farmer;
		const r = farmer.r();

		farmer.through = [];
		farmer.pick = null;

		// Il avance dans le rang du côté où il marchait en arrivant
		const axis = G.norm(G.sub(this.nodes[alley.bottom].p, this.nodes[alley.top].p));
		farmer.toward = (G.dot(axis, this.ahead(farmer)) < 0) ? -1 : 1;
		const forward = G.mul(axis, farmer.toward);

		// Une brouette est plus longue qu'un passe-pied n'est large, et une caisse en sortirait : elles y restent dans l'axe, tournées
		// comme elles sont entrées
		let face = alley.face ?? ((farmer.crate !== null || farmer.barrow !== null) ? forward : (r < .5 ? alley.a : G.mul(alley.a, -1)));

		if(task === null) {
			farmer.work = 'stand';
			farmer.wait = 3 + r * 4;
		} else {

			const [least, most] = SceneCrew.WORK_REST;
			farmer.wait = least + r * (most - least);

			const bed = this.beds.find(({ id }) => id === task.bed);
			const center = G.add(bed.origin, G.add(G.mul(bed.u, bed.length / 2), G.mul(bed.w, bed.width / 2)));
			const toBed = (G.dot(alley.a, G.sub(center, farmer.at)) < 0) ? G.mul(alley.a, -1) : alley.a;

			farmer.work = SceneCrew.isTool(farmer.role) ? 'hoe' : 'crouch';

			if(task.work === 'harvest') {
				face = forward;
				// Le bras du côté de la planche, dans l'ordre de `arms`, le droit d'abord : la gauche d'un corps tourné vers `forward`
				const heading = SceneCrew.heading(forward);
				farmer.pick = (G.dot(toBed, { x: Math.cos(heading), n: Math.sin(heading) }) > 0) ? 1 : 0;
				this.gather(farmer);
			} else {
				face = toBed;
				farmer.soil = SceneCrew.isTool(farmer.role) ? this.soilAt(farmer, SceneCrew.heading(face), bed) : 0;
			}

		}

		farmer.heading = SceneCrew.heading(face);

		// Il s'accroupit une fois tourné vers son travail (update), sans quoi il pivoterait sur ses talons
		farmer.pose = (farmer.work === 'crouch') ? 'stand' : farmer.work;

	}

	/**
	 * La hauteur de la terre que frappe l'outil d'un paysan tourné vers `heading`, au-dessus du sol de ses pieds, en mètres du modèle :
	 * celle de la planche `bed` au point où tombe le fer, sur un terrain en pente comme à plat.
	 */
	soilAt({ at, role }, heading, bed) {

		const [ahead, right] = SceneCrew.TOOL_AHEAD[role].map(length => length * this.scale);
		const x = at.x + Math.sin(heading) * ahead - Math.cos(heading) * right;
		const n = at.n - Math.cos(heading) * ahead - Math.sin(heading) * right;

		return (this.geometry.height(x, n) - this.geometry.height(at.x, at.n) + this.rise(bed)) / this.scale - SceneCrew.TOOL_BITE;

	}

	// La hauteur où un porteur de caisse la tient à l'arrêt : quand il cueille, au-dessus de sa cuisse levée
	static lifted(farmer) {
		return (farmer.crate !== null && farmer.work === 'crouch') ? SceneCrew.CRATE_PICKED : 0;
	}

	nextStop(farmer, taken) {

		if(farmer.task !== null) {
			return this.nextBench(farmer, taken);
		}

		const near = SceneCrew.alleysFirst(this.alleys.filter(alley => alley.component === farmer.alley.component && taken.has(alley) === false && this.fits(farmer, alley)));
		const same = near.filter(alley => alley.group === farmer.alley.group && alley !== farmer.alley);

		// Retenu depuis trois secondes par les routes des autres, il cherche plus loin que son groupe de planches
		const list = (same.length > 0 && farmer.held < 3 && farmer.r() < .7) ? same : near;

		const alley = list[Math.floor(farmer.r() * list.length)] ?? null;
		const k = .15 + farmer.r() * .7;

		return { alley, places: [k, k], task: null };

	}

	/**
	 * Où va un paysan au travail quand sa pause finit : un pas plus loin le long du même rang, puis, ses pas faits ou le rang fini, à une
	 * autre planche de la semaine au même travail, tirée parmi les plus proches, la dernière quittée seulement quand il n'y en a pas
	 * d'autre. Sans autre planche à moins de WORK_WALK mètres, il va au bout de son rang, puis passe de l'autre côté de sa planche, ou
	 * refait le même rang quand ce côté est pris : gagner une planche plus lointaine le ferait marcher plus que travailler.
	 */
	nextBench(farmer, taken) {

		const G = ScenePlanGeometry;
		const { task, toward } = farmer;
		const stretch = this.stretch(task);
		const { length } = stretch;
		const top = this.nodes[task.alley.top].p;
		const here = G.dot(G.sub(farmer.at, top), G.sub(this.nodes[task.alley.bottom].p, top)) / (length * length);
		const next = here + toward * SceneCrew.stride(farmer) / length;
		const inside = this.inRow(farmer, stretch, next, toward);

		if(inside && farmer.steps < farmer.stint) {
			return { alley: task.alley, places: [next, next], task };
		}

		const benches = this.around(farmer, task, taken, farmer.at);
		const near = benches.filter(({ alley, bed }) => bed !== task.bed && this.distanceTo(alley, farmer.at) < SceneCrew.WORK_WALK);
		const others = near.filter(({ bed }) => bed !== farmer.last?.bed);
		const drawn = ((others.length > 0) ? others : near).slice(0, SceneCrew.WORK_NEAR);

		if(inside && drawn.length === 0) {
			return { alley: task.alley, places: [next, next], task };
		}

		task.left[(toward > 0) ? 0 : 1] = inside ? here : null;

		return this.entry(farmer, drawn[Math.floor(farmer.r() * drawn.length)] ?? benches.find(({ bed }) => bed === task.bed) ?? { ...task });

	}

	// Vrai s'il peut travailler en `k` en avançant vers `toward` : ni lui ni ce qu'il tient devant lui ne sort du rang. Dehors, il barrerait
	// l'allée du bout à son voisin, qui lui barrerait la sienne : une caisse ne sort que par là, aucun des deux ne repartirait
	inRow(farmer, { from, to, length }, k, toward) {
		const tip = k + toward * this.reachOf(farmer) / length;
		return Math.min(k, tip) >= from && Math.max(k, tip) <= to;
	}

	// Un pas le long d'un rang, en mètres
	static stride(farmer) {
		const [least, most] = SceneCrew.WORK_STEP;
		return least + farmer.r() * (most - least);
	}

	// Les pas qu'il fera à la planche où il arrive, sans fin quand il ira au bout du rang
	static stint(farmer) {
		const [least, most] = SceneCrew.WORK_STEPS;
		return (farmer.r() < SceneCrew.WORK_WHOLE) ? Infinity : least + Math.floor(farmer.r() * (most - least + 1));
	}

	/**
	 * Où il se met au travail à la planche `task`, selon qu'il entre dans le rang par le haut ou par le bas : un pas après ce bout, ou après
	 * l'endroit où l'a laissé le dernier entré par là.
	 */
	entry(farmer, task) {

		const stretch = this.stretch(task);
		const { from, to, length } = stretch;
		const step = Math.min((to - from) / 2, SceneCrew.stride(farmer) / length);

		const start = (end, toward, left) => {
			const next = (left ?? end) + toward * step;
			return this.inRow(farmer, stretch, next, toward) ? next : end + toward * step;
		};

		return { alley: task.alley, places: [start(from, 1, task.left[0]), start(to, -1, task.left[1])], task };

	}

	/**
	 * Mène un paysan au travail de la semaine montrée, qu'il a encore à gagner (`due`) : à pied quand il y va avec ce qu'il a déjà en
	 * main et qu'elle est à moins de `WORK_WALK` mètres, par un fondu sinon. Rend vrai quand il a cherché une route, ce que l'équipe ne fait
	 * qu'une fois par image.
	 */
	follow(farmer, dt) {

		const { due, task } = farmer;

		// Pendant la lecture, il finit d'abord ce qu'il est venu faire
		if(this.playing && farmer.stay < SceneCrew.PLAY_STAY / this.speed) {
			return false;
		}

		if(due.seat === null) {

			// Plus rien pour lui : il se relève et part se promener, avec ce qu'il a en main
			farmer.due = null;

			if(task !== null) {
				farmer.task = null;
				farmer.picked = null;
				farmer.work = 'stand';
				farmer.wait = Math.min(farmer.wait, 1 + farmer.r() * 3);
			}

			return false;

		}

		// Il finit le pas qu'il a commencé le long de son rang
		if(farmer.path.length > 0 && farmer.steps > 0 && this.playing === false) {
			return false;
		}

		// Sa planche a encore le même travail, ou celle où il est passé depuis : il y reste
		const here = (task !== null && task.work === due.seat.work && this.taken(farmer).has(task.alley) === false) ? this.benchesOf(task.work).get(task.alley) : undefined;

		if(here !== undefined) {
			farmer.task = here;
			farmer.due = null;
			farmer.steps = 0;

			// En chemin, ce qu'il porte ne change qu'à l'arrivée (`startWork()`)
			if(here.work === 'harvest' && farmer.path.length === 0) {
				this.gather(farmer);
			}

			return false;
		}

		const G = ScenePlanGeometry;
		const seat = this.open(farmer, due.seat);

		// Sa planche est encore tenue par qui va la quitter : il attend son tour
		if(seat === null && this.playing === false && farmer.held < SceneCrew.WORK_WAIT) {
			farmer.held += dt;
			return false;
		}

		const near = (this.playing === false && this.still === false && seat !== null && farmer.path.length === 0 && farmer.role === this.roleFor(farmer, seat)
			&& seat.alley.component === farmer.alley.component && this.distanceTo(seat.alley, farmer.at) < SceneCrew.WORK_WALK);

		if(near && farmer.held < SceneCrew.WORK_WAIT) {

			// Un autre croise sa route : il retente dans une demi-seconde
			if((farmer.retry -= dt) > 0) {
				return false;
			}

			farmer.retry = .5;

			const { held } = farmer;
			const gone = this.leave(farmer, this.entry(farmer, seat), SceneCrew.WORK_ROUTE);

			if(gone) {
				farmer.due = null;
			} else if(farmer.held === held) {
				// Personne ne le retient : il n'a pas de route, ou elle est trop longue, et attendre n'y changerait rien
				farmer.held = SceneCrew.WORK_WAIT;
			}

			return true;

		}

		farmer.held = 0;
		farmer.move = { seat };
		farmer.due = null;

		return false;

	}

	/**
	 * Sa tâche finie, un paysan part vers `stop`, `{ alley, places, task }`, par le plus court chemin, s'il ne croise personne en route et
	 * qu'elle fait moins de `limit` mètres. `places` dit où il s'arrête dans le passe-pied, en parts de sa longueur, selon qu'il y entre
	 * par le haut ou par le bas. Rend vrai quand il est parti, et compte dans `held` le temps qu'un autre le retient.
	 */
	leave(farmer, stop, limit = Infinity) {

		const G = ScenePlanGeometry;
		const taken = this.taken(farmer);

		if(stop.alley === null) {
			farmer.wait = 2;
			return false;
		}

		const here = farmer.at;
		const target = stop.alley;
		const points = stop.places.map(k => this.placeOf({ alley: target, k, task: stop.task }));
		const distance = (n, p) => G.length(G.sub(this.nodes[n].p, p));

		// Dans un passe-pied, une brouette ne fait pas demi-tour, et une caisse y balaierait les plants : elles sortent par le bout qui leur
		// fait face, la brouette par sa tournière, par où elle entre aussi
		const wheeled = alley => farmer.role === 'barrow' && alley.face === undefined;
		const facing = nodes => nodes.filter(n => G.dot(G.sub(this.nodes[n].p, here), this.ahead(farmer)) > 0);
		const ahead = wheeled(farmer.alley) ? facing(farmer.alley.turns) : ((farmer.crate !== null && farmer.alley.face === undefined) ? facing([farmer.alley.top, farmer.alley.bottom]) : null);

		// Dans le passe-pied où il se tient, il y va droit : par un bout, il ferait l'aller-retour pour rien. Une caisse ou une brouette qui
		// refait son rang en sort d'abord : droit devant, elle irait finir dans l'allée du bout
		const [near] = [...points].sort((a, b) => G.length(G.sub(a, here)) - G.length(G.sub(b, here)));
		const straight = (target === farmer.alley && (ahead === null || (stop.task === farmer.task && G.dot(G.sub(near, here), this.ahead(farmer)) > 0)));

		const from = (ahead ?? [farmer.alley.top, farmer.alley.bottom]).map(n => [n, distance(n, here)]);
		const ends = wheeled(target) ? target.turns : [target.top, target.bottom];
		const to = ends.map((n, i) => [n, distance(n, points[i])]);
		const nodes = straight ? [] : this.route(from, to, farmer.role === 'barrow' ? this.roomy : null, taken);

		if(nodes === null) {
			farmer.wait = 2;
			return false;
		}

		const path = [here, ...nodes.map(n => this.nodes[n].p), straight ? near : points[ends.indexOf(nodes.at(-1))]];
		const legs = path.slice(1).map((q, i) => [path[i], q]);

		if(legs.reduce((sum, [a, b]) => sum + G.length(G.sub(b, a)), 0) > limit) {
			return false;
		}

		// Il ne part que si sa route ne croise personne : ni la route qu'il reste à un autre, ni quelqu'un au travail. D'ici là il reste
		// à sa tâche et retire une destination ; personne n'attend debout dans un passage
		const meets = this.farmers.some(other => {

			if(other === farmer || SceneCrew.holds(other) === false) {
				return false;
			}

			const reach = Math.max(this.reachOf(farmer), this.reachOf(other));

			if(other.path.length > 1) {
				return legs.some(([a, b]) => other.path.slice(1).some((q, i) => SceneCrew.segmentGap(a, b, i > 0 ? other.path[i] : other.at, q) < this.passRoom * 1.5 + reach));
			}

			// Le premier et le dernier tronçon suivent son propre passe-pied : un voisin au travail dans le passe-pied d'à côté n'y gêne
			// pas. Une caisse y reste dans l'axe (`startWork()`), et ne balaie plus large qu'à un poste d'abri, où son porteur se tourne
			const sweeps = (role, ...alleys) => role === 'crate' && alleys.some(alley => alley.face !== undefined);
			const swing = (sweeps(farmer.role, farmer.alley, target) || sweeps(other.role, other.alley)) ? this.crateHeld + SceneCrew.CRATE_LONG * this.scale : 0;

			return legs.some(([a, b], i) => G.distanceToSegment(other.at, a, b) < ((i === 0 || i === legs.length - 1) ? this.shoulder * 1.1 + swing : this.passRoom + reach));

		});

		if(meets) {
			farmer.wait = .5;
			farmer.held += .5;
			return false;
		}

		farmer.held = 0;
		farmer.path = (farmer.role === 'crate') ? this.crateRoute(path) : path;

		// Un pas de plus à la même planche, ou une planche de plus
		if(stop.task !== null && stop.task === farmer.task) {
			farmer.steps++;
		} else {

			farmer.steps = 0;
			farmer.stint = (stop.task === null) ? 0 : SceneCrew.stint(farmer);
			farmer.last = farmer.task;

		}

		farmer.task = stop.task;

		// Le cap de la route vaut dès le départ
		if(G.length(G.sub(farmer.path[1], here)) > 1e-6) {
			farmer.heading = SceneCrew.legYaw(here, farmer.path[1]);
		}

		farmer.through = nodes.slice(1).map((n, i) => this.alleyOfLink.get(SceneCrew.linkKey(nodes[i], n))).filter(alley => alley !== undefined && alley !== target);
		farmer.alley = target;
		farmer.pose = 'walk';

		return true;

	}

	/**
	 * Le plus court chemin depuis plusieurs départs vers plusieurs arrivées, chacun avec son coût d'approche. `allowed` dit les
	 * nœuds où passer, tous s'il est nul ; `closed` les passe-pieds à ne pas traverser.
	 */
	route(sources, targets, allowed, closed) {

		const count = this.nodes.length;
		const distance = new Float64Array(count).fill(Infinity);
		const previous = new Int32Array(count).fill(-1);
		const heap = [];

		const push = (cost, node) => {
			heap.push([cost, node]);
			for(let i = heap.length - 1; i > 0;) {
				const parent = (i - 1) >> 1;
				if(heap[parent][0] <= heap[i][0]) {
					break;
				}
				[heap[parent], heap[i]] = [heap[i], heap[parent]];
				i = parent;
			}
		};

		const pop = () => {
			const top = heap[0];
			const last = heap.pop();
			if(heap.length > 0) {
				heap[0] = last;
				for(let i = 0; ;) {
					const l = 2 * i + 1;
					const r = l + 1;
					let m = i;
					if(l < heap.length && heap[l][0] < heap[m][0]) {
						m = l;
					}
					if(r < heap.length && heap[r][0] < heap[m][0]) {
						m = r;
					}
					if(m === i) {
						break;
					}
					[heap[m], heap[i]] = [heap[i], heap[m]];
					i = m;
				}
			}
			return top;
		};

		for(const [node, cost] of sources) {
			if(cost < distance[node]) {
				distance[node] = cost;
				push(cost, node);
			}
		}

		const wanted = new Set(targets.map(([node]) => node));

		while(heap.length > 0 && wanted.size > 0) {

			const [cost, node] = pop();

			if(cost > distance[node]) {
				continue;
			}

			wanted.delete(node);

			for(const [j, w] of this.nodes[node].links) {
				if(cost + w < distance[j] && (allowed === null || allowed[j]) && closed.has(this.alleyOfLink.get(SceneCrew.linkKey(node, j))) === false) {
					distance[j] = cost + w;
					previous[j] = node;
					push(cost + w, j);
				}
			}

		}

		const [end] = targets.reduce((best, target) => (distance[target[0]] + target[1] < distance[best[0]] + best[1]) ? target : best);

		if(Number.isFinite(distance[end]) === false) {
			return null;
		}

		const nodes = [];

		for(let n = end; n !== -1; n = previous[n]) {
			nodes.unshift(n);
		}

		return nodes;

	}

	/**
	 * Une image : chacun avance sur sa route ou travaille à sa place, se tourne vers son cap sans jamais en changer d'un coup, et parait
	 * ou s'efface en fondu. Immobile (`still`), l'équipe du jour se tient dans sa pose à l'instant 0, et parait ou s'efface d'un coup.
	 */
	update(time) {

		const G = ScenePlanGeometry;
		const seconds = this.still ? 0 : time / 1000;
		// Un onglet revenu au premier plan reprend où il en était, sans rattraper en un pas le temps passé ailleurs
		const dt = (this.last === null) ? 0 : Math.min(.1, seconds - this.last);
		this.last = seconds;

		if(this.read !== null) {
			this.engage();
		}

		let routed = false;

		for(const farmer of this.farmers) {

			if(farmer.on && farmer.due !== null && routed === false) {
				routed = this.follow(farmer, dt);
			}

			this.fade(farmer, seconds, dt);
			farmer.root.visible = (farmer.shown > 0);
			farmer.root.scale.setScalar(this.scale * farmer.shown);

			if(farmer.root.visible === false) {
				continue;
			}

			// Qui s'efface rapetisse là où il se tient, dans son dernier geste, les pieds et l'ombre au sol
			if(farmer.goal === 0) {
				this.settle(farmer);
				continue;
			}

			farmer.stay += dt;

			if(farmer.path.length > 1) {

				const d = G.sub(farmer.path[1], farmer.at);
				const length = G.length(d);

				// Un point qui porte une face se rejoint tourné ainsi, et peut n'être qu'un pivot sur place
				if(length > 1e-6 || farmer.path[1].face !== undefined) {
					farmer.heading = SceneCrew.legYaw(farmer.at, farmer.path[1]);
				}

				// Il piétine tant qu'il n'est pas tourné vers sa route, et s'arrête à chaque nœud pour s'y tourner. Qui porte une caisse ne
				// marche qu'une fois tourné
				const gate = (farmer.crate !== null) ? SceneCrew.CRATE_TURN : SceneCrew.TURN_GATE;
				const step = (SceneCrew.turnGap(farmer.heading, farmer.facing) > gate) ? 0 : SceneCrew.WALK_SPEED * dt * (farmer.role === 'barrow' ? .8 : 1);

				if(step > 0 && length <= step) {

					farmer.at = farmer.path[1];
					farmer.path.shift();

					// Au coude, le cap de la suite vaut tout de suite : la caisse levée pour tourner ne redescend pas sur l'ancien
					if(farmer.path.length > 1 && (G.length(G.sub(farmer.path[1], farmer.at)) > 1e-6 || farmer.path[1].face !== undefined)) {
						farmer.heading = SceneCrew.legYaw(farmer.at, farmer.path[1]);
					}

				} else if(step > 0) {
					farmer.at = G.add(farmer.at, G.mul(d, step / length));
				}

				const before = Math.sin(farmer.walkPhase);

				farmer.walkPhase += SceneCrew.WALK_SPEED * dt * 7 / this.scale;

				// Un pied touche le sol quand la phase passe par zéro
				if(Math.sign(before) !== Math.sign(Math.sin(farmer.walkPhase))) {
					this.puff(farmer.at, seconds);
				}
				farmer.pose = 'walk';

				if(farmer.path.length <= 1) {
					farmer.path = [];
					this.startWork(farmer);
				}

			} else {

				if(farmer.pose !== farmer.work && SceneCrew.turnGap(farmer.heading, farmer.facing) <= SceneCrew.CRATE_TURN) {
					farmer.pose = farmer.work;
				}

				farmer.wait -= dt * (this.playing ? SceneCrew.PLAY_REST * this.speed : 1);

				if(farmer.content !== null && farmer.pose === 'crouch') {
					this.pickInto(farmer, dt);
				}

				if(farmer.wait <= 0 && farmer.due === null && farmer.move === null && routed === false) {
					routed = true;
					this.leave(farmer, this.nextStop(farmer, this.taken(farmer)));
				}

			}

			if(farmer.crate !== null) {
				this.lift(farmer, dt);
			}

			this.pose(farmer, seconds);

			this.settle(farmer);
			farmer.facing += Math.sign(SceneCrew.turnSide(farmer.heading, farmer.facing)) * Math.min(SceneCrew.turnGap(farmer.heading, farmer.facing), SceneCrew.TURN_SPEED * dt);
			farmer.root.rotation.y = farmer.facing;

		}

		this.drawDust(seconds);

	}

	// Ce qu'il cueille monte avec le temps passé un genou à terre. Pendant la lecture, il ne reste que PLAY_STAY secondes à sa planche
	pickInto(farmer, dt) {

		const before = SceneCrew.level(farmer);

		farmer.fill = Math.min(SceneCrew.FILL_LEVELS, farmer.fill + dt * SceneCrew.FILL_LEVELS / (this.playing ? SceneCrew.PLAY_STAY / this.speed : SceneCrew.FILL));

		if(SceneCrew.level(farmer) !== before) {
			this.show(farmer);
		}

	}

	/**
	 * Fait paraitre ou s'effacer un paysan : celui qui vient ou s'en va, et celui qui gagne une autre planche (`move`), qui s'efface à
	 * l'ancienne et parait à la nouvelle. Deux ne commencent jamais dans la même image.
	 */
	fade(farmer, seconds, dt) {

		if(this.still) {

			if(farmer.move !== null) {
				this.post(farmer, farmer.move.seat);
			}

			farmer.shown = farmer.goal = farmer.on ? 1 : 0;
			return;

		}

		const speed = this.playing ? this.speed : 1;
		const goal = (farmer.on && farmer.move === null) ? 1 : 0;

		// Qui attend de paraitre passe avant qui va s'effacer : personne ne reste absent plus longtemps que son tour
		const first = (goal === 1 || this.farmers.some(other => other.goal === 0 && other.shown === 0 && other.on && other.move === null) === false);

		if(goal !== farmer.goal && first && seconds >= this.fadeAt) {
			farmer.goal = goal;
			this.fadeAt = seconds + SceneCrew.FADE_GAP / speed;
		}

		farmer.shown = Math.max(0, Math.min(1, farmer.shown + (farmer.goal === 1 ? 1 : -1) * dt * speed / SceneCrew.FADE));

		if(farmer.shown === 0 && farmer.goal === 0 && farmer.on && farmer.move !== null) {
			this.post(farmer, farmer.move.seat);
		}

	}

	/**
	 * Pose sur le sol de sa place un corps visible, et son ombre. `drop` se compte dans le repère du corps, que le fondu réduit
	 * avec la racine : il descend de l'échelle que la racine porte, celle de l'équipe et du fondu, sans quoi un corps accroupi
	 * s'enfonce pendant qu'il paraît ou s'efface.
	 */
	settle(farmer) {

		const ground = this.geometry.height(farmer.at.x, farmer.at.n);

		farmer.root.position.set(farmer.at.x, ground + farmer.drop * farmer.root.scale.y, -farmer.at.n);

		// Le disque reste au sol quand le corps descend pour s'accroupir ou au bout du pas. Sur une pente, il reste de niveau et se
		// lève de ce que le sol monte du centre à son bord, pour ne pas s'enfoncer du côté amont : lean() cisaille une matrice du
		// repère du monde, et celle du disque est relative à une racine qui tourne et change d'échelle
		const radius = this.shadowGeometry.parameters.radius * farmer.root.scale.x;
		const rise = Math.hypot(this.geometry.height(farmer.at.x + radius, farmer.at.n) - ground, this.geometry.height(farmer.at.x, farmer.at.n + radius) - ground);

		farmer.shadow.position.y = (ground + .03 + rise - farmer.root.position.y) / farmer.root.scale.y;

	}

	puff(at, seconds) {

		const puff = this.puffs[this.puffNext];
		this.puffNext = (this.puffNext + 1) % SceneCrew.DUST;

		puff.start = seconds;
		puff.at.set(at.x, this.geometry.height(at.x, at.n) + .1, -at.n);

	}

	/**
	 * Seules les bouffées encore en l'air s'écrivent, les plus récentes en tête : la réserve tourne, une bouffée éteinte n'est plus
	 * dessinée sans qu'il faille la remettre à zéro.
	 */
	drawDust(seconds) {

		const object = this.puffMatrix;
		let count = 0;

		for(let i = 0; i < SceneCrew.DUST; i++) {

			const index = (this.puffNext - 1 - i + SceneCrew.DUST) % SceneCrew.DUST;
			const puff = this.puffs[index];
			const k = (seconds - puff.start) / SceneCrew.DUST_LIFE;

			if(k < 0 || k >= 1) {
				break;
			}

			object.position.set(puff.at.x, puff.at.y + k * SceneCrew.DUST_RISE, puff.at.z);
			object.rotation.set(0, index, 0);
			object.scale.setScalar((1 - k) * (.6 + k * 1.6));
			object.updateMatrix();

			this.dust.setMatrixAt(count++, object.matrix);

		}

		if(count > 0 || this.dust.count > 0) {
			this.dust.count = count;
			this.dust.instanceMatrix.needsUpdate = true;
		}

	}

	/**
	 * La caisse tenue monte dans un virage, et avant un coude de sa route, le geste de qui s'apprête à passer un coin chargé ; elle
	 * redescend en marche droite, et reste au-dessus de la cuisse levée de qui cueille.
	 */
	lift(farmer, dt) {

		const [, corner, after] = farmer.path;
		const bends = (after !== undefined && ScenePlanGeometry.length(ScenePlanGeometry.sub(corner, farmer.at)) < this.crateHeld + SceneCrew.CRATE_LONG * this.scale && SceneCrew.turnGap(SceneCrew.legYaw(corner, after), farmer.heading) > SceneCrew.CRATE_TURN);
		const turning = (bends || SceneCrew.turnGap(farmer.heading, farmer.facing) > SceneCrew.CRATE_TURN);
		// D'un pas à l'autre le long du même rang, il la garde où il la remplit
		const up = turning ? 1 : ((farmer.path.length > 1 && farmer.steps === 0) ? 0 : SceneCrew.lifted(farmer));

		farmer.lift += Math.max(-SceneCrew.CRATE_LOWER * dt, Math.min(SceneCrew.CRATE_RAISE * dt, up - farmer.lift));

	}

	pose(farmer, seconds) {

		const { crate, body } = farmer;
		const picking = (farmer.pose === 'crouch') ? farmer.pick : null;

		// La caisse suit le buste, qui la place (figure.pose)
		farmer.drop = this.figure.pose(body, farmer.pose, {
			phase: farmer.walkPhase,
			time: seconds,
			carry: (crate !== null) ? { crate, hold: farmer.hold, lift: farmer.lift } : null,
			push: farmer.push,
			pick: picking,
			soil: farmer.soil
		});

		// Le buste d'un outil est celui de sa pose, ouvert vers la main basse
		if(farmer.pose !== 'hoe') {
			body.torso.rotation.y = (crate !== null) ? SceneCrew.crateTwist(farmer) : 0;
		}

		// Qui cueille regarde la planche où va sa main
		if(body.bones.tete !== undefined) {
			body.bones.tete.rotation.y = (picking === null) ? 0 : Math.sign(body.arms[picking].position.x) * SceneCrew.PICK_LOOK;
		}

		if(farmer.barrow !== null) {
			SceneCrew.tilt(this.THREE, farmer.barrow, farmer.pose, farmer.drop);
		}

	}

	dispose() {

		this.closed = true;

		// Ce qu'un paysan a rangé n'est plus dans la scène, dont la fermeture libère les géométries en la parcourant
		this.farmers.flatMap(farmer => Object.values(farmer.gear)).forEach(({ mesh, garnish }) => {
			mesh?.traverse(object => object.geometry?.dispose());
			garnish?.dispose();
		});
		this.loads.forEach(geometry => geometry.dispose());

		if(this.avatars !== null) {
			this.avatars.closed = true;
		}

		this.material.dispose();
		this.shadowMaterial.dispose();
		this.shadowGeometry.dispose();
		this.dust.material.dispose();

	}

}

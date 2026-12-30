/**
 * Le paysage autour du plan, d'après l'IGN (`LandscapeLib::getForScene()`) : les parcelles du registre peintes sur le sol, les bois,
 * les haies, les arbres, les bâtiments, les cours d'eau et les plans d'eau posés en volume. L'IGN en donne la place et la sorte. Le
 * hasard choisit le reste : les essences, les fleurs, les bottes, les bêtes, la hauteur d'une haie qui n'en a pas. Il est tiré de la place
 * de chaque objet dans les tuiles de l'IGN, ou de celle de chaque pied sur une rive. Là où aucune couche ne répond, le sol est une prairie.
 *
 * Quand la scène rapproche plusieurs îlots, chacun montre le paysage réel de ses abords : un point du sol prend celui de l'îlot le
 * plus proche, et deux îlots rapprochés se partagent le sol de part et d'autre de la coupe qui les sépare (`MapSceneBreak`).
 *
 * Il se monte par tranches entre deux images (`requestIdleCallback`) et se retire sans remonter la scène. Son sol s'arrête à la bande
 * unie qui borde les zones de la structure (`MapSceneMeadow.BAND`), et ses volumes à la lisière fleurie qui la suit
 * (`MapSceneMeadow.RING`) : le registre et la BD TOPO portent aussi la structure elle-même. Il ne peint pas l'herbe : le pré de la
 * structure se prolonge sous lui, et les autres sols s'accordent à la teinte de ce pré.
 */
class MapSceneLandscape {

	static STORAGE = 'map-scene-landscape-hidden-';

	// La donnée lue, par structure : la scène remontée par le relief la reprend sans la redemander
	static loaded = new Map();

	static TEX = 2048;
	static GRID = 600;

	// Le carré peint autour des îlots, en mètres de demi-côté : au moins HALF_MIN, et HALF_REACH au-delà des îlots, HALF_MAX au plus. Il
	// grandit encore pour une structure si étendue que son paysage s'effacerait à moins de `MapSceneBreak.REACH` mètres de ses parcelles
	static HALF_MIN = 500;
	static HALF_REACH = 400;
	static HALF_MAX = 900;

	// Les volumes ne se posent que jusqu'à cette distance du centre, ou plus loin pour la même raison (`bounds()`), les fleurs et les touffes
	// jusqu'à NEAR
	static FAR = 650;
	static NEAR = 240;

	// Le plus d'instances par famille, toutes sortes confondues, les plus proches du centre d'abord : la pire journée de la 7 reste sous
	// 0,5 M triangles
	static CAPS = { tree: 3100, shrub: 5000, building: 4500, near: 9000, bale: 300 };

	// La distance au centre, en mètres, jusqu'où un pré porte un troupeau
	static GRAZED = 320;

	// La pente où une bête ne va plus : au-delà, le corps qui s'y penche tire sur les sabots posés, et ils glissent
	static STEEP = .4;

	// Ce qu'une bête garde entre elle et l'eau, en mètres : du pied de la plus grande vache à son mufle, la berge, et le pas de la grille
	// où se lit la distance
	static GRAZE = 4.5;

	// Un cours d'eau ou un chemin que l'utilisateur a tracé passe avant celui de l'IGN : un tronçon qui le longe à moins de DOUBLE mètres
	// sur plus de deux fois cette distance le double, et se retire. Plus court, c'est un affluent qui le rejoint. Celui qui passe d'un côté à
	// l'autre du tracé le croise et reste, sauf si le tracé le suit (`follows()`)
	static DOUBLE = 20;

	// Deux cours d'eau à moins de MEET mètres l'un de l'autre se touchent
	static MEET = 3;

	// Le plus long détour d'un cours d'eau autour de la structure : DETOUR mètres, et trois fois la longueur qu'il y traversait
	static DETOUR = 60;

	// La distance jusqu'à laquelle un cours d'eau de l'IGN vient au bout d'un tracé, et la longueur du bout qu'il laisse entre ce tracé et le
	// raccord, en mètres
	static JOIN = 60;
	static STUB = 120;

	// Un tracé qui passe un lit de l'IGN et finit à moins de PAST mètres derrière lui s'y jette : le lit vient à son bout (`bowed()`)
	static PAST = 12;

	// La longueur sous laquelle un tronçon de l'IGN raccordé à rien ne se dessine pas, en mètres
	static ALONE = 60;

	// La longueur sur laquelle un bout sans suite s'affine, et celle sur laquelle l'IGN prend la largeur du tracé qu'il prolonge, en
	// mètres
	static TAPER = 14;

	// La part de sa largeur qui reste au bout de cette pointe
	static TIP = .02;

	// La part de sa largeur sous laquelle la pointe d'un cours d'eau est trop fine pour compter dans la grille des distances à l'eau
	static THIN = .7;

	// Ce dont l'eau du paysage passe au-dessus de celle du décor où elles se rejoignent, en mètres : à la même hauteur, les deux se mêleraient
	static OVER = .015;

	// Un tracé de l'IGN est une ligne brisée : ses coudes s'arrondissent sans que la courbe s'écarte de lui de plus de BEND mètre, et de
	// MEANDER mètres pour un cours d'eau, qui n'a pas de coude
	static BEND = 1;
	static MEANDER = 3;

	// La largeur d'un cours d'eau de la plus petite classe de l'IGN, « entre 0 et 5 m », et de celui qu'il ne mesure pas, en mètres
	static STREAM = 2.5;

	// Le dénivelé entre les deux bouts d'un cours d'eau au-delà duquel la pente dit son sens, avant l'ordre où l'IGN l'a saisi, en mètres
	static FALL = 1;

	// Le bout d'un chemin est mené à celui qui passe à moins de LEAD mètres. Il finit net à moins de STOP mètres d'un bâtiment, qui dit
	// pourquoi il s'arrête, et s'efface ailleurs, sur FADE mètres ou sur TAIL contre la structure
	static LEAD = 12;
	static STOP = 14;
	static FADE = 28;

	// Un chemin de l'utilisateur qui finit dans l'herbe se prolonge en s'effaçant, sur TAIL mètres au plus et TAIL_MIN au moins. Plus court,
	// ce prolongement ne ferait qu'une bosse au bout du tracé
	static TAIL = 9;
	static TAIL_MIN = 6;

	// Un ruisseau que l'IGN arrête à moins de DRAIN mètres d'une route ou d'un chemin va jusqu'à son bord, où il entre dans une buse
	static DRAIN = 6;

	// L'herbe que garde un cours d'eau entre sa berge et le chemin de l'IGN qu'il longe, en mètres
	static ASIDE = .8;

	// Une buse : la pierre de ses deux murets, claire dessus et sombre dessous, leur épaisseur, leur hauteur et ce qu'ils dépassent de l'eau
	// de chaque côté, en mètres. Sous CULVERT.sine, un chemin longe l'eau plus qu'il ne la passe
	static CULVERT = { pale: '#cdc4b3', dark: '#ada393', thick: .26, high: .34, over: .5, sine: .3 };

	// Le tracé d'un chemin et celui d'une zone se tiennent à BITE mètres près : un chemin qui longe la structure en dedans de ce bord reste
	static BITE = 4;

	// Les segments des chemins et des rives se lisent par case, CELLS par côté de leur grille, chacun jusqu'à MARGIN mètres de son bord ;
	// ROW est le nombre de texels d'une rangée de leur texture
	static CELLS = 256;
	static MARGIN = 3.5;
	static ROW = 1024;

	// Ce qui pousse au bord des rivières et des étangs : une case du sol, large de `step` mètres, porte `stems` pieds, chacun entre `low` et
	// `high` mètres de l'eau, et un point de la rive lit les cases à `reach` mètres de lui, assez pour joindre le suivant. Pas de saule
	// au-delà de MARGIN, où la distance à l'eau ne se lit plus qu'au mètre
	static BANKS = {
		reed: { step: 1.5, stems: 1, low: .3, high: 1.3, reach: 1.2 },
		rush: { step: 1.5, stems: 3, low: .2, high: 1.4, reach: 1.6 },
		willow: { step: 4, stems: 2, low: 2.7, high: MapSceneLandscape.MARGIN, reach: 1.2 }
	};

	// Au bord de la donnée, un plan d'eau se ferme par une rive qui rentre d'autant de mètres, au hasard entre ces deux bornes. Coupé là ou
	// entre deux îlots, il ne se dessine plus sous SHARD mètres carrés
	static CLOSE = [6, 80];
	static SHARD = 150;

	// L'écart de `LandscapeLib::simplify()`, un mètre et l'arrondi, en dixièmes de mètre comme les places d'une tuile
	static SIMPLIFIED = 11;

	// Le bord du paysage, en mètres : il s'efface sur `fade`, à `margin` du bord et jusqu'à `wave` plus loin au hasard
	static EDGE = { margin: 8, wave: 40, fade: 80 };

	// Le décor se pose et se déplace par à-coups : le paysage le relit quand il n'a plus bougé depuis REST millisecondes
	static REST = 500;

	// Un voile léger sur les volumes seuls : sans lui, les toits d'un village et les arbres de l'été se voient avant les parcelles
	static RECEDE = 'vec3 pRecede(vec3 c) { float l = dot(c, vec3(.2126, .7152, .0722)); return mix(mix(vec3(l), c, .88), vec3(.54, .65, .44), .08); }';

	// La teinte du sol de chaque sorte, par jour de l'année. `prairie` ne se peint pas : elle est l'herbe sur laquelle les autres tables
	// sont réglées, et l'écart d'un sol de GRASSY à elle se reporte sur l'herbe que le plan montre ce jour-là
	static TINTS = {
		prairie: [[0, '#a7c58a'], [100, '#93cc68'], [160, '#8fc265'], [220, '#9fbf68'], [290, '#9cc070'], [365, '#a7c58a']],
		fauche: [[0, '#b4c890'], [100, '#a4d070'], [140, '#c3d47c'], [164, '#cdd486'], [172, '#dcd896'], [200, '#bdd07c'], [290, '#b2cc7e'], [365, '#b4c890']],
		ble: [[0, '#a9cc78'], [90, '#8fcf5c'], [135, '#a5cf68'], [160, '#d3cf74'], [185, '#ecc968'], [205, '#e8c264'], [212, '#e6d39a'], [255, '#dccb96'], [275, '#cfc996'], [310, '#bfc58c'], [335, '#aebf80'], [365, '#a9cc78']],
		mais: [[0, '#cbc49a'], [110, '#c9c29c'], [140, '#b9c58a'], [170, '#94c25e'], [200, '#6fae48'], [250, '#82a850'], [270, '#c2b26a'], [290, '#d2c79a'], [365, '#cbc49a']],
		colza: [[0, '#9cc474'], [95, '#a8d060'], [105, '#f0dc4c'], [130, '#eedb4e'], [142, '#a9c763'], [180, '#c8bd78'], [200, '#dfd09a'], [250, '#c9c58e'], [280, '#98c06c'], [365, '#9cc474']],
		tournesol: [[0, '#cbc49a'], [120, '#c4c29a'], [150, '#a9c879'], [185, '#86b85a'], [195, '#e9c938'], [222, '#e2bd34'], [235, '#b9ad66'], [262, '#b3a269'], [275, '#cfc898'], [365, '#cbc49a']],
		jachere: [[0, '#aabf87'], [110, '#98c368'], [200, '#a4bc68'], [280, '#a5b96e'], [365, '#aabf87']],
		verger: [[0, '#adc492'], [100, '#98ca6c'], [220, '#9fc06a'], [300, '#a6bd74'], [365, '#adc492']],
		vigne: [[0, '#c8bf9a'], [120, '#bcc08c'], [160, '#a6c070'], [260, '#a9b46a'], [300, '#c0b27a'], [365, '#c8bf9a']],
		eau: [[0, '#93c3c9'], [365, '#93c3c9']]
	};

	// Les sols en herbe, qui suivent celle que l'utilisateur a choisie. Une culture, une vigne ou une lande gardent leur table : reporté
	// sur une herbe pâle, leur écart donnerait des champs roses
	static GRASSY = ['fauche', 'jachere', 'verger'];

	// Les champs cultivés, que l'œil voit rayés : ni fleur ni touffe du pré n'y pousse. Une jachère garde les siennes
	static TILLED = ['fauche', 'ble', 'mais', 'colza', 'tournesol', 'verger', 'vigne'];

	// L'herbe fraiche que le sol montre au bord de l'eau, en mètres : un champ s'y arrête
	static LUSH = 4;

	// Les sols que rien ne peint, et qui montrent le pré du plan : un bois se lit à ses arbres, une friche et une lande à leurs massifs.
	// L'IGN en pose jusqu'entre les planches et les serres, où un aplat plus sec se lirait comme une terre à nu
	static BARE = ['prairie', 'bois', 'friche', 'lande'];

	// Quand se dessine un arbre nu, en [part, étendue] de ce que les feuilles ont fondu, chacun à son tirage entre les deux. `crown` est celui
	// d'un houppier, sur la fonte de ce houppier : il sort quand elle est assez avancée pour qu'il ne le perce pas. Au printemps, qui dure, il
	// ne rentre pas avant que le houppier ait à peu près le tiers de sa taille : une boule de feuilles resterait sinon des jours sur un tronc.
	// `alone` est celui qui est entre deux houppiers, sur la fonte de tout le bois : sorti au premier tiers de la chute, encore caché par eux, et
	// rentré au printemps avant qu'ils soient pleins, sans quoi il se lirait mort
	static BRANCHES = {
		autumn: { alone: [0, .3], crown: [.4, .45] },
		spring: { alone: [.25, .35], crown: [.37, .25] }
	};

	// Ce que devient une prairie sous un arbre : son ombre tant qu'il porte ses feuilles, puis une herbe à peine plus terne. L'écart se
	// reporte sur le sol de l'endroit : une litière brune se lirait comme une salissure au pied d'une haie
	static LITTER = [[0, '#9fba82'], [85, '#8fbf68'], [110, '#77a75a'], [255, '#7aa355'], [285, '#97b265'], [310, '#a0b672'], [365, '#9fba82']];

	// La sorte de sol de chaque sorte de l'IGN (`LandscapeLib`), et ce qui s'y plante
	static GROUNDS = {
		ble: 'ble', mais: 'mais', colza: 'colza', tournesol: 'tournesol', jachere: 'jachere', fauche: 'fauche', prairie: 'prairie',
		friche: 'friche', verger: 'verger', vigne: 'vigne', bois: 'bois', mixte: 'bois', peupleraie: 'bois', conifere: 'bois',
		lande: 'lande', bocage: 'bois', eau: 'eau'
	};

	static FORESTS = ['bois', 'mixte', 'peupleraie', 'conifere', 'lande', 'bocage'];

	/**
	 * Le paysage est allumé sauf si l'utilisateur l'a éteint sur cette structure, comme le relief (`MapSceneRelief.shown()`). Sans accès au
	 * stockage, il reste allumé.
	 */
	static shown(container) {

		try {
			return (localStorage.getItem(MapSceneLandscape.key(container)) !== '1');
		} catch(e) {
			return true;
		}

	}

	static remember(container, shown) {

		try {
			if(shown) {
				localStorage.removeItem(MapSceneLandscape.key(container));
			} else {
				localStorage.setItem(MapSceneLandscape.key(container), '1');
			}
		} catch(e) {
		}

	}

	// Par structure et par utilisateur, comme le relief (`MapSceneRelief.key()`) ; la ligne de la page publique porte un utilisateur vide
	static key(container) {
		const row = container.qs('[data-scene-landscape]');
		return MapSceneLandscape.STORAGE + row.dataset.structure +'-'+ row.dataset.user;
	}

	/**
	 * La donnée du paysage, lue une fois par structure : par la route des membres, ou par celle du jeton sur la page publique. La cuisson
	 * de ses bêtes (`production/map/model/`) se lit avec elle, et non à l'ouverture du plan : qui a éteint le paysage ne la télécharge pas.
	 * Sans elle, `beasts` est null et le paysage se monte sans bêtes.
	 */
	static load(container) {

		const url = container.qs('[data-scene-landscape]').dataset.url;

		if(MapSceneLandscape.loaded.has(url) === false) {

			// Sans contexte, qui verrouillerait la scène : le relief et la pose du décor envoient par elle pendant cette lecture
			const promise = new Ajax.Query().method('get').url(url).fetch().then(json => json.landscape);

			// Un échec se redemande au geste suivant
			promise.catch(() => MapSceneLandscape.loaded.delete(url));

			MapSceneLandscape.loaded.set(url, promise);

		}

		return Promise.all([
			MapSceneLandscape.loaded.get(url),
			SceneLoader.loadBake(container.qs('[data-scene-directory]'), 'map').catch(() => null)
		]).then(([landscape, beasts]) => (landscape === null) ? null : { ...landscape, beasts });

	}

	constructor(scene, plan, landscape) {

		this.s = scene;
		this.T = scene.crops.THREE;
		this.g = scene.geometry;
		this.plan = plan;
		this.source = landscape;
		this.seed = plan.structure;
		this.random = () => this.dice();
		this.toss(this.seed);
		this.group = new this.T.Group();
		this.kinds = [];
		this.time = { value: 0 };
		this.view = '';
		this.removed = false;
		this.mounted = false;
		this.moved = null;
		this.former = null;
		this.next = null;
		this.disposables = [];
		// Le bétail, placé avant que le paysage n'entre et montré ensuite (`release()`)
		this.gathered = null;
		this.herd = null;
		this.break = null;
		this.far = MapSceneLandscape.FAR;
		this.tris = 0;
		// Le sol du paysage est posé (`surface()`), et la façon dont il arrive
		this.laid = false;
		this.arrival = null;

	}

	/**
	 * Le montage, par tranches entre deux images. La promesse se tient quand le paysage est posé. Il n'attend pas la peau de ses bêtes,
	 * longue à calculer et trop petite pour se voir d'une vue d'ensemble : elles le rejoignent ensuite, et comptent alors dans le plafond
	 * de la scène.
	 */
	mount() {
		return this.spread(this.steps()).then(() => {
			this.mounted = true;
			this.spread(this.release()).then(() => this.s.detail?.renew());
			return this;
		});
	}

	// Déroule un travail entre deux images, par tranches. La promesse ne se tient pas si le paysage se retire avant la fin
	spread(steps) {

		return new Promise(resolve => {

			const next = deadline => {

				if(this.removed) {
					return;
				}

				// Une tranche au moins par appel, puis d'autres tant que dure le temps libre, ou vingt millisecondes : sous une animation, le
				// navigateur n'a jamais de temps libre et rappelle au délai
				const until = performance.now() + Math.max(20, deadline?.timeRemaining() ?? 0);
				let done = steps.next().done;

				while(done === false && performance.now() < until) {
					done = steps.next().done;
				}

				if(done) {
					resolve();
				} else if(typeof requestIdleCallback === 'function') {
					requestIdleCallback(next, { timeout: 16 });
				} else {
					setTimeout(next);
				}

			};

			if(typeof requestIdleCallback === 'function') {
				requestIdleCallback(next, { timeout: 16 });
			} else {
				setTimeout(next);
			}

		});

	}

	*steps() {

		yield* this.bounds();
		// Un paysage relu prend la place de l'ancien d'un coup, et qui a demandé « Moins d'animations » le voit arriver de même
		this.arrival = new MapSceneArrival(this, this.former !== null || this.s.still === true);
		this.print = JSON.stringify(this.placed());
		yield* this.split();
		yield* this.read();
		yield* this.masks();
		yield* this.raster();
		yield* this.paint();
		this.season(this.s.shown);
		yield;
		yield* this.water();
		yield;
		yield* this.models();
		yield;
		yield* this.sow();
		yield* this.gather();
		yield;
		yield* this.seedMatrices();
		yield* this.litter();
		if(!this.laid) yield* this.surface();

	}

	// Le sol du paysage entre dans la scène, champs, eaux et chemins : tout ce qu'il change à l'image se fait ici, et avant, rien ne s'en voit. La
	// coupe entre deux lieux est déjà là
	*surface() {

		// Refaire un tracé est long
		yield* this.s.decor.narrow((e, line) => this.ends(e, line));

		// Un paysage relu après un geste sur le décor (`renew()`) prend la place de l'ancien quand il est entier
		if(this.former !== null) {
			// L'ancien montrait ses bêtes
			yield* this.release();
			this.former.next = null;
			// Un geste fait pendant ce montage s'est noté sur l'ancien : le nouveau le reprend, et se relira une fois le geste fini
			this.moved = this.former.moved;
			// L'ancien voit qu'il est remplacé, et laisse affinés les cours d'eau tracés
			this.s.landscape = this;
			this.former.dispose();
			this.former = null;
		}

		this.ground();
		this.s.scene.add(this.group);
		this.settle();
		this.laid = true;
		this.s.attribute();

	}

	// La coupe entre deux lieux : celle que la scène montre, qui reste ainsi en place quand le paysage arrive, ou une autre si le décor a changé
	// depuis. Le paysage de chaque lieu va jusqu'à elle
	*split() {

		const { s, C, H, N, step } = this, shown = s.break;

		while(shown?.advance(0) === false) yield;

		this.break = shown?.heir() ?? MapSceneBreak.of(s);

		if(this.break === null) {
			return;
		}

		while(this.break.advance(0) === false) yield;

		yield* MapScene.slices(N, 32, j => {
			for(let i = 0; i < N; i++) this.shares[j * N + i] = this.break.place(C.x - H + (i + .5) * step, C.n + H - (j + .5) * step);
		});

	}

	// Ce que le paysage change à ce que le plan montre déjà : rien du pré ne pousse sur un chemin, dans l'eau ni dans un champ cultivé,
	// le cours d'eau que l'utilisateur a tracé sur un sol sans pente coule dans le sens de la rivière qu'il prolonge, l'enseigne et les pancartes
	// prennent la place que le paysage leur donne, et le décor par défaut lui laisse ses routes, ses chemins et ses eaux, à l'écart qu'y garde
	// un arbre de l'IGN (`free()`)
	settle() {

		if(this.s.sign?.scenic) this.s.moveSign(this.T, this.s.sign.scenic);
		if(this.s.boards?.scenic) this.s.moveBoards(this.s.boards.scenic);
		this.s.decor.cover(({ x, n }) => this.lane(x, n) < 1.5 || this.shore(x, n) < 1);
		this.s.meadow.bar(({ x, n }) => this.tilled(x, n) || this.lane(x, n) < .5 || this.shore(x, n) < 1.3 || this.break?.clear(x, n) === false);

		for(const e of this.s.decor.elements.filter(e => e.kit === 'cours-eau' && e.trace !== null)) {

			const flow = this.onto(MapSceneDecor.lineOf(e));

			if(flow !== null) {
				this.s.decor.course(e, flow);
			}

		}

	}

	// Le hasard repart de chaque place à semer : la graine de l'objet de l'IGN qui la porte (`read()`), et son rang `i`, `j` dans cet objet.
	// Un arbre garde donc son essence et sa taille, quoi que la semaine d'ouverture ou un hangar posé retire ou ajoute avant lui
	toss(seed, i = 0, j = 0) {
		this.dice = MapSceneCrops.random(seed + Math.imul(i + 1, 0x9E3779B1) + Math.imul(j + 1, 0x85EBCA6B));
	}

	noise(x, y) { return MapScene.noise(x, y); }

	// --- Le cadre : le carré peint autour des îlots tels qu'ils sont posés

	// Son milieu `C`, son demi-côté `H`, et `far`, jusqu'où vont les volumes
	static square(land) {

		const hulls = land.islands.flatMap(island => land.moved(island)), xs = hulls.map(p => p.x), ns = hulls.map(p => p.n);
		const x0 = Math.min(...xs), x1 = Math.max(...xs), n0 = Math.min(...ns), n1 = Math.max(...ns), C = { x: (x0 + x1) / 2, n: (n0 + n1) / 2 };
		const { HALF_MIN, HALF_REACH, HALF_MAX, FAR, EDGE: { margin, wave, fade } } = MapSceneLandscape, half = Math.max(x1 - x0, n1 - n0) / 2, around = MapSceneBreak.REACH + wave + fade;

		return {
			C,
			H: Math.max(HALF_MIN, Math.min(HALF_MAX, half + HALF_REACH), half + around + margin),
			far: Math.max(FAR, Math.max(...hulls.map(p => Math.hypot(p.x - C.x, p.n - C.n))) + around)
		};

	}

	*bounds() {

		Object.assign(this, MapSceneLandscape.square(this.g.land));
		this.N = MapSceneLandscape.GRID;
		this.step = 2 * this.H / this.N;
		this.border = MapSceneMeadow.BAND;
		// Le rang de l'îlot dont le paysage couvre chaque case : le premier partout, puis chacun jusqu'à la coupe (`split()`)
		this.shares = new Uint16Array(this.N * this.N);

		yield;

	}

	// Ce qui reste du paysage à l'approche de son bord, de 1 à 0 : ses volumes s'y raréfient et rapetissent, ses cours d'eau s'y effacent.
	// Ce bord est celui du carré peint, où le sol s'efface aussi (`ground()`), ou la limite ronde `far`, que le sol passe, ou la coupe entre deux
	// lieux (`MapSceneBreak`)
	fringe(x, n) {
		return this.faded(x, n) * (this.break?.keep(x, n) ?? 1);
	}

	// Le même bord sans la coupe, qui arrête l'eau net au lieu de l'effacer
	faded(x, n) {

		const { EDGE: { margin, wave, fade } } = MapSceneLandscape;
		const square = this.H - margin - Math.max(Math.abs(x - this.C.x), Math.abs(n - this.C.n));
		const away = Math.min(square, this.far - Math.hypot(x - this.C.x, n - this.C.n));

		if(away >= wave + fade) {
			return 1;
		}

		const k = Math.max(0, Math.min(1, (away - wave * this.noise(x * .018, n * .018)) / fade));

		return k * k * (3 - 2 * k);

	}

	inside(x, n, m = 6) { return Math.abs(x - this.C.x) < this.H - m && Math.abs(n - this.C.n) < this.H - m; }

	// Une grille de distances, en mètres, à ce que `draw` trace en polygones, en lignes ou en disques
	*field(draw) {
		const N = this.N, H = this.H, C = this.C, step = this.step, P = q => [(q.x - C.x + H) / step, (C.n + H - q.n) / step];
		const c = document.createElement('canvas'); c.width = c.height = N;
		const x = c.getContext('2d', { willReadFrequently: true });
		x.fillStyle = x.strokeStyle = '#fff'; x.lineJoin = x.lineCap = 'round';
		const poly = pts => { x.beginPath(); pts.forEach((q, i) => x[i ? 'lineTo' : 'moveTo'](...P(q))); x.closePath(); x.fill(); };
		const line = (pts, w) => { x.lineWidth = Math.max(1, w / step); x.beginPath(); pts.forEach((q, i) => x[i ? 'lineTo' : 'moveTo'](...P(q))); x.stroke(); };
		const disc = (q, r) => { x.beginPath(); x.arc(...P(q), Math.max(.8, r / step), 0, 7); x.fill(); };
		draw(poly, line, disc);
		yield;
		const d = x.getImageData(0, 0, N, N).data, sources = new Uint8Array(N * N);
		yield* MapScene.slices(N, 40, j => { for(let i = j * N; i < (j + 1) * N; i++) sources[i] = (d[i * 4 + 3] > 100) ? 1 : 0; });
		return yield* MapSceneMeadow.distance(sources, N, N, step);
	}

	// L'îlot dont le paysage couvre ce point de la scène
	region(x, n) {
		const N = this.N, i = Math.max(0, Math.min(N - 1, Math.floor((x - this.C.x + this.H) / this.step))), j = Math.max(0, Math.min(N - 1, Math.floor((this.C.n + this.H - n) / this.step)));
		return this.shares[j * N + i];
	}

	// Un tracé coupé à la part de son îlot : les morceaux qui y tombent, chacun mené jusqu'à la coupe
	runs(line, island) {
		if(this.g.land.islands.length === 1) return [line];
		const mine = p => this.region(p.x, p.n) === island;
		const cut = (a, b) => { let lo = a, hi = b; for(let i = 0; i < 8; i++) { const m = { x: (lo.x + hi.x) / 2, n: (lo.n + hi.n) / 2 }; if(mine(m)) lo = m; else hi = m; } return lo; };
		const out = [];
		let run = null, prev = null;
		for(const p of MapSceneDecor.cut(line, 2)) {
			const inside = mine(p);
			if(inside && run === null) run = (prev === null) ? [] : [cut(p, prev)];
			if(inside) run.push(p);
			else if(run !== null) { run.push(cut(prev, p)); out.push(run); run = null; }
			prev = p;
		}
		if(run !== null) out.push(run);
		return out.filter(r => r.length > 1);
	}

	// --- La donnée : chaque objet en mètres de la scène, copié au décalage de chaque îlot, comme le relief (`MapSceneRelief`), et
	// gardé dans la part de cet îlot : les parcelles coupées par la carte du sol, les tracés coupés à la part, les bâtiments et les
	// arbres entiers ou pas du tout

	*read() {

		const [lng0, lat0] = this.plan.center, kx = 111320 * Math.cos(lat0 * Math.PI / 180), ky = 110540;
		const { divisions, scale } = this.source, islands = this.g.land.islands;
		const lines = ['riviere', 'ruisseau', 'fosse', 'route', 'chemin', 'haie'];
		const lakes = islands.map(() => []), tiles = yield* this.ranked(), mended = yield* this.mended(tiles);
		const { C, H } = this, square = { x0: C.x - H, x1: C.x + H, n0: C.n - H, n1: C.n + H };

		this.objects = [];

		for(const tile of tiles) {

			yield* MapScene.slices(tile.features.length, 40, k => {

				const feature = tile.features[k], [kind, size, own, building] = feature, positions = mended.get(feature) ?? own, real = [];

				for(let i = 0; i < positions.length; i += 2) {
					const lng = (tile.x + positions[i] / scale) / divisions.lng, lat = (tile.y + positions[i + 1] / scale) / divisions.lat;
					real.push({ x: (lng - lng0) * kx, n: (lat - lat0) * ky });
				}

				// Le tirage d'un objet part de sa place à l'IGN, la même quelles que soient la semaine et les parcelles montrées
				const seed = (tile.x * scale + own[0]) * 7919 + tile.y * scale + own[1];
				// Les côtés qu'un bord de tuile fait encore, là où la donnée s'arrête
				const at = i => ({ x: positions[2 * i], n: positions[2 * i + 1] }), cuts = (MapSceneLandscape.GROUNDS[kind] === undefined) ? [] : real.map((_, i) => MapSceneLandscape.tiled(at(i), at((i + 1) % real.length), scale));

				islands.forEach((island, k) => {

					const points = real.map(p => ({ x: p.x + island.offset.x, n: p.n + island.offset.n }));

					if(kind === 'eau') {
						lakes[k].push({ kind, points, island: k, seed, cuts, shut: this.shut(tile, kx, ky).map(side => ({ ...side, at: side.at + island.offset[side.axis] })) });
						return;
					}

					// Un bois recousu entoure parfois tout le carré sans y avoir d'angle
					if((MapSceneLandscape.GROUNDS[kind] === undefined) ? points.every(p => this.inside(p.x, p.n, 0) === false) : MapSceneDecor.apart(MapSceneDecor.extent(points), square)) {
						return;
					}

					if(lines.includes(kind)) {
						for(const run of this.runs(points, k)) this.objects.push({ kind, size: size / 10, points: run, island: k, seed });
					} else if(MapSceneLandscape.GROUNDS[kind] !== undefined || points.every(p => this.region(p.x, p.n) === k)) {
						this.objects.push({ kind, size: size / 10, points, island: k, seed, building, cuts });
					}

				});

			});

			yield;

		}

		// Un plan d'eau qui entre dans le carré se lit jusqu'à sa rive, de tuile en tuile
		for(const pieces of lakes) {
			const reached = pieces.filter(({ points }) => points.some(p => this.inside(p.x, p.n, 0)));
			for(const { points } of reached) reached.push(...pieces.filter(other => reached.includes(other) === false && MapSceneLandscape.touching(points, other.points)));
			this.objects.push(...reached);
		}

	}

	// La base rend les tuiles, et l'IGN leurs objets, dans l'ordre du moment. Deux parcelles qui se recouvrent, deux affluents ou deux
	// troupeaux voisins se départagent à leur rang : il vient ici de leur place, la même à chaque ouverture
	*ranked() {

		const tiles = [];
		const before = (a, b) => {
			const i = a[2].findIndex((v, i) => v !== b[2][i]);
			return (i === -1) ? (a[2].length - b[2].length) || ((JSON.stringify(a) < JSON.stringify(b)) ? -1 : 1) : a[2][i] - (b[2][i] ?? -1);
		};

		for(const tile of [...this.source.tiles].sort((a, b) => a.y - b.y || a.x - b.x)) {
			tiles.push({ ...tile, features: [...tile.features].sort(before) });
			yield;
		}

		return tiles;

	}

	// Le bord d'une tuile coupe un bâtiment ou une parcelle, et chaque morceau tirerait ses teintes, son usage, ses rangs et sa fauche. Ils sont
	// de la même sorte et se partagent un bout de ce bord, ce que deux voisins ne font pas : recousus, ils rendent au plus grand le
	// contour entier, et rien aux autres. `mended()` rend les positions de chaque objet qu'il a changé, comptées de sa tuile
	*mended(tiles) {

		const { scale } = this.source, { GROUNDS, rims } = MapSceneLandscape, mended = new Map(), pieces = [], seams = new Map(), pairs = [];

		for(const { x, y, features } of tiles) {

			for(const feature of features) {

				const [kind, size, positions, building] = feature;

				if((MapSceneHamlet.KINDS.includes(kind) || (GROUNDS[kind] !== undefined && kind !== 'eau')) && (positions.includes(0) || positions.includes(scale))) {
					// Au dixième de mètre, là où deux tuiles écrivent le même point
					const ring = Array.from({ length: positions.length / 2 }, (_, i) => ({ x: x * scale + positions[2 * i], n: y * scale + positions[2 * i + 1] }));
					const area = MapSceneDecor.area(ring);
					pieces.push({ feature, x, y, ring: (area < 0) ? ring.reverse() : ring, area: Math.abs(area), rank: pieces.length, like: JSON.stringify([kind, size, building]) });
				}

			}

			yield;

		}

		yield* this.recornered(pieces);

		for(const piece of pieces) {

			const own = [];
			piece.group = [piece];

			// Un bout de bord va d'un angle du morceau à l'autre, quoi que la coupe ait laissé de points entre eux
			for(const { axis, at, from, to, sense } of rims([piece.ring], scale)) {
				const last = own.at(-1);
				if(last?.axis === axis && last.at === at && last.to === from && last.sense === sense) last.to = to;
				else own.push({ piece, axis, at, from, to, sense });
			}

			for(const p of own) {
				const key = [p.axis, p.at, piece.like].join(), facing = seams.get(key) ?? [];
				for(const q of facing) {
					const common = Math.min(p.to, q.to) - Math.max(p.from, q.from);
					if(p.sense !== q.sense && common * 2 > Math.min(p.to - p.from, q.to - q.from)) pairs.push({ p, q, part: common / (Math.max(p.to, q.to) - Math.min(p.from, q.from)) });
				}
				seams.set(key, [...facing, p]);
			}

			yield;

		}

		// Le registre et la BD TOPO donnent parfois le même verger, à un mètre près : un morceau va d'abord à celui qui lui répond le mieux
		for(const { p, q } of pairs.sort((a, b) => b.part - a.part)) {
			if(p.taken !== true && q.taken !== true) {
				p.taken = q.taken = true;
				if(p.piece.group !== q.piece.group) {
					const group = [...p.piece.group, ...q.piece.group];
					for(const piece of group) piece.group = group;
				}
			}
		}

		for(const piece of pieces) if(piece.group.length > 1 && mended.has(piece.feature) === false) {

			// Le plus grand morceau donne son tirage à l'ensemble
			const group = piece.group.sort((a, b) => b.area - a.area || a.rank - b.rank), whole = MapSceneLandscape.sewn(group.map(({ ring }) => ring), scale);

			for(const [i, { feature, x, y }] of group.entries()) {
				mended.set(feature, (whole[i] ?? []).flatMap(p => [p.x - x * scale, p.n - y * scale]));
			}

			yield;

		}

		return mended;

	}

	// `LandscapeLib::simplify()` ôte un angle à moins d'un mètre de la ligne qui le remplace. Quand il l'ôte d'un seul des deux morceaux, leurs
	// bouts de bord ne se répondent plus : celui qui l'a gardé le rend à l'autre
	*recornered(pieces) {

		const { scale } = this.source, { SIMPLIFIED, rims } = MapSceneLandscape, corners = new Map(), name = (axis, p, like) => [axis, p.x, p.n, like].join(), same = (p, q) => p.x === q.x && p.n === q.n;

		for(const piece of pieces) for(const p of piece.ring) for(const axis of ['x', 'n']) if(p[axis] % scale === 0) {
			const key = name(axis, p, piece.like);
			corners.set(key, [...corners.get(key) ?? [], piece]);
		}

		yield;

		for(const piece of pieces) {

			for(const { axis, at, from, to } of rims([piece.ring], scale)) for(const [held, lost] of [[from, to], [to, from]].map(ends => ends.map(v => (axis === 'x') ? { x: at, n: v } : { x: v, n: at }))) {

				for(const { ring, x, y } of corners.get(name(axis, held, piece.like)) ?? []) {

					if((x === piece.x && y === piece.y) || ring.some(p => same(p, lost))) {
						continue;
					}

					const i = ring.findIndex(p => same(p, held)), side = [i, (i + ring.length - 1) % ring.length].find(k => ScenePlanGeometry.distanceToSegment(lost, ring[k], ring[(k + 1) % ring.length]) < SIMPLIFIED);

					if(side !== undefined) {
						ring.splice(side + 1, 0, lost);
					}

				}

			}

			yield;

		}

	}

	// Vrai quand ce côté d'un contour est un bord de tuile
	static tiled(a, b, scale) {
		return (a.x === b.x && a.x % scale === 0) || (a.n === b.n && a.n % scale === 0);
	}

	// Ce que ces contours, tous dans le sens direct, longent d'un bord de tuile. Un bout passé dans les deux sens n'est pas un mur : deux morceaux
	// s'y tournent le dos, ou la coupe y relie deux avancées du même
	static rims(rings, scale) {

		const lines = new Map(), out = [];

		for(const ring of rings) for(let i = 0; i < ring.length; i++) {

			const a = ring[i], b = ring[(i + 1) % ring.length];

			if(MapSceneLandscape.tiled(a, b, scale)) {
				const axis = (a.x === b.x) ? 'x' : 'n', key = axis + a[axis];
				if(lines.has(key) === false) lines.set(key, { axis, at: a[axis], passes: [] });
				lines.get(key).passes.push((axis === 'x') ? [a.n, b.n] : [a.x, b.x]);
			}

		}

		for(const { axis, at, passes } of lines.values()) {

			const stops = [...new Set(passes.flat())].sort((a, b) => a - b);

			for(let k = 1; k < stops.length; k++) {
				const [from, to] = [stops[k - 1], stops[k]], sense = passes.reduce((sum, [a, b]) => sum + ((a <= from && b >= to) ? 1 : (b <= from && a >= to) ? -1 : 0), 0);
				if(sense !== 0) out.push({ axis, at, from, to, sense: Math.sign(sense) });
			}

		}

		return out;

	}

	// Les contours que font ces morceaux recousus, le plus grand d'abord : leurs murs, sans ce qu'ils se partagent d'un bord de tuile
	static sewn(rings, scale) {

		const G = ScenePlanGeometry, name = p => p.x + ' ' + p.n, walls = new Map(), whole = [], edge = p => p.x % scale === 0 || p.n % scale === 0;
		// Un mur va d'un point du bord au suivant
		const wall = run => { const key = name(run[0]); if(walls.has(key)) walls.get(key).push(run); else walls.set(key, [run]); };

		for(const ring of rings) {

			const first = ring.findIndex(edge);
			let run = [ring[first]];

			for(let i = 1; i <= ring.length; i++) {
				const p = ring[(first + i) % ring.length];
				run.push(p);
				if(edge(p)) {
					if(run.length > 2 || MapSceneLandscape.tiled(run[0], p, scale) === false) wall(run);
					run = [p];
				}
			}

		}

		for(const { axis, at, from, to, sense } of MapSceneLandscape.rims(rings, scale)) {
			const run = [from, to].map(v => (axis === 'x') ? { x: at, n: v } : { x: v, n: at });
			wall((sense > 0) ? run : run.reverse());
		}

		for(const runs of walls.values()) while(runs.length > 0) {

			// Un contour qui se touche lui-même se parcourt en plusieurs boucles, chacune insérée où elle quitte la précédente
			const loop = [], path = [[runs[0][0]]];

			while(path.length > 0) {
				const next = walls.get(name(path.at(-1).at(-1)))?.pop();
				if(next === undefined) loop.push(path.pop());
				else path.push(next);
			}

			// Un point au bord d'une tuile n'est un angle que si un mur y tourne
			const points = loop.reverse().slice(1).flatMap(run => run.slice(1)), kept = points.filter((p, i) => edge(p) === false || G.distanceToSegment(p, points.at(i - 1), points[(i + 1) % points.length]) > 2);

			// Un contour qui tourne à rebours est celui d'un trou : les tuiles n'en donnent pas, et la parcelle le couvre
			if(kept.length > 2 && MapSceneDecor.area(kept) > 0) {
				whole.push(kept);
			}

		}

		return whole.sort((a, b) => MapSceneDecor.area(b) - MapSceneDecor.area(a));

	}

	// Les côtés d'une tuile au-delà desquels la donnée s'arrête : leur axe, leur place dessus, et le sens où va la tuile
	shut({ x, y }, kx, ky) {

		const [lng0, lat0] = this.plan.center, { divisions } = this.source;
		const sides = [
			{ axis: 'x', at: x / divisions.lng, sense: 1, next: [x - 1, y] }, { axis: 'x', at: (x + 1) / divisions.lng, sense: -1, next: [x + 1, y] },
			{ axis: 'n', at: y / divisions.lat, sense: 1, next: [x, y - 1] }, { axis: 'n', at: (y + 1) / divisions.lat, sense: -1, next: [x, y + 1] }
		];

		return sides.filter(({ next }) => this.source.tiles.some(tile => tile.x === next[0] && tile.y === next[1]) === false)
			.map(({ axis, at, sense }) => ({ axis, at: (axis === 'x') ? (at - lng0) * kx : (at - lat0) * ky, sense }));

	}

	// Ce que le paysage lit du décor, ou de ces seuls `elements`. Un tracé s'y écrit autour de la place de son élément
	placed(elements = this.s.decor.elements) {

		const abs = (e, line) => line ? line.map(q => ({ x: q.x + e.p.x, n: q.n + e.p.n })) : null;

		return elements.map(e => ({
			kit: e.kit, p: { x: e.p.x, n: e.p.n }, wide: e.wide,
			building: Boolean(e.building), model: Boolean(e.model),
			trace: abs(e, e.trace), ring: abs(e, e.ring)
		}));

	}

	// Ce que `placed()` lit d'un élément, à comparer
	shape(e) {
		return JSON.stringify(this.placed([e])[0]);
	}

	// La place d'un élément du décor dans une grille de distances (`field()`)
	stamp(e, poly, line, disc) {
		if(e.trace) line(e.trace, (e.wide ?? 2) + 2);
		else if(e.ring) poly(e.ring);
		else disc(e.p, e.building || e.model || ['hangar', 'bureau', 'poulailler-mobile'].includes(e.kit) ? 9 : /arbre|saule|chene|fruitier|portail|mare/.test(e.kit) ? 4 : 8);
	}

	// --- Où s'arrête la donnée : la distance de chaque point à ce que l'utilisateur a tracé ou posé, et aux eaux et routes de l'IGN

	*masks() {

		const g = this.g, D = MapSceneDecor;

		this.elements = this.placed();
		// Un geste venu depuis la coupe, même défait ensuite, fait relire le paysage (`renew()`)
		if(JSON.stringify(this.elements) !== this.print) this.print = null;
		// Les cours d'eau tracés, tels que `water()` les redessine : un geste peut les bouger pendant le montage
		this.courses = this.s.decor.elements.filter(e => e.kit === 'cours-eau' && e.trace !== null).map(e => ({ e, was: { ...e }, trace: D.lineOf(e), shape: this.shape(e) }));

		this.dZone = yield* this.field(poly => { for(const b of g.beds) poly(g.corners(b)); for(const z of g.zones.values()) poly(z); for(const p of g.plots.values()) poly(p.points); });
		yield;
		this.dDecor = yield* this.field((poly, line, disc) => {
			for(const e of this.elements) this.stamp(e, poly, line, disc);
		});
		yield;

		// Les cours d'eau à la largeur de leur classe. Un fossé de la plus petite classe se creuse d'un mètre : la BD TOPO y range aussi
		// les ruisseaux
		const water = ['riviere', 'ruisseau', 'fosse'];
		const drawn = this.objects.filter(o => water.includes(o.kind)).map(o => ({
			line: o.points, kind: o.kind, island: o.island,
			wide: (o.kind === 'fosse' && o.size <= MapSceneLandscape.STREAM) ? 1 : (o.size > 0) ? o.size : MapSceneLandscape.STREAM
		}));
		// L'IGN coupe un cours d'eau à chaque nœud : il se lit d'une source à une embouchure, sans quoi un morceau qui finit sur la
		// structure ne saurait pas la contourner
		const beds = [], farmed = yield* this.farmed(drawn);

		for(const { line, ...river } of this.chained(drawn)) {
			yield;
			for(const kept of this.undoubled(line)) {

				let runs = farmed.skirted(kept, river.parts), lost = (farmed === this) ? 0 : this.lost(runs);
				yield;

				// Entre deux jardins, l'eau peut n'avoir pas d'issue, ou longer une haie qui la cache : elle fait alors le tour de la parcelle,
				// sauf s'il la mène sur une planche, au bout d'un tracé
				if(farmed !== this && (runs.length > 1 || lost > 0)) {
					const whole = this.skirted(kept, river.parts), dry = whole.every(run => MapSceneDecor.cut(run, 2).every(p => Math.max(this.gap(p), farmed.gap(p)) > 0));
					yield;
					if(dry && (whole.length < runs.length || (whole.length === runs.length && this.lost(whole) < lost))) runs = whole;
				}

				for(const bed of runs) {
					yield;
					beds.push(...this.parted({ ...river, line: bed }));
				}

			}
		}

		yield;
		// Avant que les tracés ne les fassent venir à eux : l'un d'eux peut encore bouger (`ends()`)
		this.beds = beds;
		this.rivers = this.joined(beds);
		yield;

		// Les tuiles coupent un plan d'eau à leur bord : ses morceaux se touchent le long d'une couture, qui n'est pas une rive
		const cuts = [];

		for(const o of this.objects.filter(o => o.kind === 'eau')) {
			cuts.push({ whole: o.points, points: this.closed(this.folded(o), o.shut) });
			yield;
		}

		// La coupe peut n'en laisser qu'un point, que la moindre surface écarte
		const pools = [], twins = [];
		yield* MapScene.slices(cuts.length, 1, i => {
			const { whole, points } = cuts[i];
			if(ScenePlanGeometry.area(points) > 1 && this.shard(whole, points, cuts) === false) pools.push(points);
		});
		yield* MapScene.slices(pools.length, 1, i => {
			twins.push(pools.filter(other => other !== pools[i] && MapSceneLandscape.touching(pools[i], other)).map(other => ({ line: [...other, other[0]], box: MapSceneDecor.extent(other) })));
		});
		const sewn = (p, k) => twins[k].some(({ line, box }) => MapSceneLandscape.farFrom(box, p) < .3 && MapSceneLandscape.nearest([line], p).L < .3);
		yield;
		this.lakes = [];

		for(const [k, points] of pools.entries()) {
			const seam = new Set();
			yield* MapScene.slices(points.length, 50, i => { if(sewn(points[i], k)) seam.add(points[i]); });
			this.lakes.push(MapSceneLandscape.rounded(points, true, p => seam.has(p)));
			yield;
		}

		this.rivers = yield* this.connected(this.rivers, this.streams(), this.lakes);
		yield;
		yield* this.taper();
		for(const river of this.rivers) river.bed = MapSceneLandscape.rounded(river.line, false, () => false, MapSceneLandscape.MEANDER);
		yield;
		this.merged();
		yield;
		// Un chemin de l'IGN s'efface devant ce que l'utilisateur a tracé, par la règle de l'eau, et une route devant sa route seule
		const traced = kits => this.elements.filter(e => e.trace !== null && kits.includes(e.kit)).map(e => e.trace), tracks = traced(MapSceneDecor.WALKED);
		const roads = [];

		for(const o of this.objects.filter(o => o.kind === 'route' || o.kind === 'chemin')) {
			const wide = (o.size > 0) ? Math.min(12, o.size) : (o.kind === 'route') ? 5 : 2.5;
			for(const line of this.undoubled(o.points, (o.kind === 'chemin') ? tracks : traced(['route']), false)) roads.push({ line, wide, kind: o.kind, island: o.island });
			yield;
		}

		this.roads = yield* this.connected(roads, tracks);
		yield;
		this.trails = yield* this.led();

		for(const river of this.rivers) {
			yield;
			river.bed = this.aside(river);
		}

		yield;
		yield* this.drained();
		yield;

		this.dWater = yield* this.field((poly, line) => {
			for(const { bed, wide, ends } of this.rivers) line(this.widths(MapSceneDecor.cut(bed, 3), ends).filter(p => p.k > MapSceneLandscape.THIN), wide);
			for(const lake of this.lakes) poly(lake);
		});
		yield;
		this.dRoad = yield* this.field((poly, line) => { for(const { line: l, wide } of this.trails) line(l, wide); });
		yield;
		this.paths = yield* this.indexed(this.trails);
		yield;
		this.banks = yield* this.indexed(this.rivers.map(({ bed, wide, ends }) => { const line = this.widths(MapSceneDecor.cut(bed, 3), ends); return { line, wides: line.map(p => wide * p.k), code: 0 }; })
			.concat(this.lakes.map(lake => ({ line: [...lake, lake[0]], wide: 0, code: 0 }))));
		this.basin = yield* this.pooled(sewn);
		yield;

	}

	// Les rives des plans d'eau rangées par case comme les chemins, dans une grille à elles : un plan d'eau se dessine jusqu'à sa rive,
	// au-delà du carré peint. Une case dont le milieu est dans l'eau compte un demi-segment de plus, et le nuanceur en part pour savoir de
	// quel côté de la rive est chacun de ses points
	*pooled(sewn) {

		const { CELLS, MARGIN } = MapSceneLandscape, G = ScenePlanGeometry, rings = this.lakes.map(lake => [...lake, lake[0]]);

		if(rings.length === 0) {
			return { C: this.C, H: 0, cells: null, data: [], count: 0 };
		}

		const { x0, x1, n0, n1 } = MapSceneDecor.extent(this.lakes.flat()), C = { x: (x0 + x1) / 2, n: (n0 + n1) / 2 }, H = Math.max(x1 - x0, n1 - n0) / 2 + MARGIN, side = 2 * H / CELLS;
		const rims = [];

		for(const [k, ring] of rings.entries()) {
			let from = sewn(ring[0], k), code = null;
			yield* MapScene.slices(ring.length - 1, 256, i => {
				const p = ring[i], q = ring[i + 1], to = sewn(q, k), seam = (from && to && sewn(G.lerp(p, q, .5), k)) ? 1 : 0;
				if(code === seam) rims.at(-1).line.push(q);
				else rims.push({ line: [p, q], wide: 0, code: seam });
				from = to;
				code = seam;
			});
			yield;
		}

		const { cells, data, count } = yield* this.indexed(rims, { C, H }), column = x => Math.round((x - C.x + H) / side);

		for(const ring of rings) {

			// Où la rive croise le milieu de chaque rangée de cases
			const cross = Array.from({ length: CELLS }, () => []), row = n => (C.n + H - n) / side - .5;

			for(let i = 1; i < ring.length; i++) {
				const p = ring[i - 1], q = ring[i];
				for(let j = Math.max(0, Math.floor(row(Math.max(p.n, q.n)))); j <= Math.min(CELLS - 1, Math.ceil(row(Math.min(p.n, q.n)))); j++) {
					const n = C.n + H - (j + .5) * side;
					if((p.n > n) !== (q.n > n)) cross[j].push(p.x + (n - p.n) / (q.n - p.n) * (q.x - p.x));
				}
			}

			cross.forEach((found, j) => {
				found.sort((a, b) => a - b);
				for(let c = 0; c + 1 < found.length; c += 2) for(let i = column(found[c]); i < column(found[c + 1]); i++) cells[(j * CELLS + i) * 2 + 1] = Math.floor(cells[(j * CELLS + i) * 2 + 1]) + .5;
			});

			yield;

		}

		return { C, H, cells, data, count };

	}

	// Le tour d'un plan d'eau que la donnée coupe : il en suivrait le bord tout droit, il se ferme en deçà par une rive irrégulière
	closed(ring, shut) {

		const G = ScenePlanGeometry, [near, deep] = MapSceneLandscape.CLOSE;

		return shut.reduce((ring, { axis, at, sense }) => {

			if(ring.every(p => Math.abs(p[axis] - at) > .5)) {
				return ring;
			}

			const other = (axis === 'x') ? 'n' : 'x', bank = v => at + sense * (near + (deep - near) * (.6 * this.noise(v * .008, at) + .3 * this.noise(v * .025, at) + .1 * this.noise(v * .09, at))), kept = p => (p[axis] - bank(p[other])) * sense > 0;
			const first = ring.findIndex(kept);

			if(first === -1) {
				return [];
			}

			// Où la rive passe du côté gardé `a` au côté perdu `b`
			const cut = (a, b) => { let lo = a, hi = b; for(let i = 0; i < 12; i++) { const m = G.lerp(lo, hi, .5); if(kept(m)) lo = m; else hi = m; } return lo; };
			const turned = [...ring.slice(first), ...ring.slice(0, first + 1)], out = [turned[0]];

			for(let i = 1; i < turned.length; i++) {
				const [p, q] = [turned[i - 1], turned[i]], [was, is] = [kept(p), kept(q)];
				if(was && is === false) out.push(cut(p, q));
				if(was === false && is) {
					const from = out.at(-1), to = cut(q, p), steps = Math.max(1, Math.ceil(Math.abs(to[other] - from[other]) / 5));
					for(let k = 1; k < steps; k++) { const v = from[other] + (to[other] - from[other]) * k / steps; out.push({ [axis]: bank(v), [other]: v }); }
					out.push(to);
				}
				if(is && i < turned.length - 1) out.push(q);
			}

			return out;

		}, ring);

	}

	// Vrai quand la coupe ne laisse d'un plan d'eau que quelques mètres, qu'aucune autre tuile ne prolonge
	shard(whole, points, all) {
		const [before, after] = [whole, points].map(ring => ScenePlanGeometry.area(ring));
		return after < MapSceneLandscape.SHARD && after < before * .95 && all.every(other => other.points === points || MapSceneLandscape.touching(points, other.points) === false);
	}

	// Le tour d'un plan d'eau dans la part de son îlot : la coupe qui le traverse lui fait une rive
	folded({ points, island }) {

		if(MapSceneDecor.cut([...points, points[0]], 2).every(p => this.region(p.x, p.n) !== island)) {
			return [];
		}

		return this.break?.shored(points, island) ?? points;

	}

	// Les cours d'eau que l'utilisateur a tracés
	streams() {
		return this.elements.filter(e => e.trace !== null && MapSceneDecor.KITS[e.kit]?.water === true && MapSceneDecor.KITS[e.kit]?.traced === true).map(e => e.trace);
	}

	// Les cours d'eau de l'IGN mis bout à bout là où ils se touchent, dans la part d'un même îlot. À un confluent, le lit continue dans le
	// tronçon de la même classe, puis dans le plus droit, et l'affluent s'y arrête. `parts` garde les tronçons, dont `parted()` relit la
	// classe. `sense` dit si la ligne suit l'ordre où l'IGN a saisi ses points, qui est celui du courant, et `span` garde ses deux bouts
	chained(rivers) {

		const G = ScenePlanGeometry, { MEET } = MapSceneLandscape;

		rivers = rivers.map(river => ({ ...river, box: MapSceneDecor.extent(river.line) }));

		// Le bout 2i est le premier point du tronçon i, le bout 2i + 1 le dernier
		const ends = rivers.flatMap(({ line }) => [[line[0], line[1]], [line.at(-1), line.at(-2)]].map(([p, before]) => ({ p, out: G.norm(G.sub(p, before)) })));
		const joints = [], sorted = ends.map(({ p }, end) => ({ p, end })).sort((a, b) => a.p.x - b.p.x);

		// D'ouest en est, un bout ne se compare qu'aux suivants à moins de MEET
		for(const [i, { p, end }] of sorted.entries()) for(let j = i + 1; j < sorted.length && sorted[j].p.x - p.x < MEET; j++) {
			const a = Math.min(end, sorted[j].end), b = Math.max(end, sorted[j].end), A = rivers[a >> 1], B = rivers[b >> 1];
			if(A !== B && A.island === B.island && G.length(G.sub(p, sorted[j].p)) < MEET) {
				joints.push({ a, b, alike: (A.kind === B.kind && A.wide === B.wide) ? 1 : 0, bend: G.dot(ends[a].out, ends[b].out) });
			}
		}

		const other = new Map();

		for(const { a, b } of joints.sort((p, q) => q.alike - p.alike || p.bend - q.bend || p.a - q.a || p.b - q.b)) {
			if(other.has(a) === false && other.has(b) === false) {
				other.set(a, b);
				other.set(b, a);
			}
		}

		const seen = new Set(), out = [];
		const walk = end => {
			const parts = [], line = [];
			let sense = 0;
			while(end !== undefined && seen.has(end >> 1) === false) {
				const river = rivers[end >> 1], points = (end & 1) ? [...river.line].reverse() : river.line;
				seen.add(end >> 1);
				parts.push(river);
				sense += ((end & 1) ? -1 : 1) * MapSceneDecor.lengthOf(river.line);
				line.push(...points.slice(line.length > 0 ? 1 : 0));
				end = other.get(end ^ 1);
			}
			out.push({ line, parts, nodes: parts.flatMap(part => [part.line[0], part.line.at(-1)]), island: parts[0].island, sense, span: [line[0], line.at(-1)] });
		};

		// Depuis les bouts libres d'abord : ce qui reste ensuite est une boucle
		for(let end = 0; end < ends.length; end++) if(other.has(end) === false && seen.has(end >> 1) === false) walk(end);
		for(let end = 0; end < ends.length; end += 2) if(seen.has(end >> 1) === false) walk(end);

		return out;

	}

	// Un cours d'eau rendu à la sorte et à la largeur de ses tronçons, chaque point prenant celles du plus proche
	parted({ line, parts, nodes, island, sense, span }) {

		const out = [];

		for(const p of line) {

			const part = MapSceneLandscape.part(parts, p), run = out.at(-1);

			if(run?.kind === part.kind && run.wide === part.wide) run.line.push(p);
			else out.push({ kind: part.kind, wide: part.wide, nodes, island, sense, span, line: (run === undefined) ? [p] : [run.line.at(-1), p] });

		}

		return out.filter(({ line }) => line.length > 1);

	}

	// Le tronçon le plus proche de `p`
	static part(parts, p) {

		let part = parts[0], least = Infinity;

		for(const other of (parts.length > 1) ? parts : []) {
			if(MapSceneLandscape.farFrom(other.box, p) >= least) continue;
			const { L } = MapSceneLandscape.nearest([other.line], p);
			if(L < least) { least = L; part = other; }
		}

		return part;

	}

	// Vrai quand deux plans d'eau se touchent, comme les deux pièces que la coupe d'une tuile laisse d'un seul. Leur encombrement écarte
	// d'abord les autres : un pays d'étangs en a des centaines
	static touching(a, b) {
		const [boxA, boxB] = [a, b].map(points => MapSceneDecor.extent(points));
		const meets = (points, ring, box) => points.some(p => MapSceneLandscape.farFrom(box, p) < .3 && MapSceneLandscape.nearest([[...ring, ring[0]]], p).L < .3);
		return MapSceneDecor.apart(boxA, boxB) === false && (meets(a, b, boxB) || meets(b, a, boxA));
	}

	// La distance de `p` à la boite d'une ligne (`MapSceneDecor.extent()`), jamais plus grande que celle à la ligne : elle écarte les lignes
	// lointaines avant de parcourir leurs segments
	static farFrom({ x0, x1, n0, n1 }, p) {
		return Math.hypot(Math.max(0, x0 - p.x, p.x - x1), Math.max(0, n0 - p.n, p.n - n1));
	}

	// Les lignes de `list` dont la boite passe à moins de `reach` mètres de la boite `box`
	static beside(list, box, reach) {
		const wide = { x0: box.x0 - reach, x1: box.x1 + reach, n0: box.n0 - reach, n1: box.n1 + reach };
		return list.filter(other => MapSceneDecor.apart(wide, other.box) === false);
	}

	// Le point de ces tracés le plus proche de `p`, sa distance, et le tracé `on` qui le porte, sur le segment qui finit à son point `to` ;
	// null sans tracé. Chaque point d'un chemin y passe contre tous ses tronçons : la boucle n'alloue rien
	static nearest(lines, p) {
		let x = 0, n = 0, least = Infinity, on = null, to = 0;
		for(const t of lines) for(let i = 1; i < t.length; i++) {
			const a = t[i - 1], dx = t[i].x - a.x, dn = t[i].n - a.n, k = Math.max(0, Math.min(1, ((p.x - a.x) * dx + (p.n - a.n) * dn) / Math.max(1e-6, dx * dx + dn * dn)));
			const qx = a.x + dx * k, qn = a.n + dn * k, square = (p.x - qx) * (p.x - qx) + (p.n - qn) * (p.n - qn);
			if(square < least) { least = square; x = qx; n = qn; on = t; to = i; }
		}
		return (least === Infinity) ? null : { q: { x, n }, L: Math.sqrt(least), on, to };
	}

	// Le côté de `p` par rapport à la ligne dont `nearest()` a rendu le point le plus proche : 1 à sa gauche, -1 à sa droite, 0 dessus
	static side({ on, to }, p) {
		const a = on[to - 1], b = on[to];
		return Math.sign((b.x - a.x) * (p.n - a.n) - (b.n - a.n) * (p.x - a.x));
	}

	// Les cours d'eau de l'IGN, menés au bout de chaque cours d'eau tracé qui s'arrête à moins de JOIN mètres d'eux : l'IGN vient à
	// l'utilisateur, dont le tracé ne bouge pas (`junction()`). Un raccord qui courrait le long d'un autre tracé va jusqu'à lui et s'arrête là :
	// les deux ne font plus qu'un cours d'eau. Sans cours d'eau de l'IGN à portée, le tracé garde son bout
	joined(rivers) {

		const { nearest, MEET, DOUBLE } = MapSceneLandscape, G = ScenePlanGeometry, far = (a, b) => G.length(G.sub(a, b));
		let out = rivers.map(river => ({ ...river }));
		const ties = [], ends = trace => [[trace.at(-1), trace.at(-2)], [trace[0], trace[1]]];
		// Deux tracés bout à bout sont le même cours d'eau
		const whole = lines => this.chained(lines.map(line => ({ line })));
		// Les points d'un raccord à moins de `band` mètres d'un tracé de `lines`, sauf autour du bout d'où il part
		const beside = (lines, [end, ...path], band = DOUBLE) => path.filter(p => { const met = nearest(lines, p); return met !== null && met.L < band && far(met.q, end) > MEET; });
		// Un tracé dont les deux bouts en touchent un autre, posé sur lui ou à côté, a déjà son eau. Mis bout à bout, les deux reviendraient au
		// départ, et rien ne viendrait à l'autre bout. De deux tracés qui se tiennent l'un l'autre, comme les deux bras d'une ile, le plus court
		// garde ses raccords, dans quelque ordre qu'ils aient été dessinés
		const traces = this.streams(), held = (a, b) => [a[0], a.at(-1)].every(p => nearest([b], p).L < MEET);
		const long = traces.map(trace => MapSceneDecor.lengthOf(trace)), first = (k, i) => long[k] < long[i] || (long[k] === long[i] && k < i);
		const laid = traces.filter((a, i) => traces.some((b, k) => k !== i && held(a, b) && (first(k, i) || held(b, a) === false)));
		let streams = whole(traces.filter(trace => laid.includes(trace) === false)).map(({ line }) => line);
		// Les autres eaux tracées, et le bras retiré d'une ile avec elles : le raccord d'un voisin s'arrête sur lui au lieu de traverser l'ile. Un
		// tracé ne voit pas celui qui le double, qui touche déjà ses deux bouts
		const neighbours = trace => [...streams.filter(t => t !== trace), ...laid.filter(arm => held(arm, trace) === false)];

		for(const trace of streams) for(const [end, before] of ends(trace)) {

			const others = neighbours(trace), found = this.junction(trace, end, before, [...others, ...ties.map(({ line }) => line)], out);
			const along = (found === null) ? [] : beside(others, found.path);

			if(2 * along.length <= DOUBLE) {
				continue;
			}

			const heading = G.norm(G.sub(end, before)), { q, on } = nearest(others, along[0]);
			// Il va au bout de cet autre tracé plutôt qu'à son flanc, si ce bout est à moins de DOUBLE mètres
			const [tip] = ends(on).filter(([p]) => far(p, q) < DOUBLE).sort(([a], [b]) => far(a, q) - far(b, q)), goal = tip?.[0] ?? q;
			const path = this.curve(end, heading, goal, (tip === undefined) ? null : G.norm(G.sub(tip[1], goal)), found.river);

			if(path !== null) {
				// L'eau y coule dans le sens du lit qu'il aurait rejoint, et part du tracé quand elle s'y serait jetée, quelle que soit la pente du raccord
				const sense = (found.side === undefined) ? 1 : this.current(found.river) * ((found.line === found.river.line) ? 1 : -1);
				ties.push({ ...found.river, line: path, sense, span: [path[0], path[0]] });
			}

		}

		if(ties.length > 0) {
			// Le lit s'efface alors devant eux comme devant un seul, le raccord compris
			streams = whole([...streams, ...ties.map(({ line }) => line)]).map(({ line }) => line);
			out = out.flatMap(river => this.undoubled(river.line, [...streams, ...laid], true, true).map(line => ({ ...river, line })));
		}

		// Vrai quand un raccord mène du tracé `from` au tracé `to` : les deux sont la même eau
		const tied = (from, to) => ties.some(({ line }) => nearest([from], line[0]).L < MEET && nearest([to], line.at(-1)).L < MEET);

		for(const trace of streams) {

			const others = neighbours(trace), arms = [], bound = others.filter(t => tied(t, trace) || tied(trace, t));

			for(const [end, before] of ends(trace)) {

				const found = this.junction(trace, end, before, others, out, bound);

				// Un raccord ne revient pas le long du tracé d'où il part
				if(found === null || 2 * beside([trace], found.path, DOUBLE / 2).length > DOUBLE) {
					this.bowed(trace, end, others, out);
					continue;
				}

				const { river, i, line, side, path } = found;

				// Un raccord qui entre au milieu d'un lit y mène le tracé, comme un affluent
				if(side === undefined) {
					arms.push({ river, i, link: { ...river, line: path, sense: 1, span: [path[0], path.at(-1)] } });
					out.push(arms.at(-1).link);
				} else {
					if(line !== river.line) { river.sense *= -1; river.span = [...river.span].reverse(); }
					river.line = [...path, ...line.slice(i + 1)];
				}

			}

			// Un tracé qui rejoint le même lit par ses deux bouts en est un bras : l'eau y entre par l'amont, quelle que soit la pente des raccords
			if(arms.length === 2 && arms[0].river === arms[1].river) {
				arms.sort((a, b) => (a.i - b.i) * this.current(a.river)).forEach(({ link }, k) => Object.assign(link, { sense: (k === 0) ? -1 : 1, span: [link.span[0], link.span[0]] }));
			}

		}

		return [...out, ...ties];

	}

	// Le raccord du bout `end` d'un tracé, dont `before` est le point d'avant, au lit de `rivers` le plus proche, à moins de JOIN mètres : sa
	// ligne `path`, et le point `i` de `line`, le lit lu dans son sens, où il entre. Un lit qui touche le tracé avant ce bout y vient à la
	// place, et ce qu'il laisse entre les deux se retire, sauf s'il porte un nœud de l'IGN ou alimente une autre eau. Un lit qui nait à moins
	// de DOUBLE mètres du raccord part du bout du tracé. Tout autre reste entier et reçoit le tracé comme un affluent, `side` indéfini.
	// Null sans lit à portée, ou quand ce bout touche déjà une eau
	junction(trace, end, before, others, rivers, bound = []) {

		const { nearest, JOIN, STUB, ALONE, MEET, DOUBLE } = MapSceneLandscape, G = ScenePlanGeometry, far = (a, b) => G.length(G.sub(a, b));

		if((nearest(others, end)?.L ?? 1e9) < MEET) {
			return null;
		}

		let best = null;
		for(const river of rivers) river.line.forEach((p, i) => { const L = far(p, end); if(L <= JOIN && (best === null || L < best.L)) best = { river, i, L }; });

		if(best === null || best.L < MEET) {
			return null;
		}

		const { river, L } = best, waters = [...others.filter(t => bound.includes(t) === false), ...rivers.filter(other => other !== river).map(({ line }) => line)], fed = p => (nearest(waters, p)?.L ?? 1e9) < MEET;
		// Le lit lu depuis chacun de ses bouts, `tip`. Venir au tracé retirerait le tronçon `stub`, de ce bout au raccord
		const side = [{ line: river.line, i: best.i }, { line: [...river.line].reverse(), i: river.line.length - 1 - best.i }].find(side => {

			const [tip] = side.line, stub = side.line.slice(0, side.i + 1), long = MapSceneDecor.lengthOf(stub);
			side.own = nearest([trace, ...bound], tip).L < MEET;

			// Un tronçon qui mène à une autre eau ou à une extrémité du tracé reste, comme celui qui porte un nœud de l'IGN
			if(fed(tip) || [trace[0], trace.at(-1)].some(p => far(p, tip) < MEET) || river.nodes?.some(p => far(p, tip) > MEET && nearest([stub], p)?.L < MEET)) {
				return false;
			}

			// Un lit qui part du tracé vient à son bout, s'il ne s'efface pas en y venant. Celui qui nait dans le pré ne perd que quelques mètres
			return (side.own === false) ? long <= DOUBLE : long <= STUB && (fed(side.line.at(-1)) || MapSceneDecor.lengthOf(side.line) - long >= ALONE);

		});

		const heading = G.norm(G.sub(end, before)), line = side?.line ?? river.line;
		// Le raccord rejoint le tronçon un peu plus loin que son point le plus proche, dans son sens, pour y entrer sans coude
		let i = side?.i ?? best.i;
		if(side !== undefined) for(let run = 0; i < line.length - 2 && run < Math.max(L, DOUBLE / 2); i++) run += far(line[i + 1], line[i]);
		const goal = line[i];

		// Un raccord part devant le tracé : il ne revient sur lui que pour un lit qui en part déjà
		if(side?.own !== true && G.dot(heading, G.norm(G.sub(goal, end))) < -.3) {
			return null;
		}

		const path = this.curve(end, heading, goal, (side === undefined) ? null : G.norm(G.sub(line[Math.min(line.length - 1, i + 1)], goal)), river);

		return (path === null) ? null : { river, i, line, side, path };

	}

	// Mène au bout `end` d'un tracé le lit de `rivers` qu'il vient de passer, quand il finit à moins de PAST mètres derrière : le tracé s'y
	// jette au lieu de finir dans le pré. Le lit s'écarte sur trois fois cette distance, sans coude. Il garde sa place s'il nait ou se perd
	// là, si une autre eau y passe, et si l'écart le menait sur la structure
	bowed(trace, end, others, rivers) {

		const { nearest, side, PAST, MEET } = MapSceneLandscape, G = ScenePlanGeometry, far = (a, b) => G.length(G.sub(a, b));
		const [met] = rivers.map(river => ({ river, ...nearest([river.line], end) })).sort((a, b) => a.L - b.L);

		if(met === undefined || met.L >= PAST || met.L < Math.max(MEET, met.river.wide / 2)) {
			return;
		}

		const { river, q, L } = met, move = G.sub(end, q), reach = 3 * L;
		const passed = trace.some(p => side(nearest([river.line], p), p) * side(met, end) < 0);
		const waters = [...others, ...rivers.filter(other => other !== river).map(({ line }) => line)];
		const tips = [trace[0], trace.at(-1), river.line[0], river.line.at(-1)].filter(p => p !== end);

		if(passed === false || (nearest(waters, q)?.L ?? 1e9) < reach || tips.some(p => far(p, q) < reach)) {
			return;
		}

		// La part de l'écart que prend un point du lit : entière en face du bout, nulle à `reach` mètres de là
		const part = p => (1 + Math.cos(Math.PI * Math.min(1, far(p, q) / reach))) / 2;
		const line = MapSceneDecor.cut(river.line, 2).map(p => G.add(p, G.mul(move, part(p))));

		if(this.skirted(line, [river])[0] === line) {
			river.line = line;
		}

	}

	// La courbe qui part du bout `end` d'un tracé dans son sens, `heading`, et arrive en `goal` dans le sens `next`, ou droit sans lui. Elle
	// contourne la structure comme le reste de l'eau, et n'y entre que pour trouver un tracé qui s'arrête à moins de DOUBLE mètres de son
	// bord ; null si elle ne passe pas
	curve(end, heading, goal, next, river) {

		const { DOUBLE } = MapSceneLandscape, G = ScenePlanGeometry, L = G.length(G.sub(goal, end)), reach = L * .4;
		const c1 = G.add(end, G.mul(heading, reach)), c2 = (next === null) ? goal : G.sub(goal, G.mul(next, reach));
		const cuts = Math.max(4, Math.ceil(L / 2));
		const line = Array.from({ length: cuts }, (_, k) => { const t = k / cuts, u = 1 - t; return (k === 0) ? end : G.add(G.add(G.mul(end, u * u * u), G.mul(c1, 3 * u * u * t)), G.add(G.mul(c2, 3 * u * t * t), G.mul(goal, t * t * t))); });

		const [path, ...pieces] = this.skirted([...line, goal], [river]);

		return (pieces.length > 0 || path === undefined || path[0] !== end || 2 * path.filter(p => this.zone(p.x, p.n) === 0).length > DOUBLE) ? null : path;

	}

	// Un tronçon de l'IGN sans ce qui double un tracé de l'utilisateur (DOUBLE), cours d'eau ou chemin. Un morceau qui s'en écarte est
	// mené jusqu'à lui, et le rejoint au lieu de s'arrêter dans le pré. L'eau, `water`, passe d'un côté à l'autre de celui qui la croise, et le
	// bras qui quitte un tracé et y revient sans s'en écarter de JOIN mètres se retire : il ferait une boucle avec lui. Une ligne déjà passée
	// ici, `cut`, ne perd plus qu'un tel bras, quand des tracés se sont reliés depuis
	undoubled(line, traces = this.streams(), water = true, cut = false) {

		const { DOUBLE: D, JOIN, MEET, CULVERT } = MapSceneLandscape, G = ScenePlanGeometry;

		const nearest = p => MapSceneLandscape.nearest(traces, p);

		if(traces.length === 0 || (cut && [line[0], line.at(-1)].every(p => nearest(p).L >= .01))) {
			return [line];
		}

		// Un point à plus de JOIN mètres de tous les tracés n'en double aucun
		const box = MapSceneDecor.extent(traces.flat()), apart = { L: Infinity };
		const pts = MapSceneDecor.cut(line, 2), near = pts.map(p => (MapSceneLandscape.farFrom(box, p) < JOIN) ? nearest(p) : apart), close = near.map(({ L }) => L < D), keep = pts.map(() => true);

		// Vrai quand le tronçon, du point `from` au point `to`, double les tracés `lines`. L'eau qui passe d'un côté à l'autre du sien le croise,
		// si le tracé n'est pas posé sur elle. S'ils ne se touchent pas, il suffit que le tracé la longe à moins de D : elle tourne autour de son
		// bout. Croiser à la pente CULVERT.sine, c'est rester 2 * D / CULVERT.sine mètres à moins de D du tracé : cette longueur-là ne compte pas
		const doubles = (lines, from, to) => {

			const run = [];
			let L = 0, least = Infinity;

			for(let k = from; k < to; k++) {
				const met = lines.includes(near[k].on) ? near[k] : MapSceneLandscape.nearest(lines, pts[k]);
				if(met.L >= D) continue;
				if(run.length > 0) L += G.length(G.sub(pts[k], pts[k - 1]));
				least = Math.min(least, met.L);
				run.push(MapSceneLandscape.side(met, pts[k]));
			}

			const passes = water && run[0] * run.at(-1) < 0 && this.follows(lines[0], pts, (least < MEET) ? D / 2 : D) === false;

			return L > 2 * D * (passes ? 1 + 1 / CULVERT.sine : 1);

		};

		// Le lit coupé va au tracé qui le remplace, pas à celui qu'il croise à côté
		const taken = [], to = p => MapSceneLandscape.nearest((taken.length > 0) ? taken : traces, p).q;
		let last = null;

		for(let i = 0; i < pts.length;) {

			if(close[i] === false) { i++; continue; }

			let j = i, at = i;
			while(j < pts.length && close[j]) { if(near[j].L < near[at].L) at = j; j++; }

			// L'eau peut croiser un tracé et en longer un autre : chacun se juge à part. Un chemin se juge devant tous à la fois, et une ligne déjà
			// passée finit sur celui qu'elle doublait
			const groups = water ? [...new Set(near.slice(i, j).map(({ on }) => on))].map(trace => [trace]) : [traces], along = cut ? [] : groups.filter(lines => doubles(lines, i, j)).flat();
			const doubled = along.length > 0 || (cut && [0, pts.length - 1].some(tip => tip >= i && tip < j && near[tip].L < .01));

			if(along.length > 0) keep.fill(false, i, j);
			taken.push(...along);
			// Le bras se retire d'un contact à l'autre
			if(water && last !== null && (doubled || last.doubled) && near.slice(last.j, i).every(({ L }) => L < JOIN)
				&& traces.some(trace => [last.j - 1, i].every(k => MapSceneLandscape.nearest([trace], pts[k]).L < D))) keep.fill(false, last.at + 1, at);

			last = { at, j, doubled };
			i = j;

		}

		const out = [];
		let run = null;
		pts.forEach((p, i) => {
			if(keep[i]) {
				if(run === null) run = (i > 0) ? [to(p)] : [];
				run.push(p);
			} else if(run !== null) {
				run.push(to(run.at(-1)));
				out.push(run);
				run = null;
			}
		});
		if(run !== null) out.push(run);

		return out.filter(r => r.length > 1);

	}

	// Vrai quand le cours d'eau `trace` suit le lit `bed`, à la main près : il ne s'en écarte nulle part de DOUBLE mètres, ou il reste à moins de
	// `band` mètres, à la même distance à DOUBLE / 2 près, sur une longueur où celui qui le croise s'en serait éloigné davantage (CULVERT.sine)
	follows(trace, bed, band) {

		const { nearest, side, DOUBLE, CULVERT } = MapSceneLandscape, G = ScenePlanGeometry, tips = [bed[0], bed.at(-1)];
		const half = DOUBLE / 2, reach = Math.ceil(half / CULVERT.sine / 2);

		// L'écart de chaque point du tracé, tous les deux mètres, au lit qui lui fait face : positif d'un côté, négatif de l'autre
		const gaps = MapSceneDecor.cut(trace, 2).flatMap(p => { const met = nearest([bed], p); return tips.some(tip => G.length(G.sub(tip, met.q)) < .01) ? [] : [met.L * side(met, p)]; });

		return gaps.every(gap => Math.abs(gap) < DOUBLE) || gaps.some((from, i) => i + reach < gaps.length && gaps.slice(i, i + reach + 1).every(gap => Math.abs(gap) < band && Math.abs(gap - from) < half));

	}

	// Les tronçons de l'IGN sans les restes isolés : ceux qui, avec tous les tronçons qu'ils touchent de proche en proche, font moins de
	// ALONE mètres. Un tronçon qui va au bord du paysage continue au-delà, et reste, comme celui qui touche un plan d'eau ou qui relie
	// deux tracés de l'utilisateur. Au bout d'un seul, c'est un reste
	*connected(pieces, traces, lakes = []) {

		const { ALONE, MEET, nearest } = MapSceneLandscape, G = ScenePlanGeometry;

		const all = pieces.map(piece => {
			const { x0, x1, n0, n1 } = MapSceneDecor.extent(piece.line), half = piece.wide / 2, reach = half + MEET;
			return { piece, line: piece.line, half, long: MapSceneDecor.lengthOf(piece.line), box: { x0: x0 - reach, x1: x1 + reach, n0: n0 - reach, n1: n1 + reach } };
		});

		const meet = (a, line, half) => a.line.some(p => nearest([line], p).L < half + MEET) || line.some(p => nearest([a.line], p).L < a.half + MEET);
		const shores = lakes.map(lake => ({ lake, shore: [...lake, lake[0]], box: MapSceneDecor.extent(lake) }));
		const held = a => a.line.some(p => this.fringe(p.x, p.n) === 0) || shores.some(({ lake, shore, box }) => MapSceneDecor.apart(a.box, box) === false && a.line.some(p => G.inside(p, lake) || nearest([shore], p).L < MEET));

		const alone = first => {

			const group = [first];
			let sum = first.long;

			for(const a of group) {

				if(sum >= ALONE || held(a)) {
					return false;
				}

				for(const b of all) {
					if(group.includes(b) === false && MapSceneDecor.apart(a.box, b.box) === false && meet(a, b.line, b.half)) {
						group.push(b);
						sum += b.long;
					}
				}

			}

			return sum < ALONE && traces.filter(trace => group.some(a => meet(a, trace, 0))).length < 2;

		};

		const kept = [];
		yield* MapScene.slices(all.length, 8, i => { if(all[i].long >= ALONE || alone(all[i]) === false) kept.push(all[i].piece); });
		return kept;

	}

	// Ce paysage, où la distance à la structure devient celle à ce qu'elle porte : ses planches, plus la place d'une berge, ses abris, et le
	// décor qui arrête l'eau. Un bout de parcelle sans planche laisse ainsi la rivière dans son lit. Une parcelle qui n'en a aucune compte
	// entière : rien n'y dit où elle est cultivée. Sans cours d'eau de `rivers` sur la structure, il ne change pas
	*farmed(rivers) {

		const g = this.g, bank = MapSceneDecor.STREAM[0][0];

		if(g.beds.length === 0 || rivers.every(({ line, wide }) => MapSceneDecor.cut(line, 2).every(p => this.gap(p) >= wide / 2))) {
			return this;
		}

		yield;
		const dZone = yield* this.field((poly, line, disc) => {
			for(const bed of g.beds) { const ring = g.corners(bed); poly(ring); line([...ring, ring[0]], 2 * bank); }
			for(const { plot, points } of g.plots.values()) if(plot.mode === 'greenhouse') poly(points);
			for(const [id, zone] of g.zones) if(g.beds.every(bed => bed.zone !== id)) poly(zone);
			for(const e of this.elements) if(this.dams(e) && [e.p, ...(e.trace ?? e.ring ?? [])].some(p => this.zone(p.x, p.n) === 0)) this.stamp(e, poly, line, disc);
		});

		return Object.create(this, { dZone: { value: dZone } });

	}

	// Un cours d'eau de l'IGN dont l'eau passerait sur la structure la contourne, du côté qui laisse les planches sur leur vraie rive
	// (`around()`) : ni l'eau ni la planche ne se coupent, et la planche ne bouge pas. Celui qui la longe ou passe entre deux parcelles reste
	// dans son lit, et celui qui y mène à un tracé de l'utilisateur va jusqu'à lui. Il s'interrompt s'il y prend sa source, s'y perd, ou si
	// le détour passait DETOUR.
	// L'eau entre dans la structure à la largeur de son tronçon (`parts`) : un ruisseau ne quitte pas son lit parce qu'il s'élargit en
	// aval. Un détour, lui, garde d'un bout à l'autre la distance que demande le tronçon le plus large : si elle changeait en route, il
	// manquerait son arrivée, ou poserait le coin du large sur la structure
	skirted(line, parts) {

		const { MEET, nearest } = MapSceneLandscape, streams = this.streams();
		// La distance que le détour garde : la bande unie de la structure, et la moitié de l'eau et de sa berge
		const even = parts.every(part => part.wide === parts[0].wide), wide = p => (even ? parts[0] : MapSceneLandscape.part(parts, p)).wide;
		const clear = this.border + (Math.max(...parts.map(part => part.wide)) + MapSceneDecor.STREAM[0][0]) / 2;
		const read = p => { const gap = this.gap(p), near = gap < clear; return { gap, near, over: near && gap < wide(p) / 2 }; };

		let pts = MapSceneDecor.cut(line, 2), gaps = pts.map(read);

		if(gaps.some(({ over }) => over) === false) {
			return [line];
		}

		// Une boucle se lit depuis son point le plus loin de la structure, pour ne pas s'ouvrir dessus
		if(ScenePlanGeometry.length(ScenePlanGeometry.sub(pts[0], pts.at(-1))) < MEET) {
			const k = gaps.reduce((best, { gap }, i) => (gap > gaps[best].gap) ? i : best, 0);
			pts = [...pts.slice(k), ...pts.slice(1, k + 1)];
			gaps = pts.map(read);
		}

		// Un bout au tracé de l'utilisateur
		const last = pts.length - 1, traced = i => (nearest(streams, pts[i])?.L ?? 1e9) < MEET;
		const out = [], held = new Set(), turned = new Set();
		let part = [];

		const hold = run => run.forEach(p => { held.add(p); part.push(p); });

		for(let i = 0; i <= last;) {

			if(gaps[i].near === false) { part.push(pts[i++]); continue; }

			let j = i;
			while(j <= last && gaps[j].near) j++;

			const run = pts.slice(i, j), tips = [0, last].filter(tip => tip >= i && tip < j);

			if(gaps.slice(i, j).some(({ over }) => over) === false) {
				hold(run);
			} else {

				// Un détour mène d'un point libre à un autre, ou au bout d'un tracé posé hors de la structure
				let round = tips.every(tip => traced(tip) && gaps[tip].over === false) ? this.around(pts.slice(Math.max(0, i - 1), j + 1), clear) : null;

				if(round !== null) {
					// Le détour part plus tôt, ou revient plus tard, du lit qu'il recroiserait
					const start = MapSceneLandscape.parting(part.slice(0, -4), round, 2 * clear);
					if(start !== null) { part.length = start.k + 1; round = [...MapSceneDecor.cut([part.at(-1), round[start.r]], 2).slice(1), ...round.slice(start.r + 1)]; }
					const end = MapSceneLandscape.parting(pts.slice(j + 4).reverse(), [...round].reverse(), 2 * clear);
					if(end !== null) { j = last - end.k; round.length -= end.r; round.push(...MapSceneDecor.cut([round.at(-1), pts[j]], 2).slice(1, -1)); }

					if(i === 0) hold([pts[0]]);
					round.forEach(p => { turned.add(p); part.push(p); });
					if(j > last) hold([pts[last]]);
				} else if(tips.some(traced)) {
					hold(run);
				} else {
					out.push(part);
					part = [];
				}

			}

			i = j;

		}

		out.push(part);

		return out.filter(run => run.length > 1).map(run => this.softened(run, clear, held, turned));

	}

	// Ce que le décor cache de l'eau de ces lits, en points tous les deux mètres : `water()` ne la dessine pas contre ce qui l'arrête
	lost(runs) {
		return runs.reduce((sum, run) => sum + MapSceneDecor.cut(run, 2).filter(p => this.decor(p.x, p.n) <= 1 && this.flows(p) === false).length, 0);
	}

	// Où un détour `round` quitte vraiment le lit `bed`, lu vers lui, quand il le recroise après en être parti : leurs points `k` et `r`, les
	// derniers à moins de `reach` mètres l'un de l'autre. Null s'il n'y revient pas
	static parting(bed, round, reach) {

		// Seuls les points du lit que le détour approche comptent : il peut en avoir plus de mille
		const { x0, x1, n0, n1 } = MapSceneDecor.extent(round), close = [];
		bed.forEach(({ x, n }, k) => { if(x > x0 - reach && x < x1 + reach && n > n0 - reach && n < n1 + reach) close.push({ x, n, k }); });

		const near = round.map(p => close.reduce((best, { x, n, k }) => { const L = Math.hypot(p.x - x, p.n - n); return (L < best.L) ? { k, L } : best; }, { k: -1, L: Infinity }));

		if(near.every(({ L }) => L >= MapSceneLandscape.MEET)) {
			return null;
		}

		const r = near.findLastIndex(({ L }) => L < reach);

		return { k: near[r].k, r };

	}

	// Le bord de la structure suivi à `clear` mètres, d'un bout à l'autre de `crossed`, par la gauche ou par la droite : du côté où le moins de
	// planches changent de rive, puis le moins de terre, puis au plus près du lit. Null si aucun des deux n'aboutit
	around(crossed, clear) {

		const from = crossed[0], to = crossed.at(-1), far = (a, b) => Math.hypot(a.x - b.x, a.n - b.n);
		const limit = MapSceneLandscape.DETOUR + 3 * crossed.reduce((L, p, i) => L + (i ? far(p, crossed[i - 1]) : 0), 0);
		// Le bord suivi passe au plus près de l'arrivée, plus loin d'elle si elle est elle-même contre la structure
		const reach = 4 + Math.max(0, clear - this.gap(to));
		const rounds = [];

		for(const side of [-1, 1]) {

			const run = [];
			let p = from, drift = 0, arrived = false;

			for(let L = 0; L < limit; L += 2) {
				const { x, n } = this.away(p);
				p = this.pushed({ x: p.x - n * side * 2, n: p.n + x * side * 2 }, clear);
				run.push(p);
				drift += 1 + MapSceneLandscape.nearest([crossed], p).L / 8;
				if(L > 2 && far(p, to) < reach) { arrived = true; break; }
			}

			if(arrived && this.inside(p.x, p.n)) {
				const ring = [...crossed, ...[...run].reverse()];
				rounds.push({ run, drift, ring, beds: this.swept(ring) });
			}

		}

		if(rounds.length === 2 && Math.abs(rounds[0].beds - rounds[1].beds) < 1) {
			for(const round of rounds) round.soil = this.soil(round.ring);
			rounds.sort((a, b) => a.soil - b.soil || a.drift - b.drift);
		} else {
			rounds.sort((a, b) => a.beds - b.beds);
		}

		return rounds[0]?.run ?? null;

	}

	// Les planches que le tour `ring` met sur l'autre rive, en mètres carrés, lues en cinq points de leur longueur : le tour n'est pas convexe
	// et peut se recroiser
	swept(ring) {

		const G = ScenePlanGeometry, { x0, x1, n0, n1 } = MapSceneDecor.extent(ring);

		return this.g.beds.reduce((sum, { origin, u, w, length, width }) => {
			const middle = G.add(origin, G.mul(w, width / 2));
			const within = [.1, .3, .5, .7, .9].map(k => G.add(middle, G.mul(u, length * k))).filter(p => p.x > x0 && p.x < x1 && p.n > n0 && p.n < n1 && G.inside(p, ring));
			return sum + within.length / 5 * length * width;
		}, 0);

	}

	// La terre de la structure dans le tour `ring`, en cases de la grille
	soil(ring) {

		const { x0, x1, n0, n1 } = MapSceneDecor.extent(ring), half = this.step / 2;
		let cells = 0;

		for(let n = n0 + half; n < n1; n += this.step) for(let x = x0 + half; x < x1; x += this.step) {
			if(this.zone(x, n) === 0 && ScenePlanGeometry.inside({ x, n }, ring)) cells++;
		}

		return cells;

	}

	// La distance d'un point à la structure, lue entre les cases de la grille
	gap(p) { return this.smooth(this.dZone, p.x, p.n); }

	// La direction qui s'éloigne de la structure, lue dans la distance à ses zones
	away(p) {
		const d = (x, n) => this.smooth(this.dZone, x, n), h = this.step, x = d(p.x + h, p.n) - d(p.x - h, p.n), n = d(p.x, p.n + h) - d(p.x, p.n - h), L = Math.hypot(x, n);
		return (L < 1e-6) ? { x: 0, n: 0 } : { x: x / L, n: n / L };
	}

	// Un point mené à `clear` mètres de la structure, en deux corrections : la distance n'est droite que loin de ses angles
	pushed(p, clear) {
		for(let k = 0; k < 2; k++) { const { x, n } = this.away(p), gap = clear - this.smooth(this.dZone, p.x, p.n); p = { x: p.x + x * gap, n: p.n + n * gap }; }
		return p;
	}

	// Un tracé sans les coudes de ses détours `turned`, tenu à `clear` mètres de la structure. L'arrondi mord sur seize mètres de lit de
	// part et d'autre ; le reste du lit, les points `held` et les deux bouts ne bougent pas
	softened(run, clear, held, turned) {

		const loose = run.map((p, i) => i > 0 && i < run.length - 1 && held.has(p) === false && run.slice(Math.max(0, i - 8), i + 9).some(q => turned.has(q)));

		for(let k = 0; k < 6; k++) {
			run = run.map((p, i) => {
				if(loose[i] === false) return p;
				const q = { x: (run[i - 1].x + 2 * p.x + run[i + 1].x) / 4, n: (run[i - 1].n + 2 * p.n + run[i + 1].n) / 4 };
				return (this.gap(q) < clear) ? this.pushed(q, clear) : q;
			});
		}

		return run;

	}

	// La part de la largeur que garde un cours d'eau à chacun de ses deux bouts : entière là où il en rejoint un autre ou une étendue,
	// celle du tracé de l'utilisateur là où il le prolonge, presque nulle là où il nait et là où il se perd
	*taper() {

		const { nearest, MEET } = MapSceneLandscape;
		const own = this.elements.filter(e => e.trace !== null && MapSceneDecor.KITS[e.kit]?.water === true);

		for(const river of this.rivers) {
			yield;
			river.ends = [river.line[0], river.line.at(-1)].map(p => {
				const traced = own.find(e => [e.trace[0], e.trace.at(-1)].some(end => nearest([[end, end]], p).L < MEET));
				if(traced !== undefined) return (traced.wide ?? river.wide) / river.wide;
				const met = this.meets(p, this.rivers.filter(other => other !== river), own.map(e => e.trace));
				return (met || this.fringe(p.x, p.n) === 0) ? 1 : MapSceneLandscape.TIP;
			});
		}

	}

	// Un cours d'eau va jusqu'au milieu de celui où il se jette, que le tracé de l'IGN atteigne son eau ou s'arrête contre sa berge
	merged() {

		const { nearest, MEET } = MapSceneLandscape, streams = this.streams();

		for(const river of this.rivers) {

			const reached = p => this.rivers.filter(other => other !== river).map(({ bed, wide }) => ({ ...nearest([bed], p), reach: wide / 2 + MEET }))
				.concat(streams.map(trace => ({ ...nearest([trace], p), reach: MEET })))
				.filter(({ L, reach }) => L < reach && L > .05).sort((a, b) => a.L - b.L).slice(0, 1).map(({ q }) => q);

			river.bed = [...reached(river.bed[0]), ...river.bed, ...reached(river.bed.at(-1))];

		}

	}

	// Vrai quand le bout `p` d'un cours d'eau touche l'un de ceux de `rivers`, un tracé de `streams` ou un plan d'eau
	meets(p, rivers, streams) {
		const { nearest, MEET } = MapSceneLandscape, touches = (line, reach) => nearest([line], p).L < reach;
		return rivers.some(({ line, wide }) => touches(line, wide / 2 + MEET)) || streams.some(line => touches(line, MEET))
			|| this.lakes.some(lake => ScenePlanGeometry.inside(p, lake) || touches([...lake, lake[0]], MEET));
	}

	// Ce qui reste de sa largeur aux deux bouts du cours d'eau `e` que l'utilisateur trace sur `line` : tout là où une autre eau le
	// prolonge, presque rien là où il nait et là où il se perd. Les rivières de l'IGN se lisent telles que `masks()` les mènera à lui : un
	// bout en main a déjà la largeur qu'il aura une fois posé
	*ends(e, line) {

		const { MEET, TIP } = MapSceneLandscape, others = this.s.decor.elements.filter(other => other !== e);
		const read = Object.create(this, { elements: { value: [...this.placed(others), { kit: e.kit, p: e.p, wide: e.wide, trace: line }] } });
		const streams = read.streams(), beds = [];
		yield* MapScene.slices(this.beds.length, 1, i => beds.push(...read.undoubled(this.beds[i].line, [line]).map(line => ({ ...this.beds[i], line }))));
		const rivers = yield* read.connected(read.joined(beds), streams, this.lakes);
		yield;
		const ponds = others.filter(({ kit }) => kit === 'mare');

		return [line[0], line.at(-1)].map(p => (this.meets(p, rivers, streams.filter(trace => trace !== line)) || ponds.some(pond => Math.hypot(pond.p.x - p.x, pond.p.n - p.n) < Math.max(pond.width, pond.depth) / 2 + MEET)) ? 1 : TIP);

	}

	// Un cours d'eau qui longe un chemin de l'IGN s'en écarte jusqu'à ce que sa berge le laisse libre, sans quoi elle finirait sous lui et le
	// pont se poserait de biais. Il garde sa place à ses deux bouts, au croisement, et près de la structure et du décor, où d'autres
	// règles le mènent
	aside({ bed, wide }) {

		const { nearest, farFrom, beside, ASIDE } = MapSceneLandscape, D = MapSceneDecor, G = ScenePlanGeometry, bank = (wide + D.STREAM[0][0] * D.BANK[1]) / 2 + ASIDE;
		const trails = beside(this.trails.map(({ line, wide, kind }) => ({ line, box: D.extent(line), room: bank + wide / 2 + ((kind === 'route') ? D.ROAD[0][0] / 2 : 0) })), D.extent(bed), bank + 7);

		if(trails.length === 0) {
			return bed;
		}

		const line = D.cut(bed, 2), last = line.length - 1;

		let moves = line.map((p, i) => {

			const along = G.norm(G.sub(line[Math.min(last, i + 1)], line[Math.max(0, i - 1)]));

			return trails.reduce((sum, { line, box, room }) => {
				const { q, L } = (farFrom(box, p) < room) ? nearest([line], p) : { L: room };
				if(L >= room || L < 1e-6) return sum;
				const out = G.mul(G.sub(p, q), 1 / L), abreast = 1 - Math.abs(G.dot(along, out));
				const calm = Math.max(0, Math.min(1, Math.min(i, last - i) * 2 / room, Math.min(this.zone(p.x, p.n), this.decor(p.x, p.n)) / room - 1));
				return G.add(sum, G.mul(out, calm * abreast * (room * (1 - (1 - L / room) ** 3) - L)));
			}, { x: 0, n: 0 });

		});

		if(moves.every(({ x, n }) => x === 0 && n === 0)) {
			return bed;
		}

		// L'écart s'étale le long du lit : pris point par point, il y ferait des dents
		for(let turn = 0; turn < 6; turn++) moves = moves.map((move, i) => (i === 0 || i === last) ? move : G.lerp(move, G.lerp(moves[i - 1], moves[i + 1], .5), .5));

		return line.map((p, i) => G.add(p, moves[i]));

	}

	// L'IGN arrête un ruisseau sous la chaussée, ou devant elle : il y entre par une buse, que `drains` garde pour `culverts()`. Rien n'est dit
	// de l'autre côté, où rien ne se dessine. Un ruisseau qui a déjà passé le chemin garde son bout, comme un fossé
	*drained() {

		const { nearest, farFrom, rounded, DRAIN, CULVERT, TAPER, TIP, MEANDER, FADE } = MapSceneLandscape, D = MapSceneDecor, G = ScenePlanGeometry;
		const tracks = this.trails.filter(({ id }) => id < this.roads.length).map(trail => ({ ...trail, box: D.extent(trail.line) }));

		for(const river of this.rivers) {

			yield;
			river.drains = [];

			for(const at of (river.kind === 'fosse') ? [] : [0, 1].filter(at => river.ends[at] === TIP)) {

				const line = D.cut((at === 0) ? [...river.bed].reverse() : river.bed, 2), tip = line.at(-1);
				const [track] = tracks.filter(({ box, wide }) => farFrom(box, tip) < wide / 2 + DRAIN).map(track => ({ ...track, gap: nearest([track.line], tip).L - track.wide / 2 })).filter(({ gap }) => gap < DRAIN).sort((a, b) => a.gap - b.gap);

				if(track === undefined) {
					continue;
				}

				// Ce qu'il en a avant la chaussée
				const kept = line.slice(0, line.findLastIndex(p => nearest([track.line], p).L > track.wide / 2 + 2) + 1);

				if(2 * kept.length < TAPER) {
					continue;
				}

				const last = kept.at(-1), { q } = nearest([track.line], last), out = G.norm(G.sub(last, q)), faded = track.ends.some((end, k) => end === 0 && G.length(G.sub(track.line.at(-k), q)) < FADE);

				if(faded || this.fringe(q.x, q.n) < 1 || G.dot(G.sub(kept.at(-4), last), out) < 0) {
					continue;
				}

				// Il la rejoint d'équerre, et s'il la longeait, en tournant d'autant de mètres plus tôt qu'il en est loin
				const end = kept.length - Math.round(Math.max(0, track.gap) / 2), start = Math.max(0, end - 8), entry = [1, CULVERT.thick / 2 + .05].map(far => G.add(q, G.mul(out, track.wide / 2 + far)));
				const bed = [...kept.slice(0, start), ...rounded([...kept.slice(start, end), ...entry], false, () => false, MEANDER)];

				river.bed = (at === 0) ? bed.reverse() : bed;
				river.ends[at] = 1;
				river.drains.push({ point: q, axis: { x: -out.n, n: out.x }, flow: G.mul(out, -1), sine: 1, water: river.wide, track: track.wide, sides: [1] });

			}

		}

	}

	// Le sens que les rivières donnent à un cours d'eau de l'utilisateur, 1 dans celui de sa ligne : celle qui finit à l'un de ses bouts y
	// verse son eau, celle qui en part l'emporte, et celle qui passe la reçoit. Null sans rivière
	onto(line) {

		const { nearest, MEET } = MapSceneLandscape, votes = this.rivers.flatMap(river => [line[0], line.at(-1)].flatMap((p, k) => {
			if(nearest([river.line], p).L > MEET) return [];
			const way = this.current(river), low = (way > 0) ? river.line.at(-1) : river.line[0];
			const pours = nearest([[low, low]], p).L < MEET;
			return ((k === 0) === pours) ? [1] : [-1];
		}));

		return (votes.length > 0) ? ((votes.reduce((sum, vote) => sum + vote, 0) < 0) ? -1 : 1) : null;

	}

	// Le sens où coule un cours d'eau, 1 dans celui de sa ligne et -1 contre elle : celui de la pente quand ses bouts en ont une nette,
	// sinon celui de l'IGN
	current({ sense, span }) {
		const [first, last] = span.map(p => this.g.height(p.x, p.n));
		return (Math.abs(last - first) > MapSceneLandscape.FALL) ? Math.sign(first - last) : (sense < 0) ? -1 : 1;
	}

	// --- Les chemins : les tronçons de `roads` mis bout à bout, arrondis et raccordés. Le sol les dessine segment par segment, nets à
	// tout zoom (`ground()`), et rien ne s'y sème

	*led() {

		const { nearest, farFrom, rounded, MEET, LEAD, STOP, FADE, TAIL } = MapSceneLandscape, G = ScenePlanGeometry, D = MapSceneDecor;
		const own = this.elements.filter(e => e.trace !== null && D.WALKED.includes(e.kit)).map(e => ({ line: e.trace, kind: e.kit, wide: e.wide ?? D.KITS[e.kit].wide, box: D.extent(e.trace) }));
		// Un chemin qui finit au pied d'un bâtiment que l'IGN donne et que le paysage ne pose pas finirait net au milieu de l'herbe
		const built = this.objects.filter(o => MapSceneHamlet.KINDS.includes(o.kind) && MapSceneHamlet.stands(this, o.points)).map(o => o.points)
			.concat(this.elements.filter(e => e.building || e.model).map(e => [e.p])).map(points => ({ line: [...points, points[0]], box: D.extent(points) }));

		const drawn = [];

		yield;

		for(const [id, chain] of this.chained(this.roads).entries()) for(const { line, kind, wide, island } of this.parted(chain)) {
			yield;
			for(const run of this.stopped(rounded(line), wide)) drawn.push({ line: run, kind, wide, island, id, ends: [1, 1], box: D.extent(run) });
		}

		yield;

		// Le bout d'un chemin plus large que celui qu'il rejoint s'arrête avant son milieu, sans quoi il en dépasserait de l'autre côté
		const join = (trail, at, { q, other }) => {
			const line = (at === 0) ? [...trail.line].reverse() : [...trail.line], last = () => G.length(G.sub(line.at(-1), line.at(-2)));
			if(G.length(G.sub(q, line.at(-1))) > .2) line.push(q);
			let back = Math.max(0, (trail.wide - other.wide) / 2);
			while(line.length > 2 && last() <= back) { back -= last(); line.pop(); }
			line.push(G.lerp(line.at(-1), line.at(-2), Math.min(.9, back / Math.max(.01, last()))));
			line.splice(-2, 1);
			trail.line = (at === 0) ? line.reverse() : line;
		};
		// Un chemin peut finir sur lui-même, au bout d'une boucle : ce qu'il en reste une fois passés les premiers mètres
		const beyond = ({ line, wide }, at) => {
			const way = (at === 0) ? line : [...line].reverse();
			let k = 1, run = 0;
			while(k < way.length && run < 2 * LEAD) { run += G.length(G.sub(way[k], way[k - 1])); k++; }
			return (way.length - k > 1) ? [{ line: way.slice(k), wide, looped: true, box: D.extent(way) }] : [];
		};
		// Le plus proche à portée d'un raccord
		const closest = (others, p) => others.reduce((best, other) => {
			if(farFrom(other.box, p) > Math.min(LEAD, best?.L ?? LEAD)) return best;
			const { q, L } = nearest([other.line], p);
			return (best === null || L < best.L) ? { q, L, other } : best;
		}, null);

		// Le chemin de l'utilisateur ne bouge pas : une amorce part du bout qu'il laisse dans l'herbe, jusqu'au chemin d'à côté, ou s'efface
		const leads = (mine, k, at) => {

			const p = mine.line.at(at), others = own.filter((_, j) => j !== k), wide = mine.wide;

			if(others.some(other => nearest([other.line], p).L < MEET)) {
				return [];
			}

			const link = { kind: mine.kind, wide, island: this.region(p.x, p.n) };
			const best = [closest(drawn, p), closest(others, p)].filter((next, i) => next !== null && next.L < LEAD / (i + 1)).sort((a, b) => a.L - b.L)[0];

			if(best !== undefined) {
				if(best.L < .5) return [];
				const lead = { ...link, line: [p, best.q], ends: [1, 1] };
				join(lead, -1, best);
				return [lead];
			}

			const tail = this.tail(mine, at);

			return (tail === null) ? [] : [{ ...link, line: tail, ends: [1, 0] }];

		}, links = [];
		for(const [k, mine] of own.entries()) for(const at of [0, -1]) {
			links.push(...leads(mine, k, at));
			yield;
		}

		// La longueur sur laquelle s'efface un bout, plus courte contre la structure, où le chemin de l'IGN s'arrête à l'entrée
		const fade = ({ x, n }) => (this.outside(x, n) > STOP / 2) ? FADE : TAIL;

		// Un moignon qui part d'un chemin et ne mène à rien, plus court que ce qu'il faut pour s'effacer, ne se dessine pas. Celui qui y
		// menait cherche alors une autre suite
		let trails = drawn;

		for(let count = -1; count !== trails.length;) {

			count = trails.length;
			for(const trail of trails) trail.box = D.extent(trail.line);

			for(const trail of trails) for(const at of [0, 1]) {

				yield;

				const p = trail.line.at(-at), before = trail.line.at((at === 0) ? 1 : -2);
				const best = closest(trails.filter(other => other !== trail).concat(own, beyond(trail, at)), p);
				const ahead = (best === null || best.L < 1e-6) ? 1 : G.dot(G.norm(G.sub(best.q, p)), G.norm(G.sub(p, before)));

				trail.ends[at] = 1;

				if(best !== null && (best.L < MEET || (best.L < LEAD && ahead > -.3))) {
					if(best.other.id !== trail.id || best.other.looped) join(trail, at, best);
				} else if(this.fringe(p.x, p.n) > 0 && built.every(({ line, box }) => farFrom(box, p) > STOP || nearest([line], p).L > STOP)) {
					trail.ends[at] = 0;
				}

			}

			trails = trails.filter(({ line, ends }) => ends.every((end, at) => end === 1 || D.lengthOf(line) > fade(line.at(-at))));

		}

		if(this.break) trails = yield* this.break.cleared(trails);
		links.forEach((link, k) => trails.push({ ...link, id: this.roads.length + k }));

		// Le nom d'une ligne dans la carte du sol : sa sorte, ses bouts qui s'effacent, ceux d'entre eux qui le font sur TAIL mètres, et son rang.
		// Rangées par rang, les lignes d'un même chemin se suivent dans chaque case
		const kinds = ['sentier', 'chemin', 'route'];
		for(const trail of trails) trail.code = kinds.indexOf(trail.kind) + trail.ends.reduce((sum, end, at) => (end === 1) ? sum : sum + ((fade(trail.line.at(-at)) === TAIL) ? 20 : 4) * (at + 1), 0) + 64 * trail.id;

		return trails.sort((a, b) => a.id - b.id || a.kind.localeCompare(b.kind));

	}

	// La ligne qui prolonge le bout `at` d'un tracé de l'utilisateur tant que rien n'est devant, sur TAIL mètres au plus, ou null
	tail({ line, wide }, at) {

		const { nearest, TAIL, TAIL_MIN } = MapSceneLandscape, G = ScenePlanGeometry, p = line.at(at), out = G.norm(G.sub(p, line.at((at === 0) ? 1 : -2)));
		const rings = this.g.beds.map(bed => this.g.corners(bed)).concat(this.elements.filter(e => e.ring).map(e => e.ring), this.lakes).map(points => [...points, points[0]]);
		const lines = this.elements.filter(e => e.trace && e.trace !== line).map(e => e.trace).concat(this.rivers.map(({ bed }) => bed));
		// Sa pointe s'affine : elle va plus près d'un obstacle que son départ
		const free = far => {
			const q = G.add(p, G.mul(out, far)), clear = Math.max(.6, wide / 2 - far / 3);
			return rings.every(ring => G.inside(q, ring) === false) && (nearest([...rings, ...lines], q)?.L ?? 1e9) > clear
				&& this.elements.every(e => e.trace || e.ring || Math.hypot(e.p.x - q.x, e.p.n - q.n) > clear + ((e.building || e.model) ? 6 : 1.5));
		};
		let far = 0;

		while(far < TAIL && free(far + .5)) far += .5;

		return (far < TAIL_MIN) ? null : [p, G.add(p, G.mul(out, far))];

	}

	// Une ligne brisée, ou le tour `closed` d'un plan d'eau, dont chaque coude devient une courbe, d'autant plus longue qu'il est ouvert, qui
	// passe à `bend` mètres de lui au plus. Ses deux bouts ne bougent pas, ni les points que `held` retient
	static rounded(line, closed = false, held = () => false, bend = MapSceneLandscape.BEND) {

		const D = MapSceneDecor, G = ScenePlanGeometry;
		const from = closed ? D.simplify([...line, line[0]], .05).slice(0, -1) : D.simplify(line, .05), last = from.length - 1;

		return from.flatMap((p, i) => {

			if((closed === false && (i === 0 || i === last)) || held(p)) {
				return [p];
			}

			const a = from[(i === 0) ? last : i - 1], b = from[(i === last) ? 0 : i + 1], [before, after] = [a, b].map(q => G.length(G.sub(q, p)));
			const turn = Math.acos(Math.max(-1, Math.min(1, G.dot(G.sub(p, a), G.sub(b, p)) / (before * after))));

			if(turn < .05) {
				return [p];
			}

			// Une parabole qui quitte les deux côtés à `reach` mètres du coude passe à la moitié de reach × sin(angle / 2) de lui
			const reach = Math.min(before / 2, after / 2, 2 * bend / Math.sin(turn / 2)), enter = G.lerp(p, a, reach / before), leave = G.lerp(p, b, reach / after), cuts = 2 * Math.ceil(turn / .3);

			return Array.from({ length: cuts + 1 }, (_, k) => G.lerp(G.lerp(enter, p, k / cuts), G.lerp(p, leave, k / cuts), k / cuts));

		}).filter((p, i, run) => i === 0 || D.samePoint(p, run[i - 1]) === false);

	}

	// Un chemin de l'IGN sans ce qui passe dans la structure : il s'arrête où il y entre. Ce qui la longe en dedans de son bord reste, hors
	// des planches
	stopped(line, wide) {

		const { nearest, farFrom, BITE } = MapSceneLandscape, pts = MapSceneDecor.cut(line, 2);

		if(pts.every(p => this.zone(p.x, p.n) > 0)) {
			return [line];
		}

		const boxed = points => ({ line: [...points, points[0]], box: MapSceneDecor.extent(points) });
		const { zones, beds } = this.edges ??= { zones: [...this.g.zones.values()].map(boxed), beds: this.g.beds.map(bed => boxed(this.g.corners(bed))) };
		const out = [[]];

		for(const p of pts) {
			const kept = this.zone(p.x, p.n) > 0 || (zones.some(({ line, box }) => farFrom(box, p) < BITE && nearest([line], p).L < BITE)
				&& beds.every(({ line, box }) => farFrom(box, p) > wide / 2 + .5 || (ScenePlanGeometry.inside(p, line) === false && nearest([line], p).L > wide / 2 + .5)));
			if(kept) out.at(-1).push(p);
			else if(out.at(-1).length > 0) out.push([]);
		}

		return out.filter(run => run.length > 1 && MapSceneDecor.lengthOf(run) > 2 * BITE);

	}

	// Les segments de ces lignes rangés par case, chacun dans toutes celles qu'il approche. `cells` dit pour chaque case où commencent ses
	// segments dans `data` et combien elle en a. Un segment y tient en huit nombres : ses deux bouts en mètres du centre, la moitié de sa
	// largeur, la distance parcourue à son premier bout et sur toute la ligne, et le nom de la ligne
	*indexed(lines, { C, H } = this) {

		const { CELLS: M, MARGIN } = MapSceneLandscape, size = 2 * H / M, lists = new Map(), middle = { x: 0, n: 0 };
		let count = 0;

		for(const { line, wide, wides, code } of lines) {

			const total = MapSceneDecor.lengthOf(line);
			let along = 0;

			yield* MapScene.slices(line.length - 1, 256, i => {

				const a = line[i], b = line[i + 1], half = (wides ? Math.max(wides[i], wides[i + 1]) : wide) / 2, reach = half + MARGIN;
				const [ax, az, bx, bz] = [a.x - C.x, C.n - a.n, b.x - C.x, C.n - b.n], row = [ax, az, bx, bz, half, along, total, code];
				const [i0, i1, j0, j1] = [Math.min(ax, bx) - reach, Math.max(ax, bx) + reach, Math.min(az, bz) - reach, Math.max(az, bz) + reach].map(v => Math.max(0, Math.min(M - 1, Math.floor((v + H) / size))));

				for(let j = j0; j <= j1; j++) for(let k = i0; k <= i1; k++) {
					middle.x = C.x - H + (k + .5) * size;
					middle.n = C.n + H - (j + .5) * size;
					if(ScenePlanGeometry.distanceToSegment(middle, a, b) >= reach + size * .7072) continue;
					const c = j * M + k;
					if(lists.has(c)) lists.get(c).push(row);
					else lists.set(c, [row]);
					count++;
				}

				along += Math.hypot(bx - ax, bz - az);

			});

			yield;

		}

		yield;

		const cells = new Float32Array(M * M * 2), data = new Float32Array(count * 8);

		let from = 0;

		yield* MapScene.slices(M * M, 16384, c => {
			const list = lists.get(c);
			cells[c * 2] = from;
			cells[c * 2 + 1] = list?.length ?? 0;
			for(let k = 0; k < cells[c * 2 + 1]; k++) data.set(list[k], 8 * from++);
		});

		return { cells, data, count };

	}

	// La distance d'un point au bord de la plus proche de ces lignes, négative sur elle, et juste à moins de MARGIN mètres. Plus loin, la
	// grille `grid` la dit à une case près
	nearby({ cells, data }, grid, x, n) {

		const { CELLS: M, MARGIN } = MapSceneLandscape, { H, C } = this, px = x - C.x, pz = C.n - n;
		const i = Math.floor((px + H) / (2 * H) * M), j = Math.floor((pz + H) / (2 * H) * M), c = (i < 0 || j < 0 || i >= M || j >= M) ? -1 : (j * M + i) * 2;
		let least = Infinity;

		for(let k = 0; c >= 0 && k < cells[c + 1]; k++) {
			const o = (cells[c] + k) * 8, ax = data[o], az = data[o + 1], dx = data[o + 2] - ax, dz = data[o + 3] - az;
			const t = Math.max(0, Math.min(1, ((px - ax) * dx + (pz - az) * dz) / Math.max(1e-6, dx * dx + dz * dz)));
			least = Math.min(least, Math.hypot(px - ax - dx * t, pz - az - dz * t) - data[o + 4]);
		}

		return (least < MARGIN) ? least : Math.max(MARGIN, this.at(grid, x, n));

	}

	at(d, x, n) {
		const i = Math.floor((x - this.C.x + this.H) / this.step), j = Math.floor((this.C.n + this.H - n) / this.step);
		return (i < 0 || j < 0 || i >= this.N || j >= this.N) ? 400 : d[j * this.N + i];
	}
	// La même distance, sans les marches de la grille
	smooth(grid, x, n) {
		const N = this.N, fi = Math.max(0, Math.min(N - 1.01, (x - this.C.x + this.H) / this.step - .5)), fj = Math.max(0, Math.min(N - 1.01, (this.C.n + this.H - n) / this.step - .5));
		const i = Math.floor(fi), j = Math.floor(fj), u = fi - i, v = fj - j, k = j * N + i;
		return (grid[k] * (1 - u) + grid[k + 1] * u) * (1 - v) + (grid[k + N] * (1 - u) + grid[k + N + 1] * u) * v;
	}
	zone(x, n) { return this.at(this.dZone, x, n); }
	// La distance au bord de la structure : ses zones et la bande unie que la scène pose autour
	outside(x, n) { return this.zone(x, n) - this.border; }
	decor(x, n) { return this.at(this.dDecor, x, n); }
	// La distance à l'enseigne, nulle sous elle, et nulle devant elle pour un volume haut de h qui en couvrirait les lettres, montées ou non.
	// Elle se pose face à la vue d'ouverture, donc à une place qui suit la semaine : elle cache ce qui pousse chez elle (`add()`) sans rien
	// changer à ce qui est semé, et seul le bétail la contourne
	sign(x, n, h = 0) {
		const G = ScenePlanGeometry, { sign } = this.s, { footprint: [left, right, ...back] = [], raise = 0 } = sign?.scenic ?? sign ?? {};
		if(left === undefined) return Infinity;
		const front = G.mul(G.norm(G.sub(left, back[1])), Math.max(0, h - raise) * 1.42), ring = [G.add(left, front), G.add(right, front), ...back];
		return G.inside({ x, n }, ring) ? 0 : MapSceneLandscape.nearest([[...ring, ring[0]]], { x, n }).L;
	}
	// La distance à la rive, négative dans l'eau
	shore(x, n) { return ((this.at(this.dWater, x, n) < 2 * this.step || this.inside(x, n, 0) === false) && this.lakes.some(lake => ScenePlanGeometry.inside({ x, n }, lake))) ? -1 : this.nearby(this.banks, this.dWater, x, n); }
	lane(x, n) { return this.nearby(this.paths, this.dRoad, x, n); }

	// Un volume haut de h ne se pose pas là où il cacherait une planche à la caméra d'ouverture, de quelque côté qu'on tourne, ni dans
	// la lisière fleurie de la structure, ni contre un décor ou un mur, ni au bord du fond qui sépare deux lieux
	free(x, n, h, r = 1) { const z = this.zone(x, n); return z > h * 1.42 + r && z > this.border + MapSceneMeadow.RING + r && this.decor(x, n) > r + 3 && this.shore(x, n) > r && this.lane(x, n) > r + .5 && (this.hamlet?.clear(x, n, r + 1) ?? true) && (this.break?.clear(x, n, h * .5 + r) ?? true); }
	mine(x, n, o) { return this.region(x, n) === o.island; }

	// --- Le parcellaire : chaque texel du sol porte la parcelle ou le bois qui le couvre

	*raster() {

		const M = MapSceneLandscape.TEX, H = this.H, C = this.C, px = 2 * H / M;
		const r = this.random;

		this.px = px;
		this.toss(this.seed);
		this.ids = new Uint16Array(M * M);

		// La case de la grille des distances où tombe chaque rangée de texels, dans les deux sens
		this.cell = Uint16Array.from({ length: M }, (_, i) => Math.min(this.N - 1, Math.floor((i + .5) * px / this.step)));

		// La prairie tirée au sort, là où aucune couche ne répond
		this.leaves = [{ id: 0, kind: 'prairie', ground: 'prairie', tone: 1, angle: 0, pick: r(), points: null, x: C.x, n: C.n, cells: 0, island: null }];

		// Le registre donne des vergers et des vignes que la BD TOPO couvre d'un bois. À rang égal, la plus petite parcelle se pose sur la plus
		// grande, qui la cacherait
		const order = o => (o.kind === 'eau') ? 3 : MapSceneLandscape.FORESTS.includes(o.kind) ? 2 : (o.kind === 'verger' || o.kind === 'vigne') ? 1 : 0;
		const polygons = this.objects.filter(o => MapSceneLandscape.GROUNDS[o.kind] !== undefined && o.points.length > 2).map(o => ({ ...o, area: ScenePlanGeometry.area(o.points) })).sort((a, b) => order(a) - order(b) || b.area - a.area);

		yield;

		let drawn = 0;

		for(const o of polygons) {

			const id = this.leaves.length, pts = o.points;

			// Les rangs suivent le plus long côté de la parcelle, et jamais un bord de tuile
			let best = 0, angle = 0;
			for(let i = 0; i < pts.length; i++) { const a = pts[i], b = pts[(i + 1) % pts.length], L = Math.hypot(b.x - a.x, b.n - a.n); if(L > best && o.cuts[i] !== true) { best = L; angle = Math.atan2(b.n - a.n, b.x - a.x); } }

			const x = pts.reduce((s, p) => s + p.x, 0) / pts.length, n = pts.reduce((s, p) => s + p.n, 0) / pts.length;

			this.toss(o.seed);
			this.leaves.push({ id, kind: o.kind, ground: MapSceneLandscape.GROUNDS[o.kind], tone: (MapSceneLandscape.GROUNDS[o.kind] === 'bois') ? 1 : .94 + r() * .1, angle, pick: r(), seed: o.seed, points: pts, x, n, cells: 0, island: o.island });
			yield* this.fill(pts.map(p => [(p.x - C.x + H) / px, (C.n + H - p.n) / px]), id, M, o.island);

			// Les plus grandes viennent d'abord : la tranche se compte en hectares autant qu'en parcelles
			if((drawn += o.area + 2500) > 1e5) {
				drawn = 0;
				yield;
			}

		}

		// La lisière : un texel dont un voisin à deux texels ou moins est d'une autre parcelle
		const ids = this.ids, edge = this.edge = new Uint8Array(M * M), cells = new Uint32Array(this.leaves.length);
		yield* MapScene.slices(M, 32, j => {
			for(let i = 0; i < M; i++) {
				const k = j * M + i, a = ids[k];
				if((i + 2 < M && ids[k + 2] !== a) || (j + 2 < M && ids[k + 2 * M] !== a) || (i > 1 && ids[k - 2] !== a) || (j > 1 && ids[k - 2 * M] !== a)) edge[k] = 1;
				cells[a]++;
			}
		});

		this.leaves.forEach((l, i) => { l.cells = cells[i]; });

	}

	// Un polygone posé dans la grille des texels, rangée par rangée au centre des texels (pair-impair). `MapSceneMeadow.fill()` est lié à
	// sa boite, compte ses rangées du sud au nord et rappelle à chaque case : sur quatre millions de texels, une rangée s'écrit d'un coup
	*fill(pts, id, M, island) {

		// Chaque côté va aux seules rangées qu'il traverse : un bois recousu en a mille, et couvre mille rangées
		const rows = this.rows ??= Array.from({ length: M }, () => []), { cell, shares } = this;
		let j0 = M, j1 = 0;

		for(let i = 0, k = pts.length - 1; i < pts.length; k = i++) {
			const [ax, ay] = pts[k], [bx, by] = pts[i], low = Math.max(0, Math.ceil(Math.min(ay, by) - .5)), high = Math.min(M, Math.ceil(Math.max(ay, by) - .5));
			for(let j = low; j < high; j++) rows[j].push(ax + (j + .5 - ay) / (by - ay) * (bx - ax));
			j0 = Math.min(j0, low);
			j1 = Math.max(j1, high);
		}

		yield* MapScene.slices(j1 - j0, 256, at => {

			const j = j0 + at, cross = rows[j].sort((a, b) => a - b), row = cell[j] * this.N;

			for(let c = 0; c + 1 < cross.length; c += 2) {
				const i0 = Math.max(0, Math.ceil(cross[c] - .5)), i1 = Math.min(M - 1, Math.floor(cross[c + 1] - .5));
				// Une rangée à l'ouest du carré finirait à un rang négatif, que `fill()` compte depuis la fin de la carte
				if(i1 < i0) continue;
				if(this.break === null) this.ids.fill(id, j * M + i0, j * M + i1 + 1);
				else for(let i = i0; i <= i1; i++) if(shares[row + cell[i]] === island) this.ids[j * M + i] = id;
			}

			cross.length = 0;

		});

	}

	leaf(x, n) {
		const M = MapSceneLandscape.TEX, i = Math.floor((x - this.C.x + this.H) / this.px), j = Math.floor((this.C.n + this.H - n) / this.px);
		return (i < 0 || j < 0 || i >= M || j >= M) ? this.leaves[0] : this.leaves[this.ids[j * M + i]];
	}

	// Vrai dans un champ cultivé tel que `paint()` le peint : ni sous le sol de la structure, que l'IGN donne aussi en culture, ni dans
	// l'herbe fraiche du bord de l'eau
	tilled(x, n) { return MapSceneLandscape.TILLED.includes(this.leaf(x, n).ground) && this.smooth(this.dZone, x, n) > this.border && this.smooth(this.dWater, x, n) >= MapSceneLandscape.LUSH; }

	// --- Le sol : une carte des parcelles, et la couleur de chaque parcelle au jour montré. Un changement de jour ne réécrit que la
	// palette, une ligne par parcelle, et jamais la carte

	*paint() {

		const M = MapSceneLandscape.TEX, H = this.H, C = this.C, px = this.px, T = this.T;
		const map = this.map = new Uint8Array(M * M * 4);
		const under = this.leaves.map(leaf => leaf.kind === 'eau');

		// Le bord de la structure et celui de l'eau se lisent entre les points de la grille, le reste du sol au point le plus proche
		const { ids, edge, border, dZone, dWater, N, cell } = this;

		// Un texel porte sa parcelle (R, G), son poids face au sol du plan (B), sa lisière et l'herbe fraiche du bord de l'eau (A), qui passe
		// aussi sous l'eau : le bord de la carte est trop flou pour la peindre. Ce qu'ombrent les arbres s'y ajoute au semis
		// (`litter()`)
		yield* MapScene.slices(M, 8, j => {
			for(let i = 0; i < M; i++) {
				const k = j * M + i, o = k * 4, c = cell[j] * N + cell[i], x = C.x - H + (i + .5) * px, n = C.n + H - (j + .5) * px;
				// Le sol de la structure s'arrête net à son bord, en un mètre et demi
				const w = (dZone[c] > border + 9) ? 1 : Math.max(0, Math.min(1, (this.smooth(dZone, x, n) - border) / 1.5));
				const wet = under[ids[k]] || (dWater[c] < 12 && this.smooth(dWater, x, n) < MapSceneLandscape.LUSH);
				map[o] = ids[k] & 255; map[o + 1] = ids[k] >> 8; map[o + 2] = w * 255; map[o + 3] = (wet ? 1 : 0) + (edge[k] ? 128 : 0);
			}
		});

		const P = this.P = Math.ceil(this.leaves.length / 256);
		this.pal = new Uint8Array(256 * P * 4); this.palData = new Uint8Array(256 * P * 4);

		const texture = (data, width, height, srgb) => { const t = new T.DataTexture(data, width, height, T.RGBAFormat); t.magFilter = t.minFilter = T.NearestFilter; if(srgb) t.colorSpace = T.SRGBColorSpace; t.needsUpdate = true; return t; };
		this.texMap = texture(map, M, M, false);
		this.texPal = texture(this.pal, 256, P, true); this.texPalData = texture(this.palData, 256, P, false);
		const { ROW, CELLS } = MapSceneLandscape, rows = new Float32Array(Math.max(1, Math.ceil((this.paths.count + this.basin.count) * 2 / ROW)) * ROW * 4), floats = (data, width, height, format) => { const t = new T.DataTexture(data, width, height, format, T.FloatType); t.needsUpdate = true; return t; };
		// Les rives suivent les chemins dans la même texture
		rows.set(this.paths.data);
		rows.set(this.basin.data, this.paths.data.length);
		this.texCells = floats(this.paths.cells, CELLS, CELLS, T.RGFormat);
		this.texPools = (this.basin.count > 0) ? floats(this.basin.cells.map((v, i) => (i % 2 === 0) ? v + this.paths.count : v), CELLS, CELLS, T.RGFormat) : this.texCells;
		this.texWays = floats(rows, ROW, rows.length / ROW / 4, T.RGBAFormat);
		this.disposables.push(this.texMap, this.texPal, this.texPalData, this.texCells, this.texPools, this.texWays);

		// Les teintes des chemins et de l'eau sont celles des tracés de l'utilisateur, et la terre d'un chemin prend sa saison
		const [[, , side], [, , path]] = MapSceneDecor.TRACK, road = MapSceneDecor.ROAD.at(-1)[2], [[, , sand], [, , water]] = MapSceneDecor.STREAM;
		this.ways = { meadow: new T.Color(), wet: new T.Color(), side: new T.Color(side), path: new T.Color(path), road: new T.Color(road), paint: new T.Color(MapSceneDecor.ROAD_PAINT), litter: new T.Color(), sand: new T.Color(sand), water: new T.Color(water) };

	}

	// `MapSceneDecor.seasonColor()` fond ses teintes en lumière linéaire et rend une couleur de three.js ; la palette du sol s'écrit en sRGB
	static tint(table, day) { let i = 0; while(i < table.length - 2 && day >= table[i + 1][0]) i++; const [a, b] = [table[i], table[i + 1]], k = Math.max(0, Math.min(1, (day - a[0]) / (b[0] - a[0]))), h = c => [1, 3, 5].map(o => parseInt(c.slice(o, o + 2), 16)), p = h(a[1]), q = h(b[1]); return p.map((v, j) => v + (q[j] - v) * k); }

	season(date) {

		const y = Number(date.slice(0, 4)), day = (Date.UTC(y, +date.slice(5, 7) - 1, +date.slice(8, 10)) - Date.UTC(y, 0, 1)) / 864e5;
		this.day = day;
		// Où en est la chute d'un arbre de chaque retard, de 0 en feuilles à 1 nu, et celle de tout un bois, du premier de ses arbres au dernier. Le
		// printemps refait le chemin à l'envers. Les dates sont celles du décor (`MapSceneDecor.calendar()`)
		const { grow, fall, late } = MapSceneDecor.calendar(), turn = (Date.UTC(y, +date.slice(5, 7) - 1, +date.slice(8, 10)) - Date.UTC(y, 9, 1)) / 864e5;
		this.leafless = day <= grow.from || turn > fall.from + fall.days + late;
		const past = (at, from, days) => Math.max(0, Math.min(1, (at - from) / days)), bared = (delay, more) => 1 - past(day, grow.from + delay, grow.days + more) * (1 - past(turn, fall.from + delay, fall.days + more));
		this.bared = Array.from({ length: late }, (_, delay) => bared(delay, 0));
		this.branches = bared(0, late);
		this.bareWhen = MapSceneLandscape.BRANCHES[(turn < 0) ? 'spring' : 'autumn'];
		const tints = Object.fromEntries(Object.keys(MapSceneLandscape.TINTS).map(k => [k, MapSceneLandscape.tint(MapSceneLandscape.TINTS[k], day)]));
		const bump = (a, b, c, d) => Math.max(0, Math.min(1, (day - a) / (b - a), (d - day) / (d - c)));

		// Hautes herbes, rangs et fleurs de chaque parcelle, à ce jour. Après la moisson, le chaume reste clair : un labour brun se
		// lirait comme une planche
		for(const l of this.leaves) {
			const k = l.ground, mown = k === 'fauche' && l.pick < .5;
			// Leur ligne reste nulle, et l'herbe à nu
			if(MapSceneLandscape.BARE.includes(k)) continue;
			let c = tints[k], tall = 0, rows = 0, bloom = 0;
			if(k === 'fauche') { tall = mown ? bump(90, 130, 150, 158) : bump(90, 130, 172, 180); rows = 1 - tall; bloom = bump(110, 135, 175, 200) * (mown ? .25 : 1); if(mown && day > 155 && day < 200) c = MapSceneLandscape.tint([[155, '#dfdc9c'], [178, '#d5d890'], [200, '#bdd07c']], day); }
			if(k === 'ble') { tall = bump(110, 150, 200, 208); rows = (day > 212 && day < 330) ? .35 : .55; bloom = bump(140, 150, 175, 190) * .12; }
			if(k === 'mais') { tall = bump(160, 200, 260, 275); rows = 1; }
			if(k === 'tournesol') { tall = bump(150, 185, 245, 262); rows = 1; }
			if(k === 'colza') { tall = bump(80, 105, 170, 185); rows = .5; }
			if(k === 'vigne') { rows = 1; }
			if(k === 'verger') { rows = .4; bloom = .3 * bump(85, 100, 115, 130); }
			if(k === 'jachere') { tall = .5; bloom = .7 * bump(120, 150, 240, 280); }
			l.mown = mown;
			const o = l.id * 4;
			this.pal[o] = Math.min(255, c[0] * l.tone); this.pal[o + 1] = Math.min(255, c[1] * l.tone); this.pal[o + 2] = Math.min(255, c[2] * l.tone); this.pal[o + 3] = (MapSceneLandscape.GRASSY.includes(k) === false) ? 255 : MapSceneLandscape.TILLED.includes(k) ? 160 : 128;
			this.palData[o] = rows * 255; this.palData[o + 1] = ((((-(l.angle + Math.PI / 2)) % Math.PI) + Math.PI) % Math.PI) / Math.PI * 255; this.palData[o + 2] = tall * 255; this.palData[o + 3] = bloom * 255;
		}

		const color = (target, rgb) => target.setRGB(rgb[0] / 255, rgb[1] / 255, rgb[2] / 255, this.T.SRGBColorSpace);
		color(this.ways.meadow, tints.prairie);
		// Du bord de l'eau, le sol ne garde que l'écart à la prairie du même jour (`pGrass()`) : un gris moins vert qu'elle, même clair, rend
		// l'herbe du plan mauve
		color(this.ways.wet, MapSceneLandscape.tint([[0, '#91be82'], [100, '#7bc55e'], [170, '#85ba61'], [250, '#86b660'], [290, '#86b968'], [365, '#91be82']], day));
		color(this.ways.litter, MapSceneLandscape.tint(MapSceneLandscape.LITTER, day));

		this.texPal.needsUpdate = this.texPalData.needsUpdate = true;
		this.bump = bump;
		this.view = '';
		this.hamlet?.shade(date);

	}

	ground() {

		// Avant de lire le nuanceur du sol : la première coupe d'une scène lui donne le sien
		if(this.break !== null) this.s.lay(this.break);

		const mat = this.s.materials.ground, w = this.ways, { EDGE, CELLS, ROW, FADE, TAIL } = MapSceneLandscape;
		const { pTide, pLands } = MapSceneArrival.uniforms(this), values = { pTide: pTide.value, pLands: pLands.value, pMap: this.texMap, pPal: this.texPal, pPalData: this.texPalData, pBox: new this.T.Vector3(this.C.x - this.H, this.C.n + this.H, 2 * this.H), pTime: this.time.value, pMeadow: w.meadow, pWet: w.wet, pLitter: w.litter, pSide: w.side, pPath: w.path, pRoad: w.road, pPaint: w.paint, pSand: w.sand, pWater: w.water, pCells: this.texCells, pPools: this.texPools, pBasin: new this.T.Vector3(this.basin.C.x, this.basin.C.n, this.basin.H), pWays: this.texWays, pSeason: this.s.decor.seasonUniforms.decorPath.value };
		// three.js garde le programme déjà compilé d'une matière et les uniforms du premier montage, sans rappeler `onBeforeCompile` :
		// le calque rallumé écrit dans ces mêmes uniforms, sans quoi le sol lirait la palette du paysage éteint
		const u = mat.userData.landscape ??= Object.fromEntries(Object.keys(values).map(name => [name, { value: null }]));
		for(const [name, value] of Object.entries(values)) u[name].value = value;
		if(this.g.relief !== null) this.g.relief.showContours(false);
		this.uniforms = u;
		this.before = { compile: mat.onBeforeCompile, key: mat.customProgramCacheKey };
		const compile = mat.onBeforeCompile, key = mat.customProgramCacheKey();
		mat.onBeforeCompile = (shader, renderer) => {
			compile.call(mat, shader, renderer);
			Object.assign(shader.uniforms, u, this.s.decor.clock);
			const at = '#include <emissivemap_fragment>';
			shader.fragmentShader = `uniform sampler2D pMap;
uniform sampler2D pPal;
uniform sampler2D pPalData;
uniform vec3 pBox;
uniform float pTime;
uniform vec3 pMeadow;
uniform vec3 pWet;
uniform vec3 pLitter;
uniform vec3 pSide;
uniform vec3 pPath;
uniform vec3 pRoad;
uniform vec3 pPaint;
uniform vec3 pSand;
uniform vec3 pWater;
uniform vec3 pSeason;
uniform sampler2D pCells;
uniform sampler2D pPools;
uniform vec3 pBasin;
uniform sampler2D pWays;
${MapSceneArrival.GLSL}
// L'écart d'un sol en herbe au pré des tables, reporté sur l'herbe du plan. Il est borné, et ni le rouge ni le bleu n'y passent le
// vert plus que dans cette herbe : la teinte reste de sa famille
vec3 pGrass(vec3 c, vec3 grass) {
	vec3 own = max(vec3(0.), grass + clamp(c - pMeadow, -.15, .15));
	return vec3(min(own.rb, own.g * max(vec2(1.), grass.rb / grass.g)), own.g).xzy;
}
// Un texel de la carte, lu dans la palette du jour : la couleur et son poids, nul sur l'herbe du plan, et la matière. held porte les
// ombres et les clartés de cette herbe, avec ses fleurs puis sans elles. La palette dit à demi-poids un sol en herbe, et à peine plus
// un sol en herbe cultivé : d'un champ, seule l'herbe fraiche du bord de l'eau est fleurie
void pTexel(ivec2 t, float k, vec3 grass, vec2 held, inout vec4 color, inout vec4 data, inout float under) {
	vec4 m = texelFetch(pMap, clamp(t, ivec2(0), ivec2(${MapSceneLandscape.TEX - 1})), 0);
	int id = int(m.r * 255. + .5) + 256 * int(m.g * 255. + .5);
	int a = int(m.a * 255. + .5);
	ivec2 p = ivec2(id & 255, id >> 8);
	vec4 c = texelFetch(pPal, p, 0);
	vec4 d = texelFetch(pPalData, p, 0);
	float field = min(1., c.a * 2.), own = m.b * field;
	bool tilled = c.a > .55;
	vec3 rgb = (c.a > .75 ? c.rgb : pGrass(c.rgb, grass)) * (tilled ? held.y : held.x);
	if((a & 7) == 1) { own = m.b; rgb = pGrass(pWet, grass) * held.x; d = vec4(0., d.g, 120. / 255., d.a * .6); }
	else {
		// Sous zéro et non à zéro : le tirage des fleurs rend parfois un zéro exact, et en peindrait une de loin en loin
		if(tilled) d.a = -.001;
		// La lisière d'un champ, un mètre et demi d'herbe folle
		if(a >= 128) { d.r = 0.; d.b = 0.; rgb *= vec3(.9, .96, .9); }
	}
	color += k * vec4(rgb * own, own);
	data += k * d;
	under += k * m.b * float((a >> 3) & 15) / 15.;
}
// La rencontre de deux chemins, l'angle entre eux arrondi sur k mètres. flared() le refait pour trois mètres, où une bande suit ce bord
float pBlend(float a, float b, float k) { float h = max(k - abs(a - b), 0.) / max(k, .001); return min(a, b) - h * h * k * .25; }
// Une ligne de plus à portée du point. way et line portent l'écart à son bord, négatif sur elle, l'écart à son milieu, la distance
// parcourue et sa demi-largeur ; keep et kept, ce que ses bouts en laissent ; next, l'écart au bord de la seconde
void pJoin(inout vec4 way, inout float keep, inout float next, vec4 line, float kept, float k) {
	next = min(next, max(way.x, line.x));
	float gap = pBlend(way.x, line.x, k);
	keep = (way.x < 0. && line.x < 0.) ? max(keep, kept) : (line.x < way.x) ? kept : keep;
	if(line.x < way.x) way = line;
	way.x = gap;
}
// Ce qu'une bande couvre du pixel, d'après l'écart à son bord et la taille du pixel
float pCover(float gap, float e) { return 1. - smoothstep(-.6 * e, .6 * e, gap); }
// Le hachage que l'eau lit, écrit plus bas avec le pré (\`MapScene.HASH\`)
float meadowHash(vec2 p);
${MapSceneDecor.WATER}` + shader.fragmentShader.replace(at, `{
	vec2 g = vGround;
	vec3 plain = diffuseColor.rgb;
	float px = max(fwidth(g.x), fwidth(g.y));
	vec2 wob = (vec2(mapNoise(g * .8), mapNoise(g * .8 + 40.)) - .5) * .8;
	vec2 f = vec2(g.x + wob.x - pBox.x, pBox.y + g.y + wob.y) / pBox.z * ${MapSceneLandscape.TEX}. - .5;
	ivec2 t = ivec2(floor(f));
	vec2 l = fract(f);
	vec4 pc = vec4(0.), pd = vec4(0.);
	float pu = 0.;
	vec3 seen = vec3(.2126, .7152, .0722);
	// Un champ garde du pré qu'il couvre les aplats, le grain et l'ombrage du relief. Le plafond coupe l'éclat de ses fleurs, et un champ
	// cultivé n'en garde rien
	vec2 held = min(vec2(1.12), vec2(dot(diffuseColor.rgb, seen), dot(meadowBare, seen)) / dot(diffuse, seen));
	pTexel(t, (1. - l.x) * (1. - l.y), diffuse, held, pc, pd, pu);
	pTexel(t + ivec2(1, 0), l.x * (1. - l.y), diffuse, held, pc, pd, pu);
	pTexel(t + ivec2(0, 1), (1. - l.x) * l.y, diffuse, held, pc, pd, pu);
	pTexel(t + ivec2(1, 1), l.x * l.y, diffuse, held, pc, pd, pu);
	// Au bord du carré peint, le paysage laisse la place au pré qui le prolonge jusqu'à l'horizon
	vec2 away = abs(vec2(g.x - pBox.x, pBox.y + g.y) - pBox.z * .5);
	float drawn = smoothstep(0., 1., (pBox.z * .5 - ${EDGE.margin}. - max(away.x, away.y) - ${EDGE.wave}. * mapNoise(g * .018 + 9.)) / ${EDGE.fade}.);
	// Les plans d'eau et les chemins, lus segment par segment dans la case du point (\`indexed()\`) : leur bord reste net de près comme de
	// loin. Un plan d'eau va jusqu'à sa rive : le fondu et le bord du carré peint ne l'arrêtent pas
	vec2 r = vec2(g.x - pBasin.x, pBasin.y + g.y);
	bool within = false;
	float rim = 99., beside = 0., laid = (max(away.x, away.y) < pBox.z * .5) ? pc.a : 1.;
	if(max(abs(r.x), abs(r.y)) < pBasin.z) {
		vec2 box = floor((r / pBasin.z * .5 + .5) * ${CELLS}.), list = texelFetch(pPools, ivec2(box), 0).rg;
		int first = int(list.x + .5) * 2, count = int(list.y);
		// Le milieu de la case est dans l'eau ou non, et chaque rive passée de lui au point change de côté
		vec2 middle = ((box + .5) / ${CELLS}. * 2. - 1.) * pBasin.z, to = r - middle;
		within = fract(list.y) > .25;
		for(int i = 0; i < count; i++) {
			ivec2 o = ivec2((first + 2 * i) % ${ROW}, (first + 2 * i) / ${ROW});
			vec4 s = texelFetch(pWays, o, 0), m = texelFetch(pWays, o + ivec2(1, 0), 0);
			vec2 ab = s.zw - s.xy, ap = r - s.xy, from = middle - s.xy;
			float size = max(length(ab), .001), t = clamp(dot(ap, ab) / size / size, 0., 1.), d = length(ap - ab * t);
			float turn = to.x * ab.y - to.y * ab.x, u = (from.y * ab.x - from.x * ab.y) / turn, v = (from.y * to.x - from.x * to.y) / turn;
			if(turn != 0. && u >= 0. && u < 1. && v >= 0. && v < 1.) within = !within;
			if(m.w < .5 && d < rim) { rim = d; beside = m.y + t * size; }
		}
	}
	// Au large, l'eau recouvre le pré et ses bords : ni l'herbe ni la berge n'y sont calculées
	bool shore = rim < 4.2 + 2. * px;
	if(within == false || shore || laid < .999) {
		vec3 base = pc.rgb / max(pc.a, .001);
		float a = pd.g * 3.14159;
		float s = g.x * cos(a) + g.y * sin(a) + (mapNoise(g * .05) - .5) * 2.;
		// Le passage de la faucheuse et du semoir : de larges bandes, et de près les rangs, effacés avant de moirer
		base *= 1. + pd.r * .075 * (smoothstep(.45, .55, abs(fract(s / 7.) - .5) * 2.) - .5) * 2.;
		base *= 1. + pd.r * .10 * (1. - smoothstep(.04, .12, px)) * sin(s * 7.8);
		// L'herbe haute : des brins de près, une houle au vent, effacée de loin où ses crêtes feraient des rubans
		float blade = mapNoise(vec2(g.x * 5., g.y * 5.)) - .5;
		base *= 1. + pd.b * .22 * (1. - smoothstep(.08, .3, px)) * blade;
		float gust = dot(g, vec2(${MapSceneAmbience.GUST_DIRECTION}));
		float wave = sin(gust * .42 - pTime * 1.5 + 4.5 * mapNoise(g * .045)) * .5 + .5;
		base *= 1. + pd.b * .16 * (1. - smoothstep(.12, .4, px)) * (pow(wave, 5.) - .22) * (.4 + .9 * mapNoise(g * .03 - vec2(pTime * .12, 0.)));
		// Les fleurs, de près seulement : de loin, leurs points feraient du bruit
		float patchy = smoothstep(.3, .8, mapNoise(g * .055 + 21.));
		float kind = mapNoise(g * .021 + 70.);
		vec3 petal = kind < .36 ? vec3(.8, .07, .03) : kind < .5 ? vec3(.95, .93, .82) : kind < .64 ? vec3(.93, .6, .03) : vec3(.36, .2, .62);
		vec2 cell = floor(g / .42);
		vec2 off = (cell + .2 + .6 * vec2(meadowHash(cell + 3.), meadowHash(cell + 7.))) * .42;
		float dense = pd.a * patchy;
		float near = 1. - smoothstep(.1, .24, px);
		float dot1 = (pd.a < 0. ? 0. : step(meadowHash(cell + 1.), dense * .55)) * (1. - smoothstep(.09, .09 + px, length(g - off)));
		base = mix(base, petal, dot1 * near);
		diffuseColor.rgb = mix(diffuseColor.rgb, base, pc.a * drawn);
		// Sous les arbres et les buissons, l'ombre douce de l'été ou l'herbe ternie de l'automne et de l'hiver, au bord mangé. Rien hors d'eux
		if(pTide.y < pTide.z) pu *= pArrived(g, pTide.y);
		float eaten = (mapNoise(g * .3 + 11.) + .5 * mapNoise(g * .9 + 5.) - .75) * .7 * min(1., pu * 4.);
		diffuseColor.rgb *= mix(vec3(1.), pLitter / pMeadow, .62 * drawn * smoothstep(.15, .8, pu + eaten));
	}
	if(within || rim < 3.) {
		// La berge ne gagne que sur l'eau : une digue étroite entre deux étangs reste entière
		float wave = shore ? .9 * mapNoise(g * .45 + 60.) + .25 * mapNoise(g * 1.9 + 80.) : 0., edge = (within ? -rim : rim) + wave;
		if(rim < 3. + 2. * px) diffuseColor.rgb = mix(diffuseColor.rgb, bankShade(pSand, vec2(beside, max(0., edge)), 0., px), laid * pCover(edge - .5 - 1.2 * mapNoise(g * .3 + 30.), px));
		diffuseColor.rgb = mix(diffuseColor.rgb, waterShade(pWater, g, 1. - .65 * smoothstep(0., 3., -edge), 0., px, ${MapSceneDecor.SHEEN}), laid * pCover(edge, px));
	}
	{
		vec2 q = vec2(g.x - pBox.x, pBox.y + g.y) - pBox.z * .5;
		vec4 none = vec4(99., 99., 0., 1.), road = none, path = none, line = none;
		float roadKeep = 1., pathKeep = 1., kept = 1., roadNext = 99., pathNext = 99., corner = 0.;
		vec2 box = clamp(floor((q / pBox.z + .5) * ${CELLS}.), 0., ${CELLS - 1}.), list = texelFetch(pCells, ivec2(box), 0).rg;
		int name = -1, first = int(list.x + .5) * 2, count = int(list.y);
		for(int i = 0; i <= count && count > 0; i++) {
			ivec2 o = ivec2((first + 2 * i) % ${ROW}, (first + 2 * i) / ${ROW});
			vec4 s = texelFetch(pWays, o, 0), m = texelFetch(pWays, o + ivec2(1, 0), 0);
			int code = int(m.w + .5), own = (i < count) ? (code >> 6) * 4 + (code & 3) : -1;
			vec2 ab = s.zw - s.xy, ap = q - s.xy;
			float size = max(length(ab), .001), far = dot(ap, ab) / size, t = clamp(far / size, 0., 1.), d = length(ap - ab * t);
			if(own != name) {
				if(name >= 0 && (name & 3) == 2) pJoin(road, roadKeep, roadNext, line, kept, 3. * corner);
				else if(name >= 0) pJoin(path, pathKeep, pathNext, line, kept, 1.6 * corner);
				line = none;
				name = own;
			}
			if(i == count) break;
			if(d - m.x < line.x) {
				float run = m.y + t * size, rest = m.z - run;
				line = vec4(d - m.x, d, run, m.x);
				float whole = max(1., m.z - 1.8);
				kept = min(1., min((code & 4) != 0 ? run / min((code & 16) != 0 ? ${TAIL}. : ${FADE}., whole) : 1e3, (code & 8) != 0 ? rest / min((code & 32) != 0 ? ${TAIL}. : ${FADE}., whole) : 1e3));
				// L'évasement cesse derrière le bout d'un chemin, de l'autre côté de celui qu'il rejoint
				corner = smoothstep(-.8 * m.x, .2 * m.x, min(m.y + far, m.z - m.y - far));
			}
		}
		// Le bord le plus large, celui de l'accotement, tient à moins d'un mètre de la bande
		if(min(road.x, path.x) < 1. + px) {
			float rough = mapNoise(g * .6 + 3.) - .5, fine = mapNoise(g * 2.7 + 8.) - .5, close = 1. - smoothstep(.07, .3, px);
			// Un bout que rien n'arrête finit dans l'herbe, qui le mange par ses bords et l'affine : sans elle, il finirait en pointe
			float thinPath = (1. - pathKeep) * (1. - pathKeep) * (.6 + 1.2 * rough), thinRoad = (1. - roadKeep) * (1. - roadKeep) * (.6 + 1.2 * rough);
			float onPath = drawn * smoothstep(0., .5, pathKeep), onRoad = drawn * smoothstep(0., .5, roadKeep);
			vec3 grass = diffuseColor.rgb;
			// Le chemin de terre : ses deux ornières, et l'herbe qui repousse entre elles
			float edge = path.x + (.36 * rough + .16 * fine) * min(1., path.w) + path.w * thinPath;
			diffuseColor.rgb = mix(diffuseColor.rgb, pSide * pSeason, onPath * pCover(edge - .16 * pathKeep, px));
			vec3 soil = pPath * pSeason * (1. + .07 * fine * close), earth = soil;
			float cart = step(${MapSceneDecor.RUTS.from}, path.w) * close * smoothstep(.2, 1.4, pathNext) * smoothstep(.6, 1., pathKeep);
			earth *= 1. - ${MapSceneDecor.RUTS.dark} * cart * (1. - smoothstep(.1, ${MapSceneDecor.RUTS.half}, abs(path.y - ${MapSceneDecor.RUTS.at} + .16 * rough)));
			earth = mix(earth, grass, .6 * cart * smoothstep(.25, .6, mapNoise(vec2(path.z * .13, 50.))) * (1. - smoothstep(.06, .3, path.y + .3 * fine)));
			diffuseColor.rgb = mix(diffuseColor.rgb, earth, onPath * pCover(edge, px));
			// La route : l'accotement, l'enrobé, et le marquage d'une route à deux voies, interrompu aux carrefours
			diffuseColor.rgb = mix(diffuseColor.rgb, pSide, onRoad * smoothstep(.35, .7, roadKeep) * pCover(road.x - .5 + .3 * rough + .14 * fine + (road.w + .5) * thinRoad, px));
			// Une route sans suite : son enrobé disparait par plaques, il en reste deux ornières, que l'herbe referme
			float tarred = smoothstep(-.08, .08, 2. * roadKeep - 1.2 + .9 * rough + .3 * fine), worn = 1. - smoothstep(.35, .8, roadKeep);
			vec3 track = mix(soil, grass, worn * smoothstep(-.12, .12, abs(road.y - .85) - .5 * smoothstep(0., .4, roadKeep) + .3 * rough));
			diffuseColor.rgb = mix(diffuseColor.rgb, mix(track, pRoad * (1. + .05 * rough), tarred), onRoad * pCover(road.x + road.w * thinRoad, px));
			float dash = pCover(road.y - ${MapSceneDecor.ROAD_LINE / 2}, min(px, .2)) * pCover(abs(fract(road.z / ${MapSceneDecor.ROAD_PITCH}.) - .5) * ${MapSceneDecor.ROAD_PITCH}. - ${MapSceneDecor.ROAD_DASH / 2}, px);
			diffuseColor.rgb = mix(diffuseColor.rgb, pPaint, tarred * onRoad * step(2.45, road.w) * dash * smoothstep(.4, 1.4, roadNext) * (1. - smoothstep(.12, .3, px)));
		}
	}
	if(pTide.x < pTide.z) diffuseColor.rgb = mix(plain, diffuseColor.rgb, pArrived(g, pTide.x));
}
` + at);
			this.hamlet?.paint(shader);
		};
		mat.customProgramCacheKey = () => key + '-landscape';
		mat.needsUpdate = true;
		this.hamlet?.lay(mat);

	}

	// --- L'eau : les rivières en ruban, de la matière du cours d'eau que l'utilisateur trace (`MapSceneDecor.WATER`)

	*water() {

		const T = this.T, D = MapSceneDecor, G = ScenePlanGeometry, pos = [], colors = [], flow = [], laps = [], shared = [], banks = [], waves = [], [[margin, sandy, sand], [, wet, blue]] = D.STREAM;
		const bank = new T.Color(sand), stream = new T.Color(blue);
		// Un sommet, avec ce que le nuanceur lit : sa place le long du courant et en travers, la demi-largeur de l'eau ou la proximité du bord,
		// négative sur la berge, le courant, et `lap` : sur l'eau, sa place dans celles d'avant la sienne, et sur la berge ce qui le sépare d'une autre
		const point = (x, y, n, color, along, across, reach, pace, lap) => { pos.push(x, y, -n); colors.push(color.r, color.g, color.b, this.faded(x, n)); flow.push(along, across, reach, pace); laps.push(lap); };
		// Une bande de `count` sections, dont `each(i)` pose les points de la section i et rend leur nombre, qui change d'une section à l'autre
		const band = function* (idx, count, each) {
			let from = 0, had = 0;
			yield* MapScene.slices(count, 64, i => {
				const o = pos.length / 3, now = each(i);
				for(let a = 0, b = 0; i > 0 && (a < had - 1 || b < now - 1);) ((b + 1) * (had - 1) <= (a + 1) * (now - 1)) ? idx.push(from + a, o + b, o + ++b) : idx.push(from + a, o + b, from + ++a);
				from = o;
				had = now;
			});
		};
		// Les morceaux d'une suite de points que `keep` garde
		const cut = function* (line, keep) { const parts = [[]]; yield* MapScene.slices(line.length, 128, i => { if(keep(line[i])) parts.at(-1).push(line[i]); else if(parts.at(-1).length > 0) parts.push([]); }); return parts.filter(part => part.length > 1); };
		const { nearest, farFrom, beside, side, within } = MapSceneLandscape, boxed = line => ({ line, box: D.extent(line) });
		const ownStreams = this.streams().map(boxed), ownTracks = this.elements.filter(e => D.WALKED.includes(e.kit)).map(e => ({ ...boxed(e.trace), half: (e.wide ?? D.KITS[e.kit].wide) / 2 })), pools = this.lakes.map(lake => boxed([...lake, lake[0]]));
		const bridges = yield* this.span();
		yield;
		const culverts = this.culverts(bridges);
		yield;

		// Où des eaux se rejoignent, elles n'en font qu'une : toutes les berges se posent d'abord, puis les eaux l'une après l'autre, les cours
		// d'eau de l'utilisateur avant ceux de l'IGN, et chacune ne couvre les précédentes que là où elle est plus près de son milieu qu'elles du leur
		const ribbon = (line, half, more) => ({ ...boxed(line), half, ...more }), rivers = [], waters = [];
		yield* MapScene.slices(this.rivers.length, 1, i => { const { bed, wide, ends } = this.rivers[i]; rivers.push(ribbon(this.widths(D.cut(bed, 3), ends), wide / 2)); });
		const traced = this.courses.map(({ was, trace }) => ribbon(D.smooth(trace), (was.wide ?? D.KITS[was.kit].wide) / 2, { trace }));
		// Un cours d'eau tracé jusqu'au bord d'un autre se redessine jusqu'à son milieu, `before` mètres avant son premier point
		const beds = traced.map(({ line, half, trace }) => {
			const [head, tail] = [line[0], line.at(-1)].map(tip => [...traced, ...rivers].filter(other => other.trace !== trace).map(other => ({ ...nearest([other.line], tip), reach: half + other.half })).filter(({ L, reach }) => L > .5 && L < reach).slice(0, 1).map(({ q }) => q));
			return ribbon(this.widths([...head, ...line, ...tail], [1, 1]), half, { trace, before: head.reduce((far, q) => G.length(G.sub(q, line[0])), 0) });
		}).concat(rivers), wider = 2 * margin + Math.max(0, ...beds.map(({ half }) => half));
		// Un affluent, sa ligne `line`, finit au milieu de l'eau où il se jette, que l'arrondi de son lit a pu écarter du bout de l'IGN. De biais,
		// le coin de son bout sortirait sur l'autre rive : `kept` ramène à ce milieu un sommet qui le passe
		const landed = (line, others, reach) => [0, 1].reduce(line => {
			const run = [...line].reverse(), into = others.filter(({ box }) => farFrom(box, run[0]) < .5).map(({ line }) => ({ line, ...nearest([line], run[0]) })).find(({ line, q, L }) => L < .5 && [line[0], line.at(-1)].every(tip => G.length(G.sub(tip, q)) > 1));
			if(into === undefined) return run;
			const there = into.line.slice(Math.max(0, into.to - 30), into.to + 30), to = p => nearest([there], p), away = run.findIndex(p => to(p).L > reach), last = (away < 0) ? run.length - 1 : away, hand = side(to(run[last]), run[last]);
			const kept = at => { const met = to(at); return (side(met, at) * hand < 0) ? met.q : at; }, past = run.findLastIndex((p, i) => i < last && kept(p) !== p), rest = run.slice(past + 1);
			if(past >= 0) { const [a, b] = [run[past], rest[0]], [from, far] = [a, b].map(p => to(p).L), t = from / (from + far); rest.unshift({ ...b, ...G.lerp(a, b, t), run: a.run + (b.run - a.run) * t }); }
			return rest.map((p, i) => (i <= last - past) ? { ...p, kept } : p);
		}, line);
		yield* MapScene.slices(beds.length, 1, rank => { const own = beds[rank]; waters.push(own.trace ? { ...own, rank } : ribbon(landed(own.line, beside(beds.filter(other => other !== own), own.box, 1), own.half + margin * 1.5), own.half, { rank })); });
		// Une ligne au mètre, coupé en `cuts(p)` avant le point `p`. Chacun porte `joint`, celles des eaux `others` qui passent à moins de `reach`
		// mètres, avec leur ligne proche `there`, qu'un sommet lit jusqu'à `reach` mètres plus loin, et `below`, celles d'entre elles que recouvre
		// l'eau de rang `rank` : le mètre s'y coupe en quatre. La distance qui sépare un point d'une autre eau ne perd qu'un mètre au suivant, et
		// ne se relit qu'une fois parcourue
		const dense = function* (line, others, reach, rank, cuts = () => 1) {
			const metres = D.cut(line, 1), clear = others.map(() => 0), out = [];
			let had = [];
			yield* MapScene.slices(metres.length, 64, i => {
				const p = metres[i], from = metres[Math.max(0, i - 1)], met = [];
				for(let k = 0; k < others.length; k++) {
					const { line, half, box } = others[k];
					if(--clear[k] >= 0 || (clear[k] = farFrom(box, p) - half - reach) >= 0) continue;
					const { L, to } = nearest([line], p);
					if((clear[k] = L - half - reach) >= 0) continue;
					let start = Math.max(0, to - 12), end = Math.min(line.length, to + 12);
					while(start > 0 && line[to].run - line[start].run < reach) start--;
					while(end < line.length && line[end - 1].run - line[to].run < reach) end++;
					met.push({ ...others[k], there: line.slice(start, end) });
				}
				const joint = (met.length > 0) ? met : had, below = joint.filter(other => other.rank < rank), count = (i === 0) ? 1 : Math.max(cuts(p), (below.length > 0) ? 4 : 1);
				for(let k = 1; k <= count; k++) out.push({ ...((count === 1) ? p : G.lerp(from, p, k / count)), joint, below });
				had = met;
			});
			return out;
		};
		// Le côté gauche d'une ligne en son point `i`, et la ligne autour de lui près d'une autre eau
		const across = (line, i) => { const a = line[Math.max(0, i - 1)], b = line[Math.min(line.length - 1, i + 1)], L = Math.hypot(b.x - a.x, b.n - a.n) || 1; return { nx: -(b.n - a.n) / L, nn: (b.x - a.x) / L, own: line[i].joint.length > 0 && line.slice(Math.max(0, i - 24), i + 25) }; };
		// Un sommet d'une section `p`, à `far` mètres de son milieu, dans l'eau ou sur la berge. Sous un chemin de l'utilisateur et près de son
		// cours d'eau, l'eau suit le sol de chaque rive à la hauteur du tracé : le chemin se voit par-dessus, et aucune des deux berges ne couvre
		// l'eau de l'autre. Elle y descend sur deux mètres : une marche fendrait l'eau d'une rive à l'autre. Près d'une autre eau, sa place en
		// travers se relit de la ligne, que le dedans d'un coude rapproche
		const lay = (p, far, water) => {
			const at = { x: p.x + p.nx * far, n: p.n + p.nn * far }, { x, n } = p.kept?.(at) ?? at, [lift, low, color] = water ? [.16, wet, stream] : [.08, sandy, bank];
			const place = (p.joint.length > 0) ? Math.sign(far) * Math.min(Math.abs(far), nearest([p.own], { x, n }).L) : far;
			// Une eau reprend la place un peu avant le bout de celle qui s'y jette : elle seule passe au-delà
			const met = (water ? p.below : p.joint).map(other => { const { place, gap, out } = within({ x, n }, other); return { rank: other.rank, lap: water ? Math.max(place, 1.3 + out / p.half) : gap }; });
			if(p.rank < traced.length || met.some(({ rank }) => rank < traced.length)) shared.push({ i: laps.length, rank: p.rank, met });
			point(x, (p.under === 0) ? p.y + lift : (p.y + lift) * (1 - p.under) + (this.g.height(x, n) + low + p.rise) * p.under, n, color, p.run, place, water ? p.half : -p.half, p.pace, MapSceneLandscape.least(met));
		};
		// L'eau d'une suite de sections, puis leur berge. Près d'une autre eau, des points de plus, au milieu, tous les 1,25 m environ jusqu'au bord,
		// et au bord, disent où elle lui cède la place
		const pour = part => band(waves, part.length, i => {
			const p = part[i], [[left], [right]] = p.sides, rungs = Math.max(1, Math.round(p.half / 1.25)), stops = (p.below.length > 0) ? Array.from({ length: 2 * rungs + 1 }, (_, k) => (k < rungs) ? left * (k / rungs - 1) : right * (k / rungs - 1)) : [-left, right];
			for(const far of stops) lay(p, far, true);
			return stops.length;
		});
		const edge = part => band(banks, part.length, i => {
			const p = part[i], [[left, west], [right, east]] = p.sides, [from, to] = [-left - (west - left) * p.k, right + (east - right) * p.k], stops = (p.joint.length > 0) ? [from, -left, right, to] : [from, to];
			for(const far of stops) lay(p, far, false);
			return stops.length;
		});

		// Le cours d'eau de l'utilisateur est un volume du décor : il ne se redessine ici, un peu plus haut, que là où une autre eau le joint.
		// Même caché il se redessine, et `concede()` le montre avec son volume
		for(const [rank, { e, was }] of this.courses.entries()) {

			yield;

			const own = waters[rank], others = beside(waters.filter(other => other !== own), own.box, own.half + wider);

			if(others.length === 0) {
				continue;
			}

			const { half, line: path, before } = own, { start } = was, seed = was.seed ?? was.id ?? 0, drawn = was.path.map(q => G.add(was.p, q)), long = D.lengthOf(was.path), pace = this.s.decor.current({ ...was, flow: this.onto(D.lineOf(was)) }, was.path) * D.PACE;
			const line = landed(this.widths(yield* dense(path, others, half + 2 * margin, rank), [1, 1]), others, half + margin * 1.5), whole = [];
			// Un bout sans suite s'affine : lire lequel est long, et ne sert qu'à moins de POINT mètres de lui
			const lone = [line, [...line].reverse()].some(run => run[0].joint.length === 0 && run.some(p => Math.abs(p.run - run[0].run) < D.POINT && p.joint.length > 0));
			const share = lone ? D.share({ ends: yield* this.ends(e, drawn), reach: Math.min(D.POINT, long / 3) }, long) : () => 1;
			yield* MapScene.slices(line.length, 64, i => {
				const p = line[i], { nx, nn, own } = across(line, i), at = p.run - before, k = share(at), run = start + at;
				whole.push({ ...p, nx, nn, own, rank, run, k: 1, half: half * k, pace, under: 1, y: 0, rise: MapSceneLandscape.OVER, sides: [-1, 1].map(hand => D.shoreline(half, seed, run, hand).map(far => far * k)) });
			});

			for(const part of yield* cut(whole, p => p.joint.length > 0)) {
				yield* edge(part);
				yield* pour(part);
			}

		}

		// Un cours d'eau contourne la structure (`skirted()`), passe au pied des plantations du décor et sous ses chemins. Il s'arrête contre
		// ses bâtiments et ses autres tracés, sauf le cours d'eau de l'utilisateur : il y descend à sa hauteur et son eau s'y fond.
		// Un chemin de l'IGN qui n'a pas de pont passe sur une buse, et l'eau s'arrête à ses bords
		for(const [k, river] of this.rivers.entries()) {

			yield;

			// Un fossé a la berge de son eau : avec celle d'un ruisseau, il porterait plus de sable que d'eau et se lirait de loin comme un chemin
			const slim = Math.min(1, river.wide / MapSceneLandscape.STREAM);
			const { bed, wide, ends } = river, pace = this.current(river) * D.PACE, reach = (wide + margin) / 2, box = D.extent(bed);
			// Ce qui passe assez près de ce cours d'eau pour compter
			const streams = beside(ownStreams, box, 10).map(({ line }) => line), lakes = beside(pools, box, 0), tracks = beside(ownTracks, box, reach + Math.max(0, ...ownTracks.map(({ half }) => half)) + 3);
			const rank = traced.length + k, others = beside(waters.filter(other => other.rank !== rank), box, reach + wider);
			const passed = p => culverts.some(({ point, track, sine }) => G.length(G.sub(p, point)) < track / 2 / sine + 4);

			yield;

			// La berge et l'eau prennent la même hauteur de sol, celle de la plus large, sans quoi l'une couvrirait l'autre dans une pente
			const line = landed(this.widths(yield* dense(bed, others, wide / 2 + margin, rank, p => passed(p) ? 8 : 1), ends), others, reach + margin), whole = [];
			// Il entre un peu dans l'eau d'un étang, où sa berge s'arrête : `deep` est ce dont il y entre
			const drowned = p => Math.max(0, ...lakes.filter(({ line, box }) => farFrom(box, p) === 0 && G.inside(p, line)).map(({ line }) => nearest([line], p).L));
			yield* MapScene.slices(line.length, 64, i => {
				const p = line[i], { nx, nn, own } = across(line, i), half = wide / 2 * p.k, near = nearest(streams, p)?.L ?? 1e9, met = Math.max(0, Math.min(1, (reach + 5 - near) / 2));
				whole.push({
					...p, nx, nn, own, rank, near, deep: drowned(p), half, pace, under: Math.max(met, ...tracks.map(({ line, half }) => Math.min(1, (reach + half + 3 - nearest([line], p).L) / 2))), rise: MapSceneLandscape.OVER * met,
					y: Math.max(...[-1, 0, 1].map(k => this.g.height(p.x + nx * reach * k, p.n + nn * reach * k))), sides: [-1, 1].map(side => D.shoreline(half, k, p.run, side)).map(([water, bank]) => [water, water + (bank - water) * slim])
				});
			});

			const shown = p => p.deep <= 1.5 && (this.decor(p.x, p.n) > 1 || p.near < 5 || this.flows(p)) && this.inside(p.x, p.n)
				&& (this.lane(p.x, p.n) > .05 || bridges.some(bridge => G.length(G.sub(p, bridge.point)) < bridge.track / 2 / bridge.sine + 3));

			for(const part of yield* cut(whole, shown)) {
				yield;
				for(const dry of yield* cut(part, p => p.deep === 0)) yield* edge(dry);
				yield* pour(part);
			}

		}

		yield;

		const wg = new T.BufferGeometry(), idx = banks.concat(waves);
		wg.setAttribute('position', new T.Float32BufferAttribute(pos, 3));
		wg.setAttribute('normal', new T.Float32BufferAttribute(pos.map((_, k) => k % 3 === 1 ? 1 : 0), 3));
		wg.setAttribute('color', new T.Float32BufferAttribute(colors, 4));
		wg.setAttribute('flow', new T.Float32BufferAttribute(flow, 4));
		wg.setAttribute('lap', new T.Float32BufferAttribute(laps, 1));
		wg.setIndex(idx);
		// Les sommets que `concede()` reprend, écrits ici comme si tous les cours d'eau tracés se voyaient
		Object.assign(this, { shared, lap: wg.attributes.lap, gone: this.courses.map(() => false), stale: true });
		// L'eau et la berge du cours d'eau que l'utilisateur trace, sans RECEDE : l'une prolonge l'autre. L'ordre où elles se posent décide seul de
		// ce qui se voit : par leur hauteur, dans une pente, une berge couvrirait l'eau d'à côté
		const mat = new T.MeshToonMaterial({ vertexColors: true, transparent: true, depthWrite: false, gradientMap: this.s.decor.material.gradientMap });
		mat.onBeforeCompile = shader => {
			Object.assign(shader.uniforms, this.s.decor.clock, MapSceneArrival.uniforms(this));
			shader.vertexShader = 'attribute vec4 flow;\nattribute float lap;\nvarying vec4 vFlow;\nvarying float vLap;\nvarying vec2 vStream;\n' + shader.vertexShader.replace('#include <begin_vertex>', '#include <begin_vertex>\nvFlow = flow;\nvLap = lap;\nvStream = position.xz;');
			shader.fragmentShader = 'varying vec4 vFlow;\nvarying float vLap;\nvarying vec2 vStream;\n' + MapSceneArrival.GLSL + MapScene.HASH + D.WATER + D.veiled(T, shader.fragmentShader, 'vFlow.z >= 0.').replace('#include <color_fragment>', `#include <color_fragment>
	float waterPixel = max(fwidth(vFlow.x), fwidth(vFlow.y));
	diffuseColor.rgb = (vFlow.z < 0.) ? bankShade(diffuseColor.rgb, vec2(vFlow.x, sign(vFlow.y) * min(abs(vFlow.y), vLap - vFlow.z)), -vFlow.z, waterPixel) : waterShade(diffuseColor.rgb, vFlow.xy, vFlow.z, vFlow.w, waterPixel, ${D.SHEEN});
	// Deux eaux de même poids à égale distance de leurs milieux, une seule au bord de l'autre, et aucune berge dans l'eau d'une autre
	float mid = min(.99, abs(vFlow.y) / max(vFlow.z, .01));
	if(vFlow.z >= 0.) diffuseColor.a *= clamp((vLap - mid) / (1. - mid), 0., 1.);
	else if(vLap < -${2 * D.LAP}) discard;
	if(pTide.x < pTide.z) diffuseColor.a *= pArrived(vStream, pTide.x);`);
		};
		mat.customProgramCacheKey = () => 'map-scene-landscape-water';
		this.break?.trim(mat);
		const water = new T.Mesh(wg, mat);
		water.receiveShadow = true;
		this.group.add(water);
		this.disposables.push(wg, mat);
		this.still = idx.length / 3;

		// Un pont et une buse portent une ombre sur l'eau, une bande posée au sol non
		const decor = this.s.decor, spans = [];

		for(const bridge of bridges) {
			yield;
			spans.push(decor.raise([bridge]));
		}

		yield;
		if(culverts.length > 0) spans.push(this.headwalls(culverts));

		for(const [pieces, cast] of [[spans, true], [yield* this.laps(), false]]) {

			if(pieces.length === 0) {
				continue;
			}

			const geometry = decor.addons.mergeGeometries(pieces), mesh = new T.Mesh(geometry, cast ? decor.material : this.break?.cut(decor.material) ?? decor.material);
			pieces.forEach(piece => piece.dispose());
			mesh.castShadow = cast;
			mesh.receiveShadow = true;
			mesh.customDepthMaterial = decor.depthMaterial;
			this.group.add(mesh);
			this.arrival?.hold(mesh);
			this.disposables.push(geometry);
			this.still += (geometry.index ?? geometry.attributes.position).count / 3;

		}

	}

	// Le tracé de l'utilisateur est un volume au-dessus du sol, arrondi et bordé à ses bouts : là où une route de l'IGN le touche, ou un
	// chemin de l'IGN son chemin, une bande de la chaussée passe par-dessus ce bord, sans quoi il barrerait le passage
	*laps() {

		const T = this.T, D = MapSceneDecor, G = ScenePlanGeometry, { nearest, farFrom, beside } = MapSceneLandscape, pieces = [];
		const trails = this.trails.map(trail => ({ trail, box: D.extent(trail.line) })), traces = new Map(this.elements.map(e => [e, e.trace && D.extent(e.trace)]));

		for(const e of this.elements.filter(e => e.trace !== null && D.WALKED.includes(e.kit))) for(const { trail, box } of trails) {

			if(trail.kind !== 'route' && e.kit !== 'chemin') {
				continue;
			}

			// L'amorce qui part du bout de ce tracé en couvre l'arrondi, un chemin qui le croise toute sa largeur. Les bords d'un chemin
			// s'usent dans l'herbe, et la bande s'arrête à ce qu'il en reste
			const [[margin]] = D.KITS[e.kit].layers, half = trail.wide / 2 - ((trail.kind === 'chemin') ? .2 : 0), own = (e.wide ?? D.KITS[e.kit].wide) / 2, [p] = trail.line;
			const leads = trail.id >= this.roads.length && [e.trace[0], e.trace.at(-1)].includes(p), reach = own + margin / 2 + (leads ? .1 : half + .3), near = traces.get(e);

			if(beside([{ box }], near, reach).length === 0) {
				continue;
			}

			yield;

			// Un bout qui a son amorce est déjà couvert par elle
			const led = this.trails.filter(other => other !== trail && other.id >= this.roads.length).map(({ line }) => line[0]);
			const covers = q => { if(farFrom(near, q) >= reach) return false; const { q: at, L } = nearest([e.trace], q); return L < reach && led.every(end => G.length(G.sub(end, at)) > .05); };
			// Au-dessus du marquage d'une route, qui s'interrompt dans le carrefour
			const lift = ((e.kit === 'route') ? D.ROAD_MARK : D.KITS[trail.kind].layers.at(-1)[1]) + .02;
			const paint = new T.Color(D.KITS[trail.kind].layers.at(-1)[2]), others = beside(trails, box, half + margin + 3.3 + 6).map(({ trail }) => trail).filter(other => other !== trail && other.kind === trail.kind);
			let run = [];

			// Un tronçon loin du tracé n'a aucun point à couvrir : son bout suffit
			const path = trail.line.flatMap((q, i, line) => (i === 0 || beside([{ box: D.extent([line[i - 1], q]) }], near, reach).length === 0) ? [q] : D.cut([line[i - 1], q], .4).slice(1));

			for(const q of [...path, null]) {

				if(q !== null && covers(q)) {
					run.push(q);
					continue;
				}

				if(run.length > 0) {

					// La bande finit au premier point au-delà du bord
					if(q !== null) run.push(q);
					if(run.length === 1) continue;

					const pos = run.flatMap((q, i) => {
						const t = G.norm(G.sub(run[Math.min(run.length - 1, i + 1)], run[Math.max(0, i - 1)]));
						return [-1, 1].flatMap(side => {
							// À l'approche d'un carrefour, la chaussée s'évase (`pBlend()`), et la bande la suit jusqu'au bout du bord qu'elle couvre
							const at = wide => ({ x: q.x - t.n * side * wide, n: q.n + t.x * side * wide });
							let wide = half;
							while(leads && wide < half + margin / 2 && MapSceneLandscape.flared(wide - half + .1, Math.min(...others.map(other => nearest([other.line], at(wide + .1)).L - other.wide / 2)))) wide += .1;
							const { x, n } = at(wide);
							return [x, this.g.height(x, n) + lift, -n];
						});
					});

					const piece = new T.BufferGeometry(), count = pos.length / 3;
					piece.setAttribute('position', new T.Float32BufferAttribute(pos, 3));
					piece.setAttribute('normal', new T.Float32BufferAttribute(pos.map((_, k) => (k % 3 === 1) ? 1 : 0), 3));
					piece.setAttribute('color', new T.Float32BufferAttribute(Array.from({ length: count }, () => [paint.r, paint.g, paint.b]).flat(), 3));
					piece.setIndex(run.slice(1).flatMap((_, i) => [2 * i, 2 * i + 2, 2 * i + 1, 2 * i + 1, 2 * i + 2, 2 * i + 3]));
					pieces.push(this.s.decor.mark(piece, (trail.kind === 'chemin') ? D.SEASON_PATH : 0));

				}

				run = [];

			}

		}

		return pieces;

	}

	// Vrai où l'évasement d'un carrefour couvre un point à `a` et à `b` mètres du bord de ses deux chemins (`pBlend()`)
	static flared(a, b) {
		const h = Math.max(3 - Math.abs(a - b), 0);
		return Math.min(a, b) - h * h / 12 < 0;
	}

	// Les chemins et les cours d'eau d'où viennent les ponts et les buses, comme le décor lit ses éléments. Le décor pose lui-même les ponts
	// des chemins de l'utilisateur sur ses propres cours d'eau. Chaque chemin vient avec les eaux dont la boite touche la sienne
	passages() {

		const D = MapSceneDecor, p = { x: 0, n: 0 }, boxed = e => ({ e, box: D.extent(e.path.map(q => ScenePlanGeometry.add(e.p, q))) }), shown = (this.s.decor.elements ?? []).filter(e => e.path !== undefined && this.s.decor.shows(e));
		const rivers = this.rivers.map(river => ({ p, path: river.bed, wide: river.wide, ditch: river.kind === 'fosse', def: D.KITS['cours-eau'], flow: this.current(river) }));
		// Une route de l'IGN est peinte dans le sol : le pont en prend la chaussée seule, et son accotement finit contre les parapets
		const painted = kit => ({ ...kit, layers: kit.layers.map(([, height, color]) => [0, height, color]) });

		return [
			{ walked: this.trails.filter(trail => trail.id < this.roads.length).map(({ line, wide, kind }) => ({ p, path: line, wide, narrow: kind === 'sentier', painted: true, def: painted(D.KITS[kind] ?? D.KITS.chemin) })), streams: rivers.concat(shown.filter(e => e.kit === 'cours-eau')) },
			{ walked: shown.filter(e => D.WALKED.includes(e.kit)), streams: rivers }
		].flatMap(({ walked, streams }) => {
			const waters = streams.map(boxed);
			return walked.map(boxed).map(({ e, box }) => ({ walked: e, streams: MapSceneLandscape.beside(waters, box, 0).map(({ e }) => e) }));
		}).filter(({ streams }) => streams.length > 0);

	}

	// Les ponts où un chemin croise un cours d'eau de l'IGN, ou un chemin de l'IGN celui de l'utilisateur, par la règle et le modèle du
	// décor. Un fossé passe en buse
	*span() {

		const { ramps } = this.s.decor.bridgeCuts(), bridges = [];

		for(const { walked, streams } of this.passages()) {
			yield;
			const waters = streams.filter(stream => stream.ditch !== true);
			if(walked.narrow !== true && waters.length > 0) bridges.push(...MapSceneDecor.crossings([walked], waters, ramps));
		}

		return bridges.filter(({ point }) => this.fringe(point.x, point.n) === 1);

	}

	// Les passages qui n'ont pas la place d'un pont, ou n'en demandent pas
	culverts(bridges) {

		const { CULVERT } = MapSceneLandscape, D = MapSceneDecor, G = ScenePlanGeometry, line = e => e.path.map(q => G.add(e.p, q));

		return this.passages().flatMap(({ walked, streams }) => D.meetings([line(walked)], streams.map(line))[0].found.map(({ point, axis, flow, sine, other }) => ({
			point, axis, flow, sine, sides: [-1, 1], water: streams[other].wide ?? D.KITS['cours-eau'].wide,
			track: (walked.wide ?? walked.def.wide) + walked.def.layers[0][0]
		}))).filter(({ point, sine }, k, all) => sine > CULVERT.sine && this.fringe(point.x, point.n) === 1
			&& bridges.every(bridge => G.length(G.sub(bridge.point, point)) > bridge.length / 2 + 1)
			&& all.slice(0, k).every(before => G.length(G.sub(before.point, point)) > 1)).concat(this.rivers.flatMap(({ drains }) => drains));

	}

	// Les murets d'une buse, un de chaque côté du chemin où l'eau se voit, en trois pierres
	headwalls(culverts) {

		const T = this.T, { pale, dark, thick, high, over } = MapSceneLandscape.CULVERT;

		const walls = culverts.map(({ point, axis, flow, sine, water, track, sides }) => {

			// Au bord du chemin, l'eau s'est décalée le long de lui d'autant que l'angle est fermé, comme sous un pont (`raise()`)
			const slant = (axis.x * flow.x + axis.n * flow.n) / (flow.x * axis.n - flow.n * axis.x), half = water / 2 / sine + over, parts = [];

			for(const side of sides) {
				const z = side * (track / 2 + thick / 2 + .05), x = z * slant;
				for(const [from, to, top, color] of [[-half, -half * .42, high * .72, dark], [-half * .42, half * .42, high, pale], [half * .42, half, high * .72, dark]]) {
					parts.push([color, this.box(x + from, -.3, z - thick / 2, x + to, top, z + thick / 2, true)]);
				}
			}

			return this.soup(parts).applyMatrix4(new T.Matrix4().makeRotationY(Math.atan2(axis.n, axis.x)).setPosition(point.x, this.g.height(point.x, point.n), -point.n));

		});

		const geometry = this.s.decor.addons.mergeGeometries(walls);
		walls.forEach(wall => wall.dispose());
		geometry.userData = { fruits: [] };

		return this.s.decor.mark(geometry, 0);

	}

	// La place d'un sommet dans celles `met` des autres eaux qu'il rencontre, 2 hors d'elles, sans celles de rang `gone`
	static least(met, gone = []) {
		return met.reduce((least, { rank, lap }) => gone[rank] ? least : Math.min(least, lap), 2);
	}

	// Un cours d'eau tracé que le décor ne montre plus tel que le paysage l'a lu (caché, en ruines, déplacé, retiré ou refusé) emporte l'eau
	// redessinée pour lui, et celle des autres redevient entière où elle lui cédait la place. Il la retrouve quand il se montre de nouveau
	concede() {

		const { decor } = this.s, seen = new Set(decor.elements.filter(e => e.kit === 'cours-eau' && decor.shows(e) && e.bad === null).map(e => this.shape(e))), gone = this.courses.map(({ shape }) => seen.has(shape) === false);

		this.stale = false;

		if(gone.every((away, rank) => away === this.gone[rank])) {
			return;
		}

		this.gone = gone;

		// Si loin dans une autre eau, une eau n'a plus d'opacité et une berge ne se dessine pas
		for(const { i, rank, met } of this.shared) this.lap.array[i] = gone[rank] ? -1e3 : MapSceneLandscape.least(met, gone);
		this.lap.needsUpdate = true;

	}

	// Où `p` se trouve dans une eau, d'après sa ligne proche `there` : sa place en travers, de 0 au milieu à 1 au plus rentré de ses bords, les
	// mètres qui le séparent de son bord, et ceux dont il passe un bout tout proche, négatifs dedans
	static within(p, { line, there, half }) {

		const D = MapSceneDecor, G = ScenePlanGeometry, { q, L, to } = MapSceneLandscape.nearest([there], p), wide = half * there[to].k;
		const out = [[line[0], line[1]], [line.at(-1), line.at(-2)]].reduce((most, [tip, before]) => (G.length(G.sub(tip, q)) < 5) ? Math.max(most, G.dot(G.sub(p, tip), G.norm(G.sub(tip, before)))) : most, -1e3);

		return { place: L / (wide - D.LAP * Math.min(1, wide)), gap: Math.max(L - wide, out), out };

	}

	// Vrai où l'eau passe malgré le décor : au pied d'une plantation, dans un cours d'eau tracé ou sous un chemin
	flows(p) {
		const { nearest } = MapSceneLandscape;
		return this.elements.every(e => {
			if(this.dams(e) === false) return true;
			if(e.trace) return nearest([e.trace], p).L > (e.wide ?? 2) / 2 + 2;
			if(e.ring) return ScenePlanGeometry.inside(p, e.ring) === false && nearest([[...e.ring, e.ring[0]]], p).L > 1;
			return Math.hypot(e.p.x - p.x, e.p.n - p.n) > 10;
		});
	}

	// Vrai pour un élément du décor que l'eau ne passe pas : tout, sauf un arbre ou un massif, un autre cours d'eau et un chemin. Une haie l'arrête
	dams(e) {
		const kit = MapSceneDecor.KITS[e.kit];
		if(e.trace) return kit?.water !== true && MapSceneDecor.WALKED.includes(e.kit) === false;
		return Boolean(e.ring) || kit?.family !== 'tree' || Boolean(e.building);
	}

	// Un tracé dont chaque point porte la distance parcourue `run` et la part `k` de la largeur, de celle de son bout (`taper()`) à la
	// largeur entière, sur TAPER mètres ou sur toute sa longueur s'il est plus court
	widths(line, ends) {
		const G = ScenePlanGeometry, run = [0];
		for(let i = 1; i < line.length; i++) run.push(run[i - 1] + G.length(G.sub(line[i], line[i - 1])));
		const reach = Math.max(1e-6, Math.min(MapSceneLandscape.TAPER, run.at(-1)));
		const ease = (end, d) => { const t = Math.min(1, d / reach); return end + (1 - end) * t * t * (3 - 2 * t); };
		return line.map((p, i) => ({ ...p, run: run[i], k: ease(ends[0], run[i]) * ease(ends[1], run.at(-1) - run[i]) }));
	}

	// --- Les modèles légers. Les verts du produit, des facettes franches, peu de triangles

	soup(parts) {
		const T = this.T, p = [], c = [];
		const col = new T.Color();
		for(const [color, tris] of parts) { for(const t of tris) for(const v of t) { p.push(...v); col.set(color); c.push(col.r, col.g, col.b); } }
		const g = new T.BufferGeometry(); g.setAttribute('position', new T.Float32BufferAttribute(p, 3)); g.setAttribute('color', new T.Float32BufferAttribute(c, 3)); g.computeVertexNormals(); g.userData = { fruits: [], trees: [], root: null }; return g;
	}
	box(x0, y0, z0, x1, y1, z1, open = false) {
		const v = [[x0, y0, z0], [x1, y0, z0], [x1, y0, z1], [x0, y0, z1], [x0, y1, z0], [x1, y1, z0], [x1, y1, z1], [x0, y1, z1]], q = (a, b, c, d) => [[v[a], v[b], v[c]], [v[a], v[c], v[d]]];
		return [...q(4, 7, 6, 5), ...q(0, 4, 5, 1), ...q(1, 5, 6, 2), ...q(2, 6, 7, 3), ...q(3, 7, 4, 0), ...(open ? [] : q(0, 1, 2, 3))];
	}
	blob(x, y, z, rx, ry, seed, detail = 0) {
		const g = new this.T.IcosahedronGeometry(1, detail), a = g.attributes.position, out = [], r = MapSceneCrops.random(seed), jit = new Map();
		const v = i => { const k = [a.getX(i), a.getY(i), a.getZ(i)], id = k.map(q => q.toFixed(2)).join(); if(!jit.has(id)) jit.set(id, .84 + r() * .32); const j = jit.get(id); return [x + k[0] * rx * j, y + k[1] * ry * j, z + k[2] * rx * j]; };
		for(let i = 0; i < a.count; i += 3) out.push([v(i), v(i + 1), v(i + 2)]);
		g.dispose();
		return out;
	}
	// Un houppier ou un buisson : ses masses en trois tons, l'ombre dessous et la lumière dessus, sans les facettes qu'une autre masse ou
	// la terre cache, et des bouquets de feuilles qui rompent le contour. D'une seule teinte et d'un contour franc, une masse à vingt
	// facettes se lit comme un rocher
	leafage(blobs, [low, mid, lit], tufts, seed, size = 1) {
		const r = MapSceneCrops.random(seed), parts = [[low, []], [mid, []], [lit, []]], sprigs = [];
		const within = ([x, y, z], b) => ((x - b[0]) / b[3]) ** 2 + ((y - b[1]) / b[4]) ** 2 + ((z - b[2]) / b[3]) ** 2 < .7;
		blobs.forEach((b, i) => {
			for(const t of this.blob(...b, seed + i)) {
				if(t.every(v => v[1] < .1) || blobs.some((o, k) => k !== i && t.every(v => within(v, o)))) continue;
				const up = ((t[0][1] + t[1][1] + t[2][1]) / 3 - b[1]) / b[4];
				parts[(up < -.25) ? 0 : (up + r() * .5 < .55) ? 1 : 2][1].push(t);
			}
		});
		for(let i = 0; i < tufts; i++) {
			const b = blobs[i % blobs.length], v = -.35 + 1.25 * (i + .5) / tufts, t = i * 2.39996 + r(), c = Math.sqrt(1 - v * v), w = size * (.2 + r() * .14), k = 1.12 + r() * .16;
			const X = Math.cos(t) * c, Z = Math.sin(t) * c, foot = [b[0] + X * b[3] * .8, b[1] + v * b[4] * .8, b[2] + Z * b[3] * .8];
			sprigs.push([v > .25 ? lit : mid, [[[foot[0] - Math.sin(t) * w, foot[1], foot[2] + Math.cos(t) * w], [b[0] + X * b[3] * k, b[1] + v * b[4] * k + size * .3, b[2] + Z * b[3] * k], [foot[0] + Math.sin(t) * w, foot[1], foot[2] - Math.cos(t) * w]]]]);
		}
		return [...parts.filter(([, faces]) => faces.length > 0), ...sprigs];
	}
	// Une branche, prisme à trois faces de `a` à `b`, qui s'affine de r0 à r1
	limb(a, b, r0, r1) {
		const d = [b[0] - a[0], b[1] - a[1], b[2] - a[2]], L = Math.hypot(...d), u = d.map(v => v / L);
		const s = Math.abs(u[1]) < .9 ? [0, 1, 0] : [1, 0, 0];
		const e1 = [u[1] * s[2] - u[2] * s[1], u[2] * s[0] - u[0] * s[2], u[0] * s[1] - u[1] * s[0]], m = Math.hypot(...e1), p = e1.map(v => v / m);
		const q = [u[1] * p[2] - u[2] * p[1], u[2] * p[0] - u[0] * p[2], u[0] * p[1] - u[1] * p[0]];
		const ring = (c, r) => [0, 1, 2].map(k => { const t = k * 2.0944; return [0, 1, 2].map(i => c[i] + (p[i] * Math.cos(t) + q[i] * Math.sin(t)) * r); });
		const A = ring(a, r0), B = ring(b, r1), out = [];
		for(let k = 0; k < 3; k++) { const j = (k + 1) % 3; out.push([A[k], A[j], B[k]], [A[j], B[j], B[k]]); }
		return out;
	}
	trunk(r, h, x = 0, z = 0) { const out = [], p = k => [x + Math.cos(k * 2.0944) * r, z + Math.sin(k * 2.0944) * r]; for(let k = 0; k < 3; k++) { const a = p(k), b = p(k + 1); out.push([[a[0], -.6, a[1]], [a[0] * .7, h, a[1] * .7], [b[0], -.6, b[1]]], [[b[0], -.6, b[1]], [a[0] * .7, h, a[1] * .7], [b[0] * .7, h, b[1] * .7]]); } return out; }

	*models() {

		const D = this.s.decor, T = this.T, leaf = MapSceneDecor.SEASON_LEAF, mark = (g, kind) => Object.assign(D.mark(g, kind, 0, 7), { sheds: kind !== 0 });
		const base = slug => mark(D.base(slug, 0, false).clone(), leaf);
		// L'arbre du décor sans le bois que son houppier contient : la ramure de l'hiver est un modèle à part, et ces branches, à la taille
		// d'un arbre de bois, perceraient les feuilles
		const full = slug => {
			const g = base(slug), season = g.attributes.season, y = g.attributes.position, tall = i => Math.min(y.getY(i), y.getY(i + 1), y.getY(i + 2)), leaves = [], kept = [];
			for(let i = 0; i < y.count; i += 3) if(season.getX(i) === leaf) leaves.push(tall(i));
			const foot = Math.min(...leaves) + .25 * (Math.max(...leaves) - Math.min(...leaves));
			for(let i = 0; i < y.count; i += 3) if(season.getX(i) !== 0 || tall(i) < foot) kept.push(i, i + 1, i + 2);
			for(const [name, { array, itemSize: size }] of Object.entries(g.attributes)) {
				const values = new Float32Array(kept.length * size);
				kept.forEach((i, at) => { for(let k = 0; k < size; k++) values[at * size + k] = array[i * size + k]; });
				g.setAttribute(name, new T.BufferAttribute(values, size));
			}
			return g;
		};
		const light = (seed, tones, shape, trunk = this.trunk(.3, 3), bark = '#6f4b32') => mark(this.soup([[bark, trunk], ...this.leafage(shape, tones, 6, seed)]), leaf);
		const round = [[0, 5.4, 0, 3, 2.7], [1.9, 4.2, 1.1, 2.1, 1.7], [-1.6, 4, -1.4, 2.2, 1.8]], tallr = [[0, 6, 0, 2.3, 3.3], [1.1, 4, .9, 1.8, 1.8]];
		this.material = this.receded(D.material);
		// Le vent les penche comme ceux du décor (`MapSceneDecor.make()`) : un arbre depuis ses premières feuilles, un buisson et un fourré
		// depuis le sol, `nu` depuis ses premières branches. Les autres arbres nus attendent le penchant de leurs feuilles, posé plus bas. Un
		// cep, palissé, reste droit
		const lean = (geometry, { family, foot = (family === 'tree') ? D.crownFoot(geometry) : null, top = geometry.boundingBox.max.y }) => {
			if(foot === null) return;
			geometry.setAttribute('sway', new T.BufferAttribute(new Float32Array(geometry.attributes.position.count), 1));
			if(foot < Infinity) D.sway(geometry, foot, top, geometry.sheds !== false);
		};
		const K = (name, geometry, options = {}) => { const material = options.material ?? this.material; geometry.computeBoundingBox(); lean(geometry, options); this.kinds.push(this[name] = { name, geometry, material, high: geometry.boundingBox.max.y, tri: (geometry.index ? geometry.index.count : geometry.attributes.position.count) / 3, items: [], min: 0, max: 1e9, family: null, attributes: geometry.sheds ? { pLate: ({ late }) => [late, 0, 0, 0] } : {}, ...options }); this.disposables.push(geometry); return this[name]; };

		// Le feuillu léger et le modèle du produit, l'un ou l'autre selon le recul, comme la masse et le fourré à `close` pixels par mètre.
		const far = 11, close = 5, wood = 2, tree = { family: 'tree', wide: 1.9 }, late = { ...tree, leafy: true };
		// La matière des houppiers nus, qui penchent avec les autres, et des bâtiments, qui n'ont pas de `sway`
		const plainMat = this.recede(new T.MeshToonMaterial({ vertexColors: true, gradientMap: D.material.gradientMap, side: T.DoubleSide }));
		if(this.s.still === false) this.s.ambience.lean(D, this.s.wind, plainMat);
		this.disposables.push(plainMat);
		// Un arbre nu : un tronc, cinq branches et la ramure en brins jusqu'au contour du houppier, qui se lit encore de loin. Il se pose
		// au pied de l'arbre en feuilles et n'apparait qu'à la chute : en été, aucune branche ne perce un houppier. D'une vue d'ensemble, `light`
		// garde un brin sur cinq, plus large : tant qu'un bois perd ses feuilles, il se dessine deux fois
		const bare = { family: 'tree', echo: true, bare: true, material: plainMat };
		const brush = (seed, high, y, R, H, twigs, bark = '#6b5443', light = false) => {
			const q = MapSceneCrops.random(seed), limbs = [], fine = [];
			const tip = (i, n, k) => { const v = 1 - 1.45 * (i + .5) / n, t = i * 2.39996 + q() * .5, c = Math.sqrt(1 - v * v); return [Math.cos(t) * c * R * k, y + v * H * k, Math.sin(t) * c * R * k]; };
			for(let i = 0; i < 5; i++) limbs.push(...this.limb([0, high * (.7 + .06 * i), 0], tip(i, 5, .72), .15, .05).slice(0, light ? 1 : 6));
			for(let i = 0; i < twigs; i++) {
				const b = tip(i, twigs, .86 + q() * .24), k = .3 + q() * .25, a = [b[0] * k, Math.max(high * .8, y + (b[1] - y) * k - .7), b[2] * k], t = q() * 6.28, w = (.1 + q() * .06) * (light ? 4.7 : 1);
				fine.push([[a[0] - Math.cos(t) * w, a[1], a[2] - Math.sin(t) * w], [a[0] + Math.cos(t) * w, a[1], a[2] + Math.sin(t) * w], b]);
			}
			return this.soup([[bark, this.trunk(.3, high)], ['#6b5443', limbs], ['#826a57', fine.filter((_, i) => i % 2 === 0)], ['#947b64', fine.filter((_, i) => i % 2 === 1)]]);
		};
		yield;
		K('nu', brush(131, 3, 5.1, 3, 2.7, 46), { ...bare, foot: 2.1 });
		yield;
		// Le bouleau garde son écorce claire toute l'année
		K('nubouleau', brush(131, 3, 5.1, 3, 2.7, 46, '#e9e4d6'), bare);
		K('nuhaut', brush(137, 3, 5.8, 2.4, 3.3, 46), bare);
		yield;
		K('numasse', brush(139, 3.4, 6.2, 4.2, 3.5, 14, undefined, true), { ...bare, wide: 1.7, max: wood, twin: ['numasse1', 1] });
		K('numasse1', brush(139, 3.4, 6.2, 4.2, 3.5, 66), { ...bare, min: wood });
		yield;
		K('chene0', light(11, ['#2b6a28', '#3f8a2c', '#60a634'], round), { ...late, max: far, nude: 'nu', twin: ['chene1', .86] }); yield; K('chene1', full('chene'), { ...late, echo: true, min: far });
		yield;
		K('hetre0', light(31, ['#38802d', '#539e30', '#79b83a'], tallr), { ...late, max: far, nude: 'nuhaut', twin: ['hetre1', 1.55] }); yield; K('hetre1', full('arbre'), { ...late, echo: true, min: far });
		yield;
		K('charme0', light(57, ['#4a8a30', '#6cac38', '#95c54c'], round, this.trunk(.3, 3), '#e9e4d6'), { ...late, max: far, nude: 'nubouleau', twin: ['charme1', 1.5] }); yield; K('charme1', full('bouleau'), { ...late, echo: true, min: far });
		yield;
		K('saule0', light(77, ['#769a5c', '#90b26c', '#b0ca8a'], [[0, 4.4, 0, 3, 2.6], [1.3, 3.2, 1.2, 1.9, 2.1]]), { ...late, max: far, nude: 'nu', twin: ['saule1', 1.35] }); yield; K('saule1', full('saule'), { ...late, echo: true, min: far });
		yield;
		K('peuplier', base('arbre.peuplier'), tree);
		K('sapin', mark(D.base('arbre.sapin', 0, false).clone(), 0), tree);
		K('fruitier0', light(91, ['#5a943a', '#74aa44', '#90bd52'], [[0, 3.6, 0, 2.3, 1.7], [1, 3, .7, 1.4, 1.1]], [...this.trunk(.3, 2.6), ...[[1.7, 4.3, .4], [-1.5, 4.2, 1], [-.3, 4.6, -1.5], [.5, 5, .3]].flatMap(t => this.limb([0, 2, 0], t, .14, .05))]), { ...tree, max: far, twin: ['fruitier1', 1] }); K('fruitier1', base('fruitier'), { ...tree, echo: true, min: far });
		yield;
		// Le cœur d'un bois : une masse de feuillage de la largeur d'un arbre du décor
		const heart = ['#2c6b26', '#458f2b', '#6aac33'];
		K('masse', mark(this.soup([['#6f4b32', this.trunk(.3, 3)], ...this.leafage([[0, 6, 0, 4.3, 3.6], [2, 6.8, 1.3, 2.8, 2.6]], heart, 0, 101)]), leaf), { ...late, wide: 2.5, max: close, nude: 'numasse', twin: ['masse1', 1] });
		yield;
		K('masse1', mark(this.soup([['#6f4b32', this.trunk(.3, 3)], ...this.leafage([[0, 6.6, 0, 3.3, 3], [2.4, 5.8, 1.6, 2.5, 2.2], [-2.3, 5.6, 1.3, 2.4, 2.1], [.3, 5.5, -2.6, 2.5, 2.2]], heart, 8, 101, 1.6)]), leaf), { ...late, echo: true, min: close });
		// De loin et nus, le hêtre, le charme et la masse penchent comme leur modèle de près : ils sauteraient sinon d'un modèle à l'autre, et
		// leurs branches sortiraient des feuilles à la chute. Le saule le fait de loin seulement, `nu` servant aussi au chêne. Le chêne, qui
		// s'écarterait de `nu`, et le fruitier, dont le tronc bougerait, gardent un penchant par modèle
		for(const kind of [this.hetre0, this.charme0, this.saule0, this.masse]) {
			const [name, size] = kind.twin, near = this[name], foot = D.crownFoot(near.geometry) * size, nude = this[kind.nude];
			for(const { geometry } of [kind, nude, this[nude.twin?.[0]]].filter(form => form && form !== this.nu)) D.sway(geometry, foot, near.high * size, true);
		}
		yield;
		const cone = (x, z, R, h, y = 1) => Array.from({ length: 5 }, (_, k) => { const p = t => [x + Math.cos(t * 1.2566) * R, y, z + Math.sin(t * 1.2566) * R]; return [p(k + 1), p(k), [x, h, z]]; });
		K('massesapin', mark(this.soup([['#4c7f4d', [...cone(0, 0, 3.4, 12), ...cone(3, 1.6, 2.6, 9)]], ['#5b8d56', cone(-1.8, 2.8, 2.6, 10)]]), 0), { ...tree, wide: 2.8 });

		// Les haies : des feuillages variés, de taille et de teinte tirées, pour ne pas lire un chapelet de boules. Leurs masses basses
		// s'enfoncent dans le sol, où elles sont encore larges : sans tige ni jour dessous, le buisson tient à la terre
		const shrub = { family: 'shrub', wide: 1, foot: 0, top: MapSceneDecor.HEDGE_TALL };
		// Le fourré, large et bas, dont on fait les haies et les massifs : l'un garde ses feuilles l'hiver, ronce ou lierre, l'autre les perd
		const bramble = ['#2c6b26', '#459129', '#6cae30'], thorn = ['#3a7d28', '#5ba32c', '#86c03a'];
		const thicket = (tones, seed) => this.soup(this.leafage([[0, 2.2, 0, 1.4, 1.05], [-1.35, .4, .5, 1.3, 1.8], [1.3, .45, -.6, 1.35, 1.95], [.5, .35, 1.2, 1.2, 1.65], [-.4, .4, -1.3, 1.2, 1.7]], tones, 10, seed));
		const clump = (tones, seed) => this.soup(this.leafage([[-.5, 1.3, .2, 2.2, 1.6], [1.2, 1.6, -.4, 1.6, 1.7]], tones, 0, seed));
		K('fourre', mark(clump(bramble, 141), 0), { ...shrub, wide: 1.8, max: close, twin: ['fourre1', 1] });
		yield;
		K('fourre1', mark(thicket(bramble, 141), 0), { ...shrub, echo: true, min: close });
		K('fourrecaduc', mark(clump(thorn, 151), leaf), { ...shrub, wide: 1.8, leafy: true, max: close, nude: 'fourrenu', twin: ['fourrecaduc1', 1] });
		K('fourrecaduc1', mark(thicket(thorn, 151), leaf), { ...shrub, leafy: true, echo: true, min: close });
		yield;
		const canes = light => { const q = MapSceneCrops.random(157); return this.soup(['#7d6552', '#8f7763'].map(color => [color, Array.from({ length: 17 }, () => { const t = q() * 6.28, d = q() * 1.3, l = 1 + q() * .9, x = Math.cos(t) * d, z = Math.sin(t) * d, w = light ? .2 : .1; return [[x - w, -.1, z + w], [x + w, -.1, z - w], [x + Math.cos(t) * l, 1.5 + q() * 1.3, z + Math.sin(t) * l]]; }).filter((_, i) => light === false || i % 2 === 0)])); };
		K('fourrenu', canes(true), { ...shrub, echo: true, bare: true, material: plainMat, max: wood, twin: ['fourrenu1', 1] });
		K('fourrenu1', canes(false), { ...shrub, echo: true, bare: true, material: plainMat, min: wood });
		K('buisson', mark(D.base('buisson', 0, false).clone(), 0), shrub);
		K('taillis', mark(this.soup(this.leafage([[0, .4, 0, 1.3, 1.5], [1, .3, .5, .85, 1.1]], ['#3a7d28', '#5ba32c', '#84bd3a'], 6, 5, .6)), leaf), { ...shrub, leafy: true });
		K('epine', mark(this.soup(this.leafage([[0, .5, 0, 1.35, 1.7], [.35, 1.5, .3, 1, .9]], ['#64994a', '#e6ddc4', '#f5eddc'], 6, 15, .6)), 0), shrub);
		K('epineverte', mark(this.soup(this.leafage([[0, .5, 0, 1.35, 1.7], [.35, 1.5, .3, 1, .9]], ['#3a7d28', '#5a9f2e', '#82ba3a'], 6, 15, .6)), leaf), { ...shrub, echo: true });
		K('cep', mark(this.soup([['#7a5a3a', this.box(-.05, -.2, -.05, .05, .9, .05, true)], ['#6f9f48', this.blob(0, 1, 0, .55, .35, 33)]]), leaf), { family: 'shrub', min: 4 });
		K('botte', mark(this.soup([['#d9bd6c', Array.from({ length: 9 }, (_, k) => { const a = k / 9 * 6.2832, b = (k + 1) / 9 * 6.2832, p = (t, z) => [Math.cos(t) * .95, .92 + Math.sin(t) * .95, z]; return [[p(a, .8), p(a, -.8), p(b, -.8)], [p(a, .8), p(b, -.8), p(b, .8)]]; }).flat()], ['#efd894', Array.from({ length: 9 }, (_, k) => { const a = k / 9 * 6.2832, b = (k + 1) / 9 * 6.2832, p = (t, z) => [Math.cos(t) * .95, .92 + Math.sin(t) * .95, z]; return [[[0, .92, .8], p(a, .8), p(b, .8)], [[0, .92, -.8], p(b, -.8), p(a, -.8)]]; }).flat()]]), 0), { family: 'bale' });
		yield;

		this.hamlet = new MapSceneHamlet(this);
		this.hamlet.models(K, plainMat);
		yield;

		// L'herbe, les fleurs et les roseaux plient dans le sens de la rafale, ramené dans le repère de chaque touffe, qui est tournée au hasard
		const [gx, gz] = MapSceneAmbience.GUST_DIRECTION;
		const sway = new T.MeshToonMaterial({ vertexColors: true, gradientMap: D.material.gradientMap, side: T.DoubleSide }), time = this.time;
		sway.onBeforeCompile = shader => { shader.uniforms.pTime = time; shader.vertexShader = 'uniform float pTime;\n' + shader.vertexShader.replace('#include <begin_vertex>', `#include <begin_vertex>
	vec3 root = (instanceMatrix * vec4(0., 0., 0., 1.)).xyz; float gu = dot(root.xz, vec2(${gx}, ${gz}));
	float w = .10 + .30 * pow(sin(gu * .42 - pTime * 1.5) * .5 + .5, 4.);
	vec3 bend = normalize(transpose(mat3(instanceMatrix)) * vec3(${gx}, 0., ${gz}));
	float along = position.y * w * (.7 + .3 * sin(pTime * 2.3 + root.x)), across = position.y * w * .35 * sin(pTime * 1.9 + root.z);
	transformed.x += bend.x * along - bend.z * across; transformed.z += bend.z * along + bend.x * across;`); };
		sway.customProgramCacheKey = () => 'landscape-sway';
		this.recede(sway);
		this.disposables.push(sway);
		const blades = (n, h, lean, w, a, b, seed) => { const r = MapSceneCrops.random(seed), out = []; for(let i = 0; i < n; i++) { const t = i / n * 6.2832 + r(), q = h * (.7 + r() * .5), l = lean * (.5 + r()), o = r() * .16; out.push([r() < .5 ? a : b, [[[Math.cos(t) * o - Math.sin(t) * w, 0, Math.sin(t) * o + Math.cos(t) * w], [Math.cos(t) * o + Math.sin(t) * w, 0, Math.sin(t) * o - Math.cos(t) * w], [Math.cos(t) * l, q, Math.sin(t) * l]]]]); } return out; };
		const heads = (n, h, R, color, heart, seed) => { const r = MapSceneCrops.random(seed), out = []; for(let i = 0; i < n; i++) { const t = r() * 6.28, d = r() * .5, x = Math.cos(t) * d, z = Math.sin(t) * d, y = h * (.7 + r() * .5); out.push(['#6f9a4c', [[[x - .02, 0, z], [x + .02, 0, z], [x, y, z]]]]); out.push([color, [0, 1, 2, 3, 4].map(k => { const a = k * 1.2566, b = a + 1.05; return [[x, y, z], [x + Math.cos(a) * R, y + .05, z + Math.sin(a) * R], [x + Math.cos(b) * R, y + .05, z + Math.sin(b) * R]]; })]); if(heart) out.push([heart, [[[x - R * .35, y + .06, z - R * .3], [x + R * .35, y + .06, z - R * .3], [x, y + .06, z + R * .4]]]]); } return out; };
		const near = { material: sway, min: 7, family: 'near' };
		K('herbe', this.soup(blades(7, .75, .34, .05, '#8fbe5c', '#b9cf78', 3)), near);
		K('graminee', this.soup([...blades(6, 1.15, .4, .05, '#c9c47c', '#a9c06a', 13), ...blades(3, 1.35, .3, .07, '#e2d49a', '#d8c684', 14)]), near);
		K('roseau', this.soup([...blades(8, 2, .42, .08, '#7fae5a', '#5f9a4c', 23), ...[[.1, .1], [-.25, .2], [.2, -.25]].map(([x, z]) => ['#7a5230', this.box(x - .06, 1.5, z - .06, x + .06, 2.05, z + .06, true).slice(2)])]), { ...near, min: 3.4 });
		for(const [name, color, heart, h, R, seed] of [['coquelicot', '#e8442c', '#3a2320', .72, .17, 41], ['marguerite', '#fbfaf2', '#f3c323', .68, .15, 42], ['bouton', '#f7d02c', null, .55, .13, 43], ['sauge', '#8d6cc9', null, .8, .14, 44], ['trefle', '#e58fb8', null, .42, .13, 45]]) K(name, this.soup(heads(5, h, R, color, heart, seed)), near);

	}

	// Une matière passée par RECEDE après ce qu'elle fait déjà, saison comprise, sous sa propre clé de programme
	recede(material) {
		const compile = material.onBeforeCompile, key = material.customProgramCacheKey;
		material.onBeforeCompile = (shader, renderer) => {
			compile.call(material, shader, renderer);
			shader.fragmentShader = MapSceneLandscape.RECEDE + '\n' + shader.fragmentShader.replace('#include <emissivemap_fragment>', 'diffuseColor.rgb = pRecede(diffuseColor.rgb);\n#include <emissivemap_fragment>');
		};
		material.customProgramCacheKey = () => key.call(material) + '-landscape';
		return material;
	}
	receded(material) {
		const tinted = MapSceneDecor.tinted(material, material.color), compile = tinted.onBeforeCompile, key = tinted.customProgramCacheKey;
		// Le retard qu'un arbre du décor porte dans son modèle vient ici de chaque pied : un bois ne se dépouille ni ne reverdit d'un seul coup
		tinted.onBeforeCompile = (shader, renderer) => {
			compile.call(tinted, shader, renderer);
			shader.vertexShader = 'attribute vec4 pLate;\n' + shader.vertexShader.replace(/\bseason\.y\b/g, 'pLate.x').replace('vSeason = season;', 'vSeason = vec3(season.x, pLate.x, season.z);');
		};
		tinted.customProgramCacheKey = () => key.call(tinted) + '-late';
		tinted.defaultAttributeValues = { ...tinted.defaultAttributeValues, pLate: [0, 0, 0, 0] };
		const copy = this.recede(tinted);
		this.disposables.push(copy);
		return copy;
	}

	add(kind, x, n, scale, turn, tint = 1, tall = 1, lift = 0, sx = null) {
		if(kind === this.epine) this.add(this.epineverte, x, n, scale, turn, tint, tall, lift);
		// Un pied pose plusieurs modèles, selon le zoom et la saison : sa place ne se calcule qu'une fois
		if(this.foot?.x !== x || this.foot.n !== n) {
			// Les roseaux restent où le paysage s'efface, comme le plan d'eau qu'ils bordent
			const left = (kind === this.roseau) ? 1 : this.fringe(x, n), draw = Math.sin(x * 12.9898 + n * 78.233) * 43758.5453, part = value => value - Math.floor(value), kept = (part(draw) < left);
			// Un arbre laisse trois mètres entre son houppier et l'enseigne, et ne passe pas devant elle, une fleur un et demi
			this.foot = { x, n, left, kept, late: Math.floor(part(draw * 97) * MapSceneDecor.LEAF_LATE_DAYS), y: kept ? this.g.height(x, n) : 0, hidden: (kind.family === 'near') ? this.sign(x, n) < 1.6 : this.sign(x, n, kind.high * scale * tall) < 3 + (kind.wide ?? 1) * scale };
		}
		const { left, kept, late, y, hidden } = this.foot;
		if(kept === false) return null;
		const item = { x, n, y: y + lift, s: scale * (kind.family === 'building' ? 1 : .55 + .45 * left), t: turn, c: tint, h: tall, sx, d: Math.hypot(x - this.C.x, n - this.C.n), hidden, late };
		kind.items.push(item);
		return item;
	}

	// Un arbre ou un buisson se pose avec ses autres modèles, au même pied : celui de près, et celui de l'hiver
	stand(k, x, n, scale, turn, tint, tall = 1) {
		this.add(k, x, n, scale, turn, tint, tall);
		if(k.twin) this.add(this[k.twin[0]], x, n, scale * k.twin[1], turn, tint, tall);
		if(k.nude) this.stand(this[k.nude], x, n, scale, turn, tint, tall);
	}
	plant(name, x, n, scale, tint) {
		const r = this.random;
		this.stand(this[name + '0'] ?? this[name], x, n, scale, r() * 6.28, tint, .9 + r() * .25);
	}
	// Un pied de haie ou de massif, d'une hauteur `h`
	thicket(x, n, scale, h = 1) {
		const r = this.random, kind = r();
		if(kind < .07) this.add(this.epine, x, n, scale * 1.4, r() * 6.28, .9 + r() * .2, h);
		else this.stand(kind < .45 ? this.fourre : this.fourrecaduc, x, n, scale, r() * 6.28, .88 + r() * .22, h * (.8 + r() * .45));
	}

	// --- Le semis : ce que l'IGN porte, posé en volume

	*sow() {

		const r = this.random, pick = a => a[Math.floor(r() * a.length)], tone = () => .88 + r() * .26, C = this.C;
		const FAR = this.far, NEAR = MapSceneLandscape.NEAR;
		const near = (x, n, R) => Math.hypot(x - C.x, n - C.n) < R;

		// Une grille de points dans une parcelle, lue dans la carte des parcelles, chacun avec son tirage, jusqu'à `reach` mètres du centre. Un
		// bois court sur plusieurs tuiles : la grille se parcourt par tranches, dont le compte passe d'une parcelle à la suivante
		let read = 0;
		const each = function*(l, step, f, { loose = .8, reach = FAR } = {}) {
			const { x0, x1, n0, n1 } = MapSceneDecor.extent(l.points), span = (from, to, c) => [Math.max(0, Math.floor((c - reach - from) / step) - 1), Math.min(Math.ceil((to - from) / step - .5), Math.ceil((c + reach - from) / step) + 1)];
			const [i0, i1] = span(x0, x1, C.x), [j0, j1] = span(n0, n1, C.n);
			for(let i = i0; i < i1; i++) for(let j = j0; j < j1; j++) {
				if(++read % 1000 === 0) yield;
				this.toss(l.seed, i, j);
				const x = x0 + (i + .5 + (r() - .5) * loose) * step, n = n0 + (j + .5 + (r() - .5) * loose) * step;
				if(this.inside(x, n) && near(x, n, reach) && this.leaf(x, n) === l) f(x, n);
			}
		}.bind(this);
		// La lisière : un point dont un voisin à `d` mètres est hors de la parcelle
		const rim = (l, x, n, d) => this.leaf(x + d, n) !== l || this.leaf(x - d, n) !== l || this.leaf(x, n + d) !== l || this.leaf(x, n - d) !== l;

		// Les bâtiments d'abord : un arbre ou une haie que l'IGN donne contre un mur ne pousse pas à travers son toit (`free()`)
		yield* this.hamlet.sow();
		yield;

		// Puis l'enseigne, qui s'écarte d'eux : ce qui pousse chez elle se cache à la place qu'elle prend
		if(this.s.sign) yield* this.s.sign.lodge(this);
		if(this.s.boards) yield* this.s.boards.lodge(this);
		yield;

		// Le sol est prêt, l'ombre des bâtiments comprise : il n'attend pas les arbres. L'enseigne et les pancartes changent de place avec lui, avant
		// qu'une route ne passe sous elles
		if(this.arrival?.over === false) yield* this.surface();

		let count = 0;

		for(const l of this.leaves) {

			if(l.points === null || l.cells === 0) {
				continue;
			}

			const k = l.kind;

			if(k === 'bois' || k === 'mixte' || k === 'peupleraie' || k === 'conifere') {
				const fir = (k === 'conifere') ? .9 : (k === 'mixte') ? .45 : 0;
				yield* each(l, 6.6, (x, n) => {
					const s = .82 + r() * .42;
					if(this.free(x, n, 8.5 * s, 3) === false) {
						if(this.free(x, n, 2.4, 2)) this.add(r() < .6 ? this.taillis : this.buisson, x, n, .8 + r() * .7, r() * 6, tone());
						return;
					}
					// Une rangée d'arbres en lisière, et au cœur des masses en damier, qui se touchent sans se fondre
					if(rim(l, x, n, 6.6)) {
						if(k === 'peupleraie') this.plant('peuplier', x, n, 1.6 * s, tone());
						else if(r() < fir) this.plant('sapin', x, n, 1.55 * s, tone());
						else this.plant(pick(['chene', 'hetre', 'charme']), x, n, s, tone());
					} else if((Math.round(x / 6.6) + Math.round(n / 6.6)) % 2 === 0) {
						this.stand(r() < fir ? this.massesapin : this.masse, x, n, .9 + r() * .3, r() * 6, tone());
					} else if(r() > fir) {
						// L'hiver, les troncs que les houppiers cachaient en été
						const scale = .7 + r() * .2, turn = r() * 6, tint = tone();
						for(const kind of [this.numasse, this.numasse1]) { const tree = this.add(kind, x, n, scale, turn, tint); if(tree !== null) tree.alone = true; }
					}
				});
			}

			// Une friche ou une lande se fait en massifs, et le reste est d'herbe
			if(k === 'lande' || k === 'friche') yield* each(l, 3.8, (x, n) => { const p = this.noise(x * .05 + 9, n * .05 + 31); if(p > .56 && this.free(x, n, 3, 2)) this.thicket(x, n, .75 + Math.min(.5, (p - .56) * 2.5), .8 + (p - .56) * 1.6); }, { loose: .5 });

			// Le bocage de la BD TOPO : des fourrés qui se touchent sur toute la largeur de la haie, quelques arbres, et des clairières là où il s'élargit
			if(k === 'bocage') yield* each(l, 3.8, (x, n) => { if(this.free(x, n, 3, 1.8) === false || (this.noise(x * .05 + 9, n * .05 + 31) < .4 && rim(l, x, n, 9) === false)) return; if(r() < .05 && this.free(x, n, 8.5, 3)) this.plant(pick(['chene', 'charme', 'hetre']), x, n, .8 + r() * .35, tone()); this.thicket(x, n, .95 + r() * .2); }, { loose: .4 });

			if(k === 'verger') yield* each(l, 8, (x, n) => { if(this.free(x, n, 5, 2)) this.plant('fruitier', x, n, .9 + r() * .2, tone()); });

			if(k === 'vigne') {
				const c = Math.cos(l.angle), s = Math.sin(l.angle);
				yield* each(l, 2.2, (x, n) => { const u = x * c + n * s, v = -x * s + n * c, U = Math.round(u / 2.2) * 2.2, V = Math.round(v / 1.2) * 1.2; const X = U * c - V * s, N = U * s + V * c; if(near(X, N, NEAR) && this.free(X, N, 1.2, 1)) this.add(this.cep, X, N, 1, l.angle, tone()); });
			}

			// Les fleurs et les graminées ne se dressent que de près : la vue les tire, et la saison les ouvre. Un pré de fauche n'en a qu'au
			// bord de l'eau (`tilled()`)
			const dense = { fauche: 2.4, prairie: 3.2, friche: 2.4, jachere: 2.4 }[k];
			if(dense) yield* each(l, dense, (x, n) => {
				if(this.tilled(x, n) || this.outside(x, n) < 1 || this.decor(x, n) < 1.6 || this.shore(x, n) < 1.5 || this.lane(x, n) < 1.5 || this.hamlet.clear(x, n, .5) === false) return;
				const p = this.noise(x * .055 + 21, -n * .055 + 21), q = this.noise(x * .021 + 70, -n * .021 + 70);
				// Des fleurs par taches franches, des touffes clairsemées : un pré vivant, pas un semis de points
				if(p > .68) { const f = q < .36 ? 'coquelicot' : q < .5 ? 'marguerite' : q < .64 ? 'bouton' : r() < .7 ? 'sauge' : 'trefle'; this.add(this[f], x, n, 1 + r() * .5, r() * 6); }
				else if(r() < .25) this.add(k === 'prairie' || r() < .55 ? this.herbe : this.graminee, x, n, .8 + r() * .7, r() * 6, tone());
			}, { reach: NEAR });

			if(k === 'fauche' || k === 'ble') yield* each(l, 15 + l.pick * 5, (x, n) => { if(r() < .8 && rim(l, x, n, 5) === false && this.free(x, n, 1.8, 3)) { const bale = this.add(this.botte, x, n, 1.25, r() * .6 + l.angle, tone()); if(bale !== null) bale.leaf = l; } });

			if(++count % 30 === 0 || l.cells > 20000) {
				yield;
			}

		}

		// Les haies de la BD TOPO : une hauteur tirée par haie, des feuillages variés, un arbre de temps en temps
		yield* MapScene.slices(this.objects.length, 100, k => {

			const o = this.objects[k];
			this.toss(o.seed);

			if(o.kind === 'haie') {
				const h = (o.size > 0) ? Math.min(1.8, o.size / 2.6) : .75 + r() * .4;
				for(const [i, { x, n }] of MapSceneDecor.cut(o.points, 2.6).entries()) {
					this.toss(o.seed, i, 1);
					// Le bocage a déjà planté la haie dont l'IGN donne aussi la ligne
					if(this.inside(x, n) === false || near(x, n, FAR) === false || this.leaf(x, n).kind === 'bocage' || this.free(x, n, 2.6 * h, 1.5) === false) continue;
					if(r() < .06 && this.free(x, n, 8.5, 3)) this.plant(pick(['chene', 'charme', 'hetre']), x, n, .8 + r() * .35, tone());
					this.thicket(x, n, .72 + r() * .12, h);
				}
			}

			// Les arbres isolés du registre, à la largeur de leur couronne
			if(o.kind === 'arbre') {
				const { x, n } = o.points[0], s = (o.size > 0) ? Math.max(.5, Math.min(1.8, o.size / 7)) : .9 + r() * .3;
				if(this.inside(x, n) && this.mine(x, n, o) && this.free(x, n, 8.5 * s, 2)) this.plant(pick(['chene', 'chene', 'hetre', 'charme']), x, n, s, tone());
			}

		});
		yield;

		// Les bords de l'eau : roseaux et saules, jamais le long d'un fossé ni d'un canal. Un pied tire de sa case du sol, et non de son rang sur
		// la rive : un cours d'eau tracé ou un étang de plus ne change rien aux rives des autres
		const { BANKS } = MapSceneLandscape, banks = ({ step, stems, low, high, reach }, f) => {
			const seen = new Set();
			// La rive d'une rivière reste dans le sol de son îlot
			return (p, river = null) => {
				const [i0, i1, j0, j1] = [p.x - reach, p.x + reach, p.n - reach, p.n + reach].map(v => Math.floor(v / step)), ground = ((river === null) ? 0 : river.island + 1) * 65536;
				for(let i = i0; i <= i1; i++) for(let j = j0; j <= j1; j++) {
					const key = (ground + i) * 65536 + j;
					if(seen.has(key)) continue;
					seen.add(key);
					for(let stem = 0; stem < stems; stem++) {
						this.toss(this.seed + stems * 8 + stem, i, j);
						const x = (i + r()) * step, n = (j + r()) * step, bank = this.nearby(this.banks, this.dWater, x, n);
						if(bank > low && bank < high && (river === null || this.mine(x, n, river))) f(x, n);
					}
				}
			};
		};
		const reed = (x, n) => { if(this.noise(x * .04, n * .04) > (near(x, n, NEAR) ? .5 : .7) && this.free(x, n, 2, .2)) this.add(this.roseau, x, n, .8 + r() * .5, r() * 6, tone()); };
		const reeds = banks(BANKS.reed, (x, n) => { if(near(x, n, NEAR)) reed(x, n); }), rushes = banks(BANKS.rush, reed);
		// Un pied sur trois devient un saule : il en pousse un tous les trente mètres de rive
		const willows = banks(BANKS.willow, (x, n) => { if(r() < .33 && this.free(x, n, 7.5, 1)) this.plant('saule', x, n, .75 + r() * .4, tone()); });

		for(const river of this.rivers) {
			const { kind, bed, wide, ends } = river;
			if(kind === 'fosse') continue;
			const pts = this.widths(MapSceneDecor.cut(bed, 1.5), ends);
			yield* MapScene.slices(pts.length, 100, i => {
				const p = pts[i], along = ScenePlanGeometry.norm(ScenePlanGeometry.sub(pts[i + 1] ?? p, pts[i - 1] ?? p));
				if(near(p.x, p.n, FAR) === false) return;
				for(const side of [-1, 1]) {
					// Le milieu de la bande où ils poussent
					const put = ({ low, high }) => { const off = (wide * p.k + low + high) / 2 * side; return { x: p.x - along.n * off, n: p.n + along.x * off }; };
					if(near(p.x, p.n, NEAR + wide)) reeds(put(BANKS.reed), river);
					willows(put(BANKS.willow), river);
				}
			});
			yield;
		}
		for(const lake of this.lakes) {
			const rim = MapSceneDecor.cut([...lake, lake[0]], 1);
			yield* MapScene.slices(rim.length, 100, i => { if(near(rim[i].x, rim[i].n, FAR)) rushes(rim[i]); });
			yield;
		}

	}

	// Ce que couvrent les arbres et les buissons posés, écrit dans la carte du sol en seize degrés, à côté de ce qui la recouvre. Un
	// bâtiment n'y est pas : `MapSceneHamlet` trace son ombre à part. Le paysage porte celle des arbres partout, car celle du soleil ne
	// couvre que le milieu de la vue, et sa limite traverserait un bois
	*litter() {

		const M = MapSceneLandscape.TEX, N = this.N, per = this.step / this.px, { map, dRoad, dWater, dDecor } = this, SPREAD = 3.5;
		// La part de feuilles en chaque point de la grille : pleine sous un houppier, nulle à `SPREAD` mètres de son bord, effacée à
		// l'approche d'un chemin, de l'eau et du décor de la structure
		const fallen = new Float32Array(N * N), x0 = this.C.x - this.H, n0 = this.C.n + this.H;
		const drop = (x, n, wide) => {
			const reach = wide + SPREAD;
			const i0 = Math.max(0, Math.floor((x - reach - x0) / this.step)), i1 = Math.min(N - 1, Math.floor((x + reach - x0) / this.step));
			const j0 = Math.max(0, Math.floor((n0 - n - reach) / this.step)), j1 = Math.min(N - 1, Math.floor((n0 - n + reach) / this.step));
			for(let j = j0; j <= j1; j++) for(let i = i0; i <= i1; i++) {
				const along = x0 + (i + .5) * this.step - x, down = n0 - (j + .5) * this.step - n;
				const part = 15 * (1 - Math.max(0, Math.sqrt(along * along + down * down) - wide) / SPREAD), c = j * N + i;
				if(part > fallen[c]) fallen[c] = part;
			}
		};
		// Un pied compte une fois ; les troncs de l'hiver n'ont que leur modèle nu
		for(const k of this.kinds) if(k.wide && (k.echo !== true || k === this.numasse)) {
			yield* MapScene.slices(k.items.length, 300, i => { const o = k.items[i]; drop(o.x + .5 * o.s, o.n - .7 * o.s, k.wide * o.s); });
		}
		yield;

		yield* MapScene.slices(N, 40, j => {
			for(let c = j * N; c < (j + 1) * N; c++) if(fallen[c] > 0) fallen[c] *= Math.min(1, dRoad[c] / 3, dWater[c] / 5, dDecor[c] / 4);
		});

		// Chaque texel se lit entre les quatre points de la grille qui l'entourent. La plus grande part du carré n'a rien au sol
		const side = Array.from({ length: M }, (_, a) => { const f = (a + .5) / per - .5, i = Math.max(0, Math.min(N - 2, Math.floor(f))); return [i, Math.max(0, Math.min(1, f - i))]; });
		const at = Uint16Array.from(side, ([i]) => i), mix = Float32Array.from(side, ([, f]) => f);
		yield;
		yield* MapScene.slices(M, 32, b => {
			const row = at[b] * N, v = mix[b];
			for(let a = 0; a < M; a++) {
				const c = row + at[a], p = fallen[c], q = fallen[c + 1], g = fallen[c + N], h = fallen[c + N + 1];
				if(p + q + g + h === 0) continue;
				const o = (b * M + a) * 4 + 3, u = mix[a];
				if((map[o] & 7) === 0) map[o] |= Math.round((p * (1 - u) + q * u) * (1 - v) + (g * (1 - u) + h * u) * v) << 3;
			}
		});

		this.texMap.needsUpdate = true;

	}

	// --- La vie : le bétail sur les prairies

	// Place chaque troupeau dans son pré
	*gather() {

		const { beasts } = this.source;

		if(beasts === null) {
			return;
		}

		const T = this.T, { sun, decor: { figure, material: { gradientMap } } } = this.s, models = {};

		for(const kind of Object.keys(MapSceneHerd.GAITS)) {
			models[kind] = {};
			for(const [name, slug] of [['near', kind], ['far', kind +'.loin']]) {
				models[kind][name] = MapSceneHerd.read(T, { figure, baked: beasts }, slug);
				yield;
			}
			models[kind].rig = MapSceneHerd.rig(models[kind].near);
			yield;
		}

		// Ce qu'une bête contourne de près : les troncs, les buissons et la pointe des cours d'eau, que la grille de l'eau ne compte pas
		const trunks = this.kinds.filter(k => (k.family === 'tree' || k.family === 'shrub') && k.echo !== true).flatMap(k => k.items.filter(o => o.d < 400).map(o => [o.x, o.n]))
			.concat(this.rivers.flatMap(({ line, ends }) => this.widths(MapSceneDecor.cut(line, 3), ends).filter(p => p.k <= MapSceneLandscape.THIN).map(p => [p.x, p.n])));

		yield;

		// Rangés par cases de trois mètres : une bête qui part contrôle son trajet point par point, au milieu de milliers de troncs
		const cell = (x, n) => Math.floor(x / 3) * 65536 + Math.floor(n / 3), cells = new Map();
		for(const o of trunks) {
			const key = cell(o[0], o[1]), held = cells.get(key);
			if(held === undefined) {
				cells.set(key, [o]);
			} else {
				held.push(o);
			}
		}
		const clear = ({ x, n }, room) => [-3, 0, 3].every(dx => [-3, 0, 3].every(dn => (cells.get(cell(x + dx, n + dn)) ?? []).every(o => Math.hypot(o[0] - x, o[1] - n) >= room)));

		yield;

		this.gathered = new MapSceneHerd({
			THREE: T,
			ground: this.g,
			models,
			gradientMap,
			sun: () => sun.position.clone().sub(sun.target.position),
			may: ({ troop }, at) => this.leaf(at.x, at.n) === troop.leaf && clear(at, 2.6) && this.grazes(at),
			still: this.s.still,
			dress: material => this.recede(material)
		});

		yield;

		const { C } = this, { GRAZED } = MapSceneLandscape;
		const grazed = this.leaves.filter(l => (l.ground === 'prairie' || l.ground === 'fauche' || l.ground === 'jachere') && l.points !== null && l.cells * this.px * this.px > 3000 && MapSceneLandscape.farFrom(MapSceneDecor.extent(l.points), C) < GRAZED);

		// Une parcelle d'herbe sur trois porte un troupeau. Chacune a son tirage : un élément posé dans un pré ne change que ses bêtes à lui
		for(const l of grazed) {
			const r = MapSceneCrops.random(l.seed), among = list => list[Math.floor(r() * list.length)];
			if(r() > .34) continue;
			const kind = r() < .6 ? 'vache' : 'mouton', count = (kind === 'vache') ? 5 + Math.floor(r() * 6) : 8 + Math.floor(r() * 10);
			// Un pré peut s'étendre loin du plan : le troupeau s'y pose dans ce qui en est proche
			const { x0, x1, n0, n1 } = MapSceneDecor.extent(l.points), [west, east, south, north] = [Math.max(x0, C.x - GRAZED), Math.min(x1, C.x + GRAZED), Math.max(n0, C.n - GRAZED), Math.min(n1, C.n + GRAZED)], gap = MapSceneHerd.GAITS[kind].gap, breeds = MapSceneHerd.BREEDS[kind];
			const troop = Object.assign(MapSceneHerd.troop(), { leaf: l }), common = among(breeds.filter(({ rare = false }) => rare === false));

			for(let k = 0; k < count; k++) {

				// Une bête sur quatre est le petit de la précédente, et reste près d'elle. La première choisit la place du troupeau
				const mother = (k % 4 === 2 && troop.beasts.length > 0) ? troop.beasts.at(-1) : null, own = (mother === null) ? kind : MapSceneHerd.YOUNG[kind], first = troop.beasts[0];

				for(let t = 0; t < 24; t++) {
					const a = r() * 6.2832, away = (mother === null) ? gap * (1 + Math.sqrt(r()) * (Math.sqrt(count) * .8 + t * .3)) : gap * (.55 + r() * .3 + t * .04), near = mother ?? first;
					const at = (near === undefined) ? { x: west + r() * (east - west), n: south + r() * (north - south) } : { x: near.x + Math.cos(a) * away, n: near.n + Math.sin(a) * away };
					if(this.leaf(at.x, at.n) !== l || !this.free(at.x, at.n, 2, 3) || !this.grazes(at) || !clear(at, 3) || this.gathered.beasts.some(b => Math.hypot(b.x - at.x, b.n - at.n) < gap * (mother === b ? .5 : mother ? .75 : 1))) continue;
					// Elle se tourne pour ne toucher aucune autre
					const heading = r() * 6.2832, size = (mother === null) ? 1.35 * (.9 + r() * .2) : .78 + r() * .16, facing = [0, 1, 2, 3, 4, 5, 6, 7].map(turn => heading + turn * .7854).find(t => this.gathered.fits({ kind: own, ...at, t, size }));
					if(facing === undefined) continue;
					this.gathered.add({ kind: own, ...at, t: facing, size, troop, mother, breed: mother?.breed ?? (r() < .16 ? among(breeds) : common), random: r });
					break;
				}

			}

			yield;

		}

	}

	// Lâche dans le paysage les bêtes que `gather()` a placées, une fois leur peau calculée
	*release() {

		const { gathered } = this;

		if(gathered === this.herd) {
			return;
		}

		yield* gathered.mount();
		this.group.add(gathered.group);
		this.herd = gathered;

	}

	// Vrai où une bête peut se tenir : loin du décor, de l'enseigne, des routes, de l'eau et du fond entre deux lieux, et hors d'une pente
	// trop forte
	grazes({ x, n }) {

		const { GRAZE, STEEP } = MapSceneLandscape, height = (east, north) => this.g.height(x + east, n + north);

		return this.free(x, n, 2, 2) && this.shore(x, n) > GRAZE && (this.break?.clear(x, n, GRAZE) ?? true) && this.sign(x, n) > 5 && Math.hypot(height(1, 0) - height(-1, 0), height(0, 1) - height(0, -1)) / 2 < STEEP;

	}

	// Les matrices se calculent une fois, dans le rayon où le plafond de leur famille tient, le même pour toutes ses sortes : une haie
	// garde partout son mélange. Chaque image ne copie que ce que la vue montre
	*seedMatrices() {

		const T = this.T, m = new T.Matrix4(), q = new T.Quaternion(), up = new T.Vector3(0, 1, 0), p = new T.Vector3(), s = new T.Vector3();
		// Un arbre compte une fois, quels que soient ses modèles (`stand()`). Le paysage relu après un geste garde le rayon de l'ancien : dix arbres
		// écartés ici en feraient sinon revenir dix à l'autre bout
		const reach = this.reach = this.former?.reach ?? Object.fromEntries(Object.entries(MapSceneLandscape.CAPS).map(([family, cap]) => {
			const far = this.kinds.filter(k => k.family === family && k.echo !== true).flatMap(k => k.items.map(o => o.d)).sort((a, b) => a - b);
			return [family, far[cap] ?? Infinity];
		}));

		for(const k of this.kinds) {

			// Ce que l'enseigne cache compte dans le plafond : il n'avance ni ne recule avec elle
			k.items = k.items.filter(o => o.d < reach[k.family] && o.hidden !== true);

			const n = Math.max(1, k.items.length);
			this.group.add(k.mesh = new T.InstancedMesh(k.geometry, k.material, n)); k.mesh.count = 0; k.mesh.frustumCulled = false;
			k.mesh.instanceColor = new T.InstancedBufferAttribute(new Float32Array(n * 3).fill(1), 3);
			k.all = new Float32Array(k.items.length * 16);
			yield* MapScene.slices(k.items.length, 1500, i => { const o = k.items[i]; m.compose(p.set(o.x, o.y, -o.n), q.setFromAxisAngle(up, o.t), s.set(o.s, o.s * o.h, o.sx ?? o.s)).toArray(k.all, i * 16); });
			// Ce qu'une sorte dit de chacun de ses pieds en plus de sa place et de sa teinte, copié avec elles par `cull()`
			k.more = Object.entries(k.attributes ?? {}).map(([name, read]) => {
				const attribute = new T.InstancedBufferAttribute(new Float32Array(n * 4), 4);
				k.geometry.setAttribute(name, attribute);
				return { all: Float32Array.from(k.items.flatMap(read)), attribute };
			});
			// Un bâtiment dont le milieu sort de la vue y montre encore un bout
			k.span = (k.family === 'building') ? k.items.reduce((span, o) => Math.max(span, Math.hypot(o.s, o.sx ?? o.s) / 2 + o.s * o.h), 14) : 14;
			yield;

		}

	}

	open(k, o) {
		// Sans plus une feuille, le tronc d'un houppier est celui de son arbre nu
		if(k.leafy) return this.bared[o.late] < 1;
		const draw = (o.t * 7.3) % 1;
		// Les arbres nus sortent et rentrent l'un après l'autre
		if(k.bare) { const [share, spread] = this.bareWhen[o.alone ? 'alone' : 'crown']; return (o.alone ? this.branches : this.bared[o.late]) > share + draw * spread; }
		const b = this.bump;
		if(k.flower === undefined) k.flower = ['coquelicot', 'marguerite', 'bouton', 'sauge', 'trefle'].includes(k.name);
		if(k.flower) return b(105, 130, 265, 290) > draw * .9;
		if(k.name === 'botte') return o.leaf.ground === 'ble' ? this.day > 206 && this.day < 245 : (o.leaf.mown ? this.day > 156 && this.day < 215 : this.day > 180 && this.day < 235);
		// Une aubépine fleurit quand ses feuilles sont toutes sorties, car son modèle en fleurs a la taille d'un buisson plein, et défleurit à
		// partir du 2 juin. Son retard vaut pour les deux : elles changent l'une après l'autre
		if(k.name === 'epine' || k.name === 'epineverte') return (this.bared[o.late] === 0 && this.day < 152 + o.late) === (k.name === 'epine');
		if(k.name === 'graminee') return this.day > 120 && this.day < 315;
		return true;
	}

	cull() {

		const s = this.s, cam = s.camera, T = this.T, { clientWidth: width, clientHeight: height } = s.renderer.domElement;
		// Un canevas qui change de taille la donne une image avant que la caméra ne prenne son cadre (`cam.right`)
		const px = height * cam.zoom / 200, rising = (this.arrival?.over === false), key = [cam.zoom, ...cam.position.toArray(), this.day, width, height, cam.right].map(v => v.toFixed(2)).join();

		if(key === this.view && rising === false) {
			return;
		}

		this.view = key;
		cam.updateMatrixWorld();

		const e = new T.Matrix4().multiplyMatrices(cam.projectionMatrix, cam.matrixWorldInverse).elements;
		this.tris = this.still;
		for(const k of this.kinds) {
			let c = 0;
			if(px >= k.min && px < k.max && !(k.leafy && this.leafless) && !(k.bare && !this.branches)) {
				const a = k.mesh.instanceMatrix.array, col = k.mesh.instanceColor.array, mx = 1 + k.span * px / (width / 2), my = 1 + k.span * px / (height / 2);
				for(let i = 0; i < k.items.length; i++) {
					const o = k.items[i], z = -o.n, u = e[0] * o.x + e[4] * o.y + e[8] * z + e[12], v = e[1] * o.x + e[5] * o.y + e[9] * z + e[13];
					if(u < -mx || u > mx || v < -my || v > my || !this.open(k, o)) continue;
					const grown = rising ? this.arrival.grown(o) : 1;
					if(grown === 0) continue;
					a.set(k.all.subarray(i * 16, i * 16 + 16), c * 16);
					if(grown < 1) MapSceneArrival.shrink(a, c * 16, grown, o.house);
					for(const { all, attribute } of k.more) for(let j = 0; j < 4; j++) attribute.array[c * 4 + j] = all[i * 4 + j];
					col[c * 3] = col[c * 3 + 1] = col[c * 3 + 2] = o.c; c++;
				}
				k.mesh.instanceMatrix.needsUpdate = k.mesh.instanceColor.needsUpdate = true;
				for(const { attribute } of k.more) attribute.needsUpdate = true;
			}
			k.mesh.count = c; this.tris += c * k.tri;
		}
	}

	// Monté, arrivé et habité : l'image n'en changera plus
	get whole() {
		return this.mounted && this.arrival?.over !== false && this.gathered === this.herd;
	}

	// Ce que la vue d'ensemble dessinerait du paysage en plus de la vue présente, en triangles : les modèles du recul le plus long et le bétail,
	// tous à l'écran
	spare() {

		// Rien n'en est dessiné tant qu'il se monte, et ses arbres n'ont pas encore leur nombre
		if(this.mounted === false) {
			return 0;
		}

		const [herd, seen] = this.herd?.weight() ?? [0, 0];
		const whole = this.kinds.filter(k => k.min === 0 && !(k.leafy && this.leafless) && !(k.bare && !this.branches)).reduce((sum, k) => sum + k.tri * k.items.filter(o => this.open(k, o)).length, this.still + herd);

		return Math.max(0, whole - this.tris - seen);

	}

	/**
	 * Le décor prévient de tout ce qui change son rendu, comme il prévient le pré (`MapSceneMeadow.changed()`), donc à chaque pas d'un
	 * élément qu'on déplace et à chaque jour d'une lecture.
	 */
	changed() {
		this.moved = performance.now();
		this.stale = true;
	}

	// Un arbre de l'IGN ne pousse pas dans le bâtiment qu'on vient de poser, ni son ruisseau à côté de celui qu'on vient de tracer. Le
	// paysage montré reste en place pendant que le suivant se monte
	renew() {

		if(this.moved === null || performance.now() - this.moved < MapSceneLandscape.REST) {
			return;
		}

		this.moved = null;

		if(JSON.stringify(this.placed()) === (this.next ?? this).print) {
			return;
		}

		this.next?.dispose();
		this.next = new MapSceneLandscape(this.s, this.plan, this.source);
		this.next.former = this;
		this.next.mount();

	}

	frame(time) {

		// À l'ouverture, le sol se voit avant que tout soit monté
		if(this.mounted === false && this.laid === false) {
			return;
		}

		if(this.mounted) this.renew();
		if(this.stale) this.concede();

		this.time.value = this.uniforms.pTime.value = this.s.decor.clock.waterTime.value;
		if(this.s.shown !== this.shownDay) { this.shownDay = this.s.shown; this.season(this.s.shown); }
		this.arrival?.frame(time);

		if(this.mounted === false) {
			return;
		}

		this.cull();

		if(this.herd !== null) {

			const { camera, renderer, photo, record } = this.s, { clientWidth: width, clientHeight: height } = renderer.domElement;
			const px = height * camera.zoom / 200, e = (this.lens ??= new this.T.Matrix4()).multiplyMatrices(camera.projectionMatrix, camera.matrixWorldInverse).elements, mx = 1 + 14 * px / (width / 2), my = 1 + 14 * px / (height / 2);

			// Le mode photo fige aussi le bétail, chacun au bout de son pas ; le film le laisse vivre
			this.herd.calm = (photo && record.active === false);
			// Aucune n'attend dans un pré où rien ne s'est encore dressé
			const arrived = (this.arrival?.over !== false);
			this.herd.frame(time / 1000, px, ({ x, n, feet: [{ y }] }) => (arrived || this.arrival.stands({ x, n })) && Math.abs(e[0] * x + e[4] * y - e[8] * n + e[12]) < mx && Math.abs(e[1] * x + e[5] * y - e[9] * n + e[13]) < my);

		}

	}

	/**
	 * Le paysage retiré de la scène, et le sol rendu à son nuanceur. La scène qui se ferme libère aussi ce que son arbre porte.
	 */
	dispose() {

		this.removed = true;
		this.next?.dispose();
		this.gathered?.dispose();
		this.arrival?.finish();
		// Celle de la scène, même avant sa première image, reste à elle, qui la retire quand une autre prend sa place (`MapScene.lay()`)
		if(this.break !== this.s.break && this.break?.shown === false) this.break.dispose();

		this.s.scene?.remove(this.group);

		this.group?.traverse(object => {
			if(object.isInstancedMesh) {
				object.dispose();
			}
		});

		// Ni pour le paysage qui prend sa place, ni pour une scène qu'on quitte : les cours d'eau tracés s'y referaient pour rien. Un montage
		// abandonné les a parfois déjà affinés
		const off = (this.s.landscape === this && this.s.closed === false);
		if(off) MapScene.through(this.s.decor.narrow(null));

		// Le sol se rend dès que ground() l'a patché, montage fini ou non : un patch laissé en place se cumulerait au suivant
		const m = this.s.materials?.ground;

		if(m && this.before) {
			m.onBeforeCompile = this.before.compile;
			m.customProgramCacheKey = this.before.key;
			m.needsUpdate = true;
			// La matière du sol survit au paysage : elle ne garde pas ses cartes en mémoire
			for(const name of ['pMap', 'pPal', 'pPalData', 'pCells', 'pPools', 'pWays']) m.userData.landscape[name].value = null;
			this.s.meadow.bar(null);
			this.s.break?.graze();
			if(off && this.s.sign?.scenic) this.s.moveSign(this.T, this.s.sign.home);
			if(off && this.s.boards?.scenic) this.s.moveBoards(this.s.boards.places);
			if(off) this.s.decor.cover(null);
			for(const e of this.s.decor.elements) this.s.decor.course(e, null);
			if(this.g.relief !== null) this.g.relief.showContours(true);
		}

		this.disposables.forEach(disposable => disposable.dispose());

	}

}

/**
 * L'arrivée du paysage à l'écran, une fois à l'ouverture et à chaque fois que son calque s'allume : ses champs, ses eaux et ses chemins gagnent le
 * pré depuis les parcelles jusqu'au bord, puis ses arbres, ses haies et ses maisons se dressent dans le même ordre. Finie, il n'en reste
 * rien à calculer, et l'image est celle d'un paysage monté d'un coup.
 *
 * Un arbre grandit entier et une maison sort de terre avec son toit : rien ne se voit à moitié dessiné. Une photo ou un film ouvre sur le
 * paysage arrivé.
 */
class MapSceneArrival {

	// En secondes : la course du sol, celle de ce qui se dresse, et le temps que chacun met à grandir
	static GROUND = .9;
	static WAVE = .8;
	static GROW = .4;

	// La largeur du fondu, et une distance que rien n'atteint, en mètres
	static SOFT = 60;
	static ALL = 1e6;

	// Les lieux que le sol lit, chacun par sa boite. Au-delà, les derniers partagent la leur
	static LANDS = 8;

	// `pTide` porte jusqu'où le sol est arrivé, jusqu'où ce qui s'y dresse l'est, en mètres depuis les parcelles, et `ALL`, où tout l'est
	static GLSL = `uniform vec3 pTide;
uniform vec4 pLands[${MapSceneArrival.LANDS}];
float pArrived(vec2 g, float reach) {
	float away = 1e6;
	for(int i = 0; i < ${MapSceneArrival.LANDS}; i++) away = min(away, length(max(abs(g - pLands[i].xy) - pLands[i].zw, 0.)));
	return smoothstep(0., ${MapSceneArrival.SOFT}., reach - away);
}
`;

	// `over` : le paysage se montre d'un coup, et rien de ce qui le fait arriver n'est lu
	constructor(landscape, over) {

		const { g: { land }, C, H } = landscape, { ALL, LANDS } = MapSceneArrival;
		const boxes = over ? [] : land.islands.map(island => MapSceneDecor.extent(land.moved(island))), last = boxes.splice(LANDS - 1);

		if(last.length > 0) {
			boxes.push({ x0: Math.min(...last.map(({ x0 }) => x0)), x1: Math.max(...last.map(({ x1 }) => x1)), n0: Math.min(...last.map(({ n0 }) => n0)), n1: Math.max(...last.map(({ n1 }) => n1)) });
		}

		this.l = landscape;
		this.over = over;
		this.lands = boxes.map(({ x0, x1, n0, n1 }) => ({ x: (x0 + x1) / 2, n: (n0 + n1) / 2, wide: (x1 - x0) / 2, long: (n1 - n0) / 2 }));
		this.tide = over ? MapSceneArrival.done() : { x: 0, y: 0, z: ALL };
		// Les places que les lieux ne prennent pas répètent le premier
		this.boxes = new Float32Array(LANDS * 4);
		for(let i = 0; i < LANDS && over === false; i++) { const { x, n, wide, long } = this.lands[i] ?? this.lands[0]; this.boxes.set([x, -n, wide, long], i * 4); }
		// Le coin du carré peint le plus loin des parcelles
		this.span = Math.max(...[-H, H].flatMap(x => [-H, H].map(n => this.outward({ x: C.x + x, n: C.n + n }))));
		this.from = {};
		this.risen = 0;
		this.held = [];

	}

	static done() {
		const { ALL } = MapSceneArrival;
		return { x: ALL, y: ALL, z: ALL };
	}

	static uniforms({ arrival }) {
		return { pTide: { value: arrival?.tide ?? MapSceneArrival.done() }, pLands: { value: arrival?.boxes ?? new Float32Array(MapSceneArrival.LANDS * 4) } };
	}

	// La distance d'un point aux parcelles, lues par leurs boites comme dans le nuanceur
	outward({ x, n }) {
		return Math.min(...this.lands.map(land => Math.hypot(Math.max(0, Math.abs(x - land.x) - land.wide), Math.max(0, Math.abs(n - land.n) - land.long))));
	}

	// Un pont ne se montre qu'avec sa route et sa rivière
	hold(mesh) {

		if(this.over === false) {
			mesh.visible = false;
			this.held.push(mesh);
		}

	}

	// Les secondes d'une étape. Elle part à la seconde image : la première compile les nuanceurs, et l'étape s'y jouerait sans être vue
	elapsed(step, at) {

		const from = this.from[step];

		this.from[step] = (from === undefined) ? null : from ?? at;

		return (typeof from === 'number') ? at - from : 0;

	}

	frame(time) {

		if(this.over) {
			return;
		}

		const { GROUND, WAVE, GROW, SOFT, ALL } = MapSceneArrival, { mounted, s: { photo } } = this.l, reach = share => (this.span + SOFT) * share * share;
		const ground = photo ? GROUND : this.elapsed('ground', time / 1000);

		if(ground >= GROUND) {
			// Montré entier par une photo, le sol ne repart pas des parcelles quand elle se ferme avant la fin du montage
			this.from.ground = -Infinity;
			this.tide.x = ALL;
			this.bare();
		} else {
			this.tide.x = reach(ground / GROUND);
		}

		if(mounted === false) {
			return;
		}

		this.risen = photo ? WAVE + GROW : this.elapsed('rise', time / 1000);

		if(this.risen >= WAVE + GROW) {
			this.finish();
			return;
		}

		this.tide.y = reach(this.risen / (WAVE + GROW));

	}

	// Les ponts se montrent, et leur ombre avec eux
	bare() {

		if(this.held.length > 0) {
			this.held.splice(0).forEach(mesh => { mesh.visible = true; });
			this.l.s.renderer.shadowMap.needsUpdate = true;
		}

	}

	// Tout est arrivé. Le paysage qui se retire passe aussi par ici
	finish() {

		if(this.over) {
			return;
		}

		this.over = true;
		Object.assign(this.tide, MapSceneArrival.done());
		this.bare();
		this.l.view = '';

	}

	// La part de sa taille que ce qui se dresse en `o` a prise. La vague ralentit près des parcelles, où la vue est
	grown(o) {

		const { WAVE, GROW } = MapSceneArrival, away = o.away ??= this.outward(o.house ?? o), k = (this.risen - WAVE * Math.sqrt(Math.min(1, away / this.span))) / GROW;

		return (k <= 0) ? 0 : (k >= 1) ? 1 : 1 - (1 - k) ** 3;

	}

	stands(p) {
		return this.over || this.grown(p) === 1;
	}

	// Un pied, sa matrice à `at` dans `matrices`, grandit depuis le sol. Toutes les pièces d'une maison en sortent ensemble, le toit sur ses murs
	static shrink(matrices, at, grown, house = null) {

		if(house === null) {
			for(let i = 0; i < 12; i++) matrices[at + i] *= grown;
			return;
		}

		for(const i of [1, 5, 9]) matrices[at + i] *= grown;
		matrices[at + 13] = house.y + (matrices[at + 13] - house.y) * grown;

	}

}

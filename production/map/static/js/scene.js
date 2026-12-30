/**
 * La vue en 3D du plan d'une saison : le sol, les parcelles, les jardins, les planches et leurs
 * cultures au jour choisi, posés en mètres dans un repère local centré sur la structure, x vers l'est
 * et n vers le nord. Les îlots d'un foncier éclaté y sont rapprochés (`ScenePlanLand`).
 *
 * Une seule scène vit à la fois. Elle se libère sur `navigation.sleep` : en navigation ajax, la page
 * suivante ne recharge pas le document, et un contexte WebGL oublié tiendrait la carte graphique
 * jusqu'à ce que le navigateur en refuse un nouveau.
 */
class MapScene {

	static current = null;

	// Le conteneur de la scène courante tel que la page l'a rendu (restart())
	static pristine = null;

	// Ce que la scène remontée reprend de celle d'avant (suspend()), le temps que restart() la monte
	static resumed = null;

	// Un lit de terre de 2 mm, posé 5 cm au-dessus du pré : la terre se lit comme une surface, pas comme un volume
	static BED_BASE = .05;
	static BED_HEIGHT = .002;
	// L'écart entre la valeur claire et la valeur foncée des aplats de la terre, en part de sa couleur
	static BED_STEP = .15;

	// L'écart de la cible au sol qu'elle regarde en deçà duquel elle ne se recale pas, en mètres (seat())
	static SEAT_SLACK = .001;

	// Les légumes un peu plus vifs que dans les autres scènes, pour se détacher du pré pâle : la part de couleur gardée au-delà du
	// gris de même luminance
	static CROP_SATURATION = 1.18;

	// Ce que la caméra voit en hauteur au zoom 1, en mètres ; le zoom fait le reste
	static FRUSTUM = 100;

	// En dessous de ce nombre de pixels par mètre, les noms des jardins se chevauchent et cachent les planches
	static LABEL_PIXELS = 10;

	// Les noms de planche paraissent en bout de planche à BED_LABELS_FROM pixels par mètre, en petit corps jusqu'à BED_LABELS_FULL.
	// En petit corps, une planche sur deux d'une même rangée peut reculer le sien de BED_LABEL_STEP mètres dans son axe : en
	// quinconce, deux noms voisins ne se touchent plus à l'échelle où une planche fait trente pixels de large. Aucun nom ne
	// s'efface pour laisser lire son voisin : montrés, ils le sont tous
	static BED_LABELS_FROM = 26;
	static BED_LABELS_FULL = 45;
	static BED_LABEL_STEP = 1.3;

	// L'écart en pixels qu'un nom de jardin garde avec un nom de planche, qui se lirait sinon comme son titre
	static LABEL_BED_MARGIN = 9;

	// La caméra d'ouverture regarde l'origine depuis ce côté, à OPENING_DISTANCE mètres sur chaque axe. L'écriteau d'un abri se pose
	// GREENHOUSE_SIGN_LIFT mètres au-dessus du sol, à GREENHOUSE_SIGN_OUT mètres d'un pignon : sur la bâche, il cachait les cultures dessous
	static OPENING_EYE = { x: 1, n: -1 };
	static OPENING_DISTANCE = 300;
	static GREENHOUSE_SIGN_OUT = 2;
	static GREENHOUSE_SIGN_LIFT = .4;

	// Le tri des noms qui se recouvrent passe au plus toutes les 150 ms : pendant un glissé les noms suivent la vue à chaque image,
	// seule la décision de les cacher retarde d'autant
	static DECLUTTER_EVERY = 150;

	// Le zoom avant s'arrête à ce nombre de pixels par mètre : au-delà, les plants ne gagnent plus rien et la planche sort de l'écran
	static ZOOM_MAX = 65;

	// Part de la vue que remplit un cadrage, pour laisser un liseré de pré autour de ce qui est cadré
	static FRAME_FILL = .92;

	// Ce que coute à une vue de toute la structure son écart au milieu : d'un dixième de la largeur du plan, elle doit être plus serrée d'un cinquième
	static ASIDE = 2;

	// La plus petite part de la scène qu'un cadrage garde, quoi que la frise ou la feuille de pose en couvrent
	static USABLE_LEAST = .35;

	// Une vue cadrée au plancher du zoom peut le dépasser d'un arrondi
	static ROUNDING = 1 + 1e-6;

	// Ce que la vue montre autour de la parcelle regardée quand le paysage s'allume, en mètres, sans reculer de plus de LANDSCAPE_BACK
	// fois. Elle va jusqu'à LANDSCAPE_SIGN fois quand le nom de la structure ne s'y lirait pas en entier
	static LANDSCAPE_AROUND = 40;
	static LANDSCAPE_BACK = 2;
	static LANDSCAPE_SIGN = 2.6;

	// Ce que la vue d'ensemble montre autour de chaque lieu et de ce qui est posé près de lui quand il y en a plusieurs, en mètres : sa terre, que
	// `MapSceneBreak.REACH` borne, et un peu de fond
	static LANDSCAPE_BACKDROP = 210;

	// Un jour de la saison toutes les 150 millisecondes pendant la lecture : la saison passe en une minute, et une pousse de
	// quelques centimètres par jour se lit comme une croissance continue. C'est la vitesse Normale, que `SceneSpeed` divise
	static PLAY_DAY = 150;

	// Un clic sur la scène choisit ce qu'il touche s'il ne bouge pas de plus de 8 pixels en moins de 600 ms : au-delà, c'est un
	// glissé qui déplace la vue
	static CLICK_PX = 8;
	static CLICK_MS = 600;

	// Une saison demandée à la frise dépasse la précédente (`changeSeason()`)
	static SEASON_KEY = 'map-scene-season';

	// Sous une fiche qui barre la scène, un point reste couvert jusqu'à cette distance au-dessus d'elle, en pixels : plus près, la
	// planche qu'on vient de toucher dépasse à peine, et le doigt qui la vise de nouveau tombe sur la fiche
	static SHEET_CLEAR = 24;

	// Le losange doré au-dessus de ce qui est choisi, posé à 1,6 m de la terre et grandi avec le recul pour rester visible de loin
	static MARKER_COLOR = '#ffcf4a';
	static MARKER_GLOW = '#7a5200';
	static MARKER_HEIGHT = 1.6;
	static MARKER_SCREEN = 35;

	// Ce qu'une image à garder attend au plus un paysage qui se monte, en millisecondes
	static COMPOSING = 5000;

	// Le vent des plants, calmé pour moins distraire l'œil, au réglage retenu sur le prototype : un balancement réduit, et un temps
	// du vent ralenti d'un cinquième, qui allonge d'autant chaque oscillation
	static WIND_SWAY = .107;
	static WIND_PACE = .8;

	// Un plant sous abri ne prend pas la rafale et garde cette part de son balancement
	static WIND_CALM = .15;

	// Le liseré des planches de l'espèce choisie garde son épaisseur à l'écran, en pixels, pour se lire de la même façon à tout zoom où il
	// se montre
	static OUTLINE_PX = 3;

	// Le liseré passe 2 cm au-dessus de la terre qu'il longe : un plant posé devant lui le cache
	static OUTLINE_LIFT = .02;

	// Les herbes et les sols du terrain, sous la valeur que `map\Configuration` enregistre. La première de chaque table est le défaut
	// du schéma, que `readTerrain()` donne aussi à une valeur inconnue, y compris à une valeur retirée du schéma. Une herbe qui a
	// sa table de saison dans le plan (`MapScenePlanSeason.TABLES`) a pour couleur son 1er juillet. La presque blanche, le fond
	// de la première piste de « Plan clair », ne suit pas la saison, qui la verdirait au printemps, et ses aplats s'écartent près de
	// quatre fois moins que ceux de l'herbe : un fond, pas un pré
	static GRASSES = {
		tender: { color: '#8fbf72', step: .045, seasonless: false },
		pale: { color: '#cde2c0', step: .04, seasonless: false },
		clear: { color: '#eef2e4', step: .012, seasonless: true },
		dry: { color: '#bdb56e', step: .045, seasonless: false },
		lush: { color: '#a6dc87', step: .045, seasonless: false },
		grazed: { color: '#c6efad', step: .045, seasonless: false }
	};

	// Les fonds du pré, sous la valeur que `map\Configuration` enregistre, le premier par défaut comme au schéma. `tufts` et `flowers`
	// sont la part de chaque volume semé sur la lisière, `shaderTufts` et `shaderFlowers` la force de ce que le nuanceur peint
	static MEADOWS = {
		mixed: { tufts: .6, flowers: .4, shaderTufts: .12, shaderFlowers: .45 },
		flowery: { tufts: 0, flowers: 1, shaderTufts: .03, shaderFlowers: 1 },
		tufted: { tufts: 1, flowers: 0, shaderTufts: .13, shaderFlowers: 0 }
	};

	// Le sol par défaut est un sable clair, celui de « Plan clair », plus pâle que le sable qu'on choisit dans le décor pour que
	// les deux vignettes ne se confondent pas. Les sols foncés sont adoucis pour rester dans la famille du pré pâle
	static SOILS = {
		loam: '#e0b183',
		clay: '#a86a4e',
		sand: '#c4a77c',
		humus: '#6e5848',
		chalk: '#b3a58f',
		ochre: '#d49a5e',
		sandstone: '#c9978a',
		schist: '#8f8b85',
		brown: '#8f6e55'
	};

	// Le cadre vert foncé qui longe le bord grignoté d'une planche, en mètres, posé seulement sur une terre claire : sur le pré pâle,
	// une terre claire n'a pas assez d'écart de valeur pour détacher une planche de l'herbe, une terre foncée si. Il garde au moins
	// un pixel de large à l'écran, et pâlit quand la vue recule (`BED_FRAME_GROUND`)
	static BED_FRAME = '#3f6a37';
	static BED_FRAME_WIDTH = .035;

	// Le côté du carré de sol qu'un pixel de dessin couvre, en mètres. Jusqu'à la première valeur, le cadre est entier ; il pâlit ensuite
	// quand la vue recule, et ne pèse plus, à la seconde, que la part du pixel que sa largeur couvre (`bedTexture()`)
	static BED_FRAME_GROUND = [.1, .3];

	// Les largeurs d'une planche à l'écran, en pixels de dessin, entre lesquelles la vue qui recule comble ses encoches : à partir de la
	// seconde, son bord grignoté est entier ; jusqu'à la première, il est droit
	static BED_EDGE_PIXELS = [3, 8];

	// La luminance relative au-dessus de laquelle une terre est claire et prend le cadre (`framed()`)
	static BED_FRAME_LUMINANCE = .3;

	// Sous abri, la terre reste un peu plus sombre que dehors, quel que soit le sol
	static GREENHOUSE_SHADE = .95;

	// L'écart entre deux arceaux d'un abri, en mètres
	static ARCH_STEP = 3;

	/**
	 * Appelée par `onrender` : une exception levée ici ferait tomber les `onrender` suivants de la page,
	 * d'où une chaîne de promesse dès la première instruction, dont le rejet s'affiche par le bandeau
	 * d'erreur du cadriciel.
	 */
	static start(container) {

		MapScene.stop();

		// Le conteneur tel que la page l'a rendu, avant que la scène n'y pose ses écouteurs : restart() repart de lui
		MapScene.pristine = container.cloneNode(true);

		const scene = new MapScene(container);
		MapScene.current = scene;

		scene.resumed = MapScene.resumed;
		MapScene.resumed = null;

		Promise.resolve()
			.then(() => scene.open())
			.catch(error => {

				// Une scène fermée par une navigation pendant son chargement ne parle plus : la page a changé
				if(scene.closed) {
					return;
				}

				scene.close();
				MapScene.current = null;

				// Le message ne se lit pas sous un logo qui bat encore
				scene.wait.remove();

				console.error(error);
				Lime.Alert.showStaticError(container.dataset.error);

			});

	}

	static stop() {

		if(MapScene.current !== null) {
			MapScene.current.close();
			MapScene.current = null;
		}

	}

	/**
	 * La scène remontée sur `fresh`, un conteneur comme la page le rend, au jour `day` de la frise. close() libère ce que la scène a créé, pas
	 * les écouteurs qu'elle a posés sur les nœuds de la page : ses enfants laissent la place à ceux de `fresh`. Le conteneur reste, parce
	 * qu'il est l'élément du plein écran, qu'un nœud remplacé ferait quitter. `resumed` est ce que la scène neuve reprend de celle d'avant
	 * (`suspend()`).
	 */
	static restart(fresh, day, resumed) {

		const container = MapScene.current.container;
		const { activeElement: held } = document;
		const control = (container.contains(held) && held.matches(':focus-visible')) ? held.getAttributeNames().find(name => name.startsWith('data-scene-')) : undefined;

		MapScene.stop();

		container.dataset.scene = fresh.dataset.scene;
		container.replaceChildren(...fresh.childNodes);
		container.qs('[data-scene-day]').value = day;

		// Le clavier retrouve le contrôle qu'il tenait, ou la liste des saisons quand la flèche ne mène plus nulle part
		if(control !== undefined) {
			const twin = container.qs('['+ control +'="'+ held.getAttribute(control) +'"]');
			(twin?.disabled ? container.qs('[data-scene-seasons]') : twin)?.focus({ preventScroll: true });
		}

		MapScene.resumed = resumed;
		container.parseRender();

	}

	static smooth(a, b, x) {
		const k = Math.max(0, Math.min(1, (x - a) / (b - a)));
		return k * k * (3 - 2 * k);
	}

	// Les dates du socle sont des textes 'AAAA-MM-JJ', lus en UTC : un passage à l'heure d'été ne décale aucun jour
	static addDays(date, days) {
		return new Date(Date.parse(date) + days * 86400000).toISOString().slice(0, 10);
	}

	static daysBetween(from, to) {
		return SeriesSheet.daysBetween(from, to);
	}

	// Un abri que `straighten()` laisse sans bâche passe en plein champ pour `MapSceneField`, mais son jardin reste sous abri :
	// il garde la terre ombrée et les fleurs de l'abri, comme ses planches (`bed.greenhouse`)
	static sheltered(entry) {
		return entry.plot.mode === 'greenhouse' || entry.bare === true;
	}

	// Un bruit de valeur entre 0 et 1, le même à chaque lecture : le bord des lieux et celui du paysage ondulent par lui
	static noise(x, y) {
		const h = (i, j) => { const v = Math.sin(i * 127.1 + j * 311.7) * 43758.5453; return v - Math.floor(v); };
		const i = Math.floor(x), j = Math.floor(y); let f = x - i, k = y - j; f = f * f * (3 - 2 * f); k = k * k * (3 - 2 * k);
		return (h(i, j) * (1 - f) + h(i + 1, j) * f) * (1 - k) + (h(i, j + 1) * (1 - f) + h(i + 1, j + 1) * f) * k;
	}

	// Un travail de `count` pas, `each(i)` pour chacun, qui rend la main tous les `size` pas : la page dessine entre deux
	static *slices(count, size, each) {
		for(let i = 0; i < count; i++) {
			each(i);
			if(i % size === size - 1) yield;
		}
	}

	// Un travail par tranches fait d'une traite, et ce qu'il rend
	static through(steps) {
		let step = steps.next();
		while(step.done === false) step = steps.next();
		return step.value;
	}

	static push(map, key, value) {

		if(map.has(key) === false) {
			map.set(key, []);
		}

		map.get(key).push(value);

	}

	constructor(container) {

		this.container = container;
		this.closed = false;

		// La page publique (`ScenePublicUi::get()`) n'a que la frise, le plein écran et les ruines : ni décor, ni calques, ni photo,
		// ni fiche, rien de ce qui demande un compte
		this.public = (container.dataset.public === 'true');

		// Le logo qui bat jusqu'à la première image (DesignUi::getLogoWait()), que restart() rend avec le reste du conteneur
		this.wait = container.qs('.util-logo-wait');
		this.drawn = false;

		this.renderer = null;
		this.labels = null;
		this.controls = null;
		this.observer = null;
		this.scene = null;
		this.camera = null;
		this.crops = null;
		this.detail = null;
		this.crew = null;
		this.decor = null;
		this.limits = null;
		this.season = null;
		this.sun = null;
		this.hemisphere = null;
		this.materials = null;
		this.player = null;
		this.disposables = [];

		this.zone = null;
		this.species = null;
		this.week = null;
		this.day = 0;
		this.dayAt = 0;

		this.plotLabels = [];
		this.bedLabels = [];
		this.bedsSmall = false;
		this.declutterAt = 0;
		this.covers = [];
		// Les écriteaux d'abri se placent à l'échelle du cadrage d'ouverture : les images rendues avant lui n'ont pas encore sa taille
		this.openingFramed = false;
		// Une scène remontée par restart() reprend la vue, la zone et la pose de celle d'avant au lieu de son survol d'ouverture
		this.resumed = null;
		this.outline = { mesh: null, edges: [], thickness: 0, side: null };
		this.speciesShown = null;
		this.speciesChosen = null;
		this.speciesList = null;
		// La saison demandée à la frise, le temps que sa réponse arrive
		this.wanted = null;
		this.texts = null;

		this.films = null;
		this.geometry = null;
		this.selected = null;
		this.spans = new Map();
		this.sheet = null;
		this.marker = null;
		this.markerAt = null;
		this.sparks = null;
		this.standing = null;
		this.bubbles = null;
		this.harvestWeeks = null;
		this.centers = null;
		this.photo = false;
		this.record = null;
		this.months = null;
		this.onKey = null;
		this.onFullscreen = null;

		this.ambience = null;
		this.boards = null;
		this.sign = null;
		this.meadow = null;
		this.insects = null;
		this.antics = null;
		this.fauna = null;
		this.swallows = null;
		this.hens = null;
		// La coupe entre deux lieux, que la scène montre dès sa première image, et null quand la structure tient en un seul (`lay()`)
		this.break = null;
		this.landscape = null;
		this.landscaped = false;
		// La personne a éteint le paysage que sa structure a, ou il n'a rien rendu (`gathered`)
		this.landscapeOff = false;
		// Le plan dont le paysage est allumé s'ouvre sur toute la structure, et non sur le coin le plus vivant du jour (`openWhole()`)
		this.opensWhole = false;
		// La vue que le paysage fera reculer ou recadrer dès qu'il se verra (`followLandscape()`) : celle du moment où l'utilisateur l'allume,
		// ou celle de toute la structure cadrée avant qu'il ne soit monté, à l'ouverture comprise (`frameChosen()`). `whole` dit qu'elle
		// montre toute la structure
		this.landscapeView = null;
		// Le paysage allumé n'a rien rendu à lire
		this.landscapeMissing = false;
		// Un doigt ou un bouton de souris tient la vue
		this.held = false;
		// La dernière vue de toute la structure que `frameChosen()` a cadrée, et la place qu'elle avait alors (`wholeRoom()`). Une parcelle choisie
		// dans la liste l'efface
		this.wholeView = null;
		// Le paysage s'est vu avant de s'éteindre, et la vue est restée en place : rallumé, il ne la fait plus reculer, jusqu'au prochain
		// cadrage choisi dans la liste (`frameChosen()`)
		this.landscapeSeen = false;
		this.shown = null;

		this.ruins = null;
		this.hold = null;
		this.field = null;

	}

	open() {

		const plan = JSON.parse(this.container.dataset.scene);
		const target = this.container.qs('[data-scene-directory]');

		this.texts = JSON.parse(this.container.qs('[data-scene-sheet]').dataset.texts);

		// Le paysage allumé se demande avec le reste, sans attendre la scène qu'il rejoindra (`mountLandscape()`)
		this.container.qs('[data-scene-landscape]', () => {
			if(MapSceneLandscape.shown(this.container)) {
				MapSceneLandscape.load(this.container).catch(() => {});
			}
		});

		return Promise.all([SceneLoader.loadCrop(target, [
			'species.get',
			'species.woody',
			'crop.models',
			'crop.thinned',
			'crop.flowered',
			'crop.layout',
			'crop.scatter',
			'crop.material',
			'crop.pool',
			'crop.tint',
			'crop.ridge',
			'crop.ridgeGeometry',
			'crop.placeRidges',
			'fruit.shapes',
			'fruit.material',
			'fruit.place',
			'fruit.registry',
			'fruit.harvestedWhole',
			'fruit.underground',
			'fruit.picked',
			'fruit.heap',
			'stage.timeline',
			'stage.at',
			'stage.monday',
			'stage.week',
			'figure.assemble',
			'figure.prop',
			'figure.pose',
			'figure.hold',
			'building.build',
			'building.uploaded'
		]), SceneCrew.prepare(target, plan)]).then(([socle, avatars]) => {

			// La page a pu changer pendant le chargement
			if(this.closed) {
				return;
			}

			this.draw(socle, plan, target, avatars);

		});

	}

	draw(socle, source, target, avatars) {

		const { THREE, addons } = socle;
		// Les abris dont la donnée se contredit se redressent comme au bourg : le plan monté perd les places des planches retirées
		const { plan, geometry } = ScenePlanGeometry.straighten({ ...source, cut: true });

		// Le relief se pose une fois, avant tout ce qui se pose sur le sol, et seulement s'il est allumé : l'éteindre ou l'allumer
		// remonte la scène (MapScene.restart()). Le visiteur n'a pas la carte des calques qui l'éteint, et dont la clé de stockage
		// porte la structure et l'utilisateur : il le voit toujours
		if(plan.relief !== null && (this.public || MapSceneRelief.shown(this.container))) {

			geometry.relief = MapSceneRelief.build(plan.relief, geometry);

			if(geometry.relief !== null) {
				this.disposables.push(geometry.relief);
			}

		}

		this.geometry = geometry;

		// Un téléphone dessine moins de pixels et une ombre plus grossière : le lissage des bords et une carte d'ombre de 4096 px y
		// coûtent plus qu'ils ne se voient
		const mobile = matchMedia('not all and (min-width: 768px), (pointer: coarse)').matches;

		const canvas = document.createElement('canvas');
		target.append(canvas);

		this.renderer = new THREE.WebGLRenderer({ canvas, antialias: mobile === false });
		this.renderer.setPixelRatio(Math.min(window.devicePixelRatio, mobile ? 1.5 : 2));
		// L'ombre se recalcule quand les cultures ou le cadre changent, pas à chaque image : la refaire au vent doublerait
		// les triangles dessinés pour un balancement qui ne se voit pas dans l'ombre. Le filtrage simple suffit à l'ombre d'une
		// structure entière vue de haut, où l'adoucissement des bords ne se distingue pas
		this.renderer.shadowMap.enabled = true;
		this.renderer.shadowMap.type = THREE.PCFShadowMap;
		this.renderer.shadowMap.autoUpdate = false;

		this.labels = new addons.CSS2DRenderer();
		this.labels.domElement.className = 'map-scene-labels';
		target.append(this.labels.domElement);

		this.season = new MapScenePlanSeason(THREE);

		this.scene = new THREE.Scene();
		this.ambience = new MapSceneAmbience(THREE, this.scene, plan);
		this.disposables.push(this.ambience);

		this.sun = new THREE.DirectionalLight();
		this.sun.castShadow = true;
		this.sun.shadow.mapSize.set(mobile ? 1024 : 4096, mobile ? 1024 : 4096);
		this.sun.shadow.bias = -.0004;
		this.sun.shadow.normalBias = .04;
		this.hemisphere = new THREE.HemisphereLight('#dcefff', '#93a06c');
		this.scene.add(this.hemisphere, this.sun, this.sun.target);

		// Les quatre paliers d'ombrage du toon : le relief se lit par eux, pas par une matière. Resserrés vers le clair, ils gardent
		// le relief sans assombrir la face à l'ombre d'un plan de jour très clair
		const ramp = new THREE.DataTexture(new Uint8Array([150, 192, 228, 255]), 4, 1, THREE.RedFormat);
		ramp.minFilter = THREE.NearestFilter;
		ramp.magFilter = THREE.NearestFilter;
		ramp.needsUpdate = true;

		// Les mêmes paliers, fondus l'un dans l'autre, pour les cultures seules : un pied arrondi se lit par un dégradé, quand une
		// marche franche y dessine des bandes. La terre, le décor et les bâtiments gardent les marches
		const rampCrops = new THREE.DataTexture(new Uint8Array([150, 192, 228, 255]), 4, 1, THREE.RedFormat);
		rampCrops.minFilter = THREE.LinearFilter;
		rampCrops.magFilter = THREE.LinearFilter;
		rampCrops.needsUpdate = true;

		const materials = {};
		materials.ground = new THREE.MeshToonMaterial({ gradientMap: ramp });
		materials.soil = new THREE.MeshToonMaterial({ gradientMap: ramp });
		materials.soilGreenhouse = new THREE.MeshToonMaterial({ gradientMap: ramp });

		this.grassStep = { value: 0 };
		this.bedFrame = { value: 0 };
		this.grassZones = MapScene.grassZones(THREE);

		MapScene.grassTexture(materials.ground, this.grassStep, this.grassZones);
		MapScene.bedTexture(THREE, materials.soil, this.bedFrame);
		MapScene.bedTexture(THREE, materials.soilGreenhouse, this.bedFrame, MapScene.GREENHOUSE_SHADE);

		this.materials = materials;
		plan.terrain = MapScene.readTerrain(plan.terrain);
		this.setTerrain(plan.terrain);

		// Le liseré prend le bois clair des écriteaux, que la feuille de la scène tient
		materials.outline = new THREE.MeshBasicMaterial({ color: getComputedStyle(this.container).getPropertyValue('--map-scene-cream').trim(), polygonOffset: true, polygonOffsetFactor: -2, polygonOffsetUnits: -2 });

		// Tenus à part des maillages : une structure sans serre ne pose aucun maillage sur la terre de serre
		this.disposables.push(ramp, rampCrops, ...Object.values(materials));

		// Un disque de rayon 1, que resize() pose sur la structure et que la boucle des images taille sur le plus grand recul
		const ground = new THREE.Mesh(new THREE.CircleGeometry(1, 64), materials.ground);
		ground.rotation.x = -Math.PI / 2;
		ground.position.y = -.02;
		ground.receiveShadow = true;
		this.scene.add(ground);

		// Le sol drapé prend la place du disque, et sa matière : le disque n'a pas les altitudes que le nuanceur du relief lit
		if(geometry.relief !== null) {

			ground.visible = false;

			const draped = new THREE.Mesh(geometry.relief.ground(THREE, geometry, materials.ground), materials.ground);
			draped.position.y = -.02;
			draped.receiveShadow = true;
			this.scene.add(draped);

		}

		this.films = new MapSceneFilms(THREE, canvas, () => this.camera, event => this.target(this.ground(canvas, event), geometry) !== null);
		this.disposables.push(this.films);

		const wind = this.wind = { value: 0 };

		// Le champ se dessine sans l'écran : la feuille de pose, la carte des calques et les gestes s'y ajoutent plus bas
		this.field = new MapSceneField({
			socle, plan, geometry,
			parent: this.scene,
			gradientMap: ramp,
			gradientMapCrops: rampCrops,
			wind,
			soil: materials.soil,
			soilGreenhouse: materials.soilGreenhouse,
			shelter: () => this.films.add(this.ambience.film),
			arches: this.ambience.arches,
			spacing: 1,
			// Les pastilles des tuyaux se placent par `MapSceneDecor.attach()`, que la page publique n'appelle pas
			diameterLabel: this.public ? null : this.container.dataset.diameterLabel,
			avatars,
			calm: MapScene.WIND_CALM,
			zoneSoil: true,
			changed: () => {
				this.renderer.shadowMap.needsUpdate = true;
				// Ce que pèse le décor compte dans le plafond de la scène, et le modèle d'un élément importé arrive après le compte du jour
				this.detail?.renew();
				// Le champ pose le décor en se construisant, avant que le pré n'existe : le pré lit alors ce décor à sa première image
				this.meadow?.changed();
				this.landscape?.changed();
				this.break?.changed();
			}
		});
		this.disposables.push(this.field);

		this.crops = this.field.crops;
		this.detail = new MapSceneDetail({ THREE, socle, scene: this.scene, crops: this.crops, landscape: () => this.landscape });
		this.disposables.push(this.detail);
		this.decor = this.field.decor;
		this.crew = this.field.crew;

		// Les contours se posent sur le sol que le décor vient de creuser sous ses étendues d'eau, par le drapé de ses propres lignes
		this.limits = new MapSceneLimits({ THREE, geometry, ground: (positions, a, b, lift) => this.decor.groundLine(positions, a, b, lift), parent: this.scene });
		this.disposables.push(this.limits);

		// Un nom d'abri ne se pose pas sur une planche : devant le pignon vu de la caméra d'ouverture s'il y tient, sinon devant l'autre
		// pignon, où il se dresse au-dessus de son ancre pour s'écarter de la bâche. S'il couvre une planche aux deux places, il reste
		// devant le pignon vu
		const G = ScenePlanGeometry;
		const towardEye = G.norm(MapScene.OPENING_EYE);
		const acrossEye = { x: -towardEye.n, n: towardEye.x };
		const eyeSlope = 1 / G.length(MapScene.OPENING_EYE);
		const eyeSine = eyeSlope / Math.hypot(1, eyeSlope);

		const rectsOverlap = (a, b) => [a.u, a.w, b.u, b.w].every(axis => {
			const pa = geometry.corners(a).map(q => G.dot(q, axis));
			const pb = geometry.corners(b).map(q => G.dot(q, axis));
			return Math.max(...pa) > Math.min(...pb) && Math.max(...pb) > Math.min(...pa);
		});

		// Une vue orthographique rabat l'écriteau sur le sol le long du regard : sa hauteur à l'écran y devient une profondeur, et son
		// ancre levée tombe un peu plus loin de la caméra que le point qu'elle surplombe
		const greenhouseSignFootprint = (anchor, [width, height], pixelsPerMeter, hangs) => {
			const meters = width / pixelsPerMeter;
			const depth = height / (pixelsPerMeter * eyeSine);
			const ground = G.sub(anchor, G.mul(towardEye, MapScene.GREENHOUSE_SIGN_LIFT / eyeSlope));
			return { origin: G.sub(G.sub(ground, G.mul(acrossEye, meters / 2)), G.mul(towardEye, hangs ? 0 : depth)), u: towardEye, w: acrossEye, length: depth, width: meters };
		};

		for(const { plot, rectangle, bare } of geometry.plots.values()) {

			// Un jardin qui couvre sa zone n'a pas de nom à lui, et un jardin de plein champ a sa pancarte (`MapSceneBoards`) : seul un
			// abri garde son nom en écriteau, posé au sol devant son pignon, même quand `straighten()` le laisse sans bâche. Le
			// visiteur ne reçoit pas les noms des jardins
			if(plot.zoneFill || (plot.mode !== 'greenhouse' && bare !== true) || plot.name === null) {
				continue;
			}

			const element = document.createElement('div');
			element.className = 'map-scene-label map-scene-label-plot';
			element.textContent = plot.name;

			// Le pignon se choisit d'après la caméra d'ouverture, une fois pour toutes : l'écriteau ne change pas de côté quand la vue tourne
			const end = (G.dot(rectangle.u, MapScene.OPENING_EYE) > 0) ? 1 : 0;
			const [seen, hidden] = [end, 1 - end].map(e => G.add(rectangle.origin, G.add(G.mul(rectangle.u, e * rectangle.length + (e ? 1 : -1) * MapScene.GREENHOUSE_SIGN_OUT), G.mul(rectangle.w, rectangle.width / 2))));

			const label = new addons.CSS2DObject(element);
			label.position.set(seen.x, geometry.height(seen.x, seen.n) + MapScene.GREENHOUSE_SIGN_LIFT, -seen.n);
			// L'écriteau pend sous son ancre : centré sur elle, sa moitié haute remontait sur les planches du bout de l'abri, qu'un pignon
			// tourné vers la caméra place toujours au-dessus de lui à l'écran
			label.center.set(.5, 0);
			label.userData = { size: null };
			// Sa taille ne se lit qu'une fois dans la page : le pignon se tranche au premier rendu qui suit le survol d'ouverture, à l'échelle de
			// ce cadrage. Rapprocher la vue rapetisse ensuite l'emprise, donc rien de ce qu'elle évitait ne se recouvre
			label.onAfterRender = () => {

				if(this.openingFramed === false || this.ambience.intro !== null) {
					return;
				}

				label.onAfterRender = () => {};

				const size = [element.offsetWidth, element.offsetHeight];
				const pixelsPerMeter = canvas.clientHeight * this.camera.zoom / (2 * MapScene.FRUSTUM);
				const covers = footprint => geometry.beds.some(bed => rectsOverlap(bed, footprint));

				if(covers(greenhouseSignFootprint(seen, size, pixelsPerMeter, true)) === false || covers(greenhouseSignFootprint(hidden, size, pixelsPerMeter, false))) {
					return;
				}

				label.position.set(hidden.x, geometry.height(hidden.x, hidden.n) + MapScene.GREENHOUSE_SIGN_LIFT, -hidden.n);
				label.center.set(.5, 1);
				this.declutterAt = 0;

			};
			this.scene.add(label);
			this.plotLabels.push(label);

		}

		this.drawBedLabels(THREE, addons, geometry);

		this.camera = new THREE.OrthographicCamera(-1, 1, 1, -1, -5000, 5000);

		// L'axe de visée, que la boucle de rendu relit à chaque image sans rien allouer
		this.sight = new THREE.Vector3();

		this.controls = new addons.MapControls(this.camera, canvas);
		this.controls.enableDamping = true;
		// Plus nerveux que les réglages par défaut : l'amortissement rend la main plus vite, et un geste couvre près du double de carte
		this.controls.dampingFactor = .14;
		this.controls.panSpeed = 1.8;
		this.controls.rotateSpeed = 1.6;
		this.controls.zoomSpeed = 1.9;
		this.controls.maxPolarAngle = Math.PI / 2.4;
		this.controls.zoomToCursor = true;
		this.controls.addEventListener('start', () => {
			this.held = true;
		});
		this.controls.addEventListener('end', () => {
			this.held = false;
			this.bubbles.loosen();
		});
		this.controls.addEventListener('change', () => {

			this.seat();
			this.crops.face(this.camera);

			// La carte d'ombre ne couvre que les abords du point regardé : le soleil suit ce point, par pas de dix mètres, la carte
			// gardant trente mètres de marge autour de ce qui se cadre
			const moved = this.controls.target.clone().sub(this.sun.target.position);

			if(moved.lengthSq() >= 100) {
				this.sun.position.add(moved);
				this.sun.target.position.add(moved);
				this.renderer.shadowMap.needsUpdate = true;
			}

		});

		// Une étendue d'eau posée ou retirée change le sol
		this.decor.carved = () => {
			this.limits.draw();
			this.boards?.reseat();
		};

		// attach() relie le décor à la carte des calques et à la pose, que le visiteur n'a pas : son décor se dessine sans écran, comme
		// celui du bourg
		if(this.public === false) {

			this.decor.attach({
				container: this.container,
				canvas,
				camera: this.camera,
				controls: this.controls,
				crew: this.field.crewGroup,
				switched: () => {
					this.ambience.landIntro();
					this.turnBreak();
					this.spanLandscape(THREE);
					this.setPosing(THREE);
				},
				terrain: terrain => {
					this.setTerrain(terrain);
					this.meadow.choose(terrain.meadow);
					this.light(this.date(plan));
				},
				// Le terrain d'une parcelle, dont chaque valeur null reprend celle de la structure : sa terre et son herbe se repeignent sur
				// place, ses cultures refont leurs bandes au rendu qui suit
				zoneTerrain: (zone, terrain) => {
					this.field.paintSoil(zone, MapScene.readSoil(terrain.soil));
					this.meadow.choose(terrain.meadow, zone);
					this.meadow.chooseGrass(terrain.grass, zone);
					this.show(plan);
				}
			});

		}

		this.camera.position.set(MapScene.OPENING_EYE.x * MapScene.OPENING_DISTANCE, MapScene.OPENING_DISTANCE, -MapScene.OPENING_EYE.n * MapScene.OPENING_DISTANCE);
		this.camera.lookAt(0, 0, 0);

		// La vue d'ensemble se serre sur les planches et les jardins tracés, sans le pré des zones ; une structure qui ne dessine ni
		// l'un ni l'autre se cadre sur ses zones
		const tight = geometry.beds.flatMap(bed => geometry.corners(bed)).concat([...geometry.plots.values()].filter(({ drawn }) => drawn).flatMap(({ points }) => points));
		const everything = (tight.length > 0) ? tight : [...geometry.zones.values()].flat();

		const span = this.span(THREE, geometry.beds.length > 0 ? geometry.beds.flatMap(bed => geometry.corners(bed)) : [...geometry.zones.values()].flat());
		// Le plancher du zoom est le plus large des cadrages que la scène propose : toute la structure, ou une zone sans planche,
		// qui se cadre sur son contour et peut déborder des planches de toutes les autres
		const bare = [...geometry.zones.entries()].filter(([id]) => geometry.beds.some(bed => bed.zone === id) === false).map(([, points]) => points);
		this.everything = everything;
		// Paysage allumé, elle se serre sur le tracé des parcelles, avec ce qui en déborde. Il se lit tous les cinq mètres : entre deux sommets, un
		// côté passerait sous un bouton
		this.parcels = tight.concat([...geometry.zones.values()].flatMap(zone => zone.flatMap((a, i) => {
			const b = zone[(i + 1) % zone.length], steps = Math.max(1, Math.ceil(ScenePlanGeometry.length(ScenePlanGeometry.sub(b, a)) / 5));
			return Array.from({ length: steps }, (_, k) => ScenePlanGeometry.lerp(a, b, k / steps));
		})));
		this.framings = [everything, ...bare].map(points => this.span(THREE, points));
		this.framingReach = this.span(THREE, geometry.land.islands.flatMap(island => island.reach));
		this.spanLandscape(THREE);

		// La vue d'ouverture : le coin le plus vivant du jour, ou toute la structure un jour sans culture, en plusieurs lieux ou avec le paysage
		let opening = null;

		// Ce que la vue couvre du pré autour de sa cible, à l'inclinaison la plus rasante
		const reach = zoom => MapScene.FRUSTUM / zoom * Math.hypot(canvas.clientWidth / canvas.clientHeight, 1 / Math.cos(this.controls.maxPolarAngle));
		// Le rayon du pré : au plus grand recul, la vue va d'un bout à l'autre de la structure, ou du paysage allumé, sans en voir le bord
		const meadow = () => {
			const { x, n, radius } = this.spread ? this.framingLandscape : span;
			return reach(this.zoomFloor(MapScene.USABLE_LEAST, true)) + Math.hypot(x - span.x, n - span.n) + radius * 1.5 + 50;
		};

		const resize = () => {

			const width = canvas.clientWidth;
			const height = canvas.clientHeight;

			if(width === 0 || height === 0) {
				return;
			}

			// La part que la frise laisse se mesure avant que le rendu ne change de taille, faute de quoi la mesure recalcule toute la page
			const usable = this.usable();

			this.renderer.setSize(width, height, false);
			this.labels.setSize(width, height);
			this.insects.resize();
			this.fauna.resize();

			const aspect = width / height;
			Object.assign(this.camera, { left: -MapScene.FRUSTUM * aspect, right: MapScene.FRUSTUM * aspect, top: MapScene.FRUSTUM, bottom: -MapScene.FRUSTUM });

			this.controls.maxZoom = MapScene.ZOOM_MAX * MapScene.FRUSTUM * 2 / height;
			const beyond = (this.boundZoom(usable) && opening === null);

			// Le pré se centre sur la structure telle que les îlots rapprochés la posent, et non sur l'origine du plan, que le
			// rapprochement peut laisser loin d'elle
			ground.position.x = span.x;
			ground.position.z = -span.n;

			// Le premier cadrage seulement : ensuite, la vue appartient à l'utilisateur
			if(opening !== null) {

				// Les pancartes et l'enseigne se posent face aux parcelles, même quand la vue recule ensuite (`openWhole()`)
				if(opening === everything) {
					this.frameChosen(THREE, false);
				} else {
					this.frame(THREE, opening);
				}

				// Le décor par défaut ne suit ni ce premier cadrage, qui change avec la semaine d'ouverture, ni les pancartes, que la page
				// publique n'a pas : il se tire avant elles. Les pancartes et l'enseigne se posent face au cadrage et l'évitent, comme
				// un décor posé, puis le survol part de lui
				this.field.byDefault(plan);

				this.boards = new MapSceneBoards({ THREE, addons, plan, geometry, camera: this.camera, controls: this.controls, decor: this.decor, parent: this.scene, gradientMap: ramp });
				this.disposables.push(this.boards);
				this.decor.boards = this.boards.boards;

				this.sign = new MapSceneSign({ THREE, addons, plan, geometry, camera: this.camera, controls: this.controls, opening, crops: this.crops, boards: this.boards, decor: this.decor, parent: this.scene, gradientMap: ramp });
				this.disposables.push(this.sign);
				this.decor.sign = this.sign.place;

				// Posée derrière les planches, l'enseigne sortirait par le haut de la vue d'ensemble, sous les boutons : elle entre dans
				// son cadrage et dans le plancher du zoom
				everything.push(...this.sign.footprint);
				this.framings[0] = this.span(THREE, everything);
				// Le décor par défaut et l'enseigne élargissent la terre des lieux
				this.spanLandscape(THREE);
				this.controls.minZoom = this.zoomFloor(usable, this.decor.active);

				this.renderer.shadowMap.needsUpdate = true;

				if(this.opensWhole || this.spread) {
					this.openWhole(THREE, usable);
				}

				this.break = MapSceneBreak.of(this);

				// Une scène remontée par restart() garde la vue de celle d'avant, que le survol lui ferait quitter
				if(this.resumed === null) {
					this.ambience.startIntro(this.camera, this.controls);
				}

				if(this.resumed !== null) {
					this.resume(THREE, plan, geometry);
				}

				this.openingFramed = true;

				opening = null;

			}

			if(beyond) {
				this.frameChosen(THREE);
			}

		};

		this.prepareHarvests(plan);

		// Le visiteur n'a pas de fiche, et rien ne se choisit sur sa scène (pick())
		if(this.public === false) {

			this.sheet = new MapSceneSheet({
				container: this.container,
				texts: this.texts,
				plan,
				crops: this.crops,
				weekText: date => this.weekText(plan, date),
				chosen: target => this.choose(plan, target),
				closed: () => this.choose(plan, null)
			});
			this.disposables.push(this.sheet);

		}

		this.marker = new THREE.Mesh(new THREE.OctahedronGeometry(.6, 0).scale(1, 1.6, 1), new THREE.MeshToonMaterial({ color: MapScene.MARKER_COLOR, emissive: MapScene.MARKER_GLOW, gradientMap: ramp }));
		this.marker.visible = false;
		this.scene.add(this.marker);
		this.disposables.push(this.marker.material);

		this.sparks = new MapSceneSparks(THREE, this.scene);
		this.disposables.push(this.sparks);

		this.bubbles = new MapSceneBubbles(addons, this.scene, canvas, () => this.covers, geometry);
		this.disposables.push(this.bubbles);

		this.still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		this.ruins = new MapSceneRuins({
			THREE,
			parent: this.scene,
			gradientMap: ramp,
			shadow: () => {
				this.renderer.shadowMap.needsUpdate = true;
			},
			still: this.still
		});
		this.disposables.push(this.ruins);

		this.ruinSound = new MapSceneRuinsSound();
		this.disposables.push(this.ruinSound);

		// Ni pendant la pose du décor, qui a ses propres gestes, ni en mode photo, qui n'en a aucun
		this.hold = new MapSceneHold({
			container: this.container,
			canvas,
			tools: this.container.qs('[data-scene-ruins-tools]'),
			bar: this.container.qs('.map-scene-bar'),
			timeline: this.container.qs('.map-scene-timeline'),
			aim: event => this.aimRuin(canvas, event, plan, geometry),
			measure: target => MapSceneRuins.measure(THREE, target),
			mark: (target, glow, tremble) => this.ruins.mark(target, glow, tremble),
			prepare: target => this.ruins.prepare(target),
			forget: target => this.ruins.forget(target.key),
			choose: (kind, target) => {
				this.ruinSound.play(kind);
				this.ruins.begin(kind, target, performance.now());
			},
			enabled: () => (this.decor.active !== true && this.photo === false)
		});
		this.disposables.push(this.hold);

		opening = this.bind(THREE, plan, geometry, everything);

		this.ambience.gust(this.crops.material);
		this.ambience.gust(this.crops.leafMaterial);

		// « Moins d'animations » laisse les arbres et les haies droits, sans la rafale figée que gardent les cultures
		if(this.still === false) {
			this.ambience.lean(this.decor, this.wind);
		}

		for(const material of [this.crops.material, this.crops.leafMaterial, this.crops.fruitMaterial]) {
			MapScene.saturate(material);
		}

		this.meadow = new MapSceneMeadow({ THREE, plan, geometry, decor: this.decor, material: materials.ground, grassZones: this.grassZones, parent: this.scene, gradientMap: ramp });
		this.disposables.push(this.meadow);

		this.insects = new MapSceneInsects({ THREE, addons, crops: this.crops, meadow: this.meadow, geometry, scale: this.crew.scale, canvas, covers: () => this.covers, parent: this.scene, gradientMap: ramp });
		this.disposables.push(this.insects);

		this.antics = new MapSceneAntics({ THREE, addons, socle, crops: this.crops, crew: this.crew, decor: this.decor, geometry, parent: this.scene, gradientMap: ramp });
		this.disposables.push(this.antics);

		this.fauna = new MapSceneFauna({ THREE, socle, crew: this.crew, decor: this.decor, crops: this.crops, geometry, ambience: this.ambience, canvas, covers: () => this.covers, parent: this.scene });
		this.disposables.push(this.fauna);

		this.swallows = new MapSceneSwallows({ THREE, socle, material: this.crew.material, geometry, parent: this.scene });
		this.disposables.push(this.swallows);

		this.hens = new MapSceneHens({ THREE, socle, material: this.crew.material, geometry, decor: this.decor, meadow: this.meadow, fauna: this.fauna, landscape: () => this.landscape, still: this.still, parent: this.scene });
		this.disposables.push(this.hens);

		// Le réglage « moins d'animations » du système : ce qui bouge tout seul se tient posé
		for(const moving of [this.crew, this.insects, this.fauna]) {
			moving.still = this.still;
		}

		this.observer = new ResizeObserver(resize);
		this.observer.observe(canvas);
		resize();

		// Ce que la rangée des réglages et la frise couvrent du canevas se mesure quand l'une d'elles change de taille, la lecture étant
		// fraiche à ce moment-là : le tri des noms n'a alors aucune mise en page à relire
		const covers = new ResizeObserver(() => {
			this.covers = this.measureCovers();
			this.refitWhole();
			this.declutterAt = 0;
			this.bubbles.loosen();
		});
		[canvas, ...this.container.qsa('.map-scene-zone, .map-scene-screen, .map-scene-timeline')].forEach(element => covers.observe(element));
		this.disposables.push({ dispose: () => covers.disconnect() });

		this.pick(canvas, plan, geometry);

		this.renderer.setAnimationLoop(time => {

			// La première image attend la coupe entre les lieux : rien de ce qu'elle montre ne changera quand le paysage arrivera
			if(this.break?.shown === false) {

				if(this.break.advance(MapSceneBreak.FIRST) === false) {
					return;
				}

				this.lay(this.break);

			}

			const moving = this.controls.update();

			// Le mode photo fige l'équipe : la vue se compose sans qu'un paysan ne sorte du cadre. Le film, tourné en mode photo, montre
			// l'année jouée, et l'équipe y travaille comme pendant la Lecture
			if(this.photo === false || this.record.active) {
				this.crew.update(time);
			} else {
				this.crew.freeze(time);
			}

			this.blow(time);

			// Pendant la lecture, la chute des feuilles avance entre deux jours montrés au lieu d'attendre le suivant. L'image peut porter
			// un instant antérieur au jour qui vient d'être montré : la fraction ne descend pas sous zéro
			this.decor.glide((this.player === null) ? 0 : Math.min(1, Math.max(0, (time - this.dayAt) * this.speed.factor / MapScene.PLAY_DAY)));
			this.sparks.frame();
			this.bubbles.frame(moving);
			// À l'instant zéro, le repère est à mi-hauteur de sa course
			this.drawMarker(this.still ? 0 : time);
			this.films.frame(time);

			// Un déplacement s'arrête avant que le bord du pré n'entre dans la vue. Le paysage éloigne ce bord avec le plancher du zoom. Éteint,
			// le pré ne se resserre qu'à mesure que la vue en revient : repris d'un coup, il la ferait sauter
			const covered = reach(this.camera.zoom);
			const shift = new THREE.Vector3(this.controls.target.x - ground.position.x, 0, this.controls.target.z - ground.position.z);
			const away = shift.length();
			ground.scale.setScalar(Math.max(meadow(), Math.min(ground.scale.x, covered + away)));
			const room = Math.max(0, ground.scale.x - covered);

			if(away > room) {
				const back = shift.multiplyScalar(room / away - 1);
				this.controls.target.add(back);
				this.camera.position.add(back);
			}

			const pixels = canvas.clientHeight * this.camera.zoom / (2 * MapScene.FRUSTUM);
			const labelled = (pixels >= MapScene.LABEL_PIXELS);

			// Pendant la lecture, les noms de planche se retirent : l'œil reste sur les cultures
			const named = (pixels >= MapScene.BED_LABELS_FROM && this.player === null);

			if(this.plotLabels.length > 0 && this.plotLabels[0].visible !== labelled) {
				this.plotLabels.forEach(label => {
					label.visible = labelled;
				});
				this.declutterAt = 0;
			}

			// Le corps change la taille de chaque nom de planche : elle se remesure, et le tri des noms repart
			if(this.bedsSmall !== (pixels < MapScene.BED_LABELS_FULL)) {
				this.bedsSmall = !this.bedsSmall;
				this.container.classList.toggle('map-scene-beds-small', this.bedsSmall);
				this.bedLabels.forEach(label => {
					label.userData.size = null;
				});
				this.declutterAt = 0;
			}

			if(this.bedLabels.length > 0 && this.bedLabels[0].visible !== named) {
				this.bedLabels.forEach(label => {
					label.visible = named;
				});
				this.declutterAt = 0;
			}

			this.drawOutline(MapScene.OUTLINE_PX / pixels);

			// Le survol se pose après MapControls, qui relit la caméra à l'image suivante sans rien garder d'elle
			this.ambience.fly(time, this.camera, this.controls);
			this.ambience.frame(time, this.still);
			this.boards?.frame(this.camera, this.controls);
			this.meadow.frame(this.week);

			// Une corolle est à plat : vue de biais, sa profondeur à l'écran se raccourcit du cosinus de l'inclinaison, la composante
			// verticale de l'axe de visée. Le nuanceur du pré mesure ses fleurs sur cet axe-là, et les fleurs en volume s'effacent au
			// même zoom en lisant la même mesure.
			this.meadow.fade(pixels * Math.abs(this.camera.getWorldDirection(this.sight).y), this.renderer.getPixelRatio());
			this.insects.frame(time, this.shown, this.week, this.camera, this.controls);
			this.antics.frame(this.still ? 0 : time, this.shown, this.week, this.player !== null, this.camera, this.controls);
			this.fauna.frame(time, this.shown, this.week, this.camera, this.controls);
			this.swallows.frame(time, this.shown, pixels, this.still === false && (this.photo === false || this.record.active));
			this.hens.frame(time, pixels, this.camera);
			this.landscape?.frame(time);

			// Sous un paysage, même en cours de montage, la coupe ne change qu'avec lui (`MapSceneLandscape.renew()`)
			if(this.landscape === null) {
				this.break?.renew();
			}

			this.break?.frame(this.camera, canvas);
			this.ruins.frame(time);

			// La secousse d'une bombe ou d'un séisme ne vaut que pour cette image : MapControls ne la relit pas
			this.camera.position.add(this.ruins.shake);

			if(this.detail.frame(time, this.camera)) {
				this.renderer.shadowMap.needsUpdate = true;
			}

			this.renderer.render(this.scene, this.camera);
			this.record?.frame();
			this.labels.render(this.scene, this.camera);
			this.camera.position.sub(this.ruins.shake);

			this.followLandscape();

			if(this.drawn === false) {
				this.drawn = true;
				this.wait.remove();
			}

			this.declutter(time);

		});

	}

	/**
	 * La part de la hauteur du canevas que la frise laisse voir. Posée sur le canevas, elle en couvre le bas, et ce qui est cadré
	 * tient au-dessus d'elle ; sous 768 px, elle passe sous le canevas.
	 */
	/**
	 * Les rectangles que la rangée des réglages et la frise posent sur le canevas, en pixels du canevas. Sous la scène, la frise ne
	 * couvre rien : son rectangle tombe hors du canevas, et aucun nom ne le recoupe.
	 */
	measureCovers(selector = '.map-scene-zone, .map-scene-screen, .map-scene-timeline') {

		const origin = this.renderer.domElement.getBoundingClientRect();

		return [...this.container.qsa(selector)].map(element => {
			const rect = element.getBoundingClientRect();
			return [rect.left - origin.left, rect.top - origin.top, rect.right - origin.left, rect.bottom - origin.top];
		});

	}

	// La taille du canevas, en pixels. Réduit à rien, il garde celle de sa dernière image : une vue ne se cadre pas dans une place nulle
	canvasSize() {
		const { clientWidth: width, clientHeight: height } = this.renderer.domElement;
		return (width === 0 || height === 0) ? this.labels.getSize() : { width, height };
	}

	usable() {

		// Le bas de la scène est couvert par la frise ou, pendant la pose, par la feuille du décor qui la remplace. Celle des deux
		// qui est masquée n'a pas de place à mesurer, et un lecteur sans droit de pose n'a pas de feuille
		const cover = [this.container.qs('.map-scene-timeline'), this.container.qs('[data-scene-decor-sheet]')].find(node => node !== null && node.classList.contains('hide') === false);
		const { height } = this.canvasSize();
		const covered = (cover !== undefined && getComputedStyle(cover).position === 'absolute') ? Math.min(height * (1 - MapScene.USABLE_LEAST), this.renderer.domElement.getBoundingClientRect().bottom - cover.getBoundingClientRect().top) : 0;

		return (height - covered) / height;

	}

	/**
	 * Le nom de chaque planche, en bout de planche. Une planche sur deux d'une même rangée garde une place de repli, plus loin dans
	 * son axe, que le tri des noms prend en petit corps quand deux noms voisins se touchent.
	 */
	drawBedLabels(THREE, addons, geometry) {

		const rows = new Map();

		for(const bed of geometry.beds) {

			if(bed.name === null) {
				continue;
			}

			const element = document.createElement('div');
			element.className = 'map-scene-label map-scene-label-bed';
			element.textContent = bed.name;

			const label = new addons.CSS2DObject(element);
			const end = ScenePlanGeometry.add(bed.origin, ScenePlanGeometry.add(ScenePlanGeometry.mul(bed.u, bed.length + .6), ScenePlanGeometry.mul(bed.w, bed.width / 2)));
			label.position.set(end.x, .4 + geometry.height(end.x, end.n), -end.n);
			label.visible = false;
			label.userData = { bed, size: null, near: label.position.clone(), far: null };
			this.scene.add(label);
			this.bedLabels.push(label);

			const key = Math.round(ScenePlanGeometry.dot(bed.origin, bed.u) / 2) +'|'+ bed.u.x.toFixed(2) +'|'+ bed.u.n.toFixed(2);

			if(rows.has(key) === false) {
				rows.set(key, []);
			}

			rows.get(key).push(label);

		}

		for(const row of rows.values()) {

			row.sort((a, b) => ScenePlanGeometry.dot(a.userData.bed.origin, a.userData.bed.w) - ScenePlanGeometry.dot(b.userData.bed.origin, b.userData.bed.w));

			row.forEach((label, index) => {

				if(index % 2 === 1) {
					const u = label.userData.bed.u;
					label.userData.far = label.position.clone().add(new THREE.Vector3(u.x, 0, -u.n).multiplyScalar(MapScene.BED_LABEL_STEP));
				}

			});

		}

	}

	/**
	 * Deux régimes. Un nom de jardin s'efface devant un autre nom de jardin, et devant les noms de planche qu'il recouvrirait. Les
	 * noms de planche paraissent tous, même quand ils se touchent, une suite de numéros qui se recouvrent se lisant mieux qu'une
	 * suite trouée : en petit corps, ils passent en quinconce dès que deux voisins se recouvrent, et un nom ne se cache que sous
	 * la rangée des réglages ou la frise.
	 *
	 * Les tailles se lisent en une passe quand le contenu ou le corps change, les positions se projettent : aucune lecture de mise
	 * en page à chaque passe, et toutes les écritures viennent après.
	 */
	declutter(now) {

		if(now - this.declutterAt < MapScene.DECLUTTER_EVERY) {
			return;
		}

		this.declutterAt = now;

		const plots = this.plotLabels.filter(label => label.visible);
		const beds = this.bedLabels.filter(label => label.visible);

		const unsized = [...plots, ...beds].filter(label => label.userData.size === null);
		const sizes = unsized.map(label => [label.element.offsetWidth, label.element.offsetHeight]);

		unsized.forEach((label, index) => {
			label.userData.size = sizes[index];
		});

		// La taille posée au dernier resize, et non celle du canevas : les étiquettes viennent d'être déplacées, la relire recalculerait
		// la mise en page
		const { width, height } = this.renderer.getSize(new this.crops.THREE.Vector2());
		const projected = new this.crops.THREE.Vector3();

		const box = (label, air) => {
			label.getWorldPosition(projected).project(this.camera);
			const [w, h] = label.userData.size;
			const x = (projected.x + 1) / 2 * width - w * label.center.x;
			const y = (1 - projected.y) / 2 * height - h * label.center.y;
			return [x - air, y - air, x + w + air, y + h + air];
		};

		const onScreen = b => (b[2] > 0 && b[0] < width && b[3] > 0 && b[1] < height);
		const inFrame = b => (b[0] >= 0 && b[2] <= width && b[1] >= 0 && b[3] <= height);
		const overlap = (a, b) => (a[0] < b[2] && a[2] > b[0] && a[1] < b[3] && a[3] > b[1]);

		// Un nom passé sous la rangée des réglages ou la frise se lirait à moitié
		const covered = b => this.covers.some(cover => overlap(b, cover));

		const spread = level => {

			const boxes = [];

			for(const label of beds) {

				label.position.copy((level > 0 && label.userData.far !== null) ? label.userData.far : label.userData.near);

				const b = box(label, 0);

				if(onScreen(b) && covered(b) === false) {
					boxes.push(b);
				}

			}

			return boxes.every((a, i) => boxes.every((b, j) => j <= i || overlap(a, b) === false));

		};

		// Le quinconce reste posé quand il se recouvre encore
		if(this.bedsSmall) {
			[0, 1].find(spread);
		} else {
			spread(0);
		}

		const hide = new Set();
		const keptPlots = [];
		const keptBeds = [];

		// Un nom de jardin garde deux pixels d'air, un nom de planche aucun
		for(const label of plots) {

			const b = box(label, 2);

			// Un écriteau d'abri entier ou aucun : coupé par le bord du canevas, il se lirait comme un autre nom
			if(inFrame(b) === false || covered(b) || keptPlots.some(kept => overlap(b, kept))) {
				hide.add(label);
			} else {
				keptPlots.push(b);
			}

		}

		for(const label of beds) {

			const b = box(label, 0);

			if(covered(b)) {
				hide.add(label);
			} else if(onScreen(b)) {
				keptBeds.push(b);
			}

		}

		const margin = MapScene.LABEL_BED_MARGIN;

		for(const label of plots) {

			if(hide.has(label) === false && keptBeds.some(kept => overlap(box(label, margin), kept))) {
				hide.add(label);
			}

		}

		for(const label of [...plots, ...beds]) {

			const visibility = hide.has(label) ? 'hidden' : '';

			if(label.element.style.visibility !== visibility) {
				label.element.style.visibility = visibility;
			}

		}

	}

	/**
	 * Le zoom qui fait tenir une emprise vue à l'écran, en mètres, dans la part visible du canevas.
	 */
	fit(width, height, usable) {
		const { left, right, top, bottom } = this.camera;
		return MapScene.filling([left, right, 0, (top - bottom) * usable], width, height);
	}

	// Le même zoom, pour une vue qui montre [gauche, droite, bas, haut] au zoom 1
	static filling([left, right, low, high], width, height) {
		return Math.min((right - left) / Math.max(width, 10), (high - low) / Math.max(height, 10)) * MapScene.FRAME_FILL;
	}

	/**
	 * Met la coupe `cut` à la place de celle qu'on voit. Celle qu'on voit déjà reste telle quelle : ni ses distances ni le fond ne bougent.
	 */
	lay(cut) {

		if(cut === this.break && cut.shown) {
			return;
		}

		if(cut !== this.break) {
			this.break?.leave(cut);
		}

		this.break = cut;
		cut.lay();

	}

	// La terre de chaque lieu se tient au plus près de ses parcelles : le paysage qu'elle portait est éteint. La pose du décor, qui va plus
	// loin, garde la plus grande
	get gathered() {
		return this.landscapeOff && this.decor.active !== true;
	}

	// La coupe suit ce que `gathered` vient de changer. Avant la première image, aucune n'est à remplacer à l'écran
	turnBreak() {

		if(this.break?.shown !== false) {
			this.break?.turn();
		} else if(this.break.near !== this.gathered) {
			this.break.dispose();
			this.break = MapSceneBreak.of(this);
		}

	}

	// La vue tient plus que les planches : le paysage est allumé, ou la structure est en plusieurs lieux, dont la terre se montre sans lui
	get spread() {
		return this.landscaped || this.geometry.land.islands.length > 1;
	}

	// Le tour de ce que la vue la plus large tient. Entre deux lieux, le sol se coupe sur un fond d'herbe (`MapSceneBreak`) : elle recule assez
	// pour la terre entière de chacun, avec ou sans paysage (`gathered`)
	landscapeRims() {

		const { geometry: { land }, decor, sign } = this;

		if(land.islands.length < 2) {
			return land.islands.flatMap(island => ScenePlanLand.swollen(land.moved(island), MapScene.LANDSCAPE_AROUND));
		}

		const { gathered } = this, more = MapScene.LANDSCAPE_BACKDROP - MapSceneBreak.REACH;

		return MapSceneBreak.rims(MapSceneBreak.places(land, decor.elements, sign?.home, gathered).places, MapSceneBreak.lands(gathered).reach + more);

	}

	// Ce que tient la vue de toute la structure en plusieurs lieux ou sous son paysage : ses parcelles, ou, paysage éteint, la terre qui les entoure.
	// Celle d'un long cours d'eau en déborde
	framedWhole() {

		const { geometry: { land }, gathered, parcels } = this;

		if(gathered !== true || land.islands.length < 2) {
			return parcels;
		}

		return ScenePlanGeometry.hull(land.islands.flatMap(island => ScenePlanLand.swollen(land.moved(island), MapSceneBreak.NEAR.reach)));

	}

	/**
	 * Relit l'emprise du paysage, que le plancher du zoom laisse voir entière : à l'ouverture, quand la terre des lieux se resserre ou s'étend
	 * (`gathered`), et quand la pose du décor s'ouvre et se ferme.
	 * Relue à chaque élément posé ou retiré, elle relèverait le plancher sous la vue, qui bougerait.
	 */
	spanLandscape(THREE) {
		this.framingLandscape = { ...this.span(THREE, this.landscapeRims()), gathered: this.gathered };
	}

	/**
	 * L'emprise de la structure, son centre et son rayon en mètres du plan, et sa taille à l'écran, lue dans l'orientation de départ de la caméra : elle ne change pas quand la vue tourne,
	 * et le plancher du zoom qui s'en déduit ne saute donc pas.
	 */
	span(THREE, points) {

		const rest = new THREE.Object3D();
		rest.position.set(300, 300, 300);
		rest.lookAt(0, 0, 0);
		rest.updateMatrixWorld();

		const inverse = rest.matrixWorld.clone().invert();
		const seen = points.map(p => new THREE.Vector3(p.x, this.geometry.height(p.x, p.n), -p.n).applyMatrix4(inverse));

		const xs = points.map(p => p.x);
		const ns = points.map(p => p.n);
		const x = (Math.min(...xs) + Math.max(...xs)) / 2;
		const n = (Math.min(...ns) + Math.max(...ns)) / 2;

		return {
			x,
			n,
			radius: Math.max(10, ...points.map(p => Math.hypot(p.x - x, p.n - n))),
			width: Math.max(10, Math.max(...seen.map(p => p.x)) - Math.min(...seen.map(p => p.x))),
			height: Math.max(10, Math.max(...seen.map(p => p.y)) - Math.min(...seen.map(p => p.y)))
		};

	}

	/**
	 * Le choix de la zone, le curseur des jours, celui de la saison et la lecture. Rend les points de la vue d'ouverture.
	 */
	bind(THREE, plan, geometry, everything) {

		const zone = this.container.qs('[data-scene-zone]');
		const range = this.container.qs('[data-scene-day]');
		const play = this.container.qs('[data-scene-play]');
		const pause = this.container.qs('[data-scene-pause]');

		// Chaque dessin lit la vitesse, pour l'équipe et la lumière : elle se monte avant le premier. Changée pendant la lecture,
		// elle en reprend le battement
		this.speed = new SceneSpeed(this.container, () => {
			if(this.player !== null) {
				pace();
			}
		});

		// Le jour d'ouverture (`SceneLib::getWeekOpen()`, `getDayOpen()`), ou celui que restart() a repris
		this.place(Number(range.value));

		// Une structure dont l'IGN n'a rien rendu n'a pas la ligne « Paysage »
		this.container.qs('[data-scene-landscape]', () => {
			this.opensWhole = MapSceneLandscape.shown(this.container);
			this.landscapeOff = (this.opensWhole === false);
		});

		// Le coin le plus vivant du jour s'ouvre avec sa zone choisie : la liste des cultures ne nomme que ce qu'il montre
		const lively = (this.opensWhole || this.spread) ? null : this.crops.lively(this.date(plan));

		// Une zone tracée seulement : un jardin tracé peut appartenir à une zone qui ne l'est pas, et la liste ne la porte pas
		if(lively !== null && zone?.querySelector('option[value="'+ lively.zone +'"]')) {
			zone.value = String(lively.zone);
			this.zone = lively.zone;
		}

		zone?.addEventListener('change', () => {

			this.zone = (zone.value === '') ? null : Number(zone.value);
			this.show(plan);
			this.frameChosen(THREE);

		});

		range.addEventListener('input', () => {
			this.stopPlaying(plan, play, pause, false);
			this.goDay(plan, Number(range.value));
		});

		// Le navigateur avance la frise d'un jour par flèche ; Page haut et Page bas, qu'il règle à sa façon, y valent une semaine
		range.addEventListener('keydown', event => {

			const days = { PageUp: 7, PageDown: -7 }[event.key];

			if(days !== undefined) {
				event.preventDefault();
				this.stopPlaying(plan, play, pause, false);
				this.goDay(plan, Math.max(0, Math.min(Number(range.max), this.dayIndex() + days)));
			}

		});

		this.bindTimeline(plan, play, pause);
		this.bindSeasons(plan);
		this.bindSpecies(THREE, plan, play, pause);

		// Le visiteur n'a ni photo ni film : `record` reste null
		if(this.public === false) {

			this.record = new MapSceneRecord(this.container, this.renderer.domElement, this.speed, this.months, this.texts.video.replace('{season}', plan.season), {
				rewind: () => {
					this.goDay(plan, 0);
					// Le film s'ouvre sur l'équipe de la première semaine, sans la montrer qui quitte celle de l'écran
					this.crew.finish();
				},
				play: () => play.click(),
				stop: () => this.stopPlaying(plan, play, pause),
				// Le mois se lit sur le jeudi de la semaine jouée : la saison commence et finit dans les années voisines
				at: () => ({
					position: this.dayIndex() / this.months.span,
					month: Number(MapScene.addDays(this.crops.stage.monday(plan.season, this.week), 3).slice(5, 7)) - 1
				})
			});
			this.disposables.push(this.record);

			this.bindPhoto(plan, play, pause);

		}

		const step = () => {

			if(this.dayIndex() === Number(range.max)) {
				this.record?.end();
				this.stopPlaying(plan, play, pause);
				return;
			}

			this.dayAt = performance.now();
			this.goDay(plan, this.dayIndex() + 1);

		};

		// Un battement d'horloge ne change pas de cadence : une vitesse choisie pendant la lecture en lance un autre, à partir du
		// jour montré. `setInterval()` tronque son délai à la milliseconde : arrondi ici, un pas entier que la division par le
		// facteur rend à un rien près (51 ms en 50,999…) ne perd pas une milliseconde par jour
		const pace = () => {
			clearInterval(this.player);
			this.player = setInterval(step, Math.round(MapScene.PLAY_DAY / this.speed.factor));
		};

		play.addEventListener('click', () => {

			// Une lecture lancée sur le dernier jour de la saison repart du début
			if(this.dayIndex() === Number(range.max)) {
				this.place(0);
			}

			SceneSwap.swap([play], [pause], this.container);

			pace();

			this.dayAt = performance.now();
			this.show(plan);

		});

		pause.addEventListener('click', () => this.stopPlaying(plan, play, pause));

		// Le plein écran emporte toute la scène, sélecteur et frise compris. Échap en sort sans passer par le bouton : l'icône bascule
		// sur l'événement du navigateur, pas sur le clic. Un navigateur qui ne le permet pas, Safari sur iPhone, ne montre pas le bouton
		const enter = this.container.qs('[data-scene-fullscreen]');
		const leave = this.container.qs('[data-scene-fullscreen-exit]');

		if(document.fullscreenEnabled) {

			enter.classList.remove('hide');
			// Un refus du navigateur laisse la scène telle quelle, ce qui suffit à le dire : il n'y a rien à afficher de plus
			enter.addEventListener('click', () => this.container.requestFullscreen().catch(() => {}));
			leave.addEventListener('click', () => document.exitFullscreen().catch(() => {}));

			// Le conteneur survit à la scène quand le relief la remonte, qui peut l'être en plein écran : l'icône se pose aussi au
			// montage, et l'écouteur se retire à la fermeture
			this.onFullscreen = () => {
				const full = (document.fullscreenElement === this.container);
				SceneSwap.swap([full ? enter : leave], [full ? leave : enter], this.container);
			};

			this.container.addEventListener('fullscreenchange', this.onFullscreen);
			this.onFullscreen();

		}

		// Le visiteur n'a pas la ligne des contours, et ne les voit pas : ils sont éteints tant qu'on ne les allume pas
		if(this.public === false) {
			this.limits.attach(this.container);
		}

		// Le relief se pose au montage de la scène : l'allumer ou l'éteindre la remonte (toggleRelief()). La mention de sa source
		// le suit
		this.container.qs('[data-scene-relief]', row => {

			const toggle = row.qs('.field-switch');
			const shown = MapSceneRelief.shown(this.container);

			toggle.classList.toggle('field-switch-on', shown);
			toggle.classList.toggle('field-switch-off', shown === false);

			row.addEventListener('click', () => this.toggleRelief(plan, shown === false));

		});

		// Le paysage, lui, se pose et se retire sans remonter la scène : il se monte après elle, par tranches, et la mention de ses
		// sources le suit
		this.container.qs('[data-scene-landscape]', row => {

			this.switchLandscape(this.opensWhole);

			row.addEventListener('click', () => this.showLandscape(plan, this.landscapeOn === false));

			if(this.opensWhole) {
				this.mountLandscape(plan);
			}

		});

		this.attribute();

		this.show(plan);

		return (lively !== null) ? lively.points : everything;

	}

	// Le paysage se monte ou arrive encore, ou la terre des lieux ne s'est pas encore resserrée sans lui : une image qu'on garde l'attend
	get composing() {
		return this.landscape?.whole === false || (this.break !== null && this.break.near !== this.gathered);
	}

	/**
	 * La mention de l'IGN ne cite que les sources des calques posés, et se cache sans aucun. La photo et le film la recopient.
	 */
	attribute() {

		this.container.qs('[data-scene-attribution]', attribution => {

			const relief = (this.geometry.relief !== null);
			// Un paysage en cours de montage est cité dès que son sol se voit, avant ses arbres et ses maisons
			const landscape = (this.landscape?.laid === true);

			attribution.classList.toggle('hide', relief === false && landscape === false);
			attribution.qs('[data-scene-attribution-source="relief"]', source => source.classList.toggle('hide', relief === false));
			attribution.qs('[data-scene-attribution-source="landscape"]', source => source.classList.toggle('hide', landscape === false));

			this.record?.drawCredit();

		});

	}

	// Le paysage est allumé. Avant le cadrage d'ouverture, `landscaped` ne le dit pas encore
	get landscapeOn() {
		return this.openingFramed ? this.landscaped : this.opensWhole;
	}

	switchLandscape(shown) {

		const { classList } = this.container.qs('[data-scene-landscape] .field-switch');

		classList.toggle('field-switch-on', shown);
		classList.toggle('field-switch-off', shown === false);

	}

	/**
	 * Montre ou cache le paysage de l'IGN, que commande la ligne « Paysage ». Le décor, lui, reste toujours affiché.
	 */
	showLandscape(plan, shown) {

		MapSceneLandscape.remember(this.container, shown);
		this.switchLandscape(shown);

		if(shown) {
			this.mountLandscape(plan);
		} else {
			this.landscape?.dispose();
			this.landscape = null;
			this.detail.restore();
			this.attribute();
		}

		this.landscapeOff = (shown === false);
		this.turnBreak();

		// L'ouverture qui n'est pas encore cadrée se règle sur ce choix
		if(this.openingFramed === false) {
			this.opensWhole = shown;
		} else {
			this.setLandscaped(shown);
		}

	}

	mountLandscape(plan) {

		if(this.landscape !== null) {
			return;
		}

		const scene = this.scene;

		MapSceneLandscape.load(this.container)
			// Le plan reste entier sans son paysage : un échec l'éteint sans message, comme une lecture vide
			.catch(() => null)
			.then(landscape => {

				// La scène a pu se fermer ou se remonter pendant la lecture, ou le paysage s'éteindre. Le stockage n'en dit rien : il peut être
				// refusé, ou changé dans un autre onglet
				if(this.scene !== scene || this.landscape !== null || this.landscapeOn === false) {
					return;
				}

				if(landscape === null) {
					this.landscapeMissing = true;
					return;
				}

				this.landscape = new MapSceneLandscape(this, plan, landscape);

				return this.landscape.mount().then(() => this.detail?.renew());

			});

	}

	/**
	 * Le plancher du zoom suit le paysage que l'utilisateur vient d'allumer ou d'éteindre. Allumé, la vue attend de le voir pour reculer
	 * (`followLandscape()`). Éteint, une vue au plancher retrouvé ou plus loin que lui revient au cadrage choisi dans la liste, où qu'elle ait
	 * été glissée : resserrée sur place, elle laisserait la structure hors du cadre. Une vue plus proche ne bouge pas. En plusieurs lieux, dont la
	 * terre se resserre (`gathered`), une vue de toute la structure y revient aussi.
	 */
	setLandscaped(landscaped) {

		const { ambience, camera, controls } = this, { returning } = ambience;

		if(landscaped === false && this.landscapeView === null) {
			this.landscapeSeen = true;
		}

		// Un retour en cours va à son terme : arrêté, il laisserait la vue entre deux cadrages
		if(landscaped === false || returning === false) {
			ambience.landIntro();
		}

		const several = (this.geometry.land.islands.length > 1), view = this.currentView(), whole = (this.zone === null && view.zoom <= this.wholeZoom() * MapScene.ROUNDING);

		this.landscapeView = landscaped ? { ...view, whole } : null;
		this.landscaped = landscaped;
		this.landscapeMissing = false;

		if(several && this.framingLandscape.gathered !== this.gathered) {
			this.spanLandscape(this.crops.THREE);
		}

		this.setFloor(this.zoomFloor(this.usable(), this.decor.active));

		// La pose du décor garde la grande terre, et sa vue
		const free = several ? this.gathered : (this.spread === false);

		if(landscaped === false && (returning || (free && ((several && whole) || camera.zoom <= controls.minZoom * MapScene.ROUNDING)))) {
			this.reframe();
		}

	}

	// Le plancher du zoom, qu'une vue en retour emmène avec elle (`MapSceneAmbience.fly()`)
	setFloor(floor) {

		const { flight, returning } = this.ambience;

		if(returning) {
			flight.least = floor;
		} else {
			this.controls.minZoom = floor;
		}

	}

	// La vue du moment, ou celle où un vol la mène
	currentView() {

		const { camera, ambience: { flight } } = this, position = camera.position.clone();

		if(flight === null) {
			return { position, zoom: camera.zoom };
		}

		// Le survol d'ouverture tourne autour de son arrivée, les autres vols glissent vers la leur
		return { position: (flight.turn === 0) ? position.addScaledVector(flight.slide, 1 - flight.slid) : position.copy(flight.target).add(flight.offset), zoom: flight.zoom };

	}

	// La vue est encore celle que `currentView()` avait relevée, ou elle y va. L'écart toléré, un centième de la hauteur vue, est celui d'un geste
	// qui s'amortissait encore à ce moment-là. Le long du regard, où `seat()` fait glisser la caméra, l'image ne change pas
	isAt(view) {

		const { camera } = this, { position, zoom } = this.currentView(), away = position.clone().sub(view.position).projectOnPlane(camera.getWorldDirection(position));

		return zoom === view.zoom && away.length() < (camera.top - camera.bottom) / zoom / 100;

	}

	/**
	 * Après chaque image : la première qui montre le paysage fait reculer la vue. Elle est longue à dessiner, et un recul parti avant elle
	 * ferait un saut. La vue reste en place si elle a bougé depuis le clic, ou si le paysage s'y est déjà vu (`landscapeSeen`) : un recul de
	 * plus, compté depuis une vue déjà reculée, l'éloignerait à chaque allumage. Tenue par un doigt, elle attend qu'il se lève, et la pose
	 * du décor ou la photo, qu'elles se ferment. Un paysage qui n'a rien à montrer s'éteint alors, et le choix de l'utilisateur reste.
	 */
	followLandscape() {

		const { landscapeView: view } = this;

		// L'ouverture se cadre d'abord, sans quoi elle rallumerait un paysage éteint (`openWhole()`), et un vol en cours se pose
		if(this.openingFramed === false || this.ambience.flight !== null || this.held || this.decor.active || this.photo) {
			return;
		}

		if(this.landscapeMissing) {
			this.switchLandscape(false);
			this.landscapeOff = true;
			this.turnBreak();
			this.setLandscaped(false);
			return;
		}

		if(view === null || this.landscape?.mounted !== true) {
			return;
		}

		this.landscapeView = null;

		if(this.landscapeSeen || this.isAt(view) === false) {
			return;
		}

		if(view.whole) {
			this.reframe();
		} else {
			this.stepBack();
		}

	}

	/**
	 * Mène la vue au cadrage choisi dans la liste (`frameChosen()`), sans sauter.
	 */
	reframe() {

		const { camera, controls } = this, target = controls.target.clone(), from = this.currentView(), floor = controls.minZoom;

		this.frameAgain();

		const { position, zoom } = this.currentView();

		controls.target.copy(target);
		camera.position.copy(from.position);
		camera.zoom = from.zoom;
		camera.updateProjectionMatrix();

		this.zoomTo(zoom, position.sub(from.position), floor);

	}

	/**
	 * Le recul de la vue vers le paysage, juste assez pour montrer LANDSCAPE_AROUND mètres autour de la parcelle regardée, et le nom de
	 * la structure en entier (`landscapeFrame()`). La vue ne bouge pas si elle est déjà aussi large. Elle recule depuis le milieu de ce
	 * que la frise laisse voir : depuis celui du canevas, la parcelle descendrait vers la frise.
	 */
	stepBack() {

		const { camera, controls } = this;

		camera.updateMatrixWorld();

		const [parcel, around] = MapScene.landscapeParcel(this.geometry, { x: controls.target.x, n: -controls.target.z })
			.map(points => this.seen(points.map(p => controls.target.clone().set(p.x, this.geometry.height(p.x, p.n), -p.n))));

		const { zoom, slide } = MapScene.landscapeFrame({
			parcel, around, ...this.clearings(),
			from: camera.zoom,
			floor: controls.minZoom,
			sign: this.sign?.readable() ? this.seen(this.sign.points()) : null
		});

		if(zoom === camera.zoom) {
			return;
		}

		this.zoomTo(zoom, this.slideOf(slide));

	}

	// Le déplacement de la cible qui décale la vue de `slide` sur les axes de la caméra, en mètres. Elle se décale à plat, comme MapControls
	// la glisse : le long de l'axe haut de la caméra, elle s'enfoncerait sous un sol sans relief, où `seat()` ne la repose pas
	slideOf([x, y]) {

		const { camera, controls } = this, move = controls.target.clone().set(x, y, 0).applyQuaternion(camera.quaternion), look = camera.getWorldDirection(controls.target.clone());

		return move.addScaledVector(look, -move.y / look.y);

	}

	/**
	 * L'ouverture sur toute la structure, en plusieurs lieux ou son paysage allumé : la vue que la liste en donne, où le survol arrive et où
	 * l'enseigne cherchera sa place.
	 */
	openWhole(THREE, usable) {

		this.landscaped = this.opensWhole;
		this.controls.minZoom = this.zoomFloor(usable, this.decor.active);
		this.frameChosen(THREE);
		this.sign.inView = this.showing();

	}

	/**
	 * Paysage allumé, la vue de toute la structure tient ses parcelles, sans en laisser sous un bouton. Elle part du cadrage de `frame()`, et
	 * ne recule que si un décalage n'y suffit pas. La terre autour des parcelles déborde de la vue. L'enseigne et les bâtiments posés ne la font
	 * que glisser (`joining()`). L'enseigne compte à sa place sur le plan : le paysage la déplace en arrivant, et la vue glisserait avec elle.
	 */
	frameLandscape() {

		const { camera, controls, geometry, sign, sun } = this;
		const ground = (p, lift = 0) => controls.target.clone().set(p.x, geometry.height(p.x, p.n) + lift, -p.n);

		camera.updateMatrixWorld();

		const clearings = this.clearings();
		const points = this.framedWhole().flatMap(p => [ground(p), ground(p, 2)]).map(p => p.applyMatrix4(camera.matrixWorldInverse));
		const buildings = this.decor.elements.filter(e => e.def.family === 'building').map(e => MapSceneDecor.corners(MapSceneDecor.rectangle(e)).flatMap(p => [ground(p), ground(p, e.height)]));
		const guests = [...(sign?.readable() ? [sign.points(sign.home)] : []), ...buildings].map(guest => this.seen(guest));

		const { zoom, slide } = MapScene.joining(MapScene.wholeFrame({ ...clearings, from: camera.zoom, floor: controls.minZoom, points }), guests, clearings.free);

		const move = this.slideOf(slide);

		[controls.target, camera.position, sun.target.position, sun.position].forEach(position => position.add(move));
		camera.zoom = zoom;
		camera.updateProjectionMatrix();
		controls.update();

	}

	// Le zoom le plus serré où la vue tient encore toute la structure, dans l'orientation du moment. Ni la marge de `frame()` ni les quatre
	// coins de l'enseigne n'y comptent : la page s'ouvre sur un cadrage fait avant de la poser, plus serré que celui de la liste
	wholeZoom() {

		const { camera, controls, geometry } = this, usable = this.usable();

		camera.updateMatrixWorld();

		const [left, right, low, high] = this.seen(this.everything.slice(0, -4).map(p => controls.target.clone().set(p.x, geometry.height(p.x, p.n), -p.n)));

		return Math.max(this.zoomFloor(usable, this.decor.active), this.fit(right - left, high - low, usable) / MapScene.FRAME_FILL);

	}

	// La part du canevas que la rangée de boutons couvre en haut
	rowShare() {
		const { top, bottom } = this.camera, [under] = this.clearings().free;
		return (top - under[3]) / (top - bottom);
	}

	// Ce qui dit si la vue d'ici montre des points de la scène, sans bouton devant eux
	showing() {

		const { camera } = this;

		// `controls.update()` a déplacé la caméra sans mettre sa matrice à jour
		camera.updateMatrixWorld();

		const { zoom } = camera, inverse = camera.matrixWorldInverse.clone(), { open, free } = this.clearings();
		const holds = ([left, right, low, high]) => ({ x, y }) => x * zoom >= left && x * zoom <= right && y * zoom >= low && y * zoom <= high;

		return points => points.map(p => p.applyMatrix4(inverse)).every(p => holds(open)(p) && free.some(place => holds(place)(p)));

	}

	/**
	 * La vue `view` (`wholeFrame()`), glissée au plus court vers chaque emprise de `guests` qui tient avec ce qu'elle montre déjà, sans changer
	 * de zoom : la plus facile à montrer d'abord, sous la rangée de boutons ou entre eux. Elle ne va pas de côté pour passer entre deux boutons :
	 * la structure quitterait le milieu du plan pour un bout de nom.
	 */
	static joining(view, guests, free) {

		const glided = (from, guest) => free.map(place => {

			const pairs = [...from.pairs, [guest, place]], slide = from.slide.map((value, axis) => MapScene.sliding(from.zoom, axis * 2, pairs, value));

			return { view: { ...from, pairs, slide }, away: slide.map((value, axis) => Math.abs(value - from.slide[axis])) };

		}).filter(({ view: { zoom, pairs }, away: [aside] }, i) => MapScene.fitting(pairs) > zoom - 1e-6 && (i === 0 || aside < 1e-6))
			.map(({ view, away }) => ({ view, away: Math.hypot(...away) })).sort((a, b) => a.away - b.away)[0] ?? { view: from, away: Infinity };

		return guests.map(guest => ({ guest, away: glided(view, guest).away })).sort((a, b) => a.away - b.away).reduce((from, { guest }) => glided(from, guest).view, view);

	}

	/**
	 * La vue la plus proche, `from` au plus, où des points vus de la caméra tiennent dans la part visible sans passer sous un bouton, au plus
	 * près de son milieu (`ASIDE`) : son zoom, `floor` au moins, `slide`, comme `landscapeFrame()`, et `pairs`, ses emprises et leurs places.
	 * Les plus hauts passent entre les boutons, les autres sous la rangée. Une marge les sépare des bords et des boutons, réduite si la vue
	 * devait ne reculer que pour elle.
	 */
	static wholeFrame({ from, floor, points, open, free: [under, between] }) {

		const rows = [...points].sort((a, b) => b.y - a.y);
		// L'emprise de chaque point et de ceux qui le précèdent
		const grown = list => {
			let box = [Infinity, -Infinity, Infinity, -Infinity];
			return list.map(({ x, y }) => box = [Math.min(box[0], x), Math.max(box[1], x), Math.min(box[2], y), Math.max(box[3], y)]);
		};
		const high = grown(rows), low = grown([...rows].reverse()).reverse(), whole = low[0];

		// Les partages des points par rang, de aucun à tous entre les boutons, et le zoom que chacun permet. Un point qui n'élargit pas ceux
		// d'au-dessus y passe avec eux
		const ranks = [...rows.keys()].filter(i => i === 0 || rows[i].x < high[i - 1][0] || rows[i].x > high[i - 1][1]).concat(rows.length);
		const shared = ([above, below]) => ranks.map(i => [[high[i - 1], above], [low[i], below]].filter(([box]) => box !== undefined))
			.map(pairs => ({ pairs, zoom: Math.min(from, MapScene.fitting(pairs)) }));
		// Quand la structure remplit la vue, il reste une marge entre les boutons et ce qui passe entre eux, son nom d'abord
		const { FRAME_FILL: fill, room } = MapScene;
		const tries = [[room(between, fill), room(under, fill)], [room(between, fill, 1), under], [between, under]].map(shared), most = list => Math.max(...list.map(share => share.zoom));
		const holding = wanted => tries.find(list => most(list) > wanted - 1e-6);
		// La vue qui doit reculer garde sa marge, sauf si le plancher l'arrête avant : elle prend alors celle qui lui reste, ou aucune
		const zoom = holding(from) ? from : Math.max(floor, most(tries[0])), shares = holding(zoom) ?? tries[2], least = Math.min(zoom, most(shares));
		// Un partage peut faire reculer la vue pour la rapprocher du milieu, avec la même marge, ou celle que le plancher lui laisse
		const looser = tries.slice(tries.indexOf(shares));
		const views = shares.flatMap((share, i) => {

			const kept = looser.map(list => list[i]).find(tried => tried.zoom > Math.min(least, floor) - 1e-6);

			if(kept === undefined) {
				return [];
			}

			const at = Math.max(floor, Math.min(zoom, share.zoom)), middle = [0, 2].map(k => (whole[k] + whole[k + 1]) / 2 - (open[k] + open[k + 1]) / 2 / at);
			const slide = [0, 2].map((k, axis) => MapScene.sliding(at, k, kept.pairs, middle[axis])), away = slide.map((value, axis) => Math.abs(value - middle[axis]) * at);

			return [{ zoom: at, slide, pairs: kept.pairs, away: Math.hypot(...away), worth: at / (1 + MapScene.ASIDE * away[0] / (open[1] - open[0])) }];

		});
		const worth = Math.max(...views.map(view => view.worth));

		// Entre deux vues qui se valent à un demi-centième près, la plus au milieu : une fenêtre qui s'étire irait sinon de l'une à l'autre et retour
		return views.filter(view => view.worth > worth * .995).reduce((best, view) => (view.away < best.away) ? view : best);

	}

	// La parcelle que regarde un point du plan, la sienne ou la plus proche, et LANDSCAPE_AROUND mètres autour d'elle
	static landscapeParcel(geometry, target) {

		const G = ScenePlanGeometry, away = zone => G.inside(target, zone) ? 0 : G.gap([target], zone).distance;
		const hull = G.hull([...geometry.zones.values()].reduce((nearest, zone) => (away(zone) < away(nearest)) ? zone : nearest));

		return [hull, ScenePlanLand.swollen(hull, MapScene.LANDSCAPE_AROUND)];

	}

	/**
	 * Le paysage change l'enseigne de place, et la lui rend quand il s'éteint. La vue d'ensemble, dont ses quatre coins ferment la liste, et
	 * les mots du décor la suivent.
	 */
	moveSign(THREE, place) {

		if(this.sign.place === place) {
			return;
		}

		this.sign.plant(place);
		this.decor.sign = place;
		this.everything.splice(-4, 4, ...this.sign.footprint);
		this.framings[0] = this.span(THREE, this.everything);
		this.setFloor(this.zoomFloor(this.usable(), this.decor.active));
		this.renderer.shadowMap.needsUpdate = true;

	}

	/**
	 * Le paysage change des pancartes de place, et les leur rend quand il s'éteint.
	 */
	moveBoards(places) {
		this.boards.plant(places);
		this.renderer.shadowMap.needsUpdate = true;
	}

	/**
	 * L'emprise de points de la scène sur les axes de la caméra, en mètres depuis le milieu du canevas : [gauche, droite, bas, haut].
	 */
	seen(points) {

		const seen = points.map(p => p.applyMatrix4(this.camera.matrixWorldInverse));

		return ['x', 'y'].flatMap(axis => seen.reduce(([low, high], p) => [Math.min(low, p[axis]), Math.max(high, p[axis])], [Infinity, -Infinity]));

	}

	/**
	 * La part du canevas que la frise laisse voir, au zoom 1 et dans les mesures de `seen()`, et ses parts sans bouton : sous la rangée
	 * du haut, et entre les boutons de gauche et ceux de droite. Le nom que porte la page publique y compte comme un bouton.
	 */
	clearings() {

		const { left, right, top, bottom } = this.camera, { width, height } = this.canvasSize();
		const x = value => left + (right - left) * value / width, y = value => top - (top - bottom) * value / height;
		const buttons = this.measureCovers('.map-scene-zone, .map-scene-public-name, .map-scene-screen'), low = y(height * this.usable());
		const from = Math.max(0, ...buttons.filter(([start, , end]) => start + end < width).map(([, , end]) => end));
		const to = Math.min(width, ...buttons.filter(([start, , end]) => start + end >= width).map(([start]) => start));

		return { open: [left, right, low, top], free: [[left, right, low, y(Math.max(0, ...buttons.map(button => button[3])))], [x(from), x(to), low, top]] };

	}

	/**
	 * La vue où le recul s'arrête : son zoom, et `slide`, ce dont elle se décale sur les axes de la caméra, en mètres. Partie du zoom
	 * `from`, elle recule depuis le milieu de sa part visible jusqu'à montrer le pré `around`, de LANDSCAPE_BACK fois au plus et jamais sous
	 * le zoom `floor`, et s'en décale juste assez pour que l'enseigne `sign` y tienne avec la parcelle `parcel`. Si un décalage ne suffit
	 * pas, elle recule encore, jusqu'à LANDSCAPE_SIGN fois. Au-delà, l'enseigne est trop loin de la parcelle, et la vue ne court pas après.
	 * Si les boutons du haut couvraient le nom, ou si la parcelle est plus grande que la vue, il suffit de ce que la vue montrait de la
	 * parcelle avant de reculer. La place qui reste sert au pré autour d'elle. Une vue déjà aussi large ne bouge pas.
	 */
	static landscapeFrame({ from, floor, parcel, around, sign, open, free }) {

		const [least, most] = [MapScene.LANDSCAPE_SIGN, MapScene.LANDSCAPE_BACK].map(times => Math.max(floor, from / times));
		// Ce que la vue montre pour tenir le pré entier depuis le milieu de sa part visible
		const [width, height] = [0, 2].map(k => [k, (open[k] + open[k + 1]) / 2 / from]).map(([k, middle]) => 2 * Math.max(middle - around[k], around[k + 1] - middle));
		const back = Math.max(most, MapScene.filling(open, width, height));

		if(from <= back) {
			return { zoom: from, slide: [0, 0] };
		}

		// Le décalage, sur l'axe qui commence à `k`, qui garde à sa place le milieu de la part visible
		const steady = (zoom, k) => (open[k] + open[k + 1]) / 2 * (1 / from - 1 / zoom);

		const shown = parcel.map((v, k) => (k % 2 === 0) ? Math.max(v, open[k] / from) : Math.min(v, open[k] / from));

		// La vue n'est pas sur la parcelle : rien ne l'y ramène
		if(shown[0] >= shown[1] || shown[2] >= shown[3]) {
			return { zoom: back, slide: [0, 2].map(k => steady(back, k)) };
		}

		const airy = MapScene.room(open, MapScene.FRAME_FILL), whole = MapScene.fitting([[parcel, open]]) >= back, alone = whole ? parcel : shown;
		const near = sign !== null && (whole === false || MapScene.fitting([[sign, open], [parcel, open]]) >= least);

		// Le nom dans une des places données, et la parcelle au-dessus de la frise : la place qui demande le moins de recul
		const together = (places, box) => [MapScene.FRAME_FILL, 1]
			.map(share => places.map(place => [[sign, MapScene.room(place, share)], [box, MapScene.room(open, share)]]).map(pairs => ({ pairs, zoom: Math.min(back, MapScene.fitting(pairs)) })).reduce((best, view) => (view.zoom > best.zoom) ? view : best))
			.find(({ zoom }) => zoom >= least);

		const { zoom, pairs } = (near ? together(free, parcel) ?? together(free, shown) ?? together([open], parcel) ?? together([open], shown) : null)
			?? { zoom: back, pairs: [[alone, (MapScene.fitting([[alone, airy]]) >= back) ? airy : open]] };

		// La parcelle et son pré restent dans la vue quand ils y tiennent aussi
		return { zoom, slide: [0, 2].map(k => MapScene.sliding(zoom, k, [...pairs, [parcel, open], [around, airy]], steady(zoom, k))) };

	}

	// Une part d'une place autour de son milieu, en largeur puis en hauteur : une marge, ou jusqu'à ses bords
	static room([left, right, low, high], across, up = across) {
		return [[left, right, across], [low, high, up]].flatMap(([from, to, share]) => [-1, 1].map(side => (from + to) / 2 + side * (to - from) / 2 * share));
	}

	// Le plus fort zoom où chaque emprise tient dans sa place, par un même décalage
	static fitting(pairs) {
		return Math.min(...[0, 2].flatMap(k => pairs.flatMap(([a, inA]) => pairs.map(([b, inB]) => (a[k + 1] > b[k]) ? (inA[k + 1] - inB[k]) / (a[k + 1] - b[k]) : Infinity))));
	}

	// Le décalage le plus près de `wished`, sur l'axe qui commence à `k`, qui garde à ce zoom chaque emprise dans sa place, les premières d'abord
	static sliding(zoom, k, pairs, wished) {

		const [least, most] = pairs.reduce(([least, most], [box, room]) => {
			const more = Math.max(least, box[k + 1] - room[k + 1] / zoom), less = Math.min(most, box[k] - room[k] / zoom);
			return (more <= less + 1e-6) ? [more, less] : [least, most];
		}, [-Infinity, Infinity]);

		return Math.min(most, Math.max(least, wished));

	}

	/**
	 * Mène la vue à un zoom sans la tourner, en la déplaçant de `slide`, d'un coup si l'utilisateur a demandé moins d'animations. Une vue
	 * qui se rapproche emmène le plancher avec elle (`MapSceneAmbience.fly()`), jusqu'à `least` : posé d'avance, il la ferait sauter.
	 */
	zoomTo(zoom, slide = null, least = zoom) {

		const { ambience, camera, controls } = this;
		const closer = (zoom >= camera.zoom);

		if(window.matchMedia('(prefers-reduced-motion: reduce)').matches) {

			controls.minZoom = closer ? least : controls.minZoom;
			camera.zoom = zoom;
			camera.updateProjectionMatrix();

			if(slide !== null) {
				controls.target.add(slide);
				camera.position.add(slide);
			}

		} else {

			controls.minZoom = closer ? Math.min(least, camera.zoom) : controls.minZoom;
			ambience.startIntro(camera, controls, { zoom, from: camera.zoom / zoom, turn: 0, slide, least });

		}

	}

	/**
	 * Le vent et l'eau à l'instant `time`, en millisecondes : ils ont une seule horloge, et « moins d'animations » les arrête ensemble.
	 */
	blow(time) {

		const at = this.still ? 0 : time;

		this.wind.value = at / 1000 * MapScene.WIND_PACE;
		this.decor.animate(at);

	}

	stopPlaying(plan, play, pause, redraw = true) {

		// Un film ne vaut que pour la saison entière : tout arrêt de la Lecture avant son dernier jour le jette
		this.record?.cancel();

		if(this.player === null) {
			return;
		}

		clearInterval(this.player);
		this.player = null;

		SceneSwap.swap([pause], [play], this.container);

		// Les séries en train d'entrer reprennent leur taille du jour
		if(redraw) {
			this.show(plan);
		}

	}

	date(plan) {
		return MapScene.addDays(this.crops.stage.monday(plan.season, this.week), this.day);
	}

	/**
	 * Le jour montré, compté depuis le premier de la frise, qui est le lundi de la semaine 1.
	 */
	dayIndex() {
		return (this.week - 1) * 7 + this.day;
	}

	place(index) {
		this.week = Math.floor(index / 7) + 1;
		this.day = index % 7;
	}

	/**
	 * Le curseur, le jour montré et sa semaine. Un jour d'une année voisine porte son année, et laisse son jour de semaine : la date garde
	 * sa place.
	 */
	showDay(plan, date) {

		const range = this.container.qs('[data-scene-day]');
		const near = (Number(date.slice(0, 4)) === plan.season);

		range.value = this.dayIndex();
		range.parentElement.style.setProperty('--p', this.dayIndex() / Number(range.max));

		const text = this.container.qs('[data-scene-date]');

		text.qs('strong').textContent = MapScene.dayText(date, { day: 'numeric', month: 'short', ...(near ? { weekday: 'short' } : { year: 'numeric' }) });
		text.qs('span').textContent = this.texts.timelineWeek.replace('{week}', this.week);

	}

	// Les dates de la scène sont des jours UTC : la langue de la page les écrit, comme les graphiques du produit (chart.js)
	static dayText(date, options) {
		return new Date(Date.parse(date)).toLocaleDateString(document.documentElement.lang || 'fr', { timeZone: 'UTC', ...options });
	}

	/**
	 * « s41 » pour une date de la saison, « s2, 2027 » pour une date d'une autre année.
	 */
	weekText(plan, date) {
		return SeriesSheet.weekText(this.crops.stage, this.texts, plan.season, date);
	}

	/**
	 * Les cultures en place au jour choisi, la lumière de la saison, le liseré de l'espèce choisie et la liste des cultures.
	 */
	show(plan) {

		const date = this.date(plan);
		const playing = (this.player !== null);
		const selected = (this.selected?.kind === 'series') ? this.selected.id : null;
		const { shown, chosen, spans, segments, marker } = this.crops.render(date, this.zone, this.species, playing, selected);

		this.detail.renew();
		this.spans = spans;
		this.markerAt = (this.selected?.kind === 'bed') ? this.bedCenter(this.selected.id) : marker;
		this.burst(segments, playing);

		// Une espèce qui sort de la liste, récoltée ou absente de la zone choisie, est laissée : elle ne se rallume pas seule à son retour
		if(this.species !== null && shown.has(this.species) === false) {
			this.species = null;
			chosen.outline = [];
			chosen.framed = [];
		}

		this.crops.face(this.camera);
		const monday = this.crops.stage.monday(plan.season, this.week);
		this.crew.staff(date, [0, 1, 2, 3, 4, 5, 6].map(day => MapScene.addDays(monday, day)), playing, this.speed.factor, spans);
		this.light(date);
		this.setOutline(chosen);

		// Le soleil change de hauteur chaque jour : l'ombre se refait à chaque jour montré, lecture comprise
		this.renderer.shadowMap.needsUpdate = true;

		this.showDay(plan, date);
		this.showBubbles(plan, playing);
		this.sheet?.show(this.selected, date);

		this.showSpecies(shown);

		return chosen;

	}

	/**
	 * Le bouton des cultures et sa liste, une entrée par espèce en place. Il dit leur nombre, ou l'espèce choisie. La lecture redessine
	 * chaque jour : ils ne se refont que si les espèces changent.
	 */
	showSpecies(shown) {

		const button = this.container.qs('[data-scene-species]');
		const list = this.speciesList;
		const { species: texts } = this.texts;
		const entries = [...shown].sort(([a], [b]) => a.localeCompare(b, 'fr'));
		const names = entries.map(([name]) => name).join('|');

		if(names === this.speciesShown && this.species === this.speciesChosen) {
			return;
		}

		this.speciesChosen = this.species;

		// Choisir une espèce ne refait pas la liste : l'entrée cliquée garde le focus
		if(names !== this.speciesShown) {

			this.speciesShown = names;

			// Le nombre de colonnes suit celui des cultures, pour que la liste reste basse et laisse voir le plan
			[2, 3, 4].forEach(columns => list.classList.toggle('dropdown-list-'+ columns, Math.max(1, Math.min(4, Math.ceil(entries.length / 5))) === columns));

			list.replaceChildren(MapScene.speciesItem(texts.all), ...entries.map(([name, color]) => MapScene.speciesItem(name, color)));

		}

		list.qsa('.dropdown-item', item => item.classList.toggle('selected', (item.dataset.species ?? null) === this.species));

		button.classList.toggle('selected', this.species !== null);
		button.classList.toggle('disabled', entries.length === 0);
		button.disabled = (entries.length === 0);

		const name = document.createElement('span');
		name.className = 'map-scene-species-name';

		if(this.species !== null) {

			name.textContent = this.species;
			button.replaceChildren(MapScene.speciesMark(shown.get(this.species)), name);

		} else if(entries.length === 0) {

			name.textContent = texts.none;
			button.replaceChildren(name);

		} else {

			const count = document.createElement('span');
			count.className = 'util-counter';
			count.textContent = entries.length;

			name.textContent = (entries.length === 1) ? texts.one : texts.many;
			button.replaceChildren(name, count);

		}

	}

	static speciesMark(color) {

		const mark = document.createElement('i');
		mark.className = 'util-legend-mark';
		mark.style.backgroundColor = color;

		return mark;

	}

	/**
	 * Une entrée de la liste des cultures, ou sans `color` celle qui les rend toutes.
	 */
	static speciesItem(name, color = null) {

		const item = document.createElement('button');
		item.type = 'button';
		item.className = 'dropdown-item';

		if(color === null) {
			item.classList.add('dropdown-item-full');
		} else {
			item.dataset.species = name;
			item.append(MapScene.speciesMark(color));
		}

		item.append(name);

		return item;

	}

	/**
	 * Le choix d'une espèce dans la liste des cultures. La reprendre, ou la première entrée, les rend toutes.
	 */
	bindSpecies(THREE, plan, play, pause) {

		const button = this.container.qs('[data-scene-species]');

		// La liste ouverte quitte la scène pour le <body>, et se retient tant qu'elle y est encore
		const list = this.speciesList = button.nextElementSibling;

		// La lecture refait le bouton : arrêtée dès l'appui, elle laisse en place ce qui recevra le clic
		button.addEventListener('pointerdown', () => this.stopPlaying(plan, play, pause, false));

		button.addEventListener('dropdownBeforeShow', () => {
			this.stopPlaying(plan, play, pause, false);
			this.show(plan);
		});

		button.addEventListener('dropdownAfterShow', () => {

			SceneDropdown.follow(this.container, button, list);

			// Au doigt, `Lime.Dropdown` donne à la liste la hauteur de l'écran puis la centre, 5 ms après l'avoir ouverte : elle garde la sienne
			// (scene.css) et descend de là en bas de l'écran, d'où elle laisse voir le plan
			if(button.dataset.dropdownDisplay === 'fullscreen') {
				list.style.maxHeight = '';
				setTimeout(() => {
					list.style.translate = '0 calc(50dvh - 50% - 8px)';
				}, 5);
			}

		});

		list.addEventListener('click', event => {

			const item = event.target.closest('.dropdown-item');

			if(item === null) {
				return;
			}

			const species = item.dataset.species ?? null;
			this.species = (this.species === species) ? null : species;

			const chosen = this.show(plan);

			// La vue recule jusqu'à montrer toutes les planches de l'espèce, sans jamais avancer : celles qui tiennent déjà à
			// l'écran se recentrent au zoom choisi, et le liseré, d'épaisseur fixe à l'écran, les désigne à toute distance
			if(this.species !== null) {
				this.frame(THREE, chosen.framed, false);
			}

		});

	}

	/**
	 * Un clic sur la scène choisit ce qu'il touche et laisse l'espèce choisie dans la liste. Un glissé qui déplace la vue n'est pas un clic.
	 */
	pick(canvas, plan, geometry) {

		let down = null;

		canvas.addEventListener('pointerdown', event => {
			down = { x: event.clientX, y: event.clientY, at: performance.now() };
		});

		// Le décor en pose a ses propres clics, et le mode photo n'en a aucun
		canvas.addEventListener('pointerup', event => {

			const click = (down !== null && this.decor.active !== true && this.photo === false && Math.hypot(event.clientX - down.x, event.clientY - down.y) <= MapScene.CLICK_PX && performance.now() - down.at < MapScene.CLICK_MS);

			down = null;

			if(click) {

				this.species = null;

				// Le visiteur n'a pas de fiche : un clic ne fait que rendre toutes les cultures
				if(this.public) {
					this.show(plan);
				} else {
					this.choose(plan, this.target(this.ground(canvas, event), geometry));
					this.uncover(canvas, event);
				}

			}

		});

	}

	/**
	 * Le point du sol des planches sous le pointeur, en coordonnées du plan. Le sol suffit : un plant posé sur sa planche ne déborde
	 * pas assez pour qu'un clic sur lui tombe sur une autre.
	 */
	ground(canvas, event) {

		const THREE = this.crops.THREE;
		const box = canvas.getBoundingClientRect();
		const raycaster = new THREE.Raycaster();

		raycaster.setFromCamera(new THREE.Vector2((event.clientX - box.left) / box.width * 2 - 1, -(event.clientY - box.top) / box.height * 2 + 1), this.camera);

		if(this.geometry.relief !== null) {
			return this.geometry.relief.onRelief(raycaster.ray, MapScene.BED_BASE);
		}

		const point = raycaster.ray.intersectPlane(new THREE.Plane(new THREE.Vector3(0, 1, 0), -MapScene.BED_BASE), new THREE.Vector3());

		return (point === null) ? null : { x: point.x, n: -point.z };

	}

	/**
	 * Sur le relief, la cible de la vue se pose sur le sol qu'elle regarde. MapControls la glisse dans le plan de sa propre hauteur,
	 * et le zoom au curseur la recoupe sur ce plan : elle passerait au-dessus d'un creux ou sous une butte, et la vue tournerait
	 * autour d'un point en l'air. La caméra glisse avec elle le long du regard, ce qui ne change rien à l'image d'une vue
	 * orthographique.
	 */
	seat() {

		if(this.geometry.relief === null) {
			return;
		}

		const target = this.controls.target;
		const look = target.clone().sub(this.camera.position).normalize();
		const seated = this.geometry.relief.onRelief({ origin: target, direction: look }, 0);

		if(seated === null) {
			return;
		}

		const shift = look.set(seated.x - target.x, seated.y - target.y, -seated.n - target.z);

		// Une cible déjà posée ne bouge plus : sans ce seuil, chaque recalage relancerait `change` d'une fraction de millimètre
		if(shift.lengthSq() < MapScene.SEAT_SLACK ** 2) {
			return;
		}

		target.add(shift);
		this.camera.position.add(shift);

	}

	/**
	 * Ce que le point touche : une des séries qui tiennent cet endroit de la planche, celle que rend `touched()`, sinon la planche,
	 * sinon rien. Un jardin sans planche dessinée se touche par son contour.
	 */
	target(p, geometry) {

		if(p === null) {
			return null;
		}

		const G = ScenePlanGeometry;

		for(const r of geometry.beds) {

			const along = G.dot(G.sub(p, r.origin), r.u);
			const across = G.dot(G.sub(p, r.origin), r.w);

			if(along >= 0 && along <= r.length && across >= 0 && across <= r.width) {

				return this.touched(r.id, along);
			}

		}

		for(const bed of this.crops.beds.values()) {

			if(bed.whole !== null && G.inside(p, bed.whole.points)) {

				return this.touched(bed.id, G.dot(G.sub(p, bed.rectangle.origin), bed.rectangle.u));
			}

		}

		return null;

	}

	/**
	 * Ce que touche un point à la longueur `along` de la planche. Des séries qui ne tiennent pas bout à bout s'y superposent : la
	 * série déjà choisie sur cette planche cède alors à la suivante, pour qu'un clic répété les atteigne toutes.
	 */
	touched(bed, along) {

		const series = (this.spans.get(bed) ?? []).filter(span => along >= span.from && along <= span.to).map(span => span.series);

		if(series.length === 0) {
			return { kind: 'bed', id: bed, bed };
		}

		const selected = (this.selected?.kind === 'series' && this.selected.bed === bed) ? this.selected.id : null;

		return { kind: 'series', id: MapScene.following(series, selected), bed };

	}

	/**
	 * Parmi les séries `series` d'un même endroit, dans l'ordre de leur mise en place, celle qui suit `selected`, en boucle, ou la
	 * première quand `selected` n'en est pas. Une série qui tient l'endroit par deux portions ne compte qu'une fois : comptée deux
	 * fois, elle se suivrait elle-même et le clic n'en sortirait plus.
	 */
	static following(series, selected) {

		const ids = [...new Set(series)];

		return ids[(ids.indexOf(selected) + 1) % ids.length];

	}

	/**
	 * Remonte la vue quand la fiche vient de s'ouvrir sur le point cliqué : ce qu'on a choisi se voit, et un second clic l'atteint
	 * encore. La vue glisse dans son propre plan, sans tourner ni changer d'échelle, et ne revient pas à la fermeture de la fiche :
	 * elle reste où le geste l'a laissée. Les trois rectangles se mesurent après `choose()`, qui écrit la fiche.
	 */
	uncover(canvas, event) {

		const rise = MapScene.uncovering({ x: event.clientX, y: event.clientY }, canvas.getBoundingClientRect(), this.sheet.element.getBoundingClientRect(), qs('#root-nav').getBoundingClientRect());

		if(rise === 0) {
			return;
		}

		const THREE = this.crops.THREE;
		const shift = rise * (this.camera.top - this.camera.bottom) / this.camera.zoom / canvas.clientHeight;
		const pan = new THREE.Vector3(0, 1, 0).applyQuaternion(this.camera.quaternion).multiplyScalar(-shift);
		const look = this.camera.getWorldDirection(new THREE.Vector3());

		// La cible reste à sa hauteur, pour que la vue tourne encore autour d'un point du sol : ce que le glissement lui en fait
		// perdre se rend le long du regard, ce qui ne change rien à l'image d'une vue orthographique
		pan.addScaledVector(look, -pan.y / look.y);

		this.controls.target.add(pan);
		this.camera.position.add(pan);
		this.controls.update();

	}

	/**
	 * De combien de pixels la vue remonte pour sortir le point `point` de sous la fiche `sheet`, les deux, le canevas `canvas` et la
	 * barre du haut de la page `bar` en coordonnées de la fenêtre : jusqu'au milieu de la bande du canevas qui se voit au-dessus de
	 * la fiche. Une page défilée glisse le haut du canevas sous la barre, ou hors de la fenêtre quand la barre défile avec elle :
	 * la bande part du plus bas des trois. Zéro quand la fiche ne barre pas la scène (posée en colonne sur un écran large, elle
	 * laisse la place à côté d'elle, et cachée elle n'a pas de largeur), quand elle ne couvre pas le point, ou quand la bande est
	 * trop mince pour qu'on y vise une planche.
	 */
	static uncovering(point, canvas, sheet, bar) {

		const top = Math.max(canvas.top, bar.bottom, 0);
		const band = sheet.top - top;
		const barring = (sheet.right - sheet.left > (canvas.right - canvas.left) / 2);
		const covering = (point.x >= sheet.left && point.x <= sheet.right && point.y > sheet.top - MapScene.SHEET_CLEAR && point.y <= sheet.bottom);

		// Le milieu d'une bande de moins de deux marges tombe à moins d'une marge de la fiche : le point remonté y serait encore
		// couvert, et chaque clic déplacerait la vue de nouveau
		if(barring === false || covering === false || band < MapScene.SHEET_CLEAR * 2) {
			return 0;
		}

		return point.y - (top + band / 2);

	}

	/**
	 * Ce qu'un appui long vise, en cible de MapSceneRuins : le plus proche des éléments du décor, des lettres de l'enseigne, des
	 * pancartes et des abris sous le pointeur, sinon la planche dessinée sous lui. Les paysans et les bêtes ne sont pas des cibles,
	 * le rayon les traverse. Un abri levé d'un toucher laisse voir ce qu'il couvre : il se traverse, et c'est la planche dessous qu'on
	 * vise. Celui que la souris lève reste une cible, puisque la souris le survole forcément avant d'appuyer dessus. La cible rendue
	 * n'est pas encore mesurée : MapSceneHold ne la mesure qu'à l'éclat de la cible, un simple clic n'en paie pas le prix.
	 */
	aimRuin(canvas, event, plan, geometry) {

		const THREE = this.crops.THREE;
		const box = canvas.getBoundingClientRect();
		const raycaster = new THREE.Raycaster();

		raycaster.setFromCamera(new THREE.Vector2((event.clientX - box.left) / box.width * 2 - 1, -(event.clientY - box.top) / box.height * 2 + 1), this.camera);

		const candidates = [];

		for(const e of this.decor.elements) {
			if(e.root?.visible === true) {
				candidates.push([e.root.children[0], () => this.decorRuin(e)]);
			}
		}

		if(this.sign?.group.visible === true) {
			candidates.push([this.sign.group, () => this.signRuin()]);
		}

		for(const { board } of this.boards?.boards ?? []) {
			if(board.visible) {
				candidates.push([board, () => this.boardRuin(board)]);
			}
		}

		for(const shelter of this.films.shelters) {
			if(shelter.meshes[0]?.visible === true && shelter !== this.films.touched) {
				candidates.push([shelter.meshes[0], () => this.shelterRuin(shelter)]);
			}
		}

		let nearest = null;

		for(const [object, make] of candidates) {
			const hit = raycaster.intersectObject(object, true)[0] ?? null;
			if(hit !== null && (nearest === null || hit.distance < nearest.distance)) {
				nearest = { distance: hit.distance, make };
			}
		}

		// Ce qui tombe d'une cible se pose sur le sol sous le point où il tombe, et sur la terre d'une planche
		const floor = bed => (x, z) => (bed ? MapScene.BED_BASE : 0) + geometry.height(x, -z);

		if(nearest !== null) {
			return { ...nearest.make(), floor: floor(false) };
		}

		// Une planche est fine et l'allée qui la borde ne vise rien : à défaut de planche sous le point, la plus proche à un doigt
		// près, en cercle autour de lui
		const reach = (event.pointerType === 'touch') ? 24 : 12;
		let touched = this.target(this.ground(canvas, event), geometry);

		for(let i = 0; i < 8 && touched === null; i++) {
			const angle = i / 8 * Math.PI * 2;
			touched = this.target(this.ground(canvas, { clientX: event.clientX + Math.cos(angle) * reach, clientY: event.clientY + Math.sin(angle) * reach }), geometry);
		}

		if(touched === null || this.ruins.busy('bed:'+ touched.bed)) {
			return null;
		}

		const r = geometry.beds.find(bed => bed.id === touched.bed) ?? null;

		if(r !== null) {
			return { ...this.bedRuin(plan, r), floor: floor(true) };
		}

		const whole = this.crops.beds.get(touched.bed) ?? null;

		return (whole === null || whole.whole === null) ? null : { ...this.wholeRuin(plan, whole), floor: floor(true) };

	}

	// Le sens d'un objet dans le monde autour de la verticale, comme `rotation.y`
	static yaw(object) {
		object.updateMatrixWorld(true);
		const m = object.matrixWorld.elements;
		return Math.atan2(-m[2], m[0]);
	}

	decorRuin(e) {

		const decor = this.decor;

		return {
			key: e,
			base: e.root.position.y,
			least: .6,
			angle: MapScene.yaw(e.root),
			// La copie garde la saison de l'original : un arbre d'automne garde son ton, une haie en fleurs reste fleurie. L'ancre de l'eau et de
			// sa berge porte leur courant, et non une place (`MapSceneDecor.wet()`). Les rides d'une mare se lisent à sa place au sol, que sa
			// saison donne dans son modèle : la copie, qui a quitté ce modèle, la porte telle qu'elle est au sol
			look: { material: decor.material, depth: decor.depthMaterial, name: 'decor', attributes: { season: 3, anchor: 3 }, points: ['anchor'], placed: season => season < MapSceneDecor.SEASON_WATER, still: ({ season, anchor }, v) => season.getX(v) === MapSceneDecor.SEASON_WATER && anchor.getY(v) === 0 },
			parts: () => [MapSceneRuins.part(e.root.children[0])],
			hide: () => decor.mask(e, true),
			show: () => decor.mask(e, false),
			shown: () => decor.layers.isShown(e.layer)
		};

	}

	signRuin() {

		const group = this.sign.group;
		const meshes = group.children.filter(child => child.isMesh);

		return {
			key: this.sign,
			base: group.position.y,
			least: .6,
			angle: MapScene.yaw(group),
			parts: () => meshes.map(mesh => MapSceneRuins.part(mesh)),
			hide: () => {
				group.visible = false;
			},
			show: () => {
				group.visible = true;
			}
		};

	}

	boardRuin(board) {

		const THREE = this.crops.THREE;

		return {
			key: board,
			base: board.position.y,
			least: .6,
			angle: MapScene.yaw(board),
			// Une pancarte tombe d'une pièce : en morceaux, son nom se lirait en miettes
			pieces: 1,
			parts: () => [{ ...MapSceneRuins.part(board), color: [this.boards.wood.color.clone(), new THREE.Color(MapSceneBoards.FACE)] }],
			hide: () => {
				board.visible = false;
			},
			show: () => {
				board.visible = true;
			}
		};

	}

	shelterRuin(shelter) {

		const r = shelter.rectangle;
		// Les arceaux sont des traits, sans triangle à copier : ils partent avec la bâche. La doublure ne fait que cacher les
		// planches sous la bâche : en éclats, elle doublerait chaque morceau d'une seconde couche teintée
		const meshes = shelter.pieces.filter(piece => piece.isMesh && piece.material !== this.field.liningMaterial);

		return {
			key: shelter,
			base: shelter.base,
			least: .6,
			angle: Math.atan2(r.u.n, r.u.x),
			opacity: shelter.rest,
			parts: () => meshes.map(mesh => MapSceneRuins.part(mesh)),
			hide: () => shelter.pieces.forEach(piece => {
				piece.visible = false;
			}),
			show: () => shelter.pieces.forEach(piece => {
				piece.visible = true;
			})
		};

	}

	/**
	 * La teinte de sommet de la terre copiée d'une planche en ruine, faite de `material` et du sol `soil` de sa parcelle. La matière
	 * de la ruine est blanche et multiplie cette teinte : celle de la terre de la structure, ou sous un sol à soi, que `bedTexture()`
	 * multiplie par la couleur de ce sol, l'ombre de l'abri seule.
	 */
	ruinSoil(material, soil) {

		if(soil === null) {
			return material.color.clone();
		}

		const shade = (material === this.materials.soilGreenhouse) ? MapScene.GREENHOUSE_SHADE : 1;

		return new this.crops.THREE.Color('#ffffff').multiplyScalar(shade);

	}

	/**
	 * Une planche dessinée en cible : sa terre et tout ce qui pousse dessus. Masquée, sa terre s'efface de la terre fusionnée et ses
	 * cultures ne se posent plus, jusqu'à ce que show() les rende.
	 */
	bedRuin(plan, r) {

		const THREE = this.crops.THREE;
		const middle = ScenePlanGeometry.add(r.origin, ScenePlanGeometry.add(ScenePlanGeometry.mul(r.u, r.length / 2), ScenePlanGeometry.mul(r.w, r.width / 2)));

		// La planche d'un jardin de pérennes n'a pas de lit de terre (`MapSceneCrops.grassed()`) : seuls ses plants se copient
		const slab = this.field.slabs.get(r.id) ?? null;

		return {
			key: 'bed:'+ r.id,
			base: MapScene.BED_BASE + this.geometry.height(middle.x, middle.n),
			least: 1.2,
			bed: true,
			angle: Math.atan2(r.u.n, r.u.x),
			// La terre copiée garde son bord grignoté et ses aplats : la copie prend la place de l'original sans qu'on la voie
			look: { material: this.materials.soil, depth: null, name: 'bed', attributes: { bedEdge: 3, bedSize: 2, bedSoil: 4 }, points: [] },
			parts: () => {

				if(slab === null) {
					return this.crops.parts(r);
				}

				const zoneSoil = this.field.soils.get(r.zone) ?? null;
				const soil = MapScene.bed(THREE, this.geometry, r, undefined, zoneSoil);

				return [
					{ geometry: soil, matrix: new THREE.Matrix4().makeTranslation(0, MapScene.BED_BASE, 0), color: this.ruinSoil(slab.mesh.material, zoneSoil), ground: true },
					...this.crops.parts(r)
				];

			},
			hide: () => {
				if(slab !== null) {
					this.slab(r.id, false);
				}
				this.crops.ruined.add(r.id);
				this.show(plan);
			},
			show: () => {
				if(slab !== null) {
					this.slab(r.id, true);
				}
				this.crops.ruined.delete(r.id);
				this.show(plan);
			}
		};

	}

	/**
	 * Un jardin sans planche dessinée en cible, comme une planche : la terre de ses bandes du jour et tout ce qui y pousse. Masqué, il
	 * ne porte plus rien, terre comprise, jusqu'à ce que show() le rende.
	 */
	wholeRuin(plan, bed) {

		const THREE = this.crops.THREE;
		const r = bed.rectangle;
		const middle = ScenePlanGeometry.centroid(bed.whole.points);
		const material = MapScene.sheltered(bed.whole) ? this.materials.soilGreenhouse : this.materials.soil;

		return {
			key: 'bed:'+ bed.id,
			base: MapScene.BED_BASE + this.geometry.height(middle.x, middle.n),
			least: 1.2,
			bed: true,
			angle: Math.atan2(r.u.n, r.u.x),
			look: { material: this.materials.soil, depth: null, name: 'bed', attributes: { bedEdge: 3, bedSize: 2, bedSoil: 4 }, points: [] },
			parts: () => [
				...this.crops.soiled(bed.id).map(geometry => ({ geometry, matrix: new THREE.Matrix4().makeTranslation(0, MapScene.BED_BASE, 0), color: this.ruinSoil(material, this.field.soils.get(bed.zone) ?? null), ground: true })),
				...this.crops.parts(r, bed.whole.points)
			],
			hide: () => {
				this.crops.ruined.add(bed.id);
				this.show(plan);
			},
			show: () => {
				this.crops.ruined.delete(bed.id);
				this.show(plan);
			}
		};

	}

	slab(id, shown) {

		const slab = this.field.slabs.get(id);
		const position = slab.mesh.geometry.attributes.position;
		const range = position.array.subarray(slab.start * 3, (slab.start + slab.count) * 3);

		if(shown) {
			range.set(slab.saved);
			slab.saved = null;
		} else {
			slab.saved = range.slice();
			range.fill(0);
		}

		position.needsUpdate = true;

	}

	choose(plan, target) {
		this.selected = target;
		this.show(plan);
	}

	bedCenter(id) {

		const G = ScenePlanGeometry;
		const r = this.geometry.beds.find(bed => bed.id === id) ?? this.crops.beds.get(id)?.rectangle ?? null;

		return (r === null) ? null : G.add(G.add(r.origin, G.mul(r.u, r.length / 2)), G.mul(r.w, r.width / 2));

	}

	drawMarker(time) {

		const at = this.markerAt;

		this.marker.visible = (at !== null && this.photo === false);

		if(this.marker.visible === false) {
			return;
		}

		const size = Math.max(1, (this.camera.top - this.camera.bottom) / this.camera.zoom / MapScene.MARKER_SCREEN);

		this.marker.scale.setScalar(size);
		this.marker.position.set(at.x, MapScene.BED_BASE + MapScene.MARKER_HEIGHT + (1 + Math.sin(time / 1000 * 3)) * .4 * size + this.geometry.height(at.x, at.n), -at.n);
		this.marker.rotation.y = time / 1000 * 1.8;

	}

	/**
	 * Les récoltes rangées par lundi pour les bulles, et le point d'où part la bulle de chaque série : le milieu de sa
	 * première planche dessinée.
	 */
	prepareHarvests(plan) {

		const G = ScenePlanGeometry;
		const stage = this.crops.stage;

		this.harvestWeeks = new Map();

		for(const harvests of SeriesSheet.group(plan.harvests, plan.columns.harvests).values()) {
			for(const harvest of harvests) {
				const { year, week } = stage.week(harvest.date);
				MapScene.push(this.harvestWeeks, stage.monday(year, week), harvest);
			}
		}

		this.centers = new Map();

		for(const bed of this.crops.beds.values()) {

			const center = (bed.whole !== null) ? null : this.bedCenter(bed.id);

			for(const place of bed.places) {

				const band = (bed.whole !== null) ? (bed.bands.get(place.id) ?? null) : null;

				if(this.centers.has(place.series) === false && (bed.whole === null || band !== null)) {
					this.centers.set(place.series, (band !== null) ? G.centroid(band.outline) : center);
				}

			}

		}

	}

	/**
	 * Les mois sous la frise. Un mois se pose à son premier jour ; le choisir y mène et arrête la lecture, comme le curseur.
	 */
	bindTimeline(plan, play, pause) {

		const months = this.container.qs('[data-scene-months]');
		const first = this.crops.stage.monday(plan.season, 1);

		// Le film de la saison redessine cette frise dans son image (MapSceneRecord) : il la lit ici
		this.months = { span: Number(this.container.qs('[data-scene-day]').max), list: [] };

		for(let month = 1; month <= 12; month++) {

			const date = plan.season +'-'+ String(month).padStart(2, '0') +'-01';
			// Le 1er janvier tombe souvent dans la dernière semaine de l'année d'avant
			const day = Math.max(0, MapScene.daysBetween(first, date));
			const label = MapScene.dayText(date, { month: 'short' }).replace('.', '');

			const link = document.createElement('a');
			link.textContent = label;
			link.style.left = (day / this.months.span * 100) +'%';
			link.dataset.day = day;

			months.append(link);
			this.months.list.push({ day, label });

		}

		months.addEventListener('click', event => {

			const link = event.target.closest('[data-day]');

			if(link !== null) {
				this.stopPlaying(plan, play, pause, false);
				this.goDay(plan, Number(link.dataset.day));
			}

		});

		// La lecture refait la fiche chaque jour : arrêtée dès l'appui, elle laisse en place ce qui recevra le clic
		this.container.qs('[data-scene-sheet]').addEventListener('pointerdown', () => this.stopPlaying(plan, play, pause, false));

	}

	/**
	 * Les flèches et la liste des saisons. Une flèche part de la saison demandée quand sa réponse n'est pas encore là : deux appuis de suite
	 * mènent deux saisons plus loin. La page publique, qui ne montre qu'une saison, n'a ni l'une ni les autres.
	 */
	bindSeasons(plan) {

		const button = this.container.qs('[data-scene-seasons]');

		if(button === null) {
			return;
		}

		// La liste ouverte quitte la scène pour le <body> : ses entrées se retiennent tant qu'elle y est encore
		const urls = new Map();

		this.container.qsa('[data-scene-season-item]', item => {
			const season = Number(item.dataset.sceneSeasonItem);
			urls.set(season, item.dataset.url);
			item.addEventListener('click', () => this.changeSeason(plan, button, urls, season));
		});

		this.container.qsa('[data-scene-season-step]', step => step.addEventListener('click', () => {

			const season = (this.wanted ?? plan.season) + Number(step.dataset.sceneSeasonStep);

			if(urls.has(season)) {
				this.changeSeason(plan, button, urls, season);
			}

		}));

		button.addEventListener('dropdownAfterShow', event => SceneDropdown.follow(this.container, button, event.detail.list));

	}

	/**
	 * Une autre saison à la place de celle-ci, sans quitter la page. Le serveur rend ce que la page montrerait à l'adresse de cette saison : sa scène,
	 * son titre et ses onglets. La scène se remonte à la même date avec ce que `suspend()` lui laisse, et l'adresse entre dans
	 * l'historique, où le retour arrière la retrouve. Un refus ou une panne, que le bandeau du cadriciel dit, laisse la page comme elle
	 * est. Seule la dernière saison demandée s'affiche, et redemander celle de l'écran abandonne la demande en cours.
	 */
	changeSeason(plan, button, urls, season) {

		this.keepSeason();
		Lime.Alert.hideStaticErrors();

		if(season === plan.season) {
			return Promise.resolve();
		}

		this.wanted = season;

		const url = urls.get(season);
		const ask = () => new Ajax.Query(button).method('get').url(url).latest(MapScene.SEASON_KEY).showMissing().showFailure().waiter(Lime.getZIndex(), 333).fetch();

		// Au doigt, la liste qui se ferme quitte l'historique par un retour que le navigateur joue plus tard : l'adresse s'y pose après lui
		return this.afterDecor(ask).then(json => Lime.Dropdown.purge().then(() => json)).then(json => {

			if(this.closed || this.wanted !== season) {
				return;
			}

			if(Ajax.Instruction.isRefused(json)) {
				this.wanted = null;
				MapSceneRecord.raise(this.container);
				return;
			}

			const page = new DOMParser().parseFromString(json.scene, 'text/html');
			const fresh = page.getElementById('map-scene');
			const wrapper = this.container.parentElement;

			// Ouverte sans saison dans son adresse, la page montre la dernière regardée : le retour arrière doit rendre celle de l'écran
			Lime.History.replaceState(urls.get(plan.season));
			Lime.History.push(url);
			document.body.dataset.context = url;

			qs('.structure-template-main-title .util-page-band', node => node.renderOuter(json.title));
			qs('.tabs-page', node => node.renderOuter(json.views));

			// Le compte des planches sans tracé est à la saison
			wrapper.qs('.map-scene-undrawn', node => node.remove());
			page.querySelectorAll('.map-scene-undrawn').forEach(node => wrapper.prepend(node));

			const day = this.sameDay(plan.season, season, Number(fresh.querySelector('[data-scene-day]').max));

			MapScene.restart(fresh, day, { structure: plan.structure, ...this.suspend() });

		}, () => {

			if(this.closed === false && this.wanted === season) {
				this.wanted = null;
				MapSceneRecord.raise(this.container);
			}

		});

	}

	/**
	 * La saison de l'écran reste : celle qu'on attend encore ne s'affichera pas.
	 */
	keepSeason() {

		if(this.wanted !== null) {
			this.wanted = null;
			Ajax.Query.cancel(MapScene.SEASON_KEY);
		}

	}

	/**
	 * Le jour de la frise de `season` qui a la date du jour montré, un an plus tôt ou plus tard. Une saison commence et finit dans les
	 * années voisines, à des dates qui changent d'une saison à l'autre : au-delà de `last`, son dernier jour, ou de son premier, le plus proche.
	 */
	sameDay(from, season, last) {

		const { stage } = this.crops;
		const [year, month, day] = MapScene.addDays(stage.monday(from, this.week), this.day).split('-').map(Number);
		const date = new Date(Date.UTC(year + season - from, month - 1, day)).toISOString().slice(0, 10);

		return Math.max(0, Math.min(last, MapScene.daysBetween(stage.monday(season, 1), date)));

	}

	/**
	 * Ce que `ask()` relit au serveur derrière les écritures du décor encore en file, et relit encore quand un geste en met une pendant la
	 * lecture : sans quoi l'élément écrit manquerait à la scène relue et au journal d'Annuler.
	 */
	afterDecor(ask) {

		const queued = this.decor.queue;

		return queued.then(ask).then(json => (this.closed === false && this.decor.queue !== queued) ? this.afterDecor(ask) : json);

	}

	/**
	 * Le relief allumé ou éteint, la scène remontée au jour montré quand elle revient, avec ce que `suspend()` lui laisse de celle-ci. Elle
	 * se relit au serveur : celle de la page dirait le décor de son ouverture, sans ce que la séance y a posé. L'équipe reste celle de la
	 * page, que l'écran met en forme et que le serveur ne renvoie pas. Un échec, que le bandeau du cadriciel dit, laisse la scène et le
	 * choix tels quels.
	 */
	toggleRelief(plan, shown) {

		const ask = () => new Ajax.Query(this.container).method('get').url('/map/scene:get?id='+ plan.structure +'&season='+ plan.season).fetch();

		return this.afterDecor(ask).then(json => {

			// Le mode photo ouvert entre-temps garde sa scène et la barre qui en sort
			if(this.closed || this.photo) {
				return;
			}

			MapSceneRelief.remember(this.container, shown);

			const fresh = MapScene.pristine.cloneNode(true);
			fresh.dataset.scene = JSON.stringify({ ...json.scene, team: plan.team });

			MapScene.restart(fresh, this.dayIndex(), { structure: plan.structure, ...this.suspend() });

		}, () => {});

	}

	/**
	 * Ce que la scène remontée par `restart()` reprend de celle-ci : la vue par sa cible au sol, l'écart de la caméra et le zoom, la
	 * zone et l'espèce choisies, la lecture en cours et sa vitesse, et la pose du décor (`MapSceneDecor.suspend()`). Un vol en cours se pose
	 * d'abord là où il allait. `framed` dit que la scène remontée refait le cadrage choisi dans la liste sur son sol : la vue est encore celle
	 * de toute la structure, ou un retour menait à la parcelle choisie. Une parcelle déjà atteinte garde sa vue. L'origine du plan est au
	 * milieu des parcelles de sa saison : la cible se mesure depuis la parcelle la plus proche, qui n'a pas les mêmes coordonnées d'une saison
	 * à l'autre.
	 */
	suspend() {

		const { ambience, camera, controls: { target } } = this, { returning } = ambience;

		ambience.settle();

		// Sans relief, la cible d'une vue cadrée au-dessus de la frise est sous le sol (`frame()`) : le point regardé est celui où le regard touche le sol
		const offset = camera.position.clone().sub(target), under = (target.y - this.geometry.height(target.x, -target.z)) / offset.y;

		const seen = { x: target.x - offset.x * under, n: offset.z * under - target.z };
		const G = ScenePlanGeometry;
		const near = [...this.geometry.zones]
			.map(([zone, outline]) => ({ zone, away: G.sub(seen, G.centroid(outline)) }))
			.sort((a, b) => G.length(a.away) - G.length(b.away))[0];

		return {
			view: { ...near, offset: offset.toArray(), zoom: camera.zoom },
			framed: (this.zone === null) ? this.holdsFrame() : returning,
			zone: this.zone,
			species: this.species,
			playing: this.player !== null,
			// Pendant un film, `factor` est la vitesse du film : celle de la lecture reste choisie dans la liste
			speed: Number(this.speed.items.find(item => item.classList.contains('selected')).dataset.sceneSpeedItem),
			decor: this.decor.suspend()
		};

	}

	/**
	 * La scène remontée reprend ce que `suspend()` a relevé de celle d'avant. La zone revient sans le cadrage que son sélecteur
	 * déclenche, puis la pose, dont l'ouverture change le plancher du zoom, et la vue ensuite, bornée à ce plancher. Sa cible se
	 * repose sur le sol de la scène neuve : allumer ou éteindre le relief change la hauteur du sol sous elle. Une saison qui n'a pas la
	 * parcelle choisie, ou celle qu'on regardait, se montre en entier.
	 */
	resume(THREE, plan, geometry) {

		const { view, framed, zone, species, playing, speed, decor } = this.resumed;

		this.resumed = null;

		const select = this.container.qs('[data-scene-zone]');
		this.zone = geometry.zones.has(zone) ? zone : null;

		if(select !== null) {
			select.value = this.zone ?? '';
		}

		this.species = species;
		this.speed.choose(this.speed.items.find(item => Number(item.dataset.sceneSpeedItem) === speed));
		this.show(plan);

		this.decor.resume(decor);

		const outline = geometry.zones.get(view.zone);

		if(outline !== undefined) {

			const G = ScenePlanGeometry;
			const { x, n } = G.add(G.centroid(outline), view.away);
			const target = new THREE.Vector3(x, geometry.height(x, n), -n);

			this.controls.target.copy(target);
			this.camera.position.copy(target).add(new THREE.Vector3(...view.offset));
			this.camera.zoom = Math.max(this.controls.minZoom, Math.min(this.controls.maxZoom, view.zoom));
			this.camera.lookAt(target);
			this.camera.updateProjectionMatrix();
			this.controls.update();

		}

		if(framed || outline === undefined || this.zone !== zone) {
			this.frameChosen(THREE);
		}

		if(playing) {
			this.container.qs('[data-scene-play]').click();
		}

	}

	goDay(plan, index) {
		this.place(index);
		this.show(plan);
	}

	/**
	 * Le mode photo, par son bouton ou la touche P, retire tout ce qui n'est pas la scène ; Échap en sort. L'espace lance et arrête
	 * la lecture, hors d'un champ de saisie et d'un bouton atteint au clavier, qu'il active. Le bouton qu'un clic de souris a laissé
	 * sous le focus le perd : l'espace le cliquerait aussi.
	 */
	bindPhoto(plan, play, pause) {

		const bar = this.container.qs('[data-scene-photo-bar]');

		// Ce qui était choisi se retire de l'image et se rechoisit à la sortie
		let chosen = null;

		// L'image à garder qui attend un paysage en train de se monter, et l'heure où elle ne l'attend plus
		let kept = null, until = null;

		const forget = () => { clearTimeout(kept); until = null; };
		this.disposables.push({ dispose: forget });

		const photo = on => {

			// Au clavier, le focus suit ce qui reste à l'écran : la barre du mode photo, puis le bouton qui l'a ouverte (SceneSwap.swap())
			const focused = ((on ? this.container : bar).contains(document.activeElement) && document.activeElement.matches(':focus-visible'));

			this.photo = on;
			this.container.classList.toggle('map-scene-photo', on);
			bar.classList.toggle('hide', on === false);

			if(focused) {
				(on ? save : button).focus();
			}

			if(on) {
				this.keepSeason();
				this.hold.cancel();
				chosen = this.selected;
				this.stopPlaying(plan, play, pause, false);
				this.choose(plan, null);
			} else {

				forget();
				this.record.cancel();

				if(chosen !== null) {
					this.choose(plan, chosen);
					chosen = null;
				}

			}

		};

		const button = this.container.qs('[data-scene-photo]');
		const save = this.container.qs('[data-scene-photo-save]');
		button.addEventListener('click', () => photo(true));
		this.container.qs('[data-scene-photo-close]').addEventListener('click', () => photo(false));

		// La pose du décor prend la scène et coupe le clic sur elle : la fiche s'y ferme et le mode photo n'y entre pas. Le bouton
		// Décor ne se montre que hors de la pose, quelle que soit la façon d'en sortir
		const decor = this.container.qs('[data-scene-decor]');

		if(decor !== null) {

			const watch = new MutationObserver(() => {

				const posing = decor.classList.contains('hide');
				button.classList.toggle('hide', posing);

				// Un élément masqué par un effet partirait masqué à l'enregistrement de la pose : tout revient avant
				if(posing) {
					this.keepSeason();
					this.hold.cancel();
					this.ruins.reset();
					this.choose(plan, null);
				}

			});

			watch.observe(decor, { attributes: true, attributeFilter: ['class'] });
			this.disposables.push({ dispose: () => watch.disconnect() });

		}

		const keep = () => {

			clearTimeout(kept);
			until ??= performance.now() + MapScene.COMPOSING;

			if(this.composing && performance.now() < until) {
				kept = setTimeout(keep, 50);
				return;
			}

			until = null;

			// Le canevas ne garde pas son image après l'affichage : elle se lit dans la tâche même qui la dessine. Les cultures y sont pleines,
			// même là où l'écran les allège pour rester fluide
			this.detail.full(() => this.renderer.render(this.scene, this.camera));

			const image = document.createElement('canvas');
			image.width = this.renderer.domElement.width;
			image.height = this.renderer.domElement.height;

			const context = image.getContext('2d');
			SceneLoader.copyImage(this.renderer, context);
			MapSceneRecord.writeCredit(context, this.container);

			image.toBlob(blob => {

				const link = document.createElement('a');
				link.href = URL.createObjectURL(blob);
				link.download = this.texts.photo.replace('{week}', this.week);
				link.click();

				setTimeout(() => URL.revokeObjectURL(link.href));

			});

		};

		save.addEventListener('click', keep);

		this.onKey = event => {

			if(this.decor.active || event.ctrlKey || event.metaKey || event.altKey || event.target.closest?.('input:not([type="range"]), select, textarea, [contenteditable]')) {
				return;
			}

			if(event.key === 'Escape') {

				// Pendant un film, Échap l'arrête et laisse en mode photo : un second Échap en sort
				if(this.record.active) {
					this.record.cancel();
				} else if(this.photo) {
					photo(false);
				} else if(this.selected !== null) {
					this.choose(plan, null);
				}

			} else if(event.key === 'p' || event.key === 'P') {
				photo(this.photo === false);
			} else if(event.code === 'Space' && this.photo === false && event.target.matches?.('button:focus-visible') !== true) {

				event.preventDefault();
				document.activeElement?.blur();

				if(this.player === null) {
					play.click();
				} else {
					pause.click();
				}

			}

		};

		window.addEventListener('keydown', this.onKey);

	}

	/**
	 * Les bulles des récoltes de la semaine, une par série, qui sortent le lundi pendant la lecture.
	 */
	showBubbles(plan, playing) {

		// Le visiteur reçoit les récoltes sans unité et rapportées à la série (`SceneLib::getForPublic()`) : elles règlent la pousse et
		// la cueillette, une bulle en ferait un chiffre à lire
		if(this.public) {
			return;
		}

		const monday = this.crops.stage.monday(plan.season, this.week);
		const harvests = this.harvestWeeks.get(monday) ?? [];

		this.bubbles.hold(this.week);

		if(playing && this.day === 0 && harvests.length > 0) {

			const bySeries = new Map();

			for(const harvest of harvests) {
				MapScene.push(bySeries, harvest.series, harvest);
			}

			this.bubbles.show(this.week, [...bySeries].filter(([series]) => this.centers.has(series)).map(([series, list]) => ({ at: this.centers.get(series), harvests: list })), this.texts);

		}

	}

	/**
	 * Pendant la lecture, une série debout la veille et partie le jour montré éclate au-dessus de sa planche.
	 */
	burst(segments, playing) {

		const standing = new Map(segments.map(segment => [segment.key, segment]));

		if(playing && this.standing !== null) {
			for(const [key, segment] of this.standing) {
				if(standing.has(key) === false) {
					this.sparks.burst(segment);
				}
			}
		}

		this.standing = playing ? standing : null;

	}

	/**
	 * Le terrain lu du serveur, chaque valeur que la scène ne connaît pas remplacée par la première de sa table. Une version du
	 * client plus ancienne que la base peut recevoir une herbe ou un sol qu'elle ne sait pas peindre.
	 */
	static readTerrain({ grass, soil, meadow }) {

		const known = (table, value) => Object.hasOwn(table, value) ? value : Object.keys(table)[0];

		return {
			grass: known(MapScene.GRASSES, grass),
			soil: known(MapScene.SOILS, soil),
			meadow: known(MapScene.MEADOWS, meadow)
		};

	}

	// Le fond d'une parcelle, qui n'a pas de défaut à elle : une valeur que la scène ne connaît pas reprend, comme NULL, celui de la
	// structure
	static readMeadow(meadow) {
		return Object.hasOwn(MapScene.MEADOWS, meadow) ? meadow : null;
	}

	/**
	 * Peint l'herbe et le sol choisis. La saison part de cette herbe, ses aplats prennent son écart et la terre des planches
	 * prend le sol, avec son cadre si elle est claire.
	 */
	setTerrain({ grass, soil }) {

		this.season.useGrass(grass);
		this.grassStep.value = MapScene.GRASSES[grass].step;

		const color = MapScene.SOILS[soil];

		this.materials.soil.color.set(color);
		this.materials.soilGreenhouse.color.set(color).multiplyScalar(MapScene.GREENHOUSE_SHADE);
		this.bedFrame.value = MapScene.framed(soil) ? 1 : 0;

	}

	/**
	 * Une terre est claire quand la luminance relative de sa couleur dépasse BED_FRAME_LUMINANCE. Elle se lit sur le sol tel qu'on
	 * le choisit : sous abri, la terre plus sombre garde le cadre de sa planche voisine à l'air.
	 */
	static framed(soil) {

		const linear = channel => (channel <= .04045) ? channel / 12.92 : ((channel + .055) / 1.055) ** 2.4;
		const [red, green, blue] = [1, 3, 5].map(i => linear(parseInt(MapScene.SOILS[soil].slice(i, i + 2), 16) / 255));

		return .2126 * red + .7152 * green + .0722 * blue > MapScene.BED_FRAME_LUMINANCE;

	}

	/**
	 * La lumière du jour : la hauteur, la couleur et la force du soleil, l'appoint du ciel, la teinte du ciel et du pré.
	 */
	light(date) {

		const light = this.season.at(date);

		this.ambience.prepare(this.week, this.player !== null, this.speed.factor, { sun: this.sun, hemisphere: this.hemisphere, ground: this.materials.ground, grassRatio: this.grassZones.grassRatio.value });
		this.shown = date;

		this.sun.intensity = light.force;
		this.sun.color.setRGB(...light.sun);
		this.sun.position.copy(this.sun.target.position).add(this.ambience.sun(date, light.offset));
		this.hemisphere.intensity = light.fill;

		this.ambience.sky(light.sky);

		const materials = this.materials;
		materials.ground.color.setRGB(...light.grass);

		MapScene.grassRatios(this.grassZones, light);

		this.decor.season(date, light.path);

	}

	/**
	 * Le liseré au sol autour de chaque série de l'espèce choisie : un rectangle d'instance par côté, sa normale tournée vers
	 * l'extérieur, remis à l'épaisseur voulue quand le zoom change.
	 */
	setOutline(chosen) {

		const THREE = this.crops.THREE;
		const outline = this.outline;
		const y = MapScene.BED_BASE + MapScene.BED_HEIGHT + MapScene.OUTLINE_LIFT;

		outline.edges = chosen.outline.flatMap(points => {

			const middle = ScenePlanGeometry.centroid(points);

			return points.map((a, i) => {

				const b = points[(i + 1) % points.length];
				const along = ScenePlanGeometry.sub(b, a);
				const length = ScenePlanGeometry.length(along);
				const center = ScenePlanGeometry.lerp(a, b, .5);
				const out = { x: -along.n / length, n: along.x / length };
				const side = (ScenePlanGeometry.dot(out, ScenePlanGeometry.sub(center, middle)) < 0) ? -1 : 1;

				return { center, out: ScenePlanGeometry.mul(out, side), length, angle: Math.atan2(along.n, along.x), y };

			});

		});

		outline.thickness = 0;

		// Le maillage ne se refait que pour grandir
		if((outline.mesh === null && outline.edges.length === 0) || (outline.mesh !== null && outline.edges.length <= outline.mesh.instanceMatrix.count)) {
			return;
		}

		// InstancedMesh.dispose() ne libère que les attributs d'instance, la géométrie se libère à part
		if(outline.mesh !== null) {
			this.scene.remove(outline.mesh);
			outline.mesh.geometry.dispose();
			outline.mesh.dispose();
		}

		outline.mesh = new THREE.InstancedMesh(new THREE.PlaneGeometry(1, 1).rotateX(-Math.PI / 2), this.materials.outline, outline.edges.length * 2);
		outline.mesh.frustumCulled = false;
		outline.side ??= new THREE.Object3D();
		this.scene.add(outline.mesh);

	}

	drawOutline(thickness) {

		const outline = this.outline;

		if(outline.mesh === null || thickness === outline.thickness) {
			return;
		}

		outline.thickness = thickness;

		outline.edges.forEach((edge, i) => {

			const center = ScenePlanGeometry.add(edge.center, ScenePlanGeometry.mul(edge.out, thickness / 2));

			outline.side.position.set(center.x, edge.y, -center.n);
			outline.side.rotation.set(0, edge.angle, 0);
			outline.side.scale.set(edge.length + thickness * 2, 1, thickness);
			outline.side.updateMatrix();

			outline.mesh.setMatrixAt(i, this.geometry.lean(outline.side.matrix));

		});

		outline.mesh.count = outline.edges.length;
		outline.mesh.instanceMatrix.needsUpdate = true;

	}

	// Cadre ce que le sélecteur de zone a choisi : toute la structure, ou une zone. En plusieurs lieux, elle se cadre comme avec le paysage.
	// Le paysage rallumé en recule comme la première fois
	frameChosen(THREE, landscaped = this.spread) {

		this.landscapeSeen = false;
		this.wholeView = null;

		if(this.zone === null) {

			this.frame(THREE, landscaped ? this.framedWhole() : this.everything);

			if(landscaped) {
				this.frameLandscape();
			}

			const view = this.currentView();

			// L'interrupteur peut éteindre le paysage sans toucher à cette vue : sa place reste celle qu'elle a lue
			this.wholeView = { ...view, landscaped, room: this.wholeRoom(landscaped) };

			// Cadrée avant que le paysage ne se voie, elle le sera de nouveau à sa première image (`followLandscape()`) : une vue cadrée sans
			// lui y va alors, les autres y sont déjà
			if(this.landscaped && (landscaped === false || this.landscape?.mounted !== true)) {
				this.landscapeView = { ...view, whole: true };
			}

			return;

		}

		const id = this.zone;
		const beds = this.geometry.beds.filter(bed => bed.zone === id);

		// Une zone se serre sur ses planches ; sans planche, sur son contour
		this.frame(THREE, beds.length > 0 ? beds.flatMap(bed => this.geometry.corners(bed)) : this.geometry.zones.get(id));

	}

	/**
	 * Cadre de nouveau ce que `frameChosen()` cadrait. Paysage allumé mais pas encore vu, une vue de toute la structure cadrée sans lui le
	 * reste, plancher du zoom compris : elle reculera quand il se verra (`followLandscape()`).
	 */
	frameAgain() {

		const { controls, landscape, landscapeView, wholeView } = this, { minZoom } = controls;
		const waits = (this.landscaped && wholeView?.landscaped === false && (landscapeView !== null || landscape?.mounted !== true));

		if(waits === false) {
			this.frameChosen(this.crops.THREE);
			return;
		}

		controls.minZoom = this.zoomFloor(this.usable(), this.decor.active, false);
		this.frameChosen(this.crops.THREE, false);
		controls.minZoom = minZoom;

	}

	/**
	 * La place de la vue a changé : le canevas, la frise ou les boutons. Celle de toute la structure s'y recadre sans animation, tant que
	 * l'utilisateur n'y a pas touché, et un vol qui y va finit dans la nouvelle place. La pose du décor et la photo gardent leur vue.
	 */
	refitWhole() {

		const { ambience, camera, controls, wholeView } = this, { flight } = ambience;

		if(this.decor.active || this.photo || this.holdsFrame() === false || this.wholeRoom(wholeView.landscaped) === wholeView.room) {
			return;
		}

		ambience.landIntro();
		controls.minZoom = this.zoomFloor(this.usable(), false);

		if(flight !== null && flight.turn === 0) {
			this.reframe();
		} else {

			this.frameAgain();

			if(flight !== null) {
				ambience.startIntro(camera, controls, { start: flight.start, floor: flight.floor * camera.zoom / flight.zoom });
			}

		}

	}

	// La vue est celle de toute la structure telle que la scène l'a cadrée, ou un vol y mène : l'utilisateur ne l'a pas bougée
	holdsFrame() {
		return (this.wholeView !== null && this.isAt(this.wholeView));
	}

	// La place que lit le cadrage de toute la structure : la part visible et, paysage allumé, ce que les boutons en laissent
	wholeRoom(landscaped) {
		const { open, free } = this.clearings();
		return String(landscaped ? [open, free] : open);
	}

	/**
	 * Le plancher du zoom, le plus large des cadrages que la scène propose : au-delà, la structure rapetisse au milieu d'un pré où il
	 * n'y a rien à voir. Pendant la pose du décor, la portée de pose en est un :
	 * un élément posé au plus loin des parcelles doit pouvoir se voir en entier. Le paysage allumé en est un autre, LANDSCAPE_AROUND
	 * mètres autour de la structure, et plusieurs lieux aussi, paysage éteint compris. La terre de chacun y tient sous la rangée de
	 * boutons, dont la place ne se mesure pas quand la vue n'a plus rien à lui céder : la boucle des images demande ce plancher-là à
	 * chaque image.
	 */
	zoomFloor(usable, posing, landscaped = this.spread) {

		const floors = [...this.framings, ...(posing ? [this.framingReach] : [])].map(({ width, height }) => this.fit(width, height, usable));

		if(landscaped) {
			const { width, height } = this.framingLandscape, row = (usable > MapScene.USABLE_LEAST && this.geometry.land.islands.length > 1) ? this.rowShare() : 0;
			floors.push(this.fit(width, height, Math.max(MapScene.USABLE_LEAST, usable - row)));
		}

		return Math.min(...floors, this.controls.maxZoom);

	}

	/**
	 * Le canevas a changé de taille : le plancher du zoom la suit, et la vue reste dans ses bornes. Rend vrai quand elle est à ramener
	 * au cadrage choisi : le canevas d'un téléphone change de taille quand la pose se ferme, après `setPosing()`, et une vue que ce
	 * plancher laisse trop loin s'arrêterait sur place au milieu du pré.
	 */
	boundZoom(usable) {

		const { ambience, camera, controls } = this, { returning } = ambience;

		if(returning) {
			ambience.landIntro();
		}

		controls.minZoom = this.zoomFloor(usable, this.decor.active);

		// Celui d'un téléphone change aussi quand la carte des calques se ferme, le paysage à peine allumé ou éteint : la vue en chemin vers
		// le cadrage choisi continue vers celui du nouveau canevas, sans sauter
		if(returning) {
			this.reframe();
			return false;
		}

		// Paysage allumé, une vue au plancher y reste : la recadrer annulerait le recul
		const beyond = (this.spread === false && camera.zoom < controls.minZoom);

		const framed = this.holdsFrame();

		camera.zoom = Math.max(controls.minZoom, Math.min(camera.zoom, controls.maxZoom));
		camera.updateProjectionMatrix();

		// Celle de toute la structure, que ces bornes serrent, reste à recadrer (`refitWhole()`), même dans la place qu'elle avait
		if(framed && this.holdsFrame() === false) {
			this.wholeView = { ...this.wholeView, ...this.currentView(), room: null };
		}

		return beyond;

	}

	// La pose du décor s'ouvre ou se ferme : le plancher du zoom la suit, et une vue restée plus loin que lui revient au cadrage choisi
	setPosing(THREE) {

		this.controls.minZoom = this.zoomFloor(this.usable(), this.decor.active);

		if(this.camera.zoom < this.controls.minZoom) {
			this.frameChosen(THREE);
		}

	}

	/**
	 * Cadre des points du sol à la place de la vue, sans changer l'angle de la caméra : la vue se
	 * centre sur ce qu'ils couvrent à l'écran, puis le zoom les fait tenir. L'ombre du soleil suit,
	 * bornée à ce qui est regardé : étirée sur toute une structure, elle serait floue. Sans `closer`, le
	 * zoom ne fait que reculer.
	 */
	frame(THREE, points, closer = true) {

		if(points.length === 0) {
			return;
		}

		// Le survol rejouerait à l'image suivante sa propre cible et son zoom par-dessus ce cadrage
		this.ambience.landIntro();

		const camera = this.camera;
		const offset = camera.position.clone().sub(this.controls.target);

		const xs = points.map(p => p.x);
		const ns = points.map(p => p.n);
		const heights = points.map(p => this.geometry.height(p.x, p.n));
		const center = new THREE.Vector3((Math.min(...xs) + Math.max(...xs)) / 2, heights.reduce((sum, height) => sum + height, 0) / heights.length, -(Math.min(...ns) + Math.max(...ns)) / 2);

		this.controls.target.copy(center);
		camera.position.copy(center).add(offset);
		camera.lookAt(center);
		camera.updateMatrixWorld();

		let minX = Infinity, maxX = -Infinity, minY = Infinity, maxY = -Infinity;
		const point = new THREE.Vector3();

		for(const [i, p] of points.entries()) {
			for(const lift of [0, 2]) {

				point.set(p.x, heights[i] + lift, -p.n).applyMatrix4(camera.matrixWorldInverse);

				minX = Math.min(minX, point.x);
				maxX = Math.max(maxX, point.x);
				minY = Math.min(minY, point.y);
				maxY = Math.max(maxY, point.y);

			}
		}

		const pan = new THREE.Vector3((minX + maxX) / 2, (minY + maxY) / 2, 0).transformDirection(camera.matrixWorld).multiplyScalar(Math.hypot((minX + maxX) / 2, (minY + maxY) / 2));
		this.controls.target.add(pan);
		camera.position.add(pan);

		const usable = this.usable();

		const fitted = this.fit(maxX - minX, maxY - minY, usable);

		camera.zoom = Math.max(this.controls.minZoom, Math.min(this.controls.maxZoom, closer ? fitted : Math.min(camera.zoom, fitted)));

		const shift = (camera.top - camera.bottom) * (1 - usable) / 2 / camera.zoom;
		const up = new THREE.Vector3(0, 1, 0).applyQuaternion(camera.quaternion);
		this.controls.target.addScaledVector(up, -shift);
		camera.position.addScaledVector(up, -shift);

		camera.updateProjectionMatrix();
		this.controls.update();

		const extent = Math.min(400, Math.max(Math.max(...xs) - Math.min(...xs), Math.max(...ns) - Math.min(...ns)) * .75 + 30);
		Object.assign(this.sun.shadow.camera, { left: -extent, right: extent, top: extent, bottom: -extent, near: 1, far: 1400 });
		this.sun.shadow.camera.updateProjectionMatrix();

		// Le soleil garde sa hauteur de saison au-dessus de la nouvelle cible
		const sunOffset = this.sun.position.clone().sub(this.sun.target.position);
		this.sun.target.position.copy(this.controls.target);
		this.sun.position.copy(this.controls.target).add(sunOffset);

		this.renderer.shadowMap.needsUpdate = true;

	}

	/**
	 * Le lit de terre d'une planche, qui porte dans chaque sommet ses coordonnées dans le repère de la planche et sa graine : le bord
	 * grignoté et les aplats de la terre se calculent de là (`bedTexture()`). Les coordonnées se lisent dans le repère de la planche
	 * et non en projections sur ses axes : une planche tracée n'a pas toujours ses deux axes à angle droit, et les projections
	 * s'écarteraient alors du bord dessiné de plusieurs décimètres au bout d'une planche de 25 m.
	 *
	 * `outline` est le contour de la terre, les coins de la planche par défaut. La bande d'un jardin entier (`MapSceneCrops.bands()`)
	 * y passe son morceau de contour, avec le rectangle de la bande pour repère : son bord grignoté et son cadre suivent les bouts de
	 * la bande et les côtés du rectangle du jardin, pas les côtés obliques du contour.
	 *
	 * Sur le relief, la terre n'a que sa face du dessus, coupée pour suivre le sol (`MapSceneRelief.sheet()`) : le nuanceur écarte les
	 * autres faces.
	 *
	 * `soil` est le sol de la parcelle de la planche, null pour celui de la structure : il passe dans l'attribut `bedSoil`
	 * (`soilTone()`), que `bedTexture()` lit.
	 */
	static bed(THREE, geometry, bed, outline = geometry.corners(bed), soil = null) {

		const shape = new THREE.Shape(outline.map(p => new THREE.Vector2(p.x, p.n)));
		const slab = (geometry.relief === null) ?
			new THREE.ExtrudeGeometry(shape, { depth: MapScene.BED_HEIGHT, bevelEnabled: false }).rotateX(-Math.PI / 2) :
			geometry.relief.sheet(THREE, shape, MapScene.BED_HEIGHT);

		const position = slab.attributes.position;
		const det = bed.u.x * bed.w.n - bed.u.n * bed.w.x;
		// Deux planches voisines ne portent pas le même dessin : le repère de chacune part d'ailleurs le long de son axe
		const seed = bed.id * 61.7 % 997;

		const edge = new Float32Array(position.count * 3);
		const size = new Float32Array(position.count * 2);
		const tone = MapScene.soilTone(THREE, soil);

		for(let i = 0; i < position.count; i++) {

			const d = ScenePlanGeometry.sub({ x: position.getX(i), n: -position.getZ(i) }, bed.origin);

			edge.set([(d.x * bed.w.n - d.n * bed.w.x) / det, (bed.u.x * d.n - bed.u.n * d.x) / det, seed], i * 3);
			size.set([bed.length, bed.width], i * 2);

		}

		slab.setAttribute('bedEdge', new THREE.BufferAttribute(edge, 3));
		slab.setAttribute('bedSize', new THREE.BufferAttribute(size, 2));
		slab.setAttribute('bedSoil', new THREE.BufferAttribute(new Float32Array(position.count * 4).map((_, i) => tone[i % 4]), 4));

		return slab;

	}

	/**
	 * Le sol d'une parcelle tel que `bedTexture()` le lit dans `bedSoil` : sa couleur linéaire, et en quatrième valeur 0 pour suivre
	 * la terre de la structure (`soil` null), 1 pour une terre propre sans cadre, 2 pour une terre claire qui prend le cadre.
	 */
	static soilTone(THREE, soil) {

		if(soil === null) {
			return [0, 0, 0, 0];
		}

		const color = new THREE.Color(MapScene.SOILS[soil]);

		return [color.r, color.g, color.b, MapScene.framed(soil) ? 2 : 1];

	}

	// Le sol d'une parcelle, qui n'a pas de défaut à elle : une valeur que la scène ne connaît pas reprend, comme NULL, celui de la
	// structure
	static readSoil(soil) {
		return Object.hasOwn(MapScene.SOILS, soil) ? soil : null;
	}

	// L'herbe d'une parcelle, lue comme son sol
	static readGrass(grass) {
		return Object.hasOwn(MapScene.GRASSES, grass) ? grass : null;
	}

	/**
	 * Les herbes des parcelles, pour `grassTexture()` : le masque où chaque case porte le rang de l'herbe de sa parcelle dans
	 * GRASSES, compté depuis 1, que le pré peint (`MapSceneMeadow.paintGrass()`), sa boite, et pour chaque rang le rapport de sa
	 * couleur à celle de la structure (`light()`) et l'écart de ses aplats. Le rang 0 est la structure : rapport 1, son écart à elle.
	 */
	static grassZones(THREE) {

		const grasses = Object.values(MapScene.GRASSES);

		return {
			grassMask: { value: null },
			grassBox: { value: new THREE.Vector4() },
			grassRatio: { value: [null, ...grasses].map(() => new THREE.Vector3(1, 1, 1)) },
			grassSteps: { value: [0, ...grasses.map(({ step }) => step)] }
		};

	}

	/**
	 * Chaque herbe de parcelle en part de celle de la structure, que la matière porte : la glissade d'une semaine à l'autre, qui ne
	 * fond que la couleur de la matière, entraîne les parcelles avec elle.
	 */
	static grassRatios(zones, light) {

		Object.keys(MapScene.GRASSES).forEach((grass, k) => {
			const color = light['grass.'+ grass];
			zones.grassRatio.value[k + 1].set(color[0] / light.grass[0], color[1] / light.grass[1], color[2] / light.grass[2]);
		});

	}

	// Le sol de chaque parcelle du plan, par identifiant, quand la scène le lit (`zoneSoil`) : vide sinon, toute terre suit alors
	// celle de la scène
	static zoneSoils(plan, zoneSoil) {
		return new Map(zoneSoil ? plan.zones.map(zone => [zone.id, MapScene.readSoil(zone.decorSoil)]) : []);
	}

	// Le bruit de valeur des aplats de l'herbe et de la terre, et du bord grignoté des planches
	static NOISE = `
float mapNoiseHash(vec2 p) { return fract(sin(dot(p, vec2(127.1, 311.7))) * 43758.5453); }
float mapNoise(vec2 p) {
	vec2 i = floor(p), f = fract(p);
	f = f * f * (3.0 - 2.0 * f);
	return mix(mix(mapNoiseHash(i), mapNoiseHash(i + vec2(1.0, 0.0)), f.x), mix(mapNoiseHash(i + vec2(0.0, 1.0)), mapNoiseHash(i + vec2(1.0, 1.0)), f.x), f.y);
}
`;

	// Le tirage d'une case, un brin, une fleur ou une pierre. Le hachage du bruit passe par le sinus d'un grand nombre, dont la précision
	// se perd loin de l'origine en motifs réguliers : celui-ci s'en passe
	static HASH = `float meadowHash(vec2 p) {
	vec3 q = fract(vec3(p.xyx) * .1031);
	q += dot(q, q.yzx + 33.33);
	return fract((q.x + q.y) * q.z);
}
`;

	/**
	 * L'herbe en aplats tachetés, d'une valeur à l'autre de `step` en part de sa couleur, sur deux octaves de bruit qui ne
	 * laissent voir aucune répétition. Le décalage de 2,089 est la moyenne mesurée des aplats : la teinte moyenne de l'herbe
	 * reste celle de la couleur unie, que la saison règle.
	 *
	 * Avec `zones` (`grassZones()`), chaque parcelle qui a son herbe la prend, bornée par sa limite. Le plan le passe toujours, même
	 * sans parcelle en herbe, pour que le premier choix d'une herbe ne recompile pas le programme ; le bourg ne le passe pas.
	 */
	static grassTexture(material, step, zones = null) {

		const own = (zones === null) ? '' : MapScene.grassRank() + `
	diffuseColor.rgb *= grassRatio[gRank];
	gStep = (gRank == 0) ? grassStep : grassSteps[gRank];`;

		material.onBeforeCompile = shader => {

			shader.uniforms.grassStep = step;

			if(zones !== null) {
				Object.assign(shader.uniforms, zones);
			}

			shader.vertexShader = 'varying vec2 vGround;\n' + shader.vertexShader.replace('#include <project_vertex>', '#include <project_vertex>\nvGround = (modelMatrix * vec4(transformed, 1.0)).xz;');

			const uniforms = (zones === null) ? '' : MapScene.grassUniforms(zones);

			shader.fragmentShader = uniforms + 'uniform float grassStep;\nvarying vec2 vGround;\n' + MapScene.NOISE + shader.fragmentShader.replace('#include <color_fragment>', `#include <color_fragment>
	float gStep = grassStep;${own}
	float tone = (mapNoise(vGround * .07) + .35 * mapNoise(vGround * .31 + 5.)) * 3.;
	diffuseColor.rgb *= 1. + gStep * (floor(tone) + smoothstep(.45, .55, fract(tone)) - 2.089);`);

		};

		material.customProgramCacheKey = () => (zones === null) ? 'map-scene-grass' : 'map-scene-grass-zones';

	}

	// Les uniforms des herbes des parcelles (`grassZones()`), dans un nuanceur qui lit leur masque
	static grassUniforms(zones) {

		return `uniform sampler2D grassMask;
uniform vec4 grassBox;
uniform vec3 grassRatio[${zones.grassRatio.value.length}];
uniform float grassSteps[${zones.grassSteps.value.length}];
`;

	}

	/**
	 * Le rang de l'herbe sous le fragment, `gRank`, lu du masque sur `vGround`. Hors de la boite du masque, et sans masque quand le
	 * plan n'a aucun tracé, la case est celle de la structure. Le rang indexe des tableaux d'uniforms, ce que GLSL ES 3.0 admet d'un
	 * entier calculé.
	 */
	static grassRank() {

		return `
	int gRank = 0;
	if(grassBox.z > 0.) {
		vec2 gUv = (vec2(vGround.x, -vGround.y) - grassBox.xy) / grassBox.zw;
		if(gUv.x >= 0. && gUv.y >= 0. && gUv.x < 1. && gUv.y < 1.) {
			gRank = int(texture2D(grassMask, gUv).r * 255. + .5);
		}
	}`;

	}

	/**
	 * La terre d'une planche, en trois valeurs d'aplat plus longues que larges, écartées de BED_STEP autour de sa couleur, dont la
	 * moyenne ne bouge donc pas. Les aplats se fondent dans leur moyenne avant que leur dessin ne passe sous le pixel : la clarté
	 * de la terre ne saute pas au zoom arrière.
	 *
	 * Le bord n'est pas une règle : il se creuse vers l'intérieur, sans géométrie, et la terre ne sort jamais du rectangle. Il
	 * recule de six centimètres sur la moitié de sa longueur environ, par plages de l'ordre du mètre, et un grain plus serré de
	 * trois centimètres court tout du long : la terre perd neuf centimètres au plus. Le bruit ne dépend que de la planche, sa
	 * graine et ses mètres, donc la forme est la même à chaque chargement.
	 *
	 * Le chant de deux millimètres de la planche court tout droit sur le rectangle : il se retire, sans quoi il redessinerait la
	 * règle au fond des encoches.
	 *
	 * Le cadre (BED_FRAME) longe le bord grignoté quand `frame.value` vaut 1, que `setTerrain()` pose d'après le sol : un uniform,
	 * pour que changer de sol ne recompile pas le nuanceur.
	 *
	 * Une encoche retire des pixels entiers, que l'anticrénelage ne lisse pas : sur une planche de deux ou trois pixels de large, elle
	 * hacherait la terre d'herbe. Entre les deux largeurs de BED_EDGE_PIXELS, les encoches perdent donc leur profondeur jusqu'à laisser
	 * le bord droit de la géométrie. Le cadre, qui tient un pixel de chaque côté et recouvrirait une planche étroite, pâlit aussi, mais à
	 * l'échelle de la vue (BED_FRAME_GROUND) et non à la largeur de la planche : entre deux voisines de largeurs différentes, un cadre plus
	 * fort se lirait comme un choix.
	 *
	 * Une planche d'une parcelle qui a son sol le porte dans `bedSoil` (`soilTone()`) : sa couleur remplace celle de la matière, que
	 * la structure tient, à l'ombre `shade` près, celle de l'abri pour la terre sous abri, et son cadre suit ce sol.
	 */
	static bedTexture(THREE, material, frame, shade = 1) {

		// La teinte du cadre, dans l'espace de couleur linéaire où le nuanceur calcule, comme celle que prend la matière
		const edge = new THREE.Color(MapScene.BED_FRAME).toArray().map(x => x.toFixed(4));

		material.onBeforeCompile = shader => {

			shader.uniforms.bedFrame = frame;
			shader.uniforms.bedShade = { value: shade };

			shader.vertexShader = 'attribute vec3 bedEdge;\nattribute vec2 bedSize;\nattribute vec4 bedSoil;\nvarying vec3 vBedEdge;\nvarying vec2 vBedSize;\nvarying vec4 vBedSoil;\nvarying float vBedUp;\n' + shader.vertexShader.replace('#include <begin_vertex>', '#include <begin_vertex>\nvBedEdge = bedEdge;\nvBedSize = bedSize;\nvBedSoil = bedSoil;\nvBedUp = normal.y;');

			shader.fragmentShader = `uniform float bedFrame;
uniform float bedShade;
varying vec4 vBedSoil;
varying vec3 vBedEdge;
varying vec2 vBedSize;
varying float vBedUp;
` + MapScene.NOISE + shader.fragmentShader.replace('#include <clipping_planes_fragment>', `#include <clipping_planes_fragment>
	// Une planche en ruines (MapSceneRuins) porte ses plants dans le maillage de sa terre, sans repère de planche : leur taille nulle
	// les tient hors du lit
	bool bBed = vBedSize.x > 0.;
	float bSigned = 0., bDepth = 0., bNear = 1.;
	// Ce qu'un pixel couvre de la planche, en long et en travers, en mètres
	vec2 bRight = dFdx(vBedEdge.xy), bUp = dFdy(vBedEdge.xy), bStep = sqrt(bRight * bRight + bUp * bUp);
	if(bBed) {
		if(vBedUp < .5) discard;
		float bu = vBedEdge.x, bv = vBedEdge.y, bShift = vBedEdge.z, bl = vBedSize.x, bw = vBedSize.y;
		bSigned = min(min(bu, bl - bu), min(bv, bw - bv));
		bool bLong = min(bv, bw - bv) < min(bu, bl - bu);
		float bAlong = bLong ? bu + bShift + (bv * 2. > bw ? 31.7 : 0.) : bv + bShift * 1.37 + (bu * 2. > bl ? 53.1 : 17.3);
		bNear = smoothstep(${MapScene.BED_EDGE_PIXELS.map(x => x.toFixed(1)).join(', ')}, min(bl / bStep.x, bw / bStep.y));
		bDepth = bNear * (.06 * smoothstep(.3, .7, mapNoise(vec2(bAlong * .9, 3.1))) + .03 * mapNoise(vec2(bAlong * 4.3, 8.7)));
		// Un pixel que la planche couvre en partie peut avoir son centre dehors : le bord droit le garde, pour que l'anticrénelage le lisse
		if(bSigned < bDepth - (1. - bNear) * max(bStep.x, bStep.y)) discard;
	}`).replace('#include <color_fragment>', `#include <color_fragment>
	// Deux mesures du pixel, calculées hors du branchement où les dérivées ne sont garanties qu'en flot uniforme. bPixel, le plus grand
	// pas des deux coordonnées de la planche, vaut jusqu'au double en vue de biais : bShade le garde, son seuil a été réglé sur cette
	// échelle. Le cadre, qui doit tenir un pixel, se mesure en travers du bord, par la pente de la distance à celui-ci.
	float bPixel = max(fwidth(vBedEdge.x), fwidth(vBedEdge.y));
	float bInside = bSigned - bDepth;
	float bEdgePixel = length(vec2(dFdx(bInside), dFdy(bInside)));
	if(bBed) {
		// La matière porte la terre de la structure : celle de la parcelle s'y substitue. Une copie de ruine, de matière blanche, ne
		// porte alors en couleur de sommet que l'ombre de l'abri (ruinSoil())
		if(vBedSoil.a > .5) diffuseColor.rgb *= vBedSoil.rgb * bedShade / max(diffuse, vec3(.001));
		float bFramed = (vBedSoil.a > .5) ? step(1.5, vBedSoil.a) : bedFrame;
		vec2 bSpot = vec2(vBedEdge.x + vBedEdge.z, vBedEdge.y) * vec2(.4, .8);
		float bTone = clamp(((mapNoise(bSpot) + .35 * mapNoise(bSpot * 2.2 + 5.)) / 1.35 - .3) / .4, 0., .999) * 2.;
		float bShade = mix(.5, (floor(bTone) + smoothstep(.45, .55, fract(bTone))) / 2., 1. - smoothstep(.5, 1.2, bPixel));
		diffuseColor.rgb *= 1. + ${MapScene.BED_STEP} * (bShade - .5);
		float bEdge = max(${MapScene.BED_FRAME_WIDTH.toFixed(3)}, bEdgePixel);
		// La surface de sol qu'un pixel couvre ne dépend ni de la largeur de la planche ni de son orientation à l'écran. Le repère
		// d'une planche peut être inversé, d'où la valeur absolue
		float bGround = sqrt(abs(bRight.x * bUp.y - bRight.y * bUp.x));
		float bForce = mix(1., ${MapScene.BED_FRAME_WIDTH.toFixed(3)} / max(${MapScene.BED_FRAME_WIDTH.toFixed(3)}, bGround), smoothstep(${MapScene.BED_FRAME_GROUND.map(x => x.toFixed(2)).join(', ')}, bGround));
		diffuseColor.rgb = mix(diffuseColor.rgb, vec3(${edge.join(', ')}), bFramed * bForce * (1. - smoothstep(bEdge - .5 * bEdgePixel, bEdge + .5 * bEdgePixel, bInside)));
	}`);

		};

		material.customProgramCacheKey = () => 'map-scene-bed';

	}

	/**
	 * Le fond du pré (`MapSceneMeadow`) peint sur l'herbe, après ses aplats : des brins sombres ou clairs et des fleurs, hors de la
	 * bande unie que le masque porte en rouge, à la force que ses canaux vert et bleu donnent à chaque case. Hors de la boite du
	 * masque, le fond de la structure. Il s'enchaîne sur `grassTexture()`, dont il lit `vGround` et le bruit.
	 *
	 * Un pré n'a ni lignes ni tuile : chaque brin se tire dans une case de l'une de deux grilles de pas et d'angle différents, et prend
	 * de sa case son orientation, sa longueur, son épaisseur et sa teinte. Une grille droite rangerait les brins en rangs que l'œil
	 * suit. Leur densité varie par plaques. Ce qui passerait sous le pixel s'efface au lieu de grésiller : un brin s'élargit au pixel
	 * en s'éclaircissant d'autant, et une fleur s'efface en fondu selon les pixels CSS que sa corolle prend dans la profondeur de
	 * l'écran (`MapSceneMeadow.FLOWER_PIXELS`), sans rien laisser : au loin, le pré redevient une herbe unie, que les plaques
	 * sombres des touffes suffisent à distinguer d'un aplat.
	 */
	static meadowTexture(material, uniforms) {

		const compile = material.onBeforeCompile;
		const key = material.customProgramCacheKey();

		material.onBeforeCompile = (shader, renderer) => {

			compile.call(material, shader, renderer);

			Object.assign(shader.uniforms, uniforms);

			shader.fragmentShader = `uniform sampler2D meadowMask;
uniform vec4 meadowBox;
uniform vec2 meadowDefault;
uniform float meadowBloom;
uniform float meadowRatio;
// Le pré sans ses fleurs, que le paysage lit sous un champ cultivé
vec3 meadowBare;
` + MapScene.HASH + shader.fragmentShader.replace('#include <emissivemap_fragment>', `
	{
		vec2 mUv = (vec2(vGround.x, -vGround.y) - meadowBox.xy) / meadowBox.zw;
		bool mIn = (mUv.x >= 0. && mUv.y >= 0. && mUv.x <= 1. && mUv.y <= 1.);
		vec4 mCell = texture2D(meadowMask, clamp(mUv, 0., 1.));
		float mWild = mIn ? 1. - mCell.r : 1.;
		vec2 mForce = mIn ? mCell.gb : meadowDefault;
		float mTufts = mForce.x * ${MapSceneMeadow.TUFTS_MAX.toFixed(3)};
		float mFlowers = mForce.y * meadowBloom;
		float mPixel = max(fwidth(vGround.x), fwidth(vGround.y));

		// Les plaques de brins, sur un bruit au domaine tourné pour qu'aucune ne s'allonge le long d'un axe
		float mPatch = smoothstep(.3, .8, mapNoise(mat2(.8, -.6, .6, .8) * vGround * .12 + 17.));
		float mFade = 1. - smoothstep(.12, .3, mPixel);
		float mShade = 0.;
		for(int mLayer = 0; mLayer < 2; mLayer++) {
			float mStep = mLayer == 0 ? .5 : .37;
			float mAngle = mLayer == 0 ? .5 : 2.1;
			vec2 mP = mat2(cos(mAngle), sin(mAngle), -sin(mAngle), cos(mAngle)) * vGround / mStep + float(mLayer) * 31.7;
			vec2 mCase = floor(mP);
			// Le brin reste dans sa case : centre tiré entre 0,2 et 0,8, demi-longueur de 0,18 au plus
			vec2 mCentre = mCase + .2 + .6 * vec2(meadowHash(mCase + 3.), meadowHash(mCase + 7.));
			float mTurn = meadowHash(mCase + 11.) * 3.1416;
			vec2 mDirection = vec2(cos(mTurn), sin(mTurn));
			float mHalf = mix(.08, .18, meadowHash(mCase + 17.));
			vec2 mQ = mP - mCentre;
			float mAlong = clamp(dot(mQ, mDirection), -mHalf, mHalf);
			float mDistance = length(mQ - mDirection * mAlong) * mStep;
			float mWidth = mix(.012, .028, meadowHash(mCase + 19.));
			float mDrawn = max(mWidth, mPixel);
			float mCover = (1. - smoothstep(mDrawn - .5 * mPixel, mDrawn + .5 * mPixel, mDistance)) * mWidth / mDrawn;
			float mOn = step(meadowHash(mCase + 23.), mTufts / ${MapSceneMeadow.TUFTS_MAX.toFixed(3)} * (.15 + .6 * mPatch));
			// Un brin sur quatre accroche la lumière, les autres sont dans l'ombre de la touffe
			float mTone = meadowHash(mCase + 29.) < .25 ? -.6 : mix(.6, 1., meadowHash(mCase + 31.));
			mShade += mOn * mCover * mTone;
		}
		diffuseColor.rgb *= 1. - mWild * mFade * clamp(mShade, -.6, 1.) * .5 - mTufts * mWild * .35 * smoothstep(.55, .8, mapNoise(mat2(.6, .8, -.8, .6) * vGround * .45 + 7.));

		meadowBare = diffuseColor.rgb;

		// Au plus une fleur par case de 0,6 m, posée au hasard dans la case, plus dense dans les taches de prairie
		float mMeadow = smoothstep(.35, .75, mapNoise(vGround * .06 + 11.));
		vec2 mSquare = floor(mat2(.92, .39, -.39, .92) * vGround / .6);
		if(mFlowers > 0. && meadowHash(mSquare) < mFlowers * (${MapSceneMeadow.FLOWER_SHARE[0].toFixed(3)} + ${(MapSceneMeadow.FLOWER_SHARE[1] - MapSceneMeadow.FLOWER_SHARE[0]).toFixed(3)} * mMeadow) * mWild) {
			float mRadius = .1 + .06 * meadowHash(mSquare + 21.);
			float mSharp = smoothstep(${MapSceneMeadow.FLOWER_PIXELS[0].toFixed(3)}, ${MapSceneMeadow.FLOWER_PIXELS[1].toFixed(3)}, 2. * mRadius / (mPixel * meadowRatio));
			if(mSharp > 0.) {
				vec2 mFlower = (mSquare + .15 + .7 * vec2(meadowHash(mSquare + 3.), meadowHash(mSquare + 7.))) * .6;
				float mKind = meadowHash(mSquare + 13.);
				vec3 mColor = mKind < .4 ? vec3(.98, .98, .95) : mKind < .65 ? vec3(.95, .82, .23) : mKind < .82 ? vec3(.91, .65, .78) : mKind < .93 ? vec3(.5, .56, .88) : vec3(.9, .33, .25);
				diffuseColor.rgb = mix(diffuseColor.rgb, mColor, (1. - smoothstep(mRadius - mPixel, mRadius + mPixel, length(mat2(.92, .39, -.39, .92) * vGround - mFlower))) * mSharp);
			}
		}
	}
	#include <emissivemap_fragment>`);

		};

		material.customProgramCacheKey = () => key + '-meadow';
		material.needsUpdate = true;

	}

	/**
	 * Avive les couleurs d'une matière des cultures du socle de CROP_SATURATION, après sa teinte d'instance. La matière est celle
	 * que le bourg prend aussi : l'avivage se pose ici, sur les matières que la scène du plan a montées, et la clé du programme
	 * change pour que three ne le partage pas avec une matière restée sans.
	 */
	static saturate(material) {

		const compile = material.onBeforeCompile;
		const key = material.customProgramCacheKey();

		material.onBeforeCompile = (shader, renderer) => {

			compile(shader, renderer);

			shader.fragmentShader = shader.fragmentShader.replace('#include <color_fragment>', `#include <color_fragment>
	diffuseColor.rgb = max(vec3(0.), mix(vec3(dot(diffuseColor.rgb, vec3(.2126, .7152, .0722))), diffuseColor.rgb, ${MapScene.CROP_SATURATION.toFixed(3)}));`);

		};

		material.customProgramCacheKey = () => key + '-saturate';
		material.needsUpdate = true;

	}

	/**
	 * La bâche d'un abri sur le rectangle de son jardin : sa couverture tirée sur toute la longueur, ses
	 * pieds droits, et ses deux pignons, ouverts sur une porte par nef quand le modèle en a.
	 */
	static tunnel(THREE, rectangle, greenhouse) {

		const { cover, doors } = greenhouse;
		const at = (across, along, y) => MapScene.onRectangle(rectangle, across, along, y);

		const positions = [];

		// La couverture fermée jusqu'au sol par les pieds droits, quand le modèle en a
		const profile = (cover[0][1] > 0) ? [[0, 0], ...cover, [rectangle.width, 0]] : cover;

		for(let i = 0; i < profile.length - 1; i++) {

			const [a, ya] = profile[i];
			const [b, yb] = profile[i + 1];

			positions.push(...at(a, 0, ya), ...at(b, 0, yb), ...at(b, rectangle.length, yb));
			positions.push(...at(a, 0, ya), ...at(b, rectangle.length, yb), ...at(a, rectangle.length, ya));

		}

		if(doors.length === 0) {

			// Un pignon en éventail depuis le milieu de sa base : le profil est convexe, aucun triangle n'en sort
			for(const along of [0, rectangle.length]) {
				for(let i = 0; i < profile.length - 1; i++) {
					positions.push(...at(rectangle.width / 2, along, 0), ...at(profile[i][0], along, profile[i][1]), ...at(profile[i + 1][0], along, profile[i + 1][1]));
				}
			}

		} else {

			// Le pignon se ferme par bandes verticales, de la couverture au sol, ou au linteau au droit d'une porte, qui reste ouverte
			const roofAt = across => ScenePlanGeometry.roofAt(cover, across);

			const edges = [...new Set([...cover.map(([across]) => across), ...doors.flatMap(door => [door.from, door.from + door.width])])].sort((a, b) => a - b);

			for(const along of [0, rectangle.length]) {
				for(let i = 0; i < edges.length - 1; i++) {

					const a0 = edges[i];
					const a1 = edges[i + 1];
					const bottom = doors.find(door => a0 >= door.from && a1 <= door.from + door.width)?.height ?? 0;

					positions.push(...at(a0, along, bottom), ...at(a1, along, bottom), ...at(a1, along, roofAt(a1)));
					positions.push(...at(a0, along, bottom), ...at(a1, along, roofAt(a1)), ...at(a0, along, roofAt(a0)));

				}
			}

		}

		const tunnel = new THREE.BufferGeometry();
		tunnel.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
		tunnel.computeVertexNormals();

		return tunnel;

	}

	/**
	 * Un point d'un rectangle du plan dans le repère de la scène, par sa distance aux deux bords qui partent
	 * de son origine et sa hauteur.
	 */
	static onRectangle(rectangle, across, along, y) {

		const point = ScenePlanGeometry.add(rectangle.origin, ScenePlanGeometry.add(ScenePlanGeometry.mul(rectangle.w, across), ScenePlanGeometry.mul(rectangle.u, along)));

		return [point.x, y, -point.n];

	}

	/**
	 * L'ossature d'un abri en segments : un arceau à chaque pignon et tous les ARCH_STEP mètres, les lisses au sol, en haut des pieds
	 * droits, au faîtage et au chéneau de chaque nef, les poteaux sous les chéneaux, et le cadre des portes quand le modèle en a.
	 */
	static arches(THREE, rectangle, greenhouse) {

		const { cover, doors } = greenhouse;
		const at = (across, along, y) => MapScene.onRectangle(rectangle, across, along, y);

		const walled = (cover[0][1] > 0);
		const outline = walled ? [[0, 0], ...cover, [rectangle.width, 0]] : cover;
		// Le faîtage de chaque nef, et entre deux nefs le chéneau, porté par un poteau à chaque arceau. Un faîtage en palier ne
		// compte qu'une fois : son dernier sommet, le seul plus haut que son voisin de droite
		const ridges = cover.filter((point, i) => i > 0 && i < cover.length - 1 && point[1] >= cover[i - 1][1] && point[1] > cover[i + 1][1]);
		const gutters = cover.filter((point, i) => i > 0 && i < cover.length - 1 && point[1] < cover[i - 1][1] && point[1] < cover[i + 1][1]);
		const count = Math.max(1, Math.round(rectangle.length / MapScene.ARCH_STEP));

		const positions = [];

		for(let j = 0; j <= count; j++) {

			const along = rectangle.length * j / count;

			for(let i = 0; i < outline.length - 1; i++) {
				positions.push(...at(outline[i][0], along, outline[i][1]), ...at(outline[i + 1][0], along, outline[i + 1][1]));
			}

			for(const [across, y] of gutters) {
				positions.push(...at(across, along, 0), ...at(across, along, y));
			}

		}

		const rails = [[0, 0], [rectangle.width, 0], ...ridges, ...gutters, ...(walled ? [cover[0], cover.at(-1)] : [])];

		for(const [across, y] of rails) {
			positions.push(...at(across, 0, y), ...at(across, rectangle.length, y));
		}

		for(const door of doors) {

			const from = door.from;
			const to = from + door.width;
			const middle = from + door.width / 2;

			for(const along of [0, rectangle.length]) {
				for(const [a, b] of [[[from, 0], [from, door.height]], [[to, 0], [to, door.height]], [[from, door.height], [to, door.height]], [[middle, 0], [middle, door.height]]]) {
					positions.push(...at(a[0], along, a[1]), ...at(b[0], along, b[1]));
				}
			}

		}

		const lines = new THREE.BufferGeometry();
		lines.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));

		return lines;

	}

	close() {

		this.closed = true;

		this.keepSeason();
		clearInterval(this.player);

		if(this.onKey !== null) {
			window.removeEventListener('keydown', this.onKey);
		}

		if(this.onFullscreen !== null) {
			this.container.removeEventListener('fullscreenchange', this.onFullscreen);
		}

		// draw() a pu s'interrompre à tout moment : seul ce qui a été créé se libère
		this.renderer?.setAnimationLoop(null);
		this.observer?.disconnect();
		this.controls?.dispose();

		this.scene?.traverse(object => {
			if(object.isMesh || object.isLineSegments) {
				object.geometry.dispose();
			}
		});

		this.outline.mesh?.dispose();

		this.landscape?.dispose();
		this.landscape = null;
		this.break?.dispose();
		this.break = null;

		this.disposables.forEach(disposable => disposable.dispose());
		this.disposables = [];

		// Une scène fermée avant d'avoir repris la pose de celle d'avant (`resume()`) envoie les retraits que `suspend()` lui a confiés :
		// quitter la page en pose vaut « Terminer » pour eux, et aucune autre scène ne les porte plus. Ils partent l'un derrière l'autre,
		// comme dans la file du décor, parce qu'une requête en cours verrouille le conteneur et qu'une seconde y lèverait. Un élément
		// du décor par défaut que la séance n'a pas adopté n'a pas d'id : il n'y a rien à effacer en base
		if(this.resumed !== null) {

			const structure = this.resumed.structure;
			const session = this.resumed.decor.session;

			this.resumed = null;

			if(session !== null) {

				let queue = Promise.resolve();

				for(const id of session.removals.filter(id => id !== null)) {
					queue = queue
						.then(() => new Ajax.Query(this.container).url('/map/decor:doDelete').body({ structure, id }).fetch())
						.catch(() => null);
				}

			}

		}

		this.labels?.domElement.remove();

		if(this.renderer !== null) {
			this.renderer.dispose();
			this.renderer.forceContextLoss();
			this.renderer.domElement.remove();
		}

		this.renderer = null;
		this.labels = null;
		this.observer = null;
		this.controls = null;
		this.scene = null;
		this.camera = null;
		this.field = null;
		this.crops = null;
		this.detail = null;
		this.crew = null;
		this.decor = null;
		this.limits = null;
		this.season = null;
		this.sun = null;
		this.hemisphere = null;
		this.materials = null;
		this.player = null;
		this.ambience = null;
		this.boards = null;
		this.sign = null;
		this.meadow = null;
		this.insects = null;
		this.antics = null;
		this.fauna = null;
		this.swallows = null;
		this.hens = null;
		this.ruins = null;
		this.hold = null;
		this.films = null;
		this.sheet = null;
		this.marker = null;
		this.sparks = null;
		this.bubbles = null;
		this.record = null;
		this.months = null;
		this.onKey = null;

	}

}

/**
 * Le relief sous le plan, tel que l'IGN le donne en tuiles d'altitudes (`ReliefLib::getForScene()`). Il se pose une fois, au
 * montage de la scène : une grille au pas de STEP mètres sur toute la portée des îlots, à la place où chaque îlot s'affiche.
 *
 * Deux îlots rapprochés à l'affichage n'ont pas la même altitude réelle : entre eux, la hauteur passe de l'un à l'autre sur
 * l'écart qui les sépare, chaque point lisant les deux îlots les plus proches.
 */
class MapSceneRelief {

	// Le pas de la grille, en mètres : celui des points de l'IGN (MapSetting::RELIEF_DIVISIONS_LAT et RELIEF_DIVISIONS_LNG)
	static STEP = 4;

	// Un rayon vers le sol (onRelief()) s'avance par pas de RAY_STEP mètres au sol, puis se resserre de moitié jusqu'à RAY_PRECISION
	// mètres le long du rayon. Le pas est la moitié de la case la plus fine que lattice() puisse poser : une bosse du sol, large
	// d'une case au moins, ne passe pas entre deux pas
	static RAY_STEP = MapSceneRelief.STEP / 2;
	static RAY_PRECISION = .0001;

	// Le sol s'étend jusque-là autour de la portée des îlots, en mètres, par pas de plus en plus longs : au-delà du plus grand recul, paysage
	// allumé compris
	static OUTER = 6500;

	// Au-delà de la grille, le sol quitte l'altitude de son bord et rejoint le plat sur FLAT mètres : prolongé tel quel, chaque
	// point du bord tirerait une arête droite jusqu'à l'horizon
	static FLAT = 400;

	// Les pas du sol, en mètres : celui de la grille sous les îlots, plus longs jusqu'à la portée du décor, puis grandissant de
	// GROWTH en GROWTH
	static COARSE = 16;
	static GROWTH = 1.25;

	// Le plus de triangles que porte le sol. La cible de 1,21 M triangles de la scène laisse 60 000 au relief, une fois ôtés la
	// pire journée, les tracés, la haie et DECOR_TRIANGLES (`MapSetting`, production/map/Map.s.php) ; le sol en garde ce que les
	// soubassements, les tuyaux et les tracés drapés n'y prennent pas. L'emprise des îlots n'a pas de borne : au-delà, les pas
	// grandissent (`lattice()`)
	static GROUND_TRIANGLES = 50000;

	// De combien la terre d'une planche peut s'écarter du sol rendu, en mètres (`sheet()`), et la distance sous laquelle un sommet de
	// cette terre compte pour posé sur un pli : le sol n'y change pas d'un millimètre, et une coupe n'y laisse pas d'éclat
	static SHEET_GAP = .01;
	static SHEET_MERGE = .001;

	// De combien le pied d'un soubassement passe sous le sol, en mètres : entre deux points de son tour, le sol rendu peut descendre
	// sous la droite qui les joint, et un pied posé sur elle laisserait voir le jour
	static PLINTH_SINK = .3;

	// L'estompage, éclairé du nord-ouest comme une carte : une pente tournée vers la lumière s'éclaire, l'autre s'assombrit, de
	// SHADE fois l'écart de son éclairage à la moyenne de la structure, entre SHADE_MIN et SHADE_MAX. Le nuanceur en aplats du pré
	// rendrait une pente douce de la même teinte qu'un plat
	static SHADE = 1.5;
	static SHADE_MIN = .85;
	static SHADE_MAX = 1.1;
	static SHADE_SUN = [-.5, .7071, -.5];

	// Une courbe de niveau tous les cinq mètres et une maîtresse sur cinq, comme sur une carte de l'IGN, fines et sombres
	static CONTOUR_STEP = 5;
	static CONTOUR_MAJOR = 5;

	// Les courbes s'effacent sur CONTOUR_FADE mètres avant la limite des altitudes mesurées par l'IGN : au-delà, l'altitude est
	// prolongée et non mesurée, et une courbe qui s'arrêterait net dessinerait le bord
	static CONTOUR_FADE = 40;

	// Le masque des courbes autour des parcelles : sa marge en mètres, plus large autour d'une serre dont la bâche déborde, et sa
	// maille la plus fine
	static MASK_MARGIN = .5;
	static MASK_MARGIN_SHELTER = 1.5;
	static MASK_RESOLUTION = .5;
	static MASK_SIZE = 4096;

	static STORAGE = 'map-scene-relief-hidden-';

	/**
	 * Le relief est allumé sauf si l'utilisateur l'a éteint sur cette structure. Une navigation privée ou des données de site
	 * bloquées font lever l'accès au stockage : le relief reste alors allumé, ce qui est l'état par défaut.
	 */
	static shown(container) {

		try {
			return (localStorage.getItem(MapSceneRelief.key(container)) !== '1');
		} catch(e) {
			return true;
		}

	}

	static remember(container, shown) {

		try {
			if(shown) {
				localStorage.removeItem(MapSceneRelief.key(container));
			} else {
				localStorage.setItem(MapSceneRelief.key(container), '1');
			}
		} catch(e) {
		}

	}

	// Par structure et par utilisateur, comme les calques du décor (`MapSceneLayer`)
	static key(container) {
		const card = container.qs('[data-scene-layers-card]');
		return MapSceneRelief.STORAGE + card.dataset.structure +'-'+ card.dataset.user;
	}

	/**
	 * Le relief de la scène, ou null quand aucune de ses tuiles ne tombe sous les îlots.
	 */
	static build(relief, geometry) {

		const built = new MapSceneRelief(relief, geometry);
		return built.empty ? null : built;

	}

	constructor(relief, geometry) {

		this.disposables = [];

		const land = geometry.land;
		const read = MapSceneRelief.reader(relief);
		const step = MapSceneRelief.STEP;

		const reach = land.islands.flatMap(island => island.reach);
		this.x0 = Math.min(...reach.map(p => p.x));
		this.n0 = Math.min(...reach.map(p => p.n));
		this.nx = Math.ceil((Math.max(...reach.map(p => p.x)) - this.x0) / step) + 1;
		this.nn = Math.ceil((Math.max(...reach.map(p => p.n)) - this.n0) / step) + 1;
		this.x1 = this.x0 + (this.nx - 1) * step;
		this.n1 = this.n0 + (this.nn - 1) * step;

		// L'altitude sous un point affiché : il redevient réel par le décalage de son îlot
		const outlines = land.islands.map(island => land.moved(island));
		const real = (p, island) => read(...geometry.unproject(ScenePlanGeometry.sub(p, island.offset)));
		const blend = land.apart / 2;

		const away = (p, outline) => {

			if(ScenePlanGeometry.inside(p, outline)) {
				return 0;
			}

			let distance = Infinity;

			for(let i = 0; i < outline.length; i++) {
				distance = Math.min(distance, ScenePlanGeometry.distanceToSegment(p, outline[i], outline[(i + 1) % outline.length]));
			}

			return distance;

		};

		const altitudes = new Float64Array(this.nx * this.nn);

		for(let j = 0; j < this.nn; j++) {
			for(let i = 0; i < this.nx; i++) {

				const p = { x: this.x0 + i * step, n: this.n0 + j * step };
				let altitude;

				if(land.islands.length === 1) {
					altitude = real(p, land.islands[0]);
				} else {

					let first = { island: null, distance: Infinity };
					let second = { island: null, distance: Infinity };

					land.islands.forEach((island, k) => {

						const distance = away(p, outlines[k]);

						if(distance < first.distance) {
							second = first;
							first = { island, distance };
						} else if(distance < second.distance) {
							second = { island, distance };
						}

					});

					const mix = .5 * (1 - MapScene.smooth(0, blend, second.distance - first.distance));
					altitude = (mix > 0) ? real(p, first.island) * (1 - mix) + real(p, second.island) * mix : real(p, first.island);

				}

				altitudes[j * this.nx + i] = altitude;

			}
		}

		// Ce que l'IGN a mesuré, avant que fill() ne prolonge les mesures sur les points hors des tuiles reçues
		const measured = Uint8Array.from(altitudes, altitude => Number.isNaN(altitude) ? 0 : 1);

		this.empty = (MapSceneRelief.fill(altitudes, this.nx, this.nn) === false);

		if(this.empty) {
			return;
		}

		this.altitudes = MapSceneRelief.smoothen(altitudes, this.nx, this.nn);
		this.weights = MapSceneRelief.weigh(measured, this.nx, this.nn);

		// Le plat que le sol rejoint au-delà de la grille (altitude()) : l'altitude moyenne de son bord, d'où le sol monte et
		// descend le moins
		const border = [];

		for(let i = 0; i < this.nx; i++) {
			border.push(this.altitudes[i], this.altitudes[(this.nn - 1) * this.nx + i]);
		}

		for(let j = 1; j < this.nn - 1; j++) {
			border.push(this.altitudes[j * this.nx], this.altitudes[j * this.nx + this.nx - 1]);
		}

		this.plain = border.reduce((sum, altitude) => sum + altitude, 0) / border.length;

		// La hauteur se compte depuis l'altitude moyenne des sommets des zones : la structure reste autour du plan où se pose la caméra
		const corners = [...geometry.zones.values()].flat();
		this.base = corners.reduce((sum, p) => sum + this.altitude(p.x, p.n), 0) / corners.length;

		this.lattice(geometry);

	}

	/**
	 * Les sommets du sol rendu (ground()) : au pas de la grille sous les plateaux, plus longs ailleurs. height() lit ces mêmes
	 * triangles, pour que ce qui se pose sur le sol ne flotte ni ne s'enfonce entre deux sommets éloignés. Les pas grandissent
	 * d'un mètre à la fois, sous les plateaux comme ailleurs, jusqu'à ce que le sol tienne sous GROUND_TRIANGLES : le plus fin qui
	 * tient.
	 */
	lattice(geometry) {

		const plateaus = geometry.land.islands.map(island => island.plateau);
		const spans = axis => plateaus.map(points => [Math.min(...points.map(p => p[axis])), Math.max(...points.map(p => p[axis]))]);
		const lay = pitch => {
			this.pitch = pitch;
			this.xs = MapSceneRelief.axis(this.x0, this.x1, spans('x'), pitch);
			this.ns = MapSceneRelief.axis(this.n0, this.n1, spans('n'), pitch);
		};

		lay(MapSceneRelief.STEP);

		while(2 * (this.xs.length - 1) * (this.ns.length - 1) > MapSceneRelief.GROUND_TRIANGLES) {
			lay(this.pitch + 1);
		}

		this.heights = new Float32Array(this.xs.length * this.ns.length);

		this.ns.forEach((n, j) => this.xs.forEach((x, i) => {
			this.heights[j * this.xs.length + i] = this.altitude(x, n) - this.base;
		}));

		// Les hauteurs que le terrain porte, sous les creux que les étendues d'eau y font (`carve()`)
		this.raw = this.heights.slice();
		this.carves = new Map();
		this.surface = null;

	}

	/**
	 * L'altitude en mètres d'une longitude et d'une latitude, lue entre les quatre points de l'IGN qui l'entourent, NaN hors des
	 * tuiles reçues. Le point (i, j) de la maille est au centre de sa case, en (i + .5) / divisions.
	 */
	static reader(relief) {

		const size = relief.size;
		const tiles = new Map(relief.tiles.map(tile => {
			const bytes = Uint8Array.from(atob(tile.altitudes), character => character.charCodeAt(0));
			return [tile.x +'/'+ tile.y, new DataView(bytes.buffer)];
		}));

		const at = (i, j) => {

			const x = Math.floor(i / size);
			const y = Math.floor(j / size);
			const view = tiles.get(x +'/'+ y);

			return (view === undefined) ? NaN : view.getInt16(((j - y * size) * size + (i - x * size)) * 2, true) / 10;

		};

		return (lng, lat) => {

			const fi = lng * relief.divisions.lng - .5;
			const fj = lat * relief.divisions.lat - .5;
			const i = Math.floor(fi);
			const j = Math.floor(fj);
			const u = fi - i;
			const v = fj - j;

			return (at(i, j) * (1 - u) + at(i + 1, j) * u) * (1 - v) + (at(i, j + 1) * (1 - u) + at(i + 1, j + 1) * u) * v;

		};

	}

	/**
	 * Un point sans altitude prend la moyenne de ses voisins qui en ont, de proche en proche. Rend faux quand la grille n'a aucune
	 * altitude.
	 */
	static fill(values, nx, nn) {

		let missing = [];

		for(let k = 0; k < values.length; k++) {
			if(Number.isNaN(values[k])) {
				missing.push(k);
			}
		}

		if(missing.length === values.length) {
			return false;
		}

		while(missing.length > 0) {

			const found = [];
			const left = [];

			for(const k of missing) {

				const i = k % nx;
				const j = (k - i) / nx;
				let sum = 0;
				let count = 0;

				for(const [di, dj] of [[-1, 0], [1, 0], [0, -1], [0, 1]]) {

					const ii = i + di;
					const jj = j + dj;

					if(ii >= 0 && jj >= 0 && ii < nx && jj < nn && Number.isNaN(values[jj * nx + ii]) === false) {
						sum += values[jj * nx + ii];
						count++;
					}

				}

				if(count > 0) {
					found.push([k, sum / count]);
				} else {
					left.push(k);
				}

			}

			// Les points d'une même passe se remplissent ensemble : leur ordre de lecture ne décide pas de leur altitude
			found.forEach(([k, value]) => values[k] = value);
			missing = left;

		}

		return true;

	}

	/**
	 * Une passe de moyenne sur chaque point et ses huit voisins : le relief de l'IGN garde le grain d'un talus ou d'un fossé, que
	 * la toile du pré découperait en facettes.
	 */
	static smoothen(values, nx, nn) {

		const smooth = new Float64Array(values.length);

		for(let j = 0; j < nn; j++) {
			for(let i = 0; i < nx; i++) {

				let sum = 0;
				let count = 0;

				for(let jj = Math.max(0, j - 1); jj <= Math.min(nn - 1, j + 1); jj++) {
					for(let ii = Math.max(0, i - 1); ii <= Math.min(nx - 1, i + 1); ii++) {
						sum += values[jj * nx + ii];
						count++;
					}
				}

				smooth[j * nx + i] = sum / count;

			}
		}

		return smooth;

	}

	/**
	 * Le poids des courbes de niveau en chaque point de la grille : nul sur une altitude que l'IGN n'a pas mesurée, plein à
	 * CONTOUR_FADE mètres de la plus proche, entre les deux par une rampe douce. Le dehors de la grille compte comme non mesuré,
	 * un pas au-delà de son bord, puisque le sol y quitte la mesure pour rejoindre le plat (altitude()). La rampe part d'un pas en
	 * diagonale : un point dont un des huit voisins est hors des tuiles porte une altitude prolongée, que smoothen() y a mêlée.
	 */
	static weigh(measured, nx, nn) {

		const step = MapSceneRelief.STEP;
		const diagonal = step * Math.SQRT2;
		const distance = new Float64Array(measured.length);

		for(let j = 0; j < nn; j++) {
			for(let i = 0; i < nx; i++) {
				distance[j * nx + i] = (measured[j * nx + i] === 1) ? step * Math.min(i + 1, j + 1, nx - i, nn - j) : 0;
			}
		}

		// La distance au plus proche point non mesuré, en deux passes sur les huit voisins : l'une depuis le coin sud-ouest, l'autre
		// depuis le coin nord-est
		const pass = (from, neighbours) => {

			for(let j = from.j; j >= 0 && j < nn; j += from.dj) {
				for(let i = from.i; i >= 0 && i < nx; i += from.di) {

					const k = j * nx + i;

					// Une boucle indexée : la déstructuration de chaque voisin triple le temps d'une passe
					for(let m = 0; m < neighbours.length; m++) {

						const ii = i + neighbours[m][0];
						const jj = j + neighbours[m][1];

						if(ii >= 0 && jj >= 0 && ii < nx && jj < nn) {
							distance[k] = Math.min(distance[k], distance[jj * nx + ii] + neighbours[m][2]);
						}

					}

				}
			}

		};

		pass({ i: 0, j: 0, di: 1, dj: 1 }, [[-1, 0, step], [-1, -1, diagonal], [0, -1, step], [1, -1, diagonal]]);
		pass({ i: nx - 1, j: nn - 1, di: -1, dj: -1 }, [[1, 0, step], [1, 1, diagonal], [0, 1, step], [-1, 1, diagonal]]);

		// Une boucle plutôt que Float32Array.from(), dont la fonction de passage coûte vingt fois plus sur chaque point
		const weights = new Float32Array(distance.length);

		for(let k = 0; k < distance.length; k++) {
			weights[k] = MapScene.smooth(diagonal, diagonal + MapSceneRelief.CONTOUR_FADE, distance[k]);
		}

		return weights;

	}

	/**
	 * L'altitude réelle sous un point de la scène, lue sur la grille. Au-delà de la grille, celle de son bord, qui rejoint le plat
	 * sur FLAT mètres.
	 */
	altitude(x, n) {

		const altitude = this.sample(this.altitudes, x, n);
		const beyond = Math.hypot(Math.max(this.x0 - x, 0, x - this.x1), Math.max(this.n0 - n, 0, n - this.n1));

		return altitude + (this.plain - altitude) * MapScene.smooth(0, MapSceneRelief.FLAT, beyond);

	}

	/**
	 * Le poids des courbes de niveau sous un point de la scène (weigh()), nul au-delà de la grille, où se prolonge son bord nul.
	 */
	weight(x, n) {
		return this.sample(this.weights, x, n);
	}

	/**
	 * Une valeur de la grille sous un point de la scène, lue entre les quatre points qui l'entourent, et celle du bord au-delà.
	 */
	sample(values, x, n) {

		const fi = (Math.max(this.x0, Math.min(this.x1, x)) - this.x0) / MapSceneRelief.STEP;
		const fj = (Math.max(this.n0, Math.min(this.n1, n)) - this.n0) / MapSceneRelief.STEP;
		const i = Math.min(Math.floor(fi), this.nx - 2);
		const j = Math.min(Math.floor(fj), this.nn - 2);
		const u = fi - i;
		const v = fj - j;
		const at = (a, b) => values[b * this.nx + a];

		return (at(i, j) * (1 - u) + at(i + 1, j) * u) * (1 - v) + (at(i, j + 1) * (1 - u) + at(i + 1, j + 1) * u) * v;

	}

	/**
	 * La hauteur du sol rendu sous un point de la scène : celle du triangle de ground() qui le porte, coupé de la même diagonale,
	 * et celle du bord au-delà.
	 */
	height(x, n, heights = this.heights) {

		const i = MapSceneRelief.cell(this.xs, x);
		const j = MapSceneRelief.cell(this.ns, n);
		const u = Math.max(0, Math.min(1, (x - this.xs[i]) / (this.xs[i + 1] - this.xs[i])));
		const v = Math.max(0, Math.min(1, (n - this.ns[j]) / (this.ns[j + 1] - this.ns[j])));
		const at = (a, b) => heights[(j + b) * this.xs.length + i + a];

		// ground() coupe chaque case de son sommet (i + 1, j) à son sommet (i, j + 1)
		if(u + v <= 1) {
			return at(0, 0) + u * (at(1, 0) - at(0, 0)) + v * (at(0, 1) - at(0, 0));
		} else {
			return at(1, 1) + (1 - u) * (at(0, 1) - at(1, 1)) + (1 - v) * (at(1, 0) - at(1, 1));
		}

	}

	/**
	 * Le point `{ x, y, n }` où un rayon `{ origin, direction }` de la scène touche le sol levé de `base` mètres, ou null pour un
	 * rayon qui ne descend pas. Le rayon ne croise le sol qu'entre le plus haut et le plus bas de ses sommets : il s'y avance par
	 * pas jusqu'au premier qui passe sous le sol, puis se resserre entre ce pas et le précédent. Reprendre la hauteur sous le point
	 * trouvé ne converge pas sous une vue rasante, où chaque tour envoie le point plus loin que la pente ne le rattrape. Le point
	 * peut tomber derrière l'origine, qui est parfois sous le sol : la cible de la vue, que MapControls glisse à sa propre hauteur
	 * (`MapScene.seat()`). La direction est unitaire, comme celle d'un rayon de THREE.Raycaster : la précision se compte en mètres.
	 */
	onRelief(ray, base) {

		const { origin, direction } = ray;

		if(direction.y >= 0) {
			return null;
		}

		let low = Infinity;
		let high = -Infinity;

		for(const height of this.heights) {
			low = Math.min(low, height);
			high = Math.max(high, height);
		}

		const at = t => ({ x: origin.x + t * direction.x, y: origin.y + t * direction.y, n: -(origin.z + t * direction.z) });
		const above = t => {
			const point = at(t);
			return point.y - base - this.height(point.x, point.n);
		};

		const last = (base + low - origin.y) / direction.y;
		const step = MapSceneRelief.RAY_STEP / Math.hypot(direction.x, direction.z);
		let from = (base + high - origin.y) / direction.y;
		let to = from;

		while(to < last && above(to) > 0) {
			from = to;
			to = Math.min(last, to + step);
		}

		while(to - from > MapSceneRelief.RAY_PRECISION) {

			const middle = (from + to) / 2;

			if(above(middle) > 0) {
				from = middle;
			} else {
				to = middle;
			}

		}

		return at(to);

	}

	/**
	 * La case d'un axe croissant qui contient une valeur, la première ou la dernière au-delà de ses bords.
	 */
	static cell(values, value) {

		let low = 0;
		let high = values.length - 2;

		while(low < high) {

			const middle = (low + high + 1) >> 1;

			if(values[middle] <= value) {
				low = middle;
			} else {
				high = middle - 1;
			}

		}

		return low;

	}

	/**
	 * Les plis du sol rendu sous une droite du plan de `a` à `b`, où elle passe d'un triangle à un autre : ses axes `xs` et `ns`, puis
	 * la diagonale que ground() trace dans chaque case. Chacun porte sa part `t` de la droite, entre 0 et 1 exclus, et la droite `line`
	 * du pli, `{ east, north, at }` : ses points tiennent `east · x + north · n = at`, et `(east, north)` est long d'un mètre.
	 */
	folds(a, b) {

		const dx = b.x - a.x;
		const dn = b.n - a.n;
		const folds = [];

		const across = (values, from, delta, east, north) => {

			if(delta === 0) {
				return;
			}

			const low = Math.min(from, from + delta);
			const high = Math.max(from, from + delta);

			for(let i = MapSceneRelief.cell(values, low) + 1; i < values.length && values[i] < high; i++) {
				folds.push({ t: (values[i] - from) / delta, line: { east, north, at: values[i] } });
			}

		};

		across(this.xs, a.x, dx, 1, 0);
		across(this.ns, a.n, dn, 0, 1);

		// Dans une case, la diagonale tient u + v = 1, qui varie le long de la droite d'une pente constante
		const parts = [0, ...folds.map(({ t }) => t).sort((p, q) => p - q), 1];

		for(let k = 1; k < parts.length; k++) {

			const t = (parts[k - 1] + parts[k]) / 2;
			const i = MapSceneRelief.cell(this.xs, a.x + t * dx);
			const j = MapSceneRelief.cell(this.ns, a.n + t * dn);
			const wide = this.xs[i + 1] - this.xs[i];
			const deep = this.ns[j + 1] - this.ns[j];
			const rate = dx / wide + dn / deep;

			if(rate === 0) {
				continue;
			}

			const crossed = ((1 - (a.x - this.xs[i]) / wide - (a.n - this.ns[j]) / deep) / rate);

			if(crossed > parts[k - 1] && crossed < parts[k]) {
				folds.push({ t: crossed, line: MapSceneRelief.diagonal({ x: this.xs[i + 1], n: this.ns[j] }, wide, deep) });
			}

		}

		return folds;

	}

	/**
	 * Les parts `t`, de 0 à 1 et croissantes, où une droite du plan de `a` à `b` passe d'un triangle du sol rendu à un autre
	 * (`folds()`). Entre deux parts, le sol est plan sous la droite.
	 */
	section(a, b) {
		return [0, ...this.folds(a, b).map(({ t }) => t).sort((p, q) => p - q), 1];
	}

	/**
	 * Une matrice de la scène, colonne par colonne, levée à la hauteur du sol sous sa translation et cisaillée sur la pente : un
	 * point à `dx` mètres à l'est de son centre monte de la pente fois `dx`, et une verticale reste verticale.
	 */
	lean(elements) {

		const x = elements[12];
		const n = -elements[14];
		const half = MapSceneRelief.STEP / 2;
		const east = (this.height(x + half, n) - this.height(x - half, n)) / (2 * half);
		const north = (this.height(x, n + half) - this.height(x, n - half)) / (2 * half);
		const lift = this.height(x, n) - east * x - north * n;

		// y' = y + east · X - north · Z + lift, la scène tenant le nord en Z négatif
		for(let column = 0; column < 4; column++) {
			const c = column * 4;
			elements[c + 1] += east * elements[c] - north * elements[c + 2] + lift * elements[c + 3];
		}

	}

	/**
	 * Un contour du plan posé sur le sol et levé de `lift` mètres, en faces tournées vers le ciel qui ne s'écartent du sol rendu que
	 * de SHEET_GAP au plus. Le sol est fait de triangles plans et ne plie que de l'un à l'autre : le contour se coupe le long de ces
	 * plis, tant que le sol sous un de ses morceaux plie de plus que cet écart (`piece()`). Une pente régulière le laisse entier, un
	 * creux ou une bosse le coupe à sa place. Un pli coupe le contour de part en part, si bien que deux morceaux voisins partagent les
	 * sommets de leur bord commun : aucun jour ne s'ouvre entre eux.
	 */
	sheet(THREE, shape, lift) {

		const outline = shape.getPoints();

		// Vu du ciel, le contour d'une face tournée vers le haut se parcourt dans le sens inverse des aiguilles d'une montre
		if(THREE.ShapeUtils.isClockWise(outline)) {
			outline.reverse();
		}

		const corners = outline.map(({ x, y: n }) => this.onGround({ x, n }));

		// Un contour creux se coupe d'abord en triangles : un morceau est toujours convexe
		const convex = (ScenePlanGeometry.hull(corners).length === corners.length);
		const parts = convex ? [corners] : THREE.ShapeUtils.triangulateShape(outline, []).map(face => face.map(i => corners[i]));

		const pieces = parts.map(points => MapSceneRelief.piece(points, this.bends(points)));

		// Les morceaux avant `k` suivent le sol, et le suivent encore une fois coupés
		for(let k = 0; k < pieces.length;) {

			const { cut } = pieces[k];

			if(cut === null) {
				k++;
				continue;
			}

			for(let i = pieces.length - 1; i >= 0; i--) {
				if(MapSceneRelief.near(cut, pieces[i]) && MapSceneRelief.crosses(cut, pieces[i].points)) {
					const [first, second] = this.split(pieces[i], cut);
					pieces[i] = first;
					pieces.push(second);
				}
			}

		}

		const positions = [];

		for(const { points } of pieces) {
			for(let k = 2; k < points.length; k++) {
				for(const { x, y, n } of [points[0], points[k - 1], points[k]]) {
					positions.push(x, y + lift, -n);
				}
			}
		}

		const sheet = new THREE.BufferGeometry();
		sheet.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
		sheet.setAttribute('normal', new THREE.Float32BufferAttribute(positions.map((_, i) => (i % 3 === 1) ? 1 : 0), 3));

		return sheet;

	}

	// Un point du plan, à la hauteur du sol rendu sous lui
	onGround({ x, n }) {
		return { x, n, y: this.height(x, n) };
	}

	// Les points où une droite du sol, de `a` à `b`, passe un pli, chacun avec la droite de ce pli
	foldsAt(a, b) {
		return this.folds(a, b).map(({ t, line }) => ({ ...this.onGround(ScenePlanGeometry.lerp(a, b, t)), lines: [line] }));
	}

	/**
	 * Les points où le sol plie sous un morceau de `sheet()`, chacun avec les droites de ses plis : là où un pli passe le bord du
	 * morceau, et chaque sommet du sol qu'il couvre ou qui tombe sur son bord, où trois plis se croisent. Entre eux et les
	 * sommets du morceau, le sol est plan.
	 */
	bends(points) {

		const bends = points.flatMap((a, k) => this.foldsAt(a, points[(k + 1) % points.length]));
		const range = (values, axis) => {
			const at = points.map(p => p[axis]);
			return [MapSceneRelief.cell(values, Math.min(...at) - MapSceneRelief.SHEET_MERGE) + 1, MapSceneRelief.cell(values, Math.max(...at) + MapSceneRelief.SHEET_MERGE)];
		};

		// Chaque bord en droite, le morceau du côté positif
		const edges = points.map((a, k) => {
			const b = points[(k + 1) % points.length];
			const length = Math.hypot(b.x - a.x, b.n - a.n);
			return { east: (a.n - b.n) / length, north: (b.x - a.x) / length, at: (a.n * b.x - a.x * b.n) / length };
		});

		const [west, east] = range(this.xs, 'x');
		const [south, north] = range(this.ns, 'n');

		for(let i = west; i <= east; i++) {
			for(let j = south; j <= north; j++) {

				const p = { x: this.xs[i], n: this.ns[j] };

				if(edges.every(edge => MapSceneRelief.side(edge, p) >= 0)) {

					const diagonal = MapSceneRelief.diagonal(p, p.x - this.xs[i - 1], this.ns[j + 1] - p.n);

					bends.push({ ...this.onGround(p), lines: [{ east: 1, north: 0, at: p.x }, { east: 0, north: 1, at: p.n }, diagonal] });

				}

			}
		}

		return bends;

	}

	// La droite de la diagonale d'une case de `wide` mètres sur `deep`, qui passe par `p` (`folds()`)
	static diagonal(p, wide, deep) {
		const unit = Math.hypot(wide, deep);
		return { east: deep / unit, north: wide / unit, at: (p.x * deep + p.n * wide) / unit };
	}

	// La distance signée d'un point à la droite d'un pli, nulle à moins de SHEET_MERGE
	static side(line, p) {
		const distance = line.east * p.x + line.north * p.n - line.at;
		return (Math.abs(distance) < MapSceneRelief.SHEET_MERGE) ? 0 : distance;
	}

	// Le cercle qui contient un morceau de sommets `points`, centré en leur milieu
	static around(points) {

		const { x, n } = ScenePlanGeometry.centroid(points);

		return { x, n, radius: Math.max(...points.map(p => Math.hypot(p.x - x, p.n - n))) };

	}

	// Si la droite d'un pli passe assez près d'un morceau pour le traverser : dans un grand jardin, presque aucun pli ne croise un morceau
	// donné, et le cercle l'écarte sans regarder ses sommets
	static near(line, { circle }) {
		return Math.abs(line.east * circle.x + line.north * circle.n - line.at) <= circle.radius;
	}

	// Si la droite d'un pli traverse le morceau de sommets `points`, qui en a alors de part et d'autre
	static crosses(line, points) {

		let left = false;
		let right = false;

		for(const p of points) {
			const side = MapSceneRelief.side(line, p);
			left ||= (side > 0);
			right ||= (side < 0);

			if(left && right) {
				return true;
			}

		}

		return false;

	}

	/**
	 * Un morceau de `sheet()`, de sommets `points`, avec les points `bends` où le sol plie sous lui, et la droite `cut` du pli le long
	 * duquel il se coupe : celui du point le plus loin du plan que ses sommets dessinent (`tilt()`), ou null quand tous ces points
	 * tiennent entre deux plans parallèles écartés de SHEET_GAP. La terre et le sol, plans entre eux, y tiennent alors aussi, donc à
	 * SHEET_GAP l'un de l'autre au plus, et les triangles que le morceau prend n'y changent rien.
	 */
	static piece(points, bends) {

		const crossing = [];
		const rest = MapSceneRelief.tilt(points);
		const levels = points.map(rest);

		let low = Math.min(...levels);
		let high = Math.max(...levels);
		let far = -1;
		let cut = null;

		for(const bend of bends) {

			// Un pli qui ne traverse pas le morceau ne traversera aucune de ses moitiés
			const line = bend.lines.find(line => MapSceneRelief.crosses(line, points));

			if(line === undefined) {
				continue;
			}

			const level = rest(bend);

			low = Math.min(low, level);
			high = Math.max(high, level);

			if(Math.abs(level) > far) {
				far = Math.abs(level);
				cut = line;
			}

			crossing.push(bend);

		}

		return { points, circle: MapSceneRelief.around(points), bends: crossing, cut: (high - low > MapSceneRelief.SHEET_GAP) ? cut : null };

	}

	/**
	 * Les deux moitiés d'un morceau de `sheet()` le long d'un pli qui le traverse. Chacune garde les points de son côté, ceux de la coupe
	 * compris : une diagonale peut n'y passer que par deux sommets. Elle prend aussi ceux où la coupe, prolongée hors de sa case, passe
	 * un autre pli. Un morceau qui suit le sol n'a plus de point à garder : ses moitiés le suivent aussi.
	 */
	split({ points, bends, cut }, line) {

		const sides = points.map(p => MapSceneRelief.side(line, p));
		const left = [];
		const right = [];
		const ends = [];

		points.forEach((a, k) => {

			const b = points[(k + 1) % points.length];
			const from = sides[k];
			const to = sides[(k + 1) % points.length];

			if(from >= 0) {
				left.push(a);
			}

			if(from <= 0) {
				right.push(a);
			}

			if(from === 0) {
				ends.push(a);
			}

			if(from * to < 0) {

				// Toujours compté depuis le même côté du pli : le morceau voisin, qui parcourt ce bord à l'envers, y trouve le même point
				const end = this.onGround((from > 0) ? ScenePlanGeometry.lerp(a, b, from / (from - to)) : ScenePlanGeometry.lerp(b, a, to / (to - from)));

				left.push(end);
				right.push(end);
				ends.push(end);

			}

		});

		if(cut === null) {
			return [left, right].map(half => ({ points: half, circle: MapSceneRelief.around(half), bends, cut }));
		}

		const along = this.foldsAt(...ends);
		const before = [];
		const after = [];

		for(const bend of bends) {

			const side = MapSceneRelief.side(line, bend);

			if(side >= 0) {
				before.push(bend);
			}

			if(side <= 0) {
				after.push(bend);
			}

		}

		return [MapSceneRelief.piece(left, before.concat(along)), MapSceneRelief.piece(right, after.concat(along))];

	}

	/**
	 * De combien un point `{ x, n, y }` passe au-dessus du plan le plus proche des sommets `points`, au sens des moindres carrés.
	 */
	static tilt(points) {

		const mean = axis => points.reduce((sum, p) => sum + p[axis], 0) / points.length;
		const [x, n, y] = [mean('x'), mean('n'), mean('y')];
		let [xx, xn, nn, xy, ny] = [0, 0, 0, 0, 0];

		for(const p of points) {
			xx += (p.x - x) ** 2;
			xn += (p.x - x) * (p.n - n);
			nn += (p.n - n) ** 2;
			xy += (p.x - x) * (p.y - y);
			ny += (p.n - n) * (p.y - y);
		}

		const spread = xx * nn - xn * xn;
		const east = (xy * nn - ny * xn) / spread;
		const north = (ny * xx - xy * xn) / spread;

		return p => p.y - y - east * (p.x - x) - north * (p.n - n);

	}

	/**
	 * Une géométrie tracée à plat dans les axes de la scène, dont chaque sommet monte de la hauteur du sol sous lui.
	 */
	lay(geometry) {

		const position = geometry.attributes.position;

		for(let i = 0; i < position.count; i++) {
			position.setY(i, position.getY(i) + this.height(position.getX(i), -position.getZ(i)));
		}

		position.needsUpdate = true;
		geometry.computeBoundingSphere();

	}

	/**
	 * Une géométrie tracée dans les axes de la scène autour de `origin`, que la scène pose déjà à la hauteur du sol sous ce point
	 * (`MapSceneDecor.settle()`), et qui suit le relief sommet par sommet : chacun monte de ce que le sol sous lui dépasse le sol
	 * sous l'origine. Un sommet garde son x et son z, donc un piquet reste vertical et une bande garde sa hauteur au-dessus du sol.
	 * Chaque bloc `{ first, last, x, z }` monte d'un seul tenant, de ce que le sol dépasse sous son pied (x, z) : un arbre de haie
	 * reste droit au lieu de pencher son houppier avec la pente.
	 */
	conform(geometry, origin, blocks = []) {

		const position = geometry.attributes.position;
		const below = this.height(origin.x, origin.n);
		const fixed = new Float64Array(position.count).fill(NaN);

		for(const { first, last, x, z } of blocks) {
			fixed.fill(this.height(origin.x + x, origin.n - z) - below, first, last);
		}

		for(let i = 0; i < position.count; i++) {
			const lift = Number.isNaN(fixed[i]) ? this.height(origin.x + position.getX(i), origin.n - position.getZ(i)) - below : fixed[i];
			position.setY(i, position.getY(i) + lift);
		}

		position.needsUpdate = true;
		geometry.boundingBox = null;
		geometry.computeBoundingSphere();

	}

	// La plus grande hauteur du sol rendu sous un rectangle au sol (`ScenePlanGeometry`), où se pose un bâtiment
	highest(rectangle) {
		return this.extreme(rectangle, Math.max, -Infinity);
	}

	/**
	 * La plus petite du sol que le terrain porte, où se pose une étendue d'eau : lue sans les creux, elle ne dépend ni de l'ordre
	 * des poses ni d'une étendue voisine qui a creusé avant elle
	 */
	lowest(rectangle) {
		return this.extreme(rectangle, Math.min, Infinity, this.raw);
	}

	/**
	 * La hauteur extrême des hauteurs `heights` du sol sous un rectangle, lue à ses coins, le long de ses côtés et en travers au demi-pas de la
	 * grille, et à chaque sommet du sol qu'il couvre. Le sol est plan dans chacun de ses triangles : son extrême sous le rectangle
	 * est l'un de ces sommets, ou tombe sur un côté entre deux points lus, à moins d'un demi-pas.
	 */
	extreme(rectangle, pick, start, heights = this.heights) {

		const G = ScenePlanGeometry;
		const steps = [rectangle.length, rectangle.width].map(size => Math.max(1, Math.ceil(2 * size / MapSceneRelief.STEP)));
		let extreme = start;

		for(let i = 0; i <= steps[0]; i++) {
			for(let j = 0; j <= steps[1]; j++) {
				const p = G.add(rectangle.origin, G.add(G.mul(rectangle.u, rectangle.length * i / steps[0]), G.mul(rectangle.w, rectangle.width * j / steps[1])));
				extreme = pick(extreme, this.height(p.x, p.n, heights));
			}
		}

		const corners = [0, 1].flatMap(i => [0, 1].map(j => G.add(rectangle.origin, G.add(G.mul(rectangle.u, rectangle.length * i), G.mul(rectangle.w, rectangle.width * j)))));
		const [x0, x1] = [Math.min(...corners.map(p => p.x)), Math.max(...corners.map(p => p.x))];
		const [n0, n1] = [Math.min(...corners.map(p => p.n)), Math.max(...corners.map(p => p.n))];

		for(let j = MapSceneRelief.cell(this.ns, n0); j < this.ns.length && this.ns[j] <= n1; j++) {
			for(let i = MapSceneRelief.cell(this.xs, x0); i < this.xs.length && this.xs[i] <= x1; i++) {

				const p = { x: this.xs[i], n: this.ns[j] };
				const along = G.dot(G.sub(p, rectangle.origin), rectangle.u);
				const across = G.dot(G.sub(p, rectangle.origin), rectangle.w);

				if(along >= 0 && along <= rectangle.length && across >= 0 && across <= rectangle.width) {
					extreme = pick(extreme, heights[j * this.xs.length + i]);
				}

			}
		}

		return extreme;

	}

	/**
	 * Le sol sous une étendue d'eau `key`, posée au plus bas de son emprise `rectangle` (`lowest()`), ou au niveau de son groupe
	 * (`level()`) : un sommet sous le rectangle, ou à moins d'une case de son bord, descend au niveau de l'eau s'il est plus haut,
	 * sans quoi la pente passerait au-dessus de l'eau dans un triangle qui coupe le bord. Il ne descend pas de plus que le dénivelé
	 * entre l'eau et le plus haut du terrain sous l'emprise : là où une case longue touche le bord, une rive plus haute que ce
	 * dénivelé surplombe l'eau plutôt que de s'ouvrir sur toute sa hauteur. Un sommet ne monte jamais : le creux ne remblaie pas le
	 * sol en aval, et l'eau surplombe la rive aval d'au plus la pente sur une case. Un sommet que deux emprises touchent prend la
	 * plus basse, et `rectangle` null rend au sol ses hauteurs.
	 *
	 * Rend null quand rien n'a changé, sinon la boite du sol changé, en mètres de la scène (les sommets refaits et les cases qui les
	 * entourent, qui descendent ou remontent avec eux), et dans `moved` les autres étendues dont le niveau a suivi leur groupe.
	 */
	carve(key, rectangle) {

		const before = this.carves.get(key) ?? null;
		const after = (rectangle === null) ? null : this.reach(rectangle);

		if(after === null) {
			this.carves.delete(key);
		} else {
			this.carves.set(key, after);
		}

		const tops = new Map([...this.carves].map(([other, carve]) => [other, carve.top]));
		this.level();

		const moved = [...this.carves].filter(([other, carve]) => other !== key && carve.top !== tops.get(other));
		const boxes = [before, after, ...moved.map(([, carve]) => carve)].filter(box => box !== null);

		if(boxes.length === 0) {
			return null;
		}

		const nx = this.xs.length;

		for(const box of boxes) {
			for(let j = box.j0; j <= box.j1; j++) {
				for(let i = box.i0; i <= box.i1; i++) {

					const k = j * nx + i;
					let height = this.raw[k];

					for(const carve of this.carves.values()) {
						if(carve.vertices.has(k)) {
							height = Math.min(height, Math.max(carve.top, this.raw[k] - (carve.highest - carve.top)));
						}
					}

					this.heights[k] = height;

					if(this.surface !== null) {
						this.surface.attributes.position.setY(k, this.heights[k]);
						this.surface.attributes.reliefAltitude.setX(k, this.heights[k] + this.base);
					}

				}
			}
		}

		// La sphère englobante se recalcule au prochain rendu, sur les hauteurs neuves
		if(this.surface !== null) {
			this.surface.attributes.position.needsUpdate = true;
			this.surface.attributes.reliefAltitude.needsUpdate = true;
			this.surface.boundingSphere = null;
		}

		return {
			x0: this.xs[Math.max(0, Math.min(...boxes.map(box => box.i0)) - 1)],
			x1: this.xs[Math.min(this.xs.length - 1, Math.max(...boxes.map(box => box.i1)) + 1)],
			n0: this.ns[Math.max(0, Math.min(...boxes.map(box => box.j0)) - 1)],
			n1: this.ns[Math.min(this.ns.length - 1, Math.max(...boxes.map(box => box.j1)) + 1)],
			moved: moved.map(([other]) => other)
		};

	}

	/**
	 * Le creux d'une étendue d'eau sous `rectangle`, sans son niveau : la boite de ses cases (`cover()`), les sommets que le creux
	 * peut abaisser (`near()`), le plus bas et le plus haut du terrain sous l'emprise.
	 */
	reach(rectangle) {

		const box = this.cover(rectangle);
		const vertices = new Set();

		for(let j = box.j0; j <= box.j1; j++) {
			for(let i = box.i0; i <= box.i1; i++) {
				if(this.near(rectangle, i, j)) {
					vertices.add(j * this.xs.length + i);
				}
			}
		}

		return {
			...box,
			rectangle,
			vertices,
			lowest: this.lowest(rectangle),
			highest: this.extreme(rectangle, Math.max, -Infinity, this.raw)
		};

	}

	/**
	 * Le niveau `top` de chaque étendue d'eau : deux étendues dont un sommet creusé de l'une est à une case au plus d'un sommet
	 * creusé de l'autre se rejoignent, et chaque groupe ainsi formé de proche en proche prend le plus bas de leurs terrains. Il se
	 * refait sur toutes les étendues à chaque creux, pour ne dépendre ni de l'ordre des poses ni de celle qui vient de bouger.
	 * Les sommets se comparent un à un, et non les boites : une étendue tournée ne creuse pas les coins de la sienne.
	 */
	level() {

		const nx = this.xs.length;
		const carves = [...this.carves.values()];
		const touch = (a, b) => {

			if(a.i0 > b.i1 + 1 || b.i0 > a.i1 + 1 || a.j0 > b.j1 + 1 || b.j0 > a.j1 + 1) {
				return false;
			}

			for(const k of a.vertices) {

				const i = k % nx;
				const j = (k - i) / nx;

				for(let dj = -1; dj <= 1; dj++) {
					for(let di = -1; di <= 1; di++) {
						if(i + di >= 0 && i + di < nx && b.vertices.has((j + dj) * nx + i + di)) {
							return true;
						}
					}
				}

			}

			return false;

		};

		carves.forEach(carve => {
			carve.top = carve.lowest;
		});

		for(let lowered = true; lowered; ) {

			lowered = false;

			for(const a of carves) {
				for(const b of carves) {
					if(b.top < a.top && touch(a, b)) {
						a.top = b.top;
						lowered = true;
					}
				}
			}

		}

	}

	/**
	 * Le sommet (`i`, `j`) est sous le rectangle, ou à moins d'une case de son bord : sommet d'un triangle du sol qui peut couper
	 * le bord. La case se mesure en diagonale, le rectangle pouvant être tourné.
	 */
	near(rectangle, i, j) {

		const G = ScenePlanGeometry;
		const spacing = (values, k) => Math.max(...[k - 1, k].filter(l => l >= 0 && l + 1 < values.length).map(l => values[l + 1] - values[l]));
		const margin = Math.hypot(spacing(this.xs, i), spacing(this.ns, j));
		const p = { x: this.xs[i], n: this.ns[j] };
		const along = G.dot(G.sub(p, rectangle.origin), rectangle.u);
		const across = G.dot(G.sub(p, rectangle.origin), rectangle.w);

		return along >= -margin && along <= rectangle.length + margin && across >= -margin && across <= rectangle.width + margin;

	}

	// Les sommets des cases du sol que touche la boite d'un rectangle, en indices de la grille
	cover(rectangle) {

		const G = ScenePlanGeometry;
		const corners = [0, 1].flatMap(i => [0, 1].map(j => G.add(rectangle.origin, G.add(G.mul(rectangle.u, rectangle.length * i), G.mul(rectangle.w, rectangle.width * j)))));

		return {
			i0: MapSceneRelief.cell(this.xs, Math.min(...corners.map(p => p.x))),
			i1: MapSceneRelief.cell(this.xs, Math.max(...corners.map(p => p.x))) + 1,
			j0: MapSceneRelief.cell(this.ns, Math.min(...corners.map(p => p.n))),
			j1: MapSceneRelief.cell(this.ns, Math.max(...corners.map(p => p.n))) + 1
		};

	}

	/**
	 * Le soubassement d'un objet posé au plus haut du sol sous lui (`highest()`) : une bande verticale sur le tour du rectangle, de
	 * `top` jusqu'à PLINTH_SINK sous le sol, coupée tous les STEP mètres pour descendre avec lui, en coordonnées de la scène. Un objet
	 * de niveau sur une pente ne laisse ainsi pas de jour entre lui et le sol.
	 */
	plinth(THREE, rectangle, top) {

		const G = ScenePlanGeometry;
		const corners = [[0, 0], [1, 0], [1, 1], [0, 1]].map(([i, j]) => G.add(rectangle.origin, G.add(G.mul(rectangle.u, rectangle.length * i), G.mul(rectangle.w, rectangle.width * j))));
		const centre = G.add(rectangle.origin, G.add(G.mul(rectangle.u, rectangle.length / 2), G.mul(rectangle.w, rectangle.width / 2)));
		const positions = [];
		const normals = [];

		corners.forEach((a, k) => {

			const b = corners[(k + 1) % corners.length];
			const cuts = Math.max(1, Math.ceil(G.length(G.sub(b, a)) / MapSceneRelief.STEP));
			const middle = G.lerp(a, b, .5);
			const out = { x: middle.x - centre.x, z: centre.n - middle.n };
			const length = Math.hypot(out.x, out.z) || 1;

			// La face (p haut, p bas, q bas) regarde du côté (-dz, dx) du sens de p vers q, en coordonnées de la scène : le tour se
			// prend dans le sens qui la tourne vers l'extérieur
			const inward = ((-(a.n - b.n) * out.x + (b.x - a.x) * out.z) < 0);
			const [from, to] = inward ? [b, a] : [a, b];

			for(let c = 0; c < cuts; c++) {

				const p = G.lerp(from, to, c / cuts);
				const q = G.lerp(from, to, (c + 1) / cuts);
				const [pTop, pBottom, qTop, qBottom] = [[p.x, top, -p.n], [p.x, this.height(p.x, p.n) - MapSceneRelief.PLINTH_SINK, -p.n], [q.x, top, -q.n], [q.x, this.height(q.x, q.n) - MapSceneRelief.PLINTH_SINK, -q.n]];

				positions.push(...pTop, ...pBottom, ...qBottom, ...pTop, ...qBottom, ...qTop);

				for(let v = 0; v < 6; v++) {
					normals.push(out.x / length, 0, out.z / length);
				}

			}

		});

		const geometry = new THREE.BufferGeometry();
		geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
		geometry.setAttribute('normal', new THREE.Float32BufferAttribute(normals, 3));

		return geometry;

	}

	/**
	 * Les pas d'un axe du sol : `pitch` sous les îlots, COARSE jusqu'au bord de la grille, puis de plus en plus longs jusqu'à OUTER.
	 * Un pas plus long que STEP allonge COARSE dans la même mesure.
	 */
	static axis(from, to, fine, pitch = MapSceneRelief.STEP) {

		const coarse = MapSceneRelief.COARSE * pitch / MapSceneRelief.STEP;
		const values = [];

		for(let at = from; at < to; ) {

			values.push(at);

			const inside = fine.some(([a, b]) => at >= a - coarse && at < b);
			at = Math.min(to, at + (inside ? pitch : coarse));

		}

		values.push(to);

		let step = coarse;

		for(let at = from; at > from - MapSceneRelief.OUTER; ) {
			step *= MapSceneRelief.GROWTH;
			at -= step;
			values.unshift(at);
		}

		step = coarse;

		for(let at = to; at < to + MapSceneRelief.OUTER; ) {
			step *= MapSceneRelief.GROWTH;
			at += step;
			values.push(at);
		}

		return values;

	}

	/**
	 * Le sol drapé, qui prend la place du disque du pré : la même matière, que la saison et le terrain continuent de peindre,
	 * estompée et tracée de ses courbes de niveau.
	 */
	ground(THREE, geometry, material) {

		const xs = this.xs;
		const ns = this.ns;

		const count = xs.length * ns.length;
		const positions = new Float32Array(count * 3);
		const altitudes = new Float32Array(count);

		ns.forEach((n, j) => xs.forEach((x, i) => {

			const k = j * xs.length + i;

			positions.set([x, this.heights[k], -n], k * 3);
			altitudes[k] = this.heights[k] + this.base;

		}));

		const index = [];

		for(let j = 0; j < ns.length - 1; j++) {
			for(let i = 0; i < xs.length - 1; i++) {
				const a = j * xs.length + i;
				const c = a + xs.length;
				index.push(a, a + 1, c, a + 1, c + 1, c);
			}
		}

		const mesh = new THREE.BufferGeometry();
		mesh.setAttribute('position', new THREE.BufferAttribute(positions, 3));
		mesh.setIndex(index);
		mesh.computeVertexNormals();

		// L'écart d'éclairage se lit à la moyenne de la grille et non au plat : une pente régulière ne fonce pas tout le pré
		const sun = new THREE.Vector3(...MapSceneRelief.SHADE_SUN).normalize();
		const normals = mesh.attributes.normal;
		const lit = Float32Array.from({ length: count }, (_, k) => normals.getX(k) * sun.x + normals.getY(k) * sun.y + normals.getZ(k) * sun.z);

		let sum = 0;
		let seen = 0;

		ns.forEach((n, j) => xs.forEach((x, i) => {
			if(x >= this.x0 && x <= this.x1 && n >= this.n0 && n <= this.n1) {
				sum += lit[j * xs.length + i];
				seen++;
			}
		}));

		const average = sum / seen;
		const shade = lit.map(value => Math.max(MapSceneRelief.SHADE_MIN, Math.min(MapSceneRelief.SHADE_MAX, 1 + MapSceneRelief.SHADE * (value - average))));

		mesh.setAttribute('reliefShade', new THREE.BufferAttribute(shade, 1));
		mesh.setAttribute('reliefAltitude', new THREE.BufferAttribute(altitudes, 1));

		// Le sol se creuse encore sous une étendue d'eau posée après lui (`carve()`)
		this.surface = mesh;

		// La lumière de la scène voit un sol plat : le nuanceur en aplats ferait basculer une pente dans l'aplat plus sombre, et seul
		// l'estompage dit la pente
		for(let k = 0; k < count; k++) {
			normals.setXYZ(k, 0, 1, 0);
		}

		this.contours(THREE, geometry, material);

		return mesh;

	}

	/**
	 * Les courbes de niveau, tracées par le nuanceur du pré sur l'altitude de chaque point : aucun triangle de plus. Elles ne
	 * passent ni sur l'emprise d'une parcelle, ni derrière une bâche vue de la caméra, que la paroi cache comme elle cache le sol,
	 * ni sur une altitude que l'IGN n'a pas mesurée (weight()).
	 */
	contours(THREE, geometry, material) {

		const contour = new Float32Array(this.xs.length * this.ns.length);

		this.ns.forEach((n, j) => this.xs.forEach((x, i) => {
			contour[j * this.xs.length + i] = this.weight(x, n);
		}));

		this.surface.setAttribute('reliefContour', new THREE.BufferAttribute(contour, 1));

		const box = { x: this.x0, z: -this.n1, width: this.x1 - this.x0, depth: this.n1 - this.n0 };
		const mask = this.mask(THREE, geometry, box);
		const shelters = this.shelters(THREE, geometry);

		this.disposables.push(mask, shelters.texture);

		this.contourShown = { value: 1 };

		const uniforms = {
			reliefContourShown: this.contourShown,
			reliefContourStep: { value: MapSceneRelief.CONTOUR_STEP },
			reliefContourMajor: { value: MapSceneRelief.CONTOUR_MAJOR },
			reliefMask: { value: mask },
			reliefMaskBox: { value: new THREE.Vector4(box.x, box.z, box.width, box.depth) },
			reliefShelters: { value: shelters.texture },
			reliefShelterCount: { value: shelters.count }
		};

		const before = material.onBeforeCompile;
		const key = material.customProgramCacheKey();

		material.onBeforeCompile = (shader, renderer) => {

			before(shader, renderer);
			Object.assign(shader.uniforms, uniforms);

			shader.vertexShader = 'attribute float reliefShade;\nattribute float reliefAltitude;\nattribute float reliefContour;\nvarying float vReliefShade;\nvarying float vReliefAltitude;\nvarying float vReliefContour;\nvarying vec3 vReliefWorld;\n' + shader.vertexShader.replace('#include <project_vertex>', '#include <project_vertex>\nvReliefShade = reliefShade;\nvReliefAltitude = reliefAltitude;\nvReliefContour = reliefContour;\nvReliefWorld = (modelMatrix * vec4(transformed, 1.0)).xyz;');

			shader.fragmentShader = `uniform float reliefContourShown;
uniform float reliefContourStep;
uniform float reliefContourMajor;
uniform sampler2D reliefMask;
uniform vec4 reliefMaskBox;
uniform highp sampler2D reliefShelters;
uniform int reliefShelterCount;
varying float vReliefShade;
varying float vReliefAltitude;
varying float vReliefContour;
varying vec3 vReliefWorld;

// Le rayon qui part du sol vers la caméra traverse-t-il la boite d'une serre ? Une caméra orthographique regarde partout dans la
// même direction, la troisième ligne de la matrice de vue
bool reliefSheltered(vec3 point) {
	vec3 toward = vec3(viewMatrix[0][2], viewMatrix[1][2], viewMatrix[2][2]);
	for(int i = 0; i < reliefShelterCount; i++) {
		vec4 frame = texelFetch(reliefShelters, ivec2(0, i), 0);
		vec4 extent = texelFetch(reliefShelters, ivec2(1, i), 0);
		vec2 along = frame.zw;
		vec2 across = vec2(-along.y, along.x);
		vec2 offset = point.xz - frame.xy;
		vec3 origin = vec3(dot(offset, along), point.y - extent.w, dot(offset, across));
		vec3 direction = vec3(dot(toward.xz, along), toward.y, dot(toward.xz, across));
		vec3 inverse = 1. / direction;
		vec3 t1 = (-extent.xyz - origin) * inverse;
		vec3 t2 = (extent.xyz - origin) * inverse;
		vec3 near = min(t1, t2);
		vec3 far = max(t1, t2);
		float enter = max(max(near.x, near.y), near.z);
		float leave = min(min(far.x, far.y), far.z);
		if(leave >= max(enter, 0.)) {
			return true;
		}
	}
	return false;
}
` + shader.fragmentShader.replace('#include <color_fragment>', `#include <color_fragment>
	diffuseColor.rgb *= vReliefShade;
	{
		float minorAt = vReliefAltitude / reliefContourStep;
		float minor = 1. - clamp(abs(fract(minorAt - .5) - .5) / max(fwidth(minorAt), 1e-4) / .8, 0., 1.);
		float majorAt = vReliefAltitude / (reliefContourStep * reliefContourMajor);
		float major = 1. - clamp(abs(fract(majorAt - .5) - .5) / max(fwidth(majorAt), 1e-4) / 1.6, 0., 1.);
		float line = max(minor * .45, major * .8) * vReliefContour * reliefContourShown;
		if(line > 0.) {
			vec2 maskAt = (vReliefWorld.xz - reliefMaskBox.xy) / reliefMaskBox.zw;
			float masked = (maskAt.x < 0. || maskAt.y < 0. || maskAt.x > 1. || maskAt.y > 1.) ? 0. : texture2D(reliefMask, maskAt).r;
			if(masked < 1. && reliefSheltered(vReliefWorld) == false) {
				diffuseColor.rgb = mix(diffuseColor.rgb, vec3(.24, .27, .2), line * (1. - masked));
			}
		}
	}`);

		};

		material.customProgramCacheKey = () => key + '-relief';
		material.needsUpdate = true;

	}

	/**
	 * Les courbes de niveau s'effacent tant que le paysage est posé : entre ses chemins, elles se liraient comme des sentiers.
	 */
	showContours(shown) {
		this.contourShown.value = shown ? 1 : 0;
	}

	/**
	 * L'emprise de chaque parcelle cultivée vue du ciel, planches, allées et serres comprises : l'enveloppe de ses planches et,
	 * sous un abri, de tout le jardin.
	 */
	mask(THREE, geometry, box) {

		const resolution = Math.max(MapSceneRelief.MASK_RESOLUTION, Math.max(box.width, box.depth) / MapSceneRelief.MASK_SIZE);
		const canvas = document.createElement('canvas');
		canvas.width = Math.ceil(box.width / resolution);
		canvas.height = Math.ceil(box.depth / resolution);

		const context = canvas.getContext('2d');
		context.fillStyle = '#fff';
		context.strokeStyle = '#fff';
		context.lineJoin = 'round';

		const plots = new Map();
		const add = (key, points, margin) => {

			if(plots.has(key) === false) {
				plots.set(key, { points: [], margin });
			}

			const entry = plots.get(key);
			entry.points.push(...points);
			entry.margin = Math.max(entry.margin, margin);

		};

		for(const bed of geometry.beds) {
			add(bed.plot, geometry.corners(bed), bed.greenhouse ? MapSceneRelief.MASK_MARGIN_SHELTER : MapSceneRelief.MASK_MARGIN);
		}

		for(const { plot, points } of geometry.plots.values()) {
			if(plot.mode === 'greenhouse') {
				add(plot.id, points, MapSceneRelief.MASK_MARGIN_SHELTER);
			}
		}

		for(const { points, margin } of plots.values()) {

			context.beginPath();

			ScenePlanGeometry.hull(points).forEach((p, i) => {
				const at = [(p.x - box.x) / resolution, (-p.n - box.z) / resolution];
				if(i === 0) {
					context.moveTo(...at);
				} else {
					context.lineTo(...at);
				}
			});

			context.closePath();
			context.fill();
			context.lineWidth = margin * 2 / resolution;
			context.stroke();

		}

		const texture = new THREE.CanvasTexture(canvas);
		texture.flipY = false;

		return texture;

	}

	/**
	 * La boite de chaque serre, deux texels par serre : son centre et son axe au sol, puis ses demi-longueur, demi-hauteur,
	 * demi-largeur et la hauteur de son milieu. La boite tient la bâche penchée sur la pente.
	 */
	shelters(THREE, geometry) {

		const boxes = [];

		for(const { plot, rectangle } of geometry.plots.values()) {

			if(plot.mode !== 'greenhouse') {
				continue;
			}

			const greenhouse = ScenePlanGeometry.greenhouse(plot.decorGreenhouse, rectangle.width);
			const G = ScenePlanGeometry;
			const center = G.add(rectangle.origin, G.add(G.mul(rectangle.u, rectangle.length / 2), G.mul(rectangle.w, rectangle.width / 2)));
			const corners = [[0, 0], [1, 0], [0, 1], [1, 1]]
				.map(([a, b]) => G.add(rectangle.origin, G.add(G.mul(rectangle.u, a * rectangle.length), G.mul(rectangle.w, b * rectangle.width))))
				.map(p => this.height(p.x, p.n));
			const low = Math.min(...corners);
			const high = Math.max(...corners) + greenhouse.height;

			// L'axe se donne dans le plan de la scène, x à l'est et z au sud
			boxes.push(center.x, -center.n, rectangle.u.x, -rectangle.u.n, rectangle.length / 2, (high - low) / 2, rectangle.width / 2, (high + low) / 2);

		}

		// Une texture ne peut pas être vide : sans serre, elle garde une ligne que le nuanceur ne lit pas
		const count = boxes.length / 8;
		const data = new Float32Array(Math.max(count, 1) * 8);
		data.set(boxes);

		const texture = new THREE.DataTexture(data, 2, Math.max(count, 1), THREE.RGBAFormat, THREE.FloatType);
		texture.needsUpdate = true;

		return { texture, count };

	}

	dispose() {
		this.disposables.forEach(disposable => disposable.dispose());
	}

}

/**
 * Le champ d'une structure tel que le plan 3D le dessine, sans écran : la terre des planches, les abris, les cultures, le décor et,
 * sauf `crew: false`, l'équipe, posés sous `parent`. Il ne connait ni rendu, ni caméra, ni conteneur : le plan y ajoute ses
 * gestes et sa feuille de pose (`MapSceneDecor.attach()`), une autre scène le pose tel quel.
 *
 * `soil` et `soilGreenhouse` sont les matériaux de la terre, à l'air et sous abri, dont l'appelant tient la couleur. `shelter()` rend
 * le matériau de la bâche d'un abri, `{ film, meshes, pieces, rectangle }` : le champ pose sa bâche dans
 * `meshes`, tout ce qui le dessine dans `pieces`, et son rectangle. `arches` est le matériau des arceaux. `spacing` écarte les pieds
 * sur le rang (`MapSceneCrops`), `diameterLabel` est le gabarit de la pastille d'un tuyau ou null (`MapSceneDecor`), `changed()`
 * dit que l'ombre est à refaire.
 */
class MapSceneField {

	// L'œil d'ouverture du plan, face auquel se tire le décor par défaut : le même décor où que le champ se montre
	static EYE = { x: MapScene.OPENING_EYE.x * MapScene.OPENING_DISTANCE, y: MapScene.OPENING_DISTANCE, z: -MapScene.OPENING_EYE.n * MapScene.OPENING_DISTANCE };

	// La doublure de la bâche, opaque : vue du dehors, seule sa face du fond se dessine (`lining()`), qui cache ce qui est
	// derrière l'abri sans voiler ce qu'il couvre
	static LINING = '#e9eee6';

	// La pente, en part de la normale, sous laquelle une face de bâche compte pour verticale (`lining()`) : un pignon tracé
	// en flottants n'a jamais une normale tout à fait horizontale
	static UPRIGHT = .001;

	// `avatars` est l'équipe avec ses avatars (`SceneCrew.prepare()`), que le bourg ne donne pas. `crew` dit si l'équipe du planning
	// se monte : le bourg ne la montre pas, ses pousseurs de brouette travaillant au champ à sa place. `zoneSoil` fait lire aux
	// planches et aux buttes le sol de leur parcelle : seul le plan le demande, le bourg peignant toute terre de la sienne, y compris
	// celle de la structure. `light` plante les variantes légères des modèles et des fruits qui en ont (`MapSceneCrops`).
	// `gradientMapCrops` est la rampe des cultures, celle du champ à défaut : le plan leur donne des paliers fondus. `calm` est ce que les
	// cultures sous abri gardent de leur balancement (`crop.material()`) : le bourg, qui n'a pas de rafale, les balance toutes
	constructor({ socle, plan, geometry, parent, gradientMap, gradientMapCrops = gradientMap, wind, soil, soilGreenhouse, shelter, arches, spacing, diameterLabel, changed, avatars = null, crew = true, zoneSoil = false, light = false, calm = null }) {

		const { THREE, addons } = socle;

		this.pieces = [];
		this.liningMaterial = new THREE.MeshBasicMaterial({ color: MapSceneField.LINING, side: THREE.FrontSide });

		// La place des sommets de chaque planche dans la terre fusionnée, que MapSceneRuins efface et remet, et que le sol d'une
		// parcelle réécrit
		this.slabs = new Map();
		this.THREE = THREE;
		this.geometry = geometry;
		this.soils = MapScene.zoneSoils(plan, zoneSoil);

		// Un jardin de pérennes n'a pas de lit de terre : ses plants poussent dans l'herbe
		const grassed = MapSceneCrops.grassed(plan);

		// Une géométrie par terre et non par planche : chaque maillage coûte un appel de dessin, et une structure en compte des centaines
		for(const greenhouse of [false, true]) {

			const beds = geometry.beds.filter(bed => bed.greenhouse === greenhouse && grassed.has(bed.plot) === false);
			const slabs = beds.map(bed => MapScene.bed(THREE, geometry, bed, undefined, this.soils.get(bed.zone) ?? null));

			if(slabs.length > 0) {

				const mesh = new THREE.Mesh(addons.mergeGeometries(slabs), greenhouse ? soilGreenhouse : soil);
				mesh.position.y = MapScene.BED_BASE;
				mesh.receiveShadow = true;
				parent.add(mesh);
				this.pieces.push(mesh);

				let start = 0;

				beds.forEach((bed, i) => {
					const count = slabs[i].attributes.position.count;
					this.slabs.set(bed.id, { mesh, start, count, saved: null });
					start += count;
				});

				slabs.forEach(slab => slab.dispose());

			}

		}

		for(const { plot, rectangle } of geometry.plots.values()) {

			if(plot.mode !== 'greenhouse') {
				continue;
			}

			const greenhouse = ScenePlanGeometry.greenhouse(plot.decorGreenhouse, rectangle.width);

			const held = shelter();

			// L'abri se penche sur la pente sous son milieu : ses arceaux restent droits, et sa bâche, qui ne se coupe pas, garde sa forme.
			// Un sol qui se creuse ou se bombe sous l'abri passerait au-dessus de son bord : l'abri monte de ce qui dépasse le plus
			const middle = ScenePlanGeometry.add(rectangle.origin, ScenePlanGeometry.add(ScenePlanGeometry.mul(rectangle.u, rectangle.length / 2), ScenePlanGeometry.mul(rectangle.w, rectangle.width / 2)));
			const lean = geometry.lean(new THREE.Matrix4().makeTranslation(middle.x, 0, -middle.n));
			const above = MapSceneField.above(THREE, geometry, rectangle, lean);
			lean.premultiply(new THREE.Matrix4().makeTranslation(0, above, 0)).multiply(new THREE.Matrix4().makeTranslation(-middle.x, 0, middle.n));
			held.base = geometry.height(middle.x, middle.n) + above;

			const film = new THREE.Mesh(MapScene.tunnel(THREE, rectangle, greenhouse).applyMatrix4(lean), held.film);
			// Les surfaces transparentes se trient par la distance de leur centre : une bâche de trente mètres passerait tantôt devant,
			// tantôt derrière l'ombre des paysans qu'elle couvre. Dessinée la dernière, elle la recouvre sous tous les angles
			film.renderOrder = 10;

			const ribs = new THREE.LineSegments(MapScene.arches(THREE, rectangle, greenhouse).applyMatrix4(lean), arches);

			parent.add(film, ribs);
			this.pieces.push(film, ribs);
			held.meshes.push(film);
			held.pieces.push(film, ribs);
			held.rectangle = rectangle;

			// La bâche est transparente et ne s'écrit pas dans la profondeur : l'abri que la perspective fait passer derrière elle s'y
			// lirait avec les cultures qu'il couvre, sans sa doublure
			const lining = new THREE.Mesh(MapSceneField.lining(THREE, film.geometry), this.liningMaterial);
			parent.add(lining);
			this.pieces.push(lining);
			held.pieces.push(lining);

		}

		const cropGroup = new THREE.Group();
		parent.add(cropGroup);

		this.crops = new MapSceneCrops(socle, plan, geometry, cropGroup, gradientMap, gradientMapCrops, wind, soil, soilGreenhouse, spacing, zoneSoil, light, calm);

		this.crewGroup = null;
		this.crew = null;

		if(crew) {
			this.crewGroup = new THREE.Group();
			parent.add(this.crewGroup);
		}

		const decorGroup = new THREE.Group();
		parent.add(decorGroup);

		this.decor = new MapSceneDecor({
			socle, plan, geometry,
			parent: decorGroup,
			gradientMap,
			diameterLabel,
			changed,
			walked: crew ? () => this.crew.reroute(geometry, this.decor.solids(), this.decor.gates()) : () => {}
		});

		// Les paysans se montent après le décor, qu'ils contournent, et retracent leur réseau de marche à chaque geste sur le décor
		if(crew) {
			this.crew = new SceneCrew(socle, plan, geometry, this.crewGroup, gradientMap, this.decor.solids(), this.decor.gates(), MapSceneCrops.random, avatars);
			this.crew.assign(() => MapSceneWork.weeks(plan, this.crops.stage, geometry), {
				load: ({ series, crops }, rank) => this.crops.picked(series, crops, rank),
				rise: bed => grassed.has(bed.plot) ? 0 : MapScene.BED_BASE + MapScene.BED_HEIGHT
			});
		}

	}

	/**
	 * La doublure de la bâche `film`, une géométrie de `MapScene.tunnel()` : ses triangles, chacun tourné vers l'intérieur de
	 * l'abri, si bien que vue du dehors, seule la face du fond est de face (`LINING`). La couverture de `tunnel()` regarde déjà
	 * vers l'intérieur, mais ses deux pignons se tracent dans le même ordre, et l'un des deux regarde vers le dehors : opaque,
	 * il cacherait ce que l'abri couvre. Une couverture n'a qu'une hauteur par point du sol : le dedans d'une face qui penche
	 * est sous elle, celui d'une face verticale se lit au milieu du sol, que les pignons et les pieds droits d'un abri
	 * rectangulaire bordent. Le milieu du sol ne suffit pas aux faces qui penchent : dans une multichapelle large, la face
	 * d'une nef du bord qui descend vers son chéneau a ce milieu au-dessus de son plan.
	 */
	static lining(THREE, film) {

		const position = film.attributes.position;

		film.computeBoundingBox();
		const { min, max } = film.boundingBox;
		const inside = new THREE.Vector3((min.x + max.x) / 2, min.y, (min.z + max.z) / 2);

		const [a, b, c] = [new THREE.Vector3(), new THREE.Vector3(), new THREE.Vector3()];
		const [ab, ac] = [new THREE.Vector3(), new THREE.Vector3()];
		const positions = [];

		for(let vertex = 0; vertex < position.count; vertex += 3) {

			a.fromBufferAttribute(position, vertex);
			b.fromBufferAttribute(position, vertex + 1);
			c.fromBufferAttribute(position, vertex + 2);

			const normal = ab.subVectors(b, a).cross(ac.subVectors(c, a));
			const center = new THREE.Vector3().add(a).add(b).add(c).divideScalar(3);
			const inward = (Math.abs(normal.y) > MapSceneField.UPRIGHT * normal.length()) ? -normal.y : normal.dot(center.sub(inside).negate());
			const turned = (inward < 0) ? [a, c, b] : [a, b, c];

			positions.push(...turned.flatMap(point => [point.x, point.y, point.z]));

		}

		const lining = new THREE.BufferGeometry();
		lining.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));

		return lining;

	}

	/**
	 * De combien le sol passe au-dessus du plan où se penche un abri, au plus, sur son rectangle parcouru au pas de la grille du
	 * relief : zéro sur un sol plat ou sans relief.
	 */
	static above(THREE, geometry, rectangle, lean) {

		if(geometry.relief === null) {
			return 0;
		}

		const e = lean.elements;
		const point = new THREE.Vector3();
		const steps = [rectangle.length, rectangle.width].map(size => Math.max(1, Math.ceil(size / MapSceneRelief.STEP)));
		let above = 0;

		for(let i = 0; i <= steps[0]; i++) {
			for(let j = 0; j <= steps[1]; j++) {

				const p = ScenePlanGeometry.add(rectangle.origin, ScenePlanGeometry.add(ScenePlanGeometry.mul(rectangle.u, rectangle.length * i / steps[0]), ScenePlanGeometry.mul(rectangle.w, rectangle.width * j / steps[1])));

				// La hauteur du plan penché sous ce point, la matrice étant posée au milieu de l'abri
				point.set(p.x - e[12], 0, -p.n - e[14]).applyMatrix4(lean);
				above = Math.max(above, geometry.height(p.x, p.n) - point.y);

			}
		}

		return above;

	}

	// Le décor par défaut, face à l'œil d'ouverture du plan
	byDefault(plan) {
		this.decor.byDefault(plan, MapSceneField.EYE);
	}

	/**
	 * Le sol de la parcelle `zone`, null pour celui de la structure : la plage de chacune de ses planches se réécrit dans la terre
	 * fusionnée, sans maillage neuf, et les cultures le reprennent pour leurs bandes et leurs buttes.
	 */
	paintSoil(zone, soil) {

		this.soils.set(zone, soil);

		const tone = MapScene.soilTone(this.THREE, soil);
		const touched = new Set();

		for(const bed of this.geometry.beds) {

			const slab = this.slabs.get(bed.id) ?? null;

			if(bed.zone !== zone || slab === null) {
				continue;
			}

			const attribute = slab.mesh.geometry.attributes.bedSoil;

			for(let i = slab.start; i < slab.start + slab.count; i++) {
				attribute.setXYZW(i, ...tone);
			}

			touched.add(attribute);

		}

		touched.forEach(attribute => {
			attribute.needsUpdate = true;
		});

		this.crops.paintSoil(zone, soil);

	}

	dispose() {

		this.crops.dispose();
		this.decor.dispose();

		if(this.crew !== null) {
			this.crew.dispose();
		}

		this.pieces.forEach(piece => piece.geometry.dispose());
		this.liningMaterial.dispose();

	}

}

/**
 * La lumière et les teintes du pré au fil de l'année, reprises de la scène de la comptabilité pour que les deux scènes vivent la
 * même saison. Une table se lit sur le mois de scène, de 0 au 1er janvier à 12
 * au 31 décembre, en [mois, valeur], valeur étant un nombre ou une couleur, adoucie d'une clé à l'autre, et ne se lit pas au-delà
 * de MONTH_MAX. La scène n'a pas d'heure : le soleil est celui de midi.
 */
class MapSceneSeason {

	// Un hiver ne garde qu'un tiers de l'écart qui sépare la teinte pâle de celle de mars : ternie en entier puis aux deux tiers, la
	// scène de la comptabilité paraissait éteinte
	static WINTER_LIVELINESS = 2 / 3;

	// La verte tendre, sur laquelle la table de saison est réglée : une autre herbe garde son rapport à celle-ci (`setGrass()`)
	static SUMMER_GRASS = MapScene.GRASSES.tender.color;

	// Le mois de scène du 1er novembre, au-delà duquel les tables ne se lisent plus : la lumière de fin octobre se garde jusqu'à
	// fin décembre, sans aller plus loin dans le changement de teinte (décidé le 2026-10-13), pendant que les arbres, les haies et
	// les cultures finissent leur année
	static MONTH_MAX = 10;

	// Les jours que met l'hiver des tables à arriver après le 1er janvier, en partant du plafond : lu d'un coup, il faisait sauter le
	// pré du 31 décembre au 1er janvier. Neuf jours gardent le creux de l'hiver et tiennent chaque pas d'un jour à trois niveaux de
	// couleur au plus, le soleil compris, qui en fait quatre en une semaine. En mois de scène, janvier comptant 31 jours
	static WINTER_ARRIVAL = 9;
	static WINTER_ARRIVAL_MONTH = MapSceneSeason.WINTER_ARRIVAL / 31;

	constructor(THREE) {

		this.THREE = THREE;

		const winter = (pale, march) => new THREE.Color(pale).lerp(new THREE.Color(march), MapSceneSeason.WINTER_LIVELINESS);
		const rgb = keys => keys.map(([m, color]) => [m, (typeof color === 'string' ? new THREE.Color(color) : color).toArray()]);

		this.grass = rgb([[0, winter('#a8c498', '#a8cf82')], [2, '#a8cf82'], [3.6, '#97cf6d'], [6, '#8fbf72'], [8, '#93c474'], [9.6, '#9bca7a'], [11, '#a6c98e'], [12, winter('#a8c498', '#a8cf82')]]);
		this.sky = rgb([[0, '#dde6ee'], [2.5, '#cfe8f5'], [6, '#bfe2f6'], [8.6, '#cfe3ee'], [9.8, '#dfe6e6'], [10.8, '#dde3e8'], [12, '#dde6ee']]);
		this.sun = rgb([[0, winter('#eef2ff', '#fff1d6')], [3, '#fff1d6'], [7, '#fff0c8'], [9.6, '#ffecd0'], [11, '#f3ead8'], [12, winter('#eef2ff', '#fff1d6')]]);
		// Le chemin du décor posé, qui pâlit l'hiver
		this.path = rgb([[0, winter('#ddd4bc', '#dccfae')], [2.4, '#dccfae'], [10.6, '#dccfae'], [11.4, winter('#ddd4bc', '#dccfae')], [12, winter('#ddd4bc', '#dccfae')]]);
		this.force = [[0, 1.55], [3, 2], [6.5, 2.25], [9.5, 1.9], [12, 1.55]];

		// Le soleil se pose à 150 fois cette valeur de haut, à 118 m de sa cible sur le sol, soit une hauteur de 38° au 1er janvier
		// et de 56° au 1er juillet. Le minimum reste au-dessus des 30° où la rampe toon fait perdre un palier au sol plat
		this.height = [[0, .62], [6, 1.15], [12, .62]];

		this.summer = new THREE.Color(MapSceneSeason.SUMMER_GRASS);
		this.setGrass({ color: MapSceneSeason.SUMMER_GRASS, seasonless: false });

	}

	/**
	 * Une autre herbe que la verte tendre garde, saison par saison, son rapport à celle-ci ; une herbe hors saison garde sa couleur.
	 */
	setGrass({ color, seasonless }) {

		const grass = new this.THREE.Color(color);

		this.fixed = seasonless ? grass.toArray() : null;
		this.grassTint = [grass.r / this.summer.r, grass.g / this.summer.g, grass.b / this.summer.b];

	}

	key(keys, m) {

		let i = 0;

		while(i < keys.length - 2 && m >= keys[i + 1][0]) {
			i++;
		}

		const [m0, a] = keys[i];
		const [m1, b] = keys[i + 1];
		const k = MapScene.smooth(0, 1, (m - m0) / (m1 - m0));

		if(typeof a === 'number') {
			return a + (b - a) * k;
		}

		return a.map((x, j) => x + (b[j] - x) * k);

	}

	at(date) {

		const year = Number(date.slice(0, 4));
		const month = Number(date.slice(5, 7)) - 1;
		const m = Math.min(MapSceneSeason.MONTH_MAX, month + (Number(date.slice(8, 10)) - 1) / new Date(Date.UTC(year, month + 1, 0)).getUTCDate());

		let light = this.read(m);

		// Le 1er janvier reprend la lumière du 31 décembre, celle du plafond, et rejoint les tables en WINTER_ARRIVAL jours
		if(m < MapSceneSeason.WINTER_ARRIVAL_MONTH) {

			const plateau = this.read(MapSceneSeason.MONTH_MAX);
			const k = MapScene.smooth(0, MapSceneSeason.WINTER_ARRIVAL_MONTH, m);

			light = Object.fromEntries(Object.entries(plateau).map(([name, a]) => {
				const b = light[name];
				return [name, (typeof a === 'number') ? a + (b - a) * k : a.map((x, j) => x + (b[j] - x) * k)];
			}));

		}

		const { height, ...rest } = light;

		return { ...rest, offset: new this.THREE.Vector3(-95, 150 * height, 70) };

	}

	/**
	 * Les tables lues au mois de scène `m`, la hauteur du soleil en facteur.
	 */
	read(m) {

		// L'appoint du ciel gagne 0,35 l'hiver : entier jusqu'au 13 février, ce gain retombe jusqu'au 19 mars. Son retour, du 28
		// novembre au 22 décembre, est au-delà du plafond
		const winterFill = (m < 6) ? 1 - MapScene.smooth(1.4, 2.6, m) : MapScene.smooth(10.9, 11.7, m);

		return {
			grass: this.fixed ?? this.key(this.grass, m).map((x, j) => x * this.grassTint[j]),
			sky: this.key(this.sky, m),
			sun: this.key(this.sun, m),
			force: this.key(this.force, m),
			// 1,25 le reste de l'année, celui de la scène de la comptabilité en plein jour
			fill: 1.25 + .35 * winterFill,
			height: this.key(this.height, m),
			path: this.key(this.path, m)
		};

	}

}

/**
 * La saison de la scène du plan, « Plan clair » (choisi le 2026-10-24) : un ciel blanc, un soleil plus haut, et un pré pâle. Le
 * bourg garde les tables de `MapSceneSeason`, qu'il lit telles quelles.
 *
 * Toutes les herbes du plan sont de la même famille claire : la verte tendre, la pâle, la vive et la lumineuse ont leur table, une
 * herbe hors saison sa couleur, et la sèche la table partagée éclaircie de LIGHTEN vers le blanc, le traitement qui donne la table
 * de la verte tendre.
 */
class MapScenePlanSeason extends MapSceneSeason {

	// La part de blanc mêlée à la table partagée, en sRGB : le cran qui suit le dosage 3 de 40 % dans la série de la planche (70,
	// 55, 40 %), pour un vert un peu plus soutenu (demandé le 2026-10-24)
	static LIGHTEN = .25;

	// Le mois de scène du 1er juillet, l'été que montre la vignette d'une herbe dans le décor (`grassColor()`)
	static SUMMER = 6;

	// Les herbes qui ont leur table dans le plan, mois par mois, et la teinte pâle de leur hiver, comme `MapSceneSeason`. La verte
	// tendre est la table partagée éclaircie de LIGHTEN, écrite valeur par valeur. La verte pâle est le dosage 2 de la planche, la
	// table partagée éclaircie de 55 %. La vive et la lumineuse sont la verte tendre plus claire et plus saturée, clé par clé, en
	// Lab : clarté +3 et chroma ×1,45 pour la vive, clarté +11 et chroma ×1,12 pour la lumineuse. Elles s'écartent ainsi de la
	// tendre, et l'une de l'autre, au-delà du plancher de Season. Toutes gardent la marche des saisons et un hiver vert
	static TABLES = {
		tender: { winter: '#bed3b2', keys: [[2, '#bedba1'], [3.6, '#b1db92'], [6, '#abcf95'], [8, '#aed397'], [9.6, '#b4d79b'], [11, '#bcd7aa']] },
		pale: { winter: '#d8e4d1', keys: [[2, '#d8e9c7'], [3.6, '#d0e9bd'], [6, '#cde2c0'], [8, '#cee4c0'], [9.6, '#d2e7c3'], [11, '#d7e7cc']] },
		lush: { winter: '#bfdeae', keys: [[2, '#bce792'], [3.6, '#a9e97d'], [6, '#a6dc87'], [8, '#a8e088'], [9.6, '#afe48c'], [11, '#bbe3a1']] },
		grazed: { winter: '#dbf3cd', keys: [[2, '#dafcb9'], [3.6, '#ccfca8'], [6, '#c6efad'], [8, '#c9f4ae'], [9.6, '#cff8b3'], [11, '#d8f7c4']] }
	};

	// Un ciel blanc, à peine plus bleu l'été, qui reste en retrait derrière le pré pâle (« Plan clair », choisi le 2026-10-24)
	static SKY = [[0, '#f5f7f6'], [6, '#f0f6fa'], [12, '#f5f7f6']];

	constructor(THREE) {

		super(THREE);

		const color = value => new THREE.Color(value).toArray();

		this.tables = Object.fromEntries(Object.entries(MapScenePlanSeason.TABLES).map(([grass, { winter, keys }]) => {
			const pale = new THREE.Color(winter).lerp(new THREE.Color(keys[0][1]), MapSceneSeason.WINTER_LIVELINESS).toArray();
			return [grass, [[0, pale], ...keys.map(([m, value]) => [m, color(value)]), [12, pale]]];
		}));

		this.sky = MapScenePlanSeason.SKY.map(([m, value]) => [m, color(value)]);

		// Le soleil se pose à 49° au 1er janvier et à 64° au 1er juillet, au lieu de 38 et 56 : des ombres courtes, qui ne couvrent
		// plus la planche voisine
		this.height = [[0, 0.9], [6, 1.6], [12, 0.9]];

		this.useGrass('tender');

	}

	/**
	 * Une teinte `#rrggbb` éclaircie de LIGHTEN vers le blanc, canal par canal. Le pré et la vignette passent tous deux par ici,
	 * sans quoi la vignette d'une herbe montrerait une autre teinte que le plan.
	 */
	static lighten(color) {

		return '#'+ [1, 3, 5].map(i => {
			const channel = parseInt(color.slice(i, i + 2), 16);
			return Math.round(channel + (255 - channel) * MapScenePlanSeason.LIGHTEN).toString(16).padStart(2, '0');
		}).join('');

	}

	/**
	 * La teinte qu'une herbe montre dans le décor, en vignette et sous les clôtures : son 1er juillet dans la scène du plan.
	 */
	static grassColor(grass) {

		const table = MapScenePlanSeason.TABLES[grass];

		if(table !== undefined) {
			return table.keys.find(([m]) => m === MapScenePlanSeason.SUMMER)[1];
		}

		const { color, seasonless } = MapScene.GRASSES[grass];

		return seasonless ? color : MapScenePlanSeason.lighten(color);

	}

	/**
	 * L'herbe du plan, par son nom : `setGrass()` reçoit une couleur, celle que le constructeur de `MapSceneSeason` lui passe
	 * avant que le plan ait posé ses tables, et ne saurait donc pas laquelle des herbes il peint.
	 */
	useGrass(grass) {

		this.setGrass(MapScene.GRASSES[grass]);
		this.grassName = grass;

	}

	/**
	 * Les tables lues au mois `m`, l'herbe de la structure en `grass` et chacune des herbes en `grass.<herbe>`, que les parcelles
	 * prennent : toutes sont lues, aucune parcelle n'a donc à prévenir la saison de celle qu'elle choisit.
	 */
	read(m) {

		const light = super.read(m);

		light.grass = this.grassAt(this.grassName, m);

		for(const grass of Object.keys(MapScene.GRASSES)) {
			light['grass.'+ grass] = this.grassAt(grass, m);
		}

		return light;

	}

	/**
	 * Une herbe au mois `m` : sa table quand elle en a une, sa couleur quand elle est hors saison, sinon la table partagée teinte
	 * comme `setGrass()` la teint puis éclaircie. Elle se lit de son seul nom, jamais de l'herbe de la structure que `setGrass()` a
	 * retenue, pour qu'une parcelle ne prenne pas la saison de la structure.
	 */
	grassAt(grass, m) {

		const table = this.tables[grass];

		if(table !== undefined) {
			return this.key(table, m);
		}

		const THREE = this.THREE;
		const color = new THREE.Color(MapScene.GRASSES[grass].color);

		if(MapScene.GRASSES[grass].seasonless) {
			return color.toArray();
		}

		const tint = [color.r / this.summer.r, color.g / this.summer.g, color.b / this.summer.b];
		const shared = '#'+ new THREE.Color().setRGB(...this.key(this.grass, m).map((x, j) => x * tint[j])).getHexString();

		return new THREE.Color(MapScenePlanSeason.lighten(shared)).toArray();

	}

}

/**
 * Les cultures en place à une date : les plants de chaque série qui a un modèle, en une instance par
 * espèce, et le nom couché sur la planche de celle qui n'en a pas. Une série sans calendrier n'est
 * jamais posée, ni plants ni nom (arbitrage du 10/10).
 */
class MapSceneCrops {

	// Grossissement des plants, pour qu'une planche se lise à la vue d'ensemble
	static SCALE = 2.5;

	// Écart sur le rang, en fraction de l'emprise
	static DENSITY = 1.25;

	// Écart minimal entre deux pieds, en mètres
	static MIN_PITCH = .4;

	// Ce qu'une série laisse libre au bout de sa longueur, en mètres
	static INSET = .2;

	// Plus grande dimension qu'un jeune plant garde pour rester reconnaissable, en mètres
	static YOUNG_LEGIBLE = .56;

	// Une série qui tient un jardin sans planche y prend la taille d'une planche de 1 m, et les séries du jardin s'y partagent
	// 150 pieds au plus
	static WHOLE = { bed: 1, plants: 150 };

	// La longueur d'une bande de jardin entier se cherche par moitiés jusqu'au centimètre
	static BAND_PRECISION = .01;

	// Ce qui sépare les tirages de deux cultures associées sur une même place : la première garde ceux d'une culture seule
	static CROP_SEED = 1000003;

	// La valeur de `Series::PERENNIAL`, que la scène reçoit dans `series.cycle`
	static PERENNIAL = 'perennial';

	// Le nom d'une culture sans modèle couvre les sept dixièmes de la largeur de sa planche
	static NAME_FILL = .7;

	// Pendant la lecture, une série entre sur sa planche en quelques jours au lieu de paraitre d'un coup
	static PRESENCE_IN = 5;

	// La levée d'un semis, du quatrième au vingt-quatrième jour : de .15 à sa taille de jeune plant
	static EMERGENCE = [4, 24];

	// Le coin le plus vivant du jour réunit les planches cultivées d'une même zone à moins de 30 m l'une de l'autre
	static LIVELY_REACH = 30;

	// La patate douce ne se reconnait à rien d'autre que ses tubercules, sous des lianes semblables à toute autre courante. Ils
	// sortent à demi de terre le dernier mois avant la récolte, quand ils grossissent assez pour fendre la butte, puis entiers
	// pendant la récolte. Un fruit à sa taille vraie fait deux pixels en vue de structure : il est grossi comme au prototype.
	// Enfoncé de la hauteur de son centre une fois grossi, le tubercule couché laisse la moitié de son épaisseur hors de terre
	static TUBER = 'patate-douce';
	static TUBER_LEAD = 28;
	static TUBER_SINK = .036;
	static FRUIT_GROW = 1.7;

	// Le fruit se noue quand la série a fait FRUIT_SET de sa course vers la première récolte, au quart de sa taille, et grossit
	// jusqu'à sa taille pleine le jour de la première récolte. Par seizièmes : la pose des fruits ne se refait que lorsque la
	// taille change, et la lecture de l'année la referait chaque jour pour chaque série en croissance
	static FRUIT_SET = .6;
	static FRUIT_YOUNG = .25;
	static FRUIT_STEPS = 16;

	// Un fruit qui a un vert (`UNRIPE`, `fruit.js`) le garde jusqu'à FRUIT_TURN de sa taille pleine, puis vire et a toute sa couleur à
	// FRUIT_RIPE, un pas avant la récolte. Tous ceux d'une culture virent ensemble. Rien ne dit quand murit une culture sans récolte
	// prévue ni saisie : ses fruits se nouent déjà mûrs
	static FRUIT_TURN = .8;
	static FRUIT_RIPE = 15 / 16;

	// Pendant la récolte d'une espèce récoltée entière, ses pieds sortent au fil des récoltes : il en reste un dixième à la fin
	static PULLED = .9;

	// Les variantes d'un modèle du socle, rangées sous le slug de l'espèce suivi de leur suffixe : le bois d'un ligneux sans ses
	// feuilles, son feuillage seul, le pied qui porte ses fruits, ces fruits seuls et le pied dont on a prélevé une part
	static BARE = '+nu';
	static FOLIAGE = '+feuilles';
	static DRESSED = '+fruits';
	static FRUITS_ONLY = '+fruits+seuls';
	static PICKED = '+cueilli';

	// Un ligneux suit l'année des arbres du décor (`MapSceneDecor`), si bien qu'un fruitier de série et son voisin du décor
	// roussissent et se dépouillent ensemble : son feuillage pousse en LEAF_DAYS jours à partir de la mi-mars (jour 74), roussit à
	// partir du 1er octobre et tombe à partir du 21. Chaque pied prend le retard d'un arbre, de zéro à LEAF_LATE_DAYS - 1 jours. Une
	// espèce de FLOWERING ou de LEAFING a son printemps à elle, que l'arbre du décor voisin ne suit pas
	static LEAF_ON = 74;
	static LEAF_DAYS = 12;

	// Le printemps des fruitiers qui se couvrent de fleurs, une espèce par ligne. Au jour `from` de l'année, compté depuis 0, le premier
	// pied s'ouvre, et il fleurit `days` jours. `leaf` est le jour où sa première feuille pousse ; sans lui, il fleurit sur le bois nu,
	// et ses feuilles sont là quand la fleur passe. `tones` et `share` sont les tons de la fleur, comme `crop.models()` les prend.
	// Ces dates valent pour une plaine vers 45 à 47° N, une année moyenne : elles se tiennent au milieu des floraisons que relèvent
	// l'Observatoire des saisons et les bulletins de santé du végétal, qu'une année ou une région décale d'une à deux semaines.
	// Les autres ligneux n'y sont pas : leur fleur ne se voit pas à la distance du plan, le sureau et le noisetier portent la leur dans
	// leur module, et celle du cognassier ne fait que piqueter un feuillage déjà fait. Les dates de l'amande, de l'amélanche,
	// de l'aubépine et de la grenade sont des estimations : l'Observatoire des saisons relève la première de janvier à la fin mars, sans
	// moyenne. La grenade fleurit par petites touches sur ses feuilles : un ton nul laisse son vert à ce qu'il peindrait, et le rouge ne
	// prend que ses bourgeons
	static FLOWERING = {
		amande: { from: 48, days: 24, tones: ['#f6d3de', '#fdf3f7'], share: .35 },
		abricot: { from: 60, days: 24, tones: ['#f7dbe3', '#fdf8fb'], share: .35 },
		peche: { from: 67, days: 24, tones: ['#d9608f', '#ee8fb4', '#f8bcd2'] },
		prune: { from: 81, days: 17, tones: ['#dde4b8', '#fdfbff'], share: .35 },
		mirabelle: { from: 88, days: 17, tones: ['#dde4b8', '#fdfbfa'], share: .35 },
		cerise: { from: 88, days: 17, tones: ['#f8dfe8', '#fdf7fb'] },
		poire: { from: 88, days: 17, leaf: 88, tones: ['#dde4b8', '#fdfcff'], share: .35 },
		amelanchier: { from: 97, days: 14, tones: ['#eef0dc', '#fdfdfb'], share: .35 },
		pomme: { from: 102, days: 17, leaf: 90, tones: ['#e4e8cb', '#f7dfe7', '#fdf4f8'] },
		aubepine: { from: 122, days: 24, leaf: 90, tones: ['#dde4b8', '#fdfbf8'], share: .35 },
		grenade: { from: 156, days: 35, leaf: 104, tones: [null, null, '#e2401f'] }
	};

	// Le jour où pousse la première feuille d'un ligneux sans fleur, compté depuis 0, quand il s'écarte nettement de LEAF_ON : même plaine,
	// même année moyenne et mêmes sources que FLOWERING, à trois exceptions près. Les bulletins du kiwi viennent de vergers plus au sud, vers
	// 44° N, d'où quelques jours de plus. Le figuier n'a que des guides de culture, qui le font débourrer en avril. Le noisetier n'a que
	// la fourchette du Centre de recherches sur les écosystèmes d'altitude, de la mi-mars à la fin mai jusqu'à 1 800 m : le 1er avril
	// est une estimation. Les autres gardent LEAF_ON : le cassis fait ses feuilles une semaine plus tard, le sureau sort les premières dès la
	// fin février mais n'en a la moitié que fin mars, comme au plan, et la framboise, la groseille, la caseille, la mure, la myrtille et
	// le coing n'ont pas de relevé. Le houblon, le kaki, la pistache, la verveine citronnée et le jujube, dernier à
	// verdir, n'en ont pas non plus : leurs jours sont des estimations
	static LEAFING = {
		kiwi: 90,
		vigne: 104,
		figue: 104,
		noisette: 90,
		noix: 109,
		kaki: 104,
		houblon: 104,
		pistache: 104,
		'verveine-citronnee': 104,
		jujube: 125
	};

	// Un houppier s'ouvre en FLOWER_OPEN jours et défleurit pendant les FLOWER_FADE derniers. Feuillu avant sa fleur, il est en bouton :
	// FLOWER_BUD n'ouvre encore aucun morceau et lui donne le vert de sa jeune feuille
	static FLOWER_OPEN = 5;
	static FLOWER_FADE = 6;
	static FLOWER_BUD = .01;

	// Les ligneux dont les fruits restent au bout des rameaux, feuilles tombées : la récolte ne leur garde aucun feuillage
	static FRUITS_ON_BARE = new Set(['kaki']);

	// Un pied à qui il reste moins de la moitié de ses feuilles, en surface, ne porte plus de fruits, qui pendraient autour du bois nu.
	// Une récolte en cours ou à venir dans l'année la lui garde, et il perd ce reste en LEAF_KEPT_DAYS jours quand elle finit. Le
	// feuillage se règle par la taille de ses touffes, qui est la racine de la part de surface gardée
	static LEAF_KEPT = Math.SQRT1_2;
	static LEAF_KEPT_DAYS = 10;

	// Le feuillage d'automne roussit, par huitièmes, jusqu'aux sept dixièmes de cette teinte
	static LEAF_RUST = '#c98a2b';

	// Ce qu'un pied sous abri ajoute à la force de sa teinte (`crop.material()`)
	static SHELTERED = 2;

	/**
	 * `spacing` écarte les pieds sur le rang (`crop.layout()`) : le plan les pose à 1, une scène qui montre une structure en petit
	 * les écarte pour tenir ses triangles. `soil` et `soilGreenhouse` sont les matériaux de la terre des planches, à l'air et sous abri,
	 * que la terre d'un jardin entier reprend. `zoneSoil` est celui de `MapSceneField`. `light` prend la variante légère de chaque
	 * modèle et de chaque forme de fruit qui en a une (`crop.models()`, `fruit.shapes()`) : le plan les pose pleins, et
	 * `MapSceneDetail` allège ce qui passe son plafond ; une scène qui s'en passe les prend légers avant d'écarter ses pieds. `gradientMapCrops` ombre les pieds, le
	 * feuillage des ligneux et les fruits posés, `gradientMap` la butte, qui est la terre de sa planche. `calm` est celui de
	 * `MapSceneField`.
	 */
	constructor(socle, plan, geometry, parent, gradientMap, gradientMapCrops, wind, soil, soilGreenhouse, spacing, zoneSoil, light, calm = null) {

		const { THREE, addons } = socle;

		this.THREE = THREE;
		this.addons = addons;
		this.soil = { open: soil, greenhouse: soilGreenhouse };
		this.soils = MapScene.zoneSoils(plan, zoneSoil);
		this.parent = parent;
		this.spacing = spacing;
		this.crop = socle.crop;
		this.stage = socle.stage;
		this.woody = socle.species.woody;
		this.geometry = geometry;

		// L'année lue n'est pas la vie entière d'une série : celle qui est déjà là la première semaine n'entre pas pendant la lecture
		this.first = MapScene.addDays(this.stage.monday(plan.season, 1), 7);

		this.material = this.crop.material({ gradientMap: gradientMapCrops, wind, sway: MapScene.WIND_SWAY, calm });
		this.leafMaterial = this.crop.material({ gradientMap: gradientMapCrops, wind, sway: MapScene.WIND_SWAY, leaves: true, calm });

		this.fruit = socle.fruit;
		this.fruitShapes = this.fruit.shapes({ light });
		this.fruitMaterial = this.fruit.material({ gradientMap: gradientMapCrops });
		this.fruitPools = new Map();
		this.fruitKey = null;

		// Une butte est la terre de sa planche relevée : son matériau tient la couleur même de la terre, que setTerrain() change en
		// place, sans quoi elle se lirait comme une bande rapportée dès que la terre change de ton
		this.ridgeGeometry = this.crop.ridgeGeometry();
		this.ridgeMaterial = new THREE.MeshToonMaterial({ gradientMap, vertexColors: true });
		this.ridgeMaterial.color = soil.color;
		this.ridgePool = null;

		// Une butte sous abri prend l'ombre de la terre sous abri
		this.ridgeOpen = new THREE.Color('#ffffff');
		this.ridgeShade = new THREE.Color('#ffffff').multiplyScalar(MapScene.GREENHOUSE_SHADE);

		this.calm = calm;

		this.leafRust = new THREE.Color(MapSceneCrops.LEAF_RUST);
		this.leafTints = new Map();

		const tasks = SeriesSheet.group(plan.tasks, plan.columns.tasks);
		const harvests = SeriesSheet.group(plan.harvests, plan.columns.harvests);
		const actions = new Map(plan.actions.map(action => [action.id, action.fqn]));

		const entries = new Map();
		this.series = new Map();

		// Les cultures des séries sans dates, que la scène ne dessine pas et qu'une intervention peut récolter (`picked()`)
		this.undated = new Map();

		for(const series of plan.series) {

			// Une butternut porte le fqn de la courge, une batavia celui de la laitue : la sorte que le serveur a lue dans les tags de
			// leurs variétés (`kind`) passe avant
			const entryOf = cultivation => socle.species.get(cultivation.kind ?? cultivation.fqn, cultivation.plant);

			// La liste des cultures nomme une culture que la scène sait dessiner, quand la série en a une
			const cultivation = series.cultivations.find(cultivation => entryOf(cultivation) !== null) ?? series.cultivations[0] ?? null;
			const seriesTasks = tasks.get(series.id) ?? [];
			const seriesHarvests = harvests.get(series.id) ?? [];

			const timeline = SeriesSheet.timeline(this.stage, series, seriesTasks, seriesHarvests, actions);

			if(timeline === null) {

				this.undated.set(series.id, (cultivation === null ? [null] : series.cultivations).map(cultivation => ({
					id: cultivation?.id ?? null,
					color: cultivation?.color ?? '#888888',
					entry: (cultivation === null) ? null : entryOf(cultivation)
				})));

				continue;

			}

			// Des cultures associées ont chacune leur calendrier, celui de leurs récoltes et de leurs interventions, et des interventions que
			// la série porte sans nommer de culture. Elles se rangent par identifiant : elles arrivent par semaine de départ, et en déplacer
			// une changerait les plantes de place
			const associated = (series.cultivations.length > 1);
			const crops = (cultivation === null ? [null] : [...series.cultivations].sort((a, b) => a.id - b.id)).map(cultivation => {

				const entry = (cultivation === null) ? null : entryOf(cultivation);
				const cropHarvests = associated ? seriesHarvests.filter(harvest => harvest.cultivation === cultivation.id) : seriesHarvests;

				if(entry !== null) {
					entries.set(entry.slug, entry);
				}

				return {
					id: cultivation?.id ?? null,
					status: series.status,
					color: cultivation?.color ?? '#888888',
					entry,
					spring: (entry === null) ? null : MapSceneCrops.spring(entry),
					timeline: associated ? SeriesSheet.timeline(this.stage, { ...series, cultivations: [cultivation] }, seriesTasks.filter(task => task.cultivation === null || task.cultivation === cultivation.id), cropHarvests, actions) : timeline,
					harvests: cropHarvests,
					// Une espèce récoltée entière laisse sa place nue après sa dernière récolte. Une série pérenne garde les annuelles qui y
					// sont associées d'une saison à l'autre : elles suivent le cycle de leur espèce
					pulled: (entry !== null && socle.fruit.harvestedWhole(entry, associated ? cultivation.plantCycle : series.cycle))
				};

			});

			this.series.set(series.id, {
				id: series.id,
				status: series.status,
				// Une série sans culture porte son propre nom, que le visiteur ne reçoit pas : sans nom, elle ne s'écrit pas sur sa planche
				// et n'entre pas dans la liste des cultures (render())
				plant: cultivation?.plant ?? series.name,
				color: cultivation?.color ?? '#888888',
				timeline,
				crops,
				// Celles que la scène sait dessiner : les autres ne tiennent pas de place sur la planche
				modelled: crops.filter(({ entry }) => entry !== null)
			});

		}

		this.models = this.crop.models(socle.baked, [...entries.values()], { light, flowers: MapSceneCrops.FLOWERING });

		this.variants = MapSceneCrops.variants(this.models);

		// Une planche qui couvre son jardin ne porte ses cultures que si aucune autre planche de ce jardin n'est dessinée
		const beds = new Map(geometry.beds.map(bed => [bed.id, bed]));
		const plotsWithBeds = new Set(geometry.beds.map(bed => bed.plot));
		const plans = new Map(plan.beds.map(bed => [bed.id, bed]));
		const grassed = MapSceneCrops.grassed(plan);

		this.beds = new Map();

		for(const place of plan.places) {

			if(this.series.has(place.series) === false) {
				continue;
			}

			if(this.beds.has(place.bed) === false) {

				const bed = plans.get(place.bed);
				const rectangle = beds.get(place.bed) ?? null;
				const whole = (rectangle === null && bed !== undefined && plotsWithBeds.has(bed.plot) === false) ? (geometry.plots.get(bed.plot) ?? null) : null;

				if(rectangle === null && whole === null) {
					continue;
				}

				this.beds.set(place.bed, { id: place.bed, zone: rectangle?.zone ?? whole.plot.zone, rectangle: rectangle ?? whole.rectangle, whole, grass: grassed.has(bed?.plot ?? rectangle.plot), places: [] });

			}

			this.beds.get(place.bed).places.push(place);

		}

		// Les bandes d'un jardin entier se calculent une fois pour la saison : une place y garde la sienne d'un bout à l'autre
		for(const bed of this.beds.values()) {
			bed.bands = (bed.whole === null) ? null : MapSceneCrops.bands(bed.rectangle, bed.whole.points, bed.places.map(place => ({
				id: place.id,
				area: place.area,
				start: this.series.get(place.series).timeline.real.start,
				end: this.series.get(place.series).timeline.real.end,
				closed: this.series.get(place.series).status === 'closed'
			})));
		}

		// La terre des bandes debout, un maillage par terre refait quand elles changent
		this.soilMeshes = [];
		this.soilKey = null;
		this.soilShown = new Map();

		this.pools = new Map();

		// Les tableaux se remplissent par leur compteur et se gardent d'un jour à l'autre : les refaire à chaque jour de la lecture prenait la
		// moitié de la pose sur une grande structure
		this.rows = new Map();
		this.names = [];
		this.textures = new Map();

		// Les planches réduites en ruines (MapSceneRuins) ne portent plus rien jusqu'au rechargement, lecture comprise
		this.ruined = new Set();
		this.blooms = new Map();

		// Les cultures que la dernière pose montre en récolte : ce qui déborde de la brouette (`MapSceneAntics`)
		this.harvest = new Set();
		this.nameGeometry = new THREE.PlaneGeometry(1, 1).rotateX(-Math.PI / 2);

		this.matrix = new THREE.Matrix4();
		this.position = new THREE.Vector3();
		this.turn = new THREE.Quaternion();
		this.scale = new THREE.Vector3();
		this.up = new THREE.Vector3(0, 1, 0);
		this.view = new THREE.Vector3();

	}

	/**
	 * Les formes d'un pied que la scène pose, par clé de maillage : le slug de l'espèce et le suffixe de la forme.
	 */
	static variants(models) {

		const found = new Map();

		for(const [slug, model] of models) {

			const variants = [
				[slug, model],
				[slug + MapSceneCrops.BARE, model.bare],
				[slug + MapSceneCrops.FOLIAGE, model.leaves],
				[slug + MapSceneCrops.PICKED, model.picked],
				[slug + MapSceneCrops.DRESSED, model.dressed],
				[slug + MapSceneCrops.FRUITS_ONLY, (model.dressed === null) ? null : model.dressed.fruits]
			];

			for(const [key, variant] of variants) {
				if(variant !== null) {
					found.set(key, variant);
				}
			}

		}

		return found;

	}

	static random(seed) {

		let a = seed >>> 0;

		return () => {
			a = (a + 0x6D2B79F5) >>> 0;
			let t = Math.imul(a ^ (a >>> 15), 1 | a);
			t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
			return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
		};

	}

	/**
	 * Pose les cultures en place à la date, avec la terre des bandes d'un jardin entier, et rend avec sa couleur chaque espèce
	 * montrée dans la zone choisie, ou dans toute la structure sans zone. Rend aussi l'emprise de chaque série de l'espèce choisie,
	 * sa portion de planche ou sa bande de jardin, pour le liseré et ce qui se cadre, dans toutes les zones, puisque le liseré les
	 * cerne toutes. La série
	 * `selected`, choisie d'un clic, se cerne de même, et `marker` est le centre de sa première portion. `spans` dit pour chaque
	 * planche quelle série tient quelle longueur, ce que lit le clic sur la scène, et `segments` chaque portion debout, d'où part
	 * l'éclat d'une série qui sort pendant la lecture.
	 */
	render(date, zone, species, playing, selected = null) {

		const instances = new Map();
		const fruits = [];
		const fruitKeys = [];
		const ridges = [];
		const shown = new Map();

		// Pendant la lecture, les fruits d'une série sont ceux de son lundi et tiennent la semaine : les retirer le jour de chaque
		// cueillette pour les reposer le lundi les ferait clignoter
		const { year, week } = this.stage.week(date);
		const picking = playing ? this.stage.monday(year, week) : date;
		const chosen = { outline: [], framed: [] };
		const spans = new Map();
		const segments = [];
		const soils = [];
		let marker = null;
		let names = 0;

		this.harvest.clear();

		for(const bed of this.beds.values()) {

			if(this.ruined.has(bed.id)) {
				continue;
			}

			let active = [];

			for(const place of bed.places) {

				const series = this.series.get(place.series);
				const stage = this.stage.at(series.timeline, date, 'real');

				// Une série arrachée en entier garde sa longueur jusqu'à la fin de sa période : sans elle, les séries suivantes
				// de la planche glisseraient vers le début la semaine de la récolte
				if(stage.on) {

					const crops = series.crops
						.map(crop => ({ crop, stage: (crop.timeline === series.timeline) ? stage : this.stage.at(crop.timeline, date, 'real') }))
						.filter(({ crop, stage }) => stage.on && (stage.key === 'over' && crop.pulled) === false);

					active.push({ place, series, crops, drawn: (crops.length > 0) });

				}

			}

			if(active.length === 0) {
				continue;
			}

			const r = bed.rectangle;

			// Quand les séries d'une planche ne tiennent pas bout à bout, une série arrachée cède sa place la première, puis
			// une série clôturée cède la sienne à une série en cours. Un jardin entier ne cède rien : ses bandes tiennent déjà
			// ensemble sur la saison
			const fits = list => bed.whole !== null || list.reduce((sum, { place }) => sum + Math.min(place.length ?? r.length / list.length, r.length), 0) <= r.length + .01;

			if(fits(active) === false) {
				active = active.filter(({ drawn }) => drawn);
			}

			const opened = active.filter(({ series }) => series.status !== 'closed');

			if(opened.length > 0 && opened.length < active.length && fits(active) === false) {
				active = opened;
			}

			active.sort((a, b) => a.series.timeline.real.start.localeCompare(b.series.timeline.real.start));

			// Dans un jardin entier, chaque place debout tient sa bande de la saison, arrachée ou non : sa terre reste jusqu'à la fin de
			// sa période, comme la longueur d'une série arrachée sur une planche. Les pieds du jardin se partagent entre les bandes
			// plantées au prorata de leur surface
			const shares = new Map();

			if(bed.whole !== null) {

				active = active.filter(({ place }) => bed.bands.has(place.id) && (bed.bands.get(place.id).until ?? date) >= date);

				const sown = active.filter(({ series, drawn }) => drawn && series.modelled.length > 0).map(({ place }) => place.id);
				MapSceneCrops.share(sown.map(id => bed.bands.get(id).area)).forEach((plants, i) => shares.set(sown[i], plants));

				// Un jardin de pérennes garde son herbe sous ses plants
				if(bed.grass === false) {
					for(const { place } of active) {
						soils.push({ bed, place, band: bed.bands.get(place.id) });
					}
				}

			}

			const angle = Math.atan2(r.u.n, r.u.x);
			let offset = 0;

			for(const { place, series, crops, drawn } of active) {

				const band = (bed.whole === null) ? null : bed.bands.get(place.id);
				const length = (band === null) ? Math.min(place.length ?? r.length / active.length, r.length) : band.to - band.from;

				if(band !== null) {
					offset = band.from;
				} else if(offset + length > r.length + .01) {
					offset = 0;
				}

				if(drawn) {

					for(const { crop, stage } of crops) {
						if(stage.key === 'harvest') {
							this.harvest.add(crop);
						}
					}

					const middle = (band === null) ? ScenePlanGeometry.add(ScenePlanGeometry.add(r.origin, ScenePlanGeometry.mul(r.u, offset + length / 2)), ScenePlanGeometry.mul(r.w, r.width / 2)) : ScenePlanGeometry.centroid(band.outline);

					MapScene.push(spans, bed.id, { from: offset, to: offset + length, series: series.id });
					segments.push({ key: bed.id +'-'+ series.id, series: series.id, center: middle, angle, length, width: r.width, top: MapScene.BED_BASE + MapScene.BED_HEIGHT });

					if(series.id === selected && marker === null) {
						marker = middle;
					}

					if(series.modelled.length > 0) {

						const plants = (band === null) ? null : shares.get(place.id);
						const turns = (series.modelled.length === 1) ? null : MapSceneCrops.turns(series.modelled.map(({ entry }) => this.layout(entry.slug, bed, length, plants).count), place.id % series.modelled.length);

						// Des cultures associées réunissent leurs hauteurs et leurs perchoirs : ceux de la pose d'avant sortent d'abord
						if(turns !== null) {
							this.blooms.delete(place.id);
						}

						for(const { crop, stage } of crops) {

							if(crop.entry === null) {
								continue;
							}

							const rank = series.modelled.indexOf(crop);

							this.plant({ instances, fruits, fruitKeys, ridges }, place, crop, stage, bed, offset, length, angle, date, picking, playing, plants, (turns === null) ? null : { rank, feet: turns[rank] });

						}

					} else if(bed.whole === null && series.plant !== null) {
						this.name(names++, series, r, offset, length, angle);
					}

					if((series.modelled.length > 0 || (bed.whole === null && series.plant !== null)) && (zone === null || bed.zone === zone)) {
						shown.set(series.plant, series.color);
					}

					// Sans espèce choisie, `species` est null comme la série sans nom du visiteur, qui serait sinon toujours cernée
					if((species !== null && series.plant === species) || series.id === selected) {

						const span = (band === null) ? this.span(r, offset, length) : band.outline;

						chosen.outline.push(span);
						chosen.framed.push(...span);

					}

				}

				offset += length;

			}

		}

		this.soilBands(soils);

		for(const [key, pool] of this.pools) {
			if(instances.has(key) === false) {
				pool.mesh.count = 0;
			}
		}

		for(const [key, { count, matrices, leaves, tints }] of instances) {

			const model = this.variants.get(key);
			const pool = this.crop.pool(this.parent, (model.geometry.attributes.anchor === undefined) ? this.material : this.leafMaterial, model, count, this.pools.get(key) ?? null);

			// Une culture annuelle reçoit l'ombre sans en porter : à l'échelle d'une structure, la sienne est une tache de
			// quelques pixels au pied du plant. Un ligneux garde la sienne, qui se lit de loin
			pool.mesh.castShadow = this.woody(model.species);

			pool.mesh.instanceMatrix.array.set(matrices.subarray(0, count * 16));
			pool.mesh.instanceMatrix.needsUpdate = true;
			pool.mesh.count = count;

			if(pool.leaf !== null) {
				pool.leaf.array.set(leaves.subarray(0, count * 2));
				pool.leaf.needsUpdate = true;
			}

			// Un feuillage a sa teinte, et chaque pied d'une scène qui distingue l'abri le dit par la sienne
			if(pool.leaf !== null || this.calm !== null) {
				pool.tints.array.set(tints.subarray(0, count * 4));
				pool.tints.needsUpdate = true;
			}

			this.pools.set(key, pool);

		}

		this.ridgePool = this.crop.placeRidges(this.parent, this.ridgeMaterial, this.ridgeGeometry, ridges, this.ridgePool);
		this.lean(this.ridgePool.mesh);

		// Tant que les mêmes places portent des fruits de la même taille, les fruits de la veille sont les bons, et la pose, qui
		// reprend chaque fruit de chaque pied, ne se refait pas
		const fruitKey = fruitKeys.join(' ');

		if(fruitKey !== this.fruitKey) {

			this.fruit.place(this.parent, this.fruitMaterial, this.fruitShapes, fruits, this.fruitPools, MapSceneCrops.random, { grow: MapSceneCrops.FRUIT_GROW, models: this.models });
			this.fruitKey = fruitKey;

			// Sans ombre, comme le plant qui les porte
			for(const { mesh } of this.fruitPools.values()) {
				mesh.castShadow = false;
				this.lean(mesh);
			}

		}

		for(let i = names; i < this.names.length; i++) {
			this.names[i].visible = false;
		}

		return { shown, chosen, spans, segments, marker };

	}

	/**
	 * Le socle pose les buttes et les fruits à plat, comme pour le bourg : sur le relief, chaque instance se penche ensuite sur la
	 * pente sous son milieu. Une seule fois par pose, la pente s'ajoutant à ce que la matrice porte déjà.
	 */
	lean(mesh) {

		if(this.geometry.relief === null) {
			return;
		}

		for(let i = 0; i < mesh.count; i++) {
			mesh.getMatrixAt(i, this.matrix);
			mesh.setMatrixAt(i, this.geometry.lean(this.matrix));
		}

		mesh.instanceMatrix.needsUpdate = true;

	}

	/**
	 * Les pieds, buttes et fruits debout sur la planche `r`, chacun en morceau de copie (MapSceneRuins.shatter()) : sa géométrie,
	 * peinte à sa floraison, sa place dans le monde, sa couleur, la teinte de son feuillage et sa taille. Ils se reconnaissent à leur
	 * place : les instances d'une variante sont celles de toutes les planches, et deux planches ne se recouvrent pas.
	 */
	parts(r, outline = null) {

		const THREE = this.THREE;
		const G = ScenePlanGeometry;
		const parts = [];
		const matrix = new THREE.Matrix4();
		const color = new THREE.Color();

		this.parent.updateMatrixWorld(true);

		for(const mesh of this.parent.children) {

			if(mesh.isInstancedMesh !== true || mesh.visible === false) {
				continue;
			}

			const tints = mesh.geometry.attributes.instanceTint ?? null;
			const leaves = mesh.geometry.attributes.instanceLeaf ?? null;

			for(let i = 0; i < mesh.count; i++) {

				mesh.getMatrixAt(i, matrix);

				const d = G.sub({ x: matrix.elements[12], n: -matrix.elements[14] }, r.origin);
				const along = G.dot(d, r.u), across = G.dot(d, r.w);

				if(along < -.05 || along > r.length + .05 || across < -.05 || across > r.width + .05) {
					continue;
				}

				if(outline !== null && G.inside({ x: matrix.elements[12], n: -matrix.elements[14] }, outline) === false) {
					continue;
				}

				const solid = mesh.material.color.clone();

				if(mesh.instanceColor !== null) {
					solid.multiply(color.fromArray(mesh.instanceColor.array, i * 3));
				}

				const tint = (tints === null) ? null : new THREE.Vector4().fromBufferAttribute(tints, i);

				if(tint !== null) {
					tint.w %= MapSceneCrops.SHELTERED;
				}

				parts.push({
					geometry: (leaves === null) ? mesh.geometry : this.crop.flowered(mesh.geometry, leaves.getY(i)),
					matrix: matrix.clone().premultiply(mesh.matrixWorld),
					color: solid,
					tint,
					leaf: (leaves === null) ? 1 : leaves.getX(i)
				});

			}

		}

		return parts;

	}

	/**
	 * Un pied de plus dans les instances d'une variante, posé sur la planche. `sheltered` dit s'il est sous abri, `leaf` est la taille
	 * de son feuillage seul, `turned` la part de roux qu'il a prise, `flower` où en est sa floraison.
	 */
	instance(instances, key, x, top, n, d, h, rotation, sheltered, leaf = 1, turned = 0, flower = 0) {

		if(instances.has(key) === false) {

			if(this.rows.has(key) === false) {
				this.rows.set(key, { matrices: new Float32Array(1024), leaves: new Float32Array(128), tints: new Float32Array(256), count: 0 });
			}

			this.rows.get(key).count = 0;
			instances.set(key, this.rows.get(key));

		}

		const row = instances.get(key), at = row.count++;

		if(at * 2 === row.leaves.length) {
			for(const name of ['matrices', 'leaves', 'tints']) {
				const grown = new Float32Array(row[name].length * 2);
				grown.set(row[name]);
				row[name] = grown;
			}
		}

		this.matrix.compose(this.position.set(x, top + .02, -n), this.turn.setFromAxisAngle(this.up, rotation), this.scale.set(d, h, d));
		this.geometry.lean(this.matrix);

		row.matrices.set(this.matrix.elements, at * 16);
		row.leaves[at * 2] = leaf;
		row.leaves[at * 2 + 1] = flower;
		row.tints.set(this.leafTint(turned), at * 4);

		if(sheltered) {
			row.tints[at * 4 + 3] += MapSceneCrops.SHELTERED;
		}

	}

	// Une teinte par huitième de roux : elle se compose une fois
	leafTint(turned) {

		if(this.leafTints.has(turned) === false) {
			this.leafTints.set(turned, this.crop.tint(new this.THREE.Vector4(), (turned === 0) ? [] : [[this.leafRust, .7 * turned]]).toArray());
		}

		return this.leafTints.get(turned);

	}

	/**
	 * Le printemps d'un ligneux, en jours comptés depuis le 1er janvier : son feuillage sort en `days` jours à partir du jour `leaf`, et
	 * au jour `end` il est fait et la fleur est passée. `flower` est null pour un pied qui verdit sans fleurir. Une plante que son
	 * nom range sous une autre fleurit comme elle.
	 */
	static spring(entry) {

		const { FLOWERING, FLOWER_OPEN, LEAFING, LEAF_ON, LEAF_DAYS } = MapSceneCrops;
		const slug = entry.slug.split('~')[0];
		const own = FLOWERING[slug] ?? null;

		if(own === null) {
			const leaf = LEAFING[slug] ?? LEAF_ON;
			return { leaf, days: LEAF_DAYS, end: leaf + LEAF_DAYS, flower: null };
		}

		const { from, leaf = null } = own;
		const flower = { from, to: from + own.days, bare: (leaf === null) };

		// Sur le bois nu, ce qui sort est la fleur, au pas où elle s'ouvre
		if(flower.bare) {
			return { leaf: from, days: FLOWER_OPEN, end: flower.to, flower };
		}

		return { leaf, days: LEAF_DAYS, end: Math.max(leaf + LEAF_DAYS, flower.to), flower };

	}

	/**
	 * La floraison d'un pied au jour `day` de l'année, son retard ôté, de 0 à 2 comme le matériau des feuilles la prend. Sur le bois nu,
	 * le houppier est tout en fleur dès qu'il pointe ; en feuilles, il est en bouton avant de s'ouvrir.
	 */
	static flowerGrown({ leaf, flower }, day) {

		if(flower === null || day <= leaf || day >= flower.to) {
			return 0;
		}

		const { FLOWER_OPEN, FLOWER_FADE, FLOWER_BUD } = MapSceneCrops;
		const opened = flower.bare ? 1 : Math.max(FLOWER_BUD, MapScene.smooth(0, FLOWER_OPEN, day - flower.from));

		return opened + MapScene.smooth(-FLOWER_FADE, 0, day - flower.to);

	}

	/**
	 * La taille du feuillage d'un ligneux, de 0 à 1, à la part `sprung` que le printemps en a sortie et `autumn` jours après le 1er
	 * octobre, le retard du pied ôté : il tombe à l'automne, jusqu'à la part `kept` que sa récolte lui garde.
	 */
	static leafGrown(sprung, autumn, kept) {

		const { LEAF_FALL_START, LEAF_FALL_DAYS } = MapSceneDecor;

		return sprung * Math.max(kept, 1 - MapScene.smooth(LEAF_FALL_START, LEAF_FALL_START + LEAF_FALL_DAYS, autumn));

	}

	/**
	 * La part de feuillage qu'une récolte garde à ses pieds, d'après les dates `real` de sa culture : LEAF_KEPT jusqu'à son dernier
	 * jour, puis de moins en moins. Le pied est nu le 31 décembre : une récolte finie dans les LEAF_KEPT_DAYS jours d'avant, ou
	 * l'année suivante, est ramenée au début de ces jours. Une récolte qui ne commence que l'année suivante ne garde rien : un verger planté
	 * cette année passe son premier hiver nu.
	 */
	static leafKept(real, date) {

		const newYearsEve = date.slice(0, 4) + '-12-31';

		if(real.harvestFirst === null || real.harvestFirst > newYearsEve) {
			return 0;
		}

		const latest = MapScene.addDays(newYearsEve, -MapSceneCrops.LEAF_KEPT_DAYS);
		const last = (real.harvestLast < latest) ? real.harvestLast : latest;

		return MapSceneCrops.LEAF_KEPT * (1 - MapScene.smooth(0, MapSceneCrops.LEAF_KEPT_DAYS, MapScene.daysBetween(last, date)));

	}

	/**
	 * Si les fruits noués l'année `year` restent au bois nu après la chute des feuilles, chez une espèce de FRUITS_ON_BARE : sa récolte
	 * commence avant la fin du printemps suivant, au jour `end` de l'année. Une culture sans récolte prévue garde ceux de la saison
	 * montrée jusqu'à son dernier jour, au début de l'année suivante, et rien ne dit qu'elle en portait l'hiver d'avant.
	 */
	static hangs(real, year, season, end) {
		return (real.harvestFirst === null) ? year >= season : MapScene.daysBetween((year + 1) + '-01-01', real.harvestFirst) < end;
	}

	/**
	 * La part de roux de ce feuillage, de 0 à 1 : il vire en entier avant d'avoir perdu ses feuilles, comme le décor.
	 */
	static leafTurned(autumn) {
		return Math.round(MapScene.smooth(0, MapSceneDecor.LEAF_TURN_DAYS, autumn) * 8) / 8;
	}

	/**
	 * L'avancement de la récolte d'une culture à une date : la part des quantités saisies jusqu'à ce jour, ou celle de la période
	 * de récolte écoulée quand rien n'est saisi. Il ne fait que monter avec la date.
	 */
	harvestedShare(crop, date) {

		const total = crop.harvests.reduce((sum, harvest) => sum + harvest.quantity, 0);

		if(total > 0) {
			return crop.harvests.reduce((sum, harvest) => (harvest.date <= date) ? sum + harvest.quantity : sum, 0) / total;
		}

		const real = crop.timeline.real;

		return Math.max(0, Math.min(1, MapScene.daysBetween(real.harvestFirst, date) / Math.max(1, MapScene.daysBetween(real.harvestFirst, real.harvestLast ?? real.end))));

	}

	/**
	 * Un pied garde ses fruits tant qu'une récolte de sa culture reste à venir, saisie plus tard ou attendue par sa période de
	 * récolte : il ne se vide qu'à la récolte de sa dernière semaine prévue, qui est aussi la seule d'une culture récoltée en
	 * une fois. Une série close n'attend plus rien, et une culture sans récolte saisie garde ses fruits toute sa période.
	 */
	fruitsPicked(crop, date) {

		if(crop.harvests.length === 0 || crop.harvests.some(harvest => harvest.date > date)) {
			return false;
		}

		const plannedLast = crop.timeline.planned.harvestLast;

		const last = crop.harvests.reduce((latest, harvest) => (harvest.date > latest) ? harvest.date : latest, '');

		return (crop.status === 'closed' || plannedLast === null || last >= MapScene.addDays(plannedLast, -6));

	}

	/**
	 * Les bandes d'un jardin entier sur la saison. Chaque place y tient, sur toute la largeur du rectangle `r` et le long de `r.u`,
	 * la longueur dont la part dans le contour `points` vaut sa surface. Elle prend la première longueur libre du jardin sur sa
	 * période, comme une série revient au début d'une planche, et la garde toute la saison : une voisine arrachée ne la déplace pas.
	 *
	 * `places` porte `{ id, area, start, end, closed }`, la période réelle de chaque place (`start` à null pour une place jamais en
	 * terre, `end` à null pour une place sans fin) et si sa série est clôturée. Une place sans surface prend la part du jardin que
	 * les places de surface connue lui laissent, partagée avec les autres places sans surface. Quand les places debout ensemble
	 * demandent plus que le jardin, une place clôturée sort la veille de l'entrée de la suivante, et ce qui déborde encore se ramène
	 * au jardin au prorata ; quand aucune longueur libre d'un seul tenant ne suffit, la place prend le plus grand morceau libre.
	 * Rend, par id de place, `{ from, to, outline, area, until }` : `outline` est la bande coupée par le contour, ce que la terre
	 * couvre, `area` sa surface, et `until` le dernier jour d'une place sortie avant sa fin, null sinon. Ni THREE ni scène : `Season`
	 * l'éprouve sous node.
	 */
	static bands(r, points, places) {

		const G = ScenePlanGeometry;
		const total = G.area(points);
		const ends = place => place.end ?? '9999-12-31';
		const meets = (a, b) => a.start <= ends(b) && b.start <= ends(a);
		const sorted = places.filter(place => place.start !== null).map(place => ({ ...place })).sort((a, b) => a.start.localeCompare(b.start) || a.id - b.id);

		// La charge du jardin se mesure aux jours où une place entre : entre deux entrées, elle ne peut que baisser
		const standing = date => sorted.filter(place => place.start <= date && date <= ends(place));

		// Une place clôturée que le jardin ne tient plus avec celle qui entre lui cède sa longueur la veille de cette entrée, comme une
		// série clôturée cède la sienne sur une planche : sans quoi une culture finie quelques jours après la plantation de la suivante
		// réduirait celle-ci au prorata pour toute la saison
		const cleared = new Set();

		for(const place of sorted) {

			const group = standing(place.start);

			if(group.reduce((sum, other) => sum + (other.area ?? 0), 0) <= total * 1.01) {
				continue;
			}

			for(const other of group) {
				if(other.closed && other.start < place.start) {
					other.end = MapScene.addDays(place.start, -1);
					cleared.add(other.id);
				}
			}

		}
		const peaks = place => sorted.filter(other => meets(place, other) && other.start >= place.start).map(other => standing(other.start));

		const wanted = new Map();

		for(const place of sorted) {

			if(place.area !== null) {
				wanted.set(place.id, place.area);
				continue;
			}

			const share = Math.min(...peaks(place).map(group => Math.max(0, total - group.reduce((sum, other) => sum + (other.area ?? 0), 0)) / group.filter(other => other.area === null).length));
			wanted.set(place.id, share);

		}

		// Le contour entre `from` et `to` le long de r.u, coupé par deux demi-plans
		const cut = (from, to) => {

			let outline = points;

			for(const [limit, sign] of [[from, 1], [to, -1]]) {

				const side = p => sign * (G.dot(G.sub(p, r.origin), r.u) - limit);
				const kept = [];

				outline.forEach((a, i) => {

					const b = outline[(i + 1) % outline.length];
					const sa = side(a);
					const sb = side(b);

					if(sa >= 0) {
						kept.push(a);
					}

					if((sa >= 0) !== (sb >= 0)) {
						kept.push(G.lerp(a, b, sa / (sa - sb)));
					}

				});

				outline = kept;

			}

			return outline;

		};

		const part = (from, to) => {
			const outline = cut(from, to);
			return (outline.length < 3) ? 0 : G.area(outline);
		};

		// La part du contour croit avec la longueur : la longueur qui porte `area` depuis `from` se trouve par moitiés
		const reach = (from, area) => {

			let low = from;
			let high = r.length;

			if(part(from, high) <= area) {
				return high;
			}

			while(high - low > MapSceneCrops.BAND_PRECISION) {

				const middle = (low + high) / 2;

				if(part(from, middle) < area) {
					low = middle;
				} else {
					high = middle;
				}

			}

			return high;

		};

		const placed = [];
		const bands = new Map();

		for(const place of sorted) {

			const ratio = Math.min(1, ...peaks(place).map(group => total / group.reduce((sum, other) => sum + wanted.get(other.id), 0)));
			const area = wanted.get(place.id) * ratio;

			if(area <= 0) {
				continue;
			}

			const taken = placed.filter(other => meets(place, other.place)).map(other => other.band);
			const free = (from, to) => taken.every(band => band.to <= from + .001 || band.from >= to - .001);
			const starts = [0, ...taken.map(band => band.to)].filter(from => from < r.length && free(from, from + .002)).sort((a, b) => a - b);

			let band = null;

			for(const from of starts) {

				const to = reach(from, area);

				if(free(from, to) && part(from, to) >= area * .99) {
					band = { from, to };
					break;
				}

			}

			if(band === null) {

				const gaps = starts.map(from => ({ from, to: Math.min(r.length, ...taken.filter(other => other.from >= from).map(other => other.from)) }));

				band = gaps.reduce((best, gap) => (best === null || part(gap.from, gap.to) > part(best.from, best.to)) ? gap : best, null);

			}

			if(band === null) {
				continue;
			}

			placed.push({ place, band });
			bands.set(place.id, { ...band, outline: cut(band.from, band.to), area: part(band.from, band.to), until: cleared.has(place.id) ? place.end : null });

		}

		return bands;

	}

	/**
	 * Les pieds d'un jardin entier partagés entre ses bandes plantées, de surfaces `areas`, au prorata de leur surface : leur somme
	 * reste celle d'un jardin à une série, à l'arrondi près, et chaque bande en garde un au moins.
	 */
	static share(areas) {

		const total = areas.reduce((sum, area) => sum + area, 0);

		return areas.map(area => Math.max(1, Math.round(MapSceneCrops.WHOLE.plants * area / total)));

	}

	/**
	 * La couleur d'un légume d'une culture de `series` : celle du fruit que la scène pose sur le pied, de la pomme d'un chou, sinon de
	 * l'espèce au catalogue, et de la culture hors du catalogue. Un fruit peint dans sa forme est blanc au registre : l'espèce dit alors
	 * sa couleur.
	 */
	colorOf({ entry, color }) {

		if(entry === null) {
			return color;
		}

		const fruit = this.fruit.registry[entry.slug]?.(() => .5)[0].color ?? '#ffffff';

		return (fruit !== '#ffffff') ? fruit : ((entry.family === 'cabbage') ? entry.accent : entry.color);

	}

	/**
	 * Ce qu'une personne cueille dans une série : `crop`, celle de ses cultures `crops`, toutes quand il est null, qui revient au rang
	 * `rank`, une caisse ne mêlant pas deux cultures associées ; `key`, ce qui la distingue des autres à l'écran ; et `heap`, son tas pour
	 * une place donnée (`fruit.heap()`). Null pour une série que le plan n'a pas, ou qui n'a plus la culture citée.
	 */
	picked(series, crops, rank) {

		const candidates = (this.series.get(series)?.crops ?? this.undated.get(series) ?? []).filter(({ id }) => crops === null || crops.includes(id));

		if(candidates.length === 0) {
			return null;
		}

		const crop = candidates[rank % candidates.length];
		const color = this.colorOf(crop);

		return {
			crop,
			key: (crop.entry?.slug ?? '') + color,
			heap: room => this.fruit.heap({ ...this.fruit.picked(crop.entry), color }, room)
		};

	}

	/**
	 * Les jardins de plein air dont toutes les places de l'année montrée, voisines comprises, portent une série pérenne. Ils gardent
	 * sous leurs plants l'herbe du terrain ou le fond de leur parcelle : ni terre, ni lit de planche, ni butte, ni bande unie du pré.
	 * Le cycle lu est celui que l'utilisateur donne à la série, celui que le produit lit pour dire pérenne. Un jardin sans place
	 * garde sa terre, un jardin sous abri aussi : la bâche couvre de la terre, pas un pré.
	 */
	static grassed(plan) {

		const plots = new Map(plan.beds.map(bed => [bed.id, bed.plot]));
		const sheltered = new Set(plan.plots.filter(plot => plot.mode === 'greenhouse').map(plot => plot.id));
		const cycles = new Map(plan.series.map(series => [series.id, series.cycle]));
		const perennial = new Map();

		for(const place of plan.places) {

			const plot = plots.get(place.bed);

			perennial.set(plot, (perennial.get(plot) ?? true) && cycles.get(place.series) === MapSceneCrops.PERENNIAL);

		}

		return new Set([...perennial].filter(([plot, only]) => only && sheltered.has(plot) === false).map(([plot]) => plot));

	}

	/**
	 * La terre de la bande `band` d'un jardin entier, posée comme celle d'une planche.
	 */
	soilSlab(bed, place, band) {

		const G = ScenePlanGeometry;
		const r = bed.rectangle;
		const frame = { id: place.id, origin: G.add(r.origin, G.mul(r.u, band.from)), u: r.u, w: r.w, length: band.to - band.from, width: r.width };

		return MapScene.bed(this.THREE, this.geometry, frame, band.outline, this.soils.get(bed.zone) ?? null);

	}

	/**
	 * Pose la terre des bandes debout, `soils` portant `{ bed, place, band }`. Un maillage par terre, à l'air et sous abri, comme les
	 * planches : ils ne se refont que lorsque les bandes debout changent, une semaine sans culture n'en laisse aucun.
	 */
	soilBands(soils) {

		const key = soils.map(({ place }) => place.id).join(' ');

		if(key === this.soilKey) {
			return;
		}

		this.soilKey = key;
		this.disposeSoil();

		this.soilShown = new Map();

		for(const soil of soils) {
			MapScene.push(this.soilShown, soil.bed.id, soil);
		}

		for(const greenhouse of [false, true]) {

			const slabs = soils.filter(({ bed }) => MapScene.sheltered(bed.whole) === greenhouse).map(({ bed, place, band }) => this.soilSlab(bed, place, band));

			if(slabs.length === 0) {
				continue;
			}

			const mesh = new this.THREE.Mesh(this.addons.mergeGeometries(slabs), greenhouse ? this.soil.greenhouse : this.soil.open);
			mesh.position.y = MapScene.BED_BASE;
			mesh.receiveShadow = true;

			this.parent.add(mesh);
			this.soilMeshes.push(mesh);

			slabs.forEach(slab => slab.dispose());

		}

	}

	/**
	 * Le sol de la parcelle `zone` change : la terre des bandes se refait au prochain rendu, les buttes y reprennent leur couleur.
	 */
	paintSoil(zone, soil) {
		this.soils.set(zone, soil);
		this.soilKey = null;
	}

	/**
	 * La teinte d'instance d'une butte de la planche `r` : la matière des buttes tient la terre de la structure, et une parcelle qui a
	 * son sol en prend le rapport à cette terre. Il se calcule au rendu, la terre de la structure pouvant changer entre deux.
	 */
	ridgeColor(r) {

		const soil = this.soils.get(r.zone) ?? null;
		const base = r.greenhouse ? this.ridgeShade : this.ridgeOpen;

		if(soil === null) {
			return base;
		}

		const own = new this.THREE.Color(MapScene.SOILS[soil]);
		const common = this.ridgeMaterial.color;

		return own.setRGB(own.r / Math.max(common.r, .001), own.g / Math.max(common.g, .001), own.b / Math.max(common.b, .001)).multiply(base);

	}

	/**
	 * La terre du jour des bandes du jardin `id`, refaite pour la copie de MapSceneRuins.
	 */
	soiled(id) {
		return (this.soilShown.get(id) ?? []).map(({ bed, place, band }) => this.soilSlab(bed, place, band));
	}

	disposeSoil() {

		for(const mesh of this.soilMeshes) {
			this.parent.remove(mesh);
			mesh.geometry.dispose();
		}

		this.soilMeshes = [];

	}

	/**
	 * Les quatre coins de la portion de planche qu'occupe une série.
	 */
	span(r, offset, length) {

		const G = ScenePlanGeometry;
		const start = G.add(r.origin, G.mul(r.u, offset));
		const end = G.add(r.origin, G.mul(r.u, offset + length));

		return [start, end, G.add(end, G.mul(r.w, r.width)), G.add(start, G.mul(r.w, r.width))];

	}

	/**
	 * Le coin le plus vivant du jour : la planche dont le voisinage porte le plus de surface cultivée, cadrée avec ses voisines
	 * cultivées de la même zone. Toute la structure tient à l'écran à quelques pixels par mètre, où un plant ne se lit plus.
	 * Entre deux voisinages de même surface, à l'arrondi d'une somme près, le premier par identifiant l'emporte : les cultures arrivent
	 * dans un ordre qui change d'un chargement à l'autre, et la vue d'ouverture changerait avec lui.
	 */
	lively(date) {

		const G = ScenePlanGeometry;
		const growing = [];

		for(const bed of this.beds.values()) {

			const standing = bed.places.filter(place => this.stage.at(this.series.get(place.series).timeline, date, 'real').on);

			if(standing.length === 0) {
				continue;
			}

			// Un jardin entier pèse la surface de ses bandes debout, une planche toute sa surface
			if(bed.whole !== null) {

				const area = standing.reduce((sum, place) => sum + (bed.bands.get(place.id)?.area ?? 0), 0);

				if(area > 0) {
					growing.push({ bed, center: G.centroid(bed.whole.points), area });
				}

				continue;

			}

			const r = bed.rectangle;
			growing.push({ bed, center: G.add(r.origin, G.add(G.mul(r.u, r.length / 2), G.mul(r.w, r.width / 2))), area: r.length * r.width });

		}

		growing.sort((a, b) => a.bed.id - b.bed.id);

		const near = (a, b) => a.bed.zone === b.bed.zone && G.length(G.sub(a.center, b.center)) < MapSceneCrops.LIVELY_REACH;

		let best = null;
		let bestArea = 0;

		for(const a of growing) {

			const area = growing.reduce((sum, b) => near(a, b) ? sum + b.area : sum, 0);

			if(area > bestArea + .01) {
				best = a;
				bestArea = area;
			}

		}

		if(best === null) {
			return null;
		}

		// Se cadrent les coins de toutes les planches que la boite des voisines cultivées contient : une planche nue prise entre deux
		// planches cultivées reste dans le cadre au lieu d'en être coupée
		const outline = bed => (bed.whole === null) ? this.geometry.corners(bed.rectangle) : bed.whole.points;
		const box = growing.filter(b => near(best, b)).flatMap(b => outline(b.bed));
		const [minX, maxX, minN, maxN] = [Math.min(...box.map(p => p.x)), Math.max(...box.map(p => p.x)), Math.min(...box.map(p => p.n)), Math.max(...box.map(p => p.n))];
		const wholes = [...this.beds.values()].filter(bed => bed.whole !== null).flatMap(bed => bed.whole.points);
		const points = [...this.geometry.beds.flatMap(bed => this.geometry.corners(bed)), ...wholes].filter(p => p.x >= minX - .01 && p.x <= maxX + .01 && p.n >= minN - .01 && p.n <= maxN + .01);

		return { zone: best.bed.zone, points };

	}

	/**
	 * Les places de cultures associées le long de leur portion de planche, en part de sa longueur, une liste par culture. La série ne dit
	 * ni la part de chacune ni où elle est : elles se suivent à tour de rôle, une ligne de pieds chacune, à partir de la culture `first`.
	 * `counts` est le nombre de lignes que chacune ouvrirait seule, donc la longueur qu'une ligne lui prend. La suite s'arrête au plus
	 * près du bout et s'étire jusqu'à lui.
	 */
	static turns(counts, first) {

		const turns = counts.map(() => []);
		const lines = [];
		let end = 0;

		for(let i = first; Math.abs(end + 1 / counts[i] - 1) < Math.abs(end - 1); i = (i + 1) % counts.length) {

			const step = 1 / counts[i];

			lines.push({ i, at: end + step / 2 });
			end += step;

		}

		lines.forEach(({ i, at }) => turns[i].push(at / end));

		return turns;

	}

	/**
	 * Les rangs et les pieds de l'espèce `slug` seule sur `length` mètres de la planche `bed`. `plants` est la part de la bande d'un
	 * jardin entier dans ses pieds, null sur une planche.
	 */
	layout(slug, bed, length, plants) {

		const { SCALE, DENSITY, MIN_PITCH, INSET, WHOLE } = MapSceneCrops;
		const options = { width: bed.rectangle.width, length, scale: SCALE, density: DENSITY, minPitch: MIN_PITCH, inset: INSET, spacing: this.spacing };

		return this.crop.layout(this.models.get(slug), (bed.whole === null) ? options : { ...options, whole: { bed: WHOLE.bed, plants } });

	}

	/**
	 * Les pieds d'une culture sur la portion de planche de sa série, rangés par variante du modèle dans `instances`, et ce qui les
	 * accompagne : leurs fruits dans `fruits`, la clé qui dit quand les reposer dans `fruitKeys`, leurs buttes dans `ridges`. `picking`
	 * est le jour où se juge la cueillette des fruits. `plants` est la part de la bande d'un jardin entier dans ses pieds, null sur une
	 * planche. `turn` est ce qu'une culture associée tient de la portion, null pour une culture seule : `rank` son rang parmi celles qui
	 * s'y suivent, `feet` ses places (`turns()`).
	 */
	plant({ instances, fruits, fruitKeys, ridges }, place, crop, stage, bed, offset, length, angle, date, picking, playing, plants = null, turn = null) {

		const slug = crop.entry.slug;
		const model = this.models.get(slug);
		const r = bed.rectangle;
		const top = MapScene.BED_BASE + MapScene.BED_HEIGHT;
		const layout = this.layout(slug, bed, length, plants);
		const count = (turn === null) ? layout.count : turn.feet.length;
		const id = (turn === null) ? place.id : place.id + turn.rank * MapSceneCrops.CROP_SEED;

		const { d, h } = layout.size;

		// L'abri est celui du jardin, le seul que le plan connaisse : rien n'y dit qu'un voile ou un petit tunnel est posé sur une planche, et
		// ses plants prennent le vent
		const greenhouse = (bed.whole === null) ? r.greenhouse : MapScene.sheltered(bed.whole);
		const sheltered = (greenhouse && this.calm !== null);

		// Un arbre ou un arbuste est déjà formé ; un jeune plant d'une petite espèce garde de quoi se reconnaitre, au plus les sept
		// dixièmes de sa taille adulte, et une grande espèce garde toute sa course
		const woody = this.woody(crop.entry);
		const legible = Math.min(.7, Math.max(.15, MapSceneCrops.YOUNG_LEGIBLE / Math.max(d, h)));
		const grown = Math.max(legible, stage.growth);
		const start = crop.timeline.real.start;
		const days = MapScene.daysBetween(start, date);

		let growth = 1;

		// Un semis lève en se fondant jusqu'à sa taille de jeune plant, au lieu d'y sauter le jour où il cesse d'être frais : la
		// lecture le montre jour par jour, et le curseur arrêté sur un jour le montre à la même taille
		if(woody === false) {
			growth = (crop.timeline.kind === 'sowing' && (stage.key === 'sown' || stage.key === 'growing')) ? .15 + (grown - .15) * MapScene.smooth(...MapSceneCrops.EMERGENCE, days) : grown;
		}

		const presence = (playing && start > this.first) ? MapScene.smooth(-1, MapSceneCrops.PRESENCE_IN, days) : 1;

		const scatter = this.crop.scatter(model) * layout.pitch;
		const edge = (1 - layout.band) / 2;
		const seed = MapSceneCrops.random(id);
		const used = length - MapSceneCrops.INSET;

		// Un ligneux qui sépare son bois de son feuillage est nu l'hiver
		const sheds = (woody && model.bare !== null);
		const onBare = MapSceneCrops.FRUITS_ON_BARE.has(slug.split('~')[0]);
		const kept = (sheds && onBare === false) ? MapSceneCrops.leafKept(crop.timeline.real, date) : 0;
		const year = Number(date.slice(0, 4));
		const today = MapScene.daysBetween(date.slice(0, 4) + '-01-01', date);
		const spring = crop.spring;
		const autumn = MapScene.daysBetween(date.slice(0, 4) + '-10-01', date);

		// Pendant la récolte d'une espèce récoltée entière, ses pieds sortent au fil des récoltes ; une espèce qui a sa variante
		// cueillie y passe pied par pied, et y reste en entier après sa dernière récolte
		const harvested = (stage.key === 'harvest') ? this.harvestedShare(crop, date) : (stage.key === 'over') ? 1 : 0;
		const pulled = (stage.key === 'harvest' && crop.pulled) ? MapSceneCrops.PULLED * harvested : 0;
		const picked = model.picked;
		const pickD = (picked === null) ? 1 : picked.d / model.d;
		const pickH = (picked === null) ? 1 : picked.h / model.h;

		// Les fruits mûrs tiennent tant qu'une récolte reste à venir. De la nouaison à la récolte, ils grossissent du quart de leur
		// taille à leur taille pleine ; un tubercule ne sort de terre qu'à l'arrachage
		const ready = (stage.key === 'harvest' && presence === 1 && this.fruitsPicked(crop, picking) === false);
		const setting = (stage.key === 'growing' && stage.progress > MapSceneCrops.FRUIT_SET && presence === 1 && this.fruit.underground.has(slug.split('~')[0]) === false);

		let fruitSize = 0;

		if(ready) {
			fruitSize = 1;
		} else if(setting) {
			fruitSize = Math.round((MapSceneCrops.FRUIT_YOUNG + (1 - MapSceneCrops.FRUIT_YOUNG) * (stage.progress - MapSceneCrops.FRUIT_SET) / (1 - MapSceneCrops.FRUIT_SET)) * MapSceneCrops.FRUIT_STEPS) / MapSceneCrops.FRUIT_STEPS;
		}

		const ripeness = (crop.timeline.real.harvestFirst === null) ? 1 : MapScene.smooth(MapSceneCrops.FRUIT_TURN, MapSceneCrops.FRUIT_RIPE, fruitSize);

		// Une espèce qui porte ses fruits dans son module ne reçoit jamais ceux du registre : prête à récolter, elle montre son pied
		// chargé, dont l'emprise et la hauteur comptent les fruits, et le rapport rend au pied sa taille de pied nu. De la nouaison à
		// la récolte, le pied nu porte les fruits seuls du même module, à cette échelle fois leur taille du jour
		const dressedModel = model.dressed;
		const dressed = (ready && dressedModel !== null);
		const dressD = (dressedModel === null) ? 1 : dressedModel.d / model.d;
		const dressH = (dressedModel === null) ? 1 : dressedModel.h / model.h;
		const young = (setting && dressedModel !== null && dressedModel.fruits !== null);

		const planted = dressed ? slug + MapSceneCrops.DRESSED : slug;

		// Chaque ligneux suit sa propre date : nu, feuillu, ou son bois avec un feuillage à la taille et à la teinte du jour
		const staggered = (sheds && dressed === false);

		// Des tubercules à demi enfoncés le mois d'avant la récolte, entiers pendant la récolte comme tout fruit mûr
		const sunk = (slug === MapSceneCrops.TUBER && stage.key !== 'harvest' && stage.key !== 'over' && crop.timeline.real.harvestFirst !== null && MapScene.daysBetween(date, crop.timeline.real.harvestFirst) <= MapSceneCrops.TUBER_LEAD);
		const fruited = (fruitSize > 0 && dressedModel === null);

		const before = fruits.length;
		let foliage = 0;

		// Le pied et le rayon de cime de chaque arbre fruitier, où les oiseaux de MapSceneFauna se posent comme autour d'un arbre du
		// décor
		const perches = [];

		for(let i = 0; i < count; i++) {
			for(let k = 0; k < layout.rows; k++) {

				let along = offset + MapSceneCrops.INSET / 2 + ((turn === null) ? (i + .5) * used / count : turn.feet[i] * used);
				let across = r.width * (edge + layout.band * (k + .5) / layout.rows);

				// Le désordre d'un tapis de fleurs se tire de la graine de la place : les autres espèces gardent le même tirage
				if(scatter > 0) {
					along += (seed() - .5) * 2 * scatter;
					across = Math.min(r.width * (1 - edge), Math.max(r.width * edge, across + (seed() - .5) * 2 * scatter));
				}

				const x = r.origin.x + r.u.x * along + r.w.x * across;
				const n = r.origin.n + r.u.n * along + r.w.n * across;

				if(bed.whole !== null && ScenePlanGeometry.inside({ x, n }, bed.whole.points) === false) {
					continue;
				}

				const jitter = .88 + seed() * .24;

				// Une plante couchée le long du rang se retourne une fois sur deux, sans quoi deux pieds voisins se lisent comme une
				// copie. Un palissage garde son sens : ses poteaux et ses fils se suivent d'un pied à l'autre
				const turned = model.aligned && crop.entry.family === 'vine' && seed() < .5;
				const rotation = model.aligned ? angle + (turned ? Math.PI : 0) : seed() * 6.28;
				const size = d * (.35 + .65 * growth) * jitter * presence;
				const tall = h * growth * jitter * presence;

				// Le tirage tient au pied, pas au jour : un pied sorti ou cueilli ne revient pas
				const drawn = (pulled > 0 || (picked !== null && harvested > 0)) ? MapSceneCrops.random(id * 977 + i * 7 + k)() : 1;

				if(drawn < pulled) {
					continue;
				}

				if(picked !== null && drawn < harvested) {
					this.instance(instances, slug + MapSceneCrops.PICKED, x, top, n, size * pickD, tall * pickH, rotation, sheltered);
					continue;
				}

				if(crop.entry.family === 'tree') {
					perches.push({ x, n, reach: size / 2 });
				}

				let leaf = 1;
				let rust = 0;
				let flower = 0;
				let bearing = true;

				if(staggered) {
					const late = (id * 31 + i * 5 + k * 3) % MapSceneDecor.LEAF_LATE_DAYS;

					// Une fleur ne dure que deux à trois semaines : au retard entier, une planche n'est jamais toute en fleur
					const day = today - ((spring.flower === null) ? late : late / 2);

					leaf = MapSceneCrops.leafGrown(MapScene.smooth(0, spring.days, day - spring.leaf), autumn - late, kept);
					rust = MapSceneCrops.leafTurned(autumn - late);
					flower = MapSceneCrops.flowerGrown(spring, day);

					// Une série mise en place une année d'avant a noué ses fruits quand le pied est encore nu ou en fleur : au printemps, il attend
					// la fin de sa pousse et de sa fleur pour les porter. Ceux qui restent au bois nu passent le nouvel an avec leur récolte
					const sprung = (day >= spring.end);

					bearing = (sprung && leaf >= MapSceneCrops.LEAF_KEPT) || (onBare && MapSceneCrops.hangs(crop.timeline.real, sprung ? year : year - 1, Number(this.first.slice(0, 4)), spring.end));
				}

				const apart = (leaf < 1 || rust > 0 || flower > 0);

				this.instance(instances, apart ? slug + MapSceneCrops.BARE : planted, x, top, n, dressed ? size * dressD : size, dressed ? tall * dressH : tall, rotation, sheltered);

				if(young) {
					this.instance(instances, slug + MapSceneCrops.FRUITS_ONLY, x, top, n, size * dressD * fruitSize, tall * dressH * fruitSize, rotation, sheltered);
				}

				// Le feuillage qui pousse garde le vert du plant ou se couvre de fleurs, celui d'automne roussit avant de tomber
				if(apart && leaf > 0) {
					this.instance(instances, slug + MapSceneCrops.FOLIAGE, x, top, n, size, tall, rotation, sheltered, leaf, rust, flower);
				}

				if((fruited || sunk) && bearing) {

					// La part de planche de la série vue du pied, d'où ses fruits couchés ne sortent pas : x suit le rang, z va à sa droite,
					// où est le bord dont part across, sauf sur une planche qui suit un rang tracé à rebours
					const sides = (r.u.x * r.w.n > r.u.n * r.w.x) ? [across - r.width, across] : [-across, r.width - across];
					const room = (bed.whole === null) ? { angle, x: [offset - along, offset + length - along], z: sides } : null;

					fruits.push({ slug, seed: id * 977 + i * 7 + k, x, y: top + .02 - (sunk ? MapSceneCrops.TUBER_SINK : 0), z: -n, d: size, h: tall, adult: { d: d * jitter, h: h * jitter }, rot: rotation, fruit: sunk ? presence : fruitSize, ripeness, leaf, bed: room });
					foliage += leaf;

				}

			}
		}

		// Les pieds chargés se comptent : ils prennent leurs fruits l'un après l'autre au printemps, et les perdent de même à l'automne, où
		// ceux qui leur restent suivent leurs feuilles
		if(fruits.length > before) {
			fruitKeys.push(id + '@' + offset.toFixed(2) + '*' + (sunk ? 'sunk' + presence : fruitSize) + '-' + pulled.toFixed(2) + '-' + (fruits.length - before) + '-' + foliage.toFixed(2));
		}

		// Le rang continu d'une espèce buttée : le plant porte sa propre butte, mais son pas laisse un creux entre deux pieds. Associée, elle
		// n'a que les siennes, un rang d'un bout à l'autre passerait sous ses voisines
		const ridge = (turn === null) ? this.crop.ridge(slug.split('~')[0]) : null;

		if(ridge !== null && bed.whole === null && bed.grass === false) {

			for(let k = 0; k < layout.rows; k++) {

				const p = ScenePlanGeometry.add(ScenePlanGeometry.add(r.origin, ScenePlanGeometry.mul(r.u, offset + length / 2)), ScenePlanGeometry.mul(r.w, r.width * (edge + layout.band * (k + .5) / layout.rows)));

				ridges.push({
					x: p.x,
					y: top + .02,
					z: -p.n,
					rot: angle,
					length: Math.max(used, .1),
					width: d * (.35 + .65 * growth) * ridge.width * presence,
					height: h * growth * ridge.height * presence,
					color: this.ridgeColor(r)
				});

			}

		}

		// Les papillons de MapSceneInsects volent au-dessus de ces places, à la hauteur des plants, comme au-dessus des fleurs du pré
		const middle = ScenePlanGeometry.add(r.origin, ScenePlanGeometry.mul(r.w, r.width / 2));
		const others = (turn === null) ? null : this.blooms.get(place.id) ?? null;
		const height = Math.max((count === 0) ? 0 : h * growth * presence, others?.height ?? 0);

		this.blooms.set(place.id, {
			date,
			a: ScenePlanGeometry.add(middle, ScenePlanGeometry.mul(r.u, offset)),
			b: ScenePlanGeometry.add(middle, ScenePlanGeometry.mul(r.u, offset + length)),
			outline: (bed.whole === null) ? this.span(r, offset, length) : bed.bands.get(place.id).outline,
			top: top + height,
			height,
			greenhouse,
			perches: [...others?.perches ?? [], ...perches]
		});

	}

	/**
	 * Le nom d'une culture sans modèle, couché sur sa planche dans le sens de sa longueur et à sa
	 * couleur : il tient dans l'emprise de la série, donc jamais sur la planche voisine.
	 */
	name(index, series, r, offset, length, angle) {

		const THREE = this.THREE;

		if(index === this.names.length) {

			const mesh = new THREE.Mesh(this.nameGeometry, new THREE.MeshBasicMaterial({ transparent: true, depthWrite: false }));
			mesh.matrixAutoUpdate = false;
			this.parent.add(mesh);
			this.names.push(mesh);

		}

		const mesh = this.names[index];
		const { texture, aspect } = this.texture(series.plant, series.color);
		const center = ScenePlanGeometry.add(ScenePlanGeometry.add(r.origin, ScenePlanGeometry.mul(r.u, offset + length / 2)), ScenePlanGeometry.mul(r.w, r.width / 2));
		const height = Math.min(r.width * MapSceneCrops.NAME_FILL, Math.max(length - .4, .1) / aspect);

		mesh.material.map = texture;
		mesh.material.needsUpdate = true;
		mesh.position.set(center.x, MapScene.BED_BASE + MapScene.BED_HEIGHT + .02, -center.n);
		mesh.scale.set(height * aspect, 1, height);
		mesh.userData.angle = angle;
		mesh.visible = true;

	}

	texture(name, color) {

		const key = name +'|'+ color;

		if(this.textures.has(key) === false) {

			const canvas = document.createElement('canvas');
			const context = canvas.getContext('2d');
			const font = '700 72px system-ui, sans-serif';

			context.font = font;
			canvas.width = Math.ceil(context.measureText(name).width) + 24;
			canvas.height = 96;

			// Changer la taille du canevas remet son contexte à zéro
			context.font = font;
			context.textBaseline = 'middle';
			context.lineJoin = 'round';
			context.lineWidth = 6;

			// Un liseré à l'opposé de la couleur de l'espèce : clair sous une teinte sombre, qui se perdrait sur la terre, brun sous
			// une teinte pâle, qui se perdrait dans un liseré clair
			const tint = new this.THREE.Color(color);
			context.strokeStyle = (.299 * tint.r + .587 * tint.g + .114 * tint.b > .6) ? '#3d2a1c' : '#fbf6ea';
			context.strokeText(name, 12, 50);
			context.fillStyle = color;
			context.fillText(name, 12, 50);

			const texture = new this.THREE.CanvasTexture(canvas);
			texture.colorSpace = this.THREE.SRGBColorSpace;

			this.textures.set(key, { texture, aspect: canvas.width / canvas.height });

		}

		return this.textures.get(key);

	}

	/**
	 * Un nom se lit à l'endroit d'où que la caméra regarde : il se retourne quand elle passe de
	 * l'autre côté de sa planche.
	 */
	face(camera) {

		camera.getWorldDirection(this.view);

		for(const mesh of this.names) {

			if(mesh.visible === false) {
				continue;
			}

			const angle = mesh.userData.angle;
			const behind = (Math.sin(angle) * this.view.x + Math.cos(angle) * this.view.z > 0);

			mesh.rotation.set(0, behind ? angle + Math.PI : angle, 0);
			mesh.updateMatrix();
			this.geometry.lean(mesh.matrix);

		}

	}

	/**
	 * models() fusionne pour chaque espèce son pied, son pied cueilli et son pied chargé, chacun avec son bois, son feuillage et ses
	 * fruits : tout ce qu'elle a fusionné se libère, même ce que la scène n'a pas posé.
	 */
	static disposeModels(models) {

		for(const model of models.values()) {
			for(const variant of [model, model.picked, model.dressed]) {
				for(const part of [variant, variant?.bare, variant?.leaves, variant?.fruits]) {
					part?.geometry.dispose();
				}
			}
		}

	}

	dispose() {

		for(const pool of this.pools.values()) {
			pool.mesh.dispose();
		}

		MapSceneCrops.disposeModels(this.models);

		for(const mesh of this.names) {
			mesh.material.dispose();
		}

		for(const { texture } of this.textures.values()) {
			texture.dispose();
		}

		this.nameGeometry.dispose();
		this.material.dispose();
		this.leafMaterial.dispose();

		this.disposeSoil();

		this.ridgePool?.mesh.dispose();
		this.ridgeGeometry.dispose();
		this.ridgeMaterial.dispose();

		for(const pool of this.fruitPools.values()) {
			pool.mesh.dispose();
		}

		for(const shape of this.fruitShapes.values()) {
			shape.userData.map?.dispose();
			shape.dispose();
		}

		this.fruitMaterial.dispose();

	}

}

/**
 * Ce qui se dessine des cultures un jour où la scène passerait son plafond de triangles. Aucun pied n'est retiré : ceux qui sont hors de
 * l'écran ne se dessinent pas, et si les autres pèsent encore trop, l'espèce la plus lourde s'allège d'un cran, puis la plus lourde
 * d'après, jusqu'à tenir. La caméra du plan est orthographique : tous les pieds y sont à la même échelle, et leur nombre à l'écran suit le
 * zoom. De près, il y en a assez peu pour qu'ils restent pleins ; de loin, un pied allégé ne fait que quelques pixels.
 *
 * `MapSceneCrops.render()` pose toujours tous les pieds, pleins. Sous le plafond, ses maillages se dessinent tels quels. Au-dessus, ils se
 * cachent, et chacun a ici une copie qui ne porte que les pieds à l'écran, à leur cran.
 */
class MapSceneDetail {

	// Le plafond de la scène entière, ce qui n'est pas une culture compris
	static CEILING = 1390000;

	// Les crans se choisissent pour tenir sous cette part du plafond, et ne se reprennent qu'à la même condition : sans cet écart, une
	// espèce irait et viendrait entre deux crans d'un jour de lecture à l'autre
	static SLACK = .9;

	// Un cran ne se reprend qu'une fois la vue immobile depuis ce temps, en millisecondes
	static STILL = 200;

	// Les pieds se gardent ou s'écartent par tronçons, REACH mètres autour du premier de chacun : une planche peut courir sur 200 m
	static REACH = 4;

	// Ce qui se garde autour de l'écran, en part de sa demi-largeur : un glissé plus court ne refait rien
	static MARGIN = .15;

	// Les crans, en part des triangles de la forme pleine, chacun les sept dixièmes du précédent : un pas plus grand passerait plus loin que
	// le plafond ne le demande, et se verrait davantage
	static SHARES = Array.from({ length: 9 }, (_, i) => 2 ** (-1 - i / 2));

	// Ce qu'une forme garde au moins de triangles : en dessous, elle perdrait une de ses couleurs ou sa hauteur. Et le nombre de formes
	// éclaircies que demande un pied dont la hauteur double sans que son emprise change
	static PLANT = { least: 9, rises: 2, blanket: false };

	// Une culture semée dru (module couvert) descend plus bas : une grande structure en porte assez de gerbes pour passer le plafond à
	// elles seules. Elles se fondent en nappe (blanket), où la couleur d'une gerbe éclaircie se règle au milieu de ses voisines, et où une
	// forme faite pour une autre hauteur changerait la couleur de tout le champ
	static SOWN = { least: 7, rises: 8, blanket: true };

	constructor({ THREE, socle, scene, crops, landscape }) {

		this.THREE = THREE;
		this.socle = socle;
		this.scene = scene;
		this.crops = crops;
		this.landscape = landscape;

		// Par maillage de cultures, ses crans du plein au plus léger, et celui où il se dessine
		this.rungs = new Map();
		this.levels = new Map();
		this.light = { models: new Map(), variants: new Map(), shapes: null };

		// Une forme éclaircie n'est plus un volume fermé : elle se voit des deux côtés
		this.open = new Set();
		this.materials = new Map();

		this.copies = new Map();
		this.sources = [];
		this.room = 0;
		this.whole = true;
		this.renewed = false;

		// L'écran de l'image, celui de l'image d'avant et celui pour lequel les copies sont remplies : le point du sol en son milieu, son
		// orientation, sa demi-largeur et sa demi-hauteur en mètres
		const screen = () => ({ at: new THREE.Vector3(), turn: new THREE.Quaternion(), width: 0, height: 0 });
		this.now = screen();
		this.last = screen();
		this.seen = screen();
		this.movedAt = null;

		this.axis = new THREE.Vector3();
		this.back = new THREE.Quaternion();

	}

	static triangles(geometry) {
		return ((geometry.index === null) ? geometry.attributes.position.count : geometry.index.count) / 3;
	}

	/**
	 * Les cultures viennent d'être posées à une date, le décor a changé, ou le paysage arrive : tout se recompte à la prochaine
	 * image.
	 */
	renew() {
		this.renewed = true;
	}

	// Le paysage s'éteint : ce qu'il faisait alléger reprend sa forme pleine sans attendre la marge de SLACK, si les cultures tiennent sans lui
	restore() {
		this.levels.clear();
		this.renew();
	}

	/**
	 * À appeler juste avant de dessiner la scène, `time` étant l'instant de l'image. Rend vrai quand les ligneux dessinés ont pu changer :
	 * leur ombre est alors à refaire.
	 */
	frame(time, camera) {

		const { now, last } = this;

		this.look(camera);

		if(now.at.equals(last.at) === false || now.turn.equals(last.turn) === false || now.width !== last.width || now.height !== last.height) {
			this.movedAt = time;
			MapSceneDetail.copy(now, last);
		}

		const settled = (this.movedAt !== null && time - this.movedAt >= MapSceneDetail.STILL);

		if(settled) {
			this.movedAt = null;
		}

		if(this.renewed) {
			this.read();
		} else if(settled === false && this.holds()) {
			return false;
		}

		this.renewed = false;

		return this.whole ? false : this.cut(camera);

	}

	/**
	 * Dessine par `draw` une image qui se garde, toutes les cultures pleines.
	 */
	full(draw) {

		const shown = [...this.copies.values()].map(({ mesh }) => mesh).filter(({ visible }) => visible);
		const turn = whole => {
			this.sources.forEach(({ mesh }) => mesh.visible = whole || this.whole);
			shown.forEach(mesh => mesh.visible = (whole === false));
		};

		turn(true);
		draw();
		turn(false);

	}

	// L'écran se lit sur la caméra et non sur le point visé, que la secousse des ruines et le survol d'ouverture ne déplacent pas
	look(camera) {

		const { at, turn } = this.now;

		turn.copy(camera.quaternion);
		this.axis.set(0, 0, -1).applyQuaternion(turn);
		at.copy(camera.position).addScaledVector(this.axis, -camera.position.y / this.axis.y);

		this.now.width = (camera.right - camera.left) / 2 / camera.zoom;
		this.now.height = (camera.top - camera.bottom) / 2 / camera.zoom;

	}

	static copy(from, to) {
		to.at.copy(from.at);
		to.turn.copy(from.turn);
		to.width = from.width;
		to.height = from.height;
	}

	/**
	 * Le poids du jour, les cultures et tout le reste de la scène : sous le plafond, les cultures se dessinent telles que posées.
	 */
	read() {

		const { PLANT, SOWN } = MapSceneDetail;

		this.sources = [
			...[...this.crops.pools].map(([key, { mesh }]) => {
				const { geometry, species } = this.crops.variants.get(key);
				return { key, mesh, full: geometry, shape: null, ...((species.module === 'couvert') ? SOWN : PLANT) };
			}),
			...[...this.crops.fruitPools].map(([shape, { mesh }]) => ({ key: 'fruit:' + shape, mesh, full: this.crops.fruitShapes.get(shape), shape, ...PLANT }))
		].filter(({ mesh }) => mesh.count > 0);

		const crops = new Set([...this.sources, ...this.copies.values()].map(({ mesh }) => mesh));
		// Le paysage ne dessine que ce que la vue montre : un zoom arrière lui ajoute ses arbres sans que rien ne se recompte
		let rest = this.landscape()?.spare() ?? 0;

		// three dessine l'envers puis l'endroit de ce qui est transparent et se voit des deux côtés, comme la bâche d'une serre
		const passes = ({ transparent, side, forceSinglePass }) => (transparent && side === this.THREE.DoubleSide && forceSinglePass === false) ? 2 : 1;

		this.scene.traverseVisible(object => {
			if(object.isMesh === true && crops.has(object) === false) {
				rest += MapSceneDetail.triangles(object.geometry) * (object.isInstancedMesh ? object.count : object.geometry.instanceCount ?? 1) * passes(object.material);
			}
		});

		this.room = MapSceneDetail.CEILING - rest;

		const weight = this.sources.reduce((sum, { mesh, full }) => sum + MapSceneDetail.triangles(full) * mesh.count, 0);

		// Une lecture en cours pendant un geste ne rend pas non plus leur forme pleine aux espèces allégées
		this.whole = this.lightened() ? (this.movedAt === null && weight <= this.room * MapSceneDetail.SLACK) : (weight <= this.room);

		for(const source of this.sources) {
			source.mesh.visible = this.whole;
			source.rows = this.whole ? [] : MapSceneDetail.rows(source.mesh);
			source.rise = this.whole ? 1 : MapSceneDetail.rise(source);
		}

		if(this.whole) {
			this.levels.clear();
			this.copies.forEach(({ mesh }) => mesh.visible = false);
		}

	}

	lightened() {
		return [...this.levels.values()].some(level => level > 0);
	}

	/**
	 * Les tronçons d'un maillage : des instances qui se suivent à moins de REACH mètres de la première, la taille de la plus grande et la
	 * hauteur de la première en part de son emprise.
	 */
	static rows(mesh) {

		const { array } = mesh.instanceMatrix;
		const rows = [];
		let row = null;

		// Des carrés plutôt que des racines : la boucle passe sur chaque pied de la structure, et la lecture la rejoue chaque jour
		for(let i = 0; i < mesh.count; i++) {

			const o = i * 16, x = array[o + 12], y = array[o + 13], z = array[o + 14];
			const wide = array[o] ** 2 + array[o + 1] ** 2 + array[o + 2] ** 2, tall = array[o + 4] ** 2 + array[o + 5] ** 2 + array[o + 6] ** 2;
			const size = Math.max(wide, tall);

			if(row === null || (x - row.x) ** 2 + (y - row.y) ** 2 + (z - row.z) ** 2 > MapSceneDetail.REACH ** 2) {
				row = { from: i, to: i, x, y, z, size, rise: Math.sqrt(tall / wide) || 1 };
				rows.push(row);
			}

			row.to = i + 1;
			row.size = Math.max(row.size, size);

		}

		rows.forEach(row => row.size = Math.sqrt(row.size));

		return rows;

	}

	/**
	 * La hauteur moyenne des pieds d'un maillage en part de leur emprise : un pied qui pousse monte plus vite qu'il ne s'élargit. Elle avance
	 * par pas, sans quoi chaque jour de lecture referait la forme éclaircie de chaque espèce.
	 */
	static rise({ rows, rises }) {

		const [sum, feet] = rows.reduce(([sum, feet], { from, to, rise }) => [sum + rise * (to - from), feet + to - from], [0, 0]);

		return 2 ** (Math.round(rises * Math.log2(sum / feet)) / rises);

	}

	/**
	 * Les pieds du tronçon dont la proportion est la plus proche de celle du maillage, le plus fourni à proportion égale, comme
	 * `crop.thinned()` les prend : en part de l'emprise du premier, autour de lui.
	 */
	static feet({ mesh, rows, rise }) {

		const { array } = mesh.instanceMatrix;
		const far = row => Math.abs(Math.log2(row.rise / rise));
		const { from, to } = rows.reduce((best, row) => (far(row) < far(best) || (far(row) === far(best) && row.to - row.from > best.to - best.from)) ? row : best);
		const length = (i, column) => Math.hypot(...array.subarray(i * 16 + column * 4, i * 16 + column * 4 + 3));
		const wide = length(from, 0);

		return Array.from({ length: to - from }, (_, k) => from + k).map(i => ({
			x: (array[i * 16 + 12] - array[from * 16 + 12]) / wide,
			z: (array[i * 16 + 14] - array[from * 16 + 14]) / wide,
			turn: Math.atan2(-array[i * 16 + 2], array[i * 16]),
			wide: length(i, 0) / wide,
			tall: length(i, 1) / wide
		}));

	}

	/**
	 * Vrai tant que l'écran reste dans ce que les copies portent. Une rotation tourne autour du milieu de l'écran : le bord du sol visible y
	 * glisse de sa distance à ce point.
	 */
	holds() {

		const { now, seen } = this;

		if(this.whole) {
			return true;
		}

		this.axis.set(0, 0, 1).applyQuaternion(now.turn);

		const swept = seen.turn.angleTo(now.turn) * (now.width + now.height / this.axis.y);
		const { x, y } = this.axis.subVectors(now.at, seen.at).applyQuaternion(this.back.copy(seen.turn).invert());

		return Math.max(Math.abs(x) + now.width - seen.width, Math.abs(y) + now.height - seen.height) + swept <= seen.width * MapSceneDetail.MARGIN;

	}

	/**
	 * Remplit les copies des tronçons à l'écran, chacune au cran que leur poids permet.
	 */
	cut(camera) {

		const { width, height } = this.now;

		MapSceneDetail.copy(this.now, this.seen);
		camera.updateMatrixWorld();

		const e = camera.matrixWorldInverse.elements;
		const middle = { x: (camera.left + camera.right) / 2, y: (camera.top + camera.bottom) / 2 };

		for(const source of this.sources) {

			source.kept = source.rows.filter(({ x, y, z, size }) => {
				const around = width * MapSceneDetail.MARGIN + MapSceneDetail.REACH + size;
				return Math.abs(e[0] * x + e[4] * y + e[8] * z + e[12] - middle.x) <= width + around && Math.abs(e[1] * x + e[5] * y + e[9] * z + e[13] - middle.y) <= height + around;
			});

			source.count = source.kept.reduce((sum, { from, to }) => sum + to - from, 0);

		}

		this.weigh();

		for(const { mesh } of this.copies.values()) {
			mesh.visible = false;
		}

		for(const source of this.sources) {
			if(source.count > 0) {
				this.fill(source);
			}
		}

		return this.sources.some(({ mesh }) => mesh.castShadow);

	}

	/**
	 * Le cran de chaque maillage, repris de l'image d'avant. L'espèce la plus lourde descend dès que l'écran passe le plafond, zoom arrière
	 * en cours compris, où garder les crans ferait dessiner plusieurs fois le plafond. Les espèces allégées remontent, la plus légère
	 * d'abord, la vue immobile seulement, pour qu'aucune forme ne change deux fois pendant un geste.
	 */
	weigh() {

		const weight = ({ source, level }) => source.count * this.rung(source, level).triangles;
		const rows = this.sources.map(source => ({ source, level: this.levels.get(source.key) ?? 0 }));
		const aim = this.room * MapSceneDetail.SLACK;
		let sum = 0;

		for(const row of rows) {
			row.weight = weight(row);
			sum += row.weight;
		}

		const turn = (row, level) => {
			sum -= row.weight;
			row.level = level;
			row.weight = weight(row);
			sum += row.weight;
		};

		if(sum > this.room) {

			const lower = new Set(rows);

			while(sum > aim && lower.size > 0) {

				const heaviest = [...lower].reduce((best, row) => (row.weight > best.weight) ? row : best);

				if(this.rung(heaviest.source, heaviest.level + 1) === null) {
					lower.delete(heaviest);
				} else {
					turn(heaviest, heaviest.level + 1);
				}

			}

		} else if(this.movedAt === null) {

			const higher = new Set(rows.filter(({ level }) => level > 0));
			const raised = ({ source, level }) => weight({ source, level: level - 1 });

			while(higher.size > 0) {

				const lightest = [...higher].reduce((best, row) => (raised(row) < raised(best)) ? row : best);

				if(sum - lightest.weight + raised(lightest) > aim) {
					higher.delete(lightest);
					continue;
				}

				turn(lightest, lightest.level - 1);

				if(lightest.level === 0) {
					higher.delete(lightest);
				}

			}

		}

		this.levels = new Map(rows.map(({ source, level }) => [source.key, level]));

	}

	/**
	 * Un cran d'un maillage : la forme pleine, puis la légère, la variante cuite de l'espèce ou de la forme de fruit, à défaut la moitié des
	 * triangles, puis ce que SHARES donne en dessous. Rend null sous le dernier. Le poids d'une forme éclaircie se connait d'avance, et
	 * elle ne se fait que pour le cran qui se dessine (`shape()`) : faire tous ceux que weigh() traverse arrêtait l'image près d'une seconde.
	 */
	rung({ key, full, shape, least }, level) {

		const { triangles } = MapSceneDetail;

		if(this.rungs.has(key) === false) {
			this.rungs.set(key, [{ geometry: full, triangles: triangles(full) }]);
		}

		const rungs = this.rungs.get(key);

		if(rungs.length === level) {

			const above = rungs[level - 1].triangles;
			const baked = (level === 1) ? this.lighter(key, shape) : null;

			// Une variante cuite peut peser moins que la moitié : la part qui la suit saute ce qui ne l'allégerait pas d'un cinquième
			const share = MapSceneDetail.SHARES.find(share => triangles(full) * share < above * .8) ?? 1;
			const kept = Math.max(least, Math.round(triangles(full) * share));

			if(baked !== null && triangles(baked) < above) {
				rungs.push({ geometry: baked, triangles: triangles(baked) });
			} else {
				rungs.push((kept < above) ? { geometry: null, thinned: new Map(), triangles: kept } : null);
			}

		}

		return rungs[level];

	}

	shape(source, level) {

		const { geometry, thinned, triangles } = this.rung(source, level);

		if(geometry !== null) {
			return geometry;
		}

		if(thinned.has(source.rise) === false) {
			thinned.set(source.rise, this.socle.crop.thinned(source.full, triangles, source.rise, source.blanket ? MapSceneDetail.feet(source) : null));
			this.open.add(thinned.get(source.rise));
		}

		return thinned.get(source.rise);

	}

	/**
	 * La variante légère d'un maillage, qui est sa forme pleine quand la cuisson n'en porte pas. Une espèce à la fois : toutes ensemble, elles
	 * arrêteraient la lecture le jour où la première s'allège.
	 */
	lighter(key, shape) {

		const { models, variants } = this.light;

		if(shape !== null) {
			this.light.shapes ??= this.socle.fruit.shapes({ light: true });
			return this.light.shapes.get(shape);
		}

		if(variants.has(key) === false) {

			const [, { species }] = [...this.crops.models].find(([slug]) => key === slug || key.startsWith(slug + '+'));

			for(const [slug, model] of this.socle.crop.models(this.socle.baked, [species], { light: true, flowers: MapSceneCrops.FLOWERING })) {
				models.set(slug, model);
				MapSceneCrops.variants(new Map([[slug, model]])).forEach((variant, name) => variants.set(name, variant));
			}

		}

		return variants.get(key).geometry;

	}

	/**
	 * Recopie les tronçons à l'écran d'un maillage dans sa copie.
	 */
	fill(source) {

		const { key, mesh, kept, count } = source;
		const geometry = this.shape(source, this.levels.get(key) ?? 0);
		const old = this.copies.get(key) ?? null;

		// Un maillage tient sa géométrie d'un bout à l'autre : un autre cran en demande un neuf, que pool() ne fait que faute de place
		const copy = this.socle.crop.pool(this.crops.parent, this.material(mesh.material, geometry), { geometry }, count, (old === null || old.geometry === geometry) ? old : { ...old, capacity: 0 });

		copy.geometry = geometry;
		copy.mesh.visible = true;
		copy.mesh.count = count;
		copy.mesh.castShadow = mesh.castShadow;
		copy.mesh.receiveShadow = mesh.receiveShadow;

		if(mesh.instanceColor !== null && copy.mesh.instanceColor === null) {
			copy.mesh.instanceColor = new this.THREE.InstancedBufferAttribute(new Float32Array(copy.capacity * 3), 3);
		}

		const { instanceTint = null, instanceLeaf = null } = mesh.geometry.attributes;

		for(const [from, to] of [[mesh.instanceMatrix, copy.mesh.instanceMatrix], [mesh.instanceColor, copy.mesh.instanceColor], [instanceTint, copy.tints], [instanceLeaf, copy.leaf]]) {

			if(from === null) {
				continue;
			}

			let at = 0;

			for(const row of kept) {
				to.array.set(from.array.subarray(row.from * from.itemSize, row.to * from.itemSize), at);
				at += (row.to - row.from) * from.itemSize;
			}

			// Seuls les pieds gardés partent sur la carte graphique, pas la place que le maillage tient en réserve
			to.clearUpdateRanges();
			to.addUpdateRange(0, at);
			to.needsUpdate = true;

		}

		this.copies.set(key, copy);

	}

	material(material, geometry) {

		if(this.open.has(geometry) === false || material.side === this.THREE.DoubleSide) {
			return material;
		}

		if(this.materials.has(material) === false) {

			const open = MapSceneDecor.tinted(material, material.color);

			open.side = this.THREE.DoubleSide;

			this.materials.set(material, open);

		}

		return this.materials.get(material);

	}

	dispose() {

		for(const { mesh } of this.copies.values()) {
			mesh.dispose();
		}

		for(const geometry of this.open) {
			geometry.dispose();
		}

		MapSceneCrops.disposeModels(this.light.models);

		for(const shape of this.light.shapes?.values() ?? []) {
			shape.userData.map?.dispose();
			shape.dispose();
		}

		for(const material of this.materials.values()) {
			material.dispose();
		}

	}

}

/**
 * La fiche d'une planche ou d'une série choisie sur la scène, en lecture seule, écrite d'après le plan déjà descendu. Ses libellés
 * viennent de la vue (`SceneUi::getSheet()`), prêts à recevoir leurs valeurs ; un nom saisi par l'utilisateur ne s'écrit que par
 * `textContent`.
 */
class MapSceneSheet {

	constructor({ container, texts, plan, crops, weekText, chosen, closed }) {

		this.element = container.qs('[data-scene-sheet]');
		this.kind = this.element.qs('[data-scene-sheet-kind]');
		this.title = this.element.qs('[data-scene-sheet-title]');
		this.open = this.element.qs('[data-scene-sheet-open]');
		this.body = this.element.qs('[data-scene-sheet-body]');

		this.texts = texts;
		this.plan = plan;
		this.crops = crops;
		this.weekText = weekText;

		// La fiche d'une série est celle du plan d'assolement
		this.seriesSheet = new SeriesSheet({ texts, plan, stage: crops.stage });

		this.series = new Map(plan.series.map(series => [series.id, series]));
		this.beds = new Map(plan.beds.map(bed => [bed.id, bed]));
		this.plots = new Map(plan.plots.map(plot => [plot.id, plot]));

		this.placesByBed = new Map();

		for(const place of plan.places) {
			MapScene.push(this.placesByBed, place.bed, place);
		}

		this.target = null;

		this.onClick = event => {

			const link = event.target.closest('[data-sheet-series]');

			if(link !== null) {
				chosen({ kind: 'series', id: Number(link.dataset.sheetSeries), bed: this.target?.bed ?? null });
			}

		};

		this.onClose = () => closed();

		this.body.addEventListener('click', this.onClick);
		this.element.qs('[data-scene-sheet-close]').addEventListener('click', this.onClose);

	}

	/**
	 * Montre la cible `{ kind, id, bed }` au jour `date`, ou cache la fiche sans cible.
	 */
	show(target, date) {

		this.target = target;
		this.element.classList.toggle('hide', target === null);

		if(target === null) {
			return;
		}

		this.body.replaceChildren();

		if(target.kind === 'series') {
			this.showSeries(this.series.get(target.id), date);
		} else {
			this.showBed(this.beds.get(target.id), date);
		}

	}

	showBed(bed, date) {

		const plot = this.plots.get(bed.plot);
		const kind = bed.zoneFill ? 'zone' : (bed.plotFill ? 'plot' : 'bed');

		this.kind.textContent = this.texts.kind[kind];
		this.title.textContent = bed.name ?? plot.name;
		this.open.classList.add('hide');

		const rows = SeriesSheet.rows(this.body);

		SeriesSheet.stack(rows, this.texts.place, this.seriesSheet.placeName(bed), false);

		if(bed.length !== null && bed.width !== null) {
			SeriesSheet.row(rows, this.texts.size, this.texts.sizeValue.replace('{length}', MapSceneSheet.number(bed.length)).replace('{width}', MapSceneSheet.number(bed.width / 100)));
		}

		const series = [...new Set((this.placesByBed.get(bed.id) ?? []).map(place => place.series))]
			.map(id => this.series.get(id))
			.sort((a, b) => (a.start ?? '').localeCompare(b.start ?? ''));

		// Les séries suivent l'emplacement dans la même liste, sous le libellé de leur saison : une seconde liste poserait un
		// second filet contre le premier. La saison montrée a toujours le sien, les voisines seulement quand elles occupent la planche
		const seasons = [...new Set([this.plan.season, ...series.map(item => item.season)])].sort((a, b) => a - b);

		for(const season of seasons) {

			const items = series.filter(item => item.season === season);

			rows.append(SeriesSheet.label(this.texts.seasonSeries.replace('{season}', season)));

			if(items.length === 0) {
				SeriesSheet.row(rows, this.texts.noSeries);
			}

			for(const item of items) {

				const link = document.createElement('a');
				link.dataset.sheetSeries = item.id;
				link.append(this.mark(item), item.name);

				SeriesSheet.row(rows, link, this.span(item));

			}

		}

	}

	showSeries(series, date) {

		this.kind.textContent = this.texts.kind.series.replace('{season}', series.season);
		this.title.replaceChildren(this.mark(series), series.name);
		this.open.classList.remove('hide');
		this.open.qs('a').href = this.element.dataset.seriesUrl.replace('{id}', series.id);

		this.seriesSheet.render(this.body, series.id, date);

	}

	// La couleur de la série sur sa planche et dans la clé. Une série sans dates n'est pas dans la scène, sa première culture donne la sienne
	mark(series) {
		return SeriesSheet.mark(this.crops.series.get(series.id)?.color ?? series.cultivations[0]?.color ?? null);
	}

	// Une date absente du plan se dit « non saisie », jamais « snull »
	span(series) {

		const timeline = this.crops.series.get(series.id)?.timeline ?? null;
		const start = timeline?.planned.start ?? series.start;
		const end = timeline?.planned.end ?? series.stop;

		if(start !== null && end !== null) {
			return this.texts.weekRange.replace('{from}', this.weekText(start)).replace('{to}', this.weekText(end));
		}

		if(end !== null) {
			return this.texts.until.replace('{week}', this.weekText(end));
		}

		return (start !== null) ? this.texts.since.replace('{week}', this.weekText(start)) : this.texts.undated;

	}

	static number(value) {
		return visibleThousands(value.toLocaleString(document.documentElement.lang || 'fr', { maximumFractionDigits: 2 }));
	}

	dispose() {
		this.body.removeEventListener('click', this.onClick);
		this.element.qs('[data-scene-sheet-close]').removeEventListener('click', this.onClose);
		this.element.classList.add('hide');
	}

}

/**
 * La bâche levée : l'abri sous la souris laisse voir ses cultures, sa bâche s'effaçant en FADE millisecondes. Chaque abri
 * a son matériau, clone du matériau commun, qui garde l'opacité de repos. Le rayon ne vise que les bâches, et seulement à
 * l'image qui suit un mouvement : une vue d'ensemble compte des milliers de plants à toucher. Un écran tactile n'a pas de survol : un
 * toucher sur une bâche hors d'une planche la lève jusqu'au toucher suivant ailleurs, un toucher sur une planche garde son rôle.
 */
class MapSceneFilms {

	static LIFTED = .12;
	static FADE = 200;

	constructor(THREE, canvas, camera, picks) {

		this.THREE = THREE;
		this.canvas = canvas;
		this.camera = camera;
		this.shelters = [];
		this.raycaster = new THREE.Raycaster();

		this.pointer = null;
		this.hovered = null;
		this.touched = null;
		this.touch = null;
		this.at = null;

		// Un glissé fait tourner la vue : l'abri levé le reste jusqu'au lâcher, au lieu de clignoter sous le pointeur
		this.onMove = event => {
			if(event.pointerType !== 'touch') {
				this.pointer = (event.buttons === 0) ? { x: event.clientX, y: event.clientY } : null;
			}
		};

		this.onLeave = event => {
			if(event.pointerType !== 'touch') {
				this.pointer = null;
				this.hovered = null;
			}
		};

		this.onDown = event => {
			if(event.pointerType === 'touch') {
				this.touch = { x: event.clientX, y: event.clientY };
			}
		};

		this.onUp = event => {

			if(event.pointerType !== 'touch' || this.touch === null || Math.hypot(event.clientX - this.touch.x, event.clientY - this.touch.y) > MapScene.CLICK_PX) {
				return;
			}

			this.touch = null;

			const shelter = this.under(event.clientX, event.clientY);

			if(shelter !== null && picks(event) === false) {
				this.touched = shelter;
			} else if(shelter !== this.touched) {
				this.touched = null;
			}

		};

		canvas.addEventListener('pointermove', this.onMove);
		canvas.addEventListener('pointerleave', this.onLeave);
		canvas.addEventListener('pointerdown', this.onDown);
		canvas.addEventListener('pointerup', this.onUp);

	}

	/**
	 * Un abri de plus, avec le matériau de sa bâche. L'appelant pose ses bâches dans `meshes`, et dans `pieces` tout ce qui le
	 * dessine, que MapSceneRuins masque d'un bloc.
	 */
	add(film) {

		const shelter = { film: film.clone(), rest: film.opacity, meshes: [], pieces: [], rectangle: null, base: 0, lift: 0 };
		this.shelters.push(shelter);

		return shelter;

	}

	under(x, y) {

		const box = this.canvas.getBoundingClientRect();

		this.raycaster.setFromCamera(new this.THREE.Vector2((x - box.left) / box.width * 2 - 1, 1 - (y - box.top) / box.height * 2), this.camera());

		// Le rayon traverse ce qui est masqué : un abri en ruines ne se lève plus
		const hit = this.raycaster.intersectObjects(this.shelters.flatMap(shelter => shelter.meshes).filter(mesh => mesh.visible), false)[0] ?? null;

		return (hit === null) ? null : this.shelters.find(shelter => shelter.meshes.includes(hit.object));

	}

	frame(time) {

		const dt = (this.at === null) ? 0 : time - this.at;
		this.at = time;

		if(this.pointer !== null) {
			this.hovered = this.under(this.pointer.x, this.pointer.y);
			this.pointer = null;
		}

		for(const shelter of this.shelters) {

			const lift = Math.min(1, Math.max(0, shelter.lift + ((shelter === this.hovered || shelter === this.touched) ? 1 : -1) * dt / MapSceneFilms.FADE));

			if(lift === shelter.lift) {
				continue;
			}

			shelter.lift = lift;
			shelter.film.opacity = shelter.rest + (MapSceneFilms.LIFTED - shelter.rest) * lift;

		}

	}

	dispose() {

		this.canvas.removeEventListener('pointermove', this.onMove);
		this.canvas.removeEventListener('pointerleave', this.onLeave);
		this.canvas.removeEventListener('pointerdown', this.onDown);
		this.canvas.removeEventListener('pointerup', this.onUp);

		for(const shelter of this.shelters) {
			shelter.film.dispose();
		}

	}

}

/**
 * L'éclat d'une série qui sort pendant la lecture de l'année : des étincelles au-dessus de sa planche. Des points, pas des
 * triangles : un seul appel de dessin, MAX étincelles au plus à la fois, écrites en anneau. Le mouvement est dans le nuanceur, une
 * image ne coûte que l'heure passée en uniforme, et hors d'un éclat l'objet n'est pas dessiné.
 */
class MapSceneSparks {

	static MAX = 600;
	static LIFE = .75;
	static PER_SEGMENT = 40;
	// La hauteur sur laquelle les étincelles partent, en mètres : celle d'un plant de légume adulte
	static SPREAD = .5;

	constructor(THREE, parent) {

		this.parent = parent;
		this.next = 0;
		this.until = 0;
		this.random = MapSceneCrops.random(77);

		this.geometry = new THREE.BufferGeometry();
		this.geometry.setAttribute('position', new THREE.BufferAttribute(new Float32Array(MapSceneSparks.MAX * 3), 3));
		// Par étincelle : l'instant de départ, la montée en mètres, la taille en mètres, une graine
		this.geometry.setAttribute('spark', new THREE.BufferAttribute(new Float32Array(MapSceneSparks.MAX * 4).fill(-10), 4));

		this.material = new THREE.ShaderMaterial({
			transparent: true,
			depthWrite: false,
			uniforms: { uTime: { value: 0 }, uLife: { value: MapSceneSparks.LIFE }, uPixels: { value: 1 } },
			vertexShader: `
				attribute vec4 spark;
				uniform float uTime, uLife, uPixels;
				varying float vFade;
				void main() {
					float t = (uTime - spark.x) / uLife, alive = step(0., t) * step(t, 1.);
					float rise = 1. - (1. - t) * (1. - t);
					vec3 p = position + vec3(sin(spark.w * 40. + t * 5.) * .12, spark.y * rise, cos(spark.w * 31. + t * 4.) * .12);
					vFade = alive * sin(3.1416 * min(1., t * 1.15));
					gl_Position = projectionMatrix * modelViewMatrix * vec4(p, 1.);
					gl_PointSize = alive * spark.z * uPixels * (.6 + .4 * sin(3.1416 * t));
				}`,
			fragmentShader: `
				varying float vFade;
				void main() {
					vec2 c = gl_PointCoord - .5;
					// Une étoile à quatre branches sur un halo rond
					float halo = smoothstep(.5, .05, length(c)), star = smoothstep(.06, 0., abs(c.x) * abs(c.y) * 8.) * smoothstep(.5, .1, length(c));
					gl_FragColor = vec4(mix(vec3(1., .93, .62), vec3(1.), star), vFade * max(halo * .55, star));
				}`
		});

		this.points = new THREE.Points(this.geometry, this.material);
		this.points.frustumCulled = false;
		this.points.visible = false;
		this.points.renderOrder = 30;

		// La taille d'un point se donne en pixels de la cible du rendu, qui n'est pas toujours l'écran
		this.points.onBeforeRender = (renderer, scene, camera) => {
			const height = renderer.getRenderTarget()?.height ?? renderer.domElement.height;
			this.material.uniforms.uPixels.value = height * camera.zoom / (camera.top - camera.bottom);
			this.material.uniforms.uTime.value = performance.now() / 1000;
		};

		parent.add(this.points);

	}

	/**
	 * Un éclat le long de la portion `{ center, angle, length, width, top }` d'une planche, en coordonnées du plan.
	 */
	burst(segment) {

		const now = performance.now() / 1000;
		const count = Math.max(8, Math.min(MapSceneSparks.PER_SEGMENT, Math.round(segment.length * 4)));
		const position = this.geometry.attributes.position;
		const spark = this.geometry.attributes.spark;
		const along = { x: Math.cos(segment.angle), z: -Math.sin(segment.angle) };
		const across = { x: -along.z, z: along.x };

		for(let i = 0; i < count; i++) {

			const a = (this.random() - .5) * segment.length;
			const b = (this.random() - .5) * segment.width;
			const k = this.next;

			this.next = (this.next + 1) % MapSceneSparks.MAX;

			position.setXYZ(k, segment.center.x + along.x * a + across.x * b, segment.top + .1 + this.random() * MapSceneSparks.SPREAD, -segment.center.n + along.z * a + across.z * b);
			spark.setXYZW(k, now + this.random() * .18, .6 + this.random() * 1.4, .35 + this.random() * .45, this.random());

		}

		position.needsUpdate = true;
		spark.needsUpdate = true;

		this.until = now + MapSceneSparks.LIFE + .2;
		this.points.visible = true;

	}

	frame() {
		if(this.points.visible && performance.now() / 1000 > this.until) {
			this.points.visible = false;
		}
	}

	dispose() {
		this.parent.remove(this.points);
		this.geometry.dispose();
		this.material.dispose();
	}

}

/**
 * Les bulles de récolte de la lecture de l'année : une par série et par semaine, qui porte son total de la semaine dans
 * chaque unité et sort le lundi. Elle tient tant que la scène montre sa semaine, pour se lire à la pause.
 */
class MapSceneBubbles {

	// Au plus quatre bulles à la fois, les séries qui remplissent le plus de caisses : davantage couvrirait la scène
	static MAX = 4;

	// Ce qu'une caisse contient de chaque unité, pour ranger des récoltes d'unités différentes
	static CRATE = { kg: 20, bunch: 30, unit: 40 };

	// L'écart gardé entre deux bulles, en pixels : collées, deux bulles voisines se liraient comme une seule
	static GAP = 8;

	/**
	 * Le décalage `{ x, y }` de chaque bulle d'une semaine, en pixels, pour qu'aucune n'en couvre une autre, ne sorte du canevas
	 * `room` ni ne passe sous un panneau de `covers` : `boxes` sont leurs rectangles, de la plus grosse récolte à la plus petite.
	 * Ramenée entre les bords, la bulle passe au-dessus de ce qu'elle couvre, ou dessous faute de place en haut. Sans place, ou
	 * l'ancre hors du canevas, elle rend `null` et ne repousse aucune voisine, comme au-delà de MAX. Un rectangle vide est
	 * celui d'une bulle que la page ne montre pas (mode photo) : elle ne bouge pas.
	 */
	static stack(boxes, gap, room, covers) {

		const placed = covers
			.filter(([left, , right]) => right > left)
			.map(([left, top, right, bottom]) => ({ left, top, right, bottom }));
		const fits = (top, bottom) => top >= room.top + gap && bottom <= room.bottom - gap;

		return boxes.map(({ left, right, top, bottom }) => {

			if(right <= left) {
				return { x: 0, y: 0 };
			}

			// Une ancre hors du canevas est celle d'une série que la vue ne montre pas : ramenée au bord, sa bulle se lirait sur une autre
			if((left + right) / 2 < room.left || (left + right) / 2 > room.right || bottom < room.top || bottom > room.bottom) {
				return null;
			}

			const x = Math.max(room.left + gap - left, Math.min(0, room.right - gap - right));
			const height = bottom - top;
			const covering = (rise, sink) => placed.find(box => left + x < box.right + gap && right + x > box.left - gap && rise < box.bottom + gap && sink > box.top - gap);

			// En montant comme en descendant, le bord qui avance prend exactement la valeur à laquelle la comparaison juge la bulle
			// dégagée : recalculé par différence, il peut rester sous la voisine d'une fraction de pixel, et la boucle ne finirait pas
			let sink = Math.min(bottom, room.bottom - gap);
			let rise = sink - height;
			let other;

			while((other = covering(rise, sink))) {
				sink = other.top - gap;
				rise = sink - height;
			}

			if(fits(rise, sink) === false) {

				rise = Math.max(top, room.top + gap);
				sink = rise + height;

				while((other = covering(rise, sink))) {
					rise = other.bottom + gap;
					sink = rise + height;
				}

				if(fits(rise, sink) === false) {
					return null;
				}

			}

			placed.push({ left: left + x, right: right + x, top: rise, bottom: sink });

			return { x, y: rise - top };

		});

	}

	constructor(addons, parent, canvas, covers, geometry) {
		this.addons = addons;
		this.parent = parent;
		this.canvas = canvas;
		this.covers = covers;
		this.geometry = geometry;
		this.shown = [];
		this.week = null;
		this.loose = false;
	}

	/**
	 * `weeks` : `[{ at: { x, n }, harvests }]`, une entrée par série récoltée dans la semaine `week`.
	 */
	show(week, weeks, texts) {

		this.hold(week);

		// Un geste un lundi de lecture redemande la semaine : reposée, une bulle couvrirait sa jumelle
		if(this.shown.length > 0) {
			return;
		}

		const crates = harvests => harvests.reduce((sum, harvest) => sum + harvest.quantity / MapSceneBubbles.CRATE[harvest.unit], 0);

		for(const { at, harvests } of weeks.sort((a, b) => crates(b.harvests) - crates(a.harvests)).slice(0, MapSceneBubbles.MAX)) {

			const bubble = document.createElement('span');
			bubble.className = 'map-scene-label map-scene-label-plot map-scene-gain';
			bubble.innerHTML = Lime.Asset.icon('basket2');
			bubble.append(' +'+ SeriesSheet.quantities(texts, harvests));
			// Cachée jusqu'à ce que `frame()` lui ait trouvé sa place, sinon elle couvrirait une voisine le temps d'une image
			bubble.style.visibility = 'hidden';

			const element = document.createElement('div');
			element.append(bubble);

			const label = new this.addons.CSS2DObject(element);
			label.position.set(at.x, this.geometry.height(at.x, at.n) + 1.5, -at.n);

			this.parent.add(label);
			this.shown.push({ label, bubble, shift: 0, lift: 0, placed: false });

		}

	}

	hold(week) {

		if(this.week === week) {
			return;
		}

		// CSS2DRenderer laisse en place l'élément d'un objet retiré de la scène : il se retire à la main
		for(const { label } of this.shown) {
			this.parent.remove(label);
			label.element.remove();
		}

		this.shown = [];
		this.week = week;

	}

	// Un geste de caméra terminé, ou le canevas ou un panneau qui change de taille : les décalages posés sur l'ancienne vue ne
	// séparent plus les bulles ni ne les gardent dans la zone visible
	loosen() {
		this.loose = true;
	}

	/**
	 * `moving` dit si la caméra a bougé à cette image : après un geste, l'amortissement et la molette la déplacent encore, et les
	 * bulles ne se replacent qu'une fois la caméra arrêtée.
	 */
	frame(moving) {

		if(this.loose && moving === false) {

			this.loose = false;

			for(const shown of this.shown) {
				shown.placed = false;
			}

		}

		// Une bulle se mesure à l'image qui suit sa pose par CSS2DRenderer, avec les autres de sa semaine : toutes les mesures, puis
		// toutes les écritures. Elle monte par `translate`, que l'animation de sa montée, sur `transform`, ne réécrit pas ; une bulle
		// replacée se mesure sans le décalage qu'elle porte déjà, que le rectangle compte. Le canevas ne se lit que s'il y a une bulle
		// à placer : sa lecture forcerait sinon une mise en page à chaque image
		const fresh = this.shown.filter(shown => shown.placed === false && shown.bubble.isConnected);

		if(fresh.length === 0) {
			return;
		}

		const origin = this.canvas.getBoundingClientRect();
		const boxes = fresh.map(({ bubble, shift, lift }) => {
			// Le rectangle compte la montée à l'instant de la mesure, souvent à son début : la bulle se place là où la montée l'amène
			const style = getComputedStyle(bubble);
			const rise = parseFloat(style.getPropertyValue('--map-scene-gain-rise')) - new DOMMatrixReadOnly(style.transform).m42;
			const { left, right, top, bottom } = bubble.getBoundingClientRect();
			return { left: left - shift - origin.left, right: right - shift - origin.left, top: top - lift + rise - origin.top, bottom: bottom - lift + rise - origin.top };
		});

		// Une bulle sans place reste cachée et compte pour placée : elle ne se remesure qu'au prochain geste de caméra ou changement
		// de taille, quand la vue a pu lui en faire une
		MapSceneBubbles.stack(boxes, MapSceneBubbles.GAP, { left: 0, top: 0, right: origin.width, bottom: origin.height }, this.covers()).forEach((position, index) => {

			if(position === null) {
				fresh[index].bubble.style.visibility = 'hidden';
			} else {
				fresh[index].bubble.style.translate = position.x +'px '+ position.y +'px';
				fresh[index].bubble.style.visibility = '';
				fresh[index].shift = position.x;
				fresh[index].lift = position.y;
			}

			fresh[index].placed = true;

		});

	}

	dispose() {
		this.hold(null);
	}

}

/**
 * Le ciel et la direction du soleil, le glissement de la lumière d'une semaine à l'autre pendant la lecture, le survol
 * d'ouverture et les rafales qui balaient les cultures, repris du prototype de la scène.
 */
class MapSceneAmbience {

	// Le haut du ciel garde le rapport qu'avaient entre eux les deux tons du ciel de jour du prototype ; l'horizon est le ciel de la
	// saison
	static SKY_TOP = '#bfe2f6';
	static SKY_HORIZON = '#cfe8f5';

	// La scène n'a pas d'heure : le soleil prend l'azimut de 10 h, heure solaire du lieu, à la hauteur que la saison lui donne.
	// L'heure légale ferait sauter l'azimut d'une heure aux deux changements d'heure, et l'ombre tournerait d'un jour à l'autre
	static SUN_HOUR = 10;
	static SUN_DISTANCE = 600;

	static GLIDE_MS = 600;

	static INTRO_MS = 3000;
	static INTRO_TURN = -.6;
	static INTRO_GESTURES = ['pointerdown', 'wheel', 'keydown', 'touchstart'];

	// La rafale du prototype, .29, calmée aux deux tiers comme le balancement (`MapScene.WIND_SWAY`)
	static GUST = .29 * .67;
	static GUST_DIRECTION = [.94, .34];

	// Entre deux rafales, un arbre et une haie gardent LEAN_REST de leur penchant ; un arbre nu, qui n'a plus que ses branches, ne prend
	// que LEAN_BARE du vent
	static LEAN_REST = .16;
	static LEAN_BARE = .35;

	constructor(THREE, scene, plan) {

		this.THREE = THREE;
		this.scene = scene;
		this.center = plan.center;

		this.canvas = document.createElement('canvas');
		this.canvas.width = 2;
		this.canvas.height = 256;

		this.texture = new THREE.CanvasTexture(this.canvas);
		this.texture.colorSpace = THREE.SRGBColorSpace;

		scene.background = this.texture;

		const top = new THREE.Color(MapSceneAmbience.SKY_TOP);
		const horizon = new THREE.Color(MapSceneAmbience.SKY_HORIZON);
		this.topRatio = new THREE.Color(top.r / horizon.r, top.g / horizon.g, top.b / horizon.b);

		this.top = new THREE.Color();
		this.horizon = new THREE.Color();
		this.painted = null;

		// La bâche d'abri du prototype, blanche et sans ombrage : elle se lit sur toutes les herbes, et son ossature la dessine
		this.film = new THREE.MeshBasicMaterial({ color: '#ffffff', transparent: true, opacity: .32, side: THREE.DoubleSide, depthWrite: false });
		this.arches = new THREE.LineBasicMaterial({ color: '#9aa7b4' });

		this.gustForce = { value: 0 };
		this.gustDirection = { value: new THREE.Vector2(...MapSceneAmbience.GUST_DIRECTION) };
		this.windiness = .5;

		this.glide = null;
		this.week = null;
		this.flight = null;
		this.stopIntro = () => this.landIntro();

	}

	/**
	 * Le dégradé du ciel, de son haut à l'horizon. La toile ne se repeint que si l'une des deux couleurs change.
	 */
	paint(top, horizon) {

		this.top.copy(top);
		this.horizon.copy(horizon);

		const key = top.getHexString() + horizon.getHexString();

		if(key === this.painted) {
			return;
		}

		this.painted = key;

		const context = this.canvas.getContext('2d');
		const gradient = context.createLinearGradient(0, 0, 0, 256);
		gradient.addColorStop(0, '#' + top.getHexString());
		gradient.addColorStop(.8, '#' + horizon.getHexString());
		gradient.addColorStop(1, '#' + horizon.getHexString());
		context.fillStyle = gradient;
		context.fillRect(0, 0, 2, 256);

		this.texture.needsUpdate = true;

	}

	/**
	 * Le ciel d'une saison, `sky` en composantes : l'horizon, et le haut qui en garde le rapport du ciel de jour.
	 */
	sky(sky) {

		const horizon = new this.THREE.Color().setRGB(...sky);
		const top = horizon.clone().multiply(this.topRatio);

		this.paint(top, horizon);

	}

	/**
	 * La direction du soleil à SUN_HOUR ce jour-là, à la hauteur que la saison donne à `offset`, en vecteur de SUN_DISTANCE mètres.
	 */
	sun(date, offset) {

		const [year, month, day] = date.split('-').map(Number);
		const [lng, lat] = this.center;
		// L'heure solaire moyenne avance sur l'heure universelle d'une heure tous les 15° de longitude vers l'est
		const { azimuth } = MapSceneAmbience.sunPosition(Date.UTC(year, month - 1, day) + (MapSceneAmbience.SUN_HOUR - lng / 15) * 3600000, lat, lng);
		const altitude = Math.atan2(offset.y, Math.hypot(offset.x, offset.z));

		const direction = new this.THREE.Vector3(-Math.sin(azimuth) * Math.cos(altitude), Math.sin(altitude), Math.cos(azimuth) * Math.cos(altitude));

		return direction.normalize().multiplyScalar(MapSceneAmbience.SUN_DISTANCE);

	}

	/**
	 * La position du soleil en radians, azimut compté depuis le sud vers l'ouest, d'après les formules de SunCalc.
	 */
	static sunPosition(time, lat, lng) {

		const rad = Math.PI / 180;
		const e = rad * 23.4397;
		const d = time / 86400000 - .5 + 2440588 - 2451545;
		const M = rad * (357.5291 + .98560028 * d);
		const L = M + rad * (1.9148 * Math.sin(M) + .02 * Math.sin(2 * M) + .0003 * Math.sin(3 * M)) + rad * 102.9372 + Math.PI;
		const declination = Math.asin(Math.sin(e) * Math.sin(L));
		const ascension = Math.atan2(Math.sin(L) * Math.cos(e), Math.cos(L));
		const H = rad * (280.16 + 360.9856235 * d) + rad * lng - ascension;
		const phi = rad * lat;

		return {
			azimuth: Math.atan2(Math.sin(H), Math.cos(H) * Math.sin(phi) - Math.tan(declination) * Math.cos(phi)),
			altitude: Math.asin(Math.sin(phi) * Math.sin(declination) + Math.cos(phi) * Math.cos(declination) * Math.cos(H))
		};

	}

	/**
	 * Appelé avant que la lumière d'un jour ne se pose. Pendant la lecture, un changement de semaine glisse de la lumière montrée à
	 * la nouvelle en GLIDE_MS à la vitesse Normale : l'état montré se prend ici, le nouveau à l'image suivante. Un autre jour de la même semaine pendant un
	 * glissement en change seulement l'arrivée, et toute autre lumière posée hors de la lecture l'annule.
	 */
	prepare(week, playing, speed, lights) {

		this.windiness = MapSceneAmbience.windiness(week);

		if(playing && this.week !== null && week !== this.week) {
			this.glide = { from: this.state(lights), to: null, start: null, duration: MapSceneAmbience.GLIDE_MS / speed, lights };
		} else if(playing && this.glide !== null) {
			this.glide.to = null;
		} else {
			this.glide = null;
		}

		this.week = week;

	}

	// Le vent de la semaine, tiré comme le temps qu'il fait au prototype (`weatherOf`) : le second tirage de sa graine
	static windiness(week) {

		const r = MapSceneCrops.random(week * 7919 + 13);
		r();

		return .25 + r() * .75;

	}

	// Les herbes des parcelles glissent avec celle de la structure : leur rapport à elle change d'une semaine à l'autre, et posé d'un
	// coup sur une couleur qui glisse encore, il ferait sauter la teinte d'une herbe hors saison au début de chaque glissade
	state({ sun, hemisphere, ground, grassRatio }) {
		return {
			sun: sun.intensity, sunColor: sun.color.clone(),
			hemisphere: hemisphere.intensity, hemisphereColor: hemisphere.color.clone(), hemisphereGround: hemisphere.groundColor.clone(),
			top: this.top.clone(), horizon: this.horizon.clone(),
			ground: ground.color.clone(), grassRatio: grassRatio.map(ratio => ratio.clone())
		};
	}

	blend(a, b, k, { sun, hemisphere, ground, grassRatio }) {

		sun.intensity = a.sun + (b.sun - a.sun) * k;
		sun.color.copy(a.sunColor).lerp(b.sunColor, k);
		hemisphere.intensity = a.hemisphere + (b.hemisphere - a.hemisphere) * k;
		hemisphere.color.copy(a.hemisphereColor).lerp(b.hemisphereColor, k);
		hemisphere.groundColor.copy(a.hemisphereGround).lerp(b.hemisphereGround, k);
		ground.color.copy(a.ground).lerp(b.ground, k);
		grassRatio.forEach((ratio, rank) => ratio.copy(a.grassRatio[rank]).lerp(b.grassRatio[rank], k));

		this.paint(a.top.clone().lerp(b.top, k), a.horizon.clone().lerp(b.horizon, k));

	}

	/**
	 * Le survol d'ouverture : la vue part dézoomée et tournée, et rejoint en trois secondes le cadrage d'ouverture. Le premier geste
	 * pose ce cadrage et rend la main : arrêtée en vol, la vue garderait un angle et un zoom que personne n'a choisis. Le zoom ne
	 * descend pas sous le plancher que MapControls impose à chaque image.
	 *
	 * Le même vol sert à `MapScene.zoomTo()` : `zoom` est le zoom d'arrivée, `from` le départ en part de ce zoom, `turn` l'angle du
	 * départ, nul quand la vue ne tourne pas, et `slide` ce dont elle se déplace alors. `floor` est le plancher du départ, qu'un
	 * cadrage refait pendant le survol emmène avec lui (`refitWhole()`), et `least` celui que retrouve une vue qui se rapproche. Un vol
	 * qui tourne part d'une caméra déjà posée à son arrivée : elle y reste si l'utilisateur a demandé moins d'animations. `start` est
	 * l'heure d'un vol parti vers une autre arrivée, que celui-ci continue.
	 */
	startIntro(camera, controls, { zoom = camera.zoom, from = .5, turn = MapSceneAmbience.INTRO_TURN, slide = null, least = zoom, floor = controls.minZoom, start = null } = {}) {

		if(turn !== 0 && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
			return;
		}

		this.flight = { camera, controls, target: controls.target.clone(), offset: camera.position.clone().sub(controls.target), zoom, from, turn, slide, slid: 0, least, floor, start, turned: new this.THREE.Vector3() };

		if(this.returning === false) {
			MapSceneAmbience.INTRO_GESTURES.forEach(type => window.addEventListener(type, this.stopIntro, true));
		}

	}

	// Le survol d'ouverture tant qu'il dure, que la faune attend pour choisir ses places. Un vol qui ne tourne pas ne la retient pas
	get intro() {
		return (this.flight !== null && this.flight.turn !== 0) ? this.flight : null;
	}

	// La vue va vers le cadrage choisi dans la liste sans reculer (`MapScene.reframe()`), le paysage éteint, ou allumé quand il tient de plus
	// près. Aucun geste n'arrête ce vol, qui la laisserait sous le plancher du zoom : l'utilisateur garde ce que le vol ne tient pas
	get returning() {
		return (this.flight !== null && this.flight.turn === 0 && this.flight.from <= MapScene.ROUNDING);
	}

	/**
	 * Le survol cède la place au premier geste ou à un cadrage demandé par le code : la vue reprend l'orientation et le zoom où il
	 * l'aurait posée, et le geste ou le cadrage partent d'elle plutôt que d'une vue prise en plein vol. Un vol qui ne tourne pas
	 * s'arrête où il est, et le plancher qu'il emmenait se pose à sa place.
	 */
	landIntro() {

		const flight = this.flight;

		if(flight === null) {
			return;
		}

		const { camera, controls } = flight;

		if(flight.turn !== 0) {

			camera.position.copy(flight.target).add(flight.offset);
			camera.zoom = Math.max(flight.floor, controls.minZoom, flight.zoom);
			camera.lookAt(flight.target);
			camera.updateProjectionMatrix();

		} else if(this.returning) {
			controls.minZoom = flight.least;
		}

		this.endIntro();

	}

	// Le vol se pose d'un coup là où il allait
	settle() {

		const { flight } = this;

		if(flight !== null) {
			flight.start = -Infinity;
			this.fly(0, flight.camera, flight.controls);
		}

	}

	endIntro() {

		this.flight = null;

		MapSceneAmbience.INTRO_GESTURES.forEach(type => window.removeEventListener(type, this.stopIntro, true));

	}

	/**
	 * Une image, avant que MapControls ne la reprenne : le survol tant qu'il dure.
	 */
	fly(time, camera, controls) {

		const flight = this.flight;

		if(flight === null) {
			return;
		}

		flight.start ??= time;

		const k = Math.min(1, (time - flight.start) / MapSceneAmbience.INTRO_MS);
		const e = 1 - Math.pow(1 - k, 3), scale = flight.from + (1 - flight.from) * e;

		// Un vol qui ne tourne pas ne pose que le zoom, et le pas de son déplacement : le bord du pré peut encore déplacer la cible, et la
		// caméra avec elle
		if(flight.turn !== 0) {
			flight.turned.copy(flight.offset).applyAxisAngle(this.THREE.Object3D.DEFAULT_UP, (1 - e) * flight.turn);
			camera.position.copy(flight.target).add(flight.turned);
			camera.lookAt(flight.target);
		} else if(flight.slide !== null) {
			// Ce qu'il en reste diminue à l'écran, et non en mètres : grossi par le zoom, il ferait sortir la structure de la vue en chemin
			const slid = 1 - (1 - e) * flight.from / scale;
			controls.target.addScaledVector(flight.slide, slid - flight.slid);
			camera.position.addScaledVector(flight.slide, slid - flight.slid);
			flight.slid = slid;
		}

		// L'arrivée se pose telle quelle : un arrondi la laisserait sous le plancher
		const zoom = (k >= 1) ? flight.zoom : flight.zoom * scale;

		const posed = Math.max(flight.floor, this.returning ? 0 : controls.minZoom, zoom);

		// Pendant un retour, l'utilisateur peut se rapprocher plus vite que le vol. Un arrondi plus près n'est pas un geste : gardé, il ferait
		// manquer son arrivée à la vue, que `isAt()` ne reconnaitrait plus
		camera.zoom = (this.returning && camera.zoom > posed * MapScene.ROUNDING) ? camera.zoom : posed;
		camera.updateProjectionMatrix();

		if(this.returning) {
			controls.minZoom = Math.min(flight.least, camera.zoom);
		}

		if(k >= 1) {
			this.endIntro();
		}

	}

	/**
	 * Une image, une fois la vue posée : la force de la rafale, constante quand la scène est immobile (`still`), et le glissement de
	 * la lumière.
	 */
	frame(time, still = false) {

		const seconds = still ? 0 : time / 1000;
		this.gustForce.value = this.windiness * (.35 + .65 * Math.pow(.5 + .5 * Math.sin(seconds * .21) * Math.sin(seconds * .13 + 1), 2));

		const glide = this.glide;

		if(glide !== null) {

			glide.to ??= this.state(glide.lights);
			glide.start ??= time;

			const k = Math.min(1, (time - glide.start) / glide.duration);
			this.blend(glide.from, glide.to, k, glide.lights);

			if(k >= 1) {
				this.glide = null;
			}

		}

	}

	/**
	 * La rafale en un point `at` du sol, écrite pour un nuanceur : la même pour les cultures et pour le décor.
	 */
	static gustWave(at) {
		return `pow(max(0.0, sin(dot(${at}, ambGustDir) * .045 - windTime * 1.1)), 4.0) * ambGust`;
	}

	/**
	 * Les rafales sur un matériau des cultures du socle, dont le balancement pose déjà `windRoot`, `windLift` et `windShare`, la part
	 * de vent du plant : une bande qui balaie le site dans le sens du vent, sa direction ramenée dans le repère de chaque instance.
	 */
	gust(material) {

		const compile = material.onBeforeCompile;
		const key = material.customProgramCacheKey();

		material.onBeforeCompile = (shader, renderer) => {

			compile(shader, renderer);

			shader.uniforms.ambGust = this.gustForce;
			shader.uniforms.ambGustDir = this.gustDirection;
			shader.vertexShader = 'uniform float ambGust;\nuniform vec2 ambGustDir;\n' + shader.vertexShader.replace('#include <project_vertex>', `
				float ambWave = ${MapSceneAmbience.gustWave('windRoot.xz')};
				vec3 ambLocal = normalize(transpose(mat3(instanceMatrix)) * vec3(ambGustDir.x, 0.0, ambGustDir.y));
				transformed += ambLocal * ambWave * ${MapSceneAmbience.GUST.toFixed(3)} * windLift * windShare;
				#include <project_vertex>`);

		};

		material.customProgramCacheKey = () => key + '-gust';
		material.needsUpdate = true;

	}

	/**
	 * Le même vent sur la matière du décor, ou sur `material` : chaque sommet penche dans le sens de la rafale, au moment où elle passe
	 * sur lui, de ce que `MapSceneDecor.sway()` lui donne. Le penchant s'ajoute après la projection : l'ombre reçue se lit à la place de
	 * repos, celle de la carte d'ombre, qui ne se refait pas à chaque image. Un maillage sans `sway`, les morceaux d'une ruine par exemple,
	 * le lit nul. Un arbre du paysage est une instance, dont la place et la taille sont dans `instanceMatrix`.
	 */
	lean(decor, wind, material = decor.material) {

		// Ce qui reste des feuilles des arbres qui les perdent, de 0 à 1, que three lit à chaque image
		const foliage = { get value() { return decor.foliage(); } };
		const compile = material.onBeforeCompile;
		const key = material.customProgramCacheKey();

		material.onBeforeCompile = (shader, renderer) => {

			compile(shader, renderer);

			// Un houppier qui fond descend vers son coeur, où le bois penche moins : une feuille y penche comme ce qui se tient à la hauteur où elle
			// est descendue, celle de son coeur que `season` porte et la sienne se mêlant selon ce qu'il en reste. Une matière sans saison n'a pas de
			// feuille, et les morceaux d'une ruine gardent la saison sans pencher
			const melts = shader.vertexShader.includes('varying float vDecorLeft;') && shader.vertexShader.includes('attribute float chunk;') === false;
			const melted = melts ? `(abs(season.x - ${MapSceneDecor.SEASON_LEAF}.0) < 0.5 && vDecorLeft < 1.0) ? pow(max(0.0, mix(season.z, pow(abs(sway), 2.0 / 3.0), vDecorLeft)), 1.5) : ` : '';

			Object.assign(shader.uniforms, { windTime: wind, ambGust: this.gustForce, ambGustDir: this.gustDirection, ambFoliage: foliage });
			shader.vertexShader = 'uniform float windTime;\nuniform float ambGust;\nuniform vec2 ambGustDir;\nuniform float ambFoliage;\nattribute float sway;\n' + shader.vertexShader.replace('#include <project_vertex>', `#include <project_vertex>
				vec4 leanFrom = vec4(transformed, 1.0);
				float leanTall = modelMatrix[1].y;
				#ifdef USE_INSTANCING
					leanFrom = instanceMatrix * leanFrom;
					leanTall *= instanceMatrix[1].y;
				#endif
				vec2 leanAt = (modelMatrix * leanFrom).xz;
				float leanWave = ${MapSceneAmbience.gustWave('leanAt')} + ${MapSceneAmbience.LEAN_REST.toFixed(3)} * sin(windTime * 1.6 + dot(leanAt, vec2(.093, .069)));
				float leanSway = ${melted}abs(sway);
				float leanBy = leanSway * leanTall * (sway <= 0.0 ? mix(${MapSceneAmbience.LEAN_BARE.toFixed(3)}, 1.0, ambFoliage) : 1.0) * leanWave;
				mvPosition.xyz += mat3(viewMatrix) * vec3(ambGustDir.x * leanBy, 0.0, ambGustDir.y * leanBy);
				gl_Position = projectionMatrix * mvPosition;`);

		};

		material.customProgramCacheKey = () => key + '-lean';
		material.defaultAttributeValues = { sway: [0] };
		material.needsUpdate = true;

	}

	dispose() {

		this.endIntro();
		this.texture.dispose();
		this.film.dispose();
		this.arches.dispose();

	}

}

/**
 * La pancarte de bois de chaque parcelle de plein champ tracée et de chaque zone qui n'en porte aucune, plantée sur un côté tourné
 * vers la caméra d'ouverture, au plus près de sa parcelle et d'abord là où elle ne cache aucune planche, à l'écart du décor, hors des
 * chemins, des routes, de l'eau et des bâtiments. Elle fait face à la caméra et grossit quand la vue recule, depuis son pied, qui ne
 * bouge pas.
 *
 * Elles ont toutes la même taille, et aucune parcelle n'en est privée : une parcelle serrée entre des planches plante la
 * sienne plus loin, sur un autre côté, et à défaut là où elle en couvre. Une place se juge à la taille
 * que la pancarte a sur la vue d'une zone : plus loin, quand toute la structure tient à l'écran, elle peut couvrir un bout de
 * planche.
 *
 * Un visiteur ne reçoit aucun nom et n'a pas de pancarte, mais chacune garde sa place, que l'enseigne laisse libre (`places`) : elle se
 * dresse ainsi au même endroit pour lui et pour le membre.
 */
class MapSceneBoards {

	// Le fond de la face peinte, que reprend la copie d'une pancarte en ruines
	static FACE = '#c99a5f';

	static BOARD = { width: 2.8, depth: .3, height: 2.3 };

	// L'écart de chaque poteau au milieu de la planche, en mètres, à la taille 1
	static POST = 1.05;
	static SCALE_MAX = 3;

	// La taille à laquelle une place se juge, celle d'une pancarte sur la vue d'une zone : jugée à sa plus grande taille, elle
	// se planterait trop loin de sa parcelle pour se lire comme la sienne
	static SCALE_POSE = 2.15;

	// La hauteur de vue, en mètres, à partir de laquelle une pancarte grossit
	static GROWS_FROM = 14;

	// Où elle se plante sur un côté, en part de sa longueur, puis à quelle distance du bord, du plus près au plus loin.
	// GAPS_FAR ne s'essaie qu'après tous les côtés à GAPS : à cette distance, une pancarte se lit moins bien comme celle de sa parcelle
	static ALONG = [.5, .25, .75];
	static GAPS = [1.5, 3, 5];
	static GAPS_FAR = [8, 12];

	// Le corps du nom, en part de la hauteur de la face : celui d'un nom qui tient sur une ligne, puis celui d'un nom plus long.
	// Puis la part de la largeur qu'une ligne peut occuper, et l'interligne en part du corps
	static LETTER = .52;
	static LETTER_SMALL = .42;
	static LETTER_WIDTH = .94;
	static LEADING = .95;

	// Le cadre peint de la face, en points de sa toile, et ce que le nom laisse libre avant lui comme entre ses deux lignes
	static FRAME = 10;
	static FRAME_ROOM = 4;

	constructor({ THREE, addons, plan, geometry, camera, controls, decor, parent, gradientMap }) {

		const B = MapSceneBoards;

		this.THREE = THREE;
		this.parent = parent;
		// `this.geometry` porte déjà la géométrie de la pancarte : le sol prend un autre nom
		this.ground = geometry;

		this.wood = new THREE.MeshToonMaterial({ color: '#9b6f45', gradientMap });
		this.faces = [];

		// Poteaux d'abord, puis la planche : ses quatre chants suivent les poteaux dans l'index, et la pancarte tient en deux appels de
		// dessin, bois et face peinte. Les poteaux s'arrêtent sous la planche : rien ne passe devant le texte
		this.geometry = addons.mergeGeometries([
			new THREE.BoxGeometry(.14, 1.35, .14).translate(-B.POST, .675, 0),
			new THREE.BoxGeometry(.14, 1.35, .14).translate(B.POST, .675, 0),
			new THREE.BoxGeometry(2.8, 1, .1).translate(0, 1.85, 0)
		]);
		this.geometry.clearGroups();
		this.geometry.addGroup(0, 96, 0);
		this.geometry.addGroup(96, 12, 1);

		// L'œil de l'ouverture : les places se cherchent face à lui, même quand le paysage s'allume sur une vue déjà tournée
		this.site = { plan, decor, eye: camera.position.clone().sub(controls.target) };
		this.boards = [];

		// D'une traite : rien ne se montre encore
		const spots = MapScene.through(this.seek(null));

		for(const [rank, { p, name }] of spots.entries()) {

			if(name === null) {
				continue;
			}

			const face = new THREE.MeshToonMaterial({ map: MapSceneBoards.texture(THREE, name, 512, 184), emissive: '#2a1a0a', gradientMap });
			this.faces.push(face);

			const board = new THREE.Mesh(this.geometry, [this.wood, face]);
			parent.add(board);

			this.boards.push({ board, base: p, rank });

		}

		// Leurs places sur le plan, et celles que le paysage leur donne
		this.places = spots.map(({ p }) => p);
		this.scenic = null;

		this.plant(this.places);

	}

	// Plante les pancartes à `places`. Leur hauteur suit aussi l'angle et la taille : `frame()` la refait à la prochaine image
	plant(places) {

		for(const item of this.boards) {
			const { x, n } = item.base = places[item.rank];
			item.board.position.set(x, this.ground.height(x, n), -n);
		}

		this.reseat();

	}

	// Le sol a changé sous elles : `frame()` relit leur hauteur
	reseat() {
		this.yaw = null;
	}

	/**
	 * Les places des pancartes dans le paysage `L`, dont les bâtiments et l'enseigne sont posés. Elles se cherchent une fois par plan, comme
	 * celle de l'enseigne, qui ne dépend pas d'elles : le visiteur, qui n'a pas de pancarte, la voit à la même place.
	 */
	*lodge(L) {

		if(this.scenic === null && this.boards.length > 0) {
			this.scenic = (yield* this.seek(L)).map(({ p }) => p);
		}

	}

	/**
	 * La place et le nom de chaque pancarte, une par parcelle. Avec le paysage `L`, celle sous laquelle il dessine une route, un chemin, de
	 * l'eau ou un bâtiment en cherche une autre autour de sa parcelle, par les mêmes règles, et les autres gardent la leur.
	 */
	*seek(L) {

		const G = ScenePlanGeometry;
		const B = MapSceneBoards;
		const { ground: geometry, site: { plan, decor, eye } } = this;

		const away = G.norm({ x: -eye.x, n: eye.z });
		const toCamera = G.mul(away, -1);
		const slope = eye.y / Math.hypot(eye.x, eye.z);
		const turn = Math.atan2(eye.x, eye.z);
		const across = { x: Math.cos(turn), n: Math.sin(turn) };

		const beds = geometry.beds;
		const bedPoints = beds.flatMap(bed => Array.from({ length: Math.ceil(bed.length / 3) + 1 }, (_, i) => G.add(G.add(bed.origin, G.mul(bed.w, bed.width / 2)), G.mul(bed.u, Math.min(bed.length, i * 3)))));
		const glass = [...geometry.plots.values()].filter(({ plot }) => plot.mode === 'greenhouse').map(({ points }) => points);

		// Un volume cache le sol derrière lui sur sa hauteur divisée par la pente du regard
		const shadow = (rect, height) => {

			const long = (rect.length > rect.width);
			const radius = Math.min(rect.length, rect.width) / 2 + .5;
			const count = Math.ceil(Math.max(rect.length, rect.width) / (radius * 2));
			const middle = MapSceneBoards.center(rect);
			const axis = long ? rect.u : rect.w;
			const reach = height / slope + radius;

			const span = reach + Math.max(rect.length, rect.width);
			const centers = Array.from({ length: count }, (_, i) => G.add(middle, G.mul(axis, (i + .5 - count / 2) * radius * 2)));

			return { middle, radius, reach, span, centers };

		};

		const hides = ({ middle, radius, reach, span, centers }, points) => {

			// Un seul passage sur les planches, et d'abord l'écart de celles qui sont trop loin pour être cachées : cette boucle
			// porte l'essentiel du coût de la pose
			for(const q of points) {

				if(Math.abs(q.x - middle.x) >= span || Math.abs(q.n - middle.n) >= span) {
					continue;
				}

				for(const c of centers) {

					const along = (q.x - c.x) * away.x + (q.n - c.n) * away.n;

					if(along > 0 && along < reach && Math.abs((q.x - c.x) * away.n - (q.n - c.n) * away.x) < radius) {
						return true;
					}

				}

			}

			return false;

		};

		// Un arbre ne reçoit pas de pancarte à moins de deux mètres, ni derrière lui, où il en cacherait le pied
		const trees = decor.elements.filter(e => e.def.family === 'tree' && e.path === undefined);
		const trunks = trees.map(e => ({ p: e.p, around: MapSceneDecor.rectangle(e, 2), radius: Math.hypot(e.width + 4, e.depth + 4) / 2, behind: shadow(MapSceneDecor.rectangle(e), e.height) }));
		const wooded = p => {

			const rect = B.rectAt(p, turn, B.BOARD, .5);
			const half = Math.hypot(rect.width, rect.length) / 2;

			return trunks.some(trunk => (G.length(G.sub(trunk.p, p)) <= trunk.radius + half && B.apart(rect, trunk.around) === false) || hides(trunk.behind, [p]));

		};

		// Un point de la scène tel que la caméra d'ouverture le voit, comme dans `MapSceneSign` : `x` le long d'une pancarte, `n` sa hauteur sur
		// le plan de l'image, et `depth` sa distance vers le fond
		const view = ({ x, y, z }) => {
			const depth = x * away.x - z * away.n;
			return { x: x * across.x - z * across.n, n: y + depth * slope, depth };
		};

		// Les faces d'un arbre telles que `view` les voit, neuf nombres chacune, projetées une seule fois. Le tableau est plat parce que les arbres
		// d'une structure boisée portent cent mille sommets
		const crowns = new Map();
		const crown = e => {

			if(crowns.has(e) === false) {

				const [mesh] = e.root.children;
				const { index, attributes: { position: { array } } } = mesh.geometry;
				const { elements: m } = mesh.matrixWorld;
				const corners = new Float64Array((index?.count ?? array.length / 3) * 3);

				// Le calcul de `applyMatrix4()` puis de `view()`, écrit en ligne : le navigateur paie cher un appel par sommet
				// tant qu'il ne l'a pas compilé, et la pose passe avant
				for(let i = 0; i < corners.length; i += 3) {

					const at = (index === null) ? i : index.array[i / 3] * 3;
					const x = m[0] * array[at] + m[4] * array[at + 1] + m[8] * array[at + 2] + m[12];
					const y = m[1] * array[at] + m[5] * array[at + 1] + m[9] * array[at + 2] + m[13];
					const z = m[2] * array[at] + m[6] * array[at + 1] + m[10] * array[at + 2] + m[14];
					const depth = x * away.x - z * away.n;

					corners[i] = x * across.x - z * across.n;
					corners[i + 1] = y + depth * slope;
					corners[i + 2] = depth;

				}

				crowns.set(e, corners);

			}

			return crowns.get(e);

		};

		// Ce que ces arbres cachent d'une face plantée en `p`, en points d'une grille de vingt centimètres : de près et à sa plus grande taille,
		// le pire des deux. Ni la semaine ni le cadrage n'y entrent, et la place ne change ni avec l'une ni avec l'autre. Le compte s'arrête à
		// `enough`, où la place est déjà perdue
		const grid = Array.from({ length: 70 }, (_, i) => ({ x: (i % 14 + .5) * .2 - B.BOARD.width / 2, n: 1.45 + Math.floor(i / 14) * .2 }));
		const veiled = (p, enough) => {

			const foot = view({ x: p.x, y: geometry.height(p.x, p.n), z: -p.n });
			const side = B.BOARD.width * B.SCALE_MAX / 2;
			const [left, right, top] = [foot.x - side, foot.x + side, foot.n + grid.at(-1).n * B.SCALE_MAX];

			const sizes = [1, B.SCALE_MAX].map(scale => ({ points: grid.map(point => G.add(foot, G.mul(point, scale))), step: .2 * scale, hidden: new Uint8Array(grid.length), count: 0 }));

			for(const e of trees) {

				// Retiré du plan entre deux tranches, il ne se lit plus
				if(e.root === null || G.length(G.sub(e.p, p)) >= Math.hypot(e.width, e.depth) + e.height / slope + side) {
					continue;
				}

				// La sphère qui entoure un arbre dispense de le projeter quand il se dessine à côté de la pancarte, ou derrière elle
				const [mesh] = e.root.children;
				mesh.updateWorldMatrix(true, false);

				if(mesh.geometry.boundingSphere === null) {
					mesh.geometry.computeBoundingSphere();
				}

				const { center, radius } = mesh.geometry.boundingSphere.clone().applyMatrix4(mesh.matrixWorld);
				const { x, n, depth } = view(center);
				const rise = radius * Math.hypot(1, slope);

				if(x + radius <= left || x - radius >= right || n + rise <= foot.n || n - rise >= top || depth - radius >= foot.depth) {
					continue;
				}

				const c = crown(e);

				for(let i = 0; i < c.length; i += 9) {

					// Des comparaisons et non `Math.min()`, pour la même raison
					if(
						(c[i] <= left && c[i + 3] <= left && c[i + 6] <= left) || (c[i] >= right && c[i + 3] >= right && c[i + 6] >= right) ||
						(c[i + 1] <= foot.n && c[i + 4] <= foot.n && c[i + 7] <= foot.n) || (c[i + 1] >= top && c[i + 4] >= top && c[i + 7] >= top) ||
						(c[i + 2] >= foot.depth && c[i + 5] >= foot.depth && c[i + 8] >= foot.depth)
					) {
						continue;
					}

					const x0 = Math.min(c[i], c[i + 3], c[i + 6]);
					const x1 = Math.max(c[i], c[i + 3], c[i + 6]);
					const n0 = Math.min(c[i + 1], c[i + 4], c[i + 7]);
					const n1 = Math.max(c[i + 1], c[i + 4], c[i + 7]);
					const face = [{ x: c[i], n: c[i + 1] }, { x: c[i + 3], n: c[i + 4] }, { x: c[i + 6], n: c[i + 7] }];

					for(const size of sizes) {

						// Les colonnes et les rangées de la grille que la face peut toucher, arrondies vers le dehors
						const { points, step, hidden } = size;
						const [first] = points;
						const c0 = Math.max(0, Math.floor((x0 - first.x) / step));
						const c1 = Math.min(13, Math.ceil((x1 - first.x) / step));
						const r0 = Math.max(0, Math.floor((n0 - first.n) / step));
						const r1 = Math.min(4, Math.ceil((n1 - first.n) / step));

						for(let r = r0; r <= r1; r++) {
							for(let k = r * 14 + c0; k <= r * 14 + c1; k++) {
								if(hidden[k] === 0 && G.inside(points[k], face)) {
									hidden[k] = 1;
									size.count++;
								}
							}
						}

						if(size.count >= enough) {
							return enough;
						}

					}

				}

			}

			return Math.max(...sizes.map(({ count }) => count));

		};

		// Sous un arbre, la place dont la face se voit le mieux, et la première essayée de celles qui se valent. Une place seule ne se mesure pas
		const barest = function* (places) {

			let best = null;

			for(const place of places) {

				yield;

				const points = (places.length > 1) ? veiled(place.p, best?.points ?? Infinity) : 0;

				if(best === null || points < best.points) {
					best = { ...place, points };
				}

			}

			return best;

		};

		// Un poteau ne se plante ni sur un chemin ou une route, ni dans l'eau, ni dans un bâtiment. Le pied d'une pancarte s'en tient à ce
		// que ses poteaux balaient quand elle tourne avec la vue, à sa plus grande taille. Une clôture, une haie ou un engin ne la touche pas
		// non plus, à la taille où elle se juge contre les planches
		const sweep = B.POST * B.SCALE_MAX;
		const solid = e => (MapSceneDecor.WALKED.includes(e.kit) || e.def.family === 'water' || e.def.family === 'building');
		const pieces = elements => elements.flatMap(e => MapSceneDecor.footprint(e).pieces);
		const beside = (p, { x0, x1, n0, n1 }, by) => p.x > x0 - by && p.x < x1 + by && p.n > n0 - by && p.n < n1 + by;
		const built = pieces(decor.elements.filter(solid));
		const standing = pieces(decor.elements.filter(e => solid(e) === false && trees.includes(e) === false && e.def.overBeds !== true));

		// Ce qu'une place laisse entre son pied et le plus proche de ces rectangles, `sweep` au plus
		const room = (p, around) => Math.min(sweep, ...around.filter(({ box }) => beside(p, box, sweep)).map(({ rectangle }) => {
			const corners = MapSceneDecor.corners(rectangle);
			return G.inside(p, corners) ? 0 : B.distance(p, corners);
		}));
		// La même chose de ce que le paysage dessine : une route, un chemin, de l'eau ou un bâtiment
		const landscaped = ({ x, n }) => (L === null) ? sweep : (L.hamlet.clear(x, n, sweep) === false) ? 0 : Math.max(0, Math.min(sweep, L.lane(x, n), L.shore(x, n)));

		// Une place du paysage ne va ni devant ni derrière l'enseigne, qui a pris la sienne et s'écarte d'autant des pancartes, ni sur le fond entre
		// deux lieux, ni de l'autre côté d'une route, d'un chemin ou de l'eau, où elle nommerait le terrain d'en face. `from` est le bord de la
		// parcelle dont elle s'éloigne, de douze mètres au plus
		const signed = L?.s.sign?.scenic?.footprint ?? [];
		const barred = (p, from) => L !== null && (
			L.break?.clear(p.x, p.n) === false ||
			(signed.length > 0 && (G.inside(p, signed) || B.distance(p, signed) < MapSceneSign.CLEAR + B.BOARD.width * B.SCALE_MAX / 2)) ||
			Array.from({ length: 13 }, (_, i) => G.lerp(from, p, i / 12)).some(({ x, n }) => L.lane(x, n) < 0 || L.shore(x, n) < 0)
		);
		const hemmed = p => standing.some(({ rectangle, box }) => beside(p, box, grown.width) && MapSceneDecor.overlaps(B.rectAt(p, turn, grown), rectangle));

		// Ce qui fait parcelle : une parcelle de plein champ tracée, ou une zone qui n'en porte aucune ou dont des planches sont hors
		// de tout tracé
		const traced = new Set(plan.plots.filter(plot => plot.coordinates !== null && plot.mode === 'open-field').map(plot => plot.zone));

		for(const bed of beds) {

			const entry = geometry.plots.get(bed.plot);

			if(entry !== undefined && entry.drawn === false) {
				traced.delete(entry.plot.zone);
			}

		}

		// Un abri tracé que `straighten()` laisse sans bâche garde son écriteau d'abri (`MapScene.draw()`) : il ne prend pas de pancarte.
		// La première servie prend la meilleure place, et l'ordre des noms, que le visiteur n'a pas, ne dit pas laquelle
		const parcels = [
			...[...geometry.plots.values()].filter(({ plot, drawn, bare }) => drawn && plot.mode === 'open-field' && bare !== true).sort((a, b) => a.plot.id - b.plot.id).map(({ plot, points }) => ({ name: plot.name, points })),
			...plan.zones.filter(zone => geometry.zones.has(zone.id) && traced.has(zone.id) === false).map(zone => ({ name: zone.name, points: geometry.zones.get(zone.id) }))
		].filter(({ points }) => points.length > 0);

		// Une planche n'est comparée à une place que si elle peut la toucher, en largeur puis en longueur : le coût de la pose croît sinon
		// comme le produit des places essayées et des planches de la structure
		const reaches = beds.map(bed => ({ bed, middle: MapSceneBoards.center(bed), radius: Math.hypot(bed.length, bed.width) / 2 }));
		const clear = (p, rect, near) => near.every(({ bed, middle, radius }) => Math.abs((middle.x - p.x) * bed.w.x + (middle.n - p.n) * bed.w.n) > bed.width / 2 + grown.width || Math.hypot(middle.x - p.x, middle.n - p.n) > radius + grown.width || B.apart(bed, rect));

		// Deux pancartes se comparent à leur taille de pose, elles grossissent toutes ensemble au dézoom. En profondeur, celle de
		// devant couvre ce que sa hauteur cache au regard : deux pancartes l'une derrière l'autre se superposent
		const largest = { width: B.BOARD.width * B.SCALE_POSE, depth: B.BOARD.height * B.SCALE_POSE / slope };

		// La même emprise à leur plus grande taille, et de combien une place s'y écarte de la pancarte déjà plantée qu'elle touche
		// le plus : un et plus quand elle n'en touche aucune. Une place qui en touche une ne sert que faute d'une autre près de la
		// parcelle, et c'est alors celle qui la touche le moins
		const widest = { width: B.BOARD.width * B.SCALE_MAX + 1, depth: B.BOARD.height * B.SCALE_MAX / slope + 1 };
		const spare = p => Math.min(...placed.map(other => Math.max(Math.abs(G.dot(G.sub(p, other.p), across)) / widest.width, Math.abs(G.dot(G.sub(p, other.p), toCamera)) / widest.depth)));

		// Le regard écrase la profondeur : à l'écran, une place plus près de sa parcelle sur le sol peut se lire plus près d'une
		// voisine. Un point du sol tel qu'il s'y montre, et la face d'une pancarte, qui s'y dresse depuis son pied
		const squash = eye.y / eye.length();
		const shown = q => ({ x: G.dot(q, across), n: G.dot(q, toCamera) * squash });
		const raised = p => [-1, 0, 1].flatMap(side => [0, 1].map(up => ({ x: shown(p).x + side * largest.width / 2, n: shown(p).n - up * largest.depth * squash })));

		// Deux pancartes plus éloignées que la diagonale de cette emprise ne se touchent pas
		const apart = Math.hypot(largest.width + 1, largest.depth + 1);

		// Ce qu'une pancarte écrase et ce qu'elle cache se jugent à la même taille, depuis son pied, qui ne bouge pas
		const grown = { width: B.BOARD.width * B.SCALE_POSE, depth: B.BOARD.depth * B.SCALE_POSE };

		// Jusqu'où une place essayée peut toucher ou cacher une planche, depuis le bord de sa parcelle
		const margin = Math.max(...B.GAPS_FAR) + B.SCALE_MAX * (B.BOARD.width + B.BOARD.height / slope);

		// Sur des côtés donnés, les places de l'écart le plus court au plus long, et à écart égal au plus près de la caméra, ou de la place `home`
		// que la pancarte quitte
		const places = (sides, gaps, home) => sides
			.flatMap(side => B.ALONG.map(k => G.lerp(side.a, side.b, k)).flatMap(from => gaps.map(gap => ({ p: G.add(from, G.mul(side.out, gap)), from, gap }))))
			.sort((a, b) => (a.gap - b.gap) || ((home === null) ? G.dot(b.p, toCamera) - G.dot(a.p, toCamera) : G.length(G.sub(a.p, home)) - G.length(G.sub(b.p, home))));

		// Celles que le paysage laisse où elles sont comptent d'abord : une autre ne leur prend pas leur place
		const planted = p => ({ p, outer: B.rectAt(p, turn, largest, .5) });
		const spots = parcels.map((_, rank) => (L !== null && landscaped(this.places[rank]) >= sweep) ? planted(this.places[rank]) : null);
		const placed = spots.filter(spot => spot !== null);

		yield;

		for(const [rank, parcel] of parcels.entries()) {

			if(spots[rank] !== null) {
				continue;
			}

			const home = (L === null) ? null : this.places[rank];
			const sides = MapSceneBoards.sides(parcel.points);
			const facing = sides.filter(side => G.dot(side.out, toCamera) > .2);

			// Seul ce qui est à portée de cette parcelle se compare à ses places
			const xs = parcel.points.map(q => q.x);
			const ns = parcel.points.map(q => q.n);
			const box = { x0: Math.min(...xs) - margin, x1: Math.max(...xs) + margin, n0: Math.min(...ns) - margin, n1: Math.max(...ns) + margin };
			const around = (q, more) => q.x > box.x0 - more && q.x < box.x1 + more && q.n > box.n0 - more && q.n < box.n1 + more;
			const reached = points => points.some(q => q.x > box.x0) && points.some(q => q.x < box.x1) && points.some(q => q.n > box.n0) && points.some(q => q.n < box.n1);
			const near = {
				points: bedPoints.filter(q => around(q, 0)),
				beds: reaches.filter(({ middle, radius }) => around(middle, radius)),
				glass: glass.filter(reached)
			};

			// Les parcelles voisines : une zone qui fait parcelle autour de celle-ci n'en est pas une
			const middle = G.mul(parcel.points.reduce(G.add), 1 / parcel.points.length);
			const neighbours = parcels.filter(other => other !== parcel && reached(other.points) && G.inside(middle, other.points) === false).map(({ points }) => points);

			// De combien une place est plus près de sa parcelle que de toute voisine, nul quand elle est chez l'une d'elles
			const belongs = p => Math.min(...neighbours.map(points => G.inside(p, points) ? 0 : B.distance(p, points))) / B.distance(p, parcel.points);

			// Si la pancarte plantée là se lit comme la sienne : sa face, à l'écran, strictement plus près d'elle que de toute voisine
			const outlines = { own: parcel.points.map(shown), others: neighbours.map(points => points.map(shown)) };
			const reads = p => {

				const face = raised(p);
				const gap = points => Math.min(...face.map(q => G.inside(q, points) ? 0 : B.distance(q, points)));
				const own = gap(outlines.own);

				return outlines.others.every(points => gap(points) > own);

			};

			// Devant la parcelle, puis sur ses autres côtés, enfin plus loin d'elle : un rang ne s'essaie que si le précédent n'a
			// donné aucune place qui se lise comme la sienne, et la première qui ne cache rien et se lit ainsi arrête la recherche
			const ranks = [() => places(facing, B.GAPS, home), () => places(sides.filter(side => facing.includes(side) === false), B.GAPS, home), () => places(sides, B.GAPS_FAR, home)];

			let paved = null;
			let tried = null;
			const shaded = [];
			let fenced = null;
			let first = null;
			let lent = null;
			let tight = null;
			let blurred = null;
			let open = null;

			for(const tries of ranks) {

				// Les grands écarts ne s'essaient pas quand la parcelle s'en remet à une place proche qui en touche une autre de
				// loin : une place lointaine la lui prendrait. Ils s'essaient quand elle s'en remet à une place dégagée qui se lirait
				// comme le nom d'une voisine, une place lointaine qui se lit comme la sienne valant mieux
				if(open !== null || (tight !== null && blurred === null && tries === ranks[2])) {
					break;
				}

				for(const { p, from } of tries()) {

					yield;

					if(barred(p, from)) {
						continue;
					}

					const place = planted(p);

					const berth = Math.min(room(p, built), landscaped(p));

					if(berth < sweep) {

						if(paved === null || berth > paved.berth) {
							paved = { ...place, berth };
						}

						continue;

					}

					tried ??= place;

					if(near.glass.some(points => G.inside(p, points)) || clear(p, B.rectAt(p, turn, grown, .5), near.beds) === false || placed.every(other => Math.hypot(other.p.x - p.x, other.p.n - p.n) > apart || B.apart(other.outer, place.outer)) === false) {
						continue;
					}

					// Entre deux places libres comme entre deux places qui ne le sont pas, celle qui n'est pas chez une voisine
					const lodged = neighbours.some(points => G.inside(p, points));

					if(wooded(p)) {

						shaded.push({ ...place, lodged });
						continue;

					}

					if(hemmed(p)) {

						const slack = room(p, standing);

						if(fenced === null || (fenced.lodged && lodged === false) || (fenced.lodged === lodged && slack > fenced.slack)) {
							fenced = { ...place, lodged, slack };
						}

						continue;

					}

					if(first === null || (first.lodged && lodged === false)) {
						first = { ...place, lodged };
					}

					if(hides(shadow(B.rectAt(p, turn, grown), B.BOARD.height * B.SCALE_POSE), near.points)) {
						continue;
					}

					const share = belongs(p);

					if(share > 1) {

						const free = spare(p);

						if(free >= 1) {

							if(reads(p)) {
								open = place;
								break;
							}

							// Dégagée, mais qui se lirait comme le nom d'une voisine : la recherche continue, et la garde faute de mieux
							blurred ??= place;
							continue;

						}

						if(tight === null || free > tight.free) {
							tight = { ...place, free };
						}

						continue;

					}

					// Faute de mieux, la place la moins disputée à une voisine, hors de chez elle
					if(share > 0 && (lent === null || share > lent.share)) {
						lent = { ...place, share };
					}

				}

			}

			// Une parcelle a toujours sa pancarte : faute de place dégagée qui se lise comme la sienne, elle prend la première
			// dégagée, puis celle qui en touche une autre de loin, puis la moins disputée, puis cache des planches, puis se plante contre
			// une clôture, au plus loin d'elle, ou contre un arbre, là où il la cache le moins, plutôt que chez une voisine, enfin à la
			// première essayée, et au bord d'un chemin quand il n'y a rien d'autre. Sans aucune place à essayer, elle garde la sienne dans le
			// paysage, et un contour sans côté assez long pour en porter une la reçoit en son milieu
			const own = place => place?.lodged === false;
			const spot = open ?? blurred ?? tight ?? lent ?? [first, fenced].find(own) ?? (yield* barest(shaded.filter(own))) ?? first ?? fenced ?? (yield* barest(shaded)) ?? tried ?? paved ?? planted(home ?? middle);

			placed.push(spot);
			spots[rank] = spot;

		}

		return spots.map(({ p }, rank) => ({ p, name: parcels[rank].name }));

	}

	/**
	 * La planche peinte : le bois veiné, son cadre et le nom, d'un même corps pour tous les noms qui tiennent sur une ligne, et
	 * d'un corps plus petit, sur deux lignes au besoin, pour les autres.
	 */
	static texture(THREE, text, width, height) {

		const canvas = document.createElement('canvas');
		canvas.width = width;
		canvas.height = height;

		const context = canvas.getContext('2d');
		context.fillStyle = MapSceneBoards.FACE;
		context.fillRect(0, 0, width, height);

		const r = MapSceneCrops.random(text.length * 131 + width);
		context.strokeStyle = 'rgba(110, 72, 38, .28)';
		context.lineWidth = 3;

		for(let i = 0; i < 9; i++) {
			const y = r() * height;
			context.beginPath();
			context.moveTo(0, y);
			context.bezierCurveTo(width * .3, y + (r() - .5) * 18, width * .7, y + (r() - .5) * 18, width, y + (r() - .5) * 10);
			context.stroke();
		}

		context.strokeStyle = '#7a5130';
		context.lineWidth = MapSceneBoards.FRAME;
		context.strokeRect(MapSceneBoards.FRAME / 2, MapSceneBoards.FRAME / 2, width - MapSceneBoards.FRAME, height - MapSceneBoards.FRAME);

		const B = MapSceneBoards;

		const font = size => '800 '+ size +'px system-ui, sans-serif';
		const fits = name => context.measureText(name).width <= width * B.LETTER_WIDTH;

		context.fillStyle = '#4a2e17';
		context.textAlign = 'center';
		context.textBaseline = 'middle';

		let size = height * B.LETTER;
		let lines = [text];

		context.font = font(size);

		if(fits(text) === false) {

			size = height * B.LETTER_SMALL;
			context.font = font(size);

			lines = B.lines(text, fits);

		}

		// Le nom se centre sur son encre, du haut de sa première ligne au bas de sa dernière. Deux lignes s'écartent d'au moins ce
		// que le jambage de la première et l'accent de la seconde occupent, et le corps se réduit quand le cadre ne laisse pas
		// cette place : elles ne se touchent jamais
		const measure = () => {

			const inks = lines.map(line => context.measureText(line));
			const ascent = inks[0].actualBoundingBoxAscent;
			const descent = inks[inks.length - 1].actualBoundingBoxDescent;
			const leading = (inks.length === 2) ? Math.max(size * B.LEADING, inks[0].actualBoundingBoxDescent + inks[1].actualBoundingBoxAscent + B.FRAME_ROOM) : 0;

			return { ascent, leading, tall: ascent + leading + descent };

		};

		const inner = height - 2 * (B.FRAME + B.FRAME_ROOM);

		let ink = measure();

		if(ink.tall > inner) {

			size *= (inner - B.FRAME_ROOM) / (ink.tall - B.FRAME_ROOM);
			context.font = font(size);

			ink = measure();

		}

		const top = (height - ink.tall) / 2 + ink.ascent;

		lines.forEach((line, row) => context.fillText(line, width / 2, top + row * ink.leading));

		const texture = new THREE.CanvasTexture(canvas);
		texture.colorSpace = THREE.SRGBColorSpace;
		texture.anisotropy = 4;

		return texture;

	}

	/**
	 * Le nom tel qu'il s'écrit, sur une ligne s'il y tient, sinon sur deux. Il se partage entre deux mots, au plus égal quand les
	 * deux lignes tiennent, et sinon la première prend tout ce qui tient : seule la seconde se coupe. Un mot plus long que la face
	 * se partage là où elle s'arrête.
	 */
	static lines(text, fits) {

		if(fits(text)) {
			return [text];
		}

		const characters = MapSceneBoards.characters(text);
		const split = at => [characters.slice(0, at).join('').trimEnd(), characters.slice(at).join('').trimStart()];
		const length = line => MapSceneBoards.characters(line).length;

		const words = characters.map((character, at) => (character === ' ') ? at : 0).filter(at => at > 0).map(split).filter(([head]) => head !== '' && fits(head));
		const whole = words.filter(([, tail]) => fits(tail));

		let pair;

		if(whole.length > 0) {
			pair = whole.reduce((best, pair) => (Math.abs(length(pair[0]) - length(pair[1])) < Math.abs(length(best[0]) - length(best[1]))) ? pair : best);
		} else if(words.length > 0) {
			pair = words[words.length - 1];
		} else {

			let at = characters.length - 1;

			while(at > 1 && fits(characters.slice(0, at).join('')) === false) {
				at--;
			}

			pair = split(at);

		}

		return [pair[0], MapSceneBoards.shorten(pair[1], fits)];

	}

	/**
	 * Les caractères d'un nom, et non ses unités de code : un émoji coupé entre les deux siennes s'écrirait en signe de
	 * remplacement.
	 */
	static characters(text) {
		return Array.from(text);
	}

	/**
	 * Une ligne telle qu'elle s'écrit : entière si elle tient, sinon son plus long début qui tient une fois suivi de « … ».
	 * L'espace qui précèderait la coupe tombe, et une ligne dont rien ne tient se réduit au signe.
	 */
	static shorten(text, fits) {

		if(fits(text)) {
			return text;
		}

		const characters = MapSceneBoards.characters(text);

		for(let length = characters.length - 1; length > 0; length--) {

			const short = characters.slice(0, length).join('').trimEnd() +'…';

			if(fits(short)) {
				return short;
			}

		}

		return '…';

	}

	// La distance d'un point au contour
	static distance(p, points) {

		const G = ScenePlanGeometry;

		return Math.min(...points.map((a, i) => {
			const side = G.sub(points[(i + 1) % points.length], a);
			const k = Math.max(0, Math.min(1, G.dot(G.sub(p, a), side) / (G.dot(side, side) || 1)));
			return G.length(G.sub(p, G.add(a, G.mul(side, k))));
		}));

	}

	// Les côtés d'un contour, leur normale vers le dehors
	static sides(points) {

		const G = ScenePlanGeometry;
		const direct = (points.reduce((sum, q, i) => sum + q.x * points[(i + 1) % points.length].n - points[(i + 1) % points.length].x * q.n, 0) > 0) ? 1 : -1;

		return points.map((a, i) => {
			const b = points[(i + 1) % points.length];
			const along = G.norm(G.sub(b, a));
			return { a, b, out: { x: along.n * direct, n: -along.x * direct }, length: G.length(G.sub(b, a)) };
		}).filter(side => side.length > .5);

	}

	// L'emprise d'une pancarte tournée de `turn`, dans la forme d'une planche
	static rectAt(p, turn, size, grow = 0) {

		const G = ScenePlanGeometry;
		const w = { x: Math.cos(turn), n: Math.sin(turn) };
		const u = { x: Math.sin(turn), n: -Math.cos(turn) };
		const width = size.width + 2 * grow;
		const length = size.depth + 2 * grow;

		return { origin: G.sub(p, G.add(G.mul(w, width / 2), G.mul(u, length / 2))), w, u, width, length };

	}

	static corners(rect) {

		const G = ScenePlanGeometry;
		const across = G.mul(rect.w, rect.width);
		const along = G.mul(rect.u, rect.length);

		return [rect.origin, G.add(rect.origin, across), G.add(G.add(rect.origin, across), along), G.add(rect.origin, along)];

	}

	static center(rect) {
		return ScenePlanGeometry.add(rect.origin, ScenePlanGeometry.add(ScenePlanGeometry.mul(rect.u, rect.length / 2), ScenePlanGeometry.mul(rect.w, rect.width / 2)));
	}

	// Deux emprises sont séparées s'il existe un de leurs axes sur lequel leurs projections ne se recouvrent pas
	static apart(a, b) {

		const G = ScenePlanGeometry;

		const [ca, cb] = [a, b].map(MapSceneBoards.corners);

		return [a.u, a.w, b.u, b.w].some(axis => {
			const pa = ca.map(q => G.dot(q, axis));
			const pb = cb.map(q => G.dot(q, axis));
			return Math.max(...pa) <= Math.min(...pb) || Math.max(...pb) <= Math.min(...pa);
		});

	}

	frame(camera, controls) {

		const yaw = Math.atan2(camera.position.x - controls.target.x, camera.position.z - controls.target.z);
		const scale = Math.max(1, Math.min(MapSceneBoards.SCALE_MAX, MapScene.FRUSTUM / camera.zoom / MapSceneBoards.GROWS_FROM));

		// Tournée vers la caméra et grandie avec le recul, une pancarte se pose au plus bas du sol sous ses deux poteaux : posée sous son
		// milieu, sur une pente, l'un d'eux laisserait voir le jour. Ni l'angle ni la taille ne changent d'une image à l'autre au repos
		const moved = (this.ground.relief !== null && (yaw !== this.yaw || scale !== this.scale));

		this.yaw = yaw;
		this.scale = scale;

		for(const { board, base } of this.boards) {

			board.rotation.y = yaw;
			board.scale.setScalar(scale);

			if(moved) {
				const post = { x: Math.cos(yaw) * MapSceneBoards.POST * scale, n: Math.sin(yaw) * MapSceneBoards.POST * scale };
				board.position.y = Math.min(this.ground.height(base.x + post.x, base.n + post.n), this.ground.height(base.x - post.x, base.n - post.n));
			}

		}

	}

	dispose() {

		this.boards.forEach(({ board }) => this.parent.remove(board));
		this.geometry.dispose();
		this.wood.dispose();
		this.faces.forEach(face => {
			face.map.dispose();
			face.dispose();
		});

	}

}

/**
 * L'enseigne au nom de la structure, en lettres de SIZE mètres plantées chacune sur ses piquets, aucune tout à fait d'aplomb. Elle
 * se pose une fois, après le premier cadrage, à la première place libre derrière les planches qu'il montre, dans son axe et
 * tournée vers la caméra : là où elle ne cache ni planche, ni culture en aplat, ni chemin, ni bâtiment, ni pancarte, sur la
 * longueur de terrain que sa hauteur masque à cette caméra, et où rien du décor ne la touche ni ne passe devant elle. Un cadrage
 * qui ne montre qu'un jardin en aplat la reçoit aussi devant la culture, si une place y est plus proche de son milieu. Le paysage allumé
 * l'écarte d'un bâtiment ou d'une route (`lodge()`).
 */
class MapSceneSign {

	static SIZE = 6;
	static LENGTH_MAX = 100;
	static CLEAR = 6;

	// Le sol libre entre l'enseigne et une cime, un buisson, un mur ou une clôture, devant comme derrière elle : plus près, il a l'air
	// planté contre les lettres
	static CLEAR_DECOR = 2;

	// Le côté des carreaux de l'image où se cherche ce qui passe devant l'enseigne, et le pas dont elle s'en écarte, en mètres
	static CELL = .25;
	static SHIFT = .5;

	// Ce dont le paysage l'écarte au plus, pour qu'elle reste à la structure qu'elle nomme, et le pas entre les places qu'il essaie, en mètres
	static AWAY = 24;
	static STRIDE = 6;

	// De près, jusqu'où elle va si AWAY ne la sort pas d'une route ou de l'eau, un multiple de STRIDE. Sa place change avec la semaine où le
	// plan s'ouvre : la même structure en a une libre à 78 mètres en juillet, et à 90 seulement en janvier
	static AWAY_CLEAR = 90;

	// Le même quand le plan s'ouvre sur toute la structure : cette vue la montre entière, et le nom s'y lit à côté d'elle comme devant
	static AWAY_WHOLE = 150;

	// La largeur sur la hauteur de ce que la frise laisse voir sur un écran d'ordinateur, en membre et en visiteur, et sur un téléphone. Le
	// nom tient dans la vue sur les trois, à la même place
	static SCREENS = [1470 / 526, 1470 / 496, 360 / 356];

	// À sa meilleure place, une enseigne dont un bâtiment cache un bout de lettre les monte sur leurs piquets, de RAISE mètres au plus. Un pied
	// de lettre que cachent moins de GRAZE mètres de toit ne compte donc pas dans le choix de la place : mieux vaut monter que s'éloigner.
	// C'est le quart d'une lettre de SIZE mètres : un toit qui en cache davantage vaut qu'elle s'écarte
	static RAISE = 8;
	static GRAZE = 1.5;

	static PLATE = '#f6f3ea';
	static POST = '#6f7a80';

	// Le contour des lettres, sombre et d'épaisseur égale tout autour de la lettre : sur une terre claire, la plaque crème se
	// perdait et son ombre ressortait plus qu'elle. Il ne porte pas d'ombre, celle de la plaque reste la seule
	static OUTLINE = '#3d3a33';
	static OUTLINE_WIDTH = .14;

	// Les contours des barres se chevauchent, et le flanc de l'un dépasse au-dessus de la barre voisine dès que la vue tourne.
	// Le contour se dessine donc en premier sans écrire sa profondeur, puis les plaques le recouvrent partout où elles se voient,
	// et il ne reste que le tour de la lettre entière. La même boite écrit ensuite sa profondeur sans couleur : un objet dessiné
	// plus tard derrière l'enseigne, opaque ou transparent, ne recouvre pas le contour. Aucun opaque ne doit se dessiner entre le
	// contour et sa profondeur, où le sol l'effacerait : les trois passes se suivent donc avant l'ordre 0 que three donne par
	// défaut, celui du reste de la scène
	static OUTLINE_ORDER = -3;
	static PLATE_ORDER = -2;
	static OUTLINE_DEPTH_ORDER = -1;

	// Dessinée pour une lettre de 6 de haut : largeur et hauteur d'une lettre, épaisseur du trait, de la plaque, pas d'une lettre à
	// la suivante, garde au sol
	static W = 4;
	static H = 6;
	static S = .9;
	static DEPTH = .4;
	static STEP = 5.1;
	static FOOT = 1.6;

	constructor({ THREE, addons, plan, geometry, camera, controls, opening, crops, boards, decor, parent, gradientMap }) {

		const G = ScenePlanGeometry;

		this.parent = parent;

		const characters = MapSceneSign.characters(plan.name);
		// Un nom long se lit en lettres plus petites, et non en une enseigne plus longue que la structure qu'elle nomme
		const size = Math.min(MapSceneSign.SIZE, MapSceneSign.LENGTH_MAX * MapSceneSign.H / (characters.length * MapSceneSign.STEP));
		const { plates, posts, outlines } = MapSceneSign.letters(THREE, characters, size);

		this.plate = new THREE.MeshToonMaterial({ color: MapSceneSign.PLATE, gradientMap });
		this.post = new THREE.MeshToonMaterial({ color: MapSceneSign.POST, gradientMap });
		this.outline = new THREE.MeshBasicMaterial({ color: MapSceneSign.OUTLINE, side: THREE.BackSide, depthWrite: false });
		this.outlineDepth = new THREE.MeshBasicMaterial({ side: THREE.BackSide, colorWrite: false });

		this.group = new THREE.Group();
		this.place = { raise: 0, footprint: [] };
		this.home = null;
		this.scenic = null;

		// Quand le plan s'ouvre sur toute la structure, ce qui dit si cette vue montre des points de la scène (`MapScene.showing()`)
		this.inView = null;

		if(plates.length === 0) {
			return;
		}

		const box = plates.reduce((whole, plate) => {
			plate.computeBoundingBox();
			return whole.union(plate.boundingBox);
		}, new THREE.Box3());
		const half = Math.max(-box.min.x, box.max.x);
		const height = box.max.y;

		const offset = camera.position.clone().sub(controls.target);
		const back = offset.clone().setY(0).normalize();
		const away = { x: -back.x, n: back.z };
		const across = { x: back.z, n: back.x };
		const eye = { x: controls.target.x, n: -controls.target.z };

		// La longueur de terrain qu'un mètre de hauteur cache à cette caméra
		const shade = Math.hypot(offset.x, offset.z) / offset.y;
		const reach = height * shade;

		const sampled = (points, closed) => points.flatMap((p, i) => {

			if(closed === false && i === points.length - 1) {
				return [p];
			}

			const q = points[(i + 1) % points.length];
			const steps = Math.max(1, Math.ceil(G.length(G.sub(q, p)) / 3));

			return Array.from({ length: steps }, (_, k) => G.lerp(p, q, k / steps));

		});

		const bedPoints = geometry.beds.flatMap(bed => sampled(geometry.corners(bed), true));

		// Un jardin cultivé en aplat, sans planche, compte pour son tour et un point tous les 3 m dedans. Sans tracé, ce sont les bandes de
		// ses séries : le reste de sa parcelle est en herbe
		const flats = [...crops.beds.values()].filter(({ whole }) => whole !== null).flatMap(({ whole, bands }) => whole.drawn ? [whole.points] : [...bands.values()].map(({ outline }) => outline));

		const flatPoints = flats.flatMap(points => {

			const xs = points.map(p => p.x);
			const ns = points.map(p => p.n);
			const grid = [];

			for(let x = Math.min(...xs); x <= Math.max(...xs); x += 3) {
				for(let n = Math.min(...ns); n <= Math.max(...ns); n += 3) {
					if(G.inside({ x, n }, points)) {
						grid.push({ x, n });
					}
				}
			}

			return [...sampled(points, true), ...grid];

		});

		// Ce que l'enseigne ne doit pas cacher, `room` étant l'emprise autour du point
		const kept = [
			...bedPoints.map(p => ({ p, room: 0 })),
			...flatPoints.map(p => ({ p, room: 0 })),
			...boards.places.map(p => ({ p, room: MapSceneBoards.BOARD.width * MapSceneBoards.SCALE_MAX / 2 })),
			...decor.elements.flatMap(e => MapSceneSign.watched(e, sampled))
		];

		const along = p => G.dot(G.sub(p, eye), away);
		const aside = p => G.dot(G.sub(p, eye), across);

		// Un point de la scène tel que la caméra le voit : `x` le long de l'enseigne, `y` sa hauteur sur le plan de l'image, ramenée à la
		// verticale de `eye`, et `depth` sa distance vers le fond. Reculer l'enseigne ne fait que monter ses lettres sur cette image
		const view = v => {
			const p = { x: v.x, n: -v.z };
			return { x: aside(p), y: v.y + along(p) / shade, depth: along(p) };
		};

		// La hauteur sur cette image du sol à la distance `far`, `side` mètres à côté de l'axe
		const ground = (far, side) => {
			const p = G.add(eye, G.add(G.mul(away, far), G.mul(across, side)));
			return geometry.height(p.x, p.n) + far / shade;
		};

		const xs = opening.map(p => p.x);
		const ns = opening.map(p => p.n);
		const framed = bedPoints.filter(p => p.x >= Math.min(...xs) && p.x <= Math.max(...xs) && p.n >= Math.min(...ns) && p.n <= Math.max(...ns));
		const start = Math.max(0, ...framed.map(along));

		// Sans planche à montrer, le cadrage tient un jardin en aplat, et l'enseigne peut s'y planter jusqu'au bord le plus proche de la caméra
		const nearest = (framed.length > 0) ? start : Math.min(...opening.map(along));

		// L'enseigne ne se tient jamais plus près que `nearest`, ni plus bas sur l'image : ce qui reste devant elle et sous son pied ne la
		// touche ni ne la cache à aucune distance, et c'est presque tout le décor d'une structure qui a le sien
		const lowest = Math.min(...plates.map(plate => ground(nearest - MapSceneSign.CLEAR_DECOR, plate.userData.along)));
		const edge = half + MapSceneSign.CLEAR_DECOR;
		const rise = Math.hypot(1, 1 / shade);
		const matters = (points, radius) => points.some(({ x }) => x + radius > -edge) && points.some(({ x }) => x - radius < edge) &&
			points.some(({ y, depth }) => y + radius * rise > lowest || depth + radius > nearest - MapSceneSign.CLEAR_DECOR);

		const faces = decor.elements.filter(e => e.flat === false && e.def.overBeds !== true).flatMap(e => MapSceneSign.faces(THREE, e, view, matters));

		// Les distances interdites, une plage par point ou par face du couloir
		const closed = [
			...kept.filter(({ p, room }) => Math.abs(aside(p)) < half + room + MapSceneSign.CLEAR).map(({ p, room }) => [along(p) - reach - room - MapSceneSign.CLEAR, along(p) + room + MapSceneSign.CLEAR]),
			...faces.map(face => [Math.min(...face.map(({ depth }) => depth)) - MapSceneSign.CLEAR_DECOR, Math.max(...face.map(({ depth }) => depth)) + MapSceneSign.CLEAR_DECOR])
		].sort((a, b) => a[0] - b[0]);

		// La première distance permise à partir de `from`
		const allowed = from => closed.reduce((far, [near, end]) => (near < far) ? Math.max(far, end) : far, from);

		// Un carreau entamé compte entier
		const grain = MapSceneSign.CELL / 2;
		const columns = MapSceneSign.covered(faces).filter(({ side }) => Math.abs(side) < edge + grain);

		// Un élément du décor passe devant l'enseigne plantée à la distance `far`, piquets compris, ou devant les CLEAR_DECOR mètres de sol
		// qui la précèdent
		const masked = far => columns.some(({ side, cells }) => {

			const low = ground(far - MapSceneSign.CLEAR_DECOR, side);
			const high = ground(far, side) + height;

			return cells.some(({ y, depth }) => depth < far && y > low - grain && y < high + grain);

		});

		let far = allowed(start);

		while(masked(far)) {
			far = allowed(far + MapSceneSign.SHIFT);
		}

		for(let near = start - MapSceneSign.SHIFT; near > nearest && start - near < far - start; near -= MapSceneSign.SHIFT) {
			if(allowed(near) === near && masked(near) === false) {
				far = near;
			}
		}

		const at = G.add(eye, G.mul(away, far));

		// Ce que l'enseigne couvre à l'écran, ramené au sol : son pied, et le sol que ses lettres cachent derrière elles. Ses quatre coins font
		// le tour, le pied d'abord
		const cover = (at, raise = 0) => [[-half, 0], [half, 0], [half, reach + raise * shade], [-half, reach + raise * shade]].map(([side, behind]) => G.add(at, G.add(G.mul(across, side), G.mul(away, behind))));

		// Le milieu de ce que l'ouverture montre, que la frise ne déplace pas comme `eye`
		const middle = { x: (Math.min(...xs) + Math.max(...xs)) / 2, n: (Math.min(...ns) + Math.max(...ns)) / 2 };

		this.pieces = [plates, posts, outlines];
		this.home = { at, raise: 0, footprint: cover(at) };
		this.site = { THREE, addons, geometry, decor, opening: [...opening], middle, kept, eye, away, across, along, aside, ground, cover, start: Math.max(along(middle), ...framed.map(along)), half, foot: box.min.y, height, reach, shade };

		const [plate, post, outline, outlineDepth] = [this.plate, this.post, this.outline, this.outlineDepth].map(material => new THREE.Mesh(new THREE.BufferGeometry(), material));
		plate.castShadow = true;
		post.castShadow = true;
		outline.renderOrder = MapSceneSign.OUTLINE_ORDER;
		plate.renderOrder = MapSceneSign.PLATE_ORDER;
		outlineDepth.renderOrder = MapSceneSign.OUTLINE_DEPTH_ORDER;

		this.group.add(plate, post, outline, outlineDepth);
		this.group.rotation.y = Math.atan2(back.x, back.z);

		// D'une traite : rien ne se montre encore
		const drawing = this.draw(this.home);
		let done = drawing.next().done;

		while(done === false) {
			done = drawing.next().done;
		}

		this.plant(this.home);

		parent.add(this.group);

	}

	// L'emprise au sol de l'enseigne, là où elle est plantée
	get footprint() {
		return this.place.footprint;
	}

	// Dessine l'enseigne pour une place, sans la planter. Chaque lettre se pose à la hauteur du sol sous elle : à une seule hauteur, un bout de
	// l'enseigne s'enterrerait dans une pente. `raise` monte les lettres et allonge les piquets d'autant, depuis leur bout enterré
	*draw(place) {

		const G = ScenePlanGeometry, { addons, geometry, across } = this.site, { at, raise } = place, base = geometry.height(at.x, at.n), [plates, posts, outlines] = this.pieces, meshes = [];

		for(const pieces of [plates, posts, outlines]) {

			const planted = [];

			for(const drawn of pieces) {

				const piece = drawn.clone(), foot = G.add(at, G.mul(across, drawn.userData.along)), lift = geometry.height(foot.x, foot.n) - base;

				if(pieces === posts && raise > 0) {
					piece.computeBoundingBox();
					const { min: { y: low }, max: { y: high } } = piece.boundingBox;
					piece.translate(0, -low, 0).scale(1, 1 + raise / (high - low), 1).translate(0, low, 0);
				}

				planted.push(piece.translate(0, (pieces === posts) ? lift : lift + raise, 0));
				yield;

			}

			meshes.push(addons.mergeGeometries(planted));
			yield;

		}

		place.meshes = [...meshes, meshes[2]];

	}

	// Plante l'enseigne à `home`, sa place sur le plan, ou à `scenic`, celle que le paysage lui donne : les deux restent dessinées, et le
	// paysage éteint la rend telle qu'elle était
	plant(place) {

		const { x, n } = place.at;

		this.group.children.forEach((mesh, i) => { mesh.geometry = place.meshes[i]; });
		this.group.position.set(x, this.site.geometry.height(x, n), -n);
		this.place = place;

	}

	/**
	 * La place de l'enseigne dans le paysage `L`, dont les bâtiments sont posés : la sienne, ou à AWAY mètres d'elle au plus celle où le
	 * moins de lettres tombent dans un bâtiment ou derrière un toit, puis sur une route ou dans l'eau, puis la plus proche. Rien ne s'efface
	 * pour elle. Une place ne touche ni ne cache ce que le plan porte, ne met pas une lettre de plus de l'autre côté d'une route que la plupart
	 * n'ont pas déjà passée, et garde le nom entier dans les vues où il l'était. De près, si une lettre reste sur une route ou dans l'eau, elle
	 * va jusqu'à AWAY_CLEAR mètres chercher une place où rien ne la gêne. À la place retenue, les lettres montent sur leurs piquets, sans
	 * sortir de ces vues, jusqu'à ce qu'aucun bâtiment n'en cache rien. Si elles ne le peuvent pas, une autre place qui en montre plus la remplace.
	 *
	 * Elle se choisit une fois par plan, la même pour tous les comptes et tous les écrans. La sienne dépend d'un demi-mètre de ce que la
	 * frise couvre, par les carreaux de `covered()` : elle se refait donc sur les boites des faces, qui n'en dépendent pas.
	 */
	*lodge(L) {

		if(this.scenic !== null || this.home === null) {
			return;
		}

		const G = ScenePlanGeometry, H = MapSceneHamlet, { STRIDE, SHIFT, CLEAR, CLEAR_DECOR: gap, GRAZE, RAISE } = MapSceneSign, whole = (this.inView !== null);
		// Jusqu'où elle va, et de combien elle s'approche de la caméra
		const AWAY = whole ? MapSceneSign.AWAY_WHOLE : MapSceneSign.AWAY, most = whole ? AWAY : MapSceneSign.AWAY_CLEAR, ahead = whole ? AWAY : 0;
		const { THREE, geometry, decor, kept, eye, away, across, along, aside, ground, cover, start, half, foot, height, reach, shade } = this.site;
		const spot = (far, side) => G.add(eye, G.add(G.mul(away, far), G.mul(across, side)));
		const letters = [...new Set(this.pieces[0].map(({ userData }) => userData.along))];

		// Ce que le plan porte, en boites sur l'image de la caméra. Ce que l'enseigne ne doit pas cacher n'a pas de hauteur : rien n'y passe devant elle
		const edge = half + most + gap, boxes = [];

		for(const { p, room } of kept) {
			const at = aside(p), depth = along(p), wide = room + CLEAR;
			if(Math.abs(at) < edge + wide) boxes.push({ left: at - wide, right: at + wide, low: 0, high: -Infinity, front: depth - reach - wide, behind: depth + wide });
		}
		yield;

		// L'image d'un point de la scène, comme `view()` : le long de l'enseigne, en hauteur et vers le fond
		const image = new THREE.Matrix4().set(across.x, 0, -across.n, -G.dot(eye, across), away.x / shade, 1, -away.n / shade, -G.dot(eye, away) / shade, away.x, 0, -away.n, -G.dot(eye, away), 0, 0, 0, 1);

		// Un mètre avant la plus proche de ses places, l'enseigne n'est nulle part plus bas sur l'image, ni plus près : ce qui reste devant et
		// sous son pied, ou derrière la dernière, ne la gêne pas
		const home = along(this.home.at), near = home - ahead - 1 - gap, lowest = Math.min(...Array.from({ length: 21 }, (_, i) => ground(near, (i / 10 - 1) * edge)));
		const matters = ({ center: { x, y, z }, radius }) => Math.abs(x) < edge + radius && z - radius < home + 1 + most + gap && (z + radius > near || y + radius * Math.hypot(1, 1 / shade) > lowest);

		for(const e of decor.elements.filter(e => e.flat === false && e.def.overBeds !== true)) {
			// Retiré du plan entre deux tranches, il ne se lit plus
			if(e.root !== null) boxes.push(...yield* MapSceneSign.boxes(THREE, e.root.children[0], image, edge, matters));
		}

		// Des lettres montées de `raise` cachent du sol plus loin derrière elles
		const clears = ({ left, right, low, high, front, behind }, far, side, raise = 0) => {

			if(left >= side + half || right <= side - half || far + ((high === -Infinity) ? raise * shade : 0) <= front) {
				return true;
			}

			const at = Math.max(side - half, Math.min(side + half, (left + right) / 2));

			return far >= behind && (high <= ground(far - gap, at) || low >= ground(far, at) + height + raise);

		};
		const free = (far, side, raise) => boxes.every(box => clears(box, far, side, raise));

		// La sienne : la première libre depuis les planches, à un mètre près, sinon celle qu'elle a
		const step = (home < start) ? -SHIFT : SHIFT, first = Math.max(0, Math.floor((home - start) / step) - 2);
		let own = home;

		for(let i = first; i < first + 6; i++) {
			const far = start + i * step;
			let held = (Math.abs(far - home) <= 1);
			yield* MapScene.slices(held ? boxes.length : 0, 250, k => { held &&= clears(boxes[k], far, 0); });
			if(held) {
				own = far;
				break;
			}
			yield;
		}
		yield;

		// Une lettre se lit par son milieu et ses deux bords : un mur la touche, ou un toit passe entre son pied et la caméra
		const wing = MapSceneSign.W / 2 * height / MapSceneSign.H, probes = at => [at - wing, at, at + wing], toward = G.mul(away, -1);
		const count = function* (far, side, test) {
			let found = 0;
			for(const at of letters) {
				if(test(far, side + at)) found++;
				yield;
			}
			return found;
		};
		// Une souche cache comme un corps étroit, posé sur le toit
		const chimneys = L.hamlet.bodies.filter(({ chimney }) => chimney).map(({ u, chimney: { x, n, y, s, sx, h } }) => ({ x, n, u, length: 1.24 * s, width: 1.24 * sx, high: s * h, rise: 0, lean: false, ground: y }));
		const houses = [...L.hamlet.bodies, ...chimneys].map(body => ({ body, side: aside(body), depth: along(body), room: Math.hypot(body.length, body.width) / 2 + 1 }));

		// Ceux qu'une lettre a devant elle, assez hauts pour en cacher un bout, et jusqu'où ils cachent ce qui se dresse en un point
		const facing = (far, at) => {
			const p = spot(far, at), soil = geometry.height(p.x, p.n);
			return houses.filter(({ body, side, depth, room }) => Math.abs(side - at) < room + wing && depth - room < far && body.ground + body.high + body.rise - Math.max(0, far - depth - room) / shade > soil);
		};
		const veil = (far, at, among) => Math.max(...among.map(({ body }) => H.veil(body, spot(far, at), toward, 1 / shade)));

		// Le sol où une lettre se juge : son pied, et dans la vue de toute la structure celui qu'elle cache, de mètre en mètre, à un mètre près
		const depths = Array.from({ length: whole ? Math.ceil(reach) + 1 : 1 }, (_, i) => i), beside = whole ? 1 : 0;
		const covered = (far, at) => probes(at).flatMap(at => depths.map(deep => spot(far + deep, at)));
		const covers = (far, at) => {
			const under = covered(far, at);
			return houses.some(({ body, side, depth, room }) => Math.abs(side - at) < room + wing && depth - room < far + reach && depth + room > far && under.some(p => H.within(body, p, 1.5)));
		};

		// Un pied caché de moins de `graze` mètres ne compte pas
		const veiled = graze => (far, at) => {
			const among = facing(far, at);
			return (whole && covers(far, at)) || probes(at).some(at => {
				const p = spot(far, at);
				return veil(far, at, among) > geometry.height(p.x, p.n) + foot + graze || among.some(({ body }) => H.within(body, p, 1));
			});
		};

		const crossed = ({ x, n }) => L.lane(x, n) < beside || L.shore(x, n) < beside;
		// Lu tous les demi-mètres d'un bord à l'autre : un ruisseau tient entre le milieu d'une lettre et son bord. Une route se trouve le plus
		// souvent au premier passage, tous les quatre mètres
		const cut = (far, from, to) => [4, .5].some(step => Array.from({ length: Math.ceil((to - from) / step) + 1 }, (_, i) => spot(far, Math.min(to, from + i * step))).some(crossed));
		const passed = (far, at) => whole ? covered(far, at).some(crossed) : cut(far, at - wing, at + wing);

		// Les lettres qu'une route sépare du terrain, les routes à portée du plus long trajet de l'une à l'autre
		const rims = [...geometry.zones.values()].map(zone => [...zone, zone[0]]), range = 2 * edge + MapSceneLandscape.nearest(rims, this.home.at).L;
		const roads = [];

		for(const line of [...L.trails.filter(({ kind }) => kind === 'route').map(({ line }) => line), ...L.elements.filter(e => e.kit === 'route' && e.trace !== null).map(({ trace }) => trace)]) {
			roads.push(...line.slice(1).map((b, i) => [line[i], b]).filter(([a, b]) => G.distanceToSegment(this.home.at, a, b) < range));
			yield;
		}

		const beyond = function* (far, side) {
			let found = 0;
			for(const at of letters) {
				const p = spot(far, side + at), { q } = MapSceneLandscape.nearest(rims, p);
				if(L.zone(p.x, p.n) > 0 && roads.some(([a, b]) => G.crosses(p, q, a, b))) found++;
				yield;
			}
			return found;
		};

		// Un nom qui a déjà la plupart de ses lettres au-delà d'une route peut y passer tout entier
		const crossing = yield* beyond(own, 0), sides = (crossing > letters.length / 2) ? letters.length : crossing, fits = this.wholes(L.s.framingLandscape);
		yield;

		const name = (far, side) => [-half, ...letters, half].map(at => spot(far, side + at)), views = fits(name(own, 0));
		const open = (far, side, raise = 0) => free(far, side, raise) && fits(name(far, side), raise).every((held, i) => held || views[i] === false);
		const allowed = function* (far, side) {
			return open(far, side) && name(far, side).every(({ x, n }) => L.break?.clear(x, n) !== false) && (yield* beyond(far, side)) <= sides;
		};

		const strides = Array.from({ length: 2 * most / STRIDE + 1 }, (_, i) => i * STRIDE - most);
		const spots = strides.filter(back => back >= -ahead).flatMap(back => strides.map(side => ({ far: own + back, side, gone: Math.hypot(back, side) }))).filter(({ gone }) => gone <= most).sort((a, b) => a.gone - b.gone);
		const places = spots.filter(({ gone }) => gone <= AWAY);
		yield;

		// La première des places plus lointaines où rien ne la cache et où ni route ni eau ne la coupe, pas même entre deux mots : du côté de
		// la structure, sinon de l'autre
		const flee = function* (graze) {

			let across = null;

			for(const { far, side } of spots.slice(places.length)) {

				yield;

				if(cut(far, side - half, side + half) === false && (yield* allowed(far, side)) && (yield* count(far, side, veiled(graze))) === 0) {

					const place = { far, side, hidden: 0, crossed: 0 };

					if((yield* beyond(far, side)) === 0) {
						return place;
					}

					across ??= place;

				}

			}

			return across;

		};

		// La place où un bâtiment gêne le moins de lettres, puis une route ou l'eau
		const seek = function* (graze) {

			let best = null;

			for(const { far, side } of places) {

				// La plupart de ces places sortent de la vue ou tombent sur une planche
				if(whole && best !== null && open(far, side) === false) {
					yield;
					continue;
				}

				const hidden = yield* count(far, side, veiled(graze)), crossed = (hidden <= (best?.hidden ?? Infinity)) ? yield* count(far, side, passed) : Infinity;

				if(best === null || ((hidden < best.hidden || (hidden === best.hidden && crossed < best.crossed)) && (yield* allowed(far, side)))) {
					best = { far, side, hidden, crossed };
				}

				if(best.hidden + best.crossed === 0) {
					break;
				}

			}

			return (best.crossed > 0) ? (yield* flee(graze)) ?? best : best;

		};

		// La hauteur des lettres à cette place, et combien de leurs points un bâtiment y cache encore
		const [plates] = this.pieces, lift = function* ({ far, side }) {

			// Des points du contour des lettres, tous les vingt-cinq centimètres de chaque barre, devant comme derrière, et ce que chacun a au-dessus de
			// ce que cache un bâtiment
			const points = [];

			for(const { userData, attributes: { position } } of plates) {

				const among = facing(far, side + userData.along);
				yield;

				if(among.length === 0) {
					continue;
				}

				const [from, down, to, back] = [24, 25, 26, 32].map(i => new THREE.Vector3().fromBufferAttribute(position, i)), steps = Math.ceil(from.distanceTo(to) * 4), thick = from.distanceTo(back);
				const foot = spot(far, side + userData.along), soil = geometry.height(foot.x, foot.n) - MapSceneSign.OUTLINE_WIDTH;

				for(const part of [0, .5, 1]) {
					for(let i = 0; i <= steps; i++) {
						const { x, y, z } = from.clone().lerp(to, i / steps).addScaledVector(down, part).addScaledVector(from, -part);
						points.push(...[0, thick].map(deep => soil + y - veil(far - z + deep, side + x, among)));
					}
				}

			}

			// La plus petite hauteur qui les montre tous, sinon celle qui en montre le plus
			let raise = 0, least = Infinity;

			for(let tried = 0; tried <= RAISE && least > 0; tried++) {

				const hidden = points.filter(above => above + tried < 0).length;

				if(hidden < least && (tried === 0 || open(far, side, tried))) {
					[raise, least] = [tried, hidden];
				}

			}

			return { far, side, raise, least };

		};

		let place = yield* lift(yield* seek(GRAZE));

		// Le pied caché que la recherche tolère y reste si rien ne permet aux lettres de monter assez : elle reprend alors sans rien tolérer
		if(place.least > 0) {
			const strict = yield* lift(yield* seek(0));
			place = (strict.least < place.least) ? strict : place;
		}

		const { far, side, raise } = place;
		const scenic = { at: spot(far, side), raise, footprint: cover(spot(far, side), raise) };

		// Dessinée ici, l'enseigne n'a plus qu'à changer de place quand le paysage se montre
		yield* this.draw(scenic);
		this.scenic = scenic;

	}

	/**
	 * Dit, pour des points du pied de l'enseigne et des lettres montées de `raise`, dans quelles vues son nom tient en entier. Il y en a deux
	 * par format de SCREENS : la vue d'ouverture, et celle où elle recule quand le paysage s'allume (`MapScene.landscapeFrame()`).
	 */
	wholes(land) {

		const { THREE, geometry, opening, middle, along, aside, shade, foot, height } = this.site;

		if(this.inView !== null) {
			return (points, raise = 0) => [this.inView(points.flatMap(({ x, n }) => [foot, height].map(lift => new THREE.Vector3(x, geometry.height(x, n) + lift + raise, -n))))];
		}

		// L'emprise de points levés du sol, sur les axes de la caméra, en mètres depuis `center`
		const box = (points, lifts, center = [0, 0]) => {
			const { x0, x1, n0, n1 } = MapSceneDecor.extent(points.flatMap(p => lifts.map(lift => ({ x: aside(p), n: (geometry.height(p.x, p.n) + lift + along(p) / shade) * shade / Math.hypot(shade, 1) }))));
			return [x0 - center[0], x1 - center[0], n0 - center[1], n1 - center[1]];
		};

		const [x0, x1, n0, n1] = box(opening, [0, 2]), center = [(x0 + x1) / 2, (n0 + n1) / 2];
		const [parcel, around] = MapScene.landscapeParcel(geometry, middle).map(points => box(points, [0], center));

		// Ce que chaque écran montre à l'ouverture, prise pour zoom 1, et jusqu'où il recule
		const screens = MapSceneSign.SCREENS.map(ratio => {
			const shape = [-ratio, ratio, -1, 1], open = shape.map(v => v / MapScene.filling(shape, x1 - x0, n1 - n0));
			return { from: 1, floor: MapScene.filling(open, land.width, land.height), parcel, around, open, free: [open] };
		});

		return (points, raise = 0) => {

			const sign = box(points, [foot + raise, height + raise], center);
			const held = ({ open }, { zoom, slide }) => [0, 2].every(k => sign[k] >= open[k] / zoom + slide[k / 2] - 1e-6 && sign[k + 1] <= open[k + 1] / zoom + slide[k / 2] + 1e-6);

			return screens.flatMap(screen => [{ zoom: 1, slide: [0, 0] }, MapScene.landscapeFrame({ ...screen, sign })].map(view => held(screen, view)));

		};

	}

	// Un maillage à moins de `room` mètres de l'axe, en boites d'un mètre le long de l'enseigne, sur l'image où la matrice `image` mène un
	// point, élargies de CLEAR_DECOR mètres de côté et en profondeur. Aucune si la sphère qui l'entoure ne compte pas selon `matters`
	static *boxes(THREE, mesh, image, room, matters) {

		yield;
		mesh.updateWorldMatrix(true, false);

		const { geometry } = mesh, { index, attributes: { position: { array } } } = geometry, gap = MapSceneSign.CLEAR_DECOR;
		const matrix = new THREE.Matrix4().multiplyMatrices(image, mesh.matrixWorld), { elements: m } = matrix, columns = new Map();

		if(geometry.boundingSphere === null) geometry.computeBoundingSphere();

		if(matters(geometry.boundingSphere.clone().applyMatrix4(matrix)) === false) {
			return [];
		}

		const low = [0, 0, 0], high = [0, 0, 0];

		yield* MapScene.slices((index?.count ?? array.length / 3) / 3, 64, triangle => {

			const i = 3 * triangle;

			low.fill(Infinity);
			high.fill(-Infinity);

			// `applyMatrix4()` en ligne : le navigateur paie cher un appel par sommet tant qu'il ne l'a pas compilé
			for(let k = i; k < i + 3; k++) {
				const v = (index?.array[k] ?? k) * 3;
				for(let axis = 0; axis < 3; axis++) {
					const at = m[axis] * array[v] + m[axis + 4] * array[v + 1] + m[axis + 8] * array[v + 2] + m[axis + 12];
					low[axis] = Math.min(low[axis], at);
					high[axis] = Math.max(high[axis], at);
				}
			}

			for(let c = Math.floor(Math.max(low[0], -room)); c <= Math.min(high[0], room); c++) {
				const box = columns.get(c) ?? { left: Infinity, right: -Infinity, low: Infinity, high: -Infinity, front: Infinity, behind: -Infinity };
				box.left = Math.min(box.left, Math.max(low[0], c) - gap);
				box.right = Math.max(box.right, Math.min(high[0], c + 1) + gap);
				box.low = Math.min(box.low, low[1]);
				box.high = Math.max(box.high, high[1]);
				box.front = Math.min(box.front, low[2] - gap);
				box.behind = Math.max(box.behind, high[2] + gap);
				columns.set(c, box);
			}

		});

		return [...columns.values()];

	}

	// L'enseigne se lit : le nom a des signes que l'on dessine, et un jeu ne l'a pas démolie
	readable() {
		return (this.group.visible && this.group.children.length > 0);
	}

	// Le contour de ses lettres, en points de la scène, sans ses piquets, plantée où elle est ou à une autre place
	points({ at: { x, n }, meshes: [, , { attributes: { position } }] } = this.place) {

		const { THREE, geometry } = this.site, foot = new THREE.Vector3(x, geometry.height(x, n), -n);

		return Array.from({ length: position.count }, (_, i) => new THREE.Vector3().fromBufferAttribute(position, i).applyEuler(this.group.rotation).add(foot));

	}

	/**
	 * Les points d'un élément du décor que l'enseigne ne doit pas cacher : un chemin, une route ou une bande fleurie, un bâtiment, un
	 * point d'eau. Elle peut se tenir devant un arbre, une haie ou une clôture.
	 */
	static watched(e, sampled) {

		const G = ScenePlanGeometry;
		const D = MapSceneDecor;

		// Ce qui passe sur les planches, un tuyau, une rampe ou une vanne, reste à plat sous l'enseigne, qui peut le couvrir
		if(e.def.overBeds === true) {
			return [];
		}

		if(D.WALKED.includes(e.kit) || e.kit === 'bande-fleurie') {
			return sampled(e.path.map(q => G.add(e.p, q)), false).map(p => ({ p, room: e.thick }));
		}

		if(e.def.family === 'building' || e.def.family === 'water') {
			return D.footprint(e).pieces.flatMap(({ rectangle }) => sampled(D.corners(rectangle), true)).map(p => ({ p, room: 2 }));
		}

		return [];

	}

	// Les faces d'un élément du décor que retient `matters`, chacune par ses trois sommets passés par `view`. La sphère qui l'entoure en
	// dispense la plupart d'être lus
	static faces(THREE, e, view, matters) {

		const [mesh] = e.root.children;
		mesh.updateWorldMatrix(true, false);
		mesh.geometry.computeBoundingSphere();

		const { center, radius } = mesh.geometry.boundingSphere.clone().applyMatrix4(mesh.matrixWorld);

		if(matters([view(center)], radius) === false) {
			return [];
		}

		return MapSceneSign.triangles(THREE, mesh.geometry, v => view(v.applyMatrix4(mesh.matrixWorld))).filter(face => matters(face, 0));

	}

	static triangles(THREE, geometry, map) {

		const { position } = ((geometry.index === null) ? geometry : geometry.toNonIndexed()).attributes;

		return Array.from({ length: position.count / 3 }, (_, i) => [0, 1, 2].map(k => map(new THREE.Vector3().fromBufferAttribute(position, i * 3 + k))));

	}

	/**
	 * Les carreaux de CELL mètres que des faces touchent sur l'image, `{ y, depth }` par colonne `{ side, cells }`, `depth` étant la
	 * profondeur de la face la plus proche de la caméra : ce qui se tient plus loin y est caché. Un carreau compte dès qu'une face
	 * l'effleure : la pointe d'un houppier, plus étroite que lui, passerait entre les points d'une grille. Un rayon par point de
	 * l'enseigne et par distance essayée donnerait la même réponse au prix de toutes les faces à chaque fois.
	 */
	static covered(faces) {

		const columns = new Map();
		const size = MapSceneSign.CELL;

		for(const face of faces) {

			const [a, b, c] = face;

			// Une face que la caméra voit de dos ou par la tranche ne se dessine pas
			if((b.x - a.x) * (c.y - a.y) - (c.x - a.x) * (b.y - a.y) <= 0) {
				continue;
			}

			// `allowed()` écarte déjà l'enseigne de toute la profondeur d'une face, que sa part la plus proche suffit donc à situer
			const nearest = Math.min(a.depth, b.depth, c.depth);

			for(let column = Math.round(Math.min(a.x, b.x, c.x) / size); column <= Math.round(Math.max(a.x, b.x, c.x) / size); column++) {

				if(columns.has(column) === false) {
					columns.set(column, new Map());
				}

				const cells = columns.get(column);

				// Ce que la face montre dans la colonne tient entre ses sommets qui y tombent et ses côtés là où ils en coupent les bords. Aucun
				// tableau n'est créé ici : une structure boisée compte vingt mille colonnes de face, et l'ouverture de la page les attend
				let low = Infinity;
				let high = -Infinity;

				for(let i = 0; i < 3; i++) {

					const p = face[i];
					const q = face[(i + 1) % 3];

					if(p.x >= (column - .5) * size && p.x <= (column + .5) * size) {
						low = Math.min(low, p.y);
						high = Math.max(high, p.y);
					}

					for(let border = column - .5; border <= column + .5; border++) {

						const x = border * size;

						if((p.x - x) * (q.x - x) < 0) {

							const y = p.y + (q.y - p.y) * (x - p.x) / (q.x - p.x);

							low = Math.min(low, y);
							high = Math.max(high, y);

						}

					}

				}

				for(let row = Math.round(low / size); row <= Math.round(high / size); row++) {
					if((cells.get(row) ?? Infinity) > nearest) {
						cells.set(row, nearest);
					}
				}

			}

		}

		return [...columns].map(([column, cells]) => ({ side: column * size, cells: [...cells].map(([row, depth]) => ({ y: row * size, depth })) }));

	}

	/**
	 * Le nom en signes de l'enseigne : chaque capitale suivie des diacritiques qu'elle porte, une ligature en ses deux lettres, une
	 * apostrophe ou un guillemet typographique en sa forme droite.
	 */
	static characters(name) {

		const text = name.replace(/[\u2018\u2019]/g, "'").replace(/[\u201c\u201d]/g, '"').toUpperCase().replace(/\u0152/g, 'OE').normalize('NFD');
		const characters = [];

		for(const character of text) {

			if(/[\u0300-\u036f]/.test(character) === false) {
				characters.push(character);
			} else if(characters.length > 0) {
				characters[characters.length - 1] += character;
			}

		}

		return characters;

	}

	/**
	 * Les plaques, leurs contours et les piquets du nom, face vers +Z, sol à y = 0, centrés sur sa longueur. Un accent sans dessin
	 * tombe ; un signe sans dessin se lit comme une espace et garde son rang. Chaque pièce porte la place de sa lettre sur cette
	 * longueur (`userData.along`).
	 */
	static letters(THREE, characters, size) {

		const { W, H, S, DEPTH, STEP, FOOT } = MapSceneSign;
		const A = S / 2, B = W - S / 2, C = W / 2, LOW = S / 2, HIGH = H - S / 2, MID = H / 2;

		const LEFT = [A, 0, A, H], RIGHT = [B, 0, B, H], TOP = [S, HIGH, W - S, HIGH], BOTTOM = [S, LOW, W - S, LOW], BAR = [S, MID, W - S, MID];
		const O = [LEFT, RIGHT, BOTTOM, TOP];
		const FIVE = [[0, HIGH, W, HIGH], [A, MID, A, H - S], BAR, [B, S, B, MID], [0, LOW, W, LOW]];

		// Les barres d'une lettre, d'axe en axe : [x0, y0, x1, y1]
		const LETTERS = {
			A: [[A, 0, C, H], [B, 0, C, H], [1.2, 2, W - 1.2, 2]],
			B: [LEFT, [S, HIGH, W - 1.2, HIGH], [S, MID, W - S, MID], [S, LOW, W - S, LOW], [B - .3, MID + A, B - .3, H - .5], [B, .5, B, MID - A]],
			C: [LEFT, [S, HIGH, W, HIGH], [S, LOW, W, LOW]],
			// La panse est une pointe, deux pans qui se rejoignent à mi-hauteur : à angles droits le D se lit comme un O
			D: [LEFT, [S, HIGH, 2, HIGH], [S, LOW, 2, LOW], [1.9, HIGH, B, MID + .2], [1.9, LOW, B, MID - .2]],
			E: [LEFT, [S, HIGH, W, HIGH], [S, MID, W - 1, MID], [S, LOW, W, LOW]],
			F: [LEFT, [S, HIGH, W, HIGH], [S, MID, W - 1, MID]],
			G: [LEFT, [S, HIGH, W, HIGH], BOTTOM, [B, 0, B, MID], [2, MID, W - S, MID]],
			H: [LEFT, RIGHT, BAR],
			I: [[C, 0, C, H], [1, HIGH, 3, HIGH], [1, LOW, 3, LOW]],
			J: [RIGHT, BOTTOM, [A, 0, A, 2.2]],
			K: [LEFT, [S, MID, B, H], [1.5, MID, B, 0]],
			L: [LEFT, [S, LOW, W, LOW]],
			M: [LEFT, RIGHT, [A, H - .2, C, 2.4], [B, H - .2, C, 2.4]],
			N: [LEFT, RIGHT, [A, H - .3, B, .3]],
			O,
			P: [LEFT, TOP, BAR, [B, MID - A, B, H]],
			Q: [...O, [2.3, 1.7, W, -.2]],
			R: [LEFT, TOP, BAR, [B, MID - A, B, H], [1.7, MID, B, 0]],
			S: FIVE,
			T: [[0, HIGH, W, HIGH], [C, 0, C, H - S]],
			U: [LEFT, RIGHT, BOTTOM],
			V: [[A, H, C, .3], [B, H, C, .3]],
			W: [LEFT, RIGHT, [A, .2, C, 3.6], [B, .2, C, 3.6]],
			X: [[A, 0, B, H], [A, H, B, 0]],
			Y: [[A, H, C, MID], [B, H, C, MID], [C, 0, C, MID]],
			Z: [[0, HIGH, W, HIGH], [0, LOW, W, LOW], [B, H - S, A, S]],
			0: O,
			1: [[C, 0, C, H], [1, 4.5, C, H - .2]],
			2: [[0, HIGH, W, HIGH], [B, MID, B, H - S], BAR, [A, S, A, MID], [0, LOW, W, LOW]],
			3: [RIGHT, [0, HIGH, W - S, HIGH], [1, MID, W - S, MID], [0, LOW, W - S, LOW]],
			4: [RIGHT, [A, MID, A, H], BAR],
			5: FIVE,
			6: [LEFT, [S, HIGH, W, HIGH], BAR, BOTTOM, [B, 0, B, MID]],
			7: [[0, HIGH, W, HIGH], [B, H - S, 1.5, 0]],
			8: [...O, BAR],
			9: [RIGHT, TOP, BAR, [A, MID, A, H], [0, LOW, W - S, LOW]],
			'-': [[.8, MID, W - .8, MID]],
			"'": [[C, 4.3, C, H]],
			'"': [[1.3, 4.3, 1.3, H], [2.7, 4.3, 2.7, H]],
			'.': [[C, 0, C, S]],
			',': [[C, 0, C, S], [C + .3, .1, C - .5, -.8]],
			'\u00b7': [[C, MID - A, C, MID + A]],
			'!': [[C, 1.8, C, H], [C, 0, C, S]],
			'_': [[0, LOW, W, LOW]],
			'/': [[A, 0, B, H]],
			'(': [[2.9, H - .2, 1.3, 4.2], [1.3, 4.4, 1.3, 1.6], [1.3, 1.8, 2.9, .2]],
			')': [[1.1, H - .2, 2.7, 4.2], [2.7, 4.4, 2.7, 1.6], [2.7, 1.8, 1.1, .2]],
			'&': [[1.2, 3.7, 1.2, H], [1.2, HIGH, 2.9, HIGH], [2.9, H, 2.9, 4.5], [2.9, 4.5, A, 2], [A, 2.2, A, 0], [S, LOW, 2.3, LOW], [1.2, 3.7, B, 0], [2.3, LOW, B, 2.2]]
		};

		// Les accents, de petites barres au-dessus de la lettre, au large de son trait du haut, et la cédille sous elle, dans la garde
		// au sol que laisse le plus bas des panneaux
		const MARKS = {
			'\u0300': [[1.3, 8.1, 2.5, 6.9]],
			'\u0301': [[1.5, 6.9, 2.7, 8.1]],
			'\u0302': [[.9, 6.9, C, 8.1], [W - .9, 6.9, C, 8.1]],
			'\u0308': [[1.1, 7, 1.1, 7.9], [W - 1.1, 7, W - 1.1, 7.9]],
			'\u0327': [[2.7, .2, 2.7, -.35], [2.7, -.35, 1.5, -.6]]
		};

		// Où la lettre touche ses piquets : [x, hauteur du contact]. Sans mention, un piquet au milieu, sous la barre du bas
		const TWO = [[A, 0], [B, 0]], ONE = [[A, 0]];
		const FEET = {
			A: TWO, H: TWO, M: TWO, N: TWO, R: TWO, W: TWO, X: TWO, K: TWO, F: ONE, P: ONE, 4: [[B, 0]], 7: [[1.5, 0]],
			'-': [[C, MID - S / 2]], "'": [[C, 4.3]], '"': [[1.3, 4.3], [2.7, 4.3]], '\u00b7': [[C, MID - A]],
			'/': [[.8, .4]], '(': [[2.6, .4]], ')': [[1.4, .4]], '&': [[1.2, 0]]
		};

		// Un piquet : trois pans et un dessus, sans fond puisqu'il est planté
		const post = height => {

			const g = new THREE.CylinderGeometry(.24, .24, height, 3, 1, true).toNonIndexed();
			const position = Array.from(g.attributes.position.array);
			g.dispose();

			for(const k of [0, 2, 1]) {
				position.push(Math.sin(k * Math.PI * 2 / 3) * .24, height / 2, Math.cos(k * Math.PI * 2 / 3) * .24);
			}

			return new THREE.BufferGeometry().setAttribute('position', new THREE.Float32BufferAttribute(position, 3));

		};

		// Les normales par face : chaque pan d'une plaque reçoit une lumière uniforme, comme un panneau taillé
		const facets = g => {
			const out = (g.index !== null) ? g.toNonIndexed() : g;
			out.deleteAttribute('normal');
			out.deleteAttribute('uv');
			out.computeVertexNormals();
			return out;
		};

		const K = size / H;
		const T = MapSceneSign.OUTLINE_WIDTH / K;
		const plates = [];
		const posts = [];
		const outlines = [];

		characters.forEach((character, i) => {

			const [letter, ...marks] = [...character];

			if(LETTERS[letter] === undefined) {
				return;
			}

			const bars = [...LETTERS[letter], ...marks.flatMap(mark => MARKS[mark] ?? [])];

			// Chaque panneau a son écart : un peu plus haut, un peu tourné, un peu penché
			const lift = FOOT + Math.sin(i * 2.3) * .45;
			const yaw = Math.sin(i * 1.3 + 1) * .09;
			const lean = Math.sin(i * 3.1) * .035;
			const x = (i - (characters.length - 1) / 2) * STEP;
			const place = g => {
				const piece = facets(g.translate(-C, 0, 0).rotateZ(lean).rotateY(yaw).translate(x, lift, 0).scale(K, K, K));
				piece.userData.along = x * K;
				return piece;
			};

			// Le contour d'une barre est une boite plus grande d'un trait, vue par l'intérieur : seul son bord dépasse de la plaque. Elle
			// ne s'avance pas devant la face, sans quoi son bord se verrait aussi autour du flanc de la plaque et épaissirait le contour
			// vu de biais
			for(const [x0, y0, x1, y1] of bars) {
				const length = Math.hypot(x1 - x0, y1 - y0);
				const bar = g => place(g.rotateZ(Math.atan2(y1 - y0, x1 - x0)).translate((x0 + x1) / 2, (y0 + y1) / 2, 0));
				plates.push(bar(new THREE.BoxGeometry(length, S, DEPTH)));
				outlines.push(bar(new THREE.BoxGeometry(length + 2 * T, S + 2 * T, DEPTH + T).translate(0, 0, -T / 2)));
			}

			// Les piquets, derrière la plaque : du sol au premier contact avec la lettre, où le trait les cache, jamais plus haut. Ils
			// s'enfoncent assez pour tenir au sol d'un bout à l'autre de la lettre dans une pente
			for(const [px, py] of FEET[letter] ?? [[C, 0]]) {
				const top = py + S * .45;
				const bottom = -lift - .6;
				posts.push(place(post(top - bottom).translate(px, (top + bottom) / 2, -DEPTH / 2 - .22)));
			}

		});

		return { plates, posts, outlines };

	}

	dispose() {

		this.parent.remove(this.group);
		this.plate.dispose();
		this.post.dispose();
		this.outline.dispose();
		this.outlineDepth.dispose();
		[this.home, this.scenic].flatMap(place => place?.meshes ?? []).forEach(geometry => geometry.dispose());

	}

}

/**
 * Les papillons, au-dessus des planches en culture et des fleurs du pré que la vue regarde, et les abeilles, de fleur en fleur dans
 * le pré. Ils ne portent pas d'ombre : la carte des ombres ne se refait qu'au changement de jour, l'ombre resterait sur place. Un
 * insecte a une forme qui se lit comme la sienne, ou ne se dessine pas : jamais une sphère ni un disque.
 */
class MapSceneInsects {

	// De la mi-avril au début d'octobre : les arbres du décor ont toutes leurs feuilles, et virent à peine
	static BUTTERFLY_WEEKS = [16, 40];

	// Un papillon a sa taille naturelle, deux fois grossie au grossissement des paysans, tant qu'elle fait BUTTERFLY_PIXELS pixels
	// d'envergure au cadrage du moment. Quand la vue recule il grossit pour tenir ces pixels, sans dépasser BUTTERFLY_CAP mètres dans
	// la scène, au-delà desquels il dépasserait deux planches côte à côte et ne se lirait plus comme un insecte : le plafond passe avant les
	// pixels. Sous BUTTERFLY_FAINT pixels à ce plafond, il ne se dessine plus, plutôt que de devenir une tache sur un petit écran
	static BUTTERFLY_SCALE = 2;
	static BUTTERFLY_SPAN = .1;
	static BUTTERFLY_PIXELS = 15;
	static BUTTERFLY_FAINT = 5;
	static BUTTERFLY_CAP = 1.6;
	static BUTTERFLY_COUNT = 12;

	// Un majorant de l'écart d'un papillon à son point dans le plan, en multiples de l'échelle des paysans : sur chaque axe, la
	// somme des amplitudes de son vol (`flyButterflies()`)
	static BUTTERFLY_ORBIT = Math.hypot(1.1 + .35, .9 + .3);

	// Des insectes à moins de CROWD_PIXELS pixels l'un de l'autre se lisent comme un groupe : un insecte se pose seul ou à deux, et
	// ne fait un groupe de CROWD_MAX ou plus que si le cadre ne lui offre aucune autre place
	static CROWD_PIXELS = 90;
	static CROWD_MAX = 3;

	// Un papillon qui visite le pré hors d'une fleur vole au-dessus de l'herbe, à cette hauteur de son sol
	static GRASS_HEIGHT = .15;

	// Piéride, citron, paon-du-jour, vulcain, azuré : la teinte de l'espèce colore les ailes, l'apex reste noir
	static SPECIES = ['#ffffff', '#f6e04a', '#d2552c', '#e0703a', '#8fb4f2'];

	// Une abeille de BEE_SIZE mètres, grossie comme un papillon jusqu'à BEE_PIXELS pixels sans dépasser BEE_CAP mètres, au-dessus des
	// fleurs du pré : à chaque cadrage, elle reste plus petite qu'un papillon. Un plafond de 0,5 m la laissait à 6 pixels au
	// cadrage d'ouverture d'un plan de 12 pixels par mètre, où elle ne se voyait plus
	static BEE_COUNT = 14;
	static BEE_SIZE = .025;
	static BEE_PIXELS = 10;
	static BEE_CAP = 1;

	// Les pixels par mètre du cadrage du moment, pour un canevas haut de `height` pixels
	static perMetre(height, camera) {
		return height * camera.zoom / (2 * MapScene.FRUSTUM);
	}

	/**
	 * Le grossissement d'un sujet de `size` mètres au cadrage du moment : `natural`, le sien, relevé quand il le laisserait sous
	 * `pixels` pixels, sans le porter au-delà de `cap` mètres dans la scène, où il dépasserait ce qui l'entoure.
	 */
	static sized(size, natural, pixels, perMetre, cap) {
		return Math.min(cap / size, Math.max(natural, pixels / (size * perMetre)));
	}

	// Un sujet qui, même grossi, ferait moins de `pixels` pixels : il ne se dessine pas plutôt que de se réduire à un point
	static faint(size, scale, perMetre, pixels) {
		return size * scale * perMetre < pixels;
	}

	// Vu de haut, un papillon qui vole en travers de la vue présente par la tranche son aile levée côté caméra. Il reste donc tourné à
	// l'opposé de la caméra, à 8 à 18° de côté pour ne jamais s'aligner sur l'axe de la vue
	static AXIS_MIN = 8 * Math.PI / 180;
	static AXIS_MAX = 18 * Math.PI / 180;

	// La piéride du prototype (`poc/modeles/papillon.js`), tête vers +X, ventre à y = 0
	static WING = '#f4f1e4';
	static TIP = '#1d1c21';
	static BODY = '#4a4850';

	constructor({ THREE, addons, crops, meadow, geometry, scale, canvas, covers, parent, gradientMap }) {

		this.THREE = THREE;
		this.crops = crops;
		this.meadow = meadow;
		this.geometry = geometry;
		this.parent = parent;
		this.scale = scale;
		this.canvas = canvas;
		this.covers = covers;
		// Le grossissement, la distance d'un groupe et la bande que les panneaux laissent voir se règlent à chaque changement de zoom
		// ou de taille du canevas. Nul, le grossissement dit que l'insecte ne se dessine pas
		this.butterflyScale = 0;
		this.beeScale = 0;
		this.perMetre = 0;
		this.half = [0, 0];
		this.band = [-1, 1];
		this.zoom = null;
		// Vrai, chaque insecte se tient posé et ne change de place que hors du cadre
		this.still = false;
		// Ce que la coupe ferme à un insecte (`bar()`), ou null
		this.barred = null;
		this.random = MapSceneCrops.random(41);

		this.material = new THREE.MeshToonMaterial({ vertexColors: true, side: THREE.DoubleSide, gradientMap });

		this.pieces = MapSceneInsects.butterfly(THREE).map(({ name, pivot, geometries }) => {

			const geometry = addons.mergeGeometries(geometries).translate(-pivot.x, -pivot.y, -pivot.z);
			geometries.forEach(g => g.dispose());

			return { name, pivot, geometry };

		});

		this.count = MapSceneInsects.BUTTERFLY_COUNT;

		for(const piece of this.pieces) {
			piece.mesh = new THREE.InstancedMesh(piece.geometry, this.material, this.count);
			piece.mesh.count = 0;
			// Les instances bougent à chaque image : une sphère englobante calculée une fois serait fausse, le tri se fait papillon par papillon
			piece.mesh.frustumCulled = false;
			parent.add(piece.mesh);
		}

		this.butterflies = Array.from({ length: this.count }, (_, i) => ({ seed: this.random() * 100, species: new THREE.Color(MapSceneInsects.SPECIES[i % MapSceneInsects.SPECIES.length]), anchor: null, goal: null, away: 0, wander: 0, at: { x: 0, n: 0 }, y: 0, heading: 0, flap: 0, seen: false }));

		this.bee = new THREE.InstancedMesh(MapSceneInsects.beeGeometry(THREE), this.material, MapSceneInsects.BEE_COUNT);
		this.bee.count = 0;
		this.bee.frustumCulled = false;
		parent.add(this.bee);

		this.bees = Array.from({ length: MapSceneInsects.BEE_COUNT }, () => ({ seed: this.random() * 100, at: null, goal: null, stay: 0, heading: 0 }));

		this.white = new THREE.Color('#ffffff');

		this.frustum = new THREE.Frustum();
		this.projection = new THREE.Matrix4();
		this.inverse = new THREE.Matrix4();
		this.ray = new THREE.Vector3();
		this.probe = new THREE.Vector3();
		this.sphere = new THREE.Sphere();
		this.matrix = new THREE.Matrix4();
		this.part = new THREE.Matrix4();
		this.pitch = new THREE.Matrix4();
		this.quaternion = new THREE.Quaternion();
		this.partQuaternion = new THREE.Quaternion();
		this.euler = new THREE.Euler();
		this.position = new THREE.Vector3();
		this.size = new THREE.Vector3();
		this.one = new THREE.Vector3(1, 1, 1);
		this.up = new THREE.Vector3(0, 1, 0);

		this.last = null;

	}

	/**
	 * Le papillon en trois pièces qui battent chacune autour de son pivot : le corps et les deux ailes, l'apex noir de chaque aile
	 * fondu avec elle. Ses couleurs sont dans les sommets.
	 */
	static butterfly(THREE) {

		const I = MapSceneInsects;

		// Toutes les pièces ne sont pas indexées : un tour l'est, un polyèdre de three.js ou une pièce faite de triangles ne l'est pas
		const colored = (g, color) => {
			let out = g;
			if(g.index !== null) {
				out = g.toNonIndexed();
				g.dispose();
			}
			if(out.attributes.normal === undefined) {
				out.computeVertexNormals();
			}
			out.deleteAttribute('uv');
			const c = new THREE.Color(color);
			out.setAttribute('color', new THREE.Float32BufferAttribute(Array.from({ length: out.attributes.position.count }, () => [c.r, c.g, c.b]).flat(), 3));
			return out;
		};

		const mesh = tris => {
			const g = new THREE.BufferGeometry();
			g.setAttribute('position', new THREE.Float32BufferAttribute(tris.flat(2), 3));
			g.computeVertexNormals();
			return g;
		};

		// Éventail fermé autour d'un point intérieur : le contour reste convexe vu de ce point
		const fan = (center, outline) => outline.map((p, i) => [center, p, outline[(i + 1) % outline.length]]);

		// Corps : fuseau à cinq pans, le thorax le plus épais, la tête et les antennes à massue
		const bodyY = .0032;
		const profile = [[-.0215, 0], [-.019, .0016], [-.006, .0023], [.001, .0028], [.0065, .0032], [.0105, .0022], [.0115, 0]];
		const body = [
			new THREE.LatheGeometry(profile.map(([x, r]) => new THREE.Vector2(r, x)), 5).rotateZ(-Math.PI / 2).translate(0, bodyY, 0),
			new THREE.IcosahedronGeometry(.0026, 0).translate(.0128, bodyY + .0004, 0)
		];

		for(const side of [-1, 1]) {

			const root = new THREE.Vector3(.0138, bodyY + .0018, side * .0012);
			const tip = new THREE.Vector3(.0235, bodyY + .0105, side * .0058);
			const direction = tip.clone().sub(root);
			const length = direction.length();

			body.push(new THREE.CylinderGeometry(.00032, .00032, length, 3, 1, true).translate(0, length / 2, 0)
				.applyQuaternion(new THREE.Quaternion().setFromUnitVectors(new THREE.Vector3(0, 1, 0), direction.normalize()))
				.translate(root.x, root.y, root.z));
			body.push(new THREE.OctahedronGeometry(.0009, 0).translate(tip.x, tip.y, tip.z));

		}

		// Ailes : contours dans le plan de l'aile, en (abscisse le long du corps, écart à l'axe), relevés d'un dièdre faible
		const fore = [[.0085, .002], [.0125, .016], [.0152, .031], [.0148, .043], [.0105, .0505], [.0035, .0495], [-.003, .0455], [-.0085, .038], [-.0105, .031], [-.0065, .016], [-.002, .003]];
		const foreCenter = [.003, .024];
		const apex = [[.0152, .031], [.0148, .043], [.0105, .0505], [.0035, .0495], [-.0025, .0458], [.002, .0415], [.0045, .0435], [.007, .038], [.0105, .0395], [.0115, .0335]];
		const apexCenter = [.0085, .0435];
		// Les deux points noirs de la femelle : sans eux le blanc se lit comme un pétale
		const spots = [[-.0005, .0315, .0032], [-.0045, .0205, .0026]];
		const hind = [[.0005, .003], [-.003, .019], [-.006, .0335], [-.0125, .0375], [-.0195, .0335], [-.0245, .0235], [-.0225, .011], [-.0155, .0035]];
		const hindCenter = [-.012, .02];

		const place = (side, dihedral, lift) => ([x, w]) => [
			x,
			bodyY + .0006 + w * Math.sin(dihedral) + lift * Math.cos(dihedral),
			side * (.0008 + w * Math.cos(dihedral) - lift * Math.sin(dihedral))
		];

		const wing = (side, foreAngle, hindAngle) => {
			const f = place(side, foreAngle, 0);
			const h = place(side, hindAngle, -.0002);
			const a = place(side, foreAngle, .0003);
			return [
				colored(mesh([...fan(f(foreCenter), fore.map(f)), ...fan(h(hindCenter), hind.map(h))]), I.WING),
				colored(mesh([...fan(a(apexCenter), apex.map(a)), ...spots.flatMap(([cx, cw, r], k) => fan(a([cx, cw]), Array.from({ length: 6 }, (_, i) => {
					const angle = i * Math.PI / 3 + k;
					return a([cx + r * Math.cos(angle), cw + r * .8 * Math.sin(angle)]);
				})))]), I.TIP)
			];
		};

		const pivot = new THREE.Vector3(.004, bodyY, 0);

		// Le V n'est pas parfait : la gauche un peu plus relevée que la droite
		return [
			{ name: 'corps', pivot: new THREE.Vector3(0, bodyY, 0), geometries: body.map(g => colored(g, I.BODY)) },
			{ name: 'aile-g', pivot, geometries: wing(-1, .29, .17) },
			{ name: 'aile-d', pivot, geometries: wing(1, .24, .13) }
		];

	}

	/**
	 * Une abeille, tête vers +X, ventre à y = 0 : le thorax et l'abdomen rayé jaune et noir d'un octaèdre subdivisé, la tête, deux
	 * ailes claires levées. 42 triangles.
	 */
	static beeGeometry(THREE) {

		const colored = (g, color) => {
			const out = (g.index !== null) ? g.toNonIndexed() : g;
			out.deleteAttribute('uv');
			out.computeVertexNormals();
			const p = out.attributes.position;
			out.setAttribute('color', new THREE.Float32BufferAttribute(Array.from({ length: p.count }, (_, i) => color(p.getX(i))).flat(), 3));
			return out;
		};

		const yellow = [.96, .74, .16];
		const black = [.13, .11, .1];
		const wing = [.93, .96, 1];

		const parts = [
			colored(new THREE.OctahedronGeometry(.5, 1).scale(.0085, .005, .005).translate(-.004, .006, 0), x => (Math.floor((x + .02) / .0032) % 2) ? yellow : black),
			colored(new THREE.OctahedronGeometry(.0034, 0).translate(.0055, .007, 0), () => black)
		];

		for(const side of [-1, 1]) {
			const g = new THREE.BufferGeometry();
			g.setAttribute('position', new THREE.Float32BufferAttribute([.004, .009, 0, -.004, .0115, side * .009, .0035, .0115, side * .0085], 3));
			parts.push(colored(g, () => wing));
		}

		const merged = new THREE.BufferGeometry();

		for(const name of ['position', 'normal', 'color']) {
			merged.setAttribute(name, new THREE.Float32BufferAttribute(parts.flatMap(g => Array.from(g.attributes[name].array)), 3));
		}

		parts.forEach(g => g.dispose());

		return merged;

	}

	/**
	 * Les places en culture du jour montré, relevées par `MapSceneCrops.plant()`.
	 */
	blooms(date) {
		return [...this.crops.blooms.values()].filter(bloom => bloom.date === date);
	}

	/**
	 * La place du papillon `butterfly`, dans la bande que les panneaux laissent voir : une fois sur deux un point d'une planche en
	 * culture hors abri, sinon le pré, ses fleurs et son herbe. Le pré prend aussi le papillon quand les planches du cadre n'ont plus
	 * de place hors d'un groupe, ou quand rien n'y pousse ce jour. Une planche longue déborde du cadre de près : elle se sonde en cinq
	 * points le long de son axe.
	 */
	spot(blooms, butterfly) {

		const others = this.butterflies.filter(other => other !== butterfly && other.anchor !== null).map(other => [other.anchor, other.goal]);
		const orbit = MapSceneInsects.BUTTERFLY_ORBIT * this.scale;

		if(this.random() < .5) {

			const bed = this.place(this.bloomPoints(blooms, butterfly.anchor), others, orbit);

			if(bed !== null && bed.group < MapSceneInsects.CROWD_MAX) {
				return bed.point;
			}

		}

		return this.place([...this.meadow.flowersInView(this.frustum, this.probe).filter(flower => this.framed(flower) && this.reaches(flower, butterfly.anchor)), ...this.grass(24, butterfly.anchor)], others, orbit)?.point ?? null;

	}

	/**
	 * Au plus `count` points du sol tirés au hasard dans la bande que les panneaux laissent voir : de près, le cadre ne montre
	 * parfois qu'une planche et quelques fleurs, trop peu de places pour douze papillons sans les grouper. Le regard se coupe au
	 * plan horizontal, et le point prend ensuite la hauteur du relief : il reste un point du sol, mais le relief peut le sortir de la
	 * bande, d'où le `framed()`. Un tel point est écarté plutôt que recherché le long du regard par `onRelief()`, qui avance pas à
	 * pas : un tirage perdu ne coûte qu'une place de moins parmi d'autres, à chaque image. Un point sous une emprise du décor est
	 * écarté, comme les fleurs du pré.
	 */
	grass(count, from) {

		const inverse = this.inverse.copy(this.projection).invert();
		const points = [];

		for(let i = 0; i < count; i++) {

			const x = this.random() * 2 - 1;
			const y = this.band[0] + this.random() * (this.band[1] - this.band[0]);
			const near = this.ray.set(x, y, -1).applyMatrix4(inverse);
			const far = this.probe.set(x, y, 1).applyMatrix4(inverse);

			// Le regard plonge toujours vers le sol : il croise le plan horizontal entre ses deux bouts
			const t = near.y / (near.y - far.y);
			const p = { x: near.x + (far.x - near.x) * t, n: -(near.z + (far.z - near.z) * t) };

			const point = { ...p, y: this.geometry.height(p.x, p.n) + MapSceneInsects.GRASS_HEIGHT };

			if(this.framed(point) && this.reaches(point, from) && MapSceneMeadow.covers(this.meadow.footprints, point) === false) {
				points.push(point);
			}

		}

		return points;

	}

	// Les points des planches en culture hors abri dans la bande que les panneaux laissent voir
	bloomPoints(blooms, from) {

		const points = [];

		for(const bloom of blooms) {

			if(bloom.greenhouse || bloom.height < .05) {
				continue;
			}

			for(let i = 0; i < 5; i++) {

				const p = ScenePlanGeometry.lerp(bloom.a, bloom.b, .1 + .8 * i / 4);
				const point = { x: p.x, n: p.n, y: bloom.top + this.geometry.height(p.x, p.n) };

				if(this.framed(point) && this.reaches(point, from)) {
					points.push(point);
				}

			}

		}

		return points;

	}

	/**
	 * Une place de `points`, tirée au hasard sur tout le cadre plutôt qu'au plus près de son centre, où tous les insectes se
	 * retrouveraient. `others` donne pour chaque autre insecte les points où il est et où il va. Seize tirages au plus cherchent une
	 * place seule ou à deux, et à défaut la place qui fait le plus petit groupe, autour d'elle ou d'un voisin : `group` le dit, à
	 * l'appelant de la prendre ou non. La portée d'un groupe se mesure à l'écran, où la vue de trois quarts rapproche ce qui
	 * s'éloigne dans la profondeur. `orbit` est l'écart de l'insecte à son point, compté des deux côtés pour que deux vols voisins
	 * ne se rejoignent pas. Sans point, il n'y a pas de place.
	 */
	place(points, others, orbit) {

		if(points.length === 0) {
			return null;
		}

		const screen = p => {
			const at = this.probe.set(p.x, p.y, -p.n).applyMatrix4(this.projection);
			return [at.x * this.half[0], at.y * this.half[1]];
		};

		const placed = others.map(at => at.map(screen));
		const reach = (MapSceneInsects.CROWD_PIXELS + 2 * orbit * this.perMetre) ** 2;
		const close = (a, b) => a.some(q => b.some(r => (q[0] - r[0]) ** 2 + (q[1] - r[1]) ** 2 < reach));
		const around = placed.map(a => placed.filter(b => b !== a && close(a, b)).length);
		let chosen = null;
		let fewest = Infinity;

		for(let i = 0; i < 16 && fewest >= MapSceneInsects.CROWD_MAX; i++) {

			const p = points[Math.floor(this.random() * points.length)];
			const at = [screen(p)];
			const neighbours = placed.map((b, k) => close(at, b) ? k : -1).filter(k => k !== -1);

			// Le plus grand groupe que la place ferait, autour d'elle ou d'un voisin, elle comprise
			const group = Math.max(neighbours.length + 1, ...neighbours.map(k => around[k] + 2));

			if(group < fewest) {
				chosen = p;
				fewest = group;
			}

		}

		return { point: { ...chosen }, group: fewest };

	}

	// Un point dans la bande du canevas que les panneaux laissent voir, relevée par `frame()`
	framed(p) {

		const at = this.probe.set(p.x, p.y, -p.n).applyMatrix4(this.projection);

		return Math.abs(at.x) <= 1 && Math.abs(at.z) <= 1 && at.y >= this.band[0] && at.y <= this.band[1];

	}

	/**
	 * Comme pour les animaux (`MapSceneFauna.bar()`) : un insecte que la coupe trouve sur le fond cherche une autre place.
	 */
	bar(barred) {

		this.barred = barred;

		if(barred === null) {
			return;
		}

		// D'où il est comme d'où il va
		for(const b of this.butterflies.filter(({ anchor, goal }) => anchor !== null && (barred(anchor) || barred(goal)))) {
			b.anchor = null;
		}

		for(const b of this.bees.filter(({ at, goal }) => at !== null && (barred(at) || barred(goal)))) {
			b.at = null;
			b.goal = null;
		}

	}

	// Un insecte que l'on voit en `from` ne passe pas d'un lieu à l'autre par-dessus le fond qui les sépare
	reaches(p, from) {
		return this.barred === null || this.barred(p, (from !== null && this.framed(from)) ? from : p) === false;
	}

	heading(heading, camera, controls) {

		const away = Math.atan2(controls.target.x - camera.position.x, controls.target.z - camera.position.z);
		const deviation = Math.atan2(Math.sin(heading - away), Math.cos(heading - away));
		const side = Math.sign(deviation) || 1;

		return away + side * Math.min(MapSceneInsects.AXIS_MAX, Math.max(MapSceneInsects.AXIS_MIN, Math.abs(deviation)));

	}

	frame(time, date, week, camera, controls) {

		const seconds = time / 1000;
		const dt = (this.last === null) ? 0 : Math.min(.1, seconds - this.last);
		this.last = seconds;

		camera.updateMatrixWorld();
		this.frustum.setFromProjectionMatrix(this.projection.multiplyMatrices(camera.projectionMatrix, camera.matrixWorldInverse));

		const I = MapSceneInsects;

		if(this.zoom !== camera.zoom) {

			this.zoom = camera.zoom;

			const height = this.canvas.clientHeight;
			const perMetre = I.perMetre(height, camera);
			const butterfly = I.sized(I.BUTTERFLY_SPAN, this.scale * I.BUTTERFLY_SCALE, I.BUTTERFLY_PIXELS, perMetre, I.BUTTERFLY_CAP);
			const bee = I.sized(I.BEE_SIZE, this.scale * I.BUTTERFLY_SCALE, I.BEE_PIXELS, perMetre, I.BEE_CAP);

			this.butterflyScale = I.faint(I.BUTTERFLY_SPAN, butterfly, perMetre, I.BUTTERFLY_FAINT) ? 0 : butterfly;
			this.beeScale = I.faint(I.BEE_SIZE, bee, perMetre, I.BUTTERFLY_FAINT) ? 0 : bee;
			this.perMetre = perMetre;
			this.half = [height / 2 * (camera.right - camera.left) / (camera.top - camera.bottom), height / 2];

			// La rangée des réglages couvre le haut du canevas, la frise le bas, comme pour la faune (`MapSceneFauna.look()`) : en
			// coordonnées de la caméra, le haut du canevas vaut 1 et le bas -1
			let top = 0;
			let bottom = height;

			for(const [, coverTop, , coverBottom] of this.covers()) {
				if(coverTop + coverBottom < height) {
					top = Math.max(top, coverBottom);
				} else {
					bottom = Math.min(bottom, coverTop);
				}
			}

			this.band = [1 - 2 * bottom / height, 1 - 2 * top / height];

		}

		const blooms = this.blooms(date);
		const during = ([from, until]) => (week >= from && week <= until);

		this.flyButterflies(during(MapSceneInsects.BUTTERFLY_WEEKS), blooms, dt, seconds, camera, controls, date);
		this.drawButterflies();

		// Une abeille suit les fleurs du pré
		this.flyBees(during(MapSceneMeadow.FLOWER_WEEKS), dt, seconds);
		this.drawBees();

	}

	/**
	 * Une abeille reste quelques instants sur une fleur du pré dans le cadre, puis file vers une autre, prise comme la place d'un
	 * papillon (`place()`). Une fleur qui ferait un groupe de CROWD_MAX abeilles n'est pas prise : celle qui n'a pas encore volé
	 * attend, celle qui butine reste où elle est. Une seule recherche de fleur par image, comme pour les papillons.
	 */
	flyBees(season, dt, seconds) {

		let relocated = false;

		for(const b of this.bees) {

			// Une abeille butine une fleur du pré : quand `fade()` les a toutes effacées, elle quitte la scène avec elles, à un zoom
			// où sa propre taille (`beeScale`) la laisserait encore voir
			if(season === false || this.meadow.faded) {
				b.visible = false;
				b.at = null;
				b.goal = null;
				continue;
			}

			b.visible = true;
			b.stay -= dt;

			// Le paysage allumé a pris la fleur où elle butinait
			if(b.stay <= 0 && b.goal !== null && this.meadow.barred?.(b.goal)) {
				b.goal = null;
				b.at = null;
			}

			if(relocated === false && (b.goal === null || (b.stay <= 0 && (this.still === false || this.framed(b.goal) === false)))) {

				relocated = true;

				const flower = this.place(this.meadow.flowersInView(this.frustum, this.probe).filter(flower => this.framed(flower) && this.reaches(flower, b.at)), this.bees.filter(other => other !== b && other.goal !== null).map(other => [other.at, other.goal]), 0);

				if(flower !== null && flower.group < MapSceneInsects.CROWD_MAX) {
					b.goal = flower.point;
					b.at = (b.at === null || this.still) ? { ...b.goal } : b.at;
				}

				b.stay = .6 + this.random() * 1.8;

			}

			if(b.at === null) {
				b.visible = false;
				continue;
			}

			if(this.still) {
				Object.assign(b, { x: b.at.x, n: b.at.n, y: b.at.y, heading: b.seed });
				continue;
			}

			const k = Math.min(1, dt * 5);
			const dx = b.goal.x - b.at.x;
			const dn = b.goal.n - b.at.n;

			b.at.x += dx * k;
			b.at.n += dn * k;
			b.at.y += (b.goal.y - b.at.y) * k;

			if(Math.hypot(dx, dn) > 1e-3) {
				b.heading = Math.atan2(dn, dx);
			}

			// Le vol stationnaire d'une abeille qui butine : de petits écarts rapides autour de la fleur
			const t = seconds + b.seed;
			b.x = b.at.x + Math.sin(t * 6.1) * .12;
			b.n = b.at.n + Math.cos(t * 5.3) * .12;
			b.y = b.at.y + .12 + Math.sin(t * 9) * .05;

		}

	}

	drawBees() {

		const scale = this.beeScale;
		let drawn = 0;

		for(const b of this.bees) {

			if(b.visible === false || scale === 0) {
				continue;
			}

			this.sphere.center.set(b.x, b.y, -b.n);
			this.sphere.radius = scale * MapSceneInsects.BEE_SIZE;

			if(this.frustum.intersectsSphere(this.sphere) === false) {
				continue;
			}

			this.quaternion.setFromAxisAngle(this.up, b.heading);
			this.matrix.compose(this.position.set(b.x, b.y, -b.n), this.quaternion, this.size.setScalar(scale));
			this.bee.setMatrixAt(drawn++, this.matrix);

		}

		this.bee.count = drawn;
		this.bee.instanceMatrix.needsUpdate = true;

	}

	flyButterflies(season, blooms, dt, seconds, camera, controls, date) {

		const S = this.scale;
		let relocated = false;

		for(const b of this.butterflies) {

			b.visible = season;

			if(season === false) {
				b.anchor = null;
				continue;
			}

			b.away = b.seen ? 0 : b.away + dt;
			b.wander -= this.still ? 0 : dt;

			// Une seule recherche de planche par image : elle parcourt toutes les planches en culture
			if(relocated === false && (b.anchor === null || b.away > 1.2 || b.wander <= 0)) {

				const spot = this.spot(this.still ? [] : blooms, b);
				relocated = true;

				if(spot !== null) {
					if(b.anchor === null || b.away > 1.2) {
						b.anchor = { ...spot };
					}
					b.goal = spot;
					b.away = 0;
					b.wander = 5 + this.random() * 8;
				}

			}

			if(b.anchor === null) {
				b.visible = false;
				continue;
			}

			// Vers la planche visée, sans se presser
			const k = Math.min(1, dt * .4);
			b.anchor.x += (b.goal.x - b.anchor.x) * k;
			b.anchor.n += (b.goal.n - b.anchor.n) * k;
			b.anchor.y += (b.goal.y - b.anchor.y) * k;

			const t = seconds + b.seed;
			const at = this.still ? { x: b.anchor.x, n: b.anchor.n } : {
				x: b.anchor.x + (Math.cos(t * .7) * 1.1 + Math.sin(t * 1.9) * .35) * S,
				n: b.anchor.n + (Math.sin(t * .9) * .9 + Math.cos(t * 2.3) * .3) * S
			};

			if(Math.hypot(at.x - b.at.x, at.n - b.at.n) > 1e-4) {
				b.heading = this.heading(Math.atan2(at.x - b.at.x, -(at.n - b.at.n)), camera, controls);
			}

			b.at = at;

			// Posé, il garde les ailes à demi levées
			if(this.still) {

				if(b.rest?.anchor !== b.anchor || b.rest.date !== date) {
					b.rest = { anchor: b.anchor, date, y: this.rest(b.anchor, blooms) };
				}

				b.y = b.rest.y;
				b.flap = .36;
				continue;

			}

			b.y = b.anchor.y + (.35 + .2 * Math.sin(t * 1.3) + .06 * Math.sin(t * 8.5)) * S;

			// Battement rapide et ample, les ailes restant levées vers le ciel : au-delà, vue de dos, l'aile qui penche vers la caméra
			// se lirait par la tranche
			b.flap = .1 + .52 * (.5 + .5 * Math.sin(t * 32));

		}

	}

	// La hauteur d'un papillon posé en `p`, une fleur ou l'herbe : ce qui pousse ce jour à cette place le porte
	rest(p, blooms) {

		const under = blooms.filter(({ outline }) => ScenePlanGeometry.inside(p, outline));

		return Math.max(p.y, ...under.map(({ top }) => top + this.geometry.height(p.x, p.n)));

	}

	drawButterflies() {

		const scale = this.butterflyScale;
		let drawn = 0;

		for(const b of this.butterflies) {

			b.seen = false;

			if(b.visible === false || scale === 0) {
				continue;
			}

			this.sphere.center.set(b.at.x, b.y, -b.at.n);
			this.sphere.radius = scale * MapSceneInsects.BUTTERFLY_SPAN / 2;

			if(this.frustum.intersectsSphere(this.sphere) === false) {
				continue;
			}

			b.seen = true;

			this.quaternion.setFromAxisAngle(this.up, b.heading - Math.PI / 2);
			this.matrix.compose(this.position.set(b.at.x, b.y, -b.at.n), this.quaternion, this.size.setScalar(scale));
			this.matrix.multiply(this.pitch.makeRotationZ(.15));

			for(const piece of this.pieces) {

				const flap = { corps: 0, 'aile-g': b.flap, 'aile-d': -b.flap }[piece.name];

				this.partQuaternion.setFromEuler(this.euler.set(flap, 0, 0));
				this.part.compose(piece.pivot, this.partQuaternion, this.one).premultiply(this.matrix);
				piece.mesh.setMatrixAt(drawn, this.part);
				// Les instances se tassent sur les papillons du cadre : la teinte suit le papillon, pas sa place dans le maillage
				piece.mesh.setColorAt(drawn, (piece.name === 'corps') ? this.white : b.species);

			}

			drawn++;

		}

		for(const piece of this.pieces) {
			piece.mesh.count = drawn;
			piece.mesh.instanceMatrix.needsUpdate = true;
			if(piece.mesh.instanceColor !== null) {
				piece.mesh.instanceColor.needsUpdate = true;
			}
		}

	}

	// Les pixels par mètre tiennent à la hauteur du canevas autant qu'au zoom : les tailles se relisent à l'image suivante
	resize() {
		this.zoom = null;
	}

	dispose() {

		for(const piece of this.pieces) {
			this.parent.remove(piece.mesh);
			piece.geometry.dispose();
			piece.mesh.dispose();
		}

		this.parent.remove(this.bee);
		this.bee.geometry.dispose();
		this.bee.dispose();

		this.material.dispose();

	}

}

/**
 * Le vol des hirondelles, celles du plan (`MapSceneSwallows`) comme celles du bourg (`TownAnimals`) : chacune parcourt sans fin une boucle
 * fermée, à vitesse constante, penchée dans les virages, quelques battements puis elle plane. Sa place ne dépend que de l'horloge de la
 * page, et une même emprise a les mêmes vols à chaque ouverture : les tirages suivent la graine SEED.
 *
 * Elles n'évitent rien : leur bande passe au-dessus des toits, des arbres et des enseignes, comptée depuis le sol le plus haut
 * qu'elles survolent.
 */
class MapSceneFlight {

	// Une boucle passe par POINTS points, chacun dans son secteur, décalé d'au plus SHIFT secteur, entre NEAR et 1 de la distance du
	// milieu de l'emprise à son bord, et à une hauteur tirée dans HEIGHT, en mètres
	static POINTS = 10;
	static SHIFT = .6;
	static NEAR = .2;
	static HEIGHT = [30, 42];
	static SEED = 11;

	// La vitesse de chacune se tire dans SPEED, en mètres par seconde. Le roulis d'un virage est celui d'un vol réel sous la pesanteur,
	// en mètres par seconde au carré, borné à ROLL radians
	static SPEED = [9, 14];
	static GRAVITY = 9.81;
	static ROLL = .6;

	// Les mois où elles sont là, d'avril au dernier jour de septembre, comptés depuis 0 pour janvier
	static MONTHS = [3, 9];

	// L'écart entre les deux points de la courbe qui donnent son cap, celui de `Curve.getTangentAt()`, et la distance entre deux lectures
	// du sol survolé, en mètres
	static DELTA = .0001;
	static STEP = 4;

	/**
	 * `birds` sont les oiseaux montés, `{ root, bones }`, leurs os `aile-g` et `aile-d` battant par `rotation.z`. `range` est l'emprise
	 * qu'ils parcourent, `{ west, east, north, south }`, en mètres de la scène. `height(x, z)` rend l'altitude du sol, null sur un
	 * sol plat.
	 */
	constructor(THREE, birds, { west, east, north, south }, height = null) {

		const { POINTS, SHIFT, NEAR, HEIGHT: [low, high], SPEED: [slow, fast], STEP } = MapSceneFlight;
		const draw = MapSceneCrops.random(MapSceneFlight.SEED);
		const between = (from, to) => from + draw() * (to - from);
		const [middleX, middleZ, halfX, halfZ] = [(west + east) / 2, (north + south) / 2, (east - west) / 2, (south - north) / 2];

		// Un cercle étiré au carré, pour que les coins de l'emprise aient leurs points comme ses côtés
		const square = value => Math.max(-1, Math.min(1, value * Math.SQRT2));

		this.birds = birds.map((bird, index) => {

			// Des points tirés n'importe où se suivent parfois en épingle, où l'oiseau ferait demi-tour sur place : ils se tirent
			// donc chacun dans son secteur, au tour de l'emprise, à une distance du milieu tirée, et chaque oiseau tourne dans le
			// sens contraire de sa voisine. L'emprise est le plus loin qu'ils aillent
			const way = (index % 2 === 0) ? 1 : -1;
			const path = Array.from({ length: POINTS }, (_, rank) => {
				const angle = way * (rank + between(0, SHIFT)) * 2 * Math.PI / POINTS;
				const away = between(NEAR, 1);
				return new THREE.Vector3(middleX + away * halfX * square(Math.cos(angle)), between(low, high), middleZ + away * halfZ * square(Math.sin(angle)));
			});

			// Fermée, et centripète pour tourner sans boucle ni rebroussement
			const curve = new THREE.CatmullRomCurve3(path, true, 'centripetal');

			return { ...bird, curve, length: curve.getLength(), speed: between(slow, fast), start: draw(), phase: index * 2.1 };

		});

		this.ground = (height === null) ? 0 : Math.max(...this.birds.flatMap(({ curve, length }) => curve.getPoints(Math.ceil(length / STEP)).map(({ x, z }) => height(x, z))));

		this.from = new THREE.Vector3();
		this.to = new THREE.Vector3();

	}

	// Si elles sont là au jour `date`, 'AAAA-MM-JJ'
	static flies(date) {

		const [from, to] = MapSceneFlight.MONTHS;
		const month = Number(date.split('-')[1]) - 1;

		return month >= from && month < to;

	}

	// Le cap d'une courbe à la part `share` de sa longueur, au nombre près celui de `getTangentAt()`, qui alloue à chaque appel
	turn(curve, share) {

		const { from, to } = this;
		const at = curve.getUtoTmapping(share - Math.floor(share));

		curve.getPoint(Math.max(0, at - MapSceneFlight.DELTA), from);
		curve.getPoint(Math.min(1, at + MapSceneFlight.DELTA), to);
		to.sub(from).normalize();

		return Math.atan2(to.x, to.z);

	}

	/**
	 * Pose chaque oiseau et ses ailes à l'instant `seconds` de l'horloge de la page. Aucun objet ne se crée.
	 */
	move(seconds) {

		const { ROLL, GRAVITY } = MapSceneFlight;

		for(const { root, bones, curve, length, speed, start, phase } of this.birds) {

			// Le virage se lit sur ce que le cap change en un pas d'un dixième de seconde
			const share = start + seconds * speed / length;
			const heading = this.turn(curve, share);
			const change = this.turn(curve, share + .1 * speed / length) - heading;
			const turn = Math.atan2(Math.sin(change), Math.cos(change)) / .1;
			// Un virage à gauche fait augmenter le cap, et l'oiseau s'y penche à gauche : un `rotation.z` positif lève l'aile
			// gauche (`hirondelle.reference.md`), d'où le signe
			const bank = -Math.atan(speed * turn / GRAVITY);

			curve.getPointAt(share - Math.floor(share), root.position);
			root.position.y += this.ground;
			root.rotation.set(0, heading, Math.max(-ROLL, Math.min(ROLL, bank)));

			const beat = .55 * Math.sin(seconds * 15 + phase) * ((Math.sin(seconds * 1.3 + phase) > 0) ? 1 : .12);

			bones['aile-g'].rotation.z = beat;
			bones['aile-d'].rotation.z = -beat;

		}

	}

}

/**
 * Les hirondelles du plan, d'avril à septembre, au-dessus des parcelles et de leurs abords, sur le vol de celles du bourg
 * (`MapSceneFlight`). Elles n'ont pas d'ombre, comme les autres animaux, et ne répondent à aucun clic.
 *
 * Un maillage par os, une instance par oiseau : trois appels de dessin.
 */
class MapSceneSwallows {

	static COUNT = 3;

	// Elles vont jusqu'à AROUND mètres autour des parcelles. En deçà de ROOM mètres de large, leur boucle ne serait qu'un tournoiement
	static AROUND = 20;
	static ROOM = 140;

	// Leur envergure au naturel, grossie comme les oiseaux posés, relevée quand la vue recule pour tenir PIXELS pixels sans dépasser CAP
	// mètres. Sous FAINT pixels à ce plafond, un oiseau ne serait plus qu'un point : elles ne se dessinent plus, ce qui arrive au-delà de la
	// vue d'un jardin entier
	static SPAN = 1;
	static PIXELS = 24;
	static CAP = 4;
	static FAINT = 13.5;

	constructor({ THREE, socle, material, geometry, parent }) {

		this.parent = parent;
		this.size = socle.baked.index.models.hirondelle.d;
		this.date = null;

		// La matière de l'équipe, en double : la même portée par des maillages répétés et par d'autres change de programme à chacun, à
		// chaque image
		this.material = material.clone();

		const figure = MapSceneFauna.assemble(THREE, socle, 'hirondelle', this.material);
		const names = Object.keys(figure.bones);

		this.meshes = names.map(name => new THREE.InstancedMesh(figure.bones[name].children[0].geometry, this.material, MapSceneSwallows.COUNT));

		for(const mesh of this.meshes) {
			// Leurs instances bougent à chaque image, et three ne mesure leur emprise qu'une fois
			mesh.frustumCulled = false;
			mesh.visible = false;
			parent.add(mesh);
		}

		// Ce que le vol fait bouger, hors de la scène : les instances en reprennent les places
		const birds = Array.from({ length: MapSceneSwallows.COUNT }, () => {

			const root = new THREE.Group();
			const bones = Object.fromEntries(names.map(name => [name, new THREE.Group()]));

			names.forEach(name => {
				bones[name].position.copy(figure.bones[name].position);
				root.add(bones[name]);
			});

			return { root, bones };

		});

		this.birds = birds.map(({ root, bones }) => ({ root, parts: names.map(name => bones[name]) }));
		this.flight = new MapSceneFlight(THREE, birds, MapSceneSwallows.range(geometry), (x, z) => geometry.height(x, -z));

	}

	static range(geometry) {

		const { AROUND, ROOM } = MapSceneSwallows;
		const points = [...geometry.zones.values()].flat();

		const side = values => {
			const [from, to] = [Math.min(...values), Math.max(...values)];
			const half = Math.max(ROOM, to - from + 2 * AROUND) / 2;
			return [(from + to) / 2 - half, (from + to) / 2 + half];
		};

		const [west, east] = side(points.map(({ x }) => x));
		const [north, south] = side(points.map(({ n }) => -n));

		return { west, east, north, south };

	}

	/**
	 * Une image au jour `date`, `perMetre` étant les pixels par mètre de la vue. `shown` est faux quand la scène se fige : immobiles en
	 * plein ciel, elles se liraient comme un défaut.
	 */
	frame(time, date, perMetre, shown) {

		if(this.date !== date) {

			this.date = date;

			for(const mesh of this.meshes) {
				mesh.visible = MapSceneFlight.flies(date);
			}

		}

		const drawn = (shown && this.meshes[0].visible && MapSceneInsects.faint(1, MapSceneSwallows.CAP, perMetre, MapSceneSwallows.FAINT) === false);

		// Sorties du calque que la caméra dessine et non masquées : le plafond de triangles, qui ne se recompte pas à chaque recul de la vue,
		// tient leur place toute la saison (`MapSceneDetail.read()`)
		for(const mesh of this.meshes) {
			mesh.layers.mask = drawn ? 1 : 0;
		}

		if(drawn === false) {
			return;
		}

		const { SPAN, PIXELS, CAP } = MapSceneSwallows;
		const scale = MapSceneInsects.sized(this.size, SPAN / this.size, PIXELS, perMetre, CAP);

		this.flight.move(time / 1000);

		for(let index = 0; index < this.birds.length; index++) {

			const { root, parts } = this.birds[index];

			root.scale.setScalar(scale);
			root.updateMatrixWorld();

			for(let part = 0; part < parts.length; part++) {
				this.meshes[part].setMatrixAt(index, parts[part].matrixWorld);
			}

		}

		for(const mesh of this.meshes) {
			mesh.instanceMatrix.needsUpdate = true;
		}

	}

	dispose() {

		this.material.dispose();

		for(const mesh of this.meshes) {
			this.parent.remove(mesh);
			mesh.geometry.dispose();
			mesh.dispose();
		}

	}

}

/**
 * Les poules des poulaillers que la structure a posés (`MapSceneHens.COOPS`) : elles marchent, picorent, grattent et regardent autour
 * d'elles, chacune à son rythme, dans l'herbe devant la rampe. Un plan sans poulailler n'en monte rien.
 *
 * Elles suivent leur poulailler : déplacé, tourné ou agrandi, il les emmène ; retiré, masqué ou en ruine, elles partent avec lui. Une
 * poule ne va que là où rien n'est posé : ni planche, ni abri, ni élément du décor, portail compris, ni route, eau, champ cultivé ou
 * maison du paysage, ni place d'une autre poule. Celle qui n'a pas de place n'est pas là.
 *
 * Leurs pattes sont celles des poules du bourg (`MapSceneHen`). Elles vivent à l'horloge des images, comme les autres animaux, la photo
 * et le film compris, et n'ont pas plus d'ombre qu'eux. Elles ne répondent à aucun clic : la scène vise le sol sous elles.
 *
 * Un seul appel de dessin pour toutes : une instance par poule, et les os de chacune dans une ligne d'une texture que le nuanceur lit,
 * comme le bétail du paysage (`MapSceneHerd`).
 */
class MapSceneHens {

	// Le pied de la rampe de chaque poulailler du catalogue, `[x, z]` en mètres de son modèle
	static COOPS = { 'poulailler-mobile': [1.16, 5.01] };

	// Celles d'un poulailler, leur plumage, et ce que le plan en montre au plus
	static PLUMAGES = ['#f6f3ea', '#b9553a', '#e2b74e', '#f6f3ea', '#b9553a'];
	static MOST = 20;

	// Leur taille, celle du modèle étant déjà le double de la nature, et ce qu'elles font au moins à l'écran, en pixels : au-delà, elles ne
	// se dessinent plus
	static SCALE = .9;
	static FAINT = 8;

	// Sous cette échelle, en pixels par mètre, une poule qui marche avance de moins d'un demi-pixel en deux images : elle ne se pose plus que
	// toutes les PAUSE secondes : une image sur deux à soixante par seconde, une sur trois à cent vingt, toutes à trente
	static SMALL = 16;
	static PAUSE = .024;

	// Jusqu'où elles s'éloignent du pied de la rampe, ce qui reste libre autour de chacune et l'écart entre deux, en mètres : une poule qui
	// picore tient dans ROOM mètres autour de ses pattes, le bec et la crête compris
	static REACH = 5.5;
	static ROOM = .7;
	static APART = 1.4;

	// Là où elle s'arrête, il lui reste en plus de quoi faire demi-tour, d'un virage de BEND mètres de rayon : sans quoi elle ne repartirait
	// plus d'un coin. Deux poules arrêtées sont à SPREAD mètres l'une de l'autre
	static BEND = .25;
	static SPREAD = 1.7;

	// Les places tirées pour poser une poule, et les routes tirées pour la faire marcher : un virage, puis tout droit sur AHEAD mètres, de
	// moins en moins loin d'un tirage au suivant
	static SEATS = 150;
	static ROUTES = 32;
	static AHEAD = [.25, 3];

	// Son pas, plus lent que celui des poules du bourg (`TownAnimals.WALK`) : la foulée en mètres de la scène, le reste comme lui
	static WALK = { stride: .42, pace: 1.3, duty: .62, ramp: .75, sink: .028, bob: .008, lean: .03, lift: .07, nod: .1 };

	// Ce qu'elle fait entre deux marches : la part des décisions, en cumul, la durée d'un temps, en secondes, et combien de temps elle en joue
	static ACTS = [['walk', .5], ['peck', .72, 1.8, [1, 3]], ['scratch', .84, .5, [3, 5]], ['look', 1, .9, [2, 4]]];

	// Pour picorer, le corps bascule à la hanche et le cou plonge, en radians : le bec touche l'herbe. Le corps s'abaisse de `sink` mètres du
	// modèle sur les pattes, et le bec la tapote TAPS fois par temps
	static PECK = { lean: .78, neck: 1.05, sink: .04, taps: 3, tap: .3 };

	// Pour gratter, une patte part devant puis racle l'herbe vers l'arrière, l'une après l'autre, en mètres du modèle
	static SCRATCH = { lean: .3, neck: .5, sink: .07, ahead: .1, behind: .17, lift: .07 };

	// De combien elle tourne la tête pour regarder, en radians
	static GLANCE = .9;

	constructor({ THREE, socle, material, geometry, decor, meadow, fauna, landscape, still, parent }) {

		this.THREE = THREE;
		this.socle = socle;
		this.source = material;
		this.geometry = geometry;
		this.decor = decor;
		this.meadow = meadow;
		this.fauna = fauna;
		// Rend le paysage monté, ou null
		this.landscape = landscape;
		this.still = still;
		this.parent = parent;

		// Un poulailler posé et ce que la dernière lecture en a pris, ses poules, puis toutes les poules dans l'ordre des instances
		this.flocks = [];
		this.hens = [];
		this.ground = [];

		this.mesh = null;
		this.last = null;
		// L'instant de la dernière pose
		this.posed = null;
		// Le pied et le corps qu'une pose remplit, les mêmes d'une image à l'autre
		this.claw = { x: 0, z: 0, turn: 0, air: 0, swing: 0 };
		this.stand = { x: 0, z: 0, turn: 0 };
		this.color = new THREE.Color();
		this.at = new THREE.Vector3();
		this.matrix = new THREE.Matrix4();
		this.size = new THREE.Vector3().setScalar(MapSceneHens.SCALE);

		// Avec la scène quand le plan a déjà un poulailler : la première image n'a plus qu'à les placer
		if(decor.elements.some(({ kit }) => MapSceneHens.COOPS[kit] !== undefined)) {
			this.mount();
		}

	}

	/**
	 * Monte les poules, cachées jusqu'à la lecture qui les place : leur géométrie, dont chaque sommet dit son os et s'il est de plumage, et la
	 * texture de leurs os, trois texels par os.
	 */
	mount() {

		const { THREE, socle } = this;
		const { parts, pivots } = socle.baked.index.models.poule;
		const { geometry } = socle.figure.prop(socle.baked, 'poule', this.source);
		const { position } = geometry.attributes;
		const bones = new Float32Array(position.count);
		const feathers = new Float32Array(position.count);

		this.names = Object.keys(pivots);

		let at = 0;

		for(const { name, color, count } of parts) {

			const [x, y, z] = pivots[name];

			bones.fill(this.names.indexOf(name), at, at + count);
			feathers.fill((color === MapSceneHen.PLUMAGE) ? 1 : 0, at, at + count);

			// L'os tourne autour de son pivot : ses pièces s'y ramènent
			for(const end = at + count; at < end; at++) {
				position.setXYZ(at, position.getX(at) - x, position.getY(at) - y, position.getZ(at) - z);
			}

		}

		geometry.setAttribute('henBone', new THREE.BufferAttribute(bones, 1));
		geometry.setAttribute('henFeather', new THREE.BufferAttribute(feathers, 1));

		// Un seul squelette, hors de la scène : chaque poule y prend sa pose, que son instance et sa ligne de la texture gardent
		this.bones = Object.fromEntries(this.names.map(name => [name, { position: new THREE.Vector3(...pivots[name]), rotation: new THREE.Euler() }]));
		this.legs = MapSceneHen.legs(this.bones);
		this.root = { position: new THREE.Vector3(), rotation: new THREE.Euler(0, 0, 0, 'YXZ') };

		const width = this.names.length * 3;

		this.data = new Float32Array(width * MapSceneHens.MOST * 4);
		this.texture = new THREE.DataTexture(this.data, width, MapSceneHens.MOST, THREE.RGBAFormat, THREE.FloatType);

		this.material = MapSceneHens.dress(this.source.clone(), this.texture);
		this.mesh = new THREE.InstancedMesh(geometry, this.material, MapSceneHens.MOST);

		// Leurs instances bougent à chaque image, et three ne mesure leur emprise qu'une fois
		this.mesh.frustumCulled = false;
		this.mesh.receiveShadow = true;
		this.mesh.visible = false;
		this.parent.add(this.mesh);

	}

	static dress(material, texture) {

		material.onBeforeCompile = shader => {

			shader.uniforms.henBones = { value: texture };

			shader.vertexShader = 'attribute float henBone;\nattribute float henFeather;\nuniform highp sampler2D henBones;\n' + shader.vertexShader
				.replace('#include <color_vertex>', 'vColor = mix(color, instanceColor, henFeather);')
				.replace('#include <beginnormal_vertex>', `int henAt = int(henBone) * 3;
	vec4 henX = texelFetch(henBones, ivec2(henAt, gl_InstanceID), 0), henY = texelFetch(henBones, ivec2(henAt + 1, gl_InstanceID), 0), henZ = texelFetch(henBones, ivec2(henAt + 2, gl_InstanceID), 0);
	vec3 objectNormal = vec3(dot(henX.xyz, normal), dot(henY.xyz, normal), dot(henZ.xyz, normal));`)
				.replace('#include <begin_vertex>', `vec4 henPoint = vec4(position, 1.);
	vec3 transformed = vec3(dot(henX, henPoint), dot(henY, henPoint), dot(henZ, henPoint));`);

		};

		material.customProgramCacheKey = () => 'map-scene-hens';

		return material;

	}

	// Ce qu'un poulailler a de changé depuis sa lecture
	moved({ e, x, n, angle, size, shown }) {
		return e.p.x !== x || e.p.n !== n || e.angle !== angle || e.size !== size || this.decor.shows(e) !== shown;
	}

	/**
	 * Relit les poulaillers et ce qui les entoure : ce qui se pose sur le plan, le sol que le paysage ferme et ses maisons. Une poule dont
	 * ni la place ni la route ne sont prises y reste ; les autres se posent ailleurs, ou partent.
	 */
	read() {

		const D = MapSceneDecor;
		const { COOPS, PLUMAGES, MOST, REACH, ROOM, BEND } = MapSceneHens;
		const coops = this.decor.elements.filter(({ kit, root }) => COOPS[kit] !== undefined && (root ?? null) !== null);

		if(coops.length === 0 && this.flocks.length === 0) {
			return;
		}

		// Un portail ferme son passage, et un chemin n'est pas de l'herbe : tout ce qui est posé compte, à l'emprise que le pré vient de lire.
		// Une planche et un chemin se traversent du regard ; le reste sépare une poule de sa rampe
		const { boards, sign } = this.decor;
		const greenhouses = [...this.geometry.plots.values()].filter(({ plot }) => plot.mode === 'greenhouse').map(({ rectangle }) => rectangle);
		const signs = [...boards.map(({ base }) => [base, base]), sign.footprint.slice(0, 2)].flatMap(line => D.segments(line, .3));

		const before = this.flocks;
		const around = REACH + ROOM + BEND;

		this.flocks = coops.map((e, rank) => {

			const kept = before.find(flock => flock.e === e && this.moved(flock) === false);
			const foot = MapSceneHens.foot(e, this.socle.baked.index.models[e.def.model].box);
			const area = { x0: foot.x - around, x1: foot.x + around, n0: foot.n - around, n1: foot.n + around };
			// Un plan porte des centaines de planches : la boite ne se calcule que pour celles dont l'origine n'est pas trop loin
			const placed = (rectangles, stands) => rectangles
				.filter(({ origin, length, width }) => Math.max(Math.abs(origin.x - foot.x), Math.abs(origin.n - foot.n)) <= around + length + width)
				.map(rectangle => ({ rectangle, stands, box: D.extent(D.corners(rectangle)) }));

			const near = [
				...placed(this.geometry.beds, false),
				...placed([...greenhouses, ...signs], true),
				...this.meadow.footprints.flatMap(({ e: other, pieces, box }) => {
					return D.apart(box, area) ? [] : pieces.map(piece => ({ ...piece, stands: other !== e && D.WALKED.includes(other.kit) === false }));
				})
			].filter(({ box }) => D.apart(box, area) === false);

			return {
				e, foot, x: e.p.x, n: e.p.n, angle: e.angle, size: e.size, shown: this.decor.shows(e),
				random: kept?.random ?? MapSceneCrops.random(rank + 1),
				hens: kept?.hens ?? [],
				// Ce qu'une poule ne touche pas, et ce qui la sépare de sa rampe quand il se dresse entre les deux
				blocks: near.map(({ rectangle }) => rectangle),
				walls: near.filter(({ stands }) => stands).map(({ rectangle }) => rectangle)
			};

		});

		let count = 0;

		for(const flock of this.flocks) {

			const wanted = flock.shown ? Math.min(PLUMAGES.length, MOST - count) : 0;

			flock.hens = flock.hens.filter(hen => hen.rank < wanted && this.holds(flock, hen.walk?.points ?? [hen.stance]));

			for(let rank = 0; rank < wanted; rank++) {
				if(flock.hens.some(hen => hen.rank === rank) === false) {
					this.seat(flock, rank);
				}
			}

			count += flock.hens.length;

		}

		this.hens = this.flocks.flatMap(({ hens }) => hens);

		if(this.hens.length > 0 && this.mesh === null) {
			this.mount();
		}

		if(this.mesh !== null) {

			this.mesh.count = this.hens.length;
			this.mesh.visible = (this.hens.length > 0);
			// Les rangs changent : celle qui vit hors du cadre ne se dessine pas avec les os d'une autre
			this.data.fill(0);
			this.posed = null;
			this.hens.forEach(({ held }) => { held.lean = null; });

			for(const [index, hen] of this.hens.entries()) {
				this.mesh.setColorAt(index, this.color.set(PLUMAGES[hen.rank]));
			}

			if(this.mesh.instanceColor !== null) {
				this.mesh.instanceColor.needsUpdate = true;
			}

		}

	}

	// Le pied de la rampe d'un poulailler, dont le modèle se recentre sur sa boite (`MapSceneDecor.base()`)
	static foot(e, [min, max]) {

		const G = ScenePlanGeometry;
		const { right, front } = MapSceneDecor.axes(e);
		const [x, z] = MapSceneHens.COOPS[e.kit];

		return G.add(e.p, G.add(G.mul(right, (x - (min[0] + max[0]) / 2) * e.size), G.mul(front, (z - (min[2] + max[2]) / 2) * e.size)));

	}

	// Si une poule de ce poulailler tient au point `{ x, z }` de la scène, avec `room` mètres libres autour d'elle
	free({ foot, blocks }, { x, z }, room) {

		const { REACH, ROOM } = MapSceneHens;
		const p = { x, n: -z };

		return Math.hypot(p.x - foot.x, p.n - foot.n) <= REACH + ROOM - room
			&& MapSceneFauna.clear(p, blocks, room)
			&& (this.meadow.barred === null || [[0, 0], [room, 0], [-room, 0], [0, room], [0, -room]].every(([x, n]) => this.meadow.barred({ x: p.x + x, n: p.n + n }) === false))
			&& (this.landscape()?.hamlet?.clear(p.x, p.n, room) ?? true);

	}

	// Si une poule passe par les points `points` et peut repartir du dernier, jugé d'abord : c'est lui qui manque de place le plus souvent.
	// Deux points d'une route sont à moins de cinq centimètres, un sur quatre suffit
	holds(flock, points) {

		const { ROOM, BEND } = MapSceneHens;
		const last = points.length - 1;

		for(let i = last; i >= 0; i -= 4) {
			if(this.free(flock, points[i], (i === last) ? ROOM + BEND : ROOM) === false) {
				return false;
			}
		}

		return true;

	}

	// Si les points `points`, un sur quatre là aussi, restent à `apart` mètres de la place des autres poules, et de leur route quand elles marchent
	alone(points, apart, hen = null) {

		const some = (list, test) => {
			for(let i = 0; i < list.length + 3; i += 4) {
				if(test(list[Math.min(i, list.length - 1)])) {
					return true;
				}
			}
			return false;
		};

		return this.flocks.every(({ hens }) => hens.every(other => other === hen || some(other.walk?.points ?? [other.stance], a => some(points, b => Math.hypot(a.x - b.x, a.z - b.z) < apart)) === false));

	}

	/**
	 * Pose la poule `rank` d'un poulailler devant sa rampe, là où rien qui se dresse ne l'en sépare. Sans place, elle n'est pas là.
	 */
	seat(flock, rank) {

		const { SEATS, REACH, SPREAD } = MapSceneHens;
		const { right, front } = MapSceneDecor.axes(flock.e);
		const G = ScenePlanGeometry;

		for(let i = 0; i < SEATS; i++) {

			const angle = (flock.random() * 2 - 1) * 2;
			const away = 1 + flock.random() * (REACH - 1);
			const turn = flock.random() * Math.PI * 2;
			const way = G.add(G.mul(front, Math.cos(angle)), G.mul(right, Math.sin(angle)));
			const p = G.add(flock.foot, G.mul(way, away));
			const stance = { x: p.x, z: -p.n, turn };

			if(this.alone([stance], SPREAD) === false || this.holds(flock, [stance]) === false) {
				continue;
			}

			// Un pas de vingt centimètres ne saute aucune clôture
			const steps = Math.ceil(away / .2);

			if(Array.from({ length: steps }, (_, k) => G.lerp(flock.foot, p, k / steps)).every(q => MapSceneFauna.clear(q, flock.walls, 0)) === false) {
				continue;
			}

			const hen = { rank, stance, phase: rank * 2.1, act: 'look', age: 0, beat: 1, beats: 1, walk: null, held: { lean: null, height: 0, floor: 0 } };

			// Immobile, l'une picore et la suivante lève la tête, un regard de côté
			if(this.still) {
				Object.assign(hen, (rank % 2 === 0) ? { act: 'peck', age: .3 } : { act: 'look', age: 1.5, beats: 3 });
			}

			flock.hens.push(hen);

			return;

		}

	}

	/**
	 * Ce qu'une poule fait ensuite. Elle ne se tourne qu'en marchant, et après avoir gratté elle picore ce qu'elle a trouvé.
	 */
	decide(flock, hen) {

		const { ACTS, WALK } = MapSceneHens;
		const pick = flock.random();
		const long = flock.random();
		const walk = (hen.act !== 'scratch' && pick < ACTS[0][1]) ? this.route(flock, hen) : null;
		const [act, , beat, [least, most]] = (hen.act === 'scratch' || pick < ACTS[0][1]) ? ACTS[1] : ACTS.find(([, share]) => pick < share);

		hen.age = 0;
		hen.walk = null;
		// Elle a pu marcher hors du cadre depuis sa dernière pose
		hen.held.lean = null;

		if(walk !== null) {
			hen.act = 'walk';
			hen.walk = new MapSceneGait({ ...walk, ...WALK, pace: WALK.pace * (1 + .12 * Math.sin(hen.phase)), feet: MapSceneHen.feet(this.legs) });
			return;
		}

		hen.act = act;
		hen.beat = beat * (1 + .15 * Math.sin(hen.phase * 3));
		hen.beats = least + Math.floor(long * (most - least + 1));

	}

	// Une route libre de bout en bout, un virage puis une ligne droite, ou null. Un tirage sur deux la ramène du côté de la rampe, sans quoi
	// une poule partie dans un recoin y resterait
	route(flock, hen) {

		const { ROUTES, BEND, APART, SPREAD, AHEAD: [short, far] } = MapSceneHens;
		const { x, z, turn } = hen.stance;
		const home = Math.atan2(flock.foot.x - x, -flock.foot.n - z) - turn;

		for(let i = 0; i < ROUTES; i++) {

			const aim = (flock.random() * 2 - 1) * Math.PI;
			const veer = (i % 2 === 0) ? aim : Math.atan2(Math.sin(home + aim / 4), Math.cos(home + aim / 4));
			const ahead = short + flock.random() * (far - short) * (1 - i / ROUTES);
			const bend = Math.abs(veer) * BEND;
			const stretches = [[bend, Math.sign(veer) / BEND], [ahead, 0]];
			const end = MapSceneHen.along(hen.stance, stretches, bend + ahead);

			// Le bout manque de place le plus souvent : le reste de la route ne se trace que quand il est libre
			if(this.alone([end], SPREAD, hen) === false || this.holds(flock, [end]) === false) {
				continue;
			}

			const route = MapSceneHen.trace(hen.stance, stretches);

			if(this.holds(flock, route.points) && this.alone(route.points, APART, hen)) {
				return route;
			}

		}

		return null;

	}

	/**
	 * Une image, `perMetre` étant les pixels par mètre de la vue. Hors du cadre, une poule vit sans que ses pattes se calculent.
	 */
	frame(time, perMetre, camera) {

		const { SCALE, FAINT, SMALL, PAUSE } = MapSceneHens;
		const { meadow, decor } = this;

		// Le pré relit les emprises du décor à la même image, juste avant ; le paysage ferme le sol, bâtit et déplace les pancartes
		const ground = [meadow.print, meadow.barred, this.landscape()?.hamlet, decor.sign, decor.boards[0]?.base];

		if(ground.some((value, index) => value !== this.ground[index]) || this.flocks.some(flock => this.moved(flock))) {
			this.ground = ground;
			this.read();
		}

		const seconds = time / 1000;
		// Un onglet qui revient ne rattrape pas son absence
		const dt = (this.last === null || this.still) ? 0 : Math.min(.1, Math.max(0, seconds - this.last));
		this.last = seconds;

		if(this.hens.length === 0) {
			return;
		}

		// Vue d'assez loin, une poule vit à chaque image et ne se pose qu'une fois sur deux
		const posed = (perMetre >= SMALL || this.posed === null || Math.abs(seconds - this.posed) >= PAUSE);
		let drawn = false;

		if(MapSceneInsects.faint(this.socle.baked.index.models.poule.d, SCALE, perMetre, FAINT) === false) {

			let index = 0;

			if(posed) {
				this.fauna.aim(camera);
				this.posed = seconds;
			}

			for(const flock of this.flocks) {
				for(const hen of flock.hens) {

					this.live(flock, hen, dt);

					if(posed) {

						const { x, z } = hen.stance;
						const floor = this.geometry.height(x, -z);

						if(this.fauna.framed(this.at.set(x, floor, z))) {
							this.write(index, this.pose(hen, floor));
							drawn = true;
						}

					}

					index++;

				}
			}

			if(posed === false) {
				return;
			}

		}

		// Sorties du calque que la caméra dessine et non masquées : le plafond de triangles garde leur place (`MapSceneSwallows.frame()`)
		this.mesh.layers.mask = drawn ? 1 : 0;

		if(drawn) {
			this.texture.needsUpdate = true;
			this.mesh.instanceMatrix.needsUpdate = true;
		}

	}

	live(flock, hen, dt) {

		hen.age += dt;

		if(hen.age >= (hen.walk?.duration ?? hen.beat * hen.beats)) {

			if(hen.walk !== null) {
				hen.walk.place(hen.walk.length, hen.stance);
			}

			this.decide(flock, hen);

		} else if(hen.walk !== null) {
			hen.walk.body(hen.age, hen.stance);
		}

	}

	/**
	 * La pose d'une poule debout sur un sol à l'altitude `floor` : le corps, la tête, puis chaque patte de sa hanche à son pied. Chaque temps
	 * d'un geste part de la poule au repos et y revient. Rend faux quand la tête seule a bougé : une poule qui regarde ou qui tapote l'herbe
	 * tient son corps et ses pattes, quatre images sur dix.
	 */
	pose(hen, floor) {

		const { WALK, PECK, SCRATCH, SCALE, GLANCE } = MapSceneHens;
		const { stance, act, walk } = hen;
		const { root, bones, legs, claw, stand } = this;
		const rank = Math.floor(hen.age / hen.beat);
		const share = hen.age / hen.beat - rank;

		let lean = 0;
		let neck = 0;
		let yaw = 0;
		let height = 0;
		let raking = 0;

		if(act === 'walk') {

			const drive = MapScene.smooth(0, 1, walk.drive(hen.age));
			const beat = 4 * Math.PI * (hen.age * walk.pace + walk.duty / 2);

			height = (WALK.bob * Math.cos(beat) - WALK.sink) * drive;
			lean = WALK.lean * drive;
			neck = WALK.nod * Math.sin(beat) * drive;

		} else if(act === 'peck') {

			const down = MapScene.smooth(0, .2, share) * MapScene.smooth(0, .2, .85 - share);

			lean = PECK.lean * down;
			neck = PECK.neck * down - PECK.tap * down * (.5 - .5 * Math.cos(2 * Math.PI * PECK.taps * MapScene.smooth(.2, .65, share)));
			height = -PECK.sink * down;

		} else if(act === 'scratch') {

			const down = MapScene.smooth(0, 1, hen.age / hen.beat * 2) * MapScene.smooth(0, 1, (hen.beats - hen.age / hen.beat) * 2);

			lean = SCRATCH.lean * down;
			neck = SCRATCH.neck * down;
			height = -SCRATCH.sink * down;
			raking = down;

		} else {

			// Un regard franc, puis la tête tient sa place jusqu'au suivant : de face au premier, et de face à la fin
			const glance = k => (k <= 0 || k >= hen.beats) ? 0 : GLANCE * Math.sin(k * 2.4 + hen.phase);
			yaw = glance(rank) + (glance(rank + 1) - glance(rank)) * MapScene.smooth(0, .2, share);

		}

		// Le corps bascule autour de ses hanches, et non de ses pieds
		const hips = legs[0].hip.y;

		height += hips * (1 - Math.cos(lean));

		bones.tete.rotation.set(neck, yaw, 0);

		const moving = (walk !== null || raking > 0);
		const held = hen.held;

		if(moving === false && held.lean === lean && held.height === height && held.floor === floor) {
			return false;
		}

		held.lean = moving ? null : lean;
		held.height = height;
		held.floor = floor;

		const back = hips * Math.sin(lean) * SCALE;
		const facingX = Math.sin(stance.turn);
		const facingZ = Math.cos(stance.turn);

		root.position.set(stance.x - facingX * back, floor + height * SCALE, stance.z - facingZ * back);
		root.rotation.set(lean, stance.turn, 0);

		stand.x = root.position.x;
		stand.z = root.position.z;
		stand.turn = stance.turn;

		for(let index = 0; index < legs.length; index++) {

			const { ankle } = legs[index];
			let lift = 0;

			if(walk !== null) {
				walk.foot(index, hen.age, SCALE, claw);
				lift = WALK.lift * claw.air;
			} else {

				let ahead = ankle.z;

				// La patte part devant, racle, puis revient se poser
				if(raking > 0 && rank % 2 === index) {
					const forth = MapScene.smooth(0, .3, share) * SCRATCH.ahead - MapScene.smooth(.3, .6, share) * (SCRATCH.ahead + SCRATCH.behind) + MapScene.smooth(.6, 1, share) * SCRATCH.behind;
					ahead += forth * raking;
					lift = SCRATCH.lift * raking * (Math.sin(Math.PI * Math.min(1, share / .3)) + Math.sin(Math.PI * Math.max(0, (share - .6) / .4)));
				}

				claw.x = stance.x + (ankle.x * facingZ + ahead * facingX) * SCALE;
				claw.z = stance.z + (ahead * facingZ - ankle.x * facingX) * SCALE;
				claw.turn = stance.turn;

			}

			// Sur une pente, chaque pied descend ou monte à son propre sol
			MapSceneHen.step(legs[index], claw, stand, SCALE, height + (floor - this.geometry.height(claw.x, -claw.z)) / SCALE, lean, lift);

		}

		return true;

	}

	// La place d'une poule dans son instance, et celle de ses os dans sa ligne de la texture : tous si `whole`, sinon la tête seule
	write(index, whole) {

		const { root, bones, matrix, data, names } = this;

		if(whole) {
			this.mesh.instanceMatrix.array.set(matrix.makeRotationFromEuler(root.rotation).scale(this.size).setPosition(root.position).elements, index * 16);
		}

		for(let rank = 0; rank < names.length; rank++) {

			if(whole === false && names[rank] !== 'tete') {
				continue;
			}

			const { rotation, position } = bones[names[rank]];
			const { elements } = matrix.makeRotationFromEuler(rotation).setPosition(position);
			const at = (index * names.length + rank) * 12;

			for(let column = 0; column < 4; column++) {
				data[at + column] = elements[column * 4];
				data[at + 4 + column] = elements[column * 4 + 1];
				data[at + 8 + column] = elements[column * 4 + 2];
			}

		}

	}

	dispose() {

		if(this.mesh === null) {
			return;
		}

		this.parent.remove(this.mesh);
		this.mesh.geometry.dispose();
		this.mesh.dispose();
		this.material.dispose();
		this.texture.dispose();

	}

}

/**
 * Le fond du pré hors des planches : prairie fleurie, herbe à touffes ou les deux mêlées, que la structure choisit et qu'une
 * parcelle peut changer pour elle. Il reste uni sur BAND mètres autour des parcelles, des jardins et des planches, pour que
 * l'herbe ne dispute pas la lecture de ce qui est cultivé.
 *
 * Il tient en deux couches. Le nuanceur du pré peint les crêtes des touffes et les fleurs partout hors de la bande, sans un
 * triangle de plus. Des touffes et des fleurs en volume, TRIANGLES triangles au plus, se serrent sur une lisière de RING mètres
 * au-delà de la bande : c'est là que l'œil regarde, et aucun budget ne couvrirait le pré entier. Une fleur ne s'ouvre qu'entre les
 * semaines FLOWER_WEEKS, une touffe reste toute l'année.
 */
class MapSceneMeadow {

	// La plus forte des touffes peintes, à laquelle le masque rapporte celle de chaque case
	static TUFTS_MAX = .13;

	// La bande laisse passer un paysan et sa brouette sans fleur ni touffe, et reste lisible en vue d'ensemble
	static BAND = 3;
	static RING = 10;
	static TRIANGLES = 10000;
	static FLOWER_WEEKS = [14, 44];
	// Les places qu'une image relit quand le pré se repose
	static SLICE = 420;

	// Le masque tient sur MASK_SIDE cases au plus de côté, jamais plus fines que MASK_STEP mètres
	static MASK_SIDE = 1024;
	static MASK_STEP = .25;

	// Une fleur, peinte ou en volume, est pleine à partir de FLOWER_PIXELS[1] pixels dans la profondeur de l'écran et s'efface en
	// fondu jusqu'à FLOWER_PIXELS[0] : plus petite, elle ne se lit plus comme une fleur, et le pré vu de loin s'en crible de points
	// d'un pixel
	static FLOWER_PIXELS = [1.6, 4];

	// La part des cases de 0,6 m que le nuanceur fleurit à la force 1, hors des taches de prairie puis en leur cœur
	static FLOWER_SHARE = [.03, .28];

	// Marguerite, bouton d'or, trèfle, centaurée, coquelicot
	static FLOWERS = ['#fbfaf2', '#f3d23a', '#e9a7c8', '#7f8fe0', '#e5553f'];
	static TUFT_SHADES = ['#ffffff', '#e8f0d8', '#d8e6c0'];

	// La taille des volumes, plus grande que nature pour se lire au zoom où l'on regarde la lisière, puis la hauteur de la corolle d'une
	// fleur à la taille 1 et son rayon
	static SCALE = 1.6;
	static FLOWER_HEIGHT = .28;
	static FLOWER_RADIUS = .1;

	constructor({ THREE, plan, geometry, decor, material, grassZones, parent, gradientMap }) {

		this.THREE = THREE;
		this.geometry = geometry;
		this.decor = decor;
		this.parent = parent;
		this.grassZones = grassZones;

		this.meadow = plan.terrain.meadow;
		this.zones = new Map(plan.zones.map(zone => [zone.id, MapScene.readMeadow(zone.decorMeadow)]));
		this.grasses = new Map(plan.zones.map(zone => [zone.id, MapScene.readGrass(zone.decorGrass)]));
		this.grassed = MapSceneCrops.grassed(plan);

		this.uniforms = {
			meadowMask: { value: null },
			meadowBox: { value: new THREE.Vector4() },
			meadowDefault: { value: new THREE.Vector2() },
			meadowBloom: { value: 0 },
			meadowRatio: { value: 1 }
		};

		this.box = this.footprint();
		this.lay();
		this.paintMask();
		this.paintGrass();

		MapScene.meadowTexture(material, this.uniforms);

		const volume = new THREE.MeshToonMaterial({ vertexColors: true, side: THREE.DoubleSide, gradientMap });

		// Les pixels CSS d'un mètre au sol dans la profondeur de l'écran, que `fade()` pose à chaque image
		this.pixels = { value: 0 };

		this.kinds = {
			tuft: { geometry: MapSceneMeadow.tuftGeometry(THREE), colors: MapSceneMeadow.TUFT_SHADES, material: volume },
			flower: { geometry: MapSceneMeadow.flowerGeometry(THREE), colors: MapSceneMeadow.FLOWERS, material: MapSceneMeadow.flowerMaterial(volume, this.pixels) }
		};

		this.seeds = this.sow();
		this.widest = this.seeds.reduce((widest, seed) => Math.max(widest, seed.scale), 0);

		for(const [name, kind] of Object.entries(this.kinds)) {
			kind.triangles = kind.geometry.attributes.position.count / 3;
			kind.mesh = new THREE.InstancedMesh(kind.geometry, kind.material, Math.max(1, Math.floor(MapSceneMeadow.TRIANGLES / kind.triangles)));
			kind.mesh.count = 0;
			kind.mesh.receiveShadow = true;
			// Les instances couvrent toute la lisière et se reposent quand le décor bouge : la sphère englobante serait à refaire à chaque fois
			kind.mesh.frustumCulled = false;
			kind.name = name;
			parent.add(kind.mesh);
		}

		// Les fleurs du pré visibles ce jour, où papillons et abeilles se posent, et si la vue les a toutes effacées (`fade()`)
		this.flowers = [];
		this.faded = false;
		this.week = null;
		this.dirty = true;
		this.work = null;
		// Les emprises se lisent à la première image, le champ ayant posé le décor avant que le pré n'existe
		this.moved = true;
		this.print = null;
		this.footprints = [];
		this.areas = new WeakMap();
		this.barred = null;

		this.matrix = new THREE.Matrix4();
		this.quaternion = new THREE.Quaternion();
		this.size = new THREE.Vector3();
		this.position = new THREE.Vector3();
		this.color = new THREE.Color();
		this.up = new THREE.Vector3(0, 1, 0);

	}

	// La boite du plan, élargie de ce que la bande et la lisière prennent au-delà du dernier tracé
	footprint() {

		const g = this.geometry;
		const points = [...[...g.zones.values()].flat(), ...[...g.plots.values()].flatMap(plot => plot.points), ...g.beds.flatMap(bed => g.corners(bed))];
		const margin = MapSceneMeadow.BAND + MapSceneMeadow.RING + 2;

		if(points.length === 0) {
			return null;
		}

		const { x0, x1, n0, n1 } = MapSceneDecor.extent(points);
		const w = x1 - x0 + 2 * margin;
		const h = n1 - n0 + 2 * margin;
		const step = Math.max(MapSceneMeadow.MASK_STEP, Math.max(w, h) / MapSceneMeadow.MASK_SIDE);

		return { x: x0 - margin, n: n0 - margin, w, h, step, columns: Math.ceil(w / step), rows: Math.ceil(h / step) };

	}

	/**
	 * Chaque case de la boite dont le centre tombe dans le polygone `points`, par balayage de lignes : `visit` reçoit son index.
	 */
	fill(points, visit) {

		const box = this.box;
		const ns = points.map(p => p.n);
		const j0 = Math.max(0, Math.ceil((Math.min(...ns) - box.n) / box.step - .5));
		const j1 = Math.min(box.rows - 1, Math.floor((Math.max(...ns) - box.n) / box.step - .5));

		for(let j = j0; j <= j1; j++) {

			const n = box.n + (j + .5) * box.step;
			const crossings = [];

			for(let k = 0; k < points.length; k++) {
				const a = points[k];
				const b = points[(k + 1) % points.length];
				if((a.n > n) !== (b.n > n)) {
					crossings.push(a.x + (n - a.n) * (b.x - a.x) / (b.n - a.n));
				}
			}

			crossings.sort((a, b) => a - b);

			for(let k = 0; k + 1 < crossings.length; k += 2) {
				const i0 = Math.max(0, Math.ceil((crossings[k] - box.x) / box.step - .5));
				const i1 = Math.min(box.columns - 1, Math.floor((crossings[k + 1] - box.x) / box.step - .5));
				for(let i = i0; i <= i1; i++) {
					visit(j * box.columns + i);
				}
			}

		}

	}

	// Les cases que le tour du polygone `points` traverse, échantillonné à la demi-case : un polygone plus fin qu'une case y passe aussi
	outline(points, visit) {

		const step = this.box.step / 2;

		points.forEach((a, k) => {
			const b = points[(k + 1) % points.length];
			const count = Math.max(1, Math.ceil(Math.hypot(b.x - a.x, b.n - a.n) / step));
			for(let t = 0; t <= count; t++) {
				const cell = this.cell(a.x + (b.x - a.x) * t / count, a.n + (b.n - a.n) * t / count);
				if(cell !== -1) {
					visit(cell);
				}
			}
		});

	}

	/**
	 * La distance en mètres de chaque case à la plus proche des cases `sources`, par la transformée exacte de Felzenszwalb et
	 * Huttenlocher, ligne par ligne puis colonne par colonne : un passage linéaire, quel que soit le nombre de planches. Par tranches, pour
	 * le paysage qui se monte entre deux images.
	 */
	static *distance(sources, columns, rows, step) {

		const squared = new Float32Array(sources.length);
		const size = Math.max(columns, rows);
		const f = new Float32Array(size);
		const v = new Int32Array(size);
		const z = new Float32Array(size + 1);

		yield* MapScene.slices(rows, 40, j => {
			for(let k = j * columns; k < (j + 1) * columns; k++) {
				squared[k] = sources[k] ? 0 : 1e20;
			}
		});

		// Une ligne ou une colonne de `length` cases, la première à `offset`, les suivantes de `stride` en `stride`
		const pass = (offset, stride, length) => {

			for(let q = 0; q < length; q++) {
				f[q] = squared[offset + q * stride];
			}

			let k = 0;
			v[0] = 0;
			z[0] = -Infinity;
			z[1] = Infinity;

			for(let q = 1; q < length; q++) {
				let s = ((f[q] + q * q) - (f[v[k]] + v[k] * v[k])) / (2 * q - 2 * v[k]);
				while(s <= z[k]) {
					k--;
					s = ((f[q] + q * q) - (f[v[k]] + v[k] * v[k])) / (2 * q - 2 * v[k]);
				}
				k++;
				v[k] = q;
				z[k] = s;
				z[k + 1] = Infinity;
			}

			k = 0;

			for(let q = 0; q < length; q++) {
				while(z[k + 1] < q) {
					k++;
				}
				const r = v[k];
				squared[offset + q * stride] = (q - r) * (q - r) + f[r];
			}

		};

		// Une ligne sans source n'a rien à étendre
		yield* MapScene.slices(rows, 40, j => { if(sources.subarray(j * columns, (j + 1) * columns).some(Boolean)) pass(j * columns, 1, columns); });
		yield* MapScene.slices(columns, 40, i => pass(i, columns, rows));
		yield;

		for(let k = 0; k < squared.length; k++) {
			squared[k] = Math.sqrt(squared[k]) * step;
		}

		return squared;

	}

	/**
	 * La distance de chaque case à ce qui reste uni, une fois pour la scène : les jardins tracés et les planches, pleins, et le tour
	 * des parcelles, une parcelle étant un pré. Elle ne dépend que des tracés, que la scène ne change pas.
	 */
	lay() {

		if(this.box === null) {
			return;
		}

		const g = this.geometry;
		const sources = new Uint8Array(this.box.columns * this.box.rows);
		const mark = cell => { sources[cell] = 1; };

		// Un jardin sans tracé prend le contour de toute sa parcelle (`ScenePlanGeometry`) : c'est le pré de la parcelle, que seuls son
		// contour, ses jardins tracés et ses planches bordent d'une bande. Un jardin de pérennes est un pré planté : ni lui ni ses
		// planches ne se bordent
		const plots = [...g.plots.values()].filter(({ plot, drawn }) => drawn && this.grassed.has(plot.id) === false).map(({ points }) => points);
		const beds = g.beds.filter(bed => this.grassed.has(bed.plot) === false).map(bed => g.corners(bed));

		for(const points of [...plots, ...beds]) {
			this.fill(points, mark);
			this.outline(points, mark);
		}

		for(const points of g.zones.values()) {
			this.outline(points, mark);
		}

		// Le pré se pose avec la scène, sans rendre la main
		this.distance = MapScene.through(MapSceneMeadow.distance(sources, this.box.columns, this.box.rows, this.box.step));

	}

	/**
	 * Le fond de chaque case : celui de sa zone quand elle en a un, celui de la structure sinon. Le masque porte la bande unie en
	 * rouge, son bord fondu sur un mètre, et la force des touffes et des fleurs peintes en vert et en bleu, que le filtrage fond d'une
	 * zone à l'autre.
	 */
	paintMask() {

		const M = MapScene.MEADOWS;
		const names = Object.keys(M);

		this.uniforms.meadowDefault.value.set(M[this.meadow].shaderTufts / MapSceneMeadow.TUFTS_MAX, M[this.meadow].shaderFlowers);

		if(this.box === null) {
			return;
		}

		const box = this.box;
		const cells = box.columns * box.rows;

		this.cells = new Uint8Array(cells).fill(names.indexOf(this.meadow));

		for(const [id, meadow] of this.zones) {
			if(meadow !== null && this.geometry.zones.has(id)) {
				const k = names.indexOf(meadow);
				this.fill(this.geometry.zones.get(id), cell => { this.cells[cell] = k; });
			}
		}

		const forces = names.map(name => [Math.round(255 * M[name].shaderTufts / MapSceneMeadow.TUFTS_MAX), Math.round(255 * M[name].shaderFlowers)]);
		const band = MapSceneMeadow.BAND;
		const data = new Uint8Array(cells * 4);

		for(let i = 0; i < cells; i++) {
			const force = forces[this.cells[i]];
			const fade = this.distance[i] - band + .5;
			data[i * 4] = (fade <= 0) ? 255 : (fade >= 1) ? 0 : 255 * (1 - fade);
			data[i * 4 + 1] = force[0];
			data[i * 4 + 2] = force[1];
			data[i * 4 + 3] = 255;
		}

		const THREE = this.THREE;
		const texture = new THREE.DataTexture(data, box.columns, box.rows, THREE.RGBAFormat);
		texture.magFilter = THREE.LinearFilter;
		texture.minFilter = THREE.LinearFilter;
		texture.needsUpdate = true;

		this.uniforms.meadowMask.value?.dispose();
		this.uniforms.meadowMask.value = texture;
		this.uniforms.meadowBox.value.set(box.x, box.n, box.w, box.h);

	}

	/**
	 * L'herbe d'une parcelle choisie depuis le terrain, null pour celle qui reprend l'herbe de la structure.
	 */
	chooseGrass(grass, zone) {

		this.grasses.set(zone, MapScene.readGrass(grass));
		this.paintGrass();

	}

	/**
	 * Le masque des herbes des parcelles, sur les cases du masque du pré. Une case porte un rang, que le filtrage ne doit pas fondre
	 * d'une parcelle à l'autre : il est au plus proche. La boite rendue au nuanceur est celle des cases, que `fill()` place à leur
	 * centre, et non celle du plan, plus courte d'une fraction de case.
	 */
	paintGrass() {

		if(this.box === null) {
			return;
		}

		const box = this.box;
		const names = Object.keys(MapScene.GRASSES);
		const ranks = new Uint8Array(box.columns * box.rows);

		for(const [id, grass] of this.grasses) {
			if(grass !== null && this.geometry.zones.has(id)) {
				const rank = names.indexOf(grass) + 1;
				this.fill(this.geometry.zones.get(id), cell => { ranks[cell] = rank; });
			}
		}

		const THREE = this.THREE;
		const texture = new THREE.DataTexture(ranks, box.columns, box.rows, THREE.RedFormat);
		texture.magFilter = THREE.NearestFilter;
		texture.minFilter = THREE.NearestFilter;
		texture.generateMipmaps = false;
		texture.unpackAlignment = 1;
		texture.needsUpdate = true;

		const uniforms = this.grassZones;
		uniforms.grassMask.value?.dispose();
		uniforms.grassMask.value = texture;
		uniforms.grassBox.value.set(box.x, box.n, box.columns * box.step, box.rows * box.step);

	}

	cell(x, n) {

		const box = this.box;
		const i = Math.floor((x - box.x) / box.step);
		const j = Math.floor((n - box.n) / box.step);

		return (i < 0 || j < 0 || i >= box.columns || j >= box.rows) ? -1 : j * box.columns + i;

	}

	/**
	 * Les places des volumes, tirées à graine fixe sur la lisière, hors de la bande, groupées en taches comme dans un vrai pré. Chacune
	 * garde son tirage : le fond change ce qui y pousse, pas où.
	 */
	sow() {

		if(this.box === null) {
			return [];
		}

		const box = this.box;
		const random = MapSceneCrops.random(77);
		const seeds = [];
		const smallest = Math.min(...Object.values(this.kinds).map(kind => kind.geometry.attributes.position.count / 3));

		// Assez de places pour le budget même si toutes prenaient le volume le plus léger
		const wanted = Math.floor(MapSceneMeadow.TRIANGLES / smallest);

		for(let tries = 0; seeds.length < wanted && tries < wanted * 400; tries++) {

			const x = box.x + random() * box.w;
			const n = box.n + random() * box.h;
			const cell = this.cell(x, n);

			// Hors de la bande et de son bord fondu, dans la lisière
			if(cell === -1 || this.distance[cell] < MapSceneMeadow.BAND + .5 || this.distance[cell] > MapSceneMeadow.BAND + MapSceneMeadow.RING) {
				continue;
			}

			const patch = .5 + .5 * Math.sin(x * .09 + Math.sin(n * .07) * 2) * Math.cos(n * .08 + Math.sin(x * .05));

			if(random() > patch * patch + .08) {
				continue;
			}

			seeds.push({ x, n, cell, pick: random(), turn: random() * Math.PI * 2, scale: MapSceneMeadow.SCALE * (.75 + random() * .5), shade: random() });

		}

		return seeds;

	}

	/**
	 * Le fond de la structure ou d'une parcelle choisi depuis le terrain : le masque se repeint, les volumes se reposent à l'image
	 * suivante. `zone` est null pour la structure, `meadow` null pour une parcelle qui reprend le fond de la structure.
	 */
	choose(meadow, zone = null) {

		if(zone === null) {
			this.meadow = MapScene.readTerrain({ meadow }).meadow;
		} else {
			this.zones.set(zone, MapScene.readMeadow(meadow));
		}

		this.paintMask();
		this.dirty = true;

	}

	// Le décor prévient de tout ce qui change son rendu, la saison de ses feuilles comprise, donc à chaque jour d'une lecture : le
	// pré relit les emprises à l'image suivante, et ne se repose que si l'une d'elles a bougé, une touffe ne poussant ni dans un
	// bâtiment, ni sur un chemin, ni dans l'eau
	changed() {
		this.moved = true;
	}

	/**
	 * Ce qui ferme le sol au pré : `barred(p)` est vrai sur le fond entre deux lieux, et sur les routes, les eaux et les champs cultivés du
	 * paysage. Null quand rien ne le ferme.
	 */
	bar(barred) {
		this.barred = barred;
		this.dirty = true;
	}

	/**
	 * Le pré ne se repose pas dans l'image qui a changé le décor ou le paysage : il avance d'une tranche par image, et ce qui change pendant ce
	 * temps attend la suivante. La première image le veut entier.
	 */
	frame(week) {

		const bloom = (week >= MapSceneMeadow.FLOWER_WEEKS[0] && week <= MapSceneMeadow.FLOWER_WEEKS[1]);
		const first = (this.print === null);

		if(week !== this.week) {
			this.week = week;
			this.uniforms.meadowBloom.value = bloom ? 1 : 0;
			this.dirty = true;
		}

		if(this.moved) {

			this.moved = false;

			const footprints = this.occupied();
			const print = footprints.map(({ print }) => print).join('|');

			if(print !== this.print) {
				this.print = print;
				this.footprints = footprints;
				this.dirty = true;
			}

		}

		if(first) {
			this.dirty = false;
			MapScene.through(this.settle(bloom));
		} else if(this.work !== null) {

			if(this.work.next().done) {
				this.work = null;
			}

		} else if(this.dirty) {
			// La première tranche attend l'image suivante : celle-ci a déjà relu les emprises
			this.dirty = false;
			this.work = this.settle(bloom);
		}

	}

	/**
	 * Les fleurs s'effacent selon les pixels CSS `pixels` d'un mètre au sol dans la profondeur de l'écran, que le rendu multiplie
	 * par `ratio`. Une fleur d'un pixel CSS se lit comme un point quelle que soit la densité de l'écran : le nuanceur du pré, qui
	 * mesure en pixels physiques, y revient par `ratio`. Le nuanceur de chaque fleur en volume lit sa propre échelle, et leur
	 * maillage se retire quand même la plus grande ne fait plus FLOWER_PIXELS[0] pixels.
	 */
	fade(pixels, ratio) {
		this.pixels.value = pixels;
		this.uniforms.meadowRatio.value = ratio;
		this.faded = (2 * MapSceneMeadow.FLOWER_RADIUS * this.widest * pixels <= MapSceneMeadow.FLOWER_PIXELS[0]);
		this.kinds.flower.mesh.visible = (this.faded === false);
	}

	/**
	 * Les emprises du décor que l'on voit, en rectangles avec leur boite, chacune avec son élément et ce qui la distingue d'une autre, au centimètre.
	 * Un élément qui n'a pas changé garde la sienne : un calque qui se remontre les recalculerait toutes dans la même image.
	 */
	occupied() {

		return this.decor.elements.filter(e => this.decor.laid(e)).map(e => {

			const read = [e.p.x, e.p.n, e.angle, e.size, e.width, e.depth, e.thick, e.path, e.feet];
			let area = this.areas.get(e);

			if(area === undefined || read.some((value, i) => value !== area.read[i])) {
				const { pieces, box } = MapSceneDecor.footprint(e);
				area = { e, read, pieces, box, print: pieces.map(({ box }) => [box.x0, box.x1, box.n0, box.n1].map(value => Math.round(value * 100)).join(',')).join(';') };
				this.areas.set(e, area);
			}

			return area;

		});

	}

	static covers(footprints, p) {

		const G = ScenePlanGeometry;

		return footprints.some(({ pieces, box }) => p.x >= box.x0 && p.x <= box.x1 && p.n >= box.n0 && p.n <= box.n1 && pieces.some(({ rectangle: r, box: b }) => {

			if(p.x < b.x0 || p.x > b.x1 || p.n < b.n0 || p.n > b.n1) {
				return false;
			}

			const d = G.sub(p, r.origin);
			const along = G.dot(d, r.w);
			const across = G.dot(d, r.u);

			return along >= 0 && along <= r.width && across >= 0 && across <= r.length;

		}));

	}

	/**
	 * Chaque place prend le volume que le fond de sa case lui donne, à la hauteur du sol, et se retire sous le décor. Les fleurs se
	 * ferment hors de leur saison. Le budget de triangles se compte sur les places dans leur ordre de semis, posées ou non : la première qui le dépasserait arrête
	 * le semis, au même endroit en toute saison et quel que soit le décor. Par tranches de SLICE places.
	 */
	*settle(bloom) {

		const names = Object.keys(MapScene.MEADOWS);
		const { footprints, barred, cells } = this;
		const { tuft, flower } = this.kinds;
		// Ce qui se pose s'écrit à part : les volumes d'avant restent montrés jusqu'au dernier
		const placed = new Map([tuft, flower].map(kind => [kind, { matrices: [], tints: [] }]));
		const flowers = [];
		let budget = 0;

		for(const [rank, seed] of this.seeds.entries()) {

			if(rank > 0 && rank % MapSceneMeadow.SLICE === 0) {
				yield;
			}

			const meadow = MapScene.MEADOWS[names[cells[seed.cell]]];
			const kind = (seed.pick < meadow.tufts) ? tuft : (seed.pick < meadow.tufts + meadow.flowers) ? flower : null;

			if(kind === null) {
				continue;
			}

			if(budget + kind.triangles > MapSceneMeadow.TRIANGLES) {
				break;
			}

			budget += kind.triangles;

			// Une place couverte ou une fleur fermée garde sa part du budget : le décor posé ou l'hiver feraient sinon pousser au loin
			// des volumes qu'un retrait ou l'été retireraient
			if(MapSceneMeadow.covers(footprints, seed) || (barred !== null && barred(seed)) || (kind === flower && bloom === false)) {
				continue;
			}

			const y = this.geometry.height(seed.x, seed.n);

			this.quaternion.setFromAxisAngle(this.up, seed.turn);
			this.matrix.compose(this.position.set(seed.x, y - .01, -seed.n), this.quaternion, this.size.setScalar(seed.scale));

			const { matrices, tints } = placed.get(kind);

			this.matrix.toArray(matrices, matrices.length);
			this.color.set(kind.colors[Math.floor(seed.shade * kind.colors.length)]).toArray(tints, tints.length);

			if(kind === flower) {
				flowers.push({ x: seed.x, n: seed.n, y: y + MapSceneMeadow.FLOWER_HEIGHT * seed.scale });
			}

		}

		for(const [{ mesh }, { matrices, tints }] of placed) {
			mesh.count = matrices.length / 16;
			mesh.instanceMatrix.array.set(matrices);
			mesh.instanceMatrix.needsUpdate = true;
			mesh.instanceColor ??= new this.THREE.InstancedBufferAttribute(new Float32Array(mesh.instanceMatrix.count * 3), 3);
			mesh.instanceColor.array.set(tints);
			mesh.instanceColor.needsUpdate = true;
		}

		this.flowers = flowers;
		this.triangles = tuft.mesh.count * tuft.triangles + flower.mesh.count * flower.triangles;

	}

	// Une touffe : sept brins en étoile, penchés vers l'extérieur, la pointe plus claire
	static tuftGeometry(THREE) {

		const position = [];
		const color = [];
		const base = new THREE.Color('#5f8f45');
		const tip = new THREE.Color('#a9cf7a');

		for(let i = 0; i < 7; i++) {
			const a = i / 7 * Math.PI * 2 + (i % 2) * .4;
			const lean = .12 + (i % 3) * .05;
			const height = .32 + (i % 4) * .07;
			const w = .05;
			const ca = Math.cos(a);
			const sa = Math.sin(a);
			position.push(-sa * w, 0, ca * w, sa * w, 0, -ca * w, ca * lean, height, sa * lean);
			color.push(base.r, base.g, base.b, base.r, base.g, base.b, tip.r, tip.g, tip.b);
		}

		const g = new THREE.BufferGeometry();
		g.setAttribute('position', new THREE.Float32BufferAttribute(position, 3));
		g.setAttribute('color', new THREE.Float32BufferAttribute(color, 3));
		g.computeVertexNormals();

		return g;

	}

	// Une fleur : une corolle de cinq pétales en éventail, levée sur une tige d'un brin. La teinte de l'instance colore les pétales
	static flowerGeometry(THREE) {

		const position = [];
		const color = [];
		const petal = [1, 1, 1];
		const heart = [1, .85, .3];
		const stem = [.42, .62, .3];
		const y = MapSceneMeadow.FLOWER_HEIGHT;
		const r = MapSceneMeadow.FLOWER_RADIUS;

		for(let i = 0; i < 5; i++) {
			const a0 = i / 5 * Math.PI * 2;
			const a1 = (i + .8) / 5 * Math.PI * 2;
			position.push(0, y + .01, 0, Math.cos(a0) * r, y, Math.sin(a0) * r, Math.cos(a1) * r, y, Math.sin(a1) * r);
			color.push(...heart, ...petal, ...petal);
		}

		position.push(-.015, 0, 0, .015, 0, 0, 0, y, 0);
		color.push(...stem, ...stem, ...stem);

		const g = new THREE.BufferGeometry();
		g.setAttribute('position', new THREE.Float32BufferAttribute(position, 3));
		g.setAttribute('color', new THREE.Float32BufferAttribute(color, 3));
		g.computeVertexNormals();

		return g;

	}

	/**
	 * La matière des fleurs en volume, une copie de celle des touffes, dont le nuanceur de sommets ramène chaque fleur vers son pied,
	 * avant sa matrice d'instance, à mesure que sa corolle passe de FLOWER_PIXELS[1] à FLOWER_PIXELS[0] pixels dans la profondeur de
	 * l'écran. La mesure se lit de l'échelle de l'instance et des pixels CSS `pixels` d'un mètre au sol dans cette profondeur, sans un
	 * calcul par fleur côté processeur. Les touffes gardent la matière d'origine : vertes sur l'herbe, elles ne font pas de points de
	 * couleur au loin.
	 */
	static flowerMaterial(volume, pixels) {

		const material = volume.clone();

		material.onBeforeCompile = shader => {

			shader.uniforms.meadowPixels = pixels;

			shader.vertexShader = 'uniform float meadowPixels;\n' + shader.vertexShader.replace('#include <begin_vertex>', `#include <begin_vertex>
	transformed *= smoothstep(${MapSceneMeadow.FLOWER_PIXELS[0].toFixed(3)}, ${MapSceneMeadow.FLOWER_PIXELS[1].toFixed(3)}, ${(2 * MapSceneMeadow.FLOWER_RADIUS).toFixed(3)} * length(instanceMatrix[0].xyz) * meadowPixels);`);

		};

		material.customProgramCacheKey = () => 'map-scene-meadow-flower';

		return material;

	}

	/**
	 * Les fleurs du pré dans le cadre, où papillons et abeilles se posent, aucune quand `fade()` les a toutes effacées.
	 */
	flowersInView(frustum, probe) {

		if(this.faded) {
			return [];
		}

		return this.flowers.filter(f => frustum.containsPoint(probe.set(f.x, f.y, -f.n)));
	}

	/**
	 * Le dessin de la vignette d'un fond sur l'herbe `grass`, en SVG de 64 de côté : des touffes en traits, des fleurs en points, dans
	 * la proportion du fond.
	 */
	static art(meadow, grass) {

		const share = MapScene.MEADOWS[meadow];
		const random = MapSceneCrops.random(5);
		let art = '<rect x=".5" y=".5" width="63" height="63" rx="6" fill="'+ grass +'" stroke="#000" stroke-opacity=".12"/>';

		for(let i = 0; i < 18; i++) {

			const x = (6 + random() * 52).toFixed(1);
			const y = (8 + random() * 50).toFixed(1);
			const pick = random();

			if(pick < share.tufts) {
				art += '<path d="M'+ x +' '+ y +'l-2.5 -5M'+ x +' '+ y +'l0 -6M'+ x +' '+ y +'l2.5 -5" stroke="#4e7a3a" stroke-width="1.4" stroke-linecap="round"/>';
			} else if(pick < share.tufts + share.flowers) {
				art += '<circle cx="'+ x +'" cy="'+ y +'" r="2.2" fill="'+ MapSceneMeadow.FLOWERS[Math.floor(random() * MapSceneMeadow.FLOWERS.length)] +'"/>';
			}

		}

		return art;

	}

	dispose() {

		for(const kind of Object.values(this.kinds)) {
			this.parent.remove(kind.mesh);
			kind.geometry.dispose();
			kind.mesh.dispose();
			kind.material.dispose();
		}

		this.uniforms.meadowMask.value?.dispose();
		this.grassZones.grassMask.value?.dispose();

	}

}

/**
 * Le travail que le planning donne à chaque planche, semaine par semaine, pour l'équipe de la scène (`SceneCrew.assign()`).
 *
 * Une intervention compte la semaine où elle a été faite, sinon celle où elle est prévue, comme sur la fiche d'une série
 * (`SeriesSheet.timeline()`). La scène sait de quelle série elle est, pas de quelles planches : toutes celles de la série comptent. Qui
 * a fait une intervention, et en combien de temps, n'arrive pas dans la scène.
 *
 * Une culture se cueille les semaines où elle a été récoltée ; jamais récoltée, toutes ses semaines de récolte prévues. Une fois la
 * récolte commencée, celles d'avant la semaine en cours ne comptent plus, et les autres comptent tant que la série est ouverte. Des
 * cultures associées ont chacune les leurs.
 */
class MapSceneWork {

	// Le travail des actions communes à toutes les structures
	static ACTIONS = { 'recolte': 'harvest', 'plantation': 'plant', 'semis-direct': 'plant', 'fertilisation': 'fork' };

	// Celui des actions qu'une structure nomme elle-même, au début d'un mot de leur nom sans accent ni majuscule : une racine courte se
	// lirait n'importe où, et « Butternut » n'est pas un buttage. Le sol n'en est un que seul ou travaillé : « Solarisation » et
	// « Couverture du sol » n'en sont pas. Les autres (protection, taille, irrigation, arrachage…) n'ont pas de geste
	static NAMES = [
		['plant', /(^| )repiqu/],
		['fork', /(^| )(amend|fumier|compost)/],
		['hoe', /(^| )(desherb|sarcl|binag|biner|binett|butt?age|butter( |$)|buttes?( |$)|faux semi)/],
		['hoe', /^((preparation|travail|travaux|reprise) )?((de|du|des) )?sols?$/]
	];

	/**
	 * Le travail que fait une action, `harvest`, `plant`, `hoe` ou `fork` (`SceneCrew.WORKS`), null quand l'équipe n'en a pas le geste.
	 */
	static of({ fqn, name }) {

		if(fqn !== null && MapSceneWork.ACTIONS[fqn] !== undefined) {
			return MapSceneWork.ACTIONS[fqn];
		}

		const words = (name ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z]+/g, ' ').trim();

		return MapSceneWork.NAMES.find(([, pattern]) => pattern.test(words))?.[0] ?? null;

	}

	/**
	 * Par lundi, les planches qui ont un travail la semaine, `{ bed, series, work, crops }`, chacune une fois par série et par travail,
	 * `crops` les cultures de la série qu'on y cueille, null pour toutes et pour un autre travail. Personne n'entre sous un abri : ses
	 * planches n'y sont pas.
	 */
	static weeks(plan, stage, geometry) {

		const outside = new Set(geometry.beds.filter(bed => bed.greenhouse === false).map(bed => bed.id));
		const beds = new Map();

		for(const { series, bed } of plan.places) {
			if(outside.has(bed)) {
				MapScene.push(beds, series, bed);
			}
		}

		const works = new Map(plan.actions.map(action => [action.id, MapSceneWork.of(action)]));

		// Le lundi d'une date ou d'une semaine se compte une fois : une saison en porte des milliers, sur une année de jours
		const mondays = new Map();
		const mondayOf = text => {

			if(text === null) {
				return null;
			}

			if(mondays.has(text) === false) {
				const { year, week } = text.includes('W') ? { year: Number(text.slice(0, 4)), week: Number(text.slice(6)) } : stage.week(text);
				mondays.set(text, stage.monday(year, week));
			}

			return mondays.get(text);

		};

		// Par lundi, les travaux de chaque série. Une récolte qui ne nomme pas sa culture vaut pour toutes
		const weeks = new Map();
		const add = (monday, series, work, crop = null) => {

			if(monday === null || work === null || beds.has(series) === false) {
				return;
			}

			if(weeks.has(monday) === false) {
				weeks.set(monday, new Map());
			}

			const week = weeks.get(monday);
			const key = series + ' ' + work;
			const { crops } = week.get(key) ?? { crops: [] };

			week.set(key, { series, work, crops: (work !== 'harvest' || crops === null || crop === null) ? null : [...new Set([...crops, crop])] });

		};

		const task = Object.fromEntries(plan.columns.tasks.map((column, index) => [column, index]));
		const harvest = Object.fromEntries(plan.columns.harvests.map((column, index) => [column, index]));

		// Les cultures dont une récolte est faite, par série, null pour une récolte qui n'en nomme aucune : elle vaut pour toutes
		const harvested = new Map();

		for(const row of plan.tasks) {

			const work = works.get(row[task.action]) ?? null;

			add(mondayOf(row[task.done] ? (row[task.doneDate] ?? row[task.doneWeek]) : row[task.plannedWeek]), row[task.series], work, row[task.cultivation]);

			if(work === 'harvest' && row[task.done]) {
				MapScene.push(harvested, row[task.series], row[task.cultivation]);
			}

		}

		for(const row of plan.harvests) {
			add(mondayOf(row[harvest.date]), row[harvest.series], 'harvest', row[harvest.cultivation]);
			MapScene.push(harvested, row[harvest.series], row[harvest.cultivation]);
		}

		const current = mondayOf(plan.today);

		for(const { id: series, status, cultivations } of plan.series) {

			const done = harvested.get(series) ?? [];

			for(const { id, harvestWeeksExpected } of cultivations) {

				const started = done.some(cultivation => cultivation === null || cultivation === id);

				for(const monday of (harvestWeeksExpected ?? []).map(mondayOf)) {
					if(started === false || (status === 'open' && monday >= current)) {
						add(monday, series, 'harvest', id);
					}
				}

			}

		}

		return new Map([...weeks].map(([monday, week]) => [monday, [...week.values()].flatMap(({ series, work, crops }) => beds.get(series).map(bed => ({ bed, series, work, crops })))]));

	}

}

/**
 * Deux clins d'œil : la sieste sous un arbre entre midi et deux, la brouette qui déborde de ce qui se récolte ce jour-là.
 * Aucun ne change une donnée, et aucun ne touche au tirage des paysans : la journée se joue de la même façon avec ou sans eux. Ils
 * ne se jouent pas pendant la lecture.
 */
class MapSceneAntics {

	// La scène n'a pas d'heure : la sieste suit l'horloge de qui regarde
	static NAP_FROM = 12;
	static NAP_UNTIL = 14;
	static NAP_WEEKS = [18, 40];
	static NAP_TRUNK = .9;
	static NAP_ROOM = .6;
	static NAP_LENGTH = 1.7;

	static SPILL_MAX = 24;
	static SPILL_REACH = .9;
	static SPILL_GRAVITY = 9;

	constructor({ THREE, addons, socle, crops, crew, decor, geometry, parent, gradientMap }) {

		this.THREE = THREE;
		this.crew = crew;
		this.decor = decor;
		this.geometry = geometry;
		this.parent = parent;
		this.random = MapSceneCrops.random(20261010);

		this.object = new THREE.Object3D();
		this.color = new THREE.Color();

		// La sieste : une figure à part, quelqu'un de l'équipe qui ne travaille pas, sur le dos, les pieds vers le large
		this.nap = null;
		this.napping = false;
		// Les places de la sieste en cours, la première d'abord : une autre ne sert que tant que son arbre est caché
		this.spots = [];

		// Un corps de l'équipe sans outil dans son modèle, l'un des deux qui portent la caisse : couché, une houe se dresserait du sol
		if(crew.farmers.length > 0) {
			this.nap = this.crew.figure.assemble(socle.baked, 'paysan-e', crew.material).root;
			this.nap.rotation.order = 'YXZ';
			this.nap.scale.setScalar(crew.scale);
			this.nap.visible = false;
			parent.add(this.nap);
		}

		const bar = (length, x, y, turn) => new THREE.BoxGeometry(length, .07, .05).rotateZ(turn).translate(x, y, 0);
		this.letters = new THREE.InstancedMesh(addons.mergeGeometries([bar(.3, 0, .15, 0), bar(.42, 0, 0, Math.atan2(.3, .3)), bar(.3, 0, -.15, 0)]), new THREE.MeshBasicMaterial({ color: '#f6f3ea' }), 3);
		this.letters.frustumCulled = false;
		this.letters.visible = false;
		parent.add(this.letters);

		// La brouette qui déborde : à un cahot, deux ou trois légumes sautent et restent au sol, à la couleur de ce qu'elle porte de la
		// récolte, sinon d'une série que les planches montrent en récolte. Vide, ou sans récolte ce jour-là, elle tressaute sans rien perdre
		this.crops = crops;
		this.spills = [];
		this.spillDate = null;
		this.spillMesh = new THREE.InstancedMesh(new THREE.IcosahedronGeometry(.12, 0), new THREE.MeshToonMaterial({ gradientMap }), MapSceneAntics.SPILL_MAX);
		this.spillMesh.frustumCulled = false;
		this.spillMesh.count = 0;
		parent.add(this.spillMesh);

		this.jolts = new Map();

		this.last = null;

	}

	/**
	 * Les arbres du décor que l'on voit, pied par pied, et le long de chaque haie un point tous les quelques mètres.
	 */
	trees() {

		const G = ScenePlanGeometry;

		// Une bande fleurie n'a ni pied ni ombre où dormir
		return this.decor.elements.filter(e => e.def.family === 'tree' && e.kit !== 'bande-fleurie' && this.decor.laid(e)).flatMap(e => {

			if(e.kit === 'haie') {
				return e.path.map(q => ({ e, p: G.add(e.p, q), radius: e.thick / 2, hedge: true }));
			}

			return e.feet.map(foot => ({ e, p: MapSceneBoards.center(MapSceneDecor.square(e, foot)), radius: foot.half * e.size, hedge: false }));

		});

	}

	/**
	 * La place de la sieste : au pied d'un arbre, du côté de la caméra d'abord, en travers de la vue ; un arbre d'abord, le plus
	 * proche de ce qu'on regarde, et sans arbre libre le pied d'une haie. Ni sur une planche, ni sous un abri, ni dans un élément
	 * du décor autre qu'un arbre.
	 */
	napSpot(camera, controls) {

		const trees = this.trees();

		// Cherchée à chaque image tant qu'aucune place ne convient
		if(trees.length === 0) {
			return null;
		}

		const G = ScenePlanGeometry;
		const length = MapSceneAntics.NAP_LENGTH * this.crew.scale;
		const eye = { x: controls.target.x, n: -controls.target.z };
		const toCamera = camera.position.clone().sub(controls.target).setY(0).normalize();
		const front = Math.atan2(-toCamera.z, toCamera.x);

		const inside = (p, r, margin) => {
			const d = G.sub(p, r.origin);
			const along = G.dot(d, r.u);
			const across = G.dot(d, r.w);
			return along > -margin && along < r.length + margin && across > -margin && across < r.width + margin;
		};

		const blocks = [
			...this.geometry.beds,
			...[...this.geometry.plots.values()].filter(({ plot }) => plot.mode === 'greenhouse').map(({ rectangle }) => rectangle),
			// Caché, il se garde aussi : il peut revenir pendant la sieste
			...this.decor.elements.filter(e => e.def.family !== 'tree').flatMap(e => MapSceneDecor.footprint(e).pieces.map(piece => piece.rectangle))
		];

		const clear = p => blocks.some(r => inside(p, r, MapSceneAntics.NAP_ROOM)) === false;

		const nearest = list => list.sort((a, b) => G.length(G.sub(a.p, eye)) - G.length(G.sub(b.p, eye)));

		for(const tree of [...nearest(trees.filter(tree => tree.hedge === false)), ...nearest(trees.filter(tree => tree.hedge))]) {
			for(const turn of [0, .6, -.6, 1.2, -1.2, 1.8, -1.8]) {

				const out = { x: Math.cos(front + turn), n: Math.sin(front + turn) };
				const dir = { x: -out.n, n: out.x };
				const feet = G.add(G.add(tree.p, G.mul(out, Math.max(MapSceneAntics.NAP_TRUNK, tree.radius * (tree.hedge ? 1.2 : .7)) + .4)), G.mul(dir, length / 2));

				if([0, .5, 1].every(k => clear(G.sub(feet, G.mul(dir, length * k))))) {
					return { e: tree.e, feet, dir };
				}

			}
		}

		return null;

	}

	frame(time, date, week, playing, camera, controls) {

		const seconds = time / 1000;
		const dt = (this.last === null) ? 0 : Math.min(.1, seconds - this.last);
		this.last = seconds;

		this.sleep(seconds, week, playing, camera, controls);
		this.spill(seconds, dt, date, playing);

	}

	sleep(seconds, week, playing, camera, controls) {

		if(this.nap === null) {
			return;
		}

		const hour = new Date().getHours();
		const time = (hour >= MapSceneAntics.NAP_FROM && hour < MapSceneAntics.NAP_UNTIL && week >= MapSceneAntics.NAP_WEEKS[0] && week <= MapSceneAntics.NAP_WEEKS[1] && playing === false && this.crew.farmers.some(farmer => farmer.on));

		if(time === false) {
			this.spots = [];
		}

		let spot = this.spots.find(({ e }) => this.decor.laid(e)) ?? null;

		if(time && spot === null) {

			spot = this.napSpot(camera, controls);

			if(spot !== null) {
				this.spots.push(spot);
			}

		}

		this.napping = (spot !== null);
		this.nap.visible = this.napping;
		this.letters.visible = this.napping;

		if(this.napping === false) {
			return;
		}

		const G = ScenePlanGeometry;
		const scale = this.crew.scale;
		const { feet, dir } = spot;
		const head = G.sub(feet, G.mul(dir, MapSceneAntics.NAP_LENGTH * scale * .95));

		this.nap.rotation.set(-Math.PI / 2, Math.atan2(dir.x, -dir.n), 0);
		// Le ventre se soulève à peine : il respire
		this.nap.position.set(feet.x, this.geometry.height(feet.x, feet.n) + (.2 + Math.sin(seconds * 1.6) * .012) * scale, -feet.n);

		const pillow = this.geometry.height(head.x, head.n);

		for(let i = 0; i < 3; i++) {

			const k = (seconds * .3 + i / 3) % 1;

			this.object.position.set(head.x + Math.sin(k * 5 + i) * .25 + k * .5, pillow + (.7 + k * 2.2) * scale, -head.n);
			this.object.quaternion.copy(camera.quaternion);
			this.object.scale.setScalar((.6 + k * 1.2) * Math.sin(Math.PI * k) * scale);
			this.object.updateMatrix();
			this.letters.setMatrixAt(i, this.object.matrix);

		}

		this.letters.instanceMatrix.needsUpdate = true;

	}

	spill(seconds, dt, date, playing) {

		const G = ScenePlanGeometry;
		const A = MapSceneAntics;
		const scale = this.crew.scale;
		const farmers = this.crew.farmers;

		// Ce qui reste au sol part avec la journée
		if(date !== this.spillDate) {
			this.spills = [];
			this.spillDate = date;
		}

		for(const farmer of farmers) {

			// L'équipe ne repose que qui travaille et se voit : sur les autres, le tressaut s'ajouterait d'une image à l'autre
			if(farmer.barrow === null || farmer.goal === 0 || farmer.root.visible === false) {
				continue;
			}

			const jolt = this.jolts.get(farmer) ?? { at: -10, next: 4 + this.random() * 8, rest: farmer.barrow.position.y };
			this.jolts.set(farmer, jolt);

			// Le mode photo fige l'équipe, qui ne repose plus la brouette : elle revient à la dernière hauteur que l'équipe lui a
			// donnée, roue au sol et poignées en main, sans quoi le tressaut s'ajouterait d'une image à l'autre. Aucun cahot n'y commence
			if(this.crew.last !== seconds) {
				farmer.barrow.position.y = jolt.rest;
				farmer.barrow.rotation.z = 0;
				continue;
			}

			jolt.rest = farmer.barrow.position.y;

			// La brouette tressaute au cahot, par-dessus la pose que l'équipe vient de lui donner
			const since = seconds - jolt.at;
			farmer.barrow.position.y += (since < .35) ? Math.sin(since / .35 * Math.PI) * .14 : 0;
			farmer.barrow.rotation.z = (since < .6) ? Math.sin(since * 22) * .12 * (1 - since / .6) : 0;

			if(farmer.pose !== 'walk' || playing || SceneCrew.turnGap(farmer.heading, farmer.facing) > .2) {
				continue;
			}

			jolt.next -= dt;

			if(jolt.next > 0) {
				continue;
			}

			jolt.next = 9 + this.random() * 14;
			jolt.at = seconds;

			const ahead = { x: Math.sin(farmer.facing), n: -Math.cos(farmer.facing) };
			const right = { x: -ahead.n, n: ahead.x };
			const from = G.add(farmer.at, G.mul(ahead, (SceneCrew.BARROW_AHEAD + .15) * scale));

			// De ce qu'il a cueilli, sinon de ce que les planches montrent en récolte
			const harvest = (farmer.content === null) ? [...this.crops.harvest] : ((SceneCrew.level(farmer) === 0) ? [] : [farmer.content.crop]);

			for(let i = 0, count = (harvest.length > 0) ? 2 + Math.floor(this.random() * 2) : 0; i < count; i++) {

				const side = (this.random() < .5) ? -1 : 1;

				if(this.spills.length === A.SPILL_MAX) {
					this.spills.shift();
				}

				this.spills.push({
					p: from, y: .55 * scale, rise: 1.8 + this.random(),
					drift: G.add(G.mul(right, side * (.8 + this.random() * .8)), G.mul(ahead, this.random() - .5)),
					color: this.crops.colorOf(harvest[Math.floor(this.random() * harvest.length)]),
					size: (.9 + this.random() * .5) * scale, spin: this.random() * 6, bounced: false, picked: null
				});

			}

			this.crew.puff(from, seconds);

		}

		this.spills = this.spills.filter(item => item.picked === null || seconds - item.picked < .3);

		this.spills.forEach((item, i) => {

			const floor = .11 * item.size;

			if(item.y > floor || item.rise > 0) {

				item.p = G.add(item.p, G.mul(item.drift, dt));
				item.rise -= A.SPILL_GRAVITY * dt;
				item.y += item.rise * dt;
				item.spin += dt * 9;

				// Un seul rebond, puis il reste où il est tombé
				if(item.y <= floor) {
					item.y = floor;
					if(item.bounced) {
						item.rise = 0;
						item.drift = { x: 0, n: 0 };
					} else {
						item.bounced = true;
						item.rise = -item.rise * .35;
						item.drift = G.mul(item.drift, .4);
					}
				}

			} else if(item.picked === null && farmers.some(farmer => farmer.on && farmer.barrow === null && farmer.pose === 'walk' && G.length(G.sub(farmer.at, item.p)) < A.SPILL_REACH)) {
				// Le premier qui passe à pied les ramasse
				item.picked = seconds;
			}

			// Sa hauteur se compte au-dessus du sol qu'il survole
			this.object.position.set(item.p.x, this.geometry.height(item.p.x, item.p.n) + item.y, -item.p.n);
			this.object.rotation.set(item.spin, item.spin * .7, 0);
			this.object.scale.setScalar(item.size * ((item.picked === null) ? 1 : Math.max(0, 1 - (seconds - item.picked) / .3)));
			this.object.updateMatrix();

			this.spillMesh.setMatrixAt(i, this.object.matrix);
			this.spillMesh.setColorAt(i, this.color.set(item.color));

		});

		if(this.spills.length > 0 || this.spillMesh.count > 0) {

			this.spillMesh.count = this.spills.length;
			this.spillMesh.instanceMatrix.needsUpdate = true;

			if(this.spillMesh.instanceColor !== null) {
				this.spillMesh.instanceColor.needsUpdate = true;
			}

		}

	}

	dispose() {

		if(this.nap !== null) {
			this.parent.remove(this.nap);
		}

		for(const mesh of [this.letters, this.spillMesh]) {
			this.parent.remove(mesh);
			mesh.geometry.dispose();
			mesh.material.dispose();
			mesh.dispose();
		}

	}

}

/**
 * Les ruines : un appui long sur un élément du décor, un abri, une pancarte, l'enseigne ou une planche propose Feu, Bombe ou
 * Séisme (`MapSceneHold`), et l'effet choisi le réduit en ruines. Rien ne s'écrit : tout revient au rechargement, ou à l'entrée
 * dans la pose du décor.
 *
 * L'élément visé se copie une fois, triangles et couleurs compris, en morceaux de triangles voisins, et l'original se masque : ce
 * sont ses propres morceaux qui frémissent sous l'appui, puis brûlent, volent ou s'écroulent. Les morceaux tiennent dans un seul
 * maillage, qu'un nuanceur déplace morceau par morceau d'après une petite texture (une ligne par morceau) : un appel de dessin par
 * élément touché, quel que soit le nombre de morceaux. Flammes, fumée, cratère et fissures se partagent des maillages instanciés,
 * flash, onde et poussière des nuages de points (`MapSceneRuinsMotes`) : un effet de plus n'ajoute aucun appel de dessin, et aucune
 * lumière, qui recompilerait les matériaux toon.
 *
 * Une cible se décrit sans que le moteur connaisse la scène : `MapScene.aimRuin()` la monte, `measure()` lui donne son emprise
 * { x, z, width, depth, height } dans son repère tourné de `angle`. Elle donne ses maillages par `parts()` (la terre d'une planche
 * marquée `ground`), se masque par `hide()`, revient par `show()`, et `shown()` dit si son calque se montre. `look` porte le
 * nuanceur de l'original quand la copie doit le reprendre, `pieces` impose un nombre de morceaux, `opacity` garde une bâche
 * translucide. `base` est la hauteur où se pose l'original, `floor(x, z)` celle du sol sous un point du monde, où se posent ses
 * débris, son cratère, ses fissures et sa lueur.
 */
class MapSceneRuins {

	// Les phases de chaque effet, en secondes depuis le déclenchement
	static BURN = { GROW: .8, BLAZE: 2.4, OUT: 3.6, CHAR: [.3, 2.2], SLUMP: [1.2, 2.8], ASH: [2.6, 3.6], END: 6 };
	static BOMB = { FALL: .7, END: 5 };
	static QUAKE = { SHAKE: 1.8, CRACK: [.1, 1.2], SPLIT: [.4, 1.7], TILT: [.9, 1.9], COLLAPSE: [1.9, 2.8], END: 5 };

	// Le nombre de morceaux suit la taille de l'élément : une brouette en fait 20, un hangar 60
	static CHUNKS = [20, 60];
	static GRAVITY = 22;

	// Les plafonds bornent ce que les effets ajoutent à la scène, tous effets confondus
	static FLAMES = 240;
	static PUFFS = 160;
	static EMBERS = 120;
	static MOUNDS = 256;
	static CRACKS = 512;
	static BOMBS = 8;
	static SPARKS = 900;
	static GLINTS = 512;
	static DUST = 640;

	// Les flammes d'un feu, selon l'emprise de ce qui brûle
	static TONGUES = [6, 30];
	static TONGUE_HEIGHT = [.8, 8];
	static TONGUE_WIDTH = [.3, 2.4];

	// Les étincelles du feu, par seconde et par feu
	static SPARK_RATE = 30;
	static SPARK_PIXELS = 48;

	static PUFF_LIFE = 2.2;
	static PUFF_RISE = 3;
	static WIND = { x: .6, z: -.25 };

	// Le frémissement sous l'appui, en mètres au plus fort : une part de l'emprise, bornée pour qu'une planche de trente mètres ne
	// saute pas d'un mètre
	static TREMBLE = [.03, .25];

	// La lueur d'une ruine flotte de quelques centimètres au-dessus du sol (spread()), pour ne pas s'y mêler
	static SPREAD_LIFT = .03;

	static FLAME_COLORS = ['#e2461f', '#ff7a1a', '#ffc93c'];
	static CHARRED = '#2b2420';
	static GLOWING = '#ff9a55';
	static ASH = '#77716b';
	static DUSTY = '#d8cfc2';
	static SMOKE_DARK = '#4a4542';
	static SMOKE_LIGHT = '#b9b4ae';
	static RIM = '#6b5a48';
	static CRACK = '#2a2622';
	static BOMB_COLOR = '#3a3d42';
	static MARK = '#fff1cc';

	constructor({ THREE, parent, gradientMap, shadow, still }) {

		this.THREE = THREE;
		this.parent = parent;
		this.gradientMap = gradientMap;
		this.shadow = shadow;
		// Sous prefers-reduced-motion : ni secousse de la caméra ni frémissement de l'élément ; l'effet a lieu quand même
		this.still = still;
		this.random = MapSceneRuins.seeded(4517);

		this.marks = new Map();
		this.prepared = new Map();
		this.records = new Map();
		this.ruined = new Map();
		this.shake = new THREE.Vector3();

		const instanced = (geometry, material, count) => {
			const mesh = new THREE.InstancedMesh(geometry, material, count);
			mesh.instanceMatrix.setUsage(THREE.DynamicDrawUsage);
			// La couleur d'instance existe dès le départ : le premier effet ne recompile pas son programme
			mesh.setColorAt(0, new THREE.Color('#ffffff'));
			mesh.count = 0;
			mesh.frustumCulled = false;
			parent.add(mesh);
			return mesh;
		};

		// Une langue de flamme : un fuseau à cinq pans, renflé au tiers, dont la pointe part de côté pour lécher
		const tongue = new THREE.LatheGeometry([new THREE.Vector2(.32, 0), new THREE.Vector2(.5, .28), new THREE.Vector2(.3, .62), new THREE.Vector2(0, 1)], 5);
		const outline = tongue.attributes.position;
		for(let i = 0; i < outline.count; i++) {
			outline.setX(i, outline.getX(i) + .16 * outline.getY(i) ** 2);
		}

		// La lueur au pied d'un effet : pleine au centre, nulle au bord, en mélange additif
		const halo = new THREE.CircleGeometry(1, 12).rotateX(-Math.PI / 2);
		halo.setAttribute('color', new THREE.BufferAttribute(Float32Array.from({ length: halo.attributes.position.count * 3 }, (_, i) => (i < 3) ? 1 : 0), 3));

		// La bombe : un corps rond qui se termine en ailettes, la pointe en bas
		const bomb = new THREE.LatheGeometry([[0, 0], [.3, .08], [.42, .3], [.42, .55], [.3, .8], [.12, .95], [.12, 1.1], [.3, 1.25], [.3, 1.4], [0, 1.4]].map(([x, y]) => new THREE.Vector2(x, y)), 8);

		this.flames = instanced(tongue, new THREE.MeshBasicMaterial({ color: '#ffffff' }), MapSceneRuins.FLAMES);
		this.glows = instanced(halo, new THREE.MeshBasicMaterial({ color: '#ffffff', vertexColors: true, transparent: true, blending: THREE.AdditiveBlending, depthWrite: false }), MapSceneRuins.FLAMES / 6);
		// La fumée du feu est translucide, sans quoi ses bouffées se lisent comme des pierres
		this.puffs = instanced(new THREE.IcosahedronGeometry(1, 0), new THREE.MeshToonMaterial({ color: '#ffffff', gradientMap, transparent: true, opacity: .72, depthWrite: false }), MapSceneRuins.PUFFS);
		this.embers = instanced(new THREE.TetrahedronGeometry(.08, 0), new THREE.MeshBasicMaterial({ color: '#ffffff' }), MapSceneRuins.EMBERS);
		this.mounds = instanced(new THREE.SphereGeometry(1, 7, 2, 0, Math.PI * 2, 0, Math.PI / 2), new THREE.MeshToonMaterial({ color: '#ffffff', gradientMap }), MapSceneRuins.MOUNDS);
		this.cracks = instanced(new THREE.PlaneGeometry(1, 1).rotateX(-Math.PI / 2), new THREE.MeshBasicMaterial({ color: MapSceneRuins.CRACK, transparent: true, opacity: .9, depthWrite: false, polygonOffset: true, polygonOffsetFactor: -2 }), MapSceneRuins.CRACKS);
		this.bombs = instanced(bomb, new THREE.MeshToonMaterial({ color: MapSceneRuins.BOMB_COLOR, gradientMap }), MapSceneRuins.BOMBS);

		this.mounds.receiveShadow = true;
		this.cracks.renderOrder = 5;

		// Les étincelles du feu, sur le modèle de MapSceneSparks : tout leur mouvement se calcule dans le nuanceur
		this.sparkGeometry = new THREE.BufferGeometry();
		this.sparkGeometry.setAttribute('position', new THREE.BufferAttribute(new Float32Array(MapSceneRuins.SPARKS * 3), 3));
		this.sparkList = new Float32Array(MapSceneRuins.SPARKS * 4).fill(-10);
		this.sparkGeometry.setAttribute('spark', new THREE.BufferAttribute(this.sparkList, 4));
		this.sparkGeometry.setAttribute('hue', new THREE.BufferAttribute(new Float32Array(MapSceneRuins.SPARKS), 1));
		this.sparkNext = 0;
		this.sparkMaterial = new THREE.ShaderMaterial({
			transparent: true,
			depthWrite: false,
			blending: THREE.AdditiveBlending,
			uniforms: { uTime: { value: 0 }, uPixels: { value: 1 }, uMax: { value: MapSceneRuins.SPARK_PIXELS } },
			vertexShader: `
				attribute vec4 spark;
				attribute float hue;
				uniform float uTime, uPixels, uMax;
				varying float vFade;
				varying float vHue;
				void main() {
					float life = .55 + hue * .5;
					float t = (uTime - spark.x) / life, alive = step(0., t) * step(t, 1.);
					vec3 p = position + vec3(sin(spark.w * 40. + t * 6.) * .15 + t * .5, spark.y * t, cos(spark.w * 31. + t * 5.) * .15);
					vFade = alive * (1. - t);
					vHue = hue;
					gl_Position = projectionMatrix * modelViewMatrix * vec4(p, 1.);
					gl_PointSize = min(uMax, alive * spark.z * uPixels * (1. - .6 * t));
				}`,
			fragmentShader: `
				varying float vFade;
				varying float vHue;
				void main() {
					float d = length(gl_PointCoord - .5);
					vec3 hot = mix(vec3(1., .86, .35), vec3(1., .35, .1), vHue);
					gl_FragColor = vec4(hot, vFade * smoothstep(.5, .1, d));
				}`
		});
		this.sparkPoints = new THREE.Points(this.sparkGeometry, this.sparkMaterial);
		this.sparkPoints.frustumCulled = false;
		this.sparkPoints.renderOrder = 31;
		this.sparkPoints.onBeforeRender = (renderer, scene, camera) => {
			this.sparkMaterial.uniforms.uPixels.value = MapSceneRuins.pixels(renderer, camera);
		};
		parent.add(this.sparkPoints);

		// Flash, boule de feu et onde de la bombe en lumière additive ; poussière et fumée en mélange normal
		this.glints = new MapSceneRuinsMotes({ THREE, parent, count: MapSceneRuins.GLINTS, additive: true, max: 160 });
		this.dust = new MapSceneRuinsMotes({ THREE, parent, count: MapSceneRuins.DUST, additive: false, max: 90 });

		// Les marques au sol restent jusqu'au rechargement : elles s'écrivent une fois, à leur place
		this.moundCount = 0;
		this.crackCount = 0;
		this.puffNext = 0;
		this.puffList = Array.from({ length: MapSceneRuins.PUFFS }, () => ({ born: -1e9, x: 0, y: 0, z: 0, size: 0, rise: 0, dark: 0, seed: 0 }));

		this.matrix = new THREE.Matrix4();
		this.color = new THREE.Color();
		this.quaternion = new THREE.Quaternion();
		this.tilt = new THREE.Quaternion();
		this.up = new THREE.Vector3(0, 1, 0);
		this.across = new THREE.Vector3(0, 0, 1);
		this.identity = new THREE.Quaternion();
		this.white = new THREE.Color('#ffffff');

	}

	static seeded(seed) {
		let s = seed >>> 0;
		return () => {
			s = (s * 1664525 + 1013904223) >>> 0;
			return s / 4294967296;
		};
	}

	static clamp(value, [min, max]) {
		return Math.min(max, Math.max(min, value));
	}

	// La part écoulée de l'intervalle [from, to], adoucie aux deux bouts
	static ease(t, [from, to]) {
		const k = Math.min(1, Math.max(0, (t - from) / (to - from)));
		return k * k * (3 - 2 * k);
	}

	/**
	 * La découpe : une grille posée sur l'élément, dont chaque case occupée fait un morceau. Le pas se cherche par dichotomie pour
	 * que le nombre de cases occupées approche `wanted`, creux compris : un hangar n'occupe que les cases de ses murs et de son toit.
	 */
	static grid(points, wanted) {

		const min = [Infinity, Infinity, Infinity], max = [-Infinity, -Infinity, -Infinity];
		for(const p of points) {
			for(let axis = 0; axis < 3; axis++) {
				min[axis] = Math.min(min[axis], p[axis]);
				max[axis] = Math.max(max[axis], p[axis]);
			}
		}

		// Une case se numérote sur trois axes de 1024 cases au plus : un nombre se range plus vite qu'une chaine
		const cut = step => points.map(p => Math.floor((p[0] - min[0]) / step) * 1048576 + Math.floor((p[1] - min[1]) / step) * 1024 + Math.floor((p[2] - min[2]) / step));
		const count = step => new Set(cut(step)).size;

		let low = Math.max(max[0] - min[0], max[1] - min[1], max[2] - min[2], 1e-3) / 1000, high = low * 2000;

		for(let i = 0; i < 14; i++) {
			const step = Math.sqrt(low * high);
			if(count(step) > wanted) {
				low = step;
			} else {
				high = step;
			}
		}

		return cut(high);

	}

	/**
	 * L'emprise d'une cible d'après ses maillages, dans son repère tourné de `angle` : son centre au sol, sa largeur le long de
	 * l'angle, sa profondeur en travers et sa hauteur au-dessus de `base`. La cible la reçoit et se rend.
	 */
	static measure(THREE, target) {

		const cos = Math.cos(target.angle), sin = Math.sin(target.angle);
		const box = new THREE.Box3();
		const corner = new THREE.Vector3();
		const low = [Infinity, Infinity], high = [-Infinity, -Infinity];
		let top = -Infinity;

		for(const part of target.parts()) {

			if(part.geometry.boundingBox === null) {
				part.geometry.computeBoundingBox();
			}

			box.copy(part.geometry.boundingBox);

			for(let i = 0; i < 8; i++) {
				corner.set((i & 1) ? box.max.x : box.min.x, (i & 2) ? box.max.y : box.min.y, (i & 4) ? box.max.z : box.min.z).applyMatrix4(part.matrix);
				const a = corner.x * cos - corner.z * sin, b = corner.x * sin + corner.z * cos;
				low[0] = Math.min(low[0], a);
				low[1] = Math.min(low[1], b);
				high[0] = Math.max(high[0], a);
				high[1] = Math.max(high[1], b);
				top = Math.max(top, corner.y);
			}

		}

		const a = (low[0] + high[0]) / 2, b = (low[1] + high[1]) / 2;

		return Object.assign(target, {
			x: a * cos + b * sin,
			z: -a * sin + b * cos,
			width: Math.max(high[0] - low[0], .2),
			depth: Math.max(high[1] - low[1], .2),
			height: Math.max(top - target.base, target.least ?? .3)
		});

	}

	/**
	 * Un maillage de la scène en morceau de copie, dans le repère du monde. Un maillage sans couleurs de sommets prend la teinte unie
	 * de son matériau ; un maillage à plusieurs matériaux, une teinte par groupe.
	 */
	static part(mesh) {

		mesh.updateMatrixWorld(true);

		return { geometry: mesh.geometry, matrix: mesh.matrixWorld.clone(), color: Array.isArray(mesh.material) ? mesh.material.map(material => material.color.clone()) : mesh.material.color.clone() };

	}

	// Combien de pixels fait un mètre à l'écran, pour que la taille d'un point se donne en mètres
	static pixels(renderer, camera) {
		const height = renderer.getRenderTarget()?.height ?? renderer.domElement.height;
		return camera.isOrthographicCamera ? height * camera.zoom / (camera.top - camera.bottom) : height / 40;
	}

	/**
	 * Le nuanceur des morceaux : chaque sommet lit dans la texture la matrice de son morceau, et le fragment sa teinte. La teinte
	 * s'applique après tout ce que le nuanceur de l'original fait de la couleur : un arbre d'automne brûlé noircit. Le même texte
	 * sert au matériau de l'ombre, qui n'a ni normale ni couleur.
	 */
	static chunkShader(shader, depth) {

		const read = `
			int chunkRow = int(chunk);
			mat4 chunkMatrix = mat4(texelFetch(uChunks, ivec2(0, chunkRow), 0), texelFetch(uChunks, ivec2(1, chunkRow), 0), texelFetch(uChunks, ivec2(2, chunkRow), 0), texelFetch(uChunks, ivec2(3, chunkRow), 0));`;

		shader.vertexShader = shader.vertexShader.replace('#include <common>', '#include <common>\nattribute float chunk;\nuniform highp sampler2D uChunks;'+ (depth ? '' : '\nvarying vec3 vChunkTint;'));

		if(depth) {
			shader.vertexShader = shader.vertexShader.replace('#include <begin_vertex>', '#include <begin_vertex>'+ read +'\ntransformed = (chunkMatrix * vec4(transformed, 1.)).xyz;');
			return;
		}

		// La normale se calcule avant la position dans le nuanceur toon : la matrice se lit avant elle, une fois pour les deux
		shader.vertexShader = shader.vertexShader
			.replace('#include <beginnormal_vertex>', '#include <beginnormal_vertex>'+ read +'\nvChunkTint = texelFetch(uChunks, ivec2(4, chunkRow), 0).rgb;\nobjectNormal = normalize(mat3(chunkMatrix) * objectNormal);')
			.replace('#include <begin_vertex>', '#include <begin_vertex>\ntransformed = (chunkMatrix * vec4(transformed, 1.)).xyz;');

		shader.fragmentShader = shader.fragmentShader
			.replace('#include <common>', '#include <common>\nvarying vec3 vChunkTint;')
			.replace('#include <color_fragment>', '#include <color_fragment>\ndiffuseColor.rgb *= vChunkTint;');

	}

	busy(key) {
		return this.records.has(key) || this.ruined.has(key);
	}

	/**
	 * Le retour pendant l'appui : une lueur grandit sous la cible (`glow`, de 0 à 1), et sa copie frémit de plus en plus fort
	 * (`tremble`). Une marque à 0 rend la cible immobile.
	 */
	mark(target, glow, tremble) {

		if(this.busy(target.key)) {
			return;
		}

		if(glow <= 0 && tremble <= 0) {
			this.marks.delete(target.key);
			const shatter = this.prepared.get(target.key);
			shatter?.mesh.position.set(0, 0, 0);
			return;
		}

		this.marks.set(target.key, { target, glow, tremble });

	}

	/**
	 * La copie se fait dès que la cible frémit, et prend sa place : la découpe d'un hangar coûte plusieurs dizaines de millisecondes,
	 * payées pendant l'appui et non au choix, et une planche, dont les plants sont des instances, ne frémit que par sa copie. Un
	 * appui lâché ou un choix abandonné rend l'original par forget().
	 */
	prepare(target) {

		if(this.busy(target.key) || this.prepared.has(target.key)) {
			return;
		}

		const shatter = this.shatter(target);
		this.prepared.set(target.key, shatter);
		target.hide();
		this.shadow();

	}

	forget(key) {

		const shatter = this.prepared.get(key);

		if(shatter === undefined) {
			return;
		}

		this.marks.delete(key);
		this.prepared.delete(key);
		this.dispose3d(shatter);
		shatter.target.show();
		this.shadow();

	}

	begin(kind, target, now) {

		if(this.busy(target.key)) {
			return false;
		}

		this.marks.delete(target.key);
		this.prepare(target);

		const record = { kind, target, started: now, step: -1, done: {} };
		record.shatter = this.prepared.get(target.key);
		record.shatter.mesh.position.set(0, 0, 0);
		this.prepared.delete(target.key);
		record.chunks = record.shatter.chunks;
		record.span = Math.max(target.width, target.depth);

		({ burn: () => this.prepareBurn(record), bomb: () => this.prepareBomb(record), quake: () => this.prepareQuake(record) })[kind]();

		this.records.set(target.key, record);
		this.shadow();

		return true;

	}

	/**
	 * La copie de l'élément en morceaux. Ses triangles, pris dans le repère du monde avec leurs normales, leurs couleurs et les
	 * attributs que lit le nuanceur de l'original (`look.attributes`), se rangent dans les cases d'une grille d'après leur centre :
	 * chaque morceau est un amas de triangles voisins. La terre d'une planche se découpe à part, pour rester au sol. Un plant garde
	 * la teinte de son instance et la taille de son feuillage, cuites dans la copie.
	 */
	shatter(target) {

		const THREE = this.THREE;
		const R = MapSceneRuins;

		const look = target.look ?? null;
		const sizes = { position: 3, normal: 3, color: 3, ...(look?.attributes ?? {}) };
		const extras = Object.keys(sizes).slice(3);
		const points = ['position', ...(look?.points ?? [])];
		const triangles = { channels: Object.fromEntries(Object.keys(sizes).map(name => [name, []])), sizes, ground: [] };
		const { channels } = triangles;

		const vertex = new THREE.Vector3();
		const anchor = new THREE.Vector3();
		const normal = new THREE.Vector3();
		const color = new THREE.Color();
		const normalMatrix = new THREE.Matrix3();

		for(const part of target.parts()) {

			const geometry = part.geometry;
			const { position, color: colors, anchor: anchors } = geometry.attributes;
			const normals = geometry.attributes.normal ?? null;
			const index = geometry.index;
			const count = index ? index.count : position.count;
			const leaf = part.leaf ?? 1;
			const shrinks = (leaf !== 1 && anchors !== undefined);
			const groups = Array.isArray(part.color) ? geometry.groups : [];

			normalMatrix.getNormalMatrix(part.matrix);

			for(let i = 0; i < count; i++) {

				const v = index ? index.getX(i) : i;

				vertex.fromBufferAttribute(position, v);

				// Un feuillage naissant ou tombant se rétrécit vers son point d'attache, comme le fait le nuanceur des cultures
				if(shrinks) {
					anchor.fromBufferAttribute(anchors, v);
					vertex.sub(anchor).multiplyScalar(leaf).add(anchor);
				}

				vertex.applyMatrix4(part.matrix);
				channels.position.push(vertex.x, vertex.y, vertex.z);

				if(normals === null) {
					channels.normal.push(0, 1, 0);
				} else {
					normal.fromBufferAttribute(normals, v).applyMatrix3(normalMatrix).normalize();
					channels.normal.push(normal.x, normal.y, normal.z);
				}

				const solid = (groups.length > 0) ? part.color[groups.find(group => i >= group.start && i < group.start + group.count)?.materialIndex ?? 0] : part.color;
				color.copy(solid);

				if(colors !== undefined) {
					color.multiply(this.color.setRGB(colors.getX(v), colors.getY(v), colors.getZ(v)));
				}

				if(part.tint) {
					color.lerp(this.color.setRGB(part.tint.x, part.tint.y, part.tint.z), part.tint.w);
				}

				channels.color.push(color.r, color.g, color.b);

				// Un morceau sans l'attribut le reçoit nul : les plants d'une planche n'ont pas le repère de sa terre
				for(const name of extras) {
					const attribute = geometry.attributes[name];
					if(attribute === undefined) {
						channels[name].push(...new Array(sizes[name]).fill(0));
					} else if(points.includes(name) && look.placed(geometry.attributes.season.getX(v))) {
						vertex.fromBufferAttribute(attribute, v).applyMatrix4(part.matrix);
						channels[name].push(vertex.x, vertex.y, vertex.z);
					} else if(name === 'season' && look.still(geometry.attributes, v)) {
						vertex.set(attribute.getY(v), 0, attribute.getZ(v)).applyMatrix4(part.matrix);
						channels[name].push(attribute.getX(v), vertex.x, vertex.z);
					} else {
						for(let k = 0; k < sizes[name]; k++) {
							channels[name].push(attribute.getComponent(v, k));
						}
					}
				}

				if(i % 3 === 0) {
					triangles.ground.push(part.ground === true);
				}

			}

		}

		const size = Math.sqrt(target.width * target.depth + target.height * Math.max(target.width, target.depth));
		this.subdivide(triangles, R.clamp(size / 5, [.4, 3]));

		const total = triangles.ground.length;
		const wanted = Math.min(total, target.pieces ?? R.clamp(Math.round(size * 4), R.CHUNKS));
		const groundShare = triangles.ground.some(Boolean) ? R.clamp(Math.round(wanted * .25), [4, 16]) : 0;

		const positions = triangles.channels.position;
		const centroid = i => [0, 1, 2].map(axis => (positions[i * 9 + axis] + positions[i * 9 + 3 + axis] + positions[i * 9 + 6 + axis]) / 3);
		const owner = new Int32Array(total).fill(-1);
		let chunkCount = 0;

		for(const ground of [true, false]) {

			const members = [];
			for(let i = 0; i < total; i++) {
				if(triangles.ground[i] === ground) {
					members.push(i);
				}
			}

			if(members.length === 0) {
				continue;
			}

			const n = Math.max(1, Math.min(members.length, ground ? groundShare : wanted - groundShare));
			const cells = MapSceneRuins.grid(members.map(centroid), n);

			// Une case sans triangle ne fait pas de morceau
			const renumber = new Map();
			cells.forEach((cell, j) => {
				if(renumber.has(cell) === false) {
					renumber.set(cell, chunkCount++);
				}
				owner[members[j]] = renumber.get(cell);
			});

		}

		// Chaque morceau, sa boite et son centre ; ses sommets et ses points d'attache se rangent autour de son centre
		const boxes = Array.from({ length: chunkCount }, () => new THREE.Box3());
		const grounds = new Array(chunkCount).fill(false);

		for(let i = 0; i < total; i++) {
			for(let v = 0; v < 3; v++) {
				boxes[owner[i]].expandByPoint(vertex.fromArray(positions, i * 9 + v * 3));
			}
			grounds[owner[i]] = triangles.ground[i];
		}

		const centers = boxes.map(box => box.getCenter(new THREE.Vector3()));
		const chunk = new Float32Array(total * 3);

		for(const name of points) {
			const list = triangles.channels[name];
			for(let i = 0; i < total; i++) {
				if(name !== 'position' && look.placed(triangles.channels.season[i * 9]) === false) {
					continue;
				}
				const c = centers[owner[i]];
				for(let v = 0; v < 3; v++) {
					list[i * 9 + v * 3] -= c.x;
					list[i * 9 + v * 3 + 1] -= c.y;
					list[i * 9 + v * 3 + 2] -= c.z;
				}
			}
		}

		for(let i = 0; i < total; i++) {
			chunk.fill(owner[i], i * 3, i * 3 + 3);
		}

		const geometry = new THREE.BufferGeometry();
		for(const [name, list] of Object.entries(triangles.channels)) {
			geometry.setAttribute(name, new THREE.BufferAttribute(new Float32Array(list), sizes[name]));
		}
		geometry.setAttribute('chunk', new THREE.BufferAttribute(chunk, 1));

		// Cinq texels par morceau : les quatre colonnes de sa matrice, puis sa teinte
		const data = new Float32Array(5 * chunkCount * 4);
		const texture = new THREE.DataTexture(data, 5, chunkCount, THREE.RGBAFormat, THREE.FloatType);
		texture.needsUpdate = true;

		// Un matériau par élément touché, mais un seul programme par sorte d'original : même clé, même texte
		const opacity = target.opacity ?? 1;
		const material = new THREE.MeshToonMaterial({ vertexColors: true, gradientMap: this.gradientMap, transparent: opacity < 1, opacity, depthWrite: opacity === 1, side: (opacity < 1) ? THREE.DoubleSide : THREE.FrontSide });
		material.onBeforeCompile = shader => {
			shader.uniforms.uChunks = { value: texture };
			MapSceneRuins.chunkShader(shader, false);
			look?.material.onBeforeCompile(shader);
		};
		material.customProgramCacheKey = () => 'map-scene-ruins-chunks-'+ (look?.name ?? 'plain');
		// Les morceaux ne portent pas le penchant du vent, que le nuanceur de l'original lit
		material.defaultAttributeValues = look?.material.defaultAttributeValues;

		const depth = new THREE.MeshDepthMaterial({ depthPacking: THREE.RGBADepthPacking });
		depth.onBeforeCompile = shader => {
			shader.uniforms.uChunks = { value: texture };
			MapSceneRuins.chunkShader(shader, true);
			look?.depth?.onBeforeCompile(shader);
		};
		depth.customProgramCacheKey = () => 'map-scene-ruins-depth-'+ (look?.name ?? 'plain');

		const mesh = new THREE.Mesh(geometry, material);
		mesh.customDepthMaterial = depth;
		mesh.castShadow = (opacity === 1);
		mesh.receiveShadow = true;
		mesh.frustumCulled = false;
		// Une bâche se dessine après les ombres qu'elle couvre, comme l'original
		mesh.renderOrder = (opacity < 1) ? 10 : 0;
		this.parent.add(mesh);

		const base = target.base;

		const chunks = centers.map((center, i) => ({
			center,
			half: boxes[i].getSize(new THREE.Vector3()).multiplyScalar(.5),
			bottom: boxes[i].min.y,
			ground: grounds[i],
			rise: R.clamp((center.y - base) / Math.max(target.height, .1), [0, 1]),
			seed: this.random(),
			position: center.clone(),
			quaternion: new THREE.Quaternion(),
			scale: new THREE.Vector3(1, 1, 1),
			tint: new THREE.Color('#ffffff')
		}));

		const shatter = { target, mesh, texture, data, chunks, triangles: total };
		this.write(shatter);

		return shatter;

	}

	/**
	 * Un mur de hangar tient en deux triangles de vingt mètres : rangés tels quels dans la grille, ils feraient des éclats aussi
	 * longs que lui. Tout triangle dont un côté dépasse `edge` se coupe au milieu de ce côté, jusqu'à ce qu'aucun ne dépasse. Chaque
	 * attribut du triangle se coupe avec lui.
	 */
	subdivide(triangles, edge) {

		// La position vient en premier : c'est elle qui mesure les côtés
		const names = Object.keys(triangles.channels);
		const sizes = names.map(name => triangles.sizes[name]);
		const limit = edge * edge;
		const out = Object.fromEntries(names.map(name => [name, []]));
		const ground = [];
		const stack = [];

		for(let i = 0; i < triangles.ground.length; i++) {
			stack.push([names.map((name, k) => triangles.channels[name].slice(i * 3 * sizes[k], (i + 1) * 3 * sizes[k])), triangles.ground[i]]);
		}

		while(stack.length > 0) {

			const [lists, g] = stack.pop();
			const p = lists[0];
			let longest = -1, length = limit;

			for(let e = 0; e < 3; e++) {
				const a = e * 3, b = ((e + 1) % 3) * 3;
				const d = (p[a] - p[b]) ** 2 + (p[a + 1] - p[b + 1]) ** 2 + (p[a + 2] - p[b + 2]) ** 2;
				if(d > length) {
					length = d;
					longest = e;
				}
			}

			if(longest === -1) {
				names.forEach((name, k) => out[name].push(...lists[k]));
				ground.push(g);
				continue;
			}

			// Le côté AB se coupe en M : ABC devient AMC et MBC, dans le même sens de rotation
			const a = longest, b = (longest + 1) % 3, o = (longest + 2) % 3;
			const pick = (k, at) => lists[k].slice(at * sizes[k], (at + 1) * sizes[k]);
			const middle = k => pick(k, a).map((value, j) => (value + lists[k][b * sizes[k] + j]) / 2);

			stack.push([lists.map((list, k) => [...pick(k, a), ...middle(k), ...pick(k, o)]), g]);
			stack.push([lists.map((list, k) => [...middle(k), ...pick(k, b), ...pick(k, o)]), g]);

		}

		triangles.channels = out;
		triangles.ground = ground;

	}

	write(shatter) {

		const { data, chunks } = shatter;

		chunks.forEach((chunk, i) => {
			this.matrix.compose(chunk.position, chunk.quaternion, chunk.scale);
			data.set(this.matrix.elements, i * 20);
			data[i * 20 + 16] = chunk.tint.r;
			data[i * 20 + 17] = chunk.tint.g;
			data[i * 20 + 18] = chunk.tint.b;
			data[i * 20 + 19] = 1;
		});

		shatter.texture.needsUpdate = true;

	}

	// Un point de l'emprise de la cible, donné dans son repère (a le long de la largeur, b de la profondeur)
	at(target, a, b) {
		const cos = Math.cos(target.angle), sin = Math.sin(target.angle);
		return { x: target.x + a * cos + b * sin, z: target.z - a * sin + b * cos };
	}

	/**
	 * Le feu : les flammes montent, les morceaux rougissent puis noircissent, s'affaissent l'un après l'autre en commençant par le
	 * haut, et se tassent en cendres là où ils sont tombés. La terre d'une planche noircit sans bouger.
	 */
	prepareBurn(record) {

		const R = MapSceneRuins;
		const { target } = record;
		const bed = (target.bed === true);
		const area = target.width * target.depth;
		const count = Math.round(R.clamp(area * (bed ? 1.2 : .35), R.TONGUES));
		// Sur une planche, les flammes dépassent les plants d'une moitié, pour se voir au-dessus des planches voisines
		const tall = R.clamp(target.height * (bed ? 1.5 : .75), R.TONGUE_HEIGHT);
		const wide = R.clamp(Math.min(target.width, target.depth) * (bed ? .7 : .3), R.TONGUE_WIDTH);

		record.tongues = Array.from({ length: count }, () => ({
			a: (this.random() - .5) * target.width * (bed ? 1 : .8),
			b: (this.random() - .5) * target.depth * (bed ? .9 : .8),
			// Sur un objet, la flamme part de son volume pour sortir de son toit ; sur une planche, du sol sous elle (`floor()`)
			lift: bed ? null : target.base + target.height * (.15 + this.random() * .55),
			height: tall * (.55 + this.random() * .45),
			width: wide * (.7 + this.random() * .5),
			seed: this.random() * 100,
			color: Math.floor(this.random() * 2)
		}));

		record.smoked = record.started;
		record.sparked = record.started;
		this.rest(record, bed ? 1 : .75, .12, Math.min(target.height * .12, .6));
		record.embers = record.chunks.filter(chunk => chunk.ground === false).slice(0, 24).map(chunk => ({ chunk, seed: this.random() * 10 }));

	}

	/**
	 * Où chaque morceau finit : ramené vers le centre de `pull`, posé au sol, écrasé à `flatten` de sa hauteur, sur un tas qui
	 * monte au plus de `heap` au centre. Les morceaux du haut tombent les premiers. Un morceau `lying` se couche sur sa face la plus
	 * large au lieu de s'écraser : un pan de mur tombé se lit à plat, pas debout.
	 */
	rest(record, pull, flatten, heap, lying = false) {

		const THREE = this.THREE;
		const { target } = record;
		const reach = Math.max(target.width, target.depth) * .6;

		for(const chunk of record.chunks) {
			const x = target.x + (chunk.center.x - target.x) * pull + (this.random() - .5) * chunk.half.x;
			const z = target.z + (chunk.center.z - target.z) * pull + (this.random() - .5) * chunk.half.z;
			const r = Math.hypot(x - target.x, z - target.z) / Math.max(reach, .1);
			const heaped = heap * Math.max(0, 1 - r * r) * (.3 + .7 * chunk.rise);
			if(lying) {
				const lie = this.lie(chunk);
				chunk.rest = new THREE.Vector3(x, target.floor(x, z) + lie.low + heaped, z);
				chunk.fall = lie.quaternion;
			} else {
				chunk.rest = new THREE.Vector3(x, target.floor(x, z) + chunk.half.y * flatten + heaped, z);
				chunk.fall = new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(this.random() - .5, 0, this.random() - .5).normalize(), (this.random() - .5) * 1.2);
			}
			chunk.delay = (1 - chunk.rise) * .6 + this.random() * .25;
		}

	}

	// Un morceau couché sur sa face la plus large, tourné au hasard : son axe le plus mince passe à la verticale
	lie(chunk) {

		const THREE = this.THREE;
		const { x, y, z } = chunk.half;
		const quaternion = new THREE.Quaternion();
		let low = y;

		if(x < y && x < z) {
			quaternion.setFromAxisAngle(new THREE.Vector3(0, 0, 1), Math.PI / 2);
			low = x;
		} else if(z < y) {
			quaternion.setFromAxisAngle(new THREE.Vector3(1, 0, 0), Math.PI / 2);
			low = z;
		}

		const yaw = new THREE.Quaternion().setFromAxisAngle(this.up, this.random() * Math.PI * 2);
		return { quaternion: yaw.multiply(quaternion), low };

	}

	stepBurn(record, t, now, count) {

		const R = MapSceneRuins;
		const B = R.BURN;
		const { target } = record;
		const slump = R.ease(t, B.SLUMP);
		const size = R.ease(t, [0, B.GROW]) * (1 - R.ease(t, [B.BLAZE, B.OUT]));

		if(size > 0) {

			this.spark(record, now, size);

			for(const tongue of record.tongues) {

				if(count.flames >= R.FLAMES - 1) {
					break;
				}

				const flicker = 1 + .22 * Math.sin(t * 13 + tongue.seed * 7) + .12 * Math.sin(t * 23 + tongue.seed * 3);
				const { x, z } = this.at(target, tongue.a, tongue.b);
				const turn = tongue.seed + t * 1.7;
				const y = target.bed ? target.floor(x, z) : target.base + (tongue.lift - target.base) * (1 - .88 * slump);

				// La langue extérieure, rouge ou orangée, puis son cœur jaune, plus petit
				this.place(this.flames, count.flames++, x, y, z, turn, tongue.width * size, tongue.height * size * flicker, tongue.width * size, this.color.set(R.FLAME_COLORS[tongue.color]));
				this.place(this.flames, count.flames++, x, y, z, turn + 1, tongue.width * size * .55, tongue.height * size * flicker * .6, tongue.width * size * .55, this.color.set(R.FLAME_COLORS[2]));

			}

			// La lueur suit l'emprise : ronde sous un objet, allongée le long d'une planche
			const pulse = size * (1 + .08 * Math.sin(t * 17));
			this.spread(this.glows, count.glows++, target, (target.width * .5 + 1) * pulse, (target.depth * .5 + 1) * pulse, this.color.set(R.FLAME_COLORS[0]).multiplyScalar(.12));

		}

		const charred = R.ease(t, B.CHAR);
		const ashen = R.ease(t, B.ASH);
		const heat = Math.min(1, t / .4) * (1 - charred);

		for(const chunk of record.chunks) {

			if(chunk.ground) {
				chunk.tint.copy(this.white).lerp(this.color.set(R.CHARRED), charred * .75);
				continue;
			}

			const k = R.ease(t, [B.SLUMP[0] + chunk.delay, B.SLUMP[1] + chunk.delay]);
			chunk.position.lerpVectors(chunk.center, chunk.rest, k);
			chunk.quaternion.slerpQuaternions(this.identity, chunk.fall, k);
			chunk.scale.set(1 - .3 * k, 1 - .82 * k, 1 - .3 * k);
			chunk.tint.copy(this.white).lerp(this.color.set(R.GLOWING), heat).lerp(this.color.set(R.CHARRED), charred).lerp(this.color.set(R.ASH), ashen * (.4 + .5 * chunk.seed));

		}

		// L'ombre ne se recalcule que sur demande : par quarts d'affaissement, pas à chaque image
		this.shadowStep(record, Math.floor(slump * 4));

		// Des braises qui pâlissent sur les cendres
		const glow = R.ease(t, [B.SLUMP[1], B.SLUMP[1] + .4]) * (1 - R.ease(t, [B.ASH[1], B.END]));

		for(const ember of glow > 0 ? record.embers : []) {
			if(count.embers >= R.EMBERS) {
				break;
			}
			const blink = .5 + .5 * Math.sin(t * 6 + ember.seed * 9);
			const p = ember.chunk.position;
			this.place(this.embers, count.embers++, p.x, p.y + ember.chunk.half.y * .25, p.z, ember.seed, 1, 1, 1, this.color.set(R.FLAME_COLORS[1]).multiplyScalar(glow * (.4 + .6 * blink)));
		}

		// La fumée : sombre et nourrie pendant le feu, claire et de plus en plus rare sur les cendres
		const every = (t < B.OUT) ? 120 : 260 + 900 * R.ease(t, [B.OUT, B.END]);

		if(t > .4 && t < B.END && now - record.smoked > every) {
			record.smoked = now;
			const big = target.bed ? .55 : R.clamp(record.span * .1, [.3, 1.1]);
			this.puff(target, now, big, (t < B.OUT) ? 1 : .25, (t < B.OUT) ? 1 : .3);
		}

	}

	/**
	 * La bombe : elle tombe sur l'élément, éclate en un flash et une boule de feu, l'onde court au sol, et les morceaux de
	 * l'élément sont projetés puis retombent autour du cratère, un peu noircis près du centre.
	 */
	prepareBomb(record) {

		const THREE = this.THREE;
		const R = MapSceneRuins;
		const { target } = record;
		const g = R.GRAVITY;

		// Le cratère épouse l'emprise de l'élément, élargie d'une marge : allongé sous une planche, rond sous un arbre
		record.crater = R.clamp(Math.min(target.width, target.depth) * .5 + 1, [1.2, 4]);
		record.hole = { a: target.width / 2 * 1.05 + record.crater * .5, b: target.depth / 2 * 1.05 + record.crater * .5 };
		record.top = target.base + (target.bed ? .3 : target.height);
		record.smoked = record.started;

		for(const chunk of record.chunks) {

			const lie = this.lie(chunk);
			const floor = target.floor(chunk.center.x, chunk.center.z) + lie.low;
			const up = chunk.ground ? 3 + this.random() * 3 : 6 + this.random() * 6;
			const time = (up + Math.sqrt(up * up + 2 * g * Math.max(0, chunk.center.y - floor))) / g;
			const away = new THREE.Vector3(chunk.center.x - target.x + (this.random() - .5) * .6, 0, chunk.center.z - target.z + (this.random() - .5) * .6);
			const from = away.length();
			away.normalize();

			// Assez vite pour sortir du cratère, sans dépasser deux fois son rayon
			const land = from + record.crater * (.6 + this.random() * 1.2);
			const speed = Math.max(0, land - from) / time + this.random() * 1.5;

			chunk.velocity = new THREE.Vector3(away.x * speed, up, away.z * speed);
			chunk.time = time;
			chunk.floor = floor;
			chunk.spin = new THREE.Vector3(this.random() - .5, this.random() - .5, this.random() - .5).normalize();
			chunk.rate = 3 + this.random() * 6;
			chunk.fall = lie.quaternion;
			chunk.scorch = Math.max(0, 1 - from / Math.max(record.span * .5, .5)) * (.4 + .4 * this.random());

		}

		record.landed = Math.max(...record.chunks.map(chunk => chunk.time));

	}

	stepBomb(record, t, now, count) {

		const R = MapSceneRuins;
		const B = R.BOMB;
		const { target } = record;
		const g = R.GRAVITY;

		if(t < B.FALL) {
			const k = t / B.FALL;
			const size = R.clamp(record.span * .1, [.6, 1.4]);
			this.place(this.bombs, count.bombs++, target.x, record.top + 16 * (1 - k * k), target.z, t * 3, size, size, size, this.color.set('#ffffff'));
			return;
		}

		const hit = t - B.FALL;

		if(record.done.impact === undefined) {
			record.done.impact = true;
			this.impact(record, now);
		}

		for(const chunk of record.chunks) {

			const s = Math.min(hit, chunk.time);
			chunk.position.set(chunk.center.x + chunk.velocity.x * s, chunk.center.y + chunk.velocity.y * s - .5 * g * s * s, chunk.center.z + chunk.velocity.z * s);
			// Il tourne en vol et touche le sol couché : la rotation qui reste à faire s'annule à l'atterrissage
			chunk.quaternion.setFromAxisAngle(chunk.spin, chunk.rate * (s - chunk.time)).premultiply(chunk.fall);
			chunk.tint.copy(this.white).lerp(this.color.set(R.CHARRED), chunk.scorch * Math.min(1, hit / .3));

		}

		// L'ombre au moment de l'éclat, puis quand tout est retombé
		this.shadowStep(record, (hit > record.landed) ? 2 : 1);

		// Le cratère fume, de moins en moins
		if(hit > .2 && t < B.END - .5 && now - record.smoked > 110 + 400 * R.ease(t, [1.5, B.END])) {
			record.smoked = now;
			const p = this.at(target, (this.random() - .5) * record.hole.a, (this.random() - .5) * record.hole.b);
			this.dust.emit({ x: p.x, y: target.base + .3, z: p.z, vx: R.WIND.x, vy: 1.4 + this.random(), vz: R.WIND.z, gravity: -.2, born: now, life: 2.6, from: 1, to: 3, color: R.SMOKE_DARK, alpha: .5 });
		}

	}

	impact(record, now) {

		const R = MapSceneRuins;
		const { target } = record;
		const y = record.top;
		const c = record.crater;

		// Flash, boule de feu qui monte, onde au ras du sol, et la poussière qu'elle soulève
		this.glints.emit({ x: target.x, y, z: target.z, born: now, life: .35, from: c * 3, to: c * 4, color: '#fff6d8', alpha: 1 });

		for(let i = 0; i < 40; i++) {
			const a = this.random() * Math.PI * 2, up = this.random();
			const speed = 2 + this.random() * 4;
			this.glints.emit({ x: target.x, y, z: target.z, vx: Math.cos(a) * speed * (1 - up), vy: 1 + up * 5, vz: Math.sin(a) * speed * (1 - up), gravity: -1.5, born: now + this.random() * 80, life: .6 + this.random() * .5, from: 1.2 + this.random() * c * .4, to: 2.4 + c * .5, color: R.FLAME_COLORS[Math.floor(this.random() * 3)], alpha: .9 });
		}

		for(let i = 0; i < 64; i++) {
			const a = i / 64 * Math.PI * 2;
			this.glints.emit({ x: target.x, y: target.base + .25, z: target.z, vx: Math.cos(a) * 18, vz: Math.sin(a) * 18, born: now, life: .45, from: .7, to: .2, color: '#ffe2a8', alpha: .8 });
			this.dust.emit({ x: target.x + Math.cos(a) * c * .4, y: target.base + .3, z: target.z + Math.sin(a) * c * .4, vx: Math.cos(a) * 9, vy: .6, vz: Math.sin(a) * 9, gravity: 1, born: now, life: .9 + this.random() * .3, from: 1, to: 2.6, color: R.DUSTY, alpha: .55 });
		}

		// Le cratère : un bourrelet de terre autour
		const { a: ha, b: hb } = record.hole;

		const rim = [];
		const beads = Math.round(R.clamp(Math.PI * (ha + hb) / (c * .35), [12, 48]));
		for(let i = 0; i < beads; i++) {
			const a = (i + this.random() * .5) / beads * Math.PI * 2;
			rim.push({ ...this.at(target, Math.cos(a) * ha * 1.02, Math.sin(a) * hb * 1.02), radius: c * (.14 + this.random() * .08) });
		}
		this.mound(rim, target.floor, .4, R.RIM);

		record.shakeAt = now;

	}

	/**
	 * Le séisme : la scène tremble, des fissures courent au sol depuis l'élément, ses morceaux s'écartent le long d'elles, il
	 * penche, puis s'effondre en un tas de gravats dans la poussière. Une planche se craquelle, sa terre s'ouvre et ses
	 * cultures se couchent.
	 */
	prepareQuake(record) {

		const THREE = this.THREE;
		const R = MapSceneRuins;
		const { target } = record;

		record.dusted = record.started;
		record.cracks = this.crack(target);

		if(target.bed) {

			const cos = Math.cos(target.angle), sin = Math.sin(target.angle);
			const across = new THREE.Vector3(sin, 0, cos);

			for(const chunk of record.chunks) {
				// Chaque morceau de terre part de son côté de la fissure, chaque plant se couche dans un sens à lui
				chunk.side = Math.sign((chunk.center.x - target.x) * sin + (chunk.center.z - target.z) * cos) || 1;
				chunk.away = across.clone().multiplyScalar(chunk.side);
				chunk.lay = new THREE.Vector3(this.random() - .5, 0, this.random() - .5).normalize();
				chunk.delay = this.random() * .5;
			}

			return;

		}

		this.rest(record, 1.1, .6, R.clamp(target.height * .3, [.3, 3]), true);

		record.tilt = new THREE.Vector3(this.random() - .5, 0, this.random() - .5).normalize();
		record.lean = .22 + this.random() * .12;
		record.gap = R.clamp(record.span * .05, [.08, .6]);

		for(const chunk of record.chunks) {
			chunk.away = new THREE.Vector3(chunk.center.x - target.x, 0, chunk.center.z - target.z).normalize();
		}

	}

	stepQuake(record, t, now) {

		const THREE = this.THREE;
		const R = MapSceneRuins;
		const Q = R.QUAKE;
		const { target } = record;
		const shaking = (t < Q.SHAKE && this.still === false) ? Math.sin(Math.PI * t / Q.SHAKE) : 0;
		const split = R.ease(t, Q.SPLIT);

		this.reveal(record, t);

		if(target.bed) {

			for(const chunk of record.chunks) {

				if(chunk.ground) {
					const tilt = this.quaternion.setFromAxisAngle(new THREE.Vector3(Math.cos(target.angle), 0, -Math.sin(target.angle)), chunk.side * .1 * split);
					chunk.position.copy(chunk.center).addScaledVector(chunk.away, .06 * split);
					chunk.position.y -= .02 * split;
					chunk.quaternion.copy(tilt);
					continue;
				}

				// Le plant tourne autour de son pied jusqu'à se coucher sur la terre
				const k = R.ease(t, [.3 + chunk.delay, 1.6 + chunk.delay]);
				const lay = new THREE.Quaternion().setFromAxisAngle(chunk.lay, 1.25 * k);
				const pivot = new THREE.Vector3(chunk.center.x, chunk.bottom, chunk.center.z);
				chunk.position.copy(chunk.center).sub(pivot).applyQuaternion(lay).add(pivot).addScaledVector(chunk.away, .06 * split);
				chunk.quaternion.copy(lay);

			}

			if(t > .2 && t < Q.SHAKE && now - record.dusted > 120) {
				record.dusted = now;
				const p = this.at(target, (this.random() - .5) * target.width, 0);
				this.dust.emit({ x: p.x, y: target.base + .1, z: p.z, vx: (this.random() - .5), vy: .6, vz: (this.random() - .5), gravity: .4, born: now, life: 1.4, from: .5, to: 1.6, color: R.DUSTY, alpha: .5 });
			}

			this.shadowStep(record, Math.floor(R.ease(t, [.3, 2.1]) * 3));
			return;

		}

		// L'élément penche autour de son pied, du côté où il tombera
		const lean = new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(record.tilt.z, 0, -record.tilt.x), record.lean * R.ease(t, Q.TILT));
		const pivot = new THREE.Vector3(target.x, target.base, target.z).addScaledVector(record.tilt, record.span * .3);
		const jitter = .04 * Math.max(target.height, .5) * shaking;
		const shake = new THREE.Vector3((this.random() - .5) * jitter, 0, (this.random() - .5) * jitter);

		for(const chunk of record.chunks) {

			const standing = chunk.center.clone().sub(pivot).applyQuaternion(lean).add(pivot).addScaledVector(chunk.away, record.gap * split).add(shake);
			const k = R.ease(t, [Q.COLLAPSE[0] + chunk.delay * .5, Q.COLLAPSE[1] + chunk.delay * .5]);

			// Il tombe comme on tombe : lentement d'abord, de plus en plus vite
			chunk.position.set(standing.x + (chunk.rest.x - standing.x) * k, standing.y + (chunk.rest.y - standing.y) * k * k, standing.z + (chunk.rest.z - standing.z) * k);
			chunk.quaternion.slerpQuaternions(lean, chunk.fall, k);
			chunk.tint.copy(this.white).lerp(this.color.set(R.DUSTY), .3 * k);

		}

		if(t >= Q.COLLAPSE[0] && record.done.collapse === undefined) {

			record.done.collapse = true;

			for(let i = 0; i < 56; i++) {
				const a = this.random() * Math.PI * 2, speed = 1.5 + this.random() * 3.5;
				const p = this.at(target, (this.random() - .5) * target.width, (this.random() - .5) * target.depth);
				this.dust.emit({ x: p.x, y: target.base + .3, z: p.z, vx: Math.cos(a) * speed, vy: .4 + this.random(), vz: Math.sin(a) * speed, gravity: .8, born: now + this.random() * 500, life: 1.6 + this.random() * .8, from: 1, to: 3.2, color: R.DUSTY, alpha: .6 });
			}

		}

		// Un filet de poussière au pied pendant les secousses, puis sur les gravats
		if(t < Q.END - .8 && now - record.dusted > (t < Q.COLLAPSE[0] ? 150 : 320)) {
			record.dusted = now;
			const p = this.at(target, (this.random() - .5) * target.width, (this.random() - .5) * target.depth);
			this.dust.emit({ x: p.x, y: target.base + .2, z: p.z, vx: (this.random() - .5), vy: .5, vz: (this.random() - .5), gravity: .3, born: now, life: 1.5, from: .6, to: 1.8, color: R.DUSTY, alpha: .45 });
		}

		this.shadowStep(record, Math.floor(R.ease(t, [Q.TILT[0], Q.COLLAPSE[1] + .4]) * 4));

	}

	// Les fissures : des rayons brisés partis du bord d'un élément, ou deux lignes brisées le long d'une planche
	crack(target) {

		const R = MapSceneRuins;
		const lines = [];

		if(target.bed) {
			for(const b of [-.12, .14]) {
				const n = Math.max(4, Math.round(target.width / 2.5));
				const points = Array.from({ length: n + 1 }, (_, i) => this.at(target, (i / n - .5) * target.width * .96, b * target.depth + (this.random() - .5) * target.depth * .2));
				// Une fissure doit se voir au cadrage d'ouverture, où un mètre fait une vingtaine de pixels
				lines.push({ points, width: .18, lift: .003 });
			}
		} else {
			const rays = 6;
			const reach = Math.max(target.width, target.depth) * .5 + 2.5;
			for(let r = 0; r < rays; r++) {
				let a = (r + this.random() * .6) / rays * Math.PI * 2;
				const start = Math.max(target.width, target.depth) * .35;
				const points = [{ x: target.x + Math.cos(a) * start, z: target.z + Math.sin(a) * start }];
				for(let s = 1; s <= 4; s++) {
					a += (this.random() - .5) * .9;
					const last = points[points.length - 1];
					points.push({ x: last.x + Math.cos(a) * (reach - start) / 4, z: last.z + Math.sin(a) * (reach - start) / 4 });
				}
				lines.push({ points, width: .24, lift: .02 });
			}
		}

		const segments = [];

		for(const line of lines) {
			const n = line.points.length - 1;
			for(let i = 0; i < n && this.crackCount < R.CRACKS; i++) {
				const from = line.points[i], to = line.points[i + 1];
				segments.push({
					index: this.crackCount++,
					x: from.x, z: from.z, y: target.floor(from.x, from.z) + line.lift,
					dx: to.x - from.x, dy: target.floor(to.x, to.z) - target.floor(from.x, from.z), dz: to.z - from.z,
					width: line.width * (1 - .5 * i / n),
					at: i / n
				});
			}
		}

		// Une fissure grandit depuis rien : ses segments se posent à longueur nulle, et reveal() les allonge
		this.matrix.makeScale(0, 0, 0);
		for(const segment of segments) {
			this.cracks.setMatrixAt(segment.index, this.matrix);
		}
		this.cracks.count = this.crackCount;
		this.cracks.instanceMatrix.needsUpdate = true;

		return segments;

	}

	reveal(record, t) {

		const Q = MapSceneRuins.QUAKE;

		if(record.done.cracked) {
			return;
		}

		const k = Math.min(1, Math.max(0, (t - Q.CRACK[0]) / (Q.CRACK[1] - Q.CRACK[0])));

		for(const s of record.cracks) {
			const grow = Math.min(1, Math.max(0, (k - s.at) * 4));
			// Un segment se penche avec le sol entre ses deux bouts : tourné vers son but, puis levé autour de sa largeur
			const length = Math.hypot(s.dx, s.dy, s.dz);
			this.quaternion.setFromAxisAngle(this.up, Math.atan2(-s.dz, s.dx)).multiply(this.tilt.setFromAxisAngle(this.across, Math.atan2(s.dy, Math.hypot(s.dx, s.dz))));
			this.matrix.compose(new this.THREE.Vector3(s.x + s.dx * grow / 2, s.y + s.dy * grow / 2, s.z + s.dz * grow / 2), this.quaternion, new this.THREE.Vector3(Math.max(length * grow, 1e-4), 1, s.width));
			this.cracks.setMatrixAt(s.index, this.matrix);
		}

		this.cracks.instanceMatrix.needsUpdate = true;

		if(k >= 1) {
			record.done.cracked = true;
		}

	}

	shadowStep(record, step) {
		if(step !== record.step) {
			record.step = step;
			this.shadow();
		}
	}

	// Une bouffée de fumée au-dessus de la cible, à la hauteur des flammes
	puff(target, now, size, rise, dark) {

		const p = this.puffList[this.puffNext];
		this.puffNext = (this.puffNext + 1) % MapSceneRuins.PUFFS;

		const { x, z } = this.at(target, (this.random() - .5) * target.width * (target.bed ? .9 : .5), (this.random() - .5) * target.depth * .5);

		p.born = now;
		p.x = x;
		p.z = z;
		// Au-dessus des flammes pendant le feu, au ras des cendres ensuite
		p.y = target.base + (target.bed ? 1.2 : target.height * 1.1) * rise;
		p.size = size * (.7 + this.random() * .6);
		p.rise = MapSceneRuins.PUFF_RISE * (.6 + rise * .6);
		p.dark = dark;
		p.seed = this.random() * 10;

	}

	mound(spots, floor, height, color) {
		for(const spot of spots) {
			if(this.moundCount >= MapSceneRuins.MOUNDS) {
				break;
			}
			this.matrix.compose(new this.THREE.Vector3(spot.x, floor(spot.x, spot.z), spot.z), this.quaternion.setFromAxisAngle(this.up, this.random() * Math.PI), new this.THREE.Vector3(spot.radius, spot.radius * height, spot.radius));
			this.mounds.setMatrixAt(this.moundCount, this.matrix);
			this.mounds.setColorAt(this.moundCount, this.color.set(color));
			this.moundCount++;
		}
		this.mounds.count = this.moundCount;
		this.mounds.instanceMatrix.needsUpdate = true;
		this.mounds.instanceColor.needsUpdate = true;
	}

	frame(now) {

		const R = MapSceneRuins;
		const count = { flames: 0, glows: 0, embers: 0, bombs: 0 };
		let shake = 0;

		for(const { target, glow, tremble } of this.marks.values()) {

			this.spread(this.glows, count.glows++, target, (target.width * .5 + 1) * glow, (target.depth * .5 + 1) * glow, this.color.set(R.MARK).multiplyScalar(.14 * glow));

			// La copie frémit de plus en plus fort à mesure que l'appui avance
			const shatter = this.prepared.get(target.key);

			if(shatter !== undefined) {
				const amount = this.still ? 0 : tremble * R.clamp(.025 * Math.max(target.width, target.depth), R.TREMBLE);
				shatter.mesh.position.set(Math.sin(now / 21) * amount, 0, Math.cos(now / 27) * amount);
			}

		}

		// Une copie suit l'affichage du calque de son original
		for(const shatter of [...this.prepared.values(), ...[...this.records.values(), ...this.ruined.values()].map(record => record.shatter)]) {
			shatter.mesh.visible = shatter.target.shown?.() ?? true;
		}

		for(const [key, record] of this.records) {

			const t = (now - record.started) / 1000;

			({ burn: () => this.stepBurn(record, t, now, count), bomb: () => this.stepBomb(record, t, now, count), quake: () => this.stepQuake(record, t, now) })[record.kind]();
			this.write(record.shatter);

			if(record.kind === 'bomb' && record.shakeAt !== undefined) {
				const since = (now - record.shakeAt) / 1000;
				if(since < .55) {
					shake = Math.max(shake, .6 * (1 - since / .55) ** 2);
				}
			}

			if(record.kind === 'quake' && t < R.QUAKE.SHAKE) {
				shake = Math.max(shake, .2 * Math.sin(Math.PI * t / R.QUAKE.SHAKE));
			}

			if(t >= R[record.kind.toUpperCase()].END) {
				this.records.delete(key);
				this.ruined.set(key, record);
				this.shadow();
			}

		}

		// La secousse se lit dans frame() et s'ajoute à la caméra juste le temps du rendu
		if(this.still || shake === 0) {
			this.shake.set(0, 0, 0);
		} else {
			this.shake.set(this.random() - .5, (this.random() - .5) * .4, this.random() - .5).multiplyScalar(2 * shake);
		}

		// L'horloge des points est celle de frame(), pas performance.now() : une image figée ou rejouée garde ses points
		this.sparkMaterial.uniforms.uTime.value = now / 1000;
		this.glints.frame(now);
		this.dust.frame(now);

		let puffs = 0;

		for(const p of this.puffList) {

			const age = (now - p.born) / 1000 / R.PUFF_LIFE;

			if(age < 0 || age >= 1) {
				continue;
			}

			// Elle grossit en montant, dérive avec le vent, puis fond sur place
			const grow = Math.sin(Math.PI * Math.min(1, age * 1.25)) * p.size * (1 + age);
			this.color.set(R.SMOKE_DARK).lerp(new this.THREE.Color(R.SMOKE_LIGHT), Math.min(1, age * 1.4 + (1 - p.dark)));
			this.place(this.puffs, puffs++, p.x + R.WIND.x * age * 2, p.y + p.rise * age, p.z + R.WIND.z * age * 2, p.seed + age, grow, grow * .8, grow, this.color);

		}

		this.flames.count = count.flames;
		this.glows.count = count.glows;
		this.embers.count = count.embers;
		this.bombs.count = count.bombs;
		this.puffs.count = puffs;

		for(const mesh of [this.flames, this.glows, this.puffs, this.embers, this.bombs]) {
			mesh.instanceMatrix.needsUpdate = true;
			mesh.instanceColor.needsUpdate = true;
		}

	}

	spark(record, now, size) {

		const R = MapSceneRuins;
		const { target } = record;
		const due = Math.floor((now - record.sparked) / 1000 * R.SPARK_RATE * Math.min(4, Math.max(1, target.width * target.depth / 20)));

		if(due <= 0) {
			return;
		}

		record.sparked = now;

		const position = this.sparkGeometry.attributes.position;
		const hue = this.sparkGeometry.attributes.hue;
		const tall = R.clamp(target.height * .75, R.TONGUE_HEIGHT);

		for(let i = 0; i < Math.min(due, 60); i++) {

			const k = this.sparkNext;
			this.sparkNext = (this.sparkNext + 1) % R.SPARKS;

			const { x, z } = this.at(target, (this.random() - .5) * target.width * .8, (this.random() - .5) * target.depth * .8);

			position.setXYZ(k, x, target.base + tall * .5 * this.random(), z);
			// Départ, montée, taille, graine
			this.sparkList.set([now / 1000, tall * (1 + this.random()) * size, .12 + this.random() * .12, this.random()], k * 4);
			hue.setX(k, this.random());

		}

		position.needsUpdate = true;
		hue.needsUpdate = true;
		this.sparkGeometry.attributes.spark.needsUpdate = true;

	}

	place(mesh, index, x, y, z, turn, sx, sy, sz, color) {
		this.matrix.compose(new this.THREE.Vector3(x, y, z), this.quaternion.setFromAxisAngle(this.up, turn), new this.THREE.Vector3(Math.max(sx, 1e-4), Math.max(sy, 1e-4), Math.max(sz, 1e-4)));
		mesh.setMatrixAt(index, this.matrix);
		mesh.setColorAt(index, color);
	}

	/**
	 * Une nappe de `sx` sur `sz` mètres couchée sur le sol d'une cible, penchée comme lui d'un bord à l'autre de son emprise : une
	 * lueur s'étend sur toute une planche, et posée de niveau au sol de son centre, elle sortirait du sol à un bout d'une pente
	 * et s'y enfoncerait à l'autre. Une nappe reste plane, puisque toutes les lueurs sont les instances d'un même disque : sur une
	 * planche bombée, elle passe sous la bosse ou au-dessus du creux de ce que le sol s'écarte de la droite entre ses deux bouts.
	 */
	spread(mesh, index, target, sx, sz, color) {

		const T = this.THREE;
		const floor = (a, b) => {
			const { x, z } = this.at(target, a, b);
			return target.floor(x, z);
		};

		const halfWidth = target.width / 2;
		const halfDepth = target.depth / 2;
		const across = new T.Vector3(Math.cos(target.angle), (floor(halfWidth, 0) - floor(-halfWidth, 0)) / target.width, -Math.sin(target.angle)).normalize();
		const along = new T.Vector3(Math.sin(target.angle), (floor(0, halfDepth) - floor(0, -halfDepth)) / target.depth, Math.cos(target.angle));
		const up = along.clone().cross(across).normalize();

		along.crossVectors(across, up);

		this.matrix.makeBasis(across, up, along).scale(new T.Vector3(Math.max(sx, 1e-4), 1, Math.max(sz, 1e-4))).setPosition(target.x, target.floor(target.x, target.z) + MapSceneRuins.SPREAD_LIFT, target.z);
		mesh.setMatrixAt(index, this.matrix);
		mesh.setColorAt(index, color);

	}

	/**
	 * Tout revient, d'un coup, comme au rechargement : avant d'entrer dans la pose du décor, où un élément masqué partirait à
	 * l'enregistrement.
	 */
	reset() {

		for(const record of [...this.records.values(), ...this.ruined.values()]) {
			this.dispose3d(record.shatter);
			record.target.show();
		}

		for(const key of [...this.prepared.keys()]) {
			this.forget(key);
		}

		this.marks.clear();
		this.records.clear();
		this.ruined.clear();
		this.moundCount = 0;
		this.crackCount = 0;
		this.mounds.count = 0;
		this.cracks.count = 0;
		this.puffList.forEach(p => {
			p.born = -1e9;
		});
		this.sparkList.fill(-10);
		this.sparkGeometry.attributes.spark.needsUpdate = true;
		this.glints.clear();
		this.dust.clear();
		this.shake.set(0, 0, 0);
		this.shadow();

	}

	dispose3d({ mesh, texture }) {
		this.parent.remove(mesh);
		mesh.geometry.dispose();
		mesh.material.dispose();
		mesh.customDepthMaterial.dispose();
		texture.dispose();
	}

	// La scène se ferme : rien ne se rend aux originaux, qu'elle libère avec elle
	dispose() {

		for(const shatter of [...this.prepared.values(), ...[...this.records.values(), ...this.ruined.values()].map(record => record.shatter)]) {
			this.dispose3d(shatter);
		}

		this.parent.remove(this.sparkPoints);
		this.sparkGeometry.dispose();
		this.sparkMaterial.dispose();
		this.glints.dispose();
		this.dust.dispose();

		for(const mesh of [this.flames, this.glows, this.puffs, this.embers, this.mounds, this.cracks, this.bombs]) {
			this.parent.remove(mesh);
			mesh.geometry.dispose();
			mesh.material.dispose();
			mesh.dispose();
		}

	}

}

/**
 * Un nuage de points dont chaque point porte son départ, sa vitesse, sa durée, sa taille et sa teinte : tout son mouvement se
 * calcule dans le nuanceur, comme MapSceneSparks, et le processeur n'écrit qu'à l'émission. Le flash, la boule de feu et l'onde
 * de la bombe s'ajoutent à la lumière ; la poussière et la fumée la masquent.
 */
class MapSceneRuinsMotes {

	constructor({ THREE, parent, count, additive, max }) {

		this.THREE = THREE;
		this.parent = parent;
		this.count = count;
		this.next = 0;
		this.color = new THREE.Color();

		this.geometry = new THREE.BufferGeometry();
		this.geometry.setAttribute('position', new THREE.BufferAttribute(new Float32Array(count * 3), 3));
		this.geometry.setAttribute('motion', new THREE.BufferAttribute(new Float32Array(count * 4), 4));
		this.span = new Float32Array(count * 4).fill(-1e6);
		this.geometry.setAttribute('span', new THREE.BufferAttribute(this.span, 4));
		this.geometry.setAttribute('tint', new THREE.BufferAttribute(new Float32Array(count * 4), 4));

		this.material = new THREE.ShaderMaterial({
			transparent: true,
			depthWrite: false,
			blending: additive ? THREE.AdditiveBlending : THREE.NormalBlending,
			uniforms: { uTime: { value: 0 }, uPixels: { value: 1 }, uMax: { value: max } },
			vertexShader: `
				attribute vec4 motion;
				attribute vec4 span;
				attribute vec4 tint;
				uniform float uTime, uPixels, uMax;
				varying vec4 vTint;
				varying float vFade;
				void main() {
					float t = (uTime - span.x) / span.y, alive = step(0., t) * step(t, 1.);
					float s = t * span.y;
					vec3 p = position + motion.xyz * s;
					p.y = max(p.y - .5 * motion.w * s * s, .05);
					vTint = tint;
					vFade = alive * (1. - t) * min(1., t * 10.);
					gl_Position = projectionMatrix * modelViewMatrix * vec4(p, 1.);
					gl_PointSize = min(uMax, alive * mix(span.z, span.w, t) * uPixels);
				}`,
			fragmentShader: `
				varying vec4 vTint;
				varying float vFade;
				void main() {
					float d = length(gl_PointCoord - .5);
					gl_FragColor = vec4(vTint.rgb, vTint.a * vFade * smoothstep(.5, ${additive ? '.05' : '.3'}, d));
				}`
		});

		this.points = new THREE.Points(this.geometry, this.material);
		this.points.frustumCulled = false;
		this.points.renderOrder = additive ? 32 : 30;
		this.points.onBeforeRender = (renderer, scene, camera) => {
			this.material.uniforms.uPixels.value = MapSceneRuins.pixels(renderer, camera);
		};
		parent.add(this.points);

	}

	// Un point, ses tailles en mètres au départ et à la fin, sa durée en secondes
	emit({ x, y, z, vx = 0, vy = 0, vz = 0, gravity = 0, born, life, from, to, color, alpha }) {

		const k = this.next;
		this.next = (this.next + 1) % this.count;

		this.color.set(color);
		this.geometry.attributes.position.setXYZ(k, x, y, z);
		this.geometry.attributes.motion.setXYZW(k, vx, vy, vz, gravity);
		this.geometry.attributes.span.setXYZW(k, born / 1000, life, from, to);
		this.geometry.attributes.tint.setXYZW(k, this.color.r, this.color.g, this.color.b, alpha);

		for(const name of ['position', 'motion', 'span', 'tint']) {
			this.geometry.attributes[name].needsUpdate = true;
		}

	}

	frame(now) {
		this.material.uniforms.uTime.value = now / 1000;
	}

	clear() {
		this.span.fill(-1e6);
		this.geometry.attributes.span.needsUpdate = true;
	}

	dispose() {
		this.parent.remove(this.points);
		this.geometry.dispose();
		this.material.dispose();
	}

}

/**
 * Le son d'un effet, synthétisé par Web Audio au moment du choix, sans fichier : le crépitement du feu, le sifflement puis la
 * détonation sourde de la bombe, le grondement du séisme. Chacun suit les phases de son effet (`MapSceneRuins`). Le contexte
 * s'ouvre au premier choix, qui est un geste : un navigateur refuse le son à une page qui ne l'a pas reçu.
 */
class MapSceneRuinsSound {

	// -18 dB : un son d'appoint, qui ne couvre pas ce que l'on écoute à côté
	static GAIN = Math.pow(10, -18 / 20);

	constructor() {
		this.context = null;
		this.buffers = new Map();
	}

	play(kind) {

		const Context = window.AudioContext ?? window.webkitAudioContext;

		if(Context === undefined) {
			return;
		}

		if(this.context === null) {
			this.context = new Context();
			this.master = this.context.createGain();
			this.master.gain.value = MapSceneRuinsSound.GAIN;
			this.master.connect(this.context.destination);
		}

		this.context.resume();

		const at = this.context.currentTime + .02;

		({ burn: () => this.burn(at), bomb: () => this.bomb(at), quake: () => this.quake(at) })[kind]();

	}

	/**
	 * Un bruit de `seconds` secondes : blanc, brun (le blanc intégré, sourd comme un grondement) ou crépitant (des claquements épars,
	 * chacun une courte rafale qui s'éteint). Il se calcule une fois par sorte.
	 */
	noise(kind, seconds) {

		const key = kind + seconds;

		if(this.buffers.has(key) === false) {

			const rate = this.context.sampleRate;
			const buffer = this.context.createBuffer(1, Math.round(seconds * rate), rate);
			const data = buffer.getChannelData(0);
			const random = MapSceneRuins.seeded(seconds * 1000);
			let last = 0;
			let crack = 0;

			for(let i = 0; i < data.length; i++) {

				const white = random() * 2 - 1;

				if(kind === 'brown') {
					last = (last + .02 * white) / 1.02;
					data[i] = last * 3.5;
				} else if(kind === 'crackle') {
					if(random() < 12 / rate * 60) {
						crack = .4 + random() * .6;
					}
					crack *= .9965;
					data[i] = white * crack;
				} else {
					data[i] = white;
				}

			}

			this.buffers.set(key, buffer);

		}

		return this.buffers.get(key);

	}

	// Une source de bruit filtrée, posée de `at` à `at + seconds`, et le gain qui en tient l'enveloppe
	source(kind, seconds, filter, frequency, at) {

		const source = this.context.createBufferSource();
		source.buffer = this.noise(kind, seconds);

		const shape = this.context.createBiquadFilter();
		shape.type = filter;
		shape.frequency.value = frequency;

		const gain = this.context.createGain();
		gain.gain.setValueAtTime(0, at);

		source.connect(shape).connect(gain).connect(this.master);
		source.start(at);
		source.stop(at + seconds);

		return gain.gain;

	}

	burn(at) {

		const B = MapSceneRuins.BURN;

		const crackle = this.source('crackle', B.END, 'bandpass', 2600, at);
		crackle.linearRampToValueAtTime(.9, at + B.GROW);
		crackle.setValueAtTime(.9, at + B.BLAZE);
		crackle.linearRampToValueAtTime(.25, at + B.OUT);
		crackle.linearRampToValueAtTime(0, at + B.END);

		const roar = this.source('brown', B.END, 'lowpass', 420, at);
		roar.linearRampToValueAtTime(.7, at + B.GROW);
		roar.setValueAtTime(.7, at + B.BLAZE);
		roar.linearRampToValueAtTime(0, at + B.OUT + .6);

	}

	bomb(at) {

		const B = MapSceneRuins.BOMB;
		const hit = at + B.FALL;

		const whistle = this.context.createOscillator();
		const whistleGain = this.context.createGain();
		whistle.frequency.setValueAtTime(1400, at);
		whistle.frequency.exponentialRampToValueAtTime(520, hit);
		whistleGain.gain.setValueAtTime(0, at);
		whistleGain.gain.linearRampToValueAtTime(.22, at + .15);
		whistleGain.gain.setValueAtTime(.22, hit - .03);
		whistleGain.gain.linearRampToValueAtTime(0, hit);
		whistle.connect(whistleGain).connect(this.master);
		whistle.start(at);
		whistle.stop(hit);

		const blast = this.source('brown', 2.6, 'lowpass', 700, hit);
		blast.linearRampToValueAtTime(1, hit + .01);
		blast.exponentialRampToValueAtTime(.001, hit + 2.5);

		const thump = this.context.createOscillator();
		const thumpGain = this.context.createGain();
		thump.frequency.setValueAtTime(75, hit);
		thump.frequency.exponentialRampToValueAtTime(32, hit + .5);
		thumpGain.gain.setValueAtTime(0, hit);
		thumpGain.gain.linearRampToValueAtTime(1, hit + .01);
		thumpGain.gain.exponentialRampToValueAtTime(.001, hit + .9);
		thump.connect(thumpGain).connect(this.master);
		thump.start(hit);
		thump.stop(hit + 1);

	}

	quake(at) {

		const Q = MapSceneRuins.QUAKE;

		const rumble = this.source('brown', Q.END, 'lowpass', 130, at);
		rumble.linearRampToValueAtTime(1, at + Q.SHAKE / 2);
		rumble.linearRampToValueAtTime(.4, at + Q.SHAKE);
		rumble.linearRampToValueAtTime(0, at + Q.END);

		const collapse = this.source('brown', 2, 'lowpass', 380, at + Q.COLLAPSE[0]);
		collapse.linearRampToValueAtTime(.8, at + Q.COLLAPSE[0] + .05);
		collapse.exponentialRampToValueAtTime(.001, at + Q.COLLAPSE[0] + 1.9);

	}

	dispose() {
		this.context?.close();
	}

}

/**
 * L'appui long. Un appui sur une cible doit se tenir HOLD millisecondes sans bouger de plus de MapScene.CLICK_PX pixels :
 * la cible s'éclaire au sol dès GLOW, frémit dès TREMBLE, de plus en plus fort, et les trois pastilles Feu, Bombe et Séisme
 * s'ouvrent au point d'appui. Relâcher, glisser, poser un second doigt, tourner la molette ou quitter la scène l'arrête et rend la
 * cible immobile. Un appui ailleurs, la molette ou Échap referment les pastilles sans rien faire. Au doigt, les pastilles se posent
 * au-dessus de l'appui pour que le doigt ne les cache pas.
 */
class MapSceneHold {

	static HOLD = 4000;
	static GLOW = 1500;
	static TREMBLE = 2000;
	static ABOVE_FINGER = 64;
	static GAP = 20;

	constructor({ container, canvas, tools, bar, timeline, aim, measure, mark, prepare, forget, choose, enabled }) {

		this.container = container;
		this.canvas = canvas;
		this.tools = tools;
		this.bar = bar;
		this.timeline = timeline;
		this.aim = aim;
		this.measure = measure;
		this.mark = mark;
		this.prepare = prepare;
		this.forget = forget;
		this.choose = choose;
		this.enabled = enabled;
		this.hold = null;
		this.choice = null;
		this.frame = null;
		this.pointers = new Set();

		this.listeners = [
			[canvas, 'pointerdown', event => this.down(event)],
			[canvas, 'pointermove', event => this.move(event)],
			[canvas, 'pointerup', event => this.up(event)],
			[canvas, 'pointercancel', event => this.up(event)],
			[canvas, 'pointerleave', event => this.up(event)],
			[canvas, 'wheel', () => this.cancel(), { passive: true }],
			// Un appui hors des pastilles les referme ; sur le canevas, il ne fait rien d'autre, ni clic de fiche ni début de glissé
			[container, 'pointerdown', event => this.outside(event), { capture: true }],
			[tools, 'click', event => this.pick(event)],
			[document, 'keydown', event => {
				if(event.key === 'Escape') {
					this.cancel();
				}
			}]
		];

		this.listeners.forEach(([node, name, listener, options]) => node.addEventListener(name, listener, options));

	}

	/**
	 * Où en est un appui tenu `elapsed` millisecondes : l'éclat de la cible et la force du frémissement, de 0 à 1, et s'il ouvre
	 * les pastilles.
	 */
	static progress(elapsed) {

		const H = MapSceneHold;

		return {
			glow: Math.min(1, Math.max(0, (elapsed - H.GLOW) / (H.HOLD - H.GLOW))),
			tremble: Math.min(1, Math.max(0, (elapsed - H.TREMBLE) / (H.HOLD - H.TREMBLE))),
			open: (elapsed >= H.HOLD)
		};

	}

	down(event) {

		this.pointers.add(event.pointerId);

		// Le clic droit et le clic molette font tourner ou glisser la vue
		if(this.enabled() === false || event.button !== 0 || this.choice !== null) {
			return;
		}

		// Un second doigt pince ou fait tourner la vue : ce n'est plus un appui
		if(this.pointers.size > 1) {
			this.stop();
			return;
		}

		const target = this.aim(event);

		if(target === null) {
			return;
		}

		this.hold = { target, x: event.clientX, y: event.clientY, touch: (event.pointerType === 'touch'), at: performance.now(), measured: false, prepared: false };
		this.tick();

	}

	move(event) {
		if(this.hold !== null && Math.hypot(event.clientX - this.hold.x, event.clientY - this.hold.y) > MapScene.CLICK_PX) {
			this.stop();
		}
	}

	up(event) {
		this.pointers.delete(event.pointerId);
		this.stop();
	}

	outside(event) {

		if(this.choice === null || this.tools.contains(event.target)) {
			return;
		}

		this.cancel();

		if(event.target === this.canvas) {
			event.stopPropagation();
		}

	}

	/**
	 * Les pastilles au point d'appui, relevé au-dessus du doigt, et écartées de lui de GAP pixels : centrées sur le point, entre la
	 * barre et la frise, comme MapSceneDecor borne ses outils ; sans place au-dessus, elles passent dessous.
	 */
	place() {

		const node = this.tools;
		const box = this.container.getBoundingClientRect();
		const lift = this.hold.touch ? MapSceneHold.ABOVE_FINGER : 0;
		const gap = MapSceneHold.GAP;
		const width = node.offsetWidth, height = node.offsetHeight;
		const margin = parseFloat(getComputedStyle(document.documentElement).fontSize);
		const canvas = this.canvas.getBoundingClientRect();
		const bar = this.bar.getBoundingClientRect(), timeline = this.timeline.getBoundingClientRect();
		const top = Math.max(canvas.top, bar.bottom) - box.top + margin;
		const bottom = Math.min(canvas.bottom, (timeline.top > canvas.top) ? timeline.top : Infinity) - box.top - height - margin;
		const x = this.hold.x - box.left;
		const y = this.hold.y - box.top - lift;

		node.style.left = Math.min(Math.max(margin, x - width / 2), box.width - width - margin) +'px';
		node.style.top = Math.min(Math.max(top, (y - height - gap < top) ? y + gap : y - height - gap), bottom) +'px';

	}

	tick() {

		if(this.hold === null) {
			return;
		}

		const elapsed = performance.now() - this.hold.at;
		const { glow, tremble, open } = MapSceneHold.progress(elapsed);

		if(glow > 0 && this.hold.measured === false) {
			this.hold.measured = true;
			this.measure(this.hold.target);
		}

		if(tremble > 0 && this.hold.prepared === false) {
			this.hold.prepared = true;
			this.prepare(this.hold.target);
		}

		this.mark(this.hold.target, glow, tremble);

		if(open) {
			this.open();
			return;
		}

		this.frame = requestAnimationFrame(() => this.tick());

	}

	open() {

		this.choice = this.hold.target;

		this.tools.classList.remove('hide');
		this.place();
		this.hold = null;

	}

	pick(event) {

		const tool = event.target.closest('[data-ruin]');

		if(tool === null || this.choice === null) {
			return;
		}

		const target = this.choice;
		this.choice = null;
		this.tools.classList.add('hide');
		this.choose(tool.dataset.ruin, target);

	}

	stop() {

		cancelAnimationFrame(this.frame);

		if(this.hold === null) {
			return;
		}

		this.mark(this.hold.target, 0, 0);

		if(this.hold.prepared) {
			this.forget(this.hold.target);
		}

		this.hold = null;

	}

	cancel() {

		this.stop();

		if(this.choice !== null) {
			this.mark(this.choice, 0, 0);
			this.forget(this.choice);
			this.choice = null;
			this.tools.classList.add('hide');
		}

	}

	// La scène se ferme : les écouteurs partent, rien ne se rend à une scène qui se libère
	dispose() {
		cancelAnimationFrame(this.frame);
		this.listeners.forEach(([node, name, listener, options]) => node.removeEventListener(name, listener, options));
	}

}

document.addEventListener('navigation.sleep', () => MapScene.stop());

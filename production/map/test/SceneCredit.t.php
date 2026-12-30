<?php
namespace map;

/**
 * Ce que la photo et le film du plan 3D écrivent sur leur image (`static/js/sceneRecord.js`, `static/js/scene.js`), la source de l'IGN et
 * les mois, joué sous node sur les fichiers servis et sur la mention que l'écran porte (`SceneUi::getTimeline()`) :
 *
 * - la photo, puis chaque image du film, la portent une fois, avec les seules sources des calques allumés, et rien sans eux ;
 * - un calque qui arrive ou s'en va en plein film la change à l'image suivante, sans trace de l'ancienne ;
 * - le film ne l'écrit qu'une fois, pas à chaque image, et la garde quand le navigateur rend un canevas vidé ;
 * - elle suit la taille de l'image, reste dans son cadre et ne touche pas la frise du film ;
 * - les mois du film ne se touchent sur aucune image, si étroite soit-elle, et le mois en cours s'y lit toujours.
 *
 * Les canevas sont des doublures qui retiennent les textes écrits, effacés ou recouverts. Son contraste sur la scène se juge à l'œil.
 *
 * Lancement : dev/test package=map file=SceneCredit
 */
class SceneCreditTest extends \Test {

	const int NODE_TIMEOUT = 30;

	const string BOTH = '© IGN, RGE ALTI, BD TOPO, RPG';
	const string RELIEF = '© IGN, RGE ALTI';
	const string LANDSCAPE = '© IGN, BD TOPO, RPG';

	public function testThePhotoCarriesTheSourcesOfTheShownLayers(): void {

		$result = $this->run('
			const photo = (shown, markup) => { const scene = open(1470, 655, shown, markup); return scene.keep().map(({ text }) => text); };

			emit({
				both: photo({ relief: true, landscape: true }), relief: photo({ relief: true }), landscape: photo({ landscape: true }), none: photo({}),
				flat: photo({ landscape: true }, "flat"), without: photo({}, "without"),
				rising: photo({ rising: true })
			});
		');

		$this->assertEquals([self::BOTH], $result['both'] ?? NULL, 'relief et paysage allumés');
		$this->assertEquals([self::RELIEF], $result['relief'] ?? NULL, 'le paysage éteint n\'est plus cité');
		$this->assertEquals([self::LANDSCAPE], $result['landscape'] ?? NULL, 'le relief éteint non plus');
		$this->assertEquals([], $result['none'] ?? NULL, 'rien ne vient de l\'IGN, rien n\'est écrit');
		$this->assertEquals([self::LANDSCAPE], $result['rising'] ?? NULL, 'le sol du paysage se voit avant ses arbres, et sa source avec lui');
		$this->assertEquals([self::LANDSCAPE], $result['flat'] ?? NULL, 'une structure sans relief ne cite que le paysage');
		$this->assertEquals([], $result['without'] ?? NULL, 'une structure sans aucun des deux n\'a pas de mention à l\'écran');

	}

	public function testEachImageOfTheFilmCarriesThemOnce(): void {

		$result = $this->run('
			const film = shown => {
				const scene = open(1470, 655, shown);
				scene.film();
				const images = [0, 1, 900, 1799].map(image => scene.image(image));
				return { credits: images.map(credits), months: images.map(marks => marks.filter(({ text }) => text === "2026").length) };
			};

			emit({ both: film({ relief: true, landscape: true }), landscape: film({ landscape: true }), none: film({}) });
		');

		foreach(['both' => [self::BOTH], 'landscape' => [self::LANDSCAPE], 'none' => []] as $shown => $credit) {
			$this->assertEquals(array_fill(0, 4, $credit), $result[$shown]['credits'] ?? NULL, $shown.', de la première image à la dernière');
			$this->assertEquals([1, 1, 1, 1], $result[$shown]['months'] ?? NULL, $shown.', la saison reste dans l\'image');
		}

	}

	public function testALayerThatChangesDuringTheFilmChangesTheCredit(): void {

		$result = $this->run('
			const scene = open(1470, 655, { relief: true });
			scene.film();
			const seen = [credits(scene.image(0))];

			for(const shown of [{ relief: true, landscape: true }, {}, { landscape: true }]) {
				scene.show(shown);
				seen.push(credits(scene.image(seen.length)));
			}

			emit({ seen });
		');

		$this->assertEquals([[self::RELIEF], [self::BOTH], [], [self::LANDSCAPE]], $result['seen'] ?? NULL, 'chaque image porte la mention du moment, et elle seule');

	}

	public function testTheFilmWritesItOnlyOnce(): void {

		$result = $this->run('
			const scene = open(1470, 655, { relief: true, landscape: true });
			scene.film();
			for(let image = 0; image < 1800; image++) scene.image(image);
			const written = scene.written();

			// Le film suivant repart d\'un canevas neuf
			scene.record.cancel();
			scene.film();
			const next = credits(scene.image(0));

			// La carte graphique perdue puis rendue, le navigateur vide le canevas et le dit
			scene.record.overlay.marks = [];
			scene.record.overlay.listeners.contextrestored?.();
			emit({ written, next, restored: credits(scene.image(1)) });
		');

		$this->assertEquals(1, $result['written'] ?? NULL, 'une écriture pour une minute de film');
		$this->assertEquals([self::BOTH], $result['next'] ?? NULL, 'le film suivant la porte');
		$this->assertEquals([self::BOTH], $result['restored'] ?? NULL, 'le canevas vidé puis rendu la retrouve');

	}

	public function testItsSizeFollowsTheImage(): void {

		$result = $this->run('
			const size = {};

			// La même image, prise sur un écran deux fois plus dense, la page dont on grossit le texte, un téléphone debout, puis couché, et une
			// image très étroite
			for(const [name, width, height, settings] of [["desktop", 1470, 655, {}], ["dense", 2940, 1310, { density: 2 }], ["zoomed", 1470, 655, { root: 26 }], ["phone", 540, 960, { density: 1.5 }], ["lying", 1266, 225, { density: 1.5 }], ["narrow", 300, 1200, {}]]) {

				const scene = open(width, height, { relief: true, landscape: true }, "full", settings);
				const [photo] = scene.keep();
				scene.film();
				const marks = scene.image(0), film = marks.find(({ text }) => text.startsWith("©")), season = marks.find(({ text }) => text === "2026");

				if(photo === undefined || film === undefined) {
					continue;
				}

				const inside = ({ left, right, top, bottom, spread }) => left > spread && top > spread && right + spread < width && bottom + spread < height;

				size[name] = {
					photo: photo.size, film: film.size, inside: inside(photo) && inside(film), half: photo.right < width / 2, corner: photo.bottom > height * .9,
					clear: film.bottom < scene.card().top && scene.card().top < season.top, aligned: film.left === scene.card().left
				};

			}

			emit(size);
		');

		if($this->assertEquals(['desktop', 'dense', 'zoomed', 'phone', 'lying', 'narrow'], array_keys($result), 'chaque photo et chaque film portent la mention') === FALSE) {
			return;
		}

		$sizes = array_map(fn(array $image) => $image['photo'], $result);

		foreach($result as $name => $image) {
			$this->assertEquals($image['photo'], $image['film'], $name.', le film l\'écrit à la taille de la photo');
			$this->assertTrue($image['inside'], $name.', elle tient dans l\'image');
			$this->assertTrue($image['half'], $name.', sans passer la moitié de sa largeur');
			$this->assertTrue($image['corner'], $name.', en bas de la photo');
			$this->assertTrue($image['clear'], $name.', au-dessus de la carte de la frise, qu\'elle ne touche pas');
			$this->assertTrue($image['aligned'], $name.', contre le bord gauche de la frise');
		}

		$this->assertTrue(abs($sizes['dense'] - 2 * $sizes['desktop']) < .001, 'deux fois plus de pixels, deux fois la taille : '.$sizes['desktop'].' puis '.$sizes['dense']);
		$this->assertEquals($sizes['desktop'], $sizes['zoomed'], 'le réglage de l\'écran ne change pas l\'image');
		$this->assertTrue($sizes['desktop'] >= 12, 'lisible sur la photo d\'un ordinateur : '.$sizes['desktop'].' px');
		$this->assertTrue($sizes['phone'] / 1.5 >= 8, 'et sur celle d\'un téléphone, vue sur ce téléphone : '.($sizes['phone'] / 1.5).' px');
		$this->assertTrue($sizes['lying'] / 1.5 >= 8, 'même couché : '.($sizes['lying'] / 1.5).' px');

	}

	/**
	 * Au téléphone tenu debout, un mois sur deux ne tenait pas : « janv » et « mars » se recouvraient.
	 */
	public function testTheMonthsOfTheFilmNeverTouch(): void {

		$result = $this->run('
			const read = (width, height, settings) => {

				const scene = open(width, height, {}, "full", settings), seen = new Set(), current = [];
				let gap = Infinity;
				scene.film();

				for(let month = 0; month < 12; month++) {

					const marks = scene.image(75 + 150 * month), shown = marks.filter(({ text }) => MONTHS.includes(text)), least = shown[0].size;
					shown.slice(1).forEach(({ left }, i) => { gap = Math.min(gap, (left - shown[i].right) / least); });
					current.push(shown.some(({ text, bold }) => text === MONTHS[month] && bold));
					shown.filter(({ bold }) => bold === false).forEach(({ text }) => seen.add(MONTHS.indexOf(text)));

				}

				return { gap, current, seen: [...seen].sort((a, b) => a - b) };

			};

			emit({ desktop: read(1470, 655, {}), phone: read(540, 960, { density: 1.5, root: 12 }), tall: read(540, 1200, { density: 1.5, root: 12 }), narrow: read(200, 1200, {}) });
		');

		foreach($result as $name => $film) {
			$this->assertTrue($film['gap'] >= 1, $name.', au moins un corps de texte entre deux mois : '.$film['gap']);
			$this->assertEquals(array_fill(0, 12, TRUE), $film['current'], $name.', le mois en cours s\'écrit toujours, en gras');
		}

		$this->assertEquals(range(0, 11), $result['desktop']['seen'] ?? NULL, 'les douze tiennent sur un ordinateur');
		$this->assertEquals([0, 2, 4, 6, 8, 10], $result['phone']['seen'] ?? NULL, 'un sur deux au téléphone, les mêmes tout le film');
		$this->assertEquals([0, 2, 4, 6, 8, 10], $result['tall']['seen'] ?? NULL, 'et autant sur un téléphone plus long');
		$this->assertTrue(count($result['narrow']['seen'] ?? []) < 6, 'moins encore sur une image très étroite');

	}

	/**
	 * Ce que rend `$scenario`, avec sous la main `open()`, une scène et sa mention, d'une taille en pixels de l'image : `show()` pose ses
	 * calques, `keep()` enregistre une photo, `film()` part en film, `image()` en rend une image, `written()` compte les écritures de la
	 * mention sur le canevas de la frise. Une image est la liste des textes qu'on y lit, avec leur place ; `credits()` en garde la mention.
	 */
	private function run(string $scenario): array {

		$markups = [
			'full' => $this->getCredit(relief: [], landscape: TRUE),
			'flat' => $this->getCredit(relief: NULL, landscape: TRUE),
			'without' => $this->getCredit(relief: NULL, landscape: FALSE),
		];

		return $this->evalNode('
			const directory = '.json_encode(LIME_DIRECTORY).';
			const markups = '.json_encode($markups).';
			const { readFileSync } = require("node:fs");
			const vm = require("node:vm");

			const emit = value => process.stdout.write(JSON.stringify(value));
			const nothing = () => {};
			const timers = [];
			let now = 0, root = 13;

			class Canvas {
				constructor() { this.classList = { add: nothing, remove: nothing, toggle: nothing }; this.listeners = {}; this.size = [300, 150]; this.marks = []; }
				get width() { return this.size[0]; }
				set width(width) { this.size[0] = width; this.marks = []; }
				get height() { return this.size[1]; }
				set height(height) { this.size[1] = height; this.marks = []; }
				getContext() { return this.context ??= new Context(this); }
				addEventListener(type, listener) { this.listeners[type] = listener; }
				captureStream() { return { getTracks: () => [] }; }
				after() {}
				remove() {}
				toBlob() { photos.push(this.marks); }
			}

			class Context {

				constructor(canvas) {
					this.canvas = canvas;
					this.state = { font: "10px sans-serif", textAlign: "start", textBaseline: "alphabetic", clip: null };
					this.stack = [];
					this.written = [];
					this.cards = [];
					["beginPath", "arc", "stroke", "fill", "fillRect"].forEach(name => { this[name] = nothing; });
				}

				get font() { return this.state.font; }
				set font(font) { this.state.font = font; }
				set textAlign(align) { this.state.textAlign = align; }
				set textBaseline(baseline) { this.state.textBaseline = baseline; }
				get size() { return parseFloat(this.state.font.replace("bold ", "")); }
				get bold() { return this.state.font.startsWith("bold "); }

				save() { this.stack.push({ ...this.state }); }
				restore() { this.state = this.stack.pop(); }
				rect(...box) { this.path = box; }
				clip() { this.state.clip = this.path; }
				roundRect(left, top) { this.cards.push({ left, top }); }
				measureText(text) { return { width: (WIDTHS[text] ?? text.length * .55) * this.size }; }

				// Le liseré déborde de la moitié de son trait et se confond avec le texte qu\'il cerne : une mention, une marque
				strokeText(text, x, y) { this.edge = { text, x, y, spread: this.lineWidth / 2 }; }

				fillText(text, x, y) {

					const { size } = this, { width } = this.measureText(text), { textAlign, textBaseline, clip } = this.state;
					const spread = (this.edge?.text === text && this.edge.x === x && this.edge.y === y) ? this.edge.spread : 0;
					const left = x - ((textAlign === "center") ? width / 2 : 0), base = y + ({ bottom: 0, middle: size / 2 }[textBaseline] ?? size / 4);

					this.edge = null;

					// Un texte écrit hors de ce que le contexte laisse peindre ne se voit pas
					if(clip === null || (base > clip[1] && base - size < clip[1] + clip[3])) {
						this.canvas.marks.push({ text, size, bold: this.bold, left, right: left + width, top: base - size, bottom: base, spread });
					}

					this.written.push(text);

				}

				clearRect(x, y, width, height) {
					this.canvas.marks = this.canvas.marks.filter(({ top, bottom }) => bottom <= y || top >= y + height);
				}

				// L\'image de la scène recouvre tout, celle de la frise s\'ajoute
				drawImage(source) { this.canvas.marks = (source.marks === undefined) ? [] : [...this.canvas.marks, ...source.marks]; }
				createImageData(width, height) { return { data: new Uint8ClampedArray(width * height * 4) }; }
				putImageData() { this.canvas.marks = []; }

			}

			const photos = [];

			// Les noms qu\'en donne `MapScene.bindTimeline()`, et leur largeur en gras dans la police de la page, rapportée à leur corps
			const WIDTHS = { janv: 2.14, "févr": 1.98, mars: 2.54, avr: 1.63, mai: 1.89, juin: 1.92, juil: 1.57, "août": 2.31, sept: 2.15, oct: 1.57, nov: 1.83, "déc": 1.74 };
			const MONTHS = Object.keys(WIDTHS);

			const node = (dataset = {}) => {
				const listeners = [], found = new Map();
				return {
					dataset, listeners, style: {}, textContent: "",
					classList: { add: nothing, remove: nothing, toggle: nothing, contains: () => false },
					addEventListener: (type, listener) => listeners.push(listener), removeEventListener: nothing, contains: () => false, focus: nothing, matches: () => false,
					click() { listeners.forEach(listener => listener()); },
					qs(selector) { return found.get(selector) ?? found.set(selector, node()).get(selector); }
				};
			};

			// La mention de la page, un texte et ses sources
			const credit = pieces => {

				const make = hidden => { const names = new Set(hidden ? ["hide"] : []); return { contains: name => names.has(name), toggle: (name, on) => { on ? names.add(name) : names.delete(name); } }; };
				const childNodes = pieces.map(({ text, source }) => (source === null) ? { textContent: text } : { textContent: text, source, classList: make(false) });

				return {
					childNodes, classList: make(true), get textContent() { return childNodes.map(({ textContent }) => textContent).join(""); },
					qs(selector, then) { const source = childNodes.find(({ source }) => selector === "[data-scene-attribution-source=\"" + source + "\"]"); if(source) then(source); }
				};

			};

			class MediaRecorder {
				static isTypeSupported() { return true; }
				constructor() { this.stream = { getTracks: () => [] }; this.listeners = {}; }
				addEventListener(type, listener) { this.listeners[type] = listener; }
				start() { timers.push(() => this.listeners.start()); }
				stop() {}
			}

			const document = Object.assign(node(), { body: node(), documentElement: node(), activeElement: node(), hidden: false, fullscreenElement: null, getElementById: () => null, createElement: tag => (tag === "canvas") ? new Canvas() : node() });

			const context = vm.createContext({
				console, document, MediaRecorder, window: { MediaRecorder, addEventListener: nothing },
				performance: { now: () => now }, setTimeout: callback => timers.push(callback), clearTimeout: nothing,
				getComputedStyle: () => ({ fontFamily: "sans-serif", fontSize: root + "px", getPropertyValue: () => "" }),
				SceneSwap: { swap: nothing }, Lime: { Alert: { hideStaticErrors: nothing } }
			});

			const files = ["base/scene/static/js/loader.js", "production/map/static/js/sceneRecord.js", "production/map/static/js/scene.js"];
			const { MapScene, MapSceneRecord } = vm.runInContext(files.map(file => readFileSync(directory + "/" + file, "utf8")).join("\n") + "\n;({ MapScene, MapSceneRecord })", context);

			const credits = marks => marks.map(({ text }) => text).filter(text => text.includes("IGN"));

			const open = (width, height, shown, markup = "full", settings = {}) => {

				root = settings.root ?? 13;

				const page = node(), save = node(), attribution = (markups[markup] === null) ? null : credit(markups[markup]);
				const nodes = { "[data-scene-attribution]": attribution, "[data-scene-photo-save]": save, "[data-scene-season]": node({ sceneSeason: "2026" }), "[data-scene-decor]": null };
				const container = { ...page, qs: (selector, then) => {
					const found = (selector in nodes) ? nodes[selector] : page.qs(selector);
					if(found !== null) then?.(found);
					return found;
				} };

				const gl = { drawingBufferWidth: width, drawingBufferHeight: height, isContextLost: () => false, readPixels: nothing };
				const canvas = { width, height, clientWidth: width / (settings.density ?? 1), getContext: () => gl, after: nothing };
				const months = { span: 364, list: MONTHS.map((label, month) => ({ label, day: month * 30.4 })) };

				let position = 0;

				const record = new MapSceneRecord(container, canvas, { set: nothing, restore: nothing }, months, "film", {
					rewind: nothing, play: nothing, stop: nothing, at: () => ({ position, month: Math.min(11, Math.floor(position * 12)) })
				});

				const scene = Object.assign(Object.create(MapScene.prototype), {
					container, record, geometry: { relief: null }, landscape: null, break: null, week: 24, texts: { photo: "{week}" }, disposables: [],
					renderer: { domElement: canvas, render: nothing, getContext: () => gl }, detail: { full: draw => draw() }
				});

				scene.bindPhoto({}, nothing, nothing);

				const show = ({ relief = false, landscape = false, rising = false }) => {
					scene.geometry = { relief: relief ? {} : null };
					scene.landscape = (landscape || rising) ? { laid: true, mounted: landscape, whole: true } : null;
					scene.attribute();
				};

				show(shown);

				return {
					record, show,
					keep() { photos.length = 0; save.click(); return photos[0]; },
					film() { record.start(); while(timers.length > 0) timers.shift()(); },
					image(index) { now = index * 1000 / 30; position = index / 1799; record.overlay.getContext().cards = []; record.frame(); return record.film.marks; },
					written: () => record.overlay.getContext().written.filter(text => text.includes("IGN")).length,
					card: () => record.overlay.getContext().cards[0]
				};

			};

			'.$scenario.'
		') ?? [];

	}

	/** La mention de l'écran, ses textes et la source de chacun, ou `NULL` quand la page n'en a pas. */
	private function getCredit(?array $relief, bool $landscape): ?array {

		$html = new SceneUi()->getTimeline(['relief' => $relief, 'landscape' => $landscape, 'season' => 2026], 24, 1, 53);
		$node = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR)->querySelector('[data-scene-attribution]');

		if($node === NULL) {
			return NULL;
		}

		return array_map(fn(\Dom\Node $child) => [
			'text' => $child->textContent,
			'source' => ($child instanceof \Dom\Element) ? $child->getAttribute('data-scene-attribution-source') : NULL
		], iterator_to_array($node->childNodes, FALSE));

	}

}

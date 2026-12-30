<?php
namespace map;

/**
 * Les couleurs du film de la saison (`static/js/sceneRecord.js`, `MapSceneRecord::frame()`), éprouvées sous node sur les fichiers servis.
 * Certains couples de navigateur et de pilote échangent le rouge et le bleu d'un canevas WebGL recopié par `drawImage()`.
 *
 * - sous un tel navigateur, chaque image du film garde les couleurs de la scène, la première comprise, et la frise reste par-dessus ;
 * - sous un navigateur juste, le rendu se lit une fois, à la première image, et chaque image suivante coûte les deux recopies d'avant ;
 * - une image trop grise ne dit rien : la lecture se refait à la seconde suivante, jusqu'à une image qui réponde ;
 * - chaque film se juge pour lui, dans son cadre ;
 * - ni une lecture que le navigateur refuse, ni un contexte WebGL perdu en plein film n'arrêtent les images de la scène, et le film retrouve
 *   ses couleurs quand le navigateur rend le contexte.
 *
 * Le canevas de la scène, ceux du film et l'enregistreur sont des doublures écrites dans le scénario : le canevas WebGL rend ses lignes de
 * bas en haut, efface son image après chaque affichage, et `drawImage()` y échange les couleurs quand le scénario le demande. Ce que
 * l'enregistreur encode ensuite se juge dans un navigateur.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=map file=SceneRecordColors
 */
class SceneRecordColorsTest extends \Test {

	const int NODE_TIMEOUT = 15;

	public function testAFilmKeepsTheColoursOfTheScene(): void {

		$result = $this->run('
			browser.reversed = true;

			// Le témoin : la doublure échange bien les couleurs d\'une recopie directe
			const { record, source } = open(8, 6);
			const direct = document.createElement("canvas");
			direct.width = 8;
			direct.height = 6;
			source.image = scenes.coloured(8, 6);
			direct.getContext("2d").drawImage(source, 0, 0, 8, 6);
			const swapped = [[...direct.pixels.slice(0, 4)], [...source.image.slice(0, 4)]];

			const kept = {};

			for(const [name, scene] of Object.entries(scenes)) {
				if(name !== "grey") {
					film(record);
					kept[name] = [0, .016, .5, 1.2, 40].map(second => show(record, source, scene(8, 6), second));
					record.cancel();
				}
			}

			browser.shift = 6;
			film(record);
			kept.shifted = [0, .016, 1.2].map(second => show(record, source, scenes.coloured(8, 6), second));

			emit({ swapped, kept });
		');

		$this->assertEquals([[40, 90, 200, 255], [200, 90, 40, 255]], $result['swapped'] ?? NULL, 'une recopie directe échange rouge et bleu');

		$this->assertEquals([
			'coloured' => [TRUE, TRUE, TRUE, TRUE, TRUE],
			'single' => [TRUE, TRUE, TRUE, TRUE, TRUE],
			'translucent' => [TRUE, TRUE, TRUE, TRUE, TRUE],
			'shifted' => [TRUE, TRUE, TRUE],
		], $result['kept'] ?? NULL, 'chaque image du film porte les couleurs de la scène et la frise, quel que soit le pixel qui le montre');

	}

	public function testASoundBrowserReadsTheSceneOnce(): void {

		$result = $this->run('
			const played = {};

			for(const [name, settings] of Object.entries({ sound: {}, shifted: { shift: 6 }, scrambledAsRed: { scrambled: 200 }, scrambledAsBlue: { scrambled: 65 } })) {

				Object.assign(browser, { reversed: false, shift: 0, scrambled: null }, settings);

				const { record, source } = open(8, 6);
				film(record);

				const images = [];

				for(let image = 0; image < 180; image++) {
					calls.length = 0;
					const kept = show(record, source, scenes.coloured(8, 6), image / 60);
					images.push([kept, [...calls]]);
				}

				const [first, ...next] = images;

				played[name] = {
					kept: images.filter(([kept]) => kept).length,
					first: first[1].filter(call => call === "readPixels").length,
					film: images.filter(([, made]) => made.includes("getImageData:film")).length,
					next: [...new Set(next.map(([, made]) => made.join(" ")))],
				};

			}

			emit(played);
		');

		// Le pixel jugé a 200 de rouge et 65 de bleu : chaque gris rendu par un navigateur qui brouille la lecture n'imite l'échange que sur une
		// des deux couleurs
		$browsers = [
			'sound' => 'un navigateur juste',
			'shifted' => 'un navigateur qui arrondit les couleurs',
			'scrambledAsRed' => 'un navigateur qui brouille la lecture des canevas, au gris du rouge jugé',
			'scrambledAsBlue' => 'un navigateur qui brouille la lecture des canevas, au gris du bleu jugé',
		];

		foreach($browsers as $browser => $label) {

			$played = $result[$browser] ?? [];

			$this->assertEquals(1, $played['first'] ?? NULL, $label.' : le rendu se lit une fois à la première image');
			$this->assertEquals(['drawImage:scene drawImage:overlay'], $played['next'] ?? NULL, $label.' : chaque image suivante fait les deux recopies, rien d\'autre');
			$this->assertEquals(0, $played['film'] ?? NULL, $label.' : le canevas du film ne se lit jamais');

		}

		$this->assertEquals([180, 180, 180], array_map(fn($browser) => $result[$browser]['kept'] ?? NULL, ['sound', 'scrambledAsRed', 'scrambledAsBlue']), 'chaque image garde les couleurs de la scène');

	}

	public function testAGreySceneIsReadAgainLater(): void {

		$result = $this->run('
			const played = {};

			for(const reversed of [false, true]) {

				browser.reversed = reversed;

				const { record, source } = open(8, 6);
				film(record);
				calls.length = 0;

				const grey = [0, .3, .9, 1.1, 1.9].map(second => show(record, source, scenes.grey(8, 6), second));
				const greyReads = calls.filter(call => call === "readPixels").length;

				calls.length = 0;
				const coloured = [2.1, 2.2, 3.1, 40].map(second => show(record, source, scenes.coloured(8, 6), second));

				played[reversed ? "reversed" : "sound"] = { grey, greyReads, coloured, writes: calls.filter(call => call === "putImageData").length, reads: calls.filter(call => call === "readPixels").length };

			}

			emit(played);
		');

		$sound = $result['sound'] ?? [];
		$reversed = $result['reversed'] ?? [];

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $reversed['coloured'] ?? NULL, 'la scène qui se colore garde ses couleurs sous un navigateur qui les échange');
		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $sound['coloured'] ?? NULL, 'et sous un navigateur juste');

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE, TRUE], $sound['grey'] ?? NULL, 'l\'image grise se filme telle quelle');
		$this->assertEquals([2, 2], [$sound['greyReads'] ?? NULL, $reversed['greyReads'] ?? NULL], 'une image grise se relit une fois par seconde, pas à chaque image');
		$this->assertEquals([1, 0], [$sound['reads'] ?? NULL, $sound['writes'] ?? NULL], 'sous un navigateur juste, la première image colorée répond et la recopie reste directe');

	}

	public function testEachFilmIsJudgedOnItsOwn(): void {

		$result = $this->run('
			const { record, source } = open(8, 6);

			// Le premier film se tourne sous un navigateur juste et va au bout, le suivant sous un navigateur qui échange les couleurs
			film(record);
			const before = show(record, source, scenes.coloured(8, 6), 0);
			record.end();
			browser.reversed = true;
			film(record);
			const after = show(record, source, scenes.coloured(8, 6), 0);

			// La scène change de taille en plein film : il s\'arrête avant toute lecture, et le suivant prend le cadre neuf
			calls.length = 0;
			source.resize(5, 9);
			show(record, source, scenes.coloured(5, 9), .5);
			const resized = { active: record.active, alerts: [...alerts], calls: [...calls] };

			film(record);
			const framed = [0, .5, 2].map(second => show(record, source, scenes.single(5, 9), second));

			emit({ before, after, resized, framed, size: [record.film.width, record.film.height] });
		');

		$this->assertTrue($result['before'] ?? FALSE, 'le premier film garde les couleurs');
		$this->assertTrue($result['after'] ?? FALSE, 'le second se juge à sa première image, pas sur ce que le premier a dit');

		$this->assertEquals(['active' => FALSE, 'alerts' => ['resizedError'], 'calls' => []], $result['resized'] ?? NULL, 'le cadre changé arrête le film et le dit, sans lire ni recopier l\'image');
		$this->assertEquals([5, 9], $result['size'] ?? NULL, 'le film suivant prend le cadre neuf');
		$this->assertEquals([TRUE, TRUE, TRUE], $result['framed'] ?? NULL, 'et s\'y juge au bon pixel');

	}

	public function testARefusedReadingLeavesTheSceneRunning(): void {

		$result = $this->run('
			const played = {};
			const seconds = [0, .016, .5, 1.2, 2.4, 40];

			// Le navigateur juste refuse la lecture du pixel, celui qui échange les couleurs manque de mémoire pour la recopie lente
			for(const [name, settings] of Object.entries({ reading: { refused: "getImageData" }, copying: { refused: "createImageData", reversed: true } })) {

				Object.assign(browser, { reversed: false, refused: null }, settings);

				const { record, source } = open(8, 6);
				film(record);
				calls.length = 0;

				const images = loop(record, source, seconds);

				played[name] = { images, active: record.active, reads: calls.filter(call => call === "readPixels").length };

			}

			emit(played);
		');

		$reading = $result['reading'] ?? [];
		$copying = $result['copying'] ?? [];

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE, TRUE, TRUE], $reading['images'] ?? NULL, 'une lecture refusée laisse venir chaque image, aux couleurs de la recopie directe');
		$this->assertEquals([TRUE, 1], [$reading['active'] ?? NULL, $reading['reads'] ?? NULL], 'le film continue, et la lecture refusée ne se refait pas');

		// Les couleurs restent échangées, faute de mieux : seule compte la venue de chaque image
		$this->assertEquals([FALSE, FALSE, FALSE, FALSE, FALSE, FALSE], $copying['images'] ?? NULL, 'une recopie lente impossible laisse venir chaque image');
		$this->assertEquals([TRUE, 2], [$copying['active'] ?? NULL, $copying['reads'] ?? NULL], 'le film continue, et la recopie impossible ne se retente pas');

	}

	public function testALostContextLeavesTheSceneRunning(): void {

		$result = $this->run('
			browser.reversed = true;

			const played = {};

			// Perdu en plein film, puis perdu dès la première image
			for(const [name, seconds] of Object.entries({ during: [0, .5, "perdue", "perdue", 2, 2.016, 40], first: ["perdue", "perdue", 1.2, 1.216, 40] })) {
				const { record, source } = open(8, 6);
				film(record);
				played[name] = loop(record, source, seconds);
			}

			emit(played);
		');

		$this->assertEquals([TRUE, TRUE, 'perdue', 'perdue', TRUE, TRUE, TRUE], $result['during'] ?? NULL, 'le film passe le contexte perdu et reprend ses couleurs dès la première image rendue');
		$this->assertEquals(['perdue', 'perdue', TRUE, TRUE, TRUE], $result['first'] ?? NULL, 'un contexte perdu dès la première image ne décide de rien');

	}

	/**
	 * Ce que rend `$scenario`, avec sous la main :
	 * - `browser`, ce que le navigateur fait des couleurs : les échanger, les décaler, rendre un gris à qui lit un canevas, refuser une
	 *   méthode, perdre le contexte WebGL ;
	 * - `scenes`, des images opaques sauf un pixel de `translucent`, de haut en bas : colorée, grise, grise sauf un pixel, colorée derrière
	 *   un pixel translucide ;
	 * - `open()`, une scène prête à filmer, et `film()`, le décompte passé et l'enregistreur parti ;
	 * - `show()`, une image rendue puis filmée à une seconde donnée, qui dit si le film en porte les couleurs, avec la frise ;
	 * - `loop()`, les images de `coloured` à ces secondes, comme three les demande : une exception est la dernière. « perdue » en est une où
	 *   le contexte manque ;
	 * - `calls`, ce que le film a demandé au navigateur, et `alerts`, les messages affichés.
	 */
	private function run(string $scenario): array {

		return $this->evalNode('
			const directory = '.json_encode(LIME_DIRECTORY).';
			const { readFileSync } = require("node:fs");
			const vm = require("node:vm");

			const emit = value => process.stdout.write(JSON.stringify(value));

			const browser = { reversed: false, shift: 0, scrambled: null, refused: null, lost: false };
			const calls = [];
			const alerts = [];
			const timers = [];
			let now = 0;

			// Les couleurs de la frise, posée sur le seul dernier pixel de l\'image
			const TIMELINE = [9, 8, 7, 255];

			const nothing = () => {};
			// Rien n\'y est montré : ces films n\'ont pas la mention de l\'IGN (SceneCredit)
			const classList = { add: nothing, remove: nothing, toggle: nothing, contains: () => true };

			// Un nœud de la page : chaque sélecteur y trouve toujours le même
			const element = () => {
				const found = new Map();
				return {
					classList, style: {}, dataset: { resizedError: "resizedError", hiddenError: "hiddenError", sceneSeason: "2026" },
					addEventListener: nothing, removeEventListener: nothing, contains: () => false, focus: nothing, click: nothing, append: nothing,
					qs(selector) { return found.get(selector) ?? found.set(selector, element()).get(selector); }
				};
			};

			// Un canevas 2D : ses pixels de haut en bas, multipliés par leur opacité
			class Canvas {
				constructor() { Object.assign(this, { classList, contains: () => false, focus: nothing, addEventListener: nothing, after: nothing, remove: nothing, size: [300, 150], name: "canvas" }); this.clear(); }
				get width() { return this.size[0]; }
				set width(width) { this.size[0] = width; this.clear(); }
				get height() { return this.size[1]; }
				set height(height) { this.size[1] = height; this.clear(); }
				clear() { this.pixels = new Uint8ClampedArray(this.size[0] * this.size[1] * 4); }
				getContext(type) { return (type === "2d") ? (this.context ??= new Context(this)) : null; }
				captureStream() { return { getTracks: () => [] }; }
				drawn(from) { return [...this.pixels.slice(from, from + 4)]; }
			}

			class Context {

				constructor(canvas) {
					this.canvas = canvas;
					["save", "restore", "beginPath", "rect", "clip", "roundRect", "stroke", "arc", "fillText", "fillRect"].forEach(name => { this[name] = nothing; });
				}

				measureText() { return { width: 1 }; }
				clearRect() { this.canvas.clear(); }
				fill() { this.canvas.pixels.set(TIMELINE, this.canvas.pixels.length - 4); }

				drawImage(source, ...at) {

					calls.push("drawImage:" + source.name);

					const [sx, sy, width, height, dx, dy] = (at.length === 8) ? at : [0, 0, at[2], at[3], at[0], at[1]];

					for(let y = 0; y < height; y++) {
						for(let x = 0; x < width; x++) {
							const from = ((sy + y) * source.width + sx + x) * 4;
							const to = ((dy + y) * this.canvas.width + dx + x) * 4;
							const [red, green, blue, alpha] = source.drawn(from);
							[red, green, blue, alpha].forEach((value, i) => { this.canvas.pixels[to + i] = value + this.canvas.pixels[to + i] * (1 - alpha / 255); });
						}
					}

				}

				// La norme refuse une image sans pixel, celle d\'un contexte perdu
				createImageData(width, height) {

					if(browser.refused === "createImageData") {
						throw new RangeError("Array buffer allocation failed");
					}

					if(width === 0 || height === 0) {
						throw new Error("IndexSizeError");
					}

					return { data: new Uint8ClampedArray(width * height * 4) };

				}

				getImageData(x, y, width, height) {

					calls.push("getImageData:" + this.canvas.name);

					if(browser.refused === "getImageData") {
						throw new Error("SecurityError");
					}

					const image = { data: new Uint8ClampedArray(width * height * 4) };

					for(let i = 0; i < image.data.length; i += 4) {
						const at = ((y + Math.floor(i / 4 / width)) * this.canvas.width + x + i / 4 % width) * 4;
						const alpha = this.canvas.pixels[at + 3];
						image.data.set((browser.scrambled !== null) ? [browser.scrambled, browser.scrambled, browser.scrambled, 255] : [0, 1, 2].map(j => (alpha === 0) ? 0 : this.canvas.pixels[at + j] * 255 / alpha).concat(alpha), i);
					}

					return image;

				}

				putImageData(image) {
					calls.push("putImageData");
					image.data.forEach((value, i) => { this.canvas.pixels[i] = (i % 4 === 3) ? value : value * image.data[i - i % 4 + 3] / 255; });
				}

			}

			// Le canevas du rendu, qui ne porte une image que le temps de sa tâche
			class Source extends Canvas {
				resize(width, height) { this.size = [width, height]; }
				get clientWidth() { return this.width; }
				getContext(type) { return (type === "webgl2") ? this.gl : null; }
				drawn(from) {
					const [red, green, blue, alpha] = this.image.slice(from, from + 4).map((value, i) => (i < 3) ? value + browser.shift : value);
					return browser.reversed ? [blue, green, red, alpha] : [red, green, blue, alpha];
				}
			}

			const pixel = (width, height, colour) => Array.from({ length: width * height }, (_, i) => colour(i % width, Math.floor(i / width))).flat();

			const scenes = {
				coloured: (width, height) => pixel(width, height, (x, y) => [200 - 8 * x, 90 + 10 * y, 40 + 5 * y, 255]),
				grey: (width, height) => pixel(width, height, (x, y) => [180 + x, 185, 188 + y, 255]),
				single: (width, height) => pixel(width, height, (x, y) => (x === width - 2 && y === 1) ? [60, 110, 170, 255] : [180, 185, 188, 255]),
				translucent: (width, height) => pixel(width, height, (x, y) => (x === 0 && y === height - 1) ? [100, 50, 20, 128] : [70, 90 + 10 * y, 160 + 5 * x, 255])
			};

			const document = Object.assign(element(), { body: element(), documentElement: element(), activeElement: element(), hidden: false, fullscreenElement: null, getElementById: () => null, createElement: tag => (tag === "canvas") ? new Canvas() : element() });

			class MediaRecorder {
				static isTypeSupported() { return true; }
				constructor(stream) { this.stream = stream; this.listeners = {}; }
				addEventListener(type, listener) { this.listeners[type] = listener; }
				start() { timers.push(() => this.listeners.start()); }
				stop() {}
			}

			const context = vm.createContext({
				console, document, MediaRecorder, window: { MediaRecorder },
				performance: { now: () => now },
				setTimeout: callback => timers.push(callback),
				clearTimeout: nothing,
				getComputedStyle: () => ({ fontFamily: "sans-serif", fontSize: "13px", getPropertyValue: () => "" }),
				MapScene: { PLAY_DAY: 100 },
				Lime: { Alert: { hideStaticErrors: nothing, showStaticError: message => alerts.push(message) } }
			});

			const files = ["base/scene/static/js/loader.js", "base/scene/static/js/swap.js", "production/map/static/js/sceneRecord.js"];
			const { MapSceneRecord } = vm.runInContext(files.map(file => readFileSync(directory + "/" + file, "utf8")).join("\n") + "\n;({ MapSceneRecord })", context);

			const open = (width, height) => {

				const source = new Source();
				source.name = "scene";
				source.resize(width, height);
				source.image = null;

				source.gl = {
					RGBA: 6408, UNSIGNED_BYTE: 5121,
					isContextLost() { return browser.lost; },
					get drawingBufferWidth() { return browser.lost ? 0 : source.width; },
					get drawingBufferHeight() { return browser.lost ? 0 : source.height; },
					readPixels(x, y, columns, rows, format, type, pixels) {
						calls.push("readPixels");
						if(browser.lost) {
							return;
						}
						for(let row = 0; row < rows; row++) {
							const from = ((source.height - 1 - y - row) * source.width + x) * 4;
							pixels.set(source.image.slice(from, from + columns * 4), row * columns * 4);
						}
					}
				};

				const months = { min: 1, span: 52, list: [{ week: 1, label: "Janvier" }, { week: 27, label: "Juillet" }] };
				const speed = { set: nothing, restore: nothing };
				const record = new MapSceneRecord(element(), source, speed, months, "film", { rewind: nothing, play: nothing, stop: nothing, at: () => ({ position: 0, month: 0 }) });
				record.film.name = "film";
				record.overlay.name = "overlay";

				return { record, source };

			};

			const film = record => {
				now = 0;
				record.start();
				while(timers.length > 0) {
					timers.shift()();
				}
			};

			const show = (record, source, image, second) => {

				now = second * 1000;
				source.image = image;
				record.frame();
				source.image = image.map(() => 0);

				const { pixels } = record.film;
				const last = image.length - 4;

				return image.every((value, i) => i >= last ? pixels[i] === TIMELINE[i - last] : (image[i - i % 4 + 3] < 255 || pixels[i] === value));

			};

			const loop = (record, source, seconds) => {

				const images = [];

				for(const second of seconds) {
					try {
						browser.lost = (second === "perdue");
						if(browser.lost) {
							show(record, source, scenes.coloured(8, 6).map(() => 0), now / 1000);
							images.push(second);
						} else {
							images.push(show(record, source, scenes.coloured(8, 6), second));
						}
					} catch(error) {
						return [...images, "scène figée, " + error.message];
					}
				}

				return images;

			};

			'.$scenario.'
		') ?? [];

	}

}

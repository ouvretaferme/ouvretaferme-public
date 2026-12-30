<?php
namespace media;

/**
 * Le champ de fichier factice sur lequel les scripts d'envoi tournent dans node, avec la règle du navigateur : un clic
 * joue les écouteurs posés sur `document`, puis le choix n'émet « change » que s'il diffère de ce que le champ porte
 * encore. Cette règle est supposée ici, elle se juge dans un navigateur. La requête et le recadrage sont remplacés par
 * des appels que le cas conclut.
 *
 * Un trait, pour les deux classes qui n'ont pas à hériter l'une de l'autre. Il vit hors d'un `.t.php`, que le lanceur
 * instancierait (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait MediaChooseFixture {

	/**
	 * `$gestures` joués dans l'ordre. Un nom de fichier qui finit par « ! » désigne un fichier illisible sous le nom qui
	 * précède. `$scripts` ajoute ceux d'un type que ce trait ne charge pas. `choose()` clique le champ puis choisit ;
	 * `answer(n)` rend la réponse réussie du n-ième envoi parti.
	 */
	private function play(string $gestures, array $scripts = []): array {

		$script = '
			const vm = require("vm");
			const fs = require("fs");

			const listeners = [];
			const alerts = [];
			const sent = [];
			const queries = [];
			const prefixes = [];
			const items = [];
			const left = [];
			let crops = 0;
			let input = null;

			const file = name => ({name: name.replace("!", ""), broken: name.endsWith("!"), type: "image/jpeg", size: 10});

			// Les seules formes de sélecteur qu\'un champ de fichier peut satisfaire : un nom de balise et des attributs
			const matches = (attributes, selector) => {
				const parts = selector.match(/^(input)?((?:\[[a-z-]+(?:="[^"]*")?\])*)$/);
				if(parts === null) {
					return false;
				}
				return [...parts[2].matchAll(/\[([a-z-]+)(?:="([^"]*)")?\]/g)].every(([, name, value]) => name in attributes && (value === undefined || attributes[name] === value));
			};

			const fileField = attributes => ({
				type: "file",
				files: [],
				dataset: {type: attributes["data-type"]},
				getAttribute: name => attributes[name] ?? null,
				matches: selector => matches(attributes, selector),
				// Vider la valeur vide la liste que le champ a déjà rendue, qui reste le même objet
				set value(value) { this.files.length = 0; }
			});

			const click = node => listeners.filter(listener => listener.type === "click" && node.matches(listener.selector)).forEach(listener => listener.callback.call(node, {preventDefault: () => {}}));

			// Le cadre d\'un message de la communauté : ses vignettes, et la tuile qui porte le champ
			const frame = {
				dataset: {max: "10"},
				closest: selector => selector === "form" ? form : null,
				qsa: selector => selector === "input[name=\"photos[]\"]" ? items.map(item => item.input) : [],
				qs: selector => {
					if(selector.endsWith("template")) {
						return {content: {firstElementChild: {cloneNode: () => {
							const item = {img: {}, input: {value: ""}, remove: () => items.splice(items.indexOf(item), 1)};
							item.qs = s => s === "img" ? item.img : item.input;
							return item;
						}}}};
					}
					if(selector === ".util-previews-add") {
						return {before: item => items.push(item)};
					}
					return null;
				}
			};

			const form = {querySelectorAll: selector => selector === ".forum-photos-field" ? [frame] : []};

			const makeField = (type, crop = "0") => {
				const field = fileField({"type": "file", "data-type": type, "data-crop": crop});
				field.firstParent = selector => selector === ".forum-photos-field" ? frame : null;
				field.closest = () => null;
				field.dispatchEvent = () => Media.input(field);
				frame.qs = (qs => selector => selector === "input[type=\"file\"]" ? field : qs(selector))(frame.qs);
				return field;
			};

			const progress = {innerHTML: "barre", insertAdjacentHTML: (position, html) => prefixes.push(html.match(/data-prefix="([^"]*)"/)[1])};

			const context = vm.createContext({
				document: {
					addEventListener: () => {},
					delegateEventListener: (type, selector, callback) => listeners.push({type: type, selector: selector, callback: callback}),
					body: {insertAdjacentHTML: () => {}},
					getElementById: () => ({qs: () => context.gallery})
				},
				window: {addEventListener: () => {}},
				qs: selector => selector === "#progress-media" ? progress : null,
				qsa: () => [],
				setTimeout: () => {},
				Promise: Promise,
				JSON: JSON,
				Image: class {
					set src(source) {
						this.width = this.height = this.naturalWidth = this.naturalHeight = 1000;
						setImmediate(() => source.broken ? this.onerror?.() : this.onload?.());
					}
				},
				URL: {createObjectURL: source => source},
				FileReader: class {
					readAsDataURL(source) { setImmediate(() => this.onload({target: {result: source}})); }
				},
				FormData: class {
					set(name, value) { this[name] = value; }
				},
				DataTransfer: class {
					files = [];
					items = {add: added => this.files.push(added)};
				},
				Event: class {},
				MainDrop: {leave: () => {}},
				ImageMessage: {imageUnreadable: "Illisible {name}"},
				ImageConf: {imagesRequiredSize: {}},
				Lime: {Alert: {showStaticError: message => alerts.push(message), getInlineErrors: errors => errors.map(([, message]) => message).join(" | ")}, Asset: {icon: () => ""}},
				Ajax: {
					HeldSubmit: {start: () => {}, settle: () => {}},
					Instruction: {getErrors: () => []},
					Navigation: class {
						url() { return this; }
						fetch() { return Promise.resolve({__panel: "panel-trial-photo-create"}); }
					},
					Query: class {
						url(url) { this.path = url; return this; }
						body(body) { this.data = body; return this; }
						xmlHttpRequest() { return this; }
						fetch() { return this; }
						then(ok) {
							if(this.path === "/media/:put") {
								sent.push(this.data.file.name);
								queries.push(ok);
							} else {
								setImmediate(() => ok({}));
							}
						}
					}
				}
			});

			// L\'échappement de `lime.js`, que le contexte ne charge pas, sans effet sur les noms des cas
			vm.runInContext("String.prototype.encode = function() { return this; };", context);

			for(const script of '.json_encode(array_map(fn(string $path) => LIME_DIRECTORY.$path, [
				'/base/media/static/js/upload.js',
				'/base/media/static/js/media.js',
				'/base/media/static/js/product-vignette.js',
				'/base/media/static/js/mediaHash.js',
				'/base/media/static/js/trialPhoto.js',
				'/production/trial/static/js/entry.js',
				...$scripts
			])).') {
				vm.runInContext(fs.readFileSync(script, "utf8"), context);
			}

			vm.runInContext(`
				ImageLoader.update = () => {};
				ImageLoader.remove = () => {};
				ImageCrop.closePanel = () => {};
				ImageStorage.newProgressCount = () => {};
				ImageStorage.incrementProgressCurrent = () => {};
				ImageStorage.killProgress = () => {};
			`, context);

			vm.runInContext("ImageCrop", context).call = () => crops++;

			const Media = vm.runInContext("Media", context);

			// La règle du panneau est celle du cadriciel, tirée de `lime.js`
			const lime = fs.readFileSync('.json_encode(LIME_DIRECTORY.'/framework/util/static/js/lime.js').', "utf8");
			const panels = vm.runInContext("(class {"+ lime.match(/static hasInput\(panel\) \{[\s\S]*?\n\t\};/)[0] +"})", context);
			const hasInput = field => panels.hasInput({querySelectorAll: selector => selector.startsWith("input") ? [field] : []});

			// Les lectures s\'enchaînent par des promesses et des événements : chaque geste attend qu\'ils soient retombés
			const settle = async () => {
				for(let turn = 0; turn < 10; turn++) {
					await new Promise(resolve => setImmediate(resolve));
				}
			};

			const step = async callback => { callback(); await settle(); };

			const choose = (field, names) => step(() => {
				click(field);
				const chosen = names.map(file);
				// Le même choix que celui que le champ porte n\'émet pas « change ». Le contenu d\'un fichier ne compte pas.
				if(chosen.map(one => one.name).join() !== field.files.map(one => one.name).join()) {
					field.files = chosen;
					Media.input(field);
				}
			});
			const answer = n => step(() => queries[n]({media: {hash: "h"+ n, urls: {m: "/m/"+ n}}}));
			const removeFirst = () => step(() => {
				const cross = {firstParent: selector => selector === ".forum-photos-field" ? frame : items[0]};
				listeners.find(listener => listener.selector === ".forum-photos-field .util-previews-item > .util-previews-remove").callback.call(cross, {preventDefault: () => {}});
			});
			const dropOnGallery = (field, name) => step(() => {
				context.gallery = field;
				vm.runInContext("TrialPhotoDrop", context).open({dataset: {}, getAttribute: () => "/trial/photo:create"}, [file(name)]);
			});

			(async () => {

				'.$gestures.'

				process.stdout.write(JSON.stringify({
					alerts: alerts,
					sent: sent,
					prefixes: prefixes,
					photos: items.map(item => item.input.value),
					crops: crops,
					input: input,
					left: left
				}));

			})();
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve le choix répété d\'un même fichier') + ['alerts' => [], 'sent' => [], 'prefixes' => [], 'photos' => [], 'crops' => NULL, 'input' => NULL, 'left' => []];

	}

}
?>

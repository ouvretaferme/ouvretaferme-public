<?php
namespace util;

/**
 * Un écran joué sous node : le HTML et les réponses que rend l'interface, `ajax.js` et les scripts de l'écran tels que
 * livrés, avec une horloge et un réseau que le test tient. On y tape, on y coche, et chaque requête partie attend que le
 * test lui réponde, dans l'ordre qu'il choisit.
 *
 * Le document est réduit à ce que lisent ces scripts : une méthode ou un sélecteur qu'il ne connait pas lève, au lieu de ne
 * rien faire. Il n'a ni style, ni mise en page, ni focus, qui se jugent dans Chrome.
 *
 * Un trait, pour les tests qui n'ont pas le même parent. Il vit hors d'un `.t.php`, que le lanceur instancierait
 * (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait ScreenNodeFixture {

	/** Ce que ces scripts lisent de `lime.js`, dont le reste attend un navigateur entier. */
	private const LIME = [
		'function qs(',
		'Node.prototype.qs = ',
		'function qsa(',
		'Node.prototype.qsa = ',
		'Node.prototype.ref = ',
		'Element.prototype.firstParent = ',
		'Element.prototype.hide = ',
		'Element.prototype.removeHide = ',
		'Element.prototype.toggleSwitch = ',
		'Element.prototype.post = ',
		'Element.prototype.form = ',
		'function isUnderEditable(',
		'NodeList.prototype.filter = ',
		'String.prototype.encode = ',
		'String.prototype.replaceArgument = ',
		'String.prototype.setArgument = ',
		'Node.prototype.delegateEventListener = ',
		'function money(',
		'function round(',
		'function calculateExcludingFromIncluding(',
		'function calculateVatFromIncluding(',
		'function formatNumber(',
		'function parseBool(',
	];

	/**
	 * Joue `$scenario`, le corps d'une fonction asynchrone, et rend ce qu'il rend. Une erreur qu'aucun script ne rattrape
	 * arrête le test.
	 *
	 * - `open(screens.<nom>)` remplace l'écran ouvert, comme une navigation, et `get(<sélecteur>)` rend un nœud, qui doit
	 *   exister.
	 * - `type(<nœud>, <valeur>)` saisit, `leave(<nœud>)` quitte le champ, `choose(<nœud>, <valeur>)` prend une option d'une
	 *   liste, `click(<nœud>)` clique ou coche : l'attribut `on…` et les écouteurs courent, et un champ fermé refuse le geste.
	 * - `await wait(<ms>)` avance l'horloge.
	 * - `requests` garde les requêtes parties, avec leur `url` et leur `body`. `await answer(<rang>, answers.<nom>)` répond à
	 *   l'une d'elles, `await cut(<rang>)` lui coupe le réseau.
	 *
	 * @param string[] $files Les scripts de l'écran, depuis la racine du dépôt
	 * @param string[] $screens Le HTML des écrans, par nom
	 * @param array[] $answers Les réponses que rend `getScreenAnswer()`, par nom
	 */
	protected function playScreen(array $files, array $screens, array $answers, string $scenario): ?array {

		$sources = [$this->getLimeSource()];

		foreach(['framework/util/static/js/number.js', 'framework/util/static/js/ajax.js', ...$files] as $file) {
			$sources[] = ['file' => $file, 'code' => file_get_contents(LIME_DIRECTORY.'/'.$file)];
		}

		return $this->evalNode('
			const sources = '.json_encode($sources).';
			const screens = '.json_encode($screens).';
			const answers = '.json_encode($answers).';
			const parsed = '.json_encode($this->getParsed([$screens, $answers])).';
			'.self::SCREEN.'
			play(async () => { '.$scenario.' });
		');

	}

	/** La réponse que la vue `$name` de `$request` rend sur `$data`, sans les ressources qu'elle charge. */
	protected function getScreenAnswer(string $request, string $name, array $data): array {

		$view = $this->getView($request, $name);
		$callback = new \ReflectionProperty(\View::class, 'callback')->getValue($view);

		return $this->getAnswer(fn(\AjaxTemplate $t) => $callback->call($view, (object)$data, $t));

	}

	/** Celle que `$write` compose, là où la vue demande plus de données que le test n'en lit. */
	protected function getAnswer(\Closure $write): array {

		$template = new \AjaxTemplate();

		$write($template);

		return $template->pushInstructions()->getOutput();

	}

	private function getLimeSource(): array {

		$file = 'framework/util/static/js/lime.js';
		$source = file_get_contents(LIME_DIRECTORY.'/'.$file);

		$code = '';

		foreach(self::LIME as $head) {
			$found = preg_match('/^'.preg_quote($head, '/').'.*?^\}/ms', $source, $matches);
			$this->assertDecorPresent($found === 1, $file.' déclare '.$head);
			$code .= ($matches[0] ?? '').";\n";
		}

		return ['file' => $file, 'code' => $code];

	}

	/** Les nœuds de chaque HTML que portent `$values`, que node ne sait pas lire. */
	private function getParsed(array $values): array {

		$parsed = [];

		array_walk_recursive($values, function(mixed $value) use(&$parsed) {
			if(is_string($value) and preg_match('/[<&]/', $value) === 1) {
				$parsed[$value] = $this->getNodes($value);
			}
		});

		return $parsed;

	}

	/** Un texte tel quel, un élément par son nom, ses attributs et ses nœuds. */
	private function getNodes(string $html): array {

		// Un navigateur ne lit des lignes de table que dans une table
		$parent = \Dom\HTMLDocument::createEmpty()->createElement(str_starts_with($html, '<tr') ? 'tbody' : 'div');
		$parent->innerHTML = $html;

		return $this->extractNodes($parent);

	}

	private function extractNodes(\Dom\Element $parent): array {

		$nodes = [];

		foreach($parent->childNodes as $node) {

			if($node instanceof \Dom\Text) {
				$nodes[] = $node->data;
			} else if($node instanceof \Dom\Element) {

				$attributes = [];

				foreach($node->attributes as $attribute) {
					$attributes[$attribute->name] = $attribute->value;
				}

				// Le contenu d'un modèle n'est pas parmi ses enfants
				$nodes[] = [$node->localName, (object)$attributes, ($node->localName === 'template') ? $this->getNodes($node->innerHTML) : $this->extractNodes($node)];

			}

		}

		return $nodes;

	}

	private const SCREEN = <<<'JS'

		const vm = require("vm");

		// Le document

		// Sans les méthodes d'un tableau, comme dans un navigateur
		class HTMLCollection {

			constructor(nodes) {
				Object.assign(this, nodes, {length: nodes.length});
			}

			*[Symbol.iterator]() {
				for(let i = 0; i < this.length; i++) {
					yield this[i];
				}
			}

		}

		class NodeList extends HTMLCollection {

			forEach(callback) {
				[...this].forEach(callback);
			}

		}

		class Node {

			parentNode = null;
			nodes = [];
			listeners = [];

			get isConnected() { return document.contains(this); }

			contains(node) {
				return (node === this || (node?.parentNode instanceof Node && this.contains(node.parentNode)));
			}

			getElements() {
				return this.nodes.filter(node => node instanceof Element);
			}

			getDescendants() {
				return this.getElements().flatMap(node => [node, ...node.getDescendants()]);
			}

			getSiblings(offset) {
				return this.parentNode.nodes.slice(this.parentNode.nodes.indexOf(this) + offset);
			}

			querySelectorAll(selector) {
				return new NodeList(this.getDescendants().filter(node => node.matches(String(selector), this)));
			}

			querySelector(selector) {
				return this.querySelectorAll(selector)[0] ?? null;
			}

			// Devant le premier nœud de `following` que ce geste ne déplace pas lui-même, sinon en dernier
			insert(nodes, following = []) {

				const next = following.find(node => nodes.includes(node) === false);

				nodes
					.flatMap(node => (node instanceof DocumentFragment) ? node.nodes : [(typeof node === "string") ? new Text(node) : node])
					.forEach(node => {
						node.remove();
						this.nodes.splice(next === undefined ? this.nodes.length : this.nodes.indexOf(next), 0, node);
						node.parentNode = this;
					});

			}

			append(...nodes) { this.insert(nodes); }
			appendChild(node) { this.append(node); return node; }
			prepend(...nodes) { this.insert(nodes, this.nodes); }
			before(...nodes) { this.parentNode.insert(nodes, this.getSiblings(0)); }
			after(...nodes) { this.parentNode.insert(nodes, this.getSiblings(1)); }

			remove() {
				if(this.parentNode !== null) {
					this.parentNode.nodes = this.parentNode.nodes.filter(node => node !== this);
					this.parentNode = null;
				}
			}

			replaceWith(...nodes) {
				this.before(...nodes);
				this.remove();
			}

			replaceChildren(...nodes) {
				this.nodes.forEach(node => node.remove());
				this.append(...nodes);
			}

			addEventListener(type, callback, options) {
				this.listeners.push({type: type, callback: callback, capture: (options === true || options?.capture === true)});
			}

			removeEventListener(type, callback) {
				this.listeners = this.listeners.filter(listener => listener.type !== type || listener.callback !== callback);
			}

			listen(event, capture) {
				this.listeners
					.filter(listener => listener.type === event.type && listener.capture === capture)
					.forEach(listener => listener.callback.call(this, event));
			}

			// De la fenêtre vers la cible, puis en remontant
			dispatchEvent(event) {

				const path = [this];

				while(path.at(-1).parentNode !== null) {
					path.push(path.at(-1).parentNode);
				}

				if(this.isConnected) {
					path.push(window);
				}

				event.target = this;

				[
					...path.toReversed().map(node => [node, true]),
					...(event.bubbles ? path : [this]).map(node => [node, false])
				].forEach(([node, capture]) => node.listen(event, capture));

			}

		}

		class Text extends Node {

			constructor(text) {
				super();
				this.textContent = text;
			}

			cloneNode() { return new Text(this.textContent); }

		}

		class DocumentFragment extends Node {

			constructor(nodes) {
				super();
				this.append(...nodes);
			}

			cloneNode() { return new DocumentFragment(this.nodes.map(node => node.cloneNode())); }

		}

		class Element extends Node {

			style = {};

			constructor(tag, attributes = {}, nodes = []) {

				super();

				this.tagName = tag.toUpperCase();
				this.values = attributes;

				if(this.tagName === "TEMPLATE") {
					this.content = new DocumentFragment(nodes);
				} else {
					this.append(...nodes);
				}

				this.checked = this.hasAttribute("checked");
				this.value = {
					TEXTAREA: () => this.textContent,
					SELECT: () => (this.querySelector("option[selected]") ?? this.querySelector("option"))?.getAttribute("value")
				}[this.tagName]?.() ?? this.getAttribute("value");

			}

			// Un champ rend toujours un texte, même quand un script y pose un nombre
			get value() { return this.text; }
			set value(value) { this.text = String(value ?? ""); }

			// Cocher un choix décoche les autres du même nom, par un script aussi : ceux de son formulaire, ou ceux de la page qui
			// n'en ont pas
			get checked() { return this.isChecked; }
			set checked(checked) {

				if(checked && this.type === "radio") {

					const form = this.closest("form");
					let root = this;

					while(root.parentNode !== null) {
						root = root.parentNode;
					}

					root.querySelectorAll("[type=\"radio\"][name=\""+ this.name +"\"]").forEach(other => {
						if(other.closest("form") === form) {
							other.isChecked = false;
						}
					});

				}

				this.isChecked = Boolean(checked);

			}

			getAttribute(name) { return this.values[name] ?? null; }

			setAttribute(name, value) {

				this.values[name] = String(value);

				// La valeur d'un champ caché est son attribut
				if(name === "value" && this.type === "hidden") {
					this.value = value;
				}

			}

			hasAttribute(name) { return (name in this.values); }
			removeAttribute(name) { delete this.values[name]; }

			toggleAttribute(name, force = (this.hasAttribute(name) === false)) {
				force ? this.setAttribute(name, "") : this.removeAttribute(name);
			}

			get attributes() {
				const attributes = Object.entries(this.values).map(([name, value]) => ({name: name, value: value}));
				return {length: attributes.length, item: i => attributes[i]};
			}

			get dataset() {

				const getName = property => "data-"+ property.replace(/[A-Z]/g, letter => "-"+ letter.toLowerCase());

				return new Proxy({}, {
					get: (target, property) => this.values[getName(property)],
					set: (target, property, value) => { this.setAttribute(getName(property), value); return true; },
					deleteProperty: (target, property) => { this.removeAttribute(getName(property)); return true; }
				});

			}

			get classList() {

				const names = new Set(this.className.split(" ").filter(name => name !== ""));

				const toggle = (name, force = names.has(name) === false) => {
					names[force ? "add" : "delete"](name);
					this.className = [...names].join(" ");
					return force;
				};

				return {
					contains: name => names.has(name),
					add: (...added) => added.forEach(name => toggle(name, true)),
					remove: (...removed) => removed.forEach(name => toggle(name, false)),
					toggle: toggle
				};

			}

			get parentElement() { return (this.parentNode instanceof Element) ? this.parentNode : null; }
			get nextElementSibling() { return this.getSiblings(1).find(node => node instanceof Element) ?? null; }
			get childElementCount() { return this.getElements().length; }
			get tBodies() { return new HTMLCollection(this.getElements().filter(node => node.tagName === "TBODY")); }
			get rows() { return new HTMLCollection([...this.querySelectorAll("tr")]); }

			get textContent() { return this.nodes.map(node => node.textContent).join(""); }
			set textContent(text) { this.replaceChildren(String(text)); }

			set innerHTML(html) { this.replaceChildren(...build(html)); }

			focus() {}

			cloneNode() {
				return new this.constructor(this.tagName, {...this.values}, (this.content ?? this).nodes.map(node => node.cloneNode()));
			}

			insertAdjacentElement(position, ...nodes) {
				this[{beforebegin: "before", afterbegin: "prepend", beforeend: "append", afterend: "after"}[position]](...nodes);
			}

			matches(selector, scope = this) {
				return split(selector, ",").some(chain => follows(this, split(chain, " "), scope));
			}

			closest(selector) {

				for(let node = this; node instanceof Element; node = node.parentNode) {
					if(node.matches(selector)) {
						return node;
					}
				}

				return null;

			}

			// L'attribut `on…` d'un élément court avant ses écouteurs
			listen(event, capture) {

				if(capture === false && this.hasAttribute("on"+ event.type)) {
					run(this, this.getAttribute("on"+ event.type), event);
				}

				super.listen(event, capture);

			}

			// Ce que `lime.js` fait du HTML d'une réponse

			renderInner(html) {
				this.innerHTML = html;
				this.getElements().forEach(render);
			}

			renderOuter(html) {
				const node = buildOne(html);
				this.replaceWith(node);
				render(node);
				return node;
			}

			renderAdjacentHTML(position, html) {
				const nodes = build(html);
				this.insertAdjacentElement(position, ...nodes);
				nodes.filter(node => node instanceof Element).forEach(render);
			}

		}

		// Un champ connait son formulaire, là où `lime.js` donne une méthode du même nom aux autres éléments
		class Field extends Element {
			get form() { return this.closest("form"); }
		}

		class Select extends Field {
			get options() { return new HTMLCollection([...this.querySelectorAll("option")]); }
			get selectedIndex() { return [...this.options].findIndex(option => option.getAttribute("value") === this.value); }
		}

		class HTMLFormElement extends Element {

			// Par rang et par nom
			get elements() {
				const fields = [...this.querySelectorAll("input, select, textarea, button, fieldset")];
				const namedItem = name => fields.find(field => field.name === name) ?? null;
				return Object.assign(new HTMLCollection(fields), {namedItem: namedItem}, Object.fromEntries(fields.toReversed().map(field => [field.name, field])));
			}

		}

		Object.entries({id: "id", name: "name", type: "type", className: "class", defaultValue: "value"}).forEach(([property, name]) => Object.defineProperty(Element.prototype, property, {
			get() { return this.getAttribute(name) ?? ""; },
			set(value) { this.setAttribute(name, value); }
		}));

		Object.entries({disabled: "disabled", hidden: "hidden", readOnly: "readonly", defaultChecked: "checked"}).forEach(([property, name]) => Object.defineProperty(Element.prototype, property, {
			get() { return this.hasAttribute(name); },
			set(value) { this.toggleAttribute(name, Boolean(value)); }
		}));

		const TAGS = {form: HTMLFormElement, input: Field, select: Select, textarea: Field, button: Field};

		class CustomEvent {

			constructor(type, options = {}) {
				Object.assign(this, options, {type: type});
			}

		}

		// PHP a lu le HTML des écrans et des réponses. De celui qu'un script écrit, seuls se lisent le texte et les champs sans
		// contenu.
		const build = html => create(parsed[html] ?? String(html).split(/(<input [^>]*>)/).filter(part => part !== "").map(part => {

			const field = part.match(/^<input ([^>]*)>$/)?.[1];

			if(/[<&]/.test(field ?? part)) {
				throw new Error("Un script écrit du HTML, que seul PHP sait lire ici : "+ html);
			}

			return (field === undefined) ? part : ["input", Object.fromEntries([...field.matchAll(/([\w-]+)(?:="([^"]*)")?/g)].map(([, name, value = ""]) => [name, value])), []];

		}));

		const create = nodes => nodes.map(node => {

			if(typeof node === "string") {
				return new Text(node);
			}

			const [tag, attributes, children] = node;

			return new (TAGS[tag] ?? Element)(tag, {...attributes}, create(children));

		});

		const buildOne = html => {

			const nodes = build(html);

			if(nodes.length !== 1 || nodes[0] instanceof Text) {
				throw new Error("Une réponse remplace un élément par un seul autre, elle rend "+ html);
			}

			return nodes[0];

		};

		const render = node => [node, ...node.getDescendants()]
			.filter(one => one.hasAttribute("onrender"))
			.forEach(one => run(one, one.getAttribute("onrender")));

		// Les sélecteurs

		// Ce que `separator` sépare dans `selector`, hors des guillemets, des crochets et des parenthèses
		const split = (selector, separator) => {

			const parts = [""];
			let depth = 0;
			let quote = null;

			for(const letter of selector) {

				if(quote !== null) {
					quote = (letter === quote) ? null : quote;
				} else if("\"'".includes(letter)) {
					quote = letter;
				} else if("[(".includes(letter)) {
					depth++;
				} else if("])".includes(letter)) {
					depth--;
				}

				if(letter === separator && depth === 0 && quote === null) {
					parts.push("");
				} else {
					parts[parts.length - 1] += letter;
				}

			}

			return parts.map(part => part.trim()).filter(part => part !== "");

		};

		// Le dernier maillon juge le nœud, ceux d'avant son parent (`>`) ou l'un de ses ancêtres
		const follows = (node, chain, scope) => {

			if(isSimple(node, chain.at(-1), scope) === false) {
				return false;
			}

			if(chain.length === 1) {
				return true;
			}

			if(chain.at(-2) === ">") {
				return (node.parentNode instanceof Element && follows(node.parentNode, chain.slice(0, -2), scope));
			}

			for(let parent = node.parentNode; parent instanceof Element; parent = parent.parentNode) {
				if(follows(parent, chain.slice(0, -1), scope)) {
					return true;
				}
			}

			return false;

		};

		const FORMS = [
			[/^[a-z][a-z0-9]*/i, (node, [tag]) => node.tagName === tag.toUpperCase()],
			[/^#([\w-]+)/, (node, [, id]) => node.id === id],
			[/^\.([\w-]+)/, (node, [, name]) => node.classList.contains(name)],
			[/^\[([\w-]+)\]/, (node, [, name]) => node.hasAttribute(name)],
			[/^\[([\w-]+)([~^$*]?)=(["']?)(.*?)\3\]/, (node, [, name, operator, , expected]) => {

				const value = node.getAttribute(name);

				return (value !== null && {
					"": () => value === expected,
					"~": () => value.split(" ").includes(expected),
					"^": () => value.startsWith(expected),
					"$": () => value.endsWith(expected),
					"*": () => value.includes(expected)
				}[operator]());

			}],
			[/^:(not|is)\(((?:[^()]|\([^()]*\))*)\)/, (node, [, name, list], scope) => node.matches(list, scope) === (name === "is")],
			[/^:scope/, (node, match, scope) => node === scope],
			[/^:first-child/, node => node.parentNode.getElements()[0] === node],
			[/^:checked/, node => node.checked],
			[/^:disabled/, node => node.disabled || node.closest("fieldset[disabled]") !== null]
		];

		const isSimple = (node, selector, scope) => {

			const tests = [];

			for(let rest = selector; rest !== "";) {

				const [pattern, test] = FORMS.find(([form]) => form.test(rest)) ?? [];

				if(pattern === undefined) {
					throw new Error("Sélecteur que ScreenNodeFixture ne lit pas : "+ selector);
				}

				const match = rest.match(pattern);

				tests.push(() => test(node, match, scope));
				rest = rest.slice(match[0].length);

			}

			return tests.every(test => test());

		};

		// L'horloge et le réseau

		let now = 1766400000000;
		let timers = [];

		const clearTimer = cleared => { timers = timers.filter(timer => timer !== cleared); };

		// Laisse courir les promesses que le geste précédent a tenues
		const settle = () => new Promise(resolve => setImmediate(resolve));

		const wait = async delay => {

			const end = now + delay;

			for(;;) {

				await settle();

				const [timer] = timers.filter(({at}) => at <= end).sort((a, b) => a.at - b.at);

				if(timer === undefined) {
					break;
				}

				clearTimer(timer);
				now = timer.at;
				timer.callback();

			}

			now = end;

		};

		const requests = [];

		const fetch = (url, {body}) => {

			const {promise, resolve, reject} = Promise.withResolvers();

			requests.push({url: url, body: body, resolve: resolve, reject: reject});

			return promise;

		};

		const getRequest = i => requests[i] ?? (() => { throw new Error("La requête "+ i +" n'est pas partie"); })();

		const answer = (i, json) => {
			getRequest(i).resolve({ok: true, status: 200, headers: new Headers(), text: async () => JSON.stringify(json)});
			return settle();
		};

		const cut = i => {
			getRequest(i).reject(new TypeError("Failed to fetch"));
			return settle();
		};

		// Les scripts

		const window = new Node();
		const document = new Node();

		document.body = new Element("body");
		document.append(document.body);
		document.getElementById = id => document.querySelector("[id=\""+ id +"\"]");
		document.createElement = tag => create([[tag, {}, []]])[0];

		window.location = document.location = new URL("https://www.dev/");

		// Un écran d'ordinateur, qui garde sa taille
		window.matchMedia = query => ({matches: (query === "(min-width: 768px)"), addEventListener: () => {}});

		const context = vm.createContext({
			window, document, location: window.location,
			Node, NodeList, Element, HTMLFormElement, CustomEvent, Event: CustomEvent, fetch, Headers, URL, URLSearchParams,
			// Ce qu'un navigateur enverrait du formulaire à cet instant
			FormData: class extends FormData {
				constructor(form) {

					super();

					form?.querySelectorAll("input, select, textarea")
						.filter("[name]:not(:disabled)")
						.filter(field => ["checkbox", "radio"].includes(field.type) === false || field.checked)
						.forEach(field => this.append(field.name, field.value));

				}
			},
			Date: class extends Date {
				constructor(...values) { super(...(values.length > 0 ? values : [now])); }
				static now() { return now; }
			},
			setTimeout: (callback, delay = 0) => {
				const timer = {at: now + delay, callback: callback};
				timers.push(timer);
				return timer;
			},
			clearTimeout: clearTimer,
			// Rien ne change de taille sans mise en page, et ce qu'un script redessine sans événement ne se signale pas
			ResizeObserver: class { observe() {} },
			MutationObserver: class { observe() {} },
			Lime: {
				// D'un refus, la seule marque que prend son contexte, le reste demandant une mise en page
				Alert: {hideErrors: () => {}, showErrors: context => context.classList.add("form-error")},
				Asset: {icon: () => ""},
				// Un menu reste fermé, sa place demandant une mise en page
				Dropdown: {isOpen: () => false, open: () => {}, close: () => {}, purge: () => {}},
				Escape: {closers: [], register: () => {}},
				// Chaque écran ouvert a son entrée d'historique
				History: {replaceState: () => {}, get currentTimestamp() { return opened; }},
				getZIndex: () => 1
			}
		});

		const run = (node, code, event) => vm.runInContext("(function(event) { "+ code +" })", context).call(node, event);

		sources.forEach(({file, code}) => vm.runInContext(code, context, {filename: file}));

		// Les gestes

		const get = selector => document.querySelector(selector) ?? (() => { throw new Error("Rien à l'écran pour "+ selector); })();

		let opened = 0;

		const open = html => {
			opened++;
			document.body.renderInner(html);
			document.dispatchEvent(new CustomEvent("navigation.wakeup"));
		};

		const emit = (node, type) => {

			if(node.isConnected === false || node.matches(":disabled") || node.readOnly) {
				throw new Error("Le champ "+ node.name +" a quitté l'écran ou y est fermé");
			}

			node.dispatchEvent(new CustomEvent(type, {bubbles: true}));

		};

		// Une date change à chaque date entière qu'on y tape, un autre champ quand on le quitte (`leave()`)
		const type = (node, value) => {

			node.value = value;
			emit(node, "input");

			if(node.type === "date") {
				emit(node, "change");
			}

			emit(node, "keyup");

		};

		const leave = node => emit(node, "change");

		const choose = (node, value) => {

			node.value = [...node.querySelectorAll("option")].find(option => option.getAttribute("value") === value).getAttribute("value");
			emit(node, "input");
			emit(node, "change");

		};

		const click = node => {

			const isBox = ["checkbox", "radio"].includes(node.type);

			if(node.type === "radio") {
				node.checked = true;
			} else if(isBox) {
				node.checked = (node.checked === false);
			}

			emit(node, "click");

			if(isBox) {
				emit(node, "input");
				emit(node, "change");
			}

		};

		const fail = error => {
			process.stderr.write(String(error?.stack ?? error));
			process.exit(1);
		};

		// Une coupure laisse une promesse rejetée sans pile, qu'un navigateur écrit dans sa console sans rien arrêter
		process.on("unhandledRejection", error => {
			if(error?.stack !== undefined) {
				fail(error);
			}
		});

		const play = scenario => scenario().then(result => process.stdout.write(JSON.stringify(result)), fail);

		JS;

}
?>

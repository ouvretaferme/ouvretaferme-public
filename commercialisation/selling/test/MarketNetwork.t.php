<?php
namespace selling;

/**
 * Un geste de la caisse en ligne resté sans réponse se dit sur l'écran (`SellingMarketNetwork`) : le serveur a pu écrire
 * une vente que la page ne montre pas, et le vendeur recommencerait. Les gestes du cadre `#market-content` partent donc
 * par sa requête, et leurs envois au délai que le cadre porte, y compris ceux d'une liste ouverte, que le cadriciel
 * déplace hors du cadre. Un geste pris ailleurs, la caisse sur l'appareil et un refus du serveur gardent leur chaine.
 *
 * Les scripts du produit se jouent sous node, l'envoi et la liste déroulante du cadriciel compris, sur quelques nœuds
 * qui tiennent lieu de page. Le serveur est simulé, et l'horloge ne tourne pas : un cas dit lui-même quand le délai de
 * sa requête est passé. Sans base.
 *
 * Lancement : dev/test package=selling file=MarketNetwork
 */
class MarketNetworkTest extends \Test {

	const NETWORK = LIME_DIRECTORY.'/commercialisation/selling/static/js/market.js';
	const QUEUE = LIME_DIRECTORY.'/commercialisation/selling/static/js/marketDeviceQueue.js';
	const AJAX = LIME_DIRECTORY.'/framework/util/static/js/ajax.js';
	const FORM = LIME_DIRECTORY.'/framework/util/static/js/form.js';
	const LIME = LIME_DIRECTORY.'/framework/util/static/js/lime.js';

	const UNANSWERED = 'La caisse n\'a pas eu de réponse';
	const FAILURE = 'Erreur du cadriciel';

	public function testLinkWithoutAnswerShowsTheMessage(): void {

		$result = $this->evaluate('
			const link = createLink();
			createTill({}, link);

			fire("click", link);
			await settle();
			const waiting = getAlert();

			requests[0].expire();
			await settle();
			const expired = getAlert();

			Lime.Alert.hideStaticErrors();
			fire("click", link);
			requests[1].cut();
			await settle();

			return {waiting: waiting, expired: expired, cut: getAlert()};
		');

		$this->assertEquals(['waiting' => NULL, 'expired' => self::UNANSWERED, 'cut' => self::UNANSWERED], $result, 'le message vient avec le délai passé comme avec une coupure, et pas avant');

	}

	/**
	 * Le choix d'un moyen de paiement est une entrée de liste : ouverte, elle vit hors de la caisse, et ni la requête ni le
	 * message de la caisse ne la reconnaissaient. Quand l'échec arrive, la liste peut être restée ouverte, s'être
	 * refermée, ou être partie avec la vente que l'écran a redessinée.
	 */
	public function testEntryOfAListWithoutAnswerShowsTheMessage(): void {

		$result = $this->evaluate('
			const read = async leave => {

				const entry = createLink();
				const [button, list] = createDropdown(entry);
				const till = createTill({}, button, list);

				Lime.Dropdown.open(button, "bottom-start");
				const moved = (list.parent === body);

				fire("click", entry);
				leave(button, till);
				requests.at(-1).expire();
				await settle();

				const read = {moved: moved, alert: getAlert(), place: (list.parent === body) ? "body" : (list.parent === till) ? "till" : null};

				till.remove();
				list.remove();
				Lime.Alert.hideStaticErrors();

				return read;

			};

			return {
				open: await read(() => {}),
				closed: await read(button => Lime.Dropdown.close(button)),
				gone: await read((button, till) => {
					till.children.slice().forEach(node => node.remove());
					observers.at(-1)();
				})
			};
		');

		$this->assertEquals([
			'open' => ['moved' => TRUE, 'alert' => self::UNANSWERED, 'place' => 'body'],
			'closed' => ['moved' => TRUE, 'alert' => self::UNANSWERED, 'place' => 'till'],
			'gone' => ['moved' => TRUE, 'alert' => self::UNANSWERED, 'place' => NULL],
		], $result, 'le message se montre, où que soit l\'entrée quand l\'échec arrive');

	}

	/** La page porte une caisse, mais le geste ne lui appartient pas : son message ne dirait rien de juste. */
	public function testGestureOutsideTheTillKeepsTheOrdinaryChain(): void {

		$result = $this->evaluate('
			createTill({});

			const read = async (link, ...nodes) => {

				body.append(...nodes);

				if(nodes.length === 2) {
					Lime.Dropdown.open(nodes[0], "bottom-start");
				}

				fire("click", link);
				requests.at(-1).cut();
				await settle();

				const read = [requests.at(-1).delay, getAlert()];
				Lime.Alert.hideStaticErrors();

				return read;

			};

			const [entry, link] = [createLink(), createLink()];

			return {
				list: await read(entry, ...createDropdown(entry)),
				panel: await read(link, new Element("div", {class: "panel"}, link))
			};
		');

		$this->assertEquals([
			'list' => [NULL, self::FAILURE],
			'panel' => [NULL, self::FAILURE],
		], $result, 'une liste dont le bouton est ailleurs et un panneau gardent la requête du cadriciel, sans délai');

	}

	/**
	 * Un geste garde la requête que la caisse lui a prêtée, même quand son nœud n'y est plus : une liste qui se ferme en
	 * plein écran reste un instant sous `body`, alors que la vente redessinée a déjà emporté son bouton.
	 */
	public function testGestureThatLeftTheTillKeepsTheOrdinaryChain(): void {

		$result = $this->evaluate('
			// Une promesse rejetée arrêterait node, où un navigateur l\'écrit dans sa console
			process.on("unhandledRejection", () => {});

			const link = createLink({"data-waiter": ""});
			const isWaiting = () => link.classList.contains("click-waiting");

			createTill({}, link);
			fire("click", link);
			requests[0].answer(200, "{\"__instructions\": []}");
			await settle();

			body.append(link);
			fire("click", link);
			const waiting = isWaiting();

			requests[1].cut();
			await settle();

			return {class: link.dataset.ajaxClass, waiting: waiting, cut: isWaiting(), alert: getAlert()};
		');

		$this->assertEquals(
			['class' => 'SellingMarketNetwork.Query', 'waiting' => TRUE, 'cut' => FALSE, 'alert' => self::FAILURE],
			$result,
			'sorti de la caisse, un lien resté sans réponse rend son attente et montre le message du cadriciel'
		);

	}

	/** L'appareil a ses requêtes et sa marque hors ligne : la caisse en ligne n'y touche pas. */
	public function testDeviceTillKeepsItsOwnChain(): void {

		$result = $this->evaluate('
			const link = createLink();
			createTill({class: "market-content-menu market-content-device"}, link);

			fire("click", link);
			requests[0].cut();
			await settle();

			return {delay: requests[0].delay, alert: getAlert()};
		');

		$this->assertEquals(['delay' => NULL, 'alert' => self::FAILURE], $result);

	}

	public function testRefusalKeepsTheOrdinaryChain(): void {

		$result = $this->evaluate('
			const link = createLink();
			createTill({}, link);

			const read = async status => {

				fire("click", link);
				requests.at(-1).answer(status, "Page d\'erreur");
				await settle();

				const alert = getAlert();
				Lime.Alert.hideStaticErrors();

				return alert;

			};

			return {forbidden: await read(403), broken: await read(500), gateway: await read(502)};
		');

		$this->assertEquals([
			'forbidden' => self::FAILURE,
			'broken' => self::FAILURE,
			'gateway' => self::UNANSWERED,
		], $result, 'un refus et une panne du serveur ne sont pas une absence de réponse, une passerelle qui ne l\'a pas joint en est une');

	}

	public function testReadableAnswerRemovesTheMessageOfTheTillOnly(): void {

		$result = $this->evaluate('
			const link = createLink();
			createTill({}, link);

			const read = async between => {

				fire("click", link);
				requests.at(-1).expire();
				await settle();

				const before = getAlert();
				between();

				fire("click", link);
				requests.at(-1).answer(200, "{\"__instructions\": []}");
				await settle();

				return [before, getAlert()];

			};

			return {
				own: await read(() => {}),
				other: await read(() => Lime.Alert.showStaticError("Une autre erreur"))
			};
		');

		$this->assertEquals([
			'own' => [self::UNANSWERED, NULL],
			'other' => [self::UNANSWERED, 'Une autre erreur'],
		], $result, 'la réponse efface le message de la caisse, et laisse une erreur venue depuis');

	}

	/**
	 * Le bouton se rend à `Ajax.Query.LOCK_MAX` : un envoi que la caisse attendrait encore partirait une seconde fois. Une
	 * lecture n'écrit rien et prend le temps qu'il lui faut.
	 */
	public function testDelayOfEachGesture(): void {

		$result = $this->evaluate('
			const gestures = {
				link: createLink(),
				own: createLink({"data-ajax-timeout": "15000"}),
				reading: createLink({"data-ajax-method": "get"}),
				form: createForm({method: "post"}),
				search: createForm({method: "get"}),
				entry: createLink()
			};

			const [button, list] = createDropdown(gestures.entry);
			createTill({}, ...Object.values(gestures).slice(0, -1), button, list);
			Lime.Dropdown.open(button, "bottom-start");

			const delays = {};

			for(const [name, node] of Object.entries(gestures)) {
				fire(node.tag === "form" ? "submit" : "click", node);
				delays[name] = requests.at(-1).delay;
				requests.at(-1).cut();
				await settle();
			}

			return {requests: requests.length, delays: delays};
		');

		$this->assertEquals([
			'requests' => 6,
			'delays' => [
				'link' => 10000,
				'own' => 15000,
				'reading' => NULL,
				'form' => 10000,
				'search' => NULL,
				'entry' => 10000,
			],
		], $result);

	}

	/**
	 * Joue `$scenario`, le corps d'une fonction asynchrone, et rend ce qu'il rend. `createTill()` pose dans la page le cadre
	 * de la caisse, avec un délai de dix secondes, `createLink()`, `createForm()` et `createDropdown()` font ce qu'on y met,
	 * et `fire()` joue un clic ou l'envoi d'un formulaire comme le navigateur, la fenêtre puis le document. `requests`
	 * garde chaque requête partie avec son délai, dont le scénario dit l'issue : `expire()`, `cut()` ou `answer()`.
	 * `getAlert()` rend le bandeau d'erreur, et `observers` joue ce que le navigateur dit d'une page qui change.
	 */
	private function evaluate(string $scenario): array {

		return MarketCalculationLib::evaluateByNode('
			const { requests, observers, body, fire, getAlert, createTill, createLink, createForm, createDropdown } = page;
			const { Lime } = context;
			const settle = () => new Promise(resolve => setImmediate(resolve));

			(async () => {
				'.$scenario.'
			})().then(emit);
		', '', module: self::NETWORK, class: 'SellingMarketNetwork', setup: '
			const page = {requests: [], observers: []};
			const listeners = {window: [], document: []};

			const getAttributeName = property => "data-" + property.replace(/[A-Z]/g, letter => "-" + letter.toLowerCase());

			class Element {

				parent = null;
				children = [];
				style = {};
				textContent = "";

				constructor(tag, attributes = {}, ...children) {

					this.tag = tag;
					this.attributes = attributes;
					this.dataset = new Proxy(attributes, {
						get: (attributes, property) => attributes[getAttributeName(property)],
						set: (attributes, property, value) => {
							attributes[getAttributeName(property)] = String(value);
							return true;
						}
					});

					this.append(...children);

				}

				get id() {
					return this.attributes.id ?? "";
				}

				set id(id) {
					this.attributes.id = id;
				}

				set innerHTML(html) {
					this.textContent = html.replace(/<[^>]*>/g, "");
				}

				get parentElement() {
					return this.parent;
				}

				get nextElementSibling() {
					return this.parent.children[this.parent.children.indexOf(this) + 1] ?? null;
				}

				get isConnected() {
					return page.body.contains(this);
				}

				get classList() {

					const names = new Set((this.attributes.class ?? "").split(" "));

					const write = method => (...changed) => {
						changed.forEach(name => names[method](name));
						this.attributes.class = Array.from(names).join(" ");
					};

					return {contains: name => names.has(name), add: write("add"), remove: write("delete")};

				}

				getAttribute(name) {
					return this.attributes[name] ?? null;
				}

				hasAttribute(name) {
					return (name in this.attributes);
				}

				setAttribute(name, value) {
					this.attributes[name] = String(value);
				}

				removeAttribute(name) {
					delete this.attributes[name];
				}

				contains(node) {
					return (node === this || (node.parent !== null && this.contains(node.parent)));
				}

				append(...nodes) {
					nodes.forEach(node => this.insertAdjacentElement("beforeend", node));
				}

				remove() {

					if(this.parent !== null) {
						this.parent.children.splice(this.parent.children.indexOf(this), 1);
						this.parent = null;
					}

				}

				insertAdjacentElement(position, node) {

					node.remove();
					node.parent = (position === "beforeend") ? this : this.parent;

					const siblings = node.parent.children;
					siblings.splice((position === "beforeend") ? siblings.length : siblings.indexOf(this) + (position === "afterend" ? 1 : 0), 0, node);

				}

				// Le cadriciel n\'écrit ici qu\'un nœud vide à la fois
				insertAdjacentHTML(position, html) {
					this.insertAdjacentElement(position, new Element("div", Object.fromEntries(Array.from(html.matchAll(/ ([a-z-]+)="([^"]*)"/g), ([, name, value]) => [name, value]))));
				}

				// Un sélecteur que cette page ne sait pas lire lève, au lieu de ne rien trouver
				matches(selectors) {

					return selectors.split(", ").some(selector => {

						const [, tag, id, names, excluded, attribute, value] = selector.match(/^([a-z]*)(?:#([\w-]+))?((?:\.[\w-]+)*)(?::not\(\.([\w-]+)\))?(?:\[([\w-]+)(?:="(.*)")?\])?$/);

						return (
							(tag === "" || tag === this.tag) &&
							(id === undefined || id === this.id) &&
							names.split(".").slice(1).every(name => this.classList.contains(name)) &&
							(excluded === undefined || this.classList.contains(excluded) === false) &&
							(attribute === undefined || this.hasAttribute(attribute)) &&
							(value === undefined || this.attributes[attribute] === value)
						);

					});

				}

				closest(selector) {
					return this.matches(selector) ? this : (this.parent?.closest(selector) ?? null);
				}

				querySelectorAll(selector) {
					return this.children.flatMap(child => (child.matches(selector) ? [child] : []).concat(child.querySelectorAll(selector)));
				}

				querySelector(selector) {
					return this.querySelectorAll(selector)[0] ?? null;
				}

				qs(selector, found = () => {}, empty = () => {}) {

					const node = this.querySelector(selector);

					(node === null) ? empty() : found(node);

					return node;

				}

				qsa(selector, each = () => {}) {

					const nodes = this.querySelectorAll(selector);

					nodes.forEach(node => each(node));

					return nodes;

				}

				post() {}

				form() {
					return new URLSearchParams();
				}

				addEventListener() {}

				dispatchEvent() {}

			}

			page.body = new Element("body", {"data-ajax-failure": '.json_encode(self::FAILURE).'});

			page.getAlert = () => page.body.querySelector("#alert-danger")?.textContent ?? null;

			page.createTill = (attributes, ...nodes) => {

				const till = new Element("div", {id: "market-content", "data-market-timeout": "10000", "data-market-unanswered": '.json_encode(self::UNANSWERED).', ...attributes}, ...nodes);

				page.body.append(till);

				return till;

			};

			page.createLink = (attributes = {}) => new Element("a", {"data-ajax": "/selling/market:doUpdatePaymentMethod", ...attributes});

			page.createForm = attributes => new Element("form", {"data-ajax-form": "/selling/market:doUpdateSale", ...attributes});

			page.createDropdown = entry => [
				new Element("a", {"data-dropdown": "bottom-start"}),
				new Element("div", {class: "dropdown-list"}, entry)
			];

			page.fire = (type, target) => {

				const event = {
					type: type,
					target: target,
					submitter: null,
					stopped: false,
					preventDefault() {},
					stopImmediatePropagation() {
						this.stopped = true;
					}
				};

				listeners.window.filter(([listened]) => listened === type).forEach(([, listener]) => listener(event));

				listeners.document.filter(([listened]) => listened === type).forEach(([, selector, listener]) => {

					const node = event.stopped ? null : target.closest(selector);

					if(node !== null) {
						listener.call(node, event);
					}

				});

			};

			const location = {href: "https://www.dev/vente/1/marche", origin: "https://www.dev"};

			Object.assign(context, {
				window: {
					addEventListener: (type, listener) => listeners.window.push([type, listener]),
					matchMedia: () => ({matches: true}),
					location: location
				},
				location: location,
				document: {
					body: page.body,
					delegateEventListener: (type, selector, listener) => listeners.document.push([type, selector, listener]),
					addEventListener: () => {},
					removeEventListener: () => {},
					dispatchEvent: () => {},
					getElementById: id => page.body.querySelector("#" + id)
				},
				qs: (...parameters) => page.body.qs(...parameters),
				qsa: (...parameters) => page.body.qsa(...parameters),
				isTouch: () => false,
				rem: () => 16,
				fetch: (url, {signal = null}) => {

					const {promise, resolve, reject} = Promise.withResolvers();

					signal?.addEventListener("abort", () => reject(signal.reason));

					page.requests.push({
						delay: signal?.delay ?? null,
						expire: () => signal?.expire(),
						cut: () => reject(new TypeError("Failed to fetch")),
						answer: (status, text) => resolve({ok: status === 200, status: status, headers: {get: () => null}, text: () => Promise.resolve(text)})
					});

					return promise;

				},
				AbortSignal: {
					timeout: delay => {
						const controller = new AbortController();
						return Object.assign(controller.signal, {delay: delay, expire: () => controller.abort(new DOMException("", "TimeoutError"))});
					}
				},
				MutationObserver: class {

					constructor(callback) {
						page.observers.push(callback);
					}

					observe() {}

					disconnect() {}

				},
				ResizeObserver: class {},
				IntersectionObserver: class {},
				HTMLFormElement: class {},
				CustomEvent: class {},
				CSS: {escape: value => value},
				EditorDraft: {holdForm: () => {}, releaseForm: () => {}, flushForm: () => {}},
				Lime: {
					counter: 0,
					getZIndex: () => 1,
					Asset: {icon: () => ""},
					Escape: {closers: []},
					Stick: class {
						destroy() {}
					}
				},
				setTimeout: () => {},
				clearTimeout: () => {},
				Element, Headers, URL, URLSearchParams, FormData
			});

			// De lime.js, dont le reste demande tout le DOM, ce que les gestes empruntent
			const lime = readFileSync('.json_encode(self::LIME).', "utf8");

			const getPiece = head => {
				const [piece] = lime.match(new RegExp("^" + head + ".+?^}$", "ms"));
				return piece + ";\n";
			};

			vm.runInContext(["function evalClass", "function isUnderEditable", "function startWaiter", "String.prototype.encode", "String.prototype.attr", "Lime.Alert", "Lime.Dropdown"].map(getPiece).join(""), context);

			['.json_encode(self::AJAX).', '.json_encode(self::FORM).', '.json_encode(self::QUEUE).'].forEach(path => vm.runInContext(readFileSync(path, "utf8"), context));
		');

	}

}
?>

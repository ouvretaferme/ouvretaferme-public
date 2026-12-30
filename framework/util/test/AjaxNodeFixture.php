<?php
namespace util;

/**
 * `Ajax.Query` joué sous node : `ajax.js`, `form.js`, `Lime.History` et `Lime.Panel` y tournent tels quels, avec une
 * horloge que le test avance et un réseau qui répond quand il le dit.
 *
 * Il vit hors d'un `.t.php`, que le lanceur instancierait (`TestLib::browse()`) : chaque fichier qui en fait `use` le
 * charge d'abord par `require_once`.
 */
trait AjaxNodeFixture {

	/**
	 * Joue `$scenario` dans node et rend ce qu'il rend. `form` est un nœud qui porte un bouton d'envoi, `createNode()` en
	 * fait d'autres, `createButton()` fait un bouton qui dit son attente et `body` est celui de la page. `panel` est le
	 * panneau de `form`, que `Lime.Panel.layer()` déclare ouvert par un lien ou rendu avec la page. `attempt()` dit si un
	 * envoi part ou se fait refuser, `send()` poste depuis un nœud, `press()` passe par l'écouteur qui reçoit un clic ou
	 * l'envoi d'un formulaire, `createFormData()` fait le corps d'un formulaire d'après les noms de ses fichiers, vide pour un
	 * champ laissé vide, et `upload()` en dépose un par XMLHttpRequest. `ask()` demande par `latest()` un total, que la réponse
	 * `show()` écrit dans `total` et que `refuse()` refuse, et `told` garde ce que l'appelant en apprend, dans l'ordre.
	 * `wait()` avance l'horloge, et `requests` et `uploads` gardent ce qui est parti, à quoi le scénario répond quand il veut,
	 * d'un coup par `answer()` ou en deux temps par `begin()` et `end()`. `withScript()` ajoute à une réponse un script à
	 * charger, que `scripts` garde, et `unshowable` en est une que le cadriciel ne peut pas afficher. `shown` garde les
	 * messages affichés, `left` où le navigateur est envoyé, adresse ou retour, et `listeners` les écouteurs par lesquels le
	 * scénario l'y fait arriver. `drafts` compte les brouillons tenus par un envoi, et `draftEnds` dit de chacun s'il est
	 * gardé ou oublié à la réponse. `load()` charge une autre page. Le script part par l'entrée standard, la commande ne se
	 * compose que de littéraux (`ShellCommandSentinel`).
	 */
	protected function play(string $scenario): array {

		$script = '
			const vm = require("vm");
			const read = path => require("fs").readFileSync(path, "utf8");

			// De lime.js, dont le reste demande tout le DOM, l\'attente d\'un bouton, les panneaux et l\'historique
			const lime = read('.json_encode(__DIR__.'/../static/js/lime.js').');
			const [waiter] = lime.match(/^function startWaiter\(.+?^}$/ms);
			const [panels] = lime.match(/^Lime\.Panel = class {.+?^}$/ms);
			const [history] = lime.match(/^Lime\.History = class {.+?^};$/ms);
			const source = [read('.json_encode(__DIR__.'/../static/js/ajax.js').'), read('.json_encode(__DIR__.'/../static/js/form.js').'), waiter, panels, history].join("\n");

			// Une page qui ne se charge pas laisse une promesse rejetée, qu\'un navigateur écrit dans sa console
			process.on("unhandledRejection", () => {});

			let now = 0;
			let timers = [];

			const setTimer = (callback, delay) => {
				const timer = {at: Math.max(now, now + delay), callback: callback};
				timers.push(timer);
				return timer;
			};

			const clearTimer = cleared => {
				timers = timers.filter(timer => timer !== cleared);
			};

			const settle = () => new Promise(resolve => setImmediate(resolve));

			const wait = async delay => {

				const end = now + delay;

				await settle();

				for(;;) {

					const [next] = timers.filter(({at}) => at <= end).sort((a, b) => a.at - b.at);

					if(next === undefined) {
						break;
					}

					clearTimer(next);
					now = next.at;
					next.callback();

					await settle();

				}

				now = end;

			};

			const requests = [];
			const uploads = [];
			const scripts = [];
			const shown = [];
			const left = [];
			const listeners = {};

			let drafts = 0;
			const draftEnds = [];

			class Emitter {

				listeners = [];

				addEventListener(type, listener) {
					this.listeners.push([type, listener]);
				}

				emit(emitted) {
					this.listeners.filter(([type]) => type === emitted).forEach(([, listener]) => listener());
				}

			}

			class FakeXMLHttpRequest extends Emitter {

				upload = new Emitter();
				readyState = 0;
				status = 0;
				responseText = "";

				open(method, url) {
					if(url === "http://") {
						throw new SyntaxError("Invalid URL");
					}
				}

				setRequestHeader() {}

				getResponseHeader() {
					return null;
				}

				send() {
					uploads.push(this);
				}

				answer(json) {
					this.readyState = 4;
					this.status = 200;
					this.responseText = JSON.stringify(json);
					this.emit("readystatechange");
				}

			}

			const load = () => {

				const page = {
					href: "https://www.dev/page",
					origin: "https://www.dev",
					assign: url => left.push(url),
					reload: () => left.push("reload")
				};

				const context = vm.createContext({
					window: {
						addEventListener: (type, listener, {once = false} = {}) => {
							listeners[type] = event => {
								if(once) {
									delete listeners[type];
								}
								listener(event);
							};
						},
						set onpopstate(listener) { listeners.popstate = listener; },
						scrollTo: () => {},
						XMLHttpRequest: FakeXMLHttpRequest,
						get location() { return page; },
						set location(url) { left.push(url); },
						parent: {set location(url) { left.push(url); }},
						scrollY: 0
					},
					location: page,
					document: {
						body: body,
						activeElement: body,
						location: page,
						addEventListener: () => {},
						createElement: () => ({setAttribute: () => {}, click: () => {}}),
						delegateEventListener: (type, selector, listener) => { listeners[selector] = listener; },
						dispatchEvent: () => {},
						getElementsByTagName: () => [{appendChild: script => scripts.push(script)}]
					},
					history: {length: 2, state: null, go: delta => left.push(delta), pushState: () => {}, replaceState: () => {}},
					performance: {getEntriesByType: () => []},
					CustomEvent: class {
						constructor(type, options = {}) {
							this.type = type;
							this.detail = options.detail;
						}
					},
					Date: class extends Date {
						static now() {
							return 1766400000000 + now;
						}
					},
					setTimeout: setTimer,
					clearTimeout: clearTimer,
					fetch: (url, settings) => {

						const [head, content] = [Promise.withResolvers(), Promise.withResolvers()];
						const read = () => content.promise;

						requests.push({
							url: url,
							method: settings.method.toUpperCase(),
							body: String(settings.body),
							begin: (status = 200) => head.resolve({ok: status === 200, status: status, headers: {get: () => null}, text: read, blob: read}),
							end: content.resolve,
							answer(json) {
								this.begin();
								this.end(JSON.stringify(json));
							},
							cut: () => [head, content].forEach(({reject}) => reject(new TypeError("Failed to fetch")))
						});

						return head.promise;

					},
					qs: (selector, found) => {
						const node = {"#total": total, ["#"+ panel.id]: panel}[selector] ?? null;
						return (node === null) ? null : found(node);
					},
					qsa: () => [],
					isUnderEditable: () => false,
					EditorDraft: {
						holdForm: () => { drafts++; },
						releaseForm: () => { drafts--; draftEnds.push("gardé"); },
						flushForm: () => { drafts--; draftEnds.push("oublié"); }
					},
					Lime: {
						Alert: {
							showErrors: () => { total.refused = true; },
							hideErrors: () => { total.refused = false; },
							showStaticError: () => {},
							hideStaticErrors: () => {},
							showStaticSuccess: () => {},
							showToast: message => shown.push(message)
						},
						Dropdown: {purge: () => {}},
						Escape: {closers: []}
					},
					HTMLFormElement: class {},
					Headers, FormData, URL, URLSearchParams
				});

				vm.runInContext(source + "Lime.History.init(); globalThis.Ajax = Ajax;", context);

				return context;

			};

			const createSubmit = disabled => ({
				disabled: disabled,
				setAttribute() { this.disabled = true; },
				removeAttribute() { this.disabled = false; }
			});

			const createNode = () => {

				const classes = new Set();
				const attributes = {
					"data-ajax": "/client/client:doCreate",
					"data-ajax-form": "/client/client:doCreate",
					"href": "/clients"
				};

				const node = {
					isConnected: true,
					dataset: {},
					events: [],
					submits: [createSubmit(false)],
					classList: {
						add: name => classes.add(name),
						remove: name => classes.delete(name),
						contains: name => classes.has(name)
					},
					getAttribute: name => attributes[name] ?? null,
					hasAttribute: name => name in attributes,
					setAttribute: (name, value) => { attributes[name] = String(value); },
					removeAttribute: name => { delete attributes[name]; },
					dispatchEvent: event => node.events.push(event),
					qsa: (selector, callback) => (selector === "[type=\"submit\"]") ? node.submits.forEach(callback) : [node],
					closest: () => null,
					post: () => {},
					form: () => new URLSearchParams({id: 1})
				};

				return node;

			};

			const form = createNode();
			const total = {value: null, refused: false};
			const body = Object.assign(createNode(), {dataset: {context: "/page"}, appendChild: () => {}, removeChild: () => {}});

			// `Lime.Panel` écrit la fenêtre à la suite du voile
			const panel = Object.assign(createNode(), {
				id: "panel-client-create",
				dataset: {url: "/client/client:create"},
				window: {inert: false},
				qs: () => ({nextElementSibling: panel.window})
			});

			let {Ajax, Lime, location} = load();

			const attempt = sending => {
				try {
					sending().catch(() => {});
					return "sent";
				} catch(error) {
					return error;
				}
			};

			const send = (node, body = {id: 1}) => attempt(() => new Ajax.Query(node).url("/client/client:doCreate").body(body).fetch());

			const told = [];

			const ask = (key, value, {node = null, delay = 0} = {}) => attempt(() => new Ajax.Query(node)
				.latest(key, delay)
				.url("/client/client:getTotal")
				.body({value: value})
				.fetch()
				.then(() => told.push(value), () => told.push("panne "+ value)));

			const press = (selector, node, submitter) => {
				try {
					listeners[selector].call(node, {
						target: node,
						submitter: submitter,
						ctrlKey: false,
						metaKey: false,
						preventDefault: () => {},
						stopImmediatePropagation: () => {}
					});
					return "sent";
				} catch(error) {
					return error;
				}
			};

			// L\'attribut `disabled` arrête la souris et la touche Entrée dans un champ. La classe du même nom, que pose
			// `startWaiter()`, n\'arrête que la souris (`.btn.disabled`)
			const createButton = dataset => {

				const button = Object.assign(createNode(), {
					dataset: dataset,
					innerHTML: "Créer",
					matches: () => true,
					enter: () => button.hasAttribute("disabled") === false && press("form[data-ajax-form]", form, button),
					click: () => button.classList.contains("disabled") === false && button.enter()
				});

				return button;

			};

			const createFormData = (files, name = "Jeanne") => {
				const data = new FormData();
				data.append("name", name);
				files.forEach(name => data.append("files[]", new Blob([name && "%PDF"]), name));
				return data;
			};

			const upload = (node, url = "/media/media:doCreate") => {
				new Ajax.Query(node).url(url).body({id: 1}).xmlHttpRequest().catch(() => {});
			};

			const isBlocked = node => node.submits.some(({disabled}) => disabled);

			// Les façons dont une réponse quitte l\'écran : une autre page (`AjaxTemplate`), une autre adresse, un retour en
			// arrière ou un panneau fermé (`JavascriptInstruction`), qu\'une vue peut écrire avant ou après une autre instruction
			const redirects = {
				ajaxReload: {__redirect: [["ajaxReload", null, false, true, ""]], __instructions: []},
				ajaxNavigation: {__redirect: [["ajaxNavigation", "/clients", true]], __instructions: []},
				http: {__redirect: [["http", "https://www.dev/clients", "", "assign"]], __instructions: []},
				location: {__instructions: [["js", [["replaceHistory", ["/clients"]]]], ["js", [["location", ["https://www.dev/clients"]]]]]},
				parentLocation: {__instructions: [["js", [["parentLocation", ["https://www.dev/clients"]]]]]},
				moveHistory: {__instructions: [["js", [["success", ["Le client a été créé."]]]], ["js", [["moveHistory", [-1]]]]]},
				closePanel: {__instructions: [["js", [["closePanel", ["#panel-client-create"]], ["toast", ["Le client a été créé."]]]], ["js", [["toast", ["Son numéro est le 12."]]]]]}
			};

			const show = value => ({__instructions: [["qs", "#total", [["value", [value]]]]]});
			const refuse = () => ({__instructions: [["js", [["errors", [[["value", "Montant illisible", null]]]]]]]});

			const withScript = json => ({...json, __assets: {js: ["/asset/client/js/client.js"], css: []}});

			const unshowable = {__assets: {}};

			(async () => {
				'.$scenario.'
			})().then(result => process.stdout.write(JSON.stringify(result)), console.error);
		';

		return $this->evalNode($script) ?? [];

	}

}
?>

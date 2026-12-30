<?php
namespace util;

/**
 * Un geste qui enregistre (`data-ajax` ou `data-ajax-form` en POST) et dont la réponse n'est pas du JSON, une page
 * d'erreur du serveur ou une coupure, affiche le message que la page porte dans `data-ajax-failure`. Avant, hors dev,
 * le sablier partait et l'écran restait tel quel. Une requête lancée par un script ne l'affiche pas.
 */
class AjaxFailureTest extends \Test {

	public function testGestureShowsTheFailure() {

		foreach(['html', 'error', 'refused'] as $server) {
			$this->assertEquals(['shown' => ['Message'], 'rejected' => 1], $this->runQuery($server, 'link'), $server.', lien');
			$this->assertEquals(['shown' => ['Message'], 'rejected' => 1], $this->runQuery($server, 'form'), $server.', formulaire');
		}

	}

	public function testAnswerShowsNothing() {
		$this->assertEquals(['shown' => [], 'rejected' => 0], $this->runQuery('answer', 'link'));
		$this->assertEquals(['shown' => [], 'rejected' => 0], $this->runQuery('answer', 'form'));
	}

	public function testScriptStaysSilent() {
		$this->assertEquals(['shown' => [], 'rejected' => 1], $this->runQuery('error', 'script'));
	}

	/** En dev, la réponse illisible s'affiche entière : le message de l'utilisateur ne la double pas. */
	public function testDevShowsTheAnswerInstead() {
		$this->assertEquals(['shown' => ['dev'], 'rejected' => 1], $this->runQuery('error', 'link', TRUE));
	}

	/**
	 * Charge `ajax.js` et `form.js` sous node et poste vers un `fetch()` qui, selon `$server`, répond une page HTML en 200 (`html`)
	 * ou en 500 (`error`), rejette comme une coupure (`refused`) ou répond du JSON (`answer`). `$origin` clique un lien
	 * `data-ajax` (`link`) ou envoie un formulaire `data-ajax-form` (`form`) par leur délégué, ou lance la requête d'un
	 * script (`script`). Rend les messages affichés et les rejets.
	 */
	private function runQuery(string $server, string $origin, bool $dev = FALSE): array {

		$script = '
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/ajax.js').', "utf8") +
				require("fs").readFileSync('.json_encode(__DIR__.'/../static/js/form.js').', "utf8");

			const server = '.json_encode($server).';
			const result = {shown: [], rejected: 0};
			const handlers = {};

			const answer = (status, text) => Promise.resolve({ok: status === 200, status: status, headers: {get: () => null}, text: () => Promise.resolve(text)});

			const servers = {
				html: () => answer(200, "<html></html>"),
				error: () => answer(500, "<html></html>"),
				refused: () => Promise.reject(new TypeError("Failed to fetch")),
				answer: () => answer(200, "{}")
			};

			const origin = '.json_encode($origin).';
			const attributes = {[origin === "form" ? "data-ajax-form" : "data-ajax"]: "/selling/sale:doUpdate"};

			const link = {
				isConnected: true,
				dataset: {},
				getAttribute: name => attributes[name] ?? null,
				hasAttribute: name => name in attributes,
				setAttribute: (name, value) => { attributes[name] = value; },
				dispatchEvent: () => {},
				closest: () => null,
				post: () => {},
				form: () => new URLSearchParams({id: 1}),
				qsa: () => []
			};

			const context = vm.createContext({
				window: {addEventListener: () => {}, location: {origin: "http://www.example.org", href: "http://www.example.org/"}},
				document: {
					body: {dataset: {ajaxFailure: "Message"}},
					delegateEventListener: (event, selector, callback) => { handlers[event +" "+ selector] = callback; },
					addEventListener: () => {},
					dispatchEvent: () => {}
				},
				CustomEvent: class {},
				HTMLFormElement: class {},
				Headers: Headers,
				URL: URL,
				URLSearchParams: URLSearchParams,
				FormData: FormData,
				setTimeout: setTimeout,
				clearTimeout: clearTimeout,
				isUnderEditable: () => false,
				startWaiter: () => () => {},
				fetch: () => servers[server](),
				Lime: {
					Escape: {closers: []},
					Alert: {
						hideErrors: () => {},
						showStaticError: message => result.shown.push(message)
					}
				}
			});

			if('.json_encode($dev).') {
				context.Dev = {showError: () => result.shown.push("dev"), hideError: () => {}};
			}

			vm.runInContext(source + ";globalThis.Ajax = Ajax;", context);

			const parent = context.Ajax.Query.prototype;
			parent.renderOk = () => Promise.resolve(false);
			context.Ajax.Navigation.prototype.renderOk = parent.renderOk;
			parent.loadAssets = () => Promise.resolve();

			const failed = parent.failed;
			parent.failed = function(text) { result.rejected++; return failed.call(this, text); };

			const event = {preventDefault: () => {}, stopImmediatePropagation: () => {}};

			if(origin === "link") {
				handlers["click [data-ajax]"].call(link, event);
			} else if(origin === "form") {
				handlers["submit form[data-ajax-form]"].call(link, event);
			} else {
				new context.Ajax.Query(link).url("/selling/sale:doUpdate").method("post").body({id: 1}).fetch().catch(() => {});
			}

			setTimeout(() => {
				process.stdout.write(JSON.stringify(result));
				process.exit(0);
			}, 50);
		';

		return $this->evalNode($script) ?? [];

	}

}
?>

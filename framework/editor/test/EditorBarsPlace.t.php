<?php
namespace editor;

/**
 * Les barres d'un éditeur vont au bout de `<body>` (`EditorFormat.start()`). Servi avec la page, l'éditeur démarre
 * pendant que le navigateur la lit, avant que le pied existe : ses barres tombaient entre le contenu et le pied, et une
 * page courte montrait un vide au téléphone, où le pied se place d'après le contenu qu'il suit.
 *
 * editor.js et `Document.ready()` de lime.js tournent dans node, sur un `<body>` réduit à la liste de ses enfants : le
 * pied y entre après le démarrage, puis la page finit de se lire.
 *
 * Lancement : dev/test package=editor file=EditorBarsPlace
 */
class EditorBarsPlaceTest extends \Test {

	public function testTheBarsOfAServedEditorGoBehindTheFooter(): void {

		$this->assertEquals([
			'avant le pied' => ['main', 'news-format'],
			'page lue' => ['main', 'footer', 'news-format'],
		], $this->play('
			EditorFormat.start("#news");
			step("avant le pied");
			body.push("footer");
			read();
			step("page lue");
		'));

	}

	/** Deux éditeurs dans la page : aucune barre ne reste devant le pied. */
	public function testTheBarsOfEachEditorGoBehindTheFooter(): void {

		$this->assertEquals([
			'page lue' => ['main', 'footer', 'news-format', 'rules-format'],
		], $this->play('
			EditorFormat.start("#news");
			EditorFormat.start("#rules");
			body.push("footer");
			read();
			step("page lue");
		'));

	}

	/** Une réponse ajax ou un panneau arrive dans une page déjà lue : les barres se posent tout de suite à leur place. */
	public function testTheBarsOfALaterEditorAreAtTheirPlaceAtOnce(): void {

		$this->assertEquals([
			'démarré' => ['main', 'footer', 'news-format'],
		], $this->play('
			body.push("footer");
			read();
			EditorFormat.start("#news");
			step("démarré");
		'));

	}

	/** Un éditeur retiré pendant la lecture de la page a emporté ses barres : elles ne reviennent pas. */
	public function testAnEditorRemovedBeforeTheEndLeavesNoBar(): void {

		$this->assertEquals([
			'page lue' => ['main', 'footer'],
		], $this->play('
			EditorFormat.start("#news");
			EditorFormat.end("#news");
			body.push("footer");
			read();
			step("page lue");
		'));

	}

	/** Un éditeur redessiné sous le même id n'a qu'un jeu de barres, qui part avec lui. */
	public function testAnEditorDrawnAgainHasOneSetOfBars(): void {

		$this->assertEquals([
			'redessiné' => ['main', 'footer', 'news-format'],
			'retiré' => ['main', 'footer'],
		], $this->play('
			body.push("footer");
			read();
			EditorFormat.start("#news");
			EditorFormat.start("#news");
			step("redessiné");
			EditorFormat.end("#news");
			step("retiré");
		'));

	}

	/**
	 * Joue `$scenario` sur un `<body>` qui porte son contenu et pas encore son pied. `body` est la liste de ses enfants,
	 * `read()` finit la lecture de la page, `step(<nom>)` relève la liste.
	 *
	 * @return array<string, string[]>
	 */
	private function play(string $scenario): array {

		$lime = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js');

		if($this->assertDecorPresent(preg_match('/^Document\.prototype\.ready = function.*?^\};/ms', $lime, $ready) === 1, 'lime.js déclare Document.ready()') === FALSE) {
			return [];
		}

		return $this->evalNode('
			const vm = require("vm");
			const fs = require("fs");

			const noop = new Proxy(function() {}, {
				get: (target, name) => (name === Symbol.toPrimitive) ? () => "" : noop,
				apply: () => noop,
				construct: () => noop
			});

			const body = ["main"];
			const steps = {};
			const listeners = [];

			const take = id => {
				if(body.includes(id)) {
					body.splice(body.indexOf(id), 1);
				}
			};

			class Document {

				readyState = "loading";

				body = {
					insertAdjacentHTML: (position, html) => {
						if(position === "beforeend") {
							body.push(html.match(/^<div id="([^"]+)"/)[1]);
						}
					},
					append: node => {
						take(node.id);
						body.push(node.id);
					}
				};

				execCommand() {}

				delegateEventListener() {}

				addEventListener(name, listener) {
					if(name === "DOMContentLoaded") {
						listeners.push(listener);
					}
				}

			}

			const document = new Document();

			const qs = (selector, found = () => {}) => {

				const id = selector.substring(1);

				if(id.endsWith("-format") === false) {
					return {dataset: {}, classList: {toggle: () => {}}};
				}

				if(body.includes(id) === false) {
					return null;
				}

				const node = {id, remove: () => take(id)};
				found(node);

				return node;

			};

			const context = vm.createContext({Document, document, qs, window: noop, Lime: noop});

			const read = () => {
				document.readyState = "interactive";
				listeners.forEach(listener => listener());
			};

			const step = name => steps[name] = [...body];

			const {EditorFormat} = vm.runInContext("String.prototype.attr = () => \"\";\n"+ '.json_encode($ready[0]).' +"\n"+ fs.readFileSync('.json_encode(LIME_DIRECTORY.'/framework/editor/static/js/editor.js').', "utf8") +"\n;({EditorFormat})", context);

			'.$scenario.'

			process.stdout.write(JSON.stringify(steps));
		') ?? [];

	}

}
?>

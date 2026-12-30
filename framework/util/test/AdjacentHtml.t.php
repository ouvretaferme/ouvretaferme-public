<?php
namespace util;

/**
 * `insertAdjacentHtml()` pose dans la page tout le HTML que le serveur lui donne, comme `insertAdjacentHTML()` du
 * navigateur : dix rangs d'une liste, ou un seul suivi d'un retour à la ligne. Elle levait dès le second nœud, la suite
 * de la réponse était perdue et l'écran n'en disait rien.
 *
 * `Element.prototype.renderAdjacentHTML()` est jouée sous node, sur des nœuds de décor qui découpent un HTML à plat.
 *
 * Lancement : dev/test package=util file=AdjacentHtml
 */
class AdjacentHtmlTest extends \Test {

	const ROWS = '<p>un</p><p>deux</p><p>trois</p>';

	public function testSeveralElementsKeepTheirOrder(): void {

		$places = [
			'beforebegin' => ['avant', 'un', 'deux', 'trois', ['dedans'], 'après'],
			'afterbegin' => ['avant', ['un', 'deux', 'trois', 'dedans'], 'après'],
			'beforeend' => ['avant', ['dedans', 'un', 'deux', 'trois'], 'après'],
			'afterend' => ['avant', ['dedans'], 'un', 'deux', 'trois', 'après'],
		];

		foreach($places as $where => $expected) {
			$this->assertEquals($expected, $this->insert($where, self::ROWS)['tree'], $where);
		}

	}

	public function testElementFollowedByANewLine(): void {

		$result = $this->insert('beforeend', "\n<p>un</p>\n");

		$this->assertEquals('', $result['error']);
		$this->assertEquals(['avant', ['dedans', 'un', "\n"], 'après'], $result['tree']);

	}

	public function testEveryElementPlaysItsScriptsOnceAllAreInPlace(): void {

		$this->assertEquals([
			'scripts un, 4 enfants', 'render un, 4 enfants',
			'scripts deux, 4 enfants', 'render deux, 4 enfants',
			'scripts trois, 4 enfants', 'render trois, 4 enfants',
		], $this->insert('beforeend', self::ROWS)['calls']);

	}

	public function testTextAlone(): void {

		$result = $this->insert('beforeend', 'un texte');

		$this->assertEquals(['avant', ['dedans', 'un texte'], 'après'], $result['tree']);
		$this->assertEquals([], $result['calls'], 'un texte n\'a ni script ni rendu');

	}

	public function testNothingToInsert(): void {

		foreach(['', "\n\t"] as $html) {

			$result = $this->insert('beforeend', $html);

			$this->assertEquals('', $result['error'], json_encode($html));
			$this->assertEquals(['avant', ['dedans'], 'après'], $result['tree'], json_encode($html));

		}

	}

	public function testUnknownPlaceIsNotSilent(): void {

		$result = $this->insert('beforeEnd', self::ROWS);

		$this->assertTrue(str_contains($result['error'], 'beforeEnd'), 'l\'erreur nomme la place : '.$result['error']);
		$this->assertEquals(['avant', ['dedans'], 'après'], $result['tree']);

	}

	/**
	 * Insère `$html` par rapport à un élément qui porte « dedans », entre « avant » et « après ». Rend l'erreur levée,
	 * l'arbre obtenu (un texte par nœud, un tableau pour l'élément visé) et les appels dans leur ordre.
	 */
	private function insert(string $where, string $html): array {

		$source = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js');

		$head = "\nElement.prototype.renderAdjacentHTML = function(";
		$tail = "\n}\n";

		$start = strpos($source, $head);
		$end = ($start === FALSE) ? FALSE : strpos($source, $tail, $start);

		if($this->assertDecorPresent($end !== FALSE, 'lime.js porte Element.renderAdjacentHTML()') === FALSE) {
			return ['error' => 'absente', 'tree' => [], 'calls' => []];
		}

		return $this->evalNode('
			const calls = [];

			class Text {
				constructor(data) { this.data = data; }
			}

			class Element {

				constructor(name, childNodes = []) {
					this.name = name;
					this.childNodes = childNodes;
					childNodes.forEach(node => node.parentNode = this);
				}

				// Un nœud posé quitte son ancien parent, comme dans le navigateur
				insertAt(position, nodes) {
					nodes.forEach(node => {
						node.parentNode?.childNodes.splice(node.parentNode.childNodes.indexOf(node), 1);
						node.parentNode = this;
					});
					this.childNodes.splice(position, 0, ...nodes);
				}

				before(...nodes) { this.parentNode.insertAt(this.parentNode.childNodes.indexOf(this), nodes); }
				after(...nodes) { this.parentNode.insertAt(this.parentNode.childNodes.indexOf(this) + 1, nodes); }
				prepend(...nodes) { this.insertAt(0, nodes); }
				append(...nodes) { this.insertAt(this.childNodes.length, nodes); }
				get firstChild() { return this.childNodes[0] ?? null; }

				insertAdjacentElement(where, node) {
					this[{beforebegin: "before", afterbegin: "prepend", beforeend: "append", afterend: "after"}[where]](node);
				}

				insertAdjacentText(where, data) { this.insertAdjacentElement(where, new Text(data)); }

				parseScripts() { calls.push("scripts "+ this.name +", "+ this.parentNode.childNodes.length +" enfants"); }
				parseRender() { calls.push("render "+ this.name +", "+ this.parentNode.childNodes.length +" enfants"); }

			}

			const document = {
				createElement: () => {
					const content = new Element("modèle");
					return {
						content: content,
						set innerHTML(html) {
							content.append(...Array.from(html.matchAll(/<p>(.*?)<\/p>|[^<]+/g), ([text, name]) => name === undefined ? new Text(text) : new Element(name)));
						},
					};
				},
			};

			'.substr($source, $start, $end - $start + strlen($tail)).'

			const target = new Element("visé", [new Text("dedans")]);
			const page = new Element("page", [new Text("avant"), target, new Text("après")]);

			let error = "";

			try {
				target.renderAdjacentHTML('.json_encode($where).', '.json_encode($html).');
			} catch(e) {
				error = String(e);
			}

			const read = node => node === target ? node.childNodes.map(read) : (node.data ?? node.name);

			process.stdout.write(JSON.stringify({error, calls, tree: page.childNodes.map(read)}));
		') ?? ['error' => 'illisible', 'tree' => [], 'calls' => []];

	}

}
?>

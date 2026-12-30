<?php
namespace editor;

/**
 * Dans un panneau trop étroit pour la gouttière (place « reserve », dès 700 px), `EditorFormat.placeLine()` marque par
 * `data-line-empty` le paragraphe vide du curseur : c'est ce que lit la règle de réserve de `editor.css`
 * (`div.editor.editor-line-reserve > [data-line-empty="yes"]`), qu'une ligne écrite ne doit pas porter. L'attribut est
 * une marque d'interface, pas du contenu : il ne part ni dans le texte envoyé ni dans le brouillon, il ne fait pas d'un
 * éditeur intact une saisie en cours, et l'annulation d'une liste compare le HTML sans lui. Il ne marque jamais deux
 * paragraphes à la fois.
 *
 * Cas joués : un paragraphe marqué ne rend pas `Editor.isChanged()` vrai ; il n'est ni dans le HTML que `Editor.getHtml()`
 * rend à l'envoi ni dans le brouillon que `EditorDraft.save()` écrit ; `EditorKeyboard.getListLinesHtml()` rend la même
 * chose avec et sans la marque ; `EditorFormat.markLine()` sur un second paragraphe démarque le premier, et `null` les
 * démarque tous ; entre 700 et 767 px, une ligne écrite en « reserve » passe par `placeLine()` et non par `hideLine()`.
 *
 * editor.js tourne dans node, sur des nœuds factices qui ne portent que ce que ces fonctions touchent : c'est son code
 * qui s'exécute, et non une relecture du source. Ne sont pas joués, des gestes de Chrome : la pose de la marque par
 * `placeLine()` (sur la ligne vide du curseur seulement, en « reserve » seulement, car elle lit la géométrie), le rendu
 * de la réserve (la règle CSS), ce que `placeLine()` fait de l'invite (il la remet à zéro sur une ligne écrite, à 740 px)
 * et le copier-coller (le presse-papiers de l'extension n'est pas lisible ici).
 *
 * Lancement : dev/test package=editor file=EditorLineMark
 */
class EditorLineMarkTest extends \Test {

	public function testAMarkedLineIsNotAChange(): void {

		$result = $this->play('
			// Le départ se lit avant la marque, puis la marque se pose
			const instance = editor([line("", false), line("texte", false)]);
			Editor.htmlStart.set(instance, Editor.getComparable(instance));
			out.before = Editor.isChanged(instance);
			EditorFormat.markLine(instance, instance.children[0]);
			out.marked = marks(instance);
			out.after = Editor.isChanged(instance);

			// Le départ se lit avec la marque, comme `EditorFormat.start()` la pose avant : elle part ensuite
			const started = editor([line("", false), line("texte", false)]);
			EditorFormat.markLine(started, started.children[0]);
			Editor.htmlStart.set(started, Editor.getComparable(started));
			EditorFormat.markLine(started, null);
			out.startedMarked = Editor.isChanged(started);
		');

		$this->assertEquals([0], $result['marked'], 'le témoin : la première ligne est marquée');
		$this->assertEquals(FALSE, $result['before'], 'un éditeur intact n\'est pas une saisie');
		$this->assertEquals(FALSE, $result['after'], 'et marqué non plus');
		$this->assertEquals(FALSE, $result['startedMarked'], 'la marque posée au démarrage puis retirée n\'est pas une saisie non plus');

	}

	public function testAMarkedLineIsNeitherSentNorDrafted(): void {

		$result = $this->play('
			const instance = editor([line("texte", false), line("", true)]);
			dom["#e"] = instance;
			out.raw = instance.innerHTML;
			out.sent = Editor.getHtml("#e");
			EditorDraft.start("#e", "<p>avant</p>");
			// Un brouillon n\'est écrit que s\'il diffère du départ : la première ligne change
			instance.children[0].text = "texte changé";
			EditorDraft.touch("#e");
			EditorDraft.save("#e");
			const stored = sessionStorage.getItem("editor-draft:e-1");
			out.draft = (stored === null) ? null : JSON.parse(stored).html;
		');

		$this->assertEquals('<p>texte</p><p data-line-empty="yes"><br></p>', $result['raw'], 'le témoin : l\'éditeur porte la marque');
		$this->assertEquals('<p>texte</p><p><br></p>', $result['sent'], 'le texte envoyé ne la porte pas');
		$this->assertEquals('<p>texte changé</p><p><br></p>', $result['draft'], 'le brouillon non plus');

	}

	public function testTheListLinesHtmlIsTheSameWithAndWithoutTheMark(): void {

		$result = $this->play('
			const plain = editor([line("texte", false), line("", false)]);
			const marked = editor([line("texte", false), line("", true)]);
			plain.children[1].attrs["data-location"] = "12";
			marked.children[1].attrs["data-location"] = "12";
			dom["#plain"] = plain;
			dom["#marked"] = marked;
			out.plain = EditorKeyboard.getListLinesHtml("#plain");
			out.marked = EditorKeyboard.getListLinesHtml("#marked");
			out.raw = marked.innerHTML;
		');

		$this->assertEquals('<p>texte</p><p data-line-empty="yes" data-location="12"><br></p>', $result['raw'], 'le témoin : la ligne marquée porte aussi son data-location');
		$this->assertEquals('<p>texte</p><p><br></p>', $result['plain'], 'sans la marque, ni la marque ni data-location');
		$this->assertEquals($result['plain'], $result['marked'], 'avec la marque, la même chose');

	}

	public function testMarkingASecondLineUnmarksTheFirst(): void {

		$result = $this->play('
			const instance = editor([line("", false), line("", false), line("texte", false)]);
			EditorFormat.markLine(instance, instance.children[0]);
			out.first = marks(instance);
			EditorFormat.markLine(instance, instance.children[1]);
			out.second = marks(instance);
			// Le même paragraphe marqué deux fois ne se marque pas deux fois
			EditorFormat.markLine(instance, instance.children[1]);
			out.again = marks(instance);
			// Entrée copie l\'attribut sur la nouvelle ligne : le premier appel les démarque toutes sauf une
			instance.children[0].setAttribute("data-line-empty", "yes");
			instance.children[2].setAttribute("data-line-empty", "yes");
			EditorFormat.markLine(instance, instance.children[1]);
			out.copied = marks(instance);
			EditorFormat.markLine(instance, null);
			out.none = marks(instance);
		');

		$this->assertEquals([0], $result['first'], 'la première ligne est marquée');
		$this->assertEquals([1], $result['second'], 'la seconde la remplace, la première est démarquée');
		$this->assertEquals([1], $result['again'], 'un paragraphe marqué deux fois reste seul marqué');
		$this->assertEquals([1], $result['copied'], 'les marques copiées par une Entrée partent toutes sauf celle du curseur');
		$this->assertEquals([], $result['none'], 'null démarque tout');

	}

	/**
	 * Entre 700 et 767 px, une ligne écrite en « reserve » passe par `placeLine()`, qui relit la place de la boîte, et non
	 * par `hideLine()`. Seul l'aiguillage se joue ici.
	 */
	public function testAWrittenLineUnder768PxInReserveGoesThroughPlaceLine(): void {

		$result = $this->play('
			const instance = editor([line("texte", false)]);
			dom["#e"] = instance;
			instance.attrs["data-figure"] = "1";
			let reserve = true;
			instance.classList = {contains: name => (name === "editor-line-reserve") && reserve};
			EditorFormat._toggleListLevel = () => {};

			const calls = [];
			EditorFormat.placeLine = () => calls.push("placeLine");
			EditorFormat.hideLine = () => calls.push("hideLine");

			const text = {nodeType: 3, parentElement: instance.children[0]};
			const range = {commonAncestorContainer: text};

			width = 740;
			EditorFormat.updateLine("#e", range);
			out.reserve740 = calls.splice(0);

			// Le témoin : hors de « reserve », sous 768 px, la ligne écrite masque le « + » sans passer par placeLine()
			reserve = false;
			EditorFormat.updateLine("#e", range);
			out.noReserve740 = calls.splice(0);

			width = 1199;
			reserve = true;
			EditorFormat.updateLine("#e", range);
			out.reserve1199 = calls.splice(0);
		');

		$this->assertEquals(['placeLine'], $result['reserve740'], 'à 740 px en « reserve », la ligne écrite passe par placeLine()');
		$this->assertEquals(['hideLine'], $result['noReserve740'], 'le témoin : hors de « reserve », la ligne écrite masque le « + »');
		$this->assertEquals(['placeLine'], $result['reserve1199'], 'dès 768 px, placeLine() décide seul');

	}

	/**
	 * Un éditeur dont les paragraphes portent ou non la marque, puis `$gestures`, qui remplit `out`. Les nœuds factices
	 * ne portent que ce que lisent `Editor.removeInterface()`, `getHtml()`, `isChanged()`, `EditorFormat.markLine()`,
	 * `updateLine()` et `EditorKeyboard.getListLinesHtml()`.
	 */
	private function play(string $gestures): array {

		$script = '
			const vm = require("vm");
			const fs = require("fs");

			const noop = new Proxy(function() {}, {
				get: (target, name) => (name === Symbol.toPrimitive) ? () => "" : noop,
				apply: () => noop,
				construct: () => noop
			});

			let width = 1199;
			const storage = {};
			const dom = {};
			const out = {};

			const sessionStorage = {
				getItem: key => storage[key] ?? null,
				setItem: (key, value) => storage[key] = value,
				removeItem: key => delete storage[key]
			};

			const node = (tag, attrs) => ({
				nodeType: 1,
				tagName: tag,
				attrs: attrs,
				parentElement: null,
				children: [],
				classList: {contains: () => false},
				hasAttribute(name) {
					return name in this.attrs;
				},
				getAttribute(name) {
					return this.attrs[name] ?? null;
				},
				setAttribute(name, value) {
					this.attrs[name] = value;
				},
				removeAttribute(name) {
					delete this.attrs[name];
				}
			});

			// Un paragraphe : vide (`<br>`) ou avec son texte, la marque dans ses attributs quand `marked`
			const line = (text, marked) => {

				const p = node("P", marked ? {"data-line-empty": "yes"} : {});

				p.text = text;
				p.qsa = () => {};
				p.cloneNode = function() {
					const clone = line(this.text, false);
					clone.attrs = {...this.attrs};
					return clone;
				};

				Object.defineProperty(p, "outerHTML", {
					get() {
						const attrs = Object.entries(this.attrs).map(([name, value]) => " "+ name +"=\""+ value +"\"").join("");
						return "<p"+ attrs +">"+ ((this.text === "") ? "<br>" : this.text) +"</p>";
					}
				});

				return p;

			};

			// L\'éditeur : ses paragraphes, et un `qsa()` qui ne connaît que ce que le lot lit, la marque
			const editor = lines => {

				const e = node("DIV", {"data-editor": "1"});

				e.children = lines;
				e.id = "e";
				e.dataset = {draft: "e-1", draftOwner: "1"};
				e.parentElement = {qs: () => null};
				e.insertAdjacentHTML = () => {};
				e.dispatchEvent = () => {};
				lines.forEach(l => l.parentElement = e);

				Object.defineProperty(e, "innerHTML", {
					get() {
						return this.children.map(l => l.outerHTML).join("");
					}
				});

				// Les seuls sélecteurs que lisent `Editor.removeInterface()`, `getComparable()`, `EditorDraft.save()` et
				// `EditorFormat.markLine()` ; tout autre fait échouer le cas, au lieu de répondre n\'importe quoi
				e.qsa = function(selector, each) {

					const marked = this.children.filter(l => l.tagName === "P" && l.hasAttribute("data-line-empty"));

					const found = {
						".editor-box-figure, .editor-box-figcaption, .editor-box-media, .editor-media-placeholder": [],
						"figure.selected": [],
						"figure[class=\"\"]": [],
						"[data-type=\"progress\"]": [],
						"figure, .editor-media": [],
						"[data-line-empty]": marked,
						":scope > p[data-line-empty]": marked
					}[selector];

					if(found === undefined) {
						throw new Error("sélecteur inconnu du faux éditeur : "+ selector);
					}

					if(each) {
						found.forEach(each);
					}

					return found;

				};

				e.cloneNode = function() {
					return editor(this.children.map(l => l.cloneNode()));
				};

				return e;

			};

			// La règle CSS lit `data-line-empty="yes"` : une autre valeur ne marque pas
			const marks = instance => instance.children.map((l, i) => (l.getAttribute("data-line-empty") === "yes") ? i : -1).filter(i => i >= 0);

			// Le <template> de `EditorDraft.isEmpty()` : node n\'a pas de DOM, ce faux n\'en lit que le média d\'une figure et le texte
			const template = () => {

				let html = "";

				return {
					set innerHTML(value) {
						html = value;
					},
					content: {
						querySelector: () => null,
						get textContent() {
							return html.replace(/<[^>]*>/g, "");
						}
					}
				};

			};

			const context = vm.createContext({
				document: new Proxy({}, {get: (target, name) => (name === "createElement") ? (tag => (tag === "template") ? template() : noop) : noop}),
				window: new Proxy({}, {get: (target, name) => (name === "matchMedia") ? (query => ({matches: query.includes("max-width: 767px") && width < 768})) : noop}),
				Lime: noop,
				Node: {ELEMENT_NODE: 1, TEXT_NODE: 3},
				sessionStorage: sessionStorage,
				CustomEvent: class {},
				setInterval: () => 1,
				clearInterval: () => {},
				qs: selector => dom[selector] ?? null
			});

			const {Editor, EditorDraft, EditorFormat, EditorKeyboard, EditorFigure} = vm.runInContext(fs.readFileSync('.json_encode(LIME_DIRECTORY.'/framework/editor/static/js/editor.js').', "utf8") +"\n;({Editor, EditorDraft, EditorFormat, EditorKeyboard, EditorFigure})", context);

			EditorFigure.reorganizeInstance = () => {};
			Editor.labels = {};

			'.$gestures.'

			process.stdout.write(JSON.stringify(out));
		';

		// Sans résultat, l'échec est déjà dit : les assertions du test échouent ensuite sur des valeurs nulles
		return $this->evalNode($script) ?? array_fill_keys(['marked', 'before', 'after', 'startedMarked', 'raw', 'sent', 'draft', 'plain', 'first', 'second', 'again', 'copied', 'none', 'reserve740', 'noReserve740', 'reserve1199'], NULL);

	}

}
?>

<?php
namespace editor;

/**
 * Une figure choisie retire le curseur (`EditorFigure.select()`), et la boîte de ligne ne suit que lui
 * (`Editor.selection()`) : le « + » et l'invite restaient à la place de la ligne, sur la photo ou sous le panneau.
 *
 * Cas joués : une photo choisie masque la boîte de ligne, ferme son menu et démarque la ligne vide ; une légende qui a le
 * focus ne la masque pas, le curseur y reste ; la photo choisie retirée, l'éditeur redevenu vide retrouve le « + » et
 * son invite, au bureau comme au téléphone ; un éditeur qui garde du texte ne les retrouve pas ; une figure qui perd
 * son dernier média sans être choisie laisse le curseur où il est, et la boîte le suit ; au téléphone, l'invite se relit
 * à la ligne vide qui suit une ligne écrite, laquelle masque la boîte.
 *
 * editor.js tourne dans node, sur des nœuds factices qui ne portent que ce que ces fonctions touchent : c'est son code
 * qui s'exécute, et non une relecture du source. Les positions sont celles que les nœuds déclarent. Le rendu, et le
 * curseur qui revient au clic, sont des gestes de Chrome.
 *
 * Lancement : dev/test package=editor file=EditorLinePhoto
 */
class EditorLinePhotoTest extends \Test {

	public function testAChosenPhotoHidesTheLineBox(): void {

		$result = $this->play('
			const [empty, photo] = write(["", "photo"]);
			caret(empty);
			EditorFormat.updateLine("#e", range);
			EditorFormat.actionLineOpen("#e");
			out.before = state();
			EditorFigure.select("#e", photo);
			out.after = state();
		');

		$this->assertEquals(['box' => 'flex', 'helper' => '', 'menu' => TRUE, 'marked' => 1, 'caret' => 1], $result['before'], 'le témoin : la boîte est sur la ligne vide du curseur, menu ouvert');
		$this->assertEquals(['box' => 'none', 'helper' => NULL, 'menu' => FALSE, 'marked' => 0, 'caret' => 0], $result['after'], 'la photo choisie retire le curseur, le « + », l\'invite, le menu et la marque');

	}

	public function testAFocusedCaptionKeepsTheLineBox(): void {

		$result = $this->play('
			const [empty, photo] = write(["", "photo"]);
			caret(empty);
			EditorFormat.updateLine("#e", range);
			captionFocused = true;
			EditorFigure.select("#e", photo);
			out.after = state();
			out.selected = photo.classList.contains("selected");
		');

		$this->assertEquals(TRUE, $result['selected'], 'le témoin : la photo est choisie');
		$this->assertEquals(['box' => 'flex', 'helper' => '', 'menu' => FALSE, 'marked' => 1, 'caret' => 1], $result['after'], 'le curseur reste dans la légende, la boîte n\'est pas touchée');

	}

	public function testAnEditorEmptyAgainShowsTheLineBox(): void {

		$gestures = '
			// L\'éditeur a deux lignes : l\'invite de celle du dessous est vide
			const [photo, line] = write(["photo", ""]);
			caret(line);
			EditorFormat.updateLine("#e", range);
			out.under = state();
			EditorFigure.select("#e", photo);
			line.top = 100;
			EditorFigure.remove("#e", photo, true);
			out.empty = state();
			out.top = box.style.top;
		';

		foreach([1199 => 1, 360 => 0] as $width => $marked) {

			$result = $this->play('width = '.$width.';'.$gestures);

			$this->assertEquals('', $result['under']['helper'], $width.' px, le témoin : sous une photo, l\'invite est vide');
			$this->assertEquals(['box' => 'flex', 'helper' => 'Les détails', 'menu' => FALSE, 'marked' => $marked, 'caret' => 0], $result['empty'], $width.' px : la photo retirée, le « + » et l\'invite reviennent sans clic');
			$this->assertEquals('92px', $result['top'], $width.' px : sur la ligne vide, et non à la place d\'avant');

		}

	}

	public function testAnEditorWithTextKeepsTheLineBoxHidden(): void {

		$result = $this->play('
			const [text, photo, line] = write(["Alpha", "photo", ""]);
			caret(line);
			EditorFormat.updateLine("#e", range);
			out.before = state().box;
			EditorFigure.select("#e", photo);
			EditorFigure.remove("#e", photo, true);
			out.after = state();
		');

		$this->assertEquals('flex', $result['before'], 'le témoin : la boîte était sur la ligne vide du dessous');
		$this->assertEquals(['box' => 'none', 'helper' => NULL, 'menu' => FALSE, 'marked' => 0, 'caret' => 0], $result['after'], 'elle attend le clic sur une ligne vide');

	}

	public function testAPhotoRemovedWithoutBeingChosenKeepsTheCaret(): void {

		$result = $this->play('
			const [photo, line] = write(["photo", ""]);
			caret(line);
			EditorFormat.updateLine("#e", range);
			// La corbeille du média, au survol, sans clic sur la photo
			out.under = state();
			EditorFigure.removeNode("#e", photo.media);
			out.lines = instance.childNodes.length;
			out.caret = state().caret;

			// `Editor.selection()` replace la boîte sur la ligne du curseur, dix fois par seconde
			line.top = 100;
			EditorFormat.updateLine("#e", range);
			out.after = state();
			out.top = box.style.top;
		');

		$this->assertEquals('', $result['under']['helper'], 'le témoin : sous une photo, l\'invite est vide');
		$this->assertEquals(1, $result['lines'], 'le témoin : la figure sans média a quitté le texte');
		$this->assertEquals(1, $result['caret'], 'le curseur est toujours sur sa ligne, que la boîte suit');
		$this->assertEquals(['box' => 'flex', 'helper' => 'Les détails', 'menu' => FALSE, 'marked' => 1, 'caret' => 1], $result['after'], 'l\'éditeur redevenu vide montre son invite');
		$this->assertEquals('92px', $result['top'], 'sur la ligne vide, et non à la place d\'avant');

	}

	public function testTheHelperIsReadAgainOnceTheBoxWasHidden(): void {

		$result = $this->play('
			width = 360;
			const [line] = write([""]);
			caret(line);
			EditorFormat.updateLine("#e", range);
			out.empty = state();

			// « un », puis Entrée
			const [text, next] = write(["un", ""]);
			caret(text);
			EditorFormat.updateLine("#e", range);
			out.written = state();
			caret(next);
			EditorFormat.updateLine("#e", range);
			out.next = state();
		');

		$this->assertEquals('Les détails', $result['empty']['helper'], 'l\'éditeur vide montre son invite');
		$this->assertEquals('none', $result['written']['box'], 'le témoin : au téléphone, une ligne écrite masque la boîte');
		$this->assertEquals('flex', $result['next']['box'], 'la ligne vide qui suit la retrouve');
		$this->assertEquals('', $result['next']['helper'], 'sans l\'invite de l\'éditeur vide');

	}

	/**
	 * Un éditeur dans un panneau, où la gouttière ne tient pas : `write()` pose ses lignes (« » pour une ligne vide,
	 * « photo » pour une figure, sinon un texte), `caret()` y met le curseur, `state()` lit la boîte de ligne. Un
	 * sélecteur que ces nœuds ne connaissent pas fait échouer le cas.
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
			let captionFocused = false;
			let range = null;
			const out = {};

			const classes = names => ({
				contains: name => names.has(name),
				add: name => names.add(name),
				remove: name => names.delete(name),
				toggle: (name, force) => force ? names.add(name) : names.delete(name)
			});

			const find = (selectors, selector, owner) => {
				if(Object.hasOwn(selectors, selector) === false) {
					throw new Error("sélecteur inconnu de "+ owner +" : "+ selector);
				}
				return selectors[selector]();
			};

			const node = (tag, attrs) => ({
				nodeType: 1,
				tagName: tag,
				attrs: attrs,
				childNodes: [],
				parentElement: null,
				classList: classes(new Set()),
				style: {},
				get parentNode() {
					return this.parentElement;
				},
				get isConnected() {
					return this.parentElement !== null;
				},
				get previousSibling() {
					return this.parentElement.childNodes[this.parentElement.childNodes.indexOf(this) - 1] ?? null;
				},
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
				},
				remove() {
					this.parentElement.childNodes.splice(this.parentElement.childNodes.indexOf(this), 1);
					this.parentElement = null;
				},
				getBoundingClientRect() {
					return {top: this.top ?? 0, left: this.left ?? 300, width: 400};
				}
			});

			const append = (parent, child) => {
				child.parentElement = parent;
				parent.childNodes.push(child);
			};

			const instance = node("DIV", {"data-editor": "true", "data-figure": "1", "data-placeholder-empty": "Les détails", "data-placeholder-focus": ""});

			instance.id = "e";
			instance.dataset = {figureOnlyImage: "1", figureMosaic: "1"};
			instance.closest = () => ({getBoundingClientRect: () => ({left: 290})});
			Object.defineProperty(instance, "firstChild", {get: () => instance.childNodes[0] ?? null});

			const figures = () => instance.childNodes.filter(line => line.tagName === "FIGURE");

			instance.qs = selector => find({
				"figure.selected": () => figures().find(figure => figure.classList.contains("selected")) ?? null
			}, selector, "l\'éditeur");

			instance.qsa = (selector, each) => find({
				":scope > p[data-line-empty]": () => instance.childNodes.filter(line => line.tagName === "P" && line.hasAttribute("data-line-empty"))
			}, selector, "l\'éditeur").forEach(each);

			const newFigure = () => {

				const figure = node("FIGURE", {"data-interactive": "true"});

				// La barre de la figure choisie, que `select()` ajoute en HTML
				figure.id = "f";
				figure.bar = null;
				figure.insertAdjacentHTML = () => figure.bar = {remove: () => figure.bar = null};
				figure.qs = selector => find({
					".editor-box-figure": () => figure.bar,
					"figcaption": () => null
				}, selector, "la figure");
				figure.qsa = selector => find({
					".editor-media": () => figure.childNodes
				}, selector, "la figure");

				figure.media = node("DIV", {"data-type": "image"});
				append(figure, figure.media);

				return figure;

			};

			// La ligne `n` se tient à 50 px sous la précédente, la première à 200 px
			const write = texts => {

				instance.childNodes.length = 0;

				return texts.map((text, n) => {

					const line = (text === "photo") ? newFigure() : node("P", {});

					line.top = 200 + 50 * n;

					if(text !== "photo") {
						append(line, (text === "") ? node("BR", {}) : {nodeType: 3, parentElement: null});
					}

					append(instance, line);

					return line;

				});

			};

			const caret = line => range = {commonAncestorContainer: line.childNodes[0].nodeType === 3 ? line.childNodes[0] : line};

			// La boîte de ligne, masquée au départ comme dans `EditorFormat.start()`
			const helper = {style: {visibility: "hidden"}, innerHTML: "Les détails"};
			const box = node("DIV", {});

			box.style.display = "none";
			box.style.width = "";
			box.qs = selector => find({
				"div.editor-box-line-helper": () => helper
			}, selector, "la boîte de ligne");

			const state = () => ({
				box: box.style.display,
				helper: (helper.style.visibility === "visible") ? helper.innerHTML : null,
				menu: box.classList.contains("selected"),
				marked: instance.childNodes.filter(line => line.getAttribute("data-line-empty") === "yes").length,
				caret: (range === null) ? 0 : 1
			});

			// Les barres d\'une figure se cherchent dans l\'éditeur : celles d\'une figure sortie du texte n\'y sont plus
			const page = {
				"#e": () => instance,
				"#e-box-line": () => box,
				"#e-box-line div.editor-box-line-helper": () => helper,
				"#e .editor-box-figure": () => figures().find(figure => figure.bar !== null)?.bar ?? null,
				"#e .editor-box-figcaption": () => null,
				"#f-box-figure": () => figures().find(figure => figure.bar !== null)?.bar ?? null,
				"#f figcaption:focus": () => captionFocused ? {} : null,
				"#f blockquote:focus": () => null
			};

			const context = vm.createContext({
				document: noop,
				window: new Proxy({}, {get: (target, name) => ({
					matchMedia: query => ({matches: width <= parseInt(query.match(/max-width: ([0-9]+)px/)[1])}),
					getSelection: () => ({
						rangeCount: (range === null) ? 0 : 1,
						getRangeAt: () => range,
						removeAllRanges: () => range = null
					}),
					scrollX: 0,
					scrollY: 0
				})[name] ?? noop}),
				getComputedStyle: () => ({getPropertyValue: () => "8px"}),
				Lime: noop,
				Sortable: noop,
				GalleryEditor: noop,
				Node: {ELEMENT_NODE: 1, TEXT_NODE: 3},
				setInterval: () => 1,
				qs: (selector, each) => {
					const found = find(page, selector, "la page");
					if(each && found !== null) {
						each(found);
					}
					return found;
				},
				qsa: () => []
			});

			// L\'attribut de lime.js, dans une barre dont le HTML ne se lit pas ici
			vm.runInContext("String.prototype.attr = () => \"\"", context);

			const {Editor, EditorFormat, EditorFigure} = vm.runInContext(fs.readFileSync('.json_encode(LIME_DIRECTORY.'/framework/editor/static/js/editor.js').', "utf8") +"\n;({Editor, EditorFormat, EditorFigure})", context);

			Editor.labels = {};
			Editor.conf = {};

			'.$gestures.'

			process.stdout.write(JSON.stringify(out));
		';

		// Sans résultat, l'échec est déjà dit : les assertions du test échouent ensuite sur des valeurs nulles
		return $this->evalNode($script) ?? array_fill_keys(['before', 'after', 'selected', 'under', 'empty', 'top', 'lines', 'written', 'next', 'caret'], NULL);

	}

}
?>

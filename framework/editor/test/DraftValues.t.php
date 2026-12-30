<?php
namespace editor;

/**
 * Les champs de saisie gardés dans le brouillon d'un éditeur (option `draftPrefix`) : un texte court, un texte long ou un
 * choix dans une liste. Changés, ils tiennent le brouillon même sans texte, et reviennent avec lui. À la correction d'un
 * élément enregistré, la valeur du brouillon remplace celle du serveur, vide compris.
 *
 * editor.js tourne dans node, sur des nœuds factices qui ne portent que ce que `EditorDraft` touche.
 *
 * Lancement : dev/test package=editor file=DraftValues
 */
class DraftValuesTest extends \Test {

	const array TITLE = ['name' => 'fields[a][0]', 'type' => 'text', 'served' => ''];
	const array DETAILS = ['name' => 'fields[a][1]', 'type' => 'textarea', 'served' => 'servi'];
	const array CHOICE = ['name' => 'fields[a][2]', 'type' => 'select-one', 'served' => 'x', 'options' => ['x', 'y', 'z']];
	const array OUTSIDE = ['name' => 'name', 'type' => 'text', 'served' => ''];

	const array FIELDS = [self::TITLE, self::DETAILS, self::CHOICE, self::OUTSIDE];

	public function testAFieldKeepsTheDraftWithoutText(): void {

		$result = $this->play('
			type("fields[a][0]", "Titre");
			reload('.json_encode(self::FIELDS).');
		');

		$this->assertEquals(['fields[a][0]' => 'Titre'], $result['stored'], 'le brouillon ne porte que le champ changé');
		$this->assertEquals('Titre', $result['values']['fields[a][0]'] ?? NULL, 'le champ revient');
		$this->assertEquals('servi', $result['values']['fields[a][1]'] ?? NULL, 'l\'autre garde la valeur servie');
		$this->assertEquals('', $result['html'], 'le texte reste vide');
		$this->assertEquals(1, $result['bars'], 'la barre l\'annonce');
		$this->assertEquals(1, $result['restores'], 'et l\'écran en est prévenu');

	}

	public function testEveryKindOfFieldComesBackWithTheText(): void {

		$result = $this->play('
			write("<p>texte</p>");
			type("fields[a][0]", "Titre");
			type("fields[a][1]", "");
			type("fields[a][2]", "z");
			reload('.json_encode(self::FIELDS).');
		');

		$this->assertEquals(['fields[a][0]' => 'Titre', 'fields[a][1]' => '', 'fields[a][2]' => 'z', 'name' => ''], $result['values'], 'les trois champs reviennent, celui qui a été vidé compris');
		$this->assertEquals('<p>texte</p>', $result['html'], 'avec le texte');
		$this->assertEquals(['input fields[a][0]', 'input fields[a][1]', 'input fields[a][2]', 'change fields[a][2]'], $result['events'], 'chaque champ rempli se signale comme une saisie');

	}

	public function testAFieldChangedAfterTheTextIsKept(): void {

		$result = $this->play('
			write("<p>texte</p>");
			EditorDraft.save("#content");
			type("fields[a][0]", "Titre");
			reload('.json_encode(self::FIELDS).');
		');

		$this->assertEquals('Titre', $result['values']['fields[a][0]'] ?? NULL, 'le champ changé après le dernier mot tapé est gardé');

	}

	/**
	 * La frappe dans l'éditeur remonte aussi : son `form` est la méthode de lime.js, pas un formulaire.
	 */
	public function testTypingInTheEditorIsNotAField(): void {

		$result = $this->play('
			(listeners.input ?? []).forEach(callback => callback({target: {
				form: () => ({}),
				matches: selector => selector === ".editor",
				parentNode: null
			}}));
		');

		$this->assertEquals(FALSE, $result['dirty'], 'la frappe passe sans erreur, et l\'éditeur se signale par ses mutations');

		$result = $this->play('
			type("fields[a][0]", "Titre");
		');

		$this->assertEquals(TRUE, $result['dirty'], 'témoin : la frappe dans un champ du préfixe est signalée');

	}

	public function testAFieldOutsideThePrefixDoesNotKeepTheDraft(): void {

		$result = $this->play('
			type("name", "Hors du préfixe");
			reload('.json_encode(self::FIELDS).');
		');

		$this->assertEquals(NULL, $result['stored'], 'rien n\'est gardé');
		$this->assertEquals(0, $result['bars'], 'ni annoncé');

	}

	/**
	 * Le préfixe et le genre du champ bornent aussi ce qu'un brouillon emporte.
	 */
	public function testOnlyTheFieldsOfThePrefixAreWritten(): void {

		$fields = [...self::FIELDS, ['name' => 'fields[a][3]', 'type' => 'hidden', 'served' => '']];

		$result = $this->play('
			reload('.json_encode($fields).');
			form.elements.find(field => field.name === "name").value = "Hors du préfixe";
			form.elements.find(field => field.name === "fields[a][3]").value = "caché";
			type("fields[a][0]", "Titre");
			EditorDraft.save("#content");
		');

		$this->assertEquals(['fields[a][0]' => 'Titre'], $result['stored'], 'ni le champ hors du préfixe ni le champ caché');

		$result = $this->play('
			type("name", "Hors du préfixe");
		');

		$this->assertEquals(FALSE, $result['dirty'], 'un champ hors du préfixe ne signale rien à l\'éditeur');

	}

	public function testAListServedOnItsSecondChoiceStartsFromIt(): void {

		$fields = [['served' => 'y'] + self::CHOICE];

		$result = $this->play('
			reload('.json_encode($fields).');
			EditorDraft.touch("#content");
			EditorDraft.save("#content");
		');

		$this->assertEquals(NULL, $result['stored'], 'une liste intacte ne tient pas de brouillon');

		$result = $this->play('
			reload('.json_encode($fields).');
			type("fields[a][2]", "x");
			reload('.json_encode($fields).');
		');

		$this->assertEquals('x', $result['values']['fields[a][2]'] ?? NULL, 'le premier choix de la liste est un changement');

	}

	public function testBackToTheServedValuesForgetsTheDraft(): void {

		$result = $this->play('
			type("fields[a][0]", "Titre");
			EditorDraft.save("#content");
			type("fields[a][0]", "");
			EditorDraft.save("#content");
		');

		$this->assertEquals(NULL, $result['stored'], 'un champ revenu à sa valeur servie n\'a plus rien à garder');

	}

	/**
	 * Un champ que l'écran cache, celui d'un salon qui n'est pas choisi, garde sa valeur sans que la barre l'annonce.
	 */
	public function testOnlyAFieldShownIsAnnounced(): void {

		$play = fn(?string $hidden, string $text = ''): array => $this->play('
			'.($text === '' ? '' : 'write('.json_encode($text).');').'
			type("fields[a][0]", "Titre");
			reload('.json_encode([['hidden' => $hidden] + self::TITLE, self::DETAILS]).');
		');

		$result = $play('form');
		$this->assertEquals([0, 'Titre'], [$result['bars'], $result['values']['fields[a][0]'] ?? NULL], 'caché dans le formulaire, il revient sans barre');

		$this->assertEquals(1, $play('form', '<p>texte</p>')['bars'], 'le texte récupéré l\'annonce, champ caché ou non');
		$this->assertEquals(1, $play('page')['bars'], 'dans un formulaire caché en entier, la barre se montrera avec lui');
		$this->assertEquals(1, $play(NULL)['bars'], 'témoin : un champ montré');

	}

	/**
	 * Un champ retiré du formulaire ou un choix retiré de la liste s'oublie, et le reste revient.
	 */
	public function testWhatTheFormNoLongerCarriesIsForgotten(): void {

		$fields = [self::DETAILS, ['options' => ['x', 'y']] + self::CHOICE];

		$result = $this->play('
			type("fields[a][0]", "Titre");
			type("fields[a][1]", "Détails");
			type("fields[a][2]", "z");
			reload('.json_encode($fields).');
		');

		$this->assertEquals(['fields[a][1]' => 'Détails', 'fields[a][2]' => 'x'], $result['values'], 'seul le champ que le formulaire porte encore revient');

		$result = $this->play('
			type("fields[a][0]", "Titre");
			reload('.json_encode($fields).');
		');

		$this->assertEquals(0, $result['bars'], 'rien ne s\'annonce quand rien ne revient');
		$this->assertEquals(NULL, $result['stored'], 'et le brouillon part');

	}

	/**
	 * Firefox remet dans les champs d'une page rechargée ce qui y était tapé : le départ reste la valeur servie.
	 */
	public function testAValuePutBackByTheBrowserIsStillADraft(): void {

		$result = $this->play('
			type("fields[a][0]", "Titre");
			reload('.json_encode(self::FIELDS).', {"fields[a][0]": "Titre"});
			EditorDraft.touch("#content");
			EditorDraft.save("#content");
		');

		$this->assertEquals(['fields[a][0]' => 'Titre'], $result['stored'], 'le brouillon n\'est pas oublié');

	}

	public function testCancelGivesTheServedValuesBack(): void {

		$result = $this->play('
			type("fields[a][1]", "changé");
			type("fields[a][2]", "y");
			reload('.json_encode(self::FIELDS).');
			EditorDraft.cancel("#content");
			EditorDraft.save("#content");
		');

		$this->assertEquals(['fields[a][0]' => '', 'fields[a][1]' => 'servi', 'fields[a][2]' => 'x', 'name' => ''], $result['values'], 'les champs reprennent leur valeur servie');
		$this->assertEquals(NULL, $result['stored'], 'le brouillon est oublié');

	}

	public function testASavedFormStartsFromItsNewValues(): void {

		$result = $this->play('
			type("fields[a][0]", "Titre");
			EditorDraft.save("#content");
			EditorDraft.flushForm(form);
			EditorDraft.touch("#content");
			EditorDraft.save("#content");
		');

		$this->assertEquals(NULL, $result['stored'], 'ce qui vient d\'être enregistré n\'est plus un brouillon');

	}

	public function testTheBarLeavesOnceTheRestoredDraftIsSaved(): void {

		$result = $this->play('
			type("fields[a][0]", "Titre");
			reload('.json_encode(self::FIELDS).');
		');

		$this->assertEquals(1, $result['bars'], 'témoin : la barre annonce la reprise');

		$result = $this->play('
			type("fields[a][0]", "Titre");
			reload('.json_encode(self::FIELDS).');
			EditorDraft.flushForm(form);
		');

		$this->assertEquals(0, $result['bars'], 'enregistré, il n\'y a plus de version initiale à laquelle revenir');

	}

	/**
	 * Le témoin : sans l'option, un champ ne tient pas de brouillon.
	 */
	public function testWithoutTheOptionAFieldIsNotKept(): void {

		$result = $this->play('
			type("fields[a][0]", "Titre");
			reload('.json_encode(self::FIELDS).');
		', NULL);

		$this->assertEquals(NULL, $result['stored']);
		$this->assertEquals('', $result['values']['fields[a][0]'] ?? NULL);

	}

	public function testTheOptionIsWrittenOnTheEditor(): void {

		$h = new EditorUi()->field('content', ['draft' => 'topic-1', 'draftPrefix' => 'fields[']);
		$this->assertTrue(str_contains($h, ' data-draft-prefix="fields["'), 'le préfixe est donné à l\'éditeur');

		$h = new EditorUi()->field('content', ['draft' => 'topic-1']);
		$this->assertTrue(str_contains($h, 'data-draft="topic-1"'), 'témoin : un éditeur à brouillon');
		$this->assertFalse(str_contains($h, 'data-draft-prefix'), 'sans préfixe quand l\'écran n\'en donne pas');

	}

	/**
	 * Un formulaire de FIELDS et son éditeur vide, puis `$gestures` : `type()` et `write()` jouent une saisie, `reload()`
	 * enregistre le brouillon et sert un nouveau formulaire, avec les valeurs que le navigateur y remet.
	 */
	private function play(string $gestures, ?string $prefix = 'fields['): array {

		$script = '
			const vm = require("vm");
			const fs = require("fs");

			const noop = new Proxy(function() {}, {
				get: (target, name) => (name === Symbol.toPrimitive) ? () => "" : noop,
				apply: () => noop,
				construct: () => noop
			});

			const storage = {};

			const sessionStorage = {
				getItem: key => storage[key] ?? null,
				setItem: (key, value) => storage[key] = value,
				removeItem: key => delete storage[key]
			};

			const listeners = {};
			let events = [];
			let bars = 0;
			let restores = 0;
			let form = null;
			let instance = null;

			const template = () => {

				let html = "";

				return {
					set innerHTML(value) {
						html = value;
					},
					content: {
						get html() {
							return html;
						},
						childNodes: [],
						querySelectorAll: () => [],
						querySelector: () => null,
						get textContent() {
							return html.replace(/<[^>]*>/g, "");
						}
					}
				};

			};

			const document = new Proxy({}, {
				get: (target, name) => {
					if(name === "createElement") {
						return tag => (tag === "template") ? template() : noop;
					}
					if(name === "addEventListener") {
						return (type, callback) => (listeners[type] ??= []).push(callback);
					}
					// Comme lime.js : la cible et ses parents, chacun jugé par le sélecteur
					if(name === "delegateEventListener") {
						return (type, selector, callback) => (listeners[type] ??= []).push(e => {
							for(let node = e.target; node; node = node.parentNode) {
								if(node.matches(selector)) {
									callback.call(node, e);
								}
							}
						});
					}
					return noop;
				}
			});

			const getField = (field, kept) => ({
				name: field.name,
				type: field.type,
				value: kept[field.name] ?? field.served,
				defaultValue: field.served,
				options: field.options?.map(value => ({value: value, defaultSelected: value === field.served})),
				parentNode: null,
				// Le bloc `.hide` qui cache le champ : dans le formulaire, ou au-dessus de lui
				closest: selector => (selector === ".hide" && field.hidden) ? {inForm: field.hidden === "form"} : null,
				matches: selector => selector.split(", ").includes({"textarea": "textarea", "select-one": "select"}[field.type] ?? "input"),
				get form() {
					return form;
				},
				dispatchEvent(event) {
					events.push(event.type +" "+ this.name);
					(listeners[event.type] ?? []).forEach(callback => callback({target: this}));
				}
			});

			const open = (fields, kept = {}) => {

				instance = {
					id: "content",
					dataset: {draft: "topic-1", draftOwner: "1", draftPrefix: '.json_encode($prefix).' ?? undefined},
					innerHTML: "",
					parentElement: {
						qs: (selector, callback) => {
							if(bars > 0) {
								callback?.({remove: () => bars--});
								return {};
							}
							return null;
						}
					},
					insertAdjacentHTML: () => bars++,
					replaceChildren(fragment) {
						this.innerHTML = fragment.html;
					},
					dispatchEvent: event => {
						restores += (event.type === "editorDraftRestore") ? 1 : 0;
					},
					closest: () => form,
					qsa: () => [],
					cloneNode() {
						return {innerHTML: this.innerHTML, qsa: () => []};
					}
				};

				form = {
					contains: node => node.inForm,
					elements: [{name: "", type: "fieldset"}, ...fields.map(field => getField(field, kept))],
					qsa: (selector, callback) => {
						if(selector !== ".editor[data-draft-prefix]" || instance.dataset.draftPrefix !== undefined) {
							callback(instance);
						}
					}
				};

				events = [];
				bars = 0;
				restores = 0;

				EditorDraft.start("#content", "");

			};

			const type = (name, value) => {
				const field = form.elements.find(field => field.name === name);
				field.value = value;
				field.dispatchEvent({type: "input"});
			};

			const write = html => {
				instance.innerHTML = html;
				EditorDraft.touch("#content");
			};

			const reload = (fields, kept) => {
				EditorDraft.save("#content");
				EditorDraft.end("#content");
				open(fields, kept);
			};

			const context = vm.createContext({
				document: document,
				window: noop,
				Lime: noop,
				sessionStorage: sessionStorage,
				CustomEvent: class { constructor(type) { this.type = type; } },
				Event: class { constructor(type) { this.type = type; } },
				setInterval: () => 1,
				clearInterval: () => {},
				qs: () => instance
			});

			const {EditorDraft, EditorFigure, Editor} = vm.runInContext(fs.readFileSync('.json_encode(LIME_DIRECTORY.'/framework/editor/static/js/editor.js').', "utf8") +"\n;({EditorDraft, EditorFigure, Editor})", context);

			EditorFigure.reorganizeInstance = () => {};
			Editor.labels = {};

			open('.json_encode(self::FIELDS).');

			'.$gestures.'

			const stored = sessionStorage.getItem("editor-draft:topic-1");

			process.stdout.write(JSON.stringify({
				bars: bars,
				restores: restores,
				dirty: EditorDraft.instances["#content"].dirty,
				events: events,
				html: instance.innerHTML,
				values: Object.fromEntries(form.elements.filter(field => field.name !== "").map(field => [field.name, field.value])),
				stored: (stored === null) ? null : JSON.parse(stored).values
			}));
		';

		// Sans résultat, l'échec est déjà dit : les assertions échouent ensuite sur des valeurs nulles
		return $this->evalNode($script) ?? ['bars' => NULL, 'restores' => NULL, 'dirty' => NULL, 'events' => NULL, 'html' => NULL, 'values' => [], 'stored' => FALSE];

	}

}
?>

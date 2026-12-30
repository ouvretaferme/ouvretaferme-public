<?php
namespace util;

/**
 * Ce qu'une personne voit d'un formulaire refusé, puis corrigé. Le message du premier champ en faute se lit dans la
 * fenêtre, sous la tête et au-dessus du pied d'un panneau, et entre les barres que la page colle à l'écran, que son
 * groupe tienne dans cette place, la dépasse, ou n'ait pas de boîte (`display: contents`). Le bouton d'envoi reste
 * cerclé de rouge (`form-error` sur le formulaire) tant qu'un champ est en faute, et plus après, que la correction
 * vienne d'une saisie ou d'un geste de l'écran. Un libellé que l'écran masque n'emporte pas le message.
 *
 * `showErrors()`, `hideErrors()` et `revealError()` (lime.js) et l'écoute de la saisie (form.js) tournent dans node,
 * extraites telles quelles, sur un arbre réduit à ses classes, ses attributs et sa mise en page. Le rendu du cerclage
 * s'éprouve dans Chrome.
 *
 * Lancement : dev/test package=util file=AlertRefusal
 */
class AlertRefusalTest extends \Test {

	const int WINDOW = 800;

	const int WIDTH = 360;

	/** Les barres collées à l'écran d'un téléphone, en haut et en bas : leur haut et leur hauteur. */
	const array BARS = [[0, 50], [750, 50]];

	/**
	 * Deux champs refusés : corriger le premier laisse le bouton cerclé, corriger le second l'éteint.
	 */
	public function testTheButtonStaysMarkedUntilTheLastField() {

		foreach(['le geste d\'un écran' => 'hide', 'une saisie' => 'type'] as $label => $gesture) {

			$result = $this->play([$this->getGroup('name', 100, 60), $this->getGroup('date', 200, 60)], ['name.check', 'date.check'], '
				state();
				'.$gesture.'(field("name"));
				state();
				'.$gesture.'(field("date"));
				state();
			');

			$this->assertEquals([
				['form' => TRUE, 'fields' => ['name', 'date'], 'messages' => 2],
				['form' => TRUE, 'fields' => ['date'], 'messages' => 1],
				['form' => FALSE, 'fields' => [], 'messages' => 0],
			], $result['states'] ?? NULL, $label.' : le bouton reste cerclé tant qu\'un champ est en faute');

		}

	}

	/**
	 * Un écran efface parfois le bloc qui contient le champ en faute, et non le champ.
	 */
	public function testABlockAroundTheFieldClearsTheButton() {

		$block = ['classes' => ['block'], 'box' => [100, 60], 'children' => [$this->getGroup('name', 100, 60)]];

		$result = $this->play([$block], ['name.check'], '
			state();
			hide(form.querySelector(".block"));
			state();
		');

		$this->assertEquals([
			['form' => TRUE, 'fields' => ['name'], 'messages' => 1],
			['form' => FALSE, 'fields' => [], 'messages' => 0],
		], $result['states'] ?? NULL, 'le refus du bloc effacé, le bouton n\'est plus cerclé');

	}

	/**
	 * Un refus sans champ se dit dans le bandeau, et rien dans le formulaire ne le lève : ni l'effacement d'un champ
	 * sans faute, ni la saisie.
	 */
	public function testARefusalWithoutFieldIsNotLifted() {

		$result = $this->play([$this->getGroup('name', 100, 60)], ['closed'], '
			state();
			hide(field("name"));
			type(field("name"));
			state();
		');

		$this->assertEquals(['closed'], $result['banner'] ?? NULL, 'le refus est au bandeau');
		$this->assertEquals([
			['form' => TRUE, 'fields' => [], 'messages' => 0],
			['form' => TRUE, 'fields' => [], 'messages' => 0],
		], $result['states'] ?? NULL, 'le bouton reste cerclé');

	}

	/**
	 * Un groupe qui tient dans la fenêtre y revient entier.
	 */
	public function testAGroupThatFitsComesBackWhole() {

		$result = $this->play([$this->getGroup('dates', -300, 200)], ['dates.check']);

		$this->assertVisible($result, 'message', 0, self::WINDOW);
		$this->assertVisible($result, 'group', 0, self::WINDOW);

	}

	/**
	 * Une grille de dates plus haute que la fenêtre, son message en tête (relevé le 21/12/2026 : 52 cases à 360 px).
	 */
	public function testAGroupTallerThanTheWindowShowsItsMessage() {

		$result = $this->play([$this->getGroup('dates', -500, 1200)], ['dates.check']);

		$this->assertVisible($result, 'message', 0, self::WINDOW);

	}

	/**
	 * Le champ que la personne voit ne bouge pas, quand bien même son groupe dépasse la fenêtre.
	 */
	public function testAVisibleMessageDoesNotMove() {

		foreach(['un groupe entier' => 200, 'un groupe qui dépasse' => 1200] as $label => $height) {

			$result = $this->play([$this->getGroup('dates', 100, $height)], ['dates.check']);

			$this->assertVisible($result, 'message', 0, self::WINDOW);
			$this->assertEquals(0, $result['scrolled'] ?? NULL, $label.' : la page ne défile pas');

		}

	}

	/**
	 * Un champ rendu en `display: contents` n'a pas de boîte : son message en a une.
	 */
	public function testAGroupWithoutBoxShowsItsMessage() {

		$group = $this->getGroup('shift', -300, 60);
		$group['box'] = NULL;

		$this->assertVisible($this->play([$group], ['shift.check']), 'message', 0, self::WINDOW);

	}

	/**
	 * Un groupe qui tiendrait dans la fenêtre mais pas entre la tête et le pied d'un panneau.
	 */
	public function testAPanelShowsTheMessageBetweenItsHeaderAndFooter() {

		$result = $this->play([$this->getGroup('dates', -200, 700)], ['dates.check'], panel: TRUE);

		$this->assertVisible($result, 'message', 100, 700);

	}

	/**
	 * Un message que la fenêtre contient, mais qu'une barre collée couvre (relevé le 27/12/2026 à 360 px : message de 21
	 * à 35 px, barre jusqu'à 36).
	 */
	public function testAMessageUnderABarComesBack() {

		foreach(['sous la barre du haut' => 5, 'sous la barre du bas' => 735] as $label => $top) {

			$group = $this->getGroup('name', $top, 60);

			$this->assertEquals(0, $this->play([$group], ['name.check'])['scrolled'] ?? NULL, $label.' : témoin, sans barre le message se voit');

			$result = $this->play([$group], ['name.check'], fixed: self::BARS);

			$this->assertVisible($result, 'message', 50, 750);
			$this->assertVisible($result, 'group', 50, 750);
			$this->assertEquals(1, $result['scrolled'] ?? NULL, $label.' : le message se voit dès le premier défilement, il n\'y en a pas d\'autre');

		}

	}

	/**
	 * Un champ d'un tableau qui défile en largeur, sorti de l'écran par la droite.
	 */
	public function testAFieldOutOfTheSideComesBack() {

		$result = $this->play([$this->getGroup('name', 100, 60, left: 500)], ['name.check']);

		$this->assertVisible($result, 'message', 0, self::WINDOW);
		$this->assertTrue(($result['message']['left'] ?? self::WIDTH) < self::WIDTH, 'le message est revenu dans la largeur de l\'écran');

	}

	/**
	 * Un groupe qui tient dans la fenêtre, mais pas entre les barres : centré, il garde son message sous celle du haut.
	 */
	public function testAGroupTallerThanTheRoomBetweenTheBarsShowsItsMessage() {

		$this->assertVisible($this->play([$this->getGroup('dates', -300, 760)], ['dates.check'], fixed: self::BARS), 'message', 50, 750);

	}

	/**
	 * Un champ visible en entier entre les barres ne bouge pas, même quand il laisse passer le pointeur : l'écran rend
	 * alors ce qui est derrière lui, qui le contient.
	 */
	public function testAFieldSeenBetweenTheBarsDoesNotMove() {

		$group = $this->getGroup('name', 100, 60);

		foreach(['un champ' => $group, 'un champ sans prise au pointeur' => ['through' => TRUE] + $group] as $label => $groupCase) {

			$result = $this->play([$groupCase], ['name.check'], fixed: self::BARS);

			$this->assertVisible($result, 'message', 50, 750);
			$this->assertEquals(0, $result['scrolled'] ?? NULL, $label.' : la page ne défile pas');

		}

	}

	/**
	 * Un libellé réservé aux cartes du téléphone est masqué au bureau : le message passe dans le groupe, où il se voit.
	 */
	public function testAHiddenLabelDoesNotHideTheMessage() {

		$this->assertMessage(['hidden' => 'always'], inLabel: FALSE);

	}

	/**
	 * Un groupe sans libellé en pose un vide, masqué tant qu'il l'est : le message le montre et y reste, au-dessus du
	 * champ.
	 */
	public function testAnEmptyLabelKeepsTheMessage() {

		$this->assertMessage(['hidden' => 'empty'], inLabel: TRUE);

	}

	public function testAVisibleLabelKeepsTheMessage() {

		$this->assertMessage([], inLabel: TRUE);

	}

	/**
	 * Le message d'un champ dont le libellé porte `$label` : dans ce libellé ou dans le groupe, une fois, et affiché.
	 */
	private function assertMessage(array $label, bool $inLabel): void {

		$group = $this->getGroup('name', 100, 60);
		$group['children'][0] = $label + $group['children'][0];

		$result = $this->play([$group], ['name.check'], '
			const messages = form.querySelectorAll("p.form-error-message");
			const parent = messages[0]?.parentElement;
			states.push({
				messages: messages.length,
				label: parent?.matches(".form-control-label"),
				group: parent === field("name"),
				display: context.window.getComputedStyle(parent).display
			});
		');

		$this->assertEquals([
			['messages' => 1, 'label' => $inLabel, 'group' => ($inLabel === FALSE), 'display' => 'block'],
		], $result['states'] ?? NULL, 'le message se voit, dans '.($inLabel ? 'le libellé' : 'le groupe'));

	}

	private function assertVisible(array $result, string $name, int $top, int $bottom): void {

		$box = $result[$name] ?? NULL;

		if($this->assertTrue(is_array($box), $name.' : affiché') === FALSE) {
			return;
		}

		$this->assertTrue(($box['top'] >= $top and $box['bottom'] <= $bottom), $name.' : de '.$box['top'].' à '.$box['bottom'].' px, attendu entre '.$top.' et '.$bottom);

	}

	/**
	 * Un champ de `$height` px à `$top` px du haut de la fenêtre et `$left` px de son bord, son libellé en tête, où le
	 * refus écrit son message.
	 */
	private function getGroup(string $name, int $top, int $height, int $left = 0): array {

		return [
			'classes' => ['form-group'],
			'wrapper' => $name,
			'box' => [$top, $height],
			'left' => $left,
			'children' => [
				['classes' => ['form-control-label'], 'box' => [$top, 20], 'children' => []],
			],
		];

	}

	/**
	 * Pose les refus `$errors` (`<champ>.<étape>`, sans point pour un refus sans champ) sur un formulaire fait de
	 * `$groups`, puis joue `$scenario`, qui dispose de `form`, de `field(nom)`, de `hide(nœud)`, de `type(nœud)`, une
	 * saisie dans le champ, et de `state()`, qui relève l'état. `$fixed` pose sur la page ce qui colle à l'écran, son haut
	 * et sa hauteur. Rend les états relevés, le bandeau, le nombre de défilements et la place du premier message
	 * et de son groupe une fois la page défilée.
	 */
	private function play(array $groups, array $errors, string $scenario = '', bool $panel = FALSE, array $fixed = []): array {

		$sources = [];

		foreach([
			'lime.js' => [
				"\tstatic hideErrors(selector) {" => "\n\t};\n",
				"\tstatic showErrors(context, errors) {" => "\n\t};\n",
				"\tstatic revealError(context) {" => "\n\t};\n",
			],
			'form.js' => [
				"\ndocument.addEventListener('input', e => {\n\n\tconst wrapper = e.target.closest?.('.form-error-wrapper');" => "\n});\n",
			],
		] as $file => $heads) {

			$source = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/'.$file);
			$sources[$file] = '';

			foreach($heads as $head => $tail) {

				$start = strpos($source, $head);
				$end = ($start === FALSE) ? FALSE : strpos($source, $tail, $start);

				if($this->assertDecorPresent($end !== FALSE, $file.' porte '.trim($head)) === FALSE) {
					return [];
				}

				$sources[$file] .= substr($source, $start, $end - $start + strlen($tail));

			}

		}

		$form = [
			'classes' => ['form'],
			'box' => [0, 2000],
			'children' => $groups,
		];

		if($panel) {
			$form = ['classes' => ['panel'], 'box' => [0, self::WINDOW], 'children' => [
				['classes' => ['panel-header'], 'box' => [0, 100], 'fixed' => TRUE, 'children' => []],
				$form,
				['classes' => ['panel-footer'], 'box' => [700, 100], 'fixed' => TRUE, 'children' => []],
			]];
		}

		$page = ['classes' => ['page'], 'box' => [0, 2000], 'children' => [
			$form,
			...array_map(fn(array $bar): array => ['classes' => ['bar'], 'box' => $bar, 'fixed' => TRUE, 'children' => []], $fixed),
		]];

		$script = '
			const vm = require("vm");

			let scroll = 0;
			let side = 0;
			let scrolled = 0;

			// Un élément réduit à ses classes, à son data-wrapper et à sa place dans la page. Un sélecteur se lit par ses
			// morceaux simples ; un autre lève, pour qu\'il se relise ici au lieu de passer à vide
			class Element {

				constructor(tree, parentElement) {
					this.tag = tree.tag ?? "div";
					this.classes = new Set(tree.classes);
					this.wrapper = tree.wrapper ?? null;
					this.box = tree.box;
					this.fixed = tree.fixed ?? false;
					this.hidden = tree.hidden ?? null;
					this.left = tree.left ?? parentElement?.left ?? 0;
					this.through = (tree.through ?? false) || (parentElement?.through ?? false);
					this.parentElement = parentElement;
					this.dataset = {};
					this.classList = {
						add: (...names) => names.forEach(name => this.classes.add(name)),
						remove: (...names) => names.forEach(name => this.classes.delete(name)),
						contains: name => this.classes.has(name)
					};
					this.children = tree.children.map(child => new Element(child, this));
				}

				matches(selector) {

					if(selector === "*") {
						return true;
					}

					const parts = selector.split(" ");
					const last = parts.pop();

					if(parts.length > 0) {
						return this.matches(last) && this.parentElement !== null && this.parentElement.closest(parts.join(" ")) !== null;
					}

					const tokens = last.match(/^[a-z]+|\.[\w-]+|\[data-wrapper~="[^"]+"\]|:first-child|:not\(:empty\)/g) ?? [];

					if(tokens.join("") !== last) {
						throw new Error("Sélecteur non lu par ce test : "+ selector);
					}

					return tokens.every(token => {
						switch(token[0]) {
							case "." : return this.classes.has(token.slice(1));
							case "[" : return this.wrapper === token.slice(16, -2);
							case ":" : return token === ":first-child" ? this.parentElement?.children[0] === this : true;
							default : return this.tag === token;
						}
					});

				}

				closest(selector) {
					return this.matches(selector) ? this : (this.parentElement?.closest(selector) ?? null);
				}

				contains(node) {
					return node === this || (node.parentElement !== null && this.contains(node.parentElement));
				}

				// Ce que l\'écran montre en ce point : ce qui y est collé, sinon la page, un enfant par-dessus son parent. Ce qui
				// ne prend pas le pointeur n\'y est pas
				at(x, y) {

					const nodes = this.querySelectorAll("*").reverse().filter(node => {
						const rect = node.getBoundingClientRect();
						return node.box !== null && node.through === false && rect.top <= y && y < rect.bottom && rect.left <= x && x < rect.right;
					});

					return nodes.find(node => node.fixed) ?? nodes[0] ?? this;

				}

				querySelectorAll(selector) {
					return this.children.flatMap(child => [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]);
				}

				querySelector(selector) {
					return this.querySelectorAll(selector)[0] ?? null;
				}

				qs(selector, found = null, notFound = null) {
					const node = this.querySelector(selector);
					node !== null ? found?.(node) : notFound?.();
					return node;
				}

				qsa(selector, found = null, notFound = null) {
					const nodes = this.querySelectorAll(selector);
					nodes.length > 0 ? nodes.forEach(node => found?.(node)) : notFound?.();
					return nodes;
				}

				remove() {
					this.parentElement.children = this.parentElement.children.filter(child => child !== this);
				}

				get lastElementChild() {
					return this.children.at(-1) ?? null;
				}

				append(node) {
					node.remove();
					node.parentElement = this;
					node.box = this.box === null ? null : [this.box[0] + this.box[1], 20];
					this.children.push(node);
				}

				// `always` masque l\'élément, `empty` ne le masque que tant qu\'il est vide
				get display() {
					return (this.hidden === "always" || (this.hidden === "empty" && this.children.length === 0)) ? "none" : "block";
				}

				// Le message se pose sous le contenu de l\'élément qui le reçoit, et n\'a de place que s\'il en a une
				insertAdjacentHTML(position, html) {

					const message = html.match(/^<p class="([\w-]+)">[^<]*<\/p>$/);

					if(position !== "beforeend" || message === null) {
						throw new Error("Insertion non lue par ce test : "+ html);
					}

					this.children.push(new Element({
						tag: "p",
						classes: [message[1]],
						box: this.box === null ? null : [this.box[0] + this.box[1], 20],
						children: []
					}, this));

				}

				get offsetParent() {
					return this.box === null ? null : this.parentElement;
				}

				get offsetHeight() {
					return this.box === null ? 0 : this.box[1];
				}

				getBoundingClientRect() {

					if(this.box === null) {
						return {top: 0, bottom: 0, left: 0, right: 0};
					}

					const top = this.box[0] - (this.fixed ? 0 : scroll);

					const left = this.left - (this.fixed ? 0 : side);

					return {top: top, bottom: top + this.box[1], left: left, right: left + '.self::WIDTH.'};

				}

				scrollIntoView(options) {

					if(options.block !== "center") {
						throw new Error("Défilement non lu par ce test : "+ options.block);
					}

					const rect = this.getBoundingClientRect();

					scroll += (rect.top + rect.bottom) / 2 - '.self::WINDOW.' / 2;
					side += rect.left;
					scrolled++;

				}

			}

			const listeners = [];
			const banner = [];

			const context = vm.createContext({
				window: {innerHeight: '.self::WINDOW.', innerWidth: '.self::WIDTH.', getComputedStyle: node => ({display: node.display})},
				document: {
					addEventListener: (name, callback) => listeners.push(callback),
					elementFromPoint: (x, y) => (x >= 0 && x < '.self::WIDTH.' && y >= 0 && y < '.self::WINDOW.') ? root.at(x, y) : null
				}
			});

			vm.runInContext('.json_encode("class Alert {\n".$sources['lime.js']."}\nvar Lime = {Alert: Alert, Tab: {reveal: () => {}}};\n".$sources['form.js']).', context);

			const Alert = context.Lime.Alert;

			Alert.showStaticErrors = errors => errors.forEach(error => banner.push(error[0]));

			const root = new Element('.json_encode($page).', null);
			const form = root.querySelector(".form");
			const states = [];

			const field = name => form.querySelector("[data-wrapper~=\""+ name +"\"]");
			const hide = node => Alert.hideErrors(node);
			const type = node => listeners.forEach(listener => listener({target: node.querySelector(".form-control-label")}));

			const state = () => states.push({
				form: form.classList.contains("form-error"),
				fields: form.querySelectorAll(".form-error-wrapper").map(node => node.wrapper),
				messages: form.querySelectorAll("p.form-error-message").length
			});

			Alert.showErrors(form, '.json_encode(array_map(fn(string $error) => [$error, 'Refusé', NULL], $errors)).');

			const place = node => (node === null || node.offsetParent === null) ? null : node.getBoundingClientRect();

			'.$scenario.'

			process.stdout.write(JSON.stringify({
				states: states,
				banner: banner,
				scrolled: scrolled,
				message: place(form.querySelector("p.form-error-message")),
				group: place(form.querySelector(".form-error-wrapper"))
			}));
		';

		return $this->evalNode($script) ?? [];

	}

}
?>

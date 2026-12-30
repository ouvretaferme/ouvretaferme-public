<?php
namespace main;

require_once __DIR__.'/OmniboxFixture.php';

/**
 * Ce qui referme la liste d'une recherche : un clic hors de la boîte, y compris sur un bouton que `ajax.js` sert et dont il
 * arrête le clic, et Échap, depuis le champ comme depuis un choix. Le focus n'est que suivi, il se juge dans Chrome.
 *
 * Lancement : dev/test package=main file=OmniboxClose
 */
class OmniboxCloseTest extends \Test {

	use OmniboxFixture;

	public function testAnyButtonOutsideClosesAsAPlainOne(): void {

		$seen = $this->play('
			const seen = Object.fromEntries(["#plain", "#ajax", "#ajax-inner", "#get", "#href", "#dropdown"].map(selector => {

				const [box, folded] = setUp();

				fire(get(selector), "click");

				return [selector, [isOpen(box), isOpen(folded), folded.classList.contains("is-unfolded")]];

			}));

			return {...seen, sent: sent, location: window.location.href, menus: menus};
		');

		foreach([
			'#plain' => 'un lien ordinaire',
			'#ajax' => 'un bouton data-ajax',
			'#ajax-inner' => 'le contenu d\'un bouton data-ajax',
			'#get' => 'un lien data-get',
			'#href' => 'un lien data-href',
			'#dropdown' => 'un bouton de menu'
		] as $selector => $case) {
			$this->assertEquals([FALSE, FALSE, FALSE], $seen[$selector] ?? NULL, $case.' referme les listes et replie la boîte');
		}

		$this->assertEquals(['/recuperer', '/recuperer', 'https://www.dev/panneau'], $seen['sent'] ?? NULL, 'les requêtes partent');
		$this->assertEquals('https://www.dev/page', $seen['location'] ?? NULL, 'la page change');
		$this->assertEquals(1, $seen['menus'] ?? NULL, 'le menu s\'ouvre');

	}

	public function testAChoiceThatCarriesAnAttributeClosesNothingOfItsBox(): void {

		$seen = $this->play('
			return ["data-ajax", "data-get", "data-dropdown"].map(attribute => {

				const [box, folded] = setUp();

				return [box, folded].map(one => {

					folded.classList.add("is-unfolded");
					const item = one.querySelector(".util-omnibox-item");

					item.setAttribute(attribute, "/choix");
					one.querySelector(".util-omnibox-list").classList.add("is-open");
					fire(item, "click");

					return [isOpen(one), one.classList.contains("is-unfolded")];

				});

			});
		');

		$this->assertEquals(array_fill(0, 3, [[TRUE, FALSE], [TRUE, TRUE]]), $seen);

	}

	/** Le clic dans une recherche est un clic hors de l'autre, même quand le bouton qui le reçoit l'arrête. */
	public function testAClickInAnotherBoxClosesTheFirst(): void {

		$seen = $this->play('
			return [null, "data-ajax", "data-dropdown"].map(attribute => {

				const [box, folded] = setUp();
				const field = box.querySelector(".util-omnibox-field");

				if(attribute !== null) {
					field.setAttribute(attribute, "/ailleurs");
				}

				fire(field, "click");

				return [isOpen(box), isOpen(folded), folded.classList.contains("is-unfolded")];

			});
		');

		$this->assertEquals(array_fill(0, 3, [TRUE, FALSE, FALSE]), $seen);

	}

	/** `isFree()` mesure la liste ouverte pour dire où commence l'espace libre qui ferme le plein écran. */
	public function testAClickInFullscreenKeepsTheListForTheExit(): void {

		$seen = $this->play('
			const [box] = setUp();
			const wrapper = document.createElement("div");
			let listed = null;

			wrapper.className = "util-omnibox-wrapper";
			document.body.appendChild(wrapper);
			wrapper.appendChild(box);

			UtilOmnibox.isFree = () => {
				listed = isOpen(box);
				return false;
			};

			wrapper.omniboxPressedFree = true;
			fire(wrapper, "click");

			return [listed];
		');

		$this->assertEquals([TRUE], $seen);

	}

	/** L'appui long redessine la liste ou la page sous le pointeur : le clic qui le termine n'est pas un clic ailleurs. */
	public function testTheClickOfALongPressClosesNothing(): void {

		$seen = $this->play('
			const [box, folded] = setUp();

			vm.runInContext("MainOmniboxPress", context).swallow = true;
			fire(get("#ajax"), "click");

			return [isOpen(box), folded.classList.contains("is-unfolded"), sent];
		');

		$this->assertEquals([TRUE, TRUE, []], $seen);

	}

	/** Selon l'ordre où les pages chargent les scripts, un autre avale un clic avant que la recherche le lise. */
	public function testAClickThatAnotherScriptSwallowsStillCloses(): void {

		$seen = $this->play('
			const [box, folded] = setUp();

			window.addEventListener("click", e => {
				e.preventDefault();
				e.stopPropagation();
			}, true);
			window.listeners.unshift(window.listeners.pop());

			fire(get("#plain"), "click");

			return [isOpen(box), folded.classList.contains("is-unfolded")];
		');

		$this->assertEquals([FALSE, FALSE], $seen);

	}

	public function testClicksInsideTheBoxKeepTheirEffect(): void {

		$seen = $this->play('
			const seen = {};
			let [box, folded] = setUp();

			fire(box.querySelector(".util-omnibox-more"), "click");
			seen.more = [isOpen(box), box.querySelector(".util-omnibox-more") === null];

			fire(box.querySelector(".util-omnibox-item[data-label=Ail]"), "click");
			seen.pick = UtilOmnibox.getTokens(box).map(token => token.value);

			UtilOmnibox.render(box);
			fire(box.querySelector(".util-omnibox-token"), "click");
			seen.removed = [UtilOmnibox.getTokens(box).length, isOpen(box)];

			[box, folded] = setUp();
			fire(folded.querySelector(".util-omnibox-more"), "click");
			seen.foldedMore = [isOpen(folded), folded.classList.contains("is-unfolded")];

			fire(folded.querySelector(".util-omnibox-token"), "click");
			seen.foldedRemoved = folded.classList.contains("is-unfolded");

			return seen;
		');

		$this->assertEquals([TRUE, TRUE], $seen['more'] ?? NULL, 'la ligne qui déplie laisse la liste ouverte');
		$this->assertEquals(['serre', 'ail'], $seen['pick'] ?? NULL, 'un choix au clic pose son jeton');
		$this->assertEquals([1, TRUE], $seen['removed'] ?? NULL, 'un jeton ôté laisse la liste ouverte');
		$this->assertEquals([TRUE, TRUE], $seen['foldedMore'] ?? NULL, 'déplier une famille ne replie pas la boîte');
		$this->assertEquals(FALSE, $seen['foldedRemoved'] ?? NULL, 'ôter un jeton replie la boîte repliable');

	}

	public function testEscapeFromAChoiceClosesAndKeepsTheText(): void {

		$seen = $this->play('
			const [box] = setUp();
			const input = box.querySelector(".util-omnibox-input");
			const focused = [];

			input.focus = () => focused.push(box.omniboxRefocus);
			type(input, "a");

			fire(box.querySelector(".util-omnibox-item"), "keydown", {key: "Tab"});
			const tab = isOpen(box);

			fire(box.querySelector(".util-omnibox-item"), "keydown", {key: "Escape"});

			return [tab, isOpen(box), input.value, focused];
		');

		$this->assertEquals([TRUE, FALSE, 'a', [TRUE]], $seen, 'Échap ferme la liste, garde la saisie et rend le focus sans rouvrir');

	}

	public function testEscapeFromAChoiceInFullscreen(): void {

		$seen = $this->play('
			return ["", "a"].map(text => {

				const [box] = setUp();
				const input = box.querySelector(".util-omnibox-input");
				const calls = [];

				input.focus = () => calls.push(box.omniboxRefocus ? "focus" : "reopening focus");
				box.querySelector(".util-omnibox-token").remove();
				type(input, text);

				box.omniboxPlaceholder = {};
				UtilOmnibox.closeFullscreen = () => calls.push("closed");

				fire(box.querySelector(".util-omnibox-item"), "keydown", {key: "Escape"});
				const first = [isOpen(box), [...calls]];

				calls.length = 0;
				fire(input, "keydown", {key: "Escape"});

				return [first, calls];

			});
		');

		$this->assertEquals([FALSE, ['closed', 'focus']], $seen[0][0] ?? NULL, 'vide, le plein écran se referme');
		$this->assertEquals([FALSE, ['focus']], $seen[1][0] ?? NULL, 'avec une saisie, la liste seule se ferme et le champ reprend le focus');
		$this->assertEquals(['closed'], $seen[1][1] ?? NULL, 'l\'appui suivant, depuis le champ, referme le plein écran');

	}

	public function testEscapeFromTheField(): void {

		$seen = $this->play('
			const [box, folded] = setUp();
			const input = folded.querySelector(".util-omnibox-input");

			type(input, "a");

			fire(input, "keydown", {key: "Escape"});
			const first = [isOpen(folded), input.value, folded.classList.contains("is-unfolded")];

			fire(input, "keydown", {key: "Escape"});

			return [first, folded.classList.contains("is-unfolded")];
		');

		$this->assertEquals([[FALSE, 'a', TRUE], FALSE], $seen, 'le premier appui ferme la liste, le second replie la boîte');

	}

	/**
	 * Deux recherches ouvertes, l'une en place et l'autre repliable, chacune avec un jeton, à côté de deux boutons. Les
	 * gestes passent par `fire()`, qui arrête un événement là où un écouteur le demande, ce que le décor ne fait pas. Le
	 * menu de `lime.js`, que le décor ne porte pas, est tenu par un délégué qui arrête le clic comme lui.
	 */
	private function play(string $scenario): ?array {

		$suggestions = array_map(fn(string $label) => ['group' => 'Espèce', 'label' => $label, 'value' => mb_strtolower($label)], ['Ail', 'Aneth', 'Arroche', 'Artichaut', 'Asperge', 'Aubergine', 'Bette', 'Betterave', 'Blette', 'Brocoli']);
		$tokens = [['group' => 'Sol', 'label' => 'Serre', 'value' => 'serre']];

		$html = OmniboxUi::get(suggestions: $suggestions, tokens: $tokens, id: 'box').
			OmniboxUi::get(suggestions: $suggestions, tokens: $tokens, id: 'folded', folded: TRUE).
			'<a id="plain">Ailleurs</a>'.
			'<a id="ajax" data-ajax="/recuperer"><span id="ajax-inner">Récupérer</span></a>'.
			'<a id="get" data-get="/panneau">Voir</a>'.
			'<a id="href" data-href="https://www.dev/page">Aller</a>'.
			'<a id="dropdown" data-dropdown="bottom">Menu</a>';

		return $this->playOmnibox($html, '
			const sent = [];
			let menus = 0;

			document.delegateEventListener("click", "[data-dropdown]", function(e) {
				menus++;
				e.stopImmediatePropagation();
			});

			// Celui de `lime.js` passe avant les délégués de la recherche, chargée après lui
			document.listeners.unshift(document.listeners.pop());

			context.startWaiter = () => () => {};
			vm.runInContext("Ajax", context).Query.prototype.fetch = function() {
				sent.push(this.fetchUrl);
				return Promise.resolve();
			};

			Element.prototype.blur = () => {};
			Object.defineProperty(DocumentFragment.prototype, "firstElementChild", {get() { return this.getElements()[0]; }});
			Element.prototype.scrollIntoView = () => {};

			const fire = (target, type, init = {}) => {

				const path = [];

				for(let node = target; node; node = node.parentNode) {
					path.push(node);
				}

				path.push(window);

				let stopped = false;
				let immediate = false;

				const event = {
					type, target,
					detail: 1,
					defaultPrevented: false,
					composedPath: () => path,
					preventDefault() { this.defaultPrevented = true; },
					stopPropagation() { stopped = true; },
					stopImmediatePropagation() { stopped = immediate = true; },
					...init
				};

				for(const [node, capture] of [...path.toReversed().map(node => [node, true]), ...path.map(node => [node, false])]) {

					if(stopped) {
						break;
					}

					for(const listener of node.listeners.filter(one => one.type === type && one.capture === capture)) {

						if(immediate) {
							break;
						}

						listener.callback.call(node, event);

					}

				}

			};

			const isOpen = box => box.querySelector(".util-omnibox-list").classList.contains("is-open");

			const setUp = () => {

				open(screens.search);

				const boxes = [get("[id=box]"), get("[id=folded]")];

				boxes[1].classList.add("is-unfolded");
				boxes.forEach(box => UtilOmnibox.render(box));

				return boxes;

			};

			'.$scenario.'
		');

	}

}
?>

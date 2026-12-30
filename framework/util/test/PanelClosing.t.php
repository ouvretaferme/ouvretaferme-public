<?php
namespace util;

/**
 * Un panneau qui se ferme reste sous les yeux le temps de sa sortie (`Lime.Panel.internalClose()`), avec le bouton qui
 * l'a fermé : un second clic y referait le geste. Sa fenêtre ne reçoit donc plus rien, et le panneau garde l'appui, qui
 * irait sinon à la page du dessous. Rouvert pendant sa sortie, il sert de nouveau, comme un panneau neuf. Un panneau qui
 * s'ouvre sur un autre laisse celui du dessous où il est.
 *
 * `ajax.js`, `Lime.Panel` et `Lime.History` tournent dans node tels quels, et le panneau s'y écrit lui-même, sur un DOM
 * réduit à ce que l'ouverture, la fermeture et la réouverture touchent. Le navigateur seul applique `inert` : le test lit
 * ce qui est sous un nœud qui le porte.
 *
 * Lancement : dev/test package=util file=PanelClosing
 */
class PanelClosingTest extends \Test {

	/** Ce que porte la fenêtre : sa croix, son contenu et ses boutons. */
	const WINDOW = ['.panel-header', '.panel-body', '.panel-footer'];

	public function testClosingWindowReceivesNoGesture(): void {

		foreach([
			'par sa croix' => 'Panel.close(panel);',
			'par le retour en arrière du navigateur' => 'Panel.layer(panel, "navigation"); goBack();'
		] as $name => $closing) {

			$this->assertEquals(
				['open' => [], 'closing' => self::WINDOW],
				$this->play('
					const open = getInert();

					'.$closing.'

					return {open: open, closing: getInert()};
				'),
				'fermé '.$name.', le panneau garde les appuis que sa fenêtre ne reçoit plus'
			);

		}

	}

	/** Ouvert par un lien, le panneau a son adresse dans l'historique, et c'est le retour en arrière demandé qui le ferme. */
	public function testPanelOpenedByALinkClosesOnTheReturn(): void {

		foreach([
			'par sa croix' => 'Panel.closeLast();',
			'par Échap' => 'Panel.closeEscape({key: "Escape"});'
		] as $name => $closing) {

			$this->assertEquals(
				['moves' => [-1], 'leaving' => [], 'returned' => self::WINDOW],
				$this->play('
					Panel.layer(panel, "navigation");
					'.$closing.'
					const leaving = getInert();

					await settle();

					return {moves: moves, leaving: leaving, returned: getInert()};
				'),
				'fermé '.$name.', le panneau demande un seul retour en arrière, et sa fenêtre ne reçoit plus rien quand il vient'
			);

		}

	}

	public function testPanelReopenedWhileClosingReceivesGesturesAgain(): void {

		$this->assertEquals(
			['closing' => self::WINDOW, 'reopened' => []],
			$this->play('
				Panel.close(panel);
				const closing = getInert();

				Panel.render({id: "panel-client-create"});

				return {closing: closing, reopened: getInert()};
			'),
			'le panneau rouvert avant la fin de sa sortie reçoit de nouveau les gestes'
		);

	}

	/**
	 * La réponse du lien peut arriver pendant la sortie du panneau qu'elle rouvre. Sans sa propre adresse dans l'historique,
	 * le panneau resterait ouvert : la croix, Échap et un envoi réussi le ferment tous par un retour en arrière.
	 */
	public function testPanelReopenedByALinkWhileClosingClosesAgain(): void {

		$this->assertEquals(
			[
				'reopened' => ['/clients', '/client/client:create?category=2'],
				'moves' => [-1, -1],
				'closed' => ['/clients'],
				'inert' => self::WINDOW
			],
			$this->play('
				Panel.layer(panel, "navigation");
				Panel.closeLast();
				await settle();

				await follow("/client/client:create?category=2");
				const reopened = [...addresses];

				Panel.closeLast();
				await settle();

				return {reopened: reopened, moves: moves, closed: addresses, inert: getInert()};
			'),
			'le panneau rouvert avant la fin de sa sortie ajoute l\'adresse du lien, et sa croix le ferme'
		);

	}

	/** Un lien du panneau peut mener au même panneau : il se repeint sur place. */
	public function testOpenPanelReloadedByALinkClosesInOneReturn(): void {

		$this->assertEquals(
			[
				'reloaded' => ['/clients', '/client/client:create?category=2'],
				'moves' => [-1],
				'closed' => ['/clients'],
				'inert' => self::WINDOW
			],
			$this->play('
				Panel.layer(panel, "navigation");

				await follow("/client/client:create?category=2");
				const reloaded = [...addresses];

				Panel.closeLast();
				await settle();

				return {reloaded: reloaded, moves: moves, closed: addresses, inert: getInert()};
			'),
			'le panneau ouvert que son lien recharge remplace son adresse, et un seul retour le ferme'
		);

	}

	/** Une liste se parcourt en ouvrant ses éléments un à un : remontée à chaque ouverture, il faudrait la redescendre. */
	public function testPanelOpenedOnAnotherLeavesItWhereItIs(): void {

		$this->assertEquals(
			['above' => ['panel-group-create'], 'alone' => ['panel-client-create']],
			$this->play('
				Panel.layer(panel, "navigation");

				await follow("/client/group:create");
				const above = scrolled.splice(0);

				Panel.closeLast();
				await settle();

				await follow("/client/client:create?category=2");

				return {above: above, alone: scrolled};
			'),
			'la navigation ramène en haut le panneau qu\'elle rend, et lui seul'
		);

	}

	/**
	 * Tab sortait de la fenêtre ouverte, et repartait du haut de la page une fois celle-ci fermée (relevé le 2026-12-28).
	 * Le curseur revient à ce qui a ouvert la fenêtre, et Entrée la rouvre. Un élément qui ne le prend pas garde le départ
	 * de Tab, et son `tabindex`.
	 */
	public function testTabEntersTheWindowAndTheCursorComesBackToItsOpener(): void {

		$openings = [
			'lien au curseur' => ['Panel.close(panel); const link = addNode("a href=\"/\"", "lien"); link.focus();', 'link', 'lien', NULL],
			'lien sans le curseur, que la requête transmet' => ['Panel.close(panel); const link = addNode("a href=\"/\"", "lien");', 'link', 'lien', NULL],
			'lien d\'une autre fenêtre' => ['const link = addNode("button", "lien", panel.qs(".panel-body")); link.focus();', 'null', 'lien', NULL],
			'lien sans adresse' => ['Panel.close(panel); const link = addNode("a", "lien");', 'link', 'BODY', NULL],
			'feuille qui prend le curseur par script' => ['Panel.close(panel); const link = addNode("div tabindex=\"-1\"", "lien"); link.focus();', 'null', 'lien', '-1'],
		];

		foreach($openings as $label => [$before, $button, $active, $tabindex]) {

			$this->assertEquals(
				['opened' => ['panel-dialog', 'BODY', NULL], 'closed' => ['lien', $active, $tabindex]],
				$this->play('
					const getState = node => [starts.at(-1), page.activeElement.attributes.id ?? page.activeElement.tagName, node.attributes.tabindex ?? null];

					'.$before.'
					const group = Panel.render({id: "panel-group"}, '.$button.');
					const opened = getState(group.qs(".panel-dialog"));

					Panel.close(group);

					return {opened, closed: getState(link)};
				'),
				$label
			);

		}

	}

	/** L'entrée d'un menu refermé ne prend plus le curseur, et sert encore à la prochaine ouverture du menu. */
	public function testAnOpenerHiddenSinceKeepsItsTabindex(): void {

		$this->assertEquals(
			['closed' => 'panel-dialog', 'active' => 'BODY', 'tabindex' => '-1'],
			$this->play('
				Panel.close(panel);
				const link = addNode("a href=\"/\" tabindex=\"-1\"", "lien");
				link.focus();
				const group = Panel.render({id: "panel-group"});
				link.inert = true;
				Panel.close(group);

				return {closed: starts.at(-1), active: page.activeElement.tagName, tabindex: link.attributes.tabindex};
			')
		);

	}

	/** La recherche du menu ouvre sa fenêtre à la première lettre, et la suivante se tape encore dans le menu. */
	public function testAFieldOfThePageKeepsTheCursorWhenAWindowOpens(): void {

		foreach(['input', 'textarea', 'select', 'div tabindex="0" contenteditable="true"'] as $tag) {

			$this->assertEquals(
				['opened' => 'champ', 'closed' => 'champ', 'starts' => ['champ']],
				$this->play('
					starts.length = 0;
					addNode('.json_encode($tag).', "champ").focus();
					const group = Panel.render({id: "panel-group"}, addNode("a href=\"/\"", "lien"));
					const opened = page.activeElement.attributes.id;
					Panel.close(group);

					return {opened, closed: page.activeElement.attributes.id, starts};
				'),
				$tag
			);

		}

	}

	public function testTheCursorStaysWhereItIsWhenItsOpenerCannotTakeItBack(): void {

		$cases = [
			'lien retiré de la page' => 'link.isConnected = false;',
			'curseur déjà ailleurs dans la page' => 'addNode("button", "ailleurs").focus();',
			'fenêtre fermée sous une autre' => 'Panel.render({id: "panel-above"});',
		];

		foreach($cases as $label => $before) {

			$result = $this->play('
				Panel.close(panel);
				const link = addNode("button", "lien");
				link.focus();
				const group = Panel.render({id: "panel-group"});
				'.$before.'
				const last = starts.length;
				Panel.close(group);

				return {last, closed: starts.length};
			');

			$this->assertEquals($result['last'] ?? FALSE, $result['closed'] ?? NULL, $label);

		}

	}

	/** Un formulaire envoyé se rend dans sa fenêtre ouverte, son bouton remplacé : Tab y repartirait du haut. */
	public function testAWindowRenderedAgainKeepsItsCursorAndItsOpener(): void {

		$this->assertEquals(
			['again' => 'envoyer', 'closed' => 'lien'],
			$this->play('
				Panel.close(panel);
				const group = Panel.render({id: "panel-group"}, addNode("button", "lien"));
				const button = addNode("button", "envoyer", group.qs(".panel-body"));
				button.focus();
				button.blur();
				Panel.render({id: "panel-group"}, button);
				const again = starts.at(-1);
				Panel.close(group);

				return {again, closed: starts.at(-1)};
			')
		);

	}

	public function testAFieldTheWindowFocusesKeepsTheCursor(): void {

		$this->assertEquals(
			['active' => 'champ', 'last' => 'champ'],
			$this->play('
				Panel.paint = panel => addNode("input", "champ", panel.qs(".panel-body")).focus();
				Panel.render({id: "panel-group"}, addNode("a", "lien"));

				return {active: page.activeElement.attributes.id, last: starts.at(-1)};
			')
		);

	}

	/**
	 * Joue `$scenario` sur un panneau ouvert, et rend ce qu'il renvoie. `getInert()` rend ce qui ne reçoit plus les gestes,
	 * du panneau, de son voile et de sa fenêtre. `follow()` suit un lien, qui ouvre le panneau que son adresse nomme.
	 * `scrolled` nomme les panneaux ramenés en haut. `addresses` est l'historique du navigateur jusqu'à l'adresse
	 * affichée. `moves` garde les retours que la page lui demande, qu'il fait dans une tâche suivante, ce qu'attend
	 * `settle()`, et `goBack()` est celui de la personne. `starts` nomme les éléments d'où le navigateur a fait partir Tab,
	 * le dernier comptant seul, et `addNode()` pose un élément dans la page.
	 */
	private function play(string $scenario): array {

		$ajax = file_get_contents(__DIR__.'/../static/js/ajax.js');
		$lime = file_get_contents(__DIR__.'/../static/js/lime.js');

		$matches = [];
		$count = preg_match_all('/^Lime\.(Panel|History) = class \{.+?^\};?$/ms', $lime, $matches);

		if($this->assertEquals(2, $count, 'lime.js déclare Lime.Panel et Lime.History') === FALSE) {
			return [];
		}

		return $this->evalNode('
			const vm = require("vm");

			const noop = new Proxy(function() {}, {
				get: (target, name) => (name === Symbol.toPrimitive) ? () => "" : noop,
				apply: () => noop
			});

			class Element {

				parent = null;
				children = [];
				attributes = {};
				dataset = {};
				style = noop;
				inert = false;
				isConnected = true;

				classList = {
					add: name => this.setAttribute("class", [...this.classes, name].join(" ")),
					remove: name => this.setAttribute("class", this.classes.filter(other => other !== name).join(" ")),
					contains: name => this.classes.includes(name)
				};

				constructor(tag) {
					this.tagName = tag.toUpperCase();
				}

				get classes() {
					return (this.attributes.class ?? "").split(" ");
				}

				get descendants() {
					return this.children.flatMap(child => [child, ...child.descendants]);
				}

				get firstElementChild() {
					return this.children[0] ?? null;
				}

				get nextElementSibling() {
					return this.parent.children[this.parent.children.indexOf(this) + 1] ?? null;
				}

				setAttribute(name, value) {
					this.attributes[name] = value;
				}

				removeAttribute(name) {
					delete this.attributes[name];
				}

				getAttribute(name) {
					return this.attributes[name] ?? null;
				}

				get tabIndex() {
					return Number(this.attributes.tabindex ?? ((["BUTTON", "INPUT", "SELECT", "TEXTAREA"].includes(this.tagName) || "href" in this.attributes) ? 0 : -1));
				}

				contains(node) {
					return (node === this || this.descendants.includes(node));
				}

				// Le navigateur ne donne pas le curseur à un lien sans adresse, à un nœud sans tabindex, ni sous `inert`
				focus() {
					if((this.tabIndex >= 0 || "tabindex" in this.attributes) && isInert(this) === false) {
						page.activeElement = this;
						starts.push(this.attributes.id ?? this.attributes.class);
					}
				}

				blur() {
					page.activeElement = body;
				}

				// Un nœud se cherche par son identifiant et ses classes, ou par celles qu\'il ne porte pas
				matches(selector) {

					if(selector.includes(", ")) {
						return selector.split(", ").some(part => part === this.tagName.toLowerCase() || part.slice(1, -1) in this.attributes);
					}

					return selector.match(/:not\(\..+?\)|[#.][a-z-]+/g).every(part => {

						if(part.startsWith("#")) {
							return this.attributes.id === part.slice(1);
						}

						return part.startsWith(":not") ? this.classes.includes(part.slice(6, -1)) === false : this.classes.includes(part.slice(1));

					});

				}

				qsa(selector) {
					return selector.split(" ").reduce((nodes, part) => nodes.flatMap(node => node.descendants).filter(node => node.matches(part)), [this]);
				}

				qs(selector, found = () => {}) {

					const node = this.qsa(selector)[0] ?? null;

					if(node !== null) {
						found(node);
					}

					return node;

				}

				insertAdjacentHTML(position, html) {

					let parent = this;

					for(const [, closing, tag, attributes] of html.matchAll(/<(\/?)([a-z]+)([^>]*)>/g)) {

						if(closing === "/") {
							parent = parent.parent;
							continue;
						}

						const node = new Element(tag);

						for(const [, name, value] of attributes.matchAll(/ ([a-z-]+)="([^"]*)"/g)) {
							node.setAttribute(name, value);
						}

						node.parent = parent;
						parent.children.push(node);
						parent = node;

					}

				}

				renderInner() {}

				scrollIntoView() {
					scrolled.push(this.parent.attributes.id);
				}

				dispatchEvent() {}

			}

			const isInert = node => (node.inert || (node.parent !== null && isInert(node.parent)));

			const body = new Element("body");

			const addresses = ["/clients"];
			const moves = [];
			const scrolled = [];
			const starts = [];

			const getAddress = url => String(url).replace("https://www.dev", "");
			const getPanelId = url => "panel-"+ getAddress(url).match(/[a-z]+:[a-z]+/)[0].replace(":", "-");
			const page = {origin: "https://www.dev", activeElement: body, get href() { return this.origin + addresses.at(-1); }};
			const window = {location: page, scrollTo: () => {}, addEventListener: () => {}};

			const {Ajax, Panel} = vm.runInNewContext('.json_encode($ajax."\n".implode("\n", $matches[0])).' +"\\nLime.History.init(); ({Ajax: Ajax, Panel: Lime.Panel});", {
				Lime: {
					Alert: noop,
					Asset: noop,
					Dropdown: noop,
					getZIndex: () => 1
				},
				window: window,
				history: {
					state: null,
					pushState: (state, title, url) => addresses.push(getAddress(url)),
					replaceState: (state, title, url) => addresses.splice(-1, 1, getAddress(url)),
					go: number => {
						moves.push(number);
						setImmediate(goBack);
					}
				},
				location: page,
				performance: {getEntriesByType: () => []},
				fetch: async url => ({
					ok: true,
					status: 200,
					headers: {get: () => null},
					text: async () => JSON.stringify({
						__context: "layer",
						__panel: getPanelId(url),
						__instructions: [["js", [["pushPanel", [{id: getPanelId(url), layer: true, url: getAddress(url)}]]]]]
					})
				}),
				document: {
					body: body,
					get activeElement() { return page.activeElement; },
					location: page,
					addEventListener: () => {},
					delegateEventListener: () => {},
					dispatchEvent: () => {},
					getElementById: id => body.qs("#"+ id),
					querySelector: () => body,
					createElement: tag => ({
						content: new Element(tag),
						set innerHTML(html) { this.content.insertAdjacentHTML("beforeend", html); }
					})
				},
				CustomEvent: class {},
				Element: Element,
				screenWidthObserver: noop,
				panelHeaderObserver: noop,
				panelFooterObserver: noop,
				qs: (selector, found) => body.qs(selector, found),
				qsa: selector => body.qsa(selector),
				setTimeout: () => {},
				clearTimeout: () => {},
				HTMLFormElement: class {},
				Headers, URL, URLSearchParams
			});

			const panel = Panel.render({id: "panel-client-create"});
			panel.dataset.url = "/client/client:create";

			const follow = url => new Ajax.Navigation().url(url).fetch();

			const goBack = () => {
				addresses.pop();
				window.onpopstate({state: 1});
			};

			const settle = () => new Promise(resolve => setImmediate(resolve));


			// Un lien, un bouton ou un champ de la page, qui a le curseur quand on ouvre une fenêtre par lui
			const addNode = (tag, id, parent = body) => {
				parent.insertAdjacentHTML("beforeend", "<"+ tag +" id=\""+ id +"\"></"+ tag.split(" ")[0] +">");
				return parent.children.at(-1);
			};

			const getInert = () => [".panel", ".panel-backdrop", ".panel-header", ".panel-body", ".panel-footer"]
				.filter(selector => isInert(body.qs(selector)));

			const scenario = async () => {'.$scenario.'};

			scenario().then(result => process.stdout.write(JSON.stringify(result)));
		') ?? [];

	}

}
?>

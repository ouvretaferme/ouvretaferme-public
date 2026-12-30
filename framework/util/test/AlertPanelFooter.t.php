<?php
namespace util;

/**
 * Un bandeau (`Lime.Alert`) se pose en bas de l'écran, où le pied d'un panneau tient son bouton d'envoi. Il passe
 * au-dessus du pied qu'il couvrirait (`Lime.Alert.placeStaticBoxes()`), sinon il prend le clic à sa place : « Le tiers a
 * bien été créé. » cachait « Enregistrer » pendant cinq secondes.
 *
 * `Lime.Panel`, les méthodes du bandeau et l'observateur des pieds tournent dans node tels quels, sur un DOM réduit qui
 * porte ses mesures. L'écran y fait 800 px de haut, un pied 70 px, et un bandeau 60 px à 16 px du bas. `layout()` tient
 * lieu de la mise en page du navigateur, qui signale les tailles changées. Le rendu se juge dans Chrome.
 *
 * Lancement : dev/test package=util file=AlertPanelFooter
 */
class AlertPanelFooterTest extends \Test {

	/** La place que la feuille de style donne au bandeau. */
	const USUAL = '';

	/** Au-dessus d'un pied de 70 px et des 32 px de marge qu'une fenêtre haute garde sous elle au bout de son défilement. */
	const ABOVE = 'calc(102px + var(--space-md))';

	public function testASuccessLeavesTheFooterOfTheParentWindow(): void {

		$this->assertEquals([
			'over' => self::USUAL,
			'back' => self::ABOVE
		], $this->play('
			open("panel-operation", {footer: "Enregistrer"});
			const child = open("panel-thirdParty", {});

			Alert.showStaticSuccess("Le tiers a bien été créé.");
			const over = getBottom("alert-success");

			Panel.internalClose(child);

			return {over: over, back: getBottom("alert-success")};
		'), 'le bandeau posé sur un panneau sans pied remonte quand la fermeture rend celui du dessous et son bouton');

	}

	public function testASuccessComesAfterTheClosing(): void {

		$this->assertEquals([self::ABOVE], $this->play('
			open("panel-operation", {footer: "Enregistrer"});
			Panel.internalClose(open("panel-thirdParty", {}));

			Alert.showStaticSuccess("Le tiers a bien été créé.");

			return [getBottom("alert-success")];
		'), 'le panneau qui se ferme ne compte plus, son voisin du dessous donne la place');

	}

	public function testARefusalLeavesTheFooter(): void {

		$this->assertEquals([self::ABOVE], $this->play('
			open("panel-operation", {footer: "Enregistrer"});

			Alert.showStaticError("Refus");

			return [getBottom("alert-danger")];
		'), 'un refus, qui reste jusqu\'à sa croix, ne couvre pas le bouton qui renvoie le formulaire');

	}

	public function testTheBannerFollowsThePanel(): void {

		$this->assertEquals([
			'page' => self::USUAL,
			'opened' => self::ABOVE,
			'emptied' => self::USUAL,
			'filled' => self::ABOVE,
			'closed' => self::USUAL
		], $this->play('
			Alert.showStaticSuccess("Succès");
			const page = getBottom("alert-success");

			const panel = open("panel-note", {footer: "Enregistrer"});
			const opened = getBottom("alert-success");

			open("panel-note", {});
			const emptied = getBottom("alert-success");

			// Un script du panneau remplit le pied sans repeindre la fenêtre
			panel.qs(".panel-footer").innerHTML = "Enregistrer";
			layout();
			const filled = getBottom("alert-success");

			Panel.internalClose(panel);

			return {page: page, opened: opened, emptied: emptied, filled: filled, closed: getBottom("alert-success")};
		'), 'le bandeau suit le panneau qui s\'ouvre, se repeint, remplit son pied et se ferme');

	}

	public function testAWindowThatGrowsPushesTheBanner(): void {

		$this->assertEquals([
			'short' => self::USUAL,
			'grown' => self::ABOVE,
			'taller' => self::ABOVE,
			'back' => self::USUAL,
			'screen' => self::ABOVE
		], $this->play('
			const panel = open("panel-topic", {footer: "Envoyer", height: 300});
			const dialog = panel.qs(".panel-backdrop").nextElementSibling;

			Alert.showStaticError("Refus");
			const short = getBottom("alert-danger");

			dialog.height = 1200;
			layout();
			const grown = getBottom("alert-danger");

			dialog.height = 1300;
			layout();
			const taller = getBottom("alert-danger");

			dialog.height = 300;
			layout();
			const back = getBottom("alert-danger");

			panel.clientHeight = 350;
			layout();

			return {short: short, grown: grown, taller: taller, back: back, screen: getBottom("alert-danger")};
		'), 'une fenêtre qui grandit, ou un écran qui rétrécit, amène le pied sous le bandeau');

	}

	public function testAPanelReopenedOverAnotherGivesThePlace(): void {

		$this->assertEquals([
			'over' => self::USUAL,
			'reopened' => self::ABOVE
		], $this->play('
			open("panel-operation", {footer: "Enregistrer"});
			open("panel-thirdParty", {});

			Alert.showStaticSuccess("Succès");
			const over = getBottom("alert-success");

			open("panel-operation", {footer: "Enregistrer"});

			return {over: over, reopened: getBottom("alert-success")};
		'), 'le panneau du dessus est le dernier montré, pas le dernier de la page');

	}

	/** Au téléphone et sur un écran bas, la feuille de style tient le bandeau au-dessus de la barre du site. */
	public function testThePlaceOfTheStyleSheetCounts(): void {

		// Le bandeau va de `place` à 60 px plus haut, le pied de `800 - 48 - height`, 32 au moins, à 70 px plus haut
		foreach([
			'une fenêtre au-dessus du bandeau' => ['place' => 80, 'height' => 542, 'expected' => self::USUAL],
			'un pied sous le bandeau' => ['place' => 80, 'height' => 652, 'expected' => 'calc(170px + var(--space-md))'],
			'un pied plus bas que le bandeau' => ['place' => 120, 'height' => 1200, 'expected' => self::USUAL]
		] as $name => ['place' => $place, 'height' => $height, 'expected' => $expected]) {

			$this->assertEquals([$expected], $this->play('
				usual = '.$place.';

				open("panel-operation", {footer: "Enregistrer", height: '.$height.'});
				Alert.showStaticSuccess("Succès");

				return [getBottom("alert-success")];
			'), $name.' se juge depuis la place que la feuille donne au bandeau');

		}

	}

	/** Un succès et un refus ont chacun leur hauteur. */
	public function testEachBannerHasItsOwnHeight(): void {

		$this->assertEquals([
			'success' => self::USUAL,
			'danger' => 'calc(160px + var(--space-md))'
		], $this->play('
			open("panel-operation", {footer: "Enregistrer", height: 662});

			Alert.showStaticSuccess("Succès");
			Alert.showStaticError("Refus");
			find("alert-danger").height = 120;
			Alert.placeStaticBoxes();

			return {success: getBottom("alert-success"), danger: getBottom("alert-danger")};
		'), 'seul le bandeau assez haut pour couvrir le pied remonte');

	}

	public function testANewBannerDoesNotSlideAndALeavingOneLetsClicksThrough(): void {

		$this->assertEquals([
			'moves' => [['none', self::ABOVE], ['', self::USUAL]],
			'leaving' => 'none'
		], $this->play('
			const panel = open("panel-operation", {footer: "Enregistrer"});

			Alert.showStaticSuccess("Succès");
			const banner = find("alert-success");

			Panel.internalClose(panel);
			Alert.hideStaticSuccess();

			return {moves: banner.moves, leaving: banner.style.pointerEvents};
		'), 'le bandeau neuf apparait à sa place, le suivant y glisse, et celui qui part ne prend plus le clic');

	}

	public function testAFullWindowHasNoMarginUnderIt(): void {

		$this->assertEquals(['calc(70px + var(--space-md))'], $this->play('
			open("panel-operation", {footer: "Enregistrer", top: 0, height: 800, margin: 0});

			Alert.showStaticSuccess("Succès");

			return [getBottom("alert-success")];
		'), 'une fenêtre qui prend l\'écran a son pied au bord, comme au téléphone');

	}

	/** Le bandeau prend 76 px du bas de l'écran, ses 16 px de marge compris. */
	public function testAShortWindowKeepsTheBannerAtTheBottom(): void {

		$this->assertEquals([
			'far' => self::USUAL,
			'just' => self::USUAL,
			'touched' => 'calc(145px + var(--space-md))'
		], $this->play('
			const bottoms = {};

			for(const [name, height] of [["far", 300], ["just", 676], ["touched", 677]]) {
				const panel = open("panel-"+ name, {footer: "Enregistrer", top: 48, height: height});
				Alert.showStaticSuccess("Succès");
				bottoms[name] = getBottom("alert-success");
				Panel.internalClose(panel);
			}

			return bottoms;
		'), 'une fenêtre courte finit au-dessus du bandeau, qui ne remonte que s\'il en couvre le pied');

	}

	/**
	 * Joue `$scenario` et rend ce qu'il renvoie. `open()` rend un panneau, sa fenêtre à `top` du haut de l'écran, haute de
	 * `height`, `margin` sous elle ; sans mesure, elle dépasse l'écran. `getBottom()` rend le `bottom` posé sur un bandeau.
	 */
	private function play(string $scenario): array {

		$source = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js');

		$alert = '';

		$found = preg_match('/^const panelFooterObserver = .+?^\}\);$/ms', $source, $observer);

		if($this->assertDecorPresent($found === 1, 'lime.js déclare panelFooterObserver') === FALSE) {
			return [];
		}

		foreach(['showStaticError(message)', 'hideStaticErrors()', 'showStaticSuccess(message)', 'hideStaticSuccess()', 'hideStaticBox(id)', 'placeStaticBoxes()'] as $method) {

			$found = preg_match('/^\tstatic '.preg_quote($method, '/').' \{.+?^\t\};$/ms', $source, $matches);

			if($this->assertDecorPresent($found === 1, 'lime.js porte Lime.Alert.'.$method) === FALSE) {
				return [];
			}

			$alert .= $matches[0]."\n";

		}

		$found = preg_match('/^Lime\.Panel = class \{.+?^\};?$/ms', $source, $matches);

		if($this->assertDecorPresent($found === 1, 'lime.js déclare Lime.Panel') === FALSE) {
			return [];
		}

		return $this->evalNode('
			const vm = require("vm");

			class Box {

				constructor(classes, id = null) {
					this.id = id;
					this.classes = new Set(classes);
					this.classList = {
						add: name => this.classes.add(name),
						remove: name => this.classes.delete(name),
						contains: name => this.classes.has(name)
					};
					this.moves = [];
					this.style = this.getStyle();
					this.dataset = {};
					this.innerHTML = "";
					this.parts = {};
				}

				// Chaque place prise se garde avec la transition du moment
				getStyle() {

					const moves = this.moves;
					let current = "";

					return {
						display: "",
						transition: "",
						removeProperty: () => {},
						get bottom() {
							return current;
						},
						set bottom(value) {
							if(value !== current) {
								current = value;
								moves.push([this.transition, value]);
							}
						}
					};

				}

				getBoundingClientRect() {}

				get isConnected() {
					return true;
				}

				get textContent() {
					return this.innerHTML;
				}

				get offsetHeight() {
					return this.classes.has("panel-footer") ? (this.innerHTML === "" ? 0 : 70) : (this.height ?? 60);
				}

				qs(selector, found = () => {}) {
					const node = this.parts[selector] ?? null;
					if(node !== null) {
						found(node);
					}
					return node;
				}

				querySelector(selector) {
					return this.qs(selector);
				}

				renderInner(html) {
					this.innerHTML = html;
				}

				removeAttribute(name) {
					if(name === "id") {
						this.id = null;
					}
				}

				setAttribute() {}

				getAttribute() {
					return null;
				}

				contains() {
					return false;
				}

				focus() {}

				blur() {}

				dispatchEvent() {}

			}

			let banners = [];
			let panels = [];
			let zIndex = 1100;

			let usual = 16;

			// Le navigateur signale un nœud dont la taille a changé depuis son dernier signal, et rien quand on suit un
			// nœud déjà suivi
			const observed = new Map();
			let onResize = null;

			const layout = () => {

				const entries = [];

				observed.forEach((size, node) => {
					const sizeNew = (node.clientHeight ?? node.offsetHeight);
					if(sizeNew !== size) {
						observed.set(node, sizeNew);
						entries.push({target: node});
					}
				});

				if(entries.length > 0) {
					onResize(entries);
				}

			};

			const find = id => [...banners, ...panels].find(node => node.id === id) ?? null;
			const observer = {observe: () => {}};

			const context = vm.createContext({
				document: {
					getElementById: find,
					body: {
						classList: new Box([]).classList,
						insertAdjacentHTML: (position, html) => banners.push(new Box([], html.match(/^<div id="([\w-]+)"/)[1]))
					}
				},
				window: {getComputedStyle: node => ({marginBottom: node.margin +"px", bottom: ((node.style.bottom === "") ? usual : parseInt(node.style.bottom.slice(5)) + 16) +"px"})},
				Element: Box,
				ResizeObserver: class {
					constructor(callback) {
						onResize = callback;
					}
					observe(node) {
						if(observed.has(node) === false) {
							observed.set(node, 0);
						}
					}
					unobserve(node) {
						observed.delete(node);
					}
				},
				history: {removeArgument: () => {}},
				qs: (selector, found) => {
					const node = find(selector.slice(1));
					if(node !== null) {
						found(node);
					}
				},
				qsa: selector => {

					if(selector.startsWith("#")) {
						return banners.filter(node => node.id !== null && selector.split(", ").includes("#"+ node.id));
					}

					return panels.filter(node => selector.match(/:not\(\.[a-z-]+\)|\.[a-z-]+/g).every(part =>
						part.startsWith(":not") ? node.classes.has(part.slice(6, -1)) === false : node.classes.has(part.slice(1))
					));

				},
				CustomEvent: class {},
				screenWidthObserver: observer,
				panelHeaderObserver: observer,
				setTimeout: () => null,
				clearTimeout: () => {}
			});

			vm.runInContext('.json_encode(
				"class Alert {\n\tstatic successTimeout = null;\n".$alert."}\n".
				"var Lime = {Alert: Alert, Asset: {icon: () => ''}, Dropdown: {purge: () => {}}, History: {purgingLayers: false}};\n".
				$observer[0]."\n".$matches[0]
			).', context);

			const {Alert, Panel} = context.Lime;

			context.Lime.getZIndex = () => zIndex += 10;

			const open = (id, {footer = "", top = 48, height = 1200, margin = 32}) => {

				let panel = find(id);

				if(panel === null) {

					const dialog = new Box(["panel-dialog"]);
					Object.assign(dialog, {offsetTop: top, height: height, margin: margin});

					panel = new Box(["panel"], id);
					panel.clientHeight = 800;
					panel.parts = {
						".panel-backdrop": {nextElementSibling: dialog},
						".panel-header": new Box(["panel-header"]),
						".panel-body": new Box(["panel-body"]),
						".panel-footer": new Box(["panel-footer"])
					};

					panels.push(panel);

				}

				Panel.show(panel);
				Panel.paint(panel, {footer: footer});
				layout();

				return panel;

			};

			const getBottom = id => find(id).style.bottom;

			const scenario = () => {'.$scenario.'};

			process.stdout.write(JSON.stringify(scenario()));
		') ?? [];

	}

}
?>

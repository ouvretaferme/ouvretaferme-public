<?php
namespace util;

/**
 * Le bandeau de la page (`Lime.Alert.showStaticError()`, `showStaticSuccess()`) part en différé : `hideStaticBox()` le
 * fait pâlir puis le retire du document une demi-seconde plus tard. Un message posé pendant ce départ doit se voir. Le
 * cas se joue à chaque refus d'un formulaire envoyé par `Ajax.Navigation` sous le bandeau d'un refus précédent :
 * `renderOk()` retire le bandeau, puis la réponse pose le nouveau refus dans le même tour.
 *
 * La classe `Lime.Alert` tourne dans node, extraite telle quelle de lime.js, sur une doublure du document qui ne connaît
 * que les bandeaux posés sur `body`. Les minuteurs se jouent à la main, par délai. L'affichage se voit dans Chrome.
 *
 * Lancement : dev/test package=util file=AlertStaticBox
 */
class AlertStaticBoxTest extends \Test {

	public function testARefusalPostedWhileTheBannerLeavesStays() {

		$result = $this->play('
			Lime.Alert.showStaticError("Premier refus");
			Lime.Alert.hideStaticErrors();
			Lime.Alert.showStaticError("Second refus");
		');

		$this->assertEquals([['danger', 'Second refus']], $result['shown'] ?? NULL, 'le second refus reste à l\'écran');

	}

	public function testTheSameRefusalTwiceStays() {

		$result = $this->play('
			Lime.Alert.showStaticError("Ajoutez au moins un article");
			Lime.Alert.hideStaticErrors();
			Lime.Alert.showStaticError("Ajoutez au moins un article");
		');

		$this->assertEquals([['danger', 'Ajoutez au moins un article']], $result['shown'] ?? NULL, 'le même refus, renvoyé, reste à l\'écran');

	}

	public function testAClosedBannerLeaves() {

		$result = $this->play('
			Lime.Alert.showStaticError("Premier refus");
			Lime.Alert.hideStaticErrors();
		');

		$this->assertEquals([], $result['shown'] ?? NULL, 'la croix retire le bandeau');

	}

	public function testASuccessPostedWhileTheBannerLeavesStays() {

		$result = $this->play('
			Lime.Alert.showStaticSuccess("Vente enregistrée");
			Lime.Alert.hideStaticSuccess();
			Lime.Alert.showStaticSuccess("Article ajouté");
		');

		$this->assertEquals([['success', 'Article ajouté']], $result['shown'] ?? NULL, 'le second succès reste à l\'écran');

	}

	/**
	 * Joue `$steps` sur la classe `Lime.Alert` de lime.js, puis les minuteurs d'une demi-seconde au plus, ceux du départ
	 * des bandeaux. Rend les bandeaux encore dans le document et visibles : leur ton et leur texte.
	 */
	private function play(string $steps): array {

		$script = '
			const vm = require("vm");

			// La classe entière, de sa déclaration à l\'accolade qui la ferme en début de ligne
			const lime = require("fs").readFileSync('.json_encode(LIME_DIRECTORY.'/framework/util/static/js/lime.js').', "utf8");
			const head = "\nLime.Alert = class {";
			const tail = "\n}\n";
			const start = lime.indexOf(head);
			const end = (start === -1) ? -1 : lime.indexOf(tail, start);

			const timers = [];
			const attached = [];

			// Un bandeau : son id, ses classes et son texte. remove() le sort du document
			const createNode = (id, className) => {

				const node = {
					id: id,
					classes: new Set(className.split(" ")),
					innerHTML: "",
					style: {},
					get textContent() {
						return this.innerHTML.replace(/<[^>]*>/g, "");
					},
					removeAttribute(name) {
						if(name === "id") {
							this.id = "";
						}
					},
					remove() {
						const position = attached.indexOf(this);
						if(position !== -1) {
							attached.splice(position, 1);
						}
					}
				};

				node.classList = {
					add: name => node.classes.add(name),
					contains: name => node.classes.has(name)
				};

				return node;

			};

			const getElementById = id => attached.find(node => node.id === id) ?? null;

			const context = vm.createContext({
				document: {
					getElementById: getElementById,
					body: {
						insertAdjacentHTML(position, html) {
							const id = html.match(/id="([^"]+)"/)[1];
							const className = html.match(/class="([^"]+)"/)[1];
							attached.push(createNode(id, className));
						}
					}
				},
				history: {removeArgument: () => {}},
				qs: (selector, callback) => {
					const node = selector.startsWith("#") ? getElementById(selector.substring(1)) : null;
					if(node !== null && callback) {
						callback(node);
					}
					return node;
				},
				// Aucun bandeau rendu : placeStaticBoxes(), qui les place au-dessus du pied d\'un panneau, ne fait rien
				qsa: () => [],
				setTimeout: (callback, delay) => {
					timers.push({callback: callback, delay: delay});
					return timers.length;
				},
				clearTimeout: () => {},
				Lime: {Asset: {icon: () => ""}}
			});

			if(end === -1) {

				process.stdout.write(JSON.stringify({declared: false}));

			} else {

				vm.runInContext(lime.substring(start, end + tail.length), context);
				vm.runInContext('.json_encode($steps).', context);

				timers.filter(timer => timer.delay <= 500).forEach(timer => timer.callback());

				const shown = attached
					.filter(node => node.classes.has("util-block-remove") === false && node.style.display === "block")
					.map(node => [
						node.classes.has("util-block-danger") ? "danger" : "success",
						node.innerHTML.replace(/<a .*$/, "")
					]);

				process.stdout.write(JSON.stringify({declared: true, shown: shown}));

			}
		';

		$result = $this->evalNode($script) ?? [];

		if($this->assertDecorPresent($result['declared'] ?? FALSE, 'lime.js déclare Lime.Alert') === FALSE) {
			return [];
		}

		return $result;

	}

}
?>

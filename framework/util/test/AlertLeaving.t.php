<?php
namespace util;

/**
 * Un bandeau retiré met une demi-seconde à partir (`Lime.Alert.hideStaticBox()`). Un message posé pendant ce délai a son
 * propre bandeau, qui reste : écrit dans celui qui part, il disparaitrait avant d'être lu. Un bandeau part ainsi quand
 * la réponse à une navigation arrive, quand un panneau se ferme et sur les gestes de la caisse.
 */
class AlertLeavingTest extends \Test {

	public function testASecondRefusalSurvivesTheFirst(): void {

		$this->assertEquals([
			'during' => [['Premier refus', TRUE], ['Second refus', FALSE]],
			'after' => [['Second refus', FALSE]],
		], $this->play('
			Alert.showStaticError("Premier refus");
			Alert.hideStaticErrors();
			Alert.showStaticError("Second refus");
		'), 'le second refus a son bandeau, qui reste quand le premier est parti');

	}

	public function testASecondSuccessSurvivesTheFirst(): void {

		$this->assertEquals([
			'during' => [['Premier succès', TRUE], ['Second succès', FALSE]],
			'after' => [['Second succès', FALSE]],
		], $this->play('
			Alert.showStaticSuccess("Premier succès");
			Alert.hideStaticSuccess();
			Alert.showStaticSuccess("Second succès");
		'), 'le second succès a son bandeau, qui reste quand le premier est parti');

	}

	public function testANavigationRemovesTheSuccessAndKeepsTheRefusal(): void {

		$this->assertEquals([
			'during' => [['Refus', FALSE], ['Succès', TRUE], ['Succès de la page d\'arrivée', FALSE]],
			'after' => [['Refus', FALSE], ['Succès de la page d\'arrivée', FALSE]],
		], $this->play('
			Alert.showStaticError("Refus");
			Alert.showStaticSuccess("Succès");
			navigate();
			Alert.showStaticSuccess("Succès de la page d\'arrivée");
		'), 'la navigation retire le succès, laisse le refus, et le succès de la page d\'arrivée reste');

	}

	/**
	 * Joue `$scenario` sur les méthodes du bandeau et l'écouteur `navigationStart` de `lime.js`, dans une page réduite à
	 * ses bandeaux. Rend chaque bandeau de la page, son texte et s'il part, d'abord juste après le scénario, puis une
	 * seconde plus tard.
	 */
	private function play(string $scenario): array {

		$source = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js');

		$extracts = [];

		foreach([
			"\tstatic showStaticError(message) {" => "\n\t};\n",
			"\tstatic hideStaticErrors() {" => "\n\t};\n",
			"\tstatic showStaticSuccess(message) {" => "\n\t};\n",
			"\tstatic hideStaticSuccess() {" => "\n\t};\n",
			"\tstatic hideStaticBox(id) {" => "\n\t};\n",
			"\tstatic placeStaticBoxes() {" => "\n\t};\n",
			"\ndocument.addEventListener('navigationStart', () => {\n\n\tclearTimeout(Lime.Alert.successTimeout);" => "\n});\n",
		] as $head => $tail) {

			$start = strpos($source, $head);
			$end = ($start === FALSE) ? FALSE : strpos($source, $tail, $start);

			if($this->assertDecorPresent($end !== FALSE, 'lime.js porte '.trim($head)) === FALSE) {
				return [];
			}

			$extracts[] = substr($source, $start, $end - $start + strlen($tail));

		}

		$listener = array_pop($extracts);

		$script = '
			const vm = require("vm");

			// Un bandeau réduit à son id, à ses classes et à son texte, le lien de sa croix en moins. Le temps avance à la main
			let now = 0;
			let timers = [];
			let boxes = [];
			let onNavigation = null;

			class Box {

				constructor(id) {
					this.id = id;
					this.classes = new Set();
					this.classList = {add: name => this.classes.add(name)};
					this.style = {};
					this.innerHTML = "";
				}

				get textContent() {
					return this.innerHTML.replace(/<[^>]*>/g, "");
				}

				removeAttribute(name) {
					if(name !== "id") {
						throw new Error("Attribut non lu par ce test : "+ name);
					}
					this.id = null;
				}

				remove() {
					boxes = boxes.filter(box => box !== this);
				}

			}

			const find = id => boxes.find(box => box.id === id) ?? null;

			const context = vm.createContext({
				document: {
					getElementById: find,
					body: {insertAdjacentHTML: (position, html) => boxes.push(new Box(html.match(/^<div id="([\w-]+)"/)[1]))},
					addEventListener: (name, callback) => { onNavigation = callback; }
				},
				history: {removeArgument: () => {}},
				qs: (selector, found) => {
					const box = find(selector.slice(1));
					if(box !== null) {
						found(box);
					}
				},
				qsa: () => [],
				setTimeout: (callback, delay) => {
					const timer = {callback: callback, at: now + delay};
					timers.push(timer);
					return timer;
				},
				clearTimeout: timer => { timers = timers.filter(other => other !== timer); }
			});

			vm.runInContext('.json_encode("class Alert {\n\tstatic successTimeout = null;\n".implode("\n", $extracts)."}\nvar Lime = {Alert: Alert, Asset: {icon: () => ''}};\n".$listener).', context);

			const Alert = context.Lime.Alert;
			const navigate = () => onNavigation();
			const read = () => boxes.map(box => [box.textContent, box.classes.has("util-block-remove")]);

			'.$scenario.'

			const during = read();

			now = 1000;
			timers.filter(timer => timer.at <= now).forEach(timer => timer.callback());

			process.stdout.write(JSON.stringify({during: during, after: read()}));
		';

		return $this->evalNode($script) ?? [];

	}

}
?>

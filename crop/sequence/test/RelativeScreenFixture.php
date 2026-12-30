<?php
namespace sequence;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Un écran qui porte « Par rapport à… » (`FlowUi::getRelativeDrawer()`), joué sous node (`ScreenNodeFixture`), qui n'a pas
 * la validation native d'un champ. Le nombre de semaines y est donc jugé comme le ferait un navigateur : obligatoire,
 * entier, positif ou nul, et sans refus posé par le script. La chaine d'erreur y garde les messages, sans les dessiner.
 *
 * Un trait hors d'un `.t.php`, que chaque fichier charge par `require_once`, comme celui qu'il emploie.
 */
trait RelativeScreenFixture {

	use \util\ScreenNodeFixture;

	/**
	 * En plus de ce que donne `playScreen()`, l'écran `$screen` étant ouvert :
	 *
	 * - `openRelative()` clique sur l'onglet ou le lien, `setGap(<nombre>, <côté>)` saisit l'écart ;
	 * - `getGap()` rend le nombre et le côté affichés, ou null quand le tiroir est fermé, ses champs désactivés ;
	 * - `isRefused()` dit que le nombre de semaines retient l'envoi, `getRefusal()` rend ce que l'écran en dit, ou null ;
	 * - `getSent(<nom>, …)` rend ce que le formulaire enverrait sous ces noms.
	 *
	 * Un écran qui montre deux tiroirs passe leur parent en dernier argument.
	 */
	protected function playRelative(array $files, string $screen, array $answers, string $scenario): ?array {

		return $this->playScreen(
			['framework/util/static/js/form.js', 'crop/series/static/js/task.js', 'crop/sequence/static/js/relative.js', ...$files],
			['form' => $screen],
			$answers,
			<<<'JS'

				Element.prototype.setCustomValidity = function(message) { this.refusal = message; };

				Object.defineProperty(Element.prototype, "validationMessage", {
					get() { return (this.refusal ?? "") || (/^\d+$/.test(this.value) ? "" : "Refus du navigateur"); }
				});

				Object.defineProperty(Element.prototype, "validity", {
					get() { return {valid: this.validationMessage === ""}; }
				});

				run(document.body, `
					Lime.Alert.hideErrors = node => [node, ...node.querySelectorAll(".form-error-wrapper")].forEach(wrapper => wrapper.classList.remove("form-error-wrapper"));
					Lime.Alert.showErrors = (context, errors) => {
						Lime.Alert.hideErrors(context);
						errors.forEach(([, message, name]) => context.querySelectorAll('[data-wrapper~="'+ name +'"]').forEach(wrapper => {
							wrapper.classList.add("form-error-wrapper");
							wrapper.dataset.refusal = message;
						}));
					};
				`);

				// Un calendrier s'ouvre dans un menu, qui demande une mise en page
				run(document.body, "DateField.openWeekSelector = () => {};");

				const press = node => node.dispatchEvent(new CustomEvent("click", {bubbles: true, preventDefault: () => {}}));
				const getField = (name, parent) => parent.querySelector("[data-sequence-relative-"+ name +"]");

				const openRelative = (parent = document) => press(parent.querySelector("[data-sequence-relative-tab], a[data-action=flow-relative]"));

				const setGap = (weeks, side, parent = document) => {
					choose(getField("side", parent), side);
					type(getField("gap", parent), weeks);
				};

				const getGap = (parent = document) => {

					const isOpen = parent.querySelector("[data-sequence-relative]").classList.contains("hide") === false;
					const gap = getField("gap", parent);

					if(isOpen === gap.disabled) {
						throw new Error("Un tiroir ouvert et des champs désactivés, ou l'inverse");
					}

					return isOpen ? [gap.value, getField("side", parent).value] : null;

				};

				const isRefused = (parent = document) => getField("gap", parent).disabled === false && getField("gap", parent).validity.valid === false;
				const getRefusal = (parent = document) => parent.querySelector("[data-sequence-relative] .form-error-wrapper")?.dataset.refusal ?? null;
				const getSent = (...names) => run(get("form"), "const data = new FormData(this); return "+ JSON.stringify(names) +".map(name => data.get(name));");

				open(screens.form);

				JS
				.$scenario
		);

	}

}
?>

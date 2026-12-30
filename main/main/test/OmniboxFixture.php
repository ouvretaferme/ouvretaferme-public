<?php
namespace main;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le champ d'une recherche joué sous node : le HTML que rend l'interface et `omnibox.js` tel que livré. On y tape un texte
 * ou on y touche un point, et le test lit les lignes proposées et ce qu'Entrée prend.
 *
 * Il n'y a pas de mise en page : la place de la liste se juge dans Chrome, et `touchOmnibox()` donne les hauteurs qu'elle
 * compare.
 *
 * Un trait hors d'un `.t.php`, à charger par `require_once`, pour les raisons que donne `\util\ScreenNodeFixture`.
 */
trait OmniboxFixture {

	use \util\ScreenNodeFixture;

	/**
	 * Tape chaque texte dans le champ, puis Entrée, à l'ordinateur ou, avec `$isPhone`, sous 768 px.
	 *
	 * @param string[] $texts
	 * @return array[] Pour chaque texte, `lines`, `[libellé => adresse]` des lignes en vue, `marked`, le libellé de celle qu'Entrée
	 *   prendra, et `taken`, l'adresse où elle mène, ou NULL.
	 */
	protected function typeOmnibox(string $html, array $texts, bool $isPhone = FALSE): array {

		return $this->playOmnibox($html, ($isPhone ? 'window.matchMedia = () => ({matches: false, addEventListener: () => {}});' : '').'
			return '.json_encode($texts).'.map(text => {

				open(screens.search);

				const box = get(".util-omnibox");
				let taken = null;

				UtilOmnibox.pick = (box, item) => taken = item.href;

				type(get(".util-omnibox-input"), text);
				UtilOmnibox.enter(box);

				return {
					lines: Object.fromEntries([...box.querySelectorAll(".util-omnibox-item:not(.hide)")].map(item => [item.dataset.label, item.href])),
					marked: box.querySelector(".util-omnibox-item.is-default")?.dataset.label ?? null,
					taken: taken
				};

			});
		') ?? [];

	}

	/**
	 * Ouvre la recherche en plein écran, puis joue un appui et le clic qui le termine, chacun sur un nœud et à une hauteur.
	 *
	 * Le champ finit à 60 px et la liste, ouverte, va de 72 à 300 px.
	 *
	 * @param array[] $touches Par nom, `[nœud de l'appui, sa hauteur, nœud du clic, sa hauteur, liste ouverte]`
	 * @return string[] Par nom, « se ferme », « reste » quand rien n'a bougé, ou « se vide » quand la liste seule s'est fermée
	 */
	protected function touchOmnibox(string $html, array $touches): array {

		return $this->playOmnibox($html, '
			const touch = (type, selector, height) => {

				const path = [];

				for(let node = get(selector); node; node = node.parentElement) {
					path.push(node);
				}

				path[0].dispatchEvent(new CustomEvent(type, {
					bubbles: true,
					clientY: height,
					composedPath: () => path,
					preventDefault: () => {}
				}));

			};

			return Object.fromEntries(Object.entries('.json_encode($touches).').map(([name, [pressed, pressedHeight, clicked, clickedHeight, listed]]) => {

				open(screens.search);

				const box = get(".util-omnibox");
				let closed = false;

				// La largeur qui décide du plein écran et le clavier qui le réduit demandent un téléphone
				UtilOmnibox.isFullscreen = () => true;
				UtilOmnibox.followViewport = () => {};
				UtilOmnibox.showTail = () => {};
				UtilOmnibox.closeFullscreen = () => closed = true;
				UtilOmnibox.openFullscreen(box);

				get(".util-omnibox-field").getBoundingClientRect = () => ({bottom: 60});
				get(".util-omnibox-list").getBoundingClientRect = () => ({bottom: 300});
				get(".util-omnibox-list").classList.toggle("is-open", listed);

				touch("pointerdown", pressed, pressedHeight);
				touch("click", clicked, clickedHeight);

				return [name, closed ? "se ferme" : ((get(".util-omnibox-list").classList.contains("is-open") === listed) ? "reste" : "se vide")];

			}));
		') ?? [];

	}

	private function playOmnibox(string $html, string $scenario): ?array {

		return $this->playScreen(['main/main/static/js/omnibox.js'], ['search' => $html], [], '
			const UtilOmnibox = vm.runInContext("UtilOmnibox", context);

			document.createTextNode = text => new Text(text);

			// Un écran tactile, où une ligne survolée ne compte pas
			document.body.dataset.touch = "yes";

			// La place de la liste demande une mise en page
			UtilOmnibox.keepInScreen = () => {};
			UtilOmnibox.keepInView = () => {};

			context.Lime.History.pushLayer = () => {};

			// Aucun écouteur n\'annule ici un événement de la recherche
			const dispatchEvent = Node.prototype.dispatchEvent;

			Node.prototype.dispatchEvent = function(event) {
				dispatchEvent.call(this, event);
				return true;
			};

			'.$scenario.'
		');

	}

}
?>

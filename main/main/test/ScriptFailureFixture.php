<?php
namespace main;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Un geste qui enregistre, lancé par un script de l'écran et non par un formulaire ou un `data-ajax` : ce que la personne
 * lit quand il n'aboutit pas, l'écran étant joué par `ScreenNodeFixture`.
 *
 * Un trait, pour les tests qui n'ont pas le même parent. Il vit hors d'un `.t.php`, que le lanceur instancierait
 * (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait ScriptFailureFixture {

	use \util\ScreenNodeFixture;

	/**
	 * Joue `$scenario` sur l'écran `$screen`, déjà ouvert. `shown` garde les messages affichés, dans l'ordre : le texte d'un
	 * refus, ou « La panne. » pour celui que la page porte dans `data-ajax-failure`. `await breakDown(<rang>)` répond à une
	 * requête par une page d'erreur, 404 sans autre statut, et `await refuse(<rang>, <nom>)` par un refus de `$refusals`.
	 *
	 * @param string[] $files Les scripts de l'écran, depuis la racine du dépôt
	 * @param string[] $refusals Le nom complet de chaque refus, par nom
	 */
	protected function playFailure(array $files, string $screen, string $scenario, array $refusals = []): ?array {

		return $this->playScreen(
			$files,
			['screen' => $screen],
			array_map(fn(string $fqn) => $this->getAnswer(fn(\AjaxTemplate $t) => $t->js()->errors(new \FailAction($fqn)->getFailWatch())), $refusals),
			'
				const shown = [];
				context.Lime.Alert.showErrors = (node, errors) => shown.push(...errors.map(([, message]) => message));
				context.Lime.Alert.showStaticError = message => shown.push(message);
				document.body.dataset.ajaxFailure = "La panne.";

				const breakDown = (i, status = 404) => {
					getRequest(i).resolve({ok: false, status: status, headers: new Headers(), text: async () => "<html></html>"});
					return settle();
				};

				const refuse = (i, name) => answer(i, answers[name]);

				open(screens.screen);

				'.$scenario.'
			'
		);

	}

}
?>

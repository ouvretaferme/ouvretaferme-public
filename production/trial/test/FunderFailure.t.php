<?php
namespace trial;

require_once __DIR__.'/../../../main/main/test/ScriptFailureFixture.php';

/**
 * Un financeur s'ajoute par son propre envoi, hors du formulaire de l'essai (`TrialFunderForm.add()`) : quand la réponse
 * n'arrive pas, la personne le lit, et le nom qu'elle a écrit reste.
 *
 * Sans base. Lancement : dev/test package=trial file=FunderFailure
 */
class FunderFailureTest extends \Test {

	use \main\ScriptFailureFixture;

	public function testUnsavedFunderIsSaid(): void {

		// Ranger les financeurs à la poignée demande une bibliothèque du navigateur, et ne touche pas à l'ajout.
		$screen = str_replace(\main\FormRowsUi::getAttributes(), '', new FunderUi()->getField(new \util\FormUi(), new Trial(['id' => PHP_INT_MAX]), new \Collection()));

		$this->assertEquals([['/trial/funder:doCreate'], ['La panne.'], 'Région'], $this->playFailure(['production/trial/static/js/trial.js'], $screen, '
			type(get("#trial-funder-new"), "Région");
			click(get(".trial-funders-add a"));
			await breakDown(0);
			return [requests.map(({url}) => url), shown, get("#trial-funder-new").value];
		'));

	}

}
?>

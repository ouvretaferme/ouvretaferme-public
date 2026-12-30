<?php
namespace util;

require_once __DIR__.'/AjaxNodeFixture.php';

/**
 * Le brouillon d'un éditeur suit la réponse à l'envoi de son formulaire : enregistré, il s'oublie ; refusé ou sans réponse,
 * il reste, le texte n'étant écrit nulle part ailleurs. Un refus revient comme une réponse réussie, avec ses erreurs : il
 * effaçait le brouillon, et un panneau fermé ensuite perdait le texte sans prévenir.
 *
 * L'envoi passe par l'écouteur du formulaire (`submitAjaxForm()`). Ce que garder ou oublier fait au brouillon
 * est joué par `framework/editor/test/DraftHold.t.php`.
 *
 * Lancement : dev/test package=util file=AjaxDraft
 */
class AjaxDraftTest extends \Test {

	use AjaxNodeFixture;

	public function testASavedFormForgetsItsDraft(): void {

		$this->assertEquals(['oublié'], $this->submit('requests[0].answer({__instructions: [["js", [["success", ["Le sujet a été publié."]]]]]});'), 'le texte est enregistré');
		$this->assertEquals(['oublié'], $this->submit('requests[0].answer(redirects.closePanel);'), 'le panneau de l\'éditeur se ferme');

	}

	public function testARefusedFormKeepsItsDraft(): void {

		$this->assertEquals(['gardé'], $this->submit('requests[0].answer(refuse());'), 'le refus seul');

		$this->assertEquals(
			['gardé'],
			$this->submit('requests[0].answer({__instructions: [["qs", "#total", [["value", [12]]]], ...refuse().__instructions]});'),
			'le refus d\'une vue, qui redessine aussi une partie de l\'écran'
		);

	}

	public function testAFormWithoutAnswerKeepsItsDraft(): void {
		$this->assertEquals(['gardé'], $this->submit('requests[0].cut();'), 'le réseau coupé');
	}

	public function testAFormSentAgainAfterARefusalForgetsItsDraft(): void {

		$this->assertEquals(
			['gardé', 'oublié'],
			$this->submit('
				requests[0].answer(refuse());
				await wait(100);
				press("form[data-ajax-form]", form, button);
				await wait(80);
				requests[1].answer({__instructions: []});
			'),
			'refusé, corrigé puis enregistré'
		);

	}

	/** Envoie le formulaire, joue `$answers`, et rend ce que devient le brouillon à chaque réponse. */
	private function submit(string $answers): ?array {

		$result = $this->play('
			const button = createButton({waiter: "En cours"});

			press("form[data-ajax-form]", form, button);
			await wait(80);
			const held = drafts;

			'.$answers.'
			await wait(100);

			return {held: held, left: drafts, button: button.innerHTML, ends: draftEnds};
		');

		$this->assertEquals([1, 0, 'Créer'], [$result['held'] ?? NULL, $result['left'] ?? NULL, $result['button'] ?? NULL], 'le brouillon est tenu pendant l\'envoi, puis rendu avec le bouton');

		return $result['ends'] ?? NULL;

	}

}
?>

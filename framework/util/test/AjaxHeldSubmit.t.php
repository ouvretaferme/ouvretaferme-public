<?php
namespace util;

require_once __DIR__.'/ScreenNodeFixture.php';

/**
 * L'envoi d'un formulaire qui attend une réponse (`Ajax.HeldSubmit`) : il ne part pas avant elle, repart une seule fois
 * quand plus rien n'est attendu, et tombe si une attente échoue après lui.
 *
 * `ajax.js` tourne dans node, son écoute de la fenêtre comprise. Un envoi compte quand rien ne l'a arrêté avant l'écoute
 * du document, où form.js prend les formulaires ajax. Le banc n'arrête pas un événement : l'arrêt se lit sur lui.
 *
 * Lancement : dev/test package=util file=AjaxHeldSubmit
 */
class AjaxHeldSubmitTest extends \Test {

	use ScreenNodeFixture;

	public function testASubmitWaitsForTheAnswer(): void {

		$this->assertEquals([[], TRUE, ['save'], FALSE], $this->play('
			hold.start(form, "price");
			send(save);
			const waiting = [[...sent], isGrey(save)];
			hold.settle(form, "price", true);
			return [...waiting, sent, isGrey(save)];
		'), 'rien ne part avant la réponse, puis un seul envoi, par le même bouton, rendu');

	}

	public function testASubmitLeavesAtOnceWithNothingPending(): void {

		$this->assertEquals([['save'], ['save', 'save'], ['save', 'save', 'other']], $this->play('
			send(save);
			const before = [...sent];
			hold.start(form, "price");
			hold.settle(form, "price", true);
			send(save);
			const after = [...sent];
			hold.start(form, "price");
			send(get("#other [type=\"submit\"]"));
			return [before, after, sent];
		'), 'un formulaire sans attente, une fois la réponse arrivée, ou à côté d\'un autre qui attend, part aussitôt');

	}

	// Une demande dépassée ne se conclut jamais : celle qui la remplace lève l'attente pour les deux
	public function testAReasonTakenAgainCountsOnce(): void {

		$this->assertEquals(['save'], $this->play('
			hold.start(form, "price");
			hold.start(form, "price");
			send(save);
			hold.settle(form, "price", true);
			return sent;
		'), 'une raison reprise ne retient pas l\'envoi après sa réponse');

	}

	public function testEveryReasonIsAwaited(): void {

		$this->assertEquals([[], TRUE, ['save']], $this->play('
			hold.start(form, "price");
			hold.start(form, "photo");
			send(save);
			hold.settle(form, "price", true);
			const waiting = [[...sent], isGrey(save)];
			hold.settle(form, "photo", true);
			return [...waiting, sent];
		'), 'une réponse sur deux ne libère pas l\'envoi, la dernière si');

	}

	public function testAFailureDropsTheSubmit(): void {

		$cases = [
			'la seule attente' => ['hold.start(form, "price"); send(save); hold.settle(form, "price", false);', []],
			'la première de deux' => ['hold.start(form, "price"); hold.start(form, "photo"); send(save); hold.settle(form, "price", false); hold.settle(form, "photo", true);', []],
			'une attente d\'avant l\'envoi, dont l\'échec est déjà vu' => ['hold.start(form, "price"); hold.start(form, "photo"); hold.settle(form, "price", false); send(save); hold.settle(form, "photo", true);', ['save']],
			'une attente que rien n\'a posée' => ['hold.start(form, "photo"); send(save); hold.settle(form, "price", false); hold.settle(form, "photo", true);', ['save']],
			'un envoi redemandé après l\'échec' => ['hold.start(form, "price"); hold.start(form, "photo"); send(save); hold.settle(form, "price", false); send(save); hold.settle(form, "photo", true);', ['save']]
		];

		foreach($cases as $case => [$gestures, $sent]) {
			$this->assertEquals([$sent, FALSE], $this->play($gestures.' return [sent, isGrey(save)];'), 'l\'échec porte sur '.$case);
		}

		$this->assertEquals(['save'], $this->play('
			hold.start(form, "price");
			send(save);
			hold.settle(form, "price", false);
			send(save);
			return sent;
		'), 'après l\'échec, l\'envoi redemandé part aussitôt');

	}

	public function testTheLastSubmitReplacesTheFirst(): void {

		$this->assertEquals([[FALSE, TRUE], ['draft'], [FALSE, FALSE]], $this->play('
			hold.start(form, "price");
			send(save);
			send(draft);
			const waiting = [isGrey(save), isGrey(draft)];
			hold.settle(form, "price", true);
			return [waiting, sent, [isGrey(save), isGrey(draft)]];
		'), 'le second bouton prend la place du premier, et part seul');

	}

	public function testAKeyboardSubmitWaitsToo(): void {

		$this->assertEquals([[], TRUE, [NULL], FALSE], $this->play('
			hold.start(form, "price");
			send(null);
			const waiting = [[...sent], isGrey(save)];
			hold.settle(form, "price", true);
			return [...waiting, sent, isGrey(save)];
		'), 'sans bouton, celui du formulaire se grise, et l\'envoi repart sans bouton');

	}

	public function testAButtonGreyedByTheScreenStaysSo(): void {

		$this->assertEquals([['save'], TRUE], $this->play('
			save.classList.add("disabled");
			hold.start(form, "price");
			send(save);
			hold.settle(form, "price", true);
			return [sent, isGrey(save)];
		'), 'l\'attente ne rend que le bouton qu\'elle a grisé');

	}

	// La réponse attendue redessine souvent une partie de l'écran, bouton compris
	public function testWhatTheAnswerRemovedIsNotUsed(): void {

		$this->assertEquals([NULL], $this->play('
			hold.start(form, "price");
			send(save);
			save.remove();
			hold.settle(form, "price", true);
			return sent;
		'), 'le bouton a quitté le formulaire : l\'envoi part sans lui');

		$this->assertEquals([], $this->play('
			hold.start(form, "price");
			send(save);
			// Hors de l\'écran, l\'événement n\'atteint plus la fenêtre : la demande se compte à la source
			form.requestSubmit = () => sent.push("hors de l\'écran");
			form.remove();
			hold.settle(form, "price", true);
			return sent;
		'), 'le formulaire a quitté l\'écran : rien ne part');

		$this->assertEquals([[], FALSE], $this->play('
			const panel = document.createElement("div");
			panel.classList.add("panel", "open");
			document.body.appendChild(panel);
			panel.appendChild(form);
			hold.start(form, "price");
			send(save);
			panel.classList.add("closing");
			hold.settle(form, "price", true);
			return [sent, isGrey(save)];
		'), 'le panneau se ferme, encore dans la page le temps de sa sortie : rien ne part');

		$this->assertEquals(['save'], $this->play('
			const panel = document.createElement("div");
			panel.classList.add("panel", "open");
			document.body.appendChild(panel);
			panel.appendChild(form);
			hold.start(form, "price");
			send(save);
			hold.settle(form, "price", true);
			return sent;
		'), 'le panneau est resté ouvert : l\'envoi part');

	}

	/** `sent` garde le nom du bouton de chaque envoi, `NULL` sans bouton. */
	private function play(string $scenario): ?array {

		$form = new FormUi();

		$h = '<form id="form">'.$form->button('Enregistrer', ['type' => 'submit', 'name' => 'save']).$form->button('Brouillon', ['type' => 'submit', 'name' => 'draft']).'</form>';
		$h .= '<form id="other">'.$form->button('Chercher', ['type' => 'submit', 'name' => 'other']).'</form>';

		return $this->playScreen([], ['forms' => $h], [], '
			const sent = [];
			HTMLFormElement.prototype.requestSubmit = function(submitter = null) {

				// Comme un navigateur, qui refuse le bouton d\'un autre formulaire
				if(submitter !== null && submitter.form !== this) {
					throw new Error("Le bouton n\'est pas dans le formulaire");
				}

				this.dispatchEvent(new CustomEvent("submit", {
					bubbles: true,
					submitter: submitter,
					stopped: false,
					preventDefault: () => {},
					stopImmediatePropagation() { this.stopped = true; }
				}));

			};
			document.addEventListener("submit", event => {
				if(event.stopped === false) {
					sent.push(event.submitter?.name ?? null);
				}
			});
			open(screens.forms);
			const hold = vm.runInContext("Ajax.HeldSubmit", context);
			const form = get("#form");
			const save = get("[name=\"save\"]");
			const draft = get("[name=\"draft\"]");
			const send = submitter => (submitter?.form ?? form).requestSubmit(submitter);
			const isGrey = button => button.classList.contains("disabled");
			'.$scenario.'
		');

	}

}
?>

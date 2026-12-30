<?php
namespace communication;

/**
 * L'envoi d'une note depuis sa confirmation (`CommunicationNote.send()`, note.js). Une fois la réponse arrivée, son bouton
 * se rend, et le verrou refuse encore un second clic tant que la page demandée n'est pas là. Il le refuse en levant : aucune
 * réponse ne viendrait retirer l'attente que ce clic aurait posée, et le bouton dirait « Envoi en cours... » sans rien envoyer.
 *
 * note.js et `startWaiter()` tournent dans node tels quels, sur un bouton et un `Ajax.Query` réduits à ce qu'ils touchent.
 *
 * Lancement : dev/test package=communication file=NoteSend
 */
class NoteSendTest extends \Test {

	public function testRefusedClickLeavesTheButtonReady(): void {

		$this->assertEquals(
			[
				'sent' => ['label' => 'Envoi en cours...', 'waiting' => TRUE],
				'refused' => ['label' => 'Envoyer la notification', 'waiting' => FALSE]
			],
			$this->evalNode('
				const read = path => require("fs").readFileSync(path, "utf8");
				const [waiter] = read('.json_encode(LIME_DIRECTORY.'/framework/util/static/js/lime.js').').match(/^function startWaiter\(.+?^}$/ms);
				const source = read('.json_encode(LIME_DIRECTORY.'/internal/communication/static/js/note.js').') + waiter + "\nCommunicationNote;";

				const click = fetch => {

					const classes = new Set();
					const button = {
						dataset: {waiter: "Envoi en cours..."},
						innerHTML: "Envoyer la notification",
						classList: {add: name => classes.add(name), remove: name => classes.delete(name)},
						matches: () => false
					};

					const Note = require("vm").runInNewContext(source, {
						Ajax: {Query: class {
							method() { return this; }
							url() { return this; }
							body() { return this; }
							fetch() { return fetch(); }
						}},
						qs: () => ({form: () => ({})}),
						isUnderEditable: () => false
					});

					try {
						Note.send(button);
					} catch(error) {
						if(error !== "LOCK_FAILED") {
							throw error;
						}
					}

					return {label: button.innerHTML, waiting: classes.has("click-waiting")};

				};

				process.stdout.write(JSON.stringify({
					sent: click(() => new Promise(() => {})),
					refused: click(() => { throw "LOCK_FAILED"; })
				}));
			'),
			'un envoi dit qu\'il travaille, et un clic que le verrou refuse laisse le bouton tel qu\'il est'
		);

	}

}
?>

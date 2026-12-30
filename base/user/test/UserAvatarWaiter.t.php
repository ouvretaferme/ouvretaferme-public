<?php
namespace user;

/**
 * Les gestes de l'onglet du modèle qui postent eux-mêmes (`UserAvatarEditor.press()`, avatar.js), comme l'interrupteur de la
 * photo de profil. Chacun dit qu'il travaille dès le clic, son image se calculant avant l'envoi. L'éditeur entier partage un
 * verrou, qui refuse le geste en levant quand un autre est en route : sans être rendu, il resterait en attente sans fin.
 *
 * avatar.js et `startWaiter()` tournent dans node tels quels, sur un interrupteur et un `Ajax.Query` réduits à ce qu'ils
 * touchent.
 *
 * Lancement : dev/test package=user file=UserAvatarWaiter
 */
class UserAvatarWaiterTest extends \Test {

	public function testGestureRefusedDuringAnotherOneComesBack(): void {

		$this->assertEquals(
			['sent' => TRUE, 'refused' => FALSE],
			$this->evalNode('
				const read = path => require("fs").readFileSync(path, "utf8");
				const [waiter] = read('.json_encode(LIME_DIRECTORY.'/framework/util/static/js/lime.js').').match(/^function startWaiter\(.+?^}$/ms);
				const source = read('.json_encode(LIME_DIRECTORY.'/base/user/static/js/avatar.js').') + waiter + "\nUserAvatarEditor;";

				const isWaiting = async fetch => {

					const classes = new Set();
					const toggle = {
						dataset: {waiter: ""},
						classList: {add: name => classes.add(name), remove: name => classes.delete(name)},
						matches: () => false
					};

					const Editor = require("vm").runInNewContext(source, {
						Ajax: {Query: class {
							url() { return this; }
							body() { return this; }
							fetch() { return fetch(); }
						}},
						document: {addEventListener: () => {}},
						isUnderEditable: () => false,
						FormData
					});

					try {
						Editor.prototype.press.call({form: {}, post: Editor.prototype.post}, toggle, null, "0", "/user/avatarUpload:doPhoto");
					} catch(error) {
						if(error !== "LOCK_FAILED") {
							throw error;
						}
					}

					await new Promise(resolve => setImmediate(resolve));

					return classes.has("click-waiting");

				};

				(async () => process.stdout.write(JSON.stringify({
					sent: await isWaiting(() => new Promise(() => {})),
					refused: await isWaiting(() => { throw "LOCK_FAILED"; })
				})))();
			'),
			'un geste envoyé attend sa réponse, et un geste que le verrou refuse se rend aussitôt'
		);

	}

}
?>

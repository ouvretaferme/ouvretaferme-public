<?php
namespace journal;

/**
 * Les gestes d'un enregistrement dans la grille des écritures, pour un écran joué par `\util\ScreenNodeFixture`. L'envoi passe
 * par le script des formulaires : ce que le scénario lit dans `getSent()` est ce que le serveur recevrait.
 *
 * Un formulaire que le navigateur envoie par un script (`requestSubmit()`) y passe par les mêmes écoutes qu'un clic sur son
 * bouton. Le banc n'arrête pas un événement : l'arrêt se pose ici.
 */
trait OperationSubmitFixture {

	private const SUBMIT = <<<'JS'

		Node.prototype.listen = function(event, capture) {
			this.listeners
				.filter(listener => listener.type === event.type && listener.capture === capture)
				.forEach(listener => event.isStopped === true || listener.callback.call(this, event));
		};

		HTMLFormElement.prototype.requestSubmit = function(submitter = null) {

			this.dispatchEvent(new CustomEvent("submit", {
				bubbles: true,
				submitter: submitter,
				preventDefault: () => {},
				stopImmediatePropagation() { this.isStopped = true; }
			}));

		};

		context.startWaiter ??= () => () => {};

		// Les échecs que l'écran annonce
		const failures = [];
		document.body.dataset.ajaxFailure = "Échec";
		context.Lime.Alert.showStaticError = message => failures.push(message);

		const getSubmit = () => get(`form [type="submit"]`);

		// Un bouton en attente ne reçoit pas le clic, que la touche Entrée remplace
		const save = () => {

			if(getSubmit().disabled) {
				throw new Error("Le bouton est fermé");
			}

			get("form").requestSubmit(getSubmit());

		};

		// Le clic qui suit une réponse, sauf si l'enregistrement est déjà parti. Rend le nombre de ceux partis avant lui
		const saveShown = () => {

			const {length} = getSent();

			if(length === 0) {
				save();
			}

			return length;

		};

		const isWaiting = () => getSubmit().classList.contains("disabled");

		// Les champs `names` de chaque enregistrement parti
		const getSent = (...names) => requests
			.filter(({url}) => /:do(Allocate|Create|Update)$/.test(url))
			.map(({body}) => names.map(name => body.getAll(name).join(" puis ")));

		JS;

}
?>

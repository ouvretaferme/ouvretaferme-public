/*
 * Le retour du prestataire sur un lien dont l'avis de paiement n'est pas encore arrivé : l'état se relit toutes les
 * 4 secondes, et la réponse ramène sur la page dès que l'attente est finie (`/paiement:status`). Au bout de
 * 3 minutes, l'avis tarde au-delà de l'ordinaire : la page dit quoi faire et relit l'état une dernière fois, un
 * téléphone sorti de veille ayant pu laisser passer la confirmation sans rien demander. La surveillance s'arrête aussi
 * dès que son nœud a quitté la page.
 */
class PaymentLink {

	static delay = 4000;

	static duration = 180000;

	static watch(node) {

		const startedAt = Date.now();

		const intervalId = setInterval(() => {

			if(node.isConnected === false) {
				clearInterval(intervalId);
				return;
			}

			if(Date.now() - startedAt >= this.duration) {

				clearInterval(intervalId);

				node.qs('[data-watch="waiting"]').hidden = true;
				node.qs('[data-watch="late"]').hidden = false;

			}

			new Ajax.Query()
				.method('get')
				.url(node.dataset.url)
				.fetch();

		}, this.delay);

	}

}

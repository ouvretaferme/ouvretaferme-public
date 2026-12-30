document.delegateEventListener('click', '#pass-subscribe-point div.point-home-wrapper input', function() {

	PassSubscribe.toggleAddress(true);

});

document.delegateEventListener('click', '#pass-subscribe-point div.point-place-wrapper input', function() {

	PassSubscribe.toggleAddress(false);

});

// Au retour arrière, le navigateur recoche le point sans clic, et après `navigation.wakeup`
window.addEventListener('pageshow', () => {

	qs('#pass-subscribe-point input:checked', input => PassSubscribe.toggleAddress(input.closest('.point-home-wrapper') !== null));

});

/**
 * La souscription en ligne sur la boutique (`SubscribeUi::getCreate()`) : sur une liste de dates, la première
 * livraison choisie porte ses livraisons, son prix au prorata et ses échéances, que le résumé de la page et le titre du
 * bouton reprennent.
 * L'adresse du client ne se montre que pour un point à domicile.
 */
class PassSubscribe {

	static changeStart(input) {

		qsa('.pass-subscribe-price', node => node.innerHTML = input.dataset.price);

		if(input.dataset.deliveries !== undefined) {
			qs('#pass-subscribe-deliveries').innerHTML = input.dataset.deliveries;
			qs('#pass-subscribe-payments').innerHTML = input.dataset.payments;
		}

	}

	// Une boutique sans point à domicile n'affiche pas l'adresse
	static toggleAddress(home) {

		qs('#pass-subscribe-address', node => node.classList.toggle('hide', home === false));

	}

}

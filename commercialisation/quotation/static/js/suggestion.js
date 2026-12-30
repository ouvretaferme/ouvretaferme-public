class QuotationSuggestion {

	/**
	 * Le compte de la barre du bas, relu sur les champs à chaque prix tapé et à chaque ligne réécrite. Un prix y
	 * compte comme périmé tant que son montant est celui que la page a mis dans le champ.
	 */
	static count() {

		const bar = qs('#quotation-bar');

		if(bar === null) {
			return;
		}

		const numbers = {filled: 0, expired: 0};

		qsa('#quotation-entry .quotation-price', cell => {

			const input = cell.qs('input');

			if(input.value === '') {
				return;
			}

			numbers.filled++;

			if(cell.classList.contains('is-expired') && parseFloat(input.value) === parseFloat(input.defaultValue)) {
				numbers.expired++;
			}

		});

		MainBasketBar.count(bar, numbers);

		bar.qs('[data-count="expired"]').classList.toggle('hide', numbers.expired === 0);

	}

	/**
	 * Garde les cotations dont le nom contient chaque mot tapé, et le nombre de chaque groupe suit.
	 */
	static search(field) {

		const words = this.normalize(field.value).split(/\s+/);

		let count = 0;

		qsa('#quotation-entry .quotation-sector', group => {

			let groupCount = 0;

			group.qsa('.quotation-entry-row', row => {

				const name = this.normalize(row.qs('.util-list-subject > span').textContent);
				const match = words.every(word => name.includes(word));

				row.classList.toggle('hide', match === false);

				if(match) {
					groupCount++;
				}

			});

			group.classList.toggle('hide', groupCount === 0);
			group.qs('.util-counter').textContent = groupCount;

			count += groupCount;

		});

		qs('#quotation-none').classList.toggle('hide', count > 0);

		// Le bureau n'a pas de recherche : sur un téléphone tourné, le champ y reste tant qu'il masque des lignes
		qs('#quotation-finder').classList.toggle('hide-md-up', field.value === '');

	}

	static normalize(value) {
		return value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
	}

	/**
	 * À la confirmation, toutes les cotations reviennent : un prix refusé dont la ligne reste masquée ne se corrigerait pas.
	 */
	static clearSearch() {

		const field = qs('#quotation-search');

		if(field.value !== '') {
			field.value = '';
			this.search(field);
		}

	}

	static updateTracking(input, structure, quotation, confirm) {

		// À l'allumage, tant que la structure n'a pas coupé l'explication, c'est le
		// panneau qui active : l'interrupteur revient à sa place, et le formulaire
		// du panneau poste la même chose que lui.
		const field = input.firstParent('.field-switch');

		if(confirm && input.value === field.dataset.valueOn) {

			field.switchOff();
			input.value = field.dataset.valueOff;

			new Ajax.Query(field)
				.url('/quotation/suggestion:confirmTracking?id='+ structure +'&quotation='+ quotation)
				.method('get')
				.fetch();

			return;

		}

		const body = new URLSearchParams();

		// L'identifiant de structure va dans le corps et non dans l'URL :
		// ModulePage::write() le lit avec POST('id'), et dans la query il restait
		// invisible — la bascule échouait en silence sur « Data does not exist ».
		body.set('id', structure);
		body.set('quotation', quotation);
		body.set('tracked', input.value);

		// L'interrupteur en contexte, et non la ligne : il est aussi dans la feuille de la cotation
		new Ajax.Query(field)
			.url('/quotation/suggestion:doUpdateTracking')
			.method('post')
			.body(body)
			.showFailure()
			.fetch();

	}

	/**
	 * Répond à une suggestion de rattachement.
	 *
	 * Le contexte passé à Ajax.Query est la ligne : elle porte le verrou
	 * anti-double-envoi, et deux clics sur « Ajouter » créeraient sinon deux
	 * réponses concurrentes sur la même ligne.
	 */
	static answer(button, structure, quotation, product, status) {

		const body = new URLSearchParams();

		body.set('id', structure);
		body.set('quotation', quotation);
		body.set('product', product);
		body.set('status', status);

		// Le bouton lui-même en contexte, et non sa ligne : une fois ouvert, le
		// menu déroulant est déplacé sous <body> par le JS du framework, et
		// remonter aux parents n'y trouve plus la ligne.
		new Ajax.Query(button)
			.url('/quotation/suggestion:doAnswerSuggestion')
			.method('post')
			.body(body)
			.showFailure()
			.fetch();

	}

	static updatePause(button, structure, quotation, paused) {

		const body = new URLSearchParams();

		body.set('id', structure);
		body.set('quotation', quotation);
		body.set('paused', paused ? '1' : '0');

		if(new URLSearchParams(location.search).has('automatic')) {
			body.set('automatic', '1');
		}

		new Ajax.Query(button)
			.url('/quotation/suggestion:doUpdatePause')
			.method('post')
			.body(body)
			.showFailure()
			.fetch();

	}

	/**
	 * Bascule toutes les cotations éligibles en suivi automatique.
	 */
	static trackAll(button, structure) {

		const body = new URLSearchParams();

		body.set('id', structure);

		new Ajax.Query(button.firstParent('div'))
			.url('/quotation/suggestion:doTrackAll')
			.method('post')
			.body(body)
			.showFailure()
			.fetch();

	}

	static checkPrice(input) {

		const guard = input.firstParent('.quotation-price')?.qs('.quotation-guard');

		if(guard === null) {
			return;
		}

		const price = parseFloat(input.value);
		const min = parseFloat(input.dataset.guardMin);
		const max = parseFloat(input.dataset.guardMax);

		if(isNaN(price) || price <= 0 || (price >= min && price <= max)) {
			guard.textContent = '';
			return;
		}

		// textContent et non innerHTML : encode() protège l'attribut, dataset le rend
		// décodé, et innerHTML le relirait comme du HTML — l'aller-retour annule la
		// protection. Les messages sont fixes aujourd'hui, la porte reste fermée demain.
		guard.textContent = (price < min) ? guard.dataset.messageLow : guard.dataset.messageHigh;

	}

}

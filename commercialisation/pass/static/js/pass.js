/**
 * Les panneaux d'ajout d'un abonné (`PassUi::create()`) : la première livraison choisie montre son nombre de
 * livraisons et, sur une liste de dates, propose son prix au prorata ; un mode de règlement demande sa date, et ne
 * règle que la 1re échéance d'un abonnement en plusieurs fois. Le champ « Règlement » est rendu par le serveur, qui
 * découpe les échéances comme la souscription les écrira (`refreshPayments()`).
 */
class PassCreate {

	// Sur une liste de dates, la première livraison choisie propose son prix au prorata, qui remplace celui tapé
	static changeStart(form) {

		const select = form.qs('select[name="startAt"]');

		form.qsa('[data-start]', node => node.classList.toggle('hide', node.dataset.start !== select.value));

		const price = form.qs('input[name="price"][type="number"]');
		const chosen = form.qs('[data-start="'+ select.value +'"]');

		if(price !== null && chosen !== null) {
			price.value = chosen.dataset.price;
		}

	}

	static render(form) {

		// Une offre réglée par la cagnotte n'a ni mode, ni date, ni échéances (`PassUi::getCommonFields()`)
		if(form.qs('select[name="payments"]') === null) {
			return;
		}

		const method = (form.qs('select[name="method"]').value !== '');

		form.qs('.pass-create-paid').classList.toggle('hide', method === false);

		const several = (parseInt(form.qs('select[name="payments"]').value) > 1);

		form.qs('.pass-create-once').classList.toggle('hide', several);
		form.qs('.pass-create-several').classList.toggle('hide', several === false);

	}

	static refreshPayments(form) {

		const start = form.qs('[name="startAt"]');
		const from = form.qs('[name="from"]');
		// Une offre réglée par la cagnotte n'a pas d'échéances : la réponse redit la part de chaque livraison
		const payments = form.qs('select[name="payments"]');

		new Ajax.Query(form)
			.latest('pass-payments')
			.url('/pass/pass:payments')
			.body({
				offer: form.qs('[name="offer"]').value,
				from: (from === null) ? '' : from.value,
				startAt: (start === null) ? '' : start.value,
				price: form.qs('[name="price"]').value,
				payments: (payments === null) ? 1 : payments.value,
				// Le champ des clients reste quand tous sont retirés, à la différence de leurs `customers[]`
				collection: (form.qs('[data-autocomplete-field="customers[]"]') !== null) ? 1 : 0
			})
			.fetch()
			.then(() => PassCreate.render(form));

	}

}

document.delegateEventListener('change', 'form.pass-create select', function(e) {

	if(this.name === 'startAt') {
		PassCreate.changeStart(this.form);
	}

	PassCreate.render(this.form);

	if(['startAt', 'payments'].includes(this.name)) {
		PassCreate.refreshPayments(this.form);
	}

});

document.delegateEventListener('change', 'form.pass-create input[name="price"]', function(e) {
	PassCreate.refreshPayments(this.form);
});

// « Décaler une livraison », « Corriger une livraison », « Annuler une livraison » et « Résilier l'abonnement » : seul le
// bloc de la livraison choisie se montre, et seuls ses champs partent avec le formulaire.
document.delegateEventListener('change', 'form.pass-move select[name="id"], form.pass-delivery-cancel select[name="id"], form.pass-cancel select[name="end"]', function(e) {

	const key = (this.name === 'id') ? 'delivery' : this.name;

	this.form.qsa('[data-'+ key +']', node => {

		const chosen = (node.dataset[key] === this.value);

		node.classList.toggle('hide', chosen === false);
		node.qsa('select, input', field => field.disabled = (chosen === false));

	});

});

/**
 * Retrouver un abonné par son nom (`data-name`), dans la liste d'une date et dans son « Reste dû »
 * (`DeliveryUi::getSearch()`) : les lignes qui ne répondent pas se masquent, le titre de la liste compte celles
 * qui restent, et une liste qui n'en garde aucune se masque. La saisie va dans l'adresse, que le rechargement d'un calque
 * après « Marquer livrée » relit, et le serveur la rend dans le champ.
 */
class PassSearch {

	static filter(input) {

		const scope = input.closest('.pass-search-scope');
		const search = input.value.toFqn();

		let found = 0;

		scope.qsa('[data-name]', row => {

			const match = (search === '' || row.dataset.name.toFqn().includes(search));

			row.classList.toggle('hide', match === false);
			found += match ? 1 : 0;

		});

		scope.qsa('.pass-search-count', counter => {
			counter.textContent = (search === '') ? counter.dataset.total : found;
		});

		// La fiche ouverte depuis une ligne revient à la recherche (`/abonnement/{id}`)
		scope.qsa('a[href*="origin="]', link => {
			link.href = (input.value === '') ? link.href.removeArgument('search') : link.href.setArgument('search', input.value);
		});

		// Sans ligne, l'en-tête de la liste reste seul au bureau, sous le message
		scope.qsa('.pass-delivery-list, .pass-search-section', list => list.classList.toggle('hide', found === 0));

		scope.qs('.pass-search-empty').classList.toggle('hide', found > 0);

		scope.qsa('.batch-all', field => field.checked = false);

		// Une ligne masquée sort de la sélection : la barre ne porte que les livraisons qu'on voit
		const fields = scope.qsa('[data-name].hide [name="batch[]"]:checked');

		if(fields.length > 0) {
			fields.forEach(field => field.checked = false);
			PassDelivery.changeSelection();
		}

	}

}

document.delegateEventListener('input', '.pass-search input', function() {

	PassSearch.filter(this);

	if(this.value === '') {
		history.removeArgument('search');
	} else {
		history.updateArgument('search', this.value, 'replace');
	}

});

/**
 * L'entrée « État » d'une barre (`DeliveryUi::getBatchStatus()`) : combien de livraisons chaque état touche, ce qui part au
 * serveur et la question posée. Le compteur et la question lisent le même nombre.
 */
class PassStatus {

	/**
	 * `read(status)` rend de la sélection, pour un état, `count` livraisons dont `unsold` attendent leur vente, `body` ce
	 * qui part, et `dates` les dates touchées, vide sur la page d'une date.
	 */
	static update(groupId, read) {

		qsa(groupId +' [data-status]', node => {

			const selection = read(node.dataset.status);

			node.qs('[data-count]', counter => counter.innerHTML = formatNumber(selection.count, 0));

			// « Livré » mène au formulaire des informations légales tant qu'elles manquent
			if(node.dataset.ajax === undefined || selection.count === 0) {
				return;
			}

			node.setAttribute('data-ajax-body', JSON.stringify(selection.body));

			// Le panneau de « Repasser à Confirmé » demande lui-même
			if(node.dataset.panel === undefined) {
				node.dataset.confirm = this.getConfirm(JSON.parse(node.closest('[data-texts]').dataset.texts), node.dataset.status, selection);
			}

		});

	}

	// Comme `DeliveryUi::getStatusConfirm()`, sur ce qui est coché
	static getConfirm(texts, status, selection) {

		let deliveries;

		if(selection.dates.length === 0) {
			deliveries = (selection.count === 1) ? texts.delivery : texts.deliveries;
		} else if(selection.dates.length === 1) {
			deliveries = (selection.count === 1) ? texts.deliveryDate : texts.deliveriesDate;
		} else {
			deliveries = texts.deliveriesDates;
		}

		deliveries = deliveries
			.replace('{count}', formatNumber(selection.count, 0))
			.replace('{dates}', selection.dates.length)
			.replace('{date}', selection.dates[0]);

		let question = texts[status];
		let sales = '';

		if(status === 'prepared' && selection.unsold > 0) {

			question = texts.preparedSales;

			if(selection.unsold > 1) {
				sales = texts.sales.replace('{sales}', formatNumber(selection.unsold, 0));
			} else {
				sales = (selection.count === 1) ? texts.saleOwn : texts.saleOne;
			}

		} else if(status === 'delivered' && selection.count === 1) {
			question = texts.deliveredOne;
		}

		return question.replace('{deliveries}', deliveries).replace('{sales}', sales);

	}

}

/**
 * Les dates cochées de l'onglet « Livraisons ». `Batch` enverrait leur valeur sous `ids[]` : chaque état envoie ici les
 * livraisons d'où il part, telles que la case de la date les porte (`DeliveryLib::encodeIds()`).
 */
class PassDate {

	// Les livraisons que touche un état : les livrées ne se changent jamais d'ici
	static FROM = {
		confirmed: ['prepared'],
		prepared: ['confirmed'],
		delivered: ['confirmed', 'prepared']
	};

	static toggleSelection(target) {

		CheckboxField.all(target.closest('.pass-dates'), target.checked, '[name="batch[]"]');

		this.changeSelection();

	}

	static changeSelection() {

		Batch.changeSelection('#batch-pass-date', undefined, selection => {

			const fields = Array.from(selection);
			const dates = fields.map(field => field.value).join(',');

			qs('#batch-pass-date .batch-item-number', node => node.innerHTML = money(fields.reduce((total, field) => total + parseFloat(field.dataset.amount), 0)));
			qs('#batch-pass-date .batch-amount', node => node.setAttribute('href', node.dataset.url +'&dates='+ dates));
			qsa('#batch-pass-date [data-dates]', node => node.setAttribute('data-ajax-query-string', JSON.stringify([['dates', dates]])));

			PassStatus.update('#batch-pass-date', status => this.read(fields, status));

		});

	}

	static read(fields, status) {

		const selection = {count: 0, unsold: 0, body: [], dates: []};

		fields.filter(field => field.matches('[data-batch~="accept-'+ status +'"]')).forEach(field => {

			const states = this.FROM[status].filter(state => field.dataset[state] !== undefined);

			states.forEach(state => {
				selection.count += parseInt(field.dataset[state]);
				selection.unsold += parseInt(field.dataset[state +'Unsold']);
			});

			selection.body.push(['deliveries['+ field.value +']', states.map(state => field.dataset[state +'Ids']).join(';')]);
			selection.dates.push(field.dataset.date);

		});

		return selection;

	}

}

// La sélection des livraisons d'une date (`DeliveryUi::getList()`), comme celle des adhérents d'une AMAP
class PassDelivery {

	static toggleSelection(target) {

		const list = target.closest('.pass-delivery-list');

		CheckboxField.all(list, target.checked, '[name="batch[]"]');

		// Sans aucune livraison à cocher, toutes sur une date fermée, la case de tête ne reste pas cochée seule
		if(list.qs('[name="batch[]"]:checked') === null) {
			target.checked = false;
		}

		this.changeSelection();

	}

	/**
	 * Toute la date cochée, le fichier et la feuille partent sans `ids[]` et la route les fait sur la date entière :
	 * l'adresse ne grossit pas d'un identifiant par livraison. Une case éteinte est celle d'une livraison que ni l'un ni
	 * l'autre ne sort (`Delivery::isOnClosedDate()`), elle ne compte donc pas. Un état envoie les siennes en
	 * une seule valeur, que PHP ne coupe pas à `max_input_vars`.
	 */
	static changeSelection() {

		Batch.changeSelection('#batch-pass-delivery', undefined, selection => {
			PassStatus.update('#batch-pass-delivery', status => this.read(Array.from(selection), status));
		});

		const fields = qsa('[data-batch="#batch-pass-delivery"] [name="batch[]"]:not(:disabled)');

		if(fields.length > 0 && Array.from(fields).every(field => field.checked)) {
			qsa('#batch-pass-delivery [data-batch-test="accept-export"]', node => node.setAttribute('data-ajax-query-string', '[]'));
		}

	}

	static read(fields, status) {

		const accepted = fields.filter(field => field.matches('[data-batch~="accept-'+ status +'"]'));

		return {
			count: accepted.length,
			unsold: accepted.filter(field => field.dataset.unsold !== undefined).length,
			body: [['deliveries['+ qs('.pass-delivery-list').dataset.date +']', accepted.map(field => field.value).join(';')]],
			dates: []
		};

	}

}

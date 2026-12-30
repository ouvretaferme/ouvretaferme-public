document.delegateEventListener('autocompleteSelect', '#sale-create', function(e) {

	if(
		e.detail.value === '' ||
		e.detail.input.dataset.number === 'collection'
	) {
		return;
	}

	Sale.refreshCustomerCreate(e.detail.value);

});

document.delegateEventListener('autocompleteUpdate', '#sale-create', function(e) {

	if(
		e.detail.input.dataset.number === 'collection' &&
		qs('#sale-create').qsa('[name="customers[]"]').length === 0
	) {
		Sale.resetCustomerCreate();
	}


});

class Sale {

	/**
	 * L'adresse du panneau de la vente, que l'adresse de la page ne dit plus quand le client vient d'être créé dans un
	 * panneau par-dessus : sa fermeture rend l'adresse de la vente après coup (retour du 2026-12-06).
	 */
	static getCreateUrl() {

		return qs('#panel-sale-create')?.dataset.url ?? document.location.href;

	}

	static customize(target) {

		target.classList.add('hide');
		qs('#sale-customize').classList.remove('hide');

	}

	/*
	 * Choisir ou retirer le client refait tout le panneau par une requête, et il reste sur son seul champ jusqu'à la
	 * réponse (retour du 2026-12-08). Le sablier d'un panneau qui se recharge (`Lime.Panel`) couvre cette attente,
	 * mais au-dessus du panneau et non dessous : c'est lui qui se refait, et sa réponse le remonte au-dessus du sablier.
	 */
	static resetCustomerCreate() {

		let request = this.getCreateUrl();
		request = request.removeArgument('customer');

		new Ajax.Query()
			.url(request)
			.method('get')
			.waiter(Lime.getZIndex(), 333)
			.fetch();

	}

	static refreshCustomerCreate(customer) {

		let request = this.getCreateUrl();
		request = request.setArgument('customer', customer);

		new Ajax.Query()
			.url(request)
			.method('get')
			.waiter(Lime.getZIndex(), 333)
			.fetch();

	}

	static submitInvoiceSearch(target) {

		const wrapper = target.firstParent('div');

		let request = document.location.href;
		request = request.setArgument('since', wrapper.qs('input[type="number"]').value);

		const entered = Invoice.getEntered();

		new Ajax.Query(target)
			.method('get')
			.url(request)
			.fetch()
			.then(() => Invoice.setEntered(entered));

	}

	/**
	 * Le compte des ventes cochées pour leurs étiquettes, à côté du bouton que le téléphone garde en vue.
	 */
	static countLabels(form) {
		MainBasketBar.count(form.qs('.util-basket-bar'), {checked: form.qsa('[name="sales[]"]:checked').length});
	}

	static toggleSelection(target) {

		CheckboxField.all(target.firstParent('table'), target.checked, '[name^="batch[]"], .batch-all-group');

		this.changeSelection(target);

	}

	static toggleLevelSelection(target, level) {

		let iterate = target.firstParent('tbody');

		while(
			iterate.nextSibling &&
			parseInt(iterate.nextSibling.dataset.level) > level
		) {

			CheckboxField.all(iterate.nextSibling, target.checked, '.td-checkbox [type="checkbox"]');

			iterate = iterate.nextSibling;


		}

		this.changeSelection(target);

	}

	static toggleGroupSelection(target) {

		CheckboxField.all(target.firstParent('tbody').nextSibling, target.checked, '[name^="batch[]"]');

		this.changeSelection(target);

	}

	static changeSelection() {

		const updateStatus = function(action, number) {

			qs('.batch-preparation-status .batch-'+ action);

		};

		return Batch.changeSelection('#batch-sale', null, function(selection) {

			let actions = 0;

			let taxes = null;
			let amountIncluding = 0.0;
			let amountExcluding = 0.0;
			let ids = '';
			let idsList = [];

			selection.forEach(node => {

				amountIncluding += parseFloat(node.dataset.batchAmountIncluding);
				amountExcluding += parseFloat(node.dataset.batchAmountExcluding);

				if(node.dataset.batchTaxes !== '') {

					if(taxes === null) {
						taxes = node.dataset.batchTaxes;
					} else if(taxes !== node.dataset.batchTaxes) {
						taxes = 'excluding';
					}

				}

				ids += '&ids[]='+ node.value;
				idsList[idsList.length] = node.value;

			});

			const amount = (taxes === 'excluding') ? amountExcluding : amountIncluding;

			qs(
				'.batch-item-number',
				node => {
					node.innerHTML = money(amount, 2);

					const link = node.firstParent('.batch-amount');
					link.setAttribute('href', link.dataset.url + ids);
				}
			);

			qs(
				'.batch-item-taxes',
				node => node.innerHTML = (taxes === null) ? '' : ((taxes === 'excluding') ? node.dataset.excluding : node.dataset.including)
			);

			qs(
				'.batch-prepare',
				selection.filter('[data-batch~="not-prepare"]').length > 0 ?
					node => node.hide() :
					node => {
						node.removeHide();

						node.setAttribute('href', node.dataset.url + idsList[0] +'?prepare='+ idsList.join(','));
						actions++;
					}
			);

		});

	}

	static toggleDiscountType() {

		const value = qs('[name="discountType"]').value;

		if(value === 'percent') {

			qs('[name="discountValue"]').value = 0;
			qs('[name="discountValue"]').hide();
			qs('[name="discountPercent"]').removeHide();
			qs('[name="discountPercent"]').focus();
			qs('[name="discountPercent"]').select();

		} else {

			qs('[name="discountPercent"]').value = 0;
			qs('[name="discountPercent"]').hide();
			qs('[name="discountValue"]').removeHide();
			qs('[name="discountValue"]').focus();
			qs('[name="discountValue"]').select();

		}

	}

}

/*
 * Le montant du bouton « Rembourser » vient du serveur, à l'adresse que le formulaire porte (`data-refund-amount`), qui
 * calcule l'avoir que l'envoi créerait : le formulaire seul ne sait ni la remise ni la TVA de la livraison. Le bouton
 * reste inactif pendant le calcul et après un calcul refusé, et seule la réponse au dernier calcul du formulaire est
 * appliquée.
 */
class SellingSaleRefund {

	static timeout = null;

	static schedule(form) {

		clearTimeout(this.timeout);
		Ajax.Query.cancel('sale-refund');

		form.qs('[data-refund-submit]').setAttribute('disabled', 'disabled');

		this.timeout = setTimeout(() => this.calculate(form), 300);

	}

	static calculate(form) {

		const submit = form.qs('[data-refund-submit]');

		submit.setAttribute('disabled', 'disabled');

		// Avec le formulaire pour contexte, un calcul refusé marquerait le bouton du pied comme un envoi refusé
		// (`.form-error [type="submit"]`, form.css)
		new Ajax.Query(form.qs('.panel-body'))
			.latest('sale-refund')
			.url(form.dataset.refundAmount)
			.body(new FormData(form))
			.method('post')
			.fetch()
			.then((json) => {

				if(json.amount === undefined) {
					return;
				}

				form.qs('[name="amount"]').value = json.amount;
				submit.dataset.confirm = json.confirm;

				// Pendant un envoi, le bouton dit l'envoi (`startWaiter()`) : le calcul qui suit sa réponse rendra le montant
				if(submit.classList.contains('disabled')) {
					return;
				}

				submit.innerHTML = json.label;
				submit.removeAttribute('disabled');

			}, () => {});

	}

}

// Le bouton est dans le pied du panneau, peint après son corps (`Lime.Panel.paint()`) : le premier calcul attend le pied.
document.addEventListener('panelAfterPaint', e => {

	if(e.target.id !== 'panel-sale-refund') {
		return;
	}

	const form = e.target.qs('form[data-refund-amount]');

	if(form !== null) {
		SellingSaleRefund.calculate(form);
	}

}, true);

// Un envoi refusé rend au bouton le libellé qu'il avait au clic (`startWaiter()`) : le calcul suivant le remet d'accord avec la sélection.
document.delegateEventListener('ajaxAfterFetch', 'form[data-refund-amount] [data-refund-submit]', function() {

	const form = this.form;

	setTimeout(() => {

		if(form.isConnected) {
			SellingSaleRefund.calculate(form);
		}

	}, 0);

});

document.delegateEventListener('input', 'form[data-refund-amount]', function() {
	SellingSaleRefund.schedule(this);
});

document.delegateEventListener('change', 'form[data-refund-amount]', function() {
	SellingSaleRefund.schedule(this);
});


document.delegateEventListener('autocompleteSelect', '#preaccounting-payment-customer input[data-autocomplete-field="customer"]', function(e) {

	const url = qs('form#preaccounting-payment-customer').getAttribute('action') + '&customer=' + e?.detail?.value;
	Lime.History.replaceState(url);

	new Ajax.Query()
		.url(url)
		.method('get')
		.fetch();

});
document.delegateEventListener('autocompleteUpdate', '#preaccounting-payment-customer input[data-autocomplete-field="customer"]', function(e) {

	if(e.detail.value) {

		const url = qs('form#preaccounting-payment-customer').getAttribute('action') + '&customer=' + e.detail.value;
		Lime.History.replaceState(url);

		new Ajax.Query()
			.url(url)
			.method('get')
			.fetch();
	}
});

document.delegateEventListener('autocompleteSelect', 'input[data-preaccounting-account]', function(e) {

	// Une fenêtre de l'import et l'aperçu d'un mois enregistrent tous leurs comptes par leur bouton
	if(this.closest('.import-task-accounts, .preaccounting-import-account') !== null) {
		return;
	}

	// Seul un compte que l'écran vient de poser se retire en vidant le champ
	if(e.detail.value === '' && this.dataset.preaccountingAccount !== 'removable') {
		return;
	}

	// Un compte tapé en tête s'écrit sur les lignes qu'elle réunit, et non par son formulaire
	const head = this.closest('.purchase-accounts-set');

	if(head !== null) {
		Preaccounting.writePurchaseSet(head, e.detail.value);
		return;
	}

	// Un compte tapé sur une ligne de groupe ne vaut que pour elle : elle en sort avant que le compte s'écrive
	const row = this.closest('.purchase-accounts-set-sub');

	if(row !== null && this.closest('.purchase-accounts-place-set') !== null) {
		Preaccounting.leavePurchaseRow(row, true);
	}

	this.dispatchEvent(new CustomEvent('submit'));

	// Le compte choisi est parti dans l'écriture qui s'ouvre : gardé ici, il se lirait comme retenu par l'opération
	if(this.dataset.preaccountingAccount === 'opening') {
		AutocompleteField.apply(this, {value: '', itemText: ''});
	}

});

document.delegateEventListener('autocompleteSelect', '.import-task-accounts input[data-autocomplete-field]', function(e) {
	Preaccounting.offerTaskAccount(this, e.detail);
});

document.delegateEventListener('autocompleteSelect', '#configuration-update-wallet input[data-autocomplete-field]', function() {
	this.closest('[data-wrapper]').querySelectorAll('.import-task-proposed').forEach(node => node.remove());
});

document.addEventListener('navigation.wakeup', () => Preaccounting.wakeImportGrid());

class Preaccounting {

	/** Le compte choisi pour un article est proposé aux autres, tant qu'il en reste au moins deux sans compte. */
	static offerTaskAccount(input, choice) {

		const form = input.closest('.import-task-accounts');

		input.closest('td').querySelectorAll('.import-task-proposed').forEach(node => node.remove());
		// La phrase garde sa place : les lignes suivantes et le bouton ne bougent pas sous le curseur
		input.closest('td').querySelectorAll('.import-task-ignored').forEach(node => node.style.visibility = (choice.value === '') ? '' : 'hidden');
		input.closest('td').querySelectorAll('.import-task-chosen').forEach(node => node.style.visibility = (choice.value === '') ? 'hidden' : '');
		input.closest('td').querySelectorAll('.import-task-vat-rate').forEach(select => Preaccounting.changeTaskVatRate(select, choice));

		const same = form.querySelector('.import-task-same');

		if(same === null) {
			return;
		}

		const count = Preaccounting.getTaskFieldsEmpty(form, input).length;

		same.hidden = (choice.value === '' || count < 2);

		if(same.hidden) {
			return;
		}

		same.dataset.value = choice.value;
		same.dataset.text = input.value;
		same.qs('.import-task-same-account').textContent = choice.value;
		same.qs('.import-task-same-count').textContent = count;

		input.closest('td').append(same);

	}

	/** Le taux du libellé ou du justificatif passe avant celui du compte, comme à l'import (BankLib::getChosenHistory()). */
	static changeTaskVatRate(select, choice) {

		const isWithoutVat = ['vat-0', 'vat-hc', 'vat-hca'].includes(choice.vatRule);
		const isAsked = (choice.value !== '' && Boolean(choice.vatRule) && (isWithoutVat === false || /^[67]/.test(choice.value)));

		select.disabled = (isAsked === false);
		select.style.visibility = isAsked ? '' : 'hidden';

		if(isAsked === false) {
			return;
		}

		const vatRate = isWithoutVat ? 0 : parseFloat(select.dataset.vatRate ?? choice.vatRate);
		const option = Array.from(select.options).find(node => parseFloat(node.value) === vatRate);

		// Un compte du plan peut avoir un taux qui n'est pas de ceux de la zone
		if(option === undefined) {
			select.add(new Option(select.dataset.text.replace('#', String(vatRate).replace('.', ',')), vatRate));
		}

		select.value = (option === undefined) ? vatRate : option.value;

	}

	static copyTaskAccount(link) {

		const form = link.closest('.import-task-accounts');
		const choice = {value: link.parentElement.dataset.value, itemText: link.parentElement.dataset.text};

		Preaccounting.getTaskFieldsEmpty(form, link).forEach(input => AutocompleteField.apply(input, {...choice}));

		form.qs('button[type="submit"]').focus();

	}

	/** Les champs encore vides de même nature que celui de `node` : un achat en espèces ne prend pas le compte d'une vente. */
	static getTaskFieldsEmpty(form, node) {

		const source = node.closest('td').dataset.source;

		return Array.from(form.querySelectorAll('input[data-autocomplete-field]')).filter(input => input.value === '' && input.closest('td').dataset.source === source);

	}

	static changeTaskCashflow(select) {

		select.closest('td').querySelectorAll('.import-task-proposed').forEach(node => node.remove());

		Preaccounting.refreshTaskPayments(select.closest('.import-task-payments'));

	}

	static addTaskCashflow(link) {

		const cell = link.closest('td');
		const fields = cell.querySelectorAll('.import-task-cashflow');
		const field = fields[0].cloneNode(true);

		field.qs('select').removeAttribute('id');
		field.qs('select').value = '';
		fields[fields.length - 1].after(field);

		Preaccounting.refreshTaskPayments(cell.closest('.import-task-payments'));

		field.qs('select').focus();

	}

	/** Une opération choisie pour un règlement n'est plus à choisir pour un autre, et chaque ligne dit ce qu'il lui reste. */
	static refreshTaskPayments(form) {

		const selects = Array.from(form.querySelectorAll('.import-task-cashflow select'));
		const chosen = selects.map(select => select.value).filter(value => value !== '');

		selects.forEach(select => {
			Array.from(select.options).forEach(option => {
				option.hidden = (option.value !== '' && option.value !== select.value && chosen.includes(option.value));
				option.disabled = option.hidden;
			});
		});

		form.querySelectorAll('tr[data-payment]').forEach(row => {

			const selectsRow = Array.from(row.querySelectorAll('.import-task-cashflow select'));

			if(selectsRow.length === 0) {
				return;
			}

			const cents = value => Math.round(parseFloat(value) * 100);
			const amount = cents(row.dataset.amount);
			const chosenRow = selectsRow.filter(select => select.value !== '');
			const left = amount - chosenRow.reduce((sum, select) => sum + cents(select.selectedOptions[0].dataset.amount), 0);

			const same = Array.from(selectsRow[0].options).filter(option => option.value !== '' && option.hidden === false && cents(option.dataset.amount) === amount).length;
			const several = row.qs('.import-task-several');

			several.hidden = (chosenRow.length > 0 || same < 2);
			several.qs('span').textContent = same;

			const nodeLeft = row.qs('.import-task-left');

			if(nodeLeft !== null) {

				nodeLeft.hidden = (chosenRow.length === 0 || left <= 0);
				nodeLeft.qs('span').textContent = (left / 100).toLocaleString('fr-FR', {style: 'currency', currency: 'EUR'});
				nodeLeft.qs('a').hidden = (chosenRow.length < selectsRow.length || Array.from(selectsRow[0].options).every(option => option.value === '' || chosen.includes(option.value)));

			}

		});

	}

	/** Le cahier validé ne se rappelle que pour un règlement reçu avant sa validation. */
	static changeTaskMethod(field) {

		const part = field.closest('.import-task-part');
		const closed = part.nextElementSibling;
		const register = part.qs('select').selectedOptions[0].dataset;
		const paidAt = part.qs('input[type="date"]').value;
		const text = (paidAt !== '' && register.closedAt !== undefined && register.closedAt >= paidAt) ? register.closed : '';

		closed.textContent = text;
		closed.hidden = (text === '');

	}

	static changeTaskAmount(input) {

		const row = input.closest('tr[data-payment]');
		const left = Math.round(parseFloat(row.dataset.amount) * 100) - Math.round(parseFloat(input.value) * 100);

		row.qs('.import-task-rest').textContent = (left > 0) ? (left / 100).toLocaleString('fr-FR', {style: 'currency', currency: 'EUR'}) : '';

	}

	/** Un champ masqué ne part pas avec le formulaire : la vente n'a alors qu'un règlement. */
	static splitTaskPayment(item) {

		const cell = document.qs('.import-task-payments tr[data-payment="'+ item.dataset.payment +'"] [data-wrapper]');

		if(cell.qs('[data-split]') === null) {
			return;
		}

		Lime.Alert.hideErrors(cell);

		const isSplit = cell.qs('[data-split]').hidden;

		cell.querySelectorAll('[data-split]').forEach(node => {
			node.hidden = (isSplit === false);
			node.querySelectorAll('input, select').forEach(field => {
				field.disabled = (isSplit === false);
				field.value = (field.type === 'date') ? field.defaultValue : '';
			});
		});

		cell.qs('.import-task-rest').textContent = '';
		cell.querySelectorAll('.import-task-part select').forEach(select => Preaccounting.changeTaskMethod(select));

		[item.textContent, item.dataset.text] = [item.dataset.text, item.textContent];

		if(isSplit) {
			cell.qs('input').focus();
		}

	}

	/** Chaque partie de la cellule se montre pour les réponses que nomme `data-answer`, séparées d'une espace. */
	static answerTaskSuggestion(button, answer) {

		const cell = button.closest('.import-task-suggestion');

		Lime.Alert.hideErrors(cell);

		cell.qs('input[name^="suggestion["]').value = answer;

		cell.querySelectorAll('[data-answer]').forEach(node => {
			node.hidden = (node.dataset.answer.split(' ').includes(answer) === false);
			node.disabled = node.hidden;
		});

	}

	/** La roue prépare le geste, qui remplace le champ jusqu'à « Annuler ». */
	static ignoreTaskPayment(item) {

		const form = document.qs('.import-task-payments');
		const cell = form.qs('tr[data-payment="'+ item.dataset.payment +'"] [data-wrapper]');
		const content = document.createDocumentFragment();

		Lime.Alert.hideErrors(cell);

		content.append(...cell.childNodes);

		const input = document.createElement('input');
		input.type = 'hidden';
		input.name = 'ignore['+ item.dataset.payment +']';
		input.value = item.dataset.ignore;

		const cancel = document.createElement('a');
		cancel.textContent = form.dataset.cancel;
		cancel.addEventListener('click', () => {
			cell.replaceChildren(content);
			Preaccounting.refreshTaskPayments(form);
		});

		cell.append(input, item.dataset.text +' ', cancel);

		Preaccounting.refreshTaskPayments(form);

	}

	static choosePurchaseSet(pill) {

		Preaccounting.writePurchaseSet(pill.closest('.purchase-accounts-set'), pill.dataset.accountNumber);

	}

	/**
	 * Un compte cliqué ou tapé en tête d'un groupe s'écrit sur les lignes qu'elle réunit à cet instant, et
	 * reste celui de la tête : c'est celui que reçoit une ligne qu'on y remet.
	 */
	static writePurchaseSet(head, accountNumber) {

		new Ajax.Query(head)
			.url(head.dataset.url)
			.body({
				from: head.dataset.from,
				accountNumber: accountNumber,
				lines: Preaccounting.getPurchaseSetSubs(head).map(row => row.dataset.order)
			})
			.fetch();

	}

	/**
	 * La cellule porte les deux formes d'une ligne de groupe, et la classe du rang choisit celle qui se
	 * montre. Une ligne qui sort, ou que le groupe rend en se défaisant, perd le compte que la tête lui a
	 * écrit et repart de sa propre proposition.
	 */
	static leavePurchaseSet(link) {

		const row = link.closest('.util-table-row');

		Preaccounting.leavePurchaseRow(row);
		Preaccounting.flashPurchaseRow(row);

	}

	/** Une ligne qui sort avec un compte tapé le garde : celui-ci s'écrit juste après, à la place de celui de la tête. */
	static leavePurchaseRow(row, keep = false) {

		const head = Preaccounting.getPurchaseSetHead(row);
		const subs = Preaccounting.getPurchaseSetSubs(head);

		row.dataset.left = '1';
		subs[subs.length - 1].after(row);

		Preaccounting.releasePurchaseRow(row);

		const released = Preaccounting.recountPurchaseSet(head);
		const rows = (keep ? released : [row, ...released]).filter(line => Preaccounting.isPurchaseRowDone(line));

		if(rows.length > 0) {

			new Ajax.Query(head)
				.url(head.dataset.leaveUrl)
				.body({
					from: head.dataset.from,
					lines: rows.map(line => line.dataset.order)
				})
				.fetch();

		}

	}

	/**
	 * Le groupe se reforme à la place de sa première ligne, avec celles qui n'en étaient sorties que parce
	 * qu'il ne dépassait plus le seuil, et chacune qui n'a pas de compte reçoit celui que la tête a cliqué.
	 */
	static rejoinPurchaseSet(link) {

		const row = link.closest('.util-table-row');
		const head = Preaccounting.getPurchaseSetHead(row);

		delete row.dataset.left;

		const members = Preaccounting.getPurchaseSetLines(head)
			.filter(line => line.dataset.left === undefined)
			.sort((line1, line2) => line1.dataset.order - line2.dataset.order);

		members[0].before(head);
		head.hidden = false;

		let previous = head;

		members.forEach((member, index) => {

			previous.after(member);
			previous = member;

			member.classList.add('util-table-group-sub', 'purchase-accounts-set-sub');
			member.classList.toggle('purchase-accounts-followup', index > 0);

		});

		Preaccounting.recountPurchaseSet(head);
		Preaccounting.flashPurchaseRow(row);

		const chosen = head.qs('.purchase-accounts-set-accounts').dataset.accountNumber;

		if(chosen === '') {
			return;
		}

		members
			.filter(member => Preaccounting.isPurchaseRowDone(member) === false)
			.forEach(member => {

				new Ajax.Query(member)
					.url(member.qs('.purchase-accounts-place-set form').dataset.ajaxForm)
					.body({
						line: member.dataset.order,
						from: head.dataset.from,
						accountNumber: chosen,
						set: 1
					})
					.fetch();

			});

	}

	static releasePurchaseRow(row) {

		row.classList.remove('util-table-group-sub', 'purchase-accounts-set-sub', 'purchase-accounts-followup');

	}

	/**
	 * Le groupe se recompte sur ses lignes, et s'efface quand il ne dépasse plus le seuil ou ne garde
	 * qu'une ligne : chacune redevient seule, à sa place dans la facture. Rend les lignes ainsi relâchées.
	 */
	static recountPurchaseSet(head) {

		const subs = Preaccounting.getPurchaseSetSubs(head);
		const total = Preaccounting.getPurchaseSetTotal(subs);
		let released = [];

		if(subs.length < 2 || total <= Number(head.dataset.limit)) {

			released = subs;

			subs.forEach(sub => Preaccounting.releasePurchaseRow(sub));

			Preaccounting.getPurchaseSetLines(head)
				.sort((line1, line2) => line1.dataset.order - line2.dataset.order)
				.forEach(line => head.before(line));

			head.hidden = true;

		} else {
			head.qs('.purchase-accounts-set-count').textContent = subs.length;
			head.qs('.purchase-accounts-set-amount').textContent = money(total);
		}

		Preaccounting.offerPurchaseRejoin(head);

		return released;

	}

	/**
	 * « Remettre dans le groupe » n'est offert qu'à une ligne qu'on en a sortie, et quand le groupe
	 * qu'il referait passe le seuil : un lien qui ne change rien se lirait comme un geste en panne.
	 */
	static offerPurchaseRejoin(head) {

		const lines = Preaccounting.getPurchaseSetLines(head);

		lines.forEach(line => {

			const members = lines.filter(member => member === line || member.dataset.left === undefined);
			const rejoinable = (
				line.dataset.left !== undefined &&
				members.length >= 2 &&
				Preaccounting.getPurchaseSetTotal(members) > Number(head.dataset.limit)
			);

			line.qsa('.purchase-accounts-place-alone .purchase-accounts-under', under => under.hidden = (rejoinable === false));

		});

	}

	/** Une cellule repeinte rend son lien de retour : il se réévalue sur l'ensemble de la ligne. */
	static offerPurchaseRejoinRow(selector) {

		Preaccounting.offerPurchaseRejoin(Preaccounting.getPurchaseSetHead(qs(selector)));

	}

	static isPurchaseRowDone(row) {

		return row.qs('.purchase-accounts-place-set').dataset.accountNumber !== '';

	}

	static getPurchaseSetHead(row) {

		return qs('.purchase-accounts-set[data-set="'+ row.dataset.set +'"]');

	}

	static getPurchaseSetSubs(head) {

		return Array.from(document.querySelectorAll('.purchase-accounts-set-sub[data-set="'+ head.dataset.set +'"]'));

	}

	static getPurchaseSetLines(head) {

		return Array.from(document.querySelectorAll('.util-table-row[data-set="'+ head.dataset.set +'"]'));

	}

	static getPurchaseSetTotal(rows) {

		// Au centime, comme le serveur avant de comparer au seuil (`NatureLib::exceeds()`) : une somme de
		// flottants dépasse 500 € sur un groupe qui vaut 500,00 €
		const total = rows.reduce((total, row) => total + Number(row.dataset.amount), 0);

		return Math.round(total * 100) / 100;

	}

	static flashPurchaseRow(row) {

		MainJuiciness.flash(row, 'success');

	}

	/** Le nom d'un article, coupé à deux lignes, se déroule d'un clic. */
	static unfoldPurchaseName(name) {

		name.classList.remove('util-text-clamp', 'util-text-clamp-2');

	}

	static flashPurchase(selectors) {

		selectors.forEach(selector => qsa(selector, node => MainJuiciness.flash(node, 'success')));

	}

	/**
	 * Le reste à répartir d'une ligne de frais se relit à la frappe, au centime. Rien d'autre ne
	 * se calcule ici : le prorata des biens vient du serveur (`LineShareLib::getProposal()`), à
	 * l'enregistrement.
	 */
	static refreshPurchaseShare(input) {

		const form = input.closest('form');

		let remaining = Math.round(Number(form.dataset.total) * 100);

		form.qsa('input[name^="amount["]', field => remaining -= Math.round(Number(field.value) * 100));

		form.qs('.purchase-accounts-share-remaining', cell => {
			cell.textContent = money(remaining / 100);
			// Un reste positif est la répartition en cours, pas une erreur : seul le dépassement du total s'alerte.
			cell.classList.toggle('color-danger', remaining < 0);
		});

	}

	/**
	 * Sous le seul bien de sa facture, la ligne comptée avec lui porte déjà son tableau (`PurchaseUi::getShare()`) :
	 * l'ouvrir n'écrit rien, la première part changée l'enregistre.
	 */
	static openPurchaseShare(link) {

		Preaccounting.togglePurchaseShare(link.closest('.purchase-accounts-account'), true);

	}

	/** Refermé avant toute part changée, le tableau retrouve ses montants enregistrés pour la prochaine ouverture. */
	static closePurchaseShare(link) {

		const cell = link.closest('.purchase-accounts-account');

		cell.qs('.purchase-accounts-share-opened form', form => {
			form.reset();
			form.qs('input[name^="amount["]', input => Preaccounting.refreshPurchaseShare(input));
		});

		Preaccounting.togglePurchaseShare(cell, false);

	}

	static togglePurchaseShare(cell, opened) {

		cell.qs('.purchase-accounts-share-closed', node => node.hidden = opened);
		cell.qs('.purchase-accounts-share-opened', node => node.hidden = !opened);

	}

	/**
	 * Une part s'enregistre au `change` de son champ, et la part en charge fait recalculer les biens. Le
	 * tableau n'a pas de bouton d'envoi, aucune touche ne l'envoie : c'est le seul chemin, qui poste avec
	 * les montants la place des rangs (`PreaccountingPurchaseQuery`).
	 */
	static savePurchaseShare(input) {

		const form = input.closest('form');

		// Au centime comme les autres parts, y compris quand le serveur refuse la somme et ne réécrit rien
		if(input.value !== '') {
			input.value = Number(input.value).toFixed(2);
		}

		form.qs('input[name="origin"]').value = (input.name === 'amount[charge]') ? 'charge' : '';

		new PreaccountingPurchaseQuery(form)
			.url(form.dataset.ajaxForm)
			.method('post')
			.body(form.form())
			.fetch();

	}

	/**
	 * La place de chaque rang des comptes, telle que l'écran la montre au moment du geste : la réponse
	 * repeint les rangs de la facture là où ils sont (`PurchaseLib::getPlacesPosted()`), et non là où
	 * une relecture les rangerait. Un rang garde son `data-set` hors du groupe, où il porte encore ses
	 * deux formes.
	 */
	static setPurchasePlaces(body) {

		qsa('.purchase-accounts-nature .util-table-row[data-order]', row => {

			let place;

			if(row.closest('.util-fold') !== null) {
				place = 'fold';
			} else if(row.dataset.set !== undefined) {
				place = 'set';
			} else {
				place = 'alone';
			}

			body.set('place['+ row.dataset.order +']', place);

		});

	}

	/**
	 * L'arrivée sur la synthèse d'import : le mois que l'adresse demande est amené à l'écran. Au réveil de la navigation et
	 * non au rendu, que le retour en haut de la page suit quand un lien y mène (ajax.js, renderOk()).
	 */
	static wakeImportGrid() {

		qs('#preaccounting-import', node => {

			// Le compte rendu d'un import ne vaut que pour l'arrivée, un rechargement ne doit pas le redire
			history.removeArgument('imported');

			// Le bouton Retour du navigateur rend la page où la personne l'a laissée
			if(node.dataset.month !== undefined && Lime.History.returned !== true) {
				this.goToImportMonth(node.dataset.month);
			}

		});

	}

	/**
	 * Amène sur un mois de la synthèse d'import et le signale quelques secondes.
	 * Un href="#ancre" ne conviendrait pas, la balise <base> du site le résout vers l'accueil.
	 */
	static goToImportMonth(anchor) {

		const month = document.getElementById(anchor);

		if(month === null) {
			return;
		}

		month.classList.remove('preaccounting-import-month-target');

		// Laisse le navigateur reprendre l'animation à zéro si le mois était déjà signalé
		requestAnimationFrame(() => month.classList.add('preaccounting-import-month-target'));

		month.scrollIntoView({behavior: 'smooth', block: 'center'});

	}

	static updatePaymentMethod(target) {

		const invoice = target.dataset.invoice;
		const paymentMethod = target.options[target.selectedIndex].value;
		const paymentStatus = target.dataset.paymentStatus;

		new Ajax.Query()
			.url('/selling/invoice:doUpdatePaymentCollection')
			.method('post')
			.body({
					id: invoice, paymentMethod, paymentStatus
			})
			.fetch();
	}

	static toggleGroupSelection(target) {

		CheckboxField.all(target.firstParent('tbody, thead').nextSibling, target.checked, '[name^="batch[]"]');

		this.changeSelection(target);

	}

	static toggleSelection(target) {

		CheckboxField.all(target.firstParent('table'), target.checked, '[name^="batch[]"]');

		this.changeSelection(target);

	}

	static changeSelection(target) {

		const type = target.getAttribute('batch-type');

		return Batch.changeSelection('#batch-accounting-' + type, null, function(selection) {

			let ids = '';
			let idsList = [];

			selection.forEach(node => {


				ids += '&ids[]='+ node.value;
				idsList[idsList.length] = node.value;

			});

			return 1;

		});

	}

	static toggleSaleAccounts(target) {

		CheckboxField.all(target.firstParent('table'), target.checked, '[name^="batch[]"]');

		this.changeSaleAccounts(target);

	}

	static hideSaleAccounts(groupId) {

		const table = qs('[data-batch="' + groupId + '"]');

		Batch.hideSelection(groupId);

		table.qsa('.sale-accounts-check', node => {
			node.checked = false;
			node.indeterminate = false;
		});

	}

	static changeSaleAccounts(target) {

		const table = target.firstParent('table');

		const all = table.qs('thead .sale-accounts-check');

		if(all !== null) {

			const boxes = Array.from(table.qsa('[name^="batch[]"]'));
			const checked = boxes.filter(box => box.checked).length;

			all.checked = (checked > 0 && checked === boxes.length);
			all.indeterminate = (checked > 0 && checked < boxes.length);

		}

		return Batch.changeSelection('#batch-sale-account', null);

	}

}

/** Un geste de répartition d'une ligne de frais (`purchase:doShareLine`), qui poste aussi la place des rangs. */
class PreaccountingPurchaseQuery extends Ajax.Query {

	body(body) {

		Preaccounting.setPurchasePlaces(body);

		return super.body(body);

	}

}

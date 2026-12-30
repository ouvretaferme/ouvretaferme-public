/**
 * La feuille d'une opération de la liste d'un import (SaleUi::getTableGroups()), au téléphone : la carte n'y montre
 * que le libellé, le montant, la date et la référence, et son toucher ouvre la feuille de ses écritures. La page n'a
 * qu'une feuille, créée au premier toucher et remplie depuis les cellules du rang touché, que le bureau montre en
 * colonnes : aucun second balisage, et aucun texte qui ne soit déjà dans la page.
 */
class PreaccountingImport {

	static row = null;

	// Le compte dont le champ est ouvert
	static account = null;

	/** Un rang s'ouvre tant que son chevron est montré, c'est-à-dire sous 768 px : le chevron est le lien qui couvre la
	 * carte, que le doigt touche partout où le rang n'a pas d'autre geste, et que le clavier atteint. Un lien, un
	 * bouton ou un champ du rang (la référence, l'interrupteur d'une opération bancaire, le lien d'une mention) garde
	 * son geste. */
	static touch(event) {

		const row = event.target.closest('.preaccounting-import-list > .util-table-row');

		if(row === null) {
			return;
		}

		const link = event.target.closest('a.util-link-cover');

		if(link === null && event.target.closest('a, button, label, input, select, summary') !== null) {
			return;
		}

		const chevron = row.qs('.preaccounting-import-list-open');

		if(chevron === null || window.getComputedStyle(chevron).display === 'none') {
			return;
		}

		event.preventDefault();

		this.open(row);

	}

	static open(row) {

		const sheet = this.getSheet();
		const panel = sheet.qs('.util-sheet-panel');

		this.returnAccounts();
		panel.innerHTML = '';
		panel.append(this.getGrab(), this.getHead(row), this.getBody(row));

		this.row = row;

		sheet.hidden = false;
		document.body.classList.add('util-sheet-open');

		panel.focus();

	}

	static close() {

		const sheet = qs('#preaccounting-import-sheet');

		this.closeAccount();
		this.returnAccounts();

		if(sheet !== null) {
			sheet.hidden = true;
			sheet.qs('.util-sheet-panel').innerHTML = '';
		}

		document.body.classList.remove('util-sheet-open');

		// Le clavier reprend où il était, sur la carte ouverte, si la page l'a gardée
		if(this.row?.isConnected) {
			this.row.qs('a.util-link-cover').focus();
		}

		this.row = null;

	}

	static closeEscape() {

		if(this.row === null) {
			return false;
		}

		this.close();

		return true;

	}

	/** Le champ s'ouvre à la place du numéro, avec ce compte sélectionné : le premier caractère tapé le remplace. */
	static openAccount(link) {

		this.closeAccount();

		const node = link.closest('.preaccounting-import-account');
		const field = node.qs('.preaccounting-import-account-field');
		const input = field.qs('input[data-autocomplete-field]');

		link.hidden = true;
		field.hidden = false;

		// Sans les zéros qui le complètent : la liste cherche le numéro du compte, pas celui de l'écriture
		input.value = link.qs('.util-tooltip').dataset.tooltip.replace(/^(\d{3}\d*?)0+ /, '$1 ');
		AutocompleteField.chosen[input.id] = input.value;

		this.account = node;

		input.focus();

	}

	/** Un champ quitté sans choix garde le compte d'avant. Vidé, il écarte une opération bancaire de l'import. */
	static closeAccount() {

		const node = this.account;

		if(node === null) {
			return;
		}

		this.account = null;

		const input = node.qs('input[data-autocomplete-field]');
		const isEmptied = (input !== null && input.value.trim() === '');

		// Le refus d'un compte tombe avec lui : rouvert, le champ reprend celui d'avant
		Lime.Alert.hideErrors(node);

		node.qs('.preaccounting-import-account-field').hidden = true;
		node.qs('.preaccounting-import-account-link').hidden = false;

		if(isEmptied && node.dataset.try !== undefined) {
			this.declineAccount(node);
		}

	}

	static chooseAccount(input, value) {

		const node = input.closest('.preaccounting-import-account');
		const description = input.value;

		// La valeur part dans le champ que setAccount() pose : celui de l'autocomplétion se vide dès qu'on retape
		qs('#'+ input.dataset.autocompleteItems).innerHTML = '';

		if(value === '') {
			return;
		}

		// La TVA d'une opération bancaire suit son compte : le serveur rend le rang avec ses écritures
		if(node.dataset.try !== undefined) {

			const body = new URLSearchParams();
			body.set('id', node.dataset.id);
			body.set('from', node.dataset.from);
			body.set('accountNumber', value);

			new Ajax.Query(node)
				.url(node.dataset.try)
				.body(body)
				.fetch();

			return;

		}

		// Deux règlements d'un même document lisent les mêmes articles
		document.querySelectorAll('.preaccounting-import-account[data-account="'+ node.dataset.account +'"]').forEach(same => this.setAccount(same, null));

		this.setAccount(node, value, description);
		this.closeAccount();
		this.refreshAccounts();

		if(this.row !== null) {
			this.open(this.row);
		}

	}

	static setAccount(node, value, description = null) {

		node.querySelectorAll('[data-account-chosen]').forEach(chosen => chosen.remove());

		const number = (value === null) ? node.dataset.number : value.padEnd(8, '0');

		if(value === null || number === node.dataset.number) {
			this.showAccount(node, node.dataset.number);
			return;
		}

		node.append(this.getChosen(node, value));

		document.querySelectorAll('.preaccounting-import-account[data-account="'+ node.dataset.account +'"]').forEach(same => this.showAccount(same, number, description));

	}

	static getChosen(node, value) {

		const chosen = this.create('input');
		chosen.type = 'hidden';
		chosen.name = node.dataset.name;
		chosen.value = value;
		chosen.dataset.accountChosen = '1';

		return chosen;

	}

	static showAccount(node, number, description = null) {

		const tooltip = node.qs('.preaccounting-import-account-link > .util-tooltip');

		tooltip.dataset.initial ??= tooltip.dataset.tooltip;
		tooltip.dataset.tooltip = description ?? tooltip.dataset.initial;
		tooltip.textContent = number;

		// L'infobulle de la TVA finit par le compte auquel elle est rattachée. Dans la feuille du téléphone, le compte
		// est hors de son rang
		(node.closest('.util-table-row') ?? this.row).querySelectorAll('.preaccounting-import-list-account > div > .util-tooltip').forEach(vat => {

			vat.dataset.initial ??= vat.dataset.tooltip;

			if(vat.dataset.initial.endsWith(' '+ node.dataset.number)) {
				vat.dataset.tooltip = vat.dataset.initial.slice(0, -node.dataset.number.length) + number;
			}

		});

	}

	static declineAccount(node) {

		// Le compte choisi avant de vider le champ reste celui du rang si la personne annule
		node.querySelectorAll('[data-account-chosen]').forEach(chosen => chosen.disabled = true);
		node.append(this.getChosen(node, ''));

		this.toggleDeclined(node, true);

	}

	static restoreAccount(link) {

		const node = link.closest('.preaccounting-import-account');

		node.querySelector('[data-account-chosen]:enabled').remove();
		node.querySelectorAll('[data-account-chosen]').forEach(chosen => chosen.disabled = false);

		this.toggleDeclined(node, false);

	}

	static toggleDeclined(node, isDeclined) {

		node.qs('.preaccounting-import-account-link').hidden = isDeclined;
		node.qs('.preaccounting-import-account-declined').hidden = (isDeclined === false);

		// Dans la feuille du téléphone, le compte est hors de son rang
		(this.row ?? node.closest('.util-table-row')).classList.toggle('preaccounting-import-declined', isDeclined);

		this.refreshAccounts();

		if(this.row !== null) {
			this.open(this.row);
		}

	}

	/** Le rang que le serveur vient de rendre remplace celui que la feuille du téléphone montrait. */
	static renderAccount(chosen) {

		this.account = null;

		if(this.row !== null) {
			this.open(chosen.closest('.util-table-row'));
		}

		this.refreshAccounts();

	}

	/** Le nombre d'opérations du mois sans celles qu'on vient d'écarter, et les boutons qui valent encore. */
	static refreshAccounts() {

		const form = qs('#preaccounting-import-month');

		if(form === null) {
			return;
		}

		const chosen = Array.from(document.querySelectorAll('.preaccounting-import-account [data-account-chosen]:enabled'));
		const title = form.qs('.preaccounting-import-count');
		const count = parseInt(title.dataset.count) - chosen.filter(input => input.value === '').length;

		title.textContent = (count === 0) ? title.dataset.textNone : ((count === 1) ? title.dataset.textOne : title.dataset.textMany.replace('#', count));

		form.querySelectorAll('[data-import-submit]').forEach(button => button.classList.toggle('hide', count === 0));
		form.querySelectorAll('[data-import-save]').forEach(button => button.classList.toggle('hide', chosen.length === 0));

	}

	static getSheet() {

		let sheet = qs('#preaccounting-import-sheet');

		if(sheet !== null) {
			return sheet;
		}

		sheet = this.create('div', 'util-sheet');
		sheet.id = 'preaccounting-import-sheet';
		sheet.hidden = true;

		const scrim = this.create('div', 'util-sheet-scrim');
		scrim.addEventListener('click', () => this.close());

		const panel = this.create('div', 'util-sheet-panel');
		panel.tabIndex = -1;

		sheet.append(scrim, panel);
		document.body.append(sheet);

		return sheet;

	}

	static getGrab() {
		return this.create('div', 'util-sheet-grab');
	}

	/** Le titre dit l'opération comme la carte : sa référence, quand elle en a une, et son montant. */
	static getHead(row) {

		const head = this.create('div', 'util-sheet-head');
		const title = this.create('h4');

		const link = this.getLink(row);

		title.textContent = [link?.textContent.trim(), this.getAmount(row)].filter(text => text).join(' · ');

		const close = this.create('a', 'util-sheet-close');
		close.innerHTML = Lime.Asset.icon('x-lg');
		close.addEventListener('click', () => this.close());

		head.append(title, close);

		return head;

	}

	static getBody(row) {

		const body = this.create('div', 'util-sheet-body');

		// La date et le libellé entier, que la carte coupe à la largeur de l'écran
		const identity = this.create('div', 'util-deck-row');
		const name = this.create('div', 'util-deck-row-name');
		const date = this.create('div', 'util-annotation');

		date.textContent = row.qs('.preaccounting-import-list-date').textContent.trim();
		name.append(date, ...Array.from(row.qs('.preaccounting-import-list-customer').childNodes, node => node.cloneNode(true)));
		identity.append(name);
		body.append(identity);

		const link = this.getLink(row);

		if(link !== null) {

			const target = this.create('a', 'util-deck-row');
			target.href = link.href;

			const label = this.create('div', 'util-deck-row-name');
			label.textContent = link.dataset.sheetLabel ?? link.textContent.trim();

			const arrow = this.create('span', 'util-deck-arrow');
			arrow.innerHTML = Lime.Asset.icon('chevron-right');

			target.append(label, arrow);
			body.append(target);

		}

		const title = this.create('h5', 'preaccounting-import-sheet-title');
		title.textContent = row.closest('.preaccounting-import-list').qs('.preaccounting-import-list-entries').textContent.trim();

		body.append(title, this.getEntries(row));

		return body;

	}

	/** Le montant de l'opération : celui que sa cellule désigne (`data-sheet-amount`) quand elle en dit plusieurs, sinon
	 * sa première ligne, qu'il soit dans un bloc ou en texte nu, hors du lien qui ouvre la feuille et de ce que
	 * la cellule porte dessous (badge « Partiel », opération bancaire rapprochée). */
	static getAmount(row) {

		const amount = row.qs('.preaccounting-import-list-amount [data-sheet-amount]');

		if(amount !== null) {
			return amount.textContent.trim();
		}

		const node = Array.from(row.qs('.preaccounting-import-list-amount').childNodes).find(node => node.textContent.trim() !== '');

		return (node === undefined || node.classList?.contains('preaccounting-import-list-open')) ? '' : node.textContent.trim();

	}

	/** Le lien de la référence : celui de la cellule, ou du libellé d'une opération bancaire, hors des mentions. */
	static getLink(row) {

		const reference = row.qs('.preaccounting-import-list-reference');

		return reference.qs(':scope > a[href], :scope > div:first-child > a[href]');

	}

	/**
	 * Une ligne de table par écriture, ses trois colonnes au même x d'une écriture à l'autre : le compte et son nom,
	 * le sens, le montant, et sous lui le mode de règlement quand il ne redit pas celui du cahier. Le bureau les écrit
	 * dans quatre cellules, une ligne par écriture.
	 */
	static getEntries(row) {

		// Une opération écartée n'a plus d'écritures à montrer
		if(row.classList.contains('preaccounting-import-declined')) {

			const table = this.create('table');
			const node = this.getAccounts(row.qs('.preaccounting-import-list-account')).map(account => account.number[0]).find(node => node instanceof Element && node.matches('.preaccounting-import-account'));

			table.insertRow().insertCell().append(node);

			return table;

		}

		const accounts = this.getAccounts(row.qs('.preaccounting-import-list-account'));
		const amounts = this.split(row.qs('.preaccounting-import-list-entry'));
		const directions = this.split(row.qs('.preaccounting-import-list-direction'));

		const paymentCell = row.qs('.preaccounting-import-list-payment:not(.preaccounting-import-list-payment-register)');
		const payments = (paymentCell === null) ? [] : this.split(paymentCell);

		const table = this.create('table');
		const tbody = this.create('tbody');

		accounts.forEach((account, index) => {

			const tr = this.create('tr');

			const accountCell = this.create('td');
			accountCell.append(...account.number);

			if(account.name !== '') {
				const name = this.create('div', 'util-annotation');
				name.textContent = account.name;
				accountCell.append(name);
			}

			const directionCell = this.create('td', 'text-center preaccounting-import-sheet-direction');
			directionCell.append(...(directions[index] ?? []));

			const amountCell = this.create('td', 'text-end preaccounting-import-sheet-amount');
			const amount = this.create('b');
			amount.append(...(amounts[index] ?? []));
			amountCell.append(amount);

			if(payments[index] !== undefined) {
				const payment = this.create('div', 'util-annotation');
				payment.append(...payments[index]);
				amountCell.append(payment);
			}

			tr.append(accountCell, directionCell, amountCell);
			tbody.append(tr);

		});

		table.append(tbody);

		return table;

	}

	/**
	 * Chaque écriture a son numéro de compte, que le bureau nomme dans l'infobulle (AccountUi::getTooltip()), ou la
	 * marque d'un compte manquant seule. La feuille écrit le nom sous le numéro, sans le numéro que la ligne porte
	 * déjà : au doigt, l'infobulle ne s'ouvre pas.
	 */
	static getAccounts(cell) {

		return Array.from(cell.children, child => {

			// Le compte qui peut être changé passe dans la feuille avec son champ, et revient au rang à la fermeture
			if(child.classList.contains('preaccounting-import-account')) {

				const place = this.create('div');
				place.dataset.accountPlace = child.dataset.account;
				child.replaceWith(place);

				const tooltip = child.qs('.util-tooltip');

				return {
					number: [child],
					name: (tooltip === null) ? '' : tooltip.dataset.tooltip.trim().replace(/^\d+\s*/, '')
				};

			}

			const tooltip = child.qs('.util-tooltip');

			if(tooltip === null) {
				return {
					number: Array.from(child.childNodes, node => node.cloneNode(true)),
					name: ''
				};
			}

			const number = tooltip.textContent.trim();
			const text = tooltip.dataset.tooltip.trim();

			return {
				number: [document.createTextNode(number)],
				name: text.startsWith(number) ? text.substring(number.length).trim() : text
			};

		});

	}

	static returnAccounts() {

		if(this.row === null) {
			return;
		}

		this.row.querySelectorAll('[data-account-place]').forEach(place => {
			const node = qs('#preaccounting-import-sheet').qs('.preaccounting-import-account[data-account="'+ place.dataset.accountPlace +'"]');
			place.replaceWith(node);
		});

	}

	/** Les lignes d'une cellule que le bureau sépare par des `<br>`, chacune en nœuds copiés. */
	static split(cell) {

		const lines = [[]];

		cell.childNodes.forEach(node => {

			if(node.nodeName === 'BR') {
				lines.push([]);
			} else {
				lines[lines.length - 1].push(node.cloneNode(true));
			}

		});

		return lines;

	}

	static create(tag, className = null) {

		const element = document.createElement(tag);

		if(className !== null) {
			element.className = className;
		}

		return element;

	}

}

document.addEventListener('click', event => PreaccountingImport.touch(event));

document.delegateEventListener('autocompleteSelect', '.preaccounting-import-account input[data-autocomplete-field]', function(e) {
	PreaccountingImport.chooseAccount(this, e.detail.value);
});

// En plein écran, le champ et sa liste passent sous body
document.addEventListener('click', event => {
	if(event.target.isConnected && event.target.closest('.preaccounting-import-account, .autocomplete-wrapper') === null) {
		PreaccountingImport.closeAccount();
	}
});

// Un clic dans la feuille donne le focus à son panneau, qui contient le champ : c'est l'écouteur du clic qui en décide
document.addEventListener('focusout', event => {
	if(
		event.relatedTarget !== null &&
		event.target.closest('.preaccounting-import-account') !== null &&
		event.relatedTarget.closest('.preaccounting-import-account, .autocomplete-wrapper') === null &&
		event.relatedTarget.contains(event.target) === false
	) {
		PreaccountingImport.closeAccount();
	}
});

// Échap ferme la feuille où que soit le focus, Tab pouvant l'avoir fait sortir du panneau, que rien ne retient ; et elle
// seule, comme tout ce qui s'ouvre par-dessus l'écran
Lime.Escape.register(() => PreaccountingImport.closeEscape());

// La feuille ne vaut que pour la carte : la fenêtre qui passe 768 px la referme, comme une navigation, qui remplace
// la page sous elle
window.matchMedia('(min-width: 768px)').addEventListener('change', event => {
	if(event.matches) {
		PreaccountingImport.close();
	}
});

document.addEventListener('navigation.wakeup', () => PreaccountingImport.close());

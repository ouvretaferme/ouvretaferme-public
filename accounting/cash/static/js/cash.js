
document.delegateEventListener('autocompleteBeforeQuery', '[data-autocomplete-field="accountNumber"]', function(e) {

	if(e.detail.input.firstParent('form').qs('[name="register"]') !== null) {
		const register = e.detail.input.firstParent('form').qs('[name="register"]').getAttribute('value');
		e.detail.body.append('register', register);
	}

});

document.delegateEventListener('autocompleteSelect', '#panel-cash-create [data-wrapper="accountNumber"] [data-autocomplete-field="accountNumber"]', function(e) {

	if(e.detail.value && qs('[name="vatRate"]')) {

		qs('[name="vatRate"]').value = e.detail.vatRate;

		// Poser la valeur ne déclenche aucun événement : sans ce rappel, la TVA et le HT restent
		// vides jusqu'à ce que le montant TTC soit retouché, ce qui est impossible quand il est
		// verrouillé par la transaction Stripe qui le porte
		Cash.recalculateAmount(qs('[name="vatRate"]'));

	}

});

// À la modification, le taux de la ligne reste. Les montants suivent quand un compte de TVA entre ou sort
document.delegateEventListener('autocompleteSelect', '#panel-cash-update [data-wrapper="accountNumber"] [data-autocomplete-field="accountNumber"]', function() {

	const form = this.firstParent('form');
	const vat = form.qs('[name="vat"]');

	if(vat && (Cash.isTax(form) || !(parseFloat(vat.value) > 0))) {
		Cash.recalculateAmount(form.qs('[name="vatRate"]'));
	}

});

class Cash {

	/** Sur un compte de TVA, le montant est déjà une taxe et non une base : aucune TVA ne s'en extrait. */
	static isTax(form) {
		return (form.qs('[name="accountNumber"]')?.value ?? '').startsWith('445');
	}

	/** Le pli « Plus d'options » ne cache jamais une case cochée : il ne se replie qu'une fois la case décochée. */
	static toggleOptions(head) {

		const fold = head.closest('.util-fold');

		if(fold.querySelector('[name="vatAutoLiquidation"]')?.checked) {
			return;
		}

		fold.classList.toggle('util-fold-open');

	}

	static recalculateAmount(target) {

		if(
			target.name === 'amountExcludingVat' ||
			target.name === 'vat'
		) {
			return;
		}

		const form = target.firstParent('form');

		const amountIncludingVat = parseFloat(form.qs('[name="amountIncludingVat"]').value);
		const vatRate = parseFloat(form.qs('[name="vatRate"]').value);

		if(
			isNaN(amountIncludingVat) === false &&
			isNaN(vatRate) === false
		) {

			const amountExcludingVatField = form.qs('[name="amountExcludingVat"]');
			const vatField = form.qs('[name="vat"]');

			const autoLiquidationField = form.qs('[name="vatAutoLiquidation"]');

			// Autoliquidée, la TVA ne se paie pas au vendeur : le montant payé est le HT, et la TVA s'y ajoute au taux
			if(autoLiquidationField !== null && autoLiquidationField.checked) {

				amountExcludingVatField.value = amountIncludingVat;
				vatField.value = Math.round(amountIncludingVat * vatRate) / 100;

			} else if(vatRate > 0 && Cash.isTax(form) === false) {

				amountExcludingVatField.value = calculateExcludingFromIncluding(amountIncludingVat, vatRate);
				vatField.value = calculateVatFromIncluding(amountIncludingVat, vatRate);

			} else {
				amountExcludingVatField.value = amountIncludingVat;
				vatField.value = 0;
			}


		}

	}

	// Un seul redessin du panneau à la fois : la dernière saisie, relancée au retour du précédent
	static reloadDateRunning = false;
	static reloadDateLast = null;

	/**
	 * L'année de la date choisie décide de ce que demande le panneau (Entrée ou Crédit, nature ou compte,
	 * borne de date) : il se redessine en entier, avec le libellé et le montant déjà tapés, et la date
	 * garde le focus.
	 */
	static reloadDate(input) {

		// Le navigateur signale chaque chiffre tapé qui forme une date (0002, 0020, 0202, 2025 pour l'année, 01
		// puis 15 pour le jour) : une année à zéro de tête n'est pas encore tapée. Toute date complète redessine
		// le panneau, et pas seulement une autre année civile, l'exercice ne commençant pas toujours au 1er janvier
		if(/^[1-9][0-9]{3}-/.test(input.value) === false) {
			return;
		}

		// Deux réponses en vol s'appliqueraient dans l'ordre d'arrivée, et la dernière arrivée gagnerait : la
		// date tapée pendant le vol attend son retour, même revenue à celle du panneau, qui ne sera plus la même
		if(Cash.reloadDateRunning) {
			Cash.reloadDateLast = input.value;
			return;
		}

		if(input.value === input.defaultValue) {
			return;
		}

		const form = input.firstParent('form');

		Cash.reloadDateLast = input.value;
		Cash.fetchDate(form, Cash.getDateValues(form));

	}

	/**
	 * Ce que le panneau redessiné doit garder : la dernière date tapée, et le libellé, le tiers et le montant du
	 * formulaire, même remplacé entre-temps, qui garde ce qu'on y a tapé pendant le vol.
	 */
	static getDateValues(form) {

		const values = {date: Cash.reloadDateLast};

		// L'opération aussi : une requête POST se lit dans son corps, pas dans son URL (`INPUT()`)
		['id', 'description', 'thirdParty', 'amountIncludingVat'].forEach((name) => {
			form.qs('[name="'+ name +'"]', field => values[name] = field.value);
		});

		// Le traitement décide des champs qui le suivent, que seul le serveur sait dessiner
		form.qs('[name="isWithoutProof"]:checked', radio => values.missingTreatment = radio.value);

		return values;

	}

	static fetchDate(form, values) {

		Cash.reloadDateRunning = true;

		// En POST : un libellé peut nommer quelqu'un, et une URL finit dans l'historique et les journaux du serveur
		new Ajax.Query(form)
			.url(form.dataset.dateUrl)
			.method('post')
			.body(values)
			.fetch()
			.then(() => {

				Cash.reloadDateRunning = false;

				const formReloaded = qs('#panel-cash-update form[data-date-url]');

				if(formReloaded === null) {
					return;
				}

				Cash.keepTyped(form, formReloaded);

				const valuesLast = Cash.getDateValues(form);

				if(Object.keys(values).some(name => values[name] !== valuesLast[name])) {

					// Le panneau repeint montre ce qui a été envoyé : il reprend ce qu'on a tapé depuis, et c'est lui
					// qu'on lira au retour suivant
					['description', 'amountIncludingVat'].forEach((name) => {
						formReloaded.qs('[name="'+ name +'"]', field => field.value = valuesLast[name]);
					});

					Cash.fetchDate(formReloaded, valuesLast);

				} else {
					formReloaded.qs('[name="date"]')?.focus();
				}

			}, () => {
				Cash.reloadDateRunning = false;
			});

	}

	/**
	 * Ce qu'on a choisi ou tapé et que le serveur n'a pas reçu passe dans le panneau redessiné. Un champ laissé tel quel suit
	 * la nouvelle date, et un choix que l'exercice de cette date n'a pas laisse celui du serveur.
	 */
	static keepTyped(form, formReloaded) {

		form.qsa('[name="accountNumber"][type="radio"]:checked, [name="cashReceiptsNature"]:checked', (checked) => {

			formReloaded.qs('[type="radio"][name="'+ checked.name +'"][value="'+ checked.value +'"]', (radio) => {

				if(checked.name === 'accountNumber') {
					form.qs('.proof-associate', (group) => formReloaded.qs('.proof-associate')?.replaceWith(group));
				}

				if(radio.checked === false) {
					radio.checked = true;
					radio.dispatchEvent(new CustomEvent('change', {bubbles: true}));
				}

			});

		});

		Cash.keepAccount(form.qs('[data-autocomplete-field="accountNumber"]'), formReloaded.qs('[data-autocomplete-field="accountNumber"]'));

		Cash.keepVat(form, formReloaded);

	}

	/** La TVA tapée, que le choix sans justificatif d'une ligne marquée redessine aussi (`ProofWithoutProof.changeCash()`). */
	static keepVat(node, nodeReloaded) {

		['vatRate', 'vat', 'amountExcludingVat'].forEach((name) => {

			const field = node.qs('[name="'+ name +'"]');

			if(field !== null && field.value !== field.defaultValue) {
				nodeReloaded.qs('[name="'+ name +'"]', fieldReloaded => fieldReloaded.value = field.value);
			}

		});

		const box = node.qs('[name="vatAutoLiquidation"]');

		if(box !== null && box.checked !== box.defaultChecked) {

			nodeReloaded.qs('[name="vatAutoLiquidation"]', (boxReloaded) => {
				boxReloaded.checked = box.checked;
				boxReloaded.closest('.util-fold').classList.toggle('util-fold-open', box.checked);
			});

		}

	}

	/**
	 * Un texte tapé sans choisir de compte n'en est pas un : le champ se vide, et l'envoi le réclame. L'ancien compte reste
	 * caché dessous jusqu'à ce que la recherche parte (`AutocompleteField.query()`), d'où la comparaison au dernier choix.
	 */
	static keepAccount(field, fieldReloaded) {

		if(field === null || fieldReloaded === null || field.value === field.defaultValue) {
			return;
		}

		const item = (AutocompleteField.chosen[field.id] === field.value) ? field.firstParent('form').qs('#'+ field.dataset.autocompleteItems +' input') : null;

		fieldReloaded.value = (item === null) ? '' : field.value;
		AutocompleteField.chosen[fieldReloaded.id] = fieldReloaded.value;

		fieldReloaded.firstParent('form').qs('#'+ fieldReloaded.dataset.autocompleteItems, (items) => {
			items.replaceChildren(...(item === null ? [] : [item]));
		});

		if(item !== null) {
			AutocompleteField.dispatch(fieldReloaded, 'autocompleteSelect', {value: item.value, itemText: field.value});
		}

	}

	static updateInitial(target, structure, register) {

		new Ajax.Query()
			.trigger(target)
			.latest('cash-initial', 300)
			.method('get')
			.url('/cash/cash:computeInitial?structure=' + structure + '&id=' + register + '&expected=' + encodeURIComponent(target.value))
			.fetch();

	}

	static updateBalance(target, structure, register) {

		new Ajax.Query()
			.trigger(target)
			.latest('cash-balance', 300)
			.method('get')
			.url('/cash/cash:computeBalance?structure=' + structure + '&id=' + register + '&date='+ target.value)
			.fetch();

	}

}

// Masqué, le champ de l'associé ne part plus avec le formulaire : l'opération irait sinon au compte de l'associé qui y
// reste, et non au compte choisi dans la liste (`CashLib::create()`)
document.delegateEventListener('change', '[data-wrapper="accountNumber"] input[type="radio"][name="accountNumber"]', function() {

	const hidden = (this.value !== '');

	this.firstParent('form').qs('.proof-associate', (group) => {
		group.classList.toggle('hide', hidden);
		group.qsa('input', (input) => input.disabled = hidden);
	});

});

document.delegateEventListener('change', '#panel-cash-update [name="date"]', function() {

	Cash.reloadDate(this);

});

// Au livre des recettes, seul l'achat d'une immobilisation demande son compte
document.delegateEventListener('change', '[data-wrapper="cashReceiptsNature"] input[name="cashReceiptsNature"]', function() {

	this.firstParent('form').qs('[data-wrapper="accountNumber"]')?.classList.toggle('hide', this.value !== 'asset');

});

document.delegateEventListener('change', '[data-accounts-proposed] [name="paymentMethod"]', function() {

	const form = this.firstParent('form');
	const accounts = JSON.parse(form.dataset.accountsProposed);

	CashRegister.applyAccount(form, accounts[this.value] ?? null);

});

document.delegateEventListener('change', '[data-register-stripe-methods] [name="paymentMethod"]', function() {

	CashRegister.applyStripe(this.firstParent('form'), parseInt(this.value));

});

document.delegateEventListener('change', '[data-register-bank] [name="paymentMethod"]', function() {

	CashRegister.applyBankRequired(this.firstParent('form'), this.value);

});

document.delegateEventListener('change', '[data-register-existing-form] [name="paymentMethod"]', function() {

	CashRegister.applyExisting(this.firstParent('form'), this.value);

});

// La ligne qui annonce la création du compte ne vaut que pour un compte absent du plan, proposé ou choisi par « Créer le
// compte » (`AccountUi::getAutocompleteCreatable()`), et plus dès que la saisie efface le choix
document.delegateEventListener('autocompleteSelect', '[data-wrapper~="accountNumber"] [data-autocomplete-field="accountNumber"]', function(e) {

	CashRegister.applyCreated(this.firstParent('form'), e.detail.created ? e.detail.value : null);

});

document.delegateEventListener('autocompleteUpdate', '[data-wrapper~="accountNumber"] [data-autocomplete-field="accountNumber"]', function() {

	CashRegister.applyCreated(this.firstParent('form'), null);

});

// La case du solde initial ne vaut que pour un autre compte que celui du cahier. Le champ ne fait pas buller ses
// événements : `delegateEventListener` les écoute en capture.
document.delegateEventListener('autocompleteSelect', '[data-autocomplete-field="accountNumber"]', function(e) {

	CashRegister.applyInitialTransfer(this.firstParent('form'), e.detail.itemText);

});

document.delegateEventListener('autocompleteUpdate', '[data-autocomplete-field="accountNumber"]', function() {

	CashRegister.applyInitialTransfer(this.firstParent('form'), null);

});

document.delegateEventListener('change', '[data-wrapper="transferInitial"] input[name="transferInitial"]', function() {

	CashRegister.applyInitialTransfer(this.firstParent('form'), null);

});

document.delegateEventListener('click', '[data-register-account-proposed]', function(e) {

	e.preventDefault();

	const wrapper = this.firstParent('[data-wrapper~="accountNumber"]');

	CashRegister.applyAccount(this.firstParent('form'), JSON.parse(this.dataset.registerAccountProposed));

	wrapper.classList.remove('form-error-wrapper');
	wrapper.qsa('p.form-error-message', node => node.remove());

});

class CashRegister {

	/**
	 * Le groupe de la case paraît quand le compte choisi n'est plus celui du cahier, et la case cochée montre
	 * l'écriture, avec le compte choisi, à la place de la phrase sur ce qui reste au compte quitté.
	 */
	static applyInitialTransfer(form, label) {

		const group = form.qs('[data-wrapper="transferInitial"]');

		if(group === null) {
			return;
		}

		const accountNumber = form.qs('[name="accountNumber"]')?.value ?? '';
		const isChanged = (accountNumber !== '' && accountNumber !== group.dataset.registerAccount);
		const isChecked = group.qs('input[name="transferInitial"]').checked;

		group.classList.toggle('hide', isChanged === false);
		group.qs('.cash-register-initial-checked').classList.toggle('hide', isChecked === false);
		group.qs('.cash-register-initial-unchecked').classList.toggle('hide', isChecked);

		if(isChanged) {
			group.qsa('.cash-register-initial-account', cell => {
				if(label !== null || cell.dataset.accountNumber !== accountNumber) {
					cell.textContent = label ?? accountNumber;
					cell.dataset.accountNumber = accountNumber;
				}
			});
		}

	}

	// Un seul redessin du panneau de liaison à la fois : la dernière date saisie, relancée au retour du précédent
	static reloadLinkDateRunning = false;
	static reloadLinkDateLast = null;

	/**
	 * La date de reprise d'une liaison Stripe ou SumUp redessine le panneau, qui recalcule le solde à cette date.
	 *
	 * Le navigateur signale chaque chiffre tapé qui forme une date (0002, 0020, 0202 pour l'année) : une date hors
	 * des bornes n'est pas encore tapée, et le serveur la remplacerait par celle qu'il propose. Le verrou du
	 * formulaire jette tout envoi pendant qu'un autre est en vol, si bien que la date finale serait perdue : elle
	 * attend le retour du précédent. La date choisie passe tout de suite dans le formulaire de liaison, dont le
	 * bouton attend le retour du redessin.
	 */
	static reloadLinkDate(input) {

		if(
			/^[1-9][0-9]{3}-/.test(input.value) === false ||
			input.value < input.min ||
			input.value > input.max
		) {
			return;
		}

		CashRegister.reloadLinkDateLast = input.value;

		// La liaison part de la date affichée, même si le redessin ne revient pas
		input.firstParent('.panel').qsa('form:not([method="get"])', form => {
			form.qs('[name="fromDate"]', field => field.value = input.value);
			form.qsa('[type="submit"]', node => node.setAttribute('disabled', 'disabled'));
		});

		if(CashRegister.reloadLinkDateRunning) {
			return;
		}

		CashRegister.fetchLinkDate(input.form, input.firstParent('.panel').id);

	}

	static fetchLinkDate(form, panelId) {

		const date = CashRegister.reloadLinkDateLast;

		form.qs('[name="fromDate"]').value = date;

		let url = form.getAttribute('data-ajax-form');
		url += url.includes('?') ? '&' : '?';
		url += new URLSearchParams(form.form()).toString();

		CashRegister.reloadLinkDateRunning = true;

		new Ajax.Navigation(form)
			.method('GET')
			.url(url)
			.fetch()
			.then(() => {

				CashRegister.reloadLinkDateRunning = false;

				const formReloaded = qs('#'+ panelId +' form[method="get"]');

				if(formReloaded !== null && CashRegister.reloadLinkDateLast !== date) {
					CashRegister.fetchLinkDate(formReloaded, panelId);
				}

			}, () => {
				CashRegister.reloadLinkDateRunning = false;
				qs('#'+ panelId, panel => panel.qsa('form:not([method="get"]) [type="submit"]', node => node.removeAttribute('disabled')));
			});

	}

	// Un mode dont les versements n'auraient aucune opération bancaire où se rapprocher remplace la comptabilité et l'envoi par son appel
	static applyBankRequired(form, method) {

		let required = false;

		form.qsa('[data-register-bank-required]', node => {

			const shown = (node.dataset.registerBankRequired === method);

			node.classList.toggle('hide', shown === false);
			required = (required || shown);

		});

		form.qs('[data-register-fields]').classList.toggle('hide', required);

	}

	// Un cahier déjà tenu sur le mode choisi est signalé, sans empêcher d'en ouvrir un second
	static applyExisting(form, method) {

		form.qsa('[data-register-existing]', node => node.classList.toggle('hide', node.dataset.registerExisting !== method));

	}

	// Un cahier Stripe peut passer sous zéro : l'aide du compte lui recommande un compte hors du 53
	static applyStripe(form, method) {

		const methods = JSON.parse(form.dataset.registerStripeMethods);

		form.qs('.cash-register-account-stripe', node => node.classList.toggle('hide', methods.includes(method) === false));

	}

	static applyAccount(form, account) {

		AutocompleteField.apply(form.qs('[data-autocomplete-field="accountNumber"]'), account ?? {
			value: '',
			itemText: ''
		});

		this.applyCreated(form, (account !== null && account.created) ? account.value : null);

	}

	static applyCreated(form, accountNumber) {

		form.qs('.cash-register-account-created', node => {

			node.classList.toggle('hide', accountNumber === null);
			node.qs('.cash-register-account-class').textContent = accountNumber ?? '';

			// Le bloc d'aide qui ne porte plus rien de visible se cache avec la ligne, sans quoi sa bordure resterait sous le champ
			node.parentElement.classList.toggle('hide', Array.from(node.parentElement.children).every(child => child.classList.contains('hide')));

		});

	}

}

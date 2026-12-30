/**
 * Le groupe « Sans justificatif » de l'attribution d'une opération bancaire (R-63) et de la
 * modification d'une ligne de caisse marquée (R-87). À la banque, choisir un traitement, puis un compte
 * au premier, remplit la grille par le serveur, comme une trame : la colonne posée porte data-pattern,
 * ce qui la rend remplaçable par un autre choix ou par une trame. « Une charge » ne remplit qu'une
 * grille que personne n'a encore saisie.
 */
class ProofWithoutProof {

	/** Une colonne que « Pas une charge » a posée porte le compte de son associé ou de l'exploitant, et n'est pas une saisie. */
	static isFilled(column) {

		if(column.qs('[data-associate]') !== null) {
			return false;
		}

		const account = column.qs('[name^="accountNumber["]')?.value ?? '';

		if(account !== '') {

			const accountsNotCharge = Array.from(qsa('#proof-without [name="missingAccount"]')).map(field => field.value);

			return (['108', '455'].concat(accountsNotCharge).some(value => value !== '' && account.startsWith(value)) === false);

		}

		return Array.from(column.qsa('[data-descend-lock="1"]')).some(field => /^account(Number|Label)\[/.test(field.name) === false);

	}

	/**
	 * La ligne de l'associé dans une grille que « Une charge » garde : ses montants restent, et son compte et son tiers, que le
	 * champ « Associé » tenait fermés, se vident et s'ouvrent. Le compte choisi ensuite laisse le taux tapé, comme sur la
	 * ligne que « Une charge » pose (`WithoutProofLib::getOperation()`).
	 */
	static openAssociate(columns) {

		const column = columns.find(column => column.qs('[data-associate]') !== null);

		if(column === undefined) {
			return;
		}

		const columnFilled = columns.find(ProofWithoutProof.isFilled);

		['thirdParty', 'accountNumber', 'accountLabel'].forEach(name => column.qs('[data-autocomplete-field^="'+ name +'["]', field => {

			AutocompleteField.apply(field, {value: '', itemText: ''});

			// `operation.js` lit le champ tantôt par sa valeur, tantôt par son attribut
			field.setAttribute('value', '');
			field.setAttribute('placeholder', columnFilled.qs('[data-autocomplete-field^="'+ name +'["]').getAttribute('placeholder'));
			field.disabled = false;

			delete field.dataset.associate;
			delete field.dataset.descendLock;

		}));

		column.dataset.vatKept = 'rate';

		// Le tiers commun, que la ligne de l'associé ne suivait pas
		Operation.spreadCommon(false);

	}

	static change(input) {

		const container = input.firstParent('#proof-without');
		const treatment = container.qs('[name="missingTreatment"]:checked');

		if(treatment === null) {
			return;
		}

		const account = container.qs('#proof-without-account');

		if(account !== null) {
			account.classList.toggle('hide', treatment.value !== 'not-charge');
		}

		const chosen = container.qs('[name="missingAccount"]:checked');

		// « Un associé » demande son tiers, dont le compte courant se crée avec l'écriture (G3-16)
		container.qs('.proof-associate')?.classList.toggle('hide', treatment.value !== 'not-charge' || chosen === null || chosen.value !== 'associate');

		const body = {
			missingTreatment: treatment.value,
			missingAccount: chosen !== null ? chosen.value : '',
			// Revenue à « Un associé », la ligne de l'associé reprend celui que son champ a gardé
			associate: container.qs('[name="associate[0]"]')?.value ?? '',
		};

		const updated = qs('#operation-update-list [name="id[0]"]');
		const columns = Array.from(qsa(((updated === null) ? '#operation-create-list' : '#operation-update-list') +' .operation-create[data-index]'));

		// La réponse d'un choix précédent, encore en vol, réécrirait la grille gardée
		if(treatment.value === 'charge' && columns.some(ProofWithoutProof.isFilled)) {

			Ajax.Query.cancel('proof-associate-0');
			Ajax.Query.cancel('journal-pattern');
			JournalOperationChoice.forget(input.firstParent('form'), 'journal-pattern');

			ProofWithoutProof.openAssociate(columns);

			return;

		}

		if(updated !== null) {

			// À l'édition, l'écriture liée à l'opération bancaire ne se retire pas : le traitement la
			// réécrit en place, sous le même identifiant (R-98b).
			body.operation = updated.value;

		} else {

			// Toutes les colonnes cèdent la place : le traitement décide de l'écriture entière, et ce qui
			// avait été saisi avant n'a plus de sens pour lui.
			body.patternRemove = columns.map((column) => column.dataset.index).join(',');

		}

		// Une route d'écriture lit l'opération dans le corps de la requête, pas dans l'URL : ses
		// paramètres y sont recopiés, comme le fait JournalPattern.apply().
		new URLSearchParams(container.dataset.url.split('?')[1] ?? '').forEach((value, key) => body[key] = value);

		// Le compte de l'associé choisi juste avant s'écrirait sur la ligne du nouveau choix
		Ajax.Query.cancel('proof-associate-0');

		// La clé de la trame (`JournalPattern.apply()`) : les deux choix refont la même grille
		const request = new Ajax.Query(container)
			.latest('journal-pattern')
			.showFailure()
			.url(container.dataset.url)
			.method('post')
			.body(body)
			.fetch();

		JournalOperationChoice.follow(input.firstParent('form'), 'journal-pattern', request, () => ProofWithoutProof.change(input), '0');

	}

	/**
	 * À la ligne de caisse, le traitement change les champs eux-mêmes (le compte associé à la place
	 * du compte de charge, un montant sans TVA quand la dépense n'est pas une charge) : le serveur
	 * redessine le conteneur du traitement, et laisse en place la date et le libellé tapés. La TVA tapée
	 * passe dans les champs redessinés, quand ils y sont encore.
	 */
	static changeCash(input) {

		const container = input.firstParent('#cash-treatment');
		const form = new FormData(input.firstParent('form'));

		const url = new URL(container.dataset.url, location.href);
		url.searchParams.append('missingTreatment', input.value);
		url.searchParams.append('accountNumber', form.getAll('accountNumber').pop() ?? '');

		ProofWithoutProof.appendCashTyped(url, form);

		new Ajax.Query(container)
			.latest('cash-treatment')
			.url(url)
			.method('get')
			.fetch()
			.then(() => qs('#cash-treatment', containerReloaded => Cash.keepVat(container, containerReloaded)));

	}

	/**
	 * Le traitement et son cumul se décident sur ce qui est tapé et pas encore enregistré (R-100b, R-88).
	 * Le champ du compte peut garder l'ancienne valeur à côté de la nouvelle : c'est la dernière que PHP
	 * lit au POST, d'où le `pop()` de `changeCash()`.
	 */
	static appendCashTyped(url, form) {

		['date', 'amountIncludingVat'].forEach((name) => {
			if(form.has(name)) {
				url.searchParams.append(name, form.get(name));
			}
		});

	}

	/**
	 * Un autre compte choisi sur une ligne marquée fait apparaître ou disparaître le choix, sans toucher
	 * au reste du panneau : le serveur dit si ce compte reçoit un traitement (R-100b). Le traitement déjà
	 * coché voyage avec le compte, pour rester coché si le choix demeure.
	 */
	static changeCashAccount(accountNumber) {

		const wrapper = qs('#cash-without-proof');

		if(wrapper === null) {
			return;
		}

		const url = new URL(wrapper.dataset.url, location.href);
		url.searchParams.append('accountNumber', accountNumber);

		const treatment = wrapper.qs('[name="isWithoutProof"]:checked');

		if(treatment !== null) {
			url.searchParams.append('missingTreatment', treatment.value);
		}

		ProofWithoutProof.appendCashTyped(url, new FormData(wrapper.firstParent('form')));

		new Ajax.Query(wrapper)
			.latest('cash-without-proof')
			.url(url)
			.method('get')
			.fetch();

	}

}

document.delegateEventListener('autocompleteSelect', '#panel-cash-update [data-wrapper="accountNumber"] [data-autocomplete-field="accountNumber"]', function(e) {

	ProofWithoutProof.changeCashAccount(e.detail.value);

});

document.delegateEventListener('change', '#cash-treatment [name="isWithoutProof"]', function() {

	ProofWithoutProof.changeCash(this);

});

document.delegateEventListener('change', '#proof-without [name="missingTreatment"], #proof-without [name="missingAccount"]', function() {

	ProofWithoutProof.change(this);

});

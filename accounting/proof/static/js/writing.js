/**
 * « Payé par » dans la saisie ouverte depuis un justificatif (lot 3, L3b) : le choix rebâtit la
 * contrepartie par le serveur, qui renvoie sa seule colonne.
 */
class ProofWriting {

	static changePayer(input) {

		const container = input.firstParent('#proof-paid-by');

		// « Un associé » demande son tiers, dont le compte courant se crée avec l'écriture (G3-16)
		container.qs('.proof-associate')?.classList.toggle('hide', input.value !== 'associate');
		container.qs('.proof-cashflow-payer')?.classList.toggle('hide', input.value !== 'cashflow');
		const isAssociate = container.dataset.associates.split(' ').includes(input.value);
		const wasAssociate = container.qs('.proof-paid-at').classList.contains('hide') === false;
		container.qs('.proof-paid-at').classList.toggle('hide', isAssociate === false);

		// En trésorerie, les dates de la grille suivent « Payé le » sous un associé, et reprennent en le quittant
		// celles que le serveur a rendues, qui sont la date de l'opération bancaire quand elle paie ; entre deux
		// autres payeurs, une date tapée à la main reste
		const paidAt = container.qs('[name="paidAt"]');

		const hasPaidAt = ProofWriting.hasPaidAt(paidAt);

		if(isAssociate && hasPaidAt) {
			ProofWriting.applyPaidAt(paidAt);
		} else if(wasAssociate && hasPaidAt) {
			paidAt.value = paidAt.defaultValue;
			ProofWriting.resetDates(paidAt);
		}

		ProofWriting.refreshBounds();

		// Le pied compte comme l'opération bancaire tant qu'elle paie (`OperationWriteUi::getCreateBalance()`)
		OperationAmount.refreshBalance();

		// Le compte de l'associé choisi juste avant s'écrirait sur la ligne du nouveau payeur
		Ajax.Query.cancel('proof-associate-'+ container.dataset.index);

		const request = new Ajax.Query(container)
			.latest('proof-paid-by')
			.showFailure()
			.url(container.dataset.url)
			.method('post')
			.body({
				proof: container.dataset.proof,
				index: container.dataset.index,
				paidBy: input.value,
				// Le serveur rebâtit la ligne du payeur : revenue à « Un associé », elle reprend celui que son champ a gardé
				associate: container.qs('[name="associate['+ container.dataset.index +']"]')?.value ?? '',
			})
			.fetch();

		JournalOperationChoice.follow(input.firstParent('form'), 'proof-paid-by', request, () => ProofWriting.changePayer(input), container.dataset.index);

	}

	// Le tiers de la ligne du payeur, désactivé sous « Un associé », suit l'associé choisi, croix comprise : `associate[<index>]` nomme cette ligne.
	// Son compte, que seul le serveur connaît, s'annonce dans la contrepartie. À l'engagement, cette ligne est celle
	// du fournisseur, et l'associé n'entre que dans le règlement. L'opération bancaire sans justificatif porte le même
	// champ sans « Payé par », et sans règlement.
	static applyAssociate(input, detail) {

		if(input.firstParent('#proof-paid-by')?.dataset.settlement) {
			return;
		}

		const index = input.dataset.autocompleteField.match(/\[(\d+)\]/)[1];
		const group = input.firstParent('.proof-associate');

		AutocompleteField.apply(qs('[data-third-party][data-associate][data-index="'+ index +'"]'), detail);

		new Ajax.Query(group)
			.latest('proof-associate-'+ index)
			.url(group.dataset.url)
			.method('post')
			.body({
				index: index,
				financialYear: input.firstParent('form').qs('[name="financialYear"]').value,
				thirdParty: detail.value ?? '',
			})
			.fetch();

	}

	// En trésorerie, la charge payée par l'associé est datée du paiement : les lignes de la grille suivent « Payé le ».
	// À l'engagement, la grille reste à la date du justificatif, et seul le règlement prend « Payé le ».
	static applyPaidAt(input) {
		ProofWriting.setDates(input, input.value, input.value);
	}

	// Ouvert vide et pas encore rempli, « Payé le » n'a daté aucune ligne : une date tapée dans la grille reste
	static hasPaidAt(input) {
		return (input.value !== '' || input.defaultValue !== '');
	}

	// Une ligne ajoutée n'a reçu aucune date du serveur : celle de la ligne du payeur vaut pour toutes. La date de paiement redevient vide, comme le serveur la rend
	static resetDates(input) {

		const {index} = input.firstParent('#proof-paid-by').dataset;

		ProofWriting.setDates(input, qs('#operation-create-list [name="date['+ index +']"]')?.defaultValue ?? '', '');

	}

	static setDates(input, date, paymentDate) {

		if(input.firstParent('#proof-paid-by').dataset.datesFollow === undefined) {
			return;
		}

		const form = input.firstParent('form');

		// Décochée, « Même date » cache la date commune, que le navigateur juge encore à l'envoi
		form.qsa('[name="commonDate"], #operation-create-list [name^="date["]', field => Operation.setCommonValue(field, date));
		form.qsa('#operation-create-list [name^="paymentDate["]', field => ProofWriting.setPaymentDate(field, paymentDate));

	}

	// Un champ que personne n'a rempli affiche son attribut, et suit encore la date de sa ligne (`Operation.copyDate()`)
	static setPaymentDate(field, value) {

		field.setAttribute('value', value);

		if(field.value !== value) {
			field.value = value;
		}

	}

	// L'associé peut payer dans un autre exercice que celui du justificatif, et le serveur en juge : les dates n'ont alors plus
	// de bornes. Tant que « Payé le » est dans l'exercice du justificatif, elles les gardent, et une date de paiement d'un autre
	// exercice est arrêtée. Ces bornes sont celles de la date commune : une ligne ajoutée reçoit celles de l'exercice affiché.
	static refreshBounds() {

		const container = qs('#proof-paid-by[data-dates-follow]');

		if(container === null) {
			return;
		}

		const form = container.firstParent('form');
		const isAssociate = (container.qs('.proof-paid-at').classList.contains('hide') === false);
		const paidAtField = container.qs('[name="paidAt"]');
		const paidAt = paidAtField.value;
		const hasPaidAt = ProofWriting.hasPaidAt(paidAtField);
		const commonDate = form.qs('[name="commonDate"]');

		['min', 'max'].forEach(name => commonDate.dataset[name] ??= commonDate.getAttribute(name));

		const {min, max} = commonDate.dataset;
		const isOutside = (isAssociate && paidAt !== '' && (paidAt < min || paidAt > max));

		form.qsa('[name="commonDate"], #operation-create-list [name^="date["], #operation-create-list [name^="paymentDate["]', field => {

			['min', 'max'].forEach(name => isOutside ? field.removeAttribute(name) : field.setAttribute(name, commonDate.dataset[name]));

			// Une ligne que le serveur vient de rendre a la date du justificatif ; une date tapée à la main reste
			if(isAssociate && hasPaidAt && field.dataset.paidAt === undefined && field.value === field.defaultValue) {
				field.name.startsWith('paymentDate[') ? ProofWriting.setPaymentDate(field, paidAt) : Operation.setCommonValue(field, paidAt);
			}

			field.dataset.paidAt = '';

		});

	}

}

// Une trame, une ligne ajoutée ou un payeur changé rendent des lignes neuves
document.addEventListener('ajaxAfterFetch', () => ProofWriting.refreshBounds());

document.delegateEventListener('change', '#proof-paid-by [name="paidAt"]', function() {

	ProofWriting.applyPaidAt(this);
	ProofWriting.refreshBounds();

});

document.delegateEventListener('autocompleteSelect', '.proof-associate [data-autocomplete-field^="associate["]', function(e) {

	ProofWriting.applyAssociate(this, e.detail);

});

document.delegateEventListener('change', '#proof-paid-by [name="paidBy"]', function() {

	ProofWriting.changePayer(this);

});

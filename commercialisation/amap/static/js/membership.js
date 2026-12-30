document.delegateEventListener('change', '#amap-membership-create [name="price"]', e => {

	const amount = e.delegateTarget.firstParent('form').qs('[name="amount"]');

	if(amount === null) {
		return;
	}

	amount.value = e.delegateTarget.dataset.amount;

});

document.delegateEventListener('change', '[data-membership-end] [name="startAt"]', e => AmapMembership.changeStart(e.delegateTarget));

document.delegateEventListener('change', '[data-membership-end] [name="endAt"]', e => AmapMembership.changeEnd(e.delegateTarget));

document.delegateEventListener('change', '#amap-membership-update [name="endAt"]', e => AmapMembership.refreshPassed(e.delegateTarget));

/** La période du panneau d'enregistrement : la fin suit le début tant que personne ne l'a choisie. */
class AmapMembership {

	/**
	 * « Enregistrer » pose sa question quand la fin saisie est déjà passée, et la retire sinon : `lime.js` lit
	 * `data-confirm` au clic.
	 */
	static refreshPassed(input) {

		const form = input.firstParent('form');
		const submit = form.qs('[type="submit"]');

		if(input.value !== '' && input.value < form.dataset.today) {
			submit.setAttribute('data-confirm', form.dataset.passedConfirm);
		} else {
			submit.removeAttribute('data-confirm');
		}

	}

	static changeStart(input) {

		const period = input.firstParent('[data-membership-end]');

		if(period.dataset.membershipEnd === 'chosen' || input.value === '') {
			return;
		}

		period.qs('[name="endAt"]').value = this.getEndAt(input.value, period.dataset.renewDate);

	}

	static changeEnd(input) {
		input.firstParent('[data-membership-end]').dataset.membershipEnd = 'chosen';
	}

	/**
	 * La règle de `MembershipLib::getDefaultEndAt()` : un an jour pour jour, ou, sous une date de renouvellement,
	 * la prochaine à venir. Le jour se borne au dernier du mois.
	 */
	static getEndAt(startAt, renewDate) {

		const [year, month, day] = startAt.split('-').map(Number);

		if(renewDate === '') {
			return this.format(new Date(Date.UTC(year + 1, month - 1, day - 1)));
		}

		const [, renewMonth, renewDay] = renewDate.split('-').map(Number);

		const getDate = (renewYear) => {
			const days = new Date(Date.UTC(renewYear, renewMonth, 0)).getUTCDate();
			return this.format(new Date(Date.UTC(renewYear, renewMonth - 1, Math.min(renewDay, days))));
		};

		return (getDate(year) < startAt) ? getDate(year + 1) : getDate(year);

	}

	static format(date) {
		return date.toISOString().substring(0, 10);
	}

}

/*
 * « Par rapport à… » (`\sequence\FlowUi::getRelativeDrawer()`) : un écart en semaines à une implantation, d'où se déduit
 * la semaine de l'intervention. L'écran qui l'ouvre lui donne sa semaine et écrit dans ses champs celle qu'il rend.
 */
class SequenceRelative {

	// Fermé, le tiroir garde ses champs désactivés : un nombre obligatoire et caché retiendrait l'envoi du formulaire
	static toggle(drawer, open) {
		drawer.classList.toggle('hide', open === false);
		drawer.qsa('input, select', field => field.disabled = (open === false));
		Lime.Alert.hideErrors(drawer);
	}

	static open(drawer, week) {

		const gap = drawer.qs('[data-sequence-relative-gap]');

		this.toggle(drawer, true);

		if(week === null) {
			gap.value = '';
		} else {
			const weeks = Task.weekIndex(week) - Task.weekIndex(this.getFrom(drawer));
			gap.value = Math.abs(weeks);
			drawer.qs('[data-sequence-relative-side]').value = (weeks < 0) ? 'before' : 'after';
		}

		gap.focus();

	}

	static getFrom(drawer) {
		return JSON.parse(drawer.dataset.weeks)[drawer.qs('[data-sequence-relative-from]')?.value ?? 0];
	}

	// La semaine où mène l'écart, ou null pour un écart vide ou refusé, avec lequel le navigateur retient l'envoi. Un refus se
	// dit dès la saisie, un écart vide à l'envoi seulement : l'effacer est le premier geste pour en saisir un autre
	static getWeek(drawer) {

		const gap = drawer.qs('[data-sequence-relative-gap]');
		const side = drawer.qs('[data-sequence-relative-side]');

		side.qsa('option', option => option.textContent = (gap.value === '0' || gap.value === '1') ? option.dataset.singular : option.dataset.plural);

		gap.setCustomValidity('');

		let week = null;

		if(gap.validity.valid) {

			week = Task.shiftWeek(this.getFrom(drawer), (side.value === 'before') ? -gap.value : Number(gap.value));

			const [first, last] = JSON.parse(drawer.dataset.years);
			const year = parseInt(week);

			// Un écart démesuré quitte le calendrier, et son année n'est plus un nombre
			if((year >= first && year <= last) === false) {
				gap.setCustomValidity(drawer.dataset.outside);
				week = null;
			}

		}

		const refused = (gap.value !== '' && gap.validationMessage !== '');

		Lime.Alert.showErrors(drawer.closest('.form-group'), refused ? [['relative', gap.validationMessage, 'relative']] : []);

		return week;

	}

}

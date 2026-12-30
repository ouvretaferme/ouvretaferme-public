class HrPresence {

	/**
	 * Enregistrer pose sa question quand le jour de départ saisi passe avant la fin d'une absence de la période
	 * (`data-absence-until`), ou le jour d'arrivée après son début (`data-absence-from`), et la retire sinon :
	 * `lime.js` lit `data-confirm` au clic. Un départ vidé ne coupe rien, la période n'ayant plus de fin.
	 */
	static watchDates(form) {

		const arrival = form.qs('[name="from"]');
		const departure = form.qs('[name="to"]');
		const submit = form.qs('[type="submit"]');

		if(submit === null) {
			return;
		}

		const update = () => {

			if(departure !== null && departure.value !== '' && departure.value < form.dataset.absenceUntil) {
				submit.setAttribute('data-confirm', form.dataset.absenceConfirm);
			} else if(arrival !== null && arrival.value !== '' && arrival.value > form.dataset.absenceFrom) {
				submit.setAttribute('data-confirm', form.dataset.absenceConfirmArrival);
			} else {
				submit.removeAttribute('data-confirm');
			}

		};

		[arrival, departure].forEach(field => {

			if(field !== null) {
				field.addEventListener('input', update);
				field.addEventListener('change', update);
			}

		});

		update();

	}

}

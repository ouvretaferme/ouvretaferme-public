class ToolboxTreatment {

	// La case d'un mois coche ou décoche toutes ses lignes, comme celle d'une livraison de la boutique (`DateManage`).
	static toggleMonthSelection(target) {

		CheckboxField.all(target.firstParent('.treatment-month'), target.checked, '[name="batch[]"]');

		this.changeSelection();

	}

	// La case d'un mois suit ses lignes, qu'elles aient été cochées par elle ou une à une : cochée si toutes le sont,
	// entre les deux si une partie l'est. indeterminate n'existe qu'en propriété, aucun attribut HTML ne le pose.
	static changeSelection() {

		qsa('#treatment-book .batch-all-group', field => {

			const fields = field.firstParent('.treatment-month').qsa('[name="batch[]"]');
			const checked = Array.from(fields).filter(node => node.checked).length;

			field.checked = (fields.length > 0 && checked === fields.length);
			field.indeterminate = (checked > 0 && checked < fields.length);

		});

		return Batch.changeSelection('#batch-treatment', null);

	}

	// Le jour choisi dans une rangée du panneau « Traitement fait » ou « Compléter » (`TreatmentUi::getCompleteDays()`) :
	// il remplace le jour proposé, et « Enregistrer » le poste.
	static selectDay(day) {

		const days = day.closest('[data-treatment-days]');

		days.querySelectorAll('.util-day.is-selected').forEach(selected => {
			selected.classList.remove('is-selected');
			selected.querySelector('.util-calendar').classList.remove('util-calendar-selected');
		});

		day.classList.add('is-selected');
		day.querySelector('.util-calendar').classList.add('util-calendar-selected');

		days.parentElement.querySelector('input[type="hidden"]').value = day.dataset.treatmentDay;

	}

}

// La croix de la barre décoche les lignes par `Batch.hideSelection()`, qui ne connaît pas l'état entre les deux des mois :
// les mois se relisent après elle, d'où l'écoute à la remontée et non à la capture.
document.delegateEventListener('click', '#batch-treatment .batch-hide', function() {

	ToolboxTreatment.changeSelection();

}, {capture: false});

document.delegateEventListener('click', '[data-treatment-days] [data-treatment-day]', function(e) {

	e.preventDefault();

	ToolboxTreatment.selectDay(this);

});

// Le lieu ou la surface posés par l'assolement depuis « Compléter » (`TreatmentUi::getCompletePlace()`) : le carnet
// dessous ne les connaît pas et se recharge à la fermeture du panneau, comme une note ouverte hors de sa liste
// (`base/note/view/note.v.php`). « Enregistrer » remet la fermeture simple, le carnet arrivant avec la réponse.
document.delegateEventListener('click', '#panel-treatment-complete [data-treatment-reload]', function() {

	this.closest('.panel').dataset.close = 'reload';

});

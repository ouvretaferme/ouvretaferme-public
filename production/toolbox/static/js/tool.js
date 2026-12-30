class ToolboxTool {

	// Les saisies rapides de la page affichée, par l'identifiant de leur formulaire
	static forms = new Map();

	/**
	 * « Ajouter » recharge la page : ce qui est tapé pour un autre pluviomètre ou un autre compteur se reprend dans les
	 * champs de la page remplacée, qui gardent leur valeur une fois hors du document.
	 */
	static restoreEntries(list) {

		const formsBefore = this.forms;

		this.forms = new Map();

		list.qsa('.rain-quick', form => {

			this.forms.set(form.id, form);

			// Un « Ajouter » encore sans réponse garde son verrou sur le formulaire qui remplace le sien : touché une seconde
			// fois, il compterait la même quantité deux fois
			form.dataset.lock = form.id;

			const formBefore = formsBefore.get(form.id);

			if(formBefore === undefined) {
				return;
			}

			formBefore.qsa('input:not([type="hidden"])', field => {
				if(field.value !== field.defaultValue) {
					form.elements[field.name].value = field.value;
				}
			});

			if(formBefore.closest('.util-fold-open') !== null) {
				form.closest('.util-fold')?.classList.add('util-fold-open');
			}

		});

	}

	/**
	 * La saisie d'un pluviomètre ou d'un compteur se déplie sous sa ligne, le curseur dans la quantité. Elle referme
	 * celle d'une autre ligne tant que rien n'y est tapé : une quantité qui n'est pas ajoutée reste à l'écran.
	 */
	static toggleEntry(row) {

		const opening = (row.classList.contains('util-fold-open') === false);

		if(opening) {
			row.parentElement.querySelectorAll(':scope > .util-fold-open').forEach(rowOpen => {
				if(this.getField(rowOpen).value === '') {
					rowOpen.classList.remove('util-fold-open');
				}
			});
		}

		row.classList.toggle('util-fold-open', opening);

		if(opening) {
			this.getField(row).focus();
		}

	}

	static getField(row) {
		return row.querySelector('.toolbox-gauges-entry input[type="number"]');
	}

}

// Ce qui vient d'être ajouté ne revient pas dans la page rechargée, ni ce qui était tapé quand la personne la quitte. Le
// formulaire se lit dans le détail : un rechargement a pu l'ôter de la page avant sa réponse.
document.addEventListener('ajaxAfterFetch', e => {

	if(e.detail.failed === false) {

		const form = e.detail.trigger?.closest('.rain-quick') ?? null;
		const getContent = form => String(new URLSearchParams(form.form()));

		// Une autre quantité tapée avant la réponse n'est pas partie, le verrou la refuse : elle reste dans son champ
		if(form !== null && ToolboxTool.forms.has(form.id) && getContent(ToolboxTool.forms.get(form.id)) === getContent(form)) {
			ToolboxTool.forms.delete(form.id);
		}

	}

});

document.addEventListener('navigation.sleep', () => ToolboxTool.forms.clear());

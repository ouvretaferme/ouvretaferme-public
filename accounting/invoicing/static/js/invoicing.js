class Invoicing {


	static uploadFile() {

		qs('[name="attachment"]').click();

	}

	static updateFileName(input) {

		qs('#label-file-name').textContent = input.files[0] ? input.files[0].name : '';

	}

	/*
	 * Les montants d'une approbation partielle, recalculés au serveur comme à l'envoi pour les articles cochés. Le tableau
	 * montre qu'il attend dès la case, sans délai de frappe pendant lequel ses montants passeraient pour justes. Sans
	 * réponse, un message prend sa place et sa hauteur : il montrerait les montants des articles cochés avant.
	 */
	static refreshPartialApproval(input) {

		const amounts = input.form.qs('#invoicing-partial-approval');
		const query = new URLSearchParams();

		input.form.qsa('[name="lines[]"]:checked', line => query.append('lines[]', line.value));

		// Sans nœud de contexte : son verrou désactiverait le bouton d'envoi à chaque case
		new Ajax.Query()
			.trigger(amounts)
			.latest('invoicing-partial-approval')
			.method('get')
			.url(amounts.dataset.url +'&'+ query)
			.timeout(5000)
			.showMissing()
			.fetch()
			.catch(() => {
				amounts.style.minHeight = amounts.offsetHeight +'px';
				amounts.qs('table', table => table.remove());
				amounts.qs('.util-block-warning').removeHide();
			});

	}
}

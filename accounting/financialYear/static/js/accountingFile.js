class FinancialYearAccountingFile {

	static choose() {

		qs('#accounting-file-input').click();

	}

	static upload(input) {

		if(input.files.length === 0) {
			return;
		}

		submitAjaxForm(qs('#' + input.getAttribute('form')), qs('#label-accounting-file'));

		// Le corps est déjà lu : vidé, le champ redéclenche change si l'on reprend le même fichier
		// après un refus
		input.value = '';

	}

}

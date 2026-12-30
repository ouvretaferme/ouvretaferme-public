<?php
new Page(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);

	$data->eStructure->validate('canManageAccounting');

	if($data->eStructure->usesAccounting() === FALSE) {
		throw new RedirectAction('/comptabilite/parametrer?structure='.$data->eStructure['id']);
	}

})
	/**
	 * Ce que le bouton d'un mois importera, source par source, avant qu'il importe. Un mois que la synthèse
	 * ne propose pas d'importer y renvoie, sans erreur : l'import a pu se faire dans un autre
	 * onglet, ou l'exercice se fermer.
	 */
	->get('/@/import/importer', function($data) {

		[$from] = \preaccounting\PreaccountingLib::determineFromTo($data->eStructure['eFinancialYear'], GET('from', '?string'), NULL);
		$data->month = substr($from, 0, 7);

		$urlMonth = \preaccounting\PreaccountingUi::urlMonth($data->eStructure, $data->month);

		// Les gardes du bouton de la synthèse
		if(
			$data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE or
			\financialYear\FinancialYearLib::isHasVatMissing($data->eStructure, $data->eStructure['eFinancialYear'])
		) {
			throw new RedirectAction($urlMonth);
		}

		$summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		// Un mois hors de l'exercice n'est pas dans la synthèse, donc rien que son bouton importerait
		$data->sources = array_key_exists($data->month, $summary['months'])
			? \preaccounting\ImportLib::getMonth($data->eStructure, $summary['months'][$data->month])
			: [];

		if($data->sources === []) {
			throw new RedirectAction($urlMonth);
		}

		\preaccounting\ImportAccountLib::prepare($data->eStructure, $data->sources);

		$data->count = array_sum(array_column($data->sources, 'count'));

		throw new ViewAction($data);

	})
	->post('doSaveAccounts', function($data) {

		if($data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE) {
			throw new NotExpectedAction('Financial year is closed');
		}

		$summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		if(array_key_exists(POST('month'), $summary['months']) === FALSE) {
			throw new NotExistsAction();
		}

		$saved = \preaccounting\ImportAccountLib::save(
			$data->eStructure,
			\preaccounting\ImportLib::getMonth($data->eStructure, $summary['months'][POST('month')]),
			POST('privateAccountNumber', 'array'), POST('accountNumber', 'array'), POST('importAccountNumber', 'array'),
		);

		throw new ReloadAction('preaccounting', 'Import::accountsSaved', $saved);

	})
	/** Ce qui est prêt sur tous les mois. Sans rien de prêt, renvoie à la synthèse pour la même raison qu'un mois. */
	->get('all', function($data) {

		// Les gardes du bouton de la synthèse
		if(
			$data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE or
			\financialYear\FinancialYearLib::isHasVatMissing($data->eStructure, $data->eStructure['eFinancialYear'])
		) {
			throw new RedirectAction(\preaccounting\PreaccountingUi::urlSummary($data->eStructure));
		}

		$data->summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);
		$data->grid = \preaccounting\ResumeLib::getImportGrid($data->summary, FALSE);

		if($data->grid['ready'] === 0) {
			throw new RedirectAction(\preaccounting\PreaccountingUi::urlSummary($data->eStructure));
		}

		throw new ViewAction($data);

	});
?>

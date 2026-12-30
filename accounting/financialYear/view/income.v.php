<?php
new AdaptativeView('index', function($data, PanelTemplate $t) {

	return new \financialYear\IncomeUi()->update($data->eStructure, $data->year, $data->categories, $data->cIncome, $data->isTurnover, $data->taxSystemCollected, $data->isFromCreation);

});

/** Depuis la création d'un exercice : le panneau se ferme, et sa fermeture relit la création, avec la moyenne du micro-BA. */
new JsonView('doUpdate', function($data, AjaxTemplate $t) {

	$t->js()->success('financialYear', 'Income::saved');
	$t->qs('#panel-financial-year-income')->setAttribute('data-close', 'reload');
	$t->js()->closePanel('#panel-financial-year-income');

});
?>

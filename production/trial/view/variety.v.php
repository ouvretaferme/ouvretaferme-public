<?php
$render = function(\trial\Trial $eTrial, \Collection $cVariety, AjaxTemplate $t) {

	$t->js()->closePanel('#panel-trial-variety-update');
	$t->qs('#trial-varieties')->outerHtml(new \trial\VarietyUi()->getList($eTrial, $cVariety));
	$t->qs('#trial-tab-varieties')->innerHtml((string)$eTrial['varieties']);

	// La tête d'un essai en préparation dit s'il peut démarrer, et ce que sa suppression emporte.
	if($eTrial->acceptCompose()) {
		$t->qs('#trial-start')->outerHtml(\trial\TrialUi::getStart($eTrial));
		$t->qs('#trial-start-missing')->outerHtml(\trial\TrialUi::getStartMissing($eTrial));
		$t->qs('#trial-delete')->outerHtml(\trial\TrialUi::getDelete($eTrial));
	}

};

// La ligne d'ajout repeinte avec la table reprend le curseur, sa liste fermée : elle couvrirait la variété ajoutée.
new JsonView('doCreate', function($data, AjaxTemplate $t) use($render) {

	$render($data->eTrial, $data->cVariety, $t);

	if($data->eTrial->acceptCreateVariety()) {
		$t->js()->eval('AutocompleteField.focus(qs(\'#trial-varieties .util-table-add-entry [name="name"]\'))');
	}

});

new JsonView(['doUpdate', 'doDelete'], function($data, AjaxTemplate $t) use($render) {
	$render($data->eTrial, $data->cVariety, $t);
});

new AdaptativeView('update', function($data, PanelTemplate $t) {
	return new \trial\VarietyUi()->update($data->e);
});
?>

<?php
$render = function(\trial\Trial $eTrial, \Collection $cCriterion, array $proposed, AjaxTemplate $t) {

	$t->qs('#trial-criteria')->outerHtml(new \trial\CriterionUi()->getList($eTrial, $cCriterion, $proposed));
	$t->qs('#trial-tab-criteria')->innerHtml((string)$eTrial['criteria']);

	// La tête d'un essai en préparation dit s'il peut démarrer, et ce que sa suppression emporte.
	if($eTrial->acceptCompose()) {
		$t->qs('#trial-start')->outerHtml(\trial\TrialUi::getStart($eTrial));
		$t->qs('#trial-start-missing')->outerHtml(\trial\TrialUi::getStartMissing($eTrial));
		$t->qs('#trial-delete')->outerHtml(\trial\TrialUi::getDelete($eTrial));
	}

};

new JsonView('doCreate', function($data, AjaxTemplate $t) use($render) {

	$t->js()->closePanel('#panel-trial-criterion-create');
	$render($data->eTrial, $data->cCriterion, $data->proposed, $t);

	$t->js()->success('trial', 'Criterion::created');

});

new JsonView('doCreateProposed', function($data, AjaxTemplate $t) use($render) {

	$render($data->eTrial, $data->cCriterion, $data->proposed, $t);

	$t->js()->success('trial', 'Criterion::createdProposed', ['value' => $data->created]);

});

new JsonView(['doUpdate', 'doDelete'], function($data, AjaxTemplate $t) use($render) {

	$t->js()->closePanel('#panel-trial-criterion-update');
	$render($data->eTrial, $data->cCriterion, $data->proposed, $t);

});

new AdaptativeView('create', function($data, PanelTemplate $t) {
	return new \trial\CriterionUi()->create($data->e);
});

new AdaptativeView('update', function($data, PanelTemplate $t) {
	return new \trial\CriterionUi()->update($data->e);
});
?>

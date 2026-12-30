<?php
new AdaptativeView('create', function($data, PanelTemplate $t) {
	return new \trial\PhotoUi()->create($data->e, $data->corrected);
});

new AdaptativeView(['update', 'updateCorrect'], function($data, PanelTemplate $t) {
	return new \trial\PhotoUi()->update($data->e, $data->corrected);
});

new JsonView('render', function($data, AjaxTemplate $t) {

	$t->qs('#trial-entry-variety-'.$data->eVariety['id'])->outerHtml(new \trial\ValueUi()->getVariety($data->eParticipant, $data->eVariety, $data->cCriterion, $data->corrected, open: TRUE));
	$t->qs('#trial-entry-footer')->outerHtml(new \trial\ParticipantUi()->getFooter($data->eParticipant, $data->corrected));

	// Avant la fermeture : la suite d'un dépôt de plusieurs fichiers est portée par le panneau qui se ferme.
	if($data->created) {
		$t->js()->eval('TrialPhotoDrop.next('.json_encode(\trial\PhotoUi::getId($data->eVariety, $data->eCriterion)).')');
	}

	$t->js()->closePanel('#panel-trial-photo-create');
	$t->js()->closePanel('#panel-trial-photo-update');

});
?>

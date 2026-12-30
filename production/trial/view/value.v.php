<?php
new JsonView(['doSave', 'doCorrect'], function($data, AjaxTemplate $t) {

	$ui = new \trial\ValueUi();
	$eVariety = $data->eVariety;

	$t->qs('#trial-entry-state-'.$eVariety['id'])->outerHtml($ui->getState($eVariety, $data->cCriterion));
	$t->qs('#trial-entry-grown-'.$eVariety['id'])->outerHtml($ui->getGrown($data->e, $eVariety, $data->corrected));

	foreach($data->cCriterionPosted as $criterionId => $eCriterion) {
		$t->qs('#trial-entry-info-'.$eVariety['id'].'-'.$criterionId)->outerHtml($ui->getInfo($eVariety, $eCriterion));
	}

	$t->qs('#trial-entry-footer')->outerHtml(new \trial\ParticipantUi()->getFooter($data->e, $data->corrected));

	if($data->submitted) {
		$t->js()->success('trial', $data->corrected ? 'Value::corrected' : 'Value::saved');
	}

});
?>

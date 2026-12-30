<?php
new AdaptativeView('/groupe/{id}/essais', function($data, CommunityCommonTemplate $t) {

	$t->tab = 'trial';
	$t->title = s("Essais variétaux");

	$ui = new \trial\TrialUi();

	$t->mainTitle = $ui->getListHeader($data->eStructure, $data->canCreate, $data->cTrial->notEmpty());

	echo $ui->getList($data->eStructure, $data->cTrial, $data->trialEnabled, $data->canCreate, $data->cParticipantOnline);

});

new AdaptativeView(['/groupe/{id}/essais/{trial@int}', '/groupe/{id}/essais/{trial@int}/par-critere', '/groupe/{id}/essais/{trial@int}/par-participant', '/groupe/{id}/essais/{trial@int}/varietes', '/groupe/{id}/essais/{trial@int}/criteres', '/groupe/{id}/essais/{trial@int}/participants', '/groupe/{id}/essais/{trial@int}/reglages', '/groupe/{id}/essais/{trial@int}/saisie', '/groupe/{id}/essais/{trial@int}/participants/{participant@int}'], function($data, CommunityCommonTemplate $t) {

	$t->tab = 'trial';
	$t->title = $data->eTrial['name'];

	$ui = new \trial\TrialUi();

	$t->mainTitle = $ui->getHeader($data->eTrial, $data->tab === 'entry' ? $data->eParticipantOnline : new \trial\Participant(), $data->eCommunity);
	$t->mainTabs = $ui->getTabs($data->eTrial, $data->tab, $data->eParticipantOnline, $data->withResults);

	echo match($data->tab) {
		'synthesis' => new \trial\SynthesisUi()->getTable($data->eTrial, $data->cVarietySorted, $data->cCriterion, $data->search, $data->sorted),
		'byCriterion' => new \trial\SynthesisUi()->getByCriterion($data->eTrial, $data->cVariety, $data->cCriterion, $data->cParticipant),
		'entry' => new \trial\ParticipantUi()->getMine($data->eTrial, $data->eParticipant, $data->cVariety, $data->cCriterion),
		'correction' => new \trial\ParticipantUi()->getEntry($data->eParticipant, $data->cVariety, $data->cCriterion, corrected: TRUE),
		'results' => new \trial\SynthesisUi()->getTableForParticipant($data->eTrial, $data->cVarietySorted, $data->cCriterion, $data->eCommunity),
		'resultsByCriterion' => new \trial\SynthesisUi()->getForParticipant($data->eTrial, $data->cVariety, $data->cCriterion),
		'byParticipant' => new \trial\SynthesisUi()->getByParticipant($data->eTrial, $data->cVariety, $data->cCriterion, $data->cParticipant),
		'varieties' => new \trial\VarietyUi()->getList($data->eTrial, $data->cVariety),
		'criteria' => new \trial\CriterionUi()->getList($data->eTrial, $data->cCriterion, $data->proposed),
		'participants' => new \trial\ParticipantUi()->getList($data->eTrial, $data->cParticipant, $data->ccStructure),
		'settings' => $ui->getSettings($data->eTrial, $data->cFunder, $data->eCommunity, $data->eUserAuthor),
	};

});

// La saisie de qui a quitté le groupe : les onglets de l'essai ne lui sont plus ouverts.
new AdaptativeView('entry', function($data, BaseTemplate $t) {

	$t->title = $data->eTrial['name'];

	$ui = new \trial\ParticipantUi();

	$t->header = $ui->getEntryHeader($data->eParticipant);

	echo $ui->getMine($data->eTrial, $data->eParticipant, $data->cVariety, $data->cCriterion);

});

new AdaptativeView('create', function($data, PanelTemplate $t) {
	return new \trial\TrialUi()->create($data->e);
});

// L'étape d'invitation prend la place de la création, sur la page d'où la création est partie.
new JsonView('doCreate', function($data, AjaxTemplate $t) {
	$t->ajaxRedirect('/trial/trial:invitation?id='.$data->e['id'], purgeLayers: TRUE);
});

new AdaptativeView('update', function($data, PanelTemplate $t) {
	return new \trial\TrialUi()->update($data->e, $data->properties, $data->cFunder);
});

new AdaptativeView('invitation', function($data, PanelTemplate $t) {
	return new \trial\TrialUi()->invitation($data->e, $data->properties, $data->cFunder);
});

new AdaptativeView('remind', function($data, PanelTemplate $t) {
	return new \trial\TrialUi()->remind($data->e, $data->cParticipant);
});

new AdaptativeView('detail', function($data, PanelTemplate $t) {
	return new \trial\SynthesisUi()->getDetail($data->e, $data->eVariety, $data->eCriterion, $data->result, $data->rows);
});

// Un tri ne remplace que sa section ; l'adresse de la page le garde pour ce critère.
new JsonView('section', function($data, AjaxTemplate $t) {

	$t->qs('#'.\trial\SynthesisUi::getAnchor($data->eCriterion))->outerHtml(new \trial\SynthesisUi()->getSection($data->e, $data->eCriterion, $data->cVariety, $data->cParticipant));
	$t->js()->pushHistory(\util\HttpUi::setArgument(\util\HttpUi::setArgument(\trial\TrialUi::url($data->e, 'byCriterion'), 'criterion', $data->eCriterion['id']), 'sort', $data->eCriterion['search']->getSort()));

});

new JsonView('queryPlant', function($data, AjaxTemplate $t) {
	$t->push('results', $data->cPlant->makeArray(fn($ePlant) => \plant\PlantUi::getAutocomplete($ePlant)));
});

new JsonView('queryVariety', function($data, AjaxTemplate $t) {
	$t->push('results', \trial\VarietyUi::getResults($data->cPlantVariety, $data->query));
});
?>

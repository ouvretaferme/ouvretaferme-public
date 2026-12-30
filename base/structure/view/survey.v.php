<?php

new AdaptativeView('surveyMain', function($data, BaseTemplate $t) {

	$t->title = s("Enquête des structures abonnées");

	if($data->cStructure->empty()) {
		echo '<p>'.s("Vous ne gérez aucune structure de production sur {siteName}.").'</p>';
	} else {

		echo \structure\SurveyUi::getIntroduction($data->eStructureRefused, $data->featureOffer);

		echo \structure\SurveyUi::getStructureChoice($data->cStructure);

		if($data->eStructureRefused->notEmpty()) {
			echo \structure\SurveyUi::getLock($data->eStructureRefused, $data->featureOffer);
		}

	}

});

new AdaptativeView('surveyStructure', function($data, StructureTemplate $t) {

	$t->title = s("Enquête des structures abonnées");

	$t->nav = 'structure';
	$t->subNav = '';

	$t->mainTitle = \main\DesignUi::getPageHeader($t->title);

	if($data->eSurvey->notEmpty()) {

		echo '<div class="util-block-info">';
			echo \Asset::icon('check-circle-fill', ['class' => 'util-block-icon']);
			echo '<h3>'.s("Merci pour votre contribution.").'</h3>';
			echo '<p>'.s("L'équipe de {siteName} utilisera vos réponses pour choisir les prochains développements. Vous pouvez revenir compléter ou corriger vos réponses.").'</p>';
		echo '</div>';

	} else {

		echo \structure\SurveyUi::getIntroduction();

	}

	echo new \structure\SurveyUi()->create($data->eSurvey, $data->eStructure);

});

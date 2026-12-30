<?php
/**
 * La page d'un réseau sur son adresse publique, quand il propose des formations ou a publié des essais
 * variétaux : le bandeau, les dates à venir, les essais publics, puis l'accès aux relevés de prix s'il a une
 * collecte ouverte au public et à ses questions fréquentes s'il en a publié. Le gabarit public des relevés, dans le conteneur des pages
 * publiques du réseau (`learning\DatePublicUi::getPublic()`).
 */
new AdaptativeView('/reseau/{fqn}', function($data, BaseTemplate $t) {

	$t->mainContainer = FALSE;
	$t->header = '';
	$t->template .= ' presentation learning-public';

	$t->title = $data->eStructure['name'];

	$ui = new \learning\DatePublicUi($data->eStructure, $data->eCommunity, embed: FALSE);

	$h = $ui->getBanner(\learning\DatePublicUi::getBannerSubtitle($data->withQuotation, $data->withCourses, $data->cTrial->notEmpty()));

	$h .= '<div class="container mt-2">';

		if($data->withCourses) {
			$h .= $ui->getList($data->cCourseDated, $data->cCourse);
		}

		if($data->cTrial->notEmpty()) {
			$h .= new \trial\TrialPublicUi()->getList($data->eCommunity, $data->cTrial);
		}

		if($data->withQuotation) {
			$h .= \quotation\ResponseUi::getCommunityAccess($data->eCommunity, $data->eStructure['eCollectPublic']);
		}

		$h .= $ui->getFaqAccess($data->faqs);

	$h .= '</div>';

	echo \learning\DatePublicUi::getPublic($h);

});
?>

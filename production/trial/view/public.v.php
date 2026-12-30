<?php
// Le gabarit de la page publique du groupe (`base/structure/view/communityAddress.v.php`), hors des moteurs de recherche.
new AdaptativeView('/reseau/{fqn}/essais/{trial@int}', function($data, BaseTemplate $t) {

	$t->mainContainer = FALSE;
	$t->header = '';
	$t->template .= ' presentation learning-public';
	$t->metaNoindex = TRUE;

	$t->title = $data->eTrial['name'];

	$ui = new \learning\DatePublicUi($data->eStructure, $data->eCommunity, embed: FALSE);

	$h = $ui->getBanner(s("Essais variétaux"), \structure\CommunityUi::url($data->eCommunity));

	$h .= '<div class="container">';
		$h .= new \trial\TrialPublicUi()->getHeader($data->eTrial);
		$h .= new \trial\SynthesisUi(public: TRUE)->getPublic($data->eTrial, $data->cVariety, $data->cVarietySorted, $data->cCriterion, $data->cParticipant, $data->cFunder);
	$h .= '</div>';

	echo \learning\DatePublicUi::getPublic('<div class="util-stack">'.$h.'</div>', brandAlways: TRUE);

});
?>

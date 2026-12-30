<?php
/**
 * Les trois écrans de la page de saisie d'un réseau, servis par ses trois portes.
 *
 * Le gabarit public, comme le tunnel de `/releves-de-prix/contribuer` : ni menu de
 * structure, ni conteneur d'écran produit. Le bandeau du réseau remplace l'en-tête, dans le
 * conteneur des pages publiques du réseau (`learning\DatePublicUi::getPublic()`).
 *
 * Une seule fermeture pour les quatre routes : ce qui les distingue, la collecte, le jeton
 * et la réponse qu'il désigne, a déjà été résolu par la page.
 */
$render = function($data, BaseTemplate $t) {

	$t->mainContainer = FALSE;
	$t->header = '';
	$t->template .= ' presentation learning-public';

	$t->title = s("Renseigner mes prix pour {value}", $data->eStructureCommunity['name']);

	$ui = new \quotation\ResponseUi($data->eStructureCommunity, $data->token, $data->eResponse, $data->eCommunity, $data->eResponseForm, $data->isLogged, eCollect: $data->eCollect, eCollectLink: $data->eCollectLink, eStructureProducer: $data->eStructureProducer, cStructureResponse: $data->cStructureResponse, pricesRequired: $data->pricesRequired);

	$isSent = ($data->step === 'done' and $data->eResponse->notEmpty());

	// Une collecte ouverte peut n'avoir aucun prix à demander (`ResponseLib::fillMissing()`).
	$isOpen = ($data->eCollect->notEmpty() and $data->eCollect['missing'] === NULL);

	$h = $ui->getBanner();

	// L'appareil ne se souvient d'une réponse que là où elle se rouvre : hors d'une collecte
	// ouverte, il ramènerait sur le bloc vide une ferme qui n'a rien demandé. Ni pour le compte d'une
	// ferme, qu'une réponse retenue par l'appareil ferait passer à une saisie sans compte.
	if(($isSent or $isOpen) and $data->eStructureProducer->empty() and $data->isStructureClosed === FALSE) {
		$h .= $ui->getMemory($data->forgetDevice);
	}

	$h .= '<section class="quotation-contribute">';
		$h .= '<div id="quotation-response" class="container">';

			$h .= $ui->getCollectHeader($data->answeredAt);

			// L'étape se lit dans l'URL, mais chacune n'existe que dans l'état qui la permet :
			// l'identité ne se demande qu'à une réponse neuve qui a des prix en attente (un
			// retour arrière après « Envoyé » n'en a plus, et l'écran annoncerait un prix prêt
			// qui n'existe pas), « envoyé » et la reconnaissance d'un appareil ne s'affichent
			// que sur une réponse existante, dont le jeton est le justificatif.
			// Hors d'une collecte ouverte rien ne se saisit, et seul « envoyé » reste lisible : la
			// ferme qui rouvre son mail de confirmation après la clôture y retrouve ce qu'elle a envoyé.
			if($isSent) {

				$h .= $ui->getSent(count($data->prices), $data->sent);

			} else if($data->eCollect->empty()) {

				$h .= $ui->getNoCollect($data->collectClosed);

			} else if($isOpen === FALSE) {

				$h .= $ui->getMissing();

			} else if(
				$data->step === 'structure' and
				$data->eStructureProducer->notEmpty() and
				$data->eStructureProducer['missing'] !== [] and
				$data->pending > 0
			) {

				$h .= $ui->getStructureMissing($data->missing, $data->cProductionOpening, $data->pending, ['prices']);

			} else if($data->eStructureProducer->notEmpty()) {

				$h .= $ui->getPrices($data->cQuotation, $data->prices, []);

			} else if($data->isStructureClosed and $data->showJoin === FALSE) {

				$h .= $ui->getStructureClosed($data->cStructureMember, $data->cStructureOutside);

			} else if($data->step === 'structure' and $data->eResponse->empty() and $data->pending > 0) {

				$h .= $ui->getStructure($data->eStructureForm, $data->pending, ['prices']);

			} else if($data->fromDevice and $data->eResponse->notEmpty()) {

				$h .= $ui->getRecognized(count($data->prices));

			} else if($data->showJoin) {

				// La grille attend : rejoindre d'abord fait répondre la ferme comme membre, depuis sa page.
				$h .= $ui->getJoin($data->cStructureJoin);

			} else {

				$h .= $ui->getPrices($data->cQuotation, $data->prices, []);

			}

		$h .= '</div>';
	$h .= '</section>';

	echo \learning\DatePublicUi::getPublic($h);

};

new AdaptativeView('/reseau/{fqn}/releves-de-prix', $render);
new AdaptativeView('/reseau/{fqn}/releves-de-prix/{hash}', $render);
new AdaptativeView('/reseau/{fqn}/releves-de-prix/invitation/{invitation}', $render);
new AdaptativeView('/reseau/{fqn}/releves-de-prix/reponse/{response}', $render);

/**
 * La grille d'une ferme, enregistrée : le message prend la place de la grille, comme sur
 * la page de prix de la ferme (`suggestion.v.php`, `doUpdatePrices`), le bandeau du réseau restant au-dessus.
 */
new AdaptativeView('/reseau/{fqn}/releves-de-prix:doPrices', function($data, AjaxTemplate $t) {

	$ui = new \quotation\ResponseUi($data->eStructureCommunity, eCommunity: $data->eCommunity, eCollect: $data->eCollect, eCollectLink: $data->eCollectLink, eStructureProducer: $data->eStructureProducer);

	$t->qs('#quotation-response')->innerHtml($ui->getCollectHeader($data->answeredAt).$ui->getStructureSent($data->pricesSent, $data->sent, $data->contributor));

});
?>

<?php
new AdaptativeView('createCollection', function($data, PanelTemplate $t) {
	return new \catalog\OfferUi()->create($data->e['structure'], $data->e);
});

new AdaptativeView('update', function($data, PanelTemplate $t) {

	return new \catalog\OfferUi()->update($data->e);

});

new JsonView('doUpdateStatus', function($data, AjaxTemplate $t) {

	$uiOffer = new \catalog\OfferUi();

	$t->qs('#product-switch-'.$data->e['id'])->toggleSwitch('post-status', [\catalog\Offer::ACTIVE, \catalog\Offer::INACTIVE]);

	// Une tête de famille n'annonce aucune quantité — le stock du catalogue se compte par format —,
	// et sa cellule reste vide comme au rendu complet.
	//
	// Le catalogue s'ouvre en panneau au-dessus d'une livraison qui montre les mêmes offres : chacun des deux tableaux a sa
	// cellule et sa forme, et l'instruction dont la cellule n'est pas à l'écran ne fait rien.
	if($data->e->isFamily() === FALSE) {
		$t->qs('#product-available-'.$data->e['id'])->innerHtml($uiOffer->getAvailability($data->e, TRUE));
		$t->qs('#catalog-available-'.$data->e['id'])->innerHtml($uiOffer->getAvailabilityCell($data->e));
	}

	// Chaque sous-ligne a basculé avec sa tête : son interrupteur et sa quantité doivent le dire,
	// sans quoi l'écran après réponse diffère de l'écran après rechargement.
	foreach($data->e['cOfferVariant'] as $eOfferVariant) {
		$t->qs('#product-switch-'.$eOfferVariant['id'])->toggleSwitch('post-status', [\catalog\Offer::ACTIVE, \catalog\Offer::INACTIVE]);
		$t->qs('#product-available-'.$eOfferVariant['id'])->innerHtml($uiOffer->getAvailability($eOfferVariant, TRUE));
		$t->qs('#catalog-available-'.$eOfferVariant['id'])->innerHtml($uiOffer->getAvailabilityCell($eOfferVariant));
	}

});
?>
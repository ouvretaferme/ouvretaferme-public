<?php
new AdaptativeView('create', function($data, StructureTemplate $t) {

	$t->title = s("Nouvelle offre");

	$t->nav = 'selling';
	$t->subNav = 'pass';

	$t->mainTitle = \pass\OfferUi::getCreateTitle($data->eStructure, $data->eProduct);

	echo new \pass\OfferUi()->create($data->e, $data->cProduct, $data->products);

});

// « Nouvelle offre » sur une structure qui ne peut pas encore en créer
new AdaptativeView('arrival', function($data, StructureTemplate $t) {

	$t->title = s("Abonnements");

	$t->nav = 'selling';
	$t->subNav = 'pass';

	$t->mainTitle = \pass\OfferUi::getArrivalTitle($data->eStructure, $data->eProduct, $data->hasConsole);

	echo new \pass\OfferUi()->getArrival($data->eStructure, $data->eProduct, $data->featureOffer, $data->saleLock);

});

new AdaptativeView('update', function($data, PanelTemplate $t) {
	return new \pass\OfferUi()->update($data->e, $data->cProduct, $data->products, $data->period);
});

new JsonView('queryProduct', function($data, AjaxTemplate $t) {
	$t->push('results', \product\ProductUi::getAutocompleteResults($data->cProduct));
});

new AdaptativeView('addProduct', function($data, AjaxTemplate $t) {
	$t->qs('#pass-tunnel-search')->insertAdjacentHtml('beforebegin', new \pass\OfferUi()->getContentProduct(new \util\FormUi(), $data->eProduct, TRUE));
});

new JsonView('askPhone', function($data, AjaxTemplate $t) {
	$t->pushPanel(new \pass\OfferShareUi()->askPhone($data->e));
});

new JsonView('doUpdateKey', function($data, AjaxTemplate $t) {

	$t->pushPanel(new \pass\OfferShareUi()->share($data->e));

	if($data->created) {
		$t->js()->success('pass', 'Offer::keyCreated');
	}

});

new AdaptativeView('website', function($data, StructureTemplate $t) {

	$t->title = s("Intégrer le lien d'abonnement sur un site internet");

	$t->nav = 'selling';
	$t->subNav = 'pass';

	$t->mainTitle = \main\DesignUi::getPageHeader($t->title, context: encode($data->e['name']), back: \pass\OfferUi::url($data->e));

	echo new \pass\OfferShareUi()->website($data->e, $data->eWebsite);

});

new AdaptativeView('deleteKey', function($data, PanelTemplate $t) {
	return new \pass\OfferShareUi()->deleteKey($data->e);
});

new JsonView('doDeleteKey', function($data, AjaxTemplate $t) {

	$t->js()->closePanel('#panel-pass-offer-delete-key');
	$t->qs('#panel-pass-offer-share')->replacePanel(new \pass\OfferShareUi()->share($data->e));
	$t->js()->success('pass', 'Offer::keyDeleted');

});
?>

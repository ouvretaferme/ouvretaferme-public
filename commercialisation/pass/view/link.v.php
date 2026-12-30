<?php
new AdaptativeView('/s-abonner/{key}', function($data, BaseTemplate $t) {

	$t->title = $data->eOffer['name'];
	$t->metaNoindex = TRUE;
	$t->header = new \pass\SubscribeUi()->getLinkHeader($data->eOffer['structure']);

	echo new \pass\SubscribeUi()->getLinkCreate($data->eOffer, $data->customerRefusal, $data->refusal, $data->ePassRunning);

});

new AdaptativeView('authenticate', function($data, BaseTemplate $t) {

	$t->title = $data->eOffer['name'];
	$t->metaNoindex = TRUE;
	$t->header = new \pass\SubscribeUi()->getLinkHeader($data->eOffer['structure']);

	echo new \pass\SubscribeUi()->getLinkAuthenticate($data->eOffer, $data->eUser);

});

new AdaptativeView('/s-abonner/{key}/paiement', function($data, BaseTemplate $t) {

	$t->title = $data->eOffer['name'];
	$t->metaNoindex = TRUE;
	$t->header = new \pass\SubscribeUi()->getLinkHeader($data->eOffer['structure']);

	echo new \pass\SubscribeUi()->getLinkPayment($data->ePass, $data->eUserOnline);

});

new AdaptativeView('/s-abonner/{key}/confirmation', function($data, BaseTemplate $t) {

	$t->title = $data->eOffer['name'];
	$t->metaNoindex = TRUE;
	$t->header = new \pass\SubscribeUi()->getLinkHeader($data->eOffer['structure']);

	echo new \pass\SubscribeUi()->getLinkConfirmation($data->eSale, $data->ePass, $data->cDelivery);

});

// La page 404 du produit (`/error:404`), sous le titre d'un lien mort
new AdaptativeView('dead', function($data, BaseTemplate $t) {

	$t->title = s("La page n'existe pas");
	$t->metaNoindex = TRUE;

	$h = '<div class="text-center mt-3 mb-3" data-error-page="404">';
		$h .= \main\DesignUi::getErrorTitle(\pass\SubscribeUi::getDeadTitle());
		$h .= '<div class="util-signature-mascot">'.\Asset::svg('main', 'friends/abeille.svg').'</div>';
	$h .= '</div>';

	$t->header = $h;

});
?>

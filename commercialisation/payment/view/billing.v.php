<?php
new AdaptativeView('/paiement/facturation', function($data, BaseTemplate $t) {

	$t->title = s("Facturation de votre place");
	$t->header = new \payment\DateEnrollmentSaleUi()->getBilling($data->e, $data->eCustomer, $data->redirectUrl);

});
?>

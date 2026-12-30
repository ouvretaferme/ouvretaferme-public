<?php
/**
 * L'étape « Facturation » d'une place qu'une autre structure que le réseau vend
 * (`DateEnrollmentSaleLib::getPaymentUrl()`) : le jeton de la place tient lieu de droit, comme sur sa page
 * publique, puis l'envoi crée la vente au nom choisi et part payer.
 */
$start = function($data) {

	$token = REQUEST('token', 'string', '');

	$data->e = \payment\DateEnrollmentSaleLib::getForBilling($token);

	// `getForBilling()` a déjà lu la place à ce jeton exact (colonne en `ascii_bin`) : `hash_equals()` n'ajoute rien
	// à ce droit, il le déclare à `PageRightSentinel`, qui le reconnaît comme la garde d'une page ouverte par un jeton
	if(
		$data->e->empty() or
		hash_equals($data->e['token'], $token) === FALSE
	) {
		throw new NotExistsAction();
	}

	$redirectUrl = REQUEST('redirect', '?string');

	$data->redirectUrl = ($redirectUrl !== NULL and \Lime::isSameSite($redirectUrl)) ? $redirectUrl : NULL;

};

new Page($start)
	->get('/paiement/facturation', function($data) {

		$data->e['paymentAmount'] = \payment\DateEnrollmentSaleLib::getAmountDue($data->e['date']['course']['community'], $data->e['price']);
		$data->eCustomer = \payment\DateEnrollmentSaleLib::getBillingCustomer($data->e);

		throw new ViewAction($data);

	})
	->post('/paiement/facturation:doBill', function($data) {

		$fw = new FailWatch();

		$paymentUrl = \payment\DateEnrollmentSaleLib::bill($data->e, $_POST, $data->redirectUrl);

		$fw->validate();

		throw new RedirectAction($paymentUrl);

	});
?>

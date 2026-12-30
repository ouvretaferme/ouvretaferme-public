<?php
/**
 * « Créditer » une cagnotte d'adhérent d'un règlement reçu, le même geste pour le producteur et pour le
 * bureau (`Producer::canCredit()`), depuis l'onglet Règlements, la page Règlements du bureau, la
 * fiche d'une souscription et la fiche d'un adhérent. La cagnotte se lit parmi celles du
 * rattachement (`WalletLib::getForCredit()`) : une fiche d'une autre AMAP rend 404.
 *
 * La réponse recharge l'écran d'où vient le geste : le crédit change le solde, la couverture, le
 * rang de la cagnotte et les compteurs de l'onglet, soit presque tout ce que ces écrans montrent.
 *
 * « Rendre » à un adhérent ce que sa cagnotte garde en trop est au producteur seul, qui tient la caisse
 * (`Producer::canRefund()`), depuis l'onglet Règlements (`WalletLib::refund()`).
 */
// Le producteur crédite sous sa ferme, le bureau sous l'AMAP (`WalletLib::credit()`).
new \amap\ProducerPage()
	->getElement(fn($data) => \amap\ProducerLib::readByElement('amap\\Producer', INPUT('id', '?int')))
	->read('credit', function($data) {

		$data->eCustomer = \amap\WalletLib::getForCredit($data->e, GET('customer', '?int'))->validate();
		$data->eWallet = \amap\WalletLib::prepareCredit($data->e, $data->eCustomer);

		throw new ViewAction($data);

	}, validate: ['canCredit', 'acceptCredit'])
	->write('doCredit', function($data) {

		$eCustomer = \amap\WalletLib::getForCredit($data->e, POST('customer', '?int'))->validate();

		\amap\WalletLib::credit($data->e, $eCustomer, $_POST);

		throw new ReloadAction('amap', 'Producer::credited');

	}, validate: ['canCredit', 'acceptCredit'])
	// « Rendre » ce que l'onglet Règlements range à rendre ou sans contrat, chez le producteur seul (`Producer::canRefund()`).
	->read('refund', function($data) {

		$data->eCustomer = \amap\WalletLib::getForRefund($data->e, GET('customer', '?int'))->validate();

		if($data->eCustomer['returnable'] <= 0.0) {
			throw new FailAction('amap\WalletRefund::amount.empty');
		}

		$data->eWallet = \amap\WalletLib::prepareRefund($data->e, $data->eCustomer);

		throw new ViewAction($data);

	}, validate: ['canRefund', 'acceptRefund'])
	->write('doRefund', function($data) {

		$eCustomer = \amap\WalletLib::getForRefund($data->e, POST('customer', '?int'))->validate();

		\amap\WalletLib::refund($data->e, $eCustomer, $_POST, \amap\WalletUi::getRefundDescription());

		throw new ReloadAction('amap', 'Producer::refunded');

	}, validate: ['canRefund', 'acceptRefund'])
	// « Créditer des cagnottes », les règlements reçus le même jour par le même moyen, sur les seules cagnottes du
	// rattachement (`WalletLib::getForCreditByIds()`) : une fiche d'une autre AMAP rend 404.
	->read('creditCollection', function($data) {

		$data->cCustomer = \amap\WalletLib::getForCreditCollection($data->e);
		$data->eWallet = \amap\WalletLib::prepareCredit($data->e, new \selling\Customer());

		throw new ViewAction($data);

	}, validate: ['canCredit', 'acceptCredit'])
	->write('doCreditCollection', function($data) {

		$cCustomer = \amap\WalletLib::getForCreditByIds($data->e, POST('customer', 'array'));

		$count = \amap\WalletLib::creditCollection($data->e, $cCustomer, POST('amount', 'array'), POST('description', 'array'), POST('method'), POST('paidAt'));

		throw new ReloadAction('amap', 'Producer::creditedCollection', ['count' => $count]);

	}, validate: ['canCredit', 'acceptCredit']);
?>

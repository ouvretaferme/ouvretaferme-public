<?php
/**
 * La même feuille pour ses deux portes. Le bureau la lit dans le menu de son collectif, sous
 * Distributions ; le producteur dans ses ventes, sous AMAP.
 */
new AdaptativeView('get', function($data, DynamicTemplate $t) {

	$t->title = s("Feuille de distribution · {value}", \amap\SheetUi::getDate($data->eDistribution));

	if($t instanceof AmapTemplate) {
		$t->nav = 'amap-distribution';
		$t->subNav = 'distribution';
	} else {
		$t->nav = 'selling';
		$t->subNav = 'amap';
	}

	$ui = new \amap\SheetUi();

	$t->mainTitle = $ui->getHeader($data->eDistribution, $data->eProducer, $data->cProducerServing, level: $t->getTitleLevel(), help: $data->help);

	echo $ui->getCanceled($data->eDistribution, $data->eProducer);
	echo $ui->get($data->eDistribution, $data->cProducer, $data->eProducer, $data->gestures);

});

new HtmlView('getPdf', function($data, PdfTemplate $t) {

	$t->title = \amap\SheetUi::getPdfFilename($data->eDistribution, $data->eProducerSelected, $data->signing);

	if($data->signing) {
		echo new \amap\SheetUi()->getPdfSigning($data->eDistribution, $data->cProducer);
	} else {
		echo new \amap\SheetUi()->getPdf($data->eDistribution, $data->cProducer, $data->eProducer, $data->eProducerSelected);
	}

});

new AdaptativeView('credit', function($data, PanelTemplate $t) {
	return new \amap\WalletUi()->credit($data->eProducerRow, $data->eCustomer, $data->eWallet, \amap\SheetUi::getRowInput($data->eDistribution, $data->eProducerRow, $data->eSubscription, $data->origin === 'producer'));
});

/**
 * Un geste ne réécrit que les cellules qu'il change, jamais un rang : la recherche, le retard déplié et la
 * place dans la page restent à qui sert. L'émargement change les interrupteurs de la personne et les comptes
 * de ses producteurs.
 */
new AdaptativeView('doCollect', function($data, AjaxTemplate $t) {

	$forProducer = ($data->origin === 'producer');

	foreach($data->cSubscriptionPickup as $eSubscription) {

		$t->qs('#'.\amap\SheetUi::getCollectId($eSubscription))->innerHtml(\amap\SheetUi::getCollect($data->eDistribution, $eSubscription, $forProducer, $data->gestures['collect']));

		if($forProducer === FALSE) {
			$t->qs('#'.\amap\SheetUi::getCollectedId($data->ePoint, $eSubscription['eProducer']['id']))->innerHtml(\amap\SheetUi::getCollected($data->ePoint['totals'][$eSubscription['eProducer']['id']]['members']));
		}

	}

	$t->qs('#'.\amap\SheetUi::getCollectAllId($data->cSubscriptionPickup))->innerHtml(\amap\SheetUi::getCollectAll($data->eDistribution, $data->cSubscriptionPickup, $forProducer, $data->gestures['collect']));
	$t->qs('#'.\amap\SheetUi::getCollectedId($data->ePoint))->innerHtml(\amap\SheetUi::getCollected($data->ePoint['members']));

});

/**
 * Un règlement, son annulation ou un crédit change le règlement de tous les rangs de l'adhérent chez ce
 * producteur, qui partagent sa vente ou sa cagnotte. Le crédit arrive d'un panneau, que la réponse referme.
 */
new AdaptativeView('doRows', function($data, AjaxTemplate $t) {

	foreach($data->cSubscriptionChanged as $eSubscription) {
		$t->qs('#'.\amap\SheetUi::getPaymentId($eSubscription))->innerHtml(\amap\SheetUi::getPayment($data->eDistribution, $data->eProducerRow, $eSubscription, $data->origin === 'producer', $data->gestures, $eSubscription->is($data->eSubscription) ? $data->paid : NULL));
	}

	if($data->panel !== NULL) {
		$t->js()->closePanel($data->panel);
	}

	if($data->success !== NULL) {
		$t->js()->success('amap', ...$data->success);
	}

});
?>

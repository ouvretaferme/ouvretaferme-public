<?php

new JsonView('query', function($data, AjaxTemplate $t) {

	$results = [];

	foreach($data->counterparts as $eCounterpart) {

		if($eCounterpart instanceof \selling\Customer) {
			$results[] = \bank\ReconciliationUi::getAutocompleteCustomer($eCounterpart);
		} else {
			$results[] = \bank\ReconciliationUi::getAutocompleteThirdParty($eCounterpart);
		}

	}

	$t->push('results', $results);

});


new AdaptativeView('create', function($data, PanelTemplate $t) {

	return new \bank\ReconciliationUi()->reconciliate(
		$data->eStructure, $data->e, $data->eCustomer, $data->eThirdParty,
		$data->cElement, $data->cElementCreditNote,
		$data->customerAutoDetected, $data->thirdPartyAutoDetected, $data->cPaymentMethod,
		$data->isByAmount, $data->amountMissing, $data->gapMax, $data->paymentMax,
		$data->checked, $data->eMethodFilter, $data->ePaymentPending, $data->isReopened,
		$data->eElementChecked, $data->origin, $data->month,
		$data->cSaleFolded, $data->isSaleFoldOpen
	);

});

new AdaptativeView('doCreate', function($data, AjaxTemplate $t) {

	$t->ajaxRedirect($data->urlNext, purgeLayers: TRUE);
	$t->ajaxReload(purgeLayers: FALSE);
	$t->js()->success($data->package, $data->success);

});

// La case du doute se pose avant le refus, qui se rattache à sa zone (data-wrapper="writingAlert")
new JsonView('doCreateAlert', function($data, AjaxTemplate $t) {

	$t->qs('#reconciliation-create-alert')->innerHtml(new \bank\CashflowUi()->getAllocateAlert($data->writingAlerts));
	$t->js()->errors($data->fw);
	$t->qs('#reconciliation-create-alert')->scrollTo('center');

});

new JsonView('doCreateForPaymentAlert', function($data, AjaxTemplate $t) {

	$t->qs('#reconciliation-create-payment-alert')->innerHtml(new \bank\CashflowUi()->getAllocateAlert($data->writingAlerts));
	$t->js()->errors($data->fw);
	$t->qs('#reconciliation-create-payment-alert')->scrollTo('center');

});

new AdaptativeView('accounted', function($data, PanelTemplate $t) {

	return new \bank\ReconciliationUi()->accounted($data->eStructure, $data->e, $data->cInvoicing, $data->cPaymentMethod);

});

new AdaptativeView('createForPayment', function($data, PanelTemplate $t) {

	return new \bank\ReconciliationUi()->reconciliatePayment($data->eStructure, $data->ePayment, $data->cCashflow, $data->gapMax, $data->origin, $data->month);

});

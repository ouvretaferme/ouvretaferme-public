<?php
new AdaptativeView('reconciliate', function($data, PanelTemplate $t) {

	return new \cash\TransactionUi()->reconciliate($data->e, $data->cPayment, $data->cElement, $data->partial, $data->gapMax, $data->isCashReceipts, $data->ePaymentSelected, $data->origin, $data->groupable, $data->shared, $data->payment, $data->cElementPartial);

});

new AdaptativeView('reconciliateGroup', function($data, PanelTemplate $t) {

	return new \cash\TransactionUi()->reconciliateGroup($data->e, $data->cPayment, $data->cTransaction, $data->ePaymentSelected, $data->group, $data->gapMax, $data->isCashReceipts, $data->origin, $data->eTransactionAlone, $data->eSuggestion);

});

new AdaptativeView('reconciliateTransaction', function($data, PanelTemplate $t) {

	return new \cash\TransactionUi()->reconciliateTransaction($data->e, $data->eSuggestion, $data->cTransaction, $data->gapMax, $data->origin, $data->canReconciliate);

});

new AdaptativeView('reconciliateCashflow', function($data, PanelTemplate $t) {

	return new \cash\TransactionUi()->reconciliateCashflow($data->e, $data->cCashflow, $data->cCashflowTaken, $data->origin);

});

// Comme `ReloadAction`, avec l'erreur à la place du succès : elle se pose après le rechargement, qui la retirerait sinon
new JsonView('doRefresh', function($data, AjaxTemplate $t) {

	$t->js()->errors($data->fw);

	if($data->origin === 'panel') {
		$t->ajaxReloadLayer();
	} else {
		$t->ajaxReload();
	}

});

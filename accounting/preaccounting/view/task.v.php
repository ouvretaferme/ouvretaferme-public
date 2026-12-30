<?php
new AdaptativeView('accounts', function($data, PanelTemplate $t) {
	return new \preaccounting\ImportTaskUi()->getAccounts($data->eStructure, $data->from, $data->type, $data->eRegister, $data->cItem, $data->cCash, $data->count, $data->hasProducts);
});

new AdaptativeView('walletAccounts', function($data, PanelTemplate $t) {
	return new \preaccounting\ImportTaskUi()->getWalletAccounts($data->eStructure, $data->from, $data->eSellingConfiguration, $data->hasMissingConfiguration, $data->propertiesProposed, $data->cWallet);
});

new AdaptativeView('purchases', function($data, PanelTemplate $t) {

	$uiImportTask = new \preaccounting\ImportTaskUi();

	$h = $data->isNature ?
		new \preaccounting\PurchaseUi()->setPanel(TRUE)->getNatureBlocks($data->eStructure, $data->blocks, $data->accountLabels, $data->from) :
		$uiImportTask->getPurchaseItems($data->eStructure, $data->from, $data->cLine, $data->accountLabels);

	return $uiImportTask->getPurchases($data->from, $data->count, $h);

});

new AdaptativeView('payments', function($data, PanelTemplate $t) {
	return new \preaccounting\ImportTaskUi()->getPayments($data->eStructure, $data->from, $data->type, $data->cPayment, $data->cPaymentOther, $data->cRegister);
});

new AdaptativeView('sales', function($data, PanelTemplate $t) {
	return new \preaccounting\ImportTaskUi()->getSales($data->eStructure, $data->from, $data->cSale, $data->registersByMethod);
});

new AdaptativeView('blocked', function($data, PanelTemplate $t) {
	return new \preaccounting\ImportTaskUi()->getOperationsBlocked($data->eStructure, $data->from, $data->cElement);
});

new AdaptativeView('bank', function($data, PanelTemplate $t) {
	return new \preaccounting\ImportTaskUi()->getBank($data->eStructure, $data->from, $data->cCashflow);
});

new JsonView('panelEmpty', function($data, AjaxTemplate $t) {

	$t->ajaxRedirect($data->url, purgeLayers: TRUE);

});
?>

<?php
new AdaptativeView('credit', function($data, PanelTemplate $t) {
	return new \amap\WalletUi()->credit($data->e, $data->eCustomer, $data->eWallet);
});

new AdaptativeView('refund', function($data, PanelTemplate $t) {
	return new \amap\WalletUi()->refund($data->e, $data->eCustomer, $data->eWallet);
});

new AdaptativeView('creditCollection', function($data, PanelTemplate $t) {
	return new \amap\WalletUi()->creditCollection($data->e, $data->cCustomer, $data->eWallet);
});
?>

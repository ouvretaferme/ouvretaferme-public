<?php
new AdaptativeView('qr', function($data, PanelTemplate $t) {

	return new \learning\DateSignatureUi()->getQr($data->e, $data->eCommunity, $data->slotKey, $data->qr);

});

new AdaptativeView('close', function($data, PanelTemplate $t) {

	return new \learning\DateSignatureUi()->getClose($data->e, $data->e['cDateEnrollmentSigning'], $data->supervisorName);

});

new AdaptativeView('device', function($data, PanelTemplate $t) {

	return new \learning\DateSignatureUi()->getDevice($data->e, $data->slot, $data->slotKey);

});
?>

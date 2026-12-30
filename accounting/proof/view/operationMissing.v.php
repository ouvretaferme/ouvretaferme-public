<?php
new AdaptativeView('create', function($data, PanelTemplate $t) {

	return new \proof\OperationMissingUi()->update($data->e, $data->hasVat);

});

new AdaptativeView('update', function($data, PanelTemplate $t) {

	return new \proof\OperationMissingUi()->update($data->e, $data->hasVat);

});
?>

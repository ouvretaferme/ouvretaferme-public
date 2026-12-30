<?php
new AdaptativeView('sale', function($data, PanelTemplate $t) {

	return new \cash\TodoUi()->getSalePanel($data->e, $data->eSuggestion);

});

new AdaptativeView('cashflow', function($data, PanelTemplate $t) {

	return new \cash\TodoUi()->getCashflowPanel($data->e, $data->eCashflow);

});

/**
 * La pastille vient avant le rechargement : elle est un enfant de `body`, qu'un rechargement ajax ne
 * remplace pas, et laisse le temps de défaire l'écart. Parti d'un panneau, l'écart ne recharge que lui ; parti
 * d'une fenêtre de la file, il la referme et rouvre le panneau du cahier.
 */
new JsonView('doIgnore', function($data, AjaxTemplate $t) {

	$t->js()->toast('cash', 'Cash::ignored', undo: \cash\CashUi::getIgnoreUndo($data->source, $data->reference));

	if(\Route::getRequestedOrigin() === 'panel') {
		$t->ajaxReloadLayer();
	} else if($data->eRegister->notEmpty()) {
		$t->ajaxRedirect(\structure\StructureUi::urlCash($data->eRegister).'&panel=todo', purgeLayers: TRUE);
	} else {
		$t->ajaxReload();
	}

});
?>

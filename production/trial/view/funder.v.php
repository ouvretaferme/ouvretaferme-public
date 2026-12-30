<?php
// La ligne neuve prend place en bas de la liste, avec son appareil photo, et la ligne d'ajout se vide pour le suivant.
new JsonView('doCreate', function($data, AjaxTemplate $t) {

	$t->qs('#trial-form .trial-table-funders')->insertAdjacentHtml('beforeend', new \trial\FunderUi()->getRow(new \util\FormUi(), $data->e));
	$t->qs('#trial-funder-new')->value('');
	$t->js()->eval('TrialFunderForm.refresh(qs("#trial-form .trial-funders"))');

});
?>

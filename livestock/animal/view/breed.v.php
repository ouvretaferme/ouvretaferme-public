<?php
new AdaptativeView('index', function($data, PanelTemplate $t) {
	return new \animal\BreedUi()->display($data->e, $data->eSpecies, $data->cBreed);
});

new JsonView('doCreate', function($data, AjaxTemplate $t) {

	$t->js()->success('animal', 'Breed::created');
	$t->ajaxReloadLayer();

});

new AdaptativeView('update', function($data, PanelTemplate $t) {
	return new \animal\BreedUi()->update($data->e);
});

new JsonView('doUpdate', function($data, AjaxTemplate $t) {

	$t->js()->moveHistory(-1);
	$t->js()->success('animal', 'Breed::updated');

});

new JsonView('doDelete', function($data, AjaxTemplate $t) {

	$t->js()->success('animal', 'Breed::deleted');
	$t->ajaxReloadLayer();

});
?>

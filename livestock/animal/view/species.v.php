<?php
new AdaptativeView('manage', function($data, StructureTemplate $t) {

	$t->nav = 'feature';
	$t->subNav = 'settings-production';

	$t->title = s("Les espèces et races de {value}", $data->eStructure['name']);
	$t->canonical = \animal\SpeciesUi::urlManage($data->eStructure);

	$create = '';

	if($data->eStructure->canManage()) {
		$create = \main\DesignUi::getCreateButton('/animal/species:create?structure='.$data->eStructure['id'], s("Nouvelle espèce"));
	}

	$t->mainTitle = \main\DesignUi::getPageHeader(
		s("Espèces et races"),
		back: \structure\StructureUi::urlSettingsProduction($data->eStructure),
		create: $create
	);

	echo new \animal\SpeciesUi()->getTabs($data->eStructure, $data->species, $data->status);
	echo new \animal\SpeciesUi()->getManage($data->eStructure, $data->cSpecies);

});

new AdaptativeView('create', function($data, PanelTemplate $t) {
	return new \animal\SpeciesUi()->create($data->e);
});

new JsonView('doCreate', function($data, AjaxTemplate $t) {

	$t->js()->moveHistory(-1);
	$t->js()->success('animal', 'Species::created');

});

new AdaptativeView('update', function($data, PanelTemplate $t) {
	return new \animal\SpeciesUi()->update($data->e);
});

new JsonView('doUpdate', function($data, AjaxTemplate $t) {

	$t->js()->moveHistory(-1);
	$t->js()->success('animal', 'Species::updated');

});

new JsonView('doUpdateStatus', function($data, AjaxTemplate $t) {

	$t->js()->success('animal', 'Species::updated'.ucfirst($data->e['status']));
	$t->qs('#animal-species-switch-'.$data->e['id'])->toggleSwitch('post-status', [\animal\Species::ACTIVE, \animal\Species::INACTIVE]);

});

new JsonView('doDelete', function($data, AjaxTemplate $t) {

	$t->js()->success('animal', 'Species::deleted');
	$t->ajaxReloadLayer();

});
?>

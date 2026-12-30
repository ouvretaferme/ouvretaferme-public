<?php
new AdaptativeView('/ferme/{structure}/outil/{id@int}', function($data, PanelTemplate $t) {
	return new \work\ToolUi()->display($data->eStructure, $data->eTool);
});

new JsonView('query', function($data, AjaxTemplate $t) {

	$results = $data->cTool->makeArray(fn($eTool) => $data->uses ?
		\work\ToolUi::getUseAutocomplete($eTool, proposed: TRUE) :
		\work\ToolUi::getAutocomplete($eTool));

	// La ligne de création des produits, sous la valeur que lit le formulaire d'une série : son champ prend plusieurs
	// matériels, où un second « new » ne s'ajouterait pas (\work\Tool::getCreateReference())
	if($data->create) {
		$results[] = ['value' => \work\Tool::getCreateReference($data->query)] + \work\ToolUi::getProductCreateAutocomplete($data->query);
	}

	if($data->createPanel) {
		$results[] = \work\ToolUi::getAutocompleteCreate($data->eStructure, $data->autocomplete, $data->eAction);
	}

	$t->push('results', $results);

});

new JsonView('queryProduct', function($data, AjaxTemplate $t) {

	$results = [];

	if($data->cTool->notEmpty()) {

		$results[] = \work\ToolUi::getAutocompleteTitle(s("Mes produits"));

		foreach($data->cTool as $eTool) {
			$withdrawn = ($eTool['routineName'] === 'phyto') ? \work\RoutineUi::getPhytoWithdrawn($eTool['routineValue']['amm'], $eTool['ePhyto']) : NULL;
			$results[] = \work\ToolUi::getProductAutocomplete($eTool, $withdrawn);
		}

	}

	if($data->cPhyto->notEmpty()) {

		$results[] = \work\ToolUi::getAutocompleteTitle(s("Catalogue E-Phy"));

		foreach($data->cPhyto as $ePhyto) {
			$results[] = \work\ToolUi::getCatalogAutocomplete($ePhyto);
		}

		if($data->others > 0) {
			$results[] = \work\ToolUi::getAutocompleteOthers($data->others);
		}

	}

	if($data->create) {
		$results[] = \work\ToolUi::getProductCreateAutocomplete($data->query);
	}

	$t->push('results', $results);

});

new JsonView('queryPhyto', function($data, AjaxTemplate $t) {

	$results = $data->cPhyto->makeArray(fn($ePhyto) => \work\RoutineUi::getPhytoAutocomplete($ePhyto));

	if($data->query !== '') {
		$results[] = \work\RoutineUi::getPhytoManualAutocomplete($data->query);
	}

	$t->push('results', $results);

});

new JsonView('getPhytoField', function($data, AjaxTemplate $t) {

	$t->push('field', new \work\RoutineUi()->getFieldPhyto(new \util\FormUi(), $data->eTool));

});

new AdaptativeView(['manage', '/ferme/{structure}/outils/traitement/produits'], function($data, StructureTemplate $t) {

	$t->title = ($data->routineName ? \work\RoutineUi::getProperty($data->routineName, 'pageTitle')($data->eStructure) : s("Le matériel de {value}", $data->eStructure['name']));
	// Les produits de traitement se rangent avec le registre qu'ils remplissent (demande du 18/12/2026), le reste du
	// matériel dans les paramètres de la production.
	if($data->routineName === 'phyto') {
		$t->nav = 'farm';
		$t->subNav = 'treatment';
	} else {
		$t->nav = 'feature';
		$t->subNav = 'settings-production';
	}

	$t->mainTitle = new \work\ToolUi()->getManageTitle($data->eStructure, $data->routineName, $data->tools, $data->cTool, $data->search);

	if($data->routineName === 'phyto') {
		echo \toolbox\TreatmentUi::getTabs($data->eStructure, 'products');
	}

	$manage = new \work\ToolUi()->getManage($data->eStructure, $data->routineName, $data->tools, $data->cTool, $data->eToolNew, $data->cActionUsed, $data->search);

	// Le catalogue E-Phy suit les produits de la structure, dans la même pile (demande du 19/12/2026).
	if($data->routineName === 'phyto') {
		echo '<div class="util-stack">';
			echo '<div>'.$manage.'</div>';
			echo new \toolbox\CatalogUi()->get($data->eStructure, $data->filters, $data->products, $data->page, titled: TRUE);
		echo '</div>';
	} else {
		echo $manage;
	}

});

new AdaptativeView('create', function($data, PanelTemplate $t) {
	return new \work\ToolUi()->create($data->e, $data->autocomplete, $data->routines);
});

new JsonView('doCreate', function($data, AjaxTemplate $t) {

	// Le bloc qui portait le champ a disparu si la page a été rechargée pendant la création : le matériel est créé et le
	// panneau refermé, il n'y a plus de champ où le poser
	if($data->autocomplete !== NULL) {

		$t->js()->success('work', 'Tool::created');
		$t->js()->closePanel('#panel-tool-create');
		$t->js()->eval('{ const input = document.getElementById('.json_encode($data->autocomplete).')?.querySelector(\'input[data-autocomplete-field]\'); if(input) { AutocompleteField.apply(input, '.json_encode(\work\ToolUi::getAutocomplete($data->e)).'); } }');

		return;

	}

	// Un produit phytosanitaire se referme sur l'onglet Produits rechargé, qui le liste avec ceux de la structure : son
	// panneau ne recharge rien à la fermeture (ToolUi::create()), et pour un produit E-Phy ajouté depuis sa fiche du
	// catalogue, le retour arrière rouvrirait la fiche d'avant l'ajout.
	if(Route::getRequestedOrigin() === 'panel' and $data->e['routineName'] === 'phyto') {
		$t->ajaxReload();
	} else if(Route::getRequestedOrigin() === 'panel') {
		$t->js()->moveHistory(-1);
	} else {
		$t->ajaxReloadLayer();
	}

	$t->js()->success('work', 'Tool::created');

});

new AdaptativeView('update', function($data, PanelTemplate $t) {

	return new \work\ToolUi()->update($data->e, $data->routines);

});

new JsonView('doUpdate', function($data, AjaxTemplate $t) {

	$t->js()->moveHistory(-1);

});

new JsonView('doRefusePhyto', function($data, AjaxTemplate $t) {

	$t->qs('#treatment-reprise')->remove();

});

new JsonView('doDelete', function($data, AjaxTemplate $t) {

	$t->js()->success('work', 'Tool::deleted');
	$t->ajaxReloadLayer();

});

new AdaptativeView('getRoutinesField', function($data, AjaxTemplate $t) {

	if($data->routines === []) {
		$t->push('field', '');
	} else {
		$t->push('field', new \work\RoutineUi()->getFields(array_keys($data->routines), $data->eTool));
	}


});
?>

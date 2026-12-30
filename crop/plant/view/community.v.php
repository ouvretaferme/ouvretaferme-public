<?php
new AdaptativeView('/ferme/{id}/bibliotheque/variete/{reference@int}', function($data, PanelTemplate $t) {

	if($data->locked) {
		return new \plant\CommunityUi()->getVarietyPanelLocked($data->eStructure, $data->ePlantVariety, $data->ePlant, $data->filters);
	}

	return new \plant\CommunityUi()->getVarietyPanel($data->eStructure, $data->ePlantVariety, $data->ePlant, $data->sheet, $data->rating, $data->filters);

});

new AdaptativeView('/ferme/{id}/bibliotheque', function($data, StructureTemplate $t) {

	$t->nav = 'cultivation';
	$t->subNav = 'library';

	$t->title = s("Bibliothèque de cultures");

	$t->mainTitle = \main\DesignUi::getPageHeader(
		$t->title,
		settings: \plant\CommunityUi::getSettingsButton($data->eStructure)
	);

	echo \plant\CommunityUi::getLibraryViews($data->eStructure, 'library');

	echo new \plant\CommunityHomeUi()->getStart($data->plants, $data->structures);

	echo new \plant\CommunityHomeUi()->get($data->eStructure, $data->home, $data->filters, $data->search);

});

new AdaptativeView('/ferme/{id}/bibliotheque/{plant}', function($data, StructureTemplate $t) {

	$t->nav = 'cultivation';
	$t->subNav = 'library';

	$t->title = $data->ePlant['name'];

	$ui = new \plant\CommunityUi();

	$t->mainTitle = \main\DesignUi::getPageHeader(
		encode($t->title),
		logo: \plant\PlantUi::getVignette($data->ePlant, size: '3rem'),
		back: \plant\CommunityMonthUi::urlBack($data->eStructure, $data->filters),
		settings: \plant\CommunityUi::getSettingsButton($data->eStructure)
	);

	if($data->locked) {
		echo $ui->getCropPlanLocked($data->eStructure, $data->filters);
		return;
	}

	echo $ui->getCropPlan(
		$data->eStructure,
		$data->ePlant,
		$data->cropPlan,
		$data->filters
	);

});

new AdaptativeView('settings', function($data, PanelTemplate $t) {

	return new \plant\CommunityUi()->updateSettings($data->eStructure, $data->eMember);

});

new JsonView('/ferme/{id}/bibliotheque/mois/{month@int}', function($data, AjaxTemplate $t) {

	$t->qs('#community-month')->outerHtml(new \plant\CommunityMonthUi()->get($data->eStructure, $data->plan, $data->seasonCreate));

});

new AdaptativeView(['/groupe/{id}/bibliotheque', '/groupe/{id}/bibliotheque/{plant}'], function($data, CommunityCommonTemplate $t) {

	$t->tab = 'production';
	$t->title = s("Maraichage");

	$class = \structure\StructureUi::getClass($data->eStructure);

	$filters = ($data->library === NULL) ? ['reseau' => $data->population['network'] ? 1 : NULL, 'section' => $data->eSection->empty() ? NULL : $data->eSection['id'], 'departement' => NULL] : $data->library['filters'];

	// La portée se choisit dans le champ Périmètre des filtres, et la barre du bandeau tombe sur cet onglet (décidé le 2026-12-17).
	$data->scopeLine = '';
	$scope = \plant\CommunityUi::getNetworkScope($data->eStructure, $data->cSection, $data->cSectionClosed, $data->eSection, $data->population, $filters);

	if($data->ePlant->notEmpty()) {

		$t->title = $data->ePlant['name'];
		$t->mainTitle = \main\DesignUi::getPageHeader(
			encode($t->title),
			logo: \plant\PlantUi::getVignette($data->ePlant, size: '3rem'),
			back: \plant\CommunityUi::urlHome($data->eStructure, $filters),
			backLabel: s("Bibliothèque")
		);

	} else {

		$t->mainTitle = \main\DesignUi::getPageHeader($t->title);
		$t->mainTabs = new $class()->getProductionTabs($data->eStructure, 'library', $data->eSection);

	}

	// Le champ reste au-dessus du vide : c'est lui qui quitte un sous-groupe ou un département sans ferme à lire.
	if($data->library === NULL) {
		echo \main\DesignUi::getGesturesBar($scope);
		echo \main\DesignUi::getBlockEmpty(
			s("Aucune ferme à lire"),
			($data->population['structuresSharing'] === 0) ?
				s("Aucune ferme de cette sélection ne partage sa production avec l'équipe du réseau.") :
				p(
					"La ferme de cette sélection qui partage sa production avec l'équipe du réseau n'a aucune culture dans la bibliothèque.",
					"Les fermes de cette sélection qui partagent leur production avec l'équipe du réseau n'ont aucune culture dans la bibliothèque.",
					$data->population['structuresSharing']
				),
			buttons: ($data->population['structuresSharing'] === 0) ? \network\ProducerUi::getProductionInviteButton($data->eStructure, $data->cStructure->count()) : ''
		);
		return;
	}

	if($data->ePlant->empty()) {
		echo new \plant\CommunityHomeUi()->get($data->eStructure, $data->library['home'], $data->library['filters'], $data->library['search'], $scope);
	} else {
		echo new \plant\CommunityUi()->getCropPlan($data->eStructure, $data->ePlant, $data->library['cropPlan'], $data->library['filters'], $data->library['series'], $scope);
	}

});

new AdaptativeView('/groupe/{id}/bibliotheque/variete/{reference@int}', function($data, PanelTemplate $t) {

	return new \plant\CommunityUi()->getVarietyPanel($data->eStructure, $data->ePlantVariety, $data->ePlant, $data->sheet, $data->rating, $data->filters);

});

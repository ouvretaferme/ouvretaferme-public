<?php
new AdaptativeView('/ferme/{id}/contacts', function($data, DynamicTemplate $t) {

	$t->title = s("Contacts de {value}", $data->eStructure['name']);
	$t->canonical = \structure\StructureUi::urlCommunicationsMailing($data->eStructure);

	if($t instanceof StructureTemplate) {
		$t->nav = 'communications';
		$t->subNav = 'mailing';
	} else if($t instanceof AmapTemplate) {
		$t->nav = 'amap-mailing';
		$t->subNav = NULL;
	}

	if($t instanceof StructureTemplate) {
		$t->subNavTarget = $t->canonical;
	}

	$uiContact = new \mail\ContactUi();

	// Sans contact et sans recherche, le bloc vide porte « Nouveaux contacts » (ContactUi::getList()) : la tête ne le double pas
	$create = ($data->nContact > 0 or $data->search->empty(['source', 'cShop']) === FALSE);

	$tools = '';
	$search = '';

	if($t->hasGesturesBar() === FALSE) {
		$tools = \mail\HeaderUi::getSearchToggle();
	} else if($create) {

		if($data->cContact->notEmpty()) {
			$tools = $uiContact->getExportLink($data->eStructure, $data->search, inBar: TRUE);
		}

		$search = $uiContact->getOmnibox($data->eStructure, $data->search, $data->nContact);

	}

	$t->mainTitle = \mail\HeaderUi::getMailing($data->eStructure, level: $t->getTitleLevel(), create: $create, tools: $tools, search: $search);

	$tabs = \mail\HeaderUi::getMailingTabs($data->eStructure, $data->counts, \structure\Member::CONTACT);

	// Le gabarit d'un collectif porte les onglets dans sa bande, celui d'une ferme dans l'écran.
	if($t instanceof GroupTemplate) {
		$t->mainTabs = $tabs;
	} else {
		echo \main\DesignUi::getPageTabs($tabs, panels: $t->pullGesturesBar());
	}

	if($t->hasGesturesBar() === FALSE) {
		echo $uiContact->getSearch($data->eStructure, $data->search);
	}

	echo $uiContact->getList($data->eStructure, $data->cContact, $data->nContact, $data->page, $data->search, withExport: $t->hasGesturesBar() === FALSE);

});
?>

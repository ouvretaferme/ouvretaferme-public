<?php
new AdaptativeView('/ferme/{id}/chercher', function($data, PanelTemplate $t) {

	return new \search\SearchUi()->getPanel($data->eStructure, $data->query, $data->received, $data->cLesson, $data->cFaq, $data->excerpts, $data->all, $data->hasFaq);

});

// L'adresse rechargée : la même liste sous le menu de la ferme, le champ du pied rempli du texte cherché.
new AdaptativeView('page', function($data, StructureTemplate $t) {

	$t->title = s("Chercher une page");
	$t->searchQuery = $data->query;
	$t->mainTitle = \main\DesignUi::getPageHeader(s("Chercher une page"), back: $data->eStructure->getAccessUrl());

	echo new \search\SearchUi()->getBody($data->eStructure, $data->query, $data->received, $data->cLesson, $data->cFaq, $data->excerpts, $data->all, $data->hasFaq);

});

// Chaque lettre après la première remplace la liste, et l'adresse suit le texte : un rechargement le retrouve.
// « Voir les N autres » la remplace aussi, par la liste entière du même texte.
new JsonView('query', function($data, AjaxTemplate $t) {

	$t->qs('#'.\search\SearchUi::getResultsId())->innerHtml(new \search\SearchUi()->getList($data->eStructure, $data->query, $data->received, $data->cLesson, $data->cFaq, $data->excerpts, $data->all, $data->hasFaq));
	$t->js()->replaceHistory(\search\SearchUi::url($data->eStructure).'?q='.urlencode($data->query));

});
?>

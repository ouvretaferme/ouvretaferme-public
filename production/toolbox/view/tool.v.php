<?php
new AdaptativeView('/ferme/{id}/outils', function($data, StructureTemplate $t) {

	$t->nav = 'farm';
	$t->subNav = 'toolbox';

	$t->title = s("Boite à outils");

	$t->mainTitle = \main\DesignUi::getPageHeader(s("Boite à outils"));

	echo new \toolbox\ToolUi()->getList($data->eStructure, $data->toolsFavorite, $data->cGauge, $data->cCompositionFormula, $data->maintenances, $data->waters);

});
?>

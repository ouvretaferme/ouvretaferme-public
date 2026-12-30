<?php
new AdaptativeView('importCultivations', function($data, StructureTemplate $t) {

	$t->title = s("Importer un plan de culture");
	$t->nav = 'feature';
	$t->subNav = 'settings-production';

	if(get_exists('created')) {

		echo '<div class="util-block-success">';
			echo '<p>'.s("Les séries de votre fichier CSV sont ajoutées à votre plan de culture.").'</p>';
			echo '<a href="'.\structure\StructureUi::urlCultivationSeries($data->eStructure).'" class="btn btn-transparent">'.s("Voir le plan de culture").'</a>';
		echo '</div>';

	}

	$t->mainTitle = \main\DesignUi::getPageHeader(
		s("Importer un plan de culture"),
		back: \structure\StructureUi::urlDataImport($data->eStructure)
	);
	
	echo '<div class="util-block-info">';
		echo '<p>'.s("Le fichier CSV suit l'un de ces deux formats :").'</p>';
		echo '<ul>';
			echo '<li>'.s("le format {siteName}").'</li>';
			echo '<li>'.s("le format Brinjel / Qrop").'</li>';
		echo '</ul>';
		echo '<p>'.s("Un convertisseur transforme aussi un export d'Elzeard en fichier au format {siteName}.").'</p>';
		echo \learning\HelpUi::getButtonLabel(\learning\HelpUi::url('ie-series'), s("Lire l'aide sur le format"));
	echo '</div>';

	echo new \main\CsvUi()->getImportButton($data->eStructure, '/series/csv:doImportCultivations');

});

new AdaptativeView('importFile', function($data, StructureTemplate $t) {

	$t->title = s("Importer un plan de culture");
	$t->nav = 'feature';
	$t->subNav = 'settings-production';

	$t->mainTitle = \main\DesignUi::getPageHeader(
		p("Votre fichier CSV contient {value} série", "Votre fichier CSV contient {value} séries", count($data->data['import'])),
		back: \structure\StructureUi::urlDataImport($data->eStructure),
		tools: '<a data-ajax="/series/csv:doResetCultivations" post-id="'.$data->eStructure['id'].'" class="btn btn-outline-secondary">'.\main\DesignUi::getGestureLabel('upload', s("Téléverser un autre fichier")).'</a>'
	);
	
	echo new \series\CsvUi()->getImportFile($data->eStructure, $data->data, $data->cAction);

});
?>

<?php
new AdaptativeView('index', function($data, StructureTemplate $t) {

	$t->nav = 'accounting';
	$t->subNav = 'assets';

	$t->title = s("Importer des immobilisations {value}", $data->eStructure['name']);
	$t->canonical = \structure\StructureUi::urlConnected('/asset/csv', $data->eStructure);

	$t->mainTitle = \main\DesignUi::getPageHeader(
		s("Importer mes immobilisations"),
		back: \structure\StructureUi::urlAssets($data->eStructure)
	);

	echo new \company\AccountingHelpUi()->getBanner($data->eStructure, $data->eAccountingHelp);

	if(get_exists('created')) {

		echo '<div class="util-block-success">';
			echo '<p>'.s("Les immobilisations contenues dans votre fichier CSV ont bien été ajoutées à votre structure !").'</p>';
			echo '<a href="'.\structure\StructureUi::urlAssets($data->eStructure).'" class="btn btn-transparent">'.s("Voir toutes mes immobilisations").'</a>';
		echo '</div>';

	}

	echo '<div class="util-block-info">';
		echo '<p>'.s("Préparez un fichier CSV avec une immobilisation par ligne, d'après l'exemple à télécharger dans l'aide.").'</p>';
		echo \learning\HelpUi::getButtonLabel(\learning\HelpUi::url('immo-importer'), s("Lire l'aide sur le format"));
	echo '</div>';

	echo new \main\CsvUi()->getImportButton($data->eStructure, \structure\StructureUi::urlConnected('/asset/csv:doImportAssets', $data->eStructure));

});

new AdaptativeView('importFile', function($data, StructureTemplate $t) {

	$t->title = s("Importer mes immobilisations");

	$t->nav = 'accounting';
	$t->subNav = 'assets';

	$t->mainTitle = \main\DesignUi::getPageHeader(
		(count($data->data['import']) === 0)
			? s("Aucune immobilisation n'a été trouvée")
			: p("Votre fichier CSV contient {value} immobilisation", "Votre fichier CSV contient {value} immobilisations", count($data->data['import'])),
		back: \structure\StructureUi::urlAssets($data->eStructure),
		tools: '<a data-ajax="'.\structure\StructureUi::urlConnected('/asset/csv:doResetAssets', $data->eStructure).'" class="btn btn-outline-secondary">'.\main\DesignUi::getGestureLabel('upload', s("Téléverser un autre fichier")).'</a>'
	);

	echo new \asset\CsvUi()->getImportFile($data->eStructure, $data->data, isRefused: get_exists('refused'));

});

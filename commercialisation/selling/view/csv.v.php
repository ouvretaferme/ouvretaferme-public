<?php
new AdaptativeView('importCustomers', function($data, DynamicTemplate $t) {

	if($data->eStructure->isAmap()) {
		$t->title = s("Importer des adhérents");
	} else {
		$t->title = s("Importer des clients");
	}

	if($t instanceof AmapTemplate) {
		$t->nav = 'amap-customer';
		$t->subNav = NULL;
	}

	if($t instanceof StructureTemplate) {
		$t->nav = 'feature';
		$t->subNav = 'settings-commercialisation';
	}

	if(get_exists('created')) {

		echo '<div class="util-block-success">';
			if($data->eStructure->isAmap()) {
				echo '<p>'.s("Les adhérents de votre fichier sont ajoutés à l'AMAP.").'</p>';
				echo '<a href="'.\structure\StructureUi::urlAmapCustomers($data->eStructure).'" class="btn btn-transparent">'.s("Voir les adhérents").'</a>';
			} else {
				echo '<p>'.s("Les clients de votre fichier sont ajoutés.").'</p>';
				echo '<a href="'.\structure\StructureUi::urlSellingCustomers($data->eStructure).'" class="btn btn-transparent">'.s("Voir mes clients").'</a>';
			}
		echo '</div>';

	}

	$t->mainTitle = \main\DesignUi::getPageHeader(
		$t->title,
		back: $data->eStructure->isAmap() ?
			\structure\StructureUi::urlAmapCustomers($data->eStructure) :
			\structure\StructureUi::urlDataImport($data->eStructure),
		backLabel: $data->eStructure->isAmap() ? s("Adhérents") : '',
		level: $t->getTitleLevel()
	);
	
	if($data->eStructure['hasCustomersDoc']) {

		echo '<div class="util-block-info">';
			echo '<p>'.($data->eStructure->isAmap() ?
				s("Le fichier CSV doit suivre le format décrit dans la documentation.") :
				s("Vous pouvez importer sur {siteName} vos clients au format CSV.<br/>Le fichier que vous importez doit respecter un format qui est décrit dans la documentation.")
			).'</p>';
			$url = \selling\CsvUi::getCustomersDocUrl($data->eStructure);
			echo \learning\HelpUi::getButtonLabel($url, s("Lire l'aide sur le format"));
		echo '</div>';

	}

	echo new \main\CsvUi()->getImportButton($data->eStructure, '/selling/csv:doImportCustomers');

});

new AdaptativeView('importCustomerFile', function($data, DynamicTemplate $t) {

	if($data->eStructure->isAmap()) {
		$t->title = s("Importer des adhérents");
	} else {
		$t->title = s("Importer des clients");
	}

	if($t instanceof AmapTemplate) {
		$t->nav = 'amap-customer';
		$t->subNav = NULL;
	}

	if($t instanceof StructureTemplate) {
		$t->nav = 'feature';
		$t->subNav = 'settings-commercialisation';
	}

	$t->mainTitle = \main\DesignUi::getPageHeader(
		$data->eStructure->isAmap() ?
			$t->title :
			p("Votre fichier CSV contient {value} client", "Votre fichier CSV contient {value} clients", count($data->data['import'])),
		back: $data->eStructure->isAmap() ?
			\structure\StructureUi::urlAmapCustomers($data->eStructure) :
			\structure\StructureUi::urlDataImport($data->eStructure),
		tools: '<a data-ajax="/selling/csv:doResetCustomers" post-id="'.$data->eStructure['id'].'" class="btn btn-outline-secondary">'.\main\DesignUi::getGestureLabel('upload', s("Téléverser un autre fichier")).'</a>',
		backLabel: $data->eStructure->isAmap() ? s("Adhérents") : ''
	);
	
	echo new \selling\CsvUi()->getCustomers($data->eStructure, $data->data);

});

new AdaptativeView('importPrices', function($data, StructureTemplate $t) {

	$t->title = s("Importer des prix");
	$t->nav = 'feature';
	$t->subNav = 'settings-commercialisation';

	if(get_exists('created')) {

		echo '<div class="util-block-success">';
			echo '<p>'.s("Les prix contenus dans votre fichier CSV ont bien été appliqués !").'</p>';
		echo '</div>';

	}

	$t->mainTitle = \main\DesignUi::getPageHeader(
		s("Importer des prix"),
		back: \structure\StructureUi::urlDataImport($data->eStructure)
	);
	
	echo '<div class="util-block-info">';
		echo '<p>'.s("Vous pouvez importer sur {siteName} vos prix au format CSV.<br/>Le fichier que vous importez doit respecter un format qui est décrit dans la documentation.").'</p>';
		echo \learning\HelpUi::getButtonLabel(\learning\HelpUi::url('ie-prix'), s("Lire l'aide sur le format"));
	echo '</div>';

	echo new \main\CsvUi()->getImportButton($data->eStructure, '/selling/csv:doImportPrices');

});

new AdaptativeView('importPriceFile', function($data, StructureTemplate $t) {

	$t->title = s("Importer des prix");
	$t->nav = 'feature';
	$t->subNav = 'settings-commercialisation';

	$t->mainTitle = \main\DesignUi::getPageHeader(
		p("Votre fichier CSV contient {value} prix", "Votre fichier CSV contient {value} prix", count($data->data['import'])),
		back: \structure\StructureUi::urlDataImport($data->eStructure),
		tools: '<a data-ajax="/selling/csv:doResetPrices" post-id="'.$data->eStructure['id'].'" class="btn btn-outline-secondary">'.\main\DesignUi::getGestureLabel('upload', s("Téléverser un autre fichier")).'</a>'
	);
	
	echo new \selling\CsvUi()->getPrices($data->eStructure, $data->data);

});
?>

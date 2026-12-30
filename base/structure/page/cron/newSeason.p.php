<?php
/**
 * Le changement d'année : la dernière saison de chaque structure avance d'un an. Le réglage vit dans la
 * base de chaque structure, que le parcours ouvre l'une après l'autre, fermées et décor des tests
 * compris : une structure qui rouvre retrouve la saison de tout le monde.
 */
new Page()
	->cron('index', function($data) {

		// Les bases qui portent le réglage, lues sur le serveur : une structure déclarée sans base arrêterait sinon le
		// changement d'année de toutes celles qui la suivent
		$structuresWithDatabase = array_keys(\structure\StructureLib::getDatabasesWithTable(\map\Configuration::model()->getTable()));

		$cStructure = \structure\Structure::model()
			->select('id')
			->whereId('IN', $structuresWithDatabase)
			->sort('id')
			->getCollection();

		// Une structure en échec ne prive pas les suivantes de leur saison : la passe ne tourne qu'une fois l'an
		foreach($cStructure as $eStructure) {
			\structure\StructureLib::runInPass($eStructure, 'structure/cron/newSeason', fn() => \map\ConfigurationLib::createNextSeason(), migrate: FALSE);
		}

	}, interval: '0 0 1 10 *');
?>

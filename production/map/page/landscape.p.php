<?php
new Page()
	// Lit à l'IGN le paysage des structures de MapSetting::LANDSCAPE_DEV_STRUCTURES, en dev seulement : la base de dev ne reçoit
	// aucune tuile de la production, et le cron n'y appelle jamais l'IGN.
	//
	//   php framework/lime.php -e dev map/landscape transport=ign
	//
	// transport=ign nomme l'appel au service, qui ne part jamais sans lui. Une structure dont les tuiles sont déjà lues n'en
	// redemande aucune.
	//
	// Hors de page/configure/, que /push lie à une migration : ce script n'écrit que des tuiles que le cron de production remplit
	// aussi, et se rejoue à volonté.
	->cli('index', function($data) {

		if(LIME_ENV !== ENV_DEV) {
			throw new Exception('map/landscape reads the IGN for dev databases only');
		}

		if(GET('transport') !== 'ign') {
			echo "A JOUER : transport=ign\n";
			return;
		}

		map\MapSetting::$landscapeTransport = fn(string $url, array $arguments): ?string => map\LandscapeLib::call($url, $arguments);

		foreach(map\MapSetting::LANDSCAPE_DEV_STRUCTURES as $structureId) {

			$eStructure = structure\StructureLib::getById($structureId);

			if($eStructure->empty()) {
				echo 'structure='.$structureId." absente\n";
				continue;
			}

			structure\StructureLib::connectDatabase($eStructure);

			$layersAbsent = [];
			$calls = map\LandscapeLib::synchronize($eStructure, map\MapSetting::LANDSCAPE_CALLS_MAX, $layersAbsent);

			$tiles = map\Landscape::model()
				->whereStructure($eStructure)
				->whereFeatures('!=', NULL)
				->count();

			echo 'structure='.$structureId.' appels='.$calls.' tuiles='.$tiles.'/'.count(map\LandscapeLib::getTiles($eStructure)).($layersAbsent === [] ? '' : ' sans='.implode(',', array_keys($layersAbsent)))."\n";

		}

	});
?>

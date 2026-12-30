<?php
/**
 * Le paysage des structures qui ont tracé des zones (LandscapeLib::getStructures()), lu à l'IGN par tuiles et par couches
 * (LandscapeLib::synchronize()), en série et MapSetting::LANDSCAPE_CALLS_MAX appels au plus par passage : ce qui reste attend le
 * passage suivant. Une couche que le service ne connait plus se dit une fois par passage, quel que soit le nombre de tuiles lues
 * sans elle, et les tuiles en échec par leur nombre. MapSetting::LANDSCAPE_FAILURES_MAX échecs à la suite disent un service muet :
 * les structures suivantes attendent aussi le passage suivant.
 */
new Page()
	->cron('index', function($data) {

		$calls = map\MapSetting::LANDSCAPE_CALLS_MAX;
		$layersAbsent = [];
		$failed = 0;
		$failedInRow = 0;

		foreach(map\LandscapeLib::getStructures() as $structureId) {

			if($calls < count(map\MapSetting::LANDSCAPE_LAYERS) or $failedInRow >= map\MapSetting::LANDSCAPE_FAILURES_MAX) {
				break;
			}

			$made = 0;

			// Sans migration : la passe de nuit lit des structures que personne n'a ouvertes.
			structure\StructureLib::runInPass(new structure\Structure(['id' => $structureId]), 'map/cron/landscape', function(structure\Structure $eStructure) use($calls, &$layersAbsent, &$made, &$failed, &$failedInRow) {
				map\LandscapeLib::synchronize($eStructure, $calls, $layersAbsent, $made, $failed, $failedInRow);
			}, migrate: FALSE);

			// Hors de la passe de la structure : les appels d'une structure en échec sont partis, et comptent dans le plafond de la nuit
			$calls -= $made;

		}

		if($layersAbsent !== []) {
			echo 'Couche inconnue du service, tuiles lues sans elle : '.implode(', ', array_keys($layersAbsent))."\n";
		}

		if($failed > 0) {
			echo 'Tuiles en échec : '.$failed.(($failedInRow >= map\MapSetting::LANDSCAPE_FAILURES_MAX) ? ', passe arrêtée après '.$failedInRow.' à la suite' : '')."\n";
		}

	}, interval: '45 2 * * *');
?>

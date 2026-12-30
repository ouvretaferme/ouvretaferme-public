<?php
/**
 * Le relief des structures qui ont tracé des zones (ReliefLib::getStructures()), lu à l'IGN par tuiles
 * (ReliefLib::synchronize()), en série et MapSetting::RELIEF_CALLS_MAX appels au plus par passage : ce qui reste attend le
 * passage suivant.
 */
new Page()
	->cron('index', function($data) {

		$calls = map\MapSetting::RELIEF_CALLS_MAX;

		foreach(map\ReliefLib::getStructures() as $structureId) {

			if($calls <= 0) {
				break;
			}

			$made = 0;

			// Sans migration : la passe de nuit lit des structures que personne n'a ouvertes.
			structure\StructureLib::runInPass(new structure\Structure(['id' => $structureId]), 'map/cron/relief', function(structure\Structure $eStructure) use($calls, &$made) {
				map\ReliefLib::synchronize($eStructure, $calls, $made);
			}, migrate: FALSE);

			// Hors de la passe de la structure : les appels d'une structure en échec sont partis, et comptent dans le plafond de la nuit
			$calls -= $made;

		}

	}, interval: '30 2 * * *');
?>

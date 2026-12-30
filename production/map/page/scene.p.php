<?php
new \structure\StructurePage(fn($data) => \map\SceneLib::validateTimeline())
	->read(['/ferme/{id}/plan-3d', '/ferme/{id}/plan-3d/{season}'], function($data) {

		$timeline = \map\SceneLib::isTimeline();

		\structure\StructureLib::connectDatabase($data->e);

		if($timeline) {
			\map\SceneLib::validateSeason($data->e, GET('season', 'int'));
		}

		\map\MapLib::load($data, $data->e);
		\map\SceneLib::load($data, $data->eStructure, $data->season);

		$data->decor = $data->eStructure->canManage();

		throw new \ViewAction($data, $timeline ? ':sceneSeason' : ':scene');

	})
	// La scène que la bascule du relief remonte, relue pour le décor que la séance a pu changer depuis l'ouverture de la page
	->read('get', function($data) {

		\structure\StructureLib::connectDatabase($data->e);
		\map\MapLib::load($data, $data->e);

		// L'équipe se met en forme à l'écran (`SceneUi::get()`), et aucun geste de la séance ne la change : la scène remontée garde
		// celle de la page
		$scene = \map\SceneLib::getForPlan($data->eStructure, $data->season);
		unset($scene['team']);

		throw new \JsonAction(['scene' => $scene]);

	})
	// Le paysage autour du plan, que la scène demande une fois montée si son calque est allumé : la page ne le porte pas, il pèse
	// plusieurs centaines de kilo-octets
	->read('landscape', function($data) {

		$data->e->validate('canProduction');

		\structure\StructureLib::connectDatabase($data->e);

		throw new \JsonAction(['landscape' => \map\LandscapeLib::getForScene($data->e)]);

	});
?>

<?php
new AdaptativeView('scene', function($data, StructureTemplate $t) {

	$uiPlan = new \map\PlanUi();

	$t->title = s("Plan de {value}", $data->eStructure['name']);
	$t->canonical = \map\PlanUi::url($data->eStructure, $data->season, \map\PlanUi::VIEW_SCENE);

	$t->nav = 'farm';
	$t->subNav = 'map';

	$t->mainTitle = $uiPlan->getTitle($data->eStructure, $data->season, \map\PlanUi::VIEW_SCENE, withCreate: $data->scene['center'] !== NULL);

	echo $uiPlan->getViews($data->eStructure, $data->season, \map\PlanUi::VIEW_SCENE);
	echo new \map\SceneUi()->get($data->eStructure, $data->eUserOnline, $data->season, $data->scene, $data->zones, $data->bake, $data->week, $data->day, $data->weeks, $data->decor, $data->bedsUndrawn, fn(int $season) => \map\PlanUi::url($data->eStructure, $season, \map\PlanUi::VIEW_SCENE));

});
// La même page pour une autre saison, que la frise pose à la place de la sienne sans quitter l'écran (`MapScene.changeSeason()`)
new JsonView('sceneSeason', function($data, AjaxTemplate $t) {

	$uiPlan = new \map\PlanUi();

	$t->push('title', $uiPlan->getTitle($data->eStructure, $data->season, \map\PlanUi::VIEW_SCENE));
	$t->push('views', $uiPlan->getViews($data->eStructure, $data->season, \map\PlanUi::VIEW_SCENE));
	$t->push('scene', new \map\SceneUi()->get($data->eStructure, $data->eUserOnline, $data->season, $data->scene, $data->zones, $data->bake, $data->week, $data->day, $data->weeks, $data->decor, $data->bedsUndrawn, fn(int $season) => \map\PlanUi::url($data->eStructure, $season, \map\PlanUi::VIEW_SCENE)));

});
?>

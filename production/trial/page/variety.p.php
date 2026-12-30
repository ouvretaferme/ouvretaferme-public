<?php
/**
 * Les variétés d'un essai, ajoutées en dernière ligne de leur table, renommées dans un panneau et
 * retirées depuis leur roue. L'essai se lit par son identifiant et se pose sur l'élément neuf.
 *
 * L'ajout et le retrait ne jugent ici que le droit et la fonctionnalité du groupe : l'essai a pu démarrer
 * ou se remplir depuis l'ouverture de l'écran, et `VarietyLib`, qui relit son état sous verrou, dit alors
 * pourquoi il refuse.
 *
 * Chaque geste rend la table seule et le compteur de son onglet.
 */
$reload = function($data) {

	$data->eTrial = \trial\TrialLib::getById($data->e['trial']);
	$data->cVariety = \trial\VarietyLib::getByTrial($data->eTrial);

	throw new ViewAction($data);

};

new \trial\VarietyPage()
	->getCreateElement(function($data) {

		return new \trial\Variety([
			'trial' => \trial\TrialLib::getById(INPUT('trial'))->validate('canWrite', 'acceptWrite'),
		]);

	})
	->applyElement(function($data, \trial\Variety $e) {
		$e['trial']->validate('canWrite', 'acceptWrite');
	})
	->doCreate($reload, validate: ['canCreate'])
	->update()
	->doUpdate($reload)
	->doDelete($reload, validate: ['canDelete']);
?>

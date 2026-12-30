<?php
/**
 * Les critères d'un essai, ajoutés et modifiés dans un panneau, retirés depuis leur roue. L'essai se
 * lit par son identifiant et se pose sur l'élément neuf, comme `overall`, que seul l'essai pose à sa
 * création (`CriterionLib::createOverall()`).
 *
 * L'ouverture du panneau d'ajout juge le droit et l'état de l'essai. L'ajout et le retrait ne jugent que
 * le droit et la fonctionnalité du groupe : l'essai a pu démarrer, se clôturer ou se remplir depuis
 * l'ouverture de l'écran, et `CriterionLib`, qui relit son état sous verrou, dit alors pourquoi il refuse.
 *
 * L'ajout et la modification s'écrivent ici et non par `doCreate()` / `doUpdate()` du module : les choix
 * d'un critère à choix se construisent avec lui, et s'écrivent dans sa transaction.
 *
 * Chaque geste rend la table seule et le compteur de son onglet. La table repeinte garde le bouton
 * d'ajout tant que l'essai accepte un critère de plus.
 */
$reload = function($data) {

	$data->eTrial = \trial\TrialLib::getById($data->e['trial']);
	$data->cCriterion = \trial\CriterionLib::getByTrial($data->eTrial);
	$data->proposed = \trial\CriterionLib::getProposed($data->eTrial, $data->cCriterion);

	// Sur un essai lancé, la roue de chaque ligne lit le nombre de valeurs que son retrait efface.
	\trial\CriterionLib::fillValueCounts($data->eTrial, $data->cCriterion);

	throw new ViewAction($data);

};

$createElement = fn() => new \trial\Criterion([
	'trial' => \trial\TrialLib::getById(INPUT('trial'))->validate('canWrite', 'acceptWrite'),
	'type' => \trial\Criterion::RATING,
	'overall' => FALSE,
	'reference' => new \reference\PlantCriterion(),
	'unit' => NULL,
	'yieldBasis' => \trial\Criterion::SQUARE_METER,
	'cCriterionChoice' => new Collection(),
]);

new \trial\CriterionPage()
	->applyElement(function($data, \trial\Criterion $e) {
		$e['trial']->validate('canWrite', 'acceptWrite');
	})
	->update()
	// La note globale ne se retire dans aucun état : la page la refuse, là où le Lib dirait l'essai clôturé.
	->doDelete($reload, validate: ['canDelete', fn(\trial\Criterion $e) => $e['overall'] === FALSE]);

new Page()
	->get('create', function($data) use($createElement) {

		$data->e = $createElement()->validate('canCreate', 'acceptCreate');

		// Un critère neuf n'a ni nom ni remarque ni photo : le formulaire lit ces propriétés.
		$data->e->merge(['name' => NULL, 'hasNote' => FALSE, 'hasPhotos' => FALSE]);

		throw new ViewAction($data);

	})
	->post('doCreate', function($data) use($createElement, $reload) {

		$data->e = $createElement()->validate('canCreate');

		$fw = new FailWatch();

		$data->e->build(\trial\CriterionLib::getPropertiesCreate(), $_POST, new \PropertyList('create'));

		$cCriterionChoice = \trial\CriterionChoiceLib::buildForCriterion($data->e, POST('choices', 'array', []));

		$fw->validate();

		\trial\CriterionLib::create($data->e, $cCriterionChoice);

		$fw->validate();

		$reload($data);

	})
	// Les critères cochés dans la liste proposée à l'espèce : mêmes droits que l'ajout d'un critère.
	->post('doCreateProposed', function($data) use($createElement, $reload) {

		$data->e = $createElement()->validate('canCreate');

		$keys = array_values(array_unique(POST('proposed', 'string[]', [])));

		$fw = new FailWatch();

		$data->created = \trial\CriterionLib::createProposed($data->e['trial'], $keys);

		$fw->validate();

		$reload($data);

	})
	->post('doUpdate', function($data) use($reload) {

		$data->e = \trial\CriterionLib::getById(POST('id'))->validate('canUpdate', 'acceptUpdate');

		$fw = new FailWatch();

		$data->e->build(\trial\CriterionLib::getPropertiesUpdate(), $_POST, new \PropertyList('update'));

		$cCriterionChoice = \trial\CriterionChoiceLib::buildForCriterion($data->e, POST('choices', 'array', []));

		$fw->validate();

		\trial\CriterionLib::update($data->e, \trial\CriterionLib::getPropertiesUpdate(), $cCriterionChoice);

		$fw->validate();

		$reload($data);

	});
?>

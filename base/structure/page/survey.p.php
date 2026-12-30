<?php
/**
 * L'abonnement peut prendre fin pendant que la réponse se rédige : le refus le dit, et la saisie reste à l'écran.
 */
$refuseUnsubscribed = fn(?string $test) => throw match($test) {
	'acceptCreate', 'acceptUpdate' => new FailAction('structure\Survey::structure.subscribed'),
	default => new NotAllowedAction(error: 'can not validate '.$test)
};

new \structure\SurveyPage(function($data) {


	})
	->getCreateElement(function($data) {

		if(FEATURE_SURVEY === FALSE) {
			throw new NotExistsAction();
		}

		$data->eStructure = \structure\StructureLib::getById(INPUT('structure'));

		if($data->eStructure->notEmpty()) {
			$data->eStructure->validate('canManage');
		}

		return new \structure\Survey([
			'structure' => $data->eStructure,
		]);

	})
	->create(function($data) {

		if($data->eStructure->empty()) {

			$data->cStructure = \structure\StructureLib::getByUser($data->eUserOnline, \structure\Structure::PRODUCER)->find(fn($eStructure) => (
				$eStructure->canManage()
			));

			foreach($data->cStructure as $eStructure) {
				$eStructure['acceptSurvey'] = $eStructure->acceptSurvey();
				$eStructure['urlRequested'] = '/structure/survey?structure='.$eStructure['id'];
			}

			// Un seul pied d'offres, celui de la première structure refusée (décidé le 2026-11-15)
			$eStructureRefused = $data->cStructure->find(fn($eStructure) => $eStructure['acceptSurvey'] === FALSE)->first() ?? new \structure\Structure();

			$data->featureOffer = $eStructureRefused->empty() ? [] : \structure\StructureLib::getFeatureOffer($eStructureRefused, \structure\Structure::FEATURE_SURVEY_ANSWER, TRUE);
			$data->eStructureRefused = $eStructureRefused;

			throw new \ViewAction($data, ':surveyMain');

		} else {

			$data->eSurvey = \structure\SurveyLib::getByStructure($data->eStructure);

			if($data->eSurvey->empty()) {
				$data->e->validate('acceptCreate');
			} else {
				$data->eSurvey->validate('acceptUpdate');
			}

			throw new \ViewAction($data, ':surveyStructure');

		}


	}, page: 'index', validate: ['canCreate'])
	->doCreate(function($data) {

		throw new RedirectAction('/structure/survey?structure='.$data->e['structure']['id']);

	}, validate: ['canCreate', 'acceptCreate', 'onFail' => $refuseUnsubscribed])
	->doUpdate(function($data) {

		throw new RedirectAction('/structure/survey?structure='.$data->e['structure']['id']);

	}, validate: ['canUpdate', 'acceptUpdate', 'onFail' => $refuseUnsubscribed]);
?>

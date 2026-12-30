<?php
/**
 * La page publique d'un essai, sur l'adresse publique de son groupe, que le vhost réécrit en /reseau/… (décidé le
 * 2026-12-16).
 *
 * Elle se lit sans compte et ne s'ouvre que sur un essai publié de ce groupe (`Trial::acceptPublicRead()`) : tout
 * autre cas rend le même 404, qui ne dit pas si l'essai existe. Elle montre la Présentation, puis les notes et les
 * chiffres que `SynthesisLib::getForPublic()` laisse sortir, et sans nom de participant (décidé le 2026-12-16).
 */
new Page()
	->get('/reseau/{fqn}/essais/{trial@int}', function($data) {

		$data->eCommunity = \structure\CommunityLib::getByAddress(GET('fqn'));
		$data->eStructure = \structure\StructureLib::getById($data->eCommunity->empty() ? NULL : $data->eCommunity['structure']['id']);

		// Un groupe fermé ne publie plus rien.
		$data->eTrial = ($data->eStructure->empty() or $data->eStructure->active() === FALSE) ? new \trial\Trial() : \trial\TrialLib::getById(GET('trial'));

		if(
			$data->eTrial->empty() or
			$data->eTrial['community']->is($data->eStructure) === FALSE or
			$data->eTrial->acceptPublicRead() === FALSE
		) {

			$action = new ViewAction($data, '/error:404');
			$action->setStatusCode(404);
			throw $action;

		}

		// Une ancienne adresse du groupe mène à la même page sous l'adresse actuelle.
		if(GET('fqn') !== $data->eCommunity['fqn']) {
			throw new TemporaryRedirectAction(\trial\TrialPublicUi::url($data->eCommunity, $data->eTrial));
		}

		[$data->cVariety, $data->cCriterion, $data->cParticipant] = \trial\SynthesisLib::getForPublic($data->eTrial);

		foreach($data->cCriterion as $eCriterion) {

			$eCriterion['search'] = \trial\SynthesisLib::getSearch($eCriterion, NULL);
			$eCriterion['sorted'] = \trial\SynthesisLib::sort($eCriterion, $data->cVariety, $eCriterion['search']);

		}

		$data->cVarietySorted = \trial\SynthesisLib::sortVarieties($data->cVariety, $data->cCriterion);
		$data->cFunder = \trial\FunderLib::getByTrial($data->eTrial);

		throw new ViewAction($data);

	});
?>

<?php
/**
 * L'invitation, par l'équipe. Les comptes postés se relisent contre les membres du groupe dans
 * `ParticipantLib::createCollection()`, comme l'état de l'essai : clôturé pendant que le panneau est
 * ouvert, il le dit. Le panneau lui-même ne s'ouvre que sur un essai qui accueille encore.
 */
new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$data->eTrial = \trial\TrialLib::getById(INPUT('trial'))->validate('canWrite', 'acceptWrite');

	})
	->get('create', function($data) {

		$data->eTrial->validate('acceptInvite');

		$data->cUserCandidate = \trial\ParticipantLib::getCandidates($data->eTrial);
		$data->cParticipant = \trial\ParticipantLib::getByTrial($data->eTrial);
		$data->ccStructure = \structure\AffiliationLib::groupStructuresByUser(\structure\AffiliationLib::getByCommunity($data->eTrial['community']));

		throw new ViewAction($data);

	})
	->post('doCreateCollection', function($data) {

		$fw = new FailWatch();

		\trial\ParticipantLib::createCollection($data->eTrial, POST('users', 'array', []));

		$fw->validate();

		throw new ReloadAction('trial', 'Participant::created');

	});

/**
 * L'état qui permet de commencer, de refuser ou de terminer ne se juge que dans `ParticipantLib`, sous verrou, comme celui
 * de l'essai dans `TrialLib` : jugé ici, il rendrait une page introuvable à qui agit depuis une page ouverte avant.
 */
new \trial\ParticipantPage()
	->write('doStart', function($data) {

		$fw = new FailWatch();

		\trial\ParticipantLib::start($data->e);

		$fw->validate();

		throw new ReloadAction();

	}, validate: ['canWrite'])
	->write('doDecline', function($data) {

		$fw = new FailWatch();

		\trial\ParticipantLib::decline($data->e);

		$fw->validate();

		throw new ReloadAction();

	}, validate: ['canWrite'])
	->write('doFinish', function($data) {

		$fw = new FailWatch();

		\trial\ParticipantLib::finish($data->e);

		$fw->validate();

		throw new ReloadAction('trial', 'Participant::finished');

	}, validate: ['canWrite'])
	->doUpdateProperties('doUpdateAnonymous', ['anonymous'], function($data) {

		throw new ReloadAction();

	}, validate: ['canWrite', 'acceptUpdateAnonymous'])
	->write('doUpdateNotGrown', function($data) {

		trialParticipantNotGrown($data->e, corrected: FALSE);

	})
	->write('doCorrectNotGrown', function($data) {

		trialParticipantNotGrown($data->e, corrected: TRUE);

	}, validate: ['canCorrect', 'acceptCorrect'])
	->doDelete(function($data) {

		// Qui quitte l'essai n'a plus de saisie où revenir ; l'équipe reste sur ses participants.
		if($data->e->isMine()) {
			throw new RedirectAction(\trial\TrialUi::urlCommunity($data->e['trial']['community']).'?success=trial\\Participant::left');
		} else {
			throw new ReloadAction('trial', 'Participant::deleted');
		}

	});

function trialParticipantNotGrown(\trial\Participant $eParticipant, bool $corrected): void {

	$eVariety = \trial\VarietyLib::getById(POST('variety'))
		->validateProperty('trial', $eParticipant['trial']);

	$fw = new FailWatch();

	\trial\ParticipantVarietyLib::updateNotGrown($eParticipant, $eVariety, POST('notGrown', 'bool'), $corrected);

	$fw->validate();

	throw new ReloadAction();

}
?>

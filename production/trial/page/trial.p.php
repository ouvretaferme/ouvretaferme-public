<?php
/**
 * Les essais variétaux d'un groupe : la liste, puis un essai par ses onglets, chacun sa route. La saisie d'un
 * participant et la correction de l'équipe ont la leur plus bas.
 *
 * Tout membre du groupe y entre. Un essai en préparation ne se montre qu'à l'équipe, qui le prépare
 * (`Trial::assertRead()`). Les essais éteints, la liste se rend et le dit : celui qui arrive par un
 * favori est un membre légitime, et une page absente décrirait une panne là où il n'y a qu'un
 * réglage. Un essai, lui, n'existe plus pour qui l'ouvre alors.
 */
new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$data->eStructure = \structure\StructureLib::getById(GET('id'))->validate('canRead');

		if($data->eStructure->isCommunity() === FALSE) {
			throw new NotExpectedAction('Not a community');
		}

		$data->trialEnabled = $data->eStructure->acceptCommunityFeature('hasCommunityTrial');
		$data->canCreate = ($data->trialEnabled and $data->eStructure->getMember()->isStaff());

	})
	->get('/groupe/{id}/essais', function($data) {

		$data->cTrial = $data->trialEnabled ?
			\trial\TrialLib::getByCommunity($data->eStructure, withDraft: $data->eStructure->getMember()->isStaff()) :
			new Collection();

		$data->cParticipantOnline = \trial\ParticipantLib::getByTrialsAndUser($data->cTrial, \user\ConnectionLib::getOnline());

		throw new CommunityAction($data);

	})
	->get(['/groupe/{id}/essais/{trial@int}', '/groupe/{id}/essais/{trial@int}/tableau', '/groupe/{id}/essais/{trial@int}/par-critere', '/groupe/{id}/essais/{trial@int}/par-participant', '/groupe/{id}/essais/{trial@int}/varietes', '/groupe/{id}/essais/{trial@int}/criteres', '/groupe/{id}/essais/{trial@int}/participants', '/groupe/{id}/essais/{trial@int}/reglages'], function($data) {

		if($data->trialEnabled === FALSE) {
			throw new NotExistsAction();
		}

		$data->eTrial = \trial\TrialLib::getById(GET('trial'))
			->validate('canRead')
			->validateProperty('community', $data->eStructure);

		if($data->eTrial->assertRead() === FALSE) {
			throw new NotExistsAction('Trial #'.$data->eTrial['id']);
		}

		trialPrepareHeader($data);

		$data->tab = match(Page::getName()) {
			'/groupe/{id}/essais/{trial@int}' => trialGetHome($data),
			'/groupe/{id}/essais/{trial@int}/tableau' => 'synthesis',
			// Une même adresse, deux lectures : une ferme n'y lit que sa réponse et la moyenne, à partir de trois fermes.
			'/groupe/{id}/essais/{trial@int}/par-critere' => $data->eTrial->assertSynthesis() ? 'byCriterion' : 'resultsByCriterion',
			'/groupe/{id}/essais/{trial@int}/par-participant' => 'byParticipant',
			'/groupe/{id}/essais/{trial@int}/varietes' => 'varieties',
			'/groupe/{id}/essais/{trial@int}/criteres' => 'criteria',
			'/groupe/{id}/essais/{trial@int}/participants' => 'participants',
			'/groupe/{id}/essais/{trial@int}/reglages' => 'settings',
		};

		if(
			in_array($data->tab, ['synthesis', 'byCriterion', 'byParticipant'], TRUE) and
			$data->eTrial->assertSynthesis() === FALSE
		) {
			throw new NotExistsAction('Trial #'.$data->eTrial['id']);
		}

		if(
			$data->tab === 'resultsByCriterion' and
			$data->withResults === FALSE
		) {
			throw new NotExistsAction('Trial #'.$data->eTrial['id']);
		}

		// Le tableau s'ouvre à l'adresse de l'essai depuis le 2026-12-26 : la sienne y mène, avec son tri.
		if(Page::getName() === '/groupe/{id}/essais/{trial@int}/tableau') {
			throw new PermanentRedirectAction(\trial\TrialUi::url($data->eTrial, 'synthesis').LIME_REQUEST_ARGS);
		}

		if(
			$data->tab === 'participants' and
			$data->eTrial->assertParticipants() === FALSE
		) {
			throw new NotExistsAction('Trial #'.$data->eTrial['id']);
		}

		// Chaque onglet ne prépare que ce qu'il affiche.
		if($data->tab === 'synthesis') {

			[$cVariety, $data->cCriterion] = \trial\SynthesisLib::getByTrial($data->eTrial);

			$data->cVarietySorted = \trial\SynthesisLib::sortVarieties($cVariety, $data->cCriterion);
			$data->search = \trial\SynthesisLib::getSearchTable($cVariety, GET('sort'));
			$data->sorted = \trial\SynthesisLib::sortTable($data->cCriterion, $data->search);

		} else if($data->tab === 'byCriterion') {

			[$data->cVariety, $data->cCriterion, $data->cParticipant] = \trial\SynthesisLib::getByTrial($data->eTrial);

			// Le tri d'une section se garde dans l'adresse, et ne vaut que pour elle.
			$data->criterionSorted = GET('criterion', '?int');

			foreach($data->cCriterion as $criterionId => $eCriterion) {

				$search = \trial\SynthesisLib::getSearch($eCriterion, ($criterionId === $data->criterionSorted) ? GET('sort') : NULL);

				$eCriterion['search'] = $search;
				$eCriterion['sorted'] = \trial\SynthesisLib::sort($eCriterion, $data->cVariety, $search);

			}

		} else if($data->tab === 'entry') {
			trialPrepareEntry($data, $data->eParticipantOnline, corrected: FALSE);
		} else if($data->tab === 'results') {

			// Un essai publié montre à ses participants les nombres de sa page publique, un essai privé aucun effectif.
			if($data->eCommunity->notEmpty()) {
				[$cVariety, $data->cCriterion] = \trial\SynthesisLib::getForPublic($data->eTrial);
				$data->cVarietySorted = \trial\SynthesisLib::sortVarieties($cVariety, $data->cCriterion);
			} else {
				[$cVariety, $data->cCriterion] = \trial\SynthesisLib::getForParticipant($data->eParticipantOnline);
				$data->cVarietySorted = \trial\SynthesisLib::sortVarietiesForParticipant($cVariety, $data->cCriterion);
			}

		} else if($data->tab === 'resultsByCriterion') {
			[$data->cVariety, $data->cCriterion] = \trial\SynthesisLib::getForParticipant($data->eParticipantOnline);
		} else if($data->tab === 'byParticipant') {
			[$data->cVariety, $data->cCriterion, $data->cParticipant] = \trial\SynthesisLib::getByParticipant($data->eTrial);
		} else if($data->tab === 'varieties') {
			$data->cVariety = \trial\VarietyLib::getByTrial($data->eTrial);
		} else if($data->tab === 'criteria') {

			$data->cCriterion = \trial\CriterionLib::getByTrial($data->eTrial);
			$data->proposed = \trial\CriterionLib::getProposed($data->eTrial, $data->cCriterion);

			// Retirer un critère d'un essai lancé efface ses valeurs : la confirmation les compte.
			\trial\CriterionLib::fillValueCounts($data->eTrial, $data->cCriterion);

		} else if($data->tab === 'participants') {
			$data->cParticipant = \trial\ParticipantLib::getByTrial($data->eTrial);
			$data->ccStructure = \structure\AffiliationLib::groupStructuresByUser(\structure\AffiliationLib::getByCommunity($data->eStructure));
		} else if($data->tab === 'settings') {
			$data->cFunder = \trial\FunderLib::getByTrial($data->eTrial);
			// Hors de l'équipe, qui a créé l'essai n'en modifie plus la présentation (`Trial::canWritePresentation()`)
			$eMemberAuthor = \structure\MemberLib::getByUserAndStructure($data->eTrial['createdBy'], $data->eStructure);
			$data->eUserAuthor = ($eMemberAuthor->isStaff() and $eMemberAuthor['status'] === \structure\Member::IN) ? $eMemberAuthor['user'] : new \user\User();
		}

		throw new CommunityAction($data);

	});

/**
 * Une saisie, par le participant ou par l'équipe qui la corrige. Aucune écriture à l'ouverture : « Commencer ma saisie »
 * est un POST. Le groupe de l'adresse se compare à celui de l'essai, pour qu'une adresse d'un autre groupe ne montre pas
 * cet essai sous son nom.
 */
new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$data->eStructure = \structure\StructureLib::getById(GET('id'));

		$data->eTrial = \trial\TrialLib::getById(GET('trial'))
			->validateProperty('community', $data->eStructure);

	})
	/**
	 * Le participant est la ligne (essai, compte connecté), jamais un id lu dans l'adresse. Le droit de saisir tient à
	 * cette ligne et non à l'adhésion : qui a quitté le groupe garde sa saisie, hors des onglets de l'essai qu'il ne lit plus.
	 */
	->get('/groupe/{id}/essais/{trial@int}/saisie', function($data) {

		$eParticipant = \trial\ParticipantLib::getByTrialAndUser($data->eTrial, \user\ConnectionLib::getOnline())->validate('canRead', 'acceptRead');

		trialPrepareEntry($data, $eParticipant, corrected: FALSE);

		if($data->eTrial->canRead() === FALSE) {
			throw new ViewAction($data, ':entry');
		}

		trialPrepareHeader($data);

		$data->tab = 'entry';

		throw new CommunityAction($data);

	})
	->get('/groupe/{id}/essais/{trial@int}/participants/{participant@int}', function($data) {

		$eParticipant = \trial\ParticipantLib::getById(GET('participant'))
			->validateProperty('trial', $data->eTrial)
			->validate('canCorrect', 'acceptCorrect');

		trialPrepareEntry($data, $eParticipant, corrected: TRUE);
		trialPrepareHeader($data);

		$data->tab = 'correction';

		throw new CommunityAction($data);

	});

// Ce que lisent la tête et la rangée d'onglets d'un essai, quel que soit l'onglet.
function trialPrepareHeader(stdClass $data): void {

	$data->eParticipantOnline = \trial\ParticipantLib::getByTrialAndUser($data->eTrial, \user\ConnectionLib::getOnline());

	// La page publique d'un essai se ferme avec son groupe (`public.p.php`).
	$data->eCommunity = ($data->eTrial->acceptPublicRead() and $data->eStructure->active()) ?
		\structure\CommunityLib::getByStructure($data->eStructure) :
		new \structure\Community();

	// La confirmation de la clôture les compte.
	if($data->eTrial->assertClose()) {
		$data->eTrial['participantsUnfinished'] = \trial\ParticipantLib::countUnfinished($data->eTrial);
	}

	$data->withResults = ($data->eParticipantOnline->notEmpty() and $data->eParticipantOnline->assertResults());

}

/**
 * L'adresse seule de l'essai ouvre le tableau à qui lit la synthèse (décidé le 2026-11-13, puis le 2026-12-26). Un
 * participant y trouve sa saisie tant que l'essai est en cours, puis ses résultats (décidé le 2026-12-26). Un autre membre
 * y lit les variétés, comme tout le monde sur un essai en préparation.
 */
function trialGetHome(stdClass $data): string {

	if($data->eTrial->assertSynthesis()) {
		return 'synthesis';
	}

	if($data->withResults) {
		return 'results';
	}

	if(
		$data->eParticipantOnline->notEmpty() and
		$data->eParticipantOnline->assertEntry()
	) {
		return 'entry';
	}

	return 'varieties';

}

// Une saisie pas encore commencée n'a rien à lire, sauf pour l'équipe, qui peut la corriger.
function trialPrepareEntry(stdClass $data, \trial\Participant $eParticipant, bool $corrected): void {

	$data->eParticipant = $eParticipant;
	$data->corrected = $corrected;

	[$data->cVariety, $data->cCriterion] = ($eParticipant->isStarted() or $corrected) ?
		\trial\ParticipantLib::prepareEntry($eParticipant) :
		[new Collection(), new Collection()];

}

/**
 * Les écritures d'un essai. Le groupe se pose sur l'élément neuf depuis l'adresse et ne se poste
 * jamais : `doCreate()` juge l'élément avant `build()` (`framework/core/Module.php`).
 *
 * L'état qui permet de démarrer, de clôturer, de rouvrir ou de supprimer ne se juge que dans `TrialLib`, sous verrou :
 * jugé ici, il rendrait une page introuvable à qui agit depuis une page ouverte avant le geste d'un autre.
 */
new \trial\TrialPage()
	->getCreateElement(function($data) {

		$eStructure = \structure\StructureLib::getById(INPUT('community'))->validate('canRead');

		return new \trial\Trial([
			'community' => $eStructure,
			'season' => \Clock::year(),
			'deadline' => NULL,
			'reminderDays' => \trial\Trial::model()->getDefaultValue('reminderDays'),
			'anonymous' => FALSE,
			'presentation' => NULL,
			'public' => \trial\Trial::model()->getDefaultValue('public'),
			'status' => \trial\Trial::DRAFT,
			'varieties' => 0,
			'criteria' => 0,
		]);

	})
	->create(fn($data) => throw new ViewAction($data))
	// La création passe en deux étapes (décidé le 2026-12-16) : l'essai créé, l'invitation s'ouvre à sa place.
	->doCreate(fn($data) => throw new ViewAction($data))
	->update(function($data) {

		$data->cFunder = \trial\FunderLib::getByTrial($data->e);

		throw new ViewAction($data);

	})
	->doUpdate(fn() => throw new ReloadAction('trial', 'Trial::updated'))
	->update(function($data) {

		$data->properties = \trial\TrialLib::getPropertiesUpdate('invitation')($data->e);
		$data->cFunder = \trial\FunderLib::getByTrial($data->e);

		throw new ViewAction($data);

	}, page: 'invitation')
	->doUpdateProperties('doUpdateInvitation', \trial\TrialLib::getPropertiesUpdate('invitation'), fn($data) => throw new RedirectAction(\trial\TrialUi::url($data->e).'?success=trial\\Trial::created'))
	->doDelete(fn($data) => throw new RedirectAction(\trial\TrialUi::urlCommunity($data->e['community']).'?success=trial\\Trial::deleted'), validate: ['canDelete', 'acceptWrite'])
	->write('doStart', function($data) {

		$fw = new FailWatch();

		\trial\TrialLib::start($data->e);

		$fw->validate();

		throw new ReloadAction('trial', 'Trial::started');

	})
	->write('doUpdateVarietyPositions', function($data) {

		$fw = new FailWatch();

		\trial\VarietyLib::updatePositions($data->e, getTrialPositions());

		$fw->validate();

		throw new VoidAction();

	}, addValidate: ['acceptCompose'])
	->write('doUpdateCriterionPositions', function($data) {

		$fw = new FailWatch();

		\trial\CriterionLib::updatePositions($data->e, getTrialPositions());

		$fw->validate();

		throw new VoidAction();

	}, addValidate: ['acceptCompose'])
	->write('doClose', function($data) {

		$fw = new FailWatch();

		\trial\TrialLib::close($data->e);

		$fw->validate();

		throw new ReloadAction('trial', 'Trial::closed');

	})
	->write('doReopen', function($data) {

		$fw = new FailWatch();

		\trial\TrialLib::reopen($data->e);

		$fw->validate();

		throw new ReloadAction('trial', 'Trial::reopened');

	})
	->read('remind', function($data) {

		$data->cParticipant = \trial\ParticipantLib::getToRemind($data->e);

		// Les participants cochés dans la liste, s'il y en a. Une coche seulement : l'envoi relit ses destinataires.
		$participants = GET('ids', 'int[]');

		foreach($data->cParticipant as $eParticipant) {
			$eParticipant['remindedToday'] = \trial\ParticipantLib::isRemindedToday($eParticipant);
			$eParticipant['selected'] = ($participants === [] or in_array($eParticipant['id'], $participants, TRUE));
		}

		throw new ViewAction($data);

	}, validate: ['canWrite', 'acceptRemind'])
	->write('doRemind', function($data) {

		$fw = new FailWatch();

		$data->e->build(\trial\TrialLib::getPropertiesRemind(), $_POST);

		// Seuls les participants qui n'ont pas terminé cet essai se relancent, quels que soient les ids postés.
		$participants = POST('reminderParticipants', 'int[]');

		$cParticipantPosted = \trial\ParticipantLib::getToRemind($data->e)
			->find(fn(\trial\Participant $eParticipant) => in_array($eParticipant['id'], $participants, TRUE));

		if($cParticipantPosted->empty()) {
			\trial\Trial::fail('reminderParticipants.check');
		}

		$fw->validate();

		// Un participant relancé entre l'ouverture du panneau et l'envoi, ou dont le compte n'a plus d'adresse active, ne reçoit rien.
		if(\trial\TrialLib::remind($data->e, $cParticipantPosted) === 0) {
			\trial\Trial::fail('reminderParticipants.none');
		}

		$fw->validate();

		throw new ReloadAction('trial', 'Trial::reminded');

	}, validate: ['canWrite', 'acceptRemind'])
	->read('section', function($data) {

		$data->eCriterion = \trial\CriterionLib::getById(GET('criterion'))
			->validateProperty('trial', $data->e);

		[$data->cVariety, $data->cCriterion, $data->cParticipant] = \trial\SynthesisLib::getByTrial($data->e);

		$data->eCriterion = $data->cCriterion[$data->eCriterion['id']];
		$data->eCriterion['search'] = \trial\SynthesisLib::getSearch($data->eCriterion, GET('sort'));
		$data->eCriterion['sorted'] = \trial\SynthesisLib::sort($data->eCriterion, $data->cVariety, $data->eCriterion['search']);

		throw new ViewAction($data);

	}, validate: ['canWrite', 'acceptSynthesis'])
	->read('detail', function($data) {

		$data->eVariety = \trial\VarietyLib::getById(GET('variety'))
			->validateProperty('trial', $data->e);

		$data->eCriterion = \trial\CriterionLib::getById(GET('criterion'))
			->validateProperty('trial', $data->e);

		[$data->result, $data->rows] = \trial\SynthesisLib::getCase($data->e, $data->eVariety, $data->eCriterion);

		throw new ViewAction($data);

	}, validate: ['canWrite', 'acceptSynthesis'])
	->read('export', function($data) {

		$export = \trial\SynthesisLib::getExport($data->e);

		throw new CsvAction(new \trial\SynthesisUi()->getExport($export), 'essai-'.$data->e['id'].'.csv');

	}, validate: ['canWrite', 'acceptExport']);

function getTrialPositions(): array {

	$positions = json_decode(POST('positions'), TRUE);

	if(is_array($positions) === FALSE) {
		throw new NotExpectedAction('Positions');
	}

	return $positions;

}

/**
 * Les deux recherches d'un essai, dans le référentiel commun. Celle des espèces se réserve à l'équipe du
 * groupe posté, aux essais allumés, qui seule crée un essai ou en change l'espèce. Celle des variétés se borne à l'espèce
 * de l'essai, lue sur l'essai et non postée, et ne propose plus celles qu'il porte déjà.
 */
new Page(fn() => \user\ConnectionLib::checkLogged())
	->post('queryPlant', function($data) {

		new \trial\Trial([
			'community' => \structure\StructureLib::getById(POST('community'))->validate('canRead'),
		])->validate('canWrite', 'acceptWrite');

		$data->cPlant = \reference\PlantLib::search(trim(POST('query')), \trial\TrialSetting::QUERY_LIMIT, \trial\TrialSetting::PLANT_PRODUCTIONS, \trial\TrialSetting::PLANT_EXCLUDED);

		throw new ViewAction($data);

	})
	->post('queryVariety', function($data) {

		$eTrial = \trial\TrialLib::getById(POST('trial'))->validate('canWrite');

		$references = \trial\VarietyLib::getReferencesByTrial($eTrial);

		$data->query = trim(POST('query'));
		$data->cPlantVariety = \reference\PlantVarietyNameLib::queryByReference($eTrial['plant'], $data->query, \trial\TrialSetting::QUERY_LIMIT)
			->find(fn(\reference\PlantVariety $ePlantVariety) => in_array($ePlantVariety['id'], $references, TRUE) === FALSE);

		throw new ViewAction($data);

	});
?>

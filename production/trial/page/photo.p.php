<?php
/**
 * Les photos d'une case, par le participant ou par l'équipe qui corrige (`corrected`). Le fichier est
 * déposé d'abord par `/media/:put`, et le panneau poste son hash.
 *
 * La réponse rend la carte de la variété, dont l'état compte les critères photo remplis, et le pied.
 */

/**
 * `$created` dit à la vue qu'une photo vient d'être posée : un dépôt de plusieurs fichiers ouvre alors
 * le panneau du suivant (`TrialPhotoDrop`, `entry.js`).
 */
function trialPhotoRender(stdClass $data, \trial\Participant $eParticipant, \trial\Variety $eVariety, bool $corrected, bool $created = FALSE): void {

	[$cVariety, $data->cCriterion] = \trial\ParticipantLib::prepareEntry($eParticipant);

	$data->eParticipant = $eParticipant;
	$data->eVariety = $cVariety[$eVariety['id']];
	$data->corrected = $corrected;
	$data->created = $created;

	throw new ViewAction($data, ':render');

}

// L'essai se clôture pendant que le panneau est ouvert : `PhotoLib::create()` lit son état sous verrou et dit pourquoi
// la photo est refusée. La page ne juge que le droit.
function trialPhotoCreate(stdClass $data, bool $corrected): void {

	$data->eParticipant->validate($corrected ? 'canCorrect' : 'canWrite');

	$fw = new FailWatch();

	$ePhoto = new \trial\Photo([
		'participant' => $data->eParticipant,
		'variety' => $data->eVariety,
		'criterion' => $data->eCriterion,
	]);

	$ePhoto->build(\trial\PhotoLib::getPropertiesCreate(), $_POST, new \PropertyList('create'));

	$fw->validate();

	\trial\PhotoLib::create($ePhoto, $corrected);

	$fw->validate();

	trialPhotoRender($data, $data->eParticipant, $data->eVariety, $corrected, created: TRUE);

}

new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$data->eParticipant = \trial\ParticipantLib::getById(INPUT('participant'))->validate('canRead');

		$data->eVariety = \trial\VarietyLib::getById(INPUT('variety'))
			->validateProperty('trial', $data->eParticipant['trial']);

		$data->eCriterion = \trial\CriterionLib::getById(INPUT('criterion'))
			->validateProperty('trial', $data->eParticipant['trial']);

	})
	->get('create', function($data) {

		$data->corrected = (GET('corrected', 'bool') === TRUE);

		if($data->corrected) {
			$data->eParticipant->validate('canCorrect', 'acceptCorrect');
		} else {
			$data->eParticipant->validate('canWrite', 'acceptWrite');
		}

		$data->e = new \trial\Photo([
			'participant' => $data->eParticipant,
			'variety' => $data->eVariety,
			'criterion' => $data->eCriterion,
			'hash' => NULL,
			'caption' => NULL,
			'takenAt' => \Clock::date(),
		]);

		throw new ViewAction($data);

	})
	->post('doCreate', fn($data) => trialPhotoCreate($data, corrected: FALSE))
	->post('doCorrectCreate', fn($data) => trialPhotoCreate($data, corrected: TRUE));

/**
 * Le fichier d'une photo, en original ou dans l'un de ses formats (`size`). Le vhost media ne sert pas son dossier :
 * cette route est la seule adresse de la photo, et `PhotoLib::canReadFile()` dit qui l'ouvre.
 *
 * Tout refus rend la même page inconnue : un hash mal formé, inconnu, effacé ou hors droit, et un format inconnu ne se
 * distinguent pas. Le chemin se bâtit sur le hash relu en base, jamais sur l'adresse.
 */
new Page()
	->get('/trial/photo/{hash}', function($data) {

		$hash = GET('hash');
		$size = get_exists('size') ? GET('size') : NULL;

		if(
			preg_match('/^[a-z0-9]{20}$/', $hash) !== 1 or
			(
				$size !== NULL and
				array_key_exists($size, \media\MediaSetting::$types['trial-photo']['imageFormat']) === FALSE
			)
		) {
			throw new NotExistsAction('Trial photo');
		}

		$eMedia = \trial\PhotoLib::getMedia($hash);

		if(
			$eMedia->empty() or
			\trial\PhotoLib::canReadFile($eMedia) === FALSE
		) {
			throw new NotExistsAction('Trial photo');
		}

		$path = \storage\DriverLib::directory().'/'.new \trial\PhotoFileUi()->getBasenameByHash($eMedia['hash'], $size);

		if(is_file($path) === FALSE) {
			throw new NotExistsAction('Trial photo');
		}

		// Le fichier vient de l'utilisateur et se sert sous l'adresse du site : le navigateur ne doit pas deviner un autre
		// type que l'image annoncée. Il ne se garde pas non plus, sur un poste partagé, après la déconnexion.
		header('X-Content-Type-Options: nosniff');
		header('Cache-Control: private, no-store');

		throw new DataAction(file_get_contents($path), \media\MediaUi::getMimeType($eMedia['hash']));

	});

new \trial\PhotoPage()
	->update(function($data) {

		$data->corrected = FALSE;

		throw new ViewAction($data);

	})
	->update(function($data) {

		$data->corrected = TRUE;

		throw new ViewAction($data);

	}, page: 'updateCorrect', validate: ['canCorrect', 'acceptCorrect'])
	->doUpdate(function($data) {

		trialPhotoRender($data, $data->e['participant'], $data->e['variety'], corrected: FALSE);

	})
	->doUpdate(function($data) {

		trialPhotoRender($data, $data->e['participant'], $data->e['variety'], corrected: TRUE);

	}, page: 'doCorrectUpdate', validate: ['canCorrect', 'acceptCorrect'])
	->doDelete(function($data) {

		trialPhotoRender($data, $data->e['participant'], $data->e['variety'], corrected: FALSE);

	})
	->doDelete(function($data) {

		trialPhotoRender($data, $data->e['participant'], $data->e['variety'], corrected: TRUE);

	}, page: 'doCorrectDelete', validate: ['canCorrect', 'acceptCorrect']);
?>

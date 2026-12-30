<?php
/**
 * L'émargement électronique d'une date, côté encadrement (`Date::canRun()`) : changer de mode, afficher le
 * QR code de la salle, envoyer les liens de signature, faire signer une personne sur l'appareil de
 * l'encadrement et clore l'émargement. Un panneau juge le droit et l'état. Un geste qui écrit ne juge ici
 * que le droit et que la date s'émarge dans Ouvretaferme (`Date::acceptSigning()`) : son Lib juge le reste
 * sous le verrou de la date (`DateSignatureLib::lock()`), avec une phrase pour qui agit depuis une page
 * ouverte avant le geste d'un collègue.
 *
 * Les pages du stagiaire, publiques par son jeton ou par le QR code et son code, sont dans `public.p.php`.
 */
$fillSigning = function(\learning\Date $e): void {

	\learning\DateEnrollmentLib::fillCounts(new Collection([$e]));

	$e['cDateEnrollmentSigning'] = \learning\DateEnrollmentLib::getConfirmedByDate($e);

	\learning\DateSignatureLib::fillByDate($e, $e['cDateEnrollmentSigning']);

};

new \learning\DatePage()
	->applyElement(fn($data, \learning\Date $e) => $fillSigning($e))
	->write('doSwitch', function($data) {

		$fw = new FailWatch();

		$eDateSigning = new \learning\Date();
		$eDateSigning->build(['signing'], $_POST);

		$fw->validate();

		\learning\DateLib::switchSigning($data->e, $eDateSigning['signing']);

		$fw->validate();

		throw new ReloadAction();

	}, validate: ['canRun', 'acceptSigning', 'isUpcoming'])
	->read('qr', function($data) {

		$data->eCommunity = \structure\CommunityLib::getByStructure($data->e['course']['community']);
		$data->slotKey = \learning\DateSignatureLib::getCurrentKey($data->e['slots']);
		$data->qr = \util\QrCodeLib::getSvg(\learning\DateSignatureUi::urlIdentify($data->eCommunity, $data->e));

		throw new ViewAction($data, ':qr');

	}, validate: ['canRun', 'acceptSign'])
	->write('doSendLinks', function($data) {

		$fw = new FailWatch();

		$mails = \learning\DateSignatureLib::sendLinks($data->e);

		$fw->validate();

		throw new ReloadAction('learning', ($mails === 0) ? 'DateSignature::linksNotMailed' : 'DateSignature::linksMailed');

	}, validate: ['canRun', 'acceptSigning'])
	->read('close', function($data) {

		$data->supervisorName = \learning\DateSignatureLib::getUserName(\user\ConnectionLib::getOnline());

		throw new ViewAction($data);

	}, validate: ['canRun', 'acceptCloseSigning'])
	->write('doClose', function($data) {

		$fw = new FailWatch();

		$eDateSignature = new \learning\DateSignature();
		$eDateSignature->build(\learning\DateSignatureLib::getPropertiesCreate(), $_POST);

		$fw->validate();

		\learning\DateSignatureLib::close($data->e, $eDateSignature);

		$fw->validate();

		throw new ReloadAction('learning', 'DateSignature::closed');

	}, validate: ['canRun', 'acceptSigning']);

/**
 * Une personne confirmée de la date : son lien renvoyé, ou sa signature sur l'appareil de l'encadrement,
 * avec la raison que le journal garde.
 */
$getSlot = function(\learning\DateEnrollment $e, string $slotKey): array {

	$slots = $e['date']['slots'];

	if(isset($slots[$slotKey]) === FALSE or \learning\DateSignature::isStarted($slots[$slotKey]) === FALSE) {
		throw new NotExpectedAction('Slot is not open');
	}

	return $slots[$slotKey];

};

new \learning\DateEnrollmentPage()
	->applyElement(fn($data, \learning\DateEnrollment $e) => $fillSigning($e['date']))
	->write('doSendLink', function($data) {

		$data->e['date']->validate('acceptSigning');

		$fw = new FailWatch();

		$mails = \learning\DateSignatureLib::sendLinks($data->e['date'], $data->e);

		$fw->validate();

		throw new ReloadAction('learning', ($mails === 0) ? 'DateSignature::linksNotMailed' : 'DateSignature::linkMailed');

	}, validate: ['canAttend'])
	->read('device', function($data) use($getSlot) {

		$data->slotKey = GET('slot');
		$data->slot = $getSlot($data->e, $data->slotKey);

		throw new ViewAction($data);

	}, validate: ['canAttend', 'acceptSignByDevice'])
	->write('doDevice', function($data) {

		$data->e['date']->validate('acceptSigning');

		$slots = $data->e['date']['slots'];
		$slotKey = POST('slot');

		$fw = new FailWatch();

		if(isset($slots[$slotKey]) === FALSE) {
			\learning\DateSignature::fail('notOpen');
		}

		$fw->validate();

		$eDateSignature = new \learning\DateSignature();
		$eDateSignature->build([...\learning\DateSignatureLib::getPropertiesCreate(), 'reason'], $_POST);

		$fw->validate();

		\learning\DateSignatureLib::sign($data->e, $eDateSignature, $slots[$slotKey]['day'], $slots[$slotKey]['half'], \learning\DateSignature::DEVICE);

		$fw->validate();

		throw new ReloadAction('learning', 'DateSignature::signedByDevice');

	}, validate: ['canAttend']);
?>

<?php
new AdaptativeView('create', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->create($data->e, $data->status, $data->origin);

});

/**
 * L'inscription écrite, le panneau devient la grille du niveau de départ, et la page se recharge à sa
 * fermeture, que la personne donne son niveau ou non. Rendu par `pushPanel()` : `replacePanel()`
 * laisserait l'enveloppe, qui est le formulaire d'inscription, et le navigateur y perdrait celui du niveau.
 * Il garde la couche d'historique du formulaire : une seconde ferait recharger l'adresse du formulaire, qui
 * refuse une personne déjà inscrite, au lieu de la page.
 */
new JsonView('doCreate', function($data, AjaxTemplate $t) {

	$panel = new \learning\DateEnrollmentUi()->updateLevel($data->e);
	$panel->layer = FALSE;

	$t->pushPanel($panel);
	$t->qs('#panel-learning-date-enrollment')->setAttribute('data-close', 'reload');

	$t->js()->success('learning', 'DateEnrollment::'.$data->e['status']);

});

new AdaptativeView('get', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->get($data->e);

});

new AdaptativeView('/formation/date/{id}', function($data, CommunityCommonTemplate $t) {

	$ui = new \learning\DateEnrollmentUi();

	$t->tab = 'learning';
	$t->title = s("Inscrits · {value}", $data->eCourse['name']);
	$t->mainTitle = $ui->getListTitle($data->eDate, $data->publicUrl);
	$t->mainFilter = $ui->getDateChip($data->eDate, $data->cDate);

	echo $ui->getList($data->eDate, $data->cDateEnrollment, $data->publicUrl);
	echo $ui->getFollow($data->eDate, $data->cDateEnrollment);
	echo new \learning\DateSignatureUi()->getSection($data->eDate, $data->eDate['cDateEnrollmentSigning'], $data->signingSlot);
	echo $ui->getSheets($data->eDate, $data->cDateSheet);
	echo $ui->getCanceledList($data->eDate, $data->cDateEnrollment);

});

new AdaptativeView('updateVivea', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->updateVivea($data->e, $data->origin);

});

new AdaptativeView('updatePersonal', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->updatePersonal($data->e);

});

new AdaptativeView('updateLevel', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->updateLevel($data->e);

});

new AdaptativeView('updatePrice', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->updatePrice($data->e);

});

new AdaptativeView('createByCommunity', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->createByCommunity($data->e, $data->mail);

});

new JsonView('queryMember', function($data, AjaxTemplate $t) {

	$t->push('results', $data->cDateEnrollmentMember->makeArray(fn(\learning\DateEnrollment $e) => \learning\DateEnrollmentUi::getMemberAutocomplete($e)));

});

new AdaptativeView('cancelByCommunity', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->cancelByCommunity($data->e, $data->mail, $data->origin);

});

new AdaptativeView('move', function($data, PanelTemplate $t) {

	return new \learning\DateEnrollmentUi()->move($data->e, $data->cDate);

});

// Le choix d'une date, du statut VIVEA ou du prix : ce qui suit la date, seul redessiné.
new JsonView('doMovePreview', function($data, AjaxTemplate $t) {

	$t->qs('#learning-date-enrollment-move-detail')->outerHtml(new \learning\DateEnrollmentUi()->getMoveDetail(new \util\FormUi(), $data->eDateEnrollment, $data->mail));

});

// Le pointage d'une personne ou ses heures corrigées : le compte de l'appel, sa ligne, et le suivi de la date
// entier, dont les envois qu'une première personne pointée fait paraître.
new JsonView('attendance', function($data, AjaxTemplate $t) {

	$ui = new \learning\DateEnrollmentUi();

	$t->qs('#learning-date-attend')->outerHtml($ui->getAttendHead($data->eDate, $data->cDateEnrollment));
	$t->qs('#learning-date-enrollment-'.$data->eDateEnrollment['id'])->outerHtml($ui->getRow($data->eDate, $data->eDateEnrollment, $ui->getColumns($data->eDate, TRUE)));
	$t->qs('#learning-date-follow')->outerHtml($ui->getFollow($data->eDate, $data->cDateEnrollment));

});

// « Tous présents » : le compte de l'appel, toutes ses lignes et le suivi de la date.
new JsonView('attendanceAll', function($data, AjaxTemplate $t) {

	$ui = new \learning\DateEnrollmentUi();

	$t->qs('#learning-date-attend')->outerHtml($ui->getAttendHead($data->eDate, $data->cDateEnrollment));
	$t->qs('#learning-date-places')->outerHtml($ui->getPlaces($data->eDate, $data->cDateEnrollment));
	$t->qs('#learning-date-follow')->outerHtml($ui->getFollow($data->eDate, $data->cDateEnrollment));

});

// Une annulation depuis Mes formations : la seule section des inscriptions.
new JsonView('doCancelMine', function($data, AjaxTemplate $t) {

	$t->qs('#learning-mine-enrollments')->outerHtml(new \learning\DateEnrollmentUi()->getMineList($data->cDateEnrollment));
	$t->js()->success('learning', 'DateEnrollment::canceled');

});
?>

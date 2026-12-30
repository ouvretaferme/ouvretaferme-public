<?php
new AdaptativeView('updateUser', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-update',
		title: s("Modifier mes informations personnelles"),
		body: new user\UserUi()->update($data->eUserOnline),
		width: Panel::RECORD
	);

});

new AdaptativeView('updateEmail', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-update-email',
		title: s("Changer mon adresse e-mail"),
		body: new user\UserUi()->updateEmail($data->eUserOnline),
		width: Panel::SHORT
	);

});

new AdaptativeView('updatePassword', function($data, PanelTemplate $t) {

	if($data->eUserOnline['canUpdate']['hasPassword'] === FALSE) {
		$title = s("Créer un mot de passe");
	} else {
		$title = s("Changer mon mot de passe");
	}

	return new Panel(
		id: 'panel-user-update-password',
		title: $title,
		body: new user\UserUi()->updatePassword($data->eUserOnline),
		width: Panel::SHORT
	);

});

new AdaptativeView('sessions', function($data, PanelTemplate $t) {
	return new user\UserSessionUi()->getPanel($data->cSession, $data->cUserAuto);
});

new AdaptativeView('dropAccount', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-drop',
		title: s("Supprimer mon compte"),
		body: new user\DropUi()->close($data->eUserOnline, $data->eMailCode),
		width: Panel::SHORT
	);

});

new JsonView('doUpdateNav', function($data, AjaxTemplate $t) {
	$t->qs('#user-nav-switch')->toggleSwitch('post-nav', [\user\User::DARK, \user\User::LIGHT]);
});
?>

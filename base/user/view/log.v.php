<?php
new AdaptativeView('form', function($data, BaseTemplate $t) {

	$t->title = s("Connectez-vous !");
	$t->template .= ' presentation';

	echo '<div class="user-login-page">';
		echo new \user\UserUi()->logInBasic($data->email, withSignUp: $data->withSignUp);
	echo '</div>';

});

new AdaptativeView('formPanel', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-login',
		title: s("Connectez-vous !"),
		body: new \user\UserUi()->logInBasic($data->email, withSignUp: $data->withSignUp),
		width: Panel::SHORT,
		placement: Panel::BOTTOM_END
	);

});

new AdaptativeView('code', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-code',
		title: s("Un code vous attend"),
		body: new \user\ChallengeUi()->code($data->eChallenge),
		width: Panel::SHORT
	);

});

new AdaptativeView('codeExpired', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-code',
		title: s("Un code vous attend"),
		body: new \user\ChallengeUi()->codeExpired($data->eChallenge),
		width: Panel::SHORT
	);

});

new AdaptativeView('link', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-link',
		title: s("Me connecter"),
		body: new \user\ChallengeUi()->link($data->eChallenge, $data->token),
		width: Panel::SHORT
	);

});

new AdaptativeView('linkElsewhere', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-link',
		title: s("Me connecter"),
		body: new \user\ChallengeUi()->linkElsewhere($data->eChallenge),
		width: Panel::SHORT
	);

});

new AdaptativeView('linkExpired', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-link',
		title: s("Me connecter"),
		body: new \user\ChallengeUi()->linkExpired(),
		width: Panel::SHORT
	);

});

new AdaptativeView('loginLink', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-link',
		title: s("Me connecter"),
		body: new \user\LoginLinkUi()->link($data->eLoginLink, $data->token),
		width: Panel::SHORT
	);

});

new AdaptativeView('loginLinkExpired', function($data, PanelTemplate $t) {

	return new Panel(
		id: 'panel-user-link',
		title: s("Me connecter"),
		body: new \user\LoginLinkUi()->linkExpired(),
		width: Panel::SHORT
	);

});

new AdaptativeView('forgottenPassword', function($data, BaseTemplate $t) {

	$t->title = s("Réinitialiser mon mot de passe");
	$t->metaNoindex = TRUE;
	$t->template .= ' presentation';

	echo new \user\UserUi()->forgottenPassword($data->email);


});
?>

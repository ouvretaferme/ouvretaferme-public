<?php
new AdaptativeView('signUp', function($data, BaseTemplate $t) {

	\Asset::css('main', 'home.css');

	$t->title = s("Inscription sur {siteName}");
	$t->metaDescription = s("Inscrivez-vous comme producteur ou productrice sur {siteName} pour vendre en ligne et organiser votre production.");

	$t->template .= ' presentation';

	$t->header = '<div class="home-user-already flex-buttons flex-justify-center">';
		$t->header .= '<span>'.s("Vous avez déjà un compte sur {siteName} ?").'</span>';
		$t->header .= '<a href="'.encode(new \main\HomeUi()->getLogInUrl()).'" class="btn btn-outline-primary">'.s("Connectez-vous !").'</a>';
	$t->header .= '</div>';

	if($data->eInvite->isNetworkMember()) {

		// Le réseau qui invite dit déjà à quel titre : ni choix du type de compte, ni conseils pour démarrer.
		$t->header .= new \structure\InviteUi()->getSignUpNetwork($data->eInvite);

		echo '<h2 class="text-center mb-2">'.s("Mes informations").'</h2>';

		// La page du type de compte, et non celle ouverte : une invitation retirée avant l'envoi ne le donne plus.
		echo new \user\UserUi()->signUp(\user\UserUi::urlSignUp($data->eUser), $data->eUser, $data->eInvite, REQUEST('redirect'), source: $data->source);

		return;

	}

	$t->header .= '<h1 class="text-center">'.s("Démarrer sur {siteName}").'</h1>';
	$t->header .= '<div class="home-user-types-container">';
		$t->header .= '<div class="home-user-types">';
			if($data->chooseRole) {
				$t->header .= new \main\HomeUi()->getCustomer($data->eUser, $data->eInvite, $data->source);
				$t->header .= new \main\HomeUi()->getProducer($data->eUser, $data->eInvite, $data->source);
			} else {

				if($data->eUser['roleCustomer']) {
					$t->header .= new \main\HomeUi()->getCustomer($data->eUser, $data->eInvite, $data->source);
				} else if($data->eUser['roleProducer']) {
					$t->header .= new \main\HomeUi()->getProducer($data->eUser, $data->eInvite, $data->source);
				} else if($data->eUser['roleConsultant']) {
					$t->header .= new \main\HomeUi()->getConsultant($data->eUser, $data->eInvite, $data->source);
				} else if($data->eUser['roleTeacher']) {
					$t->header .= new \main\HomeUi()->getTeacher($data->eUser, $data->eInvite, $data->source);
				}

			}
		$t->header .= '</div>';
	$t->header .= '</div>';

	if(
		$data->eUser['roleCustomer'] or
		$data->eUser['roleProducer'] or
		$data->eUser['roleConsultant'] or
		$data->eUser['roleTeacher']
	) {

		$start = new \user\UserUi()->getSignUpStart($data->eUser);

		if($start !== '') {

			echo $start;

			echo '<br/>';

		}

		echo '<h2 class="text-center mb-2">'.s("Mes informations").'</h2>';

		echo new \user\UserUi()->signUp($data->__page['name'], $data->eUser, $data->eInvite, REQUEST('redirect'), source: $data->source);

	} else {

		if(\user\UserSetting::isInraeEnabled($data->eUserOnline) or \learning\LearningSetting::$active) {

			echo '<div class="text-center">';
				echo '<h3>'.s("Autre").'</h3>';
				if(\user\UserSetting::isInraeEnabled($data->eUserOnline)) {
					echo '<div>';
						echo '<a href="'.encode(new \main\HomeUi()->getSignUpRoleUrl('/inscription/formation', $data->eInvite, $data->source)).'">'.s("Je suis un organisme de formation").'</a>';
					echo '</div>';
					echo '<div>';
						echo '<a href="'.encode(new \main\HomeUi()->getSignUpRoleUrl('/inscription/accompagnement', $data->eInvite, $data->source)).'">'.s("Je suis une structure qui accompagne les producteurs").'</a>';
					echo '</div>';
				}
				if(\learning\LearningSetting::$active) {
					echo '<div>';
						echo '<a href="/formations/compte">'.s("Je veux seulement me former").'</a>';
					echo '</div>';
				}
			echo '</div>';

		}

	}


});

new JsonView('getCustomerFields', function($data, AjaxTemplate $t) {
	$t->qs('#user-signup-fields')->innerHtml(new \user\UserUi()->getSignUpFields($data->eUser, $data->eInvite, $data->origin));
});
?>

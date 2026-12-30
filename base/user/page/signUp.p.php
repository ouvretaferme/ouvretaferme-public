<?php
new Page(function($data) {

		\user\SignUpLib::validateHost($data->__page['name']);

		$data->eUser = \user\UserLib::getNew();

		// Le code de campagne du lien de création du compte, que le choix du rôle et le formulaire
		// reportent jusqu'à l'envoi, qui l'écrit sur le compte (`SignUpLib::createBasic()`).
		$data->source = \user\User::filterSource(GET('source', '?string') ?? POST('source', '?string'));

		$data->chooseRole = TRUE;

		switch($data->__page['name']) {

			case '/inscription' :
				break;

			case '/inscription/client' :
				$data->eUser['roleCustomer'] = TRUE;
				break;

			case '/inscription/producteur' :
				$data->eUser['roleProducer'] = TRUE;
				break;

			case '/inscription/accompagnement' :
				$data->chooseRole = FALSE;
				$data->eUser['roleConsultant'] = TRUE;
				break;

			case '/inscription/formation' :
				$data->chooseRole = FALSE;
				$data->eUser['roleTeacher'] = TRUE;
				break;

			default :
				throw new UnsupportedException();

		}

		if($data->eUser['roleCustomer']) {
			$data->eUser['type'] = \user\User::GET('type', 'type', \user\User::PRIVATE);
		}

	})
	/**
	 * Display sign up form
	 */
	->get([
		'/inscription',
		'/inscription/client',
		'/inscription/producteur',
		'/inscription/accompagnement',
		'/inscription/formation',
		], function($data) {

		user\ConnectionLib::checkAnonymous();

		user\ConnectionLib::loadSignUp($data);

		throw new ViewAction($data, ':signUp');

	})
	/**
	 * Run sign up
	 */
	->post([
		'/inscription',
		'/inscription/client',
		'/inscription/producteur',
		'/inscription/accompagnement',
		'/inscription/formation',
		], function($data) {

		if(OTF_DEMO) {
			throw new \FailAction('user\User::demo.write');
		}

		$redirect = \main\OutsideLib::getReturn(POST('redirect', '?string'), Lime::getHostUrl());

		$eInvite = post_exists('invite') ? \structure\InviteLib::getByKey(POST('invite')) : new \structure\Invite();

		if($eInvite->isNetworkMember()) {
			\structure\InviteLib::prepareSignUp($eInvite, $data->eUser);
		}

		user\SignUpLib::createBasic($data->eUser, $_POST);

		if($eInvite->notEmpty()) {

			// L'invitation d'un producteur d'AMAP et celle d'un réseau demandent quelle ferme y entre : le compte neuf y revient.
			if($eInvite->isAmapProducer() or $eInvite->isNetworkMember()) {
				$redirect = $eInvite->getLink();
			} else {
				\structure\InviteLib::accept($eInvite, $data->eUser, signedUp: TRUE);
			}

		}

		user\ConnectionLib::logInUser($data->eUser, POST('remember', 'bool'));

		$redirect = \util\HttpUi::setArgument($redirect, 'success', 'user\\User::welcomeCreate');

		throw new RedirectAction($redirect);

	});

new Page(function($data) {

		\user\SignUpLib::validateHost($data->__page['name']);

		$data->eUser = \user\UserLib::getNew()->merge([
			'roleCustomer' => TRUE,
			'type' => \user\User::GET('type', 'type')
		]);

	})
	->get('getCustomerFields', function($data) {

		$data->eInvite = \structure\InviteLib::getByKey(GET('invite'));
		$data->origin = GET('origin', ['shop'], '');

		throw new ViewAction($data);

	});
?>

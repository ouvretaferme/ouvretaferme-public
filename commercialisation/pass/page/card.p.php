<?php
/**
 * La carte que le client enregistre pour le débit des échéances de son abonnement, depuis sa commande : l'accord, la
 * carte saisie dans le formulaire du prestataire, puis son retrait. L'abonnement se lit depuis la vente de l'adresse,
 * jamais depuis un identifiant posté, et chaque geste demande que l'utilisateur connecté soit le client de
 * l'abonnement (`Pass::canCustomer()`). Sur une structure où les cartes ne s'enregistrent pas, la page n'existe que pour
 * l'abonnement qui en a déjà reçu une, dont le client la retire.
 */
new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$eSale = \selling\SaleLib::getById(GET('id'), ['id', 'pass', 'duplicateOf'])->validate('isPassSubscription');

		$data->ePass = \pass\PassLib::getById($eSale['pass']['id'], \pass\Pass::getSelection());

		if(
			$data->ePass->empty() or
			\pass\PassSetting::isActive($data->ePass['structure']) === FALSE or
			(
				\pass\PassSetting::isCardActive($data->ePass['structure']) === FALSE and
				$data->ePass['cardConsentAt'] === NULL
			)
		) {
			throw new NotExistsAction();
		}

		$data->ePass->validate('canCustomer');

		\pass\PassLib::fillCard($data->ePass);

	})
	->get('/commande/{id}/carte', function($data) {

		$data->ePass['cardDeclined'] = GET('declined', 'bool');

		throw new ViewAction($data);

	})
	->post('/commande/{id}/carte/:doCreateSetup', function($data) {

		$data->ePass->validate('acceptCard', onFail: fn() => throw new FailAction('pass\Pass::card.refused'));

		try {
			$clientSecret = \pass\PassCardLib::createSetup($data->ePass, \user\ConnectionLib::getOnline());
		} catch(Exception $e) {
			\dev\ErrorPhpLib::handle($e);
			throw new FailAction('pass\Pass::card.create');
		}

		throw new JsonAction([
			'clientSecret' => $clientSecret
		]);

	})
	->post('/commande/{id}/carte/:doSaveCard', function($data) {

		if(post_exists('setupIntent') === FALSE) {
			throw new NotExpectedAction('Missing parameter');
		}

		$data->ePass->validate('acceptCard', onFail: fn() => throw new FailAction('pass\Pass::card.refused'));

		try {
			$read = \pass\PassCardLib::readSetup($data->ePass, POST('setupIntent'));
		} catch(\payment\PartnerException $e) {
			\dev\ErrorPhpLib::handle($e);
			throw new FailAction('pass\Pass::card.create');
		}

		if($read === FALSE) {
			throw new FailAction('pass\Pass::card.setup');
		}

		$fw = new FailWatch();

		\pass\PassLib::saveCard($data->ePass, POST('setupIntent'));

		$fw->validate();

		throw new ReloadAction('pass', 'Pass::cardSaved');

	})
	->post('/commande/{id}/carte/:doStopCard', function($data) {

		// Rejouable : une carte déjà retirée, par la structure ou par la passe de nuit, ne débite plus rien. Son retrait chez le
		// prestataire, s'il attend encore, est à la passe de nuit (`PassLib::forgetCards()`)
		if(\pass\PassLib::stopCard($data->ePass)) {
			\pass\PassLib::forgetCard($data->ePass);
		}

		throw new ReloadAction('pass', 'Pass::cardStopped');

	});
?>

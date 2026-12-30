<?php
/**
 * La souscription d'une offre par le lien que le producteur donne à son client (`\pass\OfferShareUi`), hors de toute
 * boutique : l'offre, son règlement avec le producteur, puis l'abonnement, né à l'envoi. Le jeton de l'adresse tient lieu
 * de droit, et un seul refus le ferme, avant la connexion et avant que la page ouvre la base de la structure : la même page
 * 404 pour un jeton inconnu et pour une offre qui ne se partage plus.
 */

// Le journal des erreurs masque un jeton à sa forme. Quand le lien a perdu un caractère à la recopie, il ne le masque que
// dans les paramètres : l'adresse le garde
\dev\ErrorPhpLib::hideParameter('key');

$getDead = function($data): ViewAction {

	$action = new ViewAction($data, ':dead');
	$action->setStatusCode(404);

	return $action;

};

new Page(function($data) use($getDead) {

		$data->eOffer = \pass\OfferLib::getByKey(GET('key'));

		if($data->eOffer->empty()) {
			throw $getDead($data);
		}

		\structure\StructureLib::connectDatabase($data->eOffer['structure']);

	})
	->get('/s-abonner/{key}', function($data) {

		// La première livraison que le client avait choisie, quand il revient du règlement
		\pass\OfferLib::fillPublicStart($data->eOffer, GET('startAt', '?string'));

		if($data->isLogged === FALSE) {

			$data->eUser = \user\UserLib::getNew();
			$data->eUser['roleCustomer'] = TRUE;
			$data->eUser['type'] = \user\User::PRIVATE;

			\user\ConnectionLib::loadSignUp($data);

			throw new ViewAction($data, ':authenticate');

		}

		[$eCustomer, $data->customerRefusal] = \pass\PassLib::getLinkCustomer($data->eUserOnline, $data->eOffer['structure']);

		[$data->ePassRunning, $data->refusal] = \pass\PassLib::fillPublicByCustomer($data->eOffer, $eCustomer, GET('startAt', '?string'), $data->customerRefusal);

		throw new ViewAction($data);

	})
	->get('/s-abonner/{key}/paiement', function($data) {

		\user\ConnectionLib::checkLogged();

		$url = \pass\OfferShareUi::url($data->eOffer);

		[$eCustomer, $customerRefusal] = \pass\PassLib::getLinkCustomer($data->eUserOnline, $data->eOffer['structure']);

		$startAt = GET('startAt', '?string');

		\pass\OfferLib::fillPublicStart($data->eOffer, $startAt);

		[, $refusal] = \pass\PassLib::fillPublicByCustomer($data->eOffer, $eCustomer, $startAt);

		// La page de l'offre porte le refus
		if(
			$customerRefusal !== NULL or
			$refusal !== NULL
		) {
			throw new RedirectAction($url);
		}

		if($data->eOffer['publicStart'] !== $startAt) {
			throw new RedirectAction($url.'?error=pass\\Pass::startAt.closed');
		}

		// L'abonnement tel que l'envoi l'écrira
		$data->ePass = new \pass\Pass([
			'structure' => $data->eOffer['structure'],
			'offer' => $data->eOffer,
			'startAt' => $startAt,
			'transferAccount' => NULL,
		]);

		\pass\PassLib::fillConditions($data->ePass);

		foreach($data->ePass['cPayment'] as $ePayment) {
			$ePayment['missing'] = $ePayment['amount'];
		}

		throw new ViewAction($data);

	})
	->post('/s-abonner/{key}:doCreate', function($data) {

		$url = \pass\OfferShareUi::url($data->eOffer);

		// L'adresse de l'envoi ne s'ouvre pas en lecture : la connexion ramène à l'offre
		\user\ConnectionLib::checkLogged(\Lime::getHostUrl().$url);

		// Tout se juge avant le frein, le compte et la fiche client : un envoi refusé n'en laisse aucune trace
		[$eCustomer, $customerRefusal] = \pass\PassLib::getLinkCustomer($data->eUserOnline, $data->eOffer['structure']);

		if($customerRefusal !== NULL) {
			throw new FailAction($customerRefusal);
		}

		// Avant la première livraison : l'abonnement du client, en cours ou sans date après lui, est le refus que la page de
		// l'offre lui dit
		[, $refusal] = \pass\PassLib::fillPublicByCustomer($data->eOffer, $eCustomer, NULL);

		if($refusal !== NULL) {
			throw new RedirectAction($url);
		}

		$ePass = new \pass\Pass([
			'structure' => $data->eOffer['structure'],
			'offer' => $data->eOffer,
			'customer' => $eCustomer,
		]);

		// La page de l'offre porte le refus, celui d'un lien mort compris, et dit en plus ce qui vient de changer
		$onKo = function(FailWatch $fw) use($data, $ePass, $url): void {

			if($fw->has('Pass::startAt.closed')) {
				throw new RedirectAction($url.'?error=pass\\Pass::startAt.closed');
			}

			if($fw->has('Pass::offer.changed')) {
				throw new RedirectAction(\util\HttpUi::setArgument(\pass\OfferShareUi::url($data->eOffer, $ePass['startAt']), 'error', 'pass\\Pass::offer.changed', FALSE));
			}

			throw new RedirectAction($url);

		};

		$fw = new FailWatch();

		$ePass->build(['startAt'], $_POST, new \PropertyList('create', 'shop'));

		$fw->validate(onKo: fn() => throw new RedirectAction($url.'?error=pass\\Pass::startAt.closed'));

		$conditions = [
			'price' => POST('price', 'float'),
			'deliveries' => POST('deliveries', 'int'),
			'payments' => POST('payments', 'int'),
			'fingerprint' => POST('fingerprint'),
		];

		\pass\PassLib::checkLink($ePass, $conditions);

		$fw->validate(onKo: $onKo);

		$propertiesUser = \pass\PassLib::buildUser(
			$data->eUserOnline,
			$data->eUserOnline->hasDeliveryAddress() ? NULL : 'user\User::deliveryAddressMandatory.check',
			$_POST
		);

		$fw->validate();

		if(\pass\PassLib::isLinkThrottled()) {
			throw new FailAction('pass\Pass::throttled');
		}

		if($propertiesUser !== []) {
			\user\UserLib::update($data->eUserOnline, $propertiesUser);
		}

		$ePass['customer'] = \shop\ShopLib::getOrAutocreateCustomer($data->eUserOnline, $data->eOffer['structure']);

		\pass\PassLib::subscribeFromLink($ePass, $conditions);

		$fw->validate(onKo: $onKo);

		throw new RedirectAction($url.'/confirmation');

	});

// L'abonné relit sa confirmation après la fin des ventes, l'offre archivée comprise : le jeton désigne l'offre, sans la garde
// de `getByKey()`, et seul un abonnement de ce compte ouvre la page
new Page(function($data) use($getDead) {

		$data->eOffer = \pass\OfferLib::getUnjudgedByKey(GET('key'));

		if(
			$data->eOffer->empty() or
			\pass\PassSetting::isProducerActive($data->eOffer['structure']) === FALSE
		) {
			throw $getDead($data);
		}

		\user\ConnectionLib::checkLogged();

		\structure\StructureLib::connectDatabase($data->eOffer['structure']);

	})
	->get('/s-abonner/{key}/confirmation', function($data) {

		$eCustomer = \selling\CustomerLib::getByUserAndStructure($data->eUserOnline, $data->eOffer['structure']);

		$data->ePass = $eCustomer->empty() ? new \pass\Pass() : \pass\PassLib::getLastByCustomer($data->eOffer, $eCustomer);

		if($data->ePass->empty()) {
			throw new NotExistsAction();
		}

		$data->eSale = \selling\SaleLib::getById($data->ePass['sale']);
		$data->eSale['shopPoint'] = \shop\PointLib::getById($data->eSale['shopPoint']);

		$data->cDelivery = \pass\DeliveryLib::getByPass($data->ePass);

		// Ce qu'il reste à régler, et comment
		\pass\PassLib::fillPaymentWay($data->ePass);
		\pass\PaymentLib::fill($data->ePass);
		\pass\PaymentLib::fillSettledByPasses(new Collection([$data->ePass['id'] => $data->ePass]));

		throw new ViewAction($data);

	});

/**
 * Le bloc de l'offre sur le site internet du producteur (`\pass\OfferShareUi::website()`), que tout visiteur de ce site
 * demande. La réponse est la même pour tous : elle ne lit ni compte ni client. La base de la structure ne s'ouvre que pour
 * une offre à montrer, le temps de lire ses exercices et ses cahiers (`OfferLib::getSaleLock()`). Un refus ne
 * répond rien, qu'il vienne du lien ou d'une cible que `toFqn()` changerait, jugée avant lui.
 */
new Page()
	->get('/s-abonner/{key}/embed.js', function($data) {

		$target = GET('target');

		$eOffer = ($target !== '' and toFqn($target) === $target) ? \pass\OfferLib::getByKey(GET('key')) : new \pass\Offer();

		if($eOffer->empty()) {
			throw new DataAction('', 'application/javascript');
		}

		throw \website\WidgetLib::getScriptAction($target, new \pass\WidgetUi()->getOffer($eOffer));

	});
?>

<?php
/**
 * La souscription en ligne d'une offre d'abonnement, sur la boutique qui la vend (`Offer.shops`) : connexion,
 * première livraison et point, puis choix du règlement. L'avis d'un paiement par carte fait naitre l'abonnement
 * (`ShopObserverLib::salePaid()`), comme la confirmation d'un virement ou d'un règlement avec le producteur
 * (`PassLib::confirmBasket()`). Ni le client ni la vente ne viennent de la requête : le client est celui de
 * l'utilisateur connecté, la vente son panier pour cette offre (`PassLib::getBasket()`).
 */
new Page(function($data) {

		$data->eShop = \shop\ShopPublicLib::getByAddress(GET('fqn'), NULL);

		// L'hôte d'abord : sous un nom qui n'est pas le sien, une boutique fermée est introuvable comme les autres
		\shop\ShopLib::validateHost($data->eShop);

		if(
			$data->eShop->empty() or
			$data->eShop->acceptPublicRead() === FALSE or
			$data->eShop['type'] !== \shop\Shop::PRIVATE or
			$data->eShop['shared']
		) {
			throw new NotExistsAction();
		}

		$data->eShop['structure'] = \structure\StructureLib::getById($data->eShop['structure']);

		if(\pass\PassSetting::isProducerActive($data->eShop['structure']) === FALSE) {
			throw new NotExistsAction();
		}

		$data->eUserShop = \shop\ShopLib::getUser();
		$data->eCustomer = \selling\CustomerLib::getByUserAndStructure($data->eUserShop, $data->eShop['structure']);

		if($data->eShop->canCustomerRead($data->eCustomer) === FALSE) {
			throw new NotAllowedAction();
		}

		\structure\StructureLib::connectDatabase($data->eShop['structure']);

		$data->eShop['ccPoint'] = \shop\PointLib::getByStructure($data->eShop['structure']);

		\shop\ShopPublicLib::applyCustomize($data->eShop);
		\shop\ShopPublicLib::applyDesign($data->eShop);

		// L'offre est relue parmi celles que la boutique vend aujourd'hui, avec ses premières livraisons possibles
		$data->eOffer = \pass\OfferLib::getPublicByShop($data->eShop)->find(fn(\pass\Offer $eOffer) => $eOffer['id'] === GET('offer', 'int'), limit: 1, default: new \pass\Offer());

		if($data->eOffer->empty()) {
			$data->eSale = new \selling\Sale();
		} else {

			$data->eSale = \pass\PassLib::getBasket($data->eOffer, $data->eShop, $data->eCustomer);

			if($data->eSale->notEmpty()) {

				$data->eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($data->eSale);

				// « Modifier l'abonnement » retrouve la première livraison du panier
				\pass\OfferLib::fillPublicStart($data->eOffer, $data->eSale['deliveredAt']);

			}

		}

	})
	->get('/shop/public/{fqn}/abonnement/{offer}', function($data) {

		if($data->eOffer->empty()) {
			throw new ViewAction($data, ':unavailable');
		}

		if($data->isLogged === FALSE) {

			$data->eUser = \user\UserLib::getNew();
			$data->eUser['roleCustomer'] = TRUE;
			$data->eUser['type'] = \user\User::PRIVATE;

			\user\ConnectionLib::loadSignUp($data);

			throw new ViewAction($data, ':authenticate');

		}

		// Jugé comme à l'envoi, avant que le formulaire s'ouvre
		[$eCustomer, $data->customerRefusal] = \pass\PassLib::getShopCustomer($data->eCustomer, $data->eUserShop, $data->eShop['structure']);

		// Un client n'a qu'un abonnement en cours par offre (`Pass::isRunning()`), comme quand le producteur l'abonne : le
		// refus se dit avant le formulaire, et non après le paiement, que rien ne refuse plus (`PassLib::subscribeFromSale()`).
		// Il se déduit de l'abonnement affiché : lus l'un après l'autre, une livraison faite entre les deux les séparerait
		[$data->ePassRunning, $data->refusal] = \pass\PassLib::fillPublicByCustomer($data->eOffer, $eCustomer, $data->eSale->empty() ? NULL : $data->eSale['deliveredAt'], $data->customerRefusal);

		$data->cPoint = $data->eShop['hasPoint'] ? \shop\PointLib::getUpcomingByShop($data->eShop) : new Collection();

		// Et son point, tant que la boutique le propose encore
		$ePointBasket = $data->eSale->empty() ? new \shop\Point() : $data->eSale['shopPoint'];
		$data->ePointSelected = ($ePointBasket->notEmpty() and $data->cPoint->offsetExists($ePointBasket['id'])) ? $data->cPoint[$ePointBasket['id']] : new \shop\Point();

		// Rangés par type, comme les attend le choix du point de la boutique (`\shop\PointUi::getField()`)
		$data->ccPoint = $data->cPoint->reindex('type');

		throw new ViewAction($data);

	})
	->post('/shop/public/{fqn}/abonnement/{offer}:doCreate', function($data) {

		\user\ConnectionLib::checkLogged();

		if($data->eOffer->empty()) {
			throw new FailAction('pass\Pass::offer.unavailable');
		}

		// Les conditions de vente se demandent comme au panier de la boutique
		if(
			$data->eShop['terms'] and
			$data->eShop['termsField'] and
			POST('terms', 'bool') === FALSE
		) {
			throw new FailAction('shop\Sale::terms');
		}

		// Avant la fiche client : un compte refusé n'en laisse pas une dans la structure
		[, $customerRefusal] = \pass\PassLib::getShopCustomer($data->eCustomer, $data->eUserShop, $data->eShop['structure']);

		if($customerRefusal !== NULL) {
			throw new FailAction($customerRefusal, ['structure' => $data->eShop['structure'], 'shop' => $data->eShop]);
		}

		$eCustomer = \shop\ShopLib::getOrAutocreateCustomer($data->eUserShop, $data->eShop['structure']);

		[, $refusal] = \pass\PassLib::fillPublicByCustomer($data->eOffer, $eCustomer, NULL);

		// Une page ouverte avant que la dernière date se ferme : celle de l'offre dit au client qu'aucune ne suit la sienne
		if($refusal === 'last') {
			throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $data->eOffer));
		}

		if($refusal !== NULL) {
			throw new FailAction('pass\Pass::'.\pass\Pass::getShopRefusal($refusal));
		}

		$ePass = new \pass\Pass([
			'structure' => $data->eShop['structure'],
			'offer' => $data->eOffer,
			'customer' => $eCustomer,
		]);

		$fw = new FailWatch();

		$ePass->build(['startAt'], $_POST, new \PropertyList('create', 'shop'));

		// Le point, quand la page en propose (`getUpcomingByShop()`), se construit sur une vente de la boutique sans date,
		// que l'étape `shopPoint.available` borne à ces mêmes points. Sans point posté, le refus est celui de la
		// souscription, pas le message du panier de la boutique.
		$eSalePoint = new \selling\Sale([
			'structure' => $data->eShop['structure'],
			'shop' => $data->eShop,
			'shopDate' => new \shop\Date(),
			'shopPoint' => new \shop\Point(),
		]);

		if(
			$data->eShop['hasPoint'] and
			\shop\PointLib::getUpcomingByShop($data->eShop)->notEmpty()
		) {

			if(POST('shopPoint', '?int') === NULL) {
				Fail::log('pass\Pass::shopPoint.check');
			} else {
				$eSalePoint->build(['shopPoint'], $_POST, new \PropertyList('create'));
			}

		}

		// Ce que la boutique demande pour une commande, et qui s'enregistre comme elle sur le compte : un téléphone, et une
		// adresse pour une livraison à domicile
		$addressMissing = (
			$eSalePoint['shopPoint']->notEmpty() and
			$eSalePoint['shopPoint']['type'] === \shop\Point::HOME and
			$data->eUserShop->hasDeliveryAddress() === FALSE
		);

		$propertiesUser = \pass\PassLib::buildUser($data->eUserShop, $addressMissing ? 'selling\Sale::address.check' : NULL, $_POST);

		$fw->validate();

		if($propertiesUser !== []) {
			\user\UserLib::update($data->eUserShop, $propertiesUser);
		}

		// Le panier précédent porte une page de carte dont Stripe ne dit pas si elle a été payée : aucun nouveau panier
		try {
			$eSale = \pass\PassLib::createBasket($ePass, $data->eShop, $eSalePoint['shopPoint'], $data->eUserShop);
		} catch(\payment\PartnerCheckoutUnknownException $e) {
			\dev\ErrorPhpLib::handle($e);
			throw new FailAction('shop\Shop::payment.unverified', ['partner' => $e->getPartner()]);
		}

		throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $data->eOffer, $eSale->empty() ? '/confirmation' : '/paiement'));

	})
	->get('/shop/public/{fqn}/abonnement/{offer}/paiement', function($data) {

		\user\ConnectionLib::checkLogged();

		if($data->eOffer->empty()) {
			throw new ViewAction($data, ':unavailable');
		}

		if($data->eSale->empty()) {
			throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $data->eOffer, '/confirmation'));
		}

		// Une page de carte payée dont l'avis n'est pas arrivé ne se paie pas une seconde fois
		if(\payment\PaymentOnlineLib::getWaitingCheckoutStatus($data->eSale) !== NULL) {
			throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $data->eOffer, '/confirmation'));
		}

		[, $customerRefusal] = \pass\PassLib::getShopCustomer($data->eCustomer, $data->eUserShop, $data->eShop['structure']);

		[, $refusal] = \pass\PassLib::fillPublicByCustomer($data->eOffer, $data->eSale['customer'], $data->eSale['deliveredAt']);

		// Désactivé ou plus un particulier depuis ce panier, ou abonné depuis, par le producteur ou sur une autre boutique : la
		// page de l'offre porte le refus. Après le renvoi d'une page payée, dont le client attend la confirmation et non un refus
		if(
			$customerRefusal !== NULL or
			$refusal !== NULL
		) {
			throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $data->eOffer));
		}

		// Fermée depuis le panier, ou passée minuit, la première livraison choisie n'est plus celle que l'offre propose
		// (`OfferLib::fillPublicStart()`) : la page dirait les livraisons d'une autre
		if(
			$data->eOffer->isCount() === FALSE and
			$data->eOffer['publicStart'] !== $data->eSale['deliveredAt']
		) {
			throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $data->eOffer).'?error=pass\\Pass::startAt.closed');
		}

		[$data->payments, $data->cardMinimum] = \pass\PassLib::getShopPayments($data->eShop, $data->eSale);

		// L'échéancier que la confirmation écrira, en autant d'échéances que l'offre et la vente en permettent
		$dates = $data->eOffer->isCount() ? [] : \pass\OfferLib::getDates($data->eOffer, $data->eSale['deliveredAt']);
		$deliveries = $data->eOffer->isCount() ? $data->eOffer['deliveries'] : count($dates);

		$data->cPayment = \pass\PaymentLib::build(new \pass\Pass([
			'structure' => $data->eShop['structure'],
			'offer' => $data->eOffer,
			'price' => $data->eSale['priceIncludingVat'],
			'deliveries' => $deliveries,
		]), \pass\PaymentLib::getNumber($data->eOffer, $deliveries, $data->eSale['priceIncludingVat']), $dates);

		throw new ViewAction($data);

	})
	->post('/shop/public/{fqn}/abonnement/{offer}:doCreatePayment', function($data) {

		\user\ConnectionLib::checkLogged();

		if($data->eOffer->empty()) {
			throw new FailAction('pass\Pass::offer.unavailable');
		}

		$url = \pass\SubscribeUi::url($data->eShop, $data->eOffer);

		// Confirmée dans un autre onglet, ou par un premier envoi : la confirmation dit au client où elle en est
		if($data->eSale->empty()) {
			throw new RedirectAction($url.'/confirmation');
		}

		// Un envoi sans mode, d'une page ouverte avant que le client ait à choisir, ne vaut jamais un règlement avec le
		// producteur
		$payment = POST('payment', [\payment\MethodLib::ONLINE_CARD, \payment\MethodLib::TRANSFER, \pass\Offer::DIRECT]);

		if($payment === NULL) {
			throw new RedirectAction($url.'/paiement');
		}

		// Un autre onglet a remplacé le panier que le client lisait
		if($data->eSale['id'] !== POST('sale', '?int')) {
			throw new RedirectAction($url.'/paiement?error=pass\\Pass::offer.changed');
		}

		[$payments] = \pass\PassLib::getShopPayments($data->eShop, $data->eSale);

		if(in_array($payment, $payments, TRUE) === FALSE) {
			throw new RedirectAction($url.'/paiement?error=pass\\Pass::payment.removed');
		}

		// La page qui porte le refus : le choix du règlement quand lui seul a changé, l'offre sinon. L'abonnement que le
		// client a déjà s'y dit avec son lien, sans message en plus
		$onRefusal = function(FailWatch $fw) use($url): void {

			if($fw->has('Pass::offer.unavailable')) {
				return;
			}

			if($fw->has('Pass::payments.changed')) {
				throw new RedirectAction($url.'/paiement?error=pass\\Pass::payments.changed');
			}

			foreach(['startAt.closed', 'offer.changed'] as $refusal) {
				if($fw->has('Pass::'.$refusal)) {
					throw new RedirectAction($url.'?error=pass\\Pass::'.$refusal);
				}
			}

			throw new RedirectAction($url);

		};

		$fw = new FailWatch();

		if($payment !== \payment\MethodLib::ONLINE_CARD) {

			// Une page de carte ouverte plus tôt sur ce panier a pu être payée : la souscription attend la réponse de Stripe
			try {
				\pass\PassLib::confirmBasket($data->eSale, $data->eOffer, $payment, POST('payments', 'int'));
			} catch(\payment\PartnerCheckoutUnknownException $e) {
				\dev\ErrorPhpLib::handle($e);
				throw new FailAction('shop\Shop::payment.unverified', ['partner' => $e->getPartner()]);
			}

			$fw->validate(onKo: $onRefusal);

			throw new RedirectAction($url.'/confirmation');

		}

		try {
			$urlCard = \pass\PassLib::createCardPayment($data->eSale, $data->eOffer, $url.'/confirmation', $url.'/paiement');
		} catch(Exception $e) {

			if($e instanceof Action) {
				throw $e;
			}

			\dev\ErrorPhpLib::handle($e);

			// La page de la tentative précédente a pu être payée : un nouveau paiement risquerait un second débit
			if($e instanceof \payment\PartnerCheckoutUnknownException) {
				throw new FailAction('shop\Shop::payment.unverified', ['partner' => $e->getPartner()]);
			}

			throw new FailAction('pass\Pass::payment.create');

		}

		$fw->validate(onKo: $onRefusal);

		throw new RedirectAction($urlCard ?? $url.'/confirmation');

	})
	->post('/shop/public/{fqn}/abonnement/{offer}:doCancel', function($data) {

		\user\ConnectionLib::checkLogged();

		// Confirmée dans un autre onglet, la souscription ne s'abandonne plus. Une offre qui n'est plus en vente n'en rend
		// pas le panier, qui expire seul
		if($data->eSale->empty()) {

			$eSale = \pass\PassLib::getLastFromShop(GET('offer', 'int'), $data->eShop, $data->eCustomer);

			throw new RedirectAction(($eSale->notEmpty() and $eSale['pass']->notEmpty()) ?
				\pass\SubscribeUi::url($data->eShop, new \pass\Offer(['id' => GET('offer', 'int')]), '/confirmation') :
				\shop\ShopUi::url($data->eShop));

		}

		// Stripe ne dit pas si la page de carte a été payée : la souscription reste en attente, et le client recommence
		// quand Stripe répond
		try {
			$canceled = \pass\PassLib::cancelBasket($data->eSale);
		} catch(\payment\PartnerCheckoutUnknownException $e) {
			\dev\ErrorPhpLib::handle($e);
			throw new FailAction('pass\Pass::basketCancel.unverified', ['partner' => $e->getPartner()]);
		}

		if($canceled === FALSE) {
			throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $data->eOffer, '/confirmation'));
		}

		throw new RedirectAction(\shop\ShopUi::url($data->eShop));

	})
	->get('/shop/public/{fqn}/abonnement/{offer}/confirmation', function($data) {

		\user\ConnectionLib::checkLogged();

		// La dernière souscription du client à cette offre sur la boutique. Annulée par la structure sans abonnement né,
		// avec une page de carte payée ou ouverte, le client qui l'a payée l'apprend ; toute autre souscription annulée,
		// résiliée ou abandonnée, laisse la place à la dernière née ou au panier
		$data->eSale = \pass\PassLib::getLastFromShop(GET('offer', 'int'), $data->eShop, $data->eCustomer, withCanceled: TRUE);

		if(
			$data->eSale->notEmpty() and
			$data->eSale['preparationStatus'] === \selling\Sale::CANCELED
		) {

			$data->eSale['checkoutStatus'] = \payment\PaymentOnlineLib::getCheckoutStatusBySale($data->eSale);

			if(
				$data->eSale['pass']->empty() and
				$data->eSale['checkoutStatus'] !== NULL
			) {
				throw new ViewAction($data, ':confirmationCanceled');
			}

			$data->eSale = \pass\PassLib::getLastFromShop(GET('offer', 'int'), $data->eShop, $data->eCustomer);

		}

		if($data->eSale->empty()) {
			throw new RedirectAction(\shop\ShopUi::url($data->eShop));
		}

		if($data->eSale['pass']->notEmpty()) {

			$data->ePass = \pass\PassLib::getById($data->eSale['pass'], \pass\Pass::getSelection());
			$data->cDelivery = \pass\DeliveryLib::getByPass($data->ePass);
			$data->eSale['shopPoint'] = \shop\PointLib::getById($data->eSale['shopPoint']);
			$data->checkoutWaiting = NULL;

			// Ce qu'il reste à régler, et comment
			\pass\PassLib::fillPaymentWay($data->ePass);
			\pass\PaymentLib::fill($data->ePass);
			\pass\PaymentLib::fillSettledByPasses(new Collection([$data->ePass['id'] => $data->ePass]));

		} else if(in_array($data->eSale['preparationStatus'], [\selling\Sale::BASKET, \selling\Sale::EXPIRED], TRUE)) {

			$data->ePass = new \pass\Pass();
			$data->eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($data->eSale);
			$data->checkoutWaiting = \payment\PaymentOnlineLib::getWaitingCheckoutStatus($data->eSale);
			$data->cDelivery = new Collection();

			if($data->checkoutWaiting === NULL) {

				$eOffer = new \pass\Offer(['id' => GET('offer', 'int')]);

				if($data->eSale['preparationStatus'] === \selling\Sale::BASKET) {
					throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $eOffer, '/paiement'));
				}

				// L'offre que la boutique ne vend plus le dit seule : la souscription n'est plus à recommencer
				throw new RedirectAction(\pass\SubscribeUi::url($data->eShop, $eOffer).($data->eOffer->empty() ? '' : '?error=pass\\Pass::basket.expired'));

			}

		} else {
			throw new RedirectAction(\shop\ShopUi::url($data->eShop));
		}

		throw new ViewAction($data);

	});
?>

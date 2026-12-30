<?php
/**
 * La souscription en ligne que le client abandonne depuis son espace client, avant de l'avoir confirmée. Seul le client
 * de la vente y passe (`Sale::canCustomer()`), et la vente se relit parmi ses souscriptions en attente
 * (`PassLib::getBasketByUser()`) : une vente qui a quitté le panier est introuvable, sauf confirmée dans un autre onglet,
 * dont l'abonnement ne s'abandonne plus.
 */
new Page(function($data) {

		\user\ConnectionLib::checkLogged();

		$eSale = \selling\SaleLib::getById(POST('id'), ['id', 'customer' => ['user'], 'profile', 'structure', 'shop' => ['fqn', 'structure'], 'pass' => ['offer']])->validate('canCustomer');

		$data->eSale = \pass\PassLib::getBasketByUser($data->eUserOnline, $eSale);

		if($data->eSale->empty()) {

			if(
				$eSale['shop']->notEmpty() and
				$eSale['pass']->notEmpty() and
				\pass\PassSetting::isActive($eSale['structure'])
			) {
				throw new RedirectAction(\pass\SubscribeUi::url($eSale['shop'], $eSale['pass']['offer'], '/confirmation'));
			}

			throw new NotExistsAction();

		}

	})
	->post('doCancel', function($data) {

		// Une page de carte payée entre-temps garde la vente : l'avis fera naître l'abonnement, que la confirmation attend
		try {
			$canceled = \pass\PassLib::cancelBasket($data->eSale);
		} catch(\payment\PartnerCheckoutUnknownException $e) {
			\dev\ErrorPhpLib::handle($e);
			throw new FailAction('pass\Pass::basketCancel.unverified', ['partner' => $e->getPartner()]);
		}

		if($canceled === FALSE) {
			throw new RedirectAction(\pass\SubscribeUi::url($data->eSale['shop'], $data->eSale['eOffer'], '/confirmation'));
		}

		throw new ReloadAction('pass', 'Pass::basketCanceled');

	});
?>

<?php
new \payment\LinkPage()
	->getCreateElement(function($data) {

		if(input_exists('sale')) {
			$data->eElement = \selling\SaleLib::getById(INPUT('sale'))->validate('canWrite');
			// Le panneau ne s'ouvre hors de la cagnotte d'un abonnement que d'après le mode de règlement de son offre
			\pass\PaymentLib::fillPaymentMode(new \Collection([$data->eElement]));
		} else if(input_exists('invoice')) {
			$data->eElement = \selling\InvoiceLib::getById(INPUT('invoice'))->validate('canWrite');
		} else {
			throw new NotExistsAction();
		}

		return new \payment\Link([
			'structure' => $data->eElement['structure']
		]);

	})
	->create(function($data) {

		// Comme à la création du lien (`LinkLib::create()`)
		$data->eElement->validate('acceptDisplayPaymentLink', 'acceptPaymentUncovered');
		$data->eElement->validate('acceptPaymentOutsideDebit', onFail: fn() => throw new FailAction('payment\Link::cardAwaited'));

		$data->cLink = \payment\LinkLib::getByElement($data->eElement);
		$data->partners = \payment\LinkLib::getPartners($data->eElement['structure']);
		$data->sumupReconnect = \payment\PartnerLib::acceptReconnect($data->eElement['structure'], \payment\Link::SUMUP);
		$data->sumupLinkPayable = \payment\PartnerLib::isLinkPayable($data->eElement['structure'], \payment\Link::SUMUP);

		// Une facture finale déduit ses acomptes de son net et un abonnement les avoirs de ses livraisons, qu'un lien ne doit
		// pas faire payer une seconde fois
		$data->eElement['remaining'] = \payment\PaymentTransactionLib::getRemainingByElement($data->eElement);
		$data->eElement['linkAmount'] = \payment\PaymentTransactionLib::getNextByElement($data->eElement);

		$data->origin = GET('origin', ['pass']);

		throw new ViewAction($data);

	})
	->doCreate(function($data) {

		$eElement = $data->e->getElement();

		if(POST('origin') === 'pass') {

			$ePass = \payment\PaymentPageLib::getPass($eElement);

			if($ePass->notEmpty()) {
				throw new RedirectAction(\pass\PassUi::url($ePass).'?success=payment\\Link::created', httpStatus: 'HTTP/1.1 302 Found');
			}

		}

		if($data->e['source'] === \payment\Link::INVOICE) {
			$url = '/facture/'.$eElement['id'];
		} else if($data->e['source'] === \payment\Link::SALE) {
			$url = '/vente/'.$eElement['id'];
		}

		throw new RedirectAction($url.'?success=payment\\Link::created');

	})
	->doDelete(fn($data) => throw new ReloadAction( 'payment', 'Link::deleted'))
	->write('doSend', function($data) {

		$fw = new \FailWatch();

		\payment\LinkLib::sendToClient($data->e);

		$fw->validate();

		throw new ReloadAction( 'payment', 'Link::sent');

	}, addValidate: ['acceptSend'])
	->read('success', function($data) {

		throw new ViewAction($data);

	})
;

?>

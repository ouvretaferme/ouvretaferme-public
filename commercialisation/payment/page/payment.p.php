<?php
new \payment\PaymentPage()
	->applyElement(function($data, \payment\Payment $e) {

			$e->expects(['id', 'sale']);

			$e['sale'] = \selling\SaleLib::getById($e['sale']);
			$e['sale']->validate('acceptMarketSaleUpdate');

	})
	->quick(['amountIncludingVat'], addValidate: ['acceptMarketRewrite'], update: fn(\payment\Payment $e, array $properties) => \payment\PaymentLib::updateForMarketSale($e, $properties));

new \payment\PaymentPage()
	->applyElement(function($data, \payment\Payment $e) {

		// Un règlement de facture peut porter une vente, et plusieurs ventes n'en portent aucune : seule la source dit
		// qu'il règle cette vente
		if($e['source'] === \payment\Payment::SALE) {
			$e['sale'] = \selling\SaleLib::getById($e['sale']);
			$e['sale']->validate('acceptPaymentDelete');
		}

	})
	->doDelete(fn($data) => throw new ReloadAction('payment', 'Payment::deleted'), delete: fn(\payment\Payment $e) => \payment\PaymentLib::deleteUnderLock($e));

?>

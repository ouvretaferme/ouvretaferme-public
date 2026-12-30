<?php
// Les fenêtres de la grille de l'import : ce qui empêche d'importer une source d'un mois, et rien d'autre. Elles ne
// font que lire, sauf les règlements : leurs gestes, qui réunissent plusieurs lignes, n'ont pas de route chez la source.

// Il ne reste rien à traiter : la fenêtre laisse la place à la grille, qui a recompté
$showGrid = function($data) {

	$data->url = \preaccounting\PreaccountingUi::urlMonth($data->eStructure, $data->month, $data->eStructure['eFinancialYear']);

	if(\Route::getRequestedWith() === 'ajax') {
		throw new ViewAction($data, ':panelEmpty');
	}

	throw new RedirectAction($data->url);

};

$logCustomers = function(Collection $cCustomer) {

	foreach($cCustomer as $eCustomer) {
		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_IGNORE, [
			'type' => 'customer',
			'label' => $eCustomer['name'],
			'amount' => NULL,
			'date' => NULL,
		]);
	}

};

new Page(function($data) use($showGrid) {

	\structure\StructureLib::load($data, accounting: TRUE);

	$data->eStructure->validate('canManageAccounting');

	if($data->eStructure->usesAccounting() === FALSE) {
		throw new RedirectAction('/comptabilite/parametrer?structure='.$data->eStructure['id']);
	}

	$month = \preaccounting\PurchaseLib::getMonthInFinancialYear($data->eStructure['eFinancialYear'], REQUEST('from', '?string'));

	if($month === NULL) {
		throw new NotExistsAction();
	}

	[$data->from, $data->to] = $month;
	$data->month = substr($data->from, 0, 7);

	if($data->eStructure['eFinancialYear']->acceptAccountingWrite() === FALSE) {
		$showGrid($data);
	}

})
	// Les articles vendus qui attendent un compte, et pour un cahier ce qu'aucun article n'explique
	->get('accounts', function($data) use($showGrid) {

		[$data->type, $data->eRegister] = \preaccounting\SaleAccountLib::readSource(GET('type', '?string'), GET('register', '?string'));

		if($data->type === 'cash') {

			[$data->cItem, $data->cCash, $data->count] = \preaccounting\SaleAccountLib::getMissingCash($data->eStructure, $data->from, $data->eRegister);

			\preaccounting\ImportLib::applyIgnoredReasons($data->cCash);

		} else {
			$data->cItem = \preaccounting\SaleAccountLib::getMissingRows($data->eStructure, $data->type, $data->from, $data->eRegister);
			$data->cCash = new Collection();
			$data->count = \preaccounting\ResumeLib::countReferents($data->cItem);
		}

		if($data->cItem->empty() and $data->cCash->empty()) {
			$showGrid($data);
		}

		\preaccounting\SaleAccountLib::fillProfiles($data->cItem);
		$data->hasProducts = \preaccounting\SaleAccountLib::hasProducts($data->cItem);

		throw new ViewAction($data);

	})
	// Les comptes des cagnottes, que les réglages de la structure donnent, et ses opérations saisies à la main
	->get('walletAccounts', function($data) use($showGrid) {

		$data->eSellingConfiguration = \selling\ConfigurationLib::readByStructure($data->eStructure);

		$cAccount = \account\AccountLib::deferred($data->eStructure, $data->eStructure['eFinancialYear']);

		$data->hasMissingConfiguration = array_any(
			[$data->eSellingConfiguration['walletCustomerAccountNumber'], $data->eSellingConfiguration['walletGiftVoucherAccountNumber']],
			fn($accountNumber) => $cAccount->offsetExists($accountNumber ?? '') === FALSE
		);

		$data->propertiesProposed = \preaccounting\SaleAccountLib::proposeWalletAccounts($data->eSellingConfiguration, $cAccount);

		$cWallet = \preaccounting\ResumeLib::getWallets($data->eStructure, $data->from, $data->to);
		\preaccounting\ImportLib::applyIgnoredReasons($cWallet);

		// Une opération saisie à la main a son propre compte ; les autres attendent ceux des réglages, que le formulaire demande
		$data->cWallet = $cWallet->find(fn($eWallet) => (
			$eWallet['ignoredReason'] === \preaccounting\ImportLib::IGNORED_MISSING_ACCOUNT and
			($data->hasMissingConfiguration === FALSE or $eWallet->acceptUpdateAccount())
		));

		if($data->hasMissingConfiguration === FALSE and $data->cWallet->empty()) {
			$showGrid($data);
		}

		throw new ViewAction($data);

	})
	->get('purchases', function($data) use($showGrid) {

		// Le livre des recettes écrit tout achat au 60 : aucune ligne n'y attend de compte
		if($data->eStructure['eFinancialYear']->isCashReceipts()) {
			$showGrid($data);
		}

		// Les lignes réglées se lisent aussi : une ligne de frais se répartit sur les biens déjà retenus (`getBlocks()`)
		$cLine = \preaccounting\ResumeLib::getMissingAccounts(
			$data->eStructure, 'invoicing', $data->from, $data->to,
			\invoicing\Invoicing::IN,
			withSettled: TRUE
		);

		$data->cLine = \preaccounting\PurchaseLib::getWithoutAccount($cLine);

		if($data->cLine->empty()) {
			$showGrid($data);
		}

		$data->accountLabels = \account\AccountLib::getLabels($data->eStructure, $data->eStructure['eFinancialYear']);
		$data->isNature = \company\CompanySetting::isNatureActive($data->eStructure);

		if($data->isNature) {
			$data->blocks = ['settled' => new Collection()] + \preaccounting\PurchaseLib::getBlocks($cLine);
		} else {
			\preaccounting\PurchaseLib::applyAmounts($data->cLine);
			\preaccounting\PurchaseLib::applyAccountNumbersProposed($data->cLine);
		}

		$data->count = \preaccounting\ResumeLib::countReferents($data->cLine);

		throw new ViewAction($data);

	})
	// Les règlements d'une source que la banque attend, ceux d'un cahier de caisse ayant leur propre ligne
	->get('payments', function($data) use($showGrid) {

		$data->type = GET('type');

		if(in_array($data->type, ['invoice', 'sale', 'wallet'], TRUE) === FALSE) {
			throw new NotExpectedAction('Invalid type');
		}

		$data->cPayment = \preaccounting\PaymentTaskLib::getPayments($data->eStructure, $data->from, $data->to, $data->type);

		if($data->cPayment->empty()) {
			$showGrid($data);
		}

		$data->cPaymentOther = $data->cPayment->find(fn($ePayment) => \preaccounting\PaymentTaskLib::isReconciliable($ePayment) === FALSE);
		$data->cPayment = $data->cPayment->find(fn($ePayment) => \preaccounting\PaymentTaskLib::isReconciliable($ePayment));

		\preaccounting\PaymentTaskLib::fillCashflows($data->eStructure, $data->cPayment);

		$data->cRegister = \cash\RegisterLib::getActive();
		$data->eStructure['cPaymentMethod'] = \cash\RegisterLib::getPaymentMethods($data->eStructure);

		throw new ViewAction($data);

	})
	->post('doReconciliate', function($data) use($logCustomers) {

		$type = POST('type');

		if(in_array($type, ['invoice', 'sale', 'wallet'], TRUE) === FALSE) {
			throw new NotExpectedAction('Invalid type');
		}

		// La même liste que la fenêtre : un règlement traité entre-temps n'y est plus
		$cPayment = \preaccounting\PaymentTaskLib::getPayments($data->eStructure, $data->from, $data->to, $type);

		if($cPayment->empty()) {
			throw new ReloadLayerAction();
		}

		[$cReconciliation, $cPaymentIgnored, $cCustomerIgnored] = \preaccounting\PaymentTaskLib::save(
			$data->eStructure,
			$cPayment->find(fn($ePayment) => \preaccounting\PaymentTaskLib::isReconciliable($ePayment)),
			POST('cashflow', 'array'),
			POST('ignore', 'array')
		);

		foreach($cReconciliation as $eReconciliation) {

			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_RECONCILIATE_DO, [
				'cashflow' => $eReconciliation['cashflow'],
				'reconciliation' => $eReconciliation,
			]);

			\preaccounting\SuggestionLib::deleteBy($eReconciliation['cashflow'], $eReconciliation['invoice']);

		}

		foreach($cPaymentIgnored as $ePayment) {
			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_IGNORE, [
				'type' => 'payment',
				'label' => NULL,
				'amount' => $ePayment['amountIncludingVat'],
				'date' => $ePayment['paidAt'],
			]);
		}

		$logCustomers($cCustomerIgnored);

		if($cReconciliation->notEmpty()) {
			throw new ReloadLayerAction('preaccounting', ($cReconciliation->count() === 1) ? 'Reconciliation::reconciliate' : 'Reconciliation::reconciliateSeveral');
		}

		if($cCustomerIgnored->notEmpty()) {
			throw new ReloadLayerAction('preaccounting', 'Customer::accountingIgnored');
		}

		throw new ReloadLayerAction('preaccounting', ($cPaymentIgnored->count() === 1) ? 'Payment::accountingIgnored' : 'Payment::accountingIgnoredAll');

	})
	->get('sales', function($data) use($showGrid) {

		$data->cSale = ($data->month < \Clock::month()) ?
			\preaccounting\ResumeLib::getUnpaidSales($data->eStructure, $data->from, $data->to) :
			new Collection();

		if($data->cSale->empty()) {
			$showGrid($data);
		}

		\preaccounting\SaleTaskLib::fillMethods($data->eStructure, $data->cSale);

		$data->registersByMethod = \preaccounting\PaymentTaskLib::getRegistersByMethod(\cash\RegisterLib::getActive());

		throw new ViewAction($data);

	})
	->post('doPay', function($data) use($logCustomers) {

		// La même liste que la fenêtre : une vente réglée entre-temps n'y est plus
		$cSale = ($data->month < \Clock::month()) ?
			\preaccounting\ResumeLib::getUnpaidSales($data->eStructure, $data->from, $data->to) :
			new Collection();

		if($cSale->empty()) {
			throw new ReloadLayerAction();
		}

		[$cSalePaid, $cSaleIgnored, $cCustomerIgnored] = \preaccounting\SaleTaskLib::save(
			$data->eStructure,
			$cSale,
			POST('method', 'array'),
			POST('amount', 'array'),
			POST('paidAt', 'array'),
			POST('ignore', 'array')
		);

		foreach($cSaleIgnored as $eSale) {
			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PREACCOUNTING_IGNORE, [
				'type' => 'sale',
				'label' => $eSale['document'],
				'amount' => $eSale['priceIncludingVat'],
				'date' => $eSale['deliveredAt'],
			]);
		}

		$logCustomers($cCustomerIgnored);

		if($cSalePaid->notEmpty()) {
			throw new ReloadLayerAction('preaccounting', ($cSalePaid->count() === 1) ? 'Sale::paid' : 'Sale::paidSeveral');
		}

		if($cCustomerIgnored->notEmpty()) {
			throw new ReloadLayerAction('preaccounting', 'Customer::accountingIgnored');
		}

		throw new ReloadLayerAction('preaccounting', ($cSaleIgnored->count() === 1) ? 'Sale::accountingIgnored' : 'Sale::accountingIgnoredAll');

	})
	// Ce qu'une autre étape retient, chaque ligne avec la sienne
	->get('blocked', function($data) use($showGrid) {

		$summary = \preaccounting\ResumeLib::getImportSummary($data->eStructure);

		$data->cElement = \preaccounting\ImportLib::getBlocked($data->eStructure, $summary['months'][$data->month]);

		if($data->cElement->empty()) {
			$showGrid($data);
		}

		throw new ViewAction($data);

	})
	// Les opérations bancaires que l'historique n'importe pas seul
	->get('bank', function($data) use($showGrid) {

		$data->cCashflow = \preaccounting\BankLib::getUnproposed($data->eStructure, $data->from, $data->to);

		if($data->cCashflow->empty()) {
			$showGrid($data);
		}

		throw new ViewAction($data);

	});
?>

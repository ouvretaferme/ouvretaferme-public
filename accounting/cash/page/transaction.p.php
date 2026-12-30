<?php
new \cash\RegisterPage(function($data) {
	\structure\StructureLib::load($data, accounting: TRUE);
	$data->eStructure->validate('canObserveAccounting');
})
	->write('doRefresh', function($data) {

		$eImport = \cash\TransactionLib::importFrom($data->e, $data->e->getPartner());

		// Un import raté a pu écrire une partie des transactions : l'écran se recharge aussi, sous l'erreur
		if($eImport['status'] === \cash\Import::ERROR) {

			$fw = new FailWatch();

			\Fail::log('cash\Transaction::refresh');

			$data->fw = $fw;
			$data->origin = \Route::getRequestedOrigin();

			throw new ViewAction($data);

		}

		if(\Route::getRequestedOrigin() === 'panel') {
			throw new ReloadLayerAction('cash', 'Transaction::refreshed');
		}

		// Parti d'une fenêtre de la file, le panneau se rouvre sur ce que l'import y laisse
		if(POST('origin') === 'panel') {
			throw new RedirectAction(\structure\StructureUi::urlCash($data->e).'&panel=todo&success=cash\\Transaction::refreshed');
		}

		throw new ReloadAction('cash', 'Transaction::refreshed');

	}, validate: ['canUpdate', 'acceptPartnerImport'])
	->write('doReconciliateProposed', function($data) {

		$until = \cash\Register::POST('until', 'closedAt');

		// Une borne illisible confirmerait toute la file à la place de ce que le panneau montre
		if(post_exists('until') and $until === NULL) {
			throw new NotExpectedAction();
		}

		$reconciled = \cash\TransactionLib::reconciliateProposed($data->e, $cPaymentReconciled, $until);

		$success = \invoicing\OutgoingEventLib::isCashedWaitingConnection($cPaymentReconciled) ?
			'Transaction::reconciliatedProposedWaiting' :
			'Transaction::reconciliatedProposed';

		if(\Route::getRequestedOrigin() === 'panel') {
			throw new ReloadLayerAction('cash', $success, [$reconciled]);
		}

		throw new ReloadAction('cash', $success, [$reconciled]);

	}, validate: ['canUpdate', 'acceptRefresh'])
	->read('reconciliateTransaction', function($data) {

		$ePayment = \payment\PaymentLib::getById(GET('payment', 'int'));

		if($ePayment->empty() or $ePayment['structure']['id'] !== $data->eStructure['id']) {
			throw new NotExpectedAction();
		}

		// Sans demander le droit sur les ventes : la file montre déjà cette vente à qui tient la comptabilité, et l'écarter ne le demande pas
		$ePayment->validate('acceptReconciliate');

		$data->canReconciliate = $ePayment->canWrite();

		[$data->eSuggestion, $data->cTransaction] = \cash\TodoLib::getFacingByPayment($data->e, $ePayment);
		$data->origin = GET('origin', ['panel']);
		$data->gapMax = (float)$data->eStructure->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'];

		// Chaque transaction proposée s'écrit à sa propre date, que rien ne borne à l'année du règlement
		foreach($data->cTransaction as $eTransaction) {
			$eTransaction['isCashReceipts'] = \cash\RegisterLib::isCashReceiptsByDate($data->e, substr($eTransaction['date'], 0, 10));
		}

		throw new ViewAction($data);

	}, validate: ['canUpdate', 'acceptRefresh']);

new \cash\TransactionPage(function($data) {
	\structure\StructureLib::load($data, accounting: TRUE);
	$data->eStructure->validate('canObserveAccounting');
})
	->read('reconciliate', function($data) {

		$data->partial = ((bool)GET('partial') and $data->e->acceptPartial());

		$data->cPayment = \cash\TransactionLib::getReconciliablePayments($data->e);
		$data->cElement = \cash\TransactionLib::getReconciliableElements($data->e, $data->cPayment);
		$data->cElementPartial = $data->partial ? \cash\TransactionLib::getReconciliableElements($data->e, new Collection(), TRUE) : new Collection();
		$data->gapMax = (float)$data->eStructure->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'];
		$data->isCashReceipts = \cash\RegisterLib::isCashReceiptsByDate($data->e['register'], substr($data->e['date'], 0, 10));

		foreach($data->cPayment as $ePayment) {
			$ePayment['gapBeyond'] = (abs($ePayment['gap']) > $data->gapMax);
		}

		$data->payment = GET('payment', '?int');
		$data->ePaymentSelected = $data->cPayment->find(fn($ePayment) => $ePayment['id'] === $data->payment, limit: 1, default: new \payment\Payment());
		$data->origin = GET('origin', ['panel']);
		$data->e['ePaymentMemorized'] = \cash\TransactionLib::getPaymentMemorized($data->e);

		$data->shared = $data->ePaymentSelected->empty() ? 0 : \cash\TodoLib::countProposedElsewhere($data->e, $data->ePaymentSelected);

		$data->groupable = (
			$data->e->acceptReconciliateGroup() and
			\cash\TransactionLib::getGroupCandidates($data->e)[0]->notEmpty()
		);

		throw new ViewAction($data);

	}, addValidate: ['canWrite', 'acceptReconciliateManually'])
	->read('reconciliateGroup', function($data) {

		[$data->cPayment, $data->cTransaction] = \cash\TransactionLib::getGroupCandidates($data->e);

		// Une seule vente candidate se choisit d'office
		$payment = GET('payment', 'int', $data->cPayment->count() === 1 ? $data->cPayment->first()['id'] : 0);

		$data->ePaymentSelected = $data->cPayment->find(fn($ePayment) => $ePayment['id'] === $payment, limit: 1, default: new \payment\Payment());

		// La transaction qui ouvre le panneau est cochée d'office, et peut ensuite ne plus l'être
		$transactions = GET('transactions', 'int[]', get_exists('chosen') ? [] : [$data->e['id']]);

		foreach($data->cTransaction as $eTransaction) {
			$eTransaction['checked'] = in_array($eTransaction['id'], $transactions, TRUE);
		}

		$cTransactionChecked = $data->cTransaction->find(fn($eTransaction) => $eTransaction['checked']);

		$data->group = [
			'count' => $cTransactionChecked->count(),
			'sum' => round($cTransactionChecked->sum('amount'), 2),
			'gap' => NULL,
			'gapBeyond' => FALSE,
			'gapRefused' => FALSE,
			'accepted' => FALSE,
		];

		$data->gapMax = \cash\TransactionLib::getGroupGapMax();
		$data->isCashReceipts = \cash\RegisterLib::isCashReceiptsByDate($data->e['register'], substr($data->e['date'], 0, 10));

		if($data->ePaymentSelected->notEmpty()) {
			$data->group['gap'] = \cash\TransactionLib::getGroupGap($data->ePaymentSelected, $cTransactionChecked);
			$data->group['gapBeyond'] = (abs($data->group['gap']) > $data->gapMax);
			$data->group['gapRefused'] = (\cash\TransactionLib::acceptGroupGap($data->ePaymentSelected, $cTransactionChecked, $data->isCashReceipts) === FALSE);
			$data->group['accepted'] = (\cash\TransactionLib::acceptGroup($data->ePaymentSelected, $cTransactionChecked) and $data->group['gapRefused'] === FALSE);
		}

		$data->origin = GET('origin', ['panel']);

		// Une seule transaction cochée peut encore aller à une autre vente ou au cahier
		$data->eTransactionAlone = ($cTransactionChecked->count() === 1) ?
			\cash\TransactionLib::getWaiting($data->e['register'], [$cTransactionChecked->first()['id']])->first() :
			new \cash\Transaction();

		$data->eSuggestion = $data->ePaymentSelected->empty() ? new \payment\Payment() : \cash\TodoLib::getSale($data->e['register'], $data->ePaymentSelected);

		if($data->eSuggestion->notEmpty() and $data->eSuggestion['isIgnored']) {
			$data->eSuggestion = new \payment\Payment();
		}

		throw new ViewAction($data);

	}, addValidate: ['canWrite', 'acceptReconciliateGroup'])
	->write('doReconciliateGroup', function($data) {

		$eTransactionHead = \cash\TransactionLib::reconciliateGroup($data->e, POST('payment', 'int'), POST('transactions', 'int[]', []));

		// Après le rapprochement, jamais dedans, comme pour une seule transaction
		\cash\TransactionLib::importInCash($eTransactionHead);

		$cTransactionGroup = \cash\TransactionLib::getPaying($eTransactionHead);

		foreach($cTransactionGroup as $eTransaction) {
			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASH_TRANSACTION_RECONCILIATE, $eTransaction);
		}

		// L'encaissement d'une facture électronique qui attend la connexion à la plateforme se dit à la place du succès
		[$package, $success] = \invoicing\OutgoingEventLib::isCashedWaitingConnection(new \Collection([$eTransactionHead['payment']])) ?
			['invoicing', 'Event::cashedWaiting'] :
			['cash', 'Transaction::reconciliatedGroup'];

		if(POST('origin') === 'panel') {
			throw new RedirectAction(\structure\StructureUi::urlCash($data->e['register']).'&panel=todo&success='.$package.'\\'.$success);
		}

		throw new ReloadAction($package, $success);

	}, addValidate: ['acceptReconciliateGroup'])
	->write('doReconciliateManually', function($data) {

		$partial = ((bool)POST('partial') and $data->e->acceptPartial());

		if(post_exists('payment')) {

			$ePayment = \cash\TransactionLib::getReconciliablePayment($data->e, POST('payment', 'int'), $partial)
				->validate('canWrite', 'acceptReconciliate');

			\cash\TransactionLib::reconciliate($data->e, $ePayment, ePass: \cash\TransactionLib::getPassByPayment($ePayment), alone: TRUE);

		} else {

			$source = POST('source', [\cash\Cash::SELL_SALE, \cash\Cash::SELL_INVOICE, \cash\Cash::INVOICING], fn() => throw new NotExpectedAction());
			$element = POST('element', 'int', fn() => throw new NotExpectedAction());

			$eElement = \cash\TransactionLib::getReconciliableElement($data->e, $source, $element, $partial);

			if($eElement->empty()) {
				throw new NotExpectedAction();
			}

			\cash\TransactionLib::reconciliateWithElement($data->e, $source, $eElement);

		}

		// Après le rapprochement, jamais dedans : l'écriture est une conséquence rattrapable, alors
		// que défaire le rapprochement perdrait le lien que l'utilisateur vient d'établir
		\cash\TransactionLib::importInCash($data->e);

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASH_TRANSACTION_RECONCILIATE, $data->e);

		// L'encaissement d'une facture électronique qui attend la connexion à la plateforme se dit à la place du succès
		[$package, $success] = \invoicing\OutgoingEventLib::isCashedWaitingConnection(new \Collection([$data->e['payment']])) ?
			['invoicing', 'Event::cashedWaiting'] :
			['cash', 'Transaction::reconciliated'];

		// Parti de la file, le rapprochement y ramène : le panneau se rouvre sur ce qui reste à traiter
		if(POST('origin') === 'panel') {
			throw new RedirectAction(\structure\StructureUi::urlCash($data->e['register']).'&panel=todo&success='.$package.'\\'.$success);
		}

		throw new ReloadAction($package, $success);

	}, addValidate: ['acceptReconciliateManually'])
	// Pas d'`acceptCancelReconciliation` en validate : elle attend `cCash`, qu'aucune sélection de page ne
	// charge, et `expects()` lèverait au lieu de refuser. La garde reste au Lib, sous sa transaction.
	->write('doCancelReconciliation', function($data) {

		\cash\TransactionLib::cancelReconciliation($data->e);

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASH_TRANSACTION_CANCEL, $data->e);

		// Depuis la page de l'opération, que l'annulation retire du cahier, le geste ramène au mois, à la place de la
		// page dans l'historique, qu'un retour arrière redemanderait sinon
		if(POST('origin') === 'operation') {
			throw new RedirectAction(\cash\CashUi::getMonthUrl($data->e['register'], $data->e['date']).'&success=cash\\Transaction::reconciliationCanceled', 'replace');
		}

		throw new ReloadAction('cash', 'Transaction::reconciliationCanceled');

	})
	->read('reconciliateCashflow', function($data) {

		$data->cCashflow = \cash\TransactionLib::getCashflowsToReconciliateLate($data->e);
		$data->cCashflowTaken = \cash\TransactionLib::getCashflowsTaken($data->e);

		foreach($data->cCashflowTaken as $eCashflow) {
			$eCashflow['cCashflowUnlinked'] = \journal\OperationLib::getCashflowsForUnlink($eCashflow);
		}

		$data->origin = GET('origin', ['panel']);

		throw new ViewAction($data);

	}, addValidate: ['canWrite', 'acceptReconciliateCashflow'])
	->write('doReconciliateCashflow', function($data) {

		$eCashflow = \bank\CashflowLib::getById(POST('cashflow', 'int', fn() => throw new NotExpectedAction()))
			->validate('canWrite');

		\cash\TransactionLib::reconciliateWithCashflowOffered($data->e, $eCashflow);

		\cash\TransactionLib::importInCash($data->e);

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASH_TRANSACTION_RECONCILIATE, $data->e);

		$success = 'Transaction::reconciliated';

		// Parti de la file, le rapprochement y ramène : le panneau se rouvre sur ce qui reste à traiter
		if(POST('origin') === 'panel') {
			throw new RedirectAction(\structure\StructureUi::urlCash($data->e['register']).'&panel=todo&success=cash\\'.$success);
		}

		throw new ReloadAction('cash', $success);

	}, addValidate: ['acceptReconciliateCashflow']);
?>

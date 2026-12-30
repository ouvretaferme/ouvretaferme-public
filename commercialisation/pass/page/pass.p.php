<?php
/**
 * Un abonné ajouté à une offre, seul ou avec les clients d'un groupe, puis sa fiche. Le règlement est facultatif :
 * sans mode, la vente de la souscription reste à régler. Le producteur crée la facture de l'abonnement depuis sa fiche :
 * les mentions légales de la structure sont exigées dès les panneaux, comme pour toute facture.
 */
$getPass = function($data): \pass\Pass {

	$data->eOffer = \pass\OfferLib::getWithProducts(INPUT('offer', 'int'));

	if($data->eOffer->empty()) {
		throw new NotExistsAction('pass\Offer');
	}

	$data->eStructure = $data->eOffer['structure'];

	if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
		throw new NotExistsAction();
	}

	// L'abonnement se juge avant que la page ouvre la base de la structure : seul le verrou de la comptabilité l'ouvre, le
	// temps de lire ses exercices et ses cahiers (`OfferLib::getSaleLock()`)
	$ePass = new \pass\Pass([
		'structure' => $data->eStructure,
		'offer' => $data->eOffer,
	])
		->validate('canCreate')
		->validate('acceptCreate', onFail: fn() => throw new FailAction('pass\Pass::offer.closed'));

	\structure\StructureLib::connectDatabase($data->eStructure);

	return $ePass;

};

/**
 * L'abonnement que l'on renouvelle, ou celui, résilié, dont on réabonne le client (`from`), sur la même offre, et qui
 * l'accepte (`Pass::acceptFrom()`), posé sur l'abonnement construit avant `build()` : le client et la première livraison y
 * sont jugés. Vide sans `from`.
 */
$getFrom = function($data, \pass\Pass $e): void {

	$id = INPUT('from', 'int');

	if($id === 0) {
		$data->ePassFrom = new \pass\Pass();
		return;
	}

	$data->ePassFrom = \pass\PassLib::getById($id, \pass\Pass::getSelection());

	if($data->ePassFrom->empty()) {
		throw new NotExistsAction('pass\Pass');
	}

	$data->ePassFrom->validateProperty('offer', $data->eOffer);

	\pass\PassLib::fillRenew($data->ePassFrom);

	$data->ePassFrom->validate('canWrite');
	$data->ePassFrom->validate('acceptFrom', onFail: fn() => throw new FailAction('pass\Pass::'.($data->ePassFrom->getStatusShown() === \pass\Pass::CANCELED ? 'from.resume' : 'from.renew')));

	$e['from'] = $data->ePassFrom;

};

/**
 * Le champ « Règlement » des deux panneaux d'ajout pour une première livraison et un prix : les nombres d'échéances
 * que la souscription acceptera (`PassLib::subscribe()`), et les échéances du nombre choisi, telles qu'elles seront
 * écrites. Une offre COUNT n'a pas de première livraison.
 */
$preparePayments = function($data, ?string $start, float $price, int $payments): void {

	$dates = ($start === NULL) ? [] : \pass\OfferLib::getDates($data->eOffer, $start);
	$deliveries = ($start === NULL) ? $data->eOffer['deliveries'] : count($dates);

	$data->paymentsMax = \pass\PaymentLib::getMax($deliveries, $price);
	$data->payments = min(max($payments, 1), max($data->paymentsMax, 1));

	$data->cPayment = \pass\PaymentLib::build(new \pass\Pass([
		'structure' => $data->eStructure,
		'offer' => $data->eOffer,
		'price' => $price,
		'deliveries' => $deliveries,
	]), $data->payments, $dates);

	// Réglé par la cagnotte, le champ dit la part que chaque livraison faite débitera
	$data->walletShare = \pass\DeliveryLib::getCumulatedByPositions(new \pass\Pass([
		'price' => $price,
		'deliveries' => $deliveries,
	]), [1]);

};

// Ce que les deux panneaux d'ajout proposent : les premières livraisons, après la dernière du client (`$after`) quand la
// souscription part d'un de ses abonnements, le prix, le règlement, au nombre d'échéances de l'offre, et les modes de
// règlement.
$prepare = function($data, ?string $after = NULL) use($preparePayments): void {

	$data->starts = \pass\OfferLib::getStarts($data->eOffer, $after);
	$data->cMethod = \payment\MethodLib::getForManualPayment($data->eStructure, new \selling\Customer());

	$data->datesByStart = [];
	$data->priceByStart = [];

	foreach($data->starts as $start) {
		$dates = \pass\OfferLib::getDates($data->eOffer, $start);
		$data->datesByStart[$start] = $dates;
		$data->priceByStart[$start] = \pass\OfferLib::getProratedPrice($data->eOffer, count($dates));
	}

	// La livraison du jour se prépare déjà : la suivante est proposée.
	$data->start = (($data->starts[0] ?? NULL) === \Clock::date() and count($data->starts) > 1) ? $data->starts[1] : ($data->starts[0] ?? NULL);

	$preparePayments($data, $data->start, ($data->start === NULL) ? $data->eOffer['price'] : $data->priceByStart[$data->start], $data->eOffer['payments']);

};

new \pass\PassPage(function($data) {

		\user\ConnectionLib::checkLogged();

	})
	->getCreateElement($getPass)
	->create(function($data) use($prepare, $getFrom) {

		$data->eStructure->validateLegalInfo();

		$getFrom($data, $data->e);

		$prepare($data, $data->ePassFrom->empty() ? NULL : $data->ePassFrom['renewAfter']);

		// Les groupes de particuliers seuls, le prix d'une offre étant celui des particuliers
		$data->cCustomerGroup = \selling\CustomerGroupLib::getByStructure($data->eStructure)->find(fn(\selling\CustomerGroup $e) => $e['type'] === \selling\CustomerGroup::PRIVATE);

		throw new ViewAction($data);

	})
	->post('doCreate', function($data) use($getPass, $getFrom) {

		$fw = new \FailWatch();

		$data->e = $getPass($data);
		$data->eStructure->validateLegalInfo();

		$getFrom($data, $data->e);

		$data->e->build(\pass\PassLib::getPropertiesCreate(), $_POST, new \PropertyList('create'));
		\pass\PassLib::buildPayment($data->e, $_POST);

		$fw->validate();

		\pass\PassLib::subscribe($data->e);

		throw new RedirectAction(\pass\PassUi::url($data->e).'?success=pass\\Pass::'.($data->ePassFrom->empty() ? 'created' : 'renewed'));

	})
	// Le panneau d'un groupe arrive avec ses clients, ceux déjà abonnés à l'offre annotés.
	->create(function($data) use($prepare) {

		$data->eStructure->validateLegalInfo();

		$prepare($data);

		$eCustomerGroup = \selling\CustomerGroupLib::getById(GET('group', 'int'));

		$cCustomer = (
			$eCustomerGroup->notEmpty() and
			$eCustomerGroup['structure']->is($data->eStructure) and
			$eCustomerGroup['type'] === \selling\CustomerGroup::PRIVATE
		) ?
			\selling\CustomerLib::getByGroup($eCustomerGroup, onlyActive: TRUE) :
			new \Collection();

		// Un point de vente ne s'abonne pas (`Pass::customer.private`), et la recherche du champ l'écarte aussi
		// (`PassUi::getCustomerQuery()`) : ceux du groupe ne se présélectionnent pas, le panneau les nomme
		$data->cCustomer = $cCustomer->find(fn(\selling\Customer $e) => $e->isIndividual());
		$data->cCustomerCollective = $cCustomer->find(fn(\selling\Customer $e) => $e->isIndividual() === FALSE);

		$data->cCustomerSubscribed = \pass\PassLib::getRunningCustomers($data->eOffer);

		throw new ViewAction($data);

	}, page: 'createCollection')
	/**
	 * Tous les clients ou aucun, pour la validation : chaque souscription se construit et se vérifie avant la première
	 * écriture, et le premier client refusé arrête l'envoi sous son nom. L'écriture se fait ensuite abonné par abonné, chacun
	 * dans sa transaction (`PassLib::subscribe()`) : un abonné ajouté entre-temps par un autre envoi lève sur le sien.
	 */
	->post('doCreateCollection', function($data) use($getPass) {

		$fw = new \FailWatch();

		$getPass($data);
		$data->eStructure->validateLegalInfo();

		$eOffer = $data->eOffer;

		$customers = array_values(array_unique(array_map(intval(...), POST('customers', 'array', []))));

		if($customers === []) {
			\pass\Pass::fail('customers.check');
		}

		$cPass = new \Collection();
		$cCustomerRunning = \pass\PassLib::getRunningCustomers($eOffer);

		foreach($customers as $customerId) {

			$ePass = new \pass\Pass([
				'structure' => $data->eStructure,
				'offer' => $eOffer,
				'cCustomerRunning' => $cCustomerRunning,
			]);

			$ePass->validate('canCreate', 'acceptCreate');

			$ePass->buildIndex(['customer'], ['customer' => [$customerId => $customerId]], $customerId);

			// Le panneau n'a pas de champ par client où rattacher son refus : le bandeau dit la raison, puis nomme le client
			// quand il est de la structure. Chaque client se juge seul, le refus d'un autre ne le nomme pas
			$fw->validate(onKo: function() use($data, $customerId) {

				$eCustomer = \selling\CustomerLib::getById($customerId);

				if($eCustomer->notEmpty() and $eCustomer['structure']->is($data->eStructure)) {
					\pass\Pass::fail('customersCollection', ['eCustomer' => $eCustomer]);
				}

			});

			$ePass->build(['startAt', 'price'], $_POST, new \PropertyList('create'));

			\pass\PassLib::buildPayment($ePass, $_POST);

			$fw->validate();

			$cPass[] = $ePass;

		}

		$fw->validate();

		foreach($cPass as $ePass) {
			\pass\PassLib::subscribe($ePass);
		}

		throw new RedirectAction(\pass\OfferUi::url($eOffer).'?success=pass\\Pass::createdCollection');

	})
	// Le champ « Règlement » rendu de nouveau quand la première livraison, le prix ou le nombre d'échéances change,
	// dans le panneau d'un abonné ou dans celui de plusieurs abonnés (`collection`).
	->post('payments', function($data) use($getPass, $getFrom, $preparePayments) {

		$ePass = $getPass($data);

		$getFrom($data, $ePass);

		$starts = \pass\OfferLib::getStarts($data->eOffer, $data->ePassFrom->empty() ? NULL : $data->ePassFrom['renewAfter']);

		if($data->eOffer->isCount()) {
			$start = NULL;
		} else if(in_array(POST('startAt'), $starts, TRUE)) {
			$start = POST('startAt');
		} else {
			throw new NotExpectedAction('Unknown start');
		}

		$price = $data->eOffer->isList() ? POST('price', 'float') : $data->eOffer['price'];

		$preparePayments($data, $start, max($price, 0.0), POST('payments', 'int', 1));

		$data->collection = POST('collection', 'bool');

		throw new ViewAction($data);

	});

new \pass\PassPage()
	->read('/abonnement/{id}', function($data) {

		$data->eStructure = \structure\StructureLib::getById($data->e['structure']);

		if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
			throw new NotExistsAction();
		}

		\structure\StructureLib::connectDatabase($data->eStructure);

		$data->canWrite = new \pass\Delivery(['structure' => $data->eStructure])->canWrite();

		// Ouverte depuis la liste de préparation d'une date, depuis les abonnés de la console ou depuis la page d'une offre, la
		// fiche y ramène, avec ce qui y était cherché
		$date = \pass\Delivery::GET('date', 'date');
		$search = \pass\PassLib::getSearch();

		$data->back = match(GET('origin', ['delivery', 'console', 'offer'])) {
			'delivery' => ($date === NULL) ? NULL : \pass\DeliveryUi::urlDate($data->eStructure, $date, $search->get('search')),
			'console' => \pass\OfferUi::urlConsole($data->eStructure, $search, $date),
			'offer' => \pass\OfferUi::url($data->e['offer']),
			default => NULL
		};

		$data->cPassProduct = \pass\PassLib::getProducts($data->e);
		\pass\PassLib::fillPayment($data->e);
		\pass\PassLib::fillPaymentWay($data->e);
		\pass\PassLib::fillCard($data->e);
		$data->e['cardRequested'] = \pass\PassLib::isCardRequestedToday($data->e);
		$data->e['customerInvite'] = $data->e['customer']['user']->empty() ? \selling\CustomerInviteLib::getByCustomer($data->e['customer']) : new \structure\Invite();
		\pass\PassLib::fillInvoiceFinal($data->e);
		\pass\PassLib::fillRenew($data->e);
		\pass\PassLib::fillNeighbors($data->e);
		$data->e['depositWaiting'] = \pass\PassLib::hasDepositWaiting($data->e['sale']);
		$data->e['invoiceRefusal'] = $data->e['sale']['invoice']->empty() ? \pass\PassLib::getInvoiceRefusal($data->e['sale']) : NULL;

		// Ce que le client a réglé, net des remboursements, et ce qui est à lui rembourser
		$eSale = $data->e['sale'];
		$cSaleCredit = \pass\PaymentLib::getCreditNotes($eSale);
		$data->e['overpaid'] = \pass\PaymentLib::getOverpaid($data->e, $eSale, $cSaleCredit);
		$data->e['due'] = \pass\PaymentLib::getDue($data->e, $eSale);
		$data->e['paid'] = \pass\PaymentLib::getPaid($eSale, $cSaleCredit);
		\pass\PaymentLib::fillSettled($data->e, $eSale, $cSaleCredit);
		\pass\PassLib::fillPaymentElement($data->e);

		// L'état et le reste dû de la rangée Règlement sont ceux de la console et de sa vue « Reste dû », l'échéance du jour
		// comprise (`PaymentLib::fillLate()`), lus sur une copie : `fillLate()` repose les montants réglés et dus de la liste,
		// et la fiche garde ceux lus ci-dessus
		$ePassOwed = clone $data->e;
		\pass\PaymentLib::fillLate(new Collection([new Collection([$ePassOwed['id'] => $ePassOwed])]));

		foreach(['owed', 'owedLate', 'paymentLate', 'paymentDue', 'paymentNext', 'ePaymentToConfirm', 'cPaymentNext', 'nextPosition'] as $property) {
			$data->e[$property] = $ePassOwed[$property];
		}

		// Les factures d'acompte que « Documents » nomme, sans celles qu'un avoir a annulées ; une cagnotte n'en a pas
		$data->e['cInvoiceDeposit'] = $data->e['offer']->isWallet() ? new Collection() : \pass\PassLib::getDepositsRefunded($eSale, ['id', 'number']);

		// Le rang d'une livraison se compte sans les annulées, comme sur la commande du client
		\pass\PassLib::fillDeliveries($data->e, $cSaleCredit, rankCanceled: FALSE);

		$data->cDeliveryPlanned = $data->e['cDeliveryPlanned'];

		// Réglé par la cagnotte, ce que les livraisons faites doivent encore, que le prochain crédit débitera : le reste dû lu
		// ci-dessus, nul pour un abonnement marqué « Ne sera pas payé », dont la vente ne se débite plus
		$data->e['walletDue'] = $data->e['offer']->isWallet() ? $data->e['owed'] : 0.0;

		// Les livraisons faites ou à faire, les seules que la cagnotte débite et dont la date est prise pour un décalage
		$cDeliveryKept = $data->e['cDelivery']->find(fn(\pass\Delivery $e) => $e['status'] !== \pass\Delivery::CANCELED);

		if($data->e['offer']->isWallet()) {
			$data->e['walletTotal'] = \pass\DeliveryLib::getCumulatedByPositions($data->e, $cDeliveryKept->getColumn('position'));
		}

		// Les dates où peut passer chaque livraison à faire, que le disque « Décaler une livraison » attend : posées sur les
		// livraisons à faire, copies de celles de `cDelivery`
		$nextStarts = $data->e['renewed'] ? \pass\PassLib::getNextStarts(new Collection([$data->e])) : [];

		foreach($data->cDeliveryPlanned as $eDelivery) {
			$eDelivery['moveDates'] = $eDelivery->acceptMove() ? \pass\DeliveryLib::getMoveDates($eDelivery, $cDeliveryKept->getColumn('date'), $nextStarts) : [];
		}

		$data->e['moveRefused'] = \pass\DeliveryLib::getMoveRefused($data->cDeliveryPlanned, $cDeliveryKept->getColumn('date'));

		$data->e['cPaymentReal'] = \pass\PaymentLib::getReceived($eSale, $cSaleCredit);
		\pass\PaymentLib::fillReceived($data->e);
		\pass\PaymentLib::fillLostToNote($data->e, $eSale, $data->e['settledRefunded']);

		// Le numéro, le jour et l'auteur de chaque avoir, et sa facture, dont le numéro dit si elle est créée, avec ce que lit
		// `\selling\Invoice::isGenerationFailed()`. L'avoir porte l'abonnement : sa facture en est une, sans la requête qui le dit
		\selling\Sale::model()
			->select([
				'document', 'createdAt',
				'createdBy' => \user\User::getSelection(),
				'invoice' => [
					'number', 'status', 'generation', 'generationAt', 'createdAt',
					'passSubscription' => new \Sql('TRUE', 'bool'),
					'passDeposit' => new \Sql('FALSE', 'bool')
				]
			])
			->get($cSaleCredit);

		$data->e['cSaleCredit'] = $cSaleCredit;

		if($data->e['canceledBy']->notEmpty()) {
			$data->e['canceledBy'] = \user\UserLib::getById($data->e['canceledBy']);
		}

		$data->cHistory = \selling\HistoryLib::getBySale($eSale);

		throw new ViewAction($data);

	});

// « Demander la carte » : un e-mail au client, avec le lien vers la page de sa carte
new \pass\PassPage()
	->applyElement(function($data, \pass\Pass $e) {

		if(\pass\PassSetting::isProducerActive($e['structure']) === FALSE) {
			throw new NotExistsAction();
		}

		\structure\StructureLib::connectDatabase($e['structure'], migrate: $e->canRead());

		\pass\PassLib::fillCard($e);

	})
	->write('doRequestCard', function($data) {

		$data->e->validate('acceptRequestCard', onFail: fn() => throw new FailAction('pass\Pass::cardRequested.refused'));

		\pass\PassLib::requestCard($data->e);

		throw new ReloadAction('pass', 'Pass::cardRequested');

	}, validate: ['canWrite']);

// « Retirer la carte » : la carte du client ne débite plus les échéances, et se retire chez le prestataire
new \pass\PassPage()
	->applyElement(function($data, \pass\Pass $e) {

		if(\pass\PassSetting::isProducerActive($e['structure']) === FALSE) {
			throw new NotExistsAction();
		}

	})
	->write('doStopCard', function($data) {

		// Rejouable, comme le geste du client (`card.p.php`)
		if(\pass\PassLib::stopCard($data->e)) {
			\pass\PassLib::forgetCard($data->e);
		}

		throw new ReloadAction('pass', 'Pass::cardStopped');

	}, validate: ['canWrite']);

/**
 * Le remboursement noté au geste. Celui d'une résiliation est daté du jour, comme les avoirs qu'elle crée : la TVA
 * encaissée reste due jusqu'à lui (CGI, art. 272, 1). Celui d'un trop-perçu prend sa date jusqu'à aujourd'hui, au plus
 * tôt le jour de la dernière facture de la structure et du dernier avoir de l'abonnement, qui le fonde avec ou sans
 * facture. La cagnotte ne rend pas un abonnement, qu'elle ne règle pas.
 * Le règlement n'est que le modèle d'un mode et d'une date : la vente ou la facture qui le porte se décide à
 * l'écriture (`PassLib::cancel()`, `PassLib::refundOverpaid()`).
 */
$buildRefund = function(\pass\Pass $e, bool $dated): \payment\Payment {

	$ePayment = new \payment\Payment([
		'structure' => $e['structure'],
		'customer' => $e['customer'],
		'source' => \payment\Payment::SALE,
		'sale' => new \selling\Sale(),
		'status' => \payment\Payment::PAID,
	]);

	$fw = new \FailWatch();

	$ePayment->build($dated ? ['method', 'paidAt'] : ['method'], $_POST);

	$fw->validate();

	if($ePayment['method']['fqn'] === \payment\MethodLib::WALLET) {
		\pass\Pass::fail('refund.wallet');
	}

	if($dated) {

		$lastDate = \selling\InvoiceLib::getLastDate($e['structure']);
		$creditNoteDate = \pass\PassLib::getLastCreditNoteDate($e);

		if($creditNoteDate !== NULL and $ePayment['paidAt'] < $creditNoteDate and $creditNoteDate > $lastDate) {
			\pass\Pass::fail('refund.creditNote', ['date' => $creditNoteDate]);
		} else if($lastDate !== NULL and $ePayment['paidAt'] < $lastDate) {
			\pass\Pass::fail('refund.paidAt', ['date' => $lastDate]);
		}

	} else {
		$ePayment['paidAt'] = \Clock::date();
	}

	$fw->validate();

	return $ePayment;

};

// Les modes d'un remboursement noté à la main, ceux que le client de l'abonnement accepte, sans la cagnotte
$getRefundMethods = fn(\pass\Pass $e): \Collection => \payment\MethodLib::getForManualPayment($e['structure'], \selling\CustomerLib::getById($e['customer']['id']))
	->find(fn(\payment\Method $eMethod) => $eMethod['fqn'] !== \payment\MethodLib::WALLET);

/**
 * Ouvert par son adresse, un panneau est la page entière, sans fiche dessous, et le rechargement qui suit son geste
 * redemanderait son adresse, que le geste vient de fermer. La page entière seule pose donc l'origine, que le
 * formulaire poste, et le geste qui la reçoit mène à la fiche avec son succès. Depuis la fiche, le panneau ne poste
 * rien et la fiche se recharge.
 */
$getOrigin = fn(): string => (Route::getRequestedWith() === 'ajax') ? '' : 'pass';

$leave = function(\pass\Pass $ePass, string $success): never {

	if(POST('origin') === 'pass') {
		throw new RedirectAction(\pass\PassUi::url($ePass).'?success=pass\\'.$success, httpStatus: 'HTTP/1.1 302 Found');
	}

	throw new ReloadAction('pass', $success);

};

// Rouvert sur l'état que son geste produit, par le rechargement ou par son adresse, le panneau mène à la fiche
$toPass = fn(\pass\Pass $ePass) => throw new RedirectAction(\pass\PassUi::url($ePass), httpStatus: 'HTTP/1.1 302 Found');

// « Résilier » et « Rembourser le trop-perçu »
new \pass\PassPage()
	->applyElement(function($data, \pass\Pass $e) {

		if(\pass\PassSetting::isProducerActive($e['structure']) === FALSE) {
			throw new NotExistsAction();
		}

		\structure\StructureLib::connectDatabase($e['structure'], migrate: $e->canRead());

		\pass\PaymentLib::fill($e);
		\pass\PassLib::fillCancel($e);
		$e['depositWaiting'] = \pass\PassLib::hasDepositWaiting($e['sale']);

		$data->eSale = \selling\SaleLib::getById($e['sale']['id']);

		$e['overpaid'] = \pass\PaymentLib::getOverpaid($e, $data->eSale);

	})
	->read('cancel', function($data) use($getRefundMethods, $getOrigin, $toPass) {

		// Résilié, l'abonnement mène à sa fiche ; sans livraison à venir, le panneau dit son refus
		if($data->e['canceledAt'] !== NULL) {
			$toPass($data->e);
		}

		$data->e->validate('acceptCancel', onFail: fn() => throw new FailAction('pass\Pass::cancel'));

		// Une pièce en cours de création ferme la résiliation le temps de la générer (`PassLib::cancel()`) : ouvert avant
		// elle, le panneau annoncerait des avoirs où elle manque
		if($data->e['depositWaiting']) {
			$fw = new \FailWatch();
			\pass\Pass::fail('cancel.depositWaiting');
			$fw->validate();
		}

		$data->origin = $getOrigin();
		$data->cMethod = ($data->e['refunded'] > 0.0) ? $getRefundMethods($data->e) : new \Collection();

		throw new ViewAction($data);

	}, validate: ['canWrite'])
	->write('doCancel', function($data) use($buildRefund, $leave) {

		$fw = new \FailWatch();

		// Un second envoi du panneau trouve l'abonnement déjà résilié : le refus passe par la chaîne d'erreur
		if($data->e->acceptCancel() === FALSE) {
			\pass\Pass::fail('cancel');
			$fw->validate();
		}

		$data->e->build(['canceledReason'], $_POST);

		$fw->validate();

		// Une carte déjà passée au TPE ne refuse pas la résiliation : l'envoi qui attend encore se relit chez le prestataire,
		// hors de la transaction de `PassLib::cancel()`, qui relit le réglé sous ses verrous et refuse d'en rendre un autre
		// montant que celui du panneau. La relecture peut écrire un règlement, ou arrêter au TPE un envoi trop ancien : elle
		// vient après les refus de l'état et du motif. Un mode de remboursement refusé, une dernière livraison inconnue, un
		// acompte qui attend sa génération et un montant changé ne se refusent qu'après elle, et le règlement écrit reste vrai
		\payment\TerminalLib::synchronizeBySale($data->e['sale']);

		// Une carte encaissée que cette relecture n'a pas pu enregistrer ne se lirait sur aucun écran : la résiliation s'arrête
		// pour le dire. Son envoi est conclu, et le panneau envoyé de nouveau ne le relit plus. Celui que plusieurs paiements
		// peuvent expliquer attend toujours, et arrête le panneau à chaque envoi
		$fw->validate();

		$data->e['cancelEnd'] = POST('end', 'int');

		// Le panneau ne poste un montant qu'avec le mode du remboursement, sous une dernière livraison prise qui rend au client
		// ce qu'il a réglé. Un règlement arrivé depuis son ouverture n'a donc pas de mode à lire ici : c'est l'écart de montant
		// qui le refuse
		$amountSeen = POST('amount', 'int');
		$ePayment = ($amountSeen > 0) ? $buildRefund($data->e, dated: FALSE) : new \payment\Payment();

		// Le refus dit sa raison (`PassLib::cancel()`)
		if(\pass\PassLib::cancel($data->e, $ePayment, $amountSeen) === FALSE) {
			$fw->validate();
		}

		$leave($data->e, 'Pass::canceled');

	}, validate: ['canWrite'])
	->read('refund', function($data) use($getRefundMethods, $getOrigin, $toPass) {

		// Sans trop-perçu, il n'y a plus rien à rembourser, et c'est l'état que laisse le remboursement
		if($data->e->acceptRefund() === FALSE) {
			$toPass($data->e);
		}

		\pass\PaymentLib::fillLostToNote($data->e, $data->eSale);

		$data->origin = $getOrigin();
		$data->cMethod = $getRefundMethods($data->e);

		// Ce que le prestataire de la carte a rendu en entier se note en carte, sauf si le producteur en décide autrement
		$data->eMethodProposed = ($data->e['lostToNote'] === $data->e['overpaid']) ?
			$data->cMethod->find(fn(\payment\Method $eMethod) => $eMethod['fqn'] === \payment\MethodLib::CARD, limit: 1, default: new \payment\Method()) :
			new \payment\Method();

		throw new ViewAction($data);

	}, validate: ['canWrite'])
	->write('doRefund', function($data) use($buildRefund, $leave) {

		$fw = new \FailWatch();

		// Comme pour « Résilier », un second envoi finit dans la chaîne d'erreur
		if($data->e->acceptRefund() === FALSE) {
			\pass\Pass::fail('refund');
			$fw->validate();
		}

		if(\pass\PassLib::refundOverpaid($data->e, $buildRefund($data->e, dated: TRUE), POST('amount', 'int')) === FALSE) {
			$fw->validate();
		}

		$leave($data->e, 'Pass::refunded');

	}, validate: ['canWrite']);
?>

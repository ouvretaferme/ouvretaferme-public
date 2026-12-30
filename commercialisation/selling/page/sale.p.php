<?php
/**
 * Une vente qui a changé depuis la lecture du lot garde son état, et les autres passent : le succès dit combien n'ont
 * pas été modifiées, et le refus vient seul quand aucune ne passe.
 */
function sellingSaleUpdateStatusCollection(\Collection $cSale, string $status): never {

	$cSaleSkipped = new \Collection();

	$fw = new \FailWatch();

	\selling\SaleLib::updatePreparationStatusCollection($cSale, $status, $cSaleSkipped);

	$fw->validate();

	throw $cSaleSkipped->empty() ?
		new \ReloadAction() :
		new \ReloadAction('selling', 'Sale::statusSkippedCollection', [$cSaleSkipped->count()]);

}

/**
 * Les ventes du lot qui ne sont pas encore dans l'état demandé. Quand il n'en reste aucune, un premier envoi ou un autre
 * appareil l'a déjà posé : la page se recharge et le montre, sans refus.
 */
function sellingSaleGetInOtherStatus(\Collection $cSale, string $status): \Collection {

	$cSaleOther = $cSale->find(fn(\selling\Sale $eSale) => $eSale['preparationStatus'] !== $status);

	if($cSaleOther->empty()) {
		throw new \ReloadAction();
	}

	return $cSaleOther;

}

/**
 * La ligne de cahier d'un remboursement dont l'avoir est à créer depuis cette vente, vide sinon : un identifiant posté
 * qui ne désigne pas une telle ligne ne change rien.
 */
function sellingSaleCreditNoteTransaction(\selling\Sale $eSale, int $transactionId): \cash\Transaction {

	if($eSale['structure']->hasAccounting() === FALSE) {
		return new \cash\Transaction();
	}

	\structure\StructureLib::connectDatabase($eSale['structure']);

	$eTransaction = \cash\TransactionLib::getById($transactionId);

	if(
		$eTransaction->empty() or
		\cash\TransactionLib::getSaleWaitingCreditNote($eTransaction)->is($eSale) === FALSE
	) {
		return new \cash\Transaction();
	}

	return $eTransaction;

}

new \selling\SalePage()
	->getCreateElement(function($data) {

		$data->eStructure = \structure\StructureLib::getById(INPUT('structure'))->validateVerified();

		\structure\StructureLib::connectDatabase($data->eStructure, migrate: $data->eStructure->canRead());

		if(input_exists('compositionOf')) {
			$profile = \selling\Sale::COMPOSITION;
		} else if(INPUT('market', 'bool')) {
			$profile = \selling\Sale::MARKET;
		} else if(INPUT('purchase', 'bool')) {
			$profile = \selling\Sale::PURCHASE;
		} else {
			$profile = \selling\Sale::SALE;
		}

		$eSale = new \selling\Sale([
			'structure' => $data->eStructure,
			'profile' => $profile,
			'shop' => new \shop\Shop(),
			'shopDate' => \selling\SaleLib::getShopDateForCreate($data->eStructure, POST('shopDate', '?int'))
		]);

		if($eSale->isComposition()) {
			$eSale['compositionOf'] = \product\ProductLib::getCompositionById(INPUT('compositionOf'))->validateProperty('structure', $data->eStructure);
		}

		return $eSale;

	})
	->create(function($data) {

		if($data->eStructure->isVatAccountingConfigured() === FALSE) {
			\structure\StructureLib::loadAccounting($data->eStructure);
			throw new ViewAction($data, ':createVat');
		}

		if($data->e->isComposition()) {

			$data->e['offers'] = FALSE;
			$data->e['customer'] = new \selling\Customer();
			$data->e['type'] = $data->e['compositionOf']['private'] ? \selling\Sale::PRIVATE : \selling\Sale::PRO;
			$data->e['discountPercentCalculated'] = 0;
			$data->e['discountPercent'] = 0;
			$data->e['discountValue'] = 0;
			$data->e['cProduct'] = \selling\SaleLib::getForSale($data->e, excludeComposition: TRUE);
			$data->e['cCatalogSearch'] = \catalog\CatalogLib::getByStructure($data->e['structure'], $data->e['type']);
			$data->e['eCatalog'] = \selling\CompositionLib::getSearchCatalog($data->e, GET('catalog', '?int'));
			// Le panier choisi parmi plusieurs du catalogue revient à ce choix par la flèche du panneau
			$data->e['catalogChoice'] = (
				$data->e['eCatalog']->notEmpty() and
				\selling\BasketLib::getByCatalog($data->e['eCatalog'])->count() > 1
			);

		} else {

			$data->e['customer'] = get_exists('customer') ? \selling\CustomerLib::getById(GET('customer'))->validateProperty('structure', $data->e['structure']) : new \selling\Customer();

			\selling\SaleLib::fillForCreate($data->e);

		}

		\selling\ItemLib::fillSold($data->e);

		if(
			$data->e['customer']->notEmpty() or
			$data->e->isComposition()
		) {

			\selling\SaleLib::fillVat($data->e);

			$data->e['taxes'] = $data->e->getTaxesFromType();

			$data->e['cCategory'] = \product\CategoryLib::getByStructure($data->e['structure'], index: 'id');

			$data->e['nGrid'] = \selling\ItemLib::generateItemsByCustomer($data->e['cProduct'], $data->e['customer'], $data->e);

		} else {
			$data->e['nGrid'] = 0;
		}

		// La reprise remplit les lignes que `generateItemsByCustomer()` vient de préparer au tarif du jour.
		// « Repartir de » garde la date du panneau, qui peut être celle d'une semaine de Paniers de l'année.
		// Sans geste, une composition neuve part vide (retour du 2026-12-05).
		if($data->e->isComposition()) {
			\selling\CompositionLib::fillWithRestart(
				$data->e,
				GET('from', ['sale', 'plan', 'empty'], 'empty'),
				\selling\Sale::GET('deliveredAt', 'deliveredAt'),
				GET('sale', 'int', 0)
			);
			// Les cases de retour regardent les compositions d'avant la date que le formulaire propose (retour du 2026-12-06),
			// déjà relevées par `CompositionLib::fillWithWeek()` quand la reprise part du plan
			$data->e['compositionReturns'] ??= \selling\CompositionLib::getReturns($data->e);
		}

		throw new \ViewAction($data);

	}, validate: ['canCreate', 'acceptCreatePanel'])
	->doCreate(function($data) {

		if($data->e->isComposition() === FALSE) {
			throw new RedirectAction(\selling\SaleUi::url($data->e).'?success=selling\\Sale::created');
		}

		// Le producteur parti d'une distribution d'AMAP y revient, dans le contrat d'où il est parti
		$eDistributionHolder = \amap\DistributionContentLib::getOrigin($data->e['compositionOf'], POST('origin', '?int'), POST('originContract', '?int'));

		throw new RedirectAction(
			$eDistributionHolder->empty() ?
				\selling\CompositionUi::urlOf($data->e, $data->e['compositionOf']).'success=selling\\Sale::createdComposition' :
				\amap\ContractUi::urlDistributionDate($eDistributionHolder['producer'], $eDistributionHolder['eContract'], $eDistributionHolder['distribution'], 'selling\\Sale::createdComposition')
		);

	});


new Page(function($data) {

		// Un groupe ne vend que les places de ses formations, dont l'inscription fabrique la vente (`Sale::acceptCreditNote()`)
		$data->eStructure = \structure\StructureLib::getById(INPUT('structure'))
			->validateVerified()
			->validate('canSelling', fn(\structure\Structure $eStructure) => $eStructure->isCommunity() === FALSE);

		\structure\StructureLib::connectDatabase($data->eStructure);

	})
	->get('createCollection', function($data) {

		$eCustomer = new \selling\Customer();
		$cCustomer = new Collection();

		if(get_exists('group')) {

			$eCustomerGroup = \selling\CustomerGroupLib::getById(GET('group'))->validateProperty('structure', $data->eStructure);
			$cCustomer = \selling\CustomerLib::getByGroup($eCustomerGroup, onlyActive: TRUE);

			if($cCustomer->notEmpty()) {
				$eCustomer = $cCustomer->first();
			}

			$sourceType = 'group';
			$sourceValue = $eCustomerGroup;

		} else if(get_exists('customers')) {

			$cCustomer = \selling\CustomerLib::getByIds(GET('customers', 'array'));

			\selling\Customer::validateCreateSale($cCustomer, $data->eStructure);

			if($cCustomer->notEmpty()) {
				$eCustomer = $cCustomer->first();
			}

			$sourceType = 'customers';
			$sourceValue = $cCustomer;

		} else if(get_exists('customer')) {

			$eCustomer = \selling\CustomerLib::getById(GET('customer'))->validateProperty('structure', $data->eStructure);

			if($eCustomer->notEmpty()) {
				$cCustomer[] = $eCustomer;
			}

			$sourceType = 'customer';
			$sourceValue = $eCustomer;

		} else {
			$sourceType = NULL;
			$sourceValue = NULL;
		}

		if(
			$cCustomer->count() === 1 and
			$eCustomer['destination'] === \selling\Customer::COLLECTIVE
		) {
			// Le formulaire du client collectif part du même endroit (`SaleLib::fillForCreate()`)
			throw new RedirectAction('/selling/sale:create?'.http_build_query(
				['structure' => $data->eStructure['id'], 'customer' => $eCustomer['id']] +
				array_intersect_key($_GET, array_flip(['shopDate', 'catalog', 'basket']))
			));
		}

		$data->e = new \selling\Sale([
			'structure' => $data->eStructure,
			'profile' => \selling\Sale::SALE,
			'customer' => $eCustomer,
			'cCustomer' => $cCustomer,
			'comment' => NULL
		]);

		$data->e->validate('canCreate', 'acceptCreatePanel');

		if($data->eStructure->isVatAccountingConfigured() === FALSE) {
			\structure\StructureLib::loadAccounting($data->eStructure);
			throw new ViewAction($data, ':createVat');
		}

		\selling\SaleLib::fillForCreate($data->e);
		\selling\ItemLib::fillSold($data->e);

		if($cCustomer->notEmpty()) {

			$data->e['type'] = $eCustomer['type'];
			$data->e['discountPercent'] = $eCustomer['discount'];

			$data->e['hasVat'] = $data->e['structure']->hasVat();
			$data->e['taxes'] = $data->e->getTaxesFromType();

			$data->e['cCategory'] = \product\CategoryLib::getByStructure($data->e['structure'], index: 'id');

			// La vente née d'une date de boutique y est déjà rattachée, et celle du cahier de caisse prend le mode de sa caisse
			$data->e['cShop'] = $data->e['shopDate']->empty() ?
				\shop\ShopLib::getAroundByStructure($data->eStructure, $data->e['type']) :
				new Collection();

			$data->e['cPaymentMethod'] = get_exists('register') ?
				new Collection() :
				\payment\MethodLib::getForBatch($data->eStructure)->find(fn($eMethod) => (
					$eMethod->acceptManualUpdate() and
					$eMethod->acceptCustomerType($eCustomer)
				));

			$data->cCustomerGroup = new Collection();

		} else {

			// Une vente ouverte depuis un catalogue ou une date de boutique a déjà son type, que le client choisi doit
			// porter (SaleLib::fillForCreate()) : comme la recherche du client, le menu ne propose que les groupes de ce type
			$data->cCustomerGroup = \selling\CustomerGroupLib::getByStructure($data->eStructure)
				->find(fn($eCustomerGroup) => ($data->e['type'] === NULL or $eCustomerGroup['type'] === $data->e['type']));

		}

		$data->e['gridSource'] = $sourceType;
		$data->e['gridValue'] = $sourceValue;

		switch($sourceType) {

			case 'customers' :
				$data->e['nGrid'] = \selling\ItemLib::generateItemsByCustomers($data->e['cProduct'], $sourceValue, $data->e);
				break;

			case 'customer' :
				$data->e['nGrid'] = \selling\ItemLib::generateItemsByCustomer($data->e['cProduct'], $sourceValue, $data->e);
				break;

			case 'group' :
				$data->e['nGrid'] = \selling\ItemLib::generateItemsByGroup($data->e['cProduct'], $sourceValue, $data->e);
				break;

		}

		// Une vente ouverte depuis la page Paniers part du panier à une unité, comme après « +1 » (retour du 2026-12-05)
		if(
			$sourceType !== NULL and
			$data->e['basket']->notEmpty() and
			$data->e['cProduct']->notEmpty()
		) {
			// Le panier entre au bon comme une ligne déjà posée (`StallUi::getTicket()`), le prix compté comme au geste
			$eProduct = $data->e['cProduct']->first();
			$eProduct['checked'] = TRUE;
			$eProduct['item']['number'] = 1;

			if($eProduct['item']['unitPrice'] !== NULL) {
				$eProduct['item']['price'] = $eProduct['item']->calcPrice();
			}

			// La case qui remplace le panier par ses articles dit ce que vaudra la vente, à la date que le formulaire propose,
			// celle du jour, et `SellingStall.refreshReplacement()` la suit ensuite
			$data->e['basketReplacementDate'] = \Clock::date();
			$data->e['basketReplacement'] = \selling\CompositionLib::getReplacement($data->e, $data->e['basket'], $data->e['basketReplacementDate'], $cCustomer);

		}


		throw new \ViewAction($data);

	})
	// La case qui remplace le panier par ses articles suit la date et les clients du formulaire (retour du 2026-12-06)
	->get('getBasketReplacement', function($data) {

		$eProductBasket = \product\ProductLib::getById(GET('basket'))
			->validateProperty('structure', $data->eStructure)
			->validate('isBasket');

		$cCustomer = \selling\CustomerLib::getByIds(GET('customers', 'array'));

		if($cCustomer->empty()) {
			throw new NotExpectedAction('No customer');
		}

		$cCustomer->validateProperty('structure', $data->eStructure);

		\selling\Customer::validateCreateSale($cCustomer, $data->eStructure);

		$data->e = new \selling\Sale([
			'structure' => $data->eStructure,
			'profile' => \selling\Sale::SALE,
			'type' => $cCustomer->first()['type'],
			'hasVat' => $data->eStructure->hasVat()
		]);

		$data->e->validate('canCreate', 'acceptCreate');

		$data->e['taxes'] = $data->e->getTaxesFromType();

		$data->date = \selling\Sale::GET('deliveredAt', 'deliveredAt', \Clock::date());
		$data->replacement = \selling\CompositionLib::getReplacement($data->e, $eProductBasket, $data->date, $cCustomer);
		$data->customers = $cCustomer->count();
		$data->checked = GET('basketReplace', 'bool');

		throw new ViewAction($data);

	})
	// « Composer un panier » depuis un catalogue choisit d'abord le panier, quand la structure en a plusieurs de son type
	->get('createComposition', function($data) {

		$data->e = new \selling\Sale([
			'structure' => $data->eStructure,
			'profile' => \selling\Sale::COMPOSITION
		]);

		$data->e->validate('canCreate', 'acceptCreatePanel');

		if($data->eStructure->isVatAccountingConfigured() === FALSE) {
			\structure\StructureLib::loadAccounting($data->eStructure);
			throw new ViewAction($data, ':createVat');
		}

		$data->eCatalog = \catalog\CatalogLib::getById(GET('catalog'))
			->validateProperty('structure', $data->eStructure)
			->validateProperty('status', \catalog\Catalog::ACTIVE);

		$data->cProductBasket = \selling\BasketLib::getByCatalog($data->eCatalog);

		// Comme le menu du catalogue, qui ne propose rien sans panier de son type (relecture du 2026-12-06)
		if($data->cProductBasket->empty()) {
			throw new NotExistsAction();
		}

		throw new ViewAction($data);

	})
	// Les cases de retour et « Repartir de » d'une composition neuve suivent la date du formulaire (retour du 2026-12-06)
	->get('getCompositionDate', function($data) {

		$data->e = new \selling\Sale([
			'structure' => $data->eStructure,
			'profile' => \selling\Sale::COMPOSITION,
			'compositionOf' => \product\ProductLib::getCompositionById(GET('compositionOf'))->validateProperty('structure', $data->eStructure),
			'deliveredAt' => \selling\Sale::GET('deliveredAt', 'deliveredAt', \Clock::date())
		]);

		$data->e->validate('canCreate', 'acceptCreate');

		$data->e['type'] = $data->e['compositionOf']['private'] ? \selling\Sale::PRIVATE : \selling\Sale::PRO;
		$data->e['cProduct'] = \selling\SaleLib::getForSale($data->e, excludeComposition: TRUE);
		$data->e['compositionReturns'] = \selling\CompositionLib::getReturns($data->e);
		$data->e['eCatalog'] = \selling\CompositionLib::getSearchCatalog($data->e, GET('catalog', '?int'));

		// Le menu se refait sans connaitre le départ du bon : chaque départ s'y propose
		\selling\CompositionLib::fillRestarts($data->e);
		$data->e['compositionFrom'] = 'empty';
		$data->e['eSaleFrom'] = new \selling\Sale();

		throw new ViewAction($data);

	})
	->post('doCreateCollection', function($data) {

		$eSaleReference = new \selling\Sale([
			'structure' => $data->eStructure,
			'profile' => \selling\Sale::SALE,
			'shopDate' => \selling\SaleLib::getShopDateForCreate($data->eStructure, POST('shopDate', '?int'))
		]);

		$eSaleReference->validate('canCreate', 'acceptCreate');

		$fw = new \FailWatch();

		$properties = \selling\SaleLib::getPropertiesCreate()($eSaleReference);

		$cSale = new Collection();
		$type = NULL;

		// La vente d'un panier ne porte que lui, comme le panneau le propose
		$eProductBasket = post_exists('basket') ?
			\product\ProductLib::getById(POST('basket'))->validateProperty('structure', $data->eStructure)->validate('isBasket') :
			new \product\Product();

		foreach(POST('customers', 'array') as $customer) {

			$eSale = clone $eSaleReference;

			$eSale->build($properties, ['customer' => $customer] + $_POST, new \PropertyList('create'));

			$fw->validate();

			if(
				$eProductBasket->notEmpty() and
				($eSale['cItemCreate'] ?? new Collection())->contains(fn($eItem) => $eItem['product']->is($eProductBasket) === FALSE)
			) {
				throw new NotExpectedAction('Only the basket #'.$eProductBasket['id'].' can be sold here');
			}

			// L'option ne se garde pas : elle change seulement les articles que la vente reçoit à sa création
			if(
				$eProductBasket->notEmpty() and
				POST('basketReplace', 'bool') and
				($eSale['cItemCreate'] ?? new Collection())->notEmpty()
			) {
				$eSale['cItemCreate'] = \selling\CompositionLib::buildReplacement($eSale, $eSale['cItemCreate']);
				$fw->validate();
			}

			$type ??= $eSale['type'];

			if($type !== $eSale['type']) {
				\selling\Sale::fail('customer.typeConsistency');
			}

			$fw->validate();

			$cSale[] = $eSale;

		}

		if($cSale->empty()) {
			\selling\Sale::fail('customer.check');
			$fw->validate();
		}

		if(POST('register')) {

			// Une caisse inconnue ne s'ignore pas : les ventes se créeraient sans le règlement qu'elle leur donne
			$eRegister = \structure\StructureLib::runAccounting(
				$data->eStructure,
				fn() => \cash\RegisterLib::getById(POST('register'))->validate(),
				fn() => throw new NotExistsAction('Cash register')
			);

		} else {
			$eRegister = NULL;
		}

		// Une vente du cahier de caisse prend le mode de sa caisse, plus bas : le formulaire ne propose pas d'en choisir un
		if($eRegister === NULL) {

			$eMethod = \payment\MethodLib::getById(POST('paymentMethod'));

			if($eMethod->notEmpty()) {

				$eMethod
					->validateProperty('structure', $data->eStructure)
					->validate('canUse', 'acceptManualUpdate');

				foreach($cSale as $eSale) {
					if(
						$eMethod->acceptCustomer($eSale['customer']) === FALSE or
						$eMethod->acceptCustomerType($eSale['customer']) === FALSE
					) {
						throw new NotExpectedAction('Payment method not accepted for customer #'.$eSale['customer']['id']);
					}
				}

			}

		} else {
			$eMethod = new \payment\Method();
		}

		\selling\Sale::model()->beginTransaction();

			foreach($cSale as $eSale) {

				\selling\SaleLib::create($eSale, eMethod: $eMethod);

				if($eRegister !== NULL) {

					$paymentInput = [
						'id' => $eSale['id'],
						'method' => [$eRegister['paymentMethod']['id']],
						'status' => [\payment\Payment::NOT_PAID],
						'amountIncludingVat' => [$eSale['priceIncludingVat']],
						'paidAt' => [\Clock::date()],
						'payment' => ['', ''],
					];
					$cPayment = \payment\PaymentTransactionLib::prepare($eSale, $paymentInput);

					\payment\PaymentTransactionLib::replaceCollection($eSale, $cPayment);
				}
			}

			// Le règlement d'une caisse se refuse sans lever : aucune vente de la sélection ne reste alors sans lui
			$fw->validate(onKo: fn() => \selling\Sale::model()->rollBack());

		\selling\Sale::model()->commit();

		throw new RedirectAction(
			$cSale->count() > 1 ?
				\structure\StructureUi::urlSellingSales($data->eStructure, \structure\Member::SALE).'?success=selling\\Sale::createdCollection' :
				\selling\SaleUi::url($eSale).'?success=selling\\Sale::created'
		);

	});

new \selling\SalePage(fn($data) => \structure\StructureLib::connectByIds(\selling\Sale::model(), [INPUT('id')]))
	->doUpdate(function($data) {

		throw new ReloadAction('selling', $data->e->isComposition() ? 'Sale::updatedComposition' : 'Sale::updated');

	})
	->read('updateDiscount', fn($data) => throw new ViewAction($data), addValidate: ['acceptMarketDiscount'])
	// `validate:` et non `addValidate:` comme sa voisine : la remise ne vise qu'une vente de marché, que
	// le `canUpdate` du défaut refuse (`Sale::canUpdate()`). Le droit revient donc seul, par `canWrite`.
	// `lock` relit sous verrou ce que juge `acceptMarketDiscount()` : une vente réglée ou clôturée entre la lecture de
	// la page et l'écriture refuse la remise
	->doUpdateProperties('doUpdateDiscount', ['discountValue', 'discountPercent'], fn() => throw new ReloadAction(highlight: ['#market-summary-total']), validate: ['canWrite', 'acceptMarketDiscount'], lock: ['profile', 'paymentStatus', 'closed'])
	->write('doRound', function($data) {

		if($data->e['structure']->conf(\selling\Configuration::class)->acceptRound() === FALSE) {
			throw new NotExistsAction();
		}

		$fw = new FailWatch();

		// La garde de la page s'est jugée avant la transaction : la vente se rejuge sous son verrou
		\selling\SaleLib::round($data->e, checkOpen: TRUE);

		$fw->validate();

		throw new ReloadAction(highlight: ['#market-summary-total']);

	}, addValidate: ['isMarketSale', 'isOpen'])
;

new \selling\SalePage(fn($data) => \structure\StructureLib::connectByIds(\selling\Sale::model(), [INPUT('id')]))
	// Les règlements de la vente se changent à la main, sauf sur la souscription d'un abonnement réglé par la cagnotte
	->applyElement(fn($data, \selling\Sale $e) => \pass\PaymentLib::fillPaymentMode(new Collection([$e])))
	->read('/vente/{id}', function($data) {

		$data->eStructure = \structure\StructureLib::getById($data->e['structure']);

		// Un réseau vend les places de ses formations, et rien d'autre de l'univers d'une ferme : sa vente s'ouvre sous
		// son gabarit, que seule `CommunityAction` lui donne, `StructureTemplate` refusant un collectif.
		if($data->eStructure->isCommunity()) {

			if($data->eStructure->isNetwork() === FALSE) {
				throw new NotAllowedAction();
			}

			$data->cHistory = \selling\HistoryLib::getBySale($data->e);
			// La ligne de la place nomme aussi l'état de la vente (`SaleUi::getDeliveredName()`)
			$data->e['eDateEnrollmentSale'] = \payment\DateEnrollmentSaleLib::getBySale($data->e);

			throw new CommunityAction($data, ':saleCommunity');

		}

		if($data->e->isMarketSale()) {
			throw new TemporaryRedirectAction('/vente/'.$data->e['marketParent']['id'].'/marche/vente/'.$data->e['id']);
		}

		// La souscription d'un abonnement se lit et se règle sur sa fiche. En 302 et non en 301, que le navigateur garderait :
		// une structure dont les abonnements se ferment ne retrouverait plus sa vente
		if(
			$data->e->isPassSubscription() and
			\pass\PassSetting::isActive($data->eStructure) and
			$data->eStructure->canSelling()
		) {
			throw new RedirectAction(\pass\PassUi::url($data->e['pass']).LIME_REQUEST_ARGS, 'replace', 'HTTP/1.1 302 Found');
		}

		$data->cItem = \selling\ItemLib::getBySale($data->e, withIngredients: TRUE);
		\selling\GridLib::applyPriceStepsByCustomer($data->cItem, $data->e['customer'], $data->e['type']);

		if($data->e->isComposition()) {
			$data->e['compositionGauge'] = \selling\CompositionLib::getGaugeBySale($data->e, \product\ProductLib::getCompositionById($data->e['compositionOf']));
			\selling\CompositionLib::fillSlate(new Collection([$data->e]));
		}

		$data->ccSaleMarket = \selling\SaleLib::getByParent($data->e);
		$data->cHistory = \selling\HistoryLib::getBySale($data->e);
		$data->ccPdf = \selling\PdfLib::getBySale($data->e);

		\pass\PassLib::fillInvoiceRefusals(new Collection([$data->e]));

		$data->e['shopPoint'] = \shop\PointLib::getById($data->e['shopPoint']);
		$data->e['cLink'] = \payment\LinkLib::getByElement($data->e);

		if(
			$data->e['invoice']->notEmpty() and
			count($data->e['invoice']['sales']) > 1 and
			$data->e['invoice']['cPayment']->contains(fn($ePayment) => $ePayment->hasOnlineCharge())
		) {
			$data->e['invoice']['cSale'] = \selling\SaleLib::getByIds($data->e['invoice']['sales'], ['id', 'document'], sort: ['deliveredAt' => SORT_ASC]);
		}

		$data->e['ePaymentRefundable'] = $data->e->canWrite() ? \payment\OnlineRefundLib::getRefundable($data->e) : new \payment\Payment();

		\payment\TerminalLib::applyToElements(new Collection([$data->e['id'] => $data->e]));

		\payment\OverpaidLib::fill($data->e);

		// Le règlement dit l'état sous lequel la liste des ventes la retient (`PaymentTransactionUi::getPaymentBoxShown()`)
		\selling\SaleLib::fillPaymentStatusShown(new Collection([$data->e['id'] => $data->e]));

		// La souscription d'un abonnement réglé par la cagnotte nomme ce moyen avant le premier débit
		\selling\SaleLib::fillPaymentMethodAwaited(new Collection([$data->e['id'] => $data->e]));

		$data->e['eDistribution'] = $data->e['shopDate']->empty() ? new \amap\Distribution() : \amap\DistributionLib::getByShopDate($data->e['shopDate']);
		// L'abonnement d'une livraison ou d'un avoir mène à sa fiche, qu'une structure hors des abonnements n'ouvre pas
		$passActive = \pass\PassSetting::isActive($data->eStructure);

		$data->e['ePassDelivery'] = ($passActive and $data->e->isPass()) ? \pass\DeliveryLib::getForSale($data->e) : new \pass\Delivery();
		$data->e['ePassCredited'] = ($passActive and $data->e->isCreditNote() and $data->e->hasPass()) ? \pass\PassLib::getById($data->e['pass']['id'], ['id', 'offer' => ['name'], 'sale' => ['document']]) : new \pass\Pass();

		// Le titre d'un avoir nomme la vente qu'il corrige (`SaleUi::getTitle()`). `duplicateOf` désigne aussi l'original d'une
		// copie : celle d'un avoir ou d'un marché ne corrige aucune vente, et son titre garde son seul numéro
		$eSaleOrigin = ($data->e->isCreditNote() and $data->e->isMarket() === FALSE and $data->e['duplicateOf']->notEmpty()) ?
			\selling\SaleLib::getById($data->e['duplicateOf']['id'], ['id', 'document', 'priceExcludingVat']) :
			new \selling\Sale();

		$data->e['eSaleOrigin'] = ($eSaleOrigin->notEmpty() and $eSaleOrigin->isCreditNote() === FALSE) ? $eSaleOrigin : new \selling\Sale();

		if($data->e->isImported() or \external\ExternalSetting::acceptStructure($data->eStructure)) {
			\structure\StructureLib::connectDatabase($data->eStructure);
			$data->e['eDocument'] = \external\DocumentLib::getBySale($data->e);
			if($data->e['eDocument']->notEmpty()) {
				$data->e['eDocument']['open'] = \external\DocumentLib::canOpen($data->eStructure);
				$data->e['eDocument']['cDocumentDeducted'] = \external\DocumentLib::getDeducted($data->e['eDocument']);
			}
		} else {
			$data->e['eDocument'] = new \external\Document();
		}

		$data->cSubscription = \amap\SubscriptionLib::getByItems($data->cItem);

		if($data->e->isMarket()) {

			\payment\TerminalLib::applyToPreparation($data->e);

			// L'écran du choix lit les mêmes droits que les deux caisses, et le montant d'un marché sans vente vaut zéro
			\selling\MarketLib::applyDeviceChoice(new Collection([$data->e]));
			$data->e['priceIncludingVat'] ??= 0.0;

			// L'invitation à encaisser au TPE suit le choix de la caisse, là où elle se montre, et seulement à qui gère la structure
			$data->e['terminalPromotion'] = ($data->eStructure->canManage() and in_array($data->e['preparationStatus'], [\selling\Sale::CONFIRMED, \selling\Sale::SELLING])) ?
				\payment\TerminalLib::getPromotion($data->eStructure) :
				NULL;

			$data->e['cRegister'] = \structure\StructureLib::runAccounting(
				$data->eStructure,
				fn() => \cash\RegisterLib::getAll($data->e['deliveredAt'], onlyActive: TRUE),
				fn() => new Collection()
			);

			\payment\PaymentMarketLib::applySales($data->e['cPayment'], $data->ccSaleMarket);

			$summaries = \payment\PaymentMarketLib::getMethodSummary($data->e, $data->ccSaleMarket);

			$data->e['methodSummary'] = \structure\StructureLib::runAccounting($data->eStructure, function() use($data, $summaries) {

				$cRegisterAll = \cash\RegisterLib::getAll();

				foreach($summaries as &$summary) {

					if($summary['eRegister']->notEmpty()) {
						$summary['eRegister'] = $cRegisterAll[$summary['eRegister']['id']];
					}

					$eRegisterLinked = $data->e['cRegister']->find(fn($eRegister) => ($eRegister->isSumupLinked() and $eRegister['paymentMethod']->is($summary['ePaymentGroup']['method'])), limit: 1, default: new \cash\Register());

					if($eRegisterLinked->notEmpty()) {

						$summary['reconciledRegister'] = \cash\TransactionLib::countReconciledByPayments($summary['payments']);

						if(
							$data->e['closed'] and
							$eRegisterLinked->canUpdate() and
							$eRegisterLinked->acceptPartnerImport()
						) {
							$eImportLast = \cash\ImportLib::getLastImport($eRegisterLinked, \cash\Import::SUMUP);
							$summary['refresh'] = ($eImportLast->empty() or $eImportLast['endDate'] < $data->e['closedAt']);
						}

					}

				}

				unset($summary);

				return $summaries;

			}, function() use($summaries) {

				foreach($summaries as &$summary) {
					$summary['isBank'] = FALSE;
				}

				unset($summary);

				return $summaries;

			});

		}

		if(get_exists('prepare')) {
			\selling\PreparationLib::start($data->eStructure, GET('prepare'));
		}

		$data->preparing = \selling\PreparationLib::getPreparing($data->eStructure, $data->e);

		$data->cPaymentMethod = \payment\MethodLib::getByStructure($data->eStructure, NULL);

		if($data->preparing) {
			throw new ViewAction($data, ':salePreparing');
		} else {
			throw new ViewAction($data, $data->eStructure->canSelling() ? ':salePlain' :  ':salePanel');
		}

	})
	->read('generateOrderForm', function($data) {

		$data->e->validate('canManage');
		$data->e->acceptDocumentTarget($data->e['type']) ?: throw new FailAction('structure\Structure::disabled');
		$data->e->acceptGenerateOrderForm() ?: throw new FailAction('selling\Sale::generateOrderForm');

		$data->eStructure = $data->e['structure'];
		$data->eStructure->validateLegalInfo();

		$data->e['orderFormPaymentCondition'] ??= $data->eStructure->conf(\selling\Configuration::class)['orderFormPaymentCondition'];
		$data->e['orderFormHeader'] ??= $data->eStructure->conf(\selling\Configuration::class)['orderFormHeader'];
		$data->e['orderFormFooter'] ??= $data->eStructure->conf(\selling\Configuration::class)['orderFormFooter'];

		throw new ViewAction($data);

	})
	->read('generateDeliveryNote', function($data) {

		if($data->e->canDocument(\selling\Pdf::DELIVERY_NOTE) === FALSE) {
			throw new NotAllowedAction();
		}
		$data->e->acceptDocumentTarget($data->e['type']) ?: throw new FailAction('structure\Structure::disabled');
		$data->e->acceptGenerateDeliveryNote() ?: throw new FailAction('selling\Sale::generateDeliveryNote');

		$data->eStructure = $data->e['structure'];
		$data->eStructure->validateLegalInfo();

		$data->e['deliveryNoteDate'] ??= $data->e['deliveredAt'];
		$data->e['deliveryNoteHeader'] ??= $data->eStructure->conf(\selling\Configuration::class)['deliveryNoteHeader'];
		$data->e['deliveryNoteFooter'] ??= $data->eStructure->conf(\selling\Configuration::class)['deliveryNoteFooter'];

		throw new ViewAction($data);

	})
	->write('doGenerateDocument', function($data) {

		$type = POST('type', [\selling\Pdf::DELIVERY_NOTE, \selling\Pdf::ORDER_FORM], fn() => throw new NotExpectedAction());

		if($data->e->canDocument($type) === FALSE) {
			throw new NotAllowedAction();
		}

		$fw = new FailWatch();

		$data->ePdf = \selling\PdfLib::generateBusinessFromInput($type, $data->e, $_POST);

		$fw->validate();

		throw new ViewAction($data);
	})
	->write('doSendDocument', function($data) {

		$eStructure = \structure\StructureLib::getById($data->e['structure']);

		$data->type = POST('type', [\selling\Pdf::ORDER_FORM, \selling\Pdf::DELIVERY_NOTE], fn($value) => throw new NotExpectedAction());

		if($data->e->canDocument($data->type) === FALSE) {
			throw new NotAllowedAction();
		}

		$fw = new FailWatch();

		if($data->e['customer']['user']->notEmpty()) {
			$data->e['customer']['user'] = \user\UserLib::getById($data->e['customer']['user']);
		}

		\selling\PdfLib::sendEmailBySale($eStructure, $data->e, $data->type);

		$fw->validate();

		throw new ReloadAction('selling', match($data->type) {
			\selling\Pdf::ORDER_FORM =>'Pdf::orderFormSent',
			\selling\Pdf::DELIVERY_NOTE =>'Pdf::deliveryNoteSent'
		});
	})
	// `lock` relit sous verrou ce que jugent `canUpdate()`, `isOpen()` et `acceptUpdateComposition()`, et `statusAt` que
	// rejuge l'étape de `deliveredAt` : une vente livrée, annulée, facturée ou clôturée entre sa lecture par la requête et
	// l'écriture refuse la date et les frais de livraison
	->quick(['deliveredAt', 'shipping'], validate: ['canUpdate', 'acceptUpdate', 'isOpen'], lock: ['profile', 'preparationStatus', 'closed', 'invoice', 'deliveredAt', 'statusAt'])
	->update(function($data) {

		$data->e['cPoint'] = \shop\PointLib::getAlphabeticalBySale($data->e);

		if(
			$data->e->isComposition() and
			$data->e->isLocked() === FALSE
		) {

			$data->e['compositionOf'] = \product\ProductLib::getCompositionById($data->e['compositionOf']);
			$data->e['cProduct'] = \selling\SaleLib::getForSale($data->e, excludeComposition: TRUE);
			$data->e['cCategory'] = \product\CategoryLib::getByStructure($data->e['structure'], index: 'id');
			$data->e['cCatalogSearch'] = \catalog\CatalogLib::getByStructure($data->e['structure'], $data->e['type']);

			\selling\ItemLib::generateItemsByCustomer($data->e['cProduct'], $data->e['customer'], $data->e);

			// « Repartir de » recharge le formulaire sur un autre départ, comme à la création (retour du 2026-12-06)
			\selling\CompositionLib::fillForUpdate(
				$data->e,
				GET('from', ['sale', 'plan', 'empty', 'items'], 'items'),
				GET('sale', 'int', 0),
				\selling\Sale::GET('deliveredAt', 'deliveredAt', $data->e['deliveredAt'])
			);

			\selling\ItemLib::fillSold($data->e);
			$data->e['compositionReturns'] ??= \selling\CompositionLib::getReturns($data->e);

		}

		throw new ViewAction($data);

	})
	->update(\payment\PaymentPageLib::updatePayment(), page: 'updatePayment', validate: ['canUpdatePayment', 'acceptUpdatePayment', 'acceptManualPayment'])
	->write('doUpdatePaymentCollection', \payment\PaymentPageLib::doUpdatePaymentCollection(), validate: ['canUpdatePayment'])
	->write('doUpdateNeverPaid', \payment\PaymentPageLib::doUpdateNeverPaid(), validate: ['canUpdatePayment', 'acceptManualPayment'])
	// Le trop-perçu est un règlement : sa garde est celle des règlements (`acceptOverpaid()` par `acceptUpdatePayment()`), et
	// non `acceptWrite()`, qui ferme la vente d'une place au groupe qui en reçoit les règlements
	->update(\payment\PaymentPageLib::updateOverpaid(), page: 'updateOverpaid', validate: ['canUpdatePayment', 'acceptOverpaid'])
	->write('doUpdateOverpaid', \payment\PaymentPageLib::doUpdateOverpaid(), validate: ['canUpdatePayment'])
	->write('doDeletePaymentCollection', \payment\PaymentPageLib::doDeletePaymentCollection(), validate: ['canUpdatePayment'])
	->read('updateShop', function($data) {

		$data->e['cShop'] = \shop\ShopLib::getAroundByStructure($data->e['structure'], $data->e['type']);

		throw new ViewAction($data);

	}, validate: ['canWrite', 'acceptAssociateShop'])
	->write('doAssociateShop', function($data) {
		
		$data->e->validate('acceptAssociateShop');

		\selling\SaleLib::getShopDateForCreate($data->e['structure'], POST('shopDate', '?int'));

		$fw = new FailWatch();

		\selling\SaleLib::associateShop($data->e, $_POST);

		$fw->validate();

		throw new ReloadAction('selling', 'Sale::updated');

	})
	->write('doDissociateShop', function($data) {

		$data->e->validate('acceptDissociateShop');
		\selling\SaleLib::dissociateShop($data->e);

		throw new ReloadAction('selling', 'Sale::updated');

	})
	->read('updateCustomer', function($data) {

		throw new ViewAction($data);

	}, validate: ['canUpdateCustomer', 'acceptUpdateCustomer'])
	->write('doUpdateCustomer', function($data) {

		$fw = new FailWatch();

		$data->e->build(['customer'], $_POST, new \PropertyList('update'));

		$fw->validate();

		\selling\SaleLib::updateCustomerLocked($data->e, $data->e['customer']);

		$fw->validate();

		throw new ReloadAction('selling', 'Sale::customerUpdated');

	}, validate: ['canUpdateCustomer', 'acceptUpdateCustomer'])
	->read('duplicate', function($data) {

		$data->e['hasCustomized'] = \selling\ItemLib::hasCustomized($data->e);

		if($data->e['catalogs']) {
			$data->e['cCatalog'] = $data->e['cCatalog?']();
		} else {
			$data->e['cItem'] = \selling\ItemLib::getBySaleForDuplicate($data->e);
			\selling\GridLib::applyPriceStepsByCustomer($data->e['cItem'], $data->e['customer'], $data->e['type']);
		}

		// Le formulaire porte les champs de TVA de la copie (`SaleLib::buildDuplicate()`), une fois les lignes lues sous la
		// TVA de la vente d'origine
		\selling\SaleLib::fillVat($data->e);

		throw new ViewAction($data);

	}, addValidate: ['acceptDuplicate'])
	->write('doDuplicate', function($data) {

		$fw = new \FailWatch();

		$eSaleNew = \selling\SaleLib::buildDuplicate($data->e, $_POST);

		$fw->validate();

		\selling\SaleLib::duplicate($eSaleNew);

		throw new RedirectAction(\selling\SaleUi::url($eSaleNew).'?success=selling\\Sale::duplicated');
	}, addValidate: ['acceptDuplicate'])
	->read('creditNote', function($data) {

		$data->e['cItem'] = \selling\ItemLib::getBySaleForCreditNote($data->e);
		\selling\GridLib::applyPriceStepsByCustomer($data->e['cItem'], $data->e['customer'], $data->e['type']);

		$data->eTransaction = get_exists('transaction') ? sellingSaleCreditNoteTransaction($data->e, GET('transaction', 'int')) : new \cash\Transaction();

		// Avec ce que le cahier lui propose à la place d'un avoir
		if($data->eTransaction->notEmpty()) {
			$data->eTransaction = \cash\TransactionLib::getWaiting($data->eTransaction['register'], [$data->eTransaction['id']])->first();
		}

		$data->ePaymentStripe = get_exists('stripe') ? \payment\OnlineRefundLib::getPaymentForCreditNote($data->e, GET('stripe', 'int')) : new \payment\Payment();

		$data->e['shippingCredited'] = \selling\SaleLib::isShippingCredited(\selling\SaleLib::getCreditNotes(new Collection([$data->e])));

		throw new ViewAction($data);

	}, addValidate: ['acceptCreditNote'])
	->write('doCreditNote', function($data) {

		$fw = new \FailWatch();

		$eSaleNew = \selling\SaleLib::buildCreditNote($data->e, $_POST);

		$fw->validate();

		$ePaymentStripe = post_exists('stripe') ? \payment\OnlineRefundLib::getPaymentForCreditNote($data->e, POST('stripe', 'int')) : new \payment\Payment();

		// L'avoir d'un remboursement que le cahier a importé constate l'argent sorti, la ligne relue comme à l'ouverture du panneau
		$eTransaction = post_exists('transaction') ? sellingSaleCreditNoteTransaction($data->e, POST('transaction', 'int')) : new \cash\Transaction();

		\selling\SaleLib::creditNote($eSaleNew, $ePaymentStripe, eTransaction: $eTransaction);

		$fw->validate();

		// Le message dit de combien les avoirs passent la vente, ce qu'une adresse ne porte pas : il suit la navigation ajax
		if(
			$eSaleNew['creditNoteExceeded'] > 0.0 and
			Route::getRequestedWith() === 'ajax'
		) {

			$t = new AjaxTemplate();
			$t->ajaxRedirect(\selling\SaleUi::url($eSaleNew), TRUE);
			$t->js()->success('selling', 'Sale::creditNoteExceeded', [
				'eSale' => $data->e,
				'amount' => $eSaleNew['creditNoteExceeded'],
				'previous' => $eSaleNew['creditNotePrevious'],
			]);

			throw new JsonAction($t->pushInstructions()->getOutput());

		}

		throw new RedirectAction(\selling\SaleUi::url($eSaleNew).'?success=selling\\Sale::creditNote');

	}, addValidate: ['acceptCreditNote'])
	->write('doDelete', function($data) {

		$fw = new \FailWatch();

		if(
			$data->e->acceptDeleteStatus() === FALSE or
			$data->e->acceptDeletePaymentStatus() === FALSE
		) {
			\selling\Sale::fail('deletedNotDraft');
		} else if($data->e->acceptDeleteMarketSale() === FALSE) {
			\selling\Sale::fail('deletedMarketSale');
		}

		$fw->validate();

		\selling\SaleLib::delete($data->e);

		$fw->validate();

		throw new RedirectAction(
			$data->e->isComposition() ?
				\selling\CompositionUi::urlOf($data->e, \product\ProductLib::getCompositionById($data->e['compositionOf'])).'success=selling\\Sale::deletedComposition' :
				\structure\StructureUi::urlSellingSales($data->e['structure']).'?success=selling\\Sale::deleted'
		);

	});

new Page(function($data) {

		$data->c = \selling\SaleLib::getByIds(REQUEST('ids', 'array'));

		\selling\Sale::validateBatch($data->c);

		$data->eStructure = $data->c->first()['structure'];

	})
	->post('downloadPdfCollection', function($data) {

		$data->c->validate('canRead');

		$filename = 'sales.pdf';
		$content = \selling\PdfLib::build('/selling/sale:getExport?ids[]='.implode('&ids[]=', $data->c->getIds()).'&template='.urlencode(GET('template')), $filename);

		if($content === NULL) {
			throw new NotExistsAction();
		}

		throw new PdfAction($content, $filename);

	})
	->remote('getExport', 'selling', function($data) {

		\selling\SaleLib::fillForExport($data->c);

		$data->cItem = \selling\ItemLib::extractSummaryBySales($data->c);

		$data->template = GET('template', ['grid', 'line'], fn() => throw new NotExpectedAction());

		\selling\ItemLib::fillSummaryDistribution($data->c, $data->cItem);

		throw new ViewAction($data);

	})
	->post('downloadCsvCollection', function($data) {

		$data->c->validate('canRead', 'canDownload');

		\selling\SaleLib::fillForExport($data->c);

		$hasVat = \selling\CsvLib::hasVat($data->eStructure, $data->c);

		$export = \selling\CsvLib::getExportItemsBySales($data->c, $hasVat);
		array_unshift($export, new \selling\CsvUi()->getExportItemsBySalesHeader($hasVat));

		throw new CsvAction($export, 'ventes.csv');

	})
	->post('doUpdateCanceledCollection', function($data) {

		// `acceptWrite()` : la vente d'une place suit son inscription, un groupe ne l'annule pas
		$data->c->validate('canWrite', 'acceptWrite');

		// Une vente qu'un autre écran a changée depuis l'affichage le dit, plutôt que de refuser sans un mot
		$cSale = sellingSaleGetInOtherStatus($data->c, \selling\Sale::CANCELED)
			->validate('acceptStatusCanceled', onFail: fn() => throw new FailAction('selling\Sale::statusCanceledCollection', [$data->c->count()]));

		// Un montant parti au TPE refuse l'annulation tant que SumUp n'a pas répondu, et celui d'un marché est sur ses ventes
		foreach($cSale as $eSale) {

			if($eSale->isMarket()) {
				\payment\TerminalLib::synchronizeByMarket($eSale);
			} else {
				\payment\TerminalLib::synchronizeBySale($eSale);
			}

		}

		sellingSaleUpdateStatusCollection($cSale, \selling\Sale::CANCELED);

	})
	->post('doUpdateDeliveredCollection', function($data) {

		$data->c->validate('canWrite');

		$cSale = sellingSaleGetInOtherStatus($data->c, \selling\Sale::DELIVERED)
			->validate('acceptStatusDelivered', onFail: fn() => throw new FailAction('selling\Sale::statusDeliveredCollection', [$data->c->count()]));

		sellingSaleUpdateStatusCollection($cSale, \selling\Sale::DELIVERED);

	})
	->post('doUpdatePreparedCollection', function($data) {

		$data->c->validate('canWrite');

		$cSale = sellingSaleGetInOtherStatus($data->c, \selling\Sale::PREPARED)
			->validate('acceptStatusPrepared', onFail: fn() => throw new FailAction('selling\Sale::statusPreparedCollection', [$data->c->count()]));

		sellingSaleUpdateStatusCollection($cSale, \selling\Sale::PREPARED);

	})
	->post('doUpdateConfirmedCollection', function($data) {

		$data->c->validate('canWrite', 'acceptWrite');

		$cSale = sellingSaleGetInOtherStatus($data->c, \selling\Sale::CONFIRMED)
			->validate('acceptStatusConfirmed', onFail: fn() => throw new FailAction('selling\Sale::statusConfirmedCollection', [$data->c->count()]));

		sellingSaleUpdateStatusCollection($cSale, \selling\Sale::CONFIRMED);

	})
	->post('doUpdateSellingCollection', function($data) {

		$data->c->validate('canWrite');

		$cSale = sellingSaleGetInOtherStatus($data->c, \selling\Sale::SELLING)
			->validate('acceptStatusSelling', onFail: fn() => throw new FailAction('selling\Sale::statusSellingCollection'));

		// Le marché, seul de son lot, refuse de s'ouvrir s'il a été annulé ou refermé sur un autre appareil depuis la lecture
		$fw = new FailWatch();

		\selling\SaleLib::updatePreparationStatusCollection($cSale, \selling\Sale::SELLING, new Collection());

		$fw->validate();

		$eSaleMarket = $cSale->first();

		// La page de la vente poste la caisse qu'on y ouvre ; un autre appelant suit le choix déjà fixé du marché
		if(post_exists('device')) {
			throw new RedirectAction(POST('device', 'bool') ? \selling\SaleUi::urlMarketDevice($eSaleMarket) : \selling\SaleUi::urlMarket($eSaleMarket));
		}

		\selling\MarketLib::applyDeviceChoice($cSale);

		throw new RedirectAction(\selling\SaleUi::urlMarketPage($eSaleMarket));

	})
	->post('doUpdateDraftCollection', function($data) {

		$data->c->validate('canWrite');

		$cSale = sellingSaleGetInOtherStatus($data->c, \selling\Sale::DRAFT)
			->validate('acceptStatusDraft', onFail: fn() => throw new FailAction('selling\Sale::statusDraftCollection', [$data->c->count()]));

		sellingSaleUpdateStatusCollection($cSale, \selling\Sale::DRAFT);

	})
	->post('doDeleteCollection', function($data) {

		// `acceptWrite()` en plus : `acceptDelete()` laisse l'inscription supprimer la vente d'une place, pas un groupe
		$data->c->validate('canDelete', 'acceptWrite', 'acceptDelete');

		\selling\SaleLib::deleteCollection($data->c);

		throw new ReloadAction();

	})
	->post('doUpdatePaymentNotPaidCollection', \payment\PaymentPageLib::doUpdatePaymentNotPaidCollection())
	->get('updatePaymentStatusCollection', \payment\PaymentPageLib::getPaymentStatusCollection())
	->post('doUpdatePaymentStatusCollection', \payment\PaymentPageLib::doUpdatePaymentStatusCollection());

new \selling\PdfPage()
	->doDelete(fn($data) => throw new ReloadAction('selling', 'Pdf::deleted'), page: 'doDeleteDocument');

new \structure\StructurePage()
	->write('downloadLabels', function($data) {

		if(POST('checkSales', 'bool')) {

			$data->cSale = \selling\SaleLib::getForLabelsByIds($data->e, POST('sales', 'array'));

			if($data->cSale->empty()) {
				throw new RedirectAction(\structure\StructureUi::urlSellingSalesLabel($data->e).'?error=selling\\Sale::downloadEmpty');
			}

			$data->cSale->validate('canUpdate');

		} else {
			$data->cSale = new Collection();
		}


		$filename = $data->cSale->empty() ?
			'labels-empty.pdf' :
			'labels-'.implode('-', $data->cSale->getIds()).'.pdf';

		$data->content = \selling\PdfLib::buildLabels($data->e, $data->cSale, $filename);

		if($data->content === NULL) {
			throw new NotExistsAction();
		}

		throw new PdfAction($data->content, $filename);

	});
?>

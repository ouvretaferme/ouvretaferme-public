<?php
/**
 * Les gestes d'une livraison et la liste de préparation d'une date. Chaque écriture passe par `DeliveryLib`, seul
 * chemin qui fait entrer une vente d'abonnement dans Livré ou l'en fait sortir.
 */
$getStructure = function($data, bool $validate = TRUE, string $parameter = 'structure'): void {

	$data->eStructure = \structure\StructureLib::getById(INPUT($parameter));

	// La route distante de la feuille n'a personne de connecté : l'action qui a signé son adresse a lu le droit
	if($validate) {
		$data->eStructure->validate('canWriteSelling');
	}

	if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
		throw new NotExistsAction();
	}

	\structure\StructureLib::connectDatabase($data->eStructure, migrate: $validate);

};

// La page de la date lit la structure dans son adresse (`id`), les gestes de la page dans `structure`
$getDate = function($data, bool $validate = TRUE, string $parameter = 'structure') use($getStructure): void {

	$getStructure($data, $validate, $parameter);

	$data->date = \pass\Delivery::INPUT('date', 'date');

	if($data->date === NULL) {
		throw new NotExpectedAction('Missing date');
	}

};

/**
 * Les dates postées ou lues en une seule valeur, chacune une fois et de la plus ancienne à la plus récente.
 *
 * @return list<string>
 */
$getDatesRead = function(string $value): array {

	// Bornée avant d'être découpée, une date valant onze caractères
	$dates = (strlen($value) > 11 * \pass\PassSetting::DATES_MAX) ? [] : array_values(array_unique(explode(',', $value)));

	if(
		$dates === [] or
		array_any($dates, fn(string $date) => \Filter::check('date', $date) === FALSE)
	) {
		throw new NotExpectedAction('Invalid dates');
	}

	sort($dates);

	return $dates;

};

$decodeIds = fn(string $value): array => \pass\DeliveryLib::decodeIds($value) ?? throw new NotExpectedAction('Invalid deliveries');

/**
 * Des livraisons postées par date, `<$name>[<date>]`, dans l'ordre des dates (`DeliveryLib::encodeIds()`), bornées sur
 * l'envoi entier.
 *
 * @return array<string, list<int>>
 */
$getPosted = function(string $name) use($decodeIds): array {

	$deliveries = POST($name, 'string[]');

	if(
		$deliveries === [] or
		count($deliveries) > \pass\PassSetting::DATES_MAX or
		array_any(array_keys($deliveries), fn(int|string $date) => \Filter::check('date', $date) === FALSE)
	) {
		throw new NotExpectedAction('Invalid dates');
	}

	ksort($deliveries);

	$ids = [];
	$total = 0;

	foreach($deliveries as $date => $value) {

		$ids[$date] = $decodeIds($value);
		$total += count($ids[$date]);

		if($total > \pass\PassSetting::IDS_MAX) {
			throw new NotExpectedAction('Too many deliveries');
		}

	}

	return $ids;

};

/**
 * Les livraisons de ces listes, lues à leur date dans la structure : une d'une autre structure ou d'une autre date n'y est pas.
 * Chacune porte ce que lit `Delivery::acceptUndo()`, et `$accept` écarte celles qui ne répondent plus au geste.
 */
$readDeliveries = function(\structure\Structure $eStructure, array $deliveries, ?\Closure $accept = NULL): \Collection {

	$ccDelivery = new \Collection()->setDepth(2);

	foreach($deliveries as $date => $ids) {

		$cDelivery = \pass\DeliveryLib::getByDate($eStructure, $date, $ids);

		if($cDelivery->notEmpty()) {
			$cDelivery->validate('canWrite');
			\pass\DeliveryLib::fillRenewed($cDelivery);
			$ccDelivery[$date] = ($accept === NULL) ? $cDelivery : $cDelivery->find($accept);
		}

	}

	return $ccDelivery;

};

// Une livraison se marque livrée à partir de sa date
$validateDue = function(string $date): void {

	if(\pass\DeliveryLib::isDue($date) === FALSE) {
		$fw = new \FailWatch();
		\pass\Delivery::fail('future');
		$fw->validate();
	}

};

/**
 * Les offres dont « Fermer la date » de la liste de préparation ferme la date : celles à dates qui y livrent. Elles
 * se lisent sur les livraisons, qui portent aussi celles d'une offre archivée dont les abonnés sont encore livrés.
 */
$getOffersByDate = function(\Collection $cDelivery): \Collection {

	$cOffer = new \Collection();

	foreach($cDelivery as $eDelivery) {

		$eOffer = $eDelivery['pass']['offer'];

		if($eOffer->isCount() === FALSE) {
			$cOffer[$eOffer['id']] = $eOffer;
		}

	}

	return $cOffer;

};

// L'offre a une livraison que fermer la date reporterait (`Delivery::acceptMove()`) parmi celles de la date `$cDeliveryDate`
$hasMove = function(\pass\Offer $eOffer, \Collection $cDeliveryDate): bool {
	return $cDeliveryDate->find(fn(\pass\Delivery $e) => $e['pass']['offer']->is($eOffer) and $e->acceptMove())->notEmpty();
};

/**
 * Les offres `$cOffer` qui peuvent fermer `$date`, puis celles qui ne le peuvent pas, rangées par nom pour le
 * panneau. Une offre refusée porte sa raison, `closeRefused` : archivée, sans livraison à reporter parmi celles de la
 * date `$cDeliveryDate`, ou sans date à venir où les reporter. Une offre qui a déjà fermé la date n'est dans aucune
 * des deux, la page de la date la montrant par sa rangée « Date fermée ».
 *
 * @return array{0: \Collection, 1: \Collection}
 */
$splitClosable = function(\Collection $cOffer, string $date, \Collection $cDeliveryDate) use($hasMove): array {

	$cOfferClosable = new \Collection();
	$cOfferRefused = new \Collection();

	foreach($cOffer as $eOffer) {

		if($eOffer->isClosedDate($date)) {
			continue;
		}

		if(
			$eOffer->assertCloseDate() and
			array_key_exists($date, \pass\OfferLib::getClosable($eOffer))
		) {
			$cOfferClosable[$eOffer['id']] = $eOffer;
			continue;
		}

		// Hors de `getClosable()` : une date où rien n'est à reporter, tout y étant livré, ou une date de liste sans date ouverte après elle
		if($eOffer['status'] === \pass\Offer::ARCHIVED) {
			$eOffer['closeRefused'] = 'archived';
		} else if($hasMove($eOffer, $cDeliveryDate)) {
			$eOffer['closeRefused'] = 'next';
		} else {
			$eOffer['closeRefused'] = 'nothing';
		}

		$cOfferRefused[$eOffer['id']] = $eOffer;

	}

	$cOfferRefused->sort(['name' => SORT_ASC]);

	return [$cOfferClosable, $cOfferRefused];

};

// Le refus d'une date dont aucune offre `$cOffer` ne peut fermer : déjà fermée par l'une d'elles, sans livraison à reporter, ou sans date où passer
$failNotClosable = function(\Collection $cOffer, string $date, \Collection $cDeliveryDate) use($hasMove): void {

	if($cOffer->find(fn(\pass\Offer $e) => $e->isClosedDate($date))->notEmpty()) {
		\pass\Offer::fail('closedDates.closed');
	} else if($cOffer->find(fn(\pass\Offer $e) => $hasMove($e, $cDeliveryDate))->empty()) {
		\pass\Offer::fail('closedDates.nothing', ['date' => $date]);
	} else {
		\pass\Offer::fail('closedDates.next', ['date' => $date]);
	}

};

/**
 * Les livraisons cochées dans la liste de la date, lues parmi celles de la structure et de la date (`$cDeliveryDate`) :
 * un identifiant qui n'y est pas, d'une autre structure, d'une autre date ou annulé, refuse tout le geste plutôt que
 * d'en faire une partie. Sans sélection, `$required` à FALSE rend toute la date.
 */
$getSelected = function(\Collection $cDeliveryDate, array $ids, bool $required): \Collection {

	if($ids === []) {

		if($required) {
			throw new NotExpectedAction('Missing deliveries');
		}

		return $cDeliveryDate;

	}

	$ids = array_unique(array_map(intval(...), $ids));

	$cDelivery = $cDeliveryDate->find(fn(\pass\Delivery $e) => in_array($e['id'], $ids, TRUE));

	// Une livraison annulée, décalée ou d'ailleurs refuse le geste entier : la liste lue à l'ouverture n'est plus celle de la date
	if($cDelivery->count() !== count($ids)) {
		$fw = new \FailWatch();
		\pass\Delivery::fail('selection');
		$fw->validate();
	}

	return $cDelivery;

};

/**
 * Ce que sortent la feuille de distribution et l'export : les livraisons cochées, ou toute la date sans sélection, et
 * jamais celles restées sur une date fermée (`Delivery::isOnClosedDate()`). La sélection se juge d'abord sur la date
 * entière (`$getSelected`) : une livraison restée s'écarte, un identifiant d'ailleurs refuse tout.
 *
 * @return array{0: \Collection, 1: \Collection} Les livraisons à sortir, puis celles que la date entière sortirait
 */
$getSheet = function(\Collection $cDeliveryDate, array $ids) use($getSelected): array {

	$filter = fn(\pass\Delivery $e) => $e->isOnClosedDate() === FALSE;

	$cDelivery = $getSelected($cDeliveryDate, $ids, FALSE)->find($filter);

	// Vide, la sélection se lirait comme toute la date dans l'adresse de la feuille (`DeliveryLib::getSheetIds()`)
	if($ids !== [] and $cDelivery->empty()) {
		$fw = new \FailWatch();
		\pass\Delivery::fail('selection');
		$fw->validate();
	}

	return [$cDelivery, $cDeliveryDate->find($filter)];

};

/**
 * Les offres que nomme le message d'une date fermée ou rouverte : celles du geste, `$cOffer`, ou aucune quand il porte sur
 * toutes celles de la date, `$cOfferDate`.
 */
$getOfferNames = function(\Collection $cOffer, \Collection $cOfferDate): array {

	if(
		$cOfferDate->notEmpty() and
		$cOfferDate->find(fn(\pass\Offer $e) => $cOffer->offsetExists($e['id']) === FALSE)->empty()
	) {
		return [];
	}

	$names = $cOffer->getColumn('name');
	sort($names, SORT_NATURAL | SORT_FLAG_CASE);

	return $names;

};

/**
 * Ce que doit chaque abonnement d'une liste de livraisons du `$date`, comme sur la console, avec toutes ses échéances
 * jusqu'à ce jour (`PaymentLib::fillLate()`).
 * Chaque livraison lit son abonnement dans sa propre copie, et un abonnement peut avoir plusieurs livraisons à la même
 * date : toutes reprennent celui que la lecture groupée a rempli, et une seule porte son règlement (`paymentShown`), un
 * abonné livré deux fois ne devant pas deux fois : la première à faire, sinon la première livrée, dans l'ordre de la page.
 * Rend les abonnements, chacun une fois.
 */
$fillOwed = function(\Collection $cDelivery, string $date): \Collection {

	$cPass = $cDelivery->getColumnCollection('pass', 'pass');
	\pass\PaymentLib::fillLate(new Collection([$cPass]), $date);

	$shown = [];

	foreach([\pass\Delivery::PLANNED, \pass\Delivery::DONE] as $status) {

		foreach($cDelivery as $eDelivery) {

			if($eDelivery['status'] === $status) {
				$shown[$eDelivery['pass']['id']] ??= $eDelivery['id'];
			}

		}

	}

	foreach($cDelivery as $eDelivery) {

		$passId = $eDelivery['pass']['id'];

		$eDelivery['pass'] = $cPass[$passId];
		$eDelivery['paymentShown'] = ($shown[$passId] === $eDelivery['id']);

	}

	return $cPass;

};

// Ce qu'accepte un état. `done()` ne relit pas les dates fermées de l'offre, que `Delivery::getSaleStatus()` écarte
$acceptStatus = function(\pass\Delivery $eDelivery, string $status): bool {

	if($status === \selling\Sale::DELIVERED) {
		return ($eDelivery->getSaleStatus() !== NULL and $eDelivery->acceptDone());
	}

	if($status === \selling\Sale::CONFIRMED and $eDelivery['status'] === \pass\Delivery::DONE) {
		return $eDelivery->acceptUndo();
	}

	return $eDelivery->acceptSaleStatus($status);

};

// La clôture a compté les livraisons de cette date
$validateFrozen = function(\structure\Structure $eStructure, string $date): void {

	if(\pass\DeliveryLib::isFrozen($eStructure, $date)) {
		$fw = new \FailWatch();
		\pass\Delivery::fail('frozenDate', ['date' => $date]);
		$fw->validate();
	}

};

/**
 * Ce qui refuse le geste entier avant la première écriture : une date d'un exercice clos, une date à venir pour « Livré », et un
 * client désactivé dont la vente reste à créer. `$inactive` dit ce dernier refus selon ce que l'écran permet : décocher la date,
 * décocher la livraison, passer par la page de la date, ou seulement réactiver la fiche.
 */
$validateUpdate = function(\structure\Structure $eStructure, string $status, array $dates, \Collection $ccDelivery, string $inactive) use($validateDue, $validateFrozen): void {

	$fw = new \FailWatch();

	foreach($dates as $date) {

		$validateFrozen($eStructure, $date);

		if($status === \selling\Sale::DELIVERED) {
			$validateDue($date);
		}

	}

	foreach($ccDelivery as $date => $cDelivery) {

		$eDelivery = $cDelivery->find(fn(\pass\Delivery $e) => $e->isCustomerInactive(), limit: 1);

		if($eDelivery->notEmpty()) {
			\pass\Delivery::fail($inactive, ['customer' => $eDelivery['pass']['customer']->getName(), 'date' => $date]);
			$fw->validate();
		}

	}

};

// Toutes les offres de la structure : une archivée a des abonnés encore livrés
$getOffers = fn(\structure\Structure $eStructure): \Collection => new \Collection()
	->mergeCollection(\pass\OfferLib::getByStructure($eStructure), reindex: FALSE)
	->mergeCollection(\pass\OfferLib::getArchivedByStructure($eStructure), reindex: FALSE);

/**
 * Passe à `$status` les livraisons postées, d'une pastille, de la barre des dates cochées ou de la page d'une date, de la plus
 * ancienne date à la plus récente. Comme dans la liste des ventes, un refus connu d'avance arrête tout avant d'écrire, et une
 * livraison qui a changé depuis l'ouverture de la page garde son état : le message dit combien. Une autre arrivée depuis n'est
 * pas touchée.
 *
 * `from` est l'état d'où partent les livraisons, quand le geste n'en vise qu'un : une confirmée passée entre-temps à Préparé
 * n'est pas livrée par la pastille « Confirmé ». Le retour à Confirmé d'une préparée le porte toujours, sans quoi une livraison
 * livrée entre-temps y reviendrait sans le panneau qui dit ce que cela rend. Seul ce panneau ne le porte pas : il envoie à part,
 * dans `prepared`, celles qu'il a annoncées préparées, et une livrée depuis s'écarte pour la même raison.
 */
$updateStatusCollection = function($data, string $status) use($getStructure, $decodeIds, $getPosted, $readDeliveries, $acceptStatus, $validateUpdate): never {

	$getStructure($data);

	// Comme pour toute vente (`SaleLib::updatePreparationStatusCollection()`)
	if($status === \selling\Sale::DELIVERED) {
		$data->eStructure->validateLegalInfo();
	}

	$from = POST('from', [\selling\Sale::CONFIRMED, \selling\Sale::PREPARED]);

	// Illisible, il se lirait comme absent, et le geste reprendrait une livrée
	if($from === NULL and post_exists('from')) {
		throw new NotExpectedAction('Invalid from');
	}

	$prepared = post_exists('prepared') ? array_flip($decodeIds(POST('prepared', 'string', ''))) : [];

	$data->status = $status;
	$data->origin = POST('origin', ['dates']);
	$data->isPanel = ($status === \selling\Sale::CONFIRMED and $from === NULL);

	$deliveries = $getPosted('deliveries');
	$total = array_sum(array_map(count(...), $deliveries));

	$ccDelivery = $readDeliveries($data->eStructure, $deliveries, fn(\pass\Delivery $e) => (
		$acceptStatus($e, $status) and
		($from === NULL or $e->getSaleStatus() === $from) and
		(isset($prepared[$e['id']]) === FALSE or $e['status'] === \pass\Delivery::PLANNED)
	));

	if($data->origin === 'dates' and $from === NULL) {
		$inactive = 'customerInactive.date';
	} else if($total === 1) {
		$inactive = 'customerInactive';
	} else {
		$inactive = ($data->origin === 'dates') ? 'customerInactive.others' : 'customerInactive.selected';
	}

	$validateUpdate($data->eStructure, $status, array_keys($deliveries), $ccDelivery, $inactive);

	$data->dates = [];
	$data->cDeliveryUpdated = new \Collection();

	foreach($ccDelivery as $date => $cDelivery) {

		$cDeliverySkipped = new \Collection();

		\pass\DeliveryLib::updateStatusCollection($cDelivery, $status, $cDeliverySkipped);

		$cDeliveryUpdated = $cDelivery->find(fn(\pass\Delivery $e) => $cDeliverySkipped->offsetExists($e['id']) === FALSE);

		// Le message ne cite que les dates où ce geste a écrit
		if($cDeliveryUpdated->notEmpty()) {
			$data->dates[] = $date;
			$data->cDeliveryUpdated->mergeCollection($cDeliveryUpdated, reindex: FALSE);
		}

	}

	$data->done = $data->cDeliveryUpdated->count();
	$data->skipped = $total - $data->done;

	throw new ViewAction($data);

};

// La phrase que partagent toutes les livraisons refusées par « Annulé », NULL quand elles en ont plusieurs ou aucune
$getCancelMessage = function(\Collection $cDeliveryFailed): ?string {

	$fw = new \FailWatch();
	$messages = [];

	foreach($cDeliveryFailed as $eDelivery) {
		$messages[] = implode(' ', array_filter(array_map(fn(array $fail) => $fw->getMessage($fail[0], $fail[1], $fail[2]), $eDelivery['cancelFails'])));
	}

	$messages = array_unique($messages);

	return (count($messages) === 1 and first($messages) !== '') ? first($messages) : NULL;

};

/**
 * Les livraisons postées par « Annulé », le panneau comme son envoi : celles d'une pastille Confirmé ou Préparé (`from`), à une
 * seule date. Une livraison qui n'est plus dans l'état ou à la date de la pastille n'y est pas. Rend le nombre de livraisons postées.
 */
$readCanceled = function($data) use($getPosted, $readDeliveries, $validateFrozen): int {

	$data->from = POST('from', [\selling\Sale::CONFIRMED, \selling\Sale::PREPARED]);

	if($data->from === NULL) {
		throw new NotExpectedAction('Invalid from');
	}

	$deliveries = $getPosted('deliveries');

	if(count($deliveries) > 1) {
		throw new NotExpectedAction('Several dates');
	}

	$data->date = array_key_first($deliveries);

	$validateFrozen($data->eStructure, $data->date);

	$data->cDelivery = $readDeliveries($data->eStructure, $deliveries, fn(\pass\Delivery $e) => $e->getSaleStatus() === $data->from)[$data->date] ?? new \Collection();

	return count($deliveries[$data->date]);

};

// La feuille de distribution d'une date sur ces livraisons, telle que la vue la lit
$getSheetData = function(\structure\Structure $eStructure, string $date, \Collection $cDelivery) use($fillOwed): array {

	$cPass = $fillOwed($cDelivery, $date);

	return [
		'ccDelivery' => \pass\DeliveryLib::groupByCustomer($cDelivery),
		'deliveries' => $cDelivery->count(),
		'unpaid' => $cPass->find(fn(\pass\Pass $e) => $e->getOwedOn($date) > 0.0)->count(),
		'products' => \pass\DeliveryLib::getSummary($cDelivery),
		'cOfferClosed' => \pass\OfferLib::getByStructure($eStructure)->find(fn(\pass\Offer $e) => $e->isClosedDate($date)),
	];

};

new Page()
	->get('/ferme/{id}/abonnements/livraisons/{date}', function($data) use($getDate, $getOffersByDate, $splitClosable, $fillOwed) {

		$getDate($data, parameter: 'id');

		$cDeliveryDate = \pass\DeliveryLib::getByDate($data->eStructure, $data->date);

		// Comme la feuille de distribution (`getPdf`) : les produits dans l'ordre des livraisons, les clients rangés, les
		// livraisons d'un même client à la suite. « À préparer » ne compte ni les préparées, ni les livrées, ni celles d'une date
		// fermée
		$data->products = \pass\DeliveryLib::getSummary($cDeliveryDate->find(fn(\pass\Delivery $e) => $e->getSaleStatus() === \selling\Sale::CONFIRMED));
		$data->cDelivery = \pass\DeliveryLib::groupByCustomer($cDeliveryDate)->linearize(FALSE);
		$data->creatable = $data->cDelivery->find(fn(\pass\Delivery $e) => ($e->acceptCreateSale() and $e->isCustomerInactive() === FALSE))->count();
		$data->due = \pass\DeliveryLib::isDue($data->date);

		$cPass = $fillOwed($data->cDelivery, $data->date);

		// Les abonnements qui doivent, autant que la page « Reste dû » de la date a de lignes. Comme sur la feuille, une échéance
		// qui tombe d'ici la date est à régler ce jour-là
		$data->owed = $cPass->find(fn(\pass\Pass $e) => $e->getOwedOn($data->date) > 0.0)->count();

		// « Remettre à livrer » ne se montre que sur une livraison où le geste est ouvert (`Delivery::acceptUndo()`)
		\pass\PassLib::fillRenewedByPasses($cPass);

		// « À décaler » ou « À annuler » d'une livraison restée sur une date fermée (`Delivery::isToMove()`)
		\pass\DeliveryLib::fillMoveDates($data->cDelivery);

		// La saisie de la recherche, que `PassSearch` garde dans l'adresse de la page pour qu'un rechargement la rende
		$data->search = GET('search', default: '');

		// « Fermer la date » est là dès qu'une offre du jour peut la fermer, le panneau nommant les autres
		[$cOfferClosable] = $splitClosable($getOffersByDate($data->cDelivery), $data->date, $data->cDelivery);
		$data->closable = $cOfferClosable->notEmpty();

		// Chaque offre qui a fermé la date porte où sont parties ses livraisons, pour la confirmation de « Rouvrir »
		$data->cOfferClosed = \pass\OfferLib::getByStructure($data->eStructure)->find(fn(\pass\Offer $e) => $e->isClosedDate($data->date));
		$reopenDates = \pass\DeliveryLib::getReopenDates($data->eStructure, $data->cOfferClosed, [$data->date]);

		foreach($data->cOfferClosed as $eOffer) {
			$eOffer['reopenDates'] = $reopenDates[$eOffer['id']][$data->date];
		}

		throw new ViewAction($data);

	})
	->get('reopenDate', function($data) {

		$data->eStructure = \structure\StructureLib::getById(GET('structure'));
		$data->eStructure->validate('canWriteSelling', 'canManage');

		if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
			throw new NotExistsAction();
		}

		\structure\StructureLib::connectDatabase($data->eStructure);

		$data->eOffer = \pass\OfferLib::getById(GET('offer'));
		$data->eOffer->validateProperty('structure', $data->eStructure);
		$data->eOffer->validate('canCloseDate');
		$data->eOffer->validate('acceptCloseDate', onFail: fn() => throw new FailAction('pass\Offer::closedDates.refused'));

		$cOffer = new \Collection([$data->eOffer['id'] => $data->eOffer]);
		$data->reopenDates = \pass\DeliveryLib::getReopenDates($data->eStructure, $cOffer, $data->eOffer->getClosedDatesNext())[$data->eOffer['id']];

		throw new ViewAction($data);

	})
	->get('closeDate', function($data) use($getOffersByDate, $splitClosable, $failNotClosable) {

		$data->eStructure = \structure\StructureLib::getById(INPUT('structure'));
		$data->eStructure->validate('canWriteSelling', 'canManage');

		if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
			throw new NotExistsAction();
		}

		\structure\StructureLib::connectDatabase($data->eStructure);

		$data->date = \pass\Delivery::INPUT('date', 'date');
		$data->eOffer = \pass\OfferLib::getById(INPUT('offer'));
		$data->cOfferRefused = new \Collection();
		$data->cOfferCount = new \Collection();

		// Depuis la console, l'offre choisit la date, la première qu'elle peut fermer à partir d'aujourd'hui sans date postée
		if($data->eOffer->notEmpty()) {

			$data->eOffer->validateProperty('structure', $data->eStructure);
			$data->eOffer->validate('canCloseDate');
			$data->eOffer->validate('acceptCloseDate', onFail: fn() => throw new FailAction('pass\Offer::closedDates.refused'));

			$data->closableDates = \pass\OfferLib::getClosable($data->eOffer);

			if(
				$data->date === NULL or
				array_key_exists($data->date, $data->closableDates) === FALSE
			) {
				$data->date = array_find(array_keys($data->closableDates), fn(string $date) => $date >= \Clock::date()) ?? array_key_first($data->closableDates);
			}

			$data->cOffer = new \Collection([$data->eOffer['id'] => $data->eOffer]);
			$cDeliveryDate = ($data->date === NULL) ? new \Collection() : \pass\DeliveryLib::getByDate($data->eStructure, $data->date);

		} else {

			if($data->date === NULL) {
				throw new NotExpectedAction('Missing date');
			}

			$data->closableDates = [];

			$cDeliveryDate = \pass\DeliveryLib::getByDate($data->eStructure, $data->date);
			$cOfferDate = $getOffersByDate($cDeliveryDate);

			[$data->cOffer, $data->cOfferRefused] = $splitClosable($cOfferDate, $data->date, $cDeliveryDate);

			// Sans date fixée, une offre à la demande n'a rien à fermer, et le panneau le dit
			$data->cOfferCount = $cDeliveryDate->getColumnCollection('pass')->getColumnCollection('offer', 'offer')->find(fn(\pass\Offer $e) => $e->isCount());

			// Une liste de préparation restée ouverte pendant qu'une autre page fermait la date rend l'alerte de « Fermer la date »
			if($data->cOffer->empty()) {

				$fw = new \FailWatch();

				// Une date dont toutes les livraisons sont parties n'a plus d'offre qui y livre : les offres de la structure disent si elle est fermée
				$failNotClosable($cOfferDate->empty() ? \pass\OfferLib::getByStructure($data->eStructure) : $cOfferDate, $data->date, $cDeliveryDate);

				$fw->validate();

			}

		}

		if($data->date === NULL) {
			$data->late = FALSE;
			$data->cDelivery = new \Collection();
			$data->done = 0;
		} else {

			$data->late = \pass\DeliveryLib::isLate($data->date);
			$data->cDelivery = \pass\DeliveryLib::getCloseReport($cDeliveryDate, $data->cOffer, $data->date);

			// Depuis la liste de la date, ce qui y reste livré se compte sur toute la date, offres qui ne la ferment pas comprises
			$cDeliveryDone = $data->eOffer->empty() ? $cDeliveryDate : $data->cDelivery;
			$data->done = $cDeliveryDone->find(fn(\pass\Delivery $e) => $e['status'] === \pass\Delivery::DONE)->count();

		}

		throw new ViewAction($data);

	})
	->post('doCloseDate', function($data) use($getDate, $getOffersByDate, $splitClosable, $failNotClosable, $getOfferNames) {

		$getDate($data);

		// Fermer une date reporte les livraisons de toutes ses offres : le droit de l'offre (`Offer::canCloseDate()`)
		$data->eStructure->validate('canManage');

		$eOffer = \pass\OfferLib::getById(POST('offer'));
		$cDeliveryDate = \pass\DeliveryLib::getByDate($data->eStructure, $data->date);

		if($eOffer->notEmpty()) {
			$eOffer->validateProperty('structure', $data->eStructure);
			$eOffer->validate('acceptCloseDate', onFail: fn() => throw new FailAction('pass\Offer::closedDates.refused'));
			$cOffer = new \Collection([$eOffer['id'] => $eOffer]);
		} else {
			$cOffer = $getOffersByDate($cDeliveryDate);
		}

		// Depuis la liste, la date se ferme pour les offres qui le peuvent, les autres gardant leurs livraisons
		[$cOfferClosable] = $splitClosable($cOffer, $data->date, $cDeliveryDate);

		// Jugées avant le geste, qui reporte leurs livraisons : une offre qui a déjà fermé la date n'y livre plus
		$offers = $getOfferNames($cOfferClosable, $getOffersByDate($cDeliveryDate)->find(fn(\pass\Offer $e) => $e->isClosedDate($data->date) === FALSE));

		$fw = new \FailWatch();

		// Un second envoi, ou un panneau resté ouvert pendant qu'une autre page fermait la date, rend une alerte et n'écrit rien
		if($cOfferClosable->empty()) {
			$failNotClosable($cOffer->empty() ? \pass\OfferLib::getByStructure($data->eStructure) : $cOffer, $data->date, $cDeliveryDate);
		} else {
			\pass\DeliveryLib::closeDate($cOfferClosable, $data->date);
		}

		$fw->validate();

		throw new ReloadAction('pass', 'Delivery::dateClosed', ['date' => $data->date, 'offers' => $offers]);

	})
	/**
	 * La feuille de distribution, fabriquée comme celle d'une AMAP (`amap/page/sheet.p.php`) : Puppeteer lit la route
	 * distante, dont l'adresse signée dit si le téléphone des clients s'imprime.
	 */
	->get('pdf', function($data) use($getDate, $getSheet) {

		$getDate($data);

		// La sélection se juge ici, avant d'entrer dans l'adresse signée que la route distante relira
		[$cDelivery, $cDeliverySheet] = $getSheet(\pass\DeliveryLib::getByDate($data->eStructure, $data->date), GET('ids', 'array'));
		$ids = \pass\DeliveryLib::getSheetIds($cDelivery, $cDeliverySheet);

		$filename = \pass\DeliveryUi::getPdfFilename($data->date);
		$content = \main\PdfLib::build(\pass\DeliveryUi::getPdfUrl($data->eStructure, $data->date, $ids), $filename, footer: \main\PdfUi::getPagingFooter());

		if($content === NULL) {
			throw new NotExistsAction();
		}

		throw new PdfAction($content, $filename);

	})
	// Clé distante `selling`, celle que `PdfLib::build()` signe : la signature couvre `phone` et `ids`, que l'action `pdf`
	// a posés. Les livraisons restent bornées à la structure et à la date de l'adresse.
	->remote('getPdf', 'selling', function($data) use($getDate, $getSheet, $getSheetData) {

		$getDate($data, FALSE);

		[$cDelivery] = $getSheet(\pass\DeliveryLib::getByDate($data->eStructure, $data->date), GET('ids', 'array'));

		[
			'ccDelivery' => $data->ccDelivery,
			'deliveries' => $data->deliveries,
			'unpaid' => $data->unpaid,
			'products' => $data->products,
			'cOfferClosed' => $data->cOfferClosed,
		] = $getSheetData($data->eStructure, $data->date, $cDelivery);

		$data->phone = GET('phone', 'bool');

		throw new ViewAction($data);

	})
	// La feuille de chaque date cochée dans l'onglet « Livraisons », l'une après l'autre dans un seul fichier. Des dates
	// suffisent à l'adresse signée : leurs identifiants y dépasseraient ce que nginx accepte
	->get('pdfDates', function($data) use($getStructure, $getDatesRead, $getOffers) {

		$getStructure($data);

		// Une date dont les livraisons sont parties depuis la page ouverte n'a pas de feuille
		$states = array_filter(\pass\DeliveryLib::getStates($data->eStructure, $getDatesRead(GET('dates') ?? ''), $getOffers($data->eStructure)));
		$dates = array_keys($states);

		$fw = new \FailWatch();

		if($dates === []) {
			\pass\Delivery::fail('selection');
		} else if(\pass\DeliveryLib::acceptSheet($states) === FALSE) {
			\pass\Delivery::fail('sheet.max');
		}

		$fw->validate();

		$filename = \pass\DeliveryUi::getPdfDatesFilename($dates);
		$content = \main\PdfLib::build(\pass\DeliveryUi::getPdfDatesUrl($data->eStructure, $dates), $filename, footer: \main\PdfUi::getPagingFooter());

		if($content === NULL) {
			throw new NotExistsAction();
		}

		throw new PdfAction($content, $filename);

	})
	->remote('getPdfDates', 'selling', function($data) use($getStructure, $getDatesRead, $getSheet, $getSheetData) {

		$getStructure($data, FALSE);

		$data->sheets = [];

		foreach($getDatesRead(GET('dates') ?? '') as $date) {

			[$cDelivery] = $getSheet(\pass\DeliveryLib::getByDate($data->eStructure, $date), []);

			// Une date dont les livraisons sont parties depuis la page ouverte n'a pas de feuille
			if($cDelivery->notEmpty()) {
				$data->sheets[$date] = $getSheetData($data->eStructure, $date, $cDelivery);
			}

		}

		$data->phone = GET('phone', 'bool');

		throw new ViewAction($data);

	})
	// La garde de tous les exports CSV du dépôt (`amap/page/csv.p.php`), le fichier portant le contact des clients
	->get('csv', function($data) use($getDate, $getSheet, $fillOwed) {

		$getDate($data);
		$data->eStructure->validate('canPersonalData');

		[$cDelivery] = $getSheet(\pass\DeliveryLib::getByDate($data->eStructure, $data->date), GET('ids', 'array'));
		$fillOwed($cDelivery, $data->date);

		$ccDelivery = \pass\DeliveryLib::groupByCustomer($cDelivery);

		throw new CsvAction(new \pass\DeliveryUi()->getExport($ccDelivery, $data->date), 'livraisons-'.$data->date.'.csv');

	})
	->post('doReopenDate', function($data) use($getDate, $getOffersByDate, $getOfferNames) {

		$getDate($data);

		$eOffer = \pass\OfferLib::getById(POST('offer'));
		$eOffer->validateProperty('structure', $data->eStructure);
		$eOffer->validate('canCloseDate');
		$eOffer->validate('acceptCloseDate', onFail: fn() => throw new FailAction('pass\Offer::closedDates.refused'));

		// Les offres de la date, celles qui l'ont fermée comprises, qu'aucune livraison n'y montre plus
		$cOfferDate = $getOffersByDate(\pass\DeliveryLib::getByDate($data->eStructure, $data->date));
		$cOfferDate->mergeCollection(\pass\OfferLib::getByStructure($data->eStructure)->find(fn(\pass\Offer $e) => $e->isClosedDate($data->date)));

		$fw = new \FailWatch();

		\pass\DeliveryLib::reopenDate($eOffer, $data->date);

		$fw->validate();

		$offers = $getOfferNames(new \Collection([$eOffer['id'] => $eOffer]), $cOfferDate);

		throw new ReloadAction('pass', 'Delivery::dateReopened', ['date' => $data->date, 'offers' => $offers]);

	})
	->get('createSales', function($data) use($getDate) {

		$getDate($data);

		$cDeliveryDate = \pass\DeliveryLib::getByDate($data->eStructure, $data->date);

		// Le panneau liste par offre les livraisons dont la vente est à créer, et replie les autres lignes de la date sous leur motif
		$isCreated = fn(\pass\Delivery $e) => ($e->acceptCreateSale() and $e->isCustomerInactive() === FALSE);

		$data->cDelivery = \pass\DeliveryLib::sortByOffer($cDeliveryDate->find($isCreated));
		$data->cDeliveryOther = \pass\DeliveryLib::sortByOffer($cDeliveryDate->find(fn(\pass\Delivery $e) => $isCreated($e) === FALSE));

		\pass\DeliveryLib::fillAmounts($data->cDelivery);

		// Le repli « Date fermée » dit ce que devient chaque livraison restée (`Delivery::isToMove()`)
		\pass\DeliveryLib::fillMoveDates($data->cDeliveryOther);

		throw new ViewAction($data);

	})
	->post('doCreateSales', function($data) use($getDate) {

		$getDate($data);

		$cDeliverySkipped = new \Collection();
		$created = \pass\DeliveryLib::createSales($data->eStructure, $data->date, $cDeliverySkipped);

		// Un client de deux livraisons ce jour-là se nomme une fois
		$cCustomer = $cDeliverySkipped->getColumnCollection('pass')->getColumnCollection('customer', 'customer');

		throw new ReloadAction('pass', 'Delivery::salesCreated', ['count' => $created, 'skipped' => $cDeliverySkipped->count(), 'customers' => array_values($cCustomer->makeArray(fn(\selling\Customer $e) => $e->getName()))]);

	})
	// Les trois états du menu d'une livraison, sous les noms de ceux d'une vente (`selling/page/sale.p.php`)
	->post('doUpdateDeliveredCollection', function($data) use($updateStatusCollection) {
		$updateStatusCollection($data, \selling\Sale::DELIVERED);
	})
	->post('doUpdatePreparedCollection', function($data) use($updateStatusCollection) {
		$updateStatusCollection($data, \selling\Sale::PREPARED);
	})
	->post('doUpdateConfirmedCollection', function($data) use($updateStatusCollection) {
		$updateStatusCollection($data, \selling\Sale::CONFIRMED);
	})
	/**
	 * « Repasser à Confirmé », pesé avant le geste comme « Remettre à livrer » une seule livraison (`undo`) : celles cochées sur
	 * la page d'une date, ou celles de la pastille « Livré » d'une date de l'onglet (`origin`).
	 */
	->post('undoCollection', function($data) use($getStructure, $getPosted, $readDeliveries, $acceptStatus) {

		$getStructure($data);

		$deliveries = $getPosted('deliveries');

		$data->date = array_key_first($deliveries);
		$data->origin = POST('origin', ['dates']);

		$cDelivery = $readDeliveries($data->eStructure, [$data->date => $deliveries[$data->date]])[$data->date] ?? new \Collection();
		$cDeliveryAccepted = $cDelivery->find(fn(\pass\Delivery $e) => $acceptStatus($e, \selling\Sale::CONFIRMED));

		// La page n'offre le geste que sur une livraison qui l'accepte : aucune ne l'accepte plus
		if($cDeliveryAccepted->empty()) {
			$fw = new \FailWatch();
			\pass\Delivery::fail('selection');
			$fw->validate();
		}

		$isDone = fn(\pass\Delivery $e) => ($e['status'] === \pass\Delivery::DONE);

		$data->cDelivery = $cDeliveryAccepted->find($isDone);
		$data->cDeliveryPrepared = $cDeliveryAccepted->find(fn(\pass\Delivery $e) => $isDone($e) === FALSE);
		$data->cDeliveryLeft = $cDelivery->find(fn(\pass\Delivery $e) => ($isDone($e) and $e->acceptUndo() === FALSE));
		$data->ids = \pass\DeliveryLib::encodeIds($cDeliveryAccepted->getIds());
		$data->idsPrepared = \pass\DeliveryLib::encodeIds($data->cDeliveryPrepared->getIds());

		\pass\DeliveryLib::fillWalletRefundedByPasses($data->cDelivery);
		$data->cDeliveryUndone = \pass\DeliveryLib::getUndone($data->cDelivery);

		throw new ViewAction($data);

	})
	// « Annulé » d'une pastille : ce que le geste change, avant de l'écrire. Comme « Annuler une livraison » (`cancel`), réservé à qui administre
	->post('cancelCollection', function($data) use($getStructure, $readCanceled, $getOffers) {

		$getStructure($data);
		$data->eStructure->validate('canManage');

		$readCanceled($data);

		// Toutes livrées, décalées ou annulées depuis l'ouverture de la page
		if($data->cDelivery->empty()) {
			$fw = new \FailWatch();
			\pass\Delivery::fail('selection');
			$fw->validate();
		}

		\pass\DeliveryLib::fillCancelRefusals($data->cDelivery);

		$data->cDeliveryRefused = $data->cDelivery->find(fn(\pass\Delivery $e) => $e['cancelRefusal'] !== NULL);
		$data->cDelivery = $data->cDelivery->find(fn(\pass\Delivery $e) => $e['cancelRefusal'] === NULL);

		$data->ids = \pass\DeliveryLib::encodeIds($data->cDelivery->getIds());

		// Sans livraison à annuler, le panneau dit le geste qui ouvrirait chacune
		if($data->cDelivery->empty()) {
			\pass\DeliveryLib::fillInvoiceable($data->cDeliveryRefused);
			$data->effects = [];
			$data->left = 0;
		} else {
			$data->effects = \pass\DeliveryLib::getCancelEffects($data->cDelivery);

			// Celles de l'autre pastille, que le geste laisse
			$left = ($data->from === \selling\Sale::CONFIRMED) ? \selling\Sale::PREPARED : \selling\Sale::CONFIRMED;
			$data->left = \pass\DeliveryLib::getStates($data->eStructure, [$data->date], $getOffers($data->eStructure))[$data->date][$left]['count'] ?? 0;

		}

		throw new ViewAction($data);

	})
	->post('doUpdateCanceledCollection', function($data) use($getStructure, $readCanceled, $getCancelMessage) {

		$getStructure($data);
		$data->eStructure->validate('canManage');

		$total = $readCanceled($data);

		$cDeliverySkipped = new \Collection();
		$cDeliveryFailed = new \Collection();

		\pass\DeliveryLib::cancelCollection($data->cDelivery, $data->from, $cDeliverySkipped, $cDeliveryFailed);

		$cDeliveryCanceled = $data->cDelivery->find(fn(\pass\Delivery $e) => (
			$cDeliverySkipped->offsetExists($e['id']) === FALSE and
			$cDeliveryFailed->offsetExists($e['id']) === FALSE
		));

		$data->done = $cDeliveryCanceled->count();
		$data->failed = $cDeliveryFailed->count();
		$data->skipped = $total - $data->done - $data->failed;

		[$data->creditNotes, $data->amount] = \pass\DeliveryLib::getCreditNotes($cDeliveryCanceled);

		// Aucune annulée : la réponse est un refus, et la liste se relit quand même
		if($data->done === 0) {
			$fw = new \FailWatch();
			\pass\Delivery::fail('notCanceledCollection', [
				'skipped' => $data->skipped,
				'failed' => $data->failed,
				'message' => ($data->skipped === 0) ? $getCancelMessage($cDeliveryFailed) : NULL,
			]);
			$data->fw = $fw;
		}

		throw new ViewAction($data);

	})
	/**
	 * La synthèse des dates cochées dans l'onglet « Livraisons » : ce qu'il faut préparer en tout, par produit et par client, et
	 * ce que chaque date en livre. Elle ne crée aucune vente, et s'ouvre à qui lit l'onglet.
	 */
	->get('summary', function($data) use($getDatesRead, $getOffers) {

		$data->eStructure = \structure\StructureLib::getById(GET('structure'))->validate('canSelling');

		if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
			throw new NotExistsAction();
		}

		\structure\StructureLib::connectDatabase($data->eStructure);

		$dates = $getDatesRead(GET('dates') ?? '');

		$cOffer = $getOffers($data->eStructure);

		$cDelivery = \pass\DeliveryLib::getByDates($data->eStructure, $dates, $cOffer);

		$data->dates = \pass\DeliveryLib::countByDates($cDelivery);
		$data->turnovers = \pass\DeliveryLib::getTurnovers($data->eStructure, array_keys($data->dates), $cOffer);
		$data->ccItemProduct = \pass\DeliveryLib::getItemsByProduct($cDelivery);
		$data->ccItemCustomer = \pass\DeliveryLib::getItemsByCustomer($data->ccItemProduct);

		throw new ViewAction($data);

	});

// Les gestes « Livré » et « Confirmé » du menu d'état d'une vente d'abonnement, qui passent par sa livraison.
$getBySale = function($data): \pass\Delivery {

	$eDelivery = \pass\DeliveryLib::getBySale(\selling\SaleLib::getById(INPUT('sale', 'int')));

	if($eDelivery->empty()) {
		throw new NotExistsAction('pass\Delivery');
	}

	if(\pass\PassSetting::isProducerActive($eDelivery['structure']) === FALSE) {
		throw new NotExistsAction();
	}

	\structure\StructureLib::connectDatabase($eDelivery['structure'], migrate: $eDelivery->canRead());

	$eDelivery['pass'] = \pass\PassLib::getById($eDelivery['pass']['id'], \pass\Pass::getSelection());
	\pass\PassLib::fillRenew($eDelivery['pass']);

	return $eDelivery;

};

new Page()
	->post('doDoneSale', function($data) use($getBySale) {

		$fw = new \FailWatch();

		$eDelivery = $getBySale($data);
		$eDelivery->validate('canWrite');

		// Livrée ou annulée depuis l'ouverture de la liste, la livraison ne se juge plus sur son exercice ni sur sa date :
		// l'une réussit, l'autre dit qu'elle est annulée, même dans un exercice clos ou avant sa date
		if($eDelivery['status'] === \pass\Delivery::PLANNED) {

			// La liste des ventes offre « Livré » sans lire l'exercice de la livraison : le refus le dit ici
			if($eDelivery->isFrozen()) {
				\pass\Delivery::fail('frozen');
				$fw->validate();
			}

			// Ni la date de sa livraison : une livraison se marque livrée à partir de sa date
			if(
				$eDelivery['date'] !== NULL and
				\pass\DeliveryLib::isDue($eDelivery['date']) === FALSE
			) {
				\pass\Delivery::fail('future');
				$fw->validate();
			}

		}

		// Rejouable, comme `doDone` : déjà livrée, elle réussit sans rien écrire. Le refus se choisit sur l'état relu
		if(\pass\DeliveryLib::doneOnce($eDelivery) === FALSE) {
			\pass\Delivery::fail($eDelivery->getDoneRefusal());
			$fw->validate();
		}

		throw new ReloadAction('pass', 'Delivery::done', ['customer' => $eDelivery['pass']['customer']->getName()]);

	})
	->get('undoSale', function($data) use($getBySale) {

		$data->e = $getBySale($data);
		$data->e->validate('canWrite');

		// La liste des ventes offre « Confirmé » sans lire la livraison : le refus le dit ici, avec ce qui le lève
		$data->e->validate('acceptUndo', onFail: function() use($data) {

			$refusal = $data->e->getUndoRefusal();

			if(
				$refusal === 'undo.refused' and
				$data->e['status'] === \pass\Delivery::DONE and
				$data->e['pass']['customer']->isPro()
			) {
				$refusal = 'pro';
			}

			throw new FailAction('pass\Delivery::'.$refusal);

		});

		\pass\DeliveryLib::fillWalletRefunded($data->e);
		$data->eDeliveryUndone = \pass\DeliveryLib::getUndone(new \Collection([$data->e]))->first();

		throw new ViewAction($data, ':undo');

	});

new \pass\DeliveryPage()
	->applyElement(function($data, \pass\Delivery $e) {

		if(\pass\PassSetting::isProducerActive($e['structure']) === FALSE) {
			throw new NotExistsAction();
		}

		\structure\StructureLib::connectDatabase($e['structure'], migrate: $e->canRead());

		$e['pass'] = \pass\PassLib::getById($e['pass']['id'], \pass\Pass::getSelection());
		\pass\PassLib::fillRenew($e['pass']);

	})
	->write('doDone', function($data) {

		$fw = new \FailWatch();

		// L'écran n'offre « Marquer livrée » qu'à partir de la date, et une offre à la demande n'en a pas avant le geste
		if(
			$data->e['date'] !== NULL and
			\pass\DeliveryLib::isDue($data->e['date']) === FALSE
		) {
			\pass\Delivery::fail('future');
			$fw->validate();
		}

		// Rejouable : une livraison déjà faite, par un second clic ou un autre onglet, recharge l'écran sans rien écrire.
		// Le refus se choisit sur l'état relu après le verrou
		if(\pass\DeliveryLib::doneOnce($data->e) === FALSE) {
			\pass\Delivery::fail($data->e->getDoneRefusal());
			$fw->validate();
		}

		throw new ViewAction($data);

	}, validate: ['canWrite'])
	->read('undo', function($data) {

		$data->e->validate('acceptUndo', onFail: fn() => throw new FailAction('pass\Delivery::'.$data->e->getUndoRefusal()));

		\pass\DeliveryLib::fillWalletRefunded($data->e);
		$data->eDeliveryUndone = \pass\DeliveryLib::getUndone(new \Collection([$data->e]))->first();

		throw new ViewAction($data);

	}, validate: ['canWrite'])
	->write('doUndo', function($data) {

		// Rejouable, comme `doDone` : déjà remise à livrer, la livraison ferme le panneau sans rien écrire. Le refus se choisit
		// sur l'état relu après le verrou
		if(\pass\DeliveryLib::undoOnce($data->e) === FALSE) {
			throw new FailAction('pass\Delivery::'.$data->e->getUndoRefusal());
		}

		throw new ViewAction($data);

	}, validate: ['canWrite'])
	/**
	 * Corriger une livraison faite, sa date ou la livraison remise à livrer : le choix est celui des livraisons de
	 * l'abonnement qui ont l'un des deux gestes ouvert, et les écritures sont celles de `doUpdateDate` et de `doUndo`.
	 */
	->read('correct', function($data) {

		$ePass = $data->e['pass'];

		// Le panneau nomme la livraison comme la fiche, sans compter les annulées
		$cDeliveryDone = \pass\DeliveryLib::getByPass($ePass, canceled: TRUE, rankCanceled: FALSE)->find(fn(\pass\Delivery $e) => $e['status'] === \pass\Delivery::DONE);
		$data->cDelivery = $cDeliveryDone->find(fn(\pass\Delivery $e) => $e->acceptCorrect());

		if($data->cDelivery->offsetExists($data->e['id']) === FALSE) {
			throw new FailAction('pass\Delivery::'.$data->e->getUndoRefusal());
		}

		$data->cDeliveryUndone = \pass\DeliveryLib::getUndone($data->cDelivery);

		// Remise à livrer, chaque livraison rend à la cagnotte ce qu'elle a réglé au-delà des autres faites
		$isWallet = $ePass['offer']->isWallet();
		$paid = $isWallet ? \pass\PaymentLib::getPaid($ePass['sale']) : 0.0;
		$positions = $cDeliveryDone->getColumn('position');

		foreach($data->cDelivery as $eDelivery) {
			$eDelivery['walletRefunded'] = $isWallet ? \pass\PassLib::getWalletOverpaid($ePass, array_values(array_diff($positions, [$eDelivery['position']])), $paid) : 0.0;
		}

		throw new ViewAction($data);

	}, validate: ['canWrite'])
	/**
	 * L'état se juge dans le corps : rouvert sur une livraison annulée, par le rechargement qui suit l'annulation en
	 * page entière ou par son adresse, le panneau mène à la fiche de l'abonnement. Tout autre état fermé dit son
	 * refus. La page entière seule pose l'origine, comme les panneaux de `pass.p.php`.
	 */
	->read('cancel', function($data) {

		if($data->e['status'] === \pass\Delivery::CANCELED) {
			throw new RedirectAction(\pass\PassUi::url($data->e['pass']), httpStatus: 'HTTP/1.1 302 Found');
		}

		$data->e->validate('acceptCancel', onFail: fn() => throw new FailAction('pass\Delivery::'.($data->e->isFrozen() ? 'frozen' : 'cancel')));

		$data->origin = (Route::getRequestedWith() === 'ajax') ? '' : 'pass';

		// Chaque livraison annulable dit son avoir, et ce que le client devra ou aura réglé en trop : le panneau montre celui
		// de la livraison choisie, qui est l'élément posté
		$ePass = $data->e['pass'];
		$ePass['cPassProduct'] = \pass\PassLib::getProducts($ePass);

		// Le panneau nomme la livraison comme la fiche, sans compter les annulées
		$cDeliveryAll = \pass\DeliveryLib::getByPass($ePass, canceled: TRUE, rankCanceled: FALSE);

		$data->planned = $cDeliveryAll->find(fn(\pass\Delivery $e) => $e['status'] === \pass\Delivery::PLANNED)->count();
		$data->done = $cDeliveryAll->find(fn(\pass\Delivery $e) => $e['status'] === \pass\Delivery::DONE)->count();
		$data->last = \pass\DeliveryLib::isLastTaken($data->e);
		$data->cDelivery = $cDeliveryAll->find(fn(\pass\Delivery $e) => $e->acceptCancel());

		// Réglé par la cagnotte, l'abonnement n'a pas d'avoir (`DeliveryLib::cancel()`), et la cagnotte récupère ce
		// qu'elle a réglé au-delà des livraisons faites (`PassLib::refundWallet()`)
		if($ePass['offer']->isWallet()) {
			$ePass['walletRefunded'] = \pass\PassLib::getWalletOverpaid(
				$ePass,
				$cDeliveryAll->find(fn(\pass\Delivery $e) => $e['status'] === \pass\Delivery::DONE)->getColumn('position'),
				\pass\PaymentLib::getPaid($ePass['sale'])
			);
		} else {
			\pass\DeliveryLib::fillRefunds($data->cDelivery);
		}

		throw new ViewAction($data);

	}, validate: ['canManage'])
	->write('doCancel', function($data) {

		$fw = new \FailWatch();

		// Un second envoi du panneau trouve la livraison déjà annulée : le refus passe par la chaîne d'erreur
		if($data->e->acceptCancel() === FALSE) {
			\pass\Delivery::fail($data->e->isFrozen() ? 'frozen' : 'cancel');
			$fw->validate();
		}

		// Comme « Résilier » (`pass.p.php`), l'envoi qui attend au TPE se relit chez le prestataire hors de la transaction
		// du geste, et une carte encaissée que cette relecture n'a pas pu enregistrer arrête l'annulation pour le dire
		\payment\TerminalLib::synchronizeBySale($data->e['pass']['sale']);

		$fw->validate();

		// Le refus dit sa raison (`DeliveryLib::cancel()`)
		if(\pass\DeliveryLib::cancel($data->e) === FALSE) {
			$fw->validate();
		}

		// Réglée par la cagnotte, la livraison s'annule sans avoir (`DeliveryLib::cancel()`)
		$success = $data->e['pass']['offer']->isWallet() ? 'Delivery::canceledWallet' : 'Delivery::canceled';

		// Sans origine postée, le panneau se recharge sur la fiche qu'il recouvre. La page entière en poste une :
		// recharger son adresse rouvrirait l'annulation fermée.
		if(POST('origin') === 'pass') {
			throw new RedirectAction(\pass\PassUi::url($data->e['pass']).'?success=pass\\'.$success, httpStatus: 'HTTP/1.1 302 Found');
		}

		throw new ReloadAction('pass', $success, ['customer' => $data->e['pass']['customer']->getName()]);

	}, validate: ['canManage'])
	->read('move', function($data) {

		$fw = new \FailWatch();

		// Chaque livraison à faire porte ses dates : le panneau montre celles de la livraison choisie, qui est l'élément posté.
		$cDeliveryAll = \pass\DeliveryLib::getByPass($data->e['pass']);
		$cDeliveryMove = $cDeliveryAll->find(fn(\pass\Delivery $e) => $e->acceptMove());

		$data->takenDates = $cDeliveryAll->getColumn('date');

		$nextStarts = $data->e['pass']['renewed'] ? \pass\PassLib::getNextStarts(new Collection([$data->e['pass']])) : [];

		foreach($cDeliveryMove as $eDelivery) {
			$eDelivery['pass'] = $data->e['pass'];
			$eDelivery['moveDates'] = \pass\DeliveryLib::getMoveDates($eDelivery, $data->takenDates, $nextStarts);
		}

		// Renouvelé, l'abonnement n'a pas toujours de date libre avant le début du suivant. Faite, annulée ou d'un abonnement
		// résilié depuis l'ouverture de la page, la livraison choisie n'est plus parmi elles
		$data->cDelivery = $cDeliveryMove->find(fn(\pass\Delivery $e) => $e['moveDates'] !== []);

		if($data->cDelivery->offsetExists($data->e['id']) === FALSE) {
			\pass\Delivery::fail('move');
			$fw->validate();
		}

		throw new ViewAction($data);

	}, validate: ['canWrite'])
	->write('doMove', function($data) {

		// Avant la date postée, que `build()` jugerait sur une livraison faite comme une date à corriger
		$data->e->validate('acceptMove', onFail: fn() => throw new FailAction('pass\Delivery::move'));

		$fw = new \FailWatch();

		$data->e->build(['date'], $_POST);

		$fw->validate();

		if(\pass\DeliveryLib::move($data->e) === FALSE) {
			\pass\Delivery::fail('move');
			$fw->validate();
		}

		throw new ReloadAction('pass', 'Delivery::moved');

	}, validate: ['canWrite'])
	// La date corrigée change le rang des livraisons faites et la date de la vente : la fiche se recharge entière
	->write('doUpdateDate', function($data) {

		$data->e->validate('acceptUpdateDate', onFail: fn() => throw new FailAction('pass\Delivery::updateDate'));

		$fw = new \FailWatch();

		$data->e->build(['date'], $_POST);

		$fw->validate();

		if(\pass\DeliveryLib::updateDate($data->e) === FALSE) {
			\pass\Delivery::fail('updateDate');
			$fw->validate();
		}

		throw new ReloadAction('pass', 'Delivery::dateUpdated');

	}, validate: ['canWrite']);
?>

<?php
/**
 * La console des abonnements d'une structure, en trois onglets : « Livraisons », les dates qui attendent quelque chose,
 * « Abonnés », des tuiles et une recherche par client, par état, par règlement et par offre, puis la liste qu'elles
 * laissent, et « Offres », dont chacune a sa page.
 * La fonctionnalité Abonnements ouvre l'entrée du menu ; la console reste servie tant qu'un abonnement souscrit a une
 * livraison à faire.
 */

/**
 * Les abonnements en cours et ceux qui ont pris fin, rangés par offre dans `$ccPass` et `$ccPassEnded`, réunis avec ce que
 * leurs listes en lisent : leurs livraisons, leur règlement, avec toutes les échéances jusqu'au `$date` de « Reste dû », et
 * celle restée sur une date que son offre, dans `$cOffer`, a fermée.
 */
$getPasses = function(Collection $cOffer, Collection $ccPass, Collection $ccPassEnded, ?string $date = NULL): Collection {

	$cPass = new Collection();

	foreach([...$ccPass, ...$ccPassEnded] as $cPassOffer) {
		$cPass->mergeCollection($cPassOffer, reindex: FALSE);
	}

	\pass\PassLib::fillDeliveriesByPasses($cPass);
	\pass\PaymentLib::fillLate(new Collection([$cPass]), $date);
	\pass\PassLib::fillNextClosed($cOffer, $ccPass);

	return $cPass;

};

// Pose les abonnements de la page, rangés (`PassLib::getFound()`), et ceux d'entre eux qui courent
$splitPasses = function($data, Collection $cPass): void {

	$data->cPassFound = \pass\PassLib::getFound($cPass);
	$data->cPass = $data->cPassFound->find(fn(\pass\Pass $e) => $e['status'] === \pass\Pass::ACTIVE);

};

new Page(function($data) {

		\structure\StructureLib::load($data, parameterName: 'id');

		if(\pass\PassSetting::isProducerActive($data->eStructure) === FALSE) {
			throw new NotExistsAction();
		}

	})
	->get('/ferme/{id}/abonnements', function($data) use($getPasses, $splitPasses) {

		$data->eStructure->validate('canSelling');

		// Une offre a sa page : une adresse gardée qui ouvrait la console sur elle y mène
		$eOffer = GET('offer', 'pass\Offer');

		if($eOffer->notEmpty()) {
			$eOffer['structure'] = $data->eStructure;
			throw new RedirectAction(\pass\OfferUi::url($eOffer));
		}

		$cOfferArchived = \pass\OfferLib::getArchivedByStructure($data->eStructure);

		$data->cOffer = \pass\OfferLib::getByStructure($data->eStructure);

		// Une collection neuve : `$data->cOffer`, que l'onglet des offres montre, ne prend des archivées que celles qui ont des
		// abonnés en cours
		$cOfferAll = new Collection()
			->mergeCollection($data->cOffer, reindex: FALSE)
			->mergeCollection($cOfferArchived, reindex: FALSE);

		$eOfferNew = new \pass\Offer(['structure' => $data->eStructure]);

		// « Nouvelle offre » reste à l'administrateur dont l'offre Gestion est tombée ou les abonnements éteints : sa page dit
		// ce qui manque. Le verrou de la comptabilité, que rien n'y lève, retire le geste et se dit à sa place (`$data->saleLock`)
		$data->canCreate = $eOfferNew->canCreate();

		$data->search = \pass\PassLib::getSearch();

		// Une adresse qui cherche un abonné est celle des abonnés, même gardée d'un autre onglet
		$data->tab = (\pass\PassSetting::getCriteria($data->search) !== []) ? 'passes' : GET('tab', ['deliveries', 'passes', 'offers']);

		// L'onglet des livraisons compte les retards, et se lit depuis les autres
		$data->dates = \pass\DeliveryLib::getLateDates($data->eStructure, $cOfferAll);
		$data->late = array_sum(array_column($data->dates, 'open'));

		if($data->tab === NULL or $data->tab === 'deliveries') {
			$data->dates += \pass\DeliveryLib::getNextDates($data->eStructure, $cOfferAll);
			$data->tab ??= ($data->dates === []) ? 'offers' : 'deliveries';
		}

		// L'onglet « Abonnés » compte les lignes de « En cours », sans les lire depuis les autres
		$data->passes = \pass\PassLib::countActive($data->eStructure);

		// Une structure sans offre en cours garde ses onglets tant qu'il lui reste un abonnement à retrouver
		$data->withTabs = (
			$data->cOffer->notEmpty() or
			\pass\PassLib::hasAny($data->eStructure)
		);

		// Aucune offre à retrouver, même archivée, et aucune à créer : la page présente les abonnements
		if($eOfferNew->acceptCreate() === FALSE and \pass\OfferLib::hasAny($data->eStructure) === FALSE) {
			$data->saleLock = \pass\OfferLib::getSaleLock($data->eStructure);
			$data->featureOffer = \pass\OfferLib::getFeatureOffer($data->eStructure);
			throw new ViewAction($data, ':arrival');
		}

		if($data->withTabs === FALSE) {
			$data->tab = 'offers';
		}

		// L'onglet « Offres » compte les lignes de sa liste, qu'il lit lui-même quand il est ouvert
		if($data->tab !== 'offers') {
			$data->offers = $data->cOffer->count() + \pass\PassLib::countOffers($data->eStructure, $cOfferArchived);
		}

		// Chaque onglet ne lit que ce qu'il montre
		switch($data->tab) {

			case 'deliveries' :

				$data->summaries = \pass\DeliveryLib::getSummaries($data->eStructure, array_keys($data->dates), $cOfferAll);
				$data->turnovers = \pass\DeliveryLib::getTurnovers($data->eStructure, array_keys($data->dates), $cOfferAll);
				$data->closedDates = [];

				$data->states = \pass\DeliveryLib::getStates($data->eStructure, array_keys($data->dates), $cOfferAll);

				// Ce que chaque date accepte : rien pour un compte qui n'écrit pas les ventes, ni dans un exercice clos
				$data->datesWrite = $data->eStructure->canWriteSelling() ?
					array_values(array_filter(array_keys($data->dates), fn(string $date) => \pass\DeliveryLib::isFrozen($data->eStructure, $date) === FALSE)) :
					[];
				$data->datesDue = array_values(array_filter($data->datesWrite, fn(string $date) => \pass\DeliveryLib::isDue($date)));
				$data->datesUndo = \pass\DeliveryLib::getUndoableDates($data->eStructure, array_intersect_key($data->states, array_flip($data->datesWrite)));

				// Les abonnés ne se lisent que pour dire à décaler ou à annuler une livraison restée sur une date fermée
				if(array_any($data->dates, fn(array $deliveries) => $deliveries['closed'] > 0)) {
					$cOfferClosed = $cOfferAll->find(fn(\pass\Offer $e) => $e->getClosedDates() !== []);
					$data->closedDates = \pass\PassLib::fillNextClosed($cOfferClosed, \pass\PassLib::getByOffers($cOfferClosed));
				}

				break;

			case 'passes' :

				// Depuis la page d'une date, « Reste dû » ne garde que ses abonnés, ceux que son lien compte
				$data->owedDate = ($data->search->get('due') === 'owed') ? \pass\Delivery::GET('date', 'date') : NULL;

				$cPass = $getPasses($cOfferAll, \pass\PassLib::getByOffers($cOfferAll), \pass\PassLib::getEnded($data->eStructure), $data->owedDate);
				$data->owed = \pass\PassLib::getOwed($data->eStructure, $cPass, $data->owedDate);

				if($data->owedDate !== NULL) {
					throw new ViewAction($data);
				}

				\pass\PassLib::fillEnding($cPass);

				$data->cPassRenew = \pass\PassLib::getRenewDue($cPass);
				$data->cPassOverpaid = \pass\PassLib::getOverpaid($cPass);
				$data->cPassDebit = \pass\PassLib::getDebitsToConfirm($cPass);

				$splitPasses($data, $cPass);

				$states = [
					'running' => $data->cPass,
					'renew' => $data->cPassRenew,
					'closed' => $data->cPassFound->find(fn(\pass\Pass $e) => $e->getStatusShown() === \pass\Pass::CLOSED),
					'canceled' => $data->cPassFound->find(fn(\pass\Pass $e) => $e->getStatusShown() === \pass\Pass::CANCELED),
				];

				$dues = [
					'owed' => $data->owed['cPass'],
					'overpaid' => $data->cPassOverpaid,
					'debits' => $data->cPassDebit,
				];

				// « À rembourser » et « Débits à confirmer » ne se proposent que s'il y en a
				$data->dues = array_keys(array_filter($dues, fn(Collection $cPassDue, string $due) => $due === 'owed' or $cPassDue->notEmpty(), ARRAY_FILTER_USE_BOTH));

				// Le remboursement noté ou le débit conclu, la tuile s'en va, et son critère avec elle
				if(in_array($data->search->get('due'), $data->dues, TRUE) === FALSE) {
					$data->search->set('due', NULL);
				}

				$data->cOfferSearch = $data->cPassFound
					->getColumnCollection('offer', 'offer')
					->sort(['name' => SORT_ASC, 'id' => SORT_ASC], natural: TRUE);

				$data->cPassSearch = \pass\PassLib::getBySearch($data->search, $data->cPassFound, $states, $dues);

				break;

			case 'offers' :

				$data->saleLock = \pass\OfferLib::getSaleLock($data->eStructure);
				$data->ccPass = \pass\PassLib::getByOffers($cOfferAll);

				// Une offre archivée qui a des abonnés en cours reste sous les actives, les autres vont dans le pli des archivées
				$data->cOfferArchived = new Collection();

				foreach($cOfferArchived as $eOffer) {

					if($data->ccPass->offsetExists($eOffer['id'])) {
						$data->cOffer[$eOffer['id']] = $eOffer;
					} else {
						$data->cOfferArchived[$eOffer['id']] = $eOffer;
					}

				}

				$data->offers = $data->cOffer->count();

				// Une boutique peut ne plus proposer une offre qui l'a choisie (`passRefused`)
				$data->cShop = $data->cOffer->contains(fn(\pass\Offer $e) => $e['shops'] !== []) ? \pass\OfferLib::getShops($data->eStructure) : new Collection();

				break;

		}

		throw new ViewAction($data);

	})
	->get('/ferme/{id}/abonnements/offre/{offer}', function($data) use($getPasses, $splitPasses) {

		$data->eStructure->validate('canSelling');

		// Une offre se lit par son seul identifiant, et n'a de page que sous l'adresse de sa structure
		$data->eOffer = \pass\OfferLib::getById(GET('offer', 'int'))->validateProperty('structure', $data->eStructure);

		$cOffer = new Collection([$data->eOffer['id'] => $data->eOffer]);

		\pass\OfferProductLib::fillByOffers($cOffer);

		$data->saleLock = \pass\OfferLib::getSaleLock($data->eStructure);
		$data->cShop = ($data->eOffer['shops'] !== []) ? \pass\OfferLib::getShops($data->eStructure) : new Collection();

		$cPassEnded = \pass\PassLib::getEnded($data->eStructure)[$data->eOffer['id']] ?? new Collection();

		$splitPasses($data, $getPasses($cOffer, \pass\PassLib::getByOffers($cOffer), new Collection([$cPassEnded])));

		$data->cPassEnded = $data->cPassFound->find(fn(\pass\Pass $e) => $e['status'] !== \pass\Pass::ACTIVE);

		throw new ViewAction($data);

	});
?>

<?php
/**
 * Le calendrier du collectif : les distributions d'une AMAP (lot E2).
 *
 * Une distribution est adossée à une `shop\Date` de la boutique de l'AMAP, qui naît avec elle
 * (`ConfigurationLib::createForStructure()`) : aucune boutique ne se choisit nulle part.
 */
new \structure\StructurePage()
	->applyElement(fn($data, \structure\Structure $e) => \structure\StructureLib::connectDatabase($e, migrate: $e->canRead()))
	->read('/ferme/{id}/distributions', function($data) {

		$data->eStructure = $data->e;
		$data->help = \amap\StartLib::hasHelp($data->e);
		$data->cDistribution = \amap\DistributionLib::getByAmap($data->e);

		// « Annuler » en dépend : il ouvre le panneau quand des souscriptions engagées perdent leur panier.
		\amap\SubscriptionDistributionLib::fillEngagedByDistributions($data->cDistribution);

		$data->summary = \amap\DistributionLib::getSummary($data->cDistribution);

		// Les mots de l'écran vide changent selon que l'AMAP a déjà eu des dates : le compte porte donc sur
		// tout ce qu'elle a posé depuis toujours, annulées et passées comprises, et non sur ce qui reste
		// actif. C'est celui que `getSummary()` vient de faire, aucune lecture de plus.
		$data->hasDistribution = ($data->summary['count'] > 0);

		// « Modifier les dates » porte sur les dates à venir, annulées comprises, qu'il peut rétablir.
		$data->hasUpcoming = ($data->summary['upcomingAll'] > 0);
		$data->seasonCreate = $data->eStructure->acceptAmapDates();

		\amap\DistributionLib::fillWithYear($data->cDistribution);

		$data->cDistributionSalesLeft = \amap\SaleLib::getResumedLeft($data->cDistribution);

		$data->summary['lastWithYear'] = ($data->summary['last'] !== NULL and \amap\DistributionLib::isOutsideYear($data->summary['last'], $data->summary['today']));

		// La sélection ne prend que des dates à venir : sans aucune, une adresse qui la demande rend l'écran
		// ordinaire, qui dit la dernière date et propose de poser les suivantes.
		$data->select = ($data->hasUpcoming and GET('select', 'bool'));
		$data->past = GET('past', 'bool');

		$eConfiguration = \amap\ConfigurationLib::readByStructure($data->e);
		$data->duties = $eConfiguration->hasFeature('duties');

		$weekdays = $eConfiguration->getWeekdays();
		$cPoint = \amap\DistributionLib::getCollectionPoints($data->e);
		$data->seasonMissing = \amap\DistributionLib::getCollectionMissing($cPoint, $eConfiguration);
		$data->ePointDefault = \amap\ConfigurationLib::getPointDefault($eConfiguration, $cPoint);

		\amap\DistributionLib::applyShifted($data->cDistribution, $weekdays);
		\amap\DistributionHolderLib::fillDistributions($data->eStructure, $data->cDistribution);

		// Le rythme de chaque producteur, que chaque ligne compare à ses porteurs
		\amap\DistributionHolderLib::fillOffRhythm(\amap\ProducerLib::getByAmap($data->eStructure), $data->cDistribution, $weekdays);

		// Les dates que « Poser les dates » ou « Modifier les dates » viennent de poser, que le message
		// nomme, ou rien de changé par « Modifier les dates ».
		$data->added = GET('added', '?int');
		$data->notified = GET('notified', '?int');
		$data->unchanged = GET('unchanged', 'bool');

		// Les dates que l'écran montre, du mois en cours à la dernière : « Mois passés » remonte à la
		// première, et une AMAP sans date à venir montre tout ce qu'elle a eu (décidé le 2026-11-21).
		$data->hasPast = \amap\DistributionLib::hasBeforeMonth($data->cDistribution, $data->summary);
		$cDistributionShown = \amap\DistributionLib::getShown($data->cDistribution, $data->summary, $data->past);

		// Une date qu'un contrat archivé livre n'offre plus d'annuler ni de rétablir
		// (`Distribution::acceptContractsOpen()`).
		\amap\BalanceLib::fillArchivedByDistributions($cDistributionShown);
		\amap\DistributionLib::fillEmpty($cDistributionShown);

		// Les mois que l'écran montre, que la roue propose d'exporter en livraisons.
		$data->months = \amap\CsvLib::getMonths($cDistributionShown);

		// Les points de toutes les dates montrées, en une lecture : la date dépliée y trouve les siens.
		\amap\DistributionLib::fillPoints($cDistributionShown);

		// Chaque date de l'écran dit jusqu'à quand elle se commande, la plus tardive des fermetures des
		// contrats en commande par date de tous les producteurs qui livrent l'AMAP, sortis compris : leurs
		// adhérents y changent encore leur commande (`Distribution::isOrderOpen()`).
		\amap\ContractLib::fillOrdersDeadline($cDistributionShown, \amap\ProducerLib::getDeliveringByAmap($data->eStructure, ['id']));

		// Le calendrier marque les dates tenues ailleurs qu'au point par défaut, et sa légende les compte.
		\amap\DistributionLib::fillPointElsewhere($cDistributionShown, $data->ePointDefault);
		$data->pointLegend = \amap\DistributionLib::getPointLegend($cDistributionShown, $cPoint, $data->ePointDefault);

		// Les paniers que la feuille sert à chaque date, que la ligne et la fiche de la date disent au bureau.
		\amap\SubscriptionDistributionLib::fillBasketsServedByDistributions($cDistributionShown);

		$data->cDistributionShown = $cDistributionShown;
		$data->cDistributionUpcoming = \amap\DistributionLib::getUpcoming($cDistributionShown, $data->summary['today']);

		// En sélection, rien n'est déplié : le groupe s'ouvre pour montrer ses cases, et une ligne ouverte
		// y prendrait la place de douze. Même règle que la boutique (`shop/page/index.p.php`).
		if($data->select) {
			$data->eDistributionUnfolded = new \amap\Distribution();
		} else {

			$data->eDistributionUnfolded = \amap\DistributionLib::calculateUnfolded($data->cDistributionUpcoming);
		}

		// La fiche et les deux dates qui la suivent, en onglets, puis le calendrier des dates montrées, que le
		// téléphone lit en liste. Sans fiche, rien ne la continue. Le calendrier ne nommant pas le détail
		// d'une annulée ni d'une livraison annulée ou reportée, elles le suivent à part. La sélection n'en garde que la liste, où
		// chaque date a sa case.
		$data->cDistributionFollowing = \amap\DistributionLib::getFollowing($data->cDistributionUpcoming, $data->eDistributionUnfolded);
		$data->cDistributionComing = \amap\DistributionLib::getComing($data->cDistributionUpcoming, $data->eDistributionUnfolded);

		if($data->select) {
			$data->calendar = [];
			$data->cDistributionCanceled = new Collection();
			$data->cDistributionHolderOff = new Collection();
		} else {
			$data->calendar = \amap\DistributionLib::getCalendar($cDistributionShown);
			$data->cDistributionCanceled = \amap\DistributionLib::getCanceled($data->cDistributionUpcoming);
			$data->cDistributionHolderOff = \amap\DistributionLib::getHolderOff($data->cDistributionUpcoming);
		}

		// Chaque fiche des onglets porte « Annuler », dont la confirmation compte les inscrits des
		// permanences que l'annulation prévient quand aucun panneau ne s'ouvre, et dit où en est sa
		// permanence. Sa roue écrit à ses permanenciers quand l'AMAP tient des permanences et que la date
		// se tient : le panneau des campagnes ne propose que les dates actives. Une campagne par fiche,
		// comptée comme le panneau la compte (`selling\CampaignLib::getAmapSources()`).
		if($data->eDistributionUnfolded->notEmpty()) {

			$cDistributionRecord = new Collection([$data->eDistributionUnfolded['id'] => $data->eDistributionUnfolded]);
			$cDistributionRecord->mergeCollection($data->cDistributionComing, reindex: FALSE);

			\amap\DutyLib::fillWithdrawnByDistributions($cDistributionRecord, $data->duties);
			\amap\DistributionLib::fillOrders($cDistributionRecord);

			$campaign = ($data->duties and $data->eStructure->canCommunication());

			foreach($cDistributionRecord as $eDistribution) {
				$eDistribution['eCampaign'] = ($campaign and $eDistribution['status'] === \amap\Distribution::ACTIVE)
					? \amap\CampaignLib::getByDistribution($data->eStructure, $eDistribution)
					: new \selling\Campaign();
			}

		}

		throw new AmapAction($data);

	}, validate: ['canManage', 'isAmap']);

/**
 * Les distributions que « Modifier les dates » montre sur sa période, de tout statut, bornées par
 * `\Clock` et non par la base : un test fige l'une et pas l'autre. Une période refusée n'en lit aucune,
 * le calendrier ne montrant alors que son refus.
 */
$getDistributionsUpdated = function(\structure\Structure $eStructure, mixed $periodStart, mixed $periodEnd): \Collection {

	if(\shop\DateLib::isPeriodValid($periodStart, $periodEnd) === FALSE) {
		return new Collection();
	}

	return \amap\DistributionLib::getByPeriod($eStructure, $periodStart, $periodEnd);

};

/**
 * Poser des dates et les modifier, sur une période libre (décidé le 2026-11-21) : aucune saison ne se
 * choisit, la pose part du lendemain de la dernière date et refaire le geste prolonge. Une AMAP fermée
 * sert les dates qu'elle a sans en poser de nouvelles (`Structure::acceptAmapDates()`).
 */
new Page(function($data) {

		$data->eStructure = \structure\StructureLib::getById(INPUT('amap'))->validate('canManage', 'isAmap', 'acceptAmapDates');

		\amap\DistributionLib::connectAmap($data->eStructure);

		$data->eConfiguration = \amap\ConfigurationLib::readByStructure($data->eStructure);
		$data->eConfiguration['orderEndWeekdays'] = $data->eConfiguration->getOrderWeekdays('orderEnd');
		$data->eShop = \shop\ShopLib::getByAmap($data->eStructure);

		if($data->eShop->empty()) {
			throw new NotExistsAction('shop\Shop');
		}

		$data->cPoint = \amap\DistributionLib::getCollectionPoints($data->eStructure);
		$data->seasonMissing = \amap\DistributionLib::getCollectionMissing($data->cPoint, $data->eConfiguration);
		$data->ePointDefault = \amap\ConfigurationLib::getPointDefault($data->eConfiguration, $data->cPoint);
		$data->weekdays = $data->eConfiguration->getWeekdays();

	})
	->get('createCollection', function($data) {

		// On renvoie au lieu de refuser, pour couvrir l'adresse tapée comme les écrans voisins qui proposent
		// encore de poser les dates (`amap\DutyUi::getScreen()`) : l'écran des distributions nomme le fait
		// qui manque et mène à celui qui le pose. Le 302 est explicite, `RedirectAction` répondant 301 par
		// défaut, que le navigateur garderait après que le lieu a été posé.
		if($data->seasonMissing !== NULL) {
			throw new RedirectAction(\structure\StructureUi::urlAmapDistributions($data->eStructure), httpStatus: 'HTTP/1.1 302 Found');
		}

		$dateLast = \amap\DistributionLib::getLastDate($data->eStructure);

		[$periodStart, $periodEnd] = \amap\DistributionLib::getCollectionPeriod($data->eStructure, $data->eConfiguration, $dateLast);

		$data->periodStart = GET('periodStart', 'string', $periodStart);
		$data->periodEnd = GET('periodEnd', 'string', ($data->periodStart === $periodStart) ? $periodEnd : \amap\DistributionLib::getCollectionEnd($data->periodStart));

		$data->calendar = \amap\DistributionLib::getCollectionCalendar($data->eConfiguration, $data->eShop, $data->cPoint, $data->periodStart, $data->periodEnd, \amap\DistributionLib::getCollectionFrequency($data->eStructure, $data->eConfiguration, $dateLast), $dateLast, GET('datesUnchecked', 'array'));

		// La case « Prévenir les producteurs » ne se montre qu'à une AMAP qui en a à prévenir.
		$data->producers = \amap\ProducerLib::getByAmap($data->eStructure, properties: ['id'])->count();

		// La fermeture que reçoit chaque date neuve se dit à une AMAP qui règle sa fenêtre.
		\amap\ConfigurationLib::fillOrdersByDate($data->eConfiguration);

		throw new ViewAction($data);

	})
	->get('getCollectionCalendar', function($data) {

		if($data->seasonMissing !== NULL) {
			throw new NotExpectedAction('seasonMissing');
		}

		// La période se pose telle quelle, que le socle refuse commencée : l'aperçu dit ce refus par la
		// même étape, sans compter de dates.
		$fw = new FailWatch();

		\shop\DateLib::checkPeriod(GET('periodStart'), GET('periodEnd'));

		// Le rythme n'est pas enregistré : le producteur neuf ne sert qu'à le juger comme son réglage
		// « Choisir les dates », par la même liste.
		$eProducer = new \amap\Producer();
		$eProducer->build(['datesFrequency'], $_GET);

		$fw->validate();

		$data->calendar = \amap\DistributionLib::getCollectionCalendar($data->eConfiguration, $data->eShop, $data->cPoint, GET('periodStart'), GET('periodEnd'), $eProducer['datesFrequency'], \amap\DistributionLib::getLastDate($data->eStructure), GET('datesUnchecked', 'array'), GET('datesExtra', 'array'));

		throw new ViewAction($data);

	})
	->post('doCreateCollection', function($data) {

		$fw = new FailWatch();

		$input = \amap\DistributionLib::prepareCollection($data->eConfiguration, $data->eShop, $data->cPoint, $_POST);

		// `DistributionLib::prepareCollection()` rend un tableau vide quand elle a refusé, et
		// `\shop\DateLib::prepareCollection()` lirait ce vide comme une période absente : elle poserait
		// un second refus, `Date::periodEnd.check`, sur le groupe « Période » que l'utilisateur a pourtant
		// rempli. Deux messages dont un faux envoient corriger le mauvais champ.
		$cDate = ($input === []) ? new Collection() : \shop\DateLib::prepareCollection($data->eShop, $input, 'amap');

		$fw->validate();

		$cDistribution = \amap\DistributionLib::createCollection($data->eStructure, $cDate);

		// Après la transaction : un envoi qui échoue ne défait pas les dates posées. L'écran dit combien de
		// producteurs ont été prévenus.
		$notified = POST('notify', 'bool') ? \amap\DistributionLib::notifyCreated($data->eStructure, $cDistribution) : 0;

		// Posées depuis la mise en route, les dates rechargent le tableau de bord, avec le message de
		// l'écran des distributions, comme le lieu et les invitations : l'étape se coche, et la suivante
		// s'ouvre.
		if(POST('origin') === 'dashboard') {
			throw new ReloadAction('amap', 'Distribution::createdCollection', ['added' => $cDistribution->count(), 'notified' => $notified]);
		}

		// L'écran des distributions et non un rechargement : ouvert en page entière, le formulaire
		// rechargé proposerait déjà la suite, comme si rien n'avait été posé. L'écran dit le nombre de
		// dates posées, aucune quand un envoi simultané les a toutes posées.
		throw new RedirectAction(\amap\DistributionUi::urlList($data->eStructure, updated: ['added' => $cDistribution->count(), 'notified' => $notified]), httpStatus: 'HTTP/1.1 302 Found');

	})
	->get('updateDates', function($data) use ($getDistributionsUpdated) {

		if($data->seasonMissing !== NULL) {
			throw new RedirectAction(\structure\StructureUi::urlAmapDistributions($data->eStructure), httpStatus: 'HTTP/1.1 302 Found');
		}

		// La période proposée va d'aujourd'hui à la dernière date posée : ce qui peut encore changer. Elle
		// s'allonge au besoin, un jour coché au-delà pose une date. Une période ne dépasse pas deux ans
		// (`\shop\DateLib::getPeriodEndMax()`) : la fin proposée s'arrête donc à deux ans d'aujourd'hui, la
		// suite se modifie en déplaçant la période. Une AMAP sans date à venir n'a rien à modifier et pose
		// les siennes.
		$dateLast = \amap\DistributionLib::getLastDate($data->eStructure);

		if($dateLast === NULL or $dateLast < \Clock::date()) {
			throw new RedirectAction(\amap\DistributionUi::urlCreateCollection($data->eStructure), httpStatus: 'HTTP/1.1 302 Found');
		}

		$data->periodStart = GET('periodStart', 'string', \Clock::date());
		$data->periodEnd = GET('periodEnd', 'string', min($dateLast, \shop\DateLib::getPeriodEndMax(\Clock::date())));

		$data->calendar = \amap\DistributionLib::getUpdateCalendar($data->eConfiguration, $data->eShop, $data->cPoint, $getDistributionsUpdated($data->eStructure, $data->periodStart, $data->periodEnd), $data->periodStart, $data->periodEnd, [], [], []);

		\amap\ConfigurationLib::fillOrdersByDate($data->eConfiguration);

		throw new ViewAction($data);

	})
	->get('getUpdateCalendar', function($data) use ($getDistributionsUpdated) {

		if($data->seasonMissing !== NULL) {
			throw new NotExpectedAction('seasonMissing');
		}

		$data->calendar = \amap\DistributionLib::getUpdateCalendar($data->eConfiguration, $data->eShop, $data->cPoint, $getDistributionsUpdated($data->eStructure, GET('periodStart'), GET('periodEnd')), GET('periodStart'), GET('periodEnd'), GET('dates', 'array'), GET('datesActive', 'array'), GET('datesCanceled', 'array'));

		throw new ViewAction($data);

	})
	->post('doUpdateDates', function($data) use ($getDistributionsUpdated) {

		$fw = new FailWatch();

		$cDistribution = $getDistributionsUpdated($data->eStructure, POST('periodStart'), POST('periodEnd'));

		$calendar = \amap\DistributionLib::getUpdateCalendar($data->eConfiguration, $data->eShop, $data->cPoint, $cDistribution, POST('periodStart'), POST('periodEnd'), POST('dates', 'array'), POST('datesActive', 'array'), POST('datesCanceled', 'array'));

		// Le refus de la période, par sa cause : une période commencée se modifie, seul ce qui est à
		// venir y change.
		if($calendar['periodFailure'] !== NULL) {
			\shop\Date::fail($calendar['periodFailure'], ($calendar['periodFailure'] === 'periodEnd.long') ? [$calendar['periodEndMax']] : []);
		} else {
			\amap\DistributionLib::checkCalendarDates($calendar, POST('dates', 'array'));
		}

		// Les dates ajoutées se préparent comme à la pose, sur les seuls jours libres que le calendrier
		// garde cochés : une date déjà posée n'y entre pas, et la période part d'aujourd'hui au plus tôt,
		// `DateLib::prepareCollection()` refusant un début passé.
		$cDate = new Collection();

		if($fw->ok() and $calendar['datesAdd'] !== []) {

			$input = \amap\DistributionLib::prepareCollection($data->eConfiguration, $data->eShop, $data->cPoint, [
				'periodStart' => max(\Clock::date(), POST('periodStart')),
				'periodEnd' => POST('periodEnd'),
				'dates' => $calendar['datesAdd']
			]);

			$cDate = ($input === []) ? new Collection() : \shop\DateLib::prepareCollection($data->eShop, $input, 'amap');

		}

		$fw->validate();

		$cDistributionCreated = $cDate->empty() ? new Collection() : \amap\DistributionLib::createCollection($data->eStructure, $cDate);

		$cDistributionRestore = $cDistribution->find(fn(\amap\Distribution $eDistribution) => (
			in_array($eDistribution['shopDate']['deliveryDate'], $calendar['datesRestore'], TRUE) and
			$eDistribution->acceptRestore()
		));
		$cDistributionCancel = $cDistribution->find(fn(\amap\Distribution $eDistribution) => in_array($eDistribution['shopDate']['deliveryDate'], $calendar['datesCancel'], TRUE));

		// L'écran dit ce qui a été posé : toutes les dates changées sont à venir, donc montrées. Sans rien à
		// poser, à rétablir ni à annuler, il dit que rien n'a changé, sans quoi l'envoi paraîtrait ignoré.
		$data->url = \amap\DistributionUi::urlList($data->eStructure, updated: [
			'added' => $cDistributionCreated->count(),
			'unchanged' => (int)($cDistributionCreated->empty() and $cDistributionRestore->empty() and $cDistributionCancel->empty())
		]);

		// Décocher n'annule pas et recocher ne rétablit pas : le panneau du geste s'ouvre sur ces dates, et
		// c'est lui qui demande qui prévenir. Les deux à la fois, celui de l'annulation suit l'autre.
		if($cDistributionCancel->empty() and $cDistributionRestore->empty()) {
			throw new RedirectAction($data->url, httpStatus: 'HTTP/1.1 302 Found');
		}

		$data->cDistributionCancel = $cDistributionCancel;
		$data->cDistributionRestore = $cDistributionRestore;

		throw new ViewAction($data);

	});

/**
 * La liste des distributions, faute d'un écran dessous à recharger : la page entière qui annule ou
 * rétablit, et le panneau rouvert sur une date que son geste a déjà changée, y mènent. Elle est la seule
 * origine de ces gestes, donc une origine inconnue y mène aussi. Une date qui s'annule est à venir, donc
 * montrée sans « Mois passés ».
 */
$getUrl = function(\Collection $cDistribution, string $success = ''): string {

	return \amap\DistributionUi::urlList($cDistribution->first()['amap'], success: $success);

};

/**
 * Le panneau d'annulation d'une date, ouvert par son adresse ou par une sélection d'une seule date.
 *
 * La porte de l'état se pose ici et non dans `validate` : rouvert sur une date annulée, par le
 * rechargement qui suit l'annulation en page entière ou par son adresse, le panneau mène à la liste.
 * Tout autre état fermé garde son refus.
 */
$prepareCancel = function(\stdClass $data) use ($getUrl): void {

	if($data->e['status'] === \amap\Distribution::CANCELED) {
		throw new RedirectAction($getUrl(new Collection([$data->e['id'] => $data->e])), httpStatus: 'HTTP/1.1 302 Found');
	}

	$data->e->validate('acceptCancel');

	\amap\BalanceLib::checkOpenByDistributions(new Collection([$data->e['id'] => $data->e]));

	$data->cSubscriptionDistributionFollowing = \amap\SubscriptionDistributionLib::getHostedFollowing(new Collection([$data->e['id'] => $data->e]));
	$data->cSubscriptionDistributionDeducted = \amap\SubscriptionDistributionLib::prepareDeductedByDistributions(new Collection([$data->e['id'] => $data->e]), new \amap\Producer(), $data->cSubscriptionDistributionFollowing);
	$data->amountDeducted = \amap\SubscriptionDistributionLib::getAmountDeductedByCollection($data->cSubscriptionDistributionDeducted);

	\amap\DutyLib::fillWithdrawn($data->e);
	\amap\DistributionLib::fillSalesAttached(new Collection([$data->e['id'] => $data->e]));
	\amap\DistributionLib::fillNotified($data->e, new Collection([$data->e['id'] => $data->e]));

	// Le sous-titre et les rangs, comme chez le producteur
	\amap\DistributionLib::fillCancelContracts($data->e, $data->cSubscriptionDistributionDeducted, $data->cSubscriptionDistributionFollowing);

	// La page entière seule poste l'origine : le panneau recharge l'écran qu'il recouvre.
	$data->e['origin'] = (Route::getRequestedWith() === 'ajax') ? NULL : 'list';

};

/**
 * Si les panneaux d'une date portent leur pastille d'aide (`StartLib::hasHelp()`) : la date ne lit de son
 * AMAP que l'identifiant, et la règle demande sa date de création.
 */
$readHelp = function(\stdClass $data, \amap\Distribution $eDistribution): void {
	$data->help = \amap\StartLib::hasHelp(\structure\StructureLib::getById($eDistribution['amap'], ['createdAt']));
};

/**
 * La livraison d'un producteur que le bureau reporte (Q6 de la planche « Reporter une livraison ») :
 * seule cette livraison bouge, la distribution et les autres producteurs restent. Le producteur se lit
 * parmi ceux qui y ont une désignation active (`DistributionHolderLib::getProducersPostponable()`), le
 * premier par défaut, puis sa livraison comme le producteur la lit pour la reporter, avec la même
 * règle d'état et la même alerte (`DistributionHolder::getCancelRefusal()`) : la page restée ouverte
 * sur une livraison que quelqu'un d'autre a annulée ou reportée le dit, sans erreur. Une date livrée
 * par un contrat archivé refuse, comme l'annulation.
 */
$preparePostpone = function(\stdClass $data, ?int $producerId, ?int $postponedTo): void {

	\amap\BalanceLib::checkOpenByDistributions(new Collection([$data->e['id'] => $data->e]));

	$data->cProducer = \amap\DistributionHolderLib::getProducersPostponable($data->e);

	// Le producteur posté se lit hors de la liste : sa livraison annulée ou reportée entre-temps l'en a
	// retiré, et le refus d'état dit alors ce qui s'est passé. Un producteur sans livraison sur la date
	// reste en 404, par le premier `validate()` de sa livraison.
	$data->eProducer = ($producerId === NULL) ?
		$data->cProducer->first() ?? new \amap\Producer() :
		\amap\ProducerLib::getById($producerId);

	$data->eProducer->validate();

	$data->eDistributionHolder = \amap\DistributionHolderLib::getByProducerAndDistribution($data->eProducer, $data->e['id'])->validate();
	$data->eDistributionHolder->validate('acceptCancel', onFail: fn() => throw new FailAction('amap\DistributionHolder::'.$data->eDistributionHolder->getCancelRefusal('postpone.changed')));

	\amap\DistributionHolderLib::fillPostpone($data->eDistributionHolder, $postponedTo, \amap\Contract::AMAP);

	// Faute de date où reporter, le panneau mène à la pose de nouvelles dates, qu'une AMAP fermée refuse.
	$data->datesCreate = \structure\StructureLib::getById($data->e['amap']['id'])->acceptAmapDates();

};

new \amap\DistributionPage()
	->getElement(fn($data) => \amap\DistributionLib::readByElement('amap\\Distribution', INPUT('id', '?int')))
	->applyElement(function($data, \amap\Distribution $eDistribution) {

		\amap\DistributionLib::fillPoints(new Collection([$eDistribution]));
		\amap\DistributionLib::fillWithYear(new Collection([$eDistribution]));

	})
	->update(function($data) {

		// « Commandes » dit la fenêtre de la boutique en ligne quand l'AMAP l'a allumée, et la fermeture de
		// chaque contrat en commande par date qui couvre la date, boutique allumée ou non
		// (`DistributionUi::getOrderWindow()`).
		$data->e['hasShop'] = $data->e['amap']->conf(\amap\Configuration::class)->hasShop();

		\amap\ContractLib::fillOrdersDeadline(new Collection([$data->e]), \amap\ProducerLib::getDeliveringByAmap($data->e['amap'], ['id']));

		// Ceux que le panneau propose de prévenir si le jour change (G10-12), et les lieux entre
		// lesquels il choisit, sur une date qui se déplace.
		if($data->e->acceptUpdateDay()) {
			\amap\DistributionLib::fillNotifiedMoved(new Collection([$data->e]));
			$data->e['cPointSeason'] = \amap\DistributionLib::getCollectionPoints($data->e['amap']);

			// Les ventes qui refuseraient que le jour change ferment son champ.
			\amap\DistributionLib::fillSalesAttached(new Collection([$data->e]));

		}

		// « Annuler » au pied du panneau, par le même choix que le disque de la date dépliée
		// (`DistributionUi::getRemoveLink()`) : le panneau qui nomme les paniers si une souscription
		// engagée en a un ce jour-là, la confirmation qui compte les commandes annulées et les
		// permanenciers prévenus sinon. Une distribution vide s'y supprime.
		$cDistribution = new Collection([$data->e['id'] => $data->e]);

		\amap\BalanceLib::fillArchivedByDistributions($cDistribution);
		\amap\DistributionLib::fillEmpty($cDistribution);

		if($data->e->assertRemove()) {

			\amap\SubscriptionDistributionLib::fillEngagedByDistributions($cDistribution);
			\amap\DutyLib::fillWithdrawn($data->e);
			\amap\DistributionLib::fillOrders($cDistribution);

		}

		throw new ViewAction($data);

	})
	->read('cancel', function($data) use ($readHelp, $prepareCancel) {

		$prepareCancel($data);
		$readHelp($data, $data->e);

		throw new ViewAction($data);

	}, validate: ['canCancel'])
	->read('postpone', function($data) use ($readHelp, $preparePostpone) {

		$preparePostpone($data, GET('producer', '?int'), GET('postponedTo', '?int'));
		$readHelp($data, $data->e);

		throw new ViewAction($data);

	}, validate: ['canCancel'])
	->write('doPostpone', function($data) use ($preparePostpone) {

		$preparePostpone($data, POST('producer', '?int'), POST('postponedTo', '?int'));

		\amap\DistributionHolderLib::postponeDelivery($data->eDistributionHolder, $_POST, 'amap');

		throw new ReloadAction('amap', 'DistributionHolder::postponedByAmap');

	}, validate: ['canCancel'])
	->write('doUpdate', function($data) {

		// Le panneau d'une date annulée n'a de champ ni pour le jour ni pour le lieu
		// (`Distribution::acceptUpdateDay()`) : posté pour elle, l'un ou l'autre ne vient pas de lui, et
		// rien ne s'écrit.
		$moves = $data->e->acceptUpdateDay();

		if($moves === FALSE and (post_exists('deliveryDate') or post_exists('point'))) {
			throw new NotExpectedAction('Canceled distribution cannot be moved');
		}

		$fw = new FailWatch();

		$data->e->build(\amap\DistributionLib::getPropertiesUpdate(), $_POST);

		// Le panneau ne poste le lieu que s'il y a à choisir, entre plusieurs points.
		if($moves and post_exists('point')) {
			\amap\DistributionLib::preparePoint($data->e, POST('point', '?int'));
		}

		if($moves) {
			\amap\DistributionLib::updateDay($data->e, \amap\ConfigurationLib::readByStructure($data->e['amap']), POST('deliveryDate'));
		}

		$fw->validate();

		if($moves === FALSE) {
			\amap\DistributionLib::update($data->e, \amap\DistributionLib::getPropertiesUpdate());
			throw new ReloadAction('amap', 'Distribution::updated');
		}

		\amap\DistributionLib::updateShopDate($data->e);

		// Après l'écriture : un e-mail qui annonce un jour ne part pas avant que ce jour soit posé.
		$sent = POST('notify', 'bool') ? \amap\DistributionLib::notifyMoved($data->e) : 0;

		if($sent > 0) {
			throw new ReloadAction('amap', ($data->e['deliveryDateBefore'] === NULL) ? 'Distribution::updatedNotified' : 'Distribution::movedNotified', ['count' => $sent]);
		}

		throw new ReloadAction('amap', 'Distribution::updated');

	}, validate: ['canUpdate', 'acceptUpdate'])
	// « Choisir des producteurs » d'une date : le panneau des dates de chaque producteur, pris par la
	// date, pour le bureau qui l'ouvre depuis une date que personne ne livre. Les états sont ceux de la
	// liste désignable de ce panneau, une date à venir et active.
	->read('updateHolders', function($data) {

		$data->cProducer = \amap\DistributionHolderLib::getChoicesByDistribution($data->e);

		throw new ViewAction($data);

	}, validate: ['canUpdate', 'acceptUpdate', 'acceptUpdateHolder'])
	->write('doUpdateHolders', function($data) {

		$cProducer = \amap\DistributionHolderLib::getChoicesByDistribution($data->e);

		$fw = new FailWatch();

			$cProducerChecked = \amap\DistributionHolderLib::prepareProducers($cProducer, POST('producers', 'array'));

		$fw->validate();

		// La porte du panneau des dates de chaque producteur, que l'enregistrement emprunte pour chacun.
		// `Collection::validate()` refuse une liste vide, celle d'une AMAP sans producteur, où rien ne
		// s'écrit.
		if($cProducer->notEmpty()) {
			$cProducer->validate('canUpdateDates', 'acceptUpdate');
		}

		$cProducerAdded = \amap\DistributionHolderLib::synchronizeByDistribution($data->e, $cProducer, $cProducerChecked, \amap\DistributionHolderLib::prepareOpen($cProducer, POST('producersOpen', 'array')));

		// Le jour et la ligne de la date perdent leur marque et rouvrent la feuille, et sa fiche, quand elle a
		// un onglet, change de producteurs et perd son geste : des blocs que seule la page sait préparer.
		throw new ReloadAction('amap', 'Distribution::holdersChosen', [
			'count' => 1,
			'unserved' => \amap\SubscriptionLib::countUnserved($cProducerAdded, new Collection([$data->e]))
		]);

	}, validate: ['canUpdate', 'acceptUpdate', 'acceptUpdateHolder']);

new Page(function($data) {

		\amap\DistributionLib::connectAmapByIds(GET('ids', 'array'));

	})
	->get('updateSlotCollection', function($data) {

		$data->c = \amap\DistributionLib::getByIds(GET('ids', 'array'));

		if($data->c->empty()) {
			throw new NotExistsAction('amap\Distribution');
		}

		$data->c->validate('canUpdate', 'acceptUpdate');

		\amap\DistributionLib::fillPoints($data->c);

		// Le créneau saisi remplace celui de chaque point des dates choisies : le panneau le dit dès
		// qu'une d'elles en porte plusieurs.
		$data->pointsSeveral = ($data->c->find(fn(\amap\Distribution $eDistribution) => $eDistribution['cPoint']->count() > 1)->notEmpty());

		$data->slotShared = \amap\DistributionLib::getSlotShared($data->c);

		// Une date annulée garde son créneau à corriger, et n'a plus personne à prévenir.
		$cDistributionActive = $data->c->find(fn(\amap\Distribution $eDistribution) => $eDistribution->acceptUpdateDay());

		$data->slotOwn = $cDistributionActive->find(fn(\amap\Distribution $eDistribution) => $eDistribution['slotStart'] !== NULL)->notEmpty();

		[$data->cCustomerNotified, $data->cProducerNotified, $data->cCustomerUnreachable, $data->cCustomerOrderNotified] = \amap\DistributionLib::getNotifiedByDistributions($cDistributionActive, canceled: FALSE);

		throw new ViewAction($data);

	})
	->get('cancelCollection', function($data) use ($getUrl, $readHelp, $prepareCancel) {

		// Indexées par identifiant : chaque panier déduit retrouve sa date dans le panneau.
		$data->c = \amap\DistributionLib::getByIds(GET('ids', 'array'), index: 'id');

		if($data->c->empty()) {
			throw new NotExistsAction('amap\Distribution');
		}

		$data->c->validate('canCancel');

		// Les distributions vides se suppriment, annulées comprises, et les autres s'annulent.
		\amap\DistributionLib::fillEmpty($data->c);

		$data->cDistributionEmpty = $data->c->find(fn(\amap\Distribution $eDistribution) => $eDistribution->acceptDelete());

		// Comme la lecture d'une date : la sélection toute annulée, par le rechargement qui suit
		// l'annulation en page entière ou par son adresse, mène à la liste. Une sélection dont une date
		// seulement est annulée garde son refus.
		if(
			$data->cDistributionEmpty->empty() and
			$data->c->contains(fn(\amap\Distribution $eDistribution) => $eDistribution['status'] !== \amap\Distribution::CANCELED) === FALSE
		) {
			throw new RedirectAction($getUrl($data->c), httpStatus: 'HTTP/1.1 302 Found');
		}

		\amap\BalanceLib::checkOpenByDistributions($data->c);

		$readHelp($data, $data->c->first());

		$data->c = $data->c->find(fn(\amap\Distribution $eDistribution) => $eDistribution->acceptDelete() === FALSE);

		// Une sélection de distributions toutes vides n'en annule aucune, et `validate()` refuse une collection vide.
		if($data->c->notEmpty()) {
			$data->c->validate('acceptCancel', onFail: fn() => throw new FailAction('amap\Distribution::cancel.changed'));
		}

		// Une seule date ouvre son propre panneau. Après les gardes de la sélection, que le panneau de la
		// date rejoue sur elle, et sur la date préparée comme par son adresse (`applyElement()` de
		// `DistributionPage`).
		if($data->c->count() === 1 and $data->cDistributionEmpty->empty()) {

			\amap\DistributionLib::fillPoints($data->c);
			\amap\DistributionLib::fillWithYear($data->c);

			$data->e = $data->c->first();

			$prepareCancel($data);

			throw new ViewAction($data, ':cancel');

		}

		foreach([$data->c, $data->cDistributionEmpty] as $cDistribution) {
			\amap\DistributionLib::fillWithYear($cDistribution);
			\amap\DutyLib::fillWithdrawnByDistributions($cDistribution, FALSE);
			$cDistribution->sort(fn(\amap\Distribution $e1, \amap\Distribution $e2) => [$e1['shopDate']['deliveryDate'], $e1['id']] <=> [$e2['shopDate']['deliveryDate'], $e2['id']]);
		}

		$data->cSubscriptionDistributionFollowing = \amap\SubscriptionDistributionLib::getHostedFollowing($data->c);
		$data->cSubscriptionDistributionDeducted = \amap\SubscriptionDistributionLib::prepareDeductedByDistributions($data->c, new \amap\Producer(), $data->cSubscriptionDistributionFollowing);
		$data->amountDeducted = \amap\SubscriptionDistributionLib::getAmountDeductedByCollection($data->cSubscriptionDistributionDeducted);

		[$data->cCustomerNotified, $data->cProducerNotified, $data->cCustomerUnreachable, $data->cCustomerOrderNotified] = \amap\DistributionLib::getNotifiedByDistributions($data->c);

		// Ouvert en `data-ajax`, le panneau n'est une page entière que par son adresse tapée ou rechargée.
		$data->origin = (Route::getRequestedWith() === 'ajax') ? NULL : 'list';

		throw new ViewAction($data);

	})
	->get('restoreCollection', function($data) use ($getUrl) {

		$data->c = \amap\DistributionLib::getByIds(GET('ids', 'array'), index: 'id');

		if($data->c->empty()) {
			throw new NotExistsAction('amap\Distribution');
		}

		$data->c->validate('canRestore');

		// Rouvert par son adresse sur une sélection déjà rétablie, le panneau mène à la liste, comme celui
		// de l'annulation
		if($data->c->find(fn(\amap\Distribution $eDistribution) => $eDistribution->acceptRestore())->empty()) {
			throw new RedirectAction($getUrl($data->c), httpStatus: 'HTTP/1.1 302 Found');
		}

		$data->c->validate('acceptRestore');

		\amap\BalanceLib::checkOpenByDistributions($data->c);

		\amap\DistributionLib::fillWithYear($data->c);

		$data->c->sort(fn(\amap\Distribution $e1, \amap\Distribution $e2) => [$e1['shopDate']['deliveryDate'], $e1['id']] <=> [$e2['shopDate']['deliveryDate'], $e2['id']]);

		$data->cSubscriptionDistributionLeft = \amap\SubscriptionDistributionLib::getLeftByCancel($data->c);

		[$data->cCustomerNotified, $data->cProducerNotified, $data->cCustomerUnreachable, $data->cCustomerOrderNotified] = \amap\DistributionLib::getNotifiedRestored($data->c);

		$data->notify = $data->c->contains(fn(\amap\Distribution $eDistribution) => $eDistribution['cancelNotified']);
		$data->cancel = GET('cancel', 'int[]');
		$data->origin = (Route::getRequestedWith() === 'ajax') ? NULL : 'list';

		throw new ViewAction($data);

	});

new \amap\DistributionPage(function($data) {

		\amap\DistributionLib::connectAmapByIds(POST('ids', 'array'));

	})
	->writeCollection('doUpdateSlotCollection', function($data) {

		$fw = new FailWatch();

		\amap\DistributionLib::prepareSlotCollection($data->c, $_POST);

		$fw->validate();

		\amap\DistributionLib::updateSlotCollection($data->c);

		$sent = POST('notify', 'bool') ? \amap\DistributionLib::notifySlotCollection($data->c) : 0;

		if($sent > 0) {
			throw new ReloadAction('amap', 'Distribution::slotUpdatedCollectionNotified', ['count' => $sent]);
		}

		throw new ReloadAction('amap', 'Distribution::slotUpdatedCollection');

	}, validate: ['canUpdate', 'acceptUpdate'])
	->writeCollection('doCancelCollection', function($data) use ($getUrl) {

		\amap\BalanceLib::checkOpenByDistributions($data->c);

		// L'écran dit lesquelles il annonce supprimées : une distribution qui n'est plus vide refuse le geste entier.
		// Le geste d'une seule date la poste seule, et le panneau d'une sélection en poste la liste.
		$empty = POST('empty', 'int[]') ?: [POST('empty', 'int')];

		$cDistributionEmpty = $data->c->find(fn(\amap\Distribution $eDistribution) => in_array($eDistribution['id'], $empty, TRUE));
		$cDistributionCanceled = $data->c->find(fn(\amap\Distribution $eDistribution) => in_array($eDistribution['id'], $empty, TRUE) === FALSE);

		$fw = new FailWatch();

		if($cDistributionCanceled->empty()) {

			$sent = \amap\DistributionLib::deleteEmptyCollection($cDistributionEmpty);

			$fw->validate();

			if(POST('origin') === '') {
				throw new ReloadAction('amap', 'Distribution::deletedCollection', ['count' => $cDistributionEmpty->count(), 'sent' => $sent]);
			}

			throw new RedirectAction($getUrl($cDistributionEmpty, 'amap\\'.(($cDistributionEmpty->count() === 1) ? 'Distribution::deleted' : 'Distribution::deletedSeveral')), httpStatus: 'HTTP/1.1 302 Found');

		}

		\amap\DistributionLib::prepareCancelCollection($cDistributionCanceled);

		$fw->validate();

		// La confirmation d'une date sans souscription engagée ne porte pas de choix : elle annonce que les
		// clients des commandes annulées sont prévenus, comme les permanenciers.
		$notify = POST('notify', 'bool', TRUE);

		$sent = \amap\DistributionLib::cancelCollection($cDistributionCanceled, $notify, $cDistributionEmpty);

		$fw->validate();

		if($cDistributionEmpty->notEmpty()) {

			if(POST('origin') === '') {
				throw new ReloadAction('amap', 'Distribution::removedCollection', ['canceled' => $cDistributionCanceled->count(), 'deleted' => $cDistributionEmpty->count(), 'sent' => $sent]);
			}

			throw new RedirectAction($getUrl($data->c, 'amap\\Distribution::removedSeveral'), httpStatus: 'HTTP/1.1 302 Found');

		}

		// Le nombre d'e-mails ne se dit que si le bureau a prévenu, comme au déplacement (G11-05).
		if($notify and $sent > 0) {
			$success = ($data->c->count() === 1) ? 'Distribution::canceledNotified' : 'Distribution::canceledCollectionNotified';
		} else {
			$success = 'Distribution::canceledCollection';
		}

		// Sans origine postée, le panneau se recharge sur l'écran qu'il recouvre. La page entière en poste
		// une : recharger son adresse rouvrirait l'annulation fermée. Le message y suit l'adresse, qui ne
		// porte pas de nombre, donc ni celui des dates ni celui des e-mails.
		if(POST('origin') === '') {
			throw new ReloadAction('amap', $success, ['count' => $data->c->count(), 'sent' => $sent]);
		}

		$success = ($data->c->count() === 1) ? 'Distribution::canceled' : 'Distribution::canceledSeveral';

		throw new RedirectAction($getUrl($data->c, 'amap\\'.$success), httpStatus: 'HTTP/1.1 302 Found');

	}, validate: ['canCancel'])
	->writeCollection('doRestoreCollection', function($data) use ($getUrl) {

		\amap\BalanceLib::checkOpenByDistributions($data->c);

		// Sans choix posté, personne n'est prévenu
		[$orders, $sent] = \amap\DistributionLib::restoreCollection($data->c, POST('notify', 'bool'));

		$data->success = [
			'count' => $data->c->count(),
			'orders' => $orders,
			'sent' => $sent
		];

		// Les dates que « Modifier les dates » a décochées avec celles-ci
		$data->cancel = POST('cancel', 'int[]');

		if($data->cancel !== []) {
			throw new ViewAction($data);
		}

		if(POST('origin') === '') {
			throw new ReloadAction('amap', 'Distribution::restoredCollection', $data->success);
		}

		$success = ($data->c->count() === 1) ? 'Distribution::restored' : 'Distribution::restoredSeveral';

		throw new RedirectAction($getUrl($data->c, 'amap\\'.$success), httpStatus: 'HTTP/1.1 302 Found');

	}, validate: ['canRestore', 'acceptRestore']);
?>

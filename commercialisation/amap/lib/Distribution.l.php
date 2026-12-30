<?php
namespace amap;

/**
 * Les distributions d'une AMAP : le calendrier du collectif.
 *
 * Une distribution est adossée à une `shop\Date` (`UNIQUE(shopDate)`) qui porte le jour, la fenêtre de
 * commande et les points de retrait ; la distribution porte ce qui appartient au collectif, son statut
 * et, le cas échéant, un créneau propre. Rien ne tient la paire en base, aucune clé
 * étrangère : la date naît d'abord, la distribution ensuite, dans une transaction ouverte ici.
 */
class DistributionLib extends DistributionCrud {

	/**
	 * Le chemin de chaque élément de l'AMAP sans rattachement jusqu'à la colonne `amap` qui porte sa structure
	 * (`getAmapById()`), `structure` pour la fiche d'un adhérent.
	 */
	const ELEMENT_PATHS = [
		'amap\\Distribution' => [],
		'amap\\Configuration' => [],
		'amap\\Membership' => [],
		'amap\\Duty' => ['distribution'],
		'amap\\Volunteer' => ['duty', 'distribution'],
		'selling\\Customer' => [],
	];

	/**
	 * L'AMAP d'un élément lu par l'identifiant de la requête, avant qu'aucune structure ne soit ouverte, vide si rien
	 * ne répond. La lecture n'ouvre rien et ne
	 * rend que l'identifiant de l'AMAP.
	 */
	public static function getAmapById(string $module, ?int $id): \structure\Structure {

		if($id === NULL) {
			return new \structure\Structure();
		}

		$path = self::ELEMENT_PATHS[$module];
		$column = ($module === 'selling\\Customer') ? 'structure' : 'amap';

		$select = [$column];

		foreach(array_reverse($path) as $property) {
			$select = [$property => $select];
		}

		$e = $module::model()
			->select($select)
			->whereId($id)
			->get();

		foreach($path as $property) {

			if($e->empty()) {
				break;
			}

			$e = $e[$property];

		}

		return $e->empty() ? new \structure\Structure() : $e[$column];

	}

	/**
	 * Ouvre l'AMAP d'un élément pour la page qui le lit, puis le lit, par `$read` ou par l'identifiant
	 * (`connectAmap()`).
	 */
	public static function readByElement(string $module, ?int $id, ?\Closure $read = NULL, bool $customer = FALSE): \Element {

		$eStructureAmap = self::getAmapById($module, $id);

		if($eStructureAmap->empty()) {
			throw new \NotExistsAction($module.' #'.$id);
		}

		self::connectAmap(\structure\StructureLib::getById($eStructureAmap), $customer);

		return $read === NULL ? ($module.'Lib')::getById($id) : $read();

	}

	/**
	 * Ouvre l'AMAP d'une sélection de dates, par la première (`connectAmap()`) : la lecture gardée de la sélection
	 * ne rend ensuite que des dates de cette AMAP, et chacune passe ensuite le droit de l'action. Une date supprimée
	 * depuis l'affichage de la page refuse la sélection entière, avec la raison.
	 */
	public static function connectAmapByIds(array $ids): void {

		$ids = array_unique(array_filter(array_map(intval(...), array_filter($ids, is_scalar(...)))));

		if($ids === []) {
			throw new \NotExistsAction('amap\Distribution');
		}

		$cDistribution = Distribution::model()
			->select(['id', 'amap'])
			->whereId('IN', $ids)
			->sort(['id' => SORT_ASC])
			->getCollection();

		if($cDistribution->notEmpty()) {
			self::connectAmap(\structure\StructureLib::getById($cDistribution->first()['amap']));
		}

		if($cDistribution->count() < count($ids)) {
			throw new \FailAction('amap\Distribution::cancel.changed');
		}

	}

	/**
	 * Ouvre l'AMAP pour la page d'un de ses éléments, avant de le lire : pour son bureau et ses référents
	 * (`canAmapCollective()`), et, si `$customer`, pour l'adhérent dont la fiche passe la porte. Sans aucun de ces
	 * droits, rien ne s'ouvre et l'élément est introuvable. Seul qui peut lire l'AMAP la fait migrer.
	 */
	public static function connectAmap(\structure\Structure $eStructureAmap, bool $customer = FALSE): void {

		if($eStructureAmap->empty() or $eStructureAmap->isAmap() === FALSE) {
			throw new \NotExistsAction('structure\Structure #'.($eStructureAmap['id'] ?? ''));
		}

		if($eStructureAmap->canAmapCollective() === FALSE) {

			$eCustomer = $customer ? \selling\CustomerLib::getByUserAndStructure(\user\ConnectionLib::getOnline(), $eStructureAmap) : new \selling\Customer();

			if($eCustomer->empty() or $eCustomer->canPublic() === FALSE) {
				throw new \NotExistsAction('structure\Structure #'.$eStructureAmap['id']);
			}

		}

		\structure\StructureLib::connectDatabase($eStructureAmap, migrate: $eStructureAmap->canRead());

	}

	/**
	 * La durée que propose « Poser les dates », en semaines, depuis la première date
	 * (`getCollectionEnd()`). Une année civile compte un ou deux jours de plus : mesurée ainsi, la
	 * période proposée ne compterait plus le même nombre de fois le jour de distribution.
	 */
	const COLLECTION_WEEKS = 52;

	/** Les dates que l'écran des distributions montre sous la fiche, sur le modèle de `DashboardLib::NEXT`. */
	const int COMING = 2;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['slotStart', 'slotEnd'];
	}

	/**
	 * ⚠️ L'ordre compte : l'étape `consistency` de `slotEnd` (`Distribution::properties()`) lit
	 * `slotStart`, qui doit donc être construit avant elle. Même contrainte, même raison que
	 * `ConfigurationLib::getPropertiesWindow()`.
	 */
	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['slotStart', 'slotEnd'];
	}

	/**
	 * ⚠️ La jointure n'est pas un doublon de la sous-sélection `shopDate` : une propriété déléguée part
	 * en **requête séparée**, sans alias dans celle-ci, donc ni le tri ni le filtre par jour ne
	 * pourraient s'y appuyer. Le jour n'est pas une colonne de la distribution, et une date décalée doit
	 * se ranger à son nouveau jour.
	 */
	public static function getByAmap(\structure\Structure $eStructure): \Collection {

		$eStructure->expects(['id']);

		return Distribution::model()
			->select(Distribution::getSelection())
			->join(\shop\Date::model(), 'm1.shopDate = m2.id')
			->whereAmap($eStructure)
			->sort(new \Sql('m2.deliveryDate ASC, m1.id ASC'))
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les jours de distribution de l'AMAP, passés et annulés compris, une fois chacun et dans l'ordre :
	 * le calendrier sur lequel se compte le rythme d'un producteur
	 * (`DistributionHolderLib::getRhythmDates()`).
	 */
	public static function getDeliveryDatesByAmap(\structure\Structure $eStructure): array {

		$eStructure->expects(['id']);

		$dates = Distribution::model()
			->select(['shopDate' => ['deliveryDate']])
			->whereAmap($eStructure)
			->getCollection()
			->makeArray(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate']);

		$dates = array_values(array_unique($dates));
		sort($dates);

		return $dates;

	}

	/**
	 * `distributionsDesignable` sur chaque producteur : le nombre de distributions actives et à venir
	 * de son AMAP, celles que le panneau de ses dates propose (`getUpcomingByAmap()`, sur le même
	 * `CURRENT_DATE`). À zéro, « Choisir mes dates » ne s'offre nulle part (`Producer::acceptUpdateDates()`).
	 * Une lecture pour toutes les AMAP de la collection.
	 */
	public static function fillDistributionsDesignableByProducers(\Collection $cProducer): void {

		if($cProducer->empty()) {
			return;
		}

		$cDistribution = Distribution::model()
			->select([
				'amap',
				'distributions' => new \Sql('COUNT(*)', 'int')
			])
			->join(\shop\Date::model(), 'm1.shopDate = m2.id AND m2.deliveryDate >= CURRENT_DATE')
			->whereAmap('IN', $cProducer->getColumnCollection('amap'))
			->where('m1.status', Distribution::ACTIVE)
			->group('m1.amap')
			->getCollection(NULL, NULL, 'amap');

		foreach($cProducer as $eProducer) {
			$eProducer['distributionsDesignable'] = $cDistribution->offsetExists($eProducer['amap']['id']) ? $cDistribution[$eProducer['amap']['id']]['distributions'] : 0;
		}

	}

	/**
	 * Les dates que le panneau de la fiche producteur peut proposer : actives et à venir. Une date
	 * passée ou annulée ne se désigne plus (`Distribution::acceptUpdateHolder()`), et sort donc de la
	 * liste plutôt que de s'y afficher désactivée.
	 *
	 * `$onlyActive = FALSE` rend **toutes les dates à venir, annulées comprises** : c'est le
	 * calendrier publié sur le site de l'AMAP, où une date annulée s'affiche marquée plutôt que de
	 * disparaître. `$properties` décide les colonnes qu'une page publique fait lire, la sélection
	 * complète restant le défaut.
	 */
	public static function getUpcomingByAmap(\structure\Structure $eStructure, array $properties = [], bool $onlyActive = TRUE): \Collection {

		$eStructure->expects(['id']);

		return Distribution::model()
			->select($properties ?: Distribution::getSelection())
			->join(\shop\Date::model(), 'm1.shopDate = m2.id AND m2.deliveryDate >= CURRENT_DATE')
			->whereAmap($eStructure)
			->where('m1.status', Distribution::ACTIVE, if: $onlyActive)
			->sort(new \Sql('m2.deliveryDate ASC, m1.id ASC'))
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les dates dont les ventes peuvent être dues à ce passage, toutes AMAP confondues (A2) : actives,
	 * pas encore passées (R7, une date passée se saute et ne se rattrape plus, sauf rétablie,
	 * `getForSalesResumed()`), et livrées avant
	 * aujourd'hui plus le plus long délai de la table.
	 *
	 * La borne est large exprès : le délai d'une date se décide par producteur, sur ses seuls contrats
	 * engagés (R8, `SubscriptionDistributionLib::getSaleTerms()`), et ne se connaît donc pas avant
	 * d'avoir lu les engagements. Le maximum de la table est le seul nombre qui ne peut écarter aucune
	 * date due, et il évite de lire les engagements de toute la saison à venir. La date limite de
	 * l'adhérent ne fait que retarder une vente (`SaleLib::getDueAt()`) : elle n'élargit pas la borne.
	 * Elle vaut au moins un jour : la date du lendemain reste candidate quand tous les délais valent 0,
	 * puisque la fin de ses commandes s'annonce la veille (`SaleLib::announceEndedByDistributions()`).
	 */
	public static function getForSales(): \Collection {

		// Une table sans contrat rend un maximum nul, lu 0, que le plancher porte à un jour.
		$saleDelay = (int)Contract::model()
			->select(['saleDelayMax' => new \Sql('MAX(saleDelay)')])
			->get()['saleDelayMax'];

		// La tâche balaie toutes les AMAP sans en ouvrir aucune
		return Distribution::model()
			->select(Distribution::getSelection())
			->join(\shop\Date::model(), 'm1.shopDate = m2.id')
			// Aucun index ne porte `status` : la tâche balaie amapDistribution, et la fenêtre de dates borne m2.
			->where('m1.status', Distribution::ACTIVE)
			->where('m2.deliveryDate', '>=', \Clock::date())
			->where('m2.deliveryDate', '<', date('Y-m-d', \Clock::shift('+'.(max($saleDelay, 1) + 1).' days')))
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les dates passées qu'un rétablissement a laissées avec des ventes à créer (`restoreCollection()`), toutes
	 * AMAP confondues. `$mDistribution` borne la lecture, pour un test qui ne touche qu'à son AMAP.
	 */
	public static function getForSalesResumed(DistributionModel $mDistribution = new DistributionModel()): \Collection {

		return $mDistribution
			->select(Distribution::getSelection())
			->join(\shop\Date::model(), 'm1.shopDate = m2.id')
			->where('m1.salesResumed', TRUE)
			->where('m1.status', Distribution::ACTIVE)
			->where('m2.deliveryDate', '<', \Clock::date())
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les distributions actives de l'AMAP dont la livraison tombe entre aujourd'hui et `$dateEnd`
	 * inclus : la fenêtre que les deux passes de nuit de `DutyLib` balaient.
	 *
	 * C'est une fenêtre et non une égalité stricte sur le jour du délai : une nuit de cron sautée
	 * décale l'envoi au lieu de le supprimer, et un poste posé tardivement par le report de la liste
	 * du collectif y entre encore. Ce que l'envoi ne recommence pas vient de la marque qu'il pose,
	 * pas de la borne.
	 *
	 * ⚠️ `$dateEnd` part **verbatim** dans le `ON`, que le cadriciel ne prépare pas : le refus est
	 * celui de `getByPeriod()`, qui borne de la même façon.
	 */
	public static function getByAmapUntil(\structure\Structure $eStructure, string $dateEnd): \Collection {

		$eStructure->expects(['id']);

		if(\Filter::check('date', $dateEnd) === FALSE) {
			throw new \NotExpectedAction('Invalid window bound.');
		}

		return Distribution::model()
			->select(Distribution::getSelection())
			->join(\shop\Date::model(), 'm1.shopDate = m2.id AND m2.deliveryDate BETWEEN CURRENT_DATE AND \''.$dateEnd.'\'')
			->whereAmap($eStructure)
			->where('m1.status', Distribution::ACTIVE)
			->sort(new \Sql('m2.deliveryDate ASC, m1.id ASC'))
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les distributions actives de l'AMAP dont la livraison tombe entre ces deux jours inclus, la
	 * fenêtre de l'e-mail de la distribution. Les deux bornes arrivent en argument : la passe lit son
	 * jour sur `\Clock`, qu'un test fige, là où `getByAmapUntil()` lit celui de la base.
	 */
	public static function getByAmapBetween(\structure\Structure $eStructure, string $dateStart, string $dateEnd): \Collection {

		$eStructure->expects(['id']);

		return Distribution::model()
			->select(Distribution::getSelection())
			->join(\shop\Date::model(), 'm1.shopDate = m2.id')
			->whereAmap($eStructure)
			->where('m1.status', Distribution::ACTIVE)
			->where('m2.deliveryDate', '>=', $dateStart)
			->where('m2.deliveryDate', '<=', $dateEnd)
			->sort(new \Sql('m2.deliveryDate ASC, m1.id ASC'))
			->getCollection(NULL, NULL, 'id');

	}

	public static function getByPeriod(\structure\Structure $eStructure, string $periodStart, string $periodEnd): \Collection {

		if(
			\Filter::check('date', $periodStart) === FALSE or
			\Filter::check('date', $periodEnd) === FALSE
		) {
			throw new \NotExpectedAction('Invalid period bounds.');
		}

		return Distribution::model()
			->select(Distribution::getSelection())
			->join(\shop\Date::model(), 'm1.shopDate = m2.id AND m2.deliveryDate BETWEEN \''.$periodStart.'\' AND \''.$periodEnd.'\'')
			->whereAmap($eStructure)
			->sort(new \Sql('m2.deliveryDate ASC, m1.id ASC'))
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les distributions actives de l'AMAP passées entre ces deux jours inclus, dont ce qui reste
	 * impayé n'a pas encore été rappelé (`RemindLib::remindUnpaid()`), et celles des dates de
	 * `$cShopDateLate`, où une vente livrée au rattrapage reste à rappeler
	 * (`RemindUnpaidLib::getUnpaidLateShopDates()`). `inWindow` sépare les premières, dont tout se
	 * rappelle, des secondes, dont seules les ventes se rappellent : leurs factures et leurs échéances
	 * sont parties avec la relance de la distribution, ou ont passé leurs trente jours.
	 *
	 * Chacune porte `deliveryDateBefore`, le jour de la distribution active qui la précède, `NULL` pour
	 * la première de l'AMAP : les échéances échues entre les deux lui appartiennent.
	 */
	public static function getUnpaidDue(\structure\Structure $eStructure, string $dateStart, string $dateEnd, \Collection $cShopDateLate = new \Collection()): \Collection {

		if(
			\Filter::check('date', $dateStart) === FALSE or
			\Filter::check('date', $dateEnd) === FALSE
		) {
			throw new \NotExpectedAction('Invalid window bounds.');
		}

		$inWindow = 'm2.deliveryDate BETWEEN '.Distribution::model()->format($dateStart).' AND '.Distribution::model()->format($dateEnd).' AND m1.unpaidEmailedAt IS NULL';

		return Distribution::model()
			->select(Distribution::getSelection() + [
				'deliveryDateBefore' => new \Sql(new DistributionModel()
					->select(['deliveryDateBefore' => new \Sql('MAX(s2.deliveryDate)', 'date')])
					->join(new \shop\DateModel(), 's1.shopDate = s2.id')
					->where('s1.amap', new \Sql('m1.amap'))
					->where('s1.status', Distribution::ACTIVE)
					->where('s2.deliveryDate', '<', new \Sql('m2.deliveryDate'))
					->getSql(), 'date'),
				'inWindow' => new \Sql($inWindow, 'bool')
			])
			->join(\shop\Date::model(), 'm1.shopDate = m2.id')
			->whereAmap($eStructure)
			->where('m1.status', Distribution::ACTIVE)
			->or(
				fn() => $this->where($inWindow),
				fn() => $this->where('m1.shopDate', 'IN', $cShopDateLate)
			)
			->sort(new \Sql('m2.deliveryDate ASC, m1.id ASC'))
			->getCollection(NULL, NULL, 'id');

	}

	public static function getByShopDate(\shop\Date $eDate): Distribution {

		return Distribution::model()
			->select(Distribution::getSelection())
			->whereShopDate($eDate)
			->get();

	}

	/** Le nombre de distributions que l'AMAP tient à partir d'aujourd'hui, sans les annulées. */
	public static function countUpcomingByAmap(\structure\Structure $eStructure): int {

		$eStructure->expects(['id']);

		return Distribution::model()
			->join(\shop\Date::model(), 'm1.shopDate = m2.id AND m2.deliveryDate >= CURRENT_DATE')
			->whereAmap($eStructure)
			->where('m1.status', Distribution::ACTIVE)
			->count();

	}

	/**
	 * Le nombre de distributions à venir qui se retirent à ce point. La condition sur la date vit dans
	 * le `ON` et non dans le `WHERE`, et les deux tables sont dans la base commune : `amap` n'est pas un
	 * package de structure.
	 */
	public static function countUpcomingByPoint(\shop\Point $ePoint): int {
		return self::selectUpcomingByPoint($ePoint)->count();
	}

	private static function selectUpcomingByPoint(\shop\Point $ePoint): DistributionModel {

		$ePoint->expects(['id', 'structure']);

		return Distribution::model()
			->join(\shop\Date::model(), 'm1.shopDate = m2.id AND m2.deliveryDate >= CURRENT_DATE AND JSON_CONTAINS(m2.points, \''.(int)$ePoint['id'].'\')')
			->where('m1.amap', $ePoint['structure'])
			->where('m1.status', Distribution::ACTIVE);

	}

	/**
	 * Les distributions à venir qui se tiennent aux heures de ce point de retrait : celle qui pose son
	 * propre créneau ne les reprend pas (`Distribution::getPointSlot()`), et celle du jour ne les suit plus
	 * dès que le créneau du point a commencé. Ce créneau est celui de la base, donc celui d'avant quand le
	 * bureau en saisit un autre.
	 */
	private static function getFollowingPoint(\shop\Point $ePoint): \Collection {

		$cDistribution = self::selectUpcomingByPoint($ePoint)
			->select(Distribution::getSelection())
			->join(\shop\Point::model(), 'm3.id = '.(int)$ePoint['id'].' AND (m2.deliveryDate > CURRENT_DATE OR m3.slotStart IS NULL OR m3.slotStart > CURRENT_TIME)')
			->where('m1.slotStart IS NULL')
			->getCollection(NULL, NULL, 'id');

		self::fillPoints($cDistribution);

		return $cDistribution;

	}

	/**
	 * Ce que le panneau d'un point de retrait dit d'un nouveau créneau avant sa saisie : les distributions
	 * qui le suivront (`cDistributionFollowing`), et ceux que le bureau peut prévenir, réunis comme pour
	 * plusieurs distributions choisies dans le calendrier (`getNotifiedByDistributions()`). Rien n'est posé
	 * sur un point qu'aucune distribution ne suit, et son panneau n'en parle pas.
	 */
	public static function fillFollowingPoint(\shop\Point $ePoint): void {

		$cDistribution = self::getFollowingPoint($ePoint);

		if($cDistribution->empty()) {
			return;
		}

		$ePoint['cDistributionFollowing'] = $cDistribution;
		[$ePoint['cCustomerNotified'], $ePoint['cProducerNotified'], $ePoint['cCustomerUnreachable'], $ePoint['cCustomerOrderNotified']] = self::getNotifiedByDistributions($cDistribution, canceled: FALSE, ePoint: $ePoint);

	}

	/**
	 * Les points de retrait de chaque distribution (`cPoint`), ceux de sa date de boutique, indexés par
	 * identifiant et dans l'ordre où la boutique les range : une date naît avec le point par défaut de
	 * l'AMAP (`getCollectionPointsNew()`), que le bureau change ensuite, et une date posée avant le
	 * 2026-11-21 en porte autant que l'AMAP en tenait alors, chacun avec son créneau (G10-05). Une
	 * lecture pour toute la collection.
	 *
	 * Seuls les points actifs restent : supprimer un point (`PointLib::delete()`) le laisse dans
	 * `shopDate.points`, et l'écran annoncerait une distribution dans un lieu que l'AMAP ne tient plus.
	 * Une souscription restée sur ce point se sert au point de la date (`Subscription::getPointAmong()`).
	 */
	public static function fillPoints(\Collection $cDistribution): void {

		if($cDistribution->empty()) {
			return;
		}

		\shop\PointLib::applyToDates($cDistribution->getColumnCollection('shopDate'));

		foreach($cDistribution as $eDistribution) {
			$eDistribution['cPoint'] = $eDistribution['shopDate']['cPoint']->find(fn(\shop\Point $ePoint) => $ePoint->isActive());
		}

	}

	/** La distribution d'aujourd'hui a passé son heure de fin. Faux sans distribution ce jour, ou sans heure de fin. */
	public static function isTodayEnded(\structure\Structure $eStructureAmap): bool {

		$cDistribution = Distribution::model()
			->select(['id', 'slotStart', 'slotEnd', 'shopDate' => ['deliveryDate', 'points']])
			->join(\shop\Date::model(), 'm2.id = m1.shopDate')
			->whereAmap($eStructureAmap)
			->where('m2.deliveryDate', \Clock::date())
			->getCollection(NULL, NULL, 'id');

		self::fillPoints($cDistribution);

		return $cDistribution->contains(function(Distribution $eDistribution): bool {

			$slotEnd = $eDistribution->getSlot()[1];

			return ($slotEnd !== NULL and \Clock::now()->format('H:i:s') > $slotEnd);

		});

	}

	/**
	 * Ceux des jours de distribution de l'AMAP qui s'annoncent avec chaque point (`weekdaysHeld`), sur la page
	 * publique d'adhésion (décidé le 2026-12-21). Un jour se tait pour un point qui a des dates à venir dont
	 * aucune ne tombe ce jour-là, et un point qui n'en a pas encore les annonce tous.
	 */
	public static function fillWeekdaysHeld(\structure\Structure $eStructure, Configuration $eConfiguration, \Collection $cPoint): void {

		$weekdays = $eConfiguration->getWeekdays();
		$weekdaysPoint = [];

		if($weekdays !== []) {

			foreach(self::getUpcomingByAmap($eStructure, ['id', 'shopDate' => ['deliveryDate', 'points']]) as $eDistribution) {

				foreach($eDistribution['shopDate']['points'] as $point) {
					$weekdaysPoint[$point][] = (int)date('N', strtotime($eDistribution['shopDate']['deliveryDate']));
				}

			}

		}

		foreach($cPoint as $ePoint) {

			$ePoint['weekdaysHeld'] = array_key_exists($ePoint['id'], $weekdaysPoint) ?
				array_values(array_intersect($weekdays, $weekdaysPoint[$ePoint['id']])) :
				$weekdays;

		}

	}

	/**
	 * Le point où se tient chaque date quand ce n'est pas le point par défaut de l'AMAP (`ePointElsewhere`),
	 * que le calendrier marque et que la ligne nomme ; un point vide sinon. Lit les `cPoint` que
	 * `fillPoints()` a posés. Une date qui porte plusieurs points, dont le point par défaut, s'y tient ;
	 * une date qui en porte plusieurs sans lui, état d'avant le 2026-11-21, prend le premier, dans l'ordre
	 * de la boutique. Une AMAP à un seul point ne marque rien sans le demander : `cPoint` ne garde que des
	 * points actifs de l'AMAP, donc ce seul point, qui est aussi celui par défaut.
	 */
	public static function fillPointElsewhere(\Collection $cDistribution, \shop\Point $ePointDefault): void {

		foreach($cDistribution as $eDistribution) {

			$eDistribution->expects(['cPoint']);

			if(
				$eDistribution['cPoint']->empty() or
				$eDistribution['cPoint']->offsetExists($ePointDefault['id'])
			) {
				$eDistribution['ePointElsewhere'] = new \shop\Point();
			} else {
				$eDistribution['ePointElsewhere'] = $eDistribution['cPoint']->first();
			}

		}

	}

	/**
	 * Le lieu de chaque livraison à venir du calendrier d'un producteur (`getHeldMonths()`), et la légende de ces
	 * lieux. Le bureau lit aussi celui d'une date passée ou annulée ; le producteur, lui, n'a plus à y aller, et la
	 * légende compte les mêmes dates que le titre de son calendrier.
	 *
	 * @return list<array{point: \shop\Point, dates: int, elsewhere: bool}>
	 */
	public static function fillHeldPoints(Producer $eProducer, array $months): array {

		$cDistribution = new \Collection();

		foreach($months as $sheet) {
			foreach($sheet['days'] as $eDistribution) {
				if(
					$eDistribution->notEmpty() and
					$eDistribution['status'] === Distribution::ACTIVE and
					$eDistribution['skipped'] === FALSE and
					$eDistribution['shopDate']['deliveryDate'] >= \Clock::date()
				) {
					$cDistribution[$eDistribution['id']] = $eDistribution;
				}
			}
		}

		if($cDistribution->empty()) {
			return [];
		}

		$cPoint = self::getCollectionPoints($eProducer['amap']);
		$ePointDefault = ConfigurationLib::getPointDefault($eProducer['amap']->conf(Configuration::class), $cPoint);

		self::fillPoints($cDistribution);
		self::fillPointElsewhere($cDistribution, $ePointDefault);

		return self::getPointLegend($cDistribution, $cPoint, $ePointDefault);

	}

	/**
	 * La légende des points de retrait du calendrier : le point par défaut, puis chaque autre point dans
	 * l'ordre de `getCollectionPoints()`, avec le nombre des dates montrées qui s'y tiennent, annulées et
	 * passées comprises comme les marques que la légende désigne. Un point sans date ne s'y nomme pas.
	 * Rien quand aucune date n'est ailleurs qu'au point par défaut : le calendrier ne porte alors aucune
	 * marque à expliquer. Lit `ePointElsewhere` (`fillPointElsewhere()`).
	 *
	 * @return list<array{point: \shop\Point, dates: int, elsewhere: bool}>
	 */
	public static function getPointLegend(\Collection $cDistribution, \Collection $cPoint, \shop\Point $ePointDefault): array {

		$counts = [];
		$default = 0;

		foreach($cDistribution as $eDistribution) {

			$eDistribution->expects(['cPoint', 'ePointElsewhere']);

			if($eDistribution['ePointElsewhere']->notEmpty()) {
				$id = $eDistribution['ePointElsewhere']['id'];
				$counts[$id] = ($counts[$id] ?? 0) + 1;
			} else if($eDistribution['cPoint']->notEmpty()) {
				$default++;
			}

		}

		if($counts === []) {
			return [];
		}

		$legend = [];

		if($default > 0) {
			$legend[] = ['point' => $ePointDefault, 'dates' => $default, 'elsewhere' => FALSE];
		}

		foreach($cPoint as $ePoint) {

			if(isset($counts[$ePoint['id']])) {
				$legend[] = ['point' => $ePoint, 'dates' => $counts[$ePoint['id']], 'elsewhere' => TRUE];
			}

		}

		return $legend;

	}

	/**
	 * Ce que l'écran dit de l'AMAP, compté une fois ici sur toutes ses dates : la phrase de tête et le
	 * choix entre le calendrier et le bloc d'appel se lisent dedans. Les dates viennent de la date de
	 * boutique, une distribution décalée comptant à son nouveau jour.
	 *
	 * `upcoming` et `last` ne retiennent que les distributions actives : ce sont elles que le bloc
	 * d'appel attend et date, et que la tête et le calendrier comptent. `upcomingAll` prend toutes les
	 * dates à venir, annulées comprises, celles que le calendrier montre, et `canceledUpcoming` les
	 * annulées d'entre elles, que la tête dit à part.
	 * `month` est le premier jour du mois en cours, d'où part le calendrier.
	 */
	public static function getSummary(\Collection $cDistribution): array {

		$today = \Clock::date();

		$dates = [];
		$datesUpcoming = [];
		$upcomingAll = 0;
		$canceledUpcoming = 0;

		foreach($cDistribution as $eDistribution) {

			$date = $eDistribution['shopDate']['deliveryDate'];

			if($date >= $today) {

				$upcomingAll++;

				if($eDistribution['status'] === Distribution::CANCELED) {
					$canceledUpcoming++;
				}

			}

			if($eDistribution['status'] !== Distribution::ACTIVE) {
				continue;
			}

			$dates[] = $date;

			if($date >= $today) {
				$datesUpcoming[] = $date;
			}

		}

		return [
			'today' => $today,
			'month' => substr($today, 0, 7).'-01',
			'count' => $cDistribution->count(),
			'active' => count($dates),
			'upcoming' => count($datesUpcoming),
			'upcomingAll' => $upcomingAll,
			'canceledUpcoming' => $canceledUpcoming,
			'last' => ($dates === []) ? NULL : max($dates)
		];

	}

	/**
	 * Les distributions que l'écran montre, dans l'ordre de la collection : celles du mois en cours et
	 * des suivants, toutes avec « Mois passés » (`$past`), toutes aussi quand aucune n'est à venir, le
	 * calendrier disant alors le passé seul (décidé le 2026-11-21).
	 */
	public static function getShown(\Collection $cDistribution, array $summary, bool $past): \Collection {

		if($past or $summary['upcomingAll'] === 0) {
			return $cDistribution;
		}

		return $cDistribution->find(fn(Distribution $eDistribution) => ($eDistribution['shopDate']['deliveryDate'] >= $summary['month']), clone: FALSE);

	}

	/** Si une distribution tombe avant le mois en cours, ce que « Mois passés » montrerait de plus. */
	public static function hasBeforeMonth(\Collection $cDistribution, array $summary): bool {

		return $cDistribution->find(fn(Distribution $eDistribution) => ($eDistribution['shopDate']['deliveryDate'] < $summary['month']), limit: 1)->notEmpty();

	}

	/**
	 * Pose `withYear` sur des distributions, quel que soit l'écran, la feuille ou l'e-mail qui les
	 * montre : une date porte son année quand elle ne tombe pas l'année en cours (décidé le
	 * 2026-11-21, une seule règle de l'année). Une distribution vide n'a pas de date et reste telle
	 * quelle.
	 */
	public static function fillWithYear(\Collection $cDistribution): void {

		$today = \Clock::date();

		foreach($cDistribution as $eDistribution) {

			if($eDistribution->notEmpty()) {
				$eDistribution['withYear'] = self::isOutsideYear($eDistribution['shopDate']['deliveryDate'], $today);
			}

		}

	}

	/** Si la date tombe une autre année que celle de `$reference`, le jour même le plus souvent. */
	public static function isOutsideYear(string $date, string $reference): bool {
		return (substr($date, 0, 4) !== substr($reference, 0, 4));
	}

	/**
	 * Les distributions qui restent à tenir, annulées comprises : la saison à venir se lit d'un bloc,
	 * et c'est la seule liste d'où l'on rétablit une date annulée avant qu'elle ne tombe dans un mois
	 * écoulé.
	 */
	public static function getUpcoming(\Collection $cDistribution, string $today): \Collection {

		return $cDistribution->find(fn(Distribution $eDistribution) => ($eDistribution['shopDate']['deliveryDate'] >= $today), clone: FALSE);

	}

	/**
	 * La distribution que l'écran ouvre : la prochaine à tenir. Une saison dont tout est passé ou annulé
	 * n'en ouvre aucune, et rend un élément vide.
	 */
	public static function calculateUnfolded(\Collection $cDistributionUpcoming): Distribution {

		return $cDistributionUpcoming->find(
			fn(Distribution $eDistribution) => ($eDistribution['status'] === Distribution::ACTIVE),
			limit: 1,
			clone: FALSE,
			default: new Distribution()
		);

	}

	/**
	 * Les distributions qui suivent celle que l'écran met en avant, toutes quand il n'en met aucune
	 * (sélection, saison dont tout est annulé).
	 */
	public static function getFollowing(\Collection $cDistributionUpcoming, Distribution $eDistributionUnfolded): \Collection {

		return $cDistributionUpcoming->find(fn(Distribution $eDistribution) => ($eDistribution->is($eDistributionUnfolded) === FALSE), clone: FALSE);

	}

	/**
	 * Les dates qui suivent la fiche, en onglets après elle sur l'écran des distributions
	 * (`DistributionUi::getComing()`), annulées comprises : une date annulée garde sa place et dit où
	 * vont ses paniers. Une annulée qui précède la fiche ne la suit pas. Au-delà, le calendrier les
	 * porte. Aucune sans fiche.
	 */
	public static function getComing(\Collection $cDistributionUpcoming, Distribution $eDistributionUnfolded): \Collection {

		$cDistributionComing = new \Collection();
		$after = FALSE;

		foreach($cDistributionUpcoming as $eDistribution) {

			if($after) {

				$cDistributionComing[$eDistribution['id']] = $eDistribution;

				if($cDistributionComing->count() === self::COMING) {
					break;
				}

			} else if($eDistribution->is($eDistributionUnfolded)) {
				$after = TRUE;
			}

		}

		return $cDistributionComing;

	}

	/**
	 * Le calendrier des dates qu'un producteur tient, de celles que le bureau lui a annulées et de
	 * celles où il a annulé sa livraison, à la suite (`getCalendar()`), sans les mois où l'AMAP n'a
	 * aucune distribution à venir (`$cDistributionUpcoming`, `getUpcomingByAmap()` annulées
	 * comprises) : les mois sans distribution entre deux périodes ne se lisent pas comme autant de
	 * trous. Un mois où l'AMAP distribue sans lui garde sa page, et une date annulée garde la sienne,
	 * seule dans son mois comprise (G11-05).
	 *
	 * Chaque date porte `skipped`, vrai sur celles de `$cDistributionSkipped` : la distribution y reste
	 * active, son statut ne dit donc pas que le producteur n'y livre pas. Celles de `$cDistributionPassed`
	 * (`DistributionHolderLib::getInContractByProducer()`, `getCanceledPassedByProducer()`) le tirent de l'état de leur
	 * livraison, et gardent leur mois.
	 *
	 * @return list<array{month: string, offset: int, days: array<int, Distribution>}>
	 */
	public static function getHeldMonths(\Collection $cDistributionHeld, \Collection $cDistributionCanceled, \Collection $cDistributionSkipped, \Collection $cDistributionUpcoming, \Collection $cDistributionPassed): array {

		foreach([$cDistributionHeld, $cDistributionCanceled] as $cDistributionKept) {
			foreach($cDistributionKept as $eDistribution) {
				$eDistribution['skipped'] = FALSE;
			}
		}

		foreach($cDistributionSkipped as $eDistribution) {
			$eDistribution['skipped'] = TRUE;
		}

		foreach($cDistributionPassed as $eDistribution) {
			$eDistribution['skipped'] = ($eDistribution['holderStatus'] !== DistributionHolder::ACTIVE);
		}

		// Les listes sont indexées par rang, d'où `mergeCollection()`, qui renumérote, et non
		// `appendCollection()`, qui garderait la première date tenue à la place de la première annulée.
		$cDistribution = new \Collection();
		$cDistribution->mergeCollection($cDistributionHeld);
		$cDistribution->mergeCollection($cDistributionCanceled);
		$cDistribution->mergeCollection($cDistributionSkipped);
		$cDistribution->mergeCollection($cDistributionPassed);
		$cDistribution->sort(['shopDate' => ['deliveryDate']]);

		$monthsAmap = [];

		foreach([$cDistributionUpcoming, $cDistributionPassed] as $cDistributionMonth) {
			foreach($cDistributionMonth as $eDistribution) {
				$monthsAmap[substr($eDistribution['shopDate']['deliveryDate'], 0, 7)] = TRUE;
			}
		}

		return array_values(array_filter(
			self::getCalendar($cDistribution),
			fn(array $sheet) => array_key_exists($sheet['month'], $monthsAmap)
		));

	}

	/**
	 * Le calendrier d'un producteur, préparé une fois pour son écran (`page/index.p.php`) et pour sa
	 * fiche vue du collectif (`page/producer.p.php`) : ses dates tenues (`$cDistributionHeld`), celles
	 * que le bureau lui a annulées, à leur place parmi les siennes (G11-05), celles où il a annulé sa
	 * livraison (`DistributionHolderLib::getSkippedUpcomingByProducer()`), et les mois où l'AMAP
	 * distribue (`getHeldMonths()`). Les distributions à venir de l'AMAP, annulées comprises, disent
	 * quels mois il garde ; les actives, celles qu'il peut choisir. Elles ne se tirent pas des siennes :
	 * il n'en tient qu'une partie le plus souvent, et la date de la boutique se relirait alors pour les
	 * deux listes, en double quand il les tient toutes.
	 *
	 * @return array{0: list<array{month: string, offset: int, days: array<int, Distribution>}>, 1: \Collection, 2: \Collection} les mois, les dates annulées par le bureau, les distributions qu'il peut choisir
	 */
	public static function getHeldMonthsByProducer(Producer $eProducer, \Collection $cDistributionHeld, \Collection $cDistributionPassed = new \Collection()): array {

		$cDistributionUpcoming = self::getUpcomingByAmap($eProducer['amap'], onlyActive: FALSE);
		$cDistributionDesignable = $cDistributionUpcoming->find(fn(Distribution $eDistribution) => $eDistribution['status'] === Distribution::ACTIVE);

		$cDistributionCanceled = DistributionHolderLib::getCanceledUpcomingByProducer($eProducer);
		self::fillWithYear($cDistributionCanceled);

		$cDistributionSkipped = DistributionHolderLib::getSkippedUpcomingByProducer($eProducer);
		self::fillWithYear($cDistributionSkipped);

		$months = self::getHeldMonths($cDistributionHeld, $cDistributionCanceled, $cDistributionSkipped, $cDistributionUpcoming, $cDistributionPassed);

		$eProducer['pointLegend'] = self::fillHeldPoints($eProducer, $months);

		return [$months, $cDistributionCanceled, $cDistributionDesignable];

	}

	/**
	 * Les distributions que l'AMAP a ajoutées depuis que le producteur a choisi les siennes : celles de
	 * `$cDistributionDesignable` après la dernière date où il a une ligne, quel qu'en soit l'état
	 * (`DistributionHolderLib::getLastDateByProducer()`, décidé le 2026-11-21), et après la dernière à
	 * laquelle il a répondu, même pour ne pas la livrer (`Producer.datesAnsweredAt`). Celles d'avant
	 * qu'il ne tient pas, il les a laissées. Vide quand il n'a jamais tenu de date : il a tout à
	 * choisir, ce que l'écran dit autrement.
	 *
	 * Le bureau qui coche une date pour lui a choisi celles d'avant (accepté le 2026-12-24) : avec un rythme
	 * d'une semaine sur deux, chaque date sautée se redemanderait.
	 */
	public static function getAdded(\Collection $cDistributionDesignable, Producer $eProducer): \Collection {

		$eProducer->expects(['datesAnsweredAt']);

		$last = DistributionHolderLib::getLastDateByProducer($eProducer);

		if($last === NULL) {
			return new \Collection();
		}

		$last = max($last, $eProducer['datesAnsweredAt']);

		return $cDistributionDesignable->find(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate'] > $last, clone: FALSE);

	}

	/**
	 * Les distributions sur des pages de calendrier, découpées par `\main\DesignUi::getCalendarMonths()` :
	 * chaque jour porte sa distribution, ou une distribution vide. Celle-ci est la même pour tous les
	 * jours sans date, donc un rendu de jour la lit et n'y écrit jamais.
	 *
	 * La collection arrive dans l'ordre du calendrier, comme toutes celles de `getByAmap()`.
	 *
	 * @return list<array{month: string, offset: int, days: array<int, Distribution>}>
	 */
	public static function getCalendar(\Collection $cDistribution): array {

		$distributions = [];

		foreach($cDistribution as $eDistribution) {
			$distributions[$eDistribution['shopDate']['deliveryDate']] = $eDistribution;
		}

		return \main\DesignUi::getCalendarMonths($distributions, new Distribution());

	}

	/**
	 * Les distributions annulées de cette collection : le groupe des dates à venir les compte sur les
	 * siennes.
	 */
	public static function countCanceled(\Collection $cDistribution): int {

		return self::getCanceled($cDistribution)->count();

	}

	/**
	 * Les distributions annulées de cette collection, dans son ordre. Le calendrier de la saison garde
	 * leur jour sans dire leur état : l'écran les nomme à part, sur les dates à venir.
	 */
	public static function getCanceled(\Collection $cDistribution): \Collection {

		return $cDistribution->find(fn(Distribution $eDistribution) => ($eDistribution['status'] === Distribution::CANCELED), clone: FALSE);

	}

	/**
	 * Les distributions de cette collection qui ont lieu sans l'un de leurs producteurs, qui y a annulé ou
	 * reporté sa livraison (`DistributionHolderLib::fillDistributions()`). Leur jour du calendrier reste
	 * plein : l'écran les nomme à part, comme les annulées.
	 */
	public static function getHolderOff(\Collection $cDistribution): \Collection {

		return $cDistribution->find(fn(Distribution $eDistribution) => (
			$eDistribution['status'] === Distribution::ACTIVE and
			$eDistribution['cDistributionHolderOff']->notEmpty()
		), clone: FALSE);

	}

	/**
	 * Pose sur chaque distribution si son jour n'est aucun de ceux que l'AMAP a réglés : l'écran le marque,
	 * et les jours réglés ne sont pas une colonne de la distribution. Sans jour réglé, rien ne s'écarte.
	 */
	public static function applyShifted(\Collection $cDistribution, array $weekdays): void {

		foreach($cDistribution as $eDistribution) {

			$eDistribution['isShifted'] = (
				$weekdays !== [] and
				in_array((int)date('N', strtotime($eDistribution['shopDate']['deliveryDate'])), $weekdays, TRUE) === FALSE
			);

		}

	}

	/** La dernière distribution posée par l'AMAP, NULL quand elle n'en a encore aucune. */
	public static function getLastDate(\structure\Structure $eStructure): ?string {

		return Distribution::model()
			->join(\shop\Date::model(), 'm1.shopDate = m2.id')
			->whereAmap($eStructure)
			->getValue(new \Sql('MAX(m2.deliveryDate)'));

	}

	/**
	 * Le début que propose « Poser les dates » (décidé le 2026-11-21) : le lendemain de la dernière
	 * distribution posée, jamais une date passée. `DateLib::prepareCollection()` refuse une période
	 * qui commence avant aujourd'hui.
	 */
	public static function getCollectionStart(?string $dateLast): string {

		$today = \Clock::date();

		if($dateLast === NULL) {
			return $today;
		}

		return max($today, new \DateTimeImmutable($dateLast)->modify('+1 day')->format('Y-m-d'));

	}

	/**
	 * La fin que propose « Poser les dates » pour une série qui part de `$periodStart` :
	 * `COLLECTION_WEEKS` semaines moins un jour. Quel que soit
	 * le jour de départ, la période compte exactement `COLLECTION_WEEKS` fois le jour de distribution.
	 */
	public static function getCollectionEnd(string $periodStart): string {

		return new \DateTimeImmutable($periodStart)->modify('+'.(self::COLLECTION_WEEKS * 7 - 1).' days')->format('Y-m-d');

	}

	/**
	 * La période que propose « Poser les dates » : à la suite de la dernière distribution posée (`$dateLast`,
	 * `getCollectionStart()`). Un jour que l'AMAP vient d'ajouter n'a encore aucune date à venir : la période va alors
	 * d'aujourd'hui à la dernière distribution, pour le poser à côté des jours déjà prévus. Une date se compte ici à
	 * son propre jour, déplacée ou non : un mardi avancé au vendredi ne pose pas les vendredis.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function getCollectionPeriod(\structure\Structure $eStructure, Configuration $eConfiguration, ?string $dateLast): array {

		$today = \Clock::date();
		$weekdays = $eConfiguration->getWeekdays();

		if($dateLast !== NULL and $dateLast > $today and count($weekdays) > 1) {

			$datesUpcoming = array_filter(self::getDeliveryDatesByAmap($eStructure), fn(string $date) => $date >= $today);
			$weekdaysPlanned = array_map(fn(string $date) => (int)date('N', strtotime($date)), $datesUpcoming);

			foreach(array_diff($weekdays, $weekdaysPlanned) as $weekday) {

				$dateFirst = new \DateTimeImmutable($today)->modify('+'.(($weekday - (int)date('N', strtotime($today)) + 7) % 7).' days')->format('Y-m-d');

				if($dateFirst <= $dateLast) {
					return [$today, min($dateLast, \shop\DateLib::getPeriodEndMax($today))];
				}

			}

		}

		$periodStart = self::getCollectionStart($dateLast);

		return [$periodStart, self::getCollectionEnd($periodStart)];

	}

	/**
	 * Les dates postées par « Modifier les dates », que le calendrier de la période propose toutes. Le
	 * POST est contournable : une date hors de ses bornes, un autre jour ou une semaine que le rythme
	 * n'ouvre pas est refusée, le bureau n'ayant pas pu la cocher. Ce qui s'écrit vient ensuite du
	 * calendrier et non du POST (`getUpdateCalendar()`).
	 */
	public static function checkCalendarDates(array $calendar, array $dates): void {

		foreach($dates as $date) {

			if(in_array($date, $calendar['dates'], TRUE) === FALSE) {
				Distribution::fail('collectionDates', wrapper: 'dates');
				return;
			}

		}

	}

	/**
	 * Un e-mail à chaque producteur actif de l'AMAP quand le bureau pose des dates et coche « Prévenir
	 * les producteurs » (décidé le 2026-11-21) : aucun ne tient d'office les dates neuves, chacun choisit
	 * ensuite les siennes. Au nom de l'AMAP, comme l'annonce d'un contrat publié
	 * (`ContractLib::sendPublished()`), et la réponse va au bureau. Rend le nombre de courriels remis à
	 * `SendLib`, seule mesure qu'un test peut lire : en dev, rien n'est délivré hors de
	 * `MailSetting::$devSendOnly`.
	 */
	public static function notifyCreated(\structure\Structure $eStructure, \Collection $cDistribution): int {

		$eStructure->expects(['name', 'legalEmail']);

		if($cDistribution->empty()) {
			return 0;
		}

		$dates = $cDistribution->getColumnCollection('shopDate')->getColumn('deliveryDate');

		$sent = 0;

		foreach(ProducerLib::getByAmap($eStructure) as $eProducer) {

			new \mail\SendLib()
				->setStructure($eStructure)
				->setFromName($eStructure['name'])
				->setTo($eProducer['producer']['legalEmail'])
				->setReplyTo($eStructure['legalEmail'])
				->setContent(...MailUi::getDistributionCreatedMail($eStructure, $eProducer, min($dates), max($dates)))
				->send();

			$sent++;

		}

		return $sent;

	}

	/**
	 * Le rythme sur lequel « Poser les dates » s'ouvre : celui des dates posées dans l'année qui finit à la
	 * dernière (`$dateLast`), lu sur leurs écarts comme le rythme d'un contrat (`ContractLib::getFrequency()`),
	 * chaque semaine quand il ne se lit pas. Il n'est pas enregistré (décidé le 2026-11-26) : une valeur
	 * gardée mentirait dès qu'une date est ajoutée ou annulée hors du rythme, quand les dates disent toujours
	 * le leur.
	 */
	public static function getCollectionFrequency(\structure\Structure $eStructure, Configuration $eConfiguration, ?string $dateLast): string {

		if($dateLast === NULL) {
			return Producer::W1;
		}

		$dateFirst = new \DateTimeImmutable($dateLast)->modify('-1 year +1 day')->format('Y-m-d');
		$dates = array_values(array_filter(self::getDeliveryDatesByAmap($eStructure), fn(string $date) => $date >= $dateFirst));

		return ContractLib::getFrequency($dates, $eConfiguration->getWeekdays()) ?? Producer::W1;

	}

	/**
	 * Le calendrier de la saison à poser : chaque jour de distribution de la période est une case
	 * (`getDaysCalendar()`), et le rythme choisi (`$frequency`, NULL pour « Aucun rythme ») coche les
	 * siennes. Ce sont les dates du rythme d'un producteur (`DistributionHolderLib::getRhythmDates()`),
	 * dont « chaque mois » est la première distribution de chaque mois, pour chaque jour de distribution : un
	 * seul calcul par rythme dans l'AMAP. Il se compte depuis la dernière date posée (`$dateLast`), dont une prolongation garde la
	 * cadence, et depuis la première date de la période à la première pose (`$dateLast` à NULL), où
	 * « chaque mois » compte les mois du calendrier à partir de celui de cette date.
	 *
	 * La semaine où part la période garde son jour de distribution quand elle tombe dans la cadence, même
	 * si la période part après le lundi : une période qui reprend après une pause commence aujourd'hui, et
	 * la cadence comptée depuis le lundi suivant sauterait sa première date. « Chaque mois » part du 1er
	 * du mois qui suit, comme `getRhythmStart()` le fait pour un producteur, pour que la première
	 * distribution d'un mois entamé ne compte pas pour le mois.
	 *
	 * Le geste du bureau survit au rythme comme dans « Choisir les dates » : une date du rythme qu'il a
	 * décochée le reste (`$datesUnchecked`), une date hors du rythme qu'il a cochée aussi (`$datesExtra`).
	 */
	public static function getCollectionCalendar(Configuration $eConfiguration, \shop\Shop $eShop, \Collection $cPoint, string $periodStart, string $periodEnd, ?string $frequency, ?string $dateLast, array $datesUnchecked = [], array $datesExtra = []): array {

		$calendar = self::getDaysCalendar($eConfiguration, $eShop, $cPoint, $periodStart, $periodEnd);
		$calendar['frequency'] = $frequency;

		if($frequency === NULL or $calendar['dates'] === []) {
			$rhythm = [];
		} else {

			if($dateLast === NULL) {
				$rhythmStart = DistributionHolderLib::getRhythmStart($frequency, $calendar['dates'][0], $calendar['dates'][0], after: FALSE);
			} else {
				$rhythmStart = DistributionHolderLib::getRhythmStart($frequency, $dateLast, $periodStart, after: ($frequency === Producer::M1));
			}

			$rhythm = DistributionHolderLib::getRhythmDates($frequency, $rhythmStart, $periodEnd, $calendar['dates'], $eConfiguration->getWeekdays());

		}

		$calendar['datesChecked'] = [];

		foreach($calendar['months'] as $month => $entries) {

			foreach($entries as $date => $entry) {

				$isUnchecked = in_array($date, $rhythm, TRUE) ?
					in_array($date, $datesUnchecked, TRUE) :
					(in_array($date, $datesExtra, TRUE) === FALSE);

				$calendar['months'][$month][$date]['isUnchecked'] = $isUnchecked;

				if($isUnchecked === FALSE and in_array($date, $calendar['datesOpen'], TRUE)) {
					$calendar['datesChecked'][] = $date;
				}

			}

		}

		return $calendar;

	}

	/**
	 * Chaque jour de distribution de la période, rendu par le socle boutique, sans rien de décoché : les
	 * cases de « Poser les dates » et de « Modifier les dates », que chacun coche ensuite à sa façon. Les
	 * dates déjà occupées et celles dont les commandes seraient déjà closes en sortent cochées à FALSE,
	 * c'est lui qui le sait.
	 *
	 * La fermeture est celle que « Poser les dates » écrira (`getCollectionOrderEnd()`, sur le seul point qu'une date
	 * neuve reçoit) : un jour coché d'après la fermeture saisie serait refusé par
	 * `DateLib::prepareCollection()`, et tout le jour de la semaine avec lui.
	 */
	private static function getDaysCalendar(Configuration $eConfiguration, \shop\Shop $eShop, \Collection $cPoint, string $periodStart, string $periodEnd): array {

		$weekdays = $eConfiguration->getWeekdays();

		return \shop\DateLib::getCalendarByShop(
			$eShop,
			$periodStart,
			$periodEnd,
			\series\Repeat::W1,
			$weekdays,
			($weekdays === []) ? [] : array_fill_keys($weekdays, self::getCollectionOrderEnd($eConfiguration, self::getCollectionPointsNew($eConfiguration, $cPoint)))
		);

	}

	/**
	 * Le calendrier de « Modifier les dates » sur une période : les jours du rythme encore libres, que
	 * rien ne coche d'office (décidé le 2026-11-16) et dont chaque case cochée pose une date, puis les
	 * distributions de l'AMAP sur la période (`$cDistribution`), à leurs jours. Une distribution à venir
	 * se décoche pour être annulée, une annulée à venir se coche pour être rétablie, une passée reste
	 * verrouillée : annulée depuis son propre menu, une date passée ne fait que déduire ses paniers, et
	 * c'est ainsi que le bureau acte une livraison qui n'a pas eu lieu, pas ici.
	 *
	 * L'état que la page a montré revient avec l'envoi (`$datesActive`, `$datesCanceled`) : une
	 * distribution annulée par quelqu'un d'autre depuis n'est pas rétablie sans qu'on l'ait cochée, et
	 * une distribution posée depuis n'est pas annulée, elle arrive cochée.
	 *
	 * Rend en plus ce que l'envoi change : les dates à poser (`datesAdd`), les distributions à rétablir
	 * (`datesRestore`) et celles à annuler (`datesCancel`). `datesChecked` compte les distributions que
	 * la période aura, passées comprises.
	 */
	public static function getUpdateCalendar(Configuration $eConfiguration, \shop\Shop $eShop, \Collection $cPoint, \Collection $cDistribution, string $periodStart, string $periodEnd, array $dates, array $datesActive, array $datesCanceled): array {

		// Un POST forgé peut porter un tableau à la place d'une date, que la comparaison convertirait.
		[$dates, $datesActive, $datesCanceled] = array_map(fn(array $values) => array_values(array_filter($values, is_string(...))), [$dates, $datesActive, $datesCanceled]);

		$calendar = self::getDaysCalendar($eConfiguration, $eShop, $cPoint, $periodStart, $periodEnd) + [
			'datesAdd' => [],
			'datesRestore' => [],
			'datesCancel' => []
		];

		if($calendar['isPeriodValid'] === FALSE or $calendar['days'] === []) {
			return $calendar;
		}

		$today = \Clock::date();
		$entries = [];

		foreach($calendar['months'] as $monthDates) {

			foreach($monthDates as $date => $entry) {

				if($entry['isOccupied'] or $date < $today) {
					continue;
				}

				$entry['isUnchecked'] = (
					in_array($date, $dates, TRUE) === FALSE or
					in_array($date, $datesActive, TRUE) or
					in_array($date, $datesCanceled, TRUE)
				);

				$entries[$date] = $entry;

			}

		}

		foreach($cDistribution as $eDistribution) {

			$date = $eDistribution['shopDate']['deliveryDate'];

			if($date < $periodStart or $date > $periodEnd) {
				continue;
			}

			$isCanceled = ($eDistribution['status'] === Distribution::CANCELED);
			$isEditable = (
				$eDistribution['shopDate']->isPast() === FALSE and
				($isCanceled ? $eDistribution->acceptRestore() : $eDistribution->acceptCancel())
			);

			if($isEditable === FALSE) {
				$isUnchecked = FALSE;
			} else if($isCanceled) {
				$isUnchecked = (in_array($date, $datesCanceled, TRUE) === FALSE or in_array($date, $dates, TRUE) === FALSE);
			} else {
				$isUnchecked = (in_array($date, $datesActive, TRUE) and in_array($date, $dates, TRUE) === FALSE);
			}

			$day = new \DateTimeImmutable($date);

			$entries[$date] = [
				'weekday' => (int)$day->format('N'),
				'day' => (int)$day->format('j'),
				'isOccupied' => TRUE,
				'isClosed' => FALSE,
				'isUnchecked' => $isUnchecked,
				'isEditable' => $isEditable,
				'isCanceled' => $isCanceled
			];

		}

		ksort($entries);

		$calendar['months'] = [];
		$calendar['dates'] = array_keys($entries);
		$calendar['datesOccupied'] = [];
		$calendar['datesOpen'] = [];
		$calendar['datesClosed'] = [];
		$calendar['datesChecked'] = [];

		foreach($entries as $date => $entry) {

			$calendar['months'][substr($date, 0, 7)][$date] = $entry;

			if($entry['isClosed']) {
				$calendar['datesClosed'][] = $date;
				continue;
			}

			if($entry['isOccupied'] === FALSE or $entry['isEditable']) {
				$calendar['datesOpen'][] = $date;
			}

			if($entry['isOccupied'] === FALSE) {

				if($entry['isUnchecked'] === FALSE) {
					$calendar['datesAdd'][] = $date;
					$calendar['datesChecked'][] = $date;
				}

			} else if($entry['isEditable'] === FALSE) {

				if($entry['isCanceled'] === FALSE) {
					$calendar['datesChecked'][] = $date;
				}

			} else if($entry['isCanceled']) {

				if($entry['isUnchecked'] === FALSE) {
					$calendar['datesRestore'][] = $date;
					$calendar['datesChecked'][] = $date;
				}

			} else if($entry['isUnchecked']) {
				$calendar['datesCancel'][] = $date;
			} else {
				$calendar['datesChecked'][] = $date;
			}

		}

		return $calendar;

	}

	/**
	 * Les catalogues qu'une distribution ouvre : ceux que les producteurs ont mis dans la boutique de
	 * l'AMAP en automatique, c'est-à-dire ce que `getForShop()` rend par `defaultCatalogs` et ce que
	 * l'écran d'une boutique coche d'avance sur une date neuve.
	 *
	 * La liste est vide tant qu'aucun producteur n'a ouvert de contrat, et la saison se pose quand même :
	 * les dates naissent alors sans catalogue, ce que `shop\Date::catalogs.source` accepte de la seule
	 * origine `amap`. Le calendrier se règle avant que les producteurs arrivent.
	 */
	public static function getCollectionCatalogs(\shop\Shop $eShop): array {

		$catalogs = [];

		\catalog\CatalogLib::getForShop($eShop, $eShop['type'], defaultCatalogs: $catalogs);

		return $catalogs;

	}

	/**
	 * Les `PLACE`, et eux seuls : une AMAP retire ses paniers quelque part, jamais à domicile ni en
	 * tournée. L'écran et `prepareCollection()` passent tous deux par ici, faute de quoi ce que l'un
	 * annonce et ce que l'autre écrit pourraient diverger.
	 */
	public static function getCollectionPoints(\structure\Structure $eStructure): \Collection {

		$ccPoint = \shop\PointLib::getByStructure($eStructure);

		return $ccPoint->offsetExists(\shop\Point::PLACE) ? $ccPoint[\shop\Point::PLACE] : new \Collection();

	}

	/**
	 * Les points qu'une date neuve reçoit : le seul point par défaut de l'AMAP
	 * (`ConfigurationLib::getPointDefault()`, décidé le 2026-11-20), que le bureau change ensuite date
	 * par date. En collection indexée par identifiant, la forme que la fermeture et `shop\Date.points`
	 * lisent. Vide sur une AMAP sans point actif.
	 */
	public static function getCollectionPointsNew(Configuration $eConfiguration, \Collection $cPoint): \Collection {

		$ePoint = ConfigurationLib::getPointDefault($eConfiguration, $cPoint);

		return $ePoint->empty() ? new \Collection() : new \Collection([$ePoint['id'] => $ePoint]);

	}

	/**
	 * Ce qui manque à l'AMAP pour poser une saison, dans l'ordre où cela se pose, ou `NULL` si rien ne
	 * manque. La liste vit ici et nulle part ailleurs : l'écran de la saison et la mise en route la
	 * lisent tous deux, et deux listes recomposées chacune de son côté finiraient par ne plus dire la
	 * même chose sur la même AMAP.
	 *
	 * Elle rend une constante et non un libellé, la traduction étant l'affaire de chaque UI : celle de
	 * l'écran de la saison nomme un geste à faire, celle de la mise en route un état de rangée.
	 *
	 * Le lieu passe devant le jour, l'ordre dans lequel un collectif se met en route. La fenêtre de
	 * commande n'y est pas : une AMAP la reçoit en naissant et le bureau ne peut pas la vider
	 * (`Configuration::ORDER_WINDOW_DEFAULT`), et les AMAP nées sans elle l'ont reçue par la reprise
	 * `2026-11-22-amap-fenetre-par-defaut`.
	 */
	public static function getCollectionMissing(\Collection $cPoint, Configuration $eConfiguration): ?string {

		if($cPoint->empty()) {
			return Distribution::MISSING_POINT;
		}

		if($eConfiguration->getWeekdays() === []) {
			return Distribution::MISSING_DAY;
		}

		return NULL;

	}

	/**
	 * Le nombre de distributions que l'AMAP a posées depuis toujours, annulées et passées comprises :
	 * les mots d'un écran sans date à venir changent selon que le collectif en a déjà eu.
	 */
	public static function countByAmap(\structure\Structure $eStructure): int {

		$eStructure->expects(['id']);

		return Distribution::model()
			->whereAmap($eStructure)
			->count();

	}


	/**
	 * La fermeture des commandes qu'une date neuve de la saison portera, dans la forme que le socle
	 * boutique attend : la configuration, ramenée au plus tôt des créneaux des points quand elle ferme
	 * le jour même après lui. La date naît sans créneau propre et avec ces seuls points
	 * (`getCollectionPointsNew()`, `createCollection()`) : c'est la borne de `Distribution::applySlotDeadline()`, dite en heure, parce
	 * que le socle compte la fenêtre en jours et en heure par jour de la semaine. Une fermeture la
	 * veille ou avant tombe toujours avant le créneau et reste ce qu'elle est.
	 *
	 * @return array{orderEndDays: ?int, orderEndHour: ?string}
	 */
	public static function getCollectionOrderEnd(Configuration $eConfiguration, \Collection $cPoint): array {

		$eConfiguration->expects(['orderEndDays', 'orderEndTime']);

		$hour = $eConfiguration['orderEndTime'];

		if($eConfiguration['orderEndDays'] === 0 and $hour !== NULL) {

			foreach($cPoint as $ePoint) {

				// Le schéma `time` admet HH:MM et HH:MM:SS : les heures se comparent sur leurs cinq premiers caractères.
				if(
					$ePoint->isActive() and
					$ePoint['slotStart'] !== NULL and
					substr($ePoint['slotStart'], 0, 5) < substr($hour, 0, 5)
				) {
					$hour = substr($ePoint['slotStart'], 0, 5);
				}

			}

		}

		return [
			'orderEndDays' => $eConfiguration['orderEndDays'],
			'orderEndHour' => $hour
		];

	}

	/**
	 * Traduit les réglages de l'AMAP et la période postée en l'`$input` que `DateLib::prepareCollection()`
	 * attend, lui qui porte tout le `build()` des dates. Les quatre bornes de la fenêtre et les points de
	 * retrait sont indexés par jour de la semaine, le socle acceptant une fenêtre par jour ; une AMAP
	 * n'en règle qu'un.
	 */
	public static function prepareCollection(Configuration $eConfiguration, \shop\Shop $eShop, \Collection $cPoint, array $input): array {

		$eConfiguration->expects(['orderStartDays', 'orderStartTime', 'orderEndDays', 'orderEndTime']);

		// Rien dans la signature ne dit si les deux termes ont déjà été pesés : elle les repèse pour son
		// compte.
		$missing = self::getCollectionMissing($cPoint, $eConfiguration);

		if($missing !== NULL) {

			Distribution::fail(match($missing) {
				Distribution::MISSING_POINT => 'seasonPoint',
				Distribution::MISSING_DAY => 'seasonDay'
			});

			return [];

		}

		$weekdays = $eConfiguration->getWeekdays();
		$cPointNew = self::getCollectionPointsNew($eConfiguration, $cPoint);
		$orderEnd = self::getCollectionOrderEnd($eConfiguration, $cPointNew);

		return [
			'periodStart' => $input['periodStart'] ?? NULL,
			'periodEnd' => $input['periodEnd'] ?? NULL,
			'days' => $weekdays,
			'dates' => $input['dates'] ?? NULL,
			'orderStartDays' => array_fill_keys($weekdays, $eConfiguration['orderStartDays']),
			'orderStartHour' => array_fill_keys($weekdays, $eConfiguration['orderStartTime']),
			'orderEndDays' => array_fill_keys($weekdays, $orderEnd['orderEndDays']),
			'orderEndHour' => array_fill_keys($weekdays, $orderEnd['orderEndHour']),
			'points' => array_fill_keys($weekdays, $cPointNew->getIds()),
			'catalogs' => self::getCollectionCatalogs($eShop)
		];

	}

	/**
	 * Pose des dates : les dates de boutique d'abord, une distribution par date ensuite. Rejouer le
	 * geste ne double rien, `DateLib::prepareCollection()` écartant les jours déjà occupés avant d'en
	 * construire aucun : refaire « Poser les dates » prolonge.
	 *
	 * Les permanences du collectif se reconduisent sur chaque date neuve (R-53). La liste se lit **une
	 * fois** et non par date, la fonctionnalité avec elle : une AMAP sans permanences, ou qui n'a rien
	 * déclaré, ne paie rien de ce que la recopie coûte.
	 *
	 * Rend les distributions nées, indexées par leur id, et elles seules : l'e-mail aux producteurs et
	 * le message de l'écran les comptent, et une relecture par période ramasserait aussi celles que la
	 * boutique avait déjà sur ces jours.
	 *
	 * Le geste prend le verrou de l'AMAP avant toute écriture (`lockAmap()`), comme l'annulation et le
	 * rétablissement, qui recomptent les échéances sur les mêmes distributions.
	 */
	public static function createCollection(\structure\Structure $eStructure, \Collection $cDate): \Collection {

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);

		$duties = $eConfiguration->hasFeature('duties') ? DutyLib::getTemplate($eConfiguration, DutyLib::getPoints($eStructure)) : [];

		$cDistribution = new \Collection();

		Distribution::model()->beginTransaction();

			self::lockAmap($eStructure);

			if($cDate->notEmpty()) {

				$eShop = $cDate->first()['shop'];

				\shop\ShopLib::lock($eShop);

				// Les jours occupés ont été écartés avant le verrou (`DateLib::prepareCollection()`) : un envoi
				// simultané a pu poser le même jour depuis, et rien en base n'interdit deux dates le même jour.
				$datesOccupied = \shop\DateLib::getOccupiedByShop($eShop, $cDate->getColumn('deliveryDate'));

				if($datesOccupied !== []) {
					$cDate = $cDate->find(fn(\shop\Date $eDate) => in_array($eDate['deliveryDate'], $datesOccupied, TRUE) === FALSE);
				}

			}

			// La boutique relit ses jours sous son propre verrou, et refuse la série entière si l'un d'eux a
			// été pris depuis le filtre ci-dessus par un geste qui ne prend pas l'AMAP : aucune date n'a
			// alors d'identifiant, et rien ne s'écrit de ce côté non plus.
			$fw = new \FailWatch();

			\shop\DateLib::createCollection($cDate, 'dates.occupiedDistribution');

			$fw->validate(onKo: fn(\FailWatch $fw) => Distribution::model()->rollBack());

			// Les points de chaque date, une requête pour la saison : un poste ne se pose qu'au point
			// d'une date qui le sert (`DutyLib::copyFromTemplate()`).
			if($duties !== []) {
				\shop\PointLib::applyToDates($cDate);
			}

			foreach($cDate as $eDate) {

				$eDistribution = new Distribution([
					'amap' => $eStructure,
					'shopDate' => $eDate,
					'status' => Distribution::ACTIVE,
					'slotStart' => NULL,
					'slotEnd' => NULL
				]);

				self::create($eDistribution);

				$cDistribution[$eDistribution['id']] = $eDistribution;

				if($duties !== []) {
					DutyLib::copyFromTemplate($eDistribution, $eDate['cPoint']->find(fn(\shop\Point $ePoint) => $ePoint->isActive()), $duties);
				}

			}

		Distribution::model()->commit();

		return $cDistribution;

	}

	/**
	 * Le lieu choisi dans le panneau d'une date, posé sur sa date de boutique : un seul point (décidé
	 * le 2026-11-20), et parmi les points de retrait actifs de l'AMAP (`getCollectionPoints()`), quand
	 * `shop\Date` admet tout point actif de la structure, livraison à domicile comprise. Il s'écrit
	 * avec le jour (`updateShopDate()`).
	 *
	 * Avant `updateDay()` : la fermeture des commandes qu'elle écrit se borne au créneau des points
	 * de la date (`Distribution::getSlotDeadline()`), donc à celui du point choisi.
	 */
	public static function preparePoint(Distribution $e, ?int $point): void {

		$e->expects(['amap', 'shopDate' => ['structure', 'points']]);

		$ePoint = self::getCollectionPoints($e['amap'])->find(fn(\shop\Point $ePoint) => $ePoint['id'] === $point, limit: 1, default: new \shop\Point());

		if($ePoint->empty()) {
			Distribution::fail('point.check');
			return;
		}

		$e['shopDate']->build(['points'], ['points' => [$ePoint['id']]], new \PropertyList('update'));

	}

	/**
	 * Le refus d'un jour que la boutique porte déjà : une distribution annulée garde son jour et n'y a plus lieu,
	 * et c'est la rétablir qui le rend.
	 */
	private static function getDayRefusal(\shop\Date $eDate): string {

		$canceled = Distribution::model()
			->whereShopDate('IN', new \shop\DateModel()
				->select('id')
				->whereShop($eDate['shop'])
				->whereDeliveryDate($eDate['deliveryDate'])
				->whereId('!=', $eDate)
				->getSql())
			->whereStatus(Distribution::CANCELED)
			->exists();

		return $canceled ? 'deliveryDate.freeCanceled' : 'deliveryDate.free';

	}

	/**
	 * Décaler une distribution. Le jour vit sur la date de boutique, et la fenêtre de commande le suit :
	 * `orderStartAt` et `orderEndAt` sont des `datetime` absolus, changer le jour sans les recalculer
	 * laisserait des commandes closes avant la date (Q2, tranchée le 2026-09-20). Le calcul
	 * est celui du socle, en jours de calendrier et non en secondes.
	 *
	 * La fermeture est bornée au créneau posté avec le jour (`getOrderEndWritten()`), et le panneau qui
	 * ne poste que le créneau la réécrit aussi (`prepareOrderEnd()`).
	 */
	public static function updateDay(Distribution $e, Configuration $eConfiguration, mixed $deliveryDate): void {

		$e->expects(['slotStart', 'shopDate' => ['shop', 'deliveryDate', 'orderStartAt', 'orderEndAt', 'points']]);
		$eConfiguration->expects(['orderStartDays', 'orderStartTime', 'orderEndDays', 'orderEndTime']);

		// Les ventes que le déplacement emporte (R1) ne se lisent que si le jour change : enregistrer
		// le seul créneau ou le seul lieu ne leur change pas de jour, et `updateShopDate()` ne fait
		// alors suivre que le lieu, ventes relues sous son verrou.
		$e['cSale'] = new \Collection();
		$e['cSaleBlocking'] = new \Collection();
		$e['deliveryDateBefore'] = NULL;
		$e['eDistributionBefore'] = new Distribution();

		$eDate = $e['shopDate'];

		self::fillPoints(new \Collection([$e]));

		if($deliveryDate === $eDate['deliveryDate']) {
			self::fillPickupBefore(new \Collection([$e]));

			if($e['eDistributionBefore']->notEmpty()) {
				self::fillNotifiedMoved(new \Collection([$e]));
			}

			self::prepareOrderEnd($e, $eConfiguration);
			return;
		}

		// La page refuse déjà le jour posté pour une date annulée, mais la règle tient au geste et non
		// à l'écran qui l'ouvre : elle se redemande où le jour s'écrit, comme
		// `lockForCancelCollection()` redemande `acceptCancel()`.
		if($e->acceptUpdateDay() === FALSE) {
			Distribution::fail('deliveryDate.canceled');
			return;
		}

		$deliveryDateBefore = $eDate['deliveryDate'];

		// Avant le `build()`, qui pose le nouveau jour sur la date : les contrats portent l'ancien.
		$cContract = ContractLib::getByDistribution($e);

		// Le jour se fait juger avant d'être employé : `DateLib::getWindowAt()` construit un
		// `DateTimeImmutable` sans garde, donc une valeur illisible y lève au lieu d'être refusée, et
		// `getOccupiedByShop()` interrogerait la base sur une chaîne quelconque. D'où deux `build()` de
		// suite, le second ne lisant que la valeur que le premier a posée sur l'élément.
		//
		// `shop\Date` lit `$l->for` dans un `match` sans défaut : une liste par défaut, qui le laisse à
		// NULL, y lève au lieu de refuser la valeur. La liste se nomme `distribution` : c'est le seul geste
		// qui déplace le jour d'une date distribuée, que `shop\Date::deliveryDate.distributed` refuse à tout autre.
		$l = new \PropertyList('distribution');

		$eDate->build(['deliveryDate'], ['deliveryDate' => $deliveryDate], $l);

		if($l->getInvalid() !== []) {
			return;
		}

		// L'unicité du jour sur une boutique ne peut pas être tenue par le schéma : `shop\Date` accepte
		// deux dates du même jour, et une distribution d'AMAP est ce qui l'interdit. La garde est donc ici.
		if(\shop\DateLib::getOccupiedByShop($eDate['shop'], [$eDate['deliveryDate']]) !== []) {
			Distribution::fail(self::getDayRefusal($eDate));
			return;
		}

		$cContractLeft = $cContract->find(fn(Contract $eContract) => (
			$eDate['deliveryDate'] < $eContract['startAt'] or
			$eDate['deliveryDate'] > $eContract['endAt']
		));

		if($cContractLeft->notEmpty()) {
			Distribution::fail('deliveryDate.contract', ['cContract' => $cContractLeft, 'deliveryDate' => $eDate['deliveryDate']]);
			return;
		}

		self::fillSalesAttached(new \Collection([$e['id'] => $e]));

		if($e->acceptSales() === FALSE) {
			Distribution::fail('deliveryDate.sales', ['cSale' => $e['cSaleBlocking']]);
			return;
		}

		$orderEndAt = self::getOrderEndWritten($e, $eConfiguration);

		$eDate->build(['orderStartAt', 'orderEndAt'], [
			'orderStartAt' => self::getOrderStartWritten($eConfiguration, \shop\DateLib::getWindowAt($eDate['deliveryDate'], $eConfiguration['orderStartDays'], $eConfiguration['orderStartTime']), $orderEndAt),
			'orderEndAt' => $orderEndAt
		], new \PropertyList('update'));

		self::fillNotifiedMoved(new \Collection([$e]), deliveryDateBefore: $deliveryDateBefore);
		self::fillPickupBefore(new \Collection([$e]));

		$e['deliveryDateBefore'] = $deliveryDateBefore;
		$e['movedFrom'] = self::getMovedFrom($e, $deliveryDateBefore);
		// L'instant du dernier déplacement, et non du premier : c'est après lui que le jour de la
		// distribution a changé pour qui avait déjà signé
		// (`SubscriptionDistributionLib::isAfterSignature()`). Il n'existe pas sans jour à rappeler.
		$e['movedAt'] = ($e['movedFrom'] === NULL) ? NULL : \Clock::datetime();

	}

	/**
	 * L'heure, en HH:MM, où ferment les commandes d'un contrat à délai sur ces distributions, celle que
	 * sa fiche annonce : l'heure que chaque date porte (`Distribution::getOrderEndTime()`), celle que
	 * `Contract::getOrderDeadline()` applique. La plus tôt quand elles diffèrent, un créneau changé sur
	 * une date à 0 jour lui donnant une autre heure : l'heure annoncée ne tombe alors jamais après la
	 * vraie. Seules comptent les dates dont la fermeture n'est pas passée, celles que les gestes de
	 * l'AMAP tiennent à jour (`Distribution::isOrderEndPassed()`) : une date fermée garde l'heure d'une
	 * configuration d'avant jusqu'à sa distribution. Toutes quand aucune n'est plus ouverte, et sans
	 * date c'est l'heure de la configuration, celle que l'AMAP écrira (`getOrderEndWritten()`).
	 * Ce « jamais » ne vaut que pour un contrat qui ne ferme pas plus tard que son AMAP : un contrat qui
	 * ferme plus tard (`orderDelay` plus court que `orderEndDays`) applique encore à une date que l'AMAP
	 * a fermée l'heure qu'elle porte, et quand cette heure est périmée, sa fiche peut annoncer une heure
	 * plus tardive que la vraie.
	 */
	public static function getOrderEndTime(\Collection $cDistribution, Configuration $eConfiguration): string {

		$cDistributionOpen = $cDistribution->find(fn(Distribution $eDistribution) => $eDistribution->isOrderEndPassed() === FALSE);

		if($cDistributionOpen->notEmpty()) {
			$cDistribution = $cDistributionOpen;
		}

		if($cDistribution->empty()) {
			return $eConfiguration->getOrderEndTime();
		}

		$times = [];

		foreach($cDistribution as $eDistribution) {
			$times[] = $eDistribution->getOrderEndTime();
		}

		return substr(min($times), 0, 5);

	}

	/**
	 * La fermeture des commandes que l'AMAP écrit sur la date de boutique : celle de la configuration,
	 * ramenée au début de la distribution (`Distribution::applySlotDeadline()`). La boutique ne lit que
	 * la colonne (`shop\Date::acceptOrder()`), et c'est ici que la borne de la grille lui parvient.
	 *
	 * ⚠️ Elle ne parvient que par les gestes de l'AMAP : « Poser les dates » (`getCollectionOrderEnd()`), le jour et
	 * le créneau d'une date, le créneau de plusieurs dates. Un créneau de point changé depuis les écrans
	 * de la boutique (`/shop/point:manage`), un point retiré d'une date ou une fenêtre de date saisie
	 * là-bas laissent la colonne où elle est : avancé, le créneau laisse la boutique ouverte jusqu'à
	 * l'ancien ; reculé, il laisse tout fermé à l'ancien, les écrans de l'AMAP prenant le plus tôt des
	 * deux (`Distribution::getOrderEndAt()`).
	 *
	 * La fenêtre se relit dans la configuration du moment, comme le déplacement l'a toujours fait : un
	 * créneau repoussé rouvre jusqu'à la fermeture saisie, et une date née sous une autre configuration
	 * prend celle d'aujourd'hui.
	 */
	private static function getOrderEndWritten(Distribution $e, Configuration $eConfiguration): ?string {

		$e->expects(['shopDate' => ['deliveryDate']]);

		return $e->applySlotDeadline(\shop\DateLib::getWindowAt($e['shopDate']['deliveryDate'], $eConfiguration['orderEndDays'], $eConfiguration['orderEndTime']));

	}

	/**
	 * L'ouverture que l'AMAP écrit sur la date de boutique avec sa fermeture. Boutique en ligne
	 * éteinte, elle n'ouvre rien et ne se montre pas (`Distribution::slotStart.beforeOrderStart` ne
	 * joue pas), mais la date refuse une fermeture qui ne la suit pas (`shop\Date::orderEndAt.consistency`) :
	 * quand la fermeture la rejoint, elle recule d'un jour derrière elle, à son heure, comme celle de
	 * la configuration (`ConfigurationLib::prepareOrderStart()`). La date reste ainsi juste au
	 * rallumage de la boutique.
	 */
	private static function getOrderStartWritten(Configuration $eConfiguration, ?string $orderStartAt, ?string $orderEndAt): ?string {

		if(
			$eConfiguration->hasShop() or
			$orderStartAt === NULL or
			$orderEndAt === NULL or
			$orderEndAt > $orderStartAt
		) {
			return $orderStartAt;
		}

		return new \DateTimeImmutable($orderEndAt)->modify('-1 day')->format('Y-m-d').' '.substr($orderStartAt, 11);

	}

	/**
	 * Pose sur la date la fermeture d'un créneau changé sans changer le jour (`getOrderEndWritten()`).
	 * Une fermeture déjà passée ne se réécrit pas : un créneau reculé rouvrirait la boutique sur une
	 * date dont les commandes sont closes.
	 *
	 * ⚠️ La garde lit la colonne, pas la fermeture que les écrans de l'AMAP annoncent
	 * (`Distribution::getOrderEndAt()`). Sur une date écrite avant que l'AMAP ne borne la colonne au
	 * créneau (23:00 pour un point à 17:30), un créneau reculé à 18:30 après 17:30 rouvre la boutique
	 * jusqu'à 18:30. La garde se relit à l'écriture (`lockForOrderEnd()`).
	 *
	 * Sans fenêtre dans la configuration ni créneau connu, aucune fermeture ne se calcule : la colonne
	 * garde la sienne. Une valeur nulle serait refusée sur une date qui a un jour
	 * (`Date::orderEndAt.required`), une fois par date, pour un geste qui ne parle que du créneau.
	 *
	 * Une liste `update` et non par défaut : `shop\Date` lit `$l->for` dans un `match` sans défaut.
	 */
	private static function prepareOrderEnd(Distribution $e, Configuration $eConfiguration): void {

		if($e->isOrderEndPassed()) {
			return;
		}

		$eDate = $e['shopDate'];

		$orderEndAt = self::getOrderEndWritten($e, $eConfiguration);

		if($orderEndAt === NULL) {
			return;
		}

		// Posée sans `build()` : dérivée d'une ouverture déjà écrite et d'une fermeture que la date
		// construit juste après, contre elle.
		$eDate['orderStartAt'] = self::getOrderStartWritten($eConfiguration, $eDate['orderStartAt'], $orderEndAt);

		$eDate->build(['orderEndAt'], [
			'orderEndAt' => $orderEndAt
		], new \PropertyList('update'));

	}

	/**
	 * La garde de `prepareOrderEnd()`, relue sous verrou dans la transaction qui écrit : elle a lu la
	 * colonne avant la transaction, et l'heure a pu dépasser la fermeture depuis. Une fermeture passée
	 * reprend sa valeur sur la date, que l'écriture qui suit ne change donc pas.
	 *
	 * Toujours après la distribution, que `updateShopDate()` verrouille avant sa date et que
	 * `updateSlotCollection()` écrit avant les siennes : deux gestes qui prennent les deux tables dans
	 * des ordres contraires s'attendent l'un l'autre. Une requête pour toutes les dates : InnoDB pose
	 * les verrous dans l'ordre de la clé, et deux sélections croisées ne s'attendent pas non plus.
	 */
	private static function lockForOrderEnd(\Collection $cDate): void {

		$cDateLocked = \shop\Date::model()
			->select(['id', 'orderEndAt'])
			->whereId('IN', $cDate->getIds())
			->option('for-update')
			->getCollection();

		foreach($cDateLocked as $eDateLocked) {

			if(
				$eDateLocked['orderEndAt'] !== NULL and
				$eDateLocked['orderEndAt'] < \Clock::datetime()
			) {
				$cDate[$eDateLocked['id']]['orderEndAt'] = $eDateLocked['orderEndAt'];
			}

		}

	}

	/**
	 * Le jour qu'une distribution déplacée garde en mémoire (`movedFrom`), que la fiche de l'adhérent et
	 * l'onglet Distributions du producteur rappellent à côté du nouveau (G10-12).
	 *
	 * C'est le premier jour quitté alors que des paniers engagés ou des commandes de la boutique y étaient
	 * servis, ou qu'une personne y était de permanence (`fillNotifiedMoved()`) : un jour que personne n'a lu
	 * comme le sien n'a rien à rappeler, et deux déplacements de suite rappellent le jour annoncé aux
	 * adhérents, pas l'étape. Revenue à ce jour, la distribution n'est plus déplacée.
	 */
	private static function getMovedFrom(Distribution $e, string $deliveryDateBefore): ?string {

		$e->expects(['movedFrom', 'shopDate' => ['deliveryDate']]);

		$movedFrom = $e['movedFrom'];

		if($movedFrom === NULL and $e->hasNotified()) {
			$movedFrom = $deliveryDateBefore;
		}

		return ($movedFrom === $e['shopDate']['deliveryDate']) ? NULL : $movedFrom;

	}

	/**
	 * Chaque distribution avec le lieu et le créneau qu'elle a en base (`eDistributionBefore`), quand
	 * elle porte déjà ceux du panneau. Vide si l'enregistrement ne change ni l'un ni l'autre : le
	 * créneau du point recopié sur la distribution n'est pas un changement. Vide aussi pour une
	 * distribution annulée, où plus personne n'est attendu (`Distribution::acceptUpdateDay()`).
	 */
	private static function fillPickupBefore(\Collection $c): void {

		$cDistributionBefore = Distribution::model()
			->select([
				'id', 'slotStart', 'slotEnd',
				'shopDate' => ['points']
			])
			->whereId('IN', $c)
			->getCollection(NULL, NULL, 'id');

		self::fillPoints($cDistributionBefore);

		foreach($c as $e) {

			$eDistributionBefore = $cDistributionBefore[$e['id']];
			$changed = (
				$e->acceptUpdateDay() and
				($e->hasPointChanged($eDistributionBefore) or $e->hasSlotChanged($eDistributionBefore) or $e->getPointMoved($eDistributionBefore)->notEmpty())
			);

			$e['eDistributionBefore'] = $changed ? $eDistributionBefore : new Distribution();

		}

	}

	/**
	 * Le jour que l'e-mail d'un déplacement nomme comme quitté : celui que la fiche rappelle
	 * (`getMovedFrom()`), le dernier annoncé aux adhérents. Après un premier déplacement dont personne
	 * n'a été prévenu, l'étape quittée est un jour qu'ils n'ont jamais lu. Revenue au jour annoncé, la
	 * date n'en rappelle plus, et il ne reste que l'étape à nommer. Se lit après `updateDay()`.
	 */
	public static function getDeliveryDateAnnounced(Distribution $e): string {

		$e->expects(['movedFrom', 'deliveryDateBefore']);

		return $e['movedFrom'] ?? $e['deliveryDateBefore'];

	}

	/**
	 * Les e-mails d'un déplacement quand le bureau choisit de prévenir (G10-12), au nom du collectif :
	 * un à chaque adhérent servi ce jour-là et un à chaque producteur qui les livre, ceux que
	 * `updateDay()` a lus avant l'écriture. Rien ne part quand le jour n'a pas changé. Rend le nombre
	 * d'e-mails remis à `SendLib`.
	 */
	public static function notifyMoved(Distribution $e): int {

		$e->expects(['amap', 'deliveryDateBefore', 'eDistributionBefore']);

		if($e['deliveryDateBefore'] === NULL and $e['eDistributionBefore']->empty()) {
			return 0;
		}

		$eStructureAmap = \structure\StructureLib::getById($e['amap']);

		return self::sendMoved($eStructureAmap, self::getMovedMails($eStructureAmap, $e));

	}

	/**
	 * Le nouveau créneau de plusieurs distributions, quand le bureau choisit de prévenir : un seul
	 * e-mail par personne, pour toutes celles qui la concernent. Se lit après
	 * `prepareSlotCollection()` ou `preparePointSlot()`, et rend le nombre d'e-mails remis à `SendLib`.
	 */
	public static function notifySlotCollection(\Collection $c): int {

		if($c->empty()) {
			return 0;
		}

		$eStructureAmap = \structure\StructureLib::getById($c->first()['amap']);

		return self::sendMoved($eStructureAmap, self::getSlotCollectionMails($eStructureAmap, $c));

	}

	private static function sendMoved(\structure\Structure $eStructureAmap, array $mails): int {

		foreach($mails as [$to, $eCustomer, $content]) {

			new \mail\SendLib()
				->setStructure($eStructureAmap)
				->setCustomer($eCustomer)
				->setFromName($eStructureAmap['name'])
				->setTo($to)
				->setReplyTo($eStructureAmap['legalEmail'])
				->setContent(...$content)
				->send();

		}

		return count($mails);

	}

	/**
	 * Ce que `notifyMoved()` remet à `SendLib` : par e-mail, son adresse, l'adhérent à qui il se
	 * rattache, vide pour un producteur, et son contenu. Tous nomment le jour annoncé
	 * (`getDeliveryDateAnnounced()`) et non l'étape. À part de l'envoi, que `SendLib::send()` ne laisse
	 * pas lire en dev : c'est ici que se prouve le jour que l'e-mail nomme.
	 *
	 * Le retour au jour prévu au départ ne nomme que ce jour (arbitrage du 14/10) : rien ne dit
	 * si l'étape quittée avait été annoncée, et le jour retrouvé est le seul que chacun a lu. Il se
	 * reconnaît à la date qui n'a plus de jour à rappeler : tout autre déplacement qui prévient
	 * quelqu'un en garde un (`getMovedFrom()`).
	 *
	 * @return array<int, array{string, \selling\Customer, array}>
	 */
	public static function getMovedMails(\structure\Structure $eStructureAmap, Distribution $e): array {

		$e->expects(['movedFrom', 'deliveryDateBefore', 'eDistributionBefore', 'cCustomerNotified', 'cCustomerOrderNotified', 'cProducerNotified', 'subscriptionDistributionsNotified', 'subscriptionDistributionsProducer', 'ordersNotified', 'dutiesNotified']);

		$deliveryDateAnnounced = ($e['deliveryDateBefore'] === NULL) ? NULL : self::getDeliveryDateAnnounced($e);
		$returned = ($e['movedFrom'] === NULL);

		self::fillWithYear(new \Collection([$e]));

		$mails = [];

		foreach($e['cCustomerNotified'] as $eCustomer) {
			$mails[] = [$eCustomer['email'], $eCustomer, MailUi::getDistributionMovedMail($eStructureAmap, $e, $deliveryDateAnnounced, $eCustomer, $returned, basket: array_key_exists($eCustomer['id'], $e['subscriptionDistributionsNotified']), orders: $e['ordersNotified'][$eCustomer['id']] ?? 0, duties: $e['dutiesNotified'][$eCustomer['id']] ?? 0, eDistributionBefore: $e['eDistributionBefore'])];
		}

		foreach($e['cCustomerOrderNotified'] as $eCustomer) {
			$mails[] = [$eCustomer['email'], $eCustomer, MailUi::getDistributionMovedMail($eStructureAmap, $e, $deliveryDateAnnounced, $eCustomer, $returned, basket: FALSE, orders: $e['ordersNotified'][$eCustomer['id']], eDistributionBefore: $e['eDistributionBefore'])];
		}

		foreach($e['cProducerNotified'] as $eProducer) {
			$mails[] = [$eProducer['producer']['legalEmail'], new \selling\Customer(), MailUi::getDistributionMovedProducerMail($eStructureAmap, $eProducer, $e, $deliveryDateAnnounced, $returned, basket: $e['subscriptionDistributionsProducer'][$eProducer['id']] !== [], eDistributionBefore: $e['eDistributionBefore'])];
		}

		return $mails;

	}

	/**
	 * Ce que `notifySlotCollection()` remet à `SendLib`, sous la forme de `getMovedMails()` : chaque
	 * personne y est une fois, avec les seules distributions dont le créneau change et où elle est attendue
	 * pour un panier, une commande ou une permanence, dans l'ordre des jours.
	 *
	 * Une commande de la boutique passée sous une autre fiche rejoint l'adhérent qui a la même adresse,
	 * comme pour une seule distribution (`setOrdersNotified()`).
	 *
	 * @return array<int, array{string, \selling\Customer, array}>
	 */
	public static function getSlotCollectionMails(\structure\Structure $eStructureAmap, \Collection $c): array {

		$cDistribution = $c->find(fn(Distribution $e) => $e['eDistributionBefore']->notEmpty());
		$cDistribution->sort(fn(Distribution $e1, Distribution $e2) => [$e1['shopDate']['deliveryDate'], $e1['id']] <=> [$e2['shopDate']['deliveryDate'], $e2['id']]);

		self::fillWithYear($cDistribution);

		$cCustomer = new \Collection();
		$customers = [];

		foreach($cDistribution as $e) {

			foreach($e['cCustomerNotified'] as $eCustomer) {
				$cCustomer[$eCustomer['id']] = $eCustomer;
				$customers[mb_strtolower($eCustomer['email'])] ??= $eCustomer['id'];
			}

		}

		$cCustomerOrder = new \Collection();
		$cProducer = new \Collection();
		$ccDistributionCustomer = [];
		$ccDistributionProducer = [];
		$orders = [];
		$duties = [];
		$basketsCustomer = [];
		$baskets = [];

		foreach($cDistribution as $e) {

			foreach($e['cCustomerNotified'] as $eCustomer) {

				$customerId = $eCustomer['id'];

				$ccDistributionCustomer[$customerId] ??= new \Collection();
				$ccDistributionCustomer[$customerId]->append($e);
				$orders[$customerId] = ($orders[$customerId] ?? 0) + ($e['ordersNotified'][$customerId] ?? 0);
				$duties[$customerId] = ($duties[$customerId] ?? 0) + ($e['dutiesNotified'][$customerId] ?? 0);
				$basketsCustomer[$customerId] = (($basketsCustomer[$customerId] ?? FALSE) or array_key_exists($customerId, $e['subscriptionDistributionsNotified']));

			}

			foreach($e['cCustomerOrderNotified'] as $eCustomer) {

				$customerId = $customers[mb_strtolower($eCustomer['email'])] ??= $eCustomer['id'];

				// De deux fiches de même adresse, la première reçoit l'e-mail des deux, comme dans `setOrders()`
				if($cCustomer->offsetExists($customerId) === FALSE) {
					$cCustomerOrder[$customerId] ??= $eCustomer;
				}

				$ccDistributionCustomer[$customerId] ??= new \Collection();
				$ccDistributionCustomer[$customerId]->append($e);
				$orders[$customerId] = ($orders[$customerId] ?? 0) + $e['ordersNotified'][$eCustomer['id']];

			}

			foreach($e['cProducerNotified'] as $eProducer) {

				$producerId = $eProducer['id'];

				$cProducer[$producerId] = $eProducer;
				$ccDistributionProducer[$producerId] ??= new \Collection();
				$ccDistributionProducer[$producerId]->append($e);
				$baskets[$producerId] = (($baskets[$producerId] ?? FALSE) or $e['subscriptionDistributionsProducer'][$producerId] !== []);

			}

		}

		$mails = [];

		foreach($cCustomer as $eCustomer) {
			$mails[] = [$eCustomer['email'], $eCustomer, MailUi::getSlotCollectionMail($eStructureAmap, $ccDistributionCustomer[$eCustomer['id']], $eCustomer, basket: $basketsCustomer[$eCustomer['id']], orders: $orders[$eCustomer['id']], duties: $duties[$eCustomer['id']])];
		}

		foreach($cCustomerOrder as $eCustomer) {
			$mails[] = [$eCustomer['email'], $eCustomer, MailUi::getSlotCollectionMail($eStructureAmap, $ccDistributionCustomer[$eCustomer['id']], $eCustomer, basket: FALSE, orders: $orders[$eCustomer['id']])];
		}

		foreach($cProducer as $eProducer) {
			$mails[] = [$eProducer['producer']['legalEmail'], new \selling\Customer(), MailUi::getSlotCollectionProducerMail($eStructureAmap, $eProducer, $ccDistributionProducer[$eProducer['id']], basket: $baskets[$eProducer['id']])];
		}

		return $mails;

	}

	/**
	 * Écrit le décalage construit par `updateDay()`, et les ventes de la date le suivent. Séparé, pour
	 * que le `$fw` tranche entre les deux. Le jour quitté (`movedFrom`) et l'instant du déplacement
	 * (`movedAt`) s'écrivent avec le nouveau, dans la même transaction : l'un sans l'autre rappellerait
	 * un jour qui n'a pas été quitté.
	 *
	 * R1 (décision du 02/10) : la vente garde sa date de boutique et seul `deliveredAt` change, que
	 * `\selling\SaleLib::update()` recopie sur ses lignes (`selling/lib/Sale.l.php:1807`). Jamais
	 * `shopDate` dans la liste : il rappellerait `OfferLib::associateItems()`, qui réassocie le
	 * catalogue et l'offre de chaque ligne.
	 *
	 * Les ventes suivent aussi le lieu de la date (décidé le 2026-11-21,
	 * `SaleLib::updateShopPointByDistribution()`), dans la même transaction que les points qu'elle
	 * écrit : jour ou lieu, une vente ne reste pas à ce que la date a quitté.
	 *
	 * R11, comme `cancelCollection()` : le droit est celui de la distribution, aucun `canWrite()` de
	 * `selling\Sale` n'est consulté.
	 *
	 * L'état se relit sous le verrou de la date, première lecture de la transaction : `updateDay()`
	 * l'a jugé hors transaction, et une annulation validée entre son jugement et cette écriture
	 * ferait déplacer une date annulée, puis annoncer un jour à des adhérents dont le panier vient
	 * d'être déduit. C'est le verrou que `lockForCancelCollection()` prend sur la même ligne : des
	 * deux gestes, le second lit ce que le premier a écrit. Le refus lève, pour qu'aucun appelant ne
	 * prévienne derrière lui.
	 *
	 * L'AMAP se verrouille avant la date (`lockAmap()`), et le jour libre et les ventes que la date
	 * emporte se rejugent dessous : `updateDay()` les a lus hors transaction, et rien en base
	 * n'interdit deux dates le même jour sur la boutique. Un déplacement vers le même jour, ou la pose
	 * de ce jour (`createCollection()`, qui relit les jours occupés sous le même verrou), trouve alors
	 * le jour pris. Les ventes se relisent ensuite sous le verrou de la date et le leur : une vente
	 * livrée ou facturée depuis la lecture arrête le déplacement, et aucune ne passe au statut livré
	 * pendant que la boucle réécrit leur jour.
	 *
	 * Le créneau posté avec le jour (`getPropertiesUpdate()`) s'écrit avec lui, après la relecture :
	 * un déplacement refusé n'enregistre rien de ce que le panneau a posté. Une distribution
	 * supprimée depuis sa lecture se refuse de même.
	 */
	public static function updateShopDate(Distribution $e): void {

		$e->expects(['amap', 'cSale', 'movedFrom', 'movedAt', 'deliveryDateBefore', ...self::getPropertiesUpdate()]);

		\shop\Date::model()->beginTransaction();

			self::lockAmap($e['amap']);

			if($e['deliveryDateBefore'] !== NULL) {
				\shop\ShopLib::lock($e['shopDate']['shop']);
			}

			$eDistributionLocked = Distribution::model()
				->select(['status'])
				->whereId($e)
				->getForUpdate();

			if($eDistributionLocked->empty()) {
				\shop\Date::model()->commit();
				throw new \FailAction('amap\Distribution::move.deleted');
			}

			if($eDistributionLocked->acceptUpdateDay() === FALSE) {
				\shop\Date::model()->commit();
				throw new \FailAction('amap\Distribution::deliveryDate.canceled');
			}

			if($e['deliveryDateBefore'] !== NULL) {

				$occupied = \shop\Date::model()
					->whereShop($e['shopDate']['shop'])
					->whereDeliveryDate($e['shopDate']['deliveryDate'])
					->whereId('!=', $e['shopDate'])
					->exists();

				if($occupied) {
					$refusal = self::getDayRefusal($e['shopDate']);
					\shop\Date::model()->commit();
					throw new \FailAction('amap\Distribution::'.$refusal);
				}

				// La date puis ses ventes, verrouillées dans l'ordre de `updateShopPointByDistribution()` :
				// l'instantané de la transaction est figé, et une vente livrée ou facturée depuis n'y paraît
				// pas, quand la boucle plus bas réécrit le jour de chaque vente lue.
				\shop\Date::model()
					->select('id')
					->whereId($e['shopDate'])
					->getForUpdate();

				self::fillSalesAttached(new \Collection([$e['id'] => $e]), lock: TRUE);

				if($e->acceptSales() === FALSE) {
					\shop\Date::model()->commit();
					throw new \FailAction('amap\Distribution::deliveryDate.sales', ['cSale' => $e['cSaleBlocking']]);
				}

			}

			// Une date déplacée recalcule sa fenêtre sans la garde : son nouveau jour rouvre les commandes.
			if($e['deliveryDateBefore'] === NULL) {
				self::lockForOrderEnd(new \Collection([$e['shopDate']['id'] => $e['shopDate']]));
			}

			\shop\DateLib::update($e['shopDate'], ['deliveryDate', 'orderStartAt', 'orderEndAt', 'points']);

			self::update($e, [...self::getPropertiesUpdate(), 'movedFrom', 'movedAt']);

			foreach($e['cSale'] as $eSale) {
				$eSale['deliveredAt'] = $e['shopDate']['deliveryDate'];
				\selling\SaleLib::update($eSale, ['deliveredAt']);
			}

			SaleLib::updateShopPointByDistribution($e);

		\shop\Date::model()->commit();

	}

	/**
	 * Le créneau propre que toutes ces dates partagent, début et fin, deux `NULL` quand aucune n'a le sien, et `NULL`
	 * quand elles diffèrent : le panneau d'une sélection s'ouvre dessus.
	 */
	public static function getSlotShared(\Collection $c): ?array {

		$c->expects(['slotStart', 'slotEnd']);

		$slots = [];

		foreach($c as $e) {
			$slots[$e['slotStart'].' '.$e['slotEnd']] = [$e['slotStart'], $e['slotEnd']];
		}

		return (count($slots) === 1) ? array_first($slots) : NULL;

	}

	/**
	 * Le créneau posté vaut pour toute la sélection, et chaque date le construit : il se juge contre
	 * l'ouverture des commandes de chacune (`Distribution::slotStart.beforeOrderStart`). La boucle
	 * s'arrête au premier refus, `Fail::log()` ne dédoublonnant pas : un créneau incomplet le serait
	 * N fois, et la première date ouverte trop tard est la seule que le message nomme.
	 *
	 * La fermeture de chaque date suit son nouveau créneau (`prepareOrderEnd()`). La configuration se
	 * lit une fois par AMAP et les points de toutes les dates en une requête.
	 *
	 * Ceux qu'un e-mail peut prévenir (`notifySlotCollection()`) se lisent sur les seules distributions
	 * dont le créneau change (`eDistributionBefore`).
	 *
	 * Un créneau vide rend à chaque date celui de son point de retrait. Il se refuse quand les dates n'ont pas toutes le
	 * même : le panneau s'est alors ouvert vide sans montrer ce que l'enregistrement effacerait.
	 */
	public static function prepareSlotCollection(\Collection $c, array $input): void {

		if(
			($input['slotStart'] ?? '') === '' and
			($input['slotEnd'] ?? '') === '' and
			self::getSlotShared($c) === NULL
		) {
			Distribution::fail('slotStart.several');
			return;
		}

		foreach($c as $e) {

			$l = new \PropertyList('update');

			$e->build(self::getPropertiesUpdate(), $input, $l);

			if($l->getInvalid() !== []) {
				return;
			}

		}

		self::fillPoints($c);
		self::fillPickupBefore($c);

		self::fillNotifiedMoved($c->find(fn(Distribution $e) => $e['eDistributionBefore']->notEmpty(), clone: FALSE));

		$configurations = [];

		foreach($c->getColumnCollection('amap', 'amap') as $eStructure) {
			$configurations[$eStructure['id']] = ConfigurationLib::readByStructure($eStructure);
		}

		foreach($c as $e) {
			self::prepareOrderEnd($e, $configurations[$e['amap']['id']]);
		}

	}

	/**
	 * Les distributions que le nouveau créneau d'un point de retrait change, sur le point construit et
	 * avant son écriture : l'avant se lit en base. Aucune quand le créneau reste le même, un nom ou une
	 * adresse corrigés ne prévenant personne. Seuls ceux qui se rendent à ce point y sont prévenus.
	 *
	 * La fermeture des commandes n'est pas réécrite, elle se borne au créneau à chaque lecture
	 * (`Distribution::getOrderEndAt()`).
	 */
	public static function preparePointSlot(\shop\Point $ePoint): \Collection {

		$ePoint->expects(['slotStart', 'slotEnd']);

		$cDistribution = self::getFollowingPoint($ePoint);

		if($cDistribution->empty()) {
			return $cDistribution;
		}

		foreach($cDistribution as $eDistribution) {
			$eDistribution['cPoint'][$ePoint['id']]['slotStart'] = $ePoint['slotStart'];
			$eDistribution['cPoint'][$ePoint['id']]['slotEnd'] = $ePoint['slotEnd'];
		}

		self::fillPickupBefore($cDistribution);

		$cDistributionMoved = $cDistribution->find(fn(Distribution $eDistribution) => $eDistribution['eDistributionBefore']->notEmpty());

		self::fillNotifiedMoved($cDistributionMoved, ePoint: $ePoint);

		return $cDistributionMoved;

	}

	/**
	 * Écrit un point de retrait construit. Quand le bureau d'une AMAP choisit de prévenir, les distributions
	 * que son nouveau créneau change sont relevées avant l'écriture (`cDistributionMoved`), pour
	 * `notifySlotCollection()` ; aucune pour une autre structure.
	 */
	public static function updatePoint(\shop\Point $ePoint, array $properties, bool $notify): void {

		$ePoint['cDistributionMoved'] = ($notify and $ePoint->acceptSlot()) ? self::preparePointSlot($ePoint) : new \Collection();

		\shop\PointLib::update($ePoint, $properties);

	}

	public static function updateSlotCollection(\Collection $c): void {

		$cDate = $c->getColumnCollection('shopDate', 'shopDate');

		Distribution::model()->beginTransaction();

			foreach($c as $e) {
				self::update($e, ['slotStart', 'slotEnd']);
			}

			self::lockForOrderEnd($cDate);

			foreach($cDate as $eDate) {
				\shop\DateLib::update($eDate, ['orderStartAt', 'orderEndAt']);
			}

		Distribution::model()->commit();

	}

	/**
	 * L'état des distributions seul. Leurs dates de boutique le suivent par les deux gestes qui
	 * l'appellent, `cancelCollection()` et `restoreCollection()`, qui les tiennent sous verrou
	 * (`updateShopDateStatusCollection()`).
	 *
	 * L'instant de l'annulation (`canceledAt`) s'écrit avec l'état et se vide au rétablissement : la
	 * fiche d'une souscription signée après lui ne barre pas une date qu'elle n'a jamais engagée
	 * (`SubscriptionDistributionLib::isAfterSignature()`). L'annulation le prend avant d'annuler les commandes de la
	 * date (`$canceledAt`), que le rétablissement reconnait à leur heure
	 * (`SaleLib::countOrdersCanceledByDistributions()`).
	 */
	public static function updateStatusCollection(\Collection $c, string $status, ?string $canceledAt = NULL): void {

		$canceledAt = match($status) {
			Distribution::CANCELED => $canceledAt ?? \Clock::datetime(),
			Distribution::ACTIVE => NULL
		};

		Distribution::model()->beginTransaction();

			foreach($c as $e) {
				$e['status'] = $status;
				$e['canceledAt'] = $canceledAt;
				self::update($e, ['status', 'canceledAt']);
			}

		Distribution::model()->commit();

	}

	/**
	 * Les dates de boutique de ces distributions, verrouillées avec leur état et leurs catalogues. Toujours
	 * après la distribution et avant les ventes : la boutique verrouille la date avant d'y créer une commande
	 * (`\shop\SaleLib::createForShop()`), donc aucune ne s'ajoute aux ventes lues ensuite.
	 */
	public static function lockShopDates(\Collection $c): \Collection {

		$c->expects(['shopDate']);

		return \shop\Date::model()
			->select(['id', 'shop', 'status', 'catalogs'])
			->whereId('IN', $c->getColumnCollection('shopDate'))
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection();

	}

	/**
	 * La boutique ne prend plus de commandes sur une date annulée, et les reprend sur une date rétablie,
	 * dans la fenêtre qu'elle avait : l'annulation met la date hors ligne sans toucher à ses heures. Une
	 * date déjà fermée le reste, sa fermeture ayant réglé le sort de ses paniers
	 * (`\shop\DateLib::close()`).
	 */
	private static function updateShopDateStatusCollection(\Collection $cDateLocked, string $statusBefore, string $status): void {

		foreach($cDateLocked as $eDate) {

			if($eDate['status'] === $statusBefore) {
				$eDate['status'] = $status;
				\shop\DateLib::update($eDate, ['status']);
			}

		}

	}

	/**
	 * Les ventes de chaque date, que l'annulation et le déplacement emportent (`cSale`), et parmi
	 * elles celles qui les refusent (`cSaleBlocking`, R12). Les ventes se lisent pour toute la
	 * sélection en une requête, l'attente au TPE de chaque date par `SaleLib::getBlocking()`.
	 * Verrouillées (`$lock`) quand l'appelant écrit sur elles dans sa transaction.
	 */
	public static function fillSalesAttached(\Collection $c, bool $lock = FALSE): void {

		$c->expects(['amap', 'shopDate']);

		$ccSale = SaleLib::getByShopDates($c->getColumnCollection('shopDate'), lock: $lock);

		foreach($c as $e) {

			$shopDateId = $e['shopDate']['id'];

			$e['cSale'] = $ccSale->offsetExists($shopDateId) ? $ccSale[$shopDateId] : new \Collection();
			$e['cSaleBlocking'] = SaleLib::getBlocking($e['cSale']);

			// Le bureau seul annule et déplace une date.
			SubscriptionLib::nameSalesByAmap($e['cSaleBlocking'], $e['amap']);

		}

	}

	/**
	 * R12 sur une sélection : une seule date bloquée refuse le lot entier, avant toute écriture. Le
	 * refus nomme les ventes de toutes les dates bloquées en un message, `Fail::log()` ne
	 * dédoublonnant pas. Rend faux quand il refuse.
	 *
	 * La page le demande avant le geste, et `cancelCollection()` de nouveau sous ses verrous (`$lock`) :
	 * une commande ou un règlement ont pu arriver entre les deux.
	 */
	public static function prepareCancelCollection(\Collection $c, bool $lock = FALSE): bool {

		self::fillSalesAttached($c, lock: $lock);

		$cSaleBlocking = new \Collection();

		foreach($c as $e) {

			if($e->acceptSales() === FALSE) {
				$cSaleBlocking->appendCollection($e['cSaleBlocking']);
			}

		}

		if($cSaleBlocking->notEmpty()) {
			Distribution::fail('cancel.sales', ['cSale' => $cSaleBlocking]);
			return FALSE;
		}

		return TRUE;

	}

	/**
	 * Annuler (R2) : les dates passent CANCELED et leurs ventes avec elles, par
	 * `\selling\SaleLib::updatePreparationStatusCollection()`, jamais supprimées. Rétablir passe par
	 * `restoreCollection()`, qui efface la marque des paniers retenus sur ces dates (`saleCreatedAt`) :
	 * la nuit (A2) et le geste du producteur (A1) recréent alors ce qui manque, l'anti-join de
	 * `SubscriptionDistributionLib::selectMissing()` écartant les lignes annulées.
	 *
	 * R11 (décidé le 30/09) : le geste du bureau suffit, sans l'accord des producteurs, sur le
	 * précédent de `shop\DateLib::close()` (`shop/lib/Date.l.php:1742`). Le droit est celui de la
	 * distribution, que la page a validé, et aucun `canWrite()` de `selling\Sale` n'est consulté : il
	 * pèserait le membre connecté sur la structure du producteur, que le bureau n'administre pas.
	 *
	 * Le panier des souscriptions signées est déduit (G9-19), par la suite que l'annulation d'une
	 * livraison par son producteur emprunte (`deductCollection()`) : les paniers que d'autres dates
	 * avaient reportés sur celles-ci restent dus (G11-05).
	 *
	 * Tout se verrouille avant la première lecture de la transaction (`lockForCancelCollection()`), puis
	 * les dates de boutique et leurs ventes, relues : la commande passée depuis l'ouverture du panneau
	 * est annulée avec les autres. La date de boutique passe hors ligne avec la distribution.
	 *
	 * Les e-mails partent après la validation de la transaction : toujours aux inscrits des permanences
	 * retirées (`DutyLib::notifyCanceled()`), et aux adhérents, aux clients de la boutique et aux
	 * producteurs de chaque date quand le bureau choisit de les prévenir (`$notify`), depuis le panneau
	 * d'une date comme depuis celui d'une sélection (G11-05). La confirmation d'une date sans panier ne
	 * pose pas la question et prévient toujours. Rend le nombre d'e-mails remis à `SendLib`.
	 *
	 * Les distributions vides de la même sélection (`$cDistributionEmpty`) se suppriment dans la même transaction, en
	 * dernier : si l'une d'elles n'est plus vide, ou si une annulation se refuse, rien ne s'écrit.
	 */
	public static function cancelCollection(\Collection $c, bool $notify = FALSE, \Collection $cDistributionEmpty = new \Collection()): int {

		$c->expects(['shopDate' => ['deliveryDate']]);

		// Les destinataires se lisent avant la transaction, qui sort leurs paniers de la date.
		if($notify) {

			// Une copie : `fillNotified()` parcourt les dates de l'annulation, et une collection n'a
			// qu'un curseur, que la boucle tient.
			$cDistributionCanceled = clone $c;

			foreach($c as $e) {
				self::fillNotified($e, $cDistributionCanceled);
			}

		}

		$cDistributionNext = SubscriptionDistributionLib::getDistributionsNext(SubscriptionDistributionLib::getHostedNext($c));

		Distribution::model()->beginTransaction();

			if(self::lockForCancelCollection($c, $cDistributionNext, $cDistributionEmpty) === FALSE) {
				Distribution::model()->commit();
				Distribution::fail('cancel.changed');
				return 0;
			}

			// Toutes les dates de boutique du geste en une requête, dans l'ordre de leurs identifiants.
			$dates = $c->getColumnCollection('shopDate')->getIds();
			$cDateLocked = self::lockShopDates(new \Collection([...$c, ...$cDistributionEmpty]))
				->find(fn(\shop\Date $eDate) => in_array($eDate['id'], $dates, TRUE));

			if(self::lockEmpty($cDistributionEmpty) === FALSE) {
				Distribution::model()->commit();
				Distribution::fail('delete.changed');
				return 0;
			}

			if(self::prepareCancelCollection($c, lock: TRUE) === FALSE) {
				Distribution::model()->commit();
				return 0;
			}

			// La commande arrivée depuis la première lecture est annulée avec les autres : son client l'apprend.
			if($notify) {
				self::fillOrders($c, lock: TRUE);
			}

			$cSale = new \Collection();

			foreach($c as $e) {
				$cSale->appendCollection($e['cSale']);
			}

			$canceledAt = \Clock::datetime();

			// Les ventes avant la date : une date ne passe pas annulée quand ses ventes refusent de l'être.
			$cSubscriptionDistributionMoved = self::deductCollection($c, new Producer(), new Distribution(), $cDistributionNext, function() use($c, $cSale, $cDateLocked, $canceledAt): bool {

				if(\selling\SaleLib::updatePreparationStatusCollection($cSale, \selling\Sale::CANCELED) === FALSE) {
					return FALSE;
				}

				self::updateStatusCollection($c, Distribution::CANCELED, $canceledAt);
				self::updateShopDateStatusCollection($cDateLocked, \shop\Date::ACTIVE, \shop\Date::INACTIVE);

				return TRUE;

			});

			if($cSubscriptionDistributionMoved === NULL) {
				Distribution::model()->commit();
				return 0;
			}

			foreach($c as $e) {

				$e['cancelNotified'] = $notify;
				$e['cancelMoved'] = array_values($cSubscriptionDistributionMoved
					->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['postponedTo']->is($e))
					->getIds());

				self::update($e, ['cancelNotified', 'cancelMoved']);

			}

			$volunteers = self::deleteEmpty($cDistributionEmpty);

		Distribution::model()->commit();

		$sent = self::notifyDeleted($cDistributionEmpty, $volunteers);

		foreach($c as $e) {

			$sentDuty = DutyLib::notifyCanceled($e);

			// Les personnes de permanence sont prévenues quel que soit le choix du bureau : le rétablissement
			// propose alors de prévenir, sans quoi elles garderaient une permanence annulée.
			if($sentDuty > 0 and $e['cancelNotified'] === FALSE) {
				$e['cancelNotified'] = TRUE;
				self::update($e, ['cancelNotified']);
			}

			$sent += $sentDuty;

		}

		// Chaque date annulée écrit pour les paniers reportés qu'elle portait, que `deductCollection()`
		// rend avec leur date d'accueil d'avant l'écriture.
		if($notify) {
			foreach($c as $e) {
				$sent += self::notifyCancel($e, $cSubscriptionDistributionMoved->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['postponedTo']->is($e)));
			}
		}

		return $sent;

	}

	/**
	 * Pose `isEmpty` : vrai pour une distribution que rien ne retient (décidé le 2026-12-28), qui se supprime au lieu
	 * de s'annuler. La retiennent un producteur qui la livre, à qui elle est proposée ou qui l'a reportée, un panier
	 * tenu ou reporté sur elle, une demande de changement qui la prend pour départ, et une vente, annulée comprise.
	 * Une livraison refusée ou annulée ne la retient pas. Passée, elle l'est aussi par ses permanences, qui comptent
	 * dans l'année de chaque adhérent.
	 *
	 * Presque toute distribution a un producteur : le reste ne se lit que pour celles qui n'en ont pas.
	 */
	public static function fillEmpty(\Collection $c): void {

		$c->expects(['shopDate' => ['deliveryDate']]);

		$cDistributionEmpty = self::excludeIds($c, DistributionHolder::model()
			->select(['distribution'])
			->whereDistribution('IN', $c)
			->whereStatus('IN', [DistributionHolder::ACTIVE, DistributionHolder::PROPOSED, DistributionHolder::POSTPONED])
			->getCollection()
			->getColumnCollection('distribution')
			->getIds());

		$cDistributionEmpty = self::excludeIds($cDistributionEmpty, SubscriptionDistribution::model()
			->select(['distribution'])
			->whereDistribution('IN', $cDistributionEmpty)
			->getCollection()
			->getColumnCollection('distribution')
			->getIds());

		$cDistributionEmpty = self::excludeIds($cDistributionEmpty, SubscriptionDistribution::model()
			->select(['postponedTo'])
			->wherePostponedTo('IN', $cDistributionEmpty)
			->getCollection()
			->getColumnCollection('postponedTo')
			->getIds());

		$cDistributionEmpty = self::excludeIds($cDistributionEmpty, SubscriptionRequest::model()
			->select(['distribution'])
			->whereDistribution('IN', $cDistributionEmpty)
			->getCollection()
			->getColumnCollection('distribution')
			->getIds());

		$dates = \selling\Sale::model()
			->select(['shopDate'])
			->whereShopDate('IN', $cDistributionEmpty->getColumnCollection('shopDate'))
			->getCollection()
			->getColumnCollection('shopDate')
			->getIds();

		$cDistributionEmpty = $cDistributionEmpty->find(fn(Distribution $e) => in_array($e['shopDate']['id'], $dates, TRUE) === FALSE, clone: FALSE);

		$cDistributionEmpty = self::excludeIds($cDistributionEmpty, Duty::model()
			->select(['distribution'])
			->whereDistribution('IN', $cDistributionEmpty->find(fn(Distribution $e) => $e['shopDate']['deliveryDate'] < \Clock::date()))
			->getCollection()
			->getColumnCollection('distribution')
			->getIds());

		$ids = $cDistributionEmpty->getIds();

		foreach($c as $e) {
			$e['isEmpty'] = in_array($e['id'], $ids, TRUE);
		}

	}

	private static function excludeIds(\Collection $c, array $ids): \Collection {
		return $c->find(fn(Distribution $e) => in_array($e['id'], $ids, TRUE) === FALSE, clone: FALSE);
	}

	/** Celles de ces distributions qui sont encore en base, l'AMAP verrouillée par l'appelant (`lockAmap()`). */
	public static function selectExisting(\Collection $c): \Collection {

		$ids = Distribution::model()
			->select(['id'])
			->whereId('IN', $c)
			->getCollection()
			->getIds();

		return $c->find(fn(Distribution $e) => in_array($e['id'], $ids, TRUE), clone: FALSE);

	}

	/**
	 * Supprimer des distributions vides, avec leurs dates de boutique : la même date peut se reposer ensuite. Une seule
	 * qui n'est plus vide refuse le geste entier. Rend le nombre d'e-mails envoyés aux inscrits de leurs permanences.
	 */
	public static function deleteEmptyCollection(\Collection $c): int {

		$c->expects(['amap', 'shopDate' => ['deliveryDate']]);

		Distribution::model()->beginTransaction();

			if(self::lockForCancelCollection(new \Collection(), cDistributionEmpty: $c) === FALSE) {
				Distribution::model()->commit();
				Distribution::fail('cancel.changed');
				return 0;
			}

			self::lockShopDates($c);

			if(self::lockEmpty($c) === FALSE) {
				Distribution::model()->commit();
				Distribution::fail('delete.changed');
				return 0;
			}

			$volunteers = self::deleteEmpty($c);

		Distribution::model()->commit();

		return self::notifyDeleted($c, $volunteers);

	}

	/**
	 * Verrouille les permanences de ces distributions, après elles et leurs dates de boutique, puis relit qu'elles sont
	 * vides. Un producteur ne s'y ajoute que sous le verrou de l'AMAP, une commande sous celui de la date de boutique.
	 */
	private static function lockEmpty(\Collection $c): bool {

		if($c->empty()) {
			return TRUE;
		}

		DutyLib::lockByDistributions($c);

		self::fillEmpty($c);

		return ($c->contains(fn(Distribution $e) => $e->acceptDelete() === FALSE) === FALSE);

	}

	/**
	 * Efface ces distributions et ce qui ne tient qu'à elles, sous les verrous de l'appelant. Rend les inscrits à
	 * prévenir par distribution, lus avant : ceux d'une distribution annulée l'ont été par l'annulation.
	 */
	private static function deleteEmpty(\Collection $c): array {

		if($c->empty()) {
			return [];
		}

		$volunteers = [];

		foreach($c as $e) {
			$volunteers[$e['id']] = ($e['status'] === Distribution::ACTIVE) ? DutyLib::getNotified($e) : new \Collection();
		}

		foreach(DutyLib::lockByDistributions($c) as $eDuty) {
			DutyLib::delete($eDuty, refuseIfTaken: FALSE);
		}

		ContractExclusionLib::deleteByDistributions($c);
		DistributionContentLib::deleteByDistributions($c);
		DistributionHolderLib::deleteByDistributions($c);

		foreach($c as $e) {

			// La distribution d'abord : une date de boutique qui en porte une refuse d'être supprimée.
			self::delete($e);
			\shop\DateLib::delete($e['shopDate']);

		}

		return $volunteers;

	}

	private static function notifyDeleted(\Collection $c, array $volunteers): int {

		$sent = 0;

		foreach($c as $e) {
			$sent += DutyLib::sendCanceled($e, $volunteers[$e['id']]);
		}

		return $sent;

	}

	/**
	 * La déduction d'une annulation, que le bureau qui annule des distributions
	 * (`cancelCollection()`) et le producteur qui annule sa livraison
	 * (`DistributionHolderLib::cancelDelivery()`) partagent, bornée à ce producteur quand il est donné.
	 * Les paniers que d'autres dates avaient reportés sur `$cDistribution` restent dus (G11-05) :
	 * chacun part à la distribution suivante de son contrat
	 * (`SubscriptionDistributionLib::getHostedNext()`), et seul celui qui n'en a plus est déduit. Ils se
	 * lisent sous les verrous de l'appelant, avec les ventes de la date qui les reçoit : une vente qui
	 * ne change plus refuse le geste avant toute écriture, au nom de `$eElement`, l'élément du geste.
	 *
	 * Les dates où partent ces paniers ont été lues avant la transaction et verrouillées par
	 * l'appelant (`$cDistributionNext`) : un panier dont la date d'accueil relue sous verrou manque à
	 * cette liste a changé de destination entre les deux lectures, et le geste se refuse plutôt que
	 * d'écrire sur une date qu'il ne tient pas.
	 *
	 * Ce qui passe annulé est à l'appelant (`$cancel`), entre ce refus et les écritures communes : la
	 * distribution entière et ses ventes pour le bureau, la désignation et ses ventes pour le
	 * producteur. Faux, rien d'autre ne s'écrit. Les montants des souscriptions se recalculent ensuite,
	 * une date annulée sortant du contrat avec ce qu'elle portait.
	 *
	 * Rend les paniers reportés qui partent à une autre date, avec leur date d'accueil d'avant
	 * l'écriture, et les tours de leur partage (`pickupDates`), pour les e-mails ; NULL quand rien ne s'est
	 * écrit. L'appelant tient la transaction.
	 */
	public static function deductCollection(\Collection $cDistribution, Producer $eProducer, Distribution|DistributionHolder $eElement, \Collection $cDistributionNext, \Closure $cancel): ?\Collection {

		$cSubscriptionDistributionHosted = SubscriptionDistributionLib::getHostedNext($cDistribution, $eProducer);

		foreach(SubscriptionDistributionLib::getDistributionsNext($cSubscriptionDistributionHosted) as $eDistributionNext) {

			if($cDistributionNext->offsetExists($eDistributionNext['id']) === FALSE) {
				$eElement::fail('cancel.hostChanged');
				return NULL;
			}

		}

		$cSaleHosted = self::prepareSalesHosted($cSubscriptionDistributionHosted);

		$cSaleBlocking = SaleLib::getBlocking($cSaleHosted);

		if($cSaleBlocking->notEmpty()) {

			if($eElement instanceof Distribution) {
				SubscriptionLib::nameSalesByAmap($cSaleBlocking, $cDistribution->first()['amap']);
			}

			$eElement::fail('cancel.sales', ['cSale' => $cSaleBlocking]);
			return NULL;

		}

		// Clonés avant l'écriture : `postponeHosted()` pose sur ces éléments leur nouvelle date d'accueil,
		// et les e-mails disent celle qu'ils quittent.
		$cSubscriptionDistributionMoved = $cSubscriptionDistributionHosted->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['eDistributionNext']->notEmpty());

		if($cancel() === FALSE) {
			return NULL;
		}

		SubscriptionDistributionLib::postponeHosted($cSubscriptionDistributionHosted);

		SaleLib::updateSubscriptionItems($cSaleHosted);

		SubscriptionPaymentLib::recalculateByDistributions($cDistribution);

		SubscriptionDistributionLib::fillPickupDates($cSubscriptionDistributionMoved->getColumnCollection('subscription'));

		return $cSubscriptionDistributionMoved;

	}

	/**
	 * Les ventes des dates qui reçoivent les paniers reportés que l'annulation, du bureau ou du
	 * producteur (`DistributionHolderLib::cancelDelivery()`), fait suivre
	 * (`SubscriptionDistributionLib::getHostedNext()`), la quantité déjà ajoutée
	 * (`SaleLib::prepareHosted()`). Les paniers se rangent par date qui reçoit : deux paniers d'une
	 * même souscription partis de deux dates annulées vers la même suivante s'ajoutent sur la même
	 * vente, en une seule écriture.
	 */
	public static function prepareSalesHosted(\Collection $cSubscriptionDistributionHosted): \Collection {

		$cDistributionNext = new \Collection();
		$ccSubscriptionDistribution = [];

		foreach($cSubscriptionDistributionHosted as $eSubscriptionDistribution) {

			$eDistributionNext = $eSubscriptionDistribution['eDistributionNext'];

			if($eDistributionNext->empty()) {
				continue;
			}

			if($cDistributionNext->offsetExists($eDistributionNext['id']) === FALSE) {
				$cDistributionNext[$eDistributionNext['id']] = $eDistributionNext;
				$ccSubscriptionDistribution[$eDistributionNext['id']] = new \Collection();
			}

			$ccSubscriptionDistribution[$eDistributionNext['id']][] = $eSubscriptionDistribution;

		}

		$cSale = new \Collection();

		foreach($cDistributionNext as $distributionId => $eDistributionNext) {

			foreach(SaleLib::prepareHosted($ccSubscriptionDistribution[$distributionId], $eDistributionNext) as $eSale) {
				$cSale[] = $eSale;
			}

		}

		return $cSale;

	}

	/**
	 * Ceux que prévient le bureau qui déplace ou annule une distribution (G10-12, G9-19 T4), et le
	 * producteur qui annule sa livraison (`DistributionHolderLib::fillCancel()`) : les adhérents qui y
	 * ont un panier et une adresse (`cCustomerNotified`), et les producteurs qui livrent ces paniers
	 * (`cProducerNotified`), avec leur structure, qui fait l'adresse de l'e-mail. Le producteur lit sa
	 * seule livraison, qu'il passe en `$e`.
	 *
	 * Le bureau qui annule lit les paniers de la date sans passer par les livraisons, et les range par
	 * le producteur de leur contrat : la déduction (`deductCollection()`) prend aussi un panier reporté
	 * sur la date d'un producteur dont la livraison n'y est pas tenue, et l'annulation prévient chaque
	 * adhérent qu'elle déduit, avec ce producteur. Le bureau qui déplace lit les livraisons tenues, seules à servir
	 * un panier ce jour-là.
	 *
	 * Une annulation donne ses dates (`$cDistributionCanceled`). Ses paniers sont ceux qu'elle retire ou
	 * fait suivre à une autre date (`SubscriptionDistributionLib::getEngagedInContractByDistribution()`),
	 * la lecture même du tableau des déductions et des paniers qui suivent : elle prévient l'adhérent de
	 * chaque panier qu'elle déduit ou fait suivre, et aucun autre. L'absence reportée sur une autre date
	 * en est : sa date d'origine la facture (`selectBilled()`), et l'annulation de cette date la déduit.
	 * Sans date annulée, le producteur reporte sa livraison et prévient les adhérents des paniers qu'elle
	 * sert ce jour-là (`getServedByHolder()`). Le changement d'une distribution se lit par
	 * `fillNotifiedMoved()`.
	 *
	 * L'adhérent sorti de l'AMAP est prévenu aussi : l'annulation déduit son panier, que le tableau des
	 * déductions nomme, et le report le change de jour. Le second adhérent d'un panier partagé l'est quand
	 * il devait le retirer (`fillNotifiedSecond()`), et au report quand il le retire à la date d'accueil
	 * (`$eDistributionHost`). La lecture précède le geste, qui sort les paniers de la date.
	 *
	 * `cSubscriptionDistributionEngaged` porte ces paniers, ceux de l'adhérent sorti compris.
	 * `cCustomerUnreachable` porte ceux que le geste préviendrait et qui n'ont pas d'adresse : l'écran les
	 * nomme, pour dire qui prévenir autrement.
	 *
	 * `subscriptionDistributionsNotified` range par adhérent prévenu les lignes de ses paniers, et
	 * `subscriptionDistributionsProducer` par producteur : chaque e-mail ne dit déduit que ce que
	 * l'annulation ne fait pas suivre (`notifyCancel()`).
	 *
	 * Les commandes de la boutique passent par `fillOrders()`, avec leurs clients, adhérents ou non, et
	 * leurs producteurs, qui rejoignent `cProducerNotified`.
	 */
	public static function fillNotified(Distribution|DistributionHolder $e, \Collection $cDistributionCanceled = new \Collection(), Distribution $eDistributionHost = new Distribution()): void {

		if($e instanceof Distribution) {

			self::setNotifiedEngaged($e, SubscriptionDistributionLib::getEngagedInContractByDistribution($e));

		} else {

			$eProducer = $e['producer'];

			if($cDistributionCanceled->empty()) {
				$cSubscriptionDistribution = SubscriptionDistributionLib::getServedByHolder($e)
					->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['engaged']);
			} else {
				$cSubscriptionDistribution = SubscriptionDistributionLib::getEngagedInContractByDistribution($e['distribution'], $eProducer);
			}

			self::setNotified($e, new \Collection([$eProducer['id'] => $eProducer]), [$eProducer['id'] => $cSubscriptionDistribution], fn(Subscription $eSubscription) => new \Collection([$eSubscription['customer']]));

		}

		self::fillNotifiedSecond($e, $eDistributionHost);

		if($e instanceof DistributionHolder) {
			self::fillHolderOrders($e);
		} else {
			self::fillOrders(new \Collection([$e]));
		}

	}

	/** Les adhérents de ces paniers d'une distribution, de tous ses producteurs, et ces producteurs. */
	private static function setNotifiedEngaged(Distribution $e, \Collection $cSubscriptionDistribution, \Collection $cVolunteer = new \Collection()): void {

		$cProducerRead = new \Collection();
		$ccSubscriptionDistribution = [];

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			$producerId = $eSubscriptionDistribution['subscription']['contract']['producer']['id'];

			$ccSubscriptionDistribution[$producerId] ??= new \Collection();
			$ccSubscriptionDistribution[$producerId][$eSubscriptionDistribution['id']] = $eSubscriptionDistribution;

		}

		if($ccSubscriptionDistribution !== []) {

			$cProducerRead = Producer::model()
				->select(Producer::getSelection())
				->whereId('IN', array_keys($ccSubscriptionDistribution))
				->sort('id')
				->getCollection(NULL, NULL, 'id');

		}

		self::setNotified($e, $cProducerRead, $ccSubscriptionDistribution, fn(Subscription $eSubscription) => new \Collection([$eSubscription['customer']]), $cVolunteer);

	}

	/**
	 * Qui le rétablissement de distributions annulées prévient : ceux que l'annulation avait prévenus
	 * (`fillNotified()`), pour les paniers qui reviennent
	 * (`SubscriptionDistributionLib::getReturnedByDistribution()`), et les inscrits des permanences, auxquels
	 * l'annulation écrit toujours (`DutyLib::notifyCanceled()`). L'adhérent d'un panier que l'annulation a
	 * envoyé à une autre date n'en est pas : ce panier y reste. S'il est prévenu pour une autre raison,
	 * l'e-mail nomme aussi ce panier (`cSubscriptionDistributionLeft`), que le mot « rétablie » laisserait
	 * croire revenu.
	 *
	 * Les commandes de la boutique sont celles que l'annulation a emportées
	 * (`SaleLib::getOrdersCanceledByDistributions()`) : leur client apprend qu'elles restent annulées. La
	 * lecture précède donc le geste, qui efface l'heure de l'annulation.
	 */
	public static function fillNotifiedRestored(\Collection $c): void {

		$ccVolunteer = DutyLib::getVolunteersExpected($c);
		$ccSaleOrder = SaleLib::getOrdersCanceledByDistributions($c);

		foreach($c as $e) {
			self::setNotifiedEngaged($e, SubscriptionDistributionLib::getReturnedByDistribution($e), $ccVolunteer[$e['id']]);
			self::fillNotifiedSecond($e, new Distribution());
			self::setOrders($e, $e['shopDate'], $ccSaleOrder);

			$e['cSubscriptionDistributionLeft'] = SubscriptionDistributionLib::getLeftByCancel(new \Collection([$e['id'] => $e]));

			SubscriptionDistributionLib::fillPickupDates($e['cSubscriptionDistributionLeft']->getColumnCollection('subscription'));

		}

	}

	/**
	 * Les paniers que le rétablissement ne ramène pas (`fillNotifiedRestored()`), pour qui l'annulation les
	 * avait cités : leur titulaire, et le second adhérent dont c'était le tour ce jour-là.
	 */
	private static function getLeftByCustomer(Distribution $e, \selling\Customer $eCustomer): \Collection {

		return $e['cSubscriptionDistributionLeft']->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => (
			$eSubscriptionDistribution['subscription']['customer']->is($eCustomer) or
			(
				$eSubscriptionDistribution['subscription']['customerSecond']->is($eCustomer) and
				$eSubscriptionDistribution['subscription']->getPickupCustomers($e['shopDate']['deliveryDate'])->offsetExists($eCustomer['id'])
			)
		));

	}

	/**
	 * Le second adhérent qui devait retirer un panier ce jour-là, à son tour ou parce que l'un ou l'autre
	 * retire, est prévenu avec le titulaire. Ses paniers se rangent à part (`subscriptionDistributionsShared`) :
	 * rien ne lui est déduit, et l'e-mail ne lui parle pas d'un montant. Un panier qu'une absence emmène
	 * ailleurs n'était pas à retirer ce jour-là. Un report change souvent le tour d'une alternance : celui qui
	 * retire à la date d'accueil est prévenu aussi.
	 *
	 * `cCustomerSecond` porte ceux que le geste ne prévient que pour un panier partagé, que le tableau des
	 * déductions ne nomme pas.
	 */
	private static function fillNotifiedSecond(Distribution|DistributionHolder $e, Distribution $eDistributionHost): void {

		$eDistribution = ($e instanceof Distribution) ? $e : $e['distribution'];

		$deliveryDates = [$eDistribution['shopDate']['deliveryDate']];

		if($eDistributionHost->notEmpty()) {
			$deliveryDates[] = $eDistributionHost['shopDate']['deliveryDate'];
		}

		$cSubscriptionDistribution = $e['cSubscriptionDistributionEngaged']->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => (
			$eSubscriptionDistribution['subscription']['customerSecond']->notEmpty() and
			($eSubscriptionDistribution['status'] === SubscriptionDistribution::KEPT or $eSubscriptionDistribution['distribution']->is($eDistribution) === FALSE)
		), clone: FALSE);

		$cSubscription = new \Collection();

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {
			$eSubscriptionDistribution['subscription'] = $cSubscription[$eSubscriptionDistribution['subscription']['id']] ??= $eSubscriptionDistribution['subscription'];
		}

		SubscriptionDistributionLib::fillPickupDates($cSubscription);

		$cCustomer = $e['cCustomerNotified'];
		$cCustomerUnreachable = $e['cCustomerUnreachable'];
		$cCustomerSecond = new \Collection();
		$subscriptionDistributions = [];

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			$eSubscription = $eSubscriptionDistribution['subscription'];
			$eCustomer = $eSubscription['customerSecond'];

			if(array_any($deliveryDates, fn(string $deliveryDate) => $eSubscription->getPickupCustomers($deliveryDate)->offsetExists($eCustomer['id'])) === FALSE) {
				continue;
			}

			$subscriptionDistributions[$eCustomer['id']][] = $eSubscriptionDistribution['id'];

			if($cCustomer->offsetExists($eCustomer['id']) or $cCustomerUnreachable->offsetExists($eCustomer['id'])) {
				continue;
			}

			$cCustomerSecond[$eCustomer['id']] = $eCustomer;

			if($eCustomer['email'] === NULL) {
				$cCustomerUnreachable[$eCustomer['id']] = $eCustomer;
			} else {
				$cCustomer[$eCustomer['id']] = $eCustomer;
			}

		}

		$e['cCustomerNotified'] = $cCustomer->sort('name', natural: TRUE);
		$e['cCustomerUnreachable'] = $cCustomerUnreachable->sort('name', natural: TRUE);
		$e['cCustomerSecond'] = $cCustomerSecond;
		$e['subscriptionDistributionsShared'] = $subscriptionDistributions;

	}

	/**
	 * Les paniers partagés dont l'annulation ou le report prévient cette personne sans qu'elle en soit
	 * titulaire, chacun avec la distribution où il passe (`eDistributionNext`), vide pour celui que
	 * l'annulation déduit.
	 */
	public static function getSharedByCustomer(Distribution|DistributionHolder $e, \selling\Customer $eCustomer, \Collection $cSubscriptionDistributionMoved = new \Collection()): \Collection {

		$cSubscriptionDistribution = new \Collection();

		foreach($e['subscriptionDistributionsShared'][$eCustomer['id']] ?? [] as $subscriptionDistribution) {

			if($cSubscriptionDistributionMoved->offsetExists($subscriptionDistribution)) {
				$eSubscriptionDistribution = $cSubscriptionDistributionMoved[$subscriptionDistribution];
			} else {
				$eSubscriptionDistribution = $e['cSubscriptionDistributionEngaged'][$subscriptionDistribution];
				$eSubscriptionDistribution['eDistributionNext'] = new Distribution();
			}

			$cSubscriptionDistribution[$subscriptionDistribution] = $eSubscriptionDistribution;

		}

		return $cSubscriptionDistribution;

	}

	/**
	 * Ceux que prévient le changement d'une ou de plusieurs distributions, de jour, de lieu ou de créneau
	 * (`fillNotified()` dit ce que chaque distribution porte) : la personne qui retire chaque panier ce
	 * jour-là et non son seul titulaire, par la lecture du rappel (`Subscription::getPickupCustomers()`),
	 * l'adhérent sorti que son contrat sert encore, et les inscrits des permanences (`dutiesNotified`, un
	 * compte par personne). Le tour d'une alternance se lit au jour que la base porte encore, donc au jour
	 * quitté (`$deliveryDateBefore`) quand il change.
	 *
	 * Un lieu de retrait (`$ePoint`) borne la lecture à ceux qui s'y rendent, quand une distribution en a
	 * plusieurs et que lui seul change. Les distributions portent alors leurs lieux (`fillPoints()`).
	 *
	 * Autant de requêtes pour une saison entière que pour une distribution.
	 */
	public static function fillNotifiedMoved(\Collection $c, ?string $deliveryDateBefore = NULL, \shop\Point $ePoint = new \shop\Point()): void {

		if($c->empty()) {
			return;
		}

		$cDistributionHolder = DistributionHolder::model()
			->select([
				'id', 'distribution',
				'producer' => Producer::getSelection()
			])
			->whereDistribution('IN', $c)
			->whereStatus(DistributionHolder::ACTIVE)
			->sort('id')
			->getCollection(NULL, NULL, 'id');

		$ccSubscriptionDistributionHolder = SubscriptionDistributionLib::getServedByHolders($cDistributionHolder);
		$ccVolunteer = DutyLib::getVolunteersExpected($c);

		$ccDistributionHolder = $cDistributionHolder->reindex(['distribution', 'id']);
		$cSubscription = new \Collection();

		foreach($ccSubscriptionDistributionHolder as $cSubscriptionDistribution) {
			foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {
				$cSubscription[$eSubscriptionDistribution['subscription']['id']] = $eSubscriptionDistribution['subscription'];
			}
		}

		SubscriptionDistributionLib::fillPickupDates($cSubscription);

		foreach($c as $e) {

			$cProducerRead = new \Collection();
			$ccSubscriptionDistribution = [];

			foreach($ccDistributionHolder[$e['id']] ?? [] as $eDistributionHolder) {

				$eProducer = $eDistributionHolder['producer'];

				$cProducerRead[$eProducer['id']] = $eProducer;
				$ccSubscriptionDistribution[$eProducer['id']] = $ccSubscriptionDistributionHolder[$eDistributionHolder['id']]->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => (
					$eSubscriptionDistribution['engaged'] and
					($ePoint->empty() or $eSubscriptionDistribution['subscription']->getPointAmong($e['cPoint'])->is($ePoint))
				));

			}

			$deliveryDate = $deliveryDateBefore ?? $e['shopDate']['deliveryDate'];

			$cVolunteer = $ccVolunteer[$e['id']]->find(fn(Volunteer $eVolunteer) => (
				$ePoint->empty() or
				$eVolunteer['duty']->getPointAmong($e['cPoint'])->is($ePoint)
			));

			self::setNotified($e, $cProducerRead, $ccSubscriptionDistribution, fn(Subscription $eSubscription) => $cSubscription[$eSubscription['id']]->getPickupCustomers($deliveryDate), $cVolunteer);

		}

		self::fillOrders($c, ePoint: $ePoint);

	}

	/**
	 * Ce que `fillNotified()` écrit sur l'élément, depuis les paniers de chaque producteur, ceux qui les
	 * retirent (`$getPickup`) et les personnes de permanence.
	 */
	private static function setNotified(Distribution|DistributionHolder $e, \Collection $cProducerRead, array $ccSubscriptionDistribution, \Closure $getPickup, \Collection $cVolunteer = new \Collection()): void {

		$cSubscriptionDistributionEngaged = new \Collection();
		$cCustomer = new \Collection();
		$cCustomerUnreachable = new \Collection();
		$cProducer = new \Collection();
		$subscriptionDistributions = [];
		$subscriptionDistributionsProducer = [];

		foreach($cProducerRead as $eProducer) {

			$cSubscriptionDistribution = $ccSubscriptionDistribution[$eProducer['id']];

			if($cSubscriptionDistribution->empty()) {
				continue;
			}

			$cProducer[$eProducer['id']] = $eProducer;

			foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

				$cSubscriptionDistributionEngaged[$eSubscriptionDistribution['id']] = $eSubscriptionDistribution;
				$subscriptionDistributionsProducer[$eProducer['id']][] = $eSubscriptionDistribution['id'];

				foreach($getPickup($eSubscriptionDistribution['subscription']) as $eCustomer) {

					if($eCustomer['email'] === NULL) {
						$cCustomerUnreachable[$eCustomer['id']] = $eCustomer;
					} else {
						$cCustomer[$eCustomer['id']] = $eCustomer;
						$subscriptionDistributions[$eCustomer['id']][] = $eSubscriptionDistribution['id'];
					}

				}

			}

		}

		$duties = [];

		foreach($cVolunteer as $eVolunteer) {

			$eCustomer = $eVolunteer['customer'];

			if($eCustomer['email'] === NULL) {
				$cCustomerUnreachable[$eCustomer['id']] = $eCustomer;
			} else {
				$cCustomer[$eCustomer['id']] = $eCustomer;
				$duties[$eCustomer['id']] = ($duties[$eCustomer['id']] ?? 0) + 1;
			}

		}

		$e['cSubscriptionDistributionEngaged'] = $cSubscriptionDistributionEngaged;
		$e['cCustomerNotified'] = $cCustomer->sort('name', natural: TRUE);
		$e['cCustomerUnreachable'] = $cCustomerUnreachable->sort('name', natural: TRUE);
		$e['cProducerNotified'] = $cProducer;
		$e['subscriptionDistributionsNotified'] = $subscriptionDistributions;
		$e['subscriptionDistributionsProducer'] = $subscriptionDistributionsProducer;
		$e['dutiesNotified'] = $duties;

	}

	/**
	 * Les commandes de la boutique que ces dates portent (`SaleLib::getOrdersByShopDates()`), et ceux
	 * qui les attendent : les annuler ou les déplacer sans souscription engagée ne laissait aucune trace
	 * chez eux (2026-12-22).
	 *
	 * `orders` compte les commandes, une par vente mère, et `ordersProducers` les producteurs à qui
	 * elles sont passées. Le client est la fiche de l'AMAP quand la boutique collective la connait, celle
	 * du producteur sinon. `cCustomerOrder` porte ceux qui ont une adresse, une fois par adresse,
	 * `cCustomerOrderUnreachable` les autres, que l'écran nomme.
	 *
	 * Après `fillNotified()`, `cCustomerOrderNotified` ne garde que les clients qu'aucun panier ne fait
	 * prévenir : l'adhérent qui a un panier et une commande ne reçoit qu'un e-mail, reconnu à sa fiche ou
	 * à son adresse. `ordersNotified` compte les commandes de chaque personne prévenue, `ordersProducer`
	 * celles de chaque producteur, et le producteur d'une commande entre dans `cProducerNotified` même
	 * sans panier à livrer. Une seconde lecture, sous les verrous de l'annulation (`$lock`), refait ces
	 * listes sans garder un producteur dont la commande est partie entre les deux.
	 *
	 * `$eProducer` borne la lecture aux commandes qu'un seul producteur prépare. `ordersStructure` les
	 * compte pour chaque structure.
	 */
	public static function fillOrders(\Collection $c, Producer $eProducer = new Producer(), bool $lock = FALSE, \shop\Point $ePoint = new \shop\Point()): void {

		if($c->empty()) {
			return;
		}

		$ccSaleOrder = SaleLib::getOrdersByShopDates($c->getColumnCollection('shopDate'), $eProducer, $lock);

		foreach($c as $e) {

			$eDate = $e['shopDate'];

			if($ePoint->notEmpty() and $ccSaleOrder->offsetExists($eDate['id'])) {
				$ccSaleOrder[$eDate['id']] = $ccSaleOrder[$eDate['id']]->find(fn(\selling\Sale $eSaleOrder) => (
					Duty::getPointAmongById($eSaleOrder['shopPoint']->empty() ? NULL : $eSaleOrder['shopPoint']['id'], $e['cPoint'])->is($ePoint)
				));
			}

			self::setOrders($e, $eDate, $ccSaleOrder);

		}

	}

	/** Les mêmes listes pour la livraison d'un producteur, qui n'emporte que ses propres commandes. */
	public static function fillHolderOrders(DistributionHolder $e, bool $lock = FALSE): void {

		$eDate = $e['distribution']['shopDate'];

		self::setOrders($e, $eDate, SaleLib::getOrdersByShopDates(new \Collection([$eDate]), $e['producer'], $lock));

	}

	private static function setOrders(Distribution|DistributionHolder $e, \shop\Date $eDate, \Collection $ccSaleOrder): void {

		$cSaleOrder = $ccSaleOrder->offsetExists($eDate['id']) ? $ccSaleOrder[$eDate['id']] : new \Collection();

		$cCustomerOrder = new \Collection();
		$cCustomerOrderUnreachable = new \Collection();
		$orders = [];
		$ordersCustomer = [];
		$ordersStructure = [];
		$customers = [];

		foreach($cSaleOrder as $eSaleOrder) {

			$orderId = $eSaleOrder['sharedParent']->empty() ? $eSaleOrder['id'] : $eSaleOrder['sharedParent']['id'];
			$eCustomer = $eSaleOrder['sharedCustomer']->empty() ? $eSaleOrder['customer'] : $eSaleOrder['sharedCustomer'];

			$orders[$orderId] = TRUE;
			$ordersStructure[$eSaleOrder['structure']['id']][$orderId] = TRUE;

			if($eCustomer['email'] === NULL) {
				$cCustomerOrderUnreachable[$eCustomer['id']] = $eCustomer;
				continue;
			}

			$customerId = $customers[mb_strtolower($eCustomer['email'])] ??= $eCustomer['id'];

			if($customerId === $eCustomer['id']) {
				$cCustomerOrder[$customerId] = $eCustomer;
			}

			$ordersCustomer[$customerId][$orderId] = TRUE;

		}

		$e['orders'] = count($orders);
		$e['ordersProducers'] = count($ordersStructure);
		$e['ordersStructure'] = array_map(fn(array $orders) => count($orders), $ordersStructure);
		$e['cCustomerOrder'] = $cCustomerOrder->sort('name', natural: TRUE);
		$e['cCustomerOrderUnreachable'] = $cCustomerOrderUnreachable->sort('name', natural: TRUE);

		if($e->offsetExists('cCustomerNotified')) {
			self::setOrdersNotified($e, $ordersCustomer, $ordersStructure);
		}

	}

	private static function setOrdersNotified(Distribution|DistributionHolder $e, array $ordersCustomer, array $ordersStructure): void {

		$customers = [];

		foreach($e['cCustomerNotified'] as $eCustomer) {
			$customers[mb_strtolower($eCustomer['email'])] = $eCustomer['id'];
		}

		$cCustomerOrderNotified = new \Collection();
		$ordersNotified = [];

		foreach($e['cCustomerOrder'] as $eCustomer) {

			if($e['cCustomerNotified']->offsetExists($eCustomer['id'])) {
				$customerId = $eCustomer['id'];
			} else {
				$customerId = $customers[mb_strtolower($eCustomer['email'])] ?? NULL;
			}

			if($customerId === NULL) {
				$customerId = $eCustomer['id'];
				$cCustomerOrderNotified[$customerId] = $eCustomer;
			}

			$ordersNotified[$customerId] = ($ordersNotified[$customerId] ?? 0) + count($ordersCustomer[$eCustomer['id']]);

		}

		$e['cCustomerOrderNotified'] = $cCustomerOrderNotified;
		$e['ordersNotified'] = $ordersNotified;
		$e['ordersProducer'] = [];

		// Le producteur qui annule sa livraison n'a pas à se prévenir lui-même.
		if($e instanceof DistributionHolder) {
			return;
		}

		$subscriptionDistributionsProducer = array_filter($e['subscriptionDistributionsProducer']);

		$cProducerNotified = $e['cProducerNotified']->find(fn(Producer $eProducer) => array_key_exists($eProducer['id'], $subscriptionDistributionsProducer));

		if($ordersStructure !== []) {

			$cProducerOrder = Producer::model()
				->select(Producer::getSelection())
				->whereAmap($e['amap'])
				->whereProducer('IN', array_keys($ordersStructure))
				->sort('id')
				->getCollection(NULL, NULL, 'id');

			foreach($cProducerOrder as $eProducer) {
				$e['ordersProducer'] += [$eProducer['id'] => count($ordersStructure[$eProducer['producer']['id']])];
				$subscriptionDistributionsProducer += [$eProducer['id'] => []];
				$cProducerNotified[$eProducer['id']] = $eProducer;
			}

		}

		$e['subscriptionDistributionsProducer'] = $subscriptionDistributionsProducer;
		$e['cProducerNotified'] = $cProducerNotified;

	}

	/**
	 * Ce que le panneau d'annulation, du bureau comme du producteur, dit sous son titre et sur ses
	 * rangs : les contrats des rangs de ses deux tableaux, les paniers déduits et ceux qui passent à
	 * une autre date (`contracts`, vide quand le panneau n'a aucun rang), le nombre d'adhérents de ces
	 * mêmes rangs, chacun compté une fois, sorti de l'AMAP compris (`customers`) : ce sont ceux que
	 * l'annulation prévient, seconds adhérents à part. Et si chaque rang nomme son contrat
	 * (`withContract`, faux quand le sous-titre nomme le seul).
	 * Les contrats se lisent sur les rangs et non sur les livraisons actives de la date : au bureau,
	 * un panier reporté suit la livraison de sa date d'origine, que le producteur a pu refuser ici.
	 */
	public static function fillCancelContracts(Distribution|DistributionHolder $e, \Collection $cSubscriptionDistributionDeducted, \Collection $cSubscriptionDistributionFollowing): void {

		$contracts = [];
		$customers = [];

		foreach([$cSubscriptionDistributionDeducted, $cSubscriptionDistributionFollowing] as $cSubscriptionDistribution) {
			foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {
				$eSubscription = $eSubscriptionDistribution['subscription'];
				$contracts[$eSubscription['contract']['id']] = $eSubscription['contract']['name'];
				$customers[$eSubscription['customer']['id']] = TRUE;
			}
		}

		$e['contracts'] = array_values($contracts);
		$e['withContract'] = (count($e['contracts']) > 1);
		$e['customers'] = count($customers);

	}

	/**
	 * Les e-mails de l'annulation quand le bureau choisit de prévenir, au nom du collectif : un à chaque
	 * adhérent, un à chaque client d'une commande de la boutique et un à chaque producteur. L'adhérent
	 * qui a un panier et une commande lit les deux dans le même.
	 *
	 * Les paniers reportés sur la date qui partent à la suivante de leur contrat (G11-05,
	 * `$cSubscriptionDistributionMoved`, que `deductCollection()` rend) se disent à
	 * leur adhérent, avec leur nouvelle date, et se comptent à leur producteur à part de ceux qui sont
	 * déduits. L'adhérent dont ce sont les seuls paniers du jour ne lit pas de déduction.
	 *
	 * Ce qui est remis à `SendLib` reste sur la date, sous `mailsNotified`, une paire adresse et contenu
	 * par e-mail. En dev comme en test, `SendLib::send()` n'écrit rien pour une adresse hors de
	 * `MailSetting::$devSendOnly`, et c'est la seule trace du texte envoyé qu'un test puisse lire.
	 */
	private static function notifyCancel(Distribution $e, \Collection $cSubscriptionDistributionMoved): int {

		$e->expects(['amap', 'cCustomerNotified', 'cCustomerOrderNotified', 'cProducerNotified', 'subscriptionDistributionsNotified', 'subscriptionDistributionsProducer', 'ordersNotified', 'ordersProducer']);

		$eStructureAmap = \structure\StructureLib::getById($e['amap']);

		$cDistributionNamed = new \Collection([$e]);

		foreach($cSubscriptionDistributionMoved as $eSubscriptionDistribution) {
			$cDistributionNamed[] = $eSubscriptionDistribution['distribution'];
			$cDistributionNamed[] = $eSubscriptionDistribution['eDistributionNext'];
		}

		self::fillWithYear($cDistributionNamed);

		$mails = [];

		$cCustomer = new \Collection()
			->mergeCollection($e['cCustomerNotified'], reindex: FALSE)
			->mergeCollection($e['cCustomerOrderNotified'], reindex: FALSE);

		foreach($cCustomer as $eCustomer) {

			$subscriptionDistributions = $e['subscriptionDistributionsNotified'][$eCustomer['id']] ?? [];

			$cSubscriptionDistributionCustomer = $cSubscriptionDistributionMoved->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => in_array($eSubscriptionDistribution['id'], $subscriptionDistributions, TRUE));
			$deducted = (array_diff($subscriptionDistributions, $cSubscriptionDistributionCustomer->getIds()) !== []);

			$content = MailUi::getDistributionCanceledMail($eStructureAmap, $e, $eCustomer, $deducted, $cSubscriptionDistributionCustomer, $e['ordersNotified'][$eCustomer['id']] ?? 0, self::getSharedByCustomer($e, $eCustomer, $cSubscriptionDistributionMoved));

			new \mail\SendLib()
				->setStructure($eStructureAmap)
				->setCustomer($eCustomer)
				->setFromName($eStructureAmap['name'])
				->setTo($eCustomer['email'])
				->setReplyTo($eStructureAmap['legalEmail'])
				->setContent(...$content)
				->send();

			$mails[] = [$eCustomer['email'], $content];

		}

		foreach($e['cProducerNotified'] as $eProducer) {

			$subscriptionDistributions = $e['subscriptionDistributionsProducer'][$eProducer['id']];

			$moved = $cSubscriptionDistributionMoved->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => in_array($eSubscriptionDistribution['id'], $subscriptionDistributions, TRUE))->count();
			$deducted = count($subscriptionDistributions) - $moved;

			$content = MailUi::getDistributionCanceledProducerMail($eStructureAmap, $eProducer, $e, $deducted, $moved, $e['ordersProducer'][$eProducer['id']] ?? 0);

			new \mail\SendLib()
				->setStructure($eStructureAmap)
				->setFromName($eStructureAmap['name'])
				->setTo($eProducer['producer']['legalEmail'])
				->setReplyTo($eStructureAmap['legalEmail'])
				->setContent(...$content)
				->send();

			$mails[] = [$eProducer['producer']['legalEmail'], $content];

		}

		$e['mailsNotified'] = $mails;

		return count($mails);

	}

	/**
	 * Ceux que l'annulation de ces distributions prévient, pour le panneau d'une sélection (G11-05), ou,
	 * sans `$canceled`, leur changement de créneau : les adhérents et les producteurs de chacune
	 * (`fillNotified()`), réunis, chacun une fois. Le panneau les compte, l'annulation écrit ensuite à
	 * chacun pour chaque date où il a un panier ou une commande, et le créneau une seule fois
	 * (`getSlotCollectionMails()`). Ceux qui n'ont pas d'adresse se réunissent de même, pour que le
	 * panneau les nomme.
	 *
	 * Un client de la boutique qui a un panier à une autre des dates se compte parmi les adhérents.
	 *
	 * @return array{\Collection, \Collection, \Collection, \Collection} les adhérents prévenus, les producteurs, ceux qui n'ont pas d'adresse, puis les autres clients de la boutique prévenus
	 */
	public static function getNotifiedByDistributions(\Collection $c, bool $canceled = TRUE, \shop\Point $ePoint = new \shop\Point()): array {

		if($canceled) {

			// Une copie, pour la raison écrite sur `cancelCollection()`.
			$cDistributionCanceled = clone $c;

			foreach($c as $e) {
				self::fillNotified($e, $cDistributionCanceled);
			}

		} else {
			self::fillNotifiedMoved($c, ePoint: $ePoint);
		}

		return self::mergeNotified($c);

	}

	/**
	 * Ceux que le rétablissement de ces distributions prévient (`fillNotifiedRestored()`), réunis comme pour
	 * leur annulation.
	 *
	 * @return array{\Collection, \Collection, \Collection, \Collection}
	 */
	public static function getNotifiedRestored(\Collection $c): array {

		self::fillNotifiedRestored($c);

		return self::mergeNotified($c);

	}

	private static function mergeNotified(\Collection $c): array {

		$cCustomer = new \Collection();
		$cProducer = new \Collection();
		$cCustomerUnreachable = new \Collection();
		$cCustomerOrder = new \Collection();

		foreach($c as $e) {

			foreach($e['cCustomerNotified'] as $eCustomer) {
				$cCustomer[$eCustomer['id']] = $eCustomer;
			}

			foreach($e['cProducerNotified'] as $eProducer) {
				$cProducer[$eProducer['id']] = $eProducer;
			}

			foreach($e['cCustomerUnreachable'] as $eCustomer) {
				$cCustomerUnreachable[$eCustomer['id']] = $eCustomer;
			}

			foreach($e['cCustomerOrderUnreachable'] as $eCustomer) {
				$cCustomerUnreachable[$eCustomer['id']] = $eCustomer;
			}

			foreach($e['cCustomerOrderNotified'] as $eCustomer) {
				$cCustomerOrder[mb_strtolower($eCustomer['email'])] = $eCustomer;
			}

		}

		foreach($cCustomer as $eCustomer) {
			$cCustomerOrder->offsetUnset(mb_strtolower($eCustomer['email']));
		}

		return [$cCustomer, $cProducer, $cCustomerUnreachable->sort('name', natural: TRUE), $cCustomerOrder];

	}

	/**
	 * Les verrous de l'annulation, à prendre en toute première instruction de sa transaction, et vrai
	 * quand toutes les dates s'annulent encore.
	 *
	 * L'AMAP d'abord (`lockAmap()`) : une annulation recompte les échéances des souscriptions qui
	 * portaient la date, et fait passer des paniers reportés à une autre date, que l'annulation d'une
	 * autre date, du bureau ou d'un producteur, peut annuler au même moment. Sans verrou
	 * commun, chacune lit l'autre comme si elle n'avait pas eu lieu.
	 *
	 * Les dates ensuite, dont le statut se relit sous le verrou : de deux annulations de la même date,
	 * la seconde trouve la date annulée et se refuse sans rien écrire. Avec elles, les dates où partent
	 * leurs paniers reportés (`$cDistributionNext`), lues avant la transaction : c'est le verrou sous
	 * lequel `SaleLib::createByDistribution()` crée les ventes d'une date, et un panier qui y part
	 * pendant la création ne trouverait pas la vente née et resterait sans marque. Une seule requête,
	 * dans l'ordre des identifiants, pour que deux sélections croisées ne s'attendent pas l'une l'autre.
	 *
	 * Les distributions vides que le même geste supprime (`$cDistributionEmpty`) se verrouillent avec elles, et
	 * `lockEmpty()` relit ensuite ce qu'elles portent.
	 *
	 * Les dates de boutique se verrouillent après elles (`lockShopDates()`), par l'appelant qui les écrit.
	 */
	public static function lockForCancelCollection(\Collection $c, \Collection $cDistributionNext = new \Collection(), \Collection $cDistributionEmpty = new \Collection()): bool {

		$c->expects(['amap']);

		$eStructureAmap = ($c->first() ?? $cDistributionEmpty->first())['amap'];

		self::lockAmap($eStructureAmap);

		$cDistributionLocked = Distribution::model()
			->select(['id', 'status'])
			->whereId('IN', array_merge($c->getIds(), $cDistributionNext->getIds(), $cDistributionEmpty->getIds()))
			->whereAmap($eStructureAmap)
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection(NULL, NULL, 'id');

		foreach($c as $e) {

			if(
				$cDistributionLocked->offsetExists($e['id']) === FALSE or
				$cDistributionLocked[$e['id']]->acceptCancel() === FALSE
			) {
				return FALSE;
			}

		}

		foreach($cDistributionEmpty as $e) {

			if($cDistributionLocked->offsetExists($e['id']) === FALSE) {
				return FALSE;
			}

			// Annulée entre l'affichage et le verrou, elle a déjà prévenu ses inscrits (`deleteEmpty()`).
			$e['status'] = $cDistributionLocked[$e['id']]['status'];

		}

		return TRUE;

	}

	/**
	 * Le verrou commun aux gestes qui recomptent les échéances des souscriptions d'une AMAP ou en
	 * reportent les paniers vers une date d'accueil, dont l'annulation d'une distribution par le
	 * bureau et celle d'une livraison par son producteur (`DistributionHolderLib::lockForCancel()`),
	 * au geste qui relit les jours déjà occupés puis pose des dates (`createCollection()`), à celui qui
	 * rétablit des dates annulées (`restoreCollection()`), et à la signature d'un
	 * changement de formule (`SubscriptionRequestLib::sign()`). La ligne de la structure, qui existe
	 * pour toute AMAP, porte le verrou ; rien ne s'y écrit.
	 *
	 * Il se prend avant tout autre, et les verrous de cette liste se prennent dans cet ordre, pour
	 * que deux gestes ne s'attendent jamais l'un l'autre en croix : l'AMAP, la boutique, les contrats
	 * du producteur (`SubscriptionLib::lockContractsByProducer()`), la livraison du producteur, les
	 * souscriptions et les demandes qui les désignent, les distributions, par identifiant croissant
	 * quand il y en a plusieurs, les dates de boutique, puis les ventes et les lignes. Un geste peut
	 * sauter un rang, jamais revenir à un rang qu'il a dépassé.
	 *
	 * La boutique se verrouille (`\shop\ShopLib::lock()`) par les gestes qui posent ou déplacent un
	 * jour, que sa propre page prend aussi. Elle se verrouille avant la première lecture simple, qui
	 * fige l'instantané de la transaction : un jour posé entre-temps y resterait invisible.
	 */
	public static function lockAmap(\structure\Structure $eStructureAmap): void {

		$eStructureAmap->expects(['id']);

		\structure\Structure::model()->lockForUpdate($eStructureAmap);

	}

	/**
	 * Rétablir : les dates repassent ACTIVE. Leurs lignes `SubscriptionDistribution` sont restées à
	 * l'annulation, la date rétablie rentre donc dans le contrat de chaque souscription qui la porte.
	 * Leurs ventes, annulées avec elles (`cancelCollection()`), se recréent au passage suivant de la
	 * tâche des ventes : la marque des lignes retenues sur ces dates s'efface
	 * (`SubscriptionDistributionLib::resetSaleCreatedByDistributions()`). Les ventes d'une date déjà passée
	 * se créent ici, livrées (`SaleLib::createResumedByDistributions()`). La tâche ne lit une date passée
	 * que si elle porte `salesResumed`, posé ici sur une date du jour ou passée : elle crée ce que le geste
	 * n'a pas pu créer, et les ventes d'une date du jour rétablie après son dernier passage.
	 *
	 * Leurs dates de boutique reviennent en ligne avec la fenêtre de commande qu'elles avaient
	 * (`updateShopDateStatusCollection()`). Les commandes de la boutique collective restent annulées :
	 * aucune ligne de contrat ne dit de les recréer, et le client en passe une nouvelle.
	 *
	 * L'AMAP avant les dates (`lockAmap()`), dans l'ordre de tous les gestes qui recomptent les
	 * échéances : une annulation de la même AMAP peut recompter au même moment celles des mêmes
	 * souscriptions, et chacun doit lire ce que l'autre a écrit.
	 *
	 * Seules les dates encore annulées sous ce verrou se rétablissent, la page ayant jugé
	 * `acceptRestore()` avant la transaction : un second rétablissement de la même date, parti de la
	 * même lecture, viderait de nouveau la marque des paniers que la passe des ventes a servis entre
	 * les deux, et la date se servirait deux fois.
	 *
	 * Avec `$notify`, il écrit à ceux que l'annulation avait prévenus (`fillNotifiedRestored()`).
	 *
	 * @return array{int, int} les commandes de la boutique que l'annulation avait emportées, et qui restent annulées (`SaleLib::countOrdersCanceledByDistributions()`), puis les e-mails envoyés
	 */
	public static function restoreCollection(\Collection $c, bool $notify = FALSE): array {

		$c->expects(['amap', 'shopDate']);

		$orders = 0;

		if($notify) {
			self::fillNotifiedRestored($c);
		}

		Distribution::model()->beginTransaction();

			self::lockAmap($c->first()['amap']);

			$cDistributionLocked = Distribution::model()
				->select(['id', 'status'])
				->whereId('IN', $c->getIds())
				->option('for-update')
				->getCollection(index: 'id');

			$c = $c->find(fn(Distribution $e) => (
				$cDistributionLocked->offsetExists($e['id']) and
				$cDistributionLocked[$e['id']]->acceptRestore()
			));

			if($c->notEmpty()) {

				// L'heure de l'annulation s'efface avec elle
				$orders = SaleLib::countOrdersCanceledByDistributions($c);

				self::updateStatusCollection($c, Distribution::ACTIVE);
				self::updateShopDateStatusCollection(self::lockShopDates($c), \shop\Date::INACTIVE, \shop\Date::ACTIVE);

				foreach($c as $e) {
					$e['cancelNotified'] = FALSE;
					$e['cancelMoved'] = NULL;
					$e['salesResumed'] = ($e['shopDate']['deliveryDate'] <= \Clock::date());
					self::update($e, ['cancelNotified', 'cancelMoved', 'salesResumed']);
				}

				SubscriptionDistributionLib::resetSaleCreatedByDistributions($c);

				SubscriptionPaymentLib::recalculateByDistributions($c);

			}

		Distribution::model()->commit();

		SaleLib::createResumedByDistributions($c->find(fn(Distribution $e) => $e['shopDate']['deliveryDate'] < \Clock::date()));

		$sent = 0;

		if($notify) {
			foreach($c as $e) {
				$sent += self::notifyRestored($e);
			}
		}

		return [$orders, $sent];

	}

	private static function notifyRestored(Distribution $e): int {

		$eStructureAmap = \structure\StructureLib::getById($e['amap']);

		return self::sendMoved($eStructureAmap, self::getRestoredMails($eStructureAmap, $e));

	}

	/**
	 * Ce que le rétablissement d'une distribution remet à `SendLib`, sous la forme de `getMovedMails()`.
	 *
	 * @return array<int, array{string, \selling\Customer, array}>
	 */
	public static function getRestoredMails(\structure\Structure $eStructureAmap, Distribution $e): array {

		$e->expects(['shopDate', 'cCustomerNotified', 'cCustomerOrderNotified', 'cProducerNotified', 'cSubscriptionDistributionLeft', 'subscriptionDistributionsNotified', 'subscriptionDistributionsProducer', 'ordersNotified', 'ordersProducer', 'dutiesNotified']);

		self::fillWithYear(new \Collection([$e]));

		$mails = [];

		$cCustomer = new \Collection()
			->mergeCollection($e['cCustomerNotified'], reindex: FALSE)
			->mergeCollection($e['cCustomerOrderNotified'], reindex: FALSE);

		foreach($cCustomer as $eCustomer) {
			$mails[] = [$eCustomer['email'], $eCustomer, MailUi::getDistributionRestoredMail(
				$eStructureAmap, $e, $eCustomer,
				basket: array_key_exists($eCustomer['id'], $e['subscriptionDistributionsNotified']),
				cSubscriptionDistributionShared: self::getSharedByCustomer($e, $eCustomer),
				cSubscriptionDistributionLeft: self::getLeftByCustomer($e, $eCustomer),
				orders: $e['ordersNotified'][$eCustomer['id']] ?? 0,
				duties: $e['dutiesNotified'][$eCustomer['id']] ?? 0
			)];
		}

		foreach($e['cProducerNotified'] as $eProducer) {
			$mails[] = [$eProducer['producer']['legalEmail'], new \selling\Customer(), MailUi::getDistributionRestoredProducerMail(
				$eStructureAmap, $eProducer, $e,
				basket: $e['subscriptionDistributionsProducer'][$eProducer['id']] !== [],
				orders: $e['ordersProducer'][$eProducer['id']] ?? 0
			)];
		}

		return $mails;

	}

	/**
	 * L'alerte au bureau est partie pour cette date : la marque qui l'empêche de repartir la nuit
	 * suivante, la passe retenant une fenêtre et non le seul jour du délai.
	 *
	 * Elle se pose **après** l'envoi et jamais avant : un envoi qui échoue laisse la date à `NULL`,
	 * et la nuit suivante la reprend.
	 */
	public static function markDutyAlerted(Distribution $e): void {

		$e['dutyAlertEmailedAt'] = \Clock::datetime();

		self::update($e, ['dutyAlertEmailedAt']);

	}

	/**
	 * Réserve l'envoi de ce qui reste à régler pour cette date, et dit si c'est cette passe qui l'a
	 * réservé. À l'inverse de `markDutyAlerted()`, la marque se pose **avant** l'envoi : l'`UPDATE`
	 * gardé par `paymentEmailedAt IS NULL` est atomique, et de deux passes simultanées une seule touche
	 * la ligne. Un envoi qui échoue ensuite est perdu plutôt que doublé (G9-31, H6 et H10).
	 */
	public static function reservePaymentEmail(Distribution $e): bool {

		$e->expects(['id']);

		$e['paymentEmailedAt'] = \Clock::datetime();

		return (Distribution::model()
			->select(['paymentEmailedAt'])
			->wherePaymentEmailedAt(NULL)
			->update($e) === 1);

	}

	/**
	 * Réserve l'e-mail de la distribution pour cette date, et dit si c'est cette passe qui l'a réservé,
	 * sur le modèle de `reservePaymentEmail()` et pour la même raison.
	 */
	public static function reserveDistributionEmail(Distribution $e): bool {

		$e->expects(['id']);

		$e['distributionEmailedAt'] = \Clock::datetime();

		return (Distribution::model()
			->select(['distributionEmailedAt'])
			->whereDistributionEmailedAt(NULL)
			->update($e) === 1);

	}

	/**
	 * Réserve la relance de ce qui reste impayé après cette date, et dit si c'est cette passe qui l'a
	 * réservée, sur le modèle de `reservePaymentEmail()` et pour la même raison.
	 */
	public static function reserveUnpaidEmail(Distribution $e): bool {

		$e->expects(['id']);

		$e['unpaidEmailedAt'] = \Clock::datetime();

		return (Distribution::model()
			->select(['unpaidEmailedAt'])
			->whereUnpaidEmailedAt(NULL)
			->update($e) === 1);

	}

}
?>

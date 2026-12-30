<?php
namespace amap;

/**
 * Les dates qu'un contrat écarte parmi celles que son producteur tient dans sa période.
 *
 * Le calendrier d'un contrat reste calculé (`ContractLib::getDistributionsByContract()`), et ce Lib
 * n'en retient que les exceptions. Un contrat sans ligne livre toutes les dates tenues de sa période,
 * celles que le producteur tiendra plus tard comprises, ce qui garde intacts les contrats d'avant
 * ces lignes, sauf un autre jour de distribution que les siens. Un contrat qui en a au moins une porte
 * une sélection : une date tenue ensuite y entre écartée (`excludeHeldLater()`), sauf un jour de
 * distribution que le contrat suit en entier (`getWeekdaysAccepted()`).
 *
 * ⚠️ Aucune ligne de souscription ne porte jamais une date écartée, et c'est ce qui laisse les
 * ventes, la feuille et le montant lire les lignes sans rien savoir d'ici. Le choix ne s'écrit que
 * sur un brouillon, qui n'a pas de souscription (`synchronizeByContract()`), et sur un contrat publié
 * la seule ligne écrite porte une date qui devient tenue dans la même transaction, donc sans aucune
 * ligne de souscription.
 *
 * Une date rendue par le producteur garde sa ligne, inerte : sa désignation partie, elle sort de
 * tous les calendriers, et la ligne garde le contrat dans le régime de la sélection. Reprise, la date
 * y revient écartée.
 */
class ContractExclusionLib extends ContractExclusionCrud {

	/**
	 * `contract` vient de la page, jamais de l'entrée. Il n'y a pas d'update : une date est écartée
	 * ou non.
	 */
	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['distribution'];
	}

	/**
	 * Les dates écartées de chaque contrat, en ids de distribution, indexées par contrat, en une
	 * lecture pour toute la liste. Un contrat sans ligne reçoit une liste vide.
	 *
	 * @return array<int, int[]>
	 */
	public static function getByContracts(\Collection $cContract): array {

		$distributions = array_fill_keys($cContract->getIds(), []);

		if($cContract->empty()) {
			return $distributions;
		}

		$cContractExclusion = ContractExclusion::model()
			->select(['contract', 'distribution'])
			->whereContract('IN', $cContract)
			->getCollection();

		foreach($cContractExclusion as $eContractExclusion) {
			$distributions[$eContractExclusion['contract']['id']][] = $eContractExclusion['distribution']['id'];
		}

		return $distributions;

	}

	/**
	 * Un contrat que la marche de création n'a pas encore écrit n'a aucune date écartée.
	 *
	 * @return int[]
	 */
	public static function getByContract(Contract $eContract): array {

		if($eContract->exists() === FALSE) {
			return [];
		}

		return self::getByContracts(new \Collection([$eContract]))[$eContract['id']];

	}

	/**
	 * Les dates que la marche « La période » écarte, lues sur ce qu'elle a montré : chaque case du
	 * calendrier poste son id dans `distributionsShown`, et cochée dans `distributions`. Une date montrée
	 * et non cochée est écartée, chacune jugée par l'étape `held` de `ContractExclusion::properties()`
	 * contre les dates que le producteur tient dans la période **construite** du contrat : l'appelant
	 * construit `startAt` et `endAt` avant, et `$cDistributionHeld` est la liste qu'il a lue pour le
	 * calendrier (`DistributionHolderLib::getUpcomingByProducer()`).
	 *
	 * Pose sur le contrat ce que `synchronizeByContract()` écrit : `cDistributionShown`, les dates
	 * tenues de la période que la marche a montrées, et `cDistributionExcluded`, celles qu'elle écarte.
	 * Une date que le formulaire n'a pas montrée, tenue après son affichage, garde la règle du contrat
	 * (`excludeHeldLater()`). Sans aucune case postée, rien ne change.
	 *
	 * Un contrat qui écarterait toutes les dates tenues de sa période est refusé
	 * (`Contract::distributionsNone`). Même forme que `DistributionHolderLib::prepareDistributions()` :
	 * un refus laisse la liste incomplète, et c'est le `FailWatch` de l'appelant qui arrête avant toute
	 * écriture.
	 */
	public static function prepareByInput(Contract $eContract, \Collection $cDistributionHeld, array $input): void {

		$eContract->expects(['startAt', 'endAt']);

		// Indexées par identifiant, que l'étape `held` cherche.
		$cDistributionPeriod = ContractLib::getHeldByPeriod($cDistributionHeld, $eContract['startAt'], $eContract['endAt'])->find(indexByKey: 'id', clone: FALSE);

		$eContract['cDistributionShown'] = new \Collection();
		$eContract['cDistributionExcluded'] = new \Collection();

		$distributionsShown = self::getPosted($input, 'distributionsShown');
		$distributionsChecked = self::getPosted($input, 'distributions');

		if($distributionsShown === NULL or $distributionsChecked === NULL) {
			return;
		}

		$eContract['cDistributionShown'] = $cDistributionPeriod->find(fn(Distribution $eDistribution) => in_array($eDistribution['id'], $distributionsShown, TRUE));

		foreach(array_diff($distributionsShown, $distributionsChecked) as $distribution) {

			$l = new \PropertyList('create');

			// Les cases partagent un seul champ : un refus se pose sur le groupe.
			$l->setWrapper(fn(string $property): string => 'distributions');

			$eContractExclusion = new ContractExclusion(['cDistributionHeld' => $cDistributionPeriod]);
			$eContractExclusion->build(self::getPropertiesCreate(), ['distribution' => $distribution], $l);

			if($l->getInvalid() !== []) {
				continue;
			}

			$eContract['cDistributionExcluded'][$eContractExclusion['distribution']['id']] = $eContractExclusion['distribution'];

		}

		if(
			$cDistributionPeriod->notEmpty() and
			array_diff($cDistributionPeriod->getIds(), self::getExcludedByInput($eContract)) === []
		) {
			Contract::fail('distributionsNone', wrapper: 'distributions');
		}

	}

	/**
	 * Les dates que le contrat écartera une fois la marche écrite (`synchronizeByContract()`), sur ce
	 * que `prepareByInput()` a posé : celles qu'il écarte déjà et que la marche n'a pas montrées, et
	 * celles qu'elle écarte. Une ligne hors de la période, que l'écriture retire, n'y change rien :
	 * aucune distribution de la période ne la porte.
	 *
	 * @return int[]
	 */
	public static function getExcludedByInput(Contract $eContract): array {

		$eContract->expects(['cDistributionShown', 'cDistributionExcluded']);

		return array_values(array_unique(array_merge(
			array_diff(self::getByContract($eContract), $eContract['cDistributionShown']->getIds()),
			$eContract['cDistributionExcluded']->getIds()
		)));

	}

	/**
	 * Les ids d'une liste de cases, en entiers, ou NULL quand une valeur n'est pas un nombre : un POST
	 * forgé peut imbriquer un cran de plus, et le cast élément rendrait alors la chaine « Array » après
	 * un `Warning` qui casse la réponse. Une liste absente est vide.
	 *
	 * @return ?int[]
	 */
	private static function getPosted(array $input, string $name): ?array {

		$values = $input[$name] ?? [];

		if(is_array($values) === FALSE) {
			$values = [$values];
		}

		foreach($values as $value) {

			if(is_scalar($value) === FALSE or ctype_digit((string)$value) === FALSE) {
				ContractExclusion::fail('distribution.check', wrapper: 'distributions');
				return NULL;
			}

		}

		return array_values(array_unique(array_map(intval(...), $values)));

	}

	/**
	 * Aligne les dates écartées d'un brouillon sur ce que la marche a posé (`prepareByInput()`). Une
	 * date montrée est écartée ou non selon sa case ; une date que la marche n'a pas montrée garde sa
	 * ligne, sauf hors de la période : une date tenue après l'affichage, qu'`excludeHeldLater()` a pu
	 * écarter entre-temps, ne rentre donc pas au contrat sans avoir été vue, et une date rendue garde sa
	 * ligne inerte.
	 *
	 * L'état se relit sous verrou dans la transaction (`ContractLib::lockDraft()`) : un contrat publié
	 * entre la porte et l'écriture a des souscriptions, dont les lignes peuvent porter la date qu'on
	 * écarterait.
	 */
	public static function synchronizeByContract(Contract $eContract): void {

		$eContract->expects(['startAt', 'endAt', 'cDistributionShown', 'cDistributionExcluded']);

		ContractExclusion::model()->beginTransaction();

			ContractLib::lockDraft($eContract, 'acceptUpdatePeriod');

			$cContractExclusion = ContractExclusion::model()
				->select([
					'id',
					'distribution' => ['shopDate' => ['deliveryDate']]
				])
				->whereContract($eContract)
				->getCollection();

			$distributionsKept = [];

			foreach($cContractExclusion as $eContractExclusion) {

				$eDistribution = $eContractExclusion['distribution'];
				$deliveryDate = $eDistribution['shopDate']['deliveryDate'];

				if($eContract['cDistributionExcluded']->offsetExists($eDistribution['id'])) {
					$distributionsKept[] = $eDistribution['id'];
				} else if(
					$eContract['cDistributionShown']->offsetExists($eDistribution['id']) or
					$deliveryDate < $eContract['startAt'] or
					$deliveryDate > $eContract['endAt']
				) {
					self::delete($eContractExclusion);
				}

			}

			foreach($eContract['cDistributionExcluded'] as $eDistribution) {

				if(in_array($eDistribution['id'], $distributionsKept, TRUE) === FALSE) {

					self::create(new ContractExclusion([
						'contract' => $eContract,
						'distribution' => $eDistribution
					]));

				}

			}

		ContractExclusion::model()->commit();

	}

	/**
	 * Écarte les dates que le producteur vient de tenir de chaque contrat qui porte déjà une sélection,
	 * dans la période du contrat, quel que soit son état : un brouillon qui a écarté une date a fait un
	 * choix que la date neuve ne doit pas défaire, comme un contrat publié. Un contrat sans ligne suit
	 * toutes les dates, et reçoit la date neuve. Quand l'AMAP distribue plusieurs jours, un contrat ne reçoit
	 * que les dates neuves des jours qu'il livre (`getWeekdaysAccepted()`) : le producteur du mardi qui prend
	 * aussi les vendredis ne les met pas dans son contrat du mardi.
	 *
	 * `$isHost` pour la date qui accueille une livraison reportée : elle remplace une date du contrat, et y entre
	 * quel que soit son jour, sauf dans un contrat qui porte une sélection.
	 *
	 * Appelée par les deux gestes qui font naitre une désignation, dans leur transaction et sous le
	 * verrou des contrats du producteur (`SubscriptionLib::lockContractsByProducer()`) :
	 * `DistributionHolderLib::synchronizeByProducer()` et `DistributionHolderLib::postponeDelivery()`.
	 * La date et sa ligne naissent ensemble, donc aucune souscription ne voit la date sans elle.
	 *
	 * Les contrats puis leurs dates écartées sont lus en `for-update`, chacun par sa propre lecture :
	 * une lecture verrouillante rend la dernière version validée de chaque table qu'elle lit, alors
	 * qu'un `EXISTS` dans la lecture des contrats lirait l'instantané de la transaction. InnoDB fige
	 * cet instantané à la première lecture cohérente de la transaction, qui peut précéder le verrou. Le
	 * verrou du contrat est celui que prend `ContractLib::lockDraft()` : une sélection écrite par
	 * `synchronizeByContract()` est donc validée avant cette lecture, ou attend la fin du geste.
	 */
	public static function excludeHeldLater(Producer $eProducer, \Collection $cDistributionCreated, bool $isHost = FALSE): void {

		if($cDistributionCreated->empty()) {
			return;
		}

		$cDistribution = Distribution::model()
			->select(['id', 'shopDate' => ['deliveryDate']])
			->whereId('IN', $cDistributionCreated)
			->getCollection();

		$dates = [];

		foreach($cDistribution as $eDistribution) {
			$dates[] = $eDistribution['shopDate']['deliveryDate'];
		}

		$cContract = Contract::model()
			->select(['id', 'startAt', 'endAt'])
			->whereProducer($eProducer)
			->where('m1.startAt', '<=', max($dates))
			->where('m1.endAt', '>=', min($dates))
			->option('for-update')
			->getCollection();

		if($cContract->empty()) {
			return;
		}

		$contractsWithSelection = ContractExclusion::model()
			->select(['contract'])
			->whereContract('IN', $cContract)
			->option('for-update')
			->getColumn('contract')
			->getIds();

		$weekdays = ConfigurationLib::getWeekdaysByStructure($eProducer['amap']);

		if($contractsWithSelection === [] and ($isHost or count($weekdays) < 2)) {
			return;
		}

		$cDistributionHolder = DistributionHolder::model()
			->select(['status', 'distribution' => ['id', 'shopDate' => ['deliveryDate']]])
			->whereProducer($eProducer)
			->whereStatus('IN', DistributionHolder::getStatusesDesignated())
			->where('distribution', 'NOT IN', $cDistributionCreated)
			->option('for-update')
			->getCollection();

		foreach($cContract as $eContract) {

			$hasSelection = in_array($eContract['id'], $contractsWithSelection, TRUE);

			if($isHost and $hasSelection === FALSE) {
				continue;
			}

			$weekdaysAccepted = self::getWeekdaysAccepted($eContract, $cDistributionHolder, $weekdays, $hasSelection);

			foreach($cDistribution as $eDistribution) {

				$deliveryDate = $eDistribution['shopDate']['deliveryDate'];

				if(
					$deliveryDate >= $eContract['startAt'] and
					$deliveryDate <= $eContract['endAt'] and
					in_array(Configuration::getWeekdayOf($deliveryDate, $weekdays), $weekdaysAccepted, TRUE) === FALSE
				) {

					self::create(new ContractExclusion([
						'contract' => $eContract,
						'distribution' => $eDistribution
					]));

				}

			}

		}

	}

	/**
	 * Les jours de distribution dont un contrat reçoit les dates neuves.
	 *
	 * Sans sélection (`$hasSelection`), ce sont les jours qu'il livre, et tous tant qu'il n'a aucune date. Avec une
	 * sélection, ce sont ces mêmes jours quand il en écarte d'autres en entier : c'est le contrat du vendredi d'un
	 * producteur qui livre le mardi et le vendredi. Aucun dès qu'un jour a une date livrée et une date écartée, ou
	 * qu'aucun jour n'est écarté en entier : la sélection s'est faite date par date.
	 *
	 * Un mardi reporté au vendredi ne fait pas du vendredi un jour du contrat. Rien ne garde la date d'accueil d'un
	 * report que personne n'attendait : un jour qui n'a pas plus de dates que le contrat n'en a de reportées aux
	 * autres jours ne compte donc pas parmi les siens.
	 *
	 * @return int[]
	 */
	private static function getWeekdaysAccepted(Contract $eContract, \Collection $cDistributionHolder, array $weekdays, bool $hasSelection): array {

		$distributionsExcluded = $hasSelection ? self::getByContract($eContract) : [];

		$served = [];
		$excluded = [];
		$postponed = [];

		foreach($cDistributionHolder as $eDistributionHolder) {

			$eDistribution = $eDistributionHolder['distribution'];
			$deliveryDate = $eDistribution['shopDate']['deliveryDate'];

			if($deliveryDate < $eContract['startAt'] or $deliveryDate > $eContract['endAt']) {
				continue;
			}

			$weekday = Configuration::getWeekdayOf($deliveryDate, $weekdays);

			if(in_array($eDistribution['id'], $distributionsExcluded, TRUE)) {
				$excluded[$weekday] = $weekday;
				continue;
			}

			$served[$weekday] = ($served[$weekday] ?? 0) + 1;

			if($eDistributionHolder['status'] === DistributionHolder::POSTPONED) {
				$postponed[$weekday] = ($postponed[$weekday] ?? 0) + 1;
			}

		}

		if($hasSelection and ($excluded === [] or array_intersect_key($served, $excluded) !== [])) {
			return [];
		}

		$weekdaysServed = array_keys(array_filter(
			$served,
			fn(int $count, int $weekday) => $count > array_sum($postponed) - ($postponed[$weekday] ?? 0),
			ARRAY_FILTER_USE_BOTH
		));

		if($hasSelection === FALSE and $weekdaysServed === []) {
			return $weekdays;
		}

		return $weekdaysServed;

	}

	/**
	 * Un brouillon qui part emporte ses dates écartées, dans la transaction de `ContractLib::delete()` et
	 * sous le verrou qu'elle prend d'abord sur le contrat (`ContractLib::lockDraft()`).
	 */
	public static function deleteByContract(Contract $eContract): void {

		$cContractExclusion = ContractExclusion::model()
			->select(['id'])
			->whereContract($eContract)
			->getCollection();

		foreach($cContractExclusion as $eContractExclusion) {
			self::delete($eContractExclusion);
		}

	}

	/** Une distribution supprimée sort des contrats qui l'écartaient (`DistributionLib::deleteEmptyCollection()`). */
	public static function deleteByDistributions(\Collection $cDistribution): void {

		$cContractExclusion = ContractExclusion::model()
			->select(['id'])
			->whereDistribution('IN', $cDistribution)
			->getCollection();

		foreach($cContractExclusion as $eContractExclusion) {
			self::delete($eContractExclusion);
		}

	}

	/**
	 * Un doublon n'est pas une erreur : la date est déjà écartée, ce que `UNIQUE(contract,
	 * distribution)` garantit, et une date rendue puis reprise retrouve la ligne qu'elle avait.
	 */
	public static function create(ContractExclusion $e): void {

		$e->expects(['contract', 'distribution']);

		try {
			parent::create($e);
		} catch(\DuplicateException) {
		}

	}

}
?>

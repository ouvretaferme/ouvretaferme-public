<?php
namespace amap;

class ProducerLib extends ProducerCrud {

	/**
	 * Les écrans d'où s'ouvre le panneau des dates (`DistributionUi::updateHolder()`), que la réponse
	 * de l'enregistrement redessine chacun à sa façon. Toute autre valeur vaut la fiche du bureau.
	 */
	const HOLDER_ORIGINS = ['dashboard', 'distributions', 'producer', 'tunnel'];

	/** Ce qui retient une AMAP que rien ne retient (`getServingByAmaps()`). */
	const SERVING_NONE = ['subscriptions' => 0, 'orders' => 0, 'until' => NULL, 'unpaid' => FALSE];

	// Qui agit sur la page d'un élément (`readByElement()`)
	const ACTOR_ANY = 'any';
	const ACTOR_LINK = 'link';
	const ACTOR_CUSTOMER = 'customer';

	/**
	 * Le chemin de chaque élément de l'AMAP jusqu'au rattachement qui porte ses deux structures (`getSidesById()`).
	 */
	const ELEMENT_PATHS = [
		'amap\\Producer' => [],
		'amap\\Contract' => ['producer'],
		'amap\\Referent' => ['producer'],
		'amap\\ContractProduct' => ['contract', 'producer'],
		'amap\\ContractWaiting' => ['contract', 'producer'],
		'amap\\Subscription' => ['contract', 'producer'],
		'amap\\SubscriptionDistribution' => ['subscription', 'contract', 'producer'],
		'amap\\SubscriptionPayment' => ['subscription', 'contract', 'producer'],
		'amap\\SubscriptionRequest' => ['subscription', 'contract', 'producer'],
		'amap\\SubscriptionInvitation' => ['subscription', 'contract', 'producer'],
	];

	private static array $cProducerByProducer = [];

	// L'état de chaque structure qui livre, par identifiant de structure (`isMemorizedProducerActive()`)
	private static array $activeByStructure = [];

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['producer'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['description', 'absenceBy', 'contentAnnouncedDays', 'emailSubscription'];
	}

	/**
	 * Le rythme et sa période, que le panneau « Choisir les dates » de la fiche pose avec les dates
	 * tenues (`page/producer.p.php`, `doUpdateHolder`). Seule liste à les construire : les réglages
	 * du producteur ne les touchent pas, c'est le bureau qui les retient.
	 */
	public static function getPropertiesDates(): array {
		return ['datesFrequency', 'datesStartAt', 'datesEndAt'];
	}

	/**
	 * Le calendrier des points actifs d'un collectif, à plat et indexé par identifiant.
	 *
	 * ⚠️ `PointLib::getByStructure()` range ses points par type (`index: ['type', NULL]`), ce qui sert
	 * une liste de choix et non une question d'appartenance.
	 */
	public static function getPointsByAmap(\structure\Structure $eStructureAmap): \Collection {

		$eStructureAmap->expects(['id']);

		$cPoint = new \Collection();

		foreach(\shop\PointLib::getByStructure($eStructureAmap) as $cPointType) {
			foreach($cPointType as $ePoint) {
				$cPoint[$ePoint['id']] = $ePoint;
			}
		}

		return $cPoint;

	}

	/**
	 * La sélection du producteur est explicite, comme celle de la fiche publique
	 * (`structure/page/profile.p.php`) : `Structure::getSelection()` ferait descendre le SIRET,
	 * l'adresse légale et une entrée paresseuse dont la closure ouvre la base de la ferme.
	 *
	 * Un producteur qui ne fait plus partie de l'AMAP n'a plus de fiche. `$archived` le rend aux pages
	 * de ses contrats et de ses souscriptions, que le bureau suit jusqu'à leur terme.
	 */
	public static function getByAmapAndId(\structure\Structure $eStructureAmap, mixed $id, bool $archived = FALSE): Producer {

		$eStructureAmap->expects(['id']);

		if(empty($id)) {
			return new Producer();
		}

		return Producer::model()
			->select(
				Producer::model()->getProperties() + [
					'amap' => ['type', 'status'],
					'producer' => [
						'name', 'logo', 'defaultLogo', 'banner', 'description', 'legalCity',
						'startedAt', 'organic', 'url', 'type', 'producerType', 'status'
					],
					// Le nom de qui a demandé à gérer les contrats, ou retiré l'autorisation, que la fiche dit, et
					// jamais son adresse.
					'manageRequestedBy' => ['firstName', 'lastName'],
					'manageAnsweredBy' => ['firstName', 'lastName']
				]
			)
			->whereAmap($eStructureAmap)
			->whereStatus(Producer::ACTIVE, if: $archived === FALSE)
			->whereId($id)
			->get();

	}

	/**
	 * Les producteurs d'une AMAP, actifs par défaut.
	 *
	 * Le paramètre sert au seul onglet « Retirés » : tous les autres appelants gardent le
	 * défaut, et une lecture qui ne demande rien ne montre que ce qui se propose aujourd'hui.
	 *
	 * `$properties` sert la publication sur un site : les colonnes qu'un visiteur anonyme fait lire
	 * se décident à l'appel, la sélection complète restant le défaut.
	 */
	public static function getByAmap(\structure\Structure $eStructure, string $status = Producer::ACTIVE, array $properties = []): \Collection {

		$eStructure->expects(['id']);

		return Producer::model()
			->select($properties ?: Producer::getSelection())
			->whereAmap($eStructure)
			->whereStatus($status)
			->getCollection()
			->sort(['producer' => ['name']], natural: TRUE);

	}

	/**
	 * Pose sur chaque membre de l'AMAP les producteurs actifs qu'il tient (`cProducer`), et dit si l'un
	 * d'eux en tient un.
	 */
	public static function fillMembers(\structure\Structure $eStructure, \Collection $ccMember): bool {

		$cProducer = self::getByAmap($eStructure);
		$found = FALSE;

		foreach($ccMember as $cMember) {
			foreach($cMember as $eMember) {

				$eMember['cProducer'] = $cProducer->find(fn(Producer $eProducer) => $eProducer['user']->is($eMember['user']));

				if($eMember['cProducer']->notEmpty()) {
					$found = TRUE;
				}

			}
		}

		return $found;

	}

	/**
	 * Les producteurs actifs d'une AMAP qui annoncent le contenu de leurs paniers après le départ de
	 * l'e-mail de la distribution, envoyé `$days` jours avant elle : leurs adhérents ne le liront pas
	 * dans l'e-mail. Aucun quand l'e-mail est éteint.
	 */
	public static function getByAmapAnnouncingAfter(\structure\Structure $eStructure, ?int $days): \Collection {

		$eStructure->expects(['id']);

		if($days === NULL) {
			return new \Collection();
		}

		return self::getByAmap($eStructure, properties: ['id', 'contentAnnouncedDays', 'producer' => ['name']])
			->find(fn(Producer $eProducer) => ($eProducer['contentAnnouncedDays'] !== NULL and $eProducer['contentAnnouncedDays'] < $days));

	}

	/**
	 * Les producteurs qui livrent encore cette AMAP : les actifs, et les retirés qui doivent encore un
	 * panier ou une commande (`getOwingSql()`). C'est la lecture de ce qui est dû, souscriptions, ventes et chèques,
	 * quand `getByAmap()` reste celle de ce qui se propose.
	 */
	public static function getDeliveringByAmap(\structure\Structure $eStructure, array $properties = []): \Collection {

		$eStructure->expects(['id']);

		return Producer::model()
			->select($properties ?: Producer::getSelection())
			->whereAmap($eStructure)
			->where(self::getDeliveringSql('m1'))
			->getCollection(index: 'id')
			->sort(['producer' => ['name']], natural: TRUE);

	}

	/**
	 * Combien de producteurs livrent encore cette AMAP, comme `getDeliveringByAmap()` les lit : le compte
	 * de la liste « En activité » du bureau, que le filtre porte quel que soit l'onglet ouvert.
	 */
	public static function countDeliveringByAmap(\structure\Structure $eStructure): int {

		$eStructure->expects(['id']);

		return Producer::model()
			->whereAmap($eStructure)
			->where(self::getDeliveringSql('m1'))
			->count();

	}

	/**
	 * Les anciens producteurs de cette AMAP : sortis, et qui ne lui doivent plus aucune livraison. Avec
	 * `getDeliveringByAmap()`, chaque rattachement est dans une liste du bureau et une seule.
	 */
	public static function getFormerByAmap(\structure\Structure $eStructure): \Collection {

		$eStructure->expects(['id']);

		return Producer::model()
			->select(Producer::getSelection())
			->whereAmap($eStructure)
			->where(new \Sql('NOT '.self::getDeliveringSql('m1')))
			->getCollection()
			->sort(['producer' => ['name']], natural: TRUE);

	}

	/**
	 * Le compte de chaque liste du bureau, `getDeliveringByAmap()` puis `getFormerByAmap()`, sous l'état
	 * qui la nomme dans l'adresse. `getCountsByAmap()` compte, lui, par état du rattachement.
	 */
	public static function getListCountsByAmap(\structure\Structure $eStructure): array {

		$delivering = self::countDeliveringByAmap($eStructure);

		return [
			Producer::ACTIVE => $delivering,
			Producer::ARCHIVED => array_sum(self::getCountsByAmap($eStructure)) - $delivering
		];

	}

	/**
	 * La condition de `getDeliveringByAmap()`, sur le rattachement d'alias `$alias` de la requête qui la
	 * pose.
	 */
	public static function getDeliveringSql(string $alias): \Sql {

		return new \Sql('('.$alias.'.status = '.Producer::model()->format(Producer::ACTIVE).' OR '.self::getOwingSql($alias.'.id').')');

	}

	/**
	 * Vrai quand le rattachement `$producer`, une colonne de la requête qui cite, doit encore un panier
	 * (`selectBasketsDue()`) ou une commande de la boutique (`selectOrdersDue()`) à partir d'aujourd'hui.
	 *
	 * Le retrait d'un producteur ne touche à aucune souscription (`archive()`) : celles que le bureau
	 * garde courent jusqu'à leur fin ou jusqu'à ce qu'il les résilie, et celles qu'il annule au retrait
	 * ne s'arrêtent qu'à l'accord du producteur. Ce qu'un retiré doit encore se lit donc sur les souscriptions, jamais sur son statut.
	 */
	public static function getOwingSql(string $producer): \Sql {

		$baskets = self::selectBasketsDue('s')
			->where('s3.producer', new \Sql($producer))
			->existsSql();

		$orders = self::selectOrdersDue(nested: TRUE)
			->where('s1.id', new \Sql($producer))
			->existsSql();

		return new \Sql('('.$baskets.' OR '.$orders.')');

	}

	/** Le contrat doit-il encore un panier ? Son archivage n'arrête pas ses livraisons. */
	public static function isServingContract(Contract $eContract): bool {

		return self::selectBasketsDue('m')
			->where('m2.contract', $eContract)
			->exists();

	}

	/**
	 * Les paniers encore dus à partir d'aujourd'hui, sur les lignes des souscriptions engagées, pour une
	 * requête dont les tables s'appellent `$alias` suivi de leur rang : `{$alias}3.producer` est le
	 * rattachement qui les doit.
	 *
	 * Un panier se lit à sa date de livraison (`getBasketDateSql()`) et non à la fin de la souscription
	 * (`endAt`), qui reste celle du contrat quand l'adhérent ne prend pas les dernières dates : la
	 * dette s'éteint avec le dernier panier, et le producteur sorti passe ce jour-là parmi les anciens
	 * (`getFormerByAmap()`).
	 */
	private static function selectBasketsDue(string $alias): SubscriptionDistributionModel {

		return self::selectBaskets($alias)
			->where(self::getBasketDateSql($alias).' >= '.\shop\Date::model()->format(\Clock::date()));

	}

	/**
	 * Vrai quand le rattachement `$producer`, une colonne de la requête qui cite, a sur l'une de ces dates un panier
	 * dont la vente n'est pas née : la date passée que le bureau rétablit sert aussi les paniers d'un producteur sorti
	 * depuis, qui ne doit plus rien à venir (`SaleLib::createResumedByDistributions()`).
	 */
	public static function getUnsoldSql(string $producer, \Collection $cDistribution): \Sql {

		return self::selectBaskets('s')
			->where('s3.producer', new \Sql($producer))
			->where('s1.saleCreatedAt', NULL)
			->where(new \Sql('IF(s1.postponedTo IS NULL, s1.distribution, s1.postponedTo)'), 'IN', $cDistribution)
			->where(self::getBasketDateSql('s').' IS NOT NULL')
			->existsSql();

	}

	/** Les lignes des souscriptions engagées, sur les jointures que lit `getBasketDateSql()`. */
	private static function selectBaskets(string $alias): SubscriptionDistributionModel {

		return new SubscriptionDistributionModel()
			->join(new SubscriptionModel(), $alias.'1.subscription = '.$alias.'2.id AND '.$alias.'2.status != '.Subscription::model()->format(Subscription::DRAFT))
			->join(new ContractModel(), $alias.'2.contract = '.$alias.'3.id')
			->join(new DistributionModel(), $alias.'1.distribution = '.$alias.'4.id')
			->join(new \shop\DateModel(), $alias.'4.shopDate = '.$alias.'5.id')
			->join(new DistributionModel(), $alias.'1.postponedTo = '.$alias.'6.id', 'LEFT')
			->join(new \shop\DateModel(), $alias.'6.shopDate = '.$alias.'7.id', 'LEFT')
			->join(new DistributionHolderModel(), $alias.'8.distribution = '.$alias.'1.distribution AND '.$alias.'8.producer = '.$alias.'3.producer', 'LEFT')
			->where($alias.'1.status', '!=', SubscriptionDistribution::DEDUCTED);

	}

	/**
	 * Les rattachements qui ont une commande de la boutique à livrer à partir d'aujourd'hui, une ligne par
	 * article, d'où le `COUNT(DISTINCT)` de qui les compte. Une commande est ce que
	 * `SaleLib::getOrdersByShopDates()` rend.
	 *
	 * Elle est due comme un panier (décidé le 2026-12-24) : le client vient la chercher ce jour-là, que son
	 * producteur soit encore de l'AMAP ou non. Celui qui ne la livre pas annule ou reporte sa livraison, ce
	 * qui prévient le client.
	 */
	private static function selectOrdersDue(bool $nested = FALSE): ProducerModel {

		// Dans une sous-requête (`existsSql()`), les tables s'écrivent en `s`, comme celles de `selectBasketsDue()`
		$alias = $nested ? 's' : 'm';

		return new ProducerModel()
			->join(new DistributionModel(), $alias.'2.amap = '.$alias.'1.amap')
			->join(new \shop\DateModel(), $alias.'2.shopDate = '.$alias.'3.id AND '.$alias.'3.deliveryDate >= '.\shop\Date::model()->format(\Clock::date()))
			->join(new \selling\SaleModel(), $alias.'4.shopDate = '.$alias.'3.id AND '.$alias.'4.structure = '.$alias.'1.producer')
			->join(new \selling\ItemModel(), $alias.'5.sale = '.$alias.'4.id AND '.$alias.'5.subscription IS NULL')
			->where($alias.'4.profile', '!=', \selling\Sale::SHARED)
			->where($alias.'4.preparationStatus', 'IN', [\selling\Sale::CONFIRMED, \selling\Sale::PREPARED]);

	}

	/**
	 * Le jour où la ligne d'alias `{$alias}1` livre son panier, sur les jointures de
	 * `selectBasketsDue()` : la date d'accueil d'un panier reporté, que la feuille sert ce jour-là
	 * (`SubscriptionDistributionLib::getTwoPasses()`), sa propre date pour un panier retenu, aucune
	 * pour une absence que rien ne reporte. Un panier déduit garde sa date d'accueil pour la trace :
	 * `selectBasketsDue()` l'écarte avant.
	 *
	 * Un panier retenu d'une date que le bureau a annulée, ou dont le producteur a annulé sa livraison
	 * (`{$alias}8`), n'a aucun jour non plus : l'annulation sort la date du contrat sans toucher à la
	 * ligne, qui reste `KEPT` (`DistributionLib::cancelCollection()`,
	 * `DistributionHolderLib::cancelDelivery()`), et un producteur retiré dont c'était le dernier
	 * panier ne livre plus rien.
	 *
	 * Un panier reporté n'a son jour d'accueil que si sa ligne d'origine est au contrat, la règle que la
	 * feuille applique à sa seconde passe (`SubscriptionDistributionLib::applyInContract()`) : la date
	 * d'origine dans la période du contrat, et tenue (`DistributionHolder::getInContractSql()`), ou
	 * quittée par l'adhérent qui a déplacé son panier (`SubscriptionDistribution::isMoved()`). Elle
	 * s'écrit ici sur les jointures de `selectBasketsDue()`, qui portent déjà la date d'origine, le
	 * contrat et la désignation : la citation de la feuille (`getInContractExistsSql()`) les
	 * rejoindrait pour chaque ligne. Une ligne sans désignation (`{$alias}8` à gauche) rend la
	 * condition `NULL`, donc aucun jour, comme la jointure de la feuille.
	 */
	private static function getBasketDateSql(string $alias): string {

		$kept = $alias.'1.status = '.SubscriptionDistribution::model()->format(SubscriptionDistribution::KEPT).
			' AND '.$alias.'4.status = '.Distribution::model()->format(Distribution::ACTIVE).
			' AND ('.$alias.'8.id IS NULL OR '.$alias.'8.status != '.DistributionHolder::model()->format(DistributionHolder::CANCELED).')';

		$inContract = $alias.'5.deliveryDate BETWEEN '.$alias.'3.startAt AND '.$alias.'3.endAt'.
			' AND ('.DistributionHolder::getInContractSql($alias.'4', $alias.'8').' OR '.SubscriptionDistribution::getMovedSql($alias.'1').')';

		return 'IF('.$alias.'1.postponedTo IS NULL, IF('.$kept.', '.$alias.'5.deliveryDate, NULL), IF('.$inContract.', '.$alias.'7.deliveryDate, NULL))';

	}

	/**
	 * Combien de producteurs dans chaque état, en une requête.
	 *
	 * L'onglet se cache tant qu'aucun producteur n'est parti : il lui faut donc le compte **avant**
	 * de savoir s'il s'affiche, et compter la collection obligerait à lire les deux listes pour n'en
	 * montrer qu'une. Les deux clés sont toujours posées, à zéro s'il le faut : un écran qui teste
	 * `> 0` n'a pas à se demander si la clé existe.
	 */
	public static function getCountsByAmap(\structure\Structure $eStructure): array {

		$eStructure->expects(['id']);

		// ⚠️ La collection est indexée par statut, mais `getColumn()` sur une **collection** rend un
		// tableau réindexé de 0 : les clés se perdraient. La boucle les garde.
		$counts = [
			Producer::ACTIVE => 0,
			Producer::ARCHIVED => 0
		];

		$cProducer = Producer::model()
			->select(['status', 'total' => new \Sql('COUNT(*)', 'int')])
			->whereAmap($eStructure)
			->group('status')
			->getCollection(NULL, NULL, 'status');

		foreach($cProducer as $status => $eProducer) {
			$counts[$status] = $eProducer['total'];
		}

		return $counts;

	}

	/**
	 * La dernière date où chacun de ces producteurs, retiré ou sur le point de l'être, livre encore un
	 * panier ou une commande de la boutique, posée en `deliveringUntil`, NULL pour celui qui ne doit plus
	 * rien : c'est ce que les deux listes du bureau disent de la ligne d'un retiré, et le jour que les
	 * panneaux de retrait et de départ annoncent, avec le nombre de ces commandes (`fillOrdersDue()`). Ce
	 * qui est dû est ce que lit `getOwingSql()` : la ligne se tait le lendemain du dernier jour.
	 */
	public static function fillDeliveringUntil(\Collection $cProducer): void {

		$deliveringUntil = [];

		if($cProducer->notEmpty()) {

			$cSubscriptionDistribution = self::selectBasketsDue('m')
				->select([
					'producer' => new \Sql('m3.producer', 'int'),
					'deliveryDate' => new \Sql('MAX('.self::getBasketDateSql('m').')')
				])
				->where('m3.producer', 'IN', $cProducer)
				->group(new \Sql('m3.producer'))
				->getCollection();

			foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {
				$deliveringUntil[$eSubscriptionDistribution['producer']] = $eSubscriptionDistribution['deliveryDate'];
			}

		}

		self::fillOrdersDue($cProducer);

		foreach($cProducer as $eProducer) {
			$eProducer['deliveringUntil'] = max($deliveringUntil[$eProducer['id']] ?? NULL, $eProducer['ordersUntil']);
		}

	}

	/**
	 * Le nombre de commandes de la boutique que chacun de ces producteurs doit encore livrer (`ordersDue`),
	 * et le jour de la dernière (`ordersUntil`), NULL sans commande (`selectOrdersDue()`).
	 */
	public static function fillOrdersDue(\Collection $cProducer): void {

		$cProducerOrdered = $cProducer->empty() ? new \Collection() : self::selectOrdersDue()
			->select([
				'id',
				'ordersDue' => new \Sql('COUNT(DISTINCT m4.id)', 'int'),
				'ordersUntil' => new \Sql('MAX(m3.deliveryDate)')
			])
			->where('m1.id', 'IN', $cProducer)
			->group(new \Sql('m1.id'))
			->getCollection(index: 'id');

		foreach($cProducer as $eProducer) {

			$isOrdered = $cProducerOrdered->offsetExists($eProducer['id']);

			$eProducer['ordersDue'] = $isOrdered ? $cProducerOrdered[$eProducer['id']]['ordersDue'] : 0;
			$eProducer['ordersUntil'] = $isOrdered ? $cProducerOrdered[$eProducer['id']]['ordersUntil'] : NULL;

		}

	}

	/**
	 * Le jour du dernier panier encore dû de chaque souscription de cette AMAP, comme
	 * `fillDeliveringUntil()` le lit pour un producteur, avec le rattachement et le contrat de la
	 * souscription : le panneau qui refuse la fermeture de l'AMAP les range par producteur. Une seule
	 * requête, quel que soit le nombre de producteurs.
	 *
	 * @return array<int, array{producer: int, contract: int, until: string}> Par identifiant de souscription
	 */
	public static function getDeliveringUntilByAmap(\structure\Structure $eStructureAmap): array {

		$eStructureAmap->expects(['id']);

		$cSubscriptionDistribution = self::selectBasketsDue('m')
			->join(new ProducerModel(), 'm3.producer = m9.id')
			->select([
				'subscription' => new \Sql('m2.id', 'int'),
				'producer' => new \Sql('m3.producer', 'int'),
				'contract' => new \Sql('m3.id', 'int'),
				'until' => new \Sql('MAX('.self::getBasketDateSql('m').')')
			])
			->where('m9.amap', $eStructureAmap)
			->group(new \Sql('m2.id'))
			->getCollection();

		$deliveringUntil = [];

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {
			$deliveringUntil[$eSubscriptionDistribution['subscription']] = [
				'producer' => $eSubscriptionDistribution['producer'],
				'contract' => $eSubscriptionDistribution['contract'],
				'until' => $eSubscriptionDistribution['until']
			];
		}

		return $deliveringUntil;

	}

	public static function getMemorizedByProducer(\structure\Structure $eStructureProducer): \Collection {

		$eStructureProducer->expects(['id']);

		self::$cProducerByProducer[$eStructureProducer['id']] ??= self::getByProducer($eStructureProducer);

		return self::$cProducerByProducer[$eStructureProducer['id']];

	}

	/**
	 * Les AMAP qu'une ferme livre, symétrique de `getByAmap()`.
	 *
	 * La sélection de l'AMAP est explicite et non `getSelection()`, comme celle du producteur
	 * au-dessus et pour la même raison : ni SIRET, ni adresse légale, ni l'entrée paresseuse dont la
	 * closure ouvre la base de la structure. Une seule lecture sert la liste et le cadre d'une AMAP,
	 * qui résout l'AMAP demandée dans cette même collection (`page/index.p.php`) : elle porte donc ce
	 * que lisent les deux, le nom, le logo et la commune.
	 *
	 * Une AMAP qui a retiré la ferme en reste tant que la ferme y doit des paniers
	 * (`getDeliveringSql()`) : c'est là qu'elle les livre et qu'elle répond aux demandes d'annulation
	 * nées du retrait. Elle en reste aussi tant qu'une vente livrée ou une échéance échue y attend son
	 * règlement (`getUnpaidSql()`), que l'onglet Règlements dit encore. Le statut reste `ARCHIVED`, et
	 * c'est lui que lisent les gestes qui ouvrent quelque chose de neuf (`Contract::acceptCreate()`).
	 */
	public static function getByProducer(\structure\Structure $eStructureProducer): \Collection {

		$select = Producer::getSelection();
		// `createdAt` pour les pastilles d'aide, qui ne paraissent que sur une AMAP de moins de trois mois (`StartLib::hasHelp()`).
		$select['amap'] = ['name', 'logo', 'defaultLogo', 'banner', 'legalCity', 'type', 'status', 'createdAt'];
		// La carte de la demande nomme qui l'a faite au bureau, et la rangée de l'autorisation qui l'a retirée :
		// leur nom, jamais leur adresse.
		$select['manageRequestedBy'] = ['firstName', 'lastName'];
		$select['manageAnsweredBy'] = ['firstName', 'lastName'];

		// Indexée par identifiant : la page résout l'AMAP demandée dans cette collection plutôt que par
		// une seconde requête, et une collection en liste ne se cherche pas par clé.
		return Producer::model()
			->select($select)
			->whereProducer($eStructureProducer)
			->where(self::getHoldingSql())
			->getCollection(index: 'id')
			->sort(['amap' => ['name']], natural: TRUE);

	}

	/**
	 * Vrai quand le rattachement de la requête garde l'espace AMAP à sa structure : il est actif, ou elle y doit
	 * une livraison ou y attend un règlement (`getServingSql()`). Il est cité en `m1`, ou en `v1` dans une
	 * sous-requête, dont cette règle emploie déjà l'alias par défaut.
	 */
	private static function getHoldingSql(bool $nested = FALSE): \Sql {

		$alias = $nested ? 'v1' : 'm1';

		return new \Sql('('.$alias.'.status = '.Producer::model()->format(Producer::ACTIVE).' OR '.self::getServingSql($alias.'.id').')');

	}

	/**
	 * Vrai quand cette ferme a un rattachement archivé (`Producer::ARCHIVED`) dans une AMAP encore ouverte,
	 * qu'elle en soit partie (`leave()`) ou que l'AMAP l'ait sortie (`archive()`, `retire()`) : c'est cette AMAP
	 * qui peut la faire revenir. Une AMAP fermée ne réactive plus personne et ne compte pas.
	 */
	public static function hasArchivedInActiveAmap(\structure\Structure $eStructureProducer): bool {

		return Producer::model()
			->join(\structure\Structure::model(), 'm1.amap = m2.id')
			->where('m1.producer', $eStructureProducer)
			->where('m1.status', Producer::ARCHIVED)
			->where('m2.status', \structure\Structure::ACTIVE)
			->exists();

	}

	/**
	 * Les deux structures d'un élément de l'AMAP lu par l'identifiant de la requête, avant qu'aucune ne soit ouverte :
	 * le rattachement qui le porte, réduit à son identifiant, à son AMAP et à sa ferme, vide si rien ne répond. La
	 * lecture n'ouvre rien.
	 */
	public static function getSidesById(string $module, ?int $id): Producer {

		if($id === NULL) {
			return new Producer();
		}

		$path = self::ELEMENT_PATHS[$module];

		$select = ['id', 'amap', 'producer'];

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

		return $e->empty() ? new Producer() : $e;

	}

	/**
	 * Ouvre l'AMAP pour la page d'un élément de l'AMAP, puis lit l'élément, par `$read` ou par l'identifiant. L'AMAP
	 * tient l'élément et les lignes que ses producteurs partagent. Elle s'ouvre
	 * pour qui vend à la ferme du rattachement, pour son bureau et ses référents, et pour l'adhérent dont la fiche
	 * passe la porte : le droit jugé ici est l'union de ceux des actions de la page, que `validate()` juge ensuite un
	 * à un ; sans aucun, rien ne s'ouvre et l'élément est introuvable.
	 *
	 * `$actor` restreint la règle :
	 * - `ACTOR_LINK`, la page écrit la ligne du rattachement, pour qui gère l'une ou l'autre des deux structures ;
	 * - `ACTOR_CUSTOMER`, la page n'agit que pour l'adhérent.
	 *
	 * `$remote` : le bloc porte une route distante, que lit Puppeteer sans connexion. L'adresse signée tient lieu de
	 * droit, l'action qui l'a signée les ayant jugés : sans connexion, la structure s'ouvre sans rien juger, et toute
	 * autre action sans connexion est refusée ensuite par son `validate()`.
	 *
	 * Seul qui peut lire la structure la fait migrer.
	 */
	public static function readByElement(string $module, ?int $id, ?\Closure $read = NULL, string $actor = self::ACTOR_ANY, bool $remote = FALSE): \Element {

		$eProducer = self::getSidesById($module, $id);

		if($eProducer->empty()) {
			throw new \NotExistsAction($module.' #'.$id);
		}

		$eProducer['amap'] = \structure\StructureLib::getById($eProducer['amap']);
		$eProducer['producer'] = \structure\StructureLib::getById($eProducer['producer']);

		$eStructure = $eProducer['amap'];

		if($remote and \user\ConnectionLib::isLogged() === FALSE) {
			\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);
		} else if(self::canActOnElement($eProducer, $actor)) {
			\structure\StructureLib::connectDatabase($eStructure, migrate: $eStructure->canRead());
		} else {
			throw new \NotExistsAction($module.' #'.$id);
		}

		return ($read === NULL) ? ($module.'Lib')::getById($id) : $read();

	}

	private static function canActOnElement(Producer $eProducer, string $actor): bool {

		$eStructureAmap = $eProducer['amap'];
		$eStructureProducer = $eProducer['producer'];

		if($actor === self::ACTOR_LINK) {
			return ($eStructureAmap->canManage() or $eStructureProducer->canManage());
		}

		if(
			$actor === self::ACTOR_ANY and
			($eStructureProducer->canSelling() or $eStructureAmap->canAmapCollective())
		) {
			return TRUE;
		}

		// L'adhérent : sa fiche dans l'AMAP passe la porte de l'espace.
		$eCustomer = \selling\CustomerLib::getByUserAndStructure(\user\ConnectionLib::getOnline(), $eStructureAmap);

		return ($eCustomer->notEmpty() and $eCustomer->canPublic());

	}

	/**
	 * La porte de l'espace AMAP de la ferme (`/ferme/{id}/amap/{amap}/…`), comme
	 * `CustomerLib::validateSpace()` l'est de celui de l'adhérent. Un rattachement retiré n'est plus
	 * dans cet espace dès qu'il ne sert plus (`getByProducer()`), et son adresse, restée dans un
	 * onglet, un favori ou un e-mail, mène à la liste des AMAP de la ferme, là où mène son départ
	 * (`page/producer.p.php`), plutôt qu'à une page introuvable. En 302 : la réactivation du
	 * rattachement (`restore()`) rouvre la même adresse, qu'un 301 garderait en cache.
	 *
	 * Un identifiant qui n'est pas un rattachement de la ferme à une AMAP passe la porte, et la lecture
	 * qui suit rend 404.
	 */
	public static function validateSpace(\structure\Structure $eStructureProducer, ?int $id): void {

		if(
			$id !== NULL and
			self::getMemorizedByProducer($eStructureProducer)->offsetExists($id) === FALSE and
			Producer::model()
				->whereId($id)
				->whereProducer($eStructureProducer)
				->whereStatus(Producer::ARCHIVED)
				->exists()
		) {
			throw new \RedirectAction(ListUi::url($eStructureProducer), httpStatus: 'HTTP/1.1 302 Found');
		}

	}

	/**
	 * Vrai quand le rattachement `$producer`, une colonne de la requête qui cite, retient encore son
	 * AMAP : une livraison qu'il doit à partir d'aujourd'hui (`getOwingSql()`) ou un règlement qui y attend
	 * (`getUnpaidSql()`). C'est ce qui garde un retiré dans l'espace de sa ferme (`getByProducer()`) et
	 * une AMAP fermée ouverte à son équipe jusqu'à sa fin (`CloseLib`).
	 *
	 * ⚠️ Ses sous-requêtes s'écrivent en `s` : elle se pose sur une requête d'alias `m`, jamais dans un
	 * `existsSql()`, où ses tables liraient celles de la requête qui cite.
	 */
	public static function getServingSql(string $producer): \Sql {

		return new \Sql('('.self::getOwingSql($producer).' OR '.self::getUnpaidSql($producer).')');

	}

	/** Vrai quand un règlement attend encore dans l'AMAP de ce rattachement (`getUnpaidSql()`). */
	public static function hasUnpaid(Producer $eProducer): bool {

		return Producer::model()
			->whereId($eProducer)
			->where(self::getUnpaidSql('m1.id'))
			->exists();

	}

	/**
	 * Ce qui retient chacune de ces AMAP, pour la ligne que lit le bureau d'une AMAP fermée et pour le
	 * refus de sa fermeture (`CloseLib::fillServing()`) : le nombre de
	 * souscriptions qui ont encore un panier à recevoir, celui des commandes de la boutique à livrer, le
	 * jour de la dernière livraison, comme `fillDeliveringUntil()` le lit pour un producteur, et si un
	 * règlement y attend. Une AMAP que rien ne retient n'a pas d'entrée.
	 *
	 * @return array<int, array{subscriptions: int, orders: int, until: ?string, unpaid: bool}>
	 */
	public static function getServingByAmaps(\Collection $cStructureAmap): array {

		if($cStructureAmap->empty()) {
			return [];
		}

		$serving = [];

		$cSubscriptionDistribution = self::selectBasketsDue('m')
			->join(new ProducerModel(), 'm3.producer = m9.id')
			->select([
				'amap' => new \Sql('m9.amap', 'int'),
				'subscriptions' => new \Sql('COUNT(DISTINCT m2.id)', 'int'),
				'until' => new \Sql('MAX('.self::getBasketDateSql('m').')')
			])
			->where('m9.amap', 'IN', $cStructureAmap)
			->group(new \Sql('m9.amap'))
			->getCollection();

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {
			$serving[$eSubscriptionDistribution['amap']] = [
				'subscriptions' => $eSubscriptionDistribution['subscriptions'],
				'orders' => 0,
				'until' => $eSubscriptionDistribution['until'],
				'unpaid' => FALSE
			];
		}

		$cProducerOrdered = self::selectOrdersDue()
			->select([
				'amap',
				'orders' => new \Sql('COUNT(DISTINCT m4.id)', 'int'),
				'until' => new \Sql('MAX(m3.deliveryDate)')
			])
			->where('m1.amap', 'IN', $cStructureAmap)
			->group(new \Sql('m1.amap'))
			->getCollection();

		foreach($cProducerOrdered as $eProducer) {

			$amap = $eProducer['amap']['id'];

			$serving[$amap] ??= self::SERVING_NONE;
			$serving[$amap]['orders'] = $eProducer['orders'];
			$serving[$amap]['until'] = max($serving[$amap]['until'], $eProducer['until']);

		}

		$amaps = Producer::model()
			->whereAmap('IN', $cStructureAmap)
			->where(self::getUnpaidSql('m1.id'))
			->getColumn('amap')
			->getIds();

		foreach($amaps as $amap) {
			$serving[$amap] ??= self::SERVING_NONE;
			$serving[$amap]['unpaid'] = TRUE;
		}

		return $serving;

	}

	/**
	 * Vrai quand le rattachement `$producer`, une colonne de la requête qui cite, a une vente livrée
	 * d'un de ses contrats qui reste à régler, entièrement ou en partie : sur sa facture quand une
	 * facture valide la porte, sur la vente sinon, comme le reste dû de l'onglet Règlements
	 * (`SubscriptionPaymentLib::getModesByProducer()`). Une vente d'une souscription réglée sous
	 * l'échéancier ne retient pas : ce sont ses échéances qui se notent, et l'onglet ne la compte
	 * pas (`SubscriptionPaymentLib::getDueByProducer()`). Ou, sous l'échéancier, une échéance
	 * échue d'une souscription signée ou annulée que le producteur n'a pas notée réglée : il garde
	 * l'onglet pour la cocher. Un brouillon ne doit rien, comme dans l'onglet.
	 *
	 * Le mode se lit comme `SubscriptionLib::getPaymentMode()` le lit : celui de la souscription
	 * quand elle en pose un, celui du contrat sinon.
	 */
	private static function getUnpaidSql(string $producer): \Sql {

		$due = implode(', ', array_map(fn(string $status) => \selling\Sale::model()->format($status), [\selling\Sale::NOT_PAID, \selling\Sale::PARTIAL_PAID, \selling\Sale::FAILED]));
		$schedule = Contract::model()->format(Contract::SCHEDULE);

		$mItem = new \selling\ItemModel()
			->join(new SubscriptionModel(), 's1.subscription = s2.id')
			->join(new ContractModel(), 's2.contract = s3.id')
			->join(new \selling\SaleModel(), 's1.sale = s4.id')
			->join(new \selling\InvoiceModel(), 's4.invoice = s5.id AND s5.status != '.\selling\Invoice::model()->format(\selling\Invoice::CANCELED), 'LEFT')
			->where('s3.producer', new \Sql($producer))
			->where('s1.status', \selling\Sale::DELIVERED)
			->where('IFNULL(s2.paymentMode, s3.paymentMode) != '.$schedule)
			->where('IF(s5.id IS NULL, s4.paymentStatus IS NULL OR s4.paymentStatus IN ('.$due.'), s5.paymentStatus IS NULL OR s5.paymentStatus IN ('.$due.'))')
			// Un avoir n'est jamais à régler (`SaleLib::isOwed()`), en SQL ici : la condition vit dans un EXISTS.
			->where('IFNULL(IF(s5.id IS NULL, s4.priceExcludingVat, s5.priceExcludingVat), 0) >= 0');

		$mSubscriptionPayment = new SubscriptionPaymentModel()
			->join(new SubscriptionModel(), 's1.subscription = s2.id')
			->join(new ContractModel(), 's2.contract = s3.id')
			->where('s3.producer', new \Sql($producer))
			->where('s2.status', '!=', Subscription::DRAFT)
			->where('IFNULL(s2.paymentMode, s3.paymentMode) = '.$schedule)
			->where('s1.paidAt IS NULL')
			->where('s1.amount', '>', 0)
			->where('s1.dueAt', '<=', \Clock::date());

		return new \Sql('('.$mItem->existsSql().' OR '.$mSubscriptionPayment->existsSql().')');

	}

	/**
	 * La prochaine date que tient la structure dans chacune de ces AMAP, avec les chiffres de sa bande
	 * et son point de retrait, posée sur chaque rattachement en `eDistributionNext` : c'est la carte
	 * de la liste des AMAP (A1-cartes), et une distribution vide dit qu'il n'y en a aucune.
	 *
	 * La date est celle que la structure **tient**, comme la tuile « Prochaine » de la fiche et la
	 * bande d'A1 : une seule définition de « la prochaine » dans le produit (arbitrage du 01/10). Une
	 * date où ses adhérents sont engagés sans qu'elle en soit est donc absente de la carte, ce que
	 * `SaleTest::testADateTheProducerCanceledLeavesTheCardEmpty()` montre sans le juger.
	 *
	 * La carte lit aussi ce que la fiche de la date lit pour décider de ses ventes : `salesOpen`,
	 * `salesDeadline` et `salesDeadlineProfile` par `DistributionHolderLib::fillSalesOpen()`, et
	 * `salesDueAt` comme `SaleLib::fillSales()`, sur les mêmes termes de vente. La prochaine date est
	 * la première de la pile du producteur, donc celle que `getSalesOpen()` ouvre : `fillSalesOpen()`
	 * la reçoit seule et la tient pour ouverte, comme la fiche. Deux lectures distinctes de la même date
	 * feraient dire à la carte autre chose que la fiche sur le moment où naissent les ventes.
	 *
	 * Le nombre de requêtes ne dépend pas du nombre d'AMAP : une lecture des dates pour toutes, les
	 * chiffres par `SaleLib::fillSalesByDistributions()`, les termes de vente par une lecture de
	 * `SubscriptionDistributionLib::getSaleTerms()`, les points par `DistributionLib::fillPoints()`,
	 * où `DistributionUi::getSlotValue()` prend le créneau quand la distribution n'en porte pas.
	 */
	public static function fillDistributionNext(\structure\Structure $eStructure, \Collection $cProducer): void {

		$cDistributionNext = new \Collection();

		foreach(DistributionHolderLib::getUpcomingByProducers($cProducer) as $eDistributionHolder) {

			$producerId = $eDistributionHolder['producer']['id'];

			if($cDistributionNext->offsetExists($producerId) === FALSE) {
				$cDistributionNext[$producerId] = $eDistributionHolder['distribution'];
			}

		}

		// Réindexée par identifiant de distribution : c'est la forme que demande
		// `fillSalesByDistributions()`, qui range les engagements par date.
		$cDistribution = new \Collection();

		foreach($cDistributionNext as $eDistribution) {
			$cDistribution[$eDistribution['id']] = $eDistribution;
		}

		SaleLib::fillSalesByDistributions($eStructure, $cProducer, $cDistribution);

		// Les engagements et les points de ces dates partent une seconde fois, avec la sélection des
		// termes : `getSaleTerms()` reste la seule lecture de R8, que la tâche, la fiche et le panneau
		// d'un changement partagent, et une copie nourrie des lectures de la carte en dériverait le
		// jour où la règle change.
		$saleTerms = $cDistribution->empty() ? [] : SubscriptionDistributionLib::getSaleTerms($cProducer, $cDistribution);

		foreach($cDistributionNext as $producerId => $eDistribution) {

			DistributionHolderLib::fillSalesOpen($cProducer[$producerId], new \Collection([$eDistribution['id'] => $eDistribution]), $saleTerms);

			$eDistribution['salesDueAt'] = NULL;

			// Le délai se lit sans garde dès qu'un adhérent reste à servir, comme dans `fillSales()` : il
			// porte un engagement, que `getSaleTerms()` range sous la date.
			if($eDistribution['pendingCustomers'] > 0) {
				$eDistribution['salesDueAt'] = SaleLib::getDueAtAhead($eDistribution['shopDate'], $saleTerms[$eDistribution['id']][$producerId]);
			}

		}

		DistributionLib::fillPoints($cDistribution);

		foreach($cProducer as $producerId => $eProducer) {
			$eProducer['eDistributionNext'] = $cDistributionNext[$producerId] ?? new Distribution();
		}

	}

	/**
	 * Les cartes de la liste des AMAP dans l'ordre où le producteur les tiendra : la prochaine date
	 * d'abord, puis l'heure où commence son créneau, puis le nom. Rangées par nom, une distribution du
	 * soir passait derrière celles du lendemain (lecteur à froid d'A1-cartes). Une AMAP sans date
	 * tenue vient en dernier, elle n'attend rien de lui.
	 *
	 * L'heure est celle que la carte affiche (`DistributionUi::getSlotValue()`) : le créneau de la
	 * distribution, à défaut l'ouverture du premier de ses points. Une date sans créneau passe devant
	 * les autres du même jour, le tri ne pouvant pas la placer dans la journée.
	 *
	 * Demande `fillDistributionNext()` avant elle, qui pose la date et les points de chaque carte.
	 */
	public static function sortByDistributionNext(\Collection $cProducer): void {

		$cProducer->sort(function(Producer $eProducerFirst, Producer $eProducerSecond) {

			$eDistributionFirst = $eProducerFirst['eDistributionNext'];
			$eDistributionSecond = $eProducerSecond['eDistributionNext'];

			if($eDistributionFirst->empty() !== $eDistributionSecond->empty()) {
				return $eDistributionFirst->empty() ? 1 : -1;
			}

			if($eDistributionFirst->notEmpty()) {

				$compare = [$eDistributionFirst['shopDate']['deliveryDate'], self::getSlotStart($eDistributionFirst)] <=> [$eDistributionSecond['shopDate']['deliveryDate'], self::getSlotStart($eDistributionSecond)];

				if($compare !== 0) {
					return $compare;
				}

			}

			return \L::getCollator(TRUE)->compare($eProducerFirst['amap']['name'], $eProducerSecond['amap']['name']);

		});

	}

	private static function getSlotStart(Distribution $eDistribution): string {
		return $eDistribution->getSlot()[0] ?? '';
	}

	/**
	 * La ferme qui donne accès à chacune de ces AMAP, pour celui qui les administre toutes deux.
	 *
	 * Rend `[identifiant d'AMAP => identifiant de ferme]`, une entrée par AMAP effectivement livrée
	 * par l'une des fermes passées. Une seule requête, bornée des deux côtés par ce que la personne
	 * porte déjà : l'accueil affiche une carte par structure et ne peut pas en payer une chacune.
	 */
	public static function getFarmByAmap(\Collection $cStructureAmap, \Collection $cStructureProducer): array {

		if(
			$cStructureAmap->empty() or
			$cStructureProducer->empty()
		) {
			return [];
		}

		$farms = [];

		$cProducer = Producer::model()
			->select(['amap', 'producer'])
			->whereAmap('IN', $cStructureAmap)
			->whereProducer('IN', $cStructureProducer)
			->whereStatus(Producer::ACTIVE)
			->getCollection();

		foreach($cProducer as $eProducer) {
			$farms[$eProducer['amap']['id']] ??= $eProducer['producer']['id'];
		}

		return $farms;

	}

	public static function getByAmapAndProducer(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, \user\User $eUser): Producer {

		$eStructureAmap->expects(['id']);

		if(
			$eStructureProducer->empty() or
			$eUser->empty()
		) {
			return new Producer();
		}

		return Producer::model()
			->select(Producer::getSelection())
			->whereAmap($eStructureAmap)
			->whereProducer($eStructureProducer)
			->whereUser($eUser)
			->get();

	}

	/**
	 * Les structures productrices que cette personne administre par un rôle écrit, triées par nom : celles
	 * qu'elle peut faire entrer dans une AMAP, ou dont elle peut ajouter les clients à une AMAP
	 * (`CustomerLinkLib::getStructures()`). Les types collectifs n'en sont pas, comme pour l'entrée.
	 */
	public static function getStructuresAdministered(\user\User $eUser): \Collection {

		return \structure\Structure::model()
			->join(\structure\Member::model(), 'm1.id = m2.structure')
			->join(\structure\Role::model(), 'm2.role = m3.id')
			->select(\structure\Structure::getSelection())
			->where('m1.type', \structure\Structure::PRODUCER)
			->where('m1.producerType', 'NOT IN', \structure\StructureSetting::PRODUCER_TYPES_COLLECTIVE)
			->where('m1.status', \structure\Structure::ACTIVE)
			->where('m2.user', $eUser)
			->where('m2.status', \structure\Member::IN)
			->where('m2.structureStatus', \structure\Member::ACTIVE)
			->where('m3.admin', TRUE)
			->sort(['m1.name' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Le producteur qu'une invitation dans l'AMAP fait entrer, préparé pour le formulaire d'entrée.
	 * Il reste vide pour toute autre invitation, et tant que personne n'est connecté.
	 */
	public static function prepareByInvite(\structure\Invite $eInvite): void {

		$eInvite['eProducer'] = new Producer();

		$eUser = \user\ConnectionLib::getOnline();

		if(
			$eUser->empty() or
			$eInvite->isAmapProducer() === FALSE
		) {
			return;
		}

		$eInvite['eProducer'] = new Producer([
			'amap' => $eInvite['structure'],
			'user' => $eUser
		]);

		self::prepareCreate($eInvite['eProducer']);

	}

	/**
	 * La structure qu'un producteur invité rattache, lue dans le formulaire d'entrée, qui est refusé
	 * s'il est invalide.
	 */
	public static function buildByInvite(\structure\Invite $eInvite, array $input): \structure\Structure {

		$fw = new \FailWatch();

		$eInvite['eProducer']->build(self::getPropertiesCreate(), $input);

		$fw->validate();

		return $eInvite['eProducer']['producer'];

	}

	/**
	 * La seconde lecture ne filtre pas sur `status` : une structure qui livre n'est pas rattachable,
	 * une structure retirée l'est, et l'écran le lui dit. Son retour réactive la ligne qu'elle porte
	 * déjà (`create()`), `UNIQUE(amap, producer)` refusant une seconde ligne.
	 */
	public static function prepareCreate(Producer $e): void {

		$e->expects(['amap', 'user']);

		$cStructureAdministered = self::getStructuresAdministered($e['user']);

		$cProducerLinked = Producer::model()
			->select(['producer', 'status'])
			->whereAmap($e['amap'])
			->whereProducer('IN', $cStructureAdministered)
			->getCollection();

		$linked = [];
		$archived = [];

		foreach($cProducerLinked as $eProducerLinked) {

			if($eProducerLinked['status'] === Producer::ARCHIVED) {
				$archived[] = $eProducerLinked['producer']['id'];
			} else {
				$linked[] = $eProducerLinked['producer']['id'];
			}

		}

		$e['cStructureJoinable'] = $cStructureAdministered->find(fn(\structure\Structure $eStructure) => in_array($eStructure['id'], $linked) === FALSE);
		$e['cStructureLinked'] = $cStructureAdministered->find(fn(\structure\Structure $eStructure) => in_array($eStructure['id'], $linked));
		$e['cStructureArchived'] = $cStructureAdministered->find(fn(\structure\Structure $eStructure) => in_array($eStructure['id'], $archived));
		$e['hasProducer'] = \structure\StructureLib::hasProducerByUser($e['user']);
		// Une personne déjà de l'équipe de l'AMAP garde son rôle à l'acceptation (`InviteLib::acceptMember()`).
		$e['isMember'] = \structure\MemberLib::isMember($e['user'], $e['amap']);

	}

	/**
	 * Les invitations d'AMAP qui attendent cette personne et que cette structure peut accepter, prêtes
	 * pour le formulaire d'acceptation (`InviteLib::prepareShare()` et `prepareTos()`, comme `doJoin`
	 * les lit).
	 *
	 * Une invitation par lien ne porte pas d'adresse : elle ne revient que par sa clé, `$key`, que
	 * l'invitation a fait suivre jusqu'ici à travers la création de la structure.
	 */
	public static function getJoinableInvites(\structure\Structure $eStructure, \user\User $eUser, ?string $key = NULL): \Collection {

		$cInvite = \structure\InviteLib::getValidByUser($eUser, $key)->find(fn(\structure\Invite $eInvite) => (
			$eInvite->isAmapProducer() and
			$eInvite->acceptStructureActive()
		));

		foreach($cInvite as $eInvite) {
			\structure\InviteLib::prepareShare($eInvite);
			\structure\InviteLib::prepareTos($eInvite, $eUser);
		}

		return $cInvite->find(fn(\structure\Invite $eInvite) => $eInvite['eProducer']['cStructureJoinable']->offsetExists($eStructure['id']));

	}

	/**
	 * Les invitations d'AMAP qui attendent la personne sur la mise en route de sa structure (`cInvite`),
	 * et `amapJoin`, qui y dit où coller le lien d'une AMAP à la structure qui n'en a pas encore rejoint :
	 * celle qui en livre une sait déjà rejoindre une AMAP, et une invitation qui l'attend s'affiche à la
	 * place, en tête, avec son geste.
	 */
	public static function fillStart(\structure\Structure $eStructure, ?string $inviteKey): void {

		$eStructure['cInvite'] = self::getJoinableInvites($eStructure, \user\ConnectionLib::getOnline(), $inviteKey);

		$eStructure['amapJoin'] = ($eStructure['cInvite']->empty() and self::getMemorizedByProducer($eStructure)->empty());

	}

	/**
	 * L'AMAP compte-t-elle déjà autant de producteurs actifs que le plafond des boutiques collectives
	 * (`ShopSetting::PRODUCERS_MAX`), sa boutique recevant chacun d'eux (`joinShop()`). Un producteur retiré
	 * n'en prend plus sa place, mais garde la sienne dans la boutique (`isShopFull()`).
	 *
	 * `$lock` lit en verrouillant les lignes de l'AMAP, dans la transaction qui va en activer une : une lecture
	 * verrouillée voit la dernière version validée, là où une lecture simple rendrait l'instantané que
	 * l'acceptation de l'invitation a déjà pris (`InviteLib::acceptMember()`), et deux acceptations simultanées
	 * passeraient toutes deux le plafond.
	 *
	 * L'AMAP se verrouille avant ses lignes (`DistributionLib::lockAmap()`) : dans une AMAP sans producteur, la
	 * lecture ne verrouille que la place vide où chacun va écrire. Deux acceptations la tiendraient ensemble, et
	 * chacune attendrait l'autre pour entrer.
	 */
	public static function isFull(\structure\Structure $eStructureAmap, bool $lock = FALSE): bool {

		if($lock) {
			DistributionLib::lockAmap($eStructureAmap);
		}

		$mProducer = Producer::model()
			->select('id')
			->whereAmap($eStructureAmap)
			->whereStatus(Producer::ACTIVE);

		if($lock) {
			$mProducer->option('for-update');
		}

		return $mProducer->getCollection()->count() >= \shop\ShopSetting::PRODUCERS_MAX;

	}

	/**
	 * L'autorisation de gérer les contrats tombe avec le rattachement, demande en cours comprise, et la
	 * réactivation ne la rend pas (`restore()`) : la structure la redonne si elle le veut. L'accord part avec ses
	 * dates, sans quoi la fiche du bureau dirait après une réactivation « Retirée le » à la date de l'accord. Une
	 * demande en cours garde la sienne, et un refus comme un retrait restent tels quels : le délai des demandes
	 * court sur ces dates (`Producer::acceptRequestManage()`), et retirer puis réactiver le rattachement ne doit pas
	 * renvoyer un courriel au producteur à chaque tour.
	 *
	 * L'état se relit sous le verrou de la transaction qui retire : une réponse de la structure entre la lecture
	 * de la page et le retrait serait sinon écrasée. Rend les propriétés à écrire.
	 *
	 * @return string[]
	 */
	private static function prepareManageArchive(Producer $e): array {

		$eProducerLocked = Producer::model()
			->select(['manage'])
			->whereId($e)
			->option('for-update')
			->get();

		if($eProducerLocked['manage'] === Producer::REQUESTED) {
			$e['manage'] = Producer::NONE;
			return ['manage'];
		}

		if($eProducerLocked['manage'] !== Producer::GRANTED) {
			return [];
		}

		$e['manage'] = Producer::NONE;
		$e['manageRequestedAt'] = NULL;
		$e['manageRequestedBy'] = new \user\User();
		$e['manageAnsweredAt'] = NULL;
		$e['manageAnsweredBy'] = new \user\User();

		return ['manage', 'manageRequestedAt', 'manageRequestedBy', 'manageAnsweredAt', 'manageAnsweredBy'];

	}

	/**
	 * La structure qui livre est-elle active, lue une fois par requête : `Producer::isManaged()` la demande sur
	 * chaque contrat dont l'écran propose de le composer, et seulement après l'accord, que la ligne porte déjà.
	 * Une fermeture vaut dès la requête suivante, comme le retrait de l'accord.
	 */
	public static function isMemorizedProducerActive(\structure\Structure $eStructureProducer): bool {

		return self::$activeByStructure[$eStructureProducer['id']] ??= \structure\Structure::model()
			->whereId($eStructureProducer)
			->whereStatus(\structure\Structure::ACTIVE)
			->exists();

	}

	/**
	 * Vrai quand cette structure est sortie de l'AMAP, qu'elle y livre encore ou non : elle garde sa participation à la
	 * boutique le temps d'y livrer ses commandes, et n'y remet rien en vente (`\shop\Range::acceptCreate()`).
	 */
	public static function isRetired(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer): bool {

		return Producer::model()
			->whereAmap($eStructureAmap)
			->whereProducer($eStructureProducer)
			->whereStatus(Producer::ARCHIVED)
			->exists();

	}

	/**
	 * Range dans le mémo de `conf()` les réglages d'un producteur que l'AMAP ouverte lit chez lui (le taux de
	 * TVA d'une formule, `Product::acceptVatRate()`). Les lectures suivantes passent par le mémo ; une structure
	 * déjà rangée ne coûte aucune requête.
	 */
	public static function memorizeConfiguration(\structure\Structure $eStructureProducer): void {

		if(\structure\ConfigurationLib::isMemorized($eStructureProducer)) {
			return;
		}

		\structure\ConfigurationLib::memorizeByStructures(new \Collection([$eStructureProducer]));

	}

	/**
	 * Comme `memorizeConfiguration()`, pour les réglages de vente du producteur (la recharge en ligne de la
	 * cagnotte, `ContractLib::acceptWalletOnline()`, le taux de TVA par défaut d'un produit créé au contrat).
	 */
	public static function memorizeSellingConfiguration(\structure\Structure $eStructureProducer): void {

		if(\selling\ConfigurationLib::isMemorized($eStructureProducer)) {
			return;
		}

		\selling\ConfigurationLib::memorizeByStructures(new \Collection([$eStructureProducer]));

	}

	/**
	 * Un producteur retiré qui doit encore des paniers garde sa participation à la boutique de l'AMAP
	 * (`archive()`, `getOwingSql()`), et la boutique peut être pleine avant l'AMAP. L'entrée qui y ferait
	 * entrer une structure neuve se refuse alors avant d'écrire, sous le verrou d'`isFull()`, plutôt que par
	 * `shop\Share::full` au milieu de la transaction, qui laisserait le rattachement sans sa participation.
	 */
	private static function isShopFull(Producer $e): bool {

		$eShop = \shop\ShopLib::getByAmap($e['amap']);

		return (
			$eShop->notEmpty() and
			\shop\ShareLib::isFullFor($eShop, $e['producer'])
		);

	}

	/**
	 * Le rattachement, au bout d'une invitation acceptée. Une structure qui a livré cette AMAP et en
	 * a été retirée y retrouve sa ligne (`rejoin()`) : l'invitation de l'AMAP et l'acceptation du
	 * producteur valent l'accord des deux côtés.
	 *
	 * Une structure sans ses informations légales n'entre pas : ses ventes de l'AMAP ne passeraient
	 * jamais livrées (`SaleLib::deliverDueBy()`). L'écran de l'invitation le dit avant le clic ; ce
	 * refus garde les autres chemins.
	 */
	public static function create(Producer $e): void {

		$e->expects(['amap', 'producer', 'user']);

		// Relues plutôt qu'attendues sur `$e` : l'invitation n'y pose que l'identifiant de la structure choisie, par `build()`
		$missing = \structure\StructureLib::getById($e['producer'], Producer::LEGAL_SELECTION)->getLegalMissing();

		if($missing !== []) {

			Producer::fail('legal', ['missing' => $missing]);

			return;

		}

		$eProducerArchived = Producer::model()
			->select(Producer::getSelection())
			->whereAmap($e['amap'])
			->whereProducer($e['producer'])
			->whereStatus(Producer::ARCHIVED)
			->get();

		if($eProducerArchived->notEmpty()) {

			self::rejoin($eProducerArchived, $e['user']);

			$e['id'] = $eProducerArchived['id'];

			return;

		}

		Producer::model()->beginTransaction();

			if(self::isFull($e['amap'], lock: TRUE)) {

				Producer::model()->commit();

				Producer::fail('full');

				return;

			}

			if(self::isShopFull($e)) {

				Producer::model()->commit();

				Producer::fail('shopFull');

				return;

			}

			try {
				parent::create($e);
			} catch(\DuplicateException) {

				// ⚠️ `commit()` et non `rollBack()`, qui remet toute la pile à zéro et emporterait la
				// transaction d'un appelant qui nous englobe. Il n'y a rien à défaire, InnoDB
				// annulant la seule instruction que la clé dupliquée a refusée.
				Producer::model()->commit();

				Producer::fail('producer.duplicate');

				return;

			}

			\structure\FeatureLib::updateFeature($e['producer'], 'hasAmap', TRUE);

			self::joinShop($e);

		Producer::model()->commit();

	}

	/**
	 * Le retour d'une structure retirée, par la réactivation du bureau (`restore()`) au nom de qui a
	 * accepté l'invitation. Cette personne est membre de l'AMAP au moment de l'appel
	 * (`InviteLib::acceptMember()`), et `restore()` recréerait sinon l'adhésion de la personne
	 * d'avant, qui n'a rien accepté.
	 */
	private static function rejoin(Producer $e, \user\User $eUser): void {

		$e['user'] = $eUser;

		Producer::model()->beginTransaction();

			self::update($e, ['user']);

			self::restore($e);

		Producer::model()->commit();

	}

	/**
	 * Fait entrer la structure productrice sur la boutique du collectif, ou l'en retire.
	 *
	 * La boutique de l'AMAP naît avec elle (`ConfigurationLib::createForStructure()`) et c'est par
	 * elle que les adhérents commandent : un producteur qui livre sans y participer n'y vendrait
	 * rien, et ses catalogues n'auraient nulle part où être servis (`ContractLib::publish()`).
	 *
	 * ⚠️ Rien ne garantit la boutique : une AMAP reprise avant la création automatique n'en a pas,
	 * et le rattachement se fait alors sans elle plutôt que de refuser le producteur.
	 */
	private static function joinShop(Producer $e): void {

		$eShop = \shop\ShopLib::getByAmap($e['amap']);

		if($eShop->empty()) {
			return;
		}

		\shop\ShopLib::joinShared($eShop, $e['producer']);

	}

	/**
	 * Les producteurs sortis qui ont des ventes à créer sur une date rétablie reprennent leur place dans la boutique,
	 * sans gamme ni catalogue : `\shop\Date::acceptSaleBy()` refuse la vente d'une structure hors du partage.
	 * `releaseArchived()` la leur retire une fois ces ventes nées. L'erreur de l'un se journalise et laisse servir les
	 * autres.
	 */
	public static function resumeShop(\Collection $cProducer): void {

		foreach($cProducer as $eProducer) {

			$eShop = \shop\ShopLib::getByAmap($eProducer['amap']);

			if($eShop->empty()) {
				continue;
			}

			\structure\StructureLib::runIsolated(
				'amap/cron/sale:create: producer '.$eProducer['id'],
				fn() => \shop\ShareLib::resume($eShop, $eProducer['producer'], $eProducer['user'])
			);

		}

	}

	/**
	 * Ce qu'un producteur sorti n'a plus à garder : l'espace AMAP de sa structure quand plus aucune AMAP ne l'y
	 * retient, et sa place dans la boutique, entière tant qu'il y doit une livraison.
	 */
	private static function release(Producer $e): void {

		$holds = Producer::model()
			->whereProducer($e['producer'])
			->where(self::getHoldingSql())
			->exists();

		if($holds === FALSE) {
			\structure\FeatureLib::updateFeature($e['producer'], 'hasAmap', FALSE);
		}

		// La vente d'un panier dû passe par la boutique du collectif, comme la commande d'un client : hors du
		// partage, le cron la refuserait (`selling\Sale::shopDate.type`).
		$owes = Producer::model()
			->whereId($e['id'])
			->where(self::getOwingSql('m1.id'))
			->exists();

		if($owes) {
			self::closeShop($e);
		} else {
			self::leaveShop($e);
		}

	}

	/**
	 * Les producteurs sortis que plus rien ne retient, retirés de la boutique ou de l'espace AMAP qu'ils gardent
	 * (`release()`). Ce qu'ils doivent s'éteint sans geste, le jour d'après la dernière livraison, ou par bien des
	 * gestes : une livraison annulée ou reportée, une commande annulée par le client, une souscription résiliée, un
	 * dernier règlement. La passe les lit tous de la même façon, et rattrape celui qui y serait resté.
	 *
	 * Un producteur qui livre encore n'y est pas lu : il garde sa participation, où passent ses ventes.
	 *
	 * `$mProducer` borne la lecture, pour un décor ou un test qui ne touche qu'à son AMAP.
	 */
	public static function releaseArchived(ProducerModel $mProducer = new ProducerModel()): void {

		$mShare = new \shop\ShareModel()
			->join(new \shop\ShopModel(), 'u1.shop = u2.id')
			->where('u1.structure = m1.producer')
			->where('u2.structure = m1.amap')
			->where('u2.status', '!=', \shop\Shop::DELETED);

		$mFeature = new \structure\FeatureModel()
			->whereStructure(new \Sql('m1.producer'))
			->whereHasAmap(TRUE);

		$mProducerHolding = new ProducerModel()
			->whereProducer(new \Sql('m1.producer'))
			->where(self::getHoldingSql(nested: TRUE));

		$inShop = new \Sql($mShare->existsSql('u').' AND NOT '.self::getOwingSql('m1.id'));
		$inSpace = new \Sql($mFeature->existsSql('u').' AND NOT '.$mProducerHolding->existsSql('v'));

		$cProducer = $mProducer
			->select(Producer::getSelection())
			->whereStatus(Producer::ARCHIVED)
			->or(
				fn() => $this->where($inShop),
				fn() => $this->where($inSpace)
			)
			->getCollection();

		foreach($cProducer as $eProducer) {

			\structure\StructureLib::runInStructurePass($eProducer['amap'], 'amap/cron/sale:deliver', migrate: FALSE, closure: function() use($eProducer) {

				Producer::model()->beginTransaction();

					Producer::model()->reloadForUpdate($eProducer, ['status']);

					// Le bureau peut l'avoir réactivé depuis la lecture
					if($eProducer['status'] === Producer::ARCHIVED) {
						self::release($eProducer);
					}

				Producer::model()->commit();

			});

		}

	}

	private static function leaveShop(Producer $e): void {

		$eShop = \shop\ShopLib::getByAmap($e['amap']);

		if($eShop->empty()) {
			return;
		}

		// La participation et les gammes du producteur sont à lui, et seules elles s'effacent. Les autres participations
		// ne font que se renuméroter.
		\shop\ShopLib::leaveShared($eShop, $e['producer']);

	}

	/**
	 * Un producteur retiré qui doit encore une livraison garde sa participation à la boutique, ses ventes y
	 * passant, et ne prend plus de commande : ses gammes et ses catalogues quittent la boutique et ses dates à
	 * venir, comme au départ de la participation (`\shop\ShareLib::delete()`). Son retour ne les remet pas en
	 * vente, le producteur les rouvre.
	 */
	private static function closeShop(Producer $e): void {

		$eShop = \shop\ShopLib::getByAmap($e['amap']);

		if($eShop->empty()) {
			return;
		}

		foreach(\shop\RangeLib::getByShop($eShop)[$e['producer']['id']] ?? [] as $eRange) {
			\shop\RangeLib::dissociate($eRange, FALSE);
		}

		$cCatalog = \catalog\Catalog::model()
			->select('id')
			->whereStructure($e['producer'])
			->getCollection();

		\shop\DateLib::deleteCatalogsByShop($eShop, $cCatalog);

	}

	/**
	 * Le retrait, qu'il vienne du bureau ou de la ferme : la ligne passe à `ARCHIVED`.
	 *
	 * Rien n'est effacé (R-06, CL-38). Les contrats, les souscriptions et les référents restent
	 * attachés à cette ligne. Plus rien ne s'y propose, puisque ce qui se propose borne sur `ACTIVE`,
	 * mais une souscription signée que le retrait garde est livrée jusqu'à sa fin ou jusqu'à sa
	 * résiliation par le bureau : ce qui est dû se lit sur les souscriptions (`getDeliveringSql()`),
	 * jamais sur le statut. Le bureau choisit pour
	 * chacune entre la garder et en demander l'annulation au producteur, comme au retrait d'un
	 * adhérent (`CustomerLib::retire()`), par `retire()` ; la ferme qui part les garde toutes, par
	 * `leave()`, qui prévient le bureau.
	 * La ligne est conservée pour une seconde raison : c'est elle qu'un retour réactive, par le bureau
	 * (`restore()`) ou par une nouvelle invitation acceptée (`create()`).
	 *
	 * La fonctionnalité AMAP de la ferme reste ouverte tant qu'elle livre encore une AMAP, celle-ci
	 * comprise, ou qu'un règlement y attend (`getServingSql()`) : c'est là qu'elle sert les paniers dus,
	 * répond aux annulations demandées et note les règlements, comme son entrée la garde
	 * (`getByProducer()`).
	 *
	 * L'adhésion de la personne, elle, est retirée (décision du 17/09, « Le retrait la
	 * retire »), à deux conditions :
	 * - son rôle est Producteur : un administrateur qui livre reste administrateur ;
	 * - elle ne suit plus aucun producteur actif de l'AMAP. Une personne n'a qu'une adhésion par
	 *   AMAP, quel que soit le nombre de structures qu'elle y fait livrer
	 *   (`InviteLib::acceptMember()`), et la retirer au premier retrait la sortirait d'une AMAP
	 *   qu'elle livre encore.
	 *
	 * La participation à la boutique du collectif, elle, est retirée : elle n'est pas un historique
	 * mais un droit de vendre, et `ShareLib::delete()` détache du même geste les catalogues du
	 * producteur des livraisons à venir de la boutique. Le retour la recrée (`restore()`). Un producteur qui
	 * doit encore des paniers ou des commandes la garde, sans rien y vendre (`closeShop()`), jusqu'à ce que plus
	 * rien ne l'y retienne (`releaseArchived()`).
	 *
	 * ⚠️ `deleteInternal()` et non `delete()` : le départ est souvent fait par la personne elle-même,
	 * que `delete()` refuse (`Member::deleteItself`).
	 *
	 * Les annulations demandées (`retire()`) se verrouillent avant la première écriture
	 * (`SubscriptionRequestLib::lockForRequest()`), et leurs courriels partent après la transaction.
	 *
	 * Deux départs simultanés n'en font qu'un : le second attend le verrou du rattachement, le trouve archivé et n'écrit rien.
	 *
	 * @return bool si ce départ a été écrit
	 */
	public static function archive(Producer $e, \Collection $cSubscriptionRequestCancel = new \Collection()): bool {

		$e->expects(['id', 'amap', 'producer', 'user']);

		$e['status'] = Producer::ARCHIVED;

		// Le départ écrit dans l'AMAP, le rattachement, l'adhésion du membre et ses réglages d'accueil : chaque appelant
		// l'a ouverte avant, la page du rattachement (`page/producer.p.php`) comme la fermeture ou la fin de l'AMAP
		// (`CloseLib`), avant la transaction, où la migration qui peut y jouer ne joue pas, un DDL la validant.
		Producer::model()->beginTransaction();

			$eProducerLocked = Producer::model()
				->select('status')
				->whereId($e['id'])
				->getForUpdate();

			if($eProducerLocked['status'] !== Producer::ACTIVE) {
				Producer::model()->commit();
				return FALSE;
			}

			foreach($cSubscriptionRequestCancel as $eSubscriptionRequest) {

				if(SubscriptionRequestLib::lockForRequest($eSubscriptionRequest) === FALSE) {
					Producer::model()->commit();
					return FALSE;
				}

			}

			$eMember = self::getMember($e);

			self::update($e, ['status', ...self::prepareManageArchive($e)]);

			foreach($cSubscriptionRequestCancel as $eSubscriptionRequest) {
				SubscriptionRequestLib::createCancel($eSubscriptionRequest, SubscriptionRequest::PRODUCER);
			}

			if($eMember->notEmpty() and $eMember['leaving']) {
				\structure\MemberLib::deleteInternal($eMember);
			}

			self::release($e);

		Producer::model()->commit();

		foreach($cSubscriptionRequestCancel as $eSubscriptionRequest) {
			SubscriptionRequestLib::notifyCreated($eSubscriptionRequest);
		}

		return TRUE;

	}

	/**
	 * Le départ voulu par la ferme : `archive()`, puis un e-mail au bureau, à l'adresse de l'AMAP, qui
	 * reprend ce que le panneau de départ a pesé (`HeaderUi::leave()`). Le retrait par le bureau
	 * (`retire()`) et la fermeture (`CloseLib`) appellent `archive()` et n'envoient rien : le bureau y
	 * est l'auteur du geste.
	 *
	 * Les comptes se lisent avant `archive()`, qui fait de cette ligne un producteur archivé : ses
	 * référents ne la suivraient plus. L'e-mail ne part que si le départ est écrit, et ce qui est remis
	 * à `SendLib` reste sur le rattachement, sous `mailsNotified` : l'adresse, le contenu et l'adresse de
	 * réponse.
	 */
	public static function leave(Producer $e): void {

		$e->expects(['id', 'amap', 'producer']);

		$subscriptions = SubscriptionLib::countRunningByProducer($e);
		$holds = DistributionHolderLib::countUpcomingUnservedByProducer($e);
		$holdsFrom = DistributionHolderLib::getFirstUpcomingUnservedByProducer($e);
		self::fillOrdersDue(new \Collection([$e]));
		$cUserReferent = ReferentLib::getLastByProducer($e);

		if(self::archive($e)) {
			self::notifyLeave($e, $subscriptions, $holds, $holdsFrom, $cUserReferent);
		}

	}

	private static function notifyLeave(Producer $e, int $subscriptions, int $holds, ?string $holdsFrom, \Collection $cUserReferent): void {

		$eStructureAmap = \structure\StructureLib::getById($e['amap']);
		$eStructureProducer = \structure\StructureLib::getById($e['producer']);

		$content = MailUi::getProducerLeftMail($eStructureAmap, $eStructureProducer, $subscriptions, $e['ordersDue'], $holds, $holdsFrom, $cUserReferent);

		// Le bureau qui répond écrit à la ferme qui part. `legalEmail` est requis par le schéma de la
		// structure : aucune ferme n'est sans adresse, donc aucun repli sur celle de l'AMAP.
		$to = $eStructureAmap['legalEmail'];
		$replyTo = $eStructureProducer['legalEmail'];

		new \mail\SendLib()
			->setStructure($eStructureAmap)
			->setFromName($eStructureAmap['name'])
			->setTo($to)
			->setReplyTo($replyTo)
			->setContent(...$content)
			->send();

		$e['mailsNotified'] = [[$to, $content, $replyTo]];

	}

	/**
	 * Le retrait par le bureau, sur ce que `prepareArchive()` a posé : le choix de chaque souscription
	 * se construit depuis le formulaire (`leave[<souscription>]`), et celles à annuler deviennent des
	 * demandes au producteur dans la transaction du retrait. La ferme qui part n'a pas ce choix, une
	 * annulation y serait une demande adressée à elle-même : elle passe par `leave()`. Un producteur sorti
	 * depuis la lecture du panneau se refuse (`retire.archived`) : les choix du bureau ne s'écriraient pas.
	 */
	public static function retire(Producer $e, array $input): void {

		$e->expects(['cSubscriptionRunning']);

		$fw = new \FailWatch();

		foreach($e['cSubscriptionRunning'] as $eSubscription) {
			$eSubscription->buildIndex(['leave'], $input, $eSubscription['id']);
		}

		$fw->validate();

		$cSubscriptionRequestCancel = new \Collection();

		foreach($e['cSubscriptionRunning'] as $eSubscription) {

			if($eSubscription['leave'] === CustomerLib::LEAVE_CANCEL) {
				$cSubscriptionRequestCancel[] = $eSubscription['eSubscriptionRequestCancel'];
			}

		}

		if(
			self::archive($e, $cSubscriptionRequestCancel) === FALSE and
			$fw->ok()
		) {
			Producer::fail('retire.archived');
		}

	}

	/**
	 * `isSelling` sur le producteur : il a un catalogue dans la boutique que l'AMAP ouvre à ses adhérents, que sa
	 * sortie en retire (`closeShop()`). Une boutique éteinte garde ses catalogues, où personne ne commande.
	 */
	public static function fillSelling(Producer $e): void {

		$eShop = $e['amap']->conf(Configuration::class)->hasFeature('shop') ? \shop\ShopLib::getByAmap($e['amap']) : new \shop\Shop();

		$e['isSelling'] = (
			$eShop->notEmpty() and
			\shop\Range::model()
				->whereShop($eShop)
				->whereStructure($e['producer'])
				->exists()
		);

	}

	/**
	 * Ce que le panneau du retrait montre et que le retrait écrit, posé sur le producteur :
	 * `cSubscriptionRunning`, les souscriptions signées qui courent chez lui, chacune avec son compte
	 * au jour du retrait et l'annulation qu'elle demanderait (`SubscriptionLib::prepareLeave()`),
	 * puis `deliveringUntil`, le jour où il passera parmi les anciens : la liste du bureau le lit sur
	 * les mêmes livraisons (`fillDeliveringUntil()`).
	 */
	public static function prepareArchive(Producer $e): void {

		$cSubscriptionRunning = SubscriptionLib::getRunningByProducer($e);

		SubscriptionLib::prepareLeave($cSubscriptionRunning);

		$e['cSubscriptionRunning'] = $cSubscriptionRunning;

		self::fillDeliveringUntil(new \Collection([$e['id'] => $e]));

	}

	/**
	 * L'adhésion de la personne rattachée, vide si elle n'en a pas, avec `leaving` qui dit si le
	 * retrait de ce producteur la retirerait : les panneaux de retrait et de départ la lisent avant
	 * le geste, `archive()` au moment du geste. La ligne elle-même est écartée du décompte, pour que
	 * les deux lectures répondent pareil.
	 */
	public static function getMember(Producer $e): \structure\Member {

		$e->expects(['id', 'amap', 'user']);

		$eMember = \structure\MemberLib::getByUserAndStructure($e['user'], $e['amap']);

		if($eMember->empty()) {
			return $eMember;
		}

		$followsAnother = Producer::model()
			->whereAmap($e['amap'])
			->whereUser($e['user'])
			->whereStatus(Producer::ACTIVE)
			->whereId('!=', $e['id'])
			->exists();

		$eMember['leaving'] = ($eMember->isProducer() and $followsAnother === FALSE);

		return $eMember;

	}

	/**
	 * La réactivation par le bureau : la ligne redevient `ACTIVE` et retrouve ce qu'elle portait,
	 * donc la même présentation, les mêmes contrats et les mêmes référents qu'avant le retrait. Les
	 * annulations que le retrait avait demandées et qui attendent encore se retirent avec lui.
	 *
	 * Seule l'adhésion que le retrait a pu retirer est recréée, au rôle Producteur, et seulement si
	 * la personne n'a plus aucune adhésion à l'AMAP.
	 *
	 * ⚠️ L'existence se lit avant l'écriture, sans filtre de statut : sur un doublon,
	 * `MemberLib::create()` répond par un `rollBack()` qui défait aussi la transaction ouverte ici.
	 */
	public static function restore(Producer $e): void {

		$e->expects(['id', 'amap', 'user', 'producer' => Producer::LEGAL_SELECTION]);

		// Un filet, comme dans `create()` : la page de réactivation arrête déjà ce cas par `acceptRestore()`, qui lit `Producer::getRestoreRefusal()`
		if($e['producer']->getLegalMissing() !== []) {

			Producer::fail('restoreLegal');

			return;

		}

		Producer::model()->beginTransaction();

			// Relu sous verrou : la page l'a compté avant la transaction, pour `Producer::acceptRestore()`
			if(self::isFull($e['amap'], lock: TRUE)) {

				Producer::model()->commit();

				Producer::fail('full');

				return;

			}

			if(self::isShopFull($e)) {

				Producer::model()->commit();

				Producer::fail('shopFull');

				return;

			}

			$e['status'] = Producer::ACTIVE;

			self::update($e, ['status']);

			SubscriptionRequestLib::withdrawCancelByProducer($e);

			\structure\FeatureLib::updateFeature($e['producer'], 'hasAmap', TRUE);

			self::joinShop($e);

			if(\structure\MemberLib::getByUserAndStructure($e['user'], $e['amap'])->empty()) {

				\structure\MemberLib::create(new \structure\Member([
					'user' => $e['user'],
					'structure' => $e['amap'],
					'role' => \structure\RoleLib::getOne($e['amap'], 'producer'),
					'status' => \structure\Member::IN
				]));

			}

		Producer::model()->commit();

	}

	/**
	 * Un membre de qui pose une absence, ajouté ou retiré par l'interrupteur de sa rangée sur l'onglet
	 * Paramétrage, l'autre gardé tel que la ligne le porte.
	 *
	 * Le nom posté se traduit par un `match` et jamais par un cast : `'3'` vaudrait les deux bits, et un
	 * nom inconnu se refuse avant le calcul, faute de quoi le retirer laisserait l'ensemble intact et
	 * passerait `build()`.
	 *
	 * L'ensemble se recompose sur les deux membres du schéma, jamais par `get()` : une ligne qui porte
	 * encore le bit retiré du producteur (4) serait sinon refusée par le cast `set` à chaque geste.
	 *
	 * L'autre membre se relit sous verrou et non sur la ligne qu'a lue la route : deux clics partis
	 * avant la réponse du premier, un sur chaque rangée, se recouvrent au serveur, et le second
	 * écraserait sinon le premier en réécrivant ce qu'il avait lu avant lui. Le statut se relit sous
	 * le même verrou, un retrait pouvant passer entre la garde de la route et l'écriture.
	 */
	public static function updateAbsence(Producer $e, string $by, bool $value): void {

		$bit = match($by) {
			'customer' => Producer::CUSTOMER,
			'referent' => Producer::REFERENT,
			default => NULL
		};

		if($bit === NULL) {
			Producer::fail('absenceBy.check');
			return;
		}

		Producer::model()->beginTransaction();

			$eProducerLocked = Producer::model()
				->select(['absenceBy', 'status'])
				->whereId($e)
				->option('for-update')
				->get();

			// `commit()` et non `rollBack()`, qui remettrait toute la pile à zéro : rien n'est encore écrit.
			if($eProducerLocked->acceptUpdate() === FALSE) {
				Producer::model()->commit();
				Producer::fail('absenceBy.archived');
				return;
			}

			$absenceBy = [];

			foreach([Producer::CUSTOMER, Producer::REFERENT] as $member) {

				$kept = ($member === $bit) ? $value : $eProducerLocked['absenceBy']->value($member);

				if($kept) {
					$absenceBy[] = $member;
				}

			}

			$fw = new \FailWatch();

			$e->build(['absenceBy'], ['absenceBy' => $absenceBy]);

			if($fw->ok()) {
				self::update($e, ['absenceBy']);
			}

		Producer::model()->commit();

	}

	/** Le délai d'annonce du contenu des livraisons, saisi sur l'onglet Paramétrage (`doUpdateDelivery`). */
	public static function updateContentAnnounced(Producer $e, array $input): void {
		self::updateActive($e, 'contentAnnouncedDays', $input);
	}

	/** La copie des nouvelles souscriptions, l'interrupteur de l'onglet Paramétrage (`doUpdateEmail`). */
	public static function updateEmailSubscription(Producer $e, array $input): void {
		self::updateActive($e, 'emailSubscription', $input);
	}

	/** La présentation que l'AMAP écrit de la structure qui la livre (`doUpdateDescription`). */
	public static function updateDescription(Producer $e, array $input): void {
		self::updateActive($e, 'description', $input);
	}

	/**
	 * Une colonne du rattachement écrite tant qu'il est actif : le statut se relit sous verrou, comme dans
	 * `updateAbsence()`, un retrait (`archive()`) pouvant passer entre la garde de la route et l'écriture,
	 * et le geste d'une page restée ouverte reçoit l'alerte, et non une erreur.
	 */
	private static function updateActive(Producer $e, string $property, array $input): void {

		Producer::model()->beginTransaction();

			$eProducerLocked = Producer::model()
				->select(['status'])
				->whereId($e)
				->option('for-update')
				->get();

			// `commit()` et non `rollBack()`, qui remettrait toute la pile à zéro : rien n'est encore écrit.
			if($eProducerLocked->acceptUpdate() === FALSE) {
				Producer::model()->commit();
				Producer::fail($property.'.archived');
				return;
			}

			$fw = new \FailWatch();

			$e->build([$property], $input);

			if($fw->ok()) {
				self::update($e, [$property]);
			}

		Producer::model()->commit();

	}

	/**
	 * La demande du bureau de gérer les contrats de la structure qui livre (`doRequestManage`). L'état se relit
	 * sous verrou : deux demandes croisées n'en écrivent qu'une, et un refus ou un retrait passé entre la garde
	 * de la route et l'écriture fait courir le délai. La réponse précédente s'efface, la demande ouvrant un
	 * nouveau tour, et le courriel part après le `commit()`, comme `ReferentLib::notifyCreated()`.
	 */
	public static function requestManage(Producer $e): void {

		$e->expects(['id', 'amap', 'producer']);

		Producer::model()->beginTransaction();

			$eProducerLocked = Producer::model()
				->select(['status', 'manage', 'manageRequestedAt', 'manageAnsweredAt', 'producer' => ['status']])
				->whereId($e)
				->option('for-update')
				->get();

			// `commit()` et non `rollBack()`, qui remettrait toute la pile à zéro : rien n'est encore écrit.
			if($eProducerLocked->acceptRequestManage() === FALSE) {
				Producer::model()->commit();
				Producer::fail('manageRequest');
				return;
			}

			$e['manage'] = Producer::REQUESTED;
			$e['manageRequestedAt'] = \Clock::datetime();
			$e['manageRequestedBy'] = \user\ConnectionLib::getOnline();
			$e['manageAnsweredAt'] = NULL;
			$e['manageAnsweredBy'] = new \user\User();

			self::update($e, ['manage', 'manageRequestedAt', 'manageRequestedBy', 'manageAnsweredAt', 'manageAnsweredBy']);

		Producer::model()->commit();

		$e['mailsNotified'] = self::notifyManageRequested($e);

	}

	/**
	 * Le retrait de l'autorisation par le bureau (`doRemoveManage`), de la forme de `requestManage()`. Il écrit
	 * la réponse comme le retrait de la structure (`answerManage()`) : le délai de la demande suivante court
	 * depuis lui, et la fiche dit qui a retiré. La structure l'apprend par courriel, n'ayant fait aucun geste.
	 */
	public static function removeManage(Producer $e): void {

		$e->expects(['id', 'amap', 'producer']);

		$e['mailsNotified'] = [];

		Producer::model()->beginTransaction();

			$eProducerLocked = Producer::model()
				->select(['status', 'manage'])
				->whereId($e)
				->option('for-update')
				->get();

			if($eProducerLocked->acceptRemoveManage() === FALSE) {
				Producer::model()->commit();
				Producer::fail('manageRemove');
				return;
			}

			$e['manage'] = Producer::NONE;
			$e['manageAnsweredAt'] = \Clock::datetime();
			$e['manageAnsweredBy'] = \user\ConnectionLib::getOnline();

			self::update($e, ['manage', 'manageAnsweredAt', 'manageAnsweredBy']);

		Producer::model()->commit();

		$e['mailsNotified'] = self::notifyManageRemoved($e);

	}

	/**
	 * L'annulation par le bureau d'une demande en attente (`doCancelManage`), de la forme de `requestManage()`.
	 * Elle garde la demande et n'écrit aucune réponse, comme `prepareManageArchive()` pour une demande
	 * en attente : le délai court depuis la demande, sans quoi annuler puis redemander vaudrait une relance
	 * sans limite. La structure n'a rien à faire, rien ne la prévient.
	 */
	public static function cancelManage(Producer $e): void {

		$e->expects(['id', 'amap', 'producer']);

		$e['mailsNotified'] = [];

		Producer::model()->beginTransaction();

			$eProducerLocked = Producer::model()
				->select(['status', 'manage'])
				->whereId($e)
				->option('for-update')
				->get();

			if($eProducerLocked->acceptCancelManage() === FALSE) {
				Producer::model()->commit();
				Producer::fail('manageCancel');
				return;
			}

			$e['manage'] = Producer::NONE;

			self::update($e, ['manage']);

		Producer::model()->commit();

	}

	/**
	 * La relance par le bureau d'une demande en attente (`doRemindManage`), de la forme de `requestManage()`.
	 * Elle renvoie le courriel de la demande et en reporte la date, une fois par jour au plus, comme
	 * `SubscriptionLib::remindRenewal()` : le délai d'une annulation qui suit court donc depuis la relance.
	 */
	public static function remindManage(Producer $e): void {

		$e->expects(['id', 'amap', 'producer']);

		$e['mailsNotified'] = [];

		Producer::model()->beginTransaction();

			$eProducerLocked = Producer::model()
				->select(['status', 'manage', 'manageRequestedAt', 'producer' => ['status']])
				->whereId($e)
				->option('for-update')
				->get();

			if($eProducerLocked->acceptRemindManage() === FALSE) {
				Producer::model()->commit();
				Producer::fail('manageRemind');
				return;
			}

			if($eProducerLocked->isManageRequestedToday()) {
				Producer::model()->commit();
				Producer::fail('manageRemindedToday');
				return;
			}

			$e['manageRequestedAt'] = \Clock::datetime();
			$e['manageRequestedBy'] = \user\ConnectionLib::getOnline();

			self::update($e, ['manageRequestedAt', 'manageRequestedBy']);

		Producer::model()->commit();

		$e['mailsNotified'] = self::notifyManageRequested($e);

	}

	/**
	 * La réponse de la structure qui livre (`doUpdateManage`) : accorder, refuser une demande ou retirer un
	 * accord, jugée par l'étape `answer` sur l'état relu sous verrou. Seul l'accord d'une demande en cours
	 * prévient le bureau : un accord sans demande n'a personne qui l'attend, et le refus comme le retrait se
	 * lisent sur sa fiche.
	 */
	public static function answerManage(Producer $e, ?string $manage): void {

		$e->expects(['id', 'amap', 'producer']);

		$e['mailsNotified'] = [];

		Producer::model()->beginTransaction();

			$eProducerLocked = Producer::model()
				->select(['status', 'manage', 'manageRequestedAt', 'manageRequestedBy'])
				->whereId($e)
				->option('for-update')
				->get();

			if($eProducerLocked->acceptUpdate() === FALSE) {
				Producer::model()->commit();
				Producer::fail('manage.archived');
				return;
			}

			$managePrevious = $eProducerLocked['manage'];

			$e['manage'] = $managePrevious;
			$e['manageRequestedAt'] = $eProducerLocked['manageRequestedAt'];
			$e['manageRequestedBy'] = $eProducerLocked['manageRequestedBy'];

			$fw = new \FailWatch();

			$e->build(['manage'], ['manage' => $manage]);

			if($fw->ok()) {

				$e['manageAnsweredAt'] = \Clock::datetime();
				$e['manageAnsweredBy'] = \user\ConnectionLib::getOnline();

				self::update($e, ['manage', 'manageAnsweredAt', 'manageAnsweredBy']);

			}

		Producer::model()->commit();

		if(
			$fw->ok() and
			$managePrevious === Producer::REQUESTED and
			$e['manage'] === Producer::GRANTED
		) {
			$e['mailsNotified'] = self::notifyManageGranted($e);
		}

	}

	private static function notifyManageRequested(Producer $e): array {

		$eStructureAmap = \structure\StructureLib::getById($e['amap']);
		$eStructureProducer = \structure\StructureLib::getById($e['producer']);

		$url = \Lime::getUrl().ProducerUi::urlDelivery($eStructureProducer, $e);
		$content = MailUi::getManageRequestedMail($eStructureAmap, $eStructureProducer, $url);

		return self::sendToProducer($eStructureAmap, $eStructureProducer, $content);

	}

	private static function notifyManageRemoved(Producer $e): array {

		$eStructureAmap = \structure\StructureLib::getById($e['amap']);
		$eStructureProducer = \structure\StructureLib::getById($e['producer']);

		$url = \Lime::getUrl().ProducerUi::urlDelivery($eStructureProducer, $e);
		$content = MailUi::getManageRemovedMail($eStructureAmap, $eStructureProducer, $e['manageAnsweredBy'], $url);

		return self::sendToProducer($eStructureAmap, $eStructureProducer, $content);

	}

	/**
	 * L'information de la reprise de l'ancien accord des référents
	 * (`commercialisation/amap/migration/2026-11-29-amap-gestion-par-l-amap-reprise.php`), dans sa
	 * transaction : `SendLib` met le courriel en attente dans la base commune, avec la ligne reprise.
	 */
	public static function notifyManageTakenOver(Producer $e): array {

		$e->expects(['id', 'amap', 'producer']);

		$eStructureAmap = \structure\StructureLib::getById($e['amap']);
		$eStructureProducer = \structure\StructureLib::getById($e['producer']);

		$url = \Lime::getUrl().ProducerUi::urlDelivery($eStructureProducer, $e);
		$content = MailUi::getManageTakenOverMail($eStructureAmap, $eStructureProducer, $url);

		return self::sendToProducer($eStructureAmap, $eStructureProducer, $content);

	}

	/** La structure qui livre répond à l'adresse de l'AMAP, comme aux autres courriels de l'AMAP à une structure qui livre. */
	private static function sendToProducer(\structure\Structure $eStructureAmap, \structure\Structure $eStructureProducer, array $content): array {

		$to = $eStructureProducer['legalEmail'];
		$replyTo = $eStructureAmap['legalEmail'];

		new \mail\SendLib()
			->setStructure($eStructureAmap)
			->setFromName($eStructureAmap['name'])
			->setTo($to)
			->setReplyTo($replyTo)
			->setContent(...$content)
			->send();

		return [[$to, $content, $replyTo]];

	}

	/**
	 * L'accord, à la personne qui a demandé, relue au moment d'envoyer : entre la demande et la réponse, elle a
	 * pu quitter le bureau ou fermer son compte, et le courriel lui dirait alors qu'elle gère une AMAP qu'elle
	 * ne gère plus. Il va dans ce cas à l'adresse de l'AMAP, comme celui du départ (`notifyLeave()`). La règle
	 * de `Structure::canManageBy()` se lit par `MemberLib::isAdmin()`, le compte n'étant pas en ligne.
	 */
	private static function notifyManageGranted(Producer $e): array {

		$eStructureAmap = \structure\StructureLib::getById($e['amap']);
		$eStructureProducer = \structure\StructureLib::getById($e['producer']);

		$eUserRequester = \user\User::model()
			->select(['id', 'email', 'status'])
			->whereId($e['manageRequestedBy'])
			->get();

		$reaches = (
			$eUserRequester->notEmpty() and
			$eUserRequester['status'] === \user\User::ACTIVE and
			$eUserRequester['email'] !== NULL and
			\structure\MemberLib::isAdmin($eUserRequester, $eStructureAmap)
		);

		$to = $reaches ? $eUserRequester['email'] : $eStructureAmap['legalEmail'];
		$replyTo = $eStructureProducer['legalEmail'];

		$content = MailUi::getManageGrantedMail($eStructureAmap, $eStructureProducer, $e['manageRequestedAt'], $reaches);

		new \mail\SendLib()
			->setStructure($eStructureAmap)
			->setFromName($eStructureAmap['name'])
			->setTo($to)
			->setReplyTo($replyTo)
			->setContent(...$content)
			->send();

		return [[$to, $content, $replyTo]];

	}

	/**
	 * Les dates désignables que le panneau « Choisir les dates » a montrées : celles de la période
	 * construite (`Producer::properties()`, étape `period`).
	 */
	public static function getDesignableByPeriod(Producer $e, \Collection $cDistributionDesignable): \Collection {

		$e->expects(['datesStartAt', 'datesEndAt']);

		return $cDistributionDesignable->find(fn(Distribution $eDistribution) => (
			$eDistribution['shopDate']['deliveryDate'] >= $e['datesStartAt'] and
			$eDistribution['shopDate']['deliveryDate'] <= $e['datesEndAt']
		));

	}

	/**
	 * Le rythme et la période retenus, par le bureau ou par le producteur, et les dates tenues
	 * alignées sur les cases du panneau (`DistributionHolderLib::synchronizeByProducer()`), ensemble
	 * ou pas du tout : un rythme écrit sans ses dates ferait lire sur la ligne de chaque date des
	 * exceptions que personne n'a voulues.
	 *
	 * Sans rythme, la période n'a servi qu'à borner le calendrier du panneau et ne se garde pas
	 * (`amap.yml`). Le rythme ne crée jamais de date tenue : seules les cases postées le font.
	 *
	 * L'AMAP se verrouille avant la ligne du producteur (`DistributionLib::lockAmap()`) : la
	 * synchronisation la prend, et la fermeture de l'AMAP prend l'AMAP puis ses producteurs
	 * (`CloseLib::lockForClose()`). Écrire le producteur d'abord croiserait les deux gestes.
	 *
	 * `$cDistributionOpen` porte les dates que le panneau laissait décocher à son ouverture, dont le
	 * retrait se refuse quand il n'est plus possible (`DistributionHolderLib::synchronizeByProducer()`).
	 *
	 * Quand le producteur enregistre (`$isAnswered`), `datesAnsweredAt` avance jusqu'à la dernière date que
	 * le panneau montrait : une date ajoutée laissée décochée a reçu sa réponse, et l'écran ne la redemande
	 * pas (`DistributionLib::getAdded()`).
	 */
	public static function updateDates(Producer $e, \Collection $cDistributionDesignable, \Collection $cDistribution, \Collection $cDistributionOpen = new \Collection(), bool $isAnswered = FALSE): \Collection {

		$e->expects(['amap', 'datesFrequency', 'datesAnsweredAt']);

		if($e['datesFrequency'] === NULL) {
			$e['datesStartAt'] = NULL;
			$e['datesEndAt'] = NULL;
		}

		if($isAnswered and $cDistributionDesignable->notEmpty()) {
			$e['datesAnsweredAt'] = max($e['datesAnsweredAt'], $cDistributionDesignable->last()['shopDate']['deliveryDate']);
		}

		Producer::model()->beginTransaction();

			DistributionLib::lockAmap($e['amap']);

			self::update($e, [...self::getPropertiesDates(), 'datesAnsweredAt']);

			$cDistributionAdded = DistributionHolderLib::synchronizeByProducer($e, $cDistributionDesignable, $cDistribution, $cDistributionOpen);

		Producer::model()->commit();

		return $cDistributionAdded;

	}

}
?>

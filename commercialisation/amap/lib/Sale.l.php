<?php
namespace amap;

/**
 * Les ventes d'une distribution, vues du producteur : ce qu'il reste à créer sur une date, et le
 * geste qui le crée (lot A, morceau A1, R5 à R7).
 *
 * Un Lib sans module à lui, comme `shop\SaleLib` : la vente appartient à `selling`, l'AMAP ne fait
 * que dire qui doit en recevoir une et ce qu'elle porte. Toute écriture passe donc par
 * `\selling\SaleLib` et `\selling\ItemLib`, jamais par un `insert()` d'ici.
 */
class SaleLib {

	/**
	 * Les états d'une vente dont rien n'est encaissé : jamais réglée, réglée en attente d'encaissement,
	 * ou dont l'encaissement a échoué.
	 */
	public const PAYMENT_DUE = [NULL, \selling\Sale::NOT_PAID, \selling\Sale::FAILED];

	/**
	 * Les états d'une vente qui reste à régler, en tout ou en partie : ce que la feuille de
	 * distribution fait pointer, pour son reste, comme l'onglet Règlements le compte.
	 */
	public const PAYMENT_OWED = [...self::PAYMENT_DUE, \selling\Sale::PARTIAL_PAID];

	/**
	 * Si l'adhérent doit encore de quoi régler cette vente ou cette facture : un état de `PAYMENT_OWED`,
	 * sur un document positif. Un avoir n'est jamais à régler : il ne s'encaisse pas, et son reste, lu
	 * dans le sens du document, est négatif. L'ajouter au reste dû le retrancherait de ce que l'adhérent
	 * donne, et « Réglé » l'enregistrerait comme un encaissement négatif.
	 */
	public static function isOwed(\selling\Sale|\selling\Invoice $ePayer): bool {

		$ePayer->expects(['paymentStatus', 'priceExcludingVat']);

		return (
			$ePayer->isCreditNote() === FALSE and
			in_array($ePayer['paymentStatus'], self::PAYMENT_OWED, TRUE)
		);

	}

	/**
	 * Si cette vente ou cette facture est à régler (`isOwed()`) sans que rien n'y soit encore encaissé
	 * (`PAYMENT_DUE`) : elle se doit en entier.
	 */
	public static function isDue(\selling\Sale|\selling\Invoice $ePayer): bool {

		return (
			self::isOwed($ePayer) and
			in_array($ePayer['paymentStatus'], self::PAYMENT_DUE, TRUE)
		);

	}

	/**
	 * Où mène une notification de vente du bureau : la fiche de l'adhérent, une AMAP n'ayant pas de page de vente. La
	 * vente est relue, la notification ne portant que son identifiant ; effacée depuis ou sans adhérent, elle mène à
	 * la liste des adhérents.
	 */
	public static function getNotificationUrl(\notification\Notification $eNotification): string {

		$eNotification->expects(['eStructure', 'reference']);

		$eSale = \selling\Sale::model()
			->select(['customer'])
			->whereId($eNotification['reference'])
			->whereStructure($eNotification['eStructure'])
			->get();

		return ($eSale->empty() or $eSale['customer']->empty()) ?
			\structure\StructureUi::urlAmapCustomers($eNotification['eStructure']) :
			CustomerUi::url($eSale['customer']);

	}

	/**
	 * Crée les ventes de cette date pour ce producteur, et complète celles qui existent déjà.
	 *
	 * Trois cas par adhérent, et un seul des trois écrit une vente neuve : sans vente valable sur la
	 * date, une vente neuve avec ses lignes ; avec une vente qui accepte une ligne de plus, la ligne
	 * s'y ajoute ; avec une vente qui refuse, rien n'est écrit pour lui et il est compté à part
	 * (`fillSales()`).
	 *
	 * ⚠️ Ce qui décide du troisième cas est `acceptCreateItems()` et rien d'autre : la liste des
	 * refus (vente de marché, vente facturée, statut hors liste, composition clôturée) vit dans
	 * `selling`, et
	 * `ItemLib::createCollection()` ne la consulte pas d'elle-même. Une seconde vente n'est pas
	 * possible pour ce couple : `getByDistribution()` borne sur les deux listes, donc toute vente que
	 * `acceptCreateItems()` accepterait tombe dans le second cas avant qu'on en construise une, et
	 * l'étape `shopDate` de `Sale` refuse les autres dès que la première est dans
	 * `\shop\SaleLib::getValidStatuses()`.
	 *
	 * ⚠️ Les adhérents à servir et les ventes de la date se lisent sous le verrou de la distribution,
	 * première lecture de la transaction : le geste du producteur, la tâche horaire ou un second onglet
	 * passent l'un après l'autre, et le second ne trouve plus rien à servir au lieu de créer une
	 * seconde vente par adhérent. Sous ce verrou se rejugent aussi l'état et le jour de la date, que
	 * l'annulation et le déplacement écrivent derrière le même : une date annulée pendant l'attente
	 * rend `salesNone`, et une date déplacée donne aux ventes son nouveau jour et ses points.
	 * Un refus de `build()` lève la `FailAction` avant la moindre écriture,
	 * et `commit()` rend alors le verrou sans défaire la transaction d'un appelant.
	 *
	 * ⚠️ Chaque vente neuve consomme un numéro de document que rien ne rend
	 * (`\selling\SaleLib::create()` appelle `ConfigurationLib::getNextDocumentSales()` sans
	 * condition) : c'est pour cela que le geste passe derrière une confirmation côté écran.
	 *
	 * Une souscription dont le produit n'a pas de taux de TVA est sautée (`extractUntaxed()`) : sa ligne
	 * s'écrirait sans taux. La fiche de la date nomme le produit tant que son taux manque
	 * (`cProductUntaxed`). Sa ligne d'engagement ne reçoit pas de marque (`saleCreatedAt`), donc
	 * `SubscriptionDistributionLib::selectMissing()` la rend au passage qui suit le taux reparamétré.
	 * Une commande par date dont un seul des produits est sauté se marque avec ses autres produits :
	 * la ligne de vente née sur la date porte sa souscription, et l'anti-join de `selectMissing()`
	 * l'écartait déjà tant que la vente vivait.
	 * Quand tout est sauté, le refus est `salesVat` et non `salesNone`, qui dirait au producteur qu'il
	 * n'y a rien à faire.
	 *
	 * Les lignes d'engagement servies reçoivent leur marque dans la transaction des ventes
	 * (`SubscriptionDistributionLib::markSaleCreated()`), celles d'un adhérent dont la vente refuse
	 * une ligne de plus non : la passe des ventes ne les sert qu'une fois, et une vente que le
	 * producteur supprime ou annule ensuite ne revient pas.
	 *
	 * La naissance n'annonce pas la fin des commandes : le producteur la reçoit à la plus tardive de
	 * ses fermetures sur la date, au passage de la tâche qui suit (`announceEndedByProducers()`), ses
	 * paniers pouvant naitre quand un de ses contrats en commande par date prend encore des commandes.
	 *
	 * Rend les ventes créées et celles qui existaient et reçoivent un panier de plus (`completed`).
	 *
	 * @param array<int, int> $skipped le nombre de souscriptions sautées, par identifiant de produit
	 */
	public static function createByDistribution(Producer $eProducer, Distribution $eDistribution): \Collection {

		$eProducer->expects(['producer']);
		$eDistribution->expects(['shopDate' => ['points']]);

		$eStructure = $eProducer['producer'];

		// Le taux de TVA d'une ligne se lit sur la structure productrice, et `getVatRates()` y exige le
		// pays et le code postal légaux (`Structure::getVatZone()`). Le dire ici fait échouer l'appelant
		// sur le nom de la propriété qui lui manque, plutôt que six niveaux plus bas, dans le calcul d'un taux.
		$eStructure->expects(['legalCountry', 'legalPostcode']);

		\selling\Sale::model()->beginTransaction();

		try {

			$eDistributionLocked = Distribution::model()
				->select(['status', 'shopDate' => ['deliveryDate', 'points']])
				->whereId($eDistribution)
				->getForUpdate();

			// L'annulation et le déplacement de la date prennent le même verrou : la date se rejuge et
			// son jour se relit ici, une date annulée pendant l'attente ne se sert pas.
			if($eDistributionLocked->empty() or $eDistributionLocked['status'] !== Distribution::ACTIVE) {

				Distribution::fail('salesNone');

				$cSale = new \Collection();

			} else {

				$eDistribution['shopDate']['deliveryDate'] = $eDistributionLocked['shopDate']['deliveryDate'];
				$eDistribution['shopDate']['points'] = $eDistributionLocked['shopDate']['points'];

				$cSale = self::createByDistributionLocked($eProducer, $eDistribution);

			}

		} catch(\FailAction $e) {
			\selling\Sale::model()->commit();
			throw $e;
		}

		\selling\Sale::model()->commit();

		return $cSale;

	}

	/** `createByDistribution()` sous le verrou de la distribution, dans sa transaction. */
	private static function createByDistributionLocked(Producer $eProducer, Distribution $eDistribution): \Collection {

		$eStructure = $eProducer['producer'];

		$cCustomer = self::getPendingCustomers($eProducer, $eDistribution, Subscription::getSelection());
		$cCustomerUntaxed = self::extractUntaxed($eStructure, $cCustomer);

		self::fillCustomerSubscriptions($cCustomer);

		// La vente nait au lieu de la date (`buildSale()`).
		DistributionLib::fillPoints(new \Collection([$eDistribution['id'] => $eDistribution]));

		$cSaleExisting = self::getByDistribution($eStructure, $eDistribution);

		$cSaleCreate = new \Collection();
		$cSaleComplete = new \Collection();

		$cSubscriptionDistributionSold = new \Collection();

		foreach($cCustomer as $customerId => $eCustomer) {

			$eSale = $cSaleExisting->offsetExists($customerId) ? $cSaleExisting[$customerId] : new \selling\Sale();

			if($eSale->notEmpty()) {

				if($eSale->acceptCreateItems()) {
					$cSaleComplete[$customerId] = $eSale;
				} else {
					continue;
				}

			} else {

				$eSale = self::buildSale($eProducer, $eDistribution, $eCustomer);
				$cSaleCreate[$customerId] = $eSale;

			}

			$eSale['cItemCreate'] = self::prepareItems($eStructure, $eSale, $eCustomer);

			foreach($eCustomer['cSubscription'] as $eSubscription) {
				$cSubscriptionDistributionSold->appendCollection($eSubscription['cSubscriptionDistribution']);
			}

		}

		if($cSaleCreate->empty() and $cSaleComplete->empty()) {

			if($cCustomerUntaxed->empty()) {
				Distribution::fail('salesNone');
			} else {
				Distribution::fail('salesVat', [self::groupByProduct($cCustomerUntaxed)]);
			}

			return new \Collection();

		}

		foreach($cSaleCreate as $eSale) {
			// `create()` crée lui-même les lignes posées sur `cItemCreate` : un second appel à
			// `createCollection()` les écrirait en double.
			\selling\SaleLib::create($eSale);
		}

		foreach($cSaleComplete as $eSale) {
			\selling\ItemLib::createCollection($eSale, $eSale['cItemCreate']);
		}

		SubscriptionDistributionLib::markSaleCreated($cSubscriptionDistributionSold);

		foreach($cSaleCreate as $eSale) {
			$eSale['completed'] = FALSE;
		}

		foreach($cSaleComplete as $customerId => $eSale) {
			$eSale['completed'] = TRUE;
			$cSaleCreate[$customerId] = $eSale;
		}

		return $cSaleCreate;

	}

	/**
	 * Le cron des ventes (A2, `amap/cron/sale:create`), qui passe toutes les heures : les ventes dues
	 * sur toutes les AMAP.
	 *
	 * Ce qui est déjà servi se lit par `SubscriptionDistributionLib::selectMissing()`, que
	 * `createByDistribution()` emprunte : la marque des lignes servies une fois (`saleCreatedAt`), et
	 * l'anti-join sur les lignes de vente vivantes. Une date manquée par un passage sans cron se
	 * rattrape donc au suivant, tant qu'elle n'est pas passée, et une vente supprimée ou annulée par le
	 * producteur ne se recrée pas. Une date passée ne revient que si le bureau l'a rétablie
	 * (`createResumedByDistributions()`).
	 */
	public static function createDue(): void {

		self::createDueByDistributions(DistributionLib::getForSales());
		self::createResumedByDistributions(DistributionLib::getForSalesResumed(), isPass: TRUE);

	}

	/**
	 * Les ventes dues sur ces dates, chaque producteur à son moment (`getDueAt()`).
	 *
	 * Le même geste que celui du producteur, couple par couple, sans membre connecté : la vente naît
	 * sans auteur (cadrage A, § 3.3). La tâche passe toutes les heures (`page/cron/sale.p.php`) : une
	 * vente qui attend la fermeture des commandes naît dans l'heure qui la suit. Un producteur retiré
	 * de l'AMAP en reçoit encore tant qu'il doit des paniers (`ProducerLib::getDeliveringSql()`).
	 *
	 * ⚠️ Un couple refusé ne doit pas arrêter les suivants, d'où le `catch` autour de chacun. Deux
	 * refus y passent. `salesNone` est le cas ordinaire d'une date déjà servie, ou dont toutes les
	 * ventes refusent une ligne de plus : il se tait, sinon chaque passage tracerait chaque date servie.
	 * `salesVat` se tait aussi : le produit sans taux est déjà signalé au producteur sur la date, et
	 * le couple se rejoue au passage qui suit le taux reparamétré.
	 * Tout autre refus, celui d'un `build()` sur un adhérent, levé avant toute écriture, se trace par
	 * `trigger_error()`, que l'équipe lit dans les erreurs de dev comme celles des autres crons : rien
	 * ne le montre au producteur, et le couple se rejoue au passage suivant.
	 *
	 * Un producteur dont la base ne s'ouvre pas compte aussi parmi les refusés (`openInPass()`), sur toutes ses
	 * dates du passage, qui ne la rouvre pas pour chacune. Une erreur levée en créant les ventes d'un couple
	 * n'écrit rien de lui, se journalise avec sa structure et sa date, et laisse passer les suivants comme dans
	 * `deliverDueBy()` : le couple compte parmi les refusés et se rejoue au passage suivant (décidé le 2026-12-27).
	 *
	 * Les ventes nées, la fin des commandes s'annonce à chaque producteur à sa fermeture
	 * (`announceEndedByProducers()`), puis à l'AMAP à la dernière (`announceEndedByDistributions()`).
	 * Les deux lisent le même ensemble de producteurs (`getEndAnnouncedByProducer()`) à la même heure :
	 * aucun n'est annoncé deux fois, et seul un producteur qui entre sur la date après l'annonce de
	 * l'AMAP est oublié (`announceEndedByProducers()`, « Limites connues »).
	 *
	 * Une annonce en erreur se journalise et laisse partir les autres. Levée avant sa marque, elle repart au passage
	 * suivant ; après, elle ne repart pas, pour ne pas écrire deux fois aux mêmes.
	 */
	public static function createDueByDistributions(\Collection $cDistribution): void {

		if($cDistribution->empty()) {
			return;
		}

		// Une seule heure pour les naissances et les deux annonces : un producteur dont l'instant
		// tomberait entre deux lectures serait annoncé sans que ses ventes soient nées, donc sans
		// e-mail, ou écarté de l'annonce de l'AMAP sans avoir reçu la sienne.
		$now = \Clock::datetime();

		$cProducer = self::getProducersDelivering($cDistribution);
		$terms = SubscriptionDistributionLib::getSaleTerms($cProducer, $cDistribution);

		[$refused, $unopened] = self::createDueByTerms($cDistribution, $cProducer, $terms, $now);

		// L'annonce n'écrit que sous l'AMAP de la date, qu'elle ouvre (`announceEndedByDistributions()`).
		self::announceEnded($cDistribution, $cProducer, $terms, $refused, $unopened, $now);

	}

	/**
	 * Les ventes de dates passées que le bureau a rétablies (`DistributionLib::restoreCollection()`), créées et
	 * livrées par les deux chemins de la tâche. Le geste les crée, puis la tâche reprend chaque heure les dates où il
	 * en manque (`DistributionLib::getForSalesResumed()`) : `salesResumed` s'efface quand le dernier panier est vendu.
	 * La fin de leurs commandes ne s'annonce pas, leur jour est derrière.
	 *
	 * Un producteur sorti depuis livrait ce jour-là : ses paniers sans vente le ramènent parmi ceux qui livrent
	 * (`ProducerLib::getUnsoldSql()`), et il reprend sa place dans la boutique le temps que ses ventes naissent.
	 *
	 * Un refus se journalise au geste, ou au premier passage d'après minuit pour une date rétablie le jour même, et non
	 * à chaque reprise (`$isPass`) : celui que rien ne lève s'écrirait toutes les heures, sans fin.
	 */
	public static function createResumedByDistributions(\Collection $cDistribution, bool $isPass = FALSE): void {

		if($cDistribution->empty()) {
			return;
		}

		// Relues dans l'état rétabli, et rangées par identifiant comme la tâche les lit.
		$cDistribution = DistributionLib::getByIds($cDistribution->getIds(), index: 'id');
		$cProducer = self::getProducersDelivering($cDistribution);

		$cProducerArchived = $cProducer->find(fn(Producer $e) => $e['status'] === Producer::ARCHIVED);
		ProducerLib::resumeShop($cProducerArchived);

		$now = \Clock::datetime();
		$cDistributionLogged = $isPass
			? $cDistribution->find(fn(Distribution $e) => substr($now, 0, 13) === new \DateTimeImmutable($e['shopDate']['deliveryDate'])->modify('+1 day')->format('Y-m-d').' 00')
			: $cDistribution;

		self::createDueByTerms($cDistribution, $cProducer, SubscriptionDistributionLib::getSaleTerms($cProducer, $cDistribution), $now, $cDistributionLogged);

		self::deliverDueBy(new DistributionModel()->whereId('IN', $cDistribution));

		if($cProducerArchived->notEmpty()) {
			ProducerLib::releaseArchived(new ProducerModel()->whereId('IN', $cProducerArchived));
		}

		self::fillProducersLeft($cDistribution, $cProducer);

		foreach($cDistribution as $eDistribution) {
			if($eDistribution['cProducerLeft']->empty()) {
				$eDistribution['salesResumed'] = FALSE;
				DistributionLib::update($eDistribution, ['salesResumed']);
			}
		}

	}

	/**
	 * Parmi ces dates, celles déjà passées que le bureau a rétablies et où des ventes manquent encore, chacune avec
	 * les producteurs concernés (`cProducerLeft`) : une base qui ne s'est pas ouverte, une erreur, un refus. Sans
	 * date rétablie, aucune lecture.
	 */
	public static function getResumedLeft(\Collection $cDistribution): \Collection {

		$cDistributionResumed = $cDistribution->find(fn(Distribution $e) => (
			$e['salesResumed'] and
			$e['status'] === Distribution::ACTIVE and
			$e['shopDate']['deliveryDate'] < \Clock::date()
		));

		if($cDistributionResumed->empty()) {
			return $cDistributionResumed;
		}

		self::fillProducersLeft($cDistributionResumed, self::getProducersDelivering($cDistributionResumed));

		return $cDistributionResumed->find(fn(Distribution $e) => $e['cProducerLeft']->notEmpty());

	}

	/**
	 * Pose sur chaque date les producteurs dont un panier y attend encore sa vente (`cProducerLeft`), et parmi eux ceux
	 * dont un produit n'a pas de taux de TVA (`cProducerUntaxed`) : la vente ne naitra qu'une fois ce taux renseigné.
	 */
	private static function fillProducersLeft(\Collection $cDistribution, \Collection $cProducer): void {

		$ccSubscriptionDistribution = SubscriptionDistributionLib::getMissingByProducersAndDistributions($cProducer, $cDistribution, [
			'customerProducer' => ['name'],
			'product' => ['name', 'profile', 'vat'],
			'contract' => ['producer', 'paymentMode', 'invoicing'],
			'unitPrice', 'number', 'paymentMode', 'invoicing'
		]);

		foreach($cDistribution as $eDistribution) {

			$eDistribution['cProducerLeft'] = new \Collection();
			$eDistribution['cProducerUntaxed'] = new \Collection();

			$ccSubscriptionDistributionProducer = ($ccSubscriptionDistribution[$eDistribution['id']] ?? new \Collection())
				->reindex(['subscription', 'contract', 'producer']);

			foreach($ccSubscriptionDistributionProducer as $producerId => $cSubscriptionDistribution) {

				$eProducer = $cProducer[$producerId];
				$eDistribution['cProducerLeft'][$producerId] = $eProducer;

				if(self::extractUntaxed($eProducer['producer'], self::aggregateCustomers($cSubscriptionDistribution))->notEmpty()) {
					$eDistribution['cProducerUntaxed'][$producerId] = $eProducer;
				}

			}

		}

	}

	private static function getProducersDelivering(\Collection $cDistribution): \Collection {

		return Producer::model()
			->select(Producer::getSelection())
			->whereAmap('IN', $cDistribution->getColumnCollection('amap'))
			->where('('.ProducerLib::getDeliveringSql('m1').' OR '.ProducerLib::getUnsoldSql('m1.id', $cDistribution).')')
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * La naissance des ventes de chaque couple d'une date et d'un producteur dont l'instant est arrivé
	 * (`createDueByDistributions()`). L'erreur de l'un n'arrête pas les autres, un passage suivant le rejoue.
	 * Un refus ne se journalise que sur les dates de `$cDistributionLogged`, toutes par défaut ; une erreur, toujours.
	 *
	 * @return array{array<int, array<int, true>>, array<int, true>} les couples refusés, par distribution puis
	 *   rattachement, et les structures dont la base ne s'est pas ouverte
	 */
	private static function createDueByTerms(\Collection $cDistribution, \Collection $cProducer, array $terms, string $now, ?\Collection $cDistributionLogged = NULL): array {

		$cDistributionLogged ??= $cDistribution;

		// Les couples dont la naissance est refusée à ce passage, que l'annonce du producteur retient.
		$refused = [];

		// Les structures dont la base ne s'est pas ouverte à ce passage, que l'annonce de l'AMAP attend.
		$unopened = [];

		foreach($terms as $distributionId => $producers) {

			$eDistribution = $cDistribution[$distributionId];

			foreach($producers as $producerId => $term) {

				$dueAt = self::getDueAt($eDistribution['shopDate'], $term);

				if($now < $dueAt) {
					continue;
				}

				$eProducer = $cProducer[$producerId];
				$structureId = $eProducer['producer']['id'];

				if(isset($unopened[$structureId])) {
					$refused[$distributionId][$producerId] = TRUE;
					continue;
				}

				$fw = new \FailWatch();

				try {

					// Chaque couple sous sa structure productrice, dont la base s'ouvre en se migrant : la vente s'y
					// écrit. La connexion revient ensuite à rien.
					$opened = \structure\StructureLib::keepConnection(function() use($eProducer, $eDistribution, &$refused) {

						if(self::openInPass($eProducer['producer'], 'amap/cron/sale:create') === FALSE) {
							return FALSE;
						}

						$failAction = NULL;

						// Un refus n'est pas une erreur : il se rend à l'appelant, qui le trie.
						$created = \structure\StructureLib::runIsolated(
							'amap/cron/sale:create: structure '.$eProducer['producer']['id'].', distribution '.$eDistribution['id'],
							function() use($eProducer, $eDistribution, &$failAction) {

								try {
									self::createByDistribution($eProducer, $eDistribution);
								} catch(\FailAction $e) {
									$failAction = $e;
								}

							}
						);

						if($failAction !== NULL) {
							throw $failAction;
						}

						if($created === FALSE) {
							$refused[$eDistribution['id']][$eProducer['id']] = TRUE;
						}

						return TRUE;

					});

					if($opened === FALSE) {
						$unopened[$structureId] = TRUE;
						$refused[$distributionId][$producerId] = TRUE;
						continue;
					}

					$fw->validate();

				} catch(\FailAction) {

					if($fw->count() === 1 and $fw->has('Distribution::salesNone')) {
						continue;
					}

					$refused[$distributionId][$producerId] = TRUE;

					if($fw->count() === 1 and $fw->has('Distribution::salesVat')) {
						continue;
					}

					if($cDistributionLogged->offsetExists($distributionId) === FALSE) {
						continue;
					}

					$fails = array_map(fn(array $fail) => $fail[0].'\\'.$fail[1], $fw->get());

					trigger_error('Ventes d\'AMAP non créées pour le rattachement #'.$producerId.' sur la distribution #'.$distributionId.', refusées par '.implode(', ', $fails));

				}

			}

		}

		return [$refused, $unopened];

	}

	/**
	 * Ouvre, en la migrant, la base d'une structure productrice que sert une passe des ventes, et rend `FALSE` quand
	 * elle ne s'ouvre pas. Une migration jouée ailleurs ou en échec se journalise sous le nom de la passe, qui
	 * continue avec les structures suivantes.
	 *
	 * L'ouverture seule est isolée, d'où la closure vide : une base qui ne s'ouvre pas retient toutes les dates de la
	 * structure, une erreur sur ses ventes n'en retient qu'une (`createDueByTerms()`). L'appelant tient la connexion
	 * (`keepConnection()`), que cette ouverture laisse sur la structure.
	 */
	private static function openInPass(\structure\Structure $eStructure, string $pass): bool {

		return \structure\StructureLib::runInPass(
			\structure\StructureLib::getById($eStructure['id'], ['id', 'type', 'version']),
			$pass,
			fn() => NULL
		);

	}

	/**
	 * La fin des commandes des dates du passage, annoncée à chaque producteur à sa fermeture, puis à l'AMAP à la
	 * dernière (`createDueByDistributions()`).
	 */
	private static function announceEnded(\Collection $cDistribution, \Collection $cProducer, array $terms, array $refused, array $unopened, string $now): void {

		$cShopDate = \shop\Date::model()
			->select(\shop\DateLib::getEndSelection())
			->whereId('IN', $cDistribution->getColumnCollection('shopDate'))
			->getCollection(index: 'id');

		// L'annonce lit l'option de la boutique en ligne de chaque AMAP (`getEndAnnouncedAt()`), d'une requête.
		ConfigurationLib::memorizeByStructures($cShopDate->getColumnCollection('structure'));

		$announced = self::getEndAnnouncedByProducer($cDistribution, $cProducer, $cShopDate, $terms);

		self::announceEndedByProducers($cDistribution, $cProducer, $cShopDate, $announced, $refused, $now);
		self::announceEndedByDistributions($cDistribution, $cProducer, $cShopDate, $terms, $announced, $unopened, $now);

	}

	/**
	 * L'instant où l'AMAP apprend la fin des commandes d'une date : le plus tardif des instants où
	 * naissent les ventes de ses producteurs (`getDueAt()`, un terme par producteur engagé sur la
	 * date, `$terms`), et de la fermeture des contrats en commande par date qui couvrent la date
	 * (`ordersDeadline`, `ContractLib::fillOrdersDeadline()`) : un contrat où personne n'a encore
	 * commandé n'a pas de terme, et ses commandes restent ouvertes jusqu'à elle.
	 * Sans l'un ni l'autre, la fermeture de la date (`Distribution::getOrderEndAt()`). `NULL` quand rien
	 * ne la ferme : la date ne s'annonce pas, comme dans `shop\DateLib::end()`.
	 *
	 * Une AMAP sans boutique en ligne reçoit à la place le récapitulatif de la veille : au début du jour
	 * qui précède la livraison, ou plus tard quand une vente nait après ou qu'une commande par date, qui
	 * se prend par le contrat sans la boutique, ferme après.
	 *
	 * @param array<int, array> $terms les termes de la date, par identifiant de rattachement
	 */
	public static function getEndAnnouncedAt(Distribution $eDistribution, array $terms): ?string {

		$eDistribution->expects(['ordersDeadline']);

		$endAt = $eDistribution['ordersDeadline'];

		foreach($terms as $term) {

			$dueAt = self::getDueAt($eDistribution['shopDate'], $term);

			if($endAt === NULL or $dueAt > $endAt) {
				$endAt = $dueAt;
			}

		}

		if($eDistribution['amap']->conf(Configuration::class)->hasFeature('shop') === FALSE) {

			$eveAt = new \DateTimeImmutable($eDistribution['shopDate']['deliveryDate'])->modify('-1 day')->format('Y-m-d H:i:s');

			return ($endAt === NULL) ? $eveAt : max($endAt, $eveAt);

		}

		return ($endAt === NULL) ? $eDistribution->getOrderEndAt() : $endAt;

	}

	/**
	 * Les producteurs qui apprennent la fin des commandes d'une date à leur propre fermeture, et non
	 * avec l'AMAP, chacun avec cet instant : `[distribution][rattachement] => DistributionHolder`, la
	 * désignation portant sa marque (`orderEndEmailedAt`) et l'instant (`endAnnouncedAt`).
	 *
	 * Un producteur y entre quand il est désigné sur la date (`ACTIVE`), que sa structure est dans le
	 * partage de la boutique (`shop\DateLib::getStructuresByShare()`), et qu'il a un terme sur la date
	 * (`$terms`) ou un contrat en commande par date qui la couvre avec une fermeture (`cContractOrder`,
	 * `orderDeadline`). Une désignation `POSTPONED`, qui garde son contrat sur la date
	 * (`DistributionHolder::getInContractSql()`), n'y entre pas : le producteur n'y livre pas. Tout
	 * autre producteur du partage apprend la fin avec l'AMAP.
	 *
	 * L'instant est le plus tardif de son terme (`getDueAt()`) et des fermetures de ses contrats en
	 * commande par date, jamais plus tardif que celui de l'AMAP (`getEndAnnouncedAt()`), qui prend le
	 * maximum des mêmes valeurs. Les dates sont celles de la fenêtre de la tâche
	 * (`DistributionLib::getForSales()`), bornée par le plus long délai de vente : un contrat qui ferme
	 * avant l'entrée de la date dans la fenêtre est annoncé à cette entrée, comme l'AMAP.
	 *
	 * Seules les dates qui restent à annoncer sont lues, et reçoivent `ordersDeadline` et
	 * `cContractOrder` (`ContractLib::fillOrdersDeadline()`), que l'annonce de l'AMAP lit à son tour :
	 * celles dont l'AMAP attend son annonce, et celles où un producteur qui a un terme attend la
	 * sienne. L'instant de l'AMAP étant le plus tardif, un producteur qui attend encore après elle a
	 * une naissance refusée (`announceEndedByProducers()`), et seul un terme fait naitre des ventes.
	 * Un producteur annoncé avec l'AMAP, faute d'instant, ne reçoit jamais de marque : il ne rouvre
	 * pas la date. Une boutique supprimée n'annonce rien.
	 *
	 * @param array<int, array<int, array>> $terms les termes, par distribution puis par rattachement
	 */
	private static function getEndAnnouncedByProducer(\Collection $cDistribution, \Collection $cProducer, \Collection $cShopDate, array $terms): array {

		$cDistributionHolder = $cProducer->empty() ? new \Collection() : DistributionHolder::model()
			->select(['id', 'distribution', 'producer', 'orderEndEmailedAt'])
			->whereDistribution('IN', $cDistribution)
			->whereProducer('IN', $cProducer)
			->whereStatus(DistributionHolder::ACTIVE)
			->getCollection();

		$holders = [];
		$unmarked = [];

		foreach($cDistributionHolder as $eDistributionHolder) {

			$distributionId = $eDistributionHolder['distribution']['id'];

			$holders[$distributionId][$eDistributionHolder['producer']['id']] = $eDistributionHolder;

			if(
				$eDistributionHolder['orderEndEmailedAt'] === NULL and
				isset($terms[$distributionId][$eDistributionHolder['producer']['id']])
			) {
				$unmarked[$distributionId] = TRUE;
			}

		}

		$cDistributionOpen = $cDistribution->find(function(Distribution $eDistribution) use($cShopDate, $unmarked) {

			$eShopDate = $cShopDate[$eDistribution['shopDate']['id']];

			return (
				$eShopDate['shop']['status'] !== \shop\Shop::DELETED and
				($eShopDate['orderEndEmailedAt'] === NULL or isset($unmarked[$eDistribution['id']]))
			);

		}, clone: FALSE);

		if($cDistributionOpen->empty()) {
			return [];
		}

		// Les dates ouvertes restent celles du passage, non des copies : l'annonce de l'AMAP lit sur
		// elles ce que `fillOrdersDeadline()` y pose.
		ContractLib::fillOrdersDeadline($cDistributionOpen, $cProducer);

		$announced = [];
		$ccShare = [];

		foreach($cDistributionOpen as $distributionId => $eDistribution) {

			if(isset($holders[$distributionId]) === FALSE) {
				continue;
			}

			$eShopDate = $cShopDate[$eDistribution['shopDate']['id']];
			$eShop = $eShopDate['shop'];

			if(isset($ccShare[$eShop['id']]) === FALSE) {
				$ccShare[$eShop['id']] = $eShop['shared'] ? \shop\ShareLib::getByShop($eShop) : new \Collection();
			}

			$cStructure = \shop\DateLib::getStructuresByShare($eShopDate, $ccShare[$eShop['id']]);

			foreach($holders[$distributionId] as $producerId => $eDistributionHolder) {

				if($cStructure->offsetExists($cProducer[$producerId]['producer']['id']) === FALSE) {
					continue;
				}

				$endAt = isset($terms[$distributionId][$producerId]) ? self::getDueAt($eDistribution['shopDate'], $terms[$distributionId][$producerId]) : NULL;

				foreach($eDistribution['cContractOrder'] as $eContract) {

					if(
						$eContract['producer']->is($cProducer[$producerId]) and
						$eContract['orderDeadline'] !== NULL and
						($endAt === NULL or $eContract['orderDeadline'] > $endAt)
					) {
						$endAt = $eContract['orderDeadline'];
					}

				}

				if($endAt === NULL) {
					continue;
				}

				$eDistributionHolder['endAnnouncedAt'] = $endAt;

				$announced[$distributionId][$producerId] = $eDistributionHolder;

			}

		}

		return $announced;

	}

	/**
	 * La fin des commandes annoncée une fois à chaque producteur de `getEndAnnouncedByProducer()` dont
	 * l'instant est passé : la marque de sa désignation (`DistributionHolderLib::reserveOrderEndEmail()`)
	 * et l'événement de webhook ensemble, puis la notification, et l'e-mail de la boutique s'il a une
	 * vente que l'e-mail compte (`getStructuresSelling()`), borné à ses ventes.
	 *
	 * La tâche est seule à poser la marque : le geste « Créer les ventes » n'annonce rien, et
	 * l'annonce part au passage horaire qui suit l'instant. Un producteur dont la naissance est refusée
	 * à ce passage (`$refused`, un produit sans taux de TVA par exemple) attend tant qu'aucune de ses
	 * lignes n'est née sur la date (`saleCreatedAt`) : l'e-mail compterait des ventes qui n'existent pas.
	 * Un refus après une première naissance ne retient rien, la marque suffisant à n'annoncer qu'une fois.
	 *
	 * Limites connues : une désignation retirée puis recréée (`DistributionHolderLib::synchronizeByProducer()`)
	 * perd sa marque, et le producteur peut alors recevoir une seconde annonce. Un producteur sans
	 * terme qui entre sur la date après l'annonce de l'AMAP (désigné, ajouté au partage, ou dont un
	 * contrat ferme plus tard) n'est pas annoncé : seul un terme rouvre la date
	 * (`getEndAnnouncedByProducer()`).
	 *
	 * @param array<int, array<int, DistributionHolder>> $announced par distribution puis par rattachement
	 * @param array<int, array<int, bool>> $refused les naissances refusées, par distribution puis par rattachement
	 */
	private static function announceEndedByProducers(\Collection $cDistribution, \Collection $cProducer, \Collection $cShopDate, array $announced, array $refused, string $now): void {

		$due = [];
		$producersRefused = [];
		$distributionsRefused = [];

		foreach($announced as $distributionId => $holders) {

			foreach($holders as $producerId => $eDistributionHolder) {

				if($eDistributionHolder['orderEndEmailedAt'] !== NULL or $eDistributionHolder['endAnnouncedAt'] > $now) {
					continue;
				}

				$due[$distributionId][$producerId] = $eDistributionHolder;

				if(isset($refused[$distributionId][$producerId])) {
					$producersRefused[$producerId] = $cProducer[$producerId];
					$distributionsRefused[$distributionId] = $cDistribution[$distributionId];
				}

			}

		}

		$created = ($producersRefused === []) ? [] : SubscriptionDistributionLib::getSaleCreatedByProducersAndDistributions(new \Collection($producersRefused), new \Collection($distributionsRefused));

		foreach($due as $distributionId => $holders) {

			$eShopDate = $cShopDate[$cDistribution[$distributionId]['shopDate']['id']];

			foreach($holders as $producerId => $eDistributionHolder) {

				if(isset($refused[$distributionId][$producerId]) and isset($created[$distributionId][$producerId]) === FALSE) {
					continue;
				}

				$eStructure = $cProducer[$producerId]['producer'];

				\structure\StructureLib::runIsolated(
					'amap/cron/sale:create: end of orders, structure '.$eStructure['id'].', distribution '.$distributionId,
					fn() => self::announceEndedByProducer($eDistributionHolder, $eShopDate, $eStructure)
				);

			}

		}

	}

	private static function announceEndedByProducer(DistributionHolder $eDistributionHolder, \shop\Date $eShopDate, \structure\Structure $eStructure): void {

		$cStructure = new \Collection([$eStructure['id'] => $eStructure]);

		DistributionHolder::model()->beginTransaction();

			$reserved = DistributionHolderLib::reserveOrderEndEmail($eDistributionHolder);

			if($reserved) {
				\shop\DateLib::emitOrdersClosed($eShopDate, $cStructure);
			}

		DistributionHolder::model()->commit();

		if($reserved === FALSE) {
			return;
		}

		\shop\NotificationLib::dateEnded($eShopDate, $cStructure);

		// Jamais une structure vide : l'e-mail compterait alors toutes les ventes de la date.
		if(
			$eShopDate['shop']['emailEndDate'] and
			self::getStructuresSelling($eShopDate, $cStructure)->notEmpty()
		) {
			\shop\DateLib::sendEndEmail($eShopDate, $eStructure, $eStructure['legalEmail']);
		}

	}

	/**
	 * La fin des commandes des dates dont toutes les ventes sont nées et tous les contrats fermés
	 * (`getEndAnnouncedAt()`), annoncée une fois à l'AMAP et aux producteurs du partage qui ne
	 * l'apprennent pas à leur propre fermeture : la marque et l'événement de webhook ensemble
	 * (`shop\DateLib::markEndEmailed()`), puis la notification, et l'e-mail de la boutique, qui compte
	 * toutes les ventes de la date. Un tel producteur qui a des ventes sur la date reçoit aussi le
	 * sien, qui compte les siennes (`getStructuresSelling()`), à cet instant et non à la fermeture de
	 * la date : une vente qu'il reçoit ensuite n'est comptée dans aucun e-mail.
	 *
	 * Un producteur de `getEndAnnouncedByProducer()` en est écarté, annoncé ou non : il reçoit la
	 * sienne à sa fermeture (`announceEndedByProducers()`). Personne ne reçoit plus « Pas de commande ».
	 *
	 * Les dates sont celles du passage, après la boucle des producteurs : les ventes nées dans ce
	 * passage précèdent l'annonce. `ordersDeadline` y est posé par `getEndAnnouncedByProducer()`.
	 *
	 * Une AMAP sans boutique en ligne n'a ni notification ni événement de webhook de fin des commandes :
	 * son bureau reçoit à la place le récapitulatif de la veille (`sendEve()`), au plus tard après la
	 * fermeture de ses commandes par date. Les producteurs du partage reçoivent la leur.
	 *
	 * Une date attend le passage suivant quand la base d'un de ses producteurs engagés ne s'est pas ouverte
	 * (`$unopened`) : ses ventes ne sont pas nées, et l'e-mail ne part qu'une fois. Un autre refus ne la
	 * retient pas, un produit sans taux de TVA pouvant durer jusqu'à la livraison.
	 *
	 * @param array<int, array<int, array>> $terms les termes, par distribution puis par rattachement
	 * @param array<int, array<int, DistributionHolder>> $announced par distribution puis par rattachement
	 * @param array<int, bool> $unopened les structures dont la base ne s'est pas ouverte
	 */
	private static function announceEndedByDistributions(\Collection $cDistribution, \Collection $cProducer, \Collection $cShopDate, array $terms, array $announced, array $unopened, string $now): void {

		foreach($cDistribution as $distributionId => $eDistribution) {

			\structure\StructureLib::runIsolated(
				'amap/cron/sale:create: end of orders, structure '.$eDistribution['amap']['id'].', distribution '.$distributionId,
				fn() => self::announceEndedByDistribution($eDistribution, $cProducer, $cShopDate[$eDistribution['shopDate']['id']], $terms[$distributionId] ?? [], $announced[$distributionId] ?? [], $unopened, $now)
			);

		}

	}

	private static function announceEndedByDistribution(Distribution $eDistribution, \Collection $cProducer, \shop\Date $eShopDate, array $terms, array $announced, array $unopened, string $now): void {

		if(
			$eShopDate['orderEndEmailedAt'] !== NULL or
			$eShopDate['shop']['status'] === \shop\Shop::DELETED
		) {
			return;
		}

		$endAt = self::getEndAnnouncedAt($eDistribution, $terms);

		if($endAt === NULL or $endAt > $now) {
			return;
		}

		if(array_any(array_keys($terms), fn(int $producerId) => isset($unopened[$cProducer[$producerId]['producer']['id']]))) {
			return;
		}

		$producers = array_map(fn(int $producerId) => $cProducer[$producerId]['producer']['id'], array_keys($announced));

		$cShare = $eShopDate['shop']['shared'] ? \shop\ShareLib::getByShop($eShopDate['shop']) : new \Collection();
		$cStructure = \shop\DateLib::getStructuresByShare($eShopDate, $cShare);

		$shop = $eShopDate['structure']->conf(Configuration::class)->hasFeature('shop');

		$cStructure = $cStructure->find(fn(\structure\Structure $eStructure) => (
			in_array($eStructure['id'], $producers, TRUE) === FALSE and
			($shop or $eStructure->is($eShopDate['structure']) === FALSE)
		));

		// La marque est une ligne de l'AMAP : elle s'ouvre, sans migrer, le temps de la poser.
		$marked = \structure\StructureLib::keepConnection(function() use($eShopDate, $cStructure) {

			\structure\StructureLib::connectDatabase(\structure\StructureLib::getById($eShopDate['structure']['id'], ['id', 'type', 'version']), migrate: FALSE);

			return \shop\DateLib::markEndEmailed($eShopDate, $cStructure);

		});

		if($marked === FALSE) {
			return;
		}

		\shop\NotificationLib::dateEnded($eShopDate, $cStructure);

		if($eShopDate['shop']['emailEndDate']) {

			$to = $eShopDate['shop']['email'] ?? $eShopDate['structure']['legalEmail'];

			if($shop) {
				\shop\DateLib::sendEndEmail($eShopDate, new \structure\Structure(), $to);
			} else {
				self::sendEve($eDistribution, $eShopDate, $to);
			}

			foreach(self::getStructuresSelling($eShopDate, $cStructure) as $eStructure) {
				\shop\DateLib::sendEndEmail($eShopDate, $eStructure, $eStructure['legalEmail']);
			}

		}

	}

	/**
	 * Le récapitulatif de la veille, au bureau d'une AMAP sans boutique en ligne : les ventes de la
	 * distribution et les produits à distribuer, comptés comme l'e-mail de fin des commandes
	 * (`shop\DateLib::getEndSummary()`). Une distribution sans vente n'envoie rien.
	 */
	private static function sendEve(Distribution $eDistribution, \shop\Date $eShopDate, string $to): void {

		[$sales, $cItem] = \shop\DateLib::getEndSummary($eShopDate, new \structure\Structure());

		if($sales['number'] === 0) {
			return;
		}

		new \mail\SendLib()
			->setTo($to)
			->setContent(...MailUi::getEveMail($eDistribution, $eShopDate, $sales, $cItem))
			->send();

	}

	/**
	 * Les structures de `$cStructure` qui ont à la date une vente que l'e-mail de fin des commandes
	 * compte (`shop\DateLib::sendEndEmail()`) : sans terme sur la date, aucune naissance n'écrit à ces
	 * producteurs, et un producteur qui n'a rien à livrer ne reçoit pas « Pas de commande ».
	 */
	private static function getStructuresSelling(\shop\Date $eShopDate, \Collection $cStructure): \Collection {

		$selling = \selling\Sale::model()
			->whereShopDate($eShopDate)
			->whereStructure('IN', $cStructure)
			->whereProfile(\selling\Sale::SALE)
			->wherePreparationStatus('IN', [\selling\Sale::CONFIRMED, \selling\Sale::PREPARED, \selling\Sale::DELIVERED])
			->group('structure')
			->getColumn('structure')
			->getIds();

		return $cStructure->find(fn(\structure\Structure $eStructure) => in_array($eStructure['id'], $selling, TRUE));

	}

	/**
	 * Livre les ventes de toutes les distributions d'AMAP passées, sur tout le parc
	 * (`page/cron/sale.p.php`).
	 */
	public static function deliverDue(): void {
		self::deliverDueBy(new DistributionModel());
	}

	/** La même livraison, bornée aux distributions d'une AMAP : un décor qui fait passer le temps n'écrit que sur la sienne. */
	public static function deliverDueByAmap(\structure\Structure $eStructureAmap): void {

		$eStructureAmap->expects(['id']);

		self::deliverDueBy(new DistributionModel()->whereAmap($eStructureAmap));
	}

	/**
	 * Une vente d'AMAP passe livrée le lendemain de sa distribution, qu'elle soit confirmée ou préparée,
	 * que le panier ait été retiré ou non : un panier non retiré reste dû au contrat (arbitré
	 * le 16/10). Le passage est celui du bouton « Livrer » : `\selling\SaleLib::update()` signe la
	 * vente privée, ce qui ne se défait pas, et débite la cagnotte (`debitWalletByDelivery()`).
	 *
	 * La requête est une seule, toute dans la base commune : les ventes de toutes les dates de boutique
	 * qu'une distribution active porte. Rien ne marque le passage : une vente livrée sort de la
	 * lecture, celle qui reste confirmée y revient à l'heure suivante, ce qui rend la tâche idempotente
	 * et rattrape un passage manqué.
	 *
	 * Deux refus laissent la vente confirmée, que le producteur livre lui-même :
	 * - l'état de la vente, celui que le bouton et l'API lisent (`acceptStatusDelivered()`) : vente
	 *   clôturée, en lecture seule, partagée, de composition, de marché, ou dont le remboursement Stripe
	 *   est parti ;
	 * - une structure productrice qui doit des informations légales et ne les a pas données,
	 *   écartée avant l'appel parce que `updatePreparationStatusCollection()` refuserait le lot entier
	 *   sur la première vente qu'il lit.
	 *   Ses ventes n'ont pas d'âge limite (arbitré le 16/10) : le jour où elle remplit sa
	 *   fiche légale, le passage suivant livre d'un coup toutes celles des dates passées, signées et
	 *   débitées de la cagnotte, puisque ces paniers ont bien été livrés.
	 *
	 * ⚠️ Les ventes se passent par structure, jamais en un lot mêlé : `updatePreparationStatusCollection()`
	 * ne vérifie les informations légales que sur la structure de la première vente.
	 *
	 *   Cet écart ne se trace pas : il dit l'état de la structure et non un défaut, que son accueil
	 *   lui montre déjà (`DashboardLib::getLegal()`).
	 *
	 * Une vente annulée ou supprimée depuis la lecture garde son état : elle est rejugée sous son verrou, et les autres
	 * de la date passent livrées.
	 *
	 * Un refus par l'état de la vente se trace aux passages de minuit du lendemain et du surlendemain
	 * de la distribution, et pas aux autres : la tâche passe toutes les heures et le refus ne se lève
	 * pas tout seul, et le second passage absorbe un passage de minuit manqué.
	 *
	 * Une erreur levée en livrant les ventes d'une structure sur une date n'en livre aucune de cette date,
	 * se journalise avec les deux, et laisse passer ses autres dates, donc ses autres AMAP, et les autres
	 * structures (décidé le 2026-12-27). Ces ventes reviennent au passage suivant, comme celles d'une
	 * structure dont la base ne s'ouvre pas (`openInPass()`).
	 */
	private static function deliverDueBy(DistributionModel $mDistribution): void {

		// Sur tout le parc, sans structure ouverte, puis chaque structure productrice s'ouvre, en se migrant, le temps
		// de passer ses ventes livrées.
		$cSale = self::applyAmapDue(\selling\Sale::model(), $mDistribution, \Clock::date())
			->select(\selling\Sale::getSelection())
			->sort('id')
			->getCollection();

		$traceFrom = (\Clock::timeOfDay() < '01:00:00') ? date('Y-m-d', \Clock::shift('-2 days')) : NULL;

		$ccSale = [];
		$salesRefused = [];

		foreach($cSale as $eSale) {

			if($eSale->acceptStatusDelivered() === FALSE) {

				if($traceFrom !== NULL and $eSale['shopDate']['deliveryDate'] >= $traceFrom) {
					$salesRefused[$eSale['shopDate']['id']][] = $eSale['id'];
				}

				continue;

			}

			$structureId = $eSale['structure']['id'];

			$ccSale[$structureId] ??= new \Collection();
			$ccSale[$structureId][$eSale['id']] = $eSale;

		}

		foreach($salesRefused as $shopDateId => $sales) {
			trigger_error('Ventes d\'AMAP #'.implode(', #', $sales).' non livrées sur la date #'.$shopDateId.', refusées par leur état');
		}

		foreach($ccSale as $cSaleStructure) {

			if($cSaleStructure->first()['structure']->isLegalInfo() === FALSE) {
				continue;
			}

			\structure\StructureLib::keepConnection(function() use($cSaleStructure) {

				$eStructure = $cSaleStructure->first()['structure'];

				if(self::openInPass($eStructure, 'amap/cron/sale:deliver') === FALSE) {
					return;
				}

				foreach($cSaleStructure->reindex(['shopDate']) as $shopDateId => $cSaleShopDate) {

					\structure\StructureLib::runIsolated(
						'amap/cron/sale:deliver: structure '.$eStructure['id'].', shop date '.$shopDateId,
						fn() => \selling\SaleLib::updatePreparationStatusCollection($cSaleShopDate, \selling\Sale::DELIVERED, new \Collection())
					);

				}

			});

		}

	}

	/**
	 * Les ventes que la tâche de nuit passe livrées, sur les distributions de `$mDistribution` : celles
	 * d'une date de boutique qu'une distribution active porte, encore confirmées ou préparées.
	 * `$before` borne le jour de la date, exclu ; `NULL` garde aussi les dates à venir, ce que
	 * l'accueil d'un producteur annonce (`DashboardLib::getLegal()`). La tâche et l'accueil lisent
	 * ainsi la même population, et l'accueil ne peut pas annoncer une vente que la tâche ne verrait pas.
	 *
	 * La vente mère d'une commande passée sur la boutique collective de l'AMAP n'en est pas : elle ne
	 * change jamais d'état, ce sont les ventes filles, une par producteur, qui se livrent.
	 *
	 * La distribution est citée en `t`, la date de boutique en `s` : une distribution qui cite à son
	 * tour une requête prend un troisième préfixe.
	 */
	public static function applyAmapDue(\selling\SaleModel $mSale, DistributionModel $mDistribution, ?string $before): \selling\SaleModel {

		$mDistribution
			->select('shopDate')
			->whereStatus(Distribution::ACTIVE);

		$mShopDate = new \shop\DateModel()
			->select('id')
			->whereId('IN', $mDistribution->getSql('t'))
			->whereDeliveryDate('<', $before, if: $before !== NULL);

		return $mSale
			->wherePreparationStatus('IN', [\selling\Sale::CONFIRMED, \selling\Sale::PREPARED])
			->whereProfile('!=', \selling\Sale::SHARED)
			->whereShopDate('IN', $mShopDate->getSql());

	}

	const SERVED = 'served';
	const LOCKED = 'locked';
	const PENDING = 'pending';
	const UNSERVED = 'unserved';
	// L'état d'un rang, jamais celui d'un adhérent : ses autres produits se vendent
	const UNTAXED = 'untaxed';

	/**
	 * Ce que la fiche de la date et le panneau de ses ventes affichent, posé sur la distribution qui les
	 * porte : huit chiffres et les trois collections qui les détaillent.
	 *
	 * Les chiffres ne se recomptent pas sur les collections à l'affichage : une somme dans une UI est
	 * un calcul, et une `Collection` n'a qu'un curseur, donc la parcourir deux fois arrêterait la
	 * boucle de l'appelant. Les collections, elles, sont posées déjà regroupées et déjà triées dans
	 * l'ordre où l'écran les lit, pour que la vue n'ait ni à regrouper, ni à filtrer, ni à trier.
	 *
	 * Les deux chiffres des ventes lisent les lignes qu'une souscription a produites, et non les
	 * ventes de la date : une vente peut porter en plus des achats de boutique, et une vente de la
	 * date peut n'être que de la boutique. La bande dit ce que les contrats ont produit, donc elle
	 * compte les ventes qui portent au moins une de ces lignes et somme ces lignes seules (arbitrage
	 * du 30/09). Ce que le geste n'a pas fait naître se voit par le lien vers la date, pas par la
	 * bande.
	 *
	 * `pendingCustomers` compte des adhérents et non des ventes à naître, et l'écart est admis :
	 * l'adhérent dont la ligne rejoint une vente déjà ouverte y entre comme les autres, alors que le
	 * geste n'écrira pour lui qu'une ligne de plus, sans vente ni numéro de document.
	 *
	 * Les deux lectures se gardent toutes les deux, et aucune ne se déduit de l'autre en PHP : les
	 * engagements de la date donnent les rangs du tableau, l'anti-join de
	 * `SubscriptionDistributionLib::selectMissing()` donne ce qu'il reste à faire, et ce qu'une vente
	 * annulée fait de son engagement n'est pas le même des deux côtés.
	 *
	 * L'ordre des trois états n'est pas indifférent, et c'est ici qu'il se décide : servi d'abord,
	 * bloqué ensuite, à servir enfin. Un adhérent dont la vente s'est fermée après que sa ligne y a
	 * été écrite reste servi, le refus d'une ligne de plus ne retirant rien de ce qui est déjà
	 * livré ; l'ordre inverse l'afficherait bloqué sur un travail déjà fait.
	 *
	 * `eSale` ne désigne pas la même vente selon l'état du rang, et c'est voulu : le rang servi porte la
	 * vente qui tient ses lignes, le rang à servir celle que le geste compléterait, le rang bloqué celle
	 * qui refuse. Les trois répondent à la question que l'écran pose à cet endroit, « quelle vente
	 * ouvrir », et aucune ne répond pour les deux autres.
	 *
	 * Le motif du refus voyage avec le rang, et c'est `selling` qui le nomme
	 * (`\selling\Sale::getCreateItemsRefusal()`) : les quatre raisons de refuser une ligne de plus
	 * sont à lui, un compte n'en porte aucune, et l'UI ne les déduit pas. Il est posé sur le rang même
	 * quand l'état est « servi », parce qu'il ne dit pas l'état du rang mais celui de sa vente : une
	 * vente fermée après coup refuse bien une ligne de plus, et ce qui décide de ce que l'écran en
	 * montre est `state`, jamais `saleRefusal` seul.
	 *
	 * `cProduct` et `cProductPending` portent la même forme sur deux populations, tout ce qui est
	 * engagé et ce que le geste écrira. Deux agrégations et non une agrégation filtrée : pour un
	 * adhérent servi sur l'un de ses deux paniers, la quantité engagée sur la date et la quantité
	 * qu'il reste à lui servir ne sont pas la même, et le panneau de confirmation doit annoncer la
	 * seconde.
	 *
	 * ⚠️ Les montants s'arrondissent par ligne de vente, comme `selling` l'écrit : `amapSubscription.unitPrice`
	 * est `decimal(10, 4)` (`amap.yml`), et deux paniers à 3,335 € font deux ventes de 3,34 €, soit 6,68 €.
	 * `pendingAmount` additionne donc les lignes que le geste écrira (`aggregateCustomers()`), et `salesAmount`
	 * celles qui le sont : la bande dit le même montant avant et après. Ce n'est pas la ligne d'engagement
	 * qui s'arrondit : une souscription à la fois engagée sur la date et receveuse d'un report en a deux
	 * pour une seule ligne de vente (R-29).
	 *
	 * ⚠️ Ce chiffre n'est un montant TTC que tant que la vente est `INCLUDING`,
	 * `Item::getUnitPriceIncludingVat()` rendant alors
	 * `unitPrice` tel quel (`selling/module/Item.e.php:46`) ; il serait hors taxe sur un adhérent dont
	 * la vente part en `EXCLUDING`, où la même méthode multiplie par le taux (`:45`). Trancher suppose
	 * de dire si le prix d'un contrat AMAP est un prix hors taxe, ce qui est une question de produit et
	 * non de calcul.
	 *
	 * Appelée sur les seules dates dont la fiche s'affiche : la prochaine à l'ouverture de l'écran, une
	 * suivante quand le producteur l'ouvre, et les dates des onglets de l'onglet Distributions d'un
	 * contrat, que `fillSalesRowsByDistributions()` lit ensemble : précharger toutes les dates ferait
	 * payer chacune à l'ouverture, pour une fiche que le producteur n'ouvre pas. Le coût suit les requêtes racines
	 * de cet arbre, et chacune de leurs sous-sélections déléguées part en requête de plus : c'est
	 * pourquoi les souscriptions se lisent ici avec ce que la fiche et le panneau affichent, l'adhérent,
	 * le produit, le prix et la quantité, et non avec `Subscription::getSelection()`, dont le contrat,
	 * les deux autres adhérents et le point de retrait coûtaient sept requêtes par passe. Seul le nom
	 * du point y est revenu, une requête par passe, parce que le rang le dit quand le producteur sert
	 * plusieurs points (G11-04), et le mode de règlement du contrat, une requête par passe, parce que
	 * le prix d'un panier en dépend (G11-03c, `aggregateCustomers()`).
	 *
	 * Les absents de la date et les reports qu'elle reçoit sont nommés sur les rangs
	 * (`groupAbsentByProduct()`, `fillPostponed()`) : ce que la fiche dit d'une date, c'est qui vient,
	 * qui ne vient pas, et qui vient à la place d'une autre date.
	 *
	 * `salesDueAt` est le jour où la tâche créera les ventes qui restent (`getDueAtAhead()`), celui que
	 * la bande d'une date pas encore ouverte annonce.
	 *
	 * Bornée à un contrat, chaque population ne garde que les souscriptions de ce contrat, et les
	 * ventes ne comptent que leurs lignes : c'est la fiche de l'onglet Distributions du contrat, qui
	 * dit ce que ce contrat a servi et ce qu'il reste à lui servir. Une même vente portant les lignes
	 * de tous les contrats de l'adhérent sur la date, elle compte dans chaque contrat qui y a une
	 * ligne. Le geste, lui, ne se borne pas : `createByDistribution()` lit la date entière, et
	 * `pendingCustomersDate` compte les adhérents qu'il servirait, pour le nommer.
	 */
	public static function fillSales(Producer $eProducer, Distribution $eDistribution, Contract $eContract = new Contract()): void {

		self::fillSalesRowsByDistributions($eProducer, new \Collection([$eDistribution['id'] => $eDistribution]), $eContract);

	}

	/**
	 * `fillSales()` sur plusieurs dates d'un même producteur, chaque lecture faite une fois pour toutes :
	 * l'onglet Distributions d'un contrat montre une fiche par onglet, et une fiche ne doit pas coûter
	 * ses lectures à chaque date.
	 *
	 * Les dates partagent alors les délégués qu'une lecture hydrate une seule fois pour toutes ses
	 * lignes, l'adhérent et le produit, et chaque date pose ses rangs sur les siens. C'est pourquoi
	 * `aggregateCustomers()` et `groupByProduct()` détachent l'adhérent et le produit à leur découverte :
	 * sans quoi la dernière date écrirait ses rangs sur la fiche des précédentes.
	 *
	 * ⚠️ `$cDistribution` doit être indexée par identifiant, chaque date étant une date du producteur :
	 * les lectures rangent leurs lignes par date, et c'est cet index qui les rend.
	 */
	public static function fillSalesRowsByDistributions(Producer $eProducer, \Collection $cDistribution, Contract $eContract = new Contract()): void {

		$eProducer->expects(['producer']);

		if($cDistribution->empty()) {
			return;
		}

		$propertiesSubscription = [
			'customerProducer' => ['firstName', 'lastName', 'name', 'status'],
			'product' => ['name', 'vignette', 'profile', 'vat', 'unit' => \product\Unit::getSelection()],
			'shopPoint' => ['name'],
			'contract' => ['paymentMode', 'invoicing'],
			'unitPrice', 'number', 'paymentMode', 'invoicing'
		];

		$cProducer = new \Collection([$eProducer['id'] => $eProducer]);

		$ccSubscriptionDistributionPending = SubscriptionDistributionLib::getMissingByProducersAndDistributions($cProducer, $cDistribution, $propertiesSubscription);
		$ccSubscriptionDistributionEngaged = SubscriptionDistributionLib::getEngagedByProducersAndDistributions($cProducer, $cDistribution, $propertiesSubscription);
		$ccSubscriptionDistributionAbsent = SubscriptionDistributionLib::getAbsentByProducerAndDistributions($eProducer, $cDistribution, $propertiesSubscription);

		foreach($ccSubscriptionDistributionAbsent as $cSubscriptionDistributionAbsent) {
			DistributionLib::fillWithYear($cSubscriptionDistributionAbsent->getColumnCollection('postponedTo'));
		}

		$ccSale = self::getByDistributions($eProducer['producer'], $cDistribution);
		$ccItem = self::getSubscriptionItemsByShopDates($ccSale, $eContract);
		$ccItemDate = $eContract->notEmpty() ? self::getSubscriptionItemsByShopDates($ccSale) : new \Collection();

		ContractLib::fillOrdersDeadline($cDistribution, $cProducer);

		foreach($cDistribution as $distributionId => $eDistribution) {

			$eDistribution->expects(['shopDate']);

			$shopDateId = $eDistribution['shopDate']['id'];
			$cSale = $ccSale[$shopDateId] ?? new \Collection();

			$cSubscriptionDistributionPendingDate = $ccSubscriptionDistributionPending[$distributionId] ?? new \Collection();
			$cSubscriptionDistributionEngagedDate = $ccSubscriptionDistributionEngaged[$distributionId] ?? new \Collection();
			$cSubscriptionDistributionAbsent = self::filterByContract($ccSubscriptionDistributionAbsent[$distributionId] ?? new \Collection(), $eContract);

			// Le geste sert la date entière, donc il se nomme sur les adhérents de la date, comptés sur les
			// lectures de la date avant que le contrat ne les borne.
			if($eContract->notEmpty()) {
				$eDistributionDate = clone $eDistribution;
				self::fillSalesFigures($eProducer['producer'], $eDistributionDate, self::aggregateCustomers($cSubscriptionDistributionPendingDate), self::aggregateCustomers($cSubscriptionDistributionEngagedDate), $cSale, $ccItemDate[$shopDateId] ?? new \Collection());
				$eDistribution['pendingCustomersDate'] = $eDistributionDate['pendingCustomers'];
			}

			$cSubscriptionDistributionEngaged = self::filterByContract($cSubscriptionDistributionEngagedDate, $eContract);

			$cCustomerPending = self::aggregateCustomers(self::filterByContract($cSubscriptionDistributionPendingDate, $eContract))->sort('name', natural: TRUE);
			$cCustomerEngaged = self::aggregateCustomers($cSubscriptionDistributionEngaged)->sort('name', natural: TRUE);
			$cCustomerAbsent = self::aggregateCustomers($cSubscriptionDistributionAbsent)->sort('name', natural: TRUE);

			self::fillSalesFigures($eProducer['producer'], $eDistribution, $cCustomerPending, $cCustomerEngaged, $cSale, $ccItem[$shopDateId] ?? new \Collection());

			$cProduct = self::groupByProduct($cCustomerEngaged);

			self::fillPostponed($cProduct, $cSubscriptionDistributionEngaged, $eDistribution);

			$eDistribution['cCustomer'] = $cCustomerEngaged;
			$eDistribution['cProduct'] = self::groupAbsentByProduct($cProduct, $cCustomerAbsent, $cSubscriptionDistributionAbsent);
			$eDistribution['cProductPending'] = self::groupByProduct($cCustomerPending, self::PENDING);
			$eDistribution['cProductUntaxed'] = self::groupByProduct($eDistribution['cCustomerUntaxed']);

			foreach($eDistribution['cProductUntaxed'] as $productId => $eProductUntaxed) {
				foreach($eProductUntaxed['cCustomer'] as $customerId => $eCustomerUntaxed) {
					$cProduct[$productId]['cCustomer'][$customerId]['state'] = self::UNTAXED;
				}
			}

			if($eContract->empty()) {
				$eDistribution['pendingCustomersDate'] = $eDistribution['pendingCustomers'];
			}

		}

		// Le délai se lit sans garde dès qu'un adhérent reste à servir : il porte un engagement, que la
		// lecture des délais range sous la date. Il se lit après la boucle, une fois
		// pour les dates qui en ont besoin : la lecture parcourt `$cDistribution`, et un parcours imbriqué
		// d'une même collection arrêterait le premier.
		$cDistributionPending = $cDistribution->find(fn(Distribution $eDistribution) => $eDistribution['pendingCustomers'] > 0);
		$terms = $cDistributionPending->empty() ? [] : SubscriptionDistributionLib::getSaleTerms($cProducer, $cDistributionPending);

		foreach($cDistribution as $distributionId => $eDistribution) {
			$eDistribution['salesDueAt'] = ($eDistribution['pendingCustomers'] > 0) ? self::getDueAtAhead($eDistribution['shopDate'], $terms[$distributionId][$eProducer['id']]) : NULL;
		}

	}

	/**
	 * Les chiffres de la bande sur la prochaine date de chacune de ces AMAP, en un nombre de requêtes
	 * qui ne dépend pas du nombre d'AMAP : la liste des AMAP qu'une structure livre en montre une par
	 * carte (A1-cartes), et la forme d'une date à la fois y coûtait 315 requêtes pour onze cartes,
	 * contre 13 ici quel que soit le nombre d'AMAP (mesuré sur la 6521 le 01/10).
	 *
	 * Les quatre populations sont celles de `fillSales()`, lues une fois pour toutes les dates puis
	 * partagées en PHP, et la décision est la même méthode, `fillSalesFigures()` : deux écritures de
	 * l'ordre servi, bloqué, à servir divergeraient le jour où un statut s'ajoute, et la carte
	 * annoncerait alors des ventes que le panneau de la fiche refuse d'écrire. Le test qui tient les
	 * deux écrans d'accord est `SaleTest::testTheCardAndTheSheetAgreeOnTheFigures()`.
	 *
	 * Ce qui ne se lit pas ici, c'est ce que seule la fiche affiche ou que seul le geste écrit : les
	 * rangs du tableau, les produits à recharger pour `selling`, le contrôle de l'adhérent sur la
	 * ligne. La souscription se lit donc avec l'adhérent, le prix, la quantité et le mode de règlement,
	 * qui fixe le prix d'un panier, tout ce que la décision compte, et les ventes avec les colonnes que
	 * lit `\selling\Sale::getCreateItemsRefusal()`. La carte ne nomme pas l'adhérent bloqué, mais elle le
	 * compte quand même : sans le refus, il passerait pour une vente à créer.
	 *
	 * ⚠️ `$cDistribution` doit être indexée par identifiant, chaque date étant celle d'un des
	 * producteurs de `$cProducer` : la lecture des engagements range ses lignes par date, et c'est cet
	 * index qui les rend.
	 */
	public static function fillSalesByDistributions(\structure\Structure $eStructure, \Collection $cProducer, \Collection $cDistribution): void {

		if($cDistribution->empty()) {
			return;
		}

		$propertiesSubscription = ['customerProducer', 'product' => ['vat'], 'contract' => ['paymentMode', 'invoicing'], 'unitPrice', 'number', 'paymentMode', 'invoicing'];

		$ccSubscriptionDistributionPending = SubscriptionDistributionLib::getMissingByProducersAndDistributions($cProducer, $cDistribution, $propertiesSubscription);
		$ccSubscriptionDistributionEngaged = SubscriptionDistributionLib::getEngagedByProducersAndDistributions($cProducer, $cDistribution, $propertiesSubscription);

		$ccSale = self::selectByStructure($eStructure, ['id', 'customer', 'shopDate', 'profile', 'invoice', 'preparationStatus', 'deliveredAt'])
			->whereShopDate('IN', $cDistribution->getColumnCollection('shopDate'))
			->getCollection(NULL, NULL, ['shopDate', 'customer']);

		$ccItem = self::getSubscriptionItemsByShopDates($ccSale);

		foreach($cDistribution as $distributionId => $eDistribution) {

			$shopDateId = $eDistribution['shopDate']['id'];

			self::fillSalesFigures(
				$eStructure,
				$eDistribution,
				self::aggregateCustomers($ccSubscriptionDistributionPending[$distributionId] ?? new \Collection()),
				self::aggregateCustomers($ccSubscriptionDistributionEngaged[$distributionId] ?? new \Collection()),
				$ccSale[$shopDateId] ?? new \Collection(),
				$ccItem[$shopDateId] ?? new \Collection()
			);

		}

		ContractLib::fillOrdersDeadline($cDistribution, $cProducer);

	}

	/**
	 * Le premier instant où les ventes d'une date naissent, celui à partir duquel la tâche les crée
	 * (`createDueByDistributions()`). `$term` est celui que `SubscriptionDistributionLib::getSaleTerms()`
	 * donne au couple.
	 *
	 * C'est le plus tardif de deux instants. R8 : la livraison moins le délai du producteur, au début
	 * de ce jour-là, sans rien devoir à la fenêtre de commande de l'AMAP. Et la date limite de
	 * l'adhérent (`Contract::getDeadline()`), dépassée : une vente née plus tôt fermerait la ligne
	 * qu'il peut encore changer (`SubscriptionDistributionProductLib::getClosed()`). Une date sans date
	 * limite garde R8 seul.
	 */
	public static function getDueAt(\shop\Date $eShopDate, array $term): string {

		$dueAt = new \DateTimeImmutable($eShopDate['deliveryDate'])->modify('-'.$term['saleDelay'].' days')->format('Y-m-d H:i:s');

		if($term['deadline'] !== NULL) {
			$dueAt = max($dueAt, new \DateTimeImmutable($term['deadline'])->modify('+1 second')->format('Y-m-d H:i:s'));
		}

		return $dueAt;

	}

	/**
	 * Le jour où la tâche créera les ventes d'une date (`getDueAt()`) tant que l'instant est à venir,
	 * `NULL` une fois arrivé. La colonne Ventes de l'onglet Distributions du contrat et la branche
	 * Ventes de la fiche l'annoncent par les mêmes mots, donc par ce seul calcul.
	 */
	public static function getDueAtAhead(\shop\Date $eShopDate, array $term): ?string {

		$dueAt = self::getDueAt($eShopDate, $term);

		return ($dueAt > \Clock::datetime()) ? substr($dueAt, 0, 10) : NULL;

	}

	/**
	 * La décision, adhérent par adhérent, et les chiffres qu'elle donne, posés sur la distribution.
	 *
	 * Sortie de `fillSales()` pour être appelée aussi par `fillSalesByDistributions()`, et c'est sa
	 * seule raison d'être une méthode : les deux écrans qui parlent d'une même date doivent compter
	 * de la même façon, et une seule écriture est ce qui le garantit. Ce qu'elle reçoit est ce que
	 * `fillSales()` lit pour une date : les adhérents à servir et les adhérents engagés, regroupés par
	 * `aggregateCustomers()`, les ventes de la date indexées par adhérent, et les lignes que les
	 * souscriptions y ont produites.
	 *
	 * Elle pose aussi l'état, la vente et le refus sur chaque adhérent, que seule la fiche lit : les
	 * poser coûte une affectation, et les sauter pour la liste ferait de la décision deux chemins.
	 *
	 * `engagedNumber` et `engagedAmount` totalisent les rangs du panneau des ventes, servis et bloqués
	 * compris : ce sont les adhérents engagés, les absents venant d'une autre population, sans
	 * quantité ni montant à la date. Le montant s'arrondit par ligne, comme `pendingAmount`.
	 *
	 * L'adhérent dont aucune ligne n'est plus servie (`SubscriptionDistribution::getUnservedSql()`),
	 * parce que le producteur a annulé ou supprimé sa vente, n'est ni servi ni à servir : la vente ne
	 * se recrée pas. Il garde son rang pour le dire, sans compter parmi les engagés ni dans les
	 * totaux, comme un absent.
	 *
	 * Les lignes sans taux de TVA sortent d'abord des adhérents à servir (`extractUntaxed()`), et
	 * `cCustomerUntaxed` les garde : l'écran n'annonce que ce que le geste écrira. Un adhérent à qui il ne
	 * reste rien d'autre compte parmi les engagés, sans vente à créer.
	 */
	protected static function fillSalesFigures(\structure\Structure $eStructure, Distribution $eDistribution, \Collection $cCustomerPending, \Collection $cCustomerEngaged, \Collection $cSale, \Collection $cItem): void {

		$salesAmount = 0.0;
		$saleIds = [];
		$saleIdsDelivered = [];

		// La vente qui porte les lignes de chaque adhérent, qui n'est pas toujours celle que `$cSale`
		// garde pour lui : cette dernière est indexée par adhérent après un tri par identifiant, donc
		// à deux ventes du même adhérent sur la même date elle garde la plus récente. C'est ce qu'il
		// faut pour décider si une ligne de plus passe, et c'est faux pour dire laquelle ouvrir.
		$cSaleServing = new \Collection();

		foreach($cItem as $eItem) {

			$saleIds[$eItem['sale']['id']] = TRUE;

			if($eItem['sale']['preparationStatus'] === \selling\Sale::DELIVERED) {
				$saleIdsDelivered[$eItem['sale']['id']] = TRUE;
			}
			$cSaleServing[$eItem['sale']['customer']['id']] = $eItem['sale'];

			$salesAmount += round($eItem['unitPrice'] * $eItem['number'], 2);

		}

		$cCustomerUntaxed = self::extractUntaxed($eStructure, $cCustomerPending);

		$pendingCustomers = 0;
		$pendingNumber = 0.0;
		$pendingAmount = 0.0;
		$pendingSalesCreated = 0;
		$pendingSalesCompleted = 0;
		$pendingWallet = FALSE;
		$lockedCustomers = 0;
		$engagedNumber = 0.0;
		$engagedAmount = 0.0;

		$engagedCustomers = 0;

		foreach($cCustomerEngaged as $customerId => $eCustomerEngaged) {

			// La vente que le geste viserait pour cet adhérent : `createByDistribution()` lit la même
			// collection, par le même accesseur, et la complète dès qu'elle accepte une ligne de plus. C'est
			// donc elle qui décide du refus, et elle que le rang nomme quand il reste à servir.
			$eSaleTarget = $cSale->offsetExists($customerId) ? $cSale[$customerId] : new \selling\Sale();
			$saleRefusal = $eSaleTarget->empty() ? NULL : $eSaleTarget->getCreateItemsRefusal();

			if($cCustomerPending->offsetExists($customerId) === FALSE and self::isUnserved($eCustomerEngaged)) {

				$state = self::UNSERVED;
				$eSale = new \selling\Sale();

			} else if($cCustomerPending->offsetExists($customerId) === FALSE) {

				$state = self::SERVED;

				// Le rang servi mène à la vente qui porte ses lignes, et non à la dernière vente de
				// l'adhérent sur cette date : un panier de boutique ouvert après coup prendrait sa place
				// dans `$cSale`, et l'écran enverrait vers une vente qui ne porte rien de cet engagement.
				$eSale = $cSaleServing->offsetExists($customerId) ? $cSaleServing[$customerId] : $eSaleTarget;

			} else if($saleRefusal !== NULL) {

				$state = self::LOCKED;
				$eSale = $eSaleTarget;

			} else {

				$state = self::PENDING;
				$eSale = $eSaleTarget;

			}

			$eCustomerEngaged['eSale'] = $eSale;
			$eCustomerEngaged['saleRefusal'] = $saleRefusal;
			$eCustomerEngaged['state'] = $state;

			if($state === self::UNSERVED) {
				continue;
			}

			$engagedCustomers++;
			$engagedNumber += $eCustomerEngaged['numberDistribution'];
			$engagedAmount += $eCustomerEngaged['amount'];

			if($state === self::SERVED) {
				continue;
			}

			// Le rang du panneau de création est un autre élément que celui du panneau des ventes, chargé
			// par une autre requête : l'état, la vente et le refus s'y posent aussi, et sa cellule `Vente`
			// nomme la vente que le geste complétera.
			$eCustomerPending = $cCustomerPending[$customerId];
			$eCustomerPending['state'] = $state;
			$eCustomerPending['eSale'] = $eSale;
			$eCustomerPending['saleRefusal'] = $saleRefusal;

			if($state === self::LOCKED) {
				$lockedCustomers++;
				continue;
			}

			$pendingCustomers++;
			$pendingNumber += $eCustomerPending['numberDistribution'];
			$pendingAmount += $eCustomerPending['amount'];
			$pendingWallet = ($pendingWallet or $eCustomerPending['cSubscription']->contains(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::WALLET));

			// Les deux nombres que le panneau annonce, et qui ne se déduisent pas de `pendingCustomers` :
			// le geste crée une vente à qui n'en a pas et complète celle des autres.
			if($eSale->empty()) {
				$pendingSalesCreated++;
			} else {
				$pendingSalesCompleted++;
			}

		}

		$eDistribution['salesCount'] = count($saleIds);
		$eDistribution['salesDelivered'] = count($saleIdsDelivered);
		$eDistribution['salesAmount'] = round($salesAmount, 2);
		$eDistribution['engagedCustomers'] = $engagedCustomers;
		$eDistribution['engagedNumber'] = $engagedNumber;
		$eDistribution['engagedAmount'] = round($engagedAmount, 2);
		$eDistribution['pendingCustomers'] = $pendingCustomers;
		$eDistribution['pendingNumber'] = $pendingNumber;
		$eDistribution['pendingAmount'] = round($pendingAmount, 2);
		$eDistribution['pendingSalesCreated'] = $pendingSalesCreated;
		$eDistribution['pendingSalesCompleted'] = $pendingSalesCompleted;
		$eDistribution['pendingWallet'] = $pendingWallet;
		$eDistribution['lockedCustomers'] = $lockedCustomers;
		$eDistribution['cCustomerUntaxed'] = $cCustomerUntaxed;

		// Le geste ne sert pas l'adhérent dont tous les produits sont sans taux, qui n'a pas de vente non plus
		$eDistribution['waitingCustomers'] = $pendingCustomers + $cCustomerUntaxed->find(fn(\selling\Customer $eCustomer) => $cCustomerPending->offsetExists($eCustomer['id']) === FALSE)->count();

	}

	/**
	 * Retire des adhérents à servir les lignes dont le produit n'a pas de taux de TVA
	 * (`Product::acceptVatRate()`), que la création saute, et les rend sous leurs adhérents. Un adhérent
	 * sans autre ligne quitte la collection, les autres gardent la quantité et le montant du reste.
	 */
	private static function extractUntaxed(\structure\Structure $eStructure, \Collection $cCustomer): \Collection {

		$cCustomerUntaxed = new \Collection();

		foreach($cCustomer as $customerId => $eCustomer) {

			$cSubscriptionTaxed = new \Collection();
			$cSubscriptionUntaxed = new \Collection();

			foreach($eCustomer['cSubscription'] as $key => $eSubscription) {

				$eSubscription['product']['structure'] = $eStructure;

				if($eSubscription['product']->acceptVatRate()) {
					$cSubscriptionTaxed[$key] = $eSubscription;
				} else {
					$cSubscriptionUntaxed[$key] = $eSubscription;
				}

			}

			if($cSubscriptionUntaxed->empty()) {
				continue;
			}

			$eCustomerUntaxed = clone $eCustomer;
			$eCustomerUntaxed['cSubscription'] = $cSubscriptionUntaxed;
			$eCustomerUntaxed['state'] = self::UNTAXED;
			$cCustomerUntaxed[$customerId] = $eCustomerUntaxed;

			$eCustomer['cSubscription'] = $cSubscriptionTaxed;
			$eCustomer['numberDistribution'] = $cSubscriptionTaxed->sum('numberDistribution');
			$eCustomer['amount'] = $cSubscriptionTaxed->sum('amount');

		}

		foreach($cCustomerUntaxed as $customerId => $eCustomerUntaxed) {
			if($cCustomer[$customerId]['cSubscription']->empty()) {
				$cCustomer->offsetUnset($customerId);
			}
		}

		return $cCustomerUntaxed;

	}

	/**
	 * Toutes les lignes d'engagement de l'adhérent sont non servies : aucune vente ne lui sert plus
	 * rien sur la date.
	 */
	private static function isUnserved(\selling\Customer $eCustomer): bool {

		foreach($eCustomer['cSubscription'] as $eSubscription) {
			foreach($eSubscription['cSubscriptionDistribution'] as $eSubscriptionDistribution) {
				if($eSubscriptionDistribution['unserved'] === FALSE) {
					return FALSE;
				}
			}
		}

		return TRUE;

	}

	/**
	 * Les rangs du tableau, un par produit et par adhérent, dans l'ordre où l'écran les affiche.
	 *
	 * Le rang est un adhérent **sous un produit** et non un adhérent : celui qui prend deux paniers
	 * différents paraît sous chacun, avec la quantité et le montant de ce panier-là. Deux
	 * souscriptions du même adhérent sur le même produit, elles, font un seul rang, deux contrats
	 * pouvant porter le même panier.
	 *
	 * Le produit porte la somme de ses rangs, ce que le producteur a à préparer (AmapJ J2) : posée
	 * ici, sur la population même des rangs, elle ne peut pas dire autre chose que la colonne
	 * « Produits », absences écartées et reports reçus compris comme dans `getTwoPasses()`. Le rang
	 * d'un adhérent non servi n'y compte pas : il n'y a rien à lui préparer.
	 *
	 * ⚠️ Le rang est un `clone` et non l'élément de l'adhérent : le même élément est partagé par
	 * référence entre les groupes, donc y poser la quantité d'un produit écraserait celle du
	 * précédent. `ArrayObject` recopie son tableau au `clone`, les objets qu'il porte restant
	 * partagés, ce qui est exactement ce qu'on veut ici.
	 */
	protected static function groupByProduct(\Collection $cCustomer, ?string $state = NULL): \Collection {

		$cProduct = new \Collection();

		foreach($cCustomer as $eCustomer) {

			if($state !== NULL and $eCustomer['state'] !== $state) {
				continue;
			}

			foreach($eCustomer['cSubscription'] as $eSubscription) {

				$productId = $eSubscription['product']['id'];

				if($cProduct->offsetExists($productId) === FALSE) {
					// Le produit est détaché à sa découverte, comme l'adhérent dans `aggregateCustomers()` :
					// une lecture hydrate une seule fois le délégué pour toutes ses lignes, dates comprises,
					// et le groupe de chaque date se pose sur le sien.
					$eProductNew = clone $eSubscription['product'];
					$eProductNew['cCustomer'] = new \Collection();
					$eProductNew['numberDistribution'] = 0.0;
					$cProduct[$productId] = $eProductNew;
				}

				if($eCustomer['state'] !== self::UNSERVED) {
					$cProduct[$productId]['numberDistribution'] += $eSubscription['numberDistribution'];
				}

				$cCustomerProduct = $cProduct[$productId]['cCustomer'];

				if($cCustomerProduct->offsetExists($eCustomer['id'])) {

					$cCustomerProduct[$eCustomer['id']]['numberDistribution'] += $eSubscription['numberDistribution'];
					$cCustomerProduct[$eCustomer['id']]['amount'] += $eSubscription['amount'];

				} else {

					$eCustomerProduct = clone $eCustomer;
					$eCustomerProduct['numberDistribution'] = $eSubscription['numberDistribution'];
					$eCustomerProduct['amount'] = $eSubscription['amount'];
					$eCustomerProduct['cSubscriptionLine'] = new \Collection();

					$cCustomerProduct[$eCustomer['id']] = $eCustomerProduct;

				}

				// Les souscriptions du rang, dont la fiche nomme le point quand la date en porte plusieurs
				// (`DistributionUi::getAdherentPoint()`) : deux souscriptions d'un même rang peuvent se
				// retirer à deux points.
				$cCustomerProduct[$eCustomer['id']]['cSubscriptionLine'][$eSubscription['id']] = $eSubscription;

			}

		}

		foreach($cProduct as $eProduct) {
			$eProduct['cCustomer']->sort('name', natural: TRUE);
		}

		return $cProduct->sort('name', natural: TRUE);

	}

	/**
	 * Les adhérents qu'il reste à servir sur cette date, chacun portant ses souscriptions et le
	 * montant qu'elles représentent.
	 *
	 * L'ordre est celui du tableau, et il est aussi celui dans lequel les ventes se créent : le geste
	 * boucle sur cette collection, donc les numéros de document se suivent dans l'ordre des noms.
	 *
	 * La sélection est celle du geste, qui a besoin de toute la souscription pour écrire ses lignes, et
	 * la recharge ensuite (`fillCustomerSubscriptions()`). La fiche lit la même population avec une
	 * sélection plus étroite, sans passer par ici (`fillSales()`) : elle la compte deux fois dans un
	 * contrat, sur la date entière et bornée au contrat, et une seule lecture sert les deux passes.
	 */
	protected static function getPendingCustomers(Producer $eProducer, Distribution $eDistribution, array $propertiesSubscription): \Collection {

		return self::aggregateCustomers(
			SubscriptionDistributionLib::getMissingByProducersAndDistributions(
				new \Collection([$eProducer['id'] => $eProducer]),
				new \Collection([$eDistribution['id'] => $eDistribution]),
				$propertiesSubscription
			)[$eDistribution['id']] ?? new \Collection()
		)->sort('name', natural: TRUE);

	}

	/**
	 * Les lignes d'engagement d'un seul contrat, ou toutes sans contrat. Le filtre se pose en PHP et
	 * non dans les trois lectures : elles servent aussi le geste et la carte, qui lisent la date
	 * entière, et la date ne porte que les souscriptions d'un producteur, qu'un contrat découpe.
	 */
	protected static function filterByContract(\Collection $cSubscriptionDistribution, Contract $eContract): \Collection {

		if($eContract->empty()) {
			return $cSubscriptionDistribution;
		}

		return $cSubscriptionDistribution->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution['subscription']['contract']->is($eContract));

	}

	/**
	 * Les rangs qui reçoivent un report, marqués `postponed`, les autres à faux : la date d'accueil sert
	 * le panier d'une absence posée ailleurs, et le panneau des ventes le dit sur le rang.
	 *
	 * Une ligne reçue est celle de la seconde passe de `getTwoPasses()`, dont `postponedTo` désigne
	 * cette date. Le produit se lit comme `aggregateCustomers()` le lit, sur les cases d'une commande
	 * par date ou sur la souscription, et le rang existe toujours : la ligne reçue est un engagement,
	 * donc elle a fait le sien.
	 */
	protected static function fillPostponed(\Collection $cProduct, \Collection $cSubscriptionDistribution, Distribution $eDistribution): void {

		foreach($cProduct as $eProduct) {
			foreach($eProduct['cCustomer'] as $eCustomer) {
				$eCustomer['postponed'] = FALSE;
			}
		}

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			if($eSubscriptionDistribution['postponedTo']->is($eDistribution) === FALSE) {
				continue;
			}

			$eSubscription = $eSubscriptionDistribution['subscription'];

			$productIds = $eSubscriptionDistribution['cSubscriptionDistributionProduct']->empty()
				? [$eSubscription['product']['id']]
				: $eSubscriptionDistribution['cSubscriptionDistributionProduct']->getColumnCollection('product')->getIds();

			foreach($productIds as $productId) {
				$cProduct[$productId]['cCustomer'][$eSubscription['customerProducer']['id']]['postponed'] = TRUE;
			}

		}

	}

	/**
	 * Les absents de la date sous leur produit, rendus après ceux qui viennent : `cCustomerAbsent` sur
	 * chaque produit de la fiche, vide par défaut.
	 *
	 * Un produit dont tous les adhérents sont absents entre à la fiche avec zéro à préparer, ce qui est ce
	 * que le producteur a à savoir de lui. L'absent ne porte ni quantité ni montant qui compte : son
	 * panier n'est pas servi ici, et s'il est reporté, la date d'accueil le compte.
	 *
	 * Chaque rang d'absent porte la date où part son panier, `eDistributionPostponed`, vide pour une
	 * absence sans report, `deducted` quand cette date a été retirée ensuite, et `advanced` quand elle
	 * précède la date de l'absence. Le rang est une copie de l'adhérent par produit : deux
	 * souscriptions d'un même adhérent peuvent reporter vers deux dates différentes, et le même élément
	 * partagé entre deux produits ne porterait que la dernière.
	 */
	protected static function groupAbsentByProduct(\Collection $cProduct, \Collection $cCustomerAbsent, \Collection $cSubscriptionDistributionAbsent): \Collection {

		foreach($cProduct as $eProduct) {
			$eProduct['cCustomerAbsent'] = new \Collection();
		}

		$subscriptionDistributions = [];

		foreach($cSubscriptionDistributionAbsent as $eSubscriptionDistribution) {
			$subscriptionDistributions[$eSubscriptionDistribution['subscription']['id']] = $eSubscriptionDistribution;
		}

		foreach($cCustomerAbsent as $eCustomer) {

			foreach($eCustomer['cSubscription'] as $eSubscription) {

				$productId = $eSubscription['product']['id'];

				if($cProduct->offsetExists($productId) === FALSE) {
					$eProductNew = clone $eSubscription['product'];
					$eProductNew['cCustomer'] = new \Collection();
					$eProductNew['cCustomerAbsent'] = new \Collection();
					$eProductNew['numberDistribution'] = 0.0;
					$cProduct[$productId] = $eProductNew;
				}

				$eCustomerAbsent = clone $eCustomer;
				$eSubscriptionDistributionAbsent = $subscriptionDistributions[$eSubscription['id']];
				$eCustomerAbsent['eDistributionPostponed'] = $eSubscriptionDistributionAbsent['postponedTo'];
				$eCustomerAbsent['deducted'] = ($eSubscriptionDistributionAbsent['status'] === SubscriptionDistribution::DEDUCTED);
				$eCustomerAbsent['advanced'] = $eSubscriptionDistributionAbsent['advanced'];
				$eCustomerAbsent['cSubscriptionLine'] = new \Collection([$eSubscription['id'] => $eSubscription]);

				$cProduct[$productId]['cCustomerAbsent'][$eCustomer['id']] = $eCustomerAbsent;

			}

		}

		return $cProduct->sort('name', natural: TRUE);

	}

	/**
	 * Des lignes d'engagement aux adhérents : une entrée par adhérent, ses souscriptions dedans.
	 *
	 * Le regroupement se fait par souscription et non par ligne d'engagement : une souscription à la
	 * fois engagée sur la date et receveuse d'un report rend deux lignes, qui font une seule ligne de
	 * vente de quantité additionnée (R-29). La quantité d'une ligne l'emporte sur celle de la
	 * souscription quand elle est posée, `amapSubscriptionDistribution.number` étant nullable pour
	 * dire « la quantité habituelle ».
	 *
	 * Sous l'échéancier, chaque case d'une commande par date reste une entrée à elle, report compris :
	 * la cagnotte a été créditée de chaque case arrondie seule, au prix qu'elle fige
	 * (`SubscriptionDistributionProductLib::getAmountByPaymentMode()`), et la vente doit débiter les mêmes
	 * centimes. Réunies, deux cases à 1,004 € se vendraient 2,01 € pour 2,00 € crédités.
	 *
	 * Une seule écriture pour toutes les lectures, et c'est ce qui garantit que les rangs du tableau,
	 * ceux du panneau et l'export des livraisons du mois (`CsvLib::getExportDeliveries()`) comptent de
	 * la même façon : deux copies de ce calcul se répondraient juste jusqu'au premier report.
	 *
	 * Le tri par nom est aux lecteurs d'une date, `getPendingCustomers()` et `fillSales()`, qui
	 * affichent les rangs et créent les ventes dans cet ordre : la liste des AMAP ne fait que compter,
	 * et un tri par nom lui demanderait de charger les noms pour rien.
	 *
	 * Chaque entrée porte les lignes d'engagement qui la composent (`cSubscriptionDistribution`), pour
	 * que la création des ventes marque celles qu'elle vient de servir
	 * (`SubscriptionDistributionLib::markSaleCreated()`).
	 *
	 * ⚠️ `amount` s'arrondit au centime une fois toutes les quantités de l'entrée réunies, comme la ligne de
	 * vente qu'elle devient, et jamais par ligne d'engagement. Celui de l'adhérent est la somme de ses entrées.
	 */
	public static function aggregateCustomers(\Collection $cSubscriptionDistribution): \Collection {

		$cCustomer = new \Collection();

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			$eSubscription = $eSubscriptionDistribution['subscription'];
			$eCustomer = $eSubscription['customerProducer'];

			// L'adhérent est détaché à sa découverte : une lecture sur plusieurs dates hydrate une seule
			// fois le délégué pour toutes ses lignes, et chaque date pose ses chiffres sur le sien
			// (`fillSalesRowsByDistributions()`).
			if($cCustomer->offsetExists($eCustomer['id']) === FALSE) {
				$eCustomer = clone $eCustomer;
				$eCustomer['cSubscription'] = new \Collection();
				$eCustomer['numberDistribution'] = 0.0;
				$eCustomer['amount'] = 0.0;
				$cCustomer[$eCustomer['id']] = $eCustomer;
			}

			$eCustomerAggregated = $cCustomer[$eCustomer['id']];
			$cSubscription = $eCustomerAggregated['cSubscription'];

			// Une commande par date porte ses produits dans ses cases, et non dans sa souscription,
			// qui n'a ni formule ni prix : chaque case devient une entrée, la souscription clonée avec le
			// produit et le prix figé de la case, sous la clé `<souscription>_<produit>`, suivie de la
			// case sous l'échéancier (plus haut). Les lecteurs
			// n'ont alors qu'une forme à lire : `groupByProduct()` range chaque produit sous le sien, et
			// `prepareItems()` en fait une ligne de vente par produit, chacune portant la souscription,
			// que l'anti-join de `SubscriptionDistributionLib::selectMissing()` lit comme avant. Le
			// `clone` ne touche pas la souscription partagée par les autres cases, `ArrayObject`
			// recopiant son tableau.
			$lines = [];

			$paymentMode = SubscriptionLib::getPaymentMode($eSubscription)[0];

			if($eSubscriptionDistribution['cSubscriptionDistributionProduct']->empty()) {

				// Le panier se vend au prix payé d'une date, que les reports reçus multiplient sans le
				// réarrondir (`SubscriptionPaymentLib::getUnitPricePaid()`). Le prix se pose sur un clone,
				// comme celui d'une case : la souscription est celle que les autres lignes d'engagement et
				// l'appelant lisent encore, au prix du contrat.
				$eSubscriptionBasket = clone $eSubscription;
				$eSubscriptionBasket['unitPrice'] = SubscriptionPaymentLib::getUnitPricePaid($paymentMode, $eSubscription['unitPrice'], $eSubscription['number']);

				$lines[$eSubscription['id']] = [
					$eSubscriptionBasket,
					($eSubscriptionDistribution['number'] === NULL) ? $eSubscription['number'] : $eSubscriptionDistribution['number']
				];

			} else {

				foreach($eSubscriptionDistribution['cSubscriptionDistributionProduct'] as $eSubscriptionDistributionProduct) {

					$eSubscriptionOrdered = clone $eSubscription;
					$eSubscriptionOrdered['product'] = $eSubscriptionDistributionProduct['product'];
					$eSubscriptionOrdered['unitPrice'] = $eSubscriptionDistributionProduct['unitPrice'];

					$key = $eSubscription['id'].'_'.$eSubscriptionDistributionProduct['product']['id'];

					if(Contract::isScheduleMode($paymentMode)) {
						$key .= '_'.$eSubscriptionDistributionProduct['id'];
					}

					$lines[$key] = [$eSubscriptionOrdered, $eSubscriptionDistributionProduct['number']];

				}

			}

			foreach($lines as $key => [$eSubscriptionLine, $number]) {

				$amount = $eSubscriptionLine['unitPrice'] * $number;

				if($cSubscription->offsetExists($key)) {
					$cSubscription[$key]['numberDistribution'] += $number;
					$cSubscription[$key]['amount'] += $amount;
				} else {
					$eSubscriptionLine['numberDistribution'] = $number;
					$eSubscriptionLine['amount'] = $amount;
					$eSubscriptionLine['cSubscriptionDistribution'] = new \Collection();
					$cSubscription[$key] = $eSubscriptionLine;
				}

				$cSubscription[$key]['cSubscriptionDistribution'][$eSubscriptionDistribution['id']] = $eSubscriptionDistribution;

				$eCustomerAggregated['numberDistribution'] += $number;

			}

		}

		// Une entrée devient une ligne de vente, arrondie au centime une fois toutes ses quantités réunies.
		foreach($cCustomer as $eCustomer) {

			foreach($eCustomer['cSubscription'] as $eSubscription) {
				$eSubscription['amount'] = round($eSubscription['amount'], 2);
				$eCustomer['amount'] += $eSubscription['amount'];
			}

		}

		return $cCustomer;

	}

	/**
	 * Ce que les souscriptions à servir ont besoin de porter avant qu'on en fasse des lignes de
	 * vente : le produit chargé pour `selling`, et le contrôle que l'adhérent garde sur la ligne.
	 *
	 * Le produit se recharge plutôt que de se reprendre de la souscription : `Subscription::getSelection()`
	 * n'en descend que le nom, le profil, la TVA, l'unité et la déclinaison, quand
	 * `ItemLib::prepareCreate()` attend en plus la référence, l'origine et la mention
	 * complémentaire. Un seul appel pour toute la date, avec la sélection du package propriétaire.
	 *
	 * Les entrées se lisent sous leurs clés d'agrégation et non par identifiant de souscription : une
	 * commande par date en porte une par produit, toutes au même identifiant
	 * (`aggregateCustomers()`), et un rangement par identifiant n'en garderait qu'une.
	 */
	protected static function fillCustomerSubscriptions(\Collection $cCustomer): void {

		$productIds = [];

		foreach($cCustomer as $eCustomer) {

			foreach($eCustomer['cSubscription'] as $eSubscription) {
				$productIds[$eSubscription['product']['id']] = $eSubscription['product']['id'];
			}

		}

		if($productIds === []) {
			return;
		}

		// Les produits sont ceux du producteur, pas de l'AMAP connectée : l'espèce se lit dans sa base
		$cProduct = \product\ProductLib::getByIds(
			array_values($productIds),
			\product\Product::getSelectionWithoutPlant(),
			NULL,
			'id'
		);

		\product\ProductLib::fillPlants($cProduct, \product\Product::PLANT_SELECTION);

		foreach($cCustomer as $eCustomer) {

			foreach($eCustomer['cSubscription'] as $eSubscription) {
				$eSubscription['eProduct'] = $cProduct[$eSubscription['product']['id']];
			}

		}

	}

	/**
	 * Les lignes de `getSubscriptionItemsBySales()` sur des ventes rangées par date de boutique, rangées
	 * de même : `[shopDate][ligne]`. Les lignes se rangent par vente et non par date :
	 * `getSubscriptionItemsBySales()` ne descend de la vente que ce que son lien lit, et la vente de
	 * chaque ligne est déjà en main, datée.
	 */
	protected static function getSubscriptionItemsByShopDates(\Collection $ccSale, Contract $eContract = new Contract()): \Collection {

		$cSaleAll = new \Collection();

		foreach($ccSale as $cSale) {
			foreach($cSale as $eSale) {
				$cSaleAll[$eSale['id']] = $eSale;
			}
		}

		$ccItem = new \Collection();

		foreach(self::getSubscriptionItemsBySales($cSaleAll, $eContract) as $eItem) {

			$shopDateId = $cSaleAll[$eItem['sale']['id']]['shopDate']['id'];

			if($ccItem->offsetExists($shopDateId) === FALSE) {
				$ccItem[$shopDateId] = new \Collection();
			}

			$ccItem[$shopDateId][$eItem['id']] = $eItem;

		}

		return $ccItem;

	}

	/**
	 * Les lignes qu'une souscription a produites, parmi ces ventes.
	 *
	 * Bornée par les ventes déjà lues, et non par la date : la borne de statut et celle de la
	 * structure sont alors celles de `getByDistribution()` mot pour mot, là où une seconde requête
	 * partant de la date devrait les réécrire et pourrait cesser de leur répondre. Les deux colonnes
	 * filtrées portent un index (`commercialisation/selling/selling.yml`, `sale` et `subscription`) ;
	 * lequel des deux sert est l'affaire de l'optimiseur et dépend du remplissage de `subscription`.
	 *
	 * Bornée à un contrat, elle ne garde que les lignes de ses souscriptions : la vente d'un adhérent
	 * sur une date porte celles de tous ses contrats, et c'est la ligne qui dit de quel contrat elle
	 * vient.
	 *
	 * Forme du dépôt pour lire des lignes à partir de ventes déjà en main : `\selling\ItemLib` en porte
	 * cinq, dont `getControlledBySales()`, qui filtre de même sur une propriété de la ligne.
	 *
	 * ⚠️ Les ingrédients d'un produit composé sont écartés, et ce n'est pas une précaution :
	 * `ItemLib::buildIngredients()` (`selling/lib/Item.l.php:850`) fabrique chaque ingrédient par `clone`
	 * de la ligne composée et ne remplace pas `subscription` dans son `merge()`, donc l'ingrédient hérite
	 * de la souscription de sa mère, et les ingrédients se partagent le prix de cette mère : les sommer
	 * avec elle compterait deux fois. Les deux accesseurs voisins posent la même borne
	 * (`ItemLib::getControlledBySales()`, `getBySales()`).
	 */
	protected static function getSubscriptionItemsBySales(\Collection $cSale, Contract $eContract = new Contract()): \Collection {

		if($cSale->empty()) {
			return new \Collection();
		}

		$mItem = \selling\Item::model()
			->select(['id', 'sale' => ['document', 'customer', 'preparationStatus'], 'unitPrice', 'number'])
			->whereSale('IN', $cSale)
			->whereSubscription('!=', NULL)
			->whereIngredientOf(NULL);

		if($eContract->notEmpty()) {
			$mItem->whereSubscription('IN', new SubscriptionModel()->select('id')->whereContract($eContract)->getSql());
		}

		return $mItem->getCollection();

	}

	/**
	 * Les ventes de cette structure sur cette date, une par adhérent.
	 *
	 * La borne de statut réunit les deux listes que le geste consulte, et il lui faut les deux
	 * entières. `\shop\SaleLib::getValidStatuses()` est celle sur laquelle l'étape `shopDate` de
	 * `Sale` refuse une seconde vente sur le même couple date et adhérent
	 * (l'étape `shopDate.type`, `selling/module/Sale.e.php:1509`) : sans elle, un adhérent dont la
	 * seule vente de la date est un panier de boutique paraîtrait sans vente, et `buildSale()` lèverait
	 * `Sale::shopDate.existing` pour tout le monde. `\selling\Sale::getCreateItemsStatuses()` porte
	 * l'autre, celle que consulte `acceptCreateItems()`, qui décide seule si une vente reçoit une
	 * ligne de plus. Elle se lit et ne se recopie pas : les deux lectures sont alors la même liste,
	 * et un statut ajouté à `acceptCreateItems()` depuis `selling` arrive ici sans que personne ait à
	 * y penser. Une vente qu'elle accepte et que cette lecture ne verrait pas sortirait son adhérent
	 * des six chiffres, ni servi, ni à servir, ni bloqué, la ligne déjà écrite suffisant par ailleurs
	 * à le retirer des engagements à servir (l'anti-join de `SubscriptionDistributionLib::selectMissing()`
	 * ne borne que sur `CANCELED`). Les trois statuts que la seconde liste ajoute sont `COMPOSITION`,
	 * `DRAFT` et `SELLING`, et `DRAFT` est atteignable sur une vente d'AMAP : `acceptStatusDraft()`
	 * l'accepte depuis `CONFIRMED` dès que la vente n'est pas facturée, et l'écran de la vente comme
	 * le geste de masse `selling/sale:doUpdateDraftCollection` l'offrent.
	 *
	 * ⚠️ Deux ventes du même adhérent sur la même date deviennent donc possibles dans cette lecture,
	 * l'étape `shopDate` n'en refusant une seconde que sur la première liste : c'est pour cela que la
	 * requête est triée, l'index par adhérent gardant la dernière ligne lue, donc la plus récente.
	 *
	 * ⚠️ La sélection est celle de `selling`, et non une liste écrite ici : ces ventes repartent dans
	 * `\selling\ItemLib::createCollection()`, donc c'est `selling` qui recalcule dessus, et ce qu'un
	 * recalcul lit appartient à celui qui recalcule, pas à celui qui l'appelle. Une liste tenue ici
	 * trancherait à sa place, et l'écart ne lèverait pas : `recalculate()` conditionne `paymentStatus`
	 * et le rappel de `sign()` à la valeur des propriétés qu'il lit (`selling/lib/Sale.l.php:2363`,
	 * `:2355`), qu'une propriété non chargée rend fausses toutes les deux.
	 */
	protected static function getByDistribution(\structure\Structure $eStructure, Distribution $eDistribution): \Collection {

		return self::getByDistributions($eStructure, new \Collection([$eDistribution['id'] => $eDistribution]))[$eDistribution['shopDate']['id']] ?? new \Collection();

	}

	/** `getByDistribution()` sur plusieurs dates en une lecture, rangée par date de boutique puis par adhérent. */
	protected static function getByDistributions(\structure\Structure $eStructure, \Collection $cDistribution): \Collection {

		return self::selectByStructure($eStructure, \selling\Sale::getSelection())
			->whereShopDate('IN', $cDistribution->getColumnCollection('shopDate'))
			->getCollection(NULL, NULL, ['shopDate', 'customer']);

	}

	/** Cette structure a-t-elle une vente, quel que soit son client, sur l'une de ces dates de boutique ? */
	public static function existsByShopDates(\structure\Structure $eStructure, \Collection $cShopDate): bool {

		return (
			$cShopDate->notEmpty() and
			\selling\Sale::model()
				->whereStructure($eStructure)
				->whereShopDate('IN', $cShopDate)
				->exists()
		);

	}

	/**
	 * Les dates de boutique où la vente de cet adhérent existe et n'accueille plus de ligne :
	 * `createByDistribution()` la saute, donc ce qu'on y commanderait ne serait jamais servi. La
	 * lecture est celle de `getByDistribution()`, et la dernière vente d'une date l'emporte comme
	 * dans son index par client.
	 *
	 * @return int[]
	 */
	public static function getShopDatesRefusingByCustomer(\structure\Structure $eStructure, \selling\Customer $eCustomer, \Collection $cShopDate): array {

		return self::getShopDatesRefusingByCustomers(new \Collection([$eStructure]), new \Collection([$eCustomer]), $cShopDate)[$eStructure['id']];

	}

	/**
	 * `getShopDatesRefusingByCustomer()` pour les fiches d'un même foyer chez plusieurs producteurs,
	 * en une lecture : l'adhérent qui reprend ses contrats en a une par producteur
	 * (`SubscriptionLib::getContinuations()`). Une date de boutique est une distribution du collectif,
	 * que tous ses producteurs servent : le refus se range donc par producteur, sans quoi la vente
	 * livrée de l'un écarterait la date chez l'autre, et la vente ouverte de l'autre lèverait le refus.
	 * Le foyer n'a qu'une fiche par producteur : chaque index par date reste celui d'un seul adhérent.
	 *
	 * @return array<int, int[]> Les dates refusées, indexées par producteur, chaque producteur passé
	 * ayant sa liste.
	 */
	public static function getShopDatesRefusingByCustomers(\Collection $cStructure, \Collection $cCustomer, \Collection $cShopDate): array {

		$refusing = array_fill_keys($cStructure->getIds(), []);

		if($cShopDate->empty() or $cCustomer->empty()) {
			return $refusing;
		}

		$cSale = self::selectByStructures($cStructure, \selling\Sale::getSelection())
			->whereCustomer('IN', $cCustomer)
			->whereShopDate('IN', $cShopDate)
			->getCollection();

		foreach($cSale as $eSale) {
			$refusing[$eSale['structure']['id']][$eSale['shopDate']['id']] = ($eSale->acceptCreateItems() === FALSE);
		}

		return array_map(fn(array $shopDates) => array_keys(array_filter($shopDates)), $refusing);

	}

	/**
	 * La borne de structure, de statut et le tri de `getByDistribution()`, écrits une fois pour ses
	 * deux lecteurs : la fiche, qui lit une date avec la sélection de `selling`, et la liste, qui en
	 * lit plusieurs avec les seules colonnes du refus (`fillSalesByDistributions()`). La date reste à
	 * l'appelant, puisque c'est elle qui change de l'un à l'autre.
	 */
	protected static function selectByStructure(\structure\Structure $eStructure, array $properties): \selling\SaleModel {

		return self::selectByStructures(new \Collection([$eStructure]), $properties);

	}

	/** `selectByStructure()` sur plusieurs structures, pour une lecture qui en couvre plusieurs à la fois. */
	protected static function selectByStructures(\Collection $cStructure, array $properties): \selling\SaleModel {

		return \selling\Sale::model()
			->select($properties)
			->whereStructure('IN', $cStructure)
			->wherePreparationStatus('IN', array_values(array_unique(array_merge(
				\shop\SaleLib::getValidStatuses(),
				\selling\Sale::getCreateItemsStatuses()
			))))
			->sort('id');

	}

	/**
	 * Les ventes que le bureau emporte en annulant ou en déplaçant ces dates (A3, R2 et R1), tous
	 * producteurs confondus, rangées par date de boutique puis par identifiant.
	 *
	 * Une vente annulée n'a plus rien à suivre, un panier expiré non plus : `acceptStatusCanceled()`
	 * refuse ce dernier, donc le laisser dans la lecture bloquerait le bureau sur une vente que
	 * personne ne peut plus toucher.
	 *
	 * La vente mère d'une commande passée sur la boutique collective n'y est pas : elle suit ses filles,
	 * qui portent les articles, le règlement et la facture. `\shop\SaleLib::synchronizeShared()`
	 * l'annule avec la dernière d'entre elles, et son jour suit celui de la date
	 * (`\shop\SaleLib::updateDeliveredAtByDate()`).
	 *
	 * La sélection est celle de `selling` : ces ventes repartent dans `\selling\SaleLib::update()`, qui
	 * exige `secured` et `closed`, et dans les deux `accept*` de R12, qui lisent la date de boutique,
	 * l'adhérent et la vente de marché parente.
	 *
	 * `$lock` lit sous verrou, pour qui écrit ces ventes dans sa transaction sur la foi de leur état.
	 */
	public static function getByShopDates(\Collection $cDate, bool $lock = FALSE): \Collection {

		$mSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate('IN', $cDate)
			->whereProfile('!=', \selling\Sale::SHARED)
			->wherePreparationStatus('NOT IN', [\selling\Sale::CANCELED, \selling\Sale::EXPIRED])
			->sort('id');

		if($lock) {
			$mSale->option('for-update');
		}

		return $mSale->getCollection(NULL, NULL, ['shopDate', 'id']);

	}

	/**
	 * Les commandes passées sur ces dates, rangées par date de boutique puis par identifiant : ce que le
	 * bureau ou le producteur annule ou déplace sans qu'aucune souscription ne le porte. Bornées aux
	 * ventes d'un producteur quand il est donné.
	 *
	 * Une commande se reconnait à une ligne sans souscription, et non à sa vente mère : la boutique
	 * rattache aussi à une vente mère le panier de l'adhérent qui l'ouvre
	 * (`\shop\SaleLib::attachSalesNotAffected()`), et une vente saisie par le producteur n'en a pas. La
	 * commande passée chez deux producteurs y tient deux ventes, que leur vente mère réunit
	 * (`DistributionLib::fillOrders()`).
	 *
	 * Le brouillon et la commande dont le paiement en ligne n'a pas abouti (`BASKET`) n'en sont pas :
	 * leur client n'a reçu aucune confirmation. Une commande livrée ne s'annule ni ne se déplace plus.
	 *
	 * `$lock` lit sous verrou, pour l'annulation qui prévient ces clients de ce qu'elle a annulé.
	 */
	public static function getOrdersByShopDates(\Collection $cDate, Producer $eProducer = new Producer(), bool $lock = FALSE): \Collection {

		$customer = ['firstName', 'name', 'email'];

		$mSale = \selling\Sale::model()
			->select([
				'id', 'shopDate', 'shopPoint', 'structure', 'sharedParent',
				'customer' => $customer,
				'sharedCustomer' => $customer
			])
			->join(\selling\Item::model(), 'm2.sale = m1.id AND m2.subscription IS NULL')
			->where('m1.shopDate', 'IN', $cDate)
			->where('m1.structure', $eProducer->empty() ? NULL : $eProducer['producer'], if: $eProducer->notEmpty())
			->where('m1.profile', '!=', \selling\Sale::SHARED)
			->where('m1.preparationStatus', 'IN', [\selling\Sale::CONFIRMED, \selling\Sale::PREPARED])
			->sort('m1.id');

		if($lock) {
			$mSale->option('for-update');
		}

		return $mSale->getCollection(NULL, NULL, ['shopDate', 'id']);

	}

	/**
	 * Les commandes de la boutique que l'annulation de ces distributions a emportées, et que les rétablir laisse
	 * annulées : celle passée chez deux producteurs compte une fois. Une commande annulée avant la distribution, par
	 * son client ou par le producteur, n'en est pas.
	 */
	public static function countOrdersCanceledByDistributions(\Collection $cDistribution): int {

		return self::selectOrdersCanceled(['orders' => new \Sql('COUNT(DISTINCT IFNULL(m1.sharedParent, m1.id))', 'int')], $cDistribution)
			->get()['orders'];

	}

	/** Ces mêmes commandes, sous la forme de `getOrdersByShopDates()`, pour prévenir leurs clients. */
	public static function getOrdersCanceledByDistributions(\Collection $cDistribution): \Collection {

		$customer = ['firstName', 'name', 'email'];

		return self::selectOrdersCanceled([
				'id', 'shopDate', 'shopPoint', 'structure', 'sharedParent',
				'customer' => $customer,
				'sharedCustomer' => $customer
			], $cDistribution)
			->sort('m1.id')
			->getCollection(NULL, NULL, ['shopDate', 'id']);

	}

	private static function selectOrdersCanceled(array $properties, \Collection $cDistribution): \selling\SaleModel {

		return \selling\Sale::model()
			->select($properties)
			->join(\selling\Item::model(), 'm2.sale = m1.id AND m2.subscription IS NULL')
			->join(Distribution::model(), 'm3.shopDate = m1.shopDate')
			->where('m3.id', 'IN', $cDistribution)
			->where('m1.profile', '!=', \selling\Sale::SHARED)
			->where('m1.preparationStatus', \selling\Sale::CANCELED)
			->where('m1.statusAt >= m3.canceledAt');

	}

	/**
	 * Les ventes d'une date suivent son lieu (décidé le 2026-11-21) : une vente née avant que le bureau
	 * change le point de la date ne garde pas un point où personne ne distribue. Le point est celui où
	 * le panier se retire, par la règle de la souscription (`Subscription::getPointAmong()`) : le sien
	 * quand la date le sert encore, sinon le premier de la date. Une date sans point actif ne déplace
	 * rien.
	 *
	 * Ne suivent que les ventes dont `selling` laisse changer le point (`acceptUpdateShopPoint()`, la
	 * garde du geste du producteur) : une vente livrée, facturée ou close garde celui de ses pièces,
	 * comme une vente de boutique garde sa date de livraison (`\shop\SaleLib::updateDeliveredAtByDate()`),
	 * et une vente que `selling` refuserait de changer à la main ne l'est pas par ce détour. La
	 * boutique déplace aussi une vente au panier (`BASKET`), que `selling` verrouille ici, et qu'une
	 * AMAP ne fait pas naitre (`buildSale()`). Une vente réglée et ouverte suit : un point de retrait
	 * n'entre ni dans son montant ni dans ses pièces, et une AMAP ne peut créer que des points de
	 * retrait (`\shop\Point::acceptCreate()`).
	 *
	 * L'appel vient de chaque enregistrement de la date par le bureau (`DistributionLib::updateShopDate()`),
	 * et non du seul changement de lieu : il réaligne aussi une vente restée sur un point que les
	 * chemins de la boutique (écrans et API) ont retiré de la date ou supprimé, et qui ne font rien
	 * suivre.
	 *
	 * R11, comme le jour d'une date déplacée : tous producteurs confondus, le droit est celui de la
	 * distribution.
	 */
	public static function updateShopPointByDistribution(Distribution $eDistribution): void {

		$eDistribution->expects(['shopDate' => ['points']]);

		DistributionLib::fillPoints(new \Collection([$eDistribution['id'] => $eDistribution]));

		if($eDistribution['cPoint']->empty()) {
			return;
		}

		$shopDateId = $eDistribution['shopDate']['id'];

		// Sous verrou : `acceptUpdateShopPoint()` garde l'écriture qui suit, et une vente livrée ou facturée
		// entre la lecture et l'écriture ne doit pas changer de point.
		$ccSale = self::getByShopDates(new \Collection([$shopDateId => $eDistribution['shopDate']]), lock: TRUE);
		$cSale = $ccSale->offsetExists($shopDateId) ? $ccSale[$shopDateId] : new \Collection();

		foreach($cSale as $eSale) {

			if($eSale->acceptUpdateShopPoint() === FALSE) {
				continue;
			}

			$ePoint = Duty::getPointAmongById($eSale['shopPoint']->empty() ? NULL : $eSale['shopPoint']['id'], $eDistribution['cPoint']);

			if($ePoint->is($eSale['shopPoint'])) {
				continue;
			}

			$eSale['shopPoint'] = $ePoint;

			\selling\SaleLib::update($eSale, ['shopPoint']);

		}

	}

	/**
	 * R12 (décidé le 30/09) : les ventes qui interdisent au bureau d'annuler, de déplacer ou de
	 * résilier. Une vente réglée ou facturée touche la comptabilité, que le geste du bureau ne réécrit
	 * jamais : le producteur régularise d'abord. Une vente clôturée de même.
	 *
	 * Une vente livrée bloque aussi : le panier a été remis, et l'annuler ou la déplacer réécrirait
	 * une remise qui a eu lieu. `selling` refuse déjà de déplacer la date d'une vente livrée
	 * (`Sale::acceptUpdateDeliveredAt()`).
	 *
	 * Les deux `accept*` de `selling` s'ajoutent (condition 1 du go, 02/10) : annuler,
	 * déplacer ou vider une vente changent sa préparation, et une vente que `selling` refuserait
	 * d'annuler à la main ne doit pas l'être par un détour. Ce sont eux qui écartent une composition,
	 * une vente trop ancienne ou un brouillon.
	 *
	 * Ils se demandent sans la date de boutique, qui fait refuser à `selling` la préparation d'une
	 * commande que son client peut encore modifier. Le bureau peut annuler ou déplacer une date dont les
	 * commandes sont ouvertes, et la commande suit : annulée, elle ne se modifie plus, et déplacée, elle
	 * reste à son client.
	 *
	 * Une vente dont un règlement attend au TPE bloque pour la même raison (D7 du chantier sumup) :
	 * `selling` refuse de l'annuler tant que la carte peut encore la payer, et la vider ou changer
	 * ses quantités ferait payer à la carte un autre montant que celui de la vente. Le déplacement,
	 * qui ne change que la date, attend avec le reste : la règle reste une pour les cinq gestes.
	 */
	public static function getBlocking(\Collection $cSale): \Collection {

		$salesSent = \payment\TerminalLib::getSalesSent($cSale);

		return $cSale->find(function(\selling\Sale $eSale) use($salesSent): bool {

			$eSaleOutsideOrder = (clone $eSale)->merge(['shopDate' => new \shop\Date()]);

			return (
				in_array($eSale['id'], $salesSent) or
				$eSale['closed'] or
				$eSale['invoice']->notEmpty() or
				$eSale->hasSuccessfulPayment() or
				$eSale['preparationStatus'] === \selling\Sale::DELIVERED or
				$eSaleOutsideOrder->acceptUpdatePreparationStatus() === FALSE or
				$eSaleOutsideOrder->acceptStatusCanceled() === FALSE
			);

		});

	}

	/**
	 * D2 : la cagnotte de l'adhérent chez le producteur règle la vente de distribution qui vient de
	 * passer livrée (tranché le 04/10, débit à la livraison). `\selling\SaleLib::update()`
	 * l'appelle à chaque passage à l'état livré, et c'est la seule porte : une vente devient livrée
	 * depuis la liste des ventes, sa fiche, la préparation des commandes ou la page d'une livraison.
	 *
	 * Le chemin est celui de la boutique quand elle règle une commande par la cagnotte
	 * (`\shop\SaleLib::createWalletPayment()`) : un règlement payé par le moyen `wallet`, posé par
	 * `PaymentTransactionLib::addCollection()`, qui retire le règlement en attente et passe par
	 * `createForTransaction()`. `PaymentLib::create()` écrit alors le débit `out-sale` et clôt le
	 * règlement.
	 *
	 * Ce qui ne se débite pas, et reste à régler sans rien écrire :
	 * - une vente sans ligne de souscription, qui n'est pas une vente de distribution ;
	 * - une vente dont aucune souscription ne se règle par la cagnotte, libre ou par l'échéancier
	 *   (`Contract::settlesByWallet()`), ou dont une se règle sur facture (`getSalesSettledByWallet()`).
	 *   Le mode se lit au moment du débit, par `getPaymentMode()`, donc un changement de mode vaut pour
	 *   toutes les ventes qui ne sont pas encore débitées (§ 7) ;
	 * - une vente déjà réglée ou facturée. C'est aussi ce qui empêche un second débit quand la vente
	 *   repasse livrée sans avoir été défaite. Défaite, elle a été remboursée par `refundWallet()`, son
	 *   net réglé est revenu à zéro, et la livraison suivante la débite de nouveau, une fois ;
	 * - une vente qui n'est plus livrée, annulée ou rouverte entre la lecture de la file et son tour ;
	 * - une vente dont le solde ne couvre pas entièrement ce que la cagnotte y règle. Ni solde négatif,
	 *   ni débit partiel de cette part, même quand la structure accepte le solde négatif en boutique
	 *   (`walletShopNegative`).
	 *
	 * Le montant est celui de la vente au moment du débit : une modulation faite avant la livraison
	 * est donc déjà dedans. Une vente qui mêle un contrat réglé par la cagnotte et un autre à la
	 * distribution n'est débitée que de la part du premier (décision du 2026-12-22), moins ce qu'un
	 * règlement plus grand que l'autre part en a déjà payé (`getOwedByWallet()`). Toute autre vente
	 * réglée en partie, par un acompte ou par la part d'un contrat que l'autre a rejoint depuis, est
	 * débitée de tout ce qui en reste dû (décision du 2026-12-24). Rend vrai quand la vente est débitée,
	 * ce que le rattrapage retire de l'enveloppe de l'échéancier (`debitWalletByCustomer()`).
	 *
	 * ⚠️ Le solde se lit verrouillé (`getForUpdate()`), dans la transaction de `SaleLib::update()` :
	 * deux ventes du même adhérent livrées en même temps par deux écrans liraient sinon le même solde,
	 * et les deux passeraient là où une seule tenait.
	 */
	public static function debitWallet(\selling\Sale $eSale): bool {

		$parts = self::getSalesSettledByWallet([$eSale['id']]);

		if($parts === []) {
			return FALSE;
		}

		\selling\Sale::model()->beginTransaction();

			// La fiche avant la vente, l'ordre de `\payment\WalletLib::debitSale()`, qui les reprend. Le
			// montant se calcule sous ce verrou : `debitSale()` ne borne qu'à ce qui reste dû de toute la
			// vente, et un débit passé entre-temps y laisserait la place d'un second.
			\selling\Customer::model()
				->select('wallet')
				->whereId($eSale['customer'])
				->getForUpdate();

			$eSaleRead = \selling\Sale::model()
				->select(['id', 'preparationStatus', 'priceIncludingVat', 'paymentAmount'])
				->whereId($eSale)
				->getForUpdate();

			// Annulée ou rouverte depuis que la file l'a lue, elle n'avait encore rien à rendre (`refundWallet()`) :
			// débitée ici, elle garderait l'argent de l'adhérent
			if($eSaleRead['preparationStatus'] !== \selling\Sale::DELIVERED) {
				\selling\Sale::model()->commit();
				return FALSE;
			}

			if($parts[$eSale['id']]['isMixed']) {

				self::fillSettledBySales(new \Collection([$eSaleRead['id'] => $eSaleRead]), TRUE);

				$amount = self::getOwedByWallet($eSaleRead);

			} else {
				$amount = \payment\PaymentTransactionLib::getOwedByElement($eSaleRead);
			}

			$debited = \payment\WalletLib::debitSale($eSale, $amount);

		\selling\Sale::model()->commit();

		if($debited) {

			\selling\Sale::model()->afterCommit('amap-debit-'.$eSale['id'], function() use($eSale): void {

				// Le crédit est validé, une exception le dirait refusé (`Module::afterCommit()`) : la vente garde le réglé du débit
				try {
					self::recalculateDebited($eSale);
				}
				catch(\Throwable $exception) {
					trigger_error('Sale #'.$eSale['id'].' debited but not recalculated: '.$exception->getMessage(), E_USER_WARNING);
				}

			});

		}

		return $debited;

	}

	/**
	 * Le réglé d'une vente débitée, recalculé une fois le débit validé quand il n'est pas la somme de ses règlements.
	 *
	 * Le débit recalcule la vente dans la transaction du crédit, dont la vue peut dater d'avant un règlement validé
	 * depuis sur la même vente, la caisse et la fiche de la vente ne tenant pas la fiche du client
	 * (`\payment\PaymentTransactionLib::recalculate()`) : payée en entier, elle resterait réglée en partie, et ce reste
	 * faux arrêterait la file du rattrapage et le départ du producteur. Ici la fiche puis la vente se verrouillent avant
	 * toute lecture simple, donc la vue date d'après ce règlement.
	 */
	public static function recalculateDebited(\selling\Sale $eSale): void {

		\selling\Sale::model()->beginTransaction();

		try {

			WalletLib::lockByCustomers(new \Collection([$eSale['customer']]));

			$eSaleRead = \selling\Sale::model()
				->select(\selling\Sale::getSelection())
				->whereId($eSale)
				->getForUpdate();

			$paid = \payment\Payment::model()
				->whereSale($eSale)
				->whereStatus(\payment\Payment::PAID)
				->getValue(new \Sql('SUM(amountIncludingVat)', 'float'));

			if(round($paid ?? 0.0, 2) !== round($eSaleRead['paymentAmount'] ?? 0.0, 2)) {
				\payment\PaymentTransactionLib::recalculate($eSaleRead);
			}

		}
		catch(\Throwable $exception) {
			\selling\Sale::model()->rollBack();
			throw $exception;
		}

		\selling\Sale::model()->commit();

	}

	/**
	 * Parmi ces ventes, celles que la cagnotte règle, en tout ou en partie : au moins une ligne d'une
	 * souscription réglée par la cagnotte, libre ou par l'échéancier, et aucune réglée sur facture, le
	 * mode se lisant au moment de la question (`SubscriptionLib::getPaymentMode()`). Une vente facturée,
	 * ou dont une ligne se règle sur facture, n'en est pas : la facture demande la vente entière, la part
	 * de la cagnotte comprise.
	 *
	 * Chaque vente rendue porte :
	 * - `schedule`, la part de ses lignes que règlent les échéances notées de l'échéancier
	 *   (`WalletLib::getEnvelopesByCustomers()`), au prix net de la ligne : le débit la juge sur
	 *   l'enveloppe ;
	 * - `wallet`, celle que règle le solde libre ;
	 * - `isMixed`, quand une autre de ses souscriptions se règle à la distribution. Les lignes sans
	 *   souscription suivent alors cette part-là. Sinon elles suivent la cagnotte, qui règle toute la
	 *   vente.
	 *
	 * Une vente facturée ou à facturer n'y est pas, sauf avec `$toInvoice`, qui la lit comme une vente mêlée quand
	 * une de ses souscriptions se règle sur facture.
	 *
	 * @param int[] $sales
	 * @return array<int, array{schedule: float, wallet: float, isMixed: bool}> par identifiant de vente
	 */
	private static function getSalesSettledByWallet(array $sales, bool $toInvoice = FALSE): array {

		$cItem = \selling\Item::model()
			->select([
				'sale' => ['invoice'],
				'netPriceIncludingVat',
				'subscription' => ['paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']]
			])
			->whereSale('IN', $sales)
			->whereSubscription('!=', NULL)
			->whereIngredientOf(NULL)
			->getCollection();

		$parts = [];
		$salesMixed = [];
		$salesInvoiced = [];

		foreach($cItem as $eItem) {

			$sale = $eItem['sale']['id'];
			$paymentMode = SubscriptionLib::getPaymentMode($eItem['subscription'])[0];

			if($eItem['sale']['invoice']->notEmpty() and $toInvoice === FALSE) {
				$salesInvoiced[$sale] = TRUE;
			} else if(Contract::settlesByWallet($paymentMode)) {

				$part = Contract::isScheduleMode($paymentMode) ? 'schedule' : 'wallet';

				$parts[$sale] ??= ['schedule' => 0.0, 'wallet' => 0.0, 'isMixed' => FALSE];
				$parts[$sale][$part] = round($parts[$sale][$part] + $eItem['netPriceIncludingVat'], 2);

			} else if($paymentMode === Contract::SALE or $toInvoice) {
				$salesMixed[$sale] = TRUE;
			} else {
				$salesInvoiced[$sale] = TRUE;
			}

		}

		$parts = array_diff_key($parts, $salesInvoiced);

		foreach(array_intersect_key($parts, $salesMixed) as $sale => $part) {

			// Des paniers à 0 € n'ont rien à demander à la cagnotte
			if(round($part['schedule'] + $part['wallet'], 2) === 0.0) {
				unset($parts[$sale]);
			} else {
				$parts[$sale]['isMixed'] = TRUE;
			}

		}

		return $parts;

	}

	/**
	 * Pose sur ces ventes de quoi partager leurs règlements entre la cagnotte et le reste
	 * (`SubscriptionPaymentLib::getSettledShare()`), comme
	 * `SubscriptionPaymentLib::fillSettledByInvoices()` sur une facture :
	 * - `amountWallet`, ce que valent les lignes que la cagnotte règle quand la vente en mêle d'autres,
	 *   réglées à la distribution. Nul pour toute autre vente, qui se règle entière d'un côté ou de
	 *   l'autre ;
	 * - `amountOutside`, ce que vaut le reste de la vente, lignes sans souscription comprises ;
	 * - `paidWallet`, ce que la cagnotte leur a réglé.
	 *
	 * `$lock` lit les règlements sous verrou (`WalletLib::getDebitedBySales()`).
	 */
	public static function fillSettledBySales(\Collection $cSale, bool $lock = FALSE): void {

		if($cSale->empty()) {
			return;
		}

		self::applySettledParts($cSale, self::getSalesSettledByWallet($cSale->getIds()), $lock);

	}

	/**
	 * Le même remplissage depuis des parts déjà lues (`getSalesSettledByWallet()`).
	 */
	private static function applySettledParts(\Collection $cSale, array $parts, bool $lock = FALSE): void {

		$debited = WalletLib::getDebitedBySales($cSale, $lock);

		foreach($cSale as $eSale) {

			$sale = $eSale['id'];

			if(array_key_exists($sale, $parts) and $parts[$sale]['isMixed']) {
				$eSale['amountWallet'] = round($parts[$sale]['schedule'] + $parts[$sale]['wallet'], 2);
			} else {
				$eSale['amountWallet'] = 0.0;
			}

			$eSale['amountOutside'] = round($eSale['priceIncludingVat'] - $eSale['amountWallet'], 2);
			$eSale['paidWallet'] = $debited[$sale];

		}

	}

	/**
	 * Ce que la cagnotte doit encore à cette vente mêlée (`fillSettledBySales()`). Un encaissement nul
	 * en base veut dire que rien n'a été encaissé, comme pour
	 * `\payment\PaymentTransactionLib::getOwedByElement()`.
	 */
	private static function getOwedByWallet(\selling\Sale $eSale): float {
		return round($eSale['amountWallet'] - SubscriptionPaymentLib::getSettledWallet($eSale, $eSale['paymentAmount'] ?? 0.0, $eSale['paidWallet']), 2);
	}

	/**
	 * Ce que chacune de ces lignes de la cagnotte demandera à la facture que sa vente attend : son montant, moins sa
	 * part de ce que la vente a déjà reçu. La cagnotte a pu payer avant qu'un autre contrat de la vente passe sur
	 * facture. Les règlements se partagent comme sur une vente mêlée (`getOwedByWallet()`).
	 *
	 * @return array<int, float> par identifiant de ligne
	 */
	private static function getWalletToInvoice(\Collection $cItem): array {

		$amounts = $cItem->getColumn('netPriceIncludingVat', 'id');

		$cSale = new \Collection();
		$shares = [];

		foreach($cItem as $eItem) {

			$eSale = $eItem['sale'];

			if($eSale['paymentStatus'] === \selling\Sale::PARTIAL_PAID) {
				$cSale[$eSale['id']] = $eSale;
				$shares[$eSale['id']][$eItem['id']] = $eItem['netPriceIncludingVat'];
			} else if(in_array($eSale['paymentStatus'], self::PAYMENT_DUE, TRUE) === FALSE) {
				$amounts[$eItem['id']] = 0.0;
			}

		}

		if($cSale->empty()) {
			return $amounts;
		}

		$parts = self::getSalesSettledByWallet($cSale->getIds(), toInvoice: TRUE);

		self::applySettledParts($cSale, $parts);

		foreach($shares as $sale => $sharesSale) {

			$amountsTotal = SubscriptionLib::getAmountSum(...array_values($sharesSale));

			// Des lignes à 0 € n'ont rien à partager
			if($amountsTotal === 0.0) {
				continue;
			}

			$eSale = $cSale[$sale];

			$amountOwed = $parts[$sale]['isMixed']
				? $amountsTotal * self::getOwedByWallet($eSale) / $eSale['amountWallet']
				: $amountsTotal * \payment\PaymentTransactionLib::getOwedByElement($eSale) / $eSale['priceIncludingVat'];

			$amounts = array_replace($amounts, SubscriptionPaymentLib::splitByShares(round($amountOwed, 2), $sharesSale));

		}

		return $amounts;

	}

	/**
	 * Ce qui reste dû de cette vente hors de la cagnotte (`fillSettledBySales()`), donc tout ce qui en
	 * reste dû quand la cagnotte n'en règle pas une part.
	 */
	private static function getOwedOutsideWallet(\selling\Sale $eSale): float {
		return round($eSale['amountOutside'] - SubscriptionPaymentLib::getSettledShare($eSale, $eSale['amountOutside'], $eSale['paymentAmount'] ?? 0.0, $eSale['paidWallet']), 2);
	}

	/**
	 * Si l'adhérent doit encore de quoi régler cette vente (`isOwed()`) hors de la cagnotte
	 * (`fillSettledBySales()`) : une vente mêlée dont il ne reste que la part de la cagnotte n'a plus rien
	 * à encaisser.
	 */
	public static function isOwedOutsideWallet(\selling\Sale $eSale): bool {

		return (
			self::isOwed($eSale) and
			($eSale['amountWallet'] === 0.0 or self::getOwedOutsideWallet($eSale) > 0.0)
		);

	}

	/**
	 * Les ventes de distribution livrées que la cagnotte de cette fiche doit encore régler, de la plus
	 * ancienne à la plus récente : celles que `debitWallet()` débiterait si le solde les couvrait.
	 * Ni réglées, ni facturées, d'un montant positif, et réglées par la cagnotte, en tout ou en partie
	 * (`getSalesSettledByWallet()`). Une vente réglée en partie y est pour ce qui en reste dû ; quand elle
	 * mêle deux façons de régler, pour ce qui reste dû de la seule part de la cagnotte.
	 *
	 * Chaque vente porte `isMixed`, et ce que la cagnotte en doit encore : `schedulePart`, que règlent
	 * les échéances notées de l'échéancier, et `walletPart`, que règle le solde libre. La façade de la
	 * cagnotte libre ne compte que la seconde, l'échéancier se réglant par ses échéances.
	 */
	public static function getWalletUnpaidByCustomer(\selling\Customer $eCustomer): \Collection {
		return self::getWalletUnpaidByCustomers(new \Collection([$eCustomer['id'] => $eCustomer]));
	}

	/**
	 * Les mêmes ventes pour plusieurs fiches en une lecture, chacune avec sa fiche (`customer`), pour
	 * un écran qui montre plusieurs cagnottes (`WalletLib::fillCoverageByCustomers()`).
	 */
	public static function getWalletUnpaidByCustomers(\Collection $cCustomer): \Collection {

		$cSale = \selling\Sale::model()
			->select(['id', 'customer', 'priceIncludingVat', 'paymentStatus', 'paymentAmount', 'deliveredAt'])
			->whereCustomer('IN', $cCustomer)
			->wherePreparationStatus(\selling\Sale::DELIVERED)
			->or(
				fn() => $this->wherePaymentStatus(NULL),
				fn() => $this->wherePaymentStatus('IN', [\selling\Sale::NOT_PAID, \selling\Sale::PARTIAL_PAID])
			)
			->whereInvoice(NULL)
			->wherePriceIncludingVat('>', 0)
			->sort(['deliveredAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

		if($cSale->empty()) {
			return $cSale;
		}

		$parts = self::getSalesSettledByWallet($cSale->getIds());

		$cSale = $cSale->find(fn(\selling\Sale $eSale) => array_key_exists($eSale['id'], $parts));

		self::applySettledParts($cSale->find(fn(\selling\Sale $eSale) => (
			$eSale['paymentStatus'] === \selling\Sale::PARTIAL_PAID or
			$parts[$eSale['id']]['isMixed']
		), clone: FALSE), $parts);

		foreach($cSale as $eSale) {

			['schedule' => $schedule, 'wallet' => $wallet, 'isMixed' => $eSale['isMixed']] = $parts[$eSale['id']];

			if($eSale['isMixed']) {

				$partsOwed = SubscriptionPaymentLib::splitByShares(self::getOwedByWallet($eSale), ['schedule' => $schedule, 'wallet' => $wallet]);

				$eSale['schedulePart'] = $partsOwed['schedule'];
				$eSale['walletPart'] = $partsOwed['wallet'];

			} else {

				$eSale['schedulePart'] = $schedule;

				if($eSale['paymentStatus'] === \selling\Sale::PARTIAL_PAID) {

					// Entre les échéances et le solde libre, les règlements se partagent comme sur une facture
					// (`SubscriptionPaymentLib::fillSettledByInvoices()`)
					$eSale['amountWallet'] = $schedule;
					$eSale['amountOutside'] = round($eSale['priceIncludingVat'] - $schedule, 2);

					$eSale['schedulePart'] = self::getOwedByWallet($eSale);

				}

				$eSale['walletPart'] = round(\payment\PaymentTransactionLib::getOwedByElement($eSale) - $eSale['schedulePart'], 2);

			}

		}

		return $cSale->find(fn(\selling\Sale $eSale) => $eSale['isMixed'] === FALSE or round($eSale['schedulePart'] + $eSale['walletPart'], 2) > 0.0);

	}

	/**
	 * Ce que chacune de ces souscriptions laisse à régler sur les ventes livrées de sa cagnotte
	 * (`getWalletUnpaidByCustomers()`), par identifiant de souscription : la somme de ses seules
	 * lignes, et non le prix des ventes. Une vente réunit les contrats d'un même producteur à une date,
	 * et son prix compté sous chacun d'eux le compterait deux fois. Ce que la cagnotte doit encore
	 * d'une vente mêlée ou réglée en partie est partagé entre les seules lignes qu'elle règle, la part de
	 * l'échéancier (`schedulePart`) entre les siennes. Une souscription sans ligne à régler vaut 0.
	 *
	 * @return array<int, float>
	 */
	public static function getWalletUnpaidBySubscriptions(\Collection $cSubscription): array {

		$unpaid = array_fill_keys($cSubscription->getIds(), 0.0);

		if($cSubscription->empty()) {
			return $unpaid;
		}

		$cSale = self::getWalletUnpaidByCustomers($cSubscription->getColumnCollection('customerProducer'));

		if($cSale->empty()) {
			return $unpaid;
		}

		$cItem = \selling\Item::model()
			->select([
				'id', 'sale', 'netPriceIncludingVat',
				'subscription' => ['paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']]
			])
			->whereSale('IN', $cSale)
			->whereSubscription('!=', NULL)
			->whereIngredientOf(NULL)
			->sort('id')
			->getCollection(NULL, NULL, ['sale', 'id']);

		foreach($cItem as $sale => $cItemSale) {

			$eSale = $cSale[$sale];

			$amounts = ($eSale['isMixed'] or $eSale['paymentStatus'] === \selling\Sale::PARTIAL_PAID)
				? self::splitWalletUnpaid($eSale, $cItemSale)
				: $cItemSale->getColumn('netPriceIncludingVat', 'id');

			foreach($cItemSale as $eItem) {

				$subscription = $eItem['subscription']['id'];

				// La vente peut porter les lignes d'un contrat que l'appelant ne demande pas, ou que la cagnotte ne
				// règle pas
				if(array_key_exists($subscription, $unpaid)) {
					$unpaid[$subscription] = round($unpaid[$subscription] + ($amounts[$eItem['id']] ?? 0.0), 2);
				}

			}

		}

		return $unpaid;

	}

	/**
	 * Ce que chaque ligne de souscription de cette vente doit encore à la cagnotte
	 * (`getWalletUnpaidByCustomers()`), au prorata de son montant : `schedulePart` entre celles de
	 * l'échéancier, `walletPart` entre celles du solde libre. Une ligne réglée autrement n'y est pas.
	 *
	 * @return array<int, float> par identifiant de ligne
	 */
	private static function splitWalletUnpaid(\selling\Sale $eSale, \Collection $cItem): array {

		$shares = ['schedulePart' => [], 'walletPart' => []];

		// Hors d'une vente mêlée, le solde libre règle aussi les lignes sans souscription, qui prennent leur part
		if($eSale['isMixed'] === FALSE) {
			$shares['walletPart'][0] = round($eSale['priceIncludingVat'] - $cItem->sum('netPriceIncludingVat'), 2);
		}

		foreach($cItem as $eItem) {

			$paymentMode = SubscriptionLib::getPaymentMode($eItem['subscription'])[0];

			if(Contract::settlesByWallet($paymentMode)) {
				$shares[Contract::isScheduleMode($paymentMode) ? 'schedulePart' : 'walletPart'][$eItem['id']] = $eItem['netPriceIncludingVat'];
			}

		}

		$amounts = [];

		foreach($shares as $part => $sharesPart) {
			if($eSale[$part] > 0.0) {
				$amounts += SubscriptionPaymentLib::splitByShares($eSale[$part], $sharesPart);
			}
		}

		return $amounts;

	}

	/**
	 * Les contrats de ce rattachement que règle chacune de ces ventes, par identifiant de vente : celles
	 * qui ne portent aucune ligne d'une souscription d'un de ses contrats n'y sont pas. L'historique des
	 * règlements d'un adhérent (`PaymentHistoryLib`) ne garde ainsi que les débits de sa cagnotte qui
	 * règlent une distribution de ce producteur dans cette AMAP, et nomme leurs contrats : la cagnotte
	 * est celle de sa fiche dans la boutique du producteur, qui règle aussi ses ventes hors de l'AMAP.
	 *
	 * D'une vente mêlée, seuls les contrats réglés par la cagnotte sont nommés. Tous le sont quand aucun
	 * ne l'est plus : le débit d'un contrat passé depuis à la distribution garde sa ligne.
	 *
	 * @param int[] $sales
	 * @return array<int, string[]> les noms des contrats, rangés, par identifiant de vente
	 */
	public static function getContractNamesBySales(Producer $eProducer, array $sales): array {

		$eProducer->expects(['id']);

		if($sales === []) {
			return [];
		}

		$cItem = \selling\Item::model()
			->select([
				'sale',
				'subscription' => ['paymentMode', 'invoicing', 'contract' => ['name', 'paymentMode', 'invoicing']]
			])
			->whereSale('IN', $sales)
			->whereSubscription('IN', new SubscriptionModel()
				->select('id')
				->whereContract('IN', new ContractModel()->select('id')->whereProducer($eProducer)->getSql('t'))
				->getSql())
			->whereIngredientOf(NULL)
			->getCollection();

		$names = [];
		$namesWallet = [];

		foreach($cItem as $eItem) {

			$names[$eItem['sale']['id']][] = $eItem['subscription']['contract']['name'];

			if(Contract::settlesByWallet(SubscriptionLib::getPaymentMode($eItem['subscription'])[0])) {
				$namesWallet[$eItem['sale']['id']][] = $eItem['subscription']['contract']['name'];
			}

		}

		$names = array_replace($names, $namesWallet);

		$collator = \L::getCollator(TRUE);

		foreach($names as $sale => $contracts) {
			$contracts = array_values(array_unique($contracts));
			usort($contracts, fn(string $name1, string $name2) => $collator->compare($name1, $name2));
			$names[$sale] = $contracts;
		}

		return $names;

	}

	/**
	 * Les règlements reçus sur ces ventes et ces factures, du plus ancien au plus récent : les lignes
	 * « payé » de l'historique des règlements d'un adhérent (`PaymentHistoryLib`). Un règlement en
	 * attente (`NOT_PAID`, le TPE qui n'a pas répondu) ou en échec n'a rien réglé. Le règlement se lit
	 * sans son flux bancaire, qui vit dans la base de la structure.
	 *
	 * Un règlement par la cagnotte en est un comme un autre : la vente ou la facture qu'il règle se
	 * règle à la distribution ou sur facture, et le débit de la cagnotte qui lui répond est une autre
	 * ligne. Une vente que la cagnotte règle entière n'est pas ici : elle n'a que ce débit.
	 */
	public static function getPaymentsByPayers(\structure\Structure $eStructure, \Collection $cSale, \Collection $cInvoice): \Collection {

		if($cSale->empty() and $cInvoice->empty()) {
			return new \Collection();
		}

		return \payment\Payment::model()
			->select([
				// `method` dit un règlement par la cagnotte, qui solde d'abord la part de l'échéancier
				// (`SubscriptionPaymentLib::getSettledShare()`).
				'id', 'sale', 'invoice', 'amountIncludingVat', 'method' => ['fqn'], 'methodName', 'paidAt'
			])
			->whereStructure($eStructure)
			->or(
				// Une liste vide ne désigne aucune ligne (`whereBuild()`) : sa branche ne prend rien.
				fn() => $this->whereSale('IN', $cSale),
				fn() => $this->whereInvoice('IN', $cInvoice)
			)
			->whereStatus(\payment\Payment::PAID)
			->sort(['paidAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Le rattrapage au crédit : les ventes livrées que la cagnotte n'avait pas pu régler se débitent,
	 * de la plus ancienne à la plus récente, chacune de tout ce que la cagnotte en règle. Sans ce
	 * rattrapage, une vente livrée sur un solde insuffisant resterait à régler pour toujours, rien
	 * d'autre ne la débitant après sa livraison.
	 *
	 * Le solde se partage en deux (`WalletLib::getEnvelopesByCustomers()`) : l'enveloppe, ce que les
	 * échéances notées de l'échéancier ont versé et que ses ventes n'ont pas encore pris, et le solde
	 * libre, le reste, qui règle la cagnotte libre. Une échéance réglée l'est par l'argent versé, et
	 * aucune vente de la cagnotte libre ne le prend. Une vente se débite quand l'enveloppe couvre sa
	 * part de l'échéancier et le solde libre sa part de la cagnotte libre :
	 * - une part de l'échéancier que l'enveloppe ne couvre pas écarte la vente, sans arrêter la file :
	 *   l'échéance suivante la réglera ;
	 * - une part de la cagnotte libre que le solde libre ne couvre pas arrête la file de la cagnotte
	 *   libre : une vente plus récente et moins chère ne passe pas devant elle. Les ventes de
	 *   l'échéancier seul continuent, leur argent étant ailleurs.
	 *
	 * La livraison emprunte le même parcours (`debitWalletByDelivery()`), pour la même règle : la
	 * couverture que l'écran annonce (`WalletLib::fillCoverage()`) retire l'impayé du solde libre
	 * avant toute date, donc une vente neuve ne se règle pas tant qu'une plus ancienne attend.
	 *
	 * Le solde se relit sous le verrou de la fiche avant chaque vente, comme `debitWallet()` le relit
	 * pour débiter. L'enveloppe se lit une fois, ce verrou pris : noter une échéance le prend aussi
	 * (`SubscriptionPaymentLib::pay()`), donc seul ce parcours la change ensuite, de la part de
	 * l'échéancier de chaque vente débitée. Rien ne lève : une vente que le solde ne couvre
	 * pas s'écarte sans écrire, et le crédit qui a déclenché le rattrapage, dans la même transaction,
	 * reste acquis.
	 */
	public static function debitWalletByCustomer(\selling\Customer $eCustomer): void {

		$cSale = self::getWalletUnpaidByCustomer($eCustomer);

		if($cSale->empty()) {
			return;
		}

		\selling\Sale::model()->beginTransaction();

			$walletStopped = FALSE;
			$envelope = NULL;

			foreach($cSale as $eSale) {

				if($walletStopped and $eSale['walletPart'] > 0.0) {
					continue;
				}

				$wallet = \selling\Customer::model()
					->select('wallet')
					->whereId($eCustomer)
					->getForUpdate()['wallet'];

				if($wallet === NULL) {
					break;
				}

				$envelope ??= WalletLib::getEnvelopesByCustomers(new \Collection([$eCustomer['id'] => $eCustomer]))[$eCustomer['id']];

				if($envelope < $eSale['schedulePart']) {
					continue;
				}

				if($eSale['walletPart'] > 0.0 and round($wallet - $envelope, 2) < $eSale['walletPart']) {
					$walletStopped = TRUE;
					continue;
				}

				if(self::debitWallet($eSale)) {
					$envelope = round($envelope - $eSale['schedulePart'], 2);
				}

			}

		\selling\Sale::model()->commit();

	}

	/**
	 * Ce que les factures demandent, ou demanderont à leur émission, des livraisons en cagnotte de chacune
	 * de ces fiches (`getOwedBySubscriptions()`), par identifiant de fiche. La cagnotte ne les débite pas, et
	 * son solde n'est pas à rendre tant qu'elles restent dues (décision du 2026-12-24).
	 *
	 * @return array<int, float>
	 */
	public static function getWalletInvoicedByCustomers(\Collection $cCustomer): array {

		$invoiced = array_fill_keys($cCustomer->getIds(), 0.0);

		if($cCustomer->empty()) {
			return $invoiced;
		}

		$cSubscription = Subscription::model()
			->select(['id', 'customerProducer', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']])
			->whereCustomerProducer('IN', $cCustomer)
			->whereStatus('!=', Subscription::DRAFT)
			->getCollection(NULL, NULL, 'id')
			->find(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::WALLET);

		foreach(self::getOwedBySubscriptions($cSubscription, untilToday: FALSE) as $eItem) {

			$customer = $cSubscription[$eItem['subscription']['id']]['customerProducer']['id'];
			$owed = $eItem['ePayer']->empty() ? $eItem['uninvoiced'] : ($eItem['owed'] ?? 0.0);

			$invoiced[$customer] = SubscriptionLib::getAmountSum($invoiced[$customer], $owed);

		}

		return $invoiced;

	}

	/**
	 * Le débit au passage à l'état livré, que `\selling\SaleLib::update()` appelle pour toute vente :
	 * la vente livrée prend son rang parmi les ventes livrées impayées de l'adhérent
	 * (`debitWalletByCustomer()`), et ne se règle que si le solde couvre aussi toutes celles qui la
	 * précèdent.
	 *
	 * Une vente que la cagnotte ne règle pas, celle d'une boutique ou d'un contrat réglé autrement,
	 * sort à la première question, sans lire les autres ventes du client : un client de boutique
	 * en porte des centaines.
	 */
	public static function debitWalletByDelivery(\selling\Sale $eSale): void {

		$eSale->expects(['id', 'customer']);

		if(self::getSalesSettledByWallet([$eSale['id']]) === []) {
			return;
		}

		self::debitWalletByCustomer($eSale['customer']);

	}

	/**
	 * Les souscriptions dont ces ventes portent un panier.
	 *
	 * Une date qu'aucune vente ne sert plus sort du montant du contrat
	 * (`SubscriptionDistribution::getUnservedSql()`, décidé le 2026-11-25), et y revient quand une
	 * vente la sert de nouveau. `\selling\SaleLib` lit donc ces souscriptions avant d'annuler, de
	 * rétablir ou de supprimer, puisqu'une suppression efface les lignes qui les nomment, et
	 * repartage leurs échéances après le geste, dans sa transaction
	 * (`SubscriptionPaymentLib::recalculateBySubscriptions()`). `\selling\ItemLib` lit la souscription
	 * sur la ligne qu'il retire.
	 *
	 * Une requête même pour une vente qui n'est pas d'AMAP, et non une sortie avant elle comme dans
	 * `\selling\ItemLib` : seule la ligne nomme la souscription, la vente ne porte aucune marque qui
	 * dirait qu'elle sert un panier.
	 */
	public static function getSubscriptionsBySales(\Collection $cSale): \Collection {

		return \selling\Item::model()
			->whereSale('IN', $cSale)
			->whereSubscription('!=', NULL)
			->getColumn('subscription');

	}

	/**
	 * D2 : une vente de distribution débitée par `debitWallet()` qui quitte l'état livré, qu'elle
	 * repasse confirmée ou soit annulée, rend à la cagnotte ce qu'elle lui a pris (arbitré
	 * le 04/10). `\selling\SaleLib::update()` l'appelle à chaque sortie de l'état livré.
	 *
	 * Rien n'est supprimé, comme pour le pointage annulé de D1 (cadrage § 4) : le règlement par la
	 * cagnotte est clos dès sa création (`PaymentLib::writeWallet()`), et `PaymentLib` refuse de
	 * modifier ou de supprimer un règlement clos. Le remboursement est donc un second règlement par la
	 * cagnotte, payé, pour l'opposé du net : `WalletLib::createFromPayment()` en fait une ligne
	 * `out-sale` positive, qui recrédite la cagnotte. Le net réglé de la vente revient à zéro, que
	 * `PaymentTransactionLib::recalculate()` lit comme non réglé, ce qui rouvre le débit à la
	 * livraison suivante.
	 *
	 * Le déclencheur est la présence d'un débit par la cagnotte non encore remboursé, pas le mode de
	 * règlement : un débit fait avant un changement de mode se rembourse quand même, et une vente
	 * facturée, que `debitWallet()` ne débite jamais, n'a rien à rembourser.
	 *
	 * ⚠️ Un règlement par la cagnotte saisi à la main sur une vente de distribution ne se distingue
	 * pas d'un débit de `debitWallet()` : il se rembourse de même à la sortie de l'état livré.
	 */
	public static function refundWallet(\selling\Sale $eSale): void {

		$hasSubscription = \selling\Item::model()
			->whereSale($eSale)
			->whereSubscription('!=', NULL)
			->exists();

		if($hasSubscription === FALSE) {
			return;
		}

		$eSaleRead = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale)
			->get();

		$eMethodWallet = \payment\MethodLib::getByFqn($eSaleRead['structure'], \payment\MethodLib::WALLET);

		$net = round(\payment\Payment::model()
			->whereSale($eSaleRead)
			->whereMethod($eMethodWallet)
			->whereStatus(\payment\Payment::PAID)
			->getValue(new \Sql('SUM(amountIncludingVat)', 'float')) ?? 0.0, 2);

		if($net <= 0.0) {
			return;
		}

		\payment\PaymentTransactionLib::addCollection($eSaleRead, new \Collection([
			new \payment\Payment([
				'method' => $eMethodWallet,
				'amountIncludingVat' => -1 * $net,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date()
			])
		]));

		// `\selling\SaleLib::update()` recalcule ensuite la vente qu'il tient, et `recalculatePayment()`
		// y réécrit le statut de règlement depuis son `paymentAmount` : le net recalculé doit donc
		// revenir sur cet élément, sinon le statut d'avant le remboursement est réécrit par-dessus.
		$eSale->merge($eSaleRead->extracts(['paymentStatus', 'paymentAmount', 'paidAt']));

	}

	/**
	 * R10 : les ventes d'une date postérieure à `$endAt` que cette fin prive d'un panier de la souscription, prêtes
	 * pour `updateSubscriptionItems()` (`prepareSubscriptionAfter()`).
	 *
	 * ⚠️ Seules les lignes mères se lisent (`ingredientOf IS NULL`) : `\selling\ItemLib::deleteCollection()`
	 * retire déjà les ingrédients d'une ligne composée, qui héritent de sa souscription par le `clone`
	 * de `ItemLib::buildIngredients()` (`selling/lib/Item.l.php:864`). Les lire aussi les ferait
	 * supprimer deux fois. La borne est celle de `getSubscriptionItemsBySales()`, pour une autre
	 * raison : là, ne pas compter deux fois.
	 *
	 * La date se lit sur la ligne, que R1 garde alignée sur sa vente : une vente datée jusqu'à la fin garde tous ses
	 * paniers, ceux qui y sont avancés compris (`SubscriptionDistribution::isCountedFrom()`).
	 *
	 * La vente vient avec la sélection de `selling` et non avec celle de la ligne : elle repart dans
	 * `recalculate()` puis, vidée, dans `SaleLib::update()`, et elle passe par les `accept*` de R12.
	 *
	 * Les ventes se lisent sous leur verrou (`getSubscriptionSalesForUpdate()`) : l'appelant les juge et
	 * les vide dans sa transaction.
	 */
	public static function getBySubscriptionAfterForUpdate(Subscription $eSubscription, string $endAt): \Collection {
		return self::prepareSubscriptionAfter($eSubscription, $endAt, self::getSubscriptionSalesForUpdate(fn() => self::selectSubscriptionItemsAfter($eSubscription, $endAt)));
	}

	/** Les mêmes ventes sans leur verrou, pour l'écran qui nomme avant le geste celles qui le refuseraient. */
	public static function getBySubscriptionAfter(Subscription $eSubscription, string $endAt): \Collection {
		return self::prepareSubscriptionAfter($eSubscription, $endAt, self::groupSubscriptionItems(self::selectSubscriptionItemsAfter($eSubscription, $endAt)->getCollection()));
	}

	/**
	 * Ce que la fin de la souscription retire à ces ventes, toutes d'après elle. La ligne d'une date réunit le panier de
	 * la date et ceux qui y sont reportés (R-29), et ceux-ci restent dus quand leur propre date est gardée : la ligne ne
	 * perd que les paniers qui sortent (`prepareSubscriptionNumber()`). Une vente dont aucun panier ne reste perd ses
	 * lignes en entier, quelle que soit la quantité que le producteur y a mise, et une vente qui ne perd rien n'est pas
	 * rendue : elle ne retient pas le geste et ne s'écrit pas.
	 *
	 * Une commande par date n'a ni absence ni report, et ses paniers sortent donc tous.
	 */
	private static function prepareSubscriptionAfter(Subscription $eSubscription, string $endAt, \Collection $cSale): \Collection {

		if($cSale->empty()) {
			return $cSale;
		}

		$eSubscription->expects(['number']);

		$from = new \DateTimeImmutable($endAt)->modify('+1 day')->format('Y-m-d');

		$numbersOut = [];
		$shopDatesKept = [];

		foreach(SubscriptionDistributionLib::getBySubscription($eSubscription) as $eSubscriptionDistribution) {

			$eDistributionServed = $eSubscriptionDistribution->getDistributionServed();

			if($eDistributionServed->empty()) {
				continue;
			}

			$shopDateId = $eDistributionServed['shopDate']['id'];

			if($eSubscriptionDistribution->isCountedFrom($from)) {

				if(array_key_exists($shopDateId, $numbersOut) === FALSE) {
					$numbersOut[$shopDateId] = 0.0;
				}

				$numbersOut[$shopDateId] += $eSubscriptionDistribution['number'] ?? $eSubscription['number'];

			} else {
				$shopDatesKept[] = $shopDateId;
			}

		}

		$cSaleOut = new \Collection();

		foreach($cSale as $saleId => $eSale) {

			$shopDateId = $eSale['shopDate']['id'];

			if(in_array($shopDateId, $shopDatesKept, TRUE) === FALSE) {
				$eSale['cItemSubscriptionUpdate'] = new \Collection();
				$cSaleOut[$saleId] = $eSale;
			} else if(array_key_exists($shopDateId, $numbersOut)) {
				self::prepareSubscriptionNumber(new \Collection([$eSale]), -$numbersOut[$shopDateId]);
				$cSaleOut[$saleId] = $eSale;
			}

		}

		return $cSaleOut;

	}

	private static function selectSubscriptionItemsAfter(Subscription $eSubscription, string $endAt): \selling\ItemModel {
		return self::selectSubscriptionItems(new \Collection([$eSubscription]))->whereDeliveredAt('>', $endAt);
	}

	/**
	 * Les ventes du producteur sur la date de cette livraison : son annulation comme son report les
	 * annulent toutes, puisque rien n'est plus livré par lui ce jour-là (G9-21). Même lecture que la
	 * création des ventes, qui retrouve ainsi une vente annulée et ne la recrée pas, mais rangée par
	 * vente : l'adhérent qui a un panier et une commande y a deux ventes, dont l'index par adhérent de
	 * `getByDistribution()` ne garderait que la dernière.
	 *
	 * `$lock` lit sous verrou, pour qui écrit ces ventes dans sa transaction sur la foi de leur état.
	 */
	public static function getByHolder(DistributionHolder $e, bool $lock = FALSE): \Collection {

		$e->expects(['distribution' => ['shopDate'], 'producer' => ['producer']]);

		$mSale = self::selectByStructure($e['producer']['producer'], \selling\Sale::getSelection())
			->whereShopDate($e['distribution']['shopDate']);

		if($lock) {
			$mSale->option('for-update');
		}

		return $mSale->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Le nombre de ventes du producteur sur cette date qui portent un panier, les annulées écartées :
	 * celles dont un report fait passer les lignes au jour choisi. Une commande de la boutique n'en est
	 * pas, le report l'annule (`getOrdersByShopDates()`).
	 */
	public static function countBasketsByHolder(DistributionHolder $e): int {

		$cSale = self::getByHolder($e)->find(fn(\selling\Sale $eSale) => $eSale['preparationStatus'] !== \selling\Sale::CANCELED);

		return count(array_unique(self::getSubscriptionItemsBySales($cSale)->getColumnCollection('sale')->getIds()));

	}

	/**
	 * Les ventes de la date d'accueil qui reçoivent les paniers d'un report du producteur, la quantité
	 * déjà ajoutée (`prepareSubscriptionNumber()`), sur le modèle du report d'une absence
	 * (`SubscriptionDistributionLib::absent()`). Une souscription sans vente sur la date d'accueil n'a
	 * rien à reprendre : la création des ventes de la date servira le report par la seconde passe.
	 *
	 * Une vente par souscription et non par adhérent : deux souscriptions d'un même adhérent partagent
	 * la vente, mais chacune n'en porte que ses propres lignes, que `updateSubscriptionItems()` écrit
	 * une à une. Elles se lisent sous leur verrou, l'appelant les juge et les écrit dans sa transaction.
	 *
	 * Chaque panier dit s'il entre ainsi dans une vente (`soldHosted`), ce qui décide de sa marque
	 * (`SubscriptionDistributionLib::postponeHosted()`).
	 */
	public static function prepareHosted(\Collection $cSubscriptionDistribution, Distribution $eDistributionHost): \Collection {

		$eDistributionHost->expects(['shopDate']);

		$cSubscription = new \Collection();
		$numbers = [];

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			$eSubscription = $eSubscriptionDistribution['subscription'];

			if($cSubscription->offsetExists($eSubscription['id']) === FALSE) {
				$cSubscription[$eSubscription['id']] = $eSubscription;
				$numbers[$eSubscription['id']] = 0.0;
			}

			$numbers[$eSubscription['id']] += $eSubscriptionDistribution['number'] ?? $eSubscription['number'];

		}

		$cDistributionHost = new \Collection([$eDistributionHost['id'] => $eDistributionHost]);
		$cSaleHost = new \Collection();
		$sold = [];

		foreach($cSubscription as $subscriptionId => $eSubscription) {

			$cSale = self::getBySubscriptionAndDistributionsForUpdate($eSubscription, $cDistributionHost);

			self::prepareSubscriptionNumber($cSale, $numbers[$subscriptionId]);

			foreach($cSale as $eSale) {
				$cSaleHost[] = $eSale;
			}

			$sold[$subscriptionId] = $cSale->notEmpty();

		}

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {
			$eSubscriptionDistribution['soldHosted'] = $sold[$eSubscriptionDistribution['subscription']['id']];
		}

		return $cSaleHost;

	}

	/**
	 * G3 : les ventes qui portent une ligne de cette souscription sur l'une de ces distributions, sur
	 * la forme de `getBySubscriptionAfterForUpdate()`. Ce sont la date que l'adhérent quitte et celle qui
	 * accueille son report, qui ne tombent jamais sur la même vente, une vente n'ayant qu'une date.
	 *
	 * La date se lit sur la ligne par sa date de boutique, la colonne que l'anti-join de
	 * `SubscriptionDistributionLib::selectMissing()` lit pour ne pas servir deux fois.
	 */
	public static function getBySubscriptionAndDistributions(Subscription $eSubscription, \Collection $cDistribution): \Collection {
		return self::groupSubscriptionItems(self::selectSubscriptionItemsByDistributions($eSubscription, $cDistribution)->getCollection());
	}

	/** `getBySubscriptionAndDistributions()` sous le verrou des ventes, pour le geste qui les écrit sur la foi de leur état. */
	public static function getBySubscriptionAndDistributionsForUpdate(Subscription $eSubscription, \Collection $cDistribution): \Collection {
		return self::getSubscriptionSalesForUpdate(fn() => self::selectSubscriptionItemsByDistributions($eSubscription, $cDistribution));
	}

	private static function selectSubscriptionItemsByDistributions(Subscription $eSubscription, \Collection $cDistribution): \selling\ItemModel {
		return self::selectSubscriptionItems(new \Collection([$eSubscription]))->whereShopDate('IN', $cDistribution->getColumnCollection('shopDate'));
	}

	/**
	 * Les ventes d'une date qui refusent qu'un panier de ces souscriptions y change (`getBlocking()`), lues en une
	 * fois : la date d'accueil d'un report, parmi celles que `prepareHosted()` reprend, et la date qu'une absence
	 * quitterait. L'écran le dit avant le geste.
	 */
	public static function getBlockingByDistribution(\Collection $cSubscriptionDistribution, Distribution $eDistribution): \Collection {

		if($cSubscriptionDistribution->empty()) {
			return new \Collection();
		}

		$cItem = self::selectSubscriptionItems($cSubscriptionDistribution->getColumnCollection('subscription'))
			->whereShopDate($eDistribution['shopDate'])
			->getCollection();

		return self::getBlocking(self::groupSubscriptionItems($cItem));

	}

	/**
	 * La vente de cette date que chacune de ces souscriptions doit encore, pour celles qui se règlent à
	 * chaque distribution, dérogation comprise (`isOwed()`), avec leur part de ce qui en reste dû (`owed`,
	 * `fillOwed()`). Une souscription sans vente due n'a pas de clé. La vente se trouve par ses lignes :
	 * c'est la ligne qui porte la souscription, et la date de boutique celle de la distribution. Deux
	 * souscriptions d'un même producteur partagent la même vente.
	 *
	 * @return array<int, \selling\Sale> par identifiant de souscription
	 */
	public static function getDueBySubscriptions(\Collection $cSubscription, \shop\Date $eShopDate): array {

		$sales = [];

		foreach(self::getItemsBySubscriptions($cSubscription, $eShopDate) as $eItem) {

			$eSale = $eItem['sale'];

			if(self::isOwed($eSale)) {
				$sales[$eSale['id']] ??= ['payer' => $eSale, 'cSubscription' => new \Collection(), 'cItem' => new \Collection()];
				$sales[$eSale['id']]['cSubscription'][$eItem['subscription']['id']] = $eItem['subscription'];
				$sales[$eSale['id']]['cItem'][] = $eItem;
			}

		}

		$salesBySubscription = [];

		foreach(self::fillOwed($sales) as ['payer' => $eSale, 'cSubscription' => $cSubscriptionBySale]) {
			$salesBySubscription += array_fill_keys($cSubscriptionBySale->getIds(), $eSale);
		}

		return $salesBySubscription;

	}

	/** Les lignes des ventes d'une date, pour les seules souscriptions réglées à chaque distribution. */
	private static function getItemsBySubscriptions(\Collection $cSubscription, \shop\Date $eShopDate): \Collection {

		$cSubscriptionSale = $cSubscription->find(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::SALE);

		if($cSubscriptionSale->empty()) {
			return new \Collection();
		}

		return \selling\Item::model()
			->select(['id', 'subscription', 'netPriceIncludingVat', 'sale' => ['priceExcludingVat', 'priceIncludingVat', 'paymentStatus', 'paymentAmount']])
			->whereSubscription('IN', $cSubscriptionSale)
			->whereShopDate($eShopDate)
			->whereIngredientOf(NULL)
			->whereStatus('NOT IN', [\selling\Sale::CANCELED, \selling\Sale::EXPIRED])
			->getCollection();

	}

	/**
	 * Ce que ces souscriptions doivent encore sur ces dates une fois livrées : réglées à chaque
	 * distribution, la vente livrée ; sur facture, la facture émise qui porte la vente. Une vente sans
	 * facture émise n'a encore rien à régler sur facture. Lu par la relance des impayés, sur une date,
	 * pour les contrats réglés à la distribution (`RemindLib::getUnpaidRecipients()`). La part de chaque
	 * ligne dans ce qui reste dû se lit par `getOwedBySubscriptions()`.
	 *
	 * Une pièce se rend une fois avec les souscriptions qu'elle porte, une vente réunissant les
	 * contrats d'un même producteur à une date, et une facture plusieurs dates. Elle porte leur part de ce
	 * qui en reste dû (`owed`, `fillOwed()`), que l'adhérent lit dans son e-mail.
	 *
	 * @return array<string, array{payer: \selling\Sale|\selling\Invoice, cSubscription: \Collection}> par pièce
	 */
	public static function getUnpaidBySubscriptions(\Collection $cSubscription, \Collection $cShopDate): array {

		$cSubscriptionPayer = $cSubscription->find(fn(Subscription $eSubscription) => in_array(SubscriptionLib::getPaymentMode($eSubscription)[0], [Contract::SALE, Contract::INVOICE], TRUE));

		if(
			$cSubscriptionPayer->empty() or
			$cShopDate->empty()
		) {
			return [];
		}

		$cItem = \selling\Item::model()
			->select([
				'id', 'subscription', 'netPriceIncludingVat',
				'sale' => [
					'priceExcludingVat', 'priceIncludingVat', 'paymentStatus', 'paymentAmount', 'deliveredAt',
					'invoice' => ['number', 'date', 'priceExcludingVat', 'netPriceIncludingVat', 'status', 'paymentStatus', 'paymentAmount']
				]
			])
			->whereSubscription('IN', $cSubscriptionPayer)
			->whereShopDate('IN', $cShopDate)
			->whereIngredientOf(NULL)
			->whereStatus(\selling\Sale::DELIVERED)
			->getCollection();

		$unpaid = [];

		foreach($cItem as $eItem) {

			$eSubscription = $cSubscriptionPayer[$eItem['subscription']['id']];
			$eInvoice = $eItem['sale']['invoice'];

			if(SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::SALE) {
				$ePayer = $eItem['sale'];
			} else if($eInvoice->notEmpty() and in_array($eInvoice['status'], [\selling\Invoice::CONFIRMED, \selling\Invoice::GENERATED], TRUE)) {
				$ePayer = $eInvoice;
			} else {
				continue;
			}

			if(self::isOwed($ePayer) === FALSE) {
				continue;
			}

			$payer = $ePayer::class.'-'.$ePayer['id'];

			$unpaid[$payer] ??= ['payer' => $ePayer, 'cSubscription' => new \Collection(), 'cItem' => new \Collection()];
			$unpaid[$payer]['cSubscription'][$eSubscription['id']] = $eSubscription;
			$unpaid[$payer]['cItem'][] = $eItem;

		}

		return self::fillOwed($unpaid);

	}

	/**
	 * Pose sur chaque pièce à régler (`isOwed()`) ce que ces lignes y doivent encore (`owed`,
	 * `getOwedAmount()`), et retire celles où elles ne doivent rien. La pièce peut porter d'autres
	 * lignes, d'un contrat réglé autrement ou d'un achat fait hors de l'AMAP, que l'adhérent paie à part.
	 *
	 * @param array<int|string, array{payer: \Element, cSubscription: \Collection, cItem: \Collection}> $pieces
	 * @return array<int|string, array{payer: \Element, cSubscription: \Collection}> sous les mêmes clés
	 */
	private static function fillOwed(array $pieces): array {

		$owed = [];
		$cInvoicePartial = new \Collection();
		$cSalePartial = new \Collection();

		foreach($pieces as ['payer' => $ePayer]) {

			if(self::isDue($ePayer)) {
				continue;
			}

			if($ePayer instanceof \selling\Invoice) {
				$cInvoicePartial[$ePayer['id']] = $ePayer;
			} else {
				$cSalePartial[$ePayer['id']] = $ePayer;
			}

		}

		SubscriptionPaymentLib::fillSettledByInvoices($cInvoicePartial);
		self::fillSettledBySales($cSalePartial);

		foreach($pieces as $key => ['payer' => $ePayer, 'cSubscription' => $cSubscription, 'cItem' => $cItem]) {

			$ePayer['owed'] = self::getOwedAmount($ePayer, $cItem);

			if($ePayer['owed'] > 0.0) {
				$owed[$key] = ['payer' => $ePayer, 'cSubscription' => $cSubscription];
			}

		}

		return $owed;

	}

	/**
	 * Ce que ces lignes d'une vente ou d'une facture à régler doivent encore : leur montant remise déduite
	 * quand rien n'est encaissé (`isDue()`), leur part du reste quand la pièce est réglée en partie
	 * (`SubscriptionPaymentLib::getOwedByItems()`).
	 */
	private static function getOwedAmount(\Element $ePayer, \Collection $cItem): float {

		$amounts = self::isDue($ePayer)
			? $cItem->getColumn('netPriceIncludingVat')
			: SubscriptionPaymentLib::getOwedByItems($ePayer, $cItem);

		return round(SubscriptionLib::getAmountSum(...array_values($amounts)), 2);

	}

	/**
	 * Ce que les lignes livrées de ces souscriptions doivent encore au producteur, pour celles qui se
	 * règlent à chaque distribution ou sur facture, dérogation comprise (`SubscriptionLib::getPaymentMode()`),
	 * et pour celles de la cagnotte dont la vente est facturée ou le sera (`getInvoicedSql()`) : la cagnotte ne
	 * les débite pas (`\payment\WalletLib::debitSale()`), et c'est la facture qui les demande (décision du
	 * 2026-12-22). Les échéances demandent seules la part de l'échéancier (`SubscriptionPaymentLib`), même sur
	 * une facture.
	 * L'onglet Règlements du producteur (`SubscriptionPaymentLib::getDueByProducer()`), le bilan d'un
	 * contrat archivé et le panneau de son archivage (`BalanceLib`) le lisent ici, pour dire la même somme ;
	 * le bilan et le panneau en retirent les distributions annulées (`BalanceLib::getOwedHeld()`).
	 *
	 * Rend les lignes livrées au plus tard aujourd'hui, indexées par identifiant, chacune avec :
	 * - `ePayer`, la pièce qui la règle : sa vente à la distribution, sa facture émise sur facture, et
	 *   une facture vide quand aucune facture émise ne la porte, un brouillon ne se réglant pas ;
	 * - `owed`, ce qu'elle doit encore : son montant quand rien n'est encaissé sur la pièce
	 *   (`PAYMENT_DUE`), sa part de ce qui en reste dû quand la pièce est réglée en partie
	 *   (`SubscriptionPaymentLib::getOwedByItems()`), et `NULL` quand la pièce n'est pas à régler
	 *   (`isOwed()`, un avoir compris), n'a pas encore à l'être, ou ne doit plus que la part d'autres lignes ;
	 * - `uninvoiced`, quand `ePayer` est vide, ce que la facture à venir lui demandera : son montant, et pour la
	 *   cagnotte ce que la vente n'a pas déjà reçu (`getWalletToInvoice()`).
	 *
	 * `$untilToday` à `FALSE` rend aussi les lignes livrées d'avance, datées d'un jour à venir : l'adhérent
	 * doit une facture dès son émission, même quand elle porte la vente du lendemain (`PaymentDueLib`). Le
	 * producteur et le bilan s'arrêtent à aujourd'hui, où ils comptent la suite dans ce qui reste à livrer.
	 */
	public static function getOwedBySubscriptions(\Collection $cSubscription, bool $untilToday = TRUE): \Collection {

		$cSubscriptionPayer = $cSubscription->find(fn(Subscription $eSubscription) => in_array(SubscriptionLib::getPaymentMode($eSubscription)[0], [Contract::SALE, Contract::INVOICE], TRUE));
		$cSubscriptionWallet = $cSubscription->find(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::WALLET);

		if($cSubscriptionPayer->empty() and $cSubscriptionWallet->empty()) {
			return new \Collection();
		}

		$invoicesIssued = [\selling\Invoice::CONFIRMED, \selling\Invoice::GENERATED];
		$invoicedSql = self::getInvoicedSql();

		$cItem = \selling\Item::model()
			->select([
				'id', 'subscription', 'netPriceIncludingVat', 'deliveredAt',
				'sale' => [
					'priceExcludingVat', 'priceIncludingVat', 'paymentStatus', 'paymentAmount', 'deliveredAt',
					// L'onglet Règlements ordonne les ventes dues par leur date de livraison : la lire ici coûte au
					// bilan et au panneau une requête en IN, une seule quelle que soit la taille du contrat.
					'shopDate' => ['deliveryDate'],
					// `paidAt` pour la pastille de paiement de la facture dans l'historique des règlements (`PaymentHistoryUi`).
					'invoice' => ['number', 'date', 'dueDate', 'status', 'priceExcludingVat', 'netPriceIncludingVat', 'paymentStatus', 'paymentAmount', 'paidAt']
				]
			])
			->or(
				// Une liste vide ne désigne aucune ligne (`whereBuild()`) : sa branche ne prend rien.
				fn() => $this->whereSubscription('IN', $cSubscriptionPayer),
				fn() => $this
					->whereSubscription('IN', $cSubscriptionWallet)
					->where($invoicedSql)
			)
			->whereIngredientOf(NULL)
			->whereStatus(\selling\Sale::DELIVERED)
			->whereDeliveredAt('<=', \Clock::date(), if: $untilToday)
			->getCollection(NULL, NULL, 'id');

		$cItemWallet = new \Collection();

		// Les lignes de chaque pièce réglée en partie, pour lui partager ce qui reste dû d'un seul tenant.
		$partial = [];
		$cInvoicePartial = new \Collection();
		$cSalePartial = new \Collection();

		foreach($cItem as $eItem) {

			$eInvoice = $eItem['sale']['invoice'];

			if(SubscriptionLib::getPaymentMode($cSubscription[$eItem['subscription']['id']])[0] === Contract::SALE) {
				$eItem['ePayer'] = $eItem['sale'];
			} else if($eInvoice->notEmpty() and in_array($eInvoice['status'], $invoicesIssued, TRUE)) {
				$eItem['ePayer'] = $eInvoice;
			} else {
				$eItem['ePayer'] = new \selling\Invoice();
			}

			$eItem['owed'] = NULL;

			if($eItem['ePayer']->empty()) {

				$eItem['uninvoiced'] = $eItem['netPriceIncludingVat'];

				if($cSubscriptionWallet->offsetExists($eItem['subscription']['id'])) {
					$cItemWallet[$eItem['id']] = $eItem;
				}

				continue;

			}

			if(self::isOwed($eItem['ePayer']) === FALSE) {
				continue;
			}

			if(in_array($eItem['ePayer']['paymentStatus'], self::PAYMENT_DUE, TRUE)) {
				$eItem['owed'] = $eItem['netPriceIncludingVat'];
			} else if($eItem['ePayer']['paymentStatus'] === $eItem['ePayer']::PARTIAL_PAID) {
				$payer = $eItem['ePayer']::class.'-'.$eItem['ePayer']['id'];
				$partial[$payer] ??= ['ePayer' => $eItem['ePayer'], 'cItem' => new \Collection()];
				$partial[$payer]['cItem'][$eItem['id']] = $eItem;
			}

		}

		foreach(self::getWalletToInvoice($cItemWallet) as $item => $amount) {
			$cItem[$item]['uninvoiced'] = $amount;
		}

		foreach($partial as ['ePayer' => $ePayer]) {

			if($ePayer instanceof \selling\Invoice) {
				$cInvoicePartial[$ePayer['id']] = $ePayer;
			} else {
				$cSalePartial[$ePayer['id']] = $ePayer;
			}

		}

		SubscriptionPaymentLib::fillSettledByInvoices($cInvoicePartial);
		self::fillSettledBySales($cSalePartial);

		foreach($partial as ['ePayer' => $ePayer, 'cItem' => $cItemPartial]) {

			$amounts = SubscriptionPaymentLib::getOwedByItems($ePayer, $cItemPartial);

			if(SubscriptionLib::getAmountSum(...array_values($amounts)) === 0.0) {
				continue;
			}

			foreach($amounts as $item => $owed) {
				$cItem[$item]['owed'] = $owed;
			}

		}

		return $cItem;

	}

	/**
	 * Les ventes de la prochaine distribution de ces souscriptions, réglées à chaque distribution
	 * (`eDistributionNext`, `SubscriptionDistributionLib::fillSubscriptionsNextDistribution()`), pas
	 * encore livrées, ni annulées ni expirées, et qui restent à régler (`isOwed()`) : ce que
	 * l'onglet Règlements replie sous la prochaine distribution. Une vente livrée aujourd'hui est déjà
	 * à régler (`getOwedBySubscriptions()`).
	 *
	 * Une ligne par vente, avec `eSale`, `cSubscription`, les souscriptions de ses lignes, et `amount`,
	 * ce que ces lignes doivent encore : leur montant remise déduite (`netPriceIncludingVat`) quand rien
	 * n'est encaissé, leur part du reste quand la vente est réglée en partie. Seules les lignes de ces
	 * souscriptions comptent : une vente réunit les contrats d'un même producteur à une date.
	 *
	 * @return list<array{eSale: \selling\Sale, cSubscription: \Collection, amount: float}>
	 */
	public static function getNextSalesBySubscriptions(\Collection $cSubscription): array {

		if($cSubscription->empty()) {
			return [];
		}

		$cItem = \selling\Item::model()
			->select([
				'id', 'subscription', 'shopDate', 'netPriceIncludingVat',
				'sale' => ['paymentStatus', 'paymentAmount', 'priceExcludingVat', 'priceIncludingVat']
			])
			->whereSubscription('IN', $cSubscription)
			->whereShopDate('IN', array_unique($cSubscription->makeArray(fn(Subscription $eSubscription) => $eSubscription['eDistributionNext']['shopDate']['id'])))
			->whereIngredientOf(NULL)
			->whereStatus('NOT IN', [\selling\Sale::DELIVERED, \selling\Sale::CANCELED, \selling\Sale::EXPIRED])
			->sort(['id' => SORT_ASC])
			->getCollection();

		$sales = [];

		foreach($cItem as $eItem) {

			$eSubscription = $cSubscription[$eItem['subscription']['id']];

			// La même date peut être la prochaine d'une souscription et une autre que la prochaine d'une seconde.
			if(
				$eItem['shopDate']->is($eSubscription['eDistributionNext']['shopDate']) === FALSE or
				self::isOwed($eItem['sale']) === FALSE
			) {
				continue;
			}

			$sale = $eItem['sale']['id'];

			$sales[$sale] ??= ['eSale' => $eItem['sale'], 'cSubscription' => new \Collection(), 'cItem' => new \Collection()];
			$sales[$sale]['cSubscription'][$eSubscription['id']] = $eSubscription;
			$sales[$sale]['cItem'][] = $eItem;

		}

		$cSalePartial = new \Collection();

		foreach($sales as $sale => ['eSale' => $eSale]) {

			if(self::isDue($eSale) === FALSE) {
				$cSalePartial[$sale] = $eSale;
			}

		}

		self::fillSettledBySales($cSalePartial);

		$next = array_map(fn(array $sale) => [
			'eSale' => $sale['eSale'],
			'cSubscription' => $sale['cSubscription'],
			'amount' => self::getOwedAmount($sale['eSale'], $sale['cItem'])
		], array_values($sales));

		// Une vente mêlée dont il ne reste que la part de la cagnotte n'a plus rien à demander ici
		return array_values(array_filter($next, fn(array $sale) => $sale['amount'] > 0.0));

	}

	/**
	 * Les factures émises entre ces deux jours (après `$dateAfter`, jusqu'à `$dateUntil` inclus) qui
	 * portent une vente livrée d'une de ces souscriptions sur facture ou par la cagnotte, qui ne débite plus
	 * une vente facturée (`$subscriptions`, une sous-requête, chacune lue avec `$propertiesSubscription`), et
	 * qui restent à régler, avec leur part de ce qui en reste dû (`owed`, sans celle de l'échéancier) : ce
	 * que la relance des impayés rattache à une distribution
	 * (`RemindLib::getUnpaidRecipients()`). `$dateAfter` à `NULL` n'a pas de borne basse. Même forme que
	 * `getUnpaidBySubscriptions()`.
	 *
	 * La date est celle de la facture (`Invoice::date`), que le producteur pose en l'émettant : une
	 * facture qu'il antidate avant la distribution déjà relancée n'est rappelée par aucune, et le
	 * bilan de la saison la montre.
	 *
	 * @return array<string, array{payer: \selling\Invoice, cSubscription: \Collection}> par facture
	 */
	public static function getUnpaidByInvoiceDate(\Sql $subscriptions, array $propertiesSubscription, ?string $dateAfter, string $dateUntil): array {

		$cItem = \selling\Item::model()
			->select([
				'id', 'subscription' => $propertiesSubscription, 'netPriceIncludingVat',
				'sale' => [
					'invoice' => ['number', 'priceExcludingVat', 'netPriceIncludingVat', 'status', 'paymentStatus', 'paymentAmount']
				]
			])
			->whereSubscription('IN', $subscriptions)
			->whereSale('IN', new \selling\SaleModel()
				->select('id')
				->whereInvoice('IN', new \selling\InvoiceModel()
					->select('id')
					->whereDate('>', $dateAfter, if: $dateAfter !== NULL)
					->whereDate('<=', $dateUntil)
					->whereStatus('IN', [\selling\Invoice::CONFIRMED, \selling\Invoice::GENERATED])
					->getSql('t'))
				->getSql())
			->whereIngredientOf(NULL)
			->whereStatus(\selling\Sale::DELIVERED)
			->getCollection();

		$unpaid = [];

		foreach($cItem as $eItem) {

			$eInvoice = $eItem['sale']['invoice'];

			$eSubscription = $eItem['subscription'];

			if(
				in_array(SubscriptionLib::getPaymentMode($eSubscription)[0], [Contract::INVOICE, Contract::WALLET], TRUE) === FALSE or
				self::isOwed($eInvoice) === FALSE
			) {
				continue;
			}

			$payer = $eInvoice::class.'-'.$eInvoice['id'];

			$unpaid[$payer] ??= ['payer' => $eInvoice, 'cSubscription' => new \Collection(), 'cItem' => new \Collection()];
			$unpaid[$payer]['cSubscription'][$eSubscription['id']] = $eSubscription;
			$unpaid[$payer]['cItem'][] = $eItem;

		}

		return self::fillOwed($unpaid);

	}

	/**
	 * Ce que demandera, à ces dates, la vente pas encore née de chacune de ces souscriptions réglées à
	 * chaque distribution, pour que l'adhérent lise dès la veille la somme du lendemain :
	 * `[distribution][souscription] => montant`. Chaque ligne se calcule comme celle de la vente, au
	 * dix-millième et remise de la fiche déduite (`\selling\ItemLib::recalculateNetPricing()`) ;
	 * l'appelant les additionne par fiche avant d'arrondir au centime, une vente réunissant les contrats
	 * d'un même producteur. Une date annulée ne fait naitre aucune vente : l'appelant ne la demande pas.
	 *
	 * @return array<int, array<int, float>>
	 */
	public static function getPlannedBySubscriptions(\Collection $cSubscription, \Collection $cDistribution): array {

		$cSubscriptionSale = $cSubscription->find(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::SALE);

		if(
			$cSubscriptionSale->empty() or
			$cDistribution->empty()
		) {
			return [];
		}

		$ccSubscriptionDistribution = SubscriptionDistributionLib::getMissingBySubscriptions($cSubscriptionSale, $cDistribution, [
			'number', 'unitPrice', 'paymentMode', 'invoicing',
			'contract' => ['paymentMode', 'invoicing'],
			'customerProducer' => ['discount'],
			'product' => ['discountable']
		]);

		$planned = [];

		foreach($ccSubscriptionDistribution as $distribution => $cSubscriptionDistribution) {

			foreach(self::aggregateCustomers($cSubscriptionDistribution) as $eCustomer) {

				foreach($eCustomer['cSubscription'] as $eSubscription) {

					$amount = $eSubscription['amount'];

					// Même règle que `\selling\Item::isInDiscountBase()`.
					if($eSubscription['product']['discountable'] and $eSubscription['unitPrice'] > 0.0) {
						$amount = round($amount * (100 - $eCustomer['discount']) / 100, 4);
					}

					$planned[$distribution][$eSubscription['id']] = SubscriptionLib::getAmountSum($planned[$distribution][$eSubscription['id']] ?? 0.0, $amount);

				}

			}

		}

		return $planned;

	}

	/**
	 * Ce que l'adhérent règle à la distribution de sa carte, posé sur les lignes de ses paniers
	 * (`amountDue`, `NULL` quand rien n'est dû) : pour les contrats réglés à chaque distribution, leur part
	 * du reste de la vente du jour, ou ce que demandera celle qui n'est pas encore née
	 * (`getPlannedBySubscriptions()`). Une vente réunit les contrats d'un même producteur : leur somme se
	 * dit une fois, sur la première des lignes qui la doivent. Une distribution passée ou annulée ne
	 * demande rien ce jour-là, et le second adhérent n'y lit rien : le titulaire règle.
	 *
	 * Le reste d'une vente est celui de `getDueBySubscriptions()`, que lit aussi le rappel de ce qui
	 * reste à régler : l'accueil et les deux e-mails annoncent la même somme.
	 */
	public static function fillHomeDue(Distribution $eDistribution): void {

		$eDistribution->expects(['id', 'status', 'shopDate' => ['deliveryDate'], 'cSubscriptionDistribution']);

		$cSubscriptionDistribution = $eDistribution['cSubscriptionDistribution'];

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {
			$eSubscriptionDistribution['amountDue'] = NULL;
		}

		if(
			$eDistribution['shopDate']['deliveryDate'] < \Clock::date() or
			$eDistribution['status'] === Distribution::CANCELED
		) {
			return;
		}

		$cSubscription = $cSubscriptionDistribution
			->getColumnCollection('subscription')
			->find(fn(Subscription $eSubscription) => $eSubscription['eCustomerHolder']->empty());

		$salesBySubscription = self::getDueBySubscriptions($cSubscription, $eDistribution['shopDate']);
		$plannedBySubscription = self::getPlannedBySubscriptions($cSubscription, new \Collection([$eDistribution['id'] => $eDistribution]))[$eDistribution['id']] ?? [];

		$amounts = [];

		foreach($cSubscription as $eSubscription) {

			$subscription = $eSubscription['id'];
			$customer = $eSubscription['customerProducer']['id'];

			if(array_key_exists($subscription, $salesBySubscription)) {
				$amounts[$customer]['sale-'.$salesBySubscription[$subscription]['id']] = $salesBySubscription[$subscription]['owed'];
			}

			if(array_key_exists($subscription, $plannedBySubscription)) {
				$amounts[$customer]['subscription-'.$subscription] = $plannedBySubscription[$subscription];
			}

		}

		foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

			$subscription = $eSubscriptionDistribution['subscription']['id'];
			$customer = $eSubscriptionDistribution['subscription']['customerProducer']['id'];

			if(
				array_key_exists($customer, $amounts) === FALSE or
				(array_key_exists($subscription, $salesBySubscription) === FALSE and array_key_exists($subscription, $plannedBySubscription) === FALSE)
			) {
				continue;
			}

			$amount = round(SubscriptionLib::getAmountSum(...array_values($amounts[$customer])), 2);

			$eSubscriptionDistribution['amountDue'] = ($amount > 0.0) ? $amount : NULL;

			unset($amounts[$customer]);

		}

	}

	/**
	 * Si la vente d'une distribution passée est réglée, posé sur les lignes de sa carte (`settled`) pour les contrats
	 * réglés à chaque distribution, que `fillHomeDue()` ne regarde plus. Le second adhérent n'y lit rien, comme de ce
	 * qui est dû. Une vente réglée en partie, un avoir et une vente qui ne sera pas payée ne se disent pas réglés.
	 */
	public static function fillHomeSettled(Distribution $eDistribution): void {

		$eDistribution->expects(['shopDate' => ['deliveryDate'], 'cSubscriptionDistribution']);

		$settled = [];

		if($eDistribution['shopDate']['deliveryDate'] < \Clock::date()) {

			$cSubscription = $eDistribution['cSubscriptionDistribution']
				->getColumnCollection('subscription')
				->find(fn(Subscription $eSubscription) => $eSubscription['eCustomerHolder']->empty());

			foreach(self::getItemsBySubscriptions($cSubscription, $eDistribution['shopDate']) as $eItem) {
				$subscription = $eItem['subscription']['id'];
				$settled[$subscription] = (($settled[$subscription] ?? TRUE) and $eItem['sale']['paymentStatus'] === \selling\Sale::PAID);
			}

		}

		foreach($eDistribution['cSubscriptionDistribution'] as $eSubscriptionDistribution) {
			$eSubscriptionDistribution['settled'] = $settled[$eSubscriptionDistribution['subscription']['id']] ?? FALSE;
		}

	}

	/**
	 * Ce que la feuille de distribution dit du règlement de chaque souscription réglée à chaque
	 * distribution : la vente du jour (`eSale`), les ventes des distributions passées restées à régler
	 * (`cSaleForgotten`, l'oubli qui revient tant qu'il n'est pas réglé), et celles que « Réglé »
	 * pointe en une fois (`cSalePayable`, pour `amountPayable`), et si la vente du jour est réglée
	 * (`salePaid`). Chaque vente lue porte son reste (`owed`), que l'oubli affiche et que « Réglé »
	 * additionne, si sa livraison est passée (`isLate`), et si elle est à régler (`isOwed`) : un avoir ne
	 * l'est jamais, donc une vente du jour qui en est un se dit réglée. Ses règlements payés (`cPaymentPaid`) nomment les moyens d'une vente
	 * réglée : un règlement en attente ou en échec n'a rien encaissé. Rien ne retient un oubli : c'est
	 * une vente non réglée, qui sort de la feuille quand elle est réglée.
	 *
	 * D'une vente qui mêle un contrat réglé par la cagnotte, la feuille ne connait que l'autre part
	 * (`amountOutside`, `fillSettledBySales()`) : son reste, son état et ses moyens sont ceux de cette
	 * part, la cagnotte se débitant d'elle-même (`debitWallet()`).
	 *
	 * Une vente expirée reste la vente du jour : la naissance des ventes ne passe qu'une fois sur une
	 * date (`saleCreatedAt`), donc aucune autre ne viendra, et la ligne sert encore le panier
	 * (`SubscriptionDistribution::getUnservedSql()` n'écarte que l'annulation). Elle attend que le
	 * producteur la confirme de nouveau (`acceptStatusConfirmed()`), ou que la fermeture de la date de
	 * boutique l'annule, en général. D'ici là elle ne revient pas en oubli, et « Encaisser » ne la
	 * pointe pas : une vente qui porte une souscription n'expire que si une tentative de paiement par
	 * carte est ouverte ou payée (`\shop\SaleLib::keepSubscriptionDue()`), qu'un second encaissement
	 * doublerait.
	 *
	 * Les oublis sont ceux de l'adhérent chez ce producteur, et non du seul rang : ils se lisent sur
	 * toutes les souscriptions de sa fiche réglées à la distribution, servies ce jour-là ou non, par la
	 * population de l'onglet Règlements (`SubscriptionLib::selectByProducer()`). La feuille que cet
	 * onglet désigne règle ainsi tout ce qu'il compte, un contrat fini avant cette date compris, et une
	 * vente réglée en partie pour son reste, comme l'onglet la compte : ce qui reste à régler est ce
	 * que `isOwed()` dit, et non le seul `PAYMENT_DUE`, qui ne voit pas un reste.
	 * Une ligne datée du jour n'est jamais un oubli : elle donne la vente du jour au rang de sa propre
	 * souscription, et rien aux autres.
	 *
	 * Les ventes se trouvent par leurs lignes, comme dans `fillHomeDue()`, et se lisent avec la
	 * sélection de `selling` : le pointage repart de ces ventes, et `acceptUpdatePayment()` lit leurs
	 * règlements. Une vente réunit les contrats d'un même producteur, donc deux souscriptions d'un même
	 * adhérent chez lui portent la même vente, et deux rangs d'une même fiche les mêmes oublis.
	 */
	public static function fillSheetSales(\Collection $cSubscription, Distribution $eDistribution, Producer $eProducer): void {

		$eDistribution->expects(['shopDate' => ['deliveryDate']]);
		$cSubscription->expects(['customerProducer']);

		foreach($cSubscription as $eSubscription) {
			$eSubscription['eSale'] = new \selling\Sale();
			$eSubscription['cSaleForgotten'] = new \Collection();
			$eSubscription['cSalePayable'] = new \Collection();
			$eSubscription['cSaleSent'] = new \Collection();
			$eSubscription['amountPayable'] = 0.0;
			$eSubscription['salePaid'] = FALSE;
		}

		if($cSubscription->empty()) {
			return;
		}

		$date = $eDistribution['shopDate']['deliveryDate'];

		$customers = array_unique($cSubscription->makeArray(fn(Subscription $eSubscription) => $eSubscription['customerProducer']['id']));

		$cSubscriptionCustomer = SubscriptionLib::selectByProducer($eProducer)
			->select(['id', 'customerProducer', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']])
			->whereCustomerProducer('IN', $customers)
			->getCollection(NULL, NULL, 'id')
			->find(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::SALE);

		// D'une date passée, seule une vente encore due sert ici : les ventes réglées s'ajoutent à chaque
		// livraison, et les relire toutes chargerait la feuille de l'historique entier de l'adhérent.
		$cItem = \selling\Item::model()
			->select(['subscription', 'sale', 'shopDate' => ['deliveryDate']])
			->join(\selling\Sale::model(), 'm1.sale = m2.id')
			->join(\shop\Date::model(), 'm1.shopDate = m3.id')
			->whereSubscription('IN', $cSubscriptionCustomer)
			->whereIngredientOf(NULL)
			->where('m1.status', '!=', \selling\Sale::CANCELED)
			->where('m3.deliveryDate', '<=', $date)
			->or(
				fn() => $this->where('m1.shopDate', $eDistribution['shopDate']),
				fn() => $this->where('m2.paymentStatus IS NULL'),
				fn() => $this->where('m2.paymentStatus', 'IN', array_values(array_filter(SaleLib::PAYMENT_OWED)))
			)
			->getCollection();

		if($cItem->empty()) {
			return;
		}

		$cSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId('IN', $cItem->getColumnCollection('sale')->getIds())
			->getCollection(NULL, NULL, 'id');

		self::fillOwedOutsideWallet($cSale);

		foreach($cSale as $eSale) {
			$eSale['cPaymentPaid'] = $eSale['cPayment']->find(fn(\payment\Payment $ePayment) => (
				$ePayment['status'] === \payment\Payment::PAID and
				($eSale['amountWallet'] === 0.0 or $ePayment['method']['fqn'] !== \payment\MethodLib::WALLET)
			));
			$eSale['isLate'] = ($eSale['shopDate']['deliveryDate'] < \Clock::date());
			$eSale['withYear'] = DistributionLib::isOutsideYear($eSale['shopDate']['deliveryDate'], \Clock::date());
		}

		// Les oublis de chaque fiche, que tous ses rangs reçoivent.
		$salesForgotten = array_fill_keys($customers, []);

		foreach($cItem as $eItem) {

			$eSale = $cSale[$eItem['sale']['id']];

			if($eItem['shopDate']->is($eDistribution['shopDate'])) {

				if($cSubscription->offsetExists($eItem['subscription']['id'])) {
					$cSubscription[$eItem['subscription']['id']]['eSale'] = $eSale;
				}

			} else if(
				$eSale['isOwed'] and
				$eSale['preparationStatus'] !== \selling\Sale::EXPIRED
			) {
				$customer = $cSubscriptionCustomer[$eItem['subscription']['id']]['customerProducer']['id'];
				$salesForgotten[$customer][$eSale['id']] = $eSale;
			}

		}

		foreach($cSubscription as $eSubscription) {

			$eSubscription['cSaleForgotten'] = new \Collection($salesForgotten[$eSubscription['customerProducer']['id']])->sort(['shopDate' => ['deliveryDate']]);

			$cSaleOwed = $eSubscription['eSale']->empty() ? new \Collection() : new \Collection([$eSubscription['eSale']['id'] => $eSubscription['eSale']]);

			foreach($eSubscription['cSaleForgotten'] as $saleId => $eSale) {
				$cSaleOwed[$saleId] = $eSale;
			}

			self::fillPayable($eSubscription, $cSaleOwed);

			// Une vente qui ne sera pas payée n'est plus à régler, mais rien n'y est encaissé : elle ne se dit pas réglée.
			$eSubscription['salePaid'] = (
				$eSubscription['eSale']->notEmpty() and
				$eSubscription['eSale']['isOwed'] === FALSE and
				$eSubscription['eSale']['paymentStatus'] !== \selling\Sale::NEVER_PAID
			);

		}

	}

	/**
	 * Ce que chaque vente de distribution doit hors de la cagnotte (`owed`, `isOwed`), et si un envoi l'attend au
	 * TPE (`isReaderSent`), lus ensemble pour toutes.
	 */
	public static function fillOwedOutsideWallet(\Collection $cSale): void {

		$salesSent = \payment\TerminalLib::getSalesSent($cSale);

		self::fillSettledBySales($cSale);

		foreach($cSale as $eSale) {
			$eSale['owed'] = self::getOwedOutsideWallet($eSale);
			$eSale['isOwed'] = self::isOwedOutsideWallet($eSale);
			$eSale['isReaderSent'] = in_array($eSale['id'], $salesSent, TRUE);
		}

	}

	/**
	 * Ce qu'« Encaisser » règle d'un geste (`cSalePayable`, `amountPayable`) parmi les ventes d'un payeur
	 * (`fillOwedOutsideWallet()`) : le rang d'une souscription sur la feuille de distribution, ou la fiche d'un
	 * adhérent dans l'onglet Règlements.
	 *
	 * Le geste compte toutes ces ventes : une seule qu'un envoi attend au TPE (`cSaleSent`) le ferme, et l'écran
	 * le dit à sa place, comme `payByPayer()` le refuse.
	 */
	public static function fillPayable(Subscription|\selling\Customer $e, \Collection $cSale): void {

		$e['cSalePayable'] = $cSale->find(fn(\selling\Sale $eSale) => (
			$eSale['isOwed'] and
			self::acceptPay($eSale)
		));

		$e['cSaleSent'] = $e['cSalePayable']->find(fn(\selling\Sale $eSale) => $eSale['isReaderSent']);
		$e['amountPayable'] = round($e['cSalePayable']->sum('owed'), 2);

	}

	/** « Encaisser » peut écrire un règlement sur cette vente, quoi qu'il en reste dû. */
	private static function acceptPay(\selling\Sale $eSale): bool {

		return (
			$eSale['preparationStatus'] !== \selling\Sale::EXPIRED and
			$eSale->acceptUpdatePayment()
		);

	}

	/**
	 * Les moyens d'« Encaisser » de chaque payeur (`cMethod`) : ceux que le producteur note à la main, bornés à ceux
	 * que les contrats de ses ventes à régler (`fillPayable()`) acceptent, par la même source que le panneau de
	 * règlement d'une vente (`getPaymentMethodsAcceptedBySales()`), en une requête pour tous. Les ventes d'un
	 * payeur se règlent d'un seul geste, donc il accepte l'union de leurs moyens, comme une vente accepte l'union
	 * de ceux de ses contrats, et une seule vente qui n'en borne aucun lui laisse tous ceux du producteur.
	 *
	 * Lus sans le client : le moyen « cagnotte » ne paie pas une vente réglée à la distribution. Ni l'effet de
	 * commerce, que l'AMAP n'accepte pas.
	 */
	public static function fillPayableMethods(Producer $eProducer, \Collection $c): void {

		if($c->empty()) {
			return;
		}

		$cMethod = \payment\MethodLib::getForManualPayment($eProducer['producer'], new \selling\Customer())
			->find(fn(\payment\Method $eMethod) => SubscriptionPaymentLib::isMethodAccepted($eMethod));

		$cSale = new \Collection();

		foreach($c as $e) {
			foreach($e['cSalePayable'] as $eSale) {
				$cSale[$eSale['id']] = $eSale;
			}
		}

		$methodsBySale = self::getPaymentMethodsAcceptedBySales($cSale);

		foreach($c as $e) {

			$methods = [];

			foreach($e['cSalePayable'] as $eSale) {

				if($methodsBySale[$eSale['id']] === NULL) {
					$methods = NULL;
					break;
				}

				$methods = array_merge($methods, $methodsBySale[$eSale['id']]);

			}

			$e['cMethod'] = ($methods === NULL)
				? $cMethod
				: $cMethod->find(fn(\payment\Method $eMethod) => in_array($eMethod['id'], $methods, TRUE));

		}

	}

	/**
	 * Les moyens de règlement qu'accepte une vente de distribution, ceux que ses contrats acceptent
	 * (`ContractLib::getPaymentMethods()`), ou NULL pour une vente qui n'en borne aucun.
	 *
	 * Un contrat accepte les moyens qu'il nomme et que la structure productrice encaisse encore, selon
	 * le mode de règlement effectif de la souscription, dérogation comprise : sous la cagnotte et sous
	 * l'échéancier, la carte n'en est un que si le producteur encaisse la recharge par carte.
	 *
	 * Une vente qui réunit deux contrats d'un même producteur accepte l'union de leurs moyens (G9-40,
	 * H3 arbitrée) : c'est le producteur qui saisit son propre règlement, et l'intersection
	 * peut ne rien laisser. Un contrat qui ne nomme aucun moyen n'en ajoute pas, et une vente dont aucun
	 * contrat n'en nomme garde tous ceux de la structure plutôt que de ne plus pouvoir se régler. Un
	 * contrat qui en nomme sans qu'aucun soit encore accepté ferme le panneau de la vente (`[]`), pour
	 * que ses lignes ne s'y règlent pas par les moyens d'un autre contrat. La feuille de distribution,
	 * qui règle d'un geste toutes les ventes d'un rang, réunit leurs moyens : une vente fermée s'y règle
	 * par ceux d'une autre vente du rang, et le rang ne se ferme que si toutes ses ventes à régler le
	 * sont.
	 */
	public static function getPaymentMethodsAccepted(\selling\Sale $eSale): ?array {
		return self::getPaymentMethodsAcceptedBySales(new \Collection([$eSale['id'] => $eSale]))[$eSale['id']];
	}

	/**
	 * `getPaymentMethodsAccepted()` pour plusieurs ventes à la fois, indexé par vente, leurs articles
	 * lus en une requête : la feuille de distribution la pose sur tous ses rangs. Les moyens d'un
	 * contrat se calculent une fois par mode effectif, et non par ligne : la carte sous la cagnotte
	 * interroge la connexion de la structure à son prestataire de paiement
	 * (`ContractLib::acceptWalletOnline()`).
	 */
	public static function getPaymentMethodsAcceptedBySales(\Collection $cSale): array {

		$methods = array_fill_keys($cSale->getIds(), NULL);

		if($cSale->empty()) {
			return $methods;
		}

		$cItem = \selling\Item::model()
			->select([
				'sale',
				'subscription' => [
					'paymentMode', 'invoicing',
					'contract' => ['paymentMethods', 'paymentMode', 'invoicing', 'producer' => ['producer']]
				]
			])
			->whereSale('IN', $cSale)
			->whereSubscription('!=', NULL)
			->getCollection();

		$closed = [];
		$methodsByContract = [];

		foreach($cItem as $eItem) {

			$sale = $eItem['sale']['id'];
			$eContract = $eItem['subscription']['contract'];

			if($eContract['paymentMethods'] === []) {
				continue;
			}

			[$paymentMode] = SubscriptionLib::getPaymentMode($eItem['subscription']);

			$key = $eContract['id'].'-'.$paymentMode;

			$methodsByContract[$key] ??= ContractLib::getPaymentMethods(new Contract($eContract->getArrayCopy())->merge(['paymentMode' => $paymentMode]))->getIds();

			if($methodsByContract[$key] === []) {
				$closed[$sale] = TRUE;
			}

			$methods[$sale] = array_merge($methods[$sale] ?? [], $methodsByContract[$key]);

		}

		foreach($methods as $sale => $methodsSale) {

			if(isset($closed[$sale])) {
				$methods[$sale] = [];
			} else if($methodsSale !== NULL) {
				$methods[$sale] = array_values(array_unique($methodsSale));
			}

		}

		return $methods;

	}

	/**
	 * « Encaisser » : tout ce que l'écran propose à un payeur (`fillPayable()`), réglé en une fois par le moyen
	 * posté, à la manière d'une cotisation (`page/membership.p.php`). Le moyen est l'un de ceux du producteur, et
	 * un moyen qui ne se pointe pas à la main est refusé, comme l'effet de commerce, qu'un adhérent ne règle
	 * jamais. Il est aussi l'un de ceux qu'acceptent les contrats des ventes réglées (`fillPayableMethods()`),
	 * comme dans le panneau de règlement d'une vente (`Payment::method.contract`).
	 *
	 * Le montant du geste compte toute vente du payeur : la régler sans celle que la carte peut encore payer
	 * ferait encaisser deux fois ce que l'adhérent a donné pour elle. Le geste se refuse donc en entier, sans rien
	 * écrire, et la vente se nomme par sa date, comme l'écran la montre.
	 *
	 * @return array{\Collection, \payment\Method} Les règlements écrits (`pay()`), et leur moyen.
	 */
	public static function payByPayer(Producer $eProducer, Subscription|\selling\Customer $e, array $input): array {

		$fw = new \FailWatch();

		if($e['cSalePayable']->empty()) {
			SubscriptionDistribution::fail('pay.empty');
		}

		$fw->validate();

		$ePayment = new \payment\Payment([
			'structure' => $eProducer['producer'],
			'customer' => new \selling\Customer(),
			'source' => \payment\Payment::SALE,
			'sale' => new \selling\Sale()
		]);

		$ePayment->build(['method'], $input);

		$fw->validate();

		$eMethod = $ePayment['method'];

		if(
			$eMethod->acceptManualUpdate() === FALSE or
			SubscriptionPaymentLib::isMethodAccepted($eMethod) === FALSE
		) {
			SubscriptionDistribution::fail('method.manual');
		} else if($e['cMethod']->offsetExists($eMethod['id']) === FALSE) {
			\payment\Payment::fail('method.contract');
		} else if($e['cSaleSent']->notEmpty()) {
			SubscriptionDistribution::fail('pay.readerCheckoutSent', ['cSale' => $e['cSaleSent']]);
		}

		$fw->validate();

		// Un envoi né entre cette lecture et le verrou de chaque vente la fait sauter par `pay()`, qui le dit.
		$cPayment = self::pay($e['cSalePayable'], $eMethod);

		$fw->validate();

		return [$cPayment, $eMethod];

	}

	/**
	 * Le règlement pointé par « Encaisser » : chaque vente réglée aujourd'hui par ce moyen, pour son reste
	 * dû. Le moyen est gardé par l'appelant, `payByPayer()`, qui refuse un moyen qui ne se pointe pas à la main.
	 *
	 * Une vente qui mêle un contrat réglé par la cagnotte n'est encaissée que du reste de l'autre part
	 * (`fillSettledBySales()`), toujours par le second chemin : la part de la cagnotte reste à débiter
	 * (`debitWallet()`), et la vente n'est donc pas soldée par ce geste.
	 *
	 * Deux chemins, selon ce que la vente a déjà reçu :
	 * - rien d'encaissé (`PAYMENT_DUE`) : `updateNotPaidMethod()` remplace le règlement « non payé »
	 *   qu'elle porte par celui du moyen choisi, puis `updatePaid()` le dit payé, comme pour une
	 *   cotisation (`MembershipLib::pay()`) ;
	 * - réglée en partie : `updateNotPaidMethod()` ne touche pas à une telle vente, et `updatePaid()` ne
	 *   paierait que son règlement « non payé », au moyen de celui-ci, ou rien sans lui. Elle reçoit donc
	 *   un règlement payé du moyen choisi pour son reste, par `addCollection()`, qui retire le « non
	 *   payé » et recalcule la vente, le chemin de `debitWallet()`.
	 *
	 * ⚠️ Le chemin et le reste se décident sur la vente relue sous le verrou que pose
	 * `checkNotSentByElement()`, jamais sur ce que la feuille a lu hors de cette transaction : un
	 * encaissement passé entre les deux, par la cagnotte ou un autre écran, réglerait sinon deux fois.
	 * Une vente qui n'est plus à régler (`isOwedOutsideWallet()`, `acceptPay()`), réglée, facturée,
	 * clôturée ou annulée entre-temps, n'est d'aucun des deux chemins : elle sort sans rien écrire, et le
	 * refus la nomme (`SubscriptionDistribution::pay.notOwed`), comme celui d'une vente qu'un envoi
	 * attend au TPE.
	 *
	 * Une transaction par vente, pour que ce verrou en soit la première lecture : les lectures simples
	 * qui suivent, celles du recalcul compris, voient alors tout ce qui a été commité avant lui. Dans
	 * une transaction commune, elles liraient l'instantané pris à la première vente de la boucle, et le
	 * statut recalculé d'une vente suivante ignorerait un règlement commité entre-temps.
	 *
	 * @return \Collection Les règlements écrits, que la feuille propose d'annuler tant qu'elle reste ouverte.
	 */
	public static function pay(\Collection $cSale, \payment\Method $eMethod): \Collection {

		$cSaleNotOwed = new \Collection();
		$cPayment = new \Collection();

		foreach($cSale as $eSale) {

			$cPaymentSale = \selling\Sale::model()->playTransaction(fn(): ?\Collection => self::paySale($eSale, $eMethod));

			if($cPaymentSale === NULL) {
				$cSaleNotOwed[$eSale['id']] = $eSale;
				continue;
			}

			foreach($cPaymentSale as $ePayment) {
				$cPayment[$ePayment['id']] = $ePayment;
			}

		}

		if($cSaleNotOwed->notEmpty()) {
			SubscriptionDistribution::fail('pay.notOwed', ['cSale' => $cSaleNotOwed]);
		}

		return $cPayment;

	}

	/**
	 * L'encaissement d'une vente (`pay()`), dans la transaction que `playTransaction()` rejoue sur un interblocage.
	 *
	 * Le verrou des règlements (`WalletLib::getDebitedBySales()`) tient aussi la place où s'écrivent ceux des ventes
	 * voisines : deux bénévoles qui encaissent au même instant peuvent s'interbloquer, et la base défait l'un des deux.
	 * Le rejeu relit tout sous ses verrous, et une vente réglée entre-temps en sort comme n'étant plus à régler.
	 *
	 * @return ?\Collection Les règlements écrits, aucun pour une vente qu'un envoi attend au TPE, ou `NULL` pour une
	 *   vente qui n'est plus à régler.
	 */
	private static function paySale(\selling\Sale $eSale, \payment\Method $eMethod): ?\Collection {

		if(\payment\TerminalLib::checkNotSentByElement($eSale) === FALSE) {
			return new \Collection();
		}

		// Lecture verrouillante, comme celle de `checkNotSentByElement()` : seule elle est sûre de voir le
		// dernier état commité si un appelant a déjà ouvert une transaction autour de celle-ci.
		$eSale->merge(
			\selling\Sale::model()
				->select('paymentStatus', 'paymentAmount', 'priceIncludingVat', 'priceExcludingVat', 'deliveredAt', 'preparationStatus', 'closed', 'invoice', 'secured')
				->whereId($eSale['id'])
				->getForUpdate()
		);

		self::fillSettledBySales(new \Collection([$eSale['id'] => $eSale]), TRUE);

		if(
			self::isOwedOutsideWallet($eSale) === FALSE or
			self::acceptPay($eSale) === FALSE
		) {
			return NULL;
		}

		if(
			$eSale['amountWallet'] === 0.0 and
			in_array($eSale['paymentStatus'], self::PAYMENT_DUE, TRUE)
		) {

			$getPaid = fn(): \Collection => \payment\PaymentTransactionLib::getAll($eSale, index: 'id')->find(fn(\payment\Payment $ePayment) => $ePayment['status'] === \payment\Payment::PAID);

			// Une vente à régler peut porter un débit de cagnotte et son retour, qui se compensent et ne sont pas de ce geste.
			$cPaymentBefore = $getPaid();

			\payment\PaymentTransactionLib::updateNotPaidMethod($eSale, $eMethod);
			\payment\PaymentTransactionLib::updatePaid($eSale);

			return $getPaid()->find(fn(\payment\Payment $ePayment) => $cPaymentBefore->offsetExists($ePayment['id']) === FALSE);

		}

		// Un avoir est écarté par `isOwed()`, et `recalculate()` ne pose `PARTIAL_PAID` sur une autre vente que sous son prix : le reste relu est positif.
		$cPaymentSale = new \Collection([
			new \payment\Payment([
				'method' => $eMethod,
				'amountIncludingVat' => self::getOwedOutsideWallet($eSale),
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date()
			])
		]);

		\payment\PaymentTransactionLib::addCollection($eSale, $cPaymentSale);

		return $cPaymentSale;

	}

	/**
	 * La clé qui annule un encaissement de la feuille (`cancelPay()`). Un règlement ne dit pas qui l'a noté :
	 * sans elle, l'annulation prendrait aussi celui que le producteur a noté le même jour depuis la vente. Elle
	 * nomme la personne connectée, la fiche du rang, le jour, les règlements écrits et leur somme en centimes,
	 * qu'une correction du montant changerait sans changer le règlement.
	 */
	public static function getPayKey(Subscription $eSubscription, \Collection $cPayment): string {
		return \main\CryptLib::sign(self::getPayPrefix($eSubscription).implode('-', $cPayment->getIds()).':'.self::getPayCents($cPayment), 'payment');
	}

	private static function getPayPrefix(Subscription $eSubscription): string {
		return 'amapSheetPay:'.\user\ConnectionLib::getOnline()['id'].':'.$eSubscription['customerProducer']['id'].':'.\Clock::date().':';
	}

	private static function getPayCents(\Collection $cPayment): int {
		return (int)round($cPayment->sum('amountIncludingVat') * 100);
	}

	/**
	 * Annule les règlements qu'un encaissement de la feuille a écrits, tous ou aucun, et leurs ventes redeviennent
	 * à régler. `PaymentLib::deleteUnderLock()` n'en supprime qu'un et ne relit de la vente que son terminal : une
	 * vente facturée ou clôturée depuis perdrait son règlement, et le refus du second laisserait le premier supprimé.
	 *
	 * @return \Collection Les règlements supprimés, vide sur un refus.
	 */
	public static function cancelPay(Producer $eProducer, Subscription $eSubscription, string $key): \Collection {

		$data = \main\CryptLib::verify($key, 'payment');
		$prefix = self::getPayPrefix($eSubscription);

		if($data === NULL or str_starts_with($data, $prefix) === FALSE) {
			SubscriptionDistribution::fail('payCancel.outdated');
			return new \Collection();
		}

		[$payments, $cents] = explode(':', substr($data, strlen($prefix)));
		$payments = array_map(fn(string $payment): int => (int)$payment, explode('-', $payments));

		// Hors transaction, où la base de la structure ne se migre pas (`MigrateLib::live()`) : la suppression y relit
		// le rapprochement et la facture électronique du règlement.
		\structure\StructureLib::connectDatabase(\structure\StructureLib::getById($eProducer['producer']['id']));

		$sales = \payment\Payment::model()
			->select('sale')
			->whereId('IN', $payments)
			->whereSource(\payment\Payment::SALE)
			->getCollection()
			->getColumnCollection('sale')
			->getIds();

		\payment\Payment::model()->beginTransaction();

			// Toutes les ventes se verrouillent avant d'être jugées, puis leurs règlements, dans l'ordre de `deleteUnderLock()`.
			$cSale = \selling\Sale::model()
				->select(\selling\SaleElement::getSelection())
				->select(['cPayment' => \payment\PaymentTransactionLib::delegateBySale()])
				->whereId('IN', $sales)
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection(index: 'id');

			$cPayment = \payment\Payment::model()
				->select(\payment\Payment::getSelection())
				->whereId('IN', $payments)
				->whereSource(\payment\Payment::SALE)
				->whereStatus(\payment\Payment::PAID)
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection(index: 'id');

			if(self::getPayCents($cPayment) !== (int)$cents) {
				\payment\Payment::model()->commit();
				SubscriptionDistribution::fail('payCancel.changed');
				return new \Collection();
			}

			$cSaleRefused = $cSale->find(fn(\selling\Sale $eSale) => (
				$eSale->acceptUpdatePayment() === FALSE or
				$eSale->acceptPaymentDelete() === FALSE or
				\payment\TerminalLib::isSentByElement($eSale) or
				$cPayment->contains(fn(\payment\Payment $ePayment) => (
					$ePayment['sale']->is($eSale) and
					($ePayment->acceptDelete() === FALSE or $ePayment->acceptUpdate() === FALSE)
				))
			));

			if($cSaleRefused->notEmpty()) {
				\payment\Payment::model()->commit();
				SubscriptionDistribution::fail('payCancel.refused', ['cSale' => $cSaleRefused]);
				return new \Collection();
			}

			foreach($cPayment as $ePayment) {
				\payment\PaymentLib::delete($ePayment);
			}

		\payment\Payment::model()->commit();

		return $cPayment;

	}

	/**
	 * Les ventes à proposer à la facturation pour ces souscriptions sur cette période : livrées entre
	 * les deux dates incluses, avec au moins une ligne de l'une d'elles et aucune ligne d'ailleurs.
	 *
	 * Une facture porte une vente entière, et une vente se fait par adhérent et par date : celle d'un
	 * adhérent engagé à deux contrats d'un même producteur porte les lignes des deux, comme la vente du
	 * jour d'accueil d'un report qui tombe dans la saison suivante, ou une vente qui porte une ligne sans
	 * souscription, commande de la boutique ou ligne ajoutée à la vente. La facture d'un contrat ne
	 * porte que les lignes de ce contrat (décidé le 2026-11-17) : une telle vente ne se propose pas
	 * ici, elle se facture depuis les ventes, et la fiche du contrat la compte à part
	 * (`countMixedForInvoice()`). Une ligne d'ailleurs est aussi celle d'un autre rythme du même
	 * contrat, qui se facture sur ses propres périodes.
	 *
	 * La date est celle de la vente et non de sa distribution : c'est elle que la facturation mensuelle
	 * lit, et une distribution déplacée la réécrit (`DistributionLib::updateShopDate()`). Un panier
	 * reporté après la fin du contrat est dans la vente de sa date d'accueil, qu'une période de son
	 * rythme contient (`ContractLib::getInvoicePeriods()`). Le reste des règles, livrée, non réglée,
	 * non facturée, est celui de `\selling\SaleLib::getForInvoiceBySales()`, qui ne les tient qu'à un
	 * endroit.
	 */
	public static function getIdsForInvoice(\structure\Structure $eStructure, \Collection $cSubscription, string $start, string $end): array {

		if($cSubscription->empty()) {
			return [];
		}

		return self::applyOnlyForInvoice(\selling\Sale::model(), $eStructure, $cSubscription, $start, $end)->getColumn('id');

	}

	/**
	 * Les périodes de ce contrat que le menu « Facturer » propose : celles dont l'écran de facturation a
	 * au moins une vente à facturer. Une période sans vente, toutes mêlées, déjà facturées ou réglées,
	 * n'ouvrirait qu'un écran vide (décidé le 2026-11-17). Les autres restent valables dans l'adresse de
	 * l'écran, qui relit `ContractLib::getInvoicePeriods()`.
	 *
	 * Chaque rythme se lit sur l'étendue de ses périodes, comme dans `countMixedForInvoice()`, puis ce
	 * qui reste à facturer par `\selling\SaleLib::getForInvoiceBySales()`, qui tient seul la règle, et
	 * chaque vente retenue garde la période qui contient sa date.
	 *
	 * @param array<string, \Collection> $invoiced les souscriptions facturées par rythme (`SubscriptionLib::getInvoicedByContract()`)
	 * @param array<string, array> $periods les périodes de `ContractLib::getInvoicePeriods()`
	 */
	public static function getInvoicePeriodsWithSales(\structure\Structure $eStructure, array $invoiced, array $periods): array {

		// Un rythme sans vente garde sa liste vide : ses périodes n'ont rien à facturer.
		$deliveredAtByInvoicing = array_fill_keys(array_column($periods, 'invoicing'), []);

		foreach($invoiced as $invoicing => $cSubscription) {

			$periodsInvoicing = array_filter($periods, fn(array $period) => $period['invoicing'] === $invoicing);

			if($periodsInvoicing === [] or $cSubscription->empty()) {
				continue;
			}

			$deliveredAtByInvoicing[$invoicing] = self::applyOnlyForInvoice(
				\selling\Sale::model()->select(['id', 'deliveredAt']),
				$eStructure,
				$cSubscription,
				min(array_column($periodsInvoicing, 'start')),
				max(array_column($periodsInvoicing, 'end'))
			)
				->getCollection()
				->getColumn('deliveredAt', 'id');

		}

		$salesToInvoice = self::getInvoiceableBySales($eStructure, array_merge(...array_map(array_keys(...), array_values($deliveredAtByInvoicing))));

		// Une vente se range dans les périodes de son propre rythme, jamais dans celles d'un autre rythme
		// dont les dates la contiendraient aussi.
		return array_filter($periods, function(array $period) use($deliveredAtByInvoicing, $salesToInvoice) {

			foreach(array_intersect_key($deliveredAtByInvoicing[$period['invoicing']], $salesToInvoice) as $deliveredAt) {

				if($deliveredAt >= $period['start'] and $deliveredAt <= $period['end']) {
					return TRUE;
				}

			}

			return FALSE;

		});

	}

	/**
	 * Celles de ces ventes que l'écran de facturation propose, en clé. La règle est celle de la
	 * facturation (`\selling\SaleLib::getForInvoiceBySales()`), qui la tient seule, et rend ses ventes par
	 * groupe de client, de mois et de régime de TVA.
	 *
	 * @param int[] $sales
	 * @return array<int, int> par identifiant de vente
	 */
	public static function getInvoiceableBySales(\structure\Structure $eStructure, array $sales): array {

		$salesToInvoice = [];

		foreach(\selling\SaleLib::getForInvoiceBySales($eStructure, $sales) as $eSaleGroup) {
			$salesToInvoice = array_merge($salesToInvoice, array_map(intval(...), explode(',', $eSaleGroup['list'])));
		}

		return array_flip($salesToInvoice);

	}

	/**
	 * Les ventes de ces souscriptions sur cette période que `getIdsForInvoice()` écarte parce qu'elles
	 * portent aussi une ligne d'ailleurs : les mêmes bornes, l'existence inverse.
	 */
	public static function getIdsMixedForInvoice(\structure\Structure $eStructure, \Collection $cSubscription, string $start, string $end): array {

		if($cSubscription->empty()) {
			return [];
		}

		return self::applyForInvoice(\selling\Sale::model(), $eStructure, $cSubscription, $start, $end)
			->where(self::selectItemsOutside($cSubscription)->existsSql())
			->getColumn('id');

	}

	/**
	 * Le nombre de ventes que les périodes de ce contrat écartent de sa facturation et qui restent à
	 * facturer depuis les ventes, que le menu « Facturer » de la fiche nomme à part.
	 *
	 * Chaque rythme se lit de la première borne de ses périodes à la dernière, en une requête : cette
	 * étendue vaut la réunion de ses périodes. Avant la fin du contrat, elles se suivent ; après elle,
	 * une ligne de ces souscriptions n'existe que sur la date d'accueil d'un report, et chacune ouvre la
	 * période qui la contient (`ContractLib::getInvoicePeriods()`).
	 *
	 * Ce qui reste à facturer se lit par `\selling\SaleLib::getForInvoiceBySales()`, qui tient seul la
	 * règle. Il rend des groupes par client, par mois et par régime de TVA : c'est leur `number` qui
	 * compte les ventes.
	 *
	 * @param array<string, \Collection> $invoiced les souscriptions facturées par rythme (`SubscriptionLib::getInvoicedByContract()`)
	 * @param array<string, array> $periods les périodes de `ContractLib::getInvoicePeriods()`
	 */
	public static function countMixedForInvoice(\structure\Structure $eStructure, array $invoiced, array $periods): int {

		$sales = [];

		foreach($invoiced as $invoicing => $cSubscription) {

			$periodsInvoicing = array_filter($periods, fn(array $period) => $period['invoicing'] === $invoicing);

			if($periodsInvoicing === []) {
				continue;
			}

			$sales = array_merge($sales, self::getIdsMixedForInvoice(
				$eStructure,
				$cSubscription,
				min(array_column($periodsInvoicing, 'start')),
				max(array_column($periodsInvoicing, 'end'))
			));

		}

		return \selling\SaleLib::getForInvoiceBySales($eStructure, array_values(array_unique($sales)))->sum('number');

	}

	/** Les ventes de cette structure livrées sur cette période qui portent au moins une ligne de ces souscriptions. */
	private static function applyForInvoice(\selling\SaleModel $mSale, \structure\Structure $eStructure, \Collection $cSubscription, string $start, string $end): \selling\SaleModel {

		return $mSale
			->whereStructure($eStructure)
			->whereDeliveredAt('BETWEEN', new \Sql($mSale->format($start).' AND '.$mSale->format($end)))
			->whereId('IN', new \selling\ItemModel()->select(['sale'])->whereSubscription('IN', $cSubscription)->getSql());

	}

	/** Les ventes de `applyForInvoice()` qui ne portent aucune ligne d'ailleurs, celles que l'écran du contrat propose. */
	private static function applyOnlyForInvoice(\selling\SaleModel $mSale, \structure\Structure $eStructure, \Collection $cSubscription, string $start, string $end): \selling\SaleModel {

		return self::applyForInvoice($mSale, $eStructure, $cSubscription, $start, $end)
			->where('NOT '.self::selectItemsOutside($cSubscription)->existsSql());

	}

	/**
	 * Les lignes de la vente de la requête extérieure qui ne sont d'aucune de ces souscriptions : sans
	 * souscription (commande de la boutique ou ligne ajoutée à la vente), ou d'une autre souscription.
	 * Seules les lignes mères comptent, les ingrédients d'une composition portant la souscription de
	 * leur mère.
	 */
	private static function selectItemsOutside(\Collection $cSubscription): \selling\ItemModel {

		return new \selling\ItemModel()
			->whereSale(new \Sql('m1.id'))
			->whereIngredientOf(NULL)
			->or(
				fn() => $this->whereSubscription(NULL),
				fn() => $this->whereSubscription('NOT IN', $cSubscription)
			);

	}

	/**
	 * Si la vente d'une ligne se règle sur facture, à poser sur une requête de `\selling\Item` : une facture la
	 * porte, émise ou en brouillon (l'annuler l'en détache), ou elle réunit une souscription sur facture, et attend la sienne. La
	 * cagnotte ne débite alors aucune de ses lignes (`getSalesSettledByWallet()`).
	 */
	private static function getInvoicedSql(): \Sql {

		$mSale = new \selling\SaleModel()
			->where('s1.id', new \Sql('m1.sale'))
			->where('s1.invoice', '!=', NULL);

		$mItem = new \selling\ItemModel()
			->join(new SubscriptionModel(), 'i1.subscription = i2.id')
			->join(new ContractModel(), 'i2.contract = i3.id')
			->where('i1.sale', new \Sql('m1.sale'))
			->where('i1.ingredientOf', NULL)
			->where('COALESCE(i2.paymentMode, i3.paymentMode) = '.Contract::model()->format(Contract::INVOICE));

		return new \Sql('('.$mSale->existsSql().' OR '.$mItem->existsSql('i').')');

	}

	/**
	 * Les souscriptions de ce rattachement réglées par un de ces modes, par leur contrat ou par une
	 * dérogation (`SubscriptionLib::getPaymentMode()`). Les brouillons n'en sont pas, comme dans
	 * `SubscriptionLib::getInvoicedByContract()` : une souscription résiliée ou arrivée au terme
	 * garde ses ventes livrées, et elles restent à facturer.
	 */
	private static function getSubscriptionsByModes(Producer $eProducer, array $paymentModes, array $properties): \Collection {

		$eProducer->expects(['id']);

		$cContract = Contract::model()
			->select(['id', 'name', 'paymentMode', 'invoicing'])
			->whereProducer($eProducer)
			->whereStatus('!=', Contract::DRAFT)
			->getCollection(NULL, NULL, 'id');

		if($cContract->empty()) {
			return new \Collection();
		}

		$cSubscription = Subscription::model()
			->select(array_merge(['id', 'contract', 'status', 'paymentMode', 'invoicing'], $properties))
			->whereContract('IN', $cContract)
			->whereStatus('!=', Subscription::DRAFT)
			->getCollection(NULL, NULL, 'id');

		foreach($cSubscription as $eSubscription) {
			$eSubscription['contract'] = $cContract[$eSubscription['contract']['id']];
			$eSubscription['contract']['producer'] = $eProducer;
		}

		return $cSubscription->find(fn(Subscription $eSubscription) => in_array(SubscriptionLib::getPaymentMode($eSubscription)[0], $paymentModes, TRUE));

	}

	/**
	 * Si ce rattachement a une souscription réglée sur facture, au sens de
	 * `getSubscriptionsByModes()`, dont la condition se lit ici en SQL : la souscription porte le
	 * mode facture, ou n'en porte aucun et suit celui de son contrat (`SubscriptionLib::getPaymentMode()`).
	 * Son existence fait paraître l'onglet Règlements, au même titre qu'un contrat réglé par la
	 * cagnotte (`WalletLib::fillByProducer()`).
	 *
	 * La barre d'onglets le demande sur chaque écran de l'AMAP côté producteur, d'où la seule
	 * question d'existence.
	 */
	public static function hasSubscriptionsInvoiced(Producer $eProducer): bool {

		$eProducer->expects(['id']);

		$invoice = Subscription::model()->format(Contract::INVOICE);

		return Subscription::model()
			->join(Contract::model(), 'm1.contract = m2.id AND m2.producer = '.$eProducer['id'].' AND m2.status != '.Contract::model()->format(Contract::DRAFT))
			->where('m1.status', '!=', Subscription::DRAFT)
			->where('(m1.paymentMode = '.$invoice.' OR (m1.paymentMode IS NULL AND m2.paymentMode = '.$invoice.'))')
			->exists();

	}

	/**
	 * Les livraisons sur facture de ce rattachement, une ligne par mois, par souscription et par
	 * facture, rangées par mois puis par nom : ce que le tableau « Sur facture » de l'onglet
	 * Règlements range (`SubscriptionPaymentLib::getModesByProducer()`).
	 *
	 * Une ligne porte le rythme de facturation de la souscription (`invoicing`), le nombre de paniers
	 * livrés dans le mois, qui est celui des ventes, leur montant, qui est celui des lignes de la
	 * souscription et non de la vente entière, une vente pouvant mêler deux contrats, et la facture,
	 * vide tant que les ventes ne sont pas facturées. Le montant est celui que la facture porte, toutes
	 * taxes comprises et remise déduite (`netPriceIncludingVat`) : le prix d'une ligne ne compte pas
	 * la remise de l'adhérent, et suit le mode de taxe de la vente. Sur une facture émise et réglée en
	 * partie, il est la part de ces livraisons dans ce qui reste dû.
	 *
	 * Une souscription réglée par la cagnotte y a sa ligne tant qu'une facture demande ou demandera sa
	 * livraison, que la cagnotte ne débite pas (`getInvoicedSql()`) : les lignes d'une facture font ainsi
	 * la somme que l'adhérent lit (`getOwedBySubscriptions()`), et cette somme se lit à facturer avant
	 * son émission (décision du 2026-12-24). Sa facture réglée se suit dans l'historique des règlements.
	 *
	 * Le mois est celui de la livraison, que la facturation mensuelle lit aussi
	 * (`getIdsForInvoice()`).
	 */
	public static function getInvoicedByProducer(Producer $eProducer): array {

		$cSubscription = self::getSubscriptionsByModes($eProducer, [Contract::INVOICE, Contract::WALLET], [
			'customerProducer' => ['name']
		]);

		if($cSubscription->empty()) {
			return [];
		}

		$cSubscriptionInvoice = $cSubscription->find(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::INVOICE);
		$cSubscriptionWallet = $cSubscription->find(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::WALLET);
		$invoicedSql = self::getInvoicedSql();

		$cItem = \selling\Item::model()
			->select([
				'id', 'subscription', 'netPriceIncludingVat', 'deliveredAt',
				'sale' => [
					// `dueDate` range la facture en retard, `invoicing` et `profile` disent si elle se marque payée
					// (`\selling\Invoice::acceptPayPayment()`), `paymentAmount` et `netPriceIncludingVat` chiffrent
					// son trop-perçu (`\selling\Invoice::getOverpaid()`) et son reste, `priceExcludingVat` dit une
					// facture d'avoir, qui n'est pas à régler (`isOwed()`). Les trois champs de la vente disent ce
					// qu'elle a déjà reçu (`getWalletToInvoice()`).
					'priceIncludingVat', 'paymentStatus', 'paymentAmount',
					'invoice' => ['number', 'status', 'paymentStatus', 'paymentAmount', 'priceExcludingVat', 'netPriceIncludingVat', 'paidAt', 'date', 'dueDate', 'invoicing', 'profile']
				]
			])
			->or(
				// Une liste vide ne désigne aucune ligne (`whereBuild()`) : sa branche ne prend rien.
				fn() => $this->whereSubscription('IN', $cSubscriptionInvoice),
				fn() => $this
					->whereSubscription('IN', $cSubscriptionWallet)
					->where($invoicedSql)
			)
			->whereIngredientOf(NULL)
			->whereStatus(\selling\Sale::DELIVERED)
			->sort(['deliveredAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		// Le reste d'une facture se partage d'un seul tenant entre toutes ses lignes, qui peuvent être de
		// plusieurs contrats : partagé rang par rang, il ne retomberait pas au centime.
		$partial = [];
		$cItemToInvoice = new \Collection();

		foreach($cItem as $eItem) {

			$eInvoice = $eItem['sale']['invoice'];

			if($eInvoice->empty() or in_array($eInvoice['status'], [\selling\Invoice::CONFIRMED, \selling\Invoice::GENERATED], TRUE) === FALSE) {

				if($cSubscriptionWallet->offsetExists($eItem['subscription']['id'])) {
					$cItemToInvoice[] = $eItem;
				}

			} else if($eInvoice['paymentStatus'] === \selling\Invoice::PARTIAL_PAID and self::isOwed($eInvoice)) {
				$partial[$eInvoice['id']] ??= ['eInvoice' => $eInvoice, 'cItem' => new \Collection()];
				$partial[$eInvoice['id']]['cItem'][] = $eItem;
			}

		}

		$amounts = array_replace($cItem->getColumn('netPriceIncludingVat', 'id'), self::getWalletToInvoice($cItemToInvoice));

		SubscriptionPaymentLib::fillSettledByInvoices(new \Collection(array_map(fn(array $partialInvoice) => $partialInvoice['eInvoice'], $partial)));

		foreach($partial as ['eInvoice' => $eInvoice, 'cItem' => $cItemPartial]) {
			$amounts = array_replace($amounts, SubscriptionPaymentLib::getOwedByItems($eInvoice, $cItemPartial));
		}

		$rows = [];
		$salesCounted = [];

		foreach($cItem as $eItem) {

			$eSubscription = $cSubscription[$eItem['subscription']['id']];
			$eInvoice = $eItem['sale']['invoice'];

			if(
				$cSubscriptionWallet->offsetExists($eSubscription['id']) and
				(
					$amounts[$eItem['id']] === 0.0 or
					($eInvoice->notEmpty() and $eInvoice['status'] !== \selling\Invoice::DRAFT and self::isOwed($eInvoice) === FALSE)
				)
			) {
				continue;
			}

			$month = substr($eItem['deliveredAt'], 0, 7);

			$key = $month.'-'.$eSubscription['id'].'-'.($eInvoice->empty() ? 0 : $eInvoice['id']);

			if(array_key_exists($key, $rows) === FALSE) {

				$rows[$key] = [
					'month' => $month,
					'eSubscription' => $eSubscription,
					'invoicing' => SubscriptionLib::getPaymentMode($eSubscription)[1],
					'baskets' => 0,
					'amount' => 0.0,
					'eInvoice' => $eInvoice
				];

				$salesCounted[$key] = [];

			}

			// Une vente porte une ligne par produit de la souscription : elle ne compte qu'un panier.
			if(in_array($eItem['sale']['id'], $salesCounted[$key], TRUE) === FALSE) {
				$salesCounted[$key][] = $eItem['sale']['id'];
				$rows[$key]['baskets']++;
			}

			$rows[$key]['amount'] = SubscriptionLib::getAmountSum($rows[$key]['amount'], $amounts[$eItem['id']]);

		}

		usort($rows, fn(array $row1, array $row2) => [$row1['month'], $row1['eSubscription']['customerProducer']->getName()] <=> [$row2['month'], $row2['eSubscription']['customerProducer']->getName()]);

		return $rows;

	}

	/**
	 * Les lignes mères d'une souscription qui ne sont ni annulées ni expirées, la vente chargée avec
	 * la sélection de `selling` : elle repart dans `recalculate()`, dans `SaleLib::update()` une fois
	 * vidée, et dans les `accept*` de `getBlocking()`.
	 */
	private static function selectSubscriptionItems(\Collection $cSubscription): \selling\ItemModel {

		$select = \selling\Item::getSelection();
		$select['sale'] = \selling\Sale::getSelection();

		return \selling\Item::model()
			->select($select)
			->whereSubscription('IN', $cSubscription)
			->whereIngredientOf(NULL)
			->whereStatus('NOT IN', [\selling\Sale::CANCELED, \selling\Sale::EXPIRED])
			->sort('id');

	}

	/**
	 * Les ventes d'une souscription et leurs lignes, comme `groupSubscriptionItems()` les range, relues
	 * sous le verrou des ventes : la facture et le règlement s'y posent sous le même verrou
	 * (`\selling\InvoiceLib::acceptCreateLocked()`, `\payment\PaymentTransactionLib`), et
	 * `getBlocking()` les juge alors sur ce qu'ils ont validé, pas sur l'instantané de la transaction.
	 *
	 * Les ventes se verrouillent avant leurs lignes, dans l'ordre de ces gestes. Les lignes se relisent
	 * ensuite en `for-update`, qui rend la dernière version validée : une vente née depuis la première
	 * lecture (`createByDistribution()`) y entre, et se verrouille à son tour.
	 *
	 * @param \Closure $select Le modèle des lignes à lire, neuf à chaque appel (`selectSubscriptionItems()`).
	 */
	private static function getSubscriptionSalesForUpdate(\Closure $select): \Collection {

		$lock = fn(array $saleIds) => \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId('IN', $saleIds)
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection(NULL, NULL, 'id');

		$saleIds = $select()->getCollection()->getColumnCollection('sale')->getIds();

		$cSaleLocked = ($saleIds === []) ? new \Collection() : $lock($saleIds);

		$cItem = $select()
			->option('for-update')
			->getCollection();

		$saleIdsNew = array_values(array_diff($cItem->getColumnCollection('sale')->getIds(), $cSaleLocked->getIds()));

		if($saleIdsNew !== []) {
			$cSaleLocked->appendCollection($lock($saleIdsNew));
		}

		foreach($cItem as $eItem) {
			$eItem['sale'] = $cSaleLocked[$eItem['sale']['id']];
		}

		return self::groupSubscriptionItems($cItem);

	}

	/** Les lignes rangées sous leur vente, en `cItemSubscription`, la vente indexée par son identifiant. */
	private static function groupSubscriptionItems(\Collection $cItem): \Collection {

		$cSale = new \Collection();

		foreach($cItem as $eItem) {

			$saleId = $eItem['sale']['id'];

			if($cSale->offsetExists($saleId) === FALSE) {
				$cSale[$saleId] = $eItem['sale'];
				$cSale[$saleId]['cItemSubscription'] = new \Collection();
			}

			$cSale[$saleId]['cItemSubscription'][$eItem['id']] = $eItem;

		}

		return $cSale;

	}

	/**
	 * R10, l'écriture : les lignes de `cItemSubscription` sortent par
	 * `\selling\ItemLib::deleteCollection()`, qui recalcule la vente une fois et rend le disponible
	 * des offres, et une vente restée sans ligne est annulée, jamais supprimée (R2). Rend celles qui le sont.
	 */
	public static function deleteSubscriptionItems(\Collection $cSale): \Collection {

		$cSaleCanceled = new \Collection();

		foreach($cSale as $eSale) {

			\selling\ItemLib::deleteCollection($eSale, $eSale['cItemSubscription']);

			// `recalculate()` pose sur l'élément le compte des lignes qu'il vient de relire en base.
			if($eSale['items'] === 0) {
				\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::CANCELED);
				$cSaleCanceled[$eSale['id']] = $eSale;
			}

		}

		return $cSaleCanceled;

	}

	/**
	 * G3 : ce qu'une absence, ou son annulation, change à la ligne de vente d'une date, préparé avant
	 * la transaction : un refus de `build()` lève la `FailAction` avant la moindre écriture, et un
	 * `return` posé dans une transaction ouverte laisserait le compteur à 1 sans jamais envoyer le COMMIT.
	 *
	 * La ligne porte une seule quantité pour la souscription sur la date, la sienne et les reports
	 * qu'elle reçoit (R-29), donc l'absence se retire et le report s'ajoute **sur cette quantité**, et
	 * non en supprimant ou en écrivant une ligne. Une ligne qui tombe à zéro sort de la vente, et
	 * reste alors dans `cItemSubscription`, que `updateSubscriptionItems()` passe à
	 * `deleteSubscriptionItems()` ; les autres passent en `cItemSubscriptionUpdate`.
	 */
	public static function prepareSubscriptionNumber(\Collection $cSale, float $number): void {

		$fw = new \FailWatch();

		foreach($cSale as $eSale) {

			$cItemDelete = new \Collection();
			$cItemUpdate = new \Collection();

			foreach($eSale['cItemSubscription'] as $itemId => $eItem) {

				$numberNew = round($eItem['number'] + $number, 2);

				if($numberNew > 0.0) {
					$eItem->build(['number'], ['number' => $numberNew]);
					$cItemUpdate[$itemId] = $eItem;
				} else {
					$cItemDelete[$itemId] = $eItem;
				}

			}

			$eSale['cItemSubscription'] = $cItemDelete;
			$eSale['cItemSubscriptionUpdate'] = $cItemUpdate;

		}

		$fw->validate();

	}

	/**
	 * L'écriture de `prepareSubscriptionNumber()`, dans la transaction de l'appelant.
	 *
	 * `ItemLib::update()` sur `number` repasse par `preparePricing()`, qui ajoute `price` et fait
	 * recalculer la vente. Rend les ventes restées sans ligne, que `deleteSubscriptionItems()` annule.
	 */
	public static function updateSubscriptionItems(\Collection $cSale): \Collection {

		foreach($cSale as $eSale) {

			foreach($eSale['cItemSubscriptionUpdate'] as $eItem) {
				\selling\ItemLib::update($eItem, ['number']);
			}

		}

		return self::deleteSubscriptionItems($cSale->find(fn(\selling\Sale $eSale) => $eSale['cItemSubscription']->notEmpty()));

	}

	/**
	 * Un changement de formule (`SubscriptionLib::update()`) refait les lignes des ventes que la
	 * souscription a déjà engendrées sur la formule choisie, sans quoi elles garderaient l'ancienne
	 * formule à l'ancien prix, que la souscription ne porte plus. Une vente qui ne se retouche plus
	 * (`getBlocking()`) refuse le changement en se nommant, comme l'absence et la résiliation.
	 *
	 * Appelée dans la transaction de l'appelant, sous le verrou de la souscription, avant toute
	 * écriture : le refus clôt la transaction par un `commit()` qui ne fait que rendre le verrou,
	 * comme `\selling\SaleLib::delete()`. Un `rollBack()` remettrait à zéro toute la pile de
	 * transactions (`framework/core/Module.php`), celle d'un appelant comprise.
	 *
	 * La ligne d'une date réunit sur une seule quantité le panier de la date et ceux qu'un report y
	 * amène (R-29). Chacun de ces paniers qui suit la quantité de la souscription, `number` vide sur
	 * sa ligne d'engagement, passe de l'ancienne quantité à la nouvelle, et c'est cet écart qui
	 * s'ajoute à la quantité de la ligne : un panier à la quantité ajustée la garde, comme à la
	 * création (`aggregateCustomers()`). Le prix est celui de la création, le prix payé d'une date
	 * (`SubscriptionPaymentLib::getUnitPricePaid()`).
	 *
	 * La ligne se refait au lieu de se modifier : le nom, l'unité, la TVA et la composition viennent
	 * du produit, et seule la création les pose (`\selling\ItemLib::prepareCreate()`). La vente
	 * reste, avec son numéro.
	 *
	 * `$eSubscriptionBefore` est la souscription en base avant le geste : une formule reposée à
	 * l'identique ne touche à aucune vente.
	 */
	public static function prepareSubscriptionFormula(Subscription $e, Subscription $eSubscriptionBefore): \Collection {

		$e->expects([
			'id', 'product', 'unitPrice', 'number', 'paymentMode', 'invoicing',
			'contract' => ['paymentMode', 'invoicing', 'producer' => ['producer']]
		]);
		$eSubscriptionBefore->expects(['product', 'unitPrice', 'number']);

		if(
			$e['product']->is($eSubscriptionBefore['product']) and
			$e['unitPrice'] === $eSubscriptionBefore['unitPrice'] and
			$e['number'] === $eSubscriptionBefore['number']
		) {
			return new \Collection();
		}

		$cSale = self::getSubscriptionSalesForUpdate(fn() => self::selectSubscriptionItems(new \Collection([$e])));

		if($cSale->empty()) {
			return $cSale;
		}

		// Le produit est celui du producteur, pas de l'AMAP connectée : l'espèce se lit dans sa base
		$eProduct = \product\ProductLib::getById($e['product']['id'], \product\Product::getSelectionWithoutPlant());
		\product\ProductLib::fillPlants(new \Collection([$eProduct]), \product\Product::PLANT_SELECTION);

		$fw = new \FailWatch();

		$cSaleBlocking = self::getBlocking($cSale);

		if($cSaleBlocking->notEmpty()) {
			Subscription::fail('product.sales', ['cSale' => $cSaleBlocking]);
		}

		// Les lignes refaites prennent le taux du produit, et ce produit n'en a plus
		if($eProduct->acceptVatRate() === FALSE) {
			Subscription::fail('product.vat', ['eStructureProducer' => $e['contract']['producer']['producer']]);
		}

		$fw->validate(onKo: fn(\FailWatch $fw) => Subscription::model()->commit());

		$baskets = [];

		foreach(SubscriptionDistributionLib::getBySubscription($e) as $eSubscriptionDistribution) {

			$eDistributionServed = $eSubscriptionDistribution->getDistributionServed();

			if($eDistributionServed->empty() or $eSubscriptionDistribution['number'] !== NULL) {
				continue;
			}

			$shopDateId = $eDistributionServed['shopDate']['id'];

			if(array_key_exists($shopDateId, $baskets) === FALSE) {
				$baskets[$shopDateId] = 0;
			}

			$baskets[$shopDateId]++;

		}

		$eStructure = $e['contract']['producer']['producer'];
		$unitPrice = SubscriptionPaymentLib::getUnitPricePaid(SubscriptionLib::getPaymentMode($e)[0], $e['unitPrice'], $e['number']);

		foreach($cSale as $eSale) {

			$shopDateId = $eSale['shopDate']['id'];
			$basketsSale = array_key_exists($shopDateId, $baskets) ? $baskets[$shopDateId] : 0;

			$number = round($eSale['cItemSubscription']->sum('number') + $basketsSale * ($e['number'] - $eSubscriptionBefore['number']), 2);

			$eSale['cItemCreate'] = new \Collection();

			if($number > 0.0) {
				$eSale['cItemCreate'][] = self::buildItem($eStructure, $eSale, $eSale['customer'], $e, $eProduct, $unitPrice, $number);
			}

		}

		return $cSale;

	}

	/**
	 * L'écriture de `prepareSubscriptionFormula()`, dans la même transaction. Une ligne
	 * tombée à zéro n'est pas refaite, et sa vente restée sans ligne s'annule comme à la résiliation
	 * (`deleteSubscriptionItems()`).
	 */
	public static function updateSubscriptionFormula(\Collection $cSale): void {

		$cSaleEmptied = new \Collection();

		foreach($cSale as $saleId => $eSale) {

			if($eSale['cItemCreate']->empty()) {
				$cSaleEmptied[$saleId] = $eSale;
				continue;
			}

			\selling\ItemLib::deleteCollection($eSale, $eSale['cItemSubscription']);
			\selling\ItemLib::createCollection($eSale, $eSale['cItemCreate']);

		}

		self::deleteSubscriptionItems($cSaleEmptied);

	}

	/**
	 * La vente neuve d'un adhérent sur cette date.
	 *
	 * ⚠️ `new \PropertyList('create')` en troisième argument : l'étape `customer` ne pose `type`,
	 * `taxes` et `discountPercent` que sous `if($l->for === 'create')`, et `\selling\SaleLib::create()`
	 * attend `type` et `taxes` dès son `expects()`. Sans cet argument le geste lève avant d'écrire.
	 *
	 * Le constructeur ne porte que ce qu'aucun champ posté ne fournit. Le reste est du ressort du
	 * `build()`, qui recharge l'adhérent, pose `type`, `taxes`, `discountPercent` et la TVA, puis
	 * `shop` et `shopShared` depuis la date de boutique.
	 *
	 * ⚠️ `sharedCustomer` se repose après le `build()` : l'étape `shopDate` ne connaît l'adhérent chez
	 * l'AMAP que par son compte (`selling/module/Sale.e.php`), et n'en pose aucun quand il n'en a pas.
	 * La souscription, elle, porte sa fiche chez l'AMAP, compte ou non.
	 *
	 * Le point est celui où l'adhérent se retire ce jour-là, le lieu de la date l'emportant sur celui
	 * de sa souscription (`Subscription::getPointAmong()`). Une vente née avant que le bureau change le
	 * lieu de la date le suit (`updateShopPointByDistribution()`).
	 */
	protected static function buildSale(Producer $eProducer, Distribution $eDistribution, \selling\Customer $eCustomer): \selling\Sale {

		$eSale = new \selling\Sale([
			'structure' => $eProducer['producer'],
			'profile' => \selling\Sale::SALE,
			'shopPoint' => $eCustomer['cSubscription']->first()->getPointAmong($eDistribution['cPoint'])
		]);

		$fw = new \FailWatch();

		$eSale->build(\selling\SaleLib::getPropertiesCreate()($eSale), [
			'customer' => $eCustomer['id'],
			'shopDate' => $eDistribution['shopDate']['id'],
			'deliveredAt' => $eDistribution['shopDate']['deliveryDate'],
			'preparationStatus' => \selling\Sale::CONFIRMED
		], new \PropertyList('create'));

		$fw->validate();

		$eSale['sharedCustomer'] = $eCustomer['cSubscription']->first()['customer'];

		return $eSale;

	}

	/**
	 * Les lignes de vente d'un adhérent, une par souscription, et pour une commande par date une par
	 * produit commandé sur la date, au prix figé de sa case, ou une par case sous l'échéancier
	 * (`aggregateCustomers()`).
	 *
	 * La ligne ne porte que ce qu'elle seule sait : `ItemLib::prepareCreate()` pose le profil, la
	 * livraison, la boutique, la date et le statut depuis la vente, et `fillFromProduct()` pose le
	 * nom, la nature, la référence, l'origine, la mention complémentaire, le bio, les qualités,
	 * l'escomptabilité et l'unité depuis le produit.
	 *
	 * ⚠️ `subscription` n'est pas décoratif : c'est la colonne que l'anti-join de
	 * `SubscriptionDistributionLib::selectMissing()` lit pour ne pas servir deux fois la même
	 * souscription sur la même date.
	 *
	 * ⚠️ `customerControl` est toujours `LOCKED`, quel que soit le réglage resté sur la ligne de
	 * contrat : une part due ne se retire ni ne se modifie par la boutique, qui la tient hors du
	 * panier (`shop\SaleLib::updateForShop()`). Le retrait d'une date est l'absence, que le contrat
	 * règle. Laissée au défaut `FREE` de `selling\Item`, la ligne sortirait de
	 * `ItemLib::getControlledBySales()`, qui filtre `customerControl != FREE`.
	 */
	protected static function prepareItems(\structure\Structure $eStructure, \selling\Sale $eSale, \selling\Customer $eCustomer): \Collection {

		$cItem = new \Collection();

		foreach($eCustomer['cSubscription'] as $eSubscription) {
			$cItem[] = self::buildItem($eStructure, $eSale, $eCustomer, $eSubscription, $eSubscription['eProduct'], $eSubscription['unitPrice'], $eSubscription['numberDistribution']);
		}

		return $cItem;

	}

	/** Une ligne de vente de cette souscription, sous la forme que `prepareItems()` décrit. */
	protected static function buildItem(\structure\Structure $eStructure, \selling\Sale $eSale, \selling\Customer $eCustomer, Subscription $eSubscription, \product\Product $eProduct, ?float $unitPrice, float $number): \selling\Item {

		return new \selling\Item([
			'sale' => $eSale,
			'structure' => $eStructure,
			'customer' => $eCustomer,
			'product' => $eProduct,
			'subscription' => $eSubscription,
			'unitPrice' => $unitPrice,
			'unitPriceInitial' => NULL,
			'number' => $number,
			'vatRate' => \product\ProductSetting::getVatRate($eStructure, $eProduct['vat']),
			'customerControl' => \selling\Item::LOCKED,
			'locked' => \selling\Item::PRICE,
			'packaging' => NULL
		]);

	}

}
?>

<?php
namespace amap;

/**
 * Les échéances d'une souscription : les dates auxquelles l'adhérent règle.
 *
 * Les dates viennent du contrat (`Contract.paymentDates`). Celles qui sont déjà passées au moment
 * de la pose ne se posent pas (RB4), ni celles d'avant le premier panier servi : l'adhérent règle à
 * partir du moment où il reçoit (`getDueDates()`). Un contrat sans date, ou dont toutes les dates
 * sont passées, donne une échéance unique au jour de la pose (RB4, RB6).
 *
 * Une souscription réglée par la cagnotte ou sur facture n'en reçoit aucune
 * (`Contract::createsPayments()`) : chaque distribution livrée se débite sur la cagnotte, que
 * l'adhérent recharge, ou entre dans la facture de son mois ou de sa livraison.
 *
 * Le montant de chaque échéance est écrit (`amount`) : la fiche et le document d'engagement le
 * lisent tel quel. Il suit pourtant le montant de la souscription (RB2), qui bouge sans que la
 * souscription s'écrive : chaque geste qui le fait bouger appelle `recalculateBySubscriptions()`
 * après son écriture, et le montant se repartage sur les échéances.
 *
 * Sous l'échéancier, le producteur note réglée l'échéance qu'il a reçue (`pay()`), ce qui crédite
 * la cagnotte de la fiche du même montant (`payCollection()`). Une
 * échéance réglée est une somme que l'adhérent a versée : aucun geste ne la retire ni ne change son
 * montant. Une échéance passée et non réglée garde aussi le sien, auquel l'adhérent a été appelé,
 * tant que le dû le couvre, et le partage ne porte plus que sur les échéances à venir
 * (`fillAmounts()`).
 */
class SubscriptionPaymentLib extends SubscriptionPaymentCrud {

	/**
	 * Les modes du reste dû (`getDueByProducer()`), dans l'ordre où l'historique les lit (`nextAt`),
	 * et les seules valeurs que l'onglet Règlements accepte dans son adresse (`getModeFilter()`).
	 */
	public const DUE_MODES = ['sale', 'invoice', 'scheduled', 'wallet'];

	/**
	 * Le montant sous lequel la dernière échéance à venir fait abandonner le plan (`splitByPlan()`) :
	 * une dernière échéance de quelques centimes est un défaut que le producteur et l'adhérent voient
	 * tous les deux sur l'échéancier.
	 */
	private const PLAN_LAST_MIN = 1.0;

	public static function getBySubscription(Subscription $eSubscription): \Collection {

		$eSubscription->expects(['id']);

		return SubscriptionPayment::model()
			->select(['id', 'position', 'dueAt', 'postponedFrom', 'amount', 'amountCalled', 'paidAt', 'checkReceivedAt', 'wallet' => ['amount', 'payment' => ['method' => ['fqn']]]])
			->whereSubscription($eSubscription)
			->sort(['dueAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les échéances que l'accueil de l'adhérent liste sous « Le règlement », tous contrats réunis et dans l'ordre
	 * des dates : celles des souscriptions dont la fiche liste l'échéancier (`isListed()`), et qu'elle montre,
	 * comme `findShown()`, réglées ou non. Chacune porte sa souscription, qui la nomme. Le montant barré
	 * d'une échéance qu'une date annulée a fait baisser reste sur la fiche de la souscription, qui dit pourquoi.
	 */
	public static function getDueBySubscriptions(\Collection $cSubscription): \Collection {

		$cSubscriptionListed = $cSubscription->find(fn(Subscription $eSubscription) => $eSubscription->isEngaged() and self::isListed($eSubscription));

		if($cSubscriptionListed->empty()) {
			return new \Collection();
		}

		$cSubscriptionPayment = self::findShown(SubscriptionPayment::model()
			->select(['id', 'subscription', 'dueAt', 'postponedFrom', 'amount', 'amountCalled', 'paidAt', 'checkReceivedAt', 'checkReceivedBy', 'wallet' => ['amount', 'payment' => ['method' => ['fqn']]]])
			->whereSubscription('IN', $cSubscriptionListed)
			->sort(['dueAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id'));

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			$eSubscriptionPayment['subscription'] = $cSubscriptionListed[$eSubscriptionPayment['subscription']['id']];
		}

		return $cSubscriptionPayment;

	}

	/**
	 * L'échéance qu'un geste du producteur note réglée, remet à régler ou redate, lue avec ce que
	 * `canPay()` et `acceptPay()` interrogent, sa date, qui situe son rang dans l'onglet, et la date de
	 * réception de sa ligne de cagnotte, que la feuille de modification rapide corrige.
	 */
	public static function getForPay(int $id): SubscriptionPayment {

		$selection = self::getForPaySelection();
		$selection['wallet']['payment'][] = 'paidAt';

		return SubscriptionPayment::model()
			->select($selection)
			->whereId($id)
			->get();

	}

	/**
	 * Les échéances cochées pour « Marquer réglées ». Depuis l'onglet, sans `$dueAt`, les seules arrivées,
	 * au plus tard aujourd'hui : le lot ne règle que ce que l'onglet demande (`cSubscriptionPaymentDue`),
	 * et une échéance à venir glissée parmi les cases n'y entre pas. Depuis la page d'une échéance,
	 * celles de sa date `$dueAt` seulement, à venir comprise : un chèque reçu d'avance s'y note avec
	 * les autres de sa date. Le geste un par un, `getForPay()`, ne regarde pas la date.
	 */
	public static function getForPayByIds(array $ids, ?string $dueAt = NULL): \Collection {

		return SubscriptionPayment::model()
			->select(self::getForPaySelection())
			->whereId('IN', $ids)
			->whereDueAt('<=', \Clock::date(), if: $dueAt === NULL)
			->whereDueAt($dueAt, if: $dueAt !== NULL)
			->getCollection();

	}

	private static function getForPaySelection(): array {

		return [
			'id', 'dueAt', 'postponedFrom', 'paidAt', 'amount', 'amountCalled', 'checkReceivedAt', 'checkReceivedBy',
			'wallet' => ['amount', 'customer' => ['structure'], 'payment' => ['source', 'status', 'closed', 'method' => ['fqn'], 'methodName', 'externalId', 'onlineCheckoutId', 'cashflow', 'accountingHash', 'cash', 'partnerId']],
			'subscription' => [
				'status', 'paymentMode', 'invoicing',
				'customerProducer' => ['structure'],
				'contract' => ['paymentMode', 'invoicing', 'paymentMethods', 'paymentMethodDefault', 'producer' => ['producer']]
			]
		];

	}

	/**
	 * Les moyens auxquels le producteur peut noter cette échéance réglée : ceux qu'un crédit noté à la
	 * main accepte (`getMethods()`), bornés aux moyens du contrat. Un contrat qui n'en nomme aucun,
	 * passé à l'échéancier depuis un mode qui ne les demandait pas, les accepte tous : sans quoi
	 * aucune de ses échéances ne pourrait être notée.
	 */
	public static function getMethodsByPay(SubscriptionPayment $e): \Collection {

		$e->expects(['subscription' => ['contract' => ['producer' => ['producer']]]]);

		return self::findMethodsByPay(self::getMethods($e['subscription']['contract']['producer']['producer']), $e);

	}

	/**
	 * Ceux de `$cMethod`, les moyens du producteur, que l'échéance accepte (`getMethodsByPay()`). À zéro, elle n'a que
	 * son chèque à déposer (`SubscriptionPayment::isCheckToReturn()`) : aucun autre moyen n'apporterait rien.
	 */
	private static function findMethodsByPay(\Collection $cMethod, SubscriptionPayment $e): \Collection {

		$cMethodContract = self::getMethodsByContract($cMethod, $e['subscription']['contract']);

		return $e->isCheckToReturn()
			? $cMethodContract->find(fn(\payment\Method $eMethod) => $eMethod['fqn'] === \payment\MethodLib::CHECK)
			: $cMethodContract;

	}

	/**
	 * Le moyen auquel l'échéance se note réglée sans qu'il soit demandé, parmi `$cMethod`, ceux qu'elle accepte : le
	 * chèque quand le producteur l'a reçu, sinon le moyen par défaut du contrat
	 * (`ContractLib::getPaymentMethodDefault()`).
	 */
	private static function getMethodDefault(SubscriptionPayment $e, \Collection $cMethod): \payment\Method {

		$e->expects(['checkReceivedAt', 'subscription' => ['contract']]);

		if($e['checkReceivedAt'] !== NULL) {

			$cMethodCheck = $cMethod->find(fn(\payment\Method $eMethod) => $eMethod['fqn'] === \payment\MethodLib::CHECK);

			if($cMethodCheck->notEmpty()) {
				return $cMethodCheck->first();
			}

		}

		return ContractLib::getPaymentMethodDefault($e['subscription']['contract'], $cMethod);

	}

	/**
	 * Ce que l'échéance crédite à la cagnotte quand elle se règle à ce moyen : au chèque, ce que vaut celui que le
	 * producteur a reçu, même quand l'échéance demande moins (`SubscriptionPayment::isCheckExceeding()`) ; à un autre
	 * moyen, le montant de l'échéance.
	 */
	public static function getAmountByMethod(SubscriptionPayment $e, \payment\Method $eMethod): float {

		return ($eMethod['fqn'] === \payment\MethodLib::CHECK and $e->isCheckExceeding())
			? $e['amountCalled']
			: $e['amount'];

	}

	/** Les moyens de `$cMethod` que le contrat accepte, tous quand il n'en nomme aucun (`getMethodsByPay()`). */
	public static function getMethodsByContract(\Collection $cMethod, Contract $eContract): \Collection {

		$eContract->expects(['paymentMethods']);

		return $cMethod->find(fn(\payment\Method $eMethod) => (
			$eContract['paymentMethods'] === [] or
			in_array($eMethod['id'], $eContract['paymentMethods'], TRUE)
		));

	}

	/**
	 * Le producteur a reçu l'échéance, au moyen `$method`, le jour `$paidAt` (aujourd'hui pour `NULL`),
	 * que porte le règlement de la ligne de cagnotte. Sans moyen, celui qui se note sans être demandé
	 * (`getMethodDefault()`) : l'interrupteur de l'onglet n'en poste pas.
	 * La note garde le moment du geste et son auteur, qui ne se postent pas.
	 */
	public static function pay(SubscriptionPayment $e, ?int $method, ?string $paidAt = NULL): void {
		self::payCollection(new \Collection([$e['id'] => $e]), $method, $paidAt, byDefault: ($method === NULL));
	}

	/**
	 * Noter réglées des échéances de l'échéancier, au moyen `$method`, en une transaction : chacune
	 * crédite la cagnotte de sa fiche de son montant, ou de celui de son chèque (`getAmountByMethod()`), et
	 * le lot passe entier ou pas du tout.
	 *
	 * Le moyen se juge pour chaque échéance (`getMethodsByPay()`) : un lot peut mêler deux contrats,
	 * et le formulaire ne borne rien. Sous `$byDefault`, sans `$method`, chaque échéance prend le sien
	 * (`getMethodDefault()`), relu sous les verrous comme le reste. La date de réception `$paidAt`,
	 * aujourd'hui pour `NULL`, se juge avec le règlement de chaque ligne
	 * (`WalletLib::prepareCreditBySchedule()`).
	 *
	 * ⚠️ Les fiches se verrouillent d'abord, puis les échéances, dans l'ordre des identifiants, et
	 * `acceptPay()` se rejuge derrière ces verrous, mode effectif compris : une dérogation ou un
	 * changement de mode validé entre l'affichage et le geste ferait sinon créditer une échéance sortie
	 * de l'échéancier (`SubscriptionLib::update()`, `ContractLib::update()`). Toutes les lignes de
	 * cagnotte se construisent avant la première écriture, pour qu'un refus n'en laisse aucune.
	 *
	 * La note s'écrit avant le crédit : le crédit règle les ventes qui attendaient
	 * (`SaleLib::debitWalletByCustomer()`), et l'enveloppe de l'échéancier doit déjà la compter. La
	 * référence `wallet` s'écrit après, une fois la ligne créée.
	 */
	public static function payCollection(\Collection $cSubscriptionPayment, ?int $method, ?string $paidAt = NULL, bool $byDefault = FALSE): void {

		$fw = new \FailWatch();

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPaymentLocked = self::lockForPay($cSubscriptionPayment);

			// Chaque refus tombe avant la première écriture : `commit()` referme la transaction et lâche
			// les verrous, et `rollBack()` viderait la pile de l'appelant.
			if(
				$cSubscriptionPaymentLocked->count() !== $cSubscriptionPayment->count() or
				$cSubscriptionPaymentLocked->contains(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->acceptPay() === FALSE)
			) {
				SubscriptionPayment::model()->commit();
				throw new \FailAction('amap\SubscriptionPayment::payCollection', ['count' => $cSubscriptionPayment->count()]);
			}

			$cWallet = new \Collection();

			foreach($cSubscriptionPaymentLocked as $id => $eSubscriptionPayment) {

				$cMethod = self::getMethodsByPay($eSubscriptionPayment);

				if($byDefault and $method === NULL) {
					$eMethod = self::getMethodDefault($eSubscriptionPayment, $cMethod);
				} else if($method !== NULL and $cMethod->offsetExists($method)) {
					$eMethod = $cMethod[$method];
				} else {
					$eMethod = new \payment\Method();
				}

				if($eMethod->empty()) {
					SubscriptionPayment::fail('method.check');
					break;
				}

				$cWallet[$id] = WalletLib::prepareCreditBySchedule($eSubscriptionPayment, $eMethod, $paidAt);

				// Le premier refus se dit une fois : la date de réception, la même pour tout le lot, lèverait
				// sinon un message par échéance.
				$fw->validate(onKo: fn() => SubscriptionPayment::model()->commit());

			}

			$fw->validate(onKo: fn() => SubscriptionPayment::model()->commit());

			foreach($cSubscriptionPaymentLocked as $id => $eSubscriptionPayment) {

				$eSubscriptionPayment['paidAt'] = \Clock::datetime();
				$eSubscriptionPayment['paidBy'] = \user\ConnectionLib::getOnline();

				self::update($eSubscriptionPayment, ['paidAt', 'paidBy']);

				WalletLib::createBySchedule($cWallet[$id]);

				$eSubscriptionPayment['wallet'] = $cWallet[$id];

				self::update($eSubscriptionPayment, ['wallet']);

			}

		SubscriptionPayment::model()->commit();

	}

	/**
	 * L'échéance de nouveau à régler : la note s'efface, et la cagnotte rend ce que la note lui a
	 * versé (`WalletLib::prepareDebitBySchedule()`), au moyen et au montant de la ligne qu'elle a
	 * écrite. Une échéance notée avant que la note crédite n'a pas de ligne, et ne perd que sa date.
	 *
	 * Sous les mêmes verrous que la note (`payCollection()`), `acceptUnpay()` rejugé derrière eux.
	 *
	 * Réglée, elle gardait le montant versé quoi que devienne le contrat (`isAmountFixed()`) : à régler, elle reprend sa
	 * part de ce qui reste dû. Toutes les échéances de la souscription se verrouillent donc d'un coup : la sienne
	 * d'abord et les autres au partage, le geste croiserait celui qui les prend dans l'ordre (`lockForRewrite()`).
	 *
	 * @return bool vrai quand un montant à régler de la souscription a changé
	 */
	public static function unpay(SubscriptionPayment $e): bool {

		$fw = new \FailWatch();

		// Lues avant la transaction, comme `$e` : une lecture simple figerait sa vue (`lockForPay()`)
		$cSubscriptionPayment = SubscriptionPayment::model()
			->select(self::getForPaySelection())
			->whereSubscription($e['subscription'])
			->getCollection(NULL, NULL, 'id');

		SubscriptionPayment::model()->beginTransaction();

			$eSubscriptionPaymentLocked = self::lockForPay($cSubscriptionPayment)->get($e['id'], new SubscriptionPayment());

			// Comme la note : chaque refus tombe avant la première écriture.
			if(
				$eSubscriptionPaymentLocked->empty() or
				$eSubscriptionPaymentLocked->acceptUnpay() === FALSE
			) {
				SubscriptionPayment::model()->commit();
				throw new \FailAction('amap\SubscriptionPayment::unpay');
			}

			$eWallet = $eSubscriptionPaymentLocked['wallet']->empty()
				? new \payment\Wallet()
				: WalletLib::prepareDebitBySchedule($eSubscriptionPaymentLocked['wallet']);

			$fw->validate(onKo: fn() => SubscriptionPayment::model()->commit());

			$eSubscriptionPaymentLocked['paidAt'] = NULL;
			$eSubscriptionPaymentLocked['paidBy'] = new \user\User();
			$eSubscriptionPaymentLocked['wallet'] = new \payment\Wallet();

			self::update($eSubscriptionPaymentLocked, ['paidAt', 'paidBy', 'wallet']);

			if($eWallet->notEmpty()) {
				WalletLib::createBySchedule($eWallet);
			}

			$changed = self::recalculateBySubscriptions(new \Collection([$eSubscriptionPaymentLocked['subscription']]));

		SubscriptionPayment::model()->commit();

		return ($changed > 0);

	}

	/**
	 * La date de réception `receivedAt`, que la saisie rapide de l'onglet corrige, n'est pas une colonne
	 * de l'échéance : elle s'écrit sur le règlement de sa ligne de cagnotte (`redate()`).
	 */
	public static function update(SubscriptionPayment $e, array $properties): void {

		if(in_array('receivedAt', $properties, TRUE)) {

			self::redate($e, $e['receivedAt']);

			$properties = array_values(array_diff($properties, ['receivedAt']));

			if($properties === []) {
				return;
			}

		}

		parent::update($e, $properties);

	}

	/**
	 * Corrige la date de réception d'une échéance réglée, que porte le règlement de sa ligne de
	 * cagnotte, et rien d'autre : ni le moment du geste (`paidAt` de l'échéance), ni la cagnotte, dont le
	 * solde ne change pas. Sous les verrous de la note (`payCollection()`), `acceptRedate()` se rejuge
	 * derrière eux, et `\payment\PaymentLib::updatePaidAt()` juge la date et rejuge le règlement sous
	 * son propre verrou ; un refus s'inscrit dans le `FailWatch` de l'appelant.
	 */
	public static function redate(SubscriptionPayment $e, ?string $receivedAt): void {

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPaymentLocked = self::lockForPay(new \Collection([$e['id'] => $e]));

			if(
				$cSubscriptionPaymentLocked->empty() or
				$cSubscriptionPaymentLocked->first()->acceptRedate() === FALSE
			) {
				SubscriptionPayment::model()->commit();
				throw new \FailAction('amap\SubscriptionPayment::redate');
			}

			\payment\PaymentLib::updatePaidAt($cSubscriptionPaymentLocked->first()['wallet']['payment'], ['paidAt' => $receivedAt]);

		SubscriptionPayment::model()->commit();

	}

	/**
	 * Le chèque de ces échéances reçu aujourd'hui par le compte connecté, avant que le producteur le
	 * dépose. Sous les verrous de la note (`payCollection()`), `acceptReceiveCheck()` rejugé derrière
	 * eux : une échéance réglée entre l'affichage et le geste refuse le lot entier.
	 *
	 * Le chèque vaut ce que l'échéance demande ce jour-là, que `amountCalled` retient : une échéance passée, ramenée
	 * avant la remise, gardait son montant d'appel, et un chèque juste se lirait à remplacer
	 * (`SubscriptionPayment::isCheckExceeding()`).
	 */
	public static function receiveChecks(\Collection $cSubscriptionPayment): void {

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPaymentLocked = self::lockForPay($cSubscriptionPayment);

			if(
				$cSubscriptionPaymentLocked->count() !== $cSubscriptionPayment->count() or
				$cSubscriptionPaymentLocked->contains(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->acceptReceiveCheck() === FALSE)
			) {
				SubscriptionPayment::model()->commit();
				throw new \FailAction('amap\SubscriptionPayment::receiveCheck');
			}

			foreach($cSubscriptionPaymentLocked as $eSubscriptionPayment) {

				$eSubscriptionPayment['checkReceivedAt'] = \Clock::date();
				$eSubscriptionPayment['checkReceivedBy'] = \user\ConnectionLib::getOnline();
				$eSubscriptionPayment['amountCalled'] = $eSubscriptionPayment['amount'];

				self::update($eSubscriptionPayment, ['checkReceivedAt', 'checkReceivedBy', 'amountCalled']);

			}

		SubscriptionPayment::model()->commit();

	}

	/**
	 * Le chèque n'est plus chez le producteur : noté par erreur, ou rendu à l'adhérent parce que l'échéance a baissé
	 * depuis ou s'est réglée à un autre moyen. À venir, l'échéance attend un chèque de son montant du jour. Passée ou
	 * réglée, elle garde son montant d'appel, où elle remonte si le dû remonte (`fillAmounts()`).
	 */
	public static function unreceiveCheck(SubscriptionPayment $e): void {

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPaymentLocked = self::lockForPay(new \Collection([$e['id'] => $e]));

			if(
				$cSubscriptionPaymentLocked->empty() or
				$cSubscriptionPaymentLocked->first()->acceptUnreceiveCheck() === FALSE
			) {
				SubscriptionPayment::model()->commit();
				throw new \FailAction('amap\SubscriptionPayment::unreceiveCheck');
			}

			$eSubscriptionPaymentLocked = $cSubscriptionPaymentLocked->first();
			$eSubscriptionPaymentLocked['checkReceivedAt'] = NULL;
			$eSubscriptionPaymentLocked['checkReceivedBy'] = new \user\User();

			if(self::isAmountFixed($eSubscriptionPaymentLocked) === FALSE) {
				$eSubscriptionPaymentLocked['amountCalled'] = $eSubscriptionPaymentLocked['amount'];
			}

			self::update($eSubscriptionPaymentLocked, ['checkReceivedAt', 'checkReceivedBy', 'amountCalled']);

		SubscriptionPayment::model()->commit();

	}

	/**
	 * Les échéances d'une souscription que « Noter les chèques reçus » note ensemble : toutes celles qui
	 * restent à régler sans chèque reçu, dès que le contrat accepte le chèque. L'adhérent remet le plus
	 * souvent ses chèques d'un coup, à la signature, avant que le groupe « Chèques à remettre » ne les
	 * compte (`getExpected()`).
	 */
	public static function getChecksToReceive(Subscription $eSubscription): \Collection {

		$eSubscription->expects(['id']);

		$cSubscriptionPayment = SubscriptionPayment::model()
			->select(self::getForPaySelection())
			->whereSubscription($eSubscription)
			->wherePaidAt(NULL)
			->whereCheckReceivedAt(NULL)
			->whereAmount('>', 0)
			->getCollection(NULL, NULL, 'id');

		self::fillChecks($cSubscriptionPayment);

		return $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['checkAccepted'] and $eSubscriptionPayment->acceptReceiveCheck());

	}

	/**
	 * L'échéance suivante à régler de la souscription, qui reçoit un report : la première après celle-ci
	 * qui demande un montant et qui n'est pas passée. `NULL` sur la dernière, et quand les suivantes sont
	 * toutes passées : l'échéance ne se reporte pas.
	 */
	public static function getPostponeAt(SubscriptionPayment $e): ?string {

		$e->expects(['subscription', 'dueAt']);

		$dates = SubscriptionPayment::model()
			->whereSubscription($e['subscription'])
			->whereDueAt('>', $e['dueAt'])
			->whereDueAt('>=', \Clock::date())
			->wherePaidAt(NULL)
			->whereAmount('>', 0)
			->sort(['dueAt' => SORT_ASC])
			->getColumn('dueAt');

		return $dates === [] ? NULL : $dates[0];

	}

	/**
	 * Reporter l'échéance sur la suivante à régler de sa souscription (`getPostponeAt()`) : sa date
	 * devient celle du report, et `postponedFrom` garde la sienne, pour le dire et pour l'annuler. Ce qui
	 * lit la date d'une échéance, le retard de l'onglet, le rappel des règlements, le bilan, la lit donc
	 * au jour du report sans rien savoir de lui. Le montant ne change pas (`isAmountFixed()`).
	 */
	public static function postpone(SubscriptionPayment $e): void {

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPaymentLocked = self::lockForPay(new \Collection([$e['id'] => $e]));

			$eSubscriptionPaymentLocked = $cSubscriptionPaymentLocked->empty() ? new SubscriptionPayment() : $cSubscriptionPaymentLocked->first();

			$postponeAt = $eSubscriptionPaymentLocked->empty() ? NULL : self::getPostponeAt($eSubscriptionPaymentLocked);

			if(
				$postponeAt === NULL or
				$eSubscriptionPaymentLocked->acceptPostpone() === FALSE
			) {
				SubscriptionPayment::model()->commit();
				throw new \FailAction('amap\SubscriptionPayment::postpone');
			}

			$eSubscriptionPaymentLocked['postponedFrom'] = $eSubscriptionPaymentLocked['dueAt'];
			$eSubscriptionPaymentLocked['dueAt'] = $postponeAt;

			self::update($eSubscriptionPaymentLocked, ['dueAt', 'postponedFrom']);

		SubscriptionPayment::model()->commit();

	}

	public static function unpostpone(SubscriptionPayment $e): void {

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPaymentLocked = self::lockForPay(new \Collection([$e['id'] => $e]));

			if(
				$cSubscriptionPaymentLocked->empty() or
				$cSubscriptionPaymentLocked->first()->acceptUnpostpone() === FALSE
			) {
				SubscriptionPayment::model()->commit();
				throw new \FailAction('amap\SubscriptionPayment::unpostpone');
			}

			$eSubscriptionPaymentLocked = $cSubscriptionPaymentLocked->first();
			$eSubscriptionPaymentLocked['dueAt'] = $eSubscriptionPaymentLocked['postponedFrom'];
			$eSubscriptionPaymentLocked['postponedFrom'] = NULL;

			self::update($eSubscriptionPaymentLocked, ['dueAt', 'postponedFrom']);

		SubscriptionPayment::model()->commit();

	}

	/**
	 * Pose sur chaque échéance ce que disent les états de son chèque :
	 * - `checkExpected`, vrai quand elle attend un chèque : réglée, au chèque ; à régler, quand son chèque est
	 *   reçu ou que sa souscription se règle par chèque (`getExpected()`) ;
	 * - `eMethod`, le moyen de son règlement, ou celui qu'elle attend, vide quand rien ne le dit ;
	 * - `checkAccepted` et `checksRemaining`, sur une échéance à régler (`getExpected()`) ;
	 * - `checkReceivedByReferent`, vrai quand le compte qui a noté le chèque reçu est référent du
	 *   producteur, que l'écran dit « par le référent » plutôt que « par le producteur ».
	 * Chaque échéance porte son contrat (`paymentMethods`, `paymentMethodDefault`, `producer`).
	 */
	public static function fillChecks(\Collection $cSubscriptionPayment): void {

		$cMethodByStructure = [];
		$eMethodCheckByStructure = [];
		$users = [];
		$producers = [];

		$cSubscriptionUnpaid = new \Collection();

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			if($eSubscriptionPayment['paidAt'] === NULL) {
				$cSubscriptionUnpaid[$eSubscriptionPayment['subscription']['id']] = $eSubscriptionPayment['subscription'];
			}
		}

		$expected = self::getExpected($cSubscriptionUnpaid);

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			$eContract = $eSubscriptionPayment['subscription']['contract'];
			$eStructure = $eContract['producer']['producer'];

			$cMethodByStructure[$eStructure['id']] ??= self::getMethods($eStructure);
			$eMethodCheckByStructure[$eStructure['id']] ??= \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

			$eSubscriptionPayment['checkAccepted'] = FALSE;
			$eSubscriptionPayment['checksRemaining'] = 0;

			if($eSubscriptionPayment['paidAt'] !== NULL) {
				$eMethod = $eSubscriptionPayment['wallet']->empty() ? new \payment\Method() : $eSubscriptionPayment['wallet']['payment']['method'];
			} else {

				[
					'eMethod' => $eMethodExpected,
					'checkAccepted' => $eSubscriptionPayment['checkAccepted'],
					'checksRemaining' => $eSubscriptionPayment['checksRemaining']
				] = $expected[$eSubscriptionPayment['subscription']['id']];

				$eMethod = ($eSubscriptionPayment['checkReceivedAt'] === NULL)
					? $eMethodExpected
					: self::getMethodDefault($eSubscriptionPayment, self::getMethodsByContract($cMethodByStructure[$eStructure['id']], $eContract));

			}

			$eSubscriptionPayment['eMethod'] = $eMethod;
			$eSubscriptionPayment['checkExpected'] = ($eMethod->notEmpty() and $eMethod->is($eMethodCheckByStructure[$eStructure['id']]));
			$eSubscriptionPayment['checkReceivedByReferent'] = FALSE;

			if($eSubscriptionPayment['checkReceivedBy']->notEmpty()) {
				$users[] = $eSubscriptionPayment['checkReceivedBy']['id'];
				$producers[] = $eContract['producer']['id'];
			}

		}

		if($users === []) {
			return;
		}

		$referents = Referent::model()
			->select(['producer', 'user'])
			->whereProducer('IN', array_values(array_unique($producers)))
			->whereUser('IN', array_values(array_unique($users)))
			->getCollection()
			->makeArray(fn(Referent $eReferent) => $eReferent['producer']['id'].'-'.$eReferent['user']['id']);

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			if($eSubscriptionPayment['checkReceivedBy']->notEmpty()) {
				$eSubscriptionPayment['checkReceivedByReferent'] = in_array($eSubscriptionPayment['subscription']['contract']['producer']['id'].'-'.$eSubscriptionPayment['checkReceivedBy']['id'], $referents, TRUE);
			}
		}

	}

	/**
	 * Les échéances qu'une recharge en ligne de cette fiche règle, dans l'ordre où elle les règle :
	 * celles de ses souscriptions qu'`acceptPay()` admet, arrivées, d'un montant, la plus ancienne en
	 * tête. Toutes les souscriptions de l'échéancier de la fiche sont réunies, la recharge créditant
	 * la cagnotte de la fiche et non celle d'un contrat. Une échéance à venir attend sa date : la
	 * recharge que l'adhérent ferait pour sa cagnotte libre ne règle d'avance aucune échéance. Celle
	 * dont le producteur a reçu le chèque n'en est pas : la carte la réglerait une seconde fois.
	 *
	 * Sous `$forUpdate`, la fiche verrouillée avant par l'appelant, les souscriptions de la fiche puis
	 * leurs contrats se relisent verrouillés, et les échéances ensuite, dans l'ordre des identifiants
	 * comme `lockForPay()`. Le statut et le mode effectif se jugent sur cette relecture : la sélection
	 * imbriquée des échéances ne verrouille pas, et lirait la souscription et le contrat tels qu'ils
	 * étaient à la première lecture de la transaction, avant qu'un changement de mode validé pendant
	 * l'attente de la fiche ne les sorte de l'échéancier.
	 */
	public static function getForRefill(\selling\Customer $eCustomer, bool $forUpdate): \Collection {

		$selection = self::getForPaySelection();
		$selection['subscription']['contract'][] = 'name';

		$mSubscriptionPayment = SubscriptionPayment::model()
			->select($selection)
			->whereSubscription('IN', new SubscriptionModel()
				->select('id')
				->whereCustomerProducer($eCustomer)
				->getSql())
			->wherePaidAt(NULL)
			->whereCheckReceivedAt(NULL)
			->whereDueAt('<=', \Clock::date())
			->sort(['id' => SORT_ASC]);

		$cSubscriptionPayment = $forUpdate ?
			self::getForRefillLocked($eCustomer, $mSubscriptionPayment) :
			$mSubscriptionPayment->getCollection(NULL, NULL, 'id');

		return $cSubscriptionPayment
			->find(fn(SubscriptionPayment $eSubscriptionPayment) => (
				$eSubscriptionPayment['amount'] > 0.0 and
				$eSubscriptionPayment->acceptPay()
			))
			->sort(['dueAt' => SORT_ASC, 'id' => SORT_ASC]);

	}

	/**
	 * Les échéances de `getForRefill()` sous verrou, leurs souscriptions et leurs contrats remplacés
	 * par leur relecture verrouillée, la seule qui voie un changement de mode validé depuis le début
	 * de la transaction.
	 */
	private static function getForRefillLocked(\selling\Customer $eCustomer, SubscriptionPaymentModel $mSubscriptionPayment): \Collection {

		$cSubscription = Subscription::model()
			->select(['id', 'status', 'paymentMode', 'invoicing', 'contract'])
			->whereCustomerProducer($eCustomer)
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection(NULL, NULL, 'id');

		if($cSubscription->empty()) {
			return new \Collection();
		}

		$cContract = Contract::model()
			->select(['id', 'paymentMode', 'invoicing'])
			->whereId('IN', $cSubscription->getColumnCollection('contract'))
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection(NULL, NULL, 'id');

		$cSubscriptionPayment = $mSubscriptionPayment
			->option('for-update')
			->getCollection(NULL, NULL, 'id');

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			$eSubscription = $eSubscriptionPayment['subscription'];
			$eSubscriptionLocked = $cSubscription[$eSubscription['id']];
			$eContractLocked = $cContract[$eSubscriptionLocked['contract']['id']];

			$eSubscription['status'] = $eSubscriptionLocked['status'];
			$eSubscription['paymentMode'] = $eSubscriptionLocked['paymentMode'];
			$eSubscription['invoicing'] = $eSubscriptionLocked['invoicing'];
			$eSubscription['contract']['paymentMode'] = $eContractLocked['paymentMode'];
			$eSubscription['contract']['invoicing'] = $eContractLocked['invoicing'];

		}

		return $cSubscriptionPayment;

	}

	/**
	 * Une recharge en ligne de la cagnotte règle les échéances arrivées de la fiche
	 * (`getForRefill()`), de la plus ancienne à la plus récente, tant que le montant crédité les
	 * couvre en entier ; la première qu'il ne couvre plus arrête tout, et le reste demeure au solde
	 * libre. Les montants se comparent en centimes entiers : en flottants, 76,67 € et 76,66 €
	 * dépassent 153,33 €.
	 *
	 * Seule une recharge en ligne compte, reconnue à la session de paiement du prestataire sur son
	 * règlement (`onlineCheckoutId`) : le crédit d'une note (`payCollection()`) passe aussi par ici, et
	 * noterait sinon une seconde échéance avec un argent déjà compté, comme « Créditer » en noterait
	 * une avec un chèque que le producteur n'a pas noté.
	 *
	 * Elle tourne dans la transaction du retour du prestataire, après l'écriture protégée de
	 * `\payment\WalletLib::create()`, qui a verrouillé la fiche : rien n'y lève ni n'annule, sans quoi le paiement que le prestataire a
	 * encaissé disparaîtrait avec la note. La note n'a pas d'auteur (`paidBy`), le retour arrivant
	 * aussi sans session, et sa référence `wallet` la ferme à `acceptUnpay()`.
	 */
	public static function payByRefill(\payment\Wallet $eWallet): void {

		if(
			$eWallet['source'] !== \payment\Wallet::IN_PAYMENT or
			($eWallet['payment']['onlineCheckoutId'] ?? NULL) === NULL
		) {
			return;
		}

		$credited = (int)round($eWallet['amount'] * 100);
		$noted = 0;

		foreach(self::getForRefill($eWallet['customer'], TRUE) as $eSubscriptionPayment) {

			$noted += (int)round($eSubscriptionPayment['amount'] * 100);

			if($noted > $credited) {
				break;
			}

			$eSubscriptionPayment['paidAt'] = \Clock::datetime();
			$eSubscriptionPayment['paidBy'] = new \user\User();
			$eSubscriptionPayment['wallet'] = $eWallet;

			self::update($eSubscriptionPayment, ['paidAt', 'paidBy', 'wallet']);

		}

	}

	/**
	 * Un changement de mode ferait-il entrer dans l'échéancier ou en sortir une de ces souscriptions
	 * qui a une échéance notée réglée ? `$getPaymentMode` rend son mode effectif après le changement.
	 * La note a crédité la cagnotte (`payCollection()`) : sortie de l'échéancier, l'échéance ne
	 * s'annulerait plus et son crédit resterait au solde libre. Entrer dans l'échéancier avec une
	 * échéance déjà notée y ferait compter une note qui n'a rien crédité (`WalletLib::getEnvelopesByCustomers()`).
	 *
	 * Sous `$forUpdate`, l'écriture du mode (`ContractLib::update()`, `SubscriptionLib::update()`) se
	 * rejuge derrière les verrous de la note et de la recharge, dans leur ordre : les fiches, puis les
	 * souscriptions, que la recharge prend après la fiche (`getForRefillLocked()`), puis les échéances.
	 * Une note validée entre l'affichage et l'écriture est ainsi vue.
	 */
	public static function hasPaidByModeChange(SubscriptionModel $mSubscription, \Closure $getPaymentMode, bool $forUpdate): bool {

		$cSubscription = self::getSubscriptionsForModeChange($mSubscription, $forUpdate)
			->find(fn(Subscription $eSubscription) => Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eSubscription)[0]) !== Contract::isScheduleMode($getPaymentMode($eSubscription)));

		return self::getForModeChange($cSubscription, $forUpdate)
			->contains(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] !== NULL);

	}

	/**
	 * Les fiches, par nom, dont un changement de mode ferait perdre un chèque reçu et pas encore réglé :
	 * le nouveau mode ne pose pas d'échéances (`Contract::createsPayments()`), et celle qui porte le
	 * chèque se supprimerait avec sa marque (`synchronizeUpcomingBySubscription()`), le producteur
	 * gardant un chèque dont rien ne parle plus (décidé le 2026-12-22). Un mode qui en pose garde
	 * l'échéance marquée, et ne refuse rien.
	 *
	 * Mêmes souscriptions, même `$getPaymentMode` et même rejugement sous `$forUpdate` que
	 * `hasPaidByModeChange()`, dont la réception d'un chèque prend les verrous (`receiveChecks()`).
	 */
	public static function getCheckReceivedByModeChange(SubscriptionModel $mSubscription, \Closure $getPaymentMode, bool $forUpdate): \Collection {

		$cSubscription = self::getSubscriptionsForModeChange($mSubscription, $forUpdate)
			->find(fn(Subscription $eSubscription) => (
				Contract::createsPayments(SubscriptionLib::getPaymentMode($eSubscription)[0]) and
				Contract::createsPayments($getPaymentMode($eSubscription)) === FALSE
			));

		$cSubscriptionPayment = self::getForModeChange($cSubscription, $forUpdate)
			->find(fn(SubscriptionPayment $eSubscriptionPayment) => ($eSubscriptionPayment['checkReceivedAt'] !== NULL and $eSubscriptionPayment['paidAt'] === NULL));

		if($cSubscriptionPayment->empty()) {
			return new \Collection();
		}

		return \selling\Customer::model()
			->select(['id', 'name'])
			->whereId('IN', array_values(array_unique($cSubscriptionPayment->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => $cSubscription[$eSubscriptionPayment['subscription']['id']]['customerProducer']['id']))))
			->sort(['name' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les souscriptions qu'un changement de mode peut toucher, avec ce qui dit leur mode effectif. Sous
	 * `$forUpdate`, les fiches puis les souscriptions se verrouillent (`hasPaidByModeChange()`) : les
	 * fiches se trouvent par une première lecture sans verrou, une souscription n'en changeant pas, et
	 * ce qui juge le mode se relit ensuite sous verrou.
	 */
	private static function getSubscriptionsForModeChange(SubscriptionModel $mSubscription, bool $forUpdate): \Collection {

		$selection = ['id', 'customerProducer', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']];

		$cSubscription = $mSubscription
			->select($selection)
			->sort(['id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

		if($forUpdate and $cSubscription->notEmpty()) {

			\selling\Customer::model()
				->select('id')
				->whereId('IN', array_values(array_unique($cSubscription->getColumnCollection('customerProducer')->getIds())))
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection();

			$cSubscription = Subscription::model()
				->select($selection)
				->whereId('IN', $cSubscription)
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection(NULL, NULL, 'id');

		}

		return $cSubscription;

	}

	/**
	 * Les échéances de ces souscriptions, verrouillées sous `$forUpdate` après elles : ce qu'un
	 * changement de mode relit, une note ou un chèque reçu ayant pu s'écrire depuis l'affichage.
	 */
	private static function getForModeChange(\Collection $cSubscription, bool $forUpdate): \Collection {

		if($cSubscription->empty()) {
			return new \Collection();
		}

		$mSubscriptionPayment = SubscriptionPayment::model()
			->select(['subscription', 'paidAt', 'checkReceivedAt'])
			->whereSubscription('IN', $cSubscription)
			->sort(['id' => SORT_ASC]);

		if($forUpdate) {
			$mSubscriptionPayment->option('for-update');
		}

		return $mSubscriptionPayment->getCollection();

	}

	/**
	 * Les fiches de ces échéances verrouillées, puis les échéances elles-mêmes, relues avec ce que
	 * `acceptPay()` et `acceptUnpay()` interrogent. La fiche porte la cagnotte que la note crédite : le
	 * débit des ventes (`SaleLib::debitWalletByCustomer()`) la prend aussi, et lit l'enveloppe derrière
	 * elle.
	 *
	 * Les fiches se lisent sur les échéances reçues, lues avant la transaction par
	 * `getForPaySelection()` : une souscription ne change pas de fiche, et une lecture simple avant le
	 * premier verrou figerait la vue de la transaction (`getForUpdate()`).
	 *
	 * Le verrou des fiches sérialise aussi l'écriture du mode, qui le prend avant d'écrire
	 * (`hasPaidByModeChange()`) : la souscription et le contrat se lisent donc sans verrou.
	 */
	private static function lockForPay(\Collection $cSubscriptionPayment): \Collection {

		WalletLib::lockByCustomers($cSubscriptionPayment->getColumnCollection('subscription')->getColumnCollection('customerProducer'));

		return SubscriptionPayment::model()
			->select(self::getForPaySelection())
			->whereId('IN', $cSubscriptionPayment)
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les échéances de cette requête lues sous verrou, avant une repose ou un partage qui supprime ou
	 * récrit celles qui ne sont pas réglées. La note (`payCollection()`) règle une échéance derrière
	 * le verrou de la fiche puis de l'échéance, sans prendre ni la souscription ni le contrat ; la
	 * recharge en ligne (`payByRefill()`) prend la fiche, puis les souscriptions et les contrats, puis
	 * l'échéance (`getForRefillLocked()`). Lue sans verrou, une échéance réglée entre la lecture et
	 * l'écriture serait supprimée ou repartagée comme encore due, et son crédit resterait au solde
	 * libre. Une lecture simple rendrait aussi l'instantané de la transaction, pris avant la note.
	 *
	 * Les échéances seules, et non la fiche : la recharge tient la fiche puis attend la souscription
	 * et le contrat, que le geste peut tenir déjà, et les deux s'attendraient.
	 *
	 * ⚠️ La lecture parcourt l'index (souscription, position) et verrouille dans cet ordre, le tri par
	 * identifiant venant après, et en lecture répétable elle verrouille toutes les échéances de la
	 * souscription, réglées comprises. La note verrouille par identifiant (`lockForPay()`). Les deux
	 * ordres ne divergent que pour une note groupée sur deux échéances de la même souscription dont les
	 * positions ne suivent pas les identifiants (une marquée passée par `moveMarkedBySubscription()`),
	 * ou dont le geste lit l'une puis l'autre en deux temps (la borne de `deleteAfterBySubscription()`,
	 * puis le partage) : InnoDB défait alors l'une des deux transactions. La recharge lit ses
	 * échéances par les souscriptions de la fiche (`getForRefill()`), donc par le même index, dans le
	 * même ordre.
	 */
	private static function lockForRewrite(SubscriptionPaymentModel $mSubscriptionPayment): \Collection {

		return $mSubscriptionPayment
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Les échéances que le producteur a notées réglées, repliées sous leur date dans le tableau
	 * Échéances de l'onglet (`getModesByProducer()`), la dernière notée en tête. Elles se lisent avec
	 * ce qu'`acceptUnpay()` interroge, pour la roue qui annule, et la date de réception que porte le
	 * règlement de leur ligne de cagnotte (`wallet`).
	 */
	public static function getPaidByProducer(Producer $eProducer): \Collection {

		$eProducer->expects(['id']);

		$selection = self::getForPaySelection();
		$selection['wallet']['payment'][] = 'paidAt';
		$selection['subscription']['customerProducer'] = ['structure', 'firstName', 'lastName', 'name'];
		$selection['subscription']['contract'][] = 'name';

		return SubscriptionPayment::model()
			->select($selection)
			->whereSubscription('IN', new SubscriptionModel()
				->select('id')
				->whereContract('IN', new ContractModel()->select('id')->whereProducer($eProducer)->getSql('t'))
				->getSql())
			->wherePaidAt('!=', NULL)
			->sort(['paidAt' => SORT_DESC, 'id' => SORT_DESC])
			->getCollection();

	}

	/** La somme de ces échéances notées réglées, en tête de la page d'une échéance (`getDateFigures()`). */
	public static function getAmountPaid(\Collection $cSubscriptionPaymentPaid): float {
		return SubscriptionLib::getAmountSum(...array_values($cSubscriptionPaymentPaid->getColumn('amount')));
	}

	/**
	 * Les échéances du rattachement à la date `$date`, pour la page de cette échéance : celles des
	 * contrats du rattachement qui demandent un montant, réglées ou à régler, ou dont le chèque reste à
	 * rendre (`isOnDatePage()`). Elles se lisent avec ce que `assertPay()` et `assertUnpay()` interrogent,
	 * et la date de réception que porte le règlement de la ligne de cagnotte (`wallet`). Celles à régler
	 * d'abord, puis par adhérent.
	 *
	 * Sous `$withPostponed`, aussi celles reportées depuis cette date sur une échéance suivante
	 * (`postpone()`), que la page dit « Reportée au » sans les compter : la date du report les porte.
	 */
	public static function getByDate(Producer $eProducer, string $date, bool $withPostponed = FALSE): \Collection {

		$cSubscription = self::getSubscriptionsForDates($eProducer);

		if($cSubscription->empty()) {
			return new \Collection();
		}

		$selection = self::getForPaySelection();
		$selection['wallet']['payment'][] = 'paidAt';
		$selection['subscription']['customerProducer'] = ['structure', 'firstName', 'lastName', 'name'];
		$selection['subscription']['contract'][] = 'name';

		$collator = \L::getCollator(TRUE);

		return SubscriptionPayment::model()
			->select($selection)
			->whereSubscription('IN', $cSubscription)
			->whereDueAt($date, if: $withPostponed === FALSE)
			->or(
				fn() => $this->whereDueAt($date),
				fn() => $this->wherePostponedFrom($date),
				if: $withPostponed
			)
			->getCollection(NULL, NULL, 'id')
			->find(fn(SubscriptionPayment $eSubscriptionPayment) => self::isOnDatePage($eSubscriptionPayment))
			->sort(fn(SubscriptionPayment $e1, SubscriptionPayment $e2) => (
				(($e1['paidAt'] !== NULL) <=> ($e2['paidAt'] !== NULL)) ?:
				$collator->compare($e1['subscription']['customerProducer']->getName(), $e2['subscription']['customerProducer']->getName()) ?:
				($e1['id'] <=> $e2['id'])
			));

	}

	/**
	 * Les dates d'échéance du rattachement, dans l'ordre, chacune avec le nombre de ses échéances
	 * (`count`) et de celles réglées (`paid`), sur la population de la page d'une échéance
	 * (`getByDate()`) : le menu « Voir une échéance » n'ouvre que des pages qui existent. Une date qui ne porte
	 * que des chèques à rendre a sa page, et compte zéro échéance.
	 * `withYear` dit qu'elle tombe une autre année que celle d'aujourd'hui.
	 *
	 * @return array<string, array{count: int, paid: int, withYear: bool}>
	 */
	public static function getDatesByProducer(Producer $eProducer): array {

		$cSubscription = self::getSubscriptionsForDates($eProducer);

		if($cSubscription->empty()) {
			return [];
		}

		$cSubscriptionPayment = SubscriptionPayment::model()
			->select([
				'dueAt', 'paidAt', 'amount', 'amountCalled', 'checkReceivedAt',
				'subscription' => ['paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']]
			])
			->whereSubscription('IN', $cSubscription)
			->sort(['dueAt' => SORT_ASC])
			->getCollection()
			->find(fn(SubscriptionPayment $eSubscriptionPayment) => self::isOnDatePage($eSubscriptionPayment));

		$today = \Clock::date();
		$dates = [];

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			$dates[$eSubscriptionPayment['dueAt']] ??= [
				'count' => 0,
				'paid' => 0,
				'withYear' => DistributionLib::isOutsideYear($eSubscriptionPayment['dueAt'], $today)
			];

			if($eSubscriptionPayment->isCheckToReturn()) {
				continue;
			}

			$dates[$eSubscriptionPayment['dueAt']]['count']++;

			if($eSubscriptionPayment['paidAt'] !== NULL) {
				$dates[$eSubscriptionPayment['dueAt']]['paid']++;
			}

		}

		return $dates;

	}

	/**
	 * La date que « Imprimer le pointage » imprime depuis l'onglet, parmi celles de
	 * `getDatesByProducer()` : la dernière arrivée, celle dont le producteur reçoit les règlements,
	 * à défaut la première à venir. `NULL` sans échéance.
	 *
	 * @param array<string, array{count: int, paid: int, withYear: bool}> $dates
	 */
	public static function getPdfDate(array $dates): ?string {

		$today = \Clock::date();

		$arrived = array_filter(array_keys($dates), fn(string $date) => $date <= $today);

		if($arrived !== []) {
			return max($arrived);
		}

		return array_key_first($dates);

	}

	/**
	 * Les souscriptions dont la page d'une échéance lit les échéances : celles des contrats du
	 * rattachement, comme l'onglet Règlements (`SubscriptionLib::selectByProducer()`). Ce sont elles
	 * qui bornent la date de l'adresse au rattachement.
	 */
	private static function getSubscriptionsForDates(Producer $eProducer): \Collection {

		$eProducer->expects(['id']);

		return SubscriptionLib::selectByProducer($eProducer)
			->select('id')
			->getCollection();

	}

	/**
	 * Une échéance réglée paraît sur la page de sa date quel que soit le mode, puisque l'argent a été
	 * reçu. Une échéance à régler n'y paraît que sous l'échéancier, seul mode où elle se note réglée :
	 * ailleurs, c'est la vente ou la facture qui reste due (`getDueByProducer()`). À zéro, elle n'y paraît que pour son
	 * chèque à rendre (`SubscriptionPayment::isShown()`).
	 */
	private static function isOnDatePage(SubscriptionPayment $eSubscriptionPayment): bool {

		return (
			$eSubscriptionPayment->isShown() and
			(
				$eSubscriptionPayment['paidAt'] !== NULL or
				Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eSubscriptionPayment['subscription'])[0])
			)
		);

	}

	/**
	 * Les échéances réglées, puis celles à régler, dans l'ordre de `$cSubscriptionPayment`.
	 *
	 * @return array{\Collection, \Collection}
	 */
	public static function splitByPaid(\Collection $cSubscriptionPayment): array {

		return [
			$cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] !== NULL),
			$cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] === NULL)
		];

	}

	/**
	 * Les chiffres de la page d'une échéance, lus sur ses échéances (`getByDate()`) : ce qui reste à
	 * régler et ce qui est réglé, en nombre et en somme ; `late`, les jours de retard d'une date passée
	 * qui attend encore un règlement ou un chèque, zéro sinon ; `contracts`, le nombre de contrats de la date, qui
	 * décide si le contrat se dit sous chaque adhérent ; `checkOnly`, vrai quand toutes ses échéances sont au chèque,
	 * comme pour une date de l'onglet (`getScheduledMode()`).
	 *
	 * Ce qui reste à régler se dit aussi par l'état du chèque, que la page lit quand elle ne montre que
	 * les chèques : `received` et `remaining`, les chèques reçus et ceux à remettre, en somme et en nombre
	 * (`receivedCount`, `remainingCount`), et `postponed`, les échéances reportées depuis cette date, que
	 * les autres chiffres ne comptent pas, avec `postponedAt`, la date du report quand elles l'ont toutes.
	 *
	 * Un chèque reçu qui dépasse son échéance se compte à part, à ce qu'il vaut : `toReplace`, sur une échéance qui
	 * demande encore un montant et reste donc à régler, et `toReturn`, sur une échéance à zéro, que rien d'autre ne
	 * compte, ou réglée à un autre moyen (`toReplaceCount`, `toReturnCount`). Une fois réglées, `credited` est la somme
	 * de ce que leurs règlements ont apporté, chèques déposés au-dessus de leur échéance compris, quand `paid` est celle
	 * des échéances.
	 *
	 * @return array{due: float, dueCount: int, paid: float, paidCount: int, credited: float, late: int, contracts: int, checkOnly: bool, received: float, receivedCount: int, remaining: float, remainingCount: int, toReplace: float, toReplaceCount: int, toReturn: float, toReturnCount: int, postponed: float, postponedCount: int, postponedAt: ?string}
	 */
	public static function getDateFigures(\Collection $cSubscriptionPayment, string $date): array {

		$cSubscriptionPaymentPostponed = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['dueAt'] !== $date);
		$cSubscriptionPaymentDated = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['dueAt'] === $date);

		[$cSubscriptionPaymentPaid, $cSubscriptionPaymentUnpaid] = self::splitByPaid($cSubscriptionPaymentDated);

		$cSubscriptionPaymentDue = self::findDue($cSubscriptionPaymentUnpaid);
		$cSubscriptionPaymentToReturn = $cSubscriptionPaymentDated->find(fn(SubscriptionPayment $eSubscriptionPayment) => (
			$eSubscriptionPayment->isCheckToReturn() or
			$eSubscriptionPayment->isCheckKept()
		));
		$cSubscriptionPaymentToReplace = $cSubscriptionPaymentDue->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckExceeding());
		$cSubscriptionPaymentReceived = $cSubscriptionPaymentDue->find(fn(SubscriptionPayment $eSubscriptionPayment) => (
			$eSubscriptionPayment['checkReceivedAt'] !== NULL and
			$eSubscriptionPayment->isCheckExceeding() === FALSE
		));
		$cSubscriptionPaymentRemaining = $cSubscriptionPaymentDue->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['checkReceivedAt'] === NULL);

		$today = \Clock::date();

		$late = ($cSubscriptionPaymentRemaining->notEmpty() and $date < $today)
			? (int)new \DateTime($date)->diff(new \DateTime($today))->days
			: 0;

		$contracts = $cSubscriptionPayment->getColumnCollection('subscription')->getColumnCollection('contract')->getIds();
		$postponedAt = array_values(array_unique($cSubscriptionPaymentPostponed->getColumn('dueAt')));

		$sum = fn(\Collection $c, string $property = 'amount') => SubscriptionLib::getAmountSum(...array_values($c->getColumn($property)));

		return [
			'due' => $sum($cSubscriptionPaymentDue),
			'dueCount' => $cSubscriptionPaymentDue->count(),
			'paid' => self::getAmountPaid($cSubscriptionPaymentPaid),
			'paidCount' => $cSubscriptionPaymentPaid->count(),
			'credited' => SubscriptionLib::getAmountSum(...array_values($cSubscriptionPaymentPaid->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->getCredited()))),
			'late' => $late,
			'contracts' => count(array_unique($contracts)),
			'checkOnly' => $cSubscriptionPaymentDated->contains(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['checkExpected'] === FALSE) === FALSE,
			'received' => $sum($cSubscriptionPaymentReceived),
			'receivedCount' => $cSubscriptionPaymentReceived->count(),
			'remaining' => $sum($cSubscriptionPaymentRemaining),
			'remainingCount' => $cSubscriptionPaymentRemaining->count(),
			'toReplace' => $sum($cSubscriptionPaymentToReplace, 'amountCalled'),
			'toReplaceCount' => $cSubscriptionPaymentToReplace->count(),
			'toReturn' => $sum($cSubscriptionPaymentToReturn, 'amountCalled'),
			'toReturnCount' => $cSubscriptionPaymentToReturn->count(),
			'postponed' => $sum($cSubscriptionPaymentPostponed),
			'postponedCount' => $cSubscriptionPaymentPostponed->count(),
			'postponedAt' => (count($postponedAt) === 1) ? $postponedAt[0] : NULL
		];

	}

	/**
	 * Le filtre par moyen de la page d'une échéance et de son pointage imprimé : les moyens de la date
	 * (`getDateMethods()`), le moyen demandé parmi eux, vide sous « Toutes » comme pour un moyen que la
	 * date ne connait pas, et les échéances de ce moyen. Rend `[$cMethod, $eMethod, $cSubscriptionPayment]`.
	 */
	public static function filterByMethod(Producer $eProducer, \Collection $cSubscriptionPayment, ?int $method): array {

		self::fillMethodsByProducer($eProducer, $cSubscriptionPayment);
		self::fillChecks($cSubscriptionPayment);

		$cMethod = self::getDateMethods($eProducer, $cSubscriptionPayment);
		$eMethod = $cMethod->get($method, new \payment\Method());

		$cSubscriptionPaymentFiltered = $eMethod->empty()
			? $cSubscriptionPayment
			: $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['eMethod']->is($eMethod));

		return [$cMethod, $eMethod, $cSubscriptionPaymentFiltered];

	}

	/**
	 * Les moyens des échéances de la page d'une échéance, pour son filtre : celui de leur règlement, ou
	 * celui qu'elles attendent (`fillChecks()`), parmi les moyens du producteur
	 * (`fillMethodsByProducer()`), chacun avec `count`, son nombre d'échéances. Une échéance réglée à un
	 * moyen que le producteur n'offre plus ne compte que sous « Toutes ».
	 */
	public static function getDateMethods(Producer $eProducer, \Collection $cSubscriptionPayment): \Collection {

		$eProducer->expects(['cPaymentMethodPay']);

		$counts = [];

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			$eMethod = $eSubscriptionPayment['eMethod'];

			if($eMethod->notEmpty()) {
				$counts[$eMethod['id']] ??= 0;
				$counts[$eMethod['id']]++;
			}

		}

		$cMethod = $eProducer['cPaymentMethodPay']->find(fn(\payment\Method $eMethod) => array_key_exists($eMethod['id'], $counts));

		foreach($cMethod as $eMethod) {
			$eMethod['count'] = $counts[$eMethod['id']];
		}

		return $cMethod;

	}

	/**
	 * Les moyens que chacune de ces échéances accepte (`getMethodsByPay()`), pour le panneau de
	 * « Marquer réglées » : le lot se note à un seul moyen, que `payCollection()` rejuge sur chacune.
	 */
	public static function getMethodsByPayCollection(\Collection $cSubscriptionPayment): \Collection {

		$cMethod = NULL;

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			$cMethodPay = self::getMethodsByPay($eSubscriptionPayment);

			$cMethod = ($cMethod === NULL)
				? $cMethodPay
				: $cMethod->find(fn(\payment\Method $eMethod) => $cMethodPay->offsetExists($eMethod['id']));

		}

		return $cMethod ?? new \Collection();

	}

	/**
	 * Le moyen que le panneau de « Marquer réglées » coche d'avance, parmi `$cMethod`, ceux que toutes
	 * les échéances acceptent (`getMethodsByPayCollection()`) : celui de chacune (`getMethodDefault()`) quand il
	 * est le même pour toutes, sinon le seul moyen proposé, sinon aucun. Deux contrats aux défauts différents
	 * laissent le producteur choisir.
	 */
	public static function getMethodDefaultByPayCollection(\Collection $cSubscriptionPayment, \Collection $cMethod): \payment\Method {

		$eMethodDefault = NULL;

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			$eMethod = self::getMethodDefault($eSubscriptionPayment, self::getMethodsByPay($eSubscriptionPayment));

			if($eMethodDefault === NULL) {
				$eMethodDefault = $eMethod;
			} else if($eMethodDefault->is($eMethod) === FALSE) {
				$eMethodDefault = new \payment\Method();
			}

		}

		if($eMethodDefault !== NULL and $eMethodDefault->notEmpty() and $cMethod->offsetExists($eMethodDefault['id'])) {
			return $cMethod[$eMethodDefault['id']];
		}

		return ($cMethod->count() === 1) ? $cMethod->first() : new \payment\Method();

	}

	/**
	 * Ce que donnera sur le montant et l'échéancier la formule que porte `$eSubscription` (`unitPrice`
	 * et `number`), face à celle de la base, sans rien écrire : le même partage que
	 * `recalculateBySubscriptions()`, échéance du reste dû comprise (`createRemaining()`). Le montant
	 * est celui du contrat seul : ce que l'ancien produit laisse à régler ou a réglé en trop, que
	 * l'échéancier partage aussi, est dans `carried` (`getCarried()`). Sans échéancier, la collection
	 * est vide.
	 *
	 * @return array{amountBefore: float, amount: float, amountGap: float, carried: float, cSubscriptionPayment: \Collection}
	 */
	public static function getProductChanges(Subscription $eSubscription): array {

		$eSubscription->expects(['id', 'product', 'unitPrice', 'number', 'parts']);

		$id = $eSubscription['id'];

		[$cSubscription, $cSubscriptionPayment, $carried] = self::getForAmounts(new \Collection([$id => $eSubscription]));

		$eSubscriptionBefore = $cSubscription[$id];

		$eSubscriptionAfter = clone $eSubscriptionBefore;
		$eSubscriptionAfter['unitPrice'] = $eSubscription['unitPrice'];
		$eSubscriptionAfter['number'] = $eSubscription['number'];

		SubscriptionLib::fillAmounts($eSubscriptionAfter, $eSubscriptionAfter['keptInContract'], $eSubscriptionAfter['absentInContract']);

		$amountBefore = round($eSubscriptionBefore['amount'], 2);
		$amount = round($eSubscriptionAfter['amount'], 2);

		$amountCarried = 0.0;
		$cSubscriptionPaymentPlanned = new \Collection();

		if(Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eSubscriptionAfter)[0])) {

			$amountCarried = self::getCarried($eSubscriptionBefore);

			// `find()` clone chaque échéance : le partage se pose sur les copies, et les montants écrits
			// restent sur les originaux pour la comparaison.
			$cSubscriptionPaymentShared = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['subscription']->is($eSubscription));
			$amountRemaining = 0.0;

			// La même formule enregistrée de nouveau n'écrit rien (`SubscriptionLib::update()`) : ses
			// échéances s'annoncent telles qu'elles sont écrites, même là où le partage du jour en
			// rendrait d'autres.
			if(
				$eSubscription['product']->is($eSubscriptionBefore['product']) === FALSE or
				$eSubscription['parts'] !== $eSubscriptionBefore['parts']
			) {
				$amountRemaining = self::getAmountRemaining($eSubscriptionAfter, $cSubscriptionPaymentShared, $carried[$id]);
				self::fillAmounts($eSubscriptionAfter, $cSubscriptionPaymentShared, $carried[$id]);
			}

			foreach($cSubscriptionPaymentShared as $eSubscriptionPaymentShared) {

				$eSubscriptionPaymentShared['amountBefore'] = $cSubscriptionPayment[$eSubscriptionPaymentShared['id']]['amount'];

				if($eSubscriptionPaymentShared['amountBefore'] > 0 or $eSubscriptionPaymentShared['amount'] > 0) {
					$cSubscriptionPaymentPlanned[] = $eSubscriptionPaymentShared;
				}

			}

			if($amountRemaining > 0) {
				$cSubscriptionPaymentPlanned[] = new SubscriptionPayment([
					'dueAt' => \Clock::date(),
					'amount' => $amountRemaining,
					'amountCalled' => $amountRemaining,
					'amountBefore' => $amountRemaining,
					'paidAt' => NULL,
					'checkReceivedAt' => NULL
				]);
			}

			$cSubscriptionPaymentPlanned->sort(['dueAt' => SORT_ASC]);

		}

		return [
			'amountBefore' => $amountBefore,
			'amount' => $amount,
			'amountGap' => round(SubscriptionLib::getAmountSum($amount, -$amountBefore), 2),
			'carried' => $amountCarried,
			'checkExpected' => self::isCheckExpected($eSubscription),
			'cSubscriptionPayment' => $cSubscriptionPaymentPlanned
		];

	}

	/**
	 * Parmi les échéances d'une souscription, celles qui demandent un montant, que le document
	 * d'engagement imprime. Une échéance que la déduction de toutes les dates a ramenée à zéro reste en
	 * base, où elle reprend un montant si un geste fait remonter celui de la souscription, et rien ne se
	 * demande pour zéro (arbitrage du 10/10).
	 */
	public static function findDue(\Collection $cSubscriptionPayment): \Collection {

		return $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['amount'] > 0);

	}

	/**
	 * Celles que la fiche et Mon espace montrent : celles qui demandent un montant (`findDue()`), et celles à zéro dont
	 * le producteur a encore le chèque (`SubscriptionPayment::isShown()`).
	 */
	public static function findShown(\Collection $cSubscriptionPayment): \Collection {

		return $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isShown());

	}

	/** Celles dont le chèque reçu est à remplacer ou à rendre (`SubscriptionPayment::isCheckExceeding()`). */
	public static function findExceeding(\Collection $cSubscriptionPayment): \Collection {

		return $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckExceeding());

	}

	/**
	 * Les moyens qu'un crédit de cagnotte noté à la main accepte : ceux de la structure productrice
	 * qu'un crédit de cagnotte accepte (`MethodLib::getForWallet()`, actifs et hors cagnotte), sans les
	 * moyens en ligne. Un paiement en ligne naît de la transaction du prestataire, jamais d'une
	 * saisie : un règlement noté « en ligne » dirait qu'il est passé par un chemin qu'il n'a pas pris.
	 * Ni l'effet de commerce, que l'AMAP n'accepte pas.
	 */
	public static function getMethods(\structure\Structure $eStructure): \Collection {

		return \payment\MethodLib::getForWallet($eStructure)->find(fn(\payment\Method $eMethod) => (
			$eMethod->isOnline() === FALSE and
			self::isMethodAccepted($eMethod)
		));

	}

	/**
	 * Le moyen qu'une AMAP accepte, pour un contrat, un crédit de cagnotte ou une adhésion. L'effet de
	 * commerce est un règlement entre professionnels : un adhérent ne paie jamais ainsi.
	 */
	public static function isMethodAccepted(\payment\Method $eMethod): bool {

		return $eMethod['fqn'] !== \payment\MethodLib::BILL_EXCHANGE;

	}

	/**
	 * Une souscription a un échéancier quand elle se règle par l'échéancier, selon son mode effectif,
	 * et que son contrat pose des échéances (`Contract::hasPaymentSchedule()`). La cagnotte libre se
	 * débite à chaque distribution livrée et ne connaît pas d'échéance, ni le règlement à chaque
	 * distribution, ni la facture.
	 *
	 * Sur un contrat sans échéances, l'unique échéance tombe au jour de la signature et porte le
	 * montant de la saison, que la fiche donne déjà en tête : la lister ne dirait rien de plus que la
	 * phrase du mode.
	 */
	public static function isScheduled(Subscription $eSubscription): bool {

		$eSubscription->expects(['contract' => ['paymentMode', 'paymentDates']]);

		return (
			Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eSubscription)[0]) and
			$eSubscription['contract']->hasPaymentSchedule()
		);

	}

	/**
	 * La fiche de la souscription liste ses échéances quand elle a un échéancier (`isScheduled()`), et
	 * sous le mode de l'échéancier même quand il n'y en a qu'une : chaque ligne y dit si le producteur
	 * l'a notée réglée, ce que la phrase du mode ne dit pas.
	 */
	public static function isListed(Subscription $eSubscription): bool {

		return (
			self::isScheduled($eSubscription) or
			Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eSubscription)[0])
		);

	}

	/**
	 * Ce que chaque adhérent doit au producteur sur les contrats de ce rattachement, en deux parts :
	 * ce qui est à encaisser, sur ce qui est déjà livré ou arrivé, et ce qui reste à venir sur la saison.
	 * L'onglet Règlements (`getCustomersByProducer()`) et l'historique d'un adhérent
	 * (`getUpcomingByCustomer()`) le lisent ici. Le mode se lit sur chaque souscription
	 * (`SubscriptionLib::getPaymentMode()`).
	 *
	 * À encaisser, par pièce :
	 * - `sale`, réglé à chaque distribution : les ventes livrées au plus tard aujourd'hui qui restent à
	 *   régler, en entier sans règlement, pour ce qui en reste dû réglées en partie
	 *   (`SaleLib::getOwedBySubscriptions()`, que le bilan du contrat lit aussi) ;
	 * - `invoice`, sur facture : les factures émises qui restent à régler, de la même façon, un brouillon
	 *   ne se réglant pas. Une livraison par la cagnotte que porte une facture émise s'y règle aussi, la
	 *   cagnotte ne débitant plus sa vente (décision du 2026-12-22) ;
	 * - `scheduled`, par l'échéancier : les échéances arrivées que le producteur n'a pas notées réglées
	 *   (`pay()`) ;
	 * - `wallet`, par la cagnotte : ce que le solde ne couvre pas des ventes livrées impayées
	 *   (`walletOwed`), compté sur toute la fiche (décision du 19/10).
	 * Seules les lignes de l'AMAP comptent, et une pièce qui en porte plusieurs, d'une ou de deux
	 * souscriptions de l'adhérent, se dit une fois avec leur somme (`owed`).
	 *
	 * À venir, par mode (`dueAmounts`) :
	 * - `sale` et `invoice` : ce qui reste à livrer, plus, sur facture, les livraisons qu'aucune facture
	 *   émise ne porte encore, puisque rien ne s'encaisse avant la facture (décision du 18/10), celles d'une
	 *   cagnotte comprises quand leur vente se facture (décision du 2026-12-24) ;
	 * - `scheduled` : les échéances à venir ;
	 * - `wallet`, par la cagnotte : ce qui manque au solde pour la fin de la saison (`missingSeason`,
	 *   `WalletLib::fillCoverageByCustomers()`), moins ce qui est déjà à encaisser.
	 *
	 * Ce qui reste à livrer se compte comme il se facturera. Réglé date par date, chaque vente porte
	 * le prix d'une distribution au centime (`amountDistributionShown`), et le reste est ce prix fois
	 * les distributions facturées que la souscription n'a pas encore livrées. Réglé sur la saison, sur
	 * facture, c'est le montant de la souscription au centime, celui des échéances
	 * (`getAmountPlanned()`), moins ce qu'elle a livré. Une commande par date n'a pas de prix de la
	 * distribution et suit la seconde forme. Le livré s'arrête avant aujourd'hui
	 * (`SubscriptionDistributionLib::fillDeliveredBySubscriptions()`) : une ligne livrée aujourd'hui y
	 * compte encore, et son prix en sort ici, pour qu'elle ne se compte qu'une fois, à encaisser.
	 * La cagnotte se débite aussi date par date, et ses montants le sont déjà.
	 * Le montant d'une ligne de vente est celui que la facture porterait, remise déduite
	 * (`netPriceIncludingVat`), et seule la ligne de la souscription compte : une vente réunit les
	 * contrats d'un même producteur à une date.
	 *
	 * Rend une fiche par adhérent du rattachement, indexée par identifiant et dans l'ordre des
	 * souscriptions : `$eCustomerOnly` la borne à une fiche, pour qui n'en lit qu'une. Chaque fiche porte
	 * `cSubscription`, ses souscriptions, dont la première mène à l'adhérent, et `contractNames`, le nom de
	 * ses contrats ; pour l'encaissement `cSaleOwed` et `cInvoiceOwed`, ses pièces à régler indexées par
	 * identifiant, chacune avec son `owed`, `saleOwed`, la somme des ventes, `eDistributionSheet`, la
	 * distribution de la dernière vente, dont la feuille règle aussi les précédentes de toutes ses
	 * souscriptions réglées à la distribution, par la même population, le reste d'une vente réglée en
	 * partie compris (`SaleLib::fillSheetSales()`), `cSubscriptionPayment`, ses échéances arrivées,
	 * `walletOwed`, et `cashTotal` ; `cSubscriptionPaymentUpcoming`, ses échéances à venir sous
	 * l'échéancier, dans l'ordre des dates ; pour l'à venir `dueAmounts`, `dueTotal` et `dueScheduledAt`, la
	 * prochaine échéance de chaque mode, `NULL` sans échéance posée. Les échéances se lisent sous tout
	 * mode qui en pose (`isScheduled()`), mais ne font le montant que sous l'échéancier.
	 *
	 * Chaque fiche porte aussi `toInvoice`, ce que valent ses livraisons sur facture dont l'écran de
	 * facturation propose la vente (`getSalesToInvoice()`), et `toInvoiceDates`, leurs dates de livraison
	 * par contrat et par rythme, puis `scheduledNextAt`, la prochaine échéance à venir par mode, que
	 * `dueScheduledAt` ne garde que pour un mode qui a encore un montant. Chaque souscription porte son
	 * mode effectif (`paymentModeEffective`, `invoicingEffective`), et `pending`, vrai quand elle a une
	 * pièce à régler, une livraison à facturer, une échéance à régler, arrivée ou à venir, ou un chèque à
	 * remplacer ou à rendre.
	 */
	private static function getDueByProducer(Producer $eProducer, \selling\Customer $eCustomerOnly = new \selling\Customer()): \Collection {

		$today = \Clock::date();

		$cSubscription = SubscriptionLib::selectByProducer($eProducer)
			->select([
				'id', 'status', 'endAt', 'shopPoint', 'unitPrice', 'number', 'paymentMode', 'invoicing',
				'customer' => ['firstName', 'lastName', 'name', 'status'],
				'customerProducer' => ['type', 'destination', 'firstName', 'lastName', 'name'],
				'contract' => ['name', 'producer' => ['producer'], 'profile', 'absence', 'paymentMode', 'invoicing', 'paymentDates', 'paymentMethods', 'paymentMethodDefault']
			])
			->whereCustomerProducer($eCustomerOnly, if: $eCustomerOnly->notEmpty())
			->getCollection(NULL, NULL, 'id');

		SubscriptionDistributionLib::fillAmountsBySubscriptions($cSubscription);
		SubscriptionDistributionLib::fillDeliveredBySubscriptions($cSubscription);

		$cCustomer = new \Collection();
		$amounts = [];
		$cSubscriptionScheduled = new \Collection();

		foreach($cSubscription as $eSubscription) {

			$customer = $eSubscription['customerProducer']['id'];

			if($cCustomer->offsetExists($customer) === FALSE) {

				$eCustomer = $eSubscription['customerProducer'];
				$eCustomer['cSubscription'] = new \Collection();
				$eCustomer['cSaleOwed'] = new \Collection();
				$eCustomer['cInvoiceOwed'] = new \Collection();
				$eCustomer['cSubscriptionPayment'] = new \Collection();
				$eCustomer['cSubscriptionPaymentUpcoming'] = new \Collection();
				$eCustomer['walletOwed'] = 0.0;
				$eCustomer['toInvoice'] = 0.0;
				$eCustomer['toInvoiceDates'] = [];

				$cCustomer[$customer] = $eCustomer;
				$amounts[$customer] = array_fill_keys(self::DUE_MODES, 0.0);

			}

			$cCustomer[$customer]['cSubscription'][$eSubscription['id']] = $eSubscription;

			[$eSubscription['paymentModeEffective'], $eSubscription['invoicingEffective']] = SubscriptionLib::getPaymentMode($eSubscription);
			$eSubscription['pending'] = FALSE;

			$eSubscription['dueMode'] = match($eSubscription['paymentModeEffective']) {
				Contract::SALE => 'sale',
				Contract::INVOICE => 'invoice',
				Contract::SCHEDULE => 'scheduled',
				Contract::WALLET => 'wallet'
			};

			if($eSubscription['dueMode'] === 'sale' and $eSubscription['amountDistribution'] !== NULL) {
				$eSubscription['dueAmount'] = SubscriptionLib::getAmountByDistributions($eSubscription['amountDistributionShown'], $eSubscription['billedDistributions'] - $eSubscription['delivered']);
			} else if($eSubscription['dueMode'] === 'sale' or $eSubscription['dueMode'] === 'invoice') {
				$eSubscription['dueAmount'] = SubscriptionLib::getAmountSum(self::getAmountPlanned($eSubscription['amount']), -$eSubscription['deliveredAmount']);
			} else {
				$eSubscription['dueAmount'] = 0.0;
			}

			// Les échéances se lisent sous tout mode qui en pose, pour leur date ; elles ne font le
			// montant que sous l'échéancier, plus bas.
			if($eSubscription['dueMode'] === 'scheduled' or self::isScheduled($eSubscription)) {
				$cSubscriptionScheduled[$eSubscription['id']] = $eSubscription;
			}

		}

		$cItemOwed = SaleLib::getOwedBySubscriptions($cSubscription);
		$salesToInvoice = self::getSalesToInvoice($eProducer, $cItemOwed);

		foreach($cItemOwed as $eItem) {

			$eSubscription = $cSubscription[$eItem['subscription']['id']];

			// Une ligne livrée aujourd'hui compte encore en entier dans le reste à livrer, qui s'arrête
			// avant aujourd'hui : son prix en sort, et ce qu'elle doit se compte comme celui des autres. Par la
			// cagnotte, ce reste se compte sur le solde de la fiche, plus bas.
			if($eItem['deliveredAt'] === $today and $eSubscription['dueMode'] !== 'wallet') {
				$eSubscription['dueAmount'] = SubscriptionLib::getAmountSum($eSubscription['dueAmount'], -$eItem['netPriceIncludingVat']);
			}

			// Sur facture, une livraison qu'aucune facture émise ne porte reste à venir en entier. Elle n'est
			// à facturer que si l'écran de facturation propose sa vente (`getSalesToInvoice()`). Celle d'une
			// cagnotte se facture avec le contrat qui partage sa vente, dont c'est la période.
			if($eItem['ePayer']->empty()) {

				$eSubscription['dueAmount'] = SubscriptionLib::getAmountSum($eSubscription['dueAmount'], $eItem['uninvoiced']);

				if(isset($salesToInvoice[$eItem['sale']['id']])) {

					$eCustomer = $cCustomer[$eSubscription['customerProducer']['id']];
					$eCustomer['toInvoice'] = SubscriptionLib::getAmountSum($eCustomer['toInvoice'], $eItem['uninvoiced']);

					if($eSubscription['dueMode'] === 'invoice') {
						$eCustomer['toInvoiceDates'][$eSubscription['contract']['id']][$eSubscription['invoicingEffective']][] = $eItem['deliveredAt'];
					}

					$eSubscription['pending'] = TRUE;

				}

				continue;

			}

			if($eItem['owed'] !== NULL) {
				self::addOwed($cCustomer[$eSubscription['customerProducer']['id']], $eItem['ePayer'], $eSubscription, $eItem['owed']);
				$eSubscription['pending'] = TRUE;
			}

		}

		$scheduledNextAt = [];

		if($cSubscriptionScheduled->notEmpty()) {

			$cSubscriptionPayment = SubscriptionPayment::model()
				->select(['id', 'subscription', 'dueAt', 'postponedFrom', 'amount', 'amountCalled', 'paidAt', 'checkReceivedAt', 'checkReceivedBy'])
				->whereSubscription('IN', $cSubscriptionScheduled)
				->wherePaidAt(NULL)
				->sort(['dueAt' => SORT_ASC, 'id' => SORT_ASC])
				->getCollection();

			foreach(self::findShown($cSubscriptionPayment) as $eSubscriptionPayment) {

				$eSubscription = $cSubscription[$eSubscriptionPayment['subscription']['id']];
				$mode = $eSubscription['dueMode'];

				// Seule une échéance de l'échéancier se note réglée : sous les autres modes,
				// une échéance passée ne dit plus rien, et c'est la vente ou la facture qui reste due.
				if($mode !== 'scheduled' and $eSubscriptionPayment['dueAt'] < $today) {
					continue;
				}

				$customer = $eSubscription['customerProducer']['id'];

				// Sous l'échéancier, une échéance arrivée est à encaisser, où le producteur la coche.
				if($mode === 'scheduled' and $eSubscriptionPayment['dueAt'] <= $today) {
					$eSubscriptionPayment['subscription'] = $eSubscription;
					$cCustomer[$customer]['cSubscriptionPayment'][$eSubscriptionPayment['id']] = $eSubscriptionPayment;
					$eSubscription['pending'] = TRUE;
					continue;
				}

				// À la distribution ou sur facture, ce qui est dû est la vente ou la facture elle-même :
				// l'échéance n'en donne que la date, et son montant compterait la même somme deux fois.
				if($mode === 'scheduled') {
					$eSubscription['dueAmount'] = SubscriptionLib::getAmountSum($eSubscription['dueAmount'], $eSubscriptionPayment['amount']);
					$eSubscriptionPayment['subscription'] = $eSubscription;
					$cCustomer[$customer]['cSubscriptionPaymentUpcoming'][$eSubscriptionPayment['id']] = $eSubscriptionPayment;

					// Une souscription résiliée reste dans l'onglet tant qu'une échéance s'y règle, comme sur la page
					// de cette échéance (`getByDate()`), ou qu'un chèque s'y rend (`findShown()`).
					$eSubscription['pending'] = TRUE;

				}

				if($eSubscriptionPayment['amount'] > 0.0) {
					$scheduledNextAt[$customer][$mode] ??= $eSubscriptionPayment['dueAt'];
				}

			}

		}

		foreach($cSubscription as $eSubscription) {

			$customer = $eSubscription['customerProducer']['id'];

			// Par la cagnotte, `dueAmount` ne porte que ce qu'une facture demandera
			$mode = ($eSubscription['dueMode'] === 'wallet') ? 'invoice' : $eSubscription['dueMode'];

			$amounts[$customer][$mode] = SubscriptionLib::getAmountSum($amounts[$customer][$mode], $eSubscription['dueAmount']);

		}

		foreach($eProducer['cCustomerWallet'] as $customer => $eCustomerWallet) {

			// Le solde libre règle d'abord le déjà livré : ce qu'il n'en couvre pas est à encaisser, le reste
			// du manque jusqu'à la fin des contrats est à venir. Les ventes de l'échéancier n'y sont pas, ses échéances
			// arrivées étant déjà à encaisser.
			if($cCustomer->offsetExists($customer)) {
				$cCustomer[$customer]['walletOwed'] = $eCustomerWallet['owed'];
				$amounts[$customer]['wallet'] = round($eCustomerWallet['missingSeason'] - $cCustomer[$customer]['walletOwed'], 2);
			}

		}

		// La feuille de la dernière vente à régler de chaque adhérent : une distribution par date (UNIQUE).
		$shopDates = [];

		foreach($cCustomer as $customer => $eCustomer) {

			$eCustomer['dueAmounts'] = array_filter($amounts[$customer], fn(float $amount) => $amount > 0.0);
			$eCustomer['dueTotal'] = SubscriptionLib::getAmountSum(...array_values($amounts[$customer]));
			$eCustomer['scheduledNextAt'] = ($scheduledNextAt[$customer] ?? []) + array_fill_keys(self::DUE_MODES, NULL);
			$eCustomer['dueScheduledAt'] = array_intersect_key($eCustomer['scheduledNextAt'], $eCustomer['dueAmounts']);
			$eCustomer['contractNames'] = array_values(array_unique($eCustomer['cSubscription']->makeArray(fn(Subscription $eSubscription) => $eSubscription['contract']['name'])));

			$eCustomer['cSaleOwed']->sort(['shopDate' => ['deliveryDate']]);
			$eCustomer['saleOwed'] = SubscriptionLib::getAmountSum(...array_values($eCustomer['cSaleOwed']->getColumn('owed')));
			$eCustomer['cashTotal'] = SubscriptionLib::getAmountSum(
				$eCustomer['saleOwed'],
				$eCustomer['walletOwed'],
				...array_values($eCustomer['cInvoiceOwed']->getColumn('owed')),
				...array_values($eCustomer['cSubscriptionPayment']->getColumn('amount'))
			);

			if($eCustomer['cSaleOwed']->notEmpty()) {
				$shopDates[] = $eCustomer['cSaleOwed']->last()['shopDate']['id'];
			}

		}

		$cDistribution = ($shopDates === []) ? new \Collection() : Distribution::model()
			->select(['id', 'shopDate'])
			->whereShopDate('IN', $shopDates)
			->getCollection(NULL, NULL, 'shopDate');

		foreach($cCustomer as $eCustomer) {
			$eCustomer['eDistributionSheet'] = $eCustomer['cSaleOwed']->empty() ? new Distribution() : $cDistribution[$eCustomer['cSaleOwed']->last()['shopDate']['id']];
		}

		return $cCustomer;

	}

	/**
	 * Les ventes de ces lignes que l'écran de facturation propose, en clé (`SaleLib::getInvoiceableBySales()`).
	 * La règle est celle de la facturation, qui la tient seule : elle écarte aussi une
	 * vente passée en comptabilité, une vente importée ou celle d'un client collectif, et une livraison
	 * qu'elle ne propose pas n'aurait aucune période à facturer. Seules les lignes qu'aucune facture
	 * émise ne porte (`ePayer` vide) peuvent être à facturer.
	 */
	private static function getSalesToInvoice(Producer $eProducer, \Collection $cItem): array {

		$sales = [];

		foreach($cItem as $eItem) {

			if($eItem['ePayer']->empty()) {
				$sales[$eItem['sale']['id']] = $eItem['sale']['id'];
			}

		}

		return SaleLib::getInvoiceableBySales($eProducer['producer'], array_values($sales));

	}

	/**
	 * Le mode que l'onglet Règlements montre, lu dans l'adresse, donc de n'importe qui : une valeur de
	 * `DUE_MODES` que le rattachement a (`getModesByProducer()`). Sans elle, l'onglet s'ouvre là où le
	 * producteur a à faire : le premier mode qui a un rang en retard, sinon le premier qui a un rang à
	 * régler (un groupe qui montre ses rangs et n'est pas à venir), sinon le premier de ses modes.
	 * `NULL` quand il n'en a aucun.
	 */
	public static function getModeFilter(?string $mode, array $modes): ?string {

		if(in_array($mode, self::DUE_MODES, TRUE) and array_key_exists($mode, $modes)) {
			return $mode;
		}

		return (
			array_find_key($modes, fn(array $content) => $content['late'] > 0) ??
			array_find_key($modes, fn(array $content) => array_any($content['groups'], fn(array $group) => ($group['rows'] !== [] and $group['quiet'] === FALSE))) ??
			array_key_first($modes)
		);

	}

	/**
	 * Le menu « Marquer réglée » des échéances : les moyens du producteur (`cPaymentMethodPay`), et
	 * sur chaque échéance ceux qu'elle accepte (`methods`), lus une fois pour toutes
	 * (`getMethodsByPay()` les relit au geste).
	 */
	public static function fillMethodsByProducer(Producer $eProducer, \Collection $cSubscriptionPayment): void {

		$eProducer->expects(['producer']);

		$eProducer['cPaymentMethodPay'] = self::getMethods($eProducer['producer']);

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			$eSubscriptionPayment['methods'] = self::findMethodsByPay($eProducer['cPaymentMethodPay'], $eSubscriptionPayment)->getIds();
		}

	}

	/**
	 * Les tableaux de l'onglet Règlements, un par mode de règlement du rattachement, dans l'ordre de son
	 * rail : `scheduled` (les échéances), `invoice` (sur facture), `wallet` (la cagnotte) et `sale` (à
	 * chaque distribution). Un mode paraît quand un contrat du rattachement le pose
	 * (`getModesByContracts()`) ou qu'un rang le porte, dérogation comprise. Au bureau
	 * (`$forCollective`), la cagnotte seule, qui ne lit ni les ventes, ni les factures, ni les échéances
	 * du producteur. Le rattachement porte ses cagnottes (`WalletLib::fillByProducer()`).
	 *
	 * Chaque mode porte `late`, le nombre de ses rangs en retard que le rail compte, `lateAmounts`, ce que
	 * ces rangs doivent, par fiche d'adhérent chez le producteur, et `groups`, ses groupes dans l'ordre de
	 * l'écran, chacun avec :
	 * - `type`, ce qu'il range, `alert` quand il est en retard, `lateDays` ses jours de retard quand il
	 *   est daté, et `quiet` quand il est à venir ;
	 * - `total`, ce qui reste à recevoir sur ses rangs, `NULL` quand il n'en dit pas ;
	 * - `rows`, ses rangs montrés, et `fold`, ceux repliés sous lui ;
	 * - `withContract`, vrai quand ses rangs n'ont pas tous les mêmes contrats, que chaque rang nomme
	 *   alors, et `contract`, les contrats de tous ses rangs quand le mode en a plusieurs, que sa tête dit
	 *   (`fillContracts()`).
	 * Ce que chaque mode ajoute est dit à sa lecture.
	 */
	public static function getModesByProducer(Producer $eProducer, bool $forCollective): array {

		$eProducer->expects(['id', 'producer', 'wallet', 'invoiced', 'cCustomerWallet', 'cCustomerRemaining']);

		if($forCollective) {
			return $eProducer['wallet'] ? ['wallet' => self::getWalletMode(WalletLib::sortForCollective($eProducer['cCustomerWallet']))] : [];
		}

		$cCustomer = self::getCustomersByProducer($eProducer, FALSE);

		$modes = [
			'scheduled' => self::getScheduledMode($eProducer, $cCustomer),
			'invoice' => self::getInvoiceMode($eProducer, $cCustomer),
			'wallet' => self::getWalletMode(self::getWalletsByProducer($eProducer)),
			'sale' => self::getSaleMode($eProducer, $cCustomer)
		];

		$modesContract = self::getModesByContracts($eProducer);

		return array_filter($modes, fn(array $mode, string $name) => ($mode['groups'] !== [] or in_array($name, $modesContract, TRUE)), ARRAY_FILTER_USE_BOTH);

	}

	/**
	 * Ce qui est en retard dans l'onglet, tous modes réunis : la somme de ses rangs en retard, et le nombre
	 * d'adhérents qui la doivent.
	 *
	 * @return array{amount: float, customers: int}
	 */
	public static function getLateByModes(array $modes): array {

		$amounts = array_column($modes, 'lateAmounts');

		return [
			'amount' => round(SubscriptionLib::getAmountSum(...array_merge(...array_map(array_values(...), $amounts))), 2),
			'customers' => count(array_unique(array_merge(...array_map(array_keys(...), $amounts))))
		];

	}

	/**
	 * Le groupe de la date `$date` dans le tableau Échéances de l'onglet (`getScheduledMode()`), tel que
	 * le rechargement le dessinerait, pour redessiner son titre et un de ses rangs après un geste. Une
	 * date passée entièrement réglée garde son groupe, sans retard : le rang qui vient d'être noté
	 * reste sous elle jusqu'au rechargement. Avec lui, le groupe « Chèques à remettre », que le geste
	 * change dès que l'échéance attend un chèque.
	 *
	 * @return array{0: array, 1: array} le groupe, puis celui des chèques (`getChecks()`)
	 */
	public static function getScheduledGroup(Producer $eProducer, string $date): array {

		$eProducer->expects(['id', 'producer', 'wallet', 'invoiced', 'cCustomerWallet']);

		$mode = self::getScheduledMode($eProducer, self::getCustomersByProducer($eProducer, FALSE), $date);

		return [array_find($mode['groups'], fn(array $group) => $group['date'] === $date), $mode['checks']];

	}

	/**
	 * Les modes que les contrats du rattachement posent, brouillons exceptés, en valeurs de
	 * `DUE_MODES` : ceux de leur fiche, puis la cagnotte et la facture d'une dérogation, que le
	 * rattachement a déjà lues (`wallet`, `invoiced`).
	 */
	private static function getModesByContracts(Producer $eProducer): array {

		$modes = array_map(fn(string $paymentMode) => match($paymentMode) {
			Contract::SALE => 'sale',
			Contract::INVOICE => 'invoice',
			Contract::SCHEDULE => 'scheduled',
			Contract::WALLET => 'wallet'
		}, Contract::model()
			->whereProducer($eProducer)
			->whereStatus('!=', Contract::DRAFT)
			->getColumn('paymentMode'));

		if($eProducer['wallet']) {
			$modes[] = 'wallet';
		}

		if($eProducer['invoiced']) {
			$modes[] = 'invoice';
		}

		return array_values(array_unique($modes));

	}

	/**
	 * Les échéances, un groupe par date : chaque date passée ou du jour qui garde une échéance à régler
	 * (`cSubscriptionPaymentDue`), en retard quand elle est passée, puis la prochaine date à venir
	 * (`cSubscriptionPaymentUpcoming`), repliée. Sous chaque date, les échéances réglées de la même date
	 * se replient (`getPaidByProducer()`), et la prochaine date replie aussi celles à régler. Une date
	 * passée entièrement réglée ne fait pas de groupe. Chaque groupe porte aussi `date`, `withYear`, et
	 * `paid`, le nombre de ses échéances réglées, et chaque échéance à régler ses moyens
	 * (`fillMethodsByProducer()`). `checksRemaining` compte ses chèques à remettre, que sa tête dit, et `checkOnly` est
	 * vrai quand toutes ses échéances, réglées comprises, sont au chèque : ses rangs taisent alors ce que la tête dit.
	 *
	 * Un chèque à remplacer ou à rendre (`SubscriptionPayment::isCheckExceeding()`) se montre dès maintenant, quelle que
	 * soit sa date : une date à venir qui en porte un fait son groupe, et le montre au-dessus de son pli. Le chèque d'une
	 * échéance réglée à un autre moyen (`SubscriptionPayment::isCheckKept()`) se montre de même, sous une date entièrement
	 * réglée comprise. Un chèque reçu ne met aucune date en retard : l'adhérent l'a remis, et l'échéance garde son rang
	 * jusqu'à ce que le producteur la note réglée. Une date montrée porte toutes ses échéances à régler, quelle que soit
	 * la raison qui la montre.
	 */
	private static function getScheduledMode(Producer $eProducer, \Collection $cCustomer, ?string $dateKept = NULL): array {

		$today = \Clock::date();

		$cSubscriptionPaymentDue = new \Collection();
		$cSubscriptionPaymentUpcoming = new \Collection();

		// Par identifiant d'échéance, que les fiches gardent en clé : la prochaine date s'ajoute ensuite aux
		// échéances arrivées sans en recouvrir une.
		foreach($cCustomer as $eCustomer) {
			$cSubscriptionPaymentDue->mergeCollection($eCustomer['cSubscriptionPaymentDue'], reindex: FALSE);
			$cSubscriptionPaymentUpcoming->mergeCollection($eCustomer['cSubscriptionPaymentUpcoming'], reindex: FALSE);
		}

		$cSubscriptionPaymentPaid = self::getPaidByProducer($eProducer);

		$datesKept = $cSubscriptionPaymentPaid
			->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckKept())
			->getColumn('dueAt');

		if($dateKept !== NULL) {
			$datesKept[] = $dateKept;
		}

		$datesUpcoming = [
			...$datesKept,
			...$cSubscriptionPaymentUpcoming
				->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckExceeding())
				->getColumn('dueAt')
		];

		$cSubscriptionPaymentNext = self::findDue($cSubscriptionPaymentUpcoming);

		if($cSubscriptionPaymentNext->notEmpty()) {
			$datesUpcoming[] = min($cSubscriptionPaymentNext->getColumn('dueAt'));
		}

		$cSubscriptionPaymentShown = $cSubscriptionPaymentUpcoming->find(fn(SubscriptionPayment $eSubscriptionPayment) => in_array($eSubscriptionPayment['dueAt'], $datesUpcoming, TRUE), clone: FALSE);

		// Une date gardée fait son groupe même quand rien n'y reste à régler
		$unpaidByDate = array_fill_keys($datesKept, []);

		foreach($cSubscriptionPaymentDue as $eSubscriptionPayment) {
			$unpaidByDate[$eSubscriptionPayment['dueAt']][] = $eSubscriptionPayment;
		}

		foreach($cSubscriptionPaymentShown as $eSubscriptionPayment) {
			$unpaidByDate[$eSubscriptionPayment['dueAt']][] = $eSubscriptionPayment;
		}

		// Toutes les échéances à régler, à venir comprises : un adhérent remet souvent ses chèques de la
		// saison d'un coup, et le groupe « Chèques à remettre » les compte tous.
		$cSubscriptionPaymentUnpaid = new \Collection();
		$cSubscriptionPaymentUnpaid->mergeCollection($cSubscriptionPaymentDue, reindex: FALSE);
		$cSubscriptionPaymentUnpaid->mergeCollection($cSubscriptionPaymentUpcoming, reindex: FALSE);

		// Les échéances réglées avec elles, pour `checkOnly`.
		$cSubscriptionPaymentChecked = new \Collection();
		$cSubscriptionPaymentChecked->mergeCollection($cSubscriptionPaymentUnpaid);
		$cSubscriptionPaymentChecked->mergeCollection($cSubscriptionPaymentPaid);

		self::fillChecks($cSubscriptionPaymentChecked);
		self::fillPostponeAt($cSubscriptionPaymentUnpaid, $cSubscriptionPaymentUnpaid);

		$checks = self::getChecks($cSubscriptionPaymentUnpaid);

		if($unpaidByDate === []) {
			return ['late' => 0, 'lateAmounts' => [], 'groups' => [], 'checks' => $checks];
		}

		ksort($unpaidByDate);

		$paidByDate = [];

		foreach($cSubscriptionPaymentPaid as $eSubscriptionPayment) {
			if(array_key_exists($eSubscriptionPayment['dueAt'], $unpaidByDate)) {
				$paidByDate[$eSubscriptionPayment['dueAt']][] = $eSubscriptionPayment;
			}
		}

		$collator = \L::getCollator(TRUE);
		$sort = fn(SubscriptionPayment $e1, SubscriptionPayment $e2) => $collator->compare($e1['subscription']['customerProducer']->getName(), $e2['subscription']['customerProducer']->getName()) ?: ($e1['id'] <=> $e2['id']);

		$groups = [];
		$rowsLate = [];

		foreach($unpaidByDate as $date => $unpaid) {

			$quiet = ($date > $today);
			$unpaidLate = array_values(array_filter($unpaid, fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isLate()));
			$alert = ($unpaidLate !== []);
			$paid = $paidByDate[$date] ?? [];
			$checkOnly = array_all([...$unpaid, ...$paid], fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['checkExpected']);

			usort($unpaid, $sort);
			usort($paid, $sort);

			$rowsLate = [...$rowsLate, ...$unpaidLate];

			$kept = array_values(array_filter($paid, fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckKept()));
			$paid = array_values(array_filter($paid, fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckKept() === FALSE));

			$rows = $quiet ? array_values(array_filter($unpaid, fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckExceeding())) : $unpaid;
			$fold = $quiet ? [...array_values(array_filter($unpaid, fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckExceeding() === FALSE)), ...$paid] : $paid;

			$groups[] = [
				'type' => 'date',
				'date' => $date,
				'withYear' => DistributionLib::isOutsideYear($date, $today),
				'alert' => $alert,
				'lateDays' => $alert ? self::getLateDays($date) : 0,
				'quiet' => $quiet,
				'total' => SubscriptionLib::getAmountSum(...array_map(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['amount'], $unpaid)),
				'rows' => [...$rows, ...$kept],
				'fold' => $fold,
				'paid' => count($paid),
				'checkOnly' => $checkOnly,
				'checksRemaining' => count(array_filter($unpaid, fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isCheckAwaited()))
			];

		}

		self::fillMethodsByProducer($eProducer, $cSubscriptionPaymentDue->appendCollection($cSubscriptionPaymentShown));

		return [
			'late' => count($rowsLate),
			'lateAmounts' => self::sumByCustomer($rowsLate, fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['subscription']['customerProducer']),
			'groups' => self::fillContracts($groups, fn(SubscriptionPayment $eSubscriptionPayment) => [$eSubscriptionPayment['subscription']['contract']]),
			'checks' => $checks
		];

	}

	/** Le groupe « Chèques à remettre » de l'onglet du rattachement, tel que l'onglet le lit (`getChecks()`). */
	public static function getChecksByProducer(Producer $eProducer): array {

		$eProducer->expects(['id', 'producer', 'cCustomerWallet']);

		return self::getScheduledMode($eProducer, self::getCustomersByProducer($eProducer, FALSE))['checks'];

	}

	/**
	 * « Relancer » du groupe « Chèques à remettre » : un e-mail à chaque adhérent du groupe, qui liste ses
	 * chèques à remettre contrat par contrat, depuis le collectif, la réponse allant au producteur. Une
	 * fiche sans adresse ne reçoit rien. Une souscription relancée aujourd'hui est sautée, et l'adhérent
	 * dont toutes les souscriptions le sont est compté à part : le compte rendu dit les deux nombres,
	 * comme `SubscriptionLib::remindRenewals()`. Rend `[relancés, sautés]`.
	 *
	 * ⚠️ Les souscriptions se relisent sous verrou avant d'écrire leur date de relance : deux clics
	 * simultanés ne relancent chaque adhérent qu'une fois, le second lisant la date du premier.
	 */
	public static function remindChecks(Producer $eProducer): array {

		$rows = self::getChecksByProducer($eProducer)['rows'];

		if($rows === []) {
			return [0, 0];
		}

		$rowsByCustomer = [];
		$skipped = [];

		Subscription::model()->beginTransaction();

			$cSubscription = Subscription::model()
				->select([
					'id', 'checksRemindedAt',
					'customer' => ['email'],
					'contract' => ['name', 'paymentCheckOrder', 'producer' => [
						'amap' => \structure\StructureElement::getSelection(),
						'producer' => \structure\StructureElement::getSelection()
					]]
				])
				->whereId('IN', array_map(fn(array $row) => $row['eSubscription']['id'], $rows))
				->option('for-update')
				->getCollection(NULL, NULL, 'id');

			foreach($rows as $row) {

				$eSubscription = $cSubscription[$row['eSubscription']['id']];
				$customer = $row['eSubscription']['customer']['id'];

				if($eSubscription['customer']['email'] === NULL) {
					continue;
				}

				if($eSubscription->isChecksRemindedToday()) {
					$skipped[$customer] = TRUE;
					continue;
				}

				$row['eSubscription'] = $eSubscription;
				$rowsByCustomer[$customer][] = $row;

				SubscriptionLib::updateChecksReminded($eSubscription);

			}

		Subscription::model()->commit();

		foreach($rowsByCustomer as $rowsReminded) {

			$eSubscription = $rowsReminded[0]['eSubscription'];

			new \mail\SendLib()
				->setStructure($eSubscription['contract']['producer']['amap'])
				->setFromName($eSubscription['contract']['producer']['amap']['name'])
				->setTo($eSubscription['customer']['email'])
				->setReplyTo($eSubscription['contract']['producer']['producer']['legalEmail'])
				->setContent(...MailUi::getCheckRemindMail($rowsReminded))
				->send();

		}

		return [count($rowsByCustomer), count(array_diff_key($skipped, $rowsByCustomer))];

	}

	/**
	 * Pose sur chaque échéance de `$cSubscriptionPayment` `postponeAt`, la date de l'échéance suivante à
	 * régler de sa souscription parmi `$cSubscriptionPaymentUnpaid`, que « Reporter au » nomme, `NULL`
	 * quand aucune ne reçoit de report. `$cSubscriptionPaymentUnpaid` porte toutes les échéances à régler de ces souscriptions,
	 * comme le geste les relit (`getPostponeAt()`) : l'onglet les a déjà toutes, la page d'une échéance
	 * les lit (`fillPostponeAtByDate()`).
	 */
	public static function fillPostponeAt(\Collection $cSubscriptionPayment, \Collection $cSubscriptionPaymentUnpaid): void {

		$datesBySubscription = [];
		$today = \Clock::date();

		foreach($cSubscriptionPaymentUnpaid as $eSubscriptionPayment) {
			if(
				$eSubscriptionPayment['paidAt'] === NULL and
				$eSubscriptionPayment['amount'] > 0 and
				$eSubscriptionPayment['dueAt'] >= $today
			) {
				$datesBySubscription[$eSubscriptionPayment['subscription']['id']][] = $eSubscriptionPayment['dueAt'];
			}
		}

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			$dates = array_filter($datesBySubscription[$eSubscriptionPayment['subscription']['id']] ?? [], fn(string $date) => $date > $eSubscriptionPayment['dueAt']);

			$eSubscriptionPayment['postponeAt'] = ($dates === []) ? NULL : min($dates);

		}

	}

	public static function fillPostponeAtByDate(\Collection $cSubscriptionPayment): void {

		if($cSubscriptionPayment->empty()) {
			return;
		}

		$cSubscriptionPaymentUnpaid = SubscriptionPayment::model()
			->select(['subscription', 'dueAt', 'amount', 'paidAt'])
			->whereSubscription('IN', array_values(array_unique($cSubscriptionPayment->getColumnCollection('subscription')->getIds())))
			->wherePaidAt(NULL)
			->whereAmount('>', 0)
			->getCollection();

		self::fillPostponeAt($cSubscriptionPayment, $cSubscriptionPaymentUnpaid);

	}

	/**
	 * Ce qu'attendent les échéances à régler de ces souscriptions, par souscription :
	 * - `eMethod`, le moyen que l'adhérent remettra : le seul que son contrat accepte, ou le chèque dès que le
	 *   producteur en a noté un reçu pour elle. Vide sinon : le moyen par défaut du contrat dit comment un
	 *   règlement se note, pas ce que l'adhérent va remettre ;
	 * - `checkAccepted`, vrai quand le contrat accepte le chèque ;
	 * - `checksRemaining`, sous un contrat à plusieurs moyens, le nombre d'échéances que « Noter les chèques reçus »
	 *   noterait (`getChecksToReceive()`). Zéro sous un seul moyen, dont le groupe « Chèques à remettre » porte le geste.
	 *
	 * @return array<int, array{eMethod: \payment\Method, checkAccepted: bool, checksRemaining: int}>
	 */
	private static function getExpected(\Collection $cSubscription): array {

		$methodsByContract = [];
		$cSubscriptionSeveral = new \Collection();
		$expected = [];

		foreach($cSubscription as $eSubscription) {

			$eContract = $eSubscription['contract'];

			$methodsByContract[$eContract['id']] ??= self::getMethodsExpected($eContract);

			[$eMethodOnly, $eMethodCheck] = $methodsByContract[$eContract['id']];

			$expected[$eSubscription['id']] = [
				'eMethod' => $eMethodOnly,
				'checkAccepted' => $eMethodCheck->notEmpty(),
				'checksRemaining' => 0
			];

			if($eMethodOnly->empty() and $eMethodCheck->notEmpty()) {
				$cSubscriptionSeveral[$eSubscription['id']] = $eSubscription;
			}

		}

		if($cSubscriptionSeveral->empty()) {
			return $expected;
		}

		$cSubscriptionPayment = SubscriptionPayment::model()
			->select([
				'subscription',
				'received' => new \Sql('SUM(checkReceivedAt IS NOT NULL)', 'int'),
				'remaining' => new \Sql('SUM(paidAt IS NULL AND checkReceivedAt IS NULL AND amount > 0)', 'int')
			])
			->whereSubscription('IN', $cSubscriptionSeveral)
			->group('subscription')
			->getCollection();

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			$eSubscription = $cSubscriptionSeveral[$eSubscriptionPayment['subscription']['id']];

			$expected[$eSubscription['id']]['checksRemaining'] = $eSubscriptionPayment['remaining'];

			if($eSubscriptionPayment['received'] > 0) {
				$expected[$eSubscription['id']]['eMethod'] = $methodsByContract[$eSubscription['contract']['id']][1];
			}

		}

		return $expected;

	}

	/**
	 * Le seul moyen que ce contrat accepte sous l'échéancier, vide quand il en accepte plusieurs, puis le chèque, vide
	 * quand il ne l'accepte pas. Les moyens sont ceux que l'adhérent lit (`ContractLib::getPaymentMethods()`), donc la
	 * carte seulement quand le producteur l'encaisse en ligne ; un contrat qui n'en nomme aucun les accepte tous.
	 */
	private static function getMethodsExpected(Contract $eContract): array {

		$cMethod = ($eContract['paymentMethods'] === [])
			? self::getMethods($eContract['producer']['producer'])
			: ContractLib::getPaymentMethods(new Contract($eContract->getArrayCopy())->merge(['paymentMode' => Contract::SCHEDULE]));

		$cMethodCheck = $cMethod->find(fn(\payment\Method $eMethod) => $eMethod['fqn'] === \payment\MethodLib::CHECK);

		return [
			($cMethod->count() === 1) ? $cMethod->first() : new \payment\Method(),
			$cMethodCheck->notEmpty() ? $cMethodCheck->first() : new \payment\Method()
		];

	}

	/**
	 * Les échéances à régler de cette souscription attendent un chèque (`getExpected()`), que sa fiche dit comme
	 * l'onglet Règlements. Faux hors de l'échéancier, où l'échéance ne donne que la date d'une vente ou d'une facture.
	 */
	public static function isCheckExpected(Subscription $eSubscription): bool {

		if(Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eSubscription)[0]) === FALSE) {
			return FALSE;
		}

		$eMethod = self::getExpected(new \Collection([$eSubscription['id'] => $eSubscription]))[$eSubscription['id']]['eMethod'];

		return ($eMethod->notEmpty() and $eMethod['fqn'] === \payment\MethodLib::CHECK);

	}

	/**
	 * Le groupe « Chèques à remettre » de l'onglet : une ligne par souscription qui attend encore un
	 * chèque (`checkExpected`, `fillChecks()`), avec `remaining`, ses échéances dont le chèque reste à
	 * remettre, `received`, celles dont le chèque est reçu, et `amount`, la somme des premières. Les lignes
	 * se rangent par nom d'adhérent. `total` est la somme du groupe, `customers` le nombre d'adhérents
	 * que « Relancer » écrit.
	 *
	 * @return array{rows: list<array{eSubscription: Subscription, remaining: int, received: int, amount: float}>, total: float, customers: int}
	 */
	public static function getChecks(\Collection $cSubscriptionPayment): array {

		$rows = [];

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			if(
				$eSubscriptionPayment['paidAt'] !== NULL or
				$eSubscriptionPayment['checkExpected'] === FALSE or
				$eSubscriptionPayment['amount'] <= 0
			) {
				continue;
			}

			$eSubscription = $eSubscriptionPayment['subscription'];

			$rows[$eSubscription['id']] ??= ['eSubscription' => $eSubscription, 'remaining' => 0, 'received' => 0, 'amount' => 0.0];

			if($eSubscriptionPayment['checkReceivedAt'] === NULL) {
				$rows[$eSubscription['id']]['remaining']++;
				$rows[$eSubscription['id']]['amount'] = SubscriptionLib::getAmountSum($rows[$eSubscription['id']]['amount'], $eSubscriptionPayment['amount']);
			} else {
				$rows[$eSubscription['id']]['received']++;
			}

		}

		$rows = array_values(array_filter($rows, fn(array $row) => $row['remaining'] > 0));

		$collator = \L::getCollator(TRUE);
		usort($rows, fn(array $row1, array $row2) => $collator->compare($row1['eSubscription']['customerProducer']->getName(), $row2['eSubscription']['customerProducer']->getName()) ?: ($row1['eSubscription']['id'] <=> $row2['eSubscription']['id']));

		return [
			'rows' => $rows,
			'total' => SubscriptionLib::getAmountSum(...array_map(fn(array $row) => $row['amount'], $rows)),
			'customers' => count(array_unique(array_map(fn(array $row) => $row['eSubscription']['customerProducer']['id'], $rows)))
		];

	}

	/**
	 * Sur facture, les livraisons de chaque mois par souscription et par facture
	 * (`SaleLib::getInvoicedByProducer()`), y compris celles d'une cagnotte tant qu'une facture émise
	 * les demande, en quatre groupes :
	 * - `late`, les factures émises qui restent à régler après leur échéance (`dueDate`), ou après leur date sans
	 *   échéance, comme sur la fiche de l'adhérent (`PaymentDueLib::fillLate()`) ;
	 * - `toInvoice`, les livraisons qu'aucune facture émise ne porte, avec `periods`, les périodes à
	 *   facturer des adhérents du groupe (`invoicePeriods` de `getCustomersByProducer()`), une fois
	 *   chacune, vides pour qui ne peut pas facturer ;
	 * - `upcoming`, les factures émises qui restent à régler avant leur échéance ;
	 * - `closed`, repliées, les factures qui ne sont pas à régler (`SaleLib::isOwed()`), payées, qui ne
	 *   le seront jamais ou d'avoir, et les factures annulées, avec `folded`, leur nombre par sorte :
	 *   payées (`paid`), annulées ou jamais payées (`canceled`) et avoirs (`creditNote`).
	 * Chaque rang porte `pay`, vrai quand sa facture se marque payée (`\selling\Invoice::acceptPayPayment()`).
	 */
	private static function getInvoiceMode(Producer $eProducer, \Collection $cCustomer): array {

		$today = \Clock::date();
		$rows = ($eProducer['invoiced'] or $eProducer['wallet']) ? SaleLib::getInvoicedByProducer($eProducer) : [];

		// Comme `Invoice::canWrite()`, que les routes du règlement et de la facturation exigent.
		$canWrite = $eProducer['producer']->canManage();

		$byType = array_fill_keys(['late', 'toInvoice', 'upcoming', 'closed'], []);

		foreach($rows as $row) {

			$eInvoice = $row['eInvoice'];

			if($eInvoice->empty() or $eInvoice['status'] === \selling\Invoice::DRAFT) {
				$type = 'toInvoice';
			} else if(
				$eInvoice['status'] === \selling\Invoice::CANCELED or
				SaleLib::isOwed($eInvoice) === FALSE
			) {
				$type = 'closed';
			} else if(($eInvoice['dueDate'] ?? $eInvoice['date']) < $today) {
				$type = 'late';
			} else {
				$type = 'upcoming';
			}

			$row['pay'] = (in_array($type, ['late', 'upcoming'], TRUE) and $canWrite and $eInvoice->acceptPayPayment());

			$byType[$type][] = $row;

		}

		$groups = [];

		foreach($byType as $type => $rowsType) {

			if($rowsType === []) {
				continue;
			}

			$closed = ($type === 'closed');

			$group = [
				'type' => $type,
				'alert' => ($type === 'late'),
				'lateDays' => 0,
				'quiet' => ($type === 'upcoming'),
				'total' => $closed ? NULL : round(array_sum(array_column($rowsType, 'amount')), 2),
				'rows' => $closed ? [] : $rowsType,
				'fold' => $closed ? $rowsType : []
			];

			if($type === 'toInvoice') {
				$group['periods'] = $canWrite ? self::getInvoicePeriodsByRows($eProducer, $cCustomer, $rowsType) : [];
			}

			if($closed) {

				$group['folded'] = ['paid' => 0, 'canceled' => 0, 'creditNote' => 0];

				// Une facture d'avoir annulée est d'abord annulée, et une facture qui ne sera jamais payée se range
				// avec les annulées, comme le repli le disait avant de compter les avoirs.
				foreach($rowsType as $row) {

					$eInvoice = $row['eInvoice'];

					if($eInvoice['status'] === \selling\Invoice::CANCELED) {
						$group['folded']['canceled']++;
					} else if($eInvoice->isCreditNote()) {
						$group['folded']['creditNote']++;
					} else if($eInvoice['paymentStatus'] === \selling\Invoice::NEVER_PAID) {
						$group['folded']['canceled']++;
					} else {
						$group['folded']['paid']++;
					}

				}

			}

			$groups[] = $group;

		}

		return [
			'late' => count($byType['late']),
			'lateAmounts' => self::sumByCustomer($byType['late'], fn(array $row) => $row['eSubscription']['customerProducer']),
			'groups' => self::fillContracts($groups, fn(array $row) => [$row['eSubscription']['contract']])
		];

	}

	/**
	 * Les périodes à facturer des adhérents de ces rangs (`invoicePeriods`), une fois chacune : facturer
	 * une période facture tous les adhérents de son contrat. Le contrat de chaque période porte le
	 * rattachement, dont l'adresse de facturation lit la structure (`ContractUi::urlInvoice()`).
	 */
	private static function getInvoicePeriodsByRows(Producer $eProducer, \Collection $cCustomer, array $rows): array {

		$periods = [];

		foreach($rows as $row) {

			$customer = $row['eSubscription']['customerProducer']['id'];

			if($cCustomer->offsetExists($customer) === FALSE) {
				continue;
			}

			foreach($cCustomer[$customer]['invoicePeriods'] as $period) {
				$period['eContract']['producer'] = $eProducer;
				$periods[$period['eContract']['id'].'-'.$period['period']] = $period;
			}

		}

		return array_values($periods);

	}

	/**
	 * La cagnotte, une ligne par cagnotte, en cinq groupes :
	 * - `late`, celles dont le solde libre ne règle pas les ventes déjà livrées, la règle de `walletOwed`
	 *   (`getDueByProducer()`), ou dont le solde est négatif : ce qui manque à une distribution pas encore
	 *   livrée n'est pas en retard, et n'entre ni dans le rang, ni dans le groupe, ni dans la tête ;
	 * - `toCredit`, celles qui ne règlent pas leur prochaine distribution (`due`) ;
	 * - `toReturn`, celles dont le producteur a une part à rendre (`WalletLib::fillByProducer()`) ;
	 * - `unused`, celles dont aucun contrat ne se règle et qui gardent un solde, sans montant : le producteur
	 *   peut le rendre, ou le laisser servir à sa boutique ;
	 * - `nothing`, les autres, sans montant.
	 * Chaque rang porte :
	 * - `eCustomer`, la cagnotte ;
	 * - `cSubscription`, les souscriptions dont il nomme les contrats, aucune quand la cagnotte n'en règle pas,
	 *   sauf pour `toReturn`, dont l'argent vient des échéances d'un contrat ;
	 * - `amount`, ce qui lui manque, ou ce qui reste à rendre, `NULL` sans rien à régler ;
	 * - `gauge`, la part de sa jauge que le solde libre remplit (`done`) et celle qui manque (`missing`), en
	 *   pourcentages, pour `late` et `toCredit` seulement : sans manque, une jauge pleine ne dirait rien.
	 */
	private static function getWalletMode(\Collection $cCustomerWallet): array {

		$byType = array_fill_keys(['late', 'toCredit', 'toReturn', 'unused', 'nothing'], []);

		foreach($cCustomerWallet as $eCustomer) {

			if($eCustomer['owed'] > 0.0) {
				$type = 'late';
				$amount = $eCustomer['owed'];
			} else if($eCustomer['toReturn'] > 0.0) {
				$type = 'toReturn';
				$amount = $eCustomer['toReturn'];
			} else if($eCustomer['due']) {
				$type = 'toCredit';
				$amount = $eCustomer['missing'];
			} else if($eCustomer['returnable'] > 0.0) {
				$type = 'unused';
				$amount = NULL;
			} else {
				$type = 'nothing';
				$amount = NULL;
			}

			$isSettling = $eCustomer['cSubscription']->contains(fn(Subscription $eSubscription) => SubscriptionLib::getPaymentMode($eSubscription)[0] === Contract::WALLET);

			$byType[$type][] = [
				'eCustomer' => $eCustomer,
				'cSubscription' => ($isSettling or $type === 'toReturn') ? $eCustomer['cSubscription'] : new \Collection(),
				'amount' => $amount,
				'gauge' => in_array($type, ['late', 'toCredit'], TRUE) ? self::getWalletGauge($eCustomer['balanceFree'], $amount) : NULL
			];

		}

		$groups = [];

		foreach($byType as $type => $rowsType) {

			if($rowsType === []) {
				continue;
			}

			$groups[] = [
				'type' => $type,
				'alert' => ($type === 'late'),
				'lateDays' => 0,
				'quiet' => in_array($type, ['unused', 'nothing'], TRUE),
				'total' => in_array($type, ['unused', 'nothing'], TRUE) ? NULL : round(array_sum(array_column($rowsType, 'amount')), 2),
				'rows' => $rowsType,
				'fold' => []
			];

		}

		return [
			'late' => count($byType['late']),
			'lateAmounts' => self::sumByCustomer($byType['late'], fn(array $row) => $row['eCustomer']),
			'groups' => self::fillContracts($groups, fn(array $row) => $row['cSubscription']->makeArray(fn(Subscription $eSubscription) => $eSubscription['contract']))
		];

	}

	/**
	 * La jauge d'une cagnotte : le solde libre en part pleine, ce qui lui manque en part hachurée. Un
	 * solde nul ou négatif ne remplit rien, et une cagnotte vide à qui rien ne manque n'a pas de jauge.
	 *
	 * @return array{done: float, missing: float}|null en pourcentages de la jauge
	 */
	private static function getWalletGauge(float $balance, float $missing): ?array {

		$done = max(0.0, $balance);

		if($done + $missing <= 0.0) {
			return NULL;
		}

		$donePercent = round($done / ($done + $missing) * 100, 2);

		return ['done' => $donePercent, 'missing' => round(100 - $donePercent, 2)];

	}

	/**
	 * À chaque distribution, un groupe par distribution, dans l'ordre des dates : d'abord celles déjà
	 * livrées qui gardent une vente à régler (`cSaleOwed`), en retard quand elles sont passées, puis la
	 * prochaine de chaque souscription qui court, repliée (`SaleLib::getNextSalesBySubscriptions()`).
	 * Chaque groupe porte sa distribution (`eDistribution`), dont la feuille règle ses ventes, et chaque
	 * rang l'adhérent (`eCustomer`), la souscription de la vente (`eSubscription`), la première quand
	 * elle en réunit plusieurs, la vente
	 * (`eSale`), ce qu'elle doit (`amount`), et le geste qui la règle : `pay` quand elle se marque payée
	 * (`\selling\Sale::acceptPayPayment()`), `paySheet` quand elle ne se règle que par la feuille de sa
	 * distribution. C'est le cas d'une vente réglée en partie ou sans état de règlement, et de celle qui mêle un
	 * contrat réglé par la cagnotte : « Marquer réglée » solderait aussi la part de la cagnotte, que « Réglé »
	 * laisse à débiter (`SaleLib::pay()`).
	 *
	 * `several` réunit ce que doit chaque adhérent qui a plusieurs ventes livrées à régler, que les groupes
	 * dispersent sur leurs dates, et `pay` dit s'il s'encaisse d'un geste (`SaleLib::fillPayable()`).
	 */
	private static function getSaleMode(Producer $eProducer, \Collection $cCustomer): array {

		$today = \Clock::date();

		$byShopDate = [];
		$cSubscriptionNext = new \Collection();

		foreach($cCustomer as $eCustomer) {

			$cSubscriptionSale = $eCustomer['cSubscription']->find(fn(Subscription $eSubscription) => $eSubscription['dueMode'] === 'sale', clone: FALSE);

			if($cSubscriptionSale->empty()) {
				continue;
			}

			foreach($eCustomer['cSaleOwed'] as $eSale) {

				$byShopDate[$eSale['shopDate']['id']] ??= ['date' => $eSale['shopDate']['deliveryDate'], 'quiet' => FALSE, 'eDistribution' => new Distribution(), 'rows' => []];
				$byShopDate[$eSale['shopDate']['id']]['rows'][] = [
					'eCustomer' => $eCustomer,
					'eSubscription' => $eSale['cSubscriptionOwed']->first(),
					'eSale' => $eSale,
					'amount' => $eSale['owed'],
					'delivered' => TRUE
				];

			}

			// La prochaine distribution n'est posée que sur les souscriptions qui courent (`getCustomersForProducer()`).
			$cSubscriptionNext->mergeCollection($cSubscriptionSale->find(fn(Subscription $eSubscription) => (
				$eSubscription->offsetExists('eDistributionNext') and
				$eSubscription['eDistributionNext']->notEmpty()
			), clone: FALSE), reindex: FALSE);

		}

		foreach(SaleLib::getNextSalesBySubscriptions($cSubscriptionNext) as ['eSale' => $eSale, 'cSubscription' => $cSubscription, 'amount' => $amount]) {

			$eSubscription = $cSubscription->first();
			$eDistribution = $eSubscription['eDistributionNext'];

			$byShopDate[$eDistribution['shopDate']['id']] ??= ['date' => $eDistribution['shopDate']['deliveryDate'], 'quiet' => TRUE, 'eDistribution' => $eDistribution, 'rows' => []];
			$byShopDate[$eDistribution['shopDate']['id']]['rows'][] = [
				'eCustomer' => $cCustomer[$eSubscription['customerProducer']['id']],
				'eSubscription' => $eSubscription,
				'eSale' => $eSale,
				'amount' => $amount,
				'delivered' => FALSE
			];

		}

		if($byShopDate === []) {
			return ['late' => 0, 'lateAmounts' => [], 'groups' => [], 'several' => []];
		}

		// Une distribution par date (UNIQUE) : la feuille d'une vente due se lit par sa date.
		$cDistribution = Distribution::model()
			->select(['id', 'shopDate'])
			->whereShopDate('IN', array_keys($byShopDate))
			->getCollection(NULL, NULL, 'shopDate');

		$sales = [];

		foreach($byShopDate as $rowsDate) {
			foreach($rowsDate['rows'] as $row) {
				$sales[] = $row['eSale']['id'];
			}
		}

		$cSalePay = \selling\Sale::model()
			->select(['id', 'profile', 'preparationStatus', 'closed', 'invoice', 'priceIncludingVat', 'paymentStatus', 'cPayment' => \payment\PaymentTransactionLib::delegateBySale()])
			->whereId('IN', $sales)
			->getCollection(NULL, NULL, 'id');

		SaleLib::fillSettledBySales($cSalePay);

		// Comme `Sale::canWrite()`, que la route du règlement exige.
		$canPay = $eProducer['producer']->canWriteSelling();

		uasort($byShopDate, fn(array $date1, array $date2) => $date1['date'] <=> $date2['date']);

		$collator = \L::getCollator(TRUE);

		$groups = [];
		$rowsLate = [];

		foreach($byShopDate as $shopDate => $rowsDate) {

			$alert = ($rowsDate['quiet'] === FALSE and $rowsDate['date'] < $today);

			$rows = array_map(function(array $row) use($cSalePay, $canPay) {

				$row['pay'] = FALSE;
				$row['paySheet'] = FALSE;

				if($canPay and $cSalePay->offsetExists($row['eSale']['id'])) {

					$eSale = $cSalePay[$row['eSale']['id']];

					$row['pay'] = ($eSale['amountWallet'] <= 0.0 and $eSale->acceptPayPayment());
					$row['paySheet'] = ($row['pay'] === FALSE and $eSale->acceptUpdatePayment());

				}

				return $row;

			}, $rowsDate['rows']);

			usort($rows, fn(array $row1, array $row2) => $collator->compare($row1['eCustomer']->getName(), $row2['eCustomer']->getName()) ?: ($row1['eSale']['id'] <=> $row2['eSale']['id']));

			if($alert) {
				$rowsLate = [...$rowsLate, ...$rows];
			}

			$groups[] = [
				'type' => 'date',
				'date' => $rowsDate['date'],
				'withYear' => DistributionLib::isOutsideYear($rowsDate['date'], $today),
				'eDistribution' => $rowsDate['quiet'] ? $rowsDate['eDistribution'] : ($cDistribution[$shopDate] ?? new Distribution()),
				'alert' => $alert,
				'lateDays' => $alert ? self::getLateDays($rowsDate['date']) : 0,
				'quiet' => $rowsDate['quiet'],
				'total' => round(array_sum(array_column($rows, 'amount')), 2),
				'rows' => $rowsDate['quiet'] ? [] : $rows,
				'fold' => $rowsDate['quiet'] ? $rows : []
			];

		}

		return [
			'late' => count($rowsLate),
			'lateAmounts' => self::sumByCustomer($rowsLate, fn(array $row) => $row['eCustomer']),
			'groups' => self::fillContracts($groups, fn(array $row) => [$row['eSubscription']['contract']]),
			'several' => self::fillSeveralPay($eProducer, self::getSeveralSales($groups))
		];

	}

	/**
	 * Ce que doivent ces rangs, chacun avec son `amount`, par fiche d'adhérent chez le producteur (`$getCustomer`).
	 *
	 * @return array<int, float>
	 */
	private static function sumByCustomer(array $rows, \Closure $getCustomer): array {

		$amounts = [];

		foreach($rows as $row) {
			$customer = $getCustomer($row)['id'];
			$amounts[$customer] = SubscriptionLib::getAmountSum($amounts[$customer] ?? 0.0, $row['amount']);
		}

		return $amounts;

	}

	/**
	 * Les adhérents qui ont plusieurs ventes livrées à régler, par nom : combien, et leur somme. La prochaine
	 * distribution n'y compte pas, même le jour où une de ses ventes, déjà livrée, déplie le groupe de sa date.
	 *
	 * @return list<array{eCustomer: \selling\Customer, eSubscription: Subscription, sales: int, amount: float}>
	 */
	private static function getSeveralSales(array $groups): array {

		$several = [];

		foreach($groups as ['rows' => $rows]) {

			foreach($rows as ['eCustomer' => $eCustomer, 'eSubscription' => $eSubscription, 'amount' => $amount, 'delivered' => $delivered]) {

				if($delivered === FALSE) {
					continue;
				}

				$several[$eCustomer['id']] ??= ['eCustomer' => $eCustomer, 'eSubscription' => $eSubscription, 'sales' => 0, 'amount' => 0.0];
				$several[$eCustomer['id']]['sales']++;
				$several[$eCustomer['id']]['amount'] = SubscriptionLib::getAmountSum($several[$eCustomer['id']]['amount'], $amount);

			}

		}

		$several = array_values(array_filter($several, fn(array $row) => $row['sales'] > 1));

		$collator = \L::getCollator(TRUE);
		usort($several, fn(array $row1, array $row2) => $collator->compare($row1['eCustomer']->getName(), $row2['eCustomer']->getName()) ?: ($row1['eCustomer']['id'] <=> $row2['eCustomer']['id']));

		return $several;

	}

	/**
	 * Pose sur ces rangs (`getSeveralSales()`) si leurs ventes s'encaissent d'un geste (`pay`), et sur chaque fiche
	 * ce que le geste encaisse et par quels moyens. Un envoi au TPE le ferme (`cSaleSent`).
	 */
	private static function fillSeveralPay(Producer $eProducer, array $several): array {

		if($several === []) {
			return [];
		}

		self::fillPayable($eProducer, new \Collection(array_column($several, 'eCustomer')));

		$canPay = $eProducer->assertPaySales();

		return array_map(fn(array $row) => $row + ['pay' => (
			$canPay and
			$row['eCustomer']['cSalePayable']->notEmpty() and
			$row['eCustomer']['cSaleSent']->empty() and
			$row['eCustomer']['cMethod']->notEmpty()
		)], $several);

	}

	/**
	 * L'adhérent dont le producteur encaisse d'un geste toutes les ventes livrées à régler, relu par la même
	 * lecture que l'onglet : une fiche sans souscription dans ce rattachement rend un élément vide.
	 */
	public static function getForPaySales(Producer $eProducer, ?int $customer): \selling\Customer {

		if($customer === NULL) {
			return new \selling\Customer();
		}

		$cCustomer = self::getDueByProducer($eProducer, new \selling\Customer(['id' => $customer]));

		self::fillPayable($eProducer, $cCustomer);

		return $cCustomer->get($customer, new \selling\Customer());

	}

	/** Ce qu'« Encaisser » règle des ventes livrées de chaque fiche (`cSaleOwed`), et par quels moyens. */
	private static function fillPayable(Producer $eProducer, \Collection $cCustomer): void {

		$sales = [];

		foreach($cCustomer as $eCustomer) {
			$sales = array_merge($sales, array_values($eCustomer['cSaleOwed']->getIds()));
		}

		$cSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId('IN', $sales)
			->sort(['id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

		SaleLib::fillOwedOutsideWallet($cSale);

		foreach($cCustomer as $eCustomer) {
			SaleLib::fillPayable($eCustomer, $cSale->find(fn(\selling\Sale $eSale) => $eCustomer['cSaleOwed']->offsetExists($eSale['id'])));
		}

		SaleLib::fillPayableMethods($eProducer, $cCustomer);

	}

	/**
	 * Les contrats des rangs de chaque groupe (`$getContracts` les lit sur un rang, un seul hors de la
	 * cagnotte, qui règle tous ceux de l'adhérent) : sur chaque rang quand les rangs du groupe n'ont pas
	 * tous les mêmes (`withContract`), en tête du groupe quand ils les ont tous et que le mode en a
	 * plusieurs (`contract`). Un mode dont tous les rangs ont les mêmes contrats ne les dit pas. Un rang
	 * peut n'en avoir aucun (`getWalletMode()`) : il laisse sa colonne vide, et son groupe sans nom.
	 */
	private static function fillContracts(array $groups, \Closure $getContracts): array {

		$namesByGroup = [];
		$names = [];

		foreach($groups as $key => $group) {

			$namesByGroup[$key] = [];

			foreach([$group['rows'], $group['fold']] as $rows) {
				foreach($rows as $row) {

					$contracts = [];

					foreach($getContracts($row) as $eContract) {
						$contracts[$eContract['id']] = $eContract['name'];
					}

					$namesByGroup[$key][implode(',', array_keys($contracts))] = implode(', ', $contracts);

				}
			}

			$names += array_filter($namesByGroup[$key], fn(string $name) => $name !== '');

		}

		foreach($groups as $key => $group) {
			$groups[$key]['withContract'] = (count($namesByGroup[$key]) > 1);
			$groups[$key]['contract'] = (count($names) > 1 and count($namesByGroup[$key]) === 1 and current($namesByGroup[$key]) !== '') ? current($namesByGroup[$key]) : NULL;
		}

		return $groups;

	}

	/** Les jours écoulés depuis cette date passée. */
	private static function getLateDays(string $date): int {
		return (int)new \DateTime($date)->diff(new \DateTime(\Clock::date()))->days;
	}

	/**
	 * Les lignes du tableau de l'onglet Règlements, une fiche `\selling\Customer` par adhérent, rangées
	 * par nom. Le rattachement porte ses cagnottes (`WalletLib::fillByProducer()`), que la lecture ne
	 * relance pas : la page du bureau les a déjà lues pour chaque producteur
	 * (`WalletLib::getProducersByAmap()`).
	 *
	 * Côté producteur, la population est celle de `getDueByProducer()`, gardée quand l'adhérent a une
	 * souscription signée qui court ou qui a une pièce en attente (`pending`), quelque chose à demander,
	 * à facturer ou à rendre, ou une cagnotte du rattachement (`getWalletsByProducer()`). Au bureau
	 * (`$forCollective`), les cagnottes seules : il ne lit ni les ventes, ni les factures, ni les échéances
	 * du producteur. Une exception, hors de cet onglet : le panneau qui refuse la fermeture de l'AMAP
	 * (`CloseLib::fillProducersServing()`) lui dit, pour chaque adhérent, ce qui la retient encore,
	 * échéances, cagnotte à recharger et montants à régler, sans les ventes ni les factures d'un contrat
	 * qui court.
	 *
	 * Chaque fiche porte :
	 * - `cSubscription`, ses souscriptions qui courent ou qui ont quelque chose à régler, chacune avec
	 *   son contrat et son mode effectif (`paymentModeEffective`, `invoicingEffective`, `dueMode`),
	 *   rangées par nom de contrat ;
	 * - `eCustomerWallet`, sa cagnotte chez le producteur et ce que son solde couvre
	 *   (`WalletLib::fillCoverageByCustomers()`), vide sans cagnotte, et `balance`, son solde, `NULL`
	 *   sans cagnotte ;
	 * - `ask`, ce qui est à demander : les ventes livrées et les factures émises qui restent à régler
	 *   (`cSaleOwed`, `cInvoiceOwed`), les échéances arrivées sous l'échéancier
	 *   (`cSubscriptionPaymentDue`, exactement celles-là), et ce qui manque à une cagnotte qui ne règle
	 *   pas sa prochaine distribution (`missing` quand `due`) ; `askLate`, les jours de retard de la plus
	 *   ancienne de ces pièces échue avant aujourd'hui, `NULL` sans retard ; `askNext`, la date pour
	 *   laquelle la cagnotte manque, `NULL` quand ce qui manque est déjà livré ou sans manque ;
	 * - `toInvoice`, ce que valent ses livraisons sur facture dont l'écran de facturation propose la vente, et
	 *   `invoicePeriods`, les périodes du menu « Facturer » de leur contrat qui en contiennent une ;
	 * - `toReturn`, ce que le producteur a à lui rendre (`WalletLib::fillByProducer()`), et `retired`, vrai
	 *   quand l'adhérent a quitté l'AMAP ;
	 * - `eDistributionSheet`, la feuille de sa dernière vente à régler (`getDueByProducer()`) ;
	 * - `nextAt`, par mode de ses souscriptions, la prochaine date : la prochaine distribution à la
	 *   distribution, la prochaine échéance à venir sous l'échéancier, `NULL` sinon.
	 */
	public static function getCustomersByProducer(Producer $eProducer, bool $forCollective): \Collection {

		$eProducer->expects(['id', 'producer', 'cCustomerWallet', 'cCustomerRemaining']);

		$cCustomer = $forCollective ? self::getCustomersForCollective($eProducer) : self::getCustomersForProducer($eProducer);

		foreach($cCustomer as $eCustomer) {
			self::fillAsk($eCustomer);
		}

		$cCustomer = $cCustomer->find(fn(\selling\Customer $eCustomer) => (
			$eCustomer['eCustomerWallet']->notEmpty() or
			$eCustomer['ask'] > 0.0 or
			$eCustomer['toInvoice'] > 0.0 or
			$eCustomer['cSubscription']->contains(fn(Subscription $eSubscription) => self::isRunning($eSubscription) or $eSubscription['pending'])
		));

		$collator = \L::getCollator(TRUE);

		foreach($cCustomer as $eCustomer) {
			$eCustomer['cSubscription']->sort(fn(Subscription $e1, Subscription $e2) => $collator->compare($e1['contract']['name'], $e2['contract']['name']) ?: ($e1['id'] <=> $e2['id']));
		}

		return $cCustomer->sort(fn(\selling\Customer $e1, \selling\Customer $e2) => $collator->compare($e1->getName(), $e2->getName()) ?: ($e1['id'] <=> $e2['id']));

	}

	/**
	 * Les cagnottes que le producteur lit : celles de ses contrats, puis celles qui gardent un solde sans
	 * qu'aucun contrat ne s'y règle. Aucune fiche n'est dans les deux.
	 */
	private static function getWalletsByProducer(Producer $eProducer): \Collection {

		$cCustomerWallet = new \Collection();
		$cCustomerWallet->mergeCollection($eProducer['cCustomerWallet'], reindex: FALSE);
		$cCustomerWallet->mergeCollection($eProducer['cCustomerRemaining'], reindex: FALSE);

		$collator = \L::getCollator(TRUE);

		return $cCustomerWallet->sort(fn(\selling\Customer $e1, \selling\Customer $e2) => $collator->compare($e1->getName(), $e2->getName()) ?: ($e1['id'] <=> $e2['id']));

	}

	/** Une souscription signée dont la période n'est pas finie. */
	private static function isRunning(Subscription $eSubscription): bool {
		return ($eSubscription['status'] === Subscription::SIGNED and $eSubscription['endAt'] >= \Clock::date());
	}

	/**
	 * Les lignes du producteur : ce que chaque adhérent doit (`getDueByProducer()`), sa cagnotte, les
	 * périodes à facturer et la prochaine distribution.
	 */
	private static function getCustomersForProducer(Producer $eProducer): \Collection {

		$cCustomer = self::getDueByProducer($eProducer);
		$cCustomerWallet = self::getWalletsByProducer($eProducer);
		$cSubscriptionSale = new \Collection();

		foreach($cCustomer as $customer => $eCustomer) {

			$eCustomerWallet = $cCustomerWallet->offsetExists($customer) ? $cCustomerWallet[$customer] : new \selling\Customer();

			$eCustomer['cSubscription'] = $eCustomer['cSubscription']->find(fn(Subscription $eSubscription) => (
				self::isRunning($eSubscription) or
				$eSubscription['pending'] or
				($eCustomerWallet->notEmpty() and $eCustomerWallet['cSubscription']->offsetExists($eSubscription['id']))
			));

			$eCustomer['eCustomerWallet'] = $eCustomerWallet;
			$eCustomer['retired'] = $eCustomerWallet->notEmpty()
				? $eCustomerWallet['retired']
				: ($eCustomer['cSubscription']->notEmpty() and $eCustomer['cSubscription']->first()['customer']['status'] === \selling\Customer::INACTIVE);
			$eCustomer['cSubscriptionPaymentDue'] = $eCustomer['cSubscriptionPayment'];

			// Sans clone : la prochaine distribution se pose sur les souscriptions de la fiche.
			$cSubscriptionSale->mergeCollection($eCustomer['cSubscription']->find(fn(Subscription $eSubscription) => ($eSubscription['dueMode'] === 'sale' and self::isRunning($eSubscription)), clone: FALSE), reindex: FALSE);

		}

		SubscriptionDistributionLib::fillSubscriptionsNextDistribution($cSubscriptionSale);

		$periods = self::getInvoicePeriodsByProducer($eProducer, $cCustomer);

		foreach($cCustomer as $eCustomer) {

			$eCustomer['invoicePeriods'] = self::findInvoicePeriods($periods, $eCustomer['toInvoiceDates']);

			// Dans l'ordre de `DUE_MODES`, celui où l'écran dit les modes.
			$nextAt = array_intersect_key(array_fill_keys(self::DUE_MODES, NULL), array_flip($eCustomer['cSubscription']->getColumn('dueMode')));

			foreach($eCustomer['cSubscription'] as $eSubscription) {

				$date = match($eSubscription['dueMode']) {
					'sale' => ($cSubscriptionSale->offsetExists($eSubscription['id']) and $eSubscription['eDistributionNext']->notEmpty()) ? $eSubscription['eDistributionNext']['shopDate']['deliveryDate'] : NULL,
					'scheduled' => $eCustomer['scheduledNextAt']['scheduled'],
					'invoice', 'wallet' => NULL
				};

				if($date !== NULL and ($nextAt[$eSubscription['dueMode']] === NULL or $date < $nextAt[$eSubscription['dueMode']])) {
					$nextAt[$eSubscription['dueMode']] = $date;
				}

			}

			$eCustomer['nextAt'] = $nextAt;

		}

		return $cCustomer;

	}

	/**
	 * Les lignes du bureau : une par cagnotte du rattachement, avec ses seules souscriptions en cagnotte,
	 * sans pièce du producteur.
	 */
	private static function getCustomersForCollective(Producer $eProducer): \Collection {

		$cCustomer = new \Collection();

		foreach($eProducer['cCustomerWallet'] as $customer => $eCustomerWallet) {

			// Des copies : le mode se pose sur la ligne, pas sur la cagnotte que le rattachement garde.
			$cSubscription = $eCustomerWallet['cSubscription']->find();

			foreach($cSubscription as $eSubscription) {
				[$eSubscription['paymentModeEffective'], $eSubscription['invoicingEffective']] = SubscriptionLib::getPaymentMode($eSubscription);
				$eSubscription['dueMode'] = 'wallet';
			}

			$cCustomer[$customer] = new \selling\Customer([
				'id' => $eCustomerWallet['id'],
				'name' => $eCustomerWallet['name'],
				'cSubscription' => $cSubscription,
				'eCustomerWallet' => $eCustomerWallet,
				'retired' => $eCustomerWallet['retired'],
				'cSaleOwed' => new \Collection(),
				'cInvoiceOwed' => new \Collection(),
				'cSubscriptionPaymentDue' => new \Collection(),
				'eDistributionSheet' => new Distribution(),
				'toInvoice' => 0.0,
				'invoicePeriods' => [],
				'nextAt' => ['wallet' => NULL]
			]);

		}

		return $cCustomer;

	}

	/**
	 * Ce qui est à demander à l'adhérent, posé sur sa fiche avec son retard et sa date, puis les deux
	 * parts de son solde, libre et réservée aux échéances, et ce qui reste à rendre
	 * (`getCustomersByProducer()`).
	 */
	private static function fillAsk(\selling\Customer $eCustomer): void {

		$today = \Clock::date();
		$eCustomerWallet = $eCustomer['eCustomerWallet'];

		$walletAsk = ($eCustomerWallet->notEmpty() and $eCustomerWallet['due']) ? $eCustomerWallet['missing'] : 0.0;

		$eCustomer['balance'] = $eCustomerWallet->empty() ? NULL : $eCustomerWallet['balanceFree'];
		$eCustomer['balanceReserved'] = $eCustomerWallet->empty() ? 0.0 : $eCustomerWallet['balanceReserved'];
		$eCustomer['toReturn'] = $eCustomerWallet->empty() ? 0.0 : $eCustomerWallet['toReturn'];

		$eCustomer['ask'] = SubscriptionLib::getAmountSum(
			$walletAsk,
			...array_values($eCustomer['cSaleOwed']->getColumn('owed')),
			...array_values($eCustomer['cInvoiceOwed']->getColumn('owed')),
			...array_values($eCustomer['cSubscriptionPaymentDue']->getColumn('amount'))
		);

		$eCustomer['askNext'] = ($walletAsk > 0.0) ? $eCustomerWallet['uncoveredAt'] : NULL;

		// Une vente est due le jour de sa livraison, une facture à son échéance quand elle en porte une, une
		// échéance à sa date.
		$dates = array_merge(
			array_values($eCustomer['cSaleOwed']->getColumn('deliveredAt')),
			array_values(array_filter($eCustomer['cInvoiceOwed']->getColumn('dueDate'), fn(?string $date) => $date !== NULL)),
			array_values($eCustomer['cSubscriptionPaymentDue']->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->isRemaining())->getColumn('dueAt'))
		);

		$late = array_filter($dates, fn(string $date) => $date < $today);

		$eCustomer['askLate'] = ($late === []) ? NULL : (int)round((strtotime($today) - strtotime(min($late))) / 86400);

	}

	/**
	 * Les périodes que le menu « Facturer » de la fiche de chaque contrat propose, pour les contrats dont
	 * un adhérent a une livraison à facturer : le chemin de la fiche du contrat (`page/contract.p.php`),
	 * sans recalcul. Chaque période porte son contrat (`eContract`) et sa clé (`period`), qui voyage dans
	 * l'adresse de l'écran de facturation (`ContractUi::urlInvoice()`).
	 *
	 * @return array<int, array<string, array>> par identifiant de contrat, puis par clé de période
	 */
	private static function getInvoicePeriodsByProducer(Producer $eProducer, \Collection $cCustomer): array {

		$contracts = [];

		foreach($cCustomer as $eCustomer) {
			$contracts = array_merge($contracts, array_keys($eCustomer['toInvoiceDates']));
		}

		if($contracts === []) {
			return [];
		}

		$cContract = Contract::model()
			->select(Contract::getSelection())
			->whereId('IN', array_unique($contracts))
			->getCollection(NULL, NULL, 'id');

		$periodsByContract = [];

		foreach($cContract as $eContract) {

			$periodsByContract[$eContract['id']] = [];

			$invoiced = SubscriptionLib::getInvoicedByContract($eContract);
			$periods = ContractLib::getInvoicePeriods($eContract, $invoiced);

			if($periods === []) {
				continue;
			}

			foreach(SaleLib::getInvoicePeriodsWithSales($eProducer['producer'], $invoiced, $periods) as $period => $values) {
				$periodsByContract[$eContract['id']][$period] = ['eContract' => $eContract, 'period' => $period] + $values;
			}

		}

		return $periodsByContract;

	}

	/**
	 * Parmi les périodes à facturer, celles de son rythme qui contiennent une livraison à facturer de
	 * l'adhérent : facturer une période facture tous les adhérents du contrat, et la ligne ne propose que
	 * celles qui le concernent.
	 *
	 * @param array<int, array<string, string[]>> $toInvoiceDates par contrat, puis par rythme
	 */
	private static function findInvoicePeriods(array $periodsByContract, array $toInvoiceDates): array {

		$periods = [];

		foreach($toInvoiceDates as $contract => $datesByInvoicing) {

			foreach($periodsByContract[$contract] as $values) {

				// Les périodes du contrat suivent le rythme de chacun de ses adhérents, et une dérogation
				// donne à celui-ci un rythme que les autres n'ont pas : une période d'un autre rythme ne
				// porte aucune de ses livraisons.
				foreach($datesByInvoicing[$values['invoicing']] ?? [] as $date) {

					if($date >= $values['start'] and $date <= $values['end']) {
						$periods[] = $values;
						break;
					}

				}

			}

		}

		return $periods;

	}

	/**
	 * Le reste à venir de chaque souscription de l'adhérent sur ce rattachement, pour l'en-tête
	 * « À venir » de son historique, un rang par contrat : par la cagnotte, ce que ses dates à venir lui
	 * prendront (`upcomingBySubscription`, `WalletLib::fillCoverageByCustomers()`), aux autres modes son
	 * `dueAmount` (`getDueByProducer()`). Seules les souscriptions qui ont encore un montant à venir,
	 * rangées par nom de contrat, chacune avec son contrat et son mode (`dueMode`). Une souscription par la
	 * cagnotte a un second rang, à `dueMode` `invoice`, pour ses livraisons qu'une facture demandera. Le
	 * rattachement porte ses cagnottes (`WalletLib::fillByProducer()`).
	 *
	 * ⚠️ Une lecture du producteur : elle rend aussi ce qui reste dû sur ses ventes, ses factures et ses
	 * échéances, que le bureau ne lit pas (B1, comme `getCustomersByProducer()` au bureau). Un appelant du
	 * bureau ne garde que `dueMode` à `wallet`.
	 *
	 * @return array<int|string, array{eSubscription: Subscription, amount: float}> par identifiant de souscription,
	 *   suivi de `-invoice` pour le second rang d'une cagnotte
	 */
	public static function getUpcomingByCustomer(Producer $eProducer, \selling\Customer $eCustomer): array {

		$eProducer->expects(['id', 'producer', 'cCustomerWallet']);
		$eCustomer->expects(['id']);

		$cCustomer = self::getDueByProducer($eProducer, $eCustomer);

		if($cCustomer->offsetExists($eCustomer['id']) === FALSE) {
			return [];
		}

		$eCustomerWallet = $eProducer['cCustomerWallet']->offsetExists($eCustomer['id']) ? $eProducer['cCustomerWallet'][$eCustomer['id']] : new \selling\Customer();

		$collator = \L::getCollator(TRUE);

		$cSubscription = $cCustomer[$eCustomer['id']]['cSubscription']
			->sort(fn(Subscription $e1, Subscription $e2) => $collator->compare($e1['contract']['name'], $e2['contract']['name']) ?: ($e1['id'] <=> $e2['id']));

		$upcoming = [];

		foreach($cSubscription as $eSubscription) {

			if($eSubscription['dueMode'] === 'wallet') {
				$amount = $eCustomerWallet->empty() ? 0.0 : $eCustomerWallet['upcomingBySubscription'][$eSubscription['id']];
			} else {
				$amount = $eSubscription['dueAmount'];
			}

			if($amount > 0.0) {
				$upcoming[$eSubscription['id']] = ['eSubscription' => $eSubscription, 'amount' => $amount];
			}

			if($eSubscription['dueMode'] === 'wallet' and $eSubscription['dueAmount'] > 0.0) {
				$upcoming[$eSubscription['id'].'-invoice'] = [
					'eSubscription' => (clone $eSubscription)->merge(['dueMode' => 'invoice']),
					'amount' => $eSubscription['dueAmount']
				];
			}

		}

		return $upcoming;

	}

	/**
	 * Les échéances que le producteur a notées réglées pour cet adhérent, sur les contrats de ce
	 * rattachement, la dernière notée en tête : les lignes « Échéance réglée » de son historique. Elles se
	 * lisent avec ce qu'`acceptUnpay()` interroge, pour la roue qui annule, et avec qui les a notées
	 * (`paidBy`).
	 *
	 * ⚠️ Une lecture du producteur : une échéance se note réglée chez lui, et
	 * `paidBy` nomme son équipe. Le bureau ne lit pas ses échéances (B1) et ne l'appelle pas.
	 */
	public static function getPaidByCustomer(Producer $eProducer, \selling\Customer $eCustomer): \Collection {

		$eProducer->expects(['id']);
		$eCustomer->expects(['id']);

		$selection = self::getForPaySelection();
		$selection['paidBy'] = ['firstName', 'lastName', 'vignette'];
		$selection['subscription']['contract'][] = 'name';

		return SubscriptionPayment::model()
			->select($selection)
			->whereSubscription('IN', new SubscriptionModel()
				->select('id')
				->whereContract('IN', new ContractModel()->select('id')->whereProducer($eProducer)->getSql('t'))
				->whereCustomerProducer($eCustomer)
				->getSql())
			->wherePaidAt('!=', NULL)
			->sort(['paidAt' => SORT_DESC, 'id' => SORT_DESC])
			->getCollection(NULL, NULL, 'id');

	}

	/**
	 * Ajoute à l'adhérent ce qu'une ligne de l'AMAP doit sur sa vente ou sa facture. La pièce entre une
	 * fois dans `cSaleOwed` ou `cInvoiceOwed`, ses lignes y additionnent leur `owed`, et
	 * `cSubscriptionOwed` garde les souscriptions de ces lignes, que l'onglet Règlements nomme.
	 */
	private static function addOwed(\selling\Customer $eCustomer, \selling\Sale|\selling\Invoice $ePayer, Subscription $eSubscription, float $amount): void {

		$property = ($ePayer instanceof \selling\Sale) ? 'cSaleOwed' : 'cInvoiceOwed';

		if($eCustomer[$property]->offsetExists($ePayer['id']) === FALSE) {
			$ePayer['owed'] = 0.0;
			$ePayer['cSubscriptionOwed'] = new \Collection();
			$eCustomer[$property][$ePayer['id']] = $ePayer;
		}

		$eCustomer[$property][$ePayer['id']]['owed'] = SubscriptionLib::getAmountSum($eCustomer[$property][$ePayer['id']]['owed'], $amount);
		$eCustomer[$property][$ePayer['id']]['cSubscriptionOwed'][$eSubscription['id']] = $eSubscription;

	}

	/**
	 * Ce que chaque ligne de l'AMAP d'une vente ou d'une facture réglée en partie doit encore. La pièce
	 * peut porter d'autres lignes que celles de l'AMAP, qui gardent leur part de ce qui reste dû : celles
	 * de l'AMAP prennent la leur au prorata de leur montant, arrondie une fois pour toutes, puis partagée
	 * entre elles le reste d'arrondi sur la dernière (`splitByShares()`), pour que leur somme retombe au
	 * centime. Lu par `SaleLib::getOwedBySubscriptions()`.
	 *
	 * La pièce (`fillSettledByInvoices()`, `SaleLib::fillSettledBySales()`) ne partage que ce qui se règle
	 * hors de la cagnotte : les échéances et le solde demandent déjà le reste, dont les lignes ne se
	 * passent pas ici.
	 *
	 * @return array<int, float> ce que chaque ligne doit encore, par identifiant de ligne
	 */
	public static function getOwedByItems(\selling\Sale|\selling\Invoice $ePayer, \Collection $cItem): array {

		$amounts = $cItem->getColumn('netPriceIncludingVat', 'id');
		$amountsTotal = SubscriptionLib::getAmountSum(...array_values($amounts));

		// Des lignes à 0 € n'ont rien à partager, et le partage au prorata diviserait par leur somme.
		if($amountsTotal === 0.0) {
			return array_fill_keys(array_keys($amounts), 0.0);
		}

		$amountOwed = round($amountsTotal - self::getSettledShare($ePayer, $amountsTotal, $ePayer['paymentAmount'], $ePayer['paidWallet']), 2);

		return self::splitByShares($amountOwed, $amounts);

	}

	/**
	 * Pose sur ces factures, indexées par identifiant, de quoi partager leurs règlements entre
	 * l'échéancier et le reste (`getSettledShare()`) :
	 * - `amountWallet`, ce que valent leurs lignes réglées par l'échéancier, la seule part d'une facture
	 *   que la cagnotte demande ;
	 * - `amountOutside`, ce que vaut le reste de la facture ;
	 * - `paidWallet`, ce que la cagnotte leur a réglé.
	 *
	 * `SaleLib::fillSettledBySales()` pose les mêmes sur une vente.
	 */
	public static function fillSettledByInvoices(\Collection $cInvoice): void {

		if($cInvoice->empty()) {
			return;
		}

		foreach($cInvoice as $eInvoice) {
			$eInvoice['amountWallet'] = 0.0;
			$eInvoice['paidWallet'] = 0.0;
		}

		$cItem = \selling\Item::model()
			->select([
				'netPriceIncludingVat',
				'sale' => ['invoice'],
				'subscription' => ['paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']]
			])
			->whereSale('IN', new \selling\SaleModel()
				->select('id')
				->whereInvoice('IN', $cInvoice)
				->getSql())
			->whereSubscription('!=', NULL)
			->whereIngredientOf(NULL)
			->getCollection();

		foreach($cItem as $eItem) {

			if(Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eItem['subscription'])[0])) {
				$eInvoice = $cInvoice[$eItem['sale']['invoice']['id']];
				$eInvoice['amountWallet'] = SubscriptionLib::getAmountSum($eInvoice['amountWallet'], $eItem['netPriceIncludingVat']);
			}

		}

		foreach($cInvoice as $eInvoice) {
			$eInvoice['amountOutside'] = round($eInvoice['netPriceIncludingVat'] - $eInvoice['amountWallet'], 2);
		}

		$cPayment = \payment\Payment::model()
			->select(['invoice', 'amountIncludingVat', 'method' => ['fqn']])
			->whereInvoice('IN', $cInvoice)
			->whereStatus(\payment\Payment::PAID)
			->getCollection();

		foreach($cPayment as $ePayment) {

			if($ePayment['method']['fqn'] === \payment\MethodLib::WALLET) {
				$eInvoice = $cInvoice[$ePayment['invoice']['id']];
				$eInvoice['paidWallet'] = round($eInvoice['paidWallet'] + $ePayment['amountIncludingVat'], 2);
			}

		}

	}

	/**
	 * Ce que `$paid`, encaissé sur cette vente ou cette facture, règle de la part que la cagnotte y
	 * demande (`amountWallet`, posé par `fillSettledByInvoices()` ou `SaleLib::fillSettledBySales()`).
	 *
	 * La cagnotte (`$paidWallet`, compris dans `$paid`) règle d'abord sa part, les autres règlements
	 * d'abord le reste, et chacun déborde sur l'autre part une fois la sienne soldée (décision du
	 * 2026-12-22).
	 */
	public static function getSettledWallet(\Element $ePayer, float $paid, float $paidWallet): float {

		$ePayer->expects(['amountWallet', 'amountOutside']);

		return min($ePayer['amountWallet'], round($paidWallet + max(0.0, $paid - $paidWallet - $ePayer['amountOutside']), 2));

	}

	/**
	 * Ce que `$paid`, encaissé sur cette vente ou cette facture, règle de lignes hors de la cagnotte qui
	 * y valent `$amount`, au prorata de ce que la pièce demande hors d'elle (`getSettledWallet()` en dit
	 * l'ordre). Sans part de la cagnotte, c'est le prorata de toute la pièce.
	 */
	public static function getSettledShare(\Element $ePayer, float $amount, float $paid, float $paidWallet): float {

		$ePayer->expects(['amountOutside']);

		// Hors de la cagnotte, il ne reste alors que des lignes à 0 €.
		if($ePayer['amountOutside'] === 0.0) {
			return 0.0;
		}

		return round($amount * ($paid - self::getSettledWallet($ePayer, $paid, $paidWallet)) / $ePayer['amountOutside'], 2);

	}

	/**
	 * Les dates à poser au jour `$on`, toujours une au moins : une souscription sans échéance serait
	 * une souscription que personne ne règle. Une date d'avant `$on` ne se pose pas (RB4). `$on` vaut
	 * aujourd'hui, pour la pose comme pour l'annonce.
	 *
	 * `$fromServed` (`isDueFromServed()`) retire aussi les dates d'avant le premier panier servi : un
	 * adhérent qui arrive en avril ne règle rien en novembre (glaçon C). Sans date à partir de là, la
	 * dernière date porte tout tant qu'elle ne précède pas `$on`, et `$on` ensuite.
	 *
	 * `$paymentMode` est le mode effectif de la souscription (`getScheduleDates()`).
	 *
	 * @param array<string, int|float> $served les dates servies et leur poids (`SubscriptionDistributionLib::fillServedBySubscriptions()`)
	 */
	public static function getDueDates(Contract $eContract, string $paymentMode, array $served, bool $fromServed, string $on): array {

		$paymentDates = self::getScheduleDates($eContract, $paymentMode);

		$from = ($fromServed and $served !== []) ? max($on, array_key_first($served)) : $on;

		$dueDates = array_values(array_filter($paymentDates, fn(string $paymentDate) => ($paymentDate >= $from)));

		if($dueDates !== []) {
			return $dueDates;
		}

		$paymentLast = ($paymentDates === []) ? NULL : max($paymentDates);

		return [($paymentLast !== NULL and $paymentLast >= $on) ? $paymentLast : $on];

	}

	/**
	 * Les dates que garde le nombre de règlements choisi (`Subscription::paymentCount`) : les premières
	 * de `$dueDates`, qui partent déjà du début de la souscription (`isDueFromServed()`), autant qu'il
	 * en manque aux échéances gardées (`$datesKept`) pour faire ce nombre. Une souscription en 3 fois
	 * n'en porte jamais 4, ni après une repose, ni après un changement de formule.
	 *
	 * Le nombre ne se lit que sous l'échéancier, selon le mode effectif : une dérogation vers un autre
	 * mode le garde en base sans le lire. Il ne se relit pas contre les nombres
	 * du contrat, et un nombre que le producteur a décoché depuis reste celui de la souscription.
	 * `NULL` garde toutes les dates.
	 *
	 * @param string[] $dueDates les dates à poser, rangées (`getDueDates()`)
	 * @param string[] $datesKept les dates des échéances que la souscription garde
	 */
	public static function getDueDatesCounted(array $dueDates, string $paymentMode, ?int $paymentCount, array $datesKept = []): array {

		if(
			$paymentCount === NULL or
			Contract::isScheduleMode($paymentMode) === FALSE
		) {
			return $dueDates;
		}

		$missing = $paymentCount - count(array_diff($datesKept, $dueDates));

		return array_slice($dueDates, 0, max(0, $missing));

	}

	/**
	 * Les dates que la pose écrit pour cette souscription (`createBySubscription()`).
	 *
	 * `$eSubscription` porte `startAt`, `paymentCount` et ses dates servies
	 * (`SubscriptionDistributionLib::fillServedBySubscriptions()`). `$paymentMode` est son mode
	 * effectif, et `$datesKept` les dates des échéances qu'elle garde (`getDueDatesCounted()`).
	 */
	public static function getDueDatesBySubscription(Contract $eContract, Subscription $eSubscription, string $paymentMode, array $datesKept = []): array {

		$eSubscription->expects(['startAt', 'paymentCount', 'served']);

		$dueDates = self::getDueDates($eContract, $paymentMode, $eSubscription['served'], self::isDueFromServed($eContract, $eSubscription['startAt']), \Clock::date());

		return self::getDueDatesCounted($dueDates, $paymentMode, $eSubscription['paymentCount'], $datesKept);

	}

	/**
	 * Les dates que le contrat donne à une souscription réglée selon `$paymentMode`, son mode effectif,
	 * avant que `getDueDates()` n'en retire les passées. Sous l'échéancier, les échéances du contrat
	 * (`Contract::hasPaymentSchedule()`). Aucune sinon : un contrat sans échéance se règle au jour de la
	 * pose (RB6).
	 */
	public static function getScheduleDates(Contract $eContract, string $paymentMode): array {

		$eContract->expects(['paymentMode', 'paymentDates']);

		if(
			Contract::isScheduleMode($paymentMode) and
			$eContract->hasPaymentSchedule()
		) {
			return $eContract['paymentDates'];
		}

		return [];

	}

	/**
	 * Le calendrier qu'une souscription réglée ainsi reçoit du contrat, `NULL` sous les modes qui ne
	 * posent aucune échéance (`Contract::createsPayments()`). Le contrat (`ContractLib::update()`) et
	 * la dérogation d'une souscription (`SubscriptionLib::update()`) le comparent avant et après leur
	 * écriture : un calendrier qui change repose les échéances, un calendrier égal ne fait que
	 * repartager les montants.
	 */
	public static function getSchedule(Contract $eContract, string $paymentMode): ?array {

		if(Contract::createsPayments($paymentMode) === FALSE) {
			return NULL;
		}

		return self::getScheduleDates($eContract, $paymentMode);

	}

	/**
	 * Les échéances d'une souscription partent-elles de son premier panier servi (`getDueDates()`) ?
	 *
	 * Oui pour un adhérent arrivé après le début du contrat : les dates d'avant son arrivée règlent des
	 * paniers qu'il ne reçoit pas. Non pour celui qui commence avec le contrat : les dates que le
	 * producteur pose avant la première distribution sont un règlement d'avance, que l'adhérent doit
	 * comme les autres.
	 */
	public static function isDueFromServed(Contract $eContract, string $startAt): bool {

		$eContract->expects(['startAt']);

		return ($startAt > $eContract['startAt']);

	}

	/**
	 * L'échéancier qu'une souscription signée aujourd'hui recevrait, avant qu'elle existe : ce que le
	 * formulaire annonce sous « Mon règlement » (G10-15). Un montant par date de `getDueDates()`,
	 * partagé à l'euro et au minimum par échéance (`splitByEuro()`), comme `fillAmounts()` le partagera
	 * à la signature. Vide hors de l'échéancier. Un échéancier publié sans date annonce ce que la
	 * signature écrit, tout le montant le jour même.
	 *
	 * `$paymentCount` est le nombre de règlements de la souscription construite
	 * (`getDueDatesCounted()`), `NULL` pour toutes les dates.
	 *
	 * `$amount` vaut `NULL` tant qu'aucune formule n'est choisie : les dates s'annoncent quand même.
	 * Le partage ne s'écrit qu'ici : à chaque geste, le formulaire redemande cet échéancier au serveur
	 * (`subscription:planned`), le navigateur n'arrondissant pas un demi-centime comme `round()`.
	 *
	 * `$served` porte les dates que le formulaire retient, et leur poids
	 * (`SubscriptionLib::prepareServed()`), et `$startAt` le début de la souscription, `NULL` pour une
	 * souscription qui commence avec le contrat. Sans dates, l'échéancier part d'aujourd'hui à parts
	 * égales.
	 *
	 * @return array<string, ?float> le montant de chaque échéance, par date
	 */
	public static function getPlanned(Contract $eContract, ?float $amount, array $served = [], ?string $startAt = NULL, ?int $paymentCount = NULL): array {

		$eContract->expects(['startAt', 'paymentMode', 'paymentDates']);

		if($eContract->asksPaymentDates() === FALSE) {
			return [];
		}

		$dueDates = self::getDueDates($eContract, $eContract['paymentMode'], $served, self::isDueFromServed($eContract, $startAt ?? $eContract['startAt']), \Clock::date());
		$dueDates = self::getDueDatesCounted($dueDates, $eContract['paymentMode'], $paymentCount);

		if($amount === NULL) {
			return array_fill_keys($dueDates, NULL);
		}

		$planned = self::splitByEuro(self::getAmountPlanned($amount), $dueDates, $eContract->getPaymentMin());

		// Les dernières dates restent à 0 € quand le montant ne leur laisse pas un euro chacune, et la
		// fiche les cache (`findDue()`) : l'annonce aussi, en gardant la première, qui porte tout.
		return array_slice($planned, 0, max(1, count(array_filter($planned, fn(float $due) => $due > 0.0))), TRUE);

	}

	/**
	 * Les cartes du nombre de règlements (`SubscriptionUi::getPaymentCountChoices()`), une par nombre
	 * réel d'échéances : `payments`, le nombre d'échéances de l'échéancier que `getPlanned()` annonce,
	 * `counts`, les nombres proposés qui y mènent, la plus petite et la plus grande échéance, égales
	 * quand toutes valent le même, `NULL` aux deux tant qu'aucun montant ne se chiffre, et `about`,
	 * vrai quand la plus grande ne dépasse la plus petite que de centimes : la carte dit alors un
	 * montant approché, et sinon les deux montants, une dernière qui porte des euros de plus ne se
	 * disant pas « environ » (23,99 € en 12 font onze échéances de 1 € et une de 12,99 €).
	 *
	 * Le minimum par échéance (`Contract::getPaymentMin()`) peut donner le même échéancier à deux
	 * nombres proposés : ils font une seule carte, rangée sous le plus petit (ce qu'elle poste est dans
	 * `SubscriptionUi::getPaymentCountChoices()`), et le partage du serveur rend le même échéancier
	 * pour l'un ou l'autre (décidé le 2026-11-25,
	 * planche amap-b25-minimum). Une seule entrée ne se choisit pas, et la phrase du règlement dit son
	 * nombre réel. Vide quand le contrat ne propose aucun nombre.
	 *
	 * @return array<int, array{payments: int, counts: int[], min: ?float, max: ?float, about: bool}> par plus petit nombre proposé de chaque carte
	 */
	public static function getPlannedByCount(Contract $eContract, ?float $amount, array $served = [], ?string $startAt = NULL): array {

		$eContract->expects(['paymentCounts']);

		if($eContract->asksPaymentCounts() === FALSE or $eContract['paymentCounts'] === NULL) {
			return [];
		}

		$byPayments = [];

		// Les nombres sont rangés à l'écriture (`Contract::paymentCounts.integers`) : le premier d'une carte
		// est son plus petit.
		foreach($eContract['paymentCounts'] as $paymentCount) {

			$planned = self::getPlanned($eContract, $amount, $served, $startAt, $paymentCount);
			$payments = count($planned);

			if(array_key_exists($payments, $byPayments)) {
				$byPayments[$payments]['counts'][] = $paymentCount;
				continue;
			}

			$amounts = array_filter($planned, fn(?float $due) => $due !== NULL);
			$min = ($amounts === []) ? NULL : min($amounts);
			$max = ($amounts === []) ? NULL : max($amounts);

			$byPayments[$payments] = [
				'payments' => $payments,
				'counts' => [$paymentCount],
				'min' => $min,
				'max' => $max,
				'about' => ($min !== $max and round($max - $min, 2) < 1.0)
			];

		}

		$byCount = [];

		foreach($byPayments as $planned) {
			$byCount[$planned['counts'][0]] = $planned;
		}

		return $byCount;

	}

	/**
	 * Le montant qu'une souscription signée aujourd'hui devrait, au centime comme `getAmountDue()` le
	 * pose à la signature : c'est lui que `getPlanned()` partage, et lui que le formulaire de
	 * l'adhérent annonce à côté de l'échéancier. Un prix au millième partagé tel quel décalerait d'un
	 * centime la première et la dernière échéance. `NULL` sans formule choisie.
	 */
	public static function getAmountPlanned(?float $amount): ?float {
		return ($amount === NULL) ? NULL : round($amount, 2);
	}

	/**
	 * Le prix d'une distribution tel que le mode de règlement le fait payer. Réglée date par date, à
	 * la distribution, par la cagnotte ou par l'échéancier, dont la cagnotte débite chaque vente, chaque
	 * date se paie au centime, celui de sa ligne de vente : le contrat est la somme de ces dates, et 47
	 * distributions à 3,335 € valent 47 × 3,34 € = 156,98 €. Réglé sur facture, le contrat se paie d'un
	 * bloc : le prix garde sa précision, et seul le total s'arrondit (`getAmountPlanned()`), à 156,75 €.
	 *
	 * Un panier reporté ne fait pas de ligne à lui : la date qui l'accueille le sert sur la ligne de la
	 * souscription, de quantité 2 (`SaleLib::aggregateCustomers()`). C'est pourquoi cette ligne porte
	 * le prix unitaire de `getUnitPricePaid()`, et non celui de la souscription.
	 *
	 * La saison, ses dates, les conditions du contrat et le changement de formule passent par ici
	 * plutôt que de composer `SubscriptionLib::getAmountDistribution()` eux-mêmes : deux compositions
	 * ne se répondent que jusqu'à ce que l'une change d'arrondi.
	 */
	public static function getAmountDistributionPaid(string $paymentMode, ?float $unitPrice, float $number): float {

		$amountDistribution = SubscriptionLib::getAmountDistribution($unitPrice, $number);

		return match($paymentMode) {
			Contract::SALE, Contract::WALLET, Contract::SCHEDULE => self::getAmountPlanned($amountDistribution),
			Contract::INVOICE => $amountDistribution
		};

	}

	/**
	 * Le prix unitaire que porte la ligne de vente d'une date : le prix payé d'une date
	 * (`getAmountDistributionPaid()`) divisé par la quantité de la souscription, à la précision du
	 * prix unitaire d'une ligne de vente (`selling\Item::unitPrice`).
	 *
	 * La ligne réunit sur une seule quantité le panier de la date et ceux qu'un report y amène (R-29),
	 * et `selling` arrondit son prix une seule fois, sur le produit (`\selling\Item::calcPrice()`).
	 * Au prix de la souscription, deux paniers à 3,335 € y vaudraient 6,67 €, quand la saison compte
	 * deux dates à 3,34 € : au prix payé d'une date, la ligne vaut 6,68 €, autant que ses dates.
	 *
	 * Le quotient s'arrondit au dix-millième, et la vente d'une date tombe alors juste au centime :
	 * l'arrondi écarte le prix unitaire d'au plus 0,00005 €, donc le prix d'une ligne de moins de
	 * 100 unités d'au plus 0,005 €, ce qui laisse `round()` sur le centime que comptent ses dates. À
	 * 2,80 kg × 1,33 €, la date se paie 3,72 € et la ligne porte 1,3286 € : 3,72 € la date, 7,44 € avec
	 * un report (arbitrage du 15/10, G11-03c). Réglée sur facture, la souscription garde son prix, que
	 * `getAmountDistributionPaid()` n'arrondit pas.
	 *
	 * Limite connue, admise par le même arbitrage : par la cagnotte, une commande par date garde le prix
	 * de ses cases (`SaleLib::aggregateCustomers()`), et une case reçue en report peut s'écarter d'un
	 * centime de ses dates sur la ligne qui l'additionne à celle de la date. Sous l'échéancier, chaque
	 * case a sa ligne, arrondie seule comme le montant qui la compte
	 * (`SubscriptionDistributionProductLib::getAmountByPaymentMode()`).
	 *
	 * Le calcul se fait en entiers, aux échelles des deux schémas, pour la raison de
	 * `SubscriptionLib::getAmountDistribution()`.
	 */
	public static function getUnitPricePaid(string $paymentMode, ?float $unitPrice, float $number): ?float {

		if($unitPrice === NULL) {
			return NULL;
		}

		return match($paymentMode) {
			Contract::SALE, Contract::WALLET, Contract::SCHEDULE => self::divideAmountPaid($unitPrice, $number),
			Contract::INVOICE => $unitPrice
		};

	}

	/**
	 * Le prix payé d'une date, au centime, divisé par la quantité : `$cents × $scaleUnitPrice ×
	 * $scaleNumber` sur `100 × $numberScaled` donne le quotient à l'échelle du prix unitaire, arrondi
	 * au plus proche.
	 */
	private static function divideAmountPaid(float $unitPrice, float $number): float {

		$scaleUnitPrice = 10 ** \selling\Item::model()->getPropertyDecimal('unitPrice');
		$scaleNumber = 10 ** Subscription::model()->getPropertyDecimal('number');

		$cents = (int)round(self::getAmountDistributionPaid(Contract::SALE, $unitPrice, $number) * 100);
		$numberScaled = (int)round($number * $scaleNumber);

		return round($cents * $scaleUnitPrice * $scaleNumber / (100 * $numberScaled)) / $scaleUnitPrice;

	}

	/**
	 * La pose, puis le montant de chaque échéance. ⚠️ Une boucle sur `self::create()` et non un
	 * `insert()` de collection : c'est dans le Lib que vivent les règles du module, pour un lot comme
	 * pour une ligne.
	 *
	 * Une échéance que la souscription porte déjà ne se repose pas : c'est celle qu'un changement de
	 * formule a gardée (`SubscriptionRequestLib::sign()`), à sa date. Elle garde aussi sa position, et
	 * une échéance nouvelle se reconnaît à sa date et prend la première position libre.
	 *
	 * Une souscription réglée par la cagnotte ou sur facture, selon son mode effectif, dérogation
	 * comprise, ne reçoit aucune échéance (`Contract::createsPayments()`).
	 */
	public static function createBySubscription(Subscription $eSubscription, Contract $eContract): void {
		self::createBySubscriptions(new \Collection([$eSubscription]), $eContract);
	}

	/**
	 * `createBySubscription()` pour plusieurs souscriptions du même contrat : ce que les échéances lisent
	 * et le montant de chacune se lisent en une fois, la pose reste ligne à ligne.
	 */
	private static function createBySubscriptions(\Collection $cSubscription, Contract $eContract): void {

		$cSubscription->expects(['id', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']]);
		$eContract->expects(['startAt', 'paymentMode', 'paymentDates']);

		$cSubscriptionScheduled = $cSubscription->find(fn(Subscription $eSubscription) => Contract::createsPayments(SubscriptionLib::getPaymentMode($eSubscription)[0]));

		if($cSubscriptionScheduled->empty()) {
			return;
		}

		// Les échéances se calent sur les dates servies, lues sur les lignes de la souscription : ses
		// dates s'écrivent toujours avant ses échéances. Le début se relit avec elles, pour que les
		// échéances reposent sur une seule écriture, celle que la base tient, quel que soit le chemin
		// qui les pose (création, signature, changement de formule, dates du contrat).
		$cSubscriptionServed = Subscription::model()
			->select(['id', 'startAt', 'paymentCount'])
			->whereId('IN', $cSubscriptionScheduled)
			->getCollection(NULL, NULL, 'id');

		SubscriptionDistributionLib::fillServedBySubscriptions($cSubscriptionServed);

		foreach($cSubscriptionScheduled as $eSubscription) {
			self::createMissing($eSubscription, $eContract, $cSubscriptionServed[$eSubscription['id']]);
		}

		self::recalculateBySubscriptions($cSubscriptionScheduled);

	}

	/** Les échéances du calendrier que la souscription ne porte pas encore, sans montant : `recalculateBySubscriptions()` le pose. */
	private static function createMissing(Subscription $eSubscription, Contract $eContract, Subscription $eSubscriptionServed): void {

		$paymentMode = SubscriptionLib::getPaymentMode($eSubscription)[0];

		$cSubscriptionPaymentKept = SubscriptionPayment::model()
			->select(['dueAt', 'position'])
			->whereSubscription($eSubscription)
			->getCollection();

		$datesKept = $cSubscriptionPaymentKept->getColumn('dueAt');
		$positionsKept = $cSubscriptionPaymentKept->getColumn('position');

		$dueDates = self::getDueDatesBySubscription($eContract, $eSubscriptionServed, $paymentMode, $datesKept);

		$position = 0;

		foreach(array_diff($dueDates, $datesKept) as $dueAt) {

			do {
				$position++;
			} while(in_array($position, $positionsKept, TRUE));

			self::create(new SubscriptionPayment([
				'subscription' => $eSubscription,
				'position' => $position,
				'dueAt' => $dueAt
			]));

		}

	}

	/**
	 * La pose refaite : à la signature, un brouillon a pu attendre assez longtemps pour que des
	 * dates soient passées, et ces dates ne doivent pas rester dues. Une échéance réglée reste à sa
	 * date, que la pose ne reprend pas (`createBySubscription()`), comme une échéance marquée que le
	 * changement de formule vient de lui passer (`moveMarkedBySubscription()`).
	 */
	public static function synchronizeBySubscription(Subscription $eSubscription, Contract $eContract): void {

		Subscription::model()->beginTransaction();

			self::deleteUnpaidBySubscription($eSubscription, keepMarked: TRUE);
			self::createBySubscription($eSubscription, $eContract);

		Subscription::model()->commit();

	}

	/**
	 * La pose refaite sur une souscription signée dont le calendrier change : celui du contrat
	 * (`synchronizeByContract()`) ou le sien par une dérogation du bureau (`SubscriptionLib::update()`).
	 * Seules les échéances à venir non
	 * réglées sont reprises : une échéance passée et non réglée reste à sa date (arbitrage du
	 * 19/10), l'adhérent ayant été appelé à la régler à cette date. Une échéance à venir que le
	 * producteur a marquée reste aussi, à sa date et à son montant (`isMarked()`), comme au changement
	 * du nombre d'échéances (`changeCount()`), et la pose se fait autour d'elle. Sous un mode qui ne
	 * pose aucune échéance, la cagnotte ou la facture, rien de la souscription ne reste à régler par
	 * échéance, et elle sort comme les autres.
	 */
	public static function synchronizeUpcomingBySubscription(Subscription $eSubscription, Contract $eContract): void {
		self::synchronizeUpcomingBySubscriptions(new \Collection([$eSubscription]), $eContract);
	}

	/** `synchronizeUpcomingBySubscription()` pour plusieurs souscriptions du même contrat, toutes ou aucune. */
	private static function synchronizeUpcomingBySubscriptions(\Collection $cSubscription, Contract $eContract): void {

		$cSubscription->expects(['id', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']]);

		if($cSubscription->empty()) {
			return;
		}

		Subscription::model()->beginTransaction();

			foreach($cSubscription as $eSubscription) {

				$keepMarked = Contract::createsPayments(SubscriptionLib::getPaymentMode($eSubscription)[0]);

				$cSubscriptionPayment = self::lockForRewrite(SubscriptionPayment::model()
					->select(['id', 'dueAt', 'postponedFrom', 'checkReceivedAt'])
					->whereSubscription($eSubscription)
					->wherePaidAt(NULL)
					->whereDueAt('>=', \Clock::date()));

				foreach($cSubscriptionPayment as $eSubscriptionPayment) {

					if($keepMarked and self::isMarked($eSubscriptionPayment)) {
						continue;
					}

					self::delete($eSubscriptionPayment);

				}

			}

			self::createBySubscriptions($cSubscription, $eContract);

		Subscription::model()->commit();

	}

	/**
	 * Ce que l'échéancier d'une souscription née d'un changement de produit règle pour le produit
	 * remplacé (`getForAmounts()`) : positif, ce qu'il laissait à régler ; négatif, ce qu'il avait réglé
	 * au-delà de ses paniers. Sans lui, la somme des échéances ne fait pas le montant du contrat. Zéro
	 * pour la souscription qu'un changement a remplacée : elle ne garde que ce qu'elle a réglé.
	 */
	public static function getCarried(Subscription $eSubscription): float {

		$cSubscriptionRequest = SubscriptionRequestLib::getSignedBySubscriptions(new \Collection([$eSubscription['id'] => $eSubscription]));

		if(
			$cSubscriptionRequest->empty() or
			$cSubscriptionRequest->contains(fn(SubscriptionRequest $eSubscriptionRequest) => $eSubscriptionRequest['subscription']->is($eSubscription))
		) {
			return 0.0;
		}

		[, , $carried] = self::getForAmounts(new \Collection([$eSubscription['id'] => $eSubscription]));

		return $carried[$eSubscription['id']];

	}

	/**
	 * Ce qu'une souscription remplacée par un changement de produit laisse encore à régler, sur les
	 * échéances de la nouvelle : au plus ce que celles-ci attendent. Zéro pour toute autre souscription.
	 */
	public static function getCarriedOver(Subscription $eSubscription): float {

		$eSubscriptionRequest = SubscriptionRequestLib::getReplacedBySubscription($eSubscription);

		if($eSubscriptionRequest->empty()) {
			return 0.0;
		}

		$eSubscriptionNew = $eSubscriptionRequest['subscriptionNew'];

		$due = self::getBySubscription($eSubscriptionNew)
			->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] === NULL)
			->sum('amount');

		return max(0.0, round(min(self::getCarried($eSubscriptionNew), $due), 2));

	}

	/**
	 * Ce que deviendrait l'échéancier d'une souscription signée à chaque nombre de règlements que le
	 * contrat propose (`changeCount()`), pour les cartes du panneau « Changer de règlement » :
	 * `current`, le nombre d'échéances qui demandent un montant aujourd'hui (`findDue()`), et
	 * `cSubscriptionPayment`, ces échéances ; `amount`, le montant du contrat, `carried`, ce que
	 * l'échéancier règle en plus ou en moins pour le produit remplacé (`getCarried()`), `paid`, ce que la
	 * souscription a réglé, `remaining`, ce qui reste à régler ; et par nombre proposé, `kept`, les échéances gardées, `keptPaid`,
	 * vrai quand elles sont toutes réglées, `payments`, les échéances nouvelles qui demandent un montant,
	 * `min` et `max`, la plus petite et la plus grande, `about`, vrai quand elles ne diffèrent que de
	 * centimes (comme `getPlannedByCount()`), `same`, vrai quand le nombre laisse les échéances
	 * d'aujourd'hui, et `cSubscriptionPayment`, l'échéancier d'après, vide quand le nombre ne laisse
	 * aucune échéance au reste dû. Vide quand la souscription ne change pas de nombre (`Subscription::acceptUpdatePaymentCount()`), et pour celle qu'un changement de formule a
	 * remplacée, qui ne règle plus que ce qu'elle a réglé (`getForAmounts()`).
	 *
	 * @return array{current: int, cSubscriptionPayment: \Collection, amount: float, carried: float, paid: float, remaining: float, counts: array<int, array{kept: int, keptPaid: bool, payments: int, min: ?float, max: ?float, about: bool, cSubscriptionPayment: \Collection}>}|array{}
	 */
	public static function getCountChanges(Subscription $eSubscription): array {

		if(
			$eSubscription->acceptUpdatePaymentCount() === FALSE or
			Subscription::model()->whereId($eSubscription)->where(SubscriptionRequestLib::getReplacedSql())->exists()
		) {
			return [];
		}

		[$cSubscriptionPayment, $amountDue, $dates, $amount, $amountCarried] = self::getForCount($eSubscription);

		$cSubscriptionPaymentKept = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => self::isAmountFixed($eSubscriptionPayment));
		$cSubscriptionPaymentPaid = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] !== NULL);
		$cSubscriptionPaymentCurrent = self::findDue($cSubscriptionPayment);

		$counts = [];

		foreach($eSubscription['contract']['paymentCounts'] as $paymentCount) {

			$cSubscriptionPaymentNew = self::findDue(self::getCountPlanned($eSubscription, $cSubscriptionPaymentKept, $dates, $amountDue, $paymentCount));

			$cSubscriptionPaymentCounted = new \Collection();

			if($cSubscriptionPaymentNew->notEmpty()) {

				$cSubscriptionPaymentCounted
					->mergeCollection($cSubscriptionPaymentKept)
					->mergeCollection($cSubscriptionPaymentNew)
					->sort(['dueAt' => SORT_ASC]);

				foreach($cSubscriptionPaymentCounted as $eSubscriptionPaymentCounted) {
					$eSubscriptionPaymentCounted['amountBefore'] = $eSubscriptionPaymentCounted['amount'];
				}

			}

			$amounts = $cSubscriptionPaymentNew->getColumn('amount');
			$min = ($amounts === []) ? NULL : min($amounts);
			$max = ($amounts === []) ? NULL : max($amounts);

			$counts[$paymentCount] = [
				'kept' => $cSubscriptionPaymentKept->count(),
				'keptPaid' => ($cSubscriptionPaymentPaid->count() === $cSubscriptionPaymentKept->count()),
				'payments' => $cSubscriptionPaymentNew->count(),
				'min' => $min,
				'max' => $max,
				'about' => ($min !== $max and round($max - $min, 2) < 1.0),
				'same' => self::isSameSchedule($cSubscriptionPaymentCounted, $cSubscriptionPaymentCurrent),
				'cSubscriptionPayment' => $cSubscriptionPaymentCounted
			];

		}

		foreach($cSubscriptionPaymentCurrent as $eSubscriptionPaymentCurrent) {
			$eSubscriptionPaymentCurrent['amountBefore'] = $eSubscriptionPaymentCurrent['amount'];
		}

		$amountPaid = $cSubscriptionPaymentPaid->sum('amount');

		return [
			'current' => $cSubscriptionPaymentCurrent->count(),
			'checkExpected' => self::isCheckExpected($eSubscription),
			'cSubscriptionPayment' => $cSubscriptionPaymentCurrent,
			'amount' => $amount,
			'carried' => $amountCarried,
			'paid' => $amountPaid,
			'remaining' => max(0.0, round(SubscriptionLib::getAmountSum($amountDue, -$amountPaid), 2)),
			'counts' => $counts
		];

	}

	/**
	 * Deux échéanciers qui demandent les mêmes montants aux mêmes dates : un nombre dont les dernières
	 * dates sont passées se partage sur celles qui restent, comme un nombre plus petit.
	 */
	private static function isSameSchedule(\Collection $cSubscriptionPayment1, \Collection $cSubscriptionPayment2): bool {

		$getAmounts = function(\Collection $cSubscriptionPayment): array {

			$amounts = [];

			foreach($cSubscriptionPayment as $eSubscriptionPayment) {
				$amounts[] = $eSubscriptionPayment['dueAt'].' '.round($eSubscriptionPayment['amount'], 2);
			}

			sort($amounts);

			return $amounts;

		};

		return ($getAmounts($cSubscriptionPayment1) === $getAmounts($cSubscriptionPayment2));

	}

	/**
	 * Le producteur change le nombre d'échéances d'une souscription signée (`Subscription::paymentCount`),
	 * dans la transaction de `SubscriptionLib::update()`, avant que le nombre ne s'écrive. Les échéances
	 * réglées et passées restent telles quelles (`isAmountFixed()`) et comptent dans le nombre ; les
	 * autres sortent, et ce qui reste dû se partage à l'euro sur les premières dates à venir du contrat
	 * (`getCountPlanned()`), dont le partage tient ensuite aux recalculs (`getPlanKeys()`). Aucun
	 * e-mail : l'adhérent lit son échéancier dans son espace.
	 *
	 * Rend faux, sans rien écrire, quand le nombre ne laisserait aucune échéance au reste dû, jugé sur
	 * les échéances relues sous verrou : une note validée depuis l'affichage compte.
	 */
	public static function changeCount(Subscription $eSubscription): bool {

		$eSubscription->expects(['id', 'paymentCount', 'startAt', 'contract' => ['startAt', 'paymentMode', 'paymentDates', 'paymentMin']]);

		SubscriptionPayment::model()
			->select(['id'])
			->whereSubscription($eSubscription)
			->option('for-update')
			->getCollection();

		[$cSubscriptionPayment, $amountDue, $dates] = self::getForCount($eSubscription);

		if($cSubscriptionPayment->count() === $eSubscription['paymentCount']) {
			return TRUE;
		}

		$cSubscriptionPaymentKept = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => self::isAmountFixed($eSubscriptionPayment));
		$cSubscriptionPaymentNew = self::getCountPlanned($eSubscription, $cSubscriptionPaymentKept, $dates, $amountDue, $eSubscription['paymentCount']);

		// Le même jugement que la carte (`getCountChanges()`) : des échéances nouvelles toutes à 0 € ne
		// portent rien du reste dû.
		if(self::findDue($cSubscriptionPaymentNew)->empty()) {
			return FALSE;
		}

		$positionsKept = $cSubscriptionPaymentKept->getColumn('position');

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			if($cSubscriptionPaymentKept->offsetExists($eSubscriptionPayment['id']) === FALSE) {
				self::delete($eSubscriptionPayment);
			}

		}

		$position = 0;

		foreach($cSubscriptionPaymentNew as $eSubscriptionPaymentNew) {

			do {
				$position++;
			} while(in_array($position, $positionsKept, TRUE));

			$eSubscriptionPaymentNew['position'] = $position;

			self::create($eSubscriptionPaymentNew);

		}

		self::recalculateBySubscriptions(new \Collection([$eSubscription]));

		return TRUE;

	}

	/**
	 * Ce que le changement du nombre d'échéances lit : les échéances de la souscription, rangées par
	 * date, ce qu'elle doit, report d'un changement de formule compris (`getAmountDue()`), les dates
	 * à venir du contrat qui ne portent pas déjà une échéance gardée, celles que la pose prendrait
	 * (`getDueDates()`), puis les deux termes de ce qu'elle doit, son montant et le report.
	 *
	 * @return array{\Collection, float, string[], float, float}
	 */
	private static function getForCount(Subscription $eSubscription): array {

		$eContract = $eSubscription['contract'];

		[$cSubscriptionRead, $cSubscriptionPaymentRead, $carried] = self::getForAmounts(new \Collection([$eSubscription['id'] => $eSubscription]));

		$cSubscriptionPayment = $cSubscriptionPaymentRead->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['subscription']->is($eSubscription));

		$eSubscriptionServed = new Subscription(['id' => $eSubscription['id'], 'startAt' => $eSubscription['startAt']]);
		SubscriptionDistributionLib::fillServedBySubscriptions(new \Collection([$eSubscriptionServed]));

		$dueDates = self::getDueDates($eContract, Contract::SCHEDULE, $eSubscriptionServed['served'], self::isDueFromServed($eContract, $eSubscription['startAt']), \Clock::date());

		$datesKept = $cSubscriptionPayment
			->find(fn(SubscriptionPayment $eSubscriptionPayment) => self::isAmountFixed($eSubscriptionPayment))
			->getColumn('dueAt');

		return [
			$cSubscriptionPayment,
			self::getAmountDue($cSubscriptionRead[$eSubscription['id']], $carried[$eSubscription['id']]),
			array_values(array_diff($dueDates, $datesKept)),
			round($cSubscriptionRead[$eSubscription['id']]['amount'], 2),
			$carried[$eSubscription['id']]
		];

	}

	/**
	 * Les échéances nouvelles d'un échéancier en `$paymentCount` fois, sans rien écrire : autant qu'il
	 * en manque aux gardées, sur les premières `$dates`, et ce qui reste dû après les gardées partagé
	 * entre elles à l'euro, au minimum du contrat (`splitByEuro()`). 600 € dont deux échéances réglées
	 * à 50 € font, en 6 fois, quatre échéances de 125 €. Vide quand le nombre ne dépasse pas celui des
	 * gardées : aucune échéance ne porterait le reste dû.
	 *
	 * `amountCalled` vaut le montant posé : c'est lui que `getPlanKeys()` reconnaît ensuite.
	 */
	private static function getCountPlanned(Subscription $eSubscription, \Collection $cSubscriptionPaymentKept, array $dates, float $amountDue, int $paymentCount): \Collection {

		$datesNew = array_slice($dates, 0, max(0, $paymentCount - $cSubscriptionPaymentKept->count()));

		if($datesNew === []) {
			return new \Collection();
		}

		$amountRemaining = max(0.0, round(SubscriptionLib::getAmountSum($amountDue, -$cSubscriptionPaymentKept->sum('amount')), 2));

		$cSubscriptionPayment = new \Collection();

		foreach(self::splitByEuro($amountRemaining, $datesNew, $eSubscription['contract']->getPaymentMin()) as $dueAt => $amount) {

			$cSubscriptionPayment[] = new SubscriptionPayment([
				'subscription' => $eSubscription,
				'dueAt' => $dueAt,
				'amount' => $amount,
				'amountCalled' => $amount,
				'paidAt' => NULL,
				'checkReceivedAt' => NULL
			]);

		}

		return $cSubscriptionPayment;

	}

	/**
	 * Le producteur a changé ce qui fait le calendrier des échéances (`ContractLib::update()`) : chaque
	 * souscription qui en dépend encore, et dont le calendrier change (`getSchedule()`), est reposée.
	 * Le calendrier se juge souscription par souscription, sur son mode effectif : une dérogation
	 * garde le sien quand le mode du contrat change. Une souscription dont le calendrier ne change pas
	 * garde ses échéances, et celle qui est reposée garde ses échéances passées
	 * (`synchronizeUpcomingBySubscription()`).
	 *
	 * Une souscription résiliée garde ce que sa résiliation lui a laissé, sa borne ayant déjà décidé de
	 * ce qu'elle règle.
	 *
	 * `$eContractBefore` porte, lus en base avant l'écriture, `paymentDates`, `paymentMode` et
	 * `invoicing`.
	 */
	public static function synchronizeByContract(Contract $eContract, Contract $eContractBefore): void {

		$eContract->expects(['id']);
		$eContractBefore->expects(['paymentDates', 'paymentMode', 'invoicing']);

		// Relu et non attendu : la pose lit les dates d'échéance, qu'un changement de mode seul ne
		// poste pas.
		$eContract = ContractLib::getById($eContract['id'], ['id', 'startAt', 'paymentDates', 'paymentMode', 'invoicing']);

		// Les deux souscriptions d'un changement de formule gardent leurs échéances : la signature a
		// reporté sur la nouvelle ce que l'ancienne devait encore (`getForAmounts()`), et les reposer
		// sur le calendrier du contrat effacerait ce que la signature a convenu avec le producteur.
		$cSubscription = Subscription::model()
			->select(['id', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']])
			->whereContract($eContract)
			->whereStatus('!=', Subscription::CANCELED)
			->where('NOT '.SubscriptionRequestLib::getReplacedSql())
			->where('NOT '.SubscriptionRequestLib::getReplacingSql())
			->getCollection();

		$cSubscriptionChanged = $cSubscription->find(function(Subscription $eSubscription) use($eContract, $eContractBefore): bool {

			$eSubscriptionBefore = new Subscription([
				'paymentMode' => $eSubscription['paymentMode'],
				'invoicing' => $eSubscription['invoicing'],
				'contract' => $eContractBefore
			]);

			$scheduleBefore = self::getSchedule($eContractBefore, SubscriptionLib::getPaymentMode($eSubscriptionBefore)[0]);
			$schedule = self::getSchedule($eContract, SubscriptionLib::getPaymentMode($eSubscription)[0]);

			return ($schedule !== $scheduleBefore);

		});

		self::synchronizeUpcomingBySubscriptions($cSubscriptionChanged, $eContract);

	}

	/**
	 * Lues puis supprimées une par une par leur Lib, comme les dates de la souscription
	 * (`SubscriptionDistributionLib::deleteBySubscription()`).
	 */
	public static function deleteBySubscription(Subscription $eSubscription): void {

		$eSubscription->expects(['id']);

		$cSubscriptionPayment = SubscriptionPayment::model()
			->select(['id'])
			->whereSubscription($eSubscription)
			->getCollection();

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			self::delete($eSubscriptionPayment);
		}

	}

	/**
	 * Les échéances qui restent à régler, lues puis supprimées une par une comme toutes
	 * (`deleteBySubscription()`). Un changement de formule signé les retire de l'ancienne
	 * souscription, qui ne garde que ce qu'elle a réglé (`getForAmounts()`), après avoir passé les
	 * marquées à la nouvelle (`moveMarkedBySubscription()`), et la résiliation à vide de toute
	 * souscription. `$keepMarked` garde celles que le producteur a marquées (`isMarked()`), pour la
	 * pose refaite de la nouvelle souscription qui vient de les recevoir (`synchronizeBySubscription()`).
	 * `$keepChecks` garde celles dont le chèque est reçu, que la résiliation laisse à remplacer ou à rendre
	 * (`deleteAfterBySubscription()`).
	 */
	public static function deleteUnpaidBySubscription(Subscription $eSubscription, bool $keepMarked = FALSE, bool $keepChecks = FALSE): void {

		$eSubscription->expects(['id']);

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPayment = self::lockForRewrite(SubscriptionPayment::model()
				->select(['id', 'dueAt', 'postponedFrom', 'checkReceivedAt'])
				->whereSubscription($eSubscription)
				->wherePaidAt(NULL));

			foreach($cSubscriptionPayment as $eSubscriptionPayment) {

				if(
					($keepMarked and self::isMarked($eSubscriptionPayment)) or
					($keepChecks and $eSubscriptionPayment['checkReceivedAt'] !== NULL)
				) {
					continue;
				}

				self::delete($eSubscriptionPayment);

			}

		SubscriptionPayment::model()->commit();

	}

	/**
	 * Au changement de formule signé (`SubscriptionRequestLib::sign()`), les échéances non réglées que
	 * le producteur a marquées passent de l'ancienne souscription à la nouvelle, à leur date, à leur
	 * montant et avec leur marque : le chèque reçu reste dans les mains du producteur pour la même
	 * saison, et la pose de la nouvelle se fait autour d'elles (`createBySubscription()`). Chacune
	 * prend une position libre de la nouvelle. Une nouvelle souscription réglée par la cagnotte ou sur
	 * facture ne porte aucune échéance (`Contract::createsPayments()`) : les marquées sortent alors
	 * avec les autres.
	 */
	public static function moveMarkedBySubscription(Subscription $eSubscriptionFrom, Subscription $eSubscriptionNew): void {

		$eSubscriptionNew->expects(['id', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']]);

		$move = Contract::createsPayments(SubscriptionLib::getPaymentMode($eSubscriptionNew)[0]);

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPayment = self::lockForRewrite(SubscriptionPayment::model()
				->select(['id', 'dueAt', 'postponedFrom', 'checkReceivedAt'])
				->whereSubscription($eSubscriptionFrom)
				->wherePaidAt(NULL))
				->find(fn(SubscriptionPayment $eSubscriptionPayment) => self::isMarked($eSubscriptionPayment));

			foreach($cSubscriptionPayment as $eSubscriptionPayment) {

				if($move === FALSE) {
					self::delete($eSubscriptionPayment);
					continue;
				}

				$eSubscriptionPayment['subscription'] = $eSubscriptionNew;
				$eSubscriptionPayment['position'] = self::getPositionNext($eSubscriptionNew);

				SubscriptionPayment::model()
					->select(['subscription', 'position'])
					->update($eSubscriptionPayment);

			}

		SubscriptionPayment::model()->commit();

	}

	/**
	 * La résiliation (RB3) : les échéances après la borne sortent, sauf celles qui sont déjà réglées et
	 * celles dont le producteur a reçu le chèque. Le recalcul écrit sur ces dernières ce qui reste dû, et le
	 * chèque se lit à remplacer, ou à rendre quand il ne reste rien (`SubscriptionPayment::isCheckExceeding()`).
	 * Quand aucune échéance ne reste pour porter le montant des distributions prises (`getAmountDue()`,
	 * sur le montant recalculé après la borne), il se règle au jour même. Un montant nul n'en pose
	 * aucune, ni une souscription d'un mode sans échéance (`Contract::createsPayments()`). Quand il ne
	 * reste que des échéances réglées ou passées, le recalcul pose celle du reste dû
	 * (`createRemaining()`).
	 *
	 * ⚠️ Les distributions après la borne doivent être sorties avant l'appel
	 * (`SubscriptionDistributionLib::deleteAfterBySubscription()`) : le montant recalculé ne compte
	 * que celles qui restent.
	 */
	public static function deleteAfterBySubscription(Subscription $eSubscription, string $untilAt): void {

		$eSubscription->expects(['id']);

		SubscriptionPayment::model()->beginTransaction();

			$cSubscriptionPayment = self::lockForRewrite(SubscriptionPayment::model()
				->select(['id'])
				->whereSubscription($eSubscription)
				->whereDueAt('>', $untilAt)
				->wherePaidAt(NULL)
				->whereCheckReceivedAt(NULL));

			foreach($cSubscriptionPayment as $eSubscriptionPayment) {
				self::delete($eSubscriptionPayment);
			}

			[$cSubscriptionRead, $cSubscriptionPaymentRead, $carried] = self::getForAmounts(new \Collection([$eSubscription['id'] => $eSubscription]), TRUE);

			$cSubscriptionPayment = $cSubscriptionPaymentRead->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['subscription']->is($eSubscription));

			if(
				Contract::createsPayments(SubscriptionLib::getPaymentMode($cSubscriptionRead[$eSubscription['id']])[0]) and
				$cSubscriptionPayment->empty() and
				self::getAmountDue($cSubscriptionRead[$eSubscription['id']], $carried[$eSubscription['id']]) > 0
			) {

				self::create(new SubscriptionPayment([
					'subscription' => $eSubscription,
					'position' => self::getPositionNext($eSubscription),
					'dueAt' => \Clock::date()
				]));

			}

			self::recalculateBySubscriptions(new \Collection([$eSubscription]));

		SubscriptionPayment::model()->commit();

	}

	/**
	 * Ce que la résiliation à cette date laisserait à régler, sans rien écrire : les échéances que
	 * `SubscriptionLib::cancel()` garde, repartagées sur `$amount`, ce que la souscription doit une fois les dates
	 * sorties (`SubscriptionDistributionLib::prepareDeductedBySubscriptions()`).
	 *
	 * Ce qui est posé :
	 * - `owed`, le reste dû que ses règlements ne couvrent pas, `NULL` pour un mode dont les échéances ne se notent pas
	 *   réglées, sous lequel les cinq suivants ne se lisent pas ;
	 * - `carried`, ce qu'un changement de produit signé y reporte à régler ;
	 * - `settled`, ce qui est déjà réglé : ses échéances, et ce que l'ancienne souscription a réglé de trop. Quand plus
	 *   rien n'est dû, un chèque qui dépassait son échéance y compte ce qu'il a crédité ;
	 * - `returned`, ce que « Rendre » a déjà rendu de ce que `settled` dépasse, `overpaid`, ce qui en reste, et
	 *   `toReturn`, vrai quand le producteur l'aurait à rendre (`WalletLib::prepareOverpaid()`) ;
	 * - `cSubscriptionPaymentExceeding`, les chèques reçus que la résiliation laisserait à remplacer ou à rendre
	 *   (`SubscriptionPayment::isCheckExceeding()`).
	 *
	 * @return array{owed: ?float, carried: float, settled: float, returned: float, overpaid: float, toReturn: bool, cSubscriptionPaymentExceeding: \Collection}
	 */
	public static function prepareCancel(Subscription $eSubscription, string $endAt, float $amount): array {

		$eSubscription->expects(['id', 'startAt', 'customerProducer']);

		[$cSubscriptionRead, $cSubscriptionPayment, $carried] = self::getForAmounts(new \Collection([$eSubscription['id'] => $eSubscription]));

		$amountCarried = $carried[$eSubscription['id']];

		$eSubscriptionRead = $cSubscriptionRead[$eSubscription['id']];
		$dueBefore = self::getAmountDue($eSubscriptionRead, max(0.0, $amountCarried));

		$eSubscriptionRead['amount'] = $amount;
		$dueAfter = self::getAmountDue($eSubscriptionRead, max(0.0, $amountCarried));

		$empty = ($endAt === $eSubscription->getEndAtEmpty());

		// `find()` clone chaque échéance : le partage se pose sur les copies.
		$cSubscriptionPaymentKept = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => (
			$eSubscriptionPayment['subscription']->is($eSubscription) and (
				$eSubscriptionPayment['paidAt'] !== NULL or
				$eSubscriptionPayment['checkReceivedAt'] !== NULL or
				($empty === FALSE and $eSubscriptionPayment['dueAt'] <= $endAt)
			)
		));

		self::fillAmounts($eSubscriptionRead, $cSubscriptionPaymentKept, $amountCarried);

		$cSubscriptionPaymentPaid = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] !== NULL);

		$paid = round(SubscriptionLib::getAmountSum(
			max(0.0, -$amountCarried),
			$cSubscriptionPaymentPaid->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['subscription']->is($eSubscription))->sum('amount')
		), 2);
		$credited = round($paid + self::getCheckGaps($cSubscriptionPaymentPaid), 2);

		$overpaid = self::getOverpaid($paid, $credited, $dueAfter);
		$released = round($overpaid - self::getOverpaid($paid, $credited, $dueBefore), 2);

		['returned' => $returned, 'toReturn' => $toReturn] = WalletLib::prepareOverpaid($eSubscription, $overpaid, $released);

		return [
			'owed' => Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eSubscriptionRead)[0])
				? max(0.0, round(SubscriptionLib::getAmountSum($dueAfter, -$paid), 2))
				: NULL,
			'carried' => max(0.0, $amountCarried),
			'settled' => ($paid < $dueAfter) ? $paid : $credited,
			'returned' => $returned,
			'overpaid' => round($overpaid - $returned, 2),
			'toReturn' => $toReturn,
			'cSubscriptionPaymentExceeding' => self::findExceeding($cSubscriptionPaymentKept)
		];

	}

	/**
	 * Ce que des échéances ont versé de trop, `$paid` leurs montants et `$credited` ce que leur règlement a crédité
	 * (`SubscriptionPayment::getCredited()`) : rien tant que ces montants ne règlent pas `$due`, ce qu'un chèque déposé
	 * valait de plus que son échéance restant alors au solde libre.
	 */
	public static function getOverpaid(float $paid, float $credited, float $due): float {
		return ($paid < $due) ? 0.0 : max(0.0, round($credited - $due, 2));
	}

	/** Ce que les chèques déposés de ces échéances réglées ont crédité de plus qu'elles. */
	private static function getCheckGaps(\Collection $cSubscriptionPaymentPaid): float {

		if($cSubscriptionPaymentPaid->empty()) {
			return 0.0;
		}

		$gap = 0.0;

		$cSubscriptionPayment = SubscriptionPayment::model()
			->select(['amount', 'wallet' => ['amount']])
			->whereId('IN', $cSubscriptionPaymentPaid)
			->getCollection();

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			$gap = round($gap + $eSubscriptionPayment->getCredited() - $eSubscriptionPayment['amount'], 2);
		}

		return $gap;

	}

	/**
	 * La position qui suit toutes celles de la souscription, que l'unique `(subscription, position)`
	 * interdit de reprendre.
	 */
	private static function getPositionNext(Subscription $eSubscription): int {

		$positions = SubscriptionPayment::model()
			->whereSubscription($eSubscription)
			->getColumn('position');

		return max([0, ...$positions]) + 1;

	}

	/**
	 * Le montant écrit sur chaque échéance de ces souscriptions, repartagé depuis le montant de la
	 * souscription (`fillAmounts()`). Seules les lignes qui changent s'écrivent.
	 *
	 * Le montant d'une souscription bouge sans qu'elle s'écrive : absences, formule, quantités
	 * commandées, dates du contrat, distributions annulées, résiliation. Chacun de ces gestes appelle
	 * cette méthode après son écriture et dans sa transaction, sans quoi l'échéance garderait le
	 * montant d'avant, que la fiche lirait sans rien lever.
	 *
	 * Les souscriptions qu'un changement de formule signé relie se recalculent ensemble
	 * (`getForAmounts()`) : un geste sur l'une change ce que l'autre doit.
	 *
	 * @return int le nombre d'échéances dont le montant a changé
	 */
	public static function recalculateBySubscriptions(\Collection $cSubscription): int {

		if($cSubscription->empty()) {
			return 0;
		}

		SubscriptionPayment::model()->beginTransaction();

			[$cSubscription, $cSubscriptionPayment, $carried] = self::getForAmounts($cSubscription, TRUE);

			self::createRemaining($cSubscription, $cSubscriptionPayment, $carried);

			$cSubscriptionPaymentChanged = self::getChanged($cSubscription, $cSubscriptionPayment, $carried);

			foreach($cSubscriptionPaymentChanged as $eSubscriptionPayment) {
				self::update($eSubscriptionPayment, ['amount', 'amountCalled']);
			}

		SubscriptionPayment::model()->commit();

		return $cSubscriptionPaymentChanged->count();

	}

	/**
	 * Une échéance non réglée pour le reste dû d'une souscription qui n'a plus d'échéance à venir non
	 * réglée : le partage ne porte jamais une échéance réglée au-delà de ce qui a été versé, ni une
	 * échéance passée au-delà du montant auquel elle a été appelée (`isAmountFixed()`), donc un
	 * montant qui monte au-dessus d'eux, ou une résiliation qui ne laisse que celles-là, n'aurait
	 * plus rien pour le porter. Elle se règle au jour même, comme celle de la résiliation
	 * (`deleteAfterBySubscription()`), et s'ajoute à `$cSubscriptionPayment` pour que le partage qui
	 * suit lui écrive son montant.
	 *
	 * Ce qui reste se compte sur les montants d'appel des échéances passées et non sur leur montant
	 * écrit : celles qu'une baisse du dû a ramenées remontent d'abord à leur montant d'appel
	 * (`fillAmounts()`), et compter le montant ramené poserait une échéance pour ce qu'elles portent
	 * déjà. Ce que l'adhérent a versé compte en entier, chèque déposé au-dessus de son échéance compris
	 * (`getPaidAmounts()`), et ce qui lui a été rendu se redemande (`getAmountReturned()`).
	 *
	 * Une souscription sans aucune échéance n'est pas de son ressort : elle n'en a jamais reçu
	 * (cagnotte, brouillon, montant nul à la pose), ou la résiliation lui en pose une. Celle qu'un
	 * changement de formule remplace ne doit plus que ce qu'elle a réglé (`getForAmounts()`), et
	 * n'en reçoit donc aucune.
	 */
	private static function createRemaining(\Collection $cSubscription, \Collection $cSubscriptionPayment, array $carried): void {

		foreach($cSubscription as $eSubscription) {

			if(Contract::createsPayments(SubscriptionLib::getPaymentMode($eSubscription)[0]) === FALSE) {
				continue;
			}

			$cSubscriptionPaymentOwn = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['subscription']->is($eSubscription));

			$amountRemaining = self::getAmountRemaining($eSubscription, $cSubscriptionPaymentOwn, $carried[$eSubscription['id']]);

			if($amountRemaining <= 0) {
				continue;
			}

			$eSubscriptionPayment = new SubscriptionPayment([
				'subscription' => $eSubscription,
				'position' => self::getPositionNext($eSubscription),
				'dueAt' => \Clock::date(),
				'amount' => NULL,
				'paidAt' => NULL
			]);

			self::create($eSubscriptionPayment);

			$cSubscriptionPayment[$eSubscriptionPayment['id']] = $eSubscriptionPayment;

		}

	}

	/**
	 * Ce qui reste dû quand aucune échéance de la souscription ne peut plus le porter, et zéro sinon
	 * (`createRemaining()`, qui dit pourquoi le compte part des montants d'appel).
	 */
	private static function getAmountRemaining(Subscription $eSubscription, \Collection $cSubscriptionPayment, float $amountCarried): float {

		if(
			$cSubscriptionPayment->empty() or
			$cSubscriptionPayment->contains(fn(SubscriptionPayment $eSubscriptionPayment) => self::isAmountFixed($eSubscriptionPayment) === FALSE)
		) {
			return 0.0;
		}

		$amountDue = self::getAmountDue($eSubscription, $amountCarried);
		$amountCalled = $cSubscriptionPayment->sum(fn(SubscriptionPayment $eSubscriptionPayment) => ($eSubscriptionPayment['paidAt'] !== NULL) ? 0.0 : $eSubscriptionPayment['amountCalled']);

		return round(SubscriptionLib::getAmountSum($amountDue, -$amountCalled, ...array_map(fn(float $amount) => -$amount, self::getPaidAmounts($cSubscriptionPayment, $amountDue))), 2);

	}

	/**
	 * Le montant de chaque échéance réglée une fois le dû posé, par identifiant. Une échéance réglée garde son
	 * montant, sauf celle dont le chèque déposé valait davantage (`SubscriptionPayment::getCredited()`) : quand le dû
	 * remonte au-delà des échéances réglées et passées, elle remonte avec lui jusqu'à ce que son chèque a versé,
	 * la dernière d'abord. Son argent est dans la cagnotte, et une échéance de plus le demanderait une seconde fois.
	 *
	 * @return array<int, float>
	 */
	private static function getPaidAmounts(\Collection $cSubscriptionPayment, float $amountDue): array {

		$amounts = [];
		$amountLeft = $amountDue;

		foreach($cSubscriptionPayment as $id => $eSubscriptionPayment) {

			if($eSubscriptionPayment['paidAt'] !== NULL) {
				$amounts[$id] = $eSubscriptionPayment['amount'];
				$amountLeft = SubscriptionLib::getAmountSum($amountLeft, -$amounts[$id]);
			} else if(self::isAmountFixed($eSubscriptionPayment)) {
				$amountLeft = SubscriptionLib::getAmountSum($amountLeft, -$eSubscriptionPayment['amountCalled']);
			}

		}

		foreach(array_reverse(array_keys($amounts)) as $id) {

			$amountRaised = min(round($amountLeft, 2), round($cSubscriptionPayment[$id]->getCredited() - $amounts[$id], 2));

			if($amountRaised > 0.0) {
				$amounts[$id] = round(SubscriptionLib::getAmountSum($amounts[$id], $amountRaised), 2);
				$amountLeft = SubscriptionLib::getAmountSum($amountLeft, -$amountRaised);
			}

		}

		return $amounts;

	}

	/**
	 * Les échéances de ces souscriptions dont le montant écrit ou le montant d'appel n'est plus celui
	 * du partage, sans rien écrire : `amount` porte le montant repartagé, `amountWritten` celui de la
	 * base, égal à `amount` quand seul le montant d'appel change. C'est ce que
	 * `recalculateBySubscriptions()` écrit, et ce qu'une reprise imprime avant de l'écrire, à une
	 * différence près : sans écriture, l'échéance du reste dû (`createRemaining()`) n'est pas posée,
	 * et une souscription dont toutes les échéances sont réglées n'y paraît pas.
	 */
	public static function getChangedBySubscriptions(\Collection $cSubscription): \Collection {

		if($cSubscription->empty()) {
			return new \Collection();
		}

		return self::getChanged(...self::getForAmounts($cSubscription));

	}

	private static function getChanged(\Collection $cSubscription, \Collection $cSubscriptionPayment, array $carried): \Collection {

		$cSubscriptionPaymentChanged = new \Collection();

		foreach($cSubscription as $eSubscription) {

			// `find()` clone chaque élément : le partage se pose sur les copies, et les montants écrits
			// restent sur les originaux pour la comparaison.
			$cSubscriptionPaymentShared = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['subscription']->is($eSubscription));

			self::fillAmounts($eSubscription, $cSubscriptionPaymentShared, $carried[$eSubscription['id']]);

			foreach($cSubscriptionPaymentShared as $id => $eSubscriptionPaymentShared) {

				if(
					$cSubscriptionPayment[$id]['amount'] !== $eSubscriptionPaymentShared['amount'] or
					$cSubscriptionPayment[$id]['amountCalled'] !== $eSubscriptionPaymentShared['amountCalled']
				) {
					$eSubscriptionPaymentShared['amountWritten'] = $cSubscriptionPayment[$id]['amount'];
					$cSubscriptionPaymentChanged[$id] = $eSubscriptionPaymentShared;
				}

			}

		}

		return $cSubscriptionPaymentChanged;

	}

	/**
	 * Ce que le partage lit, pour ces souscriptions et celles qu'un changement de formule signé leur
	 * relie, de proche en proche (`SubscriptionRequestLib::getSignedBySubscriptions()`) : les
	 * souscriptions et leur montant, leurs échéances, et pour chacune ce qu'un changement lui
	 * reporte.
	 *
	 * Un changement signé clôt l'ancienne souscription et reporte son montant sur la nouvelle
	 * (arbitrage du 11/10, H4) : l'ancienne perd ses échéances à la signature, et la nouvelle
	 * règle les paniers d'avant le changement avec les siens. L'ancienne garde ses échéances réglées
	 * (`deleteUnpaidBySubscription()`), et ne reporte que ce qu'elles ne couvrent pas. Les changements se suivent dans l'ordre
	 * où ils ont été demandés, une nouvelle souscription pouvant être à son tour remplacée.
	 *
	 * Sous `$forUpdate`, pour ce qui les écrit ensuite (`recalculateBySubscriptions()`,
	 * `deleteAfterBySubscription()`), les échéances se lisent sous verrou (`lockForRewrite()`).
	 *
	 * @return array{\Collection, \Collection, array<int, float>} les souscriptions, leurs échéances, et
	 * par souscription le montant reporté
	 */
	private static function getForAmounts(\Collection $cSubscription, bool $forUpdate = FALSE): array {

		$cSubscriptionRequest = SubscriptionRequestLib::getSignedBySubscriptions($cSubscription);

		$ids = $cSubscription->getIds();

		foreach($cSubscriptionRequest as $eSubscriptionRequest) {
			$ids[] = $eSubscriptionRequest['subscription']['id'];
			$ids[] = $eSubscriptionRequest['subscriptionNew']['id'];
		}

		$cSubscription = Subscription::model()
			->select([
				'id', 'customerProducer', 'product', 'unitPrice', 'number', 'parts', 'paymentMode', 'invoicing',
				'contract' => ['profile', 'absence', 'paymentDates', 'paymentMode', 'invoicing', 'paymentMin']
			])
			->whereId('IN', array_unique($ids))
			->getCollection(NULL, NULL, 'id');

		SubscriptionDistributionLib::fillAmountsBySubscriptions($cSubscription);

		foreach(WalletLib::getReturnedBySubscriptions($cSubscription) as $id => ['returned' => $returned, 'margin' => $margin]) {
			$cSubscription[$id]['returned'] = $returned;
			$cSubscription[$id]['returnedMargin'] = round(SubscriptionLib::getAmountSum($margin, $cSubscription[$id]['amount']), 2);
		}

		$mSubscriptionPayment = SubscriptionPayment::model()
			->select(['id', 'subscription', 'position', 'dueAt', 'postponedFrom', 'amount', 'amountCalled', 'paidAt', 'checkReceivedAt', 'wallet' => ['amount']])
			->whereSubscription('IN', $cSubscription);

		if($forUpdate) {

			// Remises dans l'ordre des dates, que le partage suit
			$cSubscriptionPayment = self::lockForRewrite($mSubscriptionPayment)->sort(['dueAt' => SORT_ASC, 'id' => SORT_ASC]);

		} else {

			// Les panneaux qui annoncent un changement affichent aussi comment chaque échéance est réglée.
			$cSubscriptionPayment = $mSubscriptionPayment
				->select(['wallet' => ['amount', 'payment' => ['method' => ['fqn']]]])
				->sort(['dueAt' => SORT_ASC, 'id' => SORT_ASC])
				->getCollection(NULL, NULL, 'id');

		}

		$carriedIn = [];
		$carriedOut = [];
		$paid = [];
		$credited = [];

		foreach($cSubscription as $id => $eSubscription) {
			$carriedIn[$id] = 0.0;
			$carriedOut[$id] = 0.0;
			$paid[$id] = 0.0;
			$credited[$id] = 0.0;
		}

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {

			if($eSubscriptionPayment['paidAt'] !== NULL) {
				$id = $eSubscriptionPayment['subscription']['id'];
				$paid[$id] = SubscriptionLib::getAmountSum($paid[$id], $eSubscriptionPayment['amount']);
				$credited[$id] = SubscriptionLib::getAmountSum($credited[$id], $eSubscriptionPayment->getCredited());
			}

		}

		foreach($cSubscriptionRequest as $eSubscriptionRequest) {

			$idFrom = $eSubscriptionRequest['subscription']['id'];
			$idNew = $eSubscriptionRequest['subscriptionNew']['id'];

			$amountFrom = SubscriptionLib::getAmountSum($cSubscription[$idFrom]['amount'], $carriedIn[$idFrom]);

			// Un chèque déposé qui valait plus que son échéance règle d'abord l'ancienne souscription (`getPaidAmounts()`)
			$carriedOut[$idFrom] = round(SubscriptionLib::getAmountSum($amountFrom, -max($paid[$idFrom], min($credited[$idFrom], $amountFrom))), 2);
			$carriedIn[$idNew] += $carriedOut[$idFrom];

		}

		$carried = [];

		foreach($cSubscription as $id => $eSubscription) {
			$carried[$id] = round(SubscriptionLib::getAmountSum($carriedIn[$id], -$carriedOut[$id]), 2);
		}

		return [$cSubscription, $cSubscriptionPayment, $carried];

	}

	/**
	 * Les souscriptions engagées sur ces distributions : une distribution annulée, ou qu'un producteur
	 * cesse de tenir, sort du contrat, et le montant de chacune bouge. Celles dont un panier y est
	 * reporté aussi : l'annulation le fait suivre à la distribution suivante de son contrat, ou le
	 * déduit quand il n'y en a plus (`SubscriptionDistributionLib::postponeHosted()`).
	 */
	public static function recalculateByDistributions(\Collection $cDistribution): void {

		if($cDistribution->empty()) {
			return;
		}

		self::recalculateBySubscriptions(
			SubscriptionDistribution::model()
				->or(
					fn() => $this->whereDistribution('IN', $cDistribution),
					fn() => $this->wherePostponedTo('IN', $cDistribution)
				)
				->getColumn('subscription')
		);

	}

	/**
	 * Toutes les souscriptions d'un contrat dont un réglage du montant change : régime d'absence,
	 * période, mode de règlement.
	 */
	public static function recalculateByContract(Contract $eContract): void {

		$eContract->expects(['id']);

		self::recalculateBySubscriptions(
			Subscription::model()
				->select(['id'])
				->whereContract($eContract)
				->getCollection()
		);

	}

	/**
	 * Le partage du montant d'une souscription entre ses échéances, posé sur `amount` sans rien écrire
	 * (`recalculateBySubscriptions()` l'écrit), et sur `amountCalled` pour les échéances à venir.
	 *
	 * Chaque échéance pèse autant. Les centimes que le partage laisse vont sur la dernière échéance,
	 * pour que la somme vaille exactement le montant. Sous l'échéancier, les échéances à venir prennent
	 * leur montant du plan de l'échéancier entier, au minimum par échéance du contrat (`splitByPlan()`,
	 * `Contract::getPaymentMin()`), lu sur le contrat comme l'échéancier annoncé (`getPlanned()`) le
	 * lit : un minimum passé par l'appelant pourrait manquer à l'un des deux, et l'écrit ne serait plus
	 * l'annoncé.
	 *
	 * Ce qu'un changement de formule reporte d'une souscription remplacée (`$amountCarried`,
	 * `getForAmounts()`) entre dans le montant dû et se partage aux mêmes poids : il règle des paniers
	 * déjà servis, qu'aucune période de la nouvelle ne compte, et rien ne désigne l'une de ses
	 * échéances plutôt qu'une autre pour le porter.
	 *
	 * Une échéance réglée garde son montant, que l'adhérent a versé (`getPaidAmounts()` dit quand il
	 * remonte), et une échéance passée celui
	 * auquel il a été appelé (`amountCalled`, `isAmountFixed()`), tant que le dû le couvre ; au-delà,
	 * les échéances passées y sont ramenées en partant de la plus récente. La baisse se recalcule à
	 * chaque partage depuis le montant d'appel, jamais depuis le montant déjà ramené : c'est ce qui la
	 * défait quand le dû remonte, le montant ramené ne disant plus jusqu'où remonter. Le reste dû se
	 * partage sur les échéances à venir. Quand il n'en reste aucune, le recalcul a déjà posé une échéance
	 * pour ce qui reste dû (`createRemaining()`), et il ne reste rien à partager.
	 *
	 * La collection est celle de `getBySubscription()` ou de `getForAmounts()`, rangée par date puis
	 * par identifiant : à date égale, c'est l'identifiant qui dit laquelle est ramenée d'abord.
	 */
	public static function fillAmounts(Subscription $eSubscription, \Collection $cSubscriptionPayment, float $amountCarried = 0.0): void {

		$eSubscription->expects(['amount', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing', 'paymentMin']]);

		if($cSubscriptionPayment->empty()) {
			return;
		}

		$cSubscriptionPayment->expects(['amountCalled']);

		$shares = array_fill_keys($cSubscriptionPayment->getIds(), 1);

		$cSubscriptionPaymentPast = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] === NULL and self::isAmountFixed($eSubscriptionPayment));

		foreach(self::getPaidAmounts($cSubscriptionPayment, self::getAmountDue($eSubscription, $amountCarried)) as $id => $amountPaid) {
			$cSubscriptionPayment[$id]['amount'] = $amountPaid;
		}

		$cSubscriptionPaymentPaid = $cSubscriptionPayment->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] !== NULL);

		// Une échéance ne porte jamais un remboursement : quand l'adhérent a versé plus que ce qu'il doit
		// (prix baissé ou paniers retirés après un règlement), les échéances non réglées tombent à zéro
		// et le trop-versé reste l'écart entre le réglé et le dû de la souscription.
		$amountDue = max(0.0, round(SubscriptionLib::getAmountSum(self::getAmountDue($eSubscription, $amountCarried), -$cSubscriptionPaymentPaid->sum('amount')), 2));

		// Les échéances passées gardent leur montant d'appel tant que le dû les couvre. Au-delà, elles sont ramenées
		// au dû en partant de la plus récente (arbitrage du 19/10) : l'adhérent n'est jamais appelé à
		// plus que ce qu'il doit, et les plus anciennes, auxquelles il a été appelé d'abord, bougent en dernier.
		$amountExceeding = round(SubscriptionLib::getAmountSum($cSubscriptionPaymentPast->sum('amountCalled'), -$amountDue), 2);

		foreach($cSubscriptionPaymentPast->getIds() as $id) {
			$cSubscriptionPayment[$id]['amount'] = $cSubscriptionPayment[$id]['amountCalled'];
		}

		foreach(array_reverse($cSubscriptionPaymentPast->getIds()) as $id) {

			if($amountExceeding <= 0.0) {
				break;
			}

			$amountCut = min($cSubscriptionPayment[$id]['amount'], $amountExceeding);

			$cSubscriptionPayment[$id]['amount'] = round(SubscriptionLib::getAmountSum($cSubscriptionPayment[$id]['amount'], -$amountCut), 2);
			$amountExceeding = round(SubscriptionLib::getAmountSum($amountExceeding, -$amountCut), 2);

		}

		$sharesUpcoming = array_diff_key($shares, array_flip([...$cSubscriptionPaymentPaid->getIds(), ...$cSubscriptionPaymentPast->getIds()]));

		if($sharesUpcoming === []) {
			return;
		}

		$amountPast = SubscriptionLib::getAmountSum(...array_map(fn(int $id) => $cSubscriptionPayment[$id]['amount'], $cSubscriptionPaymentPast->getIds()));
		$amountUpcoming = round(SubscriptionLib::getAmountSum($amountDue, -$amountPast), 2);

		if(Contract::isScheduleMode(SubscriptionLib::getPaymentMode($eSubscription)[0])) {

			$keys = array_keys($shares);
			$minimum = $eSubscription['contract']->getPaymentMin();

			$keysPlan = self::getPlanKeys($cSubscriptionPayment, $keys, array_keys($sharesUpcoming), $minimum);
			$amountBefore = SubscriptionLib::getAmountSum(...array_map(fn(int $id) => $cSubscriptionPayment[$id]['amount'], array_diff($keys, $keysPlan)));

			$amountsUpcoming = self::splitByPlan(round(SubscriptionLib::getAmountSum(self::getAmountDue($eSubscription, $amountCarried), -$amountBefore), 2), $amountUpcoming, $keysPlan, array_keys($sharesUpcoming), $minimum);

		} else {
			$amountsUpcoming = self::splitByShares($amountUpcoming, $sharesUpcoming);
		}

		foreach($amountsUpcoming as $id => $amount) {
			$cSubscriptionPayment[$id]['amount'] = $amount;
			$cSubscriptionPayment[$id]['amountCalled'] = $amount;
		}

	}

	/**
	 * Le partage ne repose pas le montant d'une échéance réglée, que l'adhérent a versé, ni celui d'une
	 * échéance passée, à laquelle il a été appelé à sa date pour ce montant (arbitrage du
	 * 19/10) : ce qui change ensuite se reporte sur les échéances à venir. Seul un dû qui tombe sous les
	 * échéances passées non réglées les touche encore, pour les y ramener, puis pour les rendre à leur
	 * montant d'appel quand il remonte (`fillAmounts()`). Une échéance du jour est encore à venir,
	 * comme pour la repose (`synchronizeUpcomingBySubscription()`).
	 */
	private static function isAmountFixed(SubscriptionPayment $eSubscriptionPayment): bool {

		$today = \Clock::date();

		return (
			$eSubscriptionPayment['paidAt'] !== NULL or
			$eSubscriptionPayment['dueAt'] < $today or
			self::isMarked($eSubscriptionPayment)
		);

	}

	/**
	 * Une échéance qu'un geste du producteur tient à son montant, réglée ou non : un chèque reçu est
	 * écrit pour le montant de son échéance, qui le garde jusqu'au dépôt, et une échéance reportée
	 * depuis une date passée a été appelée à cette date pour le montant d'alors (`postpone()`). Une
	 * repose du calendrier la garde comme le partage (`synchronizeUpcomingBySubscription()`,
	 * `deleteUnpaidBySubscription()`).
	 */
	private static function isMarked(SubscriptionPayment $eSubscriptionPayment): bool {

		return (
			$eSubscriptionPayment['checkReceivedAt'] !== NULL or
			($eSubscriptionPayment['postponedFrom'] !== NULL and $eSubscriptionPayment['postponedFrom'] < \Clock::date())
		);

	}

	/**
	 * Ce que chaque échéance annonçait avant qu'une date annulée ne fasse baisser le montant de la
	 * souscription (G10-12), posé sur `amountBefore` sans rien écrire : le même partage que
	 * `fillAmounts()`, sur le montant d'avant (`SubscriptionDistributionLib::fillWithdrawn()`). Rejoué
	 * et non gardé en base : le partage ne dépend que du montant et des dates, donc l'ancien montant
	 * d'une échéance se retrouve sans avoir été écrit.
	 *
	 * Une souscription née d'un changement de formule règle aussi le reste dû de l'ancienne : ce que
	 * les dates perdues de l'ancienne ont retiré de ce report lui est rendu
	 * (`SubscriptionDistributionLib::fillWithdrawnReplaced()`), le montant de la souscription ne
	 * bougeant pas.
	 *
	 * La collection est celle de `getBySubscription()`, entière : une échéance ramenée à zéro garde sa
	 * part du partage. Sans retrait, chaque échéance annonçait ce qu'elle annonce.
	 */
	public static function fillAmountsBefore(Subscription $eSubscription, \Collection $cSubscriptionPayment): void {

		$eSubscription->expects(['id', 'amountShown', 'amountBefore', 'amountWithdrawnReplaced']);

		foreach($cSubscriptionPayment as $eSubscriptionPayment) {
			$eSubscriptionPayment['amountBefore'] = $eSubscriptionPayment['amount'];
		}

		if(
			$cSubscriptionPayment->empty() or (
				$eSubscription['amountBefore'] <= $eSubscription['amountShown'] and
				$eSubscription['amountWithdrawnReplaced'] <= 0
			)
		) {
			return;
		}

		[$cSubscriptionRead, , $carried] = self::getForAmounts(new \Collection([$eSubscription['id'] => $eSubscription]));

		$eSubscriptionBefore = $cSubscriptionRead[$eSubscription['id']];
		$eSubscriptionBefore['amount'] = $eSubscription['amountBefore'];

		$amountCarried = $carried[$eSubscription['id']];

		// `find()` clone chaque échéance : le partage d'avant se pose sur les copies, et les montants
		// d'aujourd'hui restent sur celles que la fiche affiche.
		$cSubscriptionPaymentBefore = $cSubscriptionPayment->find(fn() => TRUE);

		self::fillAmounts($eSubscriptionBefore, $cSubscriptionPaymentBefore, round(SubscriptionLib::getAmountSum($amountCarried, $eSubscription['amountWithdrawnReplaced']), 2));

		foreach($cSubscriptionPaymentBefore as $id => $eSubscriptionPaymentBefore) {
			if($eSubscriptionPaymentBefore['paidAt'] === NULL) {
				$cSubscriptionPayment[$id]['amountBefore'] = $eSubscriptionPaymentBefore['amount'];
			}
		}

	}

	/**
	 * Ce que valent les échéances à venir sous l'échéancier, quand certaines sont déjà réglées ou
	 * passées. Le plan se calcule sur l'échéancier entier (`$keys`, toutes les échéances de la
	 * souscription) et sur tout ce qu'elle doit (`$amountDue`), par `splitByEuro()` : chaque échéance à
	 * venir prend son montant du plan, et la dernière à venir qui en porte un prend l'écart, ce qui
	 * reste dû (`$amountUpcoming`) moins les autres à venir. Rejoué date après date sans que le dû
	 * change, il rend les mêmes montants : 186 € en 4 font 46, 46, 46 et 48 €, et encore 46 et 48 € une
	 * fois les deux premières réglées.
	 *
	 * Quand le dû change après des règlements, le plan se recalcule sur le dû nouveau : 186 € ramenés à
	 * 170,50 € après deux échéances réglées à 46 € laissent 42 puis 36,50 €. Un ancien échéancier réglé
	 * à 47 et 47 € laisse 46 et 46 €.
	 *
	 * Le plan part des échéances que `getPlanKeys()` désigne, et non toujours de la première : un
	 * échéancier dont les montants écrits forment un partage à l'euro à partir d'une échéance plus loin
	 * se recalcule à partir d'elle quand le dû change, et peut alors se partager à un euro près
	 * autrement qu'avant le 08/12/2026. 153,33, 153 et 153,67 €, la première réglée, puis un dû qui
	 * bouge, laissaient 155 et 158,97 €, et laissent 156 et 157,97 €. Sans mouvement du dû, aucun
	 * montant ne change.
	 *
	 * Le plan ne tient plus quand l'écart laisserait la dernière sous un euro (`PLAN_LAST_MIN`, le dû
	 * baisse de presque une échéance ou plus), ou quand aucune échéance à venir ne porte de montant du
	 * plan (plus de dates réglées ou passées que le plan n'en charge) : ce qui reste se partage alors
	 * seul (`splitByEuro()` sur les échéances à venir). 186 € ramenés à 122,01 € après deux échéances
	 * réglées à 46 € laissent 15 et 15,01 €, et non 30 € et 1 centime. Une seule échéance à venir porte
	 * toujours tout ce qui reste.
	 *
	 * @param array<int, int|string> $keys les clés de toutes les échéances, rangées par date
	 * @param array<int, int|string> $keysUpcoming les clés des échéances à venir, rangées par date
	 * @return array<int|string, float> un montant par clé à venir
	 */
	private static function splitByPlan(float $amountDue, float $amountUpcoming, array $keys, array $keysUpcoming, ?int $minimum): array {

		$planned = self::splitByEuro($amountDue, $keys, $minimum);

		$keysCarrying = array_values(array_filter($keysUpcoming, fn(int|string $key) => $planned[$key] > 0.0));

		if($keysCarrying === []) {
			return self::splitByEuro($amountUpcoming, $keysUpcoming, $minimum);
		}

		$lastKey = $keysCarrying[array_key_last($keysCarrying)];

		$amounts = [];
		$amountPosed = 0.0;

		foreach($keysUpcoming as $key) {

			if($key === $lastKey) {
				$amounts[$key] = round(SubscriptionLib::getAmountSum($amountUpcoming, -$amountPosed), 2);
			} else {
				$amounts[$key] = $planned[$key];
				$amountPosed = SubscriptionLib::getAmountSum($amountPosed, $planned[$key]);
			}

		}

		if($amounts[$lastKey] < self::PLAN_LAST_MIN and count($keysUpcoming) > 1) {
			return self::splitByEuro($amountUpcoming, $keysUpcoming, $minimum);
		}

		return $amounts;

	}

	/**
	 * Les échéances sur lesquelles se calcule le plan de `splitByPlan()`, rangées par date : celles
	 * d'une position de `$keys` à la fin, quand leurs montants écrits forment exactement le partage à
	 * l'euro de leur somme (`splitByEuro()`), la position la plus petite d'abord, au plus tard la
	 * première échéance à venir ; toutes sans un tel point. Un montant écrit est celui qu'une échéance
	 * réglée a versé, et celui auquel les autres sont appelées (`amountCalled`).
	 *
	 * Un changement du nombre d'échéances (`changeCount()`) partage ce qui reste dû sur ses échéances
	 * nouvelles : 600 € en 12, deux réglées à 50 €, puis en 6 fois, font quatre échéances de 125 €. Le
	 * plan de l'échéancier entier en ferait 100, 100, 100 et 200 € au recalcul suivant. Le plan part donc
	 * de la première nouvelle, que ses montants désignent, et les 125 € tiennent jusqu'au bout, réglées
	 * une à une. Un échéancier que rien n'a changé forme le partage de sa somme dès la première échéance,
	 * et le plan part d'elle, comme avant.
	 *
	 * Une échéance réglée d'avance, ou dont le chèque est reçu, peut se trouver parmi les nouvelles :
	 * 600 € en 12, la première et la cinquième réglées à 50 €, puis en 6 fois, font 50, 125, 125, 125,
	 * 50 et 125 €. Son montant ne vient pas du partage, et aucune position ne le retrouve tant qu'elle y
	 * entre : quand aucune ne le retrouve, la recherche reprend sans les échéances au montant fixé qui
	 * suivent la première à venir (`isAmountFixed()`), comptées alors avant le plan.
	 *
	 * @param array<int, int> $keys les clés de toutes les échéances, rangées par date
	 * @param array<int, int> $keysUpcoming les clés des échéances à venir, rangées par date
	 * @return array<int, int> les clés du plan, rangées par date
	 */
	private static function getPlanKeys(\Collection $cSubscriptionPayment, array $keys, array $keysUpcoming, ?int $minimum): array {

		$written = [];

		foreach($keys as $key) {
			$amount = ($cSubscriptionPayment[$key]['paidAt'] !== NULL) ? $cSubscriptionPayment[$key]['amount'] : $cSubscriptionPayment[$key]['amountCalled'];
			$written[$key] = ($amount === NULL) ? NULL : (int)round($amount * 100);
		}

		$startLast = array_search($keysUpcoming[0], $keys, TRUE);

		$keysAhead = array_values(array_filter(
			array_slice($keys, $startLast + 1),
			fn(int $key) => self::isAmountFixed($cSubscriptionPayment[$key])
		));

		foreach(($keysAhead === []) ? [[]] : [[], $keysAhead] as $keysOut) {

			for($start = 0; $start <= $startLast; $start++) {

				$writtenPlan = array_diff_key(array_slice($written, $start, NULL, TRUE), array_flip($keysOut));

				if(in_array(NULL, $writtenPlan, TRUE)) {
					continue;
				}

				$planned = array_map(fn(float $amount) => (int)round($amount * 100), self::splitByEuro(array_sum($writtenPlan) / 100, array_keys($writtenPlan), $minimum));

				if($planned === $writtenPlan) {
					return array_keys($writtenPlan);
				}

			}

		}

		return $keys;

	}

	/**
	 * Le partage d'un montant sous l'échéancier, à l'euro : `k` échéances portent un montant, autant
	 * que le minimum par échéance entre de fois dans les euros entiers sans dépasser le nombre
	 * d'échéances, et au moins une. Chacune vaut l'euro inférieur du partage, et la dernière qui porte
	 * un montant prend l'écart, euros et centimes. 186 € en 4 font 46, 46, 46 et 48 € ; 100 € en 3 font
	 * 33, 33 et 34 € ; 437,85 € en 6 font cinq fois 72 € puis 77,85 € ; 701 € en 3 au minimum de 250 €
	 * font 350 et 351 €. La dernière vaut donc au moins les autres. Les dates d'après restent à 0 €,
	 * comme celles qu'un nombre de règlements laisse de côté (`getDueDatesCounted()`), et un montant
	 * sous le minimum est réglé en une seule échéance, sans refus.
	 *
	 * `$minimum` est celui du contrat (`Contract::getPaymentMin()`), `NULL` sans minimum, et ramené à
	 * 1 € dessous : une échéance qui porte un montant en porte au moins un euro, et le partage ne divise
	 * jamais par zéro, même sur une valeur écrite hors de `build()`.
	 *
	 * Rejoué sur ce qui reste dû après qu'une échéance est réglée ou passée, ce partage ne rend pas
	 * toujours les mêmes montants (186 € en 4, deux réglées à 46 €, laissent 94 € en 2, soit 47 et
	 * 47 €) : l'échéancier écrit passe par `splitByPlan()`.
	 *
	 * @param array<int, int|string> $keys les clés des échéances, rangées par date
	 * @return array<int|string, float> un montant par clé
	 */
	private static function splitByEuro(float $amount, array $keys, ?int $minimum): array {

		if($keys === []) {
			return [];
		}

		$cents = (int)round($amount * 100);
		$euros = intdiv($cents, 100);

		$carriers = min(count($keys), max(1, intdiv($euros, max(1, $minimum ?? 1))));
		$each = intdiv($euros, $carriers);

		$amounts = [];

		foreach(array_values($keys) as $position => $key) {

			if($position >= $carriers) {
				$amountCents = 0;
			} else if($position === $carriers - 1) {
				$amountCents = $cents - $each * 100 * ($carriers - 1);
			} else {
				$amountCents = $each * 100;
			}

			$amounts[$key] = round($amountCents / 100, 2);

		}

		return $amounts;

	}

	/**
	 * Le partage d'un montant au prorata des parts, chaque montant arrondi au centime et le dernier
	 * prenant l'écart, hors de l'échéancier (`splitByEuro()`).
	 *
	 * @param array<int|string, int|float> $shares les parts, dans l'ordre
	 * @return array<int|string, float> un montant par part, sous la même clé
	 */
	public static function splitByShares(float $amount, array $shares): array {

		$lastKey = array_key_last($shares);
		$sharesTotal = array_sum($shares);
		$amountPosed = 0.0;

		$amounts = [];

		foreach($shares as $key => $share) {

			if($key === $lastKey) {
				$amounts[$key] = round($amount - $amountPosed, 2);
			} else {
				$amounts[$key] = round($amount * $share / $sharesTotal, 2);
				$amountPosed += $amounts[$key];
			}

		}

		return $amounts;

	}

	/**
	 * Ce qui reste dû sur une souscription : son montant, plus ce qu'un changement de formule signé
	 * lui reporte (`getForAmounts()`). Le partage (`fillAmounts()`) le répartit sur les échéances, et
	 * la résiliation (`deleteAfterBySubscription()`) le pose au jour même quand il n'en reste aucune.
	 * Un report négatif ne fait jamais descendre le reste sous zéro. S'y ajoute ce qui a été rendu à
	 * l'adhérent et qu'elle doit de nouveau (`getAmountReturned()`).
	 */
	private static function getAmountDue(Subscription $eSubscription, float $amountCarried = 0.0): float {

		$eSubscription->expects(['amount']);

		return max(0.0, round(SubscriptionLib::getAmountSum($eSubscription['amount'], $amountCarried, self::getAmountReturned($eSubscription)), 2));

	}

	/**
	 * Ce que « Rendre » a rendu à l'adhérent du trop-versé de cette souscription, et que son montant couvre de
	 * nouveau : une distribution annulée puis rétablie redemande l'argent rendu, pas celui resté dans la cagnotte.
	 * Compté sur le montant que l'élément porte, celui d'un changement annoncé compris. Zéro pour un élément qui ne
	 * vient pas de `getForAmounts()`, seule à lire les remboursements.
	 */
	private static function getAmountReturned(Subscription $eSubscription): float {

		if($eSubscription->offsetExists('returned') === FALSE) {
			return 0.0;
		}

		$overpaid = max(0.0, SubscriptionLib::getAmountSum($eSubscription['returnedMargin'], -$eSubscription['amount']));

		return max(0.0, round(SubscriptionLib::getAmountSum($eSubscription['returned'], -$overpaid), 2));

	}

}
?>

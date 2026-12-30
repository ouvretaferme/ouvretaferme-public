<?php
namespace pass;

class PassLib extends PassCrud {

	/**
	 * Les ventes d'abonnement de chaque structure, avec ce que `getAccountProducts()` en lit (`getSaleForAccount()`),
	 * vidées par `clearCache()`.
	 */
	private static array $cSaleForAccountByStructure = [];

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['customer', 'startAt', 'price'];
	}

	/**
	 * Les abonnements du client à l'offre qui courent encore (`findRunning()`) : un abonnement à qui il ne reste
	 * qu'une livraison se renouvelle sans être un doublon.
	 */
	public static function countRunningByCustomer(Offer $eOffer, \selling\Customer $eCustomer): int {

		$cPass = self::getActiveWithCounts($eOffer)
			->whereCustomer($eCustomer)
			->getCollection();

		return self::findRunning($cPass)->count();

	}

	/**
	 * L'étape de `Pass::customer` qui refuse au client une seconde souscription à l'offre, ou NULL quand rien ne la
	 * refuse : `canceled` quand le seul abonnement qui court encore est résilié, que les écrans disent Résilié
	 * (`Pass::getStatusShown()`), `duplicate` sinon. `$ePassFrom` est l'abonnement d'où part la souscription
	 * (`Pass::acceptFrom()`).
	 */
	public static function getRunningRefusal(Offer $eOffer, \selling\Customer $eCustomer, Pass $ePassFrom = new Pass()): ?string {
		return self::getRefusalAmong(self::getRunningCustomers($eOffer, $eCustomer, $ePassFrom), $eCustomer);
	}

	// Le même refus, lu parmi les clients déjà abonnés à l'offre (`getRunningCustomers()`)
	public static function getRefusalAmong(\Collection $cCustomerRunning, \selling\Customer $eCustomer): ?string {

		if($cCustomerRunning->offsetExists($eCustomer['id']) === FALSE) {
			return NULL;
		}

		return $cCustomerRunning[$eCustomer['id']]['passCanceled'] ? 'canceled' : 'duplicate';

	}

	/**
	 * Le client qui regarde les offres d'une boutique, et le refus de l'abonner ou NULL (`getShopCustomerRefusal()`) : la page
	 * de la boutique ne lui montre alors aucune offre, celle de l'offre et l'envoi lui disent ce refus. À défaut de la fiche
	 * `$eCustomer` de son compte, le client est la fiche de son adresse e-mail, que l'envoi rattache au compte
	 * (`\selling\CustomerLib::getOrAttachByStructure()`). Sans fiche, celle qui naitra du compte en prendra le type
	 * (`\selling\CustomerLib::createFromUser()`), et un visiteur sans compte voit les offres.
	 *
	 * @return array{0: \selling\Customer, 1: ?string}
	 */
	public static function getShopCustomer(\selling\Customer $eCustomer, \user\User $eUser, \structure\Structure $eStructure): array {

		if($eCustomer->empty()) {
			$eCustomer = \selling\CustomerLib::getByUserOrEmailAndStructure($eUser, $eStructure);
		}

		if($eCustomer->empty()) {
			return [$eCustomer, ($eUser['type'] === \user\User::PRIVATE) ? NULL : 'pass\Pass::customer.shopPrivate'];
		}

		return [$eCustomer, self::getShopCustomerRefusal($eCustomer)];

	}

	/**
	 * Le refus d'abonner ce client par une boutique, ou NULL : celui de toute commande en ligne d'un client que la structure a
	 * désactivé, puis celui d'un client qui n'est pas un particulier.
	 */
	private static function getShopCustomerRefusal(\selling\Customer $eCustomer): ?string {

		if($eCustomer->acceptShopOrder() === FALSE) {
			return 'shop\Sale::customer.refused';
		}

		return Pass::acceptCustomer($eCustomer) ? NULL : 'pass\Pass::customer.shopPrivate';

	}

	/**
	 * Le client qui ouvre un lien d'abonnement, et le refus de l'abonner ou NULL, ceux d'une boutique
	 * (`getShopCustomer()`) dits sans elle (`getLinkRefusal()`).
	 *
	 * @return array{0: \selling\Customer, 1: ?string}
	 */
	public static function getLinkCustomer(\user\User $eUser, \structure\Structure $eStructure): array {

		[$eCustomer, $refusal] = self::getShopCustomer(new \selling\Customer(), $eUser, $eStructure);

		return [$eCustomer, self::getLinkRefusal($eCustomer, $refusal)];

	}

	/**
	 * Le refus d'une boutique, qui la nomme et renvoie vers le producteur, ou qui dit professionnel un point de vente, laisse
	 * place à un refus qui ne dit rien de la fiche. Celui d'un professionnel reste.
	 */
	private static function getLinkRefusal(\selling\Customer $eCustomer, ?string $refusal): ?string {

		if(
			$refusal === NULL or
			($refusal === 'pass\Pass::customer.shopPrivate' and ($eCustomer->empty() or $eCustomer->isPro()))
		) {
			return $refusal;
		}

		return 'pass\Pass::customer.linkRefused';

	}

	/**
	 * Le téléphone que le compte n'a pas, lu dans `$input` et posé sur lui pour une souscription en ligne, avec son adresse
	 * quand la souscription la demande et qu'il ne l'a pas : `$failAddress` est alors le refus d'une adresse absente, NULL
	 * sinon. Ce que le compte porte déjà ne se lit pas dans la requête. Rend les propriétés à enregistrer, une fois les refus
	 * écartés.
	 */
	public static function buildUser(\user\User $eUser, ?string $failAddress, array $input): array {

		$phoneMissing = ($eUser['phone'] === NULL);

		if(
			($phoneMissing or $failAddress !== NULL) and
			\user\UserSetting::$accountOpen === FALSE
		) {
			throw new \FailAction('user\User::account.closed');
		}

		// Sans numéro posté, le refus est celui de la commande et non celui du compte, qui s'afficherait en plus
		$properties = ($phoneMissing and var_filter($input['phone'] ?? NULL, '?string') !== NULL) ? ['phone'] : [];

		if($failAddress !== NULL) {
			array_push($properties, 'deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity', 'deliveryCountry');
		}

		$fw = new \FailWatch();
		$l = new \PropertyList('update');

		$eUser->build($properties, $input, $l);

		// Un compte privé accepte un numéro vide, que `build()` tire aussi d'un envoi qui ne porte que des espaces
		if(
			$phoneMissing and
			$eUser['phone'] === NULL and
			$l->isInvalid('phone') === FALSE
		) {
			\selling\Sale::fail('phone.check');
		}

		// Une adresse à moitié saisie a déjà son refus, sur les champs qui manquent
		if(
			$failAddress !== NULL and
			$eUser->hasDeliveryAddress() === FALSE and
			$fw->has('User::deliveryAddress.empty') === FALSE
		) {
			\Fail::log($failAddress);
		}

		return $properties;

	}

	/**
	 * Le poste a-t-il dépassé son plafond de souscriptions par un lien. Le plafond protège ce qu'un envoi écrit et fait
	 * partir : la fiche chez le producteur, l'abonnement et les e-mails. Un envoi refusé avant d'écrire ne compte pas. Le
	 * compteur s'incrémente avant d'être comparé, deux envois simultanés liraient sinon la même valeur.
	 */
	public static function isLinkThrottled(): bool {
		return (\user\ThrottleLib::increment('pass-link-ip', getIp(), PassSetting::LINK_WINDOW) > PassSetting::LINK_LIMIT_IP);
	}

	/**
	 * Les clients déjà abonnés à l'offre, ou `$eCustomer` seul : le panneau du groupe les annote sans les proposer, et
	 * l'ajout du groupe les refuse. `passCanceled` dit que leur abonnement qui court encore (`findRunning()`) est résilié.
	 *
	 * L'abonnement `$ePassFrom` d'où part la souscription ne compte pas quand il arrive à sa fin (`Pass::isEnding()`),
	 * résilié ou non, même s'il court encore : c'est la règle qui a ouvert le geste (`Pass::acceptFrom()`). Clos, il n'est
	 * pas parmi les abonnements lus.
	 */
	public static function getRunningCustomers(Offer $eOffer, \selling\Customer $eCustomer = new \selling\Customer(), Pass $ePassFrom = new Pass()): \Collection {

		$cPass = self::getActiveWithCounts($eOffer)
			->whereCustomer($eCustomer, if: $eCustomer->notEmpty())
			->getCollection();

		$cCustomer = new \Collection();

		foreach(self::findRunning($cPass) as $ePass) {

			if($ePass->is($ePassFrom)) {

				$ePass['offer'] = $eOffer;
				$ePass['lastDate'] = self::getLastDate($ePass);

				if($ePass->isEnding()) {
					continue;
				}

			}

			$eCustomerRunning = $cCustomer[$ePass['customer']['id']] ?? $ePass['customer'];
			$eCustomerRunning['passCanceled'] = (($eCustomerRunning['passCanceled'] ?? TRUE) and $ePass['canceledAt'] !== NULL);

			$cCustomer[$eCustomerRunning['id']] = $eCustomerRunning;

		}

		return $cCustomer;

	}

	/**
	 * L'abonnement du client à l'offre qui court encore et qu'aucun autre ne suit (`findRunning()`), un au plus : celui qui
	 * lui refuse une seconde souscription (`getRunningRefusal()`), pour la page de la boutique qui l'affiche. Vide quand
	 * rien ne la refuse. `subscribeAfter` porte la date de la livraison après laquelle il ne court plus
	 * (`Pass::isRunning()`), ou NULL sans date à venir.
	 */
	public static function getRunningByCustomer(Offer $eOffer, \selling\Customer $eCustomer): Pass {

		$cPass = self::getActiveWithCounts($eOffer)
			->select([
				'sale',
				'cDelivery' => Delivery::model()
					->select(['id', 'date'])
					->whereStatus(Delivery::PLANNED)
					->sort(['date' => SORT_ASC, 'position' => SORT_ASC])
					->delegateCollection('pass')
			])
			->whereCustomer($eCustomer)
			->getCollection();

		$ePass = self::findRunning($cPass)->first() ?? new Pass();

		if($ePass->empty()) {
			return $ePass;
		}

		$ePass['customer'] = $eCustomer;

		// L'abonnement cesse de courir quand il ne reste que la dernière livraison, ou à la première faite quand il n'en
		// reste qu'une
		$dates = $ePass['cDelivery']->getColumn('date');
		$date = $dates[max(count($dates) - 2, 0)] ?? NULL;

		$ePass['subscribeAfter'] = ($date !== NULL and $date >= \Clock::date()) ? $date : NULL;

		return $ePass;

	}

	/**
	 * Ce que la souscription en ligne propose de l'offre à un client reconnu, en boutique comme par le lien : ses premières
	 * livraisons commencent après sa dernière livraison à l'offre (`getLastDateByCustomer()`), et `$start` est cochée si elle
	 * en est. Rien ne change sur l'offre pour un compte sans fiche, ni quand la souscription est refusée : la page en montre
	 * alors le contenu.
	 *
	 * Rend l'abonnement du client qui refuse la souscription et son refus, un abonnement vide et NULL sinon : celui en cours
	 * (`getRunningByCustomer()`), ou, quand l'offre n'a plus de date à lui proposer, celui de sa dernière livraison (`last`),
	 * dont `subscribeAfter` porte la date. Un client refusé pour une autre raison, `$customerRefusal`, ne lit pas ce second
	 * refus : sa page reste celle de l'offre.
	 *
	 * @return array{0: Pass, 1: ?string}
	 */
	public static function fillPublicByCustomer(Offer $eOffer, \selling\Customer $eCustomer, ?string $start, ?string $customerRefusal = NULL): array {

		if($eCustomer->empty()) {
			return [new Pass(), NULL];
		}

		$ePass = self::getRunningByCustomer($eOffer, $eCustomer);

		if($ePass->notEmpty()) {
			return [$ePass, $ePass->getRefusal()];
		}

		if($customerRefusal !== NULL) {
			return [new Pass(), NULL];
		}

		$after = $eOffer->isCount() ? NULL : self::getLastDateByCustomer($eOffer, $eCustomer);

		// Passée, elle ne repousse rien
		if($after === NULL or $after <= \Clock::date()) {
			return [new Pass(), NULL];
		}

		if(OfferLib::getPublicStarts($eOffer, $after) === []) {

			$ePass = self::getByDateAndCustomer($eOffer, $eCustomer, $after);
			$ePass['customer'] = $eCustomer;
			$ePass['subscribeAfter'] = $after;

			return [$ePass, 'last'];

		}

		OfferLib::fillPublic($eOffer, $after);
		OfferLib::fillPublicStart($eOffer, $start);

		return [new Pass(), NULL];

	}

	// L'abonnement du client à l'offre qui a une livraison non annulée à cette date, le plus récent s'ils sont plusieurs
	private static function getByDateAndCustomer(Offer $eOffer, \selling\Customer $eCustomer, string $date): Pass {

		return Pass::model()
			->select(['id', 'sale', 'status', 'canceledAt'])
			->whereOffer($eOffer)
			->whereCustomer($eCustomer)
			->whereId('IN', new DeliveryModel()
				->select('pass')
				->whereDate($date)
				->whereStatus('!=', Delivery::CANCELED)
				->getSql())
			->sort(['id' => SORT_DESC])
			->get();

	}

	// Les abonnements actifs de l'offre, avec leurs livraisons à faire et faites comptées
	private static function getActiveWithCounts(Offer $eOffer): PassModel {

		$count = fn(string $status) => Delivery::model()
			->whereStatus($status)
			->group('pass')
			->delegateProperty('pass', new \Sql('COUNT(*)', 'int'), fn($value) => $value ?? 0);

		return Pass::model()
			->select([
				'id', 'offer', 'customer', 'status', 'canceledAt',
				'planned' => $count(Delivery::PLANNED),
				'done' => $count(Delivery::DONE),
			])
			->whereOffer($eOffer)
			->whereStatus(Pass::ACTIVE);

	}

	/**
	 * Parmi les abonnements lus par `getActiveWithCounts()`, ceux qui courent encore (`Pass::isRunning()`) et qu'aucun autre
	 * ne suit (`getNexts()`). Le dernier abonnement dit seul si le client est abonné : celui d'avant peut garder des
	 * livraisons jamais marquées livrées.
	 */
	private static function findRunning(\Collection $cPass): \Collection {

		$cPassRunning = $cPass->find(fn(Pass $e) => $e->isRunning());
		$cPassNext = self::getNexts($cPassRunning);

		return $cPassRunning->find(fn(Pass $e) => $cPassNext->offsetExists($e['id']) === FALSE);

	}

	/**
	 * L'abonnement qui suit chacun de ceux de `$cPass`, par identifiant d'abonnement : le premier que le même client a pris
	 * ensuite à la même offre. Un abonnement résilié qui n'a plus rien à livrer ne compte pas, celui d'avant reste à
	 * renouveler (`Pass::acceptRenew()`). Un abonnement sans suivant n'a pas de clé. `$cPassOther` porte les abonnements de
	 * ces clients à ces offres quand l'appelant les a lus, par identifiant croissant.
	 */
	private static function getNexts(\Collection $cPass, ?\Collection $cPassOther = NULL): \Collection {

		$cPassNext = new \Collection();

		if($cPass->empty()) {
			return $cPassNext;
		}

		$cPass->expects(['offer', 'customer']);

		$cPassOther ??= Pass::model()
			->select(['id', 'offer', 'customer', 'startAt', 'status'])
			->whereOffer('IN', $cPass->getColumnCollection('offer'))
			->whereCustomer('IN', $cPass->getColumnCollection('customer'))
			->sort(['id' => SORT_ASC])
			->getCollection();

		$othersByCustomer = [];

		foreach($cPassOther as $ePassOther) {

			if($ePassOther['status'] !== Pass::CANCELED) {
				$othersByCustomer[$ePassOther['offer']['id']][$ePassOther['customer']['id']][] = $ePassOther;
			}

		}

		foreach($cPass as $ePass) {

			foreach($othersByCustomer[$ePass['offer']['id']][$ePass['customer']['id']] ?? [] as $ePassOther) {

				if($ePassOther['id'] > $ePass['id']) {
					$cPassNext[$ePass['id']] = $ePassOther;
					break;
				}

			}

		}

		return $cPassNext;

	}

	/**
	 * Ce que `Pass::acceptRenew()` et `Pass::acceptResume()` lisent : les livraisons à faire et faites, la dernière date
	 * des livraisons non annulées, un abonnement qui suit celui-ci (`getNexts()`), et les premières livraisons d'un
	 * abonnement suivant, après `renewAfter`, la dernière livraison non annulée du client à l'offre. `otherRunning` dit
	 * qu'un autre abonnement du client à l'offre court encore, lu comme à l'envoi (`getRunningCustomers()`) pour un résilié
	 * dont un autre abonnement est en cours, le seul que cette lecture peut fermer.
	 * Pose aussi les abonnements voisins du même client sur l'offre, dans l'ordre de souscription, que la fiche lie :
	 * `ePassPrevious`, celui d'avant, résilié compris, et `ePassNext`, le premier d'après qui n'est pas résilié, ou le
	 * premier d'après quand ils le sont tous.
	 * Pose enfin ce que « Remettre à livrer » lit sur un abonnement résilié (`fillUndoCanceled()`).
	 */
	public static function fillRenew(Pass $e): void {

		$e->expects(['id', 'offer', 'customer', 'canceledAt']);

		$cDelivery = Delivery::model()
			->select(['id', 'status', 'date', 'doneAt', 'position'])
			->wherePass($e)
			->whereStatus('!=', Delivery::CANCELED)
			->getCollection();

		$e['planned'] = $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::PLANNED)->count();
		$e['done'] = $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE)->count();

		$dates = $cDelivery->getColumn('date');
		$e['lastDate'] = ($dates === []) ? NULL : max($dates);

		$cPass = Pass::model()
			->select(['id', 'offer', 'customer', 'status', 'canceledAt', 'createdAt'])
			->whereOffer($e['offer'])
			->whereCustomer($e['customer'])
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cPassBefore = $cPass->find(fn(Pass $ePass) => $ePass['id'] < $e['id']);
		$cPassAfter = $cPass->find(fn(Pass $ePass) => $ePass['id'] > $e['id']);

		$e['ePassPrevious'] = $cPassBefore->empty() ? new Pass() : $cPassBefore->last();
		$e['ePassNext'] = $cPassAfter->find(
			fn(Pass $ePass) => $ePass['canceledAt'] === NULL,
			limit: 1,
			default: $cPassAfter->empty() ? new Pass() : $cPassAfter->first()
		);

		$e['renewed'] = self::getNexts(new \Collection([$e]), $cPass)->notEmpty();

		$e['otherRunning'] = (
			$e['canceledAt'] !== NULL and
			$cPass->contains(fn(Pass $ePass) => $ePass->is($e) === FALSE and $ePass['status'] === Pass::ACTIVE) and
			self::getRunningCustomers($e['offer'], $e['customer'], $e)->notEmpty()
		);

		$e['renewAfter'] = self::getLastDateByCustomer($e['offer'], $e['customer']);
		$e['renewStarts'] = OfferLib::getStarts($e['offer'], $e['renewAfter']);

		self::fillUndoCanceled($e, $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE));

	}

	/**
	 * Ce qu'il reste à livrer (`planned`) des abonnements d'avant et d'après celui de la fiche, que `fillRenew()` a posés :
	 * une requête, aucune pour un client qui n'en a pas d'autre à la même offre.
	 */
	public static function fillNeighbors(Pass $e): void {

		$e->expects(['ePassPrevious', 'ePassNext']);

		$cPass = new \Collection([$e['ePassPrevious'], $e['ePassNext']])->find(fn(Pass $ePass) => $ePass->notEmpty(), clone: FALSE);

		if($cPass->empty()) {
			return;
		}

		$cDelivery = Delivery::model()
			->select([
				'pass',
				'planned' => new \Sql('COUNT(*)', 'int'),
			])
			->wherePass('IN', $cPass)
			->whereStatus(Delivery::PLANNED)
			->group('pass')
			->getCollection(index: 'pass');

		foreach($cPass as $ePass) {
			$ePass['planned'] = $cDelivery->offsetExists($ePass['id']) ? $cDelivery[$ePass['id']]['planned'] : 0;
		}

	}

	/**
	 * Ce que `Delivery::acceptUndo()` lit sur chacun des abonnements de `$cPass`, comme `fillRenew()` le pose sur un
	 * seul : les livraisons à faire `planned` et faites `done`, `renewed`, un abonnement qui suit celui-ci
	 * (`getNexts()`), et ce que la remise d'un résilié lit (`fillUndoCanceled()`). Deux lectures quel que soit
	 * le nombre d'abonnements, pour la liste d'une date, et celles du réglé d'un résilié que le geste laisse ouvert.
	 */
	public static function fillRenewedByPasses(\Collection $cPass): void {

		if($cPass->empty()) {
			return;
		}

		$cPass->expects(['offer', 'customer']);

		$cDelivery = Delivery::model()
			->select(['id', 'pass', 'status', 'doneAt', 'position'])
			->wherePass('IN', $cPass)
			->whereStatus('!=', Delivery::CANCELED)
			->getCollection();

		$cPassNext = self::getNexts($cPass);

		foreach($cPass as $ePass) {
			$ePass['planned'] = 0;
			$ePass['done'] = 0;
			$ePass['renewed'] = $cPassNext->offsetExists($ePass['id']);
		}

		$byPass = [];

		foreach($cDelivery as $eDelivery) {

			$ePass = $cPass[$eDelivery['pass']['id']];

			match($eDelivery['status']) {
				Delivery::PLANNED => $ePass['planned']++,
				Delivery::DONE => $ePass['done']++
			};

			if($eDelivery['status'] === Delivery::DONE) {
				$byPass[$ePass['id']] ??= new \Collection();
				$byPass[$ePass['id']][$eDelivery['id']] = $eDelivery;
			}

		}

		foreach($cPass as $ePass) {
			self::fillUndoCanceled($ePass, $byPass[$ePass['id']] ?? new \Collection());
		}

	}

	/**
	 * Le jour où commence l'abonnement qui suit chacun de ceux de `$cPass` (`getNexts()`), par identifiant d'abonnement :
	 * `DeliveryLib::getMoveDates()` et `DeliveryLib::move()` gardent avant ce jour la livraison que retient
	 * `DeliveryLib::isReachingNext()`. Un abonnement sans suivant n'a pas de clé, et celui d'un carnet, qui n'a pas de
	 * première date, vaut NULL.
	 *
	 * @return array<int, ?string>
	 */
	public static function getNextStarts(\Collection $cPass): array {

		$nextStarts = [];

		foreach(self::getNexts($cPass) as $id => $ePassNext) {
			$nextStarts[$id] = $ePassNext['startAt'];
		}

		return $nextStarts;

	}

	/**
	 * Ce que `Delivery::acceptUndoCanceled()` lit sur l'abonnement `$e`, de ses livraisons faites `$cDeliveryDone` :
	 * `eDeliveryLastDone`, la dernière faite, la plus grande `doneAt` et, à égalité, la plus grande `position` ; et
	 * `paidAcceptedActive`, le réglé net de la souscription admis par la règle d'un abonnement en cours, comme s'il était
	 * déjà remis (`PaymentLib::getPaidAmountAccepted()`). Ce réglé ne se lit que sur un abonnement résilié hors cagnotte
	 * dont la dernière livraison faite suit la résiliation, sans carnet suivant pris, pour un client particulier : la
	 * cagnotte rend la part par `refundWallet()` sans garde de règlement, et ailleurs le geste est fermé ou relève
	 * d'`acceptUndoState()`. Sous la transaction de `DeliveryLib::undo()`, les règlements se relisent verrouillés.
	 */
	private static function fillUndoCanceled(Pass $e, \Collection $cDeliveryDone): void {

		$e->expects(['status', 'renewed']);

		$eDeliveryLast = new Delivery();

		foreach($cDeliveryDone as $eDelivery) {

			if(
				$eDeliveryLast->empty() or
				$eDelivery['doneAt'] > $eDeliveryLast['doneAt'] or
				($eDelivery['doneAt'] === $eDeliveryLast['doneAt'] and $eDelivery['position'] > $eDeliveryLast['position'])
			) {
				$eDeliveryLast = $eDelivery;
			}

		}

		$e['eDeliveryLastDone'] = $eDeliveryLast;
		$e['paidAcceptedActive'] = TRUE;

		if($e['status'] !== Pass::CANCELED) {
			return;
		}

		$e->expects(['structure', 'canceledAt', 'offer' => ['paymentMode'], 'customer' => ['type'], 'sale' => ['priceIncludingVat']]);

		if($e['offer']->isWallet()) {
			return;
		}

		if(
			$e['canceledAt'] === NULL or
			$eDeliveryLast->empty() or
			$e['canceledAt'] >= $eDeliveryLast['doneAt'] or
			$e['renewed'] or
			$e['customer']->isPrivate() === FALSE
		) {
			$e['paidAcceptedActive'] = FALSE;
			return;
		}

		$eSale = clone $e['sale'];
		$eSale['structure'] = $e['structure'];
		$eSale['pass'] = $e;

		// Sans les avoirs : la règle ajoute elle-même ce qu'ils ont rendu, qui compterait sinon deux fois
		$paid = PaymentLib::getPaid($eSale, new \Collection(), Pass::model()->inCallerTransaction());

		$e['paidAcceptedActive'] = PaymentLib::getPaidAmountAccepted($eSale, Pass::ACTIVE)($paid);

	}

	// La dernière date des livraisons non annulées d'un abonnement, relue sous le verrou de l'offre par `subscribe()`
	public static function getLastDate(Pass $e): ?string {

		return Delivery::model()
			->select(['last' => new \Sql('MAX(date)')])
			->wherePass($e)
			->whereStatus('!=', Delivery::CANCELED)
			->get()['last'] ?? NULL;

	}

	// La même, sur tous les abonnements du client à l'offre : celui qui en suit un autre commence après elle. NULL pour un
	// compte sans fiche client
	public static function getLastDateByCustomer(Offer $eOffer, \selling\Customer $eCustomer): ?string {

		if($eCustomer->empty()) {
			return NULL;
		}

		return Delivery::model()
			->select(['last' => new \Sql('MAX(date)')])
			->wherePass('IN', new PassModel()
				->select('id')
				->whereOffer($eOffer)
				->whereCustomer($eCustomer)
				->getSql())
			->whereStatus('!=', Delivery::CANCELED)
			->get()['last'] ?? NULL;

	}

	// Les abonnés en cours de chaque offre
	public static function getByOffers(\Collection $cOffer): \Collection {

		if($cOffer->empty()) {
			return new \Collection();
		}

		return Pass::model()
			->select(Pass::getSelection())
			->whereOffer('IN', $cOffer)
			->whereStatus(Pass::ACTIVE)
			->sort(['createdAt' => SORT_ASC])
			->getCollection(NULL, NULL, ['offer', 'id']);

	}

	// Combien la structure a d'abonnements en cours, sur toutes ses offres, comme `getByOffers()` les rend
	public static function countActive(\structure\Structure $eStructure): int {

		return Pass::model()
			->whereStructure($eStructure)
			->whereStatus(Pass::ACTIVE)
			->count();

	}

	// La structure a au moins un abonnement, en cours, terminé ou résilié
	public static function hasAny(\structure\Structure $eStructure): bool {

		return Pass::model()
			->whereStructure($eStructure)
			->exists();

	}

	// Combien des offres de `$cOffer` ont un abonné en cours, comme `getByOffers()` les rend
	public static function countOffers(\structure\Structure $eStructure, \Collection $cOffer): int {

		if($cOffer->empty()) {
			return 0;
		}

		return Pass::model()
			->whereStructure($eStructure)
			->whereOffer('IN', $cOffer)
			->whereStatus(Pass::ACTIVE)
			->getValue(new \Sql('COUNT(DISTINCT offer)', 'int'));

	}

	// Les abonnements terminés et résiliés de la structure, par offre
	public static function getEnded(\structure\Structure $eStructure): \Collection {

		return Pass::model()
			->select(Pass::getSelection())
			->whereStructure($eStructure)
			->whereStatus('IN', [Pass::CLOSED, Pass::CANCELED])
			->sort(['createdAt' => SORT_ASC])
			->getCollection(NULL, NULL, ['offer', 'id']);

	}

	/**
	 * Les livraisons de chacun des abonnements de `$cPass`, en une requête : `planned` celles à faire, `done` les faites,
	 * `next` la date de la prochaine à faire, et `lastDate` celle de la dernière qui n'est pas annulée. Une livraison sans
	 * date se compte et n'en donne aucune.
	 */
	public static function fillDeliveriesByPasses(\Collection $cPass): void {

		if($cPass->empty()) {
			return;
		}

		$planned = 'status = '.Delivery::model()->format(Delivery::PLANNED);

		$cDelivery = Delivery::model()
			->select([
				'pass',
				'planned' => new \Sql('SUM('.$planned.')', 'int'),
				'done' => new \Sql('SUM(status = '.Delivery::model()->format(Delivery::DONE).')', 'int'),
				'next' => new \Sql('MIN(IF('.$planned.', date, NULL))'),
				'lastDate' => new \Sql('MAX(date)'),
			])
			->wherePass('IN', $cPass)
			->whereStatus('!=', Delivery::CANCELED)
			->group('pass')
			->getCollection(index: 'pass');

		foreach($cPass as $ePass) {

			$eDelivery = $cDelivery[$ePass['id']] ?? new Delivery(['planned' => 0, 'done' => 0, 'next' => NULL, 'lastDate' => NULL]);

			foreach(['planned', 'done', 'next', 'lastDate'] as $property) {
				$ePass[$property] = $eDelivery[$property];
			}

		}

	}

	/**
	 * Ce que `Pass::acceptRenew()` lit sur chacun des abonnements de la console, comme `fillRenew()` le pose sur celui de la
	 * fiche, sans aucune requête : `$cPass` porte tous les abonnements de la structure, en cours, terminés et résiliés, avec
	 * leur dernière livraison (`fillDeliveriesByPasses()`). Se joue donc avant tout tri de la liste, qui lui cacherait le
	 * suivant d'un abonnement.
	 */
	public static function fillEnding(\Collection $cPass): void {

		$cPass->expects(['offer', 'customer', 'lastDate']);

		$cPassOther = new \Collection()
			->mergeCollection($cPass, reindex: FALSE)
			->sort(['id' => SORT_ASC]);
		$cPassNext = self::getNexts($cPass, $cPassOther);

		$lastDates = [];

		foreach($cPassOther as $ePass) {
			$lastDate = $lastDates[$ePass['offer']['id']][$ePass['customer']['id']] ?? NULL;
			$lastDates[$ePass['offer']['id']][$ePass['customer']['id']] = max($lastDate, $ePass['lastDate']);
		}

		foreach($cPass as $ePass) {
			$ePass['renewed'] = $cPassNext->offsetExists($ePass['id']);
			$ePass['renewAfter'] = $lastDates[$ePass['offer']['id']][$ePass['customer']['id']];
			$ePass['renewStarts'] = OfferLib::getStarts($ePass['offer'], $ePass['renewAfter']);
		}

	}

	/**
	 * La vue « Reste dû » de la console, rangée sur ce que `PaymentLib::fillLate()` a posé sur les abonnements de `$cPass`,
	 * en cours, terminés et résiliés : `cPass` ceux qui ont une échéance en retard, de la plus ancienne à la plus récente, puis
	 * ceux qui doivent une somme sans échéance passée (`Pass::getOwedNotLate()`), dans l'ordre de leurs échéances
	 * (`Pass::getPaymentDue()`), la souscription datant celui qui n'en a pas ; `cPaymentNext` les échéances des jours suivants.
	 * Un abonnement en retard qui doit aussi une échéance du jour est une seule fois dans `cPass`, que `passes` compte, et dans
	 * `totalLate` comme dans `totalDue`. `total` réunit ces deux-là : une échéance à venir n'est pas encore une dette.
	 *
	 * Avec `$date`, la vue ne garde que les abonnés de la liste de cette date (`DeliveryLib::getByDate()`), ceux que compte
	 * la rangée « Reste dû » de sa page, avec ce qu'ils devront ce jour-là (`Pass::getOwedOn()`), sans ce qui vient après.
	 *
	 * @return array{cPass: \Collection, cPaymentNext: \Collection, passes: int, total: float, totalLate: float, totalDue: float, totalNext: float}
	 */
	public static function getOwed(\structure\Structure $eStructure, \Collection $cPass, ?string $date = NULL): array {

		if($date !== NULL) {

			$passIds = Delivery::model()
				->select('pass')
				->whereStructure($eStructure)
				->whereDate($date)
				->whereStatus('!=', Delivery::CANCELED)
				->getColumn('pass')
				->getIds();

			$cPass = $cPass->find(fn(Pass $e) => in_array($e['id'], $passIds, TRUE));

		}

		$cPassLate = $cPass
			->find(fn(Pass $e) => $e['owedLate'] > 0.0)
			->sort(fn(Pass $e1, Pass $e2) => ($e1['paymentLate'] <=> $e2['paymentLate']) ?: self::compareByCustomer($e1, $e2));

		$cPassDue = $cPass
			->find(fn(Pass $e) => $e->getOwedNotLate($date) > 0.0)
			->sort(fn(Pass $e1, Pass $e2) => (
				($e1->getPaymentDue($date) ?? substr($e1['createdAt'], 0, 10)) <=>
				($e2->getPaymentDue($date) ?? substr($e2['createdAt'], 0, 10))
			) ?: self::compareByCustomer($e1, $e2));

		$cPaymentNext = new \Collection();

		if($date === NULL) {

			foreach($cPass as $ePass) {
				$cPaymentNext->mergeCollection($ePass['cPaymentNext']);
			}

			$cPaymentNext->sort(fn(Payment $e1, Payment $e2) => ($e1['dueAt'] <=> $e2['dueAt']) ?: self::compareByCustomer($e1['pass'], $e2['pass']));

		}

		$cPassOwed = new \Collection()
			->mergeCollection($cPassLate, reindex: FALSE)
			->mergeCollection($cPassDue, reindex: FALSE);

		$totalLate = round($cPassLate->sum('owedLate'), 2);
		$totalDue = round($cPassDue->sum(fn(Pass $e) => $e->getOwedNotLate($date)), 2);

		return [
			'cPass' => $cPassOwed,
			'cPaymentNext' => $cPaymentNext,
			'passes' => $cPassOwed->count(),
			'total' => round($totalLate + $totalDue, 2),
			'totalLate' => $totalLate,
			'totalDue' => $totalDue,
			'totalNext' => round($cPaymentNext->sum('missing'), 2),
		];

	}

	// Les abonnements en cours, puis les terminés et les résiliés, chacun par nom de client, puis d'offre
	public static function getFound(\Collection $cPass): \Collection {

		return $cPass
			->find()
			->sort(fn(Pass $e1, Pass $e2) => (($e2['status'] === Pass::ACTIVE) <=> ($e1['status'] === Pass::ACTIVE))
				?: \L::getCollator(TRUE)->compare($e1['customer']->getName(), $e2['customer']->getName())
				?: \L::getCollator(TRUE)->compare($e1['offer']['name'], $e2['offer']['name'])
				?: ($e1['id'] <=> $e2['id']));

	}

	/**
	 * La recherche des abonnés telle que l'adresse la porte, pour la page et pour la fiche qui y ramène : `search` le nom du
	 * client, `filter` l'état, `due` le règlement, `offers` l'offre. Une valeur inconnue ne cherche rien, sauf une offre, qui
	 * ne se juge que contre celles que la page a lues (`getBySearch()`). Ses critères se lisent par `PassSetting::getCriteria()`.
	 */
	public static function getSearch(): \Search {

		$name = mb_substr(GET('search', default: ''), 0, PassSetting::SEARCH_LENGTH_MAX);

		return new \Search([
			// Sans lettre ni chiffre, comme « ?? », le nom répondrait à tous les clients
			'search' => (toFqn($name) === '') ? '' : $name,
			'filter' => GET('filter', PassSetting::FILTERS),
			'due' => GET('due', PassSetting::DUES),
			'offers' => GET('offers', 'pass\Offer'),
		]);

	}

	/**
	 * Les abonnements de `$cPass` qui répondent à tous les critères de `getSearch()`, et ceux en cours quand elle n'en a aucun.
	 * Ils gardent l'ordre de la liste du règlement cherché, sinon celui de la liste de l'état. Le nom se compare sans accent
	 * ni casse, comme `PassSearch` le compare dans le navigateur.
	 *
	 * @param array<string, \Collection> $states Les abonnements de chaque état (`PassSetting::FILTERS`)
	 * @param array<string, \Collection> $dues Les abonnements de chaque règlement (`PassSetting::DUES`)
	 */
	public static function getBySearch(\Search $search, \Collection $cPass, array $states, array $dues): \Collection {

		$filter = (PassSetting::getCriteria($search) === []) ? 'running' : $search->get('filter');
		$due = $search->get('due');

		$cPassState = ($filter === NULL) ? $cPass : $states[$filter];
		$cPassFrom = ($due === NULL) ? $cPassState : $dues[$due];

		$eOffer = $search->get('offers');
		$name = toFqn($search->get('search'));

		return $cPassFrom->find(fn(Pass $e) => (
			$cPassState->offsetExists($e['id']) and
			($eOffer->empty() or $e['offer']->is($eOffer)) and
			($name === '' or str_contains(toFqn($e['customer']->getName()), $name))
		));

	}

	// Les listes de la console se rangent par nom de client à égalité de date, et par abonnement pour un même client
	private static function compareByCustomer(Pass $e1, Pass $e2): int {
		return \L::getCollator(TRUE)->compare($e1['customer']->getName(), $e2['customer']->getName()) ?: ($e1['id'] <=> $e2['id']);
	}

	/**
	 * Les abonnements à renouveler (`Pass::isRenewDue()`), de la dernière livraison la plus proche à la plus lointaine, ceux
	 * d'un carnet à la fin, qui n'a pas de date.
	 */
	public static function getRenewDue(\Collection $cPass): \Collection {

		return $cPass
			->find(fn(Pass $e) => $e->isRenewDue())
			->sort(fn(Pass $e1, Pass $e2) => ([$e1['lastDate'] === NULL, $e1['lastDate']] <=> [$e2['lastDate'] === NULL, $e2['lastDate']]) ?: self::compareByCustomer($e1, $e2));

	}

	// Les abonnements qu'il faut rembourser (`Pass::isOverpaid()`), en cours comme résiliés, par nom de client
	public static function getOverpaid(\Collection $cPass): \Collection {

		return $cPass
			->find(fn(Pass $e) => $e->isOverpaid())
			->sort(self::compareByCustomer(...));

	}

	// Les abonnements dont un débit est à vérifier chez le prestataire (`Payment::isCardToConfirm()`), par nom de client
	public static function getDebitsToConfirm(\Collection $cPass): \Collection {

		return $cPass
			->find(fn(Pass $e) => $e['ePaymentToConfirm']->notEmpty())
			->sort(self::compareByCustomer(...));

	}

	/**
	 * Une livraison à faire restée sur une date que son offre a fermée, que la console signale (`nextClosed`, la plus
	 * proche, ou NULL) : fermer la date déplace les livraisons qui y tombent (`DeliveryLib::closeDate()`), et une
	 * livraison qui y reste est à décaler ou à annuler (`Delivery::isToMove()`). Elle ne compte plus comme prochaine
	 * livraison (`next`), qui passe à la suivante, ou à NULL. `nextClosedMove` dit si elle se décale, comme la page de sa
	 * date le dit, et `plannedClosed` combien l'abonné en a, que `planned` compte aussi. Une requête sur les seuls abonnés
	 * des offres qui ont fermé une date, et celles de `DeliveryLib::fillMoveDates()` quand une livraison y est restée.
	 *
	 * Rend, par date, le nombre des livraisons restées à décaler et à annuler : ensemble, le `closed` de la date
	 * (`DeliveryLib::getNextDates()`). `$ccPass` porte donc tous les abonnés des offres, avant qu'une vue n'en écarte.
	 *
	 * @return array<string, array{move: int, cancel: int}>
	 */
	public static function fillNextClosed(\Collection $cOffer, \Collection $ccPass): array {

		$cPassClosed = new \Collection();
		$cPassOffer = new \Collection();

		foreach($ccPass as $offerId => $cPass) {

			foreach($cPass as $ePass) {

				$ePass['nextClosed'] = NULL;
				$ePass['nextClosedMove'] = FALSE;
				$ePass['plannedClosed'] = 0;

				if($cOffer[$offerId]->getClosedDates() !== []) {

					$cPassClosed[$ePass['id']] = $ePass;

					// Les dates fermées se lisent sur l'offre de `$cOffer`, et l'abonnement de la console garde la sienne
					$ePassOffer = clone $ePass;
					$ePassOffer['offer'] = $cOffer[$offerId];
					$cPassOffer[$ePass['id']] = $ePassOffer;

				}

			}

		}

		if($cPassClosed->empty()) {
			return [];
		}

		$cDelivery = Delivery::model()
			->select(['id', 'pass', 'date', 'status'])
			->wherePass('IN', $cPassClosed)
			->whereStatus(Delivery::PLANNED)
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		foreach($cDelivery as $eDelivery) {
			$eDelivery['pass'] = $cPassOffer[$eDelivery['pass']['id']];
		}

		DeliveryLib::fillMoveDates($cDelivery);

		$next = [];
		$closed = [];

		foreach($cDelivery as $eDelivery) {

			$ePass = $cPassClosed[$eDelivery['pass']['id']];

			if($eDelivery->isOnClosedDate()) {

				$move = $eDelivery->isToMove();

				if($ePass['nextClosed'] === NULL) {
					$ePass['nextClosed'] = $eDelivery['date'];
					$ePass['nextClosedMove'] = $move;
				}

				$ePass['plannedClosed']++;

				$closed[$eDelivery['date']] ??= ['move' => 0, 'cancel' => 0];
				$closed[$eDelivery['date']][$move ? 'move' : 'cancel']++;

			} else {
				$next[$ePass['id']] ??= $eDelivery['date'];
			}

		}

		foreach($cPassClosed as $ePass) {
			if($ePass['nextClosed'] !== NULL) {
				$ePass['next'] = $next[$ePass['id']] ?? NULL;
			}
		}

		return $closed;

	}

	/**
	 * L'abonnement d'une liste de ventes, sous `ePassSource` : celui que souscrit une vente de souscription, et celui
	 * qu'une vente de livraison livre. Celui dont un avoir annule des livraisons est sous `ePassCredited`. La liste
	 * des ventes y lit le nom de l'offre, ce que la souscription a réglé
	 * (`PaymentLib::fillSettledByPasses()`), et le reste dû que compte la console : celui des échéances du jour et
	 * passées (`PaymentLib::fillLate()`), ou, réglé par la cagnotte, celui des livraisons faites qu'elle n'a pas réglées
	 * (`PaymentLib::fillWalletDueByPasses()`). La cagnotte des clients ne se lit que quand un abonnement se règle par elle.
	 * Chaque vente dit aussi ce qui la ferme à la facture (`fillInvoiceRefusals()`). Aucune requête quand la liste n'a
	 * aucune vente d'abonnement.
	 */
	public static function fillBySales(\Collection $cSale): void {

		$select = [
			'id', 'structure', 'status', 'price', 'deliveries', 'cardExternalId', 'cardConsentAt', 'cardStoppedAt',
			'offer' => ['name', 'paymentMode'],
			'customer',
			'sale' => ['document', 'priceIncludingVat', 'paymentStatus', 'invoice' => ['paymentStatus']]
		];

		$cSalePass = $cSale->find(fn(\selling\Sale $eSale) => $eSale->isPass());
		// La souscription et son avoir portent leur abonnement, dont `\selling\Sale::acceptManualPayment()` lit le mode de règlement
		$cSaleWithPass = $cSale->find(fn(\selling\Sale $eSale) => $eSale['pass']->notEmpty());

		$cDelivery = $cSalePass->empty() ? new \Collection() : Delivery::model()
			->select(['sale', 'pass'])
			->whereSale('IN', $cSalePass)
			->getCollection(index: 'sale');

		// Une requête pour les abonnements livrés et souscrits, un abonnement pouvant être les deux dans la même liste
		$passes = array_merge(
			$cDelivery->getColumnCollection('pass')->getIds(),
			$cSaleWithPass->getColumnCollection('pass')->getIds()
		);

		$cPass = ($passes === []) ? new \Collection() : Pass::model()
			->select($select)
			->whereId('IN', array_unique($passes))
			->getCollection(index: 'id');

		// Le solde que lit `Pass::getWalletMissing()`, des seuls abonnés réglés par la cagnotte
		$cPassWallet = $cPass->find(fn(Pass $ePass) => $ePass['offer']->isWallet(), clone: FALSE);

		$cCustomerWallet = $cPassWallet->empty() ? new \Collection() : \selling\Customer::model()
			->select(['id', 'wallet'])
			->whereId('IN', $cPassWallet->getColumnCollection('customer'))
			->getCollection(index: 'id');

		foreach($cPassWallet as $ePass) {
			$ePass['customer'] = $cCustomerWallet[$ePass['customer']['id']];
		}

		PaymentLib::setPaymentMode($cSaleWithPass, $cPass);

		foreach($cSale as $eSale) {

			if($cDelivery->offsetExists($eSale['id'])) {
				$eSale['ePassSource'] = $cPass[$cDelivery[$eSale['id']]['pass']['id']];
			} else if($eSale->isPassSubscription()) {
				$eSale['ePassSource'] = $cPass[$eSale['pass']['id']];
			} else {
				$eSale['ePassSource'] = new Pass();
			}

			// À part, un avoir ayant son propre règlement
			$eSale['ePassCredited'] = $eSale->isPassCreditNote() ? $cPass[$eSale['pass']['id']] : new Pass();

		}

		// Le reste dû que compte la console, celui d'une cagnotte sur ses livraisons faites
		PaymentLib::fillLate(new \Collection([$cPass]));

		self::fillInvoiceRefusals($cSale);

	}

	/**
	 * L'état de l'abonnement que souscrit chaque vente d'une liste de commandes vue par son client, sous `ePassStatus`, un
	 * abonnement vide pour toute autre vente : la colonne de l'état y dit celui de l'abonnement, que la souscription,
	 * livrée le jour où elle est prise, ne dit pas. Une requête pour toute la liste, aucune sans souscription d'une
	 * structure ouverte aux abonnements.
	 */
	public static function fillStatusBySales(\Collection $cSale): void {

		$cSaleSubscription = $cSale->find(fn(\selling\Sale $eSale) => (
			$eSale->isPassSubscription() and
			PassSetting::isActive($eSale['structure'])
		));

		$cPass = $cSaleSubscription->empty() ? new \Collection() : Pass::model()
			->select(['id', 'status', 'canceledAt'])
			->whereId('IN', $cSaleSubscription->getColumnCollection('pass'))
			->getCollection(index: 'id');

		// Un avoir porte l'abonnement qu'il rembourse, et une structure hors des abonnements le sien : ni l'un ni l'autre
		// ne dit son état
		foreach($cSale as $eSale) {
			$eSale['ePassStatus'] = ($eSale->isPassSubscription() and $cPass->offsetExists($eSale['pass']['id'])) ? $cPass[$eSale['pass']['id']] : new Pass();
		}

	}

	// Ce que la commande d'un client lit de l'abonnement qu'une livraison ou un avoir lui rattache : le nom de l'offre, et
	// la vente de souscription, que le lien n'ouvre que si le client y a accès (`\selling\Sale::acceptAccess()`)
	public static function getCustomerSelection(): array {
		return ['id', 'customer', 'offer' => ['name'], 'sale' => ['preparationStatus']];
	}

	/**
	 * L'abonnement d'un avoir, pour la commande de son client. Un avoir n'a pas de livraison : il porte son abonnement,
	 * qui ne se montre pas s'il n'est pas celui du client de l'avoir.
	 */
	public static function getForCustomerCreditNote(\selling\Sale $eSale): Pass {

		$ePass = self::getById($eSale['pass']['id'], self::getCustomerSelection());

		if($ePass->empty() or $ePass['customer']->is($eSale['customer']) === FALSE) {
			return new Pass();
		}

		return $ePass;

	}

	// La vente de la souscription, pour la fiche : son montant, et ce que sa zone de règlement lit pour dire ses
	// règlements et savoir s'ils se changent encore (`\payment\PaymentTransactionUi::getPaymentBox()`), sur la vente,
	// sa facture ou sa facture électronique.
	public static function fillPayment(Pass $e): void {

		\selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->get($e['sale']);

		$eInvoice = $e['sale']['invoice'];

		if($eInvoice->notEmpty() and $eInvoice['invoicing']->notEmpty()) {
			// Le chargeur connecte la base de la structure (`\invoicing\InvoicingLib::delegate()`)
			$eInvoice['structure'] = $e['structure'];
			$eInvoice['invoicing?']($eInvoice);
		}

	}

	/**
	 * Les livraisons de la fiche d'un abonnement et de sa commande côté client : toutes, annulées comprises et chacune
	 * avec son avoir (`PaymentLib::fillCreditNotes()`, sur les avoirs `$cSaleCredit` que l'appelant a lus), les prévues,
	 * les faites, la prochaine d'un nombre de livraisons, la dernière à faire et l'état de chaque jour du calendrier d'une
	 * offre à dates.
	 * Sans `$rankCanceled`, les annulées restent sans rang (`DeliveryLib::getByPass()`). `cDeliveryCanceledWithPass` porte
	 * les livraisons que la résiliation a annulées (`getCanceledWithPass()`).
	 */
	public static function fillDeliveries(Pass $e, \Collection $cSaleCredit, bool $rankCanceled = TRUE): void {

		$e->expects(['status', 'canceledAt', 'offer' => ['type'], 'sale']);

		$e['cDelivery'] = DeliveryLib::getByPass($e, canceled: TRUE, rankCanceled: $rankCanceled);

		PaymentLib::fillCreditNotes($e, $cSaleCredit, $e['cDelivery']);

		$e['cDeliveryCanceledWithPass'] = self::getCanceledWithPass($e);

		$e['cDeliveryPlanned'] = $e['cDelivery']->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::PLANNED);
		$e['cDeliveryDone'] = $e['cDelivery']->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE);

		// D'un nombre de livraisons, la prochaine est la première à faire : sans date, `getByPass()` les range par
		// position, et celle qu'on a remise à livrer revient avant les autres
		$e['eDeliveryNext'] = ($e['offer']->isCount() and $e['cDeliveryPlanned']->notEmpty()) ?
			$e['cDeliveryPlanned']->first() :
			new Delivery();

		// La dernière livraison à faire, où finit un abonnement résilié à une livraison à venir (`cancel()`)
		$e['eDeliveryLast'] = $e['cDeliveryPlanned']->notEmpty() ? $e['cDeliveryPlanned']->last() : new Delivery();

		$e['calendar'] = $e['offer']->isCount() ?
			[] :
			DeliveryLib::getCalendar($e['cDelivery']->find(fn(Delivery $eDelivery) => $eDelivery['status'] !== Delivery::CANCELED));

	}

	/**
	 * Les livraisons qu'a annulées la résiliation d'un abonnement `fillCreditNotes()` passé, à distinguer de celles
	 * annulées à l'unité avant elle, dès la résiliation, y compris quand l'abonnement court jusqu'à sa dernière livraison
	 * prise (`canceledAt`, `updateStatus()`). Les premières partagent l'avoir de la résiliation quand elle en a un. Sans
	 * avoir partagé, ce sont les annulées sans avoir qui suivent la dernière livraison faite ou à faire : la résiliation
	 * annule toutes les livraisons après la dernière prise, et une annulée à l'unité hors cagnotte a son propre avoir.
	 * Aucune donnée ne marque une livraison annulée par la résiliation, d'où deux limites sans avoir, réglé par la
	 * cagnotte : une livraison annulée à l'unité placée après la dernière prise rejoint celles de la résiliation, et
	 * d'un nombre de livraisons, une livraison remise à livrer avant une faite puis annulée par la résiliation garde sa
	 * rangée.
	 */
	public static function getCanceledWithPass(Pass $e): \Collection {

		$e->expects(['canceledAt', 'offer' => ['type'], 'cDelivery', 'creditNoteCanceled']);

		if($e['canceledAt'] === NULL) {
			return new \Collection();
		}

		if($e['creditNoteCanceled']->notEmpty()) {
			return $e['cDelivery']->find(fn(Delivery $eDelivery) => (
				$eDelivery['status'] === Delivery::CANCELED and
				$eDelivery['creditNote']->is($e['creditNoteCanceled'])
			));
		}

		// Une offre à dates se lit dans l'ordre de `cDelivery`, celui où `cancel()` compte la dernière prise, et une
		// livraison décalée y prend sa nouvelle place. D'un nombre de livraisons, cet ordre range les faites, seules
		// datées, avant toutes les autres, et une annulée à l'unité y suivrait toujours la dernière faite : l'ordre des
		// positions, celui où les livraisons se font à l'écran, la laisse à sa place
		$cDeliveryOrdered = $e['offer']->isCount() ?
			(clone $e['cDelivery'])->sort('position') :
			$e['cDelivery'];

		$cDeliveryCanceled = new \Collection();

		foreach($cDeliveryOrdered as $eDelivery) {

			if($eDelivery['status'] !== Delivery::CANCELED) {
				$cDeliveryCanceled = new \Collection();
			} else if($eDelivery['creditNote']->empty()) {
				$cDeliveryCanceled[$eDelivery['id']] = $eDelivery;
			}

		}

		return $cDeliveryCanceled;

	}

	public static function getProducts(Pass $e): \Collection {

		return PassProduct::model()
			->select(PassProduct::getSelection() + [
				// L'unité, pour le contenu écrit avec ses quantités (`DeliveryUi::getContent()`)
				'product' => \product\ProductElement::getSelection() + ['unit' => \product\Unit::getSelection()]
			])
			->wherePass($e)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Le taux auquel une vente porte chaque produit du contenu, par position dans `$cPassProduct` : le taux figé à la
	 * souscription, ou zéro quand la vente est sans TVA, comme `\selling\ItemLib::prepareVatRate()` l'écrit sur ses
	 * articles. Le taux figé est celui du produit, que la structure soit assujettie ou non (`buildProducts()`) : il ne se
	 * lit jamais seul pour dire ce qu'une pièce taxe.
	 *
	 * @return list<float>
	 */
	public static function getProductVatRates(bool $hasVat, \Collection $cPassProduct): array {
		return array_map(fn(float $vatRate) => $hasVat ? $vatRate : 0.0, array_values($cPassProduct->getColumn('vatRate')));
	}

	/**
	 * La part du prix de l'abonnement qui revient à chaque produit sur toutes ses livraisons, au prorata de la valeur
	 * du contenu figée à la souscription, au centime inférieur, le dernier produit prenant le reste : arrondies au plus
	 * près, les parts des premiers pourraient dépasser le prix et laisser au dernier une part négative. Les lignes de la souscription, une par
	 * taux, en sont la somme, et chaque vente de livraison en reçoit une part (`DeliveryLib::buildSale()`).
	 *
	 * Les avoirs se rejouent à partir de ces parts : leur arrondi se fige avec la règle de `getCreditNoteAmounts()`.
	 */
	public static function getTotals(Pass $e, \Collection $cPassProduct): array {

		$e->expects(['price']);

		$value = 0.0;

		foreach($cPassProduct as $ePassProduct) {
			$value += $ePassProduct['unitPrice'] * $ePassProduct['number'];
		}

		$totals = [];
		$rest = $e['price'];
		$last = $cPassProduct->count() - 1;

		foreach(array_values($cPassProduct->getArrayCopy()) as $position => $ePassProduct) {

			if($position === $last) {
				$total = $rest;
			} else if($value > 0.0) {
				$total = floor(round($e['price'] * $ePassProduct['unitPrice'] * $ePassProduct['number'] * 100 / $value, 6)) / 100;
			} else {
				$total = floor(round($e['price'] * 100 / $cPassProduct->count(), 6)) / 100;
			}

			$rest = round($rest - $total, 2);
			$totals[] = $total;

		}

		return $totals;

	}

	/**
	 * Ce que la facture d'acompte, son avoir et la finale d'une souscription désignent : chaque produit de l'abonnement,
	 * sa quantité sur toutes les livraisons, son prix unitaire et son montant hors taxes, et son taux (CGI, annexe II,
	 * art. 242 nonies A, I, 8°), puis les dates de livraison déterminées (10°). La vente de la souscription ne porte
	 * qu'une ligne par taux au nom de l'offre (`buildSale()`) : le détail se calcule ici, sans la changer, donc sans
	 * toucher aux écritures qu'elle produit.
	 *
	 * Le montant hors taxes d'un produit est celui de `getProductAmounts()`. Le prix unitaire garde 4 décimales, pour
	 * que quantité × prix retombe sur le montant. Un produit que la vente partage entre deux taux a une ligne par taux,
	 * qui se partagent sa quantité comme son prix. `rank` est le rang du produit dans l'abonnement, le même sur ses deux
	 * lignes.
	 *
	 * `$eSale` est la vente de la souscription, avec sa ventilation par taux (`vatByRate`), que le contenu rend aussi :
	 * c'est celle de la commande entière.
	 *
	 * Les avoirs se rejouent à partir de ces montants et de ces prix : leur arrondi se fige avec la règle de
	 * `getCreditNoteAmounts()`, sans quoi un avoir émis ne redonnerait plus ses lignes.
	 */
	public static function getInvoiceContent(\selling\Sale $eSale): array {

		$eSale->expects(['pass', 'vatByRate']);

		$ePass = Pass::model()
			->select([
				'id', 'price', 'deliveries',
				'offer' => ['name', 'type']
			])
			->whereId($eSale['pass'])
			->get();

		$cPassProduct = self::getProducts($ePass);
		$products = array_values($cPassProduct->getArrayCopy());

		$lines = [];

		foreach(self::getProductAmounts($ePass, $cPassProduct, $eSale['vatByRate']) as ['position' => $position, 'vatRate' => $vatRate, 'amount' => $amount, 'quantity' => $quantity]) {

			$ePassProduct = $products[$position];

			if($quantity === 0.0) {
				throw new \IntegrityException('Vat rate '.$vatRate.' carried by vatByRate has no quantity to invoice', ['sale' => $eSale['id'], 'amount' => $amount]);
			}

			$lines[] = [
				'name' => $ePassProduct['name'],
				'unit' => $ePassProduct['product']['unit'],
				'quantity' => $quantity,
				'unitPrice' => round($amount / $quantity, 4),
				'amount' => $amount,
				'vatRate' => $vatRate,
				'rank' => $position + 1,
			];

		}

		// Une offre à dates fixe toutes les siennes au contrat, un carnet date chaque livraison quand elle est faite
		$cDelivery = Delivery::model()
			->select(['date', 'status'])
			->wherePass($ePass)
			->whereDate('!=', NULL)
			->sort(['date' => SORT_ASC, 'position' => SORT_ASC])
			->getCollection();

		return [
			'eOffer' => $ePass['offer'],
			'deliveries' => $ePass['deliveries'],
			'dates' => $cDelivery->getColumn('date'),
			'datesDone' => $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE)->getColumn('date'),
			'datesCanceled' => $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::CANCELED)->getColumn('date'),
			'lines' => $lines,
			'amount' => round(array_sum(array_column($eSale['vatByRate'], 'amountExcludingVat')), 2),
			'vatByRate' => $eSale['vatByRate'],
		];

	}

	/**
	 * Le montant hors taxes de chaque produit de la souscription à chaque taux où sa vente le porte, dans l'ordre des
	 * produits puis des taux : celui de la facture finale (`getInvoiceContent()`), dont chaque avoir rend une part
	 * (`getCreditNoteContent()`). C'est la part du hors taxes de ce taux dans `$vatByRate`, la ventilation de la vente de
	 * la souscription, au prorata du prix que le produit y prend (`getProductParts()`), au centime inférieur, le dernier
	 * produit du taux prenant le reste : la somme des produits d'un taux retombe au centime sur le hors taxes de ce taux,
	 * celui que la facture taxe (BOI-TVA-DECLA-30-20-20-10, § 220), et arrondies au plus près, les parts des premiers
	 * pourraient dépasser ce hors taxes et laisser au dernier, un produit sans prix par exemple, un montant négatif.
	 *
	 * `quantity` est ce que la ligne prend de la quantité du produit sur toutes les livraisons (`getPartQuantities()`).
	 *
	 * @return list<array{position: int, vatRate: float, amount: float, quantity: float}>
	 */
	public static function getProductAmounts(Pass $e, \Collection $cPassProduct, array $vatByRate): array {

		$amountsByRate = [];

		foreach($vatByRate as ['vatRate' => $vatRate, 'amountExcludingVat' => $amountExcludingVat]) {
			$amountsByRate[(string)(float)$vatRate] = $amountExcludingVat;
		}

		$parts = self::getProductParts($e, $cPassProduct, $vatByRate);

		$positionsByRate = [];

		foreach($parts as $position => $partsProduct) {
			foreach($partsProduct as $rate => $part) {
				$positionsByRate[$rate][] = $position;
			}
		}

		$amounts = [];

		foreach($positionsByRate as $rate => $positions) {

			$partRate = array_sum(array_map(fn(int $position) => $parts[$position][$rate], $positions));
			$rest = $amountsByRate[$rate];
			$last = end($positions);

			foreach($positions as $position) {

				if($position === $last) {
					$amount = $rest;
				} else if($partRate !== 0) {
					$amount = floor(round($parts[$position][$rate] * $amountsByRate[$rate] * 100 / $partRate, 6)) / 100;
				} else {
					$amount = 0.0;
				}

				$rest = round($rest - $amount, 2);
				$amounts[$position][$rate] = $amount;

			}

		}

		$lines = [];

		foreach(self::getPartQuantities($e, $cPassProduct, $parts) as $position => $quantities) {
			foreach($quantities as $rate => $quantity) {

				$lines[] = [
					'position' => $position,
					'vatRate' => (float)$rate,
					'amount' => $amounts[$position][$rate],
					'quantity' => $quantity,
				];

			}
		}

		return $lines;

	}

	/**
	 * Ce que la vente de la souscription porte du prix de chaque produit à chaque taux, en centimes, par position dans
	 * `$cPassProduct` puis par taux, le plus bas d'abord. Un produit a un seul taux, celui qu'il a figé ou zéro sous une
	 * vente sans TVA, sauf quand la vente facture une partie de ses livraisons avec la TVA et l'autre sans : ce que la
	 * ventilation `$vatByRate` ne porte pas à son taux est alors à zéro, et les produits d'un même taux se partagent cet
	 * écart au prorata de leur part du prix (`getTotals()`), par différence des cumuls au centime inférieur.
	 *
	 * Une vente sans ligne à zéro ne partage rien, même quand sa ventilation s'écarte du prix de l'abonnement.
	 *
	 * L'écart se lit sur les montants, seule trace du partage : aucune colonne ne dit quelles livraisons sont sans TVA. Un
	 * centime d'arrondi y ressemble donc à une livraison, et un produit d'un autre taux paraitrait en partie sans TVA. Une
	 * part trop petite pour avoir une quantité n'est pas une livraison : le produit reste entier à son autre taux, et le
	 * montant du taux, que `getProductAmounts()` répartit en entier, va aux produits qui le portent vraiment. Sans aucun
	 * autre produit à ce taux, la part reste, et `getInvoiceContent()` refuse la facture au lieu de perdre son montant.
	 *
	 * @return list<non-empty-array<string, int>>
	 */
	private static function getProductParts(Pass $e, \Collection $cPassProduct, array $vatByRate): array {

		$getCents = fn(float $amount): int => (int)round($amount * 100);

		$totals = array_map($getCents, self::getTotals($e, $cPassProduct));
		$amountsByRate = [];

		foreach($vatByRate as ['vatRate' => $vatRate, 'amount' => $amount]) {
			$amountsByRate[(string)(float)$vatRate] = $getCents($amount);
		}

		$positionsByRate = [];

		foreach(array_values($cPassProduct->getArrayCopy()) as $position => $ePassProduct) {
			$positionsByRate[(string)(float)$ePassProduct['vatRate']][] = $position;
		}

		$parts = [];

		foreach($positionsByRate as $rate => $positions) {

			$isCharged = array_key_exists($rate, $amountsByRate);
			$totalRate = array_sum(array_map(fn(int $position) => $totals[$position], $positions));
			$exempt = array_key_exists('0', $amountsByRate) ? max(0, $totalRate - ($isCharged ? $amountsByRate[$rate] : 0)) : 0;

			$cumulated = 0;

			foreach($positions as $position) {

				$exemptBefore = ($totalRate === 0) ? 0 : intdiv($cumulated * $exempt, $totalRate);
				$cumulated += $totals[$position];
				$exemptProduct = ($totalRate === 0) ? 0 : intdiv($cumulated * $exempt, $totalRate) - $exemptBefore;

				if($isCharged === FALSE) {
					$parts[$position] = ['0' => $totals[$position]];
				} else if($exemptProduct === 0 or (float)$rate === 0.0) {
					$parts[$position] = [$rate => $totals[$position]];
				} else if($exemptProduct === $totals[$position]) {
					$parts[$position] = ['0' => $exemptProduct];
				} else {
					$parts[$position] = ['0' => $exemptProduct, $rate => $totals[$position] - $exemptProduct];
				}

			}

		}

		ksort($parts);

		$quantities = self::getPartQuantities($e, $cPassProduct, $parts);
		$ratesWithQuantity = [];

		foreach($quantities as $quantitiesProduct) {
			$ratesWithQuantity += array_filter($quantitiesProduct, fn(float $quantity) => $quantity > 0.0);
		}

		foreach($parts as $position => $partsProduct) {

			$partsKept = array_filter($partsProduct, fn(int|string $rate) => (
				$quantities[$position][$rate] > 0.0 or
				array_key_exists($rate, $ratesWithQuantity) === FALSE
			), ARRAY_FILTER_USE_KEY);

			if(count($partsKept) < count($partsProduct)) {
				$parts[$position] = [array_key_first($partsKept) => $totals[$position]];
			}

		}

		return $parts;

	}

	/**
	 * La quantité de chaque produit sur toutes ses livraisons, partagée entre ses taux comme son prix (`$parts`), par
	 * différence des cumuls arrondis : les quantités des deux lignes d'un produit refont la sienne.
	 *
	 * @param list<non-empty-array<string, int>> $parts
	 * @return list<non-empty-array<string, float>>
	 */
	private static function getPartQuantities(Pass $e, \Collection $cPassProduct, array $parts): array {

		$e->expects(['deliveries']);

		$quantities = [];

		foreach(array_values($cPassProduct->getArrayCopy()) as $position => $ePassProduct) {

			$quantityProduct = round($ePassProduct['number'] * $e['deliveries'], 2);
			$total = array_sum($parts[$position]);

			$cumulated = 0;
			$quantityBefore = 0.0;

			foreach($parts[$position] as $rate => $part) {

				$cumulated += $part;
				$quantityCumulated = ($total === 0) ? $quantityProduct : round($quantityProduct * ($cumulated / $total), 2);

				$quantities[$position][$rate] = round($quantityCumulated - $quantityBefore, 2);
				$quantityBefore = $quantityCumulated;

			}

		}

		return $quantities;

	}

	/**
	 * Les lignes du XML de la facture finale (BG-25) : une par produit et par livraison, dans l'ordre des produits du PDF
	 * puis des livraisons. Quantité, prix unitaire et taux sont ceux de `getInvoiceContent()`, dont la quantité et le
	 * montant se partagent entre les livraisons (`getDeliveryAmounts()`) : le XML et le PDF disent la même facture.
	 *
	 * `id` (BT-126) est `<article>-<rang du produit>-<position>`, unique dans la facture. L'article est celui de la vente
	 * au taux de la ligne, que la comptabilité relit pour son compte (`\invoicing\Line::getItemIdentifier()`). Un produit
	 * partagé entre deux taux a une ligne à chacun pour chaque livraison, dont la quantité garde 4 décimales, celles du
	 * XML : à deux, quantité × prix s'écarterait de son montant.
	 *
	 * `$issuedAt` est l'instant de l'émission, `NULL` pour une facture qui n'est pas émise (`Delivery::getInvoiceDate()`).
	 *
	 * @return list<array{id: string, eItem: \selling\Item, name: string, unit: \product\Unit, quantity: float, unitPrice: float, amount: float, vatRate: float, date: ?string, note: ?string}>
	 */
	public static function getInvoiceLines(\selling\Sale $eSale, ?string $issuedAt): array {

		$eSale->expects(['pass', 'cItem']);

		$content = self::getInvoiceContent($eSale);

		$cDelivery = Delivery::model()
			->select([
				'position', 'status', 'date', 'doneAt',
				'creditNote' => ['createdAt']
			])
			->wherePass($eSale['pass'])
			->sort(['position' => SORT_ASC])
			->getCollection();

		$dates = [];

		foreach($cDelivery as $eDelivery) {
			$eDelivery['pass'] = new Pass(['offer' => $content['eOffer']]);
			$dates[$eDelivery['position']] = $eDelivery->getInvoiceDate($issuedAt);
		}

		$items = [];

		foreach($eSale['cItem'] as $eItem) {
			$items[(string)(float)$eItem['vatRate']] = $eItem;
		}

		$lines = [];

		foreach($content['lines'] as $line) {

			$eItem = $items[(string)$line['vatRate']];

			foreach(self::getDeliveryAmounts($line['amount'], $content['deliveries']) as $position => $amount) {

				$lines[] = [
					'id' => $eItem['id'].'-'.$line['rank'].'-'.$position,
					'eItem' => $eItem,
					'quantity' => round($line['quantity'] / $content['deliveries'], 4),
					'amount' => $amount,
					'vatRate' => $eItem['vatRate'],
					'date' => $dates[$position],
					'note' => NULL,
				] + $line;

			}

		}

		return $lines;

	}

	/**
	 * Le montant hors taxes d'un produit de la facture finale, partagé entre les livraisons, par position. Chacune prend la
	 * différence entre le cumul arrondi jusqu'à elle et celui d'avant : la somme retombe sur `$amount`, et les centimes
	 * d'écart se répandent au fil des livraisons, au lieu de s'amasser sur la dernière comme dans l'échéancier
	 * (`DeliveryLib::getShares()`). Chaque part reste ainsi à un centime au plus de `$amount` divisé par le nombre de
	 * livraisons. Quantité × prix unitaire peut s'en écarter davantage : le prix, à quatre décimales, porte un arrondi que
	 * la quantité multiplie (0,02 € pour 750 unités par livraison). Le calcul se fait en centimes entiers.
	 *
	 * @return array<int, float>
	 */
	public static function getDeliveryAmounts(float $amount, int $deliveries): array {

		$cents = (int)round($amount * 100);

		$getCumulated = fn(int $position): int => intdiv(2 * $cents * $position + $deliveries, 2 * $deliveries);

		$amounts = [];

		for($position = 1; $position <= $deliveries; $position++) {
			$amounts[$position] = round(($getCumulated($position) - $getCumulated($position - 1)) / 100, 2);
		}

		return $amounts;

	}

	/**
	 * Ce que désigne l'avoir de livraisons annulées (`refund()`) : les produits qu'il retire, en quantités et en montants
	 * négatifs, sous la forme de `getInvoiceContent()`, et ces livraisons, `cDeliveryCanceled`, dans l'ordre de leurs
	 * dates. L'avoir est une facture, qui porte les mêmes mentions que celle qu'il corrige (CGI, art. 289, I, 5 ; repris au
	 * 1er janvier 2027 par CIBS, art. L216-25) ; sa vente n'a qu'une ligne par taux, au nom de l'offre. Un taux que l'avoir
	 * ne rend pas n'a pas de ligne.
	 *
	 * Le prix unitaire est celui de la facture finale tant que quantité × prix tombe à un centime au plus du montant du
	 * produit. Au-delà, la ligne ne se recalculerait plus, et le prix est celui que l'avoir rend (décidé le 2026-12-10).
	 *
	 * Les avoirs d'avant sont ceux de la même souscription, dans l'ordre de leurs ventes, que le verrou de l'abonnement
	 * fait se suivre : ni leur numéro ni leur date ne le donnent.
	 */
	public static function getCreditNoteContent(\selling\Sale $eSale): array {

		$eSale->expects(['id', 'pass', 'duplicateOf', 'vatByRate']);

		$eSaleSubscription = \selling\Sale::model()
			->select(['pass', 'vatByRate'])
			->whereId($eSale['duplicateOf'])
			->get();

		$cSaleCredit = \selling\SaleLib::whereCreditNote(\selling\Sale::model(), 'm')
			->select(['id', 'vatByRate'])
			->whereDuplicateOf($eSale['duplicateOf'])
			->wherePass($eSale['pass'])
			->whereId('<=', $eSale['id'])
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cDelivery = Delivery::model()
			->select(['id', 'position', 'date', 'dateInitial'])
			->wherePass($eSale['pass'])
			->whereCreditNote($eSale)
			->sort(['date' => SORT_ASC, 'position' => SORT_ASC])
			->getCollection();

		$content = self::getInvoiceContent($eSaleSubscription);
		$amounts = self::getCreditNoteProductAmounts($content['lines'], $eSaleSubscription['vatByRate'], $eSale['vatByRate'], $cSaleCredit);

		$lines = [];

		foreach($content['lines'] as $position => $line) {

			if(isset($amounts[$position]) === FALSE) {
				continue;
			}

			$amount = $amounts[$position];
			$quantity = round($line['quantity'] / $content['deliveries'] * $cDelivery->count(), 2);

			// Le rang du produit, repris de la finale, son hors taxes et sa quantité par livraison sur elle : le XML désigne ses
			// lignes, que le rang compte sans sauter le taux que l'avoir ne rend pas (`getCreditNoteLines()`)
			$lines[] = [
				'quantity' => -1 * $quantity,
				'unitPrice' => (round(abs($quantity * $line['unitPrice'] - $amount), 6) <= 0.01) ? $line['unitPrice'] : round($amount / $quantity, 4),
				'amount' => -1 * $amount,
				'amountFinal' => $line['amount'],
				'quantityDelivery' => round($line['quantity'] / $content['deliveries'], 2),
			] + $line;

		}

		return [
			'lines' => $lines,
			'amount' => round(array_sum(array_column($eSale['vatByRate'], 'amountExcludingVat')), 2),
			'vatByRate' => $eSale['vatByRate'],
			'cDeliveryCanceled' => $cDelivery,
		] + $content;

	}

	/**
	 * Les lignes du XML de l'avoir de livraisons annulées (BG-25) : une par produit qu'il retire et par livraison, celles de
	 * la finale qu'il corrige, au signe près (`getInvoiceLines()`), dans l'ordre des produits du PDF puis des positions.
	 * `id` (BT-126) est celui de la ligne de la finale, `<article de l'avoir au taux du produit>-<rang du produit sur la
	 * finale>-<position>` : l'avoir et la ligne qu'il retire se répondent, et la comptabilité relit le compte du produit
	 * par ce rang (`\invoicing\Line::getItemRank()`).
	 *
	 * Nom, prix unitaire et taux sont ceux du PDF de l'avoir (`getCreditNoteContent()`), la quantité celle de la finale par
	 * livraison, et le montant du produit se partage entre ses livraisons (`getCreditNoteDeliveryAmounts()`) : la somme
	 * des lignes d'un taux est la base de l'avoir à ce taux. Quantité et montant portent le signe de la vente, prix positif.
	 *
	 * Aucune date : l'avoir ne constate aucune livraison, et une période affirmerait qu'elle a eu lieu. La note de la ligne
	 * (BT-127) désigne la livraison annulée (avis du 2026-12-10, CGI, annexe II, art. 242 nonies A, I, 8°).
	 *
	 * @return list<array{id: string, eItem: \selling\Item, name: string, unit: \product\Unit, quantity: float, unitPrice: float, amount: float, vatRate: float, date: NULL, note: string}>
	 */
	public static function getCreditNoteLines(\selling\Sale $eSale): array {

		$eSale->expects(['cItem']);

		$content = self::getCreditNoteContent($eSale);

		$deliveries = [];

		foreach($content['cDeliveryCanceled'] as $eDelivery) {
			$deliveries[$eDelivery['position']] = $eDelivery;
		}

		ksort($deliveries);

		$items = [];

		foreach($eSale['cItem'] as $eItem) {
			$items[(string)(float)$eItem['vatRate']] = $eItem;
		}

		$lines = [];

		foreach($content['lines'] as $line) {

			$eItem = $items[(string)$line['vatRate']];
			$weights = array_intersect_key(self::getDeliveryAmounts($line['amountFinal'], $content['deliveries']), $deliveries);

			foreach(self::getCreditNoteDeliveryAmounts(-1 * $line['amount'], $weights) as $position => $amount) {

				$lines[] = [
					'id' => $eItem['id'].'-'.$line['rank'].'-'.$position,
					'eItem' => $eItem,
					'quantity' => -1 * $line['quantityDelivery'],
					'amount' => -1 * $amount,
					'vatRate' => $eItem['vatRate'],
					'date' => NULL,
					'note' => InvoiceUi::getDeliveryCanceledNote($deliveries[$position]),
				] + $line;

			}

		}

		return $lines;

	}

	/**
	 * Le hors taxes `$amount` qu'un avoir retire à un produit, partagé entre ses livraisons au prorata de `$weights`, ce
	 * que la finale porte du produit pour chacune (`getDeliveryAmounts()`), par position : chacune au centime inférieur,
	 * puis un centime de plus à celles dont le reste est le plus fort, à égalité la première position. Tous poids nuls,
	 * la dernière prend tout. La somme retombe sur `$amount`. Le calcul se fait en centimes entiers, sans division
	 * flottante (règle 4 de l'avoir, décidée le 2026-12-10).
	 *
	 * @param non-empty-array<int, float> $weights
	 * @return array<int, float>
	 */
	public static function getCreditNoteDeliveryAmounts(float $amount, array $weights): array {

		ksort($weights);

		$cents = (int)round($amount * 100);
		$weights = array_map(fn(float $weight): int => (int)round($weight * 100), $weights);
		$total = array_sum($weights);

		if($total === 0) {

			$shares = array_map(fn(int $weight) => 0, $weights);
			$shares[array_key_last($shares)] = $cents;

		} else {

			$shares = array_map(fn(int $weight) => intdiv($cents * $weight, $total), $weights);
			$remainders = array_map(fn(int $weight) => ($cents * $weight) % $total, $weights);

			// Le tri est stable : à égalité, la première position passe avant
			arsort($remainders);

			foreach(array_slice(array_keys($remainders), 0, $cents - array_sum($shares)) as $position) {
				$shares[$position]++;
			}

		}

		return array_map(fn(int $share) => round($share / 100, 2), $shares);

	}

	/**
	 * Le hors taxes que l'avoir de ventilation `$vatByRate` retire à chaque produit de la souscription, sous les clés de
	 * `$lines`, pour chacun de ses taux (`getCreditNoteAmounts()`). `$lines` porte le hors taxes (`amount`) et le taux
	 * (`vatRate`) de chaque ligne de la facture finale, `$vatByRateSubscription` la ventilation de la souscription, et
	 * `$cSaleCredit` ses avoirs jusqu'à celui-ci compris, du plus ancien au plus récent, avec la leur. Le contenu de
	 * l'avoir (`getCreditNoteContent()`) et ses comptes (`getAccountProducts()`) en partent tous deux.
	 *
	 * @param array<int, array{amount: float, vatRate: float}> $lines
	 * @return array<int, float>
	 */
	public static function getCreditNoteProductAmounts(array $lines, array $vatByRateSubscription, array $vatByRate, \Collection $cSaleCredit): array {

		$getRate = fn(array $vatByRates, float $vatRate): ?array => array_find($vatByRates, fn(array $vatByRate) => (float)$vatByRate['vatRate'] === $vatRate);

		$amounts = [];

		foreach($vatByRate as $vatByRateCurrent) {

			$vatRate = (float)$vatByRateCurrent['vatRate'];
			$creditNotes = [];

			foreach($cSaleCredit as $eSaleCredit) {

				$vatByRateCredit = $getRate($eSaleCredit['vatByRate'], $vatRate);

				if($vatByRateCredit !== NULL) {
					$creditNotes[] = [
						'amountExcludingVat' => -1 * $vatByRateCredit['amountExcludingVat'],
						'amount' => -1 * $vatByRateCredit['amount'],
					];
				}

			}

			$amounts += self::getCreditNoteAmounts(
				array_map(fn(array $line) => $line['amount'], array_filter($lines, fn(array $line) => $line['vatRate'] === $vatRate)),
				$getRate($vatByRateSubscription, $vatRate)['amount'],
				$creditNotes
			);

		}

		return $amounts;

	}

	/**
	 * Les produits du contenu de l'abonnement que l'article d'une souscription ou de l'un de ses avoirs porte, ceux de
	 * son taux, par position dans le contenu, celle que le rang de BT-126 compte à partir de un (`getInvoiceLines()`).
	 * Chacun vient avec le hors taxes que la pièce lui donne : celui de la facture finale pour la souscription
	 * (`getProductAmounts()`), celui que l'avoir retire pour un avoir (`getCreditNoteProductAmounts()`), la même règle
	 * que les lignes de la pièce. Rien pour l'article d'une autre vente de l'abonnement.
	 *
	 * La vente se lit parmi celles de la structure, que `getSaleForAccount()` lit en une fois pour tous les articles.
	 *
	 * @return array<int, array{0: \product\Product, 1: float}>
	 */
	public static function getAccountProducts(\selling\Item $eItem): array {

		$eItem->expects(['sale', 'vatRate']);

		$eSale = self::getSaleForAccount($eItem['sale']);

		$ePass = $eSale['pass'];

		if($ePass->empty()) {
			return [];
		}

		$cPassProduct = $ePass['cPassProduct'];

		if($eSale->is($ePass['sale'])) {

			$lines = self::getProductAmounts($ePass, $cPassProduct, $eSale['vatByRate']);
			$amounts = array_column($lines, 'amount');

		} else if(
			$eSale['duplicateOf']->notEmpty() and
			$eSale['duplicateOf']['cSaleCredit']->offsetExists($eSale['id'])
		) {

			$vatByRateSubscription = $eSale['duplicateOf']['vatByRate'];

			$lines = self::getProductAmounts($ePass, $cPassProduct, $vatByRateSubscription);

			// Les avoirs d'avant sont ceux de la même souscription et du même abonnement, comme ceux que lit `getCreditNoteContent()`
			$cSaleCredit = $eSale['duplicateOf']['cSaleCredit']->find(fn(\selling\Sale $eSaleCredit) => (
				$eSaleCredit['pass']->is($ePass) and
				$eSaleCredit['id'] <= $eSale['id']
			));

			$amounts = self::getCreditNoteProductAmounts($lines, $vatByRateSubscription, $eSale['vatByRate'], $cSaleCredit);

		} else {
			return [];
		}

		$vatRate = (float)$eItem['vatRate'];
		$productsFrozen = array_values($cPassProduct->getArrayCopy());
		$products = [];

		foreach($lines as $key => $line) {

			if(
				$line['vatRate'] === $vatRate and
				array_key_exists($key, $amounts)
			) {
				$products[$line['position']] = [$productsFrozen[$line['position']]['product'], $amounts[$key]];
			}

		}

		return $products;

	}

	/**
	 * Oublie les ventes d'abonnement lues pour leurs comptes, ce que fait l'écriture d'un compte de produit
	 * (`\product\ProductLib::update()`), qu'une réponse peut relire aussitôt.
	 */
	public static function clearCache(): void {
		self::$cSaleForAccountByStructure = [];
	}

	/**
	 * La vente d'abonnement `$eSale` avec ce que `getAccountProducts()` en lit, parmi celles de la structure connectée
	 * que la première demande lit toutes, en cinq requêtes : un export, une liste ou les débits d'une cagnotte en
	 * demandent une par article, et le nombre de requêtes ne suit pas celui des pièces. Une vente que cette lecture
	 * n'a pas vue, née après elle, se lit seule. Un avoir ne compte que les avoirs qui le précèdent : celui qui naît
	 * après une lecture ne change rien à ce qu'elle rend.
	 */
	private static function getSaleForAccount(\selling\Sale $eSale): \selling\Sale {

		$eStructure = \structure\Structure::getConnected();

		self::$cSaleForAccountByStructure[$eStructure['id']] ??= self::getSalesForAccount($eStructure);

		$cSale = self::$cSaleForAccountByStructure[$eStructure['id']];

		if($cSale->offsetExists($eSale['id']) === FALSE) {

			$cSale[$eSale['id']] = \selling\Sale::model()
				->select(self::selectSaleForAccount())
				->whereId($eSale)
				->get();

		}

		return $cSale[$eSale['id']];

	}

	/**
	 * Les ventes d'abonnement de la structure, les souscriptions et leurs avoirs, désignées par ses abonnements : aucun
	 * index de `sellingSale` ne porte `pass`, et la structure seule y parcourt toutes ses ventes. Les identifiants
	 * donnés en liste laissent l'optimiseur unir la clé primaire et l'index de `duplicateOf`.
	 */
	private static function getSalesForAccount(\structure\Structure $eStructure): \Collection {

		$saleIds = Pass::model()
			->whereStructure($eStructure)
			->getColumn('sale')
			->getIds();

		if($saleIds === []) {
			return new \Collection();
		}

		return \selling\Sale::model()
			->select(self::selectSaleForAccount())
			->whereStructure($eStructure)
			->where('m1.pass IS NOT NULL')
			->or(
				fn() => $this->whereId('IN', $saleIds),
				fn() => $this->whereDuplicateOf('IN', $saleIds)
			)
			->getCollection(index: 'id');

	}

	/**
	 * La vente d'un article, son abonnement, son contenu figé avec le compte de chaque produit, et la souscription
	 * qu'un avoir duplique avec ses avoirs, lus par elle, que l'index de `duplicateOf` sert. Fabriquée à chaque appel : les modèles
	 * délégués ne servent qu'à une requête.
	 */
	private static function selectSaleForAccount(): array {

		return [
			'id', 'vatByRate',
			'duplicateOf' => [
				'vatByRate',
				'cSaleCredit' => \selling\SaleLib::whereCreditNote(new \selling\SaleModel(), 'm')
					->select(['id', 'pass', 'vatByRate'])
					->sort(['id' => SORT_ASC])
					->delegateCollection('duplicateOf', 'id'),
			],
			'pass' => [
				'price', 'deliveries', 'sale',
				'cPassProduct' => new PassProductModel()
					->select([
						'id', 'number', 'unitPrice', 'vatRate',
						'product' => ['profile', 'proAccountNumber', 'privateAccountNumber', 'variantOf' => ['proAccountNumber', 'privateAccountNumber']],
					])
					->sort(['id' => SORT_ASC])
					->delegateCollection('pass', 'id'),
			],
		];

	}

	/**
	 * Le hors taxes que le dernier des avoirs `$creditNotes` retire à chaque produit d'un taux, sous les clés de `$amounts`,
	 * ce que la facture finale en porte. Seule lecture de ce partage, en centimes entiers :
	 * 1. chaque produit reçoit sa part de l'avoir, au prorata de la finale, au centime inférieur. Les centimes restants
	 *    vont, un par produit, à ceux dont la part ne tombait pas juste et à qui il manque le plus au cumul des avoirs ;
	 * 2. l'avoir qui solde le taux donne à chacun ce qui lui manque au cumul, au centime inférieur et jamais moins que
	 *    zéro, puis les centimes restants à qui il manque le plus. Si ces montants dépassent l'avoir, la règle 1 s'applique ;
	 * 3. l'avoir qui solde est celui où le montant des avoirs, lui compris, atteint celui de la souscription,
	 *    `$amountSubscription`, sous les taxes de la vente, toutes taxes comprises pour un particulier, hors taxes pour un
	 *    professionnel. Ni l'état des livraisons ni celui de l'abonnement, qui changent, ne se lisent.
	 * À égalité, le premier produit passe avant.
	 *
	 * Les avoirs d'un contrat annulé en entier rendent le hors taxes de la finale (`getCreditNoteVat()`) : chaque produit
	 * revient à sa part de la finale. Un avoir émis avant cette règle a pu porter une base arrondie sur la sienne seule,
	 * et la somme différer de quelques centimes : chaque produit revient alors à sa part du hors taxes que les avoirs portent.
	 *
	 * Rien n'est enregistré, chaque avoir se rejoue depuis le premier : la règle ne change plus une fois un avoir émis, qui
	 * ne redonnerait plus ses montants (décidé le 2026-12-10).
	 *
	 * @param array<int, float> $amounts
	 * @param non-empty-list<array{amountExcludingVat: float, amount: float}> $creditNotes Du plus ancien à celui qu'on
	 * veut, en positif
	 * @return array<int, float>
	 */
	public static function getCreditNoteAmounts(array $amounts, float $amountSubscription, array $creditNotes): array {

		$getCents = fn(float $amount): int => (int)round($amount * 100);

		$amounts = array_map($getCents, $amounts);
		$total = array_sum($amounts);

		// Ce que les avoirs déjà rejoués ont retiré
		$removed = array_map(fn(int $amount) => 0, $amounts);
		$removedAmount = 0;

		foreach($creditNotes as $creditNote) {

			$base = $getCents($creditNote['amountExcludingVat']);
			$cumulated = array_sum($removed) + $base;
			$removedAmount += $getCents($creditNote['amount']);

			$shares = array_map(fn(int $amount) => intdiv($amount * $base, $total), $amounts);
			$candidates = array_filter($amounts, fn(int $amount) => ($amount * $base) % $total !== 0);

			if($removedAmount === $getCents($amountSubscription)) {

				$missing = [];

				foreach($amounts as $key => $amount) {
					$missing[$key] = max(0, intdiv($amount * $cumulated, $total) - $removed[$key]);
				}

				if(array_sum($missing) <= $base) {
					$shares = $missing;
					$candidates = $amounts;
				}

			}

			// Ce qui manque encore à chacun au cumul, multiplié par `$total` pour rester entier
			$gaps = [];

			foreach($candidates as $key => $amount) {
				$gaps[$key] = $amount * $cumulated - ($removed[$key] + $shares[$key]) * $total;
			}

			// Le tri est stable : à égalité, le premier produit passe avant
			arsort($gaps);

			foreach(array_slice(array_keys($gaps), 0, $base - array_sum($shares)) as $key) {
				$shares[$key]++;
			}

			foreach($shares as $key => $share) {
				$removed[$key] += $share;
			}

		}

		return array_map(fn(int $share) => round($share / 100, 2), $shares);

	}

	/**
	 * Le contenu de l'offre figé à la souscription, au prix particulier et au taux d'aujourd'hui : un changement de
	 * prix au catalogue ne touche pas un abonnement déjà souscrit. Le taux est celui du produit, même chez une structure
	 * non assujettie : l'absence de TVA se lit sur chaque vente (`getProductVatRates()`), et un zéro figé ici ne se
	 * distinguerait plus d'un produit à taux nul le jour où la structure devient assujettie.
	 *
	 * Un produit du contenu sorti du catalogue reste dans l'offre jusqu'à ce que le producteur le décoche, sans prix
	 * particulier peut-être : il est figé à zéro et ne compte pas dans la valeur du contenu qui répartit le prix
	 * (`getTotals()`), comme le panneau « Modifier l'offre ».
	 */
	public static function buildProducts(Pass $e): \Collection {

		$e->expects(['structure', 'offer' => ['cOfferProduct']]);

		$hasVat = $e['structure']->hasVat();
		$vatRates = \product\ProductSetting::getVatRates($e['structure']);

		$cPassProduct = new \Collection();

		foreach($e['offer']['cOfferProduct'] as $eOfferProduct) {

			$eProduct = $eOfferProduct['product'];

			// `getVatRate()` rend zéro à une structure non assujettie, et refuse à une assujettie un code absent de sa zone
			$vatRate = $hasVat ? \product\ProductSetting::getVatRate($e['structure'], $eProduct['vat']) : ($vatRates[$eProduct['vat']] ?? NULL);

			$cPassProduct[] = new PassProduct([
				'structure' => $e['structure'],
				'product' => $eProduct,
				'name' => $eProduct->getName(withPrincipal: TRUE),
				'number' => $eOfferProduct['number'],
				'unitPrice' => ($eProduct['privatePrice'] === NULL) ? 0.0 : $eProduct['privatePrice'],
				'vatRate' => $vatRate ?? 0.0,
			]);

		}

		return $cPassProduct;

	}

	// Les parts `$totals` des produits (`getTotals()`), réunies par taux (`getProductVatRates()`)
	private static function getTotalsByRate(bool $hasVat, \Collection $cPassProduct, array $totals): array {

		$rates = [];

		foreach(self::getProductVatRates($hasVat, $cPassProduct) as $position => $vatRate) {
			$key = (string)$vatRate;
			$rates[$key] = round(($rates[$key] ?? 0.0) + $totals[$position], 2);
		}

		return $rates;

	}

	/**
	 * La vente de la souscription, livrée du jour : une ligne par taux sur le produit de l'offre, la somme des parts
	 * des produits de ce taux (`getTotalsByRate()`), et une seule à zéro sous une vente sans TVA (`getProductVatRates()`).
	 * `$input` l'emporte sur la livraison du jour.
	 */
	private static function buildSale(Pass $e, \Collection $cPassProduct, array $input = []): \selling\Sale {

		$eStructure = $e['structure'];
		$eProduct = \product\ProductLib::getById($e['offer']['product']['id'], \product\Product::getSelection());

		$eSale = new \selling\Sale([
			'structure' => $eStructure,
			'customer' => $e['customer'],
			'profile' => \selling\Sale::SALE,
			'eOffer' => $e['offer'],
		]);

		$fw = new \FailWatch();

		$eSale->build(\selling\SaleLib::getPropertiesCreate()($eSale), $input + [
			'customer' => $e['customer']['id'],
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => \selling\Sale::DELIVERED,
		], new \PropertyList('create'));

		$fw->validate();

		// Le prix de l'abonnement est celui de l'offre : la remise du client ne s'y applique pas
		$eSale['discountPercent'] = 0;

		$eSale['cItemCreate'] = new \Collection();

		foreach(self::getTotalsByRate($eSale['hasVat'], $cPassProduct, $e['totals']) as $rate => $amount) {

			$eSale['cItemCreate'][] = new \selling\Item([
				'sale' => $eSale,
				'structure' => $eStructure,
				'name' => $eProduct['name'],
				'product' => $eProduct,
				'unitPrice' => $amount,
				'unitPriceInitial' => NULL,
				'number' => 1,
				'vatRate' => (float)$rate,
				'organic' => \selling\Item::NO,
				'qualities' => new \Set(),
				'locked' => \selling\Item::PRICE,
				'packaging' => NULL,
				'discountable' => FALSE,
			]);

		}

		return $eSale;

	}

	/**
	 * Le moyen et la date d'un règlement noté à la souscription, facultatifs : sans moyen, la vente reste à régler. La
	 * date est libre jusqu'à aujourd'hui, aucune facture ne la prend.
	 */
	public static function buildPayment(Pass $e, array $input): void {

		$e->expects(['structure', 'offer' => ['paymentMode']]);

		// Réglé par la cagnotte, l'abonnement n'a ni échéance ni règlement à la souscription : chaque livraison faite
		// débite sa part (`debitWallet()`), et un envoi qui en porte n'y change rien
		if($e['offer']->isWallet()) {
			$e['payments'] = 1;
			$e['method'] = new \payment\Method();
			$e['paidAt'] = NULL;
			return;
		}

		// Le nombre d'échéances, borné par les livraisons dans `subscribe()`, qui les connaît
		$e['payments'] = (int)($input['payments'] ?? 1);

		$methodId = (int)($input['method'] ?? 0);

		if($methodId === 0) {
			$e['method'] = new \payment\Method();
			$e['paidAt'] = NULL;
			return;
		}

		// Les modes que le panneau propose, ceux d'un client sans cagnotte : la cagnotte ne règle pas un abonnement.
		$cMethod = \payment\MethodLib::getForManualPayment($e['structure'], new \selling\Customer());

		if($cMethod->offsetExists($methodId) === FALSE) {
			Pass::fail('method.check');
			return;
		}

		$e['method'] = $cMethod[$methodId];

		$paidAt = $input['paidAt'] ?? NULL;

		if(
			is_string($paidAt) === FALSE or
			\util\DateLib::isValid($paidAt) === FALSE or
			$paidAt > \Clock::date()
		) {
			Pass::fail('paidAt.check');
			return;
		}

		$e['paidAt'] = $paidAt;

	}

	/**
	 * Ce que la souscription écrit, tout construit avant la transaction : la vente livrée du jour, son règlement si un
	 * moyen est posté, l'abonnement, son contenu figé, ses livraisons et ses échéances. Le mode noté règle l'abonnement
	 * entier quand il se règle en une fois, et la première échéance (`createOnSale()`) en plusieurs fois. Réglée ou non, la
	 * souscription n'a pas de facture : le producteur la crée.
	 */
	public static function subscribe(Pass $e): void {

		$e->expects(['structure', 'offer' => ['product', 'cOfferProduct'], 'customer', 'startAt', 'price', 'method', 'paidAt', 'payments']);

		$dates = $e['offer']->isCount() ? [] : OfferLib::getDates($e['offer'], $e['startAt']);
		$e['deliveries'] = $e['offer']->isCount() ? $e['offer']['deliveries'] : count($dates);

		$cPassProduct = self::buildProducts($e);
		$e['totals'] = self::getTotals($e, $cPassProduct);

		$eSale = self::buildSale($e, $cPassProduct);

		Pass::model()->beginTransaction();

			// Un second envoi du même ajout relit l'offre verrouillée et trouve l'abonné du premier. Une date fermée entre la
			// construction et le verrou (`DeliveryLib::closeDate()`) est relue ici : le nombre de livraisons ne change
			// pas, leurs dates si.
			$eOfferLocked = Offer::model()
				->select(['closedDates', 'paymentMode'])
				->whereId($e['offer'])
				->getForUpdate();

			$e['offer']['closedDates'] = $eOfferLocked['closedDates'];

			$fw = new \FailWatch();

			// Le règlement a été construit sur le mode lu avant le verrou : un changement de mode passé entre-temps, que
			// seule une offre sans abonné accepte, ferait naître la souscription sur l'ancien
			if($eOfferLocked['paymentMode'] !== $e['offer']['paymentMode']) {
				Pass::fail('offer.paymentMode');
			}

			$refusal = self::getRunningRefusal($e['offer'], $e['customer'], $e->getFrom());

			if($refusal !== NULL) {
				Pass::fail('customer.'.$refusal);
			}

			if($e['offer']->isCount() === FALSE) {

				// Un décalage a pu porter une livraison du client après la première date choisie dans le panneau ouvert depuis
				// son abonnement (`from`)
				if(
					$e['offer']->isClosedDate($e['startAt']) or
					(
						$e->getFrom()->notEmpty() and
						$e['startAt'] <= self::getLastDateByCustomer($e['offer'], $e['customer'])
					)
				) {
					Pass::fail('startAt.offered');
				} else {
					$dates = OfferLib::getDates($e['offer'], $e['startAt']);
				}

			}

			if(
				$e['payments'] < 1 or
				$e['payments'] > PaymentLib::getMax($e['deliveries'], $e['price'])
			) {
				Pass::fail('payments.check');
			}

			// Rien n'est encore écrit : la transaction se referme sans défaire celle d'un appelant
			$fw->validate(onKo: fn() => Pass::model()->commit());

			// Chaque livraison faite débite la cagnotte du client (`debitWallet()`) : celle d'un client qui n'en a pas s'active
			// à zéro avec l'abonnement, pour qu'un crédit puisse la régler (`\payment\WalletLib::enable()`)
			if($eOfferLocked['paymentMode'] === Offer::WALLET) {

				$eCustomer = \selling\Customer::model()
					->select(['id', 'structure', 'wallet'])
					->whereId($e['customer'])
					->getForUpdate();

				if($eCustomer->acceptWallet() === FALSE) {
					\payment\WalletLib::enable($eCustomer, 0.0);
				}

			}

			\selling\SaleLib::create($eSale);

			// Le règlement entier est noté avant que la vente ne porte son abonnement (`updatePass()`) : les échéances, que la
			// garde des règlements d'une souscription lit (`PaymentLib::getPaidAmountAccepted()`), n'existent pas encore
			if(
				$e['method']->notEmpty() and
				$e['payments'] === 1
			) {

				\selling\Sale::model()
					->select(['paymentStatus'])
					->get($eSale);

				\payment\PaymentTransactionLib::updateNotPaidMethod($eSale, $e['method']);
				\payment\PaymentTransactionLib::updatePaid($eSale, [], $e['paidAt']);

			}

			$e['sale'] = $eSale;

			self::createOnSale($e, $eSale, $cPassProduct, $dates);

			// La vente porte déjà son abonnement et ses échéances : la garde de la souscription accepte la première
			if(
				$e['method']->notEmpty() and
				$e['payments'] > 1
			) {

				\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
					new \payment\Payment([
						'structure' => $e['structure'],
						'method' => $e['method'],
						'amountIncludingVat' => $e['cPayment']->first()['amount'],
						'status' => \payment\Payment::PAID,
						'paidAt' => $e['paidAt'],
					])
				]));

			}

		Pass::model()->commit();

	}

	/**
	 * L'abonnement d'une vente, ou un abonnement vide, lu sans verrou : le lien d'une vente à son abonnement ne change
	 * jamais. Un geste qui touche la vente le lit avant d'ouvrir sa transaction, pour que le verrou de l'abonnement
	 * (`lock()`) en soit la première lecture : sous REPEATABLE READ, la première lecture simple fixe l'instantané que
	 * liront toutes les suivantes.
	 */
	public static function getBySale(\selling\Sale $eSale): Pass {

		if($eSale->empty()) {
			return new Pass();
		}

		$eSaleRead = \selling\Sale::model()
			->select(['pass'])
			->whereId($eSale)
			->get();

		if($eSaleRead->empty()) {
			return new Pass();
		}

		return $eSaleRead['pass'];

	}

	/**
	 * Débite de la cagnotte du client la part des livraisons faites d'un abonnement réglé par elle, que la cagnotte n'a
	 * pas encore réglée : le prix des positions faites (`DeliveryLib::getCumulatedByPositions()`), lu comme la clôture
	 * le lit (`DeliveryLib::getSharesAt()`), moins le réglé de la souscription. Une livraison annulée sort du décompte
	 * sans décaler la part des suivantes. Appelé à chaque livraison faite (`DeliveryLib::done()`), une fois un crédit de la
	 * cagnotte validé (`PaymentObserverLib::walletCreated()`), et chaque matin (`PaymentLib::resumeWallet()`). Rend vrai
	 * quand une part est débitée.
	 *
	 * Le réglé et les livraisons faites se relisent en lectures verrouillantes, après la fiche puis l'abonnement : sous
	 * REPEATABLE READ, une lecture simple reverrait l'instantané d'avant une livraison validée, et la même part partirait
	 * deux fois. Les livraisons se verrouillent par leur identifiant, sans arrêter une souscription voisine
	 * (`DeliveryLib::getPositionsDoneForUpdate()`), et les règlements de même, sans arrêter le débit d'une vente voisine
	 * (`\payment\PaymentTransactionLib::getPaidForUpdate()`).
	 * Rien n'est débité quand la part est nulle, après un règlement noté à la main. Une livraison remise à
	 * livrer a rendu sa part (`DeliveryLib::undo()`), qu'elle redébite refaite. Un solde libre qui ne couvre pas toutes
	 * les parts dues en règle autant de parts entières qu'il peut, les plus anciennes : les autres restent dues, et le
	 * prochain crédit les rattrape.
	 * Le règlement est daté du jour réel, jamais de la livraison.
	 */
	public static function debitWallet(Pass $e): bool {

		$e->expects(['id', 'customer']);

		Pass::model()->beginTransaction();

			\selling\Customer::model()->lockForUpdate($e['customer']);

			$ePass = Pass::model()
				->select(['id', 'sale', 'customer', 'price', 'deliveries', 'status', 'offer' => ['paymentMode']])
				->whereId($e)
				->getForUpdate();

			if(
				$ePass->empty() or
				$ePass['offer']->isWallet() === FALSE
			) {
				Pass::model()->commit();
				return FALSE;
			}

			$positions = DeliveryLib::getPositionsDoneForUpdate($ePass);

			$paid = \payment\PaymentTransactionLib::getPaidForUpdate($ePass['sale']);

			$ePass['sale']['customer'] = $ePass['customer'];

			// Par parts entières, de toutes les parts dues à la plus ancienne : un solde qui ne les couvre pas toutes
			// règle celles qu'il couvre, et les autres attendent le prochain crédit
			$debited = FALSE;

			for($number = count($positions); $number > 0 and $debited === FALSE; $number--) {

				$part = round(DeliveryLib::getCumulatedByPositions($ePass, array_slice($positions, 0, $number)) - $paid, 2);

				if($part <= 0.0) {
					break;
				}

				$debited = \payment\WalletLib::debitSale($ePass['sale'], $part, TRUE);

			}

		Pass::model()->commit();

		return $debited;

	}

	/**
	 * Le débit des parts dues de chaque abonnement (`debitWallet()`), chacun dans sa transaction : ce que l'un lève se
	 * journalise, et les suivants gardent leur tour (`runIsolated()`). Sa part reste due, et la passe du matin la reprend
	 * (`PaymentLib::resumeWallet()`).
	 */
	public static function debitWalletCollection(\Collection $cPass): void {

		foreach($cPass as $ePass) {
			self::runIsolated('Wallet parts of pass #'.$ePass['id'], 'not settled', fn() => self::debitWallet($ePass));
		}

	}

	/**
	 * Ce que la cagnotte a réglé au-delà des parts des livraisons faites : la part d'une livraison qui n'est plus faite.
	 * « Remettre à livrer » la rend tout de suite (`DeliveryLib::undo()`), et il n'en reste que sur une livraison remise à
	 * livrer avant que ce geste la rende.
	 *
	 * @param list<int> $positionsDone
	 */
	public static function getWalletOverpaid(Pass $e, array $positionsDone, float $paid): float {
		return max(0.0, round($paid - DeliveryLib::getCumulatedByPositions($e, $positionsDone), 2));
	}

	/**
	 * Rend à la cagnotte ce qu'elle a réglé au-delà des livraisons faites d'un abonnement réglé par elle
	 * (`getWalletOverpaid()`) : à « Remettre à livrer » (`DeliveryLib::undo()`), qui rend la part de la livraison, que
	 * `DeliveryLib::done()` redébite quand elle est refaite ; et à l'annulation d'une livraison (`DeliveryLib::cancel()`)
	 * ou à la résiliation (`cancel()`), qui rendent la part d'une livraison remise à livrer avant que le geste la rende.
	 * Un règlement par la cagnotte est clos, il ne se supprime pas : le recrédit est un second règlement par la cagnotte,
	 * de l'opposé de l'excédent, comme pour une vente de distribution de l'AMAP (`\amap\SaleLib::refundWallet()`). Le
	 * réglé revient aux parts des livraisons faites, un palier que la souscription accepte (`PaymentLib::getStepsByPass()`).
	 *
	 * Sous le verrou de la fiche puis de l'abonnement, pris par l'appelant dans l'ordre du débit : les livraisons faites et
	 * le réglé se relisent en lectures verrouillantes, comme dans `debitWallet()`. La vente se tient avant ses règlements,
	 * l'ordre de `debitWallet()` et des annulations (`DeliveryLib::cancel()`, `cancel()`).
	 */
	public static function refundWallet(Pass $e): void {

		$e->expects(['sale', 'price', 'deliveries', 'offer' => ['paymentMode']]);

		if($e['offer']->isWallet() === FALSE) {
			return;
		}

		$positions = DeliveryLib::getPositionsDoneForUpdate($e);

		$paid = \payment\PaymentTransactionLib::getPaidForUpdate($e['sale']);

		$overpaid = self::getWalletOverpaid($e, $positions, $paid);

		if($overpaid === 0.0) {
			return;
		}

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($e['sale'])
			->getForUpdate();

		\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
			new \payment\Payment([
				'method' => \payment\MethodLib::getByFqn($eSale['structure'], \payment\MethodLib::WALLET),
				'amountIncludingVat' => -1 * $overpaid,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date()
			])
		]));

	}

	/**
	 * Réserve l'e-mail de cagnotte basse (`PaymentLib::emailWalletLowByStructure()`) : la date d'envoi ne s'écrit que si
	 * elle n'a pas bougé depuis la lecture de l'abonnement, et une seconde passe qui croise la première ne le renvoie pas.
	 */
	public static function reserveWalletEmail(Pass $e): bool {

		$e->expects(['id', 'walletEmailedAt']);

		$ePass = new Pass([
			'id' => $e['id'],
			'walletEmailedAt' => \Clock::datetime(),
		]);

		return (Pass::model()
			->select(['walletEmailedAt'])
			->whereWalletEmailedAt($e['walletEmailedAt'])
			->update($ePass) === 1);

	}

	/**
	 * Le verrou d'un abonnement, pris avant celui de ses factures et de ses ventes, dans l'ordre des gestes de
	 * l'abonnement (`cancel()`, `refundOverpaid()`, `DeliveryLib`).
	 */
	public static function lock(Pass $e): void {

		Pass::model()->lockForUpdate($e);

	}

	/**
	 * Le mode de règlement de l'abonnement, relu des règlements de sa vente comme celui d'une commande (décidé le
	 * 2026-12-24) : `paymentWay`, le virement, la carte en ligne ou `Offer::DIRECT`, est celui de la ligne encore à régler,
	 * sinon du dernier règlement reçu. Tout autre moyen, espèces ou chèque, se règle avec le producteur. Tant qu'il reste à
	 * régler, la carte enregistrée passe devant : elle prend les échéances, qu'un virement ferait payer deux fois. NULL quand
	 * le producteur a ajouté l'abonné lui-même : seul un virement attendu y dit un mode.
	 *
	 * `transferAwaited` dit si le client a encore à virer : l'abonnement au virement, ni soldé ni résilié, sauf quand des
	 * livraisons gardées le laissent en cours. Lui seul ouvre les coordonnées bancaires de la structure, dans
	 * `transferAccount`, NULL quand elle ne les a pas remplies.
	 */
	public static function fillPaymentWay(Pass $e): void {

		$e->expects(['structure', 'status', 'sale' => ['shop', 'paymentStatus', 'invoice']]);

		$eSale = $e['sale'];
		$cPayment = \payment\PaymentTransactionLib::getAll($eSale);

		$cPaymentRead = $cPayment->find(fn(\payment\Payment $ePayment) => $ePayment['status'] === \payment\Payment::NOT_PAID);

		if(
			$cPaymentRead->empty() and
			$eSale['shop']->notEmpty()
		) {
			// Un remboursement ne dit pas comment le client règle
			$cPaymentRead = $cPayment->find(fn(\payment\Payment $ePayment) => (
				$ePayment['status'] === \payment\Payment::PAID and
				$ePayment['amountIncludingVat'] > 0.0
			));
		}

		$eMethod = $cPaymentRead->empty() ? new \payment\Method() : $cPaymentRead->last()['method'];
		$fqn = $eMethod->empty() ? NULL : $eMethod['fqn'];

		$isOwed = (
			$e->isNeverPaid() === FALSE and
			in_array($eSale['paymentStatus'], [\selling\Sale::PAID, \selling\Sale::OVERPAID], TRUE) === FALSE
		);

		$isDebited = ($isOwed and $e->hasCard());

		if($fqn === \payment\MethodLib::TRANSFER and $isDebited === FALSE) {
			$e['paymentWay'] = \payment\MethodLib::TRANSFER;
		} else if($eSale['shop']->empty()) {
			$e['paymentWay'] = NULL;
		} else {
			$e['paymentWay'] = ($isDebited or $fqn === \payment\MethodLib::ONLINE_CARD) ? \payment\MethodLib::ONLINE_CARD : Offer::DIRECT;
		}

		$e['transferAwaited'] = (
			$e['paymentWay'] === \payment\MethodLib::TRANSFER and
			$isOwed and
			$e['status'] !== Pass::CANCELED
		);

		$e['transferAccount'] = $e['transferAwaited'] ? $e['structure']->conf(\selling\Configuration::class)['paymentMode'] : NULL;

	}

	/**
	 * Ce que la carte de l'abonnement lit pour s'enregistrer (`Pass::acceptCard()`) et pour se dire : `cardLink`, le lien de
	 * paiement actif de la vente ou de sa facture (`\payment\LinkLib::getActiveBySales()`) ; `cPaymentCard`, les
	 * échéances à venir et non réglées, que l'accord liste avec leur montant, aucune en une fois (`Pass::isPaidOnce()`), où
	 * la carte ne débite rien (`Payment::acceptCardDebit()`) ; `cPaymentHeld`, celles que la carte ne prendra pas, que le
	 * lien de paiement actif ne couvre pas et qui retiennent les suivantes ; `cPaymentUnconfirmed`,
	 * celles dont le débit reste sans réponse du prestataire ; `cardRequestable`, une échéance que la carte
	 * règlerait, celles que la carte ne prendra pas et le lien de paiement réglés, sans débit à confirmer que le client
	 * règlerait deux fois ; `cardSuspended`, le lien de paiement actif qui retient une échéance que la carte prendrait ;
	 * `cardProcessing`, un débit en cours ; `cardUnlinked`, la structure sans connexion qui débite une carte ;
	 * `cardChargesPending`, le nom du prestataire qui ne l'autorise pas à encaisser, que l'échéancier dit sous un débit non
	 * abouti, ou NULL ; `cardStoppedFailed`, la carte retirée après deux refus de suite ; sur chaque échéance,
	 * `cardRetained`, celle que la carte enregistrée prendrait, retenue derrière un débit à confirmer. Les échéances
	 * viennent de `PaymentLib::fill()`, posé ici sur l'abonnement.
	 */
	public static function fillCard(Pass $e): void {

		$e->expects(['structure', 'sale', 'price', 'payments', 'offer' => ['paymentMode'], 'cardExternalId', 'cardConsentAt', 'cardStoppedAt']);

		PaymentLib::fill($e);

		$e['cardLink'] = \payment\LinkLib::getActiveBySales($e['structure'], new \Collection([$e['sale']]))->first() ?? new \payment\Link();

		// Sans échéance, `PaymentLib::fill()` ne pose pas le réglé
		if($e['cPayment']->notEmpty()) {
			PaymentLib::fillCardDebits($e, $e['cPayment'], $e['cardLink'], $e['paymentPaid']);
		}

		// Le prochain débit : `getColumn()` saute les échéances sans jour de débit et garde l'ordre des autres
		$e['cardNextAt'] = $e['cPayment']->getColumn('cardDebitAt')[0] ?? NULL;
		$e['cardSuspended'] = $e['cPayment']->contains(fn(Payment $ePayment) => $ePayment['cardSuspended']);

		$consentDate = $e->getCardConsentDate();

		$e['cPaymentCard'] = $e->isPaidOnce() ? new \Collection() : $e['cPayment']->find(fn(Payment $ePayment) => (
			$ePayment['paid'] === FALSE and
			$ePayment['dueAt'] >= \Clock::date()
		));

		$e['cPaymentHeld'] = $e['cPayment']->find(fn(Payment $ePayment) => (
			$ePayment['paid'] === FALSE and
			$ePayment['cardDebitAt'] === NULL and
			$ePayment['cardLinked'] === FALSE and
			($ePayment['dueAt'] < $consentDate or $ePayment['emailedAt'] !== NULL or $ePayment['card'] !== NULL)
		));

		$e['cPaymentUnconfirmed'] = $e['cPayment']->find(fn(Payment $ePayment) => $ePayment->isCardUnconfirmed());

		$e['cardRequestable'] = (
			$e['cPaymentCard']->contains(fn(Payment $ePayment) => (
				$ePayment['card'] === NULL and
				$ePayment['emailedAt'] === NULL and
				$ePayment['cardLinked'] === FALSE
			)) and
			$e['cPaymentUnconfirmed']->empty()
		);

		// Le dernier débit refusé d'une échéance qui reste à régler, que la commande du client dit avec le lien de repli
		$cPaymentRefused = $e['cPayment']->find(fn(Payment $ePayment) => (
			$ePayment['paid'] === FALSE and
			$ePayment['card'] === Payment::FAILED
		));

		$e['cardRefused'] = $cPaymentRefused->empty() ? new Payment() : $cPaymentRefused->last();

		$e['cardProcessing'] = ($e['cPayment']->find(fn(Payment $ePayment) => $ePayment['card'] === Payment::PROCESSING)->notEmpty());
		$e['cardUnlinked'] = PassCardLib::isUnlinked($e['structure']);
		$e['cardChargesPending'] = PassCardLib::isChargesPending($e['structure']) ? PassCardLib::getProviderName() : NULL;

		// Les débits de la carte retirée, tentés depuis son accord, comme `PaymentLib::isCardFailedTwice()` les compte. Une
		// date vide vient d'un retrait qui l'effaçait encore : toutes les tentatives comptent alors
		$cPaymentTried = $e['cPayment']->find(fn(Payment $ePayment) => (
			$ePayment['card'] !== NULL and
			$e['cardStoppedAt'] !== NULL and
			$ePayment['cardAt'] <= $e['cardStoppedAt'] and
			($e['cardConsentAt'] === NULL or $ePayment['cardAt'] >= $e['cardConsentAt'])
		));

		// Les deux dernières tentatives avant le retrait
		$refusals = [];

		foreach($cPaymentTried as $ePayment) {
			$refusals[] = PaymentLib::isCardRefused($ePayment);
		}

		$e['cardStoppedFailed'] = (array_slice($refusals, -2) === [TRUE, TRUE]);

	}

	/**
	 * Enregistre la carte que le SetupIntent `$externalId` porte, que le prestataire a déjà relue
	 * (`PassCardLib::readSetup()`). L'accord se date de cet instant, et seules les échéances de ce jour ou après se
	 * débitent (`Payment::acceptCardDebit()`).
	 *
	 * Une carte déjà enregistrée se remplace en trois temps, pour qu'aucun débit ne parte sur une carte qu'on détache :
	 * sous le verrou, l'accord rejoué puis l'ancienne carte retirée (`stopCard()`), que le débit du matin écarte alors ;
	 * hors transaction, son retrait chez le prestataire (`forgetCard()`), qui vide son identifiant ; sous le verrou,
	 * l'accord rejoué et la nouvelle carte posée. Un retrait qui échoue laisse l'ancienne carte retirée et refuse la
	 * nouvelle : la passe de nuit reprend le retrait (`forgetCards()`).
	 */
	public static function saveCard(Pass $e, string $externalId): void {

		$replaced = self::lockCard($e, function(Pass $ePass) {

			if($ePass->hasCard() === FALSE) {
				return FALSE;
			}

			self::stopCard($ePass);
			return TRUE;

		});

		if($replaced === NULL) {
			return;
		}

		if(
			$replaced and
			self::forgetCard($e) === FALSE
		) {
			Pass::fail('card.stopping');
			return;
		}

		self::lockCard($e, function(Pass $ePass) use($externalId) {

			$ePass['cardExternalId'] = $externalId;
			$ePass['cardConsentAt'] = \Clock::datetime();
			$ePass['cardStoppedAt'] = NULL;

			self::update($ePass, ['cardExternalId', 'cardConsentAt', 'cardStoppedAt']);

			\selling\HistoryLib::createByElement($ePass['sale'], 'pass-card-saved');

			return TRUE;

		});

	}

	/**
	 * L'abonnement relu sous son verrou, `Pass::acceptCard()` rejoué, puis `$write`, dans une transaction. Rend ce que
	 * rend `$write`, ou NULL quand l'accord est refusé, posé par `fail()`.
	 */
	private static function lockCard(Pass $e, \Closure $write): ?bool {

		Pass::model()->beginTransaction();

		try {

			self::lock($e);

			$ePass = self::getById($e['id'], Pass::getSelection());

			self::fillCard($ePass);

			if($ePass->acceptCard() === FALSE) {
				Pass::model()->commit();
				Pass::fail('card.refused');
				return NULL;
			}

			$result = $write($ePass);

		}
		catch(\Throwable $exception) {
			Pass::model()->rollBack();
			throw $exception;
		}

		Pass::model()->commit();

		return $result;

	}

	/**
	 * Demande au client, par e-mail, d'enregistrer sa carte sur la page de la carte (`PassUi::urlCard()`), et
	 * l'historique de la vente le dit. Sous le verrou de l'abonnement, une demande par jour : deux clics n'envoient
	 * qu'un e-mail. Un refus ne suit aucune écriture, il valide la transaction au lieu de la défaire.
	 */
	public static function requestCard(Pass $e): void {

		$fw = new \FailWatch();

		self::lockCard($e, function(Pass $ePass) {

			if($ePass->acceptRequestCard() === FALSE) {
				Pass::fail('cardRequested.refused');
				return;
			}

			$emails = $ePass['customer']->getDocumentEmails(\selling\Pdf::INVOICE);

			if($emails === []) {
				\selling\Pdf::fail('noCustomerEmail');
				return;
			}

			if(self::isCardRequestedToday($ePass)) {
				Pass::fail('cardRequested.today');
				return;
			}

			\selling\HistoryLib::createByElement(\selling\SaleLib::getById($ePass['sale']['id']), 'pass-card-requested');

			PaymentLib::send($ePass, MailUi::getCardRequestMail($ePass), $emails);

		});

		$fw->validate();

	}

	// Une demande de carte par jour (`requestCard()`), que la fiche dit à la place du bouton
	public static function isCardRequestedToday(Pass $e): bool {

		$e->expects(['sale']);

		return \selling\History::model()
			->whereSale($e['sale'])
			->whereEvent(\selling\Event::model()->select('id')->whereFqn('pass-card-requested')->get())
			->whereDate('>=', \Clock::date().' 00:00:00')
			->exists();

	}

	/**
	 * Retire la carte de l'abonnement : plus aucune échéance ne se débite, un débit en cours libère sa part au lieu de
	 * la débiter (code monétaire et financier, art. L133-7), et l'historique de la vente le dit. Sous le verrou, dans la transaction de
	 * l'appelant s'il en a une (la résiliation) : rien ne part chez le prestataire ici, c'est `forgetCard()` qui le
	 * fait, après. Rend vrai quand une carte a été retirée. `$ifUnused` vrai, la carte qui sert encore reste
	 * (`isCardUsed()`), jugée sous le verrou que prend tout règlement de l'abonnement : un règlement retiré ou une livraison
	 * remise à livrer pendant la passe de nuit rouvre une échéance que la carte doit encore débiter.
	 */
	public static function stopCard(Pass $e, bool $ifUnused = FALSE): bool {

		Pass::model()->beginTransaction();

		try {

			self::lock($e);

			$ePass = Pass::model()
				->select(['id', 'structure', 'status', 'price', 'sale' => ['structure', 'invoice', 'priceIncludingVat'], 'cardExternalId', 'cardStoppedAt'])
				->whereId($e)
				->get();

			if(
				$ePass->hasCard() === FALSE or
				($ifUnused and self::isCardUsed($ePass))
			) {
				Pass::model()->commit();
				return FALSE;
			}

			$ePass['cardStoppedAt'] = \Clock::datetime();

			self::update($ePass, ['cardStoppedAt']);

			\selling\HistoryLib::createByElement($ePass['sale'], 'pass-card-removed');

		}
		catch(\Throwable $exception) {
			Pass::model()->rollBack();
			throw $exception;
		}

		Pass::model()->commit();

		return TRUE;

	}

	// La carte sert encore : l'abonnement n'est pas résilié et une de ses échéances reste à régler (`PaymentLib::fill()`)
	private static function isCardUsed(Pass $e): bool {

		if($e['status'] === Pass::CANCELED) {
			return FALSE;
		}

		PaymentLib::fill($e);

		return $e['cPayment']->contains(fn(Payment $ePayment) => $ePayment['paid'] === FALSE);

	}

	/**
	 * Retire chez le prestataire une carte retirée de l'abonnement (`stopCard()`), hors de toute transaction, puis en
	 * vide l'identifiant sous le verrou. La date de l'accord reste : elle dit quels débits sont ceux de cette carte
	 * (`fillCard()`). Tant qu'une échéance est en cours de débit, la carte reste : la reprise du débit en a besoin. Un
	 * retrait différé ou échoué garde l'identifiant, et la passe de nuit le reprend (`forgetCards()`). Rend vrai quand
	 * plus aucune carte n'attend son retrait.
	 */
	public static function forgetCard(Pass $e): bool {

		$ePass = Pass::model()
			->select(['id', 'structure', 'sale', 'cardExternalId', 'cardStoppedAt'])
			->whereId($e)
			->get();

		if($ePass->hasCardStopping() === FALSE) {
			return TRUE;
		}

		if(
			Payment::model()
				->wherePass($ePass)
				->whereCard(Payment::PROCESSING)
				->exists() or
			PassCardLib::getProvider() === NULL
		) {
			return FALSE;
		}

		try {
			$forgotten = PassCardLib::forget($ePass);
		}
		catch(\Throwable $exception) {
			trigger_error('Card of pass #'.$ePass['id'].' not forgotten: '.$exception->getMessage(), E_USER_WARNING);
			return FALSE;
		}

		if($forgotten === FALSE) {
			return FALSE;
		}

		Pass::model()->beginTransaction();

		try {

			self::lock($ePass);

			$ePassLocked = Pass::model()
				->select(['id', 'cardExternalId', 'cardStoppedAt'])
				->whereId($ePass)
				->get();

			// Une nouvelle carte posée entre-temps n'est pas celle qu'on vient de retirer
			if(
				$ePassLocked['cardExternalId'] === $ePass['cardExternalId'] and
				$ePassLocked['cardStoppedAt'] !== NULL
			) {

				$ePassLocked['cardExternalId'] = NULL;

				self::update($ePassLocked, ['cardExternalId']);

			}

		}
		catch(\Throwable $exception) {
			Pass::model()->rollBack();
			throw $exception;
		}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * La passe de nuit des cartes (`pass/cron/payment:cardCustomers`), sur les abonnements qui gardent une carte : la carte
	 * d'un abonnement résilié, ou qui n'a plus d'échéance à régler, est retirée (`stopCard()`), comme toute carte d'une
	 * structure fermée, qui ne débite plus rien, puis chaque carte retirée l'est chez le prestataire. Un abonnement qui
	 * échoue ne prive pas les suivants de leur tour.
	 */
	public static function forgetCards(): void {

		$cPass = Pass::model()
			->select(['id', 'structure' => ['status'], 'cardExternalId', 'cardStoppedAt'])
			->whereStructure('IN', PassSetting::$structures, if: PassSetting::$structures !== NULL)
			->whereCardExternalId('!=', NULL)
			->getCollection();

		foreach($cPass as $ePass) {

			try {

				if($ePass->hasCard()) {
					self::stopCard($ePass, ifUnused: $ePass['structure']->active());
				}

				self::forgetCard($ePass);

			}
			catch(\Throwable $exception) {
				trigger_error('Card of pass #'.$ePass['id'].' not swept: '.$exception->getMessage(), E_USER_WARNING);
			}

		}

	}

	/**
	 * Le tour d'une échéance, d'une vente ou d'un abonnement dans une passe (`PaymentLib::debitCards()`,
	 * `PaymentLib::resumeCards()`, `PaymentLib::resumeWallet()`), ou après un crédit de la cagnotte
	 * (`PaymentObserverLib::walletCreated()`). Son échec est signalé sans arrêter la passe, et la transaction qu'il laisse
	 * ouverte est défaite avant le suivant, comme `\queue\QueueLib::run()` le fait après chaque tâche : le débit suivant,
	 * que la carte paie, y écrirait son règlement, et rien ne la validerait. Un tour qui finit sans exception est vérifié
	 * aussi, `PaymentLib::fallBackCard()` pouvant garder l'échec pour elle.
	 *
	 * La transaction est défaite avant les avertissements, écrits en base, qui partiraient avec elle. Sous la transaction
	 * d'un appelant, rien n'est défait : la sienne partirait avec (`\structure\StructureLib::runInPass()`).
	 *
	 * @param string $subject ce que le tour traite, en tête de chaque avertissement
	 * @param string $failure ce que l'échec dit de lui
	 */
	public static function runIsolated(string $subject, string $failure, \Closure $closure): void {

		$isolated = (Pass::model()->inTransaction() === FALSE);

		$warnings = [];

		try {
			$closure();
		}
		catch(\Throwable $exception) {
			$warnings[] = $failure.': '.$exception->getMessage();
		}

		if($isolated and Pass::model()->inTransaction()) {

			// Une connexion perdue annule seule sa transaction, et la suite de la passe reste à faire
			try {
				\ModuleModel::rollBackEverything();
			}
			catch(\Throwable) {
			}

			$warnings[] = 'left a transaction open';

		}

		foreach($warnings as $warning) {
			trigger_error($subject.' '.$warning, E_USER_WARNING);
		}

	}

	/**
	 * `eInvoiceFinal`, la facture de l'abonnement avec ce qu'en lit sa relance (`\selling\InvoiceLib::fillPassLate()`), qui
	 * remplace celle des échéances. Vide sans facture.
	 */
	public static function fillInvoiceFinal(Pass $e): void {

		$e->expects(['sale' => ['invoice']]);

		$e['eInvoiceFinal'] = new \selling\Invoice();

		if($e['sale']['invoice']->notEmpty()) {
			$e['eInvoiceFinal'] = \selling\InvoiceLib::getById($e['sale']['invoice']);
			\selling\InvoiceLib::fillPassLate(new \Collection([$e['eInvoiceFinal']]));
		}

	}

	/**
	 * `ePaymentElement`, la pièce qui reçoit les règlements de l'abonnement, sa facture (`fillInvoiceFinal()`) ou sans elle sa
	 * vente, avec ses liens de paiement et ce que le TPE en dit. Puis les gestes de règlement que la fiche propose, jugés ici
	 * parce que les gardes d'une facture lisent la base :
	 * - `paymentUpdatable`, « Changer le règlement », sur une pièce qui en a un ou qui est marquée « Ne sera pas payé ».
	 *   Marqué sur sa vente puis facturé, l'abonnement n'a rien à changer sur sa facture, et « Noter le règlement » lève la
	 *   marque (décidé le 2026-12-26) ;
	 * - `neverPayable`, « Ne sera pas payé », que le panneau de « Noter le règlement » porte déjà quand l'abonnement se règle
	 *   en une fois ;
	 * - `linkCreatable`, « Créer un lien de paiement ».
	 *
	 * Le droit est celui de la pièce, que ses routes demandent, et non celui de l'abonnement. Un envoi qui attend la carte au
	 * TPE les ferme tous : leurs panneaux se refusent jusqu'à son issue. Un débit de la carte sans issue connue
	 * (`passCardAwaited`) aussi, et l'envoi au TPE avec eux (`\payment\TerminalUi::getReader()`).
	 */
	public static function fillPaymentElement(Pass $e): void {

		$e->expects(['structure', 'offer', 'sale', 'eInvoiceFinal', 'cPayment', 'settledPaid', 'settledDue']);

		PaymentLib::setPaymentMode(new \Collection([$e['sale']]), new \Collection([$e['id'] => $e]));

		$eElement = $e['eInvoiceFinal']->empty() ? $e['sale'] : $e['eInvoiceFinal'];

		// Un lien s'envoie et se supprime avec le droit d'écrire dans les ventes, celui d'une facture compris (`\payment\Link::canWrite()`)
		$eElement['cLink'] = new \payment\Link(['structure' => $e['structure']])->canWrite() ? \payment\LinkLib::getByElement($eElement) : new \Collection();

		\payment\TerminalLib::applyToElements(new \Collection([$eElement['id'] => $eElement]));

		// La garde du lien et du TPE, comme leurs routes la jugent
		$eElement['passCardAwaited'] = ($eElement->acceptPaymentOutsideDebit() === FALSE);

		$isOpen = (
			$eElement->canUpdatePayment() and
			$eElement['isReaderSent'] === FALSE and
			$eElement['passCardAwaited'] === FALSE
		);
		$isInvoice = ($eElement instanceof \selling\Invoice);

		$e['ePaymentElement'] = $eElement;

		$e['paymentUpdatable'] = (
			$isOpen and
			($eElement['cPayment']->notEmpty() or $eElement['paymentStatus'] === \selling\Sale::NEVER_PAID) and
			$eElement->acceptUpdatePayment() and
			($isInvoice ? $eElement->acceptDisplayPayment() : $eElement->acceptManualPayment())
		);

		// Marqué sur sa vente puis facturé, l'abonnement garde sa marque, que sa facture ne porte pas (`Pass::isNeverPaid()`)
		$e['neverPayable'] = (
			$isOpen and
			$e->getSettledRemaining() > 0.0 and
			$e->isPaidOnce() === FALSE and
			$e->isNeverPaid() === FALSE and
			$eElement->acceptNeverPaid() and
			($isInvoice or $eElement->acceptManualPayment())
		);

		$e['linkCreatable'] = (
			$isOpen and
			$e->getSettledRemaining() > 0.0 and
			$eElement->acceptDisplayPaymentLink()
		);

	}

	/**
	 * Ce qui ferme chaque vente d'abonnement de `$cSale` à la facture, indexé par elle, NULL quand rien ne la ferme, sous le
	 * nom de l'étape de `\selling\Invoice::sales` qui le dit :
	 * - `passWallet`, réglé par la cagnotte, l'abonnement n'a ni facture ni facture d'avoir ;
	 * - `passNotInvoiced`, un avoir attend la facture de l'abonnement, que la sienne corrige (CGI, art. 289, I, 5) ;
	 * - `passCard`, la carte du client est enregistrée et l'abonnement doit encore (`getPassesCardUsed()`) ;
	 * - `passCardProcessing`, un débit est déjà parti ;
	 * - `passCanceled`, toutes les livraisons sont annulées : rien à facturer, ni pour l'abonnement ni pour son avoir, sauf
	 *   un acompte déjà facturé que la facture reprend (décidé le 2026-12-25).
	 *
	 * Avec `$lock`, les abonnements se relisent sous leur verrou, pris avant celui de leurs ventes comme dans `cancel()` : la
	 * carte du client s'enregistre sous le même (`lockCard()`). Le nombre de requêtes ne dépend pas de celui des ventes, et
	 * une liste sans abonnement n'en fait aucune.
	 *
	 * @return array<int, ?string>
	 */
	public static function getInvoiceRefusals(\Collection $cSale, bool $lock = FALSE): array {

		$cSalePass = $cSale->find(fn(\selling\Sale $eSale) => $eSale->hasPass());

		if($cSalePass->empty()) {
			return [];
		}

		$mPass = Pass::model()
			->select([
				'id', 'structure', 'status', 'cardExternalId', 'cardStoppedAt',
				'offer' => ['paymentMode'],
				'sale' => ['invoice', 'priceIncludingVat'],
			])
			->whereId('IN', $cSalePass->getColumnCollection('pass'));

		if($lock) {
			$mPass->option('for-update');
		}

		$cPass = $mPass->getCollection(index: 'id');

		$passesCard = self::getPassesCardUsed($cPass);

		$passesProcessing = Payment::model()
			->select('pass')
			->wherePass('IN', $cPass)
			->whereCard(Payment::PROCESSING)
			->getCollection()
			->getColumnCollection('pass')
			->getIds();

		$passesDelivered = Delivery::model()
			->select('pass')
			->wherePass('IN', $cPass)
			->whereStatus('!=', Delivery::CANCELED)
			->group('pass')
			->getCollection()
			->getColumnCollection('pass')
			->getIds();

		$cSaleCanceled = $cPass
			->find(fn(Pass $ePass) => in_array($ePass['id'], $passesDelivered, TRUE) === FALSE)
			->getColumnCollection('sale');

		$salesCanceled = array_diff($cSaleCanceled->getIds(), self::getSalesDepositNotCredited($cSaleCanceled));

		$refusals = [];

		foreach($cSalePass as $eSale) {

			$ePass = $cPass[$eSale['pass']['id']];
			$isCreditNote = $eSale->isPassCreditNote();

			if($ePass['offer']->isWallet()) {
				$refusal = 'passWallet';
			} else if($isCreditNote and $ePass['sale']['invoice']->notEmpty()) {
				$refusal = NULL;
			} else if($isCreditNote === FALSE and in_array($ePass['id'], $passesCard, TRUE)) {
				$refusal = 'passCard';
			} else if($isCreditNote === FALSE and in_array($ePass['id'], $passesProcessing, TRUE)) {
				$refusal = 'passCardProcessing';
			} else if(in_array($ePass['sale']['id'], $salesCanceled, TRUE)) {
				$refusal = 'passCanceled';
			} else {
				$refusal = $isCreditNote ? 'passNotInvoiced' : NULL;
			}

			$refusals[$eSale['id']] = $refusal;

		}

		return $refusals;

	}

	// Le refus d'une seule vente (`getInvoiceRefusals()`)
	public static function getInvoiceRefusal(\selling\Sale $eSale, bool $lock = FALSE): ?string {

		return self::getInvoiceRefusals(new \Collection([$eSale['id'] => $eSale]), $lock)[$eSale['id']] ?? NULL;

	}

	/**
	 * Le refus de chaque vente d'un écran, sous `invoiceRefusal` : « Facture + » s'y tait
	 * (`\selling\Sale::acceptGenerateInvoice()`), et la fiche de l'abonnement dit pourquoi. Une vente facturée n'est pas relue.
	 */
	public static function fillInvoiceRefusals(\Collection $cSale): void {

		$refusals = self::getInvoiceRefusals($cSale->find(fn(\selling\Sale $eSale) => $eSale['invoice']->empty()));

		foreach($cSale as $eSale) {
			$eSale['invoiceRefusal'] = $refusals[$eSale['id']] ?? NULL;
		}

	}

	/**
	 * Les abonnements dont une carte est enregistrée et qui doivent encore, lus en une fois pour toute une liste, quand
	 * `isCardUsed()` lit l'échéancier d'un seul. Une échéance à régler est toujours due : la carte qu'il dit utile est donc
	 * ici. Seul s'y ajoute l'abonnement qui doit sans qu'aucune échéance le demande (`PaymentLib::getTruncationTarget()`),
	 * dont la facture attend le retrait de la carte, au plus tard par la passe de nuit (`forgetCards()`).
	 *
	 * Le débit s'écrit sur la vente (`\payment\PaymentOnlineLib::payByPaymentIntentId()`), que la facture ne compte plus
	 * une fois créée : ce refus se lève quand il s'écrira sur la facture.
	 */
	private static function getPassesCardUsed(\Collection $cPass): array {

		$cPassCard = $cPass->find(fn(Pass $ePass) => ($ePass->hasCard() and $ePass['status'] !== Pass::CANCELED), clone: FALSE);

		PaymentLib::fillSettledByPasses($cPassCard);

		return $cPassCard
			->find(fn(Pass $ePass) => $ePass['isSettled'] === FALSE)
			->getIds();

	}

	/**
	 * La facture de la souscription, ou de l'avoir de ses livraisons, validée à `$date` : les conditions de paiement,
	 * l'en-tête et le pied restent ceux de la configuration de la structure. `$dueAt`, l'échéance de la facture de la
	 * souscription (`PaymentLib::getFinalDueAt()`), un avoir gardant sa date.
	 */
	private static function buildInvoice(\structure\Structure $eStructure, \selling\Customer $eCustomer, \selling\Sale $eSale, string $date, ?string $dueAt = NULL): \selling\Invoice {

		$eInvoice = \selling\InvoiceLib::getNew($eStructure, \selling\Invoice::FINAL)->merge([
			'customer' => \selling\CustomerLib::getById($eCustomer['id']),
		]);

		$properties = array_values(array_diff(\selling\InvoiceLib::getPropertiesCreate()($eInvoice), ['paymentCondition', 'header', 'footer']));

		$eInvoice->build($properties, [
			'sales' => [$eSale['id']],
			'date' => $date,
			'dueDate' => $dueAt ?? $date,
			'status' => \selling\Invoice::CONFIRMED,
		], new \PropertyList('create', 'pass'));

		$eInvoice['generation'] = \selling\Invoice::WAITING;

		return $eInvoice;

	}

	/**
	 * Ce que le panneau « Résilier » propose et annonce, sur un abonnement dont les échéances sont lues
	 * (`PaymentLib::fill()`). `planned`, les livraisons à faire ; `done`, les faites ; `cInvoiceRefunded`, les factures
	 * d'acompte qu'un arrêt sans livraison prise corrigerait, un avoir chacune, et `refunded`, ce qu'il rendrait au client,
	 * tout ce qu'il a réglé ; `saleKept`, si la vente resterait, corrigée d'un avoir (`isSaleKept()`). `cCancelEnd`, les
	 * « Dernière livraison prise » proposées (`getCancelEnds()`), chacune avec `effects`, ce que la résiliation ferait
	 * (`getCancelEffects()`) ; `cancelEnd`, la première, choisie d'avance.
	 */
	public static function fillCancel(Pass $e): void {

		$e->expects(['price', 'sale', 'cPayment', 'offer' => ['paymentMode']]);

		$eSale = \selling\Sale::model()
			->select(['id', 'structure', 'invoice', 'priceIncludingVat', 'accountingHash'])
			->whereId($e['sale'])
			->get();

		// Les livraisons comptées comme `cancel()` les compte, sans les annulées : le panneau nomme chaque livraison par le
		// rang que le client lit sur sa commande
		$cDelivery = DeliveryLib::getByPass($e);

		$cDeliveryPlanned = $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::PLANNED);

		$e['planned'] = $cDeliveryPlanned->count();
		$cDeliveryDone = $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE);

		$e['done'] = $cDeliveryDone->count();
		$e['positionsDone'] = $cDeliveryDone->getColumn('position');

		$cSaleCredit = PaymentLib::getCreditNotes($eSale);
		$paid = PaymentLib::getPaid($eSale, $cSaleCredit);

		// Avec une facture finale, le trop-perçu se rembourse après la résiliation (`refundOverpaid()`)
		$isRefunded = ($e['done'] === 0 and $e['offer']->isWallet() === FALSE and $eSale['invoice']->empty());

		$e['cInvoiceRefunded'] = $isRefunded ? self::getDepositsRefunded($eSale) : new \Collection();
		$e['refunded'] = $isRefunded ? max(0.0, $paid) : 0.0;
		$e['saleKept'] = ($isRefunded and self::isSaleKept($eSale, $cSaleCredit));

		$e['cCancelEnd'] = self::getCancelEnds($cDelivery);
		$e['cancelEnd'] = $e['cCancelEnd']->empty() ? 0 : $e['cCancelEnd']->first()['id'];

		if($cDeliveryPlanned->empty()) {
			return;
		}

		// La résiliation écrit un avoir : la souscription se lira après lui, donc sur son prix (`PaymentLib::getDue()`)
		$due = PaymentLib::getPriceCredited($eSale, $cSaleCredit);

		// L'écart qu'un avoir ancien a laissé, que l'avoir de chaque résiliation proposée retient (`getRefundRates()`)
		$e['refundGap'] = self::getRefundGap($e);

		foreach($e['cCancelEnd'] as $eDeliveryEnd) {

			$cDeliveryCanceled = $cDeliveryPlanned->find(fn(Delivery $eDelivery) => $eDelivery['rank'] > $eDeliveryEnd['rank']);

			$eDeliveryEnd['effects'] = self::getCancelEffects($e, $eSale, $cDeliveryCanceled, $cDeliveryPlanned->count() - $cDeliveryCanceled->count(), $due, $paid, $cSaleCredit);

		}

	}

	/**
	 * Les « Dernière livraison prise » d'une résiliation, sur les livraisons d'un abonné dans l'ordre de leurs rangs
	 * (`DeliveryLib::getByPass()`), indexées par leur identifiant : la dernière faite, ou une livraison vide de rang 0
	 * quand aucune ne l'est, puis chaque livraison à faire sauf la dernière, que choisir reviendrait à ne rien résilier.
	 * Une livraison faite ne se retire pas par la résiliation : « Remettre à livrer » d'abord.
	 */
	private static function getCancelEnds(\Collection $cDelivery): \Collection {

		$cDeliveryDone = $cDelivery->find(fn(Delivery $e) => $e['status'] === Delivery::DONE);
		$cDeliveryPlanned = $cDelivery->find(fn(Delivery $e) => $e['status'] === Delivery::PLANNED);

		$cDeliveryEnd = new \Collection();

		if($cDeliveryPlanned->empty()) {
			return $cDeliveryEnd;
		}

		$eDeliveryDone = $cDeliveryDone->empty() ? new Delivery(['id' => 0, 'rank' => 0]) : $cDeliveryDone->last();
		$cDeliveryEnd[$eDeliveryDone['id']] = $eDeliveryDone;

		$eDeliveryLast = $cDeliveryPlanned->last();

		foreach($cDeliveryPlanned as $eDelivery) {
			if($eDelivery->is($eDeliveryLast) === FALSE) {
				$cDeliveryEnd[$eDelivery['id']] = $eDelivery;
			}
		}

		return $cDeliveryEnd;

	}

	/**
	 * Ce que ferait la résiliation qui annule `$cDeliveryCanceled` et en laisse `$kept` à faire, comme `cancel()` :
	 * `taken`, si une livraison est prise ou que la souscription a sa facture finale, sans rien rendre elle-même ;
	 * `final`, la finale qu'elle émet, au prix de tout l'abonnement, quand un acompte est facturé sans elle
	 * (`Pass::isDepositInvoiced()`) ; `credit`, l'avoir de leur prix, ou rien quand la vente s'annule (`isSaleKept()`) ;
	 * `cPaymentRemoved` et `paymentsRemoved`, les échéances pas encore payées que `PaymentLib::truncate()` retirerait ou
	 * réduirait (`paymentsReduced`), et de combien, une échéance payée restant en place
	 * (`PaymentLib::getTruncationTarget()`) ; `overpaid`, ce que le client a réglé au-delà de ce qu'il devra, à lui rendre
	 * ensuite (`PaymentLib::getOverpaid()`), rien quand la résiliation le rend elle-même (`refunded`, `fillCancel()`), ou
	 * `remaining`, ce qu'il devra encore, le reste dû de sa fiche une fois résilié (`Pass::getSettledRemaining()`).
	 * `$paid` est le réglé net de ce que ses avoirs de livraisons `$cSaleCredit` ont rendu.
	 */
	private static function getCancelEffects(Pass $e, \selling\Sale $eSale, \Collection $cDeliveryCanceled, int $kept, float $due, float $paid, \Collection $cSaleCredit): array {

		$taken = ($e['done'] > 0 or $kept > 0 or $eSale['invoice']->notEmpty());

		// Réglée par la cagnotte : ni avoir, ni échéance retirée, ni trop-perçu (`cancel()`). Les parts des livraisons faites
		// que la cagnotte n'a pas encore couvertes restent dues, et le prochain crédit les débite (`PaymentObserverLib::walletCreated()`) ;
		// `walletRefunded`, ce que la cagnotte a réglé au-delà des livraisons faites, lui revient (`refundWallet()`)
		if($e['offer']->isWallet()) {

			return [
				'taken' => $taken,
				'kept' => $kept,
				'cDeliveryCanceled' => $cDeliveryCanceled,
				'final' => 0.0,
				'credit' => 0.0,
				'cPaymentRemoved' => new \Collection(),
				'paymentsRemoved' => 0.0,
				'paymentsReduced' => FALSE,
				'overpaid' => 0.0,
				'remaining' => 0.0,
				'walletDue' => max(0.0, round(DeliveryLib::getCumulatedByPositions($e, $e['positionsDone']) - $paid, 2)),
				'walletRefunded' => self::getWalletOverpaid($e, $e['positionsDone'], $paid),
			];

		}

		if($taken or $e['saleKept']) {
			$credit = round(array_sum(self::getRefundRates($e, $cDeliveryCanceled, $e['refundGap'])), 2);
			$dueAfter = round($due - $credit, 2);
		} else {
			$credit = 0.0;
			$dueAfter = 0.0;
		}

		// La même passe que `PaymentLib::truncate()`, sans écrire. Sans livraison prise, les avoirs d'acompte rendent
		// leur montant sur la souscription avant la troncature, et le reçu qu'elle garde en est baissé
		if($e['cPayment']->empty()) {
			$received = NULL;
		} else {
			$received = $taken ? $e['paymentPaid'] : max(0.0, round($e['paymentPaid'] - $e['cInvoiceRefunded']->sum('priceIncludingVat'), 2));
		}

		$refunded = abs(PaymentLib::getRefundedOnCreditNotes($cSaleCredit));

		$truncation = PaymentLib::getTruncation($e['cPayment'], PaymentLib::getTruncationTarget($e['price'], $dueAfter, $received, $refunded));

		// Sans livraison prise, tout est rendu ou rien n'a été réglé, et la vente ne demande plus rien
		$advance = $taken ? round($paid - $dueAfter, 2) : 0.0;

		return [
			'taken' => $taken,
			'kept' => $kept,
			'cDeliveryCanceled' => $cDeliveryCanceled,
			'final' => ($taken and $e->isDepositInvoiced()) ? $eSale['priceIncludingVat'] : 0.0,
			'credit' => $credit,
			'cPaymentRemoved' => $truncation['cPaymentUnpaid'],
			'paymentsRemoved' => $truncation['unpaid'],
			'paymentsReduced' => $truncation['reduced'],
			'overpaid' => max(0.0, $advance),
			'remaining' => max(0.0, -$advance),
		];

	}

	/**
	 * Résilier sans livraison prise ni facture finale garde la vente, livrée et corrigée d'un avoir, dès qu'elle a reçu un
	 * règlement, même rendu depuis, qu'un avoir la corrige déjà ou que la comptabilité l'a reprise. Annulée, elle perdrait le
	 * rapprochement bancaire de ses règlements (`\bank\SellingObserverLib`), que l'import en comptabilité écarterait, son
	 * avoir resterait seul, et ses écritures garderaient une créance qu'aucune pièce ne solderait. Jamais réglée ni entrée en
	 * comptabilité, elle s'annule.
	 */
	private static function isSaleKept(\selling\Sale $eSale, \Collection $cSaleCredit): bool {

		$eSale->expects(['accountingHash']);

		return (
			$cSaleCredit->notEmpty() or
			$eSale['accountingHash'] !== NULL or
			\payment\Payment::model()
				->whereStructure($eSale['structure'])
				->whereSale($eSale)
				->whereStatus(\payment\Payment::PAID)
				->exists()
		);

	}

	/**
	 * Les factures d'acompte que rendent les avoirs d'une résiliation sans livraison prise, quand la souscription n'a pas sa
	 * finale. Sinon la finale reprend les acomptes, et l'avoir des livraisons annulées la corrige (`refund()`).
	 */
	public static function getDepositsRefunded(\selling\Sale $eSale, ?array $properties = NULL): \Collection {

		if($eSale['invoice']->notEmpty()) {
			return new \Collection();
		}

		return self::getDepositsToCredit($eSale, $properties);

	}

	// Les factures d'acompte de la souscription qu'aucun avoir d'acompte ne corrige encore, entières pour en écrire l'avoir
	private static function getDepositsToCredit(\selling\Sale $eSale, ?array $properties = NULL): \Collection {

		return self::whereDepositNotCredited(new \Collection([$eSale]))
			->select($properties ?? \selling\Invoice::getSelection())
			->whereStatus(\selling\Invoice::GENERATED)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	// Une facture d'acompte de la souscription n'a pas d'avoir, déjà générée ou en attente de l'être (`Pass::isDepositInvoiced()`)
	public static function hasDepositNotCredited(\selling\Sale $eSale): bool {

		return self::whereDepositNotCredited(new \Collection([$eSale]))
			->whereStatus('!=', \selling\Invoice::CANCELED)
			->exists();

	}

	/**
	 * `hasDepositNotCredited()` pour les livraisons d'une liste dont l'écran propose l'annulation : celles à faire d'un
	 * abonnement résilié, ou restées sur une date fermée. Leurs abonnements reçoivent `depositInvoiced`, que
	 * `Pass::isDepositInvoiced()` lirait sinon un par un. Une requête, aucune quand aucun n'attend de facture. Avec `$all`, toutes
	 * celles à faire, que le geste d'une date entière propose d'annuler (`DeliveryLib::fillCancelRefusals()`).
	 */
	public static function fillDepositInvoiced(\Collection $cDelivery, bool $all = FALSE): void {

		$cSale = $cDelivery
			->find(fn(Delivery $eDelivery) => (
				$eDelivery['status'] === Delivery::PLANNED and
				($all or $eDelivery['pass']['canceledAt'] !== NULL or $eDelivery->isOnClosedDate()) and
				$eDelivery['pass']['offer']->isWallet() === FALSE and
				$eDelivery['pass']['sale']['invoice']->empty()
			))
			->getColumnCollection('pass')
			->getColumnCollection('sale', 'sale');

		if($cSale->empty()) {
			return;
		}

		$sales = self::getSalesDepositNotCredited($cSale);

		foreach($cDelivery as $eDelivery) {

			$ePass = $eDelivery['pass'];

			if($cSale->offsetExists($ePass['sale']['id'])) {
				$ePass['depositInvoiced'] = in_array($ePass['sale']['id'], $sales, TRUE);
			}

		}

	}

	// Les souscriptions de `$cSale` que retient `hasDepositNotCredited()`
	private static function getSalesDepositNotCredited(\Collection $cSale): array {

		if($cSale->empty()) {
			return [];
		}

		return self::whereDepositNotCredited($cSale)
			->select(['id', 'depositSale'])
			->whereStatus('!=', \selling\Invoice::CANCELED)
			->getCollection()
			->getColumnCollection('depositSale')
			->getIds();

	}

	private static function whereDepositNotCredited(\Collection $cSale): \selling\InvoiceModel {

		return \selling\Invoice::model()
			->whereDepositSale('IN', $cSale)
			->whereCreditNoteOf(NULL)
			->where('NOT '.new \selling\InvoiceModel()
				->where('s1.creditNoteOf', new \Sql('m1.id'))
				->where('s1.status', '!=', \selling\Invoice::CANCELED)
				->existsSql());

	}

	// Une facture d'acompte de la souscription attend encore sa génération : la finale ou un avoir la compteraient avant elle
	public static function hasDepositWaiting(\selling\Sale $eSale): bool {

		return \selling\Invoice::model()
			->whereDepositSale($eSale)
			->whereStatus('IN', [\selling\Invoice::DRAFT, \selling\Invoice::CONFIRMED])
			->exists();

	}

	/**
	 * Aucun paiement n'attend au TPE sur la souscription, la garde de « Résilier » et d'« Annuler la livraison »
	 * (`DeliveryLib::cancel()`), sous les verrous de l'abonnement et de la vente. Le refus nomme la pièce envoyée : l'envoi
	 * d'une facture se voit et s'annule sur la page de la facture, jamais sur celle de sa vente. La facture se lit sans
	 * verrou : un envoi prend l'abonnement avant elle, aucun ne nait pendant le geste.
	 */
	public static function checkNotSentToTerminal(\selling\Sale $eSale): bool {

		$eInvoice = $eSale['invoice'];

		if(
			$eInvoice->notEmpty() and
			\payment\TerminalLib::isSentByElement($eInvoice)
		) {
			\selling\Invoice::fail('readerCheckoutSent', [$eInvoice]);
			return FALSE;
		}

		return \payment\TerminalLib::checkNotSentByElement($eSale);

	}

	/**
	 * Le règlement négatif de l'avoir d'un acompte a-t-il été noté sans argent rendu, l'abonnement continuant, et non par
	 * une résiliation (`cancel()`), qui rembourse ? Aucun geste n'écrit un tel règlement : la méthode sert aux avoirs déjà
	 * enregistrés, que rien d'autre ne distingue de ceux d'une résiliation, même avoir et même règlement au jour du geste.
	 * La résiliation pose `canceledAt` avant ses avoirs, et aucun acompte ne se corrige après elle : un règlement noté avant
	 * elle, ou sans elle, n'a rien rendu.
	 */
	public static function isPaymentCanceled(\selling\Invoice $eInvoiceDeposit, \payment\Payment $ePaymentRefund): bool {

		$eInvoiceDeposit->expects(['depositSale']);
		$ePaymentRefund->expects(['createdAt']);

		$ePass = Pass::model()
			->select(['canceledAt'])
			->whereSale($eInvoiceDeposit['depositSale'])
			->get();

		return (
			$ePass->notEmpty() and
			($ePass['canceledAt'] === NULL or $ePaymentRefund['createdAt'] < $ePass['canceledAt'])
		);

	}

	/**
	 * « Résilier » après la livraison `cancelEnd`, la « Dernière livraison prise » (`getCancelEnds()`) : la dernière
	 * faite, ou une livraison à faire, qui reste alors à livrer avec celles d'avant elle. Les livraisons à faire d'après
	 * sont annulées, et le client remboursé de ce qu'il ne recevra pas :
	 * - une livraison prise, faite ou laissée à faire, ou la facture finale émise : l'avoir des livraisons annulées
	 *   (`refund()`), daté du jour. Ce que le client a réglé au-delà devient un trop-perçu
	 *   (`PaymentLib::getOverpaid()`). Un acompte facturé sans la finale (`Pass::isDepositInvoiced()`) la fait émettre du
	 *   même jour avant l'avoir : elle seule reprend l'acompte ;
	 * - aucune livraison prise, la vente réglée, déjà corrigée ou entrée en comptabilité (`isSaleKept()`) : l'avoir de
	 *   chaque facture d'acompte, puis celui de tout l'abonnement, et tout ce que le client a réglé est noté remboursé le
	 *   même jour, avec le mode de `$ePaymentRefund` : la TVA encaissée reste due jusqu'au remboursement (CGI, art. 272,
	 *   1 ; BOI-TVA-DED-40-10-20, § 30) ;
	 * - rien de pris, de réglé ni d'entré en comptabilité : la vente est annulée.
	 * L'abonnement est résilié tout de suite, ou à sa dernière livraison prise (`updateStatus()`) quand il en reste à
	 * faire. Les échéances sont ramenées à ce qui reste dû. Le lien de paiement de la pièce qui se règle encore, la facture
	 * finale ou la vente sans facture, est retiré s'il demande plus que ce qui reste dû
	 * (`\payment\LinkLib::deleteOverpaidByElement()`), et celui d'une vente facturée ou annulée l'est toujours.
	 * Un paiement qui attend au TPE refuse la résiliation, et une vente qui refuse de s'annuler la défait : le client
	 * pourrait encore la payer. L'appelant relit d'abord l'envoi chez le prestataire, hors de cette transaction
	 * (`\payment\TerminalLib::synchronizeBySale()`).
	 *
	 * `$amountSeen` est ce que le panneau annonçait rendre au client, en centimes, 0 quand il ne rendait rien et NULL pour
	 * un appelant sans écran (`isRefundChanged()`).
	 *
	 * Verrous dans l'ordre de `DeliveryLib` : la fiche en cagnotte, l'abonnement, puis la vente. Rend FALSE, le refus
	 * levé, quand l'abonnement n'a plus rien à résilier, que la dernière livraison prise n'est pas l'une de celles
	 * proposées, que le montant à rendre n'est plus celui du panneau, que le mode du remboursement manque,
	 * ou qu'un acompte attend encore sa génération : la finale ou l'avoir le compteraient avant lui
	 * (`\selling\InvoiceLib::handleDepositsBeforeCreate()`).
	 */
	public static function cancel(Pass $e, \payment\Payment $ePaymentRefund = new \payment\Payment(), ?int $amountSeen = NULL): bool {

		$e->expects(['canceledReason', 'cancelEnd']);

		$date = \Clock::date();

		// Le mode se lit sans verrou, il ne change plus une fois l'offre souscrite
		$ePassWallet = Pass::model()
			->select(['customer', 'offer' => ['paymentMode']])
			->whereId($e)
			->get();

		Pass::model()->beginTransaction();

			// Réglé par la cagnotte, la fiche avant l'abonnement, l'ordre du débit (`debitWallet()`) : le recrédit de ce
			// qu'elle a réglé au-delà des livraisons faites l'écrit (`refundWallet()`)
			if($ePassWallet['offer']->isWallet()) {

				\selling\Customer::model()->lockForUpdate($ePassWallet['customer']);

			}

			$ePass = Pass::model()
				->select(Pass::getSelection())
				->whereId($e)
				->getForUpdate();

			$eSale = \selling\Sale::model()
				->select(\selling\Sale::getSelection())
				->whereId($ePass['sale'])
				->getForUpdate();

			$cDelivery = DeliveryLib::getByPass($ePass);

			$cDeliveryPlanned = $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::PLANNED);
			$cDeliveryDone = $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::DONE);

			$ePass['planned'] = $cDeliveryPlanned->count();

			if($ePass->acceptCancel() === FALSE) {
				Pass::model()->commit();
				Pass::fail('cancel');
				return FALSE;
			}

			$cDeliveryEnd = self::getCancelEnds($cDelivery);

			if($cDeliveryEnd->offsetExists($e['cancelEnd']) === FALSE) {
				Pass::model()->commit();
				Pass::fail('cancelEnd.check');
				return FALSE;
			}

			$endRank = $cDeliveryEnd[$e['cancelEnd']]['rank'];

			if(self::hasDepositWaiting($eSale)) {
				Pass::model()->commit();
				Pass::fail('cancel.depositWaiting');
				return FALSE;
			}

			// La carte passée après la résiliation réglerait la vente annulée, ou la finale au montant d'avant son avoir.
			// Un envoi prend l'abonnement avant sa pièce : il attend la fin de la transaction et se rejuge après elle
			if(self::checkNotSentToTerminal($eSale) === FALSE) {
				Pass::model()->commit();
				return FALSE;
			}

			$cDeliveryCanceled = $cDeliveryPlanned->find(fn(Delivery $eDelivery) => $eDelivery['rank'] > $endRank);
			$kept = $cDeliveryPlanned->count() - $cDeliveryCanceled->count();

			$cSaleCredit = PaymentLib::getCreditNotes($eSale);
			$paid = PaymentLib::getPaid($eSale, $cSaleCredit);

			$taken = (
				$eSale['invoice']->notEmpty() or
				$cDeliveryDone->notEmpty() or
				$kept > 0
			);

			// Réglée par la cagnotte, la souscription n'a ni facture ni acompte : chaque livraison faite a débité sa part,
			// acquise, et les livraisons annulées n'ont rien coûté, donc rien à facturer. Ce que la cagnotte a réglé
			// au-delà des livraisons faites lui revient (`refundWallet()`)
			$isWallet = $ePass['offer']->isWallet();

			$saleKept = ($taken or $isWallet or self::isSaleKept($eSale, $cSaleCredit));

			$refunded = ($taken or $isWallet) ? 0.0 : max(0.0, $paid);

			// Plus rien à rendre là où le panneau l'annonçait est un écart aussi : facturé entretemps, l'abonnement garde un
			// trop-perçu, et le remboursement lu par le producteur ne serait noté nulle part
			if(self::isRefundChanged($refunded, $amountSeen)) {
				Pass::model()->commit();
				Pass::fail('refund.changed');
				return FALSE;
			}

			if(
				$refunded > 0.0 and
				$ePaymentRefund->empty()
			) {
				Pass::model()->commit();
				Pass::fail('cancel.refund');
				return FALSE;
			}

			// Résilié d'abord, quand rien ne reste à livrer : les règlements écrits ensuite se jugent sur ce qui reste dû
			// (`PaymentLib::acceptPaidAmount()`). Avec des livraisons laissées à faire, l'abonnement court jusqu'à la dernière.
			$ePass->merge([
				'status' => ($kept > 0) ? Pass::ACTIVE : Pass::CANCELED,
				'canceledAt' => new \Sql('NOW()'),
				'canceledBy' => \user\ConnectionLib::getOnline(),
				'canceledReason' => $e['canceledReason'],
			]);

			Pass::model()
				->select(['status', 'canceledAt', 'canceledBy', 'canceledReason'])
				->update($ePass);

			if($isWallet) {

				$eSaleCreditNote = new \selling\Sale();

				if($taken === FALSE) {

					$fw = new \FailWatch();

					\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::CANCELED);

					$fw->validate(onKo: fn() => Pass::model()->rollBack());

				}

			} else if($taken) {

				if($ePass->isDepositInvoiced()) {

					$fw = new \FailWatch();

					$eInvoice = self::buildInvoice($ePass['structure'], $eSale['customer'], $eSale, $date, PaymentLib::getFinalDueAt($ePass, $eSale));

					$fw->validate(onKo: fn() => Pass::model()->rollBack());

					\selling\InvoiceLib::create($eInvoice, pass: TRUE);

					$fw->validate(onKo: fn() => Pass::model()->rollBack());

					// `create()` ne lève pas sur un refus : elle referme sa transaction sans rien écrire
					if($eInvoice->exists() === FALSE) {
						Pass::model()->rollBack();
						throw new \Exception('Pass #'.$ePass['id'].' not invoiced');
					}

				}

				$eSaleCreditNote = self::refund($ePass, $cDeliveryCanceled, $date);

			} else if($saleKept) {

				// Avant l'avoir de la vente : le remboursement d'un acompte se juge sur ses acomptes sans avoir
				// (`PaymentLib::getPaidAmountAccepted()`), et celui de la vente ne rend que le reste
				foreach(self::getDepositsToCredit($eSale) as $eInvoiceDeposit) {

					\selling\InvoiceLib::createDepositCreditNote($eInvoiceDeposit, new \payment\Payment([
						'structure' => $ePass['structure'],
						'method' => $ePaymentRefund['method'],
						'paidAt' => $ePaymentRefund['paidAt'],
					]), $date);

				}

				$eSaleCreditNote = self::refund($ePass, $cDeliveryCanceled, $date);

				self::addRefunds($ePass, $eSale, $ePaymentRefund, PaymentLib::getOverpaid($ePass, $eSale));

			} else {

				$eSaleCreditNote = new \selling\Sale();

				$fw = new \FailWatch();

				\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::CANCELED);

				$fw->validate(onKo: fn() => Pass::model()->rollBack());

			}

			foreach($cDeliveryCanceled as $eDelivery) {
				DeliveryLib::cancelPlanned($eDelivery, $eSaleCreditNote);
			}

			// Le réglé revient aux parts des livraisons faites
			if($isWallet) {
				self::refundWallet($ePass);
			}

			// Réglée par la cagnotte, la souscription n'a aucune échéance (`PaymentLib::build()`)
			if($isWallet === FALSE) {

				$eSaleDue = \selling\Sale::model()
					->select(['id', 'invoice', 'priceIncludingVat'])
					->whereId($eSale)
					->get();

				PaymentLib::truncate($ePass, PaymentLib::getDue($ePass, $eSaleDue));

				// La carte ne débite plus rien ; son retrait chez le prestataire part de la passe de nuit (`forgetCards()`),
				// jamais de cette transaction
				self::stopCard($ePass);

				// L'avoir vient de réduire ce que doit la pièce : un lien créé avant lui ferait payer ce qu'il couvre
				if($saleKept) {
					\payment\LinkLib::deleteOverpaidByElement($eSaleDue['invoice']->notEmpty() ? $eSaleDue['invoice'] : $eSale);
				}

			}

			// Sans facture, la vente gardée se règle encore, et son lien reste s'il ne demande que son reste dû
			if(
				$isWallet or
				$saleKept === FALSE or
				$eSaleDue['invoice']->notEmpty()
			) {
				\payment\LinkLib::deleteByElement($eSale);
			}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * Ce que rend l'avoir de livraisons annulées à chaque taux, comme la souscription (`buildSale()`) : la somme de
	 * leurs parts (`DeliveryLib::getSharesSold()`), corrigée de l'écart de la souscription (`getRefundGap()`). Un
	 * avoir émis sous un autre partage a pu rendre quelques centimes de plus que la part d'aujourd'hui : le suivant
	 * les retient, et le prix rendu à un taux ne dépasse jamais celui facturé. Quelques centimes de moins : le
	 * dernier, après lequel aucune livraison ne reste à faire, les rend. Le partage de ce prix entre base et taxe est
	 * celui de `getCreditNoteVat()`.
	 */
	public static function getRefundRates(Pass $e, \Collection $cDelivery, array $gap): array {

		$e['cPassProduct'] ??= self::getProducts($e);

		$totals = self::getTotals($e, $e['cPassProduct']);

		$rates = [];

		foreach($cDelivery as $eDelivery) {

			$eDelivery['pass'] = $e;

			foreach(DeliveryLib::getSharesSold($eDelivery, $totals) as $position => $share) {
				$key = (string)$gap['vatRates'][$position];
				$rates[$key] = round(($rates[$key] ?? 0.0) + $share, 2);
			}

		}

		// Sans livraison qui reste à faire après elles, l'avoir rend tout l'écart et solde la souscription
		$planned = array_diff($gap['planned'], $cDelivery->getIds());

		foreach($rates as $key => $amount) {
			// Un taux sans ligne à la souscription, dont le total était nul, n'a pas d'écart
			$amountGap = $gap['rates'][$key] ?? 0.0;
			$rates[$key] = max(0.0, round($amount + ($planned === [] ? $amountGap : min(0.0, $amountGap)), 2));
		}

		return array_filter($rates, fn(float $amount) => $amount > 0.0);

	}

	/**
	 * Le montant de l'avoir de la livraison seule, et l'écart qu'il laisse à l'avoir d'après, celui que `getRefundGap()` lirait
	 * une fois la livraison annulée : ce que l'avoir ne rend pas de la part y reste.
	 *
	 * @return array{0: float, 1: array}
	 */
	public static function getRefundNext(Pass $e, Delivery $eDelivery, array $gap): array {

		$cDelivery = new \Collection([$eDelivery]);

		$shares = self::getRefundRates($e, $cDelivery, ['rates' => []] + $gap);
		$rates = self::getRefundRates($e, $cDelivery, $gap);

		foreach($shares as $key => $share) {
			$gap['rates'][$key] = round(($gap['rates'][$key] ?? 0.0) + $share - ($rates[$key] ?? 0.0), 2);
		}

		$gap['planned'] = array_diff($gap['planned'], [$eDelivery['id']]);

		return [round(array_sum($rates), 2), $gap];

	}

	/**
	 * L'écart de la souscription à chaque taux, `rates`, indexé comme `getRefundRates()` : ce que porte sa vente, moins ses
	 * avoirs non annulés (`\selling\SaleLib::whereCreditNote()`) et les parts de ses livraisons faites ou à faire.
	 * Nul quand chaque avoir a rendu la part d'aujourd'hui, négatif d'autant qu'un avoir ancien a rendu en plus. Avec
	 * `vatRates`, le taux auquel la souscription porte chaque produit (`getProductVatRates()`), et `planned`, les
	 * livraisons qui restent à faire.
	 */
	public static function getRefundGap(Pass $e): array {

		$e->expects(['sale']);

		$sales = \selling\SaleLib::whereCreditNote(\selling\Sale::model(), 'm')
			->whereDuplicateOf($e['sale'])
			->wherePass($e)
			->getColumn('id');

		$sales[] = $e['sale']['id'];

		$cItem = \selling\Item::model()
			->select([
				'vatRate',
				'total' => new \Sql('SUM(price)', 'float')
			])
			->whereSale('IN', $sales)
			->group(['vatRate'])
			->getCollection();

		$gap = [];

		foreach($cItem as $eItem) {
			$gap[(string)(float)$eItem['vatRate']] = round($eItem['total'], 2);
		}

		$e['cPassProduct'] ??= self::getProducts($e);

		$totals = self::getTotals($e, $e['cPassProduct']);

		$hasVat = \selling\Sale::model()
			->select('hasVat')
			->whereId($e['sale'])
			->get()['hasVat'];

		$vatRates = self::getProductVatRates($hasVat, $e['cPassProduct']);

		$cDelivery = DeliveryLib::getByPass($e);

		foreach($cDelivery as $eDelivery) {
			foreach(DeliveryLib::getSharesSold($eDelivery, $totals) as $position => $share) {
				$key = (string)$vatRates[$position];
				$gap[$key] = round(($gap[$key] ?? 0.0) - $share, 2);
			}
		}

		return [
			'rates' => $gap,
			'vatRates' => $vatRates,
			'planned' => $cDelivery->find(fn(Delivery $eDelivery) => $eDelivery['status'] === Delivery::PLANNED)->getIds(),
		];

	}

	/**
	 * La taxe de l'avoir d'abonnement `$vatByRate` à chacun de ses taux, en positif, indexée comme `getRefundRates()`.
	 * `$vatByRateSubscription` est la ventilation de la souscription qu'il corrige, `$vatByRates` celles des avoirs qui le
	 * précèdent, telles que les ventes les portent, en négatif. Les montants s'entendent sous les taxes de la souscription
	 * (`amount`), toutes taxes comprises ou hors taxes, à chaque taux pris seul :
	 * - toutes taxes comprises, l'avoir reçoit la base de son montant cumulé, lui compris, ramenée hors taxes et arrondie
	 *   au centime, moins les bases des avoirs d'avant ; sa taxe est son montant moins cette base ;
	 * - hors taxes, sa base est son montant, et sa taxe la taxe de son montant cumulé, arrondie au centime, moins celles
	 *   des avoirs d'avant ;
	 * - l'avoir dont le cumul atteint le montant de la souscription prend comme cumul la base et la taxe de celle-ci.
	 * Les avoirs mis ensemble rendent donc la base et la taxe de la facture qu'ils corrigent (CGI, art. 272 et 283 ; ce
	 * dernier repris au 1er janvier 2027 par CIBS, art. L215-11), et le dernier la ferme au centime. Le montant de chaque
	 * avoir ne change pas, toutes taxes comprises.
	 *
	 * Chaque avoir reste une facture dont la taxe correspond à sa base (CGI, annexe II, art. 242 nonies A, I, 11°), à un
	 * centime près : la base exacte d'un montant toutes taxes comprises n'est pas un montant en centimes, et aucun texte
	 * ne fixe l'ordre de l'arrondi. Ce centime d'écart à base × taux est le seul que la règle admet.
	 *
	 * Ni la base ni la taxe d'un avoir ne changent de signe : l'arrondi du cumul croît avec lui, de moins que le montant
	 * qui s'y ajoute. Rien ne se lit en base ; un avoir se rejoue depuis les ventes d'avant, qui ne bougent plus.
	 *
	 * @param list<array> $vatByRates
	 * @return array<string, float>
	 */
	public static function getCreditNoteVat(string $taxes, array $vatByRateSubscription, array $vatByRates, array $vatByRate): array {

		$getCents = fn(float $amount): int => (int)round($amount * 100);

		$vats = [];

		foreach($vatByRate as $vatByRateCurrent) {

			$vatRate = (float)$vatByRateCurrent['vatRate'];

			$subscription = array_find($vatByRateSubscription, fn(array $vatByRate) => (float)$vatByRate['vatRate'] === $vatRate);

			$amount = -1 * $getCents($vatByRateCurrent['amount']);
			$cumulated = $amount;
			$excludingVat = 0;
			$vat = 0;

			foreach($vatByRates as $vatByRatesBefore) {

				$before = array_find($vatByRatesBefore, fn(array $vatByRate) => (float)$vatByRate['vatRate'] === $vatRate);

				if($before !== NULL) {
					$cumulated -= $getCents($before['amount']);
					$excludingVat -= $getCents($before['amountExcludingVat']);
					$vat -= $getCents($before['vat']);
				}

			}

			$isLast = ($cumulated === $getCents($subscription['amount']));

			$vatCents = match($taxes) {
				\selling\Sale::INCLUDING => $amount - (($isLast ? $getCents($subscription['amountExcludingVat']) : (int)round($cumulated * 100 / (100 + $vatRate))) - $excludingVat),
				\selling\Sale::EXCLUDING => ($isLast ? $getCents($subscription['vat']) : (int)round($cumulated * $vatRate / 100)) - $vat
			};

			$vats[(string)$vatRate] = round($vatCents / 100, 2);

		}

		return $vats;

	}

	/**
	 * Pose sur l'avoir d'abonnement `$eSale` la taxe de `getCreditNoteVat()` à chacun de ses taux, lue de la souscription
	 * qu'il corrige et des avoirs qui le précèdent, dans l'ordre de leurs ventes. Ses articles, dont le prix est fermé
	 * (`\selling\Item::PRICE`), gardent ce partage : rien ne recalcule leurs prix nets ensuite. Un taux déjà juste n'est
	 * pas réécrit.
	 */
	public static function updateCreditNoteVat(\selling\Sale $eSale): void {

		$eSale->expects(['id', 'taxes', 'duplicateOf', 'pass', 'vatByRate']);

		$eSaleSubscription = \selling\Sale::model()
			->select(['vatByRate'])
			->whereId($eSale['duplicateOf'])
			->get();

		$cSaleCredit = \selling\SaleLib::whereCreditNote(\selling\Sale::model(), 'm')
			->select(['vatByRate'])
			->whereDuplicateOf($eSale['duplicateOf'])
			->wherePass($eSale['pass'])
			->whereId('<', $eSale['id'])
			->sort(['id' => SORT_ASC])
			->getCollection();

		$vats = self::getCreditNoteVat($eSale['taxes'], $eSaleSubscription['vatByRate'], array_values($cSaleCredit->getColumn('vatByRate')), $eSale['vatByRate']);

		$vatsChanged = array_filter($vats, fn(float $vat, string $vatRate) => round(-1 * array_find($eSale['vatByRate'], fn(array $vatByRate) => (string)(float)$vatByRate['vatRate'] === $vatRate)['vat'], 2) !== $vat, ARRAY_FILTER_USE_BOTH);

		if($vatsChanged === []) {
			return;
		}

		$vatByItem = [];

		$cItem = \selling\Item::model()
			->select(['id', 'vatRate'])
			->whereSale($eSale)
			->getCollection();

		foreach($cItem as $eItem) {

			$vatRate = (string)(float)$eItem['vatRate'];

			if(array_key_exists($vatRate, $vatsChanged)) {
				$vatByItem[$eItem['id']] = -1 * $vatsChanged[$vatRate];
			}

		}

		// Le recalcul de la vente, qui suit l'écriture de ses articles, la lit tout entière
		\selling\ItemLib::updateNetPricingFromVat(\selling\SaleLib::getById($eSale['id']), $vatByItem);

	}

	/**
	 * Le compte de la ligne d'avoir qui rend `$vatRate`, pris sur les articles de la souscription `$cItem`, dans l'ordre
	 * de leur création : le premier compte posé à ce taux, ou, quand la souscription n'a aucun article à ce taux, le
	 * premier posé sur un article du même produit. Un taux dont aucun article n'a de compte reste sans compte.
	 * Aujourd'hui, `getRefundRates()` écarte un taux absent de la souscription : aucune ligne ne demande ce repli.
	 */
	public static function getRefundAccountNumber(\Collection $cItem, \product\Product $eProduct, float $vatRate): ?string {

		$cItemRate = $cItem->find(fn(\selling\Item $eItem) => (float)$eItem['vatRate'] === $vatRate);

		if($cItemRate->empty()) {
			$cItemRate = $cItem->find(fn(\selling\Item $eItem) => $eItem['product']->is($eProduct));
		}

		foreach($cItemRate as $eItem) {
			if($eItem['accountNumber'] !== NULL) {
				return $eItem['accountNumber'];
			}
		}

		return NULL;

	}

	/**
	 * L'avoir qui rend au client le prix de livraisons annulées, la somme de leurs parts (`DeliveryLib::getSharesSold()`)
	 * en une ligne par taux comme la souscription (`buildSale()`), daté de `$date`. Il corrige la vente de la souscription
	 * (`duplicateOf`) et porte l'abonnement : `\selling\Sale::hasPass()` le ferme aux routes de la vente. Il a sa facture
	 * d'avoir (`invoiceCreditNote()`) quand la souscription a sa facture finale ; sinon le producteur le facture après elle.
	 * Appelé sous le verrou de l'abonnement et de sa vente.
	 */
	public static function refund(Pass $e, \Collection $cDelivery, string $date): \selling\Sale {

		$e->expects(['structure', 'customer', 'sale', 'price', 'deliveries', 'offer' => ['product', 'paymentMode']]);

		$eStructure = \structure\StructureLib::getById($e['structure']['id']);
		$eProduct = \product\ProductLib::getById($e['offer']['product']['id'], \product\Product::getSelection());

		$rates = self::getRefundRates($e, $cDelivery, self::getRefundGap($e));

		// Rien à rendre, quand un avoir ancien a déjà rendu la part de ces livraisons, ou que l'abonnement n'a aucun
		// produit : elles s'annulent sans avoir
		if($rates === []) {
			return new \selling\Sale();
		}

		// L'avoir rend ce qui a été vendu et garde son client, même désactivé depuis, comme l'avoir ordinaire
		// (`\selling\SaleLib::buildCreditNote()`) : l'étape `customer` d'une vente neuve le refuserait
		$eCustomer = \selling\Customer::model()
			->select(\selling\CustomerElement::getSelection())
			->whereStructure($eStructure)
			->whereId($e['customer'])
			->get();

		if($eCustomer->empty()) {
			Pass::model()->rollBack();
			throw new \Exception('Customer of pass #'.$e['id'].' not found in its structure');
		}

		$eSale = new \selling\Sale([
			'structure' => $eStructure,
			'customer' => $eCustomer,
			'profile' => \selling\Sale::SALE,
		]);

		$fw = new \FailWatch();

		$eSale->build(array_values(array_diff(\selling\SaleLib::getPropertiesCreate()($eSale), ['customer'])), [
			'deliveredAt' => $date,
			'preparationStatus' => \selling\Sale::DELIVERED,
		], new \PropertyList('create'));

		$fw->validate(onKo: fn() => Pass::model()->rollBack());

		// La souscription n'a ni remise ni frais de livraison (`buildSale()`) : son avoir n'en reprend pas
		$eSale->merge([
			'duplicateOf' => $e['sale'],
			'pass' => $e,
			'eOffer' => $e['offer'],
			'discountPercent' => 0,
			'discountValue' => 0.0,
			'shipping' => NULL,
			'shippingVatRate' => NULL,
			'cItemCreate' => new \Collection(),
		]);

		// L'avoir corrige la vente de la souscription sous son régime, et non sous celui que le client ou la structure ont
		// pris depuis : son type et ses taxes, d'où se lisent ses prix, son assujettissement et son application de la TVA,
		// d'où se lit le code de ses articles. L'avoir ordinaire, copie de la vente qu'il corrige, les tient d'elle
		// (`\selling\SaleLib::getClone()`). Ses articles se calculent avant qu'il s'écrive
		// (`\selling\SaleLib::acceptCreditNoteRemaining()`)
		$properties = ['type', 'taxes', 'hasVat', 'vatApplication'];

		$eSaleOrigin = \selling\Sale::model()
			->select([...$properties, 'invoice'])
			->whereId($e['sale'])
			->get();

		$eSale->merge($eSaleOrigin->extracts($properties));

		$cItemOrigin = \selling\Item::model()
			->select(['product', 'vatRate', 'accountNumber'])
			->whereSale($e['sale'])
			->whereIngredientOf(NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($rates as $rate => $amount) {

			$eSale['cItemCreate'][] = new \selling\Item([
				'sale' => $eSale,
				'structure' => $eStructure,
				'name' => $eProduct['name'],
				'product' => $eProduct,
				'unitPrice' => $amount,
				'unitPriceInitial' => NULL,
				'number' => 1,
				'price' => NULL,
				'vatRate' => (float)$rate,
				'accountNumber' => self::getRefundAccountNumber($cItemOrigin, $eProduct, (float)$rate),
				'organic' => \selling\Item::NO,
				'qualities' => new \Set(),
				'locked' => \selling\Item::PRICE,
				'packaging' => NULL,
				'discountable' => FALSE,
			]);

		}

		$fw = new \FailWatch();

		\selling\SaleLib::creditNote($eSale);

		$fw->validate(onKo: fn() => Pass::model()->rollBack());

		// `creditNote()` ne lève pas sur un refus : il referme sa transaction sans rien écrire
		if($eSale->exists() === FALSE) {
			Pass::model()->rollBack();
			throw new \Exception('Credit note of pass #'.$e['id'].' not created');
		}

		// La ventilation de l'avoir naît du recalcul de sa vente, que `creditNote()` ne rend pas : la règle la relit en base,
		// et la facture relit d'elle-même la vente que la règle a réécrite (`buildInvoice()`)
		$eSaleCredit = \selling\Sale::model()
			->select(['id', 'taxes', 'duplicateOf', 'pass', 'vatByRate'])
			->whereId($eSale['id'])
			->get();

		self::updateCreditNoteVat($eSaleCredit);

		if($eSaleOrigin['invoice']->notEmpty()) {
			self::invoiceCreditNote($e, $eSale, $date);
		}

		return $eSale;

	}

	/**
	 * La facture d'avoir de l'avoir de livraisons `$eSaleCredit`, datée de `$date`, dont elle reprend les prix nets et la
	 * taxe. La souscription a sa facture finale, que celle-ci corrige. Un refus défait la transaction de l'appelant.
	 */
	private static function invoiceCreditNote(Pass $e, \selling\Sale $eSaleCredit, string $date): void {

		$fw = new \FailWatch();

		$eInvoice = self::buildInvoice(\structure\StructureLib::getById($e['structure']['id']), $e['customer'], $eSaleCredit, $date);

		$fw->validate(onKo: fn() => Pass::model()->rollBack());

		// Un avoir ne demande aucun règlement au client (décidé le 2026-12-10)
		$eInvoice->merge([
			'dueDate' => NULL,
			'paymentCondition' => NULL,
		]);

		\selling\InvoiceLib::create($eInvoice);

		$fw->validate(onKo: fn() => Pass::model()->rollBack());

		// `create()` ne lève pas sur un refus : elle referme sa transaction sans rien écrire
		if($eInvoice->exists() === FALSE) {
			Pass::model()->rollBack();
			throw new \Exception('Credit note #'.$eSaleCredit['id'].' of pass #'.$e['id'].' not invoiced');
		}

	}

	// La date du dernier avoir de livraisons de la souscription, NULL sans avoir : son remboursement ne la précède pas
	public static function getLastCreditNoteDate(Pass $e): ?string {

		return \selling\SaleLib::whereCreditNote(\selling\Sale::model(), 'm')
			->whereDuplicateOf($e['sale'])
			->wherePass($e)
			->getValue(new \Sql('MAX(m1.deliveredAt)'));

	}

	/**
	 * « Noter le remboursement » du trop-perçu, l'abonnement résilié ou en cours : des règlements négatifs dont la somme
	 * est le trop-perçu relu sous les verrous, avec le mode et la date de `$ePayment` (`addRefunds()`).
	 * `$amountSeen` est le montant du panneau, en centimes, NULL pour un appelant sans écran (`isRefundChanged()`).
	 * Rend FALSE, le refus levé, quand il ne reste rien à rembourser ou que le trop-perçu n'est plus celui du panneau.
	 */
	public static function refundOverpaid(Pass $e, \payment\Payment $ePayment, ?int $amountSeen = NULL): bool {

		$ePayment->expects(['method', 'paidAt']);

		Pass::model()->beginTransaction();

		try {

			$ePass = Pass::model()
				->select(Pass::getSelection())
				->whereId($e)
				->getForUpdate();

			$eSale = \selling\Sale::model()
				->select(\selling\Sale::getSelection())
				->whereId($ePass['sale'])
				->getForUpdate();

			$ePass['overpaid'] = PaymentLib::getOverpaid($ePass, $eSale);

			if($ePass->acceptRefund() === FALSE) {
				Pass::model()->commit();
				Pass::fail('refund');
				return FALSE;
			}

			if(self::isRefundChanged($ePass['overpaid'], $amountSeen)) {
				Pass::model()->commit();
				Pass::fail('refund.changed');
				return FALSE;
			}

			self::addRefunds($ePass, $eSale, $ePayment, $ePass['overpaid']);

		}
		catch(\Throwable $exception) {

			// Un remboursement noté sur une partie des pièces seulement ne reste pas, et l'appelant reçoit l'exception sans
			// transaction ouverte
			Pass::model()->rollBack();
			throw $exception;

		}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * Le remboursement à noter diffère-t-il de celui que le panneau annonçait ? Un règlement arrivé entre l'ouverture du
	 * panneau et sa confirmation le change, et le producteur n'a rendu au client que ce qu'il a lu : noter l'autre montant
	 * laisserait une somme rendue à tort, ou due que plus aucun écran ne dirait. `$amountSeen` vient du client : il se
	 * compare, en centimes et sous les verrous de l'appelant, et ne s'écrit jamais. « Payé » sur un avoir le compare de même
	 * (`\payment\PaymentTransactionLib::updatePaid()`).
	 */
	public static function isRefundChanged(float $refund, ?int $amountSeen): bool {

		return (
			$amountSeen !== NULL and
			(int)round($refund * 100) !== $amountSeen
		);

	}

	/**
	 * Note `$overpaid` rendu au client, avec le mode et la date de `$ePayment` : sur les avoirs de livraisons qui le
	 * fondent, du plus ancien au plus récent, chacun à concurrence de ce qui n'y est pas encore rendu, puis sur la
	 * souscription pour ce qu'aucun avoir ne fonde, un encaissement arrivé après la résiliation. La facture d'une vente
	 * porte ses règlements, la vente elle-même quand elle n'en a pas. Sous les verrous de l'abonnement et de sa vente.
	 */
	private static function addRefunds(Pass $ePass, \selling\Sale $eSale, \payment\Payment $ePayment, float $overpaid): void {

		$getPayable = fn(\selling\Sale $e): \selling\Sale|\selling\Invoice => $e['invoice']->notEmpty() ?
			\selling\InvoiceLib::getById($e['invoice']['id']) :
			\selling\SaleLib::getById($e['id']);

		$remaining = $overpaid;

		foreach(PaymentLib::getCreditNotesRefund($eSale, $overpaid) as $eSaleCredit) {

			if($eSaleCredit['refund'] <= 0.0) {
				continue;
			}

			self::addRefund($getPayable($eSaleCredit), $ePass, $ePayment, $eSaleCredit['refund']);
			$remaining = round($remaining - $eSaleCredit['refund'], 2);

		}

		if($remaining > 0.0) {
			self::addRefund($getPayable($eSale), $ePass, $ePayment, $remaining);
		}

	}

	private static function addRefund(\selling\Sale|\selling\Invoice $eElement, Pass $ePass, \payment\Payment $ePayment, float $amount): void {

		$ePaymentRefund = new \payment\Payment([
			'method' => $ePayment['method'],
			'paidAt' => $ePayment['paidAt'],
			'structure' => $ePass['structure'],
			'amountIncludingVat' => -$amount,
			'status' => \payment\Payment::PAID,
		]);

		if(
			$eElement instanceof \selling\Invoice and
			$eElement['invoicing']->notEmpty()
		) {

			// Une facture envoyée à la plateforme agréée porte ses règlements par sa facture électronique
			// (`PaymentTransactionLib::associateInvoicing()`), comme un rapprochement y pose le sien (`\bank\ReconciliationLib::create()`),
			// et y déclare le remboursement en encaissement négatif (fr:212). La déclaration ne part qu'au commit de
			// `refundOverpaid()` : une pièce suivante qui échoue défait tout le remboursement, déclarations comprises
			$eInvoicing = \invoicing\InvoicingLib::getById($eElement['invoicing']);

			$ePaymentRefund['invoicing'] = $eInvoicing;
			$ePaymentRefund['invoice'] = $eElement;
			\payment\PaymentTransactionLib::addCollection($eInvoicing, new \Collection([$ePaymentRefund]));

			if($eInvoicing->acceptCashed()) {
				\invoicing\EventLib::addCashEventByPayment($ePaymentRefund, $eInvoicing, afterCommit: TRUE);
			}

		} else {

			// Une facture qui n'est pas encore à la plateforme emporte à son envoi tous ses règlements, remboursement compris
			\payment\PaymentTransactionLib::addCollection($eElement, new \Collection([$ePaymentRefund]));

		}

	}

	/**
	 * Résilié sans motif par l'annulation de sa dernière livraison à faire, aucune n'ayant été faite (`DeliveryLib::cancel()`) :
	 * `updateStatus()` le dit ensuite résilié, et non terminé. Sous le verrou de l'abonnement.
	 */
	public static function updateCanceled(Pass $e): void {

		$e->merge([
			'canceledAt' => new \Sql('NOW()'),
			'canceledBy' => \user\ConnectionLib::getOnline(),
		]);

		Pass::model()
			->select(['canceledAt', 'canceledBy'])
			->update($e);

	}

	/**
	 * Un abonnement n'a plus de livraison à faire : il passe à terminé, ou à résilié quand sa résiliation attendait sa
	 * dernière livraison prise (`cancel()`), et revient en cours si l'une est remise à livrer. Résilié, il ne revient en
	 * cours que par `DeliveryLib::undo()`, seul appelant à passer `$undo`, que `Delivery::acceptUndoCanceled()` n'ouvre
	 * que sur la livraison dont le marquage l'a clos ; `canceledAt` reste, et la livraison refaite le ramène à résilié.
	 */
	public static function updateStatus(Pass $e, bool $undo = FALSE): void {

		$planned = Delivery::model()
			->wherePass($e)
			->whereStatus(Delivery::PLANNED)
			->count();

		if($planned > 0) {
			$status = Pass::ACTIVE;
		} else {

			$canceled = Pass::model()
				->whereId($e)
				->whereCanceledAt('!=', NULL)
				->exists();

			$status = $canceled ? Pass::CANCELED : Pass::CLOSED;

		}

		// Seule la remise rouvre un résilié : marquer livrée une livraison qu'il garde ne le fait pas revenir en cours
		// (`DeliveryLib::done()`)
		Pass::model()
			->whereStatus('IN', match($status) {
				Pass::ACTIVE => $undo ? [Pass::ACTIVE, Pass::CLOSED, Pass::CANCELED] : [Pass::ACTIVE, Pass::CLOSED],
				Pass::CLOSED, Pass::CANCELED => [Pass::ACTIVE, Pass::CLOSED]
			})
			->update($e, ['status' => $status]);

	}

	public static function updateCustomer(\selling\Customer $eCustomerFrom, \selling\Customer $eCustomerTo): void {

		Pass::model()
			->whereCustomer($eCustomerFrom)
			->whereStructure($eCustomerFrom['structure'])
			->update(['customer' => $eCustomerTo]);

	}

	// Un abonnement en cours ferme l'interrupteur des abonnements : ce qui est souscrit se sert jusqu'au bout.
	public static function hasActive(\structure\Structure $eStructure): bool {

		return Pass::model()
			->whereStructure($eStructure)
			->whereStatus(Pass::ACTIVE)
			->exists();

	}

	/**
	 * Un abonnement du client a encore des livraisons à faire. Le statut le dit, résiliation comprise : `cancel()` laisse
	 * en cours l'abonnement qui garde des livraisons, `updateStatus()` ne le clôt qu'à la dernière et le rouvre quand une
	 * livraison est remise à livrer, résilié compris. Terminé ou résilié, il n'est donc pas lu ici :
	 * `Delivery::acceptUndo()` refuse de le rouvrir pour un client devenu pro.
	 */
	public static function hasActiveByCustomer(\selling\Customer $eCustomer): bool {

		return Pass::model()
			->whereCustomer($eCustomer)
			->whereStatus(Pass::ACTIVE)
			->exists();

	}

	/**
	 * Les clients de la liste dont la cagnotte règle encore un abonnement, qui ne se désactive donc pas
	 * (`\payment\WalletLib::disable()`) : abonnés à une offre réglée par la cagnotte, ils y ont un abonnement qui a encore
	 * des livraisons à faire, au sens de `hasActiveByCustomer()`, ou qui, clos ou résilié, doit encore des parts, le prix
	 * des livraisons faites dépassant le réglé de la souscription, comme dans `debitWallet()`. Les clients de la liste sont
	 * ceux d'une seule structure, qui borne les abonnements et les règlements.
	 *
	 * @return int[] leurs identifiants
	 */
	public static function getCustomersWalletHeld(\Collection $cCustomer): array {

		if($cCustomer->empty()) {
			return [];
		}

		$eStructure = $cCustomer->first()['structure'];

		$cPass = Pass::model()
			->select(['id', 'customer', 'sale', 'price', 'deliveries', 'status'])
			->whereStructure($eStructure)
			->whereCustomer('IN', $cCustomer)
			->whereOffer('IN', new OfferModel()
				->select('id')
				->whereStructure($eStructure)
				->wherePaymentMode(Offer::WALLET)
				->getSql())
			->getCollection();

		$cPassEnded = $cPass->find(fn(Pass $ePass) => $ePass['status'] !== Pass::ACTIVE);

		$paid = $cPassEnded->empty() ? [] : \payment\Payment::model()
			->select(['sale', 'total' => new \Sql('SUM(amountIncludingVat)', 'float')])
			->whereStructure($eStructure)
			->whereSale('IN', $cPassEnded->getColumnCollection('sale'))
			->whereStatus(\payment\Payment::PAID)
			->group('sale')
			->getCollection(index: 'sale')
			->makeArray(fn(\payment\Payment $ePayment) => round($ePayment['total'], 2), preserveKeys: TRUE);

		// Les positions faites de chaque abonnement clos ou résilié, dont les parts se lisent comme au débit
		$positionsDone = [];

		if($cPassEnded->notEmpty()) {

			foreach(Delivery::model()
				->select(['pass', 'position'])
				->whereStructure($eStructure)
				->wherePass('IN', $cPassEnded)
				->whereStatus(Delivery::DONE)
				->sort(['position' => SORT_ASC])
				->getCollection() as $eDelivery) {
				$positionsDone[$eDelivery['pass']['id']][] = $eDelivery['position'];
			}

		}

		$customers = [];

		foreach($cPass as $ePass) {

			if(
				$ePass['status'] === Pass::ACTIVE or
				round(DeliveryLib::getCumulatedByPositions($ePass, $positionsDone[$ePass['id']] ?? []) - ($paid[$ePass['sale']['id']] ?? 0.0), 2) > 0.0
			) {
				$customers[] = $ePass['customer']['id'];
			}

		}

		return array_values(array_unique($customers));

	}

	public static function isWalletHeldByCustomer(\selling\Customer $eCustomer): bool {
		return (self::getCustomersWalletHeld(new \Collection([$eCustomer])) !== []);
	}

	/**
	 * `passWalletHeld` sur chaque client de la liste (`getCustomersWalletHeld()`) : ce que lit
	 * `\selling\Customer::acceptDisableWalletPass()` pour offrir ou non « Désactiver la cagnotte ».
	 */
	public static function fillWalletHeld(\Collection $cCustomer): void {

		$customers = self::getCustomersWalletHeld($cCustomer);

		foreach($cCustomer as $eCustomer) {
			$eCustomer['passWalletHeld'] = in_array($eCustomer['id'], $customers);
		}

	}

	/**
	 * Un abonnement qui contient le produit a encore des livraisons à faire, au sens de `hasActiveByCustomer()`.
	 */
	public static function hasActiveByProduct(\product\Product $eProduct): bool {

		$eProduct->expects(['structure']);

		return PassProduct::model()
			->join(Pass::model(), 'm1.pass = m2.id')
			->where('m1.structure', $eProduct['structure'])
			->where('m1.product', $eProduct)
			->where('m2.status', Pass::ACTIVE)
			->exists();

	}

	/**
	 * La souscription en ligne d'un client à une offre vendue par une boutique : la vente au panier, sans date de la
	 * boutique, que la carte paie (`createCardPayment()`) et dont l'avis de paiement fait naître l'abonnement
	 * (`subscribeFromSale()`), ou que le client confirme sans carte (`confirmBasket()`). Le client n'en a qu'une par offre
	 * et par boutique.
	 */
	public static function getBasket(Offer $eOffer, \shop\Shop $eShop, \selling\Customer $eCustomer): \selling\Sale {

		if($eCustomer->empty()) {
			return new \selling\Sale();
		}

		return self::whereFromShop($eOffer, $eShop, $eCustomer)
			->wherePreparationStatus(\selling\Sale::BASKET)
			->get();

	}

	// La dernière souscription en ligne du client à l'offre `$offer` de la structure de la boutique, au panier, expirée ou
	// confirmée, et avec `$withCanceled` annulée
	public static function getLastFromShop(int $offer, \shop\Shop $eShop, \selling\Customer $eCustomer, bool $withCanceled = FALSE): \selling\Sale {

		$eOffer = Offer::model()
			->select(['id', 'structure', 'product'])
			->whereId($offer)
			->whereStructure($eShop['structure'])
			->get();

		if(
			$eOffer->empty() or
			$eCustomer->empty()
		) {
			return new \selling\Sale();
		}

		return self::whereFromShop($eOffer, $eShop, $eCustomer)
			->wherePreparationStatus('IN', $withCanceled ?
				[\selling\Sale::BASKET, \selling\Sale::EXPIRED, \selling\Sale::CONFIRMED, \selling\Sale::DELIVERED, \selling\Sale::CANCELED] :
				[\selling\Sale::BASKET, \selling\Sale::EXPIRED, \selling\Sale::CONFIRMED, \selling\Sale::DELIVERED])
			->get();

	}

	// Les ventes de la boutique sans date qui portent le produit de l'offre, la dernière d'abord
	private static function whereFromShop(Offer $eOffer, \shop\Shop $eShop, \selling\Customer $eCustomer): \selling\SaleModel {

		$eOffer->expects(['structure', 'product']);

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereStructure($eOffer['structure'])
			->whereShop($eShop)
			->whereShopDate(NULL)
			->whereCustomer($eCustomer)
			->where(new \selling\ItemModel()
				->where('s1.sale', new \Sql('m1.id'))
				->where('s1.product', $eOffer['product'])
				->existsSql())
			->sort(['id' => SORT_DESC]);

	}

	/**
	 * Le panier de la souscription en ligne, `$e` construit avec son offre, son client et sa première livraison. Un
	 * second envoi annule le panier en cours du client pour cette offre, sous son verrou, et rend une vente vide quand une
	 * page de carte ouverte sur lui a été payée : l'avis fera naître l'abonnement.
	 */
	public static function createBasket(Pass $e, \shop\Shop $eShop, \shop\Point $ePoint, \user\User $eUser): \selling\Sale {

		$e->expects(['structure', 'offer' => ['product'], 'customer', 'startAt']);

		$dates = $e['offer']->isCount() ? [] : OfferLib::getDates($e['offer'], $e['startAt']);
		$e['deliveries'] = $e['offer']->isCount() ? $e['offer']['deliveries'] : count($dates);
		$e['price'] = OfferLib::getProratedPrice($e['offer'], $e['deliveries']);

		// Le dernier produit prend le reste de l'arrondi (`getTotals()`) : lu dans un autre ordre que celui où `checkBasket()`
		// le relira, un contenu inchangé porterait d'autres parts à un centime près
		$e['offer']['cOfferProduct'] = OfferProductLib::getByOffer($e['offer']);

		$cPassProduct = self::buildProducts($e);
		$e['totals'] = self::getTotals($e, $cPassProduct);

		// Au panier, la vente est datée de la première livraison choisie, que `Pass::build()` a déjà prise parmi les
		// dates de l'offre : le sens qu'a `deliveredAt` sur un panier de la boutique. Le statut BASKET, que `build()`
		// refuse à une création, se pose ensuite avec la boutique, comme `\shop\SaleLib::createForShop()`
		$eSale = self::buildSale($e, $cPassProduct, [
			'deliveredAt' => $e['startAt'] ?? \Clock::date(),
		]);

		$eSale->merge([
			'shop' => $eShop,
			'shopDate' => new \shop\Date(),
			'shopShared' => FALSE,
			'shopPoint' => $ePoint,
			'preparationStatus' => \selling\Sale::BASKET,
		]);

		$properties = [];

		if(
			$ePoint->empty() or
			$ePoint['type'] === \shop\Point::HOME
		) {
			$eUser->copyDeliveryAddress($eSale, $properties);
		}

		\selling\Sale::model()->beginTransaction();

			try {

				// Le verrou de la fiche client sérialise deux envois simultanés : le second relit le panier du premier
				\selling\Customer::model()
					->select(['id'])
					->whereId($e['customer'])
					->getForUpdate();

				$eSaleBasket = self::getBasket($e['offer'], $eShop, $e['customer']);

				if($eSaleBasket->notEmpty()) {

					// Le verrou et la relecture de `\shop\SaleLib::createPaymentLocked()` : une page payée garde la vente
					$eSaleLocked = \selling\Sale::model()
						->select(['preparationStatus', 'paymentStatus'])
						->whereId($eSaleBasket)
						->getForUpdate();

					if($eSaleLocked['preparationStatus'] === \selling\Sale::BASKET) {

						if(
							$eSaleLocked['paymentStatus'] === \selling\Sale::PAID or
							\shop\SaleLib::releasePayments($eSaleBasket) === FALSE
						) {
							\selling\Sale::model()->commit();
							return new \selling\Sale();
						}

						\selling\SaleLib::updatePreparationStatus($eSaleBasket, \selling\Sale::CANCELED);

					}

				}

				\selling\SaleLib::create($eSale);

			} catch(\Throwable $exception) {

				\selling\Sale::model()->rollBack();

				throw $exception;

			}

		\selling\Sale::model()->commit();

		return $eSale;

	}

	/**
	 * Les modes de règlement que la souscription au panier `$eSale` propose à son client, ceux d'une commande de la
	 * boutique au même point (`\shop\ShopLib::getPaymentsForSale()`) sans la cagnotte ni la carte d'un autre prestataire
	 * que Stripe, puis le minimum de la carte quand la vente est dessous. Le règlement auprès du producteur est
	 * `Offer::DIRECT`, seul mode d'une boutique qui ne demande pas le règlement à la commande.
	 *
	 * @param \shop\Shop $eShop La boutique avec ses points (`ccPoint`)
	 */
	public static function getShopPayments(\shop\Shop $eShop, \selling\Sale $eSale): array {

		$eShop->expects(['hasPayment', 'structure', 'ccPoint']);
		$eSale->expects(['shopPoint', 'customer', 'priceIncludingVat']);

		if($eShop['hasPayment'] === FALSE) {
			return [[Offer::DIRECT], NULL];
		}

		[$payments, $amountMin] = \shop\ShopLib::getPaymentsForSale(
			$eShop,
			$eShop['ccPoint']->find(fn(\shop\Point $ePoint) => $eSale['shopPoint']->is($ePoint), depth: 2, limit: 1, default: new \shop\Point()),
			$eSale
		);

		if(
			(
				in_array(\payment\MethodLib::ONLINE_CARD, $payments, TRUE) or
				$amountMin !== NULL
			) and
			\payment\ConfigurationLib::getCardPartner($eShop['structure']) !== \payment\Configuration::STRIPE
		) {
			$payments = array_filter($payments, fn(?string $payment) => $payment !== \payment\MethodLib::ONLINE_CARD);
			$amountMin = NULL;
		}

		$payments = array_filter($payments, fn(?string $payment) => $payment !== \payment\MethodLib::WALLET);

		return [
			array_values(array_map(fn(?string $payment) => $payment ?? Offer::DIRECT, $payments)),
			$amountMin
		];

	}

	/**
	 * Tient la vente au panier sous son verrou, dans la transaction de l'appelant, et ferme les pages de carte ouvertes sur
	 * elle. FALSE quand elle a quitté le panier ou qu'une page a été payée : la confirmation dit au client où elle en est.
	 */
	private static function lockBasket(\selling\Sale $eSale): bool {

		$eSaleLocked = \selling\Sale::model()
			->select(['preparationStatus', 'paymentStatus'])
			->whereId($eSale)
			->getForUpdate();

		return (
			$eSaleLocked['preparationStatus'] === \selling\Sale::BASKET and
			$eSaleLocked['paymentStatus'] !== \selling\Sale::PAID and
			\shop\SaleLib::releasePayments($eSale)
		);

	}

	/**
	 * Ce qui ferme une souscription au panier tant que l'argent n'est pas reçu, jugé ici pour la page de carte comme pour la
	 * confirmation sans carte : un client désactivé depuis le panier, ou qui n'est plus un particulier
	 * (`getShopCustomerRefusal()`) ; un abonnement du client à l'offre qui court déjà, né du producteur, du lien ou d'une autre
	 * boutique depuis le panier ; une première livraison fermée depuis, ou qui n'est plus au moins le lendemain et après la
	 * dernière livraison du client (`OfferLib::getPublicStarts()`) ; un prix qui n'est plus celui de l'offre pour les
	 * livraisons qui en suivent, ou qui se partage autrement entre les taux de son contenu (`isContentChanged()`). Un contenu
	 * changé au même partage reste ouvert : la vente ne garde pas le contenu lu par le client.
	 *
	 * Pose sur l'offre le contenu relu, que l'abonnement fige à sa naissance. FALSE avec son refus posé quand la souscription
	 * est fermée.
	 */
	private static function checkBasket(\selling\Sale $eSale, Offer $eOffer): bool {

		// Lue sans verrou : `createBasket()` tient la fiche puis la vente, que l'appelant tient déjà
		$refusal = self::getShopCustomerRefusal(\selling\CustomerLib::getById($eSale['customer']['id'], ['type', 'destination', 'status']));

		if($refusal !== NULL) {
			return \Fail::log($refusal, ['structure' => $eSale['structure'], 'shop' => $eSale['shop']]);
		}

		if(self::checkOnline($eOffer, $eSale['customer'], $eSale['deliveredAt']) === FALSE) {
			return FALSE;
		}

		$deliveries = $eOffer->isCount() ? $eOffer['deliveries'] : count(OfferLib::getDates($eOffer, $eSale['deliveredAt']));

		$eOffer['cOfferProduct'] = OfferProductLib::getByOffer($eOffer);

		if(
			round(OfferLib::getProratedPrice($eOffer, $deliveries), 2) !== round($eSale['priceIncludingVat'], 2) or
			self::isContentChanged($eSale, $eOffer, \selling\ItemLib::getBySale($eSale))
		) {
			return Pass::fail('offer.changed');
		}

		return TRUE;

	}

	/**
	 * Ce qui ferme une souscription en ligne, en boutique comme par le lien : un abonnement à l'offre qui court déjà, que le
	 * client d'un compte sans fiche ne peut pas avoir, une offre sans date après sa dernière livraison, ou une première
	 * livraison que l'offre ne lui propose plus (`fillPublicByCustomer()`). FALSE avec son refus posé.
	 */
	private static function checkOnline(Offer $eOffer, \selling\Customer $eCustomer, ?string $startAt): bool {

		$refusal = $eCustomer->empty() ? NULL : self::getRunningRefusal($eOffer, $eCustomer);

		if($refusal !== NULL) {
			return Pass::fail(Pass::getShopRefusal($refusal));
		}

		if($eOffer->isCount()) {
			return TRUE;
		}

		$after = self::getLastDateByCustomer($eOffer, $eCustomer);
		$starts = OfferLib::getPublicStarts($eOffer, $after);

		if(in_array($startAt, $starts, TRUE)) {
			return TRUE;
		}

		if($starts === [] and $eOffer->hasPublicStart()) {
			return Pass::fail(Pass::getShopRefusal('last'), ['date' => $after]);
		}

		return Pass::fail('startAt.closed');

	}

	/**
	 * Le contenu de l'offre ne partage plus le prix de la vente entre les taux comme ses lignes `$cItem` le font : un produit
	 * a changé de prix ou de taux, ou un autre le remplace. L'abonnement figerait ce contenu à sa naissance, et chaque
	 * livraison annulée rendrait des taux que le client n'a pas payés (`getRefundGap()`).
	 */
	private static function isContentChanged(\selling\Sale $eSale, Offer $eOffer, \Collection $cItem): bool {

		$e = new Pass([
			'structure' => $eSale['structure'],
			'offer' => $eOffer,
			'price' => $eSale['priceIncludingVat'],
		]);

		$cPassProduct = self::buildProducts($e);
		$rates = self::getTotalsByRate($eSale['hasVat'], $cPassProduct, self::getTotals($e, $cPassProduct));

		foreach($cItem as $eItem) {
			$key = (string)(float)$eItem['vatRate'];
			$rates[$key] = round(($rates[$key] ?? 0.0) - $eItem['price'], 2);
		}

		return array_any($rates, fn(float $gap) => $gap !== 0.0);

	}

	/**
	 * La page de carte Stripe du panier de la souscription en ligne, au type `pass` que lit `ShopObserverLib::salePaid()`,
	 * pour tout l'abonnement en une fois. Rend NULL quand la vente a quitté le panier ou qu'une page ouverte sur elle a été
	 * payée, et NULL avec un refus quand la souscription est fermée (`checkBasket()`).
	 */
	public static function createCardPayment(\selling\Sale $eSale, Offer $eOffer, string $successUrl, string $cancelUrl): ?string {

		// Un refus de Stripe marqué pendant la transaction s'annule avec elle, et se marque de nouveau après
		return \payment\PartnerLib::keepRefusal($eSale['structure'], \payment\Link::STRIPE, function() use($eSale, $eOffer, $successUrl, $cancelUrl): ?string {

			\selling\Sale::model()->beginTransaction();

			try {

				// Le refus vient après la fermeture de la page de carte ouverte plus tôt sur ce panier, et se valide avec le
				// règlement qu'elle a retiré : une exception le remettrait sur la vente alors que la page est fermée
				if(
					self::lockBasket($eSale) === FALSE or
					self::checkBasket($eSale, $eOffer) === FALSE
				) {
					\selling\Sale::model()->commit();
					return NULL;
				}

				$eSale['cItem'] = \selling\ItemLib::getBySale($eSale);

				$url = \shop\SaleLib::createCardCheckout($eSale, $successUrl, $cancelUrl, 'pass');

			} catch(\Throwable $exception) {

				\selling\Sale::model()->rollBack();

				throw $exception;

			}

			\selling\Sale::model()->commit();

			return $url;

		});

	}

	/**
	 * La souscription en ligne que le client confirme sans carte, réglée par virement ou directement avec le producteur
	 * (`$payment`), en `$number` échéances, le nombre que sa page de règlement lui a montré : l'abonnement nait sans
	 * facture, le client et le producteur sont prévenus. Rend un abonnement vide quand la vente a quitté le panier ou qu'une
	 * page de carte ouverte sur elle a été payée, et vide avec un refus quand la souscription est fermée. Lève
	 * `PartnerCheckoutUnknownException` quand Stripe ne dit pas si une page a été payée.
	 *
	 * Deux transactions, pour ne pas tenir l'offre pendant que Stripe répond : la première ferme les pages de carte de la
	 * vente, la seconde rejuge tout et fait naitre l'abonnement (`subscribeFromBasket()`). Une page de carte ouverte entre les
	 * deux se voit à son règlement : rien n'est écrit, et la confirmation reprend au début pour la fermer. `$retry` borne à
	 * une cette reprise, comme `\shop\SaleLib::attemptPayment()`.
	 */
	public static function confirmBasket(\selling\Sale $eSale, Offer $eOffer, string $payment, int $number, bool $retry = TRUE): Pass {

		// Un refus de Stripe marqué pendant la transaction s'annule avec elle, et se marque de nouveau après
		$cPayment = \payment\PartnerLib::keepRefusal($eSale['structure'], \payment\Link::STRIPE, function() use($eSale): ?\Collection {

			\selling\Sale::model()->beginTransaction();

			try {

				// Les règlements qui restent se lisent sous le verrou : lus après lui, ils compteraient ceux d'une page de carte
				// ouverte depuis, que la seconde transaction tiendrait pour fermée
				$cPayment = self::lockBasket($eSale) ? \payment\PaymentTransactionLib::getAll($eSale) : NULL;

			} catch(\Throwable $exception) {

				\selling\Sale::model()->rollBack();

				throw $exception;

			}

			\selling\Sale::model()->commit();

			return $cPayment;

		});

		if($cPayment === NULL) {
			return new Pass();
		}

		$e = new Pass([
			'structure' => $eSale['structure'],
			'offer' => $eOffer,
			'customer' => $eSale['customer'],
			'sale' => $eSale,
			// Lus par `fillPaymentWay()`
			'status' => Pass::ACTIVE,
			'cardExternalId' => NULL,
			'cardStoppedAt' => NULL,
		]);

		if(self::subscribeFromBasket($e, $payment, $number, $cPayment) === FALSE) {

			if($retry === FALSE) {
				throw new \Exception('Payments of sale #'.$eSale['id'].' changed twice while confirming a pass');
			}

			return self::confirmBasket($eSale, $eOffer, $payment, $number, retry: FALSE);

		}

		if($e->exists() === FALSE) {
			return new Pass();
		}

		self::announce($e, $eSale);

		return $e;

	}

	/**
	 * L'abonnement `$e`, construit sur sa vente au panier et son offre, né dans la transaction qui les tient toutes deux,
	 * l'offre d'abord comme dans `subscribe()`. Tout se juge sur l'offre et la vente relues sous leur verrou, et rien ne
	 * s'écrit quand la vente a quitté le panier ou qu'un refus est posé. FALSE quand la vente porte d'autres règlements que
	 * `$cPaymentRead`, dont les pages n'ont pas été fermées.
	 */
	private static function subscribeFromBasket(Pass $e, string $payment, int $number, \Collection $cPaymentRead): bool {

		$eOffer = $e['offer'];
		$eSale = $e['sale'];

		Pass::model()->beginTransaction();

		try {

			$exists = self::reloadOfferForUpdate($eOffer);

			\selling\Sale::model()->reloadForUpdate($eSale, ['preparationStatus', 'paymentStatus', 'priceIncludingVat', 'deliveredAt']);

			if(
				$eSale['preparationStatus'] !== \selling\Sale::BASKET or
				$eSale['paymentStatus'] === \selling\Sale::PAID
			) {
				Pass::model()->commit();
				return TRUE;
			}

			if(\payment\PaymentTransactionLib::getAll($eSale)->getIds() !== $cPaymentRead->getIds()) {
				Pass::model()->commit();
				return FALSE;
			}

			$accepted = (
				$exists and
				$eOffer['status'] === Offer::ACTIVE and
				$eOffer['sales'] === Offer::OPEN and
				$eOffer->isWallet() === FALSE and
				in_array($eSale['shop']['id'], $eOffer['shops'], TRUE)
			) ? self::checkBasket($eSale, $eOffer) : Pass::fail('offer.unavailable');

			if($accepted === FALSE) {
				Pass::model()->commit();
				return TRUE;
			}

			$dates = self::fillFromSale($e);
			$e['payments'] = PaymentLib::getNumber($eOffer, $e['deliveries'], $e['price']);

			if($e['payments'] !== $number) {
				Pass::fail('payments.changed');
				Pass::model()->commit();
				return TRUE;
			}

			// Le règlement attendu se note comme celui d'une commande (`\shop\SaleLib::createDirectPayment()`), avant que la vente
			// porte son abonnement : la garde d'une souscription ne le juge pas. Réglée avec le producteur, la vente n'en a pas
			if($payment === \payment\MethodLib::TRANSFER) {

				\payment\PaymentTransactionLib::replaceCollection($eSale, new \Collection([
					new \payment\Payment([
						'method' => \payment\MethodLib::getByFqn($eSale['structure'], \payment\MethodLib::TRANSFER),
						'amountIncludingVat' => NULL,
						'status' => \payment\Payment::NOT_PAID,
					])
				]));

			}

			// La vente passe par l'état confirmé, comme celle que la carte paie : la commande reçue s'annonce à cet état
			// (`\shop\SaleLib::emitByStatus()`)
			\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::CONFIRMED);

			self::createFromSale($e, $dates);

		} catch(\Throwable $exception) {

			Pass::model()->rollBack();

			throw $exception;

		}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * L'offre d'une souscription en ligne, relue sous son verrou avec ce que son prix, ses livraisons et ses échéances
	 * demandent. La première requête de la transaction : une lecture simple avant elle figerait l'instantané, et la suite
	 * jugerait l'offre d'avant l'attente. `$properties` s'ajoute à ce qui se relit.
	 */
	private static function reloadOfferForUpdate(Offer $eOffer, array $properties = []): bool {

		return Offer::model()->reloadForUpdate($eOffer, [
			'status', 'sales', 'shops', 'paymentMode', 'payments', 'price',
			'type', 'deliveries', 'frequency', 'weekday', 'dates', 'closedDates',
			'startsStartAt', 'startsEndAt', 'startsDelay',
			...$properties
		]);

	}

	/**
	 * L'abonnement qu'un client souscrit par le lien de l'offre, `$e` construit avec sa structure, son offre, son client et
	 * sa première livraison : il nait à l'envoi, à régler avec le producteur, puis s'annonce. Tout se juge sur l'offre relue
	 * sous son verrou, et rien ne s'écrit quand un refus est posé. `$conditions` est ce que le client a lu avant de s'engager
	 * (`fillConditions()`).
	 */
	public static function subscribeFromLink(Pass $e, array $conditions): void {

		$e->expects(['structure', 'offer' => ['key'], 'customer', 'startAt']);

		$key = $e['offer']['key'];

		Pass::model()->beginTransaction();

		try {

			if(
				self::reloadOfferForUpdate($e['offer'], ['key']) and
				$e['offer']['key'] === $key and
				$e['offer']->acceptShare()
			) {
				$e['offer']['cOfferProduct'] = OfferProductLib::getByOffer($e['offer']);
				$accepted = (self::checkLinkCustomer($e['customer']) and self::checkLink($e, $conditions));
			} else {
				$accepted = Pass::fail('offer.unavailable');
			}

			if($accepted) {
				self::subscribe($e);
			}

		} catch(\Throwable $exception) {

			Pass::model()->rollBack();

			throw $exception;

		}

		Pass::model()->commit();

		if($accepted === FALSE) {
			return;
		}

		$e['sale'] = \selling\SaleLib::getById($e['sale']['id']);

		// Lus par `fillPaymentWay()`
		$e->merge([
			'status' => Pass::ACTIVE,
			'cardExternalId' => NULL,
			'cardStoppedAt' => NULL,
		]);

		self::announce($e, $e['sale']);

	}

	// Le client relu sous le verrou de l'offre : désactivé, ou plus un particulier, depuis que la page a lu sa fiche. FALSE avec
	// son refus posé
	private static function checkLinkCustomer(\selling\Customer $eCustomer): bool {

		$eCustomer = \selling\CustomerLib::getById($eCustomer['id'], ['type', 'destination', 'status']);

		$refusal = self::getLinkRefusal($eCustomer, self::getShopCustomerRefusal($eCustomer));

		if($refusal !== NULL) {
			return \Fail::log($refusal);
		}

		return TRUE;

	}

	/**
	 * Ce qui ferme une souscription par le lien une fois le client accepté : `checkOnline()`, ou des conditions qui ne sont
	 * plus `$conditions`, celles que le client a lues. L'envoi la joue avant d'écrire sur le compte et la fiche, puis sous le
	 * verrou de l'offre : seul ce qui change entre les deux laisse une fiche sans abonnement. Pose sur l'abonnement ce que
	 * `subscribe()` écrit. FALSE avec son refus posé.
	 */
	public static function checkLink(Pass $e, array $conditions): bool {

		if(self::checkOnline($e['offer'], $e['customer'], $e['startAt']) === FALSE) {
			return FALSE;
		}

		self::fillConditions($e);

		if($conditions !== $e['conditions']) {
			return Pass::fail('offer.changed');
		}

		return TRUE;

	}

	/**
	 * L'abonnement `$e` tel que son offre et sa première livraison le donnent, à régler avec le producteur : le prix, les
	 * livraisons et les échéances. `conditions` en est ce que la page de règlement poste, et que l'envoi compare à l'offre du
	 * moment (`checkLink()`). Elles ne servent qu'à refuser une page périmée : ce qui s'écrit se recalcule depuis l'offre.
	 *
	 * L'empreinte porte le contenu, les dates des livraisons, et les dates et montants des échéances. Un produit y entre par
	 * son identifiant et sa quantité : un nom corrigé ou des lignes rangées autrement ne changent pas ce que le client a
	 * accepté.
	 */
	public static function fillConditions(Pass $e): void {

		$e->expects(['structure', 'offer' => ['cOfferProduct'], 'startAt']);

		$eOffer = $e['offer'];

		$dates = $eOffer->isCount() ? [] : OfferLib::getDates($eOffer, $e['startAt']);
		$deliveries = $eOffer->isCount() ? $eOffer['deliveries'] : count($dates);
		$price = round(OfferLib::getProratedPrice($eOffer, $deliveries), 2);

		$e->merge([
			'price' => $price,
			'deliveries' => $deliveries,
			'payments' => PaymentLib::getNumber($eOffer, $deliveries, $price),
			'method' => new \payment\Method(),
			'paidAt' => NULL,
		]);

		$e['cPayment'] = PaymentLib::build($e, $e['payments'], $dates);

		$numbers = [];

		foreach($eOffer['cOfferProduct'] as $eOfferProduct) {
			$numbers[$eOfferProduct['product']['id']] = $eOfferProduct['number'];
		}

		ksort($numbers);

		$e['conditions'] = $e->extracts(['price', 'deliveries', 'payments']) + [
			'fingerprint' => hash('sha256', json_encode([
				$numbers,
				$dates,
				$e['cPayment']->makeArray(fn(Payment $ePayment) => $ePayment->extracts(['dueAt', 'amount'])),
			])),
		];

	}

	// Le dernier abonnement du client à l'offre, que montre la confirmation d'une souscription par le lien
	public static function getLastByCustomer(Offer $eOffer, \selling\Customer $eCustomer): Pass {

		return Pass::model()
			->select(Pass::getSelection())
			->whereOffer($eOffer)
			->whereCustomer($eCustomer)
			->sort(['id' => SORT_DESC])
			->get();

	}

	/**
	 * Le client renonce à sa souscription en ligne : la vente au panier s'annule, sauf si une page de carte ouverte sur
	 * elle a été payée, ou si l'abonnement est déjà né dans un autre onglet. FALSE dans ces cas. Lève
	 * `PartnerCheckoutUnknownException` quand Stripe ne dit pas si la page a été payée : la vente reste au panier, avec son
	 * règlement.
	 */
	public static function cancelBasket(\selling\Sale $eSale): bool {

		\selling\Sale::model()->beginTransaction();

			// Comme dans `createCardPayment()` : la transaction qui porte le verrou ne survit pas à l'erreur, que la page
			// consigne ensuite
			try {

				$eSaleLocked = \selling\Sale::model()
					->select(['preparationStatus', 'paymentStatus', 'pass'])
					->whereId($eSale)
					->getForUpdate();

				if($eSaleLocked['preparationStatus'] !== \selling\Sale::BASKET) {

					\selling\Sale::model()->commit();

					return (
						$eSaleLocked['preparationStatus'] !== \selling\Sale::CONFIRMED and
						$eSaleLocked['pass']->empty()
					);

				}

				if(
					$eSaleLocked['paymentStatus'] === \selling\Sale::PAID or
					\shop\SaleLib::releasePayments($eSale) === FALSE
				) {
					\selling\Sale::model()->commit();
					return FALSE;
				}

				\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::CANCELED);

			} catch(\Throwable $exception) {

				\selling\Sale::model()->rollBack();

				throw $exception;

			}

		\selling\Sale::model()->commit();

		return TRUE;

	}

	/**
	 * Les souscriptions en ligne d'un utilisateur qui attendent sa confirmation, pour son espace client, chacune avec son
	 * offre `eOffer`. Une vente au panier expire une heure après le dernier geste (`\shop\SaleLib::cancelExpired()`) et
	 * quitte alors la liste.
	 */
	public static function getBasketsByUser(\user\User $eUser): \Collection {
		return self::getBaskets($eUser, new \selling\Sale());
	}

	// La souscription en attente `$eSale`, si elle est bien celle d'une fiche de l'utilisateur
	public static function getBasketByUser(\user\User $eUser, \selling\Sale $eSale): \selling\Sale {

		if($eSale->empty()) {
			return new \selling\Sale();
		}

		return self::getBaskets($eUser, $eSale)->first() ?? new \selling\Sale();

	}

	/**
	 * Les ventes au panier des fiches de particulier de l'utilisateur, sans date de boutique, dont le premier article
	 * porte le produit d'une offre de la structure : la vente que porte la souscription en ligne (`createBasket()`),
	 * qu'aucun panier ordinaire de la boutique n'imite. Seules restent celles des structures où le package est ouvert,
	 * que leur page de paiement sert.
	 */
	private static function getBaskets(\user\User $eUser, \selling\Sale $eSale): \Collection {

		if($eUser->empty()) {
			return new \Collection();
		}

		$cSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale, if: $eSale->notEmpty())
			->whereCustomer('IN', \selling\Customer::model()
				->select('id')
				->whereUser($eUser)
				->whereType(\selling\Customer::PRIVATE)
				->getSql())
			->wherePreparationStatus(\selling\Sale::BASKET)
			->whereShop('!=', NULL)
			->whereShopDate(NULL)
			->sort(['id' => SORT_DESC])
			->getCollection(index: 'id')
			->find(fn(\selling\Sale $eSale) => PassSetting::isActive($eSale['structure']));

		if($cSale->empty()) {
			return $cSale;
		}

		$cItem = \selling\Item::model()
			->select(['sale', 'product'])
			->whereSale('IN', $cSale)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$products = [];

		foreach($cItem as $eItem) {
			$products[$eItem['sale']['id']] ??= $eItem['product']['id'];
		}

		$cSale = $cSale->find(fn(\selling\Sale $eSale) => array_key_exists($eSale['id'], $products));

		$cOffer = Offer::model()
			->select(['id', 'structure', 'name', 'type', 'product'])
			->whereProduct('IN', array_values($products))
			->getCollection();

		foreach($cSale as $eSale) {

			$eSale['eOffer'] = $cOffer->find(fn(Offer $eOffer) => (
				$eOffer['structure']->is($eSale['structure']) and
				$eOffer['product']['id'] === $products[$eSale['id']]
			), limit: 1, default: new Offer());

		}

		return $cSale->find(fn(\selling\Sale $eSale) => $eSale['eOffer']->notEmpty());

	}

	/**
	 * L'abonnement, ses produits, ses livraisons et ses échéances (`PaymentLib::build()`, rendues dans `cPayment`), posés sur
	 * la vente qui le porte : la fin commune de la souscription par le producteur (`subscribe()`) et de la souscription en
	 * ligne (`createFromSale()`), dans leur transaction. `$dates`, les dates des livraisons, vides à la demande.
	 */
	private static function createOnSale(Pass $e, \selling\Sale $eSale, \Collection $cPassProduct, array $dates): void {

		parent::create($e);

		\selling\SaleLib::updatePass($eSale, $e);

		foreach($cPassProduct as $ePassProduct) {
			$ePassProduct['pass'] = $e;
			PassProductLib::create($ePassProduct);
		}

		for($position = 1; $position <= $e['deliveries']; $position++) {

			$date = $dates[$position - 1] ?? NULL;

			DeliveryLib::create(new Delivery([
				'pass' => $e,
				'structure' => $e['structure'],
				'position' => $position,
				'date' => $date,
				'dateInitial' => $date,
			]));

		}

		$e['cPayment'] = PaymentLib::build($e, $e['payments'], $dates);

		foreach($e['cPayment'] as $ePayment) {
			$ePayment['pass'] = $e;
			PaymentLib::create($ePayment);
		}

	}

	/**
	 * L'abonnement que fait naître le paiement par carte d'une souscription en ligne, sous le verrou de la vente que tient
	 * `\shop\SaleLib::paymentSucceeded()`. L'argent est reçu : rien ne refuse plus le client (aucun `Pass::fail()`). Une
	 * date fermée depuis le panier passe à la livraison ouverte suivante (`OfferLib::getDates()`), lue sous le verrou de
	 * l'offre que prend aussi la fermeture (`DeliveryLib::closeDate()`). Ce que `checkBasket()` refuserait encore se trace sans
	 * arrêter la naissance : un client désactivé ou qui n'est plus un particulier, un contenu changé, un abonnement déjà en
	 * cours ou livré à cette date ou après, sauf celui ajouté pendant que le paiement attend l'offre, que l'instantané de la
	 * transaction ne montre pas. Le client garde la date qu'il a payée, même s'il reçoit deux paniers le même jour (décidé le
	 * 2026-12-28). Une vente qui n'a pas la forme d'une souscription en ligne, ou dont le règlement ne couvre pas le prix, ne
	 * fait rien naître et se signale avec son client, à rembourser ou à abonner : l'avis a pu être réécrit.
	 *
	 * Le prix et les lignes sont ceux de la vente payée, sans facture tant que le producteur ne la crée pas. La première
	 * livraison est la date que la vente porte depuis le panier, lue avant que la vente passe livrée du jour.
	 *
	 * Rend l'abonnement né, vide quand rien ne naît : seul un abonnement né prévient la structure
	 * (`ShopObserverLib::salePaid()`).
	 */
	public static function subscribeFromSale(\selling\Sale $eSale): Pass {

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale)
			->get();

		$cItem = \selling\ItemLib::getBySale($eSale);

		$paid = round(\payment\PaymentTransactionLib::getAll($eSale)
			->find(fn(\payment\Payment $ePayment) => $ePayment['status'] === \payment\Payment::PAID)
			->sum('amountIncludingVat'), 2);

		$eOffer = $cItem->empty() ? new Offer() : Offer::model()
			->select(Offer::getSelection())
			->whereStructure($eSale['structure'])
			->whereProduct($cItem->first()['product'])
			->get();

		if(
			$eSale['shop']->empty() or
			$eSale['shopDate']->notEmpty() or
			$eSale['pass']->notEmpty() or
			$eSale['paymentStatus'] !== \selling\Sale::PAID or
			$eOffer->empty() or
			$eOffer->isWallet() or
			$cItem->find(fn(\selling\Item $eItem) => $eItem['product']->is($eOffer['product']) === FALSE)->notEmpty() or
			$paid !== round($eSale['priceIncludingVat'], 2)
		) {
			trigger_error('Sale #'.$eSale['id'].' of customer #'.$eSale['customer']['id'].' paid as a pass without a pass to create', E_USER_WARNING);
			return new Pass();
		}

		$e = new Pass([
			'structure' => $eSale['structure'],
			'offer' => $eOffer,
			'customer' => $eSale['customer'],
			'sale' => $eSale,
			'payments' => 1,
			// Lus par `fillPaymentWay()`
			'status' => Pass::ACTIVE,
			'cardExternalId' => NULL,
			'cardStoppedAt' => NULL,
		]);

		Pass::model()->beginTransaction();

			$exists = Offer::model()->reloadForUpdate($eOffer, ['paymentMode', 'type', 'deliveries', 'frequency', 'weekday', 'dates', 'closedDates']);

			// Une offre sans abonné a pu passer à la cagnotte pendant l'attente (`OfferLib::update()`) : chaque livraison annulée
			// d'un abonnement payé par carte y verserait alors un crédit que le client n'a pas déposé
			if($exists === FALSE or $eOffer->isWallet()) {
				trigger_error('Sale #'.$eSale['id'].' of customer #'.$eSale['customer']['id'].' paid as a pass without a pass to create', E_USER_WARNING);
				Pass::model()->commit();
				return new Pass();
			}

			$dates = self::fillFromSale($e);

			if($e['deliveries'] === 0) {
				trigger_error('Sale #'.$eSale['id'].' of customer #'.$eSale['customer']['id'].' paid as a pass without a delivery left', E_USER_WARNING);
				Pass::model()->commit();
				return new Pass();
			}

			$eOffer['cOfferProduct'] = OfferProductLib::getByOffer($eOffer);

			$refusal = self::getShopCustomerRefusal($eSale['customer']);

			if($refusal !== NULL) {
				trigger_error('Sale #'.$eSale['id'].' subscribes customer #'.$eSale['customer']['id'].' despite '.$refusal, E_USER_WARNING);
			}

			if(self::isContentChanged($eSale, $eOffer, $cItem)) {
				trigger_error('Sale #'.$eSale['id'].' subscribes customer #'.$eSale['customer']['id'].' to a changed content of offer #'.$eOffer['id'], E_USER_WARNING);
			}

			// Un nombre de livraisons n'a pas de date qu'un autre abonnement prendrait
			$last = $eOffer->isCount() ? NULL : self::getLastDateByCustomer($eOffer, $eSale['customer']);

			if(
				($last !== NULL and $e['startAt'] <= $last) or
				self::countRunningByCustomer($eOffer, $eSale['customer']) > 0
			) {
				trigger_error('Sale #'.$eSale['id'].' subscribes customer #'.$eSale['customer']['id'].' twice to offer #'.$eOffer['id'].($last === NULL ? '' : ', paid from '.$eSale['deliveredAt'].' with a last delivery on '.$last), E_USER_NOTICE);
			}

			self::createFromSale($e, $dates);

		Pass::model()->commit();

		return $e;

	}

	/**
	 * Le prix, la première livraison et le nombre de livraisons d'une souscription en ligne, lus sur sa vente au panier : la
	 * date qu'elle porte est la première livraison choisie, une date fermée depuis passant à la suivante. Rend les dates des
	 * livraisons, aucune pour une offre au nombre de livraisons.
	 */
	private static function fillFromSale(Pass $e): array {

		$eOffer = $e['offer'];
		$eSale = $e['sale'];

		$e['price'] = $eSale['priceIncludingVat'];

		if($eOffer->isCount()) {
			$e['startAt'] = NULL;
			$e['deliveries'] = $eOffer['deliveries'];
			return [];
		}

		$dates = OfferLib::getDates($eOffer, $eSale['deliveredAt']);

		$e['startAt'] = $dates[0] ?? $eSale['deliveredAt'];
		$e['deliveries'] = count($dates);

		return $dates;

	}

	// La naissance commune aux deux souscriptions en ligne, payée ou à régler, dans leur transaction : la vente livrée du
	// jour, puis l'abonnement posé sur elle. Sa première livraison est lue avant sur la vente (`fillFromSale()`)
	private static function createFromSale(Pass $e, array $dates): void {

		$eSale = $e['sale'];
		$cPassProduct = self::buildProducts($e);

		$eSale['preparationStatus'] = \selling\Sale::DELIVERED;
		$eSale['deliveredAt'] = \Clock::date();

		\selling\SaleLib::update($eSale, ['preparationStatus', 'deliveredAt']);

		self::createOnSale($e, $eSale, $cPassProduct, $dates);

	}

	/**
	 * Annonce un abonnement né en ligne : la notification à la structure, l'e-mail au client, que l'observateur de la
	 * boutique n'envoie qu'à une commande, et celui des commandes de la boutique au producteur quand elle le demande. Par le
	 * lien, aucune boutique ne porte ce réglage ni une autre adresse : le producteur reçoit toujours le sien, à celle de la
	 * structure.
	 *
	 * @param \selling\Sale $eSale La vente qui porte sa boutique et sa structure (`\shop\SaleLib::getStructureEmail()`)
	 */
	public static function announce(Pass $e, \selling\Sale $eSale): void {

		NotificationLib::subscribed($e);

		$eSale['shopPoint'] = \shop\PointLib::getById($eSale['shopPoint']);

		self::fillPaymentWay($e);

		$emailStructure = $eSale['shop']->empty() ? $eSale['structure']['legalEmail'] : \shop\SaleLib::getStructureEmail($eSale);

		if($eSale['customer']['email'] !== NULL) {

			new \mail\SendLib()
				->setStructure($eSale['structure'])
				->setCustomer($eSale['customer'])
				->setFromName($eSale['structure']['name'])
				->setTo($eSale['customer']['email'])
				->setReplyTo($emailStructure)
				->setContent(...MailUi::getSubscribedMail($e, $eSale))
				->send();

		}

		if($eSale['shop']->empty() or $eSale['shop']['emailNewSale']) {

			new \mail\SendLib()
				->setTo($emailStructure)
				->setReplyTo($eSale['customer']['email'])
				->setContent(...MailUi::getNewStructurePass($e, $eSale))
				->send();

		}

	}

	/**
	 * Les abonnements d'un utilisateur chez tous ses producteurs, pour son espace client, chacun avec son décompte
	 * (`fillNext()`).
	 */
	public static function getByUser(\user\User $eUser): \Collection {

		$cPass = Pass::model()
			->select([
				'id', 'structure' => ['name', 'logo'],
				'offer' => ['name'], 'sale', 'deliveries', 'status', 'canceledAt'
			])
			->whereCustomer('IN', \selling\Customer::model()
				->select('id')
				->whereUser($eUser)
				->whereType(\selling\Customer::PRIVATE)
				->getSql())
			->sort(['createdAt' => SORT_DESC])
			->getCollection(index: 'id');

		if($cPass->empty()) {
			return $cPass;
		}

		self::fillNext($cPass);

		return $cPass;

	}

	/**
	 * Le décompte de chaque abonnement de `$cPass`, indexé par identifiant, pour l'espace client et la commande côté
	 * client : la date de sa prochaine livraison à venir `nextDate`, son rang `nextRank`, la date de sa dernière livraison
	 * `lastDate`, le nombre de livraisons `total`, de livraisons faites `done` et de livraisons à faire `left`, dont
	 * `late` aux dates passées (`Delivery::isLate()`) : une livraison que le producteur n'a pas marquée livrée reste due.
	 * Les livraisons annulées ne comptent pas, comme sur la feuille de distribution.
	 */
	public static function fillNext(\Collection $cPass): void {

		$cDelivery = Delivery::model()
			->select(['pass', 'date', 'status'])
			->wherePass('IN', $cPass)
			->whereStatus('!=', Delivery::CANCELED)
			->sort(['pass' => SORT_ASC, new \Sql('date IS NULL'), 'date' => SORT_ASC, 'position' => SORT_ASC])
			->getCollection();

		foreach($cPass as $ePass) {
			$ePass['total'] = 0;
			$ePass['done'] = 0;
			$ePass['left'] = 0;
			$ePass['late'] = 0;
			$ePass['nextDate'] = NULL;
			$ePass['nextRank'] = NULL;
			$ePass['lastDate'] = NULL;
		}

		foreach($cDelivery as $eDelivery) {

			$ePass = $cPass[$eDelivery['pass']['id']];
			$ePass['total']++;

			if($eDelivery['status'] === Delivery::DONE) {
				$ePass['done']++;
			} else {

				$ePass['left']++;

				// La prochaine livraison est à venir : une date passée que le producteur n'a pas marquée livrée ne l'est plus
				if($eDelivery->isLate()) {
					$ePass['late']++;
				} else if($ePass['nextRank'] === NULL) {
					$ePass['nextDate'] = $eDelivery['date'];
					$ePass['nextRank'] = $ePass['total'];
				}

			}

			$ePass['lastDate'] = $eDelivery['date'];

		}

	}

}
?>

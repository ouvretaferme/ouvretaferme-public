<?php
namespace payment;

class LinkLib extends LinkCrud {

	/**
	 * La durée d'un lien de recharge de cagnotte, en heures. `validUntil` est une date et ne la porte
	 * pas : le retour de la recharge (`\amap\WalletLib::fillRefill()`) la relit ici pour reconnaître le
	 * lien qu'il vient de payer.
	 */
	const WALLET_HOURS = 3;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['validUntil', 'source', 'invoice', 'sale', 'partner', 'amountIncludingVat'];
	}

	public static function clearCache(): void {
		PartnerLib::clearCache();
	}

	/**
	 * Les prestataires par lesquels la structure peut faire payer un lien, dans l'ordre de l'énumération, où le
	 * formulaire les propose. Lu pour chaque facture d'une liste : chaque prestataire garde la connexion de la
	 * structure pour le processus, et l'oublie quand elle se perd.
	 */
	public static function getPartners(\structure\Structure $eStructure): array {

		return array_values(array_filter(
			Link::model()->getPropertyEnum('partner'),
			fn(string $partner) => PartnerLib::isLinkPayable($eStructure, $partner)
		));

	}

	/**
	 * Le prestataire par lequel les clients de la structure rechargent leur cagnotte en ligne, ou NULL si aucun ne
	 * le peut. C'est celui qui encaisse la carte (`ConfigurationLib::getCardPartner()`) : un prestataire choisi
	 * recharge seul, sans repli sur l'autre (décidé le 10/10/2026). Stripe ne recharge que par la connexion de la
	 * structure (R-29).
	 */
	public static function getWalletPartner(\structure\Structure $eStructure): ?string {

		return match(ConfigurationLib::getCardPartner($eStructure)) {
			Configuration::STRIPE => PartnerLib::acceptWalletOnline($eStructure, Link::STRIPE) ? Link::STRIPE : NULL,
			Configuration::SUMUP => Link::SUMUP,
			NULL => NULL,
		};

	}

	/**
	 * Une connexion à refaire pour faire payer un lien : le panneau du lien s'ouvre pour la proposer.
	 */
	public static function acceptReconnect(\structure\Structure $eStructure): bool {

		foreach(Link::model()->getPropertyEnum('partner') as $partner) {

			if(PartnerLib::acceptReconnect($eStructure, $partner)) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * La référence du lien de paiement, que Stripe suit après l'encaissement pour ramener le client sur
	 * sa confirmation.
	 *
	 * Signée et non chiffrée : `CryptLib::encrypt()` est un AES-CBC sans authentification dont l'IV voyage
	 * en clair, donc le porteur d'une référence réécrivait celle de n'importe quel autre lien et lisait la
	 * confirmation d'un autre client. Le préfixe la borne à cet usage, le secret `payment` servant aussi
	 * au `state` du retour Stripe.
	 */
	public static function getPublicReference(Link $eLink): string {

		return \main\CryptLib::sign('paymentLink:'.$eLink['id'], 'payment');

	}

	public static function getByPublicReference(?string $reference): Link {

		if($reference === NULL) {
			return new Link();
		}

		$data = \main\CryptLib::verify($reference, 'payment');

		if($data === NULL) {
			return new Link();
		}

		$parts = explode(':', $data);

		if(count($parts) === 2 and $parts[0] === 'paymentLink' and ctype_digit($parts[1])) {
			return self::getById((int)$parts[1]);
		}

		return new Link();

	}

	public static function sendToClient(Link $eLink): void {

		$eElement = $eLink->getElement();
		$eStructure = $eElement['structure'];
		$eCustomer = $eElement['customer'];
		$customerEmails = $eCustomer->getDocumentEmails(\selling\Pdf::INVOICE);

		// Sans adresse, rien ne part : le lien ne se marque pas envoyé, et l'action reste offerte
		if($customerEmails === []) {
			Link::fail('noCustomerEmail');
			return;
		}

		Link::model()->beginTransaction();

			// La ferme écrit à son client, comme pour la confirmation de paiement juste
			// après : sans structure ni nom d'expéditeur, le message partait signé du site
			// alors qu'il vient de la ferme, et le client ne pouvait pas y répondre.
			// Un message par adresse, pour qu'aucun destinataire ne voie les autres.
			foreach($customerEmails as $customerEmail) {

				new \mail\SendLib()
					->setTo($customerEmail)
					->setStructure($eStructure)
					->setCustomer($eCustomer)
					->setReplyTo($eStructure['legalEmail'])
					->setFromName($eStructure['name'])
					->setContent(...LinkUi::sentLinkToClient($eLink))
					->send();

			}

			Link::model()->update($eLink, ['sentToClientAt' => new \Sql('NOW()')]);

		Link::model()->commit();

	}

	public static function updateCustomer(\selling\Customer $eCustomerFrom, \selling\Customer $eCustomerTo): void {

		Link::model()
			->whereCustomer($eCustomerFrom)
			->whereStructure($eCustomerFrom['structure'])
			->update(['customer' => $eCustomerTo]);

	}

	public static function deleteWalletByCustomer(\selling\Customer $eCustomer): void {

		$cLink = Link::model()
			->select(Link::getSelection())
			->whereCustomer($eCustomer)
			->whereSource(Link::WALLET)
			->whereStatus(Link::ACTIVE)
			->getCollection();

		// Hors transaction : Stripe est appelé tout de suite (`deactivate()`), et son refus fait refuser la recharge,
		// l'ancien lien restant actif des deux côtés. Un lien de cagnotte retiré chez nous et encore payable chez Stripe
		// ferait payer deux recharges à un client qui n'en veut qu'une.
		foreach($cLink as $eLink) {
			self::delete($eLink);
		}

	}

	// Désactive les liens de paiement en attente de règlement
	public static function deleteByElement(\selling\Invoice|\selling\Sale $eElement): void {

		$eElement->expects(['structure']);

		$cLink = Link::model()
			->select(Link::getSelection())
			->whereInvoice($eElement, if: $eElement instanceof \selling\Invoice)
			->whereSale($eElement, if: $eElement instanceof \selling\Sale)
			->whereStatus(Link::ACTIVE)
			->getCollection();

		if($cLink->empty()) {
			return;
		}

		foreach($cLink as $eLink) {

			self::delete($eLink);

		}

	}

	/**
	 * Retire les liens d'une vente ou d'une facture qui demandent plus que ce qui reste à payer
	 * (`PaymentTransactionLib::getRemainingByElement()`), après un règlement que la structure enregistre elle-même :
	 * formulaire des règlements, « Marquer payé », API, rapprochement bancaire, cahier de caisse. Un règlement partiel
	 * suffit, le lien demandant toujours le montant qu'il portait à sa création. Le webhook d'un lien ne l'appelle pas : il
	 * règle la pièce pendant que son lien est encore actif. L'avoir d'une livraison annulée ou d'une résiliation baisse de
	 * même ce que doit la facture finale d'un abonnement (`\pass\DeliveryLib::cancel()`, `\pass\PassLib::cancel()`). Un
	 * lien qui demande ce reste ou moins est encore juste, et reste actif.
	 *
	 * Le retrait part après le commit, d'où le reste dû relu en base : retirer un lien n'appelle ni Stripe ni SumUp sous le
	 * verrou des règlements, et leur refus n'annule pas ce que l'appelant a écrit, ni une lecture qui échoue. Le lien reste
	 * alors actif, et un paiement qui arrive encore par lui s'enregistre sur la pièce (`stripe\LinkLib::getForWebhook()`).
	 *
	 * Un rappel après commit n'attend que la transaction de son serveur (`ModuleModel::afterCommit()`), et une base de structure
	 * n'est pas tenue d'être sur le serveur de la base commune : l'appelant dont la transaction est ouverte sur un
	 * modèle d'une base de structure passe ce modèle en $mModule. Le retrait attend alors son commit, puis celui
	 * de la base commune.
	 */
	public static function deleteOverpaidByElement(\selling\Invoice|\selling\Sale $eElement, \ModuleModel $mModule = new LinkModel()): void {

		$isInvoice = ($eElement instanceof \selling\Invoice);

		// Un geste qui règle plusieurs fois la même pièce dans sa transaction ne la relit qu'une fois
		$key = 'payment\LinkLib::deleteOverpaidByElement '.($isInvoice ? 'invoice' : 'sale').' #'.$eElement['id'];

		$mModule->afterCommit($key, fn() => Link::model()->afterCommit($key, function() use($eElement, $isInvoice) {

			// Une exception qui sortirait de ce rappel ferait lever le commit, déjà fait, de l'appelant
			try {

				$cLink = Link::model()
					->select(Link::getSelection())
					->whereInvoice($eElement, if: $isInvoice)
					->whereSale($eElement, if: $isInvoice === FALSE)
					->whereStatus(Link::ACTIVE)
					->getCollection();

				if($cLink->empty()) {
					return;
				}

				$eElementPaid = $isInvoice ?
					\selling\Invoice::model()
						->select(['id', 'netPriceIncludingVat', 'paymentAmount'])
						->whereId($eElement)
						->get() :
					\selling\Sale::model()
						->select(['id', 'priceIncludingVat', 'paymentAmount'])
						->whereId($eElement)
						->get();

				if($eElementPaid->empty()) {
					return;
				}

				$owed = PaymentTransactionLib::getRemainingByElement($eElementPaid);

			}
			catch(\Throwable $exception) {
				trigger_error('Payment links of '.($isInvoice ? 'invoice' : 'sale').' #'.$eElement['id'].' left as they are, what remains due not read: '.$exception->getMessage(), E_USER_WARNING);
				return;
			}

			foreach($cLink as $eLink) {

				if(round($eLink['amountIncludingVat'], 2) <= $owed) {
					continue;
				}

				// Attrapé lien par lien : le refus d'un prestataire n'arrête pas le retrait des liens suivants
				try {
					self::delete($eLink);
				}
				catch(\Throwable $exception) {
					trigger_error('Payment link #'.$eLink['id'].' still active on '.$eLink['partner'].' for more than what remains due on '.$eLink['source'].' #'.$eElement['id'].': '.$exception->getMessage(), E_USER_WARNING);
				}

			}

		}));

	}

	public static function delete(Link $e): void {
		self::deactivate($e, Link::INACTIVE);
	}

	/**
	 * L'expiration n'écrit que sur un lien encore actif : un webhook qui l'a payé depuis la lecture de `expireAll()`
	 * le garde payé, et rien n'est retiré chez le prestataire.
	 */
	public static function expire(Link $e): void {

		$updated = Link::model()
			->whereStatus(Link::ACTIVE)
			->update($e, ['status' => Link::EXPIRED]);

		if($updated === 0) {
			return;
		}

		try {

			PartnerLib::deactivateLink($e, $e['partner']);

		}
		catch(\Exception $exception) {
			trigger_error('Payment link #'.$e['id'].' expired but still active on '.$e['partner'].': '.$exception->getMessage(), E_USER_WARNING);
		}

	}

	public static function expireAll(): void {

		$cLink = Link::model()
			->select(['id', 'structure', 'partner', 'paymentLinkId', 'checkoutId'])
			->whereStatus(Link::ACTIVE)
			->whereValidUntil('<', \Clock::date())
			->getCollection();

		foreach($cLink as $eLink) {
			self::expire($eLink);
		}

	}

	/**
	 * Le prestataire n'est jamais appelé sous la transaction d'un appelant ouverte sur la base commune : un appelant
	 * qui lève après le retrait défait le statut du lien, et le lien resterait actif chez nous alors que son
	 * prestataire l'a retiré. Le retrait chez le prestataire attend donc le commit le plus extérieur
	 * (`ModuleModel::afterCommit()`), et un `rollBack()` l'oublie avec le statut. Après ce commit, une erreur du
	 * prestataire ne peut plus rien défaire : le lien reste désactivé chez nous et actif chez son prestataire, et une
	 * erreur nomme le lien, sa structure et son prestataire. Un paiement qui arrive encore par le lien d'une vente ou
	 * d'une facture s'enregistre sur la pièce, et celui d'une recharge crédite la cagnotte
	 * (`stripe\LinkLib::getForWebhook()`, `sumup\LinkLib::settle()`) ; celui d'une vente supprimée ne s'enregistre pas.
	 *
	 * Sans transaction ouverte, le rappel part tout de suite : le prestataire est appelé avant l'écriture du statut, et
	 * son erreur, autre que le refus de la connexion (`deactivatePartner()`), lève et laisse le lien actif des deux
	 * côtés. La cagnotte retire donc ses liens hors transaction (`deleteWalletByCustomer()`).
	 *
	 * Un lien payé ne repasse pas inactif : l'appelant l'a lu actif, et un webhook a pu le payer depuis. Sous la
	 * transaction d'un appelant, le statut se relit sous verrou avant l'écriture ; sans transaction, il se relit avant
	 * l'appel au prestataire et l'écriture ne porte que sur un lien encore non payé.
	 *
	 * Le rappel n'attend que la transaction du serveur de la base commune : un appelant dont la transaction est ouverte
	 * sur une base de structure posée sur un autre serveur voit le retrait partir tout de suite
	 * (`deleteOverpaidByElement()`).
	 */
	private static function deactivate(Link $e, string $status): void {

		$e->expects(['structure', 'partner']);

		// `afterCommit()` seul sait si la pile est à sa base : son rappel part alors pendant l'appel, quand $immediate
		// vaut encore TRUE, et sinon après le commit le plus extérieur
		$immediate = TRUE;
		$done = FALSE;
		$paid = FALSE;

		Link::model()->afterCommit('payment\LinkLib::deactivate #'.$e['id'], function() use($e, $status, &$immediate, &$done, &$paid) {

			if($immediate) {

				$done = TRUE;

				if(Link::model()->whereId($e)->whereStatus('!=', Link::PAID)->exists() === FALSE) {
					return;
				}

				self::deactivatePartner($e);

				Link::model()
					->whereStatus('!=', Link::PAID)
					->update($e, ['status' => $status]);

				return;

			}

			if($paid) {
				return;
			}

			// Une exception qui sortirait de ce rappel ferait lever le commit, déjà fait, de l'appelant
			try {
				self::deactivatePartner($e);
			}
			catch(\Throwable $exception) {
				trigger_error('Payment link #'.$e['id'].' of structure #'.$e['structure']['id'].' deactivated but still active on '.$e['partner'].': '.$exception->getMessage(), E_USER_WARNING);
			}

		});

		$immediate = FALSE;

		if($done) {
			return;
		}

		if(
			Link::model()->reloadForUpdate($e, ['status']) === FALSE or
			$e['status'] === Link::PAID
		) {
			$paid = TRUE;
			return;
		}

		Link::model()->update($e, ['status' => $status]);

	}

	private static function deactivatePartner(Link $e): void {

		try {
			PartnerLib::deactivateLink($e, $e['partner']);
		}
		catch(PartnerException $exception) {

			// Le refus est déjà marqué sur la connexion (`StripeLib::sendStripeRequest()`), et le lien se retire quand même
			if(PartnerLib::isRefusal($exception, $e['partner']) === FALSE) {
				throw $exception;
			}

		}

	}

	/**
	 * Le prestataire refuse de désactiver un lien, et sa connexion part quand même (`\stripe\LinkLib::deactivateByStructure()`) :
	 * le lien est désactivé en base seulement. Un avis de paiement a pu arriver pendant l'appel : le lien payé le reste.
	 */
	public static function deactivateRefused(Link $e): void {

		Link::model()
			->whereStatus(Link::ACTIVE)
			->update($e, ['status' => Link::INACTIVE]);

	}

	/**
	 * Les liens encore actifs d'une structure chez un prestataire dont elle perd ou retire la connexion. Rien n'est
	 * demandé au prestataire.
	 *
	 * Chez SumUp, la structure a pu aussi changer de marchand : le jeton est retiré ou celui d'un autre marchand, et l'appel
	 * peut venir du milieu d'un import. Le lien n'est plus payable, et une page de paiement encore ouverte expire seule en
	 * 30 minutes.
	 *
	 * Chez Stripe, un lien reste payable tant qu'il n'y est pas désactivé : `\stripe\StripeLib::delete()` l'a demandé avant,
	 * lien par lien, sauf d'une connexion déjà perdue et d'un lien créé pendant la déliaison, qui restent payables.
	 */
	public static function deactivateByStructure(\structure\Structure $eStructure, string $partner): void {

		// Écriture de masse, d'où le tableau de valeurs : aucune règle du Lib ne porte sur un lien désactivé
		Link::model()
			->whereStructure($eStructure)
			->wherePartner($partner)
			->whereStatus(Link::ACTIVE)
			->update(['status' => Link::INACTIVE]);

		// Ce que les prestataires gardent des connexions est oublié pour toutes les structures, celle-ci comprise
		PartnerLib::clearCache();

	}

	public static function createForWallet(\selling\Customer $eCustomer, float $amount, ?string $redirect): Link {

		self::deleteWalletByCustomer($eCustomer);

		$eLink = new \payment\Link([
			'source' => \payment\Link::WALLET,
			'partner' => self::getWalletPartner($eCustomer['structure']),
			'customer' => $eCustomer,
			'amountIncludingVat' => $amount,
			'validUntil' => new \Sql('NOW() + INTERVAL '.self::WALLET_HOURS.' HOUR'),
			'redirectUrl' => $redirect
		]);

		self::create($eLink);

		return $eLink;

	}

	public static function create(Link $e): void {

		$e->expects([
			'source',
			'partner',
			'amountIncludingVat'
		]);

		switch($e['source']) {

			case Link::INVOICE :
				// Soldée ou à trop-perçu, la finale d'un abonnement n'attend plus rien, le client paierait ce que ses avoirs couvrent
				$e['invoice']->validate('acceptPaymentLink', 'acceptPaymentUncovered');
				$e['structure'] = $e['invoice']['structure'];
				$e['customer'] = $e['invoice']['customer'];
				break;

			case Link::SALE :
				// La garde lit le mode de règlement de l'offre d'une souscription (`\selling\Sale::acceptManualPayment()`) :
				// create() juge lui-même la vente qu'il reçoit, quelle que soit la sélection de son appelant
				\pass\PaymentLib::fillPaymentMode(new \Collection([$e['sale']]));
				$e['sale']->validate('acceptPaymentLink', 'acceptPaymentUncovered');
				$e['structure'] = $e['sale']['structure'];
				$e['customer'] = $e['sale']['customer'];
				break;

			case Link::WALLET :
				$e['customer']->validate('acceptWallet');
				$e['structure'] = $e['customer']['structure'];
				break;

			default :
				throw new \UnsupportedException();

		}

		// Avant le verrou aussi : le lien attendrait un débit en train de se conclure, et partirait une fois l'échéance débitée
		if($e['source'] !== Link::WALLET) {
			self::validateOutsideDebit($e);
		}

		$ePass = self::getPass($e);

		match($e['partner']) {
			// Un refus de Stripe se marque de nouveau sur la connexion, hors de la transaction que `createStripe()` défait
			Link::STRIPE => PartnerLib::keepRefusal($e['structure'], Link::STRIPE, fn() => self::createStripe($e, $ePass)),
			Link::SUMUP => self::createSumup($e, $ePass),
		};

	}

	/**
	 * L'abonnement que règle le lien, lu avant la transaction qui le verrouille (`lockPass()`). Vide pour une pièce
	 * sans abonnement, qui le sait déjà et ne coûte aucune lecture.
	 */
	private static function getPass(Link $e): \pass\Pass {

		$isPass = match($e['source']) {
			Link::INVOICE => $e['invoice']['passSubscription'],
			Link::SALE => $e['sale']->isPassSubscription(),
			Link::WALLET => FALSE
		};

		return $isPass ? \pass\PassLib::getBySale(PaymentTransactionLib::getSaleSettled($e->getElement())) : new \pass\Pass();

	}

	/**
	 * Le verrou que prennent aussi le débit de la carte pour partir (`\pass\PaymentLib::startCard()`) et tout règlement de
	 * l'abonnement (`PaymentTransactionLib::lockPassSubscription()`). Il est la première lecture de sa transaction, donc
	 * jamais sous celle d'un appelant : sous REPEATABLE READ, une lecture simple avant lui en fixerait l'instantané.
	 *
	 * La pièce se relit ensuite et se juge comme à l'envoi au TPE (`\sumup\ReaderCheckoutLib::createByElement()`) : un débit
	 * parti, un règlement qui laisse moins que le lien ou entame une échéance, une facture créée pendant l'attente refusent
	 * le lien avant tout appel au prestataire. Le lien garde la pièce de l'appelant.
	 */
	private static function lockPass(Link $e, \pass\Pass $ePass): void {

		if($ePass->empty()) {
			return;
		}

		\pass\PassLib::lock($ePass);

		self::validateOutsideDebit($e);

		if($e['source'] === Link::INVOICE) {
			$eElement = \selling\InvoiceLib::getById($e['invoice']['id']);
		} else {
			$eElement = \selling\SaleLib::getById($e['sale']['id']);
			\pass\PaymentLib::fillPaymentMode(new \Collection([$eElement]));
		}

		if($e['amountIncludingVat'] > PaymentTransactionLib::getRemainingByElement($eElement)) {
			throw new \FailAction('payment\Link::amountIncludingVat.tooHigh');
		}

		// Une vente facturée ou annulée peut devoir encore, sans plus recevoir de lien
		$eElement->validate('acceptPaymentLink');

		if(PaymentTransactionLib::acceptAmountAdded($eElement, $e['amountIncludingVat']) === FALSE) {
			throw new \FailAction('payment\Link::amountIncludingVat.passPartial');
		}

	}

	private static function validateOutsideDebit(Link $e): void {
		$e->getElement()->validate('acceptPaymentOutsideDebit', onFail: fn() => throw new \FailAction('payment\Link::cardAwaited'));
	}

	// SumUp n'ouvre sa page qu'à la visite du client (`\sumup\PartnerLib::createLink()`) : le lien se crée sans rien demander au prestataire
	private static function createSumup(Link $e, \pass\Pass $ePass): void {

		if(PartnerLib::isPayable($e['structure'], Link::SUMUP) === FALSE) {
			throw new \FailAction('payment\Link::disabled');
		}

		Link::model()->beginTransaction();

		try {

			self::lockPass($e, $ePass);

			parent::create($e);

			$e['url'] = PartnerLib::createLink($e, $e->getElementName(), Link::SUMUP)['url'];

			self::update($e, ['url']);

		}
		catch(\Throwable $exception) {

			// Un appelant qui attrape l'exception et continue écrirait la suite dans la transaction restée ouverte
			Link::model()->rollBack();
			throw $exception;

		}

		Link::model()->commit();

	}

	/**
	 * Le lien se crée sur la connexion de la structure : une recharge de cagnotte quand Stripe est le prestataire de la
	 * cagnotte (R-29), une place de formation sur celle du réseau, qui encaisse quand elle accepte les paiements
	 * (`DateEnrollmentSaleLib::acceptOnlinePayment()`, par `PartnerLib::isPayable()`). La page de
	 * paiement nomme une place par sa formation et sa date (`DateEnrollmentSaleUi::getStripeName()`), tout autre lien
	 * par son élément.
	 */
	private static function createStripe(Link $e, \pass\Pass $ePass): void {

		$eDateEnrollmentSale = ($e['source'] === Link::SALE) ? DateEnrollmentSaleLib::getForPublic($e['sale']) : new DateEnrollmentSale();

		if($e['source'] === Link::WALLET) {
			$payable = (self::getWalletPartner($e['structure']) === Link::STRIPE);
		} else {
			$payable = PartnerLib::isPayable($e['structure'], Link::STRIPE);
		}

		$name = $eDateEnrollmentSale->notEmpty() ? DateEnrollmentSaleUi::getStripeName($eDateEnrollmentSale['dateEnrollment']['date']) : $e->getElementName();

		if($payable === FALSE) {
			throw new \FailAction('payment\Link::disabled');
		}

		// Toute exception ferme l'étage de la transaction avant de repartir : un appelant qui l'attrape
		// (`DateEnrollmentSaleLib::getPaymentUrl()`) écrirait sinon la suite de sa requête dans une
		// transaction que rien ne valide, jusqu'à l'avertissement qui dit l'échec. Sous la transaction
		// d'un appelant, le lien ne s'isole pas : le cadriciel n'a pas de point de sauvegarde, et le
		// retour arrière emporterait aussi ce que l'appelant a écrit (`rollBack()`, `framework/core/Module.php`).
		$isolated = (Link::model()->inTransaction() === FALSE);

		Link::model()->beginTransaction();

		try {

			self::lockPass($e, $ePass);

			parent::create($e);

			$paymentLink = PartnerLib::createLink($e, $name, Link::STRIPE);

			if($paymentLink !== NULL) {

				$e->merge([
					'paymentLinkId' => $paymentLink['id'],
					'url' => $paymentLink['url']
				]);

				self::update($e, ['paymentLinkId', 'url']);

			}

		}
		catch(\Throwable $exception) {

			$refused = PartnerLib::isRefusal($exception, Link::STRIPE);

			if($isolated === FALSE) {

				// Le lien écrit sans adresse de Stripe se retire, comme le défait le rollBack() d'une transaction
				// isolée : validé par l'appelant, il resterait le lien actif de la vente (`DateEnrollmentSaleLib::getActiveLink()`).
				// `parent::delete()` et non `self::delete()`, qui désactive un lien que Stripe connait
				if($e->exists()) {
					parent::delete($e);
				}

				// Rend son étage à l'appelant sans rien valider : commit() ne s'adresse à la base qu'au dernier,
				// et le refus marqué par le prestataire sur sa connexion reste dans la transaction de l'appelant
				Link::model()->commit();

				if($refused) {
					throw new \FailAction('payment\Link::disabled');
				}

				throw $exception;

			}

			Link::model()->rollBack();

			// Le refus marqué par le prestataire vient d'être annulé avec la transaction : il se marque de nouveau, hors d'elle
			if($refused) {
				PartnerLib::lose($e['structure'], Link::STRIPE);
				throw new \FailAction('payment\Link::disabled');
			}

			throw $exception;

		}

		Link::model()->commit();

	}

	public static function getByElement(\selling\Invoice|\selling\Sale|\invoicing\Invoicing $eElement): \Collection {

		if($eElement instanceof \invoicing\Invoicing) {
			$eStructure = \structure\Structure::getConnected();
		} else {
			$eStructure = $eElement['structure'];
		}
		return Link::model()
			->select(Link::getSelection())
			->whereStructure($eStructure)
			->whereSale($eElement, if: $eElement instanceof \selling\Sale)
			->whereInvoice($eElement, if: $eElement instanceof \selling\Invoice)
			->whereInvoicing($eElement, if: $eElement instanceof \invoicing\Invoicing)
			->whereStatus('IN', [Link::ACTIVE, Link::PAID])
			->where(new \Sql('validUntil > CURDATE()'))
			->getCollection();

	}

	/**
	 * Le lien actif de chaque vente, posé sur elle ou sur sa facture : une fois la vente facturée, le lien se crée sur la
	 * facture (`\selling\Sale::acceptPaymentLink()`) et ne nomme plus la vente. Indexés par vente, une vente sans lien
	 * n'y étant pas. De plusieurs liens, le plus ancien.
	 */
	public static function getActiveBySales(\structure\Structure $eStructure, \Collection $cSale): \Collection {

		$cSale->expects(['invoice']);

		$cInvoice = $cSale
			->getColumnCollection('invoice')
			->find(fn(\selling\Invoice $eInvoice) => $eInvoice->notEmpty());

		$cLinkActive = Link::model()
			->select(['sale', 'invoice', 'url', 'validUntil', 'amountIncludingVat'])
			->whereStructure($eStructure)
			->or(
				fn() => $this->whereSale('IN', $cSale),
				fn() => $this->whereInvoice('IN', $cInvoice)
			)
			->whereStatus(Link::ACTIVE)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cLink = new \Collection();

		foreach($cSale as $eSale) {

			$eLinkSale = $cLinkActive->find(fn(Link $eLink) => (
				$eLink['sale']->is($eSale) or
				($eLink['invoice']->notEmpty() and $eLink['invoice']->is($eSale['invoice']))
			), limit: 1, default: new Link());

			if($eLinkSale->notEmpty()) {
				$cLink[$eSale['id']] = $eLinkSale;
			}

		}

		return $cLink;

	}

	/**
	 * Une recharge déjà payée l'est de nouveau, par une autre page de paiement : les deux paiements créditent la cagnotte
	 * (décidé le 2026-12-26). Le second paiement d'une vente ou d'une facture ne s'enregistre pas.
	 *
	 * L'avis que le prestataire renvoie n'est pas un second paiement : sa page est déjà sur un règlement, et celui d'une
	 * cagnotte ne se supprime pas (`PaymentLib::delete()`). La réponse ne vaut que sous le verrou du lien, deux avis du
	 * même paiement pouvant arriver ensemble.
	 */
	public static function acceptSecondPayment(Link $eLink, string $checkoutId): bool {

		return (
			$eLink['source'] === Link::WALLET and
			Payment::model()
				->whereOnlineCheckoutId($checkoutId)
				->exists() === FALSE
		);

	}

	/**
	 * Les structures dont une cagnotte a été rechargée par un lien de ce prestataire, `structure` sélectionnée : les seules
	 * à avoir des remboursements de recharge à relire.
	 */
	public static function getWalletStructuresModel(string $partner): LinkModel {

		return new LinkModel()
			->select('structure')
			->whereSource(Link::WALLET)
			->wherePartner($partner)
			->whereStatus(Link::PAID);

	}

	public static function paymentSucceed(Link $eLink, Payment $ePayment) {

		switch($eLink['source']) {

			case Link::SALE :
			case Link::INVOICE :
				$eElement = $eLink->getElement();
				// Le statut de la place avant que le paiement ne la confirme, pour l'e-mail au réseau après le commit (`getStructureEmail()`)
				if($eLink['source'] === Link::SALE) {
					$eLink['eDateEnrollmentOld'] = DateEnrollmentSaleLib::getDateEnrollmentBySale($eElement);
				}
				// Le prestataire a encaissé ce montant, à cette date, par ce moyen : le modifier à la main ferait mentir la vente
				$ePayment['updatable'] = FALSE;

				if(
					$eElement instanceof \selling\Invoice and
					$eElement['invoicing']->notEmpty()
				) {

					// Le lien survit à l'envoi de sa facture à la plateforme agréée, qui porte ensuite ses règlements par sa facture
					// électronique (`PaymentTransactionLib::associateInvoicing()`) : le paiement l'y rejoint et s'y déclare encaissé
					// (fr:212), comme le remboursement d'un abonnement (`\pass\PassLib::refundOverpaid()`)
					$eInvoicing = \invoicing\InvoicingLib::getById($eElement['invoicing']);

					$ePayment['invoicing'] = $eInvoicing;
					$ePayment['invoice'] = $eElement;
					PaymentTransactionLib::addCollection($eInvoicing, new \Collection([$ePayment]), collected: TRUE);

					\invoicing\EventLib::addCashEventByPaymentWithoutFail($ePayment, $eInvoicing);

				} else {
					PaymentTransactionLib::addCollection($eElement, new \Collection([$ePayment]), collected: TRUE);
				}
				\selling\HistoryLib::createByElement($eElement, 'shop-payment-link-succeeded', match($eLink['partner']) {
					Link::STRIPE => 'Stripe event #'.$ePayment['externalId'],
					Link::SUMUP => 'SumUp transaction #'.$ePayment['externalId'],
				});
				break;

			case Link::WALLET :

				$isReopened = (WalletLib::isEnabledForUpdate($eLink['customer']) === FALSE);

				$eWallet = new Wallet([
					'source' => Wallet::IN_PAYMENT,
					'amount' => $ePayment['amountIncludingVat'],
					'structure' => $eLink['structure'],
					'customer' => $eLink['customer'],
					'payment' => $ePayment,
					'createdBy' => $eLink['customer']['user']
				]);

				\payment\WalletLib::create($eWallet);

				// Le crédit rouvre la cagnotte fermée entre-temps, et la structure doit la retrouver au menu (décidé le
				// 2026-12-24) : `WalletLib::enable()` n'y remet les cagnottes que si aucune autre n'est ouverte
				if(
					$isReopened and
					$eLink['structure']->conf(\structure\Feature::class)['wallet'] === FALSE
				) {
					\structure\FeatureLib::updateFeature($eLink['structure'], 'wallet', TRUE);
				}

				break;

		}

	}

	/**
	 * L'e-mail à la structure d'une vente ou d'une facture réglée par un lien, après le commit : celui
	 * d'une place quand la vente vient de la régler (`getDateEnrollmentPaid()`), sinon celui d'un
	 * paiement ordinaire. `postPaymentSucceed()` envoie ce contenu tel quel.
	 */
	public static function getStructureEmail(Link $eLink): array {
		return self::getStructureEmailByDateEnrollment($eLink, self::getDateEnrollmentPaid($eLink));
	}

	private static function getStructureEmailByDateEnrollment(Link $eLink, \learning\DateEnrollment $eDateEnrollment): array {

		if($eDateEnrollment->empty()) {
			return LinkUi::getPaymentReceivedEmail($eLink);
		}

		return DateEnrollmentSaleUi::getPaidCommunityMail($eDateEnrollment, $eLink, $eDateEnrollment['reactivated'], $eDateEnrollment['over']);

	}

	/**
	 * La place que le paiement du lien vient de régler (`DateEnrollmentSaleLib::getPaidBySale()`), vide
	 * pour tout autre paiement. Une place que le paiement confirme dit si elle était annulée
	 * (`reactivated`, d'après `eDateEnrollmentOld`, lu par `paymentSucceed()`), et si elle a été prise
	 * au-delà des places de la date (`over`).
	 */
	private static function getDateEnrollmentPaid(Link $eLink): \learning\DateEnrollment {

		if($eLink['source'] !== Link::SALE) {
			return new \learning\DateEnrollment();
		}

		$eDateEnrollment = DateEnrollmentSaleLib::getPaidBySale($eLink['sale']);

		if($eDateEnrollment->empty()) {
			return $eDateEnrollment;
		}

		$eDateEnrollmentOld = $eLink['eDateEnrollmentOld'];

		// Une personne retirée par l'équipe qui paie revient à confirmer, l'e-mail ne la dit pas confirmée
		$confirmed = ($eDateEnrollment['status'] === \learning\DateEnrollment::CONFIRMED);

		$eDateEnrollment['reactivated'] = (
			$confirmed and
			$eDateEnrollmentOld['status'] === \learning\DateEnrollment::CANCELED
		);

		\learning\DateEnrollmentLib::fillCounts(new \Collection([$eDateEnrollment['date']]));

		$eDateEnrollment['over'] = (
			$confirmed and
			$eDateEnrollmentOld->isTaken() === FALSE and
			$eDateEnrollment['date']->isOverbooked()
		);

		return $eDateEnrollment;

	}

	/**
	 * Un réseau qui ne veut pas d'e-mail quand une place est réglée (`structure\Community::learningMailPaid`)
	 * reçoit encore ceux qui lui demandent un geste : une place à confirmer, confirmée de nouveau ou prise
	 * au-delà des places de la date, et un paiement qui ne règle pas de place. Le réglage se lit en base,
	 * `community()` le gardant en cache pour tout le processus.
	 */
	private static function isStructureMailed(\learning\DateEnrollment $eDateEnrollment, \structure\Structure $eStructureCommunity): bool {

		if(
			$eDateEnrollment->empty() or
			$eDateEnrollment['status'] !== \learning\DateEnrollment::CONFIRMED or
			$eDateEnrollment['reactivated'] or
			$eDateEnrollment['over']
		) {
			return TRUE;
		}

		return \structure\CommunityLib::getByStructure($eStructureCommunity)['learningMailPaid'];

	}

	public static function postPaymentSucceed(Link $eLink) {

		NotificationLib::paymentSucceeded($eLink);

		switch($eLink['source']) {

			case Link::SALE :
			case Link::INVOICE :
				$eElement = $eLink->getElement();
				$eStructure = $eElement['structure'];
				$eCustomer = $eElement['customer'];

				self::deleteByElement($eElement);

				// Le paiement d'une place s'annonce à son réseau, même quand une autre structure vend ses places
				$eStructureCommunity = ($eLink['source'] === Link::SALE) ? DateEnrollmentSaleLib::getCommunityBySale($eElement) : new \structure\Structure();

				$eDateEnrollment = self::getDateEnrollmentPaid($eLink);

				if(self::isStructureMailed($eDateEnrollment, $eStructureCommunity)) {

					new \mail\SendLib()
						->setTo($eStructureCommunity->empty() ? $eStructure['legalEmail'] : $eStructureCommunity['legalEmail'])
						->setContent(...self::getStructureEmailByDateEnrollment($eLink, $eDateEnrollment))
						->send();

				}

				// La place d'une formation a son accusé, parti avec le paiement (`DateEnrollmentLib::synchronizePaid()`)
				$isLearning = $eStructureCommunity->notEmpty();

				if($isLearning) {
					DateEnrollmentSaleLib::postPaymentSucceed($eElement);
				}

				if($isLearning === FALSE) {

					// Un message par adresse, pour qu'aucun destinataire ne voie les autres
					foreach($eCustomer->getDocumentEmails(\selling\Pdf::INVOICE) as $customerEmail) {

						new \mail\SendLib()
							->setTo($customerEmail)
							->setStructure($eStructure)
							->setCustomer($eCustomer)
							->setReplyTo($eStructure['legalEmail'])
							->setFromName($eStructure['name'])
							->setContent(...LinkUi::getPaymentConfirmationEmail($eLink))
							->send();

					}

				}

				break;

			case Link::WALLET :

				$eCustomer = $eLink['customer'];
				$eStructure = $eCustomer['structure'];

				new \mail\SendLib()
					->setTo($eStructure['legalEmail'])
					->setContent(...LinkUi::getWalletRefillEmail($eLink))
					->send();

				// Un message par adresse, pour qu'aucun destinataire ne voie les autres
				foreach($eCustomer->getDocumentEmails(\selling\Pdf::INVOICE) as $customerEmail) {

					new \mail\SendLib()
						->setTo($customerEmail)
						->setStructure($eStructure)
						->setCustomer($eCustomer)
						->setReplyTo($eStructure['legalEmail'])
						->setFromName($eStructure['name'])
						->setContent(...LinkUi::getWalletRefillConfirmationEmail($eLink))
						->send();

				}

				break;

		}

	}

	/**
	 * La structure seule est prévenue : elle seule peut rembourser l'un des deux paiements, et le client a déjà reçu la
	 * confirmation du premier. Le débit de la cagnotte lui est annoncé, sauf si la connexion ne lit pas les remboursements.
	 */
	public static function postSecondPaymentSucceed(Link $eLink): void {

		new \mail\SendLib()
			->setTo($eLink['customer']['structure']['legalEmail'])
			->setContent(...LinkUi::getWalletSecondRefillEmail($eLink, PartnerLib::acceptRefunds($eLink['structure'], $eLink['partner'])))
			->send();

	}

}

<?php
namespace pass;

class Pass extends PassElement {

	// L'état du règlement que disent les listes et la vente d'une livraison (`getPaymentStatus()`)
	const PAYMENT_NEVER_PAID = 'never-paid';
	const PAYMENT_LATE = 'late';
	const PAYMENT_OWED = 'owed';
	const PAYMENT_UNCONFIRMED = 'unconfirmed';
	const PAYMENT_OVERPAID = 'overpaid';
	const PAYMENT_DEBIT = 'debit';
	const PAYMENT_WALLET = 'wallet';
	const PAYMENT_PAID = 'paid';
	const PAYMENT_UP_TO_DATE = 'up-to-date';

	public static function getSelection(): array {

		return parent::getSelection() + [
			'structure' => \structure\StructureElement::getSelection(),
			'offer' => Offer::getSelection(),
			'customer' => \selling\CustomerElement::getSelection(),
			'sale' => ['structure', 'shop', 'pass', 'duplicateOf', 'document', 'deliveredAt', 'priceIncludingVat', 'paymentStatus', 'invoice' => ['number', 'paymentStatus', 'date']],
		];

	}

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canSelling();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);
		return $this['structure']->canManage();

	}

	// Le client de l'abonnement, connecté, comme le client d'une vente (`\selling\Sale::canCustomer()`)
	public function canCustomer(): bool {

		$this->expects(['customer' => ['user']]);

		$eUserOnline = \user\ConnectionLib::getOnline();

		return (
			$eUserOnline->notEmpty() and
			$this['customer']['user']->notEmpty() and
			$this['customer']['user']->is($eUserOnline)
		);

	}

	/**
	 * Enregistrer une carte pour le débit des échéances, lu par `PassLib::fillCard()` puis relu sous le verrou de
	 * l'abonnement à l'enregistrement : un abonnement en cours réglé par échéances, dont une reste à venir et non
	 * réglée, sur une structure où les cartes s'enregistrent (`PassSetting::isCardActive()`), dont la connexion en débite une
	 * et qui ne l'a pas marqué « Ne sera pas payé » (`isNeverPaid()`). Ni pendant un débit, qui doit se reprendre avec la même carte, ni tant que le retrait d'une
	 * carte précédente attend chez le prestataire.
	 */
	public function acceptCard(): bool {

		$this->expects(['structure', 'status', 'cardExternalId', 'cardStoppedAt', 'offer' => ['paymentMode'], 'sale' => ['invoice'], 'cPaymentCard', 'cardProcessing', 'cardUnlinked']);

		return (
			PassSetting::isCardActive($this['structure']) and
			$this['status'] === Pass::ACTIVE and
			// Le débit d'une échéance s'écrit sur la vente, sans la facture : à retirer quand il s'écrira sur elle
			$this['sale']['invoice']->empty() and
			$this->isNeverPaid() === FALSE and
			$this['offer']->isWallet() === FALSE and
			$this['cPaymentCard']->notEmpty() and
			$this['cardProcessing'] === FALSE and
			$this['cardUnlinked'] === FALSE and
			$this->hasCardStopping() === FALSE
		);

	}

	public function assertCard(): bool {
		return ($this->acceptCard() and $this->canCustomer());
	}

	// Une carte est enregistrée et débite les échéances
	public function hasCard(): bool {

		$this->expects(['cardExternalId', 'cardStoppedAt']);

		return (
			$this['cardExternalId'] !== NULL and
			$this['cardStoppedAt'] === NULL
		);

	}

	// Le jour depuis lequel la carte prend les échéances : celui de l'accord, ou aujourd'hui pour une carte à enregistrer
	public function getCardConsentDate(): string {

		$this->expects(['cardConsentAt']);

		return $this->hasCard() ? substr($this['cardConsentAt'], 0, 10) : \Clock::date();

	}

	// Demander sa carte au client : l'abonnement pourrait l'enregistrer, et n'en a pas ; elle aurait une échéance à
	// régler ; le client a un compte, sans lequel la page de la carte le refuse (`canCustomer()`)
	public function acceptRequestCard(): bool {

		$this->expects(['cardRequestable', 'customer' => ['user']]);

		return (
			$this->acceptCard() and
			$this->hasCard() === FALSE and
			$this['cardRequestable'] and
			$this['customer']['user']->notEmpty()
		);

	}

	// Une carte est retirée, et son retrait chez le prestataire attend encore
	public function hasCardStopping(): bool {

		$this->expects(['cardExternalId', 'cardStoppedAt']);

		return (
			$this['cardExternalId'] !== NULL and
			$this['cardStoppedAt'] !== NULL
		);

	}

	/**
	 * Retirer la carte : seulement qu'elle soit posée. Ni un débit en cours, ni un abonnement clos ou résilié, ni une
	 * connexion perdue n'empêchent le client de retirer son accord (code monétaire et financier, art. L133-7).
	 */
	public function acceptStopCard(): bool {
		return $this->hasCard();
	}

	public function assertStopCard(): bool {
		return ($this->acceptStopCard() and $this->canWrite());
	}

	/**
	 * L'état que lisent la structure et le client : résilié dès que la résiliation est enregistrée, alors que l'abonnement
	 * reste en cours jusqu'à la dernière livraison prise (`PassLib::cancel()`).
	 */
	public function getStatusShown(): string {

		$this->expects(['status', 'canceledAt']);

		return ($this['canceledAt'] !== NULL) ? Pass::CANCELED : $this['status'];

	}

	// La facture finale attend sa génération, elle ne reçoit pas encore de règlement (`\selling\Invoice::acceptUpdatePayment()`)
	public function isInvoiceWaiting(): bool {

		$this->expects(['sale' => ['invoice']]);

		$eInvoice = $this['sale']['invoice'];

		return (
			$eInvoice->notEmpty() and
			in_array($eInvoice['status'], [\selling\Invoice::DRAFT, \selling\Invoice::CONFIRMED], TRUE)
		);

	}

	/**
	 * L'abonnement se règle en une fois : il n'a qu'une échéance, qui suit sa première livraison
	 * (`PaymentLib::followFirstDelivery()`). Le nombre d'échéances le dit, jamais l'absence de ligne : une offre à la demande
	 * n'en a pas avant sa première livraison faite, et la troncature retire celle d'un abonnement qui ne doit plus rien.
	 * Réglé par la cagnotte, l'abonnement n'a pas d'échéance.
	 */
	public function isPaidOnce(): bool {

		$this->expects(['payments', 'offer' => ['paymentMode']]);

		return (
			$this['payments'] === 1 and
			$this['offer']->isWallet() === FALSE
		);

	}

	/**
	 * L'abonnement doit déjà une somme (`getOwedToDate()`), comme le compte la vue « Reste dû » de la console et la vente
	 * d'une livraison. Une échéance est due le jour même, à venir elle n'est pas encore une dette.
	 */
	public function isUnsettled(): bool {
		return ($this->getOwedToDate() > 0.0);
	}

	// La part du reste dû dont aucune échéance n'est passée, « À régler » sur la console à côté de « En retard ». Avec
	// `$date`, ce qui sera dû ce jour-là en fait partie (`getOwedOn()`)
	public function getOwedNotLate(?string $date = NULL): float {

		$this->expects(['owedLate']);
		return round($this->getOwedOn($date) - $this['owedLate'], 2);

	}

	// Ce que l'abonnement doit encore, lu comme sur la fiche (`PaymentLib::fillSettled()`)
	public function getSettledRemaining(): float {

		$this->expects(['settledPaid', 'settledDue']);

		return max(0.0, round($this['settledDue'] - $this['settledPaid'], 2));

	}

	/**
	 * La structure a marqué l'abonnement « Ne sera pas payé » : l'état de sa facture quand elle en porte un, sinon celui de
	 * sa vente, marquer l'une n'écrivant pas l'autre (`\payment\PaymentTransactionLib::updateNeverPaid()`). La facture
	 * finale nait sans état, et la marque de la vente tient. Un règlement noté sur la facture la lève : la vente, facturée,
	 * la garde, aucun geste ne l'en retire (`\selling\Sale::acceptUpdatePayment()`), et seul un débit de carte abouti
	 * l'efface en écrivant sa part sur la vente.
	 */
	public function isNeverPaid(): bool {

		$this->expects(['sale' => ['paymentStatus', 'invoice']]);

		$eSale = $this['sale'];
		$invoiceStatus = $eSale['invoice']->empty() ? NULL : $eSale['invoice']['paymentStatus'];

		return (($invoiceStatus ?? $eSale['paymentStatus']) === \selling\Sale::NEVER_PAID);

	}

	/**
	 * Un débit de la carte est parti sans que son issue soit connue (`Payment::isCardAwaited()`), quelle que soit l'échéance et
	 * même quand une autre est déjà due : un lien de paiement ou le TPE ferait payer deux fois le client, et l'abonnement
	 * marqué « Ne sera pas payé » recevrait l'argent du débit. Les pièces le lisent par
	 * `\selling\Sale::acceptPaymentOutsideDebit()` et `\selling\Invoice::acceptPaymentOutsideDebit()`.
	 */
	public function isCardAwaited(): bool {

		$this->expects(['cPayment']);
		return $this['cPayment']->contains(fn(Payment $ePayment) => $ePayment->isCardAwaited());

	}

	// Un trop-perçu est à rendre au client, jamais pour une cagnotte : ses parts débitées sont acquises, sans facture ni
	// avoir à leur opposer
	public function isOverpaid(): bool {

		$this->expects(['overpaid', 'offer' => ['paymentMode']]);

		return (
			$this['offer']->isWallet() === FALSE and
			$this['overpaid'] > 0.0
		);

	}

	/**
	 * Ce que l'abonnement doit à ce jour, le reste dû que compte la console (`owed`, `PaymentLib::fillLate()`) : ce que
	 * doivent ses échéances du jour et passées, sauf celles que la carte tient (`Payment::isCardHeld()`) ; réglé par la
	 * cagnotte, les parts des livraisons faites qu'elle n'a pas réglées (`walletDue`) ; marqué « Ne sera pas payé », rien.
	 */
	public function getOwedToDate(): float {

		$this->expects(['owed']);
		return $this['owed'];

	}

	/**
	 * Ce que l'abonnement devra le jour `$date`, ou à ce jour sans date : ce qu'il doit déjà (`getOwedToDate()`), et ce qui
	 * manque aux échéances dues d'ici là. La page d'une date, sa feuille et son export disent ainsi la veille ce que le
	 * client règlera en prenant son panier. Au-delà de l'horizon de la console, `PaymentLib::fillLate()` ne lit les échéances
	 * que si elle a reçu cette date.
	 */
	public function getOwedOn(?string $date): float {

		if($date === NULL) {
			return $this->getOwedToDate();
		}

		return round($this->getOwedToDate() + $this->getPaymentsOwedOn($date)->sum('missing'), 2);

	}

	// Les échéances à venir qui seront dues le jour `$date`, sauf celles que la carte tient
	private function getPaymentsOwedOn(string $date): \Collection {

		$this->expects(['cPaymentNext']);

		return $this['cPaymentNext']->find(fn(Payment $e) => (
			$e['dueAt'] <= $date and
			$e->isCardHeld() === FALSE
		));

	}

	/**
	 * La date de l'échéance à régler et non en retard, que dit la vue « Reste dû » : celle du jour (`PaymentLib::fillLate()`),
	 * sinon la première due d'ici `$date`. NULL sans échéance, à la cagnotte ou à la demande avant la première livraison.
	 */
	public function getPaymentDue(?string $date = NULL): ?string {

		$this->expects(['paymentDue']);

		if(
			$this['paymentDue'] !== NULL or
			$date === NULL
		) {
			return $this['paymentDue'];
		}

		$cPaymentOwed = $this->getPaymentsOwedOn($date);

		return $cPaymentOwed->empty() ? NULL : $cPaymentOwed->first()['dueAt'];

	}

	/**
	 * Ce qui manque à la cagnotte du client pour régler la prochaine livraison à faire d'un abonnement en cours, à la
	 * position `nextPosition` (`PaymentLib::fillWalletDueByPasses()`). Une cagnotte désactivée n'a pas de solde.
	 */
	public function getWalletMissing(): float {

		$this->expects(['status', 'offer' => ['paymentMode']]);

		if(
			$this['offer']->isWallet() === FALSE or
			$this['status'] !== Pass::ACTIVE
		) {
			return 0.0;
		}

		$this->expects(['price', 'deliveries', 'nextPosition', 'customer' => ['wallet']]);

		if($this['nextPosition'] === NULL) {
			return 0.0;
		}

		return max(0.0, round(DeliveryLib::getCumulatedByPositions($this, [$this['nextPosition']]) - ($this['customer']['wallet'] ?? 0.0), 2));

	}

	/**
	 * L'échéance que la carte débite, d'abord celle dont le débit est en cours, sinon la première qu'elle prendra
	 * (`Payment::isCardDebited()`), parmi les échéances à venir (`PaymentLib::fillLate()`). Vide sans carte. Un débit en
	 * cours retient les suivantes, et la première trouvée est donc la bonne.
	 */
	public function getPaymentDebit(): Payment {

		$this->expects(['cPaymentNext']);

		return $this['cPaymentNext']->find(fn(Payment $e) => $e->isCardDebited(), limit: 1, default: new Payment());

	}

	/**
	 * L'état du règlement que disent la fiche (`PassUi::getRecordPayment()`), les listes et la vente d'une livraison
	 * (`PassUi::getPaymentCell()`), dans l'ordre où il se lit : ce qui ne sera pas payé (`isNeverPaid()`), sauf quand il
	 * reste un trop-perçu à rendre (`isOverpaid()`) ; le retard, puis le reste dû à ce jour (`owedLate`, `owed`) ;
	 * le débit dont l'issue est à vérifier (`ePaymentToConfirm`) ; le trop-perçu d'une résiliation (`isOverpaid()`) ; le débit que
	 * la carte prendra ; la cagnotte qui ne couvre pas la prochaine livraison (`getWalletMissing()`) ; soldé ; sinon à
	 * jour, les échéances à venir n'étant pas encore dues. Avec `$date`, le reste dû est celui de ce jour (`getOwedOn()`),
	 * et le retard reste celui d'aujourd'hui, même quand il n'est qu'une part de ce reste (`getOwedNotLate()`).
	 */
	public function getPaymentStatus(?string $date = NULL): string {

		$this->expects(['isSettled', 'owedLate', 'ePaymentToConfirm']);

		if($this->isNeverPaid()) {
			return $this->isOverpaid() ? self::PAYMENT_OVERPAID : self::PAYMENT_NEVER_PAID;
		}

		if($this['owedLate'] > 0.0) {
			return self::PAYMENT_LATE;
		}

		if($this->getOwedOn($date) > 0.0) {
			return self::PAYMENT_OWED;
		}

		if($this['ePaymentToConfirm']->notEmpty()) {
			return self::PAYMENT_UNCONFIRMED;
		}

		if($this->isOverpaid()) {
			return self::PAYMENT_OVERPAID;
		}

		if($this->getPaymentDebit()->notEmpty()) {
			return self::PAYMENT_DEBIT;
		}

		if($this->getWalletMissing() > 0.0) {
			return self::PAYMENT_WALLET;
		}

		return $this['isSettled'] ? self::PAYMENT_PAID : self::PAYMENT_UP_TO_DATE;

	}

	// La prochaine livraison à faire est d'une date passée
	public function isNextLate(): bool {

		$this->expects(['next']);

		return (
			$this['next'] !== NULL and
			DeliveryLib::isLate($this['next'])
		);

	}

	public function acceptCreate(): bool {

		$this->expects(['offer']);
		return $this['offer']->acceptSubscribe();

	}

	/**
	 * Seul un client particulier s'abonne, que la structure l'ajoute ou qu'il souscrive sur une boutique. Le prix d'une offre
	 * est celui des particuliers, TTC : une vente à un professionnel le lirait HT. Un point de vente est de type particulier,
	 * mais porte les ventes de plusieurs clients.
	 */
	public static function acceptCustomer(\selling\Customer $eCustomer): bool {
		return ($eCustomer->isPrivate() and $eCustomer->isIndividual());
	}

	/**
	 * L'abonnement court tant qu'il lui reste plus d'une livraison à faire, ou qu'aucune n'est faite : un client n'a
	 * qu'un abonnement en cours par offre, et la boutique ne lui vend le suivant qu'à la dernière livraison. La structure
	 * renouvelle plus tôt un abonnement à dates (`isEnding()`).
	 */
	public function isRunning(): bool {

		$this->expects(['status', 'planned', 'done']);

		return (
			$this['status'] === Pass::ACTIVE and
			($this['planned'] > 1 or $this['done'] === 0)
		);

	}

	// Ce que cet abonnement, s'il court encore (`PassLib::getRunningByCustomer()`), oppose à une seconde souscription de son
	// client, dans les termes de `PassLib::getRunningRefusal()`. NULL sur un abonnement vide
	public function getRefusal(): ?string {

		if($this->empty()) {
			return NULL;
		}

		$this->expects(['canceledAt']);

		return ($this['canceledAt'] !== NULL) ? 'canceled' : 'duplicate';

	}

	// Le refus d'une souscription en ligne (`PassLib::getRunningRefusal()`, et `last` quand l'offre n'a plus de date après la
	// dernière livraison du client), dit au client et non au producteur : la page de l'offre, l'envoi et la page de carte
	// rendent le même
	public static function getShopRefusal(string $refusal): string {

		return match($refusal) {
			'duplicate' => 'customer.shopDuplicate',
			'canceled' => 'customer.shopCanceled',
			'last' => 'customer.shopLast',
		};

	}

	/**
	 * L'abonnement que celui-ci renouvelle, posé par les panneaux d'ajout avant `build()` après son bornage. Vide hors
	 * d'un renouvellement : la souscription se construit aussi ailleurs (groupe, tests), sans rien savoir de lui.
	 */
	public function getFrom(): Pass {
		return $this['from'] ?? new Pass();
	}

	/**
	 * L'abonnement en cours du client à l'offre qui refuse la souscription. L'ajout d'un groupe lit les abonnés de l'offre
	 * une fois pour tous ses clients et les pose avant `build()` (`cCustomerRunning`) ; `PassLib::subscribe()` relit
	 * chaque client sous le verrou de l'offre.
	 */
	private function getRunningRefusal(\selling\Customer $eCustomer): ?string {

		$this->expects(['offer']);

		$cCustomerRunning = $this['cCustomerRunning'] ?? PassLib::getRunningCustomers($this['offer'], $eCustomer, $this->getFrom());

		return PassLib::getRefusalAmong($cCustomerRunning, $eCustomer);

	}

	/**
	 * L'abonnement en cours arrive à sa fin : une livraison est faite, et il en reste une à faire au plus ou, sur une
	 * offre à dates, la dernière tombe dans l'horizon de la console (`PassSetting::HORIZON_DAYS`). D'un carnet, seul le
	 * nombre de livraisons à faire dit la fin, il n'a pas de dates à venir.
	 */
	public function isEnding(): bool {

		$this->expects(['status', 'planned', 'done', 'lastDate', 'offer' => ['type']]);

		return (
			$this['status'] === Pass::ACTIVE and
			$this['done'] > 0 and
			(
				$this['planned'] <= 1 or
				(
					$this['offer']->isCount() === FALSE and
					$this['lastDate'] <= PassSetting::getHorizon()
				)
			)
		);

	}

	/**
	 * L'abonnement est à renouveler sur la console : le geste est ouvert (`acceptRenew()`) et, pour un abonnement terminé,
	 * la dernière livraison date de moins de `PassSetting::HORIZON_DAYS` jours. La fiche garde le geste ensuite.
	 */
	public function isRenewDue(): bool {

		$this->expects(['status', 'lastDate']);

		return (
			$this->acceptRenew() and (
				$this['status'] !== Pass::CLOSED or
				$this['lastDate'] > date('Y-m-d', strtotime(\Clock::date().' - '.PassSetting::HORIZON_DAYS.' days'))
			)
		);

	}

	// « Renouveler l'abonnement », terminé ou proche de sa fin, sans être résilié (`acceptResume()`)
	public function acceptRenew(): bool {

		$this->expects(['status', 'canceledAt']);

		return (
			($this['status'] === Pass::CLOSED or $this->isEnding()) and
			$this['canceledAt'] === NULL and
			$this->acceptNext()
		);

	}

	// « Réabonner le client » d'un abonnement résilié, au même moment que « Renouveler l'abonnement » : clos, ou proche de
	// la dernière des livraisons que la résiliation lui laisse (`PassLib::cancel()`), et sans autre abonnement du client à
	// l'offre qui court encore, pris avant ou après : la souscription le refuserait (`PassLib::getRunningRefusal()`)
	public function acceptResume(): bool {
		return ($this->acceptResumeState() and $this->acceptNext());
	}

	// Seule l'offre archivée empêche de réabonner le client : la fiche garde alors le geste à sa place, avec cette cause
	public function isResumeArchived(): bool {

		$this->expects(['offer' => ['status']]);

		return (
			$this['offer']['status'] === Offer::ARCHIVED and
			$this->acceptResumeState() and
			$this->acceptNextState()
		);

	}

	private function acceptResumeState(): bool {

		$this->expects(['status', 'canceledAt', 'otherRunning']);

		return (
			($this['status'] === Pass::CANCELED or $this->isEnding()) and
			$this['canceledAt'] !== NULL and
			$this['otherRunning'] === FALSE
		);

	}

	// L'abonnement d'où part une souscription (`getFrom()`)
	public function acceptFrom(): bool {
		return ($this->acceptRenew() or $this->acceptResume());
	}

	// Un abonnement peut suivre celui-ci, qu'aucun abonnement non résilié du client à l'offre ne suit déjà
	// (`PassLib::fillRenew()`), pour un client qui peut encore s'abonner : la souscription le refuserait (étape `private`)
	private function acceptNext(): bool {
		return ($this->acceptNextState() and $this['offer']->acceptSubscribe());
	}

	private function acceptNextState(): bool {

		$this->expects(['renewed', 'renewStarts', 'offer' => ['type'], 'customer' => ['type', 'destination']]);

		return (
			self::acceptCustomer($this['customer']) and
			$this['renewed'] === FALSE and
			($this['offer']->isCount() or $this['renewStarts'] !== [])
		);

	}

	/**
	 * La fiche montre « Facturer », ouvert (`assertInvoice()`) ou éteint par une carte qui débite l'abonnement. Absent d'un
	 * abonnement déjà facturé, qui n'a rien à facturer, dont le client est un point de vente ou dont la carte est attendue au TPE.
	 */
	public function hasInvoiceAction(): bool {

		$this->expects(['structure', 'customer', 'invoiceRefusal', 'sale' => ['invoice'], 'ePaymentElement' => ['isReaderSent']]);

		return (
			$this['sale']['invoice']->empty() and
			$this['ePaymentElement']['isReaderSent'] === FALSE and
			$this['customer']->acceptInvoice() and
			in_array($this['invoiceRefusal'], ['passWallet', 'passCanceled'], TRUE) === FALSE and
			$this->canWrite()
		);

	}

	// « Facturer » est ouvert, sur la fiche et pour ce qui y renvoie (`DeliveryLib::fillInvoiceable()`)
	public function assertInvoice(): bool {
		return ($this->hasInvoiceAction() and $this['invoiceRefusal'] === NULL);
	}

	/**
	 * Une facture d'acompte de la souscription attend la facture finale qui la reprendra, aucun avoir ne la corrigeant
	 * (`PassLib::hasDepositNotCredited()`). L'avoir d'une livraison annulée attend cette finale (`Delivery::acceptCancel()`),
	 * et la résiliation la fait émettre avant le sien (`PassLib::cancel()`). Lu une fois, pour les livraisons d'une fiche,
	 * et en une requête pour celles d'une date (`PassLib::fillDepositInvoiced()`).
	 */
	public function isDepositInvoiced(): bool {

		$this->expects(['offer' => ['paymentMode'], 'sale' => ['invoice']]);

		if(
			$this['offer']->isWallet() or
			$this['sale']['invoice']->notEmpty()
		) {
			return FALSE;
		}

		$this['depositInvoiced'] ??= PassLib::hasDepositNotCredited($this['sale']);

		return $this['depositInvoiced'];

	}

	/**
	 * « Résilier » : l'abonnement a encore des livraisons à faire, et n'est pas déjà résilié à sa dernière livraison
	 * prise. Les états se relisent sous le verrou de l'abonnement (`PassLib::cancel()`).
	 */
	public function acceptCancel(): bool {

		$this->expects(['status', 'planned', 'canceledAt']);

		return (
			in_array($this['status'], [Pass::ACTIVE, Pass::CLOSED], TRUE) and
			$this['canceledAt'] === NULL and
			$this['planned'] > 0
		);

	}

	public function assertCancel(): bool {
		return ($this->acceptCancel() and $this->canWrite());
	}

	/**
	 * L'e-mail de cagnotte basse part une fois, puis un crédit de la cagnotte le réarme : il repart quand le dernier
	 * crédit est postérieur au dernier envoi (`\pass\PaymentLib::emailWalletLowByStructure()`).
	 */
	public function acceptWalletEmail(): bool {

		$this->expects(['walletEmailedAt', 'offer' => ['paymentMode'], 'customer' => ['walletLastCreditAt']]);

		if($this['offer']->isWallet() === FALSE) {
			return FALSE;
		}

		return (
			$this['walletEmailedAt'] === NULL or
			(
				$this['customer']['walletLastCreditAt'] !== NULL and
				$this['customer']['walletLastCreditAt'] > $this['walletEmailedAt']
			)
		);

	}

	// « Noter le remboursement » du trop-perçu, résilié ou en cours (`PaymentLib::getOverpaid()`)
	public function acceptRefund(): bool {

		$this->expects(['overpaid']);

		return ($this['overpaid'] > 0.0);

	}

	public function assertRefund(): bool {
		return ($this->acceptRefund() and $this->canWrite());
	}

	public static function properties(\PropertyList $l): void {

		$l->property('customer')
			->addAfterCheck('owned', function(\selling\Customer $eCustomer): bool {

				$this->expects(['structure']);

				$eCustomer = \selling\CustomerLib::getById($eCustomer['id'], ['structure', 'status', 'mergedTo']);

				return (
					$eCustomer->notEmpty() and
					$eCustomer['structure']->is($this['structure']) and
					$eCustomer['status'] === \selling\Customer::ACTIVE and
					$eCustomer['mergedTo']->empty()
				);

			})
			// Un client accepté ici peut avoir une cagnotte (`\selling\Customer::acceptHasWallet()`) : `PassLib::subscribe()` l'active
			// quand elle règle l'abonnement
			->addAfterCheck('private', function(\selling\Customer $eCustomer): bool {

				return Pass::acceptCustomer(\selling\CustomerLib::getById($eCustomer['id'], ['type', 'destination']));

			})
			->addAfterCheck('duplicate', function(\selling\Customer $eCustomer): bool {

				return ($this->getRunningRefusal($eCustomer) !== 'duplicate');

			})
			->addAfterCheck('canceled', function(\selling\Customer $eCustomer): bool {

				return ($this->getRunningRefusal($eCustomer) !== 'canceled');

			})
			// Le renouvellement d'un abonnement (`from`) garde son client
			->addAfterCheck('renewed', function(\selling\Customer $eCustomer): bool {

				$ePassFrom = $this->getFrom();
				return ($ePassFrom->empty() or $eCustomer->is($ePassFrom['customer']));

			});

		// La première livraison est une des dates que l'offre propose à partir d'aujourd'hui, après la dernière livraison
		// du client à l'offre quand la souscription part d'un de ses abonnements (`from`, `PassLib::fillRenew()`), et à
		// partir du lendemain quand elle vient d'une boutique (`shop`, `OfferLib::getPublicStarts()`), après cette même
		// dernière livraison quand l'abonnement est construit avec son client.
		$l->property('startAt')
			->addAfterCheck('offered', function(?string $startAt, \PropertyList $l): bool {

				$this->expects(['offer']);

				if($this['offer']->isCount()) {
					return ($startAt === NULL);
				}

				$ePassFrom = $this->getFrom();

				$starts = ($l->origin === 'shop') ?
					OfferLib::getPublicStarts($this['offer'], PassLib::getLastDateByCustomer($this['offer'], $this['customer'] ?? new \selling\Customer())) :
					OfferLib::getStarts($this['offer'], $ePassFrom->empty() ? NULL : $ePassFrom['renewAfter']);

				return (
					$startAt !== NULL and
					OfferLib::getDates($this['offer'], $startAt) !== [] and
					in_array($startAt, $starts, TRUE)
				);

			});

		// Seule une offre à liste de dates laisse changer le prix, proposé au prorata des dates restantes.
		$l->property('price')
			->addAfterCheck('fixed', function(?float $price): bool {

				$this->expects(['offer']);
				return ($this['offer']->isList() or $price === $this['offer']['price']);

			})
			// Une souscription à 0 € n'aurait rien à facturer ni à répartir sur ses livraisons
			->addAfterCheck('empty', fn(?float $price): bool => ($price > 0.0));

	}

}
?>

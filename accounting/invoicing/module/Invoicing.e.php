<?php
namespace invoicing;

class Invoicing extends InvoicingElement {

	// Les états que les tuiles de la liste comptent et que sa recherche filtre (`InvoicingLib::getStates()`).
	const STATE_AWAITING = 'awaiting';
	const STATE_DISPUTE = 'dispute';
	const STATE_REFUSED = 'refused';

	public function canRead(): bool {
		return \structure\Structure::getConnected()->canObserveAccounting();
	}

	public function canWrite(): bool {
		return \structure\Structure::getConnected()->canManageAccounting();
	}

	public static function getSelection(): array {

		return parent::getSelection() + [
			'buyer' => \thirdParty\ThirdParty::getSelection(),
			'seller' => \thirdParty\ThirdParty::getSelection(),
			'invoice' => \selling\InvoiceElement::getSelection() + [
				'customer' => ['name', 'legalName', 'type', 'destination', 'thirdParty', 'siret']
			],
			'cPayment' => \payment\PaymentTransactionLib::delegateByInvoicing(),
			'cEvent' => \invoicing\EventLib::delegateByInvoicing(),
			'duplicate?' => fn($e) => InvoicingLib::delegateDuplicate($e),
			'cLine' => \invoicing\LineLib::delegateByInvoicing(),
			'cOutgoingEventAbandoned' => OutgoingEventLib::delegateByInvoicing(),
			'cOutgoingEventPending' => OutgoingEventLib::delegatePendingByInvoicing(),
		];

	}

	public static function getMinimumSelection(): array {

		return parent::getSelection() + [
			'cPayment' => \payment\PaymentTransactionLib::delegateByInvoicing(),
			'duplicate?' => fn($e) => InvoicingLib::delegateDuplicate($e),
		];

	}

	public function getReferenceDate(): ?string {
		return $this['date'];
	}

	/**
	 * PlatformLib::isConnectedPartner() et non getValidPartner() : l'état du jeton ne dit pas de quelle
	 * connexion la facture provient. Les neuf accept* qui appellent cette méthode s'exécutent sur un affichage
	 * comme sur un appel d'API, où un rafraîchissement de jeton ferait payer un aller-retour avec la
	 * PA pour répondre à une question qui se lit en base.
	 *
	 * `partner` est l'identifiant du partenaire, un entier : sans partenaire connecté ni plateforme,
	 * aucune facture n'en provient.
	 */
	public function isFromConnectedPartner(): bool {

		return PlatformLib::isConnectedPartner($this['partner']);

	}
	public function canManage(): bool {
		return \structure\Structure::getConnected()->canManageAccounting();
	}

	public function canUpdatePayment(): bool {
		return $this->canManage();
	}

	public function isSelfBilled(): bool {
		return InvoicingLib::isSelfBilledType($this['type']);
	}

	/**
	 * La nature que le document déclare, celle de son type_code (BT-3) : la norme réserve 381 à
	 * l'avoir et interdit les totaux négatifs sur une facture.
	 *
	 * ⚠️ Elle ne dit donc pas tout ce que le document fait : un émetteur qui ignore la règle envoie un
	 * avoir en 380 avec des totaux négatifs (SGT26027100013796, reçue le 15/09/2026). Pour le sens de
	 * l'argent, c'est isIncomingFlow() qui tranche, et lui lit les deux.
	 */
	public function isCreditNote(): bool {
		return InvoicingLib::isCreditNoteType($this['type']);
	}

	/**
	 * Le document corrige-t-il la facture qu'il cite (BT-25), comme un avoir ou une rectificative ? Citer un acompte
	 * n'en fait alors pas la finale : une rectificative ne cite que la facture qu'elle corrige (BR-FR-CO-04), et un
	 * avoir cite au moins la sienne (BR-FR-CO-05), sauf celui de remise globale (262), qui se rattache à un contrat
	 * (BR-FR-CO-03).
	 */
	public function isCorrection(): bool {
		return (
			$this->isCreditNote() or
			in_array($this['type'], InvoicingSetting::CORRECTIVE_TYPE_CODES, TRUE)
		);
	}

	/**
	 * Le document appelle-t-il une entrée d'argent chez nous, plutôt qu'une sortie.
	 *
	 * Le rôle ne suffit pas, et c'est ce qui manquait au rapprochement bancaire : un avoir rend ce
	 * que la facture réclamait, donc il inverse le flux de son document. Un avoir d'achat se
	 * rapproche d'un encaissement, un avoir de vente d'un décaissement.
	 *
	 * Le signe entre dans la règle au même titre que le type, pour la raison dite dans
	 * isCreditNote() : sans lui, un avoir mal typé serait cherché du mauvais côté.
	 *
	 * ⚠️ InvoicingLib::getIncomingFlowExpression() est la même règle en SQL, et `IncomingFlow.t.php`
	 * tient les deux formes d'accord.
	 */
	public function isIncomingFlow(): bool {

		$this->expects(['direction', 'type', 'priceIncludingVat']);

		$isReversed = ($this->isCreditNote() or (float)$this['priceIncludingVat'] < 0);

		return $this->isSeller() ? ($isReversed === FALSE) : $isReversed;

	}

	/**
	 * L'écriture comptable de ce document s'inscrit-elle à l'envers du signe de ses montants.
	 *
	 * Un avoir renverse charge et produit sans changer ni de journal ni de compte : seul le côté de
	 * l'écriture bouge. Qui déduit ce côté du signe qu'il lit, comme le fait `FecLib`, doit donc
	 * appliquer ce renversement en plus.
	 *
	 * La garde sur le signe est ce qui évite de renverser deux fois l'avoir qu'un émetteur envoie en
	 * négatif contre la norme (cf. isCreditNote()) : ses montants disent déjà le renversement.
	 */
	public function isReversedEntry(): bool {

		$this->expects(['type', 'priceIncludingVat']);

		return ($this->isCreditNote() and (float)$this['priceIncludingVat'] >= 0);

	}

	/**
	 * Ce qui ramène un règlement au signe des totaux du document : -1 quand ils se contredisent, 1 sinon.
	 *
	 * Un règlement prend le signe du net (`\bank\ReconciliationLib::create()`). Sur l'avoir d'une vente, la plateforme
	 * rend des totaux positifs et le net reste celui de la facture de vente, négatif : le règlement y est donc négatif, et
	 * le renversement de `isReversedEntry()` ne vaut que pour des montants lus dans le sens des totaux.
	 *
	 * Seul le vendeur rend de l'argent sur un avoir. Pour l'acheteur, un règlement est une somme rendue par le fournisseur
	 * quand il est positif, et une somme versée quand il est négatif : le sens des totaux est déjà le bon.
	 *
	 * Sur l'avoir d'une vente, un règlement négatif dit son signe lui-même, quels que soient les autres. Positif, il est un
	 * remboursement noté avant que le net soit celui de la facture de vente, ou une somme reçue : ce qui est réglé en
	 * tout les départage, puis le net. Sans règlement donné, le signe est celui de ce total. Une facture ordinaire se
	 * règle dans le sens de ses totaux, même quand son net est négatif après des acomptes trop élevés.
	 */
	public function getPaymentSign(\payment\Payment $ePayment = new \payment\Payment()): int {

		$this->expects(['netPriceIncludingVat', 'paymentAmount']);

		if($this->isReversedEntry() === FALSE or $this->isBuyer()) {
			return 1;
		}

		if($ePayment->notEmpty() and $ePayment['amountIncludingVat'] < 0.0) {
			return -1;
		}

		$reference = (float)$this['paymentAmount'];

		if($reference === 0.0) {
			$reference = (float)$this['netPriceIncludingVat'];
		}

		return ($reference < 0.0) ? -1 : 1;

	}

	public function isSeller(): bool {
		return $this->isSelfBilled() ? ($this['direction'] === Invoicing::IN) : ($this['direction'] === Invoicing::OUT);
	}

	public function isBuyer(): bool {
		return $this->isSeller() === FALSE;
	}

	public function isDead(): bool {
		return in_array($this['pdpStatus'], InvoicingSetting::DEAD_STATUSES, TRUE);
	}

	/**
	 * Une facture listée par la PA dont le détail n'a pas pu être lu : seule la pose de
	 * \pdp\SuperpdpBuilderLib::buildInvoiceUnread() écrit ce statut, et seul le contenu de la facture le lève.
	 */
	public function isUnread(): bool {

		$this->expects(['status']);

		return ($this['status'] === Invoicing::ERROR);

	}

	/**
	 * L'instant où une facture non lue cesse d'être redemandée, compté depuis sa pose dans OTF et en jours
	 * de calendrier, comme l'INTERVAL de son pendant SQL (InvoicingLib::whereNotSynchronized()).
	 */
	public function getUnreadRetryEnd(): int {

		$this->expects(['createdAt']);

		return strtotime('+ '.InvoicingSetting::UNREAD_RETRY_DAYS.' days', strtotime($this['createdAt']));

	}

	public function isAccountable(): bool {
		return (
			$this->isDead() === FALSE and
			$this['visible'] === TRUE and
			($this['priceIncludingVat'] !== 0.0 or $this['deposits'] !== [])
		);
	}

	/**
	 * Un achat vivant (`isDead()`) et approuvé en partie, dont ni la pièce ni un règlement n'est importé et dont aucune déclaration déposée n'a
	 * déduit la taxe : `InvoicingLib::whereApprovedPartially()` est la même règle pour une requête, et `ApprovedPartially.t.php`
	 * tient les deux formes d'accord. `cOutgoingEventApproval`, `hasPaymentImported` et `hasVatDeclared` viennent de
	 * `InvoicingLib::fillApproval()`.
	 */
	public function isApprovedPartially(): bool {

		$this->expects(['direction', 'type', 'accountingHash', 'pdpStatus', 'cEvent', 'cOutgoingEventApproval', 'hasPaymentImported', 'hasVatDeclared']);

		return (
			$this['accountingHash'] === NULL and
			$this['hasPaymentImported'] === FALSE and
			$this['hasVatDeclared'] === FALSE and
			$this->isBuyer() and
			$this->isDead() === FALSE and
			self::isLastApprovalPartial(
				$this['cEvent']->find(fn(Event $eEvent) => in_array($eEvent['statusCode'], InvoicingSetting::APPROVAL_STATUSES, TRUE)),
				$this['cOutgoingEventApproval']
			)
		);

	}

	/**
	 * La dernière approbation est-elle partielle ? Les deux collections vont de la plus récente à la plus ancienne. Une fin de
	 * vie ne se lit pas ici mais dans `pdpStatus` : un rejet ou un refus enregistré ne ferme pas toujours la facture
	 * (`Event::getLast()`).
	 *
	 * @param \Collection $cEvent Les événements enregistrés, aux seuls statuts de `InvoicingSetting::APPROVAL_STATUSES`.
	 * @param \Collection $cOutgoingEvent Les approbations de la file (`OutgoingEventLib::getApprovalsByInvoicings()`).
	 */
	public static function isLastApprovalPartial(\Collection $cEvent, \Collection $cOutgoingEvent): bool {

		$eOutgoingEvent = $cOutgoingEvent->find(fn(OutgoingEvent $eOutgoingEvent) => $eOutgoingEvent->isApprovalUnderway($cEvent), limit: 1, default: new OutgoingEvent());

		if($eOutgoingEvent->notEmpty()) {
			return ($eOutgoingEvent['statusCode'] === InvoicingSetting::STATUS_APPROVED_PARTIALLY);
		}

		return ($cEvent->notEmpty() and $cEvent->first()['statusCode'] === InvoicingSetting::STATUS_APPROVED_PARTIALLY);

	}

	/**
	 * La facture est-elle soldée, ce qui arrête son cycle de vie : plus rien n'est à prendre en
	 * charge, approuver, refuser, contester, suspendre ni compléter, la décision ayant été prise en
	 * payant.
	 *
	 * Les deux points de vue comptent, parce qu'aucun ne couvre l'autre : pdpPaymentStatus porte ce
	 * que la plateforme a enregistré (somme des fr:212, ou reste dû nul d'une facture arrivée réglée,
	 * cf. isPrepaid()), paymentStatus ce que Ouvretaferme y a rapproché sans que l'autre partie ait
	 * encore déclaré l'encaissement. Un règlement partiel ne ferme rien : il reste un solde, donc une
	 * décision à prendre dessus.
	 */
	public function isPaid(): bool {

		$this->expects(['pdpPaymentStatus', 'paymentStatus']);

		return (
			in_array($this['pdpPaymentStatus'], [Invoicing::PAID, Invoicing::OVERPAID], TRUE) or
			in_array($this['paymentStatus'], [Invoicing::PAID, Invoicing::OVERPAID], TRUE)
		);

	}

	/**
	 * Une facture dont le net TTC est nul ne demande aucun règlement, que `InvoicingLib::applyAwaitingPayment()`
	 * écarte déjà des factures à régler. Un avoir, une facture refusée, rejetée ou en erreur gardent leur état, qui
	 * dit autre chose que le règlement.
	 */
	public function isNothingToPay(): bool {

		$this->expects(['netPriceIncludingVat', 'type', 'status', 'pdpStatus']);

		return (
			$this['netPriceIncludingVat'] !== NULL and
			round((float)$this['netPriceIncludingVat'], 2) === 0.0 and
			$this->isCreditNote() === FALSE and
			// Avant isError() : une facture refusée ou rejetée s'écarte ici sans la requête de son motif (`duplicate?`)
			in_array($this['pdpStatus'], array_merge([InvoicingSetting::STATUS_REFUSED], InvoicingSetting::REJECTED_STATUSES), TRUE) === FALSE and
			$this->isError() === FALSE
		);

	}

	/**
	 * Un envoi que la plateforme n'a pas pris, ou qu'elle a refusé : il se reprend sur la facture électronique. Un
	 * doublon dont la première occurrence est connue (`isDuplicateRejected()`) n'a rien à reprendre.
	 */
	public function isError(): bool {

		$this->expects(['status', 'pdpStatus']);

		return (
			$this['status'] === Invoicing::ERROR or
			(
				$this['status'] === Invoicing::SYNCHRONIZED and
				in_array($this['pdpStatus'], InvoicingSetting::ERROR_STATUSES) and
				$this->isDuplicateRejected() === FALSE
			)
		);

	}

	/**
	 * Un rejet ou un refus pour doublon (`Event::isDuplicate()`), que la facture ait ou non une première
	 * occurrence connue. Sans elle, la facture se reprend comme tout rejet : la structure la réémet sous un autre numéro.
	 */
	public function isDuplicateReason(): bool {

		return $this->getDuplicate()['reason'];

	}

	/**
	 * La première occurrence d'une facture rejetée ou refusée pour doublon, vide quand la structure n'en a
	 * aucune (`InvoicingLib::delegateDuplicate()`).
	 */
	public function getDuplicateFirst(): Invoicing {

		return $this->getDuplicate()['eInvoicingFirst'];

	}

	/**
	 * Une occurrence en doublon d'une facture que la structure a transmise et qui poursuit son cycle de vie : la norme
	 * l'écarte sans toucher la première (XP Z12-014 annexe A V1.5, § 2.1.1 et § 3.2.1.4).
	 */
	public function isDuplicateRejected(): bool {

		return $this->getDuplicateFirst()->notEmpty();

	}

	/**
	 * Le motif et la première occurrence ne se lisent que sur un statut de `DUPLICATE_STATUSES` : toute autre facture
	 * d'une liste passe sans requête.
	 *
	 * @return array{reason: bool, eInvoicingFirst: Invoicing}
	 */
	private function getDuplicate(): array {

		$this->expects(['pdpStatus']);

		if(in_array($this['pdpStatus'], InvoicingSetting::DUPLICATE_STATUSES, TRUE) === FALSE) {
			return ['reason' => FALSE, 'eInvoicingFirst' => new Invoicing()];
		}

		$this->expects(['duplicate?']);

		return $this['duplicate?']();

	}

	public function isRefusedOrRejected(): bool {

		$this->expects(['direction', 'pdpStatus']);

		return (
			$this['direction'] === Invoicing::OUT and
			(
				$this['pdpStatus'] === InvoicingSetting::STATUS_REFUSED or
				in_array($this['pdpStatus'], InvoicingSetting::REJECTED_STATUSES, TRUE)
			)
		);

	}

	/**
	 * Comptes sur lesquels l'émetteur demande à être payé (BT-84), tels qu'ils arrivent.
	 *
	 * Ils ne sont pas enregistrés : un IBAN mémorisé puis proposé au paiement est le terrain de la
	 * fraude au changement de RIB. La facture les montre, elle ne les retient pas.
	 */
	public function getPaymentAccounts(): array {

		$this->expects(['raw']);

		$accounts = [];

		foreach($this['raw']['payment_instructions']['credit_transfers'] ?? [] as $transfer) {

			$account = $transfer['payment_account_identifier']['value'] ?? NULL;

			if($account !== NULL) {
				$accounts[] = $account;
			}

		}

		return $accounts;

	}

	/**
	 * Le cadre de facturation (BT-23), que la plateforme ne range dans aucune colonne, NULL quand l'émetteur ne le donne
	 * pas. Sa lettre dit ce qui est facturé : des biens (B), des prestations de services (S) ou les deux (M).
	 */
	public function getBusinessProcess(): ?string {

		$this->expects(['raw']);

		return $this['raw']['process_control']['business_process_type'] ?? NULL;

	}

	/**
	 * Moyen de paiement annoncé par l'émetteur (BT-81), à la réception, NULL sur un code sans équivalent sûr.
	 *
	 * Le paiement en ligne (68) devient une carte bancaire : c'est le vendeur qui voit Stripe, l'acheteur
	 * a payé par sa carte, débitée de la facture seule, et ce débit se rapproche du règlement (décision du
	 * 26/11/2026). La carte en ligne, que Stripe verse regroupée et nette de frais, ne se rapproche de rien
	 * (`\payment\Payment::acceptReconciliateCashflow()`). La table garde 68 pour la carte en ligne, que
	 * l'émission écrit.
	 */
	public function getPaymentMeansMethod(): ?string {

		$this->expects(['raw']);

		$code = $this['raw']['payment_instructions']['payment_means_type_code'] ?? '';
		$fqn = InvoicingSetting::PAYMENT_MEANS_METHODS[$code] ?? NULL;

		return ($fqn === \payment\MethodLib::ONLINE_CARD) ? \payment\MethodLib::CARD : $fqn;

	}

	/**
	 * La TVA de la facture est-elle exigible à son paiement (BT-8) ? NULL quand l'émetteur ne le dit
	 * pas. Une date d'exigibilité (BT-7), qui exclut le code, fixe l'exigibilité hors du paiement.
	 */
	public function isVatDueOnPayment(): ?bool {

		$this->expects(['vatDueDateCode', 'vatDueDate']);

		if(in_array($this['vatDueDateCode'], InvoicingSetting::VAT_DUE_DATE_CODES_PAYMENT, TRUE)) {
			return TRUE;
		}

		if(
			in_array($this['vatDueDateCode'], InvoicingSetting::VAT_DUE_DATE_CODES_DEBIT, TRUE) or
			$this['vatDueDate'] !== NULL
		) {
			return FALSE;
		}

		return NULL;

	}

	/**
	 * La facture reçue attend-elle un règlement dont elle annonce le moyen.
	 *
	 * Le reste dû (BT-115) est figé dans le document : une facture dont l'encaissement a été annoncé
	 * depuis le garde intact.
	 */
	public function acceptNotPaidPayment(): bool {

		$this->expects(['direction', 'type', 'amountDueForPayment', 'pdpPaymentStatus', 'raw']);

		return (
			$this['direction'] === Invoicing::IN and
			$this->isCreditNote() === FALSE and
			round((float)$this['amountDueForPayment'], 2) > 0.0 and
			in_array($this['pdpPaymentStatus'], [Invoicing::PAID, Invoicing::OVERPAID]) === FALSE and
			$this->getPaymentMeansMethod() !== NULL
		);

	}

	/** Moyen du règlement prévu, celui qui reste non payé. */
	public function getPlannedMethod(): \payment\Method {

		$this->expects(['cPayment']);

		$ePayment = $this['cPayment']->find(fn(\payment\Payment $ePayment) => $ePayment['status'] === \payment\Payment::NOT_PAID, limit: 1, default: new \payment\Payment());

		return $ePayment->empty() ? new \payment\Method() : $ePayment['method'];

	}

	/** Référence du mandat de prélèvement (BT-89). */
	public function getMandateReference(): ?string {

		$this->expects(['raw']);

		return ($this['raw']['payment_instructions']['direct_debit']['mandate_reference_identifier'] ?? NULL);

	}

	/** Référence que l'émetteur demande de rappeler au paiement (BT-83). */
	public function getRemittanceInformation(): ?string {

		$this->expects(['raw']);

		return ($this['raw']['payment_instructions']['remittance_information'] ?? NULL);

	}

	/**
	 * Une facture peut arriver déjà réglée : achat au comptoir, prélèvement à l'émission, acomptes
	 * qui couvrent exactement le total. Les processus B2, S2 et M2 (BT-23) la désignent, mais tous
	 * les émetteurs ne le renseignent pas : ce qui fait foi, c'est le reste dû (BT-115), que la norme
	 * impose. Une facture non vide qui ne laisse plus rien à payer a été payée.
	 *
	 * Aucun encaissement fr:212 ne suivra : c'est le document lui-même qui porte l'information.
	 */
	public function isPrepaid(): bool {

		$this->expects(['amountDueForPayment', 'priceIncludingVat']);

		return (
			$this['amountDueForPayment'] !== NULL and
			round((float)$this['amountDueForPayment'], 2) <= 0.0 and
			round((float)$this['priceIncludingVat'], 2) > 0.0
		);

	}

	/**
	 * Une facture reçue qui laisse quelque chose à payer (BT-115) : elle seule se solde contre ce reste
	 * augmenté de l'acompte déjà réglé (`getAmountToPay()`, `getDepositPaid()`). Une facture émise porte
	 * aussi un BT-115, que son net rend inutile. `InvoicingLib::getRemainingAmountSql()` en est le pendant SQL.
	 */
	private function isReceivedWithAmountDue(): bool {

		$this->expects(['direction', 'amountDueForPayment']);

		return (
			$this['direction'] === Invoicing::IN and
			$this['amountDueForPayment'] !== NULL and
			round((float)$this['amountDueForPayment'], 2) > 0.0
		);

	}

	/**
	 * Montant déjà réglé (BT-113). Certaines plateformes l'omettent alors que la facture ne laisse
	 * plus rien à payer : le total fait alors foi, sans quoi une facture soldée s'afficherait à zéro.
	 */
	public function getPrepaidAmount(): float {

		$this->expects(['paymentDepositAmount', 'netPriceIncludingVat']);

		return (float)($this['paymentDepositAmount'] ?? $this['netPriceIncludingVat']);

	}

	/**
	 * Ce que les encaissements doivent atteindre pour solder une facture reçue : le reste dû (BT-115)
	 * augmenté de ce qui était déjà réglé (BT-113), donc le total arrondi (BT-114) que la facture
	 * réclame vraiment. Un fournisseur qui arrondit 43,97 € à 43,96 € prélève 43,96 €, et ce règlement
	 * la solde.
	 *
	 * Une facture arrivée réglée (`isPrepaid()`) dont le net est nul attend de même ce qu'elle déclare réglé
	 * augmenté de son reste dû, nul ou négatif : sans cela, elle serait trop réglée de tout ce qu'elle déclare.
	 * Vu en production sur des factures reçues le 07/10/2026, au net à 0 pour un total non nul. Une facture
	 * arrivée réglée au net positif garde son net, contre lequel se juge le règlement saisi.
	 *
	 * Le total TTC fait foi sur une facture émise, dont le reste dû est non signé sur un avoir, et sur
	 * une facture reçue sans reste dû.
	 */
	public function getAmountToPay(): float {

		$this->expects(['paymentDepositAmount', 'netPriceIncludingVat']);

		if($this->isReceivedWithAmountDue()) {
			return (float)$this['amountDueForPayment'] + (float)($this['paymentDepositAmount'] ?? 0.0);
		}

		if($this->isPrepaid() and round((float)$this['netPriceIncludingVat'], 2) === 0.0) {
			return (float)$this['amountDueForPayment'] + $this->getPrepaidAmount();
		}

		return (float)$this['netPriceIncludingVat'];

	}

	/**
	 * L'acompte que la facture déclare déjà réglé (BT-113) quand il lui reste quelque chose à payer : seule une
	 * facture reçue avec un reste dû (BT-115) le compte à part, comme `getAmountToPay()`. Une facture arrivée
	 * réglée le porte dans `getPrepaidAmount()`, une facture émise dans son net.
	 */
	public function getDepositPaid(): float {

		$this->expects(['paymentDepositAmount']);

		if($this->isReceivedWithAmountDue()) {
			return (float)($this['paymentDepositAmount'] ?? 0.0);
		}

		return 0.0;

	}

	/**
	 * Ce que les règlements saisis dans Ouvretaferme doivent atteindre pour solder la facture : ce qui est à payer,
	 * moins l'acompte déjà réglé. Une facture reçue avec acompte est soldée par un règlement de son reste dû
	 * (BT-115), toute autre par son net.
	 */
	public function getRequiredAmount(): float {

		return round($this->getAmountToPay() - $this->getDepositPaid(), 2);

	}

	/**
	 * Ce que les règlements saisis dans Ouvretaferme portent au-delà de ce qu'ils doivent atteindre
	 * (`getRequiredAmount()`), contre quoi `PaymentTransactionLib::recalculate()` les juge, dans le même sens : 200 €
	 * rendus sur un avoir de 160 € en portent 40 de trop ; NULL sans trop-perçu.
	 */
	public function getOverpaid(): ?float {

		$this->expects(['paymentAmount']);

		$requiredAmount = $this->getRequiredAmount();
		$sign = ($requiredAmount < 0.0) ? -1 : 1;

		$overpaid = round($sign * ((float)$this['paymentAmount'] - $requiredAmount), 2);

		return ($overpaid > 0.0) ? $overpaid : NULL;

	}

	/**
	 * Ce que la plateforme annonce encaissé au-delà de ce qui est à payer (`getAmountToPay()`), le
	 * montant contre lequel la synchronisation pose `pdpPaymentStatus` ; NULL sans trop-perçu.
	 */
	public function getPdpOverpaid(): ?float {

		$this->expects(['pdpPaymentAmount']);

		$overpaid = round($this->getSettlementAmount((float)$this['pdpPaymentAmount']) - $this->getSettlementAmount(round($this->getAmountToPay(), 2)), 2);

		return ($overpaid > 0.0) ? $overpaid : NULL;

	}

	/**
	 * Un montant réglé ou à régler, lu dans le sens où le document se règle : deux montants ne se comparent que lus ainsi.
	 *
	 * L'avoir d'une vente a des totaux positifs et un net négatif, comme ses remboursements (`getPaymentSign()`) : 100 €
	 * rendus sur 160 € en laissent 60 à rendre. Un montant positif y est aussi un remboursement, déclaré au signe des
	 * totaux : seule la grandeur compte. Un document aux totaux négatifs se règle en négatif, sauf quand il réclame un
	 * reste dû positif. Une facture que ses acomptes dépassent garde le sens de ses totaux, même quand son net est négatif.
	 */
	public function getSettlementAmount(float $amount): float {

		if(round($this->getAmountToPay(), 2) >= 0.0) {
			return $amount;
		}

		$this->expects(['priceIncludingVat']);

		if((float)$this['priceIncludingVat'] < 0.0) {
			return -$amount;
		}

		return ($this->isReversedEntry() and $this->isSeller()) ? abs($amount) : $amount;

	}

	public function getAllowances(): array {

		$this->expects(['allowances']);

		return ($this['allowances'] ?? []);

	}

	public function getCharges(): array {

		$this->expects(['charges']);

		return ($this['charges'] ?? []);

	}

	public function getAllowancesAmount(): float {

		return (float)array_sum(array_column($this->getAllowances(), 'amount'));

	}

	public function getChargesAmount(): float {

		return (float)array_sum(array_column($this->getCharges(), 'amount'));

	}

	/** Somme des lignes (BT-106), que l'EN 16931 relie au total HT par BT-109 = BT-106 - BT-107 + BT-108. */
	public function getLinesAmount(): float {

		$this->expects(['priceExcludingVat']);

		return round((float)$this['priceExcludingVat'] + $this->getAllowancesAmount() - $this->getChargesAmount(), 2);

	}

	/**
	 * Ce qui est déjà réglé sur la facture. Une facture arrivée soldée ne recevra jamais d'encaissement de notre
	 * côté : ce qu'elle déclare réglé (BT-113) fait foi. Sinon, le plus grand des deux règlements connus, comme
	 * `isPaid()` lit les deux : ce que Ouvretaferme y a rapproché, augmenté de l'acompte déjà réglé
	 * (`getDepositPaid()`), et ce que la plateforme rapporte encaissé, qui le comprend déjà (`getPdpOverpaid()`).
	 * Le montant rendu garde son signe, négatif sur un remboursement. `InvoicingLib::getRemainingAmountSql()` en est le
	 * pendant SQL.
	 */
	public function getPaidAmount(): float {

		$this->expects(['paymentAmount', 'pdpPaymentAmount']);

		if($this->isPrepaid()) {
			return $this->getPrepaidAmount();
		}

		$paymentAmount = round((float)$this['paymentAmount'] + $this->getDepositPaid(), 2);
		$pdpPaymentAmount = round((float)$this['pdpPaymentAmount'], 2);

		return ($this->getSettlementAmount($pdpPaymentAmount) > $this->getSettlementAmount($paymentAmount)) ? $pdpPaymentAmount : $paymentAmount;

	}

	/** Ce qui reste à payer (`getAmountToPay()`), ou à rendre sur un avoir, négatif quand la facture est trop réglée. */
	public function getRemainingAmount(): float {

		return round($this->getSettlementAmount($this->getAmountToPay()) - $this->getSettlementAmount($this->getPaidAmount()), 2);

	}

	public function acceptRead(): bool {

		return $this['visible'] === TRUE;

	}

	public function acceptUpdatePayment(): bool {

		return ($this['direction'] === Invoicing::OUT and $this['paymentStatus'] !== Invoicing::PAID and $this->acceptRead() and $this->isUnread() === FALSE);

	}

	/**
	 * La facture électronique d'une finale d'abonnement que ses avoirs soldent ne change pas plus de règlements que sa
	 * facture (`\selling\Invoice::acceptUpdatePaymentUnsettled()`) : le règlement noté ici porte sur la vente de la
	 * facture (`\payment\PaymentTransactionLib::getSaleSettled()`), et l'abonnement le compterait de même. Sans facture
	 * du produit, elle n'est la finale d'aucun abonnement. La question coûte une lecture, comme sur la facture.
	 */
	public function acceptUpdatePaymentUnsettled(): bool {

		$this->expects(['invoice']);

		return (
			$this['invoice']->empty() or
			$this['invoice']->acceptUpdatePaymentUnsettled()
		);

	}

	public function acceptManageAccountingGapAutomatically(): bool {

		return $this['cPayment']->count() <= 1;

	}

	public function acceptDownloadUbl(): bool {
		return $this['rawUbl'] !== NULL;
	}

	/**
	 * Le PDF d'une facture non lue (isUnread()) serait généré depuis un contenu qui n'est pas encore arrivé,
	 * puis servi tel quel une fois la facture complétée : il attend le contenu.
	 */
	public function acceptDownloadPdf(): bool {
		$this->expects(['invoice', 'status']);
		return ($this['invoice']->empty() and $this->isUnread() === FALSE);
	}

	public function hasAttachedPdf(): bool {

		foreach($this['raw']['additional_supporting_documents'] ?? [] as $document) {

			if(($document['attached_document']['mime_code'] ?? NULL) === 'application/pdf') {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Ce que vaut le document couvre-t-il encore ce qui a déjà été réglé dessus.
	 *
	 * En valeur absolue, les deux côtés pouvant être négatifs sur un avoir : le signe dit le sens de
	 * l'argent, la question posée ici ne porte que sur ce qui reste.
	 */
	public function acceptReconciliate(): bool {

		return (abs((float)$this['priceIncludingVat']) >= abs((float)($this['paymentAmount'] ?? 0)));

	}

	/**
	 * Une facture, reçue ou émise, qui se rapproche encore d'une opération bancaire depuis sa fiche : il lui
	 * reste un montant qu'aucun règlement ne couvre, ou un règlement qu'aucune opération, ligne de caisse ni
	 * cagnotte ne porte, comme le prélèvement que la plateforme transmet réglé. La fiche, la recherche de
	 * ses opérations et le panneau ouvert depuis elle posent la même question.
	 */
	public function acceptReconciliateCashflow(): bool {

		$this->expects(['direction', 'type', 'status', 'pdpStatus', 'netPriceIncludingVat', 'priceIncludingVat', 'amountDueForPayment', 'paymentDepositAmount', 'paymentAmount', 'cPayment']);

		if(
			$this->isSelfBilled() or
			$this->isUnread() or
			$this->isDead() or
			$this->isNothingToPay() or
			$this->acceptReconciliate() === FALSE
		) {
			return FALSE;
		}

		return (
			round(abs($this->getRequiredAmount()) - abs((float)$this['paymentAmount']), 2) > 0.0 or
			$this->getPaymentPending()->notEmpty()
		);

	}

	/**
	 * Le premier règlement encaissé de la facture qu'aucune opération ne porte encore et qu'aucune écriture
	 * n'a pris, celui qu'une opération bancaire viendrait rapprocher. Un règlement annoncé n'a pas de
	 * montant : c'est la facture qui se rapproche, et le rapprochement remplace l'annonce.
	 */
	public function getPaymentPending(): \payment\Payment {

		$this->expects(['cPayment']);

		return $this['cPayment']
			->find(fn(\payment\Payment $ePayment) => ($ePayment['status'] === \payment\Payment::PAID and $ePayment['accountingHash'] === NULL and $ePayment->acceptReconciliateCashflow()))
			->first() ?? new \payment\Payment();

	}

	public function acceptNotify(): bool {

		return (
			$this->exists() and
			$this['direction'] === \invoicing\Invoicing::IN and
			$this['status'] === \invoicing\Invoicing::SYNCHRONIZED and
			in_array(($this['notificationStatus'] ?? NULL), [\invoicing\Invoicing::WAITING, \invoicing\Invoicing::SENDING, \invoicing\Invoicing::SENT]) === FALSE and
			// On ne notifie que si on veut recevoir les factures de cette adresse
			PlatformLib::isOwnAddress($this['buyerElectronicAddress'])
		);

	}

	/**
	 * Une facture est à resynchroniser tant qu'il nous manque ses données : soit elle n'a pas encore
	 * reçu son numéro (status WAITING), soit elle est arrivée incomplète (pas de date). Dans les deux
	 * cas, un statut PA définitif rend la redemande inutile : la PA n'a plus rien à nous rendre, et
	 * un squelette qu'elle a jugé non conforme n'aura jamais de numéro.
	 *
	 * C'est bien l'absence de données qui commande, pas l'état d'avancement du cycle de vie : une
	 * facture encaissée dont nous n'avons que le squelette reste à resynchroniser.
	 *
	 * Une facture non lue (isUnread()) n'est redemandée que pendant InvoicingSetting::UNREAD_RETRY_DAYS
	 * après sa pose : un refus de la PA peut être définitif, et rien ne le distingue d'une panne.
	 */
	public function acceptSynchronize(): bool {

		$this->expects(['status', 'date', 'pdpStatus', 'createdAt']);

		if(in_array($this['pdpStatus'], InvoicingSetting::UNSYNCHRONIZABLE_STATUSES)) {
			return FALSE;
		}

		if(
			$this->isUnread() and
			\Clock::timestamp() >= $this->getUnreadRetryEnd()
		) {
			return FALSE;
		}

		return (
			$this['status'] === Invoicing::WAITING or
			$this['date'] === NULL
		);

	}

	/**
	 * La facture porte-t-elle un cycle de vie, seule condition pour accepter autre chose qu'un
	 * encaissement.
	 *
	 * Un flux d'e-reporting n'en a pas : XP Z12-012 BR-FR-CDV-CL-01 réserve les comptes rendus au PPF
	 * aux flux régulés, et la plateforme refuse tout statut autre que le fr:212 sur les autres. Sans
	 * cette question, l'écran offre un geste que l'envoi ne peut pas aboutir, et l'événement meurt en
	 * abandon après six tentatives (quatre ainsi perdus sur une même structure le 05/09/2026).
	 *
	 * NULL reste permissif, et ce n'est pas une facilité : la nature arrive de la plateforme à la
	 * synchronisation, donc toute facture connue avant la mise en service de la colonne la porte à
	 * vide. La refuser fermerait ces gestes sur tout le parc jusqu'à la resynchronisation de chaque
	 * facture.
	 *
	 * Une facture non lue (isUnread()) ne porte ni montant ni partie, et la direction ou le statut qu'un
	 * détail sans contenu lui a donnés ne disent rien de ce qu'elle est : aucun geste ne part vers la PA
	 * avant son contenu. Même garde dans acceptCashed(), acceptCancel() et acceptUpdatePayment(), qui ne
	 * passent pas par ici.
	 */
	public function acceptLifecycle(): bool {

		$this->expects(['processingRule', 'status']);

		return (
			$this->isUnread() === FALSE and
			(
				$this['processingRule'] === NULL or
				in_array($this['processingRule'], InvoicingSetting::PROCESSING_RULES_WITH_LIFECYCLE)
			)
		);

	}

	/**
	 * La facture a-t-elle un destinataire sur le réseau, dont la plateforme de réception rend « Reçue » ou « Rejetée » (XP
	 * Z12-014 annexe A V1.5, § 2.1.2). Seuls les flux connus pour ne pas en avoir répondent non
	 * (`InvoicingSetting::PROCESSING_RULES_WITHOUT_RECIPIENT`) : une nature nulle ou inconnue demande la preuve la plus
	 * forte avant d'écarter un rejet pour doublon (`Event::getWithoutDuplicate()`), et laisse voir le rejet sans elle.
	 */
	public function hasRecipient(): bool {

		$this->expects(['processingRule']);

		return in_array($this['processingRule'], InvoicingSetting::PROCESSING_RULES_WITHOUT_RECIPIENT, TRUE) === FALSE;

	}

	/**
	 * Un statut est-il déjà en route vers la plateforme : en file (cOutgoingEventPending), ou parti sans
	 * être encore revenu par la synchronisation (pdpPendingStatus). Un geste qui le redemande l'enverrait
	 * une seconde fois, et les deux partiraient. Chaque geste manuel du cycle de vie le demande pour son
	 * propre statut. Les envois d'un règlement (acceptCashed(), acceptPaymentSent()) ne le demandent
	 * pas : deux règlements d'une même facture déclarent chacun le leur.
	 *
	 * InvoicingLib::addEvent() relit ces deux valeurs sous le verrou de la facture avant de mettre en
	 * file : deux gestes postés ensemble passent tous deux la question de la page.
	 */
	public function isStatusUnderway(string ...$statuses): bool {

		$this->expects(['pdpPendingStatus', 'cOutgoingEventPending']);

		return (
			in_array($this['pdpPendingStatus'], $statuses, TRUE) or
			$this['cOutgoingEventPending']->contains(fn(OutgoingEvent $eOutgoingEvent) => in_array($eOutgoingEvent['statusCode'], $statuses, TRUE))
		);

	}

	/**
	 * La facture tolère-t-elle un événement fr:212, quel qu'en soit le sens.
	 *
	 * Volontairement large : c'est le portail de InvoicingLib::getAcceptByStatus(), donc celui que
	 * franchit aussi l'annulation d'un encaissement (EventLib::uncashPayments(), qui déclare un
	 * montant négatif quand un règlement est supprimé). Une facture déjà soldée doit continuer à
	 * l'accepter, sans quoi supprimer un règlement lèverait une exception au lieu d'émettre
	 * l'annulation. Un encaissement ne se déclare que par un règlement, du montant de ce règlement
	 * (EventLib::addCashEventByPayment()), et un règlement déjà déclaré ne repart pas (`partnerId`).
	 */
	public function acceptCashed(): bool {

		$this->expects(['direction', 'type', 'pdpStatus', 'status']);

		// L'encaissement est la parole du vendeur, même quand l'acheteur a émis la facture : l'autofacture émise est un achat
		// de la structure, dont le règlement est un argent versé, et aucun fr:212 n'en part, annulation comprise
		return (
			$this['direction'] === Invoicing::OUT and
			$this->isSeller() and
			$this->isDead() === FALSE and
			$this->isUnread() === FALSE and
			$this->isFromConnectedPartner()
		);
	}

	/**
	 * Marquer PRISE EN CHARGE
	 * Uniquement pour les factures reçues
	 * @return bool
	 */
	public function acceptSupport(): bool {

		$this->expects(['direction', 'pdpStatus']);

		return (
			$this['direction'] === Invoicing::IN and
			$this->acceptLifecycle() and
			$this->isPaid() === FALSE and
			in_array($this['pdpStatus'], [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_SUSPENDED]) and
			$this->isFromConnectedPartner() and
			$this->isStatusUnderway(InvoicingSetting::STATUS_SUPPORTED) === FALSE
		);
	}

	/**
	 * Marquer APPROUVEE
	 * Uniquement pour les factures entrantes
	 * @return bool
	 */
	public function acceptApprove(): bool {

		$this->expects(['direction', 'pdpStatus']);

		return (
			$this['direction'] === Invoicing::IN and
			$this->acceptLifecycle() and
			$this->isPaid() === FALSE and
			in_array($this['pdpStatus'], [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_AVAILABLE, InvoicingSetting::STATUS_SUPPORTED, InvoicingSetting::STATUS_DISPUTE]) and
			$this->isFromConnectedPartner() and
			// Approbation entière ou partielle : la seconde contredirait la première, encore en route
			$this->isStatusUnderway(InvoicingSetting::STATUS_APPROVED, InvoicingSetting::STATUS_APPROVED_PARTIALLY) === FALSE
		);

	}

	public function acceptPartialApprove(): bool {

		return $this->acceptApprove() and $this->isFromConnectedPartner();

	}
	/**
	 * La facture tolère-t-elle un événement fr:211, tant que le vendeur n'a pas déclaré l'encaissement.
	 *
	 * Portail de InvoicingLib::getAcceptByStatus(), donc celui du rapprochement. Il ne lit pas
	 * paymentStatus : le rapprochement enregistre le règlement avant d'émettre, et le règlement qui
	 * solde la facture la passe en PAID avant que la question soit posée. Pour le geste manuel, c'est
	 * acceptSendPayment().
	 */
	public function acceptPaymentSent(): bool {

		$this->expects(['direction', 'pdpStatus', 'pdpPaymentStatus']);

		return (
			$this['direction'] === Invoicing::IN and
			$this->acceptLifecycle() and
			$this['amountDueForPayment'] !== 0.0 and
			in_array($this['pdpStatus'], [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_SUPPORTED, InvoicingSetting::STATUS_AVAILABLE, InvoicingSetting::STATUS_DISPUTE, InvoicingSetting::STATUS_APPROVED, InvoicingSetting::STATUS_APPROVED_PARTIALLY, InvoicingSetting::STATUS_PAYMENT_SENT]) and
			in_array($this['pdpPaymentStatus'], [Invoicing::PAID, Invoicing::OVERPAID]) === FALSE and
			$this->isFromConnectedPartner()
		);

	}

	/**
	 * Marquer PAIEMENT TRANSMIS
	 * Uniquement pour les factures reçues
	 *
	 * Fermé dès le premier fr:211, quelle qu'en soit l'origine : le geste manuel ne porte aucun
	 * montant, donc il déclare la facture réglée en entier et ne se répète pas. Rien d'autre ne le
	 * fermerait, un fr:211 ne touchant ni paymentStatus ni pdpPaymentStatus.
	 * @return bool
	 */
	public function acceptSendPayment(): bool {

		$this->expects(['paymentStatus', 'pdpStatus']);

		return (
			$this->acceptPaymentSent() and
			$this['pdpStatus'] !== InvoicingSetting::STATUS_PAYMENT_SENT and
			in_array($this['paymentStatus'], [\selling\Sale::PAID, \selling\Sale::OVERPAID]) === FALSE and
			$this->isStatusUnderway(InvoicingSetting::STATUS_PAYMENT_SENT) === FALSE
		);

	}

	/**
	 * Marquer REFUSEE
	 * Uniquement pour les factures reçues
	 * @return bool
	 */
	public function acceptRefuse(): bool {

		$this->expects(['direction', 'pdpStatus']);

		return (
			$this['direction'] === Invoicing::IN and
			$this->acceptLifecycle() and
			$this->isPaid() === FALSE and
			in_array($this['pdpStatus'], [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_AVAILABLE, InvoicingSetting::STATUS_SUPPORTED, InvoicingSetting::STATUS_DISPUTE]) and
			$this->isFromConnectedPartner() and
			$this->isStatusUnderway(InvoicingSetting::STATUS_REFUSED) === FALSE
		);

	}

	/**
	 * Marquer EN LITIGE
	 * Uniquement pour les factures reçues
	 * @return bool
	 * @throws \ElementException
	 */
	public function acceptDispute(): bool {

		$this->expects(['direction', 'pdpStatus']);

		return (
			$this['direction'] === Invoicing::IN and
			$this->acceptLifecycle() and
			$this->isPaid() === FALSE and
			in_array($this['pdpStatus'], [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_AVAILABLE, InvoicingSetting::STATUS_SUPPORTED]) and
			$this->isFromConnectedPartner() and
			$this->isStatusUnderway(InvoicingSetting::STATUS_DISPUTE) === FALSE
		);

	}

	/**
	 * Marquer SUSPENDUE
	 * Uniquement pour les factures reçues
	 *
	 * Les états du litige, et le litige lui-même : écrits ici plutôt que repris d'acceptDispute(), dont la garde
	 * d'un litige en route fermerait la suspension sans raison.
	 * @return bool
	 */
	public function acceptSuspend(): bool {

		$this->expects(['direction', 'pdpStatus']);

		return (
			$this['direction'] === Invoicing::IN and
			$this->acceptLifecycle() and
			$this->isPaid() === FALSE and
			in_array($this['pdpStatus'], [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_AVAILABLE, InvoicingSetting::STATUS_SUPPORTED, InvoicingSetting::STATUS_DISPUTE]) and
			$this->isFromConnectedPartner() and
			$this->isStatusUnderway(InvoicingSetting::STATUS_SUSPENDED) === FALSE
		);

	}

	/**
	 * Marquer COMPLETEE
	 * Uniquement pour les factures émises
	 * @return bool
	 */
	public function acceptComplete(): bool {

		$this->expects(['direction', 'pdpStatus']);

		return (
			$this['direction'] === Invoicing::OUT and
			$this->acceptLifecycle() and
			$this->isPaid() === FALSE and
			in_array($this['pdpStatus'], [InvoicingSetting::STATUS_SUSPENDED]) and
			$this->isFromConnectedPartner() and
			$this->isStatusUnderway(InvoicingSetting::STATUS_COMPLETED) === FALSE
		);

	}

	/**
	 * Marquer ANNULEE
	 * Uniquement pour les factures émises, non réglées
	 * @return bool
	 */
	public function acceptCancel(): bool {

		$this->expects(['direction', 'pdpPaymentStatus', 'status']);

		return (
			$this['direction'] === Invoicing::OUT and
			$this->isUnread() === FALSE and
			in_array($this['pdpPaymentStatus'], [Invoicing::PAID, Invoicing::PARTIAL_PAID, Invoicing::OVERPAID]) === FALSE and
			$this->isFromConnectedPartner()
		);

	}

	public static function properties(\PropertyList $l): void {

		$l->property('seller')
			->addAfterCast('direction', function(\thirdParty\ThirdParty $eThirdPartySeller, \PropertyList $l): bool {

				if($l->for === 'create') {
					return TRUE;
				}

				if($this['direction'] === Invoicing::IN) {
					return $eThirdPartySeller->notEmpty();
				}

				return $eThirdPartySeller->empty();

			});

		$l->property('buyer')
			->addAfterCast('direction', function(\thirdParty\ThirdParty $eThirdPartyBuyer, \PropertyList $l): bool {

				if($l->for === 'create') {
					return TRUE;
				}

				if($this['direction'] === Invoicing::OUT) {
					return $eThirdPartyBuyer->notEmpty();
				}

				return $eThirdPartyBuyer->empty();

			});

	}
}
?>

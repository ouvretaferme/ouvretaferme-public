<?php
namespace payment;

/**
 * Le remboursement d'une vente par la carte qui l'a payée en ligne, et la contestation de ce paiement : ce que seul un
 * prestataire propose, qui n'entre donc pas dans le contrat commun de PartnerLib.
 *
 * payment ne nomme pas le prestataire : il se déclare en répondant à l'événement `getOnlineRefund` par un observateur
 * `lib/Payment.o.php` de son package, qui rend sa classe, fille de OnlineRefundProviderLib. Une installation en déclare
 * au plus un.
 *
 * Sans déclaration, aucune vente ne se rembourse en ligne : les lectures rendent un règlement vide, 0.0, FALSE ou [].
 * Une écriture qui suppose une demande de remboursement lève PartnerException, sans rien écrire : une demande partie
 * chez le prestataire reste en attente, jamais close ni annulée. Ce qui ne lit que les demandes posées dans la colonne
 * ouverte `onlineCheckoutId` reste ici, entier, sans prestataire (`excludeRequested()`), comme le tri des documents
 * proposés à un remboursement déjà parti (`excludeDeducted()`).
 *
 * Le registre ne dépend d'aucune structure : ce sont des déclarations de code, identiques pour tous les tenants,
 * d'où la mémoïsation statique sans index.
 *
 * Tests : `payment/test/Partner.t.php`, `payment/test/PartnerEmpty.t.php`.
 */
class OnlineRefundLib {

	use \Notifiable;

	private static ?array $onlineRefund = NULL;

	/**
	 * @return class-string<OnlineRefundProviderLib>|NULL
	 */
	public static function getProvider(): ?string {

		return array_first(self::$onlineRefund ??= self::notifyProvider('getOnlineRefund', OnlineRefundProviderLib::class));

	}

	public static function getRefundable(\selling\Sale $eSale): Payment {

		$provider = self::getProvider();

		return ($provider === NULL) ? new Payment() : $provider::getRefundable($eSale);

	}

	public static function getRefundableSale(\selling\Sale $eSale): Payment {

		$provider = self::getProvider();

		return ($provider === NULL) ? new Payment() : $provider::getRefundableSale($eSale);

	}

	public static function getRemaining(Payment $ePayment): float {

		$provider = self::getProvider();

		return ($provider === NULL) ? 0.0 : $provider::getRemaining($ePayment);

	}

	public static function isOffered(\selling\Sale $eSale): bool {

		$provider = self::getProvider();

		return ($provider === NULL) ? FALSE : $provider::isOffered($eSale);

	}

	public static function getOwedByElement(\selling\Sale|\selling\Invoice $e): array {

		$provider = self::getProvider();

		return ($provider === NULL) ? [] : $provider::getOwedByElement($e);

	}

	public static function isDisputeLost(Payment $ePayment): bool {

		$provider = self::getProvider();

		return ($provider === NULL) ? FALSE : $provider::isDisputeLost($ePayment);

	}

	// Sans prestataire, la sélection n'ajoute rien, et les lectures qui suivent rendent FALSE, NULL ou [] sans lire la clé
	public static function selectCharge(): array {

		$provider = self::getProvider();

		return ($provider === NULL) ? [] : $provider::selectCharge();

	}

	public static function hasCharge(Payment $ePayment): bool {

		$provider = self::getProvider();

		return ($provider === NULL) ? FALSE : $provider::hasCharge($ePayment);

	}

	public static function getRefunded(Payment $ePayment): ?array {

		$provider = self::getProvider();

		return ($provider === NULL) ? NULL : $provider::getRefunded($ePayment);

	}

	public static function getCreditNoteDate(Payment $ePayment): ?string {

		$provider = self::getProvider();

		return ($provider === NULL) ? NULL : $provider::getCreditNoteDate($ePayment);

	}

	/**
	 * Sans prestataire, rien n'est perdu : une place dont la carte a été rendue chez un prestataire retiré depuis compte
	 * payée (`DateEnrollmentSaleLib::isPaid()`). Seule une installation qui retire un connecteur déjà utilisé le voit,
	 * aucune charge ne s'écrivant sans lui.
	 */
	public static function getLostBySales(\Collection $cSale): array {

		$provider = self::getProvider();

		return ($provider === NULL or $cSale->empty()) ? [] : $provider::getLostBySales($cSale);

	}

	// Sans prestataire, rien n'en tient la trace : il n'y a rien à oublier
	public static function deleteByPayment(Payment $ePayment): void {

		$provider = self::getProvider();

		if($provider !== NULL) {
			$provider::deleteByPayment($ePayment);
		}

	}

	/*
	 * Les quatre écritures qui suivent n'ont de sens que sur un règlement rendu par le prestataire. Sans lui, un appel
	 * vient d'un identifiant posté à la main ou d'un processus qui garde l'ancienne déclaration : il refuse avant
	 * toute écriture.
	 */
	public static function lockRefund(\selling\Sale $eSaleOrigin, Payment $ePaymentOrigin): bool {

		$provider = self::getProvider();

		if($provider === NULL) {
			PartnerLib::missing('lockRefund');
		}

		return $provider::lockRefund($eSaleOrigin, $ePaymentOrigin);

	}

	public static function claim(\selling\Sale $eSale, string $key): Payment {

		$provider = self::getProvider();

		if($provider === NULL) {
			PartnerLib::missing('claim');
		}

		return $provider::claim($eSale, $key);

	}

	public static function getPaymentForCreditNote(\selling\Sale $eSale, int $paymentId): Payment {

		$provider = self::getProvider();

		if($provider === NULL) {
			PartnerLib::missing('getPaymentForCreditNote');
		}

		return $provider::getPaymentForCreditNote($eSale, $paymentId);

	}

	public static function createRefunded(\selling\Sale $eSale, Payment $ePaymentOrigin): void {

		$provider = self::getProvider();

		if($provider === NULL) {
			PartnerLib::missing('createRefunded');
		}

		$provider::createRefunded($eSale, $ePaymentOrigin);

	}

	/**
	 * Retire d'une liste de documents les avoirs, et les factures d'avoirs, dont le remboursement est demandé en ligne :
	 * un règlement de plus y remplacerait la demande, ou compterait le remboursement deux fois. `$pendingOnly` ne retire
	 * que les demandes qui attendent encore le prestataire. La structure de la lecture est celle de chaque document,
	 * jamais celle de la session : la facturation tourne aussi sans structure connectée (abonnements, commission SumUp).
	 *
	 * Avec `$lock`, les ventes des documents puis leurs demandes se relisent verrouillées, dans la transaction de
	 * l'appelant, qui écrit ensuite : `claim()` verrouille l'avoir avant de poser la sienne, l'un attend l'autre.
	 *
	 * Elle ne lit que le préfixe des demandes dans `onlineCheckoutId` et le verrou des ventes : elle vaut sans prestataire,
	 * une demande posée avant qu'il soit retiré gardant son document hors de la liste.
	 */
	public static function excludeRequested(\Collection $cElement, bool $pendingOnly, bool $lock = FALSE): \Collection {

		if(
			$lock and
			Payment::model()->inTransaction() === FALSE
		) {
			throw new \Exception(__METHOD__.'() locks outside a transaction');
		}

		$sales = [];
		$structures = [];

		foreach($cElement as $eElement) {

			$salesElement = self::getSaleIds($eElement);

			if($salesElement !== []) {
				$sales = array_merge($sales, $salesElement);
				$structures[] = self::getDocumentStructure($eElement)['id'];
			}

		}

		if($sales === []) {
			return $cElement;
		}

		sort($sales);

		if($lock) {

			$cSaleLocked = \selling\Sale::model()
				->select(['id', 'paymentStatus'])
				->whereId('IN', $sales)
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection();

			$sales = PaymentTransactionLib::filterWithPayment($cSaleLocked)->getIds();

			if($sales === []) {
				return $cElement;
			}

		}

		$mPayment = Payment::model()
			->select('sale')
			->whereStructure('IN', array_unique($structures))
			->whereSale('IN', $sales)
			->whereOnlineCheckoutId('LIKE', Payment::REFUND_KEY_PREFIX.'%')
			->whereStatus(Payment::NOT_PAID, if: $pendingOnly);

		if($lock) {
			$mPayment->option('for-update');
		}

		$salesRequested = $mPayment
			->getColumn('sale')
			->getIds();

		return $cElement->find(fn(\Element $eElement) => array_intersect(self::getSaleIds($eElement), $salesRequested) === []);

	}

	/**
	 * Les documents proposés pour un remboursement, sans l'avoir déduit de ce que doit l'abonnement
	 * (`\pass\PaymentLib::getCreditNotesDeducted()`), qui ne rend pas d'argent au client. Un avoir déduit que la structure a
	 * quand même remboursé porte ce règlement, et c'est lui que la transaction rapproche.
	 */
	public static function excludeDeducted(\Collection $cElement): \Collection {

		$sales = array_merge(...$cElement->makeArray(fn(\Element $eElement) => self::getSaleIds($eElement)));

		if($sales === []) {
			return $cElement;
		}

		$cSaleCredit = \selling\Sale::model()
			->select(['id', 'duplicateOf'])
			->whereId('IN', $sales)
			->wherePass('!=', NULL)
			->whereDuplicateOf('!=', NULL)
			->getCollection();

		if($cSaleCredit->empty()) {
			return $cElement;
		}

		$salesDeducted = \pass\PaymentLib::getCreditNotesDeducted($cSaleCredit)->getIds();

		return $cElement->find(fn(\Element $eElement) => array_intersect(self::getSaleIds($eElement), $salesDeducted) === []);

	}

	/** Les ventes d'un document, par la facture qu'il transmet s'il est une facture électronique. */
	private static function getSaleIds(\Element $eElement): array {

		if($eElement instanceof \selling\Sale) {
			return [$eElement['id']];
		}

		$eInvoice = ($eElement instanceof \invoicing\Invoicing) ? $eElement['invoice'] : $eElement;

		return $eInvoice->empty() ? [] : $eInvoice['sales'];

	}

	// Une facture reçue n'a pas de facture de vente : elle n'arrive ici qu'après `getSaleIds()`, qui ne lui rend rien.
	private static function getDocumentStructure(\Element $eElement): \structure\Structure {

		$eDocument = ($eElement instanceof \invoicing\Invoicing) ? $eElement['invoice'] : $eElement;
		$eDocument->expects(['structure']);

		return $eDocument['structure'];

	}

}
?>

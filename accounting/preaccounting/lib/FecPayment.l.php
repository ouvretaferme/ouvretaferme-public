<?php
namespace preaccounting;

class FecPaymentLib extends FecLib {

	protected bool $forImport = TRUE;

	private \journal\JournalCode $eJournalCode;

	// La cause qui retient le règlement d'une vente en autoconsommation, par règlement (generateSelfConsumptionPaymentData())
	private array $missingByPayment = [];

	public function __construct(
		protected \Collection $cAccount,
		private \Collection $cPayment = new \Collection(),
	) {

		$this->eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_SELL);

	}

	/**
	 * La date à laquelle le règlement est réputé fait : la sienne, sinon celle de son document.
	 */
	private static function getReferenceDate(\payment\Payment $ePayment): string {

		return $ePayment['paidAt'] ?? self::getDocumentDate($ePayment->getElement());

	}

	/**
	 * La date à laquelle le règlement entre en comptabilité : celle de son mouvement bancaire, à défaut
	 * getReferenceDate(). C'est elle qui choisit l'exercice du règlement à l'import, et la clôture la lit
	 * pour savoir ce qui restait dû au dernier jour (`financialYear\ClosingAccrualLib`) : une seule
	 * règle, sans quoi un règlement daté de N dont le mouvement tombe en N+1 compterait dans l'un et pas
	 * dans l'autre.
	 */
	public static function getPaymentDate(\payment\Payment $ePayment): string {

		return $ePayment['cashflow']->notEmpty() ? $ePayment['cashflow']['date'] : self::getReferenceDate($ePayment);

	}

	/**
	 * La date de la pièce que generate() écrit : celle du mouvement bancaire pour un règlement qui solde un tiers
	 * (isAccrualPayment()) ou qui compte au jour de la banque (isEnteredByBank()), la sienne sinon. Elle choisit le mois où
	 * la synthèse et l'écran proposent le règlement (PaymentLib::getEntryDates()) et l'exercice où l'import l'écrit
	 * (ImportLib::importPayment()) : un mois choisi sur une autre date écrirait hors de son exercice, et l'import de tout le
	 * mois s'arrêterait.
	 *
	 * Sans exercice à la date du mouvement, rien ne dit encore si le règlement solde un tiers : noté dans un exercice à
	 * l'engagement, il attend cet exercice, au lieu d'entrer dans le sien avec le produit de son document.
	 */
	public static function getEntryDate(\payment\Payment $ePayment, \Collection $cFinancialYear = new \Collection()): string {

		$referenceDate = self::getReferenceDate($ePayment);
		$paymentDate = self::getPaymentDate($ePayment);

		if(
			$paymentDate === $referenceDate or
			($ePayment['source'] === \payment\Payment::SALE and \financialYear\ClosingSelfConsumptionLib::isDeclared($ePayment['sale']))
		) {
			return $referenceDate;
		}

		if(self::isAccrualPayment($ePayment, $cFinancialYear)) {
			return $paymentDate;
		}

		if(
			\financialYear\FinancialYearLib::getFinancialYearForDate($paymentDate, $cFinancialYear)->empty() and
			self::isAccrual(\financialYear\FinancialYearLib::getFinancialYearForDate($referenceDate, $cFinancialYear)) and
			self::isSpotSale($ePayment->getElement()) === FALSE
		) {
			return $paymentDate;
		}

		return self::isEnteredByBank($ePayment, $cFinancialYear) ? $paymentDate : $referenceDate;

	}

	/**
	 * Le règlement, noté un jour et inscrit au compte bancaire un autre, entre-t-il en comptabilité au jour de la banque ?
	 *
	 * Un virement ou un prélèvement est encaissé le jour où la somme est inscrite au compte (BOI-TVA-BASE-20-20, § 50 ;
	 * BOI-BA-REG-10-20-10, § 90), et un mode que rien ne définit se lit de même. Un chèque et des espèces sont encaissés à
	 * leur remise (mêmes textes, § 40 et § 90) : ils gardent leur date, comme une carte. Quand l'exercice de cette date
	 * est clos, plus aucun mois ne les prendrait : le jour de la banque sert alors de secours, et la taxe d'un chèque est
	 * déclarée en retard, une seule fois.
	 *
	 * Le jour de la banque ne vaut ni dans un exercice clos ni avant le premier exercice, où rien ne s'écrirait. Sans
	 * exercice encore ouvert à ce jour, le virement l'attend. Une vente sans tiers d'un exercice à l'engagement garde sa
	 * date, qui est celle de son produit. Un règlement importé garde la date de sa pièce, exercice rouvert ou non : l'import
	 * l'a clos. Celui qui ne l'est pas a été importé avant que l'import ne close, et reste au mois où il est affiché.
	 */
	private static function isEnteredByBank(\payment\Payment $ePayment, \Collection $cFinancialYear): bool {

		if(
			$ePayment['cashflow']->empty() or
			$ePayment['paidAt'] === NULL or
			$ePayment['cashflow']['date'] === $ePayment['paidAt'] or
			($ePayment['source'] === \payment\Payment::SALE and \financialYear\ClosingSelfConsumptionLib::isDeclared($ePayment['sale']))
		) {
			return FALSE;
		}

		if($ePayment['accountingHash'] !== NULL) {
			return ($ePayment['closed'] and self::isWrittenByBank($ePayment));
		}

		$eFinancialYearNoted = \financialYear\FinancialYearLib::getFinancialYearForDate($ePayment['paidAt'], $cFinancialYear);
		$eFinancialYearBank = \financialYear\FinancialYearLib::getFinancialYearForDate($ePayment['cashflow']['date'], $cFinancialYear);

		if($eFinancialYearBank->empty()) {
			if($ePayment['cashflow']['date'] < $ePayment['paidAt']) {
				return FALSE;
			}
		} else if($eFinancialYearBank->acceptAdd() === FALSE) {
			return FALSE;
		}

		if(
			$eFinancialYearNoted->notEmpty() and
			$eFinancialYearNoted->acceptAdd() === FALSE
		) {
			return $eFinancialYearBank->notEmpty();
		}

		$eMethod = \payment\MethodLib::ask($ePayment['method'], $ePayment['structure']);

		if(
			$eMethod->notEmpty() and
			($eMethod->isCard() or in_array($eMethod['fqn'], [\payment\MethodLib::CHECK, \payment\MethodLib::CASH], TRUE))
		) {
			return FALSE;
		}

		return (self::isAccrual($eFinancialYearNoted) and self::isSpotSale($ePayment->getElement())) === FALSE;

	}

	/** La pièce du règlement importé est-elle au jour de la banque ? */
	private static function isWrittenByBank(\payment\Payment $ePayment): bool {

		if($ePayment->offsetExists('isWrittenByBank') === FALSE) {
			self::fillWrittenByBank(new \Collection([$ePayment]));
		}

		return $ePayment['isWrittenByBank'];

	}

	private static function fillWrittenByBank(\Collection $cPayment): void {

		$cPaymentMoved = $cPayment->find(fn(\payment\Payment $ePayment) => (
			$ePayment['accountingHash'] !== NULL and
			$ePayment['closed'] and
			$ePayment['cashflow']->notEmpty() and
			$ePayment['cashflow']['date'] !== $ePayment['paidAt']
		), clone: FALSE);

		if($cPaymentMoved->empty()) {
			return;
		}

		$ccOperation = \journal\Operation::model()
			->select(['id', 'hash', 'date'])
			->whereHash('IN', $cPaymentMoved->getColumn('accountingHash'))
			->getCollection(index: ['hash', 'id']);

		foreach($cPaymentMoved as $ePayment) {

			$hash = $ePayment['accountingHash'];

			$ePayment['isWrittenByBank'] = (
				$ccOperation->offsetExists($hash) and
				$ccOperation[$hash]->contains(fn(\journal\Operation $eOperation) => $eOperation['date'] === $ePayment['cashflow']['date'])
			);

		}

	}

	/**
	 * Ce que getEntryDate() et isAccrualPayment() lisent des règlements, chargés avec ResumeLib::getPaymentSelection().
	 * Chaque règlement a sa copie de la vente, et chaque copie est lue.
	 */
	public static function fillEntryDate(\Collection $cPayment, \Collection $cFinancialYear): void {

		$cSale = new \Collection();

		foreach($cPayment as $ePayment) {
			if($ePayment['source'] === \payment\Payment::SALE) {
				$cSale[] = $ePayment['sale'];
			}
		}

		\financialYear\ClosingSelfConsumptionLib::fillDeclared($cSale, $cFinancialYear);
		\pass\PaymentLib::fillPaymentMode($cSale);
		self::fillDelivery($cPayment);
		self::fillAccrualImportableByPayments($cPayment, $cFinancialYear);
		self::fillWrittenByBank($cPayment);

	}

	/**
	 * Le débit de la cagnotte qui règle la part d'une livraison faite d'un abonnement (`\pass\PassLib::debitWallet()`)
	 * porte le produit de cette part, quelle que soit la tenue : la vente de la souscription n'entre jamais comme pièce
	 * (`SaleLib::filterForAccountingCheck()`), il n'a donc ni tiers à solder ni pièce à attendre. La part livrée qu'aucun
	 * débit importé ne porte se constate au 4181 à la clôture (`\financialYear\ClosingAccrualLib::getPassSales()`) (CGI,
	 * art. 38, 2 bis ; PCG, compte 418). La vente du règlement porte le mode de règlement de son offre, lu pour tous les
	 * règlements avant la boucle qui les juge (`\pass\PaymentLib::fillPaymentMode()`).
	 */
	public static function isPassWalletShare(\payment\Payment $ePayment): bool {

		$ePayment->expects(['source']);

		if($ePayment['source'] !== \payment\Payment::SALE) {
			return FALSE;
		}

		return $ePayment['sale']->isPassWallet();

	}

	/**
	 * Un règlement prend la pièce d'engagement quand il solde une pièce de tiers, écrite ou à venir :
	 * celle d'un document entré à l'engagement ou constaté à la clôture de son exercice
	 * (acceptSettlement(), D19), ou, dans un exercice à l'engagement, celle d'un document qui peut encore
	 * entrer et qu'il attend (ImportLib::isDocumentPending()). Sinon il prend la pièce de trésorerie,
	 * qui porte le produit avec lui : document antérieur à tout exercice (D18), ou resté sur le circuit
	 * d'aujourd'hui. C'est l'exercice du mouvement bancaire qui date le règlement, à défaut sa date, à
	 * défaut celle du document. Payment::getAccountingGap() lit la même règle pour juger l'écart de
	 * règlement (D9).
	 */
	public static function isAccrualPayment(\payment\Payment $ePayment, \Collection $cFinancialYear = new \Collection()): bool {

		$ePayment->expects(['paidAt', 'cashflow']);

		if(self::isPassWalletShare($ePayment) or self::isAdvancePayment($ePayment, $cFinancialYear)) {
			return FALSE;
		}

		$eDocument = $ePayment->getElement();

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::getPaymentDate($ePayment), $cFinancialYear);

		return (
			self::acceptSettlement($eDocument, $eFinancialYear, $cFinancialYear)
			or (self::acceptAccrualImportBefore($eDocument, $eFinancialYear) and self::acceptAccrualImport($eDocument, $cFinancialYear) and self::isAccrualImportable($eDocument, $eFinancialYear))
			or self::isAwaitingClosing($ePayment, $cFinancialYear)
		);

	}

	/**
	 * Le règlement, reçu ou versé dans un exercice à l'engagement encore ouvert, précède un document daté après la fin
	 * de cet exercice et une livraison qui n'y tombe pas : c'est une avance sur une commande, et non le prix d'un bien
	 * livré ou d'un service rendu dans l'exercice. Sa pièce porte le 4191 reçu ou le 409 versé au lieu du produit ou de
	 * la charge (C. com., art. L123-13 et L123-21 ; CGI, art. 38, 2 bis), et la pièce du document la reprend
	 * (generateAdvanceTakeover()). Livré dans l'exercice, il garde la pièce de trésorerie, son produit acquis à la
	 * livraison ; une livraison qu'OTF ne connaît pas fait un acompte, que la clôture constate au besoin.
	 *
	 * La livraison n'est lue que pour un document daté après l'exercice du règlement : celle d'une facture se pose
	 * avant, par fillDelivery(). Un document de l'exercice du règlement fait un acompte sous l'option pour les débits
	 * seulement, pour la taxe (isDebitAdvancePayment()).
	 *
	 * Limite : un document de N+1 déjà importé quand son règlement de N l'est ne fait pas d'acompte, et le règlement
	 * s'écrit 512/411 par generateAccrualPaymentData(), comme avant cette règle. La TVA d'un acompte sur des biens, ou
	 * sur des services sous l'option pour les débits, n'entre alors qu'en N+1 ; à l'encaissement, le 44588 reste
	 * débiteur au bilan de N, et le 411 créditeur y tient la place du 4191.
	 */
	public static function isAdvancePayment(\payment\Payment $ePayment, \Collection $cFinancialYear = new \Collection()): bool {

		$ePayment->expects(['source', 'paidAt', 'cashflow']);

		if(in_array($ePayment['source'], [\payment\Payment::SALE, \payment\Payment::INVOICE, \payment\Payment::INVOICING], TRUE) === FALSE) {
			return FALSE;
		}

		$eDocument = $ePayment->getElement();

		$eDocument->expects(['accountingHash']);

		if(
			$eDocument['accountingHash'] !== NULL or
			self::isSpotSale($eDocument) or
			self::isDepositDocument($eDocument) or
			($eDocument instanceof \invoicing\Invoicing and $eDocument->isDead())
		) {
			return FALSE;
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::getPaymentDate($ePayment), $cFinancialYear);

		if(
			self::isAccrual($eFinancialYear) === FALSE or
			$eFinancialYear->acceptAdd() === FALSE
		) {
			return FALSE;
		}

		if(self::getDocumentDate($eDocument) <= $eFinancialYear['endDate']) {
			return self::isDebitAdvancePayment($ePayment, $eDocument);
		}

		// L'exercice du document reprend l'acompte par sa pièce, qu'un exercice en trésorerie ou au livre des recettes n'écrit
		// pas : le produit n'entrerait dans aucun exercice. Un exercice que la structure n'a pas encore ouvert suit celui du
		// règlement, la tenue d'un exercice suivant celle du précédent sauf changement déclaré
		$eFinancialYearDocument = \financialYear\FinancialYearLib::getFinancialYearForDate(self::getDocumentDate($eDocument), $cFinancialYear);

		if($eFinancialYearDocument->notEmpty() and self::isAccrual($eFinancialYearDocument) === FALSE) {
			return FALSE;
		}

		$deliveredAt = self::getDeliveryDate($eDocument);

		return ($deliveredAt === NULL or $deliveredAt > $eFinancialYear['endDate']);

	}

	/**
	 * Dans l'exercice du règlement, le règlement d'une vente reçu avant le mois de son document en est l'acompte pour la
	 * TVA : la taxe d'un acompte est exigible à son encaissement, à concurrence du montant encaissé, pour un bien (CGI,
	 * art. 269, 2, a ; repris au 1er janvier 2027 par CIBS, art. L214-2) comme pour une prestation (CGI, art. 269, 2, c ;
	 * repris au 1er janvier 2027 par CIBS, art. L214-6). Aux encaissements, la pièce du règlement fait déjà passer la taxe
	 * de l'attente au collecté à sa date. Sous l'option pour les débits, la pièce du document écrit la sienne au 44571 à
	 * la date du document : le règlement entre alors en acompte, au 4191 avec sa taxe, et la pièce du document le reprend
	 * (generateAdvanceTakeover()), comme d'un exercice au suivant. Reçu le mois de son document, il l'attend : la taxe
	 * tombe dans le même mois.
	 *
	 * Le produit reste dans l'exercice, la livraison n'y change rien et ne se lit pas. Livré avant le règlement, un bien
	 * a sa taxe exigible à la livraison (CGI, art. 269, 2, a ; repris au 1er janvier 2027 par CIBS, art. L214-2) : la
	 * déclarer au règlement la retarde moins que la déclarer au document, et ne l'avance jamais.
	 *
	 * Restent hors de la règle une structure non redevable de la TVA à la date du règlement, qui n'a rien à déclarer,
	 * l'achat, dont la taxe attend la facture pour se déduire (`$isVatDeferred` de generateFecData()), et le débit d'une
	 * cagnotte : la structure a encaissé l'argent à la recharge, sans vente désignée, et le débit qui l'affecte à
	 * celle-ci n'est pas lu ici comme l'encaissement d'un acompte. Il attend son document comme avant cette règle.
	 */
	private static function isDebitAdvancePayment(\payment\Payment $ePayment, \selling\Invoice|\invoicing\Invoicing|\selling\Sale $eDocument): bool {

		$ePayment->expects(['methodWallet']);

		if(
			$ePayment['methodWallet']->notEmpty() or
			($eDocument instanceof \invoicing\Invoicing and $eDocument->isBuyer())
		) {
			return FALSE;
		}

		$paymentDate = self::getPaymentDate($ePayment);

		if(substr(self::getDocumentDate($eDocument), 0, 7) <= substr($paymentDate, 0, 7)) {
			return FALSE;
		}

		// La configuration se lit à deux dates, chacune par son historique : la réponse reste sur le règlement, que l'import,
		// la synthèse et l'écart de règlement interrogent tour à tour dans la même requête
		$key = $paymentDate.'|'.self::getDocumentDate($eDocument);

		if(($ePayment['debitAdvanceVat'] ?? NULL) === NULL or $ePayment['debitAdvanceVat']['key'] !== $key) {
			$ePayment['debitAdvanceVat'] = [
				'key' => $key,
				'value' => (
					\structure\ConfigurationLib::getConfigurationForDate(\structure\Structure::getConnected(), 'hasVat', $paymentDate) === TRUE and
					self::getSaleVatPendingAccount($eDocument) === NULL
				),
			];
		}

		return $ePayment['debitAdvanceVat']['value'];

	}

	/**
	 * isDebitAdvancePayment() pour une sélection SQL, qui ne lit pas la configuration date par date : la structure est
	 * redevable de la TVA au premier et au dernier jour des règlements, et sous l'option pour les débits au premier jour
	 * des règlements et au dernier de l'exercice, où tombent les documents. Un changement daté entre ces bornes n'est
	 * pas lu : la synthèse compte alors prêt un règlement que l'écran du mois fait attendre, ou l'inverse.
	 */
	public static function acceptDebitAdvance(\structure\Structure $eStructure, string $from, string $to, string $end): bool {

		$hasVat = \structure\ConfigurationLib::getConfigurationForDates($eStructure, 'hasVat', [$from, $to]);

		if($hasVat[$from] !== TRUE or $hasVat[$to] !== TRUE) {
			return FALSE;
		}

		return (array_values(array_unique(\structure\ConfigurationLib::getVatChargeabilityByDates($eStructure, [$from, $end]))) === [\structure\Configuration::DEBIT]);

	}

	/**
	 * La dernière livraison que le document dit, NULL quand il n'en dit rien : la vente livrée, la dernière des ventes
	 * d'une facture (fillDelivery()), la fin de la période de service d'une facture électronique.
	 */
	private static function getDeliveryDate(\selling\Invoice|\invoicing\Invoicing|\selling\Sale $eDocument): ?string {

		$property = match($eDocument::class) {
			\selling\Sale::class => 'deliveredAt',
			\selling\Invoice::class => 'lastDeliveredAt',
			\invoicing\Invoicing::class => 'periodEndDate',
		};

		$eDocument->expects([$property]);

		return $eDocument[$property];

	}

	/**
	 * Pose sur la facture de chaque règlement la date de sa dernière livraison (`lastDeliveredAt`), que
	 * isAdvancePayment() lit : une requête pour toutes, avant la boucle qui juge les règlements, comme
	 * `\pass\PaymentLib::fillPaymentMode()`. Les ventes et la facture vivent dans la base commune.
	 */
	public static function fillDelivery(\Collection $cPayment): void {

		$cInvoice = new \Collection();

		foreach($cPayment as $ePayment) {
			if($ePayment['source'] === \payment\Payment::INVOICE) {
				$cInvoice[] = $ePayment['invoice'];
			}
		}

		self::fillInvoicesDelivery($cInvoice);

	}

	/** fillDelivery() sur des factures. */
	public static function fillInvoicesDelivery(\Collection $cInvoice): void {

		$invoiceIds = array_values(array_unique($cInvoice->getIds()));

		if($invoiceIds === []) {
			return;
		}

		$cSale = \selling\Sale::model()
			->select([
				'invoice',
				'lastDeliveredAt' => new \Sql('MAX(deliveredAt)', 'string'),
			])
			->whereInvoice('IN', $invoiceIds)
			->group('invoice')
			->getCollection();

		$deliveries = array_fill_keys($invoiceIds, NULL);

		foreach($cSale as $eSale) {
			$deliveries[$eSale['invoice']['id']] = $eSale['lastDeliveredAt'];
		}

		// Une facture sans vente ne dit aucune livraison
		foreach($cInvoice as $eInvoice) {
			$eInvoice['lastDeliveredAt'] = $deliveries[$eInvoice['id']];
		}

	}

	/**
	 * L'exercice du règlement peut attendre la pièce de tiers du document : il est à l'engagement, ou,
	 * en comptabilité complète tenue en trésorerie, il suit l'exercice à l'engagement du document. Le
	 * document entré à sa date, le règlement solde son tiers quelle que soit la tenue de son propre
	 * exercice (D19) ; passé avant lui, il écrirait le produit dans l'exercice suivant et le document
	 * ne pourrait plus entrer (acceptAccrualDocument()). Un règlement antérieur au document reste au
	 * circuit de sa tenue.
	 *
	 * Au livre des recettes du micro-BA, il attend de même le document qui peut encore entrer à l'engagement : écrit
	 * avant lui, sa taxe et sa recette restent à leur date (isAccrualImportable()).
	 */
	private static function acceptAccrualImportBefore(\selling\Invoice|\invoicing\Invoicing|\selling\Sale $eDocument, \financialYear\FinancialYear $eFinancialYear): bool {

		if(self::isAccrual($eFinancialYear)) {
			return TRUE;
		}

		return (
			$eFinancialYear->notEmpty()
			and ($eFinancialYear->isCashReceipts() === FALSE or self::isReceiptYear($eFinancialYear))
			and self::getDocumentDate($eDocument) < $eFinancialYear['startDate']
		);

	}

	/**
	 * Au livre des recettes, le document que l'import à l'engagement écrira encore (FecLib::getAccrualImportableIds()),
	 * lu sur le champ que fillAccrualImportable() a posé : un appelant qui ne l'a pas posé lève une erreur plutôt que
	 * de répondre faux. Ailleurs, acceptAccrualImport() suffit.
	 */
	private static function isAccrualImportable(\selling\Invoice|\invoicing\Invoicing|\selling\Sale $eDocument, \financialYear\FinancialYear $eFinancialYear): bool {

		if(self::isReceiptYear($eFinancialYear) === FALSE) {
			return TRUE;
		}

		$eDocument->expects(['accrualImportable']);

		return $eDocument['accrualImportable'];

	}

	/** Le règlement d'un document de tiers, daté d'un exercice au livre des recettes : sa pièce n'a pas toujours de ligne de tiers (isReceiptSettlement()). */
	public static function isReceiptPayment(\payment\Payment $ePayment, \Collection $cFinancialYear = new \Collection()): bool {

		// Une structure qui n'a jamais tenu de livre des recettes au micro-BA ne lit pas la date du règlement
		return (
			($cFinancialYear->empty() ? \financialYear\FinancialYearLib::getAll() : $cFinancialYear)->contains(fn(\financialYear\FinancialYear $eFinancialYear) => self::isReceiptYear($eFinancialYear))
			and self::isReceiptYear(\financialYear\FinancialYearLib::getFinancialYearForDate(self::getPaymentDate($ePayment), $cFinancialYear))
			and self::isAccrualPayment($ePayment, $cFinancialYear)
		);

	}

	/**
	 * Le règlement, daté d'un exercice à l'engagement, attend la clôture de l'exercice de son document,
	 * tenu en trésorerie en comptabilité complète et encore ouvert : c'est elle qui constate ce qui
	 * reste dû au dernier jour (`financialYear\ClosingAccrualLib::getCandidates()`), et le règlement
	 * solde ensuite cette constatation (isAccruedAtClosing()). Passé avant elle, il porterait le
	 * produit dans l'exercice du règlement, et la clôture le constaterait une seconde fois. Un document
	 * qui a son empreinte est entré par le cahier de caisse, avec son produit.
	 */
	public static function isAwaitingClosing(\payment\Payment $ePayment, \Collection $cFinancialYear = new \Collection()): bool {

		if(self::getAwaitedFinancialYear($ePayment->getElement(), $cFinancialYear)->empty()) {
			return FALSE;
		}

		return self::isAccrual(\financialYear\FinancialYearLib::getFinancialYearForDate(self::getPaymentDate($ePayment), $cFinancialYear));

	}

	/**
	 * L'exercice dont la clôture doit constater le document avant que ses règlements d'un exercice à
	 * l'engagement s'importent (isAwaitingClosing()), vide quand aucune clôture n'est attendue.
	 */
	public static function getAwaitedFinancialYear(\selling\Invoice|\invoicing\Invoicing|\selling\Sale $eDocument, \Collection $cFinancialYear = new \Collection()): \financialYear\FinancialYear {

		$eDocument->expects(['accountingHash']);

		if(
			self::isSpotSale($eDocument)
			or $eDocument['accountingHash'] !== NULL
			or ($eDocument instanceof \invoicing\Invoicing and $eDocument->isDead())
		) {
			return new \financialYear\FinancialYear();
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::getDocumentDate($eDocument), $cFinancialYear);

		return self::isClosingAwaited($eFinancialYear) ? $eFinancialYear : new \financialYear\FinancialYear();

	}

	/** Un exercice tenu en trésorerie en comptabilité complète, encore ouvert : sa clôture constatera ce qui reste dû. */
	private static function isClosingAwaited(\financialYear\FinancialYear $eFinancialYear): bool {

		return (
			$eFinancialYear->notEmpty()
			and $eFinancialYear->isCashReceipts() === FALSE
			and $eFinancialYear->isCashAccounting()
			and $eFinancialYear->acceptAdd()
		);

	}

	/**
	 * Les périodes des exercices dont la clôture est attendue (isClosingAwaited()), pour une sélection
	 * SQL qui ne connaît que la date du document : `[[début, fin], …]`.
	 */
	public static function getAwaitedClosingPeriods(\Collection $cFinancialYear): array {

		$periods = [];

		foreach($cFinancialYear as $eFinancialYear) {

			if(self::isClosingAwaited($eFinancialYear)) {
				$periods[] = [$eFinancialYear['startDate'], $eFinancialYear['endDate']];
			}

		}

		return $periods;

	}

	public function getMissingByPayment(): array {
		return $this->missingByPayment;
	}

	/**
	 * Un règlement dont une écriture enregistre déjà l'opération bancaire (CashflowEntryLib::fill()) n'écrit pas la banque
	 * une seconde fois. En trésorerie il n'écrit rien : la vente se lit dans cette écriture ou au compte du client. À
	 * l'engagement, la TVA que sa facture a mise en attente quitte l'attente à la date du règlement (article 269 du CGI, 2 ;
	 * repris au 1er janvier 2027 par CIBS, art. L214-2, et CIBS, art. L214-6), et aucune autre écriture ne la déclarerait : il
	 * en garde les lignes, que CashflowEntryLib::fillState() retire quand elles sont déjà écrites. L'acompte d'une vente
	 * (isAdvancePayment()) garde celles des encaissements, que fillState() signale sans les écrire.
	 */
	private function isVatOnly(\payment\Payment $ePayment): bool {

		return (
			($ePayment['cashflowEntry'] ?? NULL) !== NULL and
			($ePayment['source'] === \payment\Payment::SALE and \financialYear\ClosingSelfConsumptionLib::isDeclared($ePayment['sale'])) === FALSE and
			(
				self::isAccrualPayment($ePayment, $this->getFinancialYears()) or
				(self::isAdvancePayment($ePayment, $this->getFinancialYears()) and ($ePayment['source'] !== \payment\Payment::INVOICING or $ePayment['invoicing']->isBuyer() === FALSE))
			)
		);

	}

	public function generate(): array {

		$fecData = [];
		$nPayment = 0;
		$eJournalCodeBuy = NULL;

		$cInvoice = new \Collection();
		$cSale = new \Collection();
		$cInvoicing = new \Collection();

		foreach($this->cPayment as $ePayment) {
			if($ePayment['source'] === \payment\Payment::INVOICE) {
				$cInvoice[$ePayment['invoice']['id']] = $ePayment['invoice'];
			} else if($ePayment['source'] === \payment\Payment::INVOICING) {
				$cInvoicing[$ePayment['invoicing']['id']] = $ePayment['invoicing'];
			} else {
				$cSale[$ePayment['sale']['id']] = $ePayment['sale'];
			}
		}

		self::fillEntryDate($this->cPayment, $this->getFinancialYears());
		$this->loadDepositFinals($cInvoice->find(fn(\selling\Invoice $eInvoice) => $eInvoice['profile'] === \selling\Invoice::DEPOSIT)->getIds());
		$cccPaymentBySource = \payment\PaymentTransactionLib::getAllByElements($cInvoice, $cSale, $cInvoicing);
		self::loadAccruedSales($cInvoice, $this->getFinancialYears());
		$this->prepareVatDeducted($cInvoicing);
		self::fillCommission($this->cPayment);

		// Pré-chargement batch des items des lignes d'invoicing + injection du parent
		$cInvoicingLine = new \Collection();
		foreach($this->cPayment as $ePayment) {
			if($ePayment['source'] === \payment\Payment::INVOICING) {
				$cInvoicingLine[] = $ePayment['invoicing'];
			}
		}
		InvoicingLib::attachItemsToLines($cInvoicingLine);

		foreach($this->cPayment as $ePayment) {

			$isVatOnly = $this->isVatOnly($ePayment);

			if($isVatOnly === FALSE and ($ePayment['cashflowEntry'] ?? NULL) !== NULL) {
				continue;
			}

			if($ePayment['source'] === \payment\Payment::INVOICE) {

				$document = $ePayment['invoice']['number'] ?? '';

				$cItem = new \Collection();
				foreach($ePayment['invoice']['cSale']->getColumnCollection('cItem') as $itemCollection) {
					$cItem->mergeCollection($itemCollection);
				}
				$ePayment['invoice']['cItem'] = $cItem;

				$eElement = $ePayment['invoice'];
				$eCustomer = $eElement['customer'];

				$description = \selling\InvoiceUi::getName($ePayment['invoice']);

			} else if($ePayment['source'] === \payment\Payment::INVOICING) {

				$eElement = $ePayment['invoicing'];
				$eCustomer = new \selling\Customer();

				$document = $eElement['number'] ?? '';
				$description = \invoicing\InvoicingUi::getText($eElement);

			} else {

				$document = $ePayment['sale']['document'] ?? '';

				$eElement = $ePayment['sale'];
				$eCustomer = $eElement->getAccountingCustomer();
				$description = \selling\SaleUi::getName($ePayment['sale']);

			}

			$documentDate = self::getReferenceDate($ePayment);
			// Date de règlement (DateRglt)
			$paymentDate = self::getPaymentDate($ePayment);
			$referenceDate = self::isEnteredByBank($ePayment, $this->getFinancialYears()) ? $paymentDate : $documentDate;

			// Direction de l'écriture : OUT (vente, VEN/44571) par défaut, IN (achat, ACH/44566, sens inversé) pour les invoicing d'achat
			$isPurchase = FALSE;
			$isReversed = FALSE;
			$eJournalCode = $this->eJournalCode;
			$vatAccount = \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT;

			if($ePayment['source'] === \payment\Payment::INVOICING) {

				$compAuxLib = \invoicing\InvoicingUi::getThirdPartyCounterpart($eElement)['name'] ?? '';

				$isReversed = $eElement->isReversedEntry();

				if($eElement->isBuyer()) {
					$isPurchase = TRUE;
					$eJournalCode = ($eJournalCodeBuy ??= \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BUY));
					$vatAccount = \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT;
				}

			} else {

				$compAuxLib = ($eCustomer['name'] ?? '');

			}

			$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($referenceDate, $this->getFinancialYears());
			$isCashReceipts = $eFinancialYear->isCashReceipts();

			// Comme la ligne du cahier de caisse (`FecCashLib::generateSellingLines()`) : le règlement attend que son document
			// soit corrigé, et le reste du mois s'importe
			if(RatioTransactionLib::isZeroDocumentPaid($eElement, new \Collection([$ePayment]))) {
				$this->missingByPayment[$ePayment['id']] = FecLib::MISSING_ZERO_DOCUMENT;
				continue;
			}

			if($ePayment['source'] === \payment\Payment::SALE and \financialYear\ClosingSelfConsumptionLib::isDeclared($eElement)) {

				[$items, $missing] = $this->generateSelfConsumptionPaymentData(
					ePayment    : $ePayment,
					eSale       : $eElement,
					date        : $referenceDate,
					eJournalCode: $eJournalCode,
					document    : $document,
					description : $description,
					counterpart : NULL,
					origin      : $ePayment['source'],
					elementId   : $ePayment['id'],
				);

				if($missing === NULL) {

					$this->appendCommissionLines(
						items         : $items,
						ePayment      : $ePayment,
						isCashReceipts: $isCashReceipts,
						date          : $referenceDate,
						eJournalCode  : $eJournalCode,
						description   : $description,
						document      : $document,
						documentDate  : $documentDate,
						paymentDate   : $paymentDate,
						paymentName   : $ePayment['methodName'],
						compAuxLib    : $compAuxLib,
						origin        : $ePayment['source'],
					);

					$fecData = array_merge($fecData, $items);
					$nPayment++;

				} else {
					$this->missingByPayment[$ePayment['id']] = $missing;
				}

				continue;

			}

			// Acomptes : facture d'acompte => 4191/44587 ou 409/44587, sauf l'acompte d'un achat au livre des recettes
			// (FecLib::isDepositAdvance()) ; facture finale => reprise (inverse 4191/44587 + produit)
			$isDeposit = FALSE;
			$itemsDeposit = [];
			$itemsDepositRatio = [];
			$vatDeposit = 0.0;

			if($ePayment['source'] === \payment\Payment::INVOICE) {

				$isDeposit = ($eElement['profile'] === \selling\Invoice::DEPOSIT);

				if($eElement['profile'] === \selling\Invoice::FINAL and count($eElement['deposits']) > 0) {
					$cInvoiceDeposit = InvoiceLib::getDepositsByIds($eElement['deposits']);
					$itemsDeposit = self::generateDepositTakeover($cInvoiceDeposit, $eElement, $referenceDate, $document, $ePayment, isCashReceipts: $isCashReceipts);
					$itemsDepositRatio = self::getDepositItemsForRatio($itemsDeposit, $cInvoiceDeposit);
				}

			} else if($ePayment['source'] === \payment\Payment::INVOICING) {

				$isDeposit = self::isDepositAdvance($eElement['profile'], $isPurchase, $isCashReceipts);

				$cDeposit = InvoicingLib::getDeposits($eElement);

				if($cDeposit->notEmpty()) {
					$itemsDeposit = self::generateInvoicingDepositTakeover($cDeposit, $referenceDate, $document, $eElement, $ePayment['id'], isPurchase: $isPurchase, isCashReceipts: $isCashReceipts);
					$itemsDepositRatio = $isPurchase ? $itemsDeposit : self::getDepositItemsForRatio($itemsDeposit, $cDeposit);
					$vatDeposit = $this->getInvoicingDepositVat($cDeposit);
				}

			}

			$isAdvance = self::isAdvancePayment($ePayment, $this->getFinancialYears());
			$isAccrual = ($isVatOnly or self::isAccrualPayment($ePayment, $this->getFinancialYears()));

			// La pièce de la finale, que ce règlement précède, reprend les factures d'acompte. La ventilation les lit quand même : il ne
			// doit, taux par taux, que sa part de la taxe qu'elles laissent à la finale
			if($isAdvance) {
				$itemsDeposit = [];
				$vatDeposit = 0.0;
			}

			$cPayment = $cccPaymentBySource[$ePayment['source']][$ePayment[$ePayment['source']]['id']];

			if($isAccrual) {

				if($isPurchase) {
					[$vatPendingAccount, $vatPendingServicePlan] = self::getPurchaseVatPending($eElement, \financialYear\FinancialYearLib::getFinancialYearForDate($eElement['date'], $this->getFinancialYears()));
				} else {
					[$vatPendingAccount, $vatPendingServicePlan] = [self::getSaleVatPendingAccount($eElement, $this->getVatChargeabilityHistory()), NULL];
				}

				$thirdAccount = $isPurchase ? \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS : \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS;
				$thirdAccountLabel = $this->getImportedAccountLabel($eElement['accountingHash'], $thirdAccount);

				if($thirdAccountLabel === NULL) {
					$thirdAccountLabel = ($ePayment['source'] === \payment\Payment::INVOICING) ? self::getThirdPartyAccountLabel($eElement) : $this->getCustomerAccountLabel($eCustomer);
				}

				$items = $this->generateAccrualPaymentData(
					eDocument        : $eElement,
					cPayment         : $cPayment,
					itemsDeposit     : $itemsDepositRatio,
					ePayment         : $ePayment,
					eJournalCode     : $eJournalCode,
					document         : $document,
					documentDate     : $documentDate,
					compAuxLib       : $compAuxLib,
					counterpart      : $thirdAccount,
					description      : $description,
					vatAccount       : $vatAccount,
					vatPendingAccount: $vatPendingAccount,
					origin           : $ePayment['source'],
					isPurchase       : $isPurchase,
					isReversed       : $isReversed,
					vatPendingServicePlan: $vatPendingServicePlan,
					counterpartAsset : $isPurchase ? \account\AccountSetting::THIRD_ACCOUNT_ASSET_SUPPLIER_DEBT_CLASS : NULL,
					counterpartAccountLabel: $thirdAccountLabel,
					vatAccruedAccount: self::getVatAccruedAccount($eElement, $isPurchase, $this->getFinancialYears()),
					vatDeposit       : $vatDeposit,
					isVatOnly        : $isVatOnly,
				);

				$isReceipt = $this->isReceiptSettlement($eElement, $paymentDate);

				if(
					$items !== [] and
					$isVatOnly === FALSE and
					$isReceipt === FALSE and
					$isPurchase === FALSE and
					$isReversed === FALSE and
					$eElement instanceof \invoicing\Invoicing === FALSE
				) {
					$this->mergeAccrualOverpaidLines(
						items            : $items,
						eElement         : $eElement,
						ePayment         : $ePayment,
						cPayment         : $cPayment,
						thirdAccountLabel: $thirdAccountLabel,
						eJournalCode     : $eJournalCode,
						description      : $description,
						document         : $document,
						documentDate     : $documentDate,
						compAuxLib       : $compAuxLib,
						origin           : $ePayment['source'],
					);
				}

				if($items !== [] and $isVatOnly === FALSE) {

					$this->appendCommissionLines(
						items         : $items,
						ePayment      : $ePayment,
						isCashReceipts: $isReceipt,
						date          : $paymentDate,
						eJournalCode  : $isReceipt ? $eJournalCode : \journal\JournalCodeLib::getBank(),
						description   : $description,
						document      : $document,
						documentDate  : $documentDate,
						paymentDate   : $paymentDate,
						paymentName   : $ePayment['methodName'],
						compAuxLib    : $compAuxLib,
						origin        : $ePayment['source'],
					);

				}

				// La reprise d'acompte appartient à la pièce de la finale : la ventilation la lit, la pièce
				// du règlement ne l'écrit pas
				$itemsDeposit = [];

			} else {

				// Les petits écarts se soldent en charge / produit, les autres en compte d'attente
				// (getGapAccountNumber()). Les écrans de la banque et de la précomptabilité lisent le même
				// Payment::getAccountingGap() pour annoncer ce que l'export écrira.
				$gap = $ePayment->getAccountingGap();
				$gapOnCashflow = $ePayment->isAccountingGapOnCashflow();
				$isGapSettled = ($gap !== 0.0 and $gapOnCashflow === FALSE);

				$ratios = new RatioTransactionLib(
					$eElement,
					$this->cAccount,
					($eFinancialYear->notEmpty() and $eFinancialYear->isCashReceipts()),
					cPayment: $cPayment,
					itemsDeposit: $itemsDepositRatio,
					vatDeposit: $vatDeposit,
					settleRemainder: $isGapSettled,
					splitAssets: ($isPurchase and $isAdvance === FALSE),
					isAdvance: $isAdvance,
				)->filter($ePayment, new \payment\Method());

				$items = $this->generateFecData(
					ratios           : $ratios,
					date             : $referenceDate,
					eJournalCode     : $eJournalCode,
					document         : $document,
					documentDate     : $documentDate,
					compAuxLib       : $compAuxLib,
					counterpart      : NULL,
					description      : $description,
					vatAccount       : $vatAccount,
					origin           : $ePayment['source'],
					counterpartNumber: ($ePayment['source'] === \payment\Payment::INVOICING) ? NULL : ($eCustomer['document'] ?? NULL),
					elementId        : $ePayment['id'],
					isCashReceipts   : ($eFinancialYear['accountingMode'] ?? NULL) === \financialYear\FinancialYear::CASH_RECEIPTS,
					isDeposit        : ($isDeposit or $isAdvance),
					isPurchase       : $isPurchase,
					isReversed       : $isReversed,
					paymentDate      : $paymentDate,
					vatDeducted      : ($ePayment['source'] === \payment\Payment::INVOICING and $isAdvance === FALSE) ? $this->getVatDeducted($eElement, $isPurchase, $isCashReceipts, isAccrual: FALSE) : [],
					// Sans facture, la taxe d'un achat ne se déduit pas (CGI, art. 271, II, 1, a ; repris au 1er janvier 2027 par
					// CIBS, art. L224-3) : elle entre avec la facture
					isVatDeferred    : ($isAdvance and $isPurchase),
				);

				if($gap !== 0.0) {

					$gapLines = $this->generateGapLines(
						ePayment     : $ePayment,
						gap          : $gap,
						gapOnCashflow: $gapOnCashflow,
						date         : $referenceDate,
						eJournalCode : $eJournalCode,
						description  : $description,
						document     : $document,
						documentDate : $documentDate,
						paymentDate  : $paymentDate,
						paymentName  : $ePayment['methodName'],
						compAuxLib   : $compAuxLib,
						origin       : $ePayment['source'],
					);

					foreach($gapLines as $gapLine) {
						self::mergeFecLineIntoItemData($items, $gapLine);
					}

				}

				$this->appendCommissionLines(
					items         : $items,
					ePayment      : $ePayment,
					isCashReceipts: $isCashReceipts,
					date          : $referenceDate,
					eJournalCode  : $eJournalCode,
					description   : $description,
					document      : $document,
					documentDate  : $documentDate,
					paymentDate   : $paymentDate,
					paymentName   : $ePayment['methodName'],
					compAuxLib    : $compAuxLib,
					origin        : $ePayment['source'],
				);

				// Un écart soldé a déjà logé le trop-perçu ; sinon (plusieurs règlements, plusieurs
				// rapprochements, écart sur le mouvement) la part de ce règlement reste à loger
				if($isGapSettled === FALSE) {

					$this->mergeOverpaymentLines(
						items              : $items,
						ratios             : $ratios,
						eElement           : $eElement,
						isPurchaseDirection: ($isPurchase !== $isReversed),
						date               : $referenceDate,
						eJournalCode       : $eJournalCode,
						description        : $description,
						document           : $document,
						documentDate       : $documentDate,
						paymentDate        : $paymentDate,
						compAuxLib         : $compAuxLib,
						origin             : $ePayment['source'],
						elementId          : $ePayment['id'],
					);

				}

			}

			$fecData = array_merge($fecData, $items);

			if(count($items) > 0) { // On a comptabilisé la facture => on comptabilise la reprise sur les acomptes

				// La ventilation de chaque règlement lit la reprise, mais un seul l'écrit
				if($itemsDeposit !== [] and self::isDepositTakeoverPayment($ePayment, $cPayment, $eElement, $this->forImport)) {
					$fecData = array_merge($fecData, $itemsDeposit);
				}

				$nPayment++;

			}

		}

		return [$fecData, $nPayment];

	}

}

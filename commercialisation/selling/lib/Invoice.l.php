<?php
namespace selling;

class InvoiceLib extends InvoiceCrud {

	use \Notifiable;

	public static function getPropertiesCreate(?string $origin = NULL): \Closure {

		return function(Invoice $e) {

			switch($e['profile']) {

				case Invoice::FINAL :
					return array_merge(['sales', 'date', 'dueDate'], $e->getElectronicAddressProperties(), ['paymentCondition', 'header', 'footer', 'status']);

				case Invoice::DEPOSIT :
					return array_merge(['date'], $e->getElectronicAddressProperties(), ['header', 'footer', 'status']);

			}


		};
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['comment'];
	}

	/** La fusion de deux fiches reporte les factures de la fiche absorbée, et leurs règlements avec elles. */
	public static function updateCustomer(\selling\Customer $eCustomerFrom, \selling\Customer $eCustomerTo): void {

		// Lues sous verrou : les factures dont les règlements suivent sont celles que l'écriture d'après déplace
		$cInvoice = Invoice::model()
			->select('id')
			->whereCustomer($eCustomerFrom)
			->whereStructure($eCustomerFrom['structure'])
			->option('for-update')
			->getCollection();

		if($cInvoice->empty()) {
			return;
		}

		Invoice::model()
			->whereId('IN', $cInvoice)
			->update(['customer' => $eCustomerTo]);

		foreach($cInvoice as $eInvoice) {
			\payment\PaymentTransactionLib::updateCustomer($eInvoice, $eCustomerTo);
		}

	}

	/**
	 * L'état que la colonne Règlement d'une liste de factures, ou la fiche d'une facture, dit à la place de celui de la
	 * facture (`paymentStatusShown`), comme pour les ventes (`SaleLib::fillPaymentStatusShown()`) : Déduit pour la
	 * facture d'un avoir de livraisons d'abonnement déduit de ce que doit la souscription, ou Remboursé chiffré
	 * (`refundedShown`) quand une part en est déjà rendue, À rembourser pour une autre facture d'avoir sans règlement,
	 * Soldée (`Sale::SETTLED`) pour la finale d'un abonnement que ses avoirs soldent, avec le réglé, le déduit et les
	 * avoirs (`settledShown`, `\pass\PaymentLib::getFinalsSettled()`), Trop-perçu (`Sale::OVERPAID`) pour la finale que
	 * ses avoirs couvrent au-delà de ce qu'elle doit, chiffré comme sur la fiche de l'abonnement (`overpaidShown`),
	 * `NULL` quand la facture dit le sien. La recherche retient la finale soldée sous Soldée (`SaleLib::SEARCH_SETTLED`),
	 * et la finale à trop-perçu sous Trop-perçu, ni l'une ni l'autre sous Payé, Payé partiellement ou Non payé.
	 *
	 * `finalCovered` dit en plus si la facture est une finale que ses avoirs couvrent, même quand elle ne sera pas payée
	 * et garde son état : la réponse d'`isFinalCovered()`, que la liste ne peut pas demander à chaque ligne. `owedShown` dit
	 * de la finale qui attend encore un règlement son reste, comme la fiche de l'abonnement, et ce que ses avoirs déduisent
	 * de son prix (`getOwed()`), `NULL` pour toute autre facture, celle qui ne sera pas payée comprise : elle ne réclame rien.
	 * `deductedShown` dit de la finale à trop-perçu ce que ses avoirs déduisent, `NULL` quand le client a déjà tout reçu de
	 * ces avoirs. `refundLeftShown` dit de la facture d'un avoir de livraisons ce qui reste à rendre au client, 0 quand l'avoir
	 * est déduit ou déjà rendu, comme sur sa vente (`SaleLib::fillPaymentStatusShown()`), `NULL` pour toute autre facture.
	 * `passCardAwaited` dit de la facture d'un abonnement qu'un débit de la carte n'a pas d'issue connue
	 * (`Invoice::acceptPaymentOutsideDebit()`) : il ferme le lien de paiement et le TPE, et ne change pas l'état.
	 *
	 * La part en retard d'un abonnement, qui décide du retard et de la relance de sa finale, se lit avec (`fillPassLate()`).
	 */
	public static function fillPaymentStatusShown(\Collection $cInvoice): void {

		$cInvoiceCredit = $cInvoice->find(fn(Invoice $eInvoice) => $eInvoice['priceIncludingVat'] < 0.0);

		$cSaleCredit = $cInvoiceCredit->empty() ? new \Collection() : Sale::model()
			->select(['id', 'duplicateOf', 'invoice'])
			->whereInvoice('IN', $cInvoiceCredit)
			->wherePass('!=', NULL)
			->getCollection();

		$deducted = [];
		$credits = $cInvoiceCredit
			->find(fn(Invoice $eInvoice) => in_array($eInvoice['paymentStatus'], [NULL, Invoice::NOT_PAID, Invoice::PARTIAL_PAID, Invoice::FAILED], TRUE))
			->getIds();
		$paid = $cInvoiceCredit
			->find(fn(Invoice $eInvoice) => $eInvoice['paymentStatus'] === Invoice::PAID)
			->getIds();

		// Ce qui est déjà rendu de chaque avoir, et ce qui en reste à rendre, facturé à part (`\pass\PassLib::refund()`). Rendu
		// en entier, il n'a plus rien à rendre, et ses parts ne se lisent pas
		$refunded = [];
		$refundLeft = array_fill_keys($cSaleCredit->getColumnCollection('invoice')->getIds(), 0.0);

		foreach(\pass\PaymentLib::getCreditNotesWithParts($cSaleCredit->find(fn(Sale $eSaleCredit) => in_array($eSaleCredit['invoice']['id'], $paid, TRUE) === FALSE)) as $eSaleCredit) {

			$invoiceId = $eSaleCredit['invoice']['id'];

			$refunded[$invoiceId] = $eSaleCredit['refunded'];
			$refundLeft[$invoiceId] = $eSaleCredit['refund'];

			if(
				in_array($invoiceId, $credits, TRUE) and
				\pass\PaymentLib::isDeducted($eSaleCredit)
			) {
				$deducted[] = $invoiceId;
			}

		}

		['covered' => $covered, 'settled' => $settled, 'overpaid' => $overpaid, 'owed' => $owed] = self::getFinalsShown($cInvoice);

		$cardAwaited = self::getIdsCardAwaited($cInvoice);

		foreach($cInvoice as $eInvoice) {

			$eInvoice['finalCovered'] = in_array($eInvoice['id'], $covered, TRUE);
			$eInvoice['passCardAwaited'] = in_array($eInvoice['id'], $cardAwaited, TRUE);
			$eInvoice['refundedShown'] = NULL;
			$eInvoice['refundLeftShown'] = $refundLeft[$eInvoice['id']] ?? NULL;
			$eInvoice['settledShown'] = NULL;
			$eInvoice['overpaidShown'] = NULL;
			$eInvoice['deductedShown'] = NULL;
			$eInvoice['owedShown'] = ($eInvoice['paymentStatus'] === Invoice::NEVER_PAID) ? NULL : ($owed[$eInvoice['id']] ?? NULL);

			if(array_key_exists($eInvoice['id'], $settled)) {

				$eInvoice['paymentStatusShown'] = Sale::SETTLED;
				$eInvoice['settledShown'] = $settled[$eInvoice['id']];

			} else if(array_key_exists($eInvoice['id'], $overpaid)) {

				$eInvoice['paymentStatusShown'] = Sale::OVERPAID;
				$eInvoice['overpaidShown'] = $overpaid[$eInvoice['id']]['overpaid'];
				$eInvoice['deductedShown'] = ($overpaid[$eInvoice['id']]['deducted'] > 0.0) ? $overpaid[$eInvoice['id']] : NULL;

			} else if(in_array($eInvoice['id'], $deducted, TRUE)) {

				if($refunded[$eInvoice['id']] > 0.0) {
					$eInvoice['paymentStatusShown'] = Invoice::PARTIAL_PAID;
					$eInvoice['refundedShown'] = $refunded[$eInvoice['id']];
				} else {
					$eInvoice['paymentStatusShown'] = Sale::DEDUCTED;
				}

			} else if(
				in_array($eInvoice['id'], $credits, TRUE) and
				in_array($eInvoice['paymentStatus'], [NULL, Invoice::NOT_PAID], TRUE)
			) {
				$eInvoice['paymentStatusShown'] = Invoice::NOT_PAID;
			} else {
				$eInvoice['paymentStatusShown'] = NULL;
			}

		}

		self::fillPassLate($cInvoice);

	}

	/**
	 * La part en retard des échéances que porte la finale d'un abonnement (`passLate`, `\pass\PaymentLib::getLateByInvoices()`),
	 * sur les factures d'une même structure. `NULL` pour toute autre facture, pour celle qui regroupe d'autres ventes et
	 * pour celle qui n'attend pas de règlement. Aucune requête sans finale d'abonnement qui en attend un.
	 */
	public static function fillPassLate(\Collection $cInvoice): void {

		$cInvoice->expects(['passSubscription', 'sales']);

		$late = \pass\PaymentLib::getLateByInvoices($cInvoice->find(fn(Invoice $eInvoice) => (
			$eInvoice['passSubscription'] and
			count($eInvoice['sales']) === 1 and
			$eInvoice->isAwaitingPayment()
		)));

		foreach($cInvoice as $eInvoice) {
			$eInvoice['passLate'] = $late[$eInvoice['id']] ?? NULL;
		}

	}

	/**
	 * Les finales d'abonnement de la structure qui attendent un règlement, indexées par leur identifiant, avec leur part en
	 * retard (`fillPassLate()`) : ce que les filtres et les totaux d'une liste ne tirent pas des colonnes de la facture.
	 *
	 * Lues par `Invoice::model()` : l'appel précède les conditions que l'appelant y pose.
	 */
	public static function getPassAwaiting(\structure\Structure $eStructure): \Collection {

		$mInvoice = Invoice::model();

		self::applyAwaitingPayment($mInvoice);

		$cInvoice = $mInvoice
			->select([
				'id', 'structure', 'status', 'paymentStatus', 'sales', 'priceIncludingVat', 'date', 'dueDate', 'remindedAt', 'secondRemindedAt',
				'passSubscription' => new \Sql('TRUE', 'bool')
			])
			->whereStructure($eStructure)
			->where(new SaleModel()
				->whereInvoice(new \Sql('m1.id'))
				->wherePass('!=', NULL)
				->existsSql())
			->getCollection(index: 'id');

		self::fillPassLate($cInvoice);

		return $cInvoice->find(fn(Invoice $eInvoice) => $eInvoice['passLate'] !== NULL);

	}

	/**
	 * Parmi des factures, les finales d'abonnement que leurs avoirs soldent (`\pass\PaymentLib::getFinalsSettled()`),
	 * indexées par facture : le réglé, le déduit, le nombre des avoirs qui en déduisent encore, les numéros de tous
	 * et le jour qui la solde. Une finale réglée en entier n'y est pas, ni une facture qui regroupe d'autres ventes, dont
	 * elle attend aussi le règlement. En base, la finale soldée garde l'état de ses règlements : ce calcul dit à l'écran
	 * qu'elle n'attend plus rien
	 * (`fillPaymentStatusShown()`). Les requêtes le disent par `\pass\PaymentLib::applyFinalsSettled()`.
	 *
	 * @return array<int, array{paid: float, deducted: float, count: int, creditNotes: list<string>, settledAt: ?string}>
	 */
	public static function getSettled(\Collection $cInvoice): array {
		return self::getFinalsShown($cInvoice)['settled'];
	}

	/**
	 * Ce qui reste à régler sur la finale d'un abonnement, net des avoirs de ses livraisons, que son net ne compte pas :
	 * chacun a sa propre facture (`\pass\PaymentLib::getFinalsSettled()`). Une finale réglée ou couverte n'a pas de reste, ni
	 * une facture hors abonnement ou de plusieurs ventes, dont le net dit ce qu'elle attend. Celle qui ne sera pas payée en
	 * a un, que son panneau de règlement propose et que sa page tait (`fillPaymentStatusShown()`).
	 *
	 * @return ?array{remaining: float, deducted: float, count: int, creditNotes: list<string>}
	 */
	public static function getOwed(Invoice $eInvoice): ?array {
		return self::getFinalsShown(new \Collection([$eInvoice['id'] => $eInvoice]))['owed'][$eInvoice['id']] ?? NULL;
	}

	/**
	 * Parmi des factures, ce que `\pass\PaymentLib::getFinalsSettled()` dit des finales d'abonnement, indexé par facture :
	 * les soldées (`getSettled()`), celles à trop-perçu, avec ce qui reste à rendre au client et ce que les avoirs déduisent,
	 * et celles qui doivent encore (`getOwed()`). `covered` nomme les factures des finales couvertes. Le panneau de règlement
	 * lit les trois d'une seule lecture (`\payment\PaymentPageLib::fillFinalShown()`).
	 *
	 * @return array{covered: list<int>, settled: array<int, array{paid: float, deducted: float, count: int, creditNotes: list<string>, settledAt: ?string}>, overpaid: array<int, array{overpaid: float, deducted: float, count: int, creditNotes: list<string>}>, owed: array<int, array{remaining: float, deducted: float, count: int, creditNotes: list<string>}>}
	 */
	public static function getFinalsShown(\Collection $cInvoice): array {

		$cInvoiceFinal = $cInvoice->find(fn(Invoice $eInvoice) => (
			$eInvoice['priceIncludingVat'] > 0.0 and
			count($eInvoice['sales']) === 1
		));

		if($cInvoiceFinal->empty()) {
			return ['covered' => [], 'settled' => [], 'overpaid' => [], 'owed' => []];
		}

		$cSaleFinal = Sale::model()
			->select(['id', 'structure', 'invoice' => ['paymentStatus', 'paidAt'], 'priceIncludingVat'])
			->whereInvoice('IN', $cInvoiceFinal)
			->wherePass('!=', NULL)
			->whereDuplicateOf(NULL)
			->getCollection(index: 'id');

		$finals = \pass\PaymentLib::getFinalsSettled($cSaleFinal);
		$shown = ['covered' => [], 'settled' => [], 'overpaid' => [], 'owed' => []];

		foreach($finals['covered'] as $saleId) {
			$shown['covered'][] = $cSaleFinal[$saleId]['invoice']['id'];
		}

		foreach(['settled', 'overpaid', 'owed'] as $type) {
			foreach($finals[$type] as $saleId => $values) {
				$shown[$type][$cSaleFinal[$saleId]['invoice']['id']] = $values;
			}
		}

		return $shown;

	}

	/**
	 * Si la facture est la finale d'un abonnement que ses avoirs couvrent (`\pass\PaymentLib::getFinalsCovered()`) :
	 * rien n'y reste à encaisser, et `reminder()` le dit.
	 */
	public static function isFinalCovered(Invoice $eInvoice): bool {
		return \pass\PaymentLib::getFinalsCovered(new \Collection([$eInvoice['id'] => $eInvoice]))->notEmpty();
	}

	/**
	 * Parmi des factures, celles d'un abonnement dont un débit de la carte n'a pas d'issue connue
	 * (`\pass\PaymentLib::getSalesCardAwaited()`). Aucune lecture sans facture d'abonnement.
	 *
	 * @return list<int>
	 */
	public static function getIdsCardAwaited(\Collection $cInvoice): array {

		$cInvoice->expects(['passSubscription', 'sales']);

		$cInvoicePass = $cInvoice->find(fn(Invoice $eInvoice) => $eInvoice['passSubscription']);

		$salesAwaited = \pass\PaymentLib::getSalesCardAwaited(array_merge(...array_values($cInvoicePass->getColumn('sales'))));

		return $cInvoicePass
			->find(fn(Invoice $eInvoice) => array_intersect($eInvoice['sales'], $salesAwaited) !== [])
			->getIds();

	}

	// Les factures d'avoirs de livraisons d'abonnement déduits de ce que doit la souscription
	// (`\pass\PaymentLib::getCreditNotesDeducted()`), chacun facturé à part (`\pass\PassLib::refund()`)
	private static function getIdsDeducted(\Collection $cSaleDeducted): array {

		return $cSaleDeducted
			->getColumnCollection('invoice')
			->find(fn(Invoice $eInvoice) => $eInvoice->notEmpty())
			->getIds();

	}

	public static function getByStructure(\structure\Structure $eStructure, int $page = 0, \Search $search = new \Search()): array {

		// Une structure sans la fonctionnalité Abonnements ne lit pas ce que ses avoirs déduits ont rendu (décidé le 2026-12-26)
		$hasPass = \pass\PassSetting::isActive($eStructure);

		// Les factures d'avoirs déduits de ce que doit une souscription ne rendent rien au client : Déduit les retient
		// seules, À rembourser les écarte, et Remboursé ne retient que les avoirs dont l'argent est rendu. Elles se lisent
		// avant que la liste pose ses conditions sur le modèle de la facture, que les calculs de l'abonnement requêtent aussi.
		$cSaleDeducted = (
			in_array($search->get('paymentStatus'), [SaleLib::SEARCH_DEDUCTED, SaleLib::SEARCH_TO_REFUND], TRUE) or
			($hasPass and $search->get('paymentStatus') === SaleLib::SEARCH_REFUNDED)
		) ?
			\pass\PaymentLib::getCreditNotesDeductedByStructure($eStructure) :
			new \Collection();

		$invoicesDeducted = self::getIdsDeducted($cSaleDeducted);

		// Celles dont une part a déjà été rendue se disent Remboursé (`fillPaymentStatusShown()`), et se cherchent sous ce mot
		$invoicesRefunded = $hasPass ?
			self::getIdsDeducted($cSaleDeducted->find(fn(Sale $eSaleCredit) => $eSaleCredit['refunded'] > 0.0)) :
			[];

		// De même pour les finales d'abonnement, dont le retard et la relance viennent des échéances
		$cInvoicePass = ($search->get('reminder') or $search->get('overdue')) ? self::getPassAwaiting($eStructure) : new \Collection();

		if($search->get('customer')) {
			$cCustomer = CustomerLib::getFromQuery($search->get('customer'), $eStructure, destination: Customer::INDIVIDUAL);
			Invoice::model()->whereCustomer('IN', $cCustomer);
		}

		$search->validateSort(['id', 'customer', 'date', 'priceExcludingVat'], 'id-');

		$number = 100;

		// Une page lue de l'adresse va de 0 à PHP_INT_MAX, que la multiplication changerait en float : au-delà de la
		// dernière page, la liste est vide de toute façon
		$position = max(0, min($page, intdiv(PHP_INT_MAX, $number))) * $number;

		if($search->get('paymentStatus')) {

			// Soldée ne retient que la finale d'un abonnement que ses avoirs couvrent sans trop-perçu à rendre, Remboursé, À rembourser
			// et Déduit que des factures d'avoir. Les autres valeurs sont des états de règlement
			if($search->get('paymentStatus') === SaleLib::SEARCH_SETTLED) {
				Invoice::model()
					->or(
						fn() => $this->wherePaymentStatus(NULL),
						fn() => $this->wherePaymentStatus('IN', [Invoice::NOT_PAID, Invoice::PARTIAL_PAID, Invoice::FAILED])
					)
					->wherePriceIncludingVat('>', 0.0);
				\pass\PaymentLib::applyFinalsSettled(Invoice::model(), 'm');
			} else if($search->get('paymentStatus') === SaleLib::SEARCH_REFUNDED) {

				$whereRefunded = fn() => $this
					->wherePaymentStatus(Invoice::PAID)
					->wherePriceIncludingVat('<', 0.0);

				if($invoicesRefunded === []) {
					$whereRefunded->call(Invoice::model());
				} else {
					Invoice::model()->or(
						$whereRefunded,
						fn() => $this->whereId('IN', $invoicesRefunded)
					);
				}

			} else if($search->get('paymentStatus') === SaleLib::SEARCH_DEDUCTED) {
				// Sans avoir déduit, la liste vide du IN ne retient aucune facture
				Invoice::model()->whereId('IN', array_diff($invoicesDeducted, $invoicesRefunded));
			} else if($search->get('paymentStatus') === SaleLib::SEARCH_TO_REFUND) {
				Invoice::model()
					->or(
						fn() => $this->wherePaymentStatus(NULL),
						fn() => $this->wherePaymentStatus('IN', [Invoice::NOT_PAID, Invoice::PARTIAL_PAID, Invoice::FAILED])
					)
					->wherePriceIncludingVat('<', 0.0)
					->whereId('NOT IN', $invoicesDeducted, if: $invoicesDeducted !== []);
			} else {
				self::applyPaymentStatus(Invoice::model(), $search->get('paymentStatus'));
			}

		}

		if($search->get('awaiting') or $search->get('overdue')) {

			self::applyAwaitingPayment(Invoice::model());

			if($search->get('overdue')) {
				Invoice::model()->where(self::getLateSql($cInvoicePass));
			}

		}

		if($search->get('toSend')) {
			self::applyToSend(Invoice::model());
		}

		// Une facture sort dans chaque mois où elle a reçu un règlement, comme une vente (`SaleLib::getByStructure()`)
		if($search->get('paidAt')) {

			$paidMonth = $search->get('paidAt').'%';

			Invoice::model()->where(
				new \payment\PaymentModel()
					->whereInvoice(new \Sql('m1.id'))
					->whereStatus(\payment\Payment::PAID)
					->wherePaidAt('LIKE', $paidMonth)
					->existsSql()
			);

		}

		// Un montant tapé se retrouve à l'euro près, et sans son signe : on cherche une facture ou un avoir par la
		// somme lue sur un relevé, arrondie.
		$amount = $search->get('amount');

		if($amount !== NULL) {
			Invoice::model()->or(
				fn() => $this
					->wherePriceIncludingVat('>=', $amount - 1)
					->wherePriceIncludingVat('<=', $amount + 1),
				fn() => $this
					->wherePriceIncludingVat('>=', -$amount - 1)
					->wherePriceIncludingVat('<=', -$amount + 1)
			);
		}

		$amountMin = $search->get('amountMin');

		if($amountMin !== NULL) {
			Invoice::model()->or(
				fn() => $this->wherePriceIncludingVat('>', $amountMin),
				fn() => $this->wherePriceIncludingVat('<', -$amountMin)
			);
		}

		$amountMax = $search->get('amountMax');

		if($amountMax !== NULL) {
			Invoice::model()
				->wherePriceIncludingVat('<', $amountMax)
				->wherePriceIncludingVat('>', -$amountMax);
		}

		if($search->get('reminder')) {

			$eConfiguration = $eStructure->conf(Configuration::class);

			match($search->get('reminder')) {
				Invoice::REMINDER_NONE => self::applyUnreminded(Invoice::model(), $eConfiguration, $cInvoicePass),
				Invoice::REMINDER_FIRST, Invoice::REMINDER_SECOND, Invoice::REMINDER_ANY => self::applyReminder(Invoice::model(), $eConfiguration, $cInvoicePass, $search->get('reminder'))
			};

		}

		$cInvoice = Invoice::model()
			->select(Invoice::getSelection())
			->option('count')
			->whereId('=', $search->get('invoice'), if: $search->get('invoice'))
			->whereId('IN', fn() => explode(',', $search->get('ids')), if: $search->get('ids'))
			->whereNumber('LIKE', '%'.$search->get('name').'%', if: $search->get('name'))
			->whereStructure($eStructure)
			->whereStatus('LIKE', $search->get('status'), if: $search->get('status'))
			->whereDate('LIKE', '%'.$search->get('date').'%', if: $search->get('date'))
			->whereDate('>=', $search->get('from'), if: $search->get('from'))
			->whereDate('<=', $search->get('to'), if: $search->get('to'))
			->sort($search->buildSort())
			->getCollection($position, $number);

		return [$cInvoice, Invoice::model()->found()];

	}

	/**
	 * Ne retient que les factures dont le règlement est dans l'état demandé, comme la recherche de l'écran des factures et comme
	 * le filtre de l'API (`Invoice_0_1betaApi::getList()`). Se pose sur la requête de tête.
	 *
	 * @param bool $withCreditNotes L'écran cherche une facture d'avoir sous Remboursé, À rembourser ou Déduit. L'API n'a que
	 * l'état du règlement, sous lequel elle la rend.
	 */
	public static function applyPaymentStatus(InvoiceModel $mInvoice, string $paymentStatus, bool $withCreditNotes = FALSE): void {

		if($paymentStatus === Invoice::NOT_PAID) {
			$mInvoice->or(
				fn() => $this->wherePaymentStatus(NULL),
				fn() => $this->wherePaymentStatus(Invoice::NOT_PAID)
			);
		} else if($paymentStatus === Invoice::OVERPAID) {
			// Les autres factures à trop-perçu le sont en base
			$mInvoice->or(
				fn() => $this->wherePaymentStatus(Invoice::OVERPAID),
				function() {
					$this
						->or(
							fn() => $this->wherePaymentStatus(NULL),
							fn() => $this->wherePaymentStatus('!=', Invoice::NEVER_PAID)
						)
						->wherePriceIncludingVat('>', 0.0);
					\pass\PaymentLib::applyFinalsOverpaid($this, 'm');
				}
			);
		} else {
			$mInvoice->wherePaymentStatus($paymentStatus);
		}

		// Une facture d'avoir rend de l'argent au client, elle n'en attend aucun : Payé, Non payé et Payé partiellement ne
		// retiennent que des factures, comme sur la liste des ventes (`SaleLib::getByStructure()`)
		if(
			$withCreditNotes === FALSE and
			in_array($paymentStatus, [Invoice::NOT_PAID, Invoice::PARTIAL_PAID, Invoice::PAID], TRUE)
		) {
			$mInvoice->wherePriceIncludingVat('>=', 0.0);
		}

		// La finale d'un abonnement que ses avoirs couvrent n'attend plus rien, quel que soit l'état de ses règlements :
		// ni Non payé ni Payé partiellement ne la retiennent, et Trop-perçu retient celle qui en a un, que Payé ne retient plus
		if(in_array($paymentStatus, [Invoice::NOT_PAID, Invoice::PARTIAL_PAID], TRUE)) {
			\pass\PaymentLib::applyFinalsNotCovered($mInvoice, 'm');
		} else if($paymentStatus === Invoice::PAID) {
			\pass\PaymentLib::applyFinalsNotOverpaid($mInvoice, 'm');
		}

	}

	/**
	 * Les factures à relancer : émises, sans règlement, échues depuis la veille au moins, et qui
	 * attendent leur première relance, ou leur deuxième quand la structure la permet et que la première
	 * date du délai réglé. Un avoir ne se relance pas, une facture réglée en partie non plus : la relance
	 * annonce le net du PDF qu'elle joint, qui ne retire pas le règlement. La finale d'un abonnement suit ses
	 * échéances (`$cInvoicePass`, lue par `getPassAwaiting()`), et sa relance réclame leur part en retard.
	 * `$reminder` borne la requête à une file, `REMINDER_ANY` les réunit. `Invoice::getPendingReminder()` en est
	 * le pendant sur un élément.
	 *
	 * Ce qui reste à encaisser est le critère de `applyAwaitingPayment()`, finale couverte écartée comprise, et la
	 * relance n'y ajoute que sa file (`applyReminderQueue()`). Comme `applyAwaitingPayment()`, elle se pose sur une
	 * requête de tête.
	 */
	public static function applyReminder(InvoiceModel $mInvoice, Configuration $eConfiguration, \Collection $cInvoicePass, string $reminder = Invoice::REMINDER_ANY): void {

		self::applyAwaitingPayment($mInvoice);
		self::applyReminderQueuePass($mInvoice, $eConfiguration, $cInvoicePass, $reminder);

	}

	// La file de relance d'une facture qui reste à encaisser : sans règlement, échue, et la relance `$reminder` à faire.
	// Elle ne nomme que les colonnes de la facture, pour qu'une requête qui la cite (`applyUnreminded()`) n'en reçoive
	// aucune sous-requête corrélée à la facture de tête
	private static function applyReminderQueue(InvoiceModel $mInvoice, Configuration $eConfiguration, string $reminder): void {

		$days = $eConfiguration['invoiceSecondReminderDays'];

		$mInvoice
			->or(
				fn() => $this->wherePaymentStatus(NULL),
				fn() => $this->wherePaymentStatus(Invoice::NOT_PAID)
			)
			->whereDueDate('<', \Clock::date());

		if($reminder === Invoice::REMINDER_FIRST) {
			$mInvoice->whereRemindedAt(NULL);
			return;
		}

		// Sans délai réglé, aucune facture n'attend de deuxième relance : sa file est vide, pas absente.
		if($days === NULL) {

			if($reminder === Invoice::REMINDER_SECOND) {
				$mInvoice->where('FALSE');
			} else {
				$mInvoice->whereRemindedAt(NULL);
			}

			return;

		}

		$secondReminderDay = self::getSecondReminderDay($days);

		if($reminder === Invoice::REMINDER_SECOND) {
			$mInvoice
				->whereSecondRemindedAt(NULL)
				->whereRemindedAt('<=', $secondReminderDay);
		} else {
			$mInvoice->or(
				fn() => $this->whereRemindedAt(NULL),
				fn() => $this
					->whereSecondRemindedAt(NULL)
					->whereRemindedAt('<=', $secondReminderDay)
			);
		}

	}

	// La même file, où les finales d'abonnement (`$cInvoicePass`) entrent par leurs échéances et non par leurs colonnes
	private static function applyReminderQueuePass(InvoiceModel $mInvoice, Configuration $eConfiguration, \Collection $cInvoicePass, string $reminder): void {

		$reminders = ($reminder === Invoice::REMINDER_ANY) ? [Invoice::REMINDER_FIRST, Invoice::REMINDER_SECOND] : [$reminder];
		$cInvoiceReminder = $cInvoicePass->find(fn(Invoice $eInvoice) => in_array($eInvoice->getPendingReminder(), $reminders, TRUE));

		// `or()` lie ses fonctions au modèle, où `self` ne désigne plus cette classe
		$applyQueue = self::applyReminderQueue(...);

		$mInvoice->or(
			fn() => $applyQueue($this->whereId('NOT IN', $cInvoicePass, if: $cInvoicePass->notEmpty()), $eConfiguration, $reminder),
			fn() => $this->whereId('IN', $cInvoiceReminder)
		);

	}

	/**
	 * Les factures échues qui attendent un règlement et qu'aucune file de relance ne prend : une
	 * première relance faite sans deuxième à venir, ou un règlement partiel, que la relance ne couvre
	 * pas, sauf celle d'un abonnement. Aucune relance ne les fait donc sortir. Le règlement pointé le
	 * fait, comme le délai de deuxième relance et, sur un abonnement, une nouvelle échéance en retard,
	 * qui les rendent à `applyReminder()`.
	 *
	 * La file de relance est citée et non recopiée. La citation part de `new InvoiceModel()` : elle
	 * vise le même module que la requête qu'elle filtre.
	 */
	public static function applyUnreminded(InvoiceModel $mInvoice, Configuration $eConfiguration, \Collection $cInvoicePass): void {

		// La citation ne porte que la file (`applyReminderQueue()`), jamais `applyReminder()` : la condition de la finale
		// couverte (`\pass\PaymentLib::applyFinalsNotCovered()`) nomme la facture par `m1`, qui désignerait dans la
		// citation la facture de tête et non la facture citée. Ce qui reste à encaisser, finale couverte écartée, est déjà
		// posé sur la requête de tête par `applyAwaitingPayment()`.
		$mInvoiceReminder = new InvoiceModel();
		self::applyReminderQueuePass($mInvoiceReminder, $eConfiguration, $cInvoicePass, Invoice::REMINDER_ANY);

		$inQueue = $mInvoiceReminder->whereId(new \Sql('m1.id'))->existsSql();

		self::applyAwaitingPayment($mInvoice);

		$mInvoice
			->where(self::getLateSql($cInvoicePass))
			->where('NOT '.$inQueue);

	}

	/** Le dernier jour où une première relance laisse place à la deuxième, au délai `$days`. */
	public static function getSecondReminderDay(int $days): string {
		return date('Y-m-d', \Clock::shift('- '.$days.' days'));
	}

	/**
	 * ⚠️ `paymentStatus` est **nullable**, et l'état non renseigné vaut impayé : la colonne ne se remplit
	 * qu'à l'arrivée d'un règlement, donc une facture émise que personne n'a jamais pointée n'a rien
	 * encaissé. Un règlement échoué (`FAILED`) n'a rien encaissé non plus : la somme reste due entière.
	 * `Invoice::isAwaitingPayment()` en est le pendant sur un élément.
	 *
	 * La finale d'un abonnement que ses avoirs couvrent garde en base l'état de ses règlements, mais rien n'y reste à
	 * encaisser : elle n'en fait pas partie (`\pass\PaymentLib::applyFinalsNotCovered()`), et c'est le seul écart avec
	 * `Invoice::isAwaitingPayment()`, qui ne lit que la facture. Se pose sur une requête de tête, jamais sur une requête
	 * citée par une autre.
	 */
	public static function applyAwaitingPayment(InvoiceModel $mInvoice): void {

		$mInvoice
			->or(
				fn() => $this->wherePaymentStatus(NULL),
				fn() => $this->wherePaymentStatus('IN', [Invoice::NOT_PAID, Invoice::PARTIAL_PAID, Invoice::FAILED])
			)
			->whereStatus(Invoice::GENERATED)
			// Un avoir ne s'encaisse pas : le produit le reconnaît au signe du montant (`InvoiceUi::getTitle()`).
			->wherePriceIncludingVat('>', 0);

		// La requête de tête nomme sa table de factures `m1`
		\pass\PaymentLib::applyFinalsNotCovered($mInvoice, 'm');

	}

	/** Les factures qui partent encore par e-mail, le pendant de `Invoice::acceptSendEmail()`. */
	public static function applyToSend(InvoiceModel $mInvoice): void {

		$mInvoice
			->whereStatus(Invoice::GENERATED)
			->whereEmailedAt(NULL)
			->or(
				fn() => $this->whereClosed(FALSE),
				fn() => $this->whereInvoicing('!=', NULL)
			);

	}

	/**
	 * La date d'émission à partir de laquelle la tuile du reste à régler compte, celle du bloc des impayés de
	 * l'accueil.
	 */
	public static function getFiguresFrom(): string {
		return date('Y-m-d', \Clock::shift('- '.DashboardLib::UNPAID_MONTHS.' months'));
	}

	/**
	 * La somme de ce qui reste à régler sur les factures d'une requête, à l'accueil comme dans les tuiles de la liste. Une
	 * requête sans facture rend zéro, où `SUM()` rendrait `NULL`.
	 *
	 * Chacune y compte pour le reste que dit sa page, et que rend `\payment\PaymentTransactionLib::getRemainingByElement()`
	 * pour une seule : son net, acomptes déduits, moins ce que ses règlements en ont payé. `paymentAmount` ne se remplit qu'à
	 * l'arrivée d'un règlement, son absence vaut donc zéro réglé.
	 *
	 * La finale d'un abonnement dont un avoir déduit encore une part doit moins que son net, que l'avoir laisse entier. Son
	 * reste vient de la règle que suit sa page (`getOwed()`) : une seconde écriture en SQL pourrait s'en écarter. Celle dont
	 * l'avoir est déjà rendu au client garde son net, comme sur sa page.
	 *
	 * Ces finales sont parmi celles de la structure (`$cInvoicePass`, `getPassAwaiting()`). Leur reste se lit par
	 * `Invoice::model()` : l'appel précède les conditions que l'appelant y pose.
	 */
	public static function getRemainingSql(\Collection $cInvoicePass): \Sql {

		$owed = array_filter(self::getFinalsShown($cInvoicePass)['owed'], fn(array $values) => $values['deducted'] > 0.0);

		return self::getSumSql(array_map(fn(array $values) => $values['remaining'], $owed));

	}

	/**
	 * La somme que réclament les relances des factures échues d'une requête, comme leur e-mail : la part en retard de la
	 * finale d'un abonnement (`$cInvoicePass`, `getPassAwaiting()`), et tout ce qui reste à régler sur une autre facture.
	 */
	public static function getLateAmountSql(\Collection $cInvoicePass): \Sql {
		return self::getSumSql($cInvoicePass->makeArray(fn(Invoice $eInvoice) => $eInvoice['passLate']['amount'], preserveKeys: TRUE));
	}

	private static function getSumSql(array $amounts): \Sql {
		return new \Sql('COALESCE(SUM('.self::getCaseSql($amounts, 'netPriceIncludingVat - COALESCE(paymentAmount, 0)').'), 0)', 'float');
	}

	/**
	 * Le jour depuis lequel chaque facture d'une requête est en retard, `Invoice::getLateDate()` pour la finale d'un
	 * abonnement (`$cInvoicePass`, `getPassAwaiting()`), `NULL` compris, et la date d'échéance pour une autre facture.
	 */
	public static function getLateDateSql(\Collection $cInvoicePass): string {
		return self::getCaseSql($cInvoicePass->makeArray(fn(Invoice $eInvoice) => $eInvoice->getLateDate(), preserveKeys: TRUE), 'dueDate');
	}

	private static function getLateSql(\Collection $cInvoicePass): string {
		return self::getLateDateSql($cInvoicePass).' < '.Invoice::model()->format(\Clock::date());
	}

	// La valeur que `$values` donne à chaque facture, par identifiant, et l'expression `$default` pour toute autre
	private static function getCaseSql(array $values, string $default): string {

		$cases = '';

		foreach($values as $invoiceId => $value) {
			$cases .= ' WHEN '.$invoiceId.' THEN '.Invoice::model()->format($value);
		}

		return ($cases === '') ? $default : 'CASE id'.$cases.' ELSE '.$default.' END';

	}

	/**
	 * Les chiffres des tuiles de la liste des factures, sur toute la structure et jamais sur une recherche :
	 * pour chaque tuile, le nombre de factures et leur reste à régler (`getRemainingSql()`), ou ce que leur relance
	 * réclame (`getLateAmountSql()`), comme à l'accueil (`DashboardLib::getUnpaid()`).
	 *
	 * `from` est le premier jour compté par les factures en attente de règlement, que leur tuile porte dans son lien.
	 *
	 * @return array{awaiting: int, due: float, first: int, firstDue: float, second: int, secondDue: float, from: string}
	 */
	public static function getFigures(\structure\Structure $eStructure): array {

		$from = self::getFiguresFrom();
		$cInvoicePass = self::getPassAwaiting($eStructure);
		$remaining = self::getRemainingSql($cInvoicePass);
		$late = self::getLateAmountSql($cInvoicePass);

		$mInvoiceDue = Invoice::model();
		self::applyAwaitingPayment($mInvoiceDue);

		$eInvoiceDue = $mInvoiceDue
			->select([
				'awaiting' => new \Sql('COUNT(*)', 'int'),
				'due' => $remaining
			])
			->whereStructure($eStructure)
			->whereDate('>=', $from)
			->get();

		$figures = [
			'awaiting' => $eInvoiceDue['awaiting'],
			'due' => $eInvoiceDue['due'],
			'from' => $from
		];

		foreach([Invoice::REMINDER_FIRST, Invoice::REMINDER_SECOND] as $reminder) {

			$mInvoiceReminder = Invoice::model()->whereStructure($eStructure);
			self::applyReminder($mInvoiceReminder, $eStructure->conf(Configuration::class), $cInvoicePass, $reminder);

			$eInvoiceReminder = $mInvoiceReminder
				->select([
					'number' => new \Sql('COUNT(*)', 'int'),
					'due' => $late
				])
				->get();

			$figures[$reminder] = $eInvoiceReminder['number'];
			$figures[$reminder.'Due'] = $eInvoiceReminder['due'];

		}

		return $figures;

	}

	public static function getDepositsByInvoice(Invoice $eInvoice): \Collection {

		$eInvoice->expects(['deposits']);

		if($eInvoice['deposits'] === []) {
			return new \Collection();
		}

		return Invoice::model()
			->select(InvoiceElement::getSelection() + [
				'cPayment' => \payment\PaymentTransactionLib::delegateByInvoice(),
			])
			->whereDepositOf($eInvoice)
			->sort([
				'number' => SORT_ASC
			])
			->getCollection();

	}

	/**
	 * Les factures qu'un avoir corrige, pour la référence BT-25 / BT-26 de son document électronique.
	 *
	 * Un avoir est fait de ventes clonées, dont chacune désigne son originale par `duplicateOf`
	 * (SaleLib::getClone()) : la facture corrigée est celle de cette vente-là. Plusieurs ventes d'un
	 * même avoir peuvent venir d'une seule facture, qui n'est alors citée qu'une fois.
	 */
	public static function getCorrectedByCreditNote(Invoice $eInvoice): \Collection {

		$eInvoice->expects(['id', 'sales', 'creditNoteOf']);

		// L'avoir d'une facture d'acompte n'a pas de vente clonée : il nomme lui-même l'acompte qu'il corrige
		if($eInvoice['creditNoteOf']->notEmpty()) {

			return Invoice::model()
				->select(['id', 'number', 'date'])
				->whereId($eInvoice['creditNoteOf'])
				->getCollection(index: 'id');

		}

		return self::getCorrectedBySales($eInvoice['sales'], $eInvoice);

	}

	/**
	 * La facture d'acompte que rend un règlement négatif, celui de l'avoir qui la corrige (`createDepositCreditNote()`),
	 * avec son propre règlement. Vide pour tout autre règlement.
	 */
	public static function getDepositByRefund(\payment\Payment $ePayment): Invoice {

		$ePayment->expects(['amountIncludingVat', 'invoice', 'invoiceProfile']);

		if(
			$ePayment['amountIncludingVat'] >= 0.0 or
			$ePayment['invoiceProfile'] !== \payment\Payment::DEPOSIT or
			$ePayment['invoice']->empty()
		) {
			return new Invoice();
		}

		$eInvoiceCredit = Invoice::model()
			->select([
				'creditNoteOf' => ['invoicing', 'depositSale', 'depositPayment' => ['partnerId', 'paidAt']]
			])
			->whereId($ePayment['invoice'])
			->get();

		return $eInvoiceCredit->empty() ? new Invoice() : $eInvoiceCredit['creditNoteOf'];

	}

	/**
	 * Les avoirs non annulés d'une facture d'acompte, chacun avec le règlement qui la rembourse.
	 */
	public static function getCreditNotesByDeposit(Invoice $eInvoiceDeposit): \Collection {

		return Invoice::model()
			->select([
				'id', 'invoicing', 'number', 'priceIncludingVat',
				'depositPayment' => \payment\Payment::getSelection()
			])
			->whereCreditNoteOf($eInvoiceDeposit)
			->whereStatus('!=', Invoice::CANCELED)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Même chose depuis des ventes seules, pour l'écran de création qui prévient avant que la
	 * facture n'existe.
	 */
	public static function getCorrectedBySales(array $saleIds, Invoice $eInvoiceExclude = new Invoice()): \Collection {

		if($saleIds === []) {
			return new \Collection();
		}

		// Les ventes se relisent plutôt que de venir de l'appelant : la liste des factures appelle
		// aussi cette méthode, et elle n'y charge pas les ventes.
		$saleIds = array_filter(
			Sale::model()
				->select(['id', 'duplicateOf'])
				->whereId('IN', $saleIds)
				->getCollection()
				->getColumnCollection('duplicateOf')
				->getIds()
		);

		if($saleIds === []) {
			return new \Collection();
		}

		$cInvoice = new \Collection();

		$cSale = Sale::model()
			->select(['id', 'invoice' => ['number', 'date', 'status']])
			->whereId('IN', $saleIds)
			->getCollection();

		foreach($cSale as $eSale) {

			// L'avoir peut porter la même facture que sa vente d'origine quand les deux ont été
			// facturés ensemble : un document ne se référence pas lui-même. Un proforma n'a pas de
			// valeur légale, aucun avoir ne le corrige.
			if(
				$eSale['invoice']->empty() or
				$eSale['invoice']['status'] === Invoice::DRAFT or
				($eInvoiceExclude->notEmpty() and $eSale['invoice']->is($eInvoiceExclude))
			) {
				continue;
			}

			$cInvoice[$eSale['invoice']['id']] = $eSale['invoice'];

		}

		// Factur-X et l'UBL citent dans cet ordre les factures qu'un avoir corrige
		return $cInvoice->sort(['number' => SORT_ASC], binary: TRUE);

	}

	/**
	 * Les factures que le PDF d'un avoir cite : celles que corrigent ses ventes négatives, qui ont un numéro et ne sont pas
	 * elles-mêmes des avoirs. Une vente positive facturée avec l'avoir peut être la copie d'une autre vente, dont elle ne
	 * corrige pas la facture. L'avoir copié d'un avoir désigne ce dernier, que la phrase du PDF nommerait facture (décidé
	 * le 2026-12-10).
	 */
	public static function getCorrectedForPdf(Invoice $eInvoice): \Collection {

		$eInvoice->expects(['cSale']);

		if($eInvoice->isCreditNote() === FALSE) {
			return new \Collection();
		}

		$cInvoice = self::getCorrectedBySales($eInvoice['cSale']->find(fn(Sale $eSale) => $eSale->isCreditNote())->getIds(), $eInvoice);

		if($cInvoice->empty()) {
			return new \Collection();
		}

		return Invoice::model()
			->select(['id', 'number', 'date'])
			->whereId('IN', $cInvoice)
			->whereNumber('!=', NULL)
			->wherePriceExcludingVat('>=', 0.0)
			->sort(['number' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Si l'avoir d'un abonnement attend encore le numéro de la facture qu'il corrige. La passe génère les deux, et le
	 * prend une fois sa facture numérotée. Un avoir ordinaire n'attend pas : la passe ne reprend pas une facture restée à
	 * générer tout de suite (`Invoice::NOW`), et il attendrait sans fin.
	 */
	public static function isWaitingCorrected(Invoice $eInvoice): bool {

		return (
			$eInvoice->isPassSubscription() and
			$eInvoice->isCreditNote() and
			self::getCorrectedByCreditNote($eInvoice)->contains(fn(Invoice $eInvoiceCorrected) => $eInvoiceCorrected['number'] === NULL)
		);

	}

	public static function getDepositsBySale(Sale $eSale): \Collection {

		return Invoice::model()
			->select(Invoice::getSelection())
			->whereDepositSale($eSale)
			->whereStatus(Invoice::GENERATED)
			->sort([
				'number' => SORT_ASC
			])
			->getCollection();

	}

	/**
	 * Ce que les factures d'acompte de la vente ont facturé, leurs avoirs déduits. Celles qui attendent leur numéro
	 * comptent : elles sont confirmées et ne se retirent plus.
	 */
	public static function getDepositsAmount(Sale $eSale): float {

		return round(Invoice::model()
			->whereDepositSale($eSale)
			->whereStatus('IN', [Invoice::CONFIRMED, Invoice::GENERATED])
			->getValue(new \Sql('COALESCE(SUM(priceIncludingVat), 0)', 'float')), 2);

	}

	/** Les factures d'acompte de la vente, numérotées, que leurs avoirs n'ont pas entièrement rendues. */
	public static function getDepositsToCredit(Sale $eSale): \Collection {

		return self::getDepositsBySale($eSale)->find(fn(Invoice $eInvoice) => (
			$eInvoice['creditNoteOf']->empty() and
			self::getDepositToCredit($eInvoice) > 0.0
		));

	}

	public static function getLastDate(\structure\Structure $eStructure): ?string {

		return Invoice::model()
			->whereStructure($eStructure)
			->getValue(new \Sql('MAX(date)'));

	}

	public static function getNew(\structure\Structure $eStructure, string $profile): Invoice {

		$lastDate = \selling\InvoiceLib::getLastDate($eStructure);

		$eConfiguration = $eStructure->conf(Configuration::class);

		return new \selling\Invoice([
			'profile' => $profile,
			'structure' => $eStructure,
			'paymentCondition' => $eConfiguration['invoicePaymentCondition'],
			'header' => $eConfiguration['invoiceHeader'],
			'footer' => $eConfiguration['invoiceFooter'],
			'customerElectronicAddress' => NULL,
			'structureElectronicAddress' => NULL,
			'creditNoteOf' => new Invoice(),
			'lastDate' => $lastDate,
			'date' => max(\Clock::date(), $lastDate)
		]);

	}

	/**
	 * Les factures d'un client. `$numbered` ne garde que celles qui lui sont remises : numérotées, le numéro n'étant posé
	 * qu'à la génération. La fiche client de la structure les garde toutes, brouillons compris.
	 */
	public static function getByCustomer(Customer $eCustomer, bool $numbered = FALSE): \Collection {

		return Invoice::model()
			->select(Invoice::getSelection())
			->whereCustomer($eCustomer)
			->whereStatus('!=', Invoice::DRAFT, if: $numbered)
			->whereNumber('!=', NULL, if: $numbered)
			->sort(['id' => SORT_DESC])
			->getCollection();

	}

	/** Les factures de plusieurs fiches client, `$numbered` comme dans `getByCustomer()`. */
	public static function getByCustomers(\Collection $cCustomer, ?int $limit = NULL, int $offset = 0, bool $numbered = FALSE): \Collection {

		return Invoice::model()
			->select(Invoice::getSelection())
			->whereCustomer('IN', $cCustomer)
			->whereStatus('!=', Invoice::DRAFT, if: $numbered)
			->whereNumber('!=', NULL, if: $numbered)
			->sort(['id' => SORT_DESC])
			->getCollection($offset, $limit);

	}

	/**
	 * Le nombre de factures remises à un client, par structure : celles que `getByCustomers()` rend avec `$numbered`.
	 */
	public static function countByCustomers(\Collection $cCustomer): array {

		if($cCustomer->empty()) {
			return [];
		}

		return Invoice::model()
			->select([
				'structure',
				'count' => new \Sql('COUNT(*)', 'int')
			])
			->whereCustomer('IN', $cCustomer)
			->whereStatus('!=', Invoice::DRAFT)
			->whereNumber('!=', NULL)
			->group('structure')
			->getCollection()
			->getColumn('count', 'structure');

	}

	public static function existsQualifiedSales(\structure\Structure $eStructure): bool {

		return Sale::model()
			->whereStructure($eStructure)
			->wherePreparationStatus(Sale::DELIVERED)
			->whereProfile('!=', Sale::MARKET)
			->whereMarketParent(NULL)
			->exists();

	}

	/**
	 * Les factures de la structure qui attendent une relance, `REMINDER_FIRST` ou `REMINDER_SECOND`, sur le filtre de
	 * leur tuile (`getFigures()`), toutes pages de la liste comprises. `reminderCollection()` les trie de nouveau une à
	 * une.
	 */
	public static function getForReminder(\structure\Structure $eStructure, string $reminder): \Collection {

		$cInvoicePass = self::getPassAwaiting($eStructure);

		$mInvoice = Invoice::model()->whereStructure($eStructure);
		self::applyReminder($mInvoice, $eStructure->conf(Configuration::class), $cInvoicePass, $reminder);

		return $mInvoice
			->select(Invoice::getSelection())
			->getCollection();

	}

	/**
	 * Un geste de la barre relance une file, `REMINDER_FIRST` ou `REMINDER_SECOND`, et la barre ne poste
	 * que les factures qui l'attendent. Le serveur ne s'y fie pas : une facture a pu être relancée
	 * entre-temps depuis un autre onglet, et le POST se forge. Seules celles qui attendent encore cette
	 * relance partent, les autres sont ignorées, et le geste n'échoue que si aucune ne reste.
	 *
	 * @return \Collection les factures relancées
	 */
	public static function reminderCollection(\structure\Structure $eStructure, \Collection $cInvoice, string $reminder): \Collection {

		self::fillPassLate($cInvoice);

		$cInvoiceReminder = $cInvoice->find(fn(Invoice $eInvoice) => $eInvoice->getPendingReminder() === $reminder);

		if($cInvoiceReminder->empty()) {

			Invoice::fail(match($reminder) {
				Invoice::REMINDER_FIRST => 'noReminderFirst',
				Invoice::REMINDER_SECOND => 'noReminderSecond'
			});

			return $cInvoiceReminder;

		}

		foreach($cInvoiceReminder as $eInvoice) {
			self::reminder($eStructure, $eInvoice);
		}

		return $cInvoiceReminder;

	}

	/**
	 * La relance que la facture attend, par e-mail, son PDF joint. Celle d'un abonnement réclame la part en retard à ce
	 * jour (`fillPassLate()`), relue ici, et l'e-mail dit si un avoir en déduit une part, que le PDF ne retire pas.
	 */
	public static function reminder(\structure\Structure $eStructure, Invoice $eInvoice): void {

		$eStructure->expects([
			'name',
		]);

		if(\structure\StructureLib::checkInstalled($eStructure) === FALSE) {
			return;
		}

		$eInvoice->expects([
			'customer' => ['email']
		]);

		$eCustomer = $eInvoice['customer'];
		$customerEmails = $eCustomer->getDocumentEmails(Pdf::INVOICE);

		if($customerEmails === []) {
			Pdf::fail('noCustomerEmail');
			return;
		}

		$ePdfContent = $eInvoice['content'];

		if(PdfContent::model()
			->select('hash')
			->get($ePdfContent) === FALSE) {
			Invoice::fail('fileEmpty');
			return;
		}

		// Avant `acceptReminder()`, qui la refuse aussi mais sans dire que les avoirs la couvrent
		if(self::isFinalCovered($eInvoice)) {
			Invoice::fail('reminderCovered');
			return;
		}

		self::fillPassLate(new \Collection([$eInvoice]));

		if($eInvoice->acceptReminder() === FALSE) {
			Invoice::fail('fileAlreadyReminder');
			return;
		}

		// Lu avant la réservation : une relance partie sans son PDF ne se refait plus. Une facture partie par e-mail est close,
		// et la régénérer ferait un autre document que celui du client
		$pdf = PdfLib::getAttachmentByPdf($ePdfContent);

		if($pdf === NULL) {
			Invoice::fail($eInvoice->acceptRegenerate() ? 'fileMissingReminder' : 'fileMissingLocked', [$eInvoice['number']]);
			return;
		}

		$cSale = SaleLib::getByInvoice($eInvoice);

		$isSecond = $eInvoice->isReminded();

		// La relance se réserve avant de partir, comme l'envoi de la facture (`updateEmailed()`) : deux relances parties
		// ensemble ont jugé `acceptReminder()` sur la même lecture, et seule la première change la ligne
		if(self::updateReminded($eInvoice) === FALSE) {
			Invoice::fail('fileAlreadyReminder');
			return;
		}

		if($isSecond) {

			// La deuxième relance a un texte par défaut pour chaque public, et un professionnel le reçoit
			// sans retomber sur l'e-mail des particuliers.
			$customize = match($eInvoice['taxes']) {
				Invoice::EXCLUDING => \mail\Customize::SALE_REMINDER_SECOND_PRO,
				Invoice::INCLUDING => \mail\Customize::SALE_REMINDER_SECOND_PRIVATE
			};
			$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, $customize);

		} else {

			$template = NULL;

			if($eInvoice['taxes'] === Invoice::EXCLUDING) {
				$customize = \mail\Customize::SALE_REMINDER_PRO;
				$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, $customize);
			}

			if($template === NULL) {
				$customize = \mail\Customize::SALE_REMINDER_PRIVATE;
				$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, $customize);
			}

		}

		$eInvoice['owedShown'] = ($eInvoice->getPassLate() === NULL) ? NULL : self::getOwed($eInvoice);

		$content = new PdfUi()->getReminderMail($eStructure, $eInvoice, $cSale, $customize, $template);

		// Un message par adresse, pour qu'aucun destinataire ne voie les autres
		foreach($customerEmails as $customerEmail) {

			new \mail\SendLib()
				->setStructure($eStructure)
				->setCustomer($eCustomer)
				->setFromName($eStructure['name'])
				->setTo($customerEmail)
				->setReplyTo($eStructure['legalEmail'])
				->setContent(...$content)
				->addAttachment($pdf, $eInvoice['number'].'.pdf', 'application/pdf')
				->send();

		}

	}

	/**
	 * Pose la date de la relance que la facture attend, à condition que son état de relance soit encore celui que porte
	 * l'élément, sur lequel l'appelant a jugé la relance. Rend FALSE sans rien écrire quand une autre relance l'a changé
	 * depuis la lecture. Une 1re relance efface la date d'une 2e envoyée pour une échéance précédente de l'abonnement
	 * (`Invoice::isReminded()`).
	 */
	public static function updateReminded(Invoice $e): bool {

		$e->expects(['remindedAt', 'secondRemindedAt']);

		$date = \Clock::date();
		$values = $e->isReminded() ? ['secondRemindedAt' => $date] : ['remindedAt' => $date, 'secondRemindedAt' => NULL];

		$affected = Invoice::model()
			->whereRemindedAt($e['remindedAt'])
			->whereSecondRemindedAt($e['secondRemindedAt'])
			->update($e, $values);

		if($affected === 0) {
			return FALSE;
		}

		$e->merge($values);

		return TRUE;

	}

	public static function createCollection(\Collection $c): void {

		foreach($c as $e) {
			self::create($e);
		}

	}

	/**
	 * `$pass` : la résiliation d'un abonnement crée elle-même sa facture sous ses verrous (`\pass\PassLib::cancel()`), sans ce
	 * qui la fermerait au producteur (`\pass\PassLib::getInvoiceRefusals()`).
	 */
	public static function create(Invoice $e, bool $pass = FALSE): void {

		$e->expects([
			'structure',
			'customer' => ['electronicAddress'],
			'customerElectronicAddress',
			'date', 'paymentCondition',
			'status'
		]);

		if($e['status'] === Invoice::GENERATED) {
			throw new \UnsupportedException();
		}

		Invoice::model()->beginTransaction();

			// Une carte enregistrée sur un abonnement depuis `build()` se relit sous son verrou, pris avant celui de sa vente
			if(
				$e['profile'] === Invoice::FINAL and
				$e['cSale']->first()->isPassSubscription() and
				$pass === FALSE
			) {

				$refusal = \pass\PassLib::getInvoiceRefusal($e['cSale']->first(), lock: TRUE);

				if($refusal !== NULL) {
					Invoice::model()->commit();
					Invoice::fail('sales.'.$refusal);
					return;
				}

			}

			// Une demande de remboursement posée sur un avoir depuis `build()` se relit sous verrou, avant toute autre lecture :
			// `claim()` verrouille l'avoir, l'un attend l'autre. Seul, l'avoir remboursé se facture une fois Stripe d'accord
			if($e['profile'] === Invoice::FINAL) {

				$cSaleInvoiceable = \payment\OnlineRefundLib::excludeRequested($e['cSale'], pendingOnly: ($e['cSale']->count() === 1), lock: TRUE);

				if($cSaleInvoiceable->count() !== $e['cSale']->count()) {
					// Rien n'est écrit : `commit()` ferme ce niveau, quand `rollBack()` déferait aussi la transaction d'un appelant
					Invoice::model()->commit();
					throw new \NotExpectedAction('Stripe refund requested on a sale of the invoice');
				}

			}

			if(self::acceptCreateLocked($e) === FALSE) {
				Invoice::model()->commit();
				Invoice::fail('sales.complete');
				return;
			}

			// Un envoi au TPE prend la vente avant de s'écrire : né depuis `build()`, il se voit sous son verrou
			if(
				$e['profile'] === Invoice::FINAL and
				\payment\TerminalLib::isSentBySales($e['cSale'])
			) {
				Invoice::model()->commit();
				Invoice::fail('sales.readerCheckout');
				return;
			}

			$e['document'] = NULL;

			$e['generation'] = match($e['status']) {
				Invoice::DRAFT => NULL,
				Invoice::CONFIRMED => $e['generation'] ?? Invoice::WAITING,
			};

			$e['createdAt'] = Invoice::model()->now(); // Besoin de la date pour pouvoir envoyer le PDF par e-mail dans la foulée

			$e['nature'] = NULL;
			$e['organic'] = FALSE;
			$e['conversion'] = FALSE;

			switch($e['profile']) {

				case Invoice::FINAL :

					// Rien n'est écrit : `commit()` ferme ce niveau, quand `rollBack()` déferait aussi la transaction d'un appelant
					if(self::createFinal($e) === FALSE) {
						Invoice::model()->commit();
						return;
					}

					// La carte ne débite plus un abonnement facturé, sa part irait sur la vente sans la facture : à retirer quand
					// le débit s'écrira sur elle
					if($e['cSale']->first()->isPassSubscription()) {
						\pass\PassLib::stopCard($e['cSale']->first()['pass']);
					}
					break;

				case Invoice::DEPOSIT :
					self::createDeposit($e);
					break;

			}

			if(
				$e['customerElectronicAddress'] !== NULL and
				$e['customer']['electronicAddress'] === NULL
			) {

				$e['customer']['electronicAddress'] = $e['customerElectronicAddress'];
				CustomerLib::update($e['customer'], ['electronicAddress']);

			}

			if($e['structure']->conf(\structure\Feature::class)['hasInvoices'] === FALSE) {

				\structure\FeatureLib::updateFeature($e['structure'], 'hasInvoices', TRUE);

			}

			HistoryLib::createByElement($e, 'invoice-created');

		Invoice::model()->commit();

		if($e['generation'] === Invoice::NOW) {

			$e['customer'] = CustomerLib::getById($e['customer']['id']);
			$e['structure'] = \structure\StructureLib::getById($e['structure']['id']);

			self::generate($e);

		}

	}

	/**
	 * Ce que `build()` a vérifié avant la transaction, relu sous verrou dans la transaction : deux demandes parties
	 * ensemble, de deux onglets ou de deux personnes, l'ont lu toutes deux avant que l'une écrive. Une vente ne porte
	 * qu'une facture (`SaleLib::getAcceptedForInvoice()`), et un règlement qu'une facture d'acompte
	 * (`\payment\Payment::acceptDeposit()`). L'avoir d'une facture d'acompte a sa propre garde, sous le verrou de la
	 * vente (`createDepositCreditNote()`).
	 */
	private static function acceptCreateLocked(Invoice $e): bool {

		return match($e['profile']) {

			// L'état et le trop-perçu se jugent comme dans `SaleLib::getAcceptedForInvoice()`
			Invoice::FINAL => Sale::model()
				->select(['id', 'invoice', 'overpaidAllocation', 'preparationStatus', 'paymentStatus'])
				->whereId('IN', $e['cSale'])
				->option('for-update')
				->getCollection()
				->contains(fn(Sale $eSale) => (
					$eSale['invoice']->notEmpty() or
					$eSale['overpaidAllocation'] !== NULL or
					(
						in_array($eSale['preparationStatus'], SellingSetting::SALE_INVOICE_STATUS) === FALSE and
						(
							in_array($eSale['preparationStatus'], SellingSetting::SALE_INVOICE_PAID_STATUS) === FALSE or
							$eSale['paymentStatus'] !== Sale::PAID
						)
					)
				)) === FALSE,

			Invoice::DEPOSIT => (
				$e['creditNoteOf']->notEmpty() or
				\payment\Payment::model()
					->select(['amountIncludingVat', 'source', 'status'])
					->whereId($e['depositPayment'])
					->getForUpdate()
					->acceptDeposit()
			)

		};

	}

	public static function createDeposit(Invoice $e): void {

		$e->expects([
			'depositSale', 'depositPayment', 'creditNoteOf',
		]);

		$eSale = $e['depositSale'];

		if($e['creditNoteOf']->empty()) {
			self::fillDepositForCreate($e, $eSale);
		} else {
			self::fillDepositCreditNoteForCreate($e, $eSale);
		}

		parent::create($e);

		\payment\PaymentTransactionLib::associateDepositInvoice($e);

		SaleLib::secure($eSale);

	}

	/**
	 * Les avoirs d'une facture d'acompte (`cInvoiceCredit`), ce qu'ils n'ont pas encore rendu (`depositToCredit`), et
	 * l'entrée de sa vente en comptabilité, que `Invoice::acceptDepositCreditNote()` lit. Toute autre facture n'a aucun avoir.
	 */
	public static function fillDepositToCredit(Invoice $e): void {

		$isDeposit = ($e->isDeposit() and $e['creditNoteOf']->empty());

		$e['cInvoiceCredit'] = $isDeposit ? self::getCreditNotesByDeposit($e) : new \Collection();
		$e['depositToCredit'] = $isDeposit ? round($e['priceIncludingVat'] + $e['cInvoiceCredit']->sum('priceIncludingVat'), 2) : 0.0;

		if($isDeposit) {
			$e['depositSale']['accountingHash'] = Sale::model()
				->whereId($e['depositSale'])
				->getValue('accountingHash');
		}

	}

	/** Lève le refus d'un avoir que la facture d'acompte n'accepte plus, avec l'issue quand sa vente est en comptabilité. */
	public static function checkDepositCreditNote(Invoice $e): bool {

		if($e->acceptDepositCreditNote()) {
			return TRUE;
		}

		// Une finale faite entre-temps se lit sur la page rechargée, comme un acompte que ses avoirs ont rendu
		$isAccounted = (
			$e['depositToCredit'] > 0.0 and
			$e['depositOf']->empty() and
			$e['depositSale']['accountingHash'] !== NULL
		);

		Invoice::fail($isAccounted ? 'depositCreditNote.accounted' : 'depositCreditNote');

		return FALSE;

	}

	private static function getDepositToCredit(Invoice $eInvoiceDeposit): float {

		$eInvoiceDeposit->expects(['priceIncludingVat']);

		// Un avoir porte un montant négatif
		$credited = Invoice::model()
			->whereCreditNoteOf($eInvoiceDeposit)
			->whereStatus('!=', Invoice::CANCELED)
			->getValue(new \Sql('COALESCE(SUM(priceIncludingVat), 0)', 'float'));

		return round($eInvoiceDeposit['priceIncludingVat'] + $credited, 2);

	}

	/**
	 * Le réglé de la vente est-il déjà sous ses factures d'acompte ? Un règlement négatif y a été noté sans avoir, avant que
	 * `\payment\PaymentTransactionLib::prepare()` le refuse, et l'avoir rendrait l'acompte une seconde fois.
	 */
	public static function isDepositRefunded(Sale $eSale): bool {

		$paid = \payment\Payment::model()
			->whereSale($eSale)
			->whereStatus(\payment\Payment::PAID)
			->getValue(new \Sql('COALESCE(SUM(amountIncludingVat), 0)', 'float'));

		return round($paid, 2) < self::getDepositsAmount($eSale);

	}

	// Une facture d'acompte annulée rendrait à la vente un règlement que ses avoirs ont déjà remboursé
	private static function checkNotCredited(Invoice $e): bool {

		$e->expects(['profile', 'creditNoteOf']);

		if(
			$e->isDeposit() and
			$e['creditNoteOf']->empty() and
			self::getCreditNotesByDeposit($e)->notEmpty()
		) {
			Invoice::fail('status.credited', [$e]);
			return FALSE;
		}

		return TRUE;

	}

	/** Les modes par lesquels la structure rend un acompte : ceux qui se choisissent à la main, sans la cagnotte, qui ne règle pas un acompte. */
	public static function getDepositRefundMethods(Invoice $e): \Collection {

		$e->expects(['structure', 'customer']);

		return \payment\MethodLib::getForManualPayment($e['structure'], CustomerLib::getById($e['customer']['id']))
			->find(fn(\payment\Method $eMethod) => $eMethod['fqn'] !== \payment\MethodLib::WALLET);

	}

	/**
	 * Le mode, la date et le montant du remboursement d'un acompte, que `creditDeposit()` écrit. L'argent ne repart pas
	 * avant d'être reçu, et le montant ne dépasse pas ce qui reste à rendre (`fillDepositToCredit()`).
	 */
	public static function buildDepositRefund(Invoice $e, array $input): \payment\Payment {

		$e->expects(['structure', 'customer', 'depositPayment', 'depositToCredit']);

		$ePayment = new \payment\Payment([
			'structure' => $e['structure'],
			'customer' => $e['customer'],
			'source' => \payment\Payment::SALE,
			'sale' => new Sale(),
			'status' => \payment\Payment::PAID,
		]);

		$fw = new \FailWatch();

		$ePayment->build(['method', 'paidAt'], $input);

		$fw->validate();

		if($ePayment['method']['fqn'] === \payment\MethodLib::WALLET) {
			Invoice::fail('depositRefund.wallet', wrapper: 'method');
		}

		$paidAt = \payment\Payment::model()
			->whereId($e['depositPayment'])
			->getValue('paidAt');

		if($ePayment['paidAt'] < $paidAt) {
			Invoice::fail('depositRefund.paidAt', [$paidAt], 'paidAt');
		}

		$amount = round(var_filter($input['amount'] ?? NULL, '?float') ?? 0.0, 2);

		if($amount <= 0.0) {
			Invoice::fail('depositRefund.amount', wrapper: 'amount');
		} else {

			$ePayment['amountIncludingVat'] = -$amount;

			if($amount > $e['depositToCredit']) {
				Invoice::fail('depositRefund.amountMax', [$e['depositToCredit']], 'amount');
			}

		}

		return $ePayment;

	}

	/**
	 * « Créer un avoir » sur la facture d'acompte d'une vente : l'avoir de ce qui est rendu, l'acompte ou une part, daté du
	 * jour, qui rectifie la taxe facturée (CGI, art. 272, 1), et le règlement négatif de `$ePaymentRefund`, à son mode et à
	 * sa date. L'argent a pu partir avant l'avoir, et garde sa date : l'import en comptabilité écrit la taxe rendue à cette
	 * date-là, sauf à l'engagement avec la taxe sur les débits, où elle suit l'avoir.
	 *
	 * La facture se relit sous le verrou de la vente, que `createDepositCreditNote()` reprend. Rend l'avoir, ou une facture
	 * vide, le refus levé, quand elle ne prend plus cet avoir : un autre onglet vient de le créer, la finale est faite ou la
	 * vente est entrée en comptabilité entretemps.
	 *
	 * `$toCredit` est ce qui restait à rendre à l'affichage du formulaire : l'avoir d'une part, envoyé deux fois, tiendrait
	 * encore dans ce qui reste et en créerait un second, qu'un numéro de facture empêche de supprimer.
	 */
	public static function creditDeposit(Invoice $e, \payment\Payment $ePaymentRefund, ?string $comment, float $toCredit): Invoice {

		$e->expects(['depositSale']);

		Sale::model()->beginTransaction();

			$eSale = Sale::model()
				->select(['id', 'accountingHash'])
				->whereId($e['depositSale'])
				->getForUpdate();

			$eInvoice = self::getById($e['id']);
			self::fillDepositToCredit($eInvoice);

			// Lu sous le verrou : un import a pu passer depuis l'affichage
			$eInvoice['depositSale']['accountingHash'] = $eSale['accountingHash'];

			if(self::checkDepositCreditNote($eInvoice) === FALSE) {
				Sale::model()->commit();
				return new Invoice();
			}

			if(
				round($toCredit, 2) !== $eInvoice['depositToCredit'] or
				-$ePaymentRefund['amountIncludingVat'] > $eInvoice['depositToCredit']
			) {
				Sale::model()->commit();
				Invoice::fail('depositCreditNote.changed');
				return new Invoice();
			}

			if(self::isDepositRefunded($eInvoice['depositSale'])) {
				Sale::model()->commit();
				Invoice::fail('depositCreditNote.refunded');
				return new Invoice();
			}

			$eInvoiceCredit = self::createDepositCreditNote($eInvoice, $ePaymentRefund, \Clock::date(), $comment, -$ePaymentRefund['amountIncludingVat']);

			HistoryLib::createByElement($eInvoice, 'invoice-credit-note-created');

		Sale::model()->commit();

		return $eInvoiceCredit;

	}

	/**
	 * L'avoir d'une facture d'acompte, qui rend l'acompte encaissé : une facture d'acompte refuse tout règlement, seul
	 * un avoir qui la cite (`creditNoteOf`, BT-25) porte le remboursement. Le remboursement, de `$ePaymentRefund` (mode
	 * et date), est écrit sur la vente puis repris par l'avoir (`associateDepositInvoice()`), comme l'acompte l'a été.
	 * L'avoir est daté de `$date`, et porte `$comment` en commentaire interne, celui de la page de la facture.
	 *
	 * L'avoir rend `$amount`, ou l'acompte entier. Sous le verrou de la vente : les avoirs non annulés d'un acompte ne
	 * rendent pas plus que lui, et celui de l'acompte entier est le seul.
	 */
	public static function createDepositCreditNote(Invoice $eInvoiceDeposit, \payment\Payment $ePaymentRefund, string $date, ?string $comment = NULL, ?float $amount = NULL): Invoice {

		$eInvoiceDeposit->expects(['structure', 'customer', 'depositSale', 'priceIncludingVat']);
		$ePaymentRefund->expects(['method', 'paidAt']);

		Sale::model()->beginTransaction();

			$eSale = Sale::model()
				->select(Sale::getSelection())
				->whereId($eInvoiceDeposit['depositSale'])
				->getForUpdate();

			$lastDate = self::getLastDate($eInvoiceDeposit['structure']);
			$amount ??= $eInvoiceDeposit['priceIncludingVat'];

			if(
				$amount > self::getDepositToCredit($eInvoiceDeposit) or
				($lastDate !== NULL and $date < $lastDate)
			) {
				Sale::model()->commit();
				throw new \NotExpectedAction('Deposit invoice #'.$eInvoiceDeposit['id'].' already credited or dated before the last invoice');
			}

			$ePaymentRefund->merge([
				'structure' => $eInvoiceDeposit['structure'],
				'amountIncludingVat' => -$amount,
				'status' => \payment\Payment::PAID,
			]);

			\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([$ePaymentRefund]));

			$e = self::getNew($eInvoiceDeposit['structure'], Invoice::DEPOSIT)->merge([
				'customer' => CustomerLib::getById($eInvoiceDeposit['customer']['id']),
				'generation' => Invoice::WAITING,
				'depositSale' => $eSale,
				'depositPayment' => $ePaymentRefund,
				'creditNoteOf' => $eInvoiceDeposit,
			]);

			$properties = array_merge(array_values(array_diff(self::getPropertiesCreate()($e), ['header', 'footer'])), ['comment']);

			$fw = new \FailWatch();

			$e->build($properties, [
				'date' => $date,
				'status' => Invoice::CONFIRMED,
				'comment' => $comment,
			]);

			$fw->validate(onKo: fn() => Sale::model()->rollBack());

			self::create($e);

		Sale::model()->commit();

		return $e;

	}

	public static function fillDepositForCreate(Invoice $e, Sale $eSale): void {

		$e['cSale'] = new \Collection([$eSale]);
		$e['sales'] = [$eSale['id']];

		$e['nature'] = $eSale['nature'];

		$e['taxes'] = $eSale['taxes'];
		$e['hasVat'] = $eSale['hasVat'];

		$eSale['cItem'] = \selling\ItemLib::getBySale($eSale);

		self::fillVatMentions($e, new \Collection([$eSale]));


		$ratios = new \preaccounting\RatioTransactionLib($eSale)->filterByPayment($e['depositPayment']);

		$vatByRate = [];

		$priceExcludingVat = 0.0;
		$priceIncludingVat = 0.0;

		// Calcul de la somme de TVA sur les différentes ventes
		$totalVat = 0.0;

		foreach($ratios as ['splitByPayments' => $splitByPayments, 'vatRate' => $vatRate]) {

			[
				'vat' => $vat,
				'amountIncludingVat' => $amountIncludingVat,
				'amountExcludingVat' => $amountExcludingVat
			] = $splitByPayments[$e['depositPayment']['id']];

			$vatByRate[] = [
				'vatRate' => $vatRate,
				'vat' => $vat,
				'amount' => match($e['taxes']) {
					Invoice::INCLUDING => $amountIncludingVat,
					Invoice::EXCLUDING => $amountExcludingVat,
				},
				'amountIncludingVat' => $amountIncludingVat,
				'amountExcludingVat' => $amountExcludingVat
			];

			$totalVat += $vat;
			$priceExcludingVat += $amountExcludingVat;
			$priceIncludingVat += $amountIncludingVat;

		}

		$totalVat = round($totalVat, 2);
		$priceExcludingVat = round($priceExcludingVat, 2);
		$priceIncludingVat = round($priceIncludingVat, 2);

		$e->merge([
			'vatByRate' => $vatByRate,
			'vat' => $totalVat,
			'priceExcludingVat' => $priceExcludingVat,
			'priceIncludingVat' => $priceIncludingVat,
			'netPriceIncludingVat' => $priceIncludingVat,
		]);

	}

	/**
	 * L'avoir d'une facture d'acompte, de signe contraire et aux mêmes taux (BOI-TVA-DED-40-10-20, § 80). Ce qu'il rend,
	 * le montant de son règlement, se partage entre les taux selon ce que les avoirs précédents leur ont laissé : celui qui
	 * rend tout le reste solde l'acompte au centime, taux par taux.
	 * Son règlement n'est pas réparti comme l'acompte par `filterByPayment()` : il rend ce que l'acompte a encaissé.
	 */
	private static function fillDepositCreditNoteForCreate(Invoice $e, Sale $eSale): void {

		$eInvoiceDeposit = Invoice::model()
			->select(['nature', 'taxes', 'hasVat', 'vat', 'vatByRate', 'priceIncludingVat', 'mentionAutoliquidation', 'mentionArticle293', 'mentionArticle262', 'mentionArticle262Ter', 'mentionArticle259', 'mentionCashChargeability', 'mentionDebitsOption'])
			->whereId($e['creditNoteOf'])
			->get();

		$e['cSale'] = new \Collection([$eSale]);
		$e['sales'] = [$eSale['id']];

		$amount = -$e['depositPayment']['amountIncludingVat'];
		$left = self::getDepositRatesLeft($e['creditNoteOf'], $eInvoiceDeposit['vatByRate']);
		$leftTotal = round(array_sum(array_column($left, 'amountIncludingVat')), 2);

		$vatByRate = [];
		$totalVat = 0.0;

		$leftBefore = 0.0;
		$amountBefore = 0.0;

		foreach($left as $rate) {

			// Le cumul arrondi, et non chaque part, pour que les taux rendent ensemble le montant exact
			$leftBefore += $rate['amountIncludingVat'];
			$amountCumulated = round($amount * $leftBefore / $leftTotal, 2);

			$amountIncludingVat = round($amountCumulated - $amountBefore, 2);
			$amountBefore = $amountCumulated;

			$vat = ($rate['amountIncludingVat'] === 0.0) ? $rate['vat'] : round($rate['vat'] * $amountIncludingVat / $rate['amountIncludingVat'], 2);
			$amountExcludingVat = round($amountIncludingVat - $vat, 2);

			$vatByRate[] = [
				'vatRate' => $rate['vatRate'],
				'vat' => -$vat,
				'amount' => match($eInvoiceDeposit['taxes']) {
					Invoice::INCLUDING => -$amountIncludingVat,
					Invoice::EXCLUDING => -$amountExcludingVat,
				},
				'amountIncludingVat' => -$amountIncludingVat,
				'amountExcludingVat' => -$amountExcludingVat,
			];

			$totalVat += $vat;

		}

		$totalVat = round($totalVat, 2);

		// Un acompte en franchise a pu être facturé avant que la structure ne coche la mention (`isArticle293()`). Sa TVA se lit
		// sur lui : les taux de la vente ont pu changer depuis
		$mentionArticle293 = (
			$eInvoiceDeposit['mentionArticle293'] or (
				$e['structure']->conf(Configuration::class)['invoiceVatArticle293'] and
				$eInvoiceDeposit['vat'] === 0.0 and
				$eSale['vatApplication'] === Sale::NORMAL and
				VatRegimeLib::isLiableByDate($e['cSale'], $e, hasVatDefault: TRUE) === FALSE
			)
		);

		$e->merge([
			'nature' => $eInvoiceDeposit['nature'],
			'taxes' => $eInvoiceDeposit['taxes'],
			'hasVat' => $eInvoiceDeposit['hasVat'],
			'mentionAutoliquidation' => $eInvoiceDeposit['mentionAutoliquidation'],
			'mentionArticle293' => $mentionArticle293,
			'mentionArticle262' => $eInvoiceDeposit['mentionArticle262'],
			'mentionArticle262Ter' => $eInvoiceDeposit['mentionArticle262Ter'],
			'mentionArticle259' => $eInvoiceDeposit['mentionArticle259'],
			'mentionCashChargeability' => $eInvoiceDeposit['mentionCashChargeability'],
			'mentionDebitsOption' => $eInvoiceDeposit['mentionDebitsOption'],
			'vatByRate' => $vatByRate,
			'vat' => -$totalVat,
			'priceExcludingVat' => -round($amount - $totalVat, 2),
			'priceIncludingVat' => -$amount,
			'netPriceIncludingVat' => -$amount,
		]);

	}

	/**
	 * Ce que les avoirs d'une facture d'acompte ont laissé de chacun de ses taux, dans l'ordre de `$vatByRate`, que
	 * chaque avoir reprend (`fillDepositCreditNoteForCreate()`).
	 */
	private static function getDepositRatesLeft(Invoice $eInvoiceDeposit, array $vatByRate): array {

		$cInvoiceCredit = Invoice::model()
			->select(['vatByRate'])
			->whereCreditNoteOf($eInvoiceDeposit)
			->whereStatus('!=', Invoice::CANCELED)
			->getCollection();

		foreach($cInvoiceCredit as $eInvoiceCredit) {
			foreach($eInvoiceCredit['vatByRate'] as $position => $rate) {
				foreach(['vat', 'amountIncludingVat'] as $key) {
					$vatByRate[$position][$key] = round($vatByRate[$position][$key] + $rate[$key], 2);
				}
			}
		}

		return $vatByRate;

	}

	/**
	 * Rend FALSE, sans rien écrire, quand un acompte de la vente empêche de la facturer (`handleDepositsBeforeCreate()`).
	 */
	public static function createFinal(Invoice $e): bool {

		$e->expects([
			'cSale', 'sales',
		]);

		$cSale = $e['cSale'];

		// Lues par `build()` avant la transaction : une ligne écrite depuis a changé les totaux de sa vente, et la facture
		// porterait les lignes d'aujourd'hui sous le total d'hier
		foreach($cSale as $eSale) {
			Sale::model()->reloadForUpdate($eSale, [
				'taxes', 'hasVat', 'nature', 'organic', 'conversion',
				'vatByRate', 'vat', 'priceExcludingVat', 'priceIncludingVat',
			]);
		}

		// On supprime les éventuels brouillons de factures d'acomptes
		if(self::handleDepositsBeforeCreate($e) === FALSE) {
			return FALSE;
		}

		// Relues ici quel que soit l'appelant : les totaux d'une facture pro sont la somme des lignes telles
		// qu'elles partiront dans la facture électronique
		SaleLib::fillItems($cSale);

		self::fillFinalForCreate($e, $cSale);

		// La vente déjà écrite à l'engagement, seule dans sa facture (`Invoice::sales.accounted`), donne sa pièce à la
		// facture : l'import ne l'écrit pas une seconde fois, et ses règlements se lettrent avec elle. Au livre des
		// recettes la pièce est celle du règlement, qui passe sur la facture avec son empreinte (`associateFinalInvoice()`).
		// Relue sous verrou dans la transaction : un import passé depuis le `build()` a pu la poser
		$e['accountingHash'] = ($cSale->count() === 1) ?
			Sale::model()
				->whereId($cSale->first()['id'])
				->option('for-update')
				->getValue('accountingHash') :
			NULL;

		parent::create($e);

		\payment\PaymentTransactionLib::associateFinalInvoice($e);

		foreach($e['cSale'] as $eSale) {
			SaleLib::associateInvoice($eSale, $e);
		}

		self::handleDepositsAfterCreate($e);

		self::notify('invoiceCreated', $e);

		return TRUE;

	}

	protected static function handleDepositsAfterCreate(Invoice $e): void {

		Invoice::model()
			->whereId('IN', $e['deposits'])
			->update([
				'depositOf' => $e
			]);

	}

	/**
	 * Rend FALSE, sans rien écrire, quand un acompte de la vente empêche de la facturer.
	 */
	protected static function handleDepositsBeforeCreate(Invoice $e): bool {

		$e->expects(['cSale']);

		$e['deposits'] = [];

		if($e['cSale']->count() > 1) {

			$e['paymentDepositAmount'] = NULL;
			return TRUE;

		}

		$depositAmount = 0.0;

		// Sous verrou : une génération d'acompte qui échoue entre-temps lui laisse son numéro (`associateDocument()`). La
		// sélection complète porte ce que `delete()` juge par `Invoice::acceptDelete()`
		$cInvoiceDeposit = Invoice::model()
			->select(Invoice::getSelection())
			->whereDepositSale('IN', $e['cSale'])
			->whereStatus('!=', Invoice::CANCELED)
			->option('for-update')
			->getCollection();

		// Un acompte au brouillon qui porte déjà un numéro ne s'efface pas (`Invoice::acceptDelete()`) : la facture de la vente
		// attend qu'il soit validé de nouveau, et le déduira alors. Refusé avant toute écriture
		$eInvoiceNumbered = $cInvoiceDeposit->find(fn(Invoice $eInvoiceDeposit) => (
			$eInvoiceDeposit['status'] === Invoice::DRAFT and
			$eInvoiceDeposit['document'] !== NULL
		))->first();

		if($eInvoiceNumbered !== NULL) {
			Invoice::fail('depositNumbered', [$eInvoiceNumbered['number']]);
			return FALSE;
		}

		// Un acompte n'a son numéro qu'une fois son PDF rendu, et la facture de la vente le cite : elle attend, une heure au plus
		// quand le rendu a échoué (`generateFail()`)
		if($cInvoiceDeposit->contains(fn(Invoice $eInvoiceDeposit) => $eInvoiceDeposit['status'] === Invoice::CONFIRMED)) {
			Invoice::fail('depositWaiting');
			return FALSE;
		}

		foreach($cInvoiceDeposit as $eInvoiceDeposit) {

			// On supprime les factures en brouillon, sauf celles d'un abonnement, qui ne s'effacent jamais
			// (`generateFail()` ne les remet pas au brouillon)
			if($eInvoiceDeposit['status'] === Invoice::DRAFT) {

				if($e['cSale']->first()->isPassSubscription()) {
					throw new \UnsupportedException();
				}

				self::delete($eInvoiceDeposit);

			} else {

				$e['deposits'][] = $eInvoiceDeposit['id'];
				$depositAmount = round($depositAmount + $eInvoiceDeposit['priceIncludingVat'], 2);

				self::close($eInvoiceDeposit);

			}

		}

		if($e['deposits']) {
			$e['paymentDepositAmount'] = $depositAmount;
		} else {
			$e['paymentDepositAmount'] = NULL;
		}

		return TRUE;

	}

	public static function fillFinalForCreate(Invoice $e, \Collection $cSale): void {

		$e->expects([
			'deposits',
			'paymentDepositAmount',
			'customer' => ['type'],
		]);

		$e['taxes'] = $cSale->first()['taxes'];
		$e['hasVat'] = $cSale->first()['hasVat'];

		self::fillVatMentions($e, $cSale);

		foreach($cSale as $eSale) {

			if($eSale['organic']) {
				$e['organic'] = TRUE;
			}

			if($eSale['conversion']) {
				$e['conversion'] = TRUE;
			}

			if($eSale['nature'] === Sale::GOOD) {
				$e['nature'] = in_array($e['nature'], [NULL, Invoice::GOOD]) ? Invoice::GOOD : Invoice::MIXED;
			} else if($eSale['nature'] === Sale::SERVICE) {
				$e['nature'] = in_array($e['nature'], [NULL, Invoice::SERVICE]) ? Invoice::SERVICE : Invoice::MIXED;
			} else {
				$e['nature'] = Invoice::MIXED;
			}

			\payment\LinkLib::deleteByElement($eSale);

		}

		// La vente d'un abonnement, seule dans sa facture, partage elle-même sa base et sa taxe, quel que soit le client :
		// ses avoirs prennent chacun celles de leur cumul, et ensemble celles de la souscription
		// (`\pass\PassLib::getCreditNoteVat()`). Recalculée sur son seul montant ou sur ses lignes, la taxe d'un avoir ne
		// fermerait plus celle de la facture qu'il corrige
		if(
			$cSale->count() === 1 and
			$cSale->first()['pass']->notEmpty()
		) {
			$e->merge(self::getTotalsBySale($cSale->first()));
		} else {
			$e->merge(match($e['customer']['type']) {
				Customer::PRO => self::getTotalsByLines($cSale, $e['taxes']),
				Customer::PRIVATE => self::getTotalsBySales($cSale, $e['taxes']),
			});
		}

		if($e['paymentDepositAmount'] !== NULL) {
			$e['netPriceIncludingVat'] = round($e['priceIncludingVat'] - $e['paymentDepositAmount'], 2);
		} else {
			$e['netPriceIncludingVat'] = $e['priceIncludingVat'];
		}

	}

	/**
	 * Les totaux d'une facture adressée à un professionnel, calculés comme EN 16931 les recalcule à la réception
	 * de la facture électronique : la base de chaque taux est la somme des montants hors taxes des lignes,
	 * arrondis au centime comme ils partent (BT-131, BR-S-08), la TVA est cette base multipliée par le taux puis
	 * arrondie (BR-S-09), le total toutes taxes comprises est la base augmentée de la TVA (BR-CO-15). Une
	 * facture saisie toutes taxes comprises peut ainsi s'écarter d'un centime de la somme de ses ventes : la
	 * plateforme refuse toute autre arithmétique (décidé le 2026-10-30).
	 */
	public static function getTotalsByLines(\Collection $cSale, string $taxes): array {

		$bases = [];

		foreach($cSale as $eSale) {

			$eSale->expects(['cItem']);

			foreach($eSale['cItem'] as $eItem) {
				$bases[(string)$eItem['vatRate']] ??= 0.0;
				$bases[(string)$eItem['vatRate']] += round($eItem['netPriceExcludingVat'], 2);
			}

		}

		$vatByRate = [];
		$totalVat = 0.0;
		$priceExcludingVat = 0.0;

		foreach($bases as $vatRate => $base) {

			$base = round($base, 2);
			$vat = round($base * (float)$vatRate / 100, 2);

			$vatByRate[] = [
				'vatRate' => (float)$vatRate,
				'amount' => match($taxes) {
					Invoice::INCLUDING => round($base + $vat, 2),
					Invoice::EXCLUDING => $base,
				},
				'vat' => $vat
			];

			$totalVat += $vat;
			$priceExcludingVat += $base;

		}

		$totalVat = round($totalVat, 2);
		$priceExcludingVat = round($priceExcludingVat, 2);

		return [
			'vatByRate' => $vatByRate,
			'vat' => $totalVat,
			'priceExcludingVat' => $priceExcludingVat,
			'priceIncludingVat' => round($priceExcludingVat + $totalVat, 2),
		];

	}

	// Les totaux d'une facture d'une seule vente, ceux que la vente porte, taux par taux
	private static function getTotalsBySale(Sale $eSale): array {

		return [
			'vatByRate' => array_map(fn(array $vatByRate) => [
				'vatRate' => $vatByRate['vatRate'],
				'amount' => $vatByRate['amount'],
				'vat' => $vatByRate['vat'],
			], $eSale['vatByRate']),
			'vat' => $eSale['vat'],
			'priceExcludingVat' => $eSale['priceExcludingVat'],
			'priceIncludingVat' => $eSale['priceIncludingVat'],
		];

	}

	/**
	 * Les totaux d'une facture adressée à un particulier, qui ne part sur aucune plateforme : le total toutes
	 * taxes comprises d'une saisie toutes taxes comprises reste celui des ventes, que le client a souvent déjà
	 * réglées.
	 */
	private static function getTotalsBySales(\Collection $cSale, string $taxes): array {

		$vatByRate = [];
		$rates = [];

		$priceExcludingVat = 0.0;
		$priceIncludingVat = 0.0;

		foreach($cSale as $eSale) {

			if($eSale['vatByRate']) {

				foreach($eSale['vatByRate'] as ['vatRate' => $vatRate, 'amount' => $amount]) {

					if(array_key_exists((string)$vatRate, $rates) === FALSE) {
						$rates[(string)$vatRate] = count($vatByRate);
					}

					$key = $rates[(string)$vatRate];

					$vatByRate[$key] ??= [
						'vatRate' => $vatRate,
						'amount' => 0.0
					];

					$vatByRate[$key]['amount'] += $amount;

				}

			}

			$priceExcludingVat += $eSale['priceExcludingVat'];
			$priceIncludingVat += $eSale['priceIncludingVat'];

		}

		$totalVat = 0.0;

		array_walk($vatByRate, function(&$entry) use($taxes, &$totalVat) {

			$entry['amount'] = round($entry['amount'], 2);

			$entry['vat'] = match($taxes) {
				Invoice::INCLUDING => \util\AmountUi::vatFromIncluding($entry['amount'], $entry['vatRate']),
				Invoice::EXCLUDING => \util\AmountUi::vatFromExcluding($entry['amount'], $entry['vatRate']),
			};

			$totalVat += $entry['vat'];

		});

		$totalVat = round($totalVat, 2);

		return [
			'vatByRate' => $vatByRate,
			'vat' => $totalVat,
			'priceExcludingVat' => match($taxes) {
				Invoice::INCLUDING => $priceIncludingVat - $totalVat,
				Invoice::EXCLUDING => $priceExcludingVat,
			},
			'priceIncludingVat' => match($taxes) {
				Invoice::INCLUDING => $priceIncludingVat,
				Invoice::EXCLUDING => $priceExcludingVat + $totalVat,
			},
		];

	}

	protected static function fillVatMentions(Invoice $e, \Collection $cSale): void {

		$cSaleOrigin = VatRegimeLib::getOrigins($cSale);
		$isVatLiable = VatRegimeLib::isLiable($cSale, $e, $cSaleOrigin);

		// Une structure en franchise a aussi des ventes enregistrées avec TVA, sans aucun montant de TVA : leur facture suit les
		// règles d'une facture sans TVA, et n'a aucune mention d'exigibilité
		if(
			$e['hasVat'] === FALSE or
			$isVatLiable === FALSE
		) {

			// Une livraison dans l'Union ou une exportation est sans TVA chez un redevable, qui n'est pas en franchise
			$e['mentionArticle293'] = ($isVatLiable === FALSE and self::isArticle293($e, $cSale, $cSaleOrigin));

			if($e['mentionArticle293'] === FALSE) {

				$cItem = new \Collection();

				foreach($cSale as $eSale) {
					$cItem->mergeCollection($eSale['cItem']);
				}

				// Dans l'Union, le client doit la taxe d'un service, tandis qu'une livraison de biens est exonérée (CGI, art. 262 ter, I) :
				// la facture nomme l'une ou l'autre (article 242 nonies A de l'annexe II au CGI, I, 12° et 13°)
				$e['mentionAutoliquidation'] = $cItem->contains(fn($eItem) => $eItem['vatCode'] === Item::AE);
				$e['mentionArticle262Ter'] = $cItem->contains(fn($eItem) => $eItem['vatCode'] === Item::K);

				$e['mentionArticle262'] = $cItem->contains(fn($eItem) => (
					$eItem['vatCode'] === Item::G and
					in_array($eItem['nature'], [Item::GOOD, Item::SILENT])
				));

				$e['mentionArticle259'] = $cItem->contains(fn($eItem) => (
					$eItem['vatCode'] === Item::G and
					in_array($eItem['nature'], [Item::SERVICE])
				));

			}

			$e['mentionDebitsOption'] = FALSE;

		} else {
			$e['mentionCashChargeability'] = self::isCashChargeable($e, $cSale);
			$e['mentionDebitsOption'] = self::isDebitsOption($e, $cSale);
		}

	}

	/**
	 * La mention de la franchise sur une facture dont aucune vente n'est d'un redevable (`VatRegimeLib::isLiable()`), selon le
	 * réglage lu le jour où elle est créée. Un avoir a celle des factures qu'il corrige, même décochée depuis. Il ne reprend pas
	 * leur omission : il « est assimilé à une facture »
	 * (CGI, art. 289, I, 5 ; repris au 1er janvier 2027 par CIBS, art. L216-25), que la franchise oblige à la mention
	 * (art. 293 E, II). Quand une de ses ventes est enregistrée avec TVA, l'historique du réglage doit dire la franchise à sa
	 * date : sans lui, l'omission ne se distingue pas du 0 % d'un redevable.
	 *
	 * Une vente enregistrée en franchise et livrée après l'entrée dans la TVA n'est plus en franchise : sa facture n'a pas la
	 * mention, même si son acompte l'avait.
	 *
	 * @param \Collection $cSaleOrigin les ventes que corrigent ses avoirs (`VatRegimeLib::getOrigins()`)
	 */
	protected static function isArticle293(Invoice $e, \Collection $cSale, \Collection $cSaleOrigin): bool {

		$cSaleInvoiced = $cSaleOrigin->find(fn(Sale $eSaleOrigin) => $eSaleOrigin['invoice']->notEmpty());

		$isCorrection = (
			$cSale->sum('priceExcludingVat') < 0.0 and
			$cSaleInvoiced->notEmpty()
		);

		if(
			$isCorrection and
			$cSaleInvoiced->contains(fn(Sale $eSaleOrigin) => $eSaleOrigin['invoice']['mentionArticle293'])
		) {
			return TRUE;
		}

		return (
			$e['structure']->conf(Configuration::class)['invoiceVatArticle293'] and
			VatRegimeLib::isLiableByDate($cSale, $e, $cSaleOrigin, hasVatDefault: $isCorrection ? TRUE : NULL) === FALSE
		);

	}

	protected static function isCashChargeable(Invoice $e, \Collection $cSale): bool {

		// Les exercices et les comptes se lisent dans la base de la structure, que seule la structure connectée ouvre, et Structure::getConnected() lève une exception sans elle ; sans comptabilité, aucun exercice ne dit le régime
		if(
			\structure\Structure::isConnected($e['structure']) === FALSE or
			$e['structure']->hasAccounting() === FALSE
		) {
			return FALSE;
		}

		$eStructure = \structure\Structure::getConnected();

		if(
			\account\Account::isAncillaryWritable() === FALSE or
			$eStructure->conf(\account\Configuration::class)['ancillaryTaxOfficeInformedAt'] === NULL
		) {
			return FALSE;
		}

		// Le régime et les catégories des comptes se lisent sur le même exercice, celui dont la facture suit le
		// régime de TVA (`getFinancialYearForVat()`)
		$eFinancialYear = self::getFinancialYearForVat($e['date'], \financialYear\FinancialYearLib::getAll());

		if(
			$eFinancialYear->empty() or
			$eFinancialYear->getVatSystemOrProposed($eFinancialYear['vatFrequency']) !== \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE
		) {
			return FALSE;
		}

		$classesByCategory = \account\AccountLib::getClassesByIncomeCategory($eFinancialYear);

		$classes = array_merge(
			$classesByCategory[\account\Account::COMMERCIAL_SALES] ?? [],
			$classesByCategory[\account\Account::COMMERCIAL_FURNISHED] ?? [],
			$classesByCategory[\account\Account::COMMERCIAL_FURNISHED_CLASSIFIED] ?? [],
			$classesByCategory[\account\Account::COMMERCIAL_SERVICES] ?? [],
		);

		if($classes === []) {
			return FALSE;
		}

		// Un article d'abonnement se juge sur le compte de chacun de ses produits (`Item::getAccountShares()`) : la facture
		// vend chacun d'eux (BOI-TVA-SECT-80-10-20-30, § 310)
		foreach($cSale as $eSale) {

			if($eSale['cItem']->contains(fn($eItem) => (
				$eItem['nature'] === Item::GOOD and
				array_any($eItem->getAccountShares(1.0), fn(array $share) => in_array($share[0], $classes, TRUE))
			))) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Ce que `isDebitsOptionMentioned()` lit hors de la facture : l'option déclarée par la structure, le
	 * régime de TVA à la date de la facture (`getVatSystemAt()`) et la présence d'un service parmi ses lignes.
	 */
	protected static function isDebitsOption(Invoice $e, \Collection $cSale): bool {

		// Le régime se lit dans la base de la structure, que seule la structure connectée ouvre : sans elle, ou sans
		// comptabilité, il n'est pas connu
		if(
			\structure\Structure::isConnected($e['structure']) and
			$e['structure']->hasAccounting()
		) {
			$vatSystem = self::getVatSystemAt($e['date'], \financialYear\FinancialYearLib::getAll());
		} else {
			$vatSystem = NULL;
		}

		$hasService = $cSale->contains(fn($eSale) => $eSale['cItem']->contains(fn($eItem) => $eItem['nature'] === Item::SERVICE));

		return self::isDebitsOptionMentioned($e['structure']->conf()['vatDebitsOption'], $vatSystem, $hasService);

	}

	/**
	 * Le régime de TVA à une date : celui de l'exercice que rend `getFinancialYearForVat()`, ou celui que son
	 * régime fiscal propose tant qu'il ne l'a pas déclaré (`FinancialYear::getVatSystemOrProposed()`).
	 *
	 * NULL quand aucun exercice ne commence avant la date, et quand le régime fiscal de l'exercice retenu ne
	 * propose pas de régime de TVA.
	 */
	public static function getVatSystemAt(string $date, \Collection $cFinancialYear): ?string {

		$eFinancialYear = self::getFinancialYearForVat($date, $cFinancialYear);

		if($eFinancialYear->empty()) {
			return NULL;
		}

		return $eFinancialYear->getVatSystemOrProposed($eFinancialYear['vatFrequency']);

	}

	/**
	 * L'exercice dont une facture suit le régime de TVA : le dernier qui commence le jour de sa date ou avant,
	 * qu'il la couvre ou non. Une facture se crée souvent avant l'exercice qui la portera, et elle se tient alors
	 * au régime du dernier exercice connu, qui reste le sien tant que la structure n'en a pas déclaré d'autre
	 * (décidé le 2026-11-05). `FinancialYearLib::getFinancialYearForDateOrLast()` ne convient pas : une date
	 * tombée entre deux exercices y prend le dernier exercice plutôt que celui qui la précède, et une date
	 * antérieure au premier exercice y prend un régime que la structure n'avait pas encore.
	 *
	 * Vide quand aucun exercice ne commence avant la date.
	 */
	public static function getFinancialYearForVat(string $date, \Collection $cFinancialYear): \financialYear\FinancialYear {

		$eFinancialYearLast = new \financialYear\FinancialYear();

		foreach($cFinancialYear as $eFinancialYear) {

			if(
				$eFinancialYear['startDate'] <= $date and
				($eFinancialYearLast->empty() or $eFinancialYear['startDate'] > $eFinancialYearLast['startDate'])
			) {
				$eFinancialYearLast = $eFinancialYear;
			}

		}

		return $eFinancialYearLast;

	}

	/**
	 * La mention « Option pour le paiement de la TVA d'après les débits » et le code BT-8 de la facture
	 * électronique (3 en UBL, 5 en CII), que le PDF, l'UBL et le Factur-X lisent sur la facture. Le code
	 * se pose une fois par document : il ne distingue pas les lignes d'une même facture.
	 *
	 * Avec l'option, il vaut pour toute facture du régime général, biens seuls compris (règle G1.43 de
	 * l'annexe 7 des spécifications externes DGFiP, « l'option [...] l'emporte sur l'ensemble des
	 * factures émises »). Au régime simplifié agricole, la TVA des ventes est exigible à l'encaissement
	 * (CGI 298 bis, I, 2°), et l'option n'y a de prise que sur les prestations de services, que le 4° du
	 * même article laisse au droit commun (CGI 269, 2, c) : le code ne s'y pose que si un service figure.
	 *
	 * Le service l'emporte sur la mention des encaissements (décidé le 2026-11-05) : sur une facture qui
	 * porte des biens exigibles à l'encaissement et un service, chaque mention vaut pour sa part, et celle
	 * de l'option est due par le prestataire qui a opté (article 242 nonies A de l'annexe II au CGI,
	 * 11° bis), sans exception pour une facture mixte. La mention des encaissements n'a donc pas à entrer
	 * dans la décision : elle n'existe qu'au régime simplifié agricole, où la présence d'un service décide
	 * déjà.
	 *
	 * Un régime inconnu se lit comme le régime général : facture créée sans la structure connectée, structure
	 * sans comptabilité, date antérieure à tout exercice, ou exercice dont ni le régime de TVA ni le régime
	 * fiscal ne le disent (`getVatSystemAt()`).
	 */
	public static function isDebitsOptionMentioned(bool $vatDebitsOption, ?string $vatSystem, bool $hasService): bool {

		if($vatDebitsOption === FALSE) {
			return FALSE;
		}

		if($vatSystem === \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE) {
			return $hasService;
		}

		return TRUE;

	}

	public static function updateEmailed(Invoice $e): bool {

		Invoice::model()->beginTransaction();

		try {

			// `emailedAt` vide dans la condition : deux envois partis ensemble ont jugé `acceptSendEmail()` sur la même
			// lecture, et seul le premier change la ligne
			if(
				Invoice::model()
					->whereStatus(Invoice::GENERATED)
					->whereEmailedAt(NULL)
					->update($e, [
						'emailedAt' => new \Sql('NOW()')
					]) === 0
			) {

				Invoice::model()->commit();
				return FALSE;

			}

			self::close($e);

		}
		catch(\Throwable $exception) {

			// Un appelant qui attrape l'exception et continue écrirait la suite dans la transaction restée ouverte
			Invoice::model()->rollBack();
			throw $exception;

		}

		Invoice::model()->commit();

		return TRUE;

	}

	/**
	 * La date et l'échéance ne sont pas reprises : le formulaire les recalcule selon la règle de la structure,
	 * qui a donné celles de la facture annulée. Les conditions de paiement reprises restent celles du vendeur, sur un
	 * avoir aussi, ce que le formulaire lit dans `eInvoiceCanceled`.
	 */
	public static function prepareFromCanceled(Invoice $e, Invoice $eInvoiceCanceled): void {

		$e['paymentCondition'] = $eInvoiceCanceled['paymentCondition'];
		$e['header'] = $eInvoiceCanceled['header'];
		$e['footer'] = $eInvoiceCanceled['footer'];
		$e['eInvoiceCanceled'] = $eInvoiceCanceled;

	}

	/**
	 * L'annulation d'une facture que la plateforme a refusée (`Invoice::acceptCancelRefused()`) vaut aussi pour une
	 * facture close, que la plateforme refuse comme une autre : seule l'importation en comptabilité, que l'état relu sous
	 * verrou peut avoir changée depuis la garde de la page, ferme l'annulation.
	 */
	public static function cancelRefused(Invoice $e): void {

		self::updateStatus($e, Invoice::CANCELED, fn(Invoice $e): bool => $e['accountingHash'] === NULL);

	}

	/** `$failLocked` nomme le refus d'une facture changée entre-temps, dont le message dit le geste de son lecteur. */
	public static function updateStatus(Invoice $e, string $newStatus, ?\Closure $acceptLocked = NULL, string $failLocked = 'status.locked'): void {

		self::updateStatusCollection(new \Collection([$e['id'] => $e]), $newStatus, $acceptLocked, $failLocked);

	}

	/**
	 * Une facture en attente au TPE ne s'annule pas, et elle fait refuser tout le lot : les autres factures restent
	 * telles que l'écran les montre, et le vendeur renvoie le même lot sans celle que le refus nomme.
	 *
	 * `$acceptLocked` est la part de la garde de la page qui se rejoue sur la facture relue sous verrou, quand elle
	 * diffère de celle du statut demandé (`acceptStatusLocked()`) : l'annulation d'une facture refusée par la plateforme
	 * vaut aussi pour une facture close.
	 */
	public static function updateStatusCollection(\Collection $c, string $newStatus, ?\Closure $acceptLocked = NULL, string $failLocked = 'status.locked'): void {

		$acceptLocked ??= fn(Invoice $e): bool => self::acceptStatusLocked($e, $newStatus);

		Invoice::model()->beginTransaction();

			// Le statut, la clôture et l'import en comptabilité se relisent sous verrou : la page a jugé son `accept*` sur
			// une lecture qu'une autre requête a pu changer depuis, par le même geste ou par un import. Une facture déjà au
			// statut demandé passe, et la boucle d'écriture la laisse telle quelle, sans rejouer les effets de son annulation
			$locked = TRUE;

			foreach($c as $e) {

				if(
					Invoice::model()->reloadForUpdate($e, ['status', 'closed', 'accountingHash']) === FALSE or
					($e['status'] !== $newStatus and $acceptLocked($e) === FALSE)
				) {
					$locked = FALSE;
				}

			}

			if($locked === FALSE) {
				Invoice::model()->commit();
				Invoice::fail($failLocked);
				return;
			}

			$refused = FALSE;

			if($newStatus === Invoice::CANCELED) {
				foreach($c as $e) {
					// Le trop-perçu versé en cagnotte se reprend avec l'annulation, ou la refuse
					if(
						\payment\TerminalLib::checkNotSentByElement($e) === FALSE or
						\payment\OverpaidLib::checkCancel($e) === FALSE or
						self::checkNotCredited($e) === FALSE or
						\preaccounting\FecTakeoverLib::checkCancel($e) === FALSE
					) {
						$refused = TRUE;
					}
				}
			}

			if($refused === FALSE) {

				foreach($c as $e) {

					if($e['status'] === $newStatus) {
						continue;
					}

					if($newStatus === Invoice::CANCELED) {
						\payment\OverpaidLib::cancel($e);
					}

					$e['oldStatus'] = $e['status'];
					$e['status'] = $newStatus;

					self::update($e, ['status']);

				}

			}

		Invoice::model()->commit();

	}

	/**
	 * La part des gardes de la page que l'état relu sous verrou peut avoir changée. Une facture confirmée ne l'est que
	 * depuis le brouillon (`Invoice::acceptStatusConfirmed()`), une facture close ou importée en comptabilité ne s'annule
	 * plus (`acceptStatusCanceled()`), et le passage à GENERATED, qu'écrit la génération, n'a pas de garde de page.
	 */
	private static function acceptStatusLocked(Invoice $e, string $newStatus): bool {

		return match($newStatus) {
			Invoice::CONFIRMED => ($e['status'] === Invoice::DRAFT),
			Invoice::CANCELED => ($e['closed'] === FALSE and $e['accountingHash'] === NULL),
			Invoice::GENERATED => TRUE
		};

	}

	/**
	 * Pose sur cette facture le lien vers le groupe d'écritures qui vient de l'importer à l'engagement,
	 * la pièce de la facture à sa date ; ses règlements gardent leur propre empreinte.
	 *
	 * Le retour en arrière ne passe pas par ici : c'est OperationLib::replaceAccountingHash() qui
	 * dénoue les sept tables d'un même geste quand le groupe disparaît. N'emprunte pas update(), qui
	 * arbitre le statut et la génération, deux règles qu'un marqueur de suivi ne met pas en jeu.
	 */
	public static function updateAccountingHash(Invoice $e, string $hash): void {

		$e['accountingHash'] = $hash;

		Invoice::model()
			->select(['accountingHash'])
			->update($e);

		HistoryLib::createByElement($e, 'invoice-accounted');

	}

	public static function update(Invoice $e, array $properties): void {

		Invoice::model()->beginTransaction();

			if(in_array('status', $properties)) {

				$e->expects(['oldStatus']);

				if($e['status'] !== $e['oldStatus']) {

					if($e['status'] === Invoice::CONFIRMED) {
						$e['generation'] = Invoice::WAITING;
						$properties[] = 'generation';

						// L'acompte d'un abonnement nait aussi en proforma : son premier essai se compte depuis sa validation, sans quoi il
						// se lirait comme une reprise (`Invoice::isGenerationFailed()`)
						if($e->isPassSubscription()) {
							$e['createdAt'] = Invoice::model()->now();
							$properties[] = 'createdAt';
						}
					}

				} else {
					array_delete($properties, 'status');
				}

			}

			parent::update($e, $properties);

			if(in_array('status', $properties)) {

				switch($e['status']) {

					case Invoice::CANCELED :

						self::dissociateThirdParty($e);

						\payment\LinkLib::deleteByElement($e);

						self::notify('invoiceCanceled', $e);

						HistoryLib::createByElement($e, 'invoice-canceled');

						break;

				}

				if($e['profile'] === Invoice::DEPOSIT) {
					SaleLib::recalculateDeposit($e['depositSale']);
				}

			}

		Invoice::model()->commit();

	}

	public static function dissociateThirdParty(Invoice $e): void {

		switch($e['profile']) {

			case Invoice::FINAL :
				SaleLib::dissociateInvoice($e);
				\payment\PaymentTransactionLib::dissociateFinalInvoice($e);
				break;

			case Invoice::DEPOSIT :
				\payment\PaymentTransactionLib::dissociateDepositInvoice($e);
				break;

		}

	}

	public static function close(Invoice $eInvoice): void {

		$eInvoice->expects(['closed']);

		if($eInvoice['closed']) {
			return;
		}

		$eInvoice['closed'] = TRUE;
		$eInvoice['closedAt'] = Invoice::model()->now();
		$eInvoice['closedBy'] = \user\ConnectionLib::getOnline();

		Invoice::model()
			->select(['closed', 'closedAt', 'closedBy'])
			->whereClosed(FALSE)
			->update($eInvoice);

	}

	public static function regenerate(Invoice $e): void {

		$affected = Invoice::model()
			->whereGeneration('IN', [Invoice::FAIL, Invoice::SUCCESS])
			->update($e, [
				'generation' => Invoice::NOW
			]);

		if($affected) {
			self::generate($e);
		}

	}

	public static function generateWaiting() {

		// Seule la liste se lit sur tout le parc, et chaque facture se relit puis se génère sous sa structure
		// (`runInStructure()`). La structure s'ouvre migrée, la génération lisant sa base de structure
		// (`updateElectronicAddresses()`)
		$cInvoiceWaiting = Invoice::model()
			->select(['id', 'structure' => ['id', 'version']])
			->whereGeneration(Invoice::WAITING)
			->getCollection();

		// Une facture qui échoue ne prive pas les suivantes de leur tour, ni une structure dont la base attend une
		// migration jouée ailleurs (`MigrateLib::live()`, appelée à l'ouverture)
		foreach($cInvoiceWaiting as $eInvoiceWaiting) {

			try {

				\structure\StructureLib::runInStructure($eInvoiceWaiting['structure'], migrate: TRUE, closure: fn() => self::generateWaitingOne($eInvoiceWaiting));

			}
			catch(\Throwable $exception) {

				// Une transaction laissée ouverte par l'échec engloberait les factures suivantes
				Invoice::model()->rollBack();

				trigger_error('Invoice #'.$eInvoiceWaiting['id'].' not generated: '.$exception->getMessage(), E_USER_WARNING);

			}

		}

	}

	/**
	 * Le tour d'une facture en attente, sous sa structure. L'avoir d'un abonnement dont la facture n'a pas encore son
	 * numéro reste en attente, et la passe suivante le reprend (`isWaitingCorrected()`).
	 */
	public static function generateWaitingOne(Invoice $eInvoiceWaiting): void {

		$eInvoice = Invoice::model()
			->select(Invoice::getSelection())
			->whereGeneration(Invoice::WAITING)
			->whereId($eInvoiceWaiting['id'])
			->get();

		if(
			$eInvoice->empty() or
			self::isWaitingCorrected($eInvoice)
		) {
			return;
		}

		$eInvoice['cSale'] = SaleLib::getByIds($eInvoice['sales']);

		self::generate($eInvoice);

	}

	public static function generateFail() {

		// Si la génération dure depuis plus d'une heure c'est que ça a planté. Une facture générée que « Modifier la facture »
		// régénère (`regenerate()`) passe aussi par PROCESSING, et sans reprise elle ne se régénérerait plus jamais
		$cInvoice = Invoice::model()
			->select(['id', 'structure'])
			->whereStatus('IN', [Invoice::CONFIRMED, Invoice::GENERATED])
			->whereGeneration(Invoice::PROCESSING)
			->whereGenerationAt('<', new \Sql('NOW() - INTERVAL 1 HOUR'))
			->getCollection();

		foreach($cInvoice as $eInvoice) {

			\structure\StructureLib::runInStructurePass($eInvoice['structure'], 'InvoiceLib::generateFail #'.$eInvoice['id'], migrate: FALSE, closure: function() use($eInvoice) {

				$eInvoice = Invoice::model()
					->select(Invoice::getSelection())
					->whereStatus('IN', [Invoice::CONFIRMED, Invoice::GENERATED])
					->whereGeneration(Invoice::PROCESSING)
					->whereId($eInvoice['id'])
					->get();

				if($eInvoice->empty()) {
					return;
				}

				// Une facture générée garde son statut et son PDF d'avant : seule sa régénération a échoué, et FAIL la rouvre
				// à `regenerate()`
				if($eInvoice['status'] === Invoice::GENERATED) {

					Invoice::model()
						->whereStatus(Invoice::GENERATED)
						->whereGeneration(Invoice::PROCESSING)
						->update($eInvoice, [
							'generation' => Invoice::FAIL
						]);

					return;

				}

				self::failGeneration($eInvoice);

				// Remise en attente, elle ne dit son échec qu'au producteur (`Invoice::isGenerationFailed()`), et l'avoir qui la
				// corrige attend qu'elle ait un numéro. Une génération n'arrive ici qu'après une heure : le message ne se répète pas
				// plus vite
				if($eInvoice->isPassSubscription()) {
					trigger_error('Invoice #'.$eInvoice['id'].' of a subscription still processing after one hour, back to waiting', E_USER_WARNING);
				}

			});

		}

	}

	/**
	 * Une facture d'abonnement repart en attente, et la passe la génère de nouveau : au brouillon, la facture finale
	 * effacerait l'acompte que son règlement porte (`handleDepositsBeforeCreate()`). Les autres reviennent au brouillon,
	 * d'où « Valider » les remet en génération.
	 */
	public static function failGeneration(Invoice $e): void {

		if($e->isPassSubscription()) {

			Invoice::model()->update($e, [
				'generation' => Invoice::WAITING
			]);

		} else {

			Invoice::model()->update($e, [
				'generation' => Invoice::FAIL,
				'status' => Invoice::DRAFT
			]);

		}

	}

	public static function generate(Invoice $e): void {

		$e->expects([
			'cSale'
		]);

		$e->merge([
			'createdAt' => Invoice::model()->now(),
			'emailedAt' => NULL
		]);

		if(Invoice::model()
			->whereGeneration('IN', [Invoice::NOW, Invoice::WAITING])
			->update($e, [
				'generation' => Invoice::PROCESSING,
				'generationAt' => \Clock::datetime()
			]) === 0) {
			return;
		}

		self::associateDocument($e);
		self::updateElectronicAddresses($e);

		$ePdfContent = \selling\PdfLib::generateDocument(InvoicingLib::buildFacturx($e, self::build($e)));

		Invoice::model()->beginTransaction();

		try {

			$e['customer'] = CustomerLib::getById($e['customer']['id']);
			$e['content'] = $ePdfContent;

			$e['oldStatus'] = $e['status'];
			$e['status'] = Invoice::GENERATED;

			$e['generation'] = Invoice::SUCCESS;

			self::update($e, ['content', 'createdAt', 'emailedAt', 'status', 'generation']);

		}
		catch(\Throwable $exception) {

			// Un appelant qui attrape l'exception et continue écrirait la suite dans la transaction restée ouverte
			Invoice::model()->rollBack();
			throw $exception;

		}

		Invoice::model()->commit();

	}

	/**
	 * Les adresses se figent sur la facture à sa génération : le PDF, son XML Factur-X et l'envoi à la
	 * plateforme lisent ensuite les mêmes valeurs, sans rouvrir la base de la structure, où vivent
	 * l'adresse PDP par défaut et le tiers, ni rappeler l'annuaire.
	 */
	public static function updateElectronicAddresses(Invoice $e): void {

		$e->expects(['structure' => ['version']]);

		if($e['structure']->conf(\structure\Feature::class)['hasPdp'] === FALSE) {
			return;
		}

		\structure\StructureLib::connectDatabase($e['structure']);

		$eInvoice = self::getById($e['id'], [
			'id', 'structure', 'customerElectronicAddress', 'structureElectronicAddress',
			'customer' => ['siret', 'electronicAddress', 'thirdParty' => \thirdParty\ThirdPartyElement::getSelection()]
		]);

		$properties = [];

		if($eInvoice['customerElectronicAddress'] === NULL) {
			$eInvoice['customerElectronicAddress'] = $eInvoice->getCustomerElectronicAddress();
			$properties[] = 'customerElectronicAddress';
		}

		if($eInvoice['structureElectronicAddress'] === NULL) {
			$eInvoice['structureElectronicAddress'] = $eInvoice->getStructureElectronicAddress() ?: NULL;
			$properties[] = 'structureElectronicAddress';
		}

		if($properties) {
			Invoice::model()
				->select($properties)
				->update($eInvoice);
		}

	}

	public static function build(Invoice $e): string {

		return PdfLib::build('/selling/pdf:getInvoice?id='.$e['id']);

	}

	/**
	 * Les PDF de factures déjà générées, réunis dans un fichier .zip dont le chemin est rendu. Les PDF y sont copiés depuis
	 * le stockage sans passer par la mémoire, chacun sous le nom que `$names` donne à sa facture par son id. Rend NULL sur
	 * un refus, posé par `Invoice::fail()`.
	 */
	public static function buildZip(\Collection $cInvoice, array $names): ?string {

		if($cInvoice->count() > SellingSetting::INVOICE_DOWNLOAD) {
			Invoice::fail('invoices.download');
			return NULL;
		}

		$cPdfContent = PdfContent::model()
			->select(['id', 'hash'])
			->whereId('IN', $cInvoice->getColumnCollection('content')->getIds())
			->getCollection(index: 'id');

		$files = [];

		foreach($cInvoice as $eInvoice) {

			$hash = $cPdfContent[$eInvoice['content']['id']]['hash'];
			$path = ($hash === NULL) ? NULL : \storage\DriverLib::directory().'/'.new \media\PdfContentUi()->getBasenameByHash($hash);

			if($path === NULL or is_file($path) === FALSE) {
				Invoice::fail('pdfMissing', [$eInvoice]);
				return NULL;
			}

			// Le nom vient du client, que la structure saisit : un séparateur y ferait un dossier, un `..` en sortirait à
			// l'extraction, un octet nul arrête PharData, et l'extracteur de Windows refuse `:*?"<>|`. Deux factures d'un
			// même nom ne s'écrasent pas.
			$name = preg_replace('/[\/\\\\:*?"<>|\x00-\x1F\x7F]/', '-', $names[$eInvoice['id']]);

			if(isset($files[$name])) {
				$name = substr($name, 0, -4).'-'.$eInvoice['id'].'.pdf';
			}

			$files[$name] = $path;

		}

		// PharData n'écrit qu'un nom en .zip : même réservation et même effacement que `ArchiveLib::buildZip()`
		$base = tempnam(sys_get_temp_dir(), 'selling-invoice');
		$file = $base.'.zip';

		register_shutdown_function(function() use($base, $file) {

			foreach([$base, $file] as $path) {
				if(is_file($path)) {
					unlink($path);
				}
			}

		});

		$umask = umask(0077);

		try {

			$archive = new \PharData($file);
			$archive->startBuffering();

			foreach($files as $name => $path) {
				$archive->addFile($path, $name);
			}

			$archive->stopBuffering();

			unset($archive);

		} finally {
			umask($umask);
		}

		return $file;

	}

	public static function associateInvoicing(\invoicing\Invoicing $eInvoicing): void {

		$eInvoicing->expects(['invoice']);

		$eInvoice = $eInvoicing['invoice'];

		if($eInvoice->empty()) {
			return;
		}

		Invoice::model()->update($eInvoice, [
			'invoicing' => $eInvoicing
		]);

		self::close($eInvoice);

	}

	public static function associateDocument(Invoice $eInvoice): void {

		Invoice::model()->beginTransaction();

		try {

			Invoice::model()
				->select('document')
				->get($eInvoice);

			if($eInvoice['document'] === NULL) {

				$eInvoice['document'] = ConfigurationLib::getNextDocumentInvoices($eInvoice['structure']);
				$eInvoice['number'] = $eInvoice->calculateNumber($eInvoice['structure']);

				Invoice::model()
					->select('document', 'number')
					->update($eInvoice);

			}

		}
		catch(\Throwable $exception) {

			// Un appelant qui attrape l'exception et continue écrirait la suite dans la transaction restée ouverte
			Invoice::model()->rollBack();
			throw $exception;

		}

		Invoice::model()->commit();

	}

	public static function buildCollectionForInvoice(\structure\Structure $eStructure, Invoice $eInvoiceBase, array $sales): \Collection {

		$cInvoice = new \Collection();

		if($sales === []) {
			Invoice::fail('emptySales');
			return $cInvoice;
		}

		$structureElectronicAddress = NULL;

		if(
			Invoice::isElectronicAddressMandatory() and
			$eStructure->isFrance()
		) {

			if($eStructure->conf(\structure\Feature::class)['hasPdp']) {
				\structure\StructureLib::connectDatabase($eStructure);
			}

			$structureElectronicAddress = new Invoice(['structureElectronicAddress' => NULL, 'structure' => $eStructure])->getStructureElectronicAddress();

		}

		foreach($sales as $list) {

			$ids = explode(',', $list);

			// Get customer based on the first ID
			// Une vente d'une autre structure se refuse comme introuvable, comme une vente sans client
			$eCustomer = Sale::model()
				->select([
					'customer' => CustomerElement::getSelection()
				])
				->whereId(first($ids))
				->whereStructure($eStructure)
				->getValue('customer', new Customer())
				->validate('acceptInvoice');

			$eCustomer->validateInvoiceErrors();

			$fw = new \FailWatch();

			foreach($eCustomer->getElectronicInvoiceErrors($eStructure) as $error) {
				\Fail::log($error, [$eCustomer]);
			}

			if($structureElectronicAddress === '' and $eCustomer->isElectronicInvoicing($eStructure)) {
				Invoice::fail('structureElectronicAddress.empty');
			}

			$fw->validate();

			$eInvoice = (clone $eInvoiceBase);
			$eInvoice['customer'] = $eCustomer;
			$eInvoice['structure'] = $eStructure;
			$eInvoice['profile'] = Invoice::FINAL;
			$eInvoice['customerElectronicAddress'] = NULL;
			$eInvoice['structureElectronicAddress'] = NULL;

			$l = new \PropertyList();

			$eInvoice->build(['sales'], ['sales' => $ids], $l);

			// L'échéance du formulaire est commune à toutes les factures du mois et vise les factures ordinaires : une facture
			// d'avoir, qui ne demande aucun règlement, part sans échéance, même saisie (décidé le 2026-11-30). L'échéance n'est
			// pas reconstruite avec les ventes : l'étape `dueDate.credit` refuserait l'échéance vide d'une facture ordinaire,
			// que la facturation mensuelle accepte. Les conditions de paiement, communes elles aussi, suivent la même règle
			// (décidé le 2026-12-10)
			if(
				$l->isBuilt('sales') and
				$eInvoice['cSale']->sum('priceExcludingVat') < 0
			) {
				$eInvoice['dueDate'] = NULL;
				$eInvoice['paymentCondition'] = NULL;
			}

			$cInvoice[] = $eInvoice;

		}

		return $cInvoice;

	}

	public static function delete(Invoice $e): void {

		$e->expects(['id']);

		Invoice::model()->beginTransaction();

			// Le statut se relit avec le reste : la page a jugé `acceptDelete()` sur une lecture qu'une confirmation a pu
			// changer depuis, et une facture générée porte un numéro qui ne se libère pas
			if(Invoice::model()->reloadForUpdate($e, ['profile', 'structure', 'content', 'sales', 'status', 'document', 'number'])) {

				if($e->acceptDelete() === FALSE) {
					Invoice::model()->commit();
					if($e['status'] === Invoice::DRAFT and $e['document'] !== NULL) {
						Invoice::fail('deleteNumbered', [$e['number']]);
					} else {
						Invoice::fail('deleteLocked');
					}
					return;
				}

				if($e['content']->notEmpty()) {
					PdfContent::model()->delete($e['content']);
				}

				self::dissociateThirdParty($e);

				if($e['profile'] === Invoice::DEPOSIT) {
					SaleLib::recalculateDeposit($e['depositSale']);
				}

				self::notify('invoiceDeleted', $e);

				Invoice::model()->delete($e);

			}

		Invoice::model()->commit();

	}

	public static function deleteCollection(\Collection $cInvoice): void {

		foreach($cInvoice as $eInvoice) {
			self::delete($eInvoice);
		}

	}

	public static function sendInvoicingCollection(\Collection $cInvoice): void {

		$eStructure = $cInvoice->first()['structure'];

		if(\structure\StructureLib::checkInstalled($eStructure) === FALSE) {
			return;
		}

		// La connexion à la plateforme est celle de la structure ouverte
		\structure\StructureLib::connectDatabase($eStructure);

		if(\invoicing\PlatformLib::isConnected() === FALSE) {
			\Fail::log('invoicing\Event::expiredSend');
			return;
		}

		\invoicing\PlatformLib::checkAddresses();

		// On resynchronise les factures AVANT (au cas où une ait été envoyée depuis la plateforme), en attendant les webhook
		\invoicing\PlatformLib::synchronize($eStructure, TRUE);

		foreach($cInvoice as $eInvoice) {

			// Même règle que doSendInvoicing : sans elle, l'envoi groupé ouvrait Chorus Pro alors que
			// l'envoi unitaire le refuse. Les autres factures du lot partent quand même.
			if(\invoicing\PlatformLib::isPublicBeforeOpening($eInvoice->getCustomerElectronicAddress())) {
				\Fail::log('selling\Invoice::chorusProNotActive');
				continue;
			}

			// La synchronisation a pu apprendre le refus de l'acompte que cet avoir corrige
			if($eInvoice->isDepositRefused()) {
				\Fail::log('selling\Invoice::notSentToPdp');
				continue;
			}

			\invoicing\PlatformLib::send($eInvoice);

		}

		\invoicing\PlatformLib::synchronizeWithoutFail($eStructure);

	}

}
?>

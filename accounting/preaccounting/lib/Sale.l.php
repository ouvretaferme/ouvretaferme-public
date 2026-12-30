<?php
namespace preaccounting;

Class SaleLib {

	const MARKET_PAYMENT_METHOD_FAKE_ID = 0;

	// La date des avoirs qui attendent celle de leur vente, par structure (`getCreditNoteDates()`)
	private static array $creditNoteDatesByStructure = [];

	public static function countForPaymentAccountingCheck(\structure\Structure $eStructure, \Search $search): int {

		return self::filterForAccountingCheck($eStructure, $search)
			->where('m3.id IS NULL')
			->count();

	}

	public static function countForPaymentAccountingCheckByMonth(\structure\Structure $eStructure, \Search $search): \Collection {

		return self::filterForAccountingCheck($eStructure, $search)
			->select(['month' => new \Sql('SUBSTRING(m1.deliveredAt, 1, 7)', 'string'), 'count' => new \Sql('COUNT(*)', 'int')])
			->where('m3.id IS NULL')
			->group(['m1_month'])
			->getCollection(index: ['month']);

	}

	public static function countDeliveredByMonth(\structure\Structure $eStructure, string $from, string $to, ?bool $hasInvoice = NULL): \Collection {

		return \selling\Sale::model()
			->select(['month' => new \Sql('SUBSTRING(deliveredAt, 1, 7)', 'string'), 'count' => new \Sql('COUNT(*)', 'int')])
			->whereStructure($eStructure)
			->whereInvoice(NULL, if: $hasInvoice === FALSE)
			->whereInvoice('!=', NULL, if: $hasInvoice === TRUE)
			->wherePreparationStatus(\selling\Sale::DELIVERED)
			->whereProfile('IN', [\selling\Sale::SALE, \selling\Sale::MARKET])
			->where('deliveredAt BETWEEN '.\selling\Sale::model()->format($from).' AND '.\selling\Sale::model()->format($to))
			->group(new \Sql('SUBSTRING(deliveredAt, 1, 7)'))
			->getCollection(index: ['month']);

	}

	public static function getForAccountingCheck(\structure\Structure $eStructure, \Search $search): \Collection {

		return self::filterForAccountingCheck($eStructure, $search)
			->select(\selling\Sale::getSelection())
			->where('m1.closed = 0')
			->where('m3.id IS NULL')
			->sort(['deliveredAt' => SORT_DESC])
			->getCollection(NULL, NULL, 'id');

	}

	// Renvoie toutes les ventes payées incluses dans un paiement ou dans une facture elle-même incluse dans un paiement
	// Les ventes réglées sur la période, source de tout ce que la précomptabilité contrôle. Un client
	// écarté n'en fait jamais partie : ni ses ventes ni ses articles n'ont à être vérifiés, puisque
	// rien de ce qui le concerne n'ira en comptabilité.
	public static function getPaidSaleIdsForPeriod(\structure\Structure $eStructure, string $from, string $to): array {

		// Ventes issues de ventes payées
		$saleIdsFromInvoice = \payment\Payment::model()
			->join(\selling\Sale::model(), 'm1.invoice = m2.invoice')
			->join(\selling\Customer::model(), 'm2.customer = m3.id AND m3.accountingIgnoredAt IS NOT NULL', 'LEFT')
			->where('m3.id IS NULL')
			->where('m1.invoice IS NOT NULL')
			->where('m1.structure = '.$eStructure['id'])
			->where('m2.profile IN ("'.join('", "', [\selling\Sale::SALE, \selling\Sale::MARKET]).'")')
			->where('m1.paidAt BETWEEN '.\selling\Item::model()->format($from).' AND '.\selling\Item::model()->format($to))
			->where('m1.status = "'.\payment\Payment::PAID.'"')
			->where('m2.id IS NOT NULL')
			->getColumn(new \Sql('m2.id', 'int'));

		// Ventes issues de factures payées
		$saleIdsFromSale = \payment\Payment::model()
			->join(\selling\Sale::model(), 'm1.sale = m2.id')
			->join(\selling\Customer::model(), 'm2.customer = m3.id AND m3.accountingIgnoredAt IS NOT NULL', 'LEFT')
			->where('m3.id IS NULL')
			->where('m1.sale IS NOT NULL')
			->where('m1.status = "'.\payment\Payment::PAID.'"')
			->where('m1.structure = '.$eStructure['id'])
			->where('m2.profile IN ("'.join('", "', [\selling\Sale::SALE, \selling\Sale::MARKET]).'")')
			->where('m1.paidAt BETWEEN '.\selling\Item::model()->format($from).' AND '.\selling\Item::model()->format($to))
			->where('m2.id IS NOT NULL')
			->getColumn(new \Sql('m2.id', 'int'));

		return array_merge($saleIdsFromInvoice, $saleIdsFromSale);

	}

	public static function filterForAccountingCheck(\structure\Structure $eStructure, \Search $search): \selling\SaleModel {

		\selling\Sale::model()
			->join(\selling\Customer::model(), 'm1.customer = m2.id')
			->join(\payment\Payment::model(), 'm1.id = m3.sale', 'LEFT')
			->where('m2.accountingIgnoredAt IS NULL')
			->where('m3.status = '.\payment\Payment::model()->format(\payment\Payment::PAID), if: $search->has('paymentStatus') and $search->get('paymentStatus') === \payment\Payment::PAID) // Mode de règlement OK
			->where('m3.cash IS NULL');

		if($search->get('method') and $search->get('method')->notEmpty()) {

			\selling\Sale::model()
				->where('m3.method', $search->get('method'), if: $search->get('method')->notEmpty() and $search->get('method')['id'] !== self::MARKET_PAYMENT_METHOD_FAKE_ID);

		}

		return \selling\Sale::model()
			->wherePreparationStatus(\selling\Sale::DELIVERED)
			->where('priceExcludingVat != 0.0')
			->where('m1.invoice IS NULL')
			// Une souscription d'abonnement réglée en plusieurs fois entre en comptabilité par ses factures d'acompte, dont
			// les règlements gardent la vente : livrée sans facture finale, elle serait comptée une seconde fois
			->where('(m1.pass IS NULL OR NOT '.new \selling\InvoiceModel()->whereDepositSale(new \Sql('m1.id'))->existsSql().')')
			// Une souscription réglée par la cagnotte n'a jamais de facture : chaque part entre en comptabilité par le
			// règlement de la cagnotte qui la débite (`\pass\PassLib::debitWallet()`), et sa vente, livrée dès la
			// souscription, serait comptée une seconde fois
			->where('(m1.pass IS NULL OR NOT '.self::getPassWalletSql('m1.pass').')')
			->whereProfile('IN', [\selling\Sale::SALE, \selling\Sale::MARKET], if: ($search->has('method') === FALSE or $search->get('method')->empty() or $search->get('method')['id'] !== self::MARKET_PAYMENT_METHOD_FAKE_ID))
			->whereProfile('=', \selling\Sale::MARKET, if: $search->has('method') and $search->get('method')->notEmpty() and $search->get('method')['id'] === self::MARKET_PAYMENT_METHOD_FAKE_ID)
			->where('m1.type = "'.\selling\Sale::PRIVATE.'"')
			->where('m1.customer', $search->get('customer'), if: $search->get('customer') and $search->get('customer')->notEmpty())
			->where('m1.structure = '.$eStructure['id'])
			->where('m1.id', 'IN', $search->get('ids'), if: $search->has('ids'))
			->where('m1.deliveredAt BETWEEN '.\selling\Sale::model()->format($search->get('from')).' AND '.\selling\Sale::model()->format($search->get('to')), if: $search->get('from') and $search->get('to'))
		;

	}

	/** Fabriquée à chaque appel : les modèles délégués ne servent qu'à une requête */
	private static function getAccountingSelect(): array {

		return [
			// La nature comptable et le compte du client : le règlement d'une vente en autoconsommation crédite sa contrepartie
			'id', 'customer' => ['name', 'type', 'destination', 'user', 'document', 'thirdParty', 'accountingNature', 'accountingIgnoredAt', 'accountingAccountNumber'], 'preparationStatus',
			'deliveredAt', 'document', 'structure', 'profile', 'type', 'accountingIgnoredAt', 'createdAt', 'taxes',
			'hasVat', 'priceExcludingVat', 'priceIncludingVat', 'vat', 'vatByRate', 'paymentAmount', 'overpaidAllocation', 'overpaidAllocationAmount',
			'shipping', 'shippingVatRate',
			'paymentStatus', 'closed', 'invoice', 'accountingHash',
			'marketParent' => ['customer' => ['name', 'type', 'destination', 'document']],
			'shopDate' => ['id', 'deliveryDate', 'status', 'orderStartAt', 'orderEndAt'], 'createdBy',
			// Ce que Sale::isPassWallet() lit quand l'écart d'un règlement est jugé (Payment::getAccountingGap())
			'pass' => ['offer' => ['paymentMode']],
			'cPayment' => \payment\Payment::model()
				->select(PaymentLib::getSelectionForDocument())
				->whereStatus(\payment\Payment::PAID)
				->delegateCollection('sale', 'id'),
			'cItem' => \selling\Item::model()
				->select([
					'id', 'price', 'netPriceExcludingVat', 'vatRate', 'structure',
					'accountNumber', 'type', 'deliveredAt',
					'product' => ['id', 'proAccountNumber', 'privateAccountNumber', 'profile', 'variantOf' => ['proAccountNumber', 'privateAccountNumber']]
				])
				->whereIngredientOf(NULL)
				->delegateCollection('sale')
		];

	}

	/**
	 * Une vente sans document n'entre en comptabilité à l'engagement qu'une fois son mois échu (D6) :
	 * jusque-là elle peut encore être facturée, et c'est la facture qui entrerait.
	 */
	public static function getAccrualImportLimit(): string {

		return \Clock::format('Y-m-01');

	}

	/**
	 * Les ventes sans document qu'un import à l'engagement écrit comme pièces de tiers : livrées, sans
	 * facture, d'un client tenu en comptabilité, encore sans empreinte et sans règlement passé en
	 * comptabilité ni porté par le cahier de caisse (FecLib::acceptAccrualDocument(), en SQL), d'un
	 * mois échu.
	 * @param $properties La sélection comptable par défaut ; l'écran des comptes manquants demande la sienne
	 */
	public static function getForAccrualImport(\structure\Structure $eStructure, string $from, string $to, array $properties = []): \Collection {

		if($properties === []) {
			$properties = self::getAccountingSelect();
		}

		return self::filterForAccrualImport($eStructure, $from, $to, imported: FALSE)
			->select($properties)
			->where(self::getAccrualDateSql($eStructure).' < '.\selling\Sale::model()->format(self::getAccrualImportLimit()))
			->sort(['m1.deliveredAt' => SORT_ASC, 'm1.id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Les ventes sans document de l'exercice mois par mois, à écrire comme pièces de tiers ou déjà
	 * écrites, pour la synthèse de l'écran d'import à l'engagement. Sans la borne du mois échu : la
	 * synthèse annonce les ventes du mois en cours pour le mois suivant.
	 */
	public static function countForAccrualImport(\structure\Structure $eStructure, array $dates, bool $imported): \Collection {

		return self::filterForAccrualImport($eStructure, first($dates).'-01', date('Y-m-t', strtotime(last($dates).'-01')), $imported)
			->select(['month' => new \Sql('SUBSTRING('.self::getAccrualDateSql($eStructure).', 1, 7)', 'string'), 'count' => new \Sql('COUNT(*)', 'int')])
			->group(new \Sql('SUBSTRING('.self::getAccrualDateSql($eStructure).', 1, 7)'))
			->getCollection(index: ['month']);

	}

	/**
	 * Une vente est écrite comme pièce de tiers quand elle porte une empreinte qu'aucun de ses règlements ne
	 * porte. Sans empreinte, elle reste à écrire tant qu'aucun de ses règlements n'est passé en comptabilité
	 * ni rapproché au cahier de caisse.
	 */
	private static function filterForAccrualImport(\structure\Structure $eStructure, string $from, string $to, bool $imported): \selling\SaleModel {

		$origins = self::getCreditNoteOrigins($eStructure);

		$mPayment = new \payment\PaymentModel()
			->whereSale(new \Sql('m1.id'));

		if($imported) {
			$mPayment->whereAccountingHash(new \Sql('m1.accountingHash'));
		} else {

			// Un acompte au journal laisse sa vente à importer, dont la pièce le reprend (FecLib::acceptAccrualDocument())
			$advanceHashes = FecLib::getAdvanceHashes(\payment\Payment::model()
				->select(['accountingHash'])
				->whereStructure($eStructure)
				->whereSource(\payment\Payment::SALE)
				->whereAccountingHash('!=', NULL)
				->whereSale('IN', new \selling\SaleModel()
					->select(['id'])
					->whereStructure($eStructure)
					->whereAccountingHash(NULL)
					->where(self::getAccrualPeriodSql($eStructure, $from, $to, $origins, 's1'))
					->getSql())
				->getColumn('accountingHash'));

			$mPayment->or(
				fn() => $this
					->whereAccountingHash('!=', NULL)
					->whereAccountingHash('NOT IN', $advanceHashes, if: $advanceHashes !== []),
				fn() => $this->whereCash('!=', NULL),
			);

		}

		return \selling\Sale::model()
			->join(\selling\Customer::model(), 'm1.customer = m2.id AND (m2.accountingIgnoredAt IS NOT NULL OR m2.accountingNature IS NOT NULL)', 'LEFT')
			->where('m2.id IS NULL')
			->where('m1.structure = '.$eStructure['id'])
			->where('m1.preparationStatus = "'.\selling\Sale::DELIVERED.'"')
			->where('m1.profile = "'.\selling\Sale::SALE.'"')
			->where('m1.type = "'.\selling\Sale::PRIVATE.'"')
			->where('m1.invoice IS NULL')
			->where('m1.paymentStatus IS NULL OR m1.paymentStatus != "'.\selling\Sale::NEVER_PAID.'"')
			->where('m1.accountingIgnoredAt IS NULL')
			->where('m1.accountingHash IS NOT NULL', if: $imported)
			->where('m1.accountingHash IS NULL', if: $imported === FALSE)
			->where('m1.priceExcludingVat != 0.0')
			// La souscription réglée par la cagnotte n'est pas une pièce : ses parts entrent par les débits de la cagnotte
			// (`\preaccounting\FecPaymentLib::isPassWalletShare()`), et sa vente s'écrirait en plus d'eux
			->where('(m1.pass IS NULL OR NOT '.self::getPassWalletSql('m1.pass').')')
			// L'avoir déjà au journal y reste compté, que sa vente y soit ou non
			->where('(m1.accountingHash IS NOT NULL OR '.self::getCreditNoteSql($eStructure, $to, $origins).')')
			->where(self::getAccrualPeriodSql($eStructure, $from, $to, $origins))
			->where('NOT '.$mPayment->existsSql());

	}

	/**
	 * La date de la pièce d'une vente sans facture, en SQL sur la table `$alias` : sa livraison, ou celle que
	 * getCreditNoteDates() donne à un avoir. `FecLib::getDocumentDate()` la rend pour une vente lue.
	 */
	public static function getAccrualDateSql(\structure\Structure $eStructure, string $alias = 'm1'): string {

		$dates = self::getCreditNoteDates($eStructure);

		if($dates === []) {
			return $alias.'.deliveredAt';
		}

		$sql = 'CASE '.$alias.'.id';

		foreach($dates as $saleId => $date) {
			$sql .= ' WHEN '.$saleId.' THEN '.\selling\Sale::model()->format($date);
		}

		return $sql.' ELSE '.$alias.'.deliveredAt END';

	}

	/**
	 * La date de getAccrualDateSql() tombe dans la période, en SQL : la livraison y est bornée à part des avoirs que leur vente
	 * date, sans quoi aucun index ne la lirait.
	 */
	private static function getAccrualPeriodSql(\structure\Structure $eStructure, string $from, string $to, array $origins, string $alias = 'm1'): string {

		$dates = self::getCreditNoteDates($eStructure, $origins);
		$idsPeriod = array_keys(array_filter($dates, fn(string $date) => $date >= $from and $date <= $to));

		$sql = $alias.'.deliveredAt BETWEEN '.\selling\Sale::model()->format($from).' AND '.\selling\Sale::model()->format($to);

		if($dates !== []) {
			$sql .= ' AND '.$alias.'.id NOT IN ('.implode(', ', array_keys($dates)).')';
		}

		if($idsPeriod !== []) {
			$sql .= ' OR '.$alias.'.id IN ('.implode(', ', $idsPeriod).')';
		}

		return '('.$sql.')';

	}

	/**
	 * Les avoirs sans facture que leur vente date : livrés avant elle, ils prennent la date où son produit entre, celle de
	 * sa facture, ou de sa livraison quand elle n'en a pas, ou celle d'un règlement qui l'a apporté plus tôt. À sa propre
	 * date, l'avoir retirerait un produit et une taxe avant que la vente les ait mis en comptabilité (CGI, art. 272, 1).
	 * Déjà en comptabilité, ils ont la date de leur écriture. Les autres gardent leur livraison et n'y sont pas :
	 * - la vente est ignorée : la structure l'a souvent saisie elle-même ;
	 * - la vente est en comptabilité avant lui, par son écriture d'avant la facture ou par un règlement qui a son produit ;
	 * - l'argent est rendu avant le mois de la vente, ou à n'importe quelle date quand elle est annulée ;
	 * - l'avoir est constaté à la clôture d'un exercice en trésorerie que suit l'engagement : il est au bilan d'entrée, et y
	 *   reviendrait.
	 *
	 * @param ?array $origins Les avoirs de getCreditNoteOrigins(), quand l'appelant les a déjà lus
	 * @return array<int, string>
	 */
	public static function getCreditNoteDates(\structure\Structure $eStructure, ?array $origins = NULL): array {

		\structure\ConfigurationLib::addForget(self::class, self::forgetAll(...));

		return self::$creditNoteDatesByStructure[$eStructure['id']] ??= self::readCreditNoteDates($eStructure, $origins ?? self::getCreditNoteOrigins($eStructure));

	}

	/**
	 * Les avoirs sans facture de la structure, et la vente que chacun corrige. Aucun index ne les désigne : c'est la seule
	 * lecture qui parcourt toutes ses ventes, et les suivantes se bornent à ce qu'elle rend.
	 *
	 * @return array<int, int>
	 */
	private static function getCreditNoteOrigins(\structure\Structure $eStructure): array {

		return new \selling\SaleModel()
			->select(['id', 'originId' => new \Sql('m1.duplicateOf', 'int')])
			->where('m1.duplicateOf IS NOT NULL')
			->where('m1.structure = '.$eStructure['id'])
			->where('m1.priceIncludingVat < 0.0')
			->where('m1.invoice IS NULL')
			->getCollection()
			->getColumn('originId', 'id');

	}

	private static function readCreditNoteDates(\structure\Structure $eStructure, array $origins): array {

		if($origins === []) {
			return [];
		}

		$originDate = 'LEAST(COALESCE(m3.date, m2.deliveredAt), COALESCE('.self::getSettledDateSql($eStructure, $origins, 'm2').', m3.date, m2.deliveredAt))';

		$waiting = [
			$originDate.' > m1.deliveredAt',
			'm2.accountingIgnoredAt IS NULL',
			'(m3.id IS NULL OR m2.accountingHash IS NULL)',
			'NOT '.new \payment\PaymentModel()
				->where('p1.sale = m1.id')
				->where('p1.status = "'.\payment\Payment::PAID.'"')
				->where('m2.preparationStatus = "'.\selling\Sale::CANCELED.'" OR p1.paidAt IS NULL OR SUBSTRING(p1.paidAt, 1, 7) < SUBSTRING('.$originDate.', 1, 7)')
				->existsSql('p'),
		];

		$cSale = new \selling\SaleModel()
			->select(['id', 'deliveredAt', 'accountingHash', 'originDate' => new \Sql($originDate, 'string')])
			->join(new \selling\SaleModel(), 'm1.duplicateOf = m2.id', 'LEFT')
			->join(new \selling\InvoiceModel(), 'm2.invoice = m3.id', 'LEFT')
			->where('m1.id', 'IN', array_keys($origins))
			->where('m1.accountingHash IS NOT NULL OR ('.implode(' AND ', $waiting).')')
			->getCollection();

		$cSaleEntered = $cSale->find(fn(\selling\Sale $eSale) => $eSale['accountingHash'] !== NULL);

		$dates = $cSale->find(fn(\selling\Sale $eSale) => $eSale['accountingHash'] === NULL)->getColumn('originDate', 'id');
		$dates = array_diff_key($dates, array_flip(FecLib::getAccruedSaleIds($dates)));

		if($cSaleEntered->empty()) {
			return $dates;
		}

		// Une fois en comptabilité, l'avoir garde la date à laquelle il est entré, quoi qu'il arrive ensuite à sa vente : à une
		// autre, son remboursement ne solderait plus le compte du client et retirerait le produit une seconde fois
		$datesEntered = \journal\OperationLib::getByHashes(array_values($cSaleEntered->getColumn('accountingHash')))->getColumn('date', 'hash');

		foreach($cSaleEntered as $eSale) {

			$date = $datesEntered[$eSale['accountingHash']] ?? $eSale['deliveredAt'];

			if($date > $eSale['deliveredAt']) {
				$dates[$eSale['id']] = $date;
			}

		}

		return $dates;

	}

	public static function forgetAll(): void {
		self::$creditNoteDatesByStructure = [];
	}

	/**
	 * La vente `m1` n'est pas un avoir, ou la vente qu'elle corrige est en comptabilité ou peut y entrer, en SQL. Sinon
	 * l'avoir retirerait un produit, une taxe et une créance que rien n'a mis en comptabilité : il attend.
	 *
	 * L'avoir dont l'argent est rendu n'attend pas : le remboursement, lui, est en banque, et l'attendrait sans issue. Celui
	 * dont la vente est supprimée non plus : elle a pu l'être une fois en comptabilité, où son écriture est restée, et plus
	 * rien ne le dit (`\selling\Sale::acceptDelete()`).
	 *
	 * La vente corrigée y est par son écriture, celle de sa facture, ou celle d'un règlement qui a son produit, au cahier de
	 * caisse compris (`getSettledSql()`). Datée d'avant la tenue de l'exercice qui contient `$date`, sa
	 * créance est dans le bilan d'entrée. Sinon elle passe elle-même le filtre de l'import, facture comprise, à n'importe
	 * quelle date.
	 *
	 * @param ?array $origins Les avoirs de getCreditNoteOrigins(), quand l'appelant les a déjà lus
	 */
	public static function getCreditNoteSql(\structure\Structure $eStructure, string $date, ?array $origins = NULL): string {

		$origins ??= self::getCreditNoteOrigins($eStructure);

		$format = fn(string $value): string => \selling\Sale::model()->format($value);

		$entered = [
			'o1.accountingHash IS NOT NULL',
			'o3.accountingHash IS NOT NULL',
			self::getSettledSql($eStructure, $origins, 'o1'),
			// Une vente ignorée est souvent saisie par la structure elle-même : l'avoir retire ce produit
			'o1.accountingIgnoredAt IS NOT NULL',
			'o2.accountingIgnoredAt IS NOT NULL',
		];

		$invoicingIds = self::getOriginInvoicingsEntered($origins);

		if($invoicingIds !== []) {
			$entered[] = 'o3.invoicing IN ('.implode(', ', $invoicingIds).')';
		}

		$bookkeepingStart = self::getBookkeepingStart($date);

		if($bookkeepingStart !== NULL) {
			$entered[] = 'COALESCE(o3.date, o1.deliveredAt) < '.$format($bookkeepingStart);
		}

		$importable = [
			'o1.preparationStatus = '.$format(\selling\Sale::DELIVERED),
			'o1.profile = '.$format(\selling\Sale::SALE),
			'o1.priceExcludingVat != 0.0',
			'(o1.paymentStatus IS NULL OR o1.paymentStatus != '.$format(\selling\Sale::NEVER_PAID).')',
			'o2.id IS NULL',
			'(o1.pass IS NULL OR NOT '.self::getPassWalletSql('o1.pass').')',
			// Une vente à un professionnel n'entre que par sa facture
			'IF(o3.id IS NULL, o1.type = '.$format(\selling\Sale::PRIVATE).', o3.status NOT IN ('.$format(\selling\Invoice::DRAFT).', '.$format(\selling\Invoice::CANCELED).') AND (o3.paymentStatus IS NULL OR o3.paymentStatus != '.$format(\selling\Invoice::NEVER_PAID).'))',
		];

		$refunded = new \payment\PaymentModel()
			->where('p1.sale = m1.id')
			->where('p1.status = "'.\payment\Payment::PAID.'"')
			->existsSql('p');

		// Sans vente d'origine, ou la vente supprimée
		$originMissing = 'NOT '.new \selling\SaleModel()
			->where('d1.id = m1.duplicateOf')
			->existsSql('d');

		return '(m1.priceIncludingVat >= 0.0 OR '.$refunded.' OR '.$originMissing.' OR '.new \selling\SaleModel()
			->join(new \selling\CustomerModel(), 'o1.customer = o2.id AND (o2.accountingIgnoredAt IS NOT NULL OR o2.accountingNature IS NOT NULL)', 'LEFT')
			->join(new \selling\InvoiceModel(), 'o1.invoice = o3.id', 'LEFT')
			->where('o1.id = m1.duplicateOf')
			->where(implode(' OR ', $entered).' OR ('.implode(' AND ', $importable).')')
			->existsSql('o').')';

	}

	/**
	 * Un règlement de la vente `$alias`, ou de sa facture, a mis son produit en comptabilité, ou le fera par le cahier de
	 * caisse, en SQL.
	 */
	private static function getSettledSql(\structure\Structure $eStructure, array $origins, string $alias): string {

		$settled = self::getSettlementSql($eStructure, $origins);

		$exists = fn(string $condition): string => new \payment\PaymentModel()
			->where($condition)
			->where($settled)
			->existsSql('p');

		// Deux tests plutôt qu'un OU entre deux colonnes, qui ne lirait aucun index
		return '('.$exists('p1.sale = '.$alias.'.id').' OR '.$exists('p1.invoice = '.$alias.'.invoice').')';

	}

	/** La date du premier de ces règlements (getSettledSql()), en SQL, ou NULL quand aucun n'a apporté le produit. */
	private static function getSettledDateSql(\structure\Structure $eStructure, array $origins, string $alias): string {

		$settled = self::getSettlementSql($eStructure, $origins);

		// Un règlement sans date a apporté le produit à une date que rien ne dit : l'avoir garde alors sa livraison
		$date = fn(string $condition): string => 'COALESCE('.new \payment\PaymentModel()
			->select(['first' => new \Sql('MIN(COALESCE(p1.paidAt, "0001-01-01"))', 'string')])
			->where($condition)
			->where($settled)
			->getSql('p').', "9999-12-31")';

		return 'NULLIF(LEAST('.$date('p1.sale = '.$alias.'.id').', '.$date('p1.invoice = '.$alias.'.invoice').'), "9999-12-31")';

	}

	/** Le règlement `p1` a mis le produit de sa vente en comptabilité, ou le fera par le cahier de caisse, en SQL. */
	private static function getSettlementSql(\structure\Structure $eStructure, array $origins): string {

		$hashesCustomer = self::getOriginSettlementsOfCustomer($eStructure, $origins);

		return '(p1.accountingHash IS NOT NULL'.($hashesCustomer === [] ? '' : ' AND p1.accountingHash NOT IN ('.implode(', ', array_map(fn(string $hash): string => \selling\Sale::model()->format($hash), $hashesCustomer)).')').') OR (p1.accountingHash IS NULL AND p1.cash IS NOT NULL)';

	}

	/**
	 * Parmi les règlements en comptabilité des ventes que corrige un avoir sans facture, les empreintes de ceux qui soldent
	 * le compte du client ou sont un acompte au 4191 : leur écriture n'a pas le produit de la vente, à la différence d'un
	 * règlement en trésorerie. Les règlements sont dans la base commune et le journal dans celle de la structure.
	 *
	 * @return list<string>
	 */
	private static function getOriginSettlementsOfCustomer(\structure\Structure $eStructure, array $origins): array {

		if($origins === []) {
			return [];
		}

		$getHashes = fn(\payment\PaymentModel $mPayment): array => $mPayment
			->where('m1.structure = '.$eStructure['id'])
			->where('m1.accountingHash IS NOT NULL')
			->getColumn(new \Sql('m1.accountingHash', 'string'));

		$hashes = array_values(array_unique(array_merge(
			$getHashes(new \payment\PaymentModel()->where('m1.sale', 'IN', $origins)),
			$getHashes(new \payment\PaymentModel()->join(new \selling\SaleModel(), 'm1.invoice = m2.invoice')->where('m2.id', 'IN', $origins)),
		)));

		if($hashes === []) {
			return [];
		}

		$getHashesOfClasses = fn(array $classes): array => \journal\Operation::model()
			->whereHash('IN', $hashes)
			->where(implode(' OR ', array_map(fn(int|string $class) => 'accountLabel LIKE "'.$class.'%"', $classes)))
			->getColumn('hash');

		return array_values(array_diff(
			array_unique($getHashesOfClasses([\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS])),
			$getHashesOfClasses([\account\AccountSetting::PRODUCT_ACCOUNT_CLASS])
		));

	}

	/**
	 * Les factures électroniques en comptabilité des ventes que corrige un avoir sans facture. Elles vivent dans la base
	 * de la structure et les ventes dans la base commune : deux lectures, jamais une jointure.
	 */
	private static function getOriginInvoicingsEntered(array $origins): array {

		if($origins === []) {
			return [];
		}

		$invoicingIds = new \selling\SaleModel()
			->join(new \selling\InvoiceModel(), 'm1.invoice = m2.id')
			->where('m1.id', 'IN', $origins)
			->where('m2.invoicing IS NOT NULL')
			->getColumn(new \Sql('m2.invoicing', 'int'));

		if($invoicingIds === []) {
			return [];
		}

		return \invoicing\Invoicing::model()
			->whereId('IN', $invoicingIds)
			->whereAccountingHash('!=', NULL)
			->getColumn('id');

	}

	/**
	 * Le premier jour depuis lequel les comptes sont tenus comme dans l'exercice qui contient `$date`, sans changement
	 * entre les deux : ce qui était dû la veille est dans le bilan d'entrée. NULL sans exercice à cette date.
	 */
	private static function getBookkeepingStart(string $date): ?string {

		$eFinancialYearDate = \financialYear\FinancialYearLib::getFinancialYearForDate($date, new \Collection());

		if($eFinancialYearDate->empty()) {
			return NULL;
		}

		$start = $eFinancialYearDate['startDate'];

		// Du plus récent au plus ancien
		foreach(\financialYear\FinancialYearLib::getAll() as $eFinancialYear) {

			if($eFinancialYear['startDate'] >= $start) {
				continue;
			}

			if(
				$eFinancialYear['accountingType'] !== $eFinancialYearDate['accountingType'] or
				$eFinancialYear->isCashReceipts() !== $eFinancialYearDate->isCashReceipts()
			) {
				break;
			}

			$start = $eFinancialYear['startDate'];

		}

		return $start;

	}

	/**
	 * La vente de la colonne `$passColumn` est la souscription d'un abonnement réglé par la cagnotte
	 * (`\selling\Sale::isPassWallet()`), en SQL.
	 */
	public static function getPassWalletSql(string $passColumn): string {

		return new \pass\PassModel()
			->join(new \pass\OfferModel(), 's1.offer = s2.id')
			->where('s1.id', new \Sql($passColumn))
			->where('s2.paymentMode = '.\pass\Offer::model()->format(\pass\Offer::WALLET))
			->existsSql();

	}

	/**
	 * @param $paymentsRemaining Règlements des ventes de caisse d'un marché éclaté encore hors cahier, qui
	 * s'exportent un à un (`PaymentMarketLib::getSplit()`)
	 */
	public static function getForAccounting(\structure\Structure $eStructure, \Search $search, array $paymentsRemaining = []): \Collection {

		$search->set('paymentStatus', \payment\Payment::PAID);

		$cSale = self::filterForAccountingCheck($eStructure, $search)
			->select(self::getAccountingSelect())
			->sort(['m1_deliveredAt' => SORT_DESC])
			->getCollection(NULL, NULL, 'id');

		if($paymentsRemaining !== []) {

			// Mêmes filtres que les autres ventes ; le client écarté est celui que Sale::getAccountingCustomer() rend,
			// le propre de la vente de caisse si elle en porte un, celui de son marché sinon
			$cSale->mergeCollection(\selling\Sale::model()
				->select(self::getAccountingSelect())
				->join(new \selling\SaleModel(), 'm1.marketParent = m2.id')
				->join(new \selling\CustomerModel(), 'COALESCE(m1.customer, m2.customer) = m3.id AND m3.accountingIgnoredAt IS NOT NULL', 'LEFT')
				->where('m3.id IS NULL')
				->where('m1.structure', $eStructure)
				->where('m1.id', 'IN', \payment\Payment::model()->whereId('IN', $paymentsRemaining)->getColumn('sale'))
				->where('m1.profile', \selling\Sale::SALE_MARKET)
				->where('m1.preparationStatus', \selling\Sale::DELIVERED)
				->where('m1.invoice IS NULL')
				->where('m1.priceExcludingVat != 0.0')
				->where('m1.type', \selling\Sale::PRIVATE)
				->getCollection(NULL, NULL, 'id'));

		}

		// L'export choisit un avoir par sa livraison : ses lignes gardent cette date, celle de sa vente sortirait du mois exporté
		foreach($cSale as $eSale) {
			$eSale['documentDate'] = $eSale['deliveredAt'];
		}

		return $cSale;

	}

}

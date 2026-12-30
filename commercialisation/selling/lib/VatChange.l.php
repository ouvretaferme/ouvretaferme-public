<?php
namespace selling;

/**
 * Les ventes dont la TVA est à corriger quand la structure devient redevable ou cesse de l'être : une vente garde le régime
 * du jour où elle a été créée (`SaleLib::fillVat()`), et celui de sa date peut être l'autre. Aucune n'est réécrite, la
 * structure les corrige elle-même.
 */
class VatChangeLib {

	/** La vente a de la TVA alors que la structure n'en est pas redevable, ou n'en a pas alors qu'elle l'est. */
	const EXCESS = 'excess';
	const MISSING = 'missing';

	/** Ce qui se corrige sur la vente, ce qui passe par une nouvelle facture, et ce qui demande une écriture comptable. */
	const FREE = 'free';
	const INVOICED = 'invoiced';
	const ACCOUNTED = 'accounted';

	/** De la correction la plus simple à celle qui se fait en comptabilité. */
	const TYPES = [self::FREE, self::INVOICED, self::ACCOUNTED];

	/**
	 * Les changements de redevabilité qui laissent des ventes à corriger, par date, du plus récent au plus ancien. `since` et
	 * `until` bornent le régime que chacun ouvre, `from` est la date à partir de laquelle ses ventes sont comptées, et
	 * `hasVatBefore` dit la redevabilité d'avant, NULL quand elle est inconnue. `numbers` donne par type le nombre de ventes et
	 * combien d'entre elles sont dans chaque cas que la marche à suivre distingue (`getCasesSql()`), sans entrée pour un type
	 * qui n'a pas de vente. Celles d'avant `ignoredAt` ne comptent plus (`\structure\ConfigurationHistoryLib::ignoreSales()`).
	 *
	 * @return array<string, array{direction: string, since: string, from: string, until: ?string, ignoredAt: ?string, hasVatBefore: ?bool, numbers: array<string, array<string, int>>}>
	 */
	public static function getToCorrect(\structure\Structure $eStructure): array {

		$periods = self::getPeriods($eStructure);

		if($periods === []) {
			return [];
		}

		// La liste des ventes pose la question à chaque visite : une lecture dit s'il y a une vente à corriger, et le détail, qui
		// peut ouvrir la base de la structure (`getVatSystems()`), ne se lit qu'ensuite
		$hasVats = self::applyPeriods(new SaleModel(), $periods)
			->whereStructure($eStructure)
			->group('hasVat')
			->getColumn('hasVat');

		$periods = array_filter($periods, fn(array $period) => in_array($period['direction'] === self::EXCESS, $hasVats, TRUE));

		if($periods === []) {
			return [];
		}

		$numbers = self::countPeriods($eStructure, $periods);
		$toCorrect = [];

		foreach($periods as $period) {
			if(isset($numbers[$period['since']])) {
				$toCorrect[$period['since']] = $period + ['numbers' => $numbers[$period['since']]];
			}
		}

		return $toCorrect;

	}

	/** Le nombre de ventes qu'un changement laisserait à corriger, aucun choix ne restant en vigueur après sa date. */
	public static function countAfter(\structure\Structure $eStructure, bool $hasVat, string $effectiveAt): int {
		return array_sum(array_column(self::countPeriods($eStructure, [self::getPeriod($hasVat, $effectiveAt)])[$effectiveAt] ?? [], 'number'));
	}

	/** La date à partir de laquelle les ventes d'un changement sont comptées, la sienne sauf quand il est ancien. */
	public static function getFrom(string $since): string {
		return max($since, self::getFirstDate());
	}

	/** Les corrections que filtre la liste des ventes : le sens d'un changement, le type de ses ventes et sa date. */
	public static function getCorrections(\structure\Structure $eStructure): array {

		$corrections = [];

		foreach(self::getPeriods($eStructure) as ['direction' => $direction, 'since' => $since]) {
			foreach(self::TYPES as $type) {
				$corrections[] = $direction.'-'.$type.'-'.$since;
			}
		}

		return $corrections;

	}

	/** Ne garde sur le modèle que les ventes de cette correction (`getCorrections()`), celles que compte `getToCorrect()`. */
	public static function applyToCorrect(SaleModel $mSale, \structure\Structure $eStructure, string $correction): void {

		[$direction, $type, $since] = explode('-', $correction, 3);

		$period = array_find(self::getPeriods($eStructure), fn(array $period) => $period['direction'] === $direction and $period['since'] === $since);

		// Le changement a été annulé depuis que la page a lu les corrections
		if($period === NULL) {
			$mSale->where('FALSE');
			return;
		}

		[$period] = self::fillSystems($eStructure, [$period]);

		self::applyPeriod($mSale, $period)
			->where(self::getTypeSql($eStructure, $period).' = '.$mSale->format($type));

	}

	/** Les ventes de l'une des périodes. */
	private static function applyPeriods(SaleModel $mSale, array $periods): SaleModel {

		// `or()` appelle chaque condition dans la portée du modèle, d'où `self::` ne trouverait pas les méthodes d'ici
		$applyPeriod = self::applyPeriod(...);

		return $mSale->or(...array_map(fn(array $period) => fn() => $applyPeriod($mSale, $period), $periods));

	}

	/**
	 * Les ventes de chaque période, de la plus récente à la plus ancienne, comptées en une requête quel que soit leur nombre.
	 *
	 * @return array<string, array<string, array<string, int>>> Par début de période, puis par type
	 */
	private static function countPeriods(\structure\Structure $eStructure, array $periods): array {

		$periods = self::fillSystems($eStructure, $periods);

		$types = array_map(fn(array $period) => self::getTypeSql($eStructure, $period), $periods);
		$cases = array_map(fn(array $period) => ['number' => 'TRUE'] + self::getCasesSql($eStructure, $period), $periods);
		$names = array_keys($cases[0]);

		$select = [
			'since' => new \Sql(self::getPeriodSql($periods, array_map(fn(array $period) => Sale::model()->format($period['since']), $periods))),
			'correction' => new \Sql(self::getPeriodSql($periods, $types)),
		];

		foreach($names as $name) {
			$select[$name] = new \Sql('SUM('.self::getPeriodSql($periods, array_column($cases, $name)).')', 'int');
		}

		$cSale = self::applyPeriods(new SaleModel(), $periods)
			->select($select)
			->whereStructure($eStructure)
			->group(['since', 'correction'])
			->having('correction IS NOT NULL')
			->getCollection();

		$numbers = [];

		foreach($cSale as $eSale) {
			$numbers[$eSale['since']][$eSale['correction']] = $eSale->extracts($names);
		}

		return $numbers;

	}

	/** Pour une vente de l'une de ces périodes, l'expression SQL de la sienne. */
	private static function getPeriodSql(array $periods, array $expressions): string {

		if(count(array_unique($expressions)) === 1) {
			return $expressions[0];
		}

		// De la plus récente à la plus ancienne : la première commencée à la date de la vente est la sienne
		$whens = array_map(fn(array $period, string $expression) => ' WHEN m1.deliveredAt >= '.Sale::model()->format($period['from']).' THEN '.$expression, $periods, $expressions);

		return 'CASE'.implode('', $whens).' END';

	}

	/**
	 * Les périodes où une vente peut être à corriger, de la plus récente à la plus ancienne. Avant le plus ancien choix et sur
	 * un choix « non renseigné », la redevabilité est inconnue : aucune vente n'y est comptée. Un changement à venir attend sa
	 * date, une copie faite avant gardant le régime du jour.
	 */
	private static function getPeriods(\structure\Structure $eStructure): array {

		$cConfigurationHistory = \structure\ConfigurationHistoryLib::getByField($eStructure, 'hasVat');
		$history = \structure\ConfigurationHistoryLib::getPeriods($eStructure->conf(), 'hasVat', $cConfigurationHistory);

		$periods = [];

		foreach($history as $key => ['from' => $since, 'until' => $until, 'value' => $hasVat, 'isFuture' => $isFuture, 'changes' => $changes]) {

			if(
				$hasVat !== NULL and
				$isFuture === FALSE and
				($until === NULL or $until >= self::getFirstDate())
			) {

				$ignoredAt = array_find($changes, fn(array $change) => $change['type'] === 'first')['eConfigurationHistory']['salesIgnoredAt'];

				// La période qui précède le plus ancien choix ferme la liste, sans valeur
				$periods[] = self::getPeriod($hasVat, $since, $until, $ignoredAt) + ['hasVatBefore' => $history[$key + 1]['value']];

			}

		}

		return $periods;

	}

	/**
	 * Une vente d'avant l'année précédente n'est pas comptée : elle ne se modifie plus, sauf quand son état a changé depuis
	 * (`Sale::isReadonly()`).
	 */
	private static function getFirstDate(): string {
		return (\Clock::year() - 1).'-01-01';
	}

	private static function getPeriod(bool $hasVat, string $since, ?string $until = NULL, ?string $ignoredAt = NULL): array {

		$direction = $hasVat ? self::MISSING : self::EXCESS;

		return ['direction' => $direction, 'since' => $since, 'from' => self::getFrom($since), 'until' => $until, 'ignoredAt' => $ignoredAt];

	}

	/**
	 * `isPaidExcluded` dit que la TVA suit la date du règlement et non celle de la vente : ce qui a été réglé avant le
	 * changement garde l'ancien régime. À la sortie, la taxe d'un acompte est due quand il est encaissé
	 * (CGI, art. 269, 2, a ; repris au 1er janvier 2027 par CIBS, art. L214-2 ; CGI, art. 298 bis, I, 2°).
	 * À l'entrée, seul le régime simplifié agricole laisse sans taxe ce qui a été encaissé avant
	 * (BOI-TVA-SECT-80-10-20-20, § 40) ; depuis la franchise en base, toute la vente est taxée, acomptes compris
	 * (BOI-TVA-DECLA-40-10-20, § 170). Quand le régime est inconnu, la vente est comptée, et l'écran dit ce que change le
	 * régime agricole (`isSystemUnknown`).
	 */
	private static function fillSystems(\structure\Structure $eStructure, array $periods): array {

		$vatSystems = self::getVatSystems($eStructure, array_column(array_filter($periods, fn(array $period) => $period['direction'] === self::MISSING), 'since'));

		return array_map(function(array $period) use($vatSystems): array {

			$vatSystem = $vatSystems[$period['since']] ?? NULL;

			return $period + [
				'isPaidExcluded' => ($period['direction'] === self::EXCESS or $vatSystem === \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE),
				'isSystemUnknown' => ($period['direction'] === self::MISSING and $vatSystem === NULL),
			];

		}, array_values($periods));

	}

	/**
	 * Le régime de TVA de la structure à chacune de ces dates, sans entrée ou NULL quand il n'est pas connu, sans comptabilité
	 * ou sans exercice. La page des réglages n'ouvre pas la base de la structure : elle l'est ici le temps d'une lecture, sans la
	 * migrer, et une installation n'a pas toujours cette base (une copie de la seule base commune).
	 *
	 * @return array<string, ?string>
	 */
	private static function getVatSystems(\structure\Structure $eStructure, array $dates): array {

		if(
			$dates === [] or
			\structure\StructureSetting::hasAccountingApp() === FALSE or
			$eStructure->hasAccounting() === FALSE
		) {
			return [];
		}

		$getVatSystems = function() use($dates): array {

			$cFinancialYear = \financialYear\FinancialYearLib::getAll();

			return array_combine($dates, array_map(fn(string $date) => InvoiceLib::getVatSystemAt($date, $cFinancialYear), $dates));

		};

		if(\structure\Structure::isConnected($eStructure)) {
			return $getVatSystems();
		}

		if(\data\SchemaLib::hasDatabase(\structure\StructureSetting::getDatabaseName($eStructure)) === FALSE) {
			return [];
		}

		return \structure\StructureLib::runInStructure($eStructure, migrate: FALSE, closure: $getVatSystems);

	}

	/**
	 * Les ventes à signaler : celles de la période enregistrées sous l'autre régime, dont aucun avoir n'a rendu tout le montant,
	 * et que la structure n'a pas demandé d'ignorer. La demande ne vaut que pour les ventes qui existaient, et ne change pas le
	 * type des autres : une vente ignorée se corrige encore avec celles de sa facture (`getMixedSql()`).
	 */
	private static function applyPeriod(SaleModel $mSale, array $period): SaleModel {

		return self::applyRegime($mSale, $period, 'm1')
			->where('m1.createdAt', '>', $period['ignoredAt'], if: $period['ignoredAt'] !== NULL)
			->where(self::getPriceLeftSql('m1').' > 0');

	}

	/** Les ventes de la période enregistrées sous l'autre régime. Ici et plus bas, `$sale` nomme la table de la vente jugée. */
	private static function applyRegime(SaleModel $mSale, array $period, string $sale): SaleModel {

		return $mSale
			->where($sale.'.deliveredAt', '>=', $period['from'])
			->where($sale.'.deliveredAt', '<=', $period['until'], if: $period['until'] !== NULL)
			->where($sale.'.profile', 'IN', [Sale::SALE, Sale::SALE_MARKET, Sale::PASS])
			->where($sale.'.preparationStatus', 'IN', [Sale::DRAFT, Sale::CONFIRMED, Sale::SELLING, Sale::PREPARED, Sale::DELIVERED])
			->where($sale.'.hasVat', $period['direction'] === self::EXCESS)
			->where($sale.'.vat', '!=', 0.0, if: $period['direction'] === self::EXCESS)
			->where($sale.'.vatApplication', Sale::NORMAL);

	}

	/** Ce que les avoirs laissent du prix de la vente, dont ils reprennent la base de taxe (`SaleLib::delegateCredited()`). */
	private static function getPriceLeftSql(string $sale): string {

		$getPrice = fn(string $alias) => 'IF('.$alias.'.taxes = '.Sale::model()->format(Sale::EXCLUDING).', '.$alias.'.priceExcludingVat, '.$alias.'.priceIncludingVat)';

		$mSaleCredit = self::getCreditNoteModel($sale)->select(['credited' => new \Sql('SUM('.$getPrice('s1').')')]);

		return $getPrice($sale).' + COALESCE('.$mSaleCredit->getSql().', 0)';

	}

	private static function getCreditNoteModel(string $sale): SaleModel {
		return SaleLib::whereCreditNote(new SaleModel(), 's')->whereDuplicateOf(new \Sql($sale.'.id'));
	}

	/** Le type de la vente en SQL, NULL quand elle n'est pas à corriger. */
	private static function getTypeSql(\structure\Structure $eStructure, array $period): string {

		$format = Sale::model()->format(...);

		// La copie d'une vente sans TVA ne la prend que si la structure est redevable aujourd'hui
		if(
			$period['direction'] === self::MISSING and
			$eStructure->conf()['hasVat'] !== TRUE
		) {
			$isAccounted = 'TRUE';
		} else {
			$isAccounted = 'IF('.self::getInvoicedSql().', '.self::getMixedSql($period).', '.self::getAccountedSql($period, 'm1', isInvoiced: FALSE).')';
		}

		return 'CASE'.
			($period['isPaidExcluded'] ? ' WHEN '.self::getPaidBeforeSql($period, 'm1').' THEN NULL' : '').
			' WHEN '.$isAccounted.' THEN '.$format(self::ACCOUNTED).
			' WHEN m1.invoice IS NOT NULL THEN '.$format(self::INVOICED).
			' ELSE '.$format(self::FREE).
		' END';

	}

	/** La vente est dans une facture. Un proforma n'en est pas une : une fois supprimé, sa vente se corrige sans facture. */
	private static function getInvoicedSql(): string {
		return self::getInvoiceSql('m1', fn(InvoiceModel $mInvoice) => $mInvoice->whereStatus('!=', Invoice::DRAFT));
	}

	/**
	 * Une vente au moins de la facture ne se corrige pas avec les autres. Elles se copient ensemble, le règlement passant en
	 * entier de leur facture à la nouvelle. Celle dont l'avoir a rendu tout le montant est déjà corrigée quand elle a sa copie :
	 * les autres finissent la marche sans elle.
	 */
	private static function getMixedSql(array $period): string {

		$getModel = fn() => new SaleModel()
			->select(['number' => new \Sql('COUNT(*)')])
			->whereInvoice(new \Sql('m1.invoice'));

		$mSaleCopy = new SaleModel()
			->whereDuplicateOf(new \Sql('o1.id'))
			->wherePreparationStatus('!=', Sale::CANCELED)
			->wherePriceIncludingVat('>', 0.0);

		$mSaleCorrected = self::applyRegime($getModel(), $period, 'o1')
			->where('IF('.self::getPriceLeftSql('o1').' > 0, NOT '.self::getAccountedSql($period, 'o1', isInvoiced: TRUE).', '.$mSaleCopy->existsSql().')');

		return $getModel()->getSql('o').' != '.$mSaleCorrected->getSql('o');

	}

	/** Aucune suite de gestes ouverte ne corrige cette vente, seule ou avec sa facture. */
	private static function getAccountedSql(array $period, string $sale, bool $isInvoiced): string {

		$conditions = [
			// Le taux d'une vente de caisse n'est pas ouvert (`Item::acceptUpdate()`), le contenu d'un abonnement non plus, et la
			// copie d'une livraison d'abonnement est refusée (`Sale::acceptDuplicate()`)
			$sale.'.profile != '.Sale::model()->format(Sale::SALE),
			$sale.'.pass IS NOT NULL',
			// Un avoir a déjà rendu une part de la vente avec l'ancienne TVA
			self::getCreditNoteModel($sale)->existsSql(),
		];

		// Réglée en partie avant le changement, la vente a les deux régimes, et sa copie n'en aurait qu'un
		if($period['isPaidExcluded'] or $period['isSystemUnknown']) {
			$conditions[] = self::getPaymentBeforeSql($period, $sale).' AND '.self::getPaidBeforeSql($period, $sale).' IS NOT TRUE';
		}

		if($isInvoiced or $period['direction'] === self::MISSING) {
			// Le règlement passe de l'origine à celle qui la remplace : celui qui y reste entre en comptabilité avec l'ancienne TVA,
			// ou y est déjà. Le taux d'une vente sans facture se change sous n'importe quel règlement
			$conditions[] = self::getPaymentSql($sale, self::applyFrozen(...));
		}

		if($isInvoiced) {

			// Le panneau de règlement d'une facture électronique payée ne s'ouvre plus (`\invoicing\Invoicing::acceptUpdatePayment()`)
			$conditions[] = self::getInvoiceSql($sale, fn(InvoiceModel $mInvoice) => $mInvoice->whereInvoicing('!=', NULL)->wherePaymentStatus(Invoice::PAID));

		} else {

			// L'avoir et la copie d'une vente ne reprennent pas sa facture d'acompte
			$conditions[] = new InvoiceModel()
				->whereDepositSale(new \Sql($sale.'.id'))
				->whereProfile(Invoice::DEPOSIT)
				->whereStatus('!=', Invoice::CANCELED)
				->existsSql();

			$conditions[] = $sale.'.closed = 1';
			$conditions[] = self::getImportedSql($sale);
			$conditions[] = self::getPaymentSql($sale, fn(\payment\PaymentModel $mPayment) => $mPayment->whereCashStatus(\payment\Payment::VALID));

		}

		return '(('.implode(') OR (', $conditions).'))';

	}

	/**
	 * Les cas que la marche à suivre distingue, chacun par la condition d'une vente en SQL : une ligne de la marche ne
	 * s'affiche que si une vente au moins est dans son cas.
	 *
	 * @return array<string, string>
	 */
	private static function getCasesSql(\structure\Structure $eStructure, array $period): array {

		$format = Sale::model()->format(...);

		$isInvoiced = self::getInvoicedSql();
		$isPaidBefore = self::getPaymentBeforeSql($period, 'm1');
		$isGrouped = new SaleModel()->whereInvoice(new \Sql('m1.invoice'))->where('s1.id != m1.id')->existsSql();

		// La livraison sans taux propre suit celui de la structure, ou à défaut celui des articles (`SaleLib::getShippingVatRate()`)
		$defaultVatShipping = $eStructure->conf(Configuration::class)['defaultVatShipping'];
		$defaultVatRateShipping = ($defaultVatShipping === NULL) ? 0.0 : \product\ProductSetting::getVatRate($eStructure, $defaultVatShipping);

		return [
			'excluding' => 'm1.taxes = '.$format(Sale::EXCLUDING),
			'delivered' => 'm1.preparationStatus = '.$format(Sale::DELIVERED),
			'draft' => 'm1.preparationStatus = '.$format(Sale::DRAFT),
			'draftSecured' => '(m1.preparationStatus = '.$format(Sale::DRAFT).' AND m1.secured = 1)',
			'shipping' => '(COALESCE(m1.shipping, 0) != 0 AND COALESCE(m1.shippingVatRate, '.$defaultVatRateShipping.') != 0)',
			'paid' => self::getPaymentSql('m1', fn(\payment\PaymentModel $mPayment) => $mPayment->whereStatus(\payment\Payment::PAID)),
			'reconciled' => self::getPaymentSql('m1', fn(\payment\PaymentModel $mPayment) => $mPayment->whereStatus(\payment\Payment::PAID)->whereCashflow('!=', NULL)),
			'paidBefore' => $period['isPaidExcluded'] ? $isPaidBefore : 'FALSE',
			'paidBeforeUnknown' => $period['isSystemUnknown'] ? $isPaidBefore : 'FALSE',
			// NULL sans date de règlement, et la somme le serait si toutes les ventes l'étaient
			'settledBeforeUnknown' => $period['isSystemUnknown'] ? '('.self::getPaidBeforeSql($period, 'm1').' IS TRUE)' : 'FALSE',
			'proforma' => '(m1.invoice IS NOT NULL AND NOT '.$isInvoiced.')',
			'grouped' => '('.$isInvoiced.' AND '.$isGrouped.')',
			'invoicedPro' => '('.$isInvoiced.' AND m1.type = '.$format(Sale::PRO).')',
			'imported' => self::getImportedSql('m1'),
		];

	}

	/** L'état de règlement d'une vente facturée est celui de sa facture. */
	private static function getPaidBeforeSql(array $period, string $sale): string {

		$format = Sale::model()->format(...);

		$isPaid = $sale.'.paymentStatus IN ('.$format(Sale::PAID).', '.$format(Sale::OVERPAID).') AND '.$sale.'.paidAt < '.$format($period['since']);

		$isInvoicePaid = self::getInvoiceSql($sale, fn(InvoiceModel $mInvoice) => $mInvoice
			->wherePaymentStatus('IN', [Invoice::PAID, Invoice::OVERPAID])
			->wherePaidAt('<', $period['since']));

		return '(('.$sale.'.invoice IS NULL AND '.$isPaid.') OR '.$isInvoicePaid.')';

	}

	private static function getPaymentBeforeSql(array $period, string $sale): string {

		return self::getPaymentSql($sale, fn(\payment\PaymentModel $mPayment) => $mPayment
			->whereStatus(\payment\Payment::PAID)
			->whereAmountIncludingVat('>', 0.0)
			->wherePaidAt('<', $period['since']));

	}

	/** L'écriture d'une vente est sur elle, sur sa facture ou sur leurs règlements. */
	private static function getImportedSql(string $sale): string {

		$isInvoiceImported = self::getInvoiceSql($sale, fn(InvoiceModel $mInvoice) => $mInvoice->whereAccountingHash('!=', NULL));
		$isPaymentImported = self::getPaymentSql($sale, fn(\payment\PaymentModel $mPayment) => $mPayment->whereAccountingHash('!=', NULL));

		return '('.$sale.'.accountingHash IS NOT NULL OR '.$isInvoiceImported.' OR '.$isPaymentImported.')';

	}

	/** Un règlement reçu que rien ne supprime (`\payment\Payment::acceptDelete()`) ou qui est déjà en comptabilité. */
	private static function applyFrozen(\payment\PaymentModel $mPayment): \payment\PaymentModel {

		$mMethodPartner = new \payment\MethodModel()
			->select('id')
			->whereFqn('IN', \payment\MethodLib::PARTNER_CARDS);

		$mMethodCard = new \payment\MethodModel()
			->select('id')
			->whereFqn(\payment\MethodLib::CARD);

		return $mPayment
			->whereStatus(\payment\Payment::PAID)
			->or(
				fn() => $this->whereAccountingHash('!=', NULL),
				fn() => $this->whereOnlineRefunded(TRUE),
				fn() => $this->whereLocked(TRUE),
				fn() => $this->whereClosed(TRUE),
				fn() => $this->where('s1.externalId IS NOT NULL OR s1.onlineCheckoutId IS NOT NULL')->whereMethod('IN', $mMethodPartner->getSql('t')),
				fn() => $this->whereExternalId('!=', NULL)->whereOnlineCheckoutId(NULL)->whereMethod('IN', $mMethodCard->getSql('t')),
			);

	}

	private static function getInvoiceSql(string $sale, \Closure $apply): string {
		return $apply(new InvoiceModel()->whereId(new \Sql($sale.'.invoice')))->existsSql();
	}

	/** Un règlement de la vente ou de sa facture répond à ces critères. Deux recherches, chacune servie par son index. */
	private static function getPaymentSql(string $sale, \Closure $apply): string {

		$mPaymentSale = $apply(new \payment\PaymentModel()->whereSale(new \Sql($sale.'.id')));
		$mPaymentInvoice = $apply(new \payment\PaymentModel()->whereInvoice(new \Sql($sale.'.invoice')));

		return '('.$mPaymentSale->existsSql().' OR '.$mPaymentInvoice->existsSql().')';

	}

}
?>

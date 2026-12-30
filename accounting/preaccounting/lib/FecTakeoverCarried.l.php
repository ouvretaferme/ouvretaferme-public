<?php
namespace preaccounting;

/**
 * La pièce de reprise d'une finale dont la clôture d'un exercice en trésorerie a constaté toute la vente en créance, sans en
 * déduire les acomptes, et dont l'ouverture à l'engagement a reporté cette créance au lieu de l'extourner
 * (\financialYear\OpeningLib::isReversing()).
 *
 * Le produit est dans l'exercice clos, celui de la livraison (CGI, art. 38, 2 bis), et la reprise habituelle
 * (FecTakeoverLib) le compterait une seconde fois. Restent ouverts, du montant des acomptes, la créance et l'avance : la
 * pièce débite le 4191 « par le crédit du compte 411 » (PCG, art. 1214-41). Quand la constatation a mis toute la taxe en
 * attente au 44588, la part des acomptes, due depuis leur encaissement (CGI, art. 269, 2, a ; repris au 1er janvier 2027
 * par CIBS, art. L214-2), en sort par le 44587 que les acomptes ont débité. Quand elle l'a mise au 44587, les deux s'y
 * soldent déjà. Aucune ligne ne va au 44571, et aucune ne porte de taux : la pièce ne change aucune case de TVA.
 *
 * La pièce est datée du « premier jour de la période non encore clôturée, avec mention expresse de sa date de survenance »
 * (PCG, art. 1031-4), celle de la finale.
 *
 * Un livre des recettes qui suit la clôture n'a ni à-nouveaux ni extourne. Au micro-BA, la reprise habituelle y reste la
 * bonne : après un micro-BA, la créance constatée n'est pas une recette (CGI, art. 64 bis, I, al. 2), et après un régime
 * réel, elle se retranche des recettes de la première année (al. 4), acomptes compris. Une micro-entreprise qui sort d'un
 * régime réel n'a pas ce retranchement : la vente y est déjà imposée en entier, et la finale est nommée
 * (BOI-BIC-DECLA-10-10-20 § 10).
 *
 * Les montants se lisent au journal. Quand il ne les porte pas, rien n'est écrit et la finale est nommée avec la raison
 * (FecTakeoverLib::getRefused()).
 */
class FecTakeoverCarriedLib extends FecLib {

	/** Aucun exercice ouvert de ses à-nouveaux ne suit la clôture. */
	const NOT_OPENED = 'not-opened';

	/** La créance constatée n'est ni celle de la vente entière ni ce que le client doit encore. */
	const AMOUNT = 'amount';

	/** La créance n'est plus ouverte du montant des acomptes au 411. */
	const RECEIVABLE = 'receivable';

	/** L'avance n'est plus ouverte de son montant au 4191. */
	const ADVANCE = 'advance';

	/** La taxe de la créance est à un autre compte, ou celle des acomptes n'est plus ouverte. */
	const VAT = 'vat';

	/** L'exercice qui suit la clôture est le livre des recettes d'une micro-entreprise qui sort d'un régime réel. */
	const BOOK = 'book';

	/** L'exercice ouvert n'a plus de jour que rien n'a figé. */
	const FROZEN = 'frozen';

	/** L'écart d'arrondi du hors taxe et de la taxe d'une créance réglée en partie. */
	const ROUNDING = 0.01;

	/**
	 * Ce que la pièce de cette finale doit écrire, ou la raison de ne rien écrire. NULL quand sa créance n'est pas reportée,
	 * ou qu'elle ne porte que ce que le client doit encore : la reprise habituelle est la bonne.
	 *
	 * @return array{refusal: ?string, date?: string, eFinancialYear?: \financialYear\FinancialYear, lines?: list<array{string, string, float}>}|null
	 */
	public static function get(\selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cFinancialYear): ?array {

		$accrued = self::getAccrued($eDocument, $cFinancialYear);

		if($accrued === NULL or ($accrued['isBook'] and $accrued['isTaxed'] === FALSE)) {
			return NULL;
		}

		['advance' => $advance, 'vat' => $vatAdvance, 'hashes' => $hashesDeposit] = FecTakeoverLib::getDepositAdvance($eDocument);

		if($advance <= 0.0) {
			return NULL;
		}

		$amountDue = self::getAmountDue($eDocument, $accrued['eFinancialYear']);

		if(self::isSameAmount($accrued['amount'], $amountDue - $advance)) {
			return NULL;
		}

		if(self::isSameAmount($accrued['amount'], $amountDue) === FALSE) {
			return ['refusal' => self::AMOUNT];
		}

		if($accrued['isBook']) {
			return ['refusal' => self::BOOK];
		}

		$eFinancialYear = self::getFinancialYearOpen($accrued['eFinancialYear'], $cFinancialYear);

		if($eFinancialYear->empty()) {
			return ['refusal' => self::NOT_OPENED];
		}

		$cOperationAdvance = self::getAdvanceOperations($hashesDeposit);
		$settlement = [
			'from' => min($cOperationAdvance->getColumn('date')),
			'hashes' => array_values(array_filter(FecTakeoverLib::getHashes(FecTakeoverLib::getPayments($eDocument)))),
			'thirdParties' => self::getThirdParties($eDocument, $accrued['cOperation'], $cOperationAdvance),
		];

		$receivableLabel = self::getReceivableLabel($accrued['cOperation'], $accrued['amount']);

		if(
			$receivableLabel === NULL or
			self::getOpen($receivableLabel, \journal\Operation::DEBIT, $accrued['amount'], $settlement) < $advance or
			self::getBalance($receivableLabel, \journal\Operation::DEBIT, $eFinancialYear, $settlement['thirdParties']) < $advance
		) {
			return ['refusal' => self::RECEIVABLE];
		}

		$advanceLabel = self::getLabel($cOperationAdvance, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS);

		if(
			$advanceLabel === NULL or
			self::getOpen($advanceLabel, \journal\Operation::CREDIT, $advance, $settlement) < $advance or
			self::getBalance($advanceLabel, \journal\Operation::CREDIT, $eFinancialYear) < $advance
		) {
			return ['refusal' => self::ADVANCE];
		}

		$linesVat = self::getVatLines($accrued, $cOperationAdvance, $vatAdvance, $settlement);

		if($linesVat === NULL) {
			return ['refusal' => self::VAT];
		}

		$date = \cash\LedgerGapLib::getCorrectionDate($eFinancialYear);

		if($date === NULL) {
			return ['refusal' => self::FROZEN];
		}

		return [
			'refusal' => NULL,
			'date' => $date,
			'eFinancialYear' => $eFinancialYear,
			'lines' => array_merge([
				[$advanceLabel, \journal\Operation::DEBIT, $advance],
				[$receivableLabel, \journal\Operation::CREDIT, $advance],
			], $linesVat),
		];

	}

	/**
	 * La taxe des acomptes de cette finale s'est-elle soldée au 44587 par la créance reportée, qui y a porté celle de toute
	 * la vente ? Sa pièce n'a alors aucune ligne de taxe.
	 */
	public static function isVatAccrued(\selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cFinancialYear): bool {

		$accrued = self::getAccrued($eDocument, $cFinancialYear);

		return (
			$accrued !== NULL and
			$accrued['isBook'] === FALSE and
			self::isAccruedOn($accrued['cOperation'], \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS)
		);

	}

	/**
	 * La créance que cet exercice a constatée sur la finale compte-t-elle toute la vente, acomptes compris ? Elle atteint alors
	 * ce que le client doit quand on ne retire que ses règlements.
	 */
	public static function isWhole(\selling\Invoice|\invoicing\Invoicing $eDocument, \financialYear\FinancialYear $eFinancialYear): bool {

		$cAccrual = self::getAccruals($eDocument)->find(fn(\financialYear\Accrual $eAccrual) => $eAccrual['financialYear']->is($eFinancialYear));

		if($cAccrual->empty()) {
			return FALSE;
		}

		$amount = $cAccrual->sum(fn(\financialYear\Accrual $eAccrual) => (float)$eAccrual['amountExcludingVat'] + (float)$eAccrual['vat']);

		return round($amount - self::getAmountDue($eDocument, $eFinancialYear), 2) >= -self::ROUNDING;

	}

	/** isWhole(), quand les écritures de la créance sont validées : la clôture d'un exercice rouvert ne les refait plus. */
	public static function isValidatedWhole(\selling\Invoice|\invoicing\Invoicing $eDocument, \financialYear\FinancialYear $eFinancialYear): bool {

		if(self::isWhole($eDocument, $eFinancialYear) === FALSE) {
			return FALSE;
		}

		$hash = \financialYear\ReconciliationLib::getEntryHash(\financialYear\ReconciliationLib::getByCheck($eFinancialYear, \financialYear\ReconciliationLib::CHECK_ACCRUAL));

		return ($hash !== NULL and \journal\OperationLib::isValidated([$hash]));

	}

	/** Écrit la pièce que get() a décrite, NULL quand il l'a refusée ou qu'un autre passage l'a écrite. */
	public static function write(\structure\Structure $eStructure, \selling\Invoice|\invoicing\Invoicing $eDocument, array $carried, \Collection $cPaymentMethod, string $description, ?\Collection $cConfigurationHistory = NULL): ?array {

		if($carried['refusal'] !== NULL) {
			return NULL;
		}

		$cAccount = \account\AccountLib::deferred($eStructure, $carried['eFinancialYear']);
		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_SELL);
		$items = [];

		foreach($carried['lines'] as [$accountLabel, $type, $amount]) {

			$item = self::getFecLine(
				eAccount    : \account\AccountLib::findByAccountNumber($cAccount, $accountLabel),
				date        : $carried['date'],
				eCode       : $eJournalCode,
				ecritureLib : $description,
				document    : FecTakeoverLib::getDocument($eDocument),
				documentDate: $eDocument['date'],
				paymentDate : NULL,
				amount      : ($type === \journal\Operation::DEBIT) ? -$amount : $amount,
				type        : $type,
				payment     : '',
				compAuxNum  : '',
				compAuxLib  : '',
				vatRate     : 0.0,
				// Un 4191 débité à un taux sortirait l'acompte de la base, que rien ne remplace ici
				vatRule     : \journal\Operation::VAT_HC,
			);

			// Le compte que le journal porte, propre au client quand il en a un, et non la classe du plan
			$item[self::FEC_COLUMN_ACCOUNT_LABEL] = $accountLabel;
			$items[] = $item;

		}

		if(ImportLib::importDepositTakeover($carried['eFinancialYear'], $eDocument, $items, $cAccount, $cPaymentMethod, $eDocument['date'], $cConfigurationHistory) === FALSE) {
			return NULL;
		}

		return ['date' => $carried['date'], 'occurredAt' => $eDocument['date']];

	}

	/**
	 * La créance de la finale qu'un exercice clos a constatée et que l'ouverture du suivant a reportée : son exercice, son
	 * montant, sa taxe et les lignes de la constatation qui citent la finale. Un livre des recettes ne l'extourne pas non
	 * plus, sans la reporter ; `isTaxed` quand une micro-entreprise y suit le régime réel qui l'a imposée. NULL quand aucune n'est constatée, ou que l'ouverture l'a extournée.
	 *
	 * @return array{eFinancialYear: \financialYear\FinancialYear, isBook: bool, isTaxed: bool, amount: float, vat: float, cOperation: \Collection}|null
	 */
	private static function getAccrued(\selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cFinancialYear): ?array {

		$cAccrual = self::getAccruals($eDocument);

		if($cAccrual->empty()) {
			return NULL;
		}

		$cAccrual = \financialYear\AccrualLib::keepLatest($cAccrual);
		$eFinancialYear = $cFinancialYear[$cAccrual->first()['financialYear']['id']];

		// Tant que l'exercice est ouvert, la clôture refait sa constatation
		if($eFinancialYear->acceptAdd()) {
			return NULL;
		}

		$eFinancialYearNext = \financialYear\FinancialYearLib::getNextFinancialYear($eFinancialYear);

		if($eFinancialYearNext->empty()) {
			return NULL;
		}

		$isBook = $eFinancialYearNext->isCashReceipts();
		$isKept = ($eFinancialYearNext->isAccrualEnabled() and \financialYear\OpeningLib::isReversing($eFinancialYear, $eFinancialYearNext) === FALSE);

		if($isBook === FALSE and $isKept === FALSE) {
			return NULL;
		}

		$vat = round($cAccrual->sum(fn(\financialYear\Accrual $eAccrual) => (float)$eAccrual['vat']), 2);

		return [
			'eFinancialYear' => $eFinancialYear,
			'isBook' => $isBook,
			'isTaxed' => ($eFinancialYearNext['taxSystem'] === \financialYear\FinancialYear::MICRO_ENTREPRISE and $eFinancialYear->isMicro() === FALSE),
			'amount' => round($cAccrual->sum(fn(\financialYear\Accrual $eAccrual) => (float)$eAccrual['amountExcludingVat']) + $vat, 2),
			'vat' => $vat,
			'cOperation' => self::getAccruedOperations($eDocument, $eFinancialYear),
		];

	}

	private static function getAccruals(\selling\Invoice|\invoicing\Invoicing $eDocument): \Collection {

		$ids = [$eDocument['id']];

		return (($eDocument instanceof \selling\Invoice) ?
			\financialYear\AccrualLib::getByInvoice($ids) :
			\financialYear\AccrualLib::getByInvoicing($ids))[$eDocument['id']] ?? new \Collection();

	}

	/** Les lignes de la constatation qui citent la finale : une ligne en cite plusieurs quand son client en doit plusieurs. */
	private static function getAccruedOperations(\selling\Invoice|\invoicing\Invoicing $eDocument, \financialYear\FinancialYear $eFinancialYear): \Collection {

		$hash = \financialYear\ReconciliationLib::getEntryHash(\financialYear\ReconciliationLib::getByCheck($eFinancialYear, \financialYear\ReconciliationLib::CHECK_ACCRUAL));

		if($hash === NULL) {
			return new \Collection();
		}

		return \journal\Operation::model()
			->select(['id', 'accountLabel', 'type', 'amount', 'document', 'thirdParty'])
			->whereHash($hash)
			->getCollection()
			->find(fn(\journal\Operation $eOperation) => in_array($eDocument['number'], explode(', ', (string)$eOperation['document']), TRUE));

	}

	/** Ce que la finale devait au dernier jour de l'exercice, ses acomptes non déduits. */
	private static function getAmountDue(\selling\Invoice|\invoicing\Invoicing $eDocument, \financialYear\FinancialYear $eFinancialYear): float {

		$priceIncludingVat = (float)$eDocument->model()->whereId($eDocument['id'])->getValue('priceIncludingVat');

		$paid = FecTakeoverLib::getPayments($eDocument)
			->find(fn(\payment\Payment $ePayment) => $ePayment['paidAt'] <= $eFinancialYear['endDate'])
			->sum(fn(\payment\Payment $ePayment) => (float)$ePayment['amountIncludingVat']);

		return round($priceIncludingVat - $paid, 2);

	}

	private static function isSameAmount(float $amount, float $amountExpected): bool {
		return abs(round($amount - $amountExpected, 2)) <= self::ROUNDING;
	}

	/** Le premier exercice ouvert après la clôture, ses à-nouveaux passés : avant eux, il ne porte ni la créance ni l'avance. */
	private static function getFinancialYearOpen(\financialYear\FinancialYear $eFinancialYearAccrued, \Collection $cFinancialYear): \financialYear\FinancialYear {

		$eFinancialYear = $cFinancialYear
			->find(fn(\financialYear\FinancialYear $e) => $e->acceptAdd() and $e['startDate'] > $eFinancialYearAccrued['endDate'])
			->sort(['startDate' => SORT_ASC])
			->first();

		return ($eFinancialYear !== NULL and $eFinancialYear->hasOpen()) ? $eFinancialYear : new \financialYear\FinancialYear();

	}

	/** Les lignes du 4191 et du 44587 que les acomptes ont écrites. */
	private static function getAdvanceOperations(array $hashes): \Collection {

		return \journal\Operation::model()
			->select(['id', 'accountLabel', 'date', 'thirdParty'])
			->whereHash('IN', $hashes)
			->or(
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS.'%'),
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS.'%'),
			)
			->getCollection();

	}

	/** Les tiers sous lesquels la créance, l'avance et les règlements de la finale sont au journal. */
	private static function getThirdParties(\selling\Invoice|\invoicing\Invoicing $eDocument, \Collection $cOperationAccrued, \Collection $cOperationAdvance): array {

		$ids = array_merge($cOperationAccrued->getColumnCollection('thirdParty')->getIds(), $cOperationAdvance->getColumnCollection('thirdParty')->getIds());

		if($eDocument instanceof \invoicing\Invoicing) {

			$eThirdParty = \invoicing\InvoicingUi::getThirdPartyCounterpart($eDocument);

			if($eThirdParty->notEmpty()) {
				$ids[] = $eThirdParty['id'];
			}

		}

		return array_values(array_unique($ids));

	}

	/** Le compte du client dans la constatation, NULL quand elle n'y débite plus la créance de la finale. */
	private static function getReceivableLabel(\Collection $cOperationAccrued, float $amount): ?string {

		$cOperation = $cOperationAccrued->find(fn(\journal\Operation $eOperation) => (
			$eOperation['type'] === \journal\Operation::DEBIT and
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS)
		));

		return ($cOperation->count() === 1 and (float)$cOperation->first()['amount'] >= $amount) ? $cOperation->first()['accountLabel'] : NULL;

	}

	/** Le compte de cette classe que les lignes portent, NULL quand elles n'en portent aucun ou plusieurs. */
	private static function getLabel(\Collection $cOperation, string $class): ?string {

		$labels = array_values(array_unique($cOperation
			->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $class))
			->getColumn('accountLabel')));

		return (count($labels) === 1) ? $labels[0] : NULL;

	}

	/** La taxe de la créance est-elle toute à ce compte ? */
	private static function isAccruedOn(\Collection $cOperationAccrued, string $class): bool {

		$cOperationVat = $cOperationAccrued->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_CLASS));

		return (
			$cOperationVat->notEmpty() and
			$cOperationVat->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $class) === FALSE)->empty()
		);

	}

	/**
	 * Les lignes de taxe de la pièce, selon le compte où la constatation a mis celle de la vente : le 44588 par le 44587, ou
	 * aucune quand elle est au 44587 ou que rien n'est taxé. NULL quand la pièce ne solderait pas ces comptes.
	 *
	 * @return list<array{string, string, float}>|null
	 */
	private static function getVatLines(array $accrued, \Collection $cOperationAdvance, float $vatAdvance, array $settlement): ?array {

		if($vatAdvance === 0.0 and $accrued['vat'] === 0.0) {
			return [];
		}

		if(self::isAccruedOn($accrued['cOperation'], \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS)) {
			return [];
		}

		if(self::isAccruedOn($accrued['cOperation'], \account\AccountSetting::VAT_SELL_PENDING_CLASS) === FALSE) {
			return NULL;
		}

		$pendingLabel = self::getLabel($accrued['cOperation'], \account\AccountSetting::VAT_SELL_PENDING_CLASS);
		$vatAdvanceLabel = self::getLabel($cOperationAdvance, \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS);

		if(
			$vatAdvance <= 0.0 or
			$pendingLabel === NULL or
			$vatAdvanceLabel === NULL or
			self::getOpen($pendingLabel, \journal\Operation::CREDIT, $accrued['vat'], $settlement) < $vatAdvance or
			self::getOpen($vatAdvanceLabel, \journal\Operation::DEBIT, $vatAdvance, $settlement) < $vatAdvance
		) {
			return NULL;
		}

		return [
			[$pendingLabel, \journal\Operation::DEBIT, $vatAdvance],
			[$vatAdvanceLabel, \journal\Operation::CREDIT, $vatAdvance],
		];

	}

	/**
	 * Ce qui reste ouvert d'un montant porté à ce compte au sens `$type`, une fois retiré ce que les règlements de la finale
	 * et les écritures passées à la main en ont soldé. Une écriture à la main ne dit pas ce qu'elle solde : elle compte dès
	 * qu'elle porte un des tiers, ou aucun, et le solde du compte ne la cacherait pas quand une autre avance y est ouverte.
	 *
	 * @param array{from: string, hashes: list<string>, thirdParties: list<int>} $settlement
	 */
	private static function getOpen(string $accountLabel, string $type, float $amount, array $settlement): float {

		$settled = ($settlement['hashes'] === []) ? 0.0 : -self::sum(
			\journal\Operation::model()
				->whereAccountLabel($accountLabel)
				->whereHash('IN', $settlement['hashes']),
			$type
		);

		$byHand = -self::sum(
			self::filterThirdParties(\journal\Operation::model(), $settlement['thirdParties'])
				->whereAccountLabel($accountLabel)
				->whereDate('>=', $settlement['from'])
				->whereIsOpening(FALSE)
				->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING)
				->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL)
				->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RETAINED),
			$type
		);

		return round($amount - $settled - max(0.0, $byHand), 2);

	}

	/** Le solde du compte au sens `$type` dans l'exercice, à-nouveaux compris. */
	private static function getBalance(string $accountLabel, string $type, \financialYear\FinancialYear $eFinancialYear, ?array $thirdParties = NULL): float {

		$mOperation = \journal\Operation::model();

		if($thirdParties !== NULL) {
			self::filterThirdParties($mOperation, $thirdParties);
		}

		return self::sum(
			$mOperation
				->whereAccountLabel($accountLabel)
				->whereFinancialYear($eFinancialYear),
			$type
		);

	}

	private static function filterThirdParties(\journal\OperationModel $mOperation, array $thirdParties): \journal\OperationModel {

		return $mOperation->or(
			fn() => $this->whereThirdParty(NULL),
			fn() => $this->whereThirdParty('IN', $thirdParties),
		);

	}

	/** Les lignes au sens `$type`, moins les autres. */
	private static function sum(\journal\OperationModel $mOperation, string $type): float {

		return round((float)$mOperation->getValue(new \Sql('SUM(IF(type = '.\journal\Operation::model()->format($type).', amount, -amount))', 'float')), 2);

	}

}
?>

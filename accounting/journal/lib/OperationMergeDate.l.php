<?php
namespace journal;

/**
 * Le regroupement d'un achat ou d'une vente avec son règlement enregistré à une autre date (`OperationMergeLib`). En
 * trésorerie, les créances et les dettes ne s'enregistrent qu'à la clôture (C. com., art. L123-25) : l'achat ou la vente
 * prend la date de son règlement, jamais l'inverse. À l'engagement, la facture et son règlement restent deux mouvements
 * (PCG, art. 1214-40), et aucune date ne change.
 */
class OperationMergeDateLib {

	/**
	 * Ce qui empêche l'achat ou la vente de prendre la date de son règlement, NULL quand rien ne l'empêche.
	 * `$arguments` reçoit ceux du message.
	 */
	public static function getRefusal(\Collection $cOperation, array &$arguments = []): ?string {

		[$cOperationPayment, $cOperationMoved] = self::split($cOperation);

		if($cOperation->contains(fn(Operation $eOperation) => $eOperation['financialYear']->isAccrualEnabled() === FALSE) === FALSE) {
			return self::getAccrualRefusal($cOperationPayment, $cOperationMoved);
		}

		if(count(array_unique($cOperation->getColumnCollection('financialYear')->getIds())) > 1) {
			return 'dateFinancialYear';
		}

		// De deux groupes à deux dates, aucun règlement ne donne aucune date, et deux règlements en donnent plusieurs
		if(count(array_unique($cOperationPayment->getColumn('date'))) !== 1) {
			$arguments = [count(array_unique($cOperationPayment->getColumn('hash')))];
			return 'dateTreasury';
		}

		$eOperationFixed = self::getFixedOperation($cOperationMoved);

		if($eOperationFixed->notEmpty()) {
			$arguments = [$eOperationFixed['accountLabel']];
			return 'dateAccount';
		}

		if(count(array_unique($cOperationMoved->getColumn('date'))) !== 1) {
			return 'dateGroup';
		}

		if($cOperation->contains(fn(Operation $eOperation) => $eOperation['lettering'] !== NULL)) {
			return 'dateLettering';
		}

		$date = $cOperationMoved->first()['date'];
		$paymentDate = $cOperationPayment->first()['date'];

		$lastValidation = self::getLastValidation($cOperation->first()['financialYear']);

		// Un choix, plus strict que le texte : le PCG (art. 1031-4) parle d'une période figée sans dire comment la reconnaître
		if($lastValidation !== NULL and $paymentDate <= $lastValidation) {
			$arguments = [$lastValidation, $paymentDate];
			return 'dateValidated';
		}

		return self::getVatRefusal($cOperationMoved, $date, $paymentDate, $arguments);

	}

	/**
	 * Ce que le regroupement change aux dates, `[]` quand toutes les écritures sont du même jour. L'achat ou la vente prend la
	 * date de la ligne de banque ou de caisse (`dateNew`), et sa date de règlement quand elle en a une autre, comme
	 * `OperationMergeLib::updatePayment()`. Une date de pièce vide prend celle du groupe, une pièce étant datée (PCG,
	 * art. 1032-2), et reste vide quand il en a plusieurs.
	 *
	 * @return array{}|array{cOperation: \Collection, date: string, dateNew: string, paymentDate: string, documentDate: ?string, isDocumentDateMissing: bool, vat: array}
	 */
	public static function getChange(\Collection $cOperation): array {

		if(count(array_unique($cOperation->getColumn('date'))) < 2) {
			return [];
		}

		[, $cOperationMoved] = self::split($cOperation);
		$eOperationTreasury = OperationMergeLib::getTreasuryLines($cOperation)->first();

		$date = $cOperationMoved->first()['date'];
		$dateNew = $eOperationTreasury['date'];

		$documentDates = array_values(array_unique(array_filter($cOperationMoved->getColumn('documentDate'))));

		return [
			'cOperation' => $cOperationMoved,
			'date' => $date,
			'dateNew' => $dateNew,
			'paymentDate' => $eOperationTreasury['paymentDate'] ?? $dateNew,
			'documentDate' => match(count($documentDates)) {
				0 => $date,
				1 => $documentDates[0],
				default => NULL,
			},
			'isDocumentDateMissing' => ($documentDates === []),
			'vat' => self::getVatChange($cOperationMoved, $date, $dateNew),
		];

	}

	/**
	 * Ce que la trace du regroupement garde des dates qu'il remplace, NULL quand aucune ne change. La survenance et la date de
	 * règlement peuvent différer d'une écriture à l'autre, et l'identifiant de chacune les donne.
	 */
	public static function getTrace(array $change): ?array {

		if($change === []) {
			return NULL;
		}

		return [
			'hash' => $change['cOperation']->first()['hash'],
			'from' => $change['date'],
			'to' => $change['dateNew'],
			'occurredAt' => $change['cOperation']->makeArray(fn(Operation $eOperation) => $eOperation['occurredAt'], preserveKeys: TRUE),
			'paymentDate' => $change['cOperation']->makeArray(fn(Operation $eOperation) => $eOperation['paymentDate'], preserveKeys: TRUE),
		];

	}

	/** Les lignes des groupes qui touchent la banque ou la caisse, puis celles des autres. */
	private static function split(\Collection $cOperation): array {

		$treasuryHashes = array_unique(OperationMergeLib::getTreasuryLines($cOperation)->getColumn('hash'));

		return [
			$cOperation->find(fn(Operation $eOperation) => in_array($eOperation['hash'], $treasuryHashes, TRUE)),
			$cOperation->find(fn(Operation $eOperation) => in_array($eOperation['hash'], $treasuryHashes, TRUE) === FALSE),
		];

	}

	/** À l'engagement, il manque la ligne du tiers à un achat, une vente ou une immobilisation. Ailleurs, aucun geste n'est sûr. */
	private static function getAccrualRefusal(\Collection $cOperationPayment, \Collection $cOperationMoved): string {

		$isInvoice = $cOperationMoved->contains(fn(Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [
			\account\AccountSetting::ASSET_GENERAL_CLASS, \account\AccountSetting::CHARGE_ACCOUNT_CLASS, \account\AccountSetting::PRODUCT_ACCOUNT_CLASS,
		]));

		return ($isInvoice and count(array_unique($cOperationPayment->getColumn('hash'))) === 1) ? 'dateAccrual' : 'date';

	}

	/**
	 * L'écriture qui ne peut pas prendre la date du règlement, vide quand toutes le peuvent. Un achat ou une vente est une
	 * charge ou un produit, et la TVA de sa facture : les comptes de la déclaration elle-même n'en font pas partie. Sans
	 * charge ni produit, c'est la première.
	 */
	private static function getFixedOperation(\Collection $cOperation): Operation {

		$isMain = fn(Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [
			\account\AccountSetting::CHARGE_ACCOUNT_CLASS, \account\AccountSetting::PRODUCT_ACCOUNT_CLASS,
		]);

		$isVat = fn(Operation $eOperation) => (
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [
				\account\AccountSetting::VAT_BUY_CLASS_PREFIX, \account\AccountSetting::VAT_SELL_CLASS_PREFIX, \account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS,
			]) and
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_CREDIT_CLASS) === FALSE
		);

		return $cOperation->find(
			fn(Operation $eOperation) => $isMain($eOperation) === FALSE and $isVat($eOperation) === FALSE,
			limit: 1,
			default: $cOperation->contains($isMain) ? new Operation() : $cOperation->first()
		);

	}

	/**
	 * Dans une même période de TVA qui n'est pas déposée, aucune case ne change et tout est admis. Entre deux périodes, seul
	 * un achat déjà facturé au jour du règlement peut passer de l'une à l'autre (`acceptPeriodChange()`).
	 *
	 * Deux dates du même mois sont dans la même période, même quand elle n'est pas connue, faute de régime ou de fréquence :
	 * `\vat\VatLib::getPeriods()` ne coupe un mois qu'à la borne d'un exercice ou au jour où la structure devient redevable,
	 * et ces deux cas sont refusés avant.
	 *
	 * Une structure qui n'a pas dit si elle est redevable peut l'être : elle a les mêmes refus, et répond d'abord.
	 */
	private static function getVatRefusal(\Collection $cOperation, string $date, string $paymentDate, array &$arguments): ?string {

		$from = min($date, $paymentDate);
		$to = max($date, $paymentDate);

		$eDeclaration = \vat\DeclarationLib::getDeclaredBetween($from, $to)->find(fn(\vat\Declaration $eDeclaration) => (
			($eDeclaration['from'] <= $date and $eDeclaration['to'] >= $date) or
			($eDeclaration['from'] <= $paymentDate and $eDeclaration['to'] >= $paymentDate)
		), limit: 1, default: new \vat\Declaration());

		if($eDeclaration->notEmpty()) {
			$arguments = [$eDeclaration['from'], $eDeclaration['to']];
			return 'dateVatDeclared';
		}

		$hasVat = \structure\ConfigurationLib::getConfigurationForDates(\structure\Structure::getConnected(), 'hasVat', [$from, $to]);

		// Une réponse qui ne vaut que pour l'une des deux dates : la déclaration peut commencer entre elles
		if($hasVat[$from] !== $hasVat[$to] and in_array(NULL, $hasVat, TRUE)) {
			return 'dateVatAnswer';
		}

		$isAnswered = ($hasVat[$from] !== NULL);

		if($isAnswered) {

			$hasVatPeriods = \structure\ConfigurationLib::getHasVatPeriods(\structure\Structure::getConnected(), $from, $to);

			if($hasVatPeriods === []) {
				return NULL;
			}

			if($hasVatPeriods !== [[$from, $to]]) {
				return 'dateVatChange';
			}

		}

		[$period, $paymentPeriod] = self::getPeriods($date, $paymentDate);

		if($period === $paymentPeriod and ($period !== [] or mb_substr($date, 0, 7) === mb_substr($paymentDate, 0, 7))) {
			return NULL;
		}

		$eDeclaration = self::getDeductingDeclaration($cOperation->first()['hash']);

		if($eDeclaration->notEmpty()) {
			$arguments = [$eDeclaration['from'], $eDeclaration['to']];
			return 'dateVatDeducted';
		}

		// Une période existe et ne peut pas être calculée : la taxe changerait de déclaration sans que la question l'annonce
		if(self::hasLimitInformation() and self::acceptPeriodChange($cOperation, $paymentDate)) {
			return NULL;
		}

		if($isAnswered === FALSE) {
			return 'dateVatAnswer';
		}

		if($period === [] or $paymentPeriod === []) {
			return self::getVatSettingsRefusal($cOperation->first()['financialYear'], $from, $arguments);
		}

		$arguments = [$date, $paymentDate];

		return 'dateVatPeriod';

	}

	/**
	 * Une date n'a pas de période : il manque le régime d'un exercice, ou les informations légales de la structure. Une année
	 * civile suit l'exercice qui contient son 1er janvier (`\vat\VatLib::getFinancialYearGoverning()`) : quand les exercices ne
	 * suivent pas l'année civile, le régime peut manquer à celui d'avant. `$from` est la première des deux dates.
	 */
	private static function getVatSettingsRefusal(\financialYear\FinancialYear $eFinancialYear, string $from, array &$arguments): string {

		$eFinancialYearGoverning = \vat\VatLib::getFinancialYearContaining(\financialYear\FinancialYearLib::getAll(), mb_substr($from, 0, 4).'-01-01');

		$eFinancialYearMissing = array_find(
			[$eFinancialYearGoverning, $eFinancialYear],
			fn(\financialYear\FinancialYear $e) => $e->notEmpty() and $e->hasVatSettings() === FALSE
		);

		if($eFinancialYearMissing === NULL) {
			$arguments = [$eFinancialYear];
			return 'dateVatSettings';
		}

		$arguments = [$eFinancialYearMissing];

		// Un exercice ne reçoit un régime que s'il est ouvert et redevable à une de ses bornes (`FinancialYear::acceptUpdateVat()`)
		if(\financialYear\FinancialYearLib::getHasVatByFinancialYear(\structure\Structure::getConnected(), $eFinancialYearMissing) === FALSE) {
			return 'dateVatMissing';
		}

		if($eFinancialYearMissing->isClosed() === FALSE) {
			return 'dateVatSettings';
		}

		return $eFinancialYearMissing->acceptReOpen() ? 'dateVatReopen' : 'dateVatMissing';

	}

	/**
	 * L'achat ou la vente peut-il changer de période de TVA ? Une taxe collectée peut être due dès la livraison (CGI, art. 269,
	 * 2, a ; repris au 1er janvier 2027 par CIBS, art. L214-2), et une vente sans taxe entre au taux 0 dans la déclaration,
	 * comme l'escompte accordé qui réduit sa base (`\vat\VatLib::getTurnoverOperations()`). Une déduction se fait au titre du
	 * mois où son droit naît, facture en main (CGI, art. 271, I, 3, et II, 2, a, encore applicables en 2027 ; CIBS, art. L224-2),
	 * et une taxe omise, encore plus tard (CGI, ann. II, art. 208, I). L'escompte obtenu réduit un achat (PCG, art. 1222-76) :
	 * sa taxe part avec celle de l'achat. Un achat sans taxe est admis : exonéré au compte 60, il change seulement de
	 * déclaration dans les achats en franchise (`\vat\RawLib::dutyFreePurchase()`), pas la taxe due.
	 */
	private static function acceptPeriodChange(\Collection $cOperation, string $paymentDate): bool {

		if(
			$cOperation->contains(fn(Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::CHARGE_ACCOUNT_CLASS)) === FALSE or
			$cOperation->contains(self::isSale(...))
		) {
			return FALSE;
		}

		$cOperationVat = $cOperation->find(fn(Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_CLASS));

		if($cOperationVat->empty()) {
			return TRUE;
		}

		// Une ligne sans date de pièce a celle du groupe, et un groupe qui n'en a aucune, celle de ses écritures
		$documentDates = array_filter($cOperation->getColumn('documentDate')) ?: $cOperation->getColumn('date');

		if(max($documentDates) > $paymentDate) {
			return FALSE;
		}

		// Au crédit, la taxe d'un avoir reste dans sa période, et l'escompte ne reprend pas plus que la taxe de l'achat
		return (
			$cOperationVat->contains(fn(Operation $eOperation) => (
				self::isDeductible($eOperation) === FALSE or
				($eOperation['type'] === Operation::CREDIT and self::isDiscount($eOperation['operation']) === FALSE)
			)) === FALSE and
			($cOperationVat->contains(fn(Operation $eOperation) => $eOperation['type'] === Operation::CREDIT) === FALSE or self::getDeductibleVat($cOperationVat) > 0.0)
		);

	}

	/** Une vente, l'escompte accordé qui la réduit, ou une ligne dont la règle déclare une taxe due. */
	private static function isSale(Operation $eOperation): bool {

		return (
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::CHARGE_ESCOMPTES_ACCOUNT_CLASS) or
			(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_ACCOUNT_CLASS) and self::isDiscount($eOperation) === FALSE) or
			in_array($eOperation['vatRule'], [Operation::VAT_STD_COLLECTED, Operation::VAT_AUTO_LIQUIDATION], TRUE)
		);

	}

	/** L'escompte obtenu. Sur une ligne de TVA, la question porte sur la ligne dont elle dépend, qui peut manquer. */
	private static function isDiscount(Operation $eOperation): bool {

		return (
			$eOperation->notEmpty() and
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_ESCOMPTES_ACCOUNT_CLASS)
		);

	}

	/** La TVA déductible d'un achat courant, hors immobilisation et hors acquisition intracommunautaire. */
	private static function isDeductible(Operation $eOperation): bool {

		return (
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT) and
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_DEDUCTIBLE_INTRACOM_CLASS) === FALSE
		);

	}

	/** La TVA déductible du groupe que la déclaration compte, moins celle que l'escompte obtenu reprend. */
	private static function getDeductibleVat(\Collection $cOperation): float {

		return round($cOperation->find(fn(Operation $eOperation) => self::isDeclared($eOperation) and self::isDeductible($eOperation))->sum(fn(Operation $eOperation) => ($eOperation['type'] === Operation::CREDIT) ? -1 * $eOperation['amount'] : $eOperation['amount']), 2);

	}

	/**
	 * La déclaration ne compte une ligne de TVA que si elle dépend d'une autre et si sa règle porte une taxe
	 * (`\vat\VatLib::getForCheck()`).
	 */
	private static function isDeclared(Operation $eOperation): bool {

		return (
			$eOperation['operation']->notEmpty() and
			in_array($eOperation['vatRule'], [Operation::VAT_STD, Operation::VAT_STD_COLLECTED, Operation::VAT_STD_DEDUCTIBLE, Operation::VAT_AUTO_LIQUIDATION], TRUE)
		);

	}

	/** La taxe déduite qui change de déclaration, `[]` quand il n'y en a pas ou que les périodes ne sont pas connues. */
	private static function getVatChange(\Collection $cOperation, string $date, string $paymentDate): array {

		$amount = self::getDeductibleVat($cOperation);

		if($amount === 0.0 or \structure\ConfigurationLib::getHasVatByDate(\structure\Structure::getConnected(), $paymentDate) === FALSE) {
			return [];
		}

		[$period, $paymentPeriod] = self::getPeriods($date, $paymentDate);

		if($period === [] or $paymentPeriod === [] or $period === $paymentPeriod) {
			return [];
		}

		return ['amount' => $amount, 'period' => $period, 'paymentPeriod' => $paymentPeriod];

	}

	/**
	 * La période de TVA de chaque date, en [premier jour, dernier jour], `[]` quand aucun exercice confirmé ne la donne ou
	 * que sa date limite ne peut pas être calculée. Une période déposée garde ses propres bornes, mais elle est refusée avant.
	 */
	private static function getPeriods(string $date, string $paymentDate): array {

		$periods = self::hasLimitInformation() ? \vat\VatLib::getAllPeriodForStructure(\structure\Structure::getConnected()) : [];

		return array_map(function(string $day) use($periods): array {

			$period = array_find($periods, fn(array $period) => $period['from'] <= $day and $period['to'] >= $day);

			return ($period === NULL) ? [] : [$period['from'], $period['to']];

		}, [$date, $paymentDate]);

	}

	/**
	 * La date limite d'une déclaration mensuelle ou trimestrielle est lue dans le nom, l'adresse et le SIRET de la structure
	 * (`\vat\VatLib::getPeriodLimit()`), et une période n'est pas calculée sans elle. La synthèse de l'exercice les demande.
	 */
	private static function hasLimitInformation(): bool {

		$eStructure = \structure\Structure::getConnected();

		// Une structure sans existence juridique n'a rien à donner pour `isLegalInfo()`, qui ne lit jamais le code postal
		if($eStructure->isLegalInfo() and $eStructure['legalName'] !== NULL and $eStructure['legalPostcode'] !== NULL) {
			return TRUE;
		}

		return (\financialYear\FinancialYearLib::getAll()->contains(fn(\financialYear\FinancialYear $eFinancialYear) => (
			$eFinancialYear->hasVatSettings() and
			$eFinancialYear['vatFrequency'] !== \financialYear\FinancialYear::ANNUALLY
		)) === FALSE);

	}

	/**
	 * La déclaration qui a déduit la taxe de la facture électronique de ce groupe, avant son règlement. Une déduction est
	 * opérée au titre du mois où le droit est né (CGI, art. 271, I, 3) : l'écriture ne quitte plus sa période.
	 */
	private static function getDeductingDeclaration(string $hash): \vat\Declaration {

		$cInvoicing = \invoicing\Invoicing::model()
			->select('id')
			->whereAccountingHash($hash)
			->getCollection();

		if($cInvoicing->empty()) {
			return new \vat\Declaration();
		}

		return \vat\DeclarationPurchase::model()
			->select(['declaration' => ['from', 'to']])
			->whereInvoicing('IN', $cInvoicing)
			->get()['declaration'] ?? new \vat\Declaration();

	}

	/** La dernière date qui a une écriture validée, NULL sans validation : la borne que le livre-journal affiche. */
	private static function getLastValidation(\financialYear\FinancialYear $eFinancialYear): ?string {

		return Operation::model()
			->select('date')
			->whereFinancialYear($eFinancialYear)
			->whereNumber('!=', NULL)
			->sort(['date' => SORT_DESC])
			->get()['date'] ?? NULL;

	}

}
?>

<?php
namespace vat;

/**
 * La TVA d'un achat inscrit au compte du fournisseur, quand un règlement passe à ce compte : elle attendait au 44586
 * ou au 44589, et devient déductible à proportion de ce qui est payé (CGI, art. 271, I, 2 et 3 ; au 1er janvier 2027,
 * CIBS, art. L222-2 ; CIBS, art. L224-2). Un règlement rejeté la remet en attente, et un avoir reprend ce qu'elle a de
 * trop une fois déduite (BOI-TVA-DED-40-10-20, § 80).
 *
 * Le règlement ne dit que le fournisseur et un montant. La pièce qu'il paie se lit sur le numéro que porte sa ligne,
 * sur la lettre qui les réunit, ou sur le justificatif rattaché à la fois au règlement et à la pièce, jamais sur
 * l'égalité de deux montants : sans cette lecture, ou quand elle désigne plusieurs pièces possibles, la TVA reste en
 * attente.
 *
 * Une facture électronique suivie par le module de facturation a déjà sa bascule (`preaccounting\FecLib`), que sa
 * déclaration peut avoir précédée (`DeclarationPurchaseLib`) : rien ne s'écrit ici pour elle.
 */
class SettlementLib {

	/** Les comptes par lesquels le fournisseur est payé : la banque, la caisse, une carte ou un autre moyen suivi dans un cahier. */
	const PAYMENT_CLASSES = ['51', \account\AccountSetting::CASH_ACCOUNT_CLASS];

	/** Les lettres du groupe où l'ouverture contre-passe l'écriture de clôture (`\financialYear\OpeningLib::getReversableData()`) */
	private const HASH_LETTERS_REVERSED = \journal\JournalSetting::HASH_LETTER_ACCRUAL.\journal\JournalSetting::HASH_LETTER_RETAINED;

	/** Les comptes d'un achat : une immobilisation ou une charge. */
	const PURCHASE_CLASSES = [(string)\account\AccountSetting::ASSET_GENERAL_CLASS, (string)\account\AccountSetting::CHARGE_ACCOUNT_CLASS];

	/**
	 * Écrit la bascule d'un groupe qui règle un fournisseur, dans ce groupe et à sa date. Tout se lit en base : le
	 * groupe est écrit, avec ses liens. Appelée dans la transaction qui l'écrit, et sans effet sur un groupe qui ne paie
	 * rien (getPaidRatio()), ou dont la TVA a déjà basculé. Celui d'un avoir, dont la TVA attend, reçoit la reprise de ce
	 * qui en est déjà déduit (getCreditFlips()).
	 *
	 * @param ?string $hashInvoice Le groupe de la pièce réglée, quand l'appelant le connaît
	 */
	public static function writeFlip(string $hash, ?string $hashInvoice = NULL): void {
		self::write($hash, $hashInvoice);
	}

	/**
	 * @param bool $isOpening L'exercice s'ouvre : sa date d'ouverture se pose après ses à-nouveaux
	 * @param ?array{hash: ?string, document: ?string} $lettered La pièce lettrée avec le règlement avant sa modification
	 * @param bool $isAssociate Le paiement par un associé compte (getPaidRatio())
	 * @param string[] $hashesNext Les règlements qui s'écrivent après celui-ci : ils n'ont encore rien payé
	 */
	private static function write(string $hash, ?string $hashInvoice = NULL, bool $isOpening = FALSE, ?array $lettered = NULL, bool $isAssociate = FALSE, array $hashesNext = []): void {

		$hasSupplier = \journal\Operation::model()
			->whereHash($hash)
			->whereIsOpening(FALSE)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
			->exists();

		if($hasSupplier === FALSE or \journal\OperationLib::isValidated([$hash])) {
			return;
		}

		$cOperation = \journal\OperationLib::getByHash($hash);

		if(self::isCredit($cOperation)) {

			$flips = self::getCreditFlips($cOperation, $hashesNext);
			$cOperationFlip = self::getFlips($cOperation);

			if($flips === NULL or self::isWritten($flips, $cOperationFlip)) {
				return;
			}

			if($cOperationFlip->notEmpty()) {
				\journal\OperationLib::deleteVatFlip($cOperationFlip);
			}

		} else if($cOperation->contains(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], PendingLib::WAITING_CLASSES))) {
			// Une pièce qui porte déjà une attente l'écrit ou la bascule elle-même
			return;
		} else {
			$flips = self::getNewFlips($cOperation, $hashInvoice, $isOpening, $lettered, $isAssociate, $hashesNext);
		}

		// Un plan peut ne pas avoir le 44552, que la structure n'a pas à ajouter pour enregistrer un rejet ou un avoir
		if(in_array(\account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS, array_column($flips, 'account'), TRUE)) {
			\account\AccountLib::getOrCreateFromGeneric(\account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS, \financialYear\FinancialYearLib::getById($cOperation->first()['financialYear']['id']));
		}

		$cashflowIds = self::getCashflowIds($cOperation);

		// Les deux lignes se compensent : une seule opération bancaire suffit à les rattacher
		$eCashflow = ($cashflowIds === []) ?
			new \bank\Cashflow() :
			\bank\CashflowLib::getByIds($cashflowIds, sort: ['date' => SORT_ASC, 'id' => SORT_ASC])->last();

		foreach($flips as $flip) {
			self::createFlip($flip, $eCashflow);
		}

	}

	/** Le groupe écrit porte-t-il déjà ces bascules ? Enregistré sans changement, un avoir garde ses lignes. */
	private static function isWritten(array $flips, \Collection $cOperationFlip): bool {

		$lines = array_merge(...array_map(fn(array $flip) => [
			[$flip['waiting'], ($flip['amount'] > 0.0) ? \journal\Operation::CREDIT : \journal\Operation::DEBIT, abs($flip['amount']), $flip['document'], $flip['eOperationSettled']['date']],
			[$flip['account'], ($flip['amount'] > 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT, abs($flip['amount']), $flip['document'], $flip['eOperationSettled']['date']],
		], $flips));

		$linesWritten = array_values($cOperationFlip->makeArray(fn(\journal\Operation $eOperation) => [
			$eOperation['accountNumber'], $eOperation['type'], (float)$eOperation['amount'], $eOperation['document'], $eOperation['date'],
		]));

		sort($lines);
		sort($linesWritten);

		return ($lines === $linesWritten);

	}

	/**
	 * Un avoir du fournisseur dont la TVA attend (isCredit()). Déjà au 44566, ou sans TVA, il n'a rien à reprendre.
	 */
	public static function isCreditNote(\Collection $cOperation): bool {
		return (self::isCredit($cOperation) and self::getWaitingLines($cOperation)->notEmpty());
	}

	/**
	 * Un avoir du fournisseur : sa dette est au débit, contre une charge ou une TVA qui attend, et rien ne la paie. Celui
	 * d'une écriture de clôture n'en est pas, son groupe est à la clôture.
	 */
	public static function isCredit(\Collection $cOperation): bool {

		$cOperationSupplier = self::getSupplierOperations($cOperation);

		if($cOperationSupplier->empty() or \journal\OperationLib::isAccrualHash($cOperationSupplier->first()['hash'])) {
			return FALSE;
		}

		return (
			self::getTotal($cOperationSupplier, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::DEBIT) > 0.0 and
			self::getPaidRatio($cOperation, isAssociate: TRUE) === 0.0 and
			(
				self::getWaitingLines($cOperation)->notEmpty() or
				$cOperation->contains(fn(\journal\Operation $eOperation) => (
					$eOperation['type'] === \journal\Operation::CREDIT and
					\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::PURCHASE_CLASSES)
				))
			)
		);

	}

	/** Les lignes où la TVA d'une pièce attend, sans la reprise ni la bascule que son groupe porte. */
	private static function getWaitingLines(\Collection $cOperation): \Collection {

		$flipIds = self::getFlips($cOperation)->getIds();

		return $cOperation->find(fn(\journal\Operation $eOperation) => (
			$eOperation['isOpening'] === FALSE and
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], PendingLib::WAITING_CLASSES) and
			in_array($eOperation['id'], $flipIds, TRUE) === FALSE
		));

	}

	/**
	 * La reprise d'un avoir, à sa date et dans son groupe. Il réduit d'abord la taxe qui attend encore ; ce qui dépasse est
	 * déjà déduit, et se reprend au 44552 sans attendre le remboursement, qui ne change plus rien (BOI-TVA-DED-40-10-20,
	 * § 80). Quand il solde la facture de son numéro, la taxe qui en restait bascule.
	 *
	 * @param string[] $hashesNext Les pièces qui s'écrivent après celle-ci
	 * @return ?array NULL quand la taxe de l'avoir ne se lit pas par taux : ce que le groupe porte reste
	 */
	private static function getCreditFlips(\Collection $cOperation, array $hashesNext): ?array {

		$cOperationSupplier = self::getSupplierOperations($cOperation)->find(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->notEmpty());

		if($cOperationSupplier->empty()) {
			return NULL;
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getById($cOperationSupplier->first()['financialYear']['id']);

		if($eFinancialYear->isAccrualEnabled() === FALSE) {
			return NULL;
		}

		self::lockSuppliers($cOperationSupplier->getColumnCollection('thirdParty')->getIds());

		$settlement = self::getReading($eFinancialYear, $cOperationSupplier->first()['hash'], $hashesNext);
		$flips = [];

		foreach($cOperationSupplier as $eOperation) {

			$eThirdParty = $eOperation['thirdParty'];
			$pieces = self::getPieces([[$eOperation['hash'], $eOperation['document']]], $eThirdParty, $settlement);
			$key = array_key_first($pieces);

			if($key === NULL or isset($flips[$eThirdParty['id'].' '.$key])) {
				continue;
			}

			$piecesScope = first(self::getScopes($pieces, $eThirdParty, $settlement))['pieces'];
			$flips[$eThirdParty['id'].' '.$key] = [];

			if(self::hasUnreadCredit([$piecesScope[$key]])) {
				return NULL;
			}

			$invoices = array_map(
				fn(array $piece) => ['paid' => 0.0, 'credit' => $piece['credit'] - $pieces[$key]['debt']] + $piece,
				array_filter($piecesScope, fn(array $piece) => self::isInvoiceOf($piece, $pieces[$key]))
			);

			if(count($invoices) === 1 and self::isSettled(first($invoices)) and self::isArrived(first($invoices), $eFinancialYear)) {
				foreach(self::getLimitedFlips($invoices, $eThirdParty, $settlement) as $flip) {
					$flips[$eThirdParty['id'].' '.$key][] = $flip + ['eThirdParty' => $eThirdParty, 'eOperationSettled' => $eOperation];
				}
			}

			$parts = self::getParts($piecesScope[$key]);

			$left = self::getWaitingByRate($piecesScope);

			foreach($parts as $part) {

				$vatRate = (string)$part['vatRate'];
				$amount = round(min(-$part['amount'], -($left[$vatRate] ?? 0.0)), 2);

				if($amount > 0.0) {
					$left[$vatRate] += $amount;
					$flips[$eThirdParty['id'].' '.$key][] = ['amount' => -$amount, 'account' => \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS] + $part + [
						'document' => $pieces[$key]['document'],
						'eThirdParty' => $eThirdParty,
						'eOperationSettled' => $eOperation,
					];
				}

			}

		}

		$flips = array_merge(...array_values($flips));

		return self::isCovered($flips, $settlement, []) ? $flips : [];

	}

	private static function isInvoiceOf(array $piece, array $creditNote): bool {
		return ($piece['debt'] > 0.0 and $piece['document'] !== NULL and self::foldDocument($piece['document']) === self::foldDocument($creditNote['document']));
	}

	/** L'attente de la pièce est-elle dans cet exercice ? Avant l'ouverture, elle ne bascule pas : writeOpeningFlips() l'écrit. */
	private static function isArrived(array $piece, \financialYear\FinancialYear $eFinancialYear): bool {
		return self::isCarried($piece['hash'], $piece['cOperation']->first()['financialYear'], $eFinancialYear, isOpening: FALSE);
	}

	/**
	 * De quoi lire les pièces d'un fournisseur (getPieces()) sans qu'un règlement les paie. Avant l'ouverture, l'attente de
	 * l'exercice précédent se lit déjà : un avoir la réduit, au lieu de reprendre une taxe que rien n'a déduite.
	 */
	private static function getReading(\financialYear\FinancialYear $eFinancialYear, string $hash = '', array $hashesNext = []): array {
		return ['hash' => $hash, 'eFinancialYear' => $eFinancialYear, 'isOpening' => TRUE, 'hashesNext' => $hashesNext];
	}

	/** Deux règlements du même fournisseur se suivent : le second lit la bascule du premier. */
	private static function lockSuppliers(array $thirdPartyIds): void {

		\thirdParty\ThirdParty::model()
			->select('id')
			->whereId('IN', $thirdPartyIds)
			->sort('id')
			->option('for-update')
			->getCollection();

	}

	/**
	 * Ce qu'un avoir laisse déduit en trop, que seule la structure peut corriger : son taux, qui ne se lit pas entre des
	 * factures de plusieurs taux, ou la facture qu'il réduit. Au numéro d'aucune, il s'est imputé sur l'attente d'une autre :
	 * au numéro d'une facture payée, dont l'attente ne le couvre pas, il en reprendrait davantage.
	 *
	 * @param \Collection $cOperation Les écritures que le geste vient d'enregistrer
	 * @return ?string Le message de succès de `journal\AlertUi`
	 */
	public static function getCreditAlert(\Collection $cOperation): ?string {

		$cOperationGroup = $cOperation->empty() ? $cOperation : \journal\OperationLib::getByHash($cOperation->first()['hash']);

		if(self::isCreditNote($cOperationGroup) === FALSE) {
			return NULL;
		}

		$eOperation = self::getSupplierOperations($cOperationGroup)->first();
		$eFinancialYear = \financialYear\FinancialYearLib::getById($eOperation['financialYear']['id']);

		if($eOperation['thirdParty']->empty() or $eFinancialYear->isAccrualEnabled() === FALSE) {
			return NULL;
		}

		$settlement = self::getReading($eFinancialYear, $eOperation['hash']);
		$pieces = self::getPieces([[$eOperation['hash'], $eOperation['document']]], $eOperation['thirdParty'], $settlement);

		if($pieces === []) {
			return NULL;
		}

		$piecesScope = first(self::getScopes($pieces, $eOperation['thirdParty'], $settlement))['pieces'];
		$creditNote = $piecesScope[array_key_first($pieces)];
		$deducted = array_filter(self::getDeductedByRate($piecesScope), fn(float $amount) => $amount > 0.0);

		if(array_any($piecesScope, fn(array $piece) => self::isInvoiceOf($piece, $creditNote))) {
			return ($deducted !== [] and self::hasUnreadCredit([$creditNote])) ? 'Operation::creditRateMissing' : NULL;
		}

		if($deducted !== [] and self::hasUnreadCredit([$creditNote])) {
			return 'Operation::creditRateMissing';
		}

		$credited = self::getCredited(self::getFlips($cOperationGroup));

		// Chaque facture avec les avoirs déjà à son numéro : getScopes() les compte à part d'un avoir que rien ne relie
		$piecesByDocument = [];

		foreach(array_diff_key(self::getWaitingPieces($settlement, $eOperation['thirdParty']) + $piecesScope, $pieces) as $key => $piece) {
			if($piece['document'] !== NULL) {
				$piecesByDocument[self::foldDocument($piece['document'])][$key] = $piece;
			}
		}

		foreach($piecesByDocument as $piecesInvoice) {

			$deductedInvoice = array_filter(self::getDeductedByRate($piecesInvoice), fn(float $amount) => $amount > 0.0);

			if($deductedInvoice === [] or array_all($piecesInvoice, fn(array $piece) => $piece['debt'] < 0.0)) {
				continue;
			}

			// À ce numéro, l'avoir prendrait le taux de la facture
			$piecesLinked = self::fillCreditRate($piecesInvoice + ['creditNote' => $creditNote]);

			if(self::hasUnreadCredit([$piecesLinked['creditNote']])) {
				return 'Operation::creditRateMissing';
			}

			$amounts = self::getWaitingByRate([$piecesLinked['creditNote']]);
			$waiting = self::getWaitingByRate(array_diff_key($piecesLinked, ['creditNote' => TRUE]));

			foreach(array_keys($deductedInvoice) as $vatRate) {
				if(round(-($amounts[$vatRate] ?? 0.0) - ($waiting[$vatRate] ?? 0.0), 2) > ($credited[$vatRate] ?? 0.0)) {
					return 'Operation::creditUnlinked';
				}
			}

		}

		return NULL;

	}

	/** Les bascules que doit écrire un groupe, avec les paramètres de write(), sans lire celles qu'il porte déjà. */
	private static function getNewFlips(\Collection $cOperation, ?string $hashInvoice, bool $isOpening, ?array $lettered, bool $isAssociate, array $hashesNext): array {

		$settlement = self::getSettlement($cOperation, $hashInvoice, $isOpening, $lettered, $isAssociate, $hashesNext);

		if($settlement === NULL) {
			return [];
		}

		self::lockSuppliers(array_keys($settlement['groups']));

		$flips = [];
		$paid = [];

		foreach($settlement['groups'] as ['eThirdParty' => $eThirdParty, 'cOperation' => $cOperationThirdParty]) {

			$pieces = self::getPaidPieces($cOperationThirdParty, $eThirdParty, $settlement);
			$paid += $pieces;

			foreach(self::getLimitedFlips($pieces, $eThirdParty, $settlement) as $flip) {
				$flips[] = $flip + [
					'eThirdParty' => $eThirdParty,
					'eOperationSettled' => $cOperationThirdParty->first(),
				];
			}

		}

		return self::isCovered($flips, $settlement, $paid) ? $flips : [];

	}

	/** Ce qu'un groupe règle, lu une fois pour toutes ses pièces. NULL quand il ne paie aucun fournisseur à l'engagement. */
	private static function getSettlement(\Collection $cOperation, ?string $hashInvoice = NULL, bool $isOpening = FALSE, ?array $lettered = NULL, bool $isAssociate = FALSE, array $hashesNext = []): ?array {

		$cOperationSettled = self::getSupplierOperations($cOperation);

		if($cOperationSettled->empty()) {
			return NULL;
		}

		$eOperationSettled = $cOperationSettled->first();
		$eFinancialYear = \financialYear\FinancialYearLib::getById($eOperationSettled['financialYear']['id']);
		$ratio = self::getPaidRatio($cOperation, $isAssociate);

		if($ratio === 0.0 or $eFinancialYear->isAccrualEnabled() === FALSE) {
			return NULL;
		}

		$cProof = self::getProofs($eOperationSettled['hash'], self::getCashflowIds($cOperation));
		$groups = self::groupByThirdParty($cOperationSettled, $cProof);

		if($groups === []) {
			return NULL;
		}

		return [
			'hash' => $eOperationSettled['hash'],
			'date' => $eOperationSettled['date'],
			'eFinancialYear' => $eFinancialYear,
			'isOpening' => $isOpening,
			'hashesNext' => $hashesNext,
			'ratio' => $ratio,
			'cProof' => $cProof,
			// Lus une fois : un parcours des justificatifs en cours s'arrêterait à une seconde lecture
			'proofIds' => $cProof->getIds(),
			'groups' => $groups,
			'hashInvoice' => $hashInvoice,
			'lettered' => self::getLettered($cOperationSettled) ?? $lettered,
			'lettering' => $eOperationSettled['lettering'],
		];

	}

	/**
	 * Les bascules des pièces d'un règlement, dans ce que les avoirs du fournisseur laissent. Un avoir a réduit l'attente :
	 * un paiement ne bascule pas plus que ce qui en reste. Il a pu reprendre une taxe déjà déduite : un rejet ne la reprend
	 * pas une seconde fois.
	 *
	 * @return list<array> getPieceFlips(), avec la clé de la pièce (`piece`) et son numéro
	 */
	private static function getLimitedFlips(array $pieces, \thirdParty\ThirdParty $eThirdParty, array $settlement): array {

		$flips = [];

		foreach($pieces as $key => $piece) {
			foreach(self::getPieceFlips($piece, $eThirdParty, $settlement, $pieces) as $flip) {
				$flips[] = $flip + ['piece' => $key, 'document' => $piece['document']];
			}
		}

		if(
			$flips === [] or
			(self::getCreditNotes($settlement, $eThirdParty) === [] and array_all($pieces, fn(array $piece) => $piece['debt'] > 0.0))
		) {
			return array_values(array_filter($flips, fn(array $flip) => $flip['amount'] !== 0.0));
		}

		foreach(self::getScopes($pieces, $eThirdParty, $settlement) as ['own' => $own, 'pieces' => $piecesScope, 'share' => $share]) {

			if(array_all($piecesScope, fn(array $piece) => $piece['debt'] > 0.0)) {
				continue;
			}

			// La taxe de l'avoir ne se répartit pas : rien n'est déduit tant que la structure n'en indique pas le taux
			if(self::hasUnreadCredit($piecesScope)) {

				$flips = array_filter($flips, fn(array $flip) => (isset($own[$flip['piece']]) === FALSE or $flip['isRejected']));
				continue;

			}

			$deductedByRate = self::getDeductedByRate($piecesScope);
			$dueByRate = self::getDueByRate($piecesScope);

			foreach(self::getWaitingByRate($piecesScope) as $vatRate => $waiting) {

				// Ce que les paiements rendent déductible, dans la limite de la taxe des factures nette des avoirs
				$deducted = $deductedByRate[$vatRate] ?? 0.0;
				$due = min($dueByRate[$vatRate] ?? 0.0, round($waiting + $deducted, 2));

				$flipsRate = array_filter($flips, fn(array $flip) => (isset($own[$flip['piece']]) and $flip['vatRate'] === (float)$vatRate));

				$rejected = self::setAmounts($flips, array_filter($flipsRate, fn(array $flip) => $flip['isRejected']), $deducted - $due);

				if($rejected > 0.0) {
					$flipsOther = self::getOtherRejections(array_diff_key($piecesScope, $own), (float)$vatRate, $deducted - $due - $rejected);
					$rejected += abs(array_sum(array_column($flipsOther, 'amount')));
					array_push($flips, ...$flipsOther);
				}

				self::setAmounts($flips, array_filter($flipsRate, fn(array $flip) => $flip['isRejected'] === FALSE), min($due - $deducted, $waiting * $share) + $rejected);

			}

		}

		return array_values(array_filter($flips, fn(array $flip) => $flip['amount'] !== 0.0));

	}

	/**
	 * Ce qu'un rejet reprend sur les autres factures du fournisseur, quand la sienne n'a plus assez : un avoir que rien ne
	 * relie avait réduit la bascule de l'une et retenu la reprise de l'autre.
	 */
	private static function getOtherRejections(array $pieces, float $vatRate, float $amount): array {

		$flips = [];
		$left = round($amount, 2);

		foreach($pieces as $key => $piece) {

			$parts = ($piece['debt'] > 0.0) ? self::getParts($piece) : [];
			$flipped = self::getFlippedByPart($piece, $parts) ?? [];

			foreach($parts as $keyPart => $part) {

				$reversed = min($left, $flipped[$keyPart] ?? 0.0);

				if($part['vatRate'] !== $vatRate or $part['isGoods'] or $reversed <= 0.0) {
					continue;
				}

				$left = round($left - $reversed, 2);
				$flips[] = ['amount' => -$reversed, 'account' => \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS] + $part + ['piece' => $key, 'document' => $piece['document']];

			}

		}

		return $flips;

	}

	/**
	 * Porte ces bascules à un total de `$total` : chacune garde d'abord ce qu'elle a, puis reçoit ce qui manque dans la
	 * limite de sa part. Rend le total atteint.
	 */
	private static function setAmounts(array &$flips, array $flipsSet, float $total): float {

		$left = max(0.0, round($total, 2));
		$amounts = [];

		foreach($flipsSet as $position => $flip) {
			$amounts[$position] = min(abs($flip['amount']), $left);
			$left = round($left - $amounts[$position], 2);
		}

		foreach($flipsSet as $position => $flip) {

			$added = max(0.0, min(round($flip['max'] - $amounts[$position], 2), $left));
			$left = round($left - $added, 2);
			$amounts[$position] = round($amounts[$position] + $added, 2);

			$flips[$position]['amount'] = $flip['isRejected'] ? 0.0 - $amounts[$position] : $amounts[$position];

		}

		return round(array_sum($amounts), 2);

	}

	/**
	 * Les pièces dont l'attente se compte ensemble, factures et avoirs. Un avoir au numéro d'une facture est à elle ; réglés
	 * ensemble, ils le sont aussi. Un avoir que rien ne relie réduit l'attente de toutes les autres pièces du fournisseur.
	 * Une facture sans numéro n'y est que pour son propre règlement : rien ne dit ce qui en est déjà payé.
	 *
	 * @param array $pieces Les pièces du règlement, ou l'avoir
	 * @return list<array{own: array, pieces: array, share: float}> `share` est la part du solde que le règlement paie, et `pieces` ce que rend fillCreditRate()
	 */
	private static function getScopes(array $pieces, \thirdParty\ThirdParty $eThirdParty, array $settlement): array {

		$piecesAll = $pieces + array_filter(self::getWaitingPieces($settlement, $eThirdParty), fn(array $piece) => (($piece['debt'] < 0.0) ? self::isWaiting($piece) : $piece['document'] !== NULL));
		$signs = [];

		foreach($piecesAll as $piece) {
			$signs[self::foldDocument($piece['document']) ?? ''][($piece['debt'] > 0.0) ? 'invoice' : 'credit'] = TRUE;
		}

		$getLink = function(array $piece) use($signs): string {
			$document = self::foldDocument($piece['document']) ?? '';
			return ($document !== '' and count($signs[$document]) === 2) ? $document : '';
		};

		$links = array_map($getLink, $piecesAll);

		if(count(array_unique(array_map(fn(array $piece) => ($piece['debt'] > 0.0), $pieces))) === 2) {

			$linksOwn = array_filter(array_intersect_key($links, $pieces));

			return [[
				'own' => $pieces,
				'pieces' => self::fillCreditRate($pieces + array_filter($piecesAll, fn(string $key) => in_array($links[$key], $linksOwn, TRUE), ARRAY_FILTER_USE_KEY)),
				'share' => first($pieces)['share'] ?? 1.0,
			]];

		}

		$scopes = [];

		foreach($pieces as $key => $piece) {
			$scopes[$links[$key]] ??= ['own' => [], 'pieces' => self::fillCreditRate(array_filter($piecesAll, fn(string $keyOther) => $links[$keyOther] === $links[$key], ARRAY_FILTER_USE_KEY)), 'share' => 1.0];
			$scopes[$links[$key]]['own'][$key] = $piece;
		}

		return array_values($scopes);

	}

	/**
	 * Donne le taux des factures aux avoirs qui les réduisent, quand elles n'en ont qu'un : getRates() le prend si l'avoir n'a
	 * pas le sien. Sous plusieurs taux, celui de l'avoir ne se devine pas.
	 */
	private static function fillCreditRate(array $pieces): array {

		if(array_all($pieces, fn(array $piece) => $piece['debt'] > 0.0)) {
			return $pieces;
		}

		$partsInvoice = array_map(self::getParts(...), array_filter($pieces, fn(array $piece) => $piece['debt'] > 0.0));
		$vatRates = array_unique(array_merge(...array_map(fn(array $parts) => array_column($parts, 'vatRate'), array_values($partsInvoice))));

		if(count($vatRates) !== 1 or in_array([], $partsInvoice, TRUE)) {
			return $pieces;
		}

		return array_map(fn(array $piece) => ($piece['debt'] < 0.0) ? ['vatRate' => first($vatRates)] + $piece : $piece, $pieces);

	}

	private static function isWaiting(array $piece): bool {
		return $piece['cOperation']->contains(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], PendingLib::WAITING_CLASSES));
	}

	/** Un avoir de ces pièces attend-il sous un taux qui ne se lit pas ? */
	private static function hasUnreadCredit(array $pieces): bool {
		return array_any($pieces, fn(array $piece) => ($piece['debt'] < 0.0 and self::isWaiting($piece) and self::getParts($piece) === []));
	}

	/** Ce qui attend encore de ces pièces, par taux : leur taxe, celle des avoirs en moins, sans ce qui en est déduit. */
	private static function getWaitingByRate(array $pieces): array {

		$waiting = [];

		foreach($pieces as $piece) {
			foreach(self::getParts($piece) as $part) {
				$vatRate = (string)$part['vatRate'];
				$waiting[$vatRate] = round(($waiting[$vatRate] ?? 0.0) + $part['amount'], 2);
			}
		}

		foreach(self::getDeductedByRate($pieces) as $vatRate => $amount) {
			$waiting[$vatRate] = round(($waiting[$vatRate] ?? 0.0) - $amount, 2);
		}

		return $waiting;

	}

	/** Ce qui est déduit de ces pièces, par taux : les bascules, moins les rejets et les reprises des avoirs. */
	private static function getDeductedByRate(array $pieces): array {

		$deducted = [];

		$add = function(string $vatRate, float $amount) use(&$deducted): void {
			$deducted[$vatRate] = round(($deducted[$vatRate] ?? 0.0) + $amount, 2);
		};

		foreach($pieces as $piece) {

			foreach($piece['flipped'] as $key => $amount) {
				$add(explode(' ', $key)[1], $amount);
			}

			foreach([$piece['reversed'], $piece['credited']] as $amounts) {
				foreach($amounts as $vatRate => $amount) {
					$add((string)$vatRate, -$amount);
				}
			}

		}

		return $deducted;

	}

	/** Ce que les paiements des factures rendent déductible, par taux, avoirs non déduits. La déduction d'un bien reste acquise. */
	private static function getDueByRate(array $pieces): array {

		$due = [];

		foreach($pieces as $piece) {

			if($piece['debt'] < 0.0) {
				continue;
			}

			$parts = self::getParts($piece);
			$flipped = self::getFlippedByPart($piece, $parts) ?? [];

			foreach($parts as $key => $part) {

				$amount = self::getDue($piece, $part);
				$vatRate = (string)$part['vatRate'];

				$due[$vatRate] = round(($due[$vatRate] ?? 0.0) + ($part['isGoods'] ? max($amount, $flipped[$key] ?? 0.0) : $amount), 2);

			}

		}

		return $due;

	}

	/** La taxe d'une part au prorata de tout ce qui est payé de sa pièce, règlement en cours compris, et entière une fois la dette soldée. */
	private static function getDue(array $piece, array $part): float {

		if(self::isSettled($piece) and $piece['isContested'] === FALSE) {
			return $part['amount'];
		}

		if($piece['isSettledOnly']) {
			return self::getDueWithoutProof($piece)[$part['account'].' '.$part['vatRate']] ?? 0.0;
		}

		if($piece['invoices'] !== []) {
			return self::getDueByInvoices($piece)[$part['account'].' '.$part['vatRate']] ?? 0.0;
		}

		return round($part['amount'] * self::getRatio($piece), 2);

	}

	/**
	 * La taxe que rendent déductible les paiements d'un numéro qui réunit plusieurs factures (getInvoices()), quand tout n'est
	 * pas payé. Un paiement est celui des factures de ses justificatifs, sinon des seules dont il fait le total : elles
	 * apportent leur taxe. Aucun texte ne pose cette lecture du total, déduite de ce que la taxe suit le paiement (CGI,
	 * art. 271, I, 2). Quand il fait le total d'une facture et aussi celui de deux autres, d'une autre taxe, rien n'est déduit
	 * de plus avant le solde du numéro, sauf si la taxe est la même part de chacune, au même compte et au même taux : le
	 * partiel la donne alors, quelle que soit la facture.
	 *
	 * @return array<string, float> Par compte et par taux, comme getParts()
	 */
	private static function getDueByInvoices(array $piece): array {

		$parts = self::getParts($piece);
		$flipped = (self::getFlippedByPart($piece, $parts) ?? []) + array_fill_keys(array_keys($parts), 0.0);
		$paid = $piece['paid'] ?? 0.0;

		if($paid === 0.0) {
			return self::isPaidEnough($piece, $flipped) ? $flipped : self::getDueBySettlements($piece);
		}

		if($paid < 0.0) {

			// Ce que les factures encore payées après le rejet laissent déduit
			$left = array_filter(self::getPaidInvoices($piece['invoices']), fn(array $invoices) => $invoices['debt'] === round($piece['paidBefore'] + $paid, 2));
			$vats = array_values(array_unique(array_column($left, 'vat'), SORT_REGULAR));

			if(count($vats) === 1) {
				return self::getKept($flipped, $vats[0]);
			}

			// Rien ne dit quelles factures restent payées : toute la taxe est reprise, et déduite de nouveau au solde du numéro
			return self::isEvenlyTaxed($piece) ? self::getDueByRatio($piece, $parts) : array_fill_keys(array_keys($parts), 0.0);

		}

		$added = self::getAddedByInvoice($piece, $flipped, $paid);

		if($added !== NULL) {

			foreach($added as $key => $amount) {
				$flipped[$key] = round($flipped[$key] + $amount, 2);
			}

			return $flipped;

		}

		return self::isEvenlyTaxed($piece) ? self::getDueByRatio($piece, $parts) : $flipped;

	}

	/**
	 * Ce qui reste déduit d'un numéro dont un justificatif manque, quand tout n'est pas payé. Un paiement n'ajoute rien. Après
	 * une suppression, la déduction reste si le reste payé y suffit. Sinon, et après un rejet, il ne reste que la taxe des
	 * factures dont le reste payé fait le total, si elle est la même dans tous les cas.
	 *
	 * @return array<string, float> Par compte et par taux, comme getParts()
	 */
	private static function getDueWithoutProof(array $piece): array {

		$flipped = self::getFlippedByPart($piece, self::getParts($piece)) ?? [];
		$paid = $piece['paid'] ?? 0.0;

		if($paid > 0.0) {
			return $flipped;
		}

		$invoices = array_map(fn(array $invoice) => ['debt' => $invoice['debt'], 'vat' => ['all' => $invoice['waiting']]], self::getAccruedAmounts($piece));

		// Un avoir à ce numéro : ce que le reste payé permet de déduire ne se lit pas
		if(array_any($invoices, fn(array $invoice) => $invoice['debt'] <= 0.0)) {
			return [];
		}

		if($paid === 0.0 and self::isPaidEnough(['invoices' => $invoices] + $piece, ['all' => array_sum($flipped)])) {
			return $flipped;
		}

		$settled = array_filter(self::getPaidInvoices($invoices), fn(array $set) => $set['debt'] === round($piece['paidBefore'] + $paid, 2));
		$vats = array_values(array_unique(array_map(fn(array $set) => $set['vat']['all'] ?? 0.0, $settled)));

		return (count($vats) === 1) ? self::getKept($flipped, ['all' => $vats[0]]) : [];

	}

	/** Ce qui est gardé d'une déduction quand il n'est plus dû que cette taxe : à son taux d'abord, puis aux taux où elle a été déduite. */
	private static function getKept(array $flipped, array $vat): array {

		$kept = array_map(fn(string $key) => min($flipped[$key], $vat[$key] ?? 0.0), array_combine(array_keys($flipped), array_keys($flipped)));
		$left = round(array_sum($vat) - array_sum($kept), 2);

		foreach($flipped as $key => $amount) {

			$added = min(round($amount - $kept[$key], 2), $left);

			$kept[$key] = round($kept[$key] + $added, 2);
			$left = round($left - $added, 2);

		}

		return $kept;

	}

	private static function getDueByRatio(array $piece, array $parts): array {
		return array_map(fn(array $part) => round($part['amount'] * self::getRatio($piece), 2), $parts);
	}

	/**
	 * La taxe des factures que paie ce règlement, NULL quand rien ne les désigne : ce qui précède doit être le paiement de
	 * factures entières, dont la taxe est déduite.
	 *
	 * @return ?array<string, float>
	 */
	private static function getAddedByInvoice(array $piece, array $flipped, float $paid): ?array {

		$added = [];

		foreach(self::getPaidInvoices($piece['invoices']) as $settled) {

			if($settled['debt'] !== $piece['paidBefore'] or array_any($flipped, fn(float $amount, string $key) => ($settled['vat'][$key] ?? 0.0) !== $amount)) {
				continue;
			}

			$invoices = array_diff_key($piece['invoices'], array_flip($settled['keys']));
			$invoicesProof = array_filter($invoices, fn(array $invoice) => array_intersect($invoice['proofIds'], $piece['proofIds']) !== []);

			// Le justificatif désigne la facture, même payée en partie
			if(count($invoicesProof) === 1 and $paid < first($invoicesProof)['debt']) {
				$added[] = array_map(fn(float $amount) => round($amount * $paid / first($invoicesProof)['debt'], 2), first($invoicesProof)['vat']);
				continue;
			}

			foreach(self::getPaidInvoices($invoicesProof ?: $invoices) as $paidNow) {
				if($paidNow['debt'] === $paid) {
					$added[] = $paidNow['vat'];
				}
			}

		}

		$added = array_values(array_unique($added, SORT_REGULAR));

		return (count($added) === 1) ? $added[0] : NULL;

	}

	/**
	 * Ce qui est payé suffit-il à cette déduction ? Un même euro ne paie pas deux factures : il faut des factures entières et,
	 * avec le reste, une part d'une autre. Un centime d'arrondi par facture n'est pas une déduction de trop.
	 */
	private static function isPaidEnough(array $piece, array $flipped): bool {

		$rounding = 0.01 * count($piece['invoices']);

		foreach(self::getPaidInvoices($piece['invoices']) as $settled) {

			$left = round($piece['paidBefore'] - $settled['debt'], 2);

			if($left < 0.0) {
				continue;
			}

			$others = array_diff_key($piece['invoices'], array_flip($settled['keys'])) ?: [['debt' => 1.0, 'vat' => []]];

			if(array_any($others, fn(array $other) => array_all($flipped, fn(float $amount, string $key) => (
				$amount <= ($settled['vat'][$key] ?? 0.0) + ($other['vat'][$key] ?? 0.0) * min(1.0, $left / $other['debt']) + $rounding
			)))) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * La taxe que rendent déductible les règlements du numéro, comptés de nouveau un par un dans leur ordre.
	 *
	 * @return array<string, float> Par compte et par taux, comme getParts()
	 */
	private static function getDueBySettlements(array $piece): array {

		$parts = self::getPartsOfInvoices($piece['invoices']);
		$due = array_fill_keys(array_keys($parts), 0.0);
		$paidBefore = 0.0;

		$payments = array_filter($piece['payments'], fn(array $payment) => $payment['paid'] !== 0.0);
		uasort($payments, fn(array $a, array $b) => [$a['date'], $a['paid'] < 0.0] <=> [$b['date'], $b['paid'] < 0.0]);

		foreach($payments as $hash => ['paid' => $paid]) {

			$proofIds = self::getProofs($hash, self::getCashflowIds(\journal\OperationLib::getByHash($hash)))->getIds();
			$pieceSettled = ['paidBefore' => $paidBefore, 'paid' => $paid, 'flipped' => $due, 'reversed' => [], 'proofIds' => $proofIds] + $piece;

			$due = array_map(fn(array $part) => self::getDue($pieceSettled, $part), $parts);
			$paidBefore = round($paidBefore + $paid, 2);

		}

		return $due;

	}

	/** La taxe est-elle, au centime, la même part de chaque facture, au même compte et au même taux ? */
	private static function isEvenlyTaxed(array $piece): bool {

		$parts = self::getParts($piece);

		if(count($parts) !== 1) {
			return FALSE;
		}

		$ratio = first($parts)['amount'] / $piece['debt'];

		return array_all($piece['invoices'], fn(array $invoice) => (abs(array_sum($invoice['vat']) - $invoice['debt'] * $ratio) < 0.011));

	}

	/**
	 * Tous les ensembles de ces factures, le vide compris. Au-delà de dix, aucun : la taxe attend le solde du numéro.
	 *
	 * @return list<array{keys: list<int>, debt: float, vat: array<string, float>}>
	 */
	private static function getPaidInvoices(array $invoices): array {

		if(count($invoices) > 10) {
			return [];
		}

		$sets = [['keys' => [], 'debt' => 0.0, 'vat' => []]];

		foreach($invoices as $key => $invoice) {
			foreach($sets as $set) {

				$set['keys'][] = $key;
				$set['debt'] = round($set['debt'] + $invoice['debt'], 2);

				foreach($invoice['vat'] as $keyPart => $amount) {
					$set['vat'][$keyPart] = round(($set['vat'][$keyPart] ?? 0.0) + $amount, 2);
				}

				ksort($set['vat']);
				$sets[] = $set;

			}
		}

		return $sets;

	}

	private static function getRatio(array $piece): float {
		return max(0.0, ($piece['paidBefore'] + ($piece['paid'] ?? 0.0)) / $piece['debt']);
	}

	/** Ce qui est payé de la pièce et les avoirs à son numéro couvrent-ils sa dette ? */
	private static function isSettled(array $piece): bool {
		return (abs($piece['debt']) * (1 - self::getRatio($piece)) <= $piece['paidGap'] + $piece['credit'] + 0.001);
	}

	/** Ce qu'un groupe paie à ses fournisseurs, négatif pour un rejet ou un remboursement, nul pour une facture ou un avoir. */
	private static function getPaid(\Collection $cOperation): float {
		return round(self::getTotal(self::getSupplierOperations($cOperation), \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::DEBIT) * self::getPaidRatio($cOperation, isAssociate: TRUE), 2);
	}

	/** Les lignes par lesquelles un groupe règle un fournisseur. */
	private static function getSupplierOperations(\Collection $cOperation): \Collection {

		return $cOperation->find(fn(\journal\Operation $eOperation) => (
			$eOperation['isOpening'] === FALSE and
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES)
		));

	}

	/**
	 * La pièce que le lettrage réunit au règlement, seule à seul : deux lignes du même compte et du même fournisseur, en
	 * sens contraires. À plus de deux, la lettre ne dit pas ce que chaque règlement paie. Un à-nouveau n'est pas la
	 * pièce : son numéro la retrouve. Un rejet est lettré avec le règlement rejeté, dont la bascule dit la pièce.
	 *
	 * @return ?array{hash: ?string, document: ?string}
	 */
	private static function getLettered(\Collection $cOperationSettled): ?array {

		$eOperationSettled = $cOperationSettled->first();

		if($cOperationSettled->count() !== 1 or $eOperationSettled['lettering'] === NULL or $eOperationSettled['thirdParty']->empty()) {
			return NULL;
		}

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'document', 'type', 'isOpening', 'thirdParty'])
			->whereFinancialYear($eOperationSettled['financialYear'])
			->whereLettering($eOperationSettled['lettering'])
			->whereAccountLabel($eOperationSettled['accountLabel'])
			->whereId('!=', $eOperationSettled['id'])
			->getCollection();

		$eOperation = $cOperation->first();

		if(
			$cOperation->count() !== 1 or
			$eOperation['isOpening'] or
			$eOperation['type'] === $eOperationSettled['type'] or
			$eOperation['thirdParty']->is($eOperationSettled['thirdParty']) === FALSE
		) {
			return NULL;
		}

		$cOperationFlip = self::getFlips(self::getGroups([$eOperation['hash']])[$eOperation['hash']]);
		$documents = array_values(array_unique($cOperationFlip->getColumn('document')));

		return match(count($documents)) {
			0 => ['hash' => $eOperation['hash'], 'document' => $eOperation['document']],
			1 => ['hash' => NULL, 'document' => $documents[0]],
			default => NULL,
		};

	}

	/**
	 * Les règlements passés dans l'exercice avant son ouverture : la dette et la TVA qu'ils paient n'y arrivent qu'avec
	 * les à-nouveaux. Seuls comptent ceux des fournisseurs qui en ont un, par la banque ou la caisse.
	 */
	public static function writeOpeningFlips(\financialYear\FinancialYear $eFinancialYear): void {

		$getOpening = fn(array $classes) => \journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(TRUE)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition($classes));

		if($getOpening(PendingLib::WAITING_CLASSES)->exists() === FALSE) {
			return;
		}

		$thirdPartyIds = $getOpening(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES)
			->select('thirdParty')
			->whereThirdParty('!=', NULL)
			->group('thirdParty')
			->getColumn('thirdParty')
			->getIds();

		$hashes = \journal\Operation::model()
			->select(['hash', 'date' => new \Sql('MIN(date)')])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(FALSE)
			->whereNumber(NULL)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
			// Une ligne de caisse peut n'avoir de fournisseur que sur son justificatif
			->or(
				fn() => $this->whereThirdParty(NULL),
				fn() => $this->whereThirdParty('IN', $thirdPartyIds),
			)
			->whereHash('IN', new \journal\OperationModel()
				->select('hash')
				->whereFinancialYear($eFinancialYear)
				->whereIsOpening(FALSE)
				->whereHash('!=', NULL)
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition(self::PAYMENT_CLASSES))
				->getSql())
			->group('hash')
			->sort(['date' => SORT_ASC, 'hash' => SORT_ASC])
			->getColumn('hash');

		foreach($hashes as $position => $hash) {
			self::write($hash, isOpening: TRUE, hashesNext: array_slice($hashes, $position + 1));
		}

	}

	/**
	 * Ce que règle un groupe, pour savoir après une modification s'il règle encore la même chose. À lire avant que la
	 * modification retire la lettre, qui désigne la pièce. NULL pour un règlement du module de facturation, qui tient sa
	 * bascule.
	 *
	 * @return ?array{hash: string, lines: list<array>, values: list<array>, lettered: ?array, pieces: array, debt: list<array>, suppliers: array}
	 */
	public static function getSettled(string $hash): ?array {

		$isInvoicing = \payment\Payment::model()
			->whereStructure(\structure\Structure::getConnected())
			->whereAccountingHash($hash)
			->exists();

		if($isInvoicing) {
			return NULL;
		}

		$cOperation = \journal\OperationLib::getByHash($hash);

		return self::readSettled(self::getSupplierOperations($cOperation)) + [
			'hash' => $hash,
			'pieces' => self::getFlippedPieces($hash),
			'debt' => self::getDebtLines($cOperation),
			'suppliers' => self::getSuppliers($cOperation),
		];

	}

	/** Les lignes d'une facture ou d'un avoir dont la TVA attend, vide pour un règlement. */
	private static function getDebtLines(\Collection $cOperation): array {

		if(self::getWaitingLines($cOperation)->empty() and self::isCredit($cOperation) === FALSE) {
			return [];
		}

		$flipIds = self::getFlips($cOperation)->getIds();

		$lines = $cOperation
			->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $flipIds, TRUE) === FALSE)
			->makeArray(fn(\journal\Operation $eOperation) => [
				$eOperation['accountLabel'], $eOperation['type'], (float)$eOperation['amount'], (float)$eOperation['vatRate'], $eOperation['date'], $eOperation['document'],
				$eOperation['thirdParty']->empty() ? NULL : $eOperation['thirdParty']['id'],
			]);

		sort($lines);

		return $lines;

	}

	/**
	 * Les fournisseurs d'un groupe, dont un avoir peut avoir borné une bascule ou repris une déduction, et les numéros qu'il porte.
	 *
	 * @return array<int, array{eThirdParty: \thirdParty\ThirdParty, eFinancialYear: \financialYear\FinancialYear, isCreditNote: bool, documents: string[]}>
	 */
	private static function getSuppliers(\Collection $cOperation): array {

		$suppliers = [];

		foreach(self::getSupplierOperations($cOperation) as $eOperation) {

			if($eOperation['thirdParty']->notEmpty()) {
				$suppliers[$eOperation['thirdParty']['id']] ??= [
					'eThirdParty' => $eOperation['thirdParty'],
					'eFinancialYear' => \financialYear\FinancialYearLib::getById($eOperation['financialYear']['id']),
					'isCreditNote' => self::isCredit($cOperation),
					'documents' => array_values(array_unique(array_filter($cOperation->getColumn('document')))),
				];
			}

		}

		return $suppliers;

	}

	private static function readSettled(\Collection $cOperationSettled): array {

		$lines = [];
		$values = [];

		foreach($cOperationSettled as $eOperation) {
			$lines[] = [
				$eOperation['accountLabel'],
				$eOperation['thirdParty']->empty() ? NULL : $eOperation['thirdParty']['id'],
				$eOperation['document'],
				$eOperation['type'],
			];
			$values[] = [$eOperation['date'], (float)$eOperation['amount']];
		}

		array_multisort($lines, $values);

		return ['lines' => $lines, 'values' => $values, 'lettered' => ($lines === []) ? NULL : self::getLettered($cOperationSettled)];

	}

	/** getSettled() de chaque groupe au compte d'un fournisseur, sans lire les autres. */
	public static function getSettledByHash(array $hashes): array {

		if($hashes === []) {
			return [];
		}

		$hashesSupplier = \journal\Operation::model()
			->select('hash')
			->whereHash('IN', $hashes)
			->whereIsOpening(FALSE)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
			->group('hash')
			->getColumn('hash');

		return array_combine($hashesSupplier, array_map(self::getSettled(...), $hashesSupplier));

	}

	/**
	 * Les bascules des règlements modifiés ensemble, dans la transaction de la modification. Toutes s'effacent avant que la
	 * première se réécrive : un rejet lirait sinon celle, périmée, du règlement qui l'accompagne. Rend ce qui refuse la
	 * modification : l'appelant annule alors tout.
	 *
	 * @param array<string, ?array> $settledByHash Ce que chaque groupe réglait avant (getSettled()), sous son hash d'après
	 * @return ?array{document: string, reason: string} getRefusal() ou getLockedRefusal()
	 */
	public static function updateFlips(array $settledByHash): ?array {

		$settledByHash = array_filter($settledByHash, fn(?array $settled) => $settled !== NULL);

		$rewrites = [];
		$pieces = [];
		$hashes = [];
		$restored = [];
		$suppliers = [];
		$documents = [];

		foreach($settledByHash as $hash => $settledBefore) {

			$rewrite = self::deleteFlip($hash, $settledBefore);
			$pieces += $settledBefore['pieces'];
			$hashes[$settledBefore['hash']] = $hash;

			if($rewrite !== NULL) {
				$rewrites[] = $rewrite;
				$restored += self::getRestored($settledBefore['pieces'], $settledBefore['hash']);
			}

			$cOperation = self::getGroups([$hash])[$hash] ?? new \Collection();

			if($rewrite !== NULL or self::getDebtLines($cOperation) !== $settledBefore['debt']) {
				$suppliers = array_replace($suppliers, self::getSuppliers($cOperation), array_filter($settledBefore['suppliers'], fn(array $supplier) => $supplier['isCreditNote']));
				$suppliers += $settledBefore['suppliers'];
				$documents = array_merge($documents, ...array_column([...$settledBefore['suppliers'], ...$suppliers], 'documents'));
			}

		}

		$suppliers = array_map(fn(array $supplier) => ['documents' => array_values(array_unique($documents))] + $supplier, $suppliers);

		$restored = array_diff_key($restored, $hashes);

		self::rewriteFlips($restored, $rewrites, $suppliers);

		return self::getRefusal($pieces, $hashes) ?? self::getLockedRefusal($restored, []);

	}

	/**
	 * Un rejet supprimé rend leur bascule aux règlements qu'il reprenait. La facture a pu changer depuis, être payée ou
	 * ressaisie autrement : leur TVA se compte de nouveau, comme celle d'un règlement modifié. Les avoirs du fournisseur se
	 * comptent de nouveau aussi, quelle que soit la pièce supprimée.
	 *
	 * @param array{restored: array, suppliers: array} $restorable getRestoredByDeletion(), lu avant la suppression
	 */
	public static function restoreFlips(array $restorable): void {
		self::rewriteFlips($restorable['restored'], [], $restorable['suppliers']);
	}

	/**
	 * Ce que les factures que ces règlements paient ont de déduit au-delà des paiements, à lire avant de les supprimer ou de les modifier.
	 *
	 * @param string[] $hashes
	 * @return array{suppliers: array, excesses: array} De quoi le relire après (getNewExcesses())
	 */
	public static function readExcesses(array $hashes): array {

		$suppliers = [];

		foreach(array_filter(self::getGroups($hashes), fn(\Collection $cOperation) => self::getPaid($cOperation) !== 0.0) as $cOperation) {
			foreach(self::getSuppliers($cOperation) as $id => $supplier) {
				$suppliers[$id] = ['documents' => array_values(array_unique([...$supplier['documents'], ...$suppliers[$id]['documents'] ?? []]))] + $supplier;
			}
		}

		// Seul un règlement figé garde une déduction que le geste rend trop forte, les autres se réécrivent
		$suppliers = array_filter($suppliers, function(array $supplier) use($hashes): bool {

			if($supplier['documents'] === [] or $supplier['eFinancialYear']->isAccrualEnabled() === FALSE) {
				return FALSE;
			}

			$hashesOther = array_diff(self::getHashesByDocument($supplier['documents'], $supplier['eThirdParty'], '', lock: FALSE), $hashes);

			return ($hashesOther !== [] and self::isLocked(\journal\OperationLib::getByHashes($hashesOther)));

		});

		return ['suppliers' => $suppliers, 'excesses' => self::getExcesses($suppliers)];

	}

	/**
	 * Les factures dont la déduction dépasse davantage les paiements qu'avant le geste.
	 *
	 * @param array{suppliers: array, excesses: array} $before readExcesses()
	 * @return list<array{document: string, amount: float}>
	 */
	public static function getNewExcesses(array $before): array {
		return array_values(array_filter(
			self::getExcesses($before['suppliers']),
			fn(array $excess, string $key) => $excess['amount'] > ($before['excesses'][$key]['amount'] ?? 0.0),
			ARRAY_FILTER_USE_BOTH
		));
	}

	/** Par facture, la TVA déduite au-delà des paiements, avoirs déduits. La déduction d'un bien reste acquise. */
	private static function getExcesses(array $suppliers): array {

		$excesses = [];

		foreach($suppliers as ['eThirdParty' => $eThirdParty, 'eFinancialYear' => $eFinancialYear, 'documents' => $documents]) {

			// Sans l'attente de l'exercice précédent : avant l'ouverture, ses factures n'ont pas encore les bascules des règlements
			// et des rejets de celui-ci, et l'ouverture reprend d'elle-même l'écart qui se lirait (writeOpeningFlips())
			$settlement = ['isOpening' => FALSE] + self::getReading($eFinancialYear);
			$references = array_merge(...array_map(fn(string $document) => array_map(fn(string $hash) => [$hash, $document], self::getHashesByDocument($document, $eThirdParty, '')), $documents));

			foreach(self::getPieces($references, $eThirdParty, $settlement) as $key => $piece) {

				if($piece['debt'] < 0.0) {
					continue;
				}

				$parts = self::getParts($piece);
				$flipped = self::getFlippedByPart($piece, $parts) ?? [];
				$amount = 0.0;

				foreach($parts as $keyPart => $part) {
					$amount += $part['isGoods'] ? 0.0 : max(0.0, ($flipped[$keyPart] ?? 0.0) - self::getDue($piece, $part));
				}

				// Déduite au taux d'une autre facture du numéro, la taxe n'est pas de trop
				if($piece['invoices'] !== []) {
					$amount = min($amount, array_sum($flipped) - array_sum(array_map(fn(array $part) => self::getDue($piece, $part), $parts)));
				}

				if(round($amount, 2) <= 0.0) {
					continue;
				}

				$piecesScope = first(self::getScopes([$key => $piece], $eThirdParty, $settlement))['pieces'];

				// Ce qu'un avoir a déjà repris n'est plus à reverser
				if(array_any($piecesScope, fn(array $pieceOther) => $pieceOther['debt'] < 0.0)) {
					$amount = min($amount, array_sum(self::getDeductedByRate($piecesScope)) - array_sum(self::getDueByRate($piecesScope)));
				}

				if(round($amount, 2) > 0.0) {
					$excesses[$eThirdParty['id'].' '.$key] = ['document' => $piece['document'], 'amount' => round($amount, 2)];
				}

			}

		}

		return $excesses;

	}

	public static function getRestoredByDeletion(string $hash): array {
		return [
			'restored' => self::getRestored(self::getFlippedPieces($hash), $hash),
			'suppliers' => self::getSuppliers(self::getGroups([$hash])[$hash] ?? new \Collection()),
		];
	}

	/** Les règlements qu'un rejet reprend, et tout ce qui en dépend (getConnected()). Vide pour un règlement. */
	private static function getRestored(array $pieces, string $hash): array {

		$settlements = [];

		foreach($pieces as $piece) {
			array_push($settlements, ...self::getReversed($piece['series'])['reversed'][$hash] ?? []);
		}

		return self::getConnected(array_values(array_unique($settlements)), [$hash]);

	}

	/**
	 * Ces règlements, les rejets de chacune des pièces qu'ils paient, puis les autres règlements que ces rejets reprennent :
	 * effacer la bascule d'un règlement de deux factures toucherait sinon celle dont le rejet demeure. Un règlement du module
	 * de facturation n'en est pas : il tient sa bascule.
	 *
	 * @param string[] $hashesExcluded Le rejet que le geste modifie ou supprime
	 * @return array<string, array{date: string, isRejection: bool, isLocked: bool, lettered: ?array, pieces: array}>
	 */
	private static function getConnected(array $hashes, array $hashesExcluded = []): array {

		$connected = [];

		while($hashes !== []) {

			$hash = array_shift($hashes);

			if(isset($connected[$hash]) or in_array($hash, $hashesExcluded, TRUE)) {
				continue;
			}

			$pieces = self::getFlippedPieces($hash);

			foreach($pieces as $piece) {

				foreach(self::getReversed($piece['series'])['reversed'] as $hashRejection => $hashesSettlement) {

					if($hashRejection === $hash) {
						array_push($hashes, ...$hashesSettlement);
					} else if(in_array($hash, $hashesSettlement, TRUE)) {
						$hashes[] = $hashRejection;
					}

				}

			}

			$connected[$hash] = ['pieces' => $pieces];

		}

		if($connected === []) {
			return [];
		}

		$hashesInvoicing = \payment\Payment::model()
			->select('accountingHash')
			->whereStructure(\structure\Structure::getConnected())
			->whereAccountingHash('IN', array_keys($connected))
			->getColumn('accountingHash');

		$connected = array_diff_key($connected, array_flip($hashesInvoicing));

		foreach($connected as $hash => ['pieces' => $pieces]) {

			$cOperation = \journal\OperationLib::getByHash($hash);

			$connected[$hash] += [
				'date' => $cOperation->first()['date'],
				'isRejection' => (self::getPaid($cOperation) < 0.0),
				'isLocked' => self::isLocked($cOperation),
				// Le règlement a pu trouver sa pièce par une lettre retirée depuis : sa bascule la nomme encore
				'lettered' => (count($pieces) === 1) ? ['hash' => NULL, 'document' => first($pieces)['document']] : NULL,
			];

		}

		return $connected;

	}

	/**
	 * Ce que chaque rejet d'une série reprend, du règlement le plus récent au plus ancien.
	 *
	 * @param array<string, float> $steps Une série de getFlipSeries()
	 * @return array{left: array<string, float>, reversed: array<string, string[]>} Ce qui reste basculé par règlement, et les règlements que reprend chaque rejet
	 */
	private static function getReversed(array $steps): array {

		$left = [];
		$reversed = [];

		foreach($steps as $hash => $amount) {

			if($amount > 0.0) {
				$left[$hash] = $amount;
				continue;
			}

			$rest = -$amount;

			foreach(array_reverse(array_keys($left)) as $hashSettlement) {

				$taken = min($left[$hashSettlement], $rest);

				if($taken > 0.0) {
					$left[$hashSettlement] = round($left[$hashSettlement] - $taken, 2);
					$rest = round($rest - $taken, 2);
					$reversed[$hash][] = $hashSettlement;
				}

			}

		}

		return ['left' => $left, 'reversed' => $reversed];

	}

	/**
	 * Réécrit ces bascules par date : un règlement, puis un rejet, puis un avoir, qui lisent ce qui les précède.
	 *
	 * @param array $restored Les groupes dont la bascule s'efface d'abord (getConnected())
	 * @param array $rewrites Ceux dont elle est déjà effacée (deleteFlip())
	 * @param array $suppliers Les fournisseurs du geste (getSuppliers()), dont les autres pièces se comptent de nouveau
	 */
	private static function rewriteFlips(array $restored, array $rewrites, array $suppliers): void {

		$hashesLocked = [];

		$delete = function(array $restored) use(&$rewrites, &$hashesLocked): void {

			foreach($restored as $hash => $group) {

				// Un rejet figé vient après le règlement qu'il reprend, et ne se réécrit pas
				if($group['isLocked']) {
					if($group['isRejection']) {
						$hashesLocked[] = $hash;
					}
					continue;
				}

				$cOperationFlip = self::getFlips(\journal\OperationLib::getByHash($hash));

				if($cOperationFlip->notEmpty()) {
					\journal\OperationLib::deleteVatFlip($cOperationFlip);
				}

				$rewrites[] = [$group['date'], $group['isRejection'] ? 1 : 0, $hash, $group['lettered']];

			}

		};

		$delete($restored);

		foreach($suppliers as ['eThirdParty' => $eThirdParty, 'eFinancialYear' => $eFinancialYear, 'isCreditNote' => $isCreditNote, 'documents' => $documents]) {

			$settlement = self::getReading($eFinancialYear, hashesNext: array_column($rewrites, 2));
			$creditNotes = self::getCreditNotes($settlement, $eThirdParty);

			$dates = self::getFreeCreditNotes($creditNotes);

			// Une facture qu'un de ces avoirs solde se compte sans lui : il s'écrira de nouveau à son rang
			$settlement['hashesNext'] = [...$settlement['hashesNext'], ...array_keys($dates)];

			$delete(array_diff_key(self::getConnected(self::getLimitedSettlements($eThirdParty, $settlement, ($creditNotes !== [] or $isCreditNote) ? NULL : $documents)), array_flip(array_column($rewrites, 2))));

			foreach($dates as $hash => $date) {
				$rewrites[] = [$date, 2, $hash, NULL];
			}

		}

		sort($rewrites);

		foreach($rewrites as $position => [, , $hash, $lettered]) {
			self::write($hash, lettered: $lettered, isAssociate: TRUE, hashesNext: [...array_column(array_slice($rewrites, $position + 1), 2), ...$hashesLocked]);
		}

	}

	/** La date des avoirs dont la reprise peut encore changer, sous le hash de leur groupe. Sans taux lisible, un avoir ne se réécrit pas. */
	private static function getFreeCreditNotes(array $creditNotes): array {

		$dates = [];

		foreach(array_unique(array_column(array_filter($creditNotes, fn(array $creditNote) => self::hasUnreadCredit([$creditNote]) === FALSE), 'hash')) as $hash) {

			$cOperation = \journal\OperationLib::getByHash($hash);

			if(self::isCredit($cOperation) and self::isLocked($cOperation) === FALSE) {
				$dates[$hash] = $cOperation->first()['date'];
			}

		}

		return $dates;

	}

	/**
	 * Pour chaque facture dont la bascule n'est pas ce que rend déductible son paiement, ce qui doit se réécrire : son dernier
	 * règlement libre quand il en manque, sinon son dernier rejet libre, ou tous ses règlements basculés s'il n'en a pas. Un
	 * avoir modifié ou supprimé depuis l'avait borné, ou un règlement supprimé comptait dans la bascule d'un suivant.
	 *
	 * @param ?array $documents Les numéros que touche le geste ; NULL pour toutes les factures du fournisseur, qu'un avoir réduit ensemble
	 * @return string[]
	 */
	private static function getLimitedSettlements(\thirdParty\ThirdParty $eThirdParty, array $settlement, ?array $documents): array {

		$getReferences = fn(string $document): array => array_map(fn(string $hash) => [$hash, $document], self::getHashesByDocument($document, $eThirdParty, ''));

		$hashes = [];

		$pieces = ($documents === NULL) ?
			self::getWaitingPieces($settlement, $eThirdParty) :
			self::getPieces(array_merge(...array_map($getReferences, $documents)), $eThirdParty, $settlement);

		foreach($pieces as $piece) {

			if($piece['document'] === NULL or $piece['debt'] < 0.0) {
				continue;
			}

			$parts = self::getParts($piece);
			$flipped = self::getFlippedByPart($piece, $parts);

			if($flipped === NULL) {
				continue;
			}

			$gaps = array_filter(array_map(
				fn(string $key) => round(self::getDue($piece, $parts[$key]) - ($flipped[$key] ?? 0.0), 2),
				array_combine(array_keys($parts), array_keys($parts))
			), fn(float $gap) => $gap !== 0.0);

			if($gaps === []) {
				continue;
			}

			$dates = ['settlement' => [], 'flipped' => [], 'rejection' => []];
			$isRejected = FALSE;

			foreach(self::getGroups(array_diff(self::getHashesByDocument($piece['document'], $eThirdParty, $piece['hash']), $settlement['hashesNext'])) as $hash => $cOperation) {

				$paid = self::getPaid($cOperation);
				$isRejected = ($isRejected or $paid < 0.0);

				if($paid === 0.0 or self::isLocked(\journal\OperationLib::getByHash($hash))) {
					continue;
				}

				$dates[($paid > 0.0) ? 'settlement' : 'rejection'][$hash] = $cOperation->first()['date'];

				if($paid > 0.0 and self::getFlips($cOperation)->notEmpty()) {
					$dates['flipped'][$hash] = $cOperation->first()['date'];
				}

			}

			arsort($dates['settlement']);
			arsort($dates['rejection']);

			// Rejetée, la déduction d'un bien reste acquise
			$gap = round(array_sum(array_filter($gaps, fn(float $gap, string $key) => ($gap > 0.0 or $isRejected === FALSE or $parts[$key]['isGoods'] === FALSE), ARRAY_FILTER_USE_BOTH)), 2);

			array_push($hashes, ...match($gap <=> 0.0) {
				1 => array_slice(array_keys($dates['settlement']), 0, 1),
				0 => [],
				-1 => $isRejected ? array_slice(array_keys($dates['rejection']), 0, 1) : array_keys($dates['flipped']),
			});

		}

		return $hashes;

	}

	private static function isLocked(\Collection $cOperation): bool {
		return $cOperation->contains(fn(\journal\Operation $eOperation) => $eOperation->acceptWrite() === FALSE);
	}

	/**
	 * Un règlement validé ou déclaré garde sa bascule. Sans le rejet qui la reprenait, elle ne doit dépasser, pour aucune des
	 * factures qu'il paie, ce que celle-ci lui ferait déduire aujourd'hui.
	 *
	 * @param array $restored getRestored()
	 * @param string[] $hashesDeleted Les groupes que le geste va supprimer
	 * @return ?array{document: string, reason: string}
	 */
	private static function getLockedRefusal(array $restored, array $hashesDeleted): ?array {

		$locked = array_filter($restored, fn(array $group) => ($group['isLocked'] and $group['isRejection'] === FALSE));

		if($locked === []) {
			return NULL;
		}

		$hashesNext = [...$hashesDeleted, ...array_keys(array_diff_key($restored, $locked))];

		foreach($locked as $hash => $group) {

			$cOperation = \journal\OperationLib::getByHash($hash);
			$hashesCredit = [];

			// Un avoir libre se comptera après le règlement, et reprendra ce qu'il a de trop
			foreach(self::getSuppliers($cOperation) as ['eThirdParty' => $eThirdParty, 'eFinancialYear' => $eFinancialYear]) {
				array_push($hashesCredit, ...array_keys(self::getFreeCreditNotes(self::getCreditNotes(self::getReading($eFinancialYear), $eThirdParty))));
			}

			$due = [];

			foreach(self::getNewFlips($cOperation, NULL, FALSE, $group['lettered'], TRUE, [...$hashesNext, ...$hashesCredit]) as $flip) {
				$key = $flip['eThirdParty']['id'].' '.self::foldDocument($flip['document']);
				$due[$key] = round(($due[$key] ?? 0.0) + abs($flip['amount']), 2);
			}

			foreach($group['pieces'] as $key => $piece) {

				$left = self::getReversed(array_diff_key(self::getFlipSeries($piece), array_flip($hashesDeleted)))['left'][$hash] ?? 0.0;

				if($left > ($due[$key] ?? 0.0)) {
					return ['document' => $piece['document'], 'reason' => 'locked'];
				}

			}

		}

		return NULL;

	}

	/**
	 * Efface la bascule d'un règlement modifié, s'il ne règle plus la même chose ou change de date. Rend de quoi écrire
	 * celle de la pièce qu'il règle désormais, à son rang. Sans pièce retrouvée, la TVA attend de nouveau. Une bascule
	 * qu'une déclaration a prise reste.
	 *
	 * Le paiement par un associé reçoit la sienne de la saisie (`proof\WritingLib::createAssociateSettlement()`), et se
	 * réécrit comme les autres.
	 *
	 * @return ?array{string, int, string, ?array} La date, son rang ce jour-là, le hash et la pièce lettrée avant
	 */
	private static function deleteFlip(string $hash, array $settledBefore): ?array {

		$cOperation = \journal\OperationLib::getByHash($hash);

		// La bascule d'un avoir se compte avec les autres pièces du fournisseur (rewriteFlips())
		if(self::isCredit($cOperation)) {
			return NULL;
		}

		$cOperationSettled = self::getSupplierOperations($cOperation);
		$settled = self::readSettled($cOperationSettled);

		$isSameTarget = ($settled['lines'] === $settledBefore['lines']);

		if($isSameTarget and $settled['values'] === $settledBefore['values']) {
			return NULL;
		}

		$cOperationFlip = self::getFlips($cOperation);

		if($cOperationFlip->contains(fn(\journal\Operation $eOperation) => ($eOperation['vatDeclaration']->notEmpty() or $eOperation['number'] !== NULL))) {
			return NULL;
		}

		if($cOperationFlip->notEmpty()) {
			\journal\OperationLib::deleteVatFlip($cOperationFlip);
		}

		if($cOperationSettled->empty()) {
			return NULL;
		}

		$isRejection = ($settledBefore['pieces'] === [])
			? ($cOperationSettled->first()['type'] === \journal\Operation::CREDIT)
			: array_any($settledBefore['pieces'], fn(array $piece) => ($piece['series'][$settledBefore['hash']] < 0.0));

		// Le jour même, un règlement passe avant son rejet
		return [$cOperationSettled->first()['date'], $isRejection ? 1 : 0, $hash, $isSameTarget ? $settledBefore['lettered'] : NULL];

	}

	/** Ce qui retient un règlement ou son rejet : supprimé seul, il laisserait la bascule de l'autre (getRefusal()). */
	public static function getDeletionRefusal(string $hash): ?array {

		$pieces = self::getFlippedPieces($hash);

		return self::getRefusal($pieces, [$hash => '']) ?? self::getLockedRefusal(self::getRestored($pieces, $hash), [$hash]);

	}

	/**
	 * Les pièces que bascule un groupe, avec toutes leurs bascules. Sans numéro, une bascule n'en désigne aucune, et un
	 * rejet n'en reprend pas. Un avoir n'en bascule aucune : ce qu'il reprend n'en retient ni n'en précède une autre.
	 */
	private static function getFlippedPieces(string $hash): array {

		$pieces = [];

		$cOperationGroup = self::getGroups([$hash])[$hash] ?? new \Collection();

		if(self::isCredit($cOperationGroup)) {
			return [];
		}

		foreach(self::getFlips($cOperationGroup) as $eOperation) {

			$eThirdParty = self::getFlipThirdParty($eOperation, $cOperationGroup);

			if($eOperation['document'] === NULL or $eThirdParty->empty()) {
				continue;
			}

			$piece = ['document' => $eOperation['document'], 'eThirdParty' => $eThirdParty];
			$pieces[$eThirdParty['id'].' '.self::foldDocument($eOperation['document'])] ??= $piece + ['series' => self::getFlipSeries($piece)];

		}

		return $pieces;

	}

	/** Le fournisseur d'une bascule. Celle d'un associé n'en porte pas : la ligne du règlement au même numéro le donne. */
	public static function getFlipThirdParty(\journal\Operation $eOperation, \Collection $cOperationGroup): \thirdParty\ThirdParty {

		if($eOperation['thirdParty']->notEmpty()) {
			return $eOperation['thirdParty'];
		}

		$cOperationSettled = self::getSupplierOperations($cOperationGroup)->find(fn(\journal\Operation $eOperationSettled) => $eOperationSettled['document'] === $eOperation['document']);

		return $cOperationSettled->notEmpty() ? $cOperationSettled->first()['thirdParty'] : new \thirdParty\ThirdParty();

	}

	/**
	 * Le refus d'un geste qui déferait une bascule dont une plus récente dépend : un règlement qu'un rejet a repris, un rejet
	 * après lequel la pièce a été payée de nouveau. La plus récente n'est donc jamais retenue, quoi que devienne la facture.
	 *
	 * @param array $pieces Les pièces avant le geste (getFlippedPieces())
	 * @param array<string, string> $hashes Le hash après le geste de chaque groupe qu'il touche, vide s'il le supprime
	 * @return ?array{document: string, reason: string} Ce qu'il faut traiter avant : `rejection` ou `settlement`
	 */
	private static function getRefusal(array $pieces, array $hashes): ?array {

		foreach($pieces as $piece) {

			$amounts = self::getFlipSeries($piece);
			$balance = 0.0;
			$isReduced = ['settlement' => FALSE, 'rejection' => FALSE];

			foreach($piece['series'] as $hash => $before) {

				$after = abs($amounts[$hashes[$hash] ?? $hash] ?? 0.0);
				$amount = ($before < 0.0) ? -$after : $after;
				$balance = round($balance + $amount, 2);

				if($isReduced['rejection'] and $amount > 0.0) {
					return ['document' => $piece['document'], 'reason' => 'settlement'];
				}

				if($isReduced['settlement'] and $amount < 0.0 and $balance < 0.0) {
					return ['document' => $piece['document'], 'reason' => 'rejection'];
				}

				// Une bascule que le geste ne touche pas a pu changer avec un avoir
				if(isset($hashes[$hash]) and $after < abs($before)) {
					$isReduced[($before > 0.0) ? 'settlement' : 'rejection'] = TRUE;
				}

			}

		}

		return NULL;

	}

	/**
	 * Les bascules d'une pièce par groupe, de la plus ancienne à la plus récente, négatives pour un rejet. Un rejet suit
	 * toujours le règlement qu'il reprend, même daté du même jour. La reprise d'un avoir n'en est pas une.
	 *
	 * @param array $piece Son numéro (`document`) et son fournisseur (`eThirdParty`)
	 * @return array<string, float>
	 */
	private static function getFlipSeries(array $piece): array {
		return self::getFlipSeriesByDocument([$piece['document']], $piece['eThirdParty'])[self::foldDocument($piece['document'])];
	}

	/** @return array<string, array<string, float>> getFlipSeries() de chaque numéro, lues en une fois */
	private static function getFlipSeriesByDocument(array $documents, \thirdParty\ThirdParty $eThirdParty): array {

		$lines = array_fill_keys(array_map(self::foldDocument(...), $documents), []);

		foreach(self::getGroups(self::getHashesByDocument($documents, $eThirdParty, '')) as $hash => $cOperationGroup) {

			if(self::isCredit($cOperationGroup)) {
				continue;
			}

			$cOperationFlip = self::getFlips($cOperationGroup)->find(fn(\journal\Operation $eOperation) => (
				$eOperation['thirdParty']->empty() or $eOperation['thirdParty']->is($eThirdParty)
			));

			foreach($lines as $document => $linesDocument) {

				$cOperationDocument = $cOperationFlip->find(fn(\journal\Operation $eOperation) => self::foldDocument($eOperation['document']) === (string)$document);
				$amount = self::getTotal($cOperationDocument, PendingLib::WAITING_CLASSES, \journal\Operation::CREDIT);

				if($amount !== 0.0) {
					$lines[$document][] = [$cOperationDocument->first()['date'], $amount > 0.0, $hash, $amount];
				}

			}

		}

		return array_map(function(array $lines): array {

			sort($lines);

			$steps = [];
			$rejections = [];

			foreach($lines as [, $isSettlement, $hash, $amount]) {

				if($isSettlement) {
					$steps[$hash] = $amount;
				} else {
					$rejections[$hash] = $amount;
				}

				foreach($rejections as $hashRejection => $rejected) {

					if(round(array_sum($steps) + $rejected, 2) >= 0.0) {
						$steps[$hashRejection] = $rejected;
						unset($rejections[$hashRejection]);
					}

				}

			}

			return $steps + $rejections;

		}, $lines);

	}

	/** Les lignes de bascule d'un groupe : le numéro qu'elles portent est celui de la facture, et non celui du règlement. */
	public static function getFlipIds(string $hash): array {
		return self::getFlips(self::getGroups([$hash])[$hash] ?? new \Collection())->getIds();
	}

	/** Les deux côtés de la bascule d'un groupe, sans écriture liée : l'attente, et le compte déductible, ou celui de la reprise, avec son taux. */
	private static function getFlips(\Collection $cOperation): \Collection {

		$cOperationUnlinked = $cOperation->find(fn(\journal\Operation $eOperation) => ($eOperation['operation']->empty() and $eOperation['isOpening'] === FALSE));

		$cOperationDeductible = $cOperationUnlinked->find(fn(\journal\Operation $eOperation) => (
			$eOperation['vatRate'] > 0.0 and
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [\account\AccountSetting::VAT_BUY_CLASS_PREFIX, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS])
		));

		$flipIds = [];

		foreach($cOperationDeductible as $eOperationDeductible) {

			$waitingIds = $cOperationUnlinked->find(fn(\journal\Operation $eOperation) => (
				$eOperation['type'] !== $eOperationDeductible['type'] and
				$eOperation['amount'] === $eOperationDeductible['amount'] and
				\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], PendingLib::WAITING_CLASSES) and
				in_array($eOperation['id'], $flipIds, TRUE) === FALSE
			))->getIds();

			if($waitingIds === []) {
				continue;
			}

			// La taxe d'un avoir peut attendre dans son groupe pour le même montant : la ligne de la bascule est écrite après la sienne
			array_push($flipIds, $eOperationDeductible['id'], max($waitingIds));

		}

		return $cOperationUnlinked->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $flipIds, TRUE));

	}

	private static function getCashflowIds(\Collection $cOperation): array {

		$cashflowIds = [];

		foreach($cOperation as $eOperation) {
			array_push($cashflowIds, ...$eOperation['cOperationCashflow']->getColumnCollection('cashflow')->getIds());
		}

		return array_values(array_unique($cashflowIds));

	}

	/** Les justificatifs rattachés au règlement : à son opération bancaire, à sa ligne de caisse ou à son écriture. */
	public static function getProofs(string $hash, array $cashflowIds): \Collection {

		$cashIds = \cash\Cash::model()
			->select('id')
			->whereAccountingHash($hash)
			->getCollection()
			->getIds();

		$proofIds = \proof\Operation::model()
			->select('proof')
			->whereHash($hash)
			->getColumn('proof')
			->getIds();

		if($cashflowIds !== []) {
			array_push($proofIds, ...\proof\Cashflow::model()->select('proof')->whereCashflow('IN', $cashflowIds)->getColumn('proof')->getIds());
		}

		if($cashIds !== []) {
			array_push($proofIds, ...\proof\Cash::model()->select('proof')->whereCash('IN', $cashIds)->getColumn('proof')->getIds());
		}

		return self::readProofs($proofIds);

	}

	private static function readProofs(array $proofIds): \Collection {

		if($proofIds === []) {
			return new \Collection();
		}

		return \proof\Proof::model()
			->select(['id', 'number', 'fileName', 'nature', 'amount', 'vatByRate', 'thirdParty'])
			->whereId('IN', array_unique($proofIds))
			->whereStatus(\proof\Proof::ACTIVE)
			->getCollection();

	}

	/**
	 * Les lignes du règlement par fournisseur. Une ligne de caisse peut n'en porter aucun : celui de ses justificatifs
	 * le donne, s'ils ont tous le même.
	 *
	 * @return array<int, array{eThirdParty: \thirdParty\ThirdParty, cOperation: \Collection}>
	 */
	private static function groupByThirdParty(\Collection $cOperationSettled, \Collection $cProof): array {

		$thirdPartyIds = array_values(array_unique($cProof->getColumnCollection('thirdParty')->getIds()));
		$groups = [];

		foreach($cOperationSettled as $eOperation) {

			$eThirdParty = $eOperation['thirdParty'];

			if($eThirdParty->empty()) {

				if(count($thirdPartyIds) !== 1) {
					continue;
				}

				$eThirdParty = $cProof->first()['thirdParty'];

			}

			$groups[$eThirdParty['id']] ??= ['eThirdParty' => $eThirdParty, 'cOperation' => new \Collection()];
			$groups[$eThirdParty['id']]['cOperation'][] = $eOperation;

		}

		return $groups;

	}

	/**
	 * Les pièces que règlent les lignes d'un fournisseur, chacune avec ce qui lui en revient (`paid`, dans le sens de la
	 * dette, négatif pour un rejet). Une ligne qui porte le numéro d'une pièce la règle, comme celle que le lettrage
	 * réunit à une pièce. Les autres règlent ensemble les pièces des justificatifs du règlement : en entier quand le
	 * montant est leur solde, avoirs déduits. Un montant moindre ne se partage que sur une facture, avec ses avoirs :
	 * entre deux factures, rien ne dit laquelle est payée. La part du solde ainsi payée est alors `share`.
	 */
	private static function getPaidPieces(\Collection $cOperationSettled, \thirdParty\ThirdParty $eThirdParty, array $settlement): array {

		$pieces = [];
		$left = 0.0;

		foreach($cOperationSettled as $eOperation) {

			$signed = round(self::getSigned($eOperation, \journal\Operation::DEBIT) * $settlement['ratio'], 2);
			$piece = self::getPieceByDocument($eOperation['document'], $settlement['hashInvoice'], $signed, $eThirdParty, $settlement);

			if($piece === NULL and $settlement['lettered'] !== NULL) {

				$piece = self::getPieceByDocument($settlement['lettered']['document'], $settlement['lettered']['hash'], $signed, $eThirdParty, $settlement);

				if($piece !== NULL) {
					$piece['isAlone'] = TRUE;
				}

			}

			if($piece === NULL) {
				$left = round($left + $signed, 2);
				continue;
			}

			$key = self::getPieceKey($piece['hash'], $piece['document'], $eThirdParty);

			$pieces[$key] ??= $piece + ['paid' => 0.0];
			$pieces[$key]['paid'] = round($pieces[$key]['paid'] + $signed, 2);

		}

		if($left === 0.0) {
			return $pieces;
		}

		$piecesProof = self::getPiecesByProofs($eThirdParty, $settlement);

		if($piecesProof === [] and $pieces === []) {
			return self::getRejectedPieces($cOperationSettled, -$left, $eThirdParty, $settlement);
		}

		if($piecesProof === [] or array_intersect_key($piecesProof, $pieces) !== []) {
			return $pieces;
		}

		if(count($piecesProof) === 1) {
			return $pieces + array_map(fn(array $piece) => $piece + ['paid' => $left], $piecesProof);
		}

		$due = array_map(fn(array $piece) => round($piece['debt'] - $piece['paidBefore'], 2), $piecesProof);
		$total = round(array_sum($due), 2);

		$nInvoice = count(array_filter($due, fn(float $amount) => ($amount * $left > 0.0)));

		if(
			$total * $left <= 0.0 or
			(abs($left) < abs($total) and $nInvoice > 1)
		) {
			return $pieces;
		}

		$ratio = min(1.0, $left / $total);

		foreach($piecesProof as $key => $piece) {
			$pieces[$key] = $piece + ['paid' => ($ratio === 1.0) ? $due[$key] : round($due[$key] * $ratio, 2), 'share' => $ratio];
		}

		return $pieces;

	}

	/**
	 * Les pièces d'un rejet que rien ne désigne, ni numéro, ni lettre, ni justificatif : celles du seul règlement de ce
	 * montant qui a basculé et n'est pas encore repris. L'égalité des montants ne suffit pas pour déduire une taxe, elle
	 * suffit pour la reprendre : l'erreur possible est une taxe avancée, jamais une taxe déduite en trop.
	 *
	 * @return array Les pièces, chacune avec ce que le règlement en avait payé, vide quand aucun règlement ou plusieurs conviennent
	 */
	private static function getRejectedPieces(\Collection $cOperationSettled, float $amount, \thirdParty\ThirdParty $eThirdParty, array $settlement): array {

		if(
			$amount <= 0.0 or
			$settlement['cProof']->notEmpty() or
			$cOperationSettled->contains(fn(\journal\Operation $eOperation) => ($eOperation['document'] !== NULL or $eOperation['lettering'] !== NULL))
		) {
			return [];
		}

		$rejectable = self::getRejectable($amount, $eThirdParty, $settlement);

		if(count($rejectable) !== 1 or $rejectable[0]['paid'] !== $amount or $rejectable[0]['isWhole'] === FALSE) {
			return [];
		}

		return self::getRejectablePieces($rejectable[0], $amount, $eThirdParty, $settlement);

	}

	/**
	 * Un crédit du fournisseur que rien ne relie à un règlement, alors qu'il peut en être le rejet : la TVA de ce règlement
	 * reste déduite tant que la structure n'indique pas le numéro de la facture.
	 *
	 * @param \Collection $cOperation Les écritures que le geste vient d'enregistrer, d'un ou de plusieurs groupes
	 */
	public static function isRejectionUnmatched(\Collection $cOperation): bool {

		$hashes = $cOperation
			->find(fn(\journal\Operation $eOperation) => (
				$eOperation['type'] === \journal\Operation::CREDIT and
				\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES)
			))
			->getColumn('hash');

		foreach(array_unique($hashes) as $hash) {

			$cOperationGroup = \journal\OperationLib::getByHash($hash);

			if(self::getFlips($cOperationGroup)->notEmpty()) {
				continue;
			}

			$settlement = self::getSettlement($cOperationGroup);

			foreach($settlement['groups'] ?? [] as ['eThirdParty' => $eThirdParty, 'cOperation' => $cOperationThirdParty]) {

				$rejected = -round(self::getTotal($cOperationThirdParty, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::DEBIT) * $settlement['ratio'], 2);
				$amount = round($rejected + array_sum(array_column(self::getPaidPieces($cOperationThirdParty, $eThirdParty, $settlement), 'paid')), 2);

				if(
					$amount > 0.0 and
					array_any(self::getRejectable($amount, $eThirdParty, $settlement), fn(array $rejectable) => (
						self::getLimitedFlips(self::getRejectablePieces($rejectable, $amount, $eThirdParty, $settlement), $eThirdParty, $settlement) !== []
					))
				) {
					return TRUE;
				}

			}

		}

		return FALSE;

	}

	/**
	 * Les règlements basculés d'un fournisseur dont ce crédit peut être le rejet : antérieurs, pas encore repris, de ce
	 * montant s'il y en a, sinon d'un montant supérieur. Vide quand le crédit rend une somme que le fournisseur devait, avoir
	 * ou trop-payé.
	 *
	 * @return list<array{cOperation: \Collection, paid: float, documents: string[], isWhole: bool}> Le groupe du règlement, ce qu'il a payé, les numéros qu'il a basculés, et si rien n'en est repris
	 */
	private static function getRejectable(float $amount, \thirdParty\ThirdParty $eThirdParty, array $settlement): array {

		// Un paiement de décembre peut être rejeté après un exercice entier : la recherche remonte un exercice de plus que la dette
		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($settlement['eFinancialYear']);
		$financialYearIds = [$settlement['eFinancialYear']['id'], ...$eFinancialYearPrevious->empty() ? [] : self::getFinancialYearIds(['eFinancialYear' => $eFinancialYearPrevious])];

		$hashes = \journal\Operation::model()
			->select('hash')
			->whereFinancialYear('IN', $financialYearIds)
			->whereThirdParty($eThirdParty)
			->whereType(\journal\Operation::CREDIT)
			->whereOperation(NULL)
			->whereIsOpening(FALSE)
			->whereDocument('!=', NULL)
			->whereDate('<=', $settlement['date'])
			->whereHash('NOT IN', [$settlement['hash'], ...$settlement['hashesNext']])
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(PendingLib::WAITING_CLASSES))
			->group('hash')
			->getColumn('hash');

		$rejectable = [];

		foreach(self::getGroups($hashes) as $hash => $cOperationGroup) {

			$cOperationSupplier = self::getSupplierOperations($cOperationGroup)->find(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->is($eThirdParty));
			$paid = round(self::getTotal($cOperationSupplier, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::DEBIT) * self::getPaidRatio($cOperationGroup), 2);
			$documents = array_values(array_unique(array_map(self::foldDocument(...), array_filter(self::getFlips($cOperationGroup)->getColumn('document')))));

			if($paid >= $amount and $documents !== []) {
				$rejectable[$hash] = ['cOperation' => $cOperationGroup, 'paid' => $paid, 'documents' => $documents, 'isWhole' => TRUE];
			}

		}

		if($rejectable === []) {
			return [];
		}

		$series = self::getFlipSeriesByDocument(array_unique(array_merge(...array_column($rejectable, 'documents'))), $eThirdParty);
		$left = array_map(fn(array $steps) => self::getReversed($steps)['left'], $series);

		foreach($rejectable as $hash => ['documents' => $documents]) {

			$rejectable[$hash]['isWhole'] = array_all($documents, fn(string $document) => (($left[$document][$hash] ?? 0.0) > 0.0 and $left[$document][$hash] === $series[$document][$hash]));

			if(array_all($documents, fn(string $document) => ($left[$document][$hash] ?? 0.0) === 0.0)) {
				unset($rejectable[$hash]);
			}

		}

		$rejectableSame = array_filter($rejectable, fn(array $settlementRejectable) => ($settlementRejectable['paid'] === $amount));

		if($rejectable === [] or self::isOwed($amount, $eThirdParty, $settlement, $rejectableSame !== [])) {
			return [];
		}

		return array_values($rejectableSame ?: $rejectable);

	}

	/** Les pièces d'un règlement que ce crédit rejette, chacune à hauteur de ce qu'il en avait payé. Vide si l'une ne se retrouve pas. */
	private static function getRejectablePieces(array $rejectable, float $amount, \thirdParty\ThirdParty $eThirdParty, array $settlement): array {

		['cOperation' => $cOperationGroup, 'paid' => $paid, 'documents' => $documents] = $rejectable;

		$cOperationSupplier = self::getSupplierOperations($cOperationGroup);
		$pieces = [];
		$left = $amount;

		foreach($documents as $position => $document) {

			$hashes = self::getHashesByDocument($document, $eThirdParty, $settlement['hash']);
			$piecesDocument = array_filter(
				self::getPieces(array_map(fn(string $hash) => [$hash, $document], $hashes), $eThirdParty, $settlement),
				fn(array $piece) => ($piece['debt'] > 0.0 and $piece['paidBefore'] > 0.0)
			);

			// Le numéro d'une facture peut être aussi celui de son avoir, qu'un rejet ne concerne pas
			if(count($piecesDocument) !== 1) {
				return [];
			}

			$piece = first($piecesDocument);

			$isLast = ($position === array_key_last($documents));
			$cOperationDocument = $cOperationSupplier->find(fn(\journal\Operation $eOperation) => self::foldDocument($eOperation['document']) === $document);

			if($isLast) {
				$paidPiece = $left;
			} else if($cOperationDocument->notEmpty()) {
				$paidPiece = self::getTotal($cOperationDocument, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::DEBIT) * $amount / $paid;
			} else {

				$waiting = self::getTotal($piece['cOperation'], PendingLib::WAITING_CLASSES, \journal\Operation::DEBIT);
				$flipped = self::getTotal(self::getFlips($cOperationGroup)->find(fn(\journal\Operation $eOperation) => self::foldDocument($eOperation['document']) === $document), PendingLib::WAITING_CLASSES, \journal\Operation::CREDIT);

				if($waiting === 0.0) {
					return [];
				}

				$paidPiece = $piece['debt'] * $flipped / $waiting * $amount / $paid;

			}

			$paidPiece = min($left, round($paidPiece, 2));
			$left = round($left - $paidPiece, 2);

			$pieces[self::getPieceKey($piece['hash'], $piece['document'], $eThirdParty)] = $piece + ['paid' => -$paidPiece];

		}

		return $pieces;

	}

	/**
	 * Le fournisseur devait-il cette somme avant de la verser ? Son compte est débiteur, ou l'un de ses avoirs de ce montant
	 * est encore ouvert. Quand un règlement est de ce montant, seul un compte débiteur du même montant le fait écarter.
	 */
	private static function isOwed(float $amount, \thirdParty\ThirdParty $eThirdParty, array $settlement, bool $hasSameAmount): bool {

		$getBalance = fn(?string $document = NULL) => round(\journal\Operation::model()
			->select(['amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -1 * amount))', 'float')])
			->whereFinancialYear($settlement['eFinancialYear'])
			->whereThirdParty($eThirdParty)
			->whereHash('NOT IN', [$settlement['hash'], ...$settlement['hashesNext']])
			->whereDocument($document, if: $document !== NULL)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
			->get()['amount'] ?? 0.0, 2);

		$balance = $getBalance();

		if($balance === $amount or ($hasSameAmount === FALSE and $balance > $amount)) {
			return TRUE;
		}

		$documents = \journal\Operation::model()
			->select('document')
			->whereFinancialYear($settlement['eFinancialYear'])
			->whereThirdParty($eThirdParty)
			->whereType(\journal\Operation::DEBIT)
			->whereAmount($amount)
			->whereIsOpening(FALSE)
			->whereLettering(NULL)
			->whereDocument('!=', NULL)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
			->whereHash('NOT IN', new \journal\OperationModel()
				->select('hash')
				->whereFinancialYear($settlement['eFinancialYear'])
				->whereHash('!=', NULL)
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition(self::PAYMENT_CLASSES))
				->getSql())
			->group('document')
			->getColumn('document');

		return array_any($documents, fn(string $document) => $getBalance($document) >= $amount);

	}

	/**
	 * La part des dettes du groupe que la banque ou la caisse paie, de 0 à 1. Une dette soldée autrement, par un avoir,
	 * un produit, un effet à payer ou un autre compte du fournisseur, n'est pas payée, et sa TVA attend toujours.
	 *
	 * @param bool $isAssociate Le compte courant de l'associé paie aussi, dans un groupe dont la saisie a écrit la bascule
	 */
	private static function getPaidRatio(\Collection $cOperation, bool $isAssociate = FALSE): float {

		$cOperationOwn = $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['isOpening'] === FALSE);

		$settled = self::getTotal($cOperationOwn, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::DEBIT);
		$classes = $isAssociate ? [...self::PAYMENT_CLASSES, \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS] : self::PAYMENT_CLASSES;
		$paid = self::getTotal($cOperationOwn, $classes, \journal\Operation::CREDIT);

		return ($settled === 0.0) ? 0.0 : max(0.0, min(1.0, $paid / $settled));

	}

	/** Le montant d'une ligne, positif du côté `$type`. */
	private static function getSigned(\journal\Operation $eOperation, string $type): float {
		return ($eOperation['type'] === $type) ? (float)$eOperation['amount'] : -(float)$eOperation['amount'];
	}

	/** Le total des lignes de ces comptes, positif du côté `$type`. */
	private static function getTotal(\Collection $cOperation, array $classes, string $type): float {

		$total = 0.0;

		foreach($cOperation as $eOperation) {

			if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classes)) {
				$total += self::getSigned($eOperation, $type);
			}

		}

		return round($total, 2);

	}

	/**
	 * La pièce du fournisseur à ce numéro, ou celle du groupe `$hash` quand il est connu. Celle que le règlement solde
	 * passe d'abord ; à défaut, celle dont il rend le paiement : c'est un rejet. Un numéro repris pour une autre pièce ne
	 * désigne la bonne que si le lettrage dit l'autre soldée.
	 */
	private static function getPieceByDocument(?string $document, ?string $hash, float $signed, \thirdParty\ThirdParty $eThirdParty, array $settlement): ?array {

		if($hash === NULL and $document === NULL) {
			return NULL;
		}

		$hashes = ($hash !== NULL) ? [$hash] : self::getHashesByDocument($document, $eThirdParty, $settlement['hash']);
		$pieces = self::getPieces(array_map(fn(string $hashPiece) => [$hashPiece, $document], $hashes), $eThirdParty, $settlement);

		$invoices = array_filter($pieces, fn(array $piece) => $piece['debt'] > 0.0);

		// Sous le même numéro, le fournisseur ne rend un avoir que si la facture est payée au-delà de son net : sinon il rejette
		if(
			$signed < 0.0 and
			$invoices !== [] and
			round(array_sum(array_column($pieces, 'paidBefore')) - array_sum(array_column($pieces, 'debt')) + $signed, 2) < 0.0
		) {
			$pieces = $invoices;
		}

		$pieces =
			array_filter($pieces, fn(array $piece) => ($piece['debt'] * $signed > 0.0 and abs($signed) <= round(abs($piece['debt'] - $piece['paidBefore']), 2))) ?:
			array_filter($pieces, fn(array $piece) => ($piece['debt'] * $signed < 0.0 and abs($signed) <= abs($piece['paidBefore']))) ?:
			array_filter($pieces, fn(array $piece) => ($piece['debt'] * $signed > 0.0)) ?:
			$pieces;

		if(count($pieces) > 1) {
			$pieces = array_filter($pieces, fn(array $piece) => array_diff($piece['letterings'], [$settlement['eFinancialYear']['id'].' '.$settlement['lettering']]) === []);
		}

		return (count($pieces) === 1) ? first($pieces) : NULL;

	}

	/** F-1 et f-1 sont la même pièce, comme pour la base. */
	public static function foldDocument(?string $document): ?string {
		return ($document === NULL) ? NULL : mb_strtolower($document);
	}

	/** Les autres groupes qui portent ce numéro, ou l'un de ceux-ci, pour ce fournisseur, sans les à-nouveaux ni les extournes de l'ouverture. */
	public static function getHashesByDocument(string|array $document, \thirdParty\ThirdParty $eThirdParty, string $hashExcluded, bool $lock = TRUE): array {

		$mOperation = new \journal\OperationModel()
			->select('hash')
			->whereDocument('IN', (array)$document)
			->whereThirdParty($eThirdParty)
			->whereHash('!=', $hashExcluded)
			->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RETAINED)
			->whereIsOpening(FALSE);

		if($lock) {
			$mOperation->option('for-update');
		}

		return array_values(array_unique($mOperation->getColumn('hash')));

	}

	/** Les groupes entiers, sous verrou, dans leur dernière version validée. */
	private static function getGroups(array $hashes): array {

		if($hashes === []) {
			return [];
		}

		$groups = [];

		foreach(\journal\Operation::model()
			->select([
				'id', 'hash', 'date', 'type', 'amount', 'accountNumber', 'accountLabel', 'thirdParty', 'document', 'vatRate', 'lettering', 'isOpening', 'financialYear',
				'operation' => ['accountLabel', 'vatRate'],
			])
			->whereHash('IN', $hashes)
			->sort('id')
			->option('for-update')
			->getCollection() as $eOperation) {

			$groups[$eOperation['hash']] ??= new \Collection();
			$groups[$eOperation['hash']][] = $eOperation;

		}

		return $groups;

	}

	/**
	 * Les pièces du fournisseur que désignent les justificatifs du règlement, une par justificatif : l'écriture à
	 * laquelle il est rattaché aussi, et sous une écriture de clôture, qui en réunit plusieurs, celle à son numéro. Rend
	 * un tableau vide dès qu'un justificatif n'en désigne pas une seule.
	 */
	private static function getPiecesByProofs(\thirdParty\ThirdParty $eThirdParty, array $settlement): array {

		$pieces = [];

		foreach($settlement['cProof'] as $eProof) {

			$hashes = \proof\Operation::model()
				->select('hash')
				->whereProof($eProof)
				->whereHash('!=', $settlement['hash'])
				->getColumn('hash');

			if($hashes === []) {
				return [];
			}

			$references = \journal\Operation::model()
				->select(['hash', 'document'])
				->whereHash('IN', $hashes)
				->whereThirdParty($eThirdParty)
				->whereType(($eProof['amount'] < 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT)
				->whereIsOpening(FALSE)
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
				->group(['hash', 'document'])
				->getCollection()
				->find(fn(\journal\Operation $eOperation) => (
					\journal\OperationLib::isAccrualHash($eOperation['hash']) === FALSE or
					self::foldDocument($eOperation['document']) === self::foldDocument($eProof->getDocument())
				))
				->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['hash'], $eOperation['document']]);

			$piecesProof = self::getPieces($references, $eThirdParty, $settlement);

			if(count($piecesProof) !== 1) {
				return [];
			}

			$pieces += $piecesProof;

		}

		return $pieces;

	}

	/** Une même écriture de clôture peut réunir les factures de deux fournisseurs sous un seul numéro. */
	private static function getPieceKey(string $hash, ?string $document, \thirdParty\ThirdParty $eThirdParty): string {
		return $hash.' '.self::foldDocument($document).' '.$eThirdParty['id'];
	}

	/**
	 * Parmi les lignes d'un numéro, celles de la facture de ce fournisseur, quand la clôture a constaté sous ce numéro les
	 * factures de plusieurs. La taxe n'y a pas de fournisseur : chaque facture y est écrite d'un seul tenant, que sa dette
	 * termine, au 408 quand elle n'a pas de fournisseur (`\financialYear\ClosingAccrualLib::getEntryLines()`).
	 */
	private static function getAccruedLines(\Collection $cOperation, \thirdParty\ThirdParty $eThirdParty): \Collection {

		if($cOperation->empty() or \journal\OperationLib::isAccrualHash($cOperation->first()['hash']) === FALSE) {
			return $cOperation;
		}

		$cOperationOwn = self::getSupplierOperations($cOperation)->find(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->is($eThirdParty));

		if(\financialYear\OpeningLib::getAccrualManualIds($cOperation) !== [] and self::isDebtReversed($cOperationOwn)) {
			return new \Collection();
		}

		$invoices = self::getAccruedInvoices($cOperation);
		$invoicesOwn = array_intersect_key($invoices, array_flip($cOperationOwn->getIds()));

		if(count($invoicesOwn) === count($invoices)) {
			return $cOperation;
		}

		$ids = array_merge(...array_values($invoicesOwn));

		return $cOperation->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $ids, TRUE));

	}

	/**
	 * Les lignes de chaque facture ou avoir d'un fournisseur que ce groupe de clôture constate.
	 *
	 * @return array<int, list<int>> Les identifiants des lignes, par celui de la dette qui les termine
	 */
	private static function getAccruedInvoices(\Collection $cOperation): array {

		$invoices = [];
		$ids = [];

		foreach($cOperation as $eOperation) {

			$ids[] = $eOperation['id'];

			if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [...\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS])) {
				$invoices[$eOperation['id']] = $ids;
				$ids = [];
			}

		}

		return $invoices;

	}

	/**
	 * L'ouverture a-t-elle contre-passé une dette de ce montant ? Celle d'un fournisseur connu l'est quand tout son numéro
	 * s'extourne (`\financialYear\OpeningLib::getAccrualManualIds()`), ou dans un exercice ouvert avant que l'ouverture lise
	 * chaque écriture seule : la charge et la taxe de cette dette n'attendent plus. L'extourne n'a ni le numéro de la pièce ni
	 * de lien vers elle : dans le doute, la dette est dite contre-passée, et aucune taxe n'est déduite.
	 */
	private static function isDebtReversed(\Collection $cOperationDebt, array $classes = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES): bool {

		if($cOperationDebt->empty()) {
			return FALSE;
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getById($cOperationDebt->first()['financialYear']['id']);

		return \journal\Operation::model()
			->whereDate(date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 day')))
			->whereIsOpening(FALSE)
			->whereHash('LIKE', '%'.self::HASH_LETTERS_REVERSED)
			->whereAmount('IN', $cOperationDebt->getColumn('amount'))
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition($classes))
			->exists();

	}

	/**
	 * Cette ligne est-elle la contre-passation que isDebtReversed() cherche ? L'ouverture qui suit un livre des recettes en écrit une
	 * aux mêmes lettres (`\financialYear\EntryBalanceLib::getBookReversals()`), qui n'annule aucune constatation de clôture.
	 */
	private static function isDebtReversal(\journal\Operation $eOperation): bool {

		if(str_ends_with($eOperation['hash'], self::HASH_LETTERS_REVERSED) === FALSE) {
			return FALSE;
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getById($eOperation['financialYear']['id']);
		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

		return ($eFinancialYearPrevious->notEmpty() and $eFinancialYearPrevious->isCashReceipts() === FALSE);

	}

	/**
	 * Les pièces dont la dette peut encore se régler, avec leur dette, ce qui en est déjà payé, leur TVA en attente, et pour un
	 * avoir ce qu'il a déjà repris (`credited`).
	 * Une pièce suivie par le module de facturation n'en est pas, ni un règlement ou son rejet.
	 *
	 * @param array<array{string, ?string}> $references Le groupe et le numéro de chaque pièce
	 */
	private static function getPieces(array $references, \thirdParty\ThirdParty $eThirdParty, array $settlement): array {

		$groups = self::getGroups(array_unique(array_column($references, 0)));
		$pieces = [];

		foreach($references as [$hash, $document]) {

			$cOperationDocument = ($groups[$hash] ?? new \Collection())->find(fn(\journal\Operation $eOperation) => (
				self::foldDocument($eOperation['document']) === self::foldDocument($document) and
				$eOperation['isOpening'] === FALSE
			));
			$cOperation = self::getAccruedLines($cOperationDocument, $eThirdParty);
			$cOperationDebt = self::getSupplierOperations($cOperation);
			$debt = self::getTotal($cOperationDebt, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::CREDIT);

			if(
				$debt === 0.0 or
				// Deux fournisseurs sous le même numéro d'une écriture saisie : rien ne dit de qui est la TVA
				$cOperationDebt->contains(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->is($eThirdParty) === FALSE) or
				self::isSettlement($groups[$hash]) or
				self::isCarried($hash, $cOperation->first()['financialYear'], $settlement['eFinancialYear'], $settlement['isOpening']) === FALSE or
				self::isInvoicing($hash, $document, $eThirdParty)
			) {
				continue;
			}

			$cOperationFlip = self::isCredit($groups[$hash]) ? self::getFlips($cOperation) : new \Collection();
			$flipIds = $cOperationFlip->getIds();

			$piece = [
				'hash' => $hash,
				'document' => $cOperationDebt->first()['document'],
				'debt' => $debt,
				'letterings' => self::getLetterings($cOperationDebt),
				'isAlone' => FALSE,
				'isShared' => ($cOperation->count() < $cOperationDocument->count()),
				'cOperation' => $cOperation->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $flipIds, TRUE) === FALSE),
				'credited' => ($hash === $settlement['hash']) ? [] : self::getCredited($cOperationFlip),
				'eFinancialYear' => $settlement['eFinancialYear'],
				'proofIds' => $settlement['proofIds'] ?? [],
				'invoices' => [],
				'isSettledOnly' => FALSE,
				'isContested' => FALSE,
			];

			$piece['invoices'] = self::getInvoices($piece);
			$piece['isSettledOnly'] = self::isSettledOnly($piece);
			$piece['isContested'] = ($piece['isSettledOnly'] and self::isContested($piece));

			$before = self::getSettledBefore($piece, $eThirdParty, $settlement);

			if($before !== NULL) {
				$pieces[self::getPieceKey($hash, $document, $eThirdParty)] = $piece + $before;
			}

		}

		return $pieces;

	}

	/** Ce qu'un avoir a repris de la TVA déjà déduite, par taux. */
	private static function getCredited(\Collection $cOperationFlip): array {

		$credited = [];

		foreach($cOperationFlip as $eOperation) {
			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS)) {
				$vatRate = (string)(float)$eOperation['vatRate'];
				$credited[$vatRate] = round(($credited[$vatRate] ?? 0.0) + $eOperation['amount'], 2);
			}
		}

		return $credited;

	}

	private static function isSettlement(\Collection $cOperation): bool {
		return (self::getPaidRatio($cOperation, isAssociate: self::getFlips($cOperation)->notEmpty()) !== 0.0);
	}

	/** Les lettres de lignes soldées, avec leur exercice. Un lettrage partiel laisse la pièce ouverte. */
	private static function getLetterings(\Collection $cOperation): array {

		return array_unique($cOperation
			->find(fn(\journal\Operation $eOperation) => ($eOperation['lettering'] !== NULL and \journal\LetteringLib::isPartial($eOperation['lettering']) === FALSE))
			->makeArray(fn(\journal\Operation $eOperation) => $eOperation['financialYear']['id'].' '.$eOperation['lettering']));

	}

	/**
	 * La dette de la pièce est-elle encore au compte du fournisseur dans l'exercice du règlement ? Celle d'un exercice
	 * antérieur y arrive à l'ouverture, sauf une constatation que l'ouverture suivante a extournée.
	 */
	public static function isCarried(string $hash, \financialYear\FinancialYear $eFinancialYearPiece, \financialYear\FinancialYear $eFinancialYear, bool $isOpening): bool {

		if($eFinancialYearPiece->is($eFinancialYear)) {
			return TRUE;
		}

		$eFinancialYearPiece = \financialYear\FinancialYearLib::getById($eFinancialYearPiece['id']);

		if(
			$eFinancialYearPiece['startDate'] > $eFinancialYear['startDate'] or
			($isOpening === FALSE and $eFinancialYear['openDate'] === NULL)
		) {
			return FALSE;
		}

		return (
			\journal\OperationLib::isAccrualHash($hash) === FALSE or
			\financialYear\OpeningLib::isReversing(
				$eFinancialYearPiece,
				\financialYear\FinancialYearLib::getByDate(date('Y-m-d', strtotime($eFinancialYearPiece['endDate'].' + 1 day')))
			) === FALSE
		);

	}

	/** La pièce est-elle une facture électronique, entrée à sa date ou constatée à la clôture ? */
	private static function isInvoicing(string $hash, ?string $document, \thirdParty\ThirdParty $eThirdParty): bool {

		if(\invoicing\Invoicing::model()->whereAccountingHash($hash)->exists()) {
			return TRUE;
		}

		return (
			\journal\OperationLib::isAccrualHash($hash) and
			$document !== NULL and
			\invoicing\Invoicing::model()
				->whereNumber($document)
				->whereSeller($eThirdParty)
				->whereDirection(\invoicing\Invoicing::IN)
				->whereId('IN', new \financialYear\AccrualModel()->select('invoicing')->whereInvoicing('!=', NULL)->getSql())
				->exists()
		);

	}

	/**
	 * Ce que les règlements précédents ont payé de la pièce, et basculé de sa TVA par compte et par taux. La reprise d'un
	 * rejet, au 44552, ne se lit que par taux (getFlippedByPart()). `credit` est ce qu'en soldent les avoirs à son numéro.
	 * Un règlement se reconnaît au numéro de la pièce, sur sa ligne du fournisseur ou sur sa bascule, qui le porte
	 * toujours. NULL quand une autre pièce du fournisseur porte le même numéro et que le lettrage ne dit pas laquelle un
	 * règlement a payée.
	 */
	private static function getSettledBefore(array $piece, \thirdParty\ThirdParty $eThirdParty, array $settlement): ?array {

		$before = ['paidBefore' => 0.0, 'paidGap' => 0.0, 'credit' => 0.0, 'flipped' => [], 'reversed' => [], 'payments' => []];

		// Sans numéro, rien ne relie un règlement précédent à la pièce : seul un règlement entier la solde
		if($piece['document'] === NULL) {
			return $before;
		}

		$settlements = [];
		$letteringsOther = [];
		$isOtherOpen = FALSE;
		$credit = max(0.0, -$piece['debt']);
		$invoiced = max(0.0, $piece['debt']);

		$groups = self::getGroups(array_diff(self::getHashesByDocument($piece['document'], $eThirdParty, $settlement['hash']), [$piece['hash']]));

		foreach($groups as $hash => $cOperationGroup) {

			// Le numéro n'est propre qu'à un fournisseur. La bascule d'un associé n'en porte pas.
			$cOperation = $cOperationGroup->find(fn(\journal\Operation $eOperation) => (
				self::foldDocument($eOperation['document']) === self::foldDocument($piece['document']) and
				($eOperation['thirdParty']->empty() or $eOperation['thirdParty']->is($eThirdParty))
			));

			$cOperationDebt = self::getSupplierOperations($cOperation);

			$isCredit = self::isCredit($cOperationGroup);

			if($isCredit === FALSE and (self::isSettlement($cOperationGroup) or self::getFlips($cOperationGroup)->notEmpty())) {
				$settlements[$hash] = [$cOperationGroup, $cOperation, $cOperationDebt];
				continue;
			}

			// L'avoir qui a soldé la facture en a basculé la taxe restante, sans rien en payer. Ce qu'il a repris est à lui (`credited`).
			$cOperationFlip = self::getFlips($cOperation)->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_BUY_CLASS_PREFIX));

			if($isCredit and $cOperationFlip->notEmpty()) {
				$settlements[$hash] = [$cOperationGroup, $cOperationFlip, $cOperationDebt];
			}

			$debt = self::getTotal($cOperationDebt, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::CREDIT);

			if($debt === 0.0 or self::isCarried($hash, $cOperation->first()['financialYear'], $settlement['eFinancialYear'], $settlement['isOpening']) === FALSE) {
				continue;
			}

			$credit += max(0.0, -$debt);
			$invoiced += max(0.0, $debt);

			if($isCredit and in_array($hash, $settlement['hashesNext'], TRUE) === FALSE) {
				$before['credit'] += -$debt;
			}

			if($debt * $piece['debt'] > 0.0) {
				$letterings = self::getLetterings($cOperationDebt);
				$isOtherOpen = ($isOtherOpen or $letterings === []);
				array_push($letteringsOther, ...$letterings);
			}

		}

		$settlements = array_diff_key($settlements, array_flip($settlement['hashesNext']));

		// Entre deux factures au même numéro, rien ne dit laquelle l'avoir solde
		if($piece['debt'] !== $invoiced) {
			$before['credit'] = 0.0;
		}

		// Une facture et son avoir sous le même numéro : le remboursement de l'un n'est pas le rejet de l'autre
		if($credit > 0.0 and $invoiced > 0.0) {
			$refunds = self::getRefunds($settlements, $invoiced, $credit);
			$settlements = ($piece['debt'] > 0.0) ? array_diff_key($settlements, $refunds) : array_intersect_key($settlements, $refunds);
		}

		foreach($settlements as $hash => [$cOperationGroup, $cOperation, $cOperationDebt]) {

			$cOperationFlip = self::getFlips($cOperationGroup);
			$letterings = self::getLetterings($cOperationDebt);

			if(array_intersect($letterings, $letteringsOther) !== []) {
				continue;
			}

			if($isOtherOpen and array_intersect($letterings, $piece['letterings']) === []) {
				return NULL;
			}

			$paidBefore = $before['paidBefore'];
			$cOperationUnlinked = $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['operation']->empty());
			$flipped = self::getTotal($cOperationUnlinked, PendingLib::WAITING_CLASSES, \journal\Operation::CREDIT);

			foreach($cOperationUnlinked as $eOperation) {

				if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \account\AccountSetting::VAT_ASSET_CLASS])) {
					$key = $eOperation['accountNumber'].' '.(float)$eOperation['vatRate'];
					$before['flipped'][$key] = round(($before['flipped'][$key] ?? 0.0) + self::getSigned($eOperation, \journal\Operation::DEBIT), 2);
				} else if($eOperation['vatRate'] > 0.0 and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS)) {
					$key = (string)(float)$eOperation['vatRate'];
					$before['reversed'][$key] = round(($before['reversed'][$key] ?? 0.0) + self::getSigned($eOperation, \journal\Operation::CREDIT), 2);
				}

			}

			// Sa ligne nomme une autre facture qu'il bascule : il n'a rien payé de celle-ci (getOtherRejections())
			$documentsSettled = array_filter(array_map(self::foldDocument(...), self::getSupplierOperations($cOperationGroup)->getColumn('document')));

			if($cOperationDebt->empty() and array_intersect($documentsSettled, array_map(self::foldDocument(...), $cOperationFlip->getColumn('document'))) !== []) {
				continue;
			}

			// Sans le numéro sur sa ligne, un règlement qui ne bascule qu'une pièce la paie de tout son montant
			if($cOperationDebt->empty() and count(array_unique($cOperationFlip->getColumn('document'))) === 1) {
				$cOperationDebt = self::getSupplierOperations($cOperationGroup)->find(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->is($eThirdParty));
			}

			if($cOperationDebt->notEmpty()) {

				$ratio = self::getPaidRatio($cOperationGroup, isAssociate: $cOperationFlip->notEmpty());
				$before['paidBefore'] += self::getTotal($cOperationDebt, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::DEBIT) * $ratio;

			} else if(($waiting = self::getTotal($piece['cOperation'], PendingLib::WAITING_CLASSES, \journal\Operation::DEBIT)) !== 0.0) {

				// La taxe est arrondie au centime : le payé qui s'en déduit l'est à la dette d'un centime de taxe
				$before['paidBefore'] += $piece['debt'] * $flipped / $waiting;
				$before['paidGap'] += abs($piece['debt'] / $waiting) * 0.01;

			}

			$before['paidBefore'] = round($before['paidBefore'], 2);
			$before['payments'][$hash] = ['date' => $cOperationGroup->first()['date'], 'paid' => round($before['paidBefore'] - $paidBefore, 2)];

		}

		$before['flipped'] = array_filter($before['flipped'], fn(float $amount) => $amount !== 0.0);

		return $before;

	}

	/**
	 * Parmi les règlements d'un numéro que portent une facture et son avoir, ceux de l'avoir. Ils ne basculent rien : ce sont
	 * les sommes que rend le fournisseur, dans la limite de l'avoir et de ce qui est payé au-delà du net, puis leurs rejets.
	 *
	 * @param array<string, array{\Collection, \Collection, \Collection}> $settlements Le groupe, ses lignes à ce numéro, et celles du fournisseur
	 */
	private static function getRefunds(array $settlements, float $invoiced, float $credit): array {

		$lines = [];

		foreach($settlements as $hash => [$cOperationGroup, , $cOperationDebt]) {

			$paid = round(self::getTotal($cOperationDebt, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::DEBIT) * self::getPaidRatio($cOperationGroup), 2);

			if($paid !== 0.0) {
				$lines[] = [$cOperationDebt->first()['date'], $paid < 0.0, $hash, $paid, self::getFlips($cOperationGroup)->notEmpty()];
			}

		}

		sort($lines);

		$refunds = [];
		$refunded = 0.0;
		$paidInvoice = 0.0;

		foreach($lines as [, , $hash, $paid, $hasFlip]) {

			$after = round($refunded - $paid, 2);
			$limit = ($paid < 0.0) ? min($credit, round($paidInvoice - $invoiced + $credit, 2)) : $credit;

			if($hasFlip === FALSE and $after >= 0.0 and $after <= $limit) {
				$refunds[$hash] = TRUE;
				$refunded = $after;
			} else {
				$paidInvoice += $paid;
			}

		}

		return $refunds;

	}

	/**
	 * Ce qui a basculé de chaque part de la pièce, rejets déduits. Le 44552 ne dit pas le compte de la déduction qu'il
	 * reprend : sous un même taux, la reprise est répartie selon ce que chaque part a basculé. NULL quand aucune part de la
	 * pièce n'a pu être reprise.
	 */
	private static function getFlippedByPart(array $piece, array $parts): ?array {

		$flipped = $piece['flipped'];

		foreach($piece['reversed'] as $vatRate => $amount) {

			$partsReversible = array_filter($parts, fn(array $part) => $part['isGoods'] === FALSE);
			$left = array_intersect_key($flipped, array_filter($partsReversible, fn(array $part) => $part['vatRate'] === (float)$vatRate));

			// Plusieurs factures : le règlement déduit à ce taux a pu être supprimé, la reprise vaut alors pour les autres taux
			if(array_sum($left) <= 0.0 and ($piece['invoices'] !== [] or $piece['isSettledOnly'])) {
				$left = array_intersect_key($flipped, $partsReversible);
			}

			if(array_sum($left) <= 0.0) {
				return NULL;
			}

			foreach($left as $key => $part) {

				$reversed = round($amount * $part / array_sum($left), 2);

				$flipped[$key] = round($flipped[$key] - $reversed, 2);
				$amount -= $reversed;
				unset($left[$key]);

			}

		}

		return $flipped;

	}

	/**
	 * Les bascules d'une pièce : au prorata de tout ce qui en est payé, moins ce que les règlements précédents ont déjà
	 * basculé, et tout le reste quand la dette est soldée. Un rejet reprend ce qu'il rend impayé, sauf pour un bien, dont
	 * la déduction reste acquise (CGI, annexe II, art. 207, I) : le règlement suivant ne bascule alors que le reste.
	 *
	 * La reprise va au 44552, TVA antérieurement déduite à reverser (notice 3310-CA3-SD 2026, ligne 15), même quand la
	 * déduction est de la même période : la ligne déductible d'une période sans autre achat serait sinon négative.
	 *
	 * Le remboursement d'un avoir ne bascule rien : la taxe en est reprise dès l'avoir (getCreditFlips()).
	 *
	 * @param array $pieces Les pièces que paie le même règlement, par groupe et numéro
	 * @return list<array{account: string, waiting: string, vatRate: float, amount: float, max: float, isRejected: bool}> Une bascule nulle comprise, `max` étant ce qu'elle peut atteindre
	 */
	private static function getPieceFlips(array $piece, \thirdParty\ThirdParty $eThirdParty, array $settlement, array $pieces): array {

		if($piece['debt'] < 0.0) {
			return [];
		}

		$parts = self::getParts($piece);
		$flipped = self::getFlippedByPart($piece, $parts);

		$isRejected = ($piece['paid'] < 0.0);
		$isSettled = self::isSettled($piece);

		if(
			// Une bascule précédente sous un autre compte ou un autre taux que ceux de la pièce : rien ne dit ce qui en reste
			$flipped === NULL or
			array_diff_key($flipped, $parts) !== [] or
			// Sans numéro, un règlement partiel n'en connaît pas de précédent, sauf seul à seul avec la pièce
			($piece['document'] === NULL and ($isRejected or ($isSettled === FALSE and $piece['isAlone'] === FALSE))) or
			($isRejected === FALSE and $isSettled === FALSE and self::hasOtherRate($parts, $eThirdParty, $settlement, $pieces))
		) {
			return [];
		}

		$flips = [];

		foreach($parts as $key => $part) {

			$amount = round(self::getDue($piece, $part) - ($flipped[$key] ?? 0.0), 2);

			if($isRejected and $part['isGoods']) {
				continue;
			}

			// Un règlement ne reprend jamais une taxe déjà basculée, un rejet n'en bascule jamais
			$flips[] = [
				'amount' => ($amount * $part['amount'] * ($isRejected ? -1 : 1) > 0.0) ? $amount : 0.0,
				'max' => $isRejected ? ($flipped[$key] ?? 0.0) : round($part['amount'] - ($flipped[$key] ?? 0.0), 2),
				'isRejected' => $isRejected,
				'account' => $isRejected ? \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS : $part['account'],
			] + $part;

		}

		return $flips;

	}

	/**
	 * Un avoir du fournisseur attend-il sous un autre taux que ceux de la pièce ? Payée en partie, elle peut l'avoir été
	 * avoir déduit, et la taxe de l'avoir ne se répartit pas sur tous ses taux (BOI-TVA-DED-40-10-20, § 80).
	 */
	private static function hasOtherRate(array $parts, \thirdParty\ThirdParty $eThirdParty, array $settlement, array $pieces): bool {

		$vatRates = array_column($parts, 'vatRate');

		foreach(array_diff_key(self::getCreditNotes($settlement, $eThirdParty), $pieces) as $creditNote) {

			// Un taux qui ne se lit pas vaut un autre taux
			if(self::hasUnreadCredit([$creditNote])) {
				return TRUE;
			}

			array_push($vatRates, ...array_column(self::getCreditLeft($creditNote), 'vatRate'));

			if(count(array_unique($vatRates)) > 1) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/** Les parts d'un avoir qui réduisent encore l'attente, sans ce qu'il a repris. Sans taux lisible, une part par compte d'attente. */
	private static function getCreditLeft(array $creditNote): array {

		$deducted = self::getDeductedByRate([$creditNote]);
		$parts = self::getParts($creditNote) ?: array_map(fn(string $waiting) => [
			'waiting' => $waiting,
			'vatRate' => (float)array_key_first($deducted),
			'amount' => self::getTotal($creditNote['cOperation'], [$waiting], \journal\Operation::DEBIT),
		], PendingLib::WAITING_CLASSES);

		foreach($parts as $key => $part) {

			$vatRate = (string)$part['vatRate'];
			$amount = max($part['amount'], $deducted[$vatRate] ?? 0.0);

			$parts[$key]['amount'] = round($part['amount'] - $amount, 2);
			$deducted[$vatRate] = round(($deducted[$vatRate] ?? 0.0) - $amount, 2);

		}

		return array_filter($parts, fn(array $part) => $part['amount'] !== 0.0);

	}

	/** Les avoirs dont la TVA est passée en attente, pour un fournisseur avec le taux des factures qu'ils réduisent (fillCreditRate()). */
	private static function getCreditNotes(array $settlement, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): array {

		$creditNotes = array_filter(self::getWaitingPieces($settlement, $eThirdParty, isCreditNote: TRUE), fn(array $piece) => ($piece['debt'] < 0.0));

		foreach($creditNotes as $key => $creditNote) {
			if($eThirdParty->notEmpty() and self::hasUnreadCredit([$creditNote])) {
				$creditNotes[$key] = first(self::getScopes([$key => $creditNote], $eThirdParty, $settlement))['pieces'][$key];
			}
		}

		return $creditNotes;

	}

	/** L'exercice du règlement et le précédent, dont les pièces peuvent encore être dues. */
	private static function getFinancialYearIds(array $settlement): array {

		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($settlement['eFinancialYear']);

		return array_filter([$settlement['eFinancialYear']['id'], $eFinancialYearPrevious->empty() ? NULL : $eFinancialYearPrevious['id']]);

	}

	/** Les factures et les avoirs dont la TVA est passée en attente, dans l'exercice du règlement et le précédent. */
	private static function getWaitingPieces(array $settlement, \thirdParty\ThirdParty $eThirdParty, bool $isCreditNote = FALSE): array {

		$financialYearIds = self::getFinancialYearIds($settlement);

		$cOperation = \journal\Operation::model()
			->select(['hash', 'document', 'thirdParty', 'type', 'financialYear'])
			->whereFinancialYear('IN', $financialYearIds)
			->whereThirdParty('!=', NULL)
			->whereThirdParty($eThirdParty, if: $eThirdParty->notEmpty())
			->whereType(\journal\Operation::DEBIT, if: $isCreditNote)
			->whereIsOpening(FALSE)
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
			->whereHash('IN', new \journal\OperationModel()
				->select('hash')
				->whereFinancialYear('IN', $financialYearIds)
				->whereType(\journal\Operation::CREDIT, if: $isCreditNote)
				->whereIsOpening(FALSE)
				->whereHash('!=', NULL)
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition(PendingLib::WAITING_CLASSES))
				->getSql())
			// Un règlement porte l'attente aussi, par sa bascule
			->whereHash('NOT IN', new \journal\OperationModel()
				->select('hash')
				->whereFinancialYear('IN', $financialYearIds)
				->whereHash('!=', NULL)
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition([...self::PAYMENT_CLASSES, \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS]))
				->getSql())
			->group(['hash', 'document', 'thirdParty', 'type', 'financialYear'])
			->getCollection();

		$references = [];

		foreach($cOperation as $eOperation) {

			// Une dette que l'ouverture contre-passe n'est pas un avoir du fournisseur
			if(self::isDebtReversal($eOperation)) {
				continue;
			}

			// Un avoir qui s'écrit après n'a encore rien réduit
			if($eOperation['type'] === \journal\Operation::DEBIT and in_array($eOperation['hash'], $settlement['hashesNext'], TRUE)) {
				continue;
			}

			$references[$eOperation['thirdParty']['id']] ??= ['eThirdParty' => $eOperation['thirdParty'], 'pieces' => []];
			$references[$eOperation['thirdParty']['id']]['pieces'][] = [$eOperation['hash'], $eOperation['document']];

		}

		$pieces = [];

		foreach($references as ['eThirdParty' => $eSupplier, 'pieces' => $piecesSupplier]) {
			$pieces += self::getPieces($piecesSupplier, $eSupplier, $settlement);
		}

		return $pieces;

	}

	/**
	 * Le compte d'attente couvre-t-il ce que le règlement bascule ? Une bascule déjà passée à la main ne dit pas toujours
	 * de quelle pièce : elle se voit au solde du compte. Les avoirs en attente, qui le réduisent, s'y rajoutent, ceux sans
	 * fournisseur compris (getUnnamedCredit()).
	 */
	private static function isCovered(array $flips, array $settlement, array $pieces): bool {

		$creditNotes = NULL;

		foreach(PendingLib::WAITING_CLASSES as $waiting) {

			$needed = round(array_sum(array_column(array_filter($flips, fn(array $flip) => $flip['waiting'] === $waiting), 'amount')), 2);

			if($needed <= 0.0) {
				continue;
			}

			$balance = \journal\Operation::model()
				->select(['amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -1 * amount))', 'float')])
				->whereFinancialYear($settlement['eFinancialYear'])
				->whereAccountLabel('LIKE', $waiting.'%')
				->get()['amount'] ?? 0.0;

			// Sans ce que ce règlement et les suivants y ont déjà pris ou rendu
			$balance -= \journal\Operation::model()
				->select(['amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -1 * amount))', 'float')])
				->whereFinancialYear($settlement['eFinancialYear'])
				->whereAccountLabel('LIKE', $waiting.'%')
				->whereHash('IN', [$settlement['hash'], ...$settlement['hashesNext']])
				->get()['amount'] ?? 0.0;

			if($needed <= round($balance, 2)) {
				continue;
			}

			$creditNotes ??= array_diff_key(self::getCreditNotes($settlement), $pieces);

			foreach($creditNotes as $creditNote) {

				foreach(self::getCreditLeft($creditNote) as $part) {

					if($part['waiting'] === $waiting) {
						$balance -= $part['amount'];
					}

				}

			}

			$balance += self::getUnnamedCredit($settlement, $waiting);

			if($needed > round($balance, 2)) {
				return FALSE;
			}

		}

		return TRUE;

	}

	/**
	 * Ce que retirent à ce compte les avoirs que la clôture a constatés au 408, faute de fournisseur : getWaitingPieces() ne
	 * lit que les dettes d'un fournisseur connu. Celui que l'ouverture a contre-passé n'en retire plus rien, ni celui qu'elle n'a pas
	 * encore repris. Rien n'est rajouté quand la structure a elle-même écrit à ce compte (isWaitingAdjusted()), ni
	 * quand il s'est ouvert sur un autre solde que celui de la clôture (isWaitingCarried()).
	 */
	private static function getUnnamedCredit(array $settlement, string $waiting): float {

		$cOperationDebt = \journal\Operation::model()
			->select(['id', 'hash', 'amount', 'financialYear'])
			->whereFinancialYear('IN', self::getFinancialYearIds($settlement))
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL)
			->whereType(\journal\Operation::DEBIT)
			->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS.'%')
			->getCollection();

		$groups = self::getGroups(array_unique($cOperationDebt->getColumn('hash')));
		$amount = 0.0;

		foreach($cOperationDebt as $eOperationDebt) {

			if(
				self::isCarried($eOperationDebt['hash'], $eOperationDebt['financialYear'], $settlement['eFinancialYear'], $settlement['isOpening']) === FALSE or
				self::isDebtReversed(new \Collection([$eOperationDebt]), [\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS])
			) {
				continue;
			}

			$cOperation = $groups[$eOperationDebt['hash']];
			$ids = self::getAccruedInvoices($cOperation)[$eOperationDebt['id']];

			$amount += self::getTotal($cOperation->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $ids, TRUE)), [$waiting], \journal\Operation::CREDIT);

		}

		return (
			$amount > 0.0 and
			self::isWaitingCarried($settlement['eFinancialYear'], $waiting) and
			self::isWaitingAdjusted($settlement['eFinancialYear'], $waiting) === FALSE
		) ? round($amount, 2) : 0.0;

	}

	/**
	 * Le compte s'est-il ouvert sur la seule taxe que la clôture précédente a constatée ? Un ancien solde couvre des factures
	 * dont la taxe a déjà été déduite.
	 */
	private static function isWaitingCarried(\financialYear\FinancialYear $eFinancialYear, string $waiting): bool {

		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

		$getModel = fn(\financialYear\FinancialYear $eFinancialYearOperation) => \journal\Operation::model()
			->select(['amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -1 * amount))', 'float')])
			->whereFinancialYear($eFinancialYearOperation)
			->whereAccountLabel('LIKE', $waiting.'%');

		$opened = $getModel($eFinancialYear)
			->whereIsOpening(TRUE)
			->get()['amount'] ?? 0.0;

		$closed = $getModel($eFinancialYearPrevious)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL)
			->get()['amount'] ?? 0.0;

		return (round($opened, 2) === round($closed, 2));

	}

	/**
	 * La structure a-t-elle écrit elle-même à ce compte dans l'exercice, hors clôture, ouverture et déclaration ? Un achat, un
	 * avoir, leur règlement et son rejet y inscrivent la taxe du côté opposé à la dette du fournisseur, avec une ligne d'achat
	 * ou de paiement. Une autre écriture a pu déduire la taxe d'une facture ou annuler celle d'un avoir, comme celle qui solde
	 * un avoir au 408 autrement que par son remboursement, et rien ne dit laquelle.
	 */
	private static function isWaitingAdjusted(\financialYear\FinancialYear $eFinancialYear, string $waiting): bool {

		$toPay = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS;
		$getBalance = fn(array $classes) => new \Sql('SUM(IF('.\journal\ThirdPartyBalanceLib::getClassesCondition($classes).', IF(type = "'.\journal\Operation::DEBIT.'", amount, -1 * amount), 0))', 'float');

		$hashes = \journal\Operation::model()
			->select([
				'hash',
				'vat' => $getBalance([$waiting]),
				'debt' => $getBalance(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES),
				'toPay' => $getBalance([$toPay]),
				'purchased' => $getBalance(self::PURCHASE_CLASSES),
				'paid' => $getBalance([...self::PAYMENT_CLASSES, \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS]),
			])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(FALSE)
			->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL)
			->whereHash('NOT LIKE', '%'.self::HASH_LETTERS_REVERSED)
			->whereHash('IN', new \journal\OperationModel()
				->select('hash')
				->whereFinancialYear($eFinancialYear)
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition([$waiting, $toPay]))
				->getSql())
			->group('hash')
			->getCollection()
			->find(function(\journal\Operation $eOperation) {

				$hasVat = (round($eOperation['vat'], 2) !== 0.0);
				$isPaid = (round($eOperation['paid'], 2) !== 0.0);
				$isPurchased = (round($eOperation['purchased'], 2) !== 0.0);

				return (
					($hasVat and (round($eOperation['vat'] * $eOperation['debt'], 2) >= 0.0 or ($isPaid or $isPurchased) === FALSE)) or
					(round($eOperation['toPay'], 2) < 0.0 and ($hasVat or $isPaid === FALSE))
				);

			})
			->getColumn('hash');

		return (array_diff($hashes, DeclarationPurchaseLib::getEntryHashes($hashes)) !== []);

	}

	/**
	 * Les deux lignes d'une bascule, dans le groupe du règlement, sans écriture liée. Elles portent le numéro et le
	 * fournisseur de la pièce, que lisent les règlements suivants. Celles d'un rejet sont les mêmes, en sens inverse.
	 */
	private static function createFlip(array $flip, \bank\Cashflow $eCashflow): void {

		$eOperationSettled = $flip['eOperationSettled'];

		[$type, $typeWaiting] = ($flip['amount'] > 0.0)
			? [\journal\Operation::DEBIT, \journal\Operation::CREDIT]
			: [\journal\Operation::CREDIT, \journal\Operation::DEBIT];

		foreach([
			[$flip['waiting'], $typeWaiting, 0.0, \journal\Operation::VAT_HC],
			[$flip['account'], $type, $flip['vatRate'], \journal\Operation::VAT_STD_DEDUCTIBLE],
		] as [$account, $typeLine, $vatRate, $vatRule]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $eOperationSettled['financialYear']['id'],
				'date' => $eOperationSettled['date'],
				'paymentDate' => $eOperationSettled['paymentDate'],
				'paymentMethod' => $eOperationSettled['paymentMethod']->empty() ? NULL : $eOperationSettled['paymentMethod']['id'],
				'accountNumber' => $account,
				'accountLabel' => \account\AccountLabelLib::pad($account),
				'journalCode' => $eOperationSettled['journalCode']->empty() ? NULL : $eOperationSettled['journalCode']['id'],
				'hash' => $eOperationSettled['hash'],
				'operation' => NULL,
				'thirdParty' => $flip['eThirdParty']['id'],
				'description' => $eOperationSettled['description'],
				'type' => $typeLine,
				'amount' => abs($flip['amount']),
				'document' => $flip['document'],
				// Un règlement sans numéro n'a pas de date de pièce, sa bascule en a un
				'documentDate' => ($flip['document'] === NULL) ? NULL : ($eOperationSettled['documentDate'] ?? $eOperationSettled['date']),
				'vatRate' => $vatRate,
				'vatAccountNumber' => NULL,
				'vatRule' => $vatRule,
			], $eCashflow);

		}

	}

	/**
	 * La TVA en attente de la pièce, par compte déductible et par taux. Une ligne liée à sa charge en donne le taux et le
	 * compte. Une écriture de clôture ne garde ni l'un ni l'autre : le taux vient du justificatif, puis des charges de la
	 * pièce, et le compte de la nature de ses lignes. Rend un tableau vide quand ils ne se lisent pas. Un bien se
	 * reconnaît à son compte, comme dans `preaccounting\FecLib`. Mêlé à une prestation sous un même taux, il en suit la
	 * règle. Le compte d'une immobilisation ne dit pas si elle est une prestation : elle en suit la règle aussi, quel que
	 * soit le compte où sa taxe attend.
	 *
	 * @return array<string, array{account: string, waiting: string, vatRate: float, amount: float, isGoods: bool}>
	 */
	private static function getParts(array $piece): array {

		if($piece['invoices'] !== []) {

			$parts = self::getPartsOfInvoices($piece['invoices']);

			return isset($piece['flipped']) ? self::getPartsWithDeducted($piece, $parts) : $parts;

		}

		$parts = [];
		$unlinked = [];

		$plan = VatLib::getAccountingPlan($piece['eFinancialYear']);
		$isGoods = fn(array $accountLabels): bool => array_all(
			$accountLabels,
			fn(string $accountLabel) => \preaccounting\FecLib::isVatPendingOnAccount(\account\AccountSetting::VAT_BUY_PENDING_CLASS, $plan, $accountLabel) === FALSE
		);

		$add = function(array $accountLabels, string $waiting, float $vatRate, float $amount) use(&$parts, $isGoods): bool {

			$account = self::getDeductibleAccount($accountLabels);

			$key = $account.' '.$vatRate;

			// Le même taux en attente sur les deux comptes : ce qu'un règlement en a basculé ne se répartit pas
			if($vatRate <= 0.0 or (isset($parts[$key]) and $parts[$key]['waiting'] !== $waiting)) {
				return FALSE;
			}

			$parts[$key] ??= ['account' => $account, 'waiting' => $waiting, 'vatRate' => $vatRate, 'amount' => 0.0, 'isGoods' => TRUE];
			$parts[$key]['isGoods'] = (
				$parts[$key]['isGoods'] and
				$account !== \account\AccountSetting::VAT_ASSET_CLASS and
				$isGoods($accountLabels)
			);
			$parts[$key]['amount'] = round($parts[$key]['amount'] + $amount, 2);

			return TRUE;

		};

		foreach($piece['cOperation'] as $eOperation) {

			foreach(PendingLib::WAITING_CLASSES as $waiting) {

				if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $waiting) === FALSE) {
					continue;
				}

				$amount = self::getSigned($eOperation, \journal\Operation::DEBIT);

				if($eOperation['operation']->empty()) {
					$unlinked[$waiting] = round(($unlinked[$waiting] ?? 0.0) + $amount, 2);
				} else if($add([$eOperation['operation']['accountLabel']], $waiting, (float)$eOperation['operation']['vatRate'] ?: ($piece['vatRate'] ?? 0.0), $amount) === FALSE) {
					return [];
				}

			}

		}

		$unlinked = array_filter($unlinked, fn(float $amount) => $amount !== 0.0);

		if($unlinked === []) {
			return $parts;
		}

		$accountLabels = [];
		$vatRates = [];

		foreach($piece['cOperation'] as $eOperation) {

			if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::PURCHASE_CLASSES)) {
				$accountLabels[] = $eOperation['accountLabel'];
				$vatRates[] = (float)$eOperation['vatRate'];
			}

		}

		// Deux attentes sans charge liée : le taux de chacune ne se lit pas
		if(self::getDeductibleAccount($accountLabels) === NULL or count($unlinked) > 1) {
			return [];
		}

		$waiting = (string)array_key_first($unlinked);

		foreach(self::getRates($piece, abs($unlinked[$waiting]), $vatRates) as [$vatRate, $amount]) {

			if($add($accountLabels, $waiting, $vatRate, ($unlinked[$waiting] < 0.0) ? -$amount : $amount) === FALSE) {
				return [];
			}

		}

		return $parts;

	}

	/** Le compte déductible de ces lignes : 44562 pour une immobilisation, 44566 sinon, NULL quand elles se mêlent. */
	private static function getDeductibleAccount(array $accountLabels): ?string {

		$accounts = array_unique(array_map(fn(string $accountLabel) => (
			\account\AccountLabelLib::isFromClass($accountLabel, (string)\account\AccountSetting::ASSET_GENERAL_CLASS) ?
				\account\AccountSetting::VAT_ASSET_CLASS :
				\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT
		), $accountLabels));

		return (count($accounts) === 1) ? first($accounts) : NULL;

	}

	/**
	 * Les factures d'un même fournisseur que la clôture a constatées sous un seul numéro, chacune avec sa dette et sa taxe par
	 * compte et par taux. Vide quand la pièce n'en réunit pas plusieurs, quand sa taxe se lit déjà sans elles, ou dès que l'une
	 * n'a pas de justificatif de son montant et de sa taxe au centime.
	 *
	 * @return list<array{debt: float, proofIds: list<int>, parts: array, vat: array<string, float>}>
	 */
	private static function getInvoices(array $piece): array {

		if(\journal\OperationLib::isAccrualHash($piece['hash']) === FALSE) {
			return [];
		}

		$accrued = self::getAccruedInvoices($piece['cOperation']);

		if(count($accrued) < 2 or self::getParts($piece) !== []) {
			return [];
		}

		$cProof = self::getPieceProofs($piece);

		if($cProof->count() !== count($accrued)) {
			return [];
		}

		$getVatRates = fn(\proof\Proof $eProof): array => array_values(array_filter(\proof\WritingLib::getRates($eProof), fn(array $rate) => ($rate['rate'] > 0.0 and $rate['amount'] > 0.0)));
		$invoices = [];

		foreach($accrued as $ids) {

			$cOperation = $piece['cOperation']->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $ids, TRUE));
			$debt = self::getTotal($cOperation, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::CREDIT);
			$waiting = self::getTotal($cOperation, PendingLib::WAITING_CLASSES, \journal\Operation::DEBIT);

			$cProofInvoice = $cProof->find(fn(\proof\Proof $eProof) => (
				round((float)$eProof['amount'], 2) === $debt and
				round(array_sum(array_column($getVatRates($eProof), 'amount')), 2) === $waiting
			));

			$vatRates = array_unique(array_map(fn(\proof\Proof $eProof) => array_map(fn(array $rate) => [$rate['rate'], $rate['amount']], $getVatRates($eProof)), iterator_to_array($cProofInvoice, FALSE)), SORT_REGULAR);

			// Un avoir au même numéro, ou deux factures du même total et de la même taxe à des taux différents
			if($debt <= 0.0 or count($vatRates) !== 1) {
				return [];
			}

			$parts = self::getParts(['cOperation' => $cOperation, 'vatRates' => first($vatRates)] + $piece);

			if(round(array_sum(array_column($parts, 'amount')), 2) !== $waiting) {
				return [];
			}

			$invoices[] = ['debt' => $debt, 'proofIds' => $cProofInvoice->getIds(), 'parts' => $parts, 'vat' => array_map(fn(array $part) => $part['amount'], $parts)];

		}

		return (self::getPartsOfInvoices($invoices) === []) ? [] : $invoices;

	}

	/**
	 * La clôture a-t-elle constaté sous ce numéro plusieurs factures dont un justificatif manque ? Le taux lu est celui des
	 * autres : la taxe n'est déduite qu'une fois tout payé, sauf si ce taux est, à un centime d'arrondi près, celui de chacune.
	 */
	private static function isSettledOnly(array $piece): bool {

		if($piece['invoices'] !== [] or \journal\OperationLib::isAccrualHash($piece['hash']) === FALSE) {
			return FALSE;
		}

		$accrued = self::getAccruedAmounts($piece);

		if(count($accrued) < 2) {
			return FALSE;
		}

		$parts = self::getParts($piece);

		if(count($parts) !== 1) {
			return TRUE;
		}

		$vatRate = first($parts)['vatRate'];

		return array_any($accrued, fn(array $invoice) => abs($invoice['waiting'] - $invoice['debt'] * $vatRate / (100 + $vatRate)) >= 0.015);

	}

	/**
	 * Un justificatif du montant d'une facture énonce-t-il une autre taxe que la sienne, à un centime d'arrondi près ? La taxe
	 * déductible est celle de la facture (CGI, art. 271, II, 1, a) : celle de tout le numéro attend, même une fois tout payé.
	 * Seul à ce numéro, le justificatif ne la retient pas.
	 */
	private static function isContested(array $piece): bool {

		$accrued = self::getAccruedAmounts($piece);
		$cProof = self::getPieceProofs($piece);

		return ($cProof->count() > 1 and $cProof->contains(function(\proof\Proof $eProof) use($accrued): bool {

			$rates = \proof\WritingLib::getRates($eProof);
			$vat = array_sum(array_column($rates, 'amount'));
			$invoices = array_filter($accrued, fn(array $invoice) => $invoice['debt'] === round((float)$eProof['amount'], 2));

			// Sans taux lu, il ne dit rien de la taxe ; celle d'un avoir est lue sans son signe
			return ($rates !== [] and $invoices !== [] and array_all($invoices, fn(array $invoice) => abs(abs($invoice['waiting']) - $vat) >= 0.015));

		}));

	}

	/**
	 * La dette et la taxe en attente de chaque facture que la clôture a constatée dans la pièce.
	 *
	 * @return list<array{debt: float, waiting: float}>
	 */
	private static function getAccruedAmounts(array $piece): array {

		return array_map(function(array $ids) use($piece): array {

			$cOperation = $piece['cOperation']->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $ids, TRUE));

			return [
				'debt' => self::getTotal($cOperation, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES, \journal\Operation::CREDIT),
				'waiting' => self::getTotal($cOperation, PendingLib::WAITING_CLASSES, \journal\Operation::DEBIT),
			];

		}, array_values(self::getAccruedInvoices($piece['cOperation'])));

	}

	/**
	 * Une déduction qui dépasse la taxe de son taux, écrite quand un justificatif manquait à ce numéro : ce qui dépasse compte
	 * pour les autres taux, et le tout ne déduit jamais plus que la taxe des factures. Son taux peut n'être celui d'aucune
	 * facture (getClosestRate()) : il a alors sa part, pour qu'un rejet la reprenne.
	 */
	private static function getPartsWithDeducted(array $piece, array $parts): array {

		foreach(array_diff_key($piece['flipped'], $parts) as $key => $amount) {

			[$account, $vatRate] = explode(' ', $key);
			$partsAccount = array_filter($parts, fn(array $part) => $part['account'] === $account);

			if($partsAccount !== []) {
				$parts[$key] = ['vatRate' => (float)$vatRate, 'amount' => 0.0, 'isGoods' => array_all($partsAccount, fn(array $part) => $part['isGoods'])] + first($partsAccount);
			}

		}

		$flipped = self::getFlippedByPart($piece, $parts) ?? [];

		foreach(array_keys($parts) as $key) {

			$excess = round(($flipped[$key] ?? 0.0) - $parts[$key]['amount'], 2);

			foreach(array_keys($parts) as $keyOther) {

				$moved = max(0.0, min($excess, round($parts[$keyOther]['amount'] - ($flipped[$keyOther] ?? 0.0), 2)));

				$parts[$keyOther]['amount'] = round($parts[$keyOther]['amount'] - $moved, 2);
				$parts[$key]['amount'] = round($parts[$key]['amount'] + $moved, 2);
				$excess = round($excess - $moved, 2);

			}

		}

		return $parts;

	}

	/** getParts() de plusieurs factures, vide quand un même taux attend sur deux comptes. */
	private static function getPartsOfInvoices(array $invoices): array {

		$parts = [];

		foreach($invoices as $invoice) {
			foreach($invoice['parts'] as $key => $part) {

				if(isset($parts[$key]) === FALSE) {
					$parts[$key] = $part;
					continue;
				}

				if($parts[$key]['waiting'] !== $part['waiting']) {
					return [];
				}

				$parts[$key]['amount'] = round($parts[$key]['amount'] + $part['amount'], 2);
				$parts[$key]['isGoods'] = ($parts[$key]['isGoods'] and $part['isGoods']);

			}
		}

		return $parts;

	}

	/** Les justificatifs de la pièce à son numéro, ceux de son fournisseur quand il y en a plusieurs. */
	private static function getPieceProofs(array $piece): \Collection {

		$cProof = self::readProofs(\proof\Operation::model()->select('proof')->whereHash($piece['hash'])->getColumn('proof')->getIds())
			->find(fn(\proof\Proof $eProof) => self::foldDocument($eProof->getDocument()) === self::foldDocument($piece['document']));

		// Deux fournisseurs sous ce numéro : le justificatif est celui de la dette, et l'un des deux a pu être détaché
		if($piece['isShared'] or $cProof->count() > 1) {
			$eThirdParty = self::getSupplierOperations($piece['cOperation'])->first()['thirdParty'];
			$cProof = $cProof->find(fn(\proof\Proof $eProof) => ($eProof['thirdParty']->notEmpty() and $eProof['thirdParty']->is($eThirdParty)));
		}

		return $cProof;

	}

	/**
	 * La taxe en attente répartie par taux : ceux que lit le justificatif de la pièce, quand ils font cette taxe au
	 * centime ou qu'il n'en porte qu'un, sinon le taux unique de ses charges, et pour un avoir sans taux celui des factures
	 * qu'il réduit (fillCreditRate()). Plusieurs factures payées, dont les taux ne se lisent pas, prennent celui de getClosestRate().
	 *
	 * @param list<float> $vatRates Les taux des charges de la pièce
	 * @return list<array{float, float}> Le taux et sa taxe, vide quand ils ne se lisent pas
	 */
	private static function getRates(array $piece, float $amount, array $vatRates): array {

		// La facture d'un numéro qui en réunit plusieurs : getInvoices() a trouvé son justificatif
		if(isset($piece['vatRates'])) {
			return $piece['vatRates'];
		}

		if(($piece['isSettledOnly'] ?? FALSE) and ($piece['flipped'] ?? []) !== []) {
			return self::getRatesWithDeducted($piece, $amount, $vatRates);
		}

		$cProof = self::getPieceProofs($piece);

		if($cProof->count() === 1) {

			$rates = array_values(array_filter(\proof\WritingLib::getRates($cProof->first()), fn(array $rate) => ($rate['rate'] > 0.0 and $rate['amount'] > 0.0)));

			if(count($rates) === 1) {
				return [[$rates[0]['rate'], $amount]];
			}

			if($rates !== [] and round(array_sum(array_column($rates, 'amount')), 2) === $amount) {
				return array_map(fn(array $rate) => [$rate['rate'], $rate['amount']], $rates);
			}

		}

		$vatRates = (array_sum($vatRates) > 0.0) ? array_values(array_unique($vatRates)) : [$piece['vatRate'] ?? 0.0];

		if(count($vatRates) === 1 and $vatRates[0] > 0.0) {
			return [[$vatRates[0], $amount]];
		}

		// Plusieurs factures : une fois tout payé, un taux qui ne se lit pas ne retient plus la taxe
		if($piece['debt'] > 0.0 and ($piece['isSettledOnly'] ?? FALSE) and self::isSettled($piece)) {
			return [[self::getClosestRate($piece), $amount]];
		}

		return [];

	}

	/** Le taux de TVA le plus proche de celui que donnent la taxe et la dette de la pièce, toutes factures réunies. */
	private static function getClosestRate(array $piece): float {

		$waiting = self::getTotal($piece['cOperation'], PendingLib::WAITING_CLASSES, \journal\Operation::DEBIT);
		// Des factures de taxe seule n'ont pas de hors taxe
		$ratio = 100 * $waiting / max(0.01, $piece['debt'] - $waiting);

		$vatRates = array_filter(\product\ProductSetting::getVatRates(\structure\Structure::getConnected()), fn(int|float|null $vatRate) => $vatRate > 0.0);
		usort($vatRates, fn(int|float $a, int|float $b) => abs($a - $ratio) <=> abs($b - $ratio));

		return (float)($vatRates[0] ?? round($ratio, 2));

	}

	/**
	 * Un justificatif a pu quitter le numéro depuis la déduction : elle garde son taux, pour qu'un rejet la reprenne, et le
	 * reste de la taxe prend celui qui se lit encore.
	 *
	 * @return list<array{float, float}>
	 */
	private static function getRatesWithDeducted(array $piece, float $amount, array $vatRates): array {

		$rates = [];

		foreach($piece['flipped'] as $key => $flipped) {
			$vatRate = explode(' ', $key)[1];
			$rates[] = [(float)$vatRate, round($flipped - ($piece['reversed'][$vatRate] ?? 0.0), 2)];
		}

		$left = round($amount - array_sum(array_column($rates, 1)), 2);

		return ($left > 0.0) ? [...$rates, ...self::getRates(['flipped' => []] + $piece, $left, $vatRates)] : $rates;

	}

}
?>

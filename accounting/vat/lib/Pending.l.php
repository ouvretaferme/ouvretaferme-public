<?php
namespace vat;

/**
 * La TVA en attente d'une comptabilité d'engagement exigible au règlement : ce que portent le 44588
 * (collectée, en attente d'encaissement) et le 44589 (déductible, en attente de paiement) à une date.
 * Elle n'entre dans aucun calcul de la déclaration, qui ne la lit qu'à sa bascule
 * (VatLib::getPendingFlipOperations()) : l'écran de contrôle la montre, rien de plus.
 *
 * La même attente retient la pièce d'achat que son règlement a fait basculer (getFlipped()).
 */
class PendingLib {

	/** Les comptes où la TVA d'un achat attend : le bien constaté à la clôture (44586), la prestation non payée (44589). */
	const WAITING_CLASSES = [\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \account\AccountSetting::VAT_BUY_PENDING_CLASS];

	/**
	 * Les soldes des deux comptes d'attente à une date, à-nouveaux de l'exercice compris, chacun dans
	 * son sens normal : créditeur pour la TVA collectée, débiteur pour la TVA déductible. Un solde dans
	 * l'autre sens sort négatif.
	 *
	 * Rend un tableau vide quand il n'y a rien à montrer : porte close, ou deux soldes nuls.
	 *
	 * Les clés sont des noms et non les numéros de compte : PHP ferait d'une clé « 44588 » un entier.
	 *
	 * @return array{collected: float, deductible: float}|array{}
	 */
	public static function getBalances(\financialYear\FinancialYear $eFinancialYear, string $date): array {

		if($eFinancialYear->isAccrualEnabled() === FALSE) {
			return [];
		}

		// Débit moins crédit, par compte : un sous-compte ouvert sous un compte d'attente se range
		// sous lui
		$cOperation = \journal\Operation::model()
			->select([
				'accountLabel',
				'amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -1 * amount))', 'float'),
			])
			->whereFinancialYear($eFinancialYear)
			->whereDate('<=', $date)
			->or(
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_PENDING_CLASS.'%'),
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::VAT_BUY_PENDING_CLASS.'%'),
			)
			->group('accountLabel')
			->getCollection();

		$balances = [
			'collected' => 0.0,
			'deductible' => 0.0,
		];

		foreach($cOperation as $eOperation) {

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_SELL_PENDING_CLASS)) {
				$balances['collected'] -= $eOperation['amount'];
			} else {
				$balances['deductible'] += $eOperation['amount'];
			}

		}

		$balances = array_map(fn(float $balance) => round($balance, 2), $balances);

		if(array_filter($balances) === []) {
			return [];
		}

		return $balances;

	}

	/**
	 * La TVA en attente de cette pièce d'achat qu'un autre groupe, son règlement, a déjà passée au compte déductible,
	 * nulle quand rien n'a basculé. Refaite ou ressaisie, la pièce reporterait sa TVA au 44566 pendant que la bascule
	 * reste dans le règlement : la même taxe serait déduite deux fois, dont une avant le paiement qui la rend exigible
	 * (CGI, art. 271, I, 2 ; repris au 1er janvier 2027 par CIBS, art. L222-2).
	 *
	 * Un règlement rejeté rend la TVA à l'attente par la bascule contraire : seul le net compte, et la facture se rouvre.
	 *
	 * Le règlement se retrouve par la lettre de la pièce, par son numéro et son tiers, ou par un justificatif commun. La
	 * lettre suffit seule : elle est propre à l'exercice, et tient quand le tiers ou la pièce sont corrigés ligne par
	 * ligne.
	 *
	 * Il peut payer plusieurs factures. Une bascule est à celle dont elle porte le numéro et le tiers, et n'est comptée
	 * ici, quand c'est une autre, que pour ce qui dépasse la TVA de cette autre. Sans numéro, ou au numéro d'une facture
	 * qui n'existe plus, elle ne désigne rien et compte entière.
	 *
	 * Le régime des exercices ne compte pas : une bascule saisie à la main dans un exercice en trésorerie est déclarée comme
	 * les autres (getFlipLines()).
	 *
	 * @param bool $lock Lit la dernière version validée, dans la transaction qui réécrit ou supprime la pièce
	 * @param bool $byLettering Ne lit que les règlements réunis à la pièce par une lettre
	 */
	public static function getFlipped(string $hash, bool $lock = FALSE, bool $byLettering = FALSE): float {

		$cOperation = self::getLines([$hash], $lock);

		$cOperationSupplier = $cOperation->find(fn(\journal\Operation $eOperation) => (
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES)
		));

		// La bascule que porte un règlement n'est pas une attente
		$flipIds = self::getFlipLines($cOperation)->getIds();
		$cOperationWaiting = self::getWaitingLines($cOperation)->find(fn(\journal\Operation $eOperation) => in_array($eOperation['id'], $flipIds, TRUE) === FALSE);

		if($cOperationSupplier->empty() or $cOperationWaiting->empty()) {
			return 0.0;
		}

		$hashes = self::getSettlementHashes($hash, $cOperationSupplier, $lock, $byLettering);

		if($hashes === []) {
			return 0.0;
		}

		$types = array_unique($cOperationWaiting->getColumn('type'));
		$pieces = [];

		foreach(self::getLines($hashes, $lock)->reindex('hash') as $cOperationSettlement) {

			// Un avoir ne retient pas la facture et n'en libère aucune : sa bascule se compte de nouveau avec elle
			if(SettlementLib::isCredit($cOperationSettlement)) {
				continue;
			}

			foreach(self::getFlipLines($cOperationSettlement) as $eOperation) {

				$eOperation['thirdParty'] = SettlementLib::getFlipThirdParty($eOperation, $cOperationSettlement);

				$key = self::getPiece($eOperation);
				$pieces[$key] ??= ['flipped' => 0.0, 'eOperation' => $eOperation];
				$pieces[$key]['flipped'] += (array_diff($types, [$eOperation['type']]) !== []) ? $eOperation['amount'] : -$eOperation['amount'];

			}

		}

		$piecesOwn = array_flip(array_map(self::getPiece(...), iterator_to_array($cOperationSupplier, FALSE)));
		$flipped = array_sum(array_column(array_intersect_key($pieces, $piecesOwn), 'flipped'));
		$credit = NULL;

		foreach(array_diff_key($pieces, $piecesOwn) as ['flipped' => $flippedOther, 'eOperation' => $eOperation]) {

			$waiting = self::getWaitingOther($hash, $eOperation, $cOperationSupplier, $types, $lock);

			if($waiting !== NULL) {

				if($flippedOther > 0.0) {
					// L'avoir payé avec les factures a réduit la bascule d'autant
					$credit ??= self::getLetteredCredit($hash, $cOperationSupplier, $types, $pieces, $lock);
					$deducted = min($credit, max(0.0, $waiting));
					$credit -= $deducted;
					$waiting -= $deducted;
				}

				$flippedOther = max(0.0, $flippedOther - $waiting);

			}

			$flipped += $flippedOther;

		}

		return max(0.0, round($flipped, 2));

	}

	/** Les autres groupes que la lettre de la pièce, son numéro ou un justificatif lui relient : ses règlements, leurs rejets, d'autres factures. */
	private static function getSettlementHashes(string $hash, \Collection $cOperationSupplier, bool $lock, bool $byLettering): array {

		$hashes = ($byLettering === FALSE) ? self::getHashesByProofs($hash) : [];

		foreach($cOperationSupplier as $eOperation) {

			if($eOperation['lettering'] !== NULL) {
				array_push($hashes, ...self::getLetteredModel($hash, $eOperation, $lock)->getColumn('hash'));
			}

			if($byLettering === FALSE and $eOperation['document'] !== NULL and $eOperation['thirdParty']->notEmpty()) {
				array_push($hashes, ...SettlementLib::getHashesByDocument($eOperation['document'], $eOperation['thirdParty'], $hash, $lock));
			}

		}

		return array_values(array_unique($hashes));

	}

	/**
	 * Les autres groupes que les justificatifs de celui-ci désignent, par l'écriture, l'opération bancaire ou la ligne de
	 * caisse où ils sont rattachés.
	 */
	private static function getHashesByProofs(string $hash): array {

		$cProof = SettlementLib::getProofs($hash, []);

		if($cProof->empty()) {
			return [];
		}

		$hashes = \proof\Operation::model()
			->select('hash')
			->whereProof('IN', $cProof)
			->getColumn('hash');

		$cCashflow = \proof\Cashflow::model()
			->select('cashflow')
			->whereProof('IN', $cProof)
			->getColumn('cashflow');

		if($cCashflow->notEmpty()) {
			array_push($hashes, ...\journal\OperationCashflow::model()->select('hash')->whereCashflow('IN', $cCashflow)->getColumn('hash'));
		}

		$cCash = \proof\Cash::model()
			->select('cash')
			->whereProof('IN', $cProof)
			->getColumn('cash');

		if($cCash->notEmpty()) {
			array_push($hashes, ...array_filter(\cash\Cash::model()->select('accountingHash')->whereId('IN', $cCash)->getColumn('accountingHash')));
		}

		return array_values(array_unique(array_diff($hashes, [$hash])));

	}

	/**
	 * La TVA en attente de l'autre facture que désigne une bascule, lettrée ou non avec celle-ci, avoirs au même numéro
	 * déduits. NULL quand rien n'en porte le numéro. Une facture connue par ses seuls à-nouveaux n'a pas de montant : sous
	 * une lettre partielle toute la bascule lui revient, sous une lettre soldée elle a pu payer les deux.
	 */
	private static function getWaitingOther(string $hash, \journal\Operation $eOperation, \Collection $cOperationSupplier, array $types, bool $lock): ?float {

		if($eOperation['document'] === NULL or $eOperation['thirdParty']->empty()) {
			return NULL;
		}

		$waiting = NULL;
		$hashes = SettlementLib::getHashesByDocument($eOperation['document'], $eOperation['thirdParty'], $hash, $lock);

		foreach(($hashes === []) ? [] : self::getLines($hashes, $lock)->reindex('hash') as $hashOther => $cOperationOther) {

			if(
				(self::getFlipLines($cOperationOther)->empty() or SettlementLib::isCreditNote($cOperationOther)) and
				self::getWaitingLines($cOperationOther)->notEmpty() and
				SettlementLib::isCarried($hashOther, $cOperationOther->first()['financialYear'], \financialYear\FinancialYearLib::getById($eOperation['financialYear']['id']), FALSE)
			) {
				$waiting += self::getWaitingTotal($cOperationOther->find(fn(\journal\Operation $eOperationOther) => (
					SettlementLib::foldDocument($eOperationOther['document']) === SettlementLib::foldDocument($eOperation['document'])
				)), $types);
			}

		}

		if(
			$waiting === NULL and
			self::getSettledLines($cOperationSupplier)->empty() and
			\journal\Operation::model()
				->whereDocument($eOperation['document'])
				->whereThirdParty($eOperation['thirdParty'])
				->whereIsOpening(TRUE)
				->exists()
		) {
			return INF;
		}

		return $waiting;

	}

	/**
	 * La TVA en attente des avoirs que la lettre solde avec la facture, sauf ceux dont une bascule porte le numéro. Sous
	 * une lettre partielle, rien ne dit que l'avoir a été déduit du paiement.
	 *
	 * @param array $pieces Les pièces que désignent les bascules (getPiece())
	 */
	private static function getLetteredCredit(string $hash, \Collection $cOperationSupplier, array $types, array $pieces, bool $lock): float {

		$hashes = [];

		foreach(self::getSettledLines($cOperationSupplier) as $eOperation) {
			array_push($hashes, ...self::getLetteredModel($hash, $eOperation, $lock)->whereType('!=', $eOperation['type'])->getColumn('hash'));
		}

		$credit = 0.0;

		foreach(($hashes === []) ? [] : self::getLines(array_unique($hashes), $lock)->reindex('hash') as $cOperationOther) {

			if(self::getFlipLines($cOperationOther)->empty() or SettlementLib::isCreditNote($cOperationOther)) {
				$credit -= self::getWaitingTotal($cOperationOther->find(fn(\journal\Operation $eOperationOther) => (
					isset($pieces[self::getPiece($eOperationOther)]) === FALSE
				)), $types);
			}

		}

		return max(0.0, $credit);

	}

	private static function getSettledLines(\Collection $cOperation): \Collection {
		return $cOperation->find(fn(\journal\Operation $eOperation) => ($eOperation['lettering'] !== NULL and \journal\LetteringLib::isPartial($eOperation['lettering']) === FALSE));
	}

	/** Le total des lignes d'attente, positif dans le sens de la facture. */
	private static function getWaitingTotal(\Collection $cOperation, array $types): float {

		$total = 0.0;

		foreach(self::getWaitingLines($cOperation) as $eOperation) {
			$total += in_array($eOperation['type'], $types, TRUE) ? $eOperation['amount'] : -$eOperation['amount'];
		}

		return $total;

	}

	private static function getPiece(\journal\Operation $eOperation): string {
		return SettlementLib::foldDocument($eOperation['document']).' '.($eOperation['thirdParty']->empty() ? '' : $eOperation['thirdParty']['id']);
	}

	private static function getLetteredModel(string $hash, \journal\Operation $eOperation, bool $lock): \journal\OperationModel {

		$mOperation = new \journal\OperationModel()
			->select('hash')
			->whereHash('!=', $hash)
			->whereIsOpening(FALSE)
			->whereFinancialYear($eOperation['financialYear'])
			->whereLettering($eOperation['lettering'])
			->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES));

		if($lock) {
			$mOperation->option('for-update');
		}

		return $mOperation;

	}

	/** Les lignes de ces groupes, sans les à-nouveaux ni les extournes de l'ouverture, qui reportent une attente sans la basculer. */
	private static function getLines(array $hashes, bool $lock): \Collection {

		$mOperation = new \journal\OperationModel()
			->select(['id', 'hash', 'financialYear', 'accountLabel', 'type', 'amount', 'operation', 'document', 'thirdParty', 'lettering', 'vatRate', 'vatRule', 'isOpening'])
			->whereHash('IN', $hashes)
			->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RETAINED)
			->whereIsOpening(FALSE);

		if($lock) {
			$mOperation->option('for-update');
		}

		return $mOperation->getCollection();

	}

	private static function getWaitingLines(\Collection $cOperation): \Collection {
		return $cOperation->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::WAITING_CLASSES));
	}

	/**
	 * Les lignes d'attente qu'un groupe solde contre un compte de TVA déductible, sans écriture liée ni d'un côté ni de
	 * l'autre, et sous une règle de TVA normale : c'est ce que la déclaration lit comme une bascule
	 * (VatLib::getPendingFlipOperations()), saisie à la main comprise. SettlementLib ne reconnaît que les siennes, qui
	 * portent un taux et un montant égal des deux côtés, parce qu'elle les réécrit.
	 */
	private static function getFlipLines(\Collection $cOperation): \Collection {

		$typesDeductible = $cOperation
			->find(fn(\journal\Operation $eOperation) => (
				$eOperation['operation']->empty() and
				in_array($eOperation['vatRule'], [\journal\Operation::VAT_STD_COLLECTED, \journal\Operation::VAT_STD_DEDUCTIBLE], TRUE) and
				// La reprise d'un règlement rejeté ou d'un avoir est au 44552 (SettlementLib::writeFlip())
				\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [\account\AccountSetting::VAT_BUY_CLASS_PREFIX, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS])
			))
			->getColumn('type');

		return self::getWaitingLines($cOperation)->find(fn(\journal\Operation $eOperation) => (
			$eOperation['operation']->empty() and
			array_diff($typesDeductible, [$eOperation['type']]) !== []
		));

	}

}
?>

<?php
namespace journal;

/**
 * Le regroupement de deux groupes d'écritures déséquilibrés qui correspondent à la même opération : un mouvement tient dans
 * une écriture équilibrée (PCG, art. 1031-1). Leur somme nulle ne le prouve pas, l'écran pose la question avant.
 */
class OperationMergeLib {

	/**
	 * Ce qui empêche de regrouper ces écritures, NULL quand rien ne l'empêche. `$cOperation` porte toutes les lignes des
	 * groupes, lues par `OperationLib::getByHashes()` ou `getUnbalanced()`. `$links` est celui de `getLinks()`, qu'une liste
	 * lit une fois pour tous ses groupes. `$arguments` reçoit ceux du message, quand il en a.
	 */
	public static function getRefusal(\Collection $cOperation, ?array $links = NULL, array &$arguments = []): ?string {

		$balances = [];

		foreach($cOperation as $eOperation) {

			$refusal = $eOperation->getMergeRefusal();

			if($refusal !== NULL) {
				return $refusal;
			}

			$balances[$eOperation['hash']] = round(($balances[$eOperation['hash']] ?? 0.0) + ($eOperation['type'] === Operation::DEBIT ? $eOperation['amount'] : -1 * $eOperation['amount']), 2);

		}

		if(
			count($balances) < 2 or
			in_array(0.0, $balances, TRUE) or
			round(array_sum($balances), 2) !== 0.0
		) {
			return 'gone';
		}

		$refusal = self::getScopeRefusal($cOperation, count($balances), $arguments);

		if($refusal !== NULL) {
			return $refusal;
		}

		if(count(array_unique($cOperation->getColumn('isOpening'), SORT_REGULAR)) > 1) {
			return 'opening';
		}

		// Supprimer l'une des opérations bancaires supprimerait aussi l'écriture de l'autre
		if(count(self::getCashflowIds($cOperation)) > 1) {
			return 'cashflows';
		}

		if(self::hasMixedBilan($cOperation)) {
			return 'bilan';
		}

		$hashes = array_keys($balances);

		return self::getLinkRefusal($hashes, $links ?? self::getLinks($hashes));

	}

	/** Le refus de `getRefusal()`, levé pour le geste qui le reçoit. */
	public static function validate(\Collection $cOperation): void {

		$arguments = [];
		$refusal = self::getRefusal($cOperation, arguments: $arguments);

		if($refusal !== NULL) {
			Operation::fail('merge.'.$refusal, $arguments);
		}

	}

	/** Les deux bornes du regroupement, le nombre de groupes et la date. Les autres refus ne dépendent ni de l'un ni de l'autre. */
	private static function getScopeRefusal(\Collection $cOperation, int $groups, array &$arguments): ?string {

		if($groups > JournalSetting::MERGE_GROUPS_MAX) {
			return 'groups';
		}

		if(
			count(array_unique($cOperation->getColumn('date'))) > 1 or
			count(array_unique($cOperation->getColumnCollection('financialYear')->getIds())) > 1
		) {
			return OperationMergeDateLib::getRefusal($cOperation, $arguments);
		}

		return NULL;

	}

	/**
	 * Les journaux possibles pour le groupe réuni, un groupe n'en ayant qu'un (LPF, art. A47 A-1) : celui de la ligne de
	 * banque ou de caisse quand elle en a un, sinon ceux des écritures, entre lesquels la structure choisit.
	 */
	public static function getJournalCodes(\Collection $cOperation): \Collection {

		$cJournalCode = self::extractJournalCodes(self::getTreasuryLines($cOperation));

		return $cJournalCode->notEmpty() ? $cJournalCode : self::extractJournalCodes($cOperation);

	}

	/**
	 * L'empreinte de ce que la question montre : les écritures de chaque groupe, dont se déduisent les journaux possibles du
	 * groupe réuni, et ce qui change aux dates et à la TVA (`OperationMergeDateLib::getChange()`).
	 */
	public static function getFingerprint(\Collection $cOperation, array $dateChange): string {

		$lines = [];

		foreach($cOperation as $eOperation) {
			$lines[$eOperation['id']] = [
				$eOperation['hash'], $eOperation['date'], $eOperation['accountLabel'], $eOperation['type'], $eOperation['amount'],
				$eOperation['document'], $eOperation['description'], $eOperation['thirdParty']['id'] ?? NULL, $eOperation['journalCode']['id'] ?? NULL,
			];
		}

		return md5(json_encode([$lines, array_diff_key($dateChange, ['cOperation' => NULL])], JSON_THROW_ON_ERROR));

	}

	/**
	 * Regroupe les écritures sous un seul hash. Aucune ligne n'est créée ni supprimée, et chacune garde son compte, son
	 * montant, son numéro de pièce, son libellé et son tiers (PCG, art. 1032-1). `$fingerprint` est l'empreinte de la question
	 * à laquelle la structure a répondu (`getFingerprint()`) : ce qui est relu sous verrou doit être ce qu'elle a lu.
	 *
	 * La vue des lectures simples s'ouvre après l'attente des verrous : une validation ou une déclaration passée depuis
	 * l'ouverture de la page se voit ici.
	 */
	public static function merge(\Collection $cOperation, JournalCode $eJournalCode, ?string $fingerprint): void {

		$hashes = array_values(array_unique($cOperation->getColumn('hash')));

		$fw = new \FailWatch();

		Operation::model()->beginTransaction();

			self::lock($cOperation, self::getCashflowIds($cOperation));

			$cOperation = OperationLib::getByHashes($hashes);

			self::validate($cOperation);

			$dateChange = $fw->ok() ? OperationMergeDateLib::getChange($cOperation) : [];

			if($fw->ok() and self::getFingerprint($cOperation, $dateChange) !== $fingerprint) {
				Operation::fail('changed');
			}

			$cJournalCode = self::getJournalCodes($cOperation);

			if($cJournalCode->count() > 1) {

				$eJournalCode = $cJournalCode->find(fn(JournalCode $eJournalCodeAllowed) => $eJournalCodeAllowed->is($eJournalCode), limit: 1, default: new JournalCode());

				if($fw->ok() and $eJournalCode->empty()) {
					Operation::fail('merge.journalCode', wrapper: 'journalCode');
				}

			} else {
				$eJournalCode = $cJournalCode->first() ?? new JournalCode();
			}

			try {
				$fw->validate();
			} catch(\FailAction $action) {
				// Rien n'est écrit : `commit()` ferme ce niveau, quand `rollBack()` déferait aussi la transaction d'un appelant
				Operation::model()->commit();
				throw $action;
			}

			$eCashflow = $cOperation->find(fn(Operation $eOperation) => $eOperation['cOperationCashflow']->notEmpty(), limit: 1, default: new Operation());
			$eCashflow = $eCashflow->empty() ? new \bank\Cashflow() : $eCashflow['cOperationCashflow']->first()['cashflow'];

			// À l'engagement, un groupe seulement lié garde la lettre d'une saisie : une autre opération bancaire peut encore
			// prendre sa seconde ligne de banque, celle d'un virement entre deux comptes
			$hasCounterpart = $cOperation->contains(fn(Operation $eOperation) => $eOperation['cOperationCashflow']->notEmpty() and $eOperation->isOnlyLinked() === FALSE);

			$hashNew = OperationLib::generateHash($hasCounterpart ? JournalSetting::HASH_LETTER_ATTACH : JournalSetting::HASH_LETTER_WRITE);

			\proof\OperationMergeLib::prepare($hashes);

			foreach($hashes as $hash) {
				OperationLib::replaceHash($hash, $hashNew);
			}

			OperationLib::updateJournalCode($hashNew, $eJournalCode);

			if($dateChange !== []) {
				OperationLib::updateDates($dateChange['cOperation'], $dateChange['dateNew'], $dateChange['paymentDate'], $dateChange['documentDate']);
			}

			self::updatePayment($cOperation, $hashNew);

			if($eCashflow->notEmpty()) {
				self::linkCashflow($cOperation, $eCashflow, $hashNew);
			}

			\proof\OperationMergeLib::synchronize($hashNew, $eCashflow);

		Operation::model()->commit();

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_OPERATION_MERGE, [
			'hash' => $hashNew,
			'operations' => array_map(fn(string $hash) => [
				'hash' => $hash,
				'ids' => array_values($cOperation->find(fn(Operation $eOperation) => $eOperation['hash'] === $hash)->getIds()),
			], $hashes),
			'date' => OperationMergeDateLib::getTrace($dateChange),
		]);

	}

	/**
	 * Tient l'exercice, les opérations bancaires, les écritures puis leurs liens jusqu'à la fin de la transaction, dans
	 * l'ordre de `\bank\CashflowLib::link()` : deux gestes qui se croisent s'attendent au lieu de s'interbloquer. Rend les
	 * écritures qui portent encore les hash lus avant l'attente.
	 */
	public static function lock(\Collection $cOperation, array $cashflowIds): \Collection {

		if($cOperation->empty()) {
			return new \Collection();
		}

		\financialYear\FinancialYear::model()
			->select('id')
			->whereId('IN', array_unique($cOperation->getColumnCollection('financialYear')->getIds()))
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection();

		\financialYear\FinancialYearLib::deleteCache(\structure\Structure::getConnected());

		if($cashflowIds !== []) {

			\bank\Cashflow::model()
				->select('id')
				->whereId('IN', $cashflowIds)
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection();

		}

		$cOperationLocked = Operation::model()
			->select('id')
			->whereHash('IN', array_unique($cOperation->getColumn('hash')))
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection();

		if($cOperationLocked->notEmpty()) {

			OperationCashflow::model()
				->select('operation')
				->whereOperation('IN', $cOperationLocked)
				->option('for-update')
				->getCollection();

		}

		return $cOperationLocked;

	}

	/**
	 * Ce qui désigne ces groupes par leur hash : ceux d'un rapprochement, d'un paiement ou d'une vente, et le nombre de
	 * factures électroniques reçues de chacun.
	 *
	 * @return array{origin: array<string, bool>, invoicings: array<string, int>}
	 */
	public static function getLinks(array $hashes): array {

		if($hashes === []) {
			return ['origin' => [], 'invoicings' => []];
		}

		$eStructure = \structure\Structure::getConnected();

		$hashesOrigin = [
			...\bank\Reconciliation::model()->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			...\payment\Payment::model()->whereStructure($eStructure)->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			...\payment\Wallet::model()->whereStructure($eStructure)->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			...\selling\Invoice::model()->whereStructure($eStructure)->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
			...\selling\Sale::model()->whereStructure($eStructure)->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
		];

		return [
			'origin' => array_fill_keys($hashesOrigin, TRUE),
			'invoicings' => array_count_values(\invoicing\Invoicing::model()->whereAccountingHash('IN', $hashes)->getColumn('accountingHash')),
		];

	}

	/**
	 * Un groupe né d'un rapprochement ou d'une vente se corrige là où il est né, et une facture électronique reçue ne peut
	 * pas partager son écriture avec une autre.
	 */
	private static function getLinkRefusal(array $hashes, array $links): ?string {

		$groups = array_flip($hashes);

		if(array_intersect_key($links['origin'], $groups) !== []) {
			return 'origin';
		}

		if(array_sum(array_intersect_key($links['invoicings'], $groups)) > 1) {
			return 'invoicings';
		}

		return NULL;

	}

	/** Un journal de bilan s'équilibre dans son ensemble et non par groupe : ses lignes ne changent pas de journal ici. */
	private static function hasMixedBilan(\Collection $cOperation): bool {

		$cJournalCode = self::extractJournalCodes($cOperation);
		$hasOther = $cOperation->contains(fn(Operation $eOperation) => $eOperation['journalCode']->empty());

		return (
			$cJournalCode->count() + (int)$hasOther > 1 and
			$cJournalCode->contains(fn(JournalCode $eJournalCode) => $eJournalCode['isBilan'])
		);

	}

	private static function extractJournalCodes(\Collection $cOperation): \Collection {

		$cJournalCode = new \Collection();

		foreach($cOperation as $eOperation) {

			if($eOperation['journalCode']->notEmpty()) {
				$cJournalCode[$eOperation['journalCode']['id']] = $eOperation['journalCode'];
			}

		}

		return $cJournalCode;

	}

	/** Les lignes de banque et de caisse. */
	public static function getTreasuryLines(\Collection $cOperation): \Collection {

		return $cOperation->find(fn(Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [\account\AccountSetting::BANK_ACCOUNT_CLASS, \account\AccountSetting::CASH_ACCOUNT_CLASS]));

	}

	private static function getCashflowIds(\Collection $cOperation): array {

		$cashflowIds = [];

		foreach($cOperation as $eOperation) {

			foreach($eOperation['cOperationCashflow'] as $eOperationCashflow) {
				$cashflowIds[$eOperationCashflow['cashflow']['id']] = TRUE;
			}

		}

		return array_keys($cashflowIds);

	}

	/**
	 * En trésorerie, les lignes sans règlement prennent celui de la ligne de banque ou de caisse, comme au rattachement :
	 * la date et le moyen de paiement sont deux zones du FEC (LPF, art. A47 A-1).
	 */
	private static function updatePayment(\Collection $cOperation, string $hash): void {

		$eOperationTreasury = self::getTreasuryLines($cOperation)->first() ?? new Operation();

		if($eOperationTreasury->empty() or $eOperationTreasury['financialYear']->isAccrualEnabled()) {
			return;
		}

		OperationLib::updateMissingPayment($hash, $eOperationTreasury['paymentDate'] ?? $eOperationTreasury['date'], $eOperationTreasury['paymentMethod']);

	}

	/**
	 * Rattache les autres lignes à l'opération bancaire du groupe, comme un rattachement les y aurait mises. Une ligne de
	 * banque que l'opération n'avait pas reste sans lien : liée, elle compterait dans le montant déjà rapproché.
	 */
	private static function linkCashflow(\Collection $cOperation, \bank\Cashflow $eCashflow, string $hash): void {

		$cOperationCashflow = new \Collection();

		foreach($cOperation as $eOperation) {

			if(
				$eOperation['cOperationCashflow']->empty() and
				\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS) === FALSE
			) {

				$cOperationCashflow->append(new OperationCashflow([
					'operation' => $eOperation,
					'cashflow' => $eCashflow,
					'hash' => $hash,
				]));

			}

		}

		OperationCashflowLib::createCollection($cOperationCashflow);

	}

}
?>

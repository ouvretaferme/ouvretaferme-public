<?php
namespace bank;

class Cashflow extends CashflowElement {

	public static function getSelection(): array {

		return Cashflow::model()->getProperties() + [
			'suggestedThirdParty' => \thirdParty\ThirdPartyElement::getSelection(),
			'suggestedMethod' => \payment\MethodElement::getSelection(),
			'account' => BankAccount::getSelection(),
			'import',
			'createdBy' => ['id', 'firstName', 'lastName'],
			'cOperationCashflow' => \journal\OperationCashflowLib::delegateByCashflow(),
			'cReconciliation' => ReconciliationLib::delegateByCashflow(),
		];

	}

	public function canRead(): bool {
		return \structure\Structure::getConnected()->canObserveAccounting();
	}

	public function canWrite(): bool {
		return \structure\Structure::getConnected()->canManageAccounting();
	}

	/**
	 * L'exercice reçoit-il une écriture de l'opération ? Un exercice de trésorerie ne reçoit que celles de
	 * ses dates, un exercice d'engagement aussi celles d'un autre exercice.
	 */
	public function acceptFinancialYear(\financialYear\FinancialYear $eFinancialYear): bool {

		$this->expects(['date']);

		return (
			$eFinancialYear->acceptAdd() and
			(
				($this['date'] >= $eFinancialYear['startDate'] and $this['date'] <= $eFinancialYear['endDate']) or
				$eFinancialYear['accountingType'] === \financialYear\FinancialYear::ACCRUAL
			)
		);

	}

	public function acceptDeallocate(): bool {

		return (
			$this['status'] === Cashflow::ALLOCATED and
			$this->extractNotReconciliatedCashflowOperations()->notEmpty() and
			($this['cOperationCashflow']->empty() or empty($this['cOperationCashflow']->getColumn('cOperationAsset')))
		);

	}

	public function acceptCashCreate(): bool {

		$this->expects(['cReconciliation']);

		return $this->acceptReconciliate();

	}

	public function acceptReconciliate(): bool {

		$this->expects(['cReconciliation', 'account']);

		return (
			// Une opération dont le relevé attend son compte peut encore être écartée comme doublon quand il est choisi, avec
			// ses rapprochements (`ImportLib::update()`)
			$this['account']->notEmpty() and
			$this->getReconciliationMissing() !== 0.0 and
			($this['reconciliationStatus'] === NULL or $this['reconciliationStatus'] === Cashflow::PARTIAL) and
			$this['status'] === Cashflow::WAITING // S'il y a eu des écritures créées manuellement
		);

	}

	/**
	 * Le rapprochement d'une vente, d'une facture ou d'une facture électronique : une ligne Stripe se rapproche par le
	 * cahier de caisse Stripe (`\cash\SuggestionLib::isStripePayout()`, posé par `attachStripePayout()`).
	 */
	public function acceptReconciliateDocument(): bool {

		$this->expects(['isStripePayout']);

		return (
			$this->acceptReconciliate() and
			$this['isStripePayout'] === FALSE
		);

	}

	/**
	 * Une opération déjà écrite à la main reçoit la facture électronique qu'elle règle, l'écriture restant
	 * telle quelle : la facture la justifie alors comme si l'import des achats l'avait écrite. Il faut un
	 * seul jeu d'écritures qui la couvre en entier, encore modifiable et hors engagement. Une dette
	 * fournisseur dans le jeu se solde par l'écriture de la facture, que ce geste n'écrit pas.
	 *
	 * Le jeu est une saisie, faite depuis l'opération, depuis le journal ou rattachée après coup : un jeu
	 * importé ou repris porte déjà la pièce dont il vient.
	 */
	public function acceptReconciliateAccounted(): bool {

		$this->expects(['status', 'amount', 'cReconciliation', 'cOperationCashflow']);

		if(
			$this['status'] !== Cashflow::ALLOCATED or
			$this['cReconciliation']->notEmpty() or
			$this['cOperationCashflow']->empty() or
			\structure\Structure::getConnected()->conf(\structure\Feature::class)['hasPdp'] === FALSE or
			$this->getReconciliationMissing() !== 0.0
		) {
			return FALSE;
		}

		$hashes = array_values(array_unique($this['cOperationCashflow']->getColumn('hash')));

		if(
			count($hashes) !== 1 or
			in_array(substr($hashes[0], -1), [\journal\JournalSetting::HASH_LETTER_CASHFLOW, \journal\JournalSetting::HASH_LETTER_WRITE, \journal\JournalSetting::HASH_LETTER_ATTACH], TRUE) === FALSE or
			round(abs($this->getOperationAmount($hashes[0])), 2) !== round(abs($this['amount']), 2)
		) {
			return FALSE;
		}

		return $this['cOperationCashflow']
			->find(fn($eOperationCashflow) => (
				$eOperationCashflow['operation']->acceptWrite() === FALSE or
				$eOperationCashflow['operation']->acceptCashflowLinkEdit() === FALSE or
				\account\AccountLabelLib::isFromClasses($eOperationCashflow['operation']['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES)
			))
			->empty();

	}

	public function acceptWalletCreate(): bool {

		$this->expects(['cReconciliation']);

		return (
			$this->getReconciliationMissing() !== 0.0 and
			($this['reconciliationStatus'] === NULL or $this['reconciliationStatus'] === Cashflow::PARTIAL) and
			$this['status'] === Cashflow::WAITING // S'il y a eu des écritures créées manuellement
		);

	}


	/**
	 * Restaurer une opération la remet en attente d'écriture. Sur un exercice clos, aucune écriture ne
	 * peut plus la recevoir, et elle reviendrait comme une opération sans écriture que rien ne solde.
	 */
	public function acceptUndoDelete(): bool {

		$this->expects(['status', 'date']);

		return (
			$this['status'] === Cashflow::DELETED and
			$this->acceptUndoDeleteDate()
		);

	}

	/* La moitié de acceptUndoDelete() qui ne dépend pas du statut : la confirmation d'une suppression la lit avant que
	 * l'opération soit supprimée, pour ne promettre son retour que là où il sera possible. */
	public function acceptUndoDeleteDate(): bool {

		$this->expects(['date']);

		return (\proof\ProofLib::isClosedDate($this['date']) === FALSE);

	}

	public function acceptProof(): bool {

		return $this['status'] !== Cashflow::DELETED;

	}

	public function canProofStatus(): bool {
		return ($this->canWrite() and \structure\Structure::getConnected()->canProof());
	}

	public function acceptProofStatus(): bool {

		$this->expects(['type', 'date']);

		return (
			$this->acceptProof() and
			$this['type'] === Cashflow::DEBIT and
			\proof\ProofLib::isClosedDate($this['date']) === FALSE
		);

	}

	public function assertProofStatus(): bool {
		return ($this->canProofStatus() and $this->acceptProofStatus());
	}

	public function acceptAllocate(): bool {
		return ($this->notEmpty() and $this->getAllocateRefusal() === NULL);
	}

	/**
	 * Pourquoi l'opération n'attend plus d'écriture, NULL quand elle en attend une : la page restée ouverte pendant qu'un
	 * autre geste la traitait le dit (`CashflowLib::validateAllocate()`).
	 */
	public function getAllocateRefusal(): ?string {

		$this->expects(['status', 'reconciliationStatus', 'cReconciliation']);

		if($this['status'] === Cashflow::DELETED) {
			return 'deleted';
		}

		if($this['status'] !== Cashflow::WAITING) {
			return 'allocated';
		}

		if(
			in_array($this['reconciliationStatus'], [NULL, Cashflow::PARTIAL], TRUE) === FALSE or
			$this->getReconciliationMissing() === 0.0
		) {
			return 'reconciliated';
		}

		return NULL;

	}

	/**
	 * Le rattachement écrit la contrepartie de banque du côté de l'opération : il ne prend rien d'une opération que ses écritures
	 * et ses rapprochements dépassent déjà.
	 */
	public function acceptAttach(): bool {

		return (
			$this->acceptAllocate() and
			($this['cOperationCashflow']->empty() or $this->getReconciliationMissing() * $this['amount'] > 0.0)
		);

	}

	public function acceptWithoutProof(): bool {

		$this->expects(['type', 'proofStatus']);

		return (
			$this->acceptAddAllocate() and
			$this['type'] === Cashflow::DEBIT and
			$this['proofStatus'] === Cashflow::MISSING
		);

	}

	/* Une opération bancaire peut entrer dans une écriture groupée tant qu'aucune écriture ne lui est
	 * déjà rattachée : le rattachement pose une contrepartie de banque par opération et la calcule sur
	 * ce qui lui reste, il n'a rien à faire d'une opération déjà comptabilisée.
	 */
	public function acceptAllocateGroup(): bool {

		$this->expects(['cOperationCashflow']);

		return ($this->acceptAllocate() and $this['cOperationCashflow']->empty());

	}

	public function acceptAddAllocate(): bool {

		if($this->empty()) {
			return FALSE;
		}

		return in_array($this['status'], [Cashflow::ALLOCATED, Cashflow::WAITING]);
	}

	public function accept(): bool {

		return $this->acceptAllocate();

	}

	public function acceptDelete(): bool {

		$this->expects(['cReconciliation']);

		return (
			$this['status'] === Cashflow::WAITING and
			$this['cReconciliation']->empty() and
			($this['reconciliationStatus'] === NULL or $this['reconciliationStatus'] === Cashflow::PARTIAL)
		);

	}

	public function acceptManageAccountingGapAutomatically(): bool {

		return $this['cReconciliation']->count() <= 1;

	}

	/**
	 * La ligne est-elle du côté de la banque dans ce que montre le rattachement ? À l'engagement, seule celle du compte de
	 * l'opération l'est : un virement montre la ligne de l'autre banque.
	 */
	public function isBankSide(\journal\Operation $eOperation): bool {

		if($eOperation['financialYear']->isAccrualEnabled() and $this['account']['accountNumber'] !== NULL) {
			return ($eOperation['accountLabel'] === \account\AccountLabelLib::pad($this['account']['accountNumber']));
		}

		return \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS);

	}

	/**
	 * Recalcule le montant non encore rapproché.
	 * Exclut donc du calcul :
	 * - les rapprochements enregistrés
	 * - les écritures (en 512) déjà créées
	 * - les rapprochements importés au livre des recettes, dont l'écriture n'a pas de ligne de banque
	 *
	 * @param ?string $hashRewritten L'écriture en train d'être modifiée : sa ligne de banque est déjà retirée et va être
	 * réécrite, son rapprochement ne prend donc rien
	 */
	public function getReconciliationMissing(?string $hashRewritten = NULL): float {

		$this->expects(['type', 'cReconciliation', 'cOperationCashflow']);

		$hasBankLine = [];

		foreach($this['cOperationCashflow'] as $eOperationCashflow) {

			$hash = $eOperationCashflow['operation']['hash'];

			$hasBankLine[$hash] = (
				($hasBankLine[$hash] ?? FALSE) or
				\account\AccountLabelLib::isFromClass($eOperationCashflow['operation']['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS)
			);

		}

		$reconciliatedCollection = $this['cReconciliation']->find(fn($e) => (
			$e['accountingHash'] === NULL or
			($e['accountingHash'] !== $hashRewritten and ($hasBankLine[$e['accountingHash']] ?? TRUE) === FALSE)
		));
		$reconciliated = $reconciliatedCollection->sum(fn($e) => $e['amount']);
		$reconciliationHashes = array_unique($reconciliatedCollection->getColumn('accountingHash'));

		$allocated = 0;
		foreach($this['cOperationCashflow'] as $eOperationCashflow) {

			if(
				in_array($eOperationCashflow['operation']['hash'], $reconciliationHashes) or
				\account\AccountLabelLib::isFromClass($eOperationCashflow['operation']['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS) === FALSE
			) {
				continue;
			}

			if($eOperationCashflow['operation']['type'] === \journal\Operation::DEBIT) {

				$allocated += $eOperationCashflow['operation']['amount'];

			} else {

				$allocated -= $eOperationCashflow['operation']['amount'];

			}
		}

		return round($this['amount'] - $reconciliated - $allocated, 2);

	}

	public function getReconciliationStatus(): ?string {

		$this->expects(['cReconciliation']);

		if($this->getReconciliationMissing() === 0.0) {
			return Cashflow::TOTAL;
		} else if($this['cReconciliation']->notEmpty()) {
			return Cashflow::PARTIAL;
		} else {
			return NULL;
		}

	}

	/**
	 * Le montant d'un jeu d'écritures vu de la banque : ses écritures de classe banque, au signe de
	 * l'opération bancaire.
	 */
	public function getOperationAmount(string $hash): float {

		$this->expects(['cOperationCashflow']);

		return round($this['cOperationCashflow']
			->find(fn($e) => (
				$e['operation']['hash'] === $hash and
				\account\AccountLabelLib::isFromClass($e['operation']['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS)
			))
			->sum(fn($e) => ($e['operation']['type'] === \journal\Operation::DEBIT) ? $e['operation']['amount'] : -$e['operation']['amount']), 2);

	}

	/**
	 * Ce que les écritures rattachées à l'opération enregistrent déjà en banque, au signe de l'opération bancaire, sans
	 * celles du jeu `$hashExcluded`.
	 */
	public function getRecordedAmount(?string $hashExcluded = NULL): float {

		$this->expects(['cOperationCashflow']);

		$hashes = array_unique($this['cOperationCashflow']->getColumnCollection('operation')->getColumn('hash'));

		return round(array_sum(array_map(fn(string $hash) => $this->getOperationAmount($hash), array_diff($hashes, [$hashExcluded]))), 2);

	}

	/**
	 * Le plus gros règlement que l'opération accepte : ce qui lui manque, plus l'écart toléré par la
	 * structure tant qu'elle ne porte aucun rapprochement, l'export ne soldant l'écart que d'un
	 * règlement seul (`acceptManageAccountingGapAutomatically()`). Sans rapprochement l'opération est
	 * en attente (`acceptReconciliate()`), donc le manquant vaut son montant, celui auquel
	 * `Payment::isAccountingGapOnCashflow()` compare le règlement.
	 */
	public function getReconciliationPaymentMax(): float {

		$missing = abs($this->getReconciliationMissing());

		if($this['cReconciliation']->notEmpty()) {
			return $missing;
		}

		// Le règlement solde aussi la commission que le partenaire a retenue sur le virement
		return round($missing + $this->getCommission() + \structure\Structure::getConnected()->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'], 2);

	}

	/**
	 * La commission que le partenaire a retenue sur ce virement, lue sur le justificatif d'achat rattaché
	 * (`proof\CashflowLib::fillCommission()`), ou 0.
	 */
	public function getCommission(): float {

		$this->expects(['eProofCommission']);

		return $this['eProofCommission']->empty() ? 0.0 : round($this['eProofCommission']['amount'], 2);

	}

	public function getMemo(): string {

		if($this['memo'] === NULL or mb_strlen($this['memo']) <= 1) {
			return $this['name'] ?? '';
		}

		return $this['memo'];

	}

	/**
	 * La ligne de banque que le groupe a déjà pour cette opération : au compte de la banque, sinon au compte 512 que lui
	 * donnait le FEC d'un cabinet. Vide quand le groupe n'en a aucune.
	 *
	 * Son montant est ce que les autres groupes et les rapprochements laissent de l'opération, dont le groupe peut ne régler
	 * qu'une partie. Il la sépare de la ligne que le même groupe écrit pour une autre banque, dans un virement interne.
	 * Une opération comptée deux fois ne laisse rien : la ligne est alors la seule du groupe dans le sens de l'opération,
	 * si le groupe est équilibré. Dans un groupe qui ne l'est pas, elle peut être un écart de quelques centimes, dont la
	 * vraie ligne de banque manque.
	 */
	public function extractBankLine(\Collection $cOperation): \journal\Operation {

		if($cOperation->empty()) {
			return new \journal\Operation();
		}

		$amount = round($this->getReconciliationMissing() + $this->getOperationAmount($cOperation->first()['hash']), 2);

		$cOperationBank = $cOperation->find(fn(\journal\Operation $eOperation) => (
			\account\AccountLabelLib::isFromClass($eOperation['accountNumber'], \account\AccountSetting::BANK_ACCOUNT_CLASS) and
			$eOperation['type'] === (($amount > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT) and
			round($eOperation['amount'], 2) === abs($amount)
		));

		if($cOperationBank->empty()) {

			if(round($cOperation->sum(fn(\journal\Operation $eOperation) => $eOperation->getSignedAmount()), 2) !== 0.0) {
				return new \journal\Operation();
			}

			$cOperationBank = $cOperation->find(fn(\journal\Operation $eOperation) => (
				\account\AccountLabelLib::isFromClass($eOperation['accountNumber'], \account\AccountSetting::BANK_ACCOUNT_CLASS) and
				$eOperation['type'] === (($this['amount'] > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT)
			));

			return $cOperationBank->count() === 1 ? $cOperationBank->first() : new \journal\Operation();

		}

		return $cOperationBank->find(
			fn(\journal\Operation $eOperation) => $eOperation['accountNumber'] === $this['account']['accountNumber'],
			limit: 1,
			default: $cOperationBank->first()
		);

	}

	public function extractNotReconciliatedCashflowOperations(): \Collection {

		$this->expects(['cOperationCashflow', 'cReconciliation']);

		$reconciliationHash = $this['cReconciliation']->getColumn('accountingHash');
		return $this['cOperationCashflow']->find(fn($e) => in_array($e['hash'], $reconciliationHash) === FALSE);

	}

	public static function properties(\PropertyList $l): void {

		// Une opération qui revient d'une suppression n'a pas d'écriture : elle ne peut revenir qu'en
		// attente. Rattachée sans écriture, elle échapperait au blocage de la clôture.
		$l->property('status')
			->addAfterCheck('restored', fn(?string $status): bool => $status === Cashflow::WAITING);

		// Le moyen vit dans la base commune : rien d'autre ne le borne à la structure
		$l->property('suggestedMethod')
			->addAfterCheck('owned', function(\payment\Method $eMethod): bool {

				if($eMethod->empty()) {
					return TRUE;
				}

				return \payment\MethodLib::deferred(\structure\Structure::getConnected())->offsetExists($eMethod['id']);

			});

		$l->property('proofStatus')
			->addAfterCheck('justified', function(?string $proofStatus): bool {
				return ($proofStatus === NULL or \proof\CashflowLib::getByCashflow($this)->empty());
			});

		$l->property('proofReason')
			->addAfterCheck('required', function(?string $proofReason, \PropertyList $l): bool {

				if($l->isBuilt('proofStatus') === FALSE) {
					return TRUE;
				}

				return ($this['proofStatus'] !== Cashflow::MISSING or $proofReason !== NULL);

			});

		$l->property('proofReasonText')
			->addAfterCheck('required', function(?string $proofReasonText, \PropertyList $l): bool {

				if($l->isBuilt('proofReason') === FALSE) {
					return TRUE;
				}

				return ($this['proofReason'] !== Cashflow::OTHER or $proofReasonText !== NULL);

			});

	}
}
?>

<?php
namespace journal;

class OperationAsset extends OperationAssetElement {

	/**
	 * Les modes par lesquels une écriture fonde la valeur d'une fiche : elle l'augmente (ADD) ou elle en justifie
	 * l'acquisition (MATCH). Une dotation, une sortie ou un règlement de cession n'en font pas partie.
	 */
	const ACQUISITION = [OperationAsset::ADD, OperationAsset::MATCH];

	/** Les modes que le champ d'immobilisation d'une ligne pose, et les seuls qu'il puisse déplacer ou retirer. */
	const SELECTION = [OperationAsset::MATCH, OperationAsset::DISPOSAL, OperationAsset::SETTLEMENT];

	/** Ce qui reste à faire d'une écriture qu'un exercice antérieur encore ouvert empêche de rattacher (`getPreviousOpenIssue()`). */
	const ISSUE_CLOSE = 'close';
	const ISSUE_REOPEN = 'reopen';
	const ISSUE_LOCKED = 'locked';
	const ISSUE_REDUCTION = 'reduction';
	const ISSUE_REDUCTION_KEPT = 'reductionKept';
	const ISSUE_GRANT = 'grant';
	const ISSUE_CHARGE = 'charge';
	const ISSUE_ASSET = 'asset';

	public function canRead(): bool {
		return \structure\Structure::getConnected()->canObserveAccounting();
	}

	public function isAcquisition(): bool {
		return in_array($this['mode'], self::ACQUISITION, TRUE);
	}

	/**
	 * Une fiche amortie ne se dissocie plus d'aucune écriture : retirer celle qui porte sa valeur fausserait
	 * ses dotations. Les écritures qui soldent une immobilisation en cours dans le bien fini ne se dissocient
	 * pas non plus, ni d'un côté ni de l'autre, puisque c'est la suppression du bien fini qui les retire.
	 * Un complément rattaché ensuite au bien fini (ADD) n'appartient pas à ce solde et se dissocie.
	 *
	 * Un complément reste sur la fiche que fige un bilan clos arrêté à sa date ou après : le retirer changerait la valeur
	 * que ce bilan porte. Rouvrir son exercice ne suffit pas quand le bilan suivant est clos lui aussi.
	 */
	public function acceptUnattach(): bool {

		$eAsset = $this['asset'];

		return (
			$eAsset['cAmortization']->empty() and
			$eAsset['asset']->empty() and
			($eAsset['assetInProgress']->empty() or $this['mode'] === self::ADD) and
			($this['mode'] !== self::ADD or $eAsset->getClosedBalanceFinancialYears()->contains(fn($e) => $e['endDate'] >= $this['operation']['date']) === FALSE)
		);

	}

	/**
	 * Une fiche que cet exercice encore ouvert n'amortit pas, parce qu'elle est sans amortissement ou mise en service plus
	 * tard, reçoit l'écriture une fois l'exercice clos, sauf si celui de l'écriture l'est déjà
	 * (`Operation::acceptAttachAssetAdd()`). Celle qu'il amortit est alors dotée et n'en reçoit plus : une dépense ou un
	 * versement a sa propre fiche, qu'une charge n'ouvre pas avant d'être passée à un compte d'immobilisation
	 * (`Operation::acceptCreateAsset()`), et une réduction n'en a pas. Ces deux dernières se corrigent d'abord, ce qu'un
	 * exercice clos ne permet pas, alors que la fiche s'y crée.
	 */
	public function getPreviousOpenIssue(\financialYear\FinancialYear $eFinancialYearOpen): string {

		$isGrant = $this['asset']['isGrant'];

		if($this['asset']->isAmortizable() === FALSE or $this['asset']['startDate'] > $eFinancialYearOpen['endDate']) {
			return $this['operation']->acceptAttachAssetAdd() ? self::ISSUE_CLOSE : self::ISSUE_REOPEN;
		}

		if($this['operation']['type'] === ($isGrant ? Operation::DEBIT : Operation::CREDIT)) {

			if($this['operation']['financialYear']->isClosed()) {
				return self::ISSUE_LOCKED;
			}

			return $this->acceptReplaceReduction() ? self::ISSUE_REDUCTION : self::ISSUE_REDUCTION_KEPT;

		}

		if($isGrant) {
			return self::ISSUE_GRANT;
		}

		if(\asset\AssetLib::isAsset($this['operation']['accountLabel'])) {
			return self::ISSUE_ASSET;
		}

		return $this['operation']['financialYear']->isClosed() ? self::ISSUE_LOCKED : self::ISSUE_CHARGE;

	}

	/**
	 * L'avoir d'un bien peut-il être supprimé, une fois dissocié de cette fiche, puis saisi dans un autre exercice ? Pas
	 * quand une ligne de l'écriture est validée ou déclarée, ni quand elle est reliée à une opération bancaire, qui garde
	 * sa date, ou à une autre fiche, ni quand un import l'a écrite : supprimée, elle serait de nouveau à importer. Le
	 * reversement d'une subvention n'est pas un avoir.
	 */
	private function acceptReplaceReduction(): bool {

		return (
			$this['asset']['isGrant'] === FALSE and
			$this['operation']['cash']->empty() and
			in_array(mb_substr($this['operation']['hash'], -1), [JournalSetting::HASH_LETTER_WRITE, JournalSetting::HASH_LETTER_FEC_IMPORT], TRUE) and
			$this['operation']['cOperationHash']->contains(fn($eOperation) => (
				$eOperation->acceptWrite() === FALSE or
				$eOperation['cOperationCashflow']->notEmpty() or
				$eOperation['cOperationAsset']->contains(fn($e) => $e->isAcquisition() and $e['asset']->is($this['asset']) === FALSE)
			)) === FALSE
		);

	}

	public static function getSelection(): array {

		return parent::getSelection() + [
			'asset' => [
				'id', 'accountNumber', 'accountLabel', 'description', 'assetInProgress',
				// endedDate et residualValue servent au rendu de l'autocomplétion, qui affiche la fin
				// d'amortissement et la base amortissable : sans elles, rappeler la fiche rattachée
				// dans le formulaire de saisie lève une notice sur chaque ligne.
				'acquisitionDate', 'value', 'endedDate', 'residualValue',
				// Le cumul repris et sa date : l'autocomplétion affiche les amortissements cumulés par sumAmortizations()
				'economicAmortization', 'resumeDate',
				'asset' => new \asset\AssetModel()
					->select('id')->delegateElement('assetInProgress'),
				'cAmortization' => new \asset\AmortizationModel()
						->select(['amount', 'date', 'type', 'financialYear' => \financialYear\FinancialYear::getSelection()])
						->sort(['date' => SORT_ASC])
						->delegateCollection('asset'),
			],
			'operation' => ['id', 'accountNumber', 'accountLabel', 'hash', 'date', 'description', 'type', 'isOpening', 'financialYear'],
		];

	}

	// La classe 7 entière et non le seul 757 : c'est elle que getDisposalProducts() compte comme le produit
	// de la fiche, et une garde plus étroite laisserait poser un second produit sur un autre compte.
	private function isDisposalProductBuilt(Operation $eOperation, \PropertyList $l): bool {

		return (
			$eOperation->exists() and
			$l->isBuilt('mode') and $this['mode'] === OperationAsset::DISPOSAL and
			$l->isBuilt('asset') and $this['asset']->exists() and
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_ACCOUNT_CLASS)
		);

	}

	public static function properties(\PropertyList $l): void {

		$l->property('operation')
			->addAfterCheck('empty', function(Operation $eOperation): bool {

				return $eOperation->exists();

			})
			->addAfterCheck('noAmountLeft', function(Operation &$eOperation): bool {

				$eOperation = OperationLib::getById($eOperation);

				if($eOperation->exists() === FALSE) {
					return TRUE;
				}

				return $eOperation->amountLeftToAttachToAsset() > 0;

			})
			// Les refus de createFromSelection() valent aussi pour le panneau de rattachement, dont le POST
			// ne passe pas par la saisie : au livre des recettes, seuls l'achat du bien et son produit de
			// cession portent une fiche ; une fiche n'a qu'un produit de cession ; une vente dont la TVA est
			// due à la cession s'écrit depuis la fiche, à cette date.
			->addAfterCheck('cashReceipts', function(Operation $eOperation): bool {

				if($eOperation->exists() === FALSE) {
					return TRUE;
				}

				return $eOperation->acceptAssetLink($eOperation['financialYear']);

			})
			->addAfterCheck('closedAdd', function(Operation $eOperation, \PropertyList $l): bool {

				if($eOperation->exists() === FALSE or $l->isBuilt('mode') === FALSE or $this['mode'] !== OperationAsset::ADD) {
					return TRUE;
				}

				return $eOperation->acceptAttachAssetAdd();

			})
			->addAfterCheck('alreadySold', function(Operation $eOperation, \PropertyList $l): bool {

				if($this->isDisposalProductBuilt($eOperation, $l) === FALSE) {
					return TRUE;
				}

				return \asset\AssetLib::getDisposalProducts($this['asset'])->empty();

			})
			->addAfterCheck('saleOnDelivery', function(Operation $eOperation, \PropertyList $l): bool {

				if($this->isDisposalProductBuilt($eOperation, $l) === FALSE) {
					return TRUE;
				}

				return \asset\AssetLib::isSaleWrittenFromSheet($this['asset']) === FALSE;

			})
			// Une écriture n'a qu'un lien par fiche (clé unique operation, asset) : le reste à ventiler d'une écriture
			// rattachée en partie va à une autre fiche, ou le lien se refait au bon montant.
			->addAfterCheck('alreadyAttached', function(Operation $eOperation, \PropertyList $l): bool {

				if($eOperation->exists() === FALSE or $l->isBuilt('asset') === FALSE or $this['asset']->exists() === FALSE) {
					return TRUE;
				}

				return OperationAssetLib::getByOperationAndAsset($eOperation, $this['asset'])->empty();

			})
			->addAfterCheck('previousOpen', function(Operation $eOperation, \PropertyList $l): bool {

				if(
					$eOperation->exists() === FALSE or
					$l->isBuilt('mode') === FALSE or $this['mode'] !== OperationAsset::ADD or
					$l->isBuilt('asset') === FALSE or $this['asset']->exists() === FALSE
				) {
					return TRUE;
				}

				$eFinancialYearOpen = $this['asset']->getPreviousOpen($eOperation);

				if($eFinancialYearOpen->empty()) {
					return TRUE;
				}

				$issue = new OperationAsset(['asset' => $this['asset'], 'operation' => $eOperation])->getPreviousOpenIssue($eFinancialYearOpen);

				// Sous le champ de la fiche, le seul des deux que le panneau montre
				throw new \FailException('journal\OperationAsset::operation.previousOpen', [$eFinancialYearOpen, $issue], 'asset');

			});

		$l->property('asset')
			->addAfterCheck('empty', function(\asset\Asset &$eAsset): bool {

				$eAsset = \asset\AssetLib::getById($eAsset);
				return $eAsset->exists();

			})
			// Un bien déjà amorti ne peut plus voir sa valeur brute augmenter : la règle ne vise donc que
			// le mode ADD. La justifier, l'amortir ou la sortir se fait au contraire sur un bien amorti.
			//
			// match sans default, et chaque mode nommé : un mode ajouté à l'enum sans passer ici lève
			// une erreur au lieu d'hériter en silence de l'absence de contrôle.
			->addAfterCheck('canAttach', function(\asset\Asset $eAsset, \PropertyList $l): bool {

				if($eAsset->empty() or $l->isBuilt('mode') === FALSE) {
					return TRUE;
				}

				$isAccepted = match($this['mode']) {
					OperationAsset::ADD => $eAsset->acceptAttach(),
					OperationAsset::MATCH, OperationAsset::AMORTIZATION, OperationAsset::DISPOSAL, OperationAsset::SETTLEMENT => TRUE,
				};

				if($isAccepted === FALSE and $eAsset['isGrant']) {
					throw new \FailException('journal\OperationAsset::asset.canAttachGrant');
				}

				return $isAccepted;

			})
			// Justifier une valeur brute suppose qu'il en reste à justifier. L'augmenter, l'amortir ou
			// sortir le bien s'applique au contraire à une fiche entièrement justifiée, qui est le cas
			// normal.
			->addAfterCheck('noAmountLeft', function(\asset\Asset $eAsset, \PropertyList $l): bool {

				if($eAsset->exists() === FALSE or $l->isBuilt('mode') === FALSE) {
					return TRUE;
				}

				return match($this['mode']) {
					OperationAsset::MATCH => $eAsset->amountLeftToAttach() > 0,
					OperationAsset::ADD, OperationAsset::AMORTIZATION, OperationAsset::DISPOSAL, OperationAsset::SETTLEMENT => TRUE,
				};

			});

		$l->property('amount')
			->addAfterCheck('remaining', function(?float &$amount, \PropertyList $l): bool {

				// Un champ laissé vide arrive ici en NULL, que la comparaison de plafond acceptait
				// silencieusement : le lien s'enregistrait sans montant, sur une colonne qui n'en admet
				// pas l'absence. Un montant nul ne ventile rien non plus.
				if($amount === NULL or $amount <= 0) {
					return FALSE;
				}

				// Une écriture, une fiche ou un mode refusés ont déjà leur message, et rien à quoi comparer le montant
				if($l->isBuilt('asset') === FALSE or $l->isBuilt('operation') === FALSE or $l->isBuilt('mode') === FALSE) {
					return TRUE;
				}

				// Le plafond de la fiche ne vaut que pour une justification : un produit de cession, son
				// règlement ou une dotation n'entament pas la valeur brute, et se compareraient à un reste
				// toujours nul.
				$withinAsset = match($this['mode']) {
					OperationAsset::MATCH => $amount <= $this['asset']->amountLeftToAttach(),
					OperationAsset::ADD, OperationAsset::AMORTIZATION, OperationAsset::DISPOSAL, OperationAsset::SETTLEMENT => TRUE,
				};

				return $amount <= $this['operation']->amountLeftToAttachToAsset() and $withinAsset;

			})
			// Un montant égal, au centime, à ce que la fiche attend encore de justification est le prix qu'elle
			// porte déjà : l'ajouter le compterait deux fois. L'égalité seule, et non tout reste à justifier :
			// au livre des recettes, une fiche n'est jamais dotée, donc acceptAttach() la laisse ouverte, et une
			// fiche reprise sans écriture d'achat garde sa valeur entière à justifier, ce qui fermerait sans
			// issue ses vraies dépenses complémentaires. Une écriture au crédit, un avoir, baisse la valeur au
			// lieu de la doubler : elle n'est pas concernée.
			->addAfterCheck('twin', function(?float $amount, \PropertyList $l): bool {

				if($l->isBuilt('asset') === FALSE or $l->isBuilt('operation') === FALSE or $l->isBuilt('mode') === FALSE) {
					return TRUE;
				}

				return match($this['mode']) {
					OperationAsset::ADD => (
						$this['operation']['type'] === Operation::CREDIT or
						round($amount - $this['asset']->amountLeftToAttach(), 2) !== 0.0
					),
					OperationAsset::MATCH, OperationAsset::AMORTIZATION, OperationAsset::DISPOSAL, OperationAsset::SETTLEMENT => TRUE,
				};

			});

	}

}
?>

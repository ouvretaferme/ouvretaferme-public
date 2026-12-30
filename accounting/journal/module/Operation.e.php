<?php
namespace journal;

class Operation extends OperationElement {

	const PROPERTIES_BATCH = ['journalCode', 'document', 'documentDate', 'thirdParty', 'description'];

	/** Celles dont l'effacement est un geste valide, et non une saisie oubliée. */
	const PROPERTIES_BATCH_EMPTIABLE = ['document', 'documentDate', 'thirdParty'];

	const VAT_KEPT_RATE = 'rate';
	const VAT_KEPT_ALL = 'all';
	const VAT_KEPT_RECORDED = 'recorded';

	public static function getSelection(): array {

		return parent::getSelection() + [
			'operation' => ['id', 'accountLabel', 'operation', 'cOperationAsset' => OperationAssetLib::delegateByOperation()],
			'account?' => fn($e) => \account\Account::delegate($e, 'accountNumber'),
			'vatAccount?' => fn($e) => \account\Account::delegate($e, 'vatAccountNumber'),
			'journalCode' => fn($e) => $e->notEmpty() ? \journal\JournalCodeLib::ask($e['journalCode'], \structure\Structure::getConnected()) : new JournalCode(),
			'thirdParty' => \thirdParty\ThirdParty::getSelection(),
			'paymentMethod' => \payment\Method::getSelection(),
			'financialYear' => \financialYear\FinancialYearElement::getSelection(),
			'cOperationCashflow' => OperationCashflowLib::delegateByOperation(),
			'cOperationAsset' => OperationAssetLib::delegateByOperation(),
			'createdBy' => ['id', 'firstName', 'lastName'],
			// new OperationModel() et non Operation::model() : le singleton est celui de la requête
			// appelante, le réutiliser ici l'effacerait.
			'cOperationHash' => new OperationModel()
				->select([
					'id', 'hash', 'operation', 'accountLabel', 'type', 'amount', 'number', 'financialYear' => \financialYear\FinancialYearElement::getSelection(),
					// Ce qu'une écriture dit une fois pour toutes ses lignes, même quand la liste n'en montre qu'une partie (OperationLib::getEntries())
					'date', 'occurredAt', 'description', 'document', 'thirdParty', 'journalCode', 'isOpening', 'vatDeclaration',
					'cOperationAsset' => \journal\OperationAssetLib::delegateByOperation(),
					// Pour isSharedBetweenCashflows() : le livre-journal la demande sur chaque ligne, et une
					// requête par ligne n'y serait pas tenable. La collection déléguée en fait une pour le lot,
					// et ne lit que l'opération bancaire, seule chose que la méthode compte.
					'cOperationCashflow' => new OperationCashflowModel()
						->select(['cashflow'])
						->delegateCollection('operation')
				])
				->delegateCollection('hash', propertyParent: 'hash'),
			'cash' => \cash\Cash::model()
				->select(\cash\Cash::getSelection())
				->delegateElement('accountingHash', propertyParent: 'hash'),
			'reconciliation' => \bank\Reconciliation::model()
				->select(\bank\Reconciliation::getSelection())
				->delegateElement('accountingHash', propertyParent: 'hash')
		];

	}

	public function canRead(): bool {
		return \structure\Structure::getConnected()->canObserveAccounting();
	}

	public function canWrite(): bool {
		return \structure\Structure::getConnected()->canManageAccounting();
	}

	/**
	 * Une écriture d'immobilisation ne fait naître une fiche qu'au débit, où elle porte l'acquisition. Au crédit,
	 * c'est un avoir ou une sortie : la fiche du bien existe déjà, et l'avoir s'y rattache (ADD, qui baisse sa
	 * valeur, AssetLib::attach()), sans quoi une fiche naîtrait d'un montant positif pris en valeur absolue.
	 * La subvention d'investissement (13x) se reçoit au crédit, et c'est là que sa fiche naît.
	 */
	public function acceptCreateAsset(): bool {

		return (
			\asset\AssetLib::isGrant($this['accountLabel']) or
			(\asset\AssetLib::isAsset($this['accountLabel']) and $this['type'] === Operation::DEBIT)
		) and
		$this->acceptAttachAsset();

	}

	/** Les deux questions d'un coup, pour l'écran : la lecture seule voit l'écriture sans pouvoir en créer la fiche. */
	public function assertCreateAsset(): bool {
		return ($this->acceptCreateAsset() and $this->canWrite());
	}

	/** Les deux questions d'un coup, pour l'écran : la lecture seule voit l'écriture sans pouvoir la rattacher. */
	public function assertAttachAsset(): bool {
		return ($this->acceptAttachAsset() and $this->canWrite());
	}

	/**
	 * L'état d'une écriture enregistrée qui reçoit un rattachement : le lien ne modifie pas l'écriture, si bien qu'une
	 * écriture figée par sa validation, par une déclaration de TVA ou par la clôture de son exercice se rattache. Restent
	 * refusées, validées ou non, les écritures que la clôture a écrites et les à-nouveaux repris de la clôture
	 * (`isCarriedFromClosing()`), qui reportent un exercice déjà tenu : `getWriteRefusal()` tait ces derniers derrière
	 * la validation. Le produit de cession réécrit la sortie de la fiche, son prix et sa TVA (`AssetLib::attach()`) : il
	 * ne se rattache pas dans un exercice clos. Le mode du lien a sa propre garde, `acceptAttachAssetAdd()`.
	 */
	public function acceptAttachAssetState(): bool {

		return (
			$this->isWrittenByClosing() === FALSE and
			$this->isCarriedFromClosing() === FALSE and
			($this->isAssetDisposalProduct() === FALSE or $this['financialYear']->isClosed() === FALSE)
		);

	}

	/**
	 * Une dépense complémentaire (`OperationAsset::ADD`) augmente la valeur de la fiche et retire les frais de
	 * l'écriture (`AssetLib::attach()`) : dans un exercice clos, elle réécrirait la base d'amortissement d'un
	 * exercice que la clôture a arrêté. L'écriture n'y justifie plus qu'une fiche (`OperationAsset::MATCH`).
	 */
	public function acceptAttachAssetAdd(): bool {

		return ($this['financialYear']->isClosed() === FALSE);

	}

	public function acceptAttachAsset(): bool {

		return (
			$this->acceptAssetLink($this['financialYear']) and
			(
				\asset\AssetLib::isAsset($this['accountLabel']) or
				\asset\AssetLib::isGrant($this['accountLabel']) or
				// Le produit de cession : c'est par lui qu'une vente déjà saisie, ou importée d'un FEC,
				// retrouve la fiche qu'elle solde. Le champ du formulaire ne couvre que la saisie du jour.
				\asset\AssetLib::isDisposalProduct($this['accountLabel']) or
				\account\AccountLabelLib::isFromClasses($this['accountLabel'], [\account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS, \account\AccountSetting::EXTERNAL_CHARGE_BUY_ACCOUNT_CLASS, \account\AccountSetting::OTHER_EXTERNAL_CHARGE_BUY_ACCOUNT_CLASS])
			) and
			(
				isset($this['cOperationAsset']) === FALSE or // Cas de la création d'une écriture
				$this['cOperationAsset']->empty() or
				$this['cOperationAsset']->sum(fn($e) => $e['amount']) < $this['amount']
			)
		);

	}

	/**
	 * Ce compte appelle-t-il la désignation d'une immobilisation au moment de la saisie ?
	 *
	 * Trois familles, celles où l'écriture porte toujours sur une fiche : l'immobilisation elle-même,
	 * la subvention d'investissement, et le produit de cession. Les comptes de charge en sont exclus
	 * à dessein — une immobilisation passée en charge est un cas rare que le bouton de rattrapage
	 * traite déjà, et demander la fiche sur chaque achat noierait le formulaire.
	 *
	 * La créance de cession s'y ajoute là où son règlement se saisit, à l'affectation d'une opération
	 * bancaire : la page y prépare les cessions dont la TVA reste à basculer ($cAssetSettleable), et le
	 * champ ne vaut que s'il a une cession à proposer.
	 */
	public function acceptAssetSelection(\financialYear\FinancialYear $eFinancialYear, \Collection $cAssetSettleable = new \Collection()): bool {

		// Une ligne vierge n'a pas encore de compte : le formulaire de saisie en affiche une d'entrée,
		// et le panneau d'affectation d'une opération bancaire aussi. Pas de compte, pas de champ.
		if(isset($this['accountLabel']) === FALSE or $this['accountLabel'] === NULL) {
			return FALSE;
		}

		if($this->acceptAssetLink($eFinancialYear) === FALSE) {
			return FALSE;
		}

		if($this->isAssetSettlement()) {
			return $cAssetSettleable->notEmpty();
		}

		return (
			\asset\AssetLib::isAsset($this['accountLabel']) or
			\asset\AssetLib::isGrant($this['accountLabel']) or
			\asset\AssetLib::isDisposalProduct($this['accountLabel'])
		);

	}

	/**
	 * L'écriture peut-elle porter le lien d'une fiche dans cet exercice ?
	 *
	 * Au livre des recettes, deux écritures seulement. L'achat du bien, au compte d'immobilisation, désigne la
	 * fiche dont il justifie le prix de revient et la date d'acquisition, que la plus-value demande. Le produit
	 * de cession désigne la fiche que la vente solde : ce mode ne tient pas de sortie du bilan (dispose() n'y
	 * écrit ni 21x, ni 28x, ni 657), et le prix de cession y est exclu des recettes (article 64 bis du CGI),
	 * d'où le 757 ou le 7671 et non un 70. Ni l'immobilisation en cours ni la dépréciation n'y désignent un
	 * bien (`Asset::accountNumber.cashReceipts`), et la subvention n'y a pas de fiche.
	 *
	 * L'exercice est passé et non lu sur l'écriture : une ligne en cours de saisie n'en porte pas encore,
	 * c'est celui de la grille qui la reçoit. Le champ de saisie, le panneau de rattachement et leurs deux
	 * refus serveur lisent ce seul critère.
	 */
	public function acceptAssetLink(\financialYear\FinancialYear $eFinancialYear): bool {

		return (
			$eFinancialYear->isCashReceipts() === FALSE or
			$this->isAssetDisposalProduct() or
			(
				\asset\AssetLib::isAsset($this['accountLabel']) and
				\account\AccountLabelLib::isFromClasses($this['accountLabel'], [\account\AccountSetting::IN_PROGRESS_ASSETS_CLASS, \account\AccountSetting::ASSET_DEPRECIATION_CLASS]) === FALSE
			)
		);

	}

	/**
	 * L'écriture porte-t-elle sur la créance d'une cession d'immobilisation, dont le règlement
	 * fait basculer la TVA de la vente ?
	 */
	public function isAssetSettlement(): bool {
		return \account\AccountLabelLib::isFromClass($this['accountLabel'], \account\AccountSetting::RECEIVABLES_ON_ASSET_DISPOSAL_CLASS);
	}

	/** L'écriture porte-t-elle le produit de la cession d'une immobilisation, que la fiche vendue désigne ? */
	public function isAssetDisposalProduct(): bool {
		return \asset\AssetLib::isDisposalProduct($this['accountLabel']);
	}

	/** Le montant de la ligne, positif au débit. */
	public function getSignedAmount(): float {
		return match($this['type']) {
			Operation::DEBIT => $this['amount'],
			Operation::CREDIT => -$this['amount'],
		};
	}

	public function isVatAccount(): bool {

		if(isset($this['accountLabel']) === FALSE or $this['accountLabel'] === NULL) {
			return FALSE;
		}

		return \account\AccountLabelLib::isFromClass($this['accountLabel'], \account\AccountSetting::VAT_CLASS);

	}

	/**
	 * La TVA de l'écriture vient-elle de sa facture ? Une saisie sans taxe ni pièce, dont la règle est celle que son compte
	 * propose, n'en dit rien. Une pièce sans taxe n'en donne aucune à déduire (article 271 du CGI, II, 1, a), sauf en compte
	 * d'attente, où rien n'est encore décidé. Une écriture importée peut avoir une taxe sans sa règle.
	 */
	public function hasInvoiceVat(): bool {

		if($this['vatRate'] > 0.0) {
			return TRUE;
		}

		return match($this['vatRule']) {
			NULL, self::VAT_HC => (
				$this->isFromDocument() and
				\account\AccountLabelLib::isFromClass($this['accountLabel'], \account\AccountSetting::WAITING_ACCOUNT_CLASS) === FALSE
			),
			self::VAT_0 => (
				$this->isFromDocument() or
				\account\AccountLib::getVatRuleByClass($this['account?']()->fetch(eFinancialYear: $this['financialYear']), $this['financialYear']) !== self::VAT_0
			),
			default => TRUE,
		};

	}

	/** Un justificatif, une vente ou le FEC d'un cabinet a donné sa TVA à l'écriture. Une saisie au cahier de caisse a la même lettre qu'une vente. */
	private function isFromDocument(): bool {

		$this->expects(['hash', 'hasProof', 'isCashWithoutDocument', 'import']);

		return (
			$this['hasProof'] or
			$this->isFecImported() or
			$this['import']->notEmpty() or
			(mb_substr($this['hash'], -1) === JournalSetting::HASH_LETTER_IMPORT_SELLING and $this['isCashWithoutDocument'] === FALSE)
		);

	}

	/**
	 * L'écriture est-elle à un compte de fournisseur ou de client sans compte de TVA au plan ? La TVA qu'elle a alors vient
	 * de la structure, quand celle d'un acompte (409, 419) vient de son compte.
	 */
	public function isThirdPartyWithoutVat(): bool {

		return (
			\account\AccountLabelLib::isFromClasses($this['accountLabel'], [\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_CLASS, \account\AccountSetting::THIRD_ACCOUNT_CUSTOMER_CLASS]) and
			($this['account?']()->fetch(eFinancialYear: $this['financialYear'])['vatClass'] ?? NULL) === NULL
		);

	}

	/** La règle qui dit d'elle-même si la TVA de l'écriture est collectée ou déductible, sans le lire sur son compte. */
	public function getStandardVatRule(): string {

		if(in_array($this['vatRule'], [self::VAT_STD_COLLECTED, self::VAT_STD_DEDUCTIBLE], TRUE)) {
			return $this['vatRule'];
		}

		$isCollected = (
			\account\AccountLabelLib::isFromClass($this['accountLabel'], \account\AccountSetting::PRODUCT_ACCOUNT_CLASS) or
			\account\AccountLabelLib::isFromClass((string)($this['account?']()->fetch(eFinancialYear: $this['financialYear'])['vatClass'] ?? ''), \account\AccountSetting::VAT_SELL_CLASS_PREFIX)
		);

		return $isCollected ? self::VAT_STD_COLLECTED : self::VAT_STD_DEDUCTIBLE;

	}

	public function isFinancialAccount(): bool {

		if(isset($this['accountLabel']) === FALSE or $this['accountLabel'] === NULL) {
			return FALSE;
		}

		return \account\AccountLabelLib::isFromClass($this['accountLabel'], (string)\account\AccountSetting::FINANCIAL_GENERAL_CLASS);

	}

	/**
	 * Montant non encore attaché à une immo
	 */
	public function amountLeftToAttachToAsset(): float {
		return round($this['amount'] - ($this['cOperationAsset']->sum(fn($e) => $e['amount']) ?? 0), 2);
	}
	/**
	 * Montant déjà attaché à une immo
	 */
	public function amountAttachedToAsset(): float {

		if(\asset\AssetLib::isAsset($this['accountLabel']) === FALSE and \asset\AssetLib::isGrant($this['accountLabel']) === FALSE) {
			return 0;
		}

		return round(($this['cOperationAsset']->sum(fn($e) => $e['amount']) ?? 0), 2);
	}

	/**
	 * Une écriture peut recevoir un rattachement tant que son groupe n'est pas soldé : une écriture réglée
	 * en plusieurs fois reste rattachable après un premier rattachement, chaque opération bancaire y
	 * ajoutant sa propre contrepartie de banque. En comptabilité, un groupe soldé ne se propose pas même
	 * sans lien bancaire : sa contrepartie de banque le déséquilibrerait, et OperationLib::validateAttach()
	 * refuserait le rattachement. Le livre des recettes rattache une dépense saisie sans contrepartie.
	 * Une écriture d'un cahier de caisse ne se rattache jamais : le cahier est sa contrepartie, même quand le
	 * livre des recettes l'écrit sans elle (OperationLib::validateAttach()).
	 */
	public function acceptAttachCashflow(): bool {

		$this->expects(['cash']);

		if(
			$this->acceptCashflowLinkEdit() === FALSE or
			$this['cash']->notEmpty()
		) {
			return FALSE;
		}

		if($this['financialYear']->isCashReceipts() and $this['cOperationCashflow']->empty()) {
			return TRUE;
		}

		return $this->hashBalance() !== 0.0;

	}

	/**
	 * Les deux questions d'un coup, pour l'écran : le rapprochement est une écriture, et la lecture seule
	 * voit l'écriture sans pouvoir la rattacher.
	 */
	public function assertAttachCashflow(): bool {
		return (($this->acceptAttachCashflow() or $this->acceptLinkWithoutEntry()) and $this->canWrite());
	}

	/**
	 * À l'engagement, la pièce porte déjà une ligne de banque qu'aucune opération bancaire n'a prise : le rattachement n'y
	 * pose que le lien, si bien qu'une pièce validée, déclarée en TVA ou d'un exercice clos le reçoit aussi. Chaque
	 * opération liée prend une ligne, et deux lignes sur le même compte de banque ne se distinguent pas.
	 *
	 * Le compte, le montant et le sens se jugent ensuite contre l'opération choisie (`OperationLib::getLinkRefusal()`).
	 */
	public function acceptLinkWithoutEntry(): bool {

		$this->expects(['cOperationHash']);

		if($this->acceptCashflowLinkEdit() or $this->isLinkable() === FALSE) {
			return FALSE;
		}

		$accountLabels = [];
		$cashflows = [];

		foreach($this['cOperationHash'] as $eOperationHash) {

			if(\account\AccountLabelLib::isFromClass($eOperationHash['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS)) {
				$accountLabels[] = $eOperationHash['accountLabel'];
			}

			foreach($eOperationHash['cOperationCashflow'] as $eOperationCashflow) {
				$cashflows[$eOperationCashflow['cashflow']['id']] = TRUE;
			}

		}

		return (count(array_keys(array_count_values($accountLabels), 1, TRUE)) > count($cashflows));

	}

	/**
	 * Une pièce saisie au journal ou reprise d'un FEC, hors à-nouveaux et hors cahier de caisse : les autres circuits
	 * (import des ventes, historique de banque, cahier, clôture) tiennent eux-mêmes leurs écritures.
	 */
	public function isLinkable(): bool {

		$this->expects(['hash', 'cash']);

		return (
			in_array(mb_substr($this['hash'], -1), JournalSetting::HASH_LETTERS_LINK, TRUE) and
			$this['cash']->empty() and
			$this->isOpeningLine() === FALSE
		);

	}

	/**
	 * À l'engagement, l'écriture d'une opération bancaire garde sa lettre quand le rattachement n'a posé qu'un lien :
	 * elle existait au journal. Celle qui est passée depuis l'opération porte une autre lettre.
	 */
	public function isOnlyLinked(): bool {

		$this->expects(['hash', 'financialYear' => ['accountingType']]);

		return (
			$this['financialYear']->isAccrualEnabled() and
			in_array(mb_substr($this['hash'], -1), JournalSetting::HASH_LETTERS_LINK, TRUE)
		);

	}

	/**
	 * Une ligne du bilan d'ouverture, reprise de la clôture ou saisie, telle que `OperationLib::applyOpening()` la
	 * cherche en base.
	 */
	public function isOpeningLine(): bool {

		$this->expects(['date', 'journalCode', 'isOpening', 'financialYear' => ['startDate']]);

		return (
			$this->isCarriedFromClosing() or
			$this['isOpening'] or
			(
				$this['date'] === $this['financialYear']['startDate'] and
				$this['journalCode']->notEmpty() and
				JournalCodeLib::getForBilan()->offsetExists($this['journalCode']['id'])
			)
		);

	}

	public function acceptCashflowLinkEdit(): bool {

		$this->expects(['financialYear' => ['accountingType']]);

		return ($this['financialYear']->isAccrualEnabled() === FALSE);

	}

	/**
	 * Solde du groupe d'écritures, contreparties de banque comprises : 0 quand la pièce est équilibrée
	 */
	public function hashBalance(): float {

		$this->expects(['cOperationHash']);

		return round($this['cOperationHash']->sum(fn($e) => $e['type'] === Operation::DEBIT ? $e['amount'] : -1 * $e['amount']) ?? 0, 2);

	}

	/**
	 * L'écran propose-t-il de valider le journal jusqu'à cette date ?
	 *
	 * Volontairement plus large qu'OperationLib::validateLockUntil(), qui exige en plus la pièce
	 * comptable ou le justificatif : c'est justement le panneau qui dit qu'ils manquent, et par quel
	 * lien retrouver les écritures concernées. Les confondre fermait ce message à 13 201 écritures sur
	 * 87 structures, dont 17 le perdaient en totalité.
	 *
	 * Le verrouillage périodique appartient aux comptabilités en partie double : il rend les
	 * écritures intangibles et prépare le FEC, que le livre des recettes ne produit pas.
	 */
	public function acceptLockView(): bool {

		$this->expects(['financialYear']);

		return $this['financialYear']->isCashReceipts() === FALSE and $this['number'] === NULL;

	}

	/**
	 * Le groupe est-il réglé par plusieurs opérations bancaires ?
	 *
	 * Chacune y a posé sa propre contrepartie de banque, et le formulaire n'en ouvre qu'une : les
	 * autres seraient recalculées depuis le mauvais relevé, ou perdues. Vu en vrai : une charge de
	 * commissions cartes réglée par dix prélèvements, dix contreparties de 0,23 € à 6,68 €.
	 *
	 * La requête est admise ici : acceptUpdate() n'est appelée que sur l'écran d'une écriture, jamais
	 * en boucle sur une liste.
	 */
	public function isSharedBetweenCashflows(): bool {

		// Le groupe est déjà là quand la lecture vient d'une liste ou d'un écran d'écriture : on le
		// compte plutôt que d'interroger la base une fois par ligne affichée.
		if(isset($this['cOperationHash'])) {

			$cashflows = [];

			foreach($this['cOperationHash'] as $eOperationHash) {

				foreach($eOperationHash['cOperationCashflow'] ?? new \Collection() as $eOperationCashflow) {
					$cashflows[$eOperationCashflow['cashflow']['id']] = TRUE;
				}

			}

			return count($cashflows) > 1;

		}

		$this->expects(['hash']);

		return OperationCashflow::model()
			->select(['cashflow'])
			->whereHash($this['hash'])
			->group('cashflow')
			->getCollection()
			->count() > 1;

	}

	/**
	 * Une régularisation, un groupe de FNP et FAE ou de charges et produits constatés d'avance passés
	 * par la clôture : le point qui l'a écrit le relit par son hash et le remplace en entier, une
	 * retouche à la main lui échapperait. La clôture seule le remplace, par
	 * OperationLib::deleteClosingEntry().
	 */
	public function isWrittenByClosing(): bool {

		return in_array(mb_substr($this['hash'], -1), [JournalSetting::HASH_LETTER_RECONCILIATION, JournalSetting::HASH_LETTER_ACCRUAL, JournalSetting::HASH_LETTER_DEFERRAL], TRUE);

	}

	/**
	 * Un report à nouveau saisi, au sens de `OperationLib::applyOpening()` : daté du premier jour de son exercice,
	 * dans un journal de bilan. Le livre des recettes ne tient pas de bilan, il n'en a pas, et une écriture d'opération
	 * bancaire est un mouvement de l'exercice, quel que soit le journal choisi.
	 */
	public function isOpeningEntry(): bool {

		$this->expects(['date', 'journalCode', 'hash', 'manualFrom', 'financialYear' => ['startDate', 'accountingMode']]);

		if(
			$this['financialYear']->isCashReceipts() or
			$this['journalCode']->empty() or
			$this['manualFrom'] === CashReceiptsBookLib::FROM_BANK or
			mb_substr($this['hash'], -1) === JournalSetting::HASH_LETTER_CASHFLOW
		) {
			return FALSE;
		}

		return (
			$this['date'] === $this['financialYear']['startDate'] and
			JournalCodeLib::getForBilan()->offsetExists($this['journalCode']['id'])
		);

	}

	/**
	 * Le cadenas se lit par isLocked(), qui juge aussi la modification : une écriture qu'une déclaration de TVA a prise
	 * sans la numéroter, au livre des recettes ou en attendant le compte rendu d'un envoi par EDI, garde son compte.
	 */
	public function getAncillaryMoveRefusal(): ?string {

		if($this->isLocked()) {
			return ($this['number'] !== NULL) ? 'validated' : 'vatDeclaration';
		} else if($this->isWrittenByClosing()) {
			return 'closing';
		} else if($this->isLinkedToAsset()) {
			return 'asset';
		} else if($this['lettering'] !== NULL) {
			return 'lettered';
		} else {
			return NULL;
		}

	}

	public function acceptMoveAccount(): bool {
		return ($this->getAncillaryMoveRefusal() === NULL and $this['financialYear']->acceptAdd());
	}

	public function acceptUpdate(): bool {

		return (
			$this->acceptUpdateLine() and
			// Le rattachement après coup n'interdit plus rien par lui-même : il l'a fait tant qu'une
			// modification détruisait le groupe pour le recréer, ce qui n'aurait laissé ni les
			// contreparties de banque ni les rattachements. Seule reste la raison qui tient encore.
			$this->isSharedBetweenCashflows() === FALSE
		);

	}

	/** Ce que la ligne dit seule de sa modification, sans la requête sur son groupe : se lit en boucle. */
	public function acceptUpdateLine(): bool {
		return ($this->getWriteRefusal() === NULL);
	}

	/**
	 * Le libellé, la pièce et le tiers se corrigent aussi sur un à-nouveau repris de la clôture : aucun ne change son
	 * montant ni son compte, et sans tiers il ne se lettrerait pas. L'exercice se lit à part, getWriteRefusal() nommant
	 * l'à-nouveau avant d'arriver à lui.
	 */
	public function acceptUpdateQuick(): bool {

		return (
			in_array($this->getWriteRefusal(), [NULL, 'retained', 'fecImport'], TRUE) and
			$this['financialYear']->acceptAdd() and
			$this->isSharedBetweenCashflows() === FALSE
		);

	}

	public function assertUpdateFromRead(): bool {

		$this->expects(['cOperationHash']);

		return (
			$this->canUpdate() and
			$this->canWrite() and
			$this->acceptWrite() and
			$this['cOperationHash']->find(fn($e) => $e->isLinkedToAssetValue())->empty() and
			$this->isSharedBetweenCashflows() === FALSE
		);

	}

	/**
	 * Ce qui interdit de modifier ou de supprimer une écriture enregistrée, NULL quand rien ne l'interdit. La
	 * validation passe devant le rattachement à une déclaration de TVA : en comptabilité, le dépôt valide ce
	 * qu'il rattache, et le cadenas d'une écriture validée suffit à le dire. Le rattachement reste la raison
	 * d'une écriture qu'aucun numéro ne fige, au livre des recettes, où rien ne numérote, comme de la
	 * liquidation d'une déclaration ou d'un envoi par EDI en attente de son compte rendu.
	 * Une écriture importée d'un FEC reste modifiable comme une saisie tant que son exercice est ouvert,
	 * sauf ses à-nouveaux : ils reportent la clôture du cabinet, qu'aucune retouche dans OTF ne doit défaire.
	 * Ceux que l'ouverture calcule tiennent à la même règle : le bilan d'ouverture d'un exercice correspond au
	 * bilan de clôture du précédent (PCG, art. 112-2). Ceux que la structure saisit à la main restent les siens.
	 */
	public function getWriteRefusal(): ?string {

		if($this->isWrittenByClosing()) {
			return 'closing';
		} else if($this['number'] !== NULL) {
			return 'validated';
		} else if($this['vatDeclaration']->notEmpty()) {
			return 'vatDeclaration';
		} else if(mb_substr($this['hash'], -1) === JournalSetting::HASH_LETTER_RETAINED) {
			return 'retained';
		} else if(
			$this->isFecImported() and
			$this['isOpening']
		) {
			return 'fecImport';
		} else if($this['financialYear']->acceptAdd() === FALSE) {
			return 'financialYear';
		} else {
			return NULL;
		}

	}

	/**
	 * Ce qui interdit de regrouper cette ligne avec celles d'un autre groupe (`OperationMergeLib`), NULL quand rien ne
	 * l'interdit. Seules les écritures que la structure saisit ou crée depuis une opération bancaire se regroupent : les
	 * autres se corrigent là où elles sont nées. Une ligne importée est refusée quelle que soit sa lettre, la clôture levant
	 * son blocage sur tout groupe qui en a une (`\financialYear\ClosingLib::getUnbalancedGroups()`).
	 */
	public function getMergeRefusal(): ?string {

		$this->expects(['cash', 'import']);

		if($this['financialYear']->isCashReceipts()) {
			return 'cashReceipts';
		}

		if($this->isFecImported() or $this['import']->notEmpty()) {
			return 'fecImport';
		}

		$refusal = $this->getWriteRefusal();

		if($refusal !== NULL) {
			return in_array($refusal, ['validated', 'vatDeclaration', 'financialYear'], TRUE) ? $refusal : 'origin';
		}

		if(
			in_array(mb_substr($this['hash'], -1), JournalSetting::HASH_LETTERS_MERGE, TRUE) === FALSE or
			$this['cash']->notEmpty()
		) {
			return 'origin';
		}

		// À l'engagement, la taxe attend un règlement au compte du tiers : sans ce compte dans l'écriture, elle y resterait
		if(
			$this['financialYear']->isAccrualAccounting() and
			\account\AccountLabelLib::isFromClasses($this['accountLabel'], [
				\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS,
				\account\AccountSetting::VAT_SELL_PENDING_CLASS, \account\AccountSetting::VAT_BUY_PENDING_CLASS,
			])
		) {
			return 'vatPending';
		}

		return NULL;

	}

	public function acceptMerge(): bool {
		return ($this->getMergeRefusal() === NULL);
	}

	/** Une écriture reprise du FEC d'un cabinet, sur la lettre de son groupe (`OperationLib::isFecImportHash()`). */
	public function isFecImported(): bool {

		return OperationLib::isFecImportHash($this['hash']);

	}

	/**
	 * Un à-nouveau repris de la clôture, que l'ouverture l'ait écrit, contre-passations et affectation du résultat
	 * comprises, ou qu'un FEC l'ait apporté. Se lit à part de getWriteRefusal(), qui nomme la validation avant lui. Un
	 * report saisi à la main n'en est pas un.
	 */
	public function isCarriedFromClosing(): bool {

		return (
			mb_substr($this['hash'], -1) === JournalSetting::HASH_LETTER_RETAINED or
			($this->isFecImported() and $this['isOpening'])
		);

	}

	/** Le cadenas d'une écriture : validée, ou rattachée à une déclaration de TVA, qui l'a figée sans la numéroter. */
	public function isLocked(): bool {

		return (
			$this['number'] !== NULL or
			$this['vatDeclaration']->notEmpty()
		);

	}

	/**
	 * Validée, déclarée en TVA ou d'un exercice clos : à l'engagement, une telle écriture se rattache sans qu'une de ses
	 * lignes change, et le rattachement ne peut plus être défait.
	 */
	public function isFrozen(): bool {
		return ($this->getFrozenReason() !== NULL);
	}

	/** Ce qui fige l'écriture, l'exercice clos d'abord : il a aussi validé ses écritures. NULL quand elle peut être modifiée. */
	public function getFrozenReason(): ?string {

		if($this['financialYear']->acceptAdd() === FALSE) {
			return 'financialYear';
		} else if($this['number'] !== NULL) {
			return 'number';
		} else if($this['vatDeclaration']->notEmpty()) {
			return 'vatDeclaration';
		} else {
			return NULL;
		}

	}

	public function acceptWrite(): bool {

		if($this->exists()) {
			return ($this->getWriteRefusal() === NULL);
		}

		if(isset($this['financialYear']) === FALSE or $this['financialYear']->empty()) {
			return TRUE;
		}

		return $this['financialYear']->acceptAdd();

	}

	public function isNotLinkedToAsset(): bool {

		return $this['cOperationAsset']->empty();

	}

	public function isLinkedToAsset(): bool {

		return $this['cOperationAsset']->notEmpty();

	}

	/**
	 * Ce compte appelle-t-il un frais au moment de la saisie (F-01, F-12) ? Une charge de classe 6, hors les
	 * dotations (68), que la fiche montre déjà dans son plan, et l'impôt sur les bénéfices (69), qui ne s'impute
	 * à aucun bien. Le livre des recettes ne détaille pas ses charges et n'en porte aucun.
	 *
	 * L'exercice est passé pour la même raison que dans acceptAssetLink() : une ligne en saisie n'en porte pas.
	 */
	public function acceptExpenseSelection(\financialYear\FinancialYear $eFinancialYear): bool {

		if(isset($this['accountLabel']) === FALSE or $this['accountLabel'] === NULL) {
			return FALSE;
		}

		return (
			$eFinancialYear->isCashReceipts() === FALSE and
			\account\AccountLabelLib::isFromClass($this['accountLabel'], \account\AccountSetting::CHARGE_ACCOUNT_CLASS) and
			\account\AccountLabelLib::isFromClasses($this['accountLabel'], [\account\AccountSetting::CHARGE_DEPRECIATION_PROVISION_ACCOUNT_CLASS, \account\AccountSetting::CHARGE_PROFIT_TAX_ACCOUNT_CLASS]) === FALSE
		);

	}

	/**
	 * Le champ « Immobilisation » d'une charge, qui ne paraît que si la structure a un bien à lui proposer (FI-01).
	 * La règle d'écriture vient en premier : seule une charge interroge les biens de la structure.
	 */
	public function acceptExpenseField(\financialYear\FinancialYear $eFinancialYear): bool {
		return ($this->acceptExpenseSelection($eFinancialYear) and \asset\ExpenseLib::hasAssets());
	}

	/**
	 * L'écriture enregistrée peut-elle recevoir un frais ? Une ligne à 0 € n'a rien à imputer (FI-05), et une
	 * ligne qui augmente déjà la valeur d'une fiche ne peut pas en être aussi un coût (FI-28).
	 */
	public function acceptExpense(): bool {

		$this->expects(['accountLabel', 'amount', 'financialYear', 'cOperationAsset']);

		return (
			$this->acceptExpenseSelection($this['financialYear']) and
			$this['amount'] !== 0.0 and
			$this->isNotLinkedToAssetValue()
		);

	}

	/** Un frais seul qui vaut toute la ligne : il la suit quand elle change, et le champ de saisie peut le montrer (F-04). */
	public function isExpenseWhole(\Collection $cExpense): bool {

		return (
			$cExpense->count() === 1 and
			round($cExpense->first()['amount'], 2) === round($this->getExpenseAmount(), 2)
		);

	}

	/** Le montant de la ligne vu d'un frais : positif au débit, négatif au crédit, comme un avoir (FI-06). */
	public function getExpenseAmount(): float {

		$this->expects(['amount', 'type']);

		return match($this['type']) {
			Operation::DEBIT => $this['amount'],
			Operation::CREDIT => -$this['amount'],
		};

	}

	/**
	 * Un lien qui a modifié la fiche, et lui seul, interdit de modifier l'écriture : AssetLib::attach()
	 * en mode ADD a augmenté la valeur brute de l'immobilisation du montant de l'écriture, qu'une
	 * écriture réécrite laisserait faux sans rien pour le signaler.
	 *
	 * Un lien MATCH ne fige pas l'écriture : il désigne la fiche sans rien lui ajouter, et la
	 * modification le reprend sur l'écriture qui remplace l'ancienne. Il empêche seulement de la
	 * supprimer (isLinkedToAssetAcquisition()).
	 */
	public function isLinkedToAssetValue(): bool {

		return $this['cOperationAsset']->find(fn($e) => $e['mode'] === OperationAsset::ADD)->notEmpty();

	}

	public function isNotLinkedToAssetValue(): bool {

		return $this->isLinkedToAssetValue() === FALSE;

	}

	/**
	 * L'écriture fonde-t-elle la valeur d'une fiche, qu'elle l'ait augmentée (ADD) ou qu'elle en justifie
	 * l'acquisition (MATCH) ?
	 *
	 * Supprimée, elle laisserait la fiche sans l'écriture qui porte son prix de revient, ou gonflée d'un
	 * montant qui n'est plus au journal. Le lien ne part pas en cascade avec elle, parce que la fiche peut
	 * porter des dotations : on dissocie d'abord, depuis l'écriture. Une fiche amortie ou mise en service ne
	 * s'en dissocie plus (OperationAsset::acceptUnattach()), et l'écriture reste alors au journal.
	 *
	 * Une dotation, une écriture de sortie ou un règlement de cession se suppriment sans rien fausser :
	 * l'écart entre le registre et le journal est alors exactement ce que le contrôle de clôture assetBrut
	 * sait dire.
	 */
	public function isLinkedToAssetAcquisition(): bool {

		return $this['cOperationAsset']->find(fn($e) => $e->isAcquisition())->notEmpty();

	}

	/**
	 * La ligne qu'un cahier actif a importée au compte d'un autre cahier, celle d'un virement entre les deux,
	 * garde-t-elle son compte, son sens et son montant ? Elle n'est pas une saisie sur le compte de cet autre cahier.
	 * `eOperationBefore` est la ligne en base, que seul `OperationLib::prepareOperations()` pose : sans elle, la ligne
	 * est neuve.
	 */
	public function isRegisterLineKept(string $accountLabel, \PropertyList $l): bool {

		$eOperationBefore = $this['eOperationBefore'] ?? new Operation();

		return (
			$eOperationBefore->notEmpty() and
			$l->isBuilt(['amount', 'type']) and
			$accountLabel === $eOperationBefore['accountLabel'] and
			$this['type'] === $eOperationBefore['type'] and
			round($this['amount'], 2) === round($eOperationBefore['amount'], 2) and
			\cash\CashLib::getImportedAmount($this['hash']) !== NULL
		);

	}

	public function acceptDelete(): bool {
		return ($this->acceptWrite() and $this->isLinkedToAssetAcquisition() === FALSE);
	}

	public function acceptDeleteFromReconciliation(): bool {

		$cReconciliation = $this['cOperationCashflow']->first()['cashflow']['cReconciliation']->find(fn($eReconciliation) => $eReconciliation['accountingHash'] === $this['hash']);

		return (
			$this->acceptDelete() and
			$cReconciliation->notEmpty() and
			$cReconciliation->find(fn($eReconciliation) => $eReconciliation->acceptDeleteOperations() === FALSE)->empty()
		);

	}

	/**
	 * L'opération bancaire dont le panneau supprime cette écriture et son groupe (`deAllocate`, `cashflow.p.php`), ou
	 * un élément vide. La première suffit quand le groupe est réglé en plusieurs fois : le panneau nomme les autres, qu'il
	 * détache avec elle. Vide quand le groupe vient d'un rapprochement, que ce panneau ne défait pas, ou quand une ligne
	 * du groupe fonde la valeur d'une fiche, comme sur la page de l'opération bancaire.
	 */
	public function getCashflowToDelete(): \bank\Cashflow {

		$this->expects(['hash', 'cOperationCashflow', 'cOperationHash']);

		if($this['cOperationCashflow']->empty()) {
			return new \bank\Cashflow();
		}

		$eCashflow = $this['cOperationCashflow']->first()['cashflow'];

		if(
			in_array($this['hash'], $eCashflow['cReconciliation']->getColumn('accountingHash'), TRUE) or
			$this['cOperationHash']->find(fn(Operation $eOperation) => $eOperation->isLinkedToAssetAcquisition())->notEmpty()
		) {
			return new \bank\Cashflow();
		}

		return $eCashflow;

	}

	/**
	 * L'historique de la redevabilité de la TVA, que celui qui écrit plusieurs lignes lit une fois et pose sur chacune ;
	 * une écriture qui ne l'a pas reçu le lit ici, une fois pour toutes les étapes de properties().
	 */
	public function getConfigurationHistory(): \Collection {
		return $this['cConfigurationHistory'] ??= \structure\ConfigurationHistoryLib::getByField(\structure\Structure::getConnected(), 'hasVat');
	}

	/**
	 * La structure est-elle redevable de la TVA à la date de l'écriture ? NULL quand elle ne l'a pas dit.
	 */
	public function getHasVat(): ?bool {
		return \structure\ConfigurationLib::getHasVatByHistory(\structure\Structure::getConnected(), $this->getConfigurationHistory(), [$this['date']])[$this['date']];
	}

	public static function validateBatch(\Collection $cOperation): void {

		foreach($cOperation as $eOperation) {

			$eOperation->validate('acceptWrite');

		}

	}

	/**
	 * Les propriétés qu'une modification en masse peut toucher, filtrées de ce qui arrive du client.
	 *
	 * Aucune n'entre dans l'équilibre du groupe ni dans le calcul de la TVA : les écrire ne demande
	 * donc ni de détruire le groupe ni de le recréer, contrairement à prepareOperations(). Toute
	 * addition à cette liste doit d'abord répondre à la question « le groupe reste-t-il équilibré,
	 * et ses écritures de TVA restent-elles justes ? » — pour amount, type, accountNumber, vatRate
	 * et vatRule, la réponse est non.
	 */
	public static function validateBatchProperties(array $properties): array {

		$properties = array_values(array_intersect(self::PROPERTIES_BATCH, $properties));

		if($properties === []) {
			throw new \NotExpectedAction('No updatable property given');
		}

		return $properties;

	}

	public static function properties(\PropertyList $l): void {

		$l->property('journalCode')
			->replaceCheck(function(?JournalCode &$eJournalCode): bool {

				if($eJournalCode->empty()) {
					return TRUE;
				}

				$eJournalCode = JournalCodeLib::getById($eJournalCode['id']);

				return $eJournalCode->notEmpty();

			});

		$l->property('financialYear')
			->replaceCheck(function(?\financialYear\FinancialYear &$eFinancialYear): bool {

				if($eFinancialYear === NULL or $eFinancialYear->empty()) {
					return FALSE;
				}

				$cFinancialYear = \financialYear\FinancialYearLib::getOpenFinancialYears();

				if(in_array($eFinancialYear['id'], $cFinancialYear->getIds())) {
					$eFinancialYear = $cFinancialYear->find(fn ($e) => $e->is($eFinancialYear))->first();
					return TRUE;
				}

				return FALSE;

			});

		$l->property('accountNumber')
			->addAfterCheck('notExists', function(?string &$accountNumber): bool {

				$this->expects(['financialYear']);

				if($accountNumber === NULL) {
					return FALSE;
				}

				return \account\AccountLib::askByClass($accountNumber, eFinancialYear: $this['financialYear'])->notEmpty();

			})
			->addAfterCheck('breakdown', function(?string $accountNumber, \PropertyList $l): bool {

				if($l->origin !== 'entry') {
					return TRUE;
				}

				$l->skipIfNotBuilt('date');

				return \account\SaleBreakdownLib::isRefusedForJournal(\account\SaleBreakdownLib::getFinancialYear($this['date']), $accountNumber) === FALSE;

			})
			// Au livre des recettes, une saisie à la main ne prend que les comptes du livre. Ce que le produit
			// écrit lui-même (liquidation de TVA, rapprochement, formation) n'a pas d'écran de saisie et passe.
			// Une ligne déjà en base garde son compte : un groupe posé avant que la liste se resserre reste
			// modifiable.
			->addAfterCheck('cashReceipts', function(?string $accountNumber, \PropertyList $l): bool {

				if($l->origin !== 'entry' or $this['manualFrom'] === NULL or $accountNumber === NULL) {
					return TRUE;
				}

				if($this['financialYear']->isCashReceipts() === FALSE or $accountNumber === $this['accountNumberBefore']) {
					return TRUE;
				}

				$l->skipIfNotBuilt('date');

				$vatOnDebits = \structure\ConfigurationLib::getVatOnDebitsByDate(\structure\Structure::getConnected(), $this['date']);

				$this['financialYear']->expects(['legalCategory']);

				return \journal\CashReceiptsBookLib::acceptAccount(
					$accountNumber,
					$vatOnDebits,
					$this['manualFrom'] === \journal\CashReceiptsBookLib::FROM_BANK,
					$this['financialYear']['legalCategory']
				);

			});

		$l->property('accountLabel')
			->addAfterCast('pad', function(?string &$accountLabel, \PropertyList $l): bool {

				if($l->isBuilt('accountNumber') === FALSE) {
					return TRUE;
				}

				if($this['financialYear']->isCashReceipts()) {

					$accountLabel = \account\AccountLabelLib::pad($this['accountNumber']);
					return TRUE;
				}

				// Un compte a 8 caractères, sauf le numéro propre d'un tiers, qui va jusqu'à 10 et n'est admis plus
				// long que si une fiche le porte.
				if(mb_strlen($accountLabel) === \account\AccountLabelLib::ACCOUNT_LABEL_SIZE) {
					$accountLabel = \account\AccountLabelLib::pad($accountLabel);
					return TRUE;
				}

				return (
					mb_strlen($accountLabel) > \account\AccountLabelLib::ACCOUNT_LABEL_SIZE and
					\thirdParty\ThirdPartyLib::isAccountNumberTaken($accountLabel)
				);

			})
			->addAfterCheck('inconsistency', function(?string $accountLabel, \PropertyList $l): bool {

				if($l->isBuilt('accountNumber') === FALSE) {
					return TRUE;
				}

				return \account\AccountLabelLib::isFromClass($accountLabel, $this['accountNumber']);

			})
			// Le compte d'un cahier de caisse ne reçoit que ce que le cahier écrit : une écriture saisie
			// à la main y ferait un solde que le cahier ne connaît pas. Seul le report à nouveau y entre,
			// le cahier n'écrivant jamais son solde initial : il l'attend dans les à-nouveaux de son compte
			// (`RegisterLib::getInitialKept()`). Sans date construite, rien ne dit que la saisie est un report à
			// nouveau, et le refus tient. L'écriture qui corrige l'écart du cahier avec son compte y entre aussi : son
			// hash vient du serveur, qui a relu l'écart avant de le tirer (`cash\LedgerGapLib::prepareCorrection()`).
			// La ligne d'un virement entre deux cahiers garde son compte (`isRegisterLineKept()`).
			->addAfterCheck('register', function(string $accountLabel, \PropertyList $l): bool {

				if($l->origin !== 'entry') {
					return TRUE;
				}

				$this['eRegisterHolder'] = \cash\RegisterLib::getHolderForEntry($accountLabel, $this['hash']);

				if($this['eRegisterHolder']->notEmpty() and $this->isRegisterLineKept($accountLabel, $l)) {
					$this['eRegisterHolder'] = new \cash\Register();
				}

				return (
					$this['eRegisterHolder']->empty() or
					\journal\OperationLib::isCashLedgerHash($this['hash']) or
					(
						$l->isBuilt('date') and
						$this->isOpeningEntry()
					)
				);

			})
			// Le report à nouveau n'y entre pas non plus quand les à-nouveaux viennent d'un exercice tenu dans OTF
			// (`RegisterLib::isOpeningFromClosing()`) : l'erreur est dans le solde initial du cahier ou dans la
			// comptabilité (PCG art. 122-6), et le refus laisse les deux ouvertes. L'écriture de correction du cahier est
			// celle qui corrige la comptabilité dans l'exercice en cours, et elle passe.
			->addAfterCheck('registerOpening', function(string $accountLabel, \PropertyList $l): bool {

				return (
					$l->origin !== 'entry' or
					$this['eRegisterHolder']->empty() or
					\journal\OperationLib::isCashLedgerHash($this['hash']) or
					\cash\RegisterLib::isOpeningFromClosing($this['financialYear']) === FALSE
				);

			});

		$l->property('date')
			->addAfterCast('financialYear', function(string $date): bool {

				$cFinancialYear = \financialYear\FinancialYearLib::getOpenFinancialYears();
				$eFinancialYearDate = $cFinancialYear->find(
					fn($e) => $date >= $e['startDate'] and $date <= $e['endDate'],
					limit: 1,
					default: new \financialYear\FinancialYear()
				);

				return $eFinancialYearDate->notEmpty();

			})
			->addAfterCheck('empty', function(?string $date): bool {

				return $date !== NULL;

			});

		$l->property('description')
			->addAfterCheck('empty', function(?string $description): bool {

				return $description !== NULL;

			});

		$l->property('amount')
			->addAfterCheck('empty', function(?float $amount): bool {

				return $amount !== NULL;

			})
			->addAfterCheck('negative', function(float $amount): bool {

				return $amount >= 0.0;

			});

		$l->property('type')
			->addAfterCheck('empty', function(?string $type): bool {

				return $type !== NULL;

			});

		$l->property('thirdParty')
			->addAfterCheck('unknown', function(?\thirdParty\ThirdParty &$eThirdParty): bool {

				if($eThirdParty->empty()) {
					return TRUE;
				}

				$eThirdParty = \thirdParty\ThirdPartyLib::getById($eThirdParty['id']);
				return $eThirdParty->notEmpty();

			});

		$l->property('cashflow')
			->replaceCheck(function(?\bank\Cashflow $eCashflow): bool {

				if($eCashflow->empty()) {
					return TRUE;
				}

				$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);

				return $eCashflow->exists();

			});

		$l->property('vatRate')
			// Une vente omise qu'une correction de cahier écrit sans taux partirait sans 4457, et ne figurerait sur aucune
			// ligne de la déclaration (`vat\VatLib::getCashLedgerSaleTax()`). Avant l'étape suivante, qui change le vide en 0.
			->addAfterCast('empty', function(?float $vatRate, \PropertyList $l): bool {

				return (
					$vatRate !== NULL or
					$l->origin !== 'entry' or
					\journal\OperationLib::isCashLedgerHash($this['hash']) === FALSE or
					$l->isBuilt(['date', 'accountNumber']) === FALSE or
					(
						str_starts_with((string)$this['accountNumber'], (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS) === FALSE and
						str_starts_with((string)$this['accountNumber'], \cash\LedgerGapLib::SALE_CLASS) === FALSE
					) or
					$this->getHasVat() !== TRUE or
					\cash\LedgerGapLib::hasVatSale($this['financialYear']) === FALSE
				);

			})
			->addAfterCast('vat', function(?float &$vatRate, \PropertyList $l): bool {

				if($l->isBuilt('date') === FALSE) {
					return TRUE;
				}

				$this->expects(['date']);

				if(
					$l->origin !== 'document' and
					$this->getHasVat() === FALSE
				) {
					$vatRate = 0;
				}

				$vatRate = (float)$vatRate;
				return TRUE;

			})
			// Seule la saisie a un champ à corriger : un document reçu ou une écriture créée par une
			// immobilisation font échouer leur lot entier sur un refus, sans que personne puisse y répondre.
			->addAfterCheck('max', function(float $vatRate, \PropertyList $l): bool {

				if($l->origin !== 'entry') {
					return TRUE;
				}

				$vatRateMax = \product\ProductSetting::getVatRateMax(\structure\Structure::getConnected());

				return ($vatRateMax === NULL or $vatRate <= $vatRateMax);

			});

		$l->property('vatRule')
			->addAfterCast('vat', function(?string &$vatRule, \PropertyList $l) : bool {

				if($l->isBuilt('date') === FALSE) {
					return TRUE;
				}

				$this->expects(['date']);

				if(
					$l->origin !== 'document' and
					$this->getHasVat() === FALSE
				) {

					$vatRule = Operation::VAT_0;

				} else if(
					$vatRule === NULL and
					// « Aucune règle » choisie dans le formulaire arrive en chaîne vide, que le cast de l'enum rend
					// NULL comme l'absence : seule l'entrée distingue ce choix, qui tient, d'une ligne écrite sans
					// règle (import, trame, écriture dérivée), qui reçoit celle du compte.
					($l->input['vatRule'] ?? NULL) !== '' and
					$l->isBuilt('accountNumber') and
					$this['accountNumber'] !== NULL
				) {

					$eFinancialYear = $this['financialYear'] ?? new \financialYear\FinancialYear();

					$vatRule = \account\AccountLib::getVatRule(
						\structure\Structure::getConnected(),
						\account\AccountLib::askByClass($this['accountNumber'], $eFinancialYear),
						$eFinancialYear,
						$this['date'],
						$this->getConfigurationHistory()
					);

				}

				return TRUE;

			})
			// Au livre des recettes, une saisie à la main ne prend que les règles de son sens, celles que le
			// formulaire propose (`Operation.refreshVatRules()`). Une ligne déjà en base garde sa règle, comme
			// elle garde son compte, et le sens de sa TVA quand son nouveau compte ne le dit pas : l'avoir d'un fournisseur
			// reste une TVA déductible.
			->addAfterCheck('cashReceipts', function(?string $vatRule, \PropertyList $l): bool {

				if($l->origin !== 'entry' or $this['manualFrom'] === NULL or $vatRule === NULL) {
					return TRUE;
				}

				if($this['financialYear']->isCashReceipts() === FALSE or $vatRule === $this['vatRuleBefore']) {
					return TRUE;
				}

				$l->skipIfNotBuilt('type');

				if(in_array($vatRule, \journal\CashReceiptsBookLib::VAT_RULES[$this['type']], TRUE)) {
					return TRUE;
				}

				$eOperationBefore = $this['eOperationBefore'];

				if(
					$eOperationBefore->empty() or
					$eOperationBefore['vatRate'] <= 0.0 or
					$eOperationBefore['type'] !== $this['type'] or
					$eOperationBefore->getStandardVatRule() !== $vatRule
				) {
					return FALSE;
				}

				$l->skipIfNotBuilt('accountNumber');

				$eAccount = \account\AccountLib::askByClass($this['accountNumber'], $this['financialYear']);

				return (
					$eAccount['vatClass'] === NULL or
					in_array(\account\AccountLib::getVatRuleByClass($eAccount, $this['financialYear']), [Operation::VAT_STD, Operation::VAT_STD_COLLECTED, Operation::VAT_STD_DEDUCTIBLE], TRUE) === FALSE
				);

			})
			// Un paiement ou un remboursement de TVA n'a pas de TVA : une règle qui en calcule écrirait une ligne 4456 ou
			// 4457 à côté de lui, que la déclaration lirait. Une ligne en base qui passe sur l'un de ces comptes est jugée
			// même si elle garde sa règle.
			->addAfterCheck('cashReceiptsVat', function(?string $vatRule, \PropertyList $l): bool {

				if($l->origin !== 'entry' or $this['manualFrom'] === NULL or $vatRule === NULL) {
					return TRUE;
				}

				$l->skipIfNotBuilt('accountNumber');

				if(
					$this['financialYear']->isCashReceipts() === FALSE or
					\journal\CashReceiptsBookLib::getOtherNature($this['accountNumber']) !== \journal\CashReceiptsBookLib::VAT or
					($vatRule === $this['vatRuleBefore'] and $this['accountNumber'] === $this['accountNumberBefore'])
				) {
					return TRUE;
				}

				return in_array($vatRule, [Operation::VAT_HC, Operation::VAT_0], TRUE);

			});

		$l->property('paymentMethod')
			// Un mode d'une autre structure se refuse comme un champ, jamais par une action levée : prepareOperations()
			// construit les écritures dans la transaction que la page a ouverte, qu'une action quitterait sans l'annuler
			->replaceCheck(fn(\payment\Method $eMethod): bool => (
				$eMethod->empty() or
				\payment\MethodLib::deferred(\structure\Structure::getConnected())->offsetExists($eMethod['id'])
			));

	}

}
?>

<?php
namespace bank;

/**
 * Ce que l'enregistrement d'une écriture depuis une opération bancaire doit faire voir avant d'écrire, à
 * l'engagement : une charge ou une immobilisation passée en direct alors que le fournisseur a déjà une facture
 * inscrite à son compte compterait l'achat deux fois, puisque cette facture a déjà débité la charge (PCG,
 * art. 1214-40). Un avoir remboursé suit la même règle en sens inverse. Et une écriture déjà au journal avec sa ligne
 * de banque, que rien ne relie encore à une opération, compterait l'opération elle-même deux fois.
 *
 * Deux issues :
 * - un refus, qu'aucune case ne lève. Une facture rattachée sans écriture, datée d'un exercice précédent encore ouvert :
 *   sa charge doit s'y inscrire (C. com., art. L123-13). Ou la même pièce qu'une facture ouverte : c'est le plus souvent
 *   elle, mais un bailleur peut donner le même numéro à ses échéances de chaque mois. Le numéro de pièce complété
 *   les distingue, et le doute du même montant prend alors le relais ;
 * - un doute, quand l'écriture peut être juste et que seule la structure le sait. Elle le lève par une case, dont la
 *   valeur nomme la ligne ou le justificatif vus (`getKey()`) : un autre demande un nouveau choix.
 *
 * Sept doutes :
 * - `bankLine` : une ligne de banque libre répond à l'opération (`\journal\OperationLib::getFreeBankLines()`), et une
 *   autre opération peut avoir le même montant. Le seul que voient aussi le règlement d'une facture depuis son
 *   justificatif, l'import du mois et le rapprochement, et le seul qui ne lise pas les lignes saisies ;
 * - `openInvoice` : seul le montant rapproche l'opération d'une facture ouverte, et un loyer revient chaque mois au
 *   même montant ;
 * - `proofInvoice` : la facture rattachée sans écriture est du même exercice, où la charge directe donne le même
 *   résultat que la facture suivie de son règlement ;
 * - `proofInvoiceClosed` : elle est d'un exercice clos. Sa charge va à l'exercice ouvert (PCG, art. 1031-4), sauf si
 *   la clôture l'a inscrite au compte du fournisseur (401 ou 404), que l'ouverture a repris. Un 408, lui, s'extourne
 *   d'un engagement à l'autre ;
 * - `proofInvoiceBefore` : elle précède le premier exercice, et les dettes reprises à l'ouverture ont pu la compter ;
 * - `proofInvoiceNext` : elle est de l'exercice suivant. Son règlement est une avance au 4091 (PCG, art. 1214-40),
 *   sauf si le bien ou le service a été fourni pendant l'exercice de l'opération, ce que sa date ne dit pas ;
 * - `proofCreditNoteNext` : l'avoir est de l'exercice suivant. Son remboursement crédite le 401, que l'avoir soldera,
 *   sauf si la réduction est acquise pendant l'exercice de l'opération.
 *
 * La facture ouverte se lit par une lecture verrouillante, qui voit la dernière version validée. Le fournisseur
 * n'est verrouillé avant elle que s'il est posté sur une ligne de charge (`CashflowLib::lockSupplierDebt()`) : lu
 * sur le justificatif ou sur l'opération, il ne l'est pas, et une facture enregistrée au même instant par une
 * autre connexion peut échapper au contrôle. Les lignes de banque se lisent sans verrou, avec la même limite.
 */
class WritingAlertLib {

	const BANK_LINE = 'bankLine';
	const OPEN_INVOICE = 'openInvoice';
	const PROOF_INVOICE = 'proofInvoice';
	const PROOF_INVOICE_CLOSED = 'proofInvoiceClosed';
	const PROOF_INVOICE_BEFORE = 'proofInvoiceBefore';
	const PROOF_INVOICE_NEXT = 'proofInvoiceNext';
	const PROOF_CREDIT_NOTE_NEXT = 'proofCreditNoteNext';

	// Pas un doute mais un refus : la facture rattachée est d'un exercice précédent encore ouvert (getProofType())
	const PROOF_INVOICE_PREVIOUS = 'proofInvoicePrevious';

	// Une écriture se date du chèque ou de l'ordre de virement, que la banque passe parfois des semaines plus tard ; datée
	// après l'opération, elle ne l'est que de quelques jours. Au-delà, un loyer du même montant serait pris pour un doublon
	private const BANK_LINE_DAYS_BEFORE = 60;
	private const BANK_LINE_DAYS_AFTER = 5;

	// Par opération, les plus proches en date : des échéances du même montant rempliraient l'écran de cases
	private const BANK_LINE_MAX = 3;

	// Ce que l'écriture trouvée est pour la pièce qui s'enregistre (checkProof())
	const PIECE_PURCHASE = 'purchase';
	const PIECE_SETTLEMENT = 'settlement';
	const PIECE_SETTLEMENT_LETTERED = 'settlementLettered';
	const PIECE_INSTALLMENT = 'installment';
	const PIECE_UNKNOWN = 'unknown';

	// Ce qu'un achat inscrit, hors TVA : une charge ou une immobilisation
	private const PURCHASE_CLASSES = [\account\AccountSetting::CHARGE_ACCOUNT_CLASS, \account\AccountSetting::ASSET_GENERAL_CLASS];

	// Les avances et acomptes versés sur immobilisations, en classe 2 sans en être une : la facture reste à enregistrer
	private const ASSET_DEPOSIT_CLASSES = ['237', '238'];

	/**
	 * Juge les écritures préparées pour ces opérations bancaires, avant leur validation : un refus se lève par
	 * `\Fail::log()`, un doute que `$chosen` ne lève pas aussi. Tant qu'il en reste un, tous les doutes se rendent,
	 * les levés avec `isChosen` : l'écran remplace ses cases, et celle qui disparaitrait serait à cocher de nouveau.
	 *
	 * @param float $amount ce que les opérations règlent ensemble, sans signe
	 * @param array $chosen les doutes levés, tels que l'écran les poste
	 * @return list<array> les doutes de getBankLines() et de getPurchaseAlerts(), chacun avec `isChosen`
	 */
	public static function check(\financialYear\FinancialYear $eFinancialYear, \Collection $cCashflow, \Collection $cOperation, float $amount, array $chosen): array {

		if($eFinancialYear->isAccrualEnabled() === FALSE or $cOperation->empty()) {
			return [];
		}

		$writingAlerts = self::getPurchaseAlerts($eFinancialYear, $cCashflow, $cOperation, $amount);

		// Aucune case ne lève un refus : l'écran n'en montre pas à côté de lui
		if($writingAlerts === NULL) {
			return [];
		}

		return self::judge([...self::getBankLines($cCashflow), ...$writingAlerts], $chosen);

	}

	/**
	 * Le doute de la ligne de banque au règlement d'une facture ou d'un avoir depuis son justificatif. `piece` dit ce que
	 * l'écriture trouvée est pour la facture. La rattacher attribue l'opération, et la facture ne s'enregistre plus
	 * ensuite (`\proof\WritingLib::isWritable()`) : un mauvais conseil laisse la facture hors du journal, ou l'y inscrit
	 * deux fois. `PIECE_UNKNOWN` est donc le cas par défaut, où la structure lit l'écriture et l'écran dit quoi faire de ce
	 * qu'elle y trouve, sans bouton. Les autres se lisent dans les lignes.
	 *
	 * Pour une facture ou un avoir (`getPiece()`), quand les lignes 401 et 404 ne désignent que son fournisseur
	 * (`hasOtherSupplier()`) :
	 * - `PIECE_PURCHASE`, l'achat lui-même (`isPurchase()`) : à côté de la ligne de banque, des charges ou des
	 *   immobilisations, leur TVA, et le compte du fournisseur s'il est soldé, quand la facture et son règlement tiennent
	 *   dans la même écriture. L'écriture se rattache à la place. Sans TVA déductible face à une facture qui en a une, elle
	 *   se corrige avant : la facture ne s'enregistrant plus, cette TVA ne serait jamais déduite (`isVatMissing`,
	 *   `isVatMissing()`). Une seule ligne ailleurs, un acompte (4091, 237 ou 238), une attente (471) ou un emprunt (164)
	 *   avec ses frais, et la facture reste peut-être à enregistrer. Une part privée (108 ou 455) laisse aussi le cas à la
	 *   structure : un prélèvement avec ses frais a les mêmes lignes ;
	 * - `PIECE_SETTLEMENT`, le règlement : le compte du fournisseur est soldé du montant de l'opération, qui est celui de la
	 *   facture (`\proof\WritingLib::checkJournal()`), et aucune de ses lignes n'est lettrée. La facture s'enregistre
	 *   d'abord, si elle n'est pas déjà au journal, ce que la structure est seule à savoir :
	 *   `\preaccounting\BankLib::getOpenInvoice()` ne lit ni un exercice clos, ni un 401 sans tiers ;
	 * - `PIECE_SETTLEMENT_LETTERED`, le même règlement, dont une ligne au compte du fournisseur est lettrée, en entier ou en
	 *   partie : si c'est avec cette facture, elle est déjà au journal, et l'écriture se rattache à la place.
	 *
	 * Au cas par défaut, la facture enregistrée puis l'écriture rattachée laissent encore une écriture à passer quand le
	 * règlement n'est pas en entier au compte de ce fournisseur (`isDue`, `isDue()`) : l'écran la dit, et demande de vérifier
	 * la TVA que l'écriture trouvée a déjà déduite (`isVatDeducted`, `isVatDeducted()`).
	 *
	 * Pour une échéance, qui ne s'enregistre jamais sans l'opération qui la prélève, `PIECE_INSTALLMENT` est son règlement :
	 * l'écriture se supprime avant, si elle est modifiable et ne contient que lui (`isRemovable()`). Celle d'un autre
	 * fournisseur, ou déjà lettrée, règle autre chose.
	 *
	 * @param \Collection $cCashflow Opérations lues par `Cashflow::getSelection()`
	 * @return list<array>
	 */
	public static function checkProof(\structure\Structure $eStructure, \Collection $cCashflow, \proof\Proof $eProof, array $chosen): array {

		$eProof->expects(['thirdParty', 'vatByRate']);

		$writingAlerts = self::judge(self::getBankLines($cCashflow), $chosen);

		if($writingAlerts === []) {
			return [];
		}

		$ccOperation = self::getPieces($writingAlerts);
		$isInstallment = $eProof->isPaymentSchedule();

		foreach($writingAlerts as $index => ['eCashflow' => $eCashflow, 'eOperation' => $eOperationBank]) {

			$cOperationHash = $ccOperation[$eOperationBank['hash']];

			$writingAlerts[$index]['isInstallment'] = $isInstallment;

			if($isInstallment) {
				$writingAlerts[$index]['piece'] = self::isInstallmentSettlement($cOperationHash, $eOperationBank, $eProof['thirdParty']) ? self::PIECE_INSTALLMENT : self::PIECE_UNKNOWN;
			} else {

				$writingAlerts[$index]['piece'] = self::getPiece($eCashflow, $cOperationHash, $eOperationBank, $eProof['thirdParty']);

				if($writingAlerts[$index]['piece'] === self::PIECE_PURCHASE) {
					$writingAlerts[$index]['isVatMissing'] = self::isVatMissing($eStructure, $eCashflow, $cOperationHash, $eProof);
				}

				if($writingAlerts[$index]['piece'] === self::PIECE_UNKNOWN) {
					$writingAlerts[$index]['isDue'] = self::isDue($cOperationHash, $eOperationBank, $eProof['thirdParty']);
					$writingAlerts[$index]['isVatDeducted'] = ($writingAlerts[$index]['isDue'] and self::isVatDeducted($cOperationHash, $eCashflow['type']));
				}

			}

		}

		return $writingAlerts;

	}

	// Ce que l'écriture trouvée est pour la facture ou l'avoir de ce fournisseur, selon la règle de checkProof()
	private static function getPiece(Cashflow $eCashflow, \Collection $cOperationHash, \journal\Operation $eOperationBank, \thirdParty\ThirdParty $eThirdParty): string {

		$cOperationSupplier = self::getSupplierLines($cOperationHash);

		if(self::hasOtherSupplier($cOperationSupplier, $eThirdParty)) {
			return self::PIECE_UNKNOWN;
		}

		$settled = round($cOperationSupplier->sum(fn(\journal\Operation $eOperation) => $eOperation->getSignedAmount()), 2);

		if($settled === 0.0 and self::isPurchase($cOperationHash, $eOperationBank, $eThirdParty, $eCashflow['type'])) {
			return self::PIECE_PURCHASE;
		}

		if($settled === -$eOperationBank->getSignedAmount()) {
			return self::hasLettering($cOperationSupplier) ? self::PIECE_SETTLEMENT_LETTERED : self::PIECE_SETTLEMENT;
		}

		return self::PIECE_UNKNOWN;

	}

	// L'écriture trouvée n'est que le règlement de l'échéance de ce fournisseur, et se supprime
	private static function isInstallmentSettlement(\Collection $cOperationHash, \journal\Operation $eOperationBank, \thirdParty\ThirdParty $eThirdParty): bool {

		$cOperationSupplier = self::getSupplierLines($cOperationHash);

		return (
			self::isRemovable($cOperationHash, $eOperationBank, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES) and
			self::hasOtherSupplier($cOperationSupplier, $eThirdParty) === FALSE and
			self::hasLettering($cOperationSupplier) === FALSE
		);

	}

	private static function getSupplierLines(\Collection $cOperationHash): \Collection {
		return $cOperationHash->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES));
	}

	// Lettrée en entier ou en partie : un lettrage partiel n'a pas de date
	private static function hasLettering(\Collection $cOperationSupplier): bool {
		return $cOperationSupplier->contains(fn(\journal\Operation $eOperation) => $eOperation['lettering'] !== NULL);
	}

	/**
	 * Une de ces lignes 401 ou 404 désigne un autre fournisseur que celui du justificatif. Une ligne sans tiers en est un
	 * autre à côté de lignes qui en ont un. Quand toutes sont sans tiers, chaque compte exact est un fournisseur, comme pour
	 * `OperationLib::getAssetPurchaseKey()` : un seul compte peut être celui du justificatif, deux non.
	 */
	private static function hasOtherSupplier(\Collection $cOperationSupplier, \thirdParty\ThirdParty $eThirdParty): bool {

		if($cOperationSupplier->contains(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->notEmpty())) {
			return $cOperationSupplier->contains(fn(\journal\Operation $eOperation) => $eOperation['thirdParty']->is($eThirdParty) === FALSE);
		}

		return (count(array_unique($cOperationSupplier->getColumn('accountLabel'))) > 1);

	}

	/**
	 * L'écriture ne contient que l'achat et la ligne de banque : une charge ou une immobilisation au moins dans le sens de
	 * l'achat, et aucune ligne hors de ces comptes, de la TVA d'un achat (4456, et 4452 quand elle est autoliquidée) et du
	 * compte du fournisseur, dont getPiece() a lu le solde. Aucune ligne n'est au nom d'un autre que lui.
	 */
	private static function isPurchase(\Collection $cOperationHash, \journal\Operation $eOperationBank, \thirdParty\ThirdParty $eThirdParty, string $type): bool {

		$classes = [
			...self::PURCHASE_CLASSES,
			\account\AccountSetting::VAT_BUY_CLASS_PREFIX,
			\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS,
			...\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES,
		];

		return (
			self::getCharges($cOperationHash, $type)->notEmpty() and
			$cOperationHash->contains(fn(\journal\Operation $eOperation) => (
				$eOperation->is($eOperationBank) === FALSE and
				\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classes) === FALSE
			)) === FALSE and
			$cOperationHash->contains(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::ASSET_DEPOSIT_CLASSES)) === FALSE and
			$cOperationHash->contains(fn(\journal\Operation $eOperation) => (
				$eOperation['thirdParty']->notEmpty() and
				$eOperation['thirdParty']->is($eThirdParty) === FALSE
			)) === FALSE
		);

	}

	/**
	 * L'achat trouvé n'a aucune TVA déductible (4456), et la pièce en a une, que la structure déduit à la date de
	 * l'opération. Une TVA que la lecture n'a pas trouvée (`vatByRate` à NULL) ne se dit pas : rien ne dit qu'il y en a une.
	 */
	private static function isVatMissing(\structure\Structure $eStructure, Cashflow $eCashflow, \Collection $cOperationHash, \proof\Proof $eProof): bool {

		return (
			\proof\ProofLib::getVat($eProof) !== 0.0 and
			$cOperationHash->contains(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_BUY_CLASS_PREFIX)) === FALSE and
			\structure\ConfigurationLib::getHasVatByDate($eStructure, $eCashflow['date'])
		);

	}

	/**
	 * Une fois l'écriture rattachée, la facture reste due : au nom de ce fournisseur, les lignes 401 et 404 font moins que la
	 * ligne de banque. Une ligne sans tiers de ces comptes ne le solde pas.
	 */
	private static function isDue(\Collection $cOperationHash, \journal\Operation $eOperationBank, \thirdParty\ThirdParty $eThirdParty): bool {

		$cOperationSupplier = $cOperationHash->find(fn(\journal\Operation $eOperation) => (
			$eOperation['thirdParty']->notEmpty() and
			$eOperation['thirdParty']->is($eThirdParty) and
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES)
		));

		$settled = round($cOperationSupplier->sum(fn(\journal\Operation $eOperation) => $eOperation->getSignedAmount()), 2);
		$amount = -$eOperationBank->getSignedAmount();

		return ($settled * ($amount <=> 0.0) < abs($amount));

	}

	/**
	 * L'écriture déduit déjà une TVA (4456) que la facture déduira aussi, ou reprend celle d'un avoir. Elle le fait tout
	 * autant quand la contrepartie de cette TVA est dans l'écriture, au 4452 si elle est autoliquidée, au 4458 si un acompte
	 * a été saisi avec son taux.
	 */
	private static function isVatDeducted(\Collection $cOperationHash, string $type): bool {

		$side = self::getSide($type);

		return $cOperationHash->contains(fn(\journal\Operation $eOperation) => (
			$eOperation['type'] === $side and
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_BUY_CLASS_PREFIX)
		));

	}

	/**
	 * Le même doute au rapprochement d'une vente ou d'une facture, dont l'import écrira le règlement. Deux corrections
	 * s'offrent alors, et l'écran ne peut proposer que celle qui tient :
	 * - supprimer l'écriture avant de rapprocher (`isRemovable`), si elle est modifiable et ne contient que ce règlement :
	 *   deux lignes, la banque et un compte de tiers. Une ligne de plus disparaitrait avec elle ;
	 * - sinon la rattacher sans rapprocher. Le règlement n'est pas importé, et la TVA d'une vente due à l'encaissement
	 *   reste au compte d'attente (`isVatPending`), celle d'un avoir remboursé à un client aussi.
	 *
	 * @param \Collection $cCashflow Opérations lues par `Cashflow::getSelection()`
	 * @param bool $isSale La pièce rapprochée est une vente ou sa facture, seule à avoir une TVA en attente au 44588
	 * @return list<array>
	 */
	public static function checkReconciliation(\structure\Structure $eStructure, \Collection $cCashflow, bool $isSale, array $chosen): array {

		$writingAlerts = self::judge(self::getBankLines($cCashflow), $chosen);

		if($writingAlerts === []) {
			return [];
		}

		$ccOperation = self::getPieces($writingAlerts);

		foreach($writingAlerts as $index => ['eCashflow' => $eCashflow, 'eOperation' => $eOperationBank]) {

			$writingAlerts[$index]['isRemovable'] = self::isRemovable($ccOperation[$eOperationBank['hash']], $eOperationBank, \account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES);

			$writingAlerts[$index]['isVatPending'] = (
				$isSale and
				\structure\ConfigurationLib::getHasVatByDate($eStructure, $eCashflow['date']) and
				\structure\ConfigurationLib::getVatOnDebitsByDate($eStructure, $eCashflow['date']) === FALSE
			);

		}

		return $writingAlerts;

	}

	/** L'écriture est modifiable et ne contient que le règlement : la ligne de banque, et le même montant à un compte de `$classes`. */
	private static function isRemovable(\Collection $cOperationHash, \journal\Operation $eOperationBank, array $classes): bool {

		return (
			$cOperationHash->count() === 2 and
			$cOperationHash->contains(fn(\journal\Operation $eOperation) => (
				\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classes) and
				$eOperation->getSignedAmount() === -$eOperationBank->getSignedAmount()
			)) and
			$cOperationHash->contains(fn(\journal\Operation $eOperation) => $eOperation->acceptDelete() === FALSE) === FALSE
		);

	}

	// Les écritures entières des doutes, par leur groupe : la ligne de banque ne dit pas ce qu'elles contiennent d'autre
	private static function getPieces(array $writingAlerts): \Collection {
		return \journal\OperationLib::getByHashes(array_map(fn(array $writingAlert) => $writingAlert['eOperation']['hash'], $writingAlerts))->reindex('hash');
	}

	/**
	 * Les écritures déjà au journal qui portent peut-être ces opérations, à l'engagement : leur ligne de banque est libre,
	 * à leur montant, et le rattachement la prendrait telle quelle. Rien n'est levé : l'import et les propositions de
	 * rapprochement, qui n'ont pas de case, en font leur propre refus. Une même ligne peut répondre à deux opérations.
	 *
	 * `isPartial` dit que l'opération a déjà un règlement rapproché : seul son reste est cherché. `piece` et `isInstallment`
	 * ne se remplissent qu'au règlement d'une facture ou d'une échéance depuis son justificatif (checkProof()),
	 * `isVatMissing` que devant l'achat, `isDue` et `isVatDeducted` qu'à son cas par défaut, `isRemovable` et `isVatPending`
	 * qu'au rapprochement (checkReconciliation()).
	 *
	 * @param \Collection $cCashflow Opérations lues par `Cashflow::getSelection()`
	 * @return list<array{type: string, key: string, eCashflow: Cashflow, eOperation: \journal\Operation, isGroup: bool, isPartial: bool, piece: ?string, isInstallment: ?bool, isVatMissing: ?bool, isDue: ?bool, isVatDeducted: ?bool, isRemovable: ?bool, isVatPending: ?bool}> les plus proches en date d'abord
	 */
	public static function getBankLines(\Collection $cCashflow): array {

		$cCashflowLink = $cCashflow->find(fn(Cashflow $eCashflow) => \journal\OperationLib::acceptLinkByDate($eCashflow));
		$freeBankLines = \journal\OperationLib::getFreeBankLines($cCashflowLink);

		$writingAlerts = [];

		foreach($cCashflowLink as $eCashflow) {

			$dateMin = date('Y-m-d', strtotime($eCashflow['date'].' - '.self::BANK_LINE_DAYS_BEFORE.' days'));
			$dateMax = date('Y-m-d', strtotime($eCashflow['date'].' + '.self::BANK_LINE_DAYS_AFTER.' days'));

			$cOperation = ($freeBankLines[$eCashflow['id']] ?? new \Collection())
				->find(fn(\journal\Operation $eOperation) => ($eOperation['date'] >= $dateMin and $eOperation['date'] <= $dateMax))
				->sort(fn(\journal\Operation $eOperation1, \journal\Operation $eOperation2) => self::getDistance($eCashflow, $eOperation1) <=> self::getDistance($eCashflow, $eOperation2));

			foreach($cOperation->slice(0, min($cOperation->count(), self::BANK_LINE_MAX)) as $eOperation) {

				$writingAlerts[] = [
					'type' => self::BANK_LINE,
					'key' => self::getKey(self::BANK_LINE, $eOperation),
					'eCashflow' => $eCashflow,
					'eOperation' => $eOperation,
					'isGroup' => ($cCashflow->count() > 1),
					'isPartial' => $eCashflow['cReconciliation']->notEmpty(),
					'piece' => NULL,
					'isInstallment' => NULL,
					'isVatMissing' => NULL,
					'isDue' => NULL,
					'isVatDeducted' => NULL,
					'isRemovable' => NULL,
					'isVatPending' => NULL,
				];

			}

		}

		usort($writingAlerts, fn(array $writingAlert1, array $writingAlert2) => self::getDistance($writingAlert1['eCashflow'], $writingAlert1['eOperation']) <=> self::getDistance($writingAlert2['eCashflow'], $writingAlert2['eOperation']));

		return $writingAlerts;

	}

	// Les jours qui séparent l'écriture de l'opération, puis l'identifiant : deux envois du même écran voient les mêmes lignes
	private static function getDistance(Cashflow $eCashflow, \journal\Operation $eOperation): array {
		return [abs(strtotime($eCashflow['date']) - strtotime($eOperation['date'])), $eOperation['id']];
	}

	/**
	 * Le seul endroit où un doute se lève : les cases cochées sont rendues avec les autres tant qu'il en reste une, et un
	 * envoi ne reçoit qu'un message. La ligne de banque que deux opérations voient fait une seule case, sur la plus proche.
	 */
	private static function judge(array $writingAlerts, array $chosen): array {

		$judged = [];

		foreach($writingAlerts as $writingAlert) {
			$judged[$writingAlert['key']] ??= $writingAlert + ['isChosen' => in_array($writingAlert['key'], $chosen, TRUE)];
		}

		$waiting = array_filter($judged, fn(array $writingAlert) => $writingAlert['isChosen'] === FALSE);

		if($waiting === []) {
			return [];
		}

		$isBankLine = fn(array $writingAlert) => $writingAlert['type'] === self::BANK_LINE;
		$bankLines = array_filter($judged, $isBankLine);

		// Changer le compte de l'opération lève les autres doutes, jamais celui de la ligne de banque, dont le refus compte
		// toutes les cases que l'écran montre, celles déjà cochées comprises
		[$failName, $arguments] = match(count(array_filter($waiting, $isBankLine))) {
			0 => ['Cashflow::writingAlert.check', []],
			count($waiting) => ['Cashflow::writingAlert.bankLine', [count($bankLines), reset($bankLines)['isGroup']]],
			default => ['Cashflow::writingAlert.all', []],
		};

		\Fail::log($failName, $arguments, wrapper: 'writingAlert');

		return array_values($judged);

	}

	/**
	 * Les doutes d'un achat passé en direct, ou `NULL` quand un refus est levé.
	 *
	 * @return list<array{type: string, key: string, eOperation: \journal\Operation, eProof: \proof\Proof, eThirdParty: \thirdParty\ThirdParty, amount: float}>|null
	 */
	private static function getPurchaseAlerts(\financialYear\FinancialYear $eFinancialYear, \Collection $cCashflow, \Collection $cOperation, float $amount): ?array {

		$type = $cCashflow->first()['type'];
		$cOperationCharge = self::getCharges($cOperation, $type);

		// Une ligne au compte du fournisseur règle déjà sa dette : checkSupplierDebt() en juge
		$hasSupplierLine = $cOperation->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))->notEmpty();

		if($cOperationCharge->empty() or $hasSupplierLine) {
			return [];
		}

		$eProof = self::getProof($cCashflow);
		$writingAlerts = [];

		$proofType = self::getProofType($eProof, $eFinancialYear);

		if($proofType !== NULL and $proofType !== self::PROOF_INVOICE_PREVIOUS) {
			$writingAlerts[] = [
				'type' => $proofType,
				'key' => self::getKey($proofType, $eProof),
				'eOperation' => new \journal\Operation(),
				'eProof' => $eProof,
				'eThirdParty' => $eProof['thirdParty'],
				'amount' => $amount,
			];
		}

		$eThirdParty = self::getThirdParty($cCashflow, $cOperationCharge, $eProof);

		if($eThirdParty->notEmpty()) {

			$writingAlertOpen = self::getOpenInvoice($type, $cOperationCharge, $eThirdParty, $eProof, $amount);

			// La même pièce refuse : aucune case ne lève ce refus, seul un numéro de pièce complété
			if($writingAlertOpen === NULL) {
				return NULL;
			}

			$writingAlerts = array_merge($writingAlerts, $writingAlertOpen);

		}

		// Après la même pièce, dont le refus dit déjà que la facture est au journal
		if($proofType === self::PROOF_INVOICE_PREVIOUS) {
			\Fail::log('Cashflow::writingAlert.proofInvoiceYear', [$eProof]);
			return NULL;
		}

		return $writingAlerts;

	}

	/**
	 * Les lignes de charge et d'immobilisation dans le sens de l'achat : une sortie d'argent les débite, le remboursement
	 * d'un avoir les crédite.
	 *
	 * @param string $type Le sens de l'opération bancaire
	 */
	private static function getCharges(\Collection $cOperation, string $type): \Collection {

		$side = self::getSide($type);

		return $cOperation->find(fn(\journal\Operation $eOperation) => (
			$eOperation['type'] === $side and
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], self::PURCHASE_CLASSES)
		));

	}

	// Le sens où une opération bancaire écrit l'achat ou l'avoir qu'elle règle, à l'opposé de sa ligne de banque
	private static function getSide(string $type): string {

		return match($type) {
			Cashflow::DEBIT => \journal\Operation::DEBIT,
			Cashflow::CREDIT => \journal\Operation::CREDIT,
		};

	}

	// La facture déjà au compte du fournisseur : sa pièce refuse (NULL), son seul montant fait douter
	private static function getOpenInvoice(string $type, \Collection $cOperationCharge, \thirdParty\ThirdParty $eThirdParty, \proof\Proof $eProof, float $amount): ?array {

		$eOperationOpen = \preaccounting\BankLib::getOpenInvoice(
			$eThirdParty,
			$amount,
			match($type) {
				Cashflow::DEBIT => \journal\Operation::CREDIT,
				Cashflow::CREDIT => \journal\Operation::DEBIT,
			},
			self::getDocument($cOperationCharge, $eProof),
			lock: TRUE
		);

		if($eOperationOpen->empty()) {
			return [];
		}

		if($eOperationOpen['isDocument']) {
			\Fail::log('Cashflow::writingAlert.openInvoiceDocument', [$eThirdParty, $eOperationOpen]);
			return NULL;
		}

		return [[
			'type' => self::OPEN_INVOICE,
			'key' => self::getKey(self::OPEN_INVOICE, $eOperationOpen),
			'eOperation' => $eOperationOpen,
			'eProof' => new \proof\Proof(),
			'eThirdParty' => $eThirdParty,
			'amount' => $amount,
		]];

	}

	/**
	 * Un refus que ce contrôle a levé : la réponse reprend alors la zone des doutes, que l'envoi précédent a pu
	 * remplir d'une case qui ne vaut plus.
	 */
	public static function isRefused(\FailWatch $fw): bool {

		foreach($fw->get() as [, $name]) {
			if(str_contains($name, 'Cashflow::writingAlert.')) {
				return TRUE;
			}
		}

		return FALSE;

	}

	/** Ce que l'écran poste pour lever un doute : sa nature et la ligne ou le justificatif vus, pour qu'un autre redemande le choix. */
	public static function getKey(string $type, \journal\Operation|\proof\Proof $e): string {
		return $type.'-'.$e['id'];
	}

	/** Les doutes levés, tels que la grille les poste : une liste de chaînes, qu'un envoi forgé peut ne pas être. */
	public static function getChosen(array $input): array {
		return array_values(array_filter(var_filter($input['writingAlert'] ?? [], 'array'), is_string(...)));
	}

	/**
	 * La facture ou l'avoir seul rattaché aux opérations, sans écriture : c'est lui que l'opération règle, son tiers
	 * et son numéro désignent le fournisseur et la pièce quand la grille ne les porte pas.
	 */
	private static function getProof(\Collection $cCashflow): \proof\Proof {

		$cProof = new \Collection();

		foreach(\proof\WritingLib::getProofsByCashflows($cCashflow->getIds()) as $cProofAttached) {
			$cProof->mergeCollection($cProofAttached);
		}

		if($cProof->count() !== 1) {
			return new \proof\Proof();
		}

		$eProof = $cProof->first();

		if(
			\preaccounting\BankLib::isInvoiceProof($eProof) === FALSE or
			$eProof['direction'] !== \proof\Proof::IN
		) {
			return new \proof\Proof();
		}

		return $eProof;

	}

	/**
	 * La facture ou l'avoir rattaché fait douter par sa date : l'écran ne dit pas alors qu'elle s'enregistre d'abord au
	 * compte du fournisseur, ce que le doute contredirait. Une facture du même exercice, ou d'un exercice précédent
	 * encore ouvert, s'y enregistre bien.
	 */
	public static function isYearDoubted(\Collection $cCashflow, \financialYear\FinancialYear $eFinancialYear): bool {
		return in_array(self::getProofType(self::getProof($cCashflow), $eFinancialYear), [
			self::PROOF_INVOICE_CLOSED, self::PROOF_INVOICE_BEFORE, self::PROOF_INVOICE_NEXT, self::PROOF_CREDIT_NOTE_NEXT
		], TRUE);
	}

	/**
	 * Ce que dit la date de la facture rattachée sans écriture, au regard de l'exercice de l'opération : un doute, un
	 * refus, ou rien (NULL). Le doute du même exercice et le refus renvoient à la fiche du justificatif, et ne valent que
	 * si elle peut enregistrer la facture à l'engagement (tiers connu, aucune facture électronique appariée, compte
	 * fournisseur au plan, comme `\proof\WritingLib::isWritable()`). Un exercice clos n'en reçoit plus, et l'exercice
	 * suivant peut ne pas être créé : la date suffit.
	 */
	private static function getProofType(\proof\Proof $eProof, \financialYear\FinancialYear $eFinancialYear): ?string {

		if($eProof->empty() or $eProof['written'] or $eProof['date'] === NULL) {
			return NULL;
		}

		if($eProof['date'] > $eFinancialYear['endDate']) {
			return match($eProof['nature']) {
				\proof\Proof::INVOICE => self::PROOF_INVOICE_NEXT,
				\proof\Proof::CREDIT_NOTE => self::PROOF_CREDIT_NOTE_NEXT,
			};
		}

		$eFinancialYearProof = \financialYear\FinancialYearLib::getByDate($eProof['date']);

		// Sans exercice à cette date, qui ne suit pas l'exercice de l'opération : avant le premier, ou entre deux exercices
		if($eFinancialYearProof->empty()) {
			return ($eProof['date'] < \financialYear\FinancialYearLib::getFirstFinancialYear()['startDate']) ? self::PROOF_INVOICE_BEFORE : NULL;
		}

		if($eFinancialYearProof->isClosed()) {
			return self::PROOF_INVOICE_CLOSED;
		}

		if(
			$eProof['thirdParty']->empty() or
			$eProof['invoicing']->notEmpty() or
			$eFinancialYearProof->isAccrualEnabled() === FALSE or
			\account\AccountLib::askByClass(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, $eFinancialYearProof)->empty()
		) {
			return NULL;
		}

		return $eFinancialYearProof->is($eFinancialYear) ? self::PROOF_INVOICE : self::PROOF_INVOICE_PREVIOUS;

	}

	// Le fournisseur : celui de la grille, à défaut celui du justificatif, à défaut celui que la banque a reconnu
	private static function getThirdParty(\Collection $cCashflow, \Collection $cOperationCharge, \proof\Proof $eProof): \thirdParty\ThirdParty {

		$cThirdParty = $cOperationCharge->getColumnCollection('thirdParty');

		if($eProof->notEmpty()) {
			$cThirdParty[] = $eProof['thirdParty'];
		}

		$cThirdParty->mergeCollection($cCashflow->getColumnCollection('suggestedThirdParty'));

		$eThirdParty = $cThirdParty->find(fn(\thirdParty\ThirdParty $eThirdParty) => $eThirdParty->notEmpty(), limit: 1, default: new \thirdParty\ThirdParty());

		return $eThirdParty->empty() ? $eThirdParty : \thirdParty\ThirdPartyLib::getById($eThirdParty['id'], ['id', 'name', 'supplierAccountNumber']);

	}

	// La pièce : celle de la grille, à défaut le numéro du justificatif
	private static function getDocument(\Collection $cOperationCharge, \proof\Proof $eProof): ?string {

		$eOperation = $cOperationCharge->find(fn(\journal\Operation $eOperation) => ($eOperation['document'] !== NULL and $eOperation['document'] !== ''), limit: 1, default: new \journal\Operation());

		if($eOperation->notEmpty()) {
			return $eOperation['document'];
		}

		return $eProof->empty() ? NULL : $eProof->getNumberDocument();

	}

}
?>

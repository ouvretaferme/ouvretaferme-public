<?php
namespace preaccounting;

Class FecInvoicingLib extends FecLib {

	private \Collection $cInvoicing;
	private \journal\JournalCode $eJournalCodeSell;

	public function __construct(
		protected \Collection $cAccount,
		protected \Search $search = new \Search(),
		\Collection $cInvoicing = new \Collection(),
		protected bool $forImport = FALSE,
		protected int &$nextNumber = 1,
		protected bool $withCashPayments = FALSE,
	) {

		$this->cInvoicing = $cInvoicing->empty() ? InvoicingLib::getForExport($search) : $cInvoicing;

		$this->eJournalCodeSell = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_SELL);

	}

	/**
	 * Avec $paymentsOnly, seules les pièces de règlement des documents à l'engagement sortent : ces
	 * documents sont datés d'une autre période que celle de leurs règlements (FecLib::generateAll()).
	 * Avec $withoutSettlements, chaque pièce sort sans ses contreparties ni ses pièces de règlement : la reprise d'un
	 * acompte par sa finale n'en inverse que l'avance (FecLib::generateInvoicingDepositTakeover()).
	 */
	public function generate(?string $counterpart = NULL, \payment\Method $eMethod = new \payment\Method(), bool $settleOverpayment = FALSE, bool $paymentsOnly = FALSE, bool $withoutSettlements = FALSE): array {

		$fecData = [];
		$nInvoicings = 0;
		$eJournalCodeBuy = NULL;

		// Pré-chargement batch des items + injection du parent dans chaque ligne (cf. getAccountNumber)
		InvoicingLib::attachItemsToLines($this->cInvoicing);
		$this->prepareVatDeducted($this->cInvoicing);

		$cPaymentCommission = new \Collection();

		foreach($this->cInvoicing as $eInvoicing) {
			$cPaymentCommission->mergeCollection($eInvoicing['cPayment']);
		}

		self::fillCommission($cPaymentCommission);

		foreach($this->cInvoicing as $eInvoicing) {

			$eFinancialYearInvoicing = \financialYear\FinancialYearLib::getFinancialYearForDate($eInvoicing['date'], $this->getFinancialYears());
			$isAccrual = (self::isAccrual($eFinancialYearInvoicing) and self::acceptAccrualDocument($eInvoicing));

			if($paymentsOnly and $isAccrual === FALSE) {
				continue;
			}

			$date = $isAccrual ? $eInvoicing['date'] : ($eInvoicing['paidAt'] ?? $eInvoicing['date']);

			$document = $eInvoicing['number'] ?? '';
			$description = $document;

			// Direction : acheteur (vente, VEN/44571) par défaut, vendeur (achat, ACH/44566, sens inversé)
			$isPurchase = $eInvoicing->isBuyer();
			$isReversed = $eInvoicing->isReversedEntry();

			// Facture finale avec acompte(s) : reprise (inverse 4191-409/44587 + reconnaît le produit/charge repris)
			$cDeposit = InvoicingLib::getDeposits($eInvoicing);

			// Le fichier laisse la finale que l'import fait attendre (InvoicingLib::getPaperDepositIds()), et ses règlements
			if($this->forImport === FALSE and isset($eInvoicing['eDepositAwaited'])) {
				continue;
			}

			if($cDeposit->notEmpty()) {
				$itemsDeposit = $this->generateInvoicingDepositTakeover($cDeposit, $date, $document, $eInvoicing, $eInvoicing['id'], isPurchase: $isPurchase, isCashReceipts: \financialYear\FinancialYearLib::getFinancialYearForDate($date, $this->getFinancialYears())->isCashReceipts());
				$vatDeposit = $this->getInvoicingDepositVat($cDeposit);

				// La TVA d'un acompte d'achat qui attend encore au 44589 passe au 44566 avec la finale, pour un bien
				if($isAccrual and $isPurchase) {
					$itemsDeposit = array_merge($itemsDeposit, $this->generatePurchaseDepositVatLines(
						shares      : $this->getPurchaseDepositVatLeft($eInvoicing, $cDeposit)['final'],
						date        : $date,
						eJournalCode: \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BUY),
						document    : $document,
						documentDate: $date,
						paymentDate : $date,
						paymentName : '',
						compAuxLib  : '',
						origin      : 'invoicing',
						elementId   : $eInvoicing['id'],
					));
				}

				// Un acompte réglé au cahier sur la vente a écrit sa TVA au 44571 : la ventilation de la finale la retire du reste
				$itemsDepositRatio = $isPurchase ? $itemsDeposit : self::getDepositItemsForRatio($itemsDeposit, $cDeposit);

			} else {
				$itemsDeposit = [];
				$itemsDepositRatio = [];
				$vatDeposit = 0.0;
			}

			if($isPurchase) {
				$eJournalCode = ($eJournalCodeBuy ??= \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_BUY));
				$vatAccount = \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT;
				$thirdAccount = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS;
				$thirdAccountAsset = \account\AccountSetting::THIRD_ACCOUNT_ASSET_SUPPLIER_DEBT_CLASS;
				$compAuxLib = ($eInvoicing['seller']['name'] ?? '');
			} else {
				$eJournalCode = $this->eJournalCodeSell;
				$vatAccount = \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT;
				$thirdAccount = \account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS;
				$thirdAccountAsset = NULL;
				$compAuxLib = ($eInvoicing['buyer']['name'] ?? '');
			}

			$eFinancialYear = $isAccrual ? $eFinancialYearInvoicing : \financialYear\FinancialYearLib::getFinancialYearForDate($date, $this->getFinancialYears());
			$vatPendingAccount = NULL;
			$vatPendingServicePlan = NULL;

			if($isAccrual and $isPurchase) {
				[$vatPendingAccount, $vatPendingServicePlan] = self::getPurchaseVatPending($eInvoicing, $eFinancialYear);
			} else if($isAccrual) {
				$vatPendingAccount = self::getSaleVatPendingAccount($eInvoicing, $this->getVatChargeabilityHistory());
			}

			$ratios = new RatioTransactionLib(
				$eInvoicing,
				$this->cAccount,
				($eFinancialYear->notEmpty() and $eFinancialYear->isCashReceipts()),
				cPayment: $isAccrual ? new \Collection() : $eInvoicing['cPayment'],
				itemsDeposit: $itemsDepositRatio,
				vatDeposit: $vatDeposit,
				isAccrual: $isAccrual,
				splitAssets: $isPurchase,
			)->filter(new \payment\Payment(), $eMethod);

			if($paymentsOnly) {
				$items = [];
			} else {
				$items = $this->generateFecData(
					ratios           : $ratios,
					date             : $date,
					eJournalCode     : $eJournalCode,
					document         : $document,
					documentDate     : $date,
					compAuxLib       : $compAuxLib,
					counterpart      : $isAccrual ? $thirdAccount : $counterpart,
					description      : $description,
					vatAccount       : $vatAccount,
					origin           : 'invoicing',
					counterpartNumber: NULL,
					elementId        : $eInvoicing['id'],
					isCashReceipts   : ($eFinancialYear['accountingMode'] ?? NULL) === \financialYear\FinancialYear::CASH_RECEIPTS,
					isDeposit        : self::isDepositAdvance($eInvoicing['profile'], $isPurchase, ($eFinancialYear->notEmpty() and $eFinancialYear->isCashReceipts())),
					isPurchase       : $isPurchase,
					isReversed       : $isReversed,
					nextNumber       : $this->nextNumber,
					isAccrual        : $isAccrual,
					vatPendingAccount: $vatPendingAccount,
					vatPendingServicePlan: $vatPendingServicePlan,
					counterpartAsset : $isAccrual ? $thirdAccountAsset : NULL,
					counterpartAccountLabel: $isAccrual ? self::getThirdPartyAccountLabel($eInvoicing) : NULL,
					vatDeducted      : $this->getVatDeducted($eInvoicing, $isPurchase, ($eFinancialYear->notEmpty() and $eFinancialYear->isCashReceipts()), $isAccrual),
					withoutSettlements: $withoutSettlements,
				);
			}

			if($settleOverpayment and $isAccrual === FALSE) {
				$this->mergeOverpaymentLines(
					items              : $items,
					ratios             : $ratios,
					eElement           : $eInvoicing,
					isPurchaseDirection: ($isPurchase !== $isReversed),
					date               : $date,
					eJournalCode       : $eJournalCode,
					description        : $description,
					document           : $document,
					documentDate       : $date,
					paymentDate        : NULL,
					compAuxLib         : $compAuxLib,
					origin             : 'invoicing',
					elementId          : $eInvoicing['id'],
				);
			}

			if($isAccrual and $items !== []) {
				$items = array_merge($items, $this->generateAdvanceTakeover(
					cPayment               : $eInvoicing['cPayment'],
					items                  : $items,
					date                   : $date,
					eJournalCode           : $eJournalCode,
					document               : $document,
					compAuxLib             : $compAuxLib,
					origin                 : 'invoicing',
					eDocument              : $eInvoicing,
					isPurchase             : $isPurchase,
					thirdAccount           : $thirdAccount,
					counterpartAccountLabel: self::getThirdPartyAccountLabel($eInvoicing),
					vatPendingAccount      : $vatPendingAccount,
					nextNumber             : $this->nextNumber,
				));
			}

			$fecData = array_merge($fecData, $items);

			// On a comptabilisé la facture => on comptabilise la reprise sur les acomptes. Une finale
			// intégralement couverte par ses acomptes est dans ce cas sans produire de ligne à elle :
			// RatioTransactionLib écarte tout taux dont le montant est nul, et sa reprise porte alors
			// l'écriture entière. À l'engagement, elle l'est aussi quand elle garde ses montants pleins : le client ne
			// doit plus rien, et aucun règlement ne portera la reprise.
			$isCounted = FALSE;

			$isSale = ($isPurchase === FALSE and $isReversed === FALSE);
			$isSettledByDeposits = ($isSale and FecTakeoverLib::isSettledByDeposits($eInvoicing));

			if($paymentsOnly === FALSE and (count($items) > 0 or ($itemsDeposit !== [] and ($isAccrual or ($isSettledByDeposits and $this->forImport === FALSE) or $ratios->getByVat() === [])))) {

				// Comme pour une facture de vente (FecInvoiceLib) : la taxe que rien d'autre ne portera
				if($items === [] and $isSettledByDeposits) {
					$itemsDeposit = FecTakeoverLib::addVatLeft($this->cAccount, $eInvoicing, $cDeposit, $itemsDeposit, $date, $document);
				}

				$fecData = array_merge($fecData, $itemsDeposit);
				$isCounted = TRUE;
			}

			$this->nextNumber++;

			// À l'import les règlements entrent un à un, chacun le mois de son mouvement
			if($isAccrual and $this->forImport === FALSE and $withoutSettlements === FALSE) {

				$itemsPayment = $this->generateAccrualPaymentsData(
					eDocument        : $eInvoicing,
					cPayment         : $eInvoicing['cPayment'],
					itemsDeposit     : $itemsDepositRatio,
					eMethod          : $eMethod,
					eJournalCode     : $eJournalCode,
					document         : $document,
					documentDate     : $date,
					compAuxLib       : $compAuxLib,
					counterpart      : $thirdAccount,
					description      : $description,
					vatAccount       : $vatAccount,
					vatPendingAccount: $vatPendingAccount,
					origin           : 'invoicing',
					counterpartNumber: NULL,
					isPurchase       : $isPurchase,
					isReversed       : $isReversed,
					nextNumber       : $this->nextNumber,
					vatPendingServicePlan: $vatPendingServicePlan,
					counterpartAsset : $thirdAccountAsset,
					counterpartAccountLabel: self::getThirdPartyAccountLabel($eInvoicing),
					vatDeposit       : $vatDeposit,
				);

				$fecData = array_merge($fecData, $itemsPayment);
				$isCounted = ($isCounted or count($itemsPayment) > 0);

			}

			if($isCounted) {
				$nInvoicings++;
			}

		}

		return [$fecData, $nInvoicings];

	}

	/**
	 * La reprise des acomptes d'une finale, que sa ventilation lit pour n'en garder que le net : sans elle, un
	 * règlement de la finale porterait toute la TVA de la facture, celle des acomptes comprise. Celle d'un acompte réglé au
	 * cahier sur la vente s'y ajoute, comme pour un règlement en banque (getDepositItemsForRatio()).
	 */
	public function getDepositTakeover(\invoicing\Invoicing $eInvoicingFinal): array {

		$cDeposit = InvoicingLib::getDeposits($eInvoicingFinal);

		if($cDeposit->empty()) {
			return [];
		}

		$itemsDeposit = $this->generateInvoicingDepositTakeover(
			$cDeposit,
			$eInvoicingFinal['date'],
			$eInvoicingFinal['number'] ?? '',
			$eInvoicingFinal,
			$eInvoicingFinal['id'],
			isPurchase: $eInvoicingFinal->isBuyer(),
		);

		return $eInvoicingFinal->isBuyer() ? $itemsDeposit : self::getDepositItemsForRatio($itemsDeposit, $cDeposit);

	}

	/** La TVA que les acomptes d'une finale ont écrite sans avance, que sa ventilation retire aussi (getInvoicingDepositVat()). */
	public function getDepositVat(\invoicing\Invoicing $eInvoicingFinal): float {
		return $this->getInvoicingDepositVat(InvoicingLib::getDeposits($eInvoicingFinal));
	}

}
?>

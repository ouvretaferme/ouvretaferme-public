<?php
namespace preaccounting;

/**
 * Le changement d'un numéro de compte dans l'aperçu d'un mois, avant son import.
 *
 * Une écriture n'enregistre pas son compte avant l'import : elle le lit sur les articles ou les lignes de son document, ou
 * sur l'opération bancaire. C'est donc là que le compte se change, pour ce document seulement, et le produit garde le sien.
 */
class ImportAccountLib {

	/**
	 * Pose sur chaque opération `accountTargets`, ce qui porte le compte de chacune de ses écritures, par numéro de compte.
	 * Une écriture absente (tiers, TVA, trésorerie, compte d'une cagnotte ou d'une ligne du cahier) garde le sien.
	 *
	 * @param array $sources ImportLib::getMonth()
	 */
	public static function prepare(\structure\Structure $eStructure, array $sources): void {

		foreach($sources as $source) {
			foreach(['cDocument', 'cOperation'] as $list) {
				foreach($source[$list] as $eElement) {
					$eElement['accountTargets'] = self::getElementTargets($eStructure, $eElement, $source['direction']);
				}
			}
		}

	}

	/**
	 * La clé désigne le document et non l'opération : deux règlements d'une même vente lisent les mêmes articles, et un compte
	 * changé sur l'un vaut pour l'autre.
	 *
	 * @return array<string, array{key: string, type: string, elements: array}>
	 */
	public static function getElementTargets(\structure\Structure $eStructure, \Element $eElement, string $direction): array {

		// Au livre des recettes, le compte ne se lit pas sur l'article (RatioTransactionLib::getAccountFromItem())
		if($eStructure['eFinancialYear']->isCashReceipts() or $eElement['ignoredReason'] !== NULL) {
			return [];
		}

		$targets = [];

		if($eElement instanceof \bank\Cashflow) {

			// Le règlement d'une facture solde le compte de son tiers
			if($eElement['proposal']['eOperationInvoice']->notEmpty()) {
				return [];
			}

			return [
				\account\AccountLabelLib::pad($eElement['proposal']['eAccount']['class']) => [
					'key' => 'cashflow-'.$eElement['id'],
					'type' => 'bank',
					'elements' => [$eElement],
				],
			];

		}

		$eDocument = self::getDocument($eElement);

		if(
			$eDocument->empty() or
			// Un marché n'écrit pas ses articles mais ceux de ses ventes
			($eDocument instanceof \selling\Sale and $eDocument->isMarket())
		) {
			return [];
		}

		$type = ($direction === \invoicing\Invoicing::IN) ? 'purchase' : 'sale';
		$accountLabels = array_column($eElement['operations'], FecLib::FEC_COLUMN_ACCOUNT_LABEL);

		foreach(FecLib::getDocumentItems($eDocument) as $eItem) {

			$accountNumber = $eItem->getAccountNumber();

			// Un abonnement se répartit entre les comptes de ses produits, qu'un seul compte sur l'article effacerait
			if($accountNumber === NULL or count($eItem->getAccountShares(1.0)) !== 1) {
				continue;
			}

			$accountLabel = \account\AccountLabelLib::pad($accountNumber);

			if(in_array($accountLabel, $accountLabels, TRUE) === FALSE) {
				continue;
			}

			$targets[$accountLabel] ??= [
				'key' => self::getDocumentType($eDocument).'-'.$eDocument['id'].'-'.$accountLabel,
				'type' => $type,
				'elements' => [],
			];

			$targets[$accountLabel]['elements'][] = $eItem;

		}

		return $targets;

	}

	private static function getDocument(\Element $eElement): \Element {

		if($eElement instanceof \payment\Payment) {
			return ResumeLib::getPaymentDocument($eElement);
		}

		if($eElement instanceof \cash\Cash) {
			return match($eElement['source']) {
				\cash\Cash::SELL_INVOICE => $eElement['invoice'],
				\cash\Cash::SELL_SALE => $eElement['sale'],
				\cash\Cash::INVOICING => $eElement['invoicing'],
				default => new \selling\Sale(),
			};
		}

		if($eElement instanceof \payment\Wallet) {
			return new \selling\Sale();
		}

		return $eElement;

	}

	private static function getDocumentType(\selling\Invoice|\invoicing\Invoicing|\selling\Sale $eDocument): string {

		return match($eDocument::class) {
			\selling\Invoice::class => 'invoice',
			\invoicing\Invoicing::class => 'invoicing',
			\selling\Sale::class => 'sale',
		};

	}

	/**
	 * Enregistre les comptes changés, tous ou aucun.
	 *
	 * @param array $sources ImportLib::getMonth(), relu : une opération importée ou modifiée depuis l'affichage n'y a plus sa clé
	 * @param array<string, string> $accountNumbersSale le nouveau compte d'une écriture de vente, par clé
	 * @param array<string, string> $accountNumbersPurchase celui d'une écriture d'achat, par clé
	 * @param array<int, string> $accountNumbersCashflow celui d'une opération bancaire, vide quand elle ne doit pas être importée
	 * @return array{changed: int, declined: int}
	 */
	public static function save(\structure\Structure $eStructure, array $sources, array $accountNumbersSale, array $accountNumbersPurchase, array $accountNumbersCashflow): array {

		$fw = new \FailWatch();

		$targets = self::getTargets($eStructure, $sources);

		foreach(['sale' => $accountNumbersSale, 'purchase' => $accountNumbersPurchase] as $type => $accountNumbers) {

			foreach($accountNumbers as $key => $accountNumber) {

				if(($targets[$type][$key] ?? []) === []) {
					\Fail::log('preaccounting\Import::accountGone');
				} else if(is_string($accountNumber) === FALSE or $accountNumber === '') {
					\Fail::log('preaccounting\Sale::accountNumber.empty');
				}

			}

		}

		$cCashflow = self::getCashflows($targets['bank'], array_keys($accountNumbersCashflow));

		if($cCashflow->count() !== count($accountNumbersCashflow)) {
			\Fail::log('preaccounting\Import::accountGone');
		}

		$fw->validate();

		\product\Product::model()->beginTransaction();

		try {

			foreach($accountNumbersSale as $key => $accountNumber) {
				SaleAccountLib::updateAccounts($eStructure, self::getSaleTargets($targets['sale'][$key]), $accountNumber);
			}

			foreach($accountNumbersPurchase as $key => $accountNumber) {
				self::updateLines($targets['purchase'][$key], $accountNumber);
			}

			if($cCashflow->notEmpty()) {
				BankLib::saveAccounts($eStructure, $cCashflow, $cCashflow->getIds(), $accountNumbersCashflow, [], [], []);
			}

		} catch(\Throwable $e) {

			\product\Product::model()->rollBack();

			throw $e;

		}

		\product\Product::model()->commit();

		$declined = count(array_filter($accountNumbersCashflow, fn($accountNumber) => $accountNumber === ''));

		return [
			'changed' => count($accountNumbersSale) + count($accountNumbersPurchase) + count($accountNumbersCashflow) - $declined,
			'declined' => $declined,
		];

	}

	/** @return array{sale: array<string, array>, purchase: array<string, array>, bank: array<string, array>} les articles et les lignes de chaque clé */
	private static function getTargets(\structure\Structure $eStructure, array $sources): array {

		self::prepare($eStructure, $sources);

		$targets = ['sale' => [], 'purchase' => [], 'bank' => []];

		foreach($sources as $source) {
			foreach(['cDocument', 'cOperation'] as $list) {
				foreach($source[$list] as $eElement) {
					foreach($eElement['accountTargets'] as $target) {
						$targets[$target['type']][$target['key']] = $target['elements'];
					}
				}
			}
		}

		return $targets;

	}

	/**
	 * Où écrire le compte pour que l'écriture le lise : sur la ligne quand elle a le sien, sinon sur l'article vendu, que la
	 * ligne de facture électronique recouvre. Jamais sur le produit, dont le compte vaut pour les autres ventes.
	 *
	 * @return array les cibles de SaleAccountLib::updateAccounts()
	 */
	private static function getSaleTargets(array $elements): array {

		$targets = ['products' => [], 'items' => [], 'lines' => [], 'columns' => []];

		foreach($elements as $e) {

			$eItem = ($e instanceof \invoicing\Line) ? $e->getItem() : $e;

			if($e instanceof \invoicing\Line and ($e['accountNumber'] !== NULL or $eItem->empty())) {
				$targets['lines'][$e['id']] = $e;
			} else {
				$targets['items'][$eItem['id']] = $eItem;
			}

		}

		return $targets;

	}

	private static function updateLines(array $lines, string $accountNumber): void {

		$fw = new \FailWatch();

		$cLine = \invoicing\LineLib::getByIds(new \Collection($lines)->getIds(), \invoicing\Line::getSelection() + ['invoicing' => ['profile']]);
		$cLine->validate('canUpdate', 'acceptUpdate', 'acceptUpdateAccountNumber');

		$eLine = $cLine->first();
		$eLine->build(['accountNumber'], ['accountNumber' => $accountNumber], new \PropertyList('update'));

		$fw->validate();

		\invoicing\LineLib::updateCollection($cLine, $eLine, ['accountNumber']);

	}

	/** Les opérations bancaires de ces clés, dans la forme où la fenêtre des comptes les enregistre (BankLib::getUnproposed()). */
	private static function getCashflows(array $targets, array $cashflowIds): \Collection {

		$cCashflow = new \Collection();

		foreach($cashflowIds as $cashflowId) {

			if(array_key_exists('cashflow-'.$cashflowId, $targets)) {

				$eCashflow = $targets['cashflow-'.$cashflowId][0];
				$eCashflow['eSuggestion'] = new Suggestion();
				$eCashflow['isAccountChoosable'] = TRUE;
				// Le taux de TVA suit le compte choisi
				$eCashflow['importVat'] = NULL;

				$cCashflow[$cashflowId] = $eCashflow;

			}

		}

		return $cCashflow;

	}

}
?>

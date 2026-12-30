<?php
namespace selling;

/**
 * Le régime de TVA des ventes d'un document, facture, bon de commande ou bon de livraison, quand la structure est entrée
 * dans la TVA ou en est sortie entre-temps. Une vente garde le régime du jour où elle a été enregistrée
 * (`SaleLib::fillVat()`), et ne le prouve pas toujours (`isLiable()`).
 *
 * Les ventes d'une facture se jugent ensemble : chaque question lit l'historique du réglage une fois au plus, quel que soit
 * leur nombre.
 */
class VatRegimeLib {

	/**
	 * Une des ventes est celle d'un redevable de la TVA. `$eInvoice` est la facture de ces ventes, vide pour le document
	 * d'une vente seule.
	 *
	 * - Dans l'Union ou à l'exportation, une vente n'a pas de TVA, et seul un redevable en enregistre une ainsi.
	 * - Avec de la TVA, elle est d'un redevable.
	 * - Avec `hasVat` et aucun montant de TVA, elle ne dit pas son régime : des structures en franchise en ont aussi. Celui
	 *   de sa date en décide.
	 * - Sans `hasVat`, elle a été enregistrée en franchise, et son document le dit encore.
	 */
	public static function isLiable(\Collection $cSale, Invoice $eInvoice = new Invoice(), ?\Collection $cSaleOrigin = NULL): bool {

		if($cSale->contains(fn(Sale $eSale) => (
			$eSale['vatApplication'] !== Sale::NORMAL or
			($eSale['hasVat'] and $eSale['vat'] !== 0.0)
		))) {
			return TRUE;
		}

		return self::isLiableByDate($cSale->find(fn(Sale $eSale) => $eSale['hasVat']), $eInvoice, $cSaleOrigin);

	}

	/**
	 * La structure était redevable à la date d'une des ventes : celle de sa livraison, ou celle de la facture quand elle est
	 * antérieure, comme pour un acompte. Un avoir a le régime de ce qu'il corrige, et donc sa date.
	 *
	 * L'historique ne dit rien d'une date antérieure à son premier choix. La vente garde alors le régime de son
	 * enregistrement, et le réglage du jour, ou `$hasVatDefault`, départage celles qui ont `hasVat` sans aucune TVA.
	 */
	public static function isLiableByDate(\Collection $cSale, Invoice $eInvoice, ?\Collection $cSaleOrigin = NULL, ?bool $hasVatDefault = NULL): bool {

		if($cSale->empty()) {
			return FALSE;
		}

		$eStructure = $cSale->first()['structure'];
		$dateInvoice = self::getInvoiceDate($eInvoice);
		$cSaleOrigin ??= self::getOrigins($cSale);
		$cConfigurationHistory = \structure\ConfigurationHistoryLib::getByField($eStructure, 'hasVat');

		foreach($cSale as $eSale) {

			$dates = [$eSale['deliveredAt'], $dateInvoice];

			// Une copie par « Dupliquer » a aussi `duplicateOf`, et un montant positif : elle ne corrige rien. La vente d'origine
			// d'un avoir a pu être supprimée depuis
			if(
				$eSale->isCreditNote() and
				$eSale['duplicateOf']->notEmpty() and
				$cSaleOrigin->offsetExists($eSale['duplicateOf']['id'])
			) {

				$eSaleOrigin = $cSaleOrigin[$eSale['duplicateOf']['id']];
				$eInvoiceCorrected = $eSaleOrigin['invoice'];

				if($eInvoiceCorrected->notEmpty() and $eInvoiceCorrected['mentionArticle293']) {
					continue;
				}

				$dates = [$eSaleOrigin['deliveredAt'], $eInvoiceCorrected->empty() ? $dateInvoice : $eInvoiceCorrected['date']];

			}

			$hasVatCurrent = ($eSale['hasVat'] and ($hasVatDefault ?? $eStructure->hasVat()));

			if(\structure\ConfigurationLib::getValueByDate($eStructure, 'hasVat', $hasVatCurrent, min(array_filter($dates)), $cConfigurationHistory)) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/** Les ventes que corrigent les avoirs, par identifiant, avec leur facture. Un proforma n'en est pas une. */
	public static function getOrigins(\Collection $cSale): \Collection {

		$saleIds = array_filter($cSale->find(fn(Sale $eSale) => $eSale->isCreditNote())->getColumnCollection('duplicateOf')->getIds());

		if($saleIds === []) {
			return new \Collection();
		}

		$cSaleOrigin = Sale::model()
			->select(['id', 'deliveredAt', 'invoice' => ['date', 'status', 'mentionArticle293']])
			->whereId('IN', $saleIds)
			->getCollection(index: 'id');

		foreach($cSaleOrigin as $eSaleOrigin) {
			if($eSaleOrigin['invoice']->notEmpty() and $eSaleOrigin['invoice']['status'] === Invoice::DRAFT) {
				$eSaleOrigin['invoice'] = new Invoice();
			}
		}

		return $cSaleOrigin;

	}

	/** La date de la facture, celle de l'acompte pour l'avoir d'un acompte, NULL pour le document d'une vente seule. */
	private static function getInvoiceDate(Invoice $eInvoice): ?string {

		if($eInvoice->empty()) {
			return NULL;
		}

		$eInvoice->expects(['date', 'creditNoteOf']);

		if($eInvoice['creditNoteOf']->empty()) {
			return $eInvoice['date'];
		}

		return Invoice::model()
			->whereId($eInvoice['creditNoteOf'])
			->getValue('date');

	}

}
?>

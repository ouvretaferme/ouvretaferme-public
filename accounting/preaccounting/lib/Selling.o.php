<?php
namespace preaccounting;

class SellingObserverLib {

	public static function invoiceCanceled(\selling\Invoice $eInvoice): void {
		self::deleteSuggestions($eInvoice);
	}

	public static function invoiceDeleted(\selling\Invoice $eInvoice): void {
		self::deleteSuggestions($eInvoice);
	}

	private static function deleteSuggestions(\selling\Invoice $eInvoice): void {

		if($eInvoice['structure']->conf(\structure\Feature::class)['hasAccounting']) {
			\structure\StructureLib::connectDatabase($eInvoice['structure'], FALSE);
			SuggestionLib::deleteBy(new \bank\Cashflow(), $eInvoice);
		}

	}

}
?>

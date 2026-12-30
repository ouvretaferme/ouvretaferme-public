<?php
namespace payment;

class SellingObserverLib {

	public static function creditNoteCreated(\selling\Sale $eSale): void {
		DateEnrollmentSaleLib::nameCreditNote($eSale);
	}

}
?>

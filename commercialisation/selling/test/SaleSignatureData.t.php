<?php
namespace selling;

/**
 * Les règlements d'une vente sont signés dans l'ordre des octets de leur mode de règlement. `SaleLib::controlSignatures()`
 * recalcule la signature : dans un autre ordre, une vente déjà signée passerait pour altérée.
 *
 * Lancement : dev/test package=selling file=SaleSignatureData
 */
class SaleSignatureDataTest extends \Test {

	/**
	 * Le dictionnaire mettrait « Carte bancaire » devant « CB », et un tri par montant changerait l'ordre dans les deux sens.
	 */
	public function testPaymentsKeepTheByteOrder(): void {

		$eSale = new Sale([
			'id' => 1,
			'profile' => Sale::SALE,
			'preparationStatus' => Sale::DELIVERED,
			'priceIncludingVat' => 45.0,
			'securedAt' => '2026-12-22 18:00:00',
			'paidAt' => '2026-12-22',
			'paymentStatus' => Sale::PAID,
			'marketDevice' => new MarketDevice(),
		]);

		$cPayment = new \Collection([
			new \payment\Payment(['methodName' => 'Chèque', 'amountIncludingVat' => 15.0, 'status' => \payment\Payment::PAID]),
			new \payment\Payment(['methodName' => 'Carte bancaire', 'amountIncludingVat' => 12.0, 'status' => \payment\Payment::PAID]),
			new \payment\Payment(['methodName' => 'CB', 'amountIncludingVat' => 18.0, 'status' => \payment\Payment::PAID]),
		]);

		$this->assertEquals(
			[
				['amountIncludingVat' => 18.0, 'methodName' => 'CB', 'status' => \payment\Payment::PAID],
				['amountIncludingVat' => 12.0, 'methodName' => 'Carte bancaire', 'status' => \payment\Payment::PAID],
				['amountIncludingVat' => 15.0, 'methodName' => 'Chèque', 'status' => \payment\Payment::PAID],
			],
			SaleLib::getSignatureData($eSale, new \Collection(), $cPayment)['paymentMethods'],
			'l\'ordre des règlements signés a changé'
		);

	}

}
?>

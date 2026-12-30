<?php
namespace selling;

/**
 * Les règlements d'une vente font son compte au centime près : l'écran de marché propose de compléter le moyen de paiement
 * sur la même règle que la clôture (`Sale::hasPaymentConsistency()`), et une somme de flottants ne le fait plus apparaître
 * sur une vente déjà réglée.
 */
class SalePaymentConsistencyTest extends \Test {

	private function sale(float $price, array $amounts): Sale {

		$cPayment = new \Collection();

		foreach($amounts as $key => $amount) {
			$cPayment[$key] = new \payment\Payment(['amountIncludingVat' => $amount]);
		}

		return new Sale([
			'priceIncludingVat' => $price,
			'cPayment' => $cPayment
		]);

	}

	public function testFloatSumMatchesTheCent(): void {

		// 0,1 + 0,2 vaut 0,30000000000000004 en flottant
		$this->assertTrue($this->sale(0.3, [0.1, 0.2])->hasPaymentConsistency());
		$this->assertTrue($this->sale(12.7, [4.1, 4.3, 4.3])->hasPaymentConsistency());

	}

	public function testMissingCentIsInconsistent(): void {

		$this->assertFalse($this->sale(10.0, [4.99, 5.0])->hasPaymentConsistency());
		$this->assertFalse($this->sale(10.0, [5.0, 5.01])->hasPaymentConsistency());

	}

	public function testMarketLibKeepsTheSameRule(): void {

		$eSale = $this->sale(0.3, [0.1, 0.2]);

		$this->assertEquals($eSale->hasPaymentConsistency(), MarketLib::hasPaymentConsistency($eSale));
		$this->assertEquals(0.3, $eSale->getPaymentTotal());

	}

}

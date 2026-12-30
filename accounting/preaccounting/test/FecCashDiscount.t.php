<?php
namespace preaccounting;

/**
 * Une remise sur son propre compte (709), sur une vente réglée au cahier de caisse : elle s'écrit au débit, les articles au crédit, et la
 * pièce est équilibrée. Montants posés à la main : 211 € à 5,5 % font 200 € et 11 €, la remise de 21,10 € 20 € et 1,10 €, 120 € à 20 %
 * 100 € et 20 €, et la remise de 12 € à 20 % 10 € et 2 €. Une structure non assujettie enregistre les mêmes prix sans taxe.
 *
 * Au livre des recettes, qui tient ce qui est reçu (CGI, art. 64 bis), le 70 est ce qui est reçu moins la taxe, remise déduite, et rien
 * n'est au 709.
 *
 * Lancement : dev/test package=preaccounting file=FecCashDiscount
 */
class FecCashDiscountTest extends DepositInvoicingFixtureTest {

	private const CLASSES = ['44571' => '44571', '70' => '70', '709' => '709', '5' => '5'];
	private const DISCOUNT = '709';

	private bool $hasSaleVat;

	/** Les articles, le règlement, puis la taxe, le 70 et la remise d'une structure assujettie, et ceux d'une structure non assujettie. */
	private static function getSales(): array {

		$none = new \product\Product();

		return [
			'sans remise' => [[[211.00, 5.5]], 211.00, [11.00, 200.00, 0.00], [0.00, 211.00, 0.00]],
			'remise au même taux' => [[[211.00, 5.5], [-21.10, 5.5, $none, self::DISCOUNT]], 189.90, [9.90, 180.00, -20.00], [0.00, 189.90, -21.10]],
			'remise, deux taux' => [[[120.00, 20.0], [211.00, 5.5], [-21.10, 5.5, $none, self::DISCOUNT]], 309.90, [29.90, 280.00, -20.00], [0.00, 309.90, -21.10]],
			'remise seule à son taux' => [[[211.00, 5.5], [-12.00, 20.0, $none, self::DISCOUNT]], 199.00, [9.00, 190.00, -10.00], [0.00, 199.00, -12.00]],
		];

	}

	/** La vente, puis son remboursement, qui défait tout. */
	public function testSale(): void {

		$this->eachSale(function(array $items, float $amount): \Closure {

			$eSale = $this->createSaleWithItems($items, ['hasVat' => $this->hasSaleVat], withPayment: FALSE);
			$this->register(\cash\Cash::SELL_SALE, $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount, $this->getMethod()));

			return fn() => $this->register(\cash\Cash::SELL_SALE, $this->createPayment(\selling\SaleLib::getById($eSale['id']), -$amount, $this->getMethod()));

		});

	}

	public function testInvoice(): void {

		$this->eachSale(function(array $items, float $amount): void {

			$eSale = $this->createSaleWithItems($items, ['hasVat' => $this->hasSaleVat], withPayment: FALSE);
			$eInvoice = $this->setInvoiceGenerated($this->createInvoice($eSale));

			$this->register(\cash\Cash::SELL_INVOICE, $this->createPayment(\selling\InvoiceLib::getById($eInvoice['id']), $amount, $this->getMethod()));
			$this->import('2026-06-01');

		});

	}

	/** Une vente d'un marché, réglée en espèces : c'est la ligne du marché qui s'importe. Sa première vente est payée par virement. */
	public function testMarket(): void {

		$this->eachSale(function(array $items, float $amount): void {

			$eSaleMarket = $this->createMarketOpen([[50.00, $this->getMethodTransfer()]], \Clock::date());
			$eSale = \selling\MarketLib::createFromMarket(\selling\SaleLib::getById($eSaleMarket['id']));

			$this->setMarketItemsAccount(\selling\SaleLib::getById($eSaleMarket['id']));
			$eItemMarket = \selling\ItemLib::getBySale($eSaleMarket)->first();

			foreach($items as $item) {
				$eItem = $this->createItem(\selling\SaleLib::getById($eSale['id']), $item[0], $eItemMarket, $item[1])->first();
				\selling\Item::model()->update($eItem, ['accountNumber' => $item[3] ?? self::ACCOUNT_SALE]);
			}

			\payment\PaymentMarketLib::fillMethod(\selling\SaleLib::getById($eSale['id']), $this->getMethod());
			\selling\MarketLib::doPaidMarketSale(\selling\SaleLib::getById($eSale['id']));
			\selling\MarketLib::close(\selling\SaleLib::getById($eSaleMarket['id']));

			$this->register(\cash\Cash::SELL_SALE, $this->getMarketPaymentGroup($eSaleMarket));

		});

	}

	/** @param \Closure $create le décor de la vente, qui rend le geste de son remboursement quand il le joue */
	private function eachSale(\Closure $create): void {

		$this->eachKeeping(function(string $label, bool $hasVat, string $accountingMode) use($create) {

			$this->hasSaleVat = $hasVat;

			$isAccounting = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);

			foreach(self::getSales() as $labelSale => [$items, $amount, $expectedVat, $expectedWithoutVat]) {

				[$vat, $amountExcludingVat, $discount] = $hasVat ? $expectedVat : $expectedWithoutVat;

				$this->restart();
				$this->setClock('2026-06-10 12:00:00');

				$refund = $create($items, $amount);
				$this->importCash();

				$this->assertEquals([
					'44571' => $vat,
					'70' => $amountExcludingVat,
					'709' => $isAccounting ? $discount : 0.00,
					'5' => $isAccounting ? -$amount : 0.00,
				], $this->getBalances(self::CLASSES), $label.', '.$labelSale);

				if($refund !== NULL) {
					$refund();
					$this->importCash();
					$this->assertEquals(array_fill_keys(array_keys(self::CLASSES), 0.00), $this->getBalances(self::CLASSES), $label.', '.$labelSale.', remboursée');
				}

			}

		});

	}

}
?>

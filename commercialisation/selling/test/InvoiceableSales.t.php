<?php
namespace selling;

require_once __DIR__.'/StallFixture.t.php';

/**
 * Les ventes à facturer d'un client tiennent toutes dans la ligne qui les regroupe, quel que soit leur nombre : c'est
 * cette liste que l'écran des factures du mois renvoie pour créer la facture. Une vente que la facture refuserait n'y
 * entre pas : elle ferait refuser les autres ventes du client.
 *
 * php framework/lime.php -e dev dev/test package=selling file=InvoiceableSales
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 */
class InvoiceableSalesTest extends StallFixtureTest {

	// 1 024 octets, la borne de GROUP_CONCAT, en tiennent moins de 150
	const SALES = 160;

	public function testEverySaleOfTheMonthIsListed(): void {

		$sales = $this->createSales();

		$cSale = SaleLib::getForMonthlyInvoice($this->eStructure, '2026-12', NULL);

		$this->assertListed($sales, $cSale);

	}

	public function testEverySelectedSaleIsListed(): void {

		$sales = $this->createSales();

		$cSale = SaleLib::getForInvoiceBySales($this->eStructure, $sales);

		$this->assertListed($sales, $cSale);

	}

	public function testSaleWithoutItemIsLeftOut(): void {

		$this->setClock('2026-12-22 10:00:00');

		$eSale = $this->createSaleWithItem();
		$eSaleEmpty = $this->createSale();

		$this->assertRefusedByInvoice($eSaleEmpty);
		$this->assertOnlyListed($eSale, $eSaleEmpty);

	}

	public function testSaleWithOverpaidChoiceIsLeftOut(): void {

		$this->setClock('2026-12-22 10:00:00');

		$eSale = $this->createSaleWithItem();
		$eSaleOverpaid = $this->createSaleWithItem();

		// Sans build() : il ne prend le choix que sur une vente payée au-delà du dû, et le cas est celui d'un choix resté
		// sur une vente dont le règlement a été défait ensuite
		Sale::model()->update($eSaleOverpaid, ['overpaidAllocation' => Sale::GAP]);

		$this->assertRefusedByInvoice($eSaleOverpaid);
		$this->assertOnlyListed($eSale, $eSaleOverpaid);

	}

	/**
	 * La tuile des ventes à régler par virement annonce ce que liste l'écran qu'elle ouvre.
	 */
	public function testTransferTileCountsTheListedSales(): void {

		$this->setClock('2026-12-22 10:00:00');

		$before = SaleLib::countTransferForMonthlyInvoice($this->eStructure, '2026-12');

		$eSale = $this->createSaleWithItem();
		$this->addNotPaid($eSale, \payment\MethodLib::TRANSFER);

		$this->addNotPaid($this->createSale(), \payment\MethodLib::TRANSFER);
		$this->addNotPaid($this->createSaleWithItem(), \payment\MethodLib::CHECK);

		$this->assertListed([$eSale['id']], SaleLib::getForMonthlyInvoice($this->eStructure, '2026-12', \payment\MethodLib::TRANSFER));
		$this->assertEquals($before + 1, SaleLib::countTransferForMonthlyInvoice($this->eStructure, '2026-12'), 'la tuile compte cette seule vente');

	}

	/**
	 * Un virement reçu puis rendu laisse la vente à payer, avec trois virements : elle reste une seule vente à facturer,
	 * pour son montant.
	 */
	public function testASaleWithSeveralTransfersIsCountedOnce(): void {

		$this->setClock('2026-12-22 10:00:00');

		$before = SaleLib::countTransferForMonthlyInvoice($this->eStructure, '2026-12');

		$eSale = $this->createSaleWithItem();
		$this->addNotPaid($eSale, \payment\MethodLib::TRANSFER);

		foreach([5.0, -5.0] as $amount) {
			$this->addTransferPaid($eSale, $amount);
		}

		$this->assertEquals(Sale::NOT_PAID, SaleLib::getById($eSale['id'])['paymentStatus'], 'la vente du décor reste à payer');

		$cSale = SaleLib::getForMonthlyInvoice($this->eStructure, '2026-12', \payment\MethodLib::TRANSFER);

		$this->assertListed([$eSale['id']], $cSale);
		$this->assertEquals([$eSale['priceIncludingVat']], $cSale->find(fn(Sale $e) => $e['customer']->is($this->getCustomer()))->getColumn('priceIncludingVat'), 'le montant de la vente, une fois');
		$this->assertEquals($before + 1, SaleLib::countTransferForMonthlyInvoice($this->eStructure, '2026-12'), 'la tuile la compte une fois');

	}

	private function assertOnlyListed(Sale $eSale, Sale $eSaleOut): void {

		$this->assertListed([$eSale['id']], SaleLib::getForMonthlyInvoice($this->eStructure, '2026-12', NULL));
		$this->assertListed([$eSale['id']], SaleLib::getForInvoiceBySales($this->eStructure, [$eSale['id'], $eSaleOut['id']]));

	}

	private function assertRefusedByInvoice(Sale $eSale): void {

		$this->assertTrue(SaleLib::getAcceptedForInvoice($this->getCustomer(), [$eSale['id']])->empty(), 'la facture refuse cette vente');

	}

	private function assertListed(array $sales, \Collection $cSale): void {

		$lines = [];

		foreach($cSale as $eSale) {
			if($eSale['customer']->is($this->getCustomer())) {
				$lines[] = ['number' => (int)$eSale['number'], 'list' => $eSale['list']];
			}
		}

		$this->assertEquals([['number' => count($sales), 'list' => implode(',', $sales)]], $lines, 'une seule ligne pour le client, avec toutes ses ventes à facturer');

	}

	private function createSaleWithItem(): Sale {

		$eSale = $this->createSale();

		$this->createItem($eSale);

		return SaleLib::getById($eSale['id']);

	}

	private function addNotPaid(Sale $eSale, string $method): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, $method);

		$this->assertDecorPresent($eMethod->notEmpty(), 'moyen de paiement '.$method);

		\payment\PaymentTransactionLib::createForTransaction($eSale, new \payment\Payment([
			'method' => $eMethod,
			'status' => \payment\Payment::NOT_PAID,
			'amountIncludingVat' => NULL,
			'paidAt' => NULL,
		]));

	}

	private function addTransferPaid(Sale $eSale, float $amount): void {

		\payment\PaymentTransactionLib::createForTransaction($eSale, new \payment\Payment([
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]));

	}

	private function createSales(): array {

		$this->setClock('2026-12-22 10:00:00');

		$sales = [];

		for($position = 0; $position < self::SALES; $position++) {
			$sales[] = $this->createSaleWithItem()['id'];
		}

		$this->assertTrue(strlen(implode(',', $sales)) > 1024, 'la liste dépasse la borne de GROUP_CONCAT');

		return $sales;

	}

}

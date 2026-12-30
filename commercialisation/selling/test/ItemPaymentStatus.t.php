<?php
namespace selling;

require_once __DIR__.'/../../catalog/test/CatalogFixture.t.php';

/**
 * Le règlement d'une vente se relit quand ses articles changent, sur la même règle que lorsqu'un règlement change
 * (`\payment\PaymentTransactionLib::getStatusForAmount()`).
 *
 * Le calcul fait après un article ne regardait que les montants réglés positifs. Une vente offerte, réglée pour 0 €, puis
 * complétée d'un article restait « Payé » sans que rien n'ait été reçu, et un avoir remboursé dont une ligne change
 * restait « Payé » pour un montant qui n'était plus le sien.
 *
 * Régimes : le statut de règlement ne lit ni le mode de tenue, ni l'assujettissement, un seul décor suffit.
 *
 * Lancement : dev/test package=selling file=ItemPaymentStatus
 */
class ItemPaymentStatusTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache($this->eStructure);

	}

	/** Une vente d'un article au prix donné, réglée de ce prix en espèces. */
	private function createPaid(float $price): Sale {

		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: $price);

		\payment\PaymentTransactionLib::createForTransaction(SaleLib::getById($eSale['id']), new \payment\Payment([
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $price,
			'paidAt' => \Clock::date(),
		]));

		$this->assertEquals([$price, Sale::PAID, $price, \Clock::date()], $this->getPayment($eSale), 'le décor règle la vente');

		return $eSale;

	}

	/** `[total, statut, montant réglé, date de règlement]`, relus en base. */
	private function getPayment(Sale $eSale): array {

		$eSaleRead = Sale::model()
			->select(['priceIncludingVat', 'paymentStatus', 'paymentAmount', 'paidAt'])
			->whereId($eSale)
			->get();

		return [$eSaleRead['priceIncludingVat'], $eSaleRead['paymentStatus'], $eSaleRead['paymentAmount'], $eSaleRead['paidAt']];

	}

	private function add(Sale $eSale, float $price): Item {
		return $this->createItem(SaleLib::getById($eSale['id']), unitPrice: $price)->first();
	}

	private function remove(Item $eItem): void {
		ItemLib::delete(ItemLib::getById($eItem['id']));
	}

	public function testFreeSaleCompletedIsNotPaid(): void {

		$eSale = $this->createPaid(0.0);
		$eItem = $this->add($eSale, 12.0);

		$this->assertEquals([12.0, Sale::NOT_PAID, NULL, NULL], $this->getPayment($eSale));

		$this->remove($eItem);

		$this->assertEquals([0.0, Sale::PAID, 0.0, \Clock::date()], $this->getPayment($eSale), 'l\'article retiré, la vente est de nouveau réglée');

	}

	public function testRefundedCreditNoteFollowsItsItems(): void {

		$eSale = $this->createPaid(-40.0);
		$eItem = $this->add($eSale, -10.0);

		$this->assertEquals([-50.0, Sale::PARTIAL_PAID, -40.0, \Clock::date()], $this->getPayment($eSale), 'il reste 10 € à rembourser');

		$this->remove($eItem);

		$this->assertEquals([-40.0, Sale::PAID, -40.0, \Clock::date()], $this->getPayment($eSale));

		$this->add($eSale, 15.0);

		$this->assertEquals([-25.0, Sale::OVERPAID, -40.0, \Clock::date()], $this->getPayment($eSale), '15 € ont été remboursés en trop');

	}

	public function testPaidSaleFollowsItsItems(): void {

		$eSale = $this->createPaid(12.0);
		$eItem = $this->add($eSale, 3.0);

		$this->assertEquals([15.0, Sale::PARTIAL_PAID, 12.0, \Clock::date()], $this->getPayment($eSale));

		$this->remove($eItem);
		$this->add($eSale, -2.0);

		$this->assertEquals([10.0, Sale::OVERPAID, 12.0, \Clock::date()], $this->getPayment($eSale));

	}

	/** Une vente jamais réglée n'a pas de statut à déduire de ses articles. */
	public function testUnpaidSaleKeepsItsStatus(): void {

		$eSale = $this->createSale();
		$eItem = $this->add($eSale, 12.0);

		$before = $this->getPayment($eSale);

		$this->assertEquals([12.0, NULL, NULL], [$before[0], $before[2], $before[3]]);

		$this->remove($eItem);

		$this->assertEquals([$before[1], NULL, NULL], array_slice($this->getPayment($eSale), 1));

	}

}
?>

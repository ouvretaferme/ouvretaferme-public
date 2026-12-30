<?php
namespace selling;

/**
 * Un règlement enregistré entre la lecture d'une vente et la modification de ses articles reste compté : le recalcul de
 * la vente relit son montant réglé.
 *
 * L'autre personne se joue dans le même processus : la vente est lue, le règlement s'enregistre, puis le geste part avec
 * la vente lue avant. L'attente du verrou par une seconde connexion n'est pas jouée.
 *
 * Lancement : dev/test package=selling file=PaidAmountKept
 */
class PaidAmountKeptTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/** Une vente de 10 € et 4 €. */
	private function createSaleOfTwoItems(): Sale {

		$eSale = $this->createSale(properties: ['taxes' => Sale::INCLUDING, 'preparationStatus' => Sale::CONFIRMED]);

		$this->createItem($eSale, $this->getProduct(), number: 1.0, unitPrice: 10.0);
		$this->createItem($eSale, $this->getProduct(), number: 1.0, unitPrice: 4.0);

		return $eSale;

	}

	private function getItem(Sale $eSale, float $price): Item {

		$eItem = Item::model()
			->select('id')
			->whereSale($eSale)
			->wherePrice($price)
			->get();

		$this->assertTrue($eItem->notEmpty(), 'l\'article à '.$price.' € existe');

		return ItemLib::getById($eItem['id']);

	}

	private function addPayment(Sale $eSale, float $amount): void {

		\payment\PaymentTransactionLib::addCollection(SaleLib::getById($eSale['id']), new \Collection([
			new \payment\Payment([
				'method' => \payment\MethodLib::getByFqn($eSale['structure'], \payment\MethodLib::CASH),
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date()
			])
		]));

	}

	/** Le total, le montant réglé et le statut de règlement relus en base. */
	private function getState(Sale $eSale): array {

		$eSaleRead = Sale::model()
			->select(['priceIncludingVat', 'paymentAmount', 'paymentStatus', 'paidAt'])
			->whereId($eSale)
			->get();

		$this->assertEquals($eSaleRead['paymentAmount'] === NULL, $eSaleRead['paidAt'] === NULL, 'la date de règlement va avec le montant');

		return [$eSaleRead['priceIncludingVat'], $eSaleRead['paymentAmount'], $eSaleRead['paymentStatus']];

	}

	private function updateNumber(Item $eItem, string $number): void {

		$fw = new \FailWatch();

		$properties = new \PropertyList('update');
		$eItem->build(['number'], ['number' => $number], $properties);

		ItemLib::updateUnderLock($eItem, $properties->getBuilt());

		$this->assertTrue($fw->ok(), 'la quantité est acceptée : '.json_encode($fw->get()));

	}

	public function testPaymentAddedMeanwhileIsKeptOnUpdate(): void {

		$eSale = $this->createSaleOfTwoItems();
		$this->addPayment($eSale, 5.0);

		$eItem = $this->getItem($eSale, 10.0);
		$this->assertEquals(5.0, $eItem['sale']['paymentAmount'], 'la vente est lue avec 5 € réglés');

		$this->addPayment($eSale, 7.0);
		$this->assertEquals([14.0, 12.0, Sale::PARTIAL_PAID], $this->getState($eSale), 'le second règlement est compté');

		$this->updateNumber($eItem, '2');

		$this->assertEquals([24.0, 12.0, Sale::PARTIAL_PAID], $this->getState($eSale), 'les deux règlements restent comptés');

	}

	/** La vente lue sans règlement ne portait aucun montant réglé : son statut n'était pas recalculé. */
	public function testFirstPaymentMeanwhileFollowsTheNewTotal(): void {

		$eSale = $this->createSaleOfTwoItems();

		$eItem = $this->getItem($eSale, 10.0);
		$this->assertEquals(NULL, $eItem['sale']['paymentAmount'], 'la vente est lue sans règlement');

		$this->addPayment($eSale, 14.0);
		$this->assertEquals([14.0, 14.0, Sale::PAID], $this->getState($eSale), 'la vente est payée');

		$this->updateNumber($eItem, '2');

		$this->assertEquals([24.0, 14.0, Sale::PARTIAL_PAID], $this->getState($eSale), 'la vente n\'est plus payée qu\'en partie');

	}

	public function testPaymentAddedMeanwhileIsKeptOnDelete(): void {

		$eSale = $this->createSaleOfTwoItems();
		$this->addPayment($eSale, 5.0);

		$eItem = $this->getItem($eSale, 4.0);
		$this->addPayment($eSale, 5.0);

		$fw = new \FailWatch();
		ItemLib::deleteUnderLock($eItem);
		$this->assertTrue($fw->ok(), 'la suppression est acceptée : '.json_encode($fw->get()));

		$this->assertEquals([10.0, 10.0, Sale::PAID], $this->getState($eSale), 'la vente réduite est payée par les deux règlements');

	}

	/** Un geste écrit par la vente elle-même, hors du verrou des articles. */
	public function testPaymentAddedMeanwhileIsKeptOnDiscount(): void {

		$eSale = $this->createSaleOfTwoItems();
		$this->addPayment($eSale, 5.0);

		$eSaleRead = SaleLib::getById($eSale['id']);
		$this->addPayment($eSale, 2.0);

		$eSaleRead['oldDiscountPercent'] = $eSaleRead['discountPercent'];
		$eSaleRead['discountPercent'] = 50.0;
		SaleLib::update($eSaleRead, ['discountPercent']);

		$this->assertEquals([7.0, 7.0, Sale::PAID], $this->getState($eSale), 'la remise laisse les deux règlements');

	}

}
?>

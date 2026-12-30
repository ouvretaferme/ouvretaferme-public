<?php
namespace selling;

/**
 * Les paliers de prix d'un produit, ou de la grille d'un client, valent pour l'unité de la fiche. Une ligne enregistrée dans une
 * autre unité n'en reçoit aucun : 6 bottes ne prennent pas le prix prévu dès 5 kg quand le produit est passé au kilo depuis.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=PriceStepsUnit
 */
class PriceStepsUnitTest extends \catalog\CatalogFixtureTest {

	const STEPS = [['from' => 5.0, 'price' => 1.0]];

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function testProductSteps(): void {

		$eItem = $this->createLine();

		$this->assertEquals(self::STEPS, $this->getSteps($eItem), 'la ligne dans l\'unité de la fiche reçoit ses paliers');

		$this->changeUnit();

		$this->assertEquals([], $this->getSteps($eItem), 'la ligne gardée dans une autre unité n\'en reçoit aucun');

	}

	public function testGridSteps(): void {

		$eItem = $this->createLine();
		$eGrid = new Grid(['id' => 1, 'priceSteps' => self::STEPS]);

		$this->assertEquals(self::STEPS, $this->getSteps($eItem, $eGrid), 'la grille du client donne ses paliers');

		$this->changeUnit();

		$this->assertEquals([], $this->getSteps($eItem, $eGrid), 'ils valent aussi pour l\'unité de la fiche');

	}

	/** Une ligne sans unité ne contredit pas la fiche. */
	public function testLineWithoutUnit(): void {

		$eItem = $this->createLine();

		Item::model()->update($eItem, ['unit' => NULL]);

		$this->assertEquals(self::STEPS, $this->getSteps($eItem), 'la ligne sans unité reçoit les paliers de la fiche');

	}

	/** Le panneau « Modifier un article » porte les paliers que lit le calcul du prix. */
	public function testPanel(): void {

		$eItem = $this->createLine();

		$this->assertTrue(str_contains($this->renderPanel($eItem), 'data-price-steps='), 'témoin : le panneau porte les paliers');

		$this->changeUnit();

		$this->assertFalse(str_contains($this->renderPanel($eItem), 'data-price-steps='), 'il ne les porte plus pour une autre unité');

	}

	private function createLine(): Item {

		// Sans build() : le test pose la fiche, dont il éprouve la lecture, pas sa saisie
		\product\Product::model()->update($this->getProduct(), ['proPriceSteps' => self::STEPS]);

		return $this->createItem($this->createSale($this->getCustomerPro()), $this->getProduct(), number: 2.0, unitPrice: 3.0)->first();

	}

	private function changeUnit(): void {
		\product\Product::model()->update($this->getProduct(), ['unit' => $this->getUnitGram500()]);
	}

	private function read(Item $eItem, Grid $eGrid): Item {

		$eItem = ItemLib::getById($eItem['id'], Item::getSelection());

		GridLib::applyPriceStepsToItem($eItem, $eGrid, Customer::PRO);

		return $eItem;

	}

	private function getSteps(Item $eItem, Grid $eGrid = new Grid()): array {
		return $this->read($eItem, $eGrid)['priceSteps'];
	}

	private function renderPanel(Item $eItem): string {
		return new ItemUi()->update($this->read($eItem, new Grid()))->body;
	}

}
?>

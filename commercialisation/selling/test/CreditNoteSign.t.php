<?php
namespace selling;

/**
 * Un avoir rend la quantité vendue au prix unitaire de la vente, quel que soit le verrou de la ligne (décidé le
 * 2026-11-19) : la quantité passe en négatif, le prix unitaire garde son signe, et la ligne reçoit la remise de la
 * vente d'origine (`Item::isInDiscountBase()`), que l'avoir rembourse alors exactement.
 *
 * `locked` dit laquelle des trois valeurs se recalcule à partir des deux autres. Avant le correctif,
 * `SaleLib::creditNote()` ne passait la quantité en négatif que sous `Item::PRICE`, et changeait le signe du montant
 * sinon : sous `Item::UNIT_PRICE`, le prix unitaire recalculé sortait négatif, et l'avoir perdait la remise.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=CreditNoteSign
 */
class CreditNoteSignTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/**
	 * L'avoir d'une vente de deux paniers à 15 €, remisée selon `$discount`, saisi sous le verrou `$locked`, à la quantité
	 * `$number` et au montant `$price`. `$refused` est le refus attendu, nom et case, parmi ceux que le panneau montre.
	 */
	private function createCreditNote(string $locked, int $number = 2, float $price = 30.0, array $refused = [], array $discount = ['discountPercent' => 10], ?float $shipping = NULL): array {

		$eSale = $this->createSale(properties: $discount);
		$this->createItem($eSale, number: 2.0, unitPrice: 15.0);

		$eSale = SaleLib::getById($eSale['id']);

		if($shipping !== NULL) {
			$eSale['shipping'] = $shipping;
			SaleLib::update($eSale, ['shipping']);
			$eSale = SaleLib::getById($eSale['id']);
		}

		// Le panneau d'avoir poste la ligne telle qu'elle a été vendue, ses trois valeurs comprises, et son verrou
		$properties = [
			'product' => '',
			'nature' => Item::GOOD,
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => 'Panier du décor',
			'packaging' => '',
			'locked' => $locked,
			'unit' => '',
			'unitPrice' => 15.0,
			'unitPriceDiscount' => '',
			'number' => $number,
			'price' => $price,
			'vatRate' => \product\ProductSetting::getVatRate($this->eStructure, $this->getVat()),
		];

		$input = [
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::DELIVERED,
		];

		foreach($properties as $property => $value) {
			$input[$property][0] = $value;
		}

		$fw = new \FailWatch();
		$eSaleCreditNote = SaleLib::buildCreditNote($eSale, $input);

		if($refused !== []) {
			$this->assertTrue(in_array($refused, array_map(fn(array $fail) => [$fail[1], $fail[3]], $fw->get()), TRUE), $locked.' : '.$refused[0].' sous '.$refused[1].' : '.json_encode($fw->get()));
			return [$eSale, new Sale(), new \Collection()];
		}

		if($this->assertTrue($fw->ok(), $locked.' : l\'avoir se construit : '.json_encode($fw->get())) === FALSE) {
			return [$eSale, new Sale(), new \Collection()];
		}

		SaleLib::creditNote($eSaleCreditNote);

		// Refusé, il n'a pas d'identifiant
		if($eSaleCreditNote->offsetExists('id') === FALSE) {
			return [$eSale, new Sale(), new \Collection()];
		}

		$cItem = Item::model()
			->select(['number', 'unitPrice', 'price', 'discountable'])
			->whereSale($eSaleCreditNote)
			->getCollection();

		return [$eSale, SaleLib::getById($eSaleCreditNote['id']), $cItem];

	}

	public function testEveryLockGivesANegativeNumberAndKeepsTheDiscount(): void {

		foreach([Item::PRICE, Item::NUMBER, Item::UNIT_PRICE] as $locked) {

			[$eSale, $eSaleCreditNote, $cItem] = $this->createCreditNote($locked);

			if($eSaleCreditNote->empty()) {
				continue;
			}

			$this->assertEquals(27.0, $eSale['priceIncludingVat'], $locked.' : la vente coûte 30 € remisés de 10 %');

			$eItem = $cItem->first();

			$this->assertEquals([-2.0, 15.0, -30.0], [$eItem['number'], $eItem['unitPrice'], $eItem['price']], $locked.' : l\'avoir rend la quantité vendue au prix unitaire de la vente');
			$this->assertEquals(-27.0, $eSaleCreditNote['priceIncludingVat'], $locked.' : l\'avoir rembourse ce que la vente a coûté');

		}

	}

	/**
	 * Une vente remisée en euros se rend au montant payé, sans que le producteur corrige ses lignes : l'avoir reprend
	 * la remise au prorata de ce qu'il rend, comme celui de la caisse. Chaque cas : la remise de la vente, la quantité
	 * rendue et son montant, ce que l'avoir rembourse, puis la livraison de la vente si elle en a une.
	 */
	public function testEurosDiscountIsReturnedInProportion(): void {

		$cases = [
			'toute la vente, remise de 3 €' => [['discountValue' => 3.0], 2, 30.0, -27.0],
			'toute la vente, arrondie de 2 centimes' => [['discountValue' => 0.02, 'discountRound' => 0.02], 2, 30.0, -29.98],
			'toute la vente, 10 % puis 1,50 €' => [['discountPercent' => 10, 'discountValue' => 1.5], 2, 30.0, -25.5],
			'un panier sur deux, remise de 3 €' => [['discountValue' => 3.0], 1, 15.0, -13.5],
			'toute la vente sauf sa livraison, remise de 3 €' => [['discountValue' => 3.0], 2, 30.0, -27.0, 5.0],
		];

		foreach($cases as $case => $values) {

			[$discount, $number, $price, $expected] = $values;

			$fw = new \FailWatch();

			[, $eSaleCreditNote] = $this->createCreditNote(Item::PRICE, $number, $price, discount: $discount, shipping: $values[4] ?? NULL);

			if($this->assertTrue($eSaleCreditNote->notEmpty(), $case.' : l\'avoir est créé : '.implode(', ', array_column($fw->get(), 1))) === FALSE) {
				continue;
			}

			$this->assertEquals($expected, $eSaleCreditNote['priceIncludingVat'], $case.' : l\'avoir rembourse ce qui a été payé');
			$this->assertEquals([0.0, 0.0], [$eSaleCreditNote['discountValue'], $eSaleCreditNote['discountRound']], $case.' : la remise en euros reste celle de la vente');
			$this->assertTrue($eSaleCreditNote->hasCreditNoteDiscount(), $case.' : l\'avoir affiche la remise qu\'il reprend');
			$this->assertEquals(round(-1 * $price - $expected, 2), round($eSaleCreditNote->getDiscountPercentValue(), 2), $case.' : la remise affichée tombe sur le total');

		}

	}

	/** Une vente hors taxes se rend à son total hors taxes comme à son total toutes taxes comprises. */
	public function testEurosDiscountIsReturnedWithoutTaxes(): void {

		[$eSale, $eSaleCreditNote] = $this->createCreditNote(Item::PRICE, discount: ['discountValue' => 3.0, 'taxes' => Sale::EXCLUDING]);

		if($this->assertTrue($eSaleCreditNote->notEmpty(), 'l\'avoir est créé') === FALSE) {
			return;
		}

		$this->assertEquals(-27.0, $eSaleCreditNote['priceExcludingVat']);
		$this->assertEquals(-1 * $eSale['priceIncludingVat'], $eSaleCreditNote['priceIncludingVat'], 'la TVA rendue est celle de la vente');

	}

	/** La remise en pourcentage d'un avoir reste celle du vendeur : il la baisse, et l'avoir rend davantage. */
	public function testPercentDiscountOfACreditNoteCanBeLowered(): void {

		[, $eSaleCreditNote] = $this->createCreditNote(Item::PRICE, 1, 15.0);

		$eSaleCreditNote['oldDiscountPercent'] = $eSaleCreditNote['discountPercent'];
		$eSaleCreditNote['discountPercent'] = 5;
		SaleLib::update($eSaleCreditNote, ['discountPercent']);

		$this->assertEquals(-14.25, SaleLib::getById($eSaleCreditNote['id'])['priceIncludingVat']);

	}

	/**
	 * Un avoir recalculé garde la remise qu'il a reprise, et sa copie la reprend de lui. Si la vente d'origine est supprimée,
	 * le recalcul ne la lit pas et l'avoir garde son montant.
	 */
	public function testEurosDiscountSurvivesARecalculation(): void {

		[$eSale, $eSaleCreditNote] = $this->createCreditNote(Item::PRICE, discount: ['discountValue' => 3.0]);

		SaleLib::recalculate($eSaleCreditNote);
		$this->assertEquals(-27.0, SaleLib::getById($eSaleCreditNote['id'])['priceIncludingVat']);

		$eSaleCopy = $this->createSale(properties: ['duplicateOf' => $eSaleCreditNote]);
		$this->createItem($eSaleCopy, number: -2.0, unitPrice: 15.0);
		$this->assertEquals(-27.0, SaleLib::getById($eSaleCopy['id'])['priceIncludingVat'], 'la copie de l\'avoir rend le même montant');

		Sale::model()->delete($eSale);

		$warnings = [];
		set_error_handler(function(int $errno, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			SaleLib::recalculate(SaleLib::getById($eSaleCreditNote['id']));
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, 'le recalcul ne lit pas la vente supprimée');
		$this->assertEquals(-27.0, SaleLib::getById($eSaleCreditNote['id'])['priceIncludingVat'], 'sans sa vente, l\'avoir garde ce qu\'il a remboursé');

	}

	/**
	 * La copie d'une vente remisée en euros porte le lien d'un avoir sans en être un : un article repris parmi ceux qu'elle
	 * vend ne lui retire pas sa remise.
	 */
	public function testCopyOfADiscountedSaleKeepsItsOwnDiscount(): void {

		$eSale = $this->createSale(properties: ['discountValue' => 3.0]);
		$this->createItem($eSale, number: 2.0, unitPrice: 15.0);

		$eSaleCopy = $this->createSale(properties: ['duplicateOf' => $eSale, 'discountValue' => 3.0]);
		$this->createItem($eSaleCopy, number: 2.0, unitPrice: 15.0);
		$this->createItem($eSaleCopy, number: -1.0, unitPrice: 5.0);

		$eSaleCopy = SaleLib::getById($eSaleCopy['id']);

		$this->assertEquals([3.0, 22.0], [$eSaleCopy['discountValue'], $eSaleCopy['priceIncludingVat']]);

	}

	/** creditNote() passe la quantité et le montant en négatif : l'un ou l'autre saisi négatif ferait de la ligne d'avoir une vente. */
	public function testNegativeNumberOrPriceIsRefused(): void {

		foreach([Item::PRICE, Item::NUMBER, Item::UNIT_PRICE] as $locked) {
			$this->createCreditNote($locked, number: -2, price: 30.0, refused: ['Item::number.negative', 'number[0]']);
			$this->createCreditNote($locked, number: 2, price: -30.0, refused: ['Item::price.negative', 'price[0]']);
		}

	}

}
?>

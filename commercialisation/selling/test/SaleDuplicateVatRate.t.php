<?php
namespace selling;

/**
 * La duplication d'une vente propose, pour une ligne tirée d'un produit, le taux que porte le produit au moment de la
 * duplication, et non celui de la vente copiée (`ItemLib::getBySaleForDuplicate()`).
 *
 * Constaté en production le 2026-11-14 : un produit passé à 0 % est resté à 5,5 % sur une suite de marchés dupliqués
 * chacun du précédent, le taux du premier se recopiant de marché en marché.
 *
 * Lancement : dev/test package=selling file=SaleDuplicateVatRate
 */
class SaleDuplicateVatRateTest extends MarketDeviceFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function testItemTakesTheCurrentRateOfItsProduct(): void {

		$eSaleMarket = $this->createMarket();
		$eProduct = $this->getProduct();

		$this->assertTrue($eSaleMarket['structure']->conf()['hasVat'], 'la structure du décor est redevable de la TVA');

		$this->setProductVat($eProduct, 2);
		$this->setItemVatRate($eSaleMarket, 5.5);

		// Le taux du produit change après le marché
		$this->setProductVat($eProduct, 0);

		$cItem = ItemLib::getBySaleForDuplicate(SaleLib::getById($eSaleMarket['id']));

		$this->assertEquals(1, $cItem->count(), 'le marché porte la ligne du produit');
		$this->assertEquals(0.0, $cItem->first()['vatRate'], 'la ligne prend le taux du produit, pas celui du marché copié');

	}

	/**
	 * La copie d'une vente reprend la quantité et le prix de chaque ligne, qui ne valent que pour l'unité vendue : elle la
	 * garde quand le produit en a changé, sans les paliers de la fiche, et le panneau la montre. Le nom vient de la fiche.
	 */
	public function testSaleKeepsTheUnitSold(): void {

		$unitNew = $this->getUnitGram500()['id'];
		[$eSale, $unitSold] = $this->createSaleBeforeUnitChange();

		$this->assertEquals(['3' => $unitSold, '5' => $unitNew], $this->readUnits(ItemLib::getBySaleForCreditNote($eSale), 'product'), 'l\'avoir montre l\'unité de chaque ligne vendue');

		$eSale['cItem'] = ItemLib::getBySaleForDuplicate($eSale);
		$this->assertEquals(['3' => $unitSold, '5' => $unitNew], $this->readUnits($eSale['cItem']), 'la copie montre l\'unité vendue à côté du prix');
		$this->assertEquals(['3' => $unitSold, '5' => $unitNew], $this->readUnits($eSale['cItem'], 'product'), 'et à côté du nom du produit');

		$steps = [];

		foreach($eSale['cItem'] as $eItem) {
			$steps[(string)$eItem['unitPrice']] = count($eItem['product']['proPriceSteps']);
		}

		ksort($steps);

		$this->assertEquals(['3' => 0, '5' => 1], $steps, 'un palier de la fiche ne vaut que pour l\'unité de la fiche');

		$cItemCopy = $this->duplicateSale($eSale);

		$this->assertEquals(['3' => $unitSold, '5' => $unitNew], $this->readUnits($cItemCopy), 'la copie enregistre l\'unité montrée');

		foreach($cItemCopy as $eItem) {
			$this->assertEquals('zz Produit renommé', $eItem['name'], 'le nom vient de la fiche du jour');
		}

	}

	/** Une ligne sans unité n'en a aucune à garder : la copie la reçoit de la fiche. */
	public function testLineWithoutUnitTakesTheUnitOfTheProduct(): void {

		$unitNew = $this->getUnitGram500()['id'];
		[$eSale] = $this->createSaleBeforeUnitChange();

		Item::model()
			->whereSale($eSale)
			->update(['unit' => NULL]);

		$eSale['cItem'] = ItemLib::getBySaleForDuplicate($eSale);

		$this->assertEquals(['3' => $unitNew, '5' => $unitNew], $this->readUnits($eSale['cItem']), 'le panneau montre l\'unité de la fiche');
		$this->assertEquals(['3' => $unitNew, '5' => $unitNew], $this->readUnits($this->duplicateSale($eSale)), 'la copie l\'enregistre');

	}

	/** La copie d'un marché prépare un marché à venir : elle suit la fiche. */
	public function testMarketTakesTheUnitOfTheProduct(): void {

		$eSale = $this->createMarket();
		$unitNew = $this->getUnitGram500()['id'];

		$eItem = ItemLib::getBySaleForDuplicate(SaleLib::getById($eSale['id']))->first();
		$this->assertTrue($eItem['unit']->notEmpty(), 'témoin : le marché porte une unité');
		$this->assertDiffer($unitNew, $eItem['unit']['id'], 'témoin : le marché est dans une autre unité');

		\product\Product::model()->update($this->getProduct(), ['unit' => $this->getUnitGram500()]);

		$eSale = SaleLib::getById($eSale['id']);
		$eSale['cItem'] = ItemLib::getBySaleForDuplicate($eSale);

		$this->assertEquals([$unitNew], array_values($this->readUnits($eSale['cItem'])), 'le panneau montre l\'unité de la fiche');
		$this->assertEquals([$unitNew], array_values($this->readUnits($this->duplicateSale($eSale))), 'la copie l\'enregistre');

	}

	/**
	 * Une vente de deux lignes du même produit, l'une à 3 € avant que sa fiche change d'unité et de nom, l'autre à 5 € après.
	 *
	 * @return array{Sale, int}
	 */
	private function createSaleBeforeUnitChange(): array {

		$eSale = $this->createSale($this->getCustomerPro());
		$this->createItem($eSale, $this->getProduct(), number: 2.0, unitPrice: 3.0);

		$unitSold = ItemLib::getBySaleForDuplicate(SaleLib::getById($eSale['id']))->first()['unit']['id'];
		$this->assertDiffer($this->getUnitGram500()['id'], $unitSold, 'témoin : la vente est dans une autre unité');

		// Sans build() : le test pose la fiche du jour, dont il éprouve la lecture, pas sa saisie
		\product\Product::model()->update($this->getProduct(), [
			'name' => 'zz Produit renommé',
			'unit' => $this->getUnitGram500(),
			'proPriceSteps' => [['from' => 10.0, 'price' => 1.0]],
		]);

		$this->createItem($eSale, $this->getProduct(), number: 1.0, unitPrice: 5.0);

		return [SaleLib::getById($eSale['id']), $unitSold];

	}

	/** Copie la vente avec ce que le panneau poste pour chaque ligne de `cItem`, et rend les articles enregistrés. */
	private function duplicateSale(Sale $eSale): \Collection {

		$input = [
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => $eSale->isMarket() ? Sale::CONFIRMED : Sale::DRAFT,
			'source' => 'sale-direct',
			'productsList' => '1',
		];

		foreach($eSale['cItem'] as $eItem) {

			foreach([
				'product' => $eItem['product']['id'],
				'name' => $eItem['name'],
				'unit' => $eItem['unit']['id'],
				'organic' => $eItem['organic'],
				'qualities' => $eItem['qualities'],
				'locked' => Item::PRICE,
				'packaging' => '',
				'vatRate' => $eItem['vatRate'],
				'number' => 1.0,
				'unitPrice' => $eItem['unitPrice'],
				'unitPriceDiscount' => '',
				'price' => '',
			] as $property => $value) {
				$input[$property][$eItem['id']] = $value;
			}

		}

		$fw = new \FailWatch();

		$eSaleCopy = SaleLib::buildDuplicate($eSale, $input);
		$this->assertTrue($fw->ok(), 'la copie est acceptée : '.json_encode($fw->get()));

		SaleLib::duplicate($eSaleCopy);
		$this->assertTrue($fw->ok(), 'la vente se copie : '.json_encode($fw->get()));

		return Item::model()
			->select(['name', 'unitPrice', 'unit'])
			->whereSale($eSaleCopy)
			->getCollection();

	}

	/** L'unité de chaque ligne, ou celle du produit qu'elle porte, par prix. */
	private function readUnits(\Collection $cItem, ?string $from = NULL): array {

		$units = [];

		foreach($cItem as $eItem) {
			$units[(string)$eItem['unitPrice']] = ($from === NULL ? $eItem : $eItem[$from])['unit']['id'];
		}

		ksort($units);

		return $units;

	}

	public function testItemOfAProductWithAnUnknownRateIsRefused(): void {

		$eSaleMarket = $this->createMarket();
		$eProduct = $this->getProduct();

		$this->setProductVat($eProduct, \product\ProductSetting::VAT_UNKNOWN);

		$eSale = SaleLib::getById($eSaleMarket['id']);
		$eSale['cItem'] = ItemLib::getBySaleForDuplicate($eSale);

		$eItem = $eSale['cItem']->first();
		$this->assertEquals(NULL, $eItem['vatRate'], 'un taux inconnu ne se remplace pas par celui du marché copié');

		// Ce que le panneau poste pour cette ligne, son taux caché vide comme le formulaire le rend
		$id = $eItem['id'];

		$fw = new \FailWatch();

		SaleLib::buildDuplicate($eSale, [
			'deliveredAt' => $eSale['deliveredAt'],
			'preparationStatus' => $eSale['preparationStatus'],
			'source' => 'sale-direct',
			'productsList' => '1',
			'product' => [$id => $eProduct['id']],
			'name' => [$id => $eItem['name']],
			'unit' => [$id => $eItem['unit']->empty() ? '' : $eItem['unit']['id']],
			'organic' => [$id => $eItem['organic']],
			'qualities' => [$id => $eItem['qualities']],
			'locked' => [$id => $eItem['locked']],
			'packaging' => [$id => ''],
			'vatRate' => [$id => ''],
			'number' => [$id => 1],
			'unitPrice' => [$id => 3.0],
			'unitPriceDiscount' => [$id => ''],
			'price' => [$id => ''],
		]);

		$this->assertTrue($fw->has('Item::vatRate.vat'), 'la ligne au taux inconnu est refusée : '.(string)$fw);

	}

	private function setProductVat(\product\Product $eProduct, int $vat): void {

		// Sans build() : le test pose le taux du produit, dont il éprouve la lecture, pas sa saisie
		\product\Product::model()->update($eProduct, ['vat' => $vat]);

	}

	private function setItemVatRate(Sale $eSaleMarket, float $vatRate): void {

		// Sans build() : la ligne du marché garde le taux que le produit portait à sa création
		Item::model()
			->whereSale($eSaleMarket)
			->update(['vatRate' => $vatRate]);

	}

}
?>

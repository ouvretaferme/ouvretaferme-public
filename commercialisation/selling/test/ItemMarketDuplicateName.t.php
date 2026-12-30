<?php
namespace selling;

/**
 * Ajouter au marché un second article sans produit sous un nom déjà pris est refusé, et le message nomme l'article :
 * ce nom, saisi, y entre échappé, `s()` n'échappant rien. Sans `encode()`, un nom fait de balises s'exécutait dans
 * la page qui affiche le refus, comme le faisait celui d'un produit en double avant son correctif.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=ItemMarketDuplicateName
 */
class ItemMarketDuplicateNameTest extends \catalog\CatalogFixtureTest {

	private const NAME = '<img src=x onerror=alert(1)>';

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function testDuplicateNameIsEncoded(): void {

		$eSale = $this->createMarket();

		$fw = new \FailWatch();

		ItemLib::createCollection($eSale, ItemLib::buildFromInput($eSale, $this->getInput($eSale), TRUE));

		$this->assertTrue($fw->ok(), 'contrôle : le premier article est accepté '.json_encode($fw->get()));

		ItemLib::buildFromInput($eSale, $this->getInput($eSale), TRUE);

		$this->assertTrue($fw->has('Item::createDuplicateNameMarket'), 'le second article du même nom est refusé');

		$message = NULL;

		foreach($fw->get() as [$package, $failName, $arguments]) {
			if($failName === 'Item::createDuplicateNameMarket') {
				$message = $fw->getMessage($package, $failName, $arguments);
			}
		}

		$this->assertTrue(str_contains($message, encode(self::NAME)), 'le message nomme l\'article échappé : '.$message);
		$this->assertFalse(str_contains($message, self::NAME), 'et ne porte pas la balise telle quelle');

	}

	/** L'ingrédient sans produit d'un panier n'est pas une ligne du marché : un article libre peut porter son nom. */
	public function testAnIngredientIsNotADuplicate(): void {

		$eSale = $this->createMarket();

		$fw = new \FailWatch();

		$cItem = ItemLib::buildFromInput($eSale, $this->getInput($eSale), TRUE);
		ItemLib::createCollection($eSale, $cItem);

		$eItem = $cItem->first();

		// Le décor rattache la ligne à une autre, comme la composition d'un panier le fait de ses ingrédients
		Item::model()->update($eItem, ['ingredientOf' => $eItem]);

		ItemLib::buildFromInput($eSale, $this->getInput($eSale), TRUE);

		$this->assertTrue($fw->ok(), 'l\'article libre est refusé '.json_encode($fw->get()));

	}

	/** Un article sans produit, comme le formulaire du marché le poste (`ItemLib::buildFromInput()`). */
	private function getInput(Sale $eSale): array {

		$properties = [
			'product' => '',
			'nature' => Item::GOOD,
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => self::NAME,
			'packaging' => '',
			'locked' => Item::PRICE,
			'unit' => '',
			'unitPrice' => 2.0,
			'unitPriceDiscount' => '',
			'number' => 1,
			'price' => '',
			'vatRate' => \product\ProductSetting::getVatRate($eSale['structure'], $this->getVat()),
		];

		$input = [];

		foreach($properties as $property => $value) {
			$input[$property][0] = $value;
		}

		return $input;

	}

}
?>

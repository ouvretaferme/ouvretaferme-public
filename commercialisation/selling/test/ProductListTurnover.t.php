<?php
namespace selling;

require_once __DIR__.'/../../catalog/test/CatalogFixture.t.php';

/**
 * Les ventes de l'année et de la précédente que montre la liste des produits
 * (`\product\ProductLib::getByStructure()`, `getVariantsByPrincipal()`).
 *
 * php framework/lime.php -e dev dev/test package=selling file=ProductListTurnover
 */
class ProductListTurnoverTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	/** Le premier et le dernier jour de chaque année comptent, la veille et le lendemain des deux années non. */
	public function testTheTwoYearsStopAtTheirBounds(): void {

		$year = \Clock::year();
		$this->setClock($year.'-12-31 12:00:00');

		$eProduct = $this->createProduct('zzListe vendu '.uniqid());
		$eProductOther = $this->createProduct('zzListe autre '.uniqid());
		$eProductUnsold = $this->createProduct('zzListe jamais vendu '.uniqid());

		// Chaque nombre d'articles est une puissance de deux : un total faux nomme les ventes comptées à tort
		$this->sell($eProduct, ($year - 2).'-12-31', 1);
		$this->sell($eProduct, ($year - 1).'-01-01', 2);
		$this->sell($eProduct, ($year - 1).'-12-31', 4);
		$this->sell($eProduct, $year.'-01-01', 8);
		$this->sell($eProduct, $year.'-12-31', 16);
		$this->sell($eProduct, ($year + 1).'-01-01', 32);
		$this->sell($eProduct, $year.'-06-15', 64, Sale::CONFIRMED);
		$this->sell($eProductOther, $year.'-06-15', 128);

		$cProduct = $this->getList();

		$this->assertTurnover($cProduct, $eProduct, 24, 6);
		$this->assertTurnover($cProduct, $eProductOther, 128, 0);

		$this->assertTrue($cProduct->offsetExists($eProductUnsold['id']), 'le produit jamais vendu est dans la liste');
		$this->assertTrue($cProduct[$eProductUnsold['id']]['eItemTotal']->empty(), 'il n\'y a aucune vente');

	}

	/** Une famille porte les ventes de ses variantes, et chaque variante les siennes. */
	public function testAFamilySumsItsVariants(): void {

		$year = \Clock::year();
		$this->setClock($year.'-12-31 12:00:00');

		$eProductFirst = $this->createProduct('zzListe variante 1 '.uniqid());
		$eProductSecond = $this->createProduct('zzListe variante 2 '.uniqid());

		$this->sell($eProductFirst, $year.'-03-01', 2);
		$this->sell($eProductSecond, $year.'-03-01', 8);
		$this->sell($eProductSecond, ($year - 1).'-03-01', 16);

		$fw = new \FailWatch();

		$eProductPrincipal = \product\VariantLib::enable(\product\ProductLib::getById($eProductFirst['id']));

		$eProductVariant = \product\ProductLib::getById($eProductSecond['id']);
		$eProductVariant->build(['variantOf'], ['variantOf' => $eProductPrincipal['id']]);
		\product\ProductLib::update($eProductVariant, ['variantOf']);

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$this->assertTurnover($this->getList(), $eProductPrincipal, 10, 16);

		$cProductVariant = \product\ProductLib::getVariantsByPrincipal($this->eStructure, new \Collection([$eProductPrincipal]), selectSales: TRUE);

		$this->assertEquals(2, $cProductVariant->count(), 'la famille a ses deux variantes');

		$variants = [];

		foreach($cProductVariant as $eProduct) {
			$variants[$eProduct['id']] = $this->getNumbers($eProduct);
		}

		$this->assertEquals([2.0, 0.0], $variants[$eProductFirst['id']], 'la première variante garde ses seules ventes');
		$this->assertEquals([8.0, 16.0], $variants[$eProductSecond['id']], 'la seconde variante aussi');

	}

	private function getList(): \Collection {

		$cProduct = new \Collection();

		foreach(\product\ProductLib::getByStructure($this->eStructure, selectSales: TRUE) as $eProduct) {
			$cProduct[$eProduct['id']] = $eProduct;
		}

		return $cProduct;

	}

	private function sell(\product\Product $eProduct, string $date, float $number, string $status = Sale::DELIVERED): void {

		$eSale = $this->createSale(properties: ['deliveredAt' => $date, 'preparationStatus' => $status]);

		// 10,55 € au taux de 5,5 % font 10 € hors taxes
		$this->createItem($eSale, $eProduct, $number, 10.55);

	}

	private function assertTurnover(\Collection $cProduct, \product\Product $eProduct, float $number, float $numberBefore): void {

		$this->assertTrue($cProduct->offsetExists($eProduct['id']), 'le produit est dans la liste');
		$this->assertEquals([$number, $numberBefore], $this->getNumbers($cProduct[$eProduct['id']]), 'les ventes de l\'année et de la précédente');

	}

	/** Les articles vendus que disent les deux montants. */
	private function getNumbers(\product\Product $eProduct): array {
		return [
			round($eProduct['eItemTotal']['year'] / 10, 2),
			round($eProduct['eItemTotal']['yearBefore'] / 10, 2),
		];
	}

}
?>

<?php
namespace product;

require_once __DIR__.'/../../structure/test/PageReplayFixture.php';

/**
 * L'adresse où mène la suppression d'un produit (`product:doDelete`) : la liste que le membre a choisie, produits ou
 * catégories, avec le message de réussite. Celle des catégories porte déjà la structure en argument, que le message ne
 * doit pas absorber.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=product file=ProductDeleteReturn
 */
class ProductDeleteReturnTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	/** Le chemin et les arguments de l'adresse rendue par la suppression d'un produit neuf, sous la vue `$view`. */
	private function getReturn(string $view): array {

		$this->setAdminOnline();

		$eProduct = $this->createProduct('Radis '.$view);

		\structure\MemberLib::setView('viewSellingProducts', $this->eStructure, $view);

		$action = $this->replayPage('product/product', 'doDelete', 'POST', \user\UserLib::getByEmail('decor.f1.admin@example.org'), ['id' => $eProduct['id']]);

		if($this->assertTrue($action instanceof \RedirectAction, 'la suppression ne redirige pas : '.$this->describeThrown($action)) === FALSE) {
			return [];
		}

		$this->assertTrue(Product::model()->select('id')->whereId($eProduct['id'])->get()->empty(), 'le produit reste en base');

		$url = new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);

		parse_str((string)parse_url($url, PHP_URL_QUERY), $arguments);

		return [parse_url($url, PHP_URL_PATH), $arguments];

	}

	public function testReturnToTheProducts(): void {

		$this->assertEquals([
			\structure\StructureUi::urlSellingProductsAll($this->eStructure),
			['success' => 'product\Product::deleted']
		], $this->getReturn(\structure\Member::PRODUCT));

	}

	public function testReturnToTheCategories(): void {

		$this->assertEquals([
			'/product/category:manage',
			['structure' => (string)$this->eStructure['id'], 'success' => 'product\Product::deleted']
		], $this->getReturn(\structure\Member::CATEGORY));

	}

}
?>

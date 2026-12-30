<?php
namespace catalog;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Ajouter des produits depuis la page d'un catalogue restée ouverte, alors que le catalogue vient d'être supprimé.
 *
 * `CatalogLib::delete()` efface un catalogue sans offre et garde les autres, marqués supprimés. Le panneau levait sur
 * le premier, et l'envoi écrivait sur le second des offres qu'aucun écran ne montre. Les deux se refusent en disant
 * que le catalogue est supprimé.
 *
 * Isolation : \dev\ApiTest ouvre une transaction par méthode et l'annule en tearDown().
 *
 * Lancement : dev/test package=catalog file=CatalogDeletedMeanwhile
 */
class CatalogDeletedMeanwhileTest extends CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new CatalogModel();
	}

	private function createCatalog(): Catalog {

		$eCatalog = new Catalog([
			'structure' => $this->eStructure,
			'name' => 'zzCatalogue '.uniqid(),
			'type' => Catalog::PRIVATE,
		]);

		CatalogLib::create($eCatalog);

		return CatalogLib::getById($eCatalog['id']);

	}

	private function replay(string $name, string $method, array $input, string $email = 'decor.f1.admin@example.org'): \Throwable {
		return $this->replayPage('catalog/offer', $name, $method, \user\UserLib::getByEmail($email), $input);
	}

	private function getInput(Catalog $eCatalog, \product\Product $eProduct): array {

		$id = (string)$eProduct['id'];

		return [
			'catalog' => (string)$eCatalog['id'],
			'products' => [$id => $id],
			'priceInput' => [$id => \product\Configuration::INCLUDING],
			'price' => [$id => '4.5'],
			'priceDiscount' => [$id => ''],
			'available' => [$id => ''],
		];

	}

	private function getProducts(Catalog $eCatalog): array {

		return new OfferModel()
			->select('product')
			->whereCatalog($eCatalog)
			->getColumn('product')
			->getIds();

	}

	/** Le panneau et l'envoi disent tous deux que le catalogue est supprimé, et rien ne s'écrit. */
	private function assertDeleted(Catalog $eCatalog, \product\Product $eProduct): void {

		$products = $this->getProducts($eCatalog);

		foreach(['createCollection' => 'GET', 'doCreateCollection' => 'POST'] as $name => $method) {

			$thrown = $this->replay($name, $method, $this->getInput($eCatalog, $eProduct));

			$this->assertEquals(
				['Offer::catalog.deleted'],
				($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown),
				$name.' ne dit pas que le catalogue est supprimé'
			);

		}

		$this->assertEquals($products, $this->getProducts($eCatalog), 'un produit entre dans un catalogue supprimé');

	}

	public function testEmptyCatalogErased(): void {

		$eProduct = $this->createProduct('zzProduit '.uniqid());
		$eCatalog = $this->createCatalog();

		$thrown = $this->replay('createCollection', 'GET', ['catalog' => (string)$eCatalog['id']]);
		$this->assertEquals(\ViewAction::class, get_class($thrown), 'le panneau d\'un catalogue vide ne s\'ouvre pas : '.$this->describeThrown($thrown));

		CatalogLib::delete($eCatalog);

		$this->assertTrue(CatalogLib::getById($eCatalog['id'])->empty(), 'un catalogue sans offre reste en base, le cas ne joue plus un catalogue introuvable');

		$this->assertDeleted($eCatalog, $eProduct);

	}

	public function testCatalogWithOffersKept(): void {

		$eProduct = $this->createProduct('zzProduit '.uniqid());
		$eProductLate = $this->createProduct('zzProduit '.uniqid());
		$eCatalog = $this->createCatalog();

		$thrown = $this->replay('doCreateCollection', 'POST', $this->getInput($eCatalog, $eProduct));

		$this->assertTrue($thrown instanceof \ReloadAction, 'le même envoi n\'ajoute rien à un catalogue actif : '.$this->describeThrown($thrown));
		$this->assertEquals([$eProduct['id']], $this->getProducts($eCatalog), 'le produit n\'entre pas dans le catalogue actif');

		CatalogLib::delete($eCatalog);

		$eCatalogDeleted = CatalogLib::getById($eCatalog['id']);

		$this->assertEquals(Catalog::DELETED, $eCatalogDeleted->empty() ? NULL : $eCatalogDeleted['status'], 'un catalogue avec une offre n\'est plus gardé');

		$this->assertDeleted($eCatalog, $eProductLate);

	}

	/** Une adresse sans numéro de catalogue tombait au même endroit. */
	public function testAddressWithoutId(): void {

		$thrown = $this->replay('createCollection', 'GET', ['catalog' => '']);

		$this->assertTrue($thrown instanceof \FailAction, $this->describeThrown($thrown));

	}

	/** La garde de l'état ne prend pas la place du droit : qui ne vend pas reste refusé sur un catalogue actif. */
	public function testRightStillJudged(): void {

		$eCatalog = $this->createCatalog();

		foreach(['createCollection' => 'GET', 'doCreateCollection' => 'POST'] as $name => $method) {

			$thrown = $this->replay($name, $method, ['catalog' => (string)$eCatalog['id']], 'decor.f1.observateur@example.org');

			$this->assertTrue($thrown instanceof \NotAllowedAction, $name.' : '.$this->describeThrown($thrown));

		}

	}

	/** L'autre source de la page, une livraison effacée, se refuse sans lever. */
	public function testDateErased(): void {

		$id = (int)new \shop\DateModel()->getValue(new \Sql('MAX(id)', 'int')) + 1000;

		$thrown = $this->replay('createCollection', 'GET', ['date' => (string)$id]);

		$this->assertTrue($thrown instanceof \NotExistsAction, $this->describeThrown($thrown));

	}

}
?>

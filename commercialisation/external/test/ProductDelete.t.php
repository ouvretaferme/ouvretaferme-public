<?php
namespace external;

/**
 * Un produit que l'import cite, par une ligne ou par une correspondance retenue, passe en supprimé au lieu de
 * partir de la base : la ligne le lit alors désactivé et le nomme (R-13), et la correspondance ne désigne pas
 * une ligne absente, dont le profil manquerait à `Line::acceptProfile()`.
 *
 * Lancement : dev/test package=external file=ProductDelete
 */
class ProductDeleteTest extends ImportFixtureTest {

	public function testCitedByLine(): void {

		$this->setClock(self::NOW);

		$eProduct = $this->createProduct('Carotte cave');

		$eDocument = $this->createDocument();
		$this->associate($eDocument, ['Carotte Conservation' => $eProduct]);

		$this->delete($eProduct);

		$this->assertEquals(\product\Product::DELETED, $this->getStatus($eProduct), 'le produit d\'une ligne reste en base');

		$eLine = LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] === 'Carotte Conservation')->first();

		$this->assertTrue($eLine['product']->empty(), 'la ligne se lit à associer');
		$this->assertEquals($eProduct['id'], $eLine['eProductDisabled']['id'], 'la ligne nomme le produit supprimé');

	}

	public function testCitedByMapping(): void {

		$this->setClock(self::NOW);

		$eProduct = $this->createProduct('Carotte cave');

		$eMapping = new Mapping([
			'number' => '14',
			'label' => 'Carotte Conservation',
			'product' => $eProduct
		]);

		Mapping::model()->insert($eMapping);

		$this->delete($eProduct);

		$this->assertEquals(\product\Product::DELETED, $this->getStatus($eProduct), 'le produit d\'une correspondance reste en base');

		// La relecture de l'écran « Ventes à importer » applique la correspondance au document neuf
		$eDocument = $this->createDocument();
		$eLine = LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] === 'Carotte Conservation')->first();

		$this->assertTrue($eLine['product']->empty(), 'la correspondance vers un produit supprimé ne s\'applique pas');

	}

	public function testNotCited(): void {

		$eProduct = $this->createProduct('Carotte cave');

		$this->delete($eProduct);

		$this->assertTrue($this->getStatus($eProduct) === NULL, 'un produit que l\'import ne cite pas part de la base');

	}

	/** La suppression ouvre la seule base de la structure : relever celles de tout le serveur prend plusieurs secondes. */
	public function testOnlyTheBaseOfTheStructureIsRead(): void {

		$eProduct = $this->createProduct('Carotte cave');

		$queries = \Database::capture(fn() => $this->delete($eProduct));

		$this->assertTrue($this->findQuery($queries, fn(string $query) => str_contains($query, Mapping::model()->getTable())) !== NULL, 'témoin : la correspondance est cherchée');
		$this->assertEquals(NULL, $this->findQuery($queries, fn(string $query) => str_contains($query, 'information_schema')), 'aucune requête ne parcourt les bases du serveur');

	}

	public function testStructureWithoutBase(): void {

		$eProduct = new \product\Product([
			'id' => 1,
			'structure' => new \structure\Structure(['id' => \structure\Structure::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] + 1])
		]);

		$this->assertFalse(ProductLib::isProductUsed($eProduct), 'une structure sans base ne cite aucun produit');

	}

	private function delete(\product\Product $eProduct): void {

		\product\ProductLib::delete(\product\Product::model()
			->select(['id', 'structure', 'profile', 'variantOf', 'variants'])
			->whereId($eProduct['id'])
			->get());

	}

	private function getStatus(\product\Product $eProduct): ?string {

		return \product\Product::model()
			->whereId($eProduct['id'])
			->getValue('status');

	}

}
?>

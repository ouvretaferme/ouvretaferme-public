<?php
namespace product;

/**
 * La position d'une catégorie se lit parmi celles de sa structure, et aucun index unique ne la garde : deux gestes
 * simultanés liraient chacun les positions d'avant l'écriture de l'autre, et en poseraient deux égales. Chaque geste
 * prend d'abord la ligne de la structure (`CategoryLib::getPositionLock()`), puis lit les catégories derrière ce
 * verrou.
 *
 * Un verrou ne se voit pas d'un seul processus : chaque cas capture les requêtes du geste (`\Database::capture()`) et
 * cherche la lecture verrouillante de la structure avant la première requête sur ses catégories. Ce que le verrou
 * empêche entre deux connexions est éprouvé par `\util\PositionTest`.
 *
 * Lancement : dev/test package=product file=CategoryLock
 */
class CategoryLockTest extends \catalog\CatalogFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const VAT = 'FR_VAT_NORMAL';

	protected function getTransactionModel(): \ModuleModel {
		return new ProductModel();
	}

	public function testCreateCountsUnderStructureLock(): void {

		$queries = \Database::capture(fn() => $this->createCategory());

		$this->assertLockedBefore(Category::model(), $queries, 'la création compte les catégories sous le verrou de la structure');

	}

	public function testIncrementReadsUnderStructureLock(): void {

		$this->createCategory();
		$eCategory = $this->createCategory();

		$position = $this->getPosition($eCategory);

		$queries = \Database::capture(fn() => CategoryLib::incrementPosition($eCategory, -1));

		$this->assertEquals($position - 1, $this->getPosition($eCategory), 'la catégorie monte d\'un cran');
		$this->assertLockedBefore(Category::model(), $queries, 'le déplacement lit les positions sous le verrou de la structure');

	}

	/** Le verrou passe aussi avant l'écriture des produits que la catégorie quitte, première écriture de la suppression. */
	public function testDeleteRenumbersUnderStructureLock(): void {

		$eCategory = $this->createCategory();
		$this->createCategory();

		$queries = \Database::capture(fn() => CategoryLib::delete($eCategory));

		$this->assertLockedBefore(Product::model(), $queries, 'la suppression détache les produits sous le verrou de la structure');
		$this->assertLockedBefore(Category::model(), $queries, 'la suppression renumérote sous le verrou de la structure');

		$positions = Category::model()
			->whereStructure($this->eStructure)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
			->getColumn('position');

		$this->assertEquals(range(1, count($positions)), $positions, 'les positions vont de 1 au nombre de catégories');

	}

	/**
	 * La suppression n'écrit que parmi les produits de la structure, dont l'index existe. Sans cette borne, elle attend
	 * chaque vente en cours sur un produit, de n'importe quelle structure, et les bloque toutes jusqu'à sa fin.
	 */
	public function testDeleteOnlyLocksTheProductsOfTheStructure(): void {

		$eCategory = $this->createCategory();
		$eCategoryOther = $this->createCategory();

		$eProduct = $this->getProduct();
		$eProductOther = $this->getProductOther();

		Product::model()->update($eProduct, ['category' => $eCategory]);
		Product::model()->update($eProductOther, ['category' => $eCategoryOther]);

		$queries = \Database::capture(fn() => CategoryLib::delete($eCategory));

		$getCategory = fn(Product $e): ?int => Product::model()->select('category')->whereId($e)->get()['category']['id'] ?? NULL;

		$this->assertEquals(NULL, $getCategory($eProduct), 'le produit quitte la catégorie supprimée');
		$this->assertEquals($eCategoryOther['id'], $getCategory($eProductOther), 'celui d\'une autre catégorie garde la sienne');

		$writes = array_values(array_filter($queries, fn(string $query) => str_starts_with($query, 'UPDATE') and str_contains($query, '`'.Product::model()->getTable().'`')));

		$this->assertEquals(1, count($writes), 'une seule écriture sur les produits : '.json_encode($queries));
		$this->assertTrue(preg_match('/`?structure`? = '.$this->eStructure['id'].'\b/', $writes[0] ?? '') === 1, 'bornée à la structure : '.($writes[0] ?? ''));

	}

	private function assertLockedBefore(\ModuleModel $m, array $queries, string $message): void {

		$lock = $this->findLock($queries, $this->eStructure);
		$first = $this->findQuery($queries, fn(string $query) => str_contains($query, '`'.$m->getTable().'`'));

		$this->assertTrue($lock !== NULL and $first !== NULL and $lock < $first, $message.' : '.json_encode($queries));

	}

	private function createCategory(): Category {

		$eCategory = new Category([
			'structure' => $this->eStructure
		]);

		$fw = new \FailWatch();

		$eCategory->build(CategoryLib::getPropertiesCreate(), ['name' => 'Catégorie du décor', 'icon' => '']);
		CategoryLib::create($eCategory);

		if($fw->ko()) {
			throw new \Exception('Création de la catégorie du décor refusée : '.$fw);
		}

		return $eCategory;

	}

	private function getPosition(Category $eCategory): int {

		return Category::model()
			->whereId($eCategory)
			->getValue('position');

	}

}
?>

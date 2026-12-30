<?php
namespace work;

/**
 * La position d'une catégorie de travail se lit parmi celles de sa structure, et aucun index unique ne la garde : deux
 * gestes simultanés liraient chacun les positions d'avant l'écriture de l'autre, et en poseraient deux égales. Chaque
 * geste prend d'abord la ligne de la structure (`CategoryLib::getPositionLock()`), puis lit les catégories derrière ce
 * verrou.
 *
 * Un verrou ne se voit pas d'un seul processus : chaque cas capture les requêtes du geste (`\Database::capture()`) et
 * cherche la lecture verrouillante de la structure avant la première requête sur ses catégories. Ce que le verrou
 * empêche entre deux connexions est éprouvé par `\util\PositionTest`.
 *
 * Chaque cas ne crée qu'une catégorie, pour tenir sous `WorkSetting::CATEGORIES_LIMIT` avec celles de la structure de
 * référence. Tout est annulé en fin de cas.
 *
 * Lancement : dev/test package=work file=CategoryLock
 */
class CategoryLockTest extends \dev\TransactionTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	private \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		if($this->eStructure->empty()) {
			throw new \Exception('Structure de référence #'.self::STRUCTURE.' introuvable : sème le décor par structure/configure/fixtureAi write=1');
		}

		// Les catégories vivent dans la base de la structure, qui se migre ici, hors de la transaction
		\structure\StructureLib::connectDatabase($this->eStructure, migrate: TRUE);

	}

	protected function getTransactionModel(): \ModuleModel {
		return new CategoryModel();
	}

	public function testCreateCountsUnderStructureLock(): void {

		$queries = \Database::capture(fn() => $this->createCategory());

		$this->assertLockedBeforeCategories($queries, 'la création compte les catégories sous le verrou de la structure');

	}

	public function testIncrementReadsUnderStructureLock(): void {

		$eCategory = $this->createCategory();
		$position = $this->getPosition($eCategory);

		$queries = \Database::capture(fn() => CategoryLib::incrementPosition($eCategory, -1));

		$this->assertEquals($position - 1, $this->getPosition($eCategory), 'la catégorie monte d\'un cran');
		$this->assertLockedBeforeCategories($queries, 'le déplacement lit les positions sous le verrou de la structure');

	}

	public function testDeleteRenumbersUnderStructureLock(): void {

		$eCategory = $this->createCategory();

		// Montée d'un cran, sa suppression laisse un rang vide que la renumérotation doit combler
		CategoryLib::incrementPosition($eCategory, -1);

		$queries = \Database::capture(fn() => CategoryLib::delete($eCategory));

		$this->assertLockedBeforeCategories($queries, 'la suppression renumérote sous le verrou de la structure');

		$positions = Category::model()
			->whereStructure($this->eStructure)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
			->getColumn('position');

		if($this->assertDecorPresent($positions !== [], 'au moins une catégorie de travail sur la structure de référence') === FALSE) {
			return;
		}

		$this->assertEquals(range(1, count($positions)), $positions, 'les positions vont de 1 au nombre de catégories');

	}

	private function assertLockedBeforeCategories(array $queries, string $message): void {

		$lock = $this->findLock($queries, $this->eStructure);
		$category = $this->findQuery($queries, fn(string $query) => str_contains($query, '`'.Category::model()->getTable().'`'));

		$this->assertTrue($lock !== NULL and $category !== NULL and $lock < $category, $message.' : '.json_encode($queries));

	}

	private function createCategory(): Category {

		$eCategory = new Category([
			'structure' => $this->eStructure
		]);

		$fw = new \FailWatch();

		$eCategory->build(CategoryLib::getPropertiesCreate(), ['name' => 'Catégorie du décor']);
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

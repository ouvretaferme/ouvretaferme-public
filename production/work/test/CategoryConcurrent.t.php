<?php
namespace work;

/**
 * Une catégorie créée ou supprimée sur un état qu'une autre requête a changé depuis la première lecture de la
 * transaction (audit des verrous du 18/12, décidé le 2026-12-18) : la limite et l'usage se relisent en lecture
 * verrouillante, qui voit la dernière version validée, là où une lecture simple rend l'instantané.
 *
 * Une seconde connexion, en autocommit, valide ses lignes après la première lecture du cas : c'est la fenêtre où deux
 * requêtes simultanées passaient la même garde. Elle n'écrit qu'en autocommit, sans verrou ni transaction, et retire
 * ses lignes après l'annulation de la transaction du cas, qui les tient jusque-là.
 *
 * Lancement : dev/test package=work file=CategoryConcurrent
 */
class CategoryConcurrentTest extends \dev\TransactionTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	private \structure\Structure $eStructure;

	/** Les lignes écrites par la seconde connexion, par table, que tearDown() retire. */
	private array $written = [];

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

	public function tearDown(): void {

		parent::tearDown();

		foreach($this->written as $table => $ids) {

			if($ids !== []) {
				new \Database('work')->exec('DELETE FROM '.$table.' WHERE id IN ('.implode(', ', $ids).')');
			}

		}

		$this->written = [];

	}

	private function getTable(\ModuleModel $m): string {
		return $m->field($m->getDatabase()).'.'.$m->field($m->getTable());
	}

	/** Une ligne validée par la seconde connexion, rendue par son identifiant. */
	private function insertConcurrently(\ModuleModel $m, array $values): int {

		$database = new \Database('work');

		$columns = implode(', ', array_map(fn(string $column) => $m->field($column), array_keys($values)));
		$quoted = implode(', ', array_map(fn($value) => ($value === NULL) ? 'NULL' : $m->format($value), array_values($values)));

		$database->exec('INSERT INTO '.$this->getTable($m).' ('.$columns.') VALUES ('.$quoted.')');

		$id = (int)$database->selectUnique('SELECT LAST_INSERT_ID()');

		$this->written[$this->getTable($m)][] = $id;

		return $id;

	}

	/** La limite comptée sur les catégories qu'une autre requête vient de valider : la création se refuse. */
	public function testCreateCountsCommitted(): void {

		$categories = Category::model()
			->whereStructure($this->eStructure)
			->count();

		for($position = $categories + 1; $position <= WorkSetting::CATEGORIES_LIMIT; $position++) {

			$this->insertConcurrently(Category::model(), [
				'name' => 'Catégorie concurrente '.$position,
				'structure' => $this->eStructure['id'],
				'position' => $position,
			]);

		}

		$eCategory = new Category([
			'structure' => $this->eStructure
		]);

		$fw = new \FailWatch();

		$eCategory->build(CategoryLib::getPropertiesCreate(), ['name' => 'Catégorie de trop']);
		CategoryLib::create($eCategory);

		$this->assertTrue($fw->has('Category::limitReached'), 'la limite compte les catégories validées depuis la première lecture');

	}

	/** Une action qui cite la catégorie, validée par une autre requête : la suppression se refuse. */
	public function testDeleteSeesUsageCommitted(): void {

		$eCategory = new Category([
			'structure' => $this->eStructure
		]);

		$fw = new \FailWatch();

		$eCategory->build(CategoryLib::getPropertiesCreate(), ['name' => 'Catégorie citée']);
		CategoryLib::create($eCategory);

		$this->assertTrue($fw->ok(), 'la catégorie se crée');

		$this->insertConcurrently(Action::model(), [
			'name' => 'Action concurrente',
			'structure' => $this->eStructure['id'],
			'color' => '#AAAAAA',
			'categories' => json_encode([$eCategory['id']]),
		]);

		CategoryLib::delete($eCategory);

		$this->assertTrue($fw->has('Category::deleteUsed'), 'l\'usage validé depuis la première lecture refuse la suppression');
		$this->assertTrue(Category::model()->whereId($eCategory)->exists(), 'la catégorie reste');

	}

}
?>

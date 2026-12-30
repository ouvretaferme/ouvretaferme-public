<?php
namespace work;

/**
 * Une catégorie de matériel, ou le matériel qu'elle range, qu'une autre requête a changés depuis la première lecture de la
 * transaction : tout ce qui se compte, se place ou se vide se lit en lecture verrouillante, qui voit la dernière version
 * validée, là où une lecture simple rend l'instantané.
 *
 * Une seconde connexion, en autocommit, valide ses lignes après la première lecture du cas et les retire après
 * l'annulation de sa transaction, sur le modèle de `CategoryConcurrentTest`.
 *
 * Lancement : dev/test package=work file=ToolCategoryConcurrent
 */
class ToolCategoryConcurrentTest extends \dev\TransactionTest {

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

		// Le matériel vit dans la base de la structure, qui se migre ici, hors de la transaction
		\structure\StructureLib::connectDatabase($this->eStructure, migrate: TRUE);

	}

	protected function getTransactionModel(): \ModuleModel {
		return new ToolCategoryModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		foreach($this->written as $table => $ids) {
			new \Database('work')->exec('DELETE FROM '.$table.' WHERE id IN ('.implode(', ', $ids).')');
		}

		$this->written = [];

	}

	private function getTable(\ModuleModel $m): string {
		return $m->field($m->getDatabase()).'.'.$m->field($m->getTable());
	}

	/** Une ligne validée par la seconde connexion, rendue par son identifiant. */
	private function insertConcurrently(\ModuleModel $m, array $values): int {

		$database = new \Database('work');

		$values['structure'] = $this->eStructure['id'];

		$columns = implode(', ', array_map(fn(string $column) => $m->field($column), array_keys($values)));
		$quoted = implode(', ', array_map(fn($value) => $m->format($value), array_values($values)));

		$database->exec('INSERT INTO '.$this->getTable($m).' ('.$columns.') VALUES ('.$quoted.')');

		$id = (int)$database->selectUnique('SELECT LAST_INSERT_ID()');

		$this->written[$this->getTable($m)][] = $id;

		return $id;

	}

	/** Ouvre l'instantané de la transaction du cas, et rend le rang de la dernière catégorie qu'il voit. */
	private function openSnapshot(): int {

		return max([0, ...ToolCategory::model()
			->select('position')
			->whereStructure($this->eStructure)
			->getCollection()
			->getColumn('position')]);

	}

	/** Une catégorie validée entre-temps se compte, garde son rang et son nom. */
	public function testAddedAfterTheCommittedOnes(): void {

		$last = $this->openSnapshot();

		$this->insertConcurrently(ToolCategory::model(), ['name' => 'Concurrente du test', 'position' => $last + 1]);

		$eToolCategory = new ToolCategory(['structure' => $this->eStructure]);
		$eToolCategory->build(ToolCategoryLib::getPropertiesCreate(), ['name' => 'Suivante du test'], new \PropertyList('create'));

		$fw = new \FailWatch();
		ToolCategoryLib::create($eToolCategory);

		$this->assertTrue($fw->ok(), 'la catégorie se crée');
		$this->assertEquals($last + 2, ToolCategory::model()->whereId($eToolCategory)->getValue('position'), 'après celle qu\'une autre requête vient de valider');

	}

	/** Un matériel rangé entre-temps dans la catégorie qui se supprime en sort avec les autres. */
	public function testDeleteEmptiesTheCommittedTools(): void {

		$last = $this->openSnapshot();

		$eToolCategory = new ToolCategory([
			'id' => $this->insertConcurrently(ToolCategory::model(), ['name' => 'Concurrente du test', 'position' => $last + 1]),
			'structure' => $this->eStructure
		]);

		$tool = $this->insertConcurrently(Tool::model(), ['name' => 'Matériel concurrent '.uniqid(), 'category' => $eToolCategory['id'], 'createdAt' => \Clock::date()]);

		ToolCategoryLib::delete($eToolCategory);

		$this->assertFalse(ToolCategory::model()->whereId($eToolCategory)->exists(), 'la catégorie est supprimée');
		$this->assertEquals(1, Tool::model()->whereId($tool)->whereCategory(NULL)->count(), 'le matériel validé depuis la première lecture n\'a plus de catégorie');

	}

	/** Une catégorie supprimée entre-temps par une autre requête ne reçoit plus de matériel. */
	public function testSavedAfterACommittedDeletion(): void {

		$category = $this->insertConcurrently(ToolCategory::model(), ['name' => 'Concurrente du test', 'position' => 200]);

		$this->openSnapshot();

		new \Database('work')->exec('DELETE FROM '.$this->getTable(ToolCategory::model()).' WHERE id = '.$category);

		$this->assertTrue(ToolCategory::model()->whereId($category)->exists(), 'l\'instantané du cas voit encore la catégorie');

		$eTool = ToolLib::getNewTool($this->eStructure, NULL);
		$eTool->merge(['name' => 'Matériel du test '.uniqid(), 'category' => new ToolCategory(['id' => $category])]);

		ToolLib::create($eTool);

		$this->assertEquals(1, Tool::model()->whereId($eTool)->whereCategory(NULL)->count(), 'le matériel s\'enregistre sans catégorie');

	}

}
?>

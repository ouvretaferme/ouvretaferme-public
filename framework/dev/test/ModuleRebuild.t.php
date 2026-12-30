<?php
namespace dev;

require_once __DIR__.'/ModuleRebuildFixture.php';

/**
 * `ModuleAdministration::rebuild()` ne perd aucune ligne : la table reconstruite les porte toutes, et une définition que
 * MySQL ou le cadriciel refuse, comme une ligne que la nouvelle table refuse, laisse l'ancienne table à sa place.
 *
 * Tout s'écrit dans une base `dev_essai_*` créée puis supprimée par chaque méthode, sans transaction : un `CREATE TABLE`
 * la validerait.
 *
 * Lancement : dev/test package=dev file=ModuleRebuild
 */
class ModuleRebuildTest extends \Test {

	const NAME = ['name' => ['text8', 'min' => 1, 'max' => NULL, 'cast' => 'string']];
	const NOTE = ['note' => ['text16', 'min' => 0, 'max' => NULL, 'null' => TRUE, 'cast' => 'string']];

	private array $packages;
	private string $base;

	public function setUp(): void {

		$this->base = 'dev_essai_rebuild_'.getmypid();
		$this->packages = \Database::getPackages();

		\Database::addBase($this->base, \Database::getServerByBase(\user\User::model()->getDatabase()));
		\Database::setPackage('moduleRebuild', $this->base);
		\ModuleModel::resetDatabases();

		$this->exec('DROP DATABASE IF EXISTS `'.$this->base.'`');
		$this->exec('CREATE DATABASE `'.$this->base.'`');

		$this->declare(self::NAME);

	}

	public function tearDown(): void {

		$this->declare([]);

		$this->exec('DROP DATABASE IF EXISTS `'.$this->base.'`');

		\Database::setPackages($this->packages);
		\ModuleModel::resetDatabases();

	}

	public function testRowsFollow(): void {

		$this->seed(['']);

		$this->declare(self::NAME + self::NOTE);
		$this->administration()->rebuild();

		$this->assertEquals([['id' => 3, 'name' => 'botte', 'note' => NULL], ['id' => 8, 'name' => 'litre', 'note' => NULL]], $this->read('moduleRebuildLine'));
		$this->assertEquals(['moduleRebuildLine'], $this->tables(), 'la copie de travail est retirée');

	}

	/**
	 * Un index sur un texte long sans longueur, que seul MySQL refuse, un texte fixe sans maximum, que le cadriciel
	 * refuse avant lui, et un enum écrit sans sa liste, sur lequel PHP lève une Error : la table n'est jamais créée.
	 */
	public function testARefusedDefinitionKeepsTheTable(): void {

		$this->seed(['']);
		$before = $this->read('moduleRebuildLine');

		foreach([
			'BLOB/TEXT column' => [['long' => ['text24', 'min' => 0, 'max' => NULL, 'null' => TRUE, 'cast' => 'string']], [['long']]],
			'Max size of' => [['fixed' => ['textFixed', 'min' => NULL, 'max' => NULL, 'null' => TRUE, 'cast' => 'string']], []],
			'must be of type array' => [['state' => ['enum', 'ouvert', 'null' => TRUE, 'cast' => 'string']], []]
		] as $message => [$added, $indexes]) {

			$this->declare(self::NAME + $added, $indexes);

			$this->assertRefused($message);
			$this->assertEquals(['moduleRebuildLine'], $this->tables(), $message.' : l\'ancienne table est seule, sous son nom');
			$this->assertEquals($before, $this->read('moduleRebuildLine'), $message.' : elle garde ses lignes');

		}

		$this->declare(self::NAME + self::NOTE);
		$this->administration()->rebuild();

		$this->assertEquals(['id', 'name', 'note'], array_keys($this->read('moduleRebuildLine')[0]), 'la définition corrigée passe');

	}

	/**
	 * Une ligne trop longue pour la nouvelle colonne : la table est créée, la copie échoue.
	 */
	public function testARefusedRowKeepsTheTable(): void {

		$this->seed(['']);
		$before = $this->read('moduleRebuildLine');

		$this->declare(['name' => ['textFixed', 'min' => 1, 'max' => 2, 'cast' => 'string']]);

		$this->assertRefused('Data too long');
		$this->assertEquals(['moduleRebuildLine'], $this->tables(), 'l\'ancienne table est seule, sous son nom');
		$this->assertEquals($before, $this->read('moduleRebuildLine'), 'elle garde ses lignes');

	}

	/**
	 * Un module découpé dont la première table est créée et pas la seconde : MySQL a déjà validé la première.
	 */
	public function testASplitModuleComesBackWhole(): void {

		$this->declare(self::NAME, tables: 2);
		$this->seed(['_0', '_1']);

		$tables = ['moduleRebuildLine_0', 'moduleRebuildLine_1'];
		$before = array_map($this->read(...), $tables);

		$this->assertEquals($tables, $this->tables(), 'décor : deux tables');

		$this->declare(self::NAME + self::NOTE, tables: 2, failing: 1);

		$this->assertRefused('création refusée');
		$this->assertEquals($tables, $this->tables(), 'les deux tables sont revenues, sans copie de travail');
		$this->assertEquals($before, array_map($this->read(...), $tables), 'chacune avec ses lignes et ses colonnes');

	}

	private function assertRefused(string $message): void {

		try {
			$this->administration()->rebuild();
			$this->assertFail($message.' : la reconstruction est acceptée');
		} catch(\Throwable $e) {
			$this->assertTrue(str_contains($e->getMessage(), $message), $e->getMessage());
		}

	}

	private function declare(array $properties, array $indexes = [], ?int $tables = NULL, ?int $failing = NULL): void {

		\moduleRebuild\LineModel::$declared = $properties;
		\moduleRebuild\LineModel::$indexes = $indexes;
		\moduleRebuild\LineModel::$tables = $tables;
		\moduleRebuild\LineModel::$failing = $failing;

	}

	private function administration(): \ModuleAdministration {
		return new \ModuleAdministration('moduleRebuild\Line');
	}

	private function seed(array $suffixes): void {

		$this->administration()->init();

		foreach($suffixes as $suffix) {
			$this->exec('INSERT INTO `'.$this->base.'`.`moduleRebuildLine'.$suffix.'` (id, name) VALUES (3, \'botte\'), (8, \'litre\')');
		}

	}

	private function read(string $table): array {
		return \user\User::model()->pdo()->select('SELECT * FROM `'.$this->base.'`.`'.$table.'` ORDER BY id')->fetchAll();
	}

	private function tables(): array {

		$tables = \user\User::model()->pdo()->manager->getTables($this->base);
		sort($tables);

		return $tables;

	}

	private function exec(string $query): void {
		\user\User::model()->pdo()->exec($query);
	}

}
?>

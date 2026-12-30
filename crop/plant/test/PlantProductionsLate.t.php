<?php
namespace plant;

/**
 * Une fournée d'espèces jouée sur une base en retard, par un script de `migration/` ou par un `doNN` : `productions` et `oepp`
 * peuvent y manquer, dans la table des structures, dans celle du référentiel ou dans les deux. Rien ne lève, et la liste des
 * ateliers s'écrit dès que sa colonne est là.
 *
 * Le schéma change, qu'aucune transaction n'annule : chaque cas joue sur deux bases jetables, où les modules sont redirigés.
 *
 * Lancement : dev/test package=plant file=PlantProductionsLate
 */
class PlantProductionsLateTest extends \Test {

	const array PLANTS = [
		'zz-typed' => [
			'name' => 'Zztyped',
			'family' => 'zz-famille',
			'color' => '#d9a766',
			'cycle' => Plant::PERENNIAL,
			'organ' => Plant::FRUIT,
			'oepp' => 69001,
			'usages' => ['usageFruit'],
			'names' => ['zztyped'],
			'accepted' => [],
		],
		'zz-copied' => [
			'name' => 'Zzcopied',
			'family' => 'zz-famille',
			'color' => '#d9a766',
			'cycle' => Plant::ANNUAL,
			'organ' => NULL,
			'usages' => ['usageVegetable', 'usageAromatic'],
			'names' => ['zzcopied'],
			'accepted' => [],
		],
	];

	const array REFERENCE = ['maraichage' => 31, 'legume' => 12, 'arboriculture' => 25, 'vigne' => 4, 'ppam' => 40];

	private \structure\Structure $eStructure;

	/** Une structure connectée inscrit le package `plant`, que chaque cas redirige ensuite vers sa base jetable. */
	public function init(): void {

		$this->eStructure = \structure\Structure::model()
			->select(['id', 'version'])
			->whereId(\structure\FixtureLib::F1)
			->get();

		\structure\StructureLib::connectDatabase($this->eStructure, migrate: TRUE);

	}

	public function testTheListIsWrittenWhereItsColumnIs(): void {

		foreach([
			'sans aucune des colonnes' => [[], []],
			'avec la culture du ministère seule' => [['oepp INT UNSIGNED NULL'], []],
			'avec la liste au référentiel seul' => [['oepp INT UNSIGNED NULL', 'productions JSON NULL'], []],
			'avec la liste chez la structure seule' => [['oepp INT UNSIGNED NULL'], ['productions JSON NULL']],
			'avec la liste des deux côtés' => [['oepp INT UNSIGNED NULL', 'productions JSON NULL'], ['productions JSON NULL']],
		] as $case => [$referenceColumns, $plantColumns]) {

			$this->onScratch($referenceColumns, $plantColumns, function(string $base, string $structureBase) use($case, $referenceColumns, $plantColumns) {

				$plants = PlantReferenceLib::createPlants(self::PLANTS, TRUE);

				$this->assertEquals(['zz-typed' => 101, 'zz-copied' => 102], array_map(fn(array $plant) => $plant['ePlant']['id'], $plants), $case.' : chaque espèce rend son id');
				$this->assertEquals(['zz-copied' => 'usageVegetable,usageAromatic', 'zz-typed' => 'usageFruit'], $this->readUsages($base, 'referencePlant', '1'), $case.' : les usages du référentiel');

				if(in_array('oepp INT UNSIGNED NULL', $referenceColumns, TRUE)) {
					$this->assertEquals(['zz-copied' => NULL, 'zz-typed' => 69001], $this->read($base, 'referencePlant', 'oepp', '1'), $case);
				}

				$hasReference = in_array('productions JSON NULL', $referenceColumns, TRUE);

				if($hasReference) {
					$this->assertEquals(['zz-copied' => '[31, 12, 40]', 'zz-typed' => '[25, 4]'], $this->read($base, 'referencePlant', 'productions', '1'), $case.' : les ateliers du référentiel');
				}

				PlantReferenceLib::spreadByStructure(new \structure\Structure(['id' => 101]), $plants, TRUE);

				$this->assertEquals(['zz-copied' => 'usageVegetable,usageAromatic', 'zz-typed' => 'usageFruit'], $this->readUsages($structureBase, 'plant', 'fqn != \'carotte\''), $case.' : l\'espèce saisie est rattachée, l\'autre copiée');

				if($plantColumns !== []) {
					$this->assertEquals(['zz-copied' => '[31, 12, 40]', 'zz-typed' => '[25, 4]'], $this->read($structureBase, 'plant', 'productions', 'fqn != \'carotte\''), $case.' : la rattachée suit ses usages, la copiée reprend la liste du référentiel ou suit les siens');
				}

			});

		}

	}

	public function testAnUnknownProductionLeavesTheWholeListNull(): void {

		$this->onScratch(['productions JSON NULL'], ['productions JSON NULL'], function(string $base, string $structureBase) {

			\data\SchemaLib::exec('DELETE FROM `'.$base.'`.`referenceProduction` WHERE fqn = \'vigne\'');

			$plants = PlantReferenceLib::createPlants(self::PLANTS, TRUE);
			PlantReferenceLib::spreadByStructure(new \structure\Structure(['id' => 101]), $plants, TRUE);

			$expected = ['zz-copied' => '[31, 12, 40]', 'zz-typed' => NULL];

			$this->assertEquals($expected, $this->read($base, 'referencePlant', 'productions', '1'), 'au référentiel');
			$this->assertEquals($expected, $this->read($structureBase, 'plant', 'productions', 'fqn != \'carotte\''), 'chez la structure');

		});

	}

	public function testACopyTranslatesWhatTheReferenceLeftNull(): void {

		$this->onScratch(['productions JSON NULL'], ['productions JSON NULL'], function(string $base, string $structureBase) {

			$plants = PlantReferenceLib::createPlants(self::PLANTS, TRUE);

			\data\SchemaLib::exec('UPDATE `'.$base.'`.`referencePlant` SET productions = NULL');

			// Deux espèces que la fournée ne copie pas : une autre de la structure, et la même chez une autre structure
			\data\SchemaLib::exec('INSERT INTO `'.$structureBase.'`.`plant` (name, fqn, structure, cycle, usageFruit, tagsAccepted, criteria, createdAt) VALUES (\'Zzneighbour\', \'zz-neighbour\', 101, \'annual\', 1, \'[]\', \'[]\', \'2026-01-01\'), (\'Zzcopied\', \'zz-copied\', 102, \'annual\', 1, \'[]\', \'[]\', \'2026-01-01\')');

			PlantReferenceLib::spreadByStructure(new \structure\Structure(['id' => 101]), $plants, TRUE);

			$this->assertEquals(['zz-copied' => '[31, 12, 40]', 'zz-neighbour' => NULL, 'zz-typed' => '[25, 4]'], $this->read($structureBase, 'plant', 'productions', 'structure = 101 AND fqn != \'carotte\''), 'la copiée suit ses usages, sa voisine attend sa migration');
			$this->assertEquals(['zz-copied' => NULL], $this->read($structureBase, 'plant', 'productions', 'structure = 102'), 'chez une autre structure');
			$this->assertEquals(['zz-copied' => NULL, 'zz-typed' => NULL], $this->read($base, 'referencePlant', 'productions', '1'), 'le référentiel garde ce qu\'il porte');

		});

	}

	public function testACopyKeepsTheListOfTheReference(): void {

		$this->onScratch(['productions JSON NULL'], ['productions JSON NULL'], function(string $base, string $structureBase) {

			$plants = PlantReferenceLib::createPlants(self::PLANTS, TRUE);

			\data\SchemaLib::exec('UPDATE `'.$base.'`.`referencePlant` SET productions = \'[12]\' WHERE fqn = \'zz-copied\'');

			PlantReferenceLib::spreadByStructure(new \structure\Structure(['id' => 101]), $plants, TRUE);

			$this->assertEquals(['zz-copied' => '[12]', 'zz-typed' => '[25, 4]'], $this->read($structureBase, 'plant', 'productions', 'fqn != \'carotte\''), 'seule une copie à NULL se traduit');

		});

	}

	public function testACopyWithAnUnknownProductionStaysNull(): void {

		$this->onScratch([], ['productions JSON NULL'], function(string $base, string $structureBase) {

			\data\SchemaLib::exec('DELETE FROM `'.$base.'`.`referenceProduction` WHERE fqn = \'ppam\'');

			$plants = PlantReferenceLib::createPlants(self::PLANTS, TRUE);
			PlantReferenceLib::spreadByStructure(new \structure\Structure(['id' => 101]), $plants, TRUE);

			$this->assertEquals(['zz-copied' => NULL, 'zz-typed' => '[25, 4]'], $this->read($structureBase, 'plant', 'productions', 'fqn != \'carotte\''), 'une liste amputée passerait pour entière');

		});

	}

	/* ------------------------------------------------------------------ le décor de ce fichier */

	/**
	 * Les deux bases d'avant la fournée : une famille et les ateliers au référentiel, et une structure servie, qui a saisi à la
	 * main la première espèce. Sans la table des paniers, dont la conversion a son test.
	 */
	private function onScratch(array $referenceColumns, array $plantColumns, \Closure $test): void {

		$base = 'dev_plant_productions_late_common';
		$structureBase = 'dev_plant_productions_late_structure';

		$redirected = \ModuleModel::getRedirectedModules();

		$columns = 'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL, fqn VARCHAR(255) NULL, aliases VARCHAR(255) NULL, color CHAR(7) NOT NULL DEFAULT \'#373737\', family INT UNSIGNED NULL, cycle ENUM(\'annual\', \'perennial\') NOT NULL, organ ENUM(\'leaf\', \'root\', \'fruit\') NULL, '
			.implode(' BOOL NOT NULL DEFAULT 0, ', PlantReferenceLib::USAGES).' BOOL NOT NULL DEFAULT 0, status ENUM(\'active\', \'inactive\') NOT NULL DEFAULT \'active\', tagsAccepted JSON NOT NULL, criteria JSON NOT NULL, createdAt DATE NOT NULL';

		try {

			foreach([$base, $structureBase] as $created) {
				\data\SchemaLib::exec('DROP DATABASE IF EXISTS `'.$created.'`');
				\data\SchemaLib::exec('CREATE DATABASE `'.$created.'`');
			}

			\Database::addBase($base, \Database::getServerByBase(\Database::getBase('reference')));
			\Database::addBase($structureBase, \Database::getServerByBase(\Database::getBase('plant')));

			\ModuleModel::lockBases([\structure\Structure::model()->getDatabase(), \structure\StructureSetting::getDatabaseName($this->eStructure)]);
			\ModuleModel::redirectModules([
				'reference\\Plant' => $base,
				'reference\\PlantFamily' => $base,
				'reference\\Production' => $base,
				'plant\\Plant' => $structureBase,
				'toolbox\\CompositionSpecies' => $structureBase,
			]);

			\data\SchemaLib::exec('CREATE TABLE `'.$base.'`.`referencePlantFamily` (id INT UNSIGNED NOT NULL PRIMARY KEY, fqn VARCHAR(255) NOT NULL)');
			\data\SchemaLib::exec('INSERT INTO `'.$base.'`.`referencePlantFamily` VALUES (9, \'zz-famille\')');
			\data\SchemaLib::exec('CREATE TABLE `'.$base.'`.`referenceProduction` (id INT UNSIGNED NOT NULL PRIMARY KEY, fqn VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL)');

			foreach(self::REFERENCE as $fqn => $id) {
				\data\SchemaLib::exec('INSERT INTO `'.$base.'`.`referenceProduction` VALUES ('.$id.', \''.$fqn.'\')');
			}

			\data\SchemaLib::exec('CREATE TABLE `'.$base.'`.`referencePlant` ('.implode(', ', [$columns, 'storage TINYINT UNSIGNED NOT NULL', ...$referenceColumns]).') AUTO_INCREMENT = 101');
			\data\SchemaLib::exec('CREATE TABLE `'.$structureBase.'`.`plant` ('.implode(', ', [$columns, 'storage TINYINT UNSIGNED NULL', 'reference INT UNSIGNED NULL', 'structure INT UNSIGNED NOT NULL', 'vignette VARCHAR(30) NULL', ...$plantColumns, 'UNIQUE KEY (structure, name)']).')');
			\data\SchemaLib::exec('INSERT INTO `'.$structureBase.'`.`plant` (name, fqn, structure, cycle, tagsAccepted, criteria, createdAt) VALUES (\'Carotte\', \'carotte\', 101, \'annual\', \'[]\', \'[]\', \'2026-01-01\'), (\'zztyped\', NULL, 101, \'annual\', \'[]\', \'[]\', \'2026-01-01\')');

			if($plantColumns !== []) {
				\data\SchemaLib::exec('UPDATE `'.$structureBase.'`.`plant` SET productions = \'[]\' WHERE fqn IS NULL');
			}

			$test($base, $structureBase);

		} finally {

			\ModuleModel::lockBases([]);
			\ModuleModel::redirectModules($redirected);

			\data\SchemaLib::exec('DROP DATABASE IF EXISTS `'.$base.'`');
			\data\SchemaLib::exec('DROP DATABASE IF EXISTS `'.$structureBase.'`');

		}

	}

	/**
	 * @return array<string, mixed> la colonne de chaque espèce, par son fqn
	 */
	private function read(string $base, string $table, string $column, string $where): array {
		return \structure\Structure::model()->pdo()->select('SELECT fqn, '.$column.' FROM `'.$base.'`.`'.$table.'` WHERE '.$where.' ORDER BY fqn')->fetchAll(\PDO::FETCH_KEY_PAIR);
	}

	/**
	 * @return array<string, string> les usages de chaque espèce, par son fqn
	 */
	private function readUsages(string $base, string $table, string $where): array {
		return $this->read($base, $table, 'CONCAT_WS(\',\', '.implode(', ', array_map(fn(string $usage) => 'IF('.$usage.', \''.$usage.'\', NULL)', PlantReferenceLib::USAGES)).')', $where);
	}

}
?>

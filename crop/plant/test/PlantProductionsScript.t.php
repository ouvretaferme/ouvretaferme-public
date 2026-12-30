<?php
namespace plant;

/**
 * Le script `migration/2026-12-28-plantes-ateliers.php`, qui pose `productions` sur les espèces et les mots du référentiel
 * et la remplit des ids des ateliers que leurs usages désignent.
 *
 * Il change le schéma, qu'aucune transaction n'annule : chaque cas le joue sur une base jetable, créée puis supprimée par
 * le cas, où le package `user` est rattaché le temps du cas, `getBases()` lisant sa base.
 *
 * Lancement : dev/test package=plant file=PlantProductionsScript
 */
class PlantProductionsScriptTest extends \Test {

	const string SCRIPT = LIME_DIRECTORY.'/migration/2026-12-28-plantes-ateliers.php';

	// Des ids dans un autre ordre que celui des ateliers d'un usage : une liste triée se verrait.
	const array REFERENCE = [
		'maraichage' => 31, 'legume' => 12, 'arboriculture' => 25, 'vigne' => 4, 'petit-fruit' => 18, 'fleur' => 9,
		'horticulture' => 2, 'ppam' => 40, 'champignon' => 7, 'grande-culture' => 22, 'semence' => 15, 'ovin' => 1,
	];

	const array USAGES = ['usageVegetable', 'usageFruit', 'usageSmallFruit', 'usageFlower', 'usageAromatic', 'usageMushroom', 'usageField'];

	const array PLANTS = [
		'capucine' => ['usageVegetable', 'usageFlower'],
		'carotte' => ['usageVegetable'],
		'mesclun' => [],
		'raisin' => ['usageFruit'],
	];

	const array PLANT_IDS = ['capucine' => [31, 12, 9, 2], 'carotte' => [31, 12], 'mesclun' => [], 'raisin' => [25, 4]];

	const array TAGS = [
		'agaric' => 'mushroom', 'arbuste' => 'small-fruit', 'butternut' => 'vegetable', 'couvert' => 'field',
		'dahlia' => 'flower', 'menthe' => 'aromatic', 'pomme' => 'fruit',
	];

	const array TAG_IDS = [
		'agaric' => [7], 'arbuste' => [18], 'butternut' => [31, 12], 'couvert' => [22, 15],
		'dahlia' => [9, 2], 'menthe' => [40], 'pomme' => [25, 4],
	];

	public function testTheColumnsAreAddedAndFilled(): void {

		$this->onScratch(function(string $base) {

			$this->seed($base);

			$usages = $this->readUsages($base);
			$script = require self::SCRIPT;

			$this->assertFalse($script->check(), 'sans les colonnes, le script est à jouer');
			$this->assertEquals('', $this->play($script), 'aucun atelier ne manque');
			$this->assertEquals(self::PLANT_IDS, $this->readIds($base, 'referencePlant'), 'les ids ne suivent pas les usages de chaque espèce, ou une espèce sans usage n\'a pas une liste vide');
			$this->assertEquals(self::TAG_IDS, $this->readIds($base, 'referencePlantTag'), 'les ids ne suivent pas l\'usage de chaque mot');
			$this->assertTrue($script->check(), 'joué, le script reste à jouer');

			$this->assertEquals(['fqn', ...self::USAGES, 'productions', 'status'], $this->readColumns($base, 'referencePlant'), 'la colonne n\'est pas après les usages');
			$this->assertEquals(['fqn', 'usage', 'productions', 'name'], $this->readColumns($base, 'referencePlantTag'), 'la colonne n\'est pas après l\'usage');
			$this->assertEquals($usages, $this->readUsages($base), 'le script a changé un usage');

			$this->play($script);

			$this->assertEquals(self::PLANT_IDS, $this->readIds($base, 'referencePlant'), 'rejoué, il change une espèce');
			$this->assertEquals(self::TAG_IDS, $this->readIds($base, 'referencePlantTag'), 'rejoué, il change un mot');

		});

	}

	/**
	 * Chaque combinaison d'usages donne les ateliers que le registre des traitements en tire, dans le même ordre.
	 */
	public function testEveryCombinationOfUsagesReadsAsTheProductDoes(): void {

		$this->onScratch(function(string $base) {

			$this->seed($base);
			$this->exec('DELETE FROM `'.$base.'`.referencePlant');

			$expected = [];

			for($combination = 0; $combination < 2 ** count(self::USAGES); $combination++) {

				$usages = array_values(array_filter(self::USAGES, fn(int $position): bool => ($combination >> $position & 1) === 1, ARRAY_FILTER_USE_KEY));
				$fqn = sprintf('espece-%03d', $combination);

				$this->insertPlant($base, $fqn, $usages);

				$ePlant = new Plant(array_merge(array_fill_keys(self::USAGES, FALSE), array_fill_keys($usages, TRUE)));

				$expected[$fqn] = array_map(fn(string $production): int => self::REFERENCE[$production], $ePlant->getProductions());

			}

			$this->assertEquals(128, count($expected));

			$this->play(require self::SCRIPT);

			$this->assertEquals($expected, $this->readIds($base, 'referencePlant'));

		});

	}

	/**
	 * Un atelier absent du référentiel : la ligne reste sans liste et le script la nomme, sans rester à jouer. L'atelier
	 * ajouté, il la remplit.
	 */
	public function testAnUnknownProductionLeavesTheWholeListNull(): void {

		$this->onScratch(function(string $base) {

			$this->seed($base);
			$this->exec('DELETE FROM `'.$base.'`.referenceProduction WHERE fqn = \'horticulture\'');

			$script = require self::SCRIPT;

			$this->assertEquals(
				"Lignes de referencePlant dont un atelier manque au référentiel, laissées sans ateliers : capucine\n".
				"Lignes de referencePlantTag dont un atelier manque au référentiel, laissées sans ateliers : dahlia\n",
				$this->play($script)
			);
			$this->assertEquals(['capucine' => NULL] + self::PLANT_IDS, $this->readIds($base, 'referencePlant'), 'une liste amputée est écrite, ou une autre espèce est touchée');
			$this->assertEquals(array_replace(self::TAG_IDS, ['dahlia' => NULL]), $this->readIds($base, 'referencePlantTag'));
			$this->assertTrue($script->check(), 'un atelier absent arrêterait chaque mise en production');

			$this->exec('INSERT INTO `'.$base.'`.referenceProduction (id, fqn) VALUES (2, \'horticulture\')');

			$this->assertFalse($script->check(), 'l\'atelier ajouté, la ligne est à remplir');
			$this->assertEquals('', $this->play($script));
			$this->assertEquals(self::PLANT_IDS, $this->readIds($base, 'referencePlant'));
			$this->assertEquals(self::TAG_IDS, $this->readIds($base, 'referencePlantTag'));

		});

	}

	/**
	 * Ce que le code en place insère sans connaître la colonne se rattrape, dans chaque table, et une liste changée depuis
	 * reste comme elle est.
	 */
	public function testOnlyTheRowsWithoutListAreFilled(): void {

		foreach([
			'une espèce' => ['INSERT INTO `%s`.referencePlant (fqn, usageMushroom) VALUES (\'zz-morille\', 1)', ['zz-morille' => [7]], []],
			'un mot' => ['INSERT INTO `%s`.referencePlantTag (fqn, `usage`, name) VALUES (\'zz-rouge\', \'vegetable\', \'Rouge\')', [], ['zz-rouge' => [31, 12]]],
		] as $case => [$query, $plantIds, $tagIds]) {

			$this->onScratch(function(string $base) use($case, $query, $plantIds, $tagIds) {

				$this->seed($base);

				$script = require self::SCRIPT;
				$this->play($script);

				$this->exec('UPDATE `'.$base.'`.referencePlant SET productions = \'[4]\' WHERE fqn = \'raisin\'');
				$this->exec('UPDATE `'.$base.'`.referencePlantTag SET productions = \'[]\' WHERE fqn = \'pomme\'');

				$this->assertTrue($script->check(), $case.' : une liste changée depuis remet le script à jouer');

				$this->exec(sprintf($query, $base));

				$this->assertFalse($script->check(), $case.' inséré sans liste ne remet pas le script à jouer');

				$this->play($script);

				$this->assertEquals(array_replace(self::PLANT_IDS, ['raisin' => [4]], $plantIds), $this->readIds($base, 'referencePlant'), $case);
				$this->assertEquals(array_replace(self::TAG_IDS, ['pomme' => []], $tagIds), $this->readIds($base, 'referencePlantTag'), $case);
				$this->assertTrue($script->check(), $case.' : rattrapé, il laisse le script à jouer');

			});

		}

	}

	public function testABaseWithoutWhatItReadsHasNothingToPlay(): void {

		foreach([
			'sans le référentiel des ateliers' => ['DROP TABLE `%s`.referenceProduction'],
			'sans les deux tables' => ['DROP TABLE `%s`.referencePlant', 'DROP TABLE `%s`.referencePlantTag'],
			'sans les usages, retirés avant que la colonne soit posée' => [
				'ALTER TABLE `%s`.referencePlant DROP COLUMN '.implode(', DROP COLUMN ', self::USAGES),
				'ALTER TABLE `%s`.referencePlantTag DROP COLUMN `usage`',
			],
		] as $case => $queries) {

			$this->onScratch(function(string $base) use($case, $queries) {

				$this->seed($base);

				foreach($queries as $query) {
					$this->exec(sprintf($query, $base));
				}

				$columns = [$this->readColumns($base, 'referencePlant'), $this->readColumns($base, 'referencePlantTag')];
				$script = require self::SCRIPT;

				$this->assertTrue($script->check(), $case.' : le script reste à jouer');
				$this->assertEquals('', $this->play($script), $case);
				$this->assertEquals($columns, [$this->readColumns($base, 'referencePlant'), $this->readColumns($base, 'referencePlantTag')], $case.' : le script change une table');

			});

		}

	}

	/**
	 * Une table absente n'empêche pas l'autre de recevoir sa colonne.
	 */
	public function testEachTableIsPlayedOnItsOwn(): void {

		$this->onScratch(function(string $base) {

			$this->seed($base);
			$this->exec('DROP TABLE `'.$base.'`.referencePlant');

			$script = require self::SCRIPT;

			$this->assertFalse($script->check());
			$this->play($script);
			$this->assertEquals(self::TAG_IDS, $this->readIds($base, 'referencePlantTag'));
			$this->assertTrue($script->check());

		});

	}

	public function testTheListsOutliveTheUsages(): void {

		$this->onScratch(function(string $base) {

			$this->seed($base);

			$script = require self::SCRIPT;
			$this->play($script);

			$this->exec('ALTER TABLE `'.$base.'`.referencePlant DROP COLUMN '.implode(', DROP COLUMN ', self::USAGES));
			$this->exec('ALTER TABLE `'.$base.'`.referencePlantTag DROP COLUMN `usage`');

			$this->assertTrue($script->check(), 'les usages retirés, le script reste à jouer et arrête la mise en production');
			$this->play($script);
			$this->assertEquals(self::PLANT_IDS, $this->readIds($base, 'referencePlant'));
			$this->assertEquals(self::TAG_IDS, $this->readIds($base, 'referencePlantTag'));

		});

	}

	/* ------------------------------------------------------------------ le décor de ce fichier */

	/**
	 * La base jetable, créée vide, rattachée au package `user` le temps du cas, puis supprimée. Une base laissée par un cas
	 * interrompu est supprimée avant d'être recréée.
	 */
	private function onScratch(\Closure $test): void {

		$base = \user\User::model()->getDatabase().'_plant_productions';
		$packages = \Database::getPackages();

		$this->exec('DROP DATABASE IF EXISTS `'.$base.'`');
		$this->exec('CREATE DATABASE `'.$base.'`');

		try {

			\Database::setPackage('user', $base);
			\ModuleModel::resetDatabases();

			$test($base);

		} finally {

			\Database::setPackages($packages);
			\ModuleModel::resetDatabases();

			$this->exec('DROP DATABASE `'.$base.'`');

		}

	}

	/**
	 * Les tables d'avant le script, réduites aux colonnes qu'il lit et à celle qui suit la sienne. En SQL : aucun module ne
	 * lit cette base.
	 */
	private function seed(string $base): void {

		$this->exec('CREATE TABLE `'.$base.'`.referenceProduction (id INT UNSIGNED NOT NULL PRIMARY KEY, fqn VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL)');
		$this->exec('CREATE TABLE `'.$base.'`.referencePlant (fqn VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, '.implode(' TINYINT(1) NOT NULL DEFAULT 0, ', self::USAGES).' TINYINT(1) NOT NULL DEFAULT 0, status ENUM(\'active\', \'inactive\') NOT NULL DEFAULT \'active\')');
		$this->exec('CREATE TABLE `'.$base.'`.referencePlantTag (fqn VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, `usage` ENUM(\'vegetable\', \'fruit\', \'small-fruit\', \'flower\', \'aromatic\', \'mushroom\', \'field\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL, name VARCHAR(255) NOT NULL)');

		foreach(self::REFERENCE as $fqn => $id) {
			$this->exec('INSERT INTO `'.$base.'`.referenceProduction (id, fqn) VALUES ('.$id.', \''.$fqn.'\')');
		}

		foreach(self::PLANTS as $fqn => $usages) {
			$this->insertPlant($base, $fqn, $usages);
		}

		foreach(self::TAGS as $fqn => $usage) {
			$this->exec('INSERT INTO `'.$base.'`.referencePlantTag (fqn, `usage`, name) VALUES (\''.$fqn.'\', \''.$usage.'\', \''.$fqn.'\')');
		}

	}

	private function insertPlant(string $base, string $fqn, array $usages): void {
		$this->exec('INSERT INTO `'.$base.'`.referencePlant ('.implode(', ', ['fqn', ...$usages]).') VALUES (\''.$fqn.'\''.str_repeat(', 1', count($usages)).')');
	}

	/**
	 * Ce que `run()` imprime. Une exception passe au travers, sortie tamponnée refermée.
	 */
	private function play(\data\UpgradeLib $script): string {

		ob_start();

		try {
			$script->run();
		} finally {
			$output = (string)ob_get_clean();
		}

		return $output;

	}

	/**
	 * @return array<string, ?array> les ids de chaque ligne, par son fqn
	 */
	private function readIds(string $base, string $table): array {

		return array_map(
			fn(?string $productions): ?array => ($productions === NULL) ? NULL : json_decode($productions, TRUE),
			\reference\Plant::model()->pdo()->query('SELECT fqn, productions FROM `'.$base.'`.`'.$table.'` ORDER BY fqn')->fetchAll(\PDO::FETCH_KEY_PAIR)
		);

	}

	private function readUsages(string $base): array {

		return [
			\reference\Plant::model()->pdo()->query('SELECT fqn, '.implode(', ', self::USAGES).' FROM `'.$base.'`.referencePlant ORDER BY fqn')->fetchAll(\PDO::FETCH_ASSOC),
			\reference\Plant::model()->pdo()->query('SELECT fqn, `usage` FROM `'.$base.'`.referencePlantTag ORDER BY fqn')->fetchAll(\PDO::FETCH_KEY_PAIR),
		];

	}

	/**
	 * @return string[]
	 */
	private function readColumns(string $base, string $table): array {
		return \reference\Plant::model()->pdo()->query('SELECT COLUMN_NAME FROM information_schema.columns WHERE TABLE_SCHEMA = \''.$base.'\' AND TABLE_NAME = \''.$table.'\' ORDER BY ORDINAL_POSITION')->fetchAll(\PDO::FETCH_COLUMN);
	}

	private function exec(string $query): void {
		\reference\Plant::model()->pdo()->exec($query);
	}

}
?>

<?php
namespace structure;

/**
 * Les colonnes de la copie des ventes d'une ferme par un groupe quittent la base en deux scripts de `migration/` :
 * `2026-12-26-reseau-copie-des-ventes-defaut.php` donne une valeur par défaut à `shareSellingDuplicate`, sans quoi aucune
 * ligne ne s'ajoute une fois que le code ne l'écrit plus, puis `2026-12-26-reseau-copie-des-ventes-retrait.php`
 * retire les quatre colonnes. `contributesQuotation` se retire de `structureCommunity` et reste sur `structureAffiliation`,
 * où elle porte le réglage par lequel une ferme donne ses prix aux relevés.
 *
 * Le refus du second script sur un code qui déclare encore une colonne ne s'éprouve pas ici : le code du dépôt n'en déclare plus.
 *
 * Le cas joue sur une base jetable, créée puis supprimée par lui, où le package `user` est rattaché le temps du cas,
 * `getBases()` lisant sa base.
 *
 * Lancement : dev/test package=structure file=SellingDuplicateDropped
 */
class SellingDuplicateDroppedTest extends \Test {

	const SCRIPT_DEFAULT = LIME_DIRECTORY.'/migration/2026-12-26-reseau-copie-des-ventes-defaut.php';
	const SCRIPT_DROP = LIME_DIRECTORY.'/migration/2026-12-26-reseau-copie-des-ventes-retrait.php';

	const COLUMNS = [
		'structureCommunity' => ['shareSellingDuplicate', 'contributesQuotation', 'hasSellingDuplicate'],
		'structureAffiliation' => ['shareSellingDuplicate'],
	];

	public function testDefaultThenDropAndTheFarmChoiceRemains(): void {

		$base = \user\User::model()->getDatabase().'_selling_duplicate_dropped';
		$packages = \Database::getPackages();

		$this->exec('DROP DATABASE IF EXISTS `'.$base.'`');
		$this->exec('CREATE DATABASE `'.$base.'`');

		try {

			\Database::setPackage('user', $base);
			\ModuleModel::resetDatabases();

			$scriptDefault = require self::SCRIPT_DEFAULT;
			$scriptDrop = require self::SCRIPT_DROP;

			// L'état d'avant les scripts, en SQL : aucun module ne déclare plus les colonnes.
			$this->exec('CREATE TABLE `'.$base.'`.structureCommunity (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, shareProduction INT UNSIGNED NOT NULL, shareSellingDuplicate INT UNSIGNED NOT NULL, contributesQuotation TINYINT(1) NOT NULL DEFAULT 0, hasSellingDuplicate TINYINT(1) NOT NULL DEFAULT 0)');
			$this->exec('CREATE TABLE `'.$base.'`.structureAffiliation (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, contributesQuotation TINYINT(1) NOT NULL DEFAULT 1, shareSellingDuplicate INT UNSIGNED NOT NULL)');

			// Ce que le code écrit une fois les colonnes retirées des modules.
			$insertCommunity = 'INSERT INTO `'.$base.'`.structureCommunity (shareProduction) VALUES (1), (3)';
			$insertAffiliation = 'INSERT INTO `'.$base.'`.structureAffiliation (contributesQuotation) VALUES (0), (1), (1)';

			$this->assertFalse($scriptDefault->check(), 'aucune des deux colonnes n\'a de valeur par défaut, et le premier script se dit joué');
			$this->assertInsertRefused($insertCommunity, 'un groupe');
			$this->assertInsertRefused($insertAffiliation, 'un rattachement');

			$scriptDefault->run();

			$this->assertTrue($scriptDefault->check(), 'la valeur par défaut est posée, et le premier script se dit à jouer');

			$this->exec($insertCommunity);
			$this->exec($insertAffiliation);

			$this->assertEquals(0, $this->count('SELECT SUM(shareSellingDuplicate) FROM `'.$base.'`.structureCommunity'), 'la valeur par défaut d\'un groupe n\'est pas 0');
			$this->assertEquals(0, $this->count('SELECT SUM(shareSellingDuplicate) FROM `'.$base.'`.structureAffiliation'), 'la valeur par défaut d\'un rattachement n\'est pas 0');

			$this->assertFalse($scriptDrop->check(), 'les quatre colonnes sont là, et le second script se dit joué');

			$scriptDrop->run();

			$this->assertTrue($scriptDrop->check(), 'les colonnes sont retirées, et le script se dit à jouer');
			$this->assertDropped($base);

			$this->assertEquals(4, $this->count('SELECT SUM(shareProduction) FROM `'.$base.'`.structureCommunity'), 'les droits que les groupes demandent ont bougé');
			$this->assertEquals(2, $this->count('SELECT SUM(contributesQuotation) FROM `'.$base.'`.structureAffiliation'), 'le choix des fermes sur leurs prix a bougé');

			// La reprise après un ALTER tombé : une colonne reste seule, les autres sont parties.
			foreach(self::COLUMNS as $table => $columns) {

				foreach($columns as $column) {

					$this->exec('ALTER TABLE `'.$base.'`.`'.$table.'` ADD COLUMN `'.$column.'` INT UNSIGNED NOT NULL DEFAULT 0');
					$this->assertFalse($scriptDrop->check(), $table.'.'.$column.' reste seule, et le script se dit joué');

					$scriptDrop->run();

					$this->assertTrue($scriptDrop->check(), 'la reprise sur '.$table.'.'.$column.' laisse le script à jouer');

				}

			}

			// Un second passage des deux scripts ne trouve plus rien à faire et ne lève pas.
			$this->assertTrue($scriptDefault->check(), 'les colonnes sont retirées, et le premier script se dit à jouer');

			$scriptDefault->run();
			$scriptDrop->run();

			$this->assertDropped($base);
			$this->assertEquals(3, $this->count('SELECT COUNT(*) FROM `'.$base.'`.structureAffiliation'), 'le second passage a touché les rattachements');

		} finally {

			\Database::setPackages($packages);
			\ModuleModel::resetDatabases();

			$this->exec('DROP DATABASE `'.$base.'`');

		}

	}

	private function assertInsertRefused(string $query, string $label): void {

		try {
			$this->exec($query);
			$this->assertFail($label.' s\'ajoute sans valeur par défaut');
		} catch(\Exception $e) {
			$this->assertTrue(str_contains($e->getMessage(), 'shareSellingDuplicate'), 'le refus de '.$label.' vient d\'ailleurs : '.$e->getMessage());
		}

	}

	private function assertDropped(string $base): void {

		foreach(self::COLUMNS as $table => $columns) {

			foreach($columns as $column) {
				$this->assertFalse(\data\SchemaLib::hasColumn($base, $table, $column), $table.'.'.$column.' reste');
			}

		}

		$this->assertTrue(\data\SchemaLib::hasColumn($base, 'structureCommunity', 'shareProduction'), 'structureCommunity.shareProduction a disparu');
		$this->assertTrue(\data\SchemaLib::hasColumn($base, 'structureAffiliation', 'contributesQuotation'), 'structureAffiliation.contributesQuotation a disparu');

	}

	private function exec(string $query): void {
		Community::model()->pdo()->exec($query);
	}

	private function count(string $query): int {
		return (int)Community::model()->pdo()->selectUnique($query);
	}

}
?>

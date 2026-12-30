<?php
namespace amap;

/**
 * Le retrait `commercialisation/amap/migration/2026-12-29-amap-jour-unique-retrait.php` de `amapConfiguration.day`,
 * et la reprise `2026-12-28-amap-jours-de-distribution-reprise.php` qui le précède.
 *
 * Non éprouvé ici : le refus quand `amap\Configuration` déclare encore `day`, le module en place ne pouvant la
 * redéclarer le temps d'un cas.
 *
 * Le script change le schéma, qu'aucune transaction n'annule : chaque cas le joue sur une base jetable, où le
 * package `user` est rattaché le temps du cas, `getBases()` lisant sa base.
 *
 * Lancement : dev/test package=amap file=ConfigurationDayRetireScript
 */
class ConfigurationDayRetireScriptTest extends \Test {

	const COPY = LIME_DIRECTORY.'/commercialisation/amap/migration/2026-12-28-amap-jours-de-distribution-reprise.php';
	const RETIRE = LIME_DIRECTORY.'/commercialisation/amap/migration/2026-12-29-amap-jour-unique-retrait.php';

	/** Une liste que le bureau a changée depuis (mardi et vendredi, 18) ne revient pas au jour d'origine. */
	public function testRetireKeepsTheDays(): void {

		$this->onScratch(function(string $base) {

			$copy = require self::COPY;
			$retire = require self::RETIRE;

			$copy->run();

			$this->assertFalse($retire->check(), 'la colonne en base, le retrait reste à jouer');

			$retire->run();

			$this->assertFalse(\data\SchemaLib::hasColumn($base, 'amapConfiguration', 'day'), 'day reste en base');
			$this->assertEquals([1 => 1, 2 => 18, 3 => NULL], $this->readDays($base), 'chaque AMAP garde ses jours');
			$this->assertTrue($retire->check(), 'joué, le retrait se dit joué');

			// `data/upgrade` rappelle chaque script, le plus ancien compris
			$retire->run();
			$copy->run();

			$this->assertTrue($copy->check(), 'la reprise se dit jouée sans la colonne qu\'elle lisait');
			$this->assertEquals([1 => 1, 2 => 18, 3 => NULL], $this->readDays($base), 'rejoués, les deux scripts ne changent rien');

		});

	}

	public function testADayNotCopiedStopsTheRetire(): void {

		$this->onScratch(function(string $base) {

			$message = NULL;

			try {
				(require self::RETIRE)->run();
			} catch(\Exception $e) {
				$message = $e->getMessage();
			}

			$this->assertTrue($message !== NULL and str_contains($message, '2026-12-28-amap-jours-de-distribution-reprise'), 'le refus nomme le script à jouer d\'abord');
			$this->assertTrue(\data\SchemaLib::hasColumn($base, 'amapConfiguration', 'day'), 'rien n\'est retiré');

		});

	}

	/**
	 * La table d'avant le retrait, en SQL : `day` n'est plus dans le `.yml`.
	 */
	private function onScratch(\Closure $test): void {

		$base = \user\User::model()->getDatabase().'_day_retire';
		$packages = \Database::getPackages();

		$this->exec('DROP DATABASE IF EXISTS `'.$base.'`');
		$this->exec('CREATE DATABASE `'.$base.'`');

		try {

			$this->exec('CREATE TABLE `'.$base.'`.amapConfiguration (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, amap INT UNSIGNED NOT NULL, day ENUM(\'monday\', \'tuesday\', \'wednesday\', \'thursday\', \'friday\', \'saturday\', \'sunday\') DEFAULT NULL, days INT UNSIGNED DEFAULT NULL, UNIQUE KEY amap (amap))');
			$this->exec('INSERT INTO `'.$base.'`.amapConfiguration (id, amap, day, days) VALUES (1, 101, \'monday\', NULL), (2, 102, \'friday\', 18), (3, 103, NULL, NULL)');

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
	 * @return array<int, ?int>
	 */
	private function readDays(string $base): array {

		$days = [];

		foreach(Configuration::model()->pdo()->query('SELECT id, days FROM `'.$base.'`.amapConfiguration ORDER BY id') as $row) {
			$days[(int)$row['id']] = ($row['days'] === NULL) ? NULL : (int)$row['days'];
		}

		return $days;

	}

	private function exec(string $query): void {
		Configuration::model()->pdo()->exec($query);
	}

}
?>

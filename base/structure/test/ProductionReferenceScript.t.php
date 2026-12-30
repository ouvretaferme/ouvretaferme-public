<?php
namespace structure;

/**
 * Les deux scripts de `migration/` qui lisent le métier d'un atelier par `structureProduction.fqn` :
 * `2026-11-13-structure-default-logo-reprise.php`, qui dessine le logo par défaut, et
 * `2026-12-19-ateliers-structure-production.php`, qui traduit `fqn` en id du référentiel.
 *
 * `data/upgrade` rappelle leur `check()` sur toute base, du dump d'avant le référentiel à la base où `fqn` n'est plus :
 * chaque cas les joue sur l'un de ces états, dans une base jetable, créée puis supprimée par le cas, où le package `user`
 * est rattaché, `getBases()` lisant sa base.
 *
 * Lancement : dev/test package=structure file=ProductionReferenceScript
 */
class ProductionReferenceScriptTest extends \Test {

	const string LOGO = LIME_DIRECTORY.'/migration/2026-11-13-structure-default-logo-reprise.php';
	const string PRODUCTION = LIME_DIRECTORY.'/migration/2026-12-19-ateliers-structure-production.php';

	// Des ids dans un autre ordre que les ateliers : un dessin pris au premier id se verrait.
	const array REFERENCE = ['maraichage' => 7, 'ovin' => 3, 'grande-culture' => 5];

	const string INJECTION = 'x);url(//example.org';

	// Par id : le type, le type de groupe, puis les ateliers dans l'ordre où ils sont déclarés, avec leur état.
	const array SEED = [
		1 => ['producer', NULL, [['ovin', 'active'], ['maraichage', 'active']]],
		2 => ['producer', NULL, [['ovin', 'inactive'], ['grande-culture', 'active']]],
		3 => ['producer', NULL, []],
		4 => ['producer', NULL, [[self::INJECTION, 'active'], ['ovin', 'active']]],
		5 => ['shop', NULL, [['ovin', 'active']]],
		6 => ['amap', NULL, []],
		7 => ['community', 'network', []],
		8 => ['community', NULL, []],
		9 => ['producer', NULL, [["ovin\n", 'active']]],
	];

	const array LOGOS = [1 => 'ovin', 2 => 'grande-culture', 3 => 'none', 4 => 'none', 5 => 'shop', 6 => 'amap', 7 => 'network', 8 => 'none', 9 => 'none'];

	// Par atelier, dans l'ordre de SEED : celui dont le métier est inconnu reste vide.
	const array IDS = [1 => 3, 2 => 7, 3 => 3, 4 => 5, 5 => NULL, 6 => 3, 7 => 3, 8 => NULL];

	/**
	 * Une base neuve joue les scripts dans l'ordre de leur date : le logo avant la naissance du référentiel, sans une ligne.
	 */
	public function testANewBaseGoesThrough(): void {

		$this->onScratch(function(string $base) {

			$this->createTables($base);

			$this->assertTrue($this->isPlayed(self::LOGO), 'sans structure ni référentiel, le logo n\'a rien à reprendre');
			$this->play(self::LOGO);

			$this->createReference($base);

			$this->assertFalse($this->isPlayed(self::PRODUCTION), 'sans la colonne, le script des ateliers est à jouer');
			$this->play(self::PRODUCTION);

			$this->assertTrue($this->isPlayed(self::PRODUCTION), 'joué, le script des ateliers reste à jouer');
			$this->assertTrue($this->isPlayed(self::LOGO), 'le référentiel et la colonne posés, le logo est à rejouer');

		});

	}

	/**
	 * Une base neuve née d'un code qui ne déclare plus `fqn`, avant le référentiel.
	 */
	public function testANewBaseWithoutFqnGoesThrough(): void {

		$this->onScratch(function(string $base) {

			$this->createTables($base);
			$this->exec('ALTER TABLE `'.$base.'`.structureProduction ADD COLUMN production INT UNSIGNED NOT NULL, DROP COLUMN fqn');

			foreach([self::LOGO, self::PRODUCTION] as $script) {
				$this->assertTrue($this->isPlayed($script), basename($script).' est à jouer sur une base sans aucune ligne');
				$this->play($script);
			}

		});

	}

	public function testTheLogoIsDrawnBeforeTheReference(): void {

		$this->onScratch(function(string $base) {

			$this->createTables($base);
			$this->seed($base);

			$this->assertFalse($this->isPlayed(self::LOGO), 'aucun dessin n\'est posé');
			$this->play(self::LOGO);

			$this->assertEquals(self::LOGOS, $this->readLogos($base));
			$this->assertTrue($this->isPlayed(self::LOGO), 'joué, le script reste à jouer');

			$this->createReference($base);
			$this->assertTrue($this->isPlayed(self::LOGO), 'la naissance du référentiel change un dessin');

		});

	}

	/**
	 * Chaque état de la base une fois le référentiel né, jusqu'au retrait de `fqn` : le même dessin partout.
	 */
	public function testTheLogoFollowsTheProductionInEveryState(): void {

		foreach([
			'fqn seul' => [],
			'les deux colonnes' => [self::PRODUCTION],
			'fqn inconnu à côté d\'un id connu' => [self::PRODUCTION, 'UPDATE `%s`.structureProduction SET production = 3 WHERE structure = 4'],
			'fqn vide sur un atelier créé depuis' => [self::PRODUCTION, 'ALTER TABLE `%s`.structureProduction MODIFY fqn VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL', 'UPDATE `%s`.structureProduction SET fqn = NULL WHERE structure IN (1, 2)'],
			'fqn retiré' => [self::PRODUCTION, 'ALTER TABLE `%s`.structureProduction DROP COLUMN fqn'],
		] as $case => $steps) {

			$this->onScratch(function(string $base) use($case, $steps) {

				$this->createTables($base);
				$this->createReference($base);
				$this->seed($base);

				foreach($steps as $step) {
					($step === self::PRODUCTION) ? $this->play($step) : $this->exec(sprintf($step, $base));
				}

				$this->assertFalse($this->isPlayed(self::LOGO), $case.' : aucun dessin n\'est posé');
				$this->play(self::LOGO);

				$this->assertEquals(self::LOGOS, $this->readLogos($base), $case);
				$this->assertTrue($this->isPlayed(self::LOGO), $case.' : joué, le script reste à jouer');

				// Une seule structure dont le dessin a dérivé suffit, et se reprend
				$this->exec('UPDATE `'.$base.'`.structure SET defaultLogo = \'maraichage\' WHERE id = 2');
				$this->assertFalse($this->isPlayed(self::LOGO), $case.' : un dessin faux ne se voit pas');
				$this->play(self::LOGO);
				$this->assertEquals(self::LOGOS, $this->readLogos($base), $case.' : le dessin faux n\'est pas repris');

			});

		}

	}

	public function testTheLogoWaitsForItsColumn(): void {

		$this->onScratch(function(string $base) {

			$this->createTables($base);
			$this->exec('ALTER TABLE `'.$base.'`.structure DROP COLUMN defaultLogo');

			$this->assertFalse($this->isPlayed(self::LOGO), 'sans la colonne du dessin, la reprise se dit jouée');

		});

	}

	public function testTheProductionIsFilledUntilFqnLeaves(): void {

		$this->onScratch(function(string $base) {

			$this->createTables($base);
			$this->createReference($base);
			$this->seed($base);

			$this->play(self::PRODUCTION);
			$this->assertEquals(self::IDS, $this->readIds($base), 'les ids ne suivent pas les métiers');
			$this->assertTrue($this->isPlayed(self::PRODUCTION), 'un métier inconnu laisse le script à jouer');

			// L'ancien code crée un atelier sans id, le nouveau un atelier sans fqn
			$this->exec('ALTER TABLE `'.$base.'`.structureProduction MODIFY fqn VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL');
			$this->exec('INSERT INTO `'.$base.'`.structureProduction (id, structure, fqn, production, status) VALUES (9, 3, \'maraichage\', NULL, \'active\'), (10, 3, NULL, 5, \'active\')');

			$this->assertFalse($this->isPlayed(self::PRODUCTION), 'l\'atelier que l\'ancien code vient de créer ne se voit pas');
			$this->play(self::PRODUCTION);

			$expected = self::IDS + [9 => 7, 10 => 5];
			$this->assertEquals($expected, $this->readIds($base), 'l\'atelier de l\'ancien code n\'est pas rattrapé, ou celui du nouveau a changé');
			$this->assertTrue($this->isPlayed(self::PRODUCTION));

			$this->exec('ALTER TABLE `'.$base.'`.structureProduction DROP COLUMN fqn');

			$this->assertTrue($this->isPlayed(self::PRODUCTION), 'fqn retiré, le script est à jouer');
			$this->play(self::PRODUCTION);
			$this->assertEquals($expected, $this->readIds($base), 'fqn retiré, le script a changé des ids');

		});

	}

	/**
	 * La base jetable, créée vide, rattachée au package `user` le temps du cas, puis supprimée. Une base laissée par un cas
	 * interrompu est supprimée avant d'être recréée.
	 */
	private function onScratch(\Closure $test): void {

		$base = \user\User::model()->getDatabase().'_structure_production_scripts';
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
	 * Les tables d'avant le référentiel, réduites aux colonnes que les scripts lisent. En SQL : aucun module ne lit cette
	 * base, et `build()` refuse un métier inconnu.
	 */
	private function createTables(string $base): void {

		$this->exec('CREATE TABLE `'.$base.'`.structure (id INT UNSIGNED NOT NULL PRIMARY KEY, type ENUM(\'producer\', \'shop\', \'amap\', \'community\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL, communityType ENUM(\'education\', \'network\', \'accounting\') CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, defaultLogo VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'none\')');
		$this->exec('CREATE TABLE `'.$base.'`.structureProduction (id INT UNSIGNED NOT NULL PRIMARY KEY, structure INT UNSIGNED NOT NULL, fqn VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, status ENUM(\'active\', \'inactive\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL)');

	}

	private function createReference(string $base): void {

		$this->exec('CREATE TABLE `'.$base.'`.referenceProduction (id INT UNSIGNED NOT NULL PRIMARY KEY, fqn VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL)');

		foreach(self::REFERENCE as $fqn => $id) {
			$this->exec('INSERT INTO `'.$base.'`.referenceProduction (id, fqn) VALUES ('.$id.', \''.$fqn.'\')');
		}

	}

	private function seed(string $base): void {

		$production = 1;

		foreach(self::SEED as $id => [$type, $communityType, $productions]) {

			$this->exec('INSERT INTO `'.$base.'`.structure (id, type, communityType) VALUES ('.$id.', \''.$type.'\', '.(($communityType === NULL) ? 'NULL' : '\''.$communityType.'\'').')');

			foreach($productions as [$fqn, $status]) {
				$this->exec('INSERT INTO `'.$base.'`.structureProduction (id, structure, fqn, status) VALUES ('.$production++.', '.$id.', \''.$fqn.'\', \''.$status.'\')');
			}

		}

	}

	/**
	 * Ce que dit le passage suivant de `data/upgrade`, qui charge le script de nouveau.
	 */
	private function isPlayed(string $script): bool {
		return (require $script)->check();
	}

	private function play(string $script): void {
		(require $script)->run();
	}

	/**
	 * @return array<int, string>
	 */
	private function readLogos(string $base): array {
		return Structure::model()->pdo()->query('SELECT id, defaultLogo FROM `'.$base.'`.structure ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
	}

	/**
	 * @return array<int, ?int>
	 */
	private function readIds(string $base): array {
		return Structure::model()->pdo()->query('SELECT id, production FROM `'.$base.'`.structureProduction ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
	}

	private function exec(string $query): void {
		Structure::model()->pdo()->exec($query);
	}

}
?>

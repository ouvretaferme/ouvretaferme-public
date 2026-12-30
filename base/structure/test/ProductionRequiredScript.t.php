<?php
namespace structure;

/**
 * Le script `migration/2026-12-29-ateliers-structure-production-obligatoire.php`, qui rend l'id de chaque atelier
 * obligatoire et unique par structure, et `fqn` facultative.
 *
 * Il change le schéma, qu'aucune transaction n'annule : chaque cas le joue sur une base jetable, créée puis supprimée par
 * le cas, où les packages `user` et `structure` sont rattachés le temps du cas.
 *
 * Non éprouvé ici : l'atelier créé pendant que MySQL reconstruit la table, qui demande une seconde connexion.
 *
 * Lancement : dev/test package=structure file=ProductionRequiredScript
 */
class ProductionRequiredScriptTest extends \Test {

	const string SCRIPT = LIME_DIRECTORY.'/migration/2026-12-29-ateliers-structure-production-obligatoire.php';
	const string FORMER = LIME_DIRECTORY.'/migration/2026-12-19-ateliers-structure-production.php';

	// Structure, fqn, id du référentiel.
	const array ROWS = [
		1 => [FixtureLib::F1, 'maraichage', 1],
		2 => [FixtureLib::F1, 'ovin', 15],
		3 => [FixtureLib::F2, 'maraichage', 1],
	];

	public function testTheIdBecomesRequiredAndUnique(): void {

		$this->onScratch(function(string $base) {

			$this->assertFalse($this->isPlayed(self::SCRIPT), 'sur la table d\'avant, le script passe pour joué');

			$this->play(self::SCRIPT);

			$this->assertTrue($this->isPlayed(self::SCRIPT), 'joué, le script reste à jouer');
			$this->assertEquals(self::ROWS, $this->readRows($base), 'le script a changé un atelier');

			$this->assertRefused('Column \'production\' cannot be null', fn() => $this->insert($base, 12, 'vigne', NULL), 'un atelier sans id');
			$this->assertRefused('Duplicate entry', fn() => $this->insert($base, FixtureLib::F1, NULL, 15), 'un atelier que la structure porte déjà');
			$this->assertRefused('Duplicate entry', fn() => $this->insert($base, FixtureLib::F1, 'ovin', 8), 'l\'ancienne unicité, que le schéma déclare encore');

			// Le code en place écrit les deux, le suivant ne nommera plus `fqn`, y compris au deuxième atelier d'une structure.
			$this->insert($base, 12, 'vigne', 8);
			$this->insert($base, 13, NULL, 1);
			$this->insert($base, 13, NULL, 15);

			$this->assertEquals([...array_values(self::ROWS), [12, 'vigne', 8], [13, NULL, 1], [13, NULL, 15]], array_values($this->readRows($base)), 'un atelier que les deux codes créent manque');

			$schema = $this->describe($base);
			$this->play(self::SCRIPT);
			$this->assertEquals($schema, $this->describe($base), 'rejoué, le script change la table');

		});

	}

	/**
	 * `ModuleModel::handleException()` traduit le rang qui finit le nom de l'index en contrainte du schéma : un nom qui
	 * finirait par un rang que le schéma ne déclare pas lèverait un avertissement, qui casse la réponse d'un formulaire.
	 */
	public function testAnAtelierCreatedTwiceIsRefusedWithoutWarning(): void {

		$this->onScratch(function(string $base) {

			$this->play(self::SCRIPT);

			$eProduction = new Production([
				'structure' => new Structure(['id' => FixtureLib::F1]),
				'fqn' => 'ovin',
				'production' => new \reference\Production(['id' => 15]),
				'organic' => Production::NO,
			]);

			$warnings = [];
			$thrown = NULL;

			set_error_handler(function(int $level, string $message) use(&$warnings): bool {
				$warnings[] = $message;
				return TRUE;
			});

			try {
				Production::model()->insert($eProduction);
			} catch(\DuplicateException $e) {
				$thrown = $e;
			} finally {
				restore_error_handler();
			}

			$this->assertTrue($thrown !== NULL, 'le second envoi du même atelier passe');
			$this->assertTrue(str_contains($thrown?->getMessage() ?? '', 'structureProduction_unique_reference'), 'le refus ne vient pas de l\'index neuf, le cas ne prouve rien');
			$this->assertEquals([], $warnings);

		});

	}

	public function testABaseToRepairIsLeftUntouched(): void {

		foreach([
			'un atelier sans id' => [
				['UPDATE `%s`.structureProduction SET production = NULL WHERE id = 2'],
				'1 sans id (lignes 2).',
			],
			'un atelier en double' => [
				['UPDATE `%s`.structureProduction SET production = 1 WHERE id = 2'],
				'1 en double (structure '.FixtureLib::F1.' atelier 1).',
			],
			'les deux, deux ateliers sans id n\'étant pas un double' => [
				['UPDATE `%s`.structureProduction SET production = 1 WHERE id = 2', 'INSERT INTO `%s`.structureProduction (id, structure, fqn, organic) VALUES (4, '.FixtureLib::F2.', \'vigne\', \'no\'), (5, '.FixtureLib::F2.', \'ovin\', \'no\')'],
				'2 sans id (lignes 4, 5), 1 en double (structure '.FixtureLib::F1.' atelier 1).',
			],
		] as $case => [$queries, $expected]) {

			$this->onScratch(function(string $base) use($case, $queries, $expected) {

				foreach($queries as $query) {
					$this->exec(sprintf($query, $base));
				}

				$schema = $this->describe($base);

				$this->assertRefused('Rien n\'est changé, structureProduction porte des ateliers à corriger : '.$expected, fn() => $this->play(self::SCRIPT), $case);
				$this->assertEquals($schema, $this->describe($base), $case.' : la table a changé malgré le refus');
				$this->assertFalse($this->isPlayed(self::SCRIPT), $case.' : refusé, le script passe pour joué');

				$this->exec('UPDATE `'.$base.'`.structureProduction SET production = id + 100');
				$this->play(self::SCRIPT);
				$this->assertTrue($this->isPlayed(self::SCRIPT), $case.' : la base corrigée reste à jouer');

			});

		}

	}

	/**
	 * Chaque changement manque à son tour, les autres joués.
	 */
	public function testAHalfPlayedBaseIsFinished(): void {

		foreach([
			'fqn encore obligatoire' => 'MODIFY fqn VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
			'id encore facultatif' => 'MODIFY production INT UNSIGNED NULL',
			'sans la nouvelle unicité' => 'DROP INDEX structureProduction_unique_reference',
		] as $case => $change) {

			$this->onScratch(function(string $base) use($case, $change) {

				$this->play(self::SCRIPT);
				$schema = $this->describe($base);

				$this->exec('ALTER TABLE `'.$base.'`.structureProduction '.$change);

				$this->assertFalse($this->isPlayed(self::SCRIPT), $case.' : le script passe pour joué');
				$this->play(self::SCRIPT);
				$this->assertEquals($schema, $this->describe($base), $case.' : le script ne finit pas la table');

			});

		}

	}

	public function testABaseWithoutFqnIsPlayed(): void {

		foreach([
			'fqn retirée' => 'ALTER TABLE `%s`.structureProduction DROP INDEX structureProduction_unique_0, DROP COLUMN fqn',
			'sans la table' => 'DROP TABLE `%s`.structureProduction',
		] as $case => $query) {

			$this->onScratch(function(string $base) use($case, $query) {

				$this->exec(sprintf($query, $base));
				$schema = $this->describe($base);

				$this->assertTrue($this->isPlayed(self::SCRIPT), $case.' : le script reste à jouer');
				$this->play(self::SCRIPT);
				$this->assertEquals($schema, $this->describe($base), $case.' : le script change la base');

			});

		}

	}

	public function testTheScriptOfTheIdsComesFirst(): void {

		$this->onScratch(function(string $base) {

			$this->exec('ALTER TABLE `'.$base.'`.structureProduction DROP COLUMN production');

			$this->assertFalse($this->isPlayed(self::SCRIPT));
			$this->assertRefused('jouer d\'abord 2026-12-19-ateliers-structure-production', fn() => $this->play(self::SCRIPT), 'sans la colonne des ids');
			$this->assertFalse(\data\SchemaLib::isNullable($base, 'structureProduction', 'fqn'), 'la table a changé malgré le refus');

			$this->play(self::FORMER);
			$this->play(self::SCRIPT);

			$this->assertTrue($this->isPlayed(self::SCRIPT));
			$this->assertEquals(self::ROWS, $this->readRows($base));

			$schema = $this->describe($base);
			$this->assertTrue($this->isPlayed(self::FORMER), 'le script des ids redevient à jouer');
			$this->play(self::FORMER);
			$this->assertEquals($schema, $this->describe($base), 'le script des ids, rejoué, défait celui-ci');

		});

	}

	/**
	 * Une transaction ouverte ailleurs a lu la table : le script renonce au bout de son attente, sans rien changer à la
	 * table, puis se joue une fois la transaction finie. La session est sans mode strict et garde ses réglages.
	 */
	public function testAnOpenTransactionStopsTheScript(): void {

		$this->onScratch(function(string $base) {

			$database = \structure\Structure::model()->pdo();
			$mode = (string)$database->selectUnique('SELECT @@SESSION.sql_mode');
			$wait = (int)$database->selectUnique('SELECT @@SESSION.lock_wait_timeout');
			$readSession = fn() => [(string)$database->selectUnique('SELECT @@SESSION.sql_mode'), (int)$database->selectUnique('SELECT @@SESSION.lock_wait_timeout')];

			// Une seconde connexion, qui ne fait que lire.
			$holder = new \mysqli($database->getParam('host'), $database->getParam('login'), $database->getParam('password'), $base, (int)$database->getParam('port'));
			$holder->query('START TRANSACTION');
			$holder->query('SELECT id FROM `'.$base.'`.structureProduction')->free();

			$database->exec('SET SESSION sql_mode = \'NO_ENGINE_SUBSTITUTION\'');
			// Sans l'attente du script, le cas échouerait au bout de celle-ci au lieu de ne pas finir.
			$database->exec('SET SESSION lock_wait_timeout = 20');

			try {

				$schema = $this->describe($base);
				$start = hrtime(TRUE);

				$this->assertRefused('structureProduction n\'a pas changé : une transaction ouverte sur la table a fait attendre plus de 5 s. Relancer le script', fn() => $this->play(self::SCRIPT), 'une transaction ouverte');
				$this->assertTrue((hrtime(TRUE) - $start) / 1000000000 < 15, 'le script attend plus que son délai');
				$this->assertEquals($schema, $this->describe($base), 'arrêté, le script a changé la table');
				$this->assertFalse($this->isPlayed(self::SCRIPT), 'arrêté, le script passe pour joué');
				$this->assertEquals(['NO_ENGINE_SUBSTITUTION', 20], $readSession(), 'arrêté, le script ne rend pas à la session ses réglages');

				$holder->query('ROLLBACK');

				$this->play(self::SCRIPT);

				$this->assertTrue($this->isPlayed(self::SCRIPT), 'la transaction finie, le script reste à jouer');
				$this->assertEquals(['NO_ENGINE_SUBSTITUTION', 20], $readSession(), 'joué, le script ne rend pas à la session ses réglages');
				$this->assertEquals(self::ROWS, $this->readRows($base), 'le script a changé une ligne');

			} finally {

				// La base jetable ne se supprime pas tant qu'une transaction tient une de ses tables.
				$holder->close();

				$database->exec('SET SESSION sql_mode = '.$database->quote($mode));
				$database->exec('SET SESSION lock_wait_timeout = '.$wait);

			}

		});

	}

	private function assertRefused(string $expected, \Closure $write, string $case): void {

		$message = NULL;

		try {
			$write();
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertTrue($message !== NULL and str_contains($message, $expected), $case.' : « '.$expected.' » attendu, « '.($message ?? 'aucun refus').' » reçu');

	}

	/**
	 * La base porte le numéro du processus : deux passes simultanées ne se la suppriment pas.
	 */
	private function onScratch(\Closure $test): void {

		$common = \user\User::model()->getDatabase();
		$base = $common.'_production_required_'.getmypid();
		$packages = \Database::getPackages();

		\Database::addBase($base, \Database::getServerByBase($common));

		$this->exec('DROP DATABASE IF EXISTS `'.$base.'`');
		$this->exec('CREATE DATABASE `'.$base.'`');

		try {

			\Database::setPackage('user', $base);
			\Database::setPackage('structure', $base);
			\ModuleModel::resetDatabases();

			$this->seed($base);

			$test($base);

		} finally {

			\Database::setPackages($packages);
			\ModuleModel::resetDatabases();

			$this->exec('DROP DATABASE `'.$base.'`');

		}

	}

	/**
	 * La table d'avant le script, telle que la production la porte. En SQL : le module changera avant que ce test ne parte.
	 */
	private function seed(string $base): void {

		$this->exec('CREATE TABLE `'.$base.'`.referenceProduction (id INT UNSIGNED NOT NULL PRIMARY KEY, fqn VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL)');
		$this->exec('INSERT INTO `'.$base.'`.referenceProduction (id, fqn) VALUES (1, \'maraichage\'), (15, \'ovin\'), (8, \'vigne\')');

		$this->exec(
			'CREATE TABLE `'.$base.'`.structureProduction ('
			.'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, structure INT UNSIGNED NOT NULL,'
			.' fqn VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, production INT UNSIGNED DEFAULT NULL,'
			.' area FLOAT UNSIGNED DEFAULT NULL, areaGreenhouse INT UNSIGNED DEFAULT NULL,'
			.' mechanisation ENUM(\'manual\', \'walking-tractor\', \'tractor\') CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,'
			.' organic ENUM(\'no\', \'yes\', \'conversion\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL,'
			.' startedAt SMALLINT UNSIGNED DEFAULT NULL, description VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,'
			.' status ENUM(\'active\', \'inactive\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'active\','
			.' UNIQUE KEY structureProduction_unique_0 (structure, fqn))'
		);

		foreach(self::ROWS as [$structure, $fqn, $production]) {
			$this->insert($base, $structure, $fqn, $production);
		}

	}

	private function insert(string $base, int $structure, ?string $fqn, ?int $production): void {
		$this->exec('INSERT INTO `'.$base.'`.structureProduction (structure, fqn, production, organic) VALUES ('.$structure.', '.(($fqn === NULL) ? 'NULL' : '\''.$fqn.'\'').', '.($production ?? 'NULL').', \'no\')');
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
	 * @return array<int, array{int, ?string, int}>
	 */
	private function readRows(string $base): array {

		$rows = [];

		foreach(\user\User::model()->pdo()->query('SELECT id, structure, fqn, production FROM `'.$base.'`.structureProduction ORDER BY id') as $row) {
			$rows[(int)$row['id']] = [(int)$row['structure'], $row['fqn'], (int)$row['production']];
		}

		return $rows;

	}

	/**
	 * Les colonnes et les index de la base jetable, pour comparer avant et après.
	 */
	private function describe(string $base): array {

		return [
			\user\User::model()->pdo()->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.columns WHERE TABLE_SCHEMA = \''.$base.'\' ORDER BY TABLE_NAME, ORDINAL_POSITION')->fetchAll(\PDO::FETCH_NUM),
			\data\SchemaLib::getIndexes($base, 'structureProduction'),
		];

	}

	private function exec(string $query): void {
		\user\User::model()->pdo()->exec($query);
	}

}
?>

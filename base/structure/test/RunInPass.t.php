<?php
namespace structure;

/**
 * `StructureLib::runInPass()`, la garde des passes de nuit : ce qui lève à l'ouverture de la base ou dans la passe,
 * exception ou erreur de PHP, est journalisé sous le nom de la passe, la transaction restée ouverte est défaite, et la structure suivante
 * est traitée. Sans le retour en arrière, `MigrateLib::live()` ne migrerait plus aucune base et les écritures suivantes
 * resteraient dans une transaction que rien ne valide. Sous la transaction d'un appelant, l'exception lui remonte sans
 * rien défaire.
 *
 * Lancement : dev/test package=structure file=RunInPass
 */
class RunInPassTest extends \Test {

	private array $packages = [];

	public function init(): void {
		$this->packages = \Database::getPackages();
	}

	public function tearDown(): void {
		StructureLib::disconnectDatabase($this->packages);
	}

	public function testFailingStructureIsIsolated(): void {

		$this->checkIsolated(new \RuntimeException('panne du témoin'), 'RuntimeException: panne du témoin');

		$seen = [];

		$this->assertTrue(StructureLib::runInPass(StructureLib::getById(FixtureLib::F1), 'passe-temoin', function(Structure $eStructure) use(&$seen) {
			$seen[] = $eStructure['id'];
		}), 'la structure suivante est traitée');
		$this->assertEquals([FixtureLib::F1], $seen, 'la passe reçoit la structure ouverte');

	}

	/** Une valeur vide passée à un paramètre typé lève une erreur de PHP, qui n'est pas une exception. */
	public function testTypeErrorIsIsolatedLikeAnException(): void {
		$this->checkIsolated(new \TypeError('valeur vide du témoin'), 'TypeError: valeur vide du témoin');
	}

	private function checkIsolated(\Throwable $thrown, string $expected): void {

		$warnings = [];
		set_error_handler(function(int $level, string $message) use(&$warnings) {
			$warnings[] = [$level, $message];
			return TRUE;
		});

		try {

			$done = StructureLib::runInPass(StructureLib::getById(FixtureLib::F1), 'passe-temoin', function() use($thrown) {
				\bank\BankAccount::model()->beginTransaction();
				throw $thrown;
			});

		} catch(\Throwable $e) {
			$this->assertFail('ce que lève la passe sort de la garde : '.get_class($e).': '.$e->getMessage());
			return;
		} finally {
			restore_error_handler();
		}

		$this->assertFalse($done, 'la structure en panne est dite non traitée');
		$this->assertEquals([[E_USER_WARNING, 'passe-temoin: structure '.FixtureLib::F1.': '.$expected]], $warnings, 'la panne est journalisée sous le nom de la passe');
		$this->assertFalse(\bank\BankAccount::model()->inTransaction(), 'la transaction ouverte par la passe est défaite');

	}

	/**
	 * `runInStructurePass()` : l'élément en erreur est journalisé, celui d'après passe, et la connexion de départ est
	 * rendue après chacun, là où `runInPass()` laisse la sienne ouverte.
	 */
	public function testStructurePassGoesOnAndGivesTheConnectionBack(): void {

		$warnings = [];
		$done = [];
		$connected = [];

		set_error_handler(function(int $level, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {

			StructureLib::keepConnection(function() use(&$done, &$connected) {

				StructureLib::connectDatabase(StructureLib::getById(FixtureLib::F1));

				foreach([1, 2] as $element) {

					$done[$element] = StructureLib::runInStructurePass(StructureLib::getById(FixtureLib::F2), 'passe-temoin #'.$element, migrate: FALSE, closure: function() use($element, &$connected) {

						$connected[] = Structure::getConnected()['id'];

						if($element === 1) {
							throw new \TypeError('valeur vide du témoin');
						}

					});

					$connected[] = Structure::getConnected()['id'];

				}

			});

		} catch(\Throwable $e) {
			$this->assertFail('l\'erreur d\'un élément arrête la passe : '.get_class($e).': '.$e->getMessage());
			return;
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([1 => FALSE, 2 => TRUE], $done, 'l\'élément en erreur est dit non traité, le suivant est traité');
		$this->assertEquals([FixtureLib::F2, FixtureLib::F1, FixtureLib::F2, FixtureLib::F1], $connected, 'chaque élément s\'ouvre sous sa structure, puis la connexion de départ est rendue');
		$this->assertEquals(['passe-temoin #1: structure '.FixtureLib::F2.': TypeError: valeur vide du témoin'], $warnings, 'seul l\'élément en erreur est journalisé');

	}

	public function testCallerTransactionIsLeftToCaller(): void {

		$eStructure = StructureLib::getById(FixtureLib::F1);

		Structure::model()->beginTransaction();

		try {

			StructureLib::runInPass($eStructure, 'passe-temoin', function() {
				throw new \RuntimeException('panne du témoin');
			});

			$this->assertFail('sous la transaction d\'un appelant, l\'exception lui remonte');

		} catch(\RuntimeException $e) {

			$this->assertEquals('panne du témoin', $e->getMessage(), 'l\'exception de la passe remonte telle quelle');
			$this->assertTrue(Structure::model()->inTransaction(), 'la transaction de l\'appelant reste ouverte');

		} finally {
			Structure::model()->rollBack();
		}

	}

}
?>

<?php
namespace dev;

/**
 * Une connexion lève sur toute erreur de requête, quelles que soient ses options, et `exec()` rend un
 * nombre de lignes, celles d'une instruction qui rend des lignes comprises.
 *
 * Lancement : dev/test package=dev file=DatabaseExec
 */
class DatabaseExecTest extends \Test {

	public function testErrorModeIsForced(): void {

		$database = new \Database('user', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);

		$this->assertEquals(\PDO::ERRMODE_EXCEPTION, $database->getAttribute(\PDO::ATTR_ERRMODE));

	}

	public function testExecWithRowsReturnsACount(): void {

		$this->assertEquals(1, new \Database('user')->exec('SELECT 1', TRUE));

	}

	public function testFailureRaises(): void {

		$caught = NULL;

		try {
			new \Database('user')->exec('SELECT * FROM tableQuiNExistePas');
		} catch(\QueryDatabaseException $e) {
			$caught = $e;
		}

		$this->assertTrue($caught instanceof \QueryDatabaseException, 'une requête refusée lève');

	}

}
?>

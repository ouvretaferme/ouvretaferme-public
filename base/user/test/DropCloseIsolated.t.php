<?php
namespace user;

/**
 * `DropLib::closeExpiredCollection()`, la fermeture de nuit des comptes dont le délai est échu : un compte dont la
 * fermeture lève se journalise, sa transaction est défaite, et les comptes d'après se ferment quand même. Il garde sa
 * demande, que le passage suivant reprend. Sous la transaction d'un appelant, `DropCloseTest` tient que l'exception lui
 * remonte.
 *
 * Le compte en échec est tenu sous verrou par une seconde connexion, donc les deux comptes du cas sont validés en base,
 * puis retirés.
 *
 * Lancement : dev/test package=user file=DropCloseIsolated
 */
class DropCloseIsolatedTest extends \Test {

	private const string LAST_NAME = 'dropCloseIsolated';

	private \mysqli $mysqli;

	private \Collection $cUser;

	public function setUp(): void {

		// Un processus tué avant tearDown() laisse ses comptes
		$this->cleanUsers();

		$this->cUser = new \Collection([$this->createUser(), $this->createUser()]);

		$database = User::model()->pdo();

		$this->mysqli = new \mysqli($database->getParam('host'), $database->getParam('login'), $database->getParam('password'), User::model()->getDatabase(), (int)$database->getParam('port'));
		$this->mysqli->query('START TRANSACTION');
		$this->mysqli->query('UPDATE '.User::model()->getTable().' SET seen = seen + 1 WHERE id = '.$this->cUser[0]['id']);

	}

	public function tearDown(): void {

		$this->mysqli->close();

		User::model()->closeTestTransaction();
		$this->cleanUsers();

	}

	public function testFailingUserDoesNotStopTheNextOnes(): void {

		$warnings = $this->closeWithShortWait();

		$this->assertEquals(1, count($warnings), 'un avertissement, pour le compte tenu ailleurs : '.implode(' | ', $warnings));
		$this->assertTrue(str_starts_with($warnings[0] ?? '', 'Fermeture du compte #'.$this->cUser[0]['id'].':'), $warnings[0] ?? 'aucun');
		$this->assertFalse(User::model()->inTransaction(), 'la transaction du compte en échec est défaite');
		$this->assertEquals([User::ACTIVE, User::CLOSED], $this->getStatuses(), 'le compte d\'après est fermé');

		$this->mysqli->query('ROLLBACK');

		$this->assertEquals([], $this->closeWithShortWait(), 'le passage suivant ne lève plus');
		$this->assertEquals([User::CLOSED, User::CLOSED], $this->getStatuses(), 'et reprend le compte en échec');

	}

	/**
	 * @return string[] les avertissements levés
	 */
	private function closeWithShortWait(): array {

		$pdo = User::model()->pdo();
		$timeout = (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
			DropLib::closeExpiredCollection($this->cUser);
		} finally {
			restore_error_handler();
			$pdo->exec('SET SESSION innodb_lock_wait_timeout = '.$timeout);
		}

		return $warnings;

	}

	private function createUser(): User {

		// Ni UserLib::create() ni build() : un compte sans adresse ni structure, dont seule compte l'échéance passée, que le
		// délai de `requestClose()` pose autrement
		$eUser = new User([
			'firstName' => 'zzTest',
			'lastName' => self::LAST_NAME,
			'visibility' => User::PRIVATE,
			'deletedAt' => '2020-01-01 00:00:00'
		]);

		User::model()->insert($eUser);

		return $eUser;

	}

	private function getStatuses(): array {

		return User::model()
			->select(['id', 'status'])
			->whereId('IN', $this->cUser->getIds())
			->sort('id')
			->getColumn('status');

	}

	private function cleanUsers(): void {

		$ids = User::model()
			->whereFirstName('zzTest')
			->whereLastName(self::LAST_NAME)
			->getColumn('id');

		// Par leur identifiant : le nom n'a pas d'index, et la suppression verrouillerait tous les comptes
		if($ids !== []) {
			User::model()
				->whereId('IN', $ids)
				->delete();
		}

	}

}

<?php
namespace dev;

/**
 * Une connexion perdue lève la même exception à la lecture, à l'ouverture et à la fermeture d'une transaction qu'à
 * l'écriture (`DatabaseExec`), et se rouvre. L'interblocage d'une lecture verrouillante est dans `TransactionAborted`,
 * qui sait en provoquer un vrai. Toute autre erreur d'une lecture garde l'exception de PDO, que ses appelants lisent par
 * `errorInfo`.
 *
 * Chaque cas joue sur des lignes de la file qu'il écrit et retire, et sur des connexions à lui : un verrou et une
 * transaction perdue ne se voient que d'une autre connexion. Ceux qui éprouvent `ModuleModel` perdent celle du
 * cadriciel, qui se rouvre.
 *
 * Lancement : dev/test package=dev file=DatabaseFailure
 */
class DatabaseFailureTest extends \Test {

	/** Des entiers nus : `reference` ne porte aucune clé étrangère. */
	const REFERENCES = [999999961, 999999962];

	const ACTION = 'dev.test.databaseFailure';

	const LOCK_WAIT_TIMEOUT = 1205;
	const SYNTAX_ERROR = 1064;

	public function setUp(): void {
		$this->clean();
	}

	public function finalize(): void {
		$this->clean();
	}

	private function clean(): void {

		foreach(
			\queue\Task::model()
				->select(['id'])
				->whereAction(self::ACTION)
				->getCollection()
			as $eTask
		) {
			\queue\TaskLib::delete($eTask);
		}

	}

	/** @return int[] Les ids des tâches, dans l'ordre de `REFERENCES`. */
	private function push(): array {

		foreach(self::REFERENCES as $reference) {

			\queue\TaskLib::upsert(new \queue\Task([
				'reference' => $reference,
				'action' => self::ACTION,
				'element' => NULL,
				'payload' => [],
				'status' => \queue\Task::PENDING,
				'tries' => 0,
				'runAt' => \queue\Task::model()->getDefaultValue('runAt')
			]));

		}

		return \queue\Task::model()
			->whereAction(self::ACTION)
			->sort(['reference' => SORT_ASC])
			->getColumn('id');

	}

	public function testALostConnectionIsReopened(): void {

		$database = new \Database('queue');
		$this->kill($database);

		$caught = $this->catchRead($database);

		$this->assertTrue($caught instanceof \LostServerException, $caught === NULL ? 'la connexion tuée lit encore' : get_class($caught));
		$this->assertTrue($caught?->getPrevious() instanceof \PDOException, 'la cause se perd');

		$this->assertEquals(1, (int)$database->selectUnique('SELECT 1'), 'la lecture suivante passe');

	}

	/** La connexion neuve n'a pas la transaction : rien ne s'y lit ni ne s'y écrit avant l'annulation. */
	public function testATransactionLostByAReadRefusesWhatFollows(): void {

		[$id] = $this->push();

		$database = new \Database('queue');
		$database->beginTransaction();
		$this->writeTries($database, $id, 5);

		$this->kill($database);

		$caught = $this->catchRead($database);
		$this->assertTrue($caught instanceof \LostServerException, $caught === NULL ? 'la connexion tuée lit encore' : get_class($caught));

		$this->assertRefusedUntilRollBack($database, $id);

	}

	/** Le serveur ne répond pas encore quand la lecture trouve la connexion perdue : elle se rouvre dès qu'il revient. */
	public function testAConnectionIsReopenedOnceTheServerIsBack(): void {

		$gestures = [
			'une lecture' => fn(\Database $database) => $database->selectUnique('SELECT 1') === 1,
			'une écriture' => fn(\Database $database) => $database->exec('DO 1') === 0,
			'une transaction' => fn(\Database $database) => ($database->beginTransaction() and $database->rollBack()),
			'une requête sans select()' => fn(\Database $database) => (int)$database->query('SELECT 1')->fetchColumn() === 1,
			'une valeur citée' => fn(\Database $database) => $database->quote('a') === '\'a\'',
		];

		foreach($gestures as $label => $gesture) {

			$database = new \Database('queue');
			$this->kill($database);

			$this->withoutServer(function() use($database) {

				foreach(['la première lecture', 'la lecture suivante'] as $read) {
					$caught = $this->catchRead($database);
					$this->assertTrue($caught instanceof \ConnectionDatabaseException, $read.' dit que le serveur ne répond pas, au lieu de '.($caught === NULL ? 'rien' : get_class($caught)));
				}

			});

			$this->assertTrue($gesture($database), $label.' passe, le serveur revenu');

		}

	}

	/** Perdue sans avoir pu se rouvrir, la transaction ne laisse pas la suite partir hors d'elle, le serveur revenu. */
	public function testATransactionLostWithTheServerRefusesWhatFollows(): void {

		[$id] = $this->push();

		$database = new \Database('queue');
		$database->beginTransaction();
		$this->writeTries($database, $id, 5);

		$this->kill($database);

		$this->withoutServer(function() use($database) {
			$caught = $this->catchRead($database);
			$this->assertTrue($caught instanceof \ConnectionDatabaseException, $caught === NULL ? 'la connexion tuée lit encore' : get_class($caught));
		});

		$this->assertRefusedUntilRollBack($database, $id);

	}

	/** Perdue à sa fermeture, la transaction n'attend plus de rollBack() : la pile de l'appelant est déjà vide. */
	public function testAConnectionLostWhileATransactionCloses(): void {

		$gestures = [
			'la validation' => fn(\Database $database) => $database->commit(),
			'l\'annulation' => fn(\Database $database) => $database->rollBack(),
		];

		[$id] = $this->push();

		foreach($gestures as $label => $gesture) {

			$database = new \Database('queue');
			$database->beginTransaction();
			$this->writeTries($database, $id, 5);

			$this->kill($database);

			$caught = $this->catchFailure(fn() => $gesture($database));

			$this->assertTrue($caught instanceof \LostServerException, $label.' dit la connexion perdue, au lieu de '.($caught === NULL ? 'passer' : get_class($caught)));
			$this->assertEquals(0, $this->readTries($database, $id), 'la connexion lit de nouveau après '.$label.', et rien du geste n\'est écrit');

		}

	}

	/** Une ouverture qui a levé ne laisse pas une transaction que l'appelant croirait ouverte. */
	public function testAConnectionLostWhileATransactionOpens(): void {

		$mTask = \queue\Task::model();

		$this->kill($mTask->pdo());

		$caught = $this->catchFailure(fn() => $mTask->beginTransaction());

		$this->assertTrue($caught instanceof \LostServerException, 'l\'ouverture dit la connexion perdue, au lieu de '.($caught === NULL ? 'passer' : get_class($caught)));
		$this->assertEquals(FALSE, $mTask->inTransaction(), 'aucune transaction n\'est comptée');

		$caught = $this->catchFailure(fn() => $mTask->rollBack());

		$this->assertEquals(NULL, $caught, 'l\'annulation de l\'appelant ne masque pas la cause');

		$mTask->beginTransaction();

		$this->assertTrue($mTask->pdo()->inTransaction(), 'le geste suivant ouvre la sienne');

		$mTask->rollBack();

	}

	/** Seul un interblocage se rejoue : perdue à la validation, la connexion ne dit pas si le geste est écrit. */
	public function testAConnectionLostInAPlayedGestureIsNotReplayed(): void {

		$mTask = \queue\Task::model();

		foreach(['avant une écriture' => TRUE, 'avant la validation' => FALSE] as $label => $isWriting) {

			$this->clean();
			[$first, $second] = $this->push();

			$attempts = 0;

			// Hors de la fonction fléchée, qui prendrait $attempts par valeur
			$write = function() use($mTask, $first, $second, $isWriting, &$attempts) {

				$attempts++;

				$mTask->whereId($first)->update(['tries' => 5]);

				$this->kill($mTask->pdo());

				if($isWriting) {
					$mTask->whereId($second)->update(['tries' => 5]);
				}

			};

			$caught = $this->catchFailure(fn() => $mTask->playTransaction($write));

			$this->assertTrue($caught instanceof \LostServerException, $label.', la perte sort, au lieu de '.($caught === NULL ? 'rien' : get_class($caught)));
			$this->assertEquals(1, $attempts, $label.', le geste ne se rejoue pas');
			$this->assertFalse($mTask->inTransaction(), $label.', la pile est vide');
			$this->assertEquals([0, 0], $mTask->whereId('IN', [$first, $second])->getColumn('tries'), $label.', la connexion rouverte lit de nouveau, et rien n\'est écrit');

		}

	}

	/** Une attente dépassée ne défait que l'instruction : la transaction continue, et l'exception est celle de PDO. */
	public function testALockWaitTimeoutKeepsThePdoException(): void {

		[$first, $second] = $this->push();

		$holder = new \Database('queue');
		$holder->beginTransaction();
		$this->writeTries($holder, $second, 5);

		$database = new \Database('queue');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');
		$database->beginTransaction();
		$this->writeTries($database, $first, 5);

		$caught = $this->catchRead($database, 'SELECT id FROM '.$this->getTable().' WHERE id = '.$second.' FOR UPDATE');

		$this->assertTrue($caught instanceof \PDOException, $caught === NULL ? 'la ligne tenue ailleurs se lit' : get_class($caught));
		$this->assertEquals(self::LOCK_WAIT_TIMEOUT, $caught?->errorInfo[1] ?? NULL);

		$this->assertEquals(5, $this->readTries($database, $first), 'la transaction porte encore ce qu\'elle a écrit');

		$database->rollBack();
		$holder->rollBack();

	}

	public function testASyntaxErrorKeepsThePdoException(): void {

		$caught = $this->catchRead(new \Database('queue'), 'SELEC 1');

		$this->assertTrue($caught instanceof \PDOException, $caught === NULL ? 'la requête fautive passe' : get_class($caught));
		$this->assertEquals(self::SYNTAX_ERROR, $caught?->errorInfo[1] ?? NULL);

	}

	private function assertRefusedUntilRollBack(\Database $database, int $id): void {

		$caught = $this->catchRead($database);
		$this->assertTrue($caught instanceof \TransactionAbortedException, 'la lecture suivante est refusée, au lieu de '.($caught === NULL ? 'passer' : get_class($caught)));

		$caught = $this->catchFailure(fn() => $this->writeTries($database, $id, 9));

		$this->assertTrue($caught instanceof \TransactionAbortedException, 'l\'écriture suivante est refusée, au lieu de '.($caught === NULL ? 'passer' : get_class($caught)));

		$this->assertTrue($database->rollBack(), 'l\'annulation passe');
		$this->assertEquals(0, $this->readTries($database, $id), 'la connexion lit de nouveau, et rien du geste n\'est écrit');

	}

	/** Ferme la connexion comme le ferait MySQL en s'arrêtant : l'instruction qui suit la trouve perdue. */
	private function kill(\Database $database): void {

		$connection = (int)$database->selectUnique('SELECT CONNECTION_ID()');

		$killer = new \Database('queue');
		$killer->exec('KILL '.$connection);

		// KILL rend la main avant que MySQL ait défait la transaction et fermé la connexion
		$deadline = microtime(TRUE) + 10;

		while(
			(int)$killer->selectUnique('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = '.$connection) > 0 and
			microtime(TRUE) < $deadline
		) {
			usleep(20000);
		}

	}

	/** Joue `$run` comme si MySQL était arrêté : le serveur de la file se résout vers un hôte qui n'existe pas. */
	/** Un geste dont la validation a échoué ne laisse rien à jouer à la transaction suivante. */
	public function testAFailedCommitDropsWhatWaitedForIt(): void {

		$mTask = \queue\Task::model();
		$played = [];

		$mTask->beginTransaction();
		$mTask->afterCommit(NULL, function() use(&$played) {
			$played[] = 'perdue';
		});

		$this->kill($mTask->pdo());

		$caught = $this->catchFailure(fn() => $mTask->commit());

		$this->assertTrue($caught instanceof \LostServerException, 'la validation dit la connexion perdue, au lieu de '.($caught === NULL ? 'passer' : get_class($caught)));

		$mTask->rollBack();

		$mTask->beginTransaction();
		$mTask->afterCommit(NULL, function() use(&$played) {
			$played[] = 'suivante';
		});
		$mTask->commit();

		$this->assertEquals(['suivante'], $played, 'seul joue ce qui attendait la transaction validée');

	}

	private function withoutServer(\Closure $run): void {

		$server = \Database::SERVER('queue');

		\Database::addServer(['host' => 'dev-database-failure.invalid'] + $server);

		try {
			$run();
		} finally {
			\Database::addServer($server);
		}

	}

	private function catchRead(\Database $database, string $sql = 'SELECT 1'): ?\Throwable {
		return $this->catchFailure(fn() => $database->select($sql)->closeCursor());
	}

	private function catchFailure(\Closure $gesture): ?\Throwable {

		try {
			$gesture();
			return NULL;
		} catch(\Throwable $e) {
			return $e;
		}

	}

	private function getTable(): string {
		return '`'.\queue\Task::model()->getDatabase().'`.`'.\queue\Task::model()->getTable().'`';
	}

	private function writeTries(\Database $database, int $id, int $tries): void {
		// Sans TaskLib ni build() : seule compte la ligne que la connexion du cas écrit, et `tries` n'a aucune règle
		// que build() vérifierait.
		$database->exec('UPDATE '.$this->getTable().' SET tries = '.$tries.' WHERE id = '.$id);
	}

	private function readTries(\Database $database, int $id): int {
		return (int)$database->selectUnique('SELECT tries FROM '.$this->getTable().' WHERE id = '.$id);
	}

}
?>

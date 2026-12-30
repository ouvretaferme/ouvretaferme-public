<?php
namespace dev;

/**
 * `ModuleModel::reloadForUpdate()` : les propriétés nommées relues sur la dernière version validée et reportées
 * sur l'élément, le verrou réellement pris, la ligne disparue, et les refus. `lockForUpdate()` de même, pour le
 * verrou seul.
 *
 * La file vit dans la base commune et le verrou exige une transaction qui reste ouverte pendant qu'une seconde
 * connexion lit ou écrit : le test nettoie lui-même ses tâches, comme `RowLock`.
 *
 * Lancement : dev/test package=dev file=ReloadForUpdate
 */
class ReloadForUpdateTest extends \Test {

	/** Un entier nu : `reference` ne porte aucune clé étrangère. */
	const REFERENCE = 999999997;

	const ACTION = 'dev.test.reloadForUpdate';

	/** Le code MySQL de « Lock wait timeout exceeded ». */
	const LOCK_WAIT_TIMEOUT = 1205;

	public function setUp(): void {
		$this->clean();
	}

	public function finalize(): void {
		$this->clean();
	}

	protected function clean(): void {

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

	protected function push(): \queue\Task {

		\queue\TaskLib::upsert(new \queue\Task([
			'reference' => self::REFERENCE,
			'action' => self::ACTION,
			'element' => NULL,
			'payload' => [],
			'status' => \queue\Task::PENDING,
			'tries' => 0,
			'runAt' => \queue\Task::model()->getDefaultValue('runAt')
		]));

		return \queue\Task::model()
			->select(['id', 'status', 'tries', 'reference'])
			->whereAction(self::ACTION)
			->get();

	}

	/** Une seconde connexion, en autocommit : ce qu'elle écrit est validé quand l'appel rend la main. */
	protected function writeConcurrently(\queue\Task $eTask, int $tries): void {

		$mTask = \queue\Task::model();

		$database = new \Database('queue');
		$database->exec('UPDATE `'.$mTask->getDatabase().'`.`'.$mTask->getTable().'` SET tries = '.$tries.' WHERE id = '.(int)$eTask['id']);

	}

	/** Le code d'erreur MySQL qu'une connexion neuve rencontre en demandant la même ligne, ou NULL si elle l'obtient. */
	protected function readConcurrently(\queue\Task $eTask): ?int {

		$mTask = \queue\Task::model();

		$database = new \Database('queue');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');
		$database->beginTransaction();

		try {

			$rs = $database->select('SELECT id FROM `'.$mTask->getDatabase().'`.`'.$mTask->getTable().'` WHERE id = '.(int)$eTask['id'].' FOR UPDATE');
			$rs->closeCursor();

			return NULL;

		} catch(\PDOException $e) {

			return (int)($e->errorInfo[1] ?? 0);

		} finally {

			$database->rollBack();

		}

	}

	/** La valeur qu'une autre connexion a validée après la première lecture arrive sur l'élément, le reste n'y bouge pas. */
	public function testReloadsNamedProperties(): void {

		$eTask = $this->push();
		$eTask['reference'] = 1;

		$this->writeConcurrently($eTask, 3);

		\queue\Task::model()->beginTransaction();

			$found = \queue\Task::model()->reloadForUpdate($eTask, ['tries']);

			$this->assertTrue($found, 'ligne trouvée');
			$this->assertEquals(3, $eTask['tries'], 'la valeur validée par l\'autre connexion');
			$this->assertEquals(1, $eTask['reference'], 'une propriété non nommée reste telle que l\'appelant l\'a posée');
			$this->assertEquals(\queue\Task::PENDING, $eTask['status'], 'une propriété non nommée reste lue');

			$this->assertEquals(self::LOCK_WAIT_TIMEOUT, $this->readConcurrently($eTask), 'la ligne est tenue jusqu\'à la fin de la transaction');

		\queue\Task::model()->rollBack();

		$this->assertEquals(NULL, $this->readConcurrently($eTask), 'le verrou relâché, la même lecture passe');

	}

	public function testMissingRowLeavesElement(): void {

		$eTask = new \queue\Task(['id' => -1, 'tries' => 7]);

		\queue\Task::model()->beginTransaction();

			$found = \queue\Task::model()->reloadForUpdate($eTask, ['tries']);

		\queue\Task::model()->rollBack();

		$this->assertTrue($found === FALSE, 'ligne absente');
		$this->assertEquals(7, $eTask['tries'], 'élément intact');

	}

	/** Le verrou seul : la ligne est tenue, et rien d'elle n'est relu sur l'élément. */
	public function testLocksWithoutReading(): void {

		$eTask = $this->push();

		$this->writeConcurrently($eTask, 3);

		\queue\Task::model()->beginTransaction();

			$found = \queue\Task::model()->lockForUpdate($eTask);

			$this->assertTrue($found, 'ligne trouvée');
			$this->assertEquals(0, $eTask['tries'], 'rien n\'est relu sur l\'élément');
			$this->assertEquals(self::LOCK_WAIT_TIMEOUT, $this->readConcurrently($eTask), 'la ligne est tenue jusqu\'à la fin de la transaction');

		\queue\Task::model()->rollBack();

		$this->assertEquals(NULL, $this->readConcurrently($eTask), 'le verrou relâché, la même lecture passe');

	}

	public function testLockMissingRow(): void {

		\queue\Task::model()->beginTransaction();

			$found = \queue\Task::model()->lockForUpdate(new \queue\Task(['id' => -1]));

		\queue\Task::model()->rollBack();

		$this->assertTrue($found === FALSE, 'ligne absente');

	}

	public function testRefusals(): void {

		$eTask = $this->push();

		foreach([
			'outside a transaction' => fn() => \queue\Task::model()->reloadForUpdate($eTask, ['tries']),
			'an element of' => fn() => \queue\Task::model()->reloadForUpdate(new \user\User(['id' => 1]), ['email']),
			'without properties' => fn() => \queue\Task::model()->reloadForUpdate($eTask, []),
			'an empty element' => fn() => \queue\Task::model()->reloadForUpdate(new \queue\Task(), ['tries']),
			'lock outside a transaction' => fn() => \queue\Task::model()->lockForUpdate($eTask),
			'lock an element of' => fn() => \queue\Task::model()->lockForUpdate(new \user\User(['id' => 1])),
			'lock an empty element' => fn() => \queue\Task::model()->lockForUpdate(new \queue\Task()),
		] as $label => $call) {

			$expected = str_replace('lock ', '', $label);
			$inTransaction = ($expected !== 'outside a transaction');

			if($inTransaction) {
				\queue\Task::model()->beginTransaction();
			}

			try {
				$call();
				$this->assertFail('doit lever : '.$expected);
			} catch(\Exception $e) {
				$this->assertTrue(str_contains($e->getMessage(), $expected), $expected.' : '.$e->getMessage());
			} finally {
				if($inTransaction) {
					\queue\Task::model()->rollBack();
				}
			}

		}

	}

}

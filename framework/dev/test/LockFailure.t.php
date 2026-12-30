<?php
namespace dev;

require_once __DIR__.'/RowLockFixture.php';

/**
 * `ModuleModel::isLockFailure()` reconnait une attente de verrou dépassée, que l'ORM lève sous une classe qui dépend du
 * geste : chaque geste attend ici pour de vrai la ligne qu'une seconde connexion tient. Le vrai interblocage est dans
 * `PlayTransaction`.
 *
 * Lancement : dev/test package=dev file=LockFailure
 */
class LockFailureTest extends TransactionTest {

	const ACTION = 'dev.test.lockFailure';

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	public function testATimedOutWaitIsRecognisedOnEveryGesture(): void {

		$mTask = \queue\Task::model();

		[$holder, $id] = RowLockFixture::hold(self::ACTION);

		$gestures = [
			'get()' => ['PDOException', fn() => $mTask->select(['tries'])->whereId($id)->option('for-update')->get()],
			'getForUpdate()' => ['PDOException', fn() => $mTask->select(['tries'])->whereId($id)->getForUpdate()],
			'reloadForUpdate()' => ['PDOException', fn() => $mTask->reloadForUpdate(new \queue\Task(['id' => $id]), ['tries'])],
			'insert()' => ['ModuleException', fn() => $this->insert($id)],
			'update()' => ['ModuleException', fn() => $mTask->whereId($id)->update(['tries' => 1])],
			'delete()' => ['ModuleException', fn() => $mTask->whereId($id)->delete()],
			'exec()' => ['QueryDatabaseException', fn() => $mTask->pdo()->exec('UPDATE '.$this->getTable().' SET tries = 1 WHERE id = '.$id)],
		];

		// openTestTransaction() repose la sienne au cas suivant
		$mTask->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');

		$mTask->beginTransaction();

		foreach($gestures as $label => [$class, $gesture]) {

			$caught = $this->catchFailure($gesture);

			$this->assertEquals($class, $caught === NULL ? 'rien' : get_class($caught), $label.' : la classe sous laquelle l\'attente sort');
			$this->assertTrue($caught !== NULL and \ModuleModel::isLockFailure($caught), $label.' : attente dépassée reconnue');

		}

		$mTask->rollBack();
		$holder->rollBack();

	}

	/** Un autre refus de MySQL sous chacune des mêmes classes, puis le même nombre sous une exception qui ne vient pas de la base. */
	public function testAnotherFailureIsNotALock(): void {

		$mTask = \queue\Task::model();
		$id = (int)RowLockFixture::push(self::ACTION)['id'];

		$gestures = [
			'une clé en double par insert()' => ['DuplicateException', fn() => $this->insert($id)],
			'une clé en double par exec()' => ['QueryDatabaseException', fn() => $mTask->pdo()->exec('INSERT INTO '.$this->getTable().' SELECT * FROM '.$this->getTable().' WHERE id = '.$id)],
			'une lecture à la syntaxe fautive' => ['PDOException', fn() => $mTask->select(['tries'])->where('id = = '.$id)->get()],
			'une écriture à la syntaxe fautive' => ['ModuleException', fn() => $mTask->where('id = = '.$id)->update(['tries' => 1])],
			'une exception de PDO sans code de MySQL' => ['PDOException', fn() => throw new \PDOException('voulue')],
			'une exception du code' => ['Exception', fn() => throw new \Exception('voulue', 1205)],
		];

		foreach($gestures as $label => [$class, $gesture]) {

			$caught = $this->catchFailure($gesture);

			$this->assertEquals($class, $caught === NULL ? 'rien' : get_class($caught), $label);
			$this->assertFalse($caught === NULL or \ModuleModel::isLockFailure($caught), $label.' : aucun verrou');

		}

	}

	/** Sans TaskLib : son identifiant est posé, celui d'une tâche qui existe déjà. */
	private function insert(int $id): void {

		$eTask = new \queue\Task(['id' => $id, 'reference' => RowLockFixture::REFERENCE, 'action' => self::ACTION, 'element' => NULL, 'payload' => []]);

		\queue\Task::model()->insert($eTask);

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
		return \queue\Task::model()->getDatabase().'.'.\queue\Task::model()->getTable();
	}

}
?>

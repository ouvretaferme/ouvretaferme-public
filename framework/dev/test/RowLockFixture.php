<?php
namespace dev;

/** Le décor des tests de verrou : une tâche de la file, celle qu'une autre connexion tient, et le refus de son verrou. */
class RowLockFixture {

	/** Un entier nu : `reference` ne porte aucune clé étrangère. */
	const REFERENCE = 999999987;

	const ACTION = 'dev.test.rowLockInTest';

	public static function push(string $action): \queue\Task {

		\queue\TaskLib::upsert(new \queue\Task([
			'reference' => self::REFERENCE,
			'action' => $action,
			'element' => NULL,
			'payload' => [],
			'status' => \queue\Task::PENDING,
			'tries' => 0,
			'runAt' => \queue\Task::model()->getDefaultValue('runAt')
		]));

		// La dernière : une tâche de la même action, laissée par un test tué, ne tient aucun verrou
		return \queue\Task::model()
			->select(['id'])
			->whereAction($action)
			->sort(['id' => SORT_DESC])
			->get();

	}

	/**
	 * Une tâche qu'une autre connexion insère sans la valider : personne d'autre ne la voit, et qui demande sa ligne attend.
	 * Le `rollBack()` de cette connexion la rend et la retire.
	 *
	 * @return array{\Database, int} La connexion et l'identifiant de la tâche
	 */
	public static function hold(string $action): array {

		$mTask = \queue\Task::model();

		$database = new \Database('queue');
		$database->beginTransaction();
		$database->exec('INSERT INTO '.$mTask->getDatabase().'.'.$mTask->getTable().' (reference, action, payload, runAt, createdAt) VALUES ('.self::REFERENCE.', '.$database->quote($action).', "{}", NOW(), NOW())');

		return [$database, (int)$database->selectUnique('SELECT LAST_INSERT_ID()')];

	}

	/** Le refus de la garde, NULL quand le verrou se prend. */
	public static function lock(\queue\Task $eTask): ?string {

		try {
			\queue\Task::model()->select(['tries'])->whereId($eTask)->getForUpdate();
			return NULL;
		} catch(\Exception $e) {
			return str_contains($e->getMessage(), 'getForUpdate() called outside a transaction') ? 'getForUpdate() called outside a transaction' : $e->getMessage();
		}

	}

}
?>

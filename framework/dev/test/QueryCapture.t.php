<?php
namespace dev;

/**
 * `\Database::capture()` et les lectures de `\Test` qui cherchent un verrou dans les requêtes capturées :
 * `findLock()` pour la ligne d'un élément, `findLockOn()` pour une table, `findQuery()` pour le reste.
 *
 * Les tâches de la file vivent dans la base commune : celles du test tombent avec la transaction
 * que `TransactionTest` annule, et leurs verrous avec elles.
 *
 * Lancement : dev/test package=dev file=QueryCapture
 */
class QueryCaptureTest extends TransactionTest {

	/** Un entier nu : `reference` ne porte aucune clé étrangère. */
	const REFERENCE = 999999989;

	const ACTION = 'dev.test.queryCapture';

	const ACTION_OTHER = 'dev.test.queryCapture.other';

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	protected function push(string $action): \queue\Task {

		\queue\TaskLib::upsert(new \queue\Task([
			'reference' => self::REFERENCE,
			'action' => $action,
			'element' => NULL,
			'payload' => [],
			'status' => \queue\Task::PENDING,
			'tries' => 0,
			'runAt' => \queue\Task::model()->getDefaultValue('runAt')
		]));

		return \queue\Task::model()
			->select(['id'])
			->whereAction($action)
			->get();

	}

	public function testCapturesInOrderWithoutPrinting(): void {

		$pdo = \user\User::model()->pdo();

		ob_start();
		$queries = \Database::capture(function() use($pdo) {
			$pdo->select('SELECT 1');
			$pdo->select("SELECT\n\t2");
		});
		$output = ob_get_clean();

		$this->assertEquals(['SELECT 1', 'SELECT 2'], $queries, 'les requêtes dans l\'ordre, blancs ramenés à un espace');
		$this->assertEquals('', $output, 'la capture n\'affiche rien');

		$this->assertEquals([], \Database::capture(fn() => NULL), 'une capture sans requête rend une liste vide');

	}

	public function testNestedCaptureFeedsTheOuterOne(): void {

		$pdo = \user\User::model()->pdo();
		$inner = [];

		$outer = \Database::capture(function() use($pdo, &$inner) {
			$pdo->select('SELECT 1');
			$inner = \Database::capture(fn() => $pdo->select('SELECT 2'));
			$pdo->select('SELECT 3');
		});

		$this->assertEquals(['SELECT 2'], $inner, 'la capture intérieure ne voit que les siennes');
		$this->assertEquals(['SELECT 1', 'SELECT 2', 'SELECT 3'], $outer, 'la capture extérieure voit aussi celles de l\'intérieure');

	}

	public function testCaptureEndsOnException(): void {

		$pdo = \user\User::model()->pdo();

		try {
			\Database::capture(function() use($pdo) {
				$pdo->select('SELECT 1');
				throw new \Exception('zzTest');
			});
			$this->assertFail('l\'exception traverse la capture');
		} catch(\Exception $e) {
			$this->assertEquals('zzTest', $e->getMessage(), 'l\'exception traverse la capture');
		}

		$outer = \Database::capture(function() use($pdo) {
			try {
				\Database::capture(function() use($pdo) {
					$pdo->select('SELECT 1');
					throw new \Exception('zzTest');
				});
			} catch(\Exception) {
			}
			$pdo->select('SELECT 2');
		});

		$this->assertEquals(['SELECT 1', 'SELECT 2'], $outer, 'une capture intérieure qui lève rend la main à l\'extérieure, ses requêtes comprises');

	}

	public function testFindLock(): void {

		$eTask = $this->push(self::ACTION);
		$eTaskOther = $this->push(self::ACTION_OTHER);

		$queries = $this->captureInTransaction(function() use($eTask, $eTaskOther) {
			\queue\Task::model()->select('id')->whereId($eTaskOther)->get();
			\queue\Task::model()->lockForUpdate($eTaskOther);
			\queue\Task::model()->select('id')->whereId($eTask)->get();
			\queue\Task::model()->lockForUpdate($eTask);
		});

		$this->assertEquals(4, count($queries), 'témoin : quatre requêtes capturées');
		$this->assertEquals(3, $this->findLock($queries, $eTask), 'le verrou de la tâche, pas sa lecture nue ni le verrou d\'une autre tâche');
		$this->assertEquals(1, $this->findLock($queries, $eTaskOther), 'le verrou de l\'autre tâche');
		$this->assertEquals(NULL, $this->findLock($queries, $eTaskOther, 2), 'cherché après son rang, le verrou de l\'autre tâche n\'est plus trouvé');
		$this->assertEquals(NULL, $this->findLock(array_slice($queries, 0, 3), $eTask), 'une lecture nue de la tâche n\'est pas un verrou');

	}

	public function testFindLockOn(): void {

		$eTask = $this->push(self::ACTION);

		$queries = $this->captureInTransaction(function() use($eTask) {
			\user\User::model()->select('id')->whereId('<', 10)->getCollection();
			\queue\Task::model()->select('id')->whereAction(self::ACTION)->getForUpdate();
			\queue\Task::model()->select('id')->whereId($eTask)->option('skip-locked')->getForUpdate();
		});

		$this->assertEquals(1, $this->findLockOn($queries, \queue\Task::model()), 'un verrou de la table, pris sur un autre critère que l\'identifiant');
		$this->assertEquals(2, $this->findLock($queries, $eTask), 'un verrou qui saute les lignes déjà tenues reste un verrou');
		$this->assertEquals(NULL, $this->findLockOn($queries, \user\User::model()), 'aucun verrou sur une table seulement lue');
		$this->assertEquals(1, $this->findLockOn($queries), 'sans table, le premier verrou de toutes');
		$this->assertEquals(NULL, $this->findLockOn([]), 'aucun verrou dans une liste vide');

	}

	public function testFindQuery(): void {

		$queries = ['SELECT 1', 'SELECT 2', 'SELECT 1'];

		$this->assertEquals(0, $this->findQuery($queries, fn(string $query) => $query === 'SELECT 1'), 'la première qui répond');
		$this->assertEquals(2, $this->findQuery($queries, fn(string $query) => $query === 'SELECT 1', 1), 'à partir du rang donné, rang d\'origine rendu');
		$this->assertEquals(NULL, $this->findQuery($queries, fn(string $query) => $query === 'SELECT 3'), 'aucune ne répond');

		$queriesFiltered = array_filter($queries, fn(string $query) => $query === 'SELECT 1');
		$this->assertEquals(2, $this->findQuery($queriesFiltered, fn() => TRUE, 1), 'sur une liste filtrée, le rang de départ et le rang rendu sont ceux de la capture');

	}

	public function testIsLock(): void {

		$eTask = $this->push(self::ACTION);

		[$read, $lock] = $this->captureInTransaction(function() use($eTask) {
			\queue\Task::model()->select('id')->whereId($eTask)->get();
			\queue\Task::model()->lockForUpdate($eTask);
		});

		$this->assertTrue($this->isLock($lock, \queue\Task::model()), 'un verrou de la table');
		$this->assertTrue($this->isLock($lock), 'un verrou, sans table nommée');
		$this->assertFalse($this->isLock($lock, \user\User::model()), 'un verrou d\'une autre table');
		$this->assertFalse($this->isLock($read, \queue\Task::model()), 'une lecture nue');

	}

	/**
	 * Un verrou se prend dans une transaction ouverte par son appelant : celle du test ne compte pas
	 * (ModuleModel::getForUpdate()).
	 */
	private function captureInTransaction(\Closure $callback): array {

		\queue\Task::model()->beginTransaction();
		$queries = \Database::capture($callback);
		\queue\Task::model()->commit();

		return $queries;

	}

}
?>

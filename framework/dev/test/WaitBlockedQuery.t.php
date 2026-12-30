<?php
namespace dev;

require_once __DIR__.'/RowLockFixture.php';

/**
 * Un test lance du code dans un second processus (`Test::startLime()`) et reconnait la requête où sa connexion attend un
 * verrou de ligne (`Test::waitBlockedQuery()`), sans la confondre avec une requête lente.
 *
 * La tâche du décor n'est jamais validée : une lecture verrouillante attend aussi une ligne que la transaction du test vient
 * d'insérer.
 *
 * Lancement : dev/test package=dev file=WaitBlockedQuery
 */
class WaitBlockedQueryTest extends TransactionTest {

	// En secondes, ce que dure une requête que rien n'arrête, et le délai qu'on laisse à ce qui ne vient pas
	const LIFE = 20;
	const DELAY = 4;

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	/** Le second processus ne joue d'abord rien : l'attente ne s'arrête pas avant que sa requête soit partie. */
	public function testABlockedConnectionGivesItsQueryInFull(): void {

		$mTask = \queue\Task::model();
		$eTask = RowLockFixture::push(RowLockFixture::ACTION);

		// La requête dépasse ce que `performance_schema` en garde, et c'est par sa fin qu'un test la reconnait
		$program = $this->startConnected('sleep(1);
			\queue\Task::model()->beginTransaction();
			\queue\Task::model()->select("id")->whereAction("!=", str_repeat("x", 2000))->whereId('.(int)$eTask['id'].')->getForUpdate();', $connection);

		$query = (string)$this->waitBlockedQuery($mTask, $connection);

		$this->assertEquals(0, $this->findLock([$query], $eTask), 'la lecture verrouillante de la tâche que le test tient : …'.substr($query, -200));
		$this->assertTrue(strlen($query) > 2000, 'entière : '.strlen($query).' caractères');

		$connectionTest = (int)$mTask->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn();

		$this->assertEquals(NULL, $this->waitBlockedQuery($mTask, $connectionTest, 1), 'l\'attente d\'une connexion n\'est pas celle d\'une autre');

		// Une ligne qui grandit change de place, et MySQL inscrit alors l'attente au nom de la connexion qui l'a déplacée
		$mTask->update($eTask, ['payload' => ['decor' => str_repeat('x', 3000)]]);

		$this->assertEquals($query, $this->waitBlockedQuery($mTask, $connection, self::DELAY), 'la ligne attendue a été déplacée par une autre connexion');

		$program->stop();

	}

	/** Trois lignes retiennent le programme tour à tour, les deux premières le temps que son attente échoue. */
	public function testTheExpectedQueryIsAwaitedPastAnotherOne(): void {

		$mTask = \queue\Task::model();
		$eTaskBefore = RowLockFixture::push(RowLockFixture::ACTION.'Before');
		$eTask = RowLockFixture::push(RowLockFixture::ACTION);
		$eTaskAfter = RowLockFixture::push(RowLockFixture::ACTION.'After');

		$program = $this->startConnected('\queue\Task::model()->pdo()->exec("SET SESSION innodb_lock_wait_timeout = '.self::DELAY.'");
			\queue\Task::model()->beginTransaction();
			foreach(['.(int)$eTaskBefore['id'].', '.(int)$eTask['id'].'] as $id) {
				try {
					\queue\Task::model()->select("id")->whereId($id)->getForUpdate();
				} catch(\Exception) {
				}
			}
			\queue\Task::model()->pdo()->exec("SET SESSION innodb_lock_wait_timeout = '.self::LIFE.'");
			\queue\Task::model()->select("id")->whereId('.(int)$eTaskAfter['id'].')->getForUpdate();', $connection);

		$this->assertEquals(0, $this->findLock([(string)$this->waitBlockedQuery($mTask, $connection)], $eTaskBefore), 'témoin : une autre ligne le retient d\'abord');

		$query = (string)$this->waitBlockedQuery($mTask, $connection, isExpected: fn(string $query): bool => $this->findLock([$query], $eTask) !== NULL);

		$this->assertEquals(0, $this->findLock([$query], $eTask), 'puis celle que le test attend : …'.substr($query, -200));

		$query = (string)$this->waitBlockedQuery($mTask, $connection, self::DELAY * 2, fn(): bool => FALSE);

		$this->assertEquals(0, $this->findLock([$query], $eTaskAfter), 'à l\'échéance, la dernière requête arrêtée et non la première : …'.substr($query, -200));

		$program->stop();

	}

	public function testASlowQueryIsNotABlockedOne(): void {

		$program = $this->startConnected('\queue\Task::model()->pdo()->query("SELECT SLEEP('.self::LIFE.')");', $connection);

		$this->assertEquals(NULL, $this->waitBlockedQuery(\queue\Task::model(), $connection, self::DELAY), 'elle dure sans attendre aucun verrou');

		$program->stop();

	}

	/** Joue `$code` dans un second processus qui a d'abord dit sa connexion, rendue dans `$connection`. */
	private function startConnected(string $code, ?int &$connection): \TestProgram {

		$program = $this->startLime('echo \queue\Task::model()->pdo()->query("SELECT CONNECTION_ID()")->fetchColumn(), "\n";
			'.$code);

		$connection = (int)$program->readLine();

		$this->assertTrue($connection > 0, 'témoin : le second processus a sa connexion');

		return $program;

	}

}
?>

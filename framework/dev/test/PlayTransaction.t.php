<?php
namespace dev;

require_once __DIR__.'/RowLockFixture.php';

/**
 * `ModuleModel::playTransaction()` joue un geste dans une transaction, et le rejoue depuis le début quand MySQL l'a défait
 * sur un interblocage. Toute autre exception annule et sort, et sous la transaction d'un appelant rien ne se rejoue.
 *
 * L'interblocage de deux processus est réel. Ailleurs, le geste lève lui-même `\DeadLockException` : un vrai défait aussi la
 * transaction du test.
 *
 * Lancement : dev/test package=dev file=PlayTransaction
 */
class PlayTransactionTest extends TransactionTest {

	const ACTION = 'dev.test.playTransaction';

	/** À part : getWritten() lirait les tâches validées d'un autre lancement */
	const ACTION_COMMITTED = 'dev.test.playTransactionCommitted';

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	public function testTheGestureIsCommittedAndGivesItsValue(): void {

		$mTask = \queue\Task::model();
		$played = 0;

		$result = $mTask->playTransaction(function() use($mTask, &$played) {

			$this->assertTrue($mTask->inCallerTransaction(), 'le geste a sa transaction');

			$mTask->afterCommit(NULL, function() use(&$played) {
				$played++;
			});

			$this->push(1);

			return 'rendu';

		});

		$this->assertEquals('rendu', $result);
		$this->assertEquals(1, $played, 'ce qui attendait la validation se joue');
		$this->assertFalse($mTask->inCallerTransaction(), 'la transaction est fermée');
		$this->assertEquals([1], $this->getWritten());

	}

	/** L'autre processus tient la seconde tâche et attend la première ; le geste demande la seconde, et MySQL le défait. */
	public function testARealDeadlockIsReplayed(): void {

		[$caught, $attempts, $played, $tries] = $this->deadlock();

		$this->assertEquals(NULL, $caught === NULL ? NULL : get_class($caught), 'l\'interblocage ne sort pas');
		$this->assertEquals(2, $attempts, 'le geste se rejoue depuis le début');
		$this->assertEquals([2, 2], $tries, 'le second essai est validé, en entier');
		$this->assertEquals([2], $played, 'ce que l\'essai défait attendait de la validation ne part pas');

	}

	public function testARealDeadlockIsRaisedWhenNoReplayIsLeft(): void {

		[$caught, $attempts, $played, $tries] = $this->deadlock(0);

		$this->assertEquals('DeadLockException', $caught === NULL ? 'rien' : get_class($caught));
		$this->assertTrue($caught !== NULL and \ModuleModel::isLockFailure($caught), 'reconnu comme un échec de verrou');
		$this->assertEquals(1, $attempts);
		$this->assertEquals([0, 0], $tries, 'rien n\'est validé');
		$this->assertEquals([], $played);

	}

	/** Une fois sans rien demander, puis autant de fois que demandé. */
	public function testAGestureAlwaysDeadlockedGivesUp(): void {

		foreach([[2, []], [1, [0]], [4, [3]]] as [$expected, $replays]) {

			$exception = new \DeadLockException('Interblocage voulu');
			$attempts = 0;

			$caught = $this->play(function() use($exception, &$attempts) {
				$this->push(++$attempts);
				throw $exception;
			}, ...$replays);

			$label = ($replays === []) ? 'par défaut' : 'pour '.$replays[0].' rejeu(x)';

			$this->assertEquals($expected, $attempts, $label);
			$this->assertTrue($caught === $exception, $label.', l\'interblocage sort');
			$this->assertEquals([], $this->getWritten(), $label.', rien ne reste');
			$this->assertFalse(\queue\Task::model()->inCallerTransaction(), $label.', la transaction est fermée');

		}

	}

	public function testAnyOtherExceptionUndoesTheGestureAtOnce(): void {

		foreach([new \Exception('voulue'), new \TypeError('voulue')] as $exception) {

			$attempts = 0;

			$caught = $this->play(function() use($exception, &$attempts) {
				$this->push(++$attempts);
				throw $exception;
			});

			$label = get_class($exception);

			$this->assertTrue($caught === $exception, $label.' sort telle quelle');
			$this->assertEquals(1, $attempts, $label.' ne se rejoue pas');
			$this->assertEquals([], $this->getWritten(), $label.' défait le geste');
			$this->assertFalse(\queue\Task::model()->inCallerTransaction(), $label.' ferme la transaction');

		}

	}

	/** La personne a déjà attendu : un second essai doublerait son attente. */
	public function testATimedOutWaitIsNotReplayed(): void {

		$mTask = \queue\Task::model();

		[$holder, $id] = RowLockFixture::hold(self::ACTION);

		// openTestTransaction() repose la sienne au cas suivant
		$mTask->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');

		$attempts = 0;

		$caught = $this->play(function() use($mTask, $id, &$attempts) {
			$this->push(++$attempts);
			$mTask->whereId($id)->update(['tries' => 1]);
		});

		$holder->rollBack();

		$this->assertTrue($caught !== NULL and \ModuleModel::isLockFailure($caught), 'l\'attente dépassée sort : '.($caught === NULL ? 'rien' : get_class($caught)));
		$this->assertEquals(1, $attempts, 'le geste n\'attend qu\'une fois');
		$this->assertEquals([], $this->getWritten(), 'le geste est défait');

	}

	/** La transaction est à l'appelant : lui seul l'annule, la valide, et réécrit ce qu'il avait écrit. */
	public function testUnderACallerNothingIsReplayedNorClosed(): void {

		$mTask = \queue\Task::model();
		$exception = new \DeadLockException('Interblocage voulu');
		$attempts = $played = 0;

		$mTask->beginTransaction();

			$this->push(1);

			$caught = $this->play(function() use($exception, &$attempts) {
				$attempts++;
				$this->push(2);
				throw $exception;
			});

			$this->assertTrue($caught === $exception, 'l\'interblocage sort');
			$this->assertEquals(1, $attempts, 'sans rejeu');
			$this->assertTrue($mTask->inCallerTransaction(), 'la transaction de l\'appelant reste ouverte');
			$this->assertEquals([1, 2], $this->getWritten(), 'et rien n\'y est annulé');

			$caught = $this->play(function() use($mTask, &$played) {
				$this->push(3);
				$mTask->afterCommit(NULL, function() use(&$played) {
					$played++;
				});
			});

			$this->assertEquals(NULL, $caught);
			$this->assertEquals(0, $played, 'un geste réussi n\'est pas validé avant l\'appelant');

		$mTask->rollBack();

		$this->assertEquals([], $this->getWritten(), 'l\'appelant annule le tout');

	}

	/** Même un interblocage, que le geste rejouerait s'il venait de lui : à ce moment, le geste est validé. */
	public function testAFailedCallbackDoesNotReplayACommittedGesture(): void {

		$exception = new \DeadLockException('Interblocage voulu');
		$attempts = 0;

		$caught = $this->play(function() use($exception, &$attempts) {
			$this->push(++$attempts);
			\queue\Task::model()->afterCommit(NULL, fn() => throw $exception);
		});

		$this->assertTrue($caught === $exception, 'l\'exception du rappel sort');
		$this->assertEquals(1, $attempts);
		$this->assertEquals([1], $this->getWritten(), 'le geste reste écrit, une fois');

	}

	public function testTheCallbacksOfAnUndoneAttemptAreDropped(): void {

		$attempts = 0;
		$played = [];

		$caught = $this->play(function() use(&$attempts, &$played) {

			$attempt = ++$attempts;

			\queue\Task::model()->afterCommit(NULL, function() use($attempt, &$played) {
				$played[] = $attempt;
			});

			if($attempt === 1) {
				throw new \DeadLockException('Interblocage voulu');
			}

		});

		$this->assertEquals(NULL, $caught);
		$this->assertEquals([2], $played);

	}

	/** Ce que la docblock demande au geste : relire ou reconstruire ce qu'il écrit. */
	public function testAnElementCreatedOutsideKeepsTheUndoneAttempt(): void {

		$eTask = $this->getTask(1);
		$found = [];

		$this->play(function() use($eTask, &$found) {

			$found[] = $eTask['id'] ?? NULL;

			if(count($found) === 1) {
				\queue\TaskLib::create($eTask);
				throw new \DeadLockException('Interblocage voulu');
			}

		});

		$this->assertEquals([FALSE, TRUE], array_map(is_int(...), $found), 'le second essai reçoit l\'élément avec l\'identifiant du premier');
		$this->assertEquals([], $this->getWritten(), 'dont la ligne n\'existe plus');

	}

	/** Ce que le geste lève, NULL quand il va au bout. Sans `$replays`, celui que `playTransaction()` donne par défaut. */
	private function play(\Closure $write, int ...$replays): ?\Throwable {

		try {
			\queue\Task::model()->playTransaction($write, ...$replays);
			return NULL;
		} catch(\Throwable $e) {
			return $e;
		}

	}

	/**
	 * Un geste qui écrit deux tâches, dont l'autre processus tient la seconde quand il demande la première. MySQL défait la
	 * transaction qui a le moins écrit, d'où les vingt écritures de l'autre. Les tâches sont validées, sans quoi il ne les
	 * verrait pas, et retirées à la fin.
	 *
	 * @return array{?\Throwable, int, int[], int[]} Ce que le geste lève, ses essais, ceux dont un rappel s'est joué, et `tries` des deux tâches
	 */
	private function deadlock(int ...$replays): array {

		return $this->outsideTestTransaction(function() use($replays) {

			$mTask = \queue\Task::model();
			$program = NULL;
			$attempts = 0;
			$played = [];

			$this->deleteLeft();

			$first = $this->push(1, self::ACTION_COMMITTED);
			$second = $this->push(2, self::ACTION_COMMITTED);

			try {

				$caught = $this->play(function() use($mTask, $first, $second, &$program, &$attempts, &$played) {

					$attempt = ++$attempts;

					$mTask->afterCommit(NULL, function() use($attempt, &$played) {
						$played[] = $attempt;
					});

					$mTask->whereId($first)->update(['tries' => $attempt]);

					if($attempt === 1) {

						$program = $this->startLime('$mTask = \queue\Task::model();
							echo $mTask->pdo()->query("SELECT CONNECTION_ID()")->fetchColumn(), "\n";
							$mTask->beginTransaction();
							for($tries = 1; $tries <= 20; $tries++) {
								$mTask->whereId('.$second.')->update(["tries" => $tries]);
							}
							$mTask->whereId('.$first.')->update(["tries" => 50]);
							$mTask->rollBack();');

						$this->assertTrue($this->waitBlockedQuery($mTask, (int)$program->readLine()) !== NULL, 'témoin : l\'autre processus attend la première tâche');

					}

					$mTask->whereId($second)->update(['tries' => $attempt]);

				}, ...$replays);

				$result = $program->finish();

				$this->assertEquals(0, $result['code'], 'témoin : l\'autre processus va au bout, '.$result['errors']);

				return [$caught, $attempts, $played, $mTask->whereId('IN', [$first, $second])->sort(['id' => SORT_ASC])->getColumn('tries')];

			} finally {

				$program?->finish();

				$mTask->whereId('IN', [$first, $second])->delete();

			}

		});

	}

	/** Les tâches validées qu'un lancement tué a laissées. Celles d'un autre lancement en cours sont plus jeunes. */
	private function deleteLeft(): void {
		\queue\Task::model()->whereAction(self::ACTION_COMMITTED)->where('createdAt < NOW() - INTERVAL 1 HOUR')->delete();
	}

	private function push(int $reference, string $action = self::ACTION): int {

		$eTask = $this->getTask($reference, $action);

		\queue\TaskLib::create($eTask);

		return $eTask['id'];

	}

	private function getTask(int $reference, string $action = self::ACTION): \queue\Task {
		return new \queue\Task(['reference' => $reference, 'action' => $action, 'element' => NULL, 'payload' => []]);
	}

	/** @return int[] Les tâches écrites, par leur référence */
	private function getWritten(): array {

		return \queue\Task::model()
			->whereAction(self::ACTION)
			->sort(['id' => SORT_ASC])
			->getColumn('reference');

	}

}
?>

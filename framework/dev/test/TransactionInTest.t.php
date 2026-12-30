<?php
namespace dev;

require_once __DIR__.'/RowLockFixture.php';

/**
 * Sous la transaction d'un test, le code éprouvé ouvre, valide et annule la sienne comme en production, et rien
 * n'atteint la base : ce qu'il valide reste dans la transaction du test, ce qu'il annule laisse le décor.
 *
 * Lancement : dev/test package=dev file=TransactionInTest
 */
class TransactionInTestTest extends TransactionTest {

	const DECOR = 'dev.test.transactionInTest.decor';
	const WRITTEN = 'dev.test.transactionInTest.written';

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	/** Rien n'est validé quand le cadriciel est juste : le ménage sert à la passe qui suit une faute. */
	public function finalize(): void {

		foreach(
			\queue\Task::model()
				->select(['id'])
				->whereAction('IN', [self::DECOR, self::WRITTEN])
				->getCollection()
			as $eTask
		) {
			\queue\TaskLib::delete($eTask);
		}

	}

	public function testCommitStaysInTheTransactionOfTheTest(): void {

		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
		\queue\Task::model()->commit();

		$this->assertEquals(1, $this->count(self::WRITTEN), 'l\'écriture validée se relit dans le test');
		$this->assertEquals(0, $this->countOutside(self::WRITTEN), 'une autre connexion ne la voit pas');

	}

	public function testRollBackLeavesTheDecor(): void {

		RowLockFixture::push(self::DECOR);

		\queue\Task::model()->beginTransaction();
		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
		\queue\Task::model()->rollBack();

		$this->assertEquals([1, 0], [$this->count(self::DECOR), $this->count(self::WRITTEN)]);
		$this->assertFalse(\queue\Task::model()->inTransaction(), 'la pile est vide, comme en production');

		// Le geste qui suit une annulation ouvre et valide la sienne, sans rien laisser lui non plus
		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
		\queue\Task::model()->commit();

		$this->assertEquals([1, 1], [$this->count(self::DECOR), $this->count(self::WRITTEN)]);
		$this->assertEquals([0, 0], [$this->countOutside(self::DECOR), $this->countOutside(self::WRITTEN)]);

	}

	/** Le refus d'une transaction imbriquée défait aussi ce que la première a écrit avant elle. */
	public function testRollBackUndoesWhatPrecedesTheNestedTransaction(): void {

		RowLockFixture::push(self::DECOR);

		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
			\queue\Task::model()->beginTransaction();
				RowLockFixture::push(self::WRITTEN);
			\queue\Task::model()->rollBack();

		$this->assertEquals([1, 0], [$this->count(self::DECOR), $this->count(self::WRITTEN)]);

	}

	/** Deux refus de suite, et le décor que le test écrit entre les deux. */
	public function testASecondRollBackLeavesWhatTheTestWroteBetween(): void {

		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
		\queue\Task::model()->rollBack();

		RowLockFixture::push(self::DECOR);

		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
		\queue\Task::model()->rollBack();

		$this->assertEquals([1, 0], [$this->count(self::DECOR), $this->count(self::WRITTEN)]);

	}

	/** Un geste qui échoue avant d'avoir rien ouvert annule quand même, dans son catch. */
	public function testARollBackWithoutTransactionUndoesNothing(): void {

		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
		\queue\Task::model()->commit();

		$states = \ModuleModel::getTransactionStates();

		\queue\Task::model()->rollBack();

		$this->assertEquals(1, $this->count(self::WRITTEN), 'le geste déjà validé reste');
		$this->assertEquals($states, \ModuleModel::getTransactionStates(), 'rien ne bouge');

	}

	/** Une annulation du code laisse la pile à 0 : la rouvrir garde le décor. */
	public function testAnOpeningAfterARollBackKeepsTheDecor(): void {

		RowLockFixture::push(self::DECOR);

		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
		\queue\Task::model()->rollBack();

		\queue\Task::model()->openTestTransaction();

		$this->assertTrue(\queue\Task::model()->inTransaction());
		$this->assertFalse(\queue\Task::model()->inCallerTransaction());
		$this->assertEquals([1, 0], [$this->count(self::DECOR), $this->count(self::WRITTEN)]);

	}

	/** Les gestionnaires d'erreur l'appellent qu'une transaction soit ouverte ou non. */
	public function testRollBackEverythingLeavesTheDecor(): void {

		RowLockFixture::push(self::DECOR);

		$states = \ModuleModel::getTransactionStates();

		\ModuleModel::rollBackEverything();

		$this->assertEquals($states, \ModuleModel::getTransactionStates(), 'sans transaction du code, rien ne bouge');
		$this->assertEquals(1, $this->count(self::DECOR));

		\queue\Task::model()->beginTransaction();
			RowLockFixture::push(self::WRITTEN);
		\ModuleModel::rollBackEverything();

		$this->assertEquals([1, 0], [$this->count(self::DECOR), $this->count(self::WRITTEN)]);

	}

	public function testAfterCommitFollowsTheTransactionOfTheCode(): void {

		$played = [];

		\queue\Task::model()->beginTransaction();
			\queue\Task::model()->afterCommit(NULL, function() use(&$played) {
				$played[] = 'annulé';
			});
		\queue\Task::model()->rollBack();

		\queue\Task::model()->beginTransaction();
			\queue\Task::model()->afterCommit(NULL, function() use(&$played) {
				$played[] = 'validé';
			});
			$this->assertEquals([], $played, 'rien ne part avant la validation');
		\queue\Task::model()->commit();

		$this->assertEquals(['validé'], $played, 'une annulation emporte ce qui l\'attendait');

	}

	/** Un rappel que la méthode n'a ni validé ni annulé ne part pas dans la suivante. */
	public function testClosingForgetsTheCallbacks(): void {

		$isPlayed = FALSE;

		\queue\Task::model()->beginTransaction();
			\queue\Task::model()->afterCommit(NULL, function() use(&$isPlayed) {
				$isPlayed = TRUE;
			});

		\queue\Task::model()->closeTestTransaction();
		\queue\Task::model()->openTestTransaction();

		\queue\Task::model()->beginTransaction();
		\queue\Task::model()->commit();

		$this->assertFalse($isPlayed);

	}

	public function testASecondOpeningIsRefused(): void {

		$refusal = '';

		try {
			\queue\Task::model()->openTestTransaction();
		} catch(\Exception $e) {
			$refusal = $e->getMessage();
		}

		$this->assertTrue(str_starts_with($refusal, 'openTestTransaction() on a transaction already open'), $refusal);

	}

	private function count(string $action): int {
		return \queue\Task::model()
			->whereAction($action)
			->count();
	}

	private function countOutside(string $action): int {

		$mTask = \queue\Task::model();
		$database = new \Database('queue');

		return (int)$database->selectUnique('SELECT COUNT(*) FROM `'.$mTask->getDatabase().'`.`'.$mTask->getTable().'` WHERE action = '.$database->quote($action));

	}

}
?>

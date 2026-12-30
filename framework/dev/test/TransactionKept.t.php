<?php
namespace dev;

require_once __DIR__.'/RowLockFixture.php';

/**
 * Un test garde ce qu'il a écrit et y revient autant de fois qu'il veut, quoi que le code éprouvé ait fait de sa
 * transaction entre-temps, ou apprend que son point de reprise n'existe plus ou ne peut pas se poser.
 *
 * L'interblocage est simulé : MySQL n'y défait rien, et seul le refus de la connexion dit la perte.
 * `TransactionAbortedTest` éprouve qu'un interblocage réel se note de même.
 *
 * Lancement : dev/test package=dev file=TransactionKept
 */
class TransactionKeptTest extends TransactionTest {

	const KEPT = 'dev.test.transactionKept.kept';
	const WRITTEN = 'dev.test.transactionKept.written';
	const LATER = 'dev.test.transactionKept.later';

	const REFUSAL = 'keepTestTransaction() outside the transaction of a test, or under one the code left open';

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	/** Rien n'est validé quand le cadriciel est juste : le ménage sert à la passe qui suit une faute. */
	public function finalize(): void {

		foreach(
			\queue\Task::model()
				->select(['id'])
				->whereAction('IN', [self::KEPT, self::WRITTEN, self::LATER])
				->getCollection()
			as $eTask
		) {
			\queue\TaskLib::delete($eTask);
		}

	}

	public function testRewindAfterACommit(): void {

		$played = 0;

		$this->assertRewind(function() use(&$played) {
			// Avant la transaction du code, dont le point de reprise ne doit pas remplacer celui du test
			RowLockFixture::push(self::LATER);
			\queue\Task::model()->beginTransaction();
				RowLockFixture::push(self::WRITTEN);
				\queue\Task::model()->afterCommit(NULL, function() use(&$played) {
					$played++;
				});
			\queue\Task::model()->commit();
		}, [1, 1, 1]);

		$this->assertEquals(1, $played, 'la validation du code joue ce qui l\'attendait, et le retour ne le rejoue pas');

	}

	/** Une annulation du code laisse la pile à 0. */
	public function testRewindAfterARollBack(): void {

		$this->assertRewind(function() {
			\queue\Task::model()->beginTransaction();
				RowLockFixture::push(self::WRITTEN);
			\queue\Task::model()->rollBack();
			RowLockFixture::push(self::WRITTEN);
		});

	}

	public function testRewindAfterATransactionLeftOpen(): void {

		$this->assertRewind(function() {
			\queue\Task::model()->beginTransaction();
			\queue\Task::model()->beginTransaction();
				RowLockFixture::push(self::WRITTEN);
		});

	}

	public function testACallbackNeverCommittedIsForgotten(): void {

		$isPlayed = FALSE;

		\queue\Task::model()->keepTestTransaction();

		\queue\Task::model()->beginTransaction();
			\queue\Task::model()->afterCommit(NULL, function() use(&$isPlayed) {
				$isPlayed = TRUE;
			});

		$this->assertTrue(\queue\Task::model()->rewindTestTransaction());

		\queue\Task::model()->beginTransaction();
		\queue\Task::model()->commit();

		$this->assertFalse($isPlayed, 'ce qui attendait une validation jamais venue ne part pas avec la suivante');

	}

	public function testSeveralRewindsComeBackToTheSamePoint(): void {

		RowLockFixture::push(self::KEPT);
		\queue\Task::model()->keepTestTransaction();

		foreach([1, 2, 3] as $time) {

			RowLockFixture::push(self::WRITTEN);
			$this->assertEquals([1, 1, 0], $this->countEach(), 'prémisse : l\'écriture '.$time.' est en base');

			$this->assertTrue(\queue\Task::model()->rewindTestTransaction());
			$this->assertEquals([1, 0, 0], $this->countEach(), 'retour '.$time);

		}

		$this->assertTrue(\queue\Task::model()->rewindTestTransaction(), 'un retour sans rien à défaire');
		$this->assertEquals([1, 0, 0], $this->countEach());

	}

	public function testASecondKeepMovesThePoint(): void {

		RowLockFixture::push(self::KEPT);
		\queue\Task::model()->keepTestTransaction();

		RowLockFixture::push(self::WRITTEN);
		\queue\Task::model()->keepTestTransaction();

		RowLockFixture::push(self::LATER);

		$this->assertTrue(\queue\Task::model()->rewindTestTransaction());
		$this->assertEquals([1, 1, 0], $this->countEach(), 'le retour s\'arrête au second point');

	}

	/** Le décor que le test garde peut finir par un refus du produit, qui a vidé la pile. */
	public function testKeepAfterARollBack(): void {

		$states = \ModuleModel::getTransactionStates();

		\queue\Task::model()->beginTransaction();
		\queue\Task::model()->rollBack();

		\queue\Task::model()->keepTestTransaction();

		$this->assertOpened($states);

	}

	/** Le serveur d'un modèle neuf ne se résout qu'à sa première requête. */
	public function testANewModelKeepsAndRewinds(): void {

		$warnings = ErrorPhpLib::countErrors();

		RowLockFixture::push(self::KEPT);
		new \queue\TaskModel()->keepTestTransaction();

		RowLockFixture::push(self::WRITTEN);

		$this->assertTrue(new \queue\TaskModel()->rewindTestTransaction());
		$this->assertEquals([1, 0, 0], $this->countEach());
		$this->assertEquals($warnings, ErrorPhpLib::countErrors(), 'aucune lecture sous un serveur encore inconnu');

	}

	public function testNoRewindAfterADeadlock(): void {

		\queue\Task::model()->keepTestTransaction();

		$isRaised = $this->raiseDeadlock();
		$isRewound = \queue\Task::model()->rewindTestTransaction();

		// Avant de juger, le lanceur rejouerait la méthode
		$this->recoverFromDeadlock();

		$this->assertTrue($isRaised, 'prémisse : l\'interblocage se lève');
		$this->assertFalse($isRewound);

	}

	public function testNoRewindAfterAnImplicitCommit(): void {

		\queue\Task::model()->keepTestTransaction();

		// La validation de la connexion seule laisse la pile en place, comme une instruction DDL
		\queue\Task::model()->pdo()->commit();

		$this->assertFalse(\queue\Task::model()->rewindTestTransaction());

		\queue\Task::model()->closeTestTransaction();
		\queue\Task::model()->openTestTransaction();

	}

	/** Une faute du test, qui ne se confond pas avec un point perdu, que le test remplace par une transaction neuve. */
	public function testNoRewindWithoutAPoint(): void {

		RowLockFixture::push(self::KEPT);

		$this->assertRefused(\Database::SAVEPOINT_KEPT.' does not exist', $this->getRefusal(fn() => \queue\Task::model()->rewindTestTransaction()));
		$this->assertEquals([1, 0, 0], $this->countEach());

	}

	public function testNothingToKeepAfterADeadlock(): void {

		$isRaised = $this->raiseDeadlock();
		$refusal = $this->getRefusal();

		$this->recoverFromDeadlock();

		$this->assertTrue($isRaised, 'prémisse : l\'interblocage se lève');
		$this->assertRefused('rolled back by MySQL', $refusal);

	}

	public function testNothingToKeepAfterAnImplicitCommit(): void {

		\queue\Task::model()->pdo()->commit();

		$refusal = $this->getRefusal();

		\queue\Task::model()->closeTestTransaction();
		\queue\Task::model()->openTestTransaction();

		$this->assertRefused('committed by a DDL statement', $refusal);

	}

	public function testNothingToKeepUnderATransactionLeftOpen(): void {

		\queue\Task::model()->beginTransaction();

		$refusal = $this->getRefusal();

		\queue\Task::model()->rollBack();

		$this->assertRefused(self::REFUSAL, $refusal);

	}

	/** La pile, que l'annulation a vidée, n'y compte alors qu'un étage, comme sous la seule transaction du test. */
	public function testNothingToKeepUnderATransactionOpenedAfterARollBack(): void {

		\queue\Task::model()->beginTransaction();
		\queue\Task::model()->rollBack();
		\queue\Task::model()->beginTransaction();

		$refusal = $this->getRefusal();

		\queue\Task::model()->rollBack();

		$this->assertRefused(self::REFUSAL, $refusal);

	}

	public function testNothingToKeepOutsideTheTransactionOfATest(): void {

		\queue\Task::model()->closeTestTransaction();

		$refusal = $this->getRefusal();
		$isRewound = \queue\Task::model()->rewindTestTransaction();

		\queue\Task::model()->openTestTransaction();

		$this->assertRefused(self::REFUSAL, $refusal);
		$this->assertFalse($isRewound);

	}

	/** @param int[] $written Ce que countEach() lit entre le geste et le retour */
	private function assertRewind(\Closure $gesture, array $written = [1, 1, 0]): void {

		$states = \ModuleModel::getTransactionStates();

		RowLockFixture::push(self::KEPT);
		\queue\Task::model()->keepTestTransaction();

		$gesture();

		$this->assertEquals($written, $this->countEach(), 'prémisse : le geste a écrit');

		$this->assertTrue(\queue\Task::model()->rewindTestTransaction());
		$this->assertEquals([1, 0, 0], $this->countEach());
		$this->assertOpened($states);

	}

	private function assertOpened(array $states): void {
		$this->assertEquals($states, \ModuleModel::getTransactionStates(), 'la pile comme après openTestTransaction()');
		$this->assertFalse(\queue\Task::model()->inCallerTransaction(), 'aucune transaction du code ne reste ouverte');
	}

	private function assertRefused(string $expected, string $refusal): void {
		$this->assertTrue(str_contains($refusal, $expected), 'refus attendu « '.$expected.' », reçu « '.$refusal.' »');
	}

	/** @param ?\Closure $gesture keepTestTransaction() par défaut */
	private function getRefusal(?\Closure $gesture = NULL): string {

		try {
			($gesture ?? \queue\Task::model()->keepTestTransaction(...))();
		} catch(\Exception $e) {
			return $e->getMessage();
		}

		return '';

	}

	/** Rend FALSE si l'interblocage ne s'est pas levé. */
	private function raiseDeadlock(): bool {

		try {
			\queue\Task::model()->pdo()->exec("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Interblocage voulu'");
		} catch(\DeadLockException) {
			return TRUE;
		}

		return FALSE;

	}

	/** @return int[] Les tâches en base sous KEPT, WRITTEN et LATER. */
	private function countEach(): array {
		return array_map(fn(string $action): int => \queue\Task::model()->whereAction($action)->count(), [self::KEPT, self::WRITTEN, self::LATER]);
	}

}
?>

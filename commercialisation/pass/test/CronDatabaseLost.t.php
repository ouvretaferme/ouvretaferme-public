<?php
namespace pass;

require_once __DIR__.'/CronDatabaseFixture.php';

/**
 * Un vrai interblocage pendant une passe de `CronDatabaseFixture` se dit comme tel. MySQL y défait la transaction du
 * test entière, décor et point de sauvegarde compris : la méthode ne peut que se rejouer, ce que `TestLib::play()` fait
 * quand l'exception porte l'interblocage.
 *
 * 1. il remonte du geste interrompu ;
 * 2. rattrapé par le produit, il arrête la transaction suivante, qui écrirait sinon pour de bon ;
 * 3. sorti de la passe sans `rollBack()`, il laisse au test la pile de transactions qu'il avait.
 *
 * Il est simulé sur une seule connexion : la transaction se vide et se rouvre juste avant l'erreur demandée, ce que PDO
 * voit d'un interblocage, qui ne lui dit pas que la transaction est fermée.
 *
 * Lancement : dev/test package=pass file=CronDatabaseLost
 */
class CronDatabaseLostTest extends \dev\TransactionTest {

	private CronDatabaseFixture $database;

	protected function getTransactionModel(): \ModuleModel {
		return new PassModel();
	}

	public function setUp(): void {

		$this->database = CronDatabaseFixture::install();

		parent::setUp();

	}

	public function tearDown(): void {

		try {
			parent::tearDown();
		} finally {
			CronDatabaseFixture::uninstall();
		}

	}

	public function testADeadlockComesOutOfTheGesture(): void {
		$this->assertDeadlock($this->interrupt(fn() => $this->playInterrupted()));
	}

	public function testACaughtDeadlockStopsTheNextTransaction(): void {

		$caught = FALSE;
		$continued = FALSE;

		$exception = $this->interrupt(function() use(&$caught, &$continued): void {

			try {
				$this->playInterrupted();
			} catch(\Throwable) {
				$caught = TRUE;
			}

			Pass::model()->playTransaction(function() use(&$continued): void {
				$continued = TRUE;
			});

		});

		$this->assertTrue($caught, 'témoin : le premier geste n\'a pas été interrompu');
		$this->assertFalse($continued, 'un geste se joue après la perte de la transaction du test, et ses écritures resteraient en base');
		$this->assertDeadlock($exception);

	}

	// Sans rejeu, un geste qui garde sa transaction ouverte la laisse à la fin de la passe
	public function testADeadlockLeavesTheTransactionsOfTheTest(): void {
		$this->assertDeadlock($this->interrupt(fn() => $this->playInterrupted(0), TRUE));
	}

	/** Joue `$cron` en interrompant `playInterrupted()`, qui garde sa transaction ouverte sur `$left`, et rend l'exception. */
	private function interrupt(\Closure $cron, bool $left = FALSE): ?\Throwable {

		$this->database->failIn('playInterrupted', CronDatabaseFixture::DEADLOCK, $left, function(): bool {
			$this->database->query('ROLLBACK');
			$this->database->query('START TRANSACTION');
			return TRUE;
		});

		$states = \ModuleModel::getTransactionStates();
		$exception = NULL;

		try {
			$this->database->run($cron);
		} catch(\Throwable $e) {
			$exception = $e;
		}

		$this->assertEquals('playInterrupted', $this->database->failed, 'témoin : aucune requête n\'a été interrompue');
		$this->assertEquals($states, \ModuleModel::getTransactionStates(), 'la passe ne rend pas au test ses transactions');

		// La transaction perdue du test se remplace par une neuve : le lanceur rejouerait sinon cette méthode aussi
		$this->getTransactionModel()->closeTestTransaction();
		$this->getTransactionModel()->openTestTransaction();

		return $exception;

	}

	private function assertDeadlock(?\Throwable $exception): void {
		$this->assertTrue($exception instanceof \TransactionAbortedException, 'la perte de la transaction ne se dit pas : '.($exception ? get_class($exception).', '.$exception->getMessage() : 'aucune exception'));
		$this->assertTrue($exception?->getPrevious() instanceof \DeadLockException, 'l\'exception ne porte pas l\'interblocage, et la méthode ne se rejouerait pas');
	}

	private function playInterrupted(int $replays = 1): void {

		Pass::model()->playTransaction(fn() => (
			Pass::model()
				->select('id')
				->whereId(0)
				->get()
		), $replays);

	}

}
?>

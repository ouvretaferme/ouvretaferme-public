<?php
namespace dev;

require_once __DIR__.'/RowLockFixture.php';

/**
 * Le code éprouvé annule sa transaction : la pile revient à zéro, et la transaction suivante qu'il
 * ouvre prend son verrou comme en production (`RowLockInTest` pour le refus sous la seule
 * transaction du test).
 *
 * Lancement : dev/test package=dev file=RowLockAfterRollBack
 */
class RowLockAfterRollBackTest extends TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	public function testAcceptedAfterTheCallerRolledBack(): void {

		$eTask = RowLockFixture::push(RowLockFixture::ACTION);

		\queue\Task::model()->beginTransaction();
		\queue\Task::model()->rollBack();

		\queue\Task::model()->beginTransaction();
			$refusal = RowLockFixture::lock($eTask);
		\queue\Task::model()->rollBack();

		$this->assertEquals(NULL, $refusal, 'après l\'annulation du code, sa transaction suivante prend le verrou');

	}

}
?>

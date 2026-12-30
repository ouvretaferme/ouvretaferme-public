<?php
namespace dev;

require_once __DIR__.'/RowLockFixture.php';

/**
 * `ModuleModel::getForUpdate()` sous la transaction d'un test : elle n'existe pas en production, donc
 * un verrou qu'aucun appelant n'a mis dans sa propre transaction y est refusé comme hors transaction.
 * Sans quoi une écriture qui oublie la sienne passerait au vert et ne lèverait que chez l'utilisateur.
 *
 * Lancement : dev/test package=dev file=RowLockInTest
 */
class RowLockInTestTest extends TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	public function testRefusedUnderTheTestTransactionOnly(): void {

		$eTask = RowLockFixture::push(RowLockFixture::ACTION);

		$this->assertEquals('getForUpdate() called outside a transaction', RowLockFixture::lock($eTask), 'la transaction du test ne vaut pas celle d\'un appelant');

	}

	public function testAcceptedInsideTheCallerTransaction(): void {

		$eTask = RowLockFixture::push(RowLockFixture::ACTION);

		\queue\Task::model()->beginTransaction();
			$refusal = RowLockFixture::lock($eTask);
		\queue\Task::model()->commit();

		$this->assertEquals(NULL, $refusal, 'dans la transaction de l\'appelant, le verrou se prend');
		$this->assertEquals('getForUpdate() called outside a transaction', RowLockFixture::lock($eTask), 'et se refuse de nouveau une fois cette transaction validée');

	}

	/** La requête de l'appelant tombe avec le refus : la lecture suivante sur le même modèle ne la reprend pas. */
	public function testTheRefusalLeavesNoQueryBehind(): void {

		$eTask = RowLockFixture::push(RowLockFixture::ACTION);

		try {
			\queue\Task::model()
				->select('id')
				->whereId(0)
				->getForUpdate();
			$this->assertFail('le verrou se refuse hors transaction');
		} catch(\Exception) {
		}

		$this->assertTrue(
			\queue\Task::model()
				->select('id')
				->whereId($eTask)
				->get()
				->notEmpty(),
			'la condition du refus ne s\'ajoute pas à la lecture suivante'
		);

	}

	/** Le verrou de la file écrit sa propre garde, sans passer par `getForUpdate()`. */
	public function testPendingTasksAreRefusedToo(): void {

		$lock = function(): ?string {
			try {
				\queue\TaskLib::lockPendingByElements(RowLockFixture::REFERENCE, RowLockFixture::ACTION, [1]);
				return NULL;
			} catch(\Exception $e) {
				return $e->getMessage();
			}
		};

		$this->assertEquals('TaskLib::lockPendingByElements() called outside a transaction', $lock());

		\queue\Task::model()->beginTransaction();
			$refusal = $lock();
		\queue\Task::model()->commit();

		$this->assertEquals(NULL, $refusal, 'dans la transaction de l\'appelant, les tâches se tiennent');

	}

}
?>

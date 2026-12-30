<?php
namespace structure;

require_once __DIR__.'/TriggerFixture.php';

/**
 * Un déclencheur ne se pose ni ne se retire sous une transaction (`TriggerFixture`) : l'instruction la validerait, même
 * refusée, et le décor que le test croit annuler resterait en base.
 *
 * La table visée n'existe pas : sans la garde, l'instruction échouerait sans rien poser sur la dev.
 *
 * Lancement : dev/test package=structure file=TriggerTransaction
 */
class TriggerTransactionTest extends \dev\TransactionTest {

	use TriggerFixture;

	const TABLE = 'zzTriggerAbsent';
	const TRIGGER = 'zzTriggerAbsentBi';

	private \ModuleModel $mStructureTable;

	protected function getTransactionModel(): \ModuleModel {
		return new StructureModel();
	}

	public function init(): void {

		$this->mStructureTable = new class() extends StructureModel {
			protected string $table = TriggerTransactionTest::TABLE;
		};

	}

	public function testCreateIsRefused(): void {
		$this->assertRefused(fn() => $this->createTrigger($this->mStructureTable, self::TRIGGER, 'INSERT', 'SET @zz = 1'));
	}

	/** Même sans déclencheur à retirer : le test fautif rougit à chaque lancement, et pas seulement après un lancement tué. */
	public function testDropIsRefused(): void {
		$this->assertRefused(fn() => $this->dropTrigger($this->mStructureTable, self::TRIGGER));
	}

	private function assertRefused(\Closure $run): void {

		$message = 'rien n\'est levé';

		try {
			$run();
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertTrue(str_contains($message, self::TRIGGER) and str_contains($message, 'sous une transaction'), 'le refus nomme le déclencheur : '.$message);
		$this->assertTrue($this->mStructureTable->pdo()->inTransaction(), 'la transaction du test est toujours ouverte');

	}

}
?>

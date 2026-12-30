<?php
namespace structure;

/**
 * `StructureLib::runPdpAll()`, le parcours des structures raccordées à l'e-facturation : celle qui lève est comptée,
 * erreur de PHP comprise, et la suivante est lue.
 *
 * Lancement : dev/test package=structure file=PdpTraversal
 */
class PdpTraversalTest extends \dev\TransactionTest {

	private array $packages = [];

	protected function getTransactionModel(): \ModuleModel {
		return new FeatureModel();
	}

	public function init(): void {
		$this->packages = \Database::getPackages();
	}

	public function tearDown(): void {
		StructureLib::disconnectDatabase($this->packages);
		parent::tearDown();
	}

	public function testTypeErrorIsCountedAndTheNextStructureIsRead(): void {

		// Hors build() : le parcours lit tout le parc, et le test le réduit à deux structures du décor
		Feature::model()
			->whereHasPdp(TRUE)
			->whereStructure('NOT IN', [FixtureLib::F1, FixtureLib::F2])
			->update(['hasPdp' => FALSE]);

		Feature::model()
			->whereStructure('IN', [FixtureLib::F1, FixtureLib::F2])
			->update(['hasPdp' => TRUE]);

		$calls = [];

		try {

			$failed = StructureLib::runPdpAll(function(Structure $eStructure) use(&$calls) {

				$calls[] = $eStructure['id'];

				if(count($calls) === 1) {
					throw new \TypeError('valeur vide du témoin');
				}

			});

		} catch(\Throwable $e) {
			$this->assertFail('une erreur de PHP arrête le parcours : '.get_class($e).': '.$e->getMessage());
			return;
		}

		sort($calls);

		$this->assertEquals([FixtureLib::F1, FixtureLib::F2], $calls, 'la structure qui suit celle en erreur est lue');
		$this->assertEquals(1, $failed, 'la structure en erreur est comptée');

	}

}
?>

<?php
namespace map;

/**
 * La passe de nuit du relief parcourt les structures actives : une structure déclarée sans base, dont la création s'est
 * arrêtée avant la base ou dont la base a disparu, ne l'arrête pas pour toutes celles qui la suivent.
 *
 * Décor : une structure active posée dans la transaction de la méthode, annulée ensuite, d'un identifiant qu'aucune
 * base ne porte, et la structure `FixtureLib::F1`, qui a la sienne.
 *
 * Lancement : dev/test package=map file=ReliefMissingDatabase
 */
class ReliefMissingDatabaseTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Structure::model();
	}

	public function testAStructureWithoutDatabaseDoesNotStopThePass(): void {

		// Écrite par le modèle : StructureLib::create() poserait la base que le cas veut absente
		$eStructure = new \structure\Structure([
			'name' => 'zztest relief sans base',
			'type' => \structure\Structure::PRODUCER,
			'status' => \structure\Structure::ACTIVE,
			'legalEmail' => 'zztest.relief@example.org',
		]);

		\structure\Structure::model()->insert($eStructure);

		$this->assertFalse(array_key_exists($eStructure['id'], \structure\StructureLib::getDatabasesWithTable(Zone::model()->getTable())), 'le décor : aucune base pour cette structure');

		try {
			$structures = ReliefLib::getStructures();
		} catch(\Throwable $e) {
			$structures = NULL;
			$this->assertTrue(FALSE, 'la passe ne lève pas sur une structure sans base : '.$e->getMessage());
		}

		if($structures !== NULL) {
			$this->assertFalse(in_array($eStructure['id'], $structures, TRUE), 'la structure sans base n\'est pas lue');
		}

	}

}
?>

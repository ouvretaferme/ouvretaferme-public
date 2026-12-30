<?php
namespace structure;

/**
 * Les ateliers et le système d'une structure se gardent 24 h en cache (`ProductionLib::deferred()`,
 * `SystemLib::deferred()`). Écrits dans la transaction d'un appelant, comme le formulaire du système le fait pour les
 * ateliers, leur cache s'efface aussi après la validation : une autre requête qui l'a rempli entre l'écriture et la
 * validation y a posé les lignes d'avant.
 *
 * La requête concurrente est jouée par l'écriture directe de la clé, pendant la transaction de l'appelant que le cas
 * ouvre au-dessus de celle du test, et valide pour que les effacements remis à la validation se jouent.
 *
 * Décor : la structure `FixtureLib::F1`, écrite dans la transaction de la méthode, annulée ensuite ; ses caches sont
 * effacés après.
 *
 * Lancement : dev/test package=structure file=ProductionCacheCommit
 */
class ProductionCacheCommitTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return Structure::model();
	}

	public function tearDown(): void {

		parent::tearDown();

		ProductionLib::deleteCache(new Structure(['id' => FixtureLib::F1]));
		SystemLib::deleteCache(new Structure(['id' => FixtureLib::F1]));

	}

	public function testProductionsAreReadAfterTheCallerCommits(): void {

		$eStructure = new Structure(['id' => FixtureLib::F1]);

		System::model()->beginTransaction();

			ProductionLib::replaceCollection($eStructure, new \Collection([
				new Production([
					'structure' => $eStructure,
					'fqn' => 'apiculture',
					'organic' => Production::NO,
				])
			]));

			// La lecture d'une autre requête, qui ne voit pas encore l'atelier
			\Cache::redis()->set('structure-production-'.$eStructure['id'], new \Collection(), 86400);

		System::model()->commit();

		$this->assertEquals(['apiculture'], ProductionLib::deferred($eStructure)->getColumn('fqn'), 'les ateliers relus après la validation sont ceux écrits');

	}

	public function testSystemIsReadAfterTheCallerCommits(): void {

		$eStructure = new Structure(['id' => FixtureLib::F1]);

		$eSystem = System::model()
			->select(['id', 'structure', 'totalArea'])
			->whereStructure($eStructure)
			->get();

		if($this->assertDecorPresent($eSystem->notEmpty(), 'le système de F1') === FALSE) {
			return;
		}

		$cSystemBefore = SystemLib::deferred($eStructure);

		$eSystem['totalArea'] = ($eSystem['totalArea'] === 7.5) ? 8.5 : 7.5;

		System::model()->beginTransaction();

			SystemLib::update($eSystem, ['totalArea']);

			// La lecture d'une autre requête, qui voit encore le système d'avant
			\Cache::redis()->set('system-'.$eStructure['id'], $cSystemBefore, 86400);

		System::model()->commit();

		$this->assertEquals($eSystem['totalArea'], SystemLib::deferred($eStructure)->first()['totalArea'], 'le système relu après la validation est celui écrit');

	}

}
?>

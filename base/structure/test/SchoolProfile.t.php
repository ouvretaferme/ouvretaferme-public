<?php
namespace structure;

/**
 * La fiche de la ferme école montre le système de sa source, jamais son identité : les ateliers sont copiés, mais pas
 * le texte libre que la source a écrit sur chacun.
 *
 * Décor : les fermes F1 (source) et F2 (cible) du décor des tests. La copie s'écrit dans la transaction de la
 * méthode, annulée ensuite, et les caches des deux fermes sont effacés après.
 *
 * Lancement : dev/test package=structure file=SchoolProfile
 */
class SchoolProfileTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return Structure::model();
	}

	public function tearDown(): void {

		parent::tearDown();

		foreach([FixtureLib::F1, FixtureLib::F2] as $id) {
			ProductionLib::deleteCache(new Structure(['id' => $id]));
			SystemLib::deleteCache(new Structure(['id' => $id]));
		}

	}

	public function testProductionDescriptionIsNotCopied(): void {

		$eStructureSource = new Structure(['id' => FixtureLib::F1]);
		$eStructureSchool = new Structure(['id' => FixtureLib::F2]);

		ProductionLib::replaceCollection($eStructureSource, new \Collection());

		ProductionLib::create(new Production([
			'structure' => $eStructureSource,
			'fqn' => 'apiculture',
			'organic' => Production::NO,
			'area' => 3,
			'description' => 'Nos ruches au lieu-dit des Associés',
		]));

		SchoolLib::placeProfile(FixtureLib::F1, FixtureLib::F2, []);

		$cProduction = Production::model()
			->select(['fqn', 'area', 'description'])
			->whereStructure($eStructureSchool)
			->getCollection();

		$this->assertEquals(1, $cProduction->count(), 'l\'atelier de la source est copié');
		$this->assertEquals('apiculture', $cProduction->first()['fqn'], 'avec ce qu\'il est');
		$this->assertEquals(3.0, $cProduction->first()['area'], 'et sa surface');
		$this->assertEquals(NULL, $cProduction->first()['description'], 'mais sans le texte libre que la source a écrit');

	}

}
?>

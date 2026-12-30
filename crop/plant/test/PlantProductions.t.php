<?php
namespace plant;

/**
 * La liste des ateliers d'une espèce (`Plant.productions`) s'écrit avec ses usages :
 *
 * - une espèce saisie à la main n'a aucun usage, donc une liste vide, et une espèce créée avec des usages a leurs ateliers ;
 * - une espèce que `PlantReferenceLib::createPlants()` ajoute au référentiel a les ateliers de ses usages, et son id revient à
 *   l'appelant ;
 * - la copie d'une structure neuve, comme celle d'une fournée, reprend la liste du référentiel.
 *
 * Le rattachement d'une espèce saisie se teste avec les fournées (`PlantReferenceSpreadTest`), une base qui n'a pas encore la
 * colonne dans `PlantProductionsLateTest`.
 *
 * Lancement : dev/test package=plant file=PlantProductions
 */
class PlantProductionsTest extends PlantFixtureTest {

	public function testACreatedPlantHasTheProductionsOfItsUsages(): void {

		$this->assertEquals([], $this->readProductions($this->createPlant()), 'saisie à la main, sans usage : aucun atelier');

		$ePlant = new Plant([
			'name' => 'Espèce du décor '.uniqid(),
			'structure' => $this->eStructure,
			'cycle' => Plant::ANNUAL,
			'usageFlower' => TRUE,
			'usageVegetable' => TRUE,
		]);

		PlantLib::create($ePlant);

		$this->assertEquals($this->getProductionIds(['maraichage', 'legume', 'fleur', 'horticulture']), $this->readProductions($ePlant), 'les ateliers des deux usages, dans l\'ordre du registre');

	}

	public function testABatchGivesItsProductionsToTheReferenceThenToTheCopies(): void {

		$suffix = uniqid();
		$fqn = 'zz-plante-'.$suffix;

		PlantReferenceLib::createFamilies(['famille-'.$suffix => ['name' => 'Famille '.$suffix]], TRUE);

		$plants = PlantReferenceLib::createPlants([
			$fqn => [
				'name' => 'L\'espèce "du décor" '.$suffix,
				'family' => 'famille-'.$suffix,
				'color' => '#d9a766',
				'cycle' => Plant::ANNUAL,
				'organ' => NULL,
				'usages' => ['usageField', 'usageMushroom'],
				'names' => ['zzplante'.$suffix],
				'accepted' => [],
			],
		], TRUE);

		$productionIds = $this->getProductionIds(['champignon', 'grande-culture', 'semence']);

		$ePlantReference = \reference\Plant::model()
			->select(\reference\Plant::getSelection())
			->whereFqn($fqn)
			->get();

		$this->assertEquals($ePlantReference['id'], $plants[$fqn]['ePlant']['id'], 'l\'id revient à l\'appelant');
		$this->assertEquals(
			['L\'espèce "du décor" '.$suffix, NULL, 0, NULL, [], [], \reference\Plant::ACTIVE, date('Y-m-d')],
			[$ePlantReference['name'], $ePlantReference['aliases'], $ePlantReference['storage'], $ePlantReference['oepp'], $ePlantReference['tagsAccepted'], $ePlantReference['criteria'], $ePlantReference['status'], $ePlantReference['createdAt']],
			'le reste de l\'espèce est celui d\'une espèce sans rien d\'autre'
		);
		$this->assertEquals($productionIds, $ePlantReference['productions'], 'les ateliers de ses usages');

		// Une structure sans aucune espèce : la transaction emporte ses copies
		$eStructure = new \structure\Structure([
			'id' => \structure\Structure::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'] + 1000,
		]);

		PlantLib::duplicateForStructure($eStructure);

		$read = fn(): array => Plant::model()
			->select(['fqn', 'productions'])
			->whereStructure($eStructure)
			->getCollection()
			->getColumn('productions', 'fqn');

		$this->assertEquals($productionIds, $read()[$fqn], 'la copie d\'une structure neuve');

		Plant::model()
			->whereStructure($eStructure)
			->whereFqn($fqn)
			->delete();

		$this->assertFalse(array_key_exists($fqn, $read()), 'l\'espèce n\'y est plus');

		// La fournée ne se copie que dans une structure servie
		if(array_key_exists('carotte', $read()) === FALSE) {
			PlantLib::create(new Plant(['name' => 'Carotte du décor', 'fqn' => 'carotte', 'structure' => $eStructure, 'cycle' => Plant::ANNUAL]));
		}

		PlantReferenceLib::spreadByStructure($eStructure, $plants, TRUE);

		$this->assertEquals($productionIds, $read()[$fqn], 'la copie d\'une fournée');

	}

	private function readProductions(Plant $ePlant): ?array {

		return Plant::model()
			->select(['productions'])
			->whereId($ePlant)
			->get()['productions'];

	}

}
?>

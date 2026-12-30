<?php
namespace animal;

/**
 * Drapeau fermé (`AnimalSetting::$open`), chaque route du package répond comme une page inexistante, avant toute lecture
 * et même pour celle qui gère la structure. La closure du produit se rend par `tearDown()`.
 *
 * Lancement : dev/test package=animal file=AnimalClosed
 */
class AnimalClosedTest extends AnimalFixtureTest {

	public function testEveryRouteIsMissing(): void {

		[$eStructure, $eUserManager] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$eSpecies = $this->getCopy($eStructure, 'poule');

		if($this->assertDecorPresent($eSpecies->notEmpty(), 'la poule recopiée du référentiel') === FALSE) {
			return;
		}

		$eBreed = new Breed(['structure' => $eStructure, 'species' => $eSpecies, 'name' => 'Race du test']);
		BreedLib::create($eBreed);

		AnimalSetting::$open = fn(): bool => FALSE;

		$structure = ['structure' => $eStructure['id']];
		$species = $structure + ['id' => $eSpecies['id']];
		$breed = $structure + ['id' => $eBreed['id']];

		$routes = [
			['species', '/ferme/{id}/elevage/especes', 'GET', [], ['id' => $eStructure['id']]],
			['species', '/ferme/{id}/elevage/especes/{status}', 'GET', [], ['id' => $eStructure['id'], 'status' => Species::INACTIVE]],
			['species', 'create', 'GET', $structure, []],
			['species', 'doCreate', 'POST', $structure + ['name' => 'Paon du test'], []],
			['species', 'update', 'GET', $species, []],
			['species', 'doUpdate', 'POST', $species + ['name' => 'Poule du test'], []],
			['species', 'doUpdateStatus', 'POST', $species + ['status' => Species::INACTIVE], []],
			['species', 'doDelete', 'POST', $species, []],
			['breed', 'index', 'GET', ['id' => $eStructure['id'], 'species' => $eSpecies['id']], []],
			['breed', 'doCreate', 'POST', $structure + ['species' => $eSpecies['id'], 'name' => 'Race fermée'], []],
			['breed', 'update', 'GET', $breed, []],
			['breed', 'doUpdate', 'POST', $breed + ['name' => 'Race fermée'], []],
			['breed', 'doDelete', 'POST', $breed, []],
		];

		foreach($routes as [$page, $action, $method, $request, $arguments]) {

			$result = $this->runPage($page, $action, $method, $eUserManager, post: $method === 'POST' ? $request : [], get: $method === 'GET' ? $request : [], arguments: $arguments);

			$this->assertTrue($result instanceof \NotExistsAction, $page.':'.$action.', drapeau fermé : page inexistante');

		}

		$this->open($eStructure);
		$this->assertTrue(Breed::model()->whereId($eBreed)->exists(), 'rien n\'est supprimé');
		$this->assertEquals(Species::ACTIVE, SpeciesLib::getById($eSpecies)['status'], 'ni désactivé');

	}

}
?>

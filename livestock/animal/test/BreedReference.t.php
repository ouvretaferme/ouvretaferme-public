<?php
namespace animal;

/**
 * Une race saisie se rattache à la race du référentiel que son nom désigne sous l'espèce du référentiel, comme une
 * variété (`plant\VarietyLib::setReference()`) ; renommée, elle s'en détache. Une race d'une espèce privée reste privée.
 * Le référentiel des races étant vide au départ, le cas pose la sienne dans la transaction.
 *
 * Lancement : dev/test package=animal file=BreedReference
 */
class BreedReferenceTest extends AnimalFixtureTest {

	public function testBreedAttachesByName(): void {

		[$eStructure] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$eSpecies = $this->getCopy($eStructure, 'poule');

		if($this->assertDecorPresent($eSpecies->notEmpty(), 'la poule recopiée du référentiel') === FALSE) {
			return;
		}

		$eBreedReference = new \reference\AnimalBreed([
			'species' => $eSpecies['reference'],
			'name' => 'Marans du test',
			'fqn' => 'poule-marans-du-test',
		]);

		\reference\AnimalBreed::model()->insert($eBreedReference);

		$eBreed = new Breed(['structure' => $eStructure, 'species' => $eSpecies, 'name' => 'Marans du test']);
		BreedLib::create($eBreed);

		$eBreed = BreedLib::getById($eBreed);

		$this->assertEquals('poule-marans-du-test', $eBreed['fqn'], 'la race prend le code du référentiel');
		$this->assertEquals($eBreedReference['id'], $eBreed['reference']['id'], 'et son lien');

		$eBreed['name'] = 'Marans maison';
		BreedLib::update($eBreed, ['name']);

		$eBreed = BreedLib::getById($eBreed);

		$this->assertEquals(NULL, $eBreed['fqn'], 'renommée, elle se détache');
		$this->assertTrue($eBreed['reference']->empty());

		$eSpeciesPrivate = $this->createSpecies($eStructure, 'Paon du test');

		$eBreedPrivate = new Breed(['structure' => $eStructure, 'species' => $eSpeciesPrivate, 'name' => 'Marans du test']);
		BreedLib::create($eBreedPrivate);

		$this->assertEquals(NULL, BreedLib::getById($eBreedPrivate)['fqn'], 'sous une espèce privée, le même nom reste privé');

	}

}
?>

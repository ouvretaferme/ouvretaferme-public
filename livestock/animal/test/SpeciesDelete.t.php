<?php
namespace animal;

/**
 * Une copie du référentiel se désactive sans se supprimer ; une espèce privée se supprime une fois ses races retirées.
 * Le refus vient de `SpeciesLib::delete()`, qui recompte les races au moment du geste : `FailAction`, avec son message.
 *
 * Lancement : dev/test package=animal file=SpeciesDelete
 */
class SpeciesDeleteTest extends AnimalFixtureTest {

	public function testCopyRefused(): void {

		[$eStructure, $eUserManager] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$eSpecies = $this->getCopy($eStructure, 'poule');

		if($this->assertDecorPresent($eSpecies->notEmpty(), 'la poule recopiée du référentiel') === FALSE) {
			return;
		}

		$action = $this->runPage('species', 'doDelete', 'POST', $eUserManager, post: ['structure' => $eStructure['id'], 'id' => $eSpecies['id']]);
		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Species::deleteUsed'), 'la copie ne se supprime pas, avec son message');

		$this->open($eStructure);
		$this->assertTrue(Species::model()->whereId($eSpecies)->exists(), 'elle reste');

		$this->assertTrue($this->runPage('species', 'doUpdateStatus', 'POST', $eUserManager, post: ['structure' => $eStructure['id'], 'id' => $eSpecies['id'], 'status' => Species::INACTIVE]) instanceof \ViewAction, 'elle se désactive');

		$this->open($eStructure);
		$this->assertEquals(Species::INACTIVE, SpeciesLib::getById($eSpecies)['status']);

	}

	public function testPrivateAcceptedOnceEmpty(): void {

		[$eStructure, $eUserManager] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$eSpecies = $this->createSpecies($eStructure, 'Paon du test');

		$eBreed = new Breed(['structure' => $eStructure, 'species' => $eSpecies, 'name' => 'Bleu du test']);
		BreedLib::create($eBreed);

		$post = ['structure' => $eStructure['id'], 'id' => $eSpecies['id']];

		$action = $this->runPage('species', 'doDelete', 'POST', $eUserManager, post: $post);
		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Species::deleteUsed'), 'une espèce privée qui porte une race ne se supprime pas, avec son message');

		$this->open($eStructure);
		BreedLib::delete($eBreed);

		$this->assertTrue($this->runPage('species', 'doDelete', 'POST', $eUserManager, post: $post) instanceof \ViewAction, 'sans race, elle se supprime');

		$this->open($eStructure);
		$this->assertFalse(Species::model()->whereId($eSpecies)->exists(), 'la ligne est partie');

	}

}
?>

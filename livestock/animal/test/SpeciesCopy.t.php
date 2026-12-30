<?php
namespace animal;

/**
 * La recopie du référentiel chez une structure (`SpeciesLib::duplicateMissing()`) : une structure sans espèce reçoit
 * tout le référentiel, une seconde recopie n'ajoute rien, une espèce privée reste et une espèce privée nommée comme une
 * espèce du référentiel lui garde sa place. Référentiel absent ou vide : aucune ligne, aucune erreur.
 *
 * Lancement : dev/test package=animal file=SpeciesCopy
 */
class SpeciesCopyTest extends AnimalFixtureTest {

	public function testCopyGivesTheWholeReferential(): void {

		[$eStructure] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$references = \reference\AnimalSpecies::model()->count();

		if($this->assertDecorPresent($references > 0, 'le référentiel des espèces élevées, semé par migration/2026-12-18-elevage-referentiel') === FALSE) {
			return;
		}

		Breed::model()->whereStructure($eStructure)->delete();
		Species::model()->whereStructure($eStructure)->delete();

		$this->createSpecies($eStructure, 'Paon');

		SpeciesLib::duplicateMissing($eStructure);

		$this->assertEquals($references + 1, $this->count($eStructure), 'le référentiel entier, à côté de l\'espèce privée');
		$this->assertEquals($references, Species::model()->whereStructure($eStructure)->whereFqn('!=', NULL)->whereReference('!=', NULL)->count(), 'chaque copie porte son code et son lien au référentiel');

		SpeciesLib::duplicateMissing($eStructure);

		$this->assertEquals($references + 1, $this->count($eStructure), 'une seconde recopie n\'ajoute rien');

	}

	public function testPrivateNamesakeKeepsItsPlace(): void {

		[$eStructure] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$eSpeciesPoule = \reference\AnimalSpecies::model()
			->select('id')
			->whereFqn('poule')
			->get();

		if($this->assertDecorPresent($eSpeciesPoule->notEmpty(), 'la poule du référentiel') === FALSE) {
			return;
		}

		Breed::model()->whereStructure($eStructure)->delete();
		Species::model()->whereStructure($eStructure)->delete();

		$eSpecies = $this->createSpecies($eStructure, 'poule');

		SpeciesLib::duplicateMissing($eStructure);

		$this->assertEquals(1, Species::model()->whereStructure($eStructure)->whereName('poule')->count(), 'une seule poule');
		$this->assertEquals(NULL, SpeciesLib::getById($eSpecies)['fqn'], 'l\'espèce privée reste privée');
		$this->assertFalse(Species::model()->whereStructure($eStructure)->whereFqn('poule')->exists(), 'la poule du référentiel n\'est pas recopiée');

	}

	public function testMissingThenEmptyReferentialCopiesNothing(): void {

		[$eStructure] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		Breed::model()->whereStructure($eStructure)->delete();
		Species::model()->whereStructure($eStructure)->delete();

		$redirected = \ModuleModel::getRedirectedModules();

		try {

			// Une base sans la table du référentiel : celle de la structure
			\ModuleModel::redirectModules($redirected + ['reference\\AnimalSpecies' => Species::model()->getDatabase()]);

			SpeciesLib::duplicateMissing($eStructure);

		} finally {
			\ModuleModel::redirectModules($redirected);
		}

		$this->assertEquals(0, $this->count($eStructure), 'référentiel absent : aucune ligne');

		\reference\AnimalBreed::model()->all()->delete();
		\reference\AnimalSpecies::model()->all()->delete();

		SpeciesLib::duplicateMissing($eStructure);

		$this->assertEquals(0, $this->count($eStructure), 'référentiel vide : aucune ligne');

	}

	private function count(\structure\Structure $eStructure): int {
		return Species::model()->whereStructure($eStructure)->count();
	}

}
?>

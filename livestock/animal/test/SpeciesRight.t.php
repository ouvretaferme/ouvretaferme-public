<?php
namespace animal;

/**
 * Qui lit et qui écrit les espèces et les races : un membre qui écrit à la structure lit l'écran sans rien y changer,
 * celle qui la gère ajoute une espèce et une race, et une race ne se pose pas sur une espèce que la structure n'a pas.
 * L'atelier d'une espèce est un atelier d'élevage du référentiel.
 *
 * Lancement : dev/test package=animal file=SpeciesRight
 */
class SpeciesRightTest extends AnimalFixtureTest {

	public function testMemberReadsManagerWrites(): void {

		[$eStructure, $eUserManager, $eUserMember] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$this->assertTrue($this->runPage('species', '/ferme/{id}/elevage/especes', 'GET', $eUserMember, arguments: ['id' => $eStructure['id']]) instanceof \ViewAction, 'le membre lit l\'écran');

		$post = ['structure' => $eStructure['id'], 'name' => 'Paon du test', 'color' => '#1f6f8f', 'production' => ''];

		$this->assertTrue($this->runPage('species', 'doCreate', 'POST', $eUserMember, post: $post) instanceof \NotAllowedAction, 'le membre n\'ajoute pas d\'espèce');

		$this->open($eStructure);
		$this->assertFalse(Species::model()->whereStructure($eStructure)->whereName('Paon du test')->exists(), 'aucune ligne écrite');

		$this->assertTrue($this->runPage('species', 'doCreate', 'POST', $eUserManager, post: $post) instanceof \ViewAction, 'la gérante ajoute l\'espèce');

		$this->open($eStructure);
		$eSpecies = Species::model()
			->select('id')
			->whereStructure($eStructure)
			->whereName('Paon du test')
			->get();

		$this->assertTrue($eSpecies->notEmpty(), 'l\'espèce est écrite');

		$postBreed = ['structure' => $eStructure['id'], 'species' => $eSpecies['id'], 'name' => 'Bleu du test'];

		$this->assertTrue($this->runPage('breed', 'doCreate', 'POST', $eUserMember, post: $postBreed) instanceof \NotAllowedAction, 'le membre n\'ajoute pas de race');
		$this->assertTrue($this->runPage('breed', 'doCreate', 'POST', $eUserManager, post: $postBreed) instanceof \ViewAction, 'la gérante ajoute la race');

		$this->open($eStructure);
		$this->assertEquals(1, BreedLib::countBySpecies(new Species(['id' => $eSpecies['id'], 'structure' => $eStructure])), 'la race est écrite');

	}

	public function testBreedRefusedOnAnotherSpecies(): void {

		[$eStructure, $eUserManager] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$lastId = (int)Species::model()->getValue(new \Sql('MAX(id)'));

		$this->assertTrue($this->runPage('breed', 'doCreate', 'POST', $eUserManager, post: ['structure' => $eStructure['id'], 'species' => $lastId + 1000, 'name' => 'Race orpheline']) instanceof \NotExistsAction, 'une espèce absente de la structure est refusée avant l\'action');

		$this->open($eStructure);
		$this->assertFalse(Breed::model()->whereStructure($eStructure)->whereName('Race orpheline')->exists(), 'aucune ligne écrite');

		$eSpecies = $this->createSpecies($eStructure, 'Paon du test');

		$this->assertTrue($this->runPage('breed', 'index', 'GET', $eUserManager, get: ['id' => $eStructure['id'], 'species' => $eSpecies['id']]) instanceof \ViewAction, 'la liste des races se lit sur sa structure');

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$eUserOther = \user\UserLib::getByEmail('decor.f2.admin@example.org');

		if($this->assertDecorPresent($eStructureOther->notEmpty() and $eUserOther->notEmpty(), 'la structure F2 du décor et son administrateur') === FALSE) {
			return;
		}

		$this->assertTrue($this->runPage('breed', 'doCreate', 'POST', $eUserOther, post: ['structure' => $eStructure['id'], 'species' => $eSpecies['id'], 'name' => 'Race venue d\'ailleurs']) instanceof \NotAllowedAction, 'le gérant d\'une autre structure n\'écrit pas chez elle');

	}

	public function testProductionIsAnAnimalAtelier(): void {

		[$eStructure] = $this->getF1();

		if($eStructure->empty()) {
			return;
		}

		$eProductionPlant = \reference\ProductionLib::getAll()->find(fn($e) => $e['domain'] !== \reference\Production::ANIMAL)->first();
		$eProductionAnimal = SpeciesLib::getProductions()->first();

		if($this->assertDecorPresent($eProductionPlant !== NULL and $eProductionAnimal !== NULL, 'un atelier d\'élevage et un autre atelier au référentiel') === FALSE) {
			return;
		}

		$fw = new \FailWatch();

		$eSpecies = new Species(['structure' => $eStructure, 'fqn' => NULL]);
		$eSpecies->build(['name', 'color', 'production'], ['name' => 'Paon', 'color' => '#1f6f8f', 'production' => $eProductionPlant['id']]);

		$this->assertTrue($fw->has('Species::production.check'), 'un atelier hors de l\'élevage est refusé');

		$fw = new \FailWatch();

		$eSpecies = new Species(['structure' => $eStructure, 'fqn' => NULL]);
		$eSpecies->build(['name', 'color', 'production'], ['name' => 'Paon', 'color' => '#1f6f8f', 'production' => $eProductionAnimal['id']]);

		$this->assertFalse($fw->ko(), 'un atelier d\'élevage est accepté');

		$fw = new \FailWatch();

		$eSpecies = new Species(['structure' => $eStructure, 'fqn' => NULL]);
		$eSpecies->build(['name', 'color', 'production'], ['name' => 'Paon', 'color' => '#1f6f8f', 'production' => '']);

		$this->assertFalse($fw->ko(), 'aucun atelier est accepté');

	}

}
?>

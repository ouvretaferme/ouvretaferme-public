<?php
namespace animal;

/**
 * Le référentiel des espèces élevées tel que la base le porte : chaque espèce cite un atelier du domaine ANIMAL de
 * `reference\Production`, ou aucun. `ProductionFqn` ne lit pas les ateliers que cite le script de `migration/`, et
 * `build()` ne passe pas sur un semis : ce test lit la base, ce n'est pas une sentinelle.
 *
 * Le référentiel des races est vide tant qu'aucune migration n'en sème : une lecture de la base seule n'y montrerait
 * rien. Chaque contrôle se joue donc aussi sur une ligne fautive et sa voisine juste, posées dans la transaction, qui
 * montrent qu'il sait relever la faute.
 *
 * Lancement : dev/test package=animal file=SpeciesReference
 */
class SpeciesReferenceTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return \reference\AnimalSpecies::model();
	}

	public function testEverySpeciesCitesAnAnimalAtelier(): void {

		$count = \reference\AnimalSpecies::model()
			->whereProduction('!=', NULL)
			->count();

		if($this->assertDecorPresent($count > 0, 'le référentiel des espèces élevées et leurs ateliers, semé par migration/2026-12-18-elevage-referentiel') === FALSE) {
			return;
		}

		$this->assertEquals([], $this->getSpeciesMisplaced(), 'espèce du référentiel qui cite un atelier hors de l\'élevage, ou absent');

		$eProductionAnimal = $this->getProduction(\reference\Production::ANIMAL);
		$eProductionCrop = $this->getProduction(\reference\Production::CROP);

		if($this->assertDecorPresent($eProductionAnimal->notEmpty() and $eProductionCrop->notEmpty(), 'un atelier d\'élevage et un atelier de culture au référentiel') === FALSE) {
			return;
		}

		$this->createSpecies('zztest-elevage', $eProductionAnimal);
		$this->createSpecies('zztest-sans-atelier', new \reference\Production());
		$this->createSpecies('zztest-culture', $eProductionCrop);

		$this->assertEquals(['zztest-culture'], $this->getSpeciesMisplaced(), 'une espèce qui cite un atelier de culture se relève, pas ses voisines');

	}

	public function testEveryBreedFqnStartsWithItsSpecies(): void {

		$this->assertEquals([], $this->getBreedsMisnamed(), 'race du référentiel dont le code ne commence pas par celui de son espèce');

		$eSpecies = $this->createSpecies('zztest-elevage', new \reference\Production());

		$this->createBreed($eSpecies, 'zztest-elevage-juste');
		$this->createBreed($eSpecies, 'zztest-autre-fautive');
		$this->createBreed($eSpecies, 'zztest-elevagefautive');

		$this->assertEquals(['zztest-autre-fautive', 'zztest-elevagefautive'], $this->getBreedsMisnamed(), 'une race qui ne porte pas le code de son espèce se relève, pas sa voisine');

	}

	/** Les espèces dont l'atelier cité n'est pas un atelier d'élevage, par leur code. */
	private function getSpeciesMisplaced(): array {

		return array_values(\reference\AnimalSpecies::model()
			->select(['fqn', 'production' => ['domain']])
			->sort('fqn')
			->getCollection()
			->find(fn($eSpecies) => $eSpecies['production']->notEmpty() and ($eSpecies['production']['domain'] ?? NULL) !== \reference\Production::ANIMAL)
			->getColumn('fqn'));

	}

	/** Les races dont le code ne commence pas par celui de leur espèce, par leur code. */
	private function getBreedsMisnamed(): array {

		return array_values(\reference\AnimalBreed::model()
			->select(['fqn', 'species' => ['fqn']])
			->sort('fqn')
			->getCollection()
			->find(fn($eBreed) => str_starts_with($eBreed['fqn'], $eBreed['species']['fqn'].'-') === FALSE)
			->getColumn('fqn'));

	}

	private function getProduction(string $domain): \reference\Production {

		return \reference\Production::model()
			->select('id')
			->whereDomain($domain)
			->sort('id')
			->get();

	}

	// Sans `build()`, comme le script de `migration/`, seul à écrire dans le référentiel.
	private function createSpecies(string $fqn, \reference\Production $eProduction): \reference\AnimalSpecies {

		$eSpecies = new \reference\AnimalSpecies([
			'name' => $fqn,
			'fqn' => $fqn,
			'production' => $eProduction,
		]);

		\reference\AnimalSpecies::model()->insert($eSpecies);

		return $eSpecies;

	}

	// Sans `build()`, pour la même raison.
	private function createBreed(\reference\AnimalSpecies $eSpecies, string $fqn): void {

		$eBreed = new \reference\AnimalBreed([
			'species' => $eSpecies,
			'name' => $fqn,
			'fqn' => $fqn,
		]);

		\reference\AnimalBreed::model()->insert($eBreed);

	}

}
?>

<?php
namespace plant;

/**
 * Une espèce se trouve par un de ses autres noms (`aliases`), tapé sans ses majuscules ni ses accents :
 *
 * - parmi les espèces d'une structure (`PlantLib::getFromQuery()`) ;
 * - au référentiel, pour un relevé de prix (`PlantLib::getReferenceFromQuery()`) ;
 * - au référentiel, pour un essai ou une étiquette du forum (`\reference\PlantLib::search()`).
 *
 * Décor : des espèces posées dans la transaction, leurs noms portant un aléa.
 *
 * Lancement : dev/test package=plant file=PlantAliasSearch
 */
class PlantAliasSearchTest extends PlantFixtureTest {

	/** Le mot que portent tous les noms du décor, pour ne lire que lui dans une base partagée. */
	private function getWord(): string {
		return $this->once('word', fn() => 'zz'.uniqid());
	}

	/** Ce qu'une personne tape pour l'alias « Zz… Élan » : tel quel, en minuscules, en majuscules, puis sans l'accent. */
	private function getQueries(): array {

		$word = $this->getWord();

		return [
			ucfirst($word).' Élan',
			$word.' élan',
			mb_strtoupper($word).' ÉLAN',
			$word.' elan',
		];

	}

	private function createNamed(string $name, ?string $aliases): Plant {

		// build() ne laisse pas saisir d'autres noms : une copie du référentiel les tient de lui.
		$ePlant = new Plant([
			'name' => $name,
			'aliases' => $aliases,
			'structure' => $this->eStructure,
			'cycle' => Plant::ANNUAL,
		]);

		PlantLib::create($ePlant);

		return $ePlant;

	}

	private function createNamedGlobal(string $name, ?string $aliases): \reference\Plant {

		// build() validerait une saisie, et le référentiel n'en a aucune.
		$ePlant = new \reference\Plant([
			'name' => $name,
			'fqn' => toFqn($name),
			'aliases' => $aliases,
			'storage' => 0,
			'cycle' => \reference\Plant::ANNUAL,
		]);

		\reference\PlantLib::create($ePlant);

		return $ePlant;

	}

	public function testAStructureFindsItsPlantByAnotherName(): void {

		$suffix = uniqid();

		$ePlant = $this->createNamed('Périlla '.$suffix, 'Autre nom, '.ucfirst($this->getWord()).' Élan');
		$this->createNamed('Voisine '.$suffix, ucfirst($this->getWord()).' Orme');

		foreach($this->getQueries() as $query) {
			$this->assertEquals([$ePlant['id']], array_values(PlantLib::getFromQuery($query, $this->eStructure, properties: ['id', 'name'])->getColumn('id')), '« '.$query.' » ne trouve que l\'espèce qui porte cet autre nom');
		}

	}

	public function testTheReferenceIsFoundByAnotherName(): void {

		$suffix = uniqid();

		$ePlant = $this->createNamedGlobal('Périlla '.$suffix, 'Autre nom, '.ucfirst($this->getWord()).' Élan');
		$this->createNamedGlobal('Voisine '.$suffix, ucfirst($this->getWord()).' Orme');

		foreach($this->getQueries() as $query) {
			$this->assertEquals([$ePlant['id']], array_values(PlantLib::getReferenceFromQuery($query)->getColumn('id')), '« '.$query.' » pour un relevé de prix');
			$this->assertEquals([$ePlant['id']], array_values(\reference\PlantLib::search($query, 10)->getColumn('id')), '« '.$query.' » pour un essai');
		}

	}

	/** Le nom qui commence par la recherche, puis celui qui la contient, puis les autres noms, sans égard à leur casse. */
	public function testAnotherNameRanksAfterTheName(): void {

		$word = $this->getWord();
		$suffix = uniqid();

		$this->createNamed('B '.$suffix, $word);
		$this->createNamed('A '.$suffix, ucfirst($word));
		$this->createNamed('Zone '.$word, NULL);
		$this->createNamed(ucfirst($word).' en tête', NULL);

		$this->assertEquals(
			[ucfirst($word).' en tête', 'Zone '.$word, 'A '.$suffix, 'B '.$suffix],
			array_values(PlantLib::getFromQuery($word, $this->eStructure, properties: ['id', 'name'])->getColumn('name'))
		);

	}

}
?>

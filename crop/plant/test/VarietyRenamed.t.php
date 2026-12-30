<?php
namespace plant;

/**
 * Une variété se rattache à la variété du référentiel que son nom désigne (`VarietyLib::setReference()`). Renommée, elle
 * suit son nouveau nom : la référence de ce nom, ou plus de référence quand le référentiel ne le connait pas. L'avis
 * recopié dans la table commune des votes suit avec elle, et la culture du registre phytosanitaire aussi.
 *
 * Une autre graphie du même nom n'est pas un renommage, et l'enregistrement de la fiche avec le même nom non plus : la
 * référence reste, même quand le référentiel ne connait plus ce nom.
 *
 * Le référentiel lu ici est posé par le test : une espèce, deux variétés et leur nom.
 *
 * Lancement : dev/test package=plant file=VarietyRenamed
 */
class VarietyRenamedTest extends PlantFixtureTest {

	private const string FIRST = 'Première du décor';
	private const string SECOND = 'Seconde du décor';

	private Plant $ePlantCopy;
	private \reference\PlantVariety $ePlantVarietyFirst;
	private \reference\PlantVariety $ePlantVarietySecond;

	public function setUp(): void {

		parent::setUp();

		$ePlantReference = $this->createPlantGlobal();

		$this->ePlantVarietyFirst = $this->createReference($ePlantReference, self::FIRST, 11111);
		$this->ePlantVarietySecond = $this->createReference($ePlantReference, self::SECOND, 22222);

		$this->ePlantCopy = $this->createPlant();
		$this->ePlantCopy['reference'] = $ePlantReference;

		// Hors de build() : seule la copie du référentiel pose la référence d'une espèce, aucun formulaire
		Plant::model()
			->select('reference')
			->update($this->ePlantCopy);

	}

	public function testRenamedTakesTheReferenceOfItsNewName(): void {

		$eVariety = $this->createNamed(self::FIRST);

		$this->assertReference($this->ePlantVarietyFirst, $eVariety, 'témoin : créée sous le premier nom');

		$this->rename($eVariety, self::SECOND);

		$this->assertReference($this->ePlantVarietySecond, $eVariety, 'renommée');

	}

	public function testRenamedOutsideTheReferenceIsDetached(): void {

		$eVariety = $this->createNamed(self::FIRST);

		$this->rename($eVariety, 'Semence de la voisine');

		$this->assertReference(new \reference\PlantVariety(), $eVariety, 'renommée hors du référentiel');

		$this->rename($eVariety, self::SECOND);

		$this->assertReference($this->ePlantVarietySecond, $eVariety, 'renommée de nouveau, sous un nom connu');

	}

	public function testAnotherSpellingKeepsTheReference(): void {

		$eVariety = $this->createNamed(self::FIRST);

		// Le référentiel perd ce nom : seul le lien déjà posé dit encore la référence
		\reference\PlantVarietyName::model()
			->whereVariety($this->ePlantVarietyFirst)
			->delete();

		$this->rename($eVariety, 'PREMIERE du decor');

		$this->assertReference($this->ePlantVarietyFirst, $eVariety, 'la casse et les accents ne changent pas la variété');

		$eVariety['stock'] = 12;
		VarietyLib::update($eVariety, ['name', 'stock']);

		$this->assertReference($this->ePlantVarietyFirst, $eVariety, 'la fiche enregistrée sans changer le nom');

	}

	public function testRatingFollowsTheReference(): void {

		$eVariety = $this->createNamed(self::FIRST);

		$eVariety['ratingOverall'] = 4;
		VarietyLib::update($eVariety, ['ratingOverall']);
		VarietyLib::updateRatingStatus($eVariety, Variety::RATED);

		$this->assertEquals($this->ePlantVarietyFirst['id'], $this->getRatingReference($eVariety), 'témoin : l\'avis compte pour la première');

		$this->rename($eVariety, self::SECOND);

		$this->assertEquals($this->ePlantVarietySecond['id'], $this->getRatingReference($eVariety), 'l\'avis compte pour la seconde');

	}

	public function testPhytosanitaryCropFollowsTheReference(): void {

		$eVariety = $this->createNamed(self::FIRST);

		$this->assertEquals(11111, VarietyLib::getOeppInherited($this->read($eVariety), $this->ePlantCopy), 'témoin : la culture de la première');

		$this->rename($eVariety, self::SECOND);

		$this->assertEquals(22222, VarietyLib::getOeppInherited($this->read($eVariety), $this->ePlantCopy), 'la culture de la seconde');

	}

	private function rename(Variety $eVariety, string $name): void {

		$eVariety['name'] = $name;

		$fw = new \FailWatch();

		VarietyLib::update($eVariety, ['name']);

		$this->assertTrue($fw->ok(), 'le nom « '.$name.' » est refusé');

	}

	private function read(Variety $eVariety): Variety {

		return Variety::model()
			->select(['id', 'structure', 'name', 'fqn', 'reference'])
			->whereStructure($this->eStructure)
			->whereId($eVariety)
			->get();

	}

	private function assertReference(\reference\PlantVariety $ePlantVarietyExpected, Variety $eVariety, string $case): void {

		$eVarietySaved = $this->read($eVariety);

		$this->assertEquals($ePlantVarietyExpected->notEmpty() ? $ePlantVarietyExpected['id'] : NULL, $eVarietySaved['reference']->notEmpty() ? $eVarietySaved['reference']['id'] : NULL, $case.' : la référence');
		$this->assertEquals($ePlantVarietyExpected->notEmpty() ? $ePlantVarietyExpected['fqn'] : NULL, $eVarietySaved['fqn'], $case.' : son code');

	}

	private function getRatingReference(Variety $eVariety): ?int {

		$eVarietyRating = \aggregate\VarietyRating::model()
			->select('reference')
			->whereStructure($this->eStructure)
			->whereVariety($eVariety)
			->get();

		return ($eVarietyRating->notEmpty() and $eVarietyRating['reference']->notEmpty()) ? $eVarietyRating['reference']['id'] : NULL;

	}

	private function createNamed(string $name): Variety {

		$eVariety = new Variety([
			'name' => $name,
			'structure' => $this->eStructure,
			'plant' => $this->ePlantCopy,
			'supplierSeed' => new \work\Supplier(),
			'supplierPlant' => new \work\Supplier(),
		]);

		VarietyLib::create($eVariety);

		return $eVariety;

	}

	/** Une variété du référentiel et sa graphie, avec sa culture au registre phytosanitaire. */
	private function createReference(\reference\Plant $ePlantReference, string $name, int $oepp): \reference\PlantVariety {

		// build() validerait une saisie, et le référentiel n'en a aucune : le décor veut ces valeurs exactement.
		$eVarietyReference = new \reference\PlantVariety([
			'name' => $name,
			'fqn' => toFqn($name.' '.uniqid()),
			'plant' => $ePlantReference,
			'tags' => [],
			'oepp' => $oepp,
		]);

		\reference\PlantVarietyLib::create($eVarietyReference);

		\reference\PlantVarietyNameLib::create(new \reference\PlantVarietyName([
			'variety' => $eVarietyReference,
			'plant' => $ePlantReference,
			'name' => $name,
			'searchKey' => \reference\PlantVarietyNameLib::getSearchKey($name),
			'sortKey' => \reference\PlantVarietyNameLib::getSortKey($name),
		]));

		return $eVarietyReference;

	}

}
?>

<?php
namespace animal;

class BreedLib extends BreedCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function countBySpecies(Species $eSpecies): int {

		$eSpecies->expects(['structure']);

		return Breed::model()
			->whereStructure($eSpecies['structure'])
			->whereSpecies($eSpecies)
			->count();

	}

	public static function getBySpecies(Species $eSpecies): \Collection {

		$eSpecies->expects(['structure']);

		return Breed::model()
			->select(Breed::getSelection())
			->whereStructure($eSpecies['structure'])
			->whereSpecies($eSpecies)
			->sort('name')
			->getCollection();

	}

	/**
	 * Rattache une race à la race du référentiel que son nom désigne sous l'espèce du référentiel, comme une variété
	 * (`plant\VarietyLib::setReference()`). Une espèce privée n'a pas de races de référence.
	 */
	public static function setReference(Breed $e): void {

		$e->expects(['species', 'name']);

		$e['fqn'] = NULL;
		$e['reference'] = new \reference\AnimalBreed();

		$eSpeciesReference = Species::model()
			->select('reference')
			->whereStructure($e['structure'])
			->whereId($e['species'])
			->getValue('reference');

		if($eSpeciesReference === NULL or $eSpeciesReference->empty()) {
			return;
		}

		$eBreedReference = \reference\AnimalBreed::model()
			->select(['id', 'fqn'])
			->whereSpecies($eSpeciesReference)
			->whereName($e['name'])
			->get();

		if($eBreedReference->notEmpty()) {
			$e['fqn'] = $eBreedReference['fqn'];
			$e['reference'] = $eBreedReference;
		}

	}

	public static function create(Breed $e): void {

		self::setReference($e);

		try {
			parent::create($e);
		} catch(\DuplicateException) {
			Breed::fail('name.duplicate');
		}

	}

	public static function update(Breed $e, array $properties): void {

		if(in_array('name', $properties, TRUE)) {
			self::setReference($e);
			$properties = array_merge($properties, ['fqn', 'reference']);
		}

		try {
			parent::update($e, $properties);
		} catch(\DuplicateException) {
			Breed::fail('name.duplicate');
		}

	}

}
?>

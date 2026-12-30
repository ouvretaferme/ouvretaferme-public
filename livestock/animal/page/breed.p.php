<?php
// Fermé, le package répond comme une page inexistante à chaque route, avant toute lecture.
$checkOpen = function(): void {

	if(\animal\AnimalSetting::isOpen() === FALSE) {
		throw new NotExistsAction();
	}

};

new \structure\StructurePage(fn() => $checkOpen())
	->applyElement(fn($data, \structure\Structure $e) => \structure\StructureLib::connectDatabase($e, migrate: $e->canRead()))
	->read('index', function($data) {

		// canRead() juge l'espèce sur sa propre structure, pas sur celle de la page
		$data->eSpecies = \animal\SpeciesLib::getById(GET('species'))
			->validate('canRead')
			->validateProperty('structure', $data->e);

		$data->cBreed = \animal\BreedLib::getBySpecies($data->eSpecies);

		throw new ViewAction($data);

	}, validate: ['canWrite']);

new \animal\BreedPage(function($data) use($checkOpen) {

		$checkOpen();

		\structure\StructureLib::load($data)->validate('canManage');

	})
	->getCreateElement(function($data) {

		// L'espèce se lit dans la base de la structure ouverte, avant l'action : un identifiant d'une autre base n'y
		// désigne rien de sûr, et un refus levé dans `build()` laisserait la route passer ses contrôles.
		$eSpecies = \animal\SpeciesLib::getById(INPUT('species'))->validateProperty('structure', $data->eStructure);

		return new \animal\Breed([
			'structure' => $data->eStructure,
			'species' => $eSpecies,
		]);

	})
	->doCreate(fn($data) => throw new ViewAction($data));

new \animal\BreedPage(function($data) use($checkOpen) {

		$checkOpen();

		\structure\StructureLib::load($data);

	})
	->applyElement(function($data, \animal\Breed $e) {

		$e->validate('canWrite');

		$e['structure'] = $data->eStructure;

		$data->eStructure->validate('active');

	})
	->update()
	->doUpdate(fn($data) => throw new ViewAction($data))
	->doDelete(fn($data) => throw new ViewAction($data));
?>

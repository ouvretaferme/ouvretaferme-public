<?php
// Fermé, le package répond comme une page inexistante à chaque route, avant toute lecture.
$checkOpen = function(): void {

	if(\animal\AnimalSetting::isOpen() === FALSE) {
		throw new NotExistsAction();
	}

};

new \structure\StructurePage(fn() => $checkOpen())
	->applyElement(fn($data, \structure\Structure $e) => \structure\StructureLib::connectDatabase($e, migrate: $e->canRead()))
	->read(['/ferme/{id}/elevage/especes', '/ferme/{id}/elevage/especes/{status}'], function($data) {

		$data->species = \animal\SpeciesLib::countByStructure($data->e);
		$data->status = GET('status', [\animal\Species::ACTIVE, \animal\Species::INACTIVE], \animal\Species::ACTIVE);

		if(
			get_exists('status') and
			$data->species[\animal\Species::INACTIVE] === 0
		) {
			throw new RedirectAction(\animal\SpeciesUi::urlManage($data->e));
		}

		$data->cSpecies = \animal\SpeciesLib::getByStructure($data->e, $data->status);

		// Pour le template Structure
		$data->eStructure = $data->e;

		throw new ViewAction($data, ':manage');

	}, validate: ['canWrite']);

new \animal\SpeciesPage(function($data) use($checkOpen) {

		$checkOpen();

		\structure\StructureLib::load($data);

	})
	->getCreateElement(function($data) {

		return new \animal\Species([
			'structure' => $data->eStructure,
			'fqn' => NULL,
		]);

	})
	->create(function($data) {

		$data->e['cProduction'] = \animal\SpeciesLib::getProductions();

		throw new ViewAction($data);

	})
	->doCreate(fn($data) => throw new ViewAction($data));

new \animal\SpeciesPage(function($data) use($checkOpen) {

		$checkOpen();

		\structure\StructureLib::load($data);

	})
	->applyElement(function($data, \animal\Species $e) {

		$e->validate('canWrite');

		$e['structure'] = $data->eStructure;
		$e['breeds'] = \animal\BreedLib::countBySpecies($e);

		$data->eStructure->validate('active');

	})
	->doUpdateProperties('doUpdateStatus', ['status'], fn($data) => throw new ViewAction($data))
	->update(function($data) {

		$data->e['cProduction'] = \animal\SpeciesLib::getProductions();

		throw new ViewAction($data);

	})
	->doUpdate(fn($data) => throw new ViewAction($data))
	// Sans `acceptDelete` : le refus d'une copie du référentiel ou d'une espèce qui porte une race vient de
	// `SpeciesLib::delete()`, qui recompte ses races. La liste ouverte avant l'ajout d'une race propose encore la
	// suppression, et la page répond alors par son message plutôt que par une erreur.
	->doDelete(fn($data) => throw new ViewAction($data), validate: ['canDelete', 'acceptWrite']);
?>

<?php
namespace reference;

class AnimalBreed extends AnimalBreedElement {

	// Les races du référentiel : seul un script de `migration/` en écrit, aucun écran ni aucune API.
	public function canRead(): bool {
		return TRUE;
	}

	public function canWrite(): bool {
		return FALSE;
	}

}
?>

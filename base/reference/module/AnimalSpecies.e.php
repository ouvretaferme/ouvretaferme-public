<?php
namespace reference;

class AnimalSpecies extends AnimalSpeciesElement {

	// Les espèces que toute structure recopie : seul un script de `migration/` en écrit, aucun écran ni aucune API.
	public function canRead(): bool {
		return TRUE;
	}

	public function canWrite(): bool {
		return FALSE;
	}

}
?>

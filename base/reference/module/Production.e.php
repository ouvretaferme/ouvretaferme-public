<?php
namespace reference;

class Production extends ProductionElement {

	// Les ateliers que toute structure peut déclarer : seul un script de `migration/` en écrit, aucun écran ni aucune API.
	public function canRead(): bool {
		return TRUE;
	}

	public function canWrite(): bool {
		return FALSE;
	}

}
?>

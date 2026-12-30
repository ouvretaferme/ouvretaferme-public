<?php
namespace reference;

class Plant extends PlantElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'family' => ['name', 'fqn'],
		];

	}

	/**
	 * L'espèce se cultive-t-elle dans l'un de ces ateliers, nommés par leur fqn ? FALSE quand sa liste est à NULL.
	 */
	public function hasProduction(array $fqns): bool {

		$this->expects(['productions']);

		return ProductionLib::hasAny($this['productions'], $fqns);

	}

	// Les espèces que les copies citent : aucun écran ni aucune API ne les écrit.
	public function canRead(): bool {
		return TRUE;
	}

	public function canWrite(): bool {
		return FALSE;
	}

}
?>

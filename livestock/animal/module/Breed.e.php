<?php
namespace animal;

class Breed extends BreedElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'species' => ['name', 'color'],
		];

	}

	public function canRead(): bool {

		$this->expects(['structure']);

		return $this['structure']->canWrite();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);

		return $this['structure']->canManage();

	}

}
?>

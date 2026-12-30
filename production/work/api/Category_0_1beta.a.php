<?php
namespace work;

class Category_0_1betaApi extends \ModuleApi {

	public string $scopeName = 'production';
	public string $scopeUsage = 'tasks';

	public function __construct() {

		$this->list('actionCategoryList');

		$this->create('actionCategory');
		$this->read('actionCategory/{id}');
		$this->update('actionCategory/{id}');
		$this->delete('actionCategory/{id}');

		$this->element(
			'work\Category',
			fn() => [
				'id', 'name', 'fqn', 'position'
			]
		);

	}

	public function getNewModel(\ApiData $data): CategoryModel {

		return new CategoryModel()
			->whereStructure($data->eStructure);

	}

	/**
	 * La structure se verrouille avant sa catégorie, dans l'ordre que suit une page qui déplace ou supprime une catégorie
	 * (`CategoryLib::getPositionLock()`). Dans l'ordre contraire, une suppression par la route et cette page
	 * s'attendraient l'une l'autre.
	 */
	protected function getLockBefore(\Element $e): array {
		return [$e['structure']];
	}

	public function getNewElement(\ApiData $data): Category {

		return new Category([
			'structure' => $data->eStructure
		]);

	}

}
?>

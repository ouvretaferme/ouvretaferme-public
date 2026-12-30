<?php
namespace product;

class Category_0_1betaApi extends \ModuleApi {

	public string $scopeName = 'commercialisation';
	public string $scopeUsage = 'products';

	public function __construct() {

		$this->list('productCategoryList');

		$this->create('productCategory');
		$this->read('productCategory/{id}');
		$this->update('productCategory/{id}');
		$this->delete('productCategory/{id}');

		$this->element(
			'product\Category',
			fn() => [
				'id', 'name', 'icon', 'position'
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

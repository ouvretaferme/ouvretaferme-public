<?php
namespace product;

class CategoryLib extends CategoryCrud {

	use \util\PositionLib;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'icon'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name', 'icon'];
	}

	protected static function getPositionModel(\Element $e): CategoryModel {
		return Category::model()->whereStructure($e['structure']);
	}

	protected static function getPositionLock(\Element $e): \structure\Structure {
		return $e['structure'];
	}

	protected static function getPositionFirst(): int {
		return 1;
	}

	public static function getByStructure(\structure\Structure $eStructure, mixed $id = NULL, ?string $index = NULL): \Collection|Category {

		$expects = 'collection';

		if($id !== NULL) {
			$expects = 'element';
			Category::model()->whereId($id);
		}

		Category::model()
			->select(Category::getSelection())
			->whereStructure($eStructure)
			->sort([
				'position' => SORT_ASC,
				'id' => SORT_ASC
			]);

		if($expects === 'element') {
			return Category::model()->get();
		} else {
			return Category::model()->getCollection(NULL, NULL, $index);
		}

	}

	public static function getByStructures(\Collection $cStructure): \Collection {

		return Category::model()
			->select(Category::getSelection())
			->whereStructure('IN', $cStructure)
			->sort([
				'position' => SORT_ASC,
				'id' => SORT_ASC
			])
			->getCollection();

	}

	public static function create(Category $e): void {

		Category::model()->beginTransaction();

		$e['position'] = self::getPositionNext($e);

		parent::create($e);

		Category::model()->commit();

	}

	public static function incrementPosition(Category $e, int $increment): void {
		self::swapPosition($e, $increment);
	}

	public static function delete(Category $e): void {

		$e->expects(['id', 'structure']);

		Category::model()->beginTransaction();

		self::lockPositions($e);

		// `category` n'a pas d'index : sans la structure, l'écriture verrouille les produits de toutes les structures
		Product::model()
			->whereStructure($e['structure'])
			->whereCategory($e)
			->update([
				'category' => new Category()
			]);

		parent::delete($e);

		self::reorder($e['structure']);

		Category::model()->commit();

	}

	public static function reorder(\structure\Structure $eStructure): void {
		self::renumberPositions(new Category(['structure' => $eStructure]));
	}

}
?>

<?php
namespace work;

class CategoryLib extends CategoryCrud {

	use \util\PositionLib;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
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

	public static function duplicateForStructure(\structure\Structure $eStructure): \Collection {

		$cCategory = new \Collection();

		foreach(\reference\WorkCategoryLib::getAll() as $eWorkCategory) {

			$eCategory = new Category($eWorkCategory->extracts(['name', 'fqn', 'position']));
			$eCategory['structure'] = $eStructure;

			Category::model()->insert($eCategory);

			$cCategory[$eWorkCategory['id']] = $eCategory;

		}

		return $cCategory;

	}

	public static function getByStructure(\structure\Structure $eStructure, mixed $id = NULL, array|string|null $fqn = NULL, ?string $index = NULL): \Collection|Category {

		$expects = 'collection';

		if($id !== NULL) {
			$expects = 'element';
			Category::model()->whereId($id);
		}

		if($fqn !== NULL) {
			if(is_string($fqn)) {
				$expects = 'element';
				Category::model()->whereFqn($fqn);
			} else {
				Category::model()->where('fqn', 'IN', $fqn);
			}
		}

		Category::model()
			->select(Category::getSelection())
			->whereStructure($eStructure)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC]);

		if($expects === 'element') {
			return Category::model()->get();
		} else {
			return Category::model()->getCollection(NULL, NULL, $index);
		}

	}

	/**
	 * Les catégories demandées, `[id de structure => Collection de catégories indexée par id et
	 * rangée par position]`, `$categoryIdsByStructure` donnant `[id de structure => [id de
	 * catégorie, …]]`, chaque catégorie portant `$properties`. Même forme que
	 * `\plant\PlantLib::getByStructures()`, et pour la même raison : un id de catégorie n'est unique
	 * que borné par sa structure.
	 */
	public static function getByStructures(array $categoryIdsByStructure, array $properties): array {

		$cStructure = new \Collection();

		foreach(array_keys($categoryIdsByStructure) as $structureId) {
			$cStructure[$structureId] = new \structure\Structure(['id' => $structureId]);
		}

		return \structure\StructureLib::runByStructures($cStructure, function(\structure\Structure $eStructure) use($categoryIdsByStructure, $properties) {

			if($categoryIdsByStructure[$eStructure['id']] === []) {
				return new \Collection();
			}

			return Category::model()
				->select(['id', 'structure', ...$properties])
				->whereStructure($eStructure)
				->whereId('IN', $categoryIdsByStructure[$eStructure['id']])
				->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
				->getCollection(index: 'id');

		});

	}

	public static function create(Category $e): void {

		Category::model()->beginTransaction();

		// Deux créations simultanées se comptent l'une après l'autre, sous la limite et pour la position, en lecture
		// verrouillante qui voit la dernière validée. Le verrou de la structure les range avant : sur un compte seul,
		// les deux lectures tiendraient le même trou de l'index et s'y attendraient à l'insertion (décidé le
		// 2026-12-18).
		self::lockPositions($e);

		$categories = Category::model()
			->whereStructure($e['structure'])
			->option('for-update')
			->count();

		// Rien n'est écrit avant le refus : la transaction se valide, un `rollBack()` défaisant toute la pile de l'appelant
		if($categories === WorkSetting::CATEGORIES_LIMIT) {

			Category::model()->commit();

			Category::fail('limitReached');

			return;

		}

		$e['position'] = $categories + 1;

		parent::create($e);

		Category::model()->commit();

	}

	public static function incrementPosition(Category $e, int $increment): void {
		self::swapPosition($e, $increment);
	}

	public static function delete(Category $e): void {

		$e->expects(['id', 'structure', 'fqn']);

		if(in_array($e['fqn'], WorkSetting::CATEGORIES_STRUCTURELLES, TRUE)) {
			Category::fail('deleteMandatory');
			return;
		}

		Category::model()->beginTransaction();

		self::lockPositions($e);

		$cRepeat = \series\Repeat::model()
			->select(['id', 'completed'])
			->whereStructure($e['structure'])
			->whereCategory($e)
			->option('for-update')
			->getCollection();

		// L'usage se lit en lecture verrouillante dans la transaction qui supprime : une action ou une intervention
		// rattachée entre la lecture et l'écriture garderait une catégorie supprimée (décidé le 2026-12-18)
		if(
			Action::model()
				->whereStructure($e['structure'])
				->where('JSON_CONTAINS(categories, \''.$e['id'].'\')')
				->option('for-update')
				->exists() or
			\series\Task::model()
				->whereStructure($e['structure'])
				->whereCategory($e)
				->option('for-update')
				->exists() or
			\series\RepeatLib::areUsed($cRepeat)
		) {
			Category::model()->commit();
			Category::fail('deleteUsed');
			return;
		}

		// Terminée et sans intervention, une répétition cite encore sa catégorie
		foreach($cRepeat as $eRepeat) {
			\series\RepeatLib::delete($eRepeat);
		}

		parent::delete($e);

		self::reorder($e['structure']);

		Category::model()->commit();

	}

	public static function reorder(\structure\Structure $eStructure): void {
		self::renumberPositions(new Category(['structure' => $eStructure]));
	}

}
?>

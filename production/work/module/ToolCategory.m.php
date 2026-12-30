<?php
namespace work;

abstract class ToolCategoryElement extends \Element {

	use \FilterElement;

	private static ?ToolCategoryModel $model = NULL;

	public static function getSelection(): array {
		return ToolCategory::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): ToolCategoryModel {
		if(self::$model === NULL) {
			self::$model = new ToolCategoryModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('ToolCategory::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class ToolCategoryModel extends \ModuleModel {

	protected string $module = 'work\ToolCategory';
	protected string $package = 'work';
	protected string $table = 'workToolCategory';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'collate' => 'general', 'cast' => 'string'],
			'fqn' => ['fqn', 'null' => TRUE, 'cast' => 'string'],
			'structure' => ['element32', 'structure\Structure', 'cast' => 'element'],
			'position' => ['int8', 'min' => 0, 'max' => NULL, 'cast' => 'int'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'name', 'fqn', 'structure', 'position'
		]);

		$this->propertiesToModule += [
			'structure' => 'structure\Structure',
		];

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['structure', 'name'],
			['structure', 'fqn']
		]);

	}

	public function select(...$fields): ToolCategoryModel {
		return parent::select(...$fields);
	}

	public function where(...$data): ToolCategoryModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): ToolCategoryModel {
		return $this->where('id', ...$data);
	}

	public function whereName(...$data): ToolCategoryModel {
		return $this->where('name', ...$data);
	}

	public function whereFqn(...$data): ToolCategoryModel {
		return $this->where('fqn', ...$data);
	}

	public function whereStructure(...$data): ToolCategoryModel {
		return $this->where('structure', ...$data);
	}

	public function wherePosition(...$data): ToolCategoryModel {
		return $this->where('position', ...$data);
	}


}


abstract class ToolCategoryCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): ToolCategory {

		$e = new ToolCategory();

		if(empty($id)) {
			ToolCategory::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = ToolCategory::getSelection();
		}

		if(ToolCategory::model()
			->select($properties)
			->whereId($id)
			->get($e) === FALSE) {
				$e->setGhost($id);
		}

		return $e;

	}

	public static function getByIds(mixed $ids, array $properties = [], mixed $sort = NULL, mixed $index = NULL): \Collection {

		if(empty($ids)) {
			return new \Collection();
		}

		if($properties === []) {
			$properties = ToolCategory::getSelection();
		}

		if($sort !== NULL) {
			ToolCategory::model()->sort($sort);
		}

		return ToolCategory::model()
			->select($properties)
			->whereId('IN', $ids)
			->getCollection(NULL, NULL, $index);

	}

	public static function getByFqn(string $fqn, array $properties = []): ToolCategory {

		$e = new ToolCategory();

		if(empty($fqn)) {
			ToolCategory::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = ToolCategory::getSelection();
		}

		if(ToolCategory::model()
			->select($properties)
			->whereFqn($fqn)
			->get($e) === FALSE) {
				$e->setGhost($fqn);
		}

		return $e;

	}

	public static function getByFqns(array $fqns, array $properties = []): \Collection {

		if(empty($fqns)) {
			ToolCategory::model()->reset();
			return new \Collection();
		}

		if($properties === []) {
			$properties = ToolCategory::getSelection();
		}

		return ToolCategory::model()
			->select($properties)
			->whereFqn('IN', $fqns)
			->getCollection(NULL, NULL, 'fqn');

	}

	public static function getCache(mixed $key, \Closure $callback): mixed {
		self::$cache[$key] ??= $callback();
		return self::$cache[$key];
	}

	public static function getAffected(): ?int {
		return self::$affected;
	}

	public static function getNewElement(array $properties = []): ToolCategory {

		return new ToolCategory($properties);

	}

	public static function create(ToolCategory $e): void {

		ToolCategory::model()->insert($e);

	}

	public static function update(ToolCategory $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = ToolCategory::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, ToolCategory $e, array $properties): void {

		self::$affected = ToolCategory::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(ToolCategory $e): void {

		$e->expects(['id']);

		self::$affected = ToolCategory::model()->delete($e);

	}

}


class ToolCategoryPage extends \ModulePage {

	protected string $module = 'work\ToolCategory';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? ToolCategoryLib::getPropertiesCreate(),
		   $propertiesUpdate ?? ToolCategoryLib::getPropertiesUpdate()
		);
	}

}
?>
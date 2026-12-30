<?php
namespace reference;

abstract class ProductionElement extends \Element {

	use \FilterElement;

	private static ?ProductionModel $model = NULL;

	const CROP = 'crop';
	const ANIMAL = 'animal';
	const CRAFT = 'craft';
	const OTHER = 'other';

	public static function getSelection(): array {
		return Production::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): ProductionModel {
		if(self::$model === NULL) {
			self::$model = new ProductionModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Production::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class ProductionModel extends \ModuleModel {

	protected string $module = 'reference\Production';
	protected string $package = 'reference';
	protected string $table = 'referenceProduction';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'fqn' => ['fqn', 'unique' => TRUE, 'cast' => 'string'],
			'domain' => ['enum', [\reference\Production::CROP, \reference\Production::ANIMAL, \reference\Production::CRAFT, \reference\Production::OTHER], 'cast' => 'enum'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'cast' => 'string'],
			'position' => ['int8', 'min' => 0, 'max' => NULL, 'cast' => 'int'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'fqn', 'domain', 'name', 'position'
		]);

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['fqn']
		]);

	}

	public function encode(string $property, $value) {

		switch($property) {

			case 'domain' :
				return ($value === NULL) ? NULL : (string)$value;

			default :
				return parent::encode($property, $value);

		}

	}

	public function select(...$fields): ProductionModel {
		return parent::select(...$fields);
	}

	public function where(...$data): ProductionModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): ProductionModel {
		return $this->where('id', ...$data);
	}

	public function whereFqn(...$data): ProductionModel {
		return $this->where('fqn', ...$data);
	}

	public function whereDomain(...$data): ProductionModel {
		return $this->where('domain', ...$data);
	}

	public function whereName(...$data): ProductionModel {
		return $this->where('name', ...$data);
	}

	public function wherePosition(...$data): ProductionModel {
		return $this->where('position', ...$data);
	}


}


abstract class ProductionCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Production {

		$e = new Production();

		if(empty($id)) {
			Production::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Production::getSelection();
		}

		if(Production::model()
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
			$properties = Production::getSelection();
		}

		if($sort !== NULL) {
			Production::model()->sort($sort);
		}

		return Production::model()
			->select($properties)
			->whereId('IN', $ids)
			->getCollection(NULL, NULL, $index);

	}

	public static function getByFqn(string $fqn, array $properties = []): Production {

		$e = new Production();

		if(empty($fqn)) {
			Production::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Production::getSelection();
		}

		if(Production::model()
			->select($properties)
			->whereFqn($fqn)
			->get($e) === FALSE) {
				$e->setGhost($fqn);
		}

		return $e;

	}

	public static function getByFqns(array $fqns, array $properties = []): \Collection {

		if(empty($fqns)) {
			Production::model()->reset();
			return new \Collection();
		}

		if($properties === []) {
			$properties = Production::getSelection();
		}

		return Production::model()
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

	public static function getNewElement(array $properties = []): Production {

		return new Production($properties);

	}

	public static function create(Production $e): void {

		Production::model()->insert($e);

	}

	public static function update(Production $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Production::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Production $e, array $properties): void {

		self::$affected = Production::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Production $e): void {

		$e->expects(['id']);

		self::$affected = Production::model()->delete($e);

	}

}


class ProductionPage extends \ModulePage {

	protected string $module = 'reference\Production';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? ProductionLib::getPropertiesCreate(),
		   $propertiesUpdate ?? ProductionLib::getPropertiesUpdate()
		);
	}

}
?>
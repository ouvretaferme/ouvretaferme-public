<?php
namespace reference;

abstract class AnimalSpeciesElement extends \Element {

	use \FilterElement;

	private static ?AnimalSpeciesModel $model = NULL;

	const ACTIVE = 'active';
	const INACTIVE = 'inactive';

	public static function getSelection(): array {
		return AnimalSpecies::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): AnimalSpeciesModel {
		if(self::$model === NULL) {
			self::$model = new AnimalSpeciesModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('AnimalSpecies::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class AnimalSpeciesModel extends \ModuleModel {

	protected string $module = 'reference\AnimalSpecies';
	protected string $package = 'reference';
	protected string $table = 'referenceAnimalSpecies';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'collate' => 'general', 'unique' => TRUE, 'cast' => 'string'],
			'fqn' => ['fqn', 'unique' => TRUE, 'cast' => 'string'],
			'color' => ['color', 'cast' => 'string'],
			'production' => ['element32', 'reference\Production', 'null' => TRUE, 'cast' => 'element'],
			'status' => ['enum', [\reference\AnimalSpecies::ACTIVE, \reference\AnimalSpecies::INACTIVE], 'cast' => 'enum'],
			'createdAt' => ['date', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'name', 'fqn', 'color', 'production', 'status', 'createdAt'
		]);

		$this->propertiesToModule += [
			'production' => 'reference\Production',
		];

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['fqn'],
			['name']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'color' :
				return '#373737';

			case 'status' :
				return AnimalSpecies::ACTIVE;

			case 'createdAt' :
				return new \Sql('CURDATE()');

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function encode(string $property, $value) {

		switch($property) {

			case 'status' :
				return ($value === NULL) ? NULL : (string)$value;

			default :
				return parent::encode($property, $value);

		}

	}

	public function select(...$fields): AnimalSpeciesModel {
		return parent::select(...$fields);
	}

	public function where(...$data): AnimalSpeciesModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): AnimalSpeciesModel {
		return $this->where('id', ...$data);
	}

	public function whereName(...$data): AnimalSpeciesModel {
		return $this->where('name', ...$data);
	}

	public function whereFqn(...$data): AnimalSpeciesModel {
		return $this->where('fqn', ...$data);
	}

	public function whereColor(...$data): AnimalSpeciesModel {
		return $this->where('color', ...$data);
	}

	public function whereProduction(...$data): AnimalSpeciesModel {
		return $this->where('production', ...$data);
	}

	public function whereStatus(...$data): AnimalSpeciesModel {
		return $this->where('status', ...$data);
	}

	public function whereCreatedAt(...$data): AnimalSpeciesModel {
		return $this->where('createdAt', ...$data);
	}


}


abstract class AnimalSpeciesCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): AnimalSpecies {

		$e = new AnimalSpecies();

		if(empty($id)) {
			AnimalSpecies::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = AnimalSpecies::getSelection();
		}

		if(AnimalSpecies::model()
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
			$properties = AnimalSpecies::getSelection();
		}

		if($sort !== NULL) {
			AnimalSpecies::model()->sort($sort);
		}

		return AnimalSpecies::model()
			->select($properties)
			->whereId('IN', $ids)
			->getCollection(NULL, NULL, $index);

	}

	public static function getByFqn(string $fqn, array $properties = []): AnimalSpecies {

		$e = new AnimalSpecies();

		if(empty($fqn)) {
			AnimalSpecies::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = AnimalSpecies::getSelection();
		}

		if(AnimalSpecies::model()
			->select($properties)
			->whereFqn($fqn)
			->get($e) === FALSE) {
				$e->setGhost($fqn);
		}

		return $e;

	}

	public static function getByFqns(array $fqns, array $properties = []): \Collection {

		if(empty($fqns)) {
			AnimalSpecies::model()->reset();
			return new \Collection();
		}

		if($properties === []) {
			$properties = AnimalSpecies::getSelection();
		}

		return AnimalSpecies::model()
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

	public static function getNewElement(array $properties = []): AnimalSpecies {

		return new AnimalSpecies($properties);

	}

	public static function create(AnimalSpecies $e): void {

		AnimalSpecies::model()->insert($e);

	}

	public static function update(AnimalSpecies $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = AnimalSpecies::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, AnimalSpecies $e, array $properties): void {

		self::$affected = AnimalSpecies::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(AnimalSpecies $e): void {

		$e->expects(['id']);

		self::$affected = AnimalSpecies::model()->delete($e);

	}

}


class AnimalSpeciesPage extends \ModulePage {

	protected string $module = 'reference\AnimalSpecies';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? AnimalSpeciesLib::getPropertiesCreate(),
		   $propertiesUpdate ?? AnimalSpeciesLib::getPropertiesUpdate()
		);
	}

}
?>
<?php
namespace animal;

abstract class SpeciesElement extends \Element {

	use \FilterElement;

	private static ?SpeciesModel $model = NULL;

	const ACTIVE = 'active';
	const INACTIVE = 'inactive';

	public static function getSelection(): array {
		return Species::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): SpeciesModel {
		if(self::$model === NULL) {
			self::$model = new SpeciesModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Species::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class SpeciesModel extends \ModuleModel {

	protected string $module = 'animal\Species';
	protected string $package = 'animal';
	protected string $table = 'animalSpecies';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'collate' => 'general', 'cast' => 'string'],
			'fqn' => ['fqn', 'null' => TRUE, 'cast' => 'string'],
			'reference' => ['element32', 'reference\AnimalSpecies', 'null' => TRUE, 'cast' => 'element'],
			'structure' => ['element32', 'structure\Structure', 'cast' => 'element'],
			'color' => ['color', 'cast' => 'string'],
			'production' => ['element32', 'reference\Production', 'null' => TRUE, 'cast' => 'element'],
			'status' => ['enum', [\animal\Species::ACTIVE, \animal\Species::INACTIVE], 'cast' => 'enum'],
			'createdAt' => ['date', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'name', 'fqn', 'reference', 'structure', 'color', 'production', 'status', 'createdAt'
		]);

		$this->propertiesToModule += [
			'reference' => 'reference\AnimalSpecies',
			'structure' => 'structure\Structure',
			'production' => 'reference\Production',
		];

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['structure', 'name'],
			['structure', 'fqn']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'color' :
				return '#373737';

			case 'status' :
				return Species::ACTIVE;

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

	public function select(...$fields): SpeciesModel {
		return parent::select(...$fields);
	}

	public function where(...$data): SpeciesModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): SpeciesModel {
		return $this->where('id', ...$data);
	}

	public function whereName(...$data): SpeciesModel {
		return $this->where('name', ...$data);
	}

	public function whereFqn(...$data): SpeciesModel {
		return $this->where('fqn', ...$data);
	}

	public function whereReference(...$data): SpeciesModel {
		return $this->where('reference', ...$data);
	}

	public function whereStructure(...$data): SpeciesModel {
		return $this->where('structure', ...$data);
	}

	public function whereColor(...$data): SpeciesModel {
		return $this->where('color', ...$data);
	}

	public function whereProduction(...$data): SpeciesModel {
		return $this->where('production', ...$data);
	}

	public function whereStatus(...$data): SpeciesModel {
		return $this->where('status', ...$data);
	}

	public function whereCreatedAt(...$data): SpeciesModel {
		return $this->where('createdAt', ...$data);
	}


}


abstract class SpeciesCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Species {

		$e = new Species();

		if(empty($id)) {
			Species::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Species::getSelection();
		}

		if(Species::model()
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
			$properties = Species::getSelection();
		}

		if($sort !== NULL) {
			Species::model()->sort($sort);
		}

		return Species::model()
			->select($properties)
			->whereId('IN', $ids)
			->getCollection(NULL, NULL, $index);

	}

	public static function getByFqn(string $fqn, array $properties = []): Species {

		$e = new Species();

		if(empty($fqn)) {
			Species::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Species::getSelection();
		}

		if(Species::model()
			->select($properties)
			->whereFqn($fqn)
			->get($e) === FALSE) {
				$e->setGhost($fqn);
		}

		return $e;

	}

	public static function getByFqns(array $fqns, array $properties = []): \Collection {

		if(empty($fqns)) {
			Species::model()->reset();
			return new \Collection();
		}

		if($properties === []) {
			$properties = Species::getSelection();
		}

		return Species::model()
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

	public static function getNewElement(array $properties = []): Species {

		return new Species($properties);

	}

	public static function create(Species $e): void {

		Species::model()->insert($e);

	}

	public static function update(Species $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Species::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Species $e, array $properties): void {

		self::$affected = Species::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Species $e): void {

		$e->expects(['id']);

		self::$affected = Species::model()->delete($e);

	}

}


class SpeciesPage extends \ModulePage {

	protected string $module = 'animal\Species';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? SpeciesLib::getPropertiesCreate(),
		   $propertiesUpdate ?? SpeciesLib::getPropertiesUpdate()
		);
	}

}
?>
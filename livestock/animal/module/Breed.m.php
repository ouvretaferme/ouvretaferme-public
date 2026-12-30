<?php
namespace animal;

abstract class BreedElement extends \Element {

	use \FilterElement;

	private static ?BreedModel $model = NULL;

	public static function getSelection(): array {
		return Breed::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): BreedModel {
		if(self::$model === NULL) {
			self::$model = new BreedModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Breed::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class BreedModel extends \ModuleModel {

	protected string $module = 'animal\Breed';
	protected string $package = 'animal';
	protected string $table = 'animalBreed';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'collate' => 'general', 'cast' => 'string'],
			'fqn' => ['fqn', 'null' => TRUE, 'cast' => 'string'],
			'reference' => ['element32', 'reference\AnimalBreed', 'null' => TRUE, 'cast' => 'element'],
			'species' => ['element32', 'animal\Species', 'cast' => 'element'],
			'structure' => ['element32', 'structure\Structure', 'cast' => 'element'],
			'createdAt' => ['date', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'name', 'fqn', 'reference', 'species', 'structure', 'createdAt'
		]);

		$this->propertiesToModule += [
			'reference' => 'reference\AnimalBreed',
			'species' => 'animal\Species',
			'structure' => 'structure\Structure',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['species'],
			['reference']
		]);

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['structure', 'species', 'name']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'createdAt' :
				return new \Sql('CURDATE()');

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function select(...$fields): BreedModel {
		return parent::select(...$fields);
	}

	public function where(...$data): BreedModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): BreedModel {
		return $this->where('id', ...$data);
	}

	public function whereName(...$data): BreedModel {
		return $this->where('name', ...$data);
	}

	public function whereFqn(...$data): BreedModel {
		return $this->where('fqn', ...$data);
	}

	public function whereReference(...$data): BreedModel {
		return $this->where('reference', ...$data);
	}

	public function whereSpecies(...$data): BreedModel {
		return $this->where('species', ...$data);
	}

	public function whereStructure(...$data): BreedModel {
		return $this->where('structure', ...$data);
	}

	public function whereCreatedAt(...$data): BreedModel {
		return $this->where('createdAt', ...$data);
	}


}


abstract class BreedCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Breed {

		$e = new Breed();

		if(empty($id)) {
			Breed::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Breed::getSelection();
		}

		if(Breed::model()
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
			$properties = Breed::getSelection();
		}

		if($sort !== NULL) {
			Breed::model()->sort($sort);
		}

		return Breed::model()
			->select($properties)
			->whereId('IN', $ids)
			->getCollection(NULL, NULL, $index);

	}

	public static function getByFqn(string $fqn, array $properties = []): Breed {

		$e = new Breed();

		if(empty($fqn)) {
			Breed::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Breed::getSelection();
		}

		if(Breed::model()
			->select($properties)
			->whereFqn($fqn)
			->get($e) === FALSE) {
				$e->setGhost($fqn);
		}

		return $e;

	}

	public static function getByFqns(array $fqns, array $properties = []): \Collection {

		if(empty($fqns)) {
			Breed::model()->reset();
			return new \Collection();
		}

		if($properties === []) {
			$properties = Breed::getSelection();
		}

		return Breed::model()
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

	public static function getNewElement(array $properties = []): Breed {

		return new Breed($properties);

	}

	public static function create(Breed $e): void {

		Breed::model()->insert($e);

	}

	public static function update(Breed $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Breed::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Breed $e, array $properties): void {

		self::$affected = Breed::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Breed $e): void {

		$e->expects(['id']);

		self::$affected = Breed::model()->delete($e);

	}

}


class BreedPage extends \ModulePage {

	protected string $module = 'animal\Breed';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? BreedLib::getPropertiesCreate(),
		   $propertiesUpdate ?? BreedLib::getPropertiesUpdate()
		);
	}

}
?>
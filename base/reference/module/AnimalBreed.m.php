<?php
namespace reference;

abstract class AnimalBreedElement extends \Element {

	use \FilterElement;

	private static ?AnimalBreedModel $model = NULL;

	public static function getSelection(): array {
		return AnimalBreed::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): AnimalBreedModel {
		if(self::$model === NULL) {
			self::$model = new AnimalBreedModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('AnimalBreed::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class AnimalBreedModel extends \ModuleModel {

	protected string $module = 'reference\AnimalBreed';
	protected string $package = 'reference';
	protected string $table = 'referenceAnimalBreed';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'collate' => 'general', 'cast' => 'string'],
			'fqn' => ['fqn', 'cast' => 'string'],
			'species' => ['element32', 'reference\AnimalSpecies', 'cast' => 'element'],
			'createdAt' => ['date', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'name', 'fqn', 'species', 'createdAt'
		]);

		$this->propertiesToModule += [
			'species' => 'reference\AnimalSpecies',
		];

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['species', 'name']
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

	public function select(...$fields): AnimalBreedModel {
		return parent::select(...$fields);
	}

	public function where(...$data): AnimalBreedModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): AnimalBreedModel {
		return $this->where('id', ...$data);
	}

	public function whereName(...$data): AnimalBreedModel {
		return $this->where('name', ...$data);
	}

	public function whereFqn(...$data): AnimalBreedModel {
		return $this->where('fqn', ...$data);
	}

	public function whereSpecies(...$data): AnimalBreedModel {
		return $this->where('species', ...$data);
	}

	public function whereCreatedAt(...$data): AnimalBreedModel {
		return $this->where('createdAt', ...$data);
	}


}


abstract class AnimalBreedCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): AnimalBreed {

		$e = new AnimalBreed();

		if(empty($id)) {
			AnimalBreed::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = AnimalBreed::getSelection();
		}

		if(AnimalBreed::model()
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
			$properties = AnimalBreed::getSelection();
		}

		if($sort !== NULL) {
			AnimalBreed::model()->sort($sort);
		}

		return AnimalBreed::model()
			->select($properties)
			->whereId('IN', $ids)
			->getCollection(NULL, NULL, $index);

	}

	public static function getByFqn(string $fqn, array $properties = []): AnimalBreed {

		$e = new AnimalBreed();

		if(empty($fqn)) {
			AnimalBreed::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = AnimalBreed::getSelection();
		}

		if(AnimalBreed::model()
			->select($properties)
			->whereFqn($fqn)
			->get($e) === FALSE) {
				$e->setGhost($fqn);
		}

		return $e;

	}

	public static function getByFqns(array $fqns, array $properties = []): \Collection {

		if(empty($fqns)) {
			AnimalBreed::model()->reset();
			return new \Collection();
		}

		if($properties === []) {
			$properties = AnimalBreed::getSelection();
		}

		return AnimalBreed::model()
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

	public static function getNewElement(array $properties = []): AnimalBreed {

		return new AnimalBreed($properties);

	}

	public static function create(AnimalBreed $e): void {

		AnimalBreed::model()->insert($e);

	}

	public static function update(AnimalBreed $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = AnimalBreed::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, AnimalBreed $e, array $properties): void {

		self::$affected = AnimalBreed::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(AnimalBreed $e): void {

		$e->expects(['id']);

		self::$affected = AnimalBreed::model()->delete($e);

	}

}


class AnimalBreedPage extends \ModulePage {

	protected string $module = 'reference\AnimalBreed';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? AnimalBreedLib::getPropertiesCreate(),
		   $propertiesUpdate ?? AnimalBreedLib::getPropertiesUpdate()
		);
	}

}
?>
<?php
namespace trial;

abstract class VarietyElement extends \Element {

	use \FilterElement;

	private static ?VarietyModel $model = NULL;

	public static function getSelection(): array {
		return Variety::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): VarietyModel {
		if(self::$model === NULL) {
			self::$model = new VarietyModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Variety::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class VarietyModel extends \ModuleModel {

	protected string $module = 'trial\Variety';
	protected string $package = 'trial';
	protected string $table = 'trialVariety';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'trial' => ['element32', 'trial\Trial', 'cast' => 'element'],
			'reference' => ['element32', 'reference\PlantVariety', 'null' => TRUE, 'cast' => 'element'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'collate' => 'general', 'cast' => 'string'],
			'position' => ['int8', 'min' => 0, 'max' => NULL, 'cast' => 'int'],
			'createdAt' => ['datetime', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'trial', 'reference', 'name', 'position', 'createdAt'
		]);

		$this->propertiesToModule += [
			'trial' => 'trial\Trial',
			'reference' => 'reference\PlantVariety',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['reference']
		]);

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['trial', 'reference'],
			['trial', 'name']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'createdAt' :
				return new \Sql('NOW()');

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function select(...$fields): VarietyModel {
		return parent::select(...$fields);
	}

	public function where(...$data): VarietyModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): VarietyModel {
		return $this->where('id', ...$data);
	}

	public function whereTrial(...$data): VarietyModel {
		return $this->where('trial', ...$data);
	}

	public function whereReference(...$data): VarietyModel {
		return $this->where('reference', ...$data);
	}

	public function whereName(...$data): VarietyModel {
		return $this->where('name', ...$data);
	}

	public function wherePosition(...$data): VarietyModel {
		return $this->where('position', ...$data);
	}

	public function whereCreatedAt(...$data): VarietyModel {
		return $this->where('createdAt', ...$data);
	}


}


abstract class VarietyCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Variety {

		$e = new Variety();

		if(empty($id)) {
			Variety::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Variety::getSelection();
		}

		if(Variety::model()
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
			$properties = Variety::getSelection();
		}

		if($sort !== NULL) {
			Variety::model()->sort($sort);
		}

		return Variety::model()
			->select($properties)
			->whereId('IN', $ids)
			->getCollection(NULL, NULL, $index);

	}

	public static function getCache(mixed $key, \Closure $callback): mixed {
		self::$cache[$key] ??= $callback();
		return self::$cache[$key];
	}

	public static function getAffected(): ?int {
		return self::$affected;
	}

	public static function getNewElement(array $properties = []): Variety {

		return new Variety($properties);

	}

	public static function create(Variety $e): void {

		Variety::model()->insert($e);

	}

	public static function update(Variety $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Variety::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Variety $e, array $properties): void {

		self::$affected = Variety::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Variety $e): void {

		$e->expects(['id']);

		self::$affected = Variety::model()->delete($e);

	}

}


class VarietyPage extends \ModulePage {

	protected string $module = 'trial\Variety';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? VarietyLib::getPropertiesCreate(),
		   $propertiesUpdate ?? VarietyLib::getPropertiesUpdate()
		);
	}

}
?>
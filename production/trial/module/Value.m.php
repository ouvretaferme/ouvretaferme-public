<?php
namespace trial;

abstract class ValueElement extends \Element {

	use \FilterElement;

	private static ?ValueModel $model = NULL;

	public static function getSelection(): array {
		return Value::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): ValueModel {
		if(self::$model === NULL) {
			self::$model = new ValueModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Value::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class ValueModel extends \ModuleModel {

	protected string $module = 'trial\Value';
	protected string $package = 'trial';
	protected string $table = 'trialValue';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'participant' => ['element32', 'trial\Participant', 'cast' => 'element'],
			'variety' => ['element32', 'trial\Variety', 'cast' => 'element'],
			'criterion' => ['element32', 'trial\Criterion', 'cast' => 'element'],
			'rating' => ['int8', 'min' => 1, 'max' => 5, 'null' => TRUE, 'cast' => 'int'],
			'number' => ['decimal', 'digits' => 12, 'decimal' => 3, 'min' => -999999999.999, 'max' => 999999999.999, 'null' => TRUE, 'cast' => 'float'],
			'weight' => ['decimal', 'digits' => 10, 'decimal' => 2, 'min' => 0.0, 'max' => 99999999.99, 'null' => TRUE, 'cast' => 'float'],
			'quantity' => ['decimal', 'digits' => 10, 'decimal' => 2, 'min' => 0.01, 'max' => 99999999.99, 'null' => TRUE, 'cast' => 'float'],
			'date' => ['date', 'null' => TRUE, 'cast' => 'string'],
			'boolean' => ['bool', 'null' => TRUE, 'cast' => 'bool'],
			'text' => ['text16', 'min' => 1, 'max' => 1000, 'collate' => 'general', 'null' => TRUE, 'cast' => 'string'],
			'note' => ['text16', 'min' => 1, 'max' => 1000, 'collate' => 'general', 'null' => TRUE, 'cast' => 'string'],
			'correctedBy' => ['element32', 'user\User', 'null' => TRUE, 'cast' => 'element'],
			'correctedAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
			'updatedAt' => ['datetime', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'participant', 'variety', 'criterion', 'rating', 'number', 'weight', 'quantity', 'date', 'boolean', 'text', 'note', 'correctedBy', 'correctedAt', 'updatedAt'
		]);

		$this->propertiesToModule += [
			'participant' => 'trial\Participant',
			'variety' => 'trial\Variety',
			'criterion' => 'trial\Criterion',
			'correctedBy' => 'user\User',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['criterion']
		]);

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['participant', 'variety', 'criterion']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'updatedAt' :
				return new \Sql('NOW()');

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function select(...$fields): ValueModel {
		return parent::select(...$fields);
	}

	public function where(...$data): ValueModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): ValueModel {
		return $this->where('id', ...$data);
	}

	public function whereParticipant(...$data): ValueModel {
		return $this->where('participant', ...$data);
	}

	public function whereVariety(...$data): ValueModel {
		return $this->where('variety', ...$data);
	}

	public function whereCriterion(...$data): ValueModel {
		return $this->where('criterion', ...$data);
	}

	public function whereRating(...$data): ValueModel {
		return $this->where('rating', ...$data);
	}

	public function whereNumber(...$data): ValueModel {
		return $this->where('number', ...$data);
	}

	public function whereWeight(...$data): ValueModel {
		return $this->where('weight', ...$data);
	}

	public function whereQuantity(...$data): ValueModel {
		return $this->where('quantity', ...$data);
	}

	public function whereDate(...$data): ValueModel {
		return $this->where('date', ...$data);
	}

	public function whereBoolean(...$data): ValueModel {
		return $this->where('boolean', ...$data);
	}

	public function whereText(...$data): ValueModel {
		return $this->where('text', ...$data);
	}

	public function whereNote(...$data): ValueModel {
		return $this->where('note', ...$data);
	}

	public function whereCorrectedBy(...$data): ValueModel {
		return $this->where('correctedBy', ...$data);
	}

	public function whereCorrectedAt(...$data): ValueModel {
		return $this->where('correctedAt', ...$data);
	}

	public function whereUpdatedAt(...$data): ValueModel {
		return $this->where('updatedAt', ...$data);
	}


}


abstract class ValueCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Value {

		$e = new Value();

		if(empty($id)) {
			Value::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Value::getSelection();
		}

		if(Value::model()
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
			$properties = Value::getSelection();
		}

		if($sort !== NULL) {
			Value::model()->sort($sort);
		}

		return Value::model()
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

	public static function getNewElement(array $properties = []): Value {

		return new Value($properties);

	}

	public static function create(Value $e): void {

		Value::model()->insert($e);

	}

	public static function update(Value $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Value::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Value $e, array $properties): void {

		self::$affected = Value::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Value $e): void {

		$e->expects(['id']);

		self::$affected = Value::model()->delete($e);

	}

}


class ValuePage extends \ModulePage {

	protected string $module = 'trial\Value';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? ValueLib::getPropertiesCreate(),
		   $propertiesUpdate ?? ValueLib::getPropertiesUpdate()
		);
	}

}
?>
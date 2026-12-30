<?php
namespace trial;

abstract class ValueChoiceElement extends \Element {

	use \FilterElement;

	private static ?ValueChoiceModel $model = NULL;

	public static function getSelection(): array {
		return ValueChoice::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): ValueChoiceModel {
		if(self::$model === NULL) {
			self::$model = new ValueChoiceModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('ValueChoice::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class ValueChoiceModel extends \ModuleModel {

	protected string $module = 'trial\ValueChoice';
	protected string $package = 'trial';
	protected string $table = 'trialValueChoice';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'value' => ['element32', 'trial\Value', 'cast' => 'element'],
			'choice' => ['element32', 'trial\CriterionChoice', 'cast' => 'element'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'value', 'choice'
		]);

		$this->propertiesToModule += [
			'value' => 'trial\Value',
			'choice' => 'trial\CriterionChoice',
		];

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['value', 'choice']
		]);

	}

	public function select(...$fields): ValueChoiceModel {
		return parent::select(...$fields);
	}

	public function where(...$data): ValueChoiceModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): ValueChoiceModel {
		return $this->where('id', ...$data);
	}

	public function whereValue(...$data): ValueChoiceModel {
		return $this->where('value', ...$data);
	}

	public function whereChoice(...$data): ValueChoiceModel {
		return $this->where('choice', ...$data);
	}


}


abstract class ValueChoiceCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): ValueChoice {

		$e = new ValueChoice();

		if(empty($id)) {
			ValueChoice::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = ValueChoice::getSelection();
		}

		if(ValueChoice::model()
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
			$properties = ValueChoice::getSelection();
		}

		if($sort !== NULL) {
			ValueChoice::model()->sort($sort);
		}

		return ValueChoice::model()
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

	public static function getNewElement(array $properties = []): ValueChoice {

		return new ValueChoice($properties);

	}

	public static function create(ValueChoice $e): void {

		ValueChoice::model()->insert($e);

	}

	public static function update(ValueChoice $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = ValueChoice::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, ValueChoice $e, array $properties): void {

		self::$affected = ValueChoice::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(ValueChoice $e): void {

		$e->expects(['id']);

		self::$affected = ValueChoice::model()->delete($e);

	}

}


class ValueChoicePage extends \ModulePage {

	protected string $module = 'trial\ValueChoice';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? ValueChoiceLib::getPropertiesCreate(),
		   $propertiesUpdate ?? ValueChoiceLib::getPropertiesUpdate()
		);
	}

}
?>
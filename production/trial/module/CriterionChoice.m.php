<?php
namespace trial;

abstract class CriterionChoiceElement extends \Element {

	use \FilterElement;

	private static ?CriterionChoiceModel $model = NULL;

	public static function getSelection(): array {
		return CriterionChoice::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): CriterionChoiceModel {
		if(self::$model === NULL) {
			self::$model = new CriterionChoiceModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('CriterionChoice::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class CriterionChoiceModel extends \ModuleModel {

	protected string $module = 'trial\CriterionChoice';
	protected string $package = 'trial';
	protected string $table = 'trialCriterionChoice';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'criterion' => ['element32', 'trial\Criterion', 'cast' => 'element'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'collate' => 'general', 'cast' => 'string'],
			'position' => ['int8', 'min' => 0, 'max' => NULL, 'cast' => 'int'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'criterion', 'name', 'position'
		]);

		$this->propertiesToModule += [
			'criterion' => 'trial\Criterion',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['criterion']
		]);

	}

	public function select(...$fields): CriterionChoiceModel {
		return parent::select(...$fields);
	}

	public function where(...$data): CriterionChoiceModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): CriterionChoiceModel {
		return $this->where('id', ...$data);
	}

	public function whereCriterion(...$data): CriterionChoiceModel {
		return $this->where('criterion', ...$data);
	}

	public function whereName(...$data): CriterionChoiceModel {
		return $this->where('name', ...$data);
	}

	public function wherePosition(...$data): CriterionChoiceModel {
		return $this->where('position', ...$data);
	}


}


abstract class CriterionChoiceCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): CriterionChoice {

		$e = new CriterionChoice();

		if(empty($id)) {
			CriterionChoice::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = CriterionChoice::getSelection();
		}

		if(CriterionChoice::model()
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
			$properties = CriterionChoice::getSelection();
		}

		if($sort !== NULL) {
			CriterionChoice::model()->sort($sort);
		}

		return CriterionChoice::model()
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

	public static function getNewElement(array $properties = []): CriterionChoice {

		return new CriterionChoice($properties);

	}

	public static function create(CriterionChoice $e): void {

		CriterionChoice::model()->insert($e);

	}

	public static function update(CriterionChoice $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = CriterionChoice::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, CriterionChoice $e, array $properties): void {

		self::$affected = CriterionChoice::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(CriterionChoice $e): void {

		$e->expects(['id']);

		self::$affected = CriterionChoice::model()->delete($e);

	}

}


class CriterionChoicePage extends \ModulePage {

	protected string $module = 'trial\CriterionChoice';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? CriterionChoiceLib::getPropertiesCreate(),
		   $propertiesUpdate ?? CriterionChoiceLib::getPropertiesUpdate()
		);
	}

}
?>
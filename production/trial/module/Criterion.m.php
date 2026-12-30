<?php
namespace trial;

abstract class CriterionElement extends \Element {

	use \FilterElement;

	private static ?CriterionModel $model = NULL;

	const RATING = 'rating';
	const NUMBER = 'number';
	const YIELD = 'yield';
	const DATE = 'date';
	const CHOICE_SINGLE = 'choice-single';
	const CHOICE_MULTIPLE = 'choice-multiple';
	const BOOLEAN = 'boolean';
	const TEXT = 'text';
	const PHOTO = 'photo';
	const SYMPTOM = 'symptom';

	const SQUARE_METER = 'square-meter';
	const PLANT = 'plant';

	public static function getSelection(): array {
		return Criterion::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): CriterionModel {
		if(self::$model === NULL) {
			self::$model = new CriterionModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Criterion::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class CriterionModel extends \ModuleModel {

	protected string $module = 'trial\Criterion';
	protected string $package = 'trial';
	protected string $table = 'trialCriterion';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'trial' => ['element32', 'trial\Trial', 'cast' => 'element'],
			'type' => ['enum', [\trial\Criterion::RATING, \trial\Criterion::NUMBER, \trial\Criterion::YIELD, \trial\Criterion::DATE, \trial\Criterion::CHOICE_SINGLE, \trial\Criterion::CHOICE_MULTIPLE, \trial\Criterion::BOOLEAN, \trial\Criterion::TEXT, \trial\Criterion::PHOTO, \trial\Criterion::SYMPTOM], 'cast' => 'enum'],
			'overall' => ['bool', 'cast' => 'bool'],
			'reference' => ['element32', 'reference\PlantCriterion', 'null' => TRUE, 'cast' => 'element'],
			'name' => ['text8', 'min' => 1, 'max' => 50, 'collate' => 'general', 'null' => TRUE, 'cast' => 'string'],
			'unit' => ['text8', 'min' => 1, 'max' => 20, 'collate' => 'general', 'null' => TRUE, 'cast' => 'string'],
			'yieldBasis' => ['enum', [\trial\Criterion::SQUARE_METER, \trial\Criterion::PLANT], 'null' => TRUE, 'cast' => 'enum'],
			'hasNote' => ['bool', 'cast' => 'bool'],
			'hasPhotos' => ['bool', 'cast' => 'bool'],
			'position' => ['int8', 'min' => 0, 'max' => NULL, 'cast' => 'int'],
			'createdAt' => ['datetime', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'trial', 'type', 'overall', 'reference', 'name', 'unit', 'yieldBasis', 'hasNote', 'hasPhotos', 'position', 'createdAt'
		]);

		$this->propertiesToModule += [
			'trial' => 'trial\Trial',
			'reference' => 'reference\PlantCriterion',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['reference']
		]);

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['trial', 'name']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'overall' :
				return FALSE;

			case 'hasNote' :
				return FALSE;

			case 'hasPhotos' :
				return FALSE;

			case 'createdAt' :
				return new \Sql('NOW()');

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function encode(string $property, $value) {

		switch($property) {

			case 'type' :
				return ($value === NULL) ? NULL : (string)$value;

			case 'yieldBasis' :
				return ($value === NULL) ? NULL : (string)$value;

			default :
				return parent::encode($property, $value);

		}

	}

	public function select(...$fields): CriterionModel {
		return parent::select(...$fields);
	}

	public function where(...$data): CriterionModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): CriterionModel {
		return $this->where('id', ...$data);
	}

	public function whereTrial(...$data): CriterionModel {
		return $this->where('trial', ...$data);
	}

	public function whereType(...$data): CriterionModel {
		return $this->where('type', ...$data);
	}

	public function whereOverall(...$data): CriterionModel {
		return $this->where('overall', ...$data);
	}

	public function whereReference(...$data): CriterionModel {
		return $this->where('reference', ...$data);
	}

	public function whereName(...$data): CriterionModel {
		return $this->where('name', ...$data);
	}

	public function whereUnit(...$data): CriterionModel {
		return $this->where('unit', ...$data);
	}

	public function whereYieldBasis(...$data): CriterionModel {
		return $this->where('yieldBasis', ...$data);
	}

	public function whereHasNote(...$data): CriterionModel {
		return $this->where('hasNote', ...$data);
	}

	public function whereHasPhotos(...$data): CriterionModel {
		return $this->where('hasPhotos', ...$data);
	}

	public function wherePosition(...$data): CriterionModel {
		return $this->where('position', ...$data);
	}

	public function whereCreatedAt(...$data): CriterionModel {
		return $this->where('createdAt', ...$data);
	}


}


abstract class CriterionCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Criterion {

		$e = new Criterion();

		if(empty($id)) {
			Criterion::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Criterion::getSelection();
		}

		if(Criterion::model()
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
			$properties = Criterion::getSelection();
		}

		if($sort !== NULL) {
			Criterion::model()->sort($sort);
		}

		return Criterion::model()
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

	public static function getNewElement(array $properties = []): Criterion {

		return new Criterion($properties);

	}

	public static function create(Criterion $e): void {

		Criterion::model()->insert($e);

	}

	public static function update(Criterion $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Criterion::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Criterion $e, array $properties): void {

		self::$affected = Criterion::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Criterion $e): void {

		$e->expects(['id']);

		self::$affected = Criterion::model()->delete($e);

	}

}


class CriterionPage extends \ModulePage {

	protected string $module = 'trial\Criterion';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? CriterionLib::getPropertiesCreate(),
		   $propertiesUpdate ?? CriterionLib::getPropertiesUpdate()
		);
	}

}
?>
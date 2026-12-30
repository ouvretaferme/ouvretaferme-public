<?php
namespace trial;

abstract class ParticipantVarietyElement extends \Element {

	use \FilterElement;

	private static ?ParticipantVarietyModel $model = NULL;

	public static function getSelection(): array {
		return ParticipantVariety::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): ParticipantVarietyModel {
		if(self::$model === NULL) {
			self::$model = new ParticipantVarietyModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('ParticipantVariety::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class ParticipantVarietyModel extends \ModuleModel {

	protected string $module = 'trial\ParticipantVariety';
	protected string $package = 'trial';
	protected string $table = 'trialParticipantVariety';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'participant' => ['element32', 'trial\Participant', 'cast' => 'element'],
			'variety' => ['element32', 'trial\Variety', 'cast' => 'element'],
			'notGrown' => ['bool', 'cast' => 'bool'],
			'correctedBy' => ['element32', 'user\User', 'null' => TRUE, 'cast' => 'element'],
			'correctedAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'participant', 'variety', 'notGrown', 'correctedBy', 'correctedAt'
		]);

		$this->propertiesToModule += [
			'participant' => 'trial\Participant',
			'variety' => 'trial\Variety',
			'correctedBy' => 'user\User',
		];

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['participant', 'variety']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'notGrown' :
				return FALSE;

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function select(...$fields): ParticipantVarietyModel {
		return parent::select(...$fields);
	}

	public function where(...$data): ParticipantVarietyModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): ParticipantVarietyModel {
		return $this->where('id', ...$data);
	}

	public function whereParticipant(...$data): ParticipantVarietyModel {
		return $this->where('participant', ...$data);
	}

	public function whereVariety(...$data): ParticipantVarietyModel {
		return $this->where('variety', ...$data);
	}

	public function whereNotGrown(...$data): ParticipantVarietyModel {
		return $this->where('notGrown', ...$data);
	}

	public function whereCorrectedBy(...$data): ParticipantVarietyModel {
		return $this->where('correctedBy', ...$data);
	}

	public function whereCorrectedAt(...$data): ParticipantVarietyModel {
		return $this->where('correctedAt', ...$data);
	}


}


abstract class ParticipantVarietyCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): ParticipantVariety {

		$e = new ParticipantVariety();

		if(empty($id)) {
			ParticipantVariety::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = ParticipantVariety::getSelection();
		}

		if(ParticipantVariety::model()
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
			$properties = ParticipantVariety::getSelection();
		}

		if($sort !== NULL) {
			ParticipantVariety::model()->sort($sort);
		}

		return ParticipantVariety::model()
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

	public static function getNewElement(array $properties = []): ParticipantVariety {

		return new ParticipantVariety($properties);

	}

	public static function create(ParticipantVariety $e): void {

		ParticipantVariety::model()->insert($e);

	}

	public static function update(ParticipantVariety $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = ParticipantVariety::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, ParticipantVariety $e, array $properties): void {

		self::$affected = ParticipantVariety::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(ParticipantVariety $e): void {

		$e->expects(['id']);

		self::$affected = ParticipantVariety::model()->delete($e);

	}

}


class ParticipantVarietyPage extends \ModulePage {

	protected string $module = 'trial\ParticipantVariety';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? ParticipantVarietyLib::getPropertiesCreate(),
		   $propertiesUpdate ?? ParticipantVarietyLib::getPropertiesUpdate()
		);
	}

}
?>
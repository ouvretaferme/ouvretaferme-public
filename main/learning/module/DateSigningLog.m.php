<?php
namespace learning;

abstract class DateSigningLogElement extends \Element {

	use \FilterElement;

	private static ?DateSigningLogModel $model = NULL;

	const MODE = 'mode';
	const MAIL = 'mail';
	const IDENTIFY = 'identify';
	const IDENTIFY_FAILED = 'identify-failed';
	const SIGN = 'sign';
	const CLOSE = 'close';
	const EXPORT = 'export';

	public static function getSelection(): array {
		return DateSigningLog::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): DateSigningLogModel {
		if(self::$model === NULL) {
			self::$model = new DateSigningLogModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('DateSigningLog::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class DateSigningLogModel extends \ModuleModel {

	protected string $module = 'learning\DateSigningLog';
	protected string $package = 'learning';
	protected string $table = 'learningDateSigningLog';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'date' => ['element32', 'learning\Date', 'cast' => 'element'],
			'event' => ['enum', [\learning\DateSigningLog::MODE, \learning\DateSigningLog::MAIL, \learning\DateSigningLog::IDENTIFY, \learning\DateSigningLog::IDENTIFY_FAILED, \learning\DateSigningLog::SIGN, \learning\DateSigningLog::CLOSE, \learning\DateSigningLog::EXPORT], 'cast' => 'enum'],
			'dateEnrollment' => ['element32', 'learning\DateEnrollment', 'null' => TRUE, 'cast' => 'element'],
			'user' => ['element32', 'user\User', 'null' => TRUE, 'cast' => 'element'],
			'actor' => ['text8', 'min' => 1, 'max' => 200, 'cast' => 'string'],
			'details' => ['text8', 'min' => 1, 'max' => 250, 'null' => TRUE, 'cast' => 'string'],
			'ip' => ['text8', 'min' => 1, 'max' => 45, 'charset' => 'ascii', 'null' => TRUE, 'cast' => 'string'],
			'device' => ['text8', 'min' => 1, 'max' => 250, 'null' => TRUE, 'cast' => 'string'],
			'hash' => ['textFixed', 'min' => 64, 'max' => 64, 'charset' => 'ascii', 'cast' => 'string'],
			'createdAt' => ['datetime', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'date', 'event', 'dateEnrollment', 'user', 'actor', 'details', 'ip', 'device', 'hash', 'createdAt'
		]);

		$this->propertiesToModule += [
			'date' => 'learning\Date',
			'dateEnrollment' => 'learning\DateEnrollment',
			'user' => 'user\User',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['date']
		]);

	}

	public function encode(string $property, $value) {

		switch($property) {

			case 'event' :
				return ($value === NULL) ? NULL : (string)$value;

			default :
				return parent::encode($property, $value);

		}

	}

	public function select(...$fields): DateSigningLogModel {
		return parent::select(...$fields);
	}

	public function where(...$data): DateSigningLogModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): DateSigningLogModel {
		return $this->where('id', ...$data);
	}

	public function whereDate(...$data): DateSigningLogModel {
		return $this->where('date', ...$data);
	}

	public function whereEvent(...$data): DateSigningLogModel {
		return $this->where('event', ...$data);
	}

	public function whereDateEnrollment(...$data): DateSigningLogModel {
		return $this->where('dateEnrollment', ...$data);
	}

	public function whereUser(...$data): DateSigningLogModel {
		return $this->where('user', ...$data);
	}

	public function whereActor(...$data): DateSigningLogModel {
		return $this->where('actor', ...$data);
	}

	public function whereDetails(...$data): DateSigningLogModel {
		return $this->where('details', ...$data);
	}

	public function whereIp(...$data): DateSigningLogModel {
		return $this->where('ip', ...$data);
	}

	public function whereDevice(...$data): DateSigningLogModel {
		return $this->where('device', ...$data);
	}

	public function whereHash(...$data): DateSigningLogModel {
		return $this->where('hash', ...$data);
	}

	public function whereCreatedAt(...$data): DateSigningLogModel {
		return $this->where('createdAt', ...$data);
	}


}


abstract class DateSigningLogCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): DateSigningLog {

		$e = new DateSigningLog();

		if(empty($id)) {
			DateSigningLog::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = DateSigningLog::getSelection();
		}

		if(DateSigningLog::model()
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
			$properties = DateSigningLog::getSelection();
		}

		if($sort !== NULL) {
			DateSigningLog::model()->sort($sort);
		}

		return DateSigningLog::model()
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

	public static function getNewElement(array $properties = []): DateSigningLog {

		return new DateSigningLog($properties);

	}

	public static function create(DateSigningLog $e): void {

		DateSigningLog::model()->insert($e);

	}

	public static function update(DateSigningLog $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = DateSigningLog::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, DateSigningLog $e, array $properties): void {

		self::$affected = DateSigningLog::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(DateSigningLog $e): void {

		$e->expects(['id']);

		self::$affected = DateSigningLog::model()->delete($e);

	}

}


class DateSigningLogPage extends \ModulePage {

	protected string $module = 'learning\DateSigningLog';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? DateSigningLogLib::getPropertiesCreate(),
		   $propertiesUpdate ?? DateSigningLogLib::getPropertiesUpdate()
		);
	}

}
?>
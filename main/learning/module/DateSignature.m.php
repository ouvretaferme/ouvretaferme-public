<?php
namespace learning;

abstract class DateSignatureElement extends \Element {

	use \FilterElement;

	private static ?DateSignatureModel $model = NULL;

	const MORNING = 'morning';
	const AFTERNOON = 'afternoon';

	const LINK = 'link';
	const CODE = 'code';
	const DEVICE = 'device';
	const SUPERVISOR = 'supervisor';

	public static function getSelection(): array {
		return DateSignature::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): DateSignatureModel {
		if(self::$model === NULL) {
			self::$model = new DateSignatureModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('DateSignature::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class DateSignatureModel extends \ModuleModel {

	protected string $module = 'learning\DateSignature';
	protected string $package = 'learning';
	protected string $table = 'learningDateSignature';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'date' => ['element32', 'learning\Date', 'cast' => 'element'],
			'dateEnrollment' => ['element32', 'learning\DateEnrollment', 'null' => TRUE, 'cast' => 'element'],
			'day' => ['date', 'null' => TRUE, 'cast' => 'string'],
			'half' => ['enum', [\learning\DateSignature::MORNING, \learning\DateSignature::AFTERNOON], 'null' => TRUE, 'cast' => 'enum'],
			'name' => ['text8', 'min' => 1, 'max' => 200, 'cast' => 'string'],
			'strokes' => ['text16', 'charset' => 'ascii', 'null' => TRUE, 'cast' => 'string'],
			'via' => ['enum', [\learning\DateSignature::LINK, \learning\DateSignature::CODE, \learning\DateSignature::DEVICE, \learning\DateSignature::SUPERVISOR], 'cast' => 'enum'],
			'late' => ['bool', 'cast' => 'bool'],
			'reason' => ['text8', 'min' => 1, 'max' => 250, 'null' => TRUE, 'cast' => 'string'],
			'signedBy' => ['element32', 'user\User', 'null' => TRUE, 'cast' => 'element'],
			'ip' => ['text8', 'min' => 1, 'max' => 45, 'charset' => 'ascii', 'null' => TRUE, 'cast' => 'string'],
			'device' => ['text8', 'min' => 1, 'max' => 250, 'null' => TRUE, 'cast' => 'string'],
			'hash' => ['textFixed', 'min' => 64, 'max' => 64, 'charset' => 'ascii', 'cast' => 'string'],
			'signedAt' => ['datetime', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'date', 'dateEnrollment', 'day', 'half', 'name', 'strokes', 'via', 'late', 'reason', 'signedBy', 'ip', 'device', 'hash', 'signedAt'
		]);

		$this->propertiesToModule += [
			'date' => 'learning\Date',
			'dateEnrollment' => 'learning\DateEnrollment',
			'signedBy' => 'user\User',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['dateEnrollment']
		]);

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['date', 'day', 'half', 'dateEnrollment']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'late' :
				return FALSE;

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function encode(string $property, $value) {

		switch($property) {

			case 'half' :
				return ($value === NULL) ? NULL : (string)$value;

			case 'via' :
				return ($value === NULL) ? NULL : (string)$value;

			default :
				return parent::encode($property, $value);

		}

	}

	public function select(...$fields): DateSignatureModel {
		return parent::select(...$fields);
	}

	public function where(...$data): DateSignatureModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): DateSignatureModel {
		return $this->where('id', ...$data);
	}

	public function whereDate(...$data): DateSignatureModel {
		return $this->where('date', ...$data);
	}

	public function whereDateEnrollment(...$data): DateSignatureModel {
		return $this->where('dateEnrollment', ...$data);
	}

	public function whereDay(...$data): DateSignatureModel {
		return $this->where('day', ...$data);
	}

	public function whereHalf(...$data): DateSignatureModel {
		return $this->where('half', ...$data);
	}

	public function whereName(...$data): DateSignatureModel {
		return $this->where('name', ...$data);
	}

	public function whereStrokes(...$data): DateSignatureModel {
		return $this->where('strokes', ...$data);
	}

	public function whereVia(...$data): DateSignatureModel {
		return $this->where('via', ...$data);
	}

	public function whereLate(...$data): DateSignatureModel {
		return $this->where('late', ...$data);
	}

	public function whereReason(...$data): DateSignatureModel {
		return $this->where('reason', ...$data);
	}

	public function whereSignedBy(...$data): DateSignatureModel {
		return $this->where('signedBy', ...$data);
	}

	public function whereIp(...$data): DateSignatureModel {
		return $this->where('ip', ...$data);
	}

	public function whereDevice(...$data): DateSignatureModel {
		return $this->where('device', ...$data);
	}

	public function whereHash(...$data): DateSignatureModel {
		return $this->where('hash', ...$data);
	}

	public function whereSignedAt(...$data): DateSignatureModel {
		return $this->where('signedAt', ...$data);
	}


}


abstract class DateSignatureCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): DateSignature {

		$e = new DateSignature();

		if(empty($id)) {
			DateSignature::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = DateSignature::getSelection();
		}

		if(DateSignature::model()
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
			$properties = DateSignature::getSelection();
		}

		if($sort !== NULL) {
			DateSignature::model()->sort($sort);
		}

		return DateSignature::model()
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

	public static function getNewElement(array $properties = []): DateSignature {

		return new DateSignature($properties);

	}

	public static function create(DateSignature $e): void {

		DateSignature::model()->insert($e);

	}

	public static function update(DateSignature $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = DateSignature::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, DateSignature $e, array $properties): void {

		self::$affected = DateSignature::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(DateSignature $e): void {

		$e->expects(['id']);

		self::$affected = DateSignature::model()->delete($e);

	}

}


class DateSignaturePage extends \ModulePage {

	protected string $module = 'learning\DateSignature';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? DateSignatureLib::getPropertiesCreate(),
		   $propertiesUpdate ?? DateSignatureLib::getPropertiesUpdate()
		);
	}

}
?>
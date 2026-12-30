<?php
namespace trial;

abstract class PhotoElement extends \Element {

	use \FilterElement;

	private static ?PhotoModel $model = NULL;

	public static function getSelection(): array {
		return Photo::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): PhotoModel {
		if(self::$model === NULL) {
			self::$model = new PhotoModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Photo::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class PhotoModel extends \ModuleModel {

	protected string $module = 'trial\Photo';
	protected string $package = 'trial';
	protected string $table = 'trialPhoto';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'participant' => ['element32', 'trial\Participant', 'cast' => 'element'],
			'variety' => ['element32', 'trial\Variety', 'cast' => 'element'],
			'criterion' => ['element32', 'trial\Criterion', 'cast' => 'element'],
			'hash' => ['textFixed', 'min' => 20, 'max' => 20, 'charset' => 'ascii', 'unique' => TRUE, 'cast' => 'string'],
			'caption' => ['text8', 'min' => 1, 'max' => 200, 'collate' => 'general', 'null' => TRUE, 'cast' => 'string'],
			'takenAt' => ['date', 'cast' => 'string'],
			'createdAt' => ['datetime', 'cast' => 'string'],
			'createdBy' => ['element32', 'user\User', 'null' => TRUE, 'cast' => 'element'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'participant', 'variety', 'criterion', 'hash', 'caption', 'takenAt', 'createdAt', 'createdBy'
		]);

		$this->propertiesToModule += [
			'participant' => 'trial\Participant',
			'variety' => 'trial\Variety',
			'criterion' => 'trial\Criterion',
			'createdBy' => 'user\User',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['participant', 'variety', 'criterion'],
			['criterion']
		]);

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['hash']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'createdAt' :
				return new \Sql('NOW()');

			case 'createdBy' :
				return \user\ConnectionLib::getOnline();

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function select(...$fields): PhotoModel {
		return parent::select(...$fields);
	}

	public function where(...$data): PhotoModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): PhotoModel {
		return $this->where('id', ...$data);
	}

	public function whereParticipant(...$data): PhotoModel {
		return $this->where('participant', ...$data);
	}

	public function whereVariety(...$data): PhotoModel {
		return $this->where('variety', ...$data);
	}

	public function whereCriterion(...$data): PhotoModel {
		return $this->where('criterion', ...$data);
	}

	public function whereHash(...$data): PhotoModel {
		return $this->where('hash', ...$data);
	}

	public function whereCaption(...$data): PhotoModel {
		return $this->where('caption', ...$data);
	}

	public function whereTakenAt(...$data): PhotoModel {
		return $this->where('takenAt', ...$data);
	}

	public function whereCreatedAt(...$data): PhotoModel {
		return $this->where('createdAt', ...$data);
	}

	public function whereCreatedBy(...$data): PhotoModel {
		return $this->where('createdBy', ...$data);
	}


}


abstract class PhotoCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Photo {

		$e = new Photo();

		if(empty($id)) {
			Photo::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Photo::getSelection();
		}

		if(Photo::model()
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
			$properties = Photo::getSelection();
		}

		if($sort !== NULL) {
			Photo::model()->sort($sort);
		}

		return Photo::model()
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

	public static function getNewElement(array $properties = []): Photo {

		return new Photo($properties);

	}

	public static function create(Photo $e): void {

		Photo::model()->insert($e);

	}

	public static function update(Photo $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Photo::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Photo $e, array $properties): void {

		self::$affected = Photo::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Photo $e): void {

		$e->expects(['id']);

		self::$affected = Photo::model()->delete($e);

	}

}


class PhotoPage extends \ModulePage {

	protected string $module = 'trial\Photo';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? PhotoLib::getPropertiesCreate(),
		   $propertiesUpdate ?? PhotoLib::getPropertiesUpdate()
		);
	}

}
?>
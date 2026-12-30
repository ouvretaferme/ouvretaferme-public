<?php
namespace trial;

abstract class FunderElement extends \Element {

	use \FilterElement;

	private static ?FunderModel $model = NULL;

	public static function getSelection(): array {
		return Funder::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): FunderModel {
		if(self::$model === NULL) {
			self::$model = new FunderModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Funder::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class FunderModel extends \ModuleModel {

	protected string $module = 'trial\Funder';
	protected string $package = 'trial';
	protected string $table = 'trialFunder';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'trial' => ['element32', 'trial\Trial', 'cast' => 'element'],
			'name' => ['text8', 'min' => 1, 'max' => 100, 'collate' => 'general', 'cast' => 'string'],
			'logo' => ['textFixed', 'min' => 30, 'max' => 30, 'charset' => 'ascii', 'null' => TRUE, 'cast' => 'string'],
			'position' => ['int8', 'min' => 0, 'max' => NULL, 'cast' => 'int'],
			'createdAt' => ['datetime', 'cast' => 'string'],
			'createdBy' => ['element32', 'user\User', 'null' => TRUE, 'cast' => 'element'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'trial', 'name', 'logo', 'position', 'createdAt', 'createdBy'
		]);

		$this->propertiesToModule += [
			'trial' => 'trial\Trial',
			'createdBy' => 'user\User',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['trial']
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

	public function select(...$fields): FunderModel {
		return parent::select(...$fields);
	}

	public function where(...$data): FunderModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): FunderModel {
		return $this->where('id', ...$data);
	}

	public function whereTrial(...$data): FunderModel {
		return $this->where('trial', ...$data);
	}

	public function whereName(...$data): FunderModel {
		return $this->where('name', ...$data);
	}

	public function whereLogo(...$data): FunderModel {
		return $this->where('logo', ...$data);
	}

	public function wherePosition(...$data): FunderModel {
		return $this->where('position', ...$data);
	}

	public function whereCreatedAt(...$data): FunderModel {
		return $this->where('createdAt', ...$data);
	}

	public function whereCreatedBy(...$data): FunderModel {
		return $this->where('createdBy', ...$data);
	}


}


abstract class FunderCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Funder {

		$e = new Funder();

		if(empty($id)) {
			Funder::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Funder::getSelection();
		}

		if(Funder::model()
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
			$properties = Funder::getSelection();
		}

		if($sort !== NULL) {
			Funder::model()->sort($sort);
		}

		return Funder::model()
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

	public static function getNewElement(array $properties = []): Funder {

		return new Funder($properties);

	}

	public static function create(Funder $e): void {

		Funder::model()->insert($e);

	}

	public static function update(Funder $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Funder::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Funder $e, array $properties): void {

		self::$affected = Funder::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Funder $e): void {

		$e->expects(['id']);

		self::$affected = Funder::model()->delete($e);

	}

}


class FunderPage extends \ModulePage {

	protected string $module = 'trial\Funder';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? FunderLib::getPropertiesCreate(),
		   $propertiesUpdate ?? FunderLib::getPropertiesUpdate()
		);
	}

}
?>
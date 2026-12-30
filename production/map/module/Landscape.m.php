<?php
namespace map;

abstract class LandscapeElement extends \Element {

	use \FilterElement;

	private static ?LandscapeModel $model = NULL;

	public static function getSelection(): array {
		return Landscape::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): LandscapeModel {
		if(self::$model === NULL) {
			self::$model = new LandscapeModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Landscape::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class LandscapeModel extends \ModuleModel {

	protected string $module = 'map\Landscape';
	protected string $package = 'map';
	protected string $table = 'mapLandscape';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'structure' => ['element32', 'structure\Structure', 'cast' => 'element'],
			'tileX' => ['int32', 'cast' => 'int'],
			'tileY' => ['int32', 'cast' => 'int'],
			'features' => ['binary32', 'null' => TRUE, 'cast' => 'binary'],
			'failedAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
			'uncoveredAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
			'createdAt' => ['datetime', 'cast' => 'string'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'structure', 'tileX', 'tileY', 'features', 'failedAt', 'uncoveredAt', 'createdAt'
		]);

		$this->propertiesToModule += [
			'structure' => 'structure\Structure',
		];

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['structure', 'tileX', 'tileY']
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

	public function select(...$fields): LandscapeModel {
		return parent::select(...$fields);
	}

	public function where(...$data): LandscapeModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): LandscapeModel {
		return $this->where('id', ...$data);
	}

	public function whereStructure(...$data): LandscapeModel {
		return $this->where('structure', ...$data);
	}

	public function whereTileX(...$data): LandscapeModel {
		return $this->where('tileX', ...$data);
	}

	public function whereTileY(...$data): LandscapeModel {
		return $this->where('tileY', ...$data);
	}

	public function whereFeatures(...$data): LandscapeModel {
		return $this->where('features', ...$data);
	}

	public function whereFailedAt(...$data): LandscapeModel {
		return $this->where('failedAt', ...$data);
	}

	public function whereUncoveredAt(...$data): LandscapeModel {
		return $this->where('uncoveredAt', ...$data);
	}

	public function whereCreatedAt(...$data): LandscapeModel {
		return $this->where('createdAt', ...$data);
	}


}


abstract class LandscapeCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Landscape {

		$e = new Landscape();

		if(empty($id)) {
			Landscape::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Landscape::getSelection();
		}

		if(Landscape::model()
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
			$properties = Landscape::getSelection();
		}

		if($sort !== NULL) {
			Landscape::model()->sort($sort);
		}

		return Landscape::model()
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

	public static function getNewElement(array $properties = []): Landscape {

		return new Landscape($properties);

	}

	public static function create(Landscape $e): void {

		Landscape::model()->insert($e);

	}

	public static function update(Landscape $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Landscape::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Landscape $e, array $properties): void {

		self::$affected = Landscape::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Landscape $e): void {

		$e->expects(['id']);

		self::$affected = Landscape::model()->delete($e);

	}

}


class LandscapePage extends \ModulePage {

	protected string $module = 'map\Landscape';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? LandscapeLib::getPropertiesCreate(),
		   $propertiesUpdate ?? LandscapeLib::getPropertiesUpdate()
		);
	}

}
?>
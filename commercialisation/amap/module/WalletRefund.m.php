<?php
namespace amap;

abstract class WalletRefundElement extends \Element {

	use \FilterElement;

	private static ?WalletRefundModel $model = NULL;

	public static function getSelection(): array {
		return WalletRefund::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): WalletRefundModel {
		if(self::$model === NULL) {
			self::$model = new WalletRefundModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('WalletRefund::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class WalletRefundModel extends \ModuleModel {

	protected string $module = 'amap\WalletRefund';
	protected string $package = 'amap';
	protected string $table = 'amapWalletRefund';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'wallet' => ['element32', 'payment\Wallet', 'unique' => TRUE, 'cast' => 'element'],
			'overpaid' => ['decimal', 'digits' => 8, 'decimal' => 2, 'min' => 0.0, 'max' => 999999.99, 'cast' => 'float'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'wallet', 'overpaid'
		]);

		$this->propertiesToModule += [
			'wallet' => 'payment\Wallet',
		];

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['wallet']
		]);

	}

	public function select(...$fields): WalletRefundModel {
		return parent::select(...$fields);
	}

	public function where(...$data): WalletRefundModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): WalletRefundModel {
		return $this->where('id', ...$data);
	}

	public function whereWallet(...$data): WalletRefundModel {
		return $this->where('wallet', ...$data);
	}

	public function whereOverpaid(...$data): WalletRefundModel {
		return $this->where('overpaid', ...$data);
	}


}


abstract class WalletRefundCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): WalletRefund {

		$e = new WalletRefund();

		if(empty($id)) {
			WalletRefund::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = WalletRefund::getSelection();
		}

		if(WalletRefund::model()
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
			$properties = WalletRefund::getSelection();
		}

		if($sort !== NULL) {
			WalletRefund::model()->sort($sort);
		}

		return WalletRefund::model()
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

	public static function getNewElement(array $properties = []): WalletRefund {

		return new WalletRefund($properties);

	}

	public static function create(WalletRefund $e): void {

		WalletRefund::model()->insert($e);

	}

	public static function update(WalletRefund $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = WalletRefund::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, WalletRefund $e, array $properties): void {

		self::$affected = WalletRefund::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(WalletRefund $e): void {

		$e->expects(['id']);

		self::$affected = WalletRefund::model()->delete($e);

	}

}


class WalletRefundPage extends \ModulePage {

	protected string $module = 'amap\WalletRefund';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? WalletRefundLib::getPropertiesCreate(),
		   $propertiesUpdate ?? WalletRefundLib::getPropertiesUpdate()
		);
	}

}
?>
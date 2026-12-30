<?php
namespace trial;

abstract class ParticipantElement extends \Element {

	use \FilterElement;

	private static ?ParticipantModel $model = NULL;

	public static function getSelection(): array {
		return Participant::model()->getProperties();
	}

	public static function resetModel(): void {
		self::$model = NULL;
	}

	public static function model(): ParticipantModel {
		if(self::$model === NULL) {
			self::$model = new ParticipantModel();
		}
		return self::$model;
	}

	public static function fail(string|\FailException $failName, array $arguments = [], ?string $wrapper = NULL): bool {
		return \Fail::log('Participant::'.$failName, $arguments, $wrapper);
	}

	public static function getValidator(string $property): \PropertyValidator {
		return new \PropertyValidator(
			self::model(),
			$property,
		);
	}

}


class ParticipantModel extends \ModuleModel {

	protected string $module = 'trial\Participant';
	protected string $package = 'trial';
	protected string $table = 'trialParticipant';

	public function __construct() {

		parent::__construct();

		$this->properties = array_merge($this->properties, [
			'id' => ['serial32', 'cast' => 'int'],
			'trial' => ['element32', 'trial\Trial', 'cast' => 'element'],
			'user' => ['element32', 'user\User', 'cast' => 'element'],
			'number' => ['int16', 'min' => 1, 'max' => NULL, 'cast' => 'int'],
			'anonymous' => ['bool', 'cast' => 'bool'],
			'invitedAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
			'remindedAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
			'declinedAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
			'startedAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
			'finishedAt' => ['datetime', 'null' => TRUE, 'cast' => 'string'],
			'createdAt' => ['datetime', 'cast' => 'string'],
			'createdBy' => ['element32', 'user\User', 'null' => TRUE, 'cast' => 'element'],
		]);

		$this->propertiesList = array_merge($this->propertiesList, [
			'id', 'trial', 'user', 'number', 'anonymous', 'invitedAt', 'remindedAt', 'declinedAt', 'startedAt', 'finishedAt', 'createdAt', 'createdBy'
		]);

		$this->propertiesToModule += [
			'trial' => 'trial\Trial',
			'user' => 'user\User',
			'createdBy' => 'user\User',
		];

		$this->indexConstraints = array_merge($this->indexConstraints, [
			['user']
		]);

		$this->uniqueConstraints = array_merge($this->uniqueConstraints, [
			['trial', 'user'],
			['trial', 'number']
		]);

	}

	public function getDefaultValue(string $property) {

		switch($property) {

			case 'anonymous' :
				return FALSE;

			case 'createdAt' :
				return new \Sql('NOW()');

			case 'createdBy' :
				return \user\ConnectionLib::getOnline();

			default :
				return parent::getDefaultValue($property);

		}

	}

	public function select(...$fields): ParticipantModel {
		return parent::select(...$fields);
	}

	public function where(...$data): ParticipantModel {
		return parent::where(...$data);
	}

	public function whereId(...$data): ParticipantModel {
		return $this->where('id', ...$data);
	}

	public function whereTrial(...$data): ParticipantModel {
		return $this->where('trial', ...$data);
	}

	public function whereUser(...$data): ParticipantModel {
		return $this->where('user', ...$data);
	}

	public function whereNumber(...$data): ParticipantModel {
		return $this->where('number', ...$data);
	}

	public function whereAnonymous(...$data): ParticipantModel {
		return $this->where('anonymous', ...$data);
	}

	public function whereInvitedAt(...$data): ParticipantModel {
		return $this->where('invitedAt', ...$data);
	}

	public function whereRemindedAt(...$data): ParticipantModel {
		return $this->where('remindedAt', ...$data);
	}

	public function whereDeclinedAt(...$data): ParticipantModel {
		return $this->where('declinedAt', ...$data);
	}

	public function whereStartedAt(...$data): ParticipantModel {
		return $this->where('startedAt', ...$data);
	}

	public function whereFinishedAt(...$data): ParticipantModel {
		return $this->where('finishedAt', ...$data);
	}

	public function whereCreatedAt(...$data): ParticipantModel {
		return $this->where('createdAt', ...$data);
	}

	public function whereCreatedBy(...$data): ParticipantModel {
		return $this->where('createdBy', ...$data);
	}


}


abstract class ParticipantCrud extends \ModuleCrud {

 private static array $cache = [];
 private static ?int $affected = NULL;

	public static function getById(mixed $id, array $properties = []): Participant {

		$e = new Participant();

		if(empty($id)) {
			Participant::model()->reset();
			return $e;
		}

		if($properties === []) {
			$properties = Participant::getSelection();
		}

		if(Participant::model()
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
			$properties = Participant::getSelection();
		}

		if($sort !== NULL) {
			Participant::model()->sort($sort);
		}

		return Participant::model()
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

	public static function getNewElement(array $properties = []): Participant {

		return new Participant($properties);

	}

	public static function create(Participant $e): void {

		Participant::model()->insert($e);

	}

	public static function update(Participant $e, array $properties): void {

		$e->expects(['id']);

		self::$affected = Participant::model()
			->select($properties)
			->update($e);

	}

	public static function updateCollection(\Collection $c, Participant $e, array $properties): void {

		self::$affected = Participant::model()
			->select($properties)
			->whereId('IN', $c)
			->update($e->extracts($properties));

	}

	public static function delete(Participant $e): void {

		$e->expects(['id']);

		self::$affected = Participant::model()->delete($e);

	}

}


class ParticipantPage extends \ModulePage {

	protected string $module = 'trial\Participant';

	public function __construct(
	   ?\Closure $start = NULL,
	   \Closure|array|null $propertiesCreate = NULL,
	   \Closure|array|null $propertiesUpdate = NULL
	) {
		parent::__construct(
		   $start,
		   $propertiesCreate ?? ParticipantLib::getPropertiesCreate(),
		   $propertiesUpdate ?? ParticipantLib::getPropertiesUpdate()
		);
	}

}
?>
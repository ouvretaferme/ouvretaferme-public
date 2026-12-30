<?php
namespace pass;

/**
 * La connexion d'une passe de cron jouée sous la transaction d'un test. Une passe n'a pas de transaction autour d'elle :
 * chaque geste valide la sienne, et celle qu'il laisse ouverte se perd avec le processus, MySQL l'annulant quand la
 * connexion se ferme. `run()` joue cela : la pile du cadriciel repart de zéro, la transaction que le produit ouvre
 * devient un point de sauvegarde, et celle qui reste ouverte à la fin de la passe s'annule. Le décor, écrit avant, reste.
 *
 * `failIn()` fait échouer, une seule fois, la première requête de la prochaine transaction que la méthode nommée ouvre
 * dans la passe. MySQL lève lui-même l'erreur (`SIGNAL`), que le cadriciel traite comme une vraie (`\Database`). Avec
 * `$left`, la méthode en échec garde sa transaction ouverte, comme si elle oubliait son `rollBack()`. Avec `$match`,
 * l'erreur tombe sur la première requête qu'il reconnait, une fois ce qui la précède écrit : c'est ce que la transaction
 * doit défaire. Une transaction de la méthode qu'aucune requête n'arrête laisse l'erreur à la suivante. Sans méthode,
 * l'erreur tombe sur la première requête de la passe que `$match` reconnait, dans une transaction ou hors d'elle.
 *
 * Elle se pose par `install()` avant la transaction du test, et `uninstall()` rend la connexion d'avant.
 */
class CronDatabaseFixture extends \Database {

	// Verrou attendu plus de `innodb_lock_wait_timeout` secondes : MySQL ne défait que la requête, la transaction reste
	// ouverte. Interblocage : il défait la transaction, et le cadriciel refuse toute requête jusqu'au `rollBack()`
	const int LOCK_WAIT = 1205;
	const int DEADLOCK = 1213;

	/** Les méthodes qui ont ouvert une transaction pendant la dernière passe, une fois chacune, dans l'ordre. */
	public array $openers = [];

	/** La méthode dont une requête a échoué pendant la dernière passe, NULL quand aucune ne l'a fait. */
	public ?string $failed = NULL;

	private bool $running = FALSE;
	private bool $failing = FALSE;
	private ?string $failMethod = NULL;
	private int $failCode = self::LOCK_WAIT;
	private bool $failLeft = FALSE;
	private ?\Closure $failMatch = NULL;

	private static ?\Database $initial = NULL;

	public static function install(): self {

		self::$initial = Pass::model()->pdo();

		$database = new self('pass');
		self::set($database);

		return $database;

	}

	public static function uninstall(): void {

		self::set(self::$initial);
		self::$initial = NULL;

	}

	private static function set(\Database $database): void {

		$property = new \ReflectionProperty(\ModuleModel::class, 'db');
		$property->setValue(NULL, [self::getServer() => $database] + $property->getValue());

	}

	// La clé des connexions du cadriciel (`ModuleModel::db()`)
	private static function getServer(): string {

		$server = \Database::SERVER('pass');

		return $server['host'].':'.$server['port'];

	}

	public function failIn(?string $method, int $code = self::LOCK_WAIT, bool $left = FALSE, ?\Closure $match = NULL): void {
		$this->failMethod = $method;
		$this->failCode = $code;
		$this->failLeft = $left;
		$this->failMatch = $match;
	}

	/**
	 * Joue `$cron` comme un processus à lui, et rend TRUE quand il finit sans transaction ouverte.
	 */
	public function run(\Closure $cron): bool {

		$initial = [];

		// Sous la transaction d'un test, le cadriciel ouvre et défait la sienne sans passer par `beginTransaction()` ni `rollBack()`
		foreach(['dbTransactionStack' => 0, 'dbTransactionBase' => 0, 'dbTransactionTest' => FALSE] as $name => $value) {
			$property = new \ReflectionProperty(\ModuleModel::class, $name);
			$initial[$name] = $property->getValue();
			$property->setValue(NULL, [self::getServer() => $value] + $initial[$name]);
		}

		$this->openers = [];
		$this->failed = NULL;
		$this->failing = ($this->failMethod === NULL and $this->failMatch !== NULL);
		$this->running = TRUE;

		try {

			$cron();

			$closed = (Pass::model()->inTransaction() === FALSE);

		} finally {

			// La fin du processus, qui lève quand la transaction du test est perdue
			try {
				\ModuleModel::rollBackEverything();
			} finally {

				$this->running = FALSE;
				$this->failing = FALSE;
				$this->failMethod = NULL;
				$this->failLeft = FALSE;
				$this->failMatch = NULL;

				foreach($initial as $name => $value) {
					new \ReflectionProperty(\ModuleModel::class, $name)->setValue(NULL, $value);
				}

			}

		}

		return $closed;

	}

	/**
	 * Joue `$run`, puis défait tout ce qu'il a écrit : le même décor sert à plusieurs passes.
	 */
	public function isolate(\Closure $run): mixed {

		$this->exec('SAVEPOINT passDecor');

		try {
			return $run();
		} finally {
			$this->exec('ROLLBACK TO SAVEPOINT passDecor');
		}

	}

	#[\Override]
	public function beginTransaction(): bool {

		if($this->running === FALSE) {
			return parent::beginTransaction();
		}

		// Une perte encore notée ici est vraie, `rollBack()` effaçant celle qui se simule : la transaction du test n'est plus
		// là, et la passe écrirait pour de bon
		$this->checkTestTransaction();
		$this->exec('SAVEPOINT passCron');

		// `ModuleModel::beginTransaction()` n'arrive ici que pour la transaction la plus extérieure
		$method = self::getCaller();

		if(in_array($method, $this->openers, TRUE) === FALSE) {
			$this->openers[] = $method;
		}

		if($method === $this->failMethod) {
			$this->failing = TRUE;
		}

		return TRUE;

	}

	#[\Override]
	public function commit(): bool {

		if($this->running === FALSE) {
			return parent::commit();
		}

		$this->endMatch();

		// Comme `\Database::commit()` : une transaction que MySQL a défaite s'annule, et l'appelant l'apprend
		$transactionLost = $this->getTransactionLost()->getValue($this);

		if($transactionLost !== NULL) {
			$this->rollBack();
			throw new \TransactionAbortedException('Transaction rolled back by MySQL, nothing to commit: '.$transactionLost);
		}

		$this->exec('RELEASE SAVEPOINT passCron');

		return TRUE;

	}

	#[\Override]
	public function rollBack(): bool {

		if($this->running === FALSE) {
			return parent::rollBack();
		}

		$this->endMatch();

		// Le retour arrière oublié : `ModuleModel::rollBack()` vient de vider la pile, qui compte encore cette transaction
		if($this->failLeft and self::getCaller() === $this->failed) {

			$this->failLeft = FALSE;

			$property = new \ReflectionProperty(\ModuleModel::class, 'dbTransactionStack');
			$property->setValue(NULL, [self::getServer() => 1] + $property->getValue());

			return TRUE;

		}

		// Le `rollBack()` attendu après un interblocage rouvre la connexion aux requêtes
		$transactionLost = $this->getTransactionLost()->getValue($this);
		$this->getTransactionLost()->setValue($this, NULL);

		try {
			$this->exec('ROLLBACK TO SAVEPOINT passCron');
		} catch(\QueryDatabaseException $exception) {

			if($transactionLost === NULL) {
				throw $exception;
			}

			// La perte est vraie, d'ordinaire un interblocage avec un test voisin : MySQL a défait aussi le point de sauvegarde
			// et le décor. Dite avec sa cause, elle fait rejouer la méthode sur un interblocage (`TestLib::play()`)
			$this->getTransactionLost()->setValue($this, $transactionLost);
			$this->checkTestTransaction();

		}

		return TRUE;

	}

	#[\Override]
	public function exec($statement, bool $hasRows = FALSE): int {
		return parent::exec($this->fail($statement), $hasRows);
	}

	#[\Override]
	public function select($statement, ...$options) {
		return parent::select($this->fail($statement), ...$options);
	}

	// La méthode du produit qui appelle `ModuleModel::beginTransaction()` ou `ModuleModel::rollBack()`, d'où l'on vient
	private static function getCaller(): string {

		$trace = array_filter(
			debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
			fn(array $frame) => in_array($frame['class'] ?? NULL, [self::class, \ModuleModel::class], TRUE) === FALSE
		);

		return array_first($trace)['function'];

	}

	// L'erreur qui a défait la transaction, NULL tant qu'elle est valable : `\Database` la garde pour elle
	private function getTransactionLost(): \ReflectionProperty {
		return new \ReflectionProperty(\Database::class, 'transactionLost');
	}

	// La transaction de la méthode se ferme sans qu'aucune de ses requêtes ait répondu à `$match`
	private function endMatch(): void {

		if($this->failMethod !== NULL and $this->failMatch !== NULL) {
			$this->failing = FALSE;
		}

	}

	// La requête du produit, ou celle qui lève à sa place l'erreur demandée
	private function fail(string $statement): string {

		if(
			$this->failing === FALSE or
			($this->failMatch !== NULL and ($this->failMatch)($statement) === FALSE)
		) {
			return $statement;
		}

		$this->failed = $this->failMethod;
		$this->failMethod = NULL;
		$this->failing = FALSE;

		return 'SIGNAL SQLSTATE \'HY000\' SET MYSQL_ERRNO = '.$this->failCode.', MESSAGE_TEXT = \'erreur du test\'';

	}

}
?>

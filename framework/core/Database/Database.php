<?php
/**
 * This class is a factory for database connections.>
 */

class Database extends PDO {

	/**
	 * List of registered servers
	 *
	 * @var array
	 */
	protected static $servers = [];

	/**
	 * List of registered databases
	 *
	 * @var array
	 */
	protected static $bases = [];

	/**
	 * List of registered packages and their base
	 *
	 * @var array
	 */
	protected static $packages = [];

	/**
	 * Connection parameters
	 *
	 * @var array
	 */
	protected static $connections = [];

	private $instances = [];

	/**
	 * Current parameters
	 *
	 * @var string
	 */
	protected $params;

	private static int $count = 0;
	private static float $time = 0.0;

	/**
	 * Class configuration
	 */
	private static $debug = FALSE; // Display each query
	private static bool $serverTiming = FALSE;

	private static ?array $captured = NULL;

	private static int $duplicates = 0;
	private static array $hashes = [];
	private static array $statements = [];
	private static bool $journal = FALSE;

	/**
	 * Sans effet : rien ne se rejoue (exec()). Une configuration de serveur peut encore la passer en
	 * option, et la retirer ferait lever ce fichier de configuration.
	 */
	const MAX_RECONNECTIONS = "Max number of reconnections";

	/**
	 * Un interblocage, et les deux façons de MySQL de dire une connexion perdue : 1213 « Deadlock found when trying to get
	 * lock », 2006 « MySQL server has gone away », 2013 « Lost connection to MySQL server during query ».
	 */
	private const ERROR_DEADLOCK = 1213;
	private const ERRORS_LOST = [2006, 2013];
	private const ERRORS_TRANSACTION = [self::ERROR_DEADLOCK, ...self::ERRORS_LOST];

	/**
	 * L'erreur MySQL qui a défait la transaction de cette connexion, NULL tant qu'elle tient.
	 */
	private ?Throwable $transactionLost = NULL;

	/**
	 * Vrai depuis une connexion perdue que rien n'a pu rouvrir : PDO n'en a plus aucune et répond 2014 à tout, le serveur
	 * revenu ou non. Ce qui suit retente donc d'abord l'ouverture.
	 */
	private bool $isDisconnected = FALSE;

	private string $package;
	private array $options;

	/**
	 * DatabaseFactory constructor
	 *
	 * @param string $package A package name
	 * @param array $options Options for the connection
	 */
	public function __construct(string $package, array $options = []) {

		$this->package = $package;
		$this->options = $options;

		if(strpos($package, '@') !== FALSE) {
			list($package, $at) = explode('@', $package, 2);
		} else {
			$at = NULL;
		}

		// Check is the package is registered
		if(isset(self::$packages[$package]) === FALSE) {
			throw new ConnectionDatabaseException("Package '".$package."' is not registered");
		}

		// Check is the base is registered
		if(isset(self::$bases[self::$packages[$package]]) === FALSE) {
			throw new ConnectionDatabaseException("Base '".self::$packages[$package]."' is not registered");
		}

		$this->params = self::$servers[self::$bases[self::$packages[$package]]];

		if($at !== NULL) {

			if(isset($this->params['@'.$at])) {
				$this->params = $this->params['@'.$at] + $this->params;
			} else {
				throw new ConnectionDatabaseException("Access '".$package."@".$at."' is not registered");
			}

		}

		$login = $this->params['login'];
		$password = $this->params['password'];

		$options += $this->params['options'] ?? [];
		$options += [
			PDO::ATTR_PERSISTENT => FALSE,
		];

		if($this->params['type'] === 'MySQL') {
			$options += [
				\Pdo\Mysql::ATTR_DIRECT_QUERY => TRUE,
				\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => TRUE,
				\Pdo\Mysql::ATTR_INIT_COMMAND => "SET NAMES 'utf8mb4'",
			];
		}

		// Toute erreur de requête lève : handleFailure() ne se lit que dans un catch, jamais sur un FALSE rendu
		$options[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;

		try {

			$dsn = $this->dsn($this->params);

			parent::__construct(
				$dsn,
				$login, $password,
				$options
			);

		}
		catch(PDOException $e) {

			$message = $e->getMessage();

			if(preg_match("/SQLSTATE\[([0-9]+)\]\s*\[([0-9]+)\]/si", $e->getMessage(), $result)) {

				$sqlSpecificCode = (int)$result[2];

				$code = $sqlSpecificCode;

			} else {
				$code = $e->getCode();
			}

			throw new ConnectionDatabaseException($message, 9990000 + $code);

		}

		$this->isDisconnected = FALSE;

		if(Clock::isSet()) {
			$this->exec('SET timestamp = '.Clock::timestamp());
		}

	}

	private function dsn(array $params): string {

		switch($params['type']) {
			case 'MySQL' :
				return "mysql:host=".$params['host'];
			default :
				throw new Exception($params['type'].' is not supported');
		}

	}

	/**
	 * Add a new server
	 *
	 * [
	 *		'type' => 'MySQL',
	 *		'host' => '127.0.0.1',
	 *		'port' => 3306,
	 *		'login' => 'root',
	 *		'password' => '???',
	 *		'bases' => ['dev', 'session'],
	 *		'@replication' => [
	 *			'host' => '127.0.0.1',
	 *		]
	 *	]
	 *
	 * @param array $server
	 */
	public static function addServer(array $server) {

		array_expects($server, ['name', 'type', 'host', 'port', 'login', 'password', 'bases']);

		$name = $server['name'];

		self::$servers[$name] = $server;

		foreach($server['bases'] as $base) {
			self::$bases[$base] = $name;
		}

	}

	public static function addBase(string $base, string $server) {
		self::$bases[$base] = $server;
	}

	public static function getServerByBase(string $base): ?string {
		return self::$bases[$base] ?? NULL;
	}

	/**
	 * Reset server configuration
	 */
	public static function resetServers() {
		self::$servers = [];
		self::$bases = [];
	}

	/**
	 * Link package to base
	 */
	public static function setPackage(string $package, string $base): void {
		self::$packages[$package] = $base;
	}

	/**
	 * Link packages to bases
	 *
	 * [
	 *		'Cache' => 'cache',
	 *	]
	 *
	 */
	public static function setPackages(array $packages): void {
		self::$packages = $packages;
	}

	/**
	 * Return registered packages
	 *
	 * @return array
	 */
	public static function getPackages(): array {
		return self::$packages;
	}

	/**
	 * Check if a connection exists
	 */
	public static function hasConnection(string $connection): bool {
		return isset(self::$connections[$connection]);
	}

	/**
	 * Get Database files
	 */
	public function __get(string $property) {

		if(isset($this->instances[$property]) === FALSE) {

			$class = $this->params['type'].ucfirst($property);
			$file = LIME_DIRECTORY.'/framework/core/Database/drivers/'.$this->params['type'].'/'.$class.'.php';

			require_once $file;

			$this->instances[$property] = new $class($this);

		}

		return $this->instances[$property];


	}

	/**
	 * Get server parameters for a package
	 *
	 * @param string $package
	 *
	 * @return array
	 */
	public static function SERVER(string $package): array {

		if(strpos($package, '@') !== FALSE) {
			list($package, $at) = explode('@', $package, 2);
		} else {
			$at = NULL;
		}

		$base = self::getBase($package);

		if($base === NULL) {
			throw new Exception('Could not find package \''.$package.'\'');
		}

		$serverId = self::$bases[$base] ?? NULL;

		if($serverId === NULL) {
			throw new Exception('Could not find server for database \''.$base.'\'');
		}

		$server = self::$servers[$serverId] ?? NULL;

		if($server === NULL) {
			throw new Exception('Could not find server for package \''.$package.'\'');
		}

		if($at !== NULL) {
			return $server['@'.$at] + $server;
		} else {
			return $server;
		}

	}

	/**
	 * Get base for a package
	 *
	 * @param string $package
	 *
	 * @return string / null
	 */
	public static function getBase(string $package): string {
		if(isset(self::$packages[$package]) === FALSE) {
			throw new \Exception('Package \''.$package.'\' is not registered');
		}
		return self::$packages[$package];
	}

	/**
	 * Get a param of the current connection
	 *
	 * @param string $name Param name
	 *
	 * @return string / null Param value
	 */
	public function getParam(string $name) {
		return $this->params[$name] ?? NULL;
	}

	/**
	 * Execute a SQL query
	 *
	 * $hasRows must be set to TRUE for queries that return rows, such as OPTIMIZE, ALTER...
	 *
	 * Rien ne se rejoue : un interblocage ou une connexion perdue défait la transaction entière, et
	 * l'instruction rejouée seule partirait hors d'elle (handleFailure()).
	 */
	#[\Override]
	public function exec($statement, bool $hasRows = FALSE): int {

		$this->checkTransaction();

		$trace = $this->trace($statement);

		try {

			if($hasRows) {
				$result = $this->query($statement);
				$affected = $result->rowCount();
				$result->closeCursor();
			} else {
				$affected = parent::exec($statement);
			}

		} catch(PDOException $e) {
			$this->untrace($trace, $statement, __FUNCTION__);
			$this->handleFailure($statement, $e);
		}

		$this->untrace($trace, $statement, __FUNCTION__);

		return $affected;

	}

	/**
	 * Perform a select SQL query
	 *
	 */
	public function select($statement, ...$options) {

		$this->checkTransaction();

		$trace = $this->trace($statement);

		if($options === []) {
			$options = [PDO::FETCH_ASSOC];
		}

		try {
			$result = $this->query($statement, ...$options);
		} catch(PDOException $e) {
			$this->handleTransactionFailure($statement, $e);
		}

		$this->untrace($trace, $statement, __FUNCTION__);

		return $result;

	}

	/**
	 * Execute a SQL query and returns a unique result
	 *
	 * @param string $sql The SQL query
	 * @return mixed The first field of the first result, or false if there is no result
	 */
	public function selectUnique($statement) {

		$rs = $this->select($statement, PDO::FETCH_NUM);
		$row = $rs->fetch();
		$rs->closeCursor();
		return $row ? current($row) : NULL;

	}

	protected function handleFailure(string $statement, PDOException $e): void {

		list($sqlCode, $sqlSpecificCode, $sqlError) = $e->errorInfo;

		$sqlSpecificCode = (int)$sqlSpecificCode;

		// Lu avant la reconnexion, qui remplace la connexion par une autre sans transaction ouverte.
		$losesTransaction = $this->losesTransaction($sqlSpecificCode);

		if(in_array($sqlSpecificCode, self::ERRORS_LOST, TRUE)) {

			$exception = new LostServerException($sqlError, previous: $e);

			try {
				$this->reconnect();
			} finally {

				// Noté après la reconnexion, dont le `SET timestamp` d'une horloge réglée serait refusé, et
				// même quand elle échoue : la transaction est perdue dans les deux cas.
				if($losesTransaction) {
					$this->transactionLost = $exception;
				}

			}

			throw $exception;

		}

		if($sqlSpecificCode === self::ERROR_DEADLOCK) {

			$exception = new DeadLockException($sqlError, previous: $e);

			if($losesTransaction) {
				$this->transactionLost = $exception;
			}

			throw $exception;

		}

		throw new QueryDatabaseException(
			$sqlError." - Full SQL query: ".$statement, (int)$sqlSpecificCode
		);

	}

	/**
	 * Un interblocage et une connexion perdue sortent d'une lecture, d'une ouverture et d'une fermeture de
	 * transaction comme d'une écriture. Toute autre erreur y garde l'exception de PDO, que ses appelants lisent par
	 * `errorInfo`.
	 */
	private function handleTransactionFailure(string $statement, PDOException $e): never {

		if(in_array((int)($e->errorInfo[1] ?? 0), self::ERRORS_TRANSACTION, TRUE)) {
			$this->handleFailure($statement, $e);
		}

		throw $e;

	}

	private function ensureConnected(): void {

		if($this->isDisconnected) {
			$this->reconnect();
		}

	}

	private function reconnect(): void {

		$this->isDisconnected = TRUE;
		$this->__construct($this->package, $this->options);

	}

	/**
	 * Un interblocage (1213) ou une connexion perdue (2006, 2013) défait la transaction entière côté
	 * MySQL, sans que PDO ni la pile de `ModuleModel` le sachent. Ce qui s'écrirait ensuite partirait
	 * en autocommit, et le geste serait validé à moitié : la connexion refuse donc toute requête
	 * jusqu'au `rollBack()` de qui tient la transaction, y compris quand un `catch` a avalé l'erreur
	 * d'origine. Une attente de verrou dépassée (1205) n'est pas du nombre : tant que
	 * `innodb_rollback_on_timeout` vaut 0, sa valeur par défaut, MySQL ne défait que l'instruction, et
	 * la transaction reste valable.
	 */
	private function losesTransaction(int $sqlSpecificCode): bool {

		return (
			in_array($sqlSpecificCode, self::ERRORS_TRANSACTION, TRUE) and
			parent::inTransaction()
		);

	}

	private function checkTransaction(): void {

		if($this->transactionLost !== NULL) {
			throw new TransactionAbortedException('Transaction rolled back by MySQL, rollBack() expected before any query: '.$this->transactionLost->getMessage(), previous: $this->transactionLost);
		}

		$this->ensureConnected();

	}

	/**
	 * query() et quote() se jouent aussi sans select() ni exec(). Sur une connexion que rien n'a pu rouvrir, PDO répond
	 * 2014 au premier et fait tomber le processus sur le second.
	 */
	#[\Override]
	public function query(string $query, ?int $fetchMode = NULL, mixed ...$fetchModeArgs): PDOStatement|false {

		$this->ensureConnected();

		return parent::query($query, $fetchMode, ...$fetchModeArgs);

	}

	#[\Override]
	public function quote(string $string, int $type = PDO::PARAM_STR): string|false {

		$this->ensureConnected();

		return parent::quote($string, $type);

	}

	#[\Override]
	public function beginTransaction(): bool {

		$this->ensureConnected();

		try {
			$begun = parent::beginTransaction();
		} catch(PDOException $e) {
			$this->handleTransactionFailure('START TRANSACTION', $e);
		}

		$this->transactionLost = NULL;

		return $begun;

	}

	#[\Override]
	public function commit(): bool {

		if($this->transactionLost !== NULL) {

			$transactionLost = $this->transactionLost;

			$this->rollBack();

			throw new TransactionAbortedException('Transaction rolled back by MySQL, nothing to commit: '.$transactionLost->getMessage(), previous: $transactionLost);

		}

		return $this->closeTransaction('COMMIT', fn() => parent::commit());

	}

	/**
	 * Perdue à sa fermeture, la transaction n'attend plus de rollBack() : la pile de `ModuleModel` est déjà vide, et
	 * celui de l'appelant n'atteindrait pas la connexion.
	 */
	private function closeTransaction(string $statement, Closure $close): bool {

		try {
			return $close();
		} catch(PDOException $e) {

			try {
				$this->handleTransactionFailure($statement, $e);
			} finally {
				$this->transactionLost = NULL;
			}

		}

	}

	#[\Override]
	public function rollBack(): bool {

		$transactionLost = $this->transactionLost;

		$this->transactionLost = NULL;

		// Une transaction défaite par MySQL n'est plus ouverte, et une reconnexion a remplacé la
		// connexion par une autre qui n'en a jamais ouvert : PDO lèverait sur ce qui est le geste attendu.
		// Hors de ce cas, l'annulation d'une transaction absente lève toujours.
		if(
			$transactionLost !== NULL and
			parent::inTransaction() === FALSE
		) {
			return TRUE;
		}

		return $this->closeTransaction('ROLLBACK', fn() => parent::rollBack());

	}

	/**
	 * Annule ce que la connexion porte encore, sans lever quand une instruction DDL ou une reconnexion
	 * n'y a rien laissé
	 */
	public function rollBackIfOpened(): void {

		if(
			$this->transactionLost !== NULL or
			parent::inTransaction()
		) {
			$this->rollBack();
		}

	}

	/**
	 * Point de reprise que le code éprouvé ouvre à la place de sa transaction, sous celle d'un test
	 * (`ModuleModel::openTestTransaction()`). Il ne se compte pas parmi les requêtes, la production ne le
	 * jouant pas.
	 */
	const SAVEPOINT = 'limeTest';

	public function beginSavepoint(): bool {

		// Une transaction défaite par MySQL refuse la requête suivante : c'est elle qui le dira
		if($this->transactionLost === NULL) {
			parent::exec('SAVEPOINT '.self::SAVEPOINT);
		}

		return TRUE;

	}

	public function commitSavepoint(): bool {

		$this->checkTestTransaction();

		return TRUE;

	}

	public function rollBackSavepoint(): bool {

		$this->checkTestTransaction();

		// Une instruction DDL a validé la transaction et emporté le point de reprise : PDO le dit en levant
		if(parent::inTransaction() === FALSE) {
			return parent::rollBack();
		}

		parent::exec('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);

		return TRUE;

	}

	/**
	 * Point de reprise que le test pose lui-même (`ModuleModel::keepTestTransaction()`). Il porte un autre nom que
	 * celui du code éprouvé, qui se repose à chaque transaction : MySQL remplace un point du même nom.
	 */
	const SAVEPOINT_KEPT = 'limeKept';

	public function keepSavepoint(): void {

		$this->checkTestTransaction();

		// Hors d'une transaction, MySQL accepte l'instruction et ne garde rien
		if(parent::inTransaction() === FALSE) {
			throw new Exception('Transaction of the test committed by a DDL statement, with everything written before: nothing to keep');
		}

		parent::exec('SAVEPOINT '.self::SAVEPOINT_KEPT);

	}

	/** Rend FALSE quand le point a disparu avec sa transaction : défaite par MySQL, ou validée par une instruction DDL. */
	public function rewindSavepoint(): bool {

		if(
			$this->transactionLost !== NULL or
			parent::inTransaction() === FALSE
		) {
			return FALSE;
		}

		parent::exec('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT_KEPT);

		return TRUE;

	}

	/**
	 * Une transaction que MySQL a défaite emporte aussi le décor du test, que la production n'a pas : le
	 * cas s'arrête ici plutôt que de juger une base vidée. La connexion refuse encore toute requête après
	 * cette levée, qu'un `catch` du code éprouvé peut avaler : rien ne s'écrit ni ne se lit avant
	 * `ModuleModel::closeTestTransaction()`, et la perte reste connue du test.
	 */
	public function checkTestTransaction(): void {

		if($this->transactionLost !== NULL) {
			throw new TransactionAbortedException('Transaction of the test rolled back by MySQL, with everything written before: '.$this->transactionLost->getMessage(), previous: $this->transactionLost);
		}

	}

	/**
	 * Une transaction défaite par MySQL et que personne n'a encore annulée. Une requête brute (`query()`), que rien ne
	 * refuse après la perte, la fait dire fermée par PDO, comme après un commit implicite : la perte les distingue, n'étant
	 * notée que sur une transaction ouverte.
	 */
	public function isTransactionLost(): bool {
		return $this->transactionLost !== NULL;
	}


	public function trace(&$statement) {
		return microtime(TRUE);
	}

	public function untrace($trace, $sql, $function) {

		$time = microtime(TRUE) - $trace;

		self::$count++;
		self::$time += $time;

		if(self::$captured !== NULL) {
			self::$captured[] = trim(preg_replace("/[ \n\r\t]+/s", " ", $sql));
		}

		if(self::$serverTiming) {

			$hash = hash('xxh128', $sql);

			if(isset(self::$hashes[$hash])) {

				self::$duplicates++;

				self::$statements[$hash] ??= [
					'statement' => $sql,
					'executions' => 1,
					'time' => self::$hashes[$hash],
					'timeMax' => self::$hashes[$hash]
				];

				self::$statements[$hash]['executions']++;
				self::$statements[$hash]['time'] += $time;
				self::$statements[$hash]['timeMax'] = max(self::$statements[$hash]['timeMax'], $time);

			} else {

				self::$hashes[$hash] = $time;

				if($time * 1000 > \dev\DevSetting::QUERY_SLOW_MS) {
					self::$statements[$hash] = [
						'statement' => $sql,
						'executions' => 1,
						'time' => $time,
						'timeMax' => $time
					];
				}

			}

		}

		if(self::$debug) {

			$backtrace = array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 0);

			foreach($backtrace as $key => $value) {

				if(
					strpos($value['file'], LIME_DIRECTORY.'/framework/core/Database/') === 0 or
					$value['file'] === LIME_DIRECTORY.'/framework/core/Module.php'
				) {
					unset($backtrace[$key]);
					continue;
				} else {
					break;
				}

			}

			// Print debug information
			$sql = trim(preg_replace("/[ \n\r\t]+/s", " ", $sql));


			switch(Route::getRequestedWith()) {

				case 'cli' :
					echo ''.$function.'() (\033[01m'.self::$count.'\033[00m : ';
					echo $sql.' (\033[31m'.sprintf("%.5f", $time).' s.\033[00m)'."\n";
					break;

				default :

					$h = '';

					if(Route::getRequestedWith() === 'http') {
						$h .= '<div class="dev-sql">';
					}

					$h .= '<div class="dev-block">';
					$h .= '<div class="dev-extends" onclick="Dev.extends(this)"><span class="btn btn-primary btn-xs">'.self::$count.'</span> '.$this->api->color($sql).' (<span class="sql-query-time">'.sprintf("%.5f", $time).' s.'.'</span>)</div>';
					$h .= '<div class="dev-trace">';
					$h .= \dev\TraceLib::getHttp($backtrace);
					$h .= '</div>';
					$h .= '</div>';

					if(Route::getRequestedWith() === 'http') {
						$h .= '</div>';
					}

					register_shutdown_function(function() use($h) {
						echo $h;
					});

					break;
			}

		}

	}

	/**
	 * Change 'debug' parameter
	 *
	 * @param bool $trace
	 */
	public static function setDebug($debug) {
		self::$debug = (bool)$debug;
	}

	/**
	 * Get actual value of 'debug' parameter
	 *
	 * @return bool
	 */
	public static function getDebug() {
		return self::$debug;
	}

	public static function setServerTiming(bool $serverTiming): void {

		self::$serverTiming = $serverTiming;

		// PHP ne garde qu'un rappel par requête : un second header_register_callback() remplace celui-ci
		header_register_callback(function() {

			if(self::$serverTiming) {
				header('Server-Timing: '.self::getServerTiming());
			}

		});

		if($serverTiming and self::$journal === FALSE) {

			self::$journal = TRUE;

			// Une fonction inscrite pendant l'arrêt passe en fin de file : le journal compte aussi les
			// requêtes des fonctions d'arrêt inscrites après celle-ci (Route, session)
			register_shutdown_function(fn() => register_shutdown_function(fn() => self::journal()));

		}

	}

	public static function journal(): void {

		if(self::$serverTiming === FALSE) {
			return;
		}

		$count = self::$count;
		$time = self::$time;
		$duplicates = self::$duplicates;

		// Une exception levée à l'arrêt s'imprime à la suite de la réponse déjà rendue et casse un JSON ajax
		try {
			\dev\QueryLib::record();
		} catch(\Throwable) {
		}

		// L'en-tête part au premier envoi de la sortie, qui peut suivre les fonctions d'arrêt : sans
		// cette remise, il compterait l'écriture du journal
		self::$count = $count;
		self::$time = $time;
		self::$duplicates = $duplicates;

	}

	public static function getServerTiming(): string {
		return 'sql;dur='.sprintf('%.3F', self::$time * 1000).', sql-count;desc='.self::$count.', sql-duplicate;desc='.self::$duplicates;
	}

	public static function getQueryCount(): int {
		return self::$count;
	}

	/**
	 * Joue `$run` et rend les requêtes qu'il envoie, dans l'ordre, sans rien afficher. Une capture ouverte
	 * autour de celle-ci reçoit aussi ses requêtes.
	 */
	public static function capture(\Closure $run): array {

		$capturedBefore = self::$captured;
		self::$captured = [];

		try {
			$run();
			$queries = self::$captured;
		} finally {
			self::$captured = ($capturedBefore === NULL) ? NULL : array_merge($capturedBefore, self::$captured);
		}

		return $queries;

	}

	public static function getQueryTime(): float {
		return self::$time;
	}

	public static function getStatements(): array {
		return self::$statements;
	}

	public static function getQueryDuplicates(): int {
		return self::$duplicates;
	}

}

/*
 * Generic object for Database libraries
 *
 */
class DatabaseObject {

	/**
	 * Database object
	 *
	 * @var Database
	 */
	protected $db;

	/**
	 * DatabaseFactory constructor
	 *
	 * @param string $db A connection name or a Database object
	 */
	public function __construct($db) {

		if($db instanceof Database) {
			$this->db = $db;
		} else {
			$this->db = new Database($db);
		}

	}

}

/**
 * Exception thrown if a SQL query fails
 */
class QueryDatabaseException extends Exception {

	const ERROR_SYNTAX = 1149;
	const ERROR_DUPLICATE_ENTRY = 1062;
	const ERROR_CRASH = 1194;
	const ERROR_LOCK_WAIT_TIMEOUT = 1205;

}

/**
 * Exception thrown by a read as by a write when the server connection is lost (network or server
 * timeout, server restart). The connection is opened again, the query is not re-run. The PDOException
 * is the previous one. Lost during a COMMIT, the transaction may have been committed: unlike a dead lock,
 * the gesture cannot be replayed without reading what was written.
 */
class LostServerException extends Exception {}

/**
 * Exception thrown by a read as by a write when a dead lock occurs. The whole transaction is rolled back
 * by MySQL and nothing is re-run. The PDOException is the previous one.
 */
class DeadLockException extends Exception {}

/**
 * Exception thrown by any query on a connection whose transaction MySQL has rolled back, until rollBack()
 */
class TransactionAbortedException extends Exception {}


/**
 * Exception thrown if the connection to the database fails
 */
class ConnectionDatabaseException extends Exception {}
?>

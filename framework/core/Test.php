<?php
/**
 * Test
 */
abstract class Test {

	// Au-delà, evalNode() arrête node et échoue : un script qui ne rend pas la main bloquerait la passe entière
	const NODE_TIMEOUT = 60;

	// Au-delà, runProgram() arrête le programme, pour la même raison
	const PROGRAM_TIMEOUT = 300;

	// Le temps qu'un second processus a pour se mettre à attendre un verrou
	const BLOCKED_TIMEOUT = 15;

	private $ok = 0;
	private $ko = 0;
	private $trace = [];
	private $errorException = NULL;
	private string $method = '';

	/**
	 * Les programmes que la méthode en cours a lancés, moins ceux qu'elle a déjà finis (`startProgram()`).
	 *
	 * @var TestProgram[]
	 */
	private array $programs = [];

	/**
	 * Les vues déclarées par chaque fichier de vues, rangées par fichier (`getView()`).
	 *
	 * @var array<string, array<string, \View>>
	 */
	private static array $viewsByFile = [];

	public function getOk(): int {
		return $this->ok;
	}

	public function getKo(): int {
		return $this->ko;
	}

	public function setTestMethod(string $method): void {
		$this->method = $method;
	}

	public function getTestMethod(): string {
		return $this->method;
	}

	/**
	 * Une exception non prévue par le test : elle compte comme un échec, trace à l'appui, au lieu
	 * d'arrêter la campagne. (Auparavant elle remontait jusqu'à une page 500.)
	 */
	public function reportException(string $methodName, \Throwable $e): void {

		$this->ko++;

		// Une action qui rend une page, une redirection par exemple, n'a pas de message
		$message = ($e->getMessage() === '') ? $e::class : $e->getMessage();

		$this->trace[] = [
			NULL, NULL, TRUE, NULL,
			'Exception non attrapée : '.$message.' ('.$e->getFile().':'.$e->getLine().')',
			$e->getTrace(),
			$this->method,
			$this->getTestLine([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()])
		];

	}

	/**
	 * Un échec que le lanceur constate après la méthode, sur l'état où elle laisse le processus.
	 */
	public function reportLeak(string $methodName, string $message): void {

		$this->ko++;

		$method = new \ReflectionMethod($this, $methodName);
		$backtrace = [['file' => $method->getFileName(), 'line' => $method->getStartLine(), 'function' => $methodName]];

		$this->trace[] = [
			NULL, NULL, TRUE, NULL,
			$message,
			$backtrace,
			$methodName,
			$this->getTestLine($backtrace)
		];

	}

	/**
	 * Un échec que le lanceur constate après la dernière méthode, sur ce que le fichier laisse hors de la base
	 * (`dev\TestLib::addFileCheck()`).
	 */
	public function reportFileLeak(string $message): void {

		$this->ko++;

		$class = new \ReflectionClass($this);
		$backtrace = [['file' => $class->getFileName(), 'line' => $class->getStartLine(), 'function' => 'finalize']];

		$this->trace[] = [
			NULL, NULL, TRUE, NULL,
			$message,
			$backtrace,
			'',
			$this->getTestLine($backtrace)
		];

	}

	protected function setClock(string $datetime): void {

		if($this->method === '') {
			throw new Exception('Clock can only be set inside a test method');
		}

		Clock::set($datetime);

	}

	/**
	 * Déclare un avertissement que la méthode de test provoque, par le début de son texte : le lanceur le tait à chaque
	 * fois qu'il se lève d'ici à la fin de la méthode, compte tous les autres, et fait échouer la méthode s'il ne se lève
	 * pas. Il se déclare donc dans la méthode qui le provoque, `setUp()` valant pour toutes.
	 *
	 * Un second gestionnaire d'erreurs posé pour cela tairait aussi les autres : PHP n'appelle pas celui du lanceur.
	 */
	protected function expectWarning(string $message): void {

		if($this->method === '') {
			throw new Exception('A warning can only be expected inside a test method');
		}

		if($message === '') {
			throw new Exception('An expected warning needs the start of its text');
		}

		\dev\TestLib::addExpectedWarning($message);

	}

	protected function countQueries(\Closure $run): int {

		$count = \Database::getQueryCount();

		$run();

		return \Database::getQueryCount() - $count;

	}

	/**
	 * Le rang, dans des requêtes capturées par `\Database::capture()`, de la première lecture qui verrouille la
	 * ligne de `$e` à partir de `$from`, NULL s'il n'y en a pas. Un verrou pris sur un autre critère que
	 * l'identifiant se cherche par `findLockOn()`.
	 */
	protected function findLock(array $queries, Element $e, int $from = 0): ?int {

		return $this->findQuery($queries, fn(string $query) => (
			$this->isLock($query, $e::model()) and
			preg_match('/`id` = '.(int)$e['id'].'\b/', $query) === 1
		), $from);

	}

	/**
	 * Le rang de la première lecture qui verrouille une ligne de la table de `$m`, ou de n'importe quelle table
	 * sans `$m`, NULL s'il n'y en a pas.
	 */
	protected function findLockOn(array $queries, ?ModuleModel $m = NULL, int $from = 0): ?int {
		return $this->findQuery($queries, fn(string $query) => $this->isLock($query, $m), $from);
	}

	/**
	 * Le rang de la première requête qui répond à `$match` à partir du rang `$from`, NULL s'il n'y en a pas. Le rang
	 * est la clé de la requête dans `$queries` : une liste filtrée garde ceux de la capture.
	 */
	protected function findQuery(array $queries, \Closure $match, int $from = 0): ?int {

		foreach($queries as $rank => $query) {
			if($rank >= $from and $match($query)) {
				return $rank;
			}
		}

		return NULL;

	}

	/**
	 * Si la requête verrouille une ligne de la table de `$m`, ou de n'importe quelle table sans `$m`.
	 */
	protected function isLock(string $query, ?ModuleModel $m = NULL): bool {

		if(preg_match('/ FOR UPDATE( SKIP LOCKED)?$/', $query) !== 1) {
			return FALSE;
		}

		return (
			$m === NULL or
			str_contains($query, ' FROM `'.$m->getDatabase().'`.`'.$m->getTable().'` AS `m1`')
		);

	}

	/**
	 * Lance un programme, lui passe `$input` sur son entrée et attend sa fin, `$timeout` secondes au plus. Le programme part
	 * sans shell, avec `$environment` pour tout environnement, et `$command` s'écrit en tableau littéral chez l'appelant, où
	 * se lit ce qui est lancé. Rend ce que rend `TestProgram::finish()`.
	 *
	 * `\util\ProcessLib::run()` ne convient pas à un test : elle perd la sortie d'erreur, n'accepte pas d'entrée et plafonne la
	 * mémoire que le programme écrit.
	 *
	 * @return array{code: ?int, output: string, errors: string, expired: bool}
	 */
	protected function runProgram(array $command, array $environment, string $input = '', int $timeout = self::PROGRAM_TIMEOUT, ?string $directory = NULL): array {
		return $this->startProgram($command, $environment, $input, $directory)->finish($timeout);
	}

	/**
	 * Lance un programme comme `runProgram()`, sans attendre sa fin : le test en lit une ligne, continue pendant qu'il tourne,
	 * puis appelle `TestProgram::finish()`. Sans `$input`, son entrée reste ouverte jusque-là, et un programme qui la lit
	 * attend cet appel.
	 *
	 * Le lanceur arrête avant `tearDown()` ce que la méthode n'a pas fini, une exception comprise. Une méthode verte qui
	 * l'oublie échoue (`stopPrograms()`).
	 *
	 * ⚠️ Un programme arrêté pendant une requête laisse sa transaction ouverte, avec ses verrous, jusqu'à la fin de cette
	 * requête : MySQL ne voit pas avant qu'il est parti.
	 *
	 * ⚠️ Un test tué laisse le programme aller à sa fin, que plus aucun délai n'arrête. Le programme a hérité de la connexion
	 * du test à MySQL, qui garde jusque-là sa transaction et ses verrous.
	 */
	protected function startProgram(array $command, array $environment, string $input = '', ?string $directory = NULL): TestProgram {

		if($input === '') {
			$entry = ['pipe', 'r'];
		} else {
			// Un fichier et non un tube : un programme qui écrit avant d'avoir tout lu attendrait un lecteur pendant que le
			// test attend qu'il lise
			$entry = tmpfile();
			fwrite($entry, $input);
			rewind($entry);
		}

		$output = tmpfile();
		$errors = tmpfile();

		$process = proc_open([...$command], [0 => $entry, 1 => $output, 2 => $errors], $pipes, $directory, $environment);

		$program = new TestProgram($command[0], is_resource($process) ? $process : NULL, $pipes[0] ?? NULL, $output, $errors);

		// Ceux que le test a finis sont oubliés, et leurs fichiers avec eux : une méthode peut en lancer des centaines
		$this->programs = [...$this->getUnendedPrograms(), $program];

		return $program;

	}

	/**
	 * Joue `$code` par `lime.php -r` dans un second processus, qui a sa propre connexion et ne voit rien de la transaction du
	 * test.
	 */
	protected function startLime(string $code): TestProgram {
		return $this->startProgram([PHP_BINARY, LIME_DIRECTORY.'/framework/lime.php', '-e', LIME_ENV, '-r', $code], getenv());
	}

	/**
	 * Arrête les programmes que la méthode n'a ni finis ni arrêtés, et rend leur nom, celui d'un programme déjà parti de
	 * lui-même compris : le verdict ne dépend pas de sa durée.
	 *
	 * @return string[]
	 */
	public function stopPrograms(): array {

		$programs = $this->getUnendedPrograms();
		$this->programs = [];

		foreach($programs as $program) {
			$program->stop();
		}

		return array_map(fn(TestProgram $program): string => $program->getName(), $programs);

	}

	/** @return TestProgram[] */
	private function getUnendedPrograms(): array {
		return array_values(array_filter($this->programs, fn(TestProgram $program): bool => $program->isEnded() === FALSE));
	}

	/**
	 * La requête que la connexion `$connection` ne finit pas parce qu'elle attend un verrou de ligne, NULL quand elle n'en
	 * attend aucun en `$timeout` secondes. MySQL le dit lui-même, au compte qui lit `performance_schema` : la durée d'une
	 * requête ne distinguerait pas celle qui attend de celle qui est lente. `findLock()` y cherche la ligne attendue.
	 *
	 * Un autre test du poste peut retenir la connexion avant, sur une ligne qu'ils partagent. Avec `$isExpected`, cette
	 * attente passe. À l'échéance se rend la dernière requête arrêtée, que l'appelant juge et nomme dans son message.
	 *
	 * ⚠️ Un verrou de `GET_LOCK()` ou de table ne s'y voit pas.
	 */
	protected function waitBlockedQuery(ModuleModel $m, int $connection, int $timeout = self::BLOCKED_TIMEOUT, ?Closure $isExpected = NULL): ?string {

		$deadline = hrtime(TRUE) + $timeout * 1000000000;
		$blocked = NULL;

		do {

			$wait = $this->getLockWait($m, $connection);

			if($wait !== NULL) {

				// PROCESSLIST donne le texte entier, que `performance_schema` coupe à 1 024 caractères
				$query = $m->pdo()->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = '.$connection)->fetchColumn();

				// Le même verrou attendu avant et après la lecture du texte : il est celui de la requête qui attend, et non de
				// celle qui la précède ou la suit
				if(is_string($query) and $wait === $this->getLockWait($m, $connection)) {

					$blocked = $query;

					if($isExpected === NULL or $isExpected($query)) {
						return $query;
					}

				}

			}

			usleep(50000);

		} while(hrtime(TRUE) < $deadline);

		return $blocked;

	}

	/**
	 * Le verrou de ligne que la connexion attend, NULL quand elle n'en attend pas.
	 *
	 * ⚠️ La connexion se retrouve par la transaction qui attend, et cette transaction par ses verrous de table :
	 * `REQUESTING_THREAD_ID` devient celui d'une autre session dès que celle-ci déplace la ligne attendue dans la table.
	 */
	private function getLockWait(ModuleModel $m, int $connection): ?string {

		$wait = $m->pdo()->query('
			SELECT REQUESTING_ENGINE_LOCK_ID
			FROM performance_schema.data_lock_waits
			JOIN performance_schema.data_locks ON ENGINE_TRANSACTION_ID = REQUESTING_ENGINE_TRANSACTION_ID AND LOCK_TYPE = "TABLE"
			JOIN performance_schema.threads ON threads.THREAD_ID = data_locks.THREAD_ID
			WHERE PROCESSLIST_ID = '.$connection.'
			LIMIT 1
		')->fetchColumn();

		return ($wait === FALSE) ? NULL : $wait;

	}

	/**
	 * Joue `$script` sous node, lu sur son entrée, et rend ce qu'il écrit sur sa sortie, en JSON, ou
	 * NULL après un échec qui dit pourquoi, sortie d'erreur comprise.
	 *
	 * Le processus part avec le seul PATH : ce qu'il calcule ne dépend pas de l'environnement de qui
	 * lance la passe.
	 */
	protected function evalNode(string $script): ?array {

		['code' => $code, 'output' => $output, 'errors' => $errors, 'expired' => $expired] = $this->runProgram(['node', '-'], ['PATH' => getenv('PATH')], $script, static::NODE_TIMEOUT);

		if($this->assertTrue($code !== NULL, 'node ne se lance pas ici, l\'installer sur la machine qui lance les tests') === FALSE) {
			return NULL;
		}

		if($this->assertTrue($expired === FALSE, 'node rend la main en '.static::NODE_TIMEOUT.' s : '.$output.$errors) === FALSE) {
			return NULL;
		}

		$result = json_decode($output, TRUE);

		if($this->assertTrue(is_array($result), 'node rend son résultat : '.$output.$errors) === FALSE) {
			return NULL;
		}

		return $result;

	}

	/**
	 * La vue `$name` du fichier de vues de `$request`, telle qu'une requête du produit la trouve.
	 *
	 * ⚠️ Le registre des vues (`View::$views`) est global au processus et lève sur un nom pris deux
	 * fois. Une requête du produit ne charge qu'un fichier de vues, et un nom court n'y est unique que
	 * dans son fichier (`updateProduct` est déclaré par `amap/view/contract.v.php` comme par
	 * `amap/view/subscription.v.php`) ; une passe de tests en charge beaucoup dans le même processus.
	 * Chaque fichier se charge donc une fois, sur un registre vide, et ses vues se gardent à part :
	 * le registre global reste tel quel.
	 *
	 * ⚠️ `require` et non `require_once`, pour que les vues d'un fichier déjà chargé par un autre chemin
	 * soient déclarées dans le registre vide. Un fichier de vues qui déclare aussi une fonction ou une
	 * classe au premier niveau ne se rejoue pas (« Cannot redeclare », erreur fatale) : celui-là ne
	 * doit être chargé que par ce helper dans tout le processus.
	 *
	 * ⚠️ Après ce helper, PHP tient le fichier pour chargé, et le `require_once` du produit ne le relit
	 * plus : un test qui rend ensuite une page de ce fichier par `ViewAction::run()` lève « View …
	 * does not exist in … », selon l'ordre des classes de la passe. Une page se rend donc avec la vue
	 * lue ici, posée sur l'action avant `run()` (modèle : `AmapFixtureTest::renderRoute()`,
	 * `commercialisation/amap/test/AmapFixture.t.php`). Remettre ces vues au registre global ne répare
	 * rien, pour la raison dite plus haut (« Duplicate view »).
	 */
	protected function getView(string $request, string $name): \View {

		$file = realpath(\Package::getFileFromUri($request, 'view'));

		if(array_key_exists($file, self::$viewsByFile) === FALSE) {

			$registry = new \ReflectionProperty(\View::class, 'views');
			$registryInitial = $registry->getValue();

			$registry->setValue(NULL, []);

			try {
				require $file;
				self::$viewsByFile[$file] = $registry->getValue();
			} finally {
				$registry->setValue(NULL, $registryInitial);
			}

		}

		if(array_key_exists($name, self::$viewsByFile[$file]) === FALSE) {
			throw new \Exception('View '.$name.' does not exist in '.$file);
		}

		return self::$viewsByFile[$file][$name];

	}

	/**
	 * Les compteurs et les échecs, que le lanceur rend par restoreAttempt() quand il écarte un essai pour rejouer la méthode.
	 *
	 * @return array{0: int, 1: int, 2: array}
	 */
	public function getAttempt(): array {
		return [$this->ok, $this->ko, $this->trace];
	}

	public function restoreAttempt(array $attempt): void {
		[$this->ok, $this->ko, $this->trace] = $attempt;
	}

	/**
	 * Le lanceur ne rejoue une méthode que si son tearDown() défait tout ce qu'elle a écrit, ce que seule la classe sait.
	 */
	public function canReplay(): bool {
		return FALSE;
	}

	/**
	 * Rend à tearDown() une connexion que l'interblocage ne bloque plus, que le lanceur rejoue la méthode ou non.
	 *
	 * @return bool Si la classe l'a fait, faute de quoi rejouer un tearDown() interbloqué ne servirait à rien
	 */
	public function recoverFromDeadlock(): bool {
		return FALSE;
	}

	/**
	 * Lève quand MySQL a défait la transaction où la méthode se joue, son décor compris : ce qu'elle jugerait
	 * ensuite ne dirait rien du code. Le lanceur l'appelle à la fin de la méthode, et assert() avant de compter un échec.
	 */
	public function checkTestTransaction(): void {

	}

	/**
	 * Test starts...
	 */
	public function init() {

	}

	/**
	 * Everytime a method starts...
	 */
	public function setUp() {

	}

	/**
	 * Everytime a method ends...
	 */
	public function tearDown() {

	}

	/**
	 * Test ends...
	 */
	public function finalize() {

	}

	/**
	 * Test if a value equals TRUE
	 *
	 * @param mixed $value
	 * @param string $message Message describing this test case
	 * @return bool
	 */
	protected function assertTrue($value, ?string $message = NULL): bool {
		return $this->assert($value === TRUE, TRUE, TRUE, $value, $message);
	}

	/**
	 * Test if a value equals FALSE
	 *
	 * @param mixed $value
	 * @param string $message Message describing this test case
	 * @return bool
	 */
	protected function assertFalse($value, ?string $message = NULL): bool {
		return $this->assert($value === FALSE, FALSE, TRUE, $value, $message);
	}

	/**
	 * This test always passes.
	 * It can be useful if you want to test that no exception has been thrown
	 *
	 * @return bool Always TRUE
	 */
	protected function assertPass(): bool {
		return $this->assert(TRUE, TRUE, TRUE, TRUE, NULL);
	}

	/**
	 * Is the setting this case relies on there? If not, the case fails naming it instead of passing.
	 *
	 * @param bool $present Whether the setting is there
	 * @param string $expected What the case expects to find
	 * @return bool $present
	 */
	protected function assertDecorPresent(bool $present, string $expected): bool {
		return $this->assert($present, TRUE, TRUE, $present, 'décor attendu : '.$expected);
	}

	/**
	 * This test always fails
	 *
	 * @param string $message Message describing this test case
	 * @return bool Always FALSE
	 */
	protected function assertFail(?string $message = NULL): bool {
		return $this->assert(FALSE, TRUE, TRUE, FALSE, $message);
	}

	/**
	 * Test if a value equals a specific other value
	 *
	 * @param mixed $expected
	 * @param mixed $value
	 * @param string $message Message describing this test case
	 * @return bool
	 */
	protected function assertEquals($expected, $value, ?string $message = NULL): bool {
		return $this->assert($value === $expected, $expected, TRUE, $value, $message);
	}

	/**
	 * Test if a value differs a specific other value
	 *
	 * @param mixed $unexpected
	 * @param mixed $value
	 * @param string $message Message describing this test case
	 * @return bool
	 */
	protected function assertDiffer($unexpected, $value, ?string $message = NULL): bool {
		return $this->assert($value !== $unexpected, $unexpected, FALSE, $value, $message);
	}

	/**
	 * Test an exception
	 *
	 * @param Exception $e An exception
	 * @param string $message The expected exception message (FALSE to ignore this argument)
	 * @param int $code The expected exception message (FALSE to ignore this argument)
	 * @return TRUE if the test passed, FALSE otherwise
	 */
	protected function assertException($e, $message = '', $code = FALSE): bool {

		if($e instanceof Exception) {

			if($message !== '') {
				$flag = ($e->getMessage() === $message);
				$this->assert($flag, TRUE, TRUE, FALSE, "Exception message did not match");
				return $flag;
			}

			if($code !== FALSE) {
				$flag = ($e->getCode() === $code);
				$this->assert($flag, TRUE, TRUE, FALSE, "Exception message did not match");
				return $flag;
			}

		} else {
			$this->assertFail("Expected an exception, '".gettype($e)."' found");
		}

		return FALSE;

	}

	/**
	 * Test a method for an expected PHP error message.
	 *
	 * @param \Closure $callback A function callback
	 * @param array $args An array of arguments to give (FALSE if there is no arguments)
	 * @param string $message The expected error message (FALSE to ignore this argument)
	 * @param int $code The expected PHP error code (FALSE to ignore this argument)
	 */
	protected function assertError(\Closure $callback, $args = FALSE, $message = FALSE, $code = FALSE): bool {

		set_error_handler($this->handleError(...));

		try {

			if($args === FALSE) {
				$callback();
			} else {
				$callback(...$args);
			}

			$errorException = $this->errorException;

		} catch(\Exception $e) {
			$errorException = $e;
		}

		restore_error_handler();
		$this->errorException = NULL;

		if($errorException instanceof Exception) {

			if($message !== FALSE) {
				return $this->assertEquals($errorException->getMessage(), $message, "Error message did not match");
			}

			if($code !== FALSE) {
				return $this->assertEquals($e->getCode(), $code, "Error type did not match");
			}

		} else {
			return $this->assertFail("Expected an error, none occurred");
		}

	}

	/**
	 * Test if an array has the same keys and values than an other one
	 *
	 * @param mixed $expected
	 * @param mixed $value
	 * @return bool
	 */
	protected function assertArraySimilar($expected, $compareTo): bool {

		if(!is_array($compareTo)) {
			return $this->assertFail("Invalid compare type : ".gettype($compareTo));
		}
		return $this->recursiveAssertArraySimilar($expected, $compareTo);
	}

	private function recursiveAssertArraySimilar($expected, $compareTo, $parentsKeys = []): bool {

		$valid = TRUE;

		foreach($expected as $key => $value) {
			$includePath = array_merge($parentsKeys, [$key]);
			if(!array_key_exists($key, $compareTo)) {
				$valid = ($this->assertFail("Could not find key ".implode(' => ', $includePath)) and $valid);
			} else if(is_array($compareTo[$key]) and is_array($value)) {
				$valid = ($this->recursiveAssertArraySimilar($value, $compareTo[$key], $includePath) and $valid);
			} else {
				$valid = ($this->assertEquals($value, $compareTo[$key], "Values for key ".implode(' => ', $includePath)." does not match") and $valid);
			}
		}

		foreach($compareTo as $key => $value) {
			if(!array_key_exists($key, $expected)) {
				$valid = ($this->assertFail("Unexpected key ".implode(' => ', array_merge($parentsKeys, [$key]))) and $valid);
			}
		}

		return $valid;

	}

	/**
	 * Test a value
	 *
	 * @param bool $valid
	 * @param mixed $compareTo Expected or Unexpected value
	 * @param bool $equality If the test was "===" or "!=="
	 * @param mixed $value Obtained value
	 * @param string $message Test message
	 */
	protected function assert(bool $valid, $compareTo, bool $equality, $value, ?string $message): bool {

		if($valid) {
			$this->ok++;
		} else {

			// Sorti ici, l'interblocage que le code éprouvé a avalé fait rejouer la méthode, au lieu d'un faux échec
			$this->checkTestTransaction();

			$this->ko++;

			$origin = $message;

			// Le rouge d'une sentinelle peut tenir à un fichier que cet arbre seul porte : il le dit,
			// pour que la déclaration ne se corrige pas sur un verdict local.
			if($message !== NULL and fnmatch(\dev\TestJobLib::PATTERN, static::class)) {
				$message .= \dev\SentinelLib::explainGitState($message, substr(new \ReflectionClass($this)->getFileName(), strlen(\dev\SentinelLib::getRoot()) + 1));
			}

			$backtrace = array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 1, -8);

			$this->trace[$this->ko] = [
				$valid,
				$compareTo,
				$equality,
				$value,
				$message,
				$backtrace,
				$this->method,
				$this->getTestLine($backtrace),
				$origin,
			];

		}

		return $valid;

	}

	/**
	 * Chaque échec, pour que le rejeu sur l'amont les compare un à un (`dev\TestUpstreamLib::getKeys()`) :
	 * la méthode, le message tel que le test l'a écrit, sans l'état git qu'une sentinelle y ajoute, et
	 * les entrées reçues que le test n'attendait pas, quand il compare deux tableaux de valeurs simples,
	 * la forme des sentinelles.
	 *
	 * @return array<array{method: string, message: ?string, entries: string[]}>
	 */
	public function getFailures(): array {

		$failures = [];

		foreach($this->trace as $trace) {

			[$valid, $compareTo, $equality, $value, $message, , $method] = $trace;

			$entries = [];

			if($valid !== NULL and $equality === TRUE and is_array($value) and array_filter($value, fn($entry) => is_scalar($entry) === FALSE) === []) {

				$expected = is_array($compareTo) ? array_map(strval(...), array_filter($compareTo, is_scalar(...))) : [];

				// Un tableau associatif se lit par paires : sans sa clé, `['a.php' => 3]` et `['b.php' => 3]` se confondraient.
				// Des clés toutes entières sont une liste, même filtrée sans array_values() : son index ne dit rien.
				$list = array_filter(array_keys($value), is_int(...)) === array_keys($value);

				foreach($value as $index => $entry) {
					if($list ? in_array((string)$entry, $expected, TRUE) === FALSE : (is_array($compareTo) === FALSE or array_key_exists($index, $compareTo) === FALSE or (string)$compareTo[$index] !== (string)$entry)) {
						$entries[] = $list ? (string)$entry : $index.' => '.$entry;
					}
				}

			}

			$failures[] = [
				'method' => $method,
				'message' => array_key_exists(8, $trace) ? $trace[8] : $message, // Une trace écrite hors d'assert() n'a pas de message d'origine.
				'entries' => $entries,
			];

		}

		return $failures;

	}

	/**
	 * Show tests results
	 *
	 */
	public function show(): string {

		$className = get_class($this);

		$text = "";
		$text .= "+-------- ".bold($className)." -------+\n";
		$text .= "| Passed: ".bold($this->ok, "32")."".str_repeat(' ', strlen($className) - strlen($this->ok) + 8)."|\n";
		$text .= "| Failed: ".bold($this->ko, "31")."".str_repeat(' ', strlen($className) - strlen($this->ko) + 8)."|\n";
		$text .= "+--------".str_repeat('-', strlen($className) + 2)."-------+\n";

		foreach($this->trace as $test => $trace) {

			list($valid, $compareTo, $equality, $value, $message, $backtrace) = $trace;

			$in = $backtrace[0];

			$text .= "\n";
			$text .= "Test #".$test.": ".$in['function']."()\n";

			if($valid !== NULL) {
				if($equality === TRUE) {
					$text .= " * Expected: ".bold(var_export($compareTo, TRUE))."\n";
					$text .= " * Received: ".bold(var_export($value, TRUE))."\n";
				} else {
					$text .= " * Unexpected: ".bold(var_export($compareTo, TRUE))."\n";
				}
			}

			if($message !== NULL) {
				$text .= " * Message: ".bold($message)."\n";
			}

			if($backtrace !== []) {

				$text .= " * Stack trace:\n";
				$text .= \dev\TraceLib::getCli($backtrace, TRUE);

			}

		}

		return $text;
	}

	/**
	 * Show the failed tests only, without colours
	 *
	 */
	public function showSummary(): string {

		$text = get_class($this).', '.$this->ko.' '.($this->ko === 1 ? 'failure' : 'failures')."\n";

		foreach($this->trace as [$valid, $compareTo, $equality, $value, $message, , $method, $line]) {

			$text .= ' '.($method === '' ? 'outside a test method' : $method.'()').' in '.$line."\n";

			if($valid !== NULL) {
				if($equality === TRUE) {
					$text .= "  * Expected: ".var_export($compareTo, TRUE)."\n";
					$text .= "  * Received: ".var_export($value, TRUE)."\n";
				} else {
					$text .= "  * Unexpected: ".var_export($compareTo, TRUE)."\n";
				}
			}

			if($message !== NULL) {
				$text .= "  * Message: ".$message."\n";
			}

		}

		return $text;

	}

	/**
	 * The first line of a backtrace that lies in a test file, as path:line
	 */
	private function getTestLine(array $backtrace): string {

		foreach($backtrace as $entry) {

			if(str_ends_with($entry['file'] ?? '', '.t.php')) {
				return substr($entry['file'], strlen(LIME_DIRECTORY) + 1).':'.$entry['line'];
			}

		}

		return '?';

	}

	/**
	 * Convert PHP errors into an Exception.
	 *
	 * @param int $code
	 * @param string $message
	 * @param string $file
	 * @param string $line
	 * @throws Exception If the error is of type E_ERROR or E_ERROR, the exception is thrown.
	 */
	public function handleError(int $code, string $message, string $file, string $line) {

		switch($code) {
			case E_ERROR :
			case E_USER_ERROR :
				throw new \Exception($message);
			default :
				$this->errorException = new \Exception($message);
		}

	}

}
?>

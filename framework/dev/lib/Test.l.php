<?php
namespace dev;

/**
 * Run tests
 */
class TestLib {

	const FILE = 'file';
	const METHOD = 'method';

	/**
	 * Les rejeux d'une méthode que des interblocages arrêtent, par les secondes attendues avant chacun. Le premier est
	 * immédiat et suffit souvent ; les suivants laissent finir le test d'en face, qui garde ses lignes jusqu'à la fin
	 * de sa méthode.
	 */
	const DEADLOCK_WAITS = [0, 1, 3];

	/**
	 * Les secondes, essais et attentes compris, au-delà desquelles une méthode ne se rejoue pas une deuxième fois :
	 * `.claude/push/main.py` arrête un fichier de test à dix minutes, sans passer par ses `finally`.
	 */
	const DEADLOCK_REPLAY_MAX = 120;

	/** Le journal des interblocages d'un test qui en provoque, à la place de celui du poste. */
	public static ?string $deadlockLog = NULL;

	public static int $files = 0;
	public static int $classes = 0;
	public static int $missingFixtures = 0;
	public static int $notApplicable = 0;
	public static int $assertions = 0;
	public static int $warnings = 0;

	public static int $warningsInFailedTests = 0;

	public static array $warningsBySource = [];
	public static array $warningsInFailedTestsBySource = [];
	public static array $warningsWithoutSource = [];
	public static array $missingFixtureClasses = [];
	public static array $notApplicableClasses = [];

	public static bool $summary = FALSE;

	/**
	 * Les fichiers de test que la passe joue, depuis la racine du dépôt, quand `diff=` la borne
	 * (TestDiffLib), ou NULL pour tous ceux que `file=` retient.
	 */
	public static ?array $paths = NULL;

	/**
	 * Les méthodes que `method=` retient, par leur nom ou par un motif, ou NULL pour toutes.
	 */
	public static ?array $methods = NULL;

	/**
	 * Les fichiers de test qui ont échoué, depuis la racine du dépôt, pour que la passe dise de chacun
	 * s'il rougit aussi sur l'amont (TestUpstreamLib).
	 */
	public static array $failedFiles = [];

	/**
	 * Les échecs de chaque fichier rouge, une clé par échec (`TestUpstreamLib::getKeys()`), pour que le
	 * rejeu sur l'amont dise si le fichier porte un échec que l'amont n'a pas.
	 *
	 * @var array<string, string[]>
	 */
	public static array $failureKeys = [];

	/**
	 * Nombre total d'échecs et d'exceptions de la campagne, pour que le lanceur sorte en code non nul.
	 */
	public static int $failures = 0;

	/**
	 * Le test en cours, que la passe nomme si PHP l'arrête sur une erreur fatale.
	 */
	public static ?string $running = NULL;

	/** Une passe jouée dans un test, dont la passe suivie reste celle de ce test */
	private static bool $nested = FALSE;

	private static bool $countingErrors = FALSE;

	/**
	 * Les avertissements que la méthode en cours déclare (`\Test::expectWarning()`), par le début de leur texte, et si
	 * chacun s'est levé.
	 *
	 * @var array<string, bool>
	 */
	private static array $expectedWarnings = [];

	private static array $resets = [
		self::FILE => [],
		self::METHOD => [],
	];

	private static array $fileChecks = [];

	public static function addReset(\Closure $reset, string $scope = self::FILE): void {

		if(array_key_exists($scope, self::$resets) === FALSE) {
			throw new \Exception('Unknown reset scope \''.$scope.'\'');
		}

		self::$resets[$scope][] = $reset;

	}

	/**
	 * Rend à chaque fichier la requête qu'il trouve joué seul : un test qui joue une page ou une route de l'API pose la
	 * méthode, l'adresse et les entrées de la sienne, que le fichier suivant lirait à la place des siennes.
	 */
	public static function addRequestReset(): void {

		$method = \Route::getRequestMethod();
		$input = [$_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER];

		self::addReset(function() use($method, $input) {

			new \ReflectionProperty(\Route::class, 'requestMethod')->setValue(NULL, $method);

			[$_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER] = $input;

		});

	}

	/**
	 * Les contrôles d'un état qu'aucune transaction ne défait, des fichiers déplacés sur le disque par exemple,
	 * joués autour de chaque fichier de test des packages qu'ils nomment. `$start` relève l'état avant `init()` et
	 * rend la closure qui le compare une fois la classe finie : elle reçoit le nom de la classe, et rend ce que le
	 * fichier a changé ou NULL. Un message fait échouer la classe.
	 *
	 * @param string[] $packages
	 */
	public static function addFileCheck(array $packages, \Closure $start): void {
		self::$fileChecks[] = [$packages, $start];
	}

	public static function addWarning(string $message, ?string $source = NULL): void {

		if($source === NULL) {

			echo "\033[33mWarning: ".$message."\033[00m".PHP_EOL;

			self::$warningsWithoutSource[$message] = (self::$warningsWithoutSource[$message] ?? 0) + 1;

		} else {

			echo "\033[33mWarning: ".$message." (".$source.")\033[00m".PHP_EOL;

			$key = $source.' '.$message;
			self::$warningsBySource[$key] = (self::$warningsBySource[$key] ?? 0) + 1;

		}

		self::$warnings++;

	}

	public static function reset(string $scope): void {

		\util\CurlLib::setClosed(TRUE);

		foreach(self::$resets[$scope] as $reset) {
			$reset();
		}

	}

	/**
	 * Joue une méthode, et la rejoue quand un interblocage l'arrête : la base est partagée par toutes les passes du
	 * poste, et deux tests qui prennent les mêmes lignes dans un ordre opposé se défont l'un l'autre. Chaque rejeu
	 * s'annonce en avertissement, et l'interblocage qui suit le dernier est un échec.
	 *
	 * @param int $replays Les rejeux déjà faits
	 * @param ?float $start Le début du premier essai
	 */
	private static function play(\Test $instance, string $methodName, int $replays = 0, ?float $start = NULL): ?NotApplicableException {

		$start ??= microtime(TRUE);

		$notApplicable = NULL;
		$deadlock = NULL;
		$stopped = NULL;
		$finished = FALSE;
		$programs = [];

		// Une méthode jouée par une autre ne prend pas ses déclarations, et les lui rend
		$expectedWarningsBefore = self::$expectedWarnings;
		self::$expectedWarnings = [];

		$attempt = $instance->getAttempt();
		$koBefore = $instance->getKo();
		$warningsBefore = self::$warnings;
		$warningsBySourceBefore = self::$warningsBySource;
		$warningsWithoutSourceBefore = self::$warningsWithoutSource;

		$instance->setTestMethod($methodName);

		try {

			self::reset(self::METHOD);

			try {
				$instance->setUp();
				$instance->$methodName();
			} finally {
				// Avant tearDown(), qui efface souvent des lignes que le programme tient sous verrou
				$programs = $instance->stopPrograms();
			}

			// Le code éprouvé peut avoir avalé l'interblocage, et la méthode finir sur une base vidée sans le voir
			$instance->checkTestTransaction();

			$finished = TRUE;

			// Une méthode qui a déjà échoué s'est peut-être arrêtée avant de les finir
			if($programs !== [] and $instance->getKo() === $koBefore) {
				$instance->reportLeak($methodName, 'La méthode ne finit pas ce qu\'elle a lancé ('.implode(', ', $programs).') : elle en attend la fin par finish(), ou l\'arrête par stop().');
			}

		} catch(\Throwable $e) {

			$stopped = self::getRunningClass($instance, 'setUp', $e);

			// Le code éprouvé peut avoir avalé l'interblocage et rendu une erreur : ce que la méthode lève sur cette réponse
			// vient de lui.
			if(self::isDeadlock($e) === FALSE) {
				$e = self::getSwallowedDeadlock($instance) ?? $e;
			}

			if($e instanceof NotApplicableException) {
				$notApplicable = $e;
			} else {

				if(self::isDeadlock($e)) {

					self::logDeadlock($instance::class.'::'.$methodName.'()', $replays, $e);

					if(
						isset(self::DEADLOCK_WAITS[$replays]) and
						($replays === 0 or microtime(TRUE) - $start < self::DEADLOCK_REPLAY_MAX) and
						// Une méthode qui avait déjà échoué garde son échec, qu'un rejeu effacerait
						$instance->getKo() === $koBefore and
						$instance->canReplay()
					) {
						$deadlock = $e;
					}

					$instance->recoverFromDeadlock();

				}

				// \Throwable et non \Exception : une Error (TypeError, appel sur NULL…) est aussi
				// un échec du test, pas un arrêt de la campagne. Elle est comptée comme tel.
				$instance->reportException($methodName, $e);

			}

		} finally {

			// tearDown TOUJOURS, sinon la transaction du test n'est pas annulée et les
			// données fuient dans la base partagée.
			if(self::tearDown($instance, $methodName, $stopped) === FALSE) {
				$deadlock = NULL;
			}

			\Clock::reset();
			\Upload::reset();
			self::releaseRequest($instance, $methodName);

			// Arrêtée avant sa fin, la méthode n'a pas eu l'occasion de tout lever
			if($finished) {
				self::checkExpectedWarnings($instance, $methodName);
			}

			self::$expectedWarnings = $expectedWarningsBefore;
			$instance->setTestMethod('');

		}

		if($deadlock !== NULL) {

			// La tentative défaite ne compte plus : ses avertissements tombent avec son échec, sans quoi le rejeu
			// se lirait sous ceux de la transaction que l'interblocage a laissée.
			$instance->restoreAttempt($attempt);
			self::$warnings = $warningsBefore;
			self::$warningsBySource = $warningsBySourceBefore;
			self::$warningsWithoutSource = $warningsWithoutSourceBefore;

			self::addWarning($instance::class.'::'.$methodName.'() replayed after a deadlock at '.self::getDeadlockPlace($deadlock));

			sleep(self::DEADLOCK_WAITS[$replays]);

			return self::play($instance, $methodName, $replays + 1, $start);

		}

		if($instance->getKo() > $koBefore) {
			self::addWarningsInFailedTest($warningsBefore, $warningsBySourceBefore);
		}

		return $notApplicable;

	}

	/**
	 * Ce que tearDown() lève est un échec de plus de la méthode : sorti d'ici, il remplacerait celui qu'elle vient de
	 * rendre et arrêterait la classe. Interbloqué, il s'est arrêté avant d'annuler la transaction, et la méthode suivante
	 * la trouverait ouverte : il se rejoue donc, une seule fois.
	 *
	 * Arrêté par autre chose avant d'avoir rendu la main à ses classes mères, il laisse la transaction du test ouverte :
	 * leur tearDown() est alors joué à sa place, pour qu'elles remettent ce qu'elles ont changé et la ferment.
	 *
	 * @param ?string $stopped La classe dont setUp() a été arrêté. Celles qui en héritent attendaient encore la fin de
	 *                         parent::setUp() : une propriété qu'elles posent après lui n'est pas un échec.
	 * @return bool S'il n'a ajouté aucun échec
	 */
	private static function tearDown(\Test $instance, string $methodName, ?string $stopped): bool {

		$ko = $instance->getKo();
		$tearDown = new \ReflectionMethod($instance, 'tearDown');
		$replay = TRUE;

		while($tearDown !== NULL) {

			try {

				$tearDown->invoke($instance);
				$tearDown = NULL;

			} catch(\Throwable $e) {

				$class = self::getRunningClass($instance, 'tearDown', $e);

				// Une exception gardée puis relancée porte la trace d'une classe déjà passée
				if($class === NULL or is_a($tearDown->class, $class, TRUE) === FALSE) {
					$class = $tearDown->class;
				}

				if($stopped === NULL or is_subclass_of($class, $stopped) === FALSE or self::isUnsetProperty($e) === FALSE) {
					$instance->reportException($methodName, $e);
				}

				$recovered = ((self::isDeadlock($e) or self::getSwallowedDeadlock($instance) !== NULL) and $instance->recoverFromDeadlock());

				if($recovered and $replay) {
					$replay = FALSE;
				} else if(array_any(\ModuleModel::getTransactionStates(), fn(array $state): bool => $state['test'])) {
					$tearDown = new \ReflectionMethod(get_parent_class($class), 'tearDown');
				} else {
					$tearDown = NULL;
				}

			}

		}

		return ($instance->getKo() === $ko);

	}

	/**
	 * La classe dont la méthode tournait quand l'exception est partie. Quand plusieurs s'appellent par `parent::`, c'est la
	 * plus haute : les autres attendaient qu'elle rende la main. NULL si l'exception vient d'ailleurs.
	 */
	private static function getRunningClass(\Test $instance, string $methodName, \Throwable $e): ?string {

		foreach($e->getTrace() as $call) {

			if($call['function'] === $methodName and isset($call['class']) and is_a($instance, $call['class'])) {
				return $call['class'];
			}

		}

		return NULL;

	}

	/** PHP ne donne à cette erreur ni classe ni code à elle. */
	private static function isUnsetProperty(\Throwable $e): bool {
		return ($e instanceof \Error and str_ends_with($e->getMessage(), ' must not be accessed before initialization'));
	}

	/** L'interblocage que le code éprouvé a rattrapé sans le dire, et que la transaction du test porte encore. */
	public static function getSwallowedDeadlock(\Test $instance): ?\Throwable {

		try {
			$instance->checkTestTransaction();
		} catch(\Throwable $e) {
			return self::isDeadlock($e) ? $e : NULL;
		}

		return NULL;

	}

	/**
	 * `DeadLockException` peut arriver enveloppée, dont par `TransactionAbortedException` quand le code éprouvé a
	 * rattrapé l'interblocage et continué.
	 */
	private static function isDeadlock(\Throwable $e): bool {

		for(; $e !== NULL; $e = $e->getPrevious()) {

			if($e instanceof \DeadLockException) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Le fichier et la ligne d'où part la requête interbloquée, hors du cadriciel et des modules engendrés, ou
	 * `framework` quand il n'y en a pas.
	 */
	private static function getDeadlockPlace(\Throwable $e): string {

		while($e instanceof \DeadLockException === FALSE and $e->getPrevious() !== NULL) {
			$e = $e->getPrevious();
		}

		foreach($e->getTrace() as $call) {

			$file = str_replace(LIME_DIRECTORY.'/', '', $call['file'] ?? '');

			if($file !== '' and str_starts_with($file, 'framework/') === FALSE and str_ends_with($file, '.m.php') === FALSE) {
				return $file.':'.$call['line'];
			}

		}

		return 'framework';

	}

	/**
	 * Un rejeu réussi ferait oublier l'interblocage, qui peut venir du produit. Le journal est au même endroit pour tous
	 * les terminaux du poste, dont le répertoire temporaire change, et propre au compte, `/var/tmp` ne laissant pas un
	 * compte écrire dans le fichier d'un autre. Un interblocage de tearDown() n'y entre pas.
	 */
	private static function logDeadlock(string $method, int $replays, \Throwable $e): void {

		file_put_contents(
			self::$deadlockLog ?? '/var/tmp/lime-test-deadlock-'.posix_geteuid().'.log',
			// L'heure du poste : la méthode a pu figer l'autre
			date('Y-m-d H:i:s', \Clock::machine()).' '.getmypid().' '.LIME_DIRECTORY.' '.$method.' try '.($replays + 1).' at '.self::getDeadlockPlace($e).PHP_EOL,
			FILE_APPEND | LOCK_EX
		);

	}

	/**
	 * Une méthode qui laisse le processus hors de la ligne de commande, ou une session PHP ouverte, fait lever
	 * session_start() et les gardes réservées aux tests dans les classes suivantes, loin d'elle. Elle échoue donc
	 * ici, sous son nom, et le processus est remis en ligne de commande sans session pour que la suite se mesure
	 * à part.
	 */
	private static function releaseRequest(\Test $instance, string $methodName): void {

		$leaks = [];

		if(\Route::getRequestedWith() !== 'cli') {
			$leaks[] = 'la requête reste en '.var_export(\Route::getRequestedWith(), TRUE);
			\Route::resetRequestedWith();
		}

		if(session_status() === PHP_SESSION_ACTIVE) {
			$leaks[] = 'une session PHP reste ouverte';
		}

		if($leaks === []) {
			return;
		}

		\session\SessionLib::reset();

		$instance->reportLeak($methodName, 'La méthode laisse le processus sale ('.implode(', ', $leaks).'), alors qu\'elle doit rendre la main en ligne de commande et sans session, même quand elle échoue.');

	}

	public static function addExpectedWarning(string $message): void {
		self::$expectedWarnings[$message] ??= FALSE;
	}

	/** Si la méthode en cours a déclaré cet avertissement, qui compte alors comme levé. */
	private static function takeExpectedWarning(string $message): bool {

		$expected = FALSE;

		foreach(self::$expectedWarnings as $start => $raised) {

			if(str_starts_with($message, $start)) {
				self::$expectedWarnings[$start] = TRUE;
				$expected = TRUE;
			}

		}

		return $expected;

	}

	/** Une déclaration qui survivrait au code qu'elle vise tairait un jour le même avertissement, levé pour une autre raison. */
	private static function checkExpectedWarnings(\Test $instance, string $methodName): void {

		$missing = array_keys(self::$expectedWarnings, FALSE, TRUE);

		if($missing !== []) {
			$instance->reportLeak($methodName, 'Avertissement déclaré par expectWarning() et jamais levé : '.implode(' · ', $missing));
		}

	}

	/**
	 * Run tests
	 *
	 * @param \ReflectionPackage $package
	 * @param string $selectedFile Selected file, a shell pattern (* for all files, *Sentinel* for
	 *                             sentinels), or a comma separated list of either
	 */
	public static function run(\ReflectionPackage $package, string $selectedFile) {

		$patterns = explode(',', $selectedFile);

		// Un run() lancé depuis un test (TestRunnerTest) trouve le gestionnaire déjà posé : en poser
		// un second compterait chaque notice deux fois.
		$countingErrors = (self::$countingErrors === FALSE);

		if($countingErrors) {

			self::$countingErrors = TRUE;

			// Le gestionnaire global imprime une notice sans la compter : on la compte, puis on lui
			// rend la main pour garder sa pile d'appels. assertError() empile le sien par-dessus.
			$previous = set_error_handler(function(int $code, string $message, string $file, int $line) use(&$previous) {

				if(error_reporting() & $code) {

					if(self::takeExpectedWarning($message)) {
						return TRUE;
					}

					self::addWarning($message, substr($file, strlen(LIME_DIRECTORY) + 1).':'.$line);
				}

				if($previous === NULL) {
					return FALSE;
				}

				return $previous($code, $message, $file, $line);

			});

		}

		$running = self::$running;
		$nestedBefore = self::$nested;

		self::$nested = ($running !== NULL);

		// Le code joué signe et vérifie dans ce même processus : une clé tirée par nom leur suffit, et
		// un run() lancé depuis un test garde celles du lancement qui l'entoure.
		$keys = [];
		$fallbackBefore = \Lime::setRemoteKeyFallback(function(string $name) use(&$keys): string {
			return $keys[$name] ??= bin2hex(random_bytes(32));
		});

		if($fallbackBefore !== NULL) {
			\Lime::setRemoteKeyFallback($fallbackBefore);
		}

		try {
			self::browse($package, $patterns);
		} finally {

			\Lime::setRemoteKeyFallback($fallbackBefore);
			self::$running = $running;
			self::$nested = $nestedBefore;

			if($countingErrors) {
				restore_error_handler();
				self::$countingErrors = FALSE;
			}

		}

	}

	/**
	 * Les fichiers que run() jouerait dans ce package, dans son ordre, sans ceux qui ne portent
	 * qu'une classe abstraite : run() les compte sans rien y jouer, et un processus lancé pour l'un
	 * d'eux ne rendrait aucune classe.
	 *
	 * Un fichier dont la classe n'a pas le nom attendu reste dans la liste, pour que run() le dise en
	 * CRITICAL ERROR comme dans une passe série.
	 *
	 * @return string[] Les noms des fichiers, sans `.t.php`
	 */
	public static function getFiles(\ReflectionPackage $package, string $selectedFile): array {

		$patterns = explode(',', $selectedFile);
		$files = [];

		$package->browse('test/', '.t.php', function($file) use($package, $patterns, &$files) {

			$basename = substr($file->getBasename(), 0, -6);

			if(self::isSelected($basename, $patterns) === FALSE or self::isBounded($file->getPathname()) === FALSE) {
				return;
			}

			require_once $file->getPathname();

			$class = $package->getPackageName().'\\'.$basename.'Test';

			if(class_exists($class, FALSE) and new \ReflectionClass($class)->isAbstract()) {
				return;
			}

			$files[] = $basename;

		});

		return $files;

	}

	private static function isSelected(string $basename, array $patterns): bool {

		foreach($patterns as $pattern) {

			if(fnmatch($pattern, $basename)) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * @return string[] Les méthodes de test que la passe joue dans cette classe, dans l'ordre où elle les déclare
	 */
	private static function getMethods(\ReflectionClass $reflection): array {

		$methods = [];

		foreach($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {

			$name = $method->getName();

			if(str_starts_with($name, 'test') and (self::$methods === NULL or self::isSelected($name, self::$methods))) {
				$methods[] = $name;
			}

		}

		return $methods;

	}

	/**
	 * Un nom qu'aucune classe retenue ne porte ne bornerait rien : la passe le refuse avant de jouer les autres.
	 *
	 * @param \ReflectionPackage[] $packages
	 * @return string[]
	 */
	public static function getUnknownMethods(array $packages, string $selectedFile, array $patterns): array {

		$names = [];

		foreach($packages as $package) {

			foreach(self::getFiles($package, $selectedFile) as $file) {

				$class = $package->getPackageName().'\\'.$file.'Test';

				if(class_exists($class, FALSE)) {
					$names = array_merge($names, self::getMethods(new \ReflectionClass($class)));
				}

			}

		}

		return array_values(array_filter($patterns, fn(string $pattern) => array_any($names, fn(string $name) => fnmatch($pattern, $name)) === FALSE));

	}

	private static function isBounded(string $path): bool {
		return self::$paths === NULL or in_array(substr($path, strlen(LIME_DIRECTORY) + 1), self::$paths, TRUE);
	}

	private static function browse(\ReflectionPackage $package, array $patterns): void {

		$package->browse('test/', '.t.php', function($file) use($package, $patterns) {

			$basename = substr($file->getBasename(), 0, -6);

			if(self::isSelected($basename, $patterns) === FALSE or self::isBounded($file->getPathname()) === FALSE) {
				return;
			}

			self::$files++;

			$class = $package->getPackageName().'\\'.$basename.'Test';
			$path = substr($file->getPathname(), strlen(LIME_DIRECTORY) + 1);
			$running = $path.', '.$class;
			$report = '';

			self::$running = $running;

			require_once $file->getPathname();

			ob_start();

			try {

				$reflection = new \ReflectionClass($class);

				if($reflection->isAbstract()) {
					return;
				}

				$methods = self::getMethods($reflection);

				if($methods === [] and self::$methods !== NULL) {
					return;
				}

				$instance = $reflection->newInstance();

				self::reset(self::FILE);

				$checks = [];

				foreach(self::$fileChecks as [$packages, $start]) {
					if(in_array($package->getPackageName(), $packages, TRUE)) {
						$checks[] = $start();
					}
				}

				self::start($running.'::init()', $instance);

				try {
					$instance->init();
				} catch(NotApplicableException $e) {
					$report = self::addNotApplicable($reflection->getName(), $e);
					return;
				} catch(\Throwable $e) {
					echo "\033[31mMissing fixture: ".$reflection->getName().", ".$e->getMessage()."\033[00m".PHP_EOL;
					self::$missingFixtures++;
					self::$missingFixtureClasses[] = $reflection->getName();
					self::$failedFiles[] = $path;
					self::addFailureKeys($path, [TestUpstreamLib::getKey($reflection->getName(), 'init', 'Missing fixture')]);
					$report = 'Missing fixture: '.$reflection->getName().', '.$e->getMessage().PHP_EOL.PHP_EOL;
					return;
				}

				self::$classes++;

				$notApplicable = NULL;

				foreach($methods as $methodName) {

					self::start($running.'::'.$methodName.'()', $instance);

					$notApplicable = self::play($instance, $methodName);

					// La ressource qui manque à une méthode manque aussi aux suivantes.
					if($notApplicable !== NULL) {
						break;
					}

				}

				self::$running = $running;

				$instance->finalize();

				foreach($checks as $check) {

					$message = $check($reflection->getName());

					if($message !== NULL) {
						$instance->reportFileLeak($message);
					}

				}

				echo $instance->show();

				if($instance->getKo() > 0) {
					$report = $instance->showSummary().PHP_EOL;
				}

				// Commencée, la classe reste comptée avec ses assertions passées, et se nomme à part
				// pour ce qu'elle n'a pas joué.
				if($notApplicable !== NULL) {
					$report .= self::addNotApplicable($reflection->getName(), $notApplicable);
				}

				self::$assertions += $instance->getOk() + $instance->getKo();
				self::$failures += $instance->getKo();

				if($instance->getKo() > 0) {
					self::$failedFiles[] = $path;
					self::addFailureKeys($path, TestUpstreamLib::getKeys($reflection->getName(), $instance->getFailures()));
				}

			} catch(\Throwable $e) {

				echo "\033[31mCRITICAL ERROR: ".$class.", ".$e->getMessage()."\033[00m".PHP_EOL;

				$report = 'CRITICAL ERROR: '.$class.', '.$e->getMessage().PHP_EOL.PHP_EOL;
				self::$failures++;
				self::$failedFiles[] = $path;
				self::addFailureKeys($path, [TestUpstreamLib::getKey($class, '', 'CRITICAL ERROR')]);

			} finally {

				self::$running = NULL;

				$output = ob_get_clean();

				echo self::$summary ? $report : $output;

			}

		});

	}

	/**
	 * PHP sort en 255 d'une erreur fatale sans que la ligne Total soit écrite : la passe dit donc
	 * qu'elle n'a pas de verdict, sur quel test elle s'est arrêtée, et l'état du fichier en cause
	 * quand l'arbre le porte modifié ou non suivi.
	 */
	public static function watchFatalError(): void {

		// Route consigne l'erreur avant que la passe la dise, et charge pour cela des classes que la
		// ligne de commande compile sans opcache : la réserve couvre les deux.
		\Route::reserveMemory(2 * 1024 * 1024);

		register_shutdown_function(function() {

			$error = error_get_last();
			$text = self::getFatalErrorText($error);

			if($text !== NULL) {

				// L'arrêt est écrit avant que git soit lu : un git qui ne répondrait pas ne doit pas le taire.
				fwrite(STDOUT, $text);

				$path = substr($error['file'], strlen(LIME_DIRECTORY) + 1);

				// Sans `-uall`, un fichier d'un répertoire non suivi se rend sous le nom du répertoire, et la
				// ligne ne nommerait plus le fichier.
				fwrite(STDOUT, self::getChangedFileText($path, SentinelLib::getGitPaths('status', '--porcelain', '--untracked-files=all', '--', $path)));

			}

		});

	}

	private static function start(string $running, \Test $instance): void {

		self::$running = $running;

		if(self::$nested === FALSE) {
			TestLockLib::follow(self::getProgress($running, $instance));
		}

	}

	/**
	 * Ce qu'on lira de la passe si elle est tuée maintenant. Les échecs de la classe en cours y figurent, parce qu'ils ne
	 * s'écrivent qu'à sa fin.
	 *
	 * @param string $place Ce qui est en cours, un test ou les fichiers d'une passe répartie
	 */
	public static function getProgress(string $place, ?\Test $instance = NULL): string {

		$ok = $instance?->getOk() ?? 0;
		$ko = $instance?->getKo() ?? 0;

		$text = 'in '.$place.'.'.PHP_EOL.'Played until then: '.implode(', ', [
			self::getCountText(self::$classes, 'class', 'classes'),
			self::getCountText(self::$assertions + $ok + $ko, 'assertion', 'assertions'),
			self::getCountText(self::$failures + $ko, 'failure', 'failures'),
		]).'.';

		if(self::$failedFiles !== []) {
			$text .= PHP_EOL.'Failed files: '.implode(', ', self::$failedFiles).'.';
		}

		foreach($instance?->getFailures() ?? [] as ['method' => $method, 'message' => $message]) {
			$text .= PHP_EOL.'Failed: '.$method.'()'.($message === NULL ? '' : ', '.$message);
		}

		return $text;

	}

	/**
	 * PHP tient les en-têtes pour envoyés dès la première sortie, même en ligne de commande, et
	 * Action::setStatusCode() les pose ensuite dans ApiTest::callApi(). Ce qu'un tampon retient se perd
	 * quand la passe meurt d'une mémoire épuisée ou qu'on la tue : il écrit donc chaque sortie dès
	 * qu'elle arrive, sans rien rendre à PHP.
	 *
	 * @param resource $stream
	 */
	public static function startOutput($stream = STDOUT): void {

		ob_start(function(string $output) use($stream): string {
			fwrite($stream, $output);
			return '';
		}, 1);

	}

	public static function getFatalErrorText(?array $error): ?string {

		if($error === NULL or ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) === 0) {
			return NULL;
		}

		$stop = 'FATAL ERROR: the run stopped without a verdict, '.(self::$running === NULL ? 'outside any test' : 'in '.self::$running).'.';

		if(self::$summary === FALSE) {
			$stop = "\033[31m".$stop."\033[00m";
		}

		$cause = $error['message'].' in '.substr($error['file'], strlen(LIME_DIRECTORY) + 1).':'.$error['line'];

		if(str_starts_with($error['message'], 'Allowed memory size')) {
			$cause .= ' (memory_limit '.ini_get('memory_limit').')';
		}

		return $stop.PHP_EOL.$cause.PHP_EOL;

	}

	/**
	 * Une erreur fatale levée par un fichier que l'arbre porte modifié ou non suivi vient souvent d'une
	 * session voisine qui l'écrit encore, un `.e.php` posé avant son `canRead()`. La passe nomme le
	 * fichier, son état et l'heure de sa dernière écriture, et dit quand relancer, sans conclure que le
	 * fichier est hors du lot de qui l'a lancée : elle ne connaît pas ce lot.
	 *
	 * @param string[]|null $status Les lignes de `git status --porcelain` sur ce seul fichier, NULL quand git n'a pas répondu.
	 */
	public static function getChangedFileText(string $path, ?array $status): string {

		if($status === NULL or $status === []) {
			return '';
		}

		$code = substr($status[0], 0, 2);

		return $path.' is '.($code === '??' ? 'untracked' : 'changed').' in the working tree (git status "'.$code.'"), last written on '.date('Y-m-d H:i:s', filemtime(LIME_DIRECTORY.'/'.$path)).'. If another session is still writing it, run the tests again.'.PHP_EOL;

	}

	private static function addNotApplicable(string $class, NotApplicableException $e): string {

		echo "\033[33mNot applicable: ".$class.", ".$e->getMessage()."\033[00m".PHP_EOL;

		self::$notApplicable++;
		self::$notApplicableClasses[] = $class.' ('.$e->getMessage().')';

		return 'Not applicable: '.$class.', '.$e->getMessage().PHP_EOL.PHP_EOL;

	}

	public static function finish(float $start): int {

		$total = 'Total: '.implode(', ', array_filter([
			self::getCountText(self::$classes, 'class', 'classes'),
			self::getCountText(self::$missingFixtures, 'missing fixture', 'missing fixtures'),
			// Absent quand tout s'applique, pour que la ligne Total d'une passe ordinaire ne change pas.
			self::$notApplicable > 0 ? self::$notApplicable.' not applicable' : NULL,
			self::getCountText(self::$assertions, 'assertion', 'assertions'),
			self::getCountText(self::$warnings, 'warning', 'warnings').self::getFailedTestsText(self::$warningsInFailedTests),
			self::getCountText(self::$failures, 'failure', 'failures'),
			round(microtime(TRUE) - $start).' s',
		])).PHP_EOL;

		arsort(self::$warningsBySource);

		$warnings = [];

		foreach(self::$warningsBySource as $source => $count) {
			$warnings[] = $count." × ".$source.self::getFailedTestsText(self::$warningsInFailedTestsBySource[$source] ?? 0);
		}

		if(self::$summary) {

			arsort(self::$warningsWithoutSource);

			foreach(self::$warningsWithoutSource as $message => $count) {
				$warnings[] = $count.' × '.$message;
			}

			if($warnings !== []) {
				echo implode(PHP_EOL, $warnings).PHP_EOL.PHP_EOL;
			}

			echo $total;

			if(self::$notApplicableClasses !== []) {
				echo 'Not run, not applicable here: '.implode(', ', self::$notApplicableClasses).PHP_EOL;
			}

		} else {

			echo PHP_EOL.$total;

			if(self::$missingFixtureClasses !== []) {
				echo "\033[31mNot run, missing fixture: ".implode(', ', self::$missingFixtureClasses)."\033[00m".PHP_EOL;
			}

			if(self::$notApplicableClasses !== []) {
				echo "\033[33mNot run, not applicable here: ".implode(', ', self::$notApplicableClasses)."\033[00m".PHP_EOL;
			}

			foreach($warnings as $warning) {
				echo "\033[33m".$warning."\033[00m".PHP_EOL;
			}

		}

		if(self::$failures > 0 or self::$missingFixtures > 0) {
			return 1;
		}

		if(self::$classes === 0) {
			return 2;
		}

		return 0;

	}

	/**
	 * Ce que finish() lit pour écrire la ligne Total et le code de sortie, pour qu'un processus le
	 * remette à celui qui l'a lancé (TestJobLib).
	 */
	public static function getCounters(): array {

		return [
			'files' => self::$files,
			'classes' => self::$classes,
			'missingFixtures' => self::$missingFixtures,
			'notApplicable' => self::$notApplicable,
			'assertions' => self::$assertions,
			'warnings' => self::$warnings,
			'warningsInFailedTests' => self::$warningsInFailedTests,
			'failures' => self::$failures,
			'warningsBySource' => self::$warningsBySource,
			'warningsInFailedTestsBySource' => self::$warningsInFailedTestsBySource,
			'warningsWithoutSource' => self::$warningsWithoutSource,
			'missingFixtureClasses' => self::$missingFixtureClasses,
			'notApplicableClasses' => self::$notApplicableClasses,
			'failedFiles' => self::$failedFiles,
			'failureKeys' => self::$failureKeys,
		];

	}

	/**
	 * Remet les compteurs que getCounters() a rendus, pour qu'un test qui joue une passe dans la passe
	 * rende ensuite ceux de la passe qui le joue.
	 */
	public static function setCounters(array $counters): void {

		self::$files = $counters['files'];
		self::$classes = $counters['classes'];
		self::$missingFixtures = $counters['missingFixtures'];
		self::$notApplicable = $counters['notApplicable'];
		self::$assertions = $counters['assertions'];
		self::$warnings = $counters['warnings'];
		self::$warningsInFailedTests = $counters['warningsInFailedTests'];
		self::$failures = $counters['failures'];
		self::$warningsBySource = $counters['warningsBySource'];
		self::$warningsInFailedTestsBySource = $counters['warningsInFailedTestsBySource'];
		self::$warningsWithoutSource = $counters['warningsWithoutSource'];
		self::$missingFixtureClasses = $counters['missingFixtureClasses'];
		self::$notApplicableClasses = $counters['notApplicableClasses'];
		self::$failedFiles = $counters['failedFiles'];
		self::$failureKeys = $counters['failureKeys'];

	}

	/**
	 * Ajoute les compteurs d'un autre processus à ceux de la passe, comme si ses fichiers avaient été
	 * joués ici : les avertissements d'une même source s'additionnent en une seule ligne.
	 */
	public static function addCounters(array $counters): void {

		self::$files += $counters['files'];
		self::$classes += $counters['classes'];
		self::$missingFixtures += $counters['missingFixtures'];
		self::$notApplicable += $counters['notApplicable'];
		self::$assertions += $counters['assertions'];
		self::$warnings += $counters['warnings'];
		self::$warningsInFailedTests += $counters['warningsInFailedTests'];
		self::$failures += $counters['failures'];

		foreach($counters['warningsBySource'] as $source => $count) {
			self::$warningsBySource[$source] = (self::$warningsBySource[$source] ?? 0) + $count;
		}

		foreach($counters['warningsInFailedTestsBySource'] as $source => $count) {
			self::$warningsInFailedTestsBySource[$source] = (self::$warningsInFailedTestsBySource[$source] ?? 0) + $count;
		}

		foreach($counters['warningsWithoutSource'] as $message => $count) {
			self::$warningsWithoutSource[$message] = (self::$warningsWithoutSource[$message] ?? 0) + $count;
		}

		self::$missingFixtureClasses = array_merge(self::$missingFixtureClasses, $counters['missingFixtureClasses']);
		self::$notApplicableClasses = array_merge(self::$notApplicableClasses, $counters['notApplicableClasses']);
		self::$failedFiles = array_merge(self::$failedFiles, $counters['failedFiles']);

		foreach($counters['failureKeys'] as $path => $keys) {
			self::addFailureKeys($path, $keys);
		}

	}

	/**
	 * @param string[] $keys
	 */
	private static function addFailureKeys(string $path, array $keys): void {
		// Un fichier ne se joue que dans un processus : ses clés se reprennent telles quelles, doublons compris.
		self::$failureKeys[$path] = $keys;
	}

	private static function addWarningsInFailedTest(int $warningsBefore, array $warningsBySourceBefore): void {

		self::$warningsInFailedTests += self::$warnings - $warningsBefore;

		foreach(self::$warningsBySource as $source => $count) {

			$raised = $count - ($warningsBySourceBefore[$source] ?? 0);

			if($raised > 0) {
				self::$warningsInFailedTestsBySource[$source] = (self::$warningsInFailedTestsBySource[$source] ?? 0) + $raised;
			}

		}

	}

	private static function getFailedTestsText(int $count): string {
		return $count > 0 ? ' ('.$count.' in failed tests)' : '';
	}

	private static function getCountText(int $count, string $singular, string $plural): string {
		return $count.' '.($count === 1 ? $singular : $plural);
	}

}

/**
 * Levée par `SentinelTest::notApplicable()` : la ressource qu'un test lit hors du code manque ici.
 */
class NotApplicableException extends \Exception {
}
?>

<?php
namespace dev;

/**
 * Lancement : dev/test package=dev file=TransactionCheck
 */
class TransactionCheckTest extends \Test {

	/** L'état d'un serveur sans transaction, puis sous celle de setUp() seule */
	const STATE_CLOSED = ['stack' => 0, 'base' => 0, 'test' => FALSE, 'connection' => FALSE];
	const STATE_OPENED = ['stack' => 1, 'base' => 1, 'test' => TRUE, 'connection' => TRUE];

	private int $warnings = 0;
	private string $logPath = '';
	private array $get = [];

	public function setUp(): void {

		$this->get = $_GET;
		unset($_GET['strict']);

		$this->warnings = TestLib::$warnings;
		$this->logPath = tempnam(sys_get_temp_dir(), 'lime-test-transaction-check-');

	}

	public function tearDown(): void {

		TestLib::$warnings = $this->warnings;
		$_GET = $this->get;

		\user\User::model()->closeTestTransaction();

		unlink($this->logPath);

	}

	public function testOpenedServer(): void {

		$closed = self::STATE_CLOSED;
		$opened = self::STATE_OPENED;

		$this->assertEquals('a:3306', TransactionTest::getOpenedServer(['a:3306' => $closed], ['a:3306' => $opened]));
		$this->assertEquals('b:3306', TransactionTest::getOpenedServer(['a:3306' => $closed], ['a:3306' => $closed, 'b:3306' => $opened]), 'un serveur connecté par l\'ouverture');
		$this->assertEquals('b:3306', TransactionTest::getOpenedServer(['a:3306' => $opened, 'b:3306' => $closed], ['a:3306' => $opened, 'b:3306' => $opened]));
		$this->assertEquals('', TransactionTest::getOpenedServer(['a:3306' => $opened], ['a:3306' => $opened]));

	}

	public function testRefusals(): void {

		$closed = self::STATE_CLOSED;
		$opened = self::STATE_OPENED;

		$this->assertEquals([], TransactionTest::getRefusals(['a:3306' => $opened, 'b:3306' => $closed], 'a:3306'));

		$this->assertEquals(
			[['a:3306', TransactionTest::CLOSED]],
			TransactionTest::getRefusals(['a:3306' => $closed], 'a:3306')
		);
		$this->assertEquals(
			[['a:3306', TransactionTest::NESTED]],
			TransactionTest::getRefusals(['a:3306' => ['stack' => 2] + $opened], 'a:3306')
		);
		$this->assertEquals(
			[['a:3306', TransactionTest::IMPLICIT_COMMIT]],
			TransactionTest::getRefusals(['a:3306' => ['connection' => FALSE] + $opened], 'a:3306')
		);
		$this->assertEquals(
			[],
			TransactionTest::getRefusals(['a:3306' => ['stack' => 0, 'base' => 0] + $opened], 'a:3306'),
			'l\'annulation du code éprouvé laisse la transaction du test ouverte'
		);
		$this->assertEquals(
			[['a:3306', TransactionTest::NESTED]],
			TransactionTest::getRefusals(['a:3306' => ['base' => 0] + $opened], 'a:3306'),
			'une transaction ouverte après cette annulation est celle du code'
		);
		$this->assertEquals(
			[['a:3306', TransactionTest::IMPLICIT_COMMIT]],
			TransactionTest::getRefusals(['a:3306' => ['stack' => 0, 'base' => 0, 'connection' => FALSE] + $opened], 'a:3306'),
			'une instruction DDL jouée après l\'annulation'
		);
		$this->assertEquals(
			[['b:3306', TransactionTest::FOREIGN]],
			TransactionTest::getRefusals(['a:3306' => $opened, 'b:3306' => $opened], 'a:3306')
		);
		$this->assertEquals(
			[['b:3306', TransactionTest::FOREIGN]],
			TransactionTest::getRefusals(['a:3306' => $opened, 'b:3306' => ['connection' => TRUE] + $closed], 'a:3306'),
			'une transaction ouverte sur la connexion sans passer par le modèle'
		);
		$this->assertEquals(
			[['b:3306', TransactionTest::FOREIGN]],
			TransactionTest::getRefusals(['a:3306' => $opened, 'b:3306' => ['stack' => 1] + $closed], 'a:3306'),
			'une pile montée sur une connexion qui ne porte plus de transaction'
		);
		$this->assertEquals(
			[['a:3306', TransactionTest::CLOSED], ['b:3306', TransactionTest::FOREIGN]],
			TransactionTest::getRefusals(['a:3306' => $closed, 'b:3306' => $opened], 'a:3306')
		);

	}

	/**
	 * ModuleModel::dbClean() vide les connexions et laisse la pile. Les connexions sont retirées
	 * puis rendues par réflexion, dbClean() déconnectant tout le processus.
	 */
	public function testStatesWithoutConnection(): void {

		\user\User::model()->pdo();

		$property = new \ReflectionProperty(\ModuleModel::class, 'db');
		$connections = $property->getValue();

		$property->setValue(NULL, []);

		try {
			$states = \ModuleModel::getTransactionStates();
		} finally {
			$property->setValue(NULL, $connections);
		}

		$this->assertEquals([], $states);
		$this->assertEquals(self::STATE_CLOSED, $this->getState(), 'les connexions sont rendues');

	}

	public function testUntouchedTransaction(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();

		$this->assertEquals(self::STATE_OPENED, $this->getState(), 'prémisse : setUp() ouvre la transaction');

		$output = $this->finish($probe);

		$this->assertEquals('', $output);
		$this->assertEquals($this->warnings, TestLib::$warnings);
		$this->assertEquals('', file_get_contents($this->logPath));
		$this->assertEquals(0, $probe->getKo());
		$this->assertEquals(self::STATE_CLOSED, $this->getState(), 'tearDown() annule la transaction');

	}

	/**
	 * Une autre passe garde les lignes du décor commun le temps d'une méthode : le test les attend, même après une
	 * classe qui a réglé un délai court sur la connexion.
	 */
	public function testWaitsForTheRowsOfAnotherPass(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		\user\User::model()->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');

		$probe->setUp();

		$this->assertEquals(300, (int)\user\User::model()->pdo()->selectUnique('SELECT @@SESSION.innodb_lock_wait_timeout'));

		$this->finish($probe);

	}

	public function testClosedTransaction(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();
		\user\User::model()->closeTestTransaction();

		$this->assertWarning(
			'dev\TransactionCheckProbe::testProbe() on '.$this->getServer().', the transaction opened by setUp() is closed, nothing written after that point is rolled back',
			$this->finish($probe)
		);
		$this->assertEquals(0, $probe->getKo(), 'un signalement n\'est pas un échec');

	}

	public function testNestedTransaction(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();
		\user\User::model()->beginTransaction();

		$this->assertWarning(
			'dev\TransactionCheckProbe::testProbe() on '.$this->getServer().', a transaction opened by the test is still open',
			$this->finish($probe)
		);
		$this->assertEquals(self::STATE_CLOSED, $this->getState());

	}

	/** L'annulation ramène la pile à 0 : la transaction oubliée après elle est seule, sans être celle du test. */
	public function testTransactionReopenedAfterARollBack(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();
		\user\User::model()->beginTransaction();
		\user\User::model()->rollBack();
		\user\User::model()->beginTransaction();

		$this->assertWarning(
			'dev\TransactionCheckProbe::testProbe() on '.$this->getServer().', a transaction opened by the test is still open',
			$this->finish($probe)
		);
		$this->assertEquals(self::STATE_CLOSED, $this->getState());

	}

	public function testTransactionClosedAfterARollBack(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();
		\user\User::model()->beginTransaction();
		\user\User::model()->rollBack();

		$this->assertEquals('', $this->finish($probe), 'annulée et rien de plus');

		$probe->setUp();
		\user\User::model()->beginTransaction();
		\user\User::model()->rollBack();
		\user\User::model()->beginTransaction();
		\user\User::model()->commit();

		$this->assertEquals('', $this->finish($probe), 'rouverte puis validée');
		$this->assertEquals(self::STATE_CLOSED, $this->getState());

	}

	/**
	 * La connexion est fermée sans passer par le modèle, ce qui laisse la pile à 1 comme le fait une
	 * instruction DDL, sans en jouer une.
	 */
	public function testImplicitCommit(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();
		\user\User::model()->pdo()->rollBack();

		$this->assertEquals(array_replace(self::STATE_OPENED, ['connection' => FALSE]), $this->getState(), 'prémisse : la pile et la connexion divergent');

		$this->assertWarning(
			'dev\TransactionCheckProbe::testProbe() on '.$this->getServer().', the connection holds no transaction, an implicit commit has written what came before it',
			$this->finish($probe)
		);

		$this->assertEquals(self::STATE_CLOSED, $this->getState(), 'la pile est remise à zéro');

		$probe->setUp();

		$this->assertEquals(self::STATE_OPENED, $this->getState(), 'la méthode suivante ouvre sa transaction');
		$this->assertEquals('', $this->finish($probe));

	}

	public function testImplicitCommitStrict(): void {

		$probe = $this->getProbe(TransactionCheckStrictProbe::class);

		$probe->setUp();
		\user\User::model()->pdo()->rollBack();

		$probe->tearDown();

		$this->assertEquals(1, $probe->getKo(), 'le refus nommé est compté, tearDown() ne lève pas');
		$this->assertEquals(self::STATE_CLOSED, $this->getState());

	}

	/** Le commit implicite se dit même sous une transaction laissée ouverte, et tearDown() ne lève pas. */
	public function testImplicitCommitUnderANestedTransaction(): void {

		$probe = $this->getProbe(TransactionCheckNestingProbe::class);

		$probe->setUp();
		\user\User::model()->pdo()->rollBack();

		$this->assertWarning(
			'dev\TransactionCheckNestingProbe::testProbe() on '.$this->getServer().', the connection holds no transaction, an implicit commit has written what came before it',
			$this->finish($probe)
		);
		$this->assertEquals(self::STATE_CLOSED, $this->getState());

	}

	/** Le code éprouvé dépose dans sa transaction, l'annule, puis dépose encore : les deux fichiers partent avec la méthode. */
	public function testAFileWrittenAroundARollBackLeaves(): void {

		$basePath = \storage\StorageSetting::$basePath;
		$directory = sys_get_temp_dir().'/otf-test-transaction-check-'.bin2hex(random_bytes(8));

		mkdir($directory, 0700);

		\storage\StorageSetting::$basePath = $directory;

		try {

			$probe = $this->getProbe(TransactionCheckNestingProbe::class);

			$probe->setUp();
			\storage\DriverLib::sendBinary('contenu', 'avant');
			\user\User::model()->rollBack();
			\storage\DriverLib::sendBinary('contenu', 'apres');

			$this->assertEquals(['apres', 'avant'], array_map(basename(...), glob($directory.'/*')), 'témoin : les deux sont écrits');

			$this->assertEquals('', $this->finish($probe), 'prémisse : l\'annulation laisse la transaction du test ouverte');
			$this->assertEquals([], glob($directory.'/*'));

		} finally {
			\storage\StorageSetting::$basePath = $basePath;
			remove_tree($directory);
		}

	}

	public function testStrict(): void {

		$probe = $this->getProbe(TransactionCheckStrictProbe::class);

		$probe->setUp();
		\user\User::model()->closeTestTransaction();

		$output = $this->finish($probe);

		$this->assertEquals('', $output);
		$this->assertEquals($this->warnings, TestLib::$warnings);
		$this->assertEquals('', file_get_contents($this->logPath));
		$this->assertEquals(1, $probe->getKo());

	}

	public function testStrictArgument(): void {

		foreach(['1' => 1, '0' => 0] as $argument => $ko) {

			$_GET['strict'] = (string)$argument;

			$probe = $this->getProbe(TransactionCheckProbe::class);

			$probe->setUp();
			\user\User::model()->closeTestTransaction();

			$this->finish($probe);

			$this->assertEquals($ko, $probe->getKo(), 'strict='.$argument);

		}

	}

	public function testLogKeepsEveryWarning(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		foreach([1, 2] as $lines) {

			$probe->setUp();
			\user\User::model()->closeTestTransaction();

			$this->finish($probe);

			$this->assertEquals($lines, substr_count(file_get_contents($this->logPath), PHP_EOL));

		}

	}

	public function testClosedByTest(): void {

		$probe = $this->getProbe(TransactionCheckClosingProbe::class);

		$probe->setUp();
		\user\User::model()->closeTestTransaction();

		$this->assertEquals('', $this->finish($probe));
		$this->assertEquals($this->warnings, TestLib::$warnings);

		$probe->setUp();
		\user\User::model()->beginTransaction();

		$this->assertWarning(
			'dev\TransactionCheckClosingProbe::testProbe() on '.$this->getServer().', a transaction opened by the test is still open',
			$this->finish($probe)
		);

	}

	public function testTearDownWithoutSetUp(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		\user\User::model()->beginTransaction();

		$this->assertEquals('', $this->finish($probe), 'une transaction que setUp() n\'a pas ouverte n\'est pas jugée');
		$this->assertEquals($this->warnings, TestLib::$warnings);

	}

	public function testTearDownTwice(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();

		$this->assertEquals('', $this->finish($probe));
		$this->assertEquals('', $this->finish($probe), 'le serveur retenu par setUp() est oublié après le contrôle');
		$this->assertEquals($this->warnings, TestLib::$warnings);

	}

	public function testOutsideGestureThatForgetsItsTransaction(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();

		ob_start();

		try {
			$probe->playOutside(fn() => \user\User::model()->beginTransaction());
		} finally {
			ob_end_clean();
		}

		$this->assertEquals(1, $probe->getKo(), 'la transaction oubliée se dit');
		$this->assertEquals(self::STATE_OPENED, $this->getState(), 'celle du test est rouverte seule');
		$this->assertEquals('', $this->finish($probe));

	}

	public function testOutsideGestureThatRaises(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();

		$message = '';

		try {
			$probe->playOutside(function() {
				\user\User::model()->beginTransaction();
				throw new \Exception('refus du geste');
			});
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertEquals('refus du geste', $message, 'l\'exception du geste sort telle quelle');
		$this->assertEquals(self::STATE_OPENED, $this->getState());
		$this->assertEquals('', $this->finish($probe));

	}

	public function testOutsideGestureIsPlayedOutside(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();

		$this->assertEquals(self::STATE_CLOSED, $probe->playOutside(fn() => $this->getState()), 'le geste se joue hors de la transaction du test');
		$this->assertEquals(self::STATE_OPENED, $this->getState());
		$this->assertEquals('', $this->finish($probe));

	}

	public function testNestedTransactionBeforeAnOutsideGesture(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();
		\user\User::model()->beginTransaction();

		ob_start();

		try {
			$probe->playOutside(fn() => NULL);
		} finally {
			$output = ob_get_clean();
		}

		$this->assertWarning(
			'dev\TransactionCheckProbe::testProbe() on '.$this->getServer().', a transaction opened by the test is still open',
			$output
		);

		$this->assertEquals('', $this->finish($probe));

	}

	/** Un commit implicite avant le geste a laissé des lignes en base, que `tearDown()` ne voit plus sous la transaction rouverte. */
	public function testImplicitCommitBeforeAnOutsideGesture(): void {

		$probe = $this->getProbe(TransactionCheckProbe::class);

		$probe->setUp();
		\user\User::model()->pdo()->rollBack();

		ob_start();

		try {
			$probe->playOutside(fn() => NULL);
		} finally {
			$output = ob_get_clean();
		}

		$this->assertWarning(
			'dev\TransactionCheckProbe::testProbe() on '.$this->getServer().', the connection holds no transaction, an implicit commit has written what came before it',
			$output
		);

		$this->assertEquals(self::STATE_OPENED, $this->getState());
		$this->assertEquals('', $this->finish($probe), 'le commit implicite se dit une seule fois');

	}

	/** Une classe qui ferme elle-même sa transaction peut le faire avant un geste. */
	public function testClosedByTestBeforeAnOutsideGesture(): void {

		$probe = $this->getProbe(TransactionCheckClosingProbe::class);

		$probe->setUp();
		\user\User::model()->closeTestTransaction();

		ob_start();

		try {
			$probe->playOutside(fn() => NULL);
		} finally {
			$output = ob_get_clean();
		}

		$this->assertEquals('', $output);
		$this->assertEquals($this->warnings, TestLib::$warnings);
		$this->assertEquals('', $this->finish($probe));

	}

	private function getProbe(string $class): TransactionCheckProbe {

		$probe = new $class();
		$probe->logPath = $this->logPath;
		$probe->setTestMethod('testProbe');

		// Connecte le serveur avant le premier relevé.
		\user\User::model()->pdo();

		return $probe;

	}

	private function getServer(): string {
		return array_key_first(\ModuleModel::getTransactionStates());
	}

	private function getState(): array {
		return \ModuleModel::getTransactionStates()[$this->getServer()];
	}

	private function finish(TransactionCheckProbe $probe): string {

		ob_start();

		try {
			$probe->tearDown();
		} finally {
			$output = ob_get_clean();
		}

		return $output;

	}

	private function assertWarning(string $message, string $output): void {

		$this->assertEquals("\033[33mWarning: ".$message."\033[00m".PHP_EOL, $output);
		$this->assertEquals($this->warnings + 1, TestLib::$warnings);

		$log = file_get_contents($this->logPath);

		$this->assertTrue(str_ends_with($log, ' '.$message.PHP_EOL), 'le signalement est ajouté au journal');
		$this->assertEquals(1, substr_count($log, PHP_EOL));

		TestLib::$warnings = $this->warnings;
		file_put_contents($this->logPath, '');

	}

}

class TransactionCheckProbe extends TransactionTest {

	public string $logPath = '';

	protected function getTransactionModel(): \ModuleModel {
		return \user\User::model();
	}

	protected function getLogPath(): string {
		return $this->logPath;
	}

	public function playOutside(\Closure $gesture): mixed {
		return $this->outsideTestTransaction($gesture);
	}

}

class TransactionCheckStrictProbe extends TransactionCheckProbe {

	const STRICT = TRUE;

}

class TransactionCheckNestingProbe extends TransactionCheckProbe {

	public function setUp(): void {

		parent::setUp();

		$this->getTransactionModel()->beginTransaction();

	}

}

class TransactionCheckClosingProbe extends TransactionCheckProbe {

	const CLOSED_BY_TEST = TRUE;

}
?>

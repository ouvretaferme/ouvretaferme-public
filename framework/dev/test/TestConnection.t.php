<?php
namespace dev;

/**
 * La connexion d'un test tué se ferme au départ du test suivant (`TestConnectionLib`), et aucune autre ne se
 * ferme : ni celle d'un test qui tourne, ni celle d'un processus d'un autre compte ou d'une autre machine.
 *
 * Chaque cas ouvre un vrai processus, qui dit le numéro de sa connexion. Celui qui se fait tuer l'est pendant un
 * calcul, que MySQL mène à son terme si personne ne ferme la connexion ; un `SLEEP()` ne le montrerait pas, MySQL
 * l'arrête de lui-même quelques secondes après la mort du client. Le tout dans un espace à lui : le test d'une autre
 * session, qui démarre au même moment, fermerait sinon la connexion avant le geste éprouvé.
 *
 * Lancement : dev/test package=dev file=TestConnection
 */
class TestConnectionTest extends TransactionTest {

	/** Un calcul bien plus long que WAIT, et qui s'arrête dès que la connexion se ferme. */
	private const LONG = 'SELECT BENCHMARK(30000000, MD5(1))';

	private const WAIT = 5;

	/** @var array<int, resource> */
	private array $processes = [];

	/** Gardés ouverts : fermer l'entrée d'un processus qui attend une ligne l'arrêterait. */
	private array $pipes = [];

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	public function setUp(): void {

		putenv(TestConnectionLib::SPACE.'='.getmypid());

		parent::setUp();

	}

	public function tearDown(): void {

		foreach(array_filter($this->processes, is_resource(...)) as $process) {
			$this->kill($process);
		}

		$this->processes = [];
		$this->pipes = [];

		putenv(TestConnectionLib::SPACE);

		parent::tearDown();

	}

	public function testTheTransactionOfATestNamesItsConnection(): void {

		$this->assertEquals(
			(int)$this->read('SELECT CONNECTION_ID()'),
			(int)$this->read('SELECT IS_USED_LOCK("'.TestConnectionLib::getName(getmypid()).'")'),
			'la connexion d\'un test porte le nom de son processus'
		);

		$this->assertEquals(300, (int)$this->read('SELECT @@SESSION.innodb_lock_wait_timeout'), 'et garde son attente');

	}

	public function testTheConnectionOfAKilledTestIsClosed(): void {

		[$pid, $id] = $this->openKilled();

		$this->assertEquals([$pid => $id], TestConnectionLib::closeOrphans(), 'seule la connexion du test tué est fermée');
		$this->assertTrue($this->isClosed($id), 'sans attendre la fin de son calcul');

	}

	/** Le geste part au départ du test suivant, avant toute prise de verrou. */
	public function testTheNextTestClosesIt(): void {

		[, $id] = $this->openKilled();

		[$process, $output] = $this->start(['dev/test', 'package=dev', 'file=Clock']);

		$text = stream_get_contents($output);

		$this->assertEquals(0, proc_close($process), 'le test suivant est vert : '.$text);
		$this->assertTrue($this->isClosed($id), 'le départ d\'un test ferme la connexion du test tué');

	}

	public function testTheConnectionOfARunningTestStays(): void {

		$this->open('\dev\TestConnectionLib::getName(getmypid())', 'fgets(STDIN);');

		$this->assertEquals([], TestConnectionLib::closeOrphans(), 'le processus tourne encore, sa connexion reste');

	}

	/** Le jeton d'un test tué tombe tout de suite : la migration qui l'attendait ne part pas sur les lignes qu'il tient encore. */
	public function testTheConnectionOfATestKilledDuringTheWaitIsClosed(): void {

		$directory = sys_get_temp_dir().'/otf-test-connection-'.getmypid();
		mkdir($directory);

		$previous = getenv('TMPDIR');
		putenv('TMPDIR='.$directory);

		try {

			[, $id, $killed] = $this->openComputing('\dev\TestLockLib::take(\dev\TestLockLib::TEST, "zzTestConnection");');
			[$waiting, $output] = $this->start(['-r', '\dev\TestLockLib::wait(\dev\TestLockLib::TEST, 60);']);

			$this->assertTrue(str_contains((string)fgets($output), 'zzTestConnection'), 'la migration attend le test');

			$this->kill($killed);

			$this->assertEquals('', stream_get_contents($output), 'l\'attente se termine sans erreur');
			$this->assertEquals(0, proc_close($waiting), 'et rend la main');
			$this->assertTrue($this->isClosed($id), 'la connexion du test tué est fermée avec elle');

		} finally {
			putenv($previous === FALSE ? 'TMPDIR' : 'TMPDIR='.$previous);
			remove_tree($directory);
		}

	}

	/** Le premier processus de la machine est à un autre compte : lui envoyer un signal est refusé, ce qui ne dit pas qu'il est mort. */
	public function testTheProcessOfAnotherAccountIsNotDead(): void {

		$this->open('\dev\TestConnectionLib::getName(1)', 'fgets(STDIN);');

		$this->assertEquals([], TestConnectionLib::closeOrphans(), 'un signal refusé n\'est pas un processus mort');

	}

	/** Un numéro donné par une autre machine, ou un autre conteneur, ne se cherche pas parmi les processus d'ici. */
	public function testTheTestOfAnotherMachineStays(): void {

		[$pid, $id] = $this->openKilled();

		TestConnectionLib::closeOrphans();
		$this->assertTrue($this->isClosed($id), 'plus aucune connexion à fermer ici');

		$this->open('"'.TestConnectionLib::PREFIX.'00000000-'.$pid.'"', 'fgets(STDIN);');

		$this->assertEquals([], TestConnectionLib::closeOrphans(), 'le test d\'une autre machine garde sa connexion');

	}

	/**
	 * @return array{0: int, 1: int} Un processus tué pendant un calcul, et la connexion qu'il laisse
	 */
	private function openKilled(): array {

		[$pid, $id, $process] = $this->openComputing();

		$this->kill($process);

		return [$pid, $id];

	}

	/**
	 * @return array{0: int, 1: int, 2: resource} Un test au milieu d'un calcul, comme le rend open()
	 */
	private function openComputing(string $before = ''): array {

		$opened = $this->open('\dev\TestConnectionLib::getName(getmypid())', $before.' $pdo->selectUnique("'.self::LONG.'");');

		$this->assertTrue(
			$this->waitFor(fn() => $this->read('SELECT PROCESSLIST_INFO FROM performance_schema.threads WHERE PROCESSLIST_ID = '.$opened[1]) === self::LONG),
			'le calcul est en cours'
		);

		return $opened;

	}

	/** @param resource $process */
	private function kill($process): void {

		proc_terminate($process, SIGKILL);
		proc_close($process);

	}

	/**
	 * @return array{0: int, 1: int, 2: resource} Un processus, la connexion qu'il tient sous ce nom, et de quoi l'arrêter
	 */
	private function open(string $name, string $then): array {

		[$process, $output] = $this->start(['-r', '
			$pdo = \queue\Task::model()->pdo();
			$pdo->selectUnique("SELECT GET_LOCK(\'".'.$name.'."\', 0)");
			echo $pdo->selectUnique("SELECT CONNECTION_ID()"), "\n";
			'.$then.'
		']);

		$id = (int)fgets($output);

		$this->assertTrue($id > 0, 'le processus tient sa connexion');

		return [proc_get_status($process)['pid'], $id, $process];

	}

	/**
	 * @return array{0: resource, 1: resource} Le processus et sa sortie, erreurs comprises
	 */
	private function start(array $arguments): array {

		$process = proc_open(
			[PHP_BINARY, 'framework/lime.php', '-e', 'dev', ...$arguments],
			[['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]],
			$pipes,
			LIME_DIRECTORY
		);

		$this->processes[] = $process;
		$this->pipes[] = $pipes;

		return [$process, $pipes[1]];

	}

	private function isClosed(int $id): bool {
		return $this->waitFor(fn() => $this->read('SELECT COUNT(*) FROM performance_schema.threads WHERE PROCESSLIST_ID = '.$id) === 0);
	}

	private function waitFor(\Closure $condition): bool {

		$end = microtime(TRUE) + self::WAIT;

		while($condition() === FALSE) {

			if(microtime(TRUE) >= $end) {
				return FALSE;
			}

			usleep(50000);

		}

		return TRUE;

	}

	private function read(string $sql): mixed {
		return \queue\Task::model()->pdo()->selectUnique($sql);
	}

}

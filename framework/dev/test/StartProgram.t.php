<?php
namespace dev;

/**
 * Un test lance un programme et continue (`Test::startProgram()`) : il en lit une ligne sans jamais l'attendre au-delà d'un
 * délai, puis en attend la fin. Ce que la méthode n'a pas fini est arrêté par le lanceur avant `tearDown()`, et le lui est
 * reproché si elle est verte.
 *
 * Ce que `finish()` rend et la façon dont elle arrête un programme trop long se jouent dans `RunProgram.t.php`, un second
 * processus sur la base dans `WaitBlockedQuery.t.php`.
 *
 * Chaque programme lancé s'arrête de lui-même au bout de `LIFE` secondes : celui que rien n'arrêterait ne retient pas la
 * passe.
 *
 * Lancement : dev/test package=dev file=StartProgram
 */
class StartProgramTest extends \Test {

	// Trois tubes pleins
	const LENGTH = 200000;

	// En secondes, ce que dure un programme que rien n'arrête, et le délai qu'on laisse à ce qui ne vient pas
	const LIFE = 20;
	const DELAY = 2;

	private array $counters = [];

	/** Les échecs des sondes ne vont pas au compte de la passe. */
	public function setUp(): void {
		$this->counters = TestLib::getCounters();
	}

	public function tearDown(): void {
		TestLib::setCounters($this->counters);
	}

	public function testALineIsReadWhileTheProgramRuns(): void {

		$program = $this->startPhp('echo getmypid(), "\n"; sleep('.self::LIFE.');');
		$pid = (int)$program->readLine();

		$this->assertTrue($pid > 0, 'la ligne arrive');
		$this->assertTrue(posix_kill($pid, 0), 'le programme tourne encore quand le test la lit');

		$program->stop();

		$this->assertFalse(posix_kill($pid, 0), 'il ne survit pas à stop()');
		$this->assertEquals(['code' => -1, 'output' => '', 'errors' => '', 'expired' => FALSE], $program->finish(), 'et un arrêt demandé n\'est pas un délai passé');

	}

	public function testLinesComeOneByOneAndTheRestAtTheEnd(): void {

		$program = $this->startPhp('echo "un\ndeux\n\ntrois\nquatre"; fwrite(STDERR, "panne"); exit(3);');

		$this->assertEquals(['un', 'deux', ''], [$program->readLine(), $program->readLine(), $program->readLine()], 'chaque ligne seule, sans sa fin, une ligne vide comprise');

		$result = ['code' => 3, 'output' => "trois\nquatre", 'errors' => 'panne', 'expired' => FALSE];

		$this->assertEquals($result, $program->finish(), 'la fin rend ce que le test n\'a pas lu');

		$program->stop();

		$this->assertEquals($result, $program->finish(), 'et le rend encore : un finally peut attendre un programme déjà fini');

	}

	public function testALineWrittenInTwoPartsIsReadWhole(): void {

		$program = $this->startPhp('echo "pr"; sleep(1); echo "êt\n";');

		$this->assertEquals('prêt', $program->readLine());

		$program->finish();

	}

	public function testALineThatDoesNotComeDoesNotHoldTheTest(): void {

		$program = $this->startPhp('echo "sans fin de ligne"; sleep('.self::LIFE.');');

		$start = hrtime(TRUE);
		$line = $program->readLine(self::DELAY);
		$duration = $this->getDuration($start);

		$this->assertEquals(NULL, $line);
		$this->assertTrue($duration < self::LIFE / 2, 'le test reprend au délai : '.$duration.' s');

		$program->stop();

		$this->assertEquals('sans fin de ligne', $program->finish()['output'], 'ce que le programme avait écrit reste à lire');

	}

	public function testAnEndedProgramGivesItsLastLineThenNothing(): void {

		$start = hrtime(TRUE);

		$program = $this->startPhp('echo "fin";');

		$this->assertEquals(['fin', NULL], [$program->readLine(), $program->readLine()]);
		$this->assertTrue($this->getDuration($start) < self::LIFE, 'sans attendre une ligne qui ne viendra plus');

		$this->assertEquals('', $program->finish()['output'], 'la dernière ligne est lue, sans sa fin aussi');

	}

	/** Pendant une course, le test attend un verrou et ne lit rien : un tube plein y arrêterait le second processus. */
	public function testAProgramAdvancesWhileTheTestDoesNotRead(): void {

		$file = tmpfile();
		$path = stream_get_meta_data($file)['uri'];

		$program = $this->startProgram([PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("x", '.self::LENGTH.')); echo str_repeat("x", '.self::LENGTH.'); file_put_contents($argv[1], "fini");', $path], []);

		$start = hrtime(TRUE);

		while(($content = file_get_contents($path)) === '' and $this->getDuration($start) < self::LIFE / 2) {
			usleep(10000);
		}

		$this->assertEquals('fini', $content, 'le programme a écrit plus que ses tubes ne tiennent, et continué');

		$result = $program->finish(self::LIFE);

		$this->assertEquals([self::LENGTH, self::LENGTH], [strlen($result['output']), strlen($result['errors'])], 'rien n\'est perdu');

	}

	/** Le programme attend l'ordre du test, qui le donne en appelant finish(). */
	public function testTheInputStaysOpenUntilTheEnd(): void {

		$program = $this->startPhp('echo "attend\n"; var_dump(fgets(STDIN));');

		$this->assertEquals('attend', $program->readLine());
		$this->assertEquals(NULL, $program->readLine(self::DELAY), 'le programme attend une entrée qui ne vient pas');
		$this->assertEquals(['code' => 0, 'output' => "bool(false)\n", 'errors' => '', 'expired' => FALSE], $program->finish(self::LIFE), 'finish() la ferme, et le programme va au bout');

	}

	public function testAGivenInputIsReadWhileTheProgramRuns(): void {

		$program = $this->startProgram([PHP_BINARY, '-r', 'echo stream_get_contents(STDIN), "\n"; sleep('.self::LIFE.');'], [], 'bonjour');

		$this->assertEquals('bonjour', $program->readLine(self::LIFE / 2));

		$program->stop();

	}

	public function testAnAbsentProgramGivesNothing(): void {

		$this->expectWarning('proc_open(): ');

		$program = $this->startProgram(['zz-start-program-absent'], ['PATH' => getenv('PATH')]);

		$this->assertEquals(NULL, $program->readLine());

		$program->stop();

		$this->assertEquals(NULL, $program->finish()['code']);

	}

	/** Une méthode qui en lance des centaines dépasserait le nombre de fichiers qu'un processus peut ouvrir. */
	public function testAFinishedProgramReleasesItsFiles(): void {

		$before = count(scandir('/dev/fd'));

		for($i = 0; $i < 10; $i++) {
			$this->startPhp('')->finish();
		}

		$left = count(scandir('/dev/fd')) - $before;

		$this->assertTrue($left < 10, $left.' fichiers ouverts de plus après dix programmes');

	}

	/** `tearDown()` efface souvent des lignes que le second processus tient sous verrou. */
	public function testAMethodThatThrowsLeavesNoProgramToItsTearDown(): void {

		$probe = $this->play(fn() => throw new \Exception('arrêt voulu'));

		$this->assertFalse($probe->aliveInTearDown, 'le programme est arrêté avant tearDown()');

		$messages = $this->getMessages($probe);

		$this->assertEquals(1, count($messages), 'l\'exception reste le seul échec : '.implode(' · ', $messages));
		$this->assertTrue(str_starts_with($messages[0], 'Exception non attrapée : arrêt voulu'), $messages[0]);

	}

	public function testAForgottenProgramFailsAGreenMethod(): void {

		$probe = $this->play(fn() => NULL);

		$this->assertFalse($probe->aliveInTearDown, 'le programme est arrêté avant tearDown()');
		$this->assertEquals(['La méthode ne finit pas ce qu\'elle a lancé ('.PHP_BINARY.') : elle en attend la fin par finish(), ou l\'arrête par stop().'], $this->getMessages($probe));

	}

	/** Sans quoi l'oubli rougirait ou non selon la charge de la machine. */
	public function testAForgottenProgramFailsEvenOnceEnded(): void {

		$probe = $this->play(function(StartProgramProbe $probe): void {
			posix_kill($probe->pid, 9);
			$this->assertEquals(NULL, $probe->program->readLine(), 'témoin : le programme est fini');
		});

		$this->assertEquals(1, $probe->getKo());

	}

	/** L'assertion qui a échoué est peut-être ce qui a empêché la méthode de le finir. */
	public function testAFailedMethodKeepsItsOnlyFailure(): void {

		$probe = $this->play(fn(StartProgramProbe $probe) => $probe->fail());

		$this->assertFalse($probe->aliveInTearDown, 'le programme est arrêté avant tearDown()');
		$this->assertEquals(['échec voulu'], $this->getMessages($probe));

	}

	public function testAStoppedProgramIsNotForgotten(): void {

		$probe = $this->play(fn(StartProgramProbe $probe) => $probe->program->stop());

		$this->assertEquals([], $this->getMessages($probe));

	}

	private function startPhp(string $code): \TestProgram {
		return $this->startProgram([PHP_BINARY, '-r', $code], []);
	}

	private function getDuration(int $start): float {
		return round((hrtime(TRUE) - $start) / 1000000000, 1);
	}

	/** Joue par le lanceur une méthode qui lance un programme, puis `$end`. */
	private function play(\Closure $end): StartProgramProbe {

		$probe = new StartProgramProbe($end);

		new \ReflectionMethod(TestLib::class, 'play')->invoke(NULL, $probe, 'testProbe');

		$this->assertTrue($probe->pid > 0, 'témoin : la méthode a lancé son programme');

		return $probe;

	}

	/** @return string[] */
	private function getMessages(\Test $probe): array {
		return array_column($probe->getFailures(), 'message');
	}

}

class StartProgramProbe extends \Test {

	public ?\TestProgram $program = NULL;
	public int $pid = 0;
	public ?bool $aliveInTearDown = NULL;

	public function __construct(private readonly \Closure $end) {
	}

	public function testProbe(): void {

		$this->program = $this->startProgram([PHP_BINARY, '-r', 'echo getmypid(), "\n"; sleep('.StartProgramTest::LIFE.');'], []);
		$this->pid = (int)$this->program->readLine();

		($this->end)($this);

	}

	public function tearDown(): void {
		$this->aliveInTearDown = posix_kill($this->pid, 0);
	}

	public function fail(): void {
		$this->assertFail('échec voulu');
	}

}
?>

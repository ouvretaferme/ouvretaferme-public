<?php
namespace dev;

/**
 * Une passe de tests tuée dit où elle s'est arrêtée et ce qu'elle avait joué : la même passe le lit en repartant, et
 * `dev/test:lock` le liste. Les passes sont de vrais processus, dont les jetons vivent dans un répertoire à eux.
 *
 * Lancer : dev/test package=dev file=TestStopped
 */
class TestStoppedTest extends \Test {

	const LABEL = 'package=zz file=Zz';

	const KILLED = 'posix_kill(getmypid(), 9);';

	private array $counters = [];
	private ?string $running = NULL;
	private bool $summary = FALSE;
	private ?string $directory = NULL;

	public function setUp(): void {

		// Avant le parent : tearDown() les rend même quand il lève
		$this->counters = TestLib::getCounters();
		$this->running = TestLib::$running;
		$this->summary = TestLib::$summary;

		parent::setUp();

		$this->directory = sys_get_temp_dir().'/'.uniqid('test-stopped-', TRUE);

		mkdir($this->directory);

	}

	public function tearDown(): void {

		TestLib::setCounters($this->counters);
		TestLib::$running = $this->running;
		TestLib::$summary = $this->summary;

		if($this->directory !== NULL) {
			remove_tree($this->directory);
		}

		parent::tearDown();

	}

	public function testTheRunnerWritesEachTestItStarts(): void {
		$this->assertTrue(str_starts_with($this->killSubject('kill'), 'in framework/dev/test/TestRunnerSubject.t.php, dev\TestRunnerSubjectTest::testFirst().'));
	}

	/** Un décor attend aussi des lignes en base : la passe tuée là nommait le dernier test de la classe d'avant. */
	public function testTheRunnerWritesTheClassItPrepares(): void {
		$this->assertTrue(str_starts_with($this->killSubject('init'), 'in framework/dev/test/TestRunnerSubject.t.php, dev\TestRunnerSubjectTest::init().'));
	}

	/** Rend le suivi que laisse une vraie passe, tuée à cet endroit. */
	private function killSubject(string $stop): string {

		$this->runProgram(
			[PHP_BINARY, 'framework/lime.php', '-e', 'dev', 'dev/test', 'package=dev', 'file=TestRunnerSubject'],
			['TMPDIR' => $this->directory, TestRunnerSubjectTest::STOP => $stop] + getenv(),
			directory: LIME_DIRECTORY
		);

		$files = glob($this->directory.'/otf-dev-test/*.progress');

		$this->assertEquals(1, count($files), 'la passe tuée laisse son suivi');

		return file_get_contents($files[0]);

	}

	public function testAPassRunInATestLeavesItsProgress(): void {

		$told = $this->readProgress(function() {
			TestLockLib::follow('in zz.');
			TestLib::run(new \ReflectionPackage('dev', \Package::getApp('dev')), 'TestRunnerSubject');
		});

		$this->assertEquals('in zz.', $told);

	}

	/** Les échecs d'une classe s'écrivent à sa fin : ceux de la classe coupée ne se liraient nulle part. */
	public function testTheRunningClassIsCountedAndItsFailuresAreWritten(): void {

		$probe = new TestStoppedProbe();
		$probe->play();

		TestLib::setCounters(['classes' => 3, 'assertions' => 120, 'failures' => 1, 'failedFiles' => ['framework/dev/test/Yy.t.php']] + $this->counters);

		$this->assertEquals(
			'in framework/dev/test/Zz.t.php, dev\ZzTest::testCut().'.PHP_EOL.
			'Played until then: 3 classes, 122 assertions, 2 failures.'.PHP_EOL.
			'Failed files: framework/dev/test/Yy.t.php.'.PHP_EOL.
			'Failed: testCut(), le refus de la sonde',
			TestLib::getProgress('framework/dev/test/Zz.t.php, dev\ZzTest::testCut()', $probe)
		);

	}

	public function testAKilledPassIsToldByTheSameOne(): void {

		$this->assertEquals('', $this->playPass(self::LABEL, self::KILLED), 'rien à dire avant le premier arrêt');

		// Une autre passe relève le jeton mort, et ne raconte pas l'arrêt d'une autre
		$this->assertEquals('', $this->playPass('package=zz file=Yy', ''));

		$told = $this->playPass(self::LABEL, self::KILLED);

		$this->assertTrue(str_starts_with($told, 'STOPPED: the run of '.self::LABEL.' in '.LIME_DIRECTORY.', started '), $told);
		$this->assertTrue(str_ends_with($told, ', in zz.'."\n"), 'le dernier test commencé est nommé : '.$told);

		$this->assertTrue($this->playPass(self::LABEL, '') !== '', 'un second arrêt se dit aussi');
		$this->assertEquals('', $this->playPass(self::LABEL, ''), 'la passe jouée jusqu\'au bout efface l\'arrêt');

		$this->assertEquals([], array_diff(scandir($this->directory.'/otf-dev-test'), ['.', '..', 'lock']), 'une passe finie ne laisse rien');

	}

	/** Une passe de sentinelles n'attend personne : personne d'autre n'a relevé le jeton de celle qui est morte. */
	public function testAKilledSentinelPassIsToldToo(): void {

		$this->playPass(self::LABEL, self::KILLED, TestLockLib::SENTINEL);

		$this->assertTrue(str_starts_with($this->playPass(self::LABEL, '', TestLockLib::SENTINEL), 'STOPPED: '), 'la relance le dit');
		$this->assertEquals('', $this->playPass(self::LABEL, '', TestLockLib::SENTINEL), 'et l\'efface à sa fin');

	}

	public function testAPassKilledBeforeItsFirstTest(): void {

		$this->play('\dev\TestLockLib::take(\dev\TestLockLib::TEST, \''.self::LABEL.'\'); \dev\TestLockLib::startFollowing(\''.self::LABEL.'\'); '.self::KILLED);

		$told = $this->playPass(self::LABEL, '');

		$this->assertTrue(str_ends_with($told, ', ended without a verdict before its first test.'."\n"), $told);

	}

	/** Le nom d'un fichier joué dans un autre processus porte le numéro de sa passe : la relance ne le retrouverait pas. */
	public function testASplitPassNamesTheFilesItRuns(): void {

		$told = $this->readProgress(function() {
			TestLib::$running = NULL;
			TestJobLib::run([[new \ReflectionPackage('dev', \Package::getApp('dev')), 'TestRunnerSubject']], 1, ['summary' => 1]);
		});

		$this->assertTrue(str_starts_with($told, 'in framework/dev/test/TestRunnerSubject.t.php.'.PHP_EOL), $told);

	}

	/** Son arrêt se dirait vingt-quatre heures : aucune relance ne porte son nom, qui l'effacerait. */
	public function testAProcessOfASplitPassIsNotFollowed(): void {

		$temporary = getenv('TMPDIR');

		// Les processus lancés lisent ce répertoire, celui-ci garde le sien
		putenv('TMPDIR='.$this->directory);
		putenv(TestRunnerSubjectTest::STOP.'=kill');

		ob_start();

		try {
			$stopped = TestJobLib::run([[new \ReflectionPackage('dev', \Package::getApp('dev')), 'TestRunnerSubject']], 1, ['summary' => 1]);
		} finally {
			ob_end_clean();
			putenv(TestRunnerSubjectTest::STOP);
			putenv($temporary === FALSE ? 'TMPDIR' : 'TMPDIR='.$temporary);
		}

		$this->assertTrue($stopped, 'le processus est tué');
		$this->assertEquals(1, count(glob($this->directory.'/otf-dev-test/*.json')), 'son jeton reste, là où il est cherché');
		$this->assertEquals([], glob($this->directory.'/otf-dev-test/*.progress'));

	}

	public function testAKilledPassIsListedForADay(): void {

		$this->playPass(self::LABEL, self::KILLED);

		// Le jeton mort se relève à la première lecture
		$list = '\dev\TestLockLib::getLive(); echo count(\dev\TestLockLib::getStopped());';

		$this->assertEquals('1', $this->play($list)['output']);

		$files = glob($this->directory.'/otf-dev-test/*.stopped');

		$this->assertEquals(1, count($files));

		touch($files[0], \Clock::machine() - TestLockLib::STOPPED - 60);

		$this->assertEquals('0', $this->play($list)['output'], 'un arrêt de la veille ne se dit plus');
		$this->assertFalse(is_file($files[0]), 'et son fichier est retiré');

	}

	/** Le jeton d'une passe morte la nuit se relève le matin : son arrêt date de la nuit. */
	public function testAStopIsDatedByTheLastSignOfThePass(): void {

		$this->playPass(self::LABEL, self::KILLED);

		$progress = glob($this->directory.'/otf-dev-test/*.progress');

		$this->assertEquals(1, count($progress));

		touch($progress[0], $last = \Clock::machine() - 3600);

		$this->play('\dev\TestLockLib::getLive();');

		$this->assertEquals([$last], array_map(filemtime(...), glob($this->directory.'/otf-dev-test/*.stopped')));

	}

	/** Rend ce que ce code écrit dans le suivi, à la place de celui de la passe qui joue ce test. */
	private function readProgress(\Closure $run): string {

		$path = $this->directory.'/zz.progress';

		$property = new \ReflectionProperty(TestLockLib::class, 'progress');
		$progress = $property->getValue();

		$property->setValue(NULL, fopen($path, 'w'));
		ob_start();

		try {
			$run();
		} finally {
			ob_end_clean();
			$property->setValue(NULL, $progress);
		}

		return file_get_contents($path);

	}

	/** Rend ce que la passe dit en partant. */
	private function playPass(string $label, string $end, string $kind = TestLockLib::TEST): string {

		return $this->play(
			'\dev\TestLockLib::take('.var_export($kind, TRUE).', '.var_export($label, TRUE).');'.
			'\dev\TestLockLib::startFollowing('.var_export($label, TRUE).');'.
			'\dev\TestLockLib::follow(\'in zz.\');'.
			$end
		)['errors'];

	}

	private function play(string $script): array {
		return $this->runProgram([PHP_BINARY, 'framework/lime.php', '-e', 'dev', '-r', $script], ['TMPDIR' => $this->directory] + getenv(), directory: LIME_DIRECTORY);
	}

}

class TestStoppedProbe extends \Test {

	public function play(): void {

		$this->setTestMethod('testCut');
		$this->assertTrue(TRUE);
		$this->assertTrue(FALSE, 'le refus de la sonde');

	}

}
?>

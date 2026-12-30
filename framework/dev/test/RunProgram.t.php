<?php
namespace dev;

/**
 * `Test::runProgram()` rend tout ce qu'un programme écrit, quel qu'en soit le volume et l'ordre, et rend la main peu après
 * son délai, que le programme dure, ferme ses sorties, ignore le premier signal ou laisse un processus derrière lui.
 *
 * Chaque programme lancé s'arrête de lui-même au bout de `LIFE` secondes : celui que la méthode n'arrêterait pas ne retient
 * pas la passe.
 *
 * Non éprouvé ici, que le commentaire de la méthode annonce : la transaction qu'un programme arrêté pendant une requête
 * laisse ouverte, et le programme qui continue quand le test est tué.
 *
 * Lancement : dev/test package=dev file=RunProgram
 */
class RunProgramTest extends \Test {

	// Trois tubes pleins
	const LENGTH = 200000;

	// En secondes, ce que dure un programme que rien n'arrête, et le délai qu'on lui donne
	const LIFE = 20;
	const DELAY = 2;

	public function testErrorsDoNotHoldTheOutput(): void {

		$result = $this->runPhp('fwrite(STDERR, str_repeat("x", '.self::LENGTH.')); echo "fini";');

		$this->assertEquals([0, 'fini', self::LENGTH, FALSE], [$result['code'], $result['output'], strlen($result['errors']), $result['expired']], 'la sortie arrive après des erreurs qui remplissent leur tube');

	}

	public function testBothOutputsAreReadInFull(): void {

		$result = $this->runPhp('fwrite(STDERR, str_repeat("x", '.self::LENGTH.')); echo str_repeat("x", '.self::LENGTH.'); fwrite(STDERR, "fin");');

		$this->assertEquals([self::LENGTH, self::LENGTH + 3], [strlen($result['output']), strlen($result['errors'])], 'chaque sortie arrive en entier');

	}

	/** Une boucle qui s'arrête avec le programme ne perd la fin que par moments : un seul lancement ne la verrait pas. */
	public function testTheEndOfTheOutputIsNotLost(): void {

		$lengths = [];

		for($i = 0; $i < 30; $i++) {
			$lengths[] = strlen($this->runProgram(['sh', '-c', 'printf %065536d 0'], ['PATH' => getenv('PATH')])['output']);
		}

		$this->assertEquals(array_fill(0, 30, 65536), $lengths, 'un programme qui finit sur un tube plein est lu jusqu\'au bout');

	}

	/** Le programme écrit plus qu'un tube avant de lire : par un tube, l'entrée et la sortie s'attendraient. */
	public function testTheInputIsReadInFull(): void {

		$input = str_repeat('0123456789', self::LENGTH / 10);

		$result = $this->runPhp('echo str_repeat("x", '.self::LENGTH.'), stream_get_contents(STDIN);', $input);

		$this->assertEquals(2 * self::LENGTH, strlen($result['output']), 'la sortie arrive en entier');
		$this->assertTrue(substr($result['output'], self::LENGTH) === $input, 'et rend l\'entrée telle quelle');

	}

	public function testTheExitCodeIsGivenBack(): void {

		$result = $this->runPhp('echo "refusé"; exit(7);');

		$this->assertEquals(['code' => 7, 'output' => 'refusé', 'errors' => '', 'expired' => FALSE], $result, 'un échec du programme n\'est pas un échec du lancement');

	}

	public function testAProgramPastItsDelayIsStopped(): void {

		[$result, $duration] = $this->runLate('echo $$; exec sleep '.self::LIFE);

		$this->assertEquals([-1, TRUE], [$result['code'], $result['expired']], 'le délai passé se dit à part du code');
		$this->assertTrue($duration < self::LIFE / 2, 'le test reprend sans attendre la fin du programme : '.$duration.' s');
		$this->assertTrue((int)$result['output'] > 0, 'ce que le programme avait écrit est rendu');
		$this->assertFalse(posix_kill((int)$result['output'], 0), 'le programme ne survit pas');

	}

	public function testAProgramThatIgnoresTheFirstSignalIsKilled(): void {

		[$result, $duration] = $this->runLate('trap "" TERM; echo $$; exec sleep '.self::LIFE);

		$this->assertTrue($result['expired'], 'le délai passe');
		$this->assertTrue($duration < self::LIFE / 2, 'le test reprend sans attendre la fin du programme : '.$duration.' s');
		$this->assertFalse(posix_kill((int)$result['output'], 0), 'le programme ne survit pas');

	}

	/** Le premier signal laisse au programme le temps d'arrêter les processus qu'il a lancés. */
	public function testAStoppedProgramMayStopItsOwn(): void {

		[$result] = $this->runLate('sleep '.self::LIFE.' & echo $!; trap "kill $!; exit" TERM; wait');

		$child = (int)$result['output'];

		$this->assertTrue($child > 0, 'le programme a lancé un processus');
		$this->assertFalse($this->isAlive($child), 'il l\'a arrêté avant de finir');

	}

	public function testTheWarningComesOnceTheProgramIsStopped(): void {

		$file = tmpfile();
		$raised = '';

		set_error_handler(fn(int $level, string $message) => throw new \ErrorException($message));

		try {
			$this->runProgram([PHP_BINARY, '-r', 'file_put_contents($argv[1], getmypid()); sleep('.self::LIFE.');', stream_get_meta_data($file)['uri']], [], timeout: self::DELAY);
		} catch(\ErrorException $e) {
			$raised = $e->getMessage();
		} finally {
			restore_error_handler();
		}

		$program = (int)stream_get_contents($file);

		$this->assertEquals('Le programme '.PHP_BINARY.' a été arrêté après '.self::DELAY.' s', $raised, 'l\'avertissement nomme le programme et le délai, sans les arguments');
		$this->assertTrue($program > 0, 'témoin : le programme s\'est lancé');
		$this->assertFalse(posix_kill($program, 0), 'un gestionnaire d\'erreurs qui lève ne laisse pas le programme en vie');

	}

	public function testClosedOutputsAreNotTheEnd(): void {

		$result = $this->runProgram(['sh', '-c', 'exec >&- 2>&-; sleep 1; exit 5'], ['PATH' => getenv('PATH')]);

		$this->assertEquals([5, FALSE], [$result['code'], $result['expired']], 'un programme qui ferme ses sorties est attendu jusqu\'à sa fin');

		[$result, $duration] = $this->runLate('exec >&- 2>&-; exec sleep '.self::LIFE);

		$this->assertTrue($result['expired'], 'et arrêté au délai s\'il dure');
		$this->assertTrue($duration < self::LIFE / 2, 'le test reprend sans attendre la fin du programme : '.$duration.' s');

	}

	/** Le processus laissé derrière garde les deux sorties ouvertes. */
	public function testAProcessLeftBehindDoesNotHoldTheEnd(): void {

		$start = hrtime(TRUE);

		$result = $this->runProgram(['sh', '-c', 'sleep '.self::LIFE.' & echo $!; exit 4'], ['PATH' => getenv('PATH')]);

		$duration = round((hrtime(TRUE) - $start) / 1000000000, 1);
		$left = (int)$result['output'];

		if($this->assertTrue($left > 0 and $this->isAlive($left, wait: 0), 'témoin : le processus tourne encore')) {
			posix_kill($left, 9);
		}

		$this->assertEquals([4, FALSE], [$result['code'], $result['expired']], 'la fin est celle du programme');
		$this->assertTrue($duration < self::LIFE / 2, 'et n\'attend pas celle du processus qu\'il a laissé : '.$duration.' s');

	}

	public function testOnlyTheGivenEnvironmentIsSeen(): void {

		$directory = realpath(sys_get_temp_dir());

		$result = $this->runProgram([PHP_BINARY, '-r', 'echo json_encode([getenv("ZZ_RUN_PROGRAM"), getenv("PATH"), getcwd()]);'], ['ZZ_RUN_PROGRAM' => 'é'], directory: $directory);

		$this->assertTrue(getenv('PATH') !== FALSE, 'témoin : le test a un PATH');
		$this->assertEquals(['é', FALSE, $directory], json_decode($result['output'], TRUE), 'le programme voit la variable donnée, pas celles du test, et part du dossier demandé');

	}

	public function testAnAbsentProgramHasNoCode(): void {

		$this->expectWarning('proc_open(): ');

		$result = $this->runProgram(['zz-run-program-absent'], ['PATH' => getenv('PATH')]);

		$this->assertEquals(['code' => NULL, 'output' => '', 'errors' => '', 'expired' => FALSE], $result, 'un programme absent ne se confond pas avec un programme qui échoue');

	}

	/** `timeout` arrête le programme même quand il attend devant un tube plein. */
	private function runPhp(string $code, string $input = ''): array {
		return $this->runProgram(['timeout', (string)self::LIFE, PHP_BINARY, '-r', $code], ['PATH' => getenv('PATH')], $input);
	}

	/**
	 * @return array{0: array, 1: float} Le résultat d'un script qui dépasse `DELAY`, et les secondes que le test a attendues
	 */
	private function runLate(string $script): array {

		$this->expectWarning('Le programme sh a été arrêté après '.self::DELAY.' s');

		$start = hrtime(TRUE);

		$result = $this->runProgram(['sh', '-c', $script], ['PATH' => getenv('PATH')], timeout: self::DELAY);

		return [$result, round((hrtime(TRUE) - $start) / 1000000000, 1)];

	}

	/** Si le processus `$pid` vit encore, après le temps que le système met à retirer un processus tué. */
	private function isAlive(int $pid, int $wait = 50): bool {

		while(($alive = posix_kill($pid, 0)) and $wait-- > 0) {
			usleep(100000);
		}

		return $alive;

	}

}
?>

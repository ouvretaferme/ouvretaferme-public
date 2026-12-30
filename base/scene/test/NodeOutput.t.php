<?php
namespace scene;

/**
 * Le lancement de node lui-même (`NodeTest::run()`) : un script qui écrit plus d'erreurs qu'un tuyau n'en contient (64 Ko)
 * rend son résultat, une sortie et un script de la même taille passent en entier, un échec cite le début
 * et la fin de chaque sortie, un node qui ne finit pas est arrêté au bout du délai, avec les processus qu'il a lancés, comme
 * celui d'une passe arrêtée par `kill -9` ou par un signal reçu pendant que node part, et node ou bash absents sont nommés.
 *
 * Aucune écriture, aucune base ouverte.
 *
 * Lancement : dev/test package=scene file=NodeOutput
 */
class NodeOutputTest extends \Test {

	// Trois tuyaux pleins
	const LENGTH = 200000;

	// En secondes, ce qu'un lancement figé attend avant d'échouer
	const TIMEOUT = 20;

	public function testErrorsDoNotHoldTheResult(): void {

		// Le résultat attend que les erreurs soient parties : écrit sans attendre, il arriverait même d'un node resté figé
		$result = $this->play($this, 'process.stderr.write("x".repeat('.self::LENGTH.'), () => process.stdout.write(JSON.stringify(["fini"])));');

		$this->assertEquals(['fini'], $result, 'un script qui écrit '.self::LENGTH.' octets d\'erreurs rend son résultat au lieu de se figer');

	}

	public function testALongResultIsReadInFull(): void {

		$result = $this->play($this, 'process.stdout.write(JSON.stringify(["x".repeat('.self::LENGTH.'), "fini"]));');

		$this->assertEquals([self::LENGTH, 'fini'], [strlen($result[0] ?? ''), $result[1] ?? NULL], 'un résultat de '.self::LENGTH.' octets arrive en entier');

	}

	public function testALongScriptIsPlayedInFull(): void {

		$result = $this->play($this, 'const text = "'.str_repeat('x', self::LENGTH).'"; process.stdout.write(JSON.stringify([text.length, "fini"]));');

		$this->assertEquals([self::LENGTH, 'fini'], $result, 'un script de '.self::LENGTH.' octets se joue jusqu\'à sa dernière instruction');

	}

	public function testAFailureQuotesTheStartAndTheEndOfLongErrors(): void {

		$message = $this->getFailure('process.stderr.write("première erreur " + "é".repeat('.self::LENGTH.' / 2) + " dernière erreur");');

		$this->assertEquals(TRUE, str_starts_with($message, 'node rend son résultat : première erreur é'), 'l\'échec cite le début des erreurs');
		$this->assertEquals(TRUE, str_contains($message, 'é […] '.(self::LENGTH + strlen('première erreur ') + strlen(' dernière erreur')).' octets d\'erreurs en tout […] é'), 'il dit combien node en a écrit');
		$this->assertEquals(TRUE, str_ends_with($message, 'é dernière erreur'), 'il cite la fin des erreurs, où node écrit l\'exception qui l\'arrête');
		$this->assertEquals(TRUE, strlen($message) < 5000, 'il reste court : '.strlen($message).' octets');
		$this->assertEquals(TRUE, mb_check_encoding($message, 'UTF-8'), 'il ne coupe pas une lettre accentuée');

	}

	public function testAFailureCutsErrorsPastTheLimit(): void {

		$this->assertEquals('node rend son résultat : '.str_repeat('x', 4000), $this->getFailure('process.stderr.write("x".repeat(4000));'), '4000 octets d\'erreurs sont cités en entier');
		$this->assertEquals('node rend son résultat : '.str_repeat('x', 3000).' […] 4001 octets d\'erreurs en tout […] '.str_repeat('x', 1000), $this->getFailure('process.stderr.write("x".repeat(4001));'), 'un octet de plus, et ils sont coupés');

	}

	public function testAFailureQuotesTheStartAndTheEndOfALongOutput(): void {

		// Coupée au milieu de sa dernière lettre, comme celle d'un node arrêté pendant qu'il écrit
		$message = $this->getFailure('process.stdout.write(Buffer.from("début " + "é".repeat('.self::LENGTH.' / 2)).subarray(0, -1));');

		$this->assertEquals(TRUE, str_starts_with($message, 'node rend son résultat : début é'), 'l\'échec cite le début de la sortie');
		$this->assertEquals(TRUE, str_contains($message, 'é […] '.(self::LENGTH + strlen('début ') - 1).' octets de sortie en tout […] é'), 'il dit combien node en a écrit, et en cite la fin');
		$this->assertEquals(TRUE, strlen($message) < 5000, 'il reste court : '.strlen($message).' octets');
		$this->assertEquals(TRUE, mb_check_encoding($message, 'UTF-8'), 'il ne cite pas la moitié d\'une lettre accentuée');

	}

	public function testAFailureQuotesShortErrorsInFull(): void {

		$message = $this->getFailure('process.stdout.write("pas du JSON, "); process.stderr.write("une erreur");');

		$this->assertEquals('node rend son résultat : pas du JSON, une erreur', $message, 'l\'échec cite les deux sorties telles quelles');

	}

	public function testANodeThatNeverEndsIsStopped(): void {

		$start = hrtime(TRUE);

		// node ne lit pas le script, qu'un tuyau ne contiendrait pas : l'écrire ne retient pas le test non plus
		$message = $this->getFailure(str_repeat('x', self::LENGTH), 2, ['-e', 'setTimeout(() => {}, '.(self::TIMEOUT * 1000).')']);

		$this->assertEquals('node rend la main en 2 s, délai qu\'un poste chargé peut atteindre : ', $message, 'l\'échec dit le délai');
		$this->assertTrue((hrtime(TRUE) - $start) < self::TIMEOUT / 2 * 1000000000, 'le test reprend sans attendre que node finisse');

	}

	public function testANodeThatClosesItsOutputWithoutEndingIsStopped(): void {

		$start = hrtime(TRUE);

		$message = $this->getFailure('require("node:fs").closeSync(1); setTimeout(() => {}, '.(self::TIMEOUT * 1000).');', 2);

		$this->assertEquals('node rend la main en 2 s, délai qu\'un poste chargé peut atteindre : ', $message, 'l\'échec dit le délai');
		$this->assertTrue((hrtime(TRUE) - $start) < self::TIMEOUT / 2 * 1000000000, 'le test reprend sans attendre que node finisse');

	}

	public function testANodeThatEndsJustBeforeTheTimeoutGivesItsResult(): void {

		$end = (int)(microtime(TRUE) * 1000) + 4000;

		$result = $this->play($this, 'setTimeout(() => process.stdout.write(JSON.stringify(["fini"])), '.$end.' - Date.now());', 5);

		$this->assertEquals(['fini'], $result, 'un script qui finit une seconde avant le délai rend son résultat');

	}

	public function testANodeFrozenHalfwayIsStoppedWithItsChildren(): void {

		// Figé, node n'exécute plus rien, pas même une minuterie
		$message = $this->getFailure('
			const child = require("node:child_process").spawn(process.execPath, ["-e", "setTimeout(() => {}, '.(self::TIMEOUT * 1000).')"], { stdio: "inherit" });
			process.stderr.write("une erreur");
			process.stdout.write("[" + process.pid + "," + child.pid);
			Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, '.(self::TIMEOUT * 1000).');
		', 5);

		if($this->assertEquals(1, preg_match('/^node rend la main en 5 s, .* : \[(\d+),(\d+)une erreur$/', $message, $match), 'l\'échec cite ce que node a écrit avant de se figer : '.$message) === FALSE) {
			return;
		}

		$this->assertFalse($this->isAlive((int)$match[1]), 'node ne survit pas au délai');
		$this->assertFalse($this->isAlive((int)$match[2]), 'le processus qu\'il a lancé non plus');

	}

	public function testANodeStopsWithAKilledPhp(): void {

		$this->assertNothingOutlives('php.pid', 'PHP arrêté seul');

	}

	public function testANodeStopsWithTheKilledGroupOfPhp(): void {

		// Le bash qui a lancé node est du groupe de PHP : il meurt avec lui, sans rien arrêter
		$this->assertNothingOutlives('-php.pid', 'PHP arrêté avec son groupe');

	}

	public function testANodeStopsWithASignalReceivedWhileItStarts(): void {

		$file = sys_get_temp_dir().'/otf-node-output-'.bin2hex(random_bytes(8));

		foreach([1 => 'node lancé', 2 => 'la garde lancée'] as $count => $label) {

			// bash lit ce fichier avant le lanceur (`BASH_ENV`) et joue ce piège avant chaque commande : celle qui suit le premier
			// lancement, puis celle qui suit le second, reçoivent le signal
			file_put_contents($file, 'trap \'if [ "$!" != "$last" ]; then last=$!; count=$((count + 1)); if [ $count = '.$count.' ]; then kill -TERM $$; fi; fi\' DEBUG');

			try {
				$message = $this->getFailure('setTimeout(() => {}, '.(self::TIMEOUT * 1000).');', 5, environment: ['BASH_ENV' => $file]);
			} finally {
				unlink($file);
			}

			// node tient la sortie : le test ne la lit jusqu'à sa fin que si node s'arrête, et attend sinon son délai
			$this->assertTrue(str_starts_with($message, 'node rend son résultat '), $label.', bash arrêté par un signal emporte node : '.$message);

		}

	}

	public function testWithoutNodeTheFailureNamesIt(): void {

		$message = $this->getFailureWithOnly(['bash']);

		$this->assertEquals(TRUE, str_starts_with($message, 'node ne se lance pas ici : ce test éprouve le lancement de node sous node, '), 'l\'échec nomme node : '.$message);
		$this->assertEquals(TRUE, str_contains($message, 'node: command not found'), 'et cite l\'erreur, où se lirait celle d\'un script sorti par le même code : '.$message);

	}

	public function testWithoutBashTheFailureNamesIt(): void {

		$warnings = [];

		set_error_handler(function(int $code, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$message = $this->getFailureWithOnly([]);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals(TRUE, str_starts_with($message, 'bash ne se lance pas ici : ce test éprouve le lancement de node sous node, '), 'l\'échec nomme bash : '.$message);
		$this->assertEquals([TRUE], array_map(fn(string $warning) => str_starts_with($warning, 'proc_open(): '), $warnings), 'seul proc_open() avertit');

	}

	/**
	 * Un autre PHP lance node par `NodeTest::run()`, puis reçoit un `kill -9` sur `$target` : ni bash, ni node, ni le processus
	 * que node a lancé ne lui survivent.
	 */
	private function assertNothingOutlives(string $target, string $label): void {

		$file = sys_get_temp_dir().'/otf-node-output-'.bin2hex(random_bytes(8));

		$sleep = 'setTimeout(() => {}, '.(self::TIMEOUT * 1000).');';
		$script = '
			const child = require("node:child_process").spawn(process.execPath, ["-e", '.json_encode($sleep).'], { stdio: "inherit" });
			require("node:fs").writeFileSync('.json_encode($file).', JSON.stringify([process.ppid, process.pid, child.pid]));
			'.$sleep.'
		';
		$code = 'abstract class Test {} require '.var_export(__DIR__.'/Node.t.php', TRUE).'; \scene\NodeTest::run(new class extends Test {}, '.var_export($script, TRUE).', "");';

		// node lance ce PHP, dans un groupe à lui (`detached`), et l'arrête
		$result = $this->play($this, '
			const pause = () => new Promise(resolve => setTimeout(resolve, 50));
			const alive = pid => {
				try {
					return process.kill(pid, 0);
				} catch {
					return false;
				}
			};
			const started = () => {
				try {
					return JSON.parse(require("node:fs").readFileSync('.json_encode($file).', "utf8"));
				} catch {
					return [];
				}
			};
			(async () => {
				const php = require("node:child_process").spawn('.json_encode(PHP_BINARY).', ["-r", '.json_encode($code).'], { detached: true, stdio: "ignore" });
				let pids = [];
				for(let wait = 0; wait < 200 && pids.length === 0; wait++) {
					await pause();
					pids = started();
				}
				const before = pids.filter(alive).length;
				if(php.exitCode === null && php.signalCode === null) {
					process.kill('.$target.', "SIGKILL");
				}
				let left = pids;
				for(let wait = 0; wait < 100 && left.length > 0; wait++) {
					await pause();
					left = left.filter(alive);
				}
				left.forEach(pid => process.kill(pid, "SIGKILL"));
				process.stdout.write(JSON.stringify({ before, left: left.length }));
			})();
		');

		if(is_file($file)) {
			unlink($file);
		}

		$this->assertEquals(['before' => 3, 'left' => 0], $result, $label.' : bash, node et le processus que node a lancé s\'arrêtent');

	}

	/** Le message de l'échec d'un script lancé là où `$commands` sont les seules commandes que le système trouve. */
	private function getFailureWithOnly(array $commands): string {

		$path = getenv('PATH');
		$directory = sys_get_temp_dir().'/otf-node-output-'.bin2hex(random_bytes(8));
		mkdir($directory);

		foreach($commands as $command) {
			$found = array_filter(explode(':', $path), fn(string $place) => is_executable($place.'/'.$command));
			symlink(array_first($found).'/'.$command, $directory.'/'.$command);
		}

		putenv('PATH='.$directory);

		try {
			return $this->getFailure('');
		} finally {
			putenv('PATH='.$path);
			array_map(unlink(...), glob($directory.'/*'));
			rmdir($directory);
		}

	}

	/** Si le processus `$pid` vit encore, après le temps que le système met à retirer un processus tué. */
	private function isAlive(int $pid): bool {

		$alive = TRUE;

		for($wait = 0; $wait < 50 and $alive; $wait++) {
			usleep(100000);
			$alive = posix_kill($pid, 0);
		}

		return $alive;

	}

	/**
	 * Le message de l'échec d'un script qui ne rend pas de JSON, compté sur un autre test que celui-ci.
	 */
	private function getFailure(string $script, int $timeout = NodeTest::TIMEOUT, array $arguments = ['-'], array $environment = []): string {

		$test = new class extends \Test {

			public array $messages = [];

			protected function assertTrue($value, ?string $message = NULL): bool {

				if($value !== TRUE) {
					$this->messages[] = $message;
				}

				return ($value === TRUE);

			}

		};

		$this->assertEquals([], $this->play($test, $script, $timeout, $arguments, $environment), 'un script sans résultat rend un tableau vide');
		$this->assertEquals(1, count($test->messages), 'l\'échec est compté une fois, sur le test appelant');

		return $test->messages[0] ?? '';

	}

	/** Lance `$script`, arrêté au bout de `TIMEOUT` par une minuterie, qui se déclenche même quand node attend sur un tuyau plein. */
	private function play(\Test $test, string $script, int $timeout = NodeTest::TIMEOUT, array $arguments = ['-'], array $environment = []): array {

		$guard = 'setTimeout(() => process.kill(process.pid, "SIGKILL"), '.(self::TIMEOUT * 1000).').unref();';

		return NodeTest::run($test, $guard."\n".$script, 'ce test éprouve le lancement de node', arguments: $arguments, environment: $environment, timeout: $timeout);

	}

}
?>

<?php
namespace util;

/**
 * Un programme lancé par `ProcessLib::run()` reste dans ses bornes : temps, mémoire écrite, sortie, fichier core,
 * descripteurs et environnement.
 *
 * Aucune écriture en base ; les fichiers vivent dans le répertoire temporaire et s'effacent.
 *
 * Lancement : dev/test package=util file=Process
 */
class ProcessTest extends \Test {

	const MEMORY = 64 * 1024 * 1024;
	const FILE_SIZE = 1024 * 1024;

	public function testOutput(): void {

		$this->assertEquals(['code' => 0, 'output' => 'zqx-out', 'cut' => FALSE], ProcessLib::run(['printf', 'zqx-out'], 5, self::MEMORY, self::FILE_SIZE, 256));
		$this->assertEquals(3, ProcessLib::run(['sh', '-c', 'exit 3'], 5, self::MEMORY, self::FILE_SIZE, 256)['code'], 'le code de sortie du programme');
		$this->assertEquals(127, ProcessLib::run(['zqx-absent'], 5, self::MEMORY, self::FILE_SIZE, 256)['code'], 'un programme absent');

	}

	/**
	 * Une sortie plus longue que la borne arrête le programme, qui écrirait sinon sans fin.
	 */
	public function testCut(): void {

		$start = hrtime(TRUE);
		$output = ProcessLib::run(['yes', 'zqx'], 5, self::MEMORY, self::FILE_SIZE, 1000);

		$this->assertEquals(-1, $output['code'], 'coupé, il n\'a pas fini');
		$this->assertTrue($output['cut']);
		$this->assertEquals(1000, strlen($output['output']), 'la sortie s\'arrête à la borne');
		$this->assertTrue(hrtime(TRUE) - $start < 3 * 1000000000, 'la coupure n\'attend pas le délai');

	}

	/**
	 * Un programme qui ignore le SIGTERM de `timeout` s'arrête au SIGKILL de `-k` ou à sa borne de calcul.
	 */
	public function testTimeout(): void {

		$start = hrtime(TRUE);
		$output = ProcessLib::run(['sh', '-c', 'trap "" TERM; while :; do :; done'], 1, self::MEMORY, self::FILE_SIZE, 256);

		$this->assertEquals(-1, $output['code'], 'arrêté par une borne, il n\'a pas fini');
		$this->assertTrue(hrtime(TRUE) - $start < 6 * 1000000000, 'arrêté avant la date limite de la lecture');

	}

	/**
	 * Un programme qui écrit plus de mémoire que sa borne échoue, sans attendre son délai.
	 */
	public function testMemory(): void {

		$start = hrtime(TRUE);
		$output = ProcessLib::run(['sh', '-c', 'x=$(head -c 200000000 /dev/zero | tr "\000" a); echo zqx-fini'], 20, self::MEMORY, self::FILE_SIZE, 256);

		$this->assertTrue($output['code'] !== 0, 'la mémoire écrite au-delà de la borne fait échouer le programme');
		$this->assertFalse(str_contains($output['output'], 'zqx-fini'));
		$this->assertTrue(hrtime(TRUE) - $start < 15 * 1000000000, 'échoué avant son délai');

	}

	/**
	 * Un fichier écrit au-delà de la borne s'arrête à elle.
	 */
	public function testFileSize(): void {

		$file = tempnam(sys_get_temp_dir(), 'process-test-size');

		try {

			$output = ProcessLib::run(['sh', '-c', 'head -c '.(2 * self::FILE_SIZE).' /dev/zero > '.escapeshellarg($file)], 5, self::MEMORY, self::FILE_SIZE, 256);

			$this->assertTrue($output['code'] !== 0, 'l\'écriture au-delà de la borne échoue');
			$this->assertEquals(self::FILE_SIZE, filesize($file), 'le fichier s\'arrête à la borne');

		} finally {
			unlink($file);
		}

	}

	/**
	 * Le programme ne peut écrire aucun fichier core, même en relevant sa limite souple : il porterait en clair ce
	 * qu'il lisait.
	 */
	public function testCore(): void {

		$output = ProcessLib::run(['cat', '/proc/self/limits'], 5, self::MEMORY, self::FILE_SIZE, 65536);

		$this->assertEquals(1, preg_match('/^Max core file size\s+(\S+)\s+(\S+)/m', $output['output'], $match), 'le programme a lu ses limites');
		$this->assertEquals(['0', '0'], array_slice($match, 1), 'les limites souple et dure des fichiers core sont nulles');

	}

	/**
	 * Un fichier ouvert par PHP, comme une connexion à la base ou à Redis, ne passe pas au programme.
	 */
	public function testDescriptors(): void {

		$file = tempnam(sys_get_temp_dir(), 'process-test-descriptor');
		$handle = fopen($file, 'r');

		try {

			$output = ProcessLib::run(['sh', '-c', 'ls -l /proc/self/fd'], 5, self::MEMORY, self::FILE_SIZE, 65536);

			$this->assertEquals(0, $output['code']);
			$this->assertTrue(str_contains($output['output'], '/dev/null'), 'le programme a listé ses descripteurs');
			$this->assertFalse(str_contains($output['output'], $file), 'le fichier ouvert par PHP ne lui passe pas');

		} finally {
			fclose($handle);
			unlink($file);
		}

	}

	/**
	 * Le programme ne voit que PATH réduit aux répertoires du système et ce que l'appelant ajoute.
	 */
	public function testEnvironment(): void {

		$output = ProcessLib::run(['env'], 5, self::MEMORY, self::FILE_SIZE, 65536, environment: ['PATH' => '/zqx', 'ZQX' => 'zqx-env']);

		$variables = explode("\n", trim($output['output']));
		sort($variables);

		// Le `env` de uutils pose RUST_SIGPIPE=default pour les programmes Rust
		$this->assertEquals(['PATH=/usr/bin:/bin', 'ZQX=zqx-env'], array_values(preg_grep('/^RUST_SIGPIPE=default$/', $variables, PREG_GREP_INVERT)), 'PATH réduit, la variable de l\'appelant, et rien d\'autre');

	}

}
?>

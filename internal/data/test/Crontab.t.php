<?php
namespace data;

/**
 * Le lancement du binaire de la crontab ne rend un statut que pour une entrée lue entière et une sortie lue
 * jusqu'au bout. Un shell y tient la place de `/usr/bin/crontab` : aucun cas ne touche la crontab du compte.
 */
class CrontabTest extends \Test {

	/**
	 * Un processus qui ferme sa sortie et sort en 0 sans lire toute son entrée n'a pas reçu la crontab entière :
	 * `crontab -` aurait installé la part déjà écrite.
	 */
	public function testAnInputLeftUnreadIsNotWritten(): void {

		// Plus grande qu'un tube, l'entrée ne passe pas en une écriture
		$input = str_repeat("# ligne\n", 100000);

		$this->assertEquals(NULL, $this->execute(['-c', 'exec >&- 2>&-; /usr/bin/sleep 0.3'], $input), 'l\'entrée laissée en partie, aucun statut');
		$this->assertEquals(['status' => 0, 'output' => "lu\n"], $this->execute(['-c', '/usr/bin/cat > /dev/null; echo lu'], $input), 'l\'entrée lue entière, le statut du processus');

	}

	/**
	 * Un signal reçu pendant l'attente l'interrompt : la sortie lue jusque-là n'est qu'une part, et le processus
	 * est tué.
	 */
	public function testAnInterruptedWaitReturnsNothing(): void {

		$this->expectWarning('stream_select(): Unable to select');

		// Sans relance de l'appel système, le signal interrompt `stream_select()`. Trois envois : un signal arrivé hors
		// de l'attente ne l'interrompt pas.
		pcntl_signal(SIGUSR1, fn() => NULL, FALSE);

		try {
			$result = $this->execute(['-c', 'echo début; kill -USR1 $PPID; /usr/bin/sleep 0.1; kill -USR1 $PPID; /usr/bin/sleep 0.1; kill -USR1 $PPID; /usr/bin/sleep 0.3; echo fin'], NULL);
		} finally {
			pcntl_signal(SIGUSR1, SIG_DFL);
		}

		$this->assertEquals(NULL, $result);

		$this->assertEquals(['status' => 0, 'output' => "début\nfin\n"], $this->execute(['-c', 'echo début; echo fin'], NULL), 'sans signal, la sortie entière');

	}

	/**
	 * L'échange de `CrontabLib` avec un shell lancé comme `execute()` lance `crontab`.
	 */
	private function execute(array $arguments, ?string $input): ?array {

		$process = proc_open(['/bin/sh', ...$arguments], new \ReflectionMethod(CrontabLib::class, 'getDescriptors')->invoke(NULL, $input), $pipes, LIME_DIRECTORY, []);

		return new \ReflectionMethod(CrontabLib::class, 'communicate')->invoke(NULL, $process, $pipes, $input);

	}

}
?>

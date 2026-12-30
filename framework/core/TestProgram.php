<?php
/**
 * Un programme lancé par un test, qui tourne pendant que le test continue (`Test::startProgram()`).
 *
 * Il écrit dans deux fichiers et non dans deux tubes : un tube plein l'arrêterait tant que le test fait autre chose que
 * le lire. Un processus qu'il laisse derrière lui n'est ni attendu ni arrêté, et ce qu'il écrit ensuite est perdu.
 */
class TestProgram {

	// Au-delà, readLine() rend la main : un second processus qui se fige bloquerait la passe entière
	const LINE_TIMEOUT = 60;

	/** Si le test en a attendu la fin ou l'a arrêté, ce que le lanceur demande à la fin de la méthode. */
	private bool $ended = FALSE;

	/** Les octets de la sortie que readLine() a déjà rendus. */
	private int $position = 0;

	/** @var array{code: ?int, output: string, errors: string, expired: bool}|null */
	private ?array $result = NULL;

	/**
	 * @param string $name Le programme, tel que les messages le nomment
	 * @param ?resource $process NULL quand il ne s'est pas lancé
	 * @param ?resource $input Le tube de son entrée, NULL quand il lit un fichier
	 * @param resource $output
	 * @param resource $errors
	 */
	public function __construct(
		private readonly string $name,
		private readonly mixed $process,
		private readonly mixed $input,
		private readonly mixed $output,
		private readonly mixed $errors,
	) {
	}

	public function getName(): string {
		return $this->name;
	}

	public function isEnded(): bool {
		return $this->ended;
	}

	/**
	 * La ligne suivante de sa sortie, sans sa fin de ligne. NULL quand elle ne vient pas en `$timeout` secondes, ce qu'il
	 * en avait écrit restant à lire, ou quand le programme est fini et sa sortie lue.
	 */
	public function readLine(int $timeout = self::LINE_TIMEOUT): ?string {

		$deadline = hrtime(TRUE) + $timeout * 1000000000;

		do {

			// L'état se lit avant la sortie : une fois le programme fini, tout ce qu'il a écrit s'y trouve
			$running = $this->isRunning();
			$output = $this->read($this->output, $this->position);
			$length = strpos($output, "\n");

			if($length !== FALSE) {
				$this->position += $length + 1;
				return substr($output, 0, $length);
			}

			if($running === FALSE) {
				$this->position += strlen($output);
				return ($output === '') ? NULL : $output;
			}

			usleep(10000);

		} while(hrtime(TRUE) < $deadline);

		return NULL;

	}

	/**
	 * Ferme son entrée, ce qui laisse finir un programme qui la lit, et attend sa fin, `$timeout` secondes au plus. Un
	 * programme déjà fini rend le même résultat à chaque appel. Rend, sans rien affirmer :
	 * - `code`, son code de sortie, -1 quand un signal ou le délai l'a arrêté, NULL quand il ne s'est pas lancé ;
	 * - `output`, ce que readLine() n'a pas lu de sa sortie, et `errors`, toute sa sortie d'erreur ;
	 * - `expired`, si le délai est passé : le programme est alors arrêté, et les sorties portent ce qu'il avait écrit.
	 *   Un avertissement nomme le programme et le délai.
	 *
	 * @return array{code: ?int, output: string, errors: string, expired: bool}
	 */
	public function finish(int $timeout = Test::PROGRAM_TIMEOUT): array {

		$this->ended = TRUE;

		if($this->result !== NULL) {
			return $this->result;
		}

		if($this->process === NULL) {
			return $this->result = ['code' => NULL, 'output' => '', 'errors' => '', 'expired' => FALSE];
		}

		if($this->input !== NULL) {
			fclose($this->input);
		}

		$deadline = hrtime(TRUE) + $timeout * 1000000000;

		while(($status = proc_get_status($this->process))['running'] and hrtime(TRUE) < $deadline) {
			usleep(10000);
		}

		if($status['running']) {
			$this->stop();
		}

		$this->result = [
			'code' => $status['exitcode'],
			'output' => $this->read($this->output, $this->position),
			'errors' => $this->read($this->errors),
			'expired' => $status['running'],
		];

		// En dernier : un gestionnaire d'erreurs qui lève laisserait sinon le programme en vie
		if($status['running']) {
			trigger_error('Le programme '.$this->name.' a été arrêté après '.$timeout.' s', E_USER_WARNING);
		}

		return $this->result;

	}

	/**
	 * L'arrête, par SIGTERM d'abord, qui lui laisse le temps d'arrêter ceux qu'il a lancés, puis par SIGKILL. Sans effet
	 * sur un programme fini.
	 */
	public function stop(): void {

		$this->ended = TRUE;

		if($this->isRunning() === FALSE) {
			return;
		}

		proc_terminate($this->process);

		$deadline = hrtime(TRUE) + 2 * 1000000000;

		while($this->isRunning()) {

			if(hrtime(TRUE) >= $deadline) {
				proc_terminate($this->process, 9);
			}

			usleep(10000);

		}

	}

	private function isRunning(): bool {
		return ($this->process !== NULL and proc_get_status($this->process)['running']);
	}

	/**
	 * Par le chemin du fichier : lu par `$file`, il déplacerait l'endroit où le programme écrit.
	 *
	 * @param resource $file
	 */
	private function read(mixed $file, int $offset = 0): string {
		return file_get_contents(stream_get_meta_data($file)['uri'], offset: $offset);
	}

}
?>

<?php
namespace util;

/**
 * Lance un programme du système sur une entrée venue de l'extérieur, dans des bornes que le noyau applique.
 *
 * Un fichier déposé peut demander au programme qui le lit un temps ou une mémoire sans limite : un SVG de
 * quelques kilo-octets à filtres imbriqués tient rsvg-convert plus de quarante secondes. Le programme se lance
 * donc toujours sous `prlimit` et `timeout`, sans shell, et chaque borne a sa raison :
 * - `--cpu` arrête le calcul sans passer par un signal envoyé d'un autre processus, qu'un profil AppArmor peut
 *   refuser, et `timeout` arrête l'attente, un programme qui dort ne calculant pas ;
 * - `--data` borne la mémoire que le programme écrit. L'espace d'adressage (`--as`) ne la borne pas : un
 *   interpréteur ou un programme à plusieurs fils en réserve d'avance sans l'occuper, et meurt avant de lire
 *   son entrée sous un plafond qui ne la contient pas ;
 * - `--fsize` borne chaque fichier qu'il écrit, `--core=0` lui interdit le fichier core, qui porterait en
 *   clair ce qu'il lisait.
 * Les descripteurs que PHP tient ouverts, dont les connexions authentifiées à la base et à Redis, ne lui passent
 * pas, et il ne voit de l'environnement que PATH et ce que l'appelant ajoute.
 */
class ProcessLib {

	/**
	 * Le code de sortie de `timeout` quand son délai est passé. Un programme tué par un signal, celui de `-k` ou
	 * celui d'une borne de `prlimit`, rend -1 à proc_get_status() : tout arrêt par une borne se lit donc -1.
	 */
	const CODE_TIMEOUT = 124;

	/**
	 * Lance `$command`, le binaire et ses arguments, pendant au plus `$timeout` secondes, et rend
	 * `['code' => int, 'output' => string, 'cut' => bool]` :
	 * - `code` vaut -1 quand le programme n'a pas fini, arrêté par une borne ou par la date limite de la lecture ;
	 * - `output` est sa sortie standard, lue jusqu'à `$outputLimit` octets, l'erreur standard étant perdue ;
	 * - `cut` dit que la sortie a dépassé `$outputLimit`, ce qui arrête le programme.
	 * `$memory` et `$fileSize` sont en octets. Un programme qui ne se lance pas rend le code 127 de `timeout`.
	 */
	public static function run(array $command, int $timeout, int $memory, int $fileSize, int $outputLimit, ?string $directory = NULL, array $environment = []): array {

		$descriptors = [
			0 => ['file', '/dev/null', 'r'],
			1 => ['pipe', 'w'],
			2 => ['file', '/dev/null', 'w'],
		];

		$descriptorsOpen = self::getDescriptorsOpen();

		if($descriptorsOpen === NULL) {
			throw new \Exception('Descriptors of the PHP process not readable in /proc/self/fd, '.$command[0].' not started');
		}

		foreach($descriptorsOpen as $descriptor) {
			$descriptors[$descriptor] = ['file', '/dev/null', 'r'];
		}

		$pipes = [];

		// PHP ignore SIGPIPE et la disposition passe à l'exec : `env --default-signal` la remet par défaut, pour que le
		// programme meure à sa première écriture dans le tube que la coupure a fermé
		$process = proc_open(
			['prlimit', '--cpu='.$timeout.':'.($timeout + 2), '--data='.$memory, '--fsize='.$fileSize, '--core=0', 'env', '--default-signal=PIPE', 'timeout', '-k', '2', (string)$timeout, ...$command],
			$descriptors,
			$pipes,
			$directory,
			['PATH' => '/usr/bin:/bin'] + $environment
		);

		if(is_resource($process) === FALSE) {
			throw new \Exception($command[0].' not started, proc_open failed');
		}

		stream_set_blocking($pipes[1], FALSE);

		// Le tube ne se lit pas jusqu'à sa fin : un processus détaché qui le garderait ouvert retarderait la lecture
		// sans limite. Elle s'arrête quand timeout sort, ou à son délai augmenté du `-k` et d'une marge
		$deadline = hrtime(TRUE) + ($timeout + 2 + 3) * 1000000000;
		$output = '';
		$code = -1;
		$finished = FALSE;

		while(strlen($output) <= $outputLimit and hrtime(TRUE) < $deadline) {

			$read = [$pipes[1]];
			$write = NULL;
			$except = NULL;

			if(stream_select($read, $write, $except, 0, 100000) > 0) {
				$output .= (string)fread($pipes[1], $outputLimit + 1);
			}

			// proc_get_status() ne rend le code de sortie qu'une fois, proc_close() ne le connaitra plus
			$status = proc_get_status($process);

			if($status['running'] === FALSE) {
				$output .= (string)stream_get_contents($pipes[1], $outputLimit + 1);
				$code = ($status['exitcode'] === self::CODE_TIMEOUT) ? -1 : $status['exitcode'];
				$finished = TRUE;
				break;
			}

		}

		// timeout reçoit SIGTERM et le passe au programme, qu'il tue deux secondes plus tard s'il dure. Un programme qui
		// refuse ces signaux s'arrête à sa prochaine écriture dans le tube fermé, ou à sa borne de calcul
		if($finished === FALSE) {
			proc_terminate($process);
		}

		fclose($pipes[1]);
		proc_close($process);

		$cut = (strlen($output) > $outputLimit);

		return [
			'code' => $cut ? -1 : $code,
			'output' => substr($output, 0, $outputLimit),
			'cut' => $cut,
		];

	}

	/**
	 * Les descripteurs que PHP tient ouverts en dehors des trois standard, dont ses connexions authentifiées à la base et à
	 * Redis : un programme lancé en hérite si rien ne les ferme. NULL quand le système n'en rend pas la liste : l'appelant ne
	 * lance alors rien. À lire juste avant le lancement, un descripteur ouvert ensuite n'y figure pas.
	 *
	 * @return int[]|null
	 */
	public static function getDescriptorsOpen(): ?array {

		$descriptors = scandir('/proc/self/fd');

		if($descriptors === FALSE) {
			return NULL;
		}

		return array_values(array_filter(array_map(intval(...), array_filter($descriptors, ctype_digit(...))), fn(int $descriptor): bool => $descriptor > 2));

	}

}
?>

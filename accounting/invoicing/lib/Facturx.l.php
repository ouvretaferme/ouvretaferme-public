<?php
namespace invoicing;

/**
 * L'assemblage d'un Factur-X : le PDF de la facture, passé en PDF/A-3b, avec son XML CII attaché.
 *
 * Le travail sur le PDF est fait par main/main/nodejs/facturx.js, avec la bibliothèque qui
 * sert déjà à produire les PDF (pdf-lib) : PHP n'en a aucune qui sache écrire un fichier joint ni des
 * métadonnées XMP.
 */
class FacturxLib {

	/**
	 * Le profil sRGB livré par ghostscript (paquet libgs-common), au même chemin quelle que soit sa
	 * version, donc en dev comme en production.
	 */
	private const ICC_PROFILE = '/usr/share/color/icc/ghostscript/srgb.icc';

	/**
	 * La mémoire virtuelle de node pour la lecture d'un Factur-X, en Kio (`ulimit -v`) : un PDF déposé par
	 * n'importe qui ne retient pas plus que cela du serveur. Le cas le plus lourd est un Factur-X de 20,8 Mo
	 * dont le factur-x.xml de 20 Mo est attaché en FlateDecode, que node décode en mémoire. Le seuil à partir
	 * duquel il se lit à chaque essai, réserve de V8 comprise, dépend de la machine : 850 000 Kio dans
	 * php-fpm-otf avec node 22 (mesuré le 2026-12-07), environ 1 110 000 Kio avec node 22.22.1 hors conteneur
	 * (mesuré le 2026-12-23). Sous ce second seuil, des lectures passent encore à 850 000 et 880 000 Kio et
	 * toutes échouent de 910 000 à 1 090 000 : une lecture réussie ne prouve pas le seuil. Un Factur-X ou un
	 * PDF simple de même taille dont le XML est petit se lit sous 513 Mo dans php-fpm-otf. Le plafond laisse
	 * donc, au plus haut des deux seuils, un peu moins de deux fois le cas le plus lourd, et la lecture de ce
	 * cas passe encore sous ses deux tiers (`FacturxReadTest::testMemoryLeavesMargin()`). Pas de `ulimit -d`
	 * ici : node privé de mémoire inscriptible se bloque au lieu de mourir, et ne s'arrêterait qu'au délai.
	 */
	const MEMORY = 2097152;

	/**
	 * Le délai d'une lecture de Factur-X, en secondes, quand l'appelant n'en donne pas : la file lit les PDF
	 * déposés dans un processus unique pour toutes les structures, qu'un PDF qui fait tourner pdf-lib sans fin
	 * retiendrait sans lui. Mesuré le 2026-12-19 dans php-fpm-otf avec node 22, sur une machine chargée (charge
	 * de 20 à 26 pour 12 cœurs) : le Factur-X de 15 Mo dont le XML de 20 Mo est attaché se lit en 1 s en
	 * médiane et 4,5 s au plus lent de quinze essais, le formulaire réel de FacturxCerfa en 0,6 s au plus.
	 * Le délai laisse donc plus de six fois le cas le plus lent, et ce cas passe encore sous sa moitié
	 * (`FacturxReadTest::testMemoryLeavesMargin()`).
	 */
	const TIMEOUT = 30;

	/**
	 * Lève une exception quand le document n'a pas pu être produit, ou pas sous les bornes de `read()` :
	 * l'appelant décide s'il garde le PDF d'origine.
	 */
	public static function embed(string $pdf, string $xml, string $title, string $author, float $timeout = self::TIMEOUT, int $memory = self::MEMORY): string {

		if(is_file(self::ICC_PROFILE) === FALSE) {
			throw new \Exception('Factur-X: missing ICC profile '.self::ICC_PROFILE);
		}

		$directory = sys_get_temp_dir().'/facturx-'.bin2hex(random_bytes(8));
		mkdir($directory);

		$source = $directory.'/source.pdf';
		$data = $directory.'/factur-x.xml';
		$destination = $directory.'/destination.pdf';
		$output = $directory.'/output.txt';

		file_put_contents($source, $pdf);
		file_put_contents($data, $xml);

		try {

			$arguments = [
				'--source='.$source,
				'--xml='.$data,
				'--icc='.self::ICC_PROFILE,
				'--destination='.$destination,
				'--title='.$title,
				'--author='.$author,
			];

			$code = self::runNode(LIME_DIRECTORY.'/main/main/nodejs/facturx.js', $arguments, $output, $timeout, $memory);

			if($code !== 0 or is_file($destination) === FALSE) {
				throw new \Exception('Factur-X not generated, facturx.js exited with '.$code.': '.self::getOutput($output));
			}

			return file_get_contents($destination);

		} finally {

			foreach([$source, $data, $destination, $output] as $file) {
				if(is_file($file)) {
					unlink($file);
				}
			}

			rmdir($directory);

		}

	}

	/**
	 * Le XML attaché à un Factur-X, NULL pour un PDF simple. Lève une exception quand le PDF n'a pas
	 * pu être lu, ou pas dans les `$timeout` secondes : `timeout` arrête node et rend 124, ou
	 * pas dans les `$memory` Kio d'adressage : node sort en erreur, comme sur un PDF illisible.
	 */
	public static function read(string $pdf, float $timeout = self::TIMEOUT, int $memory = self::MEMORY): ?string {

		$directory = sys_get_temp_dir().'/facturx-'.bin2hex(random_bytes(8));
		mkdir($directory);

		$source = $directory.'/source.pdf';
		$destination = $directory.'/factur-x.xml';
		$output = $directory.'/output.txt';

		file_put_contents($source, $pdf);

		try {

			$code = self::runNode(LIME_DIRECTORY.'/main/main/nodejs/facturxRead.js', ['--source='.$source, '--destination='.$destination], $output, $timeout, $memory);

			return match($code) {
				0 => file_get_contents($destination),
				2 => NULL,
				default => throw new \Exception('Factur-X not read, facturxRead.js exited with '.$code.': '.self::getOutput($output)),
			};

		} finally {

			foreach([$source, $destination, $output] as $file) {
				if(is_file($file)) {
					unlink($file);
				}
			}

			rmdir($directory);

		}

	}

	/** Les premières lignes de ce que node a écrit, pour l'exception. */
	private static function getOutput(string $output): string {

		return implode("\n", array_slice(explode("\n", (string)file_get_contents($output, length: 4096)), 0, 5));

	}

	/**
	 * Lance `$script` sous node, sur un PDF que n'importe qui a pu déposer, et rend son code de sortie ; ses deux sorties
	 * sont écrites dans le fichier `$output`. Une faille de pdf-lib déclenchée par le PDF doit trouver le moins
	 * possible : node part sans l'environnement de PHP, hormis PATH, et sans ses descripteurs au-delà de 2, dont les
	 * connexions déjà authentifiées à la base et à Redis du processus de la file. Le modèle est
	 * `\scene\UploadLib::runNode()`.
	 *
	 * Les sorties vont dans un fichier et non dans un tube : `proc_close()` n'attend que le processus, et un enfant que
	 * node détacherait en gardant la sortie ouverte ne retient pas la lecture au-delà du délai.
	 *
	 * `\util\ProcessLib::run()` ne convient pas : il borne la mémoire écrite (`--data`), sous laquelle node se bloque au
	 * lieu de mourir (`MEMORY`), il jette la sortie d'erreur que l'exception cite, et son PATH (`/usr/bin:/bin`)
	 * ne trouve pas un node installé sous /usr/local/bin.
	 */
	private static function runNode(string $script, array $arguments, string $output, float $timeout, int $memory): int {

		$command = 'node '.escapeshellarg($script);

		foreach($arguments as $argument) {
			$command .= ' '.escapeshellarg($argument);
		}

		$descriptors = scandir('/proc/self/fd');

		if($descriptors === FALSE) {
			throw new \Exception('Factur-X: descriptors of the PHP process not readable in /proc/self/fd');
		}

		foreach($descriptors as $descriptor) {
			if(ctype_digit($descriptor) and (int)$descriptor > 2) {
				$command .= ' '.$descriptor.'>&-';
			}
		}

		// `-k 1` tue node une seconde après le délai s'il a ignoré SIGTERM, sans quoi un PDF piégé retiendrait le worker ;
		// node qui meurt contre le plafond n'écrit pas de fichier core ; `env -i` lui retire même ce que bash ajoute à
		// l'environnement (PWD, SHLVL)
		$bound = 'ulimit -c 0; ulimit -v '.$memory.'; exec timeout -k 1 '.escapeshellarg(sprintf('%.3F', $timeout)).' env -i "PATH=$PATH" ';

		// php-fpm peut tourner sans PATH, où le shell prenait le sien : le même, celui que php-fpm documente
		$path = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';

		$process = proc_open(
			['bash', '-c', $bound.$command],
			[
				0 => ['file', '/dev/null', 'r'],
				1 => ['file', $output, 'w'],
				2 => ['redirect', 1],
			],
			$pipes,
			NULL,
			['PATH' => $path]
		);

		if(is_resource($process) === FALSE) {
			throw new \Exception('Factur-X: node not started by proc_open');
		}

		return proc_close($process);

	}

}
?>

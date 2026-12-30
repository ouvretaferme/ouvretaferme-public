<?php
namespace media;

/**
 * Rastérisation des SVG déposés à l'upload
 *
 * Un SVG n'est jamais stocké : il est rendu en PNG à l'entrée puis suit le pipeline
 * habituel, comme le WebP.
 *
 * Le rendu passe par librsvg et surtout pas par Imagick, qui suit les ressources externes
 * d'un SVG (`<image xlink:href>`, en http comme en file) et les incruste dans l'image
 * produite — mesuré.
 */
class SvgLib {

	const BINARY = '/usr/bin/rsvg-convert';

	// Un SVG est du texte : au-delà, on ne rend pas
	const MAX_SIZE = 2 * 1024 * 1024;

	// Plafond de rastérisation, indépendant de l'imageMaxLength du type : synthétiser un
	// PNG de 5000 px à partir d'un vecteur (cas de 'editor') est disproportionné
	const MAX_RASTER = 2000;

	/**
	 * Les bornes du rendu, mesurées le 2026-12-18 sous librsvg 2.61 sur un seul fil, en PNG de 2000 px : un SVG
	 * ordinaire se rend en 0,2 s et 28 Mo, un SVG à trois flous sur quarante formes en 1,9 s et 120 Mo, et ces
	 * bornes leur laissent au moins le double. Soixante flous enchaînés demandent 37 s, et sont refusés. Le fichier
	 * écrit est un PNG d'au plus MAX_RASTER px de côté, soit 16 Mo sans compression.
	 */
	const TIMEOUT = 10;
	const MEMORY = 256 * 1024 * 1024;
	const FILE_SIZE = 32 * 1024 * 1024;

	// Longueur examinée pour la détection, bornée pour ne pas relire tout le fichier
	const SNIFF_LENGTH = 4096;

	/**
	 * Détection seule, sans plafond de taille : un SVG trop gros doit être refusé par
	 * rasterize(), surtout pas requalifié en « pas un SVG », ce qui le confierait à Imagick
	 */
	public static function isSvg(string $file): bool {

		if(is_file($file) === FALSE) {
			return FALSE;
		}

		$prefix = file_get_contents($file, length: self::SNIFF_LENGTH);

		if($prefix === FALSE) {
			return FALSE;
		}

		// Un binaire ne peut pas être du SVG : l'écarter avant de chercher la balise racine
		if(preg_match('/[\x00-\x08\x0E-\x1F]/', $prefix) === 1) {
			return FALSE;
		}

		return (preg_match('/<svg[\s>]/i', $prefix) === 1);

	}

	/**
	 * Rend le SVG en PNG et renvoie le chemin du fichier produit, NULL si le rendu échoue
	 *
	 * Le PNG est temporaire : c'est à l'appelant de le supprimer.
	 */
	public static function rasterize(string $file, int $max): ?string {

		if(filesize($file) > self::MAX_SIZE) {
			return NULL;
		}

		$max = min($max, self::MAX_RASTER);

		// librsvg refuse le réseau, mais lit les fichiers du dossier du SVG et de ses
		// sous-dossiers (mesuré). On l'isole seul dans un dossier vide : il ne reste alors
		// plus rien à lire, y compris les uploads concurrents du dossier temporaire.
		$directory = sys_get_temp_dir().'/svg-source-'.bin2hex(random_bytes(8));

		if(mkdir($directory, 0700) === FALSE) {
			return NULL;
		}

		$source = $directory.'/source.svg';
		$destination = tempnam(sys_get_temp_dir(), 'svg-raster-');

		copy($file, $source);

		// Un seul fil : librsvg en ouvre un par cœur, et un seul dépôt occuperait toute la machine
		$result = \util\ProcessLib::run(
			[self::BINARY, '--width', (string)$max, '--height', (string)$max, '--keep-aspect-ratio', '--output', $destination, $source],
			timeout: self::TIMEOUT,
			memory: self::MEMORY,
			fileSize: self::FILE_SIZE,
			outputLimit: 0,
			directory: $directory,
			environment: ['RAYON_NUM_THREADS' => '1']
		);

		unlink($source);
		rmdir($directory);

		// Un arrêt par une borne rend -1 : le SVG demandait plus que ce que l'upload lui accorde, comme un rendu en échec
		if($result['code'] !== 0) {

			unlink($destination);

			return NULL;

		}

		return $destination;

	}

}
?>

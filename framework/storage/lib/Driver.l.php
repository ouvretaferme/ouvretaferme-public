<?php
namespace storage;

/**
 * To use directly the XYZ file system
 * File paths needs to be relative paths
 */
class DriverLib {

	/**
	 * Ce qui dit, à chaque écriture, si le fichier qu'elle crée est à suivre, ou NULL quand rien n'est suivi.
	 */
	private static ?\Closure $tracking = NULL;

	/**
	 * Les fichiers suivis depuis `startTracking()`, par chemin absolu.
	 *
	 * @var array<string, TRUE>
	 */
	private static array $created = [];

	/**
	 * Suit les fichiers que ce pilote crée dans ce processus, pour qui doit pouvoir les retirer : une transaction
	 * annulée ne défait pas le disque. Un fichier déjà là avant son écriture n'est pas suivi : réécrit, il reste. Retiré
	 * puis réécrit, il est créé par cette écriture, et suivi. Un fichier suivi cesse de l'être dès qu'une écriture que
	 * `$condition` refuse le reprend.
	 *
	 * Restent hors du suivi ce qu'un autre processus écrit, ce qui s'écrit ou se déplace sans passer par ce pilote
	 * (`file_put_contents()` ou `rename()` sur `getFileName()`), et les dossiers créés en chemin.
	 *
	 * @param \Closure $condition Rend TRUE quand le fichier sur le point d'être écrit est à suivre
	 */
	public static function startTracking(\Closure $condition): void {
		self::$tracking = $condition;
		self::$created = [];
	}

	/**
	 * Arrête le suivi, et retire du disque les fichiers suivis si `$delete` vaut TRUE. Sans suivi ouvert, ne fait rien.
	 */
	public static function stopTracking(bool $delete): void {

		$created = self::$created;

		self::$tracking = NULL;
		self::$created = [];

		if($delete === FALSE) {
			return;
		}

		foreach(array_keys($created) as $absolutePath) {

			// Le code qui l'a créé a pu le retirer lui-même
			if(is_file($absolutePath)) {
				unlink($absolutePath);
			}

		}

	}

	private static function track(string $absolutePath): void {

		if(self::$tracking === NULL) {
			return;
		}

		if((self::$tracking)() === FALSE) {
			unset(self::$created[$absolutePath]);
		} else if(is_file($absolutePath) === FALSE) {
			self::$created[$absolutePath] = TRUE;
		}

	}

	public static function getFileResource(string $path): \Imagick {

		return new \Imagick(self::getFileName($path));

	}

	/**
	 * L'image s'encode en mémoire, au format de son extension, puis s'écrit par `sendBinary()` : `writeImage()` et
	 * `writeImages()` rendent TRUE sur un disque plein quand seuls les derniers octets du fichier manquent.
	 */
	public static function sendResource(\Imagick $resource, string $path): void {

		$extension = pathinfo($path, PATHINFO_EXTENSION);

		if($extension !== '') {
			$resource->setImageFormat($extension);
		}

		self::sendBinary($resource->getImageBlob(), $path);

	}

	/**
	 * Une image animée, toutes ses images dans un seul fichier (`ServerLib::buildImage()`).
	 */
	public static function sendSequence(\Imagick $resource, string $path): void {

		$extension = pathinfo($path, PATHINFO_EXTENSION);

		if($extension !== '') {
			$resource->setFormat($extension);
		}

		self::sendBinary($resource->getImagesBlob(), $path);

	}

	public static function sendBinary(string $data, string $path): void {
		self::write($path, fn(string $absolutePath) => file_put_contents($absolutePath, $data) !== FALSE);
	}

	public static function saveMetadata(string $path, array $metadata): void {

		// La marque et le modèle de l'appareil viennent de l'image, qui ne les écrit pas toujours en UTF-8
		self::sendBinary(json_encode($metadata, JSON_INVALID_UTF8_SUBSTITUTE), $path.'.txt');

	}

	/**
	 * Une source absente n'est pas une écriture ratée : `ServerLib::copy()` copie tous les formats d'un type, et un format
	 * donné au type après coup peut manquer aux images déjà déposées. Rien ne s'écrit, et le journal garde le chemin.
	 */
	public static function copy(string $fileFrom, string $fileTo): void {

		$absolutePathFrom = self::getFileName($fileFrom);

		if(is_file($absolutePathFrom) === FALSE) {
			trigger_error('Missing file '.$fileFrom.' is not copied', E_USER_WARNING);
			return;
		}

		self::write($fileTo, fn(string $absolutePath) => copy($absolutePathFrom, $absolutePath));

	}

	/**
	 * Écrit à côté du fichier, dans le même dossier, puis le remplace d'un seul geste. Un disque plein ou un dossier fermé
	 * lève : le fichier déjà là reste entier, et rien ne reste de l'écriture commencée.
	 *
	 * @param \Closure $write Écrit au chemin reçu, et rend TRUE quand le contenu y est en entier
	 */
	private static function write(string $path, \Closure $write): void {

		$absolutePath = self::getFileName($path);
		$directory = dirname($absolutePath);

		// Un autre envoi peut créer le même dossier après le contrôle : mkdir() refuse alors, et le dossier est là
		if(
			is_dir($directory) === FALSE and
			mkdir($directory, 0777, TRUE) === FALSE and
			is_dir($directory) === FALSE
		) {
			throw new \Exception('Cannot create directory '.dirname($path));
		}

		$temporaryPath = $directory.'/.'.bin2hex(random_bytes(8)).'-'.basename($absolutePath);

		try {

			if($write($temporaryPath) === FALSE) {
				throw new \Exception('Cannot write file '.$path);
			}

			// Le fichier remplacé donne ses droits à celui qui prend sa place
			if(is_file($absolutePath)) {
				chmod($temporaryPath, fileperms($absolutePath) & 0777);
			}

			self::track($absolutePath);

			if(rename($temporaryPath, $absolutePath) === FALSE) {
				throw new \Exception('Cannot replace file '.$path);
			}

		} finally {

			if(is_file($temporaryPath)) {
				unlink($temporaryPath);
			}

		}

	}

	/**
	 * Un fichier vide ou coupé se lit comme une image sans métadonnées.
	 */
	public static function getMetadata(string $path): array {

		$content = file_get_contents(self::getFileName($path.'.txt'));

		if($content !== FALSE) {
			return json_decode($content, TRUE) ?? [];
		} else {
			return [];
		}

	}

	public static function delete(string $filePath) {

		$absolutePath = self::getFileName($filePath);

		if(is_file($absolutePath) === FALSE) {
			return;
		}

		unlink($absolutePath);

	}

	public static function getFileName(string $file): string {
		return self::directory().'/'.$file;
	}

	public static function directory() {

		return StorageSetting::$basePath;

	}

}

?>

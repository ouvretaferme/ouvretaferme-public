<?php
namespace storage;

/**
 * Une écriture que le disque refuse ou coupe lève, et laisse le fichier déjà là comme il était.
 *
 * Chaque cas écrit dans un dossier temporaire à lui, jamais dans le stockage de la dev. Le disque plein est joué par
 * `WriteFailureDisk` : il ne remplit rien, et il refuse aussi à root, à qui un dossier fermé en 0555 reste ouvert et sous
 * qui les tests tournent en Docker.
 *
 * Lancement : dev/test package=storage file=WriteFailure
 */
class WriteFailureTest extends \Test {

	/** Plus long que les 8 192 octets d'un tampon de flux, avec ce qu'une écriture en mode texte abîmerait */
	const LINE = "%PDF\0\r\n\xFF";
	const LINES = 5000;

	private string $basePath = '';
	private string $directory = '';

	public function setUp(): void {

		$this->basePath = StorageSetting::$basePath;
		$this->directory = sys_get_temp_dir().'/otf-test-write-failure-'.bin2hex(random_bytes(8));

		mkdir($this->directory, 0700);

		StorageSetting::$basePath = $this->directory;

	}

	public function tearDown(): void {

		DriverLib::stopTracking(delete: FALSE);
		WriteFailureDisk::remove();

		StorageSetting::$basePath = $this->basePath;

		remove_tree($this->directory);

	}

	public function testEachWriteIsReadBackInFull(): void {

		foreach($this->getWrites() as $name => [$suffix, $write]) {

			$path = 'neuf/'.$name.$suffix;

			$write($path);
			$write($path);

			$this->assertEquals([$name.$suffix], $this->getFiles('neuf'), $name.'() écrit et réécrit son fichier, et aucun autre');

			$file = $this->directory.'/'.$path;

			match($name) {
				'sendResource' => $this->assertEquals(['red'], $this->getColors($file)),
				'sendSequence' => $this->assertEquals(['red', 'blue'], $this->getColors($file)),
				'saveMetadata' => $this->assertEquals(['width' => 300, 'crop' => NULL], DriverLib::getMetadata(substr($path, 0, -strlen('.txt')))),
				'sendBinary', 'copy' => $this->assertTrue(file_get_contents($file) === $this->getContent(), $name.'() rend les octets reçus'),
			};

			unlink($file);

		}

	}

	/** L'extension vient du hash du média : une image déposée dans un autre format se convertit au sien. */
	public function testAnImageIsWrittenInTheFormatOfItsExtension(): void {

		DriverLib::sendResource($this->getImage('png', ['red']), 'image/seule.jpg');
		$this->assertEquals(IMAGETYPE_JPEG, exif_imagetype($this->directory.'/image/seule.jpg'));

		DriverLib::sendSequence($this->getImage('gif', ['red', 'blue']), 'image/suite.webp');
		$this->assertEquals(IMAGETYPE_WEBP, exif_imagetype($this->directory.'/image/suite.webp'));

	}

	/** Un type qui ne garde pas les animations les reçoit entières, et n'en écrit qu'une image. */
	public function testAnAnimationSentAsOneImageKeepsOne(): void {

		DriverLib::sendResource($this->getImage('gif', ['red', 'blue']), 'image/aplatie.gif');

		$this->assertEquals(1, count($this->getColors($this->directory.'/image/aplatie.gif')));

	}

	public function testATruncatedWriteRaisesAndKeepsTheFormerFile(): void {

		$this->expectWarning('file_put_contents(');

		$this->useDisk();

		foreach($this->getWrites() as $name => [$suffix, $write]) {

			$path = 'essai/'.$name.$suffix;
			$file = $this->directory.'/'.$path;

			$write($path);
			$length = strlen(file_get_contents($file));

			// Il manque un seul octet, le dernier
			WriteFailureDisk::$capacity = $length - 1;

			file_put_contents($file, 'l\'ancien document');

			$this->assertEquals('Cannot write file '.$path, $this->raise(fn() => $write($path)), $name.'() réécrit un fichier sur un disque plein');
			$this->assertEquals('l\'ancien document', file_get_contents($file), $name.'() a abîmé le fichier déjà là');
			$this->assertEquals([$name.$suffix], $this->getFiles('essai'), $name.'() laisse un fichier d\'essai');

			unlink($file);

			$this->assertEquals('Cannot write file '.$path, $this->raise(fn() => $write($path)), $name.'() écrit un fichier neuf sur un disque plein');
			$this->assertEquals([], $this->getFiles('essai'), $name.'() laisse un fichier incomplet');

			WriteFailureDisk::$capacity = NULL;

			$write($path);
			$this->assertEquals($length, strlen(file_get_contents($file)), 'le même envoi passe une fois la place revenue');

			unlink($file);

		}

	}

	public function testARefusedDirectoryRaises(): void {

		$this->expectWarning('mkdir(): ');

		// Un fichier porte déjà le nom du dossier
		file_put_contents($this->directory.'/pris', 'un fichier');

		foreach($this->getWrites() as $name => [$suffix, $write]) {
			$this->assertEquals('Cannot create directory pris', $this->raise(fn() => $write('pris/'.$name.$suffix)), $name.'()');
		}

		$this->assertEquals('un fichier', file_get_contents($this->directory.'/pris'));

	}

	public function testAClosedDirectoryRaises(): void {

		$this->expectWarning('file_put_contents(');
		$this->expectWarning('copy(');

		mkdir($this->directory.'/ferme');

		$this->useDisk();
		WriteFailureDisk::$openRefused = TRUE;

		foreach($this->getWrites() as $name => [$suffix, $write]) {
			$this->assertEquals('Cannot write file ferme/'.$name.$suffix, $this->raise(fn() => $write('ferme/'.$name.$suffix)), $name.'()');
		}

		$this->assertEquals([], $this->getFiles('ferme'));

	}

	/** Le contenu est en entier sur le disque, mais ne peut pas prendre la place de l'ancien. */
	public function testARefusedReplacementRaisesAndKeepsTheFormerFile(): void {

		$this->useDisk();

		foreach($this->getWrites() as $name => [$suffix, $write]) {

			$path = 'essai/'.$name.$suffix;

			$write($path);
			file_put_contents($this->directory.'/'.$path, 'l\'ancien document');

			WriteFailureDisk::$renameRefused = TRUE;
			$this->assertEquals('Cannot replace file '.$path, $this->raise(fn() => $write($path)), $name.'()');
			WriteFailureDisk::$renameRefused = FALSE;

			$this->assertEquals('l\'ancien document', file_get_contents($this->directory.'/'.$path), $name.'() a abîmé le fichier déjà là');
			$this->assertEquals([$name.$suffix], $this->getFiles('essai'), $name.'() laisse un fichier d\'essai');

			unlink($this->directory.'/'.$path);

		}

	}

	/** Un format donné au type après coup peut manquer aux images déjà déposées : les dupliquer reste possible. */
	public function testACopyWithoutItsSourceWritesNothing(): void {

		$this->expectWarning('Missing file essai/absent.pdf is not copied');

		mkdir($this->directory.'/essai');
		file_put_contents($this->directory.'/essai/ancien.pdf', 'l\'ancien document');

		DriverLib::copy('essai/absent.pdf', 'essai/neuf.pdf');
		DriverLib::copy('essai/absent.pdf', 'essai/ancien.pdf');

		$this->assertEquals(['ancien.pdf'], $this->getFiles('essai'));
		$this->assertEquals('l\'ancien document', file_get_contents($this->directory.'/essai/ancien.pdf'));

	}

	/** Un appareil qui écrit sa marque en latin1 ne fait pas perdre les dimensions et le recadrage de l'image. */
	public function testAMisencodedMetadataKeepsTheOthers(): void {

		DriverLib::saveMetadata('essai/photo.jpg', ['make' => "Op\xE9ra", 'width' => 300, 'crop' => ['top' => 12.5]]);

		$this->assertEquals(['make' => "Op\u{FFFD}ra", 'width' => 300, 'crop' => ['top' => 12.5]], DriverLib::getMetadata('essai/photo.jpg'));

	}

	public function testAnUnreadableMetadataReadsAsNone(): void {

		mkdir($this->directory.'/essai');

		foreach(['', '{"make":"Op'] as $content) {

			file_put_contents($this->directory.'/essai/photo.jpg.txt', $content);

			$this->assertEquals([], DriverLib::getMetadata('essai/photo.jpg'));

		}

	}

	/** Deux premiers envois d'un même type : le second trouve le dossier que le premier vient de créer. */
	public function testADirectoryCreatedMeanwhileIsUsed(): void {

		$this->useDisk();
		WriteFailureDisk::$directoryTaken = TRUE;

		DriverLib::sendBinary($this->getContent(), 'course/document.pdf');

		$this->assertTrue(file_get_contents($this->directory.'/course/document.pdf') === $this->getContent());

	}

	/** Le serveur web lit le fichier sous un autre compte : des droits plus fermés, ceux de `tempnam()`, le cacheraient. */
	public function testTheRightsAreThoseOfAnyFile(): void {

		foreach($this->getWrites() as $name => [$suffix, $write]) {

			$path = 'droits/'.$name.$suffix;
			$umask = umask(0027);

			try {

				$write($path);
				$this->assertEquals('640', $this->getRights($path), $name.'() : un fichier neuf suit le masque du processus');

				chmod($this->directory.'/'.$path, 0604);

				$write($path);
				$this->assertEquals('604', $this->getRights($path), $name.'() : un fichier réécrit garde ses droits');

			} finally {
				umask($umask);
			}

		}

		$this->assertEquals('750', $this->getRights('droits'));

	}

	/** Le fichier qui porte ensuite ce nom est celui d'un autre : la transaction annulée ne doit pas l'emporter. */
	public function testAFailedWriteIsNotTracked(): void {

		$this->expectWarning('file_put_contents(');

		$this->useDisk();

		DriverLib::startTracking(fn() => TRUE);
		DriverLib::sendBinary($this->getContent(), 'essai/suivi.pdf');

		WriteFailureDisk::$capacity = 10;
		$this->assertEquals('Cannot write file essai/rate.pdf', $this->raise(fn() => DriverLib::sendBinary($this->getContent(), 'essai/rate.pdf')));
		WriteFailureDisk::$capacity = NULL;

		file_put_contents($this->directory.'/essai/rate.pdf', 'le document d\'un autre');

		$this->assertEquals(['rate.pdf', 'suivi.pdf'], $this->getFiles('essai'), 'témoin : les deux sont là');

		DriverLib::stopTracking(delete: TRUE);

		$this->assertEquals(['rate.pdf'], $this->getFiles('essai'));

	}

	/**
	 * Les écritures du pilote, par méthode : la fin du nom de leur fichier, et le geste qui écrit au chemin reçu.
	 *
	 * @return array<string, array{0: string, 1: \Closure}>
	 */
	private function getWrites(): array {

		$image = $this->getImage('png', ['red']);
		$sequence = $this->getImage('gif', ['red', 'blue']);

		file_put_contents($this->directory.'/source.pdf', $this->getContent());

		return [
			'sendResource' => ['.png', fn(string $path) => DriverLib::sendResource($image, $path)],
			'sendSequence' => ['.gif', fn(string $path) => DriverLib::sendSequence($sequence, $path)],
			'sendBinary' => ['.pdf', fn(string $path) => DriverLib::sendBinary($this->getContent(), $path)],
			'saveMetadata' => ['.jpg.txt', fn(string $path) => DriverLib::saveMetadata(substr($path, 0, -strlen('.txt')), ['width' => 300, 'crop' => NULL])],
			'copy' => ['.pdf', fn(string $path) => DriverLib::copy('source.pdf', $path)],
		];

	}

	private function getContent(): string {
		return str_repeat(self::LINE, self::LINES);
	}

	/** Une image par couleur, dans un seul objet. */
	private function getImage(string $format, array $colors): \Imagick {

		$image = new \Imagick();

		foreach($colors as $color) {
			$image->newImage(20, 20, new \ImagickPixel($color), $format);
		}

		return $image;

	}

	/** La couleur de chaque image d'un fichier. */
	private function getColors(string $file): array {

		$colors = [];

		foreach(new \Imagick($file) as $image) {

			$color = $image->getImagePixelColor(5, 5)->getColor();

			$colors[] = ($color['r'] > $color['b']) ? 'red' : 'blue';

		}

		return $colors;

	}

	private function useDisk(): void {
		StorageSetting::$basePath = WriteFailureDisk::add($this->directory);
	}

	/** Ce que porte un dossier du stockage, fichiers cachés compris. */
	private function getFiles(string $directory): array {
		return array_values(array_diff(scandir($this->directory.'/'.$directory), ['.', '..']));
	}

	private function getRights(string $path): string {

		clearstatcache();

		return decoct(fileperms($this->directory.'/'.$path) & 0777);

	}

	private function raise(\Closure $gesture): string {

		try {
			$gesture();
		} catch(\Exception $e) {
			return $e->getMessage();
		}

		return '';

	}

}

/**
 * Un disque qui manque de place ou qui refuse : un protocole de flux de PHP, dont les fichiers sont ceux d'un dossier donné.
 * Ses méthodes portent les noms que PHP appelle.
 */
class WriteFailureDisk {

	const PROTOCOL = 'otf-write-failure';

	/** Les octets que le disque prend par fichier, NULL quand il les prend tous */
	public static ?int $capacity = NULL;

	public static bool $openRefused = FALSE;
	public static bool $renameRefused = FALSE;

	/** Un autre processus crée le dossier juste avant celui qui le demande */
	public static bool $directoryTaken = FALSE;

	private static string $directory = '';

	/** Posé par PHP */
	public $context;

	private $stream;
	private int $length = 0;

	/**
	 * Rend le chemin du disque, dont la racine est `$directory`.
	 */
	public static function add(string $directory): string {

		self::$directory = $directory;

		stream_wrapper_register(self::PROTOCOL, self::class);

		return self::PROTOCOL.'://disque';

	}

	public static function remove(): void {

		if(in_array(self::PROTOCOL, stream_get_wrappers())) {
			stream_wrapper_unregister(self::PROTOCOL);
		}

		self::$capacity = NULL;
		self::$openRefused = FALSE;
		self::$renameRefused = FALSE;
		self::$directoryTaken = FALSE;

	}

	private static function getPath(string $path): string {
		return self::$directory.substr($path, strlen(self::PROTOCOL.'://disque'));
	}

	public function stream_open(string $path, string $mode): bool {

		if(self::$openRefused and str_starts_with($mode, 'r') === FALSE) {
			return FALSE;
		}

		$this->stream = fopen(self::getPath($path), $mode);

		return ($this->stream !== FALSE);

	}

	public function stream_write(string $data): int {

		if(self::$capacity !== NULL) {
			$data = substr($data, 0, self::$capacity - $this->length);
		}

		$length = fwrite($this->stream, $data);
		$this->length += $length;

		return $length;

	}

	public function stream_read(int $length): string|false {
		return fread($this->stream, $length);
	}

	public function stream_eof(): bool {
		return feof($this->stream);
	}

	public function stream_stat(): array|false {
		return fstat($this->stream);
	}

	/** Sans elle, PHP tient tout envoi pour raté */
	public function stream_flush(): bool {
		return fflush($this->stream);
	}

	public function stream_close(): void {
		fclose($this->stream);
	}

	public function stream_metadata(string $path, int $option, mixed $value): bool {
		return ($option === STREAM_META_ACCESS and chmod(self::getPath($path), $value));
	}

	public function url_stat(string $path): array|false {

		$file = self::getPath($path);

		clearstatcache();

		return file_exists($file) ? stat($file) : FALSE;

	}

	public function mkdir(string $path, int $mode, int $options): bool {

		mkdir(self::getPath($path), $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0);

		return (self::$directoryTaken === FALSE);

	}

	public function rename(string $from, string $to): bool {
		return (self::$renameRefused === FALSE and rename(self::getPath($from), self::getPath($to)));
	}

	public function unlink(string $path): bool {
		return unlink(self::getPath($path));
	}

}
?>

<?php
namespace proof;

/**
 * E-3 : une photo reçue par e-mail est réduite sur le serveur comme le navigateur la réduit au dépôt
 * (`MainDrop.reduce()`, R-04b, éprouvé par `ReduceDeposit.t.php`), et une photo qui n'a rien à gagner
 * ressort octet pour octet.
 *
 * Une image allongée, longue capture ou ticket déroulé, garde son petit côté jusqu'à `PHOTO_SIDE`, et n'est
 * réduite au-delà que pour tenir sous le poids que le serveur stocke. Une photo de 48 mégapixels est réduite,
 * en JPEG comme en HEIC, et une image qu'Imagick n'a pas la place d'ouvrir ne prend pas celle des suivantes.
 * Un PNG réécrit, recompressé ou réduit, ne porte aucune date, et celui qu'Imagick a déjà daté n'est pas recompressé.
 *
 * Les images sont tirées par Imagick dans le test : aucune base n'est lue.
 *
 * Lancement : dev/test package=proof file=ReducePhoto
 */
class ReducePhotoTest extends \Test {

	/** Des images allongées dont le petit côté tient déjà sous `PHOTO_SIDE`. */
	const LONG_KEPT = [[1200, 6000], [6000, 1200], [1290, 2796], [ProofSetting::PHOTO_SIDE, 5000]];

	/** Largeur, hauteur, et ce qu'elles deviennent : deux photos ordinaires, en 4:3 et en 16:9, puis des images allongées. */
	const REDUCED = [
		[3000, 4000, [1875, 2500]],
		[4032, 2268, [2500, 1406]],
		[1401, 5000, [1400, 4996]],
		[2000, 6000, [1400, 4200]],
		[6000, 2000, [4200, 1400]],
	];

	public function testALargePhotoIsReducedInItsType(): void {

		$jpeg = self::getImage(3000, 2000, 'jpeg');
		$reduced = FileLib::reducePhoto($jpeg);

		$this->assertEquals(Proof::JPEG, FileLib::detectType($reduced), 'un JPEG reste un JPEG');
		$this->assertEquals([ProofSetting::PHOTO_SIZE, 1667], self::getSize($reduced), 'le grand côté passe à la taille de lecture, les proportions gardées');
		$this->assertEquals($reduced, FileLib::reducePhoto($reduced), 'une photo déjà réduite ressort telle quelle, pour qu\'un doublon reste un doublon');

		$png = self::getImage(2000, 3000, 'png');
		$reduced = FileLib::reducePhoto($png);

		$this->assertEquals(Proof::PNG, FileLib::detectType($reduced), 'un PNG léger reste un PNG');
		$this->assertEquals([1667, ProofSetting::PHOTO_SIZE], self::getSize($reduced), 'le grand côté d\'un PNG en hauteur passe à la taille de lecture');

	}

	public function testASmallPhotoIsKept(): void {

		foreach(['jpeg', 'png'] as $format) {
			$content = self::getImage(1200, 800, $format);
			$this->assertEquals($content, FileLib::reducePhoto($content), 'un '.$format.' sous la taille de lecture ressort octet pour octet');
		}

		$content = self::getImage(ProofSetting::PHOTO_SIZE, 1000, 'jpeg');
		$this->assertEquals($content, FileLib::reducePhoto($content), 'un grand côté égal à la taille de lecture n\'est pas réduit');

	}

	/** Chaque attendu est écrit, et `ReduceDeposit.t.php` attend les mêmes du navigateur. */
	public function testALongImageKeepsItsShortSide(): void {

		foreach(['jpeg', 'png'] as $format) {

			foreach(self::LONG_KEPT as [$width, $height]) {
				$content = self::getImage($width, $height, $format);
				$this->assertTrue($content === FileLib::reducePhoto($content), 'un '.$format.' de '.$width.' x '.$height.' ressort octet pour octet');
			}

			foreach(self::REDUCED as [$width, $height, $expected]) {
				$reduced = FileLib::reducePhoto(self::getImage($width, $height, $format));
				$this->assertEquals($expected, self::getSize($reduced), 'un '.$format.' de '.$width.' x '.$height);
				$this->assertTrue($reduced === FileLib::reducePhoto($reduced), 'et, réduit, il ressort ensuite tel quel');
			}

		}

	}

	public function testALongImageTooHeavyIsReducedUntilItFits(): void {

		$images = [
			'un JPEG de 1400 x 4000' => [self::getNoise(1400, 4000, 'jpeg'), 1400],
			'un PNG de 1400 x 4000' => [self::getNoise(1400, 4000), 1400],
		];

		foreach($images as $what => [$content, $side]) {

			$this->assertTrue(strlen($content) > ProofSetting::MAX_SIZE, $what.' : décor, il dépasse la borne : '.strlen($content).' octets');

			$reduced = FileLib::reducePhoto($content);
			[$width, $height] = self::getSize($reduced);

			$this->assertEquals(Proof::JPEG, FileLib::detectType($reduced), $what.' : rendu en JPEG');
			$this->assertTrue(strlen($reduced) <= ProofSetting::MAX_SIZE, $what.' : il tient sous la borne : '.strlen($reduced).' octets');
			$this->assertTrue($width > 1000 and $height > ProofSetting::PHOTO_SIZE, $what.' : sans être ramené à une bande : '.$width.' x '.$height);
			$this->assertTrue(abs($height / $width - 4000 / 1400) < 0.01, $what.' : ses proportions gardées');

		}

	}

	/** Une trame de deux couleurs pèse peu, et beaucoup plus une fois réduite, ses points mêlés en milliers de couleurs. */
	public function testAPngThatGrowsBecomesAJpeg(): void {

		foreach([[3000, 4000, [1875, 2500]], [2000, 7000, [1400, 4900]]] as [$width, $height, $expected]) {

			$what = 'un PNG de '.$width.' x '.$height;

			$png = ProofFixtureTest::getDitheredPng($width, $height);
			$this->assertTrue(strlen($png) < ProofSetting::MAX_SIZE, $what.' : décor, il tient sous la borne : '.strlen($png).' octets');

			$reduced = FileLib::reducePhoto($png);

			$this->assertEquals(Proof::JPEG, FileLib::detectType($reduced), $what.' : réduit, il la dépasserait en PNG');
			$this->assertTrue(strlen($reduced) <= ProofSetting::MAX_SIZE, $what.' : il y tient en JPEG : '.strlen($reduced).' octets');
			$this->assertEquals($expected, self::getSize($reduced), $what.' : à la taille de lecture');

		}

	}

	/** Le plus grand côté permis est celui de la photo : rien ne tient sur une machine qui n'en permet pas plus. */
	public function testA48MegapixelPhotoIsReduced(): void {

		$jpeg = self::getImage(8064, 6048, 'jpeg');
		$heic = file_get_contents(__DIR__.'/heic/uni-48-megapixels.heic');

		$this->assertEquals([8064, 6048], self::getSize($heic), 'décor : le HEIC a 48 mégapixels');

		foreach(['un JPEG' => fn() => FileLib::reducePhoto($jpeg), 'un HEIC' => fn() => FileLib::convertHeif($heic)] as $what => $play) {

			$reduced = ProofFixtureTest::playWithImageLimits($play, 8064);

			$this->assertEquals(Proof::JPEG, FileLib::detectType($reduced), $what.' de 48 mégapixels est rendu en JPEG');
			$this->assertEquals([ProofSetting::PHOTO_SIZE, 1875], self::getSize($reduced), $what.' : à la taille de lecture');

		}

	}

	/**
	 * Imagick a 140 Mio : une image en gris de 2900 x 2900 s'y ouvre une fois, pas deux, et la photo suivante n'y
	 * tient que si la première n'en a rien gardé.
	 */
	public function testAnImageTooLargeToOpenLeavesRoomForTheNext(): void {

		$photo = self::getImage(2600, 2000, 'jpeg');

		$images = [
			'un PNG en gris réduit' => [ProofFixtureTest::getPlainPng(2900, 2900, 0), FileLib::reducePhoto(...)],
			'un JPEG en gris réduit' => [self::getImage(2900, 2900, 'jpeg', isGray: TRUE), FileLib::reducePhoto(...)],
			'un PNG en couleurs recompressé' => [ProofFixtureTest::getPlainPng(2900, 2900, 2), FileLib::optimizePng(...)],
		];

		foreach($images as $what => [$content, $play]) {

			[$treated, $before, $after, $next] = ProofFixtureTest::playWithImageLimits(function() use($content, $play, $photo): array {

				$before = \Imagick::getResource(\Imagick::RESOURCETYPE_DISK);
				$treated = $play($content);

				return [$treated, $before, \Imagick::getResource(\Imagick::RESOURCETYPE_DISK), FileLib::reducePhoto($photo)];

			}, disk: 140 * 1024 * 1024);

			$this->assertTrue($treated === $content, $what.' : décor, il est gardé tel quel, faute de place');
			$this->assertEquals($before, $after, $what.' : rien ne reste retenu');
			$this->assertEquals([ProofSetting::PHOTO_SIZE, 1923], self::getSize($next), $what.' : la photo suivante est réduite');

		}

	}

	/**
	 * L'heure de l'écriture donnerait deux empreintes au même fichier déposé deux fois. Elle se cherche dans les blocs
	 * du PNG : deux écritures de la même seconde sont égales, qu'elles la portent ou non.
	 */
	public function testARewrittenPngCarriesNoDate(): void {

		$png = ProofFixtureTest::getPlainPng(2600, 2000, 2, [
			'tIME' => pack('nC5', 2026, 12, 1, 10, 0, 0),
			'tEXt' => "Author\0Atelier",
		]);

		$this->assertEquals(['IHDR', 'tIME', 'tEXt Author', 'IDAT', 'IEND'], self::getChunks($png), 'décor : le PNG porte une date et un auteur');

		foreach(['recompressé' => FileLib::optimizePng($png), 'réduit' => FileLib::reducePhoto($png)] as $what => $written) {

			$chunks = self::getChunks($written);
			$dates = array_filter($chunks, fn(string $chunk) => ($chunk === 'tIME' or str_starts_with($chunk, 'tEXt date:')));

			$this->assertTrue(in_array('tEXt Author', $chunks, TRUE), $what.', il garde son auteur');
			$this->assertEquals([], array_values($dates), $what.', il ne porte aucune date');

		}

	}

	/** Les premiers PNG stockés portent les dates d'Imagick : retéléchargés puis redéposés, ils restent des doublons. */
	public function testAPngDatedByImagickIsKept(): void {

		$plain = ProofFixtureTest::getPlainPng(1200, 800, 2);
		$this->assertTrue(strlen(FileLib::optimizePng($plain)) < strlen($plain), 'décor : sans date, le PNG rétrécit');

		$images = [
			'le même, daté' => ProofFixtureTest::getPlainPng(1200, 800, 2, ['tEXt' => "date:create\0".'2026-11-02T08:15:00+00:00']),
			'un PNG écrit par Imagick' => self::getImage(1200, 800, 'png'),
		];

		foreach($images as $what => $png) {
			$this->assertTrue(in_array('tEXt date:create', self::getChunks($png), TRUE), $what.' : décor, il porte sa date en clair');
			$this->assertTrue($png === FileLib::optimizePng($png), $what.' : il ressort octet pour octet');
		}

	}

	public function testAHeavyPngBecomesAJpegOnWhite(): void {

		$png = self::getNoise(1800, 1200);
		$this->assertTrue(strlen($png) > ProofSetting::MAX_SIZE, 'le PNG du cas dépasse la borne : '.strlen($png).' octets');

		$reduced = FileLib::reducePhoto($png);

		$this->assertEquals(Proof::JPEG, FileLib::detectType($reduced), 'un PNG plus lourd que la borne passe en JPEG');
		$this->assertTrue(strlen($reduced) <= ProofSetting::MAX_SIZE, 'et tient sous la borne : '.strlen($reduced).' octets');
		$this->assertEquals([1800, 1200], self::getSize($reduced), 'sans être réduit, ses dimensions étant déjà sous la taille de lecture');

		$image = new \Imagick();
		$image->readImageBlob($reduced);
		$pixel = $image->getImagePixelColor(0, 0)->getColor();

		$this->assertTrue(min($pixel['r'], $pixel['g'], $pixel['b']) > 240, 'la transparence passe en blanc, pas en noir : '.json_encode($pixel));

	}

	public function testTheOrientationIsAppliedToThePixels(): void {

		// Imagick n'écrit pas l'orientation d'une image sans profil EXIF : le segment est posé à la main,
		// tel qu'un téléphone l'écrit, avec la seule balise Orientation à 6 (tourné d'un quart à droite)
		$exif = "Exif\0\0"."MM\0*\0\0\0\x08"."\0\x01"."\x01\x12\0\x03\0\0\0\x01\0\x06\0\0"."\0\0\0\0";

		$jpeg = self::getImage(3000, 2000, 'jpeg');
		$jpeg = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

		$reduced = FileLib::reducePhoto($jpeg);

		$this->assertEquals([1667, ProofSetting::PHOTO_SIZE], self::getSize($reduced), 'une photo prise téléphone tourné se lit droite, comme le navigateur la dessine');

	}

	public function testOtherFilesAreKept(): void {

		$png = self::getImage(3000, 2000, 'png');

		$cas = [
			[substr($png, 0, (int)(strlen($png) / 2)), 'un PNG coupé, qu\'Imagick réécrirait entier'],
			['%PDF-1.4'."\n".'%%EOF', 'un PDF'],
			["\xFF\xD8\xFF".str_repeat('x', 100), 'un JPEG illisible'],
			['texte', 'un fichier d\'un autre type'],
		];

		foreach($cas as [$content, $what]) {
			$this->assertEquals($content, FileLib::reducePhoto($content), $what.' ressort tel quel');
		}

	}

	private static function getImage(int $width, int $height, string $format, bool $isGray = FALSE): string {

		$image = new \Imagick();
		$image->newPseudoImage($width, $height, 'gradient:white-navy');

		if($isGray) {
			$image->transformImageColorspace(\Imagick::COLORSPACE_GRAY);
		}

		$image->setImageFormat($format);

		return $image->getImageBlob();

	}

	/** Un bruit ne se compresse pas : le PNG pèse ses pixels. Sa marge, en haut et à gauche, est transparente. */
	private static function getNoise(int $width, int $height, string $format = 'png'): string {

		$noise = new \Imagick();
		$noise->newImage($width - 100, $height - 100, 'rgb(120, 60, 200)');
		$noise->addNoiseImage(\Imagick::NOISE_RANDOM);

		$image = new \Imagick();
		$image->newImage($width, $height, 'transparent');
		$image->compositeImage($noise, \Imagick::COMPOSITE_OVER, 100, 100);
		$image->setImageFormat($format);

		if($format === 'jpeg') {
			$image->setImageCompressionQuality(95);
		}

		return $image->getImageBlob();

	}

	/** Les blocs d'un PNG par leur type, dans l'ordre du fichier, ceux de texte suivis de leur nom. */
	private static function getChunks(string $png): array {

		$chunks = [];

		for($offset = 8; $offset < strlen($png); $offset += 12 + $length) {

			$length = unpack('N', substr($png, $offset, 4))[1];
			$type = substr($png, $offset + 4, 4);

			$chunks[] = ($type === 'tEXt') ? $type.' '.strstr(substr($png, $offset + 8, $length), "\0", TRUE) : $type;

		}

		return $chunks;

	}

	private static function getSize(string $content): array {

		$image = new \Imagick();
		$image->readImageBlob($content);

		return [$image->getImageWidth(), $image->getImageHeight()];

	}

}
?>

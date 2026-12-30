<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Un fichier déposé dont l'enregistrement échoue ne reste pas sur le disque : la feuille signée d'une date, la pièce
 * jointe d'une leçon et le PDF des certificats VIVEA. `send()` écrit le fichier avant la ligne qui le cite, et
 * l'annulation retire les lignes sans toucher au disque : chaque dépôt le retire donc après son annulation, par
 * `MediaLib::deleteUnsaved()`. Aucune purge ne le rattraperait, `CleanLib` ne voyant que les lignes `media`.
 *
 * Le pilote des médias est remplacé le temps d'une méthode par un pilote qui note chaque fichier écrit, et qui lève
 * une fois le fichier demandé écrit. Les fichiers gardés partent avec la transaction du test.
 *
 * Lancement : dev/test package=learning file=UnsavedFile
 */
class UnsavedFileTest extends LearningDateFixtureTest {

	private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

	const REFUSED = 'Enregistrement refusé (test)';
	const WRITE_FAILED = 'Écriture interrompue (test)';

	private \storage\DriverLib $driverInitial;

	public function setUp(): void {

		parent::setUp();

		$this->driverInitial = \media\MediaSetting::$mediaDriver;

		\media\MediaSetting::$mediaDriver = new class extends \storage\DriverLib {

			public static array $written = [];
			public static ?int $failAt = NULL;
			public static ?\Closure $onWritten = NULL;

			public static function sendBinary(string $data, string $path): void {

				parent::sendBinary($data, $path);

				self::$written[] = self::getFileName($path);

				if(count(self::$written) === self::$failAt) {
					throw new \Exception(UnsavedFileTest::WRITE_FAILED);
				}

				if(self::$onWritten !== NULL) {
					(self::$onWritten)();
				}

			}

		};

		$this->recordFrom();

	}

	public function tearDown(): void {

		\media\MediaSetting::$mediaDriver = $this->driverInitial;

		parent::tearDown();

	}

	public function testSheet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->moveDate($this->createDate($eCourse, 2), -2);

		$this->assertUnsaved(
			'learning-date-sheet',
			fn() => DateSheetLib::upload($this->getRefused(new DateSheet(['date' => $eDate, 'course' => $eDate['course'], 'name' => 'Feuille'])), self::PDF)
		);
		$this->assertEquals(0, DateSheetLib::countByDate($eDate), 'aucune feuille sur la date');

		$this->recordFrom();
		DateSheetLib::upload(new DateSheet(['date' => $eDate, 'course' => $eDate['course'], 'name' => 'Feuille']), self::PDF);

		$this->assertEquals([1, 1], [DateSheetLib::countByDate($eDate), count($this->getLeft())], 'une feuille enregistrée garde son fichier');

	}

	/** Un rappel d'après-commit qui lève fait lever `commit()` sur une feuille enregistrée : son fichier est gardé. */
	public function testSheetCommitted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->moveDate($this->createDate($eCourse, 2), -2);

		$this->recordFrom(onWritten: fn() => DateSheet::model()->afterCommit(NULL, fn() => throw new \Exception(self::REFUSED)));

		$error = NULL;

		try {
			DateSheetLib::upload(new DateSheet(['date' => $eDate, 'course' => $eDate['course'], 'name' => 'Feuille']), self::PDF);
		} catch(\Exception $exception) {
			$error = $exception->getMessage();
		}

		$this->assertEquals(self::REFUSED, $error, 'décor : le rappel lève après le commit');
		$this->assertEquals([1, 1], [DateSheetLib::countByDate($eDate), count($this->getLeft())], 'la feuille enregistrée garde son fichier');

	}

	public function testAttachment(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eLesson = $this->createLesson($this->createChapter($eCourse, 'zzTest pièces'), 'zzTest leçon à pièce', 10);

		$this->assertUnsaved(
			'learning-attachment',
			fn() => AttachmentLib::upload($this->getRefused(new Attachment(['lesson' => $eLesson, 'course' => $eCourse, 'name' => 'Plan'])), self::PDF)
		);
		$this->assertEquals(0, Attachment::model()->whereLesson($eLesson)->count(), 'aucune pièce sur la leçon');

		$this->recordFrom();
		AttachmentLib::upload(new Attachment(['lesson' => $eLesson, 'course' => $eCourse, 'name' => 'Plan']), self::PDF);

		$this->assertEquals([1, 1], [Attachment::model()->whereLesson($eLesson)->count(), count($this->getLeft())], 'une pièce enregistrée garde son fichier');

	}

	/**
	 * Un dépôt de certificats écrit le PDF entier puis un fichier par page : le dernier échoue, et tous partent. Le
	 * dépôt d'avant, que le nouveau efface dans la même transaction, est gardé avec ses fichiers.
	 */
	public function testCertificates(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->moveDate($this->createDate($eCourse, 2), -2);

		DateCertificateLib::upload(DateLib::getById($eDate['id']), 'premier', $this->getVivea());

		$filesFirst = $this->getLeft();
		$hashFirst = DateLib::getById($eDate['id'])['certificateHash'];

		$this->assertEquals(3, count($filesFirst), 'un dépôt enregistré garde le PDF entier et ses deux pages');

		$this->assertUnsaved(
			'learning-date-certificate',
			fn() => DateCertificateLib::upload(DateLib::getById($eDate['id']), 'second', $this->getVivea()),
			failAt: 3
		);

		\media\MediaLib::deleteFilesPending();

		$this->assertEquals($filesFirst, array_values(array_filter($filesFirst, is_file(...))), 'les fichiers du premier dépôt sont gardés');
		$this->assertEquals([$hashFirst, 2], [DateLib::getById($eDate['id'])['certificateHash'], DateCertificateLib::getByDate($eDate)->count()], 'et la date le cite encore, avec ses deux pages');

	}

	/**
	 * Joue `$upload`, dont l'enregistrement échoue, et vérifie que rien n'en reste. Un nombre `$failAt` fait échouer le
	 * dépôt à l'écriture de ce fichier, NULL le laisse échouer sur l'élément que rend `getRefused()`.
	 */
	private function assertUnsaved(string $type, \Closure $upload, ?int $failAt = NULL): void {

		$medias = \media\Media::model()->whereType($type)->count();

		$this->recordFrom($failAt);

		$error = NULL;

		try {
			$upload();
		} catch(\Exception $exception) {
			$error = $exception->getMessage();
		}

		$this->assertEquals($failAt === NULL ? self::REFUSED : self::WRITE_FAILED, $error, 'l\'erreur remonte');
		$this->assertEquals($failAt ?? 1, count(\media\MediaSetting::$mediaDriver::$written), 'décor : l\'échec suit l\'écriture sur le disque');
		$this->assertEquals([], $this->getLeft(), 'aucun fichier ne reste sur le disque');
		$this->assertEquals($medias, \media\Media::model()->whereType($type)->count(), 'aucune ligne media');
		$this->assertFalse(\media\Media::model()->inCallerTransaction(), 'aucune transaction ne reste ouverte');

	}

	/**
	 * L'élément dont l'insertion échoue : elle lui donne son identifiant, et il lève alors, le fichier déjà écrit.
	 */
	private function getRefused(DateSheet|Attachment $e): DateSheet|Attachment {

		if($e instanceof DateSheet) {

			return new class($e->getArrayCopy()) extends DateSheet {

				public function offsetSet(mixed $key, mixed $value): void {

					if($key === 'id') {
						throw new \Exception(UnsavedFileTest::REFUSED);
					}

					DateSheet::offsetSet($key, $value);

				}

			};

		}

		return new class($e->getArrayCopy()) extends Attachment {

			public function offsetSet(mixed $key, mixed $value): void {

				if($key === 'id') {
					throw new \Exception(UnsavedFileTest::REFUSED);
				}

				Attachment::offsetSet($key, $value);

			}

		};

	}

	/** Note les fichiers à partir d'ici, joue `$onWritten` après chacun, et fait échouer l'écriture de celui de rang `$failAt`. */
	private function recordFrom(?int $failAt = NULL, ?\Closure $onWritten = NULL): void {
		\media\MediaSetting::$mediaDriver::$written = [];
		\media\MediaSetting::$mediaDriver::$failAt = $failAt;
		\media\MediaSetting::$mediaDriver::$onWritten = $onWritten;
	}

	/** Les fichiers notés qui sont encore sur le disque. */
	private function getLeft(): array {
		return array_values(array_filter(\media\MediaSetting::$mediaDriver::$written, is_file(...)));
	}

	/**
	 * Un PDF de la forme de celui de VIVEA, à trois pages : le récapitulatif, puis un certificat par stagiaire. Sans
	 * table des positions, que Ghostscript refait.
	 */
	private function getVivea(): string {

		$pages = [
			['CERTIFICATS DE REALISATION FORMATION R000/2026/0000', 'EXEMPLE Alix', 'MODELE Camille'],
			['CERTIFICAT DE REALISATION FORMATION R000/2026/0000', 'Madame EXEMPLE Alix a r\351alis\351 2h00 de formation'],
			['CERTIFICAT DE REALISATION FORMATION R000/2026/0000', 'Monsieur MODELE Camille a r\351alis\351 2h00 de formation'],
		];

		$pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n";
		$pdf .= "2 0 obj << /Type /Pages /Kids [10 0 R 20 0 R 30 0 R] /Count 3 >> endobj\n";
		$pdf .= "3 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >> endobj\n";

		foreach($pages as $index => $lines) {

			$number = ($index + 1) * 10;
			$stream = 'BT /F1 11 Tf 50 780 Td 14 TL ('.implode(') Tj T* (', $lines).') Tj ET';

			$pdf .= $number.' 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($number + 1)." 0 R >> endobj\n";
			$pdf .= ($number + 1).' 0 obj << /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream endobj\n";

		}

		return $pdf."trailer << /Size 32 /Root 1 0 R >>\n%%EOF\n";

	}

}
?>

<?php
namespace learning;

require_once __DIR__.'/LearningNetworkFixture.t.php';

/**
 * L'image d'un bloc de leçon (`block-item`) se lit avec la leçon, et seulement par qui la lit : le vhost media ne
 * sert pas son dossier, et son adresse est celle de la route `/bloc/image/{hash}`, qui demande le droit à la leçon
 * (`BlockOwnerLib::canReadMedia()`). Avant, l'adresse publique du stockage ouvrait l'image d'une formation réservée
 * à ses inscrits à qui la tenait.
 *
 * Le décor est celui de `LearningNetworkFixture.t.php` : une formation en ligne publiée du réseau G3, que le lecteur
 * fictif ne lit qu'une fois inscrit, et que le compte `USER_ADMIN`, conseiller du réseau, écrit. L'image est déposée
 * par `BlockLib::putMedia()`, comme par l'API, et ses fichiers se retirent du disque de dev à la fin de chaque test.
 *
 * Lancement : dev/test package=learning file=BlockMediaRead
 */
class BlockMediaReadTest extends LearningNetworkFixtureTest {

	private array $hashes = [];

	public function tearDown(): void {

		$ui = new \media\BlockItemUi();

		foreach($this->hashes as $hash) {

			\media\MediaSetting::$mediaDriver->delete($ui->getBasenameByHash($hash));

			foreach(array_keys(\media\MediaSetting::$types['block-item']['imageFormat']) as $size) {
				\media\MediaSetting::$mediaDriver->delete($ui->getBasenameByHash($hash, $size));
			}

		}

		$this->hashes = [];

		\media\BlockItemUi::$access = NULL;

		parent::tearDown();

	}

	/**
	 * Une leçon publiée du réseau, avec une étape illustrée : rend la leçon, son module et le hash de l'image.
	 *
	 * @return array{0: Lesson, 1: Chapter, 2: string}
	 */
	private function seedImage(): array {

		$eCourse = $this->seed();

		$this->setOnlineConfirm(\structure\Community::IMMEDIATE);

		$eChapter = $this->createChapter($eCourse, 'zzTest module illustré');
		$eLesson = $this->createLessonWritten($eChapter, 'zzTest leçon illustrée', 10);

		$eBlockItem = \block\Block::model()
			->select(\block\Block::getSelection())
			->whereOwner(BlockOwnerLib::LESSON)
			->whereReference($eLesson['id'])
			->whereParent('!=', NULL)
			->get();

		$image = new \Imagick();
		$image->newImage(600, 400, new \ImagickPixel('#30a060'));
		$image->setImageFormat('jpeg');

		$file = tempnam(sys_get_temp_dir(), 'block-item');
		file_put_contents($file, $image->getImageBlob());

		$image->clear();

		try {
			\block\BlockLib::putMedia($eBlockItem, $file);
		} finally {
			unlink($file);
		}

		$hash = \block\Block::model()->select('media')->whereId($eBlockItem['id'])->getValue('media');

		$this->assertTrue($hash !== NULL, 'l\'étape porte son image');

		$this->hashes[] = substr((string)$hash, 0, 20);

		return [$this->getLesson($eLesson['id']), $eChapter, substr((string)$hash, 0, 20)];

	}

	/**
	 * L'action levée par la route de l'image, sous le compte en ligne.
	 */
	private function read(string $hash, array $input = []): string {
		return $this->executePage('bloc/image/'.$hash, $input, 'GET')[0];
	}

	public function testUrlIsTheRoute(): void {

		$hash = str_repeat('a', 19).'j';

		$url = new \media\BlockItemUi()->getUrlByHash($hash, 'm', 123);

		$this->assertFalse(str_starts_with($url, \media\MediaSetting::getUrl()), 'l\'adresse n\'est pas celle du stockage : '.$url);
		$this->assertEquals(\Lime::getUrl().'/bloc/image/'.$hash.'?size=m&version=123', $url, 'l\'adresse est celle de la route');

		\media\BlockItemUi::$access = str_repeat('f', 30);

		$this->assertEquals(\Lime::getUrl().'/bloc/image/'.$hash.'?access='.str_repeat('f', 30), new \media\BlockItemUi()->getUrlByHash($hash), 'par le lien d\'un module, l\'adresse porte son jeton');

	}

	public function testReadByEnrolled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eLesson, , $hash] = $this->seedImage();

		$this->actAs(new \user\User());

		$this->assertEquals(\NotExistsAction::class, $this->read($hash), 'le visiteur ne lit pas l\'image');

		$this->actAs($this->eUserReader);

		$this->assertEquals(\NotExistsAction::class, $this->read($hash), 'le compte non inscrit ne lit pas l\'image');
		$this->assertEquals(\NotExistsAction::class, $this->read($hash, ['size' => 'm']), 'ni dans un format');

		$this->actAs($this->eUserAdmin);

		$this->enrollReader($eLesson['course']);

		$this->actAs($this->eUserReader);

		$this->assertEquals(\DataAction::class, $this->read($hash), 'inscrit, le compte lit l\'image');
		$this->assertEquals(\DataAction::class, $this->read($hash, ['size' => 'm']), 'et chacun de ses formats');
		$this->assertEquals(\NotExistsAction::class, $this->read($hash, ['size' => 'inconnu']), 'mais pas un format inconnu');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals(\DataAction::class, $this->read($hash), 'le conseiller du réseau, qui écrit la formation, la lit');

	}

	public function testReadByModuleLink(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eChapter, $hash] = $this->seedImage();

		ChapterLib::openLink($eChapter);

		$this->actAs(new \user\User());

		$this->assertEquals(\NotExistsAction::class, $this->read($hash), 'sans le jeton, le visiteur ne lit pas l\'image');
		$this->assertEquals(\NotExistsAction::class, $this->read($hash, ['access' => str_repeat('0', 30)]), 'ni avec un autre jeton');
		$this->assertEquals(\DataAction::class, $this->read($hash, ['access' => $eChapter['token']]), 'avec le jeton du module, il la lit comme la leçon');

		$this->actAs($this->eUserAdmin);

		$eChapterOther = $this->createChapter($this->getCourse($eChapter['course']['id']), 'zzTest autre module');
		ChapterLib::openLink($eChapterOther);

		$this->actAs(new \user\User());

		$this->assertEquals(\NotExistsAction::class, $this->read($hash, ['access' => $eChapterOther['token']]), 'le jeton d\'un autre module de la formation n\'ouvre pas l\'image');

	}

	/**
	 * Repassée en brouillon, la formation ferme ses leçons à l'inscrit et au lien de module
	 * (`Course::acceptRead()`, `Chapter::acceptModule()`), et l'image avec elles. L'équipe qui l'écrit la
	 * lit toujours (`Course::assertWrite()`), et la republication rouvre tout.
	 */
	public function testReadDraft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eLesson, $eChapter, $hash] = $this->seedImage();

		$this->actAs($this->eUserAdmin);

		$this->enrollReader($eLesson['course']);
		ChapterLib::openLink($eChapter);

		$eCourse = $this->getCourse($eLesson['course']['id']);
		$eCourse['status'] = Course::DRAFT;
		CourseLib::update($eCourse, ['status']);

		$this->assertEquals(\DataAction::class, $this->read($hash), 'en brouillon, le conseiller du réseau, qui écrit la formation, lit l\'image');

		$this->actAs($this->eUserReader);

		$this->assertEquals(\NotExistsAction::class, $this->read($hash), 'en brouillon, l\'inscrit ne lit plus l\'image');
		$this->assertEquals(\NotExistsAction::class, $this->read($hash, ['size' => 'm']), 'ni dans un format');

		$this->actAs(new \user\User());

		$this->assertEquals(\NotExistsAction::class, $this->read($hash, ['access' => $eChapter['token']]), 'en brouillon, le jeton du module n\'ouvre plus l\'image');

		$this->actAs($this->eUserAdmin);

		$eCourse['status'] = Course::PUBLISHED;
		CourseLib::update($eCourse, ['status']);

		$this->actAs($this->eUserReader);

		$this->assertEquals(\DataAction::class, $this->read($hash), 'republiée, l\'inscrit relit l\'image');

		$this->actAs(new \user\User());

		$this->assertEquals(\DataAction::class, $this->read($hash, ['access' => $eChapter['token']]), 'et le jeton du module l\'ouvre de nouveau');

	}

}
?>

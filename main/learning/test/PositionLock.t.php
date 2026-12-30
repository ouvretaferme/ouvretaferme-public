<?php
namespace learning;

require_once __DIR__.'/LearningFixture.t.php';

/**
 * La ligne qui tient chaque liste que le learning range à la main, celle que nomme le `getPositionLock()` de son Lib :
 * une leçon tient ses fichiers et ses questions, un module ses leçons, une thématique ses sous-thématiques, un réseau
 * ses questions d'inscription. Les modules d'une formation, les thématiques et les niveaux se tiennent par leurs
 * propres lignes.
 *
 * Un Lib qui en nommerait une autre rangerait encore sa liste, et deux gestes simultanés ne s'attendraient plus. Un
 * verrou ne se voit pas d'un seul processus : chaque cas capture les requêtes du geste (`\Database::capture()`) et
 * cherche la lecture verrouillante avant la première requête sur la liste. Ce que le verrou empêche entre deux
 * connexions est éprouvé par `\util\PositionTest`.
 *
 * Les pages qui rangent les listes d'une formation refusent aussi un texte là où un identifiant est attendu.
 *
 * Lancement : dev/test package=learning file=PositionLock
 */
class PositionLockTest extends LearningFixtureTest {

	public function testListsOfALessonAreHeldByIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eLesson = $this->createLesson($this->createChapter($this->createCourseOfSchool(), 'zzTest module'), 'zzTest leçon', 10);

		$this->assertHeldByParent($eLesson, Attachment::model(), fn() => AttachmentLib::updatePositions($eLesson, []), 'ranger les fichiers');
		$this->assertHeldByParent($eLesson, Question::model(), fn() => QuestionLib::updatePositions($eLesson, []), 'ranger les questions');

	}

	public function testLessonsAreHeldByTheirChapter(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eChapter = $this->createChapter($this->createCourseOfSchool(), 'zzTest module');
		$eLesson = $this->createLesson($eChapter, 'zzTest leçon', 10);

		$this->assertHeldByParent($eChapter, Lesson::model(), fn() => LessonLib::updatePositions($eChapter, [$eLesson['id']]), 'ranger les leçons');

	}

	public function testEnrollmentQuestionsAreHeldByTheirNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructureCommunity = $this->getCommunity(self::COMMUNITY_EDUCATION);
		$ids = EnrollmentQuestionLib::getByCommunity($eStructureCommunity, EnrollmentQuestion::ENROLLMENT)->getIds();

		$this->assertHeldByParent($eStructureCommunity, EnrollmentQuestion::model(), fn() => EnrollmentQuestionLib::updatePositions($eStructureCommunity, EnrollmentQuestion::ENROLLMENT, $ids), 'ranger les questions d\'inscription');

	}

	public function testSubthemesAreHeldByTheirTheme(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eTheme = $this->buildTheme('zzTest thématique');
		ThemeLib::create($eTheme);

		$eSubtheme = $this->buildSubtheme($eTheme, 'zzTest sous-thématique');

		$this->assertHeldByParent($eTheme, Subtheme::model(), fn() => SubthemeLib::create($eSubtheme), 'ajouter une sous-thématique');
		$this->assertHeldByParent($eTheme, Subtheme::model(), fn() => SubthemeLib::updatePositions($eTheme, [$eSubtheme['id']]), 'ranger les sous-thématiques');
		$this->assertHeldByParent($eTheme, Subtheme::model(), fn() => SubthemeLib::delete($eSubtheme), 'supprimer une sous-thématique');

	}

	/** Créer ou modifier un module date la formation en dernier, et la prendre d'abord croiserait leurs verrous. */
	public function testChaptersAreHeldByTheirRows(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->createCourseOfSchool();
		$eChapter = $this->createChapter($eCourse, 'zzTest module');

		$this->assertHeldByRows(Chapter::model(), fn() => ChapterLib::updatePositions($eCourse, [$eChapter['id']]), 'ranger les modules');

	}

	public function testThemesAreHeldByTheirRows(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eTheme = $this->buildTheme('zzTest thématique');
		$eThemeMerged = $this->buildTheme('zzTest thématique fusionnée');
		ThemeLib::create($eThemeMerged);

		$this->assertHeldByRows(Theme::model(), fn() => ThemeLib::create($eTheme), 'ajouter une thématique');

		$ids = ThemeLib::getAll()->getIds();

		$this->assertHeldByRows(Theme::model(), fn() => ThemeLib::updatePositions($ids), 'ranger les thématiques');
		$this->assertHeldByRows(Theme::model(), fn() => ThemeLib::merge($eThemeMerged, $eTheme), 'fusionner deux thématiques');
		$this->assertHeldByRows(Theme::model(), fn() => ThemeLib::delete($eTheme), 'supprimer une thématique');

	}

	public function testLevelsAreHeldByTheirRows(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eLevel = $this->buildLevel('zzTest niveau');
		$eLevelMerged = $this->buildLevel('zzTest niveau fusionné');
		LevelLib::create($eLevelMerged);

		$this->assertHeldByRows(Level::model(), fn() => LevelLib::create($eLevel), 'ajouter un niveau');

		$ids = LevelLib::getAll()->getIds();

		$this->assertHeldByRows(Level::model(), fn() => LevelLib::updatePositions($ids), 'ranger les niveaux');
		$this->assertHeldByRows(Level::model(), fn() => LevelLib::merge($eLevelMerged, $eLevel), 'fusionner deux niveaux');
		$this->assertHeldByRows(Level::model(), fn() => LevelLib::delete($eLevel), 'supprimer un niveau');

	}

	/**
	 * La page passe au Lib l'ordre tel qu'elle l'a lu : `intval()` ferait d'un texte l'identifiant par lequel il commence.
	 * Les questions d'inscription ont ce cas dans `EnrollmentQuestion.t.php`, les thématiques et les niveaux dans
	 * `ThemeAdmin.t.php`.
	 */
	public function testPagesRefuseAText(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->createCourseOfSchool();
		$eChapter = $this->createChapter($eCourse, 'zzTest module');
		$eLesson = $this->createLesson($eChapter, 'zzTest leçon', 10);

		// Écrits sans `build()`, qui contrôlerait un fichier déposé et un énoncé saisi : seuls leurs identifiants servent ici
		$eAttachment = new Attachment(['lesson' => $eLesson, 'course' => $eCourse, 'name' => 'zzTest fichier', 'hash' => str_repeat('0', 20), 'position' => 0]);
		Attachment::model()->insert($eAttachment);

		$eQuestion = new Question(['lesson' => $eLesson, 'statement' => 'zzTest question', 'position' => 0]);
		Question::model()->insert($eQuestion);

		foreach([
			'learning/course:doUpdatePositions' => [['id' => (string)$eCourse['id']], $eChapter['id'], 'Chapter::positionsIncomplete'],
			'learning/lesson:doUpdatePositions' => [['chapter' => (string)$eChapter['id']], $eLesson['id'], 'Lesson::positionsIncomplete'],
			'learning/attachment:doUpdatePositions' => [['lesson' => (string)$eLesson['id']], $eAttachment['id'], 'Attachment::positionsIncomplete'],
			'learning/question:doUpdatePositions' => [['lesson' => (string)$eLesson['id']], $eQuestion['id'], 'Question::positionsIncomplete'],
		] as $path => [$input, $id, $fail]) {

			$this->assertEquals([\FailAction::class, $fail], $this->executePage($path, $input + ['positions' => json_encode([$id.'abc'])]), $path.' refuse un texte');
			$this->assertEquals([\VoidAction::class, NULL], $this->executePage($path, $input + ['positions' => json_encode([$id])]), $path.' accepte le même identifiant en entier');

		}

	}

	/** Le geste est accepté, et la ligne de `$eElementParent` se verrouille avant la première requête sur la liste. */
	private function assertHeldByParent(\Element $eElementParent, \ModuleModel $m, \Closure $run, string $gesture): void {

		$queries = $this->play($run, $gesture);

		$lock = $this->findLock($queries, $eElementParent);
		$first = $this->findFirst($queries, $m);

		$this->assertTrue($lock !== NULL and $first !== NULL and $lock < $first, $gesture.' prend d\'abord la ligne qui tient la liste : '.json_encode(array_slice($queries, 0, 4)));

	}

	/** Le geste est accepté, et la première requête sur la liste la verrouille, sans qu'aucune autre ligne soit prise avant. */
	private function assertHeldByRows(\ModuleModel $m, \Closure $run, string $gesture): void {

		$queries = $this->play($run, $gesture);

		$first = $this->findFirst($queries, $m);

		$this->assertTrue($first !== NULL and $this->findLockOn($queries, $m) === $first and $this->findLockOn($queries) === $first, $gesture.' prend d\'abord les lignes de la liste : '.json_encode(array_slice($queries, 0, 4)));

	}

	private function play(\Closure $run, string $gesture): array {

		$fw = new \FailWatch();

		$queries = \Database::capture($run);

		$this->assertTrue($fw->ok(), $gesture.' est accepté : '.$fw);

		return $queries;

	}

	private function findFirst(array $queries, \ModuleModel $m): ?int {
		return $this->findQuery($queries, fn(string $query) => str_contains($query, '`'.$m->getTable().'`'));
	}

	private function createCourseOfSchool(): Course {

		$this->actAs($this->eUserAdmin);

		return $this->createCourse($this->getCommunity(self::COMMUNITY_EDUCATION), Course::DRAFT, Course::PRIVATE);

	}

	private function buildTheme(string $name): Theme {

		return $this->build(new Theme(), ThemeLib::getPropertiesCreate(), [
			'name' => $name,
			'icon' => Theme::ICONS[0],
			'color' => Theme::COLORS['production'],
		]);

	}

	private function buildSubtheme(Theme $eTheme, string $name): Subtheme {

		return $this->build(new Subtheme(), SubthemeLib::getPropertiesCreate(), [
			'theme' => (string)$eTheme['id'],
			'name' => $name,
		]);

	}

	private function buildLevel(string $name): Level {
		return $this->build(new Level(), LevelLib::getPropertiesCreate(), ['name' => $name]);
	}

	/** L'élément construit comme son panneau le poste, que le cas crée lui-même pour en lire les requêtes. */
	private function build(\Element $e, array $properties, array $input): \Element {

		$fw = new \FailWatch();

		$e->build($properties, $input, new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception($input['name'].' refusé : '.json_encode($fw->get())));

		return $e;

	}

}
?>

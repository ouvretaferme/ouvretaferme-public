<?php
namespace search;

require_once __DIR__.'/../../../main/learning/test/LearningTutorialFixture.t.php';
require_once __DIR__.'/../../structure/test/PageReplayFixture.php';

/**
 * Les ressources d'aide de « Chercher une page » : les leçons des tutoriels et de l'aide, les articles de l'aide à
 * la comptabilité et les questions de la FAQ, telles que la page les lit puis que `SearchUi::find()` les range.
 *
 * Le réseau des tutoriels est celui du décor (`LearningTutorialFixtureTest`), où chaque méthode écrit ses
 * formations, ses leçons et ses questions dans sa transaction. La page se joue sur la ferme du décor que le compte
 * `USER_ADMIN` administre le temps du test.
 *
 * Lancement : dev/test package=search file=SearchResources
 */
class SearchResourcesTest extends \learning\LearningTutorialFixtureTest {

	use \structure\PageReplayFixture;

	/** Ce que la dernière page jouée par `search()` a préparé */
	private \stdClass $data;

	private ?int $courseArticlesInitial;
	private ?int $courseBuildInitial;
	private array $articlesInitial;

	public function setUp(): void {

		parent::setUp();

		$this->courseArticlesInitial = \learning\LearningSetting::$courseArticles;
		$this->courseBuildInitial = \search\SearchSetting::$courseBuild;
		$this->articlesInitial = \learning\LearningSetting::$articles;

	}

	public function tearDown(): void {

		\learning\LearningSetting::$courseArticles = $this->courseArticlesInitial;
		\search\SearchSetting::$courseBuild = $this->courseBuildInitial;
		\learning\LearningSetting::$articles = $this->articlesInitial;

		parent::tearDown();

	}

	/**
	 * Ne sortent que les leçons écrites des formations publiées en ligne du réseau des tutoriels, et les questions
	 * publiées de sa FAQ : ni brouillon, ni leçon vide, ni formation d'un autre réseau, ni question en brouillon.
	 */
	public function testOnlyWhatAPublicPageShows(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$eChapter = $this->createChapter($eCourse, 'zzTest module');
		$eLessonWritten = $this->createLessonWritten($eChapter, 'zzressource écrite', 3);
		$this->createLesson($eChapter, 'zzressource vide', 3);

		$eCourseDraft = $this->createCourse($this->eStructureTutorial, \learning\Course::DRAFT, \learning\Course::PRIVATE);
		$this->createLessonWritten($this->createChapter($eCourseDraft, 'zzTest module'), 'zzressource du brouillon', 3);

		$eCourseOther = $this->createCourse($this->getCommunity(self::COMMUNITY_EDUCATION), \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$this->createLessonWritten($this->createChapter($eCourseOther, 'zzTest module'), 'zzressource d\'un autre réseau', 3);

		$eFaq = $this->createFaq('zzressource publiée ?', \learning\Faq::PUBLISHED);
		$this->createFaq('zzressource en brouillon ?', \learning\Faq::DRAFT);

		$keys = array_column($this->search('zzressource'), 'key');

		$this->assertEquals(['learning-lesson-'.$eLessonWritten['id'], 'learning-faq-'.$eFaq['id']], $this->getResourceKeys($keys), 'la leçon écrite du tutoriel publié et la question publiée, rien d\'autre');

		$this->assertEquals([], \learning\LessonLib::getWrittenTutorial($eCourseOther['community'], \search\SearchSetting::$courseBuild)->getIds(), 'la règle des tutoriels ne rend rien sur un autre réseau, même ouvert aux formations');

	}

	/**
	 * La formation de Construire (`SearchSetting::$courseBuild`) est un tutoriel publié du réseau, mais elle apprend à
	 * écrire un outil sur l'API : ni ses leçons, ni leur texte ne sortent de la recherche d'une structure. Sans
	 * formation désignée, toutes les autres sortent.
	 */
	public function testTheBuildCourseIsNotSearched(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$eLesson = $this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzressource du logiciel', 3);

		$eCourseBuild = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$eChapterBuild = $this->createChapter($eCourseBuild, 'zzTest module');
		$eLessonBuild = $this->createLessonWritten($eChapterBuild, 'zzressource de Construire', 3);
		$eLessonBuildText = $this->createLessonWritten($eChapterBuild, 'zzTest leçon de Construire', 3);
		$this->createBlock($eLessonBuildText, \block\BlockTypeLib::STEPS, \block\BlockTypeLib::NUMBERS, 'avant zzressource dans le texte après');

		\search\SearchSetting::$courseBuild = NULL;

		$keys = $this->getResourceKeys(array_column($this->search('zzressource'), 'key'));
		sort($keys);
		$expected = ['learning-lesson-'.$eLesson['id'], 'learning-lesson-'.$eLessonBuild['id'], 'learning-lesson-'.$eLessonBuildText['id']];
		sort($expected);

		$this->assertEquals($expected, $keys, 'sans formation de Construire désignée, les trois leçons sortent, la dernière par son texte');

		\search\SearchSetting::$courseBuild = $eCourseBuild['id'];

		$this->assertEquals(['learning-lesson-'.$eLesson['id']], $this->getResourceKeys(array_column($this->search('zzressource'), 'key')), 'la formation de Construire ne sort ni par un nom, ni par un texte');
		$this->assertEquals([], array_intersect([$eLessonBuild['id'], $eLessonBuildText['id']], \learning\LessonLib::getWrittenTutorial($this->eStructureTutorial, \search\SearchSetting::$courseBuild)->getIds()), 'la Lib ne la lit pas');

	}

	/**
	 * Sans réseau des tutoriels, ou quand il est fermé aux formations, la page ne lit aucune ressource, comme
	 * `/tutoriels` et `/faq` n'existent pas.
	 */
	public function testAClosedNetworkGivesNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzressource écrite', 3);
		$this->createFaq('zzressource publiée ?', \learning\Faq::PUBLISHED);

		$this->assertEquals(2, count($this->getResourceKeys(array_column($this->search('zzressource'), 'key'))), 'le réseau ouvert rend la leçon et la question');

		$this->setLearning($this->eStructureTutorial, FALSE);

		try {
			$this->assertEquals([], $this->getResourceKeys(array_column($this->search('zzressource'), 'key')), 'le réseau des tutoriels fermé aux formations ne rend rien');
			$this->assertEquals([], \learning\LessonLib::getWrittenTutorial($this->eStructureTutorial, \search\SearchSetting::$courseBuild)->getIds(), 'la Lib ne le lit pas non plus, quel que soit son appelant');
		} finally {
			$this->setLearning($this->eStructureTutorial, TRUE);
		}

		\learning\LearningSetting::$structureTutorial = NULL;

		$this->assertEquals([], $this->getResourceKeys(array_column($this->search('zzressource'), 'key')), 'sans réseau des tutoriels, rien');

	}

	/**
	 * Les noms d'un module et d'une leçon, l'objectif d'une leçon, le nom et le résumé d'un article,
	 * une question et le texte d'une leçon sont écrits par des auteurs : ils sortent encodés, et se trouvent par leurs
	 * mots, signes compris.
	 */
	public function testAuthorTextIsEncoded(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$eChapter = $this->createChapter($eCourse, 'zzTest module <s>barré</s> & cie');
		$eLessonNamed = $this->createLessonWritten($eChapter, 'zzbalise <b>gras</b> & co', 3);

		// Écrits sans `build()` : le test veut des signes qu'un formulaire admet aussi, sans rejouer chaque formulaire
		\learning\Course::model()->update($eCourse, ['name' => 'zzTest formation <u>soulignée</u> & co']);
		\learning\Lesson::model()->update($eLessonNamed, ['objective' => 'zzTest objectif <em>appuyé</em> & co']);

		$eCourseArticles = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$eChapterArticle = $this->createChapter($eCourseArticles, 'zzbalise <code>article</code> & co');
		$this->createLessonWritten($eChapterArticle, 'zzTest section', 3);
		\learning\Chapter::model()->update($eChapterArticle, ['summary' => 'zzTest résumé <q>cité</q> & co']);

		\learning\LearningSetting::$courseArticles = $eCourseArticles['id'];
		\learning\LearningSetting::$articles = ['how-to/zztest-balise' => [$eChapterArticle['id'], []]];
		$eLessonText = $this->createLessonWritten($eChapter, 'zzTest leçon muette', 3);
		$this->createBlock($eLessonText, \block\BlockTypeLib::STEPS, \block\BlockTypeLib::NUMBERS, 'avant zzcorpsbalise <img src=x onerror=alert(1)> & après');
		$this->createFaq('zzbalise <i>question</i> & réponse ?', \learning\Faq::PUBLISHED);

		$searchUi = new SearchUi();

		$results = $this->search('zzbalise');
		$this->assertEquals(3, count($this->getResourceKeys(array_column($results, 'key'))), 'la leçon, l\'article et la question se trouvent par leur mot');

		$html = $searchUi->getResults('zzbalise', $results, [], FALSE);
		$this->assertFalse(str_contains($html, '<b>gras</b>'), 'le nom de la leçon ne se rend pas en balises');
		$this->assertTrue(str_contains($html, 'zzbalise &lt;b&gt;gras&lt;/b&gt; &amp; co'), 'le nom de la leçon est encodé');
		$this->assertFalse(str_contains($html, '<i>question</i>'), 'la question ne se rend pas en balises');
		$this->assertTrue(str_contains($html, '&lt;i&gt;question&lt;/i&gt; &amp; réponse'), 'la question est encodée');

		$encoded = [
			'le nom du module' => ['<s>barré</s>', '&lt;s&gt;barré&lt;/s&gt; &amp; cie'],
			'l\'objectif de la leçon' => ['<em>appuyé</em>', '&lt;em&gt;appuyé&lt;/em&gt; &amp; co'],
			'le nom de l\'article' => ['<code>article</code>', '&lt;code&gt;article&lt;/code&gt; &amp; co'],
			'le résumé de l\'article' => ['<q>cité</q>', '&lt;q&gt;cité&lt;/q&gt; &amp; co'],
		];

		$this->assertFalse(str_contains($html, 'soulignée'), 'le nom de la formation ne se rend pas, ni brut ni encodé');

		foreach($encoded as $field => [$raw, $expected]) {
			$this->assertFalse(str_contains($html, $raw), $field.' ne se rend pas en balises');
			$this->assertTrue(str_contains($html, $expected), $field.' est encodé');
		}

		$this->assertEquals(1, count($this->getResourceKeys(array_column($this->search('gras co'), 'key'))), 'les mots d\'un nom encodé se trouvent');

		$results = $this->search('zzcorpsbalise');
		$this->assertEquals(['learning-lesson-'.$eLessonText['id']], $this->getResourceKeys(array_column($results, 'key')), 'la leçon se trouve par son texte');

		$html = $searchUi->getResults('zzcorpsbalise', $results, [], FALSE);
		$this->assertFalse(str_contains($html, '<img src=x'), 'l\'extrait ne se rend pas en balise');
		$this->assertTrue(str_contains($html, '&lt;img src=x onerror=alert(1)&gt; &amp; après'), 'l\'extrait est encodé');

	}

	/**
	 * Une leçon que son nom, son module et son objectif ne trouvent pas sort par son texte à partir de trois lettres,
	 * après toutes les autres, et au plus vingt.
	 */
	public function testTextComesLastAndIsCapped(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$eChapter = $this->createChapter($eCourse, 'zzTest module');

		$eLessonNamed = $this->createLessonWritten($eChapter, 'zzcorps dans le nom', 3);

		$text = [];

		for($position = 0; $position < \learning\LearningSetting::TUTORIAL_SEARCH_TEXT_MAX + 1; $position++) {
			$eLesson = $this->createLessonWritten($eChapter, 'zzTest leçon '.$position, 3);
			$this->createBlock($eLesson, \block\BlockTypeLib::STEPS, \block\BlockTypeLib::NUMBERS, 'le zzcorps de la leçon');
			$text[] = 'learning-lesson-'.$eLesson['id'];
		}

		$results = $this->search('zzcorps');
		$keys = $this->getResourceKeys(array_column($results, 'key'));

		$this->assertEquals('learning-lesson-'.$eLessonNamed['id'], $keys[0], 'le nom passe avant le texte');
		$textFound = array_slice($keys, 1);
		sort($textFound);
		$textExpected = array_slice($text, 0, \learning\LearningSetting::TUTORIAL_SEARCH_TEXT_MAX);
		sort($textExpected);

		// Les vingt sont les premières du module, rangées ensuite par l'alphabet de leur nom comme tout résultat
		$this->assertEquals($textExpected, $textFound, 'vingt leçons par le texte, les premières du module, la vingt-et-unième de côté');
		$this->assertEquals(SearchUi::RANK_TEXT, SearchUi::getRank(end($results), SearchUi::getWords('zzcorps')), 'au rang du texte');

		$this->assertEquals([], \learning\LessonLib::getExcerpts(\learning\LessonLib::getWrittenTutorial($this->eStructureTutorial, \search\SearchSetting::$courseBuild), 'zz'), 'deux lettres ne cherchent pas dans le texte');

	}

	/**
	 * La formation de l'aide à la comptabilité sort une fois, article par article, et non leçon par leçon : par son
	 * nom l'article mène à sa page, par le nom d'une section à cette section, y compris quand les mots se partagent
	 * entre l'article et elle, et par le texte d'une section à cette section.
	 */
	public function testAnArticleComesOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$eChapter = $this->createChapter($eCourse, 'zzarticle comptabiliser');
		$this->createLessonWritten($eChapter, 'zzTest première section', 3);
		$eLessonSection = $this->createLessonWritten($eChapter, 'zzTest section zzamortir', 3);
		$eLessonText = $this->createLessonWritten($eChapter, 'zzTest section muette', 3);
		$this->createBlock($eLessonText, \block\BlockTypeLib::STEPS, \block\BlockTypeLib::NUMBERS, 'le zzcorpsarticle de la section');

		\learning\LearningSetting::$courseArticles = $eCourse['id'];
		\learning\LearningSetting::$articles = ['how-to/zztest-article' => [$eChapter['id'], ['zztest-amortir' => $eLessonSection['id'], 'zztest-muette' => $eLessonText['id']]]];

		$results = $this->getResources($this->search('zzarticle'));

		$this->assertEquals(['learning-article-'.$eChapter['id']], array_column($results, 'key'), 'un seul résultat pour l\'article, aucun pour ses leçons');
		$this->assertEquals('/articles/how-to/zztest-article', $results[0]['url'], 'qui mène à la page de l\'article');

		$results = $this->getResources($this->search('zzamortir'));

		$this->assertEquals(['learning-article-'.$eChapter['id']], array_column($results, 'key'), 'le nom d\'une section trouve l\'article');
		$this->assertEquals('/articles/how-to/zztest-article#zztest-amortir', $results[0]['url'], 'et mène à la section');

		$results = $this->getResources($this->search('zzarticle zzamortir'));

		$this->assertEquals(['learning-article-'.$eChapter['id']], array_column($results, 'key'), 'un mot de l\'article et un mot d\'une section trouvent l\'article');
		$this->assertEquals('/articles/how-to/zztest-article#zztest-amortir', $results[0]['url'], 'et mènent à la section');

		$results = $this->getResources($this->search('zzcorpsarticle'));

		$this->assertEquals(['learning-article-'.$eChapter['id']], array_column($results, 'key'), 'le texte d\'une section trouve l\'article');
		$this->assertEquals('/articles/how-to/zztest-article#zztest-muette', $results[0]['url'], 'et mène à cette section');
		$this->assertTrue($results[0]['text'], 'au rang du texte');

	}

	/**
	 * L'icône d'une leçon prend la couleur de sa phase, et celle de la marque sans phase ou sous une phase neutre, sans
	 * couleur : la pastille existe toujours.
	 */
	public function testALessonAlwaysHasATint(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);

		$ePhaseNeutral = $this->createPhase($eCourse, NULL);
		$ePhaseColored = $this->createPhase($eCourse, \learning\Phase::PRODUCTION);

		$eChapterNeutral = $this->createChapter($eCourse, 'zzTest module neutre');
		$eChapterColored = $this->createChapter($eCourse, 'zzTest module coloré');
		$eChapterWithout = $this->createChapter($eCourse, 'zzTest module sans phase');

		// Rattachés sans `build()` : la phase se choisit dans le formulaire du module, que le test ne rejoue pas
		\learning\Chapter::model()->update($eChapterNeutral, ['phase' => $ePhaseNeutral]);
		\learning\Chapter::model()->update($eChapterColored, ['phase' => $ePhaseColored]);

		$sections = [
			$this->createLessonWritten($eChapterNeutral, 'zzteinte neutre', 3)['id'] => 'brand',
			$this->createLessonWritten($eChapterColored, 'zzteinte colorée', 3)['id'] => \learning\Phase::PRODUCTION,
			$this->createLessonWritten($eChapterWithout, 'zzteinte sans phase', 3)['id'] => 'brand',
		];

		$found = [];

		foreach($this->getResources($this->search('zzteinte')) as $entry) {
			$found[(int)substr($entry['key'], strlen('learning-lesson-'))] = $entry['section'];
		}

		ksort($found);
		ksort($sections);

		$this->assertEquals($sections, $found, 'chaque leçon a sa teinte');

	}

	/**
	 * Le chemin d'une leçon est son module seul : le nom de la formation ne s'y montre pas, et ses mots ne trouvent
	 * pas la leçon.
	 */
	public function testALessonPathIsItsModule(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);

		// Nommée sans `build()` : le test veut un mot de formation que rien d'autre ne porte
		\learning\Course::model()->update($eCourse, ['name' => 'zzformation, pas à pas']);

		$eLesson = $this->createLessonWritten($this->createChapter($eCourse, 'zzTest module du chemin'), 'zzchemin de la leçon', 3);

		$results = $this->getResources($this->search('zzchemin'));

		$this->assertEquals(['learning-lesson-'.$eLesson['id']], array_column($results, 'key'), 'la leçon se trouve par son nom');
		$this->assertEquals('zzTest module du chemin', $results[0]['path'], 'et montre son module seul');

		$this->assertEquals([], $this->getResources($this->search('zzformation')), 'un mot de la formation ne la trouve pas');

	}

	/**
	 * Un texte sans lettre ni chiffre ne trouve rien : la page ne lit alors ni leçon, ni question, ni texte.
	 */
	public function testATextWithoutWordReadsNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzressource écrite', 3);

		$this->search('zzressource');
		$this->assertTrue($this->data->cLesson->notEmpty(), 'un mot lit les leçons');

		$this->search('%%% ---');
		$this->assertEquals([0, 0, []], [$this->data->cLesson->count(), $this->data->cFaq->count(), $this->data->excerpts], 'un texte sans mot ne lit rien');

	}

	/**
	 * Une leçon qui présente une fonctionnalité en bêta sort avec l'état que `/tutoriels` lui donne pour ce compte :
	 * en bêta pour le membre de la ferme F1, à qui `base/structure/test/FeatureFixture.php` l'ouvre, et pour lui seul.
	 */
	public function testAFeatureLessonCarriesItsStatus(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		require_once __DIR__.'/../../structure/test/FeatureFixture.php';

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$eLesson = $this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzfonction en bêta', 3);

		$observersInitial = \Package::getObservers();

		$observers = $observersInitial;
		$observers['lib']['structure']['getFeatures'] = ['featureFixture'];
		$observers['ui']['structure']['getFeatureLabels'] = ['featureFixture'];

		\Package::setObservers($observers);

		try {

			// Posé sans `build()`, qui n'admet la clé que sur une leçon de tutoriel déjà relue : la clé vient de la liste
			// déclarée, c'est tout ce que la propriété vérifie
			\learning\Lesson::model()->update($eLesson, ['feature' => \featureFixture\StructureObserverLib::BETA]);

			// Un membre que le décor pose, comme dans `TutorialFeatureTest::testStatus()`
			$eUserMember = \user\User::model()
				->select(\user\User::getSelection())
				->whereEmail('decor.f1.admin@example.org')
				->get();

			if($this->assertDecorPresent($eUserMember->notEmpty(), 'le membre de F1 que le décor pose') === FALSE) {
				return;
			}

			$this->actAs($eUserMember);

			$results = $this->getResources($this->search('zzfonction', \structure\FixtureLib::F1));

			$this->assertEquals([\featureFixture\StructureObserverLib::BETA], array_column($results, 'feature'), 'la leçon garde sa clé');
			$this->assertEquals([\structure\FeatureLib::BETA], array_column($results, 'featureStatus'), 'et sort en bêta pour le membre de F1');

		} finally {
			\Package::setObservers($observersInitial);
		}

	}

	/**
	 * Lire les ressources ne touche aucune base de structure.
	 */
	public function testNoStructureDatabaseIsRead(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, \learning\Course::PUBLISHED, \learning\Course::PRIVATE);
		$this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzressource écrite', 3);

		$cLesson = new \Collection();

		$queries = \Database::capture(function() use(&$cLesson): void {
			$cLesson = \learning\LessonLib::getWrittenTutorial(\learning\CourseLib::getTutorialCommunity(), \search\SearchSetting::$courseBuild);
			\learning\LessonLib::fillFeature($cLesson);
			\learning\FaqLib::getPublishedQuestionsByCommunity(\learning\CourseLib::getTutorialCommunity());
			\learning\LessonLib::getExcerpts($cLesson, 'zzressource');
		});

		$this->assertTrue($cLesson->notEmpty(), 'les leçons sont lues');

		// Le témoin : la même lecture trouve la base commune, que les leçons lisent
		$this->assertTrue($this->findQuery($queries, fn(string $query) => str_contains($query, '`'.\learning\Lesson::model()->getDatabase().'`.`'.\learning\Lesson::model()->getTable().'`')) !== NULL, 'la capture porte la lecture des leçons');

		$rank = $this->findQuery($queries, fn(string $query) => preg_match('/structure_[0-9]+`/', $query) === 1);
		$this->assertEquals(NULL, $rank, 'aucune base de structure n\'est lue'.($rank === NULL ? '' : ' : '.$queries[$rank]));

	}

	/**
	 * Les ressources trouvées, sans les écrans.
	 */
	private function getResources(array $results): array {
		return array_values(array_filter($results, fn(array $entry) => $entry['resource']));
	}

	private function getResourceKeys(array $keys): array {
		return array_values(array_filter($keys, fn(string $key) => str_starts_with($key, 'learning-')));
	}

	/**
	 * La page jouée sur une ferme du décor avec ce texte, puis ses entrées rangées par `SearchUi::find()`.
	 */
	private function search(string $query, int $structureId = self::FARM): array {

		$data = new \stdClass();
		$this->data = $data;

		$thrown = $this->replayPage('search/search', '/ferme/{id}/chercher', 'GET', \user\ConnectionLib::getOnline(), ['id' => (string)$structureId, 'q' => $query], data: $data);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('la page n\'a rendu aucune vue : '.$this->describeThrown($thrown));
		}

		// Le menu lit la structure connectée, sans migration comme `SearchMatchTest::getStructure()`
		if($data->eStructure->hasAccounting()) {
			\structure\StructureLib::connectDatabase($data->eStructure, migrate: FALSE);
		} else {
			\structure\Structure::setConnected($data->eStructure);
		}

		return new SearchUi()->find($data->eStructure, $data->query, $data->cLesson, $data->cFaq, $data->excerpts);

	}

	/**
	 * Le décor bascule la fonctionnalité du réseau par le Lib, sans `build()`, comme `DateAnimateTest::setLearning()` :
	 * la valeur est celle que le test veut, le refus d'éteindre se juge dans `CommunityFeature.t.php`.
	 */
	private function setLearning(\structure\Structure $eStructure, bool $value): void {

		$eFeature = \structure\FeatureLib::readByStructure($eStructure);
		$eFeature['hasCommunityLearning'] = $value;

		\structure\FeatureLib::update($eFeature, ['hasCommunityLearning']);

		\structure\FeatureLib::forgetAll();

	}

	/**
	 * Une phase de la formation, sans couleur quand `$color` est NULL. Posée sans `build()` : le test veut la phase neutre
	 * comme la colorée, et la couleur se choisit dans un formulaire qu'il ne rejoue pas.
	 */
	private function createPhase(\learning\Course $eCourse, ?string $color): \learning\Phase {

		$ePhase = new \learning\Phase([
			'course' => $eCourse,
			'name' => 'zzTest phase',
			'summary' => NULL,
			'color' => $color,
			'position' => 0,
		]);

		\learning\PhaseLib::create($ePhase);

		return $ePhase;

	}

	private function createFaq(string $question, string $status): \learning\Faq {

		$eFaq = new \learning\Faq([
			'community' => $this->eStructureTutorial,
			'cChapter' => \learning\ChapterLib::getByCommunity($this->eStructureTutorial)
		]);

		$fw = new \FailWatch();

		$eFaq->build(['question', 'answer', 'verdict', 'status'], [
			'question' => $question,
			'answer' => '<p>zzTest réponse</p>',
			'verdict' => \learning\Faq::POSSIBLE,
			'status' => $status,
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('question refusée : '.json_encode($fw->get())));

		\learning\FaqLib::create($eFaq);

		return $eFaq;

	}

}
?>

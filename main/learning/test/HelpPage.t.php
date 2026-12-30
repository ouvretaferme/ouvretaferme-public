<?php
namespace learning;

require_once __DIR__.'/LearningTutorialFixture.t.php';

/**
 * L'aide de Ouvretaferme, `/aide` (lot G77a) : la formation du réseau des tutoriels qui porte `help`,
 * ce que la page prépare pour le visiteur, quand elle n'existe pas, et ce que `build()` refuse au
 * drapeau.
 *
 * Le réseau des tutoriels est celui du décor (`LearningTutorialFixtureTest`) ; l'aide se lit sans
 * compte.
 *
 * Lancement : dev/test package=learning file=HelpPage
 */
class HelpPageTest extends LearningTutorialFixtureTest {

	private array $helpSectionsInitial;

	public function setUp(): void {

		parent::setUp();

		$this->helpSectionsInitial = LearningSetting::$helpSections;

	}

	public function tearDown(): void {

		LearningSetting::$helpSections = $this->helpSectionsInitial;

		parent::tearDown();

	}

	/**
	 * Seule la formation publiée qui tient l'aide paraît, avec ses phases, ses modules et ses leçons,
	 * préparés comme le sommaire des tutoriels, et le visiteur sans compte la lit. Les autres
	 * tutoriels n'y sont pas.
	 */
	public function testSummary(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourseTutorial = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$eCourseHelp = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$this->updateHelp($eCourseHelp, TRUE);

		$ePhase = $this->createPhase($eCourseHelp, 'zzTest phase de l\'aide');
		$eChapter = $this->createChapter($eCourseHelp, 'zzTest module de l\'aide');
		$this->setChapterPhase($eChapter, $ePhase);
		$eLesson = $this->createLessonWritten($eChapter, 'zzTest leçon de l\'aide', 3);

		$this->actAs(new \user\User());

		$data = $this->executeView('aide', []);

		$this->assertTrue($data instanceof \stdClass, 'la page répond au visiteur sans compte');
		$this->assertEquals([$eCourseHelp['id']], $data->cCourse->getIds(), 'seule la formation de l\'aide paraît, pas le tutoriel '.$eCourseTutorial['id']);

		$eCourseRead = $data->cCourse->first();

		$this->assertEquals([$ePhase['id']], $eCourseRead['cPhase']->getIds(), 'sa phase');
		$this->assertEquals([$eChapter['id']], $eCourseRead['cPhase'][$ePhase['id']]['cChapter']->getIds(), 'son module, dans sa phase');

		$eChapterRead = $eCourseRead['cPhase'][$ePhase['id']]['cChapter'][$eChapter['id']];

		$this->assertEquals([$eLesson['id']], $eChapterRead['cLesson']->getIds(), 'sa leçon, dans son module');

		$eLessonRead = $eChapterRead['cLesson']->first();


		$this->assertTrue($eLessonRead['written'], 'sa leçon, écrite');
		$this->assertEquals(NULL, $eLessonRead['featureStatus'], 'une leçon sans fonctionnalité n\'a pas de cachet');
		$this->assertEquals($eLesson['id'], $eChapterRead['eLessonFirst']['id'], 'le module mène à sa leçon');
		$this->assertEquals([], $data->faqsByChapter, 'aucune question de la FAQ');

	}

	/**
	 * La couleur d'une phase (lot G77b) descend jusqu'au sommaire de l'aide, et jusqu'à la leçon, qui
	 * la lit par le module de sa phase. Une phase neutre et un module sans phase n'en donnent aucune.
	 */
	public function testColor(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourseHelp = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$this->updateHelp($eCourseHelp, TRUE);

		$ePhaseColored = $this->createPhase($eCourseHelp, 'zzTest phase produire');
		$this->updateColor($ePhaseColored, Phase::PRODUCTION);
		$ePhaseNeutral = $this->createPhase($eCourseHelp, 'zzTest phase neutre');

		$eChapterColored = $this->createChapter($eCourseHelp, 'zzTest module produire');
		$this->setChapterPhase($eChapterColored, $ePhaseColored);
		$eChapterNeutral = $this->createChapter($eCourseHelp, 'zzTest module neutre');
		$this->setChapterPhase($eChapterNeutral, $ePhaseNeutral);
		$eChapterWithout = $this->createChapter($eCourseHelp, 'zzTest module sans phase');

		$eLessonColored = $this->createLessonWritten($eChapterColored, 'zzTest leçon produire', 3);
		$eLessonNeutral = $this->createLessonWritten($eChapterNeutral, 'zzTest leçon neutre', 3);
		$eLessonWithout = $this->createLessonWritten($eChapterWithout, 'zzTest leçon sans phase', 3);

		$this->actAs(new \user\User());

		$data = $this->executeView('aide', []);

		$this->assertTrue($data instanceof \stdClass, 'la page répond');

		$cPhase = $data->cCourse->first()['cPhase'];

		$this->assertEquals([
			$ePhaseColored['id'] => Phase::PRODUCTION,
			$ePhaseNeutral['id'] => NULL,
		], $cPhase->makeArray(fn(Phase $ePhase) => $ePhase['color'], preserveKeys: TRUE), 'chaque phase du sommaire porte sa couleur');

		$this->assertEquals(Phase::PRODUCTION, $this->getLessonPhase($eLessonColored)['color'], 'la leçon lit la couleur de sa phase');
		$this->assertEquals(NULL, $this->getLessonPhase($eLessonNeutral)['color'], 'une leçon d\'une phase neutre n\'en lit aucune');
		$this->assertTrue($this->getLessonPhase($eLessonWithout)->empty(), 'une leçon d\'un module sans phase n\'a pas de phase');

	}

	/**
	 * Sans formation qui tienne l'aide, ou quand elle n'est pas publiée, l'adresse et sa recherche
	 * n'existent pas.
	 */
	public function testNotExists(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);

		$this->actAs(new \user\User());

		$this->assertEquals([\NotExistsAction::class, NULL], $this->executePage('aide', [], 'GET'), 'sans formation d\'aide, la page répond 404');
		$this->assertEquals(\NotExistsAction::class, $this->executeView('learning/help:query', ['query' => 'zzTest'], 'POST'), 'sa recherche répond 404');

		$this->actAs($this->eUserAdmin);

		$eCourseDraft = $this->createCourse($this->eStructureTutorial, Course::DRAFT, Course::PRIVATE);
		$this->updateHelp($eCourseDraft, TRUE);

		$this->actAs(new \user\User());

		$this->assertEquals([\NotExistsAction::class, NULL], $this->executePage('aide', [], 'GET'), 'une aide en brouillon ne s\'ouvre pas');

		LearningSetting::$structureTutorial = NULL;

		$this->assertEquals([\NotExistsAction::class, NULL], $this->executePage('aide', [], 'GET'), 'sans réseau des tutoriels non plus');
		$this->assertEquals(\NotExistsAction::class, $this->executeView('learning/help:query', ['query' => 'zzTest'], 'POST'), 'ni de recherche');

	}

	/**
	 * La recherche de `/aide` ne lit que les leçons de l'aide, et celle de `/tutoriels` jamais elles.
	 */
	public function testSearch(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eLessonTutorial = $this->createLessonWritten($this->createChapter($this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE), 'zzTest module du tutoriel'), 'zzTest zzcherche du tutoriel', 3);

		$eCourseHelp = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$this->updateHelp($eCourseHelp, TRUE);
		$eLessonHelp = $this->createLessonWritten($this->createChapter($eCourseHelp, 'zzTest module de l\'aide'), 'zzTest zzcherche de l\'aide', 3);

		$this->actAs(new \user\User());

		$this->assertEquals([$eLessonHelp['id']], $this->getFound($this->search('learning/help:query', 'zzcherche')), 'l\'aide ne trouve que sa leçon, pas '.$eLessonTutorial['id']);
		$this->assertEquals([$eLessonTutorial['id']], $this->getFound($this->search('learning/tutorial:query', 'zzcherche')), 'les tutoriels ne trouvent que la leur, pas '.$eLessonHelp['id']);

	}

	/**
	 * Une section de l'aide (`/aide/{section}`) ne montre et ne cherche que ses leçons, sous le numéro qu'elles ont
	 * dans toute l'aide. Le titre de la section y mène depuis `/aide`, et chacune de ses leçons y ramène.
	 */
	public function testSection(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourseHelp = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$this->updateHelp($eCourseHelp, TRUE);

		$ePhaseFirst = $this->createPhase($eCourseHelp, 'zzTest première section');
		$ePhaseSecond = $this->createPhase($eCourseHelp, 'zzTest <seconde> section');

		$eChapterFirst = $this->createChapter($eCourseHelp, 'zzTest premier module');
		$this->setChapterPhase($eChapterFirst, $ePhaseFirst);
		$eChapterSecond = $this->createChapter($eCourseHelp, 'zzTest second module');
		$this->setChapterPhase($eChapterSecond, $ePhaseSecond);
		$eChapterWithout = $this->createChapter($eCourseHelp, 'zzTest module sans section');

		$eLessonFirst = $this->createLessonWritten($eChapterFirst, 'zzTest zzcherche première', 3);
		$eLessonSecond = $this->createLessonWritten($eChapterSecond, 'zzTest zzcherche seconde', 3);
		$eLessonUnwritten = $this->createLesson($eChapterSecond, 'zzTest zzcherche pas écrite', 3);
		$eLessonWithout = $this->createLessonWritten($eChapterWithout, 'zzTest zzcherche sans section', 3);

		LearningSetting::$helpSections = ['seconde' => $ePhaseSecond['id']];

		$this->actAs(new \user\User());

		$data = $this->executeView('aide/seconde', []);

		if($this->assertTrue($data instanceof \stdClass, 'la section répond au visiteur sans compte') === FALSE) {
			return;
		}

		$eCourseRead = $data->cCourse->first();

		$this->assertEquals([$eChapterSecond['id']], $eCourseRead['cChapter']->getIds(), 'ses seuls modules');
		$this->assertEquals(2, $eCourseRead['cChapter']->first()['number'], 'son module garde son numéro de toute l\'aide');

		$ui = new HelpUi();

		$h = $ui->getHeroSection($eCourseRead['ePhase'], $data->section).$ui->getSection($eCourseRead, $data->faqsByChapter);

		$this->assertEquals(1, substr_count($h, 'zzTest &lt;seconde&gt; section'), 'le nom de la section se lit une fois, encodé');
		$this->assertTrue(str_contains($h, 'id="module-'.$eChapterSecond['id'].'"'), 'le module porte l\'ancre où ramène sa leçon');
		$this->assertTrue(str_contains($h, 'href="'.LessonUi::url($eLessonSecond).'"'), 'sa leçon se lit');
		$this->assertFalse(str_contains($h, 'href="'.LessonUi::url($eLessonUnwritten).'"'), 'une leçon pas écrite n\'a pas de lien');
		$this->assertFalse(str_contains($h, 'zzcherche première'), 'aucune leçon d\'une autre section');
		$this->assertTrue(str_contains($h, ' util-deck-open '), 'un module seul arrive déplié au téléphone');
		$this->assertTrue(str_contains($h, 'href="/aide"'), 'le retour mène à toute l\'aide');

		$this->assertEquals([$eLessonSecond['id']], $this->getFound($this->search('learning/help:query', 'zzcherche', ['section' => 'seconde'])), 'la recherche ne lit que la section');
		$this->assertEquals([$eLessonFirst['id'], $eLessonSecond['id'], $eLessonWithout['id']], $this->getFound($this->search('learning/help:query', 'zzcherche')), 'celle de l\'aide lit tout');

		$data = $this->executeView('aide', []);

		$summary = $ui->getSummary($data->cCourse, $data->faqsByChapter);

		$this->assertEquals(1, substr_count($summary, '<h2><a href="'), 'seule une section qui a sa page a un titre lié');
		$this->assertTrue(str_contains($summary, '<h2><a href="/aide/seconde">'), 'il mène à elle');

		$this->assertEquals('/aide/seconde#module-'.$eChapterSecond['id'], $this->getBack($eLessonSecond), 'une leçon ramène à sa section');
		$this->assertEquals('/aide#module-'.$eChapterFirst['id'], $this->getBack($eLessonFirst), 'une leçon d\'une section sans page ramène à toute l\'aide');
		$this->assertEquals('/aide#module-'.$eChapterWithout['id'], $this->getBack($eLessonWithout), 'une leçon sans section aussi');

	}

	/**
	 * Une section que la table ne nomme pas, dont la phase est d'une autre formation ou absente, ou sans leçon écrite
	 * n'existe pas, sa recherche non plus, et aucun titre n'y mène.
	 */
	public function testSectionNotExists(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourseHelp = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$this->updateHelp($eCourseHelp, TRUE);
		$eCourseTutorial = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);

		$ePhaseWritten = $this->createPhase($eCourseHelp, 'zzTest section écrite');
		$ePhaseUnwritten = $this->createPhase($eCourseHelp, 'zzTest section pas écrite');
		$ePhaseEmpty = $this->createPhase($eCourseHelp, 'zzTest section vide');
		$ePhaseTutorial = $this->createPhase($eCourseTutorial, 'zzTest phase d\'un tutoriel');

		$create = function(Course $eCourse, Phase $ePhase): Chapter {

			$eChapter = $this->createChapter($eCourse, 'zzTest module de '.$ePhase['name']);
			$this->setChapterPhase($eChapter, $ePhase);

			return $eChapter;

		};

		$this->createLessonWritten($create($eCourseHelp, $ePhaseWritten), 'zzTest leçon écrite', 3);
		$eLessonUnwritten = $this->createLesson($create($eCourseHelp, $ePhaseUnwritten), 'zzTest leçon pas écrite', 3);
		$this->createLessonWritten($create($eCourseTutorial, $ePhaseTutorial), 'zzTest leçon du tutoriel', 3);

		LearningSetting::$helpSections = [
			'ecrite' => $ePhaseWritten['id'],
			'pas-ecrite' => $ePhaseUnwritten['id'],
			'vide' => $ePhaseEmpty['id'],
			'tutoriel' => $ePhaseTutorial['id'],
			'absente' => 999999999,
		];

		$this->actAs(new \user\User());

		$this->assertTrue($this->executeView('aide/ecrite', []) instanceof \stdClass, 'une section écrite existe');

		foreach(['pas-ecrite', 'vide', 'tutoriel', 'absente', 'inconnue', (string)$ePhaseWritten['id']] as $section) {
			$this->assertEquals([\NotExistsAction::class, NULL], $this->executePage('aide/'.$section, [], 'GET'), 'la section '.$section.' répond 404');
			$this->assertEquals(\NotExistsAction::class, $this->executeView('learning/help:query', ['query' => 'zzTest', 'section' => $section], 'POST'), 'sa recherche aussi');
		}

		$data = $this->executeView('aide', []);

		$this->assertEquals(1, substr_count(new HelpUi()->getSummary($data->cCourse, $data->faqsByChapter), '<h2><a href="'), 'aucun titre ne mène à une page qui n\'existe pas');
		$this->assertTrue(str_starts_with($this->getBack($eLessonUnwritten), '/aide#module-'), 'ni le retour d\'une leçon');

		$this->actAs($this->eUserAdmin);
		CourseLib::update($eCourseHelp->merge(['status' => Course::DRAFT]), ['status']);
		$this->actAs(new \user\User());

		$this->assertEquals([\NotExistsAction::class, NULL], $this->executePage('aide/ecrite', [], 'GET'), 'une aide en brouillon n\'ouvre aucune section');

	}

	/**
	 * L'adresse d'une section ne prend pas celle de la formation de comptabilité, et chaque section du réglage a une
	 * adresse qui s'écrit sans encodage.
	 */
	public function testSectionAddresses(): void {

		$this->assertEquals(['learning/help', '/aide/formations-comptabilite'], \Page::resolve('aide/formations-comptabilite', 'GET'), 'la formation de comptabilité garde sa page');
		$this->assertEquals(['learning/help', '/aide'], \Page::resolve('aide', 'GET'), 'toute l\'aide aussi');

		foreach(LearningSetting::HELP_SECTIONS as $section => $phaseId) {
			$this->assertEquals(1, preg_match('/^[a-z]+(-[a-z]+)*$/', $section), 'l\'adresse '.$section);
			$this->assertEquals(['learning/help', '/aide/{section}'], \Page::resolve('aide/'.$section, 'GET'), 'la section '.$section.' a sa page');
		}

		$this->assertEquals(count(LearningSetting::HELP_SECTIONS), count(array_unique(LearningSetting::HELP_SECTIONS)), 'une phase n\'a qu\'une adresse');

	}

	/**
	 * Le drapeau ne se pose que sur une formation en ligne du réseau des tutoriels, et sur une seule :
	 * `build()` refuse la seconde, et l'écriture la refuse encore quand une autre l'a prise entre la
	 * lecture et le verrou. Le retirer est toujours possible.
	 */
	public function testBuild(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourseOther = $this->createCourse($this->getCommunity(self::COMMUNITY_EDUCATION), Course::PUBLISHED, Course::PRIVATE);

		$this->assertEquals(['Course::help.network'], $this->buildHelp($eCourseOther, TRUE), 'hors du réseau des tutoriels, refusé');

		$eCourseRemote = $this->createCourse($this->eStructureTutorial, Course::DRAFT, Course::PRIVATE, type: Course::REMOTE);

		$this->assertEquals(['Course::help.network'], $this->buildHelp($eCourseRemote, TRUE), 'une formation à dates du réseau, refusée');

		$eCourseFirst = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$eCourseSecond = $this->createCourse($this->eStructureTutorial, Course::DRAFT, Course::PRIVATE);

		$this->updateHelp($eCourseFirst, TRUE);

		$this->assertTrue($this->getCourse($eCourseFirst['id'])['help'], 'la première tient l\'aide');
		$this->assertEquals([], $this->buildHelp($eCourseFirst, TRUE), 'la reposer sur elle-même passe');
		$this->assertEquals(['Course::help.unique'], $this->buildHelp($eCourseSecond, TRUE), 'une seconde, même en brouillon, refusée');

		$this->updateHelp($eCourseFirst, FALSE);

		$this->assertFalse($this->getCourse($eCourseFirst['id'])['help'], 'retirée');

		// La seconde passe `build()` seule, puis la première reprend l'aide avant l'écriture : le verrou
		// la voit et refuse.
		$eCourseSecond = $this->getCourse($eCourseSecond['id']);
		$this->assertEquals([], $this->buildHelp($eCourseSecond, TRUE), 'seule, la seconde passe');

		$this->updateHelp($eCourseFirst, TRUE);

		$fw = new \FailWatch();

		CourseLib::update($eCourseSecond, ['help']);

		$this->assertEquals(['Course::help.unique'], array_column($fw->get(), 1), 'l\'écriture rejuge sous verrou et refuse');
		$this->assertFalse($this->getCourse($eCourseSecond['id'])['help'], 'rien n\'est écrit');

	}

	/**
	 * Une leçon de l'aide ramène à l'aide, un tutoriel d'une seule leçon au sommaire des tutoriels,
	 * un tutoriel de plusieurs leçons à sa fiche (`LessonUi::getBack()`).
	 */
	public function testLessonBack(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourseHelp = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$this->updateHelp($eCourseHelp, TRUE);
		$eLessonHelp = $this->createLessonWritten($this->createChapter($eCourseHelp, 'zzTest module de l\'aide'), 'zzTest leçon de l\'aide', 3);

		$eLessonTutorial = $this->createLessonWritten($this->createChapter($this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE), 'zzTest module du tutoriel'), 'zzTest leçon du tutoriel', 3);

		$eChapterLessons = $this->createChapter($this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE), 'zzTest module du tutoriel en deux leçons');
		$eLessonTutorialFirst = $this->createLessonWritten($eChapterLessons, 'zzTest première leçon du tutoriel', 3);
		$this->createLessonWritten($eChapterLessons, 'zzTest seconde leçon du tutoriel', 3);

		$this->actAs(new \user\User());

		$data = $this->executeView('formation/lecon/'.$eLessonHelp['id'], ['id' => $eLessonHelp['id']]);

		$this->assertTrue($data instanceof \stdClass, 'la leçon de l\'aide se lit sans compte');
		$this->assertEquals([TRUE, TRUE], [$data->eCourse['isHelp'], $data->eCourse['isTutorialSingle']], 'elle est de l\'aide, qui passe avant le tutoriel d\'une seule leçon qu\'elle est aussi');

		$data = $this->executeView('formation/lecon/'.$eLessonTutorial['id'], ['id' => $eLessonTutorial['id']]);

		$this->assertEquals([FALSE, TRUE], [$data->eCourse['isHelp'], $data->eCourse['isTutorialSingle']], 'un autre tutoriel n\'est pas de l\'aide, et sa seule leçon ramène au sommaire des tutoriels');

		$data = $this->executeView('formation/lecon/'.$eLessonTutorialFirst['id'], ['id' => $eLessonTutorialFirst['id']]);

		$this->assertEquals([FALSE, FALSE], [$data->eCourse['isHelp'], $data->eCourse['isTutorialSingle']], 'un tutoriel de deux leçons ramène à sa fiche, et non au sommaire des tutoriels');

	}

	private function updateHelp(Course $eCourse, bool $help): void {

		$fw = new \FailWatch();

		$eCourse->build(['help'], ['help' => $help]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('aide refusée : '.json_encode($fw->get())));

		CourseLib::update($eCourse, ['help']);

	}

	/** Les noms des refus levés par `build()`. */
	private function buildHelp(Course $eCourse, bool $help): array {

		$fw = new \FailWatch();

		$eCourse->build(['help'], ['help' => $help]);

		return array_column($fw->get(), 1);

	}

	private function createPhase(Course $eCourse, string $name): Phase {

		$ePhase = new Phase(['course' => $eCourse]);

		$fw = new \FailWatch();

		$ePhase->build(['name'], ['name' => $name], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('phase '.$name.' refusée : '.json_encode($fw->get())));

		PhaseLib::create($ePhase);

		return $ePhase;

	}

	private function updateColor(Phase $ePhase, string $color): void {

		$fw = new \FailWatch();

		$ePhase->build(['color'], ['color' => $color], new \PropertyList('update'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('couleur '.$color.' refusée : '.json_encode($fw->get())));

		PhaseLib::update($ePhase, ['color']);

	}

	private function getLessonPhase(Lesson $eLesson): Phase {

		$data = $this->executeView('formation/lecon/'.$eLesson['id'], []);

		if(is_string($data)) {
			throw new \Exception('leçon '.$eLesson['id'].' non lue : '.$data);
		}

		return $data->eLesson['chapter']['phase'];

	}

	private function setChapterPhase(Chapter $eChapter, Phase $ePhase): void {

		// Posée sans `build()`, qui vérifierait que la phase est de la formation du module
		// (`Chapter::phase.consistent`) : le décor la prend dans cette formation même.
		$eChapter['phase'] = $ePhase;

		ChapterLib::update($eChapter, ['phase']);

	}

	/**
	 * L'adresse où la flèche d'une leçon ramène.
	 */
	private function getBack(Lesson $eLesson): string {

		$data = $this->executeView('formation/lecon/'.$eLesson['id'], ['id' => $eLesson['id']]);

		if(is_string($data)) {
			throw new \Exception('leçon '.$eLesson['id'].' non lue : '.$data);
		}

		preg_match('#href="(/aide[^"]*)"#', new LessonUi()->getHero($data->eLesson, $data->eCourse, $data->cChapter, $data->eChapterModule), $matches);

		return $matches[1] ?? '';

	}

	private function search(string $route, string $query, array $input = []): \stdClass {

		$data = $this->executeView($route, ['query' => $query] + $input, 'POST');

		if(is_string($data)) {
			throw new \Exception('la recherche lève '.$data);
		}

		return $data;

	}

	/**
	 * @return int[] les leçons trouvées par leur nom
	 */
	private function getFound(\stdClass $data): array {

		$found = [];

		foreach($data->cCourse as $eCourse) {
			foreach($eCourse['cChapter'] as $eChapter) {
				foreach($eChapter['cLesson'] as $eLesson) {
					if($eLesson['found']) {
						$found[] = $eLesson['id'];
					}
				}
			}
		}

		return $found;

	}

}
?>

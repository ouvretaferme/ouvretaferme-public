<?php
namespace learning;

require_once __DIR__.'/LearningTutorialFixture.t.php';
require_once __DIR__.'/../../main/test/PhoneFixture.php';
require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Les sommaires des tutoriels et de l'aide au téléphone (`TutorialUi`, `HelpUi`) : les modules qui
 * restent à écrire annoncés une fois, un nom de phase, de formation ou d'univers écrit une fois, un
 * module replié que son chevron ou une ancre déplie, ce qu'il montre alors, les modules que « Précédent »
 * rend dépliés, et une leçon qui ramène à son module. Le sommaire des articles se lit dans
 * `HelpArticlesPage`. La place de chaque élément, et la hauteur où la page revient, se jugent dans Chrome.
 *
 * Le réseau des tutoriels est celui du décor (`LearningTutorialFixtureTest`), et `tearDown()` rend le
 * réglage de la formation de comptabilité.
 *
 * Lancement : dev/test package=learning file=TutorialPhone
 */
class TutorialPhoneTest extends LearningTutorialFixtureTest {

	use \main\PhoneFixture;
	use \util\ScreenNodeFixture;

	private ?int $courseAccountingInitial;

	public function setUp(): void {

		parent::setUp();

		$this->courseAccountingInitial = LearningSetting::$courseAccounting;

	}

	public function tearDown(): void {

		LearningSetting::$courseAccounting = $this->courseAccountingInitial;

		parent::tearDown();

	}

	/**
	 * Les modules qui finissent une phase sans leçon écrite s'annoncent une fois, avant le premier d'entre
	 * eux. Leurs leçons ne redisent pas « Pas encore écrite », et chacun porte « Pas encore écrit », qu'il ne
	 * montre qu'ouvert. Un module à écrire que suit un module écrit fait l'inverse : l'annonce vaudrait aussi
	 * pour le module écrit.
	 */
	public function testSoonIsAnnouncedOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		foreach([
			'tutoriels' => new TutorialUi(),
			'aide' => new HelpUi(),
		] as $path => $ui) {

			$this->actAs($this->eUserAdmin);

			$eCourse = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
			$ePhaseFirst = $this->createPhase($eCourse, 'zzTest première phase');
			$ePhaseSecond = $this->createPhase($eCourse, 'zzTest seconde phase');

			$cChapter = new \Collection([
				'à écrire, suivi d\'un écrit' => $this->createChapterInPhase($eCourse, 'zzTest module 1', $ePhaseFirst),
				'écrit en partie' => $this->createChapterInPhase($eCourse, 'zzTest module 2', $ePhaseFirst),
				'à écrire' => $this->createChapterInPhase($eCourse, 'zzTest module 3', $ePhaseFirst),
				'sans leçon' => $this->createChapterInPhase($eCourse, 'zzTest module 4', $ePhaseFirst),
				'seul de sa phase, à écrire' => $this->createChapterInPhase($eCourse, 'zzTest module 5', $ePhaseSecond),
				'écrit, sans phase' => $this->createChapter($eCourse, 'zzTest module 6'),
			]);

			$this->createLesson($cChapter['à écrire, suivi d\'un écrit'], 'zzTest leçon vide', 3);
			$this->createLessonWritten($cChapter['écrit en partie'], 'zzTest leçon écrite', 3);
			$this->createLesson($cChapter['écrit en partie'], 'zzTest leçon vide', 3);
			$this->createLesson($cChapter['à écrire'], 'zzTest leçon vide', 3);
			$this->createLesson($cChapter['seul de sa phase, à écrire'], 'zzTest leçon vide', 3);
			$this->createLessonWritten($cChapter['écrit, sans phase'], 'zzTest leçon écrite', 3);

			if($path === 'aide') {
				$this->updateHelp($eCourse);
			}

			$document = $this->getServedDocument($this->getSummary($path, $ui));

			$announced = [];

			foreach($document->querySelectorAll('.util-label') as $label) {
				$announced[] = [$this->getPhoneText($label), $label->nextElementSibling?->id ?: $label->nextElementSibling?->querySelector('[id^="module-"]')?->id];
			}

			$this->assertEquals([
				['Pas encore écrits', 'module-'.$cChapter['à écrire']['id']],
				['Pas encore écrits', 'module-'.$cChapter['seul de sa phase, à écrire']['id']],
			], $announced, '/'.$path.' : une annonce par phase, avant le premier de ses derniers modules à écrire');

			$mentions = [];

			foreach($cChapter as $label => $eChapter) {
				preg_match_all('/Pas encore écrite?/u', $this->getPhoneText($document->getElementById('module-'.$eChapter['id'])), $matches);
				$mentions[$label] = $matches[0];
			}

			$this->assertEquals([
				'à écrire, suivi d\'un écrit' => ['Pas encore écrite'],
				'écrit en partie' => ['Pas encore écrite'],
				'à écrire' => ['Pas encore écrit'],
				'sans leçon' => [],
				'seul de sa phase, à écrire' => ['Pas encore écrit'],
				'écrit, sans phase' => [],
			], $mentions, '/'.$path.' : la mention est sur chaque leçon vide, ou sur le module entier quand une annonce le couvre');

		}

	}

	/**
	 * Au téléphone, une phase qui partage son nom avec son seul module laisse le module le dire. Elle le
	 * garde quand elle a un résumé, que sa colonne porte, ou un second module, qu'elle annonce aussi. Au
	 * bureau, les deux se lisent toujours.
	 */
	public function testPhaseNamedAsItsOnlyChapter(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);

		$phases = [
			'même nom' => [$this->createPhase($eCourse, 'zzTest Outils'), ['zzTest Outils']],
			'même nom et un résumé' => [$this->createPhase($eCourse, 'zzTest Planche', summary: 'zzTest résumé'), ['zzTest Planche']],
			'même nom et deux modules' => [$this->createPhase($eCourse, 'zzTest Serre'), ['zzTest Serre', 'zzTest Tunnel']],
			'deux noms' => [$this->createPhase($eCourse, 'zzTest Verger'), ['zzTest Pommier']],
		];

		foreach($phases as [$ePhase, $names]) {
			foreach($names as $name) {
				$this->createLessonWritten($this->createChapterInPhase($eCourse, $name, $ePhase), 'zzTest leçon', 3);
			}
		}

		$html = $this->getSummary('tutoriels', new TutorialUi());

		$getNames = fn(\Dom\HTMLDocument $document) => array_map(fn(array $phase) => $this->getHeadings($document, '#phase-'.$phase[0]['id']), $phases);

		$both = [
			'même nom et un résumé' => ['zzTest Planche', 'zzTest Planche'],
			'même nom et deux modules' => ['zzTest Serre', 'zzTest Serre', 'zzTest Tunnel'],
			'deux noms' => ['zzTest Verger', 'zzTest Pommier'],
		];

		$this->assertEquals(['même nom' => ['zzTest Outils']] + $both, $getNames($this->getPhoneDocument($html)), 'au téléphone, le nom partagé s\'écrit une fois');
		$this->assertEquals(['même nom' => ['zzTest Outils', 'zzTest Outils']] + $both, $getNames($this->getServedDocument($html)), 'au bureau, la phase et son module le portent');

	}

	/**
	 * Quand plusieurs formations se suivent, chacune s'annonce par son nom, sauf au téléphone celle qui
	 * redirait le titre de la page.
	 */
	public function testCourseNamedAsThePage(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		foreach(['Prendre en main Ouvretaferme, pas à pas', 'zzTest autre formation'] as $name) {

			$eCourse = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
			$eCourse['name'] = $name;
			CourseLib::update($eCourse, ['name']);

			$this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzTest leçon', 3);

		}

		$html = $this->getSummary('tutoriels', new TutorialUi());

		$this->assertEquals(['zzTest module', 'zzTest autre formation', 'zzTest module'], $this->getHeadings($this->getPhoneDocument($html)), 'au téléphone, la formation au nom de la page ne le redit pas');
		$this->assertEquals(['Prendre en main Ouvretaferme, pas à pas', 'zzTest module', 'zzTest autre formation', 'zzTest module'], $this->getHeadings($this->getServedDocument($html)), 'au bureau, les deux s\'annoncent');

	}

	/**
	 * Dans l'aide, une phase qui porte le nom de son univers ne l'écrit qu'une fois au téléphone, et une
	 * formation sans phase laisse chaque module dire le sien.
	 */
	public function testHelpNamesAreWrittenOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourseHelp = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);
		$this->updateHelp($eCourseHelp);

		$phases = [
			$this->createPhase($eCourseHelp, 'Comptabilité', color: Phase::ACCOUNTING),
			$this->createPhase($eCourseHelp, 'zzTest Tenir ses comptes', color: Phase::ACCOUNTING),
		];

		foreach($phases as $ePhase) {
			$this->createLessonWritten($this->createChapterInPhase($eCourseHelp, 'zzTest module', $ePhase), 'zzTest leçon', 3);
		}

		$html = $this->getSummary('aide', new HelpUi());

		$getUniverses = fn(\Dom\HTMLDocument $document) => array_map(fn(Phase $ePhase) => substr_count($this->getPhoneText($document->getElementById('phase-'.$ePhase['id'])), 'Comptabilité'), $phases);

		$this->assertEquals([1, 1], $getUniverses($this->getPhoneDocument($html)), 'au téléphone, l\'univers s\'écrit une fois, par la phase qui porte son nom ou par sa pastille');
		$this->assertEquals([2, 1], $getUniverses($this->getServedDocument($html)), 'au bureau, la pastille reste');

		$this->actAs($this->eUserAdmin);

		$eCourseAccounting = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);

		foreach(['zzTest premier module', 'zzTest second module'] as $name) {
			$this->createLessonWritten($this->createChapter($eCourseAccounting, $name), 'zzTest leçon', 3);
		}

		LearningSetting::$courseAccounting = $eCourseAccounting['id'];

		$html = $this->getSummary('aide/formations-comptabilite', new HelpUi());

		$this->assertEquals(['zzTest premier module', 'zzTest second module'], $this->getHeadings($this->getPhoneDocument($html)), 'au téléphone, chaque module d\'une formation sans phase dit son nom une fois');
		$this->assertEquals(['zzTest premier module', 'zzTest premier module', 'zzTest second module', 'zzTest second module'], $this->getHeadings($this->getServedDocument($html)), 'au bureau, sa bande le porte aussi');

	}

	/**
	 * Un module arrive replié, son chevron le déplie puis le referme, sans toucher aux autres. Un module
	 * sans leçon n'a rien à déplier. Le pli ne vaut qu'au téléphone : sans `util-deck-fold-sm-down`, les
	 * leçons d'un module replié seraient cachées au bureau, qui n'a pas de chevron.
	 */
	public function testChapterUnfoldsUnderTheFinger(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$html, $eChapterFirst, $eChapterSecond, $eChapterEmpty] = $this->createSummary();

		[$first, $second] = ['module-'.$eChapterFirst['id'], 'module-'.$eChapterSecond['id']];

		$document = $this->getServedDocument($html);

		$this->assertTrue($document->getElementById('module-'.$eChapterEmpty['id']) !== NULL, 'le module sans leçon est au sommaire');

		foreach(['.util-deck-fold' => 'une liste de leçons', '.util-deck-chevron' => 'un chevron', '.util-deck-fold-sm-down' => 'un pli réservé au téléphone'] as $selector => $label) {
			$this->assertEquals([$first, $second], array_map(fn(\Dom\Element $node) => $node->closest('[id^="module-"]')->id, iterator_to_array($document->querySelectorAll('[id^="module-"]'.($selector === '.util-deck-fold-sm-down' ? '' : ' ').$selector))), 'les deux modules qui ont une leçon ont '.$label.', et eux seuls');
		}

		$this->assertEquals([[], [$first], [$first, $second], [$second]], $this->playSummary($html, '
			open(screens.summary);
			const states = [getUnfolded()];
			["'.$first.'", "'.$second.'", "'.$first.'"].forEach(id => {
				click(get("#"+ id +" .util-deck-chevron"));
				states.push(getUnfolded());
			});
			return states;
		'), 'replié à l\'arrivée, puis déplié et refermé par son chevron');

	}

	/**
	 * L'ancre d'un module, celle de la FAQ et du retour d'une leçon, le déplie à l'arrivée, seul. Une
	 * autre ancre ne déplie rien.
	 */
	public function testAnchorUnfoldsItsChapter(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$html, $eChapterFirst, $eChapterSecond] = $this->createSummary();

		$this->assertEquals([['module-'.$eChapterSecond['id']], ['module-'.$eChapterFirst['id']], [], [], []], $this->playSummary($html, '
			return ["#module-'.$eChapterSecond['id'].'", "#module-'.$eChapterFirst['id'].'", "#module-999999999", "#phase-'.$eChapterSecond['id'].'", ""].map(hash => {
				window.location.hash = hash;
				open(screens.summary);
				return getUnfolded();
			});
		'), 'le module de l\'ancre se déplie, et aucun pour un module inconnu, une phase ou une adresse sans ancre');

	}

	/**
	 * Déplié au téléphone, un module dit sa durée, le nombre de ses leçons et ses questions de la FAQ. À
	 * écrire, il n'a pas de durée et le dit à sa place. Au bureau, où tous se montrent, seul le module que
	 * l'adresse désigne porte cette mention : l'annonce de la liste vaut pour les autres. Le numéro devant
	 * son nom est celui du téléphone : au bureau, la pastille de l'étape le porte déjà.
	 */
	public function testUnfoldedChapterTellsWhatItHolds(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);

		$eChapterWritten = $this->createChapter($eCourse, 'zzTest module écrit');
		$this->createLessonWritten($eChapterWritten, 'zzTest première leçon', 3);
		$this->createLessonWritten($eChapterWritten, 'zzTest seconde leçon', 4);

		$eChapterSoon = $this->createChapter($eCourse, 'zzTest module à écrire');
		$this->createLesson($eChapterSoon, 'zzTest leçon vide', 5);

		$html = $this->getSummary('tutoriels', new TutorialUi(), [$eChapterWritten['id'] => 2, $eChapterSoon['id'] => 1]);

		$documentPhone = $this->getPhoneDocument($html);

		$getDetails = fn(\Dom\HTMLDocument $document) => array_map(fn(Chapter $eChapter) => [
			$this->getPhoneText($document->querySelector('#module-'.$eChapter['id'].' .util-deck-head > .util-deck-row-index')),
			array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('#module-'.$eChapter['id'].' .util-deck-aside-list > li'))),
		], [$eChapterWritten, $eChapterSoon]);

		$this->assertEquals([
			['01', ['7 min', '2 leçons', '2 questions de la FAQ']],
			['02', ['Pas encore écrit', '1 leçon', '1 question de la FAQ']],
		], $getDetails($documentPhone), 'au téléphone, le module à écrire le dit à la place d\'une durée');

		$this->assertEquals([
			['', ['7 min', '2 leçons', '2 questions de la FAQ']],
			['', ['1 leçon', '1 question de la FAQ']],
		], $getDetails($this->getDeskDocument($html, open: FALSE)), 'au bureau, l\'annonce de la liste suffit, et le nom n\'a pas de numéro devant lui');

		$this->assertEquals([
			['', ['7 min', '2 leçons', '2 questions de la FAQ']],
			['', ['Pas encore écrit', '1 leçon', '1 question de la FAQ']],
		], $getDetails($this->getDeskDocument($html, open: TRUE)), 'au bureau, le module à écrire que l\'adresse désigne le dit');

		$this->assertEquals(['module-'.$eChapterWritten['id'], 'module-'.$eChapterSoon['id']], array_map(
			fn(\Dom\Element $node) => $node->closest('[id^="module-"]')->id,
			iterator_to_array($documentPhone->querySelectorAll('.util-deck-fold-sm-down > .util-deck-head > .util-deck-aside-list.util-deck-detail'))
		), 'replié, il n\'en montre rien');

	}

	/**
	 * « Précédent » rend tous les modules qu'on a laissés dépliés, puis la hauteur que le cadriciel a posée
	 * sur la page encore repliée. Un module que la FAQ a fait déplier compte aussi. Un panneau fermé par sa
	 * croix laisse son horodatage à la page : la liste et la hauteur rendues sont celles d'avant lui. L'ancre
	 * ajoute alors le dernier module déplié, et la page se pose sur lui, comme à l'arrivée par la FAQ. Une
	 * page ouverte par un lien n'a rien à rendre.
	 */
	public function testBackGivesThePageAsItWasLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$html, $eChapterFirst, $eChapterSecond] = $this->createSummary();

		[$first, $second] = ['module-'.$eChapterFirst['id'], 'module-'.$eChapterSecond['id']];

		$this->assertEquals([
			'à l\'arrivée' => [[], []],
			'au retour' => [[$first, $second], [['summary', [$first, $second]]]],
			'au second retour, le premier module refermé' => [[$second], [['summary', [$second]]]],
			'par un lien' => [[], []],
			'par la FAQ' => [[$first], [[$first, [$first]]]],
			'au retour de la page ouverte par la FAQ' => [[$first], [['faq', [$first]]]],
			'au retour, un module déplié après un panneau fermé' => [[$first, $second], [[$second, [$first, $second]]]],
		], $this->playSummary($html, '
			let entry = null;
			context.Lime.History = {
				replaceState: address => { window.location.href = new URL(address, window.location).href; },
				restoreScroll: timestamp => places.push([timestamp, getUnfolded()]),
				get currentTimestamp() { return entry; }
			};
			const visit = (timestamp, hash) => {
				entry = timestamp;
				window.location.hash = hash;
				places = [];
				open(screens.summary);
				return [getUnfolded(), places];
			};
			const leave = () => {
				entry = "lesson";
				open(screens.lesson);
			};
			const toggle = id => click(get("#"+ id +" .util-deck-chevron"));
			const states = {};
			states["à l\'arrivée"] = visit("summary", "");
			toggle("'.$first.'");
			toggle("'.$second.'");
			leave();
			states["au retour"] = visit("summary", "#'.$second.'");
			toggle("'.$first.'");
			leave();
			states["au second retour, le premier module refermé"] = visit("summary", "#'.$second.'");
			leave();
			states["par un lien"] = visit("link", "");
			leave();
			states["par la FAQ"] = visit("faq", "#'.$first.'");
			leave();
			states["au retour de la page ouverte par la FAQ"] = visit("faq", "#'.$first.'");
			leave();
			visit("stale", "");
			toggle("'.$first.'");
			entry = "panel";
			toggle("'.$second.'");
			leave();
			states["au retour, un module déplié après un panneau fermé"] = visit("stale", "#'.$second.'");
			return states;
		'), 'les modules dépliés d\'abord, puis la hauteur gardée, ou le module de l\'ancre que la liste ne portait pas');

	}

	/**
	 * L'adresse retient le dernier module déplié avec ses arguments, et un rechargement le rouvre. Un module
	 * refermé n'en sort que s'il y était.
	 */
	public function testAddressKeepsTheLastUnfoldedChapter(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$html, $eChapterFirst, $eChapterSecond] = $this->createSummary();

		[$first, $second] = ['module-'.$eChapterFirst['id'], 'module-'.$eChapterSecond['id']];

		$this->assertEquals([
			'/tutoriels?origin=zzTest#'.$first,
			'/tutoriels?origin=zzTest#'.$second,
			'/tutoriels?origin=zzTest#'.$second,
			[$second],
			'/tutoriels?origin=zzTest',
			[],
		], $this->playSummary($html, '
			context.Lime.History.replaceState = address => { window.location.href = new URL(address, window.location).href; };
			window.location.href = "https://www.dev/tutoriels?origin=zzTest";
			open(screens.summary);
			const toggle = id => {
				click(get("#"+ id +" .util-deck-chevron"));
				return window.location.pathname + window.location.search + window.location.hash;
			};
			const reload = () => {
				open(screens.summary);
				return getUnfolded();
			};
			return [toggle("'.$first.'"), toggle("'.$second.'"), toggle("'.$first.'"), reload(), toggle("'.$second.'"), reload()];
		'), 'l\'adresse suit le dernier module déplié, et la page rechargée le déplie');

	}

	/**
	 * La flèche d'une leçon et la carte « Retour » de sa fin mènent au sommaire d'où elle vient, sur son
	 * module, que l'ancre déplie : les tutoriels, l'aide et la formation de comptabilité. La leçon d'un
	 * module que personne n'a encore écrit y ramène aussi. Une formation de plusieurs leçons ramène à sa
	 * fiche, qui n'a pas ce pli.
	 */
	public function testLessonLeadsBackToItsChapter(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$createCourse = fn() => $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);

		$eChapterWritten = $this->createChapter($createCourse(), 'zzTest module écrit');
		$eChapterUnwritten = $this->createChapter($createCourse(), 'zzTest module à écrire');

		$eCourseHelp = $createCourse();
		$this->updateHelp($eCourseHelp);
		$this->createLessonWritten($this->createChapter($eCourseHelp, 'zzTest premier module de l\'aide'), 'zzTest leçon', 3);
		$eChapterHelp = $this->createChapter($eCourseHelp, 'zzTest second module de l\'aide');

		$eCourseAccounting = $createCourse();
		$eChapterAccounting = $this->createChapter($eCourseAccounting, 'zzTest module de comptabilité');
		LearningSetting::$courseAccounting = $eCourseAccounting['id'];

		$eCourseSeveral = $createCourse();
		$eChapterSeveral = $this->createChapter($eCourseSeveral, 'zzTest module de deux leçons');
		$this->createLessonWritten($eChapterSeveral, 'zzTest première leçon', 3);

		$cases = [
			'un tutoriel écrit' => [$this->createLessonWritten($eChapterWritten, 'zzTest leçon écrite', 3), '/tutoriels#module-'.$eChapterWritten['id']],
			'un tutoriel à écrire' => [$this->createLesson($eChapterUnwritten, 'zzTest leçon vide', 3), '/tutoriels#module-'.$eChapterUnwritten['id']],
			'l\'aide' => [$this->createLessonWritten($eChapterHelp, 'zzTest leçon de l\'aide', 3), '/aide#module-'.$eChapterHelp['id']],
			'la comptabilité' => [$this->createLessonWritten($eChapterAccounting, 'zzTest leçon de comptabilité', 3), '/aide/formations-comptabilite#module-'.$eChapterAccounting['id']],
			'un tutoriel de deux leçons' => [$this->createLessonWritten($eChapterSeveral, 'zzTest seconde leçon', 3), '/formation/'.$eCourseSeveral['id']],
		];

		$this->actAs(new \user\User());

		foreach($cases as $label => [$eLesson, $url]) {

			$data = $this->executeView('formation/lecon/'.$eLesson['id'], ['id' => $eLesson['id']]);

			if($this->assertTrue($data instanceof \stdClass, $label.' : la leçon se lit sans compte') === FALSE) {
				continue;
			}

			$ui = new LessonUi();
			$getUrls = fn(string $html) => array_values(array_unique(array_filter(
				array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($this->getServedDocument($html)->querySelectorAll('a[href]'))),
				fn(string $href) => preg_match('#^(/tutoriels|/aide|/formation/\d+(\#|$))#', $href) === 1
			)));

			$this->assertEquals([$url], $getUrls($ui->getHero($data->eLesson, $data->eCourse, $data->cChapter, $data->eChapterModule)), $label.' : la flèche');
			$this->assertEquals([$url], $getUrls($ui->getPager($data->eLesson, $data->eCourse, $data->eChapterModule)), $label.' : le retour de la fin');

		}

		$document = $this->getServedDocument($this->getSummary('tutoriels', new TutorialUi()));

		foreach([$eChapterWritten, $eChapterUnwritten] as $eChapter) {
			$this->assertTrue($document->getElementById('module-'.$eChapter['id'])?->querySelector('.util-deck-fold') !== NULL, 'le sommaire a un module à déplier à cette ancre');
		}

	}

	/**
	 * Le sommaire tel que le bureau le montre, ses modules tous ouverts ou tous fermés : sans ce qui est réservé au
	 * téléphone, ni ce que la feuille de la page y cache.
	 */
	private function getDeskDocument(string $html, bool $open): \Dom\HTMLDocument {

		// La borne au gabarit se retire : le moteur de sélecteurs de PHP ne descend que d'un niveau sous `:where()`
		$declarations = \dev\CssLib::parse(str_replace(':where(body[data-template~="presentation"]) ', '', file_get_contents(LIME_DIRECTORY.'/main/main/static/css/template-presentation.css')));

		$hidden = array_filter($declarations, fn(array $declaration) => $declaration['property'] === 'display' and $declaration['value'] === 'none' and $declaration['media'] === '' and str_contains($declaration['selector'], '.presentation-tutorial'));

		$document = $this->getServedDocument($html);

		foreach($document->querySelectorAll('.presentation-tutorial-module') as $node) {
			$node->classList->toggle('util-deck-open', $open);
		}

		foreach($document->querySelectorAll(implode(', ', ['.hide-md-up', ...array_column($hidden, 'selector')])) as $node) {
			$node->remove();
		}

		return $document;

	}

	/**
	 * Le sommaire que la page `$path` montre au visiteur sans compte, avec ses questions de la FAQ, comptées
	 * par module, ou celles de `$faqsByChapter`.
	 */
	private function getSummary(string $path, TutorialUi $ui, ?array $faqsByChapter = NULL): string {

		$this->actAs(new \user\User());

		$data = $this->executeView($path, []);

		if(is_string($data)) {
			throw new \Exception('/'.$path.' lève '.$data);
		}

		return $ui->getSummary($data->cCourse, $faqsByChapter ?? $data->faqsByChapter);

	}

	/**
	 * Le sommaire des tutoriels à trois modules, les deux premiers d'une leçon et le dernier sans.
	 */
	private function createSummary(): array {

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureTutorial, Course::PUBLISHED, Course::PRIVATE);

		$eChapterFirst = $this->createChapter($eCourse, 'zzTest premier module');
		$eChapterSecond = $this->createChapter($eCourse, 'zzTest second module');
		$eChapterEmpty = $this->createChapter($eCourse, 'zzTest module sans leçon');

		$this->createLessonWritten($eChapterFirst, 'zzTest première leçon', 3);
		$this->createLessonWritten($eChapterSecond, 'zzTest seconde leçon', 3);

		return [$this->getSummary('tutoriels', new TutorialUi()), $eChapterFirst, $eChapterSecond, $eChapterEmpty];

	}

	/**
	 * `$scenario` joué sur le sommaire, `getUnfolded()` rendant les modules dépliés.
	 */
	private function playSummary(string $html, string $scenario): ?array {

		return $this->playScreen(['main/learning/static/js/tutorial.js'], ['summary' => $html, 'lesson' => '<h1>zzTest leçon</h1>'], [], '
			const getUnfolded = () => [...document.querySelectorAll(".util-deck-open")].map(module => module.id);
			let places = [];
			Element.prototype.scrollIntoView = function() { places.push([this.id, getUnfolded()]); };
			'.$scenario
		);

	}

	/**
	 * Les titres de `$place`, dans leur ordre.
	 */
	private function getHeadings(\Dom\HTMLDocument $document, string $place = 'body'): array {
		return array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll($place.' :is(h2, h3)')));
	}

	private function createPhase(Course $eCourse, string $name, ?string $summary = NULL, ?string $color = NULL): Phase {

		$ePhase = new Phase(['course' => $eCourse]);

		$fw = new \FailWatch();

		$ePhase->build(['name', 'summary', 'color'], ['name' => $name, 'summary' => $summary, 'color' => $color], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('phase '.$name.' refusée : '.json_encode($fw->get())));

		PhaseLib::create($ePhase);

		return $ePhase;

	}

	private function createChapterInPhase(Course $eCourse, string $name, Phase $ePhase): Chapter {

		$eChapter = $this->createChapter($eCourse, $name);

		// Posée sans `build()`, qui vérifierait que la phase est de la formation du module
		// (`Chapter::phase.consistent`) : le décor la prend dans cette formation même.
		$eChapter['phase'] = $ePhase;

		ChapterLib::update($eChapter, ['phase']);

		return $eChapter;

	}

	private function updateHelp(Course $eCourse): void {

		$fw = new \FailWatch();

		$eCourse->build(['help'], ['help' => TRUE]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('aide refusée : '.json_encode($fw->get())));

		CourseLib::update($eCourse, ['help']);

	}

}
?>

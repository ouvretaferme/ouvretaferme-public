<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * « Modifier les paramètres », ouvert par la roue d'une formation de réseau : l'inscription, le prix, la
 * formation en ligne et les questions du réseau dans un seul formulaire. Chaque bloc ne se montre et ne
 * s'écrit que sous sa garde. Le refus d'un bloc n'écrit rien des autres, questions comprises : tout se
 * construit avant la première écriture, puis s'écrit dans une transaction
 * (`CourseLib::updateParameters()`).
 *
 * Le détail des refus de chaque champ est dans `CourseExternal`, `Pricing`, `CourseReserved`,
 * `CoursePriceSubscribed` et `CourseOnlineLink`, qui postent le même formulaire.
 *
 * Le réseau du décor tient le rôle du réseau de Ouvretaferme le temps de chaque méthode : la réservation
 * aux abonnés et le prix abonné sont alors dans le formulaire, là où le package subscription existe.
 *
 * Lancement : dev/test package=learning file=CourseParameters
 */
class CourseParametersTest extends LearningDateFixtureTest {

	const COURSE_URL = 'https://formations.example.org/zztest-parametres';

	private ?int $structureSubscriptionInitial;

	public function setUp(): void {

		parent::setUp();

		$this->structureSubscriptionInitial = LearningSetting::$structureSubscription;
		LearningSetting::$structureSubscription = self::COMMUNITY_NETWORK;

	}

	public function tearDown(): void {

		LearningSetting::$structureSubscription = $this->structureSubscriptionInitial;

		parent::tearDown();

	}

	/**
	 * Le formulaire envoyé tel que la page le rend, sans toucher à rien, ne change ni une colonne de la
	 * formation ni une de ses lignes : ses dates, ses objectifs, ses questions et celles qu'elle écarte.
	 * Les états qu'aucun écran n'écrit plus en font partie : une formation gratuite qui a gardé ses
	 * financeurs, une formation réservée qui a encore un prix abonné, une formation en ligne réservée
	 * avant de passer en ligne.
	 */
	public function testUntouched(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$this->createDate($eCourse, 10);

		$eCourseOnline = $this->createOnline();
		$eCourseLinked = $this->createOnline();

		foreach([EnrollmentQuestion::ENROLLMENT, EnrollmentQuestion::SURVEY] as $kind) {

			$this->createNetworkQuestion('zzTest posée '.$kind, $kind);

			foreach([$eCourse, $eCourseOnline] as $e) {
				EnrollmentQuestionExclusionLib::create(new EnrollmentQuestionExclusion([
					'question' => new EnrollmentQuestion(['id' => $this->createNetworkQuestion('zzTest écartée '.$kind.' '.$e['id'], $kind)]),
					'course' => $e,
				]));
			}

		}

		$base = [
			'checks' => new \Set(Course::HAS_ACCOUNTING), 'enrollmentEndDays' => 3, 'courseOnline' => $eCourseLinked,
			'externalOnly' => FALSE, 'externalUrl' => NULL,
			'priceFunded' => NULL, 'price' => NULL, 'priceSubscribed' => NULL,
			'funding' => new \Set(Course::VIVEA | Course::CPF), 'fundingNote' => 'zzTest « conditions » & l\'accord',
		];
		$online = ['enrollmentEndDays' => 1, 'courseOnline' => new Course()] + $base;

		$cases = [
			'sans prix dit' => [$eCourse, $base],
			'gratuite' => [$eCourse, ['priceFunded' => 0.0, 'price' => 0.0] + $base],
			'public financé à 0 €, autre public vide' => [$eCourse, ['priceFunded' => 0.0] + $base],
			'payante, avec un prix abonné' => [$eCourse, ['priceFunded' => 20.5, 'price' => 120.0, 'priceSubscribed' => 90.0] + $base],
			'réservée, avec un prix abonné' => [$eCourse, ['checks' => new \Set(Course::HAS_ACCOUNTING | Course::HAS_SUBSCRIPTION), 'price' => 120.0, 'priceSubscribed' => 90.0] + $base],
			'réservée et gratuite, avec un prix abonné' => [$eCourse, ['checks' => new \Set(Course::HAS_SUBSCRIPTION_MANAGEMENT), 'priceFunded' => 0.0, 'priceSubscribed' => 0.0] + $base],
			'chez l\'organisme' => [$eCourse, ['externalOnly' => TRUE, 'externalUrl' => self::COURSE_URL, 'price' => 120.0] + $base],
			'en ligne, gratuite, réservée' => [$eCourseOnline, ['checks' => new \Set(Course::HAS_SUBSCRIPTION), 'priceFunded' => 0.0, 'priceSubscribed' => 0.0] + $online],
			'en ligne, payante, réservée, avec un prix abonné' => [$eCourseOnline, ['checks' => new \Set(Course::HAS_SUBSCRIPTION), 'price' => 45.0, 'priceSubscribed' => 15.0] + $online],
		];

		foreach($cases as $case => [$e, $state]) {

			// Hors de `build()` : une partie de ces états ne s'écrit plus par un écran.
			Course::model()->update($e, $state);

			$before = $this->getRows($e);
			$input = $this->getPanelInput($e);

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/course:doUpdateParameters', $input), $case.', le formulaire tel quel : '.json_encode($input));
			$this->assertEquals($before, $this->getRows($e), $case.' : rien n\'a changé');

		}

	}

	/**
	 * Une question que le réseau ajoute pendant que le formulaire est ouvert n'est pas écartée, une
	 * question décochée l'est. L'id d'une question d'un autre réseau, montrée ou cochée, est ignoré.
	 */
	public function testQuestionsMeanwhile(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$a = $this->createNetworkQuestion('zzTest inscription A', EnrollmentQuestion::ENROLLMENT);
		$b = $this->createNetworkQuestion('zzTest inscription B', EnrollmentQuestion::ENROLLMENT);
		$c = $this->createNetworkQuestion('zzTest satisfaction C', EnrollmentQuestion::SURVEY);
		$other = $this->createNetworkQuestion('zzTest autre réseau', EnrollmentQuestion::ENROLLMENT, $this->getCommunity(\structure\FixtureLib::G4));

		$input = $this->getPanelInput($eCourse);

		$this->assertEquals([[(string)$a, (string)$b], [(string)$a, (string)$b]], [$input['questionsShown'], $input['questions']], 'le formulaire montre les deux questions, cochées');

		foreach([EnrollmentQuestion::ENROLLMENT, EnrollmentQuestion::SURVEY] as $kind) {
			$this->createNetworkQuestion('zzTest ajoutée '.$kind, $kind);
		}

		$input['questions'] = [(string)$a];
		$input['questionsShown'][] = (string)$other;
		unset($input['questionsSurvey']);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/course:doUpdateParameters', $input), 'B et C décochées');
		$this->assertEquals([$b, $c], $this->getExcluded($eCourse), 'elles seules sont écartées');

		// Écartée hors du formulaire : l'envoi suivant ne la montre pas, elle garde son état.
		$added = $this->createNetworkQuestion('zzTest écartée entre-temps', EnrollmentQuestion::ENROLLMENT);
		EnrollmentQuestionExclusionLib::create(new EnrollmentQuestionExclusion(['question' => new EnrollmentQuestion(['id' => $added]), 'course' => $eCourse]));

		$input['questions'] = [(string)$a, (string)$b, (string)$added];

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/course:doUpdateParameters', $input), 'B recochée');
		$this->assertEquals([$c, $added], $this->getExcluded($eCourse), 'la question que le formulaire ne montrait pas reste écartée');

	}

	/**
	 * Les blocs suivent le type de la formation et le lieu de l'inscription, et les questions ne se
	 * montrent que si le réseau en a.
	 */
	public function testBlocks(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$eCourseOnline = $this->createOnline();

		$this->assertEquals(['Inscription', 'Prix et financement', 'Formation en ligne'], $this->getBlocks($eCourse), 'à dates, sans question dans le réseau');

		$this->createNetworkQuestion('zzTest inscription', EnrollmentQuestion::ENROLLMENT);

		$this->assertEquals(['Inscription', 'Prix et financement', 'Formation en ligne', 'Questions à l\'inscription'], $this->getBlocks($eCourse), 'à dates, une question d\'inscription');

		$this->createNetworkQuestion('zzTest satisfaction', EnrollmentQuestion::SURVEY);

		$this->assertEquals(['Inscription', 'Prix et financement', 'Formation en ligne', 'Questions à l\'inscription', 'Questionnaire de satisfaction'], $this->getBlocks($eCourse), 'à dates, une question de chaque usage');
		$this->assertEquals(['Prix et financement', 'Questions à l\'inscription'], $this->getBlocks($eCourseOnline), 'en ligne');

		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters(['id' => (string)$eCourse['id'], 'externalOnly' => '1', 'externalUrl' => self::COURSE_URL, 'enrollmentEndDays' => '1']), 'l\'inscription passe chez l\'organisme');
		$this->assertEquals(['Inscription', 'Prix et financement', 'Formation en ligne', 'Questions à l\'inscription', 'Questionnaire de satisfaction'], $this->getBlocks($eCourse), 'chez l\'organisme, les questions sont dans le formulaire');
		$this->assertEquals(2, $this->getPanel($eCourse)->querySelectorAll('.learning-course-questions')->length, 'sous la classe qui les masque');

		$eCourseEducation = $this->createCourse($this->getCommunity(self::COMMUNITY_EDUCATION), Course::DRAFT, Course::PRIVATE, type: Course::ONLINE);

		$this->assertTrue($this->executePage('learning/course:updateParameters', ['id' => (string)$eCourseEducation['id']], 'GET')[0] !== \ViewAction::class, 'une formation de groupe n\'ouvre pas le formulaire');
		$this->assertTrue($this->postParameters(['id' => (string)$eCourseEducation['id'], 'paid' => '1', 'price' => '50'])[0] !== \ReloadAction::class, 'ni ne l\'enregistre');
		$this->assertEquals(NULL, $this->getCourse($eCourseEducation['id'])['price'], 'rien d\'écrit');

	}

	/**
	 * Un seul envoi écrit tous les blocs. Un montant refusé dans ce même envoi n'écrit ni l'inscription,
	 * ni la formation en ligne, ni les questions.
	 */
	public function testAtomic(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eCourseOnline = $this->createOnline();
		$kept = $this->createNetworkQuestion('zzTest gardée', EnrollmentQuestion::ENROLLMENT);
		$excluded = $this->createNetworkQuestion('zzTest écartée', EnrollmentQuestion::ENROLLMENT);
		$survey = $this->createNetworkQuestion('zzTest satisfaction', EnrollmentQuestion::SURVEY);

		$input = [
			'id' => (string)$eCourse['id'],
			'externalOnly' => '0',
			'externalUrl' => '',
			'enrollmentEndDays' => '3',
			'paid' => '1',
			'priceFunded' => '20',
			'price' => '120',
			'funding' => [(string)Course::VIVEA],
			'fundingNote' => 'zzTest conditions',
			'courseOnline' => (string)$eCourseOnline['id'],
			'questionsShown' => [(string)$kept, (string)$excluded],
			'questions' => [(string)$kept],
			'questionsSurveyShown' => [(string)$survey],
		];

		$before = $this->getWritten($eCourse);

		$refusals = [
			'Course::price.check' => ['price' => '-10'],
			'Course::externalUrl.uncovered' => ['externalOnly' => '1'],
			'Course::enrollmentEndDays.check' => ['enrollmentEndDays' => '31'],
			'Course::courseOnline.network' => ['courseOnline' => (string)$eCourse['id']],
		];

		foreach($refusals as $fail => $wrong) {
			$this->assertEquals([\FailAction::class, $fail], $this->postParameters($wrong + $input, $wrappers), $fail);
			$this->assertTrue(AlertUi::getError($fail) !== NULL, $fail.' a son message');
			$this->assertEquals($before, $this->getWritten($eCourse), $fail.' : rien d\'écrit');
		}

		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters($input, success: $success), 'corrigé, l\'envoi passe');
		$this->assertEquals('Course::parametersUpdated', $success, 'avec son succès');
		$this->assertTrue(AlertUi::getSuccess('Course::parametersUpdated') !== NULL, 'qui a son message');

		$this->assertEquals([
			'externalOnly' => FALSE,
			'externalUrl' => NULL,
			'enrollmentEndDays' => 3,
			'priceFunded' => 20.0,
			'price' => 120.0,
			'priceSubscribed' => NULL,
			'fundingNote' => 'zzTest conditions',
			'checks' => 0,
			'funding' => Course::VIVEA,
			'courseOnline' => $eCourseOnline['id'],
			'excluded' => [$excluded, $survey],
		], $this->getWritten($eCourse), 'tous les blocs sont écrits');

	}

	/**
	 * Les deux listes sont indépendantes. Une liste absente du formulaire ne change rien, une liste
	 * montrée et toute décochée écarte toutes ses questions.
	 */
	public function testQuestions(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$a = $this->createNetworkQuestion('zzTest inscription A', EnrollmentQuestion::ENROLLMENT);
		$b = $this->createNetworkQuestion('zzTest inscription B', EnrollmentQuestion::ENROLLMENT);
		$c = $this->createNetworkQuestion('zzTest satisfaction C', EnrollmentQuestion::SURVEY);
		$d = $this->createNetworkQuestion('zzTest satisfaction D', EnrollmentQuestion::SURVEY);

		$shown = ['questionsShown' => [(string)$a, (string)$b]];
		$shownSurvey = ['questionsSurveyShown' => [(string)$c, (string)$d]];

		$cases = [
			'une question de chaque liste décochée' => [$shown + ['questions' => [(string)$a]] + $shownSurvey + ['questionsSurvey' => [(string)$c]], [$b, $d]],
			'aucune liste dans le formulaire' => [[], [$b, $d]],
			'une liste sans les questions montrées' => [['questions' => [(string)$b]], [$b, $d]],
			'l\'inscription toute décochée, le questionnaire absent' => [$shown, [$a, $b, $d]],
			'le questionnaire tout décoché, l\'inscription absente' => [$shownSurvey, [$a, $b, $c, $d]],
			'une question postée dans l\'autre liste' => [$shown + ['questions' => [(string)$c]], [$a, $b, $c, $d]],
			'tout recoché' => [$shown + ['questions' => [(string)$a, (string)$b]] + $shownSurvey + ['questionsSurvey' => [(string)$c, (string)$d]], []],
		];

		foreach($cases as $case => [$input, $expected]) {
			$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters(['id' => (string)$eCourse['id']] + $input), $case);
			$this->assertEquals($expected, $this->getExcluded($eCourse), $case.' : les questions écartées');
		}

	}

	/**
	 * Passer l'inscription chez l'organisme masque les deux listes, dont les cases partent quand même :
	 * les choix s'enregistrent. Une fois chez l'organisme, le formulaire garde les deux listes, masquées,
	 * avec les choix faits, et le jour de clôture : revenir sur Ouvretaferme les montre sans enregistrer.
	 */
	public function testQuestionsExternal(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$a = $this->createNetworkQuestion('zzTest inscription A', EnrollmentQuestion::ENROLLMENT);
		$b = $this->createNetworkQuestion('zzTest inscription B', EnrollmentQuestion::ENROLLMENT);
		$c = $this->createNetworkQuestion('zzTest satisfaction C', EnrollmentQuestion::SURVEY);

		$external = ['id' => (string)$eCourse['id'], 'externalOnly' => '1', 'externalUrl' => self::COURSE_URL, 'enrollmentEndDays' => '1'];
		$shown = ['questionsShown' => [(string)$a, (string)$b], 'questionsSurveyShown' => [(string)$c]];

		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters($external + $shown + ['questions' => [(string)$a]]), 'chez l\'organisme, les listes masquées postées');
		$this->assertTrue($this->getCourse($eCourse['id'])->isExternal(), 'l\'inscription est chez l\'organisme');
		$this->assertEquals([$b, $c], $this->getExcluded($eCourse), 'les choix sont enregistrés');

		$this->createDate($this->getCourse($eCourse['id']), 10);

		$panel = $this->getPanel($eCourse);

		$this->assertEquals([$a], $this->getChecked($panel, 'questions[]'), 'le formulaire coche la question gardée');
		$this->assertEquals([], $this->getChecked($panel, 'questionsSurvey[]'), 'et aucune du questionnaire');
		$this->assertEquals([(string)$a, (string)$b], $this->getPanelInput($eCourse)['questionsShown'], 'toutes deux montrées');
		$this->assertEquals('Pour la date du', mb_substr(trim($panel->querySelector('[data-enrollment-end-days="1"]')?->textContent ?? ''), 0, 15), 'la clôture dit sa date');

		// Le geste de l'écran : le formulaire rouvert, « Sur Ouvretaferme », A décochée et B cochée.
		$input = ['externalOnly' => '0', 'questions' => [(string)$b]] + $this->getPanelInput($eCourse);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/course:doUpdateParameters', $input), 'de retour sur Ouvretaferme');
		$this->assertEquals([$a, $c], $this->getExcluded($eCourse), 'les cases de ce même envoi sont enregistrées');

	}

	/**
	 * L'instant de clôture dit « ont fermé » pour un délai déjà dépassé, même quand l'organisme tient
	 * encore les inscriptions.
	 */
	public function testEndInstantExternal(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$this->createDate($eCourse, 5);

		Course::model()->update($eCourse, ['externalOnly' => TRUE, 'externalUrl' => self::COURSE_URL]);

		$panel = $this->getPanel($eCourse);

		foreach(['1' => 'les inscriptions ferment', '10' => 'les inscriptions ont fermé'] as $days => $expected) {
			$text = $panel->querySelector('[data-enrollment-end-days="'.$days.'"]')->textContent;
			$this->assertTrue(str_contains($text, $expected), $days.' jours avant : '.$text);
		}

	}

	/**
	 * Une formation gratuite passée à « Formation payante » montre des montants vides, que
	 * l'enregistrement refuse, et l'onglet tait le financement qu'elle a gardé. Une formation payante
	 * garde le 0 de son public financé et montre son financement.
	 */
	public function testFreeToPaid(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$funding = ['funding' => new \Set(Course::VIVEA), 'fundingNote' => 'zzTest conditions'];

		$cases = [
			'gratuite' => [['priceFunded' => 0.0, 'price' => 0.0], ['', ''], FALSE],
			'public financé à 0 €, autre public vide' => [['priceFunded' => 0.0, 'price' => NULL], ['', ''], FALSE],
			'payante, public financé à 0 €' => [['priceFunded' => 0.0, 'price' => 45.0], ['0', '45'], TRUE],
		];

		foreach($cases as $case => [$state, $amounts, $paid]) {

			// Hors de `build()` : une formation gratuite qui a gardé son financement ne s'écrit plus par un écran.
			Course::model()->update($eCourse, $state + $funding);

			$before = $this->getRows($eCourse);
			$input = $this->getPanelInput($eCourse);

			$this->assertEquals($amounts, array_map(fn(string $amount): string => ($amount === '') ? '' : (string)(float)$amount, [$input['priceFunded'], $input['price']]), $case.' : les montants du formulaire');
			$this->assertEquals($paid ? '1' : '0', $input['paid'], $case.' : la réponse cochée');

			if($paid === FALSE) {
				$this->assertEquals([\FailAction::class, 'Course::price.amount'], $this->executePage('learning/course:doUpdateParameters', ['paid' => '1'] + $input), $case.' : payante sans montant, refusée');
				$this->assertEquals($before, $this->getRows($eCourse), $case.' : rien d\'écrit');
			}

			$tab = $this->executeView('formation/'.$eCourse['id'].'/edition', ['tab' => 'organisation'])->eCourse;
			$price = new \ReflectionMethod(CourseUi::class, 'getEditionPrice')->invoke(new CourseUi(), $tab);

			$this->assertEquals([$paid, $paid], [str_contains($price, 'Finançable par'), str_contains($price, 'zzTest conditions')], $case.' : le financement dans l\'onglet');

		}

	}

	/**
	 * La section d'une formation qui ne pose aucune question du réseau le dit en une phrase, et cite une
	 * question écartée sous le libellé que la formation lui a donné.
	 */
	public function testExcludedSection(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$ids = [];
		$surveys = [];

		foreach(['un', 'deux', 'trois'] as $label) {
			$ids[] = (string)$this->createNetworkQuestion('zzTest inscription '.$label, EnrollmentQuestion::ENROLLMENT);
			$surveys[] = (string)$this->createNetworkQuestion('zzTest satisfaction '.$label, EnrollmentQuestion::SURVEY);
		}

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/enrollmentQuestion:doCreate', ['kind' => EnrollmentQuestion::SURVEY, 'course' => (string)$eCourse['id'], 'replaces' => $surveys[0], 'label' => 'zzTest à nous', 'type' => EnrollmentQuestion::TEXT, 'required' => '1']), 'décor : une question modifiée pour la formation');

		$shown = ['id' => (string)$eCourse['id'], 'questionsShown' => $ids, 'questionsSurveyShown' => $surveys];

		$cases = [
			'une seule posée' => [['questions' => [$ids[2]], 'questionsSurvey' => [$surveys[2]]], ['1 question posée sur 3', '« zzTest inscription un » n\'est pas posée', '« zzTest inscription deux » n\'est pas posée'], ['1 question posée sur 3', '« zzTest à nous » n\'est pas posée', '« zzTest satisfaction deux » n\'est pas posée']],
			'aucune posée' => [[], ['Aucune question posée sur 3'], ['Aucune question posée sur 3']],
		];

		foreach($cases as $case => [$input, $enrollment, $survey]) {

			$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters($shown + $input), $case);

			$eCourseRead = $this->executeView('formation/'.$eCourse['id'].'/edition', ['tab' => 'organisation'])->eCourse;

			foreach([[new EnrollmentQuestionUi()->getCourseSection($eCourseRead), $enrollment], [new EnrollmentQuestionUi()->getCourseSurveySection($eCourseRead), $survey]] as [$html, $expected]) {
				preg_match_all('/(?:\d+|Aucune) questions? posées? sur \d+|«[^»]*» n\'est pas posée/u', html_entity_decode(strip_tags($html), ENT_QUOTES), $matches);
				$this->assertEquals($expected, $matches[0], $case.' : ce que dit la section');
			}

		}

	}

	/**
	 * Le crayon d'une question du réseau, enregistré sans rien changer, ne crée pas de remplaçante. Un
	 * libellé, un choix ou l'ordre des choix changé en crée une.
	 */
	public function testPencilUntouched(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$scope = ['kind' => EnrollmentQuestion::SURVEY, 'community' => (string)$this->eStructureNetwork['id'], 'required' => '1'];
		$choices = ['label' => ['zzTest un', 'zzTest deux', 'zzTest trois']];

		$inputs = [
			'texte' => ['label' => 'zzTest texte', 'type' => EnrollmentQuestion::TEXT],
			'échelle' => ['label' => 'zzTest échelle', 'type' => EnrollmentQuestion::SCALE, 'scaleLow' => 'Peu', 'scaleHigh' => 'Très'],
			'choix' => ['label' => 'zzTest choix', 'type' => EnrollmentQuestion::SINGLE, 'other' => '1', 'choices' => $choices],
		];

		$pencil = [];

		foreach($inputs as $case => $input) {

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/enrollmentQuestion:doCreate', $input + $scope), 'décor : '.$case);

			$network = EnrollmentQuestion::model()->whereCommunity($this->eStructureNetwork)->whereCourse(NULL)->whereLabel($input['label'])->getValue('id');
			$get = ['kind' => EnrollmentQuestion::SURVEY, 'course' => (string)$eCourse['id'], 'replaces' => (string)$network];

			$e = $this->executeView('learning/enrollmentQuestion:create', $get)->e;
			$pencil[$case] = $this->getFormInput(\Dom\HTMLDocument::createFromString(new EnrollmentQuestionUi()->create($e)->body, LIBXML_NOERROR)) + $get;

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/enrollmentQuestion:doCreate', $pencil[$case], success: $success), $case.', enregistrée telle quelle : '.json_encode($pencil[$case]));
			$this->assertEquals('EnrollmentQuestion::updated', $success, $case.' : son succès');
			$this->assertEquals([], EnrollmentQuestionLib::getReplacementsByCourse($eCourse)->getKeys(), $case.' : aucune remplaçante');

		}

		$changes = [
			'le libellé' => ['texte', ['label' => 'zzTest autre texte']],
			'le caractère obligatoire' => ['texte', ['required' => '0']],
			'le bas de l\'échelle' => ['échelle', ['scaleLow' => 'Pas du tout']],
			'le haut de l\'échelle' => ['échelle', ['scaleHigh' => 'Beaucoup']],
			'la réponse libre' => ['choix', ['other' => '0']],
			'le libellé d\'un choix' => ['choix', ['choices' => ['label' => ['zzTest un', 'zzTest deux', 'zzTest quatre']]]],
			'l\'ordre des choix' => ['choix', ['choices' => ['label' => ['zzTest deux', 'zzTest un', 'zzTest trois']]]],
		];

		foreach($changes as $case => [$name, $change]) {

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/enrollmentQuestion:doCreate', $change + $pencil[$name], success: $success), $case.' changé');
			$this->assertEquals(['EnrollmentQuestion::replaced', 1], [$success, EnrollmentQuestionLib::getReplacementsByCourse($eCourse)->count()], $case.' : une remplaçante');

			// Une question ne se remplace qu'une fois : le cas suivant repart de celle du réseau.
			EnrollmentQuestion::model()->whereCourse($eCourse)->update(['status' => EnrollmentQuestion::DELETED]);

		}

	}

	/**
	 * Un champ posté pour un bloc que la formation n'a pas ne s'écrit pas : une formation en ligne n'a ni
	 * l'inscription, ni la formation en ligne, ni le questionnaire.
	 */
	public function testForeignFields(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createOnline();
		$eCourseOnline = $this->createOnline();

		$survey = $this->createNetworkQuestion('zzTest satisfaction', EnrollmentQuestion::SURVEY);

		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters([
			'id' => (string)$eCourse['id'],
			'externalOnly' => '1',
			'externalUrl' => self::COURSE_URL,
			'enrollmentEndDays' => '7',
			'paid' => '1',
			'priceFunded' => '',
			'price' => '45',
			'courseOnline' => (string)$eCourseOnline['id'],
			'questionsSurveyShown' => [(string)$survey],
		]), 'l\'envoi passe');

		$this->assertEquals([
			'externalOnly' => FALSE,
			'externalUrl' => NULL,
			'enrollmentEndDays' => 1,
			'priceFunded' => NULL,
			'price' => 45.0,
			'priceSubscribed' => NULL,
			'fundingNote' => NULL,
			'checks' => 0,
			'funding' => NULL,
			'courseOnline' => NULL,
			'excluded' => [],
		], $this->getWritten($eCourse), 'seul le prix est écrit, la question '.$survey.' n\'est pas écartée');

	}

	/**
	 * Le formulaire et son envoi se refusent à un compte hors de l'équipe du réseau, et à l'équipe d'un
	 * autre réseau.
	 */
	public function testRights(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eCourseOther = $this->createCourse($this->getCommunity(\structure\FixtureLib::G4), Course::DRAFT, Course::PRIVATE, type: Course::ONLINE);

		$cases = [
			'hors de l\'équipe' => [$this->eUserReader, $eCourse],
			'la formation d\'un autre réseau' => [$this->eUserAdmin, $eCourseOther],
		];

		foreach($cases as $case => [$eUser, $eCourseRefused]) {

			$this->actAs($eUser);

			$before = $this->getWritten($eCourseRefused);

			$this->assertEquals([\NotAllowedAction::class, NULL], $this->executePage('learning/course:updateParameters', ['id' => (string)$eCourseRefused['id']], 'GET'), $case.', le formulaire ne s\'ouvre pas');
			$this->assertEquals([\NotAllowedAction::class, NULL], $this->postParameters(['id' => (string)$eCourseRefused['id'], 'paid' => '1', 'priceFunded' => '', 'price' => '77']), $case.', l\'envoi est refusé');
			$this->assertEquals($before, $this->getWritten($eCourseRefused), $case.', rien d\'écrit');

		}

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * L'inscription passée chez l'organisme, ou les critères de la structure changés, par un autre onglet
	 * entre la lecture et l'écriture : les champs retenus ne sont plus ceux de la formation, ou l'envoi
	 * récrirait les anciens critères. Il se refuse sans rien écrire. Le cas passe par
	 * `CourseLib::updateParameters()` : rien ne s'intercale dans une requête jouée par un test.
	 */
	public function testChangedMeanwhile(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cases = [
			'les critères' => fn(Course $eCourse): array => $this->executePage('learning/course:doUpdateChecks', ['id' => (string)$eCourse['id'], 'checks' => [Course::HAS_VAT]]),
			'l\'inscription' => fn(Course $eCourse): array => $this->postParameters(['id' => (string)$eCourse['id'], 'externalOnly' => '1', 'externalUrl' => self::COURSE_URL, 'enrollmentEndDays' => '1']),
		];

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$question = $this->createNetworkQuestion('zzTest inscription', EnrollmentQuestion::ENROLLMENT);

		foreach($cases as $case => $change) {

			$eCourseRead = $this->getCourse($eCourse['id']);
			$guard = CourseLib::getParametersGuard($eCourseRead);

			$this->assertEquals([\ReloadAction::class, NULL], $change($eCourse), $case.' : l\'autre onglet');

			$before = $this->getWritten($eCourse);

			$eCourseRead['enrollmentEndDays'] = 5;
			$eCourseRead['checks']->value(Course::HAS_SUBSCRIPTION, TRUE);

			$fw = new \FailWatch();
			CourseLib::updateParameters($eCourseRead, ['enrollmentEndDays', 'checks'], $guard, [EnrollmentQuestion::ENROLLMENT => [[$question], []]]);

			$this->assertEquals(['Course::parametersChanged'], array_column($this->getFails($fw), 0), $case.' : l\'envoi se refuse');
			$this->assertEquals($before, $this->getWritten($eCourse), $case.' : rien d\'écrit');

		}

		$this->assertTrue(AlertUi::getError('Course::parametersChanged') !== NULL, 'le refus a son message');

	}

	/**
	 * Les libellés que le formulaire est seul à montrer : les deux réponses de l'inscription nommées, les
	 * montants dits par leur public. La fiche et la date gardent les leurs, lus dans `CourseUi::p()`.
	 */
	public function testLabels(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$panel = $this->getPanel($eCourse)->body->textContent;

		foreach(['Sur le site de l\'organisme', 'Sur Ouvretaferme', 'Page de la formation sur le site de l\'organisme', 'Prix pour le public financé', 'Prix pour un autre public', 'Prolongée par'] as $label) {
			$this->assertTrue(str_contains($panel, $label), $label.' : '.$panel);
		}

		foreach(['priceFunded' => 'Prix pour le public financé', 'price' => 'Prix pour un autre public', 'externalUrl' => 'Page de la formation sur le site de l\'organisme', 'courseOnline' => 'Prolongée par'] as $property => $label) {
			$this->assertTrue(CourseUi::p($property)->label !== $label, 'ailleurs, '.$property.' garde son libellé');
		}

	}

	/**
	 * Les questions du questionnaire que la formation pose se listent dans l'onglet Organisation, chacune
	 * avec son crayon : il ouvre une remplaçante la première fois, celle de la formation ensuite. Le
	 * panneau d'une question s'ouvre depuis l'onglet et y revient, sans panneau parent.
	 */
	public function testSurveySection(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$network = $this->createNetworkQuestion('zzTest satisfaction du réseau', EnrollmentQuestion::SURVEY);
		$excluded = $this->createNetworkQuestion('zzTest écartée', EnrollmentQuestion::SURVEY);

		$this->postParameters(['id' => (string)$eCourse['id'], 'questionsSurveyShown' => [(string)$network, (string)$excluded], 'questionsSurvey' => [(string)$network]]);

		$create = '/learning/enrollmentQuestion:create?kind='.EnrollmentQuestion::SURVEY.'&course='.$eCourse['id'].'&replaces='.$network;

		$this->assertEquals([['zzTest satisfaction du réseau', $create]], $this->getSurveyPosed($eCourse), 'la question posée seule, sans l\'écartée '.$excluded);

		$get = ['kind' => EnrollmentQuestion::SURVEY, 'course' => (string)$eCourse['id'], 'replaces' => (string)$network];

		$panel = new EnrollmentQuestionUi()->create($this->executeView('learning/enrollmentQuestion:create', $get)->e);

		$this->assertEquals(NULL, $panel->back, 'le panneau de la question ne ramène à aucun autre panneau');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/enrollmentQuestion:doCreate', $get + ['label' => 'zzTest satisfaction de la formation', 'type' => EnrollmentQuestion::TEXT, 'required' => '1']), 'modifiée pour la formation');

		$replacement = EnrollmentQuestion::model()
			->whereCourse($eCourse)
			->whereLabel('zzTest satisfaction de la formation')
			->getValue('id');

		$this->assertEquals([['zzTest satisfaction de la formation modifiée pour cette formation', '/learning/enrollmentQuestion:update?id='.$replacement]], $this->getSurveyPosed($eCourse), 'sous son libellé, le crayon sur la remplaçante');

	}

	/** Les questions du réseau listées dans la section du questionnaire, chacune avec l'adresse de son crayon. */
	private function getSurveyPosed(Course $eCourse): array {

		$data = $this->executeView('formation/'.$eCourse['id'].'/edition', ['tab' => 'organisation']);

		$document = \Dom\HTMLDocument::createFromString(new EnrollmentQuestionUi()->getCourseSurveySection($data->eCourse), LIBXML_NOERROR);

		$questions = [];

		foreach($document->querySelectorAll('.learning-course-survey-question') as $row) {
			$questions[] = [trim($row->textContent), $row->querySelector('a')->getAttribute('href')];
		}

		return $questions;

	}

	private function getPanel(Course $eCourse): \Dom\HTMLDocument {

		$data = $this->executeView('learning/course:updateParameters', ['id' => (string)$eCourse['id']]);

		return \Dom\HTMLDocument::createFromString(new CourseUi()->updateParameters($data->e)->body, LIBXML_NOERROR);

	}

	/** Les titres des blocs du formulaire, dans l'ordre. */
	private function getBlocks(Course $eCourse): array {
		return array_map(fn(\Dom\Element $title): string => $title->textContent, iterator_to_array($this->getPanel($eCourse)->querySelectorAll('h3')));
	}

	/** @return int[] */
	private function getChecked(\Dom\HTMLDocument $panel, string $name): array {
		return array_map(fn(\Dom\Element $input): int => (int)$input->getAttribute('value'), iterator_to_array($panel->querySelectorAll('input[name="'.$name.'"][checked]')));
	}

	private function getExcluded(Course $eCourse): array {

		$excluded = EnrollmentQuestionExclusionLib::getQuestionsByCourse($eCourse);
		sort($excluded);

		return $excluded;

	}

	/**
	 * Ce que les blocs écrivent, la formation en ligne par son identifiant.
	 */
	private function getWritten(Course $eCourse): array {

		$eCourseRead = $this->getCourse($eCourse['id']);

		return $eCourseRead->extracts(['externalOnly', 'externalUrl', 'enrollmentEndDays', 'priceFunded', 'price', 'priceSubscribed', 'fundingNote']) + [
			'checks' => $eCourseRead['checks']->get(),
			'funding' => $eCourseRead['funding']?->get(),
			'courseOnline' => $eCourseRead['courseOnline']->empty() ? NULL : $eCourseRead['courseOnline']['id'],
			'excluded' => $this->getExcluded($eCourse),
		];

	}

	/**
	 * Toutes les colonnes de la formation et de ses lignes, sauf la date de modification, un élément par
	 * son identifiant et un ensemble par sa valeur. L'identifiant d'une ligne en fait partie : une ligne
	 * effacée puis recréée compte comme un changement.
	 */
	private function getRows(Course $eCourse): array {

		$rows = [];

		foreach([
			'Course' => Course::model()->whereId($eCourse),
			'Date' => Date::model()->whereCourse($eCourse),
			'Objective' => Objective::model()->whereCourse($eCourse),
			'EnrollmentQuestion' => EnrollmentQuestion::model()->whereCourse($eCourse),
			'EnrollmentQuestionExclusion' => EnrollmentQuestionExclusion::model()->whereCourse($eCourse),
		] as $name => $model) {

			$properties = array_values(array_diff($model->getProperties(), ['updatedAt']));

			$rows[$name] = [];

			foreach($model->select($properties)->sort(['id' => SORT_ASC])->getCollection() as $e) {
				$rows[$name][] = array_map($this->getComparable(...), $e->extracts($properties));
			}

		}

		return $rows;

	}

	private function getComparable(mixed $value): mixed {

		if($value instanceof \Element) {
			return $value->empty() ? NULL : $value['id'];
		}

		return ($value instanceof \Set) ? $value->get() : $value;

	}

	private function getPanelInput(Course $eCourse): array {
		return $this->getFormInput($this->getPanel($eCourse));
	}

	/**
	 * Ce que le navigateur enverrait du formulaire rendu, sans y toucher : les champs lus dans le HTML,
	 * une case ou un bouton radio seulement coché.
	 */
	private function getFormInput(\Dom\HTMLDocument $document): array {

		$pairs = [];

		foreach($document->querySelectorAll('form input[name], form select[name], form textarea[name]') as $field) {

			$name = $field->getAttribute('name');

			if(
				$field->hasAttribute('disabled') or
				(in_array($field->getAttribute('type'), ['checkbox', 'radio'], TRUE) and $field->hasAttribute('checked') === FALSE)
			) {
				continue;
			}

			$value = match($field->localName) {
				'select' => ($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? '',
				'textarea' => $field->textContent,
				default => $field->getAttribute('value') ?? ''
			};

			$pairs[] = urlencode($name).'='.urlencode($value);

		}

		parse_str(implode('&', $pairs), $input);

		return $input;

	}

	private function createOnline(): Course {
		return $this->getCourse($this->createCourse($this->eStructureNetwork, Course::PUBLISHED, Course::PRIVATE, type: Course::ONLINE)['id']);
	}

	/**
	 * Une question du réseau, posée sans `build()` : le décor veut une question active du réseau,
	 * que `EnrollmentQuestionLib::create()` range, et ce test n'éprouve pas son panneau.
	 */
	private function createNetworkQuestion(string $label, string $kind, \structure\Structure $eStructure = new \structure\Structure()): int {

		$eEnrollmentQuestion = EnrollmentQuestionLib::getCreateElement($eStructure->empty() ? $this->eStructureNetwork : $eStructure, new Course(), $kind);
		$eEnrollmentQuestion->merge(['label' => $label, 'type' => EnrollmentQuestion::TEXT]);

		EnrollmentQuestionLib::create($eEnrollmentQuestion);

		return $eEnrollmentQuestion['id'];

	}

}
?>

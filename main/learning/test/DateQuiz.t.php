<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Le quiz d'une date (lot L10d, O1, F1, N1, Q1, S3) : quand le réseau peut l'ouvrir, l'ouverture
 * unique et ses e-mails, le quiz fermé côté serveur avant l'ouverture et à qui n'est pas confirmé,
 * l'état que l'écran en montre concordant avec ce que l'envoi accepte, une personne inscrite à deux
 * dates, l'inscription aux leçons que l'envoi fait naître (G241), et le résultat dans la liste des
 * inscrits et son export.
 *
 * Le décor est celui de `LearningDateFixtureTest`.
 *
 * Lancement : dev/test package=learning file=DateQuiz
 */
class DateQuizTest extends LearningDateFixtureTest {

	/**
	 * Le geste n'est proposé que sur une date planifiée commencée, pas encore ouverte, dont la
	 * formation a une leçon quiz et qui a au moins une personne confirmée.
	 */
	public function testAcceptOpenQuiz(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse();

		$eDate = $this->createDate($eCourse, 2);
		$this->enrollConfirmed($eDate, $this->createPerson());

		$this->assertFalse($this->prepareDate($eDate)->acceptOpenQuiz(), 'une date à venir ne s\'ouvre pas');

		$eDate = $this->moveDate($eDate, 0, '23:00:00');
		$this->assertTrue($this->prepareDate($eDate)->acceptOpenQuiz(), 'dès le premier jour, avant même l\'heure de début');

		$eDate = $this->moveDate($eDate, -5);
		$this->assertTrue($this->prepareDate($eDate)->acceptOpenQuiz(), 'une date finie s\'ouvre encore');

		$eDateEmpty = $this->createDate($eCourse, 0);
		$this->assertFalse($this->prepareDate($eDateEmpty)->acceptOpenQuiz(), 'sans personne confirmée, rien à ouvrir');

		$this->enrollRequested($eDateEmpty, $this->createPerson());
		$this->assertFalse($this->prepareDate($eDateEmpty)->acceptOpenQuiz(), 'une demande à confirmer ne compte pas');

		[$eCourseWithout] = $this->seedCourse(quiz: FALSE, first: FALSE);
		$eDateWithout = $this->createDate($eCourseWithout, 0);
		$this->enrollConfirmed($eDateWithout, $this->createPerson());
		$this->assertFalse($this->prepareDate($eDateWithout)->acceptOpenQuiz(), 'sans leçon quiz, rien à ouvrir');

		$eDateCanceled = $this->createDate($eCourse, 3);
		$this->enrollConfirmed($eDateCanceled, $this->createPerson());
		DateLib::cancel(DateLib::getById($eDateCanceled['id']));
		$eDateCanceled = $this->moveDate($eDateCanceled, -1);
		$this->assertFalse($this->prepareDate($eDateCanceled)->acceptOpenQuiz(), 'une date annulée ne s\'ouvre pas');

		$this->actAs($this->eUserAdmin);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/date:doOpenQuiz', ['id' => (string)$eDate['id']]), 'le réseau ouvre');
		$this->assertFalse($this->prepareDate($eDate)->acceptOpenQuiz(), 'une date ouverte ne s\'ouvre plus');

		foreach(['sans personne confirmée' => $eDateEmpty, 'sans leçon quiz' => $eDateWithout, 'annulée' => $eDateCanceled] as $case => $eDateClosed) {
			$this->assertEquals([\NotExpectedAction::class, NULL], $this->executePage('learning/date:doOpenQuiz', ['id' => (string)$eDateClosed['id']]), 'date '.$case.' : le geste garde son erreur');
			$this->assertFalse(DateLib::getById($eDateClosed['id'])->isQuizOpened(), 'date '.$case.' : le quiz reste fermé');
		}

	}

	/**
	 * Une seule ouverture, par le réseau seulement, et un e-mail à chaque personne confirmée au
	 * moment de l'ouverture : ni aux demandes, ni aux attentes, ni aux annulées. Le panneau resté ouvert après
	 * l'ouverture d'un collègue le dit, même si la leçon quiz a quitté le programme depuis.
	 */
	public function testOpenOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		$eDate = $this->createDate($eCourse, 0);

		$eUserA = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUserA);
		$this->enrollConfirmed($eDate, $this->createPerson());
		$this->enrollRequested($eDate, $this->createPerson());
		DateEnrollmentLib::cancel($this->enrollConfirmed($eDate, $this->createPerson()), DateEnrollment::USER);

		$this->actAs($eUserA);
		$this->assertEquals([\NotAllowedAction::class, NULL], $this->executePage('learning/date:openQuiz', ['id' => (string)$eDate['id']], 'GET'), 'une personne inscrite n\'ouvre pas le panneau');
		$this->assertEquals([\NotAllowedAction::class, NULL], $this->executePage('learning/date:doOpenQuiz', ['id' => (string)$eDate['id']]), 'ni le geste');

		$this->actAs($this->eUserAdmin);
		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('learning/date:openQuiz', ['id' => (string)$eDate['id']], 'GET'), 'le réseau ouvre le panneau');

		$eDatePanel = $this->prepareDate($eDate);
		$this->assertEquals(2, $eDatePanel['confirmed'], 'le panneau compte les confirmées');
		$this->assertTrue(new DateUi()->openQuiz($eDatePanel, DateEnrollmentLib::getQuizPreviewMail($eDatePanel))->body !== '', 'le panneau se rend');

		$eDateOpened = $this->prepareDate($eDate);
		$this->assertEquals(2, DateLib::openQuiz($eDateOpened), 'deux e-mails, aux deux confirmées');
		$this->assertTrue(DateLib::getById($eDate['id'])->isQuizOpened(), 'la date est ouverte');

		$quizOpenedAt = DateLib::getById($eDate['id'])['quizOpenedAt'];
		$this->setClock(date('Y-m-d H:i:s', \Clock::timestamp() + 60));

		$this->assertEquals([\FailAction::class, 'Date::quizAlreadyOpened'], $this->executePage('learning/date:doOpenQuiz', ['id' => (string)$eDate['id']]), 'le panneau resté ouvert dit que le quiz est déjà ouvert');

		$fw = new \FailWatch();
		$this->assertEquals(0, DateLib::openQuiz($this->prepareDate($eDate)), 'une seconde ouverture n\'envoie rien');
		$this->assertEquals(['Date::quizAlreadyOpened'], array_column($fw->get(), 1), 'et lève son refus');
		$this->assertTrue(AlertUi::getError('Date::quizAlreadyOpened', []) !== NULL, 'le refus a son message');

		LessonLib::delete($eLesson);
		$this->assertTrue($this->prepareDate($eDate)['eLessonQuiz']->empty(), 'prémisse, la leçon quiz a quitté le programme');

		$this->assertEquals([\FailAction::class, 'Date::quizAlreadyOpened'], $this->executePage('learning/date:doOpenQuiz', ['id' => (string)$eDate['id']]), 'le quiz retiré depuis, la même phrase');
		$this->assertEquals($quizOpenedAt, DateLib::getById($eDate['id'])['quizOpenedAt'], 'l\'ouverture garde son heure');

		$this->actAs($eUserA);
		$this->assertEquals([\NotAllowedAction::class, NULL], $this->executePage('learning/date:doOpenQuiz', ['id' => (string)$eDate['id']]), 'une personne inscrite reste refusée par son droit');

	}

	/**
	 * Le quiz d'une formation datée est fermé côté serveur : `doAnswer` et `retry` refusent avant
	 * l'ouverture et à qui n'est pas confirmé à une date ouverte, même après. Et l'état que l'écran
	 * montre (`fillQuizState()`) dit ouvert exactement quand `canAnswer()` l'accepte, pour
	 * l'équipe, la confirmée avant et après, le non-inscrit, et sur une formation sans date.
	 */
	public function testClosedServerSide(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		// Retenue au catalogue public, la formation se lit sans date confirmée : le non-inscrit la
		// lit, et c'est le quiz seul qui le refuse. L'ouverture aux membres du décor ne donne pas la
		// lecture.
		$eCourse['catalog'] = Course::ACCEPTED;
		CourseLib::updateCatalog($eCourse);

		$eDate = $this->createDate($eCourse, 0);

		$eUserConfirmed = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUserConfirmed);
		$this->startCourse($eUserConfirmed, $eCourse);

		$eUserOther = $this->createPerson();
		$this->startCourse($eUserOther, $eCourse);

		$this->assertEquals([\NotAllowedAction::class, NULL], $this->postAnswer($eUserConfirmed, $eLesson), 'confirmée, avant l\'ouverture : refusé');
		$this->assertEquals([\NotAllowedAction::class, NULL], $this->executeAs($eUserConfirmed, 'learning/response:retry', ['lesson' => (string)$eLesson['id']], 'GET'), 'le quiz vierge aussi');

		$this->assertState($this->eUserAdmin, $eLesson, ResponseLib::QUIZ_OPEN, 'l\'équipe qui écrit la formation');
		$this->assertState($eUserConfirmed, $eLesson, ResponseLib::QUIZ_NOT_OPENED, 'la confirmée avant l\'ouverture');
		$this->assertState($eUserOther, $eLesson, ResponseLib::QUIZ_RESERVED, 'le non-inscrit avant l\'ouverture');

		DateLib::openQuiz($this->prepareDate($eDate));

		$this->assertState($eUserConfirmed, $eLesson, ResponseLib::QUIZ_OPEN, 'la confirmée après l\'ouverture');
		$this->assertState($eUserOther, $eLesson, ResponseLib::QUIZ_RESERVED, 'le non-inscrit après l\'ouverture');

		$this->assertEquals([\ViewAction::class, NULL], $this->postAnswer($eUserConfirmed, $eLesson), 'confirmée, après l\'ouverture : accepté');
		$this->assertEquals(Progress::DONE, ProgressLib::getByUserAndLesson($eUserConfirmed, $eLesson)['status'], 'et réussi');
		$this->assertEquals([\NotAllowedAction::class, NULL], $this->postAnswer($eUserOther, $eLesson), 'le non-inscrit reste refusé');

		$eLessonRead = $this->getLesson($eLesson['id']);
		$this->actAs($eUserOther);
		ResponseLib::fillQuiz($eUserOther, $eLessonRead, FALSE);
		$this->assertFalse($eLessonRead->offsetExists('cQuestion'), 'le non-inscrit ne reçoit aucune question');
		$this->actAs($this->eUserAdmin);

		// Une formation sans date ne ferme rien (L12a).
		$eCourseOnline = $this->createCourse($this->eStructureNetwork, Course::PUBLISHED, Course::PRIVATE);
		$eLessonOnline = $this->createLesson($this->createChapter($eCourseOnline, 'zzTest module'), 'zzTest quiz', 5);
		$eLessonOnline = $this->getLesson($eLessonOnline['id']);
		$eLessonOnline['validation'] = Lesson::QUIZ;
		$eLessonOnline['quizThreshold'] = 50;
		LessonLib::update($eLessonOnline, ['validation', 'quizThreshold']);

		$this->startCourse($eUserOther, $eCourseOnline);

		$this->assertState($eUserOther, $this->getLesson($eLessonOnline['id']), ResponseLib::QUIZ_OPEN, 'une formation sans date');

	}

	/**
	 * Une personne confirmée à deux dates passe dès que l'une ouvre, et la fiche le dit.
	 */
	public function testTwoDates(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		$eDateLater = $this->createDate($eCourse, 10);
		$eDateToday = $this->createDate($eCourse, 0);

		$eUser = $this->createPerson();
		$this->enrollConfirmed($eDateLater, $eUser);
		$this->enrollConfirmed($eDateToday, $eUser);
		$this->startCourse($eUser, $eCourse);

		$this->assertState($eUser, $eLesson, ResponseLib::QUIZ_NOT_OPENED, 'aucune date ouverte');

		$this->actAs($eUser);
		$eLessonRead = $this->getLesson($eLesson['id']);
		ResponseLib::fillQuizState($eUser, $eLessonRead);
		$this->assertEquals($eDateToday['id'], $eLessonRead['eDateConfirmed']['id'], 'la carte annonce la prochaine date, pas la plus lointaine');
		$this->actAs($this->eUserAdmin);

		DateLib::openQuiz($this->prepareDate($eDateToday));

		$this->assertState($eUser, $eLesson, ResponseLib::QUIZ_OPEN, 'une date ouverte suffit');
		$this->assertEquals([\ViewAction::class, NULL], $this->postAnswer($eUser, $eLesson), 'la réponse est acceptée');

	}

	/**
	 * La personne confirmée envoie le quiz sans avoir commencé les leçons. Ouvrir la leçon n'écrit rien et
	 * lui donne le formulaire ; l'envoi l'inscrit avec la structure de sa place, garde sa tentative et
	 * redessine la colonne, même manquée. Personne d'autre n'est inscrit, et un second envoi n'inscrit pas
	 * une seconde fois.
	 */
	public function testAnswerEnrolls(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();
		$eDate = $this->createDate($eCourse, 0);

		$eUser = $this->createPerson();
		$this->enrollStructure($eDate, $eUser, $this->eStructureFarm);

		$eUserOther = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUserOther);

		DateLib::openQuiz($this->prepareDate($eDate));

		$this->assertTrue($this->hasQuizForm($eUser, $eLesson), 'la leçon ouverte donne le formulaire du quiz');
		$this->assertEquals([], $this->getEnrollments($eUser, $eCourse), 'et n\'inscrit pas');

		$data = $this->answerAs($eUser, $eLesson, right: FALSE);

		if($this->assertDecorPresent($data instanceof \stdClass, 'la réponse est acceptée ('.(is_string($data) ? $data : 'vue').')') === FALSE) {
			return;
		}

		$this->assertEquals([[Enrollment::CONFIRMED, $this->eStructureFarm['id']]], $this->getEnrollments($eUser, $eCourse), 'l\'envoi inscrit, avec la structure de la place');
		$this->assertEquals([FALSE, TRUE], [$data->passed, $data->withSide], 'manqué, la colonne se redessine quand même');
		$this->assertTrue($data->eEnrollment->exists(), 'avec l\'inscription relue');

		$eProgress = ProgressLib::getByUserAndLesson($eUser, $eLesson);
		$this->assertEquals([Progress::PENDING, 1], [$eProgress['status'], $eProgress['attempts']], 'la tentative est gardée');

		$this->assertEquals([], $this->getEnrollments($eUserOther, $eCourse), 'l\'autre personne confirmée n\'est pas inscrite');

		$data = $this->answerAs($eUser, $eLesson, right: FALSE);

		$this->assertEquals(1, count($this->getEnrollments($eUser, $eCourse)), 'un second envoi n\'inscrit pas une seconde fois');
		$this->assertEquals(2, ProgressLib::getByUserAndLesson($eUser, $eLesson)['attempts'], 'et compte une tentative de plus');
		$this->assertFalse($data->withSide, 'manqué par une inscrite, la colonne ne bouge pas');

		$data = $this->answerAs($eUserOther, $eLesson, right: TRUE);

		$this->assertEquals([[Enrollment::CONFIRMED, NULL]], $this->getEnrollments($eUserOther, $eCourse), 'une place sans structure inscrit sans structure');
		$this->assertEquals([TRUE, Progress::DONE], [$data->passed, ProgressLib::getByUserAndLesson($eUserOther, $eLesson)['status']], 'réussi du premier coup, la leçon est suivie');

	}

	/**
	 * Confirmée à deux dates au nom de deux structures, la personne est inscrite au nom de celle dont la
	 * date a ouvert le quiz, sans qu'on le lui demande, et non de la date la plus lointaine.
	 */
	public function testAnswerEnrollsStructure(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		$eDateToday = $this->createDate($eCourse, 0);
		$eDateLater = $this->createDate($eCourse, 10);

		$eUser = $this->createPerson();
		$this->enrollStructure($eDateToday, $eUser, $this->eStructureFarm);
		$this->enrollStructure($eDateLater, $eUser, $this->getOtherFarm());

		DateLib::openQuiz($this->prepareDate($eDateToday));

		$this->answerAs($eUser, $eLesson);

		$this->assertEquals([[Enrollment::CONFIRMED, $this->eStructureFarm['id']]], $this->getEnrollments($eUser, $eCourse), 'la structure de la date dont le quiz est ouvert');

	}

	/**
	 * Une tentative refusée ne laisse pas d'inscription : la leçon déjà réussie avant de quitter la
	 * formation, et la formation qui a changé entre l'ouverture de la page et l'envoi, passée en ligne ou
	 * avec une demande reçue entre-temps, ou dont la leçon a perdu son quiz. La formation remise comme avant,
	 * le même envoi inscrit.
	 */
	public function testAnswerRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();
		$eDate = $this->createDate($eCourse, 0);

		$eUserPassed = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUserPassed);

		$eUser = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUser);

		DateLib::openQuiz($this->prepareDate($eDate));

		$this->answerAs($eUserPassed, $eLesson);
		EnrollmentLib::leave(EnrollmentLib::getByUserAndCourse($eUserPassed, $eCourse));

		$this->assertEquals(['Response::lesson.passed'], $this->answerPrepared($eUserPassed, $eLesson), 'la leçon déjà réussie refuse');
		$this->assertEquals([[Enrollment::CANCELED, NULL]], $this->getEnrollments($eUserPassed, $eCourse), 'et l\'inscription quittée le reste');

		// Écrits sans `build()` : l'état que le réseau aurait posé entre l'ouverture de la page et l'envoi.
		$changes = [
			'passée en ligne' => [
				fn() => Course::model()->whereId($eCourse)->update(['type' => Course::ONLINE]),
				fn() => Course::model()->whereId($eCourse)->update(['type' => Course::ONSITE]),
				[],
			],
			'demande reçue entre-temps' => [
				fn() => $this->insertRequest($eUser, $eCourse),
				fn() => Enrollment::model()->whereUser($eUser)->whereCourse($eCourse)->delete(),
				[[Enrollment::REQUESTED, NULL]],
			],
		];

		foreach($changes as $case => [$change, $restore, $expected]) {

			$this->assertEquals(['Response::lesson.enrollment'], $this->answerPrepared($eUser, $eLesson, $change), $case.' : l\'envoi est refusé');
			$this->assertEquals($expected, $this->getEnrollments($eUser, $eCourse), $case.' : sans inscrire');
			$this->assertTrue(ProgressLib::getByUserAndLesson($eUser, $eLesson)->empty(), $case.' : sans garder de tentative');

			$restore();

		}

		$post = ['lesson' => (string)$eLesson['id'], 'answer' => $this->getAnswer($eLesson)];

		Lesson::model()->whereId($eLesson)->update(['validation' => Lesson::DECLARED]);

		$this->assertEquals([\FailAction::class, 'learning\Response::lesson.enrollment'], $this->executeAs($eUser, 'learning/response:doAnswer', $post), 'quiz retiré : l\'envoi est refusé par la même phrase');
		$this->assertEquals([], $this->getEnrollments($eUser, $eCourse), 'quiz retiré : sans inscrire');

		Lesson::model()->whereId($eLesson)->update(['validation' => Lesson::QUIZ]);

		$this->assertEquals([], $this->answerPrepared($eUser, $eLesson), 'la formation comme avant, le même envoi passe');
		$this->assertEquals([[Enrollment::CONFIRMED, NULL]], $this->getEnrollments($eUser, $eCourse), 'et inscrit');

	}

	/**
	 * Sans place confirmée, le quiz ouvert ne donne pas de formulaire et l'envoi n'inscrit pas : une
	 * demande à confirmer, une place annulée, un compte sans inscription, l'équipe du réseau à qui le quiz
	 * est toujours ouvert, et un visiteur. Une demande d'inscription aux leçons encore à confirmer garde
	 * aussi l'écran d'avant, place confirmée ou non.
	 */
	public function testAnswerWithoutPlace(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		// Au catalogue public, la leçon s'ouvre à tout compte : c'est le quiz seul qui se refuse.
		$eCourse['catalog'] = Course::ACCEPTED;
		CourseLib::updateCatalog($eCourse);

		$eDate = $this->createDate($eCourse, 0);

		$eUserConfirmed = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUserConfirmed);

		$eUserRequested = $this->createPerson();
		$this->enrollRequested($eDate, $eUserRequested);

		$eUserCanceled = $this->createPerson();
		DateEnrollmentLib::cancel($this->enrollConfirmed($eDate, $eUserCanceled), DateEnrollment::USER);

		$eUserPending = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUserPending);

		$this->insertRequest($eUserPending, $eCourse);

		DateLib::openQuiz($this->prepareDate($eDate));

		$this->assertTrue($this->hasQuizForm($eUserConfirmed, $eLesson), 'témoin : la confirmée a le formulaire');

		foreach([
			'une demande à confirmer' => [$eUserRequested, []],
			'une place annulée' => [$eUserCanceled, []],
			'un compte sans inscription' => [$this->createPerson(), []],
			'l\'équipe du réseau' => [$this->eUserAdmin, []],
			'une demande d\'inscription aux leçons' => [$eUserPending, [[Enrollment::REQUESTED, NULL]]],
		] as $case => [$eUser, $expected]) {

			$this->assertFalse($this->hasQuizForm($eUser, $eLesson), $case.' : pas de formulaire');
			$this->assertEquals([\NotAllowedAction::class, NULL], $this->postAnswer($eUser, $eLesson), $case.' : l\'envoi est refusé');
			$this->assertEquals($expected, $this->getEnrollments($eUser, $eCourse), $case.' : sans inscrire');
			$this->assertTrue(ProgressLib::getByUserAndLesson($eUser, $eLesson)->empty(), $case.' : sans tentative');

		}

		$enrollments = Enrollment::model()->whereCourse($eCourse)->count();

		$this->actAs(new \user\User());
		$this->assertEquals(\RedirectAction::class, $this->executeView('formation/lecon/'.$eLesson['id'], []), 'un visiteur : la leçon mène à la connexion');
		$this->actAs($this->eUserAdmin);

		$this->assertEquals(\RedirectAction::class, $this->postAnswer(new \user\User(), $eLesson)[0], 'un visiteur : l\'envoi aussi');
		$this->assertEquals($enrollments, Enrollment::model()->whereCourse($eCourse)->count(), 'un visiteur : sans inscrire');

	}

	/**
	 * La carte du quiz fermé annonce le premier jour de la date confirmée tant qu'il n'est pas atteint ;
	 * dès qu'il l'est, le premier jour, les suivants ou la date finie, elle dit que le réseau ne l'a
	 * pas encore ouvert.
	 */
	public function testClosedCard(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		$eDate = $this->createDate($eCourse, 10);

		$eUser = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUser);
		$this->startCourse($eUser, $eCourse);

		$card = function() use($eUser, $eLesson): string {

			$this->actAs($eUser);
			$eLessonRead = $this->getLesson($eLesson['id']);
			ResponseLib::fillQuizState($eUser, $eLessonRead);
			$this->actAs($this->eUserAdmin);

			$this->assertEquals(ResponseLib::QUIZ_NOT_OPENED, $eLessonRead['quiz'], 'le quiz reste fermé');

			return new \ReflectionMethod(QuizUi::class, 'getClosed')->invoke(new QuizUi(), $eLessonRead);

		};

		$cases = [
			'la veille' => fn() => $this->moveDate($eDate, 1),
			'le premier jour' => fn() => $this->extendDate($this->moveDate($eDate, 0), 1),
			'le second jour d\'une date de deux jours' => fn() => $this->extendDate($this->moveDate($eDate, -1), 0),
			'une date passée' => fn() => $this->moveDate($eDate, -2),
		];

		foreach($cases as $case => $move) {

			$eDateMoved = $move();
			$closed = $card();

			$this->assertEquals($case === 'la veille', str_contains($closed, \util\DateUi::textual($eDateMoved['startAt'], \util\DateUi::DAY_MONTH)), $case.' : le premier jour annoncé seulement avant d\'être atteint : '.$closed);

		}

	}

	/**
	 * Inscrite sans être confirmée, en demande comme en liste d'attente : la carte réserve le quiz
	 * aux inscriptions confirmées, avant l'ouverture comme après, et non aux personnes inscrites.
	 * Une ligne annulée ne compte pas comme une inscription.
	 */
	public function testUnconfirmed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		$eDate = $this->createDate($eCourse, 0);

		$eUserRequested = $this->createPerson();
		$this->enrollRequested($eDate, $eUserRequested);

		$eUserConfirmed = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUserConfirmed);

		$eUserCanceled = $this->createPerson();
		DateEnrollmentLib::cancel($this->enrollRequested($eDate, $eUserCanceled), DateEnrollment::USER);

		$eDateFull = DateLib::getById($eDate['id']);
		$eDateFull['seats'] = 1;
		DateLib::update($eDateFull, ['seats']);

		$eUserWaiting = $this->createPerson();
		$eDateEnrollmentWaiting = DateEnrollmentLib::getCreateElement(DateLib::getById($eDate['id']), $eUserWaiting);
		$eDateEnrollmentWaiting['structure'] = new \structure\Structure();
		$eDateEnrollmentWaiting['trainee'] = DateEnrollment::FARMER;
		$eDateEnrollmentWaiting['committedAt'] = \Clock::datetime();
		$this->writeBefore($eDate, fn() => DateEnrollmentLib::create($eDateEnrollmentWaiting));

		$this->assertEquals(DateEnrollment::WAITING, DateEnrollmentLib::getByDateAndUser($eDate, $eUserWaiting)['status'], 'la date est pleine : liste d\'attente');

		$card = function(\user\User $eUser) use($eLesson): string {

			$this->actAs($eUser);
			$eLessonRead = $this->getLesson($eLesson['id']);
			ResponseLib::fillQuizState($eUser, $eLessonRead);
			$this->actAs($this->eUserAdmin);

			return new \ReflectionMethod(QuizUi::class, 'getClosed')->invoke(new QuizUi(), $eLessonRead);

		};

		foreach(['avant l\'ouverture' => FALSE, 'après l\'ouverture' => TRUE] as $moment => $open) {

			if($open) {
				DateLib::openQuiz($this->prepareDate($eDate));
				$this->assertState($eUserConfirmed, $eLesson, ResponseLib::QUIZ_OPEN, 'la confirmée '.$moment);
			}

			foreach(['en demande' => $eUserRequested, 'en liste d\'attente' => $eUserWaiting] as $case => $eUser) {

				$this->assertState($eUser, $eLesson, ResponseLib::QUIZ_UNCONFIRMED, $case.' '.$moment);

				$closed = $card($eUser);
				$this->assertFalse(str_contains($closed, 'href='), $case.' '.$moment.' : la carte, sans le lien vers les dates du non-inscrit : '.$closed);

			}

			$this->assertState($eUserCanceled, $eLesson, ResponseLib::QUIZ_RESERVED, 'annulée '.$moment);

		}

	}

	/**
	 * L'état du quiz que le programme de la fiche lit : « pas encore confirmée » en demande comme en
	 * liste d'attente ; une confirmée à une autre date de la formation attend l'ouverture, sa demande
	 * ne comptant pas. Annulée ou non inscrite, la personne n'a pas de date.
	 */
	public function testProgram(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse();

		$eDate = $this->createDate($eCourse, 5);
		$eDateOther = $this->createDate($eCourse, 8);

		$eUserRequested = $this->createPerson();
		$this->enrollRequested($eDate, $eUserRequested);

		$eUserCanceled = $this->createPerson();
		DateEnrollmentLib::cancel($this->enrollRequested($eDate, $eUserCanceled), DateEnrollment::USER);

		$eUserConfirmedAndRequested = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUserConfirmedAndRequested);
		$this->enrollRequested($eDateOther, $eUserConfirmedAndRequested);

		$eDateFull = DateLib::getById($eDateOther['id']);
		$eDateFull['seats'] = 1;
		DateLib::update($eDateFull, ['seats']);

		$eUserWaiting = $this->createPerson();
		$eDateEnrollmentWaiting = DateEnrollmentLib::getCreateElement(DateLib::getById($eDateOther['id']), $eUserWaiting);
		$eDateEnrollmentWaiting['structure'] = new \structure\Structure();
		$eDateEnrollmentWaiting['trainee'] = DateEnrollment::FARMER;
		$eDateEnrollmentWaiting['committedAt'] = \Clock::datetime();
		$this->writeBefore($eDateOther, fn() => DateEnrollmentLib::create($eDateEnrollmentWaiting));

		$this->assertEquals(DateEnrollment::WAITING, DateEnrollmentLib::getByDateAndUser($eDateOther, $eUserWaiting)['status'], 'la date est pleine : liste d\'attente');

		$quiz = function(\user\User $eUser) use($eCourse): string {

			$this->actAs($eUser);

			$eCourseRead = $this->getCourse($eCourse['id']);
			$cChapter = ChapterLib::getByCourse($eCourseRead);
			ResponseLib::fillCourseQuiz($eUser, $eCourseRead, $cChapter);

			$this->actAs($this->eUserAdmin);

			return $eCourseRead['quiz'];

		};

		$cases = [
			'en demande' => [$eUserRequested, ResponseLib::QUIZ_UNCONFIRMED],
			'en liste d\'attente' => [$eUserWaiting, ResponseLib::QUIZ_UNCONFIRMED],
			'confirmée à une date et en demande à une autre' => [$eUserConfirmedAndRequested, ResponseLib::QUIZ_NOT_OPENED],
			'annulée' => [$eUserCanceled, ResponseLib::QUIZ_RESERVED],
			'non inscrite' => [$this->createPerson(), ResponseLib::QUIZ_RESERVED],
		];

		foreach($cases as $case => [$eUser, $expected]) {
			$this->assertEquals($expected, $quiz($eUser), $case);
		}

	}

	/**
	 * La liste des inscrits perd le geste dès l'ouverture, et sa colonne Quiz porte un tiret pour une
	 * ligne qui ne peut pas passer le quiz, non confirmée, même annulée après une réussite, ou sans
	 * compte ; rien pour une confirmée qui ne l'a pas encore passé, et une ligne sans compte rattachée
	 * à un compte le redevient ; le compteur « réussites sur » compte les confirmées du moment.
	 * L'export porte la même colonne.
	 */
	public function testList(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		$eDate = $this->createDate($eCourse, 0);

		[$eUserA, $eUserB, $eUserC] = [$this->createPerson(), $this->createPerson(), $this->createPerson()];
		$this->enrollConfirmed($eDate, $eUserA);
		$this->enrollConfirmed($eDate, $eUserB);
		$eDateEnrollmentC = $this->enrollConfirmed($eDate, $eUserC);
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.quiz-public@example.org');

		$ui = new DateEnrollmentUi();

		$eDateList = $this->prepareDate($eDate);
		$cDateEnrollment = DateEnrollmentLib::getByDate($eDate);
		DateEnrollmentLib::fillList($eDateList, $cDateEnrollment);
		$this->assertTrue(str_contains($ui->getFollow($eDateList, $cDateEnrollment), 'date:openQuiz?id='.$eDate['id']), 'avant l\'ouverture, le geste');
		DateEnrollmentLib::fillExport($eDateList, $cDateEnrollment);
		$this->assertEquals(15, count($ui->getExport($eDateList, $cDateEnrollment)[0]), 'l\'export garde ses quinze colonnes');

		DateLib::openQuiz($this->prepareDate($eDate));

		foreach([$eUserA, $eUserC] as $eUser) {
			$this->startCourse($eUser, $eCourse);
			$this->assertEquals([\ViewAction::class, NULL], $this->postAnswer($eUser, $eLesson), 'réussi');
		}

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollmentC['id']), DateEnrollment::COMMUNITY);

		$eDateList = $this->prepareDate($eDate);
		$cDateEnrollment = DateEnrollmentLib::getByDate($eDate);
		ProgressLib::fillDateQuiz($eDateList, $cDateEnrollment);

		$this->assertEquals(1, $eDateList['quizPassed'], 'une réussite parmi les confirmées du moment, la réussite annulée ne compte plus');

		DateEnrollmentLib::fillList($eDateList, $cDateEnrollment);
		$this->assertFalse(str_contains($ui->getFollow($eDateList, $cDateEnrollment), 'date:openQuiz'), 'le geste est parti');
		$this->assertEquals([\Clock::date(), 3], [substr($eDateList['quizOpenedAt'], 0, 10), $eDateList['confirmed']], 'le sous-titre : ouvert ce jour, sur trois confirmées');

		$this->assertEquals('<div></div>', $this->getQuizCell($ui, $this->find($cDateEnrollment, $eDateEnrollmentC['id'])), 'annulée après réussite : vide');
		$this->assertEquals('<div></div>', $this->getQuizCell($ui, $this->find($cDateEnrollment, $eDateEnrollmentPublic['id'])), 'la ligne sans compte, qui ne peut pas passer le quiz : vide');
		$this->assertTrue(str_contains($this->getQuizCell($ui, $this->find($cDateEnrollment, DateEnrollmentLib::getByDateAndUser($eDate, $eUserB)['id'])), \util\TextUi::none()), 'la confirmée qui n\'a pas encore passé le quiz : le tiret');
		$eDateEnrollmentChecked = clone $this->find($cDateEnrollment, DateEnrollmentLib::getByDateAndUser($eDate, $eUserB)['id']);
		$eDateEnrollmentChecked['quizTrack'] = ['checked' => TRUE] + $eDateEnrollmentChecked['quizTrack'];
		$this->assertTrue(str_contains($this->getQuizCell($ui, $eDateEnrollmentChecked), s("Constatée")), 'pas encore passé mais constaté par l\'équipe : la mention, pas le tiret');
		$this->assertEquals(ProgressLib::TRACK_PASSED, $this->find($cDateEnrollment, DateEnrollmentLib::getByDateAndUser($eDate, $eUserA)['id'])['quizTrack']['state'], 'A a réussi');
		$this->assertEquals(ProgressLib::TRACK_NONE, $this->find($cDateEnrollment, DateEnrollmentLib::getByDateAndUser($eDate, $eUserB)['id'])['quizTrack']['state'], 'B n\'a pas encore passé le quiz');

		DateEnrollmentLib::fillExport($eDateList, $cDateEnrollment);
		$lines = $ui->getExport($eDateList, $cDateEnrollment);
		$this->assertEquals(s("Quiz"), end($lines[0]), 'l\'export prend la colonne Quiz');

		$byEmail = [];
		foreach(array_slice($lines, 1) as $line) {
			$byEmail[$line[2]] = end($line);
		}

		$this->assertEquals('-', $byEmail[$eUserC['email']], 'annulée : le tiret dans l\'export');
		$this->assertEquals('-', $byEmail['zztest.quiz-public@example.org'], 'sans compte : le tiret dans l\'export');
		$this->assertEquals('', $byEmail[$eUserB['email']], 'confirmée, pas encore passé : vide dans l\'export');
		$this->assertTrue(!in_array($byEmail[$eUserA['email']], ['', '-'], TRUE), 'réussie : le résultat');

		// Rattachée à un compte à sa première connexion, la ligne redevient une confirmée ordinaire.
		$eUserAttached = $this->createUser('zztest.quiz-public@example.org');
		DateEnrollmentLib::attachByUser($eUserAttached);
		$this->join($eUserAttached, $this->eStructureFarm);

		$attached = function() use($eDate, $eDateEnrollmentPublic, $ui): array {

			$eDateList = $this->prepareDate($eDate);
			$cDateEnrollment = DateEnrollmentLib::getByDate($eDate);
			ProgressLib::fillDateQuiz($eDateList, $cDateEnrollment);

			$eDateEnrollment = $this->find($cDateEnrollment, $eDateEnrollmentPublic['id']);

			DateEnrollmentLib::fillExport($eDateList, $cDateEnrollment);

			$export = [];
			foreach(array_slice($ui->getExport($eDateList, $cDateEnrollment), 1) as $line) {
				$export[$line[2]] = end($line);
			}

			return [$eDateEnrollment, $this->getQuizCell($ui, $eDateEnrollment), $export['zztest.quiz-public@example.org']];

		};

		[$eDateEnrollmentAttached, $cell, $export] = $attached();
		$this->assertEquals($eUserAttached['id'], $eDateEnrollmentAttached['user']['id'], 'la ligne porte le compte');
		$this->assertTrue(str_contains($cell, \util\TextUi::none()), 'rattachée, pas encore passé : le tiret');
		$this->assertEquals(ProgressLib::TRACK_NONE, $eDateEnrollmentAttached['quizTrack']['state'], 'rattachée : pas encore passé');
		$this->assertEquals('', $export, 'rattachée : vide dans l\'export');

		$this->startCourse($eUserAttached, $eCourse);
		$this->assertEquals([\ViewAction::class, NULL], $this->postAnswer($eUserAttached, $eLesson), 'rattachée : elle passe le quiz');

		[$eDateEnrollmentAttached, $cell, $export] = $attached();
		$this->assertEquals(ProgressLib::TRACK_PASSED, $eDateEnrollmentAttached['quizTrack']['state'], 'rattachée : réussi');
		$this->assertTrue(str_contains($cell, s("Réussie")), 'rattachée, réussi : le badge à la place du tiret');
		$this->assertTrue(str_starts_with($export, 'Réussie'), 'rattachée : le score dans l\'export');

		$this->assertEquals([\CsvAction::class, NULL], $this->executePage('learning/dateEnrollment:export', ['id' => (string)$eDate['id']], 'GET'), 'l\'export se rend');

	}

	/**
	 * L'e-mail d'ouverture et ses trois variantes : un compte va au quiz, une ligne sans compte dont
	 * l'adresse en a un y va aussi, une ligne sans compte à son adresse est invitée à en créer un.
	 */
	public function testMails(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		$eDate = $this->createDate($eCourse, 0);

		$eUser = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUser);

		$this->createUser('zztest.quiz-compte@example.org');
		$eDateEnrollmentAccount = $this->enrollPublicConfirmed($eDate, 'zztest.quiz-compte@example.org');
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.quiz-sans-compte@example.org');

		$eDateOpened = $this->prepareDate($eDate);
		$this->assertEquals(3, DateLib::openQuiz($eDateOpened), 'trois e-mails');

		$quizUrl = \Lime::getUrl().QuizUi::url($eLesson);

		$mail = function(DateEnrollment $e) use(&$eDateOpened): string {
			$e['date'] = $eDateOpened;
			[$title, , $html] = DateEnrollmentLib::getMails($e, 'quizOpened')[0]['content'];
			return $title.$html;
		};

		$member = $mail(DateEnrollmentLib::getByDateAndUser($eDate, $eUser));
		$this->assertTrue(str_contains($member, 'Le quiz de la formation « '.$eCourse['name'].' » est ouvert'), 'le titre');
		$this->assertTrue(str_contains($member, ' du '.mb_strtolower(DateUi::getDays($eDate)).'.'), '« du » jour, et non « que vous avez suivie »');
		$this->assertTrue(str_contains($member, '2 questions') and str_contains($member, '1 bonne réponse'), 'le quiz et ce qu\'il faut pour valider');
		$this->assertTrue(str_contains($member, $quizUrl), 'le membre va au quiz');

		$account = $mail($this->getLine($eDateEnrollmentAccount['id']));
		$this->assertTrue(str_contains($account, $quizUrl), 'un compte à l\'adresse : au quiz');
		$this->assertTrue(str_contains($account, 'Connectez-vous avec l\'adresse zztest.quiz-compte@example.org'), 'en se connectant avec l\'adresse');

		$public = $mail($this->getLine($eDateEnrollmentPublic['id']));
		$this->assertFalse(str_contains($public, $quizUrl), 'sans compte : pas le quiz');
		$this->assertTrue(str_contains($public, '/inscription') and str_contains($public, 'Créer mon compte'), 'mais « Créer mon compte »');
		$this->assertTrue(str_contains($public, 'Pour passer le quiz, il vous faut un compte Ouvretaferme.'), 'et la raison');

		// Sur plusieurs jours, `DateUi::getDays()` porte déjà son « du ».
		$eLessonQuiz = $eDateOpened['eLessonQuiz'];
		$eDateOpened = $this->prepareDate($this->extendDate($eDate, 2));
		$eDateOpened['eLessonQuiz'] = $eLessonQuiz;
		$days = mb_strtolower(DateUi::getDays($eDateOpened));

		$this->assertTrue(str_starts_with($days, 'du '), 'une date de plusieurs jours : '.$days);

		$member = $mail(DateEnrollmentLib::getByDateAndUser($eDate, $eUser));
		$this->assertTrue(str_contains($member, '» '.$days.'.'), 'plusieurs jours : « '.$days.' »');
		$this->assertFalse(str_contains($member, 'du du'), 'plusieurs jours : un seul « du »');

	}

	/**
	 * La fiche d'une inscription dit le résultat au quiz, à partir de son ouverture, à qui peut le passer : ni la ligne sans
	 * compte ni la ligne annulée n'ont la rangée.
	 */
	public function testRecord(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();

		$eDate = $this->createDate($eCourse, 0);

		[$eUserPassed, $eUserSilent, $eUserCanceled] = [$this->createPerson(), $this->createPerson(), $this->createPerson()];

		$eDateEnrollmentPassed = $this->enrollConfirmed($eDate, $eUserPassed);
		$eDateEnrollmentSilent = $this->enrollConfirmed($eDate, $eUserSilent);
		$eDateEnrollmentCanceled = $this->enrollConfirmed($eDate, $eUserCanceled);
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.quiz-fiche@example.org');

		$getQuiz = fn(DateEnrollment $eDateEnrollment): ?array => $this->readRecord($eDateEnrollment)['Quiz'] ?? NULL;

		$this->assertEquals(NULL, $getQuiz($eDateEnrollmentPassed), 'avant l\'ouverture, la fiche n\'en parle pas');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/date:doOpenQuiz', ['id' => (string)$eDate['id']]), 'décor : le quiz est ouvert');
		$this->postAnswer($eUserPassed, $eLesson);
		$this->actAs($this->eUserAdmin);
		DateEnrollmentLib::cancel($this->getLine($eDateEnrollmentCanceled['id']), DateEnrollment::USER);

		$this->assertEquals([
			['Réussi 2 sur 2', []],
			['Pas encore passé', []],
			NULL,
			NULL
		], array_map($getQuiz, [$eDateEnrollmentPassed, $eDateEnrollmentSilent, $eDateEnrollmentCanceled, $eDateEnrollmentPublic]), 'réussi, pas encore passé, annulée, sans compte');

	}

	/**
	 * La confirmée qui a commencé la formation : `doAnswer` demande l'inscription à la formation.
	 */
	private function startCourse(\user\User $eUser, Course $eCourse): void {

		$eEnrollment = new Enrollment(['user' => $eUser, 'course' => $eCourse, 'structure' => new \structure\Structure()]);

		EnrollmentLib::create($eEnrollment);

	}

	/**
	 * Une place confirmée au nom d'une structure, comme le panneau du membre la prépare.
	 */
	private function enrollStructure(Date $eDate, \user\User $eUser, \structure\Structure $eStructure): void {

		$this->writeBefore($eDate, function() use($eDate, $eUser, $eStructure) {

			$e = DateEnrollmentLib::getCreateElement($eDate, $eUser);
			$e['structure'] = $eStructure;
			$e['trainee'] = DateEnrollment::FARMER;
			$e['committedAt'] = \Clock::datetime();

			DateEnrollmentLib::create($e);

		});

		DateEnrollmentLib::confirm(DateEnrollmentLib::getByDateAndUser($eDate, $eUser));

	}

	/**
	 * Une demande d'inscription aux leçons d'une formation à dates, reste du temps où elle était en ligne.
	 * Écrite sans `build()` ni `EnrollmentLib::create()`, qui confirme d'office sous une formation à dates.
	 */
	private function insertRequest(\user\User $eUser, Course $eCourse): void {

		$eEnrollment = new Enrollment([
			'user' => $eUser,
			'course' => $eCourse,
			'structure' => new \structure\Structure(),
			'status' => Enrollment::REQUESTED,
		]);

		Enrollment::model()->insert($eEnrollment);

	}

	/**
	 * Les inscriptions du compte à la formation, demandes et départs compris.
	 *
	 * @return array<array{0: string, 1: ?int}> l'état et la structure
	 */
	private function getEnrollments(\user\User $eUser, Course $eCourse): array {

		return array_values(Enrollment::model()
			->select(['status', 'structure'])
			->whereUser($eUser)
			->whereCourse($eCourse)
			->getCollection()
			->makeArray(fn(Enrollment $e) => [$e['status'], $e['structure']->empty() ? NULL : $e['structure']['id']]));

	}

	/**
	 * La leçon que le compte ouvre porte-t-elle le formulaire du quiz ?
	 */
	private function hasQuizForm(\user\User $eUser, Lesson $eLesson): bool {

		$this->actAs($eUser);
		$html = $this->renderRoute('formation/lecon/'.$eLesson['id']);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue(str_contains($html, 'id="learning-quiz"'), 'la leçon s\'ouvre sur son quiz : '.mb_substr(strip_tags($html), 0, 200));

		return str_contains($html, 'data-ajax-form="/learning/response:doAnswer"');

	}

	/**
	 * Les réponses à poster, toutes justes ou toutes fausses.
	 *
	 * @return array<int, array<string>>
	 */
	private function getAnswer(Lesson $eLesson, bool $right = TRUE): array {

		$answer = [];

		foreach(QuestionLib::getByLesson($eLesson) as $eQuestion) {
			foreach($eQuestion['cChoice'] as $eChoice) {
				if($eChoice['label'] === ($right ? 'Choix juste' : 'Choix faux')) {
					$answer[$eQuestion['id']] = [(string)$eChoice['id']];
				}
			}
		}

		return $answer;

	}

	/**
	 * Sur une date dont le quiz est ouvert, le pointage compte les deux réussites, et pas celle de la seule
	 * personne pointée. Lui et la durée changée sur place redessinent la page comme son rechargement.
	 */
	public function testDrawnQuiz(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse, $eLesson] = $this->seedCourse();
		$eDate = $this->createDate($eCourse, 0);

		$users = [$this->createPerson(), $this->createPerson()];

		foreach($users as $eUser) {
			$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);
		}

		DateLib::openQuiz($this->prepareDate($eDate));

		foreach($users as $eUser) {
			$this->answerAs($eUser, $eLesson);
			$this->assertEquals(Progress::DONE, ProgressLib::getByUserAndLesson($eUser, $eLesson)['status'], 'le quiz est réussi');
		}

		$this->moveDate($eDate, -2);

		$response = $this->executeView('learning/dateEnrollment:doAttend', ['id' => (string)$eDateEnrollment['id']], 'POST');

		if($this->assertDecorPresent($response instanceof \stdClass, 'le pointage répond') === FALSE) {
			return;
		}

		$this->assertEquals(2, $response->eDate['quizPassed'], 'deux réussites');
		$this->assertDrawn($eDate, $this->getDrawn($response), 'pointée');

		$response = $this->executeView('@module/learning/Date/doQuick', ['id' => (string)$eDate['id'], 'property' => 'minutes', 'minutes' => '7'], 'POST');

		if($this->assertDecorPresent($response instanceof \stdClass, 'la durée changée répond') === FALSE) {
			return;
		}

		$drawn = $this->getDrawn($response, 'learning/date', 'minutes');

		$this->assertEquals(['learning-date-places', 'learning-date-follow .util-quick[post-property="minutes"]'], array_keys($drawn), 'le tableau des places et la durée du suivi');
		$this->assertDrawn($eDate, array_intersect_key($drawn, ['learning-date-places' => TRUE]), 'durée changée');

	}

	/**
	 * Le chemin de `doAnswer`, toutes les réponses justes.
	 */
	private function postAnswer(\user\User $eUser, Lesson $eLesson): array {
		return $this->executeAs($eUser, 'learning/response:doAnswer', ['lesson' => (string)$eLesson['id'], 'answer' => $this->getAnswer($eLesson)]);
	}

	/**
	 * Le même chemin, pour ce que la page prépare : ses données, ou la classe du refus.
	 */
	private function answerAs(\user\User $eUser, Lesson $eLesson, bool $right = TRUE): \stdClass|string {

		$this->actAs($eUser);
		$data = $this->executeView('learning/response:doAnswer', ['lesson' => (string)$eLesson['id'], 'answer' => $this->getAnswer($eLesson, $right)], 'POST');
		$this->actAs($this->eUserAdmin);

		return $data;

	}

	/**
	 * L'envoi en deux temps, `$change` joué entre l'inscription préparée et l'écriture, comme une autre
	 * personne l'aurait fait. Rend les refus.
	 *
	 * @return array<string>
	 */
	private function answerPrepared(\user\User $eUser, Lesson $eLesson, ?\Closure $change = NULL): array {

		$this->actAs($eUser);

		$eLesson = $this->getLesson($eLesson['id']);
		$eEnrollment = EnrollmentLib::prepareByQuiz($eUser, $eLesson);
		$cQuestion = QuestionLib::getByLesson($eLesson);

		$this->assertTrue($eEnrollment->notEmpty(), 'l\'envoi prépare une inscription');

		if($change !== NULL) {
			$change();
		}

		$fw = new \FailWatch();

		ResponseLib::answer($eEnrollment, $eLesson, $cQuestion, ResponseLib::buildAnswers($cQuestion, $this->getAnswer($eLesson)));

		$this->actAs($this->eUserAdmin);

		return array_column($this->getFails($fw), 0);

	}

	private function executeAs(\user\User $eUser, string $page, array $input, string $method = 'POST'): array {

		$this->actAs($eUser);
		$result = $this->executePage($page, $input, $method);
		$this->actAs($this->eUserAdmin);

		return $result;

	}

	/**
	 * L'état que l'écran montre, et sa concordance avec le droit que l'envoi valide.
	 */
	private function assertState(\user\User $eUser, Lesson $eLesson, string $expected, string $case): void {

		$this->actAs($eUser);

		$eLessonRead = $this->getLesson($eLesson['id']);
		ResponseLib::fillQuizState($eUser, $eLessonRead);

		$this->assertEquals($expected, $eLessonRead['quiz'], $case.' : l\'état');
		$this->assertEquals($eLessonRead['quiz'] === ResponseLib::QUIZ_OPEN, $this->getLesson($eLesson['id'])->canAnswer(), $case.' : l\'écran et l\'envoi concordent');

		$this->actAs($this->eUserAdmin);

	}

	private function find(\Collection $cDateEnrollment, int $id): DateEnrollment {
		return $cDateEnrollment->find(fn(DateEnrollment $e) => $e['id'] === $id)->first();
	}

	private function getQuizCell(DateEnrollmentUi $ui, DateEnrollment $eDateEnrollment): string {
		return new \ReflectionMethod(DateEnrollmentUi::class, 'getQuiz')->invoke($ui, $eDateEnrollment);
	}

}
?>

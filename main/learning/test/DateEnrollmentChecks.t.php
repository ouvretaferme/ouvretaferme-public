<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * L'inscription à une formation qui pose des critères (lot L3 des inscriptions, étendu à tous les
 * réseaux le 2026-11-06) : les critères de la formation relus pour chaque structure de la personne,
 * tous ceux qui manquent nommés, et la personne déjà inscrite ou qui a déjà suivi. Chacun s'inscrit
 * pour lui-même : un second membre de la même structure n'est pas refusé (décidé le 2026-11-01).
 * Une formation sans critère garde l'inscription à titre personnel et la réinscription.
 *
 * Le réseau G3 du décor n'est pas celui des tutoriels : `$structureTutorial` est vidé le temps de
 * chaque méthode, pour que rien ne tienne à ce réseau. La ferme F3 n'a pas de comptabilité : ses
 * critères comptables manquent tous sans que l'observateur ouvre de base.
 *
 * Lancement : dev/test package=learning file=DateEnrollmentChecks
 */
class DateEnrollmentChecksTest extends LearningDateFixtureTest {

	private ?int $structureTutorialInitial;

	public function setUp(): void {

		parent::setUp();

		$this->structureTutorialInitial = LearningSetting::$structureTutorial;

		LearningSetting::$structureTutorial = NULL;

	}

	public function tearDown(): void {

		LearningSetting::$structureTutorial = $this->structureTutorialInitial;

		parent::tearDown();

	}

	/**
	 * La formation du décor retenue au catalogue, ses critères posés sans `build()` ni la route
	 * `doUpdateChecks`, que `CourseChecks.t.php` éprouve : le test pose l'état et ne vérifie que ce
	 * que l'inscription en fait.
	 */
	private function seedChecked(int $checks, bool $first = TRUE): Course {

		[$eCourse] = $this->seedCourse(quiz: FALSE, first: $first);

		$eCourse = $this->getCourse($eCourse['id']);

		// La place au catalogue posée sans la demande du réseau, qui exige une date à venir que le
		// décor n'a pas encore semée : la lecture de la fiche est ce qui compte ici.
		$eCourse['catalog'] = Course::ACCEPTED;
		$eCourse['checks'] = new \Set($checks);
		CourseLib::update($eCourse, ['catalog', 'checks']);

		return $this->getCourse($eCourse['id']);

	}

	/**
	 * L'envoi du formulaire, toutes les cases cochées.
	 */
	private function send(\user\User $eUser, Date $eDate, string $structure): array {

		$this->actAs($eUser);

		$result = $this->executePage('learning/dateEnrollment:doCreate', [
			'date' => (string)$eDate['id'],
			'commitment' => ['presence', 'cancel', 'conditions'],
			'structure' => $structure,
			'trainee' => DateEnrollment::FARMER,
		] + self::PERSONAL);

		$this->actAs($this->eUserAdmin);

		return $result;

	}

	/**
	 * Tous les critères qui manquent à une structure, dans la lecture complète comme dans celle de
	 * la base commune ; une structure admise n'y figure pas.
	 */
	public function testStructureRefusals(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::HAS_ACCOUNTING | Course::HAS_FINANCIAL_YEAR);
		$cStructure = new \Collection([$this->eStructureFarm['id'] => $this->eStructureFarm]);

		$refusals = DateEnrollmentLib::getStructureRefusals($eCourse, $cStructure);

		$this->assertEquals([$this->eStructureFarm['id']], array_keys($refusals), 'la ferme sans comptabilité est refusée');
		$this->assertEquals(Course::HAS_ACCOUNTING | Course::HAS_FINANCIAL_YEAR, $refusals[$this->eStructureFarm['id']]->get(), 'avec ses deux critères manquants');

		$refusalsCommon = DateEnrollmentLib::getStructureRefusalsCommon($eCourse, $cStructure);

		$this->assertEquals(Course::HAS_ACCOUNTING | Course::HAS_FINANCIAL_YEAR, $refusalsCommon[$this->eStructureFarm['id']]->get(), 'la base commune les sait aussi, sans comptabilité');

		$eCourseOpen = $this->seedChecked(0, first: FALSE);

		$this->assertEquals([], DateEnrollmentLib::getStructureRefusals($eCourseOpen, $cStructure), 'sans critère, la ferme est admise');
		$this->assertEquals([], DateEnrollmentLib::getStructureRefusals($eCourse, new \Collection()), 'sans structure, aucun refus');

	}

	/**
	 * La fiche lit la base commune : sans structure admise, aucune date ne propose « S'inscrire ».
	 */
	public function testFiche(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::HAS_ACCOUNTING);
		$this->createDate($eCourse, 10);
		$eUser = $this->createPerson();

		$this->actAs($eUser);

		$cDate = DateLib::getUpcomingByCourse($eCourse);
		DateEnrollmentLib::fillForCourse($cDate, $eUser);

		$eDateEnrollment = $cDate->first()['eDateEnrollment'];

		$this->assertEquals([], $eCourse['cStructureEligible']->getIds(), 'aucune structure admise');
		$this->assertEquals([$this->eStructureFarm['id']], $eCourse['cStructureRefused']->getIds(), 'la ferme refusée');
		$this->assertEquals(NULL, $eDateEnrollment['userRefusal'], 'rien ne ferme la formation à la personne');
		$this->assertTrue($eDateEnrollment->assertCreate(), 'la ligne elle-même reste ouverte : c\'est la structure qui manque');

		$eCourseOpen = $this->seedChecked(0, first: FALSE);
		$this->createDate($eCourseOpen, 10);

		$cDateOpen = DateLib::getUpcomingByCourse($eCourseOpen);
		DateEnrollmentLib::fillForCourse($cDateOpen, $eUser);

		$this->assertFalse($eCourseOpen->offsetExists('cStructureEligible'), 'sans critère, rien ne se juge sur la structure');
		$this->assertTrue($cDateOpen->first()['eDateEnrollment']->assertCreate(), 'et la date s\'ouvre');

		// Une liste de réseau lit plusieurs formations ensemble : chacune reçoit sa répartition.
		$eCourseFinancialYear = $this->seedChecked(Course::HAS_ACCOUNTING | Course::HAS_FINANCIAL_YEAR, first: FALSE);
		$this->createDate($eCourseFinancialYear, 10);

		$eDateAccounting = DateLib::getUpcomingByCourse($eCourse)->first();
		$eDateFinancialYear = DateLib::getUpcomingByCourse($eCourseFinancialYear)->first();

		DateEnrollmentLib::fillForCourse(new \Collection([
			$eDateAccounting['id'] => $eDateAccounting,
			$eDateFinancialYear['id'] => $eDateFinancialYear
		]), $eUser);

		$this->assertEquals([$this->eStructureFarm['id']], $eDateAccounting['course']['cStructureRefused']->getIds(), 'la première formation refuse la ferme');
		$this->assertEquals([$this->eStructureFarm['id']], $eDateFinancialYear['course']['cStructureRefused']->getIds(), 'la seconde aussi');
		$this->assertEquals([], $eDateFinancialYear['course']['cStructureEligible']->getIds(), 'sans en admettre aucune');

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * Le formulaire sépare les structures admises des refusées, et l'envoi relit les critères de la
	 * structure choisie : refusée, ou à titre personnel, l'inscription n'est pas écrite.
	 */
	public function testSendRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::HAS_ACCOUNTING);
		$eDate = $this->createDate($eCourse, 10);
		$eUser = $this->createPerson();

		$this->actAs($eUser);

		$this->executePage('learning/dateEnrollment:create', [
			'date' => (string)$eDate['id'],
		], 'GET', data: $data);

		$this->assertEquals([], $data->e['cStructure']->getIds(), 'le formulaire n\'admet aucune structure');
		$this->assertEquals([$this->eStructureFarm['id']], $data->e['cStructureRefused']->getIds(), 'et nomme la ferme refusée');

		$this->actAs($this->eUserAdmin);

		$this->send($eUser, $eDate, (string)$this->eStructureFarm['id']);
		$this->assertTrue(DateEnrollmentLib::getByDateAndUser($eDate, $eUser)->empty(), 'la ferme refusée n\'inscrit pas');

		$this->send($eUser, $eDate, '');
		$this->assertTrue(DateEnrollmentLib::getByDateAndUser($eDate, $eUser)->empty(), 'à titre personnel non plus');

		$eDateEnrollment = DateEnrollmentLib::getCreateElement($eDate, $eUser);

		$this->actAs($eUser);

		$fw = new \FailWatch();
		$eDateEnrollment->build(['structure'], ['structure' => (string)$this->eStructureFarm['id']]);
		$this->assertEquals([['DateEnrollment::structure.eligible', 'structure']], $this->getFails($fw), 'le refus porte son message');

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * Une formation datée d'un réseau quelconque, sans critère : le formulaire propose toutes les
	 * structures et « à titre personnel », l'envoi à titre personnel s'écrit, et rien ne ferme la
	 * formation à qui y est déjà inscrit.
	 */
	public function testWithoutChecks(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(0);
		$eDateFirst = $this->createDate($eCourse, 10);
		$eDateSecond = $this->createDate($eCourse, 20);
		$eUser = $this->createPerson();

		$this->assertTrue($eCourse->acceptChecks(), 'les critères se règlent sur une formation datée de tout réseau');
		$this->assertFalse($eCourse->hasChecks(), 'mais aucun n\'est posé');

		$this->actAs($eUser);

		$this->executePage('learning/dateEnrollment:create', [
			'date' => (string)$eDateFirst['id'],
		], 'GET', data: $data);

		$this->assertEquals([$this->eStructureFarm['id']], $data->e['cStructure']->getIds(), 'le formulaire propose la ferme');
		$this->assertEquals([], $data->e['cStructureRefused']->getIds(), 'sans en refuser aucune');

		$this->actAs($this->eUserAdmin);

		$this->send($eUser, $eDateFirst, '');

		$eDateEnrollment = DateEnrollmentLib::getByDateAndUser($eDateFirst, $eUser);

		$this->assertTrue($eDateEnrollment->isOpen(), 'l\'inscription à titre personnel est écrite');
		$this->assertTrue($eDateEnrollment['structure']->empty(), 'sans structure');

		$this->assertEquals(NULL, DateEnrollmentLib::getCreateElement($eDateSecond, $eUser)['userRefusal'], 'une autre date reste ouverte à la personne inscrite');

	}

	/**
	 * La personne inscrite à une date ne s'inscrit pas à une autre, celle qui a suivi la formation non
	 * plus ; un autre membre de la même ferme s'inscrit.
	 */
	public function testPerson(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// Un critère que la ferme F3 ne remplit pas : les inscriptions du décor s'écrivent par le Lib,
		// sans l'étape `eligible` de `build()`, que `testSendRefused()` éprouve. Seul compte ici que la
		// formation pose un critère.
		$eCourse = $this->seedChecked(Course::HAS_SALE);
		$eDateFirst = $this->createDate($eCourse, 10);
		$eDateSecond = $this->createDate($eCourse, 20);
		$eDatePast = $this->createDate($eCourse, -20);

		$eUser = $this->createPerson();
		$eUserOther = $this->createPerson();

		$this->enrollRequested($eDateFirst, $eUser);

		$eDateEnrollmentSecond = DateEnrollmentLib::getCreateElement($eDateSecond, $eUser);

		$this->assertEquals('enrolled', $eDateEnrollmentSecond['userRefusal'], 'inscrite à une autre date');
		$this->assertFalse($eDateEnrollmentSecond->acceptCreate(), 'la seconde date ne s\'ouvre pas');

		$this->actAs($eUser);
		$this->assertEquals([\FailAction::class, 'learning\DateEnrollment::enrolled'], $this->executePage('learning/dateEnrollment:create', ['date' => (string)$eDateSecond['id']], 'GET'), 'le panneau le dit');
		$this->actAs($this->eUserAdmin);

		// Le Lib relit sous le verrou : un panneau ouvert avant la première inscription n'y échappe pas.
		$eDateEnrollmentStale = DateEnrollmentLib::getCreateElement($eDateSecond, $eUser);
		$eDateEnrollmentStale['structure'] = $this->eStructureFarm;
		$eDateEnrollmentStale['trainee'] = DateEnrollment::FARMER;
		$eDateEnrollmentStale['committedAt'] = \Clock::datetime();

		$fw = new \FailWatch();
		DateEnrollmentLib::create($eDateEnrollmentStale);
		$this->assertEquals([['DateEnrollment::enrolled', NULL]], $this->getFails($fw), 'l\'écriture refuse sous le verrou');

		// L'écriture de la page publique relit de même un compte connecté, par le Lib seul.
		$eDateEnrollmentPublic = DateEnrollmentLib::getPublicCreateElement($eDateSecond, $this->eStructureNetwork, $eUser);
		$eDateEnrollmentPublic['structure'] = $this->eStructureFarm;
		$eDateEnrollmentPublic['trainee'] = DateEnrollment::FARMER;
		$eDateEnrollmentPublic['committedAt'] = \Clock::datetime();

		$fw = new \FailWatch();
		DateEnrollmentLib::createPublic($eDateEnrollmentPublic);
		$this->assertEquals([['DateEnrollment::enrolled', NULL]], $this->getFails($fw), 'la page publique refuse aussi sous le verrou');
		$this->assertTrue(DateEnrollmentLib::getByDateAndUser($eDateSecond, $eUser)->empty(), 'aucune ligne sur la seconde date');

		$this->assertEquals(NULL, DateEnrollmentLib::getCreateElement($eDateFirst, $eUserOther)['userRefusal'], 'un autre membre de la ferme n\'est pas refusé');


		$eUserFollowed = $this->createPerson();
		$this->enrollConfirmed($eDatePast, $eUserFollowed);

		$this->assertEquals('followed', DateEnrollmentLib::getCreateElement($eDateFirst, $eUserFollowed)['userRefusal'], 'la personne a suivi la formation');

		$this->actAs($eUserFollowed);
		$this->assertEquals([\FailAction::class, 'learning\DateEnrollment::followed'], $this->executePage('learning/dateEnrollment:create', ['date' => (string)$eDateFirst['id']], 'GET'), 'le panneau le dit');
		$this->actAs($this->eUserAdmin);

	}

	/**
	 * La personne notée absente n'a pas suivi la formation : elle s'inscrit à une autre date. Sans appel, elle est
	 * comptée comme venue. Sa présence corrigée après coup ne défait pas la nouvelle inscription.
	 */
	public function testAbsentEnrollsAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// `ACCOUNTANT` : chaque personne du décor administre la ferme F3, qui remplit donc la condition
		$eCourse = $this->seedChecked(Course::ACCOUNTANT);
		$eDatePast = $this->createDate($eCourse, -20);
		$eDate = $this->createDate($eCourse, 10);
		$eDateOther = $this->createDate($eCourse, 20);

		$eUserAbsent = $this->createPerson();
		$eUserPublic = $this->createPerson();
		$eUserPresent = $this->createPerson();

		$eDateEnrollmentAbsent = $this->enrollConfirmed($eDatePast, $eUserAbsent);
		$this->enrollConfirmed($eDatePast, $eUserPublic);
		$eDateEnrollmentPresent = $this->enrollConfirmed($eDatePast, $eUserPresent);

		$structure = (string)$this->eStructureFarm['id'];

		$this->assertEquals('followed', $this->getUserRefusal($eDate, $eUserAbsent), 'sans appel, personne n\'est absent');
		$this->send($eUserAbsent, $eDate, $structure);
		$this->assertTrue(DateEnrollmentLib::getByDateAndUser($eDate, $eUserAbsent)->empty(), 'et l\'envoi n\'écrit rien');

		$this->attend($eDateEnrollmentPresent);

		$this->assertEquals([NULL, 'followed'], [$this->getUserRefusal($eDate, $eUserAbsent), $this->getUserRefusal($eDate, $eUserPresent)], 'l\'appel fait, seule la personne présente a suivi la formation');

		$this->actAs($eUserAbsent);
		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('learning/dateEnrollment:create', ['date' => (string)$eDate['id']], 'GET'), 'le panneau s\'ouvre à la personne absente');
		$this->actAs($eUserPresent);
		$this->assertEquals([\FailAction::class, 'learning\DateEnrollment::followed'], $this->executePage('learning/dateEnrollment:create', ['date' => (string)$eDate['id']], 'GET'), 'et pas à la personne présente');
		$this->actAs($this->eUserAdmin);

		$this->send($eUserAbsent, $eDate, $structure);
		$eDateEnrollment = DateEnrollmentLib::getByDateAndUser($eDate, $eUserAbsent);
		$this->assertTrue($eDateEnrollment->isOpen(), 'son envoi l\'inscrit');

		$this->assertEquals([[], [['DateEnrollment::followed', NULL]]], [$this->createPublic($eDate, $eUserPublic), $this->createPublic($eDate, $eUserPresent)], 'la page publique suit la même règle');
		$this->assertTrue(DateEnrollmentLib::getByDateAndUser($eDate, $eUserPublic)->isOpen(), 'et y écrit la ligne');

		DateEnrollmentLib::confirm($eDateEnrollment);
		$this->attend($eDateEnrollmentAbsent);

		$this->assertEquals(DateEnrollment::CONFIRMED, $this->getLine($eDateEnrollment['id'])['status'], 'sa présence corrigée, la nouvelle inscription reste');
		$this->assertEquals('followed', $this->getUserRefusal($eDateOther, $eUserAbsent), 'et une autre date se ferme');

	}

	/**
	 * Absente à une date et venue à une autre, la personne a suivi la formation.
	 */
	public function testAbsentThenPresent(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::ACCOUNTANT);
		$eDateMissed = $this->createDate($eCourse, -20);
		$eDateAttended = $this->createDate($eCourse, -10);
		$eDate = $this->createDate($eCourse, 10);

		$eUser = $this->createPerson();

		$this->enrollConfirmed($eDateMissed, $eUser);
		$this->attend($this->enrollConfirmed($eDateMissed, $this->createPerson()));

		$eDateEnrollment = $this->enrollConfirmed($eDateAttended, $eUser);
		$this->attend($this->enrollConfirmed($eDateAttended, $this->createPerson()));

		$this->assertEquals(NULL, $this->getUserRefusal($eDate, $eUser), 'absente aux deux dates');

		$this->attend($eDateEnrollment);

		$this->assertEquals('followed', $this->getUserRefusal($eDate, $eUser), 'venue à l\'une des deux');

	}

	/**
	 * Une date signée en ligne : tant que l'émargement est ouvert, une demi-journée manquée se signe encore. Clos,
	 * une seule demi-journée signée suffit à avoir suivi la formation.
	 */
	public function testAbsentSigning(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::ACCOUNTANT);

		$this->withSigning(function() use($eCourse): void {

			$eDateSigned = $this->createDate($eCourse, 1);
			$eDate = $this->createDate($eCourse, 10);

			$eUserSigned = $this->createPerson();
			$eUserMissed = $this->createPerson();

			$eDateEnrollmentSigned = $this->enrollConfirmed($eDateSigned, $eUserSigned);
			$this->enrollConfirmed($eDateSigned, $eUserMissed);

			$this->switchElectronic($eDateSigned);

			[$day, $dayNext] = [$this->day(1), $this->day(2)];

			$this->setClock($day.' 09:30:00');
			$this->signHalf($eDateEnrollmentSigned, $day, DateSignature::MORNING);

			$this->setClock($dayNext.' 10:00:00');

			$this->assertEquals('followed', $this->getUserRefusal($eDate, $eUserMissed), 'l\'émargement ouvert, elle peut encore signer');

			$this->closeSigning($eDateSigned);

			$this->assertEquals([NULL, 'followed'], [$this->getUserRefusal($eDate, $eUserMissed), $this->getUserRefusal($eDate, $eUserSigned)], 'clos, seule la personne qui a signé a suivi la formation');

		});

	}

	/**
	 * La place confirmée garde à la personne absente les leçons de la formation, dans Mes formations.
	 */
	public function testAbsentKeepsLessons(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::ACCOUNTANT);
		$eDatePast = $this->createDate($eCourse, -20);

		$eUser = $this->createPerson();

		$this->enrollConfirmed($eDatePast, $eUser);
		$this->attend($this->enrollConfirmed($eDatePast, $this->createPerson()));

		$this->assertEquals([], DateEnrollmentLib::getCoursesFollowedByUser($eUser), 'décor : absente, elle n\'a pas suivi la formation');

		$this->actAs($eUser);
		$data = $this->executeView('mes-formations', []);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue($data->cCourseRunning->offsetExists($eCourse['id']), 'ses leçons restent à suivre');

	}

	/**
	 * Ce que la fiche et la liste publique lisent du refus, sur chaque date d'une formation et pour deux formations
	 * lues ensemble : la personne présente a suivi la sienne, l'absente non, et l'inscrite a déjà sa date.
	 */
	public function testFicheUserRefusals(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::ACCOUNTANT);
		$eCourseOther = $this->seedChecked(Course::ACCOUNTANT, first: FALSE);

		$eDatePast = $this->createDate($eCourse, -20);
		$eDateFirst = $this->createDate($eCourse, 10);
		$eDateSecond = $this->createDate($eCourse, 20);
		$eDateOther = $this->createDate($eCourseOther, 15);

		$eUserPresent = $this->createPerson();
		$eUserAbsent = $this->createPerson();
		$eUserEnrolled = $this->createPerson();

		$this->enrollConfirmed($eDatePast, $eUserAbsent);
		$this->attend($this->enrollConfirmed($eDatePast, $eUserPresent));
		$this->enrollRequested($eDateFirst, $eUserEnrolled);

		$getRefusals = function(\user\User $eUser) use($eCourse, $eCourseOther, $eDateFirst, $eDateSecond, $eDateOther): array {

			$this->actAs($eUser);

			$cDate = DateLib::getUpcomingByCourse($this->getCourse($eCourse['id']))->mergeCollection(DateLib::getUpcomingByCourse($this->getCourse($eCourseOther['id'])));
			DateEnrollmentLib::fillForCourse($cDate, $eUser);

			$this->actAs($this->eUserAdmin);

			$refusals = [];

			foreach($cDate as $eDate) {
				$refusals[$eDate['id']] = [$eDate['eDateEnrollment']['userRefusal'], $eDate['eDateEnrollment']->acceptCreate()];
			}

			return [$refusals[$eDateFirst['id']], $refusals[$eDateSecond['id']], $refusals[$eDateOther['id']]];

		};

		$this->assertEquals([['followed', FALSE], ['followed', FALSE], [NULL, TRUE]], $getRefusals($eUserPresent), 'présente : les deux dates se ferment, l\'autre formation reste ouverte');
		$this->assertEquals([[NULL, TRUE], [NULL, TRUE], [NULL, TRUE]], $getRefusals($eUserAbsent), 'absente : tout est ouvert');
		$this->assertEquals([['enrolled', FALSE], ['enrolled', FALSE], [NULL, TRUE]], $getRefusals($eUserEnrolled), 'inscrite : sa date et l\'autre de la même formation se ferment');

	}

	/**
	 * Les pages publiques du réseau ne proposent plus la formation à qui l'a suivie ou tient une autre de ses dates, et disent
	 * pourquoi : la liste, la page d'une date, ce que recharge une autre date choisie à côté, et le formulaire ouvert par son
	 * adresse. Une date complète n'y propose plus sa liste d'attente. Le visiteur, la personne absente et une formation sans
	 * condition gardent chaque geste.
	 */
	public function testPublicPagesFollowTheRefusal(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::ACCOUNTANT);

		$eDatePast = $this->createDate($eCourse, -20);
		$eDate = $this->createDate($eCourse, 10);
		$eDateEnrolled = $this->createDate($eCourse, 20);
		$eDateWaiting = $this->customizeDate($this->createDate($eCourse, 30), ['funding' => new \Set(Course::VIVEA), 'seats' => 1, 'waitingList' => TRUE]);

		$eUserFollowed = $this->createPerson();
		$eUserAbsent = $this->createPerson();
		$eUserEnrolled = $this->createPerson();
		$eUserFree = $this->createPerson();

		$this->enrollConfirmed($eDateWaiting, $this->createPerson());
		$this->enrollConfirmed($eDatePast, $eUserAbsent);
		$this->attend($this->enrollConfirmed($eDatePast, $eUserFollowed));
		$this->enrollRequested($eDateEnrolled, $eUserEnrolled);

		$all = [$eDate['id'], $eDateEnrolled['id'], $eDateWaiting['id']];
		$open = ['list' => [$all, []], 'date' => [$all, []], 'side' => [$all, []]];

		$this->assertEquals('completeWaiting', $this->readPublicDate($eDateWaiting, new \user\User())->getNewEnrollmentState(), 'décor : la date est complète, liste d\'attente ouverte');

		$this->assertEquals($open, $this->readPublic($eCourse, $eDate, new \user\User()), 'le visiteur garde chaque geste');

		foreach(['sans inscription' => $eUserFree, 'absente' => $eUserAbsent] as $case => $eUser) {
			$this->assertEquals($open + ['form' => [TRUE, []]], $this->readPublic($eCourse, $eDate, $eUser), 'une personne '.$case.' aussi, formulaire compris');
		}

		$followed = ['Vous avez déjà suivi cette formation.'];
		$enrolled = ['Vous êtes déjà inscrit à une date de cette formation.'];

		$this->assertEquals(
			['list' => [[], $followed], 'date' => [[], $followed], 'side' => [[], $followed], 'form' => [FALSE, $followed]],
			$this->readPublic($eCourse, $eDate, $eUserFollowed),
			'à qui l\'a suivie, aucun geste, et la raison une fois par écran'
		);

		$this->assertEquals(
			['list' => [[], []], 'date' => [[], $enrolled], 'side' => [[], $enrolled], 'form' => [FALSE, $enrolled]],
			$this->readPublic($eCourse, $eDate, $eUserEnrolled),
			'inscrite à une autre date, aucun geste, et la liste le dit par l\'état de cette date'
		);

		// Sans champ à remplir, le formulaire renvoie à la liste, sans quitter le cadre quand un site intègre la page
		$this->actAs($eUserFollowed);
		$data = $this->executeView($this->getPublicPath().'/'.$eDate['id'], ['step' => 2]);
		$this->actAs($this->eUserAdmin);

		$list = substr($this->getPublicPath(), strlen('reseau'));

		foreach([[FALSE, $list], [TRUE, $list.'?embed=1']] as [$embed, $url]) {
			$form = $this->getPublicUi($embed)->getSteps($data->e, $data->step, $data->status, $data->cChapter, $data->cStaff, $data->online);
			$this->assertEquals(1, substr_count($form, $url.'" class="btn btn-outline-primary">'), 'le lien vers la liste, page '.($embed ? 'intégrée' : 'du réseau'));
		}

		$this->assertEquals([[], $followed], $this->readPublic($eCourse, $eDateWaiting, $eUserFollowed)['date'], 'la date complète ne propose pas sa liste d\'attente à qui l\'a suivie');

		// Les critères retirés sans la route qui les règle, comme `seedChecked()` les pose
		$eCourse['checks'] = new \Set(0);
		CourseLib::update($eCourse, ['checks']);

		foreach(['suivie' => $eUserFollowed, 'tenue à une autre date' => $eUserEnrolled] as $case => $eUser) {

			$screens = $this->readPublic($eCourse, $eDate, $eUser);
			$dates = $eUser->is($eUserEnrolled) ? [$eDate['id'], $eDateWaiting['id']] : $all;

			$this->assertEquals(['list' => [$dates, []], 'date' => [$dates, []], 'side' => [$dates, []], 'form' => [TRUE, []]], $screens, 'sans condition, la formation '.$case.' se propose encore');

		}

	}

	/**
	 * Une date annulée ou passée renvoie aux autres dates, sauf la personne à qui la formation est fermée.
	 */
	public function testPublicClosedDateFollowsTheRefusal(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::ACCOUNTANT);

		$eDatePast = $this->createDate($eCourse, -20);
		$eDatePastOther = $this->createDate($eCourse, -10);
		$eDateCanceled = $this->createDate($eCourse, 5);
		$eDate = $this->createDate($eCourse, 10);

		$eUserFollowed = $this->createPerson();
		$eUserEnrolled = $this->createPerson();

		$this->enrollConfirmed($eDatePast, $eUserFollowed);
		$this->enrollRequested($eDate, $eUserEnrolled);
		DateLib::cancel($eDateCanceled);

		$state = function(Date $eDateRead, \user\User $eUser): string {

			$this->actAs($eUser);
			$data = $this->executeView($this->getPublicPath().'/'.$eDateRead['id'], []);
			$this->actAs($this->eUserAdmin);

			return trim(\Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$this->getPublicUi()->getState($data->e['date'], $data->cDateOther->notEmpty()), LIBXML_NOERROR)->body->textContent);

		};

		foreach(['Cette date est annulée.' => $eDateCanceled, 'Cette date est passée.' => $eDatePastOther] as $closed => $eDateClosed) {

			foreach(['le visiteur' => new \user\User(), 'une personne sans refus' => $this->createPerson()] as $case => $eUser) {
				$this->assertEquals($closed.' Choisissez une autre date.', $state($eDateClosed, $eUser), $closed.' '.$case.' est renvoyé aux autres dates');
			}

			$this->assertEquals($closed.' Vous avez déjà suivi cette formation.', $state($eDateClosed, $eUserFollowed), $closed.' la personne qui l\'a suivie');
			$this->assertEquals($closed.' Vous êtes déjà inscrit à une date de cette formation.', $state($eDateClosed, $eUserEnrolled), $closed.' la personne inscrite à une autre');

		}

	}

	/**
	 * Close, en pause ou complète, une date le dit au visiteur et à la personne connectée sans refus, sans geste. À qui a suivi
	 * la formation, le refus se dit aussi.
	 */
	public function testPublicStatesStayForOthers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$first = TRUE;

		foreach([
			'Inscriptions closes' => function(Course $eCourse, Date $eDate): void {
				$eCourse['enrollmentEndDays'] = 30;
				CourseLib::update($eCourse, ['enrollmentEndDays']);
			},
			'Inscriptions fermées pour le moment' => function(Course $eCourse, Date $eDate): void {
				$eDate['enrollmentPaused'] = TRUE;
				DateLib::update($eDate, ['enrollmentPaused']);
			},
			'Complet' => function(Course $eCourse, Date $eDate): void {
				$this->customizeDate($eDate, ['funding' => new \Set(Course::VIVEA), 'seats' => 1, 'waitingList' => FALSE]);
				$this->enrollConfirmed($eDate, $this->createPerson());
			}
		] as $state => $apply) {

			$eCourse = $this->seedChecked(Course::ACCOUNTANT, first: $first);
			$first = FALSE;

			$eDatePast = $this->createDate($eCourse, -20);
			$eDate = $this->createDate($eCourse, 10);

			$eUserFollowed = $this->createPerson();
			$this->enrollConfirmed($eDatePast, $eUserFollowed);

			$apply($eCourse, $eDate);

			foreach(['le visiteur' => new \user\User(), 'une personne sans refus' => $this->createPerson()] as $case => $eUser) {
				$this->assertEquals($state, DatePublicUi::getSummarySeats($this->readPublicDate($eDate, $eUser)), $state.', dit à '.$case);
				$this->assertEquals([[], []], $this->readPublic($eCourse, $eDate, $eUser)['date'], $state.', sans geste ni refus pour '.$case);
			}

			$this->assertEquals([[], ['Vous avez déjà suivi cette formation.']], $this->readPublic($eCourse, $eDate, $eUserFollowed)['date'], $state.', et le refus à qui l\'a suivie');

		}

	}

	/** Le refus ne coûte rien au visiteur : la même page lit autant de requêtes avec ou sans condition. */
	public function testVisitorReadsNoRefusal(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedChecked(Course::ACCOUNTANT);
		$eDate = $this->createDate($eCourse, 10);

		$this->actAs(new \user\User());

		$this->assertEquals(NULL, DateEnrollmentLib::getUserRefusal($eCourse, new \user\User()));
		$this->assertEquals(0, $this->countQueries(fn() => DateEnrollmentLib::getUserRefusal($eCourse, new \user\User())), 'un visiteur ne lit aucune inscription');

		// Chaque page se lit deux fois : la première remplit les caches du processus, que l'écriture de la formation vide
		$count = function(string $path): int {
			$this->executeView($this->getPublicPath().$path, []);
			return $this->countQueries(fn() => $this->executeView($this->getPublicPath().$path, []));
		};

		$checked = [$count(''), $count('/'.$eDate['id'])];

		$this->actAs($this->eUserAdmin);
		$eCourse['checks'] = new \Set(0);
		CourseLib::update($eCourse, ['checks']);
		$this->actAs(new \user\User());

		$this->assertEquals([$count(''), $count('/'.$eDate['id'])], $checked, 'la liste et la page d\'une date');

	}

	private function getPublicPath(): string {
		return 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'].'/formations';
	}

	private function getPublicUi(bool $embed = FALSE): DatePublicUi {

		$eStructureCommunity = \structure\StructureLib::getById($this->eStructureNetwork['id']);

		return new DatePublicUi($eStructureCommunity, \structure\CommunityLib::getByStructure($eStructureCommunity), $embed);

	}

	/** La date telle que sa page publique la prépare pour `$eUser`. */
	private function readPublicDate(Date $eDate, \user\User $eUser): Date {

		$this->actAs($eUser);
		$data = $this->executeView($this->getPublicPath().'/'.$eDate['id'], []);
		$this->actAs($this->eUserAdmin);

		return $data->e['date'];

	}

	/**
	 * Ce que chaque écran public propose à `$eUser` : les dates dont un lien mène au formulaire, et les refus dits. Le formulaire
	 * rend s'il a un envoi ; celui d'un visiteur lui demande de se connecter, et ne se lit pas ici.
	 *
	 * @return array<string, array{0: int[]|bool, 1: string[]}>
	 */
	private function readPublic(Course $eCourse, Date $eDate, \user\User $eUser): array {

		$ui = $this->getPublicUi();
		$path = $this->getPublicPath();

		$this->actAs($eUser);

		$data = $this->executeView($path, []);
		$list = $ui->getList($data->cCourseDated->find(fn(Course $eCourseDated) => $eCourseDated->is($eCourse)));

		$getSteps = fn(\stdClass $data): string => $ui->getSteps($data->e, $data->step, $data->status, $data->cChapter, $data->cStaff, $data->online, $data->cDateOther);

		$date = $getSteps($this->executeView($path.'/'.$eDate['id'], []));

		$data = $this->executeView($path.'/'.$eDate['id'].'/:side', []);
		$side = $ui->getSide($data->e['date'], $data->cDateOther, $data->online);

		$screens = [
			'list' => [$this->getOffered($list), $this->getRefusalsRead($list)],
			'date' => [$this->getOffered($date), $this->getRefusalsRead($date)],
			'side' => [$this->getOffered($side), $this->getRefusalsRead($side)]
		];

		if($eUser->notEmpty()) {
			$form = $getSteps($this->executeView($path.'/'.$eDate['id'], ['step' => 2]));
			$screens['form'] = [str_contains($form, 'type="submit"'), $this->getRefusalsRead($form)];
		}

		$this->actAs($this->eUserAdmin);

		return $screens;

	}

	/** Les dates dont un lien de l'écran mène au formulaire d'inscription, chacune une fois. */
	private function getOffered(string $html): array {

		preg_match_all('#href="[^"]*/formations/(\d+)\?step=2"#', $html, $matches);

		$dates = array_values(array_unique(array_map(intval(...), $matches[1])));
		sort($dates);

		return $dates;

	}

	/** Les refus que l'écran dit à la personne, un par occurrence. */
	private function getRefusalsRead(string $html): array {

		preg_match_all('#Vous (?:avez déjà suivi|êtes déjà inscrit à une date de) cette formation\.#', $html, $matches);

		return $matches[0];

	}

	private function getUserRefusal(Date $eDate, \user\User $eUser): ?string {
		return DateEnrollmentLib::getCreateElement($eDate, $eUser)['userRefusal'];
	}

	private function attend(DateEnrollment $eDateEnrollment): void {

		$this->actAs($this->eUserAdmin);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('learning/dateEnrollment:doAttend', ['id' => (string)$eDateEnrollment['id']]), 'décor : la personne est notée présente');

	}

	/**
	 * L'écriture de la page publique pour un compte connecté, par le Lib comme dans `testPerson()`, et ses refus.
	 */
	private function createPublic(Date $eDate, \user\User $eUser): array {

		$eDateEnrollment = DateEnrollmentLib::getPublicCreateElement($eDate, $this->eStructureNetwork, $eUser);
		$eDateEnrollment['structure'] = $this->eStructureFarm;
		$eDateEnrollment['trainee'] = DateEnrollment::FARMER;
		$eDateEnrollment['committedAt'] = \Clock::datetime();

		$fw = new \FailWatch();
		DateEnrollmentLib::createPublic($eDateEnrollment);

		return $this->getFails($fw);

	}

}
?>

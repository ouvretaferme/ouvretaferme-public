<?php
namespace learning;

require_once __DIR__.'/LearningReviewFixture.t.php';

/**
 * Une personne agit depuis une page ouverte avant le geste d'un autre (décidé le 2026-12-23) : la route
 * nomme ce qui a changé, au lieu d'une page introuvable qui perd la saisie, et n'écrit rien. Le droit se
 * juge avant et reste une erreur. Un document qui se télécharge ne donne sa phrase qu'à une requête de
 * l'application : son adresse ouverte dans un onglet garde sa page d'erreur.
 *
 * L'inscription passée chez l'organisme est dans `DateEnrollmentExternal.t.php`.
 * L'état relu sous verrou par les Lib est dans `ObjectiveAnswer.t.php`, `DateEnrollmentPersonal.t.php`,
 * `DateEnrollmentVivea.t.php` et `ReviewModerationAdmin.t.php`.
 *
 * Lancement : dev/test package=learning file=EnrollmentOpenPage
 */
class EnrollmentOpenPageTest extends LearningReviewFixtureTest {

	/** Une adresse que personne ne porte : l'absence se vérifie dans la méthode qui s'en sert */
	const ID_ABSENT = 999999999;

	private array $structuresSigningInitial;

	public function setUp(): void {

		parent::setUp();

		$this->structuresSigningInitial = LearningSetting::$structuresSigning;

		// Le PDF passe par un navigateur qui ne voit pas la transaction du test : seul compte ici que la route le demande.
		\main\PdfLib::setBlank(TRUE);

	}

	public function tearDown(): void {

		\main\PdfLib::setBlank(FALSE);

		LearningSetting::$structuresSigning = $this->structuresSigningInitial;

		\user\ThrottleLib::clear('sign-up-ip', getIp());

		parent::tearDown();

	}

	/**
	 * La date a commencé depuis l'ouverture de la page : le niveau de départ ne s'écrit plus, et le refus
	 * ne parle pas d'un niveau à choisir, que la personne avait choisi.
	 */
	public function testLevelStarted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();
		$eDate = $this->createDate($eCourse, 10);
		$objective = $this->writeObjectives($eCourse);

		$eUser = $this->createPerson();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.page-niveau@example.org');

		$send = fn(string $rating) => $this->executePage('learning/dateEnrollment:doLevel', ['id' => (string)$eDateEnrollment['id'], 'rating' => [$objective => $rating]]);
		$sendPublic = fn(string $rating) => $this->executePage($this->getPath().'/inscription/'.$eDateEnrollmentPublic['token'].'/:doLevel', ['rating' => [$objective => $rating]]);
		$getLevels = fn(DateEnrollment $e) => ObjectiveAnswerLib::getBeforeByDateEnrollment($e)->makeArray(fn(ObjectiveAnswer $eObjectiveAnswer) => $eObjectiveAnswer['rating'], preserveKeys: TRUE);

		$this->actAs($eUser);
		$this->assertEquals([\ReloadAction::class, NULL], $send('3'), 'avant la date, le compte donne son niveau');
		$this->actAs(new \user\User());
		$this->assertEquals([\RedirectAction::class, NULL], $sendPublic('3'), 'et la place sans compte aussi');

		$this->actAs($this->eUserAdmin);
		$this->moveDate($eDate, 0, '11:00:00');

		$this->assertEquals([\NotAllowedAction::class, NULL], $send('4'), 'l\'équipe n\'écrit pas le niveau d\'un autre, date commencée ou non');

		$this->actAs($eUser);
		$this->assertRefused('learning\DateEnrollment::levels.closed', $send('4'), 'la date commencée, le compte');
		$this->actAs(new \user\User());
		$this->assertRefused('learning\DateEnrollment::levels.closed', $sendPublic('4'), 'la date commencée, le lien d\'une place sans compte');

		$this->actAs($this->eUserAdmin);
		$this->assertEquals([[$objective => 3], [$objective => 3]], [$getLevels($eDateEnrollment), $getLevels($eDateEnrollmentPublic)], 'les deux niveaux restent ceux d\'avant');

	}

	/**
	 * La personne annule, ou repart payer sa place, pendant que l'équipe corrige sa fiche.
	 */
	public function testPersonalCanceled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();
		$eDate = $this->createDate($eCourse, 10);
		$eUser = $this->createPerson();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);
		$fingerprint = $eDateEnrollment->getPersonalFingerprint();

		$send = fn(string $phone, string $fingerprint) => $this->executePage('learning/dateEnrollment:doUpdatePersonal', ['id' => (string)$eDateEnrollment['id'], 'fingerprint' => $fingerprint, 'phone' => $phone]);

		$this->assertEquals([\ReloadAction::class, NULL], $send('0611111111', $fingerprint), 'inscription ouverte, l\'équipe corrige le téléphone');

		$fingerprint = $this->getLine($eDateEnrollment['id'])->getPersonalFingerprint();

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollment['id']), DateEnrollment::USER);

		$this->assertRefused('DateEnrollment::changed', $send('0622222222', $fingerprint), 'inscription annulée par la personne');

		// Hors de `build()` et du Lib : le tunnel de paiement pose cet état sur la ligne qu'il rouvre, et aucun
		// formulaire de l'équipe ne le construit.
		DateEnrollment::model()->update($this->getLine($eDateEnrollment['id']), ['status' => DateEnrollment::PAYING]);

		$this->assertRefused('DateEnrollment::changed', $send('0622222222', $fingerprint), 'inscription que la personne repaie');

		$this->actAs($eUser);
		$this->assertEquals([\NotAllowedAction::class, NULL], $send('0622222222', $fingerprint), 'la personne elle-même n\'écrit pas par le panneau de l\'équipe');
		$this->actAs($this->eUserAdmin);

		$this->assertEquals('0611111111', $this->getLine($eDateEnrollment['id'])['phone'], 'le téléphone reste celui d\'avant');

		// La formation passée en ligne n'a plus de dates : ce que l'équipe n'a plus n'est pas un geste d'un autre.
		// Hors de `build()`, qui vérifierait qu'une formation à dates garde son type.
		Course::model()->update($this->getCourse($eCourse['id']), ['type' => Course::ONLINE]);

		$this->assertEquals([\NotExpectedAction::class, NULL], $send('0622222222', $fingerprint), 'formation sans dates, la route reste fermée');

	}

	/**
	 * La place ajoutée par l'équipe a changé avant que la personne confirme sa venue : annulée, sa date
	 * passée, son prix posé, ou sa venue confirmée dans un autre onglet.
	 */
	public function testCommitChanged(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();

		$send = function(DateEnrollment $eDateEnrollment): array {

			$this->actAs(new \user\User());

			try {
				return $this->executePage($this->getPath().'/inscription/'.$eDateEnrollment['token'].'/:doCommit', ['commitment' => ['presence', 'cancel', 'conditions']]);
			} finally {
				$this->actAs($this->eUserAdmin);
			}

		};

		$changes = [
			'annulée' => fn(DateEnrollment $e) => DateEnrollmentLib::cancel($e, DateEnrollment::COMMUNITY),
			'dont la date est passée' => fn(DateEnrollment $e) => $this->moveDate($e['date'], -2),
			// Hors de `build()` : la place reçoit un prix à payer, que le panneau de l'équipe n'ouvre que sur une date payante.
			'à payer' => fn(DateEnrollment $e) => DateEnrollment::model()->update($e, ['price' => 50.0]),
		];

		foreach($changes as $case => $change) {

			$eDateEnrollment = $this->seedUncommitted($this->createDate($eCourse, 10));

			$this->assertTrue($eDateEnrollment->acceptCommit(), 'décor : la place '.$case.' attendait sa venue');

			$change($eDateEnrollment);

			$this->assertRefused('learning\DateEnrollment::changed', $send($eDateEnrollment), 'place '.$case);
			$this->assertEquals(NULL, $this->getLine($eDateEnrollment['id'])['committedAt'], 'place '.$case.', la venue n\'est pas confirmée');

		}

		$eDateEnrollment = $this->seedUncommitted($this->createDate($eCourse, 10));

		$this->assertEquals([\RedirectAction::class, NULL], $send($eDateEnrollment), 'place inchangée, la venue se confirme');

		$committedAt = $this->getLine($eDateEnrollment['id'])['committedAt'];
		$this->assertTrue($committedAt !== NULL, 'et s\'écrit');

		$this->setClock(\Clock::date().' 14:00:00');

		$this->assertRefused('learning\DateEnrollment::changed', $send($eDateEnrollment), 'venue confirmée dans un autre onglet');
		$this->assertEquals($committedAt, $this->getLine($eDateEnrollment['id'])['committedAt'], 'la venue garde son heure');

	}

	/**
	 * Un collègue vient de demander l'attestation MSA : la seconde demande le dit et n'écrit rien. Un
	 * blocage levé n'attend plus d'attestation, et la route reste fermée.
	 */
	public function testViveaAttestationRecent(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();
		$this->fundByVivea($eCourse);

		$eUser = $this->createPerson();
		$eDateEnrollment = $this->enrollConfirmed($this->createDate($eCourse, 10), $eUser);
		$post = ['id' => (string)$eDateEnrollment['id']];

		$block = fn(string $block) => $this->executePage('learning/dateEnrollment:doUpdateVivea', $post + ['vivea' => DateEnrollment::FARMER, 'viveaBlock' => $block, 'viveaCapped' => '0']);
		$send = fn() => $this->executePage('learning/dateEnrollment:doMailAttestation', $post);
		$getMailedAt = fn() => $this->getLine($eDateEnrollment['id'])['viveaAttestationMailedAt'];

		$this->assertEquals([\ReloadAction::class, NULL], $block(DateEnrollment::ATTESTATION), 'décor : la place attend une attestation');

		$this->assertEquals([\ReloadAction::class, NULL], $send(), 'la première demande part');

		$mailedAt = $getMailedAt();

		$this->setClock(\Clock::date().' 12:30:00');

		$this->assertRefused('DateEnrollment::attestationRecent', $send(), 'une seconde demande dans l\'heure');
		$this->assertEquals($mailedAt, $getMailedAt(), 'la trace reste celle de la première');

		$this->actAs($eUser);
		$this->assertEquals([\NotAllowedAction::class, NULL], $send(), 'la personne ne se la demande pas');
		$this->actAs($this->eUserAdmin);

		$this->setClock(\Clock::date().' 13:30:00');

		$this->assertEquals([\ReloadAction::class, NULL], $send(), 'l\'heure passée, la demande repart');
		$this->assertTrue($getMailedAt() > $mailedAt, 'avec sa trace');

		$this->assertEquals([\ReloadAction::class, NULL], $block(''), 'décor : le blocage est levé');
		$this->assertEquals([\NotExpectedAction::class, NULL], $send(), 'sans blocage, aucune attestation ne se demande');

	}

	/**
	 * L'équipe dépointe une présence : l'attestation le dit, au bouton resté à l'écran comme par son adresse. L'équipe
	 * qui ouvre celle d'une autre personne n'est pas renvoyée vers l'organisateur, qu'elle est.
	 */
	public function testPresenceAttestationWithdrawn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seed(Course::ONSITE);

		$this->assertEquals([], $this->shareNetwork($eCourse), 'décor : formation ouverte aux membres du réseau');
		$this->writeObjectives($eCourse);

		$eUser = $this->createPerson();
		$eUserManager = $this->createPerson();

		$this->join($eUserManager, $this->eStructureNetwork, 'admin');

		$eDate = $this->createDate($this->getCourse($eCourse['id']), 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);
		$eDateEnrollmentPublic = $this->enrollPublicConfirmed($eDate, 'zztest.page-attestation@example.org');
		$eDateEnrollmentManager = $this->enrollConfirmed($eDate, $eUserManager);
		$this->moveDate($eDate, -2);

		DateEnrollmentLib::attend($this->getLine($eDateEnrollment['id']));
		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentPublic['id']));

		$pathPublic = $this->getPath().'/inscription/'.$eDateEnrollmentPublic['token'].'/attestation';

		$cases = [
			'du compte' => ['formation/date/inscription/'.$eDateEnrollment['id'].'/attestation', $eUser],
			'du lien' => [$pathPublic, new \user\User()],
		];

		foreach($cases as $case => [$path, $eUserReading]) {

			$this->actAs($eUserReading);

			$this->assertEquals([\PdfAction::class, NULL], $this->readOutcome($path, [], 'ajax'), 'présence pointée, l\'attestation '.$case.' se télécharge');

		}

		$this->actAs($this->eUserAdmin);

		DateEnrollmentLib::unattend($this->getLine($eDateEnrollment['id']));
		DateEnrollmentLib::unattend($this->getLine($eDateEnrollmentPublic['id']));

		foreach($cases as $case => [$path, $eUserReading]) {

			$this->actAs($eUserReading);

			foreach(['ajax', 'http'] as $requestedWith) {
				$this->assertRefused('learning\DateEnrollment::attestationUnavailable', $this->readOutcome($path, [], $requestedWith), 'présence dépointée, l\'attestation '.$case.', '.$requestedWith);
			}

		}

		$eUserStranger = $this->createPerson();

		foreach(['ajax', 'http'] as $requestedWith) {

			$this->actAs($eUserManager);

			$this->assertRefused('learning\DateEnrollment::attestationUnavailableOther', $this->readOutcome($cases['du compte'][0], [], $requestedWith), 'l\'équipe, l\'attestation d\'une personne, '.$requestedWith);
			$this->assertRefused('learning\DateEnrollment::attestationUnavailable', $this->readOutcome('formation/date/inscription/'.$eDateEnrollmentManager['id'].'/attestation', [], $requestedWith), 'l\'équipe, sa propre attestation, '.$requestedWith);

			$this->actAs($eUserStranger);

			$this->assertEquals([\NotAllowedAction::class, NULL], $this->readOutcome($cases['du compte'][0], [], $requestedWith), 'une autre personne n\'apprend pas qu\'elle a été retirée, '.$requestedWith);
			$this->assertEquals([\ViewAction::class, NULL], $this->readOutcome($this->getPath().'/inscription/zzTestJetonInconnu/attestation', [], $requestedWith), 'ni qui essaie un jeton, '.$requestedWith);

		}

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * La date est annulée ou passée depuis l'ouverture du formulaire public : l'envoi le dit, avec ou sans
	 * compte, et n'inscrit personne. En pause aussi, elle ne promet pas de rouvrir.
	 */
	public function testPublicDateClosed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();

		$eDateOpen = $this->createDate($eCourse, 10);
		$eDateCanceled = $this->createDate($eCourse, 10);
		$eDatePast = $this->createDate($eCourse, 10);

		foreach([$eDateCanceled, $eDatePast] as $eDate) {
			$eDate['enrollmentPaused'] = TRUE;
			DateLib::update($eDate, ['enrollmentPaused']);
		}

		DateLib::cancel(DateLib::getById($eDateCanceled['id']));
		$this->moveDate($eDatePast, -1);

		$users = [
			'sans compte' => new \user\User(),
			'avec un compte' => $this->createPerson(),
		];

		foreach($users as $case => $eUser) {

			$this->actAs($eUser);

			foreach(['annulée' => $eDateCanceled, 'passée' => $eDatePast] as $label => $eDate) {
				$this->assertRefused('learning\DateEnrollment::closed', $this->enrollPublic($eDate, 'zztest.page-date@example.org'), 'date '.$label.', '.$case);
			}

		}

		$this->actAs(new \user\User());
		$this->assertEquals([\ViewAction::class, NULL], $this->enrollPublic($eDateOpen, 'zztest.page-date@example.org'), 'une date ouverte prend l\'inscription');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals([1, 0, 0], array_map(fn(Date $eDate) => DateEnrollment::model()->whereDate($eDate)->count(), [$eDateOpen, $eDateCanceled, $eDatePast]), 'aucune ligne sur les dates fermées');

	}

	/**
	 * Un compte s'est inscrit dans un autre onglet : le formulaire resté ouvert le dit, et sa première
	 * inscription garde ses réponses. Une date annulée depuis donne la même phrase.
	 */
	public function testPublicAlreadyEnrolled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();
		$eDate = $this->createDate($eCourse, 10);

		$eUser = $this->createPerson();

		$this->actAs($eUser);

		$this->assertEquals([\ViewAction::class, NULL], $this->enrollPublic($eDate, 'zztest.page-double@example.org'), 'le compte s\'inscrit');

		$eDateEnrollment = DateEnrollmentLib::getByDateAndUser($eDate, $eUser);

		$this->assertRefused('learning\DateEnrollment::closed', $this->enrollPublic($eDate, 'zztest.page-double@example.org', DateEnrollment::EMPLOYEE), 'second envoi');

		DateLib::cancel(DateLib::getById($eDate['id']));

		$this->assertRefused('learning\DateEnrollment::closed', $this->enrollPublic($eDate, 'zztest.page-double@example.org', DateEnrollment::EMPLOYEE), 'date annulée depuis');

		$this->actAs($this->eUserAdmin);

		$cDateEnrollment = DateEnrollment::model()
			->select(['id', 'trainee', 'token', 'createdAt'])
			->whereDate($eDate)
			->getCollection();

		$this->assertEquals(1, $cDateEnrollment->count(), 'une seule inscription');
		$this->assertEquals([$eDateEnrollment['id'], DateEnrollment::FARMER, $eDateEnrollment['token'], $eDateEnrollment['createdAt']], [
			$cDateEnrollment->first()['id'],
			$cDateEnrollment->first()['trainee'],
			$cDateEnrollment->first()['token'],
			$cDateEnrollment->first()['createdAt'],
		], 'la première, telle qu\'elle était');

	}

	/**
	 * La formation demande des critères depuis l'ouverture du formulaire : un visiteur, qui n'a pas de
	 * structure à juger, lit qu'il lui faut un compte. La date n'est pas fermée, la phrase ne le dit donc
	 * pas, sauf quand elle l'est aussi.
	 */
	public function testPublicChecksAdded(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();

		$eDate = $this->createDate($eCourse, 10);
		$eDateCanceled = $this->createDate($eCourse, 10);

		DateLib::cancel(DateLib::getById($eDateCanceled['id']));

		// Posés sans la route `doUpdateChecks`, que `CourseChecks.t.php` éprouve.
		$eCourse = CourseLib::getById($eCourse['id']);
		$eCourse['checks'] = new \Set(Course::HAS_SALE);
		CourseLib::update($eCourse, ['checks']);

		$this->actAs(new \user\User());

		$this->assertRefused('learning\DateEnrollment::accountRequired', $this->enrollPublic($eDate, 'zztest.page-criteres@example.org'), 'date ouverte');
		$this->assertRefused('learning\DateEnrollment::closed', $this->enrollPublic($eDateCanceled, 'zztest.page-criteres@example.org'), 'date annulée');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals(0, DateEnrollment::model()->whereDate('IN', [$eDate['id'], $eDateCanceled['id']])->count(), 'aucune inscription');

		$eCourse['checks'] = new \Set();
		CourseLib::update($eCourse, ['checks']);

		$this->actAs(new \user\User());
		$this->assertEquals([\ViewAction::class, NULL], $this->enrollPublic($eDate, 'zztest.page-criteres@example.org'), 'sans critère, l\'envoi passe');
		$this->actAs($this->eUserAdmin);

	}

	/**
	 * La formation est dépubliée pendant que la personne s'inscrit ou crée son compte. Une formation
	 * absente et une formation restée en brouillon répondent exactement comme elle : un identifiant forgé
	 * n'apprend pas qu'un brouillon existe. Aucun compte ni aucune inscription n'est créé.
	 */
	public function testUnpublished(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourseDated] = $this->seedCatalog();

		$eDate = $this->createDate($eCourseDated, 10);
		$eDateDraft = $this->createDate($this->createCourse($this->eStructureNetwork, Course::DRAFT, Course::PRIVATE, type: Course::ONSITE), 10);

		$eCourse = $this->createCourse(new \structure\Structure(), Course::PUBLISHED, Course::ACCEPTED);
		$this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzTest leçon', 10);

		$eCourseDraft = $this->createCourse(new \structure\Structure(), Course::DRAFT, Course::ACCEPTED);
		$this->createLessonWritten($this->createChapter($eCourseDraft, 'zzTest module'), 'zzTest leçon', 10);

		$this->assertTrue(CourseLib::getById(self::ID_ABSENT)->empty() and DateLib::getById(self::ID_ABSENT)->empty(), 'décor : aucune formation ni date à l\'identifiant absent');

		$this->setStatus([$eCourseDated, $eCourse], Course::DRAFT);

		$email = 'zztest.page-depubliee@example.org';

		$ids = [
			'dépubliée' => [$eCourse['id'], $eDate['id']],
			'en brouillon' => [$eCourseDraft['id'], $eDateDraft['id']],
			'absente' => [self::ID_ABSENT, self::ID_ABSENT],
		];

		$routes = [
			'inscription d\'un compte' => [$this->eUserReader, fn(int $course, int $date) => $this->enrollOnline($course)],
			'création d\'un compte' => [new \user\User(), fn(int $course, int $date) => $this->createAccount((string)$course, $email)],
			'inscription à une date' => [new \user\User(), fn(int $course, int $date) => $this->enrollPublic(new Date(['id' => $date]), $email)],
		];

		$accounts = \user\User::model()->count();

		foreach($routes as $route => [$eUser, $send]) {

			$this->actAs($eUser);

			$outcomes = [];

			foreach($ids as $case => [$course, $date]) {
				$outcomes[$case] = $send($course, $date);
				$this->assertRefused('learning\Course::unpublished', $outcomes[$case], $route.', formation '.$case);
			}

			$this->assertTrue($outcomes['dépubliée'] === $outcomes['en brouillon'] and $outcomes['en brouillon'] === $outcomes['absente'], $route.' : les trois réponses sont la même');

		}

		$this->actAs($this->eUserReader);
		$this->assertEquals([\NotExpectedAction::class, NULL], $this->executePage('learning/enrollment:create', ['course' => (string)$eCourse['id']], 'GET'), 'le panneau d\'une formation dépubliée ne s\'ouvre pas');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals([$accounts, 0, 0, 0], [
			\user\User::model()->count(),
			Enrollment::model()->whereCourse('IN', [$eCourse['id'], $eCourseDraft['id']])->count(),
			DateEnrollment::model()->whereDate('IN', [$eDate['id'], $eDateDraft['id']])->count(),
			DateEnrollment::model()->whereEmail($email)->count(),
		], 'ni compte ni inscription');

		$this->setStatus([$eCourseDated, $eCourse], Course::PUBLISHED);

		$this->actAs($this->eUserReader);
		$this->assertEquals([\RedirectAction::class, NULL], $this->enrollOnline($eCourse['id']), 'republiée, la formation inscrit le compte');
		$this->actAs(new \user\User());
		$this->assertEquals([\ViewAction::class, NULL], $this->enrollPublic($eDate, $email), 'et la date, la personne sans compte');
		$this->assertEquals([\RedirectAction::class, NULL], $this->createAccount((string)$eCourse['id'], $email), 'et le compte se crée depuis elle');
		$this->actAs(new \user\User());
		$this->assertEquals([\RedirectAction::class, NULL], $this->createAccount(NULL, 'zztest.page-catalogue@example.org'), 'le catalogue, qui ne poste aucune formation, crée le compte');

		$this->actAs($this->eUserAdmin);

	}

	/**
	 * L'équipe d'une formation en brouillon la commence depuis sa fiche : la phrase de la formation dépubliée
	 * ne s'adresse qu'à qui ne la lit pas.
	 */
	public function testDraftOpenToItsTeam(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureNetwork, Course::DRAFT, Course::PRIVATE);
		$this->createLessonWritten($this->createChapter($eCourse, 'zzTest module'), 'zzTest leçon', 10);

		$this->actAs($this->eUserReader);
		$this->assertRefused('learning\Course::unpublished', $this->enrollOnline($eCourse['id']), 'un compte étranger au réseau, sur son brouillon');

		$this->actAs($this->eUserAdmin);
		$this->assertEquals([\RedirectAction::class, NULL], $this->enrollOnline($eCourse['id']), 'l\'administrateur du réseau commence son brouillon');

		$this->assertEquals([$this->eUserAdmin['id']], array_values(Enrollment::model()->select('user')->whereCourse($eCourse)->getColumn('user')->getIds()), 'seule son inscription s\'écrit');

	}

	/**
	 * Une formation publiée mais réservée ne se dit pas : le compte qui n'a pas à la lire garde l'erreur.
	 */
	public function testReservedStaysAnError(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->getCommunity(self::COMMUNITY_EDUCATION), Course::PUBLISHED, Course::PRIVATE);

		$eUser = $this->createUser('zztest.page-reservee@example.org');

		$this->actAs($eUser);
		$this->assertEquals([\NotExpectedAction::class, NULL], $this->enrollOnline($eCourse['id']), 'l\'inscription d\'un compte étranger au groupe');

		$this->actAs(new \user\User());
		$this->assertEquals([\NotExpectedAction::class, NULL], $this->createAccount((string)$eCourse['id'], 'zztest.page-reservee-compte@example.org'), 'la création d\'un compte');

		$this->actAs($this->eUserAdmin);

		$this->assertEquals([0, 0], [
			Enrollment::model()->whereCourse($eCourse)->count(),
			\user\User::model()->whereEmail('zztest.page-reservee-compte@example.org')->count()
		], 'ni compte ni inscription');

	}

	/**
	 * Un collègue annule la date dont la liste des inscrits est ouverte, ou la passe à l'électronique : la
	 * feuille et le journal de l'émargement le disent chacun par sa phrase, au bouton comme par leur adresse.
	 */
	public function testSheetUnavailable(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();

		LearningSetting::$structuresSigning = [$this->eStructureNetwork['id']];

		$eDate = $this->createDate($eCourse, 1);
		$eDatePaper = $this->createDate($eCourse, 1);
		$eUser = $this->createPerson();

		$this->enrollConfirmed($eDate, $eUser);
		$this->enrollConfirmed($eDatePaper, $eUser);

		$fw = new \FailWatch();

		DateLib::switchSigning($eDate, Date::ELECTRONIC);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('passage en électronique refusé : '.json_encode($this->getFails($fw))));

		$getPath = fn(Date $eDate, string $document) => 'formation/date/'.$eDate['id'].'/'.$document;

		$this->assertRefused('learning\Date::sheetUnavailable', $this->readOutcome($getPath($eDate, 'emargement'), [], 'ajax'), 'date passée à l\'électronique par un collègue, la feuille papier');

		// Hors de `build()` et du Lib : clore demande une date commencée et une contresignature, que `DateSignature.t.php` éprouve.
		Date::model()->update(DateLib::getById($eDate['id']), ['signingClosedAt' => \Clock::datetime()]);

		$this->assertEquals([\PdfAction::class, NULL], $this->readOutcome($getPath($eDatePaper, 'emargement'), [], 'ajax'), 'date planifiée, la feuille papier se télécharge');
		$this->assertEquals([\PdfAction::class, NULL], $this->readOutcome($getPath($eDate, 'emargement'), [], 'ajax'), 'l\'émargement clos, la feuille signée aussi');
		$this->assertEquals([\DataAction::class, NULL], $this->readOutcome($getPath($eDate, 'journal'), [], 'ajax'), 'et son journal');

		foreach(['ajax', 'http'] as $requestedWith) {
			$this->assertRefused('learning\Date::signingJournalUnavailable', $this->readOutcome($getPath($eDatePaper, 'journal'), [], $requestedWith), 'date sur papier, le journal, '.$requestedWith);
		}

		DateLib::cancel(DateLib::getById($eDate['id']));
		DateLib::cancel(DateLib::getById($eDatePaper['id']));

		$logs = DateSigningLog::model()->whereDate($eDate)->count();

		$paths = [
			'la feuille papier' => [$getPath($eDatePaper, 'emargement'), 'learning\Date::sheetUnavailable'],
			'la feuille signée' => [$getPath($eDate, 'emargement'), 'learning\Date::sheetUnavailable'],
			'le journal' => [$getPath($eDate, 'journal'), 'learning\Date::signingJournalUnavailable'],
		];

		foreach($paths as $label => [$path, $fqn]) {

			foreach(['ajax', 'http'] as $requestedWith) {

				$this->assertRefused($fqn, $this->readOutcome($path, [], $requestedWith), 'date annulée, '.$label.', '.$requestedWith);

				$this->actAs($eUser);
				$this->assertEquals([\NotAllowedAction::class, NULL], $this->readOutcome($path, [], $requestedWith), 'une personne inscrite n\'apprend rien sur '.$label.', '.$requestedWith);
				$this->actAs($this->eUserAdmin);

			}

		}

		$this->assertEquals($logs, DateSigningLog::model()->whereDate($eDate)->count(), 'aucun téléchargement refusé n\'entre au journal');

	}

	/**
	 * L'équipe de Ouvretaferme masque l'avis pendant que son auteur le réécrit, par son compte ou par le
	 * lien de son inscription.
	 */
	public function testReviewHidden(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCatalog();

		$eUser = $this->createPerson();
		$this->followDate($eCourse, $eUser);
		$this->assertEquals([\ReloadAction::class, NULL], $this->writeReview($eCourse, $eUser, 4, 'zzTest avis du compte'), 'décor : l\'avis du compte');

		$eDate = $this->createDate($eCourse, 10);
		$eDateEnrollment = $this->enrollPublicConfirmed($eDate, 'zztest.page-avis@example.org');
		$this->moveDate($eDate, -3);

		$eReview = $this->getReview($eCourse, $eUser);

		$send = fn(string $text) => $this->executePage('learning/review:doUpdate', ['id' => (string)$eReview['id'], 'rating' => '1', 'text' => $text]);
		$sendPublic = fn(string $rating, string $text) => $this->executePage($this->getPath().'/inscription/'.$eDateEnrollment['token'].'/avis/:doReview', ['rating' => $rating, 'text' => $text]);

		$this->actAs(new \user\User());
		$this->assertEquals([\ViewAction::class, NULL], $sendPublic('4', 'zzTest avis du lien'), 'décor : l\'avis du lien');
		$this->actAs($this->eUserAdmin);

		$eReviewPublic = ReviewLib::getByDateEnrollment($eDateEnrollment);
		$reviews = [$eReview['id'], $eReviewPublic['id']];

		$getContents = fn() => array_map(fn(int $id) => [$this->getReviewById($id)['rating'], $this->getReviewById($id)['text'], $this->getReviewById($id)['status']], $reviews);

		foreach($reviews as $id) {
			// Par le Lib : la page d'administration qui le masque n'est pas publiée
			$eReviewJudged = ReviewLib::getById($id);
			$eReviewJudged['hideReason'] = 'zzTest propos injurieux';
			ReviewLib::hide($eReviewJudged);
		}

		$this->assertEquals([\NotAllowedAction::class, NULL], $send('zzTest réécrit'), 'l\'équipe ne réécrit pas l\'avis d\'un autre');

		$this->actAs($eUser);
		$this->assertRefused('Review::updateHidden', $send('zzTest réécrit'), 'l\'auteur, par son compte');
		$this->actAs(new \user\User());
		$this->assertRefused('Review::updateHidden', $sendPublic('1', 'zzTest réécrit'), 'l\'auteur, par son lien');
		$this->actAs($this->eUserAdmin);

		$this->assertEquals([[4, 'zzTest avis du compte', Review::HIDDEN], [4, 'zzTest avis du lien', Review::HIDDEN]], $getContents(), 'les deux avis restent tels que l\'équipe les a jugés');

		foreach($reviews as $id) {
			ReviewLib::show(ReviewLib::getById($id));
		}

		$this->actAs($eUser);
		$this->assertEquals([\ReloadAction::class, NULL], $send('zzTest réécrit'), 'réaffiché, le compte le réécrit');
		$this->actAs(new \user\User());
		$this->assertEquals([\ViewAction::class, NULL], $sendPublic('1', 'zzTest réécrit'), 'et le lien aussi');
		$this->actAs($this->eUserAdmin);

		$this->assertEquals([[1, 'zzTest réécrit', Review::PUBLISHED], [1, 'zzTest réécrit', Review::PUBLISHED]], $getContents(), 'les deux réécritures sont enregistrées');

	}

	/**
	 * Le refus par son nom, et la phrase qui l'affiche : un nom qu'`AlertUi` ne connait pas ne montre rien.
	 */
	private function assertRefused(string $fqn, array $outcome, string $case): void {

		$this->assertEquals([\FailAction::class, $fqn], $outcome, $case.' : le refus dit ce qui a changé');
		$this->assertTrue(is_string(AlertUi::getError(str_replace('learning\\', '', $fqn))), $case.' : et sa phrase est écrite');

	}

	/**
	 * Un objectif sur la fiche technique de la formation, écrit par son panneau. Rend son identifiant.
	 */
	private function writeObjectives(Course $eCourse): int {

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/course:doUpdateDetails', [
			'id' => (string)$eCourse['id'],
			'objectiveList' => ['posted' => '1', 'id' => [''], 'label' => ['zzTest Régler une bineuse']],
		]), 'décor : l\'objectif de la formation');

		return ObjectiveLib::getByCourse($eCourse)->first()['id'];

	}

	/**
	 * La place sans compte que l'équipe ajoute, qui n'a pas encore confirmé sa venue.
	 */
	private function seedUncommitted(Date $eDate): DateEnrollment {

		$eDateEnrollment = $this->enrollPublicConfirmed($eDate, 'zztest.page-venue-'.$eDate['id'].'@example.org');

		// Hors de `build()` : aucun formulaire de la personne ne vide un engagement, que `createByCommunity()` laisse vide.
		DateEnrollment::model()->update($eDateEnrollment, ['committedAt' => NULL]);

		return $this->getLine($eDateEnrollment['id']);

	}

	/**
	 * @param Course[] $courses
	 */
	private function setStatus(array $courses, string $status): void {

		foreach($courses as $eCourse) {

			// Hors de `build()`, comme `createCourse()` le pose : il vérifierait que la formation est classée et
			// complète, ce que le cas n'éprouve pas.
			$eCourse['status'] = $status;
			CourseLib::update($eCourse, ['status']);

		}

	}

	private function enrollOnline(int $course): array {
		return $this->executePage('learning/enrollment:doCreate', ['course' => (string)$course, 'structure' => ''] + self::PERSONAL);
	}

	private function enrollPublic(Date $eDate, string $email, string $trainee = DateEnrollment::FARMER): array {

		return $this->executePage($this->getPath().'/formations/'.$eDate['id'].'/:doCreate', [
			'firstName' => 'Zztest',
			'lastName' => 'Page',
			'email' => $email,
			'structureName' => 'zzTest structure',
			'structure' => '',
			'trainee' => $trainee,
			'commitment' => ['presence', 'cancel', 'conditions'],
		] + self::PERSONAL);

	}

	/**
	 * Le panneau du compte, qui poste sa formation, ou la page du catalogue, qui n'en poste aucune.
	 */
	private function createAccount(?string $course, string $email): array {

		return $this->executePage('learning/account:doCreate', (($course === NULL) ? [] : ['course' => $course]) + [
			'type' => \user\User::PRIVATE,
			'firstName' => 'zzTest',
			'lastName' => 'Compte',
			'email' => $email,
			'deliveryCountry' => \user\CountryLib::getByCode('FR')['id'],
			'password' => 'zzTest-mot-de-passe',
			'tos' => '1'
		]);

	}

	private function getPath(): string {
		return 'reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'];
	}

}
?>

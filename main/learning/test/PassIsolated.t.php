<?php
namespace learning;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les passes automatiques des formations : un élément qui lève ne prive pas les suivants de leur tour, et le passage
 * d'après le reprend. La passe de 4 h 15 enchaine cinq traitements : un paiement qui ne se purge pas n'empêche ni
 * l'anonymisation ni les effacements qui la suivent.
 *
 * La panne vient d'une seconde connexion, qui tient une ligne du premier élément : son écriture attend, puis lève. Le
 * test tourne hors de toute transaction, comme les passes : sous celle d'un appelant, `StructureLib::runIsolated()` laisse
 * remonter l'exception. Ses lignes sont donc écrites pour de bon, puis effacées par leur identifiant.
 *
 * Les passes lisent toute la base : l'horloge est posée en 2010, avant la plus ancienne ligne des formations, et le seul
 * réseau à anonymiser est celui que le test crée. En dev, `SendLib::send()` n'écrit rien pour une adresse en `example.org`.
 *
 * Lancement : dev/test package=learning file=PassIsolated
 */
class PassIsolatedTest extends \Test {

	use \structure\PageReplayFixture;

	private const string NAME = 'zzTest passes isolées';

	private const string NOW = '2010-06-10 12:00:00';

	// Finie depuis plus de `LearningSetting::ANONYMIZE_YEARS` ans, et de `DateCertificate::KEEP_YEARS` ans
	private const string OLD = '2003-03-10';

	private \mysqli $mysqli;

	private array $structuresAnonymizedInitial;

	private \structure\Structure $eStructure;
	private ?\structure\Role $eRole;

	private Course $eCourse;

	public function setUp(): void {

		$this->structuresAnonymizedInitial = LearningSetting::$structuresAnonymized;

		$this->setClock(self::NOW);
		$this->eRole = NULL;

		// Un processus tué avant tearDown() laisse ses lignes
		$this->clean();

		// Le décor s'insère sans les Lib ni build(), ici et plus bas : une date de 2010 est passée pour les formulaires, qui
		// la refusent, et les passes n'en lisent que ces colonnes
		$this->eStructure = new \structure\Structure([
			'name' => self::NAME,
			'legalEmail' => 'zztest.passes@example.org',
			'type' => \structure\Structure::COMMUNITY,
			'communityType' => \structure\Structure::NETWORK,
			'status' => \structure\Structure::ACTIVE,
		]);

		\structure\Structure::model()->insert($this->eStructure);

		$eCommunity = new \structure\Community([
			'structure' => $this->eStructure,
			'fqn' => 'zztest-passes-isolees',
		]);

		\structure\Community::model()->insert($eCommunity);

		$eFeature = new \structure\Feature([
			'structure' => $this->eStructure,
			'hasCommunityLearning' => TRUE,
		]);

		\structure\Feature::model()->insert($eFeature);

		$this->eCourse = $this->createCourse();

		LearningSetting::$structuresAnonymized = [$this->eStructure['id']];

		$database = DateEnrollment::model()->pdo();

		$this->mysqli = new \mysqli($database->getParam('host'), $database->getParam('login'), $database->getParam('password'), DateEnrollment::model()->getDatabase(), (int)$database->getParam('port'));

	}

	public function tearDown(): void {

		LearningSetting::$structuresAnonymized = $this->structuresAnonymizedInitial;

		$this->mysqli->close();

		DateEnrollment::model()->closeTestTransaction();
		$this->clean();

	}

	public function testRemind(): void {

		$eDate = $this->createDate('2010-06-11');
		$enrollments = [$this->enroll($eDate), $this->enroll($eDate)];

		$this->checkPass(
			'Rappel de l\'inscription #'.$enrollments[0]['id'],
			$enrollments[0],
			fn() => DateEnrollmentLib::remind(),
			fn() => $this->getFilled($enrollments, 'remindedAt')
		);

	}

	public function testInvite(): void {

		$eDate = $this->createDate('2010-06-09');
		$enrollments = [$this->enroll($eDate), $this->enroll($eDate)];

		$this->checkPass(
			'Invitation à donner son avis, inscription #'.$enrollments[0]['id'],
			$enrollments[0],
			fn() => DateEnrollmentLib::invite(DateEnrollment::model()
				->select(DateEnrollment::getSelection())
				->whereId('IN', new \Collection($enrollments))
				->sort('id')
				->getCollection()),
			fn() => $this->getFilled($enrollments, 'reviewMailedAt')
		);

	}

	public function testPurgePaying(): void {

		$eDate = $this->createDate('2010-07-01');
		$enrollments = [$this->enroll($eDate, DateEnrollment::PAYING), $this->enroll($eDate, DateEnrollment::PAYING)];

		$this->checkPass(
			'Purge du paiement abandonné, inscription #'.$enrollments[0]['id'],
			$enrollments[0],
			fn() => DateEnrollmentLib::purgePaying(),
			fn() => $this->getDeleted($enrollments)
		);

	}

	public function testAnonymize(): void {

		$eDate = $this->createDate(self::OLD);
		$enrollments = [$this->enroll($eDate), $this->enroll($eDate)];

		$this->checkPass(
			'Anonymisation de l\'inscription #'.$enrollments[0]['id'],
			$enrollments[0],
			fn() => DateEnrollmentLib::anonymizeAll(),
			fn() => $this->getFilled($enrollments, 'anonymizedAt')
		);

	}

	public function testPurgeDiagnostics(): void {

		$diagnostics = [$this->createDiagnostic(), $this->createDiagnostic()];

		$this->checkPass(
			'Purge du diagnostic #'.$diagnostics[0]['id'],
			$diagnostics[0],
			fn() => DiagnosticLib::purgeAnonymized(),
			fn() => $this->getDeleted($diagnostics)
		);

	}

	public function testPurgeSheets(): void {

		$eDate = $this->createDate(self::OLD);
		$sheets = [$this->createSheet($eDate, 'a'), $this->createSheet($eDate, 'b')];

		$this->checkPass(
			'Purge de la feuille d\'émargement #'.$sheets[0]['id'],
			$sheets[0],
			fn() => DateSheetLib::purgeAnonymized(),
			fn() => $this->getDeleted($sheets)
		);

	}

	public function testPurgeSignatures(): void {

		$dates = [$this->createDate(self::OLD), $this->createDate(self::OLD)];
		$signatures = [$this->createSignature($dates[0]), $this->createSignature($dates[1])];

		$this->checkPass(
			'Purge des signatures, date #'.$dates[0]['id'],
			$signatures[0],
			fn() => DateSignatureLib::purgeAnonymized(),
			fn() => $this->getDeleted($signatures)
		);

	}

	public function testPurgeCertificatesPending(): void {

		$dates = [];

		foreach(['a', 'b'] as $letter) {

			$dates[] = $this->createDate('2010-05-03', [
				'certificateHash' => $this->getHash($letter),
				'certificateName' => 'zzTest.pdf',
				'certificateUploadedAt' => '2010-05-04 10:00:00',
			]);

		}

		$this->checkPass(
			'Purge du dépôt de certificats, date #'.$dates[0]['id'],
			$dates[0],
			fn() => DateCertificateLib::purge(),
			fn() => array_map(fn(bool $filled) => $filled === FALSE, $this->getFilled($dates, 'certificateHash'))
		);

	}

	public function testPurgeCertificatesMailed(): void {

		$eDate = $this->createDate(self::OLD);
		$certificates = [$this->createCertificate($eDate, 2, 'a'), $this->createCertificate($eDate, 3, 'b')];

		$this->checkPass(
			'Purge du certificat #'.$certificates[0]['id'],
			$certificates[0],
			fn() => DateCertificateLib::purge(),
			fn() => $this->getDeleted($certificates)
		);

	}

	/** Chaque formation se dit sur place et sa seule date, finie il y a une heure, s'est tenue à distance. */
	public function testSynchronizeType(): void {

		$courses = [$this->eCourse, $this->createCourse()];

		foreach($courses as $eCourse) {

			$eDate = $this->createDate('2010-06-10', ['course' => $eCourse, 'endAt' => '2010-06-10 11:00:00']);

			$eDateSequence = new DateSequence([
				'date' => $eDate,
				'startAt' => $eDate['startAt'],
				'endAt' => $eDate['endAt'],
				'mode' => DateSequence::REMOTE,
			]);

			DateSequence::model()->insert($eDateSequence);

		}

		$this->checkPass(
			'Type de la formation #'.$courses[0]['id'],
			$courses[0],
			fn() => CourseLib::synchronizeTypeOfEnded(),
			fn() => array_map(fn(string $type) => $type === Course::REMOTE, $this->getValues($courses, 'type')),
			returned: NULL
		);

	}

	/** Le réseau n'a aucun membre : l'annonce se marque et n'écrit à personne. */
	public function testAnnounce(): void {

		$shares = [$this->createShare($this->eCourse), $this->createShare($this->createCourse())];

		$this->checkPass(
			'Annonce de la formation #'.$this->eCourse['id'],
			$shares[0],
			fn() => ShareLib::announceOpened(),
			fn() => $this->getFilled($shares, 'announcedAt'),
			returned: 0
		);

	}

	/**
	 * Une mise en file qui échoue au second membre défait les marques du premier : le passage suivant prévient les deux,
	 * une fois chacun. Le premier membre est hors de `MailSetting::$devSendOnly`, son envoi passe sans rien écrire ; celui
	 * du second tombe sur un nom d'expéditeur que la colonne refuse.
	 */
	public function testAnnounceFailedMailLeavesNoMark(): void {

		$eShare = $this->createShare($this->eCourse);
		$users = [$this->createMember('un'), $this->createMember('deux')];

		$count = fn(): int => Announcement::model()->whereCourse($this->eCourse)->count();

		$devSendOnly = \mail\MailSetting::$devSendOnly;
		$emailName = \mail\MailSetting::$emailName;
		\mail\MailSetting::$devSendOnly = [$users[1]['email']];
		\mail\MailSetting::$emailName = str_repeat('z', 300);

		try {

			[$sent, $warnings] = $this->playWithShortWait(fn() => ShareLib::announceOpened());

			$this->assertEquals(0, $sent, 'la passe ne compte pas l\'annonce en échec');
			$this->assertEquals(1, count($warnings), 'un avertissement : '.implode(' | ', $warnings));
			$this->assertTrue(str_starts_with($warnings[0] ?? '', 'Annonce de la formation #'.$this->eCourse['id'].':'), $warnings[0] ?? 'aucun');
			$this->assertEquals([[FALSE], 0], [$this->getFilled([$eShare], 'announcedAt'), $count()], 'ni l\'annonce ni aucun membre n\'est marqué');

		} finally {
			\mail\MailSetting::$emailName = $emailName;
			\mail\MailSetting::$devSendOnly = $devSendOnly;
		}

		$this->assertEquals([2, []], $this->playWithShortWait(fn() => ShareLib::announceOpened()), 'le passage suivant prévient les deux');
		$this->assertEquals([[TRUE], 2], [$this->getFilled([$eShare], 'announcedAt'), $count()], 'et les marque');
		$this->assertEquals([0, []], $this->playWithShortWait(fn() => ShareLib::announceOpened()), 'sans les reprendre ensuite');

	}

	/** La passe de 9 h rappelle qui ne l'a pas été à 7 h 30, et lui seul. */
	public function testMorningPassRemindsWhoWasMissed(): void {

		$eDate = $this->createDate('2010-06-11');
		$enrollments = [$this->enroll($eDate), $this->enroll($eDate)];

		// Hors de `build()` : la passe de 7 h 30 a rappelé la première personne, puis est tombée
		DateEnrollment::model()->update($enrollments[0], ['remindedAt' => '2010-06-10 07:30:00']);

		$thrown = $this->replayPage('learning/cron/dateEnrollment', 'invite', 'GET', new \user\User(), []);

		$this->assertTrue($thrown instanceof \structure\ReplayWithoutActionException, 'la page va au bout : '.$this->describeThrown($thrown));
		$this->assertEquals([TRUE, TRUE], $this->getFilled($enrollments, 'remindedAt'), 'les deux sont rappelées');
		$this->assertEquals('2010-06-10 07:30:00', $this->getValues($enrollments, 'remindedAt')[0], 'la première garde son rappel');

	}

	/**
	 * Deux passes de rappel au même moment : la seconde lit la personne avant que la première ne la marque, attend sa ligne,
	 * puis la trouve rappelée et ne compte aucun e-mail.
	 */
	public function testRemindTwoPassesAtOnce(): void {

		$eDateEnrollment = $this->enroll($this->createDate('2010-06-11'));

		// L'autre passe : une écriture qui prend la ligne, la garde une seconde et demie, puis se valide seule
		$this->mysqli->query('UPDATE '.DateEnrollment::model()->getTable().' SET remindedAt = IF(SLEEP(1.5) = 0, \'2010-06-10 07:30:00\', NULL) WHERE id = '.$eDateEnrollment['id'], MYSQLI_ASYNC);

		usleep(300000);

		$this->assertEquals(1, DateEnrollmentLib::getRemindable()->count(), 'décor : la seconde passe la lit encore à rappeler');
		$this->assertEquals(0, DateEnrollmentLib::remind(), 'elle ne la rappelle pas');

		$this->assertTrue($this->mysqli->reap_async_query(), 'décor : l\'autre passe a écrit');
		$this->assertEquals('2010-06-10 07:30:00', $this->getValues([$eDateEnrollment], 'remindedAt')[0], 'le rappel est celui de la première');

	}

	/** La page de 4 h 15 : son premier traitement échoue sur sa seule ligne, et les quatre autres se font. */
	public function testNightPassGoesOnAfterAFailure(): void {

		$eDateOld = $this->createDate(self::OLD);

		$eDateEnrollmentPaying = $this->enroll($this->createDate('2010-07-01'), DateEnrollment::PAYING);
		$eDateEnrollmentOld = $this->enroll($eDateOld);
		$eDiagnostic = $this->createDiagnostic();
		$eDateSheet = $this->createSheet($eDateOld, 'a');
		$eDateSignature = $this->createSignature($eDateOld);

		$this->hold($eDateEnrollmentPaying);

		[$thrown, $warnings] = $this->playWithShortWait(fn() => $this->replayPage('learning/cron/dateEnrollment', 'purgePaying', 'GET', new \user\User(), []));

		$this->assertTrue($thrown instanceof \structure\ReplayWithoutActionException, 'la page va au bout : '.$this->describeThrown($thrown));
		$this->assertEquals(1, count($warnings), 'un avertissement, pour le paiement tenu ailleurs : '.implode(' | ', $warnings));
		$this->assertTrue(str_starts_with($warnings[0] ?? '', 'Purge du paiement abandonné, inscription #'.$eDateEnrollmentPaying['id'].':'), $warnings[0] ?? 'aucun');
		$this->assertEquals([FALSE], $this->getDeleted([$eDateEnrollmentPaying]), 'le paiement reste, le passage suivant le reprend');

		$this->assertEquals([TRUE], $this->getFilled([$eDateEnrollmentOld], 'anonymizedAt'), 'l\'inscription ancienne est anonymisée');
		$this->assertEquals([FALSE], $this->getFilled([$eDateEnrollmentOld], 'email'), 'son adresse est effacée');
		$this->assertEquals([TRUE], $this->getDeleted([$eDiagnostic]), 'le diagnostic est effacé');
		$this->assertEquals([TRUE], $this->getDeleted([$eDateSheet]), 'la feuille d\'émargement est effacée');
		$this->assertEquals([TRUE], $this->getDeleted([$eDateSignature]), 'la signature est effacée');

	}

	/**
	 * La passe jouée deux fois sur deux éléments, le premier tenu ailleurs au premier passage. `$getTreated` rend, pour
	 * chacun, si la passe l'a traité.
	 */
	private function checkPass(string $subject, \Element $e, \Closure $pass, \Closure $getTreated, ?int $returned = 1): void {

		$this->assertEquals([FALSE, FALSE], $getTreated(), 'aucun des deux n\'est traité avant la passe');

		$this->hold($e);

		[$value, $warnings] = $this->playWithShortWait($pass);

		$this->assertEquals(1, count($warnings), 'un avertissement, pour l\'élément tenu ailleurs : '.implode(' | ', $warnings));
		$this->assertTrue(str_starts_with($warnings[0] ?? '', $subject.':'), $warnings[0] ?? 'aucun');
		$this->assertFalse(DateEnrollment::model()->inTransaction(), 'la transaction de l\'élément en échec est défaite');
		$this->assertEquals([FALSE, TRUE], $getTreated(), 'l\'élément suivant est traité');
		$this->assertEquals($returned, $value, 'la passe ne compte pas l\'élément en échec');

		$this->mysqli->query('ROLLBACK');

		$this->assertEquals([$returned, []], $this->playWithShortWait($pass), 'le passage suivant reprend l\'élément en échec, et lui seul');
		$this->assertEquals([TRUE, TRUE], $getTreated(), 'les deux sont traités');

	}

	private function hold(\Element $e): void {
		$this->mysqli->query('START TRANSACTION');
		$this->mysqli->query('UPDATE '.$e::model()->getTable().' SET id = id WHERE id = '.$e['id']);
	}

	private function playWithShortWait(\Closure $pass): array {

		$pdo = DateEnrollment::model()->pdo();
		$timeout = (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
			$value = $pass();
		} finally {
			restore_error_handler();
			$pdo->exec('SET SESSION innodb_lock_wait_timeout = '.$timeout);
		}

		return [$value, $warnings];

	}

	private function createCourse(): Course {

		$eCourse = new Course([
			'community' => $this->eStructure,
			'name' => self::NAME,
			'type' => Course::ONSITE,
			'status' => Course::PUBLISHED,
			'createdBy' => $this->getAuthor(),
		]);

		Course::model()->insert($eCourse);

		return $eCourse;

	}

	private function createDate(string $day, array $values = []): Date {

		$eDate = new Date($values + [
			'course' => $this->eCourse,
			'startAt' => $day.' 09:00:00',
			'endAt' => $day.' 17:00:00',
			'status' => Date::PLANNED,
		]);

		Date::model()->insert($eDate);

		return $eDate;

	}

	private function enroll(Date $eDate, string $status = DateEnrollment::CONFIRMED): DateEnrollment {

		$token = bin2hex(random_bytes(10));

		$eDateEnrollment = new DateEnrollment([
			'date' => $eDate,
			'firstName' => 'zzTest',
			'lastName' => 'Stagiaire',
			'email' => 'zztest.'.$token.'@example.org',
			'token' => $token,
			'status' => $status,
			'requestedAt' => '2010-06-01 10:00:00',
			'confirmedAt' => ($status === DateEnrollment::CONFIRMED) ? '2010-06-01 10:00:00' : NULL,
		]);

		DateEnrollment::model()->insert($eDateEnrollment);

		return $eDateEnrollment;

	}

	private function createDiagnostic(): Diagnostic {

		$eDiagnostic = new Diagnostic([
			'community' => $this->eStructure,
			'user' => $this->getAuthor(),
			'answers' => [],
			'result' => Diagnostic::LEVEL_1,
			'prerequisite' => 0,
			'createdAt' => self::OLD.' 10:00:00',
		]);

		Diagnostic::model()->insert($eDiagnostic);

		return $eDiagnostic;

	}

	private function createSheet(Date $eDate, string $letter): DateSheet {

		$eDateSheet = new DateSheet([
			'date' => $eDate,
			'course' => $eDate['course'],
			'name' => 'zzTest',
			'hash' => $this->getHash($letter),
			'createdBy' => $this->getAuthor(),
		]);

		DateSheet::model()->insert($eDateSheet);

		return $eDateSheet;

	}

	private function createSignature(Date $eDate): DateSignature {

		$eDateSignature = new DateSignature([
			'date' => $eDate,
			'name' => 'zzTest Stagiaire',
			'via' => DateSignature::LINK,
			'hash' => str_repeat('a', 64),
			'signedAt' => $eDate['startAt'],
		]);

		DateSignature::model()->insert($eDateSignature);

		return $eDateSignature;

	}

	private function createCertificate(Date $eDate, int $page, string $letter): DateCertificate {

		$eDateCertificate = new DateCertificate([
			'date' => $eDate,
			'page' => $page,
			'name' => 'zzTest Stagiaire',
			'hash' => $this->getHash($letter),
			'mailedAt' => $eDate['endAt'],
			'createdBy' => $this->getAuthor(),
		]);

		DateCertificate::model()->insert($eDateCertificate);

		return $eDateCertificate;

	}

	/** Un membre du réseau, hors de `build()` comme le reste du décor : aucun formulaire ne construit un membre. */
	private function createMember(string $name): \user\User {

		$eUser = new \user\User([
			'firstName' => 'zzTest',
			'lastName' => self::NAME,
			'email' => 'zztest.passes-'.$name.'@example.org',
			'status' => \user\User::ACTIVE,
		]);

		\user\User::model()->insert($eUser);

		if($this->eRole === NULL) {

			$this->eRole = new \structure\Role([
				'structure' => $this->eStructure,
				'name' => self::NAME,
			]);

			\structure\Role::model()->insert($this->eRole);

		}

		$eMember = new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructure,
			'role' => $this->eRole,
		]);

		\structure\Member::model()->insert($eMember);

		return $eUser;

	}

	private function createShare(Course $eCourse): Share {

		$eShare = new Share([
			'course' => $eCourse,
			'audience' => Share::MEMBERS,
			'opensAt' => '2010-06-10',
			'createdBy' => $this->getAuthor(),
		]);

		Share::model()->insert($eShare);

		return $eShare;

	}

	private function getAuthor(): \user\User {
		return new \user\User(['id' => \user\UserSetting::$apiUserId]);
	}

	// Aucun média ne porte cette empreinte : la purge n'efface que la ligne du test
	private function getHash(string $letter): string {
		return str_pad('zztest-passe-'.$letter, 20, '0');
	}

	private function getFilled(array $elements, string $property): array {
		return array_map(fn(mixed $value) => $value !== NULL, $this->getValues($elements, $property));
	}

	private function getValues(array $elements, string $property): array {

		return array_map(fn(\Element $e) => $e::model()
			->select($property)
			->whereId($e)
			->get()[$property], $elements);

	}

	private function getDeleted(array $elements): array {
		return array_map(fn(\Element $e) => $e::model()->whereId($e)->exists() === FALSE, $elements);
	}

	private function clean(): void {

		$idsStructure = \structure\Structure::model()
			->whereName(self::NAME)
			->getColumn('id');

		if($idsStructure === []) {
			return;
		}

		$idsCourse = Course::model()->whereCommunity('IN', $idsStructure)->getColumn('id');
		$idsDate = ($idsCourse === []) ? [] : Date::model()->whereCourse('IN', $idsCourse)->getColumn('id');

		if($idsDate !== []) {
			foreach([DateEnrollment::model(), DateSheet::model(), DateSignature::model(), DateCertificate::model(), DateSequence::model()] as $mModule) {
				$this->deleteByIds($mModule, $mModule->whereDate('IN', $idsDate)->getColumn('id'));
			}
		}

		if($idsCourse !== []) {
			$this->deleteByIds(Share::model(), Share::model()->whereCourse('IN', $idsCourse)->getColumn('id'));
			$this->deleteByIds(Announcement::model(), Announcement::model()->whereCourse('IN', $idsCourse)->getColumn('id'));
		}

		$this->deleteByIds(Diagnostic::model(), Diagnostic::model()->whereCommunity('IN', $idsStructure)->getColumn('id'));
		$this->deleteByIds(Date::model(), $idsDate);
		$this->deleteByIds(Course::model(), $idsCourse);
		$this->deleteByIds(\structure\Feature::model(), \structure\Feature::model()->whereStructure('IN', $idsStructure)->getColumn('id'));
		$this->deleteByIds(\structure\Community::model(), \structure\Community::model()->whereStructure('IN', $idsStructure)->getColumn('id'));
		$this->deleteByIds(\structure\Member::model(), \structure\Member::model()->whereStructure('IN', $idsStructure)->getColumn('id'));
		$this->deleteByIds(\structure\Role::model(), \structure\Role::model()->whereStructure('IN', $idsStructure)->getColumn('id'));
		$this->deleteByIds(\user\User::model(), \user\User::model()->whereEmail('IN', ['zztest.passes-un@example.org', 'zztest.passes-deux@example.org'])->getColumn('id'));
		$this->deleteByIds(\structure\Structure::model(), $idsStructure);

	}

	// Par leur identifiant : une suppression par une colonne sans index verrouillerait toute la table
	private function deleteByIds(\ModuleModel $mModule, array $ids): void {

		if($ids !== []) {
			$mModule->whereId('IN', $ids)->delete();
		}

	}

}
?>

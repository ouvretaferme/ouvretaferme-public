<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * L'appel d'une date : l'heure où il s'ouvre, « Tous présents », et ce qui efface un pointage fait avant la fin
 * de la date (une place annulée ou déplacée, la date annulée, ses séances reportées). Le pointage d'une seule
 * personne et ses heures sont dans `Attendance.t.php`, les droits dans `CourseRunDates.t.php`.
 *
 * Le décor est celui de `LearningDateFixtureTest`.
 *
 * Lancement : dev/test package=learning file=DateAttend
 */
class DateAttendTest extends LearningDateFixtureTest {

	const ATTEND = 'learning/dateEnrollment:doAttend';
	const ATTEND_ALL = 'learning/dateEnrollment:doAttendAll';

	private array $structuresSigningInitial;

	public function setUp(): void {

		parent::setUp();

		$this->structuresSigningInitial = LearningSetting::$structuresSigning;

	}

	public function tearDown(): void {

		LearningSetting::$structuresSigning = $this->structuresSigningInitial;

		parent::tearDown();

	}

	/**
	 * Une date d'un jour s'ouvre à l'appel à l'heure de sa séance, et pas une seconde avant : par les deux
	 * routes et sur la page. Ses heures ne se corrigent qu'une fois la date finie.
	 */
	public function testOpensWithTheSession(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment] = $this->seedDate();

		$eDate = $this->moveDate($eDate, 0, '14:00:00');

		$this->setClock($this->day(0).' 13:59:59');

		$this->assertRefused($eDate, $eDateEnrollment, 'la séance n\'a pas commencé');
		$this->assertAttendDrawn(FALSE, $eDate, 'avant la séance');

		$this->setClock($this->day(0).' 14:00:00');

		$this->assertAttendDrawn(TRUE, $eDate, 'à l\'heure de la séance');
		$this->assertEquals([\ViewAction::class, NULL], $this->post(self::ATTEND, $eDateEnrollment), 'une personne se pointe');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])->isAttended(), 'sa présence est écrite');

		$correct = fn() => $this->executePage('@module/learning/DateEnrollment/doQuick', ['id' => (string)$eDateEnrollment['id'], 'property' => 'attendedMinutes', 'attendedMinutes' => '2']);

		$this->assertEquals([\NotExpectedAction::class, NULL], $correct(), 'ses heures ne se corrigent pas pendant la séance');
		$this->assertEquals(NULL, $this->getLine($eDateEnrollment['id'])['attendedMinutes'], 'rien d\'écrit');

		$this->setClock($this->day(0).' 23:00:01');

		$this->assertEquals([\ViewAction::class, NULL], $correct(), 'elles se corrigent la date finie');
		$this->assertEquals(120, $this->getLine($eDateEnrollment['id'])['attendedMinutes'], 'deux heures');

	}

	/**
	 * Une date de plusieurs jours s'ouvre au début de la première séance du dernier jour (décidé le
	 * 2026-12-25) : ni le premier jour, ni à la seconde séance du dernier.
	 */
	public function testOpensOnTheLastDay(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment] = $this->seedDate();

		$eDate = $this->writeSequences(DateLib::getById($eDate['id']), [
			[$this->day(2).' 09:00:00', $this->day(2).' 17:00:00'],
			[$this->day(3).' 08:30:00', $this->day(3).' 12:00:00'],
			[$this->day(3).' 13:30:00', $this->day(3).' 17:00:00'],
		]);

		[$first, $last] = [$this->day(2), $this->day(3)];

		$this->setClock($first.' 10:00:00');
		$this->assertRefused($eDate, $eDateEnrollment, 'le premier jour');

		$this->setClock($last.' 08:29:59');
		$this->assertRefused($eDate, $eDateEnrollment, 'avant la première séance du dernier jour');

		$this->setClock($last.' 08:30:00');
		$this->assertEquals([\ViewAction::class, NULL], $this->post(self::ATTEND_ALL, $eDate), 'à l\'heure de la première séance du dernier jour');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])->isAttended(), 'la personne est présente');

	}

	/**
	 * Signée en ligne, la date tient ses présences des signatures : pas d'appel avant la fin, et jamais
	 * « Tous présents ». Une personne se pointe encore à la main une fois la date finie.
	 */
	public function testElectronic(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		LearningSetting::$structuresSigning = [$this->eStructureNetwork['id']];

		[$eDate, $eDateEnrollment] = $this->seedDate();

		$this->assertEquals([], $this->switchSigning($eDate, Date::ELECTRONIC), 'décor : la date passe en électronique');

		$day = $this->day(2);

		$this->setClock($day.' 14:00:00');

		$this->assertRefused($eDate, $eDateEnrollment, 'la séance a commencé');
		$this->assertAttendDrawn(FALSE, $eDate, 'pendant la séance');

		$this->setClock($day.' 23:00:01');

		$this->assertEquals([\FailAction::class, 'Date::attendChanged'], $this->post(self::ATTEND_ALL, $eDate), '« Tous présents » reste refusé, la date finie');
		$this->assertFalse($this->getLine($eDateEnrollment['id'])->isAttended(), 'rien d\'écrit');
		$this->assertFalse(str_contains($this->renderDate($eDate), self::ATTEND_ALL), 'la page ne le propose pas');

		$this->assertEquals([\ViewAction::class, NULL], $this->post(self::ATTEND, $eDateEnrollment), 'une personne se pointe à la main');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])->isAttended(), 'sa présence est écrite');

	}

	/**
	 * « Tous présents » pointe les personnes confirmées qui ne le sont pas, et elles seules : celle qu'une
	 * autre personne a déjà pointée garde son heure, qui l'a pointée et ses heures corrigées, la demande à
	 * confirmer et les autres dates restent telles quelles. Le second envoi n'écrit rien.
	 */
	public function testAttendAll(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollmentFirst, $eCourse] = $this->seedDate();

		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());
		$eDateEnrollmentRequested = $this->enrollRequested($eDate, $this->createPerson());

		$eDateOther = $this->createDate($eCourse, 3);
		$eDateEnrollmentOther = $this->enrollConfirmed($eDateOther, $this->createPerson());

		$this->moveDate($eDate, -2);
		$this->moveDate($eDateOther, -2);

		$eUserOther = $this->createUser('zztest.appel-autre@example.org');

		$this->setClock($this->day(0).' 14:00:00');
		$this->actAs($eUserOther);
		DateEnrollmentLib::attend($this->getLine($eDateEnrollmentFirst['id']));

		$this->actAs($this->eUserAdmin);
		$this->executePage('@module/learning/DateEnrollment/doQuick', ['id' => (string)$eDateEnrollmentFirst['id'], 'property' => 'attendedMinutes', 'attendedMinutes' => '2']);

		$first = [$this->day(0).' 14:00:00', $eUserOther['id'], 120];
		$this->assertEquals($first, $this->readAttended($eDateEnrollmentFirst), 'décor : pointée par une autre personne, deux heures');

		$this->setClock($this->day(0).' 14:10:00');

		$response = $this->executeView(self::ATTEND_ALL, ['id' => (string)$eDate['id']], 'POST');

		if($this->assertDecorPresent($response instanceof \stdClass, '« Tous présents » répond') === FALSE) {
			return;
		}

		$expected = [$this->day(0).' 14:10:00', $this->eUserAdmin['id'], NULL];

		$this->assertEquals($first, $this->readAttended($eDateEnrollmentFirst), 'la personne déjà pointée ne change pas');
		$this->assertEquals($expected, $this->readAttended($eDateEnrollment), 'l\'autre personne confirmée est présente');
		$this->assertEquals([NULL, NULL, NULL], $this->readAttended($eDateEnrollmentRequested), 'la demande à confirmer ne l\'est pas');
		$this->assertEquals([NULL, NULL, NULL], $this->readAttended($eDateEnrollmentOther), 'ni la personne d\'une autre date');

		$drawn = $this->getDrawn($response, name: 'attendanceAll');
		$this->assertEquals(['learning-date-attend', 'learning-date-places', 'learning-date-follow'], array_keys($drawn), 'le compte, la liste et le suivi sont redessinés');
		$this->assertDrawn($eDate, $drawn, '« Tous présents »');
		$this->assertFalse(str_contains($drawn['learning-date-attend'], self::ATTEND_ALL), 'tout le monde est pointé, le geste n\'est plus proposé');

		$this->setClock($this->day(0).' 14:20:00');

		$this->assertEquals([\ViewAction::class, NULL], $this->post(self::ATTEND_ALL, $eDate), 'le second envoi passe');
		$this->assertEquals([$first, $expected], [$this->readAttended($eDateEnrollmentFirst), $this->readAttended($eDateEnrollment)], 'et ne réécrit rien');

		$this->assertEquals([\ViewAction::class, NULL], $this->post(self::ATTEND, $eDateEnrollment), 'pointer une personne déjà pointée passe');
		$this->assertEquals($expected, $this->readAttended($eDateEnrollment), 'et garde l\'heure du premier pointage');

	}

	/**
	 * Le questionnaire ne part qu'une fois : pendant la séance, son bouton reste en contour, même quand tout le
	 * monde est pointé, et il ne devient plein qu'une fois la date finie.
	 */
	public function testSurveyWaitsForTheEnd(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment1] = $this->seedDate();
		$eDateEnrollment2 = $this->enrollConfirmed($eDate, $this->createPerson());

		$this->postSurveyQuestion('zzTest satisfaction');

		$eUserNetworkAdmin = $this->createUser('zztest.reseau-admin-appel@example.org');
		$this->join($eUserNetworkAdmin, $this->eStructureNetwork, 'admin');
		$this->actAs($eUserNetworkAdmin);

		$day = $this->day(2);

		$this->setClock($day.' 14:00:00');

		$isNext = function() use($eDate): ?bool {

			$link = \Dom\HTMLDocument::createFromString($this->renderDate($eDate), LIBXML_NOERROR)
				->querySelector('a[href="/learning/date:sendSurvey?id='.$eDate['id'].'"]');

			return ($link === NULL) ? NULL : $link->classList->contains('btn-primary');

		};

		$this->assertEquals([\ViewAction::class, NULL], $this->post(self::ATTEND, $eDateEnrollment1), 'décor : une personne sur deux est pointée');
		$this->assertEquals(FALSE, $isNext(), 'pendant l\'appel, le questionnaire est proposé en contour');

		$this->assertEquals([\ViewAction::class, NULL], $this->post(self::ATTEND, $eDateEnrollment2), 'décor : la seconde aussi');
		$this->assertEquals(FALSE, $isNext(), 'tout le monde pointé, il reste en contour');

		$this->setClock($day.' 23:00:00');
		$this->assertEquals(FALSE, $isNext(), 'à l\'heure de fin pile, encore');

		$this->setClock($day.' 23:00:01');
		$this->assertEquals(TRUE, $isNext(), 'la date finie, c\'est le geste à faire');

	}

	/**
	 * Une place annulée ou déplacée pendant l'appel perd son pointage. Rendue, elle revient sans présence.
	 */
	public function testLeavingPlace(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollmentMoved, $eCourse] = $this->seedDate();

		$eUser = $this->createPerson();
		$eDateEnrollmentCanceled = $this->enrollConfirmed($eDate, $eUser);
		$eDateEnrollmentKept = $this->enrollConfirmed($eDate, $this->createPerson());

		$eDateTo = $this->createDate($eCourse, 6);

		$this->moveDate($eDate, 0, '14:00:00');
		$this->setClock($this->day(0).' 14:05:00');
		$this->actAs($this->eUserAdmin);

		$this->post(self::ATTEND_ALL, $eDate);
		$this->assertEquals([TRUE, TRUE, TRUE], array_map(fn(DateEnrollment $e) => $this->getLine($e['id'])->isAttended(), [$eDateEnrollmentMoved, $eDateEnrollmentCanceled, $eDateEnrollmentKept]), 'décor : les trois personnes sont présentes');

		$fw = new \FailWatch();

		DateEnrollmentLib::cancel($this->getLine($eDateEnrollmentCanceled['id']), DateEnrollment::COMMUNITY);

		$e = $this->getLine($eDateEnrollmentMoved['id']);
		$eDateArrival = DateLib::getById($eDateTo['id']);
		DateEnrollmentLib::fillMoveDate($e, $eDateArrival);
		DateEnrollmentLib::move(DateEnrollmentLib::getMoveElement($e, $eDateArrival));

		$this->assertEquals([], $this->getFails($fw), 'l\'annulation et le déplacement passent');

		$this->assertEquals(DateEnrollment::CANCELED, $this->getLine($eDateEnrollmentCanceled['id'])['status'], 'la place est annulée');
		$this->assertEquals([NULL, NULL, NULL], $this->readAttended($eDateEnrollmentCanceled), 'et n\'est plus pointée');

		$this->assertTrue($this->getLine($eDateEnrollmentMoved['id'])['date']->is($eDateTo), 'la place est sur l\'autre date');
		$this->assertEquals([NULL, NULL, NULL], $this->readAttended($eDateEnrollmentMoved), 'où personne n\'est encore venu');

		$this->assertTrue($this->getLine($eDateEnrollmentKept['id'])->isAttended(), 'la troisième personne reste présente');

		$this->assertFalse($this->enrollConfirmed($eDate, $eUser)->isAttended(), 'la place rendue revient sans présence');

	}

	/**
	 * La date annulée après le début de l'appel n'a tenu aucune présence.
	 */
	public function testCanceledDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment] = $this->seedDate();

		$this->moveDate($eDate, 0, '14:00:00');
		$this->setClock($this->day(0).' 14:05:00');
		$this->actAs($this->eUserAdmin);

		$this->post(self::ATTEND_ALL, $eDate);
		$this->assertTrue($this->getLine($eDateEnrollment['id'])->isAttended(), 'décor : la personne est présente');

		DateLib::cancel(DateLib::getById($eDate['id']));

		$this->assertEquals(DateEnrollment::CANCELED, $this->getLine($eDateEnrollment['id'])['status'], 'la place est annulée avec la date');
		$this->assertEquals([NULL, NULL, NULL], $this->readAttended($eDateEnrollment), 'et n\'est plus pointée');

	}

	/**
	 * Des séances reportées pendant l'appel effacent les pointages : l'écran l'annonce avec leur nombre, et
	 * l'enregistrement se refuse quand ce nombre n'est plus le bon, celui d'une fenêtre ouverte avant l'appel
	 * compris. Des séances qui laissent l'appel ouvert n'effacent rien.
	 */
	public function testMovedSequences(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollmentFirst] = $this->seedDate();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		$this->moveDate($eDate, 0, '14:00:00');
		$this->setClock($this->day(0).' 14:05:00');
		$this->actAs($this->eUserAdmin);

		$readAttended = function() use($eDate): ?string {

			$body = new DateUi()->update($this->executeView('learning/date:update', ['id' => (string)$eDate['id']])->e)->body;

			return \Dom\HTMLDocument::createFromString($body, LIBXML_NOERROR)->querySelector('input[name="attended"]')?->getAttribute('value');

		};

		$this->assertEquals(NULL, $readAttended(), 'personne n\'est pointé, l\'écran n\'annonce rien');

		$this->post(self::ATTEND_ALL, $eDate);
		$this->assertEquals('2', $readAttended(), 'deux personnes pointées, l\'écran l\'annonce');

		$write = fn(int $offset, string $endAt, array $input): array => $this->executePage('learning/date:doUpdate', [
			'id' => (string)$eDate['id'],
			'link' => '',
			'seats' => '',
		] + $input + $this->postSequences([[$this->day($offset), '14:00', $endAt, DateSequence::ONSITE, 'Salle des fêtes, Crest']]));

		$isAttended = fn(): array => array_map(fn(DateEnrollment $e) => $this->getLine($e['id'])->isAttended(), [$eDateEnrollmentFirst, $eDateEnrollment]);

		foreach(['aucun nombre' => [], 'un nombre périmé' => ['attended' => '1']] as $when => $input) {
			$this->assertEquals([\FailAction::class, 'Date::sequences.attended'], $write(4, '17:00', $input), $when.' : refusé');
			$this->assertEquals([$this->day(0).' 14:00:00', [TRUE, TRUE]], [DateLib::getById($eDate['id'])['startAt'], $isAttended()], $when.' : ni la date ni les présences ne bougent');
		}

		$this->assertEquals([\ReloadAction::class, NULL], $write(0, '18:00', []), 'une fin avancée passe');
		$this->assertEquals([$this->day(0).' 18:00:00', [TRUE, TRUE]], [DateLib::getById($eDate['id'])['endAt'], $isAttended()], 'l\'appel reste ouvert et garde ses présences');

		$this->assertEquals([\ReloadAction::class, NULL], $write(4, '17:00', ['attended' => '2']), 'le nombre annoncé est le bon');
		$this->assertEquals($this->day(4).' 14:00:00', DateLib::getById($eDate['id'])['startAt'], 'la date est reportée');
		$this->assertEquals([[NULL, NULL, NULL], [NULL, NULL, NULL]], [$this->readAttended($eDateEnrollmentFirst), $this->readAttended($eDateEnrollment)], 'et personne n\'est plus pointé');

	}

	/**
	 * Une date dont une personne est pointée à la main ne passe pas à la signature en ligne, qui ne corrigerait
	 * plus cette présence.
	 */
	public function testSwitchSigning(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		LearningSetting::$structuresSigning = [$this->eStructureNetwork['id']];

		[$eDate, $eDateEnrollment] = $this->seedDate();

		$this->moveDate($eDate, 0, '14:00:00');
		$this->setClock($this->day(0).' 14:05:00');
		$this->actAs($this->eUserAdmin);

		$this->post(self::ATTEND, $eDateEnrollment);

		$this->assertEquals([['Date::signingAttended', NULL]], $this->switchSigning($eDate, Date::ELECTRONIC), 'une personne est pointée');
		$this->assertEquals(Date::PAPER, DateLib::getById($eDate['id'])['signing'], 'la date reste sur feuille papier');

		$this->post('learning/dateEnrollment:doUnattend', $eDateEnrollment);

		$this->assertEquals([], $this->switchSigning($eDate, Date::ELECTRONIC), 'plus personne n\'est pointé');
		$this->assertEquals(Date::ELECTRONIC, DateLib::getById($eDate['id'])['signing'], 'la date passe en électronique');

	}

	/**
	 * Une présence pointée pendant l'appel n'entre dans le relevé et l'attestation qu'une fois la date finie.
	 */
	public function testCountedOnceFinished(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eDate, $eDateEnrollment, $eCourse] = $this->seedDate();

		$this->moveDate($eDate, 0, '14:00:00');
		$this->setClock($this->day(0).' 14:05:00');
		$this->actAs($this->eUserAdmin);

		$this->post(self::ATTEND, $eDateEnrollment);
		$this->assertTrue($this->getLine($eDateEnrollment['id'])->isAttended(), 'décor : la personne est présente');

		$get = fn(): array => DateEnrollmentLib::getAttendedByCourse($eCourse, new \Collection([$eDateEnrollment['user']]))->getIds();

		$this->assertEquals([], $get(), 'pendant la séance, aucune heure suivie');

		$this->setClock($this->day(0).' 23:00:01');

		$this->assertEquals([$eDateEnrollment['id']], $get(), 'la date finie, sa présence compte');

	}

	/**
	 * L'état se relit sous le verrou de la date, contre une seconde connexion : une place annulée ailleurs, que
	 * la page tient encore pour confirmée, ne se pointe pas, et la date est retenue avant l'écriture.
	 */
	public function testLocked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eDate = $this->commitDateElsewhere();

		$eDateEnrollment = $this->commitEnrollmentElsewhere($eDate, 'venue', DateEnrollment::CONFIRMED);
		$eDateEnrollmentLeft = $this->commitEnrollmentElsewhere($eDate, 'partie', DateEnrollment::CANCELED);

		$fw = new \FailWatch();

		DateEnrollmentLib::attend($eDateEnrollmentLeft);

		$this->assertEquals([['DateEnrollment::changed', NULL]], $this->getFails($fw), 'la place annulée ailleurs ne se pointe pas');

		$fw = new \FailWatch();

		$queries = \Database::capture(fn() => DateEnrollmentLib::attend($eDateEnrollment));

		$this->assertEquals([], $this->getFails($fw), 'l\'autre personne se pointe');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])->isAttended(), 'sa présence est écrite');
		$this->assertLockedBeforeWrite($queries, $eDate);

	}

	/** « Tous présents » retient la date, comme le pointage d'une personne. */
	public function testLockedAttendAll(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eDate = $this->commitDateElsewhere();

		$eDateEnrollment = $this->commitEnrollmentElsewhere($eDate, 'venue', DateEnrollment::CONFIRMED);

		$fw = new \FailWatch();

		$queries = \Database::capture(fn() => DateLib::attendAll($eDate));

		$this->assertEquals([], $this->getFails($fw), '« Tous présents » passe');
		$this->assertTrue($this->getLine($eDateEnrollment['id'])->isAttended(), 'sa présence est écrite');
		$this->assertLockedBeforeWrite($queries, $eDate);

	}

	/**
	 * Une date finie de la veille, validée par une seconde connexion, telle qu'une page l'a lue : la vue du test
	 * ne la voit pas, l'élément s'écrit donc à la main.
	 */
	private function commitDateElsewhere(): Date {

		$values = ['startAt' => $this->day(-1).' 09:00:00', 'endAt' => $this->day(-1).' 17:00:00'];

		$courseId = $this->commitCourseElsewhere(['community' => $this->eStructureNetwork['id'], 'type' => Course::ONSITE]);
		$dateId = $this->commitElsewhere(Date::model(), ['course' => $courseId, 'createdAt' => \Clock::datetime()] + $values);

		$this->commitElsewhere(DateSequence::model(), ['date' => $dateId, 'mode' => DateSequence::ONSITE] + $values);

		return new Date(['id' => $dateId, 'course' => new Course(['id' => $courseId, 'community' => $this->eStructureNetwork, 'type' => Course::ONSITE]), 'status' => Date::PLANNED, 'signing' => Date::PAPER] + $values);

	}

	/** Une inscription validée ailleurs dans cet état, que la page tient pour confirmée. */
	private function commitEnrollmentElsewhere(Date $eDate, string $name, string $status): DateEnrollment {

		$id = $this->commitElsewhere(DateEnrollment::model(), [
			'date' => $eDate['id'],
			'firstName' => 'Zztest',
			'lastName' => $name,
			'email' => 'zztest.verrou-'.$name.'@example.org',
			'status' => $status,
			'requestedAt' => \Clock::datetime(),
			'createdAt' => \Clock::datetime(),
		]);

		return new DateEnrollment(['id' => $id, 'date' => $eDate, 'status' => DateEnrollment::CONFIRMED, 'attendedAt' => NULL]);

	}

	/**
	 * Une date d'un jour dans deux jours, avec une personne confirmée.
	 *
	 * @return array{0: Date, 1: DateEnrollment, 2: Course}
	 */
	private function seedDate(): array {

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->createDate($eCourse, 2);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $this->createPerson());

		$this->actAs($this->eUserAdmin);

		return [$eDate, $eDateEnrollment, $eCourse];

	}

	private function post(string $path, \Element $e): array {
		return $this->executePage($path, ['id' => (string)$e['id']]);
	}

	private function assertRefused(Date $eDate, DateEnrollment $eDateEnrollment, string $when): void {

		$this->assertEquals([\FailAction::class, 'DateEnrollment::changed'], $this->post(self::ATTEND, $eDateEnrollment), $when.' : une personne ne se pointe pas');
		$this->assertEquals([\FailAction::class, 'Date::attendChanged'], $this->post(self::ATTEND_ALL, $eDate), $when.' : « Tous présents » est refusé');
		$this->assertFalse($this->getLine($eDateEnrollment['id'])->isAttended(), $when.' : rien d\'écrit');

	}

	private function assertAttendDrawn(bool $expected, Date $eDate, string $when): void {

		$html = $this->renderDate($eDate);

		$this->assertEquals([$expected, $expected], array_map(fn(string $path) => str_contains($html, 'data-ajax="/'.$path.'"'), [self::ATTEND, self::ATTEND_ALL]), $when.' : les gestes de l\'appel sur la page');

	}

	/** L'heure du pointage, qui l'a fait et les heures corrigées, tels qu'en base. */
	private function readAttended(DateEnrollment $eDateEnrollment): array {

		$e = $this->getLine($eDateEnrollment['id']);

		return [$e['attendedAt'], $e['attendedBy']->empty() ? NULL : $e['attendedBy']['id'], $e['attendedMinutes']];

	}

	private function switchSigning(Date $eDate, string $signing): array {

		$fw = new \FailWatch();

		DateLib::switchSigning(DateLib::getById($eDate['id']), $signing);

		return $this->getFails($fw);

	}

	/** Le geste verrouille la ligne de la date avant d'écrire la première présence. */
	private function assertLockedBeforeWrite(array $queries, Date $eDate): void {

		$table = '`'.DateEnrollment::model()->getTable().'`';

		$lock = $this->findLock($queries, $eDate);
		$write = $this->findQuery($queries, fn(string $query) => str_starts_with($query, 'UPDATE ') and str_contains($query, $table));

		$this->assertTrue($lock !== NULL and $write !== NULL and $lock < $write, 'la date est retenue avant l\'écriture : '.json_encode($queries));

	}

}
?>

<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Les dates finies d'une personne inscrite : celles que Mes formations lui garde, ce qu'elle peut encore y
 * faire, et l'absence que l'appel ou l'émargement clos lui note, qui ferme l'attestation, le replay et
 * l'avis.
 *
 * Décor : les dates de `LearningDateFixtureTest`, dans la transaction du test.
 *
 * Lancement : dev/test package=learning file=DateEnrollmentPast
 */
class DateEnrollmentPastTest extends LearningDateFixtureTest {

	const REPLAY = 'https://replay.example.org/zztest';

	/**
	 * Mes formations garde les dates finies des formations sans leçon, la plus récente d'abord. N'y entrent
	 * pas une date à venir, une place annulée ou restée sans réponse, une date annulée, la place d'une autre
	 * personne, ni une formation à leçons, que « À suivre » montre déjà.
	 */
	public function testMine(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedWithoutLesson();
		[$eCourseLesson] = $this->seedCourse(quiz: FALSE, first: FALSE);

		$eUser = $this->createPerson();

		$add = function(Course $eCourse, int $offset, \user\User $eUserPlace, bool $confirmed = TRUE): DateEnrollment {

			$eDate = $this->createDate($eCourse, 10);
			$eDateEnrollment = $confirmed ? $this->enrollConfirmed($eDate, $eUserPlace) : $this->enrollRequested($eDate, $eUserPlace);
			$this->moveDate($eDate, $offset);

			return $this->getLine($eDateEnrollment['id']);

		};

		$old = $add($eCourse, -30, $eUser);
		$recent = $add($eCourse, -2, $eUser);

		$add($eCourse, 5, $eUser);
		$add($eCourse, -4, $eUser, confirmed: FALSE);
		$add($eCourse, -5, $this->createPerson());
		$add($eCourseLesson, -6, $eUser);

		$canceled = $add($eCourse, 6, $eUser);
		DateEnrollmentLib::cancel($canceled, DateEnrollment::COMMUNITY);
		$this->moveDate($canceled['date'], -7);

		$dateCanceled = $add($eCourse, -8, $eUser);
		// Une date passée ne s'annule plus par le produit : celle-ci l'a été avant son jour, et le décor pose l'état où elle est restée.
		Date::model()->update($dateCanceled['date'], ['status' => Date::CANCELED]);

		$this->assertEquals([$recent['id'], $old['id']], DateEnrollmentLib::getPastByUser($eUser)->getColumn('id'), 'les deux dates suivies, la plus récente d\'abord');

		$data = $this->openMine($eUser);

		if($data !== NULL) {
			$this->assertEquals([$recent['id'], $old['id']], $data->cDateEnrollmentPast->getColumn('id'), 'la page les lit');
		}

	}

	/**
	 * L'absence demande un appel : tant que personne n'est pointé, elle n'est notée à personne. Dès qu'une
	 * personne l'est, les autres sont absentes, et n'ont ni attestation, ni avis.
	 */
	public function testAbsentAttendance(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedWithoutLesson();
		[$eUserPresent, $eUserAbsent] = [$this->createPerson(), $this->createPerson()];

		$eDate = $this->createDate($eCourse, 10);
		$present = $this->enrollConfirmed($eDate, $eUserPresent);
		$this->enrollConfirmed($eDate, $eUserAbsent);
		$this->moveDate($eDate, -2);

		foreach(['présente' => $eUserPresent, 'autre' => $eUserAbsent] as $person => $eUser) {
			$this->assertEquals([FALSE, TRUE], $this->readPast($eUser), $person.' : sans appel, ni absence ni refus d\'avis');
		}

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('learning/dateEnrollment:doAttend', ['id' => (string)$present['id']]), 'une personne pointée');

		$this->assertEquals([FALSE, TRUE], $this->readPast($eUserPresent), 'pointée, elle donne son avis');
		$this->assertEquals([TRUE, FALSE], $this->readPast($eUserAbsent), 'pas pointée, son absence est notée et l\'avis se ferme');

		$this->assertTrue(ReviewLib::getExperiencedDateEnrollment($this->getCourse($eCourse['id']), $eUserPresent)->notEmpty(), 'la fiche tient la formation pour suivie');
		$this->assertTrue(ReviewLib::getExperiencedDateEnrollment($this->getCourse($eCourse['id']), $eUserAbsent)->empty(), 'et pas pour l\'absente');

		$this->actAs($eUserAbsent);
		$this->assertTrue($this->executePage('learning/review:doCreate', ['course' => (string)$eCourse['id'], 'rating' => '5'])[0] !== \ReloadAction::class, 'un avis envoyé quand même est refusé');
		$this->actAs($this->eUserAdmin);

		$this->assertEquals(0, Review::model()->whereCourse($eCourse)->count(), 'et rien n\'est écrit');

	}

	/**
	 * Deux dates d'une même formation, présente à la première et absente à la seconde : chaque carte juge la
	 * sienne, et l'avis reste ouvert sur celle qui a été suivie.
	 */
	public function testTwoDates(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedWithoutLesson();
		[$eUser, $eUserOther] = [$this->createPerson(), $this->createPerson()];

		$attended = [];

		foreach([-6 => $eUser, -2 => $eUserOther] as $offset => $eUserPresent) {

			$eDate = $this->createDate($eCourse, 10 - $offset);

			foreach([$eUser, $eUserOther] as $eUserEnrolled) {

				$line = $this->enrollConfirmed($eDate, $eUserEnrolled);

				if($eUserEnrolled->is($eUserPresent)) {
					$attended[] = $line['id'];
				}

			}

			$this->moveDate($eDate, $offset);

		}

		foreach($attended as $id) {
			$this->assertEquals([\ViewAction::class, NULL], $this->executePage('learning/dateEnrollment:doAttend', ['id' => (string)$id]), 'une personne pointée à chaque date');
		}

		$cDateEnrollment = DateEnrollmentLib::getPastByUser($eUser);

		$this->assertEquals(
			[[TRUE, FALSE], [FALSE, TRUE]],
			array_values($cDateEnrollment->makeArray(fn(DateEnrollment $eDateEnrollment) => [$eDateEnrollment->isAbsent(), $eDateEnrollment['date']['course']['eReview']->notEmpty()])),
			'la plus récente en tête, absente et sans avis, puis celle qu\'elle a suivie, avec le sien'
		);

	}

	/**
	 * En émargement électronique, une demi-journée manquée se signe encore après la date : personne n'est
	 * absent tant que l'émargement est ouvert, même quand d'autres ont signé. Clos, l'absence est notée.
	 */
	public function testAbsentElectronic(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$this->withSigning(function() use($eCourse): void {

			$eDate = $this->createDate($eCourse, 1);

			[$eUserSigned, $eUserMissed] = [$this->createPerson(), $this->createPerson()];
			$signed = $this->enrollConfirmed($eDate, $eUserSigned);
			$missed = $this->enrollConfirmed($eDate, $eUserMissed);

			$this->switchElectronic($eDate);

			[$day, $dayNext] = [$this->day(1), $this->day(2)];

			$this->setClock($day.' 13:30:00');

			$this->signHalf($signed, $day, DateSignature::MORNING);
			$this->signHalf($signed, $day, DateSignature::AFTERNOON);

			$this->setClock($dayNext.' 10:00:00');

			$cDateEnrollment = DateEnrollmentLib::getPastByUser($eUserMissed);

			$this->assertEquals([$missed['id']], $cDateEnrollment->getColumn('id'), 'la formation a des leçons, sa date reste tant qu\'elle se signe');
			$this->assertEquals([DateSignature::getSlotKey($day, DateSignature::MORNING), DateSignature::getSlotKey($day, DateSignature::AFTERNOON)], array_keys($cDateEnrollment->first()['signingTodo']), 'avec ses deux demi-journées');
			$this->assertEquals([FALSE, TRUE], $this->readPast($eUserMissed), 'l\'émargement ouvert, ni absence ni refus d\'avis');
			$this->assertEquals([], DateEnrollmentLib::getPastByUser($eUserSigned)->getColumn('id'), 'qui a tout signé n\'a plus rien à y faire');

			$this->closeSigning($eDate);

			$this->assertEquals([], DateEnrollmentLib::getPastByUser($eUserMissed)->getColumn('id'), 'clos, plus rien à signer');

			$line = $this->getLine($missed['id']);
			DateEnrollmentLib::fillAttendedByDate(new \Collection([$line['date']]));

			$this->assertTrue($line->isAbsent(), 'l\'absence est notée');
			$this->assertFalse(ReviewLib::getForDateEnrollment($line)->acceptCreate(), 'et l\'avis se ferme');

		});

	}

	/**
	 * L'avis donné tant que l'émargement était ouvert reste à la personne que sa clôture note absente : les deux
	 * écrans y mènent encore. L'autre absente, qui n'en a pas donné, n'a rien à ouvrir.
	 */
	public function testAbsentReviewed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedWithoutLesson();
		$this->postSurveyQuestion('zzTest satisfaction');

		$this->withSigning(function() use($eCourse): void {

			$eDate = $this->createDate($eCourse, 1);

			[$eUserSigned, $eUserReviewed, $eUserMissed] = [$this->createPerson(), $this->createPerson(), $this->createPerson()];
			$signed = $this->enrollConfirmed($eDate, $eUserSigned);
			$reviewed = $this->enrollConfirmed($eDate, $eUserReviewed);
			$missed = $this->enrollConfirmed($eDate, $eUserMissed);

			$this->switchElectronic($eDate);

			[$day, $dayNext] = [$this->day(1), $this->day(2)];

			$this->setClock($day.' 13:30:00');
			$this->signHalf($signed, $day, DateSignature::MORNING);

			// Envoyé le jour même, le questionnaire part à tous et donne à chacun le lien de son inscription.
			DateLib::sendSurvey($this->prepareDate($eDate));

			$this->setClock($dayNext.' 10:00:00');

			$this->actAs($eUserReviewed);
			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/review:doCreate', ['course' => (string)$eCourse['id'], 'rating' => '4', 'text' => '']), 'décor : l\'avis donné avant la clôture');

			$this->closeSigning($eDate);

			$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureNetwork);

			$read = function(DateEnrollment $eDateEnrollment, \user\User $eUser) use($eCommunity): array {

				$eDateEnrollment = $this->getLine($eDateEnrollment['id']);

				$this->actAs($eUser);

				$views = [
					$this->renderRoute('mes-formations'),
					$this->renderRoute('reseau/'.$eCommunity['fqn'].'/inscription/'.$eDateEnrollment['token']),
				];

				$this->actAs($this->eUserAdmin);

				$eReview = ReviewLib::getByCourseAndUser($eDateEnrollment['date']['course'], $eUser);

				return [
					$eReview->notEmpty() and str_contains($views[0], 'href="'.ReviewUi::urlUpdate($eReview).'"'),
					str_contains($views[0], 'href="/learning/review:create?course='.$eDateEnrollment['date']['course']['id'].'"'),
					str_contains($views[1], 'href="'.ReviewUi::urlPublic($eCommunity, $eDateEnrollment['token']).'"')
				];

			};

			$this->assertEquals([TRUE, FALSE, TRUE], $read($reviewed, $eUserReviewed), 'son avis se retrouve sur les deux écrans');
			$this->assertEquals([FALSE, FALSE, FALSE], $read($missed, $eUserMissed), 'sans avis donné, rien à ouvrir');
			$this->assertEquals([FALSE, TRUE, TRUE], $read($signed, $eUserSigned), 'qui a signé peut le donner');

		});

	}

	/**
	 * Une date passée monte en tête de Mes formations tant qu'une demi-journée s'y signe, avant celle dont seul le
	 * questionnaire attend, et quatorze jours au plus. Tout signé, passé ce délai ou l'émargement clos sans signature,
	 * elle descend sous « Dates passées ».
	 */
	public function testMineTodo(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedWithoutLesson();
		$this->postSurveyQuestion('zzTest satisfaction');

		$this->withSigning(function() use($eCourse): void {

			[$eUserSigned, $eUserMissed] = [$this->createPerson(), $this->createPerson()];
			[$day, $dayNext] = [$this->day(1), $this->day(2)];

			$eDateSurvey = $this->createDate($eCourse, 0);
			$survey = $this->enrollConfirmed($eDateSurvey, $eUserSigned);
			DateLib::sendSurvey($this->prepareDate($eDateSurvey));

			$eDate = $this->createDate($eCourse, 1);
			$signed = $this->enrollConfirmed($eDate, $eUserSigned);
			$missed = $this->enrollConfirmed($eDate, $eUserMissed);
			$this->switchElectronic($eDate);

			$this->setClock($dayNext.' 10:00:00');

			$this->assertEquals([[$signed['id'], $survey['id']], []], $this->readMine($eUserSigned, [$survey, $signed]), 'en tête, la date à signer puis le questionnaire');

			$this->signHalf($signed, $day, DateSignature::MORNING);
			$this->assertEquals([[$signed['id'], $survey['id']], []], $this->readMine($eUserSigned, [$survey, $signed]), 'l\'après-midi reste à signer, elle y reste');

			$this->signHalf($signed, $day, DateSignature::AFTERNOON);
			$this->assertEquals([[$survey['id']], [$signed['id']]], $this->readMine($eUserSigned, [$survey, $signed]), 'tout signé, elle descend');

			$this->assertEquals([[$missed['id']], []], $this->readMine($eUserMissed, [$missed]), 'l\'autre personne a encore les siennes');

			$endAt = $this->getLine($missed['id'])['date']['endAt'];

			$this->setClock(date('Y-m-d H:i:s', strtotime($endAt.' + 14 DAY')));
			$this->assertEquals([[$missed['id']], []], $this->readMine($eUserMissed, [$missed]), 'le quatorzième jour, elle y est encore');

			$this->setClock(date('Y-m-d H:i:s', strtotime($endAt.' + 14 DAY + 1 SECOND')));
			$this->assertEquals([[], [$missed['id']]], $this->readMine($eUserMissed, [$missed]), 'passé ce jour, elle descend');
			$this->assertEquals(2, count(DateEnrollmentLib::getPastByUser($eUserMissed)->first()['signingTodo']), 'et ses deux demi-journées se signent encore');

			$this->setClock($dayNext.' 10:00:00');

			$this->closeSigning($eDate);
			$this->assertEquals([[], [$missed['id']]], $this->readMine($eUserMissed, [$missed]), 'l\'émargement clos, elle descend sans avoir signé');

		});

	}

	/**
	 * Ce que porte la carte d'une date suivie, sur les deux écrans : le questionnaire tant qu'il est ouvert,
	 * l'attestation, et le replay une fois reçu.
	 */
	public function testActions(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedWithoutLesson();
		$this->postSurveyQuestion('zzTest satisfaction');

		$eUser = $this->createPerson();

		$eDate = $this->createDate($eCourse, 0);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

		DateLib::sendSurvey($this->prepareDate($eDate));

		$this->moveDate($eDate, -1);

		$this->actAs($this->eUserAdmin);
		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('learning/dateEnrollment:doAttend', ['id' => (string)$eDateEnrollment['id']]), 'la personne est pointée');

		$eDateEnrollment = $this->getLine($eDateEnrollment['id']);
		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureNetwork);

		$survey = 'href="'.DatePublicUi::urlSurvey($eCommunity, $eDateEnrollment['token']).'"';
		$replay = 'href="'.self::REPLAY.'"';

		$read = function() use($eUser, $eDateEnrollment, $eCommunity, $survey, $replay): array {

			$this->actAs($eUser);

			$views = [
				$this->renderRoute('mes-formations'),
				$this->renderRoute('reseau/'.$eCommunity['fqn'].'/inscription/'.$eDateEnrollment['token']),
			];

			$this->actAs($this->eUserAdmin);

			return array_map(fn(string $view) => [substr_count($view, $survey), preg_match('#href="[^"]+/attestation"#', $view), substr_count($view, $replay)], $views);

		};

		$this->assertEquals([[1, 1, 0], [1, 1, 0]], $read(), 'le questionnaire une seule fois et l\'attestation, pas de replay');

		// Le replay et son envoi se posent par la clôture (`DateCertificateLib::send()`), que `DateCertificate.t.php` joue : ici, l'état qu'elle laisse.
		Date::model()->update($eDateEnrollment['date'], ['replayUrl' => self::REPLAY]);

		$this->assertEquals([[1, 1, 0], [1, 1, 0]], $read(), 'saisi mais pas envoyé, le replay ne se montre pas');

		DateEnrollment::model()->update($eDateEnrollment, ['closingMailedAt' => \Clock::datetime()]);

		$this->assertEquals([[1, 1, 1], [1, 1, 1]], $read(), 'envoyé, il se retrouve à l\'écran');

		$this->setClock(date('Y-m-d H:i:s', strtotime($this->getLine($eDateEnrollment['id'])['date']->getSurveyClosedAt().' + 1 SECOND')));

		$this->assertEquals([[0, 1, 1], [0, 1, 1]], $read(), 'le questionnaire fermé, il quitte la carte et le reste demeure');

	}

	/**
	 * Le questionnaire d'une formation à leçons garde son rappel : sa date n'a pas de carte.
	 */
	public function testSurveyReminder(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$this->postSurveyQuestion('zzTest satisfaction');

		$eUser = $this->createPerson();

		$eDate = $this->createDate($eCourse, 0);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

		DateLib::sendSurvey($this->prepareDate($eDate));
		$this->moveDate($eDate, -1);

		$data = $this->openMine($eUser);

		if($data !== NULL) {
			$this->assertEquals([[$eDateEnrollment['id']], []], [$data->cDateEnrollmentSurvey->getColumn('id'), $data->cDateEnrollmentPast->getColumn('id')], 'le rappel seul');
		}

	}

	/**
	 * Une demande que le réseau n'a pas acceptée avant la date n'annonce plus de réponse ni de prix : il ne peut plus la
	 * confirmer.
	 */
	public function testRequestedPast(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eDate = $this->createDate($this->seedWithoutLesson(), 10);
		$eDateEnrollment = $this->enrollRequested($eDate, $this->createPerson());

		$read = function() use($eDateEnrollment): array {

			$text = DateEnrollmentUi::getRequested($this->getLine($eDateEnrollment['id']), $this->eStructureNetwork);

			return [str_contains($text, 'vous répondra'), str_contains($text, 'n\'a pas été confirmée')];

		};

		$this->assertEquals([TRUE, FALSE], $read(), 'avant la date, le réseau répondra');

		$this->moveDate($eDate, -1);

		$this->assertEquals([FALSE, TRUE], $read(), 'après, la demande n\'a pas été confirmée');

	}

	/**
	 * Une place prise par le panneau du membre n'a pas de lien personnel : la page de sa date se lit
	 * connecté, et ses gestes passent par les adresses du compte.
	 */
	public function testWithoutToken(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedWithoutLesson();
		$eUser = $this->createPerson();

		$eDate = $this->createDate($eCourse, 10);
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);
		$this->moveDate($eDate, -1);

		$this->executePage('learning/dateEnrollment:doAttend', ['id' => (string)$eDateEnrollment['id']]);

		$eDateEnrollment = $this->getLine($eDateEnrollment['id']);

		if($this->assertDecorPresent($eDateEnrollment['token'] === NULL and $eDateEnrollment->isAttended(), 'une place sans lien, pointée') === FALSE) {
			return;
		}

		$this->actAs($eUser);
		$view = $this->renderRoute('reseau/'.\structure\CommunityLib::getByStructure($this->eStructureNetwork)['fqn'].'/formations/'.$eDate['id']);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue(str_contains($view, 'href="'.DateEnrollmentUi::urlPresence($eDateEnrollment).'"'), 'son attestation');
		$this->assertTrue(str_contains($view, 'href="/learning/review:create?course='.$eCourse['id'].'"'), 'son avis');

	}

	/**
	 * L'absence et l'avis de la personne à sa seule date passée, tels que Mes formations et la page de
	 * l'inscription les jugent. Les deux écrans doivent dire la même chose.
	 *
	 * @return array{0: bool, 1: bool}
	 */
	private function readPast(\user\User $eUser): array {

		$cDateEnrollment = DateEnrollmentLib::getPastByUser($eUser);

		$this->assertEquals(1, $cDateEnrollment->count(), 'une date passée');

		if($cDateEnrollment->empty()) {
			throw new \Exception('aucune date passée');
		}

		$eDateEnrollmentMine = $cDateEnrollment->first();
		$eReview = $eDateEnrollmentMine['date']['course']['eReview'];

		$eDateEnrollmentLink = $this->getLine($eDateEnrollmentMine['id']);
		$eReviewLink = ReviewLib::getForDateEnrollment($eDateEnrollmentLink);

		$mine = [$eDateEnrollmentMine->isAbsent(), $eReview->notEmpty() and $eReview->acceptCreate()];

		$this->assertEquals($mine, [$eDateEnrollmentLink->isAbsent(), $eReviewLink->acceptCreate()], 'les deux écrans disent la même chose');

		return $mine;

	}

	/**
	 * Où Mes formations montre ces inscriptions, par le jour de leur carte et dans l'ordre de la page : au-dessus de
	 * « Dates passées », puis dessous. Une carte montrée deux fois y figure deux fois.
	 *
	 * @param DateEnrollment[] $dateEnrollments
	 * @return array{0: int[], 1: int[]}
	 */
	private function readMine(\user\User $eUser, array $dateEnrollments): array {

		$days = [];

		foreach($dateEnrollments as $eDateEnrollment) {
			$days[$eDateEnrollment['id']] = DateUi::getDays($this->getLine($eDateEnrollment['id'])['date']);
		}

		$this->assertEquals(count($days), count(array_unique($days)), 'décor : un jour par inscription');

		$this->actAs($eUser);
		$view = $this->renderRoute('mes-formations');
		$this->actAs($this->eUserAdmin);

		$parts = array_pad(explode(s("Dates passées"), $view, 2), 2, '');

		return array_map(function(string $part) use($days): array {

			$positions = [];

			foreach($days as $id => $day) {
				for($position = strpos($part, $day); $position !== FALSE; $position = strpos($part, $day, $position + 1)) {
					$positions[$position] = $id;
				}
			}

			ksort($positions);

			return array_values($positions);

		}, $parts);

	}

	private function openMine(\user\User $eUser): ?\stdClass {

		$this->actAs($eUser);
		$data = $this->executeView('mes-formations', []);
		$this->actAs($this->eUserAdmin);

		return $this->assertDecorPresent($data instanceof \stdClass, 'Mes formations s\'ouvre ('.(is_string($data) ? $data : 'vue').')') ? $data : NULL;

	}

	/**
	 * Une formation sur place sans leçon, ouverte aux membres, avec un objectif, que l'attestation cite.
	 */
	private function seedWithoutLesson(): Course {

		$eCourse = $this->seed(Course::ONSITE);

		$this->assertEquals([], $this->shareNetwork($eCourse), 'formation ouverte aux membres du réseau');

		$this->assertEquals(\ReloadAction::class, $this->executePage('learning/course:doUpdateDetails', [
			'id' => (string)$eCourse['id'],
			'objectiveList' => ['posted' => '1', 'id' => [''], 'label' => ['Tenir le registre des traitements.']],
		])[0], 'l\'objectif s\'écrit');

		return $this->getCourse($eCourse['id']);

	}

}

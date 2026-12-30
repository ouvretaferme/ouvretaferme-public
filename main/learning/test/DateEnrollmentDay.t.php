<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * La feuille du jour d'une personne inscrite, dans Mes formations et sur la page de son inscription : elle
 * vient la veille et le jour d'une séance où sa place est confirmée, et porte ce que ce jour demande,
 * signer sa demi-journée ou rejoindre la visio.
 *
 * Décor : les dates de `LearningDateFixtureTest`, dans la transaction du test.
 *
 * Lancement : dev/test package=learning file=DateEnrollmentDay
 */
class DateEnrollmentDayTest extends LearningDateFixtureTest {

	/**
	 * Le jour proche d'une date de deux séances éloignées : la veille et le jour de chacune, jusqu'à la fin de
	 * la séance, et rien entre les deux ni après.
	 */
	public function testDayNear(): void {

		$eDate = new Date([
			'status' => Date::PLANNED,
			'cDateSequence' => new \Collection([
				new DateSequence(['startAt' => '2027-02-15 09:00:00', 'endAt' => '2027-02-15 12:00:00', 'mode' => DateSequence::ONSITE, 'place' => 'Crest']),
				new DateSequence(['startAt' => '2027-02-15 14:00:00', 'endAt' => '2027-02-15 17:00:00', 'mode' => DateSequence::REMOTE, 'place' => NULL]),
				new DateSequence(['startAt' => '2027-03-01 09:00:00', 'endAt' => '2027-03-01 12:00:00', 'mode' => DateSequence::ONSITE, 'place' => 'Crest']),
			])
		]);

		foreach([
			['2027-02-13 23:59:59', NULL, 'l\'avant-veille'],
			['2027-02-14 00:00:00', '2027-02-15', 'la veille'],
			['2027-02-15 13:00:00', '2027-02-15', 'entre le matin et l\'après-midi'],
			['2027-02-15 17:00:00', '2027-02-15', 'à l\'heure de fin pile'],
			['2027-02-15 17:00:01', NULL, 'la séance finie, la suivante est loin'],
			['2027-02-28 10:00:00', '2027-03-01', 'la veille de la seconde, un autre mois'],
			['2027-03-01 12:00:01', NULL, 'la date finie'],
		] as [$now, $expected, $label]) {

			$this->setClock($now);
			$this->assertEquals($expected, $eDate->getDayNear(), $label);

		}

		$this->setClock('2027-02-15 13:00:00');

		foreach([
			[DateEnrollment::CONFIRMED, Date::PLANNED, '2027-02-15', 'place confirmée'],
			[DateEnrollment::REQUESTED, Date::PLANNED, NULL, 'demande sans réponse'],
			[DateEnrollment::WAITING, Date::PLANNED, NULL, 'liste d\'attente'],
			[DateEnrollment::CANCELED, Date::PLANNED, NULL, 'place annulée'],
			[DateEnrollment::CONFIRMED, Date::CANCELED, NULL, 'date annulée'],
		] as [$status, $statusDate, $expected, $label]) {

			$eDate['status'] = $statusDate;
			$this->assertEquals($expected, new DateEnrollment(['status' => $status, 'date' => $eDate])->getDayNear(), $label);

		}

		foreach([
			['2027-02-15 13:00:00', TRUE, 'la visio de l\'après-midi reste à rejoindre'],
			['2027-02-15 17:00:00', TRUE, 'jusqu\'à sa fin'],
			['2027-02-15 17:00:01', FALSE, 'plus après'],
		] as [$now, $expected, $label]) {

			$this->setClock($now);
			$this->assertEquals($expected, $eDate->hasRemoteAhead('2027-02-15'), $label);

		}

		$this->setClock('2027-02-28 10:00:00');
		$this->assertFalse($eDate->hasRemoteAhead('2027-03-01'), 'un jour sur place n\'a pas de visio');

	}

	/**
	 * Le matin même, la demi-journée ouverte se signe depuis Mes formations et depuis la page de
	 * l'inscription. Signée, elle quitte les deux, qui disent à quelle heure s'ouvre la suivante.
	 */
	public function testSign(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$this->withSigning(function() use($eCourse): void {

			$eDate = $this->createDate($eCourse, 5);

			$this->switchElectronic($eDate);

			// Confirmée après le passage en électronique : son lien se pose à la confirmation, sans attendre l'envoi des liens.
			$eUser = $this->createPerson();
			$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

			$day = $this->day(5);

			$url = DateSignatureUi::urlSign(\structure\CommunityLib::getByStructure($this->eStructureNetwork), (string)$this->getLine($eDateEnrollment['id'])['signingToken'], DateSignature::getSlotKey($day, DateSignature::MORNING));
			$hour = \util\DateUi::textual($day.' 13:00:00', \util\DateUi::TIME_HOUR_MINUTE);

			$this->setClock($day.' 08:59:59');

			foreach($this->getViews($eUser, $eDate) as $case => $view) {
				$this->assertFalse(str_contains($view, 'href="'.$url.'"'), $case.', rien à signer avant l\'heure');
			}

			$this->setClock($day.' 09:00:00');

			foreach($this->getViews($eUser, $eDate) as $case => $view) {
				$this->assertTrue(str_contains($view, 'href="'.$url.'"'), $case.', la matinée commencée se signe');
				$this->assertFalse(str_contains($view, $hour), $case.', sans parler de l\'après-midi tant qu\'elle n\'est pas signée');
			}

			$this->signHalf($eDateEnrollment, $day, DateSignature::MORNING);

			foreach($this->getViews($eUser, $eDate) as $case => $view) {
				$this->assertFalse(str_contains($view, 'href="'.$url.'"'), $case.', signée, elle ne se propose plus');
				$this->assertTrue(str_contains($view, $hour), $case.', et l\'heure de l\'après-midi se lit');
			}

		});

	}

	/**
	 * Le lien de la visio se donne la veille et le jour à qui l'a reçu, jusqu'à la fin de la séance.
	 */
	public function testRemote(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->eStructureNetwork, Course::PUBLISHED, Course::PRIVATE, type: Course::REMOTE);
		$eDate = $this->createDate($eCourse, 5);

		$eUser = $this->createPerson();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

		$link = 'href="https://visio.example.org/zztest"';

		// `linkMailedAt` n'est pas une saisie : l'envoi du lien le pose, et ce test juge ce qu'il ouvre à l'écran.
		DateEnrollment::model()->update($eDateEnrollment, ['linkMailedAt' => NULL]);

		$this->setClock($this->day(4).' 18:00:00');

		$this->assertEquals([], array_keys(array_filter($this->getViews($eUser, $eDate), fn(string $view) => str_contains($view, $link))), 'lien pas encore envoyé, aucun écran ne le montre');

		DateEnrollment::model()->update($eDateEnrollment, ['linkMailedAt' => \Clock::datetime()]);

		$this->assertEquals(2, count(array_filter($this->getViews($eUser, $eDate), fn(string $view) => str_contains($view, $link))), 'envoyé, les deux écrans mènent à la visio');

	}

	/**
	 * La feuille ne montre qu'un jour : la veille du premier, une date de deux jours dit encore le second.
	 */
	public function testSeveralDays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		[$dayBefore, $day, $dayNext] = [$this->day(4), $this->day(5), $this->day(6)];

		$eDate = $this->writeSequences($this->createDate($eCourse, 5), [[$day.' 09:00:00', $day.' 17:00:00'], [$dayNext.' 10:15:00', $dayNext.' 16:45:00']]);

		$eUser = $this->createPerson();
		$this->enrollConfirmed($eDate, $eUser);

		$this->setClock($dayBefore.' 18:00:00');

		$hour = \util\DateUi::textual($dayNext.' 10:15:00', \util\DateUi::TIME_HOUR_MINUTE);

		$this->assertEquals(2, count(array_filter($this->getViews($eUser, $eDate), fn(string $view) => str_contains($view, $hour))), 'les deux écrans disent l\'heure du second jour');

		// Aux mêmes heures et au même endroit, le second jour se dit encore
		$eDate = $this->writeSequences($eDate, [[$day.' 09:00:00', $day.' 17:00:00'], [$dayNext.' 09:00:00', $dayNext.' 17:00:00']]);
		$days = DateUi::getDays($eDate);

		$this->assertEquals(2, count(array_filter($this->getViews($eUser, $eDate), fn(string $view) => str_contains($view, $days))), 'les deux écrans disent les deux jours');

	}

	/**
	 * Les autres jours sous la feuille : le jour montré n'y revient pas, et un lieu ne s'y dit que s'il n'est pas
	 * celui de ce jour.
	 */
	public function testOtherDays(): void {

		$sequence = fn(string $day, string $from, string $to, ?string $place) => new DateSequence([
			'startAt' => $day.' '.$from.':00',
			'endAt' => $day.' '.$to.':00',
			'mode' => ($place === NULL) ? DateSequence::REMOTE : DateSequence::ONSITE,
			'place' => $place
		]);

		$getOther = fn(string $day, DateSequence ...$sequences) => DateUi::getLinesOther(new Date(['cDateSequence' => new \Collection($sequences)]), $day);

		$first = $sequence('2027-02-15', '09:00', '17:00', 'Crest');
		$third = $sequence('2027-02-17', '09:00', '12:00', 'Crest');

		$this->assertEquals([], $getOther('2027-02-15', $first, $sequence('2027-02-16', '09:00', '17:00', 'Crest')), 'mêmes heures, même lieu : rien à ajouter');

		foreach([
			['2027-02-15', 'Crest', ['Mardi 16 · 10:00 à 17:00', 'Mercredi 17 · 09:00 à 12:00'], 'même lieu partout'],
			['2027-02-15', 'Die', ['Mardi 16 · 10:00 à 17:00 · Die', 'Mercredi 17 · 09:00 à 12:00'], 'un jour ailleurs'],
			['2027-02-15', NULL, ['Mardi 16 · 10:00 à 17:00 · En visio', 'Mercredi 17 · 09:00 à 12:00'], 'un jour en visio'],
			['2027-02-16', 'Die', ['Lundi 15 · 09:00 à 17:00 · Crest', 'Mercredi 17 · 09:00 à 12:00 · Crest'], 'la feuille du jour ailleurs'],
		] as [$day, $place, $expected, $label]) {
			$this->assertEquals($expected, $getOther($day, $first, $sequence('2027-02-16', '10:00', '17:00', $place), $third), $label);
		}

		$this->assertEquals(
			['Mercredi 17 · 09:00 à 12:00 · Crest'],
			$getOther('2027-02-15', $sequence('2027-02-15', '09:00', '12:00', 'Crest'), $sequence('2027-02-15', '14:00', '17:00', 'Die'), $third),
			'deux lieux le jour montré : le lieu des autres jours se dit'
		);

	}

	/**
	 * Le mot au-dessus du jour, que la feuille du stagiaire et les prochaines dates de l'équipe partagent.
	 */
	public function testDayBanner(): void {

		$this->setClock('2027-02-15 23:59:00');

		$this->assertEquals(['Aujourd\'hui', 'Demain', 'Jeudi'], [DateUi::getDayBanner('2027-02-15'), DateUi::getDayBanner('2027-02-16'), DateUi::getDayBanner('2027-02-18')], 'le jour même, la veille, trois jours avant');

	}

	/**
	 * Mes formations et la page de l'inscription, rendues pour le compte qui la tient.
	 *
	 * @return array<string, string>
	 */
	private function getViews(\user\User $eUser, Date $eDate): array {

		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureNetwork);

		$this->actAs($eUser);

		try {
			return [
				'Mes formations' => $this->renderRoute('mes-formations'),
				'la page de l\'inscription' => $this->renderRoute('reseau/'.$eCommunity['fqn'].'/formations/'.$eDate['id']),
			];
		} finally {
			$this->actAs($this->eUserAdmin);
		}

	}

}

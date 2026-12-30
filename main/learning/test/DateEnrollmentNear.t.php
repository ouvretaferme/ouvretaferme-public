<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Les formations d'aujourd'hui et de demain qui ouvrent l'accueil de la personne inscrite
 * (`DateEnrollmentLib::getNearByUser()`) : les siennes, confirmées, jusqu'à la fin de la séance, la plus
 * proche d'abord, chacune avec le jour que sa feuille montre. L'accueil lui-même se joue dans
 * `main/main/test/HomeTrainingDay.t.php`.
 *
 * Décor : les dates de `LearningDateFixtureTest`, dans la transaction du test.
 *
 * Lancement : dev/test package=learning file=DateEnrollmentNear
 */
class DateEnrollmentNearTest extends LearningDateFixtureTest {

	/**
	 * Une date de deux jours qui se suivent puis d'un jour éloigné, de minuit la veille du premier à la fin du
	 * dernier. L'accueil et la feuille jugent la même chose : le jour rendu est celui de `getDayNear()`.
	 */
	public function testClock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		[$before, $day, $next, $between, $eve, $last] = array_map(fn(int $offset) => $this->day($offset), [4, 5, 6, 8, 11, 12]);

		$eDate = $this->writeSequences($this->createDate($eCourse, 5), [
			[$day.' 09:00:00', $day.' 17:00:00'],
			[$next.' 09:00:00', $next.' 17:00:00'],
			[$last.' 09:00:00', $last.' 17:00:00'],
		]);

		$eUser = $this->createPerson();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

		foreach([
			[$this->day(3).' 23:59:59', NULL, 'l\'avant-veille à 23:59:59'],
			[$before.' 00:00:00', $day, 'la veille à minuit'],
			[$day.' 00:00:00', $day, 'le jour même à minuit'],
			[$day.' 17:00:00', $day, 'à l\'heure de fin du premier jour'],
			[$day.' 20:00:00', $next, 'le soir du premier jour, le second'],
			[$next.' 12:00:00', $next, 'le second jour, la date commencée la veille'],
			[$next.' 17:00:01', NULL, 'le second jour fini, la séance suivante est loin'],
			[$between.' 12:00:00', NULL, 'entre deux séances éloignées'],
			[$eve.' 00:00:00', $last, 'la veille du dernier jour'],
			[$last.' 17:00:01', NULL, 'la date finie'],
		] as [$now, $expected, $label]) {

			$this->setClock($now);

			$this->assertEquals(($expected === NULL) ? [] : [$eDateEnrollment['id'] => $expected], $this->getNear($eUser), $label);

		}

	}

	/**
	 * Seule une place confirmée à une date maintenue ouvre l'accueil, et seulement celui de la personne inscrite.
	 */
	public function testStatus(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eDate = $this->createDate($eCourse, 5);

		$eUser = $this->createPerson();
		$eUserOther = $this->createPerson();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

		$expected = [$eDateEnrollment['id'] => $this->day(5)];

		$this->setClock($this->day(4).' 18:00:00');

		$this->assertEquals($expected, $this->getNear($eUser), 'sa place confirmée');
		$this->assertEquals([], $this->getNear($eUserOther), 'un autre membre de la même ferme');

		// Hors du Lib, qui joue une transition et ses e-mails : le cas juge la lecture d'un état, quel que soit son chemin.
		foreach([DateEnrollment::REQUESTED, DateEnrollment::WAITING, DateEnrollment::PAYING, DateEnrollment::CANCELED] as $status) {
			DateEnrollment::model()->update($eDateEnrollment, ['status' => $status]);
			$this->assertEquals([], $this->getNear($eUser), 'une place « '.$status.' »');
		}

		DateEnrollment::model()->update($eDateEnrollment, ['status' => DateEnrollment::CONFIRMED]);
		$this->assertEquals($expected, $this->getNear($eUser), 'de nouveau confirmée');

		Date::model()->update($eDate, ['status' => Date::CANCELED]);
		$this->assertEquals([], $this->getNear($eUser), 'la date annulée par le réseau');

	}

	/**
	 * Deux formations le même jour et une le lendemain, inscrites dans le désordre.
	 */
	public function testOrder(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourseTomorrow] = $this->seedCourse(quiz: FALSE);
		[$eCourseAfternoon] = $this->seedCourse(quiz: FALSE, first: FALSE);
		[$eCourseStarted] = $this->seedCourse(quiz: FALSE, first: FALSE);

		$eDateTomorrow = $this->createDate($eCourseTomorrow, 6);
		$eDateAfternoon = $this->createDate($eCourseAfternoon, 5, '14:00:00');
		$eDateStarted = $this->createDate($eCourseStarted, 5);

		// Commencée quatre jours plus tôt, sa séance du jour vient une heure après l'autre
		$eDateStarted = $this->writeSequences($eDateStarted, [
			[$this->day(1).' 09:00:00', $this->day(1).' 12:00:00'],
			[$this->day(5).' 15:00:00', $this->day(5).' 17:00:00'],
		]);

		$eUser = $this->createPerson();

		$eDateEnrollmentTomorrow = $this->enrollConfirmed($eDateTomorrow, $eUser);
		$eDateEnrollmentStarted = $this->enrollConfirmed($eDateStarted, $eUser);
		$eDateEnrollmentAfternoon = $this->enrollConfirmed($eDateAfternoon, $eUser);

		$this->setClock($this->day(5).' 08:00:00');

		$this->assertEquals(
			[$eDateEnrollmentAfternoon['id'], $eDateEnrollmentStarted['id'], $eDateEnrollmentTomorrow['id']],
			array_keys($this->getNear($eUser)),
			'par l\'heure de la prochaine séance, et non par le début de la date'
		);

	}

	/**
	 * L'accueil est lu par tous les comptes : sans place proche, il ne paie qu'une requête, même pour une
	 * personne inscrite plus tard.
	 */
	public function testQueries(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$eUser = $this->createPerson();
		$this->enrollConfirmed($this->createDate($eCourse, 5), $eUser);

		$this->assertEquals(1, $this->countQueries(fn() => DateEnrollmentLib::getNearByUser($this->eUserReader)), 'aucune inscription');
		$this->assertEquals(1, $this->countQueries(fn() => DateEnrollmentLib::getNearByUser($eUser)), 'une place dans cinq jours');

		$this->setClock($this->day(4).' 18:00:00');

		$near = NULL;
		$queries = $this->countQueries(function() use($eUser, &$near): void {
			$near = DateEnrollmentLib::getNearByUser($eUser)->count();
		});

		$this->assertEquals(1, $near, 'la place est proche');
		$this->assertTrue($queries <= 8, 'une place proche en paie huit au plus, '.$queries.' ici');

	}

	/** @return array<int, ?string> Le jour que montre chaque feuille, par place, dans l'ordre de l'accueil */
	private function getNear(\user\User $eUser): array {

		$near = [];

		foreach(DateEnrollmentLib::getNearByUser($eUser) as $eDateEnrollment) {
			$near[$eDateEnrollment['id']] = $eDateEnrollment->getDayNear();
		}

		return $near;

	}

}
?>

<?php
namespace learning;

/**
 * Les jours et les heures d'une date sur la carte d'une formation, l'accueil et le catalogue
 * (`\main\TrainingUi::getDays()`, `Date::getDayHours()`). Deux lundis ne se lisent pas « Lundi et
 * lundi », et le début du premier jour ne se rend pas avec la fin du dernier quand les horaires
 * diffèrent.
 *
 * Les dates sont construites en mémoire : aucune lecture ni écriture en base.
 *
 * Lancement : dev/test package=learning file=DateDayHours
 */
class DateDayHoursTest extends \Test {

	public function testDays(): void {

		foreach([
			'un jour' => [['2027-03-08'], 'Lundi'],
			'le même jour deux semaines de suite' => [['2027-03-08', '2027-03-15'], 'Lundi, puis lundi 15'],
			'deux jours de suite' => [['2027-03-08', '2027-03-09'], 'Lundi et mardi'],
			'quatre jours de suite' => [['2027-03-08', '2027-03-09', '2027-03-10', '2027-03-11'], 'Du lundi au jeudi'],
			'trois jours espacés' => [['2027-03-08', '2027-03-15', '2027-03-22'], 'Lundi, puis lundi 15 et lundi 22'],
			'deux jours espacés sur deux mois' => [['2027-03-01', '2027-04-12'], 'Lundi, puis lundi 12 avril'],
			'le premier jour du mois suivant' => [['2027-03-25', '2027-04-01'], 'Jeudi, puis jeudi 1er avril'],
			'deux jours espacés sur deux années' => [['2026-12-14', '2027-01-04'], 'Lundi, puis lundi 4 janvier'],
			'le même mois un an plus tard' => [['2027-03-08', '2028-03-06'], 'Lundi, puis lundi 6 mars'],
			'trois jours espacés, le dernier le mois suivant' => [['2027-03-08', '2027-03-15', '2027-04-12'], 'Lundi, puis lundi 15 et lundi 12 avril'],
			'trois jours espacés, deux le mois suivant' => [['2027-03-25', '2027-04-01', '2027-04-08'], 'Jeudi, puis jeudi 1er avril et jeudi 8 avril'],
			'trois jours de suite sur deux mois' => [['2027-03-30', '2027-03-31', '2027-04-01'], 'Du mardi au jeudi'],
		] as $case => [$days, $expected]) {

			$this->assertEquals($expected, \main\TrainingUi::getDays($this->getDate(array_map(fn(string $day) => [$day, '09:00', '17:00'], $days))), $case);

		}

	}

	public function testHours(): void {

		foreach([
			'un jour' => [[['2027-03-08', '09:00', '17:00']], ['start' => '09:00', 'end' => '17:00']],
			'les mêmes heures chaque jour' => [[['2027-03-08', '09:00', '17:00'], ['2027-03-15', '09:00', '17:00']], ['start' => '09:00', 'end' => '17:00']],
			'une journée et une soirée' => [[['2027-03-08', '09:00', '17:00'], ['2027-03-15', '18:00', '20:00']], NULL],
			'la même fin seulement' => [[['2027-03-08', '09:00', '17:00'], ['2027-03-15', '10:00', '17:00']], NULL],
			'matin et après-midi le même jour' => [[['2027-03-08', '09:00', '12:00'], ['2027-03-08', '14:00', '17:00']], ['start' => '09:00', 'end' => '17:00']],
			'matin et après-midi un seul des deux jours' => [[['2027-03-08', '09:00', '12:00'], ['2027-03-08', '14:00', '17:00'], ['2027-03-09', '09:00', '12:00']], NULL],
		] as $case => [$sequences, $expected]) {

			$this->assertEquals($expected, $this->getDate($sequences)->getDayHours(), $case);

		}

	}

	/**
	 * L'accueil dit les jours et les heures d'une date en une phrase : les jours seuls quand
	 * aucune heure ne vaut pour tous.
	 */
	public function testSchedule(): void {

		foreach([
			'un jour' => [[['2027-03-08', '09:00', '11:00']], 'Lundi, 09h à 11h'],
			'les mêmes heures chaque jour' => [[['2027-03-08', '09:00', '17:30'], ['2027-03-15', '09:00', '17:30']], 'Lundi, puis lundi 15, 09h à 17h30'],
			'une journée et une soirée' => [[['2027-03-08', '09:00', '17:00'], ['2027-03-15', '18:00', '20:00']], 'Lundi, puis lundi 15'],
		] as $case => [$sequences, $expected]) {

			$this->assertEquals($expected, \main\TrainingUi::getDateSchedule($this->getDate($sequences)), $case);

		}

	}

	/**
	 * @param array<array{0: string, 1: string, 2: string}> $sequences jour, début, fin
	 */
	private function getDate(array $sequences): Date {

		return new Date([
			'cDateSequence' => new \Collection(array_map(fn(array $sequence) => new DateSequence([
				'startAt' => $sequence[0].' '.$sequence[1].':00',
				'endAt' => $sequence[0].' '.$sequence[2].':00',
			]), $sequences)),
		]);

	}

}
?>

<?php
namespace series;

/**
 * La date et la semaine d'une intervention dans une série dupliquée.
 *
 * La date avançait d'un an et la semaine d'un an depuis son lundi. Une intervention datée un dimanche tombait un lundi, dans la
 * semaine suivante, et gardait la semaine d'avant.
 *
 * Lancement : dev/test package=series file=DuplicateTaskDate
 */
class DuplicateTaskDateTest extends SeriesFixtureTest {

	/** L'intervention d'une série de la saison, posée le jour `$day` de la semaine 22, une fois copiée. */
	private function duplicate(?int $day, int $seasonInterval, int $taskInterval): Task {

		$week = $this->getSeason().'-W22';

		$eSeries = $this->createSeries('Série à dupliquer');
		$eTask = $this->createTask($this->createCultivation($eSeries), week: $week);

		if($day !== NULL) {

			// Le décor pose le jour sans passer par le formulaire de l'intervention, que le cas n'éprouve pas.
			$eTask['plannedDate'] = week_date_day($week, $day);
			Task::model()->select('plannedDate')->update($eTask);

		}

		$cSeriesNew = SeriesLib::duplicateCollection(
			Series::model()
				->select(Series::getSelection())
				->whereId($eSeries)
				->getCollection(),
			$this->getSeason() + $seasonInterval,
			new \Collection([$eTask['action']]),
			1,
			[
				'name' => [$eSeries['id'] => ['Copie']],
				'taskInterval' => [$eSeries['id'] => [$taskInterval]],
			],
			FALSE
		);

		$this->assertEquals(1, $cSeriesNew->count(), 'la duplication n\'a pas rendu sa copie');

		return Task::model()
			->select(['plannedWeek', 'plannedDate'])
			->whereSeries($cSeriesNew->first())
			->get();

	}

	/** Chaque jour de la semaine garde sa date l'année d'après, et la semaine est celle de cette date. */
	public function testTheWeekFollowsTheDate(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		foreach([1, 6, 7] as $day) {

			$date = week_date_day($this->getSeason().'-W22', $day);
			$eTask = $this->duplicate($day, 1, 0);

			$this->assertEquals(($this->getSeason() + 1).substr($date, 4), $eTask['plannedDate'], 'jour '.$day.' : la copie n\'est pas à la même date l\'année d\'après');
			$this->assertEquals(date('o-\\WW', strtotime($eTask['plannedDate'])), $eTask['plannedWeek'], 'jour '.$day.' : la semaine de la copie n\'est pas celle de sa date');

		}

	}

	/** Dans la même saison, la date et la semaine avancent du même nombre de semaines. */
	public function testAShiftInTheSeason(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eTask = $this->duplicate(7, 0, 2);

		$this->assertEquals($this->getSeason().'-W24', $eTask['plannedWeek'], 'la semaine n\'avance pas de deux');
		$this->assertEquals(week_date_day($this->getSeason().'-W24', 7), $eTask['plannedDate'], 'la date n\'est plus un dimanche');

	}

	/** Sans date, seule la semaine avance. */
	public function testWithoutADate(): void {

		if($this->requireAction(ACTION_PLANTATION) === FALSE) {
			return;
		}

		$eTask = $this->duplicate(NULL, 0, 2);

		$this->assertEquals($this->getSeason().'-W24', $eTask['plannedWeek'], 'la semaine n\'avance pas de deux');
		$this->assertEquals(NULL, $eTask['plannedDate'], 'la copie a reçu une date');

	}

}
?>
